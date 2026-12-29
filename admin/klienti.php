<?php
/**
 * THE MOVE :: kartotéka klientů a docházka.
 */

declare(strict_types=1);

$nadpisStranky = 'Klienti';
$aktivniZalozka = 'klienti';
require __DIR__ . '/hlava.php';

/* ---------- akce ---------- */

$zprava = '';
$chyba = '';
$konflikt = 0;
$akce = (string) ($_POST['akce'] ?? '');

if ($akce !== '') {
    csrf_over();

    if ($akce === 'poznamka') {
        $s = $pdo->prepare('UPDATE klienti SET poznamka = :p WHERE id = :id');
        $s->execute([':p' => trim((string) ($_POST['poznamka'] ?? '')), ':id' => (int) ($_POST['id'] ?? 0)]);
        header('Location: klienti.php?klient=' . (int) ($_POST['id'] ?? 0) . '&ok=poznamka');
        exit;
    }

    $id = (int) ($_POST['id'] ?? 0);
    $udaje = fn () => [trim((string) ($_POST['jmeno'] ?? '')), trim((string) ($_POST['email'] ?? '')),
                       trim((string) ($_POST['telefon'] ?? ''))];

    if ($akce === 'upravit') {
        [$jmeno, $email, $telefon] = $udaje();
        $v = uloz_klienta($pdo, $id, $jmeno, $email, $telefon);
        if ($v['chyba'] === '') {
            nastav_stitky_klienta($pdo, $id, (array) ($_POST['stitky'] ?? []), (string) ($_POST['novy_stitek'] ?? ''));
            header('Location: klienti.php?klient=' . $id . '&ok=upraveno');
            exit;
        }
        $chyba = $v['chyba'];
        $konflikt = $v['konflikt'];
        $_GET['klient'] = (string) $id;
    }

    if ($akce === 'sloucit') {
        $do = (int) ($_POST['do'] ?? 0);
        if (sluc_klienty($pdo, $id, $do)) {
            header('Location: klienti.php?klient=' . $do . '&ok=slouceno');
            exit;
        }
        $chyba = 'Klienty se nepodařilo sloučit.';
    }

    if ($akce === 'pridat') {
        [$jmeno, $email, $telefon] = $udaje();
        [$noveId, $chyba] = pridej_klienta($pdo, $jmeno, $email, $telefon, !empty($_POST['novinky']));
        if ($chyba === '') {
            nastav_stitky_klienta($pdo, $noveId, [], (string) ($_POST['novy_stitek'] ?? ''));
            header('Location: klienti.php?klient=' . $noveId . '&ok=pridano');
            exit;
        }
        $konflikt = $noveId;
    }

    if ($akce === 'stitky_hromadne') {
        $stitekId = (int) ($_POST['stitek'] ?? 0);
        if ($stitekId === 0) { $stitekId = stitek_podle_nazvu($pdo, (string) ($_POST['novy_stitek'] ?? '')); }
        $vybrani = (array) ($_POST['vybrani'] ?? []);
        $pridat = ($_POST['smer'] ?? '') !== 'odebrat';
        if ($stitekId > 0 && $vybrani) {
            $n = hromadne_stitky($pdo, $vybrani, $stitekId, $pridat);
            header('Location: klienti.php?ok=' . ($pridat ? 'stitek_pridan' : 'stitek_odebran') . '&pocet=' . $n);
            exit;
        }
        uklid_stitku($pdo);
        $chyba = $vybrani ? 'Vyberte nebo napište štítek.' : 'Zaškrtněte v seznamu aspoň jednoho klienta.';
    }

    if ($akce === 'novinky_zap' || $akce === 'novinky_vyp') {
        $s = $pdo->prepare(
            $akce === 'novinky_zap'
                ? "UPDATE klienti SET novinky = 1, odhlaseno = '' WHERE id = :id"
                : "UPDATE klienti SET novinky = 0, odhlaseno = datetime('now') WHERE id = :id"
        );
        $s->execute([':id' => (int) ($_POST['id'] ?? 0)]);
        header('Location: klienti.php?klient=' . (int) ($_POST['id'] ?? 0) . '&ok=novinky');
        exit;
    }
}

