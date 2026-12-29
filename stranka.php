<?php
/**
 * THE MOVE :: zobrazení stránky webu s úpravami textů z administrace.
 *
 * .htaccess sem posílá požadavky na *.html. Když stránka nemá žádné úpravy,
 * pošle se soubor beze změny. Při jakékoli chybě (třeba nedostupná databáze)
 * se pošle původní soubor, web tedy nikdy nespadne kvůli úpravám.
 *
 * S parametrem ?upravit=1 a přihlášením do administrace se zapne editor.
 */

declare(strict_types=1);

$stranka = (string) ($_GET['s'] ?? 'index.html');
$soubor = __DIR__ . '/' . $stranka;

if (!preg_match('/^[a-z0-9-]+\.html$/', $stranka) || !is_file($soubor)) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><meta charset="UTF-8"><title>Stránka nenalezena</title>'
       . '<p style="font-family:sans-serif;padding:2rem">Stránka nenalezena. <a href="/">Zpět na úvod</a></p>';
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
$upravy = isset($_GET['upravit']);

try {
    require __DIR__ . '/inc/texty.php';
    $html = (string) file_get_contents($soubor);

    if ($upravy) {
        require_once __DIR__ . '/inc/prihlaseni.php';
        spust_session();
        $pdo = db();
        if (!prihlaseny_uzivatel($pdo) || !isset(TEXTY_STRANKY[$stranka])) {
            header('Location: admin/index.php');
            exit;
        }
        if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo texty_pouzij($html, texty_prepisy($pdo, $stranka),
                          ['stranka' => $stranka, 'csrf' => $_SESSION['csrf']]);
        exit;
    }

    // Běžná návštěva: jen čtení, bez spouštění session a úprav databáze.
    $db = __DIR__ . '/data/themove.sqlite';
    $prepisy = [];
    if (is_file($db)) {
        $pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $prepisy = texty_prepisy($pdo, $stranka);
    }
    echo $prepisy ? texty_pouzij($html, $prepisy) : $html;
} catch (Throwable $e) {
    // Tabulka ještě neexistuje, databáze je zamčená… → původní stránka.
    if (!($e instanceof PDOException)) { error_log('stranka.php: ' . $e->getMessage()); }
    if ($upravy && !headers_sent()) { header('Cache-Control: no-store'); }
    readfile($soubor);
}
