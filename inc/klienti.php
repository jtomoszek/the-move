<?php
/**
 * THE MOVE :: kartotéka klientů.
 *
 * Klient = jedna e-mailová adresa. Záznam vzniká sám při rezervaci,
 * docházka se dopočítává z rezervací, takže se nikde nedubluje.
 *
 * Pozn. k docházce: evidujeme rezervace, ne fyzickou přítomnost. „Absolvoval"
 * proto znamená „měl rezervaci na termín, který už proběhl".
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

/**
 * Založí nebo aktualizuje klienta podle e-mailu.
 * Jméno a telefon se přepíšou tím, co člověk vyplnil naposledy.
 * Odhlášení z novinek zůstává — rezervace ho nepřebíjí.
 */
function zapis_klienta(PDO $pdo, string $jmeno, string $email, string $telefon = '',
                       ?bool $novinky = null): array
{
    $s = $pdo->prepare('SELECT * FROM klienti WHERE email = :e COLLATE NOCASE');
    $s->execute([':e' => $email]);
    $klient = $s->fetch();

    if ($klient) {
        $u = $pdo->prepare(
            'UPDATE klienti SET jmeno = :j, telefon = CASE WHEN :t != \'\' THEN :t ELSE telefon END
             WHERE id = :id'
        );
        $u->execute([':j' => $jmeno, ':t' => $telefon, ':id' => $klient['id']]);

        // Kdo se jednou odhlásil, zůstane odhlášený. Políčko v rezervaci je
        // předzaškrtnuté, takže by ho nová rezervace vrátila zpět, aniž by si
        // toho všiml — zpět ho zařadí jen lektorka v administraci na požádání.
        if ($novinky === false && (int) $klient['novinky'] === 1) {
            odhlas_z_novinek($pdo, (string) $klient['token']);
        }

        $s->execute([':e' => $email]);
        return $s->fetch() ?: $klient;
    }

    $i = $pdo->prepare(
        'INSERT INTO klienti (email, jmeno, telefon, token, novinky)
         VALUES (:e, :j, :t, :tok, :n)'
    );
    $i->execute([
        ':e' => $email, ':j' => $jmeno, ':t' => $telefon,
        ':tok' => novy_token(), ':n' => $novinky === false ? 0 : 1,
    ]);

    $s->execute([':e' => $email]);
    return $s->fetch();
}

/** Odhlásí klienta z novinek. Vrací true, když se někdo opravdu odhlásil. */
function odhlas_z_novinek(PDO $pdo, string $token): bool
{
    $u = $pdo->prepare(
        "UPDATE klienti SET novinky = 0, odhlaseno = datetime('now')
         WHERE token = :tok AND novinky = 1"
    );
    $u->execute([':tok' => $token]);

    return $u->rowCount() > 0;
}

/** Klient podle tokenu z odhlašovacího odkazu. */
function klient_podle_tokenu(PDO $pdo, string $token): ?array
{
    $s = $pdo->prepare('SELECT * FROM klienti WHERE token = :tok');
    $s->execute([':tok' => $token]);

    return $s->fetch() ?: null;
}

/**
 * Přehled klientů i s docházkou.
 *
 * @param string $hledat  část jména, e-mailu nebo telefonu
 * @param string $razeni  posledni | prvni | nejvic | jmeno
 */
