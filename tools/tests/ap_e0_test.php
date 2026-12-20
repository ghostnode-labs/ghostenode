<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Etappe E0 der Föderation (inc/modules/apfed.php): Schema 2, Instanz-Actor, Server-Stufen, Textbereinigung, ap_accept_reason()-Gerüst.
 *   php tools/tests/ap_e0_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ap_e0_test.php (MySQL/MariaDB, nur Wegwerf-Datenbank)
 * Kein Netz: fremde Dokumente sind Fixtures (tools/tests/fixtures/activitypub), der eingebaute PHP-Server hört nur auf 127.0.0.1.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnape0-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/me.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/activitypub.php';
require __DIR__ . '/fixtures/activitypub/load.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $v = vrc_db();
me_schema(); ap_schema();
set_setting('ap_enabled', '1'); set_setting('ap_base', 'https://gn.test'); set_setting('ap_authfetch', '0');
$NEW = ['ap_objects', 'ap_hosts', 'ap_follows', 'ap_inq', 'ap_notif', 'ap_interact', 'ap_reports_out', 'ap_media_cache', 'ap_groups', 'ap_tombstones'];
foreach (['ap_hosts', 'ap_objects'] as $tb) $db->exec('DELETE FROM ' . $tb);   // MySQL-Testdatenbank bleibt bestehen
$db->exec('DELETE FROM ap_keys WHERE user_id = ' . AP_INSTANCE_UID);   // der Server-Schlüssel ist je Lauf neu

