<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPlaner (früher Con-Rechner): Rechnen in Cent, Kurse, Teilung, Abrechnung, Übernahme alter Formate, Speichern je Konto unter Sperre, Rechte,
 * CSRF, Import/Export und Seitenausgabe. Dazu die früheren Prüfungen zur Umbenennung con → conplan.
 * Nur Testdaten – keine echten Konten.
 *   php tools/tests/conplan_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/conplan_test.php   (lokales Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Kind-Prozess für die Sperr-Prüfung: hängt $n Ausgaben einzeln an
if (($argv[1] ?? '') === '--worker') {
    [, , $dir, $uid, $n, $tag] = $argv;
    define('DATA_DIR', $dir);
    $cfg = json_decode((string)@file_get_contents($dir . '/../cfg.json'), true);
    if ($cfg) $GLOBALS['__db_cfg'] = $cfg;
    $root = realpath(__DIR__ . '/../..');
    require $root . '/inc/core/pages.php';
    require $root . '/inc/modules/conplan.php';
    for ($i = 0; $i < (int)$n; $i++) {
        con_transaction((int)$uid, function (array &$d) use ($tag, $i) {
            $d['plans'][0]['expenses'][] = con_exp_fill(['id' => "$tag-$i", 'title' => "$tag $i", 'amount' => 1, 'cents' => 100]);
            usleep(1500);
        });
    }
    exit(0);
}

$tmp = sys_get_temp_dir() . '/gncp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/events.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/core/widgets.php';
require_once $root . '/inc/core/format.php';
require $root . '/inc/modules/conplan.php';
require $root . '/inc/modules/conplan/access.php';
require $root . '/inc/modules/conplan/actions.php';
require $root . '/inc/modules/conplan/io.php';
require $root . '/inc/modules/conplan/fx.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $cls = 'InvalidArgumentException'): bool { try { $f(); } catch (Throwable $e) { return $e instanceof $cls; } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
/** sauberer Stand: Dateien/Dokumente und Planer-Tabellen leeren */
$reset = function () use ($db) {
    foreach (array_merge(json_glob(DATA_DIR . '/json/*'), json_glob(DATA_DIR . '/archive/*')) as $old) json_delete($old);
    foreach (['planer_plans', 'planer_accounts', 'planer_feeds'] as $tb) $db->exec('DELETE FROM ' . $tb);
    $db->exec("DELETE FROM settings WHERE key = 'planer_legacy_uid'");
};
$reset();
/** gespeicherter Stand eines Kontos als Text (zum Vergleichen) */
$stored = function (int $uid) use ($db): string {
    $s = $db->prepare('SELECT data FROM planer_accounts WHERE user_id = ?'); $s->execute([$uid]); $a = (string)$s->fetchColumn(); $s->closeCursor();
    $s = $db->prepare('SELECT id, data FROM planer_plans WHERE user_id = ? ORDER BY pos, id'); $s->execute([$uid]);
    return $a . json_encode($s->fetchAll(PDO::FETCH_ASSOC));
};
$rows = function (int $uid) use ($db): int { $s = $db->prepare('SELECT COUNT(*) FROM planer_accounts WHERE user_id = ?'); $s->execute([$uid]); $n = (int)$s->fetchColumn(); $s->closeCursor(); return $n; };

// ---------- Dateien ----------
foreach (['planer.php', 'conplan.php', 'inc/modules/conplan/views/plans.php', 'inc/modules/conplan/views/tasks.php', 'inc/modules/conplan.php', 'inc/modules/conplan/store.php', 'inc/modules/conplan/calc.php', 'inc/modules/conplan/access.php', 'inc/modules/conplan/actions.php',
          'assets/css/conplan.css', 'assets/js/conplan.js', 'assets/i18n/site-conplan.tsv', 'widgets/conplan/widget.php', 'widgets/conplan/widget.css'] as $f) t(is_file("$root/$f"), "Datei $f vorhanden");
foreach (['con.php', 'inc/modules/con.php', 'assets/css/con.css', 'assets/js/con.js', 'widgets/con'] as $f) t(!file_exists("$root/$f"), "alter Name $f existiert nicht mehr (Windows)");
$calcSrc = (string)file_get_contents("$root/inc/modules/conplan/calc.php");
t(!preg_match('/\b(current_user|can\(|require_|load_json|save_json|file_get_contents|file_put_contents|\$_SESSION|\$_GET|\$_POST|setting\()/', $calcSrc), 'calc.php ist rein: keine Rechte-, Datei- oder Sitzungszugriffe');
foreach (glob("$root/inc/modules/conplan/views/*.php") as $f) if (preg_match('/\b(page_is_site_owner|require_permission|can\()/', (string)file_get_contents($f))) { t(false, 'Ansicht fragt Rechte selbst ab: ' . basename($f)); }

$pw = 'Test-Passwort-123!';
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['CpT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$OWNER = auth_account() ? (int)auth_account()['id'] : auth_create('owner' . bin2hex(random_bytes(3)), $pw, 1, 'Besitzerin');
$ADMIN2 = auth_create('adm' . bin2hex(random_bytes(3)), $pw, 1, 'Zweite Admin');
$RICH = auth_create('rich' . bin2hex(random_bytes(3)), $pw, $mkrole(['budget.access', 'planer.use']), 'Mitglied mit Recht');
$NOPERM = auth_create('ohne' . bin2hex(random_bytes(3)), $pw, $mkrole(['community.use']), 'Ohne Planer');
$as = function (?int $uid): ?array {
    if ($uid === null) { unset($_SESSION['auth']); current_user(true); return null; }
    $x = user_load($uid);
    $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)];
    return current_user(true);
};

// ================= Geld, Kurse, Teilung =================
t(con_parse_cents('1.234,56') === 123456 && con_parse_cents('12.5') === 1250 && con_parse_cents('0,1') === 10 && con_parse_cents('19,99') === 1999, 'Beträge werden exakt zu Cent');
t(con_rate_str('0,92') === '0.92' && con_rate_str('1.087') === '1.087' && con_rate_str('0') === '' && con_rate_str('-1') === '' && con_rate_str('101') === '' && con_rate_str('abc') === '' && con_rate_str('0.0000001') === '', 'Kurse: nur Zahlen > 0 und ≤ 100');
t(con_fx(10000, con_micro('0.92')) === 9200 && con_fx(1, con_micro('0.5')) === 1 && con_fx(-1, con_micro('0.5')) === -1, 'Umrechnung kaufmännisch gerundet, auch negativ');
t(con_distribute(100, ['a' => 1, 'b' => 1, 'c' => 1], 'b') === ['a' => 33, 'b' => 34, 'c' => 33], 'Restcent geht zuerst an die zahlende Person');
t(con_distribute(101, ['a' => 1, 'b' => 1, 'c' => 1]) === ['a' => 34, 'b' => 34, 'c' => 33], 'ohne Zahler: in Personen-Reihenfolge');
t(con_distribute(1000, ['a' => 3333, 'b' => 3333, 'c' => 3334]) === ['a' => 333, 'b' => 333, 'c' => 334], 'Prozente als Basispunkte: Rest nach größtem Anteil');
$ok = true; mt_srand(4711);
for ($i = 0; $i < 3000; $i++) {
    $total = mt_rand(0, CON_MAX_CENTS * 2); $k = mt_rand(1, 9); $w = [];
    $scale = mt_rand(0, 1) ? mt_rand(1, CON_MAX_CENTS) : 5;
    for ($j = 0; $j < $k; $j++) $w["p$j"] = mt_rand(1, $scale);
    $d = con_distribute($total, $w, 'p' . mt_rand(0, $k - 1));
    $sum = array_sum($w);
    if (array_sum($d) !== $total || min($d) < 0) $ok = false;
    foreach ($d as $id => $v) if (abs($v - $total * ($w[$id] / $sum)) > 1.001) $ok = false;
}
t($ok, 'Zufallstest Teilung (3000 ×): Summe = Betrag, nichts negativ, höchstens 1 Cent neben dem genauen Anteil');

$people = [['id' => 'me', 'name' => 'Ich', 'me' => true], ['id' => 'a', 'name' => 'Alex'], ['id' => 'b', 'name' => 'Robin']];
$mkcon = function (array $ex, array $more = []) use ($people) { return con_fill(con_blank($more + ['people' => $people, 'expenses' => $ex, 'start' => '2027-08-18', 'end' => '2027-08-22', 'budget' => 900])); };
$ex = function (array $o) { return con_exp_fill($o + ['id' => 'e' . bin2hex(random_bytes(4)), 'title' => 'x', 'amount' => ($o['cents'] ?? 0) / 100, 'status' => 'paid', 'date' => '2027-01-01', 'payer' => 'me']); };

// Fremdwährung: je Währung ein Kurs, fehlender Kurs wird gemeldet
$c = $mkcon([$ex(['cents' => 10000, 'currency' => 'USD']), $ex(['cents' => 3000, 'currency' => 'GBP'])], ['currency' => 'USD', 'rates' => ['USD' => '0.92']]);
$r = con_calc($c, '2027-01-02');
t($r['total'] === 9200 && count($r['missing']) === 1 && $r['missing'][0]['currency'] === 'GBP', 'USD mit Kurs gerechnet, GBP ohne Kurs nicht mitgezählt und gemeldet („Kurs fehlt“)');
$c['rates']['GBP'] = '1.17';
t(con_calc($c, '2027-01-02')['total'] === 9200 + 3510, 'mit eigenem GBP-Kurs stimmt die Summe (nicht mit dem USD-Kurs)');
$c['expenses'][0]['rate'] = '0.9'; $c['rates']['USD'] = '2';
t(con_exp_eur($c, $c['expenses'][0])['total'] === 9000, 'festgeschriebener Kurs am Zahltag gewinnt über den Con-Kurs');

// Abrechnung nur aus wirklich Bezahltem
$c = $mkcon([$ex(['cents' => 30000, 'status' => 'open']), $ex(['cents' => 900]), $ex(['cents' => 6000, 'status' => 'planned'])]);
$r = con_calc($c, '2027-01-02');
t($r['balance'] === ['me' => 600, 'a' => -300, 'b' => -300], '„Gebucht, noch offen“ zählt nicht als bezahlt');
t($r['balance_after'] === ['me' => 20600, 'a' => -10300, 'b' => -10300], 'Vorschau „nach allen offenen Zahlungen“ getrennt, Geplantes nie');
t($r['my'] === 10000 + 300 + 2000 && $r['my_paid'] === 300 && $r['my_open'] === 10000 && $r['my_planned'] === 2000, 'mein Anteil nach bezahlt/offen/geplant');
// Teilzahlung
$c = $mkcon([$ex(['cents' => 30000, 'status' => 'open', 'payments' => [['id' => 'z1', 'cents' => 9000, 'date' => '2027-01-01', 'rate' => '']]])]);
$r = con_calc($c, '2027-01-02');
t($r['balance'] === ['me' => 6000, 'a' => -3000, 'b' => -3000] && $r['my_paid'] === 3000 && $r['my_open'] === 7000, 'Teilzahlung: nur der bezahlte Teil wird verrechnet');
// Ausgleich erledigt (auch Teilbetrag)
$c['settlements'] = [['id' => 'x1', 'from' => 'a', 'to' => 'me', 'cents' => 1000, 'date' => '2027-01-02', 'note' => '']];
$r = con_calc($c, '2027-01-02');
t($r['balance'] === ['me' => 5000, 'a' => -2000, 'b' => -3000] && $r['transfers'] === [['from' => 'b', 'to' => 'me', 'cents' => 3000], ['from' => 'a', 'to' => 'me', 'cents' => 2000]], 'Ausgleich (Teilbetrag) mindert die Schuld, Vorschläge in Cent');
// Pfand zählt getrennt
$c = $mkcon([$ex(['cents' => 20000, 'deposit' => true]), $ex(['cents' => 300])]);
$r = con_calc($c, '2027-01-02');
t($r['total'] === 300 && $r['deposit_open'] === 20000 && $r['balance']['a'] === -100, 'Pfand/Kaution: eigene Zahl, nicht in Kosten oder Abrechnung');
// ungleiche Teilung
$r = con_calc($mkcon([$ex(['cents' => 1000, 'split_mode' => 'shares', 'split_values' => ['me' => 200, 'a' => 100]])]), '2027-01-02');
t($r['share'] === ['me' => 667, 'a' => 333, 'b' => 0], 'Anteile 2:1');
$r = con_calc($mkcon([$ex(['cents' => 1000, 'split_mode' => 'fixed', 'split_values' => ['a' => 250, 'b' => 750]])]), '2027-01-02');
t($r['share'] === ['me' => 0, 'a' => 250, 'b' => 750] && $r['balance']['me'] === 1000, 'feste Beträge');