if (isset($_GET['ok'])) {
    $pocet = (int) ($_GET['pocet'] ?? 0);
    $zprava = [
        'poznamka' => 'Poznámka byla uložena.',
        'novinky' => 'Odběr novinek byl změněn.',
        'upraveno' => 'Údaje klienta byly uloženy.',
        'slouceno' => 'Klienti byli sloučeni do jednoho.',
        'pridano' => 'Klient byl přidán.',
        'stitek_pridan' => 'Štítek přidán ' . $pocet . ' ' . ($pocet === 1 ? 'klientovi' : 'klientům') . '.',
        'stitek_odebran' => 'Štítek odebrán ' . $pocet . ' ' . ($pocet === 1 ? 'klientovi' : 'klientům') . '.',
    ][$_GET['ok']] ?? '';
}

/* ---------- data ---------- */

// Export do CSV pro hromadné rozesílání jinde.
if (isset($_GET['export'])) {
    ob_end_clean();   // zahodit hlavičku stránky, do souboru nepatří
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="klienti-the-move-' . date('Y-m-d') . '.csv"');
    $vystup = fopen('php://output', 'w');
    fprintf($vystup, chr(0xEF) . chr(0xBB) . chr(0xBF));   // BOM kvůli Excelu
    fputcsv($vystup, ['Jméno', 'E-mail', 'Telefon', 'Absolvoval', 'Přihlášen',
                      'První návštěva', 'Poslední návštěva', 'Novinky', 'Štítky', 'Poznámka'], ';', '"', '\\');
    foreach (klienti_prehled($pdo, '', 'jmeno') as $k) {
        fputcsv($vystup, [
            $k['jmeno'], $k['email'], $k['telefon'],
            $k['absolvoval'], $k['prihlasen'],
            $k['prvni_navsteva'] ? ceske_datum($k['prvni_navsteva']) : '',
            $k['posledni_navsteva'] ? ceske_datum($k['posledni_navsteva']) : '',
            (int) $k['novinky'] === 1 ? 'ano' : 'ne',
            str_replace('|', ', ', (string) $k['stitky']),
            $k['poznamka'],
        ], ';', '"', '\\');
    }
    fclose($vystup);
    exit;
}

$hledat = trim((string) ($_GET['hledat'] ?? ''));
$razeni = (string) ($_GET['razeni'] ?? 'posledni');
$filtrStitek = (int) ($_GET['stitek'] ?? 0);
$klientId = (int) ($_GET['klient'] ?? 0);

