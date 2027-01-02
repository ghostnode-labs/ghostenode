<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Teil von ghostpush_member_test.php (nur dort geladen): Punkte aus der Sicherheitsprüfung von E2 */
if (PHP_SAPI !== 'cli' || !isset($db, $member, $sub, $reset)) { http_response_code(404); exit; }
$db->prepare("INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, 'push.use')")->execute([$member]);
$db->exec('DELETE FROM push_subs'); $db->exec('DELETE FROM gp_devices');
$GLOBALS['__gp_web'] = true; set_setting('maintenance', '0');
$mkU = fn(string $n) => auth_create($n . $tag, 'Test-Passwort-123!', $member, ucfirst($n));
$A = $mkU('ada'); $B = $mkU('ben'); $R = $mkU('ria');

// ---- M1: nur die Push-Dienste der Browser-Hersteller, 4 s je Abo, Zeitbudget
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$save = fn(string $url) => err(fn() => webpush_save($A, ['endpoint' => $url, 'keys' => $key], 'x', 'gp'));
$bad = ['https://evil.example/x', 'https://fcm.googleapis.com.evil.example/x', 'https://xfcm.googleapis.com/x', 'https://evilpush.apple.com/x', 'https://push.apple.com/x', 'https://notify.windows.com.evil.example/x', 'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x'];
t(!array_filter($bad, fn($u) => $save($u) === ''), 'fremde Push-Adressen werden nicht gespeichert');
$good = ['https://fcm.googleapis.com/fcm/send/a', 'https://updates.push.services.mozilla.com/wpush/v2/b', 'https://wns2-par02p.notify.windows.com/w/c', 'https://web.push.apple.com/d'];
t(!array_filter($good, fn($u) => $save($u) !== ''), 'die vier echten Dienste gehen');
$called = [];
$GLOBALS['__net_http'] = function (string $m, string $url) use (&$called) { $called[] = $url; return ['code' => 201]; };
$db->prepare("INSERT INTO push_subs (user_id, endpoint, p256dh, auth, ua, created, gp) VALUES (?, 'https://evil.example/alt', ?, ?, 'alt', 1, 1)")->execute([$A, $key['p256dh'], $key['auth']]);
t(webpush_send_user($A, ['title' => 'x']) === 4 && count($called) === 4 && !in_array('https://evil.example/alt', $called, true), 'auch beim Senden gilt die Liste');
unset($GLOBALS['__net_http'], $GLOBALS['__net_resolve']);
t(str_contains((string)file_get_contents($root . '/inc/core/webpush.php'), "'timeout' => 4,"), 'Zeitlimit je Abo 4 s');
$db->exec('DELETE FROM push_subs');
$reset();
for ($i = 0; $i < 5; $i++) $sub($B, 'ben' . $i);
$clock = 1000.0; $GLOBALS['__gp_clock'] = &$clock; $hook = $GLOBALS['__gp_webpush'];
$calls = 0;
$GLOBALS['__gp_webpush'] = function () use (&$clock, &$calls) { $calls++; $clock += 8.0; return 1; };
t(gpush_send($B, 'post_neu') === 5 && gpush_flush() === 3 && $count('SELECT COUNT(*) FROM gp_web') === 2 && $count("SELECT COUNT(*) FROM gp_web WHERE state = 'neu' AND tries = 0") === 2, 'Zeitbudget 20 s: Rest bleibt unangetastet in der Warteschlange');
t(gpush_flush() === 2 && $calls === 5 && !$count('SELECT COUNT(*) FROM gp_web'), '… der nächste Lauf holt ihn, nichts doppelt');
$reset(); $calls = 0; unset($GLOBALS['__gp_web']);
gpush_send($B, 'post_neu');
t($calls === 1 && $count('SELECT COUNT(*) FROM gp_web') === 4, 'Postfix-Zustellung: Budget 5 s');
$GLOBALS['__gp_web'] = true;
unset($GLOBALS['__gp_clock']);

// ---- abgebrochener Lauf: Versuch zählt schon beim Belegen, Aufräumen läuft immer
$reset(); gpush_send($B, 'post_neu');
$seen = 0;
$GLOBALS['__gp_webpush'] = function () use ($count, &$seen) { $seen = $count("SELECT tries FROM gp_web WHERE state = 'senden'"); return 1; };
gpush_flush(1);
t($seen === 1, 'Versuch ist beim Senden schon gezählt');
$db->prepare("UPDATE gp_web SET state = 'senden', claimed = ?, tries = ?")->execute([gpush_now() - 301, count(GPUSH_BACKOFF) + 1]);
gpush_flush();
t(!$count('SELECT COUNT(*) FROM gp_web'), 'immer wieder abgebrochen: wird aufgegeben');
$db->prepare("INSERT INTO gp_web (user_id, sub_id, art, created, not_before, state) VALUES (?, 0, 'post_neu', ?, ?, 'neu')")->execute([$B, gpush_now() - GPUSH_QUEUE_TTL - 5, gpush_now() + 9999]);
set_setting('maintenance', '1'); gpush_tick(); set_setting('maintenance', '0');
t(!$count('SELECT COUNT(*) FROM gp_web'), 'Abgelaufenes wird auch ohne Zustellung weggeräumt');

