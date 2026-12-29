<?php
/**
 * THE MOVE :: rozesílání novinek klientům.
 *
 * Posílá se po dávkách — sdílený hosting neunese stovky e-mailů v jednom
 * požadavku. Stránka se po každé dávce sama obnoví, dokud nedojde na konec.
 */

declare(strict_types=1);

$nadpisStranky = 'Novinky';
$aktivniZalozka = 'novinky';
require __DIR__ . '/hlava.php';

/** Kolik e-mailů se odešle v jednom načtení stránky. */
const DAVKA = 20;

$zprava = '';
$chyba = '';
$akce = (string) ($_POST['akce'] ?? '');

/* ---------- komu poslat ---------- */

// Způsob výběru: skupina, štítky, nebo ručně vybraní klienti.
$rezim = (string) ($_POST['rezim'] ?? $_GET['rezim'] ?? 'skupina');
$rezim = in_array($rezim, ['skupina', 'stitky', 'vybrani'], true) ? $rezim : 'skupina';
$skupina = (string) ($_POST['skupina'] ?? 'vsichni');
$zvoleneStitky = array_map('intval', (array) ($_POST['stitky'] ?? []));
$zvoleniKlienti = array_map('intval', (array) ($_POST['klienti'] ?? []));
$vyber = vyber_prijemcu($pdo, $rezim, $skupina, $zvoleneStitky, $zvoleniKlienti);
$prijemci = $vyber['prijemci'];

$vsechnyStitky = stitky_vsechny($pdo);
$odberatele = prijemci_novinek($pdo);

/* ---------- akce ---------- */

if ($akce !== '') {
    csrf_over();

    $predmet = trim((string) ($_POST['predmet'] ?? ''));
    $text    = trim((string) ($_POST['text'] ?? ''));

    if ($akce === 'test') {
        if ($predmet === '' || $text === '') {
            $chyba = 'Vyplňte předmět i text.';
        } else {
            // Zkušební e-mail jde lektorce; token bereme od prvního klienta,
            // ať odhlašovací odkaz v náhledu na něco ukazuje.
            $vzor = ['jmeno' => 'Zkouška', 'email' => MAIL_ODESILATEL,
                     'token' => $odberatele[0]['token'] ?? 'zkouska'];
            $zprava = email_novinky($vzor, $predmet, $text)
                ? 'Zkušební e-mail jsme poslali na ' . MAIL_ODESILATEL . '.'
                : 'Zkušební e-mail se nepodařilo odeslat.';
        }
    }

    if ($akce === 'zalozit') {
        if ($predmet === '' || $text === '') {
            $chyba = 'Vyplňte předmět i text.';
        } elseif (!$prijemci) {
            $chyba = 'Ve výběru není nikdo, kdo odebírá novinky.';
        } else {
            // Seznam příjemců se uloží hned, rozesílání pak jde podle něj.
            $pdo->beginTransaction();
            $s = $pdo->prepare(
                "INSERT INTO novinky (predmet, text, prijemcu, stav, komu) VALUES (:p, :t, :n, 'odesila', :k)"
            );
            $s->execute([':p' => $predmet, ':t' => $text, ':n' => count($prijemci), ':k' => $vyber['popis']]);
            $novinkaId = (int) $pdo->lastInsertId();
            $i = $pdo->prepare('INSERT INTO novinky_prijemci (novinka_id, klient_id) VALUES (:n, :k)');
            foreach ($prijemci as $p) { $i->execute([':n' => $novinkaId, ':k' => $p['id']]); }
            $pdo->commit();
            header('Location: novinky.php?odesilam=' . $novinkaId);
            exit;
        }
    }
}

/* ---------- rozesílání po dávkách ---------- */

$rozesila = null;
$hotovo = 0;
$zbyva = 0;

if (isset($_GET['odesilam'])) {
    $s = $pdo->prepare('SELECT * FROM novinky WHERE id = :id');
    $s->execute([':id' => (int) $_GET['odesilam']]);
    $rozesila = $s->fetch() ?: null;
}

