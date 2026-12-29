<?php
/**
 * THE MOVE :: SMS přes bránu SmsManager.cz (HTTP API).
 *
 * API klíč se zadává v administraci (záložka SMS) a ukládá se jen do
 * databáze na serveru (tabulka nastaveni, klíč sms_apikey) — nikdy do kódu.
 * Na localhostu se SMS neodesílají, jen se uloží do data/maily jako soubor.
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

const SMS_API_URL = 'https://http-api-lts.smsmanager.cz';
const SMS_KREDIT_URL = 'https://rest-api.smsmngr.com/v1/credit';
/** Delší text se rozdělí do více SMS a platí se každá zvlášť. */
const SMS_MAX_ZNAKU = 320;

/** Uložený API klíč, nebo ''. */
function sms_klic(PDO $pdo): string
{
    $s = $pdo->prepare("SELECT hodnota FROM nastaveni WHERE klic = 'sms_apikey'");
    $s->execute();

    return trim((string) ($s->fetchColumn() ?: ''));
}

function sms_zapnuto(PDO $pdo): bool
{
    return sms_klic($pdo) !== '';
}

/** Uloží (nebo prázdným smaže) API klíč. */
function sms_uloz_klic(PDO $pdo, string $klic): void
{
    $klic = trim($klic);
    if ($klic === '') {
        $pdo->exec("DELETE FROM nastaveni WHERE klic = 'sms_apikey'");
        return;
    }
    $pdo->prepare("INSERT INTO nastaveni (klic, hodnota) VALUES ('sms_apikey', :v)
                   ON CONFLICT(klic) DO UPDATE SET hodnota = :v")->execute([':v' => $klic]);
}

/** Klíč pro zobrazení: jen poslední 4 znaky. */
function sms_klic_maskovany(PDO $pdo): string
{
    $k = sms_klic($pdo);

    return $k === '' ? '' : str_repeat('•', 8) . substr($k, -4);
}

/**
 * Telefon do mezinárodního tvaru bez „+" (420777123456). Devítimístné
 * číslo bere jako české. Nesmyslné číslo vrací ''.
 */
function sms_cislo(string $telefon): string
{
    $t = trim($telefon);
    $cislice = preg_replace('~\D~', '', $t) ?? '';
    if (strncmp($cislice, '00', 2) === 0) { $cislice = substr($cislice, 2); }
    if (strlen($cislice) === 9 && strncmp($t, '+', 1) !== 0) { $cislice = '420' . $cislice; }

    return strlen($cislice) >= 11 && strlen($cislice) <= 15 ? $cislice : '';
}

/**
 * Text bez diakritiky: SMS bez háčků a čárek pojme 160 znaků, s nimi jen 70
 * a stojí tak až dvojnásobek.
 */
function sms_bez_diakritiky(string $text): string
{
    $mapa = ['á'=>'a','č'=>'c','ď'=>'d','é'=>'e','ě'=>'e','í'=>'i','ň'=>'n','ó'=>'o','ř'=>'r','š'=>'s',
             'ť'=>'t','ú'=>'u','ů'=>'u','ý'=>'y','ž'=>'z','Á'=>'A','Č'=>'C','Ď'=>'D','É'=>'E','Ě'=>'E',
             'Í'=>'I','Ň'=>'N','Ó'=>'O','Ř'=>'R','Š'=>'S','Ť'=>'T','Ú'=>'U','Ů'=>'U','Ý'=>'Y','Ž'=>'Z',
             '–'=>'-','—'=>'-','„'=>'"','“'=>'"','”'=>'"','‚'=>"'",'‘'=>"'",'’'=>"'",'…'=>'...','·'=>'-'];
    $text = strtr($text, $mapa);
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

    return trim(preg_replace('~[ \t]+~', ' ', $ascii !== false ? $ascii : $text) ?? '');
}

/** Kolik SMS zpráva zabere (bez diakritiky: 160, ve více částech po 153). */
function sms_pocet_zprav(string $text): int
{
    $n = strlen(sms_bez_diakritiky($text));

    return $n <= 160 ? 1 : (int) ceil($n / 153);
}

/** POST na bránu; vrací [HTTP kód, tělo odpovědi]. */
function sms_http(string $url, array $data, array $hlavicky = [], string $metoda = 'POST'): array
{
    $ch = curl_init($metoda === 'GET' ? $url . '?' . http_build_query($data) : $url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => $hlavicky,
    ]);
    if ($metoda === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    }
    $telo = curl_exec($ch);
    $kod = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $chyba = curl_error($ch);
    curl_close($ch);

    return [$kod, $telo === false ? 'CURL|' . $chyba : (string) $telo];
}