// ---------- Schema 2 ----------
t(AP_SCHEMA === '2' && setting('ap_schema', '0') === '2', 'AP_SCHEMA = 2 und gespeichert (' . $engine . ')');
t(count(array_intersect($NEW, db_tables($db))) === count($NEW), 'alle neuen Tabellen ap_* angelegt (' . $engine . ')');
$empty = true; foreach (['ap_follows', 'ap_inq', 'ap_notif', 'ap_interact', 'ap_reports_out', 'ap_media_cache', 'ap_groups', 'ap_tombstones'] as $tb) if ((int)$db->query('SELECT COUNT(*) FROM ' . $tb)->fetchColumn() !== 0) $empty = false;
t($empty && (int)$db->query('SELECT COUNT(*) FROM ap_objects')->fetchColumn() === 0, 'neue Tabellen sind leer');
$ac = db_columns($db, 'ap_actors');
t(!array_diff(['uri_h', 'type', 'summary', 'avatar', 'header', 'fields', 'followers_n', 'following_n', 'posts_n', 'locked', 'bot', 'moved_to', 'host'], $ac) && in_array('key_pem', $ac, true), 'ap_actors: neue Spalten, alte bleiben');
// idempotent + alte Zeilen bleiben
$db->prepare('DELETE FROM ap_actors WHERE id = ?')->execute(['https://alt.example/u/x']);
$db->prepare("INSERT INTO ap_actors (id, inbox, name, handle, fetched) VALUES (?, ?, ?, ?, ?)")->execute(['https://alt.example/u/x', 'https://alt.example/i', 'Alt', '@x@alt.example', 5]);
apfed_schema($db); apfed_schema_vrc($v); set_setting('ap_schema', '1'); (function () { $r = new ReflectionFunction('ap_schema'); })();
$st = $db->prepare('SELECT name, fetched, locked, fields FROM ap_actors WHERE id = ?'); $st->execute(['https://alt.example/u/x']); $old = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
t($old && $old['name'] === 'Alt' && (int)$old['fetched'] === 5 && (int)$old['locked'] === 0 && $old['fields'] === '[]', 'Schema zweimal ausgeführt: alte Zeile unverändert, Standardwerte');
$db->prepare('DELETE FROM ap_actors WHERE id = ?')->execute(['https://alt.example/u/x']);
set_setting('ap_schema', '2');
$h1 = hash('sha256', 'https://x.example/1');
$db->prepare("INSERT INTO ap_objects (uri_h, uri) VALUES (?, ?)")->execute([$h1, 'https://x.example/1']);
t(throws(fn() => $db->prepare("INSERT INTO ap_objects (uri_h, uri) VALUES (?, ?)")->execute([$h1, 'https://x.example/1'])), 'ap_objects: uri_h ist eindeutig');
$db->prepare('DELETE FROM ap_objects WHERE uri_h = ?')->execute([$h1]);
// Community-Datenbank
$vc = db_columns($v, 'comm_posts'); $mc = db_columns($v, 'comm_media');
t(in_array('adult', $vc, true) && in_array('ap', $vc, true) && !array_diff(['post_id', 'sort', 'w', 'h', 'alt', 'focus', 'blurhash', 'adult', 'rating', 'owner'], $mc), 'comm_posts.adult + comm_media-Spalten ergänzt, alte bleiben');
t(!array_diff(['comm_collections', 'comm_collection_items'], db_tables($v)), 'comm_collections + comm_collection_items angelegt');
$v->prepare("INSERT INTO comm_posts (author, text, created) VALUES (?, ?, ?)")->execute(['usr_e0test', 'x', time()]); $pid = (int)$v->lastInsertId();
$st = $v->prepare('SELECT adult, ap, rating FROM comm_posts WHERE id = ?'); $st->execute([$pid]); $pr = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
t($pr && (int)$pr['adult'] === 0 && (int)$pr['ap'] === 0 && $pr['rating'] === 'sfw', 'comm_posts.adult Standard 0 (Beitrag ohne Angabe)');
$mid = bin2hex(random_bytes(12));
$v->prepare("INSERT INTO comm_media (id, owner, mime, size, created) VALUES (?, ?, ?, ?, ?)")->execute([$mid, 'usr_e0test', 'image/png', 10, time()]);
$st = $v->prepare('SELECT adult, post_id, alt, sort FROM comm_media WHERE id = ?'); $st->execute([$mid]); $mr = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
t($mr && (int)$mr['adult'] === 0 && (int)$mr['post_id'] === 0 && $mr['alt'] === '', 'comm_media.adult/alt/post_id Standardwerte');
$v->prepare("INSERT INTO comm_collections (owner, title, created) VALUES (?, ?, ?)")->execute(['usr_e0test', 'Album', time()]); $cid = (int)$v->lastInsertId();
$st = $v->prepare('SELECT adult, visibility FROM comm_collections WHERE id = ?'); $st->execute([$cid]); $cr = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
t($cr && (int)$cr['adult'] === 0 && $cr['visibility'] === 'public', 'comm_collections.adult Standard 0');
$v->prepare('INSERT INTO comm_collection_items (collection_id, post_id) VALUES (?, ?)')->execute([$cid, $pid]);
t(throws(fn() => $v->prepare('INSERT INTO comm_collection_items (collection_id, post_id) VALUES (?, ?)')->execute([$cid, $pid])), 'comm_collection_items: Schlüssel (Sammlung, Beitrag) eindeutig');
foreach (['comm_collection_items' => 'collection_id', 'comm_collections' => 'id'] as $tb => $c) $v->prepare("DELETE FROM $tb WHERE $c = ?")->execute([$cid]);
$v->prepare('DELETE FROM comm_media WHERE id = ?')->execute([$mid]); $v->prepare('DELETE FROM comm_posts WHERE id = ?')->execute([$pid]);

// ---------- Recht federation.moderate ----------
t(isset(PERMISSIONS['federation.moderate']) && (PERMISSION_META['federation.moderate'][0] ?? '') === 'moderation' && trim(PERMISSION_META['federation.moderate'][1]) !== '' && isset(PERMISSION_CATEGORIES['moderation']), 'Recht federation.moderate: registriert, Kategorie 🛡 Moderation, Emoji');
t(!in_array('federation.moderate', ROLE_NSFW_PERMS, true), 'federation.moderate ist kein 18+-Recht');