if ($rozesila && $rozesila['stav'] === 'odesila') {
    $nid = (int) $rozesila['id'];

    // Starší rozesílka bez uloženého seznamu: doplní se všemi odběrateli
    // nad rámec toho, co už odešlo (jako dřív, podle pořadí).
    $maSeznam = $pdo->prepare('SELECT COUNT(*) FROM novinky_prijemci WHERE novinka_id = :n');
    $maSeznam->execute([':n' => $nid]);
    if ((int) $maSeznam->fetchColumn() === 0) {
        $i = $pdo->prepare("INSERT INTO novinky_prijemci (novinka_id, klient_id, stav) VALUES (:n, :k, :s)");
        foreach ($odberatele as $poradi => $p) {
            $i->execute([':n' => $nid, ':k' => $p['id'], ':s' => $poradi < (int) $rozesila['odeslano'] ? 'odeslano' : 'ceka']);
        }
    }

    $davka = $pdo->prepare(
        "SELECT np.klient_id, k.id, k.jmeno, k.email, k.token, k.novinky FROM novinky_prijemci np
         LEFT JOIN klienti k ON k.id = np.klient_id
         WHERE np.novinka_id = :n AND np.stav = 'ceka' ORDER BY np.rowid LIMIT " . DAVKA
    );
    $davka->execute([':n' => $nid]);
    $oznac = $pdo->prepare('UPDATE novinky_prijemci SET stav = :s WHERE novinka_id = :n AND klient_id = :k');

    foreach ($davka->fetchAll() as $klient) {
        // Mezitím odhlášený nebo smazaný klient se přeskočí.
        if (!$klient['id'] || (int) $klient['novinky'] !== 1) {
            $stav = 'preskoceno';
        } else {
            $stav = email_novinky($klient, (string) $rozesila['predmet'], (string) $rozesila['text']) ? 'odeslano' : 'chyba';
        }
        $oznac->execute([':s' => $stav, ':n' => $nid, ':k' => $klient['klient_id']]);
    }

    $stavy = $pdo->prepare('SELECT stav, COUNT(*) FROM novinky_prijemci WHERE novinka_id = :n GROUP BY stav');
    $stavy->execute([':n' => $nid]);
    $pocty = $stavy->fetchAll(PDO::FETCH_KEY_PAIR) + ['ceka' => 0, 'odeslano' => 0, 'chyba' => 0, 'preskoceno' => 0];
    $celkem = array_sum($pocty);
    $hotovo = $celkem - (int) $pocty['ceka'];
    $konec = (int) $pocty['ceka'] === 0;

    $pdo->prepare('UPDATE novinky SET odeslano = :o, prijemcu = :c, stav = :s WHERE id = :id')
        ->execute([':o' => (int) $pocty['odeslano'], ':c' => $celkem, ':s' => $konec ? 'hotovo' : 'odesila', ':id' => $nid]);

    $zbyva = (int) $pocty['ceka'];
    $rozesila['odeslano'] = (int) $pocty['odeslano'];
    $rozesila['prijemcu'] = $celkem;
    $rozesila['chyb'] = (int) $pocty['chyba'];
    $rozesila['stav'] = $konec ? 'hotovo' : 'odesila';
}

