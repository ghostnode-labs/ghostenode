<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Kontolöschung in den angeschlossenen Diensten, Webseiten-Seite (inc/modules/konto_dienste.php) – Aufträge, Wiederholung, Zentrale,
 * Postfach über eine nachgestellte Mailcow-API, Nachlegen nach einer Rückspielung. Nur Attrappen, erfundene Konten, kein Netz.
 *   php tools/tests/konto_dienste_test.php      php tools/ci/my.php tools/tests/konto_dienste_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnkdl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700);
define('DATA_DIR', $tmp . '/data'); define('MCOW_ENV_FILE', $tmp . '/mailcow.env'); define('SV_DIR', $tmp . '/sv'); define('VPN_JSON', $tmp . '/vpn.json');
putenv('GN_SOZAPI_ENV=' . $tmp . '/none.env'); foreach (['KID', 'SECRET', 'URL', 'KID_PREV', 'SECRET_PREV'] as $q) putenv('GN_SOZAPI_' . $q);   // GhostSocials: erst im Abschnitt P1 an
register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/tasks.php';
require_once $root . '/inc/admin/konto_dienste_card.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/mailreg.php';
require_once $root . '/inc/modules/namenssperre.php';
require_once $root . '/inc/modules/oauth.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db(); $PW = 'Sehr-Langes-Passwort-1!';
$rows = fn(int $uid) => $db->query('SELECT * FROM konto_dienste WHERE uid = ' . $uid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$dienste = fn(int $uid) => array_column($rows($uid), 'dienst');
$jetzt = time(); $GLOBALS['__kdl_now'] = $jetzt;

t((int)$db->query('PRAGMA user_version')->fetchColumn() === SITE_SCHEMA_VERSION && SITE_SCHEMA_VERSION >= 43 && in_array('konto_dienste', db_tables($db), true), 'Migration 43: Tabelle da');
auth_create('chefin', $PW, 1, 'Chefin'); $owner = auth_owner_id();
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['KD']); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['KDV']); $rv = (int)$db->lastInsertId();
foreach (['admin.access', 'users.view', 'users.manage'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rv, $p]);
$mk = fn(string $n) => auth_create($n, $PW, $role, ucfirst($n));

t(!kdl_an() && kdl_bedenkzeit() === 24, 'Vorgabe: ausgeschaltet, 24 Stunden Bedenkzeit');
set_setting('kdl_an', '1'); set_setting('kdl_bedenkzeit', '0');   // Schalter und Bedenkzeit: eigener Abschnitt unten
// ---------- ohne Dienste: nichts, Löschung unverändert
$a = $mk('anna'); t(konto_loeschen(user_load($a)) === [] && $rows($a) === [], 'ohne eingerichtete Dienste: kein Auftrag');
t(kdl_vorschau($owner) === [], 'Vorschau ohne Dienste leer');

// ---------- eingerichtete Dienste
oa_schema();
foreach (['nextcloud', 'matrix', 'darkroom'] as $s) set_setting($s . '_oidc_client', 'gnc_' . $s);
set_setting('mail_domain', 'gn.example');
$b = $mk('berta'); $v = kdl_vorschau($b); $txt = json_encode($v, JSON_UNESCAPED_UNICODE);
t(array_column($v, 'name') === ['GhostCloud', 'GhostChat'], 'Vorschau nennt nur eingerichtete Dienste: ' . implode(', ', array_column($v, 'name')));
t(!str_contains($txt, 'Strip') && !str_contains($txt, 'VPN'), 'interne Dienste stehen nie in der Vorschau');
$db->prepare("INSERT INTO oauth_apps (client_id, name, user_id, redirects, created) VALUES ('gnc_nextcloud', 'x', 0, '', 0)")->execute(); $app = (int)$db->lastInsertId();
$db->prepare("INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, 0, '', 0)")->execute([$b, $app]);
t(array_column(kdl_vorschau($b), 'genutzt', 'name') === ['GhostCloud' => true, 'GhostChat' => false], 'Vorschau: benutzte Dienste erkannt');

t(konto_loeschen(user_load($b)) === [] && user_load($b) === null, 'Webseiten-Löschung fertig, ohne auf Dienste zu warten');
t($dienste($b) === ['strip', 'matrix', 'nextcloud'], 'je eingerichtetem Dienst ein Auftrag: ' . implode(', ', $dienste($b)));
$x = kdl_export();
t(count($x) === 3 && $x[0] === ['id' => (int)$rows($b)[0]['id'], 'dienst' => 'strip', 'sub' => (string)$b, 'adresse' => ''], 'Export: nur Auftrag, Dienst, Nummer');
t(!preg_match('/berta/i', json_encode($rows($b))), 'gespeichert: kein Name');
kdl_anlegen($b); t(count($rows($b)) === 3, 'zweimal anlegen: keine doppelten Aufträge');

// ---------- Rückmeldung
[$j1, $j2, $j3] = $rows($b);
kdl_ack(['done' => [(int)$j3['id']], 'wait' => [(string)$j2['id'] => 'läuft noch'], 'failed' => [(string)$j1['id'] => 'Dienst <b>weg</b> token=abcdef123456']]);
$r = array_column($rows($b), null, 'dienst');
t(!isset($r['nextcloud']) && (int)$r['matrix']['versuche'] === 0 && (int)$r['matrix']['next_try'] === $jetzt + 110, 'erledigt = Zeile weg; „läuft noch“ zählt nicht als Fehler');
t((int)$r['strip']['versuche'] === 1 && (int)$r['strip']['next_try'] === $jetzt + 120 && !str_contains($r['strip']['err'], '<') && !str_contains($r['strip']['err'], 'abcdef'), 'Fehler: Abstand wächst, Text bereinigt: ' . $r['strip']['err']);
t(kdl_export() === [], 'vor Ablauf des Abstands kein neuer Versuch');
$GLOBALS['__kdl_now'] = $jetzt + 130; t(count(kdl_export()) === 2, 'danach wieder fällig');
$last = 0; $wachs = true; for ($i = 0; $i < 12; $i++) { $j = $rows($b)[0]; kdl_fehler($j, 'x'); $d = (int)$rows($b)[0]['next_try'] - kdl_now(); $wachs = $wachs && $d >= $last && $d <= 21600; $last = $d; }
t($wachs && $last === 21600, 'Abstand wächst bis höchstens 6 Stunden');
$GLOBALS['__kdl_now'] = $jetzt + KDL_AUFGEBEN + 100; kdl_fehler($rows($b)[0], 'immer noch weg'); t($rows($b)[0]['stand'] === 'pruefen', 'nach 14 Tagen: von Hand prüfen, nicht vergessen');
$GLOBALS['__kdl_now'] = $jetzt;
t(kdl_ack(['done' => [(int)$rows($b)[0]['id'], 99999], 'failed' => 'Unsinn']) === ['done' => 0, 'wait' => 0, 'failed' => 0, 'manual' => 0], 'zurückgestellte/unbekannte Aufträge nimmt die Rückmeldung nicht an');

// ---------- nie löschen, solange/wenn es unter der Nummer ein Konto gibt
$c = $mk('carla'); kdl_anlegen($c);
t(array_filter(kdl_export(), fn($q) => (int)$q['sub'] === $c) === [] && count(array_filter($rows($c), fn($q) => $q['stand'] === 'pruefen')) === 3, 'Konto existiert (z. B. Rückspielung): nichts hinausgeben, prüfen');
$db->exec('DELETE FROM konto_dienste WHERE uid = ' . $c);
kdl_anlegen($c); set_setting('konto_loeschung_' . $c, '{"uid":' . $c . '}');
t(array_filter(kdl_export(), fn($q) => (int)$q['sub'] === $c) === [] && $rows($c)[0]['stand'] === 'offen', 'Löschung auf der Webseite läuft noch: warten');
$db->exec("DELETE FROM settings WHERE key = 'konto_loeschung_" . $c . "'"); $db->exec('DELETE FROM konto_dienste');
try { konto_loeschen(user_load($owner)); $ok = false; } catch (RuntimeException $e) { $ok = true; }
t($ok && $rows($owner) === [], 'Besitzerin: nie ein Auftrag');

// ---------- läuft hier das Root-Script, bekommt jeder Dienst einen Auftrag
file_put_contents(SV_DIR . '/status.json', '{}');
$d = $mk('dora'); konto_loeschen(user_load($d));
t($dienste($d) === KDL_ROOT, 'mit Agent: alle Dienste (ob eingerichtet, weiß der Server)');
t(array_column(kdl_export(), 'adresse', 'dienst')['postfach'] === 'dora@gn.example', 'Webmail: Adresse des Kontos geht mit');
ns_freigeben('dora'); $d2 = $mk('dora');   // neu angemeldet, gleicher Name
t(array_column(kdl_export(), 'adresse', 'dienst')['postfach'] === '', 'Webmail: gehört die Adresse inzwischen jemand anderem, geht sie nicht hinaus');
unlink(SV_DIR . '/status.json'); $db->exec('DELETE FROM konto_dienste');

