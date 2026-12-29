<?php
/**
 * THE MOVE :: texty webu. Přehled stránek, odkaz do editoru přímo na
 * stránce, seznam úprav a jejich vrácení.
 */

declare(strict_types=1);

$nadpisStranky = 'Texty webu';
$aktivniZalozka = 'texty';
require __DIR__ . '/hlava.php';
require_once __DIR__ . '/../inc/texty.php';

$zprava = '';
$akce = (string) ($_POST['akce'] ?? '');

if ($akce !== '') {
    csrf_over();
    $stranka = (string) ($_POST['stranka'] ?? '');
    $klic = (string) ($_POST['klic'] ?? '');

    if ($akce === 'vratit' && isset(TEXTY_STRANKY[$stranka])) {
        $s = $pdo->prepare('SELECT html, puvodni FROM texty WHERE stranka = ? AND klic = ?');
        $s->execute([$stranka, $klic]);
        if ($r = $s->fetch()) {
            $pdo->prepare('DELETE FROM texty WHERE stranka = ? AND klic = ?')->execute([$stranka, $klic]);
            $pdo->prepare('INSERT INTO texty_historie (stranka, klic, pred, po, puvodni, uzivatel_id) VALUES (?, ?, ?, NULL, ?, ?)')
                ->execute([$stranka, $klic, $r['html'], $r['puvodni'], (int) $uzivatel['id']]);
        }
        header('Location: texty.php?ok=vraceno');
        exit;
    }
    if ($akce === 'smazat_neplatne') {
        $d = $pdo->prepare('DELETE FROM texty WHERE stranka = ? AND klic = ?');
        foreach (texty_neplatne($pdo) as $r) { $d->execute([$r['stranka'], $r['klic']]); }
        header('Location: texty.php?ok=uklizeno');
        exit;
    }
}

if (isset($_GET['ok'])) {
    $zprava = ['vraceno' => 'Text je zpátky v původní podobě.', 'uklizeno' => 'Neplatné úpravy jsou smazané.'][$_GET['ok']] ?? '';
}

$pocty = $pdo->query('SELECT stranka, COUNT(*) AS n, MAX(upraveno) AS posledni FROM texty GROUP BY stranka')
             ->fetchAll(PDO::FETCH_UNIQUE);
