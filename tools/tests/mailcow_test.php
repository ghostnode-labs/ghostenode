<?php
/**
 * Tests für „Mailcow statt eigenem Mail-Stack“ (inc/modules/mailcow.php, tools/mailcow.php, inc/admin/mailcow_card.php, reservierte
 * Benutzernamen in inc/core/auth.php, Recht mail.admin, Dienst-App „mailcow“ in inc/modules/oidc.php):
 * Migration 9, Schalter aus mailcow.env, Soll-Stand aus den Konten (Rechte → an, ohne Recht → nur Empfang, Bann → gesperrt, nie löschen),
 * Abgleich über die API (anlegen, idempotent, sperren, umbenennen, Aliasse nur mit eigenem Kennzeichen, Admin-Postfach + Gruppe für
 * mail.admin, no-reply mit automatischer Antwort, Fehler halten nichts auf, keine Geheimnisse in Meldungen), Übersicht per IMAP
 * (Master-Anmeldung, holen, doppelte, zu große, zurückspiegeln), Senden per SMTP, OIDC (email = Postfach nur für die App „mailcow“), Karte.
 * Nur Attrappen: Mailcow-API, IMAP und SMTP sind kleine Nachbauten im Speicher – kein Docker, kein Netz, keine echten Konten.
 *   php tools/tests/mailcow_test.php                 (SQLite)
 *   php my.php tools/tests/mailcow_test.php          (gleiche Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('INBOX_SUPERUSERS_FILE', $tmp . '/superusers');
define('MCOW_ENV_FILE', $tmp . '/mailcow.env');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/postfach.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/core/accounts.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/modules/mailcow.php';
require __DIR__ . '/../../inc/admin/mailcow_card.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$root = dirname(__DIR__, 2);
$now = time();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };

// ---------- Migration 9, Recht, reservierte Namen ----------
t(!array_diff(['user_id', 'address', 'state', 'created', 'updated'], db_columns($db, 'mailcow_box')) && !array_diff(['user_id', 'uidvalidity', 'last_uid', 'checked', 'fails', 'err'], db_columns($db, 'mailcow_imap'))
    && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 9, 'Migration 9: mailcow_box, mailcow_imap (' . $engine . ')');
t(isset(PERMISSIONS['mail.admin']) && isset(OIDC_SERVICE_APPS['mailcow']) && OIDC_SERVICE_APPS['mailcow'][2] === 'mail.webmail|mail.send', 'Recht mail.admin + Dienst-App „mailcow“ (mail.webmail oder mail.send)');
$PW = 'Test-Passwort-123!';
$resOk = true;
foreach (['admin', 'contact', 'mail', 'postmaster', 'abuse', 'no-reply', 'noreply', 'hostmaster', 'webmaster', 'root', 'security', 'Admin', 'NO-REPLY', ' Root '] as $r) $resOk = $resOk && auth_username_reserved($r);
t($resOk && !auth_username_reserved('administrator') && !auth_username_reserved('anna') && !auth_username_reserved('mailer'), 'reservierte Benutzernamen (Groß/klein egal), ähnliche Namen bleiben frei');
t(strpos(auth_validate('admin', $PW, $PW), 'reserviert') !== false && strpos(auth_validate('No-Reply', $PW, $PW), 'reserviert') !== false && auth_validate('anna_neu', $PW, $PW) === '', 'auth_validate: reservierte Namen abgelehnt, andere erlaubt');
$free = acc_free_username('admin');
t($free !== 'admin' && !auth_username_reserved($free) && acc_free_username('contact') !== 'contact', 'acc_free_username (Discord-Anmeldung): weicht reservierten Namen aus (' . $free . ')');
t(!array_diff(['contact', 'mail', 'admin', 'no-reply', 'noreply', 'postmaster', 'abuse', 'dmarc'], MAIL_RESERVED) && inbox_username_local('contact') === '' && inbox_username_local('Mail') === '', 'MAIL_RESERVED: contact/mail/dmarc sind nie die Adresse eines Kontos');
$adm = (string)file_get_contents($root . '/admin.php');
t(substr_count($adm, 'auth_username_reserved(') >= 1, 'admin.php: Benutzer anlegen/umbenennen prüft reservierte Namen');

// ---------- Konten ----------
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MC' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rNone = $mkrole([]); $rSend = $mkrole(['mail.send']); $rWeb = $mkrole(['mail.webmail']); $rAdm = $mkrole(['mail.webmail', 'mail.admin']);
$sfx = bin2hex(random_bytes(2));
$UA = auth_create('anna' . $sfx, $PW, $rAdm, 'Anna <Ä> & "Test"');
$UB = auth_create('bert' . $sfx, $PW, $rNone, 'Bert');
$UC = auth_create('cora' . $sfx, $PW, $rWeb, 'Cora');
$UD = auth_create('dirk' . $sfx, $PW, $rSend, 'Dirk');
$UE = auth_create('Ünal' . $sfx, $PW, $rWeb, 'Ünal');           // Name taugt nicht als Adresse → u<ID>@post…
$UX = auth_create('admin', $PW, $rWeb, 'Altes Konto „admin“');   // bestehendes Konto mit reserviertem Namen (direkt angelegt)
$la = 'anna' . $sfx . '@example.org'; $lb = 'bert' . $sfx . '@example.org'; $lc = 'cora' . $sfx . '@example.org'; $ld = 'dirk' . $sfx . '@example.org';
set_setting('inbox_domain', 'post.example.org');
file_put_contents(INBOX_SUPERUSERS_FILE, "# leer\n");

// ---------- Schalter ----------
t(!mcow_installed() && !mcow_active() && mail_default_transport() === 'mail_transport_sendmail', 'ohne mailcow.env: nicht eingerichtet, alter Stack (sendmail)');
t(mcow_sync(fn() => [500, ''])['skipped'] !== '' && mcow_card_html(user_load($UA)) === '' && mcow_pull($UA) === 0, 'ohne Mailcow: Abgleich übersprungen, keine Karte, kein Holen');
$KEY = 'k-' . bin2hex(random_bytes(16)); $MPW = bin2hex(random_bytes(20)); $NPW = bin2hex(random_bytes(20));
$envw = function (array $over = []) use ($KEY, $MPW, $NPW) {
    $v = $over + ['MCOW_API_URL' => 'http://127.0.0.1:18097', 'MCOW_API_KEY' => $KEY, 'MCOW_HOST' => 'mail.example.org', 'MCOW_LIVE' => '0', 'MCOW_IMAP' => '127.0.0.1:10993', 'MCOW_SMTP' => '127.0.0.1:10587',
        'MCOW_MASTER_USER' => 'gnmaster01', 'MCOW_MASTER_PASS' => $MPW, 'MCOW_NOREPLY_PASS' => $NPW];
    $s = "# Test\n"; foreach ($v as $k => $x) $s .= $k . "='" . $x . "'\n";
    file_put_contents(MCOW_ENV_FILE, $s . "FREMD='x'\nMCOW_BOESE='\$(touch /tmp/x)'\n"); mcow_env(true);
};
$envw(['MCOW_API_URL' => 'http://evil.example:80', 'MCOW_HOST' => 'Mail.Example.org;rm']);
t(!mcow_installed() && !isset(mcow_env()['FREMD']) && !isset(mcow_env()['MCOW_BOESE']), 'mailcow.env: nur bekannte Namen, API nur auf 127.0.0.1, ungültige Werte werden verworfen');
$envw();
t(mcow_installed() && !mcow_active(), 'eingerichtet, aber noch nicht umgeschaltet (MCOW_LIVE=0) → Postfach bleibt beim alten Stack');
t(mcow_sync(fn() => [500, ''])['skipped'] !== '', 'ohne Mail-Domain: Abgleich übersprungen');
set_setting('mail_domain', 'example.org');

// ---------- Soll-Stand ----------
t(mcow_box_state(user_load($UA)) === 1 && mcow_box_state(user_load($UD)) === 1 && mcow_box_state(user_load($UB)) === 2 && mcow_box_state(null) === 0, 'Stand: mail.webmail/mail.send → an, ohne Recht → nur Empfang');
$d = mcow_desired($now);
$ue = 'u' . $UE . '@post.example.org'; $ux = 'u' . $UX . '@post.example.org';
t($d['domains'] === ['example.org', 'post.example.org'] && ($d['boxes'][$la]['state'] ?? 0) === 1 && ($d['boxes'][$lb]['state'] ?? 0) === 2 && isset($d['boxes'][$ue]) && isset($d['boxes'][$ux]) && !isset($d['boxes']['admin@example.org']),
    'Soll: Postfach je Konto; ungeeigneter und reservierter Name („admin“) bekommen u<ID>@post…, nie admin@');
t($d['shared'] === 'contact@example.org' && ($d['aliases']['admin@example.org'] ?? '') === 'contact@example.org' && ($d['aliases']['abuse@example.org'] ?? '') === 'contact@example.org'
    && ($d['aliases']['dmarc@example.org'] ?? '') === 'contact@example.org' && ($d['aliases']['postmaster@post.example.org'] ?? '') === 'contact@example.org'
    && $d['noreply'] === 'no-reply@example.org' && ($d['aliases']['noreply@example.org'] ?? '') === 'no-reply@example.org', 'Soll: Admin-Postfach contact@ mit admin@/mail@/postmaster@/abuse@/dmarc@, no-reply@ mit noreply@');
t($d['members'] === [$la] && ($d['aliases']['u' . $UA . '@post.example.org'] ?? '') === $la && !isset($d['aliases'][$ue]), 'Soll: Gruppe = Konten mit mail.admin; u<ID>@post… ist Alias der Hauptadresse');
set_setting('mailcow_scope', 'rechte');
t(mcow_box_state(user_load($UB)) === -1 && !isset(mcow_desired($now)['boxes'][$lb]), 'Einstellung mailcow_scope=rechte: ohne Recht gar kein Postfach');
set_setting('mailcow_scope', 'alle');
$ex = mcow_export($now);
t(in_array('D example.org', $ex, true) && in_array("M $la $UA 1", $ex, true) && in_array("M $lb $UB 2", $ex, true) && in_array('X contact@example.org', $ex, true) && in_array("G $la", $ex, true)
    && strpos(implode("\n", $ex), $MPW) === false && strpos(implode("\n", $ex), $KEY) === false, 'export: Zeilen D/M/X/N/A/G ohne Geheimnisse');

// ---------- Mailcow-API als Attrappe (Zustand im Speicher) ----------
$mc = ['domains' => [], 'boxes' => [], 'aliases' => [], 'groups' => [], 'filters' => [], 'calls' => [], 'fail' => '', 'nextId' => 1, 'badKey' => 0];
$api = function (string $method, string $url, array $headers, ?string $body) use (&$mc, $KEY) {
    $path = (string)preg_replace('#^http://127\.0\.0\.1:18097/api/v1/#', '', $url);
    $mc['calls'][] = [$method, $path, $body];
    if (!in_array('X-API-Key: ' . $KEY, $headers, true) || !in_array('Host: mail.example.org', $headers, true)) { $mc['badKey']++; return [401, '{"type":"error","msg":"auth"}']; }
    $in = $body !== null ? json_decode($body, true) : null;
    $ok = fn() => [200, json_encode([['type' => 'success', 'log' => ['x', $in], 'msg' => ['ok']]])];
    $no = fn(string $m) => [200, json_encode([['type' => 'danger', 'log' => ['x', $in], 'msg' => [$m, 'geheim-im-log']]])];
    if ($mc['fail'] !== '' && strpos($path . ' ' . (string)$body, $mc['fail']) !== false) return $no('object_exists');
    if ($method === 'GET') {
        if ($path === 'get/domain/all') return [200, $mc['domains'] ? json_encode(array_map(fn($x) => ['domain_name' => $x], $mc['domains'])) : '{}'];
        if ($path === 'get/mailbox/all') return [200, $mc['boxes'] ? json_encode(array_values($mc['boxes'])) : '{}'];
        if ($path === 'get/alias/all') return [200, $mc['aliases'] ? json_encode(array_values($mc['aliases'])) : '{}'];
        if (strpos($path, 'get/mailbox-group/all/') === 0) return [200, $mc['groups'] ? json_encode(array_values($mc['groups'])) : '{}'];
        if (strpos($path, 'get/dkim/') === 0) { $d = substr($path, 9); return [200, isset($mc['dkim'][$d]) ? json_encode(['dkim_txt' => $mc['dkim'][$d], 'dkim_selector' => 'dkim', 'privkey' => 'GEHEIM-PRIV']) : '{}']; }
        if (strpos($path, 'get/filters/') === 0) return [200, json_encode(array_values(array_filter($mc['filters'], fn($f) => $f['username'] === substr($path, 12)))) ?: '{}'];
        return [404, ''];
    }
    if ($path === 'add/domain') { $mc['domains'][] = $in['domain']; return $ok(); }
    if ($path === 'add/dkim') { $mc['dkim'][$in['domains']] = 'v=DKIM1;k=rsa;t=s;s=email;p=MIIBIjANBgkq' . $in['key_size']; return $ok(); }
    if ($path === 'add/mailbox') {
        $u = $in['local_part'] . '@' . $in['domain'];
        if (isset($mc['boxes'][$u])) return $no('object_exists');
        if (isset($mc['aliases'][$u])) return $no('is_alias');
        if (empty($in['shared']) && (($in['password'] ?? '') === '' || $in['password'] !== ($in['password2'] ?? null))) return $no('password_mismatch');
        $mc['boxes'][$u] = ['username' => $u, 'name' => $in['name'], 'active' => (int)$in['active'], 'authsource' => $in['authsource'] ?? 'mailcow', 'shared' => (int)($in['shared'] ?? 0), 'pw' => $in['password'] ?? ''];
        return $ok();
    }
    if ($path === 'edit/mailbox') { foreach ($in['items'] as $u) { if (!isset($mc['boxes'][$u])) return $no('access_denied'); foreach ($in['attr'] as $k => $v) $mc['boxes'][$u][$k === 'password' ? 'pw' : $k] = $v; } return $ok(); }
    if ($path === 'edit/rename-mbox') {
        $o = $in['attr']['old_local_part'] . '@' . $in['attr']['domain']; $nw = $in['attr']['new_local_part'] . '@' . $in['attr']['domain'];
        if (!isset($mc['boxes'][$o]) || isset($mc['boxes'][$nw]) || isset($mc['aliases'][$nw])) return $no('mailbox_invalid');
        $mc['boxes'][$nw] = ['username' => $nw] + $mc['boxes'][$o]; unset($mc['boxes'][$o]);
        foreach ($mc['aliases'] as $a => $r) if ($r['goto'] === $o) $mc['aliases'][$a]['goto'] = $nw;   // wie Mailcow: Ziele wandern mit, alter Name wird Alias mit eigenem Kommentar
        $mc['aliases'][$o] = ['id' => $mc['nextId']++, 'address' => $o, 'goto' => $nw, 'active' => 1, 'private_comment' => "Mailbox wurde von $o in $nw umbenannt"];
        return $ok();
    }
    if ($path === 'add/alias') { $id = $mc['nextId']++; $mc['aliases'][$in['address']] = ['id' => $id, 'address' => $in['address'], 'goto' => $in['goto'], 'active' => (int)$in['active'], 'private_comment' => $in['private_comment'] ?? '']; return $ok(); }
    if ($path === 'edit/alias') { foreach ($mc['aliases'] as $a => $r) if (in_array($r['id'], $in['items'], true)) foreach ($in['attr'] as $k => $v) $mc['aliases'][$a][$k] = $v; return $ok(); }
    if ($path === 'delete/alias') { foreach ($mc['aliases'] as $a => $r) if (in_array($r['id'], $in, true)) unset($mc['aliases'][$a]); return $ok(); }
    if ($path === 'add/filter') { $mc['filters'][] = $in; return $ok(); }
    if ($path === 'add/mailbox-group' || $path === 'edit/mailbox-group') {
        $a = $path === 'add/mailbox-group' ? $in : $in['attr'];
        foreach ($a['members'] as $m) if (!isset($mc['boxes'][$m])) return $no('group_member_invalid');
        foreach ($a['send_as'] as $s) if (!isset($mc['boxes'][$s]) && !isset($mc['aliases'][$s])) return $no('group_send_as_invalid');
        $id = $path === 'add/mailbox-group' ? $mc['nextId']++ : $in['items'][0];
        $mc['groups'][$id] = ['id' => $id, 'name' => $a['name'], 'members' => array_map(fn($m) => ['username' => $m, 'source' => 'manual'], $a['members']), 'send_as' => $a['send_as'], 'imap_grants' => $a['imap_grants'], 'active' => (int)$a['active']];
        return $ok();
    }
    return [404, ''];
};
$writes = function () use (&$mc) { $w = array_values(array_filter($mc['calls'], fn($c) => $c[0] !== 'GET')); $mc['calls'] = []; return $w; };
$mc['boxes']['fremd@example.org'] = ['username' => 'fremd@example.org', 'name' => 'Von Hand', 'active' => 1, 'authsource' => 'mailcow'];
$mc['aliases']['info@example.org'] = ['id' => 900, 'address' => 'info@example.org', 'goto' => 'fremd@example.org', 'active' => 1, 'private_comment' => ''];

// ---------- Abgleich ----------
$r = mcow_sync($api, $now);
$w = $writes();
t($r['ok'] && $r['errors'] === [] && $mc['badKey'] === 0 && $mc['domains'] === ['example.org', 'post.example.org'], 'Abgleich 1: API-Schlüssel + Host gesendet, beide Domains angelegt');
t(($mc['boxes'][$la]['active'] ?? 0) === 1 && ($mc['boxes'][$lb]['active'] ?? 0) === 2 && ($mc['boxes'][$ld]['active'] ?? 0) === 1 && isset($mc['boxes'][$ue]) && $mc['boxes'][$la]['name'] === 'Anna Ä & "Test"'
    && strlen($mc['boxes'][$la]['pw']) >= 40 && $mc['boxes'][$la]['pw'] !== $mc['boxes'][$lc]['pw'], 'Postfächer angelegt: Stand nach Recht, Name bereinigt, je ein unbekanntes Zufallspasswort');
t(($mc['boxes']['contact@example.org']['shared'] ?? 0) === 1 && ($mc['boxes']['no-reply@example.org']['pw'] ?? '') === $NPW && count($mc['filters']) === 1 && $mc['filters'][0]['filter_type'] === 'prefilter'
    && strpos($mc['filters'][0]['script_data'], 'vacation') !== false && strpos($mc['filters'][0]['script_data'], 'contact@example.org') !== false && strpos($mc['filters'][0]['script_data'], 'discard;') !== false,
    'Admin-Postfach contact@ (geteilt, ohne Passwort) + no-reply@ mit automatischer Antwort „bitte an contact@ schreiben“');
t(($mc['aliases']['admin@example.org']['goto'] ?? '') === 'contact@example.org' && $mc['aliases']['admin@example.org']['private_comment'] === MCOW_MARK && ($mc['aliases']['u' . $UA . '@post.example.org']['goto'] ?? '') === $la
    && $mc['aliases']['info@example.org']['goto'] === 'fremd@example.org', 'Aliasse angelegt (mit Kennzeichen), fremder Alias unverändert');
$g = array_values($mc['groups'])[0] ?? null;
t($g && $g['name'] === MCOW_GROUP_NAME && array_column($g['members'], 'username') === [$la] && in_array('contact@example.org', $g['send_as'], true) && in_array('admin@example.org', $g['send_as'], true)
    && $g['imap_grants'] === [['owner' => 'contact@example.org', 'rights' => 'write', 'subscribe' => 1]], 'Gruppe „Admin-Postfach“: Mitglied nur mit mail.admin, IMAP-Freigabe + Senden als contact@/admin@/…');
t((int)$one('SELECT state FROM mailcow_box WHERE user_id = ?', [$UA]) === 1 && (string)$one('SELECT address FROM mailcow_box WHERE user_id = ?', [$UB]) === $lb && (int)$one('SELECT COUNT(*) FROM mailcow_box') === 6, 'mailcow_box: bestätigte Postfächer je Konto');
$r2 = mcow_sync($api, $now + 60);
$w2 = $writes();
t($r2['ok'] && $w2 === [] && $r2['created'] + $r2['updated'] + $r2['locked'] + $r2['aliases'] === 0, 'Abgleich 2 (nichts geändert): kein einziger Schreibaufruf');
$all = json_encode($w);
t(!array_filter($w, fn($c) => strpos($c[1], 'delete') !== false) && strpos($all, $KEY) === false && strpos($all, $MPW) === false, 'nie ein delete-Aufruf; API-Schlüssel und Master-Passwort stehen in keinem Aufruf');
$aud = (string)$one("SELECT detail FROM audit_log WHERE action = 'Mailcow-Abgleich' ORDER BY id DESC LIMIT 1");
t($aud !== '' && strpos($aud, $NPW) === false && strpos($aud, 'angelegt') !== false, 'Protokoll: Zusammenfassung ohne Geheimnisse');

// Recht entzogen → nur Empfang; Bann → gesperrt; mail.admin entzogen → raus aus der Gruppe; nichts wird gelöscht
$db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rNone, $UC]);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UD]);
$db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rWeb, $UA]);
$r3 = mcow_sync($api, $now + 120); $w3 = $writes();
t($r3['ok'] && $mc['boxes'][$lc]['active'] === 2 && $mc['boxes'][$ld]['active'] === 0 && $r3['locked'] === 1 && isset($mc['boxes'][$ld]) && (int)$one('SELECT state FROM mailcow_box WHERE user_id = ?', [$UD]) === 0,
    'Recht entzogen → Anmeldung gesperrt (2), Konto gesperrt → Postfach gesperrt (0) – beide bleiben erhalten');
t(array_column(array_values($mc['groups'])[0]['members'], 'username') === [] && !array_filter($w3, fn($c) => strpos($c[1], 'delete') !== false), 'mail.admin entzogen → kein Zugriff mehr auf das Admin-Postfach');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UD]);
$db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rAdm, $UA]);
mcow_sync($api, $now + 180); $writes();
t($mc['boxes'][$ld]['active'] === 1 && array_column(array_values($mc['groups'])[0]['members'], 'username') === [$la], 'wieder freigegeben → Postfach an, Gruppe wieder mit Mitglied');
// Konto gelöscht → Postfach gesperrt, bleibt
$UF = auth_create('fine' . $sfx, $PW, $rWeb, 'Fine'); $lf = 'fine' . $sfx . '@example.org';
mcow_sync($api, $now + 200); $writes();
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$UF]);
mcow_sync($api, $now + 220); $w4 = $writes();
t(isset($mc['boxes'][$lf]) && $mc['boxes'][$lf]['active'] === 0 && !array_filter($w4, fn($c) => strpos($c[1], 'delete') !== false), 'Konto gelöscht → Postfach gesperrt, nicht gelöscht');
// Zusatzdomain (z. B. alte Projekt-Domain): anlegen + DKIM, idempotent; der Abgleich fasst sie danach nie an
$x1 = mcow_extra_domain('Sylvan.Example', $api); $wx1 = $writes();
$x2 = mcow_extra_domain('sylvan.example', $api); $wx2 = $writes();
t($x1['created'] && $x1['dkim_created'] && $x1['domain'] === 'sylvan.example' && in_array('sylvan.example', $mc['domains'], true) && strpos($x1['dkim_txt'], 'v=DKIM1;') === 0
    && strpos(json_encode($x1), 'GEHEIM-PRIV') === false && count(array_filter($wx1, fn($c) => $c[1] === 'add/domain' || $c[1] === 'add/dkim')) === 2,
    'Zusatzdomain: Domain + DKIM angelegt, nur der öffentliche Schlüssel kommt zurück');
t(!$x2['created'] && !$x2['dkim_created'] && $x2['dkim_txt'] === $x1['dkim_txt'] && !$wx2, 'Zusatzdomain: zweiter Aufruf ändert nichts');
$bad = 0; foreach (['example.org', 'nicht gültig', 'a..b', ''] as $d) { try { mcow_extra_domain($d, $api); } catch (McowError $e) { $bad++; } }
t($bad === 4 && !$writes(), 'Zusatzdomain: GhostNode-Domain und ungültige Namen abgelehnt, nichts geschrieben');
$mc['boxes']['info@sylvan.example'] = ['username' => 'info@sylvan.example', 'name' => 'Info', 'active' => 1, 'authsource' => 'mailcow', 'shared' => 0, 'pw' => 'x'];
mcow_sync($api, $now + 230); $wx3 = $writes();
$dl = mcow_domains($api);
t(!array_filter($wx3, fn($c) => strpos((string)$c[2], 'sylvan.example') !== false) && $mc['boxes']['info@sylvan.example']['active'] === 1 && isset($dl['sylvan.example']) && !$dl['sylvan.example']['ghostnode'] && $dl['example.org']['ghostnode'],
    'Abgleich lässt Zusatzdomain und ihre Postfächer in Ruhe; Liste unterscheidet GhostNode/Zusatz');
// Umbenennen: Postfach wandert mit, alte Adresse bleibt Alias (Mailcow), eigener Alias der Webseite bleibt 90 Tage
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['conny' . $sfx, $UC]);
inbox_alias_on_rename($UC, 'cora' . $sfx, 'conny' . $sfx, $now);
$ln = 'conny' . $sfx . '@example.org';
$dr = mcow_desired($now + 240);
$r5 = mcow_sync($api, $now + 240); $w5 = $writes();
t(($dr['boxes'][$ln]['prev'] ?? '') === $lc && $r5['renamed'] === 1 && isset($mc['boxes'][$ln]) && !isset($mc['boxes'][$lc]) && (string)$one('SELECT address FROM mailcow_box WHERE user_id = ?', [$UC]) === $ln
    && count(array_filter($w5, fn($c) => $c[1] === 'edit/rename-mbox')) === 1 && !array_filter($w5, fn($c) => $c[1] === 'add/mailbox'), 'Umbenennung: rename-mbox statt neuem Postfach (Mails bleiben)');
// Umbenennen, das bei Mailcow noch nicht durch ist: Das Postfach heißt noch wie früher. Ein neues Konto mit dem alten Namen bekommt es nie (auch nicht nach Ablauf der 90 Tage)
$UI = auth_create('ines' . $sfx, $PW, $rWeb, 'Ines'); $li = 'ines' . $sfx . '@example.org';
mcow_sync($api, $now + 250); $writes();
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['inesneu' . $sfx, $UI]);
$UJ = auth_create('ines' . $sfx, $PW, $rWeb, 'Andere Person');
$mc['fail'] = '"' . $li . '"';   // rename-mbox schlägt fehl
$dj = mcow_desired($now + 260);
mcow_sync($api, $now + 260); $wj = $writes();
t(($dj['boxes']['inesneu' . $sfx . '@example.org']['prev'] ?? '') === $li && !isset($dj['boxes'][$li]) && !in_array($li, $dj['aliases'], true)
    && (string)$one('SELECT address FROM mailcow_box WHERE user_id = ?', [$UI]) === $li && (int)$one('SELECT COUNT(*) FROM mailcow_box WHERE user_id = ?', [$UJ]) === 0
    && ($mc['boxes'][$li]['name'] ?? '') === 'Ines' && !array_filter($wj, fn($c) => $c[1] === 'edit/mailbox' && strpos((string)$c[2], $li) !== false),
    'Umbenennung hängt: fremdes Postfach geht nicht an ein neues Konto mit dem alten Namen');
$mc['fail'] = '';
mcow_sync($api, $now + 270); $writes();
t(isset($mc['boxes']['inesneu' . $sfx . '@example.org']) && (string)$one('SELECT address FROM mailcow_box WHERE user_id = ?', [$UI]) === 'inesneu' . $sfx . '@example.org'
    && (string)($one('SELECT address FROM mailcow_box WHERE user_id = ?', [$UJ]) ?: '') !== 'inesneu' . $sfx . '@example.org', 'nächster Lauf holt die Umbenennung nach, Postfach bleibt bei der ursprünglichen Person');
$db->prepare('INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, 1, ?, ?)')->execute([999999, 'hanna' . $sfx . '@example.org', $now, $now]);
$UK = auth_create('hanna' . $sfx, $PW, $rWeb, 'Hanna');
t(!isset(array_filter(mcow_desired($now + 280)['boxes'], fn($b) => $b['uid'] === $UK)['hanna' . $sfx . '@example.org']), 'Postfach eines gelöschten Kontos bleibt gesperrt und geht nicht an ein gleichnamiges neues');
$db->prepare('DELETE FROM mailcow_box WHERE user_id = 999999')->execute();
foreach ([$UI, $UJ, $UK] as $x) { $db->prepare('DELETE FROM mailcow_box WHERE user_id = ?')->execute([$x]); $db->prepare('DELETE FROM users WHERE id = ?')->execute([$x]); }
foreach (['ines', 'inesneu', 'hanna'] as $x) unset($mc['boxes'][$x . $sfx . '@example.org']);
// Fehler bei einem Postfach hält die anderen nicht auf; Meldung ohne Inhalt der Antwort
$UG = auth_create('gabi' . $sfx, $PW, $rWeb, 'Gabi'); $UH = auth_create('hugo' . $sfx, $PW, $rWeb, 'Hugo');
$mc['fail'] = '"gabi' . $sfx . '"';
$r6 = mcow_sync($api, $now + 300); $writes();
t(!$r6['ok'] && count($r6['errors']) === 1 && strpos($r6['errors'][0], 'geheim-im-log') === false && strpos($r6['errors'][0], 'object_exists') !== false && isset($mc['boxes']['hugo' . $sfx . '@example.org'])
    && !isset($mc['boxes']['gabi' . $sfx . '@example.org']) && (int)$one('SELECT COUNT(*) FROM mailcow_box WHERE user_id = ?', [$UG]) === 0, 'API-Fehler: gemeldet (ohne Antwort-Inhalt), übrige Postfächer trotzdem angelegt');
$mc['fail'] = '';
$r7 = mcow_sync($api, $now + 360); $writes();
t($r7['ok'] && $r7['created'] === 1 && isset($mc['boxes']['gabi' . $sfx . '@example.org']), 'nächster Lauf holt das fehlende Postfach nach');
$thrown = '';
try { mcow_api('GET', 'get/../../etc', null, $api); } catch (McowError $e) { $thrown = $e->getMessage(); }
$t2 = ''; try { mcow_api('GET', 'delete/mailbox', null, $api); } catch (McowError $e) { $t2 = $e->getMessage(); }
t($thrown !== '' && $t2 !== '', 'mcow_api: nur get/add/edit-Pfade, kein „..“ – delete gibt es nicht');
t(mcow_sync(fn() => [502, 'Bad Gateway'], $now)['ok'] === false, 'API nicht erreichbar → Fehler, nichts verändert');
// neues no-reply-Passwort auf dem Server → wird nachgezogen; OIDC an → Postfächer auf generic-oidc
$NPW2 = bin2hex(random_bytes(20)); $envw(['MCOW_NOREPLY_PASS' => $NPW2]);
$oc = oidc_service_client('mailcow', 'https://mail.example.org');
set_setting('mailcow_oidc_on', '1');
mcow_sync($api, $now + 400); $writes();
t($mc['boxes']['no-reply@example.org']['pw'] === $NPW2 && $mc['boxes'][$la]['authsource'] === 'generic-oidc' && $mc['boxes']['contact@example.org']['authsource'] === 'mailcow' && $mc['boxes']['fremd@example.org']['authsource'] === 'mailcow',
    'neues no-reply-Passwort nachgezogen; Anmeldung über GhostID nur für die eigenen Postfächer');

// ---------- OIDC: Dienst-App „mailcow“ ----------
$appRow = oa_app_by_client($oc['client_id']);
t($oc['created'] && (bool)preg_match('/^gns_[0-9a-f]{48}$/', $oc['secret']) && $appRow['req_perm'] === 'mail.webmail|mail.send' && oidc_first_party($appRow), 'OIDC-App angelegt (Geheimnis nur einmal), Recht „mail.webmail|mail.send“');
t(oidc_user_allowed($appRow, user_load($UA)) && oidc_user_allowed($appRow, user_load($UD)) && !oidc_user_allowed($appRow, user_load($UB)) && oidc_user_allowed(['req_perm' => 'mail.admin'], user_load($UA)), 'Anmeldung: eines der beiden Rechte genügt; ohne Recht keine Anmeldung');
$grant = function (int $uid, array $app) use ($db) {
    $tok = 'gno_' . bin2hex(random_bytes(20));
    $db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, 'T', substr($tok, 0, 10), hash('sha256', $tok), '', time()]);
    $kid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, (int)$app['id'], $kid, '', time()]);
    return ['id' => $kid];
};
$other = oidc_service_client('mastodon', 'https://social.example.org/auth/auth/openid_connect/callback');
$kA = $grant($UA, $appRow); $kB = $grant($UB, $appRow); $kO = $grant($UA, oa_app_by_client($other['client_id']));
$xi = mcow_userinfo_extra($kA, ['id' => $UA]);
t(($xi['email'] ?? '') === $la && (!isset($xi['picture']) || str_contains((string)$xi['picture'], 'avatar.php')), 'userinfo für „mailcow“: email = Adresse des Postfachs, picture nur das Profilbild der Webseite (avatar.php)');
t(mcow_userinfo_extra($kB, ['id' => $UB]) === [] && mcow_userinfo_extra($kO, ['id' => $UA]) === [] && mcow_userinfo_extra(['id' => 0], ['id' => $UA]) === [], 'userinfo: nichts für Konten ohne Anmelde-Recht und nichts für andere Apps');
acc_schema();
$db->prepare("UPDATE users SET email = 'privat@anna.example' WHERE id = ?")->execute([$UA]);
$jwt = fn(string $tk) => json_decode(base64_decode(strtr(explode('.', $tk)[1], '-_', '+/')), true);
$idA = $jwt(oidc_id_token($appRow, user_load($UA), ['s' => ['openid', 'email'], 'n' => '']));
$idO = $jwt(oidc_id_token(oa_app_by_client($other['client_id']), user_load($UA), ['s' => ['openid', 'email'], 'n' => '']));
t($idA['email'] === $la && $idO['email'] === 'privat@anna.example', 'id_token: nur die App „mailcow“ bekommt die Postfach-Adresse, andere Apps weiter die eigene E-Mail');
$src = (string)file_get_contents($root . '/oauth.php');
t(strpos($src, 'mcow_userinfo_extra($key, $user) + $info') !== false, 'oauth.php: userinfo ruft den Zusatz für „mailcow“ auf');

// ---------- IMAP-Attrappe ----------
final class FakeImapIo implements McowIo {
    public array $out = []; public array $log = []; public bool $closed = false; public string $login = '';
    /** @param array<int, array{raw: string, flags: array, box: string}> $msgs */
    public function __construct(public array &$msgs, public string $pass, public int $validity = 77, public bool $bye = false) { $this->out[] = $bye ? '* BYE zu' : '* OK Dovecot bereit'; }
    private ?array $pending = null;
    public function write(string $s): void {
        if ($this->pending) { $p = $this->pending; $this->pending = null; $id = max(array_merge([0], array_keys($this->msgs))) + 1; $this->msgs[$id] = ['raw' => rtrim($s, "\r\n"), 'flags' => $p[2], 'box' => $p[1]]; $this->out[] = $p[0] . ' OK APPEND'; return; }
        $l = rtrim($s, "\r\n"); $this->log[] = $l;
        [$tag, $cmd] = explode(' ', $l, 2);
        if (preg_match('/^LOGIN "(.*)" "(.*)"$/', $cmd, $m)) { $this->login = $m[1]; $this->out[] = $tag . ($m[2] === $this->pass && preg_match('/^[^*]+\*gnmaster01@mailcow\.local$/', $m[1]) ? ' OK' : ' NO falsch'); return; }
        if (preg_match('/^SELECT "(.*)"$/', $cmd, $m)) { $this->out[] = '* OK [UIDVALIDITY ' . $this->validity . '] ok'; $this->out[] = '* OK [UIDNEXT ' . (max(array_merge([0], array_keys($this->msgs))) + 1) . '] ok'; $this->out[] = $tag . ' OK'; return; }
        $in = array_filter($this->msgs, fn($x) => $x['box'] === 'INBOX');
        if (preg_match('/^UID SEARCH UID (\d+):\*$/', $cmd, $m)) { $ids = array_filter(array_keys($in), fn($i) => $i >= (int)$m[1]); if (!$ids && $in) $ids = [max(array_keys($in))]; $this->out[] = '* SEARCH ' . implode(' ', $ids); $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^UID SEARCH SINCE /', $cmd)) { $this->out[] = '* SEARCH ' . implode(' ', array_keys($in)); $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^UID SEARCH HEADER Message-ID "<(.*)>"$/', $cmd, $m)) { $ids = array_keys(array_filter($in, fn($x) => stripos($x['raw'], 'Message-ID: <' . $m[1] . '>') !== false)); $this->out[] = '* SEARCH ' . implode(' ', $ids); $this->out[] = $tag . ' OK'; return; }
        if ($cmd === 'UID SEARCH UNSEEN') { $this->out[] = '* SEARCH ' . implode(' ', array_keys(array_filter($in, fn($x) => !in_array('\\Seen', $x['flags'], true)))); $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^UID SEARCH SEEN HEADER Message-ID "<(.*)>"$/', $cmd, $m)) { $this->out[] = '* SEARCH ' . implode(' ', array_keys(array_filter($in, fn($x) => in_array('\\Seen', $x['flags'], true) && stripos($x['raw'], 'Message-ID: <' . $m[1] . '>') !== false))); $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^UID FETCH (\d+) \(RFC822\.SIZE\)$/', $cmd, $m)) { if (isset($this->msgs[(int)$m[1]])) $this->out[] = '* 1 FETCH (UID ' . $m[1] . ' RFC822.SIZE ' . ($this->msgs[(int)$m[1]]['size'] ?? strlen($this->msgs[(int)$m[1]]['raw'])) . ')'; $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^UID FETCH (\d+) \(BODY\.PEEK\[\]\)$/', $cmd, $m)) { if (isset($this->msgs[(int)$m[1]])) { $r = $this->msgs[(int)$m[1]]['raw']; $this->out[] = '* 1 FETCH (UID ' . $m[1] . ' BODY[] {' . strlen($r) . '}'; $this->out[] = ['lit', $r]; $this->out[] = ')'; } $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^UID STORE (\d+) ([+-])FLAGS \((.*)\)$/', $cmd, $m)) { $f = &$this->msgs[(int)$m[1]]['flags']; $f = $m[2] === '+' ? array_values(array_unique(array_merge($f, [$m[3]]))) : array_values(array_diff($f, [$m[3]])); $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^UID COPY (\d+) "(.*)"$/', $cmd, $m)) { $id = max(array_keys($this->msgs)) + 1; $this->msgs[$id] = ['box' => $m[2]] + $this->msgs[(int)$m[1]]; $this->out[] = $tag . ' OK'; return; }
        if ($cmd === 'EXPUNGE') { foreach ($this->msgs as $i => $x) if ($x['box'] === 'INBOX' && in_array('\\Deleted', $x['flags'], true)) unset($this->msgs[$i]); $this->out[] = $tag . ' OK'; return; }
        if (preg_match('/^APPEND "(.*)" \((.*)\) \{(\d+)\}$/', $cmd, $m)) { $this->pending = [$tag, $m[1], [$m[2]]]; $this->out[] = '+ weiter'; return; }
        if ($cmd === 'LOGOUT') { $this->out[] = '* BYE'; $this->out[] = $tag . ' OK'; return; }
        $this->out[] = $tag . ' BAD';
    }
    public function line(): string { if (!$this->out) throw new McowError('Ende'); $x = array_shift($this->out); if (is_array($x)) throw new McowError('Literal erwartet'); return $x; }
    public function read(int $n): string { $x = array_shift($this->out); if (!is_array($x) || strlen($x[1]) !== $n) throw new McowError('falsche Länge'); return $x[1]; }
    public function tls(string $peer): void {}
    public function close(): void { $this->closed = true; }
}
$mail = fn(string $mid, string $subj, string $body = "Hallo Welt\r\n") => "From: Bob <bob@extern.example>\r\nTo: $la\r\nSubject: $subj\r\nMessage-ID: <$mid>\r\nDate: " . date('r', $now) . "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . $body;
$box = [3 => ['raw' => $mail('m3@x', 'Drei'), 'flags' => [], 'box' => 'INBOX'], 4 => ['raw' => $mail('m4@x', "Vier mit {5}\r\n literal-artig"), 'flags' => [], 'box' => 'INBOX']];
$cnt = fn(int $uid) => (int)$one('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ?', [$uid]);