// Zufallstest Abrechnung
$ok = true; $cur = ['EUR', 'USD', 'GBP'];
for ($i = 0; $i < 400; $i++) {
    $exs = [];
    for ($j = mt_rand(1, 12); $j > 0; $j--) {
        $cents = mt_rand(1, 500000); $mode = ['equal', 'shares', 'percent'][mt_rand(0, 2)];
        $vals = $mode === 'shares' ? ['me' => mt_rand(1, 500), 'a' => mt_rand(0, 500), 'b' => mt_rand(0, 500)] : ['me' => 2500, 'a' => 2500, 'b' => 5000];
        $pay = mt_rand(0, 3) === 0 ? [['id' => 'z', 'cents' => mt_rand(1, $cents), 'date' => '', 'rate' => '']] : [];
        $exs[] = $ex(['cents' => $cents, 'currency' => $cur[mt_rand(0, 2)], 'status' => ['paid', 'open', 'planned'][mt_rand(0, 2)], 'payer' => ['me', 'a', 'b'][mt_rand(0, 2)], 'split_mode' => $mode, 'split_values' => $mode === 'equal' ? [] : $vals, 'payments' => $pay]);
    }
    $r = con_calc($mkcon($exs, ['rates' => ['USD' => '0.9137', 'GBP' => '1.1733']]), '2027-01-02');
    if (array_sum($r['balance']) !== 0 || array_sum($r['balance_after']) !== 0 || array_sum($r['share']) !== $r['total'] || $r['my_paid'] + $r['my_open'] + $r['my_planned'] !== $r['my']) $ok = false;
    $bal = $r['balance'];
    foreach ($r['transfers'] as $tr) { $bal[$tr['from']] += $tr['cents']; $bal[$tr['to']] -= $tr['cents']; if ($tr['cents'] <= 0) $ok = false; }
    if (array_filter($bal)) $ok = false;
}
t($ok, 'Zufallstest Abrechnung (400 Cons): Salden-Summe 0, Anteile = Betrag, Ausgleich stellt alle auf 0');

// ================= Tage, Nächte, Sommerzeit, Schaltjahr =================
$dd = function ($s, $e, $today = '2027-01-01') { return con_days(['start' => $s, 'end' => $e], $today); };
t($dd('2027-03-27', '2027-03-29')['nights'] === 2 && $dd('2027-10-30', '2027-11-01')['nights'] === 2, 'Sommerzeit-Umstellung: Nächte stimmen');
t($dd('2028-02-27', '2028-03-01')['days'] === 4 && $dd('2027-12-30', '2028-01-02')['nights'] === 3, 'Schalttag und Jahreswechsel');
t($dd('2027-08-18', '2027-08-22', '2027-08-18')['phase'] === 'running' && $dd('2027-08-18', '2027-08-22', '2027-08-22')['left'] === 1 && $dd('2027-08-18', '2027-08-22', '2027-08-23')['phase'] === 'after' && $dd('2027-08-18', '', '2027-08-17')['until'] === 1, 'Phasen an den Grenzen');
t(con_add_year('2028-02-29') === '2029-02-28' && con_add_year('2027-02-28') === '2028-02-28' && con_add_year('2027-08-18') === '2028-08-18' && con_date('2027-02-30') === '' && con_date('2028-02-29') === '2028-02-29', '+1 Jahr: 29.02. → 28.02., ungültige Daten abgelehnt');

// Tagesbudget: Unverbrauchtes verteilt sich
$c = $mkcon([$ex(['cents' => 40000, 'category' => 'hotel', 'date' => '2027-08-18'])], ['budget' => 900, 'people' => [$people[0]]]);
$r = con_calc($c, '2027-08-18');
t($r['daily'] === 10000 && $r['left_today'] === 10000, 'Tagesbudget: Hotel zählt fix, Rest auf 5 Tage');
$c['expenses'][] = $ex(['cents' => 2000, 'category' => 'food', 'date' => '2027-08-18']);
t(con_calc($c, '2027-08-18')['left_today'] === 8000, 'heutige Ausgabe mindert „Heute noch“');
t(con_calc($c, '2027-08-19')['daily'] === 12000, 'nicht Verbrauchtes verteilt sich auf die Resttage');
t(con_headline($c, con_calc($c, '2027-08-19'))['label'] === 'Heute noch' && con_headline($c, con_calc($c, '2027-09-01'))['label'] === 'Gekostet' && con_headline($c, con_calc($c, '2027-08-01'))['label'] === 'Alles bezahlt', 'Hauptaussage je Phase');

// Was wäre wenn
$c = $mkcon([$ex(['cents' => 40000, 'category' => 'hotel', 'split' => ['me', 'a']])]);
$r = con_calc($c, '2027-01-02');
t(con_whatif($c, $r, 0, -1)['my'] === 15000 && con_whatif($c, $r, 2, 0)['my'] === 10000, 'Was-wäre-wenn: eine Nacht weniger bzw. zwei Personen mehr im Zimmer');
// Überschneidungen
$s = con_schedule(['schedule' => [['id' => '1', 'date' => '2027-08-18', 'time' => '18:00', 'end' => '19:00'], ['id' => '2', 'date' => '2027-08-18', 'time' => '18:30', 'end' => ''], ['id' => '3', 'date' => '2027-08-18', 'time' => '23:00', 'end' => '01:00'], ['id' => '4', 'date' => '2027-08-19', 'time' => '00:30', 'end' => '02:00'], ['id' => '5', 'date' => '2027-08-19', 'time' => '10:00', 'end' => '11:00']]]);
t(array_column($s, 'overlap') === [true, true, true, true, false] && $s[2]['to'] === '2027-08-19 01:00', 'Zeitplan: Überschneidungen (auch über Mitternacht) erkannt');

// Schnellstart
$in = con_estimate_input(['name' => 'EF', 'start' => '2027-08-18', 'end' => '2027-08-22', 'persons' => '2', 'per_room' => '2', 'room_night' => '120', 'travel_price' => '80', 'ticket' => '100', 'food_day' => '20', 'den' => '50', 'buffer' => '10']);
$est = con_estimate($in);
t($est['sub'] === 24000 + 8000 + 10000 + 10000 + 5000 && $est['buffer'] === 5700 && $est['my'] === 62700 && $est['per_day'] === 12540 && $est['group'] === 125400 && $est['per_person'] === 62700, 'Schnellstart: Summe, je Tag, je Person');
$est = con_estimate(con_estimate_input(['nights' => '3', 'persons' => '3', 'travel_mode' => 'auto', 'km' => '300', 'consumption' => '6,5', 'fuel' => '1,79', 'extra' => '10']));
t($est['rows'][0]['group'] === 7981 && $est['rows'][0]['mine'] === 2660 && $est['in']['days'] === 4, 'Schnellstart Auto: Sprit + Maut geteilt');

// ================= Übernahme alter Formate =================
$legacyV2 = ['version' => 2, 'active' => 'ef', 'imported' => ['con_old_2024-09-01_101010.json'], 'extra_top' => 'bleibt', 'cons' => [
    ['id' => 'ef', 'name' => 'EF', 'icon' => '🐾', 'start' => '2027-08-18', 'end' => '2027-08-22', 'budget' => 500.0, 'currency' => 'USD', 'fx_rate' => 0.92, 'status' => 'planned', 'mystery' => 'alt',
     'people' => [['id' => 'me', 'name' => 'Ich', 'me' => true]], 'expenses' => [
        ['id' => 'e1', 'title' => 'Hotel', 'amount' => 199.99, 'currency' => 'USD', 'status' => 'paid', 'category' => 'hotel', 'foo' => 1],
        ['id' => 'e2', 'title' => 'Ticket', 'amount' => 50, 'currency' => 'USD', 'status' => 'open', 'category' => 'Ticket'],
        ['id' => 'e3', 'title' => 'Alt', 'amount' => 10, 'currency' => 'GBP', 'status' => 'paid', 'category' => 'other']]]]];
$rawV2 = json_encode($legacyV2);
save_json(CON_FILE, $legacyV2);
$rawV2 = con_read_raw(CON_FILE);
$d1 = con_load($OWNER); $d2 = con_load($OWNER);
t($d1 === $d2 && $d1['version'] === 3 && isset($d1['plans']) && !isset($d1['cons']), 'v2 → v3 im Speicher, bei jedem Lesen dieselben Daten');
t(con_read_raw(CON_FILE) === $rawV2 && $rows($OWNER) === 0, 'Lesen (GET) schreibt nichts');
$p = $d1['plans'][0];
t($p['art'] === 'con' && $p['rates'] === ['USD' => '0.92'] && $p['mystery'] === 'alt' && $d1['extra_top'] === 'bleibt' && $p['expenses'][0]['foo'] === 1 && $p['expenses'][0]['amount'] === 199.99 && $p['expenses'][0]['cents'] === 19999 && $p['expenses'][1]['category'] === 'ticket', 'alte Felder bleiben, Cent, Kurs, Kategorie, Art „con“');
t($p['expenses'][0]['rate'] === '0.92' && $p['expenses'][1]['rate'] === '' && $p['expenses'][2]['rate'] === '', 'bisheriger Kurs: bezahlte USD festgeschrieben, andere Währung ohne Kurs');
$r = con_calc($p, '2027-01-01');
t($r['total'] === 18399 + 4600 && count($r['missing']) === 1, 'Summen wie bisher für die Con-Währung, fremde Währung als „Kurs fehlt“');
con_transaction($OWNER, function (array &$d) { $d['plans'][0]['notes'] = 'neu'; });
t(con_read_raw(CON_FILE . '.v2-backup') === $rawV2 && con_read_raw(CON_FILE) === $rawV2, 'erstes Speichern: Sicherung .v2-backup, alte Datei unverändert');
t(con_load($OWNER)['plans'][0]['notes'] === 'neu' && $rows($OWNER) === 1 && setting('planer_legacy_uid') === (string)$OWNER, 'neuer Stand in den Tabellen beim Konto der Besitzerin');
con_transaction($OWNER, function (array &$d) { con_do($d, 'ef', ['action' => 'rates_save', 'rates' => ['USD' => '1,5', 'GBP' => '1,2']]); });
$p = con_load($OWNER)['plans'][0];
t(con_exp_eur($p, $p['expenses'][0])['total'] === 18399 && con_exp_eur($p, $p['expenses'][1])['total'] === 7500 && con_exp_eur($p, $p['expenses'][2])['total'] === 1200, 'neuer Con-Kurs: Bezahltes unverändert, Offenes neu');