$historie = $pdo->query('SELECT * FROM novinky ORDER BY id DESC LIMIT 10')->fetchAll();
?>

  <?php if ($zprava !== ''): ?><div class="hlaska"><?= e($zprava) ?></div><?php endif; ?>
  <?php if ($chyba !== ''): ?><div class="hlaska hlaska--chyba"><?= e($chyba) ?></div><?php endif; ?>

  <?php if ($rozesila && $rozesila['stav'] === 'odesila'): ?>
    <!-- Rozesílání běží: stránka se sama obnoví na další dávku. -->
    <meta http-equiv="refresh" content="2;url=novinky.php?odesilam=<?= (int) $rozesila['id'] ?>">
    <div class="card">
      <h2>Rozesíláme…</h2>
      <p>Odesláno <strong><?= $hotovo ?></strong> z <?= (int) $rozesila['prijemcu'] ?>.
        Zbývá <?= $zbyva ?>. Nechte prosím stránku otevřenou, sama se posouvá dál.</p>
      <div class="pruh"><div class="pruh-vypln" style="width:<?= (int) $rozesila['prijemcu'] > 0 ? round($hotovo / (int) $rozesila['prijemcu'] * 100) : 100 ?>%"></div></div>
    </div>

  <?php elseif ($rozesila && $rozesila['stav'] === 'hotovo'): ?>
    <div class="card">
      <h2>Hotovo</h2>
      <p>Novinku „<?= e($rozesila['predmet']) ?>“ jsme rozeslali
        <strong><?= (int) $rozesila['odeslano'] ?></strong> klientům.
        <?php if (!empty($rozesila['chyb'])): ?><br><span class="text-grey"><?= (int) $rozesila['chyb'] ?> e-mailů se nepodařilo odeslat.</span><?php endif; ?></p>
      <div style="margin-top:1.5rem"><a class="btn" href="novinky.php">Napsat další</a></div>
    </div>

  <?php else: ?>
    <div class="card">
      <h2>Napsat novinku</h2>
      <p class="text-grey" style="margin-bottom:1.5rem">
        Novinky chodí jen těm, kdo je odebírají (<?= count($odberatele) ?> klientů).
        V patičce každého e-mailu je odhlašovací odkaz.
      </p>

      <form method="post" class="novinka-form">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

        <label>Komu</label>
        <div class="prijemci-volba">
          <label class="prepinac"><input type="radio" name="rezim" value="skupina" <?= $rezim === 'skupina' ? 'checked' : '' ?>> Skupina</label>
          <div class="rezim-pole" data-rezim="skupina">
            <select name="skupina">
              <?php foreach (skupiny_prijemcu() as $k => $nazev):
                  $n = count(vyber_prijemcu($pdo, 'skupina', $k)['prijemci']); ?>
                <option value="<?= e($k) ?>" <?= $skupina === $k ? 'selected' : '' ?> data-pocet="<?= $n ?>"><?= e($nazev) ?> (<?= $n ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>

          <label class="prepinac"><input type="radio" name="rezim" value="stitky" <?= $rezim === 'stitky' ? 'checked' : '' ?> <?= $vsechnyStitky ? '' : 'disabled' ?>> Podle štítku</label>
          <div class="rezim-pole stitky-volba" data-rezim="stitky">
            <?php if (!$vsechnyStitky): ?>
              <span class="text-grey" style="font-size:.8125rem">Zatím žádné štítky. Přidáte je v <a href="klienti.php">Klientech</a>.</span>
            <?php endif; ?>
            <?php foreach ($vsechnyStitky as $st): ?>
              <label class="prepinac"><input type="checkbox" name="stitky[]" value="<?= (int) $st['id'] ?>"
                <?= in_array((int) $st['id'], $zvoleneStitky, true) ? 'checked' : '' ?>
                data-klienti="<?= e(implode(',', klienti_se_stitky($pdo, [(int) $st['id']]))) ?>"> <?= e($st['nazev']) ?></label>
            <?php endforeach; ?>
          </div>

          <label class="prepinac"><input type="radio" name="rezim" value="vybrani" <?= $rezim === 'vybrani' ? 'checked' : '' ?>> Vybrat jednotlivě</label>
          <div class="rezim-pole" data-rezim="vybrani">
            <input type="text" class="prijemci-hledat" placeholder="Hledat jméno nebo e-mail" style="margin-bottom:.6rem">
            <div class="prijemci-seznam">
              <?php foreach ($odberatele as $o): ?>
                <label class="prepinac" data-hledat="<?= e(mb_strtolower($o['jmeno'] . ' ' . $o['email'])) ?>">
                  <input type="checkbox" name="klienti[]" value="<?= (int) $o['id'] ?>" <?= in_array((int) $o['id'], $zvoleniKlienti, true) ? 'checked' : '' ?>>
                  <?= e($o['jmeno']) ?> <span class="text-grey">· <?= e($o['email']) ?></span></label>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <p class="prijemci-souhrn" style="margin:-.5rem 0 1.5rem"><strong>Odejde <span class="prijemci-pocet"><?= count($prijemci) ?></span> klientům.</strong></p>

        <div class="grid">
          <div class="pole" style="grid-column:span 4"><label>Předmět (zobrazí se i jako nadpis)</label>
            <input type="text" name="predmet" required maxlength="120"
                   value="<?= e((string) ($_POST['predmet'] ?? '')) ?>"
                   placeholder="Například: Nové termíny na říjen"></div>
        </div>
        <div class="grid">
          <div class="pole" style="grid-column:span 4"><label>Text (odstavce oddělte prázdným řádkem)</label>
            <textarea name="text" rows="10" required placeholder="Dobrý den,&#10;&#10;vypsali jsme nové termíny…"><?= e((string) ($_POST['text'] ?? '')) ?></textarea></div>
        </div>
        <div style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center">
          <button class="btn btn--ghost" type="submit" name="akce" value="test">Poslat zkušebně sobě</button>
          <button class="btn rozeslat" type="submit" name="akce" value="zalozit">Rozeslat</button>
        </div>
        <p class="text-grey" style="margin-top:1rem;font-size:.8125rem">
          Doporučujeme si nejdřív poslat zkušební e-mail na <?= e(MAIL_ODESILATEL) ?>
          a podívat se, jak vypadá.
        </p>
      </form>
    </div>
  <?php endif; ?>

  <?php if ($historie): ?>
    <div class="card">
      <h2>Odeslané novinky</h2>
      <?php foreach ($historie as $h): ?>
        <div class="radek">
          <div>
            <div class="radek-hlavni"><?= e($h['predmet']) ?></div>
            <div class="radek-vedlejsi">
              <?= e(ceske_datum(substr((string) $h['vytvoreno'], 0, 10))) ?>
              · <?= (int) $h['odeslano'] ?> z <?= (int) $h['prijemcu'] ?> příjemců
              <?= trim((string) ($h['komu'] ?? '')) !== '' ? ' · ' . e($h['komu']) : '' ?>
            </div>
          </div>
          <span class="badge <?= $h['stav'] === 'hotovo' ? '' : 'badge--volno' ?>">
            <?= $h['stav'] === 'hotovo' ? 'odesláno' : 'rozesílá se' ?>
          </span>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

</div>
<script>
/* Výběr příjemců: ukáže jen pole zvoleného způsobu a průběžně počítá. */
(function () {
  var form = document.querySelector('.novinka-form');
  if (!form) { return; }
  var pocet = form.querySelector('.prijemci-pocet');
  var tlacitko = form.querySelector('.rozeslat');
  var hledat = form.querySelector('.prijemci-hledat');
  var odberatele = [].slice.call(form.querySelectorAll('input[name="klienti[]"]')).map(function (b) { return b.value; });

  function prepocet() {
    var rezim = (form.querySelector('input[name=rezim]:checked') || {}).value;
    form.querySelectorAll('.rezim-pole').forEach(function (p) { p.hidden = p.dataset.rezim !== rezim; });
    var n = 0;
    if (rezim === 'skupina') {
      var o = form.querySelector('select[name=skupina]').selectedOptions[0];
      n = o ? +o.dataset.pocet : 0;
    } else if (rezim === 'stitky') {
      var mnozina = {};
      form.querySelectorAll('input[name="stitky[]"]:checked').forEach(function (b) {
        b.dataset.klienti.split(',').forEach(function (id) { if (id && odberatele.indexOf(id) !== -1) { mnozina[id] = 1; } });
      });
      n = Object.keys(mnozina).length;
    } else {
      n = form.querySelectorAll('input[name="klienti[]"]:checked').length;
    }
    pocet.textContent = n;
    tlacitko.disabled = n === 0;
    tlacitko.textContent = 'Rozeslat ' + n + (n === 1 ? ' klientovi' : ' klientům');
  }

  form.addEventListener('change', prepocet);
  if (hledat) {
    hledat.addEventListener('input', function () {
      var q = hledat.value.trim().toLowerCase();
      form.querySelectorAll('.prijemci-seznam [data-hledat]').forEach(function (l) {
        l.hidden = q !== '' && l.dataset.hledat.indexOf(q) === -1;
      });
    });
    hledat.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
  }
  prepocet();
})();
</script>
</body>
</html>