$statistiky = klienti_statistiky($pdo);
$vsechnyStitky = stitky_vsechny($pdo);
$klienti = klienti_prehled($pdo, $hledat, $razeni, null, $filtrStitek ?: null);
$stitkyDetailu = $klientId > 0 ? stitky_klienta($pdo, $klientId) : [];
$konfliktKlient = $konflikt > 0 ? klient_detail($pdo, $konflikt) : null;
$detail = $klientId > 0 ? klient_detail($pdo, $klientId) : null;
$historie = $detail ? klient_rezervace($pdo, (string) $detail['email']) : [];
?>

  <?php if ($zprava !== ''): ?><div class="hlaska"><?= e($zprava) ?></div><?php endif; ?>
  <?php if ($chyba !== ''): ?>
    <div class="hlaska hlaska--chyba"><?= e($chyba) ?>
      <?php if ($konfliktKlient && $akce === 'pridat'): ?>
        <a href="klienti.php?klient=<?= (int) $konfliktKlient['id'] ?>">Otevřít klienta <?= e($konfliktKlient['jmeno']) ?></a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if ($konfliktKlient && $akce === 'upravit' && $detail): ?>
    <div class="card">
      <h2>Sloučit s klientem <?= e($konfliktKlient['jmeno'] !== '' ? $konfliktKlient['jmeno'] : $konfliktKlient['email']) ?>?</h2>
      <p class="text-grey" style="margin-bottom:1.25rem">
        E-mail <strong><?= e($konfliktKlient['email']) ?></strong> už v kartotéce má
        <a href="klienti.php?klient=<?= (int) $konfliktKlient['id'] ?>"><?= e($konfliktKlient['jmeno']) ?></a>
        (<?= (int) $konfliktKlient['absolvoval'] ?> lekcí). Jde-li o stejného člověka, sloučením vznikne jeden záznam
        s tímto e-mailem: rezervace, pravidelná přihláška, štítky i poznámka se přenesou.
        Novinky zůstanou zapnuté jen tehdy, když je odebíraly oba záznamy.
      </p>
      <form method="post" data-potvrdit="Opravdu sloučit?">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="akce" value="sloucit">
        <input type="hidden" name="id" value="<?= (int) $detail['id'] ?>">
        <input type="hidden" name="do" value="<?= (int) $konfliktKlient['id'] ?>">
        <button class="btn" type="submit">Sloučit do jednoho klienta</button>
        <a class="btn btn--ghost" href="klienti.php?klient=<?= (int) $detail['id'] ?>">Nechat být</a>
      </form>
    </div>
  <?php endif; ?>

  <?php if ($detail): ?>
    <!-- ===== detail klienta ===== -->
    <div class="card">
      <a class="btn btn--ghost btn--mini" href="klienti.php" style="float:right">Zpět na seznam</a>
      <h2><?= e($detail['jmeno'] !== '' ? $detail['jmeno'] : $detail['email']) ?></h2>

      <div class="grid" style="margin-bottom:1.5rem">
        <div class="pole"><label>E-mail</label>
          <a href="mailto:<?= e($detail['email']) ?>"><?= e($detail['email']) ?></a></div>
        <div class="pole"><label>Telefon</label>
          <?= $detail['telefon'] !== '' ? '<a href="tel:' . e($detail['telefon']) . '">' . e($detail['telefon']) . '</a>' : '<span class="text-grey">neuveden</span>' ?></div>
        <div class="pole"><label>V evidenci od</label>
          <?= e(ceske_datum(substr((string) $detail['vytvoreno'], 0, 10))) ?></div>
        <div class="pole"><label>Novinky</label>
          <?php if ((int) $detail['novinky'] === 1): ?>
            odebírá
          <?php else: ?>
            <span class="text-grey">odhlášen<?= $detail['odhlaseno'] !== '' ? ' ' . e(ceske_datum(substr((string) $detail['odhlaseno'], 0, 10))) : '' ?></span>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($stitkyDetailu): ?>
        <div style="margin:-.5rem 0 1.5rem">
          <?php foreach ($vsechnyStitky as $st): if (in_array((int) $st['id'], $stitkyDetailu, true)): ?>
            <a class="znacka" style="margin:0 .4rem 0 0" href="klienti.php?stitek=<?= (int) $st['id'] ?>"><?= e($st['nazev']) ?></a>
          <?php endif; endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="dlazdice">
        <div class="dlazdice-kus"><span class="cislo"><?= (int) $detail['absolvoval'] ?></span>
          <span class="popis">absolvovaných lekcí</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= (int) $detail['prihlasen'] ?></span>
          <span class="popis">nadcházejících</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $detail['prvni_navsteva'] ? e(ceske_datum($detail['prvni_navsteva'])) : '—' ?></span>
          <span class="popis">poprvé</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $detail['posledni_navsteva'] ? e(ceske_datum($detail['posledni_navsteva'])) : '—' ?></span>
          <span class="popis">naposledy</span></div>
      </div>

      <div style="display:flex;gap:1rem;flex-wrap:wrap;margin-top:1.5rem">
        <form method="post" style="display:inline">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="id" value="<?= (int) $detail['id'] ?>">
          <input type="hidden" name="akce" value="<?= (int) $detail['novinky'] === 1 ? 'novinky_vyp' : 'novinky_zap' ?>">
          <button class="btn btn--ghost btn--mini" type="submit">
            <?= (int) $detail['novinky'] === 1 ? 'Vyřadit z novinek' : 'Zařadit zpět do novinek' ?>
          </button>
        </form>
        <?php if ((int) $detail['pravidelny'] === 1): ?>
          <span class="badge badge--volno">Chodí pravidelně</span>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <h2>Upravit údaje a štítky</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="akce" value="upravit">
        <input type="hidden" name="id" value="<?= (int) $detail['id'] ?>">
        <?php $hodnota = fn (string $k) => $akce === 'upravit' ? (string) ($_POST[$k] ?? '') : (string) $detail[$k]; ?>
        <div class="grid">
          <div class="pole"><label>Jméno</label>
            <input type="text" name="jmeno" required maxlength="100" value="<?= e($hodnota('jmeno')) ?>"></div>
          <div class="pole"><label>E-mail</label>
            <input type="email" name="email" required maxlength="200" value="<?= e($hodnota('email')) ?>"></div>
          <div class="pole"><label>Telefon</label>
            <input type="tel" name="telefon" maxlength="30" value="<?= e($hodnota('telefon')) ?>"></div>
        </div>
        <label>Štítky</label>
        <div class="stitky-volba">
          <?php foreach ($vsechnyStitky as $st): ?>
            <label class="prepinac"><input type="checkbox" name="stitky[]" value="<?= (int) $st['id'] ?>"
              <?= in_array((int) $st['id'], $stitkyDetailu, true) ? 'checked' : '' ?>> <?= e($st['nazev']) ?></label>
          <?php endforeach; ?>
          <input type="text" name="novy_stitek" maxlength="40" placeholder="+ nový štítek" style="width:12rem">
        </div>
        <p class="text-grey" style="margin:.75rem 0 1.25rem;font-size:.8125rem">
          Při změně e-mailu se k novému přenese i historie rezervací a pravidelná přihláška.
          Potvrzení a připomínky pak budou chodit na nový e-mail.
        </p>
        <button class="btn" type="submit">Uložit</button>
      </form>
    </div>

    <div class="card">
      <h2>Poznámka</h2>
      <p class="text-grey" style="margin-bottom:1rem">Vidíte ji jen vy, klientovi se nikde nezobrazuje.</p>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="akce" value="poznamka">
        <input type="hidden" name="id" value="<?= (int) $detail['id'] ?>">
        <textarea name="poznamka" rows="3" style="margin-bottom:1rem"><?= e($detail['poznamka']) ?></textarea>
        <button class="btn" type="submit">Uložit poznámku</button>
      </form>
    </div>

    <div class="card">
      <h2>Historie (<?= count($historie) ?>)</h2>
      <?php if (!$historie): ?>
        <p class="text-grey">Zatím žádná rezervace.</p>
      <?php else: ?>
        <?php foreach ($historie as $r):
            $minuly = $r['datum'] < date('Y-m-d'); ?>
          <div class="radek" data-minuly="<?= $minuly ? 1 : 0 ?>">
            <div>
              <div class="radek-hlavni"><?= e(cesky_den($r['datum'])) ?> <?= e(ceske_datum($r['datum'])) ?>
                · <?= e($r['cas_od']) ?> do <?= e($r['cas_do']) ?></div>
              <div class="radek-vedlejsi"><?= e(nazev_typu($r['typ'])) ?> · <?= e($r['misto']) ?><?= trim((string) $r['cena']) !== '' ? ' · ' . e($r['cena']) : '' ?></div>
            </div>
            <span class="badge <?= $minuly ? '' : 'badge--volno' ?>"><?= $minuly ? 'proběhlo' : 'přihlášen' ?></span>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  <?php else: ?>
    <!-- ===== souhrn ===== -->
    <div class="card">
      <h2>Přehled</h2>
      <div class="dlazdice">
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['celkem'] ?></span>
          <span class="popis">klientů celkem</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['aktivni'] ?></span>
          <span class="popis">aktivních (3 měsíce)</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['novi30'] ?></span>
          <span class="popis">nových za 30 dní</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['pravidelni'] ?></span>
          <span class="popis">chodí pravidelně</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['absolvovanych'] ?></span>
          <span class="popis">absolvovaných lekcí</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['nadchazejicich'] ?></span>
          <span class="popis">nadcházejících rezervací</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['odebiraji'] ?></span>
          <span class="popis">odebírá novinky</span></div>
        <div class="dlazdice-kus"><span class="cislo"><?= $statistiky['odhlaseni'] ?></span>
          <span class="popis">odhlášeno z novinek</span></div>
      </div>
      <p class="text-grey" style="margin-top:1.25rem;font-size:.8125rem">
        „Absolvoval“ znamená rezervaci na termín, který už proběhl — fyzickou
        přítomnost systém neeviduje.
      </p>
    </div>

    <!-- ===== seznam ===== -->
    <div class="card">
      <h2>Kartotéka (<?= count($klienti) ?>)</h2>

      <form method="get" class="filtr">
        <input type="text" name="hledat" value="<?= e($hledat) ?>" placeholder="Jméno, e-mail nebo telefon">
        <select name="razeni">
          <?php foreach (['posledni' => 'Podle poslední návštěvy', 'nejvic' => 'Podle počtu lekcí',
                          'jmeno' => 'Podle jména', 'prvni' => 'Podle data registrace'] as $k => $v): ?>
            <option value="<?= e($k) ?>" <?= $razeni === $k ? 'selected' : '' ?>><?= e($v) ?></option>
          <?php endforeach; ?>
        </select>
        <?php if ($vsechnyStitky): ?>
          <select name="stitek">
            <option value="0">Všechny štítky</option>
            <?php foreach ($vsechnyStitky as $st): ?>
              <option value="<?= (int) $st['id'] ?>" <?= $filtrStitek === (int) $st['id'] ? 'selected' : '' ?>><?= e($st['nazev']) ?> (<?= (int) $st['pocet'] ?>)</option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
        <button class="btn btn--mini" type="submit">Zobrazit</button>
        <?php if ($hledat !== '' || $filtrStitek): ?><a class="btn btn--ghost btn--mini" href="klienti.php">Zrušit filtr</a><?php endif; ?>
        <a class="btn btn--ghost btn--mini" href="klienti.php?export=1" style="margin-left:auto">Stáhnout CSV</a>
      </form>

      <?php if (!$klienti): ?>
        <p class="text-grey"><?= $hledat !== '' || $filtrStitek ? 'Nikdo takový tu není.' : 'Zatím tu nikdo není. Klienti se objeví sami, jakmile přijde první rezervace.' ?></p>
      <?php else: ?>
        <form method="post" id="hromadne"></form>
        <div class="tabulka-obal">
          <table class="tabulka">
            <thead>
              <tr>
                <th style="width:1.5rem"><input type="checkbox" class="vybrat-vse" title="Vybrat všechny"></th>
                <th>Jméno</th><th>Kontakt</th>
                <th class="cislo-sloupec">Byl(a)</th>
                <th class="cislo-sloupec">Příště</th>
                <th>Naposledy</th><th></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($klienti as $k): ?>
                <tr>
                  <td><input type="checkbox" name="vybrani[]" value="<?= (int) $k['id'] ?>" form="hromadne" class="vybrat"></td>
                  <td>
                    <a href="klienti.php?klient=<?= (int) $k['id'] ?>"><strong><?= e($k['jmeno'] !== '' ? $k['jmeno'] : '(bez jména)') ?></strong></a>
                    <?php if ((int) $k['pravidelny'] === 1): ?><span class="znacka">pravidelně</span><?php endif; ?>
                    <?php if ((int) $k['novinky'] === 0): ?><span class="znacka znacka--tlumena">bez novinek</span><?php endif; ?>
                    <?php foreach (array_filter(explode('|', (string) $k['stitky'])) as $nazevStitku): ?>
                      <span class="znacka znacka--stitek"><?= e($nazevStitku) ?></span>
                    <?php endforeach; ?>
                  </td>
                  <td class="text-grey" style="font-size:.8125rem">
                    <?= e($k['email']) ?><?= $k['telefon'] !== '' ? '<br>' . e($k['telefon']) : '' ?>
                  </td>
                  <td class="cislo-sloupec"><?= (int) $k['absolvoval'] ?></td>
                  <td class="cislo-sloupec"><?= (int) $k['prihlasen'] > 0 ? (int) $k['prihlasen'] : '—' ?></td>
                  <td class="text-grey" style="font-size:.8125rem">
                    <?= $k['posledni_navsteva'] ? e(ceske_datum($k['posledni_navsteva'])) : '—' ?>
                  </td>
                  <td><a class="btn btn--ghost btn--mini" href="klienti.php?klient=<?= (int) $k['id'] ?>">Detail</a></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="hromadne-pruh">
          <span class="text-grey"><span class="vybrano-pocet">0</span> vybráno ·</span>
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>" form="hromadne">
          <input type="hidden" name="akce" value="stitky_hromadne" form="hromadne">
          <select name="stitek" form="hromadne">
            <option value="0">Nový štítek →</option>
            <?php foreach ($vsechnyStitky as $st): ?>
              <option value="<?= (int) $st['id'] ?>"><?= e($st['nazev']) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="text" name="novy_stitek" maxlength="40" placeholder="název štítku" form="hromadne">
          <button class="btn btn--mini" type="submit" name="smer" value="pridat" form="hromadne">Přidat štítek</button>
          <button class="btn btn--ghost btn--mini" type="submit" name="smer" value="odebrat" form="hromadne">Odebrat štítek</button>
        </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <details <?= $akce === 'pridat' ? 'open' : '' ?>>
        <summary><strong>Přidat klienta ručně</strong></summary>
        <form method="post" style="margin-top:1.25rem">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="akce" value="pridat">
          <div class="grid">
            <div class="pole"><label>Jméno</label><input type="text" name="jmeno" required maxlength="100" value="<?= e($akce === 'pridat' ? (string) ($_POST['jmeno'] ?? '') : '') ?>"></div>
            <div class="pole"><label>E-mail</label><input type="email" name="email" required maxlength="200" value="<?= e($akce === 'pridat' ? (string) ($_POST['email'] ?? '') : '') ?>"></div>
            <div class="pole"><label>Telefon</label><input type="tel" name="telefon" maxlength="30" value="<?= e($akce === 'pridat' ? (string) ($_POST['telefon'] ?? '') : '') ?>"></div>
            <div class="pole"><label>Štítek (nepovinné)</label><input type="text" name="novy_stitek" maxlength="40"></div>
          </div>
          <label class="prepinac" style="margin-bottom:1.25rem"><input type="checkbox" name="novinky" value="1">
            Souhlasí se zasíláním novinek</label>
          <button class="btn" type="submit">Přidat klienta</button>
        </form>
      </details>
    </div>
  <?php endif; ?>