t(mcow_pull($UA, $now, new FakeImapIo($box, $MPW)) === 0 && $cnt($UA) === 0, 'vor dem Umschalten (MCOW_LIVE=0): es wird nichts geholt');
$envw(['MCOW_LIVE' => '1', 'MCOW_NOREPLY_PASS' => $NPW2]);
t(mcow_active() && mail_default_transport() === 'mail_transport_mailcow', 'umgeschaltet (MCOW_LIVE=1): Postfach nutzt Mailcow (IMAP/SMTP)');
$io = new FakeImapIo($box, $MPW);
$got = mcow_pull($UA, $now, $io);
t($got === 2 && $cnt($UA) === 2 && $io->login === $la . '*gnmaster01@mailcow.local' && $io->closed && (int)$one('SELECT last_uid FROM mailcow_imap WHERE user_id = ?', [$UA]) === 4 && (int)$one('SELECT uidvalidity FROM mailcow_imap WHERE user_id = ?', [$UA]) === 77,
    'Holen 1: Master-Anmeldung für das Postfach, 2 Mails in der Übersicht, Stand gemerkt');
t((string)$one("SELECT subject FROM inbox_mail WHERE user_id = ? AND message_id = 'm3@x'", [$UA]) === 'Drei' && $box[3]['flags'] === [] && !array_filter($io->log, fn($l) => strpos($l, $MPW) !== false && strpos($l, 'LOGIN') === false), 'Mails bleiben in Mailcow ungelesen (BODY.PEEK); Passwort nur im LOGIN');
t(mcow_pull($UA, $now + 10, new FakeImapIo($box, $MPW)) === 0 && $cnt($UA) === 2, 'Holen 2: nichts Neues (UID n:* liefert die letzte Mail – wird nicht doppelt geholt)');
$box[5] = ['raw' => $mail('m5@x', 'Fünf'), 'flags' => [], 'box' => 'INBOX'];
$box[6] = ['raw' => 'x', 'flags' => [], 'box' => 'INBOX', 'size' => INBOX_MAX_BYTES + 1];
$box[7] = ['raw' => $mail('m3@x', 'Drei nochmal'), 'flags' => [], 'box' => 'INBOX'];
t(mcow_pull($UA, $now + 20, new FakeImapIo($box, $MPW)) === 1 && $cnt($UA) === 3 && (int)$one('SELECT last_uid FROM mailcow_imap WHERE user_id = ?', [$UA]) === 7, 'Holen 3: neue Mail geholt, zu große übersprungen, gleiche Message-ID nicht doppelt');
t(mcow_pull($UA, $now + 30, new FakeImapIo($box, $MPW, 99)) === 0 && $cnt($UA) === 3 && (int)$one('SELECT uidvalidity FROM mailcow_imap WHERE user_id = ?', [$UA]) === 99, 'neue UIDVALIDITY: von vorn, aber nichts doppelt');
t(mcow_pull($UA, $now + 40, new FakeImapIo($box, 'falsch')) === 0 && (int)$one('SELECT fails FROM mailcow_imap WHERE user_id = ?', [$UA]) === 1 && (int)$one('SELECT last_uid FROM mailcow_imap WHERE user_id = ?', [$UA]) === 7
    && strpos((string)$one('SELECT err FROM mailcow_imap WHERE user_id = ?', [$UA]), $MPW) === false, 'Anmeldung abgelehnt: Fehler gezählt, Stand bleibt, kein Passwort in der Meldung');