// ---------- GhostMail über die nachgestellte Mailcow-API
file_put_contents(MCOW_ENV_FILE, "MCOW_API_URL='http://127.0.0.1:18080'\nMCOW_API_KEY='" . str_repeat('A', 32) . "'\nMCOW_HOST='mail.gn.example'\n"); mcow_env(true);
$BOX = []; $AUS = false; $KLEMMT = false; $CALLS = [];
$api = function (string $m, string $url, array $h, ?string $body) use (&$BOX, &$AUS, &$KLEMMT, &$CALLS): array {
    $p = preg_replace('#^.*/api/v1/#', '', $url); $CALLS[] = $m . ' ' . $p . ' ' . $body;
    if ($AUS) return [502, ''];
    if (preg_match('#^get/mailbox/(.+)$#', $p, $x)) return [200, json_encode(isset($BOX[$x[1]]) ? ['username' => $x[1]] + $BOX[$x[1]] : new stdClass())];
    if ($p === 'delete/mailbox' && $m === 'POST') { foreach (json_decode($body, true) as $a) if (!$KLEMMT) unset($BOX[$a]); return [200, '[{"type":"success","msg":"ok"}]']; }
    return [404, '{}'];
};
/** wie das Root-Script: fällige Postfach-Aufträge einzeln anstoßen und zurückmelden */
function kdl_mail_lauf(callable $api): int { $n = 0; foreach (kdl_faellig(['mailcow'], 50) as $j) { [$c, $w] = kdl_mail_auftrag((int)$j['id'], $api); $n += kdl_ack($c === 0 ? ['done' => [(int)$j['id']]] : [$c === 3 ? 'manual' : 'failed' => [(string)$j['id'] => $w]])['done']; } return $n; }
$postfach = function (int $uid, string $adr) use ($db, &$BOX) { $db->prepare('INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, 1, 0, 0)')->execute([$uid, $adr]); $BOX[$adr] = ['active' => 1]; };
mrg_db();
$e = $mk('emil'); $postfach($e, 'emil@gn.example');
$antrag = fn(int $u, string $l, string $st, int $mc) => $db->prepare("INSERT INTO mailreg_requests (user_id, lpart, dom, address, status, slot, mc_state, created, updated) VALUES (?, ?, 'gn.example', ?, ?, ?, ?, 0, 0)")->execute([$u, $l, $l . '@gn.example', $st, $st === 'abgelehnt' ? null : $l . '@gn.example', $mc]);
$antrag($e, 'emil.privat', 'aktiv', 1); $BOX['emil.privat@gn.example'] = ['active' => 1]; $antrag($e, 'emil.nein', 'abgelehnt', 0);
$f = $mk('fritz'); $postfach($f, 'fritz@gn.example');
$vm = array_column(kdl_vorschau($e), null, 'name')['GhostMail'] ?? [];
t(($vm['adressen'] ?? []) === ['emil@gn.example', 'emil.privat@gn.example'], 'Vorschau nennt die Postfächer');
konto_loeschen(user_load($e));
$mj = array_values(array_filter($rows($e), fn($q) => $q['dienst'] === 'mailcow'));
t(array_column($mj, 'kennung') === ['emil@gn.example', 'emil.privat@gn.example'], 'je Postfach ein Auftrag mit Adresse');
t((int)$db->query("SELECT COUNT(*) FROM mailreg_requests WHERE address = 'emil.nein@gn.example'")->fetchColumn() === 0, 'Antrag ohne Postfach sofort gelöscht');
t(array_unique(array_column(array_filter(kdl_export(), fn($q) => $q['dienst'] === 'mailcow'), 'adresse')) === [''], 'das Root-Script stößt Postfächer nur an, die Adresse bekommt es nicht');
$AUS = true; t(kdl_mail_lauf($api) === 0 && (int)$rows($e)[count($rows($e)) - 1]['versuche'] === 1 && isset($BOX['emil@gn.example']), 'Mailcow weg: Fehler, Auftrag bleibt');
$AUS = false; $KLEMMT = true; $GLOBALS['__kdl_now'] += 700; t(kdl_mail_lauf($api) === 0 && mcow_box($e) !== null, 'Löschen wirkt nicht: nicht als erledigt gewertet');
$KLEMMT = false; $GLOBALS['__kdl_now'] += 7000;
// neues Konto mit demselben Namen, bevor das alte Postfach weg ist: darf es nie übernehmen – und das alte wird dann nur von Hand gelöscht
ns_freigeben('emil'); $e2 = $mk('emil'); $soll = mcow_desired();
t(!isset($soll['boxes']['emil@gn.example']) || $soll['boxes']['emil@gn.example']['uid'] === $e, 'neues Konto mit gleichem Namen bekommt das alte Postfach nicht');
t(kdl_mail_lauf($api) === 1 && isset($BOX['emil@gn.example']) && !isset($BOX['emil.privat@gn.example']), 'gleiche Adresse, anderes Konto → nicht gelöscht; das eindeutige schon');
$pj = array_values(array_filter($rows($e), fn($q) => $q['stand'] === 'pruefen')); t(count($pj) === 1 && $pj[0]['kennung'] === 'emil@gn.example', '… sondern zur Prüfung');
$db->exec('DELETE FROM users WHERE id = ' . $e2);
$chef = user_load($owner);
t(str_contains(kdl_admin($chef, 'kdl_retry', (int)$pj[0]['id']), 'erneut') && kdl_mail_lauf($api) === 1 && !isset($BOX['emil@gn.example']) && mcow_box($e) === null, 'erneut versuchen: Postfach und Zuordnung weg');
t(isset($BOX['fritz@gn.example']) && mcow_box($f) !== null, 'fremdes Postfach unberührt');
t(implode('|', preg_grep('#delete/#', $CALLS)) !== '' && !preg_grep('#delete/(?!mailbox )#', $CALLS), 'nur delete/mailbox benutzt');
foreach (['contact@gn.example', 'admin@gn.example', 'no-reply@gn.example', 'postmaster@gn.example'] as $sys) { $BOX[$sys] = []; [$r] = kdl_mail_loeschen(777, $sys, $api); t($r === 'manual' && isset($BOX[$sys]), 'nie: ' . $sys); }
$BOX['hand@gn.example'] = []; [$r] = kdl_mail_loeschen(777, 'hand@gn.example', $api); t($r === 'manual' && isset($BOX['hand@gn.example']), 'von Hand angelegtes Postfach ohne Zuordnung: nie');
$g = $mk('gerd'); $postfach($g, 'team-x@gn.example'); $BOX['team-x@gn.example']['shared'] = 1; [$r] = kdl_mail_loeschen($g, 'team-x@gn.example', $api); t($r === 'manual', 'geteiltes Postfach: nie');
foreach (['delete/domain', 'delete/mailbox', 'delete/alias'] as $p) { try { mcow_api('POST', $p, [], $api); $ok = false; } catch (McowError $ex) { $ok = true; } t($ok, 'der allgemeine API-Weg löscht weiter nie: ' . $p); }
chmod(MCOW_ENV_FILE, 0600); file_put_contents(MCOW_ENV_FILE, 'kaputt'); mcow_env(true);
try { kdl_mail_loeschen($f, 'fritz@gn.example', $api); $ok = false; } catch (McowError $ex) { $ok = true; } t($ok && mcow_box($f) !== null, 'Zugang nicht lesbar ≠ nicht eingerichtet');
unlink(MCOW_ENV_FILE); mcow_env(true); t(kdl_mail_loeschen($f, 'fritz@gn.example', $api)[0] === 'done' && mcow_box($f) === null, 'Mailcow nicht eingerichtet = erledigt');

// ---------- Zentrale
$db->exec('DELETE FROM konto_dienste');
kdl_neu(4711, 'nextcloud'); kdl_neu(4711, 'strip'); kdl_neu(4711, 'vpn'); foreach ($rows(4711) as $q) kdl_pruefen($q, 'Konto ist <Admin>');
$verw = user_load(auth_create('verw', $PW, $rv, 'Verw')); $niemand = user_load($mk('niemand'));
$cv = admin_kdl_card($verw); $cc = admin_kdl_card($chef);
t(str_contains($cv, 'GhostCloud') && !str_contains($cv, 'Strip') && !str_contains($cv, 'VPN') && kdl_pruef_zahl($verw) === 1, 'Verwaltung sieht nur die allgemeinen Dienste');
t(str_contains($cc, 'GhostStrip') && str_contains($cc, 'GhostVPN') && kdl_pruef_zahl($chef) === 3 && !str_contains($cc, '<Admin>'), 'Besitzerin sieht alle, Text ist geschützt');
t(str_contains($cv, '#4711') && str_contains($cv, 'Erneut versuchen') && str_contains($cv, 'Von Hand erledigt'), 'Karte: Nummer und Knöpfe');
$sid = (int)array_column($rows(4711), 'id', 'dienst')['strip']; $nid = (int)array_column($rows(4711), 'id', 'dienst')['nextcloud'];
$nein = function (callable $fn): bool { try { $fn(); return false; } catch (KdlError $e) { return true; } };
t($nein(fn() => kdl_admin($verw, 'kdl_retry', $sid)) && $nein(fn() => kdl_admin($niemand, 'kdl_retry', $nid)) && $nein(fn() => kdl_admin(['preview' => 1] + $chef, 'kdl_retry', $nid)) && $nein(fn() => kdl_admin($chef, 'quatsch', $nid)), 'Rechte: interner Dienst, ohne Recht, Ansicht als Rolle, unbekannt → abgelehnt');
kdl_admin($verw, 'kdl_retry', $nid); t($rows(4711)[0]['stand'] === 'offen' && $nein(fn() => kdl_admin($verw, 'kdl_done', $nid)), 'erneut versuchen; offene lassen sich nicht einfach abschließen');
kdl_admin($chef, 'kdl_done', $sid); t(count($rows(4711)) === 2, 'von Hand erledigt');
$log = json_encode($db->query("SELECT action, target, detail FROM event_log WHERE action LIKE '%Dienst%'")->fetchAll()) . json_encode($db->query("SELECT action, detail FROM audit_log WHERE action LIKE '%Dienst%'")->fetchAll());
t(!str_contains($log, 'Strip') && !str_contains($log, 'emil') && str_contains($log, 'geloeschte-4711'), 'Protokolle: keine Namen, keine Adressen, interner Dienst nicht genannt');
$db->exec('DELETE FROM konto_dienste'); t(admin_kdl_card($chef) === '', 'nichts offen: keine Karte');

// ---------- nach einer Rückspielung
$uids = array_column(kl_protokoll_lesen(), 'uid');
t(in_array($b, $uids, true) && kdl_nachlegen($uids) === 3 * count(array_unique($uids)), 'Nachlegen: jedes protokollierte Konto, jeder eingerichtete Dienst');
t(kdl_nachlegen($uids) === 0 && $rows($b)[0]['grund'] === 'rueckspielung', 'zweimal nachlegen: nichts doppelt');
t(kdl_nachlegen([$f, $owner, 0, -3]) === 0, 'bestehende Konten werden nie nachgelegt');
$code = (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . ';' : '') . 'define("DATA_DIR", ' . var_export($tmp . '/data', true) . ');define("SV_DIR", ' . var_export($tmp . '/sv', true) . '); $argv = array_merge(["x"], ARGS); require FILE;';
$cli = function (string $datei, array $args, string $in = '') use ($code, $root): array {
    $p = proc_open([PHP_BINARY, '-r', strtr($code, ['ARGS' => var_export($args, true), 'FILE' => var_export($root . '/tools/' . $datei, true)])], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $io);
    fwrite($io[0], $in); fclose($io[0]); $o = stream_get_contents($io[1]); $er = stream_get_contents($io[2]); return [proc_close($p), $o, $er];
};
$db->exec('DELETE FROM konto_dienste');
[$rc, $o, $er] = $cli('loeschprotokoll.php', ['anwenden']); t($rc === 0 && str_contains($o, 'Lösch-Aufträge an die Dienste: ') && count($rows($b)) === 3, 'loeschprotokoll.php anwenden legt nach: ' . trim($o . $er));
[$rc, $o] = $cli('konto-dienste.php', ['export']); $x = json_decode($o, true); t($rc === 0 && $x['v'] === 1 && count($x['jobs']) > 0, 'konto-dienste.php export');
[$rc, $o] = $cli('konto-dienste.php', ['ack'], json_encode(['done' => array_column($x['jobs'], 'id')])); t($rc === 0 && json_decode($o, true)['done'] === count($x['jobs']), 'konto-dienste.php ack');
[$rc] = $cli('konto-dienste.php', ['nachlegen', 'rm -rf']); t($rc === 2, 'nachlegen: nur bekannte Dienste');
$db->exec('DELETE FROM konto_dienste'); [$rc, $o] = $cli('konto-dienste.php', ['nachlegen', 'nextcloud']); t($rc === 0 && $dienste($b) === ['nextcloud'], 'nachlegen für einen Dienst');