// ---- M2: ein langer Lauf sendet nichts doppelt, auch wenn ein zweiter dazukommt
$reset(); $db->exec("DELETE FROM push_subs"); $sub($B, 'l1'); $sub($B, 'l2');
gpush_send($B, 'post_neu');
$calls = 0;
$GLOBALS['__gp_webpush'] = function () use (&$calls) {
    $calls++;
    if ($calls === 1) $GLOBALS['__gp_now'] += 400;
    if ($calls === 2) gpush_flush();   // zweiter Lauf, während der erste noch sendet
    return 1;
};
gpush_flush();
t($calls === 2 && !$count('SELECT COUNT(*) FROM gp_web'), "langer Lauf: jedes Abo genau einmal ($calls)");
$GLOBALS['__gp_webpush'] = $hook;

// ---- M3: erst Ziele, dann Bremse und Zähler; Tests getrennt
$reset();
$tagm = fn() => $count("SELECT COALESCE(SUM(n), 0) FROM gp_throttle WHERE user_id = $B AND k = 'tagm'");
gpush_member_prefs_save($B, ['m_nachricht' => '1', 'ch_web' => '1', 'ch_app' => '1', 'quiet_from' => '00:00', 'quiet_to' => '23:59']);
gpush_send($B, 'post_neu'); $GLOBALS['__gp_now'] += 301;
$last = $count("SELECT last FROM gp_throttle WHERE user_id = $B AND k = 'm|post_neu'");
t(gpush_send($B, 'post_neu') === 0 && $tagm() === 1 && $count("SELECT last FROM gp_throttle WHERE user_id = $B AND k = 'm|post_neu'") === $last, 'wartet schon: weder Abstand noch Tageskontingent verbraucht');
gpush_send($B, 'probe');
t($tagm() === 1 && $count("SELECT n FROM gp_throttle WHERE user_id = $B AND k = 'tagp'") === 1, 'Testmeldungen werden getrennt gezählt');
gpush_member_prefs_save($B, ['m_nachricht' => '1', 'ch_web' => '1', 'ch_app' => '1']);

// ---- M5: Zweck je Abo
$reset(); $db->exec('DELETE FROM push_subs');
$sub($A, 'nur-nexus', 'N', 'nexus'); $sub($A, 'nur-gp', 'G', 'gp'); $sub($A, 'beide', 'B', 'nexus'); $sub($A, 'beide', 'B', 'gp');
t(gpush_device_count($A) === 3 && count(webpush_list($A, 'nexus')) === 2 && count(webpush_list($A, 'gp')) === 2 && webpush_has($A, $ep('beide'), 'nexus') && webpush_has($A, $ep('beide'), 'gp') && !webpush_has($A, $ep('nur-gp'), 'nexus'), 'ein Browser kann beide Zwecke tragen und zählt einmal');
t(gpush_send($A, 'post_neu') === 2, 'GhostPush geht nur an GhostPush-Abos');
$net = [];
$GLOBALS['__net_http'] = function (string $m, string $url) use (&$net) { $net[] = $url; return ['code' => 201]; };
webpush_send_user($A, ['title' => 'x'], 'nexus');
t(count($net) === 2 && !array_filter($net, fn($u) => str_contains($u, 'nur-gp')), 'VRC-Nexus-Meldungen gehen nur an Nexus-Abos');
unset($GLOBALS['__net_http']);
$both = (int)$db->query("SELECT id FROM push_subs WHERE ua = 'B'")->fetchColumn(); $onlyN = (int)$db->query("SELECT id FROM push_subs WHERE ua = 'N'")->fetchColumn();
gpush_me_action($load($A), ['do' => 'webdel', 'id' => (string)$both]);
t(webpush_has($A, $ep('beide'), 'nexus') && !webpush_has($A, $ep('beide'), 'gp'), 'in GhostPush abmelden: Nexus bleibt');
$sub($A, 'beide', 'B', 'gp'); webpush_delete($A, '', $both, 'nexus');
t(!webpush_has($A, $ep('beide'), 'nexus') && webpush_has($A, $ep('beide'), 'gp'), 'in VRC Nexus abmelden: GhostPush bleibt');
gpush_me_action($load($A), ['do' => 'webdel', 'id' => (string)$onlyN]);
t(!webpush_has($A, $ep('nur-nexus'), 'nexus'), 'reines Nexus-Abo lässt sich hier ganz entfernen');
$sub($B, 'beide', 'B2', 'nexus');
t(webpush_has($B, $ep('beide'), 'nexus') && !webpush_has($B, $ep('beide'), 'gp') && !webpush_has($A, $ep('beide'), 'gp'), 'Adresse wechselt das Konto: nur der neue Zweck');

