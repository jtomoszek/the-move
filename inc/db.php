<?php
/**
 * THE MOVE :: sdílené připojení k SQLite databázi.
 * Databáze se vytvoří automaticky při prvním použití.
 */

declare(strict_types=1);

// Ať se datumy a časy počítají v českém čase bez ohledu na nastavení hostingu.
// SQLite ukládá vytvoreno v UTC, tam se proto pracuje s gmdate().
date_default_timezone_set('Europe/Prague');

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dir = __DIR__ . '/../data';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $pdo = new PDO('sqlite:' . $dir . '/themove.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');

        $pdo->exec("CREATE TABLE IF NOT EXISTS nastaveni (
            klic    TEXT PRIMARY KEY,
            hodnota TEXT NOT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS terminy (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            datum     TEXT    NOT NULL,              -- YYYY-MM-DD
            cas_od    TEXT    NOT NULL,              -- HH:MM
            cas_do    TEXT    NOT NULL,              -- HH:MM
            misto     TEXT    NOT NULL,
            typ       TEXT    NOT NULL DEFAULT 'lekce',
            cena      TEXT    NOT NULL DEFAULT '',
            kapacita  INTEGER NOT NULL DEFAULT 8,
            poznamka  TEXT    NOT NULL DEFAULT '',       -- zobrazuje se na webu
            poznamka_email TEXT NOT NULL DEFAULT '',     -- jde do e-mailů
            zverejnit INTEGER NOT NULL DEFAULT 1,
            oznameno  INTEGER NOT NULL DEFAULT 1,
            vytvoreno TEXT    NOT NULL DEFAULT (datetime('now'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS rezervace (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            termin_id INTEGER NOT NULL REFERENCES terminy(id) ON DELETE CASCADE,
            jmeno     TEXT    NOT NULL,
            email     TEXT    NOT NULL,
            telefon   TEXT    NOT NULL DEFAULT '',
            poznamka  TEXT    NOT NULL DEFAULT '',
            token     TEXT    NOT NULL DEFAULT '',
            zdroj     TEXT    NOT NULL DEFAULT 'web',
            oznameno  INTEGER NOT NULL DEFAULT 1,
            pripominka INTEGER NOT NULL DEFAULT 0,
            vytvoreno TEXT    NOT NULL DEFAULT (datetime('now'))
        )");

        // Klient: jeden řádek na e-mailovou adresu. Vzniká sám při rezervaci,
        // slouží k přehledu docházky a k rozesílání novinek.
        $pdo->exec("CREATE TABLE IF NOT EXISTS klienti (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            email     TEXT    NOT NULL,
            jmeno     TEXT    NOT NULL DEFAULT '',
            telefon   TEXT    NOT NULL DEFAULT '',
            token     TEXT    NOT NULL DEFAULT '',
            novinky   INTEGER NOT NULL DEFAULT 1,     -- 0 = odhlášen z novinek
            odhlaseno TEXT    NOT NULL DEFAULT '',    -- kdy se odhlásil
            poznamka  TEXT    NOT NULL DEFAULT '',    -- interní, jen pro lektorku
            vytvoreno TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS klienti_email
                    ON klienti (email COLLATE NOCASE)');

        // Uživatelé administrace. Dřív se chodilo přes jedno sdílené heslo,
        // teď má každý vlastní účet — viz migrace níže.
        $pdo->exec("CREATE TABLE IF NOT EXISTS uzivatele (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            email      TEXT    NOT NULL,
            jmeno      TEXT    NOT NULL DEFAULT '',
            heslo      TEXT    NOT NULL,            -- otisk, ne heslo samotné
            aktivni    INTEGER NOT NULL DEFAULT 1,
            prihlasen  TEXT    NOT NULL DEFAULT '', -- naposledy
            vytvoreno  TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS uzivatele_email
                    ON uzivatele (email COLLATE NOCASE)');

        // Trvalé přihlášení do administrace („zůstat přihlášen").
        // Ukládá se jen otisk ověřovače, ze kterého se cookie zpětně nesestaví.
        $pdo->exec("CREATE TABLE IF NOT EXISTS prihlaseni (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            uzivatel_id INTEGER NOT NULL DEFAULT 0,
            selektor   TEXT    NOT NULL,
            overovac   TEXT    NOT NULL,     -- sha256 otisk
            zarizeni   TEXT    NOT NULL DEFAULT '',
            platnost   TEXT    NOT NULL,
            pouzito    TEXT    NOT NULL DEFAULT (datetime('now')),
            vytvoreno  TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
        // Předchozí ověřovač — viz over_trvale_prihlaseni().
        doplnit_sloupec($pdo, 'prihlaseni', 'predchozi', "TEXT NOT NULL DEFAULT ''");
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS prihlaseni_selektor
                    ON prihlaseni (selektor)');

        // Rozeslané newslettery — kvůli přehledu, co už odešlo.
        $pdo->exec("CREATE TABLE IF NOT EXISTS novinky (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            predmet   TEXT    NOT NULL,
            text      TEXT    NOT NULL,
            prijemcu  INTEGER NOT NULL DEFAULT 0,
            odeslano  INTEGER NOT NULL DEFAULT 0,     -- kolika se povedlo doručit
            stav      TEXT    NOT NULL DEFAULT 'rozpracovano',
            vytvoreno TEXT    NOT NULL DEFAULT (datetime('now'))
        )");

        // Štítky klientů — volné skupiny, podle kterých lze posílat novinky.
        $pdo->exec("CREATE TABLE IF NOT EXISTS stitky (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            nazev     TEXT    NOT NULL,
            vytvoreno TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS stitky_nazev ON stitky (nazev COLLATE NOCASE)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS klient_stitky (
            klient_id INTEGER NOT NULL REFERENCES klienti(id) ON DELETE CASCADE,
            stitek_id INTEGER NOT NULL REFERENCES stitky(id) ON DELETE CASCADE,
            PRIMARY KEY (klient_id, stitek_id)
        )");

        // Příjemci konkrétní novinky. Seznam se uloží při založení, takže
        // rozesílání po dávkách nikoho nevynechá ani nepošle dvakrát.
        $pdo->exec("CREATE TABLE IF NOT EXISTS novinky_prijemci (
            novinka_id INTEGER NOT NULL REFERENCES novinky(id) ON DELETE CASCADE,
            klient_id  INTEGER NOT NULL,
            stav       TEXT    NOT NULL DEFAULT 'ceka',   -- ceka / odeslano / chyba / preskoceno
            PRIMARY KEY (novinka_id, klient_id)
        )");

        // Úpravy textů webu z administrace (viz inc/texty.php).
        $pdo->exec("CREATE TABLE IF NOT EXISTS texty (
            stranka     TEXT NOT NULL,
            klic        TEXT NOT NULL,
            html        TEXT NOT NULL,
            puvodni     TEXT NOT NULL DEFAULT '',
            upraveno    TEXT NOT NULL DEFAULT (datetime('now')),
            uzivatel_id INTEGER,
            PRIMARY KEY (stranka, klic)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS texty_historie (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            stranka     TEXT NOT NULL,
            klic        TEXT NOT NULL,
            pred        TEXT,
            po          TEXT,
            puvodni     TEXT NOT NULL DEFAULT '',
            ulozeno     TEXT NOT NULL DEFAULT (datetime('now')),
            uzivatel_id INTEGER
        )");

        // Trvalá přihláška: člověk chodí na pravidelné skupinové lekce a každou
        // nově vypsanou mu systém přidá sám.
        $pdo->exec("CREATE TABLE IF NOT EXISTS trvale_prihlasky (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            jmeno     TEXT    NOT NULL,
            email     TEXT    NOT NULL,
            telefon   TEXT    NOT NULL DEFAULT '',
            token     TEXT    NOT NULL DEFAULT '',
            aktivni   INTEGER NOT NULL DEFAULT 1,
            vytvoreno TEXT    NOT NULL DEFAULT (datetime('now'))
        )");

        // Starší databáze nové sloupce nemají, doplníme je.
        // Stávající termíny zůstanou jako skupinové lekce.
        doplnit_sloupec($pdo, 'terminy', 'typ', "TEXT NOT NULL DEFAULT 'lekce'");
        doplnit_sloupec($pdo, 'terminy', 'adresa', "TEXT NOT NULL DEFAULT ''");
        doplnit_sloupec($pdo, 'terminy', 'cena', "TEXT NOT NULL DEFAULT ''");
        doplnit_sloupec($pdo, 'terminy', 'poznamka_email', "TEXT NOT NULL DEFAULT ''");
        // Opakované termíny založené najednou sdílejí identifikátor série.
        doplnit_sloupec($pdo, 'terminy', 'serie', "TEXT NOT NULL DEFAULT ''");
        // Komu novinka šla, čitelně pro přehled odeslaných.
        doplnit_sloupec($pdo, 'novinky', 'komu', "TEXT NOT NULL DEFAULT ''");
        // 0 = pravidelní účastníci o tomto termínu ještě nedostali e-mail
        doplnit_sloupec($pdo, 'terminy', 'oznameno', 'INTEGER NOT NULL DEFAULT 1');
        doplnit_sloupec($pdo, 'rezervace', 'token', "TEXT NOT NULL DEFAULT ''");
        doplnit_sloupec($pdo, 'rezervace', 'zdroj', "TEXT NOT NULL DEFAULT 'web'");
        // 0 = čeká na souhrnný e-mail o nových termínech (už se nepoužívá)
        doplnit_sloupec($pdo, 'rezervace', 'oznameno', 'INTEGER NOT NULL DEFAULT 1');
        // 0 = den před akcí se má poslat připomínkový e-mail
        doplnit_sloupec($pdo, 'rezervace', 'pripominka', 'INTEGER NOT NULL DEFAULT 0');

        // Rezervace založené před zavedením e-mailů token nemají; bez něj by
        // odkaz na zrušení v případném pozdějším e-mailu nefungoval.
        foreach ($pdo->query("SELECT id FROM rezervace WHERE token = ''") as $r) {
            $u = $pdo->prepare('UPDATE rezervace SET token = :t WHERE id = :id');
            $u->execute([':t' => novy_token(), ':id' => $r['id']]);
        }

        // Dosavadní jediné heslo do administrace převedeme na plnohodnotný
        // účet, ať se lektorka přihlásí stejným heslem jako dřív — jen nově
        // i s e-mailem. Staré heslo v nastaveni zůstává jako záloha.
        $maUzivatele = (int) $pdo->query('SELECT COUNT(*) FROM uzivatele')->fetchColumn();
        if ($maUzivatele === 0) {
            $stare = $pdo->query("SELECT hodnota FROM nastaveni WHERE klic = 'admin_hash'")->fetchColumn();
            if ($stare !== false && (string) $stare !== '') {
                $i = $pdo->prepare(
                    "INSERT OR IGNORE INTO uzivatele (email, jmeno, heslo)
                     VALUES ('info@themove.cz', 'Lenka Schwarzová', :h)"
                );
                $i->execute([':h' => $stare]);
            }
        }

        // Klienti z dosavadních rezervací — jméno a telefon bereme z té
        // poslední, ať je kartotéka hned plná a nečeká se na novou rezervaci.
        $chybejici = $pdo->query(
            "SELECT r.email, r.jmeno, r.telefon, MIN(r.vytvoreno) AS od
             FROM rezervace r
             WHERE NOT EXISTS (
                 SELECT 1 FROM klienti k WHERE k.email = r.email COLLATE NOCASE
             )
             GROUP BY r.email COLLATE NOCASE"
        );
        $vloz = $pdo->prepare(
            'INSERT OR IGNORE INTO klienti (email, jmeno, telefon, token, vytvoreno)
             VALUES (:e, :j, :t, :tok, :od)'
        );
        foreach ($chybejici as $k) {
            $posledni = $pdo->prepare(
                'SELECT jmeno, telefon FROM rezervace
                 WHERE email = :e COLLATE NOCASE ORDER BY vytvoreno DESC LIMIT 1'
            );
            $posledni->execute([':e' => $k['email']]);
            $p = $posledni->fetch() ?: $k;

            $vloz->execute([
                ':e' => $k['email'], ':j' => $p['jmeno'], ':t' => $p['telefon'],
                ':tok' => novy_token(), ':od' => $k['od'],
            ]);
        }

        // Token je klíč k odhlášení z novinek, bez něj by odkaz nefungoval.
        foreach ($pdo->query("SELECT id FROM klienti WHERE token = ''") as $k) {
            $u = $pdo->prepare('UPDATE klienti SET token = :t WHERE id = :id');
            $u->execute([':t' => novy_token(), ':id' => $k['id']]);
        }
    }

    return $pdo;
}

/** Přidá sloupec do tabulky, pokud v ní ještě není. */
function doplnit_sloupec(PDO $pdo, string $tabulka, string $sloupec, string $definice): void
{
    foreach ($pdo->query("PRAGMA table_info({$tabulka})") as $s) {
        if ($s['name'] === $sloupec) { return; }
    }
    $pdo->exec("ALTER TABLE {$tabulka} ADD COLUMN {$sloupec} {$definice}");
}

/** Náhodný token do odkazů v e-mailech (zrušení rezervace apod.). */
function novy_token(): string
{
    return bin2hex(random_bytes(16));
}

/** Základní adresa webu — do absolutních odkazů v e-mailech. */
function zakladni_url(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');

    // Na vývojovém serveru odkazujeme na localhost, jinak vždy na ostrý web.
    if (preg_match('~^(localhost|127\.0\.0\.1)(:\d+)?$~', $host)) {
        return 'http://' . $host;
    }

    return 'https://themove.cz';
}

/**
 * Druhy událostí. Klíč se ukládá do databáze, hodnota se zobrazuje.
 * Pořadí určuje i pořadí filtrů na webu.
 */
function typy_udalosti(): array
{
    return [
        'lekce'    => 'Skupinová lekce',
        'workshop' => 'Workshop',
        'seminar'  => 'Seminář',
    ];
}

/** Název druhu události; u neznámé hodnoty se vrátí skupinová lekce. */
function nazev_typu(?string $typ): string
{
    $typy = typy_udalosti();
    return $typy[(string) $typ] ?? $typy['lekce'];
}

/** Ověří, že druh události existuje, jinak vrátí výchozí. */
function overeny_typ(?string $typ): string
{
    return isset(typy_udalosti()[(string) $typ]) ? (string) $typ : 'lekce';
}

/**
 * Výchozí text poznámky do e-mailů pro daný druh akce.
 *
 * Pamatuje si naposledy použitý text zvlášť pro lekce, workshopy i semináře,
 * aby se u další akce téhož druhu nabídl sám. U skupinových lekcí má
 * zabudovaný popis cesty do sálu, dokud si lektorka nenapíše vlastní.
 */
function vychozi_poznamka(PDO $pdo, string $typ): string
{
    $s = $pdo->prepare("SELECT hodnota FROM nastaveni WHERE klic = :k");
    $s->execute([':k' => 'poznamka_email_' . overeny_typ($typ)]);
    $ulozena = $s->fetchColumn();

    if ($ulozena !== false && trim((string) $ulozena) !== '') {
        return (string) $ulozena;
    }

    if (overeny_typ($typ) === 'lekce') {
        return 'Lekce probíhají ve cvičebním sále v prvním patře DK Poklad. '
            . 'Ze vstupní haly půjdete vpravo po schodech nahoru - šatny i sál jsou potom v levé části. '
            . 'V kulturním domě funguje u vstupu recepce, tam Vás případně nasměrují.';
    }

    return '';
}

/** Zapamatuje si poznámku pro příští akci téhož druhu. Prázdnou neukládá. */
function zapamatuj_poznamku(PDO $pdo, string $typ, string $poznamka): void
{
    if (trim($poznamka) === '') { return; }

    $s = $pdo->prepare(
        "INSERT INTO nastaveni (klic, hodnota) VALUES (:k, :v)
         ON CONFLICT(klic) DO UPDATE SET hodnota = :v"
    );
    $s->execute([':k' => 'poznamka_email_' . overeny_typ($typ), ':v' => $poznamka]);
}

/** Nejvýš kolik termínů vznikne jedním opakováním a jak daleko dopředu. */
const OPAKOVANI_MAX_TERMINU = 60;
const OPAKOVANI_MAX_DNU = 366;

/** Volby opakování pro formulář v administraci. */
function frekvence_opakovani(): array
{
    return [
        ''             => 'Neopakovat',
        'tyden'        => 'Každý týden',
        '2tydny'       => 'Každé 2 týdny',
        'mesic_den'    => 'Každý měsíc ve stejný den',
        'mesic_poradi' => 'Každý měsíc ve stejný den v týdnu',
    ];
}

/**
 * Data opakovaného termínu od $od (včetně) do $do (včetně), YYYY-MM-DD.
 *
 * Měsíčně „ve stejný den" přeskočí měsíce, kde takový den není (31.).
 * Měsíčně „ve stejný den v týdnu" drží pořadí dne (2. úterý); pátý výskyt
 * (29.–31. den) se bere jako poslední takový den v měsíci.
 * Bez opakování nebo s neplatným rozsahem vrací jen $od.
 */
function opakovana_data(string $od, string $frekvence, string $do): array
{
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $od);
    $konec = DateTimeImmutable::createFromFormat('!Y-m-d', $do);
    if (!$start) { return []; }
    if (!isset(frekvence_opakovani()[$frekvence]) || $frekvence === '' || !$konec || $konec <= $start) {
        return [$start->format('Y-m-d')];
    }

    $strop = $start->modify('+' . OPAKOVANI_MAX_DNU . ' days');
    if ($konec > $strop) { $konec = $strop; }

    $den = (int) $start->format('j');
    $denTydne = (int) $start->format('N');
    $poradi = (int) ceil($den / 7);
    $posledni = $poradi === 5;   // 29.–31. den: „poslední takový den v měsíci"

    $data = [];
    for ($i = 0; count($data) < OPAKOVANI_MAX_TERMINU; $i++) {
        if ($frekvence === 'tyden' || $frekvence === '2tydny') {
            $d = $start->modify('+' . ($i * ($frekvence === 'tyden' ? 7 : 14)) . ' days');
        } else {
            $mesic = $start->modify('first day of this month')->modify("+{$i} months");
            if ($mesic > $konec) { break; }
            if ($frekvence === 'mesic_den') {
                if ($den > (int) $mesic->format('t')) { continue; }
                $d = $mesic->setDate((int) $mesic->format('Y'), (int) $mesic->format('n'), $den);
            } else {
                $kolikaty = ($denTydne - (int) $mesic->format('N') + 7) % 7 + 1;   // první takový den
                if ($posledni) {
                    while ($kolikaty + 7 <= (int) $mesic->format('t')) { $kolikaty += 7; }
                } else {
                    $kolikaty += ($poradi - 1) * 7;
                    if ($kolikaty > (int) $mesic->format('t')) { continue; }
                }
                $d = $mesic->setDate((int) $mesic->format('Y'), (int) $mesic->format('n'), $kolikaty);
            }
        }
        if ($d > $konec) { break; }
        $data[] = $d->format('Y-m-d');
    }

    return $data;
}

/** Český název dne v týdnu pro datum YYYY-MM-DD. */
function cesky_den(string $datum): string
{
    $dny = [1 => 'Pondělí', 'Úterý', 'Středa', 'Čtvrtek', 'Pátek', 'Sobota', 'Neděle'];
    $n = (int) date('N', strtotime($datum));
    return $dny[$n] ?? '';
}

/** Datum YYYY-MM-DD → „8. 9. 2026". */
function ceske_datum(string $datum): string
{
    $t = strtotime($datum);
    return date('j', $t) . '. ' . date('n', $t) . '. ' . date('Y', $t);
}

/** Datum YYYY-MM-DD → „pondělí 8. září" (do e-mailů). */
function datum_slovy(string $datum): string
{
    $mesice = [1 => 'ledna', 'února', 'března', 'dubna', 'května', 'června',
               'července', 'srpna', 'září', 'října', 'listopadu', 'prosince'];
    $t = strtotime($datum);
    $den = mb_strtolower(cesky_den($datum), 'UTF-8');

    return $den . ' ' . date('j', $t) . '. ' . $mesice[(int) date('n', $t)];
}

/** Délka termínu v minutách podle času od–do. */
function delka_minut(string $casOd, string $casDo): int
{
    $od = strtotime('2000-01-01 ' . $casOd);
    $do = strtotime('2000-01-01 ' . $casDo);
    if ($od === false || $do === false || $do <= $od) { return 0; }

    return (int) round(($do - $od) / 60);
}