// v1 und Archiv
$reset();
save_json(CON_FILE, ['con_name' => 'Alte Con', 'total_budget' => '300', 'con_docs' => 'Reisepläne, Orga-Infos und wichtige Notizen hier hinterlegen...', 'expenses' => [['title' => 'Bahn', 'amount' => '49.90', 'category' => 'Bahn', 'status' => 'Offen', 'date' => '03.05.2024 12:00', 'docs' => 'PayPal']]]);
save_json(CON_ARCHIVE_DIR . 'con_Alt_2023-09-02_120000.json', ['con_name' => 'Archiv-Con', 'total_budget' => 100, 'expenses' => [['id' => 'a1', 'title' => 'Ticket', 'amount' => 75, 'category' => 'Ticket', 'status' => 'Bezahlt']]]);
$rawV1 = con_read_raw(CON_FILE);
$d = con_load($OWNER); $again = con_load($OWNER);
t($d === $again && array_column($d['plans'], 'name') === ['Alte Con', 'Archiv-Con'] && $d['plans'][0]['expenses'][0]['cents'] === 4990 && $d['plans'][0]['expenses'][0]['status'] === 'open' && $d['plans'][0]['expenses'][0]['date'] === '2024-05-03' && $d['plans'][0]['notes'] === '', 'v1-Format und Archiv übernommen (auch im MySQL-Betrieb), feste IDs');
t($d['plans'][1]['status'] === 'done' && $d['plans'][1]['end'] === '2023-09-02' && $d['plans'][1]['expenses'][0]['cents'] === 7500, 'Archiv-Con ist „vorbei“');
con_transaction($OWNER, function (array &$x) {});
t(con_read_raw(CON_FILE . '.v1-backup') === $rawV1, 'Sicherung .v1-backup');
t(count(con_load($OWNER)['plans']) === 2, 'Archiv wird nicht doppelt übernommen');

// kaputte Daten werden nie überschrieben
$db->prepare("UPDATE planer_plans SET data = '{kaputt' WHERE user_id = ? AND pos = 0")->execute([$OWNER]);
$snap = $stored($OWNER);
t(throws(function () use ($OWNER) { con_load($OWNER); }, 'ConStoreError') && throws(function () use ($OWNER) { con_transaction($OWNER, function (array &$x) {}); }, 'ConStoreError') && $stored($OWNER) === $snap, 'beschädigter Plan: Fehler statt stillem Überschreiben');
$reset();
// Stand aus der Datei je Konto (Zwischenstufe vor den Tabellen) wird übernommen
save_json(con_file($NOPERM), ['version' => 3, 'active' => 'd', 'plans' => [con_fill(con_blank(['id' => 'd', 'name' => 'Aus Datei je Konto']))]]);
t(con_load($NOPERM)['plans'][0]['name'] === 'Aus Datei je Konto' && $rows($NOPERM) === 0, 'Datei je Konto wird gelesen');
con_transaction($NOPERM, function (array &$x) {});
json_delete(con_file($NOPERM));
t(con_load($NOPERM)['plans'][0]['name'] === 'Aus Datei je Konto' && $rows($NOPERM) === 1, 'und beim ersten Speichern in die Tabellen übernommen');
save_json(CON_FILE, ['version' => 2, 'active' => 'x', 'imported' => [], 'cons' => [['id' => 'x', 'name' => 'Test', 'expenses' => []]]]);
con_transaction($OWNER, function (array &$x) {});
t(throws(function () { con_upgrade(['version' => 9]); }, 'ConStoreError'), 'Daten einer neueren Version werden nicht angefasst');

// ================= Aktionen =================
$pid = con_load($OWNER)['plans'][0]['id'];
$do = function (array $post, ?int $uid = null, ?string $plan = null) use ($OWNER, &$pid) { return con_transaction($uid ?? $OWNER, function (array &$d) use ($post, $plan, &$pid) { return con_do($d, $plan ?? $pid, $post); }); };
$get = function () use ($OWNER, &$pid) { $d = con_load($OWNER); return $d['plans'][con_index($d, $pid)]; };
$do(['action' => 'con_save', 'id' => $pid, 'name' => 'Test EF', 'start' => '2028-02-27', 'end' => '2028-03-01', 'currency' => 'USD', 'fx_rate' => '0,9', 'budget' => '1.000']);
$do(['action' => 'person_save', 'name' => 'Alex']);
$a = $get()['people'][1]['id'];
$do(['action' => 'exp_save', 'title' => 'Zimmer', 'per' => 'night', 'qty' => '', 'unit' => '55,50', 'currency' => 'EUR', 'status' => 'open', 'category' => 'hotel']);
$e = end($get()['expenses']);
t($e['cents'] === 16650 && $e['qty'] === 3 && $e['plan_cents'] === 16650, 'wiederkehrend je Nacht: 3 × 55,50 (Schaltjahr-Con)');
t(throws(function () use ($do, $a) { $do(['action' => 'exp_save', 'title' => 'p', 'amount' => '10', 'split_mode' => 'percent', 'split_val' => ['me' => '50', $a => '49']]); }), 'Prozente ≠ 100 abgelehnt');
t(throws(function () use ($do, $a) { $do(['action' => 'exp_save', 'title' => 'p', 'amount' => '10', 'split_mode' => 'fixed', 'split_val' => ['me' => '5', $a => '4']]); }), 'feste Beträge ≠ Summe abgelehnt');
t(throws(function () use ($do) { $do(['action' => 'exp_save', 'title' => '', 'amount' => '10']); }) && throws(function () use ($do) { $do(['action' => 'exp_save', 'title' => 'x', 'amount' => '-1']); }) && throws(function () use ($do) { $do(['action' => 'exp_save', 'title' => 'x', 'amount' => '99999999']); }), 'leer, 0/negativ und riesig abgelehnt');
$n0 = count($get()['expenses']);
$do(['action' => 'exp_payment', 'id' => $e['id'], 'amount' => '50', 'date' => '2027-01-05']);
$do(['action' => 'exp_payment', 'id' => $e['id'], 'amount' => '116,50']);
t(end($get()['expenses'])['status'] === 'paid' && throws(function () use ($do, $e) { $do(['action' => 'exp_payment', 'id' => $e['id'], 'amount' => '1']); }), 'Anzahlung + Rest = bezahlt, nicht mehr als offen');
$do(['action' => 'exp_save', 'title' => 'Dollar', 'amount' => '10', 'currency' => 'USD', 'status' => 'paid']);
t(end($get()['expenses'])['rate'] === '0.9', 'bezahlt in Fremdwährung: Kurs am Zahltag festgeschrieben');
$do(['action' => 'con_save', 'id' => $pid, 'name' => 'Test EF', 'currency' => 'USD', 'fx_rate' => '2', 'start' => '2028-02-27', 'end' => '2028-03-01']);
$p = $get();
t(con_exp_eur($p, end($p['expenses']))['total'] === 900, 'späterer Con-Kurs ändert Bezahltes nicht');
// Löschen + Rückgängig
$eid = $p['expenses'][0]['id'];
$res = $do(['action' => 'exp_delete', 'id' => $eid]);
t($res['undo'] === ['action' => 'exp_undelete', 'id' => $eid] && con_item_index($get()['expenses'], $eid) === null, 'Ausgabe gelöscht, Rückgängig angeboten');
$do(['action' => 'exp_undelete', 'id' => $eid]);
t(con_item_index($get()['expenses'], $eid) === 0, 'Rückgängig stellt sie an alter Stelle wieder her');
// Schnellerfassung
$do(['action' => 'exp_save', 'quick' => '1', 'amount' => '4,20', 'category' => 'food', 'status' => 'paid']);
$q = end($get()['expenses']);
t($q['title'] === 'Essen & Trinken' && $q['split'] === ['me'] && $q['date'] === con_today(), 'Schnellerfassung: nur ich, heute, Titel = Kategorie');
// Ausgleich
$do(['action' => 'settle_add', 'from' => $a, 'to' => 'me', 'amount' => '1,23']);
t(throws(function () use ($do, $a) { $do(['action' => 'person_delete', 'id' => $a]); }), 'Person mit Ausgleichszahlungen kann nicht entfernt werden');
$do(['action' => 'settle_del', 'id' => $get()['settlements'][0]['id']]);
$do(['action' => 'exp_save', 'title' => 'Nur Alex', 'amount' => '5', 'split' => [$a]]);
$do(['action' => 'person_delete', 'id' => $a]);
t(end($get()['expenses'])['split'] === ['me'] && count($get()['people']) === 1, 'entfernte Person: ihr Anteil geht an mich, nicht an „alle“');
// +1 Jahr, 29.02.
$do(['action' => 'con_save', 'id' => $pid, 'name' => 'Schalt 2028', 'currency' => 'EUR', 'start' => '2028-02-29', 'end' => '2028-03-02']);
$res = $do(['action' => 'con_duplicate']);
$d = con_load($OWNER); $copy = $d['plans'][con_index($d, $res['cid'])];
t($copy['start'] === '2029-02-28' && $copy['end'] === '2029-03-02' && $copy['name'] === 'Schalt 2029' && !array_filter($copy['expenses'], function ($x) { return $x['status'] !== 'planned' || $x['payments']; }), '„Als Vorlage +1 Jahr“ vom 29.02.: 28.02., gleich viele Nächte, alles geplant');
$do(['action' => 'con_delete'], null, $res['cid']);
t(con_index(con_load($OWNER), $res['cid']) === null, 'Con gelöscht');
$do(['action' => 'con_undelete', 'id' => $res['cid']]);
t(con_index(con_load($OWNER), $res['cid']) !== null, 'gelöschte Con wiederhergestellt');
// Packliste: Vorlagen, Menge, Hin/Rück
$do(['action' => 'pack_add', 'group' => 'T', 'text' => "Socken\nKabel", 'qty' => '3']);
$pk = $get()['packing'][0];
$do(['action' => 'pack_toggle', 'id' => $pk['id'], 'dir' => 'back', 'on' => '1']); $do(['action' => 'pack_toggle', 'id' => $pk['id'], 'dir' => 'back', 'on' => '1']);
t($get()['packing'][0]['done_back'] === true && $get()['packing'][0]['done'] === false && $get()['packing'][0]['qty'] === 3, 'Packliste: Rückreise getrennt, doppeltes Senden ändert nichts');
$do(['action' => 'pack_tpl_save', 'name' => 'Meine']);
$tid = con_load($OWNER)['pack_templates'][0]['id'];
$do(['action' => 'pack_delete', 'id' => $pk['id']]); $do(['action' => 'pack_template', 'tpl' => $tid]);
t(count($get()['packing']) === 2 && $get()['packing'][1]['qty'] === 3, 'eigene Vorlage speichern und anwenden');
// Schnellstart übernehmen
$res = $do(['action' => 'estimate_apply', 'name' => 'Neu', 'start' => '2027-05-01', 'end' => '2027-05-03', 'room_night' => '100', 'ticket' => '40', 'buffer' => '10', 'persons' => '1']);
$d = con_load($OWNER); $new = $d['plans'][con_index($d, $res['cid'])];
t($new['name'] === 'Neu' && $new['buffer_pct'] === 10 && array_column($new['expenses'], 'cents') === [20000, 4000] && array_column($new['expenses'], 'status') === ['planned', 'planned'], 'Schnellstart als geplante Ausgaben übernommen');
t(con_calc($new, '2027-01-01')['forecast'] === 26400, 'Prognose = Summe + Puffer auf Geschätztes');