t(mcow_pull($UA, $now + 50, new FakeImapIo($box, $MPW, 99, true)) === 0, 'Server sagt BYE → kein Absturz');
$dz = [];
t(mcow_pull($UD, $now, new FakeImapIo($dz, $MPW)) === 0 && (int)$one('SELECT COUNT(*) FROM mailcow_imap WHERE user_id = ?', [$UD]) === 1, 'leeres Postfach: Stand angelegt, nichts geholt');
$db->prepare('UPDATE mailcow_box SET state = 0 WHERE user_id = ?')->execute([$UH]);
t(mcow_pull($UH, $now, new FakeImapIo($box, $MPW)) === 0 && $cnt($UH) === 0, 'gesperrtes Postfach wird nicht geholt');
// zurückspiegeln
t(mcow_mirror($UA, 'm5@x', 'seen', new FakeImapIo($box, $MPW)) && $box[5]['flags'] === ['\\Seen'] && mcow_mirror($UA, 'm5@x', 'unseen', new FakeImapIo($box, $MPW)) && $box[5]['flags'] === [], 'gelesen/ungelesen wird nach Mailcow gespiegelt');
t(mcow_mirror($UA, 'm4@x', 'trash', new FakeImapIo($box, $MPW)) && !isset($box[4]) && count(array_filter($box, fn($x) => $x['box'] === 'Trash')) === 1, 'Papierkorb: Mail wandert in Mailcow nach „Trash“');
t(!mcow_mirror($UA, 'gibt-es-nicht@x', 'seen', new FakeImapIo($box, $MPW)) && !mcow_mirror($UA, 'bö"se', 'seen', new FakeImapIo($box, $MPW)) && !mcow_mirror($UA, 'm5@x', 'loeschen', new FakeImapIo($box, $MPW)), 'spiegeln: unbekannte Mail/ungültige Message-ID/unbekannte Aktion → nichts');
// Zähler aus Mailcow + dort Gelesenes in der Übersicht (Besitzerin 2026-12-31)
$rd = fn(string $mid) => $one('SELECT read_at FROM inbox_mail WHERE user_id = ? AND message_id = ?', [$UA, $mid]);
$soll = count(array_filter($box, fn($x) => $x['box'] === 'INBOX' && !in_array('\\Seen', $x['flags'], true)));
mcow_pull($UA, $now + 60, new FakeImapIo($box, $MPW, 99));
t($soll > 1 && mcow_unseen($UA, $now + 60) === $soll && $rd('m5@x') === null, 'Zähler: Ungelesene kommen aus Mailcow (' . $soll . '), Ungelesenes bleibt ungelesen');
$box[5]['flags'] = ['\\Seen'];
mcow_pull($UA, $now + 70, new FakeImapIo($box, $MPW, 99));
t(mcow_unseen($UA, $now + 70) === $soll - 1 && (int)$rd('m5@x') === $now + 70, 'in Mailcow gelesen → Zähler sinkt, Mail auch in der Übersicht gelesen');
mcow_pull($UA, $now + 80, new FakeImapIo($box, 'falsch', 99));
t(mcow_unseen($UA, $now + 80) === $soll - 1 && mcow_unseen($UA, $now + 70 + 86401) === null && mcow_unseen($UH) === null, 'Zähler: bei Fehler der letzte Stand, nach einem Tag oder ohne Zählung keiner');
$box[5]['flags'] = []; $db->prepare('UPDATE inbox_mail SET read_at = NULL WHERE user_id = ? AND message_id = ?')->execute([$UA, 'm5@x']);   // zurück für die Tests darunter
// 📮 Team-Postfach contact@ (Nummer < 0): Mails landen in team_mail, Stand in mailcow_imap unter derselben (negativen) Nummer, Spiegeln geht
$TC = TEAM_BOXES['contact'];
$tb = [11 => ['raw' => $mail('t11@x', 'Team'), 'flags' => [], 'box' => 'INBOX']];
$tio = new FakeImapIo($tb, $MPW);
t(mcow_pull($TC, $now, $tio) === 1 && $tio->login === 'contact@example.org*gnmaster01@mailcow.local' && (int)$one('SELECT COUNT(*) FROM team_mail WHERE box = ? AND message_id = ?', ['contact', 't11@x']) === 1
    && (int)$one('SELECT COUNT(*) FROM inbox_mail WHERE message_id = ?', ['t11@x']) === 0 && (int)$one('SELECT last_uid FROM mailcow_imap WHERE user_id = ?', [$TC]) === 11,
    'Team-Postfach contact@: geholt in team_mail (nie inbox_mail), Stand unter der negativen Nummer');