function klienti_prehled(PDO $pdo, string $hledat = '', string $razeni = 'posledni',
                         ?int $jenId = null, ?int $stitekId = null): array
{
    $dnes = date('Y-m-d');

    $sql =
        "SELECT k.*,
                (SELECT COUNT(*) FROM rezervace r JOIN terminy t ON t.id = r.termin_id
                 WHERE r.email = k.email COLLATE NOCASE AND t.datum < :dnes)   AS absolvoval,
                (SELECT COUNT(*) FROM rezervace r JOIN terminy t ON t.id = r.termin_id
                 WHERE r.email = k.email COLLATE NOCASE AND t.datum >= :dnes)  AS prihlasen,
                (SELECT MIN(t.datum) FROM rezervace r JOIN terminy t ON t.id = r.termin_id
                 WHERE r.email = k.email COLLATE NOCASE AND t.datum < :dnes)   AS prvni_navsteva,
                (SELECT MAX(t.datum) FROM rezervace r JOIN terminy t ON t.id = r.termin_id
                 WHERE r.email = k.email COLLATE NOCASE AND t.datum < :dnes)   AS posledni_navsteva,
                (SELECT MIN(t.datum) FROM rezervace r JOIN terminy t ON t.id = r.termin_id
                 WHERE r.email = k.email COLLATE NOCASE AND t.datum >= :dnes)  AS nejblizsi,
                EXISTS (SELECT 1 FROM trvale_prihlasky p
                        WHERE p.email = k.email COLLATE NOCASE AND p.aktivni = 1) AS pravidelny,
                (SELECT GROUP_CONCAT(s.nazev, '|') FROM klient_stitky ks
                 JOIN stitky s ON s.id = ks.stitek_id WHERE ks.klient_id = k.id) AS stitky
         FROM klienti k";

    $parametry = [':dnes' => $dnes];
    if ($jenId !== null) {
        $sql .= ' WHERE k.id = :id';
        $parametry[':id'] = $jenId;
    } else {
        $podminky = [];
        if (trim($hledat) !== '') {
            $podminky[] = '(k.jmeno LIKE :h OR k.email LIKE :h OR k.telefon LIKE :h)';
            $parametry[':h'] = '%' . trim($hledat) . '%';
        }
        if ($stitekId !== null) {
            $podminky[] = 'EXISTS (SELECT 1 FROM klient_stitky ks WHERE ks.klient_id = k.id AND ks.stitek_id = :st)';
            $parametry[':st'] = $stitekId;
        }
        if ($podminky) { $sql .= ' WHERE ' . implode(' AND ', $podminky); }
    }

    // „IS NULL" místo NULLS LAST — to starší SQLite na hostingu nemusí znát.
    $razeniSql = [
        'posledni' => 'posledni_navsteva IS NULL, posledni_navsteva DESC, k.vytvoreno DESC',
        'prvni'    => 'k.vytvoreno ASC',
        'nejvic'   => 'absolvoval DESC, k.jmeno COLLATE NOCASE',
        'jmeno'    => 'k.jmeno COLLATE NOCASE',
    ];
    $sql .= ' ORDER BY ' . ($razeniSql[$razeni] ?? $razeniSql['posledni']);

    $s = $pdo->prepare($sql);
    $s->execute($parametry);

    return $s->fetchAll();
}

/** Jeden klient i s docházkou (stejná čísla jako v přehledu). */
function klient_detail(PDO $pdo, int $id): ?array
{
    $nalezeni = klienti_prehled($pdo, '', 'posledni', $id);

    return $nalezeni[0] ?? null;
}

/** Všechny rezervace klienta, od nejnovějšího termínu. */
function klient_rezervace(PDO $pdo, string $email): array
{
    $s = $pdo->prepare(
        'SELECT r.id, r.token, r.zdroj, r.vytvoreno,
                t.datum, t.cas_od, t.cas_do, t.misto, t.typ, t.cena
         FROM rezervace r JOIN terminy t ON t.id = r.termin_id
         WHERE r.email = :e COLLATE NOCASE
         ORDER BY t.datum DESC, t.cas_od DESC'
    );
    $s->execute([':e' => $email]);

    return $s->fetchAll();
}

/** Souhrnná čísla nad celou kartotékou. */
function klienti_statistiky(PDO $pdo): array
{
    $dnes = date('Y-m-d');
    $pred30 = date('Y-m-d', strtotime('-30 days'));

    $jedno = function (string $sql, array $p = []) use ($pdo) {
        $s = $pdo->prepare($sql);
        $s->execute($p);
        return (int) $s->fetchColumn();
    };

    $celkem = $jedno('SELECT COUNT(*) FROM klienti');
    $odebiraji = $jedno('SELECT COUNT(*) FROM klienti WHERE novinky = 1');

    return [
        'celkem'     => $celkem,
        'novi30'     => $jedno("SELECT COUNT(*) FROM klienti WHERE vytvoreno >= :d", [':d' => $pred30]),
        'odebiraji'  => $odebiraji,
        'odhlaseni'  => $celkem - $odebiraji,
        'pravidelni' => $jedno('SELECT COUNT(*) FROM trvale_prihlasky WHERE aktivni = 1'),
        'rezervaci'  => $jedno('SELECT COUNT(*) FROM rezervace'),
        'absolvovanych' => $jedno(
            'SELECT COUNT(*) FROM rezervace r JOIN terminy t ON t.id = r.termin_id WHERE t.datum < :d',
            [':d' => $dnes]
        ),
        'nadchazejicich' => $jedno(
            'SELECT COUNT(*) FROM rezervace r JOIN terminy t ON t.id = r.termin_id WHERE t.datum >= :d',
            [':d' => $dnes]
        ),
        // Kdo byl aspoň jednou za poslední tři měsíce.
        'aktivni' => $jedno(
            'SELECT COUNT(DISTINCT r.email COLLATE NOCASE)
             FROM rezervace r JOIN terminy t ON t.id = r.termin_id
             WHERE t.datum >= :od AND t.datum < :dnes',
            [':od' => date('Y-m-d', strtotime('-3 months')), ':dnes' => $dnes]
        ),
    ];
}