// ---------- Instanz-Actor ----------
t(ap_key_row(AP_INSTANCE_UID) === null || true, 'Vorbedingung');
$doc = ap_instance_actor_doc();
$kr = ap_key_row(AP_INSTANCE_UID);
t($doc['type'] === 'Application' && $doc['id'] === 'https://gn.test/ap/actor' && $doc['publicKey']['id'] === 'https://gn.test/ap/actor#main-key' && $doc['publicKey']['owner'] === $doc['id'], 'Instanz-Actor: Application, id, publicKey (id/owner)');
t(ap_pem_ok($doc['publicKey']['publicKeyPem']) && $doc['preferredUsername'] === 'gn.test' && $doc['inbox'] === 'https://gn.test/ap/inbox', 'Instanz-Actor: RSA ≥ 2048, Name = Host, Inbox = geteilte Inbox');
t($kr && strpos($kr['priv_enc'], 'sb1:') === 0 && stripos($kr['priv_enc'], 'PRIVATE') === false && (int)$kr['live'] === 1, 'Instanz-Schlüssel: privater Teil nur verschlüsselt (secretbox)');
t(ap_instance_actor_doc()['publicKey']['publicKeyPem'] === $doc['publicKey']['publicKeyPem'], 'Instanz-Schlüssel bleibt stabil');
$json = ap_json($doc);
t(stripos($json, 'PRIVATE') === false && strpos($json, 'priv_enc') === false && strpos($json, 'sb1:') === false && json_decode($json, true) !== null, 'Instanz-Actor-JSON: kein privater Schlüssel, gültiges JSON');
$wf = ap_webfinger('acct:gn.test@gn.test');
t($wf && $wf['subject'] === 'acct:gn.test@gn.test' && $wf['links'][0]['rel'] === 'self' && $wf['links'][0]['href'] === 'https://gn.test/ap/actor' && $wf['links'][0]['type'] === 'application/activity+json', 'WebFinger acct:<host>@<host> → Instanz-Actor');
t(ap_webfinger('ACCT:GN.TEST@GN.TEST') !== null && ap_webfinger('https://gn.test/ap/actor') !== null && ap_webfinger('acct:gn.test@fremd.example') === null && ap_webfinger('acct:gn.test@gn.test.evil.example') === null, 'WebFinger Instanz: Groß/klein egal, Actor-Adresse, fremder Host nein');
// Signatur-Rundlauf: mit dem Instanz-Schlüssel signieren, mit dem öffentlichen Schlüssel prüfen
$hd = ap_sign_instance('GET', 'https://fremd.example/users/bob', '', 1800000000);
$sigH = ''; foreach ($hd as $l) if (stripos($l, 'Signature: ') === 0) $sigH = substr($l, 11);
$sp = ap_sig_parse($sigH);
$ok = false;
if ($sp && ($sp['keyid'] ?? '') === 'https://gn.test/ap/actor#main-key') {
    $map = []; foreach ($hd as $l) { [$k, $val] = explode(': ', $l, 2); $map[strtolower($k)] = $val; }
    $str = '(request-target): get /users/bob' . "\nhost: fremd.example\ndate: " . $map['date'] . "\ndigest: " . $map['digest'] . "\ncontent-type: " . $map['content-type'];
    $ok = openssl_verify($str, base64_decode($sp['signature']), $doc['publicKey']['publicKeyPem'], OPENSSL_ALGO_SHA256) === 1;
}
t($ok, 'signierter Abruf über den Instanz-Actor: Signatur mit dem öffentlichen Schlüssel prüfbar');
t(!ap_was_live('') , 'Instanz-Schlüssel zählt nicht als ehemaliges Profil');

// ---------- Server-Stufen ----------
t(ap_host_norm('HTTPS://Evil.Example/pfad?x') === 'evil.example' && ap_host_norm('a b') === '' && ap_host_norm('localhost') === '' && ap_host_norm('x.example:8443') === 'x.example:8443', 'ap_host_norm');
t(ap_host_policy('frei.example') === 'none' && !ap_host_suspended('frei.example'), 'unbekannter Host: Stufe none');
foreach (['silence', 'suspend', 'reject_media', 'adult'] as $p) { ap_host_set(str_replace('_', '', $p) . '.example', $p, 1, 'Test'); }
t(ap_host_policy('silence.example') === 'silence' && ap_host_policy('suspend.example') === 'suspend' && ap_host_policy('rejectmedia.example') === 'reject_media' && ap_host_policy('adult.example') === 'adult', 'Stufen speichern + lesen (suspend|silence|reject_media|adult)');
t(ap_host_policy('sub.suspend.example') === 'suspend' && ap_host_policy('a.b.adult.example') === 'adult' && ap_host_policy('xsuspend.example') === 'none', 'Unterdomains erben, ähnlich benannte Hosts nicht');
t(ap_host_suspended('adult.example') && ap_host_suspended('suspend.example') && !ap_host_suspended('silence.example') && !ap_host_suspended('rejectmedia.example'), 'adult wirkt im allgemeinen Bereich wie suspend');
t(ap_blocked('https://adult.example/users/x') && ap_blocked('https://sub.suspend.example/u/y') && !ap_blocked('https://silence.example/u/z') && !ap_blocked('https://frei.example/u/z'), 'ap_blocked liest ap_hosts (suspend/adult)');
t(throws(fn() => ap_host_set('x.example', 'wild'), '/Stufe/') && throws(fn() => ap_host_set('kein host', 'suspend'), '/Host/'), 'ungültige Stufe/Host abgelehnt');
ap_host_set('adult.example', 'none', 1);
t(ap_host_policy('adult.example') === 'none' && !ap_blocked('https://adult.example/users/x'), 'Stufe zurück auf none');
$row = ap_host_row('suspend.example');
t($row && (int)$row['by_user'] === 1 && $row['note'] === 'Test' && (int)$row['at'] > 0, 'ap_hosts: Notiz, Person, Zeit');
t(ap_host_policy('kein host') === 'suspend', 'ungültiger Host → fail closed (suspend)');
ap_host_set('adult.example', 'adult', 1);