/** Srozumitelný popis chybového kódu SmsManageru. */
function sms_popis_chyby(string $kod): string
{
    return [
        '103' => 'neplatný API klíč',
        '104' => 'neplatný typ brány',
        '105' => 'nedostatek kreditu',
        '201' => 'žádné platné telefonní číslo',
        '202' => 'chybí text nebo je příliš dlouhý',
        '203' => 'neplatný odesílatel',
    ][$kod] ?? ('chyba brány ' . $kod);
}

/**
 * Pošle stejnou SMS na více čísel (jedním požadavkem).
 *
 * @return array{odeslano:int, chyba:string}
 */
function sms_posli(PDO $pdo, array $telefony, string $text): array
{
    $klic = sms_klic($pdo);
    if ($klic === '') { return ['odeslano' => 0, 'chyba' => 'SMS nejsou nastavené (chybí API klíč).']; }

    $cisla = array_values(array_unique(array_filter(array_map('sms_cislo', $telefony))));
    $text = sms_bez_diakritiky($text);
    if (!$cisla) { return ['odeslano' => 0, 'chyba' => 'Žádné platné telefonní číslo.']; }
    if ($text === '') { return ['odeslano' => 0, 'chyba' => 'Prázdný text SMS.']; }
    if (strlen($text) > SMS_MAX_ZNAKU) { $text = substr($text, 0, SMS_MAX_ZNAKU); }

    // Lokální vývoj: nic se neposílá, jen uloží k nahlédnutí.
    if (strpos(zakladni_url(), 'localhost') !== false || strpos(zakladni_url(), '127.0.0.1') !== false) {
        $dir = __DIR__ . '/../data/maily';
        if (!is_dir($dir)) { mkdir($dir, 0775, true); }
        file_put_contents($dir . '/' . date('Ymd-His') . '-' . substr((string) hrtime(true), -6) . '-sms.txt',
            'SMS na: ' . implode(', ', $cisla) . "\n\n" . $text . "\n");
        return ['odeslano' => count($cisla), 'chyba' => ''];
    }

    $odeslano = 0;
    $chyby = [];
    // Po dávkách, ať požadavek nebývá zbytečně dlouhý.
    foreach (array_chunk($cisla, 50) as $davka) {
        [$http, $odpoved] = sms_http(SMS_API_URL, [
            'apikey' => $klic,
            'number' => implode(';', $davka),
            'message' => $text,
        ]);
        foreach (preg_split('~\R~', trim($odpoved)) ?: [] as $radek) {
            if (strncmp($radek, 'OK|', 3) === 0) {
                $odeslano++;
            } elseif (preg_match('~^ERROR\|(\d+)~', $radek, $m)) {
                $chyby[] = sms_popis_chyby($m[1]);
            } elseif ($radek !== '') {
                $chyby[] = $http >= 400 || strncmp($radek, 'CURL|', 5) === 0 ? 'brána nedostupná' : 'neznámá odpověď brány';
            }
        }
    }

    return ['odeslano' => $odeslano, 'chyba' => implode(', ', array_unique($chyby))];
}

/** Zbývající kredit v Kč, nebo null když se nepodaří zjistit. */
function sms_kredit(PDO $pdo): ?float
{
    $klic = sms_klic($pdo);
    if ($klic === '' || strpos(zakladni_url(), 'localhost') !== false) { return null; }
    [$http, $odpoved] = sms_http(SMS_KREDIT_URL, [], ['x-api-key: ' . $klic, 'Accept: application/json'], 'GET');
    $data = json_decode($odpoved, true);
    if ($http !== 200 || !is_array($data) || !isset($data['credit']['credit_czk'])) { return null; }

    return (float) $data['credit']['credit_czk'];
}

/** Výchozí text SMS o zrušení termínů. */
function sms_text_zruseni(array $terminy, string $duvod = ''): string
{
    if (!$terminy) { return ''; }
    $dny = [1 => 'po', 'ut', 'st', 'ct', 'pa', 'so', 'ne'];
    $kdy = implode(', ', array_map(fn ($t) => $dny[(int) date('N', (int) strtotime($t['datum']))] . ' ' . date('j.n.', (int) strtotime($t['datum']))
        . ' ' . $t['cas_od'], array_slice($terminy, 0, 5))) . (count($terminy) > 5 ? ' a dalsi' : '');
    $co = count($terminy) === 1
        ? (['lekce' => 'Lekce', 'workshop' => 'Workshop', 'seminar' => 'Seminar'][overeny_typ($terminy[0]['typ'] ?? null)] ?? 'Termin')
            . ' ' . $kdy . ' (' . $terminy[0]['misto'] . ') se rusi.'
        : 'Rusime terminy ' . $kdy . '.';

    return trim('The Move: ' . $co . ' ' . trim($duvod) . ' Omlouvame se. Podrobnosti v e-mailu.');
}