/** Příjemci newsletteru — jen ti, kdo se neodhlásili. */
function prijemci_novinek(PDO $pdo): array
{
    return $pdo->query(
        'SELECT id, jmeno, email, token FROM klienti
         WHERE novinky = 1 AND email != \'\'
         ORDER BY jmeno COLLATE NOCASE'
    )->fetchAll();
}

/* ---------- štítky ---------- */

/** Všechny štítky i s počtem klientů, abecedně. */
function stitky_vsechny(PDO $pdo): array
{
    return $pdo->query(
        'SELECT s.id, s.nazev, (SELECT COUNT(*) FROM klient_stitky ks WHERE ks.stitek_id = s.id) AS pocet
         FROM stitky s ORDER BY s.nazev COLLATE NOCASE'
    )->fetchAll();
}

/** Id štítků jednoho klienta. */
function stitky_klienta(PDO $pdo, int $klientId): array
{
    $s = $pdo->prepare('SELECT stitek_id FROM klient_stitky WHERE klient_id = :k');
    $s->execute([':k' => $klientId]);

    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/** Najde štítek podle názvu, nebo ho založí. Vrací id, prázdný název 0. */
function stitek_podle_nazvu(PDO $pdo, string $nazev): int
{
    $nazev = trim(preg_replace('~\s+~u', ' ', $nazev) ?? '');
    if ($nazev === '') { return 0; }
    $nazev = mb_substr($nazev, 0, 40);

    $s = $pdo->prepare('SELECT id FROM stitky WHERE nazev = :n COLLATE NOCASE');
    $s->execute([':n' => $nazev]);
    $id = $s->fetchColumn();
    if ($id !== false) { return (int) $id; }

    $pdo->prepare('INSERT INTO stitky (nazev) VALUES (:n)')->execute([':n' => $nazev]);

    return (int) $pdo->lastInsertId();
}

/** Nastaví klientovi přesně tyto štítky (plus případně nový podle názvu). */
function nastav_stitky_klienta(PDO $pdo, int $klientId, array $stitekIds, string $novy = ''): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $stitekIds))));
    $noveId = stitek_podle_nazvu($pdo, $novy);
    if ($noveId > 0) { $ids[] = $noveId; }

    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM klient_stitky WHERE klient_id = :k')->execute([':k' => $klientId]);
    $i = $pdo->prepare('INSERT OR IGNORE INTO klient_stitky (klient_id, stitek_id)
                        SELECT :k, id FROM stitky WHERE id = :s');
    foreach ($ids as $id) { $i->execute([':k' => $klientId, ':s' => $id]); }
    $pdo->commit();

    uklid_stitku($pdo);
}

/** Přidá nebo odebere štítek více klientům najednou. Vrací počet změn. */
function hromadne_stitky(PDO $pdo, array $klientIds, int $stitekId, bool $pridat): int
{
    if ($stitekId <= 0) { return 0; }
    $sql = $pridat
        ? 'INSERT OR IGNORE INTO klient_stitky (klient_id, stitek_id) SELECT id, :s FROM klienti WHERE id = :k'
        : 'DELETE FROM klient_stitky WHERE klient_id = :k AND stitek_id = :s';
    $q = $pdo->prepare($sql);
    $zmen = 0;
    foreach (array_unique(array_map('intval', $klientIds)) as $k) {
        $q->execute([':k' => $k, ':s' => $stitekId]);
        $zmen += $q->rowCount();
    }
    uklid_stitku($pdo);

    return $zmen;
}

/** Štítek, který nikdo nemá, zmizí. */
function uklid_stitku(PDO $pdo): void
{
    $pdo->exec('DELETE FROM stitky WHERE id NOT IN (SELECT stitek_id FROM klient_stitky)');
}