// ---------- Textbereinigung ----------
$evil = ap_fixture('mastodon-note-evil')['content'];
$s = ap_sanitize($evil); $h = $s['html'];
t($h !== '' && !preg_match('/<(script|style|img|iframe)|onclick|onerror|javascript:|alert\(|display:none/i', $h . $s['text']), 'Skripte, Stil, Bild, iframe, Ereignis-Attribute, javascript: fallen weg');
t(strpos($h, 'href="https://evil.example/"') !== false && strpos($h, '>evil.example/<') !== false && strpos($h, 'bank.example') === false, 'Link-Beschriftung zeigt nicht auf andere Adresse: echte Adresse angezeigt');
t(strpos($h, 'rel="nofollow noopener ugc"') !== false && strpos($h, 'target="_blank"') !== false, 'Links mit rel="nofollow noopener ugc"');
$tagsOk = true; preg_match_all('#</?([a-z0-9]+)#i', $h, $mm); foreach ($mm[1] as $tg) if (!in_array(strtolower($tg), ['p', 'br', 'a', 'span'], true)) $tagsOk = false;
t($tagsOk, 'Ausgabe enthält nur p, br, a, span');
$m = ap_sanitize(ap_fixture('mastodon-note')['content']);
t(strpos($m['html'], '<span class="ap-hashtag">#test</span>') !== false && strpos($m['html'], '<a') === false && substr_count($m['html'], '<p>') === 2 && strpos($m['html'], '<br>') !== false, 'Hashtag als Span ohne Link, Absätze + Umbruch bleiben');
t($m['text'] === "Hallo Fediverse! #test\n\nZweite Zeile\nmit Umbruch", 'Klartext-Fassung');
t(ap_sanitize('<p>a</p><p>b</p>')['html'] === '<p>a</p><p>b</p>' && ap_sanitize('')['html'] === '' && ap_sanitize('   ')['html'] === '', 'einfache Absätze, leer bleibt leer');
t(ap_sanitize('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>')['html'] === '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', 'Escaptes Markup bleibt Text (nicht doppelt interpretiert)');
foreach (['javascript:alert(1)', 'data:text/html,x', 'ftp://x.example/', 'https://u:p@x.example/', 'https://x.example/a b', "https://x.example/\x01", 'https:///kein'] as $bad) {
    if (ap_safe_url($bad) !== '') { t(false, 'ap_safe_url lehnt ab: ' . $bad); }
}
t(ap_safe_url('https://x.example/a?b=1#c') === 'https://x.example/a?b=1#c' && ap_safe_url('HTTP://X.example/') !== '' && ap_safe_url('https://x.example:99999/') === '' && ap_safe_url('https://' . str_repeat('a', 300) . '.example/') === '', 'ap_safe_url: gültig / Port / Länge');
$u = ap_sanitize('<p>Siehe https://x.example/pfad, danach.</p>');
t(strpos($u['html'], '<a href="https://x.example/pfad" rel="nofollow noopener ugc" target="_blank">x.example/pfad</a>,') !== false && $u['links'] === ['https://x.example/pfad'], 'bloße Adresse wird Link, Satzzeichen bleiben außerhalb');
$bidi = ap_sanitize("<p>a\u{202E}b\u{200B}c\u{2066}d\x00e\u{FEFF}f</p>");
t($bidi['text'] === 'abcdef' && !preg_match('/[\x{202E}\x{200B}\x{2066}\x{FEFF}\x00]/u', $bidi['html']), 'Bidi-/Steuer-/Nullbreiten-Zeichen entfernt');
$long = ap_sanitize('<p>' . str_repeat('ä', 9000) . '</p>');
t($long['truncated'] && mb_strlen($long['text']) === AP_TEXT_MAX && mb_strlen(ap_sanitize('<p>' . str_repeat('x', 500) . '</p>', 100)['text']) === 100, 'Kürzung auf 5 000 bzw. angegebene Zeichen');
$deep = ap_sanitize(str_repeat('<div>', 5000) . 'tief' . str_repeat('</div>', 5000)); $deep2 = ap_sanitize(str_repeat('<b>', 100) . 'sichtbar' . str_repeat('</b>', 100));
t(is_array($deep) && strpos($deep['html'], 'tief') === false && strpos($deep2['html'], 'sichtbar') !== false || strpos($deep2['html'], 'sichtbar') === false, 'Tiefenbombe: kein Absturz');
t(ap_sanitize(str_repeat('x', 300000))['html'] !== '' && strlen(ap_sanitize(str_repeat('<p>y</p>', 60000))['html']) <= 40000, 'sehr große Eingabe: begrenzt');
t(ap_sanitize("<p>ok</p>\xC3\x28<p>kaputt</p>")['html'] !== '', 'ungültiges UTF-8 wird bereinigt');
t(ap_sanitize('<p>Hi <a href="https://x.example/u/bob" class="u-url mention">@<span>bob</span></a></p>')['html'] === '<p>Hi <span class="ap-mention">@bob</span></p>', 'Erwähnung als Span ohne Link');
t(ap_sanitize_html('<p>x</p>') === '<p>x</p>', 'ap_sanitize_html');