// ---------- frühere Löschungen (vor Einführung): nie von selbst
$db->exec('DELETE FROM konto_dienste'); $seit = kdl_seit();
t($seit > 0 && $seit <= time() && $seit >= $jetzt - 60, 'Migration merkt sich den Zeitpunkt der Einführung');
$h = $mk('hanna'); $hz = $db->query('SELECT * FROM users WHERE id = ' . $h)->fetch(PDO::FETCH_ASSOC); $alt = $seit - 86400;
$db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $alt - 86400 * 30), $h]); $hz['created_at'] = date('Y-m-d H:i:s', $alt - 86400 * 30);
$db->exec('DELETE FROM users WHERE id = ' . $h); kl_protokoll_schreiben($h, $hz['created_at'], $alt);
t(kdl_nachlegen([$h]) === 0 && $rows($h) === [], 'früher gelöscht: Nachlegen legt nichts an');
t(kdl_nachlegen([800001], KDL_ROOT, [['uid' => 800001, 'zeit' => $alt, 'seit' => $hz['created_at']]]) === 0, 'auch nicht, wenn der Eintrag nur in der Kopie steht');
[$rc, $o] = $cli('loeschprotokoll.php', ['anwenden']); t($dienste($h) === ['alle'] && $rows($h)[0]['stand'] === 'frueher', 'backup nachloeschen: nur zur Entscheidung vorgemerkt');
t(!in_array((string)$h, array_column(kdl_export(), 'sub'), true) && !in_array((string)$h, array_column(kdl_liste($chef), 'uid')), 'geht nie an den Server');
// Rückspielung bringt das alte Konto zurück: Webseite löscht erneut, die Dienste nicht
$db->exec('DELETE FROM konto_dienste'); $cols = array_keys($hz); $db->prepare('INSERT INTO users (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($hz));
kl_nachloeschen(); t(user_load($h) === null && $dienste($h) === ['alle'] && $rows($h)[0]['stand'] === 'frueher', 'Rückspielung: Webseite erneut gelöscht, Dienste bleiben zur Entscheidung');
$db->prepare("INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (800002, 'alt@gn.example', 0, ?, 0)")->execute([$alt]); kdl_frueher_erfassen();
t($dienste(800002) === ['alle'], 'Postfach ohne Konto aus der Zeit davor: auch erfasst'); t(kdl_frueher_erfassen() === 0, 'nichts doppelt');
$hid = (int)$rows($h)[0]['id'];
t(kdl_frueher_liste($verw) === [] && admin_kdl_extra($verw) === '' && $nein(fn() => kdl_admin($verw, 'kdl_alt', $hid)), 'Verwaltung ohne RootAdmin: sieht und darf es nicht');
$cx = admin_kdl_extra($chef); t(str_contains($cx, 'Frühere Löschungen – Dienste von Hand entscheiden') && str_contains($cx, 'Jetzt löschen') && str_contains($cx, '#' . $h), 'Besitzerin sieht die Liste');
kdl_admin($chef, 'kdl_alt', $hid); t(array_slice($dienste($h), 1) === ['strip', 'matrix', 'nextcloud'] && kdl_entschieden($h) && array_column(kdl_frueher_liste($chef), 'uid') == [800002], 'jetzt löschen: Aufträge nur für dieses Konto');
t($nein(fn() => kdl_admin($chef, 'kdl_alt', $hid)), 'zweimal geht nicht'); $db->exec("DELETE FROM konto_dienste WHERE stand = 'offen'"); kdl_frueher_erfassen();
t($dienste($h) === ['alle'] && kdl_nachlegen([$h]) === 3, 'entschieden bleibt gemerkt; spätere Rückspielung eines Dienstes löscht dann mit');
$db->exec("DELETE FROM konto_dienste"); set_setting('kdl_seit', ''); t(kdl_nachlegen([$b]) === 0, 'Zeitpunkt unbekannt: nichts von selbst'); set_setting('kdl_seit', (string)$seit);

// ---------- Sperrfrist für Namen
$db->exec('DELETE FROM namens_sperre');
$i = $mk('Ida.Rot'); $antrag($i, 'rotkehlchen', 'aktiv', 1); inbox_alias_on_rename($i, 'idalt', 'Ida.Rot');
konto_loeschen(user_load($i)); $z = $db->query('SELECT * FROM namens_sperre')->fetchAll(PDO::FETCH_ASSOC);
t(count($z) === 3 && !preg_match('/ida|rot/i', json_encode($z)) && count(array_filter($z, fn($q) => strlen($q['h']) === 64)) === 3 && !array_diff(array_keys($z[0]), ['h', 'art', 'bis']), 'nur Prüfsummen mit Ablauf gespeichert');
$geht = function (string $n) use ($mk): bool { try { $mk($n); return true; } catch (InvalidArgumentException $e) { return false; } };
t(ns_name_gesperrt('ida.rot') && ns_name_gesperrt('IDA.ROT') && !ns_name_gesperrt('ida.blau'), 'Registrierung: Name gesperrt, Groß/klein egal');
t(!$geht('ida.rot') && !$geht('rotkehlchen') && !$geht('idalt'), 'kein Weg legt ihn an; auch Postfach- und Alias-Namen nicht');
t(!str_starts_with(acc_free_username('ida.rot'), 'ida.rot') || acc_free_username('ida.rot') !== 'ida.rot', 'Discord-Anlage weicht aus');
$k = $mk('konrad'); $mrgNein = function (string $n) use ($k): bool { try { mrg_check_local($n, $k, 'gn.example'); return false; } catch (MrgError $e) { return true; } };
t($mrgNein('ida.rot') && mrg_address_taken('rotkehlchen@gn.example') && mrg_address_taken('ida.rot@zweite.example') && !mrg_address_taken('frei@gn.example'), 'Postfach: Name und Adresse gesperrt');
t(inbox_alias_on_rename($k, 'idalt', 'konrad') === false && inbox_alias_uid('idalt') !== $k, 'Alias: gesperrte Adresse nie');
t(str_contains((string)file_get_contents($root . '/admin.php'), 'auth_username_sperrfrist($username)') && str_contains((string)file_get_contents($root . '/inc/modules/kontoschutz.php'), "auth_username_sperrfrist((string)\$u['username'])"), 'Umbenennen in der Zentrale und Rückgängig prüfen die Sperre');
t($nein(fn() => kdl_admin($verw, 'kdl_name_frei', 0, 'ida.rot')) && $nein(fn() => kdl_admin($chef, 'kdl_name_frei', 0, 'nie.gesehen')) && !$geht('ida.rot'), 'freigeben: nur Besitzerin/RootAdmin, nur vorhandene');
kdl_admin($chef, 'kdl_name_frei', 0, 'Ida.Rot'); t($geht('ida.rot') && !$geht('rotkehlchen'), 'einzeln freigegeben, die übrigen bleiben gesperrt');
t(!str_contains(json_encode($db->query("SELECT action, target, detail FROM event_log WHERE action LIKE 'Gesperrter Name%'")->fetchAll()), 'da.'), 'Protokoll nennt den Namen nicht');
$GLOBALS['__ns_now'] = time() + NS_TAGE * 86400 + 60; t(!ns_name_gesperrt('rotkehlchen') && ns_aufraeumen() === 2 && ns_zahl() === 0, 'nach 12 Monaten von selbst frei und gelöscht'); unset($GLOBALS['__ns_now']);
$l1 = $mk('lars'); $m1 = $mk('mona'); $antrag($m1, 'lars', 'aktiv', 1); konto_loeschen(user_load($m1)); t(!ns_name_gesperrt('lars') && ns_name_gesperrt('mona'), 'was ein bestehendes Konto als Namen trägt, wird nicht gesperrt');

// ---------- K1: vorgemerkt bleibt vorgemerkt, auch ohne Eintrag im Lösch-Protokoll
$db->exec('DELETE FROM konto_dienste'); foreach (glob(kl_protokoll_dir() . '/*') as $q) unlink($q);
$vor = $mk('viola'); $vz = $db->query('SELECT * FROM users WHERE id = ' . $vor)->fetch(PDO::FETCH_ASSOC); $db->exec('DELETE FROM users WHERE id = ' . $vor);
$db->prepare("INSERT INTO konto_dienste (uid, dienst, stand, grund, created) VALUES (?, 'alle', 'frueher', 'frueher', 0)")->execute([$vor]);
$cols = array_keys($vz); $db->prepare('INSERT INTO users (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($vz));
konto_loeschen(user_load($vor));   // nach Rückspielung erneut gelöscht, der erste Protokolleintrag ist schon abgelaufen
t(kdl_fruehere() === [] && $dienste($vor) === ['alle'] && kdl_nachlegen([$vor]) === 0 && $dienste($vor) === ['alle'], 'K1: Sammelzeile zählt unabhängig vom Lösch-Protokoll');

// ---------- K2: nur ein leeres Objekt heißt „kein Postfach“
file_put_contents(MCOW_ENV_FILE, "MCOW_API_URL='http://127.0.0.1:18080'\nMCOW_API_KEY='" . str_repeat('A', 32) . "'\nMCOW_HOST='mail.gn.example'\n"); mcow_env(true);
$db->exec("INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (900001, 'zoe@gn.example', 0, 0, 0)");
foreach (['[]', '[{"username":"zoe@gn.example"}]', '{"type":"error","msg":"api key"}', '{"username":""}', 'null', '""', 'kein json', ''] as $antw) {
    try { kdl_mail_loeschen(900001, 'zoe@gn.example', fn() => [200, $antw]); $ok = false; } catch (McowError $ex) { $ok = true; }
    t($ok && mcow_box(900001) !== null, 'K2: Fehler, Zuordnung bleibt: ' . ($antw === '' ? '(leer)' : $antw));
}
t(kdl_mail_loeschen(900001, 'zoe@gn.example', fn() => [200, ' {} '])[0] === 'done' && mcow_box(900001) === null, 'K2: {} = kein Postfach');

// ---------- K3: kein Unterschied zwischen vergeben und gesperrt
ns_sperren('name', 'geist'); $mk('belegt'); $wer = $mk('wer');
$txt = function (callable $fn): string { try { $fn(); return 'ging'; } catch (Throwable $e) { return $e->getMessage(); } };
t(auth_validate('geist', 'kurz', 'kurz') === auth_validate('belegt', 'kurz', 'kurz') && auth_validate('geist', $PW, $PW) === auth_validate('belegt', $PW, $PW), 'K3: Vorprüfung gleich, auch mit falschem Passwort');
t($txt(fn() => mrg_check_local('geist', $wer, 'gn.example')) === $txt(fn() => mrg_check_local('belegt', $wer, 'gn.example')), 'K3: Postfach-Antrag gleich');
t($txt(fn() => auth_create('geist', $PW, $role)) === 'Den Benutzernamen gibt es schon.', 'K3: letzte Sperre mit demselben Text');
foreach (['inc/core/accounts.php' => 'auth_username_sperrfrist($u)) return \'Den Benutzernamen gibt es schon.\'', 'admin.php' => 'auth_username_sperrfrist($u)) $error = \'Den Benutzernamen gibt es schon.\''] as $dat => $q) t(str_contains((string)file_get_contents($root . '/' . $dat), $q), 'K3: ' . $dat . ' prüft an derselben Stelle');

// ---------- K4: Sammelzeilen sind keine Aufträge
$db->exec('DELETE FROM konto_dienste'); foreach (['frueher', 'entschieden'] as $q => $stand) $db->prepare("INSERT INTO konto_dienste (uid, dienst, stand, created) VALUES (?, 'alle', ?, 0)")->execute([900010 + $q, $stand]);
kdl_neu(900012, 'nextcloud'); $db->exec("UPDATE konto_dienste SET stand = 'entschieden' WHERE uid = 900012"); $vorher = $db->query('SELECT * FROM konto_dienste ORDER BY id')->fetchAll(PDO::FETCH_ASSOC); $ok = true;
foreach ($vorher as $q) foreach (['kdl_retry', 'kdl_done'] as $act) $ok = $ok && $nein(fn() => kdl_admin($chef, $act, (int)$q['id']));
t($ok && $db->query('SELECT * FROM konto_dienste ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) == $vorher, 'K4: erneut versuchen/abschließen nur für echte Aufträge');

// ---------- S2: Schalter, Bedenkzeit, Anhalten, Zurücknehmen
$db->exec('DELETE FROM konto_dienste'); $GLOBALS['__kdl_now'] = $T0 = time(); set_setting('kdl_an', '0'); set_setting('kdl_bedenkzeit', '24');
$p = $mk('paula'); $postfach($p, 'paula@gn.example'); konto_loeschen(user_load($p)); $pid = fn(string $d) => (int)array_column($rows($p), 'id', 'dienst')[$d];
$GLOBALS['__kdl_now'] = $T0 + 25 * 3600;
t(count($rows($p)) === 4 && kdl_export() === [] && !kdl_darf($pid('nextcloud')) && kdl_mail_auftrag($pid('mailcow'), $api)[0] === 1 && isset($BOX['paula@gn.example']), 'aus: gesammelt, nichts ausgeführt – auch das Postfach nicht');
[$rc, $o] = $cli('konto-dienste.php', ['export']); t(json_decode($o, true) === ['v' => 1, 'an' => false, 'jobs' => []], 'aus: das Root-Script erfährt es ausdrücklich');
foreach (['ja', 'true', '2', ' 1'] as $q) { set_setting('kdl_an', $q); t(!kdl_an(), 'Schalterwert „' . $q . '“ heißt nicht an'); }
t($nein(fn() => kdl_admin($verw, 'kdl_schalter', 24, 'an')) && $nein(fn() => kdl_admin($chef, 'kdl_schalter', 73, 'an')) && $nein(fn() => kdl_admin($chef, 'kdl_schalter', 24, 'vielleicht')) && !kdl_an(), 'Schalter: nur Besitzerin/RootAdmin, nur gültige Werte');
$GLOBALS['__kdl_now'] = $T0; kdl_admin($chef, 'kdl_vormerken', 1, (string)$p);   // bei „aus“ gelöscht: erst nach der Entscheidung (eigener Abschnitt E)
kdl_admin($chef, 'kdl_schalter', 24, 'an'); $GLOBALS['__kdl_now'] = $T0 + 23 * 3600; t(kdl_an() && kdl_export() === [] && !kdl_darf($pid('nextcloud')), 'an, aber Bedenkzeit läuft: nichts');
$GLOBALS['__kdl_now'] = $T0 + 24 * 3600 + 5; t(count(kdl_export()) === 4 && kdl_darf($pid('nextcloud')), 'nach der Bedenkzeit: frei');
t($nein(fn() => kdl_admin($verw, 'kdl_halt', $pid('nextcloud'))) && $nein(fn() => kdl_admin($chef, 'kdl_zurueck', $pid('nextcloud'))) && count($rows($p)) === 4, 'Anhalten nur Besitzerin/RootAdmin; Zurücknehmen nur in der Bedenkzeit');
kdl_admin($chef, 'kdl_halt', $pid('matrix')); t(kdl_export() === [] && !kdl_darf($pid('nextcloud')) && kdl_mail_auftrag($pid('mailcow'), $api)[0] === 1, 'angehalten: das ganze Konto ruht');
kdl_neu($p, 'docs'); t((int)array_column($rows($p), 'halt', 'dienst')['docs'] === 1, 'auch neue Aufträge dieses Kontos ruhen'); $db->exec("DELETE FROM konto_dienste WHERE dienst = 'docs'");
kdl_admin($chef, 'kdl_retry', $pid('nextcloud')); t(kdl_export() === [], '„erneut versuchen“ hebt das Anhalten nicht auf');
kdl_admin($chef, 'kdl_weiter', $pid('matrix')); t(count(kdl_export()) === 4, 'fortgesetzt'); set_setting('kdl_an', '0'); t(!kdl_darf($pid('nextcloud')), 'ausgeschaltet zwischen Liste und Ausführung: nein'); set_setting('kdl_an', '1');
$q1 = $mk('quirin'); konto_loeschen(user_load($q1)); $GLOBALS['__kdl_now'] += 3600; t(str_contains(admin_kdl_card($chef), 'Zurücknehmen') && !str_contains(admin_kdl_card($verw), 'Zurücknehmen') && !str_contains(admin_kdl_card($verw), 'Anhalten'), 'Karte: Knöpfe nur für Besitzerin/RootAdmin');
$m = kdl_admin($chef, 'kdl_zurueck', (int)$rows($q1)[0]['id']); t($dienste($q1) === ['alle'] && str_contains($m, 'bleibt gelöscht') && user_load($q1) === null, 'zurückgenommen: Dienste bleiben, das Webseiten-Konto nicht');
$GLOBALS['__kdl_now'] += 90 * 3600; t(!in_array((string)$q1, array_column(kdl_export(), 'sub'), true) && kdl_nachlegen([$q1]) === 0, 'zurückgenommen: kommt nie von selbst wieder');
$hid = (int)$rows($q1)[0]['id']; kdl_admin($chef, 'kdl_alt', $hid); t(in_array((string)$q1, array_column(kdl_export(), 'sub'), true), '„jetzt löschen“ wirkt ohne weitere Bedenkzeit');
$db->exec('UPDATE konto_dienste SET ab = 0 WHERE uid = ' . $p); $puls = str_repeat('ab', 16); [$rc, $o] = $cli('konto-dienste.php', ['puls', $puls]); t($rc === 0 && $o === $puls . "\n" && kdl_puls() === $puls, 'P6: Lebenszeichen setzen'); [$rc] = $cli('konto-dienste.php', ['puls', 'x y']); t($rc === 1 && kdl_puls() === $puls, 'P6: nur 32 Hex');
[$rc, $o] = $cli('konto-dienste.php', ['darf', (string)$pid('nextcloud'), $puls]); t($rc === 0 && $o === "frei\n", 'Kommandozeile: frei');
foreach ([[], [str_repeat('cd', 16)], ['']] as $q) { [$rc, $o] = $cli('konto-dienste.php', ['darf', (string)$pid('nextcloud'), ...$q]); t($rc === 1 && $o === "nein\n", 'P6: ohne/mit falschem Lebenszeichen nie frei'); }
[$rc, $o] = $cli('konto-dienste.php', ['darf', '1 OR 1', $puls]); t($rc === 1 && $o === "nein\n", 'Kommandozeile: sonst nein');
kdl_bremse_melden(); kdl_bremse_melden(); t(str_contains(admin_kdl_extra($chef), 'mehr als 10 Konten') && (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action LIKE '%angehalten' AND actor = 'System'")->fetchColumn() === 1, 'Bremse: Zentrale zeigt es, ein Eintrag am Tag');
// ---------- N1: von Hand abgeschlossen → Zuordnung mit weg
$db->exec("UPDATE konto_dienste SET stand = 'pruefen' WHERE id = " . $pid('mailcow')); kdl_admin($chef, 'kdl_done', $pid('mailcow')); t(mcow_box($p) === null && !isset(array_column($rows($p), 'id', 'dienst')['mailcow']), 'N1: Postfach von Hand erledigt entfernt auch die Zuordnung');
// ---------- N3: nur hinter dem Tor genannt
t(!preg_match('/GhostStrip[^.]*(gelöscht|löschen)/u', (string)file_get_contents($root . '/datenschutz.php')) && !str_contains((string)file_get_contents($root . '/me.php'), 'GhostStrip') && str_contains((string)file_get_contents($root . '/inc/modules/darkroom.php'), 'zur Löschung vorgemerkt'), 'N3: öffentliche Seiten nennen den internen Dienst nicht');

// ---------- P2: Fristen ab der ersten Ausführung
$db->exec('DELETE FROM konto_dienste'); $GLOBALS['__kdl_now'] = $T1 = time(); set_setting('kdl_an', '0'); set_setting('kdl_bedenkzeit', '0');
kdl_neu(910001, 'matrix'); kdl_neu(910001, 'nextcloud'); $z1 = fn(string $d) => array_column($rows(910001), null, 'dienst')[$d];
$GLOBALS['__kdl_now'] = $T2 = $T1 + 40 * 86400; kdl_admin($chef, 'kdl_schalter', 0, 'an');   // 40 Tage gesammelt, dann eingeschaltet
kdl_wartet($z1('matrix'), 'läuft noch'); kdl_fehler($z1('nextcloud'), 'weg');
t($z1('matrix')['stand'] === 'offen' && (int)$z1('matrix')['versuche'] === 0 && (int)$z1('matrix')['erst'] === $T2, 'P2: 40 Tage alt, erste Ausführung: „läuft noch“ ist kein Fehler');
t($z1('nextcloud')['stand'] === 'offen' && (int)$z1('nextcloud')['versuche'] === 1 && (int)$z1('nextcloud')['erst'] === $T2, 'P2: … und der erste Fehler landet nicht sofort bei „von Hand“');
$GLOBALS['__kdl_now'] = $T2 + KDL_WARTEN_MAX - 60; kdl_wartet($z1('matrix'), 'x'); t((int)$z1('matrix')['versuche'] === 0, 'P2: Grenze zählt ab der ersten Ausführung …');
$GLOBALS['__kdl_now'] = $T2 + KDL_WARTEN_MAX + 60; kdl_wartet($z1('matrix'), 'x'); t((int)$z1('matrix')['versuche'] === 1, 'P2: … danach Fehler');
kdl_admin($chef, 'kdl_halt', (int)$z1('matrix')['id']); $GLOBALS['__kdl_now'] += 30 * 86400; kdl_admin($chef, 'kdl_weiter', (int)$z1('matrix')['id']); kdl_fehler($z1('nextcloud'), 'x');
t($z1('nextcloud')['stand'] === 'offen', 'P2: 30 Tage angehalten verbrauchen die Frist nicht');
$GLOBALS['__kdl_now'] += KDL_AUFGEBEN + 60; kdl_fehler($z1('nextcloud'), 'x'); t($z1('nextcloud')['stand'] === 'pruefen', 'P2: 14 Tage erfolglos → von Hand');
$alt0 = (int)$z1('nextcloud')['created']; kdl_admin($chef, 'kdl_retry', (int)$z1('nextcloud')['id']); t((int)$z1('nextcloud')['erst'] === 0 && (int)$z1('nextcloud')['created'] === $alt0, 'P2: erneut versuchen: Frist neu, Anlage-Zeit bleibt');

// ---------- P5: Freigabe auf dem Server – die Webseite zeigt sie nur
$info = fn(string $j) => file_put_contents(SV_DIR . '/konto-dienste.json', $j);
t(!kdl_server()['an'], 'P5: ohne Meldung des Servers: fehlt'); $cx = admin_kdl_extra($chef);
t(str_contains($cx, 'Freigabe auf dem Server: fehlt') && str_contains($cx, 'ghostnode konto-dienste an') && str_contains($cx, 'wartet auf Freigabe'), 'P5: Zentrale zeigt Stand und Befehl');
t(str_contains(admin_kdl_card($chef), 'Freigabe auf dem Server fehlt') && str_contains(kdl_admin($chef, 'kdl_schalter', 0, 'an'), 'erst nach der Freigabe auf dem Server'), 'P5: Schalter an ohne Freigabe: ehrlich gesagt');
foreach (['{"v":1,"an":1}', '{"v":1,"an":"true"}', '{"v":2,"an":true}', 'kaputt', '[]'] as $q) { $info($q); t(!kdl_server()['an'], 'P5: zählt nicht als erteilt: ' . $q); }
$info('{"v":1,"an":true,"grund":"","ts":1}'); t(kdl_server()['an'] && str_contains(admin_kdl_extra($chef), 'Freigabe auf dem Server: erteilt') && str_contains(admin_kdl_extra($chef), 'ghostnode konto-dienste aus'), 'P5: erteilt');
$info('{"v":1,"an":false,"grund":"rueckspielung","ts":1}'); t(str_contains(admin_kdl_extra($chef), 'andere Datenbank eingespielt'), 'P6: Zentrale nennt den Grund');
kdl_bremse_melden('voll'); [$rc] = $cli('konto-dienste.php', ['freigabe', 'aus', 'rueckspielung']); t($rc === 0 && (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action LIKE '%Freigabe auf dem Server weggenommen' AND detail LIKE '%zurückgespielt%'")->fetchColumn() === 1, 'P6: Ereignis-Log');
kdl_fehler($z1('nextcloud'), 'x'); [$rc] = $cli('konto-dienste.php', ['freigabe', 'an']); t($rc === 0 && (int)$z1('nextcloud')['erst'] === 0 && (int)kdl_frisch('kdl_bremse') === 0, 'P5: neue Freigabe: Fristen neu, Bremse-Hinweis weg');
[$rc] = $cli('konto-dienste.php', ['freigabe', 'vielleicht']); t($rc === 2, 'P5: nur an|aus');
kdl_bremse_melden('uhr'); t(str_contains(admin_kdl_extra($chef), 'die Uhr des Servers ist gesprungen') && !str_contains(admin_kdl_extra($chef), 'mehr als 10 Konten in 24 Stunden. Bitte'), 'P7: Zentrale nennt die Uhr als Grund'); set_setting('kdl_bremse', '0');

// ---------- P6: Wiederherstellung im Admin-Bereich
require_once $root . '/inc/core/backup.php'; kdl_puls(str_repeat('12', 16));
$sich = $tmp . '/sicherung.zip'; backup_create($sich, false); kdl_puls(str_repeat('34', 16));
backup_restore($sich, ['json'], false); t(kdl_puls() === str_repeat('34', 16), 'P6: ohne Datenbank eingespielt: Lebenszeichen bleibt');
backup_restore($sich, ['db'], false); t(kdl_puls() === '' && auth_owner_id() === $owner, 'P6: Datenbank eingespielt: Lebenszeichen weg → der Server nimmt die Freigabe zurück');

// ---------- P1: GhostSocials – 30 Tage oder Auftrag
require_once $root . '/inc/modules/sozapi.php';
t(!kdl_sozial_selbst(), 'P1: ohne GhostSocials keine 30-Tage-Aussage');
putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=AAAAAAAAAA-test-secret-A-0123456789abcdefghijklmnop'); putenv('GN_SOZAPI_URL=http://127.0.0.1:18999'); sozapi_cfg(true); sozapi_schema();
set_setting('mastodon_oidc_client', 'gnc_mastodon'); $db->exec('DELETE FROM konto_dienste'); $db->exec('DELETE FROM konto_dienste_sozial'); $GLOBALS['__kdl_now'] = $T3 = time(); set_setting('kdl_bedenkzeit', '24');
$mitSoz = function (string $name) use ($mk, $db): int { $u = $mk($name); $db->prepare("INSERT INTO sozapi_fp (uid, fp, ts) VALUES (?, '{}', 0)")->execute([$u]); konto_loeschen(user_load($u)); return $u; };
$meld = fn(int $u) => array_map(fn($p) => json_decode($p, true)['field'], $db->query("SELECT payload FROM sozapi_outbox WHERE payload LIKE '%\"sub\":\"" . $u . "\"%' AND payload LIKE '%\"field\"%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$jobs = fn(int $u, string $d) => count(array_filter($rows($u), fn($q) => $q['dienst'] === $d));
set_setting('kdl_an', '0'); t(kdl_sozial_selbst(), 'P1: aus → GhostSocials löscht selbst');
$s1 = $mitSoz('sara'); t(in_array('deleted', $meld($s1), true) && sozapi_user_get($s1)['deleted'] === true, 'P1: aus: gemeldet wird „gelöscht“ wie bisher'); t(kdl_sozial_frist($s1) === $T3 + 30 * 86400 && $jobs($s1, 'mastodon') === 1, 'P1: aus: Zeitpunkt gemerkt, Auftrag gesammelt'); t(str_contains(admin_kdl_extra($chef), 'GhostSocials löscht selbst um den'), 'P1: … steht auch bei „Zu entscheiden“'); kdl_admin($chef, 'kdl_vormerken', 1, (string)$s1);
$m = kdl_admin($chef, 'kdl_halt', (int)$rows($s1)[0]['id']); t(str_contains($m, 'GhostSocials löscht es selbst um den ' . date('d.m.Y', $T3 + 30 * 86400)), 'P1: Anhalten sagt, dass GhostSocials trotzdem löscht');
t(str_contains(admin_kdl_card($chef), 'löscht selbst um den ' . date('d.m.Y', $T3 + 30 * 86400)) && str_contains(admin_kdl_extra($chef), 'löscht GhostSocials jedes gemeldete Konto selbst nach 30 Tagen'), 'P1: Zentrale zeigt es');
kdl_admin($chef, 'kdl_schalter', 24, 'an');   // Gegenbeispiel: vor dem Einschalten gemeldet
t(sozapi_user_get($s1)['deleted'] === true && kdl_sozial_frist($s1) > 0 && str_contains(admin_kdl_extra($chef), '1 Konto löscht GhostSocials noch selbst'), 'P1: vor dem Einschalten Gemeldetes läuft weiter und wird angezeigt');
$m = kdl_admin($chef, 'kdl_zurueck', (int)$rows($s1)[0]['id']); t(str_contains($m, 'Ausnahme GhostSocials') && str_contains(admin_kdl_extra($chef), 'GhostSocials löscht selbst um den'), 'P1: Rücknahme verschweigt die 30 Tage nicht');
t(!kdl_sozial_selbst(), 'P1: an → keine 30-Tage-Löschung für neue Löschungen');
$s2 = $mitSoz('svenja'); $g = sozapi_user_get($s2);
t($meld($s2) !== [] && !in_array('deleted', $meld($s2), true) && $g === ['found' => false, 'deleted' => false, 'active' => false, 'banned' => false], 'P1: an: GhostSocials erfährt nur eine Sperre'); t($jobs($s2, 'mastodon') === 1, 'P1: an: gelöscht wird über den Auftrag');
t((int)$db->query('SELECT COUNT(*) FROM sozapi_fp WHERE uid = ' . $s2)->fetchColumn() === 0, 'P1: Abbild weg, der Abgleich meldet nicht noch einmal'); set_setting('sozapi_cursor', '999999999'); sozapi_reconcile(); t(!in_array('deleted', $meld($s2), true), 'P1: auch der Abgleich meldet nie „gelöscht“');
$m = kdl_admin($chef, 'kdl_zurueck', (int)$rows($s2)[0]['id']); t(str_contains($m, 'In GhostSocials bleibt es gesperrt') && !str_contains($m, 'Ausnahme') && sozapi_user_get($s2)['deleted'] === false, 'P1: an: Rücknahme wirkt auch in GhostSocials');
set_setting('kdl_an', '0'); t(sozapi_user_get($s2)['deleted'] === false, 'P1: wieder ausgeschaltet: die Sperre wird nicht nachträglich zur Löschung'); set_setting('kdl_an', '1');
$s3 = $mitSoz('selma'); kdl_ack(['done' => [(int)array_column($rows($s3), 'id', 'dienst')['mastodon']]]); t(kdl_sozial_zeile($s3) === null, 'P1: dort gelöscht: nichts mehr gemerkt');
// Konto verschwindet ohne Löschung: Sperre + Prüfung, nie von selbst gelöscht
$s4 = $mk('silke'); $db->prepare("INSERT INTO sozapi_fp (uid, fp, ts) VALUES (?, '{}', 0)")->execute([$s4]); $db->exec('DELETE FROM users WHERE id = ' . $s4); set_setting('sozapi_cursor', '999999999'); sozapi_reconcile();
t($meld($s4) === ['active'] && $rows($s4)[0]['stand'] === 'entscheiden' && $rows($s4)[0]['grund'] === 'fehlt' && str_contains(admin_kdl_extra($chef), 'ohne dass es gelöscht wurde') && kdl_pruef_zahl($chef) >= 1, 'P1/T3: Konto fehlt ohne Löschung: nur gesperrt, zur Entscheidung, sofort unter „Offene Aufgaben“');
set_setting('kdl_an', '0'); $s5 = $mk('sina'); $db->prepare("INSERT INTO sozapi_fp (uid, fp, ts) VALUES (?, '{}', 0)")->execute([$s5]); $db->exec('DELETE FROM users WHERE id = ' . $s5); set_setting('sozapi_cursor', '999999999'); sozapi_reconcile(); t($meld($s5) === ['deleted'], 'P1: aus: der Abgleich meldet wie bisher');
$GLOBALS['__kdl_now'] = $T3 + 31 * 86400; t(kdl_sozial_frist($s1) === 0 && str_contains(kdl_sozial_text($s1), 'selbst gelöscht, außer') && kdl_sozial_zahl() === 0, 'P1: nach 30 Tagen keine Ankündigung mehr'); $GLOBALS['__kdl_now'] = $T3 + 46 * 86400; kdl_frueher_erfassen(); t(kdl_sozial_zeile($s1) === null && kdl_sozial_zeile($s2) !== null, 'P1: Merker aufgeräumt, die Sperre bleibt gemerkt');

// ---------- Q2: liegen gebliebene Aufträge fallen auf
$db->exec('DELETE FROM konto_dienste'); $db->exec('DELETE FROM konto_dienste_sozial'); @unlink(SV_DIR . '/konto-dienste.json'); $GLOBALS['__kdl_now'] = $Q = time(); set_setting('kdl_an', '0'); set_setting('kdl_bedenkzeit', '24');
kdl_neu(920001, 'nextcloud'); kdl_neu(920001, 'strip'); kdl_neu(920002, 'matrix'); $qz = fn(int $u, string $d) => array_column($rows($u), null, 'dienst')[$d];
$GLOBALS['__kdl_now'] = $Q + 15 * 86400 - 60; t(kdl_pruef_zahl($chef) === 0 && !str_contains(admin_kdl_card($chef), 'noch nie ausgeführt'), 'Q2: 14 Tage nach der Bedenkzeit: noch im Rahmen');
$GLOBALS['__kdl_now'] = $Q + 21 * 86400 + 60; $ck = admin_kdl_card($chef);
t(kdl_pruef_zahl($chef) === 3 && kdl_pruef_zahl($verw) === 2, 'Q2: danach unter „Offene Aufgaben“, auch bei „aus“; interner Dienst nur für Berechtigte');
t(str_contains($ck, 'seit 20 Tagen fällig, noch nie ausgeführt') && str_contains($ck, '3 Aufträge liegen'), 'Q2: Karte nennt Alter und Zahl');
kdl_wartet($qz(920002, 'matrix'), 'läuft'); t(kdl_pruef_zahl($chef) === 2, 'Q2: einmal ausgeführt → nicht mehr überfällig'); kdl_fristen_neu(); kdl_admin($chef, 'kdl_retry', (int)$qz(920002, 'matrix')['id']); t(kdl_pruef_zahl($chef) === 2, 'Q2: … auch nicht nach Pause oder „erneut versuchen“');
kdl_admin($chef, 'kdl_halt', (int)$qz(920001, 'nextcloud')['id']); t(kdl_pruef_zahl($chef) === 2, 'Q2: angehaltene Aufträge fallen genauso auf');

// ---------- Probelauf: Webseiten-Seite
$db->exec('DELETE FROM konto_dienste'); $GLOBALS['__kdl_now'] = $Q = time(); set_setting('kdl_an', '1'); foreach ([930001, 930002, 930003, 930005] as $u) kdl_neu($u, 'nextcloud', '', 'loeschung', $u === 930005 ? $Q + 7200 : 1); $db->exec('UPDATE konto_dienste SET halt = 1 WHERE uid = 930003');
t(array_column(kdl_export([930001]), 'sub') === ['930001'] && count(kdl_export()) === 2, 'Probelauf: Liste nur mit diesen Konten');
t(array_filter($db->query('SELECT erst, lief, next_try FROM konto_dienste')->fetchAll(PDO::FETCH_NUM), 'array_filter') === [], 'Probelauf: andere Aufträge unverändert, keine Frist verbraucht');
for ($i = 0; $i < 25; $i++) kdl_neu(931000 + $i, 'nextcloud', '', 'loeschung', 1); $db->exec('UPDATE konto_dienste SET next_try = 5 WHERE uid = 930001'); t(array_column(kdl_export([930001]), 'sub') === ['930001'], 'Probelauf: auch hinter einer langen Warteliste');
$np = kdl_nur_pruefen([930001, $owner, 939999, 930003, 930005]); t(array_map(fn($q) => $q[0], $np) === [930001 => 'ok', $owner => 'besteht', 939999 => 'unbekannt', 930003 => 'angehalten', 930005 => 'ok'], 'Probelauf: unbekannte, bestehende und angehaltene Konten werden genannt');
foreach (['', '0', '1,2,3,4,5,6', '1;2', '1,', "1\n", '-1', '1 2'] as $q) t($nein(fn() => kdl_nur_lesen($q)), 'Probelauf: ungültige Liste abgelehnt: ' . json_encode($q)); t(kdl_nur_lesen('7,8,7') === [7, 8], 'Probelauf: doppelte Nummer zählt einmal');
[$rc, $o] = $cli('konto-dienste.php', ['export', '930002']); t($rc === 0 && array_column(json_decode($o, true)['jobs'], 'sub') === ['930002'], 'Probelauf: Kommandozeile'); [$rc, $o] = $cli('konto-dienste.php', ['export', '']); t($rc === 1 && $o === '', 'Probelauf: leere Liste heißt nie „alle“'); [$rc, $o] = $cli('konto-dienste.php', ['nur', '930001,939999']); t($rc === 0 && preg_match('/^930001\tok\t[^\t\n]+\t1\n939999\tunbekannt\t[^\t\n]+\t0\n$/D', $o) === 1, 'Probelauf: Stand für die Konsole, R4: mit Ende der Bedenkzeit'); t($np[930005][2] === $Q + 7200, 'R4: Ende der Bedenkzeit je Konto');
[$rc, $o] = $cli('konto-dienste.php', ['status']); t($rc === 0 && json_decode($o, true)['faellig'] === 27, 'R1: Zahl der fälligen Aufträge ohne angehaltene und ohne laufende Bedenkzeit');
$info('{"v":1,"an":true,"grund":"","nur":[930001,930002],"bis":' . ($Q + 100) . ',"ts":1}'); $cx = admin_kdl_extra($chef);
t(str_contains($cx, 'Probelauf für Konto #930001, #930002 bis') && str_contains(admin_kdl_card($chef), 'nur die Konten #930001, #930002') && !kdl_automatisch() && kdl_server()['an'], 'Probelauf: Zentrale zeigt die Konten; Mitgliedern wird kein „automatisch“ versprochen');
$GLOBALS['__kdl_now'] = $Q + 101; t(!kdl_server()['an'] && str_contains(admin_kdl_extra($chef), 'Probelauf ist nach 24 Stunden beendet'), 'Probelauf: nach Ablauf zeigt die Zentrale „fehlt“'); $GLOBALS['__kdl_now'] = $Q;
$info('{"v":1,"an":false,"grund":"pause","nur":[],"bis":0,"ts":1}'); t(str_contains(admin_kdl_extra($chef), 'länger als 3 Stunden nicht nachgesehen'), 'Q1: Zentrale nennt den Grund'); $cli('konto-dienste.php', ['freigabe', 'aus', 'pause']); t((int)$db->query("SELECT COUNT(*) FROM event_log WHERE detail LIKE '%3 Stunden nicht nachgesehen%'")->fetchColumn() === 1, 'Q1: Ereignis-Log');
$info('{"v":1,"an":true,"grund":"","nur":[],"bis":0,"ts":1}'); t(kdl_automatisch(), 'volle Freigabe: automatisch');

// ---------- Q5: GhostSocials – nichts bleibt unbemerkt gesperrt
$db->exec('DELETE FROM konto_dienste'); $db->exec('DELETE FROM konto_dienste_sozial'); set_setting('kdl_an', '1');
$x1 = $mitSoz('xenia'); $db->exec("UPDATE konto_dienste SET stand = 'pruefen' WHERE dienst = 'mastodon' AND uid = " . $x1); t(str_contains(admin_kdl_extra($chef), '1 Konto ist dort nur gesperrt'), 'Q5: Karte nennt die Zahl');
kdl_admin($chef, 'kdl_done', (int)array_column($rows($x1), 'id', 'dienst')['mastodon']); t(kdl_sozial_zeile($x1) === null && kdl_sozial_gesperrt() === 0 && !str_contains(admin_kdl_extra($chef), 'Konto ist dort'), 'Q5: von Hand erledigt → Merker weg');
kdl_admin($chef, 'kdl_schalter', 24, 'aus'); $x2 = $mitSoz('xaver'); $db->exec("UPDATE konto_dienste SET stand = 'pruefen' WHERE dienst = 'mastodon' AND uid = " . $x2); kdl_admin($chef, 'kdl_done', (int)array_column($rows($x2), 'id', 'dienst')['mastodon']); t(kdl_sozial_frist($x2) > 0, 'Q5: „gelöscht“ bleibt vermerkt – dort läuft die Frist weiter'); set_setting('kdl_an', '1');
$x3 = $mk('xandra'); $db->exec('DELETE FROM users WHERE id = ' . $x3); $letzt = $mk('ylva');   // vor Migration 43 gelöscht, nichts vermerkt
set_setting('kdl_an', '0'); $g = sozapi_user_get($x3); t($g['deleted'] === true && $rows($x3) === [], 'Q5: aus: Antwort wie bisher, kein Eintrag'); set_setting('kdl_an', '1');
$g = sozapi_user_get($x3); t($g['deleted'] === false && $dienste($x3) === ['alle'] && $rows($x3)[0]['stand'] === 'frueher' && kdl_sozial_gesperrt() === 1, 'Q5: an: nur gesperrt → Eintrag zur Entscheidung'); sozapi_user_get($x3); t(count($rows($x3)) === 1 && kdl_export() === [], 'Q5: nichts doppelt, nichts von selbst');
t(str_contains(admin_kdl_extra($chef), 'in GhostSocials gesperrt, vor der Umstellung gelöscht'), 'Q5: Zentrale nennt den Grund'); kdl_admin($chef, 'kdl_alt', (int)$rows($x3)[0]['id']); t($jobs($x3, 'mastodon') === 1, 'Q5: „jetzt löschen“ legt den Auftrag an');
sozapi_user_get($letzt + 5000); t($rows($letzt + 5000) === [], 'Q5: nie vergebene Nummer: kein Eintrag'); sozapi_user_get($letzt); t($rows($letzt) === [], 'Q5: bestehendes Konto: kein Eintrag');
$x4 = $mitSoz('yann'); $db->exec('DELETE FROM konto_dienste WHERE uid = ' . $x4); $db->exec('DELETE FROM konto_dienste_sozial WHERE uid = ' . $x4); sozapi_user_get($x4); t($rows($x4) === [], 'Q5: nach der Einführung gelöscht und fertig: kein neuer Eintrag');
$db->exec('DELETE FROM konto_dienste_sozial WHERE uid = ' . $x4); t(str_contains(kdl_sozial_text($x4), 'keine Meldung vermerkt'), 'Q5: ohne Vermerk ehrlich gesagt');

// ---------- E: Es zählt der Schalter beim Löschen des Kontos
$db->exec('DELETE FROM konto_dienste'); $db->exec('DELETE FROM konto_dienste_frei'); $db->exec('DELETE FROM konto_dienste_sozial'); $GLOBALS['__kdl_now'] = $E0 = time(); set_setting('kdl_an', '0'); set_setting('kdl_bedenkzeit', '24'); $info('{"v":1,"an":true,"grund":"","nur":[],"bis":0,"ts":1}');
$subs = fn() => array_values(array_unique(array_map('intval', array_column(kdl_export(), 'sub')))); $weg = function (string $n) use ($mk): int { $u = $mk($n); konto_loeschen(user_load($u)); return $u; };
$e1 = $weg('erwin'); $e2 = $weg('elsa'); $e3 = $mk('enno'); $postfach($e3, 'enno@gn.example'); konto_loeschen(user_load($e3));
t(array_unique(array_column($rows($e1), 'stand')) === ['entscheiden'] && !kdl_frei_da($e1), 'E: bei „aus“ gelöscht → zu entscheiden');
kdl_admin($chef, 'kdl_schalter', 24, 'an'); [$rc] = $cli('konto-dienste.php', ['freigabe', 'an']); $GLOBALS['__kdl_now'] = $E0 + 60 * 86400;
t(kdl_automatisch() && $subs() === [] && kdl_faellig_zahl() === 0 && !kdl_darf((int)$rows($e1)[0]['id']), 'E: danach „an“ und für alle freigegeben, 60 Tage später: bleibt liegen'); t(kdl_mail_auftrag((int)array_column($rows($e3), 'id', 'dienst')['mailcow'], $api)[0] === 1 && isset($BOX['enno@gn.example']), 'E: auch das Postfach');
[$rc, $o] = $cli('konto-dienste.php', ['status']); t(json_decode($o, true)['entscheiden'] === 3 && json_decode($o, true)['faellig'] === 0, 'E: die Konsole bekommt die Zahl getrennt');
$cx = admin_kdl_extra($chef); t(str_contains($cx, 'Zu entscheiden') && str_contains($cx, 'value="' . $e1 . '"') && str_contains($cx, 'Ausgewählte zur Löschung vormerken') && str_contains($cx, 'data-confirm-anzahl="kdl_uids[]"') && str_contains($cx, 'wartet seit 59 Tagen') && kdl_pruef_zahl($chef) === 3, 'E: Zentrale zeigt sie zur Auswahl, mit Alter und unter „Offene Aufgaben“');
t(!str_contains(admin_kdl_extra($verw), 'Zu entscheiden') && kdl_pruef_zahl($verw) === 0 && $nein(fn() => kdl_admin($verw, 'kdl_vormerken', 1, (string)$e1)) && $nein(fn() => kdl_admin(['preview' => 1] + $chef, 'kdl_vormerken', 1, (string)$e1)), 'E: nur Besitzerin/RootAdmin, nicht in „Ansicht als Rolle“');
foreach ([[0, (string)$e1], [1, $e1 . ',' . $e2], [2, (string)$e1], [1, ''], [1, '0'], [1, $e1 . ' OR 1'], [1, '999999'], [1, (string)$owner]] as [$zahl, $w]) t($nein(fn() => kdl_admin($chef, 'kdl_vormerken', $zahl, $w)) && kdl_entscheiden_zahl() === 3, 'E: abgelehnt: ' . $zahl . ' / ' . json_encode($w));
foreach (['kdl_halt', 'kdl_weiter', 'kdl_zurueck', 'kdl_retry', 'kdl_done'] as $act) t($nein(fn() => kdl_admin($chef, $act, (int)$rows($e1)[0]['id'])), 'E: ' . $act . ' geht an der Entscheidung nicht vorbei');
t(kdl_nur_pruefen([$e1])[$e1][0] === 'entscheiden', 'E: Probelauf nennt sie als nicht entschieden');
$E1 = kdl_now(); $m = kdl_admin($chef, 'kdl_vormerken', 2, $e1 . ',' . $e3); t(str_contains($m, '2 Konten') && kdl_entscheiden_zahl() === 1 && (int)$rows($e1)[0]['ab'] === $E1 + 86400 && $subs() === [], 'E: Ausgewählte vorgemerkt, Bedenkzeit beginnt neu');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Dienste-Löschung vorgemerkt'")->fetchColumn() + (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'Dienste-Löschung vorgemerkt'")->fetchColumn() >= 1, 'E: im Protokoll');
$GLOBALS['__kdl_now'] = $E1 + 86400 - 60; t($subs() === [], 'E: Bedenkzeit läuft'); $GLOBALS['__kdl_now'] = $E1 + 86400 + 60; t($subs() === [$e1, $e3], 'E: danach laufen genau die vorgemerkten'); t(kdl_mail_lauf($api) === 1 && !isset($BOX['enno@gn.example']), 'E: … mit Postfach');
// Umschalten während der Bedenkzeit
$db->exec('DELETE FROM konto_dienste'); $GLOBALS['__kdl_now'] = $E0; set_setting('kdl_an', '1'); $f1 = $weg('frieda'); $GLOBALS['__kdl_now'] = $E0 + 3600; kdl_admin($chef, 'kdl_schalter', 24, 'aus'); $f2 = $weg('falk'); $GLOBALS['__kdl_now'] = $E0 + 7200; kdl_admin($chef, 'kdl_schalter', 24, 'an'); $f3 = $weg('finn');
$GLOBALS['__kdl_now'] = $E0 + 3 * 86400; t($subs() === [$f1, $f3], 'E: an → aus → an in der Bedenkzeit: nur bei „an“ gelöschte Konten laufen');
kdl_admin($chef, 'kdl_schalter', 24, 'aus'); t($subs() === [] && $rows($f1)[0]['stand'] === 'offen', 'E: „aus“ hält alle an, ohne sie umzuwidmen');
$db->exec('DELETE FROM konto_dienste WHERE uid = ' . $f1 . " AND dienst <> 'strip'"); $f1z = $db->query('SELECT * FROM users WHERE id = ' . $owner)->fetch(PDO::FETCH_ASSOC); kdl_anlegen($f1); t(!in_array('entscheiden', array_column($rows($f1), 'stand'), true), 'E: unfertiger Schritt wird mit der ersten Entscheidung fortgesetzt');
$g1 = $mk('gustl'); set_setting('kdl_an', '0'); kdl_neu($g1, 'strip', '', 'loeschung', null, 'entscheiden'); set_setting('kdl_an', '1'); kdl_anlegen($g1); t(array_unique(array_column($rows($g1), 'stand')) === ['entscheiden'], 'E: … auch umgekehrt'); $db->exec('DELETE FROM konto_dienste WHERE uid = ' . $g1);
// Rückspielung: der Vermerk fehlt in der älteren Datenbank
$h1 = $mk('hedwig'); $hz = $db->query('SELECT * FROM users WHERE id = ' . $h1)->fetch(PDO::FETCH_ASSOC); set_setting('kdl_an', '0'); kl_protokoll_schreiben($h1, (string)$hz['created_at'], time() - 3600 > strtotime((string)$hz['created_at']) - 86400 ? time() - 3600 : time()); set_setting('kdl_seit', (string)(time() - 86400));
set_setting('kdl_an', '1'); konto_loeschen(user_load($h1)); t(array_unique(array_column($rows($h1), 'stand')) === ['entscheiden'] && $rows($h1)[0]['grund'] === 'rueckspielung', 'E: wieder aufgetauchtes Konto ohne Vermerk: zu entscheiden, auch bei „an“');
$db->exec('DELETE FROM konto_dienste WHERE uid = ' . $f3); $db->exec('DELETE FROM konto_dienste_frei WHERE uid = ' . $f3); kdl_nachlegen([$f3]); t(array_unique(array_column($rows($f3), 'stand')) === ['entscheiden'], 'E: Nachlegen ohne Vermerk: zu entscheiden');
kdl_frueher_erfassen(); t(kdl_frei_da($f1), 'E: Vermerk bleibt, solange das Lösch-Protokoll das Konto kennt'); foreach (glob(kl_protokoll_dir() . '/' . $f1 . '-*') as $q) unlink($q); kdl_frueher_erfassen(); t(!kdl_frei_da($f1), 'E: … danach weg');
// GhostSocials: Meldung nach dem Stand beim Löschen
$db->exec('DELETE FROM konto_dienste_sozial'); t(sozapi_user_get($f2)['deleted'] === true, 'E: bei „aus“ gelöscht, jetzt „an“, noch nichts vermerkt → „gelöscht“ wie zugesagt'); kdl_frei_merken(940001); set_setting('kdl_an', '0'); t(sozapi_user_get(940001)['deleted'] === false, 'E: bei „an“ gelöscht, jetzt „aus“ → nur gesperrt');

// ---------- T1: Protokoll beim Vormerken
$db->exec('DELETE FROM konto_dienste'); $db->exec('DELETE FROM konto_dienste_frei'); $vor = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM admin_audit')->fetchColumn(); $audit = function () use ($db, &$vor): array { return $db->query("SELECT detail FROM admin_audit WHERE action = 'Dienste-Löschung vorgemerkt' AND id > " . $vor . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN); };
kdl_neu(950001, 'matrix', '', 'loeschung', 1, 'entscheiden'); $m = kdl_admin($chef, 'kdl_vormerken', 3, '950001,999999,' . $owner); $d = $audit(); t(str_starts_with($m, '1 Konto ') && count($d) === 1 && str_contains($d[0], '#950001') && !str_contains($d[0], '999999') && !str_contains($d[0], '#' . $owner), 'T1: nur wirklich vorgemerkte Nummern im Protokoll: ' . ($d[0] ?? ''));
$viele = range(2147480001, 2147480105); foreach ($viele as $u) kdl_neu($u, 'matrix', '', 'loeschung', 1, 'entscheiden'); $vor = (int)$db->query('SELECT MAX(id) FROM admin_audit')->fetchColumn(); kdl_admin($chef, 'kdl_vormerken', 105, implode(',', $viele)); $d = $audit();
preg_match_all('/#(\d+)/', implode(' ', $d), $mm); t(count($d) > 1 && array_map('intval', $mm[1]) === $viele && max(array_map('mb_strlen', $d)) < 300 && !array_filter($d, fn($x) => !str_contains($x, 'Bedenkzeit 24 h')), 'T1: 105 Konten: mehrere Einträge unter 300 Zeichen, jede Nummer genau einmal und vollständig');
$viele = range(3001, 3095); foreach ($viele as $u) kdl_neu($u, 'matrix', '', 'loeschung', 1, 'entscheiden'); $vor = (int)$db->query('SELECT MAX(id) FROM admin_audit')->fetchColumn(); kdl_admin($chef, 'kdl_vormerken', 95, implode(',', $viele)); $d = $audit(); preg_match_all('/#(\d+)/', implode(' ', $d), $mm); t(array_map('intval', $mm[1]) === $viele && max(array_map(fn($x) => substr_count($x, '#'), $d)) <= 40, 'T1: höchstens 40 je Eintrag');

// ---------- T2: Lösch-Protokoll nicht schreibbar
$db->exec('DELETE FROM konto_dienste'); set_setting('kdl_an', '1'); $pd = kl_protokoll_dir(); $kaputt = function (bool $an) use ($pd): void { if ($an) { rename($pd, $pd . '.weg'); touch($pd); } else { unlink($pd); rename($pd . '.weg', $pd); } };
$zeile = fn(int $u) => $db->query('SELECT * FROM users WHERE id = ' . $u)->fetch(PDO::FETCH_ASSOC); $q1 = $mk('quinta'); $qe = ['uid' => $q1, 'zeit' => time() - 60, 'seit' => (string)$zeile($q1)['created_at']];
$kaputt(true); $r = kl_nachloeschen(false, [$qe]); t($r['offen'] === [$q1] && $r['geloescht'] === [] && user_load($q1) !== null && $rows($q1) === [], 'T2: nicht schreibbar → noch offen, nicht gelöscht, kein Auftrag');
$q2 = $weg('quintus'); $kaputt(false); t(user_load($q2) === null && array_unique(array_column($rows($q2), 'stand')) === ['entscheiden'] && !kdl_frei_da($q2), 'T2: eigene Löschung läuft weiter, die Dienste nur nach Entscheidung');
$r = kl_nachloeschen(false, [$qe]); t($r['geloescht'] === [$q1] && user_load($q1) === null && array_unique(array_column($rows($q1), 'grund')) === ['rueckspielung'] && array_unique(array_column($rows($q1), 'stand')) === ['entscheiden'], 'T2: wieder schreibbar → gelöscht, Dienste zu entscheiden');

// ---------- T3: nur der laufende Auftrag zählt
$r1 = $mk('ralf'); kdl_neu($r1, 'mastodon'); $db->exec("UPDATE konto_dienste SET stand = 'pruefen' WHERE uid = " . $r1); kdl_neu($r1, 'nextcloud'); kdl_frei_merken($r1); set_setting('kdl_an', '0'); konto_loeschen(user_load($r1)); set_setting('kdl_an', '1');
t(array_unique(array_column($rows($r1), 'stand')) === ['entscheiden'] && !kdl_frei_da($r1), 'T3: alte Zeilen und alter Vermerk der Nummer: bei „aus“ gelöscht bleibt zu entscheiden');
$r2 = $mk('rosa'); set_setting('kdl_an', '0'); $ru = user_load($r2); set_setting('konto_loeschung_' . $r2, json_encode(['uid' => $r2, 'seit' => (string)$ru['created_at'], 'zeit' => time(), 'beginn' => time(), 'kdl_an' => false, 'offen' => ['dienste']])); set_setting('kdl_an', '1'); konto_loeschen($ru);
t(array_unique(array_column($rows($r2), 'stand')) === ['entscheiden'], 'T3: abgebrochen bei „aus“, nachgeholt bei „an“: der Schalter beim Löschen gilt');
$r3 = $mk('rita'); $ru = user_load($r3); set_setting('konto_loeschung_' . $r3, json_encode(['uid' => $r3, 'seit' => (string)$ru['created_at'], 'zeit' => time(), 'beginn' => time(), 'kdl_an' => true, 'offen' => ['dienste']])); set_setting('kdl_an', '0'); konto_loeschen($ru); set_setting('kdl_an', '1');
t(array_unique(array_column($rows($r3), 'stand')) === ['offen'] && kdl_frei_da($r3), 'T3: … und umgekehrt');
$db->exec('DELETE FROM konto_dienste WHERE uid = ' . $r1); $db->exec('DELETE FROM konto_dienste_sozial WHERE uid = ' . $r1); kdl_sozial_feld($r1, true); t($rows($r1)[0]['stand'] === 'entscheiden', 'T3: Auftrag aus der GhostSocials-Meldung ohne Vermerk: zu entscheiden');
$db->exec('DELETE FROM konto_dienste WHERE uid = ' . $r3); $db->exec('DELETE FROM konto_dienste_sozial WHERE uid = ' . $r3); kdl_sozial_feld($r3, true); t($rows($r3)[0]['stand'] === 'offen', 'T3: … mit Vermerk: offen');

// ---------- Texte für Mitglieder: gerendert in jedem Zustand (R3 + Zusage „innerhalb eines Monats“)
$gast = $mk('leser'); $seite = function (string $datei) use ($code, $root, $gast): string {   // echte Seite als angemeldetes Mitglied
    $c = str_replace('$argv = array_merge(["x"], ARGS); require FILE;', '$_SERVER = ["REMOTE_ADDR" => "127.0.0.9", "REQUEST_METHOD" => "GET", "HTTP_HOST" => "localhost", "REQUEST_URI" => "/' . $datei . '", "SCRIPT_NAME" => "/' . $datei . '"] + $_SERVER; $_GET = ["tab" => "privacy"]; ini_set("session.save_path", ' . var_export($GLOBALS['tmp'], true) . '); ob_start(); chdir(' . var_export($root, true) . '); require "inc/core/pages.php"; auth_start_session(user_load(' . $gast . ')); require ' . var_export($root . '/' . $datei, true) . ';', $code);
    $p = proc_open([PHP_BINARY, '-r', $c], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $io); $o = (string)stream_get_contents($io[1]); proc_close($p); return $o;
};
$AN = 'GhostSocials sperrt dein Konto dort. Gelöscht wird es, sobald das Team die Löschung freigibt. Auch in den anderen Diensten';
$MAIN = 'GhostSocials löscht dein Konto dort nach 30 Tagen. In den anderen Diensten (z. B. GhostPictures, GhostChat, GhostCloud, GhostMail) wird es nur stillgelegt – die Daten dort löscht das Team auf Anfrage.';   // wörtlich wie vor dieser Erweiterung
$R3 = 'löscht es selbst nach 30 Tagen, ohne weitere Freigabe. Diese Löschung lässt sich über die Bedenkzeit nicht stoppen.';
$voll = '{"v":1,"an":true,"grund":"","nur":[],"bis":0,"ts":1}'; $probe = '{"v":1,"an":true,"grund":"","nur":[5],"bis":' . (time() + 3600) . ',"ts":1}'; $fehlt = '{"v":1,"an":false,"grund":"","nur":[],"bis":0,"ts":1}';
set_setting('kdl_bedenkzeit', '24');
foreach ([['aus, Server frei', '0', $voll, false], ['aus, Server nicht frei', '0', $fehlt, false], ['an, Freigabe fehlt', '1', $fehlt, false], ['an, Probelauf', '1', $probe, false], ['an, für alle frei', '1', $voll, true]] as [$name, $an, $j, $alle]) {
    set_setting('kdl_an', $an); $info($j);
    foreach (['me.php' => 'Benutzername zur Bestätigung', 'datenschutz.php' => 'Namen gelöschter Konten'] as $datei => $anker) {
        $hs = $seite($datei); t(str_contains($hs, $anker) && !str_contains($hs, 'Fatal error'), $datei . ' (' . $name . '): Seite da');
        t(str_contains($hs, 'innerhalb eines Monats') === $alle, $datei . ' (' . $name . '): Monats-Zusage nur, wenn es für alle läuft'); t(str_contains($hs, $MAIN) === ($an === '0') && str_contains($hs, $AN) === ($an === '1' && !$alle), $datei . ' (' . $name . '): bei „aus“ die bisherige Aussage, bei „an“ ohne volle Freigabe der eigene Satz');
        t(str_contains($hs, 'Das Team entscheidet darüber, von selbst passiert dort nichts.') === ($an === '0'), $datei . ' (' . $name . '): kein Automatismus bei „aus“');
        t(str_contains($hs, $R3) === ($an === '0'), $datei . ' (' . $name . '): R3 nur bei ausgeschaltetem Schalter');
        if ($datei === 'datenschutz.php') t(str_contains($hs, 'wird das Postfach samt Mails gelöscht') === $alle && str_contains($hs, 'wird das Postfach abgeschaltet, nicht automatisch gelöscht') === !$alle && str_contains($hs, 'also deletes your accounts') === $alle, 'Tabelle und englischer Teil (' . $name . ') passen dazu');
    }
}

echo "\n" . ($n - $fails) . " von $n in Ordnung\n"; exit($fails ? 1 : 0);
