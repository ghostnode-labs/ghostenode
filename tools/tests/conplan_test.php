<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Con-Rechner: Rechnen in Cent, Kurse, Teilung, Abrechnung, Übernahme alter Formate, Speichern je Konto unter Sperre, Rechte,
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
// sauberer Stand (MySQL: Dokumente früherer Läufe entfernen)
foreach (array_merge(json_glob(DATA_DIR . '/json/*'), json_glob(DATA_DIR . '/archive/*')) as $old) json_delete($old);

// ---------- Dateien ----------
foreach (['conplan.php', 'inc/modules/conplan.php', 'inc/modules/conplan/store.php', 'inc/modules/conplan/calc.php', 'inc/modules/conplan/access.php', 'inc/modules/conplan/actions.php',
          'assets/css/conplan.css', 'assets/js/conplan.js', 'assets/i18n/site-conplan.tsv', 'widgets/conplan/widget.php', 'widgets/conplan/widget.css'] as $f) t(is_file("$root/$f"), "Datei $f vorhanden");
foreach (['con.php', 'inc/modules/con.php', 'assets/css/con.css', 'assets/js/con.js', 'widgets/con'] as $f) t(!file_exists("$root/$f"), "alter Name $f existiert nicht mehr (Windows)");
$calcSrc = (string)file_get_contents("$root/inc/modules/conplan/calc.php");
t(!preg_match('/\b(current_user|can\(|require_|load_json|save_json|file_get_contents|file_put_contents|\$_SESSION|\$_GET|\$_POST|setting\()/', $calcSrc), 'calc.php ist rein: keine Rechte-, Datei- oder Sitzungszugriffe');
foreach (glob("$root/inc/modules/conplan/views/*.php") as $f) if (preg_match('/\b(page_is_site_owner|require_permission|can\()/', (string)file_get_contents($f))) { t(false, 'Ansicht fragt Rechte selbst ab: ' . basename($f)); }