t(mcow_pull($TC, $now + 10, new FakeImapIo($tb, $MPW)) === 0 && mcow_pull(TEAM_BOXES['info'], $now, new FakeImapIo($tb, $MPW)) === 0
    && mcow_mirror($TC, 't11@x', 'seen', new FakeImapIo($tb, $MPW)) && $tb[11]['flags'] === ['\\Seen'], 'Team-Postfach: nichts doppelt, info@ wird nie geholt, gelesen wird gespiegelt');
$d = mcow_desired($now);
t(($d['aliases']['info@example.org'] ?? '') === 'contact@example.org' && ($d['aliases']['support@example.org'] ?? '') === 'contact@example.org',
    'Soll: info@/support@ (Team-Adressen) landen mit Mailcow in contact@ statt unzustellbar');
$sent = [];
$imap = mcow_imap_open($la, new FakeImapIo($sent, $MPW));
t($imap->append('Sent', "Subject: x\n\n.Punkt\n") && count($sent) === 1 && array_values($sent)[0]['box'] === 'Sent' && array_values($sent)[0]['raw'] === "Subject: x\r\n\r\n.Punkt", 'APPEND nach „Sent“ (Literal, CRLF)');
$thrown = false; try { McowImap::q("a\r\nb"); } catch (McowError $e) { $thrown = true; }
t($thrown && McowImap::q('a"b\\c') === '"a\\"b\\\\c"', 'IMAP: Anführungszeichen maskiert, Zeilenumbruch abgelehnt (keine Befehls-Einschleusung)');

