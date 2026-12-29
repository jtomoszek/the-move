<?php
/**
 * THE MOVE :: administrace termínů.
 * Při prvním spuštění si lektorka nastaví heslo, poté spravuje
 * termíny a vidí přihlášené účastníky.
 */

declare(strict_types=1);

require __DIR__ . '/../inc/rezervace.php';
require_once __DIR__ . '/../inc/sms.php';
require __DIR__ . '/../inc/prihlaseni.php';

spust_session();

$pdo = db();
uklid_prihlaseni($pdo);

/* ---------- pomocné funkce ---------- */

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function nastaveni_get(PDO $pdo, string $klic): ?string
{
    $s = $pdo->prepare('SELECT hodnota FROM nastaveni WHERE klic = :k');
    $s->execute([':k' => $klic]);
    $v = $s->fetchColumn();
    return $v === false ? null : (string) $v;
}

function nastaveni_set(PDO $pdo, string $klic, string $hodnota): void
{
    $s = $pdo->prepare('INSERT INTO nastaveni (klic, hodnota) VALUES (:k, :v)
                        ON CONFLICT(klic) DO UPDATE SET hodnota = :v');
    $s->execute([':k' => $klic, ':v' => $hodnota]);
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_over(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400);
        exit('Neplatný formulář, vraťte se zpět a zkuste to znovu.');
    }
}

function presmeruj(string $kam = '')
{
    header('Location: index.php' . $kam);
    exit;
}

$uzivatel  = prihlaseny_uzivatel($pdo);
$prihlasen = $uzivatel !== null;
$maUcty    = (int) $pdo->query('SELECT COUNT(*) FROM uzivatele')->fetchColumn() > 0;
$chyba = '';
$zprava = '';

/* ---------- akce ---------- */

$akce = $_POST['akce'] ?? '';