// Budget-Verknüpfung: ein Posten je Con
$as($OWNER);
save_json(DATA_DIR . '/json/budget_data.json', ['month_name' => 'Januar 2027', 'entries' => [['id' => 'b1', 'title' => 'Miete']]]);
$do(['action' => 'to_budget']); $do(['action' => 'to_budget']);
$b = load_json(DATA_DIR . '/json/budget_data.json', []);
t(count($b['entries']) === 2 && $b['entries'][0]['title'] === 'Miete' && !empty($b['entries'][1]['con_id']) && strpos($b['entries'][1]['docs'], 'planer.php?c=') === 0, 'Budget: genau ein verlinkter Posten je Con, anderes bleibt');
$as($RICH);
t(!con_may('budget') && throws(function () use ($do) { $do(['action' => 'to_budget']); }), 'Budget-Übernahme nur für die Besitzerin (nicht für andere mit budget.access)');
$as($OWNER);

// ================= Zwei Konten =================
$before = $stored($OWNER);
$ownPlan = con_load($OWNER)['plans'][0];
$other = con_load($RICH);
t($other['plans'] === [] && $other['active'] === '' && !$other['imported'], 'zweites Konto: leerer Start ohne Beispiel, sieht weder Bestand noch Archiv');
foreach ([['action' => 'exp_save', 'title' => 'fremd', 'amount' => '1'], ['action' => 'con_delete'], ['action' => 'con_archive'], ['action' => 'notes_save', 'notes' => 'x'], ['action' => 'task_save', 'title' => 'x'], ['action' => 'exp_delete', 'id' => $ownPlan['expenses'][0]['id']]] as $post)
    t(throws(function () use ($do, $post, $RICH, $ownPlan) { $do($post, $RICH, $ownPlan['id']); }), 'fremde Plan-Nummer: ' . $post['action'] . ' abgelehnt');
t(throws(function () use ($do, $RICH) { $do(['action' => 'con_undelete', 'id' => 'geraten'], $RICH, ''); }), 'fremder Papierkorb ist nicht erreichbar');
$res = $do(['action' => 'estimate_apply', 'name' => 'B', 'ticket' => '5', 'target' => $ownPlan['id']], $RICH, '');
$do(['action' => 'notes_save', 'notes' => 'von B'], $RICH, $res['cid']);
t($stored($OWNER) === $before && con_load($RICH)['plans'][0]['notes'] === 'von B' && $res['cid'] !== $ownPlan['id'], 'zweites Konto ändert nie die Daten des ersten');
t(strpos(con_export_json(con_load($RICH), $ownPlan['id']), '"plans":[]') !== false, 'Export fremder Plan-Nummer ist leer');
t(throws(function () { con_load(0); }, 'ConStoreError'), 'ohne Konto-Nummer kein Zugriff');

// ================= Planarten & Aufgaben =================
foreach (['con', 'reise', 'event', 'alltag'] as $art) {
    $res = $do(['action' => 'plan_new', 'art' => $art, 'name' => "Neu $art", 'template' => '1'], $RICH, '');
    $d = con_load($RICH); $p = $d['plans'][con_index($d, $res['cid'])];
    t($p['art'] === $art && count($p['tasks']) === count(CON_ARTS[$art]['tasks']) && (CON_ARTS[$art]['pack'] === []) === ($p['packing'] === []) && $d['active'] === $res['cid'], "Planart $art mit Vorlage");
}
$rp = $res['cid'];
$do(['action' => 'task_save', 'title' => 'Miete', 'due' => '2027-01-31', 'repeat' => 'month', 'who' => 'Alex'], $RICH, $rp);
$d = con_load($RICH); $p = $d['plans'][con_index($d, $rp)]; $task = end($p['tasks']);
t($task['who'] === 'Alex' && $task['repeat'] === 'month', 'Aufgabe mit Zuständigkeit und Wiederholung');
$do(['action' => 'task_toggle', 'id' => $task['id']], $RICH, $rp);
$d = con_load($RICH); $pt = $d['plans'][con_index($d, $rp)]['tasks']; $task2 = end($pt);
t($task2['done'] === false && $task2['due'] === con_next_due('2027-01-31', 'month') && $task2['done_at'] === con_today(), 'wiederkehrend: erledigt setzt die nächste Fälligkeit');
t(con_next_due('2027-01-31', 'month', '2027-01-31') === '2027-02-28' && con_next_due('2027-01-31', 'month', '2027-03-01') === '2027-03-31' && con_next_due('2028-02-29', 'year', '2028-02-29') === '2029-02-28' && con_next_due('2027-05-01', 'week', '2027-05-20') === '2027-05-22', 'Wiederholung: Monatsende, 29.02., Überfälliges springt in die Zukunft');
$do(['action' => 'task_save', 'title' => 'Einmal', 'due' => con_today()], $RICH, $rp);
$d = con_load($RICH); $p = $d['plans'][con_index($d, $rp)]; $task = end($p['tasks']);
t(in_array('task', array_column(con_next($p, con_calc($p)), 'kind'), true), 'fällige Aufgabe steht unter „Als Nächstes“');
$do(['action' => 'task_toggle', 'id' => $task['id']], $RICH, $rp);
$d = con_load($RICH); $pt = $d['plans'][con_index($d, $rp)]['tasks']; t(end($pt)['done'] === true, 'einmalige Aufgabe erledigt');
$do(['action' => 'con_archive'], $RICH, $rp);
$d = con_load($RICH); t($d['plans'][con_index($d, $rp)]['archived'] === true && $d['active'] !== '', 'archivieren');
$do(['action' => 'sched_save', 'title' => 'Zug', 'date' => '2027-05-01', 'time' => '10:00', 'address' => 'Hauptbahnhof 1, Hamburg', 'ref' => 'ABC123', 'link' => 'example.org/x'], $RICH, $rp);
$d = con_load($RICH); $p = $d['plans'][con_index($d, $rp)]; $ics = str_replace("\r\n ", '', con_export_ics($p));
t($p['schedule'][0]['link'] === 'https://example.org/x' && strpos($ics, 'ABC123') !== false && strpos($ics, 'Hauptbahnhof 1\\, Hamburg') !== false && strpos($ics, 'Aufgabe: Miete') !== false, 'Zeitplan mit Adresse, Buchungsnummer, Link; auch im Kalender');

// ================= Obergrenzen =================
t(CON_LIMITS['plans'] === 100 && CON_LIMITS['expenses'] === 1000 && CON_MAX_ACCOUNT_BYTES === 5000000, 'Obergrenzen je Konto als Konstanten');
$had = count(con_load($RICH)['plans']);
t(throws(function () use ($RICH) { con_transaction($RICH, function (array &$d) { for ($i = 0; $i < CON_LIMITS['plans']; $i++) $d['plans'][] = con_blank(); }); }) && count(con_load($RICH)['plans']) === $had, 'Obergrenze Pläne greift, nichts gespeichert');
t(throws(function () use ($RICH) { con_transaction($RICH, function (array &$d) { $d['plans'][0]['expenses'] = array_fill(0, CON_LIMITS['expenses'] + 1, con_exp_fill(['id' => 'x', 'amount' => 1])); }); }), 'Obergrenze Einträge greift');
t(throws(function () use ($RICH) { con_transaction($RICH, function (array &$d) { for ($i = 0; $i < 90; $i++) $d['plans'][] = con_blank(['notes' => str_repeat('x', 60000)]); }); }), 'Obergrenze Größe greift');
t(!throws(function () { con_check_limits(['plans' => array_fill(0, 120, []), 'pack_templates' => []], ['plans' => array_fill(0, 119, []), 'pack_templates' => []], 10, 9); }), 'alter, größerer Bestand bleibt nutzbar (nur Wachsen wird abgelehnt)');

if ((time() % 60) > 56) sleep(4);
$db->prepare('UPDATE planer_accounts SET minute = ?, hits = ? WHERE user_id = ?')->execute([intdiv(time(), 60), CON_RATE_PER_MIN, $RICH]);
t(throws(function () use ($RICH) { con_transaction($RICH, function (array &$d) {}); }) && !throws(function () use ($OWNER) { con_transaction($OWNER, function (array &$d) {}); }), 'Grenze je Konto und Minute (andere Konten unberührt)');
$db->prepare('UPDATE planer_accounts SET hits = 0 WHERE user_id = ?')->execute([$RICH]);

// ================= Gleichzeitiges Speichern (zwei Prozesse) =================
$start = count(con_load($OWNER)['plans'][0]['expenses']);
$procs = [];
foreach (['A', 'B', 'C'] as $tag) $procs[] = proc_open([PHP_BINARY, __FILE__, '--worker', DATA_DIR, (string)$OWNER, '25', $tag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$tag]);
$codes = [];
foreach ($procs as $k => $pr) { $tag = ['A', 'B', 'C'][$k]; stream_get_contents($pipes[$tag][1]); $err = stream_get_contents($pipes[$tag][2]); if ($err) echo $err; $codes[] = proc_close($pr); }
$ids = array_column(con_load($OWNER)['plans'][0]['expenses'], 'id');
t($codes === [0, 0, 0] && count($ids) === $start + 75 && count(array_unique($ids)) === count($ids), 'drei Prozesse × 25 Einträge: keiner geht verloren');

// ================= Export & Import =================
$do(['action' => 'exp_save', 'title' => '=HYPERLINK("http://evil")', 'amount' => '1', 'docs' => '+cmd|x']);
$csv = con_export_csv($get());
t(strpos($csv, "'=HYPERLINK") !== false && strpos($csv, ";'+cmd|x") !== false && !preg_match('/(^|;)"?=HYPER/m', $csv), 'CSV gegen Formel-Einschleusung');
t(strpos(con_export_ics($get() + ['x' => 1]), 'BEGIN:VCALENDAR') === 0, 'ICS-Export');
$json = con_export_json(con_load($OWNER));
$parsed = con_import_parse($json);
t(count($parsed['cons']) === count(con_load($OWNER)['plans']) && count($parsed['pack_templates']) === 1, 'eigener Export ist importierbar');
$sumA = array_map(function ($c) { return con_calc($c, '2027-01-01')['my']; }, con_load($OWNER)['plans']);
$sumB = array_map(function ($c) { return con_calc($c, '2027-01-01')['my']; }, $parsed['cons']);
t($sumA === $sumB, 'Export → Import rechnet identisch');
$have = count(con_load($OWNER)['plans']); $first = con_load($OWNER)['plans'][0];
$do(['action' => 'import_apply', 'payload' => base64_encode($json)]);
$d = con_load($OWNER);
t(count($d['plans']) === 2 * $have && $d['plans'][0] == $first && count(array_unique(array_column($d['plans'], 'id'))) === 2 * $have, 'Import ergänzt, überschreibt nie (neue IDs)');
foreach (['leer' => '', 'kein JSON' => 'xx{', 'falsches Format' => '{"a":1}', 'riesig' => str_repeat(' ', CON_IMPORT_MAX_BYTES + 1), 'zu tief' => str_repeat('[', 100) . str_repeat(']', 100),
          'zu viele' => json_encode(['version' => 3, 'plans' => array_fill(0, 101, ['name' => 'x'])]), 'neuere Version' => json_encode(['version' => 9, 'plans' => [[]]]), 'fremdes Format' => json_encode(['format' => 'x', 'version' => 3, 'plans' => [[]]])] as $what => $bad)
    t(throws(function () use ($bad) { con_import_parse($bad); }), "Import abgelehnt: $what");