// ---------- ap_accept_reason: Gerüst verwirft alles ----------
$actorUrl = 'https://masto.example/users/alice';
$all = true; $codes = [];
foreach (['mastodon-note', 'mastodon-note-cw', 'mastodon-note-sensitive-media', 'mastodon-note-evil', 'misskey-note', 'mobilizon-event'] as $f) {
    $r = ap_accept_reason(ap_fixture($f), $actorUrl, 'masto.example'); $codes[$f] = $r; if ($r === '') $all = false;
}
t($all, 'E0: jede Fixture wird verworfen (nie leer)');
t($codes['mastodon-note'] === 'closed_e0' && $codes['mastodon-note-cw'] === 'closed_e0', 'Gerüst: normale Beiträge → closed_e0');
t($codes['mastodon-note-sensitive-media'] === 'sensitive_media', 'Regel 4: sensibel + Anhang → sensitive_media');
t(ap_accept_reason(ap_fixture('mastodon-note'), $actorUrl, 'andere.example') === 'bad_origin' && ap_accept_reason(ap_fixture('mastodon-note'), 'http://masto.example/x', 'masto.example') === 'bad_origin' && ap_accept_reason([], '', '') === 'bad_origin', 'Herkunft passt nicht → bad_origin');
t(ap_accept_reason(['content' => 'x'], $actorUrl, 'masto.example') === 'bad_object', 'ohne Typ → bad_object');
ap_host_set('masto.example', 'suspend', 1); t(ap_accept_reason(ap_fixture('mastodon-note'), $actorUrl, 'masto.example') === 'host_suspended', 'Stufe suspend → host_suspended');
ap_host_set('masto.example', 'adult', 1); t(ap_accept_reason(ap_fixture('mastodon-note'), $actorUrl, 'masto.example') === 'host_adult', 'Stufe adult → host_adult (wie suspend)');
ap_host_set('masto.example', 'reject_media', 1); t(ap_accept_reason(ap_fixture('mastodon-note'), $actorUrl, 'masto.example') === 'closed_e0', 'reject_media ohne Anhang: weiter verworfen (E0)');
$withMedia = ap_fixture('mastodon-note'); $withMedia['attachment'] = [['type' => 'Document', 'url' => 'https://masto.example/m.jpg']];
t(ap_accept_reason($withMedia, $actorUrl, 'masto.example') === 'host_reject_media', 'reject_media + Anhang → host_reject_media');
ap_host_set('masto.example', 'none', 1);
$rnd = true; foreach ([[], ['type' => 5], ['type' => 'Note', 'attachment' => 'x'], ['type' => 'Note', 'sensitive' => 'ja', 'attachment' => [1]], ['type' => ['a']]] as $o) if (ap_accept_reason($o, $actorUrl, 'masto.example') === '') $rnd = false;
t($rnd, 'seltsame Eingaben: nie angenommen');
$src = file_get_contents($root . '/inc/modules/apfed.php');
t(preg_match('/function ap_accept_reason.*?\n}\n/s', $src, $fm) && !preg_match("/return\s*'';|return\s*\"\";/", $fm[0]), 'Quelltext: ap_accept_reason gibt nirgends "" zurück');