// ---------- SMTP-Attrappe ----------
final class FakeSmtpIo implements McowIo {
    public array $out = ['220 mail.example.org ESMTP']; public array $log = []; public bool $tls = false; public bool $data = false; public string $body = ''; public bool $closed = false;
    public function __construct(public string $rejectRcpt = '', public bool $authOk = true) {}
    public function write(string $s): void {
        if ($this->data) { $this->body = $s; $this->data = false; $this->out[] = '250 2.0.0 Ok: queued'; return; }
        $l = rtrim($s, "\r\n"); $this->log[] = $l;
        if (strpos($l, 'EHLO') === 0) { $this->out[] = '250-mail.example.org'; $this->out[] = $this->tls ? '250 AUTH PLAIN LOGIN' : '250 STARTTLS'; }
        elseif ($l === 'STARTTLS') $this->out[] = '220 go';
        elseif (strpos($l, 'AUTH PLAIN ') === 0) $this->out[] = $this->tls && $this->authOk ? '235 ok' : '535 5.7.8 Error: authentication failed';
        elseif (strpos($l, 'MAIL FROM:') === 0) $this->out[] = '250 ok';
        elseif (strpos($l, 'RCPT TO:') === 0) $this->out[] = $this->rejectRcpt !== '' && strpos($l, $this->rejectRcpt) !== false ? '550 5.1.1 unbekannt' : '250 ok';
        elseif ($l === 'DATA') { $this->out[] = '354 los'; $this->data = true; }
        elseif ($l === 'QUIT') $this->out[] = '221 bye';
    }
    public function line(): string { if (!$this->out) throw new McowError('Ende'); return array_shift($this->out); }
    public function read(int $n): string { return ''; }
    public function tls(string $peer): void { $this->tls = true; }
    public function close(): void { $this->closed = true; }
}
$sm = new FakeSmtpIo();
$rs = mcow_smtp_send($la . '*gnmaster01@mailcow.local', $MPW, $la, ['x@extern.example', 'y@extern.example'], "Subject: Hi\n\nZeile\n.Punkt am Anfang\nEnde\n", $sm);
$auth = base64_decode(substr((string)(array_values(array_filter($sm->log, fn($l) => strpos($l, 'AUTH PLAIN ') === 0))[0] ?? ''), 11));
t($rs[0] && $sm->tls && $sm->closed && $auth === "\0" . $la . "*gnmaster01@mailcow.local\0" . $MPW && in_array('MAIL FROM:<' . $la . '>', $sm->log, true) && in_array('RCPT TO:<y@extern.example>', $sm->log, true)
    && array_search('STARTTLS', $sm->log, true) < array_search('AUTH PLAIN ' . base64_encode($auth), $sm->log, true), 'SMTP: STARTTLS vor der Anmeldung, AUTH PLAIN als Master für das Konto, Absender + Empfänger');