$upravy = $pdo->query('SELECT t.*, u.jmeno FROM texty t LEFT JOIN uzivatele u ON u.id = t.uzivatel_id
                       ORDER BY t.upraveno DESC LIMIT 200')->fetchAll();
$neplatne = texty_neplatne($pdo);
$neplatneKlice = [];
foreach ($neplatne as $r) { $neplatneKlice[$r['stranka'] . '|' . $r['klic']] = true; }

function texty_kratce(string $html, int $max = 140): string
{
    $t = texty_holy_text($html);
    return mb_strlen($t) > $max ? mb_substr($t, 0, $max - 1) . '…' : $t;
}
function texty_cas(string $utc): string
{
    $t = new DateTime($utc, new DateTimeZone('UTC'));
    $t->setTimezone(new DateTimeZone('Europe/Prague'));
    return $t->format('j. n. Y H:i');
}
?>

  <?php if ($zprava !== ''): ?><div class="hlaska"><?= e($zprava) ?></div><?php endif; ?>

  <div class="card">
    <h2>Upravit texty na webu</h2>
    <p class="text-grey" style="margin-bottom:1.25rem">
      Otevře stránku webu v režimu úprav. Klikněte na nadpis nebo odstavec a pište rovnou do něj,
      texty tlačítek a odkazů se upravují v malém okénku. Nakonec dejte <strong>Uložit</strong> dole na liště.
      Změna je na webu hned po uložení.
    </p>
    <table class="tabulka">
      <thead><tr><th>Stránka</th><th>Upravených textů</th><th>Naposledy</th><th></th></tr></thead>
      <tbody>
      <?php foreach (TEXTY_STRANKY as $soubor => $nazev): ?>
        <tr>
          <td><strong><?= e($nazev) ?></strong></td>
          <td><?= (int) ($pocty[$soubor]['n'] ?? 0) ?></td>
          <td class="text-grey"><?= isset($pocty[$soubor]) ? e(texty_cas($pocty[$soubor]['posledni'])) : '–' ?></td>
          <td style="text-align:right"><a class="btn btn--mini" href="../<?= e($soubor) ?>?upravit=1">Upravit texty</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <h2>Jak na to</h2>
    <ul class="text-grey" style="padding-left:1.1rem;display:grid;gap:.4rem">
      <li>Upravitelné texty mají žlutý přerušovaný rámeček. Neuložená změna má rámeček červený.</li>
      <li><strong>Nový řádek</strong> Shift+Enter, <strong>tučně</strong> ⌘B (na Windows Ctrl+B), <strong>kurzíva</strong> ⌘I.</li>
      <li>Text vložený odjinud (Word, e-mail) se vloží bez formátování.</li>
      <li>U upraveného textu je tlačítko <strong>Vrátit původní text</strong>; všechny úpravy jde vrátit i tady dole.</li>
      <li>Tlačítko <strong>Titulek pro Google</strong> mění, jak stránku uvidí lidé ve výsledcích vyhledávání.</li>
      <li>Termíny lekcí se dál upravují v záložce Termíny, ne tady.</li>
    </ul>
  </div>

  <?php if ($neplatne): ?>
  <div class="card">
    <h2>Úpravy, které se už nepoužívají (<?= count($neplatne) ?>)</h2>
    <p class="text-grey" style="margin-bottom:1rem">
      Původní text na webu se mezitím změnil (při úpravě webu), takže tyto úpravy už nemají kam patřit.
      Pokud je chcete zachovat, zkopírujte si je a vložte znovu v editoru.
    </p>
    <?php foreach ($neplatne as $r): ?>
      <p style="margin-bottom:.75rem"><span class="znacka"><?= e(TEXTY_STRANKY[$r['stranka']] ?? $r['stranka']) ?></span>
        <?= e(texty_kratce($r['html'], 400)) ?></p>
    <?php endforeach; ?>
    <form method="post" data-potvrdit="Opravdu smazat?">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="akce" value="smazat_neplatne">
      <button class="btn btn--ghost btn--mini" type="submit">Smazat nepoužívané úpravy</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>Upravené texty (<?= count($upravy) ?>)</h2>
    <?php if (!$upravy): ?>
      <p class="text-grey">Zatím nic, web má všude původní texty.</p>
    <?php endif; ?>
    <?php foreach ($upravy as $r): if (isset($neplatneKlice[$r['stranka'] . '|' . $r['klic']])) { continue; } ?>
      <div class="text-uprava">
        <div class="text-grey" style="font-size:.75rem;margin-bottom:.35rem">
          <?= e(TEXTY_STRANKY[$r['stranka']] ?? $r['stranka']) ?> · <?= e(texty_cas($r['upraveno'])) ?>
          <?= $r['jmeno'] ? ' · ' . e($r['jmeno']) : '' ?>
        </div>
        <p><strong>Nyní:</strong> <?= e(texty_kratce($r['html'])) ?></p>
        <p class="text-grey"><strong>Původně:</strong> <?= e(texty_kratce($r['puvodni'])) ?></p>
        <form method="post" data-potvrdit="Opravdu vrátit?" style="margin-top:.5rem">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="akce" value="vratit">
          <input type="hidden" name="stranka" value="<?= e($r['stranka']) ?>">
          <input type="hidden" name="klic" value="<?= e($r['klic']) ?>">
          <button class="btn btn--ghost btn--mini" type="submit">Vrátit původní</button>
        </form>
      </div>
    <?php endforeach; ?>
  </div>

<script>
document.querySelectorAll('form[data-potvrdit]').forEach(function (form) {
  var btn = form.querySelector('button[type=submit]'), puvodni, nabito = false, casovac;
  function reset() { nabito = false; btn.textContent = puvodni; btn.classList.remove('btn--potvrdit'); }
  form.addEventListener('submit', function (e) {
    if (nabito) { return; }
    e.preventDefault(); puvodni = btn.textContent; nabito = true;
    btn.textContent = form.dataset.potvrdit; btn.classList.add('btn--potvrdit');
    clearTimeout(casovac); casovac = setTimeout(reset, 5000);
  });
});
</script>
</div>
</body>
</html>