</div>
<script>
/* Dvoukrokové potvrzení — stejné jako u termínů. */
document.querySelectorAll('form[data-potvrdit]').forEach(function (form) {
  var btn = form.querySelector('button[type=submit]');
  var puvodni = btn.textContent, nabito = false, casovac;
  function reset() { nabito = false; btn.textContent = puvodni; btn.classList.remove('btn--potvrdit'); }
  form.addEventListener('submit', function (e) {
    if (nabito) { return; }
    e.preventDefault();
    nabito = true;
    btn.textContent = form.dataset.potvrdit;
    btn.classList.add('btn--potvrdit');
    clearTimeout(casovac);
    casovac = setTimeout(reset, 5000);
  });
  btn.addEventListener('blur', function () { if (nabito) { setTimeout(reset, 200); } });
});

/* Hromadný výběr klientů pro štítky. */
(function () {
  var vse = document.querySelector('.vybrat-vse');
  var boxy = [].slice.call(document.querySelectorAll('.vybrat'));
  var pocet = document.querySelector('.vybrano-pocet');
  if (!vse || !pocet) { return; }
  function prepocet() {
    var n = boxy.filter(function (b) { return b.checked; }).length;
    pocet.textContent = n;
    vse.checked = n > 0 && n === boxy.length;
    vse.indeterminate = n > 0 && n < boxy.length;
  }
  vse.addEventListener('change', function () { boxy.forEach(function (b) { b.checked = vse.checked; }); prepocet(); });
  boxy.forEach(function (b) { b.addEventListener('change', prepocet); });
  prepocet();
})();
</script>
</body>
</html>