t($sm->body === "Subject: Hi\r\n\r\nZeile\r\n..Punkt am Anfang\r\nEnde\r\n.\r\n", 'SMTP: CRLF, Punkt am Zeilenanfang verdoppelt, Ende mit „.“');
$bad = mcow_smtp_send('x', $MPW, $la, ['weg@extern.example'], "a\n", new FakeSmtpIo('weg@'));
$bad2 = mcow_smtp_send('x', $MPW, $la, ['x@extern.example'], "a\n", new FakeSmtpIo('', false));
t(!$bad[0] && strpos($bad[1], '550') !== false && !$bad2[0] && strpos($bad2[1], '535') !== false && strpos($bad2[1], $MPW) === false, 'SMTP: abgelehnter Empfänger / abgelehnte Anmeldung → Fehler ohne Passwort');
t(!mcow_smtp_send('x', 'y', "a@b.de>\r\nRCPT TO:<boese@x.de", ['x@extern.example'], "a\n", new FakeSmtpIo())[0], 'SMTP: Adresse mit Zeilenumbruch abgelehnt (keine Befehls-Einschleusung)');
// mail_send benutzt die übergebene Übertragung weiter (Tests/Attrappen), Standard ist jetzt Mailcow
$db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $now - 30 * 86400), $UD]);
$seen = null;
$sid = mail_send(user_load($UD), 'ziel@extern.example', 'Betreff', 'Text', 0, function ($from, $rcpts, $raw) use (&$seen) { $seen = [$from, $rcpts]; return [true, 'ok']; }, $now);
t($sid > 0 && $seen === [$ld, ['ziel@extern.example']], 'mail_send: Absender bleibt die eigene Adresse');

