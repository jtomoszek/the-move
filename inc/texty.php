<?php
/**
 * THE MOVE :: úpravy textů webu z administrace.
 *
 * Stránky zůstávají obyčejné HTML soubory. Úpravy z administrace se ukládají
 * do databáze (tabulka texty) a stranka.php je při zobrazení stránky doplní
 * na správné místo. Díky tomu:
 *   - nahrání nové verze webu Lenčiny úpravy nepřepíše,
 *   - vyhledávače vidí upravený text přímo v HTML,
 *   - když se v kódu změní text, který Lenka upravila, její úprava se
 *     přestane používat (a v administraci je vidět, že je neplatná).
 *
 * Upravitelné jsou texty uvnitř <main>: nadpisy, odstavce, položky seznamů,
 * štítky (span.label) a texty odkazů a tlačítek. Každý dostane klíč podle
 * značky a původního obsahu (+ pořadí, když se stejný text opakuje).
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

/** Prvky, které obsahují bloky, se upravují po částech (po vnitřních prvcích). */
const TEXTY_BLOKOVE = ['div', 'p', 'ul', 'ol', 'li', 'section', 'article', 'aside', 'figure',
    'img', 'svg', 'picture', 'video', 'audio', 'iframe', 'canvas', 'form', 'input', 'button',
    'select', 'textarea', 'table', 'details', 'header', 'footer', 'nav',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'dl', 'figcaption'];
/** Textové prvky, které se upravují celé (i s tučným písmem, odkazy…). */
const TEXTY_HTML = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'summary', 'figcaption',
    'blockquote', 'dt', 'dd', 'td', 'th'];
/** Odkazy a tlačítka: upravuje se jen jejich text (ikony uvnitř zůstanou). */
const TEXTY_ODKAZY = ['a', 'button'];
const TEXTY_PRAZDNE = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link',
    'meta', 'source', 'track', 'wbr'];
/** Obsah těchto prvků se vůbec neprochází. */
const TEXTY_SUROVE = ['script', 'style', 'textarea', 'title', 'template', 'noscript', 'svg'];

const TEXTY_STRANKY = [
    'index.html'                  => 'Úvod',
    'terminy.html'                => 'Termíny',
    'jak-zacit.html'              => 'Proč začít',
    'individualni-terapie.html'   => 'Individuální terapie',
    'artists.html'                => 'Arts & sports',
    'o-lektorce.html'             => 'O lektorce',
    'ochrana-osobnich-udaju.html' => 'Ochrana osobních údajů',
];

const TEXTY_MAX_DELKA = 6000;
const TEXTY_SEO = ['_title' => 70, '_description' => 170];

function texty_cesta(string $stranka): ?string
{
    if (!isset(TEXTY_STRANKY[$stranka])) { return null; }
    $cesta = __DIR__ . '/../' . $stranka;
    return is_file($cesta) ? $cesta : null;
}

function texty_normalizuj(string $s): string
{
    return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $s)));
}

