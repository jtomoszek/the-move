<?php
/**
 * THE MOVE :: uložení úprav textů z editoru na stránce (volá admin/upravy.js).
 *
 * Přijímá JSON {csrf, stranka, zmeny: {klic: obsah | null}}. Ochrana proti
 * podvrženým požadavkům: vlastní hlavička X-Texty (cizí web ji bez povolení
 * poslat nemůže), kontrola Origin a CSRF token ze session.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/prihlaseni.php';
require_once __DIR__ . '/../inc/texty.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function odpoved(int $kod, array $data): void
{
    http_response_code($kod);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_TEXTY'] ?? '') !== '1') {
    odpoved(400, ['chyba' => 'Neplatný požadavek.']);
}
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
    odpoved(400, ['chyba' => 'Neplatný původ požadavku.']);
}

spust_session();
$pdo = db();
$uzivatel = prihlaseny_uzivatel($pdo);
if (!$uzivatel) {
    odpoved(401, ['chyba' => 'Přihlášení vypršelo. Otevřete administraci v novém panelu, přihlaste se a pak dejte Uložit znovu.']);
}

$vstup = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($vstup)) {
    odpoved(400, ['chyba' => 'Neplatná data.']);
}

// Po obnovení přihlášení z dlouhodobé cookie je session nová a token
// v ní chybí; pak stačí hlavička a Origin výše a vydá se nový token.
if (!empty($_SESSION['csrf']) && !hash_equals($_SESSION['csrf'], (string) ($vstup['csrf'] ?? ''))) {
    odpoved(400, ['chyba' => 'Stránka je zastaralá. Obnovte ji prosím (změny si předtím zkopírujte).']);
}
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

$stranka = (string) ($vstup['stranka'] ?? '');
$zmeny = $vstup['zmeny'] ?? null;
if (texty_cesta($stranka) === null || !is_array($zmeny) || count($zmeny) > 500) {
    odpoved(400, ['chyba' => 'Neplatná stránka nebo změny.']);
}

try {
    $texty = texty_uloz($pdo, $stranka, $zmeny, (int) $uzivatel['id']);
} catch (Throwable $e) {
    error_log('texty-ulozit: ' . $e->getMessage());
    odpoved(500, ['chyba' => 'Uložení se nepovedlo, zkuste to prosím znovu.']);
}

odpoved(200, ['ok' => true, 'texty' => (object) $texty, 'csrf' => $_SESSION['csrf']]);