// První spuštění: založení prvního účtu
if ($akce === 'zalozit_ucet' && !$maUcty) {
    $email = trim((string) ($_POST['email'] ?? ''));
    $jmeno = trim((string) ($_POST['jmeno'] ?? ''));
    $h1 = (string) ($_POST['heslo'] ?? '');
    $h2 = (string) ($_POST['heslo2'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $chyba = 'Vyplňte prosím platný e-mail.';
    } elseif (mb_strlen($h1) < 8) {
        $chyba = 'Heslo musí mít alespoň 8 znaků.';
    } elseif ($h1 !== $h2) {
        $chyba = 'Hesla se neshodují.';
    } else {
        $i = $pdo->prepare('INSERT INTO uzivatele (email, jmeno, heslo) VALUES (:e, :j, :h)');
        $i->execute([':e' => $email, ':j' => $jmeno, ':h' => password_hash($h1, PASSWORD_DEFAULT)]);
        $novy = uzivatel_podle_emailu($pdo, $email);
        if ($novy) {
            prihlas_uzivatele($pdo, $novy);
            zapamatuj_prihlaseni($pdo, (int) $novy['id']);
        }
        presmeruj();
    }
}

// Přihlášení
if ($akce === 'prihlasit' && $maUcty) {
    $email = trim((string) ($_POST['email'] ?? ''));
    $u = over_heslo($pdo, $email, (string) ($_POST['heslo'] ?? ''));
    if ($u) {
        prihlas_uzivatele($pdo, $u);
        if (!empty($_POST['zustat'])) {
            zapamatuj_prihlaseni($pdo, (int) $u['id']);
        }
        presmeruj();
    }
    sleep(1); // brzda proti zkoušení hesel
    $chyba = 'Nesprávný e-mail nebo heslo.';
}

// Odhlášení
if ($akce === 'odhlasit' && $prihlasen) {
    csrf_over();
    zapomen_prihlaseni($pdo);
    $_SESSION = [];
    session_destroy();
    presmeruj();
}

// Akce vyžadující přihlášení
if ($prihlasen && in_array($akce, ['pridat', 'upravit', 'smazat', 'smazat_serii', 'smazat_rezervaci', 'pridat_rezervaci', 'zmenit_heslo', 'zrusit_trvalou', 'odeslat_souhrny'], true)) {
    csrf_over();

    if ($akce === 'odeslat_souhrny') {
        $poslano = odesli_cekajici_souhrny($pdo, true);
        presmeruj('?ok=souhrny&pocet=' . $poslano . '#pravidelni');
    }

    if ($akce === 'pridat' || $akce === 'upravit') {
        $datum    = (string) ($_POST['datum'] ?? '');
        $casOd    = (string) ($_POST['cas_od'] ?? '');
        $casDo    = (string) ($_POST['cas_do'] ?? '');
        $misto    = trim((string) ($_POST['misto'] ?? ''));
        $adresa   = trim((string) ($_POST['adresa'] ?? ''));
        $typ      = overeny_typ($_POST['typ'] ?? null);
        $cena     = trim((string) ($_POST['cena'] ?? ''));
        $kapacita = max(1, min(100, (int) ($_POST['kapacita'] ?? 8)));
        $poznamka = trim((string) ($_POST['poznamka'] ?? ''));
        $poznamkaEmail = trim((string) ($_POST['poznamka_email'] ?? ''));
        $zverejnit = isset($_POST['zverejnit']) ? 1 : 0;

        $okDatum = preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum) === 1;
        $okCas = preg_match('/^\d{2}:\d{2}$/', $casOd) === 1 && preg_match('/^\d{2}:\d{2}$/', $casDo) === 1;

        if (!$okDatum || !$okCas || $misto === '') {
            $chyba = 'Vyplňte prosím datum, časy a místo konání.';
        } elseif ($akce === 'pridat') {
            // Nová skupinová lekce čeká na oznámení pravidelným účastníkům
            // (oznameno = 0); u workshopu a semináře se nic neoznamuje.
            // Při opakování vznikne rovnou celá série termínů se stejnými údaji.
            $frekvence = (string) ($_POST['opakovat'] ?? '');
            $doKdy = (string) ($_POST['opakovat_do'] ?? '');
            $data = opakovana_data($datum, $frekvence, $doKdy);
            $serie = count($data) > 1 ? novy_token() : '';

            $s = $pdo->prepare('INSERT INTO terminy (datum, cas_od, cas_do, misto, adresa, typ, cena, kapacita, poznamka, poznamka_email, zverejnit, oznameno, serie)
                                VALUES (:d, :od, :do, :m, :a, :typ, :c, :k, :p, :pe, :z, :ozn, :se)');
            $pdo->beginTransaction();
            foreach ($data as $d) {
                $s->execute([':d' => $d, ':od' => $casOd, ':do' => $casDo, ':m' => $misto, ':a' => $adresa,
                             ':typ' => $typ, ':c' => $cena, ':k' => $kapacita, ':p' => $poznamka,
                             ':pe' => $poznamkaEmail, ':z' => $zverejnit,
                             ':ozn' => $typ === 'lekce' ? 0 : 1, ':se' => $serie]);
            }
            $pdo->commit();
            zapamatuj_poznamku($pdo, $typ, $poznamkaEmail);
            presmeruj(count($data) > 1 ? '?ok=pridano_serie&terminu=' . count($data) : '?ok=pridano');
        } else {
            $s = $pdo->prepare('UPDATE terminy SET datum=:d, cas_od=:od, cas_do=:do, misto=:m, adresa=:a,
                                typ=:typ, cena=:c, kapacita=:k, poznamka=:p, poznamka_email=:pe, zverejnit=:z WHERE id=:id');
            $s->execute([':d' => $datum, ':od' => $casOd, ':do' => $casDo, ':m' => $misto, ':a' => $adresa,
                         ':typ' => $typ, ':c' => $cena, ':k' => $kapacita, ':p' => $poznamka,
                         ':pe' => $poznamkaEmail, ':z' => $zverejnit,
                         ':id' => (int) ($_POST['id'] ?? 0)]);
            zapamatuj_poznamku($pdo, $typ, $poznamkaEmail);
            presmeruj('?ok=upraveno');
        }
    }

    if ($akce === 'zrusit_trvalou') {
        $s = $pdo->prepare('UPDATE trvale_prihlasky SET aktivni = 0 WHERE id = :id');
        $s->execute([':id' => (int) ($_POST['id'] ?? 0)]);
        presmeruj('?ok=trvala_zrusena#pravidelni');
    }

    // Smazání termínu, případně i všech pozdějších ze stejné série
    // (dřívější zůstanou). Přihlášeným na nadcházející termíny může odejít
    // e-mail o zrušení s důvodem od lektorky.
    if ($akce === 'smazat' || $akce === 'smazat_serii') {
        $id = (int) ($_POST['id'] ?? 0);
        $ids = [$id];
        if ($akce === 'smazat_serii' || ($_POST['rozsah'] ?? '') === 'serie') {
            $t = $pdo->prepare('SELECT serie, datum FROM terminy WHERE id = :id');
            $t->execute([':id' => $id]);
            $od = $t->fetch();
            if ($od && $od['serie'] !== '') {
                $s = $pdo->prepare('SELECT id FROM terminy WHERE serie = :s AND datum >= :d');
                $s->execute([':s' => $od['serie'], ':d' => $od['datum']]);
                $ids = $s->fetchAll(PDO::FETCH_COLUMN);
            }
        }
        // Jak upozornit přihlášené: email / sms / oba / nic. Bez panelu
        // (termín bez přihlášených) se nic neposílá.
        $upozornit = (string) ($_POST['upozornit'] ?? 'nic');
        $posilatEmail = in_array($upozornit, ['email', 'oba'], true);
        $smsText = in_array($upozornit, ['sms', 'oba'], true) && sms_zapnuto($pdo)
            ? trim((string) ($_POST['sms_text'] ?? '')) : '';
        [$smazano, $emailu, $chyb, $sms, $smsChyba] = zrus_terminy($pdo, $ids, trim((string) ($_POST['duvod'] ?? '')),
                                                 $posilatEmail, $smsText);
        presmeruj('?ok=' . ($smazano > 1 ? 'smazana_serie' : 'smazano') . '&terminu=' . $smazano
                  . '&emailu=' . $emailu . ($chyb > 0 ? '&chyb=' . $chyb : '')
                  . ($smsText !== '' ? '&sms=' . $sms . ($smsChyba !== '' ? '&smschyba=' . rawurlencode($smsChyba) : '') : ''));
    }

    if ($akce === 'smazat_rezervaci') {
        $s = $pdo->prepare('DELETE FROM rezervace WHERE id = :id');
        $s->execute([':id' => (int) ($_POST['id'] ?? 0)]);
        presmeruj('?ok=rezervace_smazana#t' . (int) ($_POST['termin_id'] ?? 0));
    }

    if ($akce === 'pridat_rezervaci') {
        $jmeno = trim((string) ($_POST['jmeno'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $telefon = trim((string) ($_POST['telefon'] ?? ''));
        $terminId = (int) ($_POST['termin_id'] ?? 0);
        if ($jmeno !== '' && $terminId > 0) {
            $s = $pdo->prepare('INSERT INTO rezervace (termin_id, jmeno, email, telefon, token, zdroj)
                                VALUES (:t, :j, :e, :tel, :tok, \'rucne\')');
            $s->execute([':t' => $terminId, ':j' => $jmeno, ':e' => $email,
                         ':tel' => $telefon, ':tok' => novy_token()]);

            // Ať se i ručně přidaný účastník objeví v kartotéce.
            if ($email !== '') {
                zapis_klienta($pdo, $jmeno, $email, $telefon);
            }
        }
        presmeruj('?ok=rezervace_pridana#t' . $terminId);
    }

    if ($akce === 'zmenit_heslo') {
        $stare = (string) ($_POST['stare'] ?? '');
        $h1 = (string) ($_POST['heslo'] ?? '');
        $h2 = (string) ($_POST['heslo2'] ?? '');
        if (!password_verify($stare, (string) $uzivatel['heslo'])) {
            $chyba = 'Současné heslo není správné.';
        } elseif (mb_strlen($h1) < 8) {
            $chyba = 'Nové heslo musí mít alespoň 8 znaků.';
        } elseif ($h1 !== $h2) {
            $chyba = 'Nová hesla se neshodují.';
        } else {
            $u = $pdo->prepare('UPDATE uzivatele SET heslo = :h WHERE id = :id');
            $u->execute([':h' => password_hash($h1, PASSWORD_DEFAULT), ':id' => $uzivatel['id']]);
            // Změna hesla zruší dlouhodobá přihlášení na ostatních zařízeních.
            $d = $pdo->prepare('DELETE FROM prihlaseni WHERE uzivatel_id = :u');
            $d->execute([':u' => $uzivatel['id']]);
            zapamatuj_prihlaseni($pdo, (int) $uzivatel['id']);
            $uzivatel = uzivatel_podle_id($pdo, (int) $uzivatel['id']);
            $zprava = 'Heslo bylo změněno. Na ostatních zařízeních se budete muset přihlásit znovu.';
        }
    }
}

/* ---------- data pro výpis ---------- */

$editTermin = null;
if ($prihlasen && isset($_GET['edit'])) {
    $s = $pdo->prepare('SELECT * FROM terminy WHERE id = :id');
    $s->execute([':id' => (int) $_GET['edit']]);
    $editTermin = $s->fetch() ?: null;
}

$terminy = [];
if ($prihlasen) {
    $terminy = $pdo->query(
        "SELECT t.*, (SELECT COUNT(*) FROM rezervace r WHERE r.termin_id = t.id) AS obsazeno
         FROM terminy t
         ORDER BY (t.datum < date('now')) ASC, t.datum ASC, t.cas_od ASC"
    )->fetchAll();

    $rezervaceMap = [];
    $vsechny = $pdo->query('SELECT * FROM rezervace ORDER BY vytvoreno ASC')->fetchAll();
    foreach ($vsechny as $r) {
        $rezervaceMap[(int) $r['termin_id']][] = $r;
    }

    $pravidelni = $pdo->query(
        'SELECT * FROM trvale_prihlasky WHERE aktivni = 1 ORDER BY jmeno COLLATE NOCASE'
    )->fetchAll();

    // Oznámení o nových termínech čeká, než lektorka dovypisuje ostatní.
    $cekajici = cekajici_terminy($pdo);
    $odejdeV = '';
    if ($cekajici['terminy'] && $cekajici['posledni'] !== '') {
        $odejdeV = date('Y-m-d H:i:s', strtotime($cekajici['posledni'] . ' UTC') + PAUZA_SOUHRNU * 60);
    }
}

$okZpravy = [
    'pridano' => 'Termín byl přidán.',
    'upraveno' => 'Termín byl upraven.',
    'smazano' => 'Termín byl smazán včetně rezervací.',
    'pridano_serie' => 'Opakované termíny byly přidány.',
    'smazana_serie' => 'Termíny ze série byly smazány včetně rezervací.',
    'rezervace_smazana' => 'Rezervace byla odstraněna.',
    'rezervace_pridana' => 'Rezervace byla přidána.',
    'trvala_zrusena' => 'Odběr novinek byl vypnut.',
    'souhrny' => 'Oznámení byla rozeslána.',
];
if (isset($_GET['ok'], $okZpravy[$_GET['ok']])) {
    $zprava = $okZpravy[$_GET['ok']];
}
if (isset($_GET['terminu']) && ($_GET['ok'] ?? '') === 'pridano_serie') {
    $n = (int) $_GET['terminu'];
    $zprava = 'Přidáno ' . $n . ' ' . ($n < 5 ? 'termíny' : 'termínů') . '.';
} elseif (isset($_GET['terminu'])) {
    $n = (int) $_GET['terminu'];
    $zprava = $n === 1 ? 'Termín byl smazán včetně rezervací.'
        : 'Smazáno ' . $n . ' ' . ($n < 5 ? 'termíny' : 'termínů') . ' ze série včetně rezervací.';
}
if (isset($_GET['emailu']) && (int) $_GET['emailu'] > 0) {
    $m = (int) $_GET['emailu'];
    $zprava .= ' E-mail o zrušení odešel ' . $m . ' ' . ($m === 1 ? 'přihlášenému' : 'přihlášeným') . '.';
}
if (isset($_GET['chyb'])) {
    $zprava .= ' ' . (int) $_GET['chyb'] . ' e-mailů se nepodařilo odeslat.';
}
if (isset($_GET['sms'])) {
    $n = (int) $_GET['sms'];
    $zprava .= ' SMS: odesláno ' . $n . '.';
    if (isset($_GET['smschyba'])) {
        $zprava .= ' Problém s SMS: ' . mb_substr((string) $_GET['smschyba'], 0, 120) . '.';
    }
}
if (isset($_GET['pocet'])) {
    $pocet = (int) $_GET['pocet'];
    $zprava = $pocet === 0
        ? 'Nebylo co rozesílat — nikdo zatím neodebírá novinky, nebo žádné termíny nečekají.'
        : 'Poslali jsme oznámení o nových termínech ' . $pocet
          . ($pocet === 1 ? ' účastníkovi.' : ($pocet < 5 ? ' účastníkům.' : ' účastníkům.'));
}

$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Administrace · The Move</title>
<link href="https://api.fontshare.com/v2/css?f[]=general-sans@400,500&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Roboto+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="admin.css?v=<?= substr(md5_file(__DIR__ . '/admin.css') ?: '', 0, 8) ?>">
<link rel="icon" type="image/svg+xml" href="../assets/img/favicon.svg">
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#111111">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="The Move">
<link rel="apple-touch-icon" href="ikony/ikona-192.png">
</head>
<body>
<script>
  /* Registrace aplikace — umožní přidání na plochu telefonu. */
  if ("serviceWorker" in navigator) {
    navigator.serviceWorker.register("sw.js").catch(function () {});
  }
</script>
<div class="wrap">

<?php if (!$prihlasen): ?>

  <div class="login">
    <div class="card">
      <img class="logo" src="../assets/img/logo.webp" alt="The Move" style="margin-bottom:1.5rem">
      <?php if (!$maUcty): ?>
        <h2>Vítejte! Založte si účet</h2>
        <?php if ($chyba): ?><div class="hlaska hlaska--chyba"><?= e($chyba) ?></div><?php endif; ?>
        <form method="post">
          <input type="hidden" name="akce" value="zalozit_ucet">
          <div style="margin-bottom:1.25rem">
            <label for="u-jmeno">Vaše jméno</label>
            <input type="text" id="u-jmeno" name="jmeno" autocomplete="name" autofocus>
          </div>
          <div style="margin-bottom:1.25rem">
            <label for="u-email">E-mail (jím se budete přihlašovat)</label>
            <input type="email" id="u-email" name="email" required autocomplete="username">
          </div>
          <div style="margin-bottom:1.25rem">
            <label for="h1">Heslo (min. 8 znaků)</label>
            <input type="password" id="h1" name="heslo" required minlength="8" autocomplete="new-password">
          </div>
          <div style="margin-bottom:1.5rem">
            <label for="h2">Heslo znovu</label>
            <input type="password" id="h2" name="heslo2" required minlength="8" autocomplete="new-password">
          </div>
          <button class="btn" type="submit">Vytvořit a přihlásit se</button>
        </form>
      <?php else: ?>
        <h2>Přihlášení</h2>
        <?php if ($chyba): ?><div class="hlaska hlaska--chyba"><?= e($chyba) ?></div><?php endif; ?>
        <form method="post">
          <input type="hidden" name="akce" value="prihlasit">
          <div style="margin-bottom:1.25rem">
            <label for="p-email">E-mail</label>
            <input type="email" id="p-email" name="email" required autocomplete="username" autofocus>
          </div>
          <div style="margin-bottom:1.25rem">
            <label for="h">Heslo</label>
            <input type="password" id="h" name="heslo" required autocomplete="current-password">
          </div>
          <label class="prepinac" style="margin-bottom:1.5rem">
            <input type="checkbox" name="zustat" value="1" checked>
            Zůstat přihlášen/a na tomto zařízení
          </label>
          <button class="btn" type="submit">Přihlásit se</button>
        </form>
      <?php endif; ?>
    </div>
  </div>

<?php else: ?>

  <div class="topbar">
    <img class="logo" src="../assets/img/logo.webp" alt="The Move">
    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
      <a class="btn btn--mini" href="index.php">Termíny</a>
      <a class="btn btn--ghost btn--mini" href="klienti.php">Klienti</a>
      <a class="btn btn--ghost btn--mini" href="novinky.php">Novinky</a>
      <a class="btn btn--ghost btn--mini" href="texty.php">Texty webu</a>
      <a class="btn btn--ghost btn--mini" href="sms.php">SMS</a>
      <a class="btn btn--ghost btn--mini" href="uzivatele.php">Uživatelé</a>
      <a class="btn btn--ghost btn--mini" href="../index.html#terminy">Zobrazit web</a>
      <a class="btn btn--ghost btn--mini" href="?heslo=1">Změna hesla</a>
      <form method="post" style="display:inline">
        <input type="hidden" name="akce" value="odhlasit">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <button class="btn btn--mini" type="submit">Odhlásit</button>
      </form>
    </div>
  </div>

  <?php if ($zprava): ?><div class="hlaska"><?= e($zprava) ?></div><?php endif; ?>
  <?php if ($chyba): ?><div class="hlaska hlaska--chyba"><?= e($chyba) ?></div><?php endif; ?>

  <?php if (isset($_GET['heslo'])): ?>
    <div class="card">
      <h2>Změna hesla</h2>
      <form method="post">
        <input type="hidden" name="akce" value="zmenit_heslo">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <div class="grid">
          <div class="pole"><label>Současné heslo</label><input type="password" name="stare" required autocomplete="current-password"></div>
          <div class="pole"><label>Nové heslo</label><input type="password" name="heslo" required minlength="8" autocomplete="new-password"></div>
          <div class="pole"><label>Nové heslo znovu</label><input type="password" name="heslo2" required minlength="8" autocomplete="new-password"></div>
        </div>
        <button class="btn" type="submit">Změnit heslo</button>
        <a class="btn btn--ghost" href="index.php">Zpět</a>
      </form>
    </div>
  <?php endif; ?>

  <div class="card">
    <h2><?= $editTermin ? 'Upravit termín' : 'Přidat nový termín' ?></h2>
    <form method="post">
      <input type="hidden" name="akce" value="<?= $editTermin ? 'upravit' : 'pridat' ?>">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <?php if ($editTermin): ?><input type="hidden" name="id" value="<?= (int) $editTermin['id'] ?>"><?php endif; ?>
      <div class="grid">
        <div class="pole"><label>Datum</label>
          <input type="date" name="datum" required value="<?= e($editTermin['datum'] ?? '') ?>"></div>
        <div class="pole"><label>Od</label>
          <input type="time" name="cas_od" required value="<?= e($editTermin['cas_od'] ?? '17:30') ?>"></div>
        <div class="pole"><label>Do</label>
          <input type="time" name="cas_do" required value="<?= e($editTermin['cas_do'] ?? '18:45') ?>"></div>
        <div class="pole"><label>Kapacita</label>
          <input type="number" name="kapacita" min="1" max="100" required value="<?= e((string) ($editTermin['kapacita'] ?? 8)) ?>"></div>
      </div>
      <div class="grid">
        <div class="pole" style="grid-column:span 2"><label>Druh události</label>
          <select name="typ" required>
            <?php $vybrany = overeny_typ($editTermin['typ'] ?? null); ?>
            <?php foreach (typy_udalosti() as $klic => $nazev): ?>
              <option value="<?= e($klic) ?>" <?= $vybrany === $klic ? 'selected' : '' ?>><?= e($nazev) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="pole" style="grid-column:span 2"><label>Místo konání</label>
          <input type="text" name="misto" required value="<?= e($editTermin['misto'] ?? 'Ostrava-Poruba · Poklad') ?>"></div>
      </div>
      <div class="grid">
        <div class="pole" style="grid-column:span 3"><label>Adresa (nepovinné, jde do e-mailu)</label>
          <input type="text" name="adresa" value="<?= e($editTermin['adresa'] ?? '') ?>"></div>
        <div class="pole"><label>Cena</label>
          <?php
          // U nové události je cena předvyplněná podle druhu; při přepnutí
          // druhu ji přepíše skript níže (vlastní ceny se nedotkne).
          $cenaHodnota = $editTermin ? (string) $editTermin['cena'] : '200 Kč';
          ?>
          <input type="text" name="cena" value="<?= e($cenaHodnota) ?>"
                 data-vychozi='{"lekce":"200 Kč","workshop":"600 Kč","seminar":""}'></div>
      </div>
      <div class="grid">
        <div class="pole" style="grid-column:span 4"><label>Poznámka na web (nepovinné, zobrazí se v seznamu termínů)</label>
          <textarea name="poznamka" rows="2"><?= e($editTermin['poznamka'] ?? '') ?></textarea></div>
      </div>
      <div class="grid">
        <div class="pole" style="grid-column:span 4"><label>Poznámka do e-mailů (nepovinné, přijde v potvrzení a připomínce)</label>
          <?php
          // Ke každému druhu akce si systém pamatuje naposledy použitý text
          // a u nové akce téhož druhu ho rovnou nabídne (hlídá skript níže).
          $sablony = [];
          foreach (array_keys(typy_udalosti()) as $klicTypu) {
              $sablony[$klicTypu] = vychozi_poznamka($pdo, $klicTypu);
          }
          $poznamkaEmailHodnota = $editTermin
              ? (string) ($editTermin['poznamka_email'] ?? '')
              : $sablony[overeny_typ($editTermin['typ'] ?? 'lekce')];
          ?>
          <textarea name="poznamka_email" rows="3"
                    data-sablony="<?= e(json_encode($sablony, JSON_UNESCAPED_UNICODE)) ?>"><?= e($poznamkaEmailHodnota) ?></textarea>
          <span class="text-grey" style="display:block;margin-top:.4rem;font-size:.75rem">
            Text se uloží jako vzor pro další akci stejného druhu.
          </span></div>
      </div>
      <?php if (!$editTermin): ?>
      <div class="grid opakovani">
        <div class="pole" style="grid-column:span 2"><label>Opakovat</label>
          <select name="opakovat">
            <?php foreach (frekvence_opakovani() as $klic => $nazev): ?>
              <option value="<?= e($klic) ?>"><?= e($nazev) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="pole" style="grid-column:span 2"><label>Opakovat do (včetně)</label>
          <input type="date" name="opakovat_do"></div>
        <p class="opakovani-nahled text-grey" style="grid-column:1/-1;margin:0;font-size:.8125rem" hidden></p>
      </div>
      <?php endif; ?>
      <div style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
        <label class="prepinac" style="margin:0">
          <input type="checkbox" name="zverejnit" <?= ($editTermin['zverejnit'] ?? 1) ? 'checked' : '' ?>>
          Zobrazit na webu
        </label>
        <button class="btn" type="submit"><?= $editTermin ? 'Uložit změny' : 'Přidat termín' ?></button>
        <?php if ($editTermin): ?><a class="btn btn--ghost" href="index.php">Zrušit</a><?php endif; ?>
      </div>
    </form>
  </div>

  <div class="card" id="pravidelni">
    <h2>Chodí pravidelně</h2>

    <?php if ($cekajici['terminy']): ?>
      <div class="hlaska" style="margin-bottom:1.25rem">
        O <strong><?= count($cekajici['terminy']) ?></strong>
        <?= count($cekajici['terminy']) === 1 ? 'novém termínu' : 'nových termínech' ?>
        ještě nikdo nedostal e-mail
        <?php if ($odejdeV !== ''): ?>· odejde v <?= e(date('H:i', strtotime($odejdeV))) ?><?php endif; ?>
        <form method="post" style="display:inline;margin-left:.75rem">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="akce" value="odeslat_souhrny">
          <button class="btn btn--mini" type="submit">Odeslat hned</button>
        </form>
      </div>
    <?php endif; ?>

    <?php if (!$pravidelni): ?>
      <p class="text-grey" style="margin:0">Zatím nikdo. Kdo si v potvrzovacím e-mailu klikne na
        „Chodit na lekce pravidelně“, vybere si termíny a objeví se tady. O každé nově
        vypsané skupinové lekci pak dostane e-mail s výběrem termínů.</p>
    <?php else: ?>
      <p class="text-grey" style="margin:0 0 1.25rem">Tito lidé dostávají e-mail, kdykoli vypíšete
        nové skupinové lekce, a vybírají si z nich termíny. Oznámení odejde
        <?= (int) PAUZA_SOUHRNU ?> minut po posledním vypsaném termínu, aby dostali jeden e-mail
        se všemi najednou — nebo ho pošlete hned tlačítkem výše.</p>
      <?php foreach ($pravidelni as $p): ?>
        <div class="termin-hlava" style="padding:1rem 0;border-top:1px solid var(--line)">
          <div>
            <div class="termin-kdy"><?= e($p['jmeno']) ?></div>
            <div class="termin-misto"><?= e($p['email']) ?><?= $p['telefon'] !== '' ? ' · ' . e($p['telefon']) : '' ?></div>
          </div>
          <div class="termin-akce">
            <form method="post" style="display:inline" data-potvrdit="Opravdu vypnout?">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="akce" value="zrusit_trvalou">
              <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
              <button class="btn btn--ghost btn--mini" type="submit">Vypnout</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <h2 style="margin:2.5rem 0 1.25rem">Termíny</h2>

  <?php if (!$terminy): ?>
    <div class="card">Zatím tu nejsou žádné termíny, přidejte první výše.</div>
  <?php endif; ?>

  <?php foreach ($terminy as $t):
      $minuly = $t['datum'] < date('Y-m-d');
      $obsazeno = (int) $t['obsazeno'];
      $kapacita = (int) $t['kapacita'];
      $volno = max(0, $kapacita - $obsazeno);
      $lide = $rezervaceMap[(int) $t['id']] ?? [];
  ?>
  <div class="termin" id="t<?= (int) $t['id'] ?>" data-minuly="<?= $minuly ? 1 : 0 ?>">
    <div class="termin-hlava">
      <div>
        <div class="termin-kdy"><?= e(cesky_den($t['datum'])) ?> <?= e(ceske_datum($t['datum'])) ?> · <?= e($t['cas_od']) ?> do <?= e($t['cas_do']) ?></div>
        <div class="termin-misto"><?= e($t['misto']) ?><?= trim((string) ($t['cena'] ?? '')) !== '' ? ' · ' . e($t['cena']) : '' ?><?= $t['poznamka'] !== '' ? ' · ' . e($t['poznamka']) : '' ?></div>
      </div>
      <span class="badge badge--typ"><?= e(nazev_typu($t['typ'] ?? null)) ?></span>
      <span class="badge <?= $volno === 0 ? 'badge--plno' : 'badge--volno' ?>">
        <?= $minuly ? 'Proběhlo · ' : '' ?>Obsazeno <?= $obsazeno ?> z <?= $kapacita ?>
      </span>
      <?php if (!(int) $t['zverejnit']): ?><span class="badge badge--skryty">Skrytý</span><?php endif; ?>
      <div class="termin-akce">
        <a class="btn btn--ghost btn--mini" href="?edit=<?= (int) $t['id'] ?>">Upravit</a>
        <?php
          // Série: kolik termínů od tohoto dál a kolik lidí je na nich přihlášeno.
          $vSerii = 1; $lidiVSerii = 0; $telVSerii = 0; $terminySerie = [$t];
          if (($t['serie'] ?? '') !== '' && !$minuly) {
              $dalsi = $pdo->prepare('SELECT COUNT(DISTINCT x.id), COUNT(DISTINCT LOWER(r.email)) FROM terminy x
                                      LEFT JOIN rezervace r ON r.termin_id = x.id WHERE x.serie = :s AND x.datum >= :d');
              $dalsi->execute([':s' => $t['serie'], ':d' => $t['datum']]);
              [$vSerii, $lidiVSerii] = array_map('intval', $dalsi->fetch(PDO::FETCH_NUM));
          }
          $panel = !$minuly && ($obsazeno > 0 || $vSerii > 1);
          // Kolik lidí má telefon (pro SMS) a výchozí text SMS.
          $smsZap = $panel && sms_zapnuto($pdo);
          if ($smsZap) {
              $telefony = function (string $kde, array $p) use ($pdo): int {
                  $q = $pdo->prepare("SELECT COUNT(DISTINCT COALESCE(NULLIF(TRIM(r.telefon), ''), k.telefon))
                      FROM rezervace r JOIN terminy x ON x.id = r.termin_id
                      LEFT JOIN klienti k ON k.email = r.email COLLATE NOCASE
                      WHERE $kde AND COALESCE(NULLIF(TRIM(r.telefon), ''), k.telefon, '') != ''");
                  $q->execute($p);
                  return (int) $q->fetchColumn();
              };
              $telJeden = $telefony('x.id = ?', [(int) $t['id']]);
              if ($vSerii > 1) {
                  $telVSerii = $telefony('x.serie = ? AND x.datum >= ?', [$t['serie'], $t['datum']]);
                  $q = $pdo->prepare('SELECT * FROM terminy WHERE serie = ? AND datum >= ? ORDER BY datum');
                  $q->execute([$t['serie'], $t['datum']]);
                  $terminySerie = $q->fetchAll();
              }
          }
        ?>
        <?php if ($panel): ?>
          <button class="btn btn--ghost btn--mini" type="button" data-panel="zrusit<?= (int) $t['id'] ?>">Smazat…</button>
        <?php else: ?>
        <form method="post" data-potvrdit="Opravdu smazat?"
              title="Smaže termín<?= $obsazeno > 0 ? ' včetně ' . $obsazeno . ' rezervací' : '' ?>">
          <input type="hidden" name="akce" value="smazat">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
          <button class="btn btn--ghost btn--mini" type="submit">Smazat</button>
        </form>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($panel): ?>
    <form method="post" class="zruseni-panel" id="zrusit<?= (int) $t['id'] ?>" hidden
          data-potvrdit="Opravdu smazat?">
      <input type="hidden" name="akce" value="smazat">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
      <?php if ($vSerii > 1): ?>
        <div class="zruseni-rozsah">
          <label class="prepinac"><input type="radio" name="rozsah" value="jeden" checked> Jen tento termín</label>
          <label class="prepinac"><input type="radio" name="rozsah" value="serie"> Tento a ještě <?= $vSerii - 1 ?> ze série</label>
        </div>
      <?php endif; ?>
      <div class="zruseni-zpusob"
           data-email-jeden="<?= $obsazeno ?>" data-email-serie="<?= $lidiVSerii ?>"
           data-sms-jeden="<?= $smsZap ? $telJeden : 0 ?>" data-sms-serie="<?= $smsZap ? $telVSerii : 0 ?>">
        <label>Upozornit přihlášené</label>
        <div class="zruseni-volby">
          <label class="prepinac"><input type="radio" name="upozornit" value="email" checked> E-mail</label>
          <?php if ($smsZap): ?>
            <label class="prepinac"><input type="radio" name="upozornit" value="sms"> SMS</label>
            <label class="prepinac"><input type="radio" name="upozornit" value="oba"> E-mail + SMS</label>
          <?php endif; ?>
          <label class="prepinac"><input type="radio" name="upozornit" value="nic"> Neupozorňovat</label>
        </div>
        <p class="text-grey zruseni-kolik" style="font-size:.75rem;margin-top:.4rem"></p>
        <?php if (!$smsZap): ?>
          <p class="text-grey" style="font-size:.75rem">SMS lze zapnout v záložce <a href="sms.php">SMS</a>.</p>
        <?php endif; ?>
      </div>
      <div class="pole-email">
        <label style="margin-top:1rem">Důvod nebo vzkaz do e-mailu (nepovinné)</label>
        <textarea name="duvod" rows="3" maxlength="1000" placeholder="Například: Lekce se ze zdravotních důvodů ruší. Náhradní termín vypíšeme co nejdřív."></textarea>
      </div>
      <?php if ($smsZap): ?>
        <div class="pole-sms" hidden>
          <label style="margin-top:1rem">Text SMS</label>
          <textarea name="sms_text" rows="3" maxlength="<?= SMS_MAX_ZNAKU ?>"
                    data-jeden="<?= e(sms_bez_diakritiky(sms_text_zruseni([$t]))) ?>"
                    data-serie="<?= e(sms_bez_diakritiky(sms_text_zruseni($terminySerie))) ?>"><?= e(sms_bez_diakritiky(sms_text_zruseni([$t]))) ?></textarea>
          <p class="text-grey sms-delka" style="font-size:.75rem;margin-top:.35rem"></p>
        </div>
      <?php endif; ?>
      <div style="display:flex;gap:.75rem;margin-top:1rem;flex-wrap:wrap">
        <button class="btn btn--mini" type="submit">Smazat termín</button>
        <button class="btn btn--ghost btn--mini" type="button" data-panel="zrusit<?= (int) $t['id'] ?>">Zpět</button>
      </div>
    </form>
    <?php endif; ?>
    <details <?= count($lide) > 0 && !$minuly ? '' : '' ?>>
      <summary>Přihlášení účastníci (<?= count($lide) ?>)</summary>
      <div class="ucastnici">
        <?php if (!$lide): ?>
          <p style="color:var(--grey);font-size:.8125rem;padding:.5rem 0">Zatím nikdo.</p>
        <?php endif; ?>
        <?php foreach ($lide as $r): ?>
        <div class="ucastnik">
          <span><?= e($r['jmeno']) ?></span>
          <span class="mail"><?= e($r['email']) ?></span>
          <?php if ($r['telefon'] !== ''): ?><span class="tel"><?= e($r['telefon']) ?></span><?php endif; ?>
          <form method="post" data-potvrdit="Opravdu odstranit?" title="Odstraní rezervaci účastníka">
            <input type="hidden" name="akce" value="smazat_rezervaci">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <input type="hidden" name="termin_id" value="<?= (int) $t['id'] ?>">
            <button class="btn btn--ghost btn--mini" type="submit">Odstranit</button>
          </form>
        </div>
        <?php endforeach; ?>

        <form method="post" class="mini-form">
          <input type="hidden" name="akce" value="pridat_rezervaci">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="termin_id" value="<?= (int) $t['id'] ?>">
          <div class="pole"><label>Jméno</label><input type="text" name="jmeno" required></div>
          <div class="pole"><label>E-mail</label><input type="email" name="email"></div>
          <div class="pole"><label>Telefon</label><input type="text" name="telefon"></div>
          <button class="btn btn--mini" type="submit">Přidat ručně</button>
        </form>
      </div>
    </details>
  </div>
  <?php endforeach; ?>

  <p class="zapati">The Move :: administrace termínů. Smazáním termínu se odstraní i jeho rezervace.</p>

<?php endif; ?>

</div>

<script>
/* Dvoukrokové potvrzení místo systémového dialogu: první klik tlačítko
   „nabije" (zčervená), druhý klik akci provede. Po 5 s se samo vrátí zpět.
   Nezávisí na window.confirm, takže funguje i tam, kde jsou dialogy blokované. */
document.querySelectorAll('form[data-potvrdit]').forEach(function (form) {
  var btn = form.querySelector('button[type=submit]');
  var puvodni = btn.textContent;
  var nabito = false;
  var casovac;

  function reset() {
    nabito = false;
    btn.textContent = puvodni;
    btn.classList.remove('btn--potvrdit');
  }

  form.addEventListener('submit', function (e) {
    if (nabito) { return; }          // druhý klik: odešli
    e.preventDefault();              // první klik: jen se zeptej
    puvodni = btn.textContent;       // text se může měnit (panel zrušení)
    nabito = true;
    btn.textContent = form.dataset.potvrdit;
    btn.classList.add('btn--potvrdit');
    clearTimeout(casovac);
    casovac = setTimeout(reset, 5000);
  });

  btn.addEventListener('blur', function () { if (nabito) { setTimeout(reset, 200); } });
});

/* Panel pro smazání termínu s přihlášenými: otevřít/zavřít a přepočítat,
   kolika lidem e-mail odejde a co přesně tlačítko smaže. */
document.querySelectorAll('[data-panel]').forEach(function (b) {
  b.addEventListener('click', function () {
    var p = document.getElementById(b.dataset.panel);
    p.hidden = !p.hidden;
    if (!p.hidden) { p.querySelector('textarea').focus(); }
  });
});
document.querySelectorAll('.zruseni-panel').forEach(function (p) {
  var zpusob = p.querySelector('.zruseni-zpusob');
  var kolik = p.querySelector('.zruseni-kolik');
  var tlacitko = p.querySelector('button[type=submit]');
  var poleEmail = p.querySelector('.pole-email'), poleSms = p.querySelector('.pole-sms');
  var smsText = p.querySelector('textarea[name=sms_text]'), smsDelka = p.querySelector('.sms-delka');
  var upraveno = false;
  function bezHacku(t) { return t.normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  function volba(v) { return p.querySelector('input[name=upozornit][value=' + v + ']'); }

  function prepocet() {
    var serie = (p.querySelector('input[name=rozsah]:checked') || {}).value === 'serie';
    var nEmail = +zpusob.dataset[serie ? 'emailSerie' : 'emailJeden'];
    var nSms = +zpusob.dataset[serie ? 'smsSerie' : 'smsJeden'];

    // Bez přihlášených není koho upozornit; bez telefonů nejde SMS.
    ['email', 'sms', 'oba'].forEach(function (v) {
      var r = volba(v); if (!r) { return; }
      r.disabled = nEmail === 0 || (v !== 'email' && nSms === 0);
      if (r.disabled && r.checked) { volba('nic').checked = true; }
    });
    var m = (p.querySelector('input[name=upozornit]:checked') || {}).value || 'nic';
    var em = (m === 'email' || m === 'oba') && nEmail > 0, sm = (m === 'sms' || m === 'oba') && nSms > 0;

    kolik.textContent = nEmail === 0 ? 'Na termín není nikdo přihlášený.'
      : 'Přihlášených: ' + nEmail + (volba('sms') ? ' · s telefonem: ' + nSms : '');
    poleEmail.hidden = !em;
    poleEmail.querySelector('textarea').disabled = !em;
    if (poleSms) {
      poleSms.hidden = !sm;
      smsText.disabled = !sm;
      if (!upraveno) { smsText.value = serie ? smsText.dataset.serie : smsText.dataset.jeden; }
      var delka = bezHacku(smsText.value).length, zprav = delka <= 160 ? 1 : Math.ceil(delka / 153);
      smsDelka.textContent = delka + ' znaků · ' + zprav + ' SMS na číslo · celkem ' + (zprav * nSms) + ' SMS. Háčky a čárky se odstraní.';
    }
    tlacitko.textContent = (serie ? 'Smazat termíny' : 'Smazat termín') +
      (em && sm ? ' a poslat e-mail + SMS' : em ? ' a poslat e-mail' : sm ? ' a poslat SMS' : '');
    p.dataset.potvrdit = em || sm
      ? 'Opravdu? Odejde ' + (em ? 'e-mail (' + nEmail + ')' : '') + (em && sm ? ' a ' : '') + (sm ? 'SMS (' + nSms + ')' : '')
      : 'Opravdu smazat?';
  }
  if (smsText) { smsText.addEventListener('input', function () { upraveno = true; prepocet(); }); }
  p.addEventListener('change', prepocet);
  prepocet();
});

/* Náhled opakování: kolik termínů vznikne a kdy. Počítá stejně jako server
   (opakovana_data v inc/db.php), rozhoduje ale vždy server. */
(function () {
  var f = document.querySelector('select[name=opakovat]');
  if (!f) { return; }
  var datum = document.querySelector('input[name=datum]');
  var doKdy = document.querySelector('input[name=opakovat_do]');
  var nahled = document.querySelector('.opakovani-nahled');
  var dny = ['neděle', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota'];
  var MAX = 60, MAXDNU = 366;

  function d(s) { var c = s.split('-'); return new Date(+c[0], +c[1] - 1, +c[2]); }
  function iso(x) { return x.getFullYear() + '-' + ('0' + (x.getMonth() + 1)).slice(-2) + '-' + ('0' + x.getDate()).slice(-2); }
  function vMesici(r, m) { return new Date(r, m + 1, 0).getDate(); }

  function data(od, fr, doK) {
    var start = d(od), konec = d(doK), out = [];
    var strop = new Date(start); strop.setDate(strop.getDate() + MAXDNU);
    if (konec > strop) { konec = strop; }
    var den = start.getDate(), dt = start.getDay(), poradi = Math.ceil(den / 7);
    for (var i = 0; out.length < MAX; i++) {
      var x;
      if (fr === 'tyden' || fr === '2tydny') {
        x = new Date(start); x.setDate(den + i * (fr === 'tyden' ? 7 : 14));
      } else {
        var r = start.getFullYear(), m = start.getMonth() + i, prvni = new Date(r, m, 1);
        if (prvni > konec) { break; }
        var pocet = vMesici(prvni.getFullYear(), prvni.getMonth());
        if (fr === 'mesic_den') {
          if (den > pocet) { continue; }
          x = new Date(prvni.getFullYear(), prvni.getMonth(), den);
        } else {
          var k = (dt - prvni.getDay() + 7) % 7 + 1;
          if (poradi === 5) { while (k + 7 <= pocet) { k += 7; } }
          else { k += (poradi - 1) * 7; if (k > pocet) { continue; } }
          x = new Date(prvni.getFullYear(), prvni.getMonth(), k);
        }
      }
      if (x > konec) { break; }
      out.push(x);
    }
    return out;
  }

  function popisky() {
    if (!datum.value) { return; }
    var s = d(datum.value), poradi = Math.ceil(s.getDate() / 7);
    f.querySelector('[value=mesic_den]').textContent = 'Každý měsíc ' + s.getDate() + '. den';
    f.querySelector('[value=mesic_poradi]').textContent = 'Každý měsíc ' +
      (poradi === 5 ? 'poslední ' : poradi + '. ') + dny[s.getDay()];
    f.querySelector('[value=tyden]').textContent = 'Každý týden (' + dny[s.getDay()] + ')';
  }

  function prepocet() {
    popisky();
    var aktivni = f.value !== '';
    doKdy.required = aktivni;
    nahled.hidden = !aktivni;
    if (!aktivni) { return; }
    if (!datum.value || !doKdy.value) { nahled.textContent = 'Vyplňte datum prvního termínu a do kdy opakovat.'; return; }
    if (doKdy.value <= datum.value) { nahled.textContent = 'Datum „do" musí být po prvním termínu.'; return; }
    var seznam = data(datum.value, f.value, doKdy.value);
    var n = seznam.length;
    nahled.textContent = 'Vytvoří se ' + n + ' ' + (n < 5 ? 'termíny' : 'termínů') + ': ' +
      seznam.map(function (x) { return x.getDate() + '. ' + (x.getMonth() + 1) + '.'; }).join(', ') +
      (n >= MAX ? ' (víc najednou nejde, zbytek přidejte později)' : '');
  }

  [f, datum, doKdy].forEach(function (el) { el.addEventListener('input', prepocet); el.addEventListener('change', prepocet); });
  prepocet();
})();

/* Každý druh akce má vlastní vzor e-mailové poznámky. Při přepnutí druhu se
   nabídne ten jeho — ale jen pokud je pole prázdné nebo v něm stojí vzor
   jiného druhu. Vlastního textu se skript nedotkne. */
(function () {
  var typ = document.querySelector('select[name=typ]');
  var poznamka = document.querySelector('textarea[name=poznamka_email]');
  if (!typ || !poznamka) { return; }

  var sablony = {};
  try { sablony = JSON.parse(poznamka.dataset.sablony || '{}'); } catch (e) {}

  function jeVzor(text) {
    if (text.trim() === '') { return true; }
    for (var k in sablony) {
      if (sablony[k] && sablony[k].trim() === text.trim()) { return true; }
    }
    return false;
  }

  var cena = document.querySelector('input[name=cena]');
  var vychoziCeny = cena ? JSON.parse(cena.dataset.vychozi || '{}') : {};

  typ.addEventListener('change', function () {
    if (jeVzor(poznamka.value)) {
      poznamka.value = sablony[typ.value] || '';
    }

    // Cenu přepíšeme jen tehdy, když je prázdná nebo rovná některé výchozí —
    // ručně napsanou cenu přepínání druhů nemění.
    if (cena) {
      var hodnota = cena.value.trim();
      var jeVychozi = hodnota === '';
      for (var k in vychoziCeny) {
        if (hodnota === vychoziCeny[k]) { jeVychozi = true; }
      }
      if (jeVychozi) {
        cena.value = vychoziCeny[typ.value] || '';
      }
    }
  });
})();
</script>
</body>
</html>