$evil = con_import_parse(json_encode(['version' => 3, 'plans' => [['id' => '../../x', 'name' => ['a'], 'website' => 'javascript:alert(1)', 'cal_id' => 7, 'icon' => '<svg onload=1>', 'status' => 'zzz', 'budget' => 1e30,
    'expenses' => [['id' => '"><', 'title' => '<script>alert(1)</script>', 'amount' => 'NaN', 'cents' => 1e30, 'currency' => 'XXX', 'payer' => 'niemand', 'category' => ['x'], 'split' => 'all', 'payments' => 'x']],
    'wishlist' => [['link' => 'data:text/html,x', 'cat' => 'zz']], 'people' => 'x', 'schedule' => [['time' => '99:99']]]]]))['cons'][0];
t(preg_match('/^c[a-f0-9]+$/', $evil['id']) === 1 && $evil['name'] === 'Unbenannte Con' && $evil['website'] === '' && !isset($evil['cal_id']) && $evil['status'] === 'planned' && $evil['budget'] <= CON_MAX_CENTS / 100
    && $evil['expenses'][0]['cents'] === CON_MAX_CENTS && $evil['expenses'][0]['currency'] === 'EUR' && $evil['expenses'][0]['payer'] === 'me' && $evil['wishlist'][0]['link'] === '' && $evil['schedule'][0]['time'] === '' && $evil['people'][0]['id'] === 'me', 'Import: fremde/kaputte Werte werden bereinigt');
t(count(con_import_parse(json_encode(['version' => 2, 'cons' => [['name' => 'roh', 'currency' => 'USD', 'fx_rate' => 0.9, 'expenses' => [['title' => 't', 'amount' => 10, 'currency' => 'USD', 'status' => 'paid']]]]]))['cons'][0]['rates']) === 1, 'Rohstand con_data.json (v2) importierbar');
$GLOBALS['__con_fx_fetch'] = function () { return ['date' => '2027-01-04', 'rates' => ['USD' => 1.25, 'GBP' => 0.8, 'XXX' => 3]]; };
t(con_fx_suggest() === ['date' => '2027-01-04', 'rates' => ['USD' => '0.8', 'GBP' => '1.25']], 'EZB-Vorschlag: Kurs umgedreht (Attrappe)');
$GLOBALS['__con_fx_fetch'] = function () { throw new RuntimeException('aus'); };
t(isset(con_fx_suggest()['error']), 'Kursdienst aus: Meldung statt Fehlerseite');

// ================= Zugriff =================
$m = widgets_available()['conplan'] ?? null;
t($m !== null && empty($m['error']) && empty($m['owner']) && ($m['permission'] ?? '') === 'planer.use' && !empty($m['login']), 'Widget: GhostPlaner, Recht planer.use, nur angemeldet');
t(!isset(widgets_available()['con']), 'Widget-Typ „con“ gibt es nicht mehr');
$as($OWNER); $wo = widget_allowed($m); $co = con_access(); $as($ADMIN2); $wa = widget_allowed($m); $ca = con_access(); $as($RICH); $wr = widget_allowed($m); $cr = con_access(); $as($NOPERM); $wn = widget_allowed($m); $cn = con_access(); $as(null); $wg = widget_allowed($m); $cg = con_access();
t($wo && $wa && $wr && !$wn && !$wg, 'Widget: alle mit planer.use, nicht ohne Recht, nie Gäste');
t($co === $OWNER && $ca === $ADMIN2 && $cr === $RICH && $cn === 0 && $cg === 0, 'die eine Zugangsprüfung liefert nur das eigene Konto');
$PREVROLE = $mkrole(['planer.use']);
$as($OWNER); $_SESSION['auth']['preview'] = $PREVROLE; current_user(true);
t(!empty(current_user()['preview']) && con_access() === 0, '„Ansicht als Rolle“: keine echten Daten');
unset($_SESSION['auth']['preview']); current_user(true);
t(!in_array('planer.php', PAGE_OWNER_ONLY, true) && (PAGE_REQUIRED_PERMISSION['planer.php'] ?? '') === 'planer.use', 'Seitenregister: planer.php offen mit Recht planer.use');
$mem = (int)$db->query("SELECT id FROM roles WHERE name = 'Mitglied' LIMIT 1")->fetchColumn();
t(in_array('planer.use', role_permissions($mem), true), 'Migration: planer.use für Mitglieder an');
$src = (string)file_get_contents($root . '/planer.php');
t(strpos($src, '$uid = con_require_access();') !== false && strpos($src, 'page_is_site_owner') === false, 'planer.php nutzt nur die eine Zugangsprüfung');
t(strpos((string)file_get_contents($root . '/conplan.php'), "header('Location: planer.php'") !== false, 'conplan.php leitet um');
$dash = (string)file_get_contents($root . '/dashboard.php');
t(preg_match("/case 'planer\.php':[^\\n]*\\n(?:[^\\n]*\\n){2}\\s*\\\$cuid = con_access\(\)/", $dash) === 1, 'Dashboard-Live-Info: dieselbe Zugangsprüfung');

// ---------- keine Hilfsfelder im Speicher, Bestand bleibt bei der Besitzerin ----------
t(strpos($stored($OWNER), '"_me"') === false, 'keine internen Hilfsfelder gespeichert');
$reset();
save_json(CON_FILE, ['version' => 2, 'active' => 'x', 'imported' => [], 'cons' => [['id' => 'x', 'name' => 'Bestand', 'expenses' => []]]]);
con_transaction($RICH, function (array &$d) {});
t(con_load($OWNER)['plans'][0]['name'] === 'Bestand' && con_load($RICH)['plans'] === [], 'speichert ein anderes Konto zuerst, bleibt der Bestand trotzdem bei der Besitzerin');
con_transaction($OWNER, function (array &$d) {});
$db->prepare('DELETE FROM planer_accounts WHERE user_id = ?')->execute([$OWNER]);
$db->prepare('DELETE FROM planer_plans WHERE user_id = ?')->execute([$OWNER]);
t(con_load($OWNER)['plans'] === [], 'einmal übernommen wird der alte Stand nicht erneut eingelesen');
$pid = 'x';
con_transaction($OWNER, function (array &$d) { $d['plans'][] = con_fill(con_blank(['id' => 'x', 'name' => 'Test EF'])); $d['active'] = 'x'; });
con_transaction($OWNER, function (array &$d) { con_do($d, 'x', ['action' => 'exp_save', 'title' => 'z', 'amount' => '10', 'status' => 'open']); });
$zid = con_load($OWNER)['plans'][0]['expenses'][0]['id'];
con_transaction($OWNER, function (array &$d) use ($zid) { con_do($d, 'x', ['action' => 'exp_payment', 'id' => $zid, 'amount' => '10']); });
t(throws(function () use ($OWNER, $zid) { con_transaction($OWNER, function (array &$d) use ($zid) { con_do($d, 'x', ['action' => 'exp_status', 'id' => $zid, 'status' => 'open']); }); }), 'voll gezahlt per Teilzahlungen: „wieder offen“ erst nach Löschen der Zahlungen');

// ---------- Layout-Abbildung con → conplan ----------
$as($OWNER);
$old = [['uid' => 'abc1234567', 'type' => 'con', 'size' => 'm', 'cfg' => ['x' => 1]], ['uid' => 'def1234567', 'type' => 'clock', 'size' => 's', 'cfg' => []]];
$mig = widgets_layout_migrate($old);
t($mig[0]['type'] === 'conplan' && $mig[0]['uid'] === 'abc1234567' && $mig[0]['size'] === 'm' && $mig[0]['cfg'] === ['x' => 1] && $mig[1]['type'] === 'clock', 'widgets_layout_migrate: nur der Typ ändert sich (uid, Größe, Einstellungen bleiben)');
set_setting('widgets_mine_u' . $OWNER, '0');
set_setting('widgets_layout', json_encode($old));
$lay = widgets_layout();
t($lay[0]['type'] === 'conplan' && $lay[0]['uid'] === 'abc1234567', 'gemeinsame Anordnung mit altem Typ „con“ lädt als „conplan“');
widgets_layout_save($old);
$saved = json_decode(setting('widgets_layout'), true);
t($saved[0]['type'] === 'conplan' && $saved[0]['uid'] === 'abc1234567', 'Speichern schreibt die neue ID (kein altes „con“ mehr)');
set_setting('widgets_mine_u' . $OWNER, '1');
set_setting('widgets_layout_u' . $OWNER, json_encode($old));
$lay = widgets_layout();
t($lay[0]['type'] === 'conplan' && $lay[0]['uid'] === 'abc1234567' && count($lay) === 2, 'eigenes Dashboard mit altem Typ „con“ lädt als „conplan“, nichts geht verloren');
$body = widget_body($lay[0]);
t(widget_ctx($lay[0]) !== null && strpos($body, 'cw-head') !== false, 'abgebildetes Widget zeigt die Hauptaussage');
$ctx = widget_ctx($lay[0]); $ctx->save_state(['k' => 'v']);
t(widget_ctx(widgets_layout()[0])->state() === ['k' => 'v'], 'Instanz-Zustand (uid) bleibt nach der Abbildung erhalten');
set_setting('widgets_mine_u' . $OWNER, '0');
t((WIDGET_GROUP_DEFAULT['conplan'] ?? '') === 'plan' && !isset(WIDGET_GROUP_DEFAULT['con']), 'Widget-Gruppe „Planung“ gilt für conplan');

// ---------- Seitenregister: con.php / conplan.php -> planer.php ----------
foreach (['con.php', 'conplan.php'] as $alt) {
    pages_sync();
    $db->exec("DELETE FROM pages WHERE slug IN ('con.php','conplan.php')");
    $db->prepare("UPDATE pages SET slug = ?, title = 'Mein Con-Titel', access = 'roles' WHERE slug = 'planer.php' AND kind = 'file'")->execute([$alt]);
    t(page_get($alt) !== null && page_get('planer.php') === null, "Vorbereitung: Register kennt nur noch $alt");
    pages_sync();
    $pg = page_get('planer.php');
    t($pg !== null && page_get($alt) === null && $pg['title'] === 'Mein Con-Titel' && $pg['access'] === 'roles', "pages_sync: $alt -> planer.php, eigener Titel und Zugriff bleiben");
}
pages_sync(); t((int)$db->query("SELECT COUNT(*) FROM pages WHERE slug IN ('con.php','conplan.php','planer.php')")->fetchColumn() === 1, 'genau ein Registereintrag, erneuter Lauf unverändert');
$db->exec("UPDATE pages SET access = 'users' WHERE slug = 'planer.php'");
$ht = (string)file_get_contents($root . '/.htaccess');
t(strpos($ht, 'RewriteRule ^con\.php$ conplan.php [R=301,L,QSA]') !== false, '.htaccess: con.php → conplan.php (301, Query bleibt)');
$web = (string)file_get_contents($root . '/server/module/04-web.sh');
t(strpos($web, 'location = /con.php { return 301 /conplan.php') !== false && strpos($web, 'nginx_con_migrate()') !== false, 'nginx: neue Blöcke + Migration für vorhandene Blöcke');

