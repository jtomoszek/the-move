<?php
/**
 * THE MOVE :: nastavení SMS brány (SmsManager.cz).
 *
 * API klíč se vkládá sem a ukládá do databáze na serveru. Z bezpečnosti se
 * už nikdy nezobrazí celý, jen poslední čtyři znaky.
 */

declare(strict_types=1);

$nadpisStranky = 'SMS';
$aktivniZalozka = 'sms';
require __DIR__ . '/hlava.php';
require_once __DIR__ . '/../inc/sms.php';

$zprava = '';
$chyba = '';
$akce = (string) ($_POST['akce'] ?? '');

if ($akce !== '') {
    csrf_over();

    if ($akce === 'ulozit_klic') {
        $klic = trim((string) ($_POST['apikey'] ?? ''));
        if ($klic === '' || mb_strlen($klic) > 200 || preg_match('~\s~', $klic)) {
            $chyba = 'Vložte API klíč (bez mezer).';
        } else {
            sms_uloz_klic($pdo, $klic);
            header('Location: sms.php?ok=ulozeno');
            exit;
        }
    }

    if ($akce === 'smazat_klic') {
        sms_uloz_klic($pdo, '');
        header('Location: sms.php?ok=smazano');
        exit;
    }

    if ($akce === 'test') {
        $cislo = trim((string) ($_POST['cislo'] ?? ''));
        if (sms_cislo($cislo) === '') {
            $chyba = 'Zadejte platné telefonní číslo.';
        } else {
            $v = sms_posli($pdo, [$cislo], 'The Move: Zkusebni SMS z administrace. Funguje to.');
            if ($v['odeslano'] > 0) {
                $zprava = 'Zkušební SMS odešla na ' . $cislo . '.';
            } else {
                $chyba = 'SMS se nepodařilo odeslat: ' . $v['chyba'] . '.';
            }
        }
    }
}

if (isset($_GET['ok'])) {
    $zprava = $_GET['ok'] === 'ulozeno' ? 'API klíč byl uložen.' : 'API klíč byl odstraněn, SMS jsou vypnuté.';
}

$zapnuto = sms_zapnuto($pdo);
$kredit = $zapnuto ? sms_kredit($pdo) : null;
?>

  <?php if ($zprava !== ''): ?><div class="hlaska"><?= e($zprava) ?></div><?php endif; ?>
  <?php if ($chyba !== ''): ?><div class="hlaska hlaska--chyba"><?= e($chyba) ?></div><?php endif; ?>

  <div class="card">
    <h2>SMS brána</h2>
    <?php if ($zapnuto): ?>
      <p style="margin-bottom:1rem">SMS jsou <strong>zapnuté</strong>. Uložený klíč: <code><?= e(sms_klic_maskovany($pdo)) ?></code></p>
      <p class="text-grey" style="margin-bottom:1.5rem">
        Kredit: <strong><?= $kredit !== null ? e(number_format($kredit, 2, ',', ' ')) . ' Kč' : 'nepodařilo se zjistit' ?></strong>
        · dobít ho můžete v <a href="https://app.smsmanager.com/" target="_blank" rel="noopener">aplikaci SmsManager</a>.
      </p>
    <?php else: ?>
      <p class="text-grey" style="margin-bottom:1.5rem">
        SMS zatím nejsou nastavené. Vložte API klíč ze SmsManageru
        (v jejich aplikaci v části <em>Pro vývojáře</em> / <em>API klíče</em>).
        Klíč se uloží jen na server a už se nikde celý nezobrazí.
      </p>
    <?php endif; ?>

    <form method="post" class="mini-form" style="margin-bottom:1rem">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="akce" value="ulozit_klic">
      <div class="pole"><label><?= $zapnuto ? 'Nahradit API klíč' : 'API klíč' ?></label>
        <input type="password" name="apikey" autocomplete="off" required placeholder="Vložte klíč ze SmsManageru"></div>
      <button class="btn btn--mini" type="submit">Uložit klíč</button>
    </form>

    <?php if ($zapnuto): ?>
      <form method="post" data-potvrdit="Opravdu vypnout SMS?">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="akce" value="smazat_klic">
        <button class="btn btn--ghost btn--mini" type="submit">Odstranit klíč a vypnout SMS</button>
      </form>
    <?php endif; ?>
  </div>

  <?php if ($zapnuto): ?>
  <div class="card">
    <h2>Zkušební SMS</h2>
    <p class="text-grey" style="margin-bottom:1rem">Pošle krátkou SMS na zadané číslo, ať víte, že je vše propojené. Stojí jako běžná SMS.</p>
    <form method="post" class="mini-form">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="akce" value="test">
      <div class="pole"><label>Telefon</label><input type="tel" name="cislo" required placeholder="604 123 456"></div>
      <button class="btn btn--mini" type="submit">Poslat zkušební SMS</button>
    </form>
  </div>

  <div class="card">
    <h2>K čemu se SMS používají</h2>
    <p class="text-grey">Při mazání termínu s přihlášenými (Termíny → Smazat…) jde vybrat
      <strong>SMS</strong> nebo <strong>E-mail + SMS</strong>. SMS odejde všem přihlášeným, kteří mají v rezervaci nebo
      v kartotéce telefon. Text je bez háčků a čárek: tak se vejde 160 znaků do jedné SMS.</p>
  </div>
  <?php endif; ?>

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