$pw = 'Test-Passwort-123!';
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['CpT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$OWNER = auth_account() ? (int)auth_account()['id'] : auth_create('owner' . bin2hex(random_bytes(3)), $pw, 1, 'Besitzerin');
$ADMIN2 = auth_create('adm' . bin2hex(random_bytes(3)), $pw, 1, 'Zweite Admin');
$RICH = auth_create('rich' . bin2hex(random_bytes(3)), $pw, $mkrole(['budget.access', 'con.access']), 'Mitglied mit Recht');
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
t(con_read_raw(CON_FILE) === $rawV2 && !json_glob(DATA_DIR . '/json/conplan_u*.json'), 'Lesen (GET) schreibt nichts');
$p = $d1['plans'][0];
t($p['art'] === 'con' && $p['rates'] === ['USD' => '0.92'] && $p['mystery'] === 'alt' && $d1['extra_top'] === 'bleibt' && $p['expenses'][0]['foo'] === 1 && $p['expenses'][0]['amount'] === 199.99 && $p['expenses'][0]['cents'] === 19999 && $p['expenses'][1]['category'] === 'ticket', 'alte Felder bleiben, Cent, Kurs, Kategorie, Art „con“');
t($p['expenses'][0]['rate'] === '0.92' && $p['expenses'][1]['rate'] === '' && $p['expenses'][2]['rate'] === '', 'bisheriger Kurs: bezahlte USD festgeschrieben, andere Währung ohne Kurs');
$r = con_calc($p, '2027-01-01');
t($r['total'] === 18399 + 4600 && count($r['missing']) === 1, 'Summen wie bisher für die Con-Währung, fremde Währung als „Kurs fehlt“');
con_transaction($OWNER, function (array &$d) { $d['plans'][0]['notes'] = 'neu'; });
t(con_read_raw(CON_FILE . '.v2-backup') === $rawV2 && con_read_raw(CON_FILE) === $rawV2, 'erstes Speichern: Sicherung .v2-backup, alte Datei unverändert');
t(con_load($OWNER)['plans'][0]['notes'] === 'neu' && json_glob(DATA_DIR . '/json/conplan_u*.json') === [DATA_DIR . '/json/conplan_u' . $OWNER . '.json'], 'neuer Stand in der Datei des Kontos der Besitzerin');
con_transaction($OWNER, function (array &$d) { con_do($d, 'ef', ['action' => 'rates_save', 'rates' => ['USD' => '1,5', 'GBP' => '1,2']]); });
$p = con_load($OWNER)['plans'][0];
t(con_exp_eur($p, $p['expenses'][0])['total'] === 18399 && con_exp_eur($p, $p['expenses'][1])['total'] === 7500 && con_exp_eur($p, $p['expenses'][2])['total'] === 1200, 'neuer Con-Kurs: Bezahltes unverändert, Offenes neu');

// v1 und Archiv
foreach (array_merge(json_glob(DATA_DIR . '/json/*'), json_glob(DATA_DIR . '/archive/*')) as $old) json_delete($old);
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
$f = con_file($OWNER); $good = con_read_raw($f);
$key = doc_key($f); $key ? doc_write($key, '{kaputt') : file_put_contents($f, '{kaputt');
t(throws(function () use ($OWNER) { con_load($OWNER); }, 'ConStoreError') && throws(function () use ($OWNER) { con_transaction($OWNER, function (array &$x) {}); }, 'ConStoreError') && con_read_raw($f) === '{kaputt', 'beschädigte Datei: Fehler statt stillem Überschreiben');
$key ? doc_write($key, $good) : file_put_contents($f, $good);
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
t(count($b['entries']) === 2 && $b['entries'][0]['title'] === 'Miete' && !empty($b['entries'][1]['con_id']) && strpos($b['entries'][1]['docs'], 'conplan.php?c=') === 0, 'Budget: genau ein verlinkter Posten je Con, anderes bleibt');
$as($RICH);
t(!con_may('budget') && throws(function () use ($do) { $do(['action' => 'to_budget']); }), 'Budget-Übernahme nur für die Besitzerin (nicht für andere mit budget.access)');
$as($OWNER);

// ================= Zwei Konten =================
$before = con_read_raw(con_file($OWNER));
$ownPlan = con_load($OWNER)['plans'][0];
$other = con_load($RICH);
t(count($other['plans']) === 1 && $other['plans'][0]['id'] === 'cdefault' && !$other['imported'] && $other['plans'][0]['expenses'] === [], 'zweites Konto: eigener leerer Stand, sieht weder Bestand noch Archiv');
foreach ([['action' => 'exp_save', 'title' => 'fremd', 'amount' => '1'], ['action' => 'con_delete'], ['action' => 'notes_save', 'notes' => 'x'], ['action' => 'exp_delete', 'id' => $ownPlan['expenses'][0]['id']]] as $post)
    t(throws(function () use ($do, $post, $RICH, $ownPlan) { $do($post, $RICH, $ownPlan['id'] === 'cdefault' ? 'geraten' : $ownPlan['id']); }), 'fremde Plan-Nummer: ' . $post['action'] . ' abgelehnt');
t(throws(function () use ($do, $RICH) { $do(['action' => 'con_undelete', 'id' => 'cdefault'], $RICH, 'cdefault'); }), 'fremder Papierkorb ist nicht erreichbar');
$do(['action' => 'estimate_apply', 'name' => 'B', 'ticket' => '5', 'target' => $ownPlan['id']], $RICH, 'cdefault');
$do(['action' => 'notes_save', 'notes' => 'von B'], $RICH, 'cdefault');
t(con_read_raw(con_file($OWNER)) === $before && con_file($RICH) !== con_file($OWNER) && con_load($RICH)['plans'][0]['notes'] === 'von B', 'zweites Konto ändert nie die Daten des ersten');
t(strpos(con_export_json(con_load($RICH), $ownPlan['id']), '"plans": []') !== false, 'Export fremder Plan-Nummer ist leer');
t(throws(function () { con_load(0); }, 'ConStoreError'), 'ohne Konto-Nummer kein Zugriff');

// ================= Obergrenzen =================
t(CON_LIMITS['plans'] === 100 && CON_LIMITS['expenses'] === 1000 && CON_MAX_ACCOUNT_BYTES === 5000000, 'Obergrenzen je Konto als Konstanten');
t(throws(function () use ($RICH) { con_transaction($RICH, function (array &$d) { for ($i = 0; $i < CON_LIMITS['plans']; $i++) $d['plans'][] = con_blank(); }); }) && count(con_load($RICH)['plans']) <= 2, 'Obergrenze Pläne greift, nichts gespeichert');
t(throws(function () use ($RICH) { con_transaction($RICH, function (array &$d) { $d['plans'][0]['expenses'] = array_fill(0, CON_LIMITS['expenses'] + 1, con_exp_fill(['id' => 'x', 'amount' => 1])); }); }), 'Obergrenze Einträge greift');
t(throws(function () use ($RICH) { con_transaction($RICH, function (array &$d) { for ($i = 0; $i < 90; $i++) $d['plans'][] = con_blank(['notes' => str_repeat('x', 60000)]); }); }), 'Obergrenze Größe greift');
t(!throws(function () { con_check_limits(['plans' => array_fill(0, 120, []), 'pack_templates' => []], ['plans' => array_fill(0, 119, []), 'pack_templates' => []], 10, 9); }), 'alter, größerer Bestand bleibt nutzbar (nur Wachsen wird abgelehnt)');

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

// ================= Zugriff: nur die Besitzerin =================
$m = widgets_available()['conplan'] ?? null;
t($m !== null && empty($m['error']) && !empty($m['owner']) && ($m['permission'] ?? '') === 'con.access', 'Widget „conplan“ lädt, owner-only, Recht con.access');
t(!isset(widgets_available()['con']), 'Widget-Typ „con“ gibt es nicht mehr');
$as($OWNER); $wo = widget_allowed($m); $co = con_access(); $as($ADMIN2); $wa = widget_allowed($m); $ca = con_access(); $as($RICH); $wr = widget_allowed($m); $cr = con_access(); $as(null); $wg = widget_allowed($m); $cg = con_access();
t($wo && !$wa && !$wr && !$wg, 'Widget conplan: nur Besitzerin (nicht zweite Admin, nicht Mitglied mit Recht, nicht Gast)');
t($co === $OWNER && $ca === 0 && $cr === 0 && $cg === 0, 'die eine Zugangsprüfung: nur Besitzerin');
t(in_array('conplan.php', PAGE_OWNER_ONLY, true) && (PAGE_REQUIRED_PERMISSION['conplan.php'] ?? '') === 'con.access', 'Seitenregister: conplan.php owner-only + Recht con.access');
$src = (string)file_get_contents($root . '/conplan.php');
t(strpos($src, '$uid = con_require_access();') !== false && strpos($src, 'page_is_site_owner') === false, 'conplan.php nutzt nur die eine Zugangsprüfung');
$dash = (string)file_get_contents($root . '/dashboard.php');
t(preg_match("/case 'conplan\.php':[^\\n]*\\n(?:[^\\n]*\\n){2}\\s*\\\$cuid = con_access\(\)/", $dash) === 1, 'Dashboard-Live-Info: dieselbe Zugangsprüfung');

// ---------- keine Hilfsfelder im Speicher, Bestand bleibt bei der Besitzerin ----------
t(strpos((string)con_read_raw(con_file($OWNER)), '"_me"') === false, 'keine internen Hilfsfelder in der gespeicherten Datei');
foreach (array_merge(json_glob(DATA_DIR . '/json/*'), json_glob(DATA_DIR . '/archive/*')) as $old) json_delete($old);
save_json(CON_FILE, ['version' => 2, 'active' => 'x', 'imported' => [], 'cons' => [['id' => 'x', 'name' => 'Bestand', 'expenses' => []]]]);
con_transaction($RICH, function (array &$d) { $d['plans'][0]['notes'] = 'B zuerst'; });
t(con_load($OWNER)['plans'][0]['name'] === 'Bestand' && con_load($RICH)['plans'][0]['name'] !== 'Bestand', 'speichert ein anderes Konto zuerst, bleibt der Bestand trotzdem bei der Besitzerin');
con_transaction($OWNER, function (array &$d) {});
json_delete(con_file($OWNER));
t(con_load($OWNER)['plans'][0]['name'] !== 'Bestand', 'einmal übernommen wird der alte Stand nicht erneut eingelesen');
$pid = 'x';
save_json(con_file($OWNER), ['version' => 3, 'active' => 'x', 'plans' => [con_fill(con_blank(['id' => 'x']))]]);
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

// ---------- Seitenregister: con.php → conplan.php ----------
pages_sync();
$db->prepare("UPDATE pages SET slug = 'con.php', title = 'Mein Con-Titel', access = 'roles' WHERE slug = 'conplan.php' AND kind = 'file'")->execute();
t(page_get('con.php') !== null && page_get('conplan.php') === null, 'Vorbereitung: Register kennt nur noch den alten Eintrag con.php');
pages_sync();
$pg = page_get('conplan.php');
t($pg !== null && page_get('con.php') === null && $pg['title'] === 'Mein Con-Titel' && $pg['access'] === 'roles', 'pages_sync: con.php → conplan.php, eigener Titel und Zugriff bleiben (kein Datenverlust)');
t((int)$db->query("SELECT COUNT(*) FROM pages WHERE slug IN ('con.php','conplan.php')")->fetchColumn() === 1, 'genau ein Registereintrag');
pages_sync(); t((int)$db->query("SELECT COUNT(*) FROM pages WHERE slug IN ('con.php','conplan.php')")->fetchColumn() === 1, 'zweiter Lauf: unverändert (idempotent)');
$ht = (string)file_get_contents($root . '/.htaccess');
t(strpos($ht, 'RewriteRule ^con\.php$ conplan.php [R=301,L,QSA]') !== false, '.htaccess: con.php → conplan.php (301, Query bleibt)');
$web = (string)file_get_contents($root . '/server/module/04-web.sh');
t(strpos($web, 'location = /con.php { return 301 /conplan.php') !== false && strpos($web, 'nginx_con_migrate()') !== false, 'nginx: neue Blöcke + Migration für vorhandene Blöcke');

// ================= Seite über HTTP: Rechte, CSRF, GET ohne Schreiben, XSS =================
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . '); session_save_path(' . var_export($tmp, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if ($p === "/__login") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)$_GET["uid"]); echo "ok"; exit; }
if ($p !== "/conplan.php") { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = $p; require ' . var_export($root . '/conplan.php', true) . ';');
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
foreach (['o' => $OWNER, 'a' => $ADMIN2, 'r' => $RICH] as $jar => $uid) $http('/__login?uid=' . $uid, $jar);
[$c1] = $http('/conplan.php', 'a'); [$c2] = $http('/conplan.php', 'r'); [$c3] = $http('/conplan.php', 'g'); [$c4] = $http('/conplan.php?export=json_all', 'r');
t($c1 === 403 && $c2 === 403 && $c3 === 302 && $c4 === 403, 'HTTP: zweite Admin und Mitglied mit Recht 403 (auch Export), Gast zur Anmeldung');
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
$snap = con_read_raw(con_file($OWNER));
[$cx] = $http('/conplan.php?c[]=1&msg[]=2&uid[]=3&undo=exp_undelete&export[]=1', 'o'); t($cx === 200, 'Listen statt Text in der Adresse stören nicht');
[$code, $html] = $http('/conplan.php?c=' . urlencode($pid) . '&msg=' . urlencode($x) . '&error=' . urlencode($x) . '&wi_p=1&est=1&name=' . urlencode($x) . '&ticket=5', 'o');
t($code === 200 && strpos($html, '<img src=x') === false && strpos($html, 'href="javascript:') === false, 'Seite 200, Eingaben überall maskiert (kein XSS)');
t(!preg_match('/(Warning|Fatal error|Notice|Deprecated):/', $html), 'keine PHP-Meldungen auf der Seite');
foreach (['&export=csv', '&export=ics', '&export=json', '&export=json_all'] as $q) $http('/conplan.php?c=' . urlencode($pid) . $q, 'o');
$other = $d['plans'][1]['id'];
$http('/conplan.php?c=' . urlencode($other), 'o');
t(con_read_raw(con_file($OWNER)) === $snap, 'GET (auch andere Con ansehen, Schnellstart, Export) schreibt nichts');
preg_match('/name="_csrf" value="([^"]+)"/', $html, $mm);
$csrf = $mm[1] ?? '';
t($csrf !== '', 'Formulare tragen das CSRF-Token');
$post = ['action' => 'notes_save', 'con' => $pid, 'notes' => 'per HTTP'];
[$c1] = $http('/conplan.php', 'o', $post);
[$c2] = $http('/conplan.php', 'o', $post + ['_csrf' => $csrf], ['Origin: https://evil.example']);
[$c3] = $http('/conplan.php', 'a', $post + ['_csrf' => $csrf]);
t($c1 === 403 && $c2 === 403 && $c3 === 403 && con_read_raw(con_file($OWNER)) === $snap, 'POST ohne Token, von fremder Herkunft oder ohne Zugang abgelehnt');
[$c1, , $h1] = $http('/conplan.php', 'o', $post + ['_csrf' => $csrf, 'tab' => 'notes']);
$d = con_load($OWNER);
t($c1 === 303 && strpos($h1, '#notes') !== false && $d['plans'][con_index($d, $pid)]['notes'] === 'per HTTP', 'POST mit Token speichert und leitet weiter');
// gleichzeitige Anfragen über den Server
$count = count($d['plans'][con_index($d, $pid)]['expenses']);
$mh = curl_multi_init(); $hs = [];
for ($i = 0; $i < 12; $i++) {
    $ch = curl_init('http://127.0.0.1:' . $port . '/conplan.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => "$tmp/o", CURLOPT_HTTPHEADER => ['User-Agent: Test'], CURLOPT_POSTFIELDS => http_build_query(['action' => 'exp_save', 'con' => $pid, 'title' => "par$i", 'amount' => '1', '_csrf' => $csrf])]);
    curl_multi_add_handle($mh, $ch); $hs[] = $ch;
}
do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running);
$d = con_load($OWNER);
t(count($d['plans'][con_index($d, $pid)]['expenses']) === $count + 12, '12 gleichzeitige Anfragen: alle 12 Ausgaben gespeichert');
// Import über das Formular: erst Vorschau (ohne Speichern), dann übernehmen
file_put_contents($tmp . '/imp.json', json_encode(['format' => CON_EXPORT_FORMAT, 'version' => 3, 'plans' => [['name' => 'Aus Datei', 'expenses' => [['title' => 't', 'amount' => 3]]]]]));
$snap = con_read_raw(con_file($OWNER));
[$c1, $prev] = $http('/conplan.php', 'o', ['action' => 'import_preview', 'con' => $pid, '_csrf' => $csrf, 'file' => new CURLFile($tmp . '/imp.json', 'application/json', 'imp.json')]);
preg_match('/name="payload" value="([^"]+)"/', $prev, $mm);
t($c1 === 200 && strpos($prev, 'Aus Datei') !== false && !empty($mm[1]) && con_read_raw(con_file($OWNER)) === $snap, 'Import-Vorschau speichert nichts');
$http('/conplan.php', 'o', ['action' => 'import_apply', 'con' => $pid, '_csrf' => $csrf, 'payload' => $mm[1] ?? '']);
t(in_array('Aus Datei', array_column(con_load($OWNER)['plans'], 'name'), true), 'Import nach Bestätigung übernommen');
[$c1, $body] = $http('/conplan.php', 'o', ['action' => 'pack_toggle', 'con' => $pid, 'id' => $d['plans'][con_index($d, $pid)]['packing'][0]['id'], 'dir' => 'go', 'on' => '1', 'ajax' => '1', '_csrf' => $csrf]);
t($c1 === 200 && json_decode($body, true) === ['ok' => true], 'Packliste ohne Neuladen');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
foreach (array_merge(json_glob(DATA_DIR . '/json/*'), json_glob(DATA_DIR . '/archive/*')) as $old) json_delete($old);
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