/** Viditelný text kusu HTML (bez značek, entity převedené). */
function texty_holy_text(string $html): string
{
    return texty_normalizuj(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * Najde upravitelné prvky v HTML stránky. Vrací pole podle klíče:
 *   typ      'html' (upravuje se vnitřek prvku) | 'text' (jen text odkazu/tlačítka)
 *   zac,kon  rozsah v řetězci, který se nahrazuje
 *   vlozit   pozice '>' počáteční značky (pro data-tx v režimu úprav)
 *   puvodni  původní obsah toho rozsahu
 */
function texty_prvky(string $html): array
{
    $mainOd = stripos($html, '<main');
    $mainDo = strripos($html, '</main>');
    if ($mainOd === false || $mainDo === false) { return []; }

    $delka = strlen($html);
    $pos = $mainOd;
    $zasobnik = [];
    $kandidati = [];
    $reStart = '~<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s"\'>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*(/?)>~A';

    while (true) {
        $lt = strpos($html, '<', $pos);
        if ($lt === false || $lt >= $mainDo) { break; }

        if (substr_compare($html, '<!--', $lt, 4) === 0) {
            $k = strpos($html, '-->', $lt + 4);
            $pos = $k === false ? $delka : $k + 3;
            continue;
        }

        if (preg_match('~</([a-zA-Z][a-zA-Z0-9-]*)\s*>~A', $html, $m, 0, $lt)) {
            $jmeno = strtolower($m[1]);
            for ($i = count($zasobnik) - 1; $i >= 0; $i--) {
                if ($zasobnik[$i]['tag'] === $jmeno) { break; }
            }
            if ($i >= 0) {
                while (count($zasobnik) > $i) {
                    texty_uzavri(array_pop($zasobnik), $lt, $html, $kandidati);
                }
            }
            $pos = $lt + strlen($m[0]);
            continue;
        }

        if (preg_match($reStart, $html, $m, 0, $lt)) {
            $jmeno = strtolower($m[1]);
            $konecZnacky = $lt + strlen($m[0]);
            $n = count($zasobnik);
            if ($n > 0 && $zasobnik[$n - 1]['prvniDite'] === null) {
                $zasobnik[$n - 1]['prvniDite'] = $lt;
            }
            if (in_array($jmeno, TEXTY_BLOKOVE, true) || in_array($jmeno, TEXTY_SUROVE, true)) {
                foreach ($zasobnik as &$f) { $f['blok'] = true; }
                unset($f);
            }
            if (in_array($jmeno, TEXTY_SUROVE, true)) {
                $k = stripos($html, '</' . $jmeno, $konecZnacky);
                $k = $k === false ? false : strpos($html, '>', $k);
                $pos = $k === false ? $delka : $k + 1;
                continue;
            }
            if ($m[3] === '/' || in_array($jmeno, TEXTY_PRAZDNE, true)) {
                $pos = $konecZnacky;
                continue;
            }
            $zasobnik[] = ['tag' => $jmeno, 'od' => $lt, 'konecZnacky' => $konecZnacky,
                           'atributy' => $m[2], 'blok' => false, 'prvniDite' => null];
            $pos = $konecZnacky;
            continue;
        }

        $pos = $lt + 1;
    }

    // Vnořené kandidáty zahodit: upravuje se vždy ten vnější
    // (odkaz v odstavci se upravuje s odstavcem).
    usort($kandidati, fn ($a, $b) => $a['od'] <=> $b['od']);
    $vysledek = [];
    $drzene = [];
    $pocty = [];
    foreach ($kandidati as $c) {
        foreach ($drzene as $d) {
            if ($c['od'] > $d['od'] && $c['do'] <= $d['do']) { continue 2; }
        }
        $drzene[] = $c;
        $zaklad = $c['tag'] . '-' . substr(md5($c['tag'] . '|' . $c['typ'] . '|' . texty_normalizuj($c['puvodni'])), 0, 10);
        $pocty[$zaklad] = ($pocty[$zaklad] ?? 0) + 1;
        $klic = $zaklad . ($pocty[$zaklad] > 1 ? '-' . $pocty[$zaklad] : '');
        $vysledek[$klic] = $c;
    }
    return $vysledek;
}

/** Při zavření prvku rozhodne, jestli je upravitelný. */
function texty_uzavri(array $f, int $konec, string $html, array &$kandidati): void
{
    $tag = $f['tag'];
    $vnitrek = substr($html, $f['konecZnacky'], $konec - $f['konecZnacky']);
    if (texty_holy_text($vnitrek) === '' || $f['blok']) { return; }

    $tridy = preg_match('~\bclass\s*=\s*["\']([^"\']*)~', $f['atributy'], $m) ? ' ' . $m[1] . ' ' : '';
    $jeStitek = $tag === 'span' && preg_match('~[\s-](label|tag)\s~', $tridy);
    $jeOdkaz = in_array($tag, TEXTY_ODKAZY, true) || ($tag === 'span' && strpos($tridy, ' link-arrow ') !== false);
    if (in_array($tag, TEXTY_HTML, true) || $jeStitek) {
        $kandidati[] = ['typ' => 'html', 'tag' => $tag, 'od' => $f['od'], 'do' => $konec,
                        'vlozit' => $f['konecZnacky'] - 1, 'zac' => $f['konecZnacky'], 'kon' => $konec,
                        'puvodni' => $vnitrek];
        return;
    }

    if ($jeOdkaz) {
        // Jen text před první vnořenou značkou (ikona, šipka…).
        $doTextu = $f['prvniDite'] ?? $konec;
        $kus = substr($html, $f['konecZnacky'], $doTextu - $f['konecZnacky']);
        if (texty_holy_text($kus) === '') { return; }
        $zac = $f['konecZnacky'] + (strlen($kus) - strlen(ltrim($kus)));
        $kon = $doTextu - (strlen($kus) - strlen(rtrim($kus)));
        $kandidati[] = ['typ' => 'text', 'tag' => $tag, 'od' => $f['od'], 'do' => $konec,
                        'vlozit' => null, 'zac' => $zac, 'kon' => $kon,
                        'puvodni' => substr($html, $zac, $kon - $zac)];
    }
}

/* ---------- Čištění vstupu z editoru ---------- */

/** Text bez značek, připravený do HTML (entity escapované). */
function texty_cisti_text(string $s, int $max = 300): string
{
    $t = texty_normalizuj(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return htmlspecialchars(mb_substr($t, 0, $max), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** Pevné mezery za jednopísmennými předložkami a spojkami (v Ostravě, k lékaři). */
function texty_typografie(string $t): string
{
    $t = str_replace("\u{00A0}", ' ', $t);
    for ($i = 0; $i < 2; $i++) {
        $t = (string) preg_replace('/(^|[\s(„])([vkszouaiVKSZOUAI]) (?=\S)/u', "\$1\$2\u{00A0}", $t);
    }
    return $t;
}

/**
 * Vyčistí HTML z editoru: povolí jen tučné, kurzívu, odkazy, zalomení
 * a spany s třídou (žlutá barva, řádky animovaných nadpisů).
 */
function texty_cisti_html(string $html): string
{
    $html = mb_substr($html, 0, TEXTY_MAX_DELKA);
    $d = new DOMDocument('1.0', 'UTF-8');
    $staryStav = libxml_use_internal_errors(true);
    $d->loadHTML('<?xml encoding="UTF-8"?><div>' . $html . '</div>',
                 LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($staryStav);

    $koren = $d->getElementsByTagName('div')->item(0);
    if (!$koren) { return ''; }
    $vysledek = texty_serializuj($koren);
    // Prázdné značky a koncové zalomení po editoru pryč.
    $vysledek = (string) preg_replace('~<(strong|em|span|small|sup|sub)(\s[^>]*)?>\s*</\1>~u', '', $vysledek);
    $vysledek = (string) preg_replace('~(\s*<br>)+\s*$~u', '', $vysledek);
    return trim($vysledek);
}

function texty_serializuj(DOMNode $uzel): string
{
    $ven = '';
    foreach ($uzel->childNodes as $dite) {
        if ($dite instanceof DOMText) {
            $ven .= htmlspecialchars(texty_typografie($dite->nodeValue ?? ''), ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
            continue;
        }
        if (!$dite instanceof DOMElement) { continue; }

        $tag = strtolower($dite->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'img', 'video',
                            'audio', 'form', 'input', 'button', 'select', 'textarea', 'template'], true)) {
            continue;
        }
        $tag = ['b' => 'strong', 'i' => 'em'][$tag] ?? $tag;
        if ($tag === 'br') { $ven .= '<br>'; continue; }
        if ($tag === 'div' || $tag === 'p') {
            // Enter v některých prohlížečích vkládá <div>: z toho nový řádek.
            $vnitrek = texty_serializuj($dite);
            $ven .= ($ven !== '' && trim(strip_tags($vnitrek)) !== '' ? '<br>' : '') . $vnitrek;
            continue;
        }
        if (!in_array($tag, ['strong', 'em', 'a', 'span', 'small', 'sup', 'sub'], true)) {
            $ven .= texty_serializuj($dite);
            continue;
        }

        $atributy = '';
        foreach ($dite->attributes ?? [] as $a) {
            $jmeno = strtolower($a->name);
            $hodnota = trim($a->value);
            if ($jmeno === 'class') {
                $tridy = array_filter(preg_split('/\s+/', $hodnota) ?: [],
                    fn ($t) => $t !== '' && !in_array($t, ['is-visible', 'ltr', 'ltr-heading'], true)
                               && preg_match('/^[a-z0-9_-]+$/i', $t));
                if ($tridy) { $atributy .= ' class="' . htmlspecialchars(implode(' ', $tridy), ENT_QUOTES) . '"'; }
            } elseif ($jmeno === 'style') {
                if (preg_match('/^[\s\w\-:;.,%#]*$/u', $hodnota) && stripos($hodnota, 'expression') === false) {
                    $atributy .= ' style="' . htmlspecialchars($hodnota, ENT_QUOTES) . '"';
                }
            } elseif ($jmeno === 'href' && $tag === 'a') {
                if (preg_match('~^(https?://|mailto:|tel:|#|/|[a-z0-9-]+\.html)~i', $hodnota)) {
                    $atributy .= ' href="' . htmlspecialchars($hodnota, ENT_QUOTES) . '"';
                }
            } elseif ($tag === 'a' && $jmeno === 'target' && $hodnota === '_blank') {
                $atributy .= ' target="_blank" rel="noopener"';
            }
        }
        $vnitrek = texty_serializuj($dite);
        // Span bez třídy a stylu (třeba po animaci) nemá smysl držet.
        // Výjimka: vnitřní span řádku animovaného nadpisu (.mask-line > span).
        $rodic = $dite->parentNode;
        $vRadku = $rodic instanceof DOMElement && preg_match('/\bmask-line\b/', $rodic->getAttribute('class'));
        if ($tag === 'span' && $atributy === '' && !$vRadku) { $ven .= $vnitrek; continue; }
        $ven .= '<' . $tag . $atributy . '>' . $vnitrek . '</' . $tag . '>';
    }
    return $ven;
}

/* ---------- Titulek a popis pro vyhledávače ---------- */

function texty_seo_puvodni(string $html, string $klic): string
{
    if ($klic === '_title') {
        return preg_match('~<title>(.*?)</title>~s', $html, $m) ? trim($m[1]) : '';
    }
    return preg_match('~<meta name="description" content="([^"]*)"~', $html, $m) ? $m[1] : '';
}

function texty_pouzij_seo(string $html, array $prepisy): string
{
    $puvodniTitle = texty_seo_puvodni($html, '_title');
    $puvodniPopis = texty_seo_puvodni($html, '_description');
    $nahrad = function (string $html, string $vzor, string $hodnota): string {
        return (string) preg_replace_callback($vzor, fn ($m) => $m[1] . $hodnota . $m[2], $html, 1);
    };
    if (isset($prepisy['_title'])) {
        $t = $prepisy['_title'];
        $html = $nahrad($html, '~(<title>).*?(</title>)~s', $t);
        $html = $nahrad($html, '~(<meta property="og:title" content=")' . preg_quote($puvodniTitle, '~') . '(")~', $t);
    }
    if (isset($prepisy['_description'])) {
        $t = $prepisy['_description'];
        $html = $nahrad($html, '~(<meta name="description" content=")[^"]*(")~', $t);
        $html = $nahrad($html, '~(<meta property="og:description" content=")' . preg_quote($puvodniPopis, '~') . '(")~', $t);
    }
    return $html;
}

/** Strukturovaná data s otázkami (FAQPage) srovná s textem na stránce. */
function texty_obnov_faq(string $html): string
{
    if (strpos($html, '"FAQPage"') === false) { return $html; }
    preg_match_all('~<button class="faq-question"[^>]*>(.*?)<span class="faq-icon"~s', $html, $otazky);
    preg_match_all('~<div class="faq-answer">(.*?)</div>~s', $html, $odpovedi);
    if (!$otazky[1] || count($otazky[1]) !== count($odpovedi[1])) { return $html; }

    return (string) preg_replace_callback('~(<script type="application/ld\+json">)(.*?)(</script>)~s',
        function ($m) use ($otazky, $odpovedi) {
            if (strpos($m[2], '"FAQPage"') === false) { return $m[0]; }
            $data = json_decode($m[2], true);
            if (!is_array($data)) { return $m[0]; }
            $vGrafu = isset($data['@graph']);
            $uzly = $vGrafu ? $data['@graph'] : [$data];
            foreach ($uzly as &$uzel) {
                if (($uzel['@type'] ?? '') !== 'FAQPage' || count($uzel['mainEntity'] ?? []) !== count($otazky[1])) { continue; }
                foreach ($uzel['mainEntity'] as $i => &$q) {
                    $q['name'] = texty_holy_text($otazky[1][$i]);
                    $q['acceptedAnswer']['text'] = texty_holy_text($odpovedi[1][$i]);
                }
                unset($q);
            }
            unset($uzel);
            if ($vGrafu) { $data['@graph'] = $uzly; } else { $data = $uzly[0]; }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG);
            return $json === false ? $m[0] : $m[1] . "\n" . $json . "\n  " . $m[3];
        }, $html);
}

/* ---------- Sestavení stránky ---------- */

/**
 * Doplní úpravy do HTML stránky. S $editor (pole s csrf a stránkou) navíc
 * označí upravitelné prvky a připojí editor.
 */
function texty_pouzij(string $html, array $prepisy, ?array $editor = null): string
{
    $prvky = texty_prvky($html);
    $puvodniTitle = texty_seo_puvodni($html, '_title');
    $puvodniPopis = texty_seo_puvodni($html, '_description');
    $zasahy = [];   // [pozice, délka k nahrazení, nový text]
    $pouzito = false;

    foreach ($prvky as $klic => $p) {
        $obsah = $prepisy[$klic] ?? null;
        if ($obsah !== null) { $pouzito = true; }
        if ($editor !== null) {
            $upr = $obsah !== null ? ' data-tx-upraveno' : '';
            if ($p['typ'] === 'html') {
                $zasahy[] = [$p['vlozit'], 0, ' data-tx="' . $klic . '"' . $upr];
                $zasahy[] = [$p['zac'], $p['kon'] - $p['zac'], $obsah ?? $p['puvodni']];
            } else {
                $zasahy[] = [$p['zac'], $p['kon'] - $p['zac'],
                    '<span data-tx="' . $klic . '" data-tx-typ="text"' . $upr . '>' . ($obsah ?? $p['puvodni']) . '</span>'];
            }
        } elseif ($obsah !== null) {
            $zasahy[] = [$p['zac'], $p['kon'] - $p['zac'], $obsah];
        }
    }

    usort($zasahy, fn ($a, $b) => $b[0] <=> $a[0]);
    foreach ($zasahy as [$pozice, $delka, $novy]) {
        $html = substr_replace($html, $novy, $pozice, $delka);
    }

    $seo = array_intersect_key($prepisy, TEXTY_SEO);
    if ($seo) { $html = texty_pouzij_seo($html, $seo); }
    if ($pouzito) { $html = texty_obnov_faq($html); }

    if ($editor !== null) {
        $puvodni = [];
        foreach ($prvky as $klic => $p) {
            $puvodni[$klic] = $p['typ'] === 'html'
                ? $p['puvodni']
                : html_entity_decode($p['puvodni'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $nastaveni = [
            'stranka'  => $editor['stranka'],
            'nazev'    => TEXTY_STRANKY[$editor['stranka']] ?? $editor['stranka'],
            'csrf'     => $editor['csrf'],
            'puvodni'  => $puvodni,
            'seo'      => [
                'title'              => html_entity_decode($prepisy['_title'] ?? $puvodniTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'description'        => html_entity_decode($prepisy['_description'] ?? $puvodniPopis, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'puvodniTitle'       => html_entity_decode($puvodniTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'puvodniDescription' => html_entity_decode($puvodniPopis, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ],
        ];
        $verze = fn ($f) => substr((string) md5_file(__DIR__ . '/../admin/' . $f), 0, 8);
        $html = (string) preg_replace('~<html\b~', '<html data-upravy', $html, 1);
        $html = str_replace('</head>',
            '<meta name="robots" content="noindex, nofollow">' . "\n"
            . '<link rel="stylesheet" href="admin/upravy.css?v=' . $verze('upravy.css') . '">' . "\n</head>", $html);
        $html = str_replace('</body>',
            '<script>window.TEXTY = ' . json_encode($nastaveni, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>' . "\n"
            . '<script src="admin/upravy.js?v=' . $verze('upravy.js') . '"></script>' . "\n</body>", $html);
    }
    return $html;
}

/* ---------- Databáze ---------- */

/** Úpravy jedné stránky: klíč => HTML. */
function texty_prepisy(PDO $pdo, string $stranka): array
{
    $s = $pdo->prepare('SELECT klic, html FROM texty WHERE stranka = ?');
    $s->execute([$stranka]);
    return $s->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
}

/**
 * Uloží změny z editoru. $zmeny: klíč => nový obsah, nebo null = vrátit
 * původní. Vrací, co se má v editoru zobrazit: klíč => [zobrazit, upraveno].
 */
function texty_uloz(PDO $pdo, string $stranka, array $zmeny, int $uzivatelId): array
{
    $cesta = texty_cesta($stranka);
    if ($cesta === null) { return []; }
    $html = (string) file_get_contents($cesta);
    $prvky = texty_prvky($html);
    $stavajici = texty_prepisy($pdo, $stranka);
    $vysledek = [];

    $zapis = $pdo->prepare("INSERT OR REPLACE INTO texty (stranka, klic, html, puvodni, upraveno, uzivatel_id)
                            VALUES (?, ?, ?, ?, datetime('now'), ?)");
    $smaz = $pdo->prepare('DELETE FROM texty WHERE stranka = ? AND klic = ?');
    $historie = $pdo->prepare("INSERT INTO texty_historie (stranka, klic, pred, po, puvodni, uzivatel_id)
                               VALUES (?, ?, ?, ?, ?, ?)");

    $pdo->beginTransaction();
    foreach ($zmeny as $klic => $hodnota) {
        $klic = (string) $klic;
        if ($hodnota !== null && !is_string($hodnota)) { continue; }

        if (isset(TEXTY_SEO[$klic])) {
            $typ = 'text';
            $puvodni = texty_seo_puvodni($html, $klic);
            $cisty = $hodnota === null ? null : texty_cisti_text($hodnota, TEXTY_SEO[$klic] + 30);
        } elseif (isset($prvky[$klic])) {
            $typ = $prvky[$klic]['typ'];
            $puvodni = $prvky[$klic]['puvodni'];
            $cisty = $hodnota === null ? null
                : ($typ === 'html' ? texty_cisti_html($hodnota) : texty_cisti_text($hodnota));
        } else {
            continue;   // prvek už na stránce není
        }

        // Prázdný text nebo text shodný s původním = žádná úprava.
        if ($cisty !== null && (texty_holy_text($cisty) === ''
            || texty_normalizuj($cisty) === texty_normalizuj($puvodni)
            || ($typ === 'text' && texty_holy_text($cisty) === texty_holy_text($puvodni)))) {
            $cisty = null;
        }

        $pred = $stavajici[$klic] ?? null;
        if ($cisty !== $pred) {
            if ($cisty === null) {
                $smaz->execute([$stranka, $klic]);
            } else {
                $zapis->execute([$stranka, $klic, $cisty, $puvodni, $uzivatelId]);
            }
            $historie->execute([$stranka, $klic, $pred, $cisty, $puvodni, $uzivatelId]);
        }

        $zobrazit = $cisty ?? $puvodni;
        $vysledek[$klic] = [
            'zobrazit' => $typ === 'html' ? $zobrazit : html_entity_decode($zobrazit, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'upraveno' => $cisty !== null,
        ];
    }
    $pdo->commit();
    return $vysledek;
}

/** Úpravy, které už nesedí na žádný prvek stránky (text se mezitím změnil v kódu). */
function texty_neplatne(PDO $pdo): array
{
    $neplatne = [];
    foreach (array_keys(TEXTY_STRANKY) as $stranka) {
        $cesta = texty_cesta($stranka);
        if ($cesta === null) { continue; }
        $prvky = texty_prvky((string) file_get_contents($cesta));
        $s = $pdo->prepare('SELECT * FROM texty WHERE stranka = ?');
        $s->execute([$stranka]);
        foreach ($s->fetchAll() as $r) {
            if (!isset($prvky[$r['klic']]) && !isset(TEXTY_SEO[$r['klic']])) { $neplatne[] = $r; }
        }
    }
    return $neplatne;
}