/* ---------- výběr příjemců novinek ---------- */

/** Předem dané skupiny klientů pro rozesílání. */
function skupiny_prijemcu(): array
{
    return [
        'vsichni'      => 'Všichni, kdo odebírají novinky',
        'pravidelni'   => 'Chodí pravidelně',
        'aktivni'      => 'Byli na lekci v posledních 3 měsících',
        'neaktivni'    => 'Nebyli na lekci déle než 3 měsíce',
        'novi'         => 'Noví za posledních 30 dní',
        'nadchazejici' => 'Mají nadcházející rezervaci',
        'lekce'        => 'Byli na skupinové lekci',
        'workshop'     => 'Byli na workshopu',
        'seminar'      => 'Byli na semináři',
    ];
}

/**
 * Id klientů ve skupině (bez ohledu na odběr novinek, ten řeší
 * vyber_prijemcu). Neznámá skupina vrací prázdné pole.
 */
function klienti_ve_skupine(PDO $pdo, string $skupina): array
{
    $dnes = date('Y-m-d');
    $pred3m = date('Y-m-d', strtotime('-3 months'));
    $rez = 'SELECT 1 FROM rezervace r JOIN terminy t ON t.id = r.termin_id
            WHERE r.email = k.email COLLATE NOCASE';

    $podminky = [
        'vsichni'      => ['1', []],
        'pravidelni'   => ['EXISTS (SELECT 1 FROM trvale_prihlasky p WHERE p.email = k.email COLLATE NOCASE AND p.aktivni = 1)', []],
        'aktivni'      => ["EXISTS ($rez AND t.datum >= :od AND t.datum < :dnes)", [':od' => $pred3m, ':dnes' => $dnes]],
        'neaktivni'    => ["EXISTS ($rez AND t.datum < :dnes) AND NOT EXISTS ($rez AND t.datum >= :od)", [':od' => $pred3m, ':dnes' => $dnes]],
        'novi'         => ['k.vytvoreno >= :od', [':od' => gmdate('Y-m-d H:i:s', strtotime('-30 days'))]],
        'nadchazejici' => ["EXISTS ($rez AND t.datum >= :dnes)", [':dnes' => $dnes]],
        'lekce'        => ["EXISTS ($rez AND t.typ = 'lekce' AND t.datum < :dnes)", [':dnes' => $dnes]],
        'workshop'     => ["EXISTS ($rez AND t.typ = 'workshop' AND t.datum < :dnes)", [':dnes' => $dnes]],
        'seminar'      => ["EXISTS ($rez AND t.typ = 'seminar' AND t.datum < :dnes)", [':dnes' => $dnes]],
    ];
    if (!isset($podminky[$skupina])) { return []; }

    [$kde, $parametry] = $podminky[$skupina];
    $s = $pdo->prepare("SELECT k.id FROM klienti k WHERE $kde");
    $s->execute($parametry);

    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/** Id klientů s kterýmkoli z daných štítků. */
function klienti_se_stitky(PDO $pdo, array $stitekIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $stitekIds))));
    if (!$ids) { return []; }
    $s = $pdo->prepare('SELECT DISTINCT klient_id FROM klient_stitky WHERE stitek_id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ')');
    $s->execute($ids);

    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Příjemci novinky podle zvoleného způsobu výběru. Vždy jen ti, kdo
 * novinky odebírají — odhlášenému se novinka nepošle, ani když je vybraný.
 *
 * @param string $rezim  skupina | stitky | vybrani
 * @return array{prijemci: array, popis: string}
 */
function vyber_prijemcu(PDO $pdo, string $rezim, string $skupina = '', array $stitekIds = [], array $klientIds = []): array
{
    if ($rezim === 'stitky') {
        $ids = klienti_se_stitky($pdo, $stitekIds);
        $nazvy = [];
        foreach (stitky_vsechny($pdo) as $st) {
            if (in_array((int) $st['id'], array_map('intval', $stitekIds), true)) { $nazvy[] = $st['nazev']; }
        }
        $popis = 'Štítek: ' . implode(', ', $nazvy);
    } elseif ($rezim === 'vybrani') {
        $ids = array_values(array_unique(array_filter(array_map('intval', $klientIds))));
        $popis = 'Vybraní klienti';
    } else {
        $skupiny = skupiny_prijemcu();
        $skupina = isset($skupiny[$skupina]) ? $skupina : 'vsichni';
        $ids = klienti_ve_skupine($pdo, $skupina);
        $popis = $skupiny[$skupina];
    }

    if (!$ids) { return ['prijemci' => [], 'popis' => $popis]; }

    $s = $pdo->prepare(
        "SELECT id, jmeno, email, token FROM klienti
         WHERE novinky = 1 AND email != '' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')
         ORDER BY jmeno COLLATE NOCASE'
    );
    $s->execute($ids);

    return ['prijemci' => $s->fetchAll(), 'popis' => $popis];
}