// ================= Seite über HTTP: Rechte, CSRF, GET ohne Schreiben, XSS =================
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . '); session_save_path(' . var_export($tmp, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if ($p === "/__login") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)$_GET["uid"]); echo "ok"; exit; }
if ($p !== "/planer.php" && $p !== "/conplan.php") { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = $p; require ' . var_export($root, true) . ' . $p;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $sp, null, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']));
register_shutdown_function(static function () use ($srv) { if (is_resource($srv)) proc_terminate($srv); });
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, string $jar, $post = null, array $head = []) use ($port, $tmp) {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => "$tmp/$jar", CURLOPT_COOKIEJAR => "$tmp/$jar", CURLOPT_HTTPHEADER => array_merge(['User-Agent: Test', 'Accept-Language: de'], $head)]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($post) && !array_filter($post, function ($v) { return $v instanceof CURLFile; }) ? http_build_query($post) : $post);
    $res = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); unset($ch);
    return [$code, substr($res, $hs), substr($res, 0, $hs)];
};
foreach (['o' => $OWNER, 'a' => $ADMIN2, 'r' => $RICH, 'n' => $NOPERM] as $jar => $uid) $http('/__login?uid=' . $uid, $jar);
$do(['action' => 'con_save', 'id' => $pid, 'name' => 'GeheimerPlanDerBesitzerin', 'currency' => 'EUR']);
[$c1, $h1] = $http('/planer.php', 'a'); [$c2, $h2] = $http('/planer.php?c=' . $pid, 'r'); [$c3] = $http('/planer.php', 'g'); [$c4] = $http('/planer.php', 'n'); [$c5, $h5] = $http('/planer.php?export=json_all', 'r'); [$c6, $h6] = $http('/planer.php?c=' . $pid . '&export=json', 'r');
t($c1 === 200 && $c2 === 200 && strpos($h1 . $h2, 'GeheimerPlanDerBesitzerin') === false, 'HTTP: Admin und Mitglied sehen auch mit geratener Nummer keine fremden Pläne');
t($c3 === 302 && $c4 === 403, 'HTTP: Gast zur Anmeldung, ohne Recht 403');
t($c5 === 200 && strpos($h5 . $h6, 'GeheimerPlanDerBesitzerin') === false && $c6 === 404, 'Export: nur eigene Daten');
[$c, , $hd] = $http('/conplan.php?c=' . $pid . '&msg=x', 'o');
t($c === 301 && stripos($hd, 'Location: planer.php?c=' . $pid . '&msg=x') !== false, 'alte Adresse conplan.php leitet um');
[$c, $html] = $http('/planer.php', 'o');
t($c === 200 && strpos($html, 'GeheimerPlanDerBesitzerin') !== false && strpos($html, 'id="planSearch"') !== false && !preg_match('/(Warning|Fatal error|Notice|Deprecated):/', $html), 'Start-Ansicht mit eigenen Plänen und Suche');
$x = '<img src=x onerror=alert(1)>"\'';
con_transaction($OWNER, function (array &$d) { $d['plans'][] = con_fill(con_blank(['name' => 'Zweite'])); });
$do(['action' => 'con_save', 'id' => $pid, 'name' => $x, 'city' => $x, 'currency' => 'EUR', 'start' => date('Y-m-d'), 'budget' => '100']);
$do(['action' => 'exp_save', 'title' => $x, 'amount' => '1', 'docs' => $x, 'status' => 'open', 'due' => '2027-01-01']);
$do(['action' => 'person_save', 'name' => mb_substr($x, 0, 40)]);
$do(['action' => 'wish_save', 'title' => $x, 'shop' => $x, 'note' => $x, 'link' => 'javascript:alert(1)']);
$do(['action' => 'sched_save', 'title' => $x, 'place' => $x, 'note' => $x, 'date' => date('Y-m-d'), 'time' => '10:00']);
$do(['action' => 'pack_add', 'group' => $x, 'text' => $x]);
$do(['action' => 'notes_save', 'notes' => $x, 'hotel' => $x]);
$do(['action' => 'pack_tpl_save', 'name' => $x]);
$d = con_load($OWNER);
$snap = $stored($OWNER);
[$cx] = $http('/planer.php?c[]=1&msg[]=2&uid[]=3&undo=exp_undelete&export[]=1', 'o'); t($cx === 200, 'Listen statt Text in der Adresse stören nicht');
[$code, $html] = $http('/planer.php?c=' . urlencode($pid) . '&msg=' . urlencode($x) . '&error=' . urlencode($x) . '&wi_p=1&est=1&name=' . urlencode($x) . '&ticket=5', 'o');
t($code === 200 && strpos($html, '<img src=x') === false && strpos($html, 'href="javascript:') === false, 'Seite 200, Eingaben überall maskiert (kein XSS)');
t(!preg_match('/(Warning|Fatal error|Notice|Deprecated):/', $html), 'keine PHP-Meldungen auf der Seite');
foreach (['&export=csv', '&export=ics', '&export=json', '&export=json_all'] as $q) $http('/planer.php?c=' . urlencode($pid) . $q, 'o');
$d = con_load($OWNER); $other = $d['plans'][1]['id'];
$http('/planer.php?c=' . urlencode($other), 'o');
t($stored($OWNER) === $snap, 'GET (auch andere Con ansehen, Schnellstart, Export) schreibt nichts');
preg_match('/name="_csrf" value="([^"]+)"/', $html, $mm);
$csrf = $mm[1] ?? '';
t($csrf !== '', 'Formulare tragen das CSRF-Token');
$post = ['action' => 'notes_save', 'con' => $pid, 'notes' => 'per HTTP'];
[$c1] = $http('/planer.php', 'o', $post);
[$c2] = $http('/planer.php', 'o', $post + ['_csrf' => $csrf], ['Origin: https://evil.example']);
[$c3] = $http('/planer.php', 'a', $post + ['_csrf' => $csrf]);
t($c1 === 403 && $c2 === 403 && $c3 === 403 && $stored($OWNER) === $snap, 'POST ohne Token, von fremder Herkunft oder mit fremdem Token abgelehnt');
[$c, $pg] = $http('/planer.php', 'r'); preg_match('/name="_csrf" value="([^"]+)"/', $pg, $m2);
$http('/planer.php', 'r', ['action' => 'notes_save', 'con' => $pid, 'notes' => 'fremd', '_csrf' => $m2[1] ?? '']);
t($stored($OWNER) === $snap, 'POST eines anderen Kontos auf eine fremde Plan-Nummer ändert nichts');
[$c1, , $h1] = $http('/planer.php', 'o', $post + ['_csrf' => $csrf, 'tab' => 'notes']);
$d = con_load($OWNER);
t($c1 === 303 && strpos($h1, '#notes') !== false && $d['plans'][con_index($d, $pid)]['notes'] === 'per HTTP', 'POST mit Token speichert und leitet weiter');
// gleichzeitige Anfragen über den Server
$count = count($d['plans'][con_index($d, $pid)]['expenses']);
$mh = curl_multi_init(); $hs = [];
for ($i = 0; $i < 12; $i++) {
    $ch = curl_init('http://127.0.0.1:' . $port . '/planer.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => "$tmp/o", CURLOPT_HTTPHEADER => ['User-Agent: Test'], CURLOPT_POSTFIELDS => http_build_query(['action' => 'exp_save', 'con' => $pid, 'title' => "par$i", 'amount' => '1', '_csrf' => $csrf])]);
    curl_multi_add_handle($mh, $ch); $hs[] = $ch;
}
do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running);
$d = con_load($OWNER);
t(count($d['plans'][con_index($d, $pid)]['expenses']) === $count + 12, '12 gleichzeitige Anfragen: alle 12 Ausgaben gespeichert');
// Import über das Formular: erst Vorschau (ohne Speichern), dann übernehmen
file_put_contents($tmp . '/imp.json', json_encode(['format' => CON_EXPORT_FORMAT, 'version' => 3, 'plans' => [['name' => 'Aus Datei', 'expenses' => [['title' => 't', 'amount' => 3]]]]]));
$snap = $stored($OWNER);
[$c1, $prev] = $http('/planer.php', 'o', ['action' => 'import_preview', 'con' => $pid, '_csrf' => $csrf, 'file' => new CURLFile($tmp . '/imp.json', 'application/json', 'imp.json')]);
preg_match('/name="payload" value="([^"]+)"/', $prev, $mm);
t($c1 === 200 && strpos($prev, 'Aus Datei') !== false && !empty($mm[1]) && $stored($OWNER) === $snap, 'Import-Vorschau speichert nichts');
$http('/planer.php', 'o', ['action' => 'import_apply', 'con' => $pid, '_csrf' => $csrf, 'payload' => $mm[1] ?? '']);
t(in_array('Aus Datei', array_column(con_load($OWNER)['plans'], 'name'), true), 'Import nach Bestätigung übernommen');
[$c1, $body] = $http('/planer.php', 'o', ['action' => 'pack_toggle', 'con' => $pid, 'id' => $d['plans'][con_index($d, $pid)]['packing'][0]['id'], 'dir' => 'go', 'on' => '1', 'ajax' => '1', '_csrf' => $csrf]);
t($c1 === 200 && json_decode($body, true) === ['ok' => true], 'Packliste ohne Neuladen');

// ================= Kalender-Abo =================
$do(['action' => 'con_save', 'id' => $pid, 'name' => 'GeheimerPlanDerBesitzerin', 'currency' => 'EUR', 'start' => '2027-05-01']);
[$c, $pg] = $http('/planer.php', 'o');
t(strpos($pg, 'Ausgeschaltet.') !== false && !con_feed_info($OWNER), 'Kalender-Abo: Standard aus');
[$c, $pg] = $http('/planer.php', 'o', ['action' => 'feed_create', '_csrf' => $csrf]);
preg_match('/planer\.php\?feed=([0-9a-f]{48})/', $pg, $fm);
$token = $fm[1] ?? '';
$row = $db->query('SELECT hash FROM planer_feeds WHERE user_id = ' . (int)$OWNER)->fetchColumn();
t($c === 200 && $token !== '' && $row === hash('sha256', $token), 'Abo einschalten: Adresse einmal angezeigt, nur die Prüfsumme gespeichert');
[$c, $pg] = $http('/planer.php', 'o'); t($token !== '' && strpos($pg, $token) === false, 'später nicht mehr abrufbar');
[$c, $ics, $hd] = $http('/planer.php?feed=' . $token, 'g');
$ics = str_replace("\r\n ", '', $ics);
t($c === 200 && stripos($hd, 'text/calendar') !== false && strpos($ics, 'GeheimerPlanDerBesitzerin') !== false && strpos($ics, 'Neu reise') === false, 'Abruf ohne Anmeldung: eigene Pläne, keine fremden');
foreach (['lauter Nullen' => '?feed=' . str_repeat('0', 48), 'zu kurz' => '?feed=abc', 'Liste' => '?feed[]=1'] as $what => $bad) { [$c] = $http('/planer.php' . $bad, 'g'); t($c === 404, "Abo: unbekannte Adresse 404 ($what)"); }
if ((time() % 60) > 56) sleep(4);
$db->prepare('UPDATE planer_feeds SET minute = ?, hits = ? WHERE user_id = ?')->execute([intdiv(time(), 60), CON_FEED_PER_MIN, $OWNER]);
[$c] = $http('/planer.php?feed=' . $token, 'g');
t($c === 429, 'Abo: Grenze je Minute');
$db->prepare('UPDATE planer_feeds SET hits = 0 WHERE user_id = ?')->execute([$OWNER]);
$rtoken = con_feed_create($RICH);
t(con_feed_serve($rtoken)[0] === 200, 'Abo eines Mitglieds');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$RICH]);
t(con_feed_serve($rtoken)[0] === 404, 'gesperrtes Konto: Abo 404');
[$c] = $http('/planer.php', 'r'); t($c === 302, 'gesperrtes Konto: Seite nur nach neuer Anmeldung');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$RICH]);
set_setting('planer_on', '0');
t(con_feed_serve($token)[0] === 404, 'Planer pausiert: Abo 404');
$http('/__login?uid=' . $RICH, 'r2'); [$c] = $http('/planer.php', 'r2'); [$c2] = $http('/planer.php', 'o');
t($c === 503 && $c2 === 200, 'Planer pausiert: Mitglieder 503, Verwaltung sieht weiter');
set_setting('planer_on', '1');
set_setting('maintenance', '1'); set_setting('maintenance_from', ''); set_setting('maintenance_until', '');
t(con_feed_serve($token)[0] === 404, 'Wartung: Abo 404');
[$c] = $http('/planer.php', 'r2'); t($c === 503, 'Wartung: Seite 503');
set_setting('maintenance', '0');
$new = con_feed_create($OWNER);
t(con_feed_serve($token)[0] === 404 && con_feed_serve($new)[0] === 200, 'neue Adresse: alte gilt nicht mehr');
[$c] = $http('/planer.php', 'o', ['action' => 'feed_revoke', '_csrf' => $csrf]);
t($c === 303 && con_feed_serve($new)[0] === 404 && !con_feed_info($OWNER), 'widerrufen: 404');