// ---- Geräte-Grenze: Besitzerin/RootAdmin 25, Mitglied 5
$db->exec('DELETE FROM push_subs'); $db->exec('DELETE FROM gp_devices'); $reset();
file_put_contents(SV_SUPERUSERS_FILE, '@' . user_load($R)['username'] . "\n"); test_2fa_account($R); test_2fa_session($R);
t(webpush_max($R) === 25 && webpush_max($A) === 5 && webpush_max($oid) === 25 && webpush_max(999999) === 5, 'Grenze je Konto (im Zweifel 5)');
for ($i = 0; $i < 5; $i++) gpush_me_action($load($R), ['do' => 'add', 'name' => 'r' . $i]);
t(err(fn() => gpush_me_action($load($R), ['do' => 'add', 'name' => 'r6'])) === '', 'RootAdmin: das 6. Gerät geht');
for ($i = gpush_device_count($R); $i < 25; $i++) $sub($R, 'r' . $i);
t(gpush_device_count($R) === 25 && str_contains(err(fn() => $sub($R, 'r26')), 'Höchstens 25') && str_contains(err(fn() => gpush_device_add($R, 'r26')), 'Höchstens 25'), '… das 26. nicht');
foreach (array_slice(gpush_devices($R), 0, 6) as $d) gpush_device_remove($R, (int)$d['id']);
for ($i = 0; $i < GPUSH_ADDS_PER_DAY; $i++) gpush_day_cap($R, false, gpush_now(), 'add', GPUSH_ADDS_PER_DAY);
t(err(fn() => gpush_me_action($load($R), ['do' => 'add', 'name' => 'noch'])) === '', 'RootAdmin: keine Tagesgrenze für neue Geräte');
for ($i = 0; $i < GPUSH_ADDS_PER_DAY; $i++) gpush_day_cap($A, false, gpush_now(), 'add', GPUSH_ADDS_PER_DAY);
t(str_contains(err(fn() => gpush_me_action($load($A), ['do' => 'add'])), 'morgen'), 'Mitglied: Tagesgrenze bleibt');
gpush_tick();
t($count("SELECT n FROM gp_throttle WHERE user_id = $A AND k = 'add'") === GPUSH_ADDS_PER_DAY, 'Aufräumen setzt die Tagesgrenze nicht zurück');
$inCache = function () use ($R, $db) { $z = (array)(secure_load(gpush_cache_file(), [])['ziele'] ?? []); return count($z); };
$warn = $count("SELECT COUNT(*) FROM gp_devices WHERE user_id = $R AND warn = 1");
t($warn >= 1 && $inCache() === $warn, 'Notfall-Datei enthält die Warn-Geräte');
$before = gpush_device_count($R);
file_put_contents(SV_SUPERUSERS_FILE, "\n");
$NTFY['down'] = true; gpush_reconcile(); $NTFY['down'] = false;
t(gpush_device_count($R) === $before && !$count("SELECT COUNT(*) FROM gp_devices WHERE user_id = $R AND warn = 1") && $inCache() === 0, 'RootAdmin verloren: Geräte bleiben ohne Warnungen, Notfall-Datei sofort leer');
t(str_contains(err(fn() => $sub($R, 'neu')), 'Höchstens 5'), '… und neue gibt es erst wieder unter 5');

// ---- N3: Hinweis ohne Warn-Gerät, Test prüft den Warnweg
$db->exec('DELETE FROM push_subs'); $db->exec('DELETE FROM gp_devices'); $reset();
test_2fa_session($oid);
ob_start(); gpush_me_view($load($oid), null); $h = ob_get_clean();
t(str_contains($h, 'Kein Gerät bekommt gerade Server-Warnungen') && str_contains($h, 'role="alert"'), 'Besitzerin ohne Warn-Gerät: deutlicher Hinweis');
$sub($oid, 'ol');
t(str_contains(gpush_me_action($load($oid), ['do' => 'test'])['msg'], 'Keine Test-Warnung'), 'Testmeldung sagt, dass der Warnweg fehlt');
gpush_me_action($load($oid), ['do' => 'add', 'name' => 'Chefin']);
ob_start(); gpush_me_view($load($oid), null); $h = ob_get_clean();
t(!str_contains($h, 'Kein Gerät bekommt gerade'), 'mit Warn-Gerät kein Hinweis');
$reset(); gpush_me_action($load($oid), ['do' => 'test']);
t($count("SELECT COUNT(*) FROM gp_queue WHERE art = 'test'") === 1 && !$count("SELECT COUNT(*) FROM gp_queue WHERE art = 'probe'") && $count('SELECT COUNT(*) FROM gp_web') === 1, 'Test der Besitzerin: Warnweg und Browser');