// ---------- Maildir für die Übernahme alter Mails ----------
$md = $tmp . '/maildir'; mkdir($md);
$db->prepare("UPDATE inbox_mail SET read_at = ? WHERE user_id = ? AND message_id = 'm3@x'")->execute([$now, $UA]);
$db->prepare('INSERT INTO inbox_mail (user_id, from_addr, from_name, subject, body_text, body_html_sanitized, received, size, message_id, rcpt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$UA, 'eve@extern.example', "Eve\r\nBcc: x@y.de", "Ümlaut\r\nX-Evil: 1", "Zeile 1\n.Punkt", '<p>Hallo <b>Welt</b></p>', $now - 86400, 10, 'alt1@x', $la]);
$nm = mcow_export_maildir($UA, $la, $md);
$files = glob($md . '/' . $la . '/Maildir/cur/*') ?: [];
$rawAll = implode("\n----\n", array_map('file_get_contents', $files));
t($nm === 4 && count($files) === 4 && count(array_filter($files, fn($f) => substr($f, -3) === ',2S' || substr($f, -1) === 'S')) === 1 && strpos($rawAll, 'X-GhostNode-Import: postfach') !== false
    && strpos($rawAll, 'multipart/alternative') !== false && !preg_match('/^X-Evil:/m', $rawAll) && !preg_match('/^Bcc:/m', $rawAll), 'Maildir-Export: je Mail eine Datei (gelesen = S), Text + HTML, keine eingeschleusten Kopfzeilen');
t(mcow_export_maildir($UA, $la, $md) === 4 && count(glob($md . '/' . $la . '/Maildir/cur/*')) === 4, 'zweiter Export überschreibt dieselben Dateien (keine Doppelten)');
$thrown = false; try { mcow_export_maildir($UA, '../../etc/x@y.de', $md); } catch (McowError $e) { $thrown = true; }
t($thrown, 'Maildir-Export: nur gültige Adressen als Ordnername');

// ---------- Karte „✉️ Mail“ ----------
$mA = mcow_card_model(user_load($UA)); $mB = mcow_card_model(user_load($UB)); $mD = mcow_card_model(user_load($UD));
$hA = mcow_card_html(user_load($UA)); $hD = preg_replace('#<img class="gn-pi"[^>]*>#', '', mcow_card_html(user_load($UD))); $hB = mcow_card_html(user_load($UB));
t($mA['admin'] && $mA['admin_url'] === 'https://mail.example.org/admin' && strpos($hA, 'https://mail.example.org/admin') !== false && strpos($hA, 'Admin-Postfach') !== false && strpos($hA, 'Letzter Abgleich') !== false,
    'Karte mit mail.admin: Link zur Mailcow-Verwaltung, Admin-Postfach, Stand des Abgleichs');
t(!$mD['admin'] && $mD['admin_url'] === '' && strpos($hD, '/admin') === false && strpos($hD, 'Admin-Postfach') === false && strpos($hD, 'Letzter Abgleich') === false && strpos($hD, 'https://mail.example.org/SOGo/') !== false,
    'Karte ohne mail.admin: kein Verwaltungs-Link, aber SOGo (Webmail, Kalender, Kontakte)');
t(strpos($hD, '/SOGo/dav/' . $ld . '/Calendar/personal/') !== false && strpos($hD, '/SOGo/dav/' . $ld . '/Contacts/personal/') !== false && strpos($hD, '993') !== false && strpos($hD, '587') !== false && strpos($hD, 'App-Passwort') !== false,
    'Karte: Anleitung für Mail-Programme inkl. CalDAV/CardDAV, App-Passwort statt Webseiten-Passwort');
t($mB['state'] === 2 && $mB['sogo'] === '' && strpos($hB, 'SOGo') === false && strpos($hB, 'nur Empfang') !== false, 'Karte ohne Mail-Recht: nur Empfang, kein Webmail-Link');
t(strpos($hA . $hD . $hB, $KEY) === false && strpos($hA . $hD . $hB, $MPW) === false && strpos($hA . $hD . $hB, $NPW2) === false && strpos($hA, 'sz-m') !== false && strpos($hA, 'id="mailcow"') !== false, 'Karte: keine Geheimnisse im HTML, Größe sz-m');
t(mcow_card_model(null) === null && strpos(mcow_card_html(user_load($UA)), 'rel="noreferrer"') !== false, 'Karte: nur angemeldet; fremde Links mit rel=noreferrer');

// ---------- Aufgabe + Quelltext-Regeln ----------
require_once $root . '/inc/core/tasks.php';
t(isset(TASKS['mailcow']) && TASKS['mailcow'][3] === 5, 'Aufgabe „Mailcow-Abgleich“ alle 5 min');
unlink(MCOW_ENV_FILE); mcow_env(true);
t(task_run('mailcow') !== '' && !mcow_active() && mail_default_transport() === 'mail_transport_sendmail' && mcow_pull_maybe($UA) === 0, 'mailcow.env entfernt (ghostnode mailcow zurueck/remove): alles wieder beim alten Stack, Aufgabe tut nichts');
$src = (string)file_get_contents($root . '/inc/modules/mailcow.php') . (string)file_get_contents($root . '/tools/mailcow.php') . (string)file_get_contents($root . '/inc/admin/mailcow_card.php');
t(!preg_match('#(delete|del)/(?!alias\b)[a-z]#', $src) && substr_count($src, 'delete/') === 1 && strpos($src, 'password_hash FROM users') === false && !preg_match('/verify_peer\W+=>\s*false/', $src), 'Quelltext: gelöscht werden nur Weiterleitungen (eine Stelle), nie Postfächer oder Domains, kein Webseiten-Passwort, TLS-Prüfung nie abgeschaltet');
$pf = (string)file_get_contents($root . '/postfach.php');
t(strpos($pf, 'mcow_pull_maybe($owner)') !== false && substr_count($pf, 'mcow_mirror_mail(') >= 4, 'postfach.php: holt beim Öffnen und spiegelt gelesen/ungelesen/Papierkorb');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