// ================= Verbindung aus der Bahn-Suche übernehmen =================
require_once $root . '/inc/modules/bahn.php';
set_setting('bahn_on', '1');   // ausgeliefert ist die Bahn-Suche aus
$halt = function (string $n, string $zeit, string $gleis = '') { return ['halt' => ['name' => $n, 'zone' => 'Europe/Berlin'], 'soll' => $zeit, 'ist' => null, 'gleis_soll' => $gleis, 'gleis_ist' => $gleis]; };
$reise = ['format' => 'ghostnode.reise', 'version' => BAHN_REISE_VERSION, 'nach' => ['name' => 'Zielstadt'], 'abschnitte' => [
    ['art' => 'fahrt', 'verkehrsmittel' => 'ICE', 'linie' => '<b>7</b>', 'ab' => $halt('<img src=x onerror=1>', '2027-03-01T23:30:00+01:00', '4'), 'an' => $halt('Mitte', '2027-03-02T01:00:00+01:00')],
    ['art' => 'fussweg'],
    ['art' => 'fahrt', 'verkehrsmittel' => 'S', 'linie' => '1', 'ab' => $halt('Mitte', '2027-03-02T01:10:00+01:00'), 'an' => $halt('Zielstadt', '2027-03-02T01:30:00+01:00')]]];
$packed = base64_encode(gzencode(json_encode($reise)));
$send = function (string $jar, string $sig, string $target = '') use ($http, $packed) {
    [, $pg] = $http('/planer.php', $jar); preg_match('/name="_csrf" value="([^"]+)"/', $pg, $m);
    return $http('/planer.php', $jar, ['action' => 'segment_add', 'reise' => $packed, 'sig' => $sig, 'target' => $target, '_csrf' => $m[1] ?? '']);
};
$n0 = count(con_load($OWNER)['plans']);
[$c, , $hd] = $send('o', str_repeat('0', 64));
t(count(con_load($OWNER)['plans']) === $n0 && strpos(urldecode($hd), 'nicht mehr gültig') !== false, 'Übernahme ohne gültige Signatur abgelehnt');
[$c] = $http('/planer.php', 'o', ['action' => 'segment_add', '_reise' => $reise, '_csrf' => $csrf]);
t(count(con_load($OWNER)['plans']) === $n0, 'Reisedaten am Formular vorbei werden nicht angenommen');
[$c, , $hd] = $send('o', bahn_sign($packed));
$d = con_load($OWNER); $neu = $d['plans'][count($d['plans']) - 1];
t($c === 303 && count($d['plans']) === $n0 + 1 && $neu['art'] === 'reise' && $neu['name'] === 'Reise nach Zielstadt' && $neu['start'] === '2027-03-01' && $neu['end'] === '2027-03-02'
    && count($neu['segments']) === 2 && $neu['segments'][0]['note'] === 'ab Gleis 4' && strpos($hd, '#bahn') !== false, 'Neuer Reiseplan mit zwei Fahrten (Fußweg bleibt weg)');
$before = $stored($OWNER);
[$c, , $hd] = $send('r2', bahn_sign($packed), $neu['id']);
t($stored($OWNER) === $before && strpos(urldecode(str_replace('+', ' ', $hd)), 'gibt es nicht mehr') !== false, 'fremder Plan als Ziel: abgelehnt, nichts geändert');
$send('o', bahn_sign($packed), $neu['id']);
t(count(con_load($OWNER)['plans'][con_index(con_load($OWNER), $neu['id'])]['segments']) === 4, 'in vorhandenen Plan übernommen');
$sid = $neu['segments'][0]['id'];
$do(['action' => 'segment_save', 'id' => $sid, 'ref' => 'AB123', 'note' => 'Wagen 5'], null, $neu['id']);
[$c, $pg] = $http('/planer.php?c=' . $neu['id'], 'o');
t($c === 200 && strpos($pg, 'data-tab="bahn"') !== false && strpos($pg, 'AB123') !== false && strpos($pg, '01.03.2027 23:30') !== false && strpos($pg, '<img src=x') === false && strpos($pg, '<b>7</b>') === false, 'Reiter Bahn: Ortszeit, Buchungsnummer, fremde Texte maskiert');
[$c, $ics] = $http('/planer.php?c=' . $neu['id'] . '&export=ics', 'o');
$ics = str_replace("\r\n ", '', $ics);
t($c === 200 && strpos($ics, 'DTSTART:20270301T223000Z') !== false && strpos($ics, 'AB123') !== false, 'Kalender-Datei enthält die Fahrten (UTC)');
$do(['action' => 'segment_delete', 'id' => $sid], null, $neu['id']);
t(count(con_load($OWNER)['plans'][con_index(con_load($OWNER), $neu['id'])]['segments']) === 3, 'Abschnitt entfernen');
set_setting('bahn_on', '0');
[$c, $pg] = $http('/planer.php?c=' . $neu['id'], 'o');
t($c === 200 && strpos($pg, 'data-tab="bahn"') === false && strpos($pg, 'AB123') === false, 'Bahn-Suche aus: Reiter verschwindet');
$before = $stored($OWNER);
$send('o', bahn_sign($packed));
t($stored($OWNER) === $before, 'Bahn-Suche aus: keine Übernahme');
set_setting('bahn_on', '1');

// ================= Nachbesserungen nach der Prüfung =================
// keine wörtlichen Unicode-Folgen in den Texten; Kalender mit echten Zeichen
$bad = [];
foreach (array_merge(["$root/planer.php", "$root/conplan.php", "$root/inc/modules/conplan.php", "$root/assets/js/conplan.js"], glob("$root/inc/modules/conplan/*.php"), glob("$root/inc/modules/conplan/views/*.php"), glob("$root/widgets/conplan/*"), [__FILE__]) as $f)
    if (preg_match('/\\\\u[0-9a-fA-F]{4}/', (string)file_get_contents($f))) $bad[] = basename($f);
t($bad === [], 'keine wörtlichen Unicode-Folgen in conplan-Dateien ' . implode(',', $bad));
$ics = con_export_ics(con_fill(con_blank(['expenses' => [['id' => 'e1', 'title' => 'Hotel', 'status' => 'open', 'due' => '2027-02-01', 'cents' => 100]], 'schedule' => [['id' => 's1', 'date' => '2027-02-02', 'time' => '10:00', 'end' => '', 'title' => 'Parade', 'place' => '', 'note' => '', 'fav' => true]]])));
t(strpos($ics, 'SUMMARY:Fällig: Hotel') !== false && strpos($ics, 'SUMMARY:★ Parade') !== false, 'ICS: „Fällig:“ und „★“ als Zeichen');

$reset();
$M = $RICH;
$mine = function () use ($M) { return con_load($M); };
$cid = $do(['action' => 'plan_new', 'name' => 'Alt'], $M, '')['cid'];
$js = con_export_json($mine());
t(strpos($js, "\n") === false, 'Export ohne Einrückung');
$do(['action' => 'con_delete'], $M, $cid);
$do(['action' => 'import_apply', 'payload' => base64_encode(gzencode($js))], $M, '');
$d = $mine();
t(count($d['plans']) === 1 && $d['plans'][0]['id'] !== $cid, 'Import nach Löschen bekommt eine neue Nummer (Papierkorb bleibt eindeutig)');
// ältere Stände: Nummer trotzdem belegt
con_transaction($M, function (array &$d) use ($cid) { $d['plans'][0]['id'] = $cid; $d['active'] = $cid; });
$do(['action' => 'con_undelete', 'id' => $cid], $M, '');
$d = $mine();
t(count($d['plans']) === 2 && $d['plans'][0]['id'] !== $d['plans'][1]['id'], 'Rückgängig bei belegter Nummer: neue Nummer, nichts überschrieben');
t(throws(function () use ($M) { con_transaction($M, function (array &$d) { $d['plans'][] = $d['plans'][0]; }); }, 'ConStoreError') && count($mine()['plans']) === 2, 'Speichern lehnt doppelte Nummern ab');

// Eingaben: Listen und kaputtes UTF-8 sauber ablehnen
$cid = $mine()['plans'][0]['id'];
foreach ([['action' => 'exp_save', 'title' => 'x', 'amount' => '1', 'category' => ['a']], ['action' => 'con_status', 'status' => ['a']], ['action' => 'exp_save', 'title' => 'x', 'amount' => '1', 'split_mode' => 'shares', 'split_val' => ['me' => ['a']]], ['action' => 'notes_save', 'notes' => ['x']], ['action' => 'pack_tpl_save', 'name' => "x\xffy"]] as $post)
    t(throws(function () use ($do, $post, $M, $cid) { $do($post, $M, $cid); }), 'sauber abgelehnt: ' . $post['action']);

// exp_save wie exp_status
$do(['action' => 'exp_save', 'title' => 'Hotel', 'amount' => '100', 'status' => 'open'], $M, $cid);
$eid = $mine()['plans'][0]['expenses'][0]['id'];
$do(['action' => 'exp_payment', 'id' => $eid, 'amount' => '40'], $M, $cid);
t(throws(function () use ($do, $M, $cid, $eid) { $do(['action' => 'exp_save', 'id' => $eid, 'title' => 'Hotel', 'amount' => '100', 'status' => 'planned'], $M, $cid); }), 'Bearbeiten: „geplant“ trotz Teilzahlung abgelehnt');
t(throws(function () use ($do, $M, $cid, $eid) { $do(['action' => 'exp_save', 'id' => $eid, 'title' => 'Hotel', 'amount' => '40', 'status' => 'open'], $M, $cid); }), 'Bearbeiten: voll gezahlt, aber „offen“ abgelehnt');