// ---- N7: Warnungen zuerst
$reset(); gpush_send($oid, 'post_neu'); gpush_melden('backup_fehler'); gpush_flush();
t(count($NTFY['sent']) === 2 && $NTFY['sent'][0]['message'] === GPUSH_ARTEN['backup_fehler'][1], 'Server-Warnung vor der Mitglieder-Meldung');

// ---- N5: „alle abmelden“ sperrt sofort, ohne auf den Dienst zu warten
gpush_device_add($A, 'A-Handy'); $sub($A, 'a1'); $reset(); gpush_send($A, 'post_neu');
$seenNt = 0; $keepHttp = $GLOBALS['__gp_http'];
$GLOBALS['__gp_http'] = function () use (&$seenNt) { $seenNt++; return [0, '']; };
gpush_revoke_all_except($oid);
$GLOBALS['__gp_http'] = $keepHttp;
t($seenNt === 0 && !gpush_devices($A) && !webpush_list($A) && !$count("SELECT COUNT(*) FROM gp_web WHERE user_id = $A") && count(gpush_devices($oid)) === 1 && count(webpush_list($oid)) === 1, 'alle anderen gesperrt, eigene Geräte bleiben');
gpush_reconcile();
t(!$count("SELECT COUNT(*) FROM gp_devices WHERE user_id = $A"), '… der Lauf räumt im Meldedienst auf');
t(str_contains((string)file_get_contents($root . '/admin.php'), 'gpush_revoke_all_except((int)$me[\'id\'])'), 'Zentrale nutzt diesen Weg');

// ---- H1: eigenes Passwort ändern entzieht Browser- und ntfy-Geräte, die eigene Anmeldung bleibt
$H = $mkU('hugo'); $sub($H, 'h1', 'PC', 'nexus'); gpush_device_add($H, 'Hugos Handy');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); $_SERVER["REMOTE_ADDR"] = "127.0.0.9"; '
    . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '')
    . '$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . '); '
    . 'if ($p === "/__login") { require ' . var_export($root . '/inc/core/pages.php', true) . '; auth_session(); auth_start_session(user_load(' . $H . '), false); echo "ok"; return true; } '
    . '$_SERVER["SCRIPT_NAME"] = "/admin.php"; require ' . var_export($root . '/admin.php', true) . '; return true;');
$frei = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($frei, false))[1]; fclose($frei);   // freier Port statt geraten
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 100 && !($c = @fsockopen('127.0.0.1', $port, $en, $es, 1)); $i++) usleep(100000);
if (!empty($c)) fclose($c);
$jar = $tmp . '/jar';
$http = function (string $path, ?array $post = null) use ($port, $jar): string {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_HEADERFUNCTION => function ($c, $h) { if (preg_match("~^(HTTP|Location)~", $h)) $GLOBALS["hdr"] = ($GLOBALS["hdr"] ?? "") . trim($h) . "; "; return strlen($h); }, CURLOPT_COOKIEFILE => $jar, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Origin: http://127.0.0.1:' . $port, 'Sec-Fetch-Site: same-origin']]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $r = (string)curl_exec($ch); curl_close($ch); return $r;
};
$http('/__login');
$ver = $count("SELECT session_version FROM users WHERE id = $H");
preg_match('/name="(_?csrf[a-z_]*)" value="([^"]+)"/i', $http('/admin.php?tab=account'), $tk);
$GLOBALS['hdr'] = '';
$http('/admin.php?tab=account', ['tab' => 'account', 'action' => 'account_save', 'display_name' => 'Hugo', 'current' => 'Test-Passwort-123!', 'password' => 'Neues-Passwort-456!', 'password2' => 'Neues-Passwort-456!'] + ($tk ? [$tk[1] => $tk[2]] : []));
t($count("SELECT session_version FROM users WHERE id = $H") === $ver + 1 && str_contains((string)$GLOBALS['hdr'], 'msg=Passwort+ge'), 'Passwort geändert (HTTP)');
t(!webpush_list($H) && !gpush_devices($H), '… Browser- und ntfy-Geräte sind weg');
$pg = $http('/admin.php?tab=account');
t($count("SELECT COUNT(*) FROM user_sessions WHERE user_id = $H") === 1 && str_contains($pg, 'Hugo') && !str_contains($pg, 'name="username"'), '… die eigene Anmeldung bleibt');
proc_terminate($proc); proc_close($proc);