/* ---------- úpravy klientů v administraci ---------- */

/** Klient s tímto e-mailem (bez ohledu na velikost písmen), nebo null. */
function klient_podle_emailu(PDO $pdo, string $email): ?array
{
    $s = $pdo->prepare('SELECT * FROM klienti WHERE email = :e COLLATE NOCASE');
    $s->execute([':e' => $email]);

    return $s->fetch() ?: null;
}

/** Zkontroluje jméno, e-mail a telefon. Vrací chybovou hlášku nebo ''. */
function over_udaje_klienta(string $jmeno, string $email, string $telefon): string
{
    if ($jmeno === '' || mb_strlen($jmeno) > 100) { return 'Vyplňte jméno (nejvýš 100 znaků).'; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 200) { return 'E-mail nevypadá platně.'; }
    if (mb_strlen($telefon) > 30) { return 'Telefon je příliš dlouhý.'; }

    return '';
}

/**
 * Ručně založí klienta. Vrací [id, chyba]; když e-mail už v kartotéce je,
 * vrací id toho klienta a chybu.
 */
function pridej_klienta(PDO $pdo, string $jmeno, string $email, string $telefon, bool $novinky): array
{
    $chyba = over_udaje_klienta($jmeno, $email, $telefon);
    if ($chyba !== '') { return [0, $chyba]; }
    if ($jiny = klient_podle_emailu($pdo, $email)) {
        return [(int) $jiny['id'], 'Klient s tímto e-mailem už v kartotéce je.'];
    }

    $pdo->prepare('INSERT INTO klienti (email, jmeno, telefon, token, novinky) VALUES (:e, :j, :t, :tok, :n)')
        ->execute([':e' => $email, ':j' => $jmeno, ':t' => $telefon, ':tok' => novy_token(), ':n' => $novinky ? 1 : 0]);

    return [(int) $pdo->lastInsertId(), ''];
}

/**
 * Uloží jméno, e-mail a telefon klienta.
 *
 * Rezervace a pravidelné přihlášky jsou s klientem svázané e-mailem, takže
 * při změně e-mailu se přepíšou i ony — historie zůstane u klienta. Nové
 * jméno a telefon se propíšou do nadcházejících rezervací, ať je lektorka
 * vidí i v seznamu účastníků.
 *
 * Vrací ['chyba' => '', 'konflikt' => id jiného klienta s tím e-mailem | 0].
 */