// Papierkorb: „für alle“ friert ein, Person-Entfernen wirkt auch dort, Frist und Leeren
$do(['action' => 'person_save', 'name' => 'Alex'], $M, $cid);
$do(['action' => 'exp_save', 'title' => 'Alle', 'amount' => '30'], $M, $cid);
$x = $mine()['plans'][0]; $all = end($x['expenses'])['id'];
$do(['action' => 'exp_delete', 'id' => $all], $M, $cid);
$do(['action' => 'person_save', 'name' => 'Robin'], $M, $cid);
$do(['action' => 'exp_undelete', 'id' => $all], $M, $cid);
$x = $mine()['plans'][0]; $back = $x['expenses'][con_item_index($x['expenses'], $all)];
$robin = end($x['people'])['id'];
t(count(con_weights($x, $back)) === 2 && !isset(con_weights($x, $back)[$robin]), 'Gelöschte „für alle“-Ausgabe bleibt bei den damaligen Personen');
$do(['action' => 'exp_save', 'title' => 'nur Robin', 'amount' => '10', 'split' => [$robin]], $M, $cid);
$x = $mine()['plans'][0]; $rob = end($x['expenses'])['id'];
$do(['action' => 'exp_delete', 'id' => $rob], $M, $cid);
$do(['action' => 'person_delete', 'id' => $robin], $M, $cid);
$do(['action' => 'exp_undelete', 'id' => $rob], $M, $cid);
$x = $mine()['plans'][0];
t(!isset(con_weights($x, $x['expenses'][con_item_index($x['expenses'], $rob)])[$robin]), 'Entfernte Person taucht auch im Papierkorb nicht wieder auf');
$do(['action' => 'exp_delete', 'id' => $rob], $M, $cid);
con_transaction($M, function (array &$d) { $d['plans'][0]['trash'][0]['at'] = time() - 31 * 86400; $d['trash_plans'][] = ['item' => con_blank(['name' => 'uralt']), 'at' => time() - 40 * 86400]; });
$raw = (int)$db->query('SELECT COUNT(*) FROM planer_accounts WHERE user_id = ' . (int)$M)->fetchColumn();
t($raw === 1 && !in_array('uralt', array_column(array_column($mine()['trash_plans'], 'item'), 'name'), true) && !$mine()['plans'][0]['trash'], 'Papierkorb: älter als 30 Tage ist weg');
$do(['action' => 'exp_delete', 'id' => $all], $M, $cid);
$st = $db->prepare('SELECT data FROM planer_plans WHERE user_id = ? AND id = ?'); $st->execute([$M, $cid]); $row = json_decode((string)$st->fetchColumn(), true); $st->closeCursor();
$row['trash'][0]['at'] = time() - 31 * 86400;
$db->prepare('UPDATE planer_plans SET data = ? WHERE user_id = ? AND id = ?')->execute([json_encode($row), $M, $cid]);
t(con_purge_trash() === 1 && strpos($stored($M), 'Alle') === false, 'tägliches Aufräumen entfernt Abgelaufenes auch ohne Änderung');
$do(['action' => 'exp_save', 'title' => 'weg', 'amount' => '1'], $M, $cid);
$x = $mine()['plans'][0]; $w = end($x['expenses'])['id'];
$do(['action' => 'exp_delete', 'id' => $w], $M, $cid);
$do(['action' => 'plan_new', 'name' => 'Zwei'], $M, '');
$do(['action' => 'con_delete'], $M, $mine()['plans'][1]['id']);
$do(['action' => 'trash_empty'], $M, '');
$d = $mine();
t(!$d['trash_plans'] && !array_filter(array_column($d['plans'], 'trash')), 'Papierkorb leeren: Pläne und Ausgaben');

// Verkehrsmittel und große Dateien
$long = str_repeat('V', 60);
$imp = con_import_parse(json_encode(['format' => CON_EXPORT_FORMAT, 'version' => 3, 'plans' => [['name' => 'S', 'segments' => [['mode' => $long . 'x']], 'notes' => str_repeat('n', 100)]]]));
t($imp['cons'][0]['segments'][0]['mode'] === $long, 'Verkehrsmittel: 60 Zeichen bleiben');
$big = json_encode(['format' => CON_EXPORT_FORMAT, 'version' => 3, 'plans' => [['name' => 'groß']], 'x' => str_repeat('y', 5000000)]);
t(count(con_import_parse($big)['cons']) === 1 && throws(function () { con_import_parse(str_repeat(' ', CON_IMPORT_MAX_BYTES + 1)); }), 'Import bis 10 MB, darüber abgelehnt');
t(con_payload_decode(base64_encode(gzencode($big))) === $big, 'Vorschau-Inhalt wird gepackt übertragen');

// Pause nur mit „System verwalten“, Kalender ohne Unterkunft
$HALF = auth_create('half' . bin2hex(random_bytes(3)), $pw, $mkrole(['admin.access', 'planer.use']), 'Halb');
$as($HALF); $p1 = con_may('pause'); $as($ADMIN2); $p2 = con_may('pause'); $as(null);
t(!$p1 && $p2, 'Planer pausieren braucht system.manage');
$src = (string)file_get_contents("$root/inc/modules/conplan/actions.php");
t(strpos($src, "'description' => 'Aus dem GhostPlaner']") !== false && strpos($src, 'Hotel: ') === false, 'Unterkunft geht nicht in den Webseiten-Kalender');

// Seitenregister: alter Standardname wird einmal umgestellt, eigener Titel bleibt
pages_sync();
$db->exec("UPDATE pages SET title = 'Con-Rechner', description = 'Budget & Planung für Conventions' WHERE slug = 'planer.php'");
pages_sync();
$row = $db->query("SELECT title, description FROM pages WHERE slug = 'planer.php'")->fetch(PDO::FETCH_ASSOC);
t($row['title'] === PAGE_DEFAULTS['planer.php'][0] && $row['description'] === PAGE_DEFAULTS['planer.php'][2], 'Titel und Beschreibung „Con-Rechner“ werden umgestellt');
$db->exec("UPDATE pages SET title = 'Mein Planer' WHERE slug = 'planer.php'"); pages_sync();
t($db->query("SELECT title FROM pages WHERE slug = 'planer.php'")->fetchColumn() === 'Mein Planer', 'eigener Titel bleibt');

// Oberfläche über HTTP
$reset(); $http('/__login?uid=' . $M, 'r3');
$aid = $do(['action' => 'plan_new', 'name' => 'Projekt', 'art' => 'alltag'], $M, '')['cid'];
$do(['action' => 'task_save', 'title' => 'T', 'due' => date('Y-m-d')], $M, $aid);
[$c, $pg] = $http('/planer.php?c=' . $aid, 'r3');
t($c === 200 && !preg_match('/data-tabjump="(pack|wish|start|calc)"/', $pg), 'keine Verweise auf Reiter, die es hier nicht gibt');
t(strpos($pg, 'Plan und Wirklichkeit') === false && strpos($pg, 'Budgets je Kategorie') !== false && strpos($pg, 'Noch keine Termine.') !== false, 'ohne Kosten: keine leere Vergleichskarte, passender Leertext');
$oid = $do(['action' => 'plan_new', 'name' => 'Kurz', 'art' => 'con', 'start' => date('Y-m-d', time() + 86400 * 1), 'end' => date('Y-m-d', time() + 86400 * 1)], $M, '')['cid'];
[$c, $pg] = $http('/planer.php?c=' . $oid, 'r3');
t(strpos($pg, '1 Tag / 0 Nächte') !== false && !preg_match('/\b1 Tage\b/', $pg), '„1 Tag“ in der Einzahl');
preg_match('/name="_csrf" value="([^"]+)"/', $pg, $m3);
$before = $stored($M);
[$c, $pg] = $http('/planer.php?c=' . $oid, 'r3', ['action' => 'estimate', 'con' => $oid, '_csrf' => $m3[1] ?? '', 'ticket' => '50', 'persons' => '1', 'nights' => '1', 'buffer' => '0', 'food_day' => '0']);
t($c === 200 && preg_match('/data-est-total>50,00/', $pg) === 1 && $stored($M) === $before, 'Schnellstart rechnet per POST und speichert nichts');
[$c, $pg] = $http('/planer.php?c=' . $oid . '&est=1&ticket=50', 'r3');
t(strpos($pg, 'data-est-total') === false, 'Werte in der Adresse werden nicht gerechnet');
[$c, , $hd] = $http('/planer.php?c=' . $oid, 'r3', ['action' => 'exp_save', 'con' => $oid, '_csrf' => $m3[1] ?? '', 'title' => 'x', 'amount' => '1', 'category' => ['a']]);
t($c === 303 && stripos($hd, 'error=') !== false, 'Liste statt Feld: Fehlermeldung statt Serverfehler');
con_transaction($M, function (array &$d) use ($oid) { $p = &$d['plans'][con_index($d, $oid)]; for ($i = 0; $i < 250; $i++) $p['expenses'][] = con_exp_fill(['id' => "l$i", 'title' => "Lang $i", 'amount' => 1, 'cents' => 100, 'date' => '2027-01-01', 'status' => 'paid']); });
[$c, $p1] = $http('/planer.php?c=' . $oid, 'r3');
[$c, $p2] = $http('/planer.php?c=' . $oid . '&n=200', 'r3');
[$c, $p3] = $http('/planer.php?c=' . $oid . '&n=250', 'r3');
t(substr_count($p1, 'class="cn-exp panel') === 100 && substr_count($p2, 'class="cn-exp panel') === 200 && substr_count($p3, 'class="cn-exp panel') === 250 && strpos($p1, 'id="expMore"') !== false && strpos($p3, 'id="expMore"') === false, 'lange Ausgabenliste in Stücken (100, mehr, alle)');
t(strlen($p1) < strlen($p3) / 2, 'Seite mit langer Liste bleibt klein (' . round(strlen($p1) / 1e6, 2) . ' MB statt ' . round(strlen($p3) / 1e6, 2) . ' MB)');
[$c, $pg] = $http('/planer.php?c=' . $oid . '&n=250', 'r3', ['action' => 'exp_delete', 'con' => $oid, 'id' => 'l1', '_csrf' => $m3[1] ?? '', 'tab' => 'expenses']);
t($c === 303, 'Ändern bei langer Liste');
[$c, $pg] = $http('/planer.php', 'r3');
t(strpos($pg, 'Papierkorb leeren') !== false && strpos($pg, '30 Tage') !== false, 'Start-Ansicht: Papierkorb mit Frist');
t(strpos((string)file_get_contents("$root/datenschutz.php"), 'Webserver-Protokoll') !== false, 'Datenschutz nennt die Kalender-Adresse im Protokoll');

// ================= Datenauskunft, Konto löschen =================
require_once $root . '/inc/modules/me.php';
con_transaction($OWNER, function (array &$d) { $d['plans'][] = con_fill(con_blank(['name' => 'GeheimerPlanDerBesitzerin'])); });
con_transaction($RICH, function (array &$d) { $d['plans'][] = con_fill(con_blank(['name' => 'Wird gelöscht'])); });
$exp = me_export(user_load($RICH));
t(isset($exp['ghostplaner']['plans']) && count($exp['ghostplaner']['plans']) >= 1 && strpos(json_encode($exp['ghostplaner']), 'GeheimerPlanDerBesitzerin') === false && !isset($exp['ghostplaner']['hash']), 'Datenauskunft: eigene Pläne, keine fremden');
con_feed_create($RICH);
save_json(con_file($RICH), ['version' => 3, 'plans' => []]);
require_once $root . '/inc/modules/konto_loeschen.php';
$ownerBefore = $stored($OWNER);
konto_loeschen(user_load($RICH));
$left = 0; foreach (['planer_accounts', 'planer_plans', 'planer_feeds'] as $tb) $left += (int)$db->query('SELECT COUNT(*) FROM ' . $tb . ' WHERE user_id = ' . (int)$RICH)->fetchColumn();
t($left === 0 && con_read_raw(con_file($RICH)) === null && $stored($OWNER) === $ownerBefore, 'Konto löschen: Pläne, Abo und alte Datei weg, andere unberührt');
t(strpos((string)file_get_contents($root . '/datenschutz.php'), 'GhostPlaner') !== false, 'Datenschutzseite nennt den GhostPlaner');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
$reset();
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