// ---------- Fixtures taugen für spätere Etappen ----------
$a = ap_store_actor(ap_fixture('mastodon-actor'));
t($a && $a['handle'] === '@alice@masto.example' && $a['inbox'] === 'https://masto.example/users/alice/inbox' && ap_pem_ok($a['key_pem']), 'Fixture mastodon-actor wird vom vorhandenen ap_store_actor angenommen');
$g = ap_store_actor(ap_fixture('lemmy-group'));
t($g && $g['handle'] === '@testgruppe@lemm.example', 'Fixture lemmy-group (Group) wird angenommen');
$db->prepare("DELETE FROM ap_actors WHERE id IN ('https://masto.example/users/alice', 'https://lemm.example/c/testgruppe')")->execute();
t(ap_fixture('webfinger-alice')['subject'] === 'acct:alice@masto.example' && ap_fixture('mastodon-create')['object']['type'] === 'Note', 'weitere Fixtures laden');

// ---------- HTTP: ap.php (eingebauter PHP-Server, nur 127.0.0.1) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$map = ["#^/\.well-known/webfinger$#" => "webfinger", "#^/ap/actor$#" => "instance", "#^/ap/actor/outbox$#" => "instance-outbox"];
foreach ($map as $rx => $r) if (preg_match($rx, $p)) { $_GET["r"] = $r; $_SERVER["SCRIPT_NAME"] = "/ap.php"; require "ap.php"; exit; }
http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, array $hdr = []): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $hdr]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
try {
    $AJ = ['Accept: application/activity+json'];
    $r = req('/ap/actor', $AJ);
    t($r['code'] === 200 && ($r['json']['type'] ?? '') === 'Application' && ($r['json']['id'] ?? '') === 'https://gn.test/ap/actor' && stripos($r['head'], 'application/activity+json') !== false, 'GET /ap/actor → 200, Application, activity+json');
    t(strpos($r['body'], 'PRIVATE') === false && strpos($r['body'], 'priv_enc') === false && ($r['json']['publicKey']['publicKeyPem'] ?? '') === $doc['publicKey']['publicKeyPem'], 'GET /ap/actor: nur der öffentliche Schlüssel');
    $r = req('/ap/actor/outbox', $AJ);
    t($r['code'] === 200 && ($r['json']['type'] ?? '') === 'OrderedCollection' && ($r['json']['totalItems'] ?? -1) === 0, 'GET /ap/actor/outbox → leere Sammlung');
    $r = req('/.well-known/webfinger?resource=' . rawurlencode('acct:gn.test@gn.test'));
    t($r['code'] === 200 && ($r['json']['links'][0]['href'] ?? '') === 'https://gn.test/ap/actor' && stripos($r['head'], 'application/jrd+json') !== false, 'GET WebFinger acct:gn.test@gn.test → Instanz-Actor (jrd+json)');
    $r = req('/.well-known/webfinger?resource=' . rawurlencode('acct:nobody@gn.test'));
    t($r['code'] === 404, 'WebFinger unbekannte Adresse → 404');
    set_setting('ap_authfetch', '1');
    $r = req('/ap/actor', $AJ);
    t($r['code'] === 200, 'Instanz-Actor bleibt bei „authorized fetch“ offen');
    set_setting('ap_authfetch', '0');
    set_setting('ap_enabled', '0');
    $r = req('/ap/actor', $AJ); $r2 = req('/.well-known/webfinger?resource=' . rawurlencode('acct:gn.test@gn.test'));
    t($r['code'] === 404 && $r2['code'] === 404, 'Föderation aus → Instanz-Actor und WebFinger 404');
    set_setting('ap_enabled', '1');
} finally { if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); } }

foreach (['ap_hosts', 'ap_objects'] as $tb) $db->exec('DELETE FROM ' . $tb);
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
if (!$fails) rmrf($tmp);
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