function uloz_klienta(PDO $pdo, int $id, string $jmeno, string $email, string $telefon): array
{
    $chyba = over_udaje_klienta($jmeno, $email, $telefon);
    if ($chyba !== '') { return ['chyba' => $chyba, 'konflikt' => 0]; }

    $klient = klient_detail($pdo, $id);
    if (!$klient) { return ['chyba' => 'Klient neexistuje.', 'konflikt' => 0]; }

    $jiny = klient_podle_emailu($pdo, $email);
    if ($jiny && (int) $jiny['id'] !== $id) {
        return ['chyba' => 'Tento e-mail už má jiný klient.', 'konflikt' => (int) $jiny['id']];
    }

    $stary = (string) $klient['email'];
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE klienti SET jmeno = :j, email = :e, telefon = :t WHERE id = :id')
        ->execute([':j' => $jmeno, ':e' => $email, ':t' => $telefon, ':id' => $id]);
    foreach (['rezervace', 'trvale_prihlasky'] as $tabulka) {
        $pdo->prepare("UPDATE $tabulka SET email = :novy WHERE email = :stary COLLATE NOCASE")
            ->execute([':novy' => $email, ':stary' => $stary]);
    }
    $pdo->prepare('UPDATE rezervace SET jmeno = :j, telefon = :t WHERE email = :e COLLATE NOCASE
                   AND termin_id IN (SELECT id FROM terminy WHERE datum >= :dnes)')
        ->execute([':j' => $jmeno, ':t' => $telefon, ':e' => $email, ':dnes' => date('Y-m-d')]);
    $pdo->prepare('UPDATE trvale_prihlasky SET jmeno = :j, telefon = :t WHERE email = :e COLLATE NOCASE')
        ->execute([':j' => $jmeno, ':t' => $telefon, ':e' => $email]);
    $pdo->commit();

    return ['chyba' => '', 'konflikt' => 0];
}

/**
 * Sloučí klienta $zId do klienta $doId (typicky dvojí registrace s překlepem
 * v e-mailu). Zůstane $doId s jeho e-mailem; rezervace, pravidelná přihláška,
 * štítky a poznámka se přenesou, $zId zmizí.
 *
 * Novinky: zůstanou zapnuté jen když je odebíraly oba záznamy — odhlášení
 * se slučováním nesmí ztratit.
 */
function sluc_klienty(PDO $pdo, int $zId, int $doId): bool
{
    $z = klient_detail($pdo, $zId);
    $do = klient_detail($pdo, $doId);
    if (!$z || !$do || $zId === $doId) { return false; }

    $pdo->beginTransaction();

    // Rezervace: stejný termín u obou — nechá se ta cílová.
    $pdo->prepare('DELETE FROM rezervace WHERE email = :z COLLATE NOCASE AND termin_id IN
                   (SELECT termin_id FROM rezervace WHERE email = :do COLLATE NOCASE)')
        ->execute([':z' => $z['email'], ':do' => $do['email']]);
    $pdo->prepare('UPDATE rezervace SET email = :do WHERE email = :z COLLATE NOCASE')
        ->execute([':z' => $z['email'], ':do' => $do['email']]);

    // Pravidelná přihláška: když ji má cílový klient, druhá se zruší.
    $maCil = $pdo->prepare('SELECT COUNT(*) FROM trvale_prihlasky WHERE email = :do COLLATE NOCASE');
    $maCil->execute([':do' => $do['email']]);
    if ((int) $maCil->fetchColumn() > 0) {
        $pdo->prepare('UPDATE trvale_prihlasky SET aktivni = MAX(aktivni, (SELECT MAX(aktivni) FROM trvale_prihlasky
                       WHERE email = :z COLLATE NOCASE)) WHERE email = :do COLLATE NOCASE
                       AND EXISTS (SELECT 1 FROM trvale_prihlasky WHERE email = :z COLLATE NOCASE)')
            ->execute([':z' => $z['email'], ':do' => $do['email']]);
        $pdo->prepare('DELETE FROM trvale_prihlasky WHERE email = :z COLLATE NOCASE')->execute([':z' => $z['email']]);
    } else {
        $pdo->prepare('UPDATE trvale_prihlasky SET email = :do WHERE email = :z COLLATE NOCASE')
            ->execute([':z' => $z['email'], ':do' => $do['email']]);
    }

    $pdo->prepare('INSERT OR IGNORE INTO klient_stitky (klient_id, stitek_id) SELECT :do, stitek_id FROM klient_stitky WHERE klient_id = :z')
        ->execute([':z' => $zId, ':do' => $doId]);

    $poznamka = trim(implode("\n", array_filter([trim((string) $do['poznamka']), trim((string) $z['poznamka'])])));
    $novinky = (int) $do['novinky'] === 1 && (int) $z['novinky'] === 1;
    $odhlaseno = $novinky ? '' : (max((string) $do['odhlaseno'], (string) $z['odhlaseno']) ?: gmdate('Y-m-d H:i:s'));
    $pdo->prepare('UPDATE klienti SET poznamka = :p, novinky = :n, odhlaseno = :o,
                   jmeno = CASE WHEN jmeno = \'\' THEN :j ELSE jmeno END,
                   telefon = CASE WHEN telefon = \'\' THEN :t ELSE telefon END,
                   vytvoreno = MIN(vytvoreno, :v) WHERE id = :id')
        ->execute([':p' => $poznamka, ':n' => $novinky ? 1 : 0, ':o' => $odhlaseno, ':j' => $z['jmeno'],
                   ':t' => $z['telefon'], ':v' => $z['vytvoreno'], ':id' => $doId]);
    $pdo->prepare('DELETE FROM klienti WHERE id = :z')->execute([':z' => $zId]);

    $pdo->commit();

    return true;
}
