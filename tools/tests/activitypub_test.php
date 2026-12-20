<?php
/**
 * Tests für 9.2 Fediverse / ActivityPub (ap.php, inc/modules/activitypub.php) – nur Testdaten und Mocks, nie echte Fediverse-Server.
 *   php tools/tests/activitypub_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/activitypub_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Fremde Server werden über $GLOBALS['__ap_http'] (Antworten) und $GLOBALS['__ap_resolve'] (DNS) nachgebildet – der SSRF-Schutz läuft dabei echt.
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnap-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/me.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/activitypub.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $v = vrc_db();
me_schema(); ap_schema();
set_setting('ap_enabled', '1'); set_setting('ap_base', 'https://gn.test');
$niBase = ap_nodeinfo()['usage']['users']['total'];   // MySQL-Testdatenbank: Profile früherer Läufe zählen mit
set_setting('ap_enabled', '1'); set_setting('ap_base', 'https://gn.test'); set_setting('ap_authfetch', '0');
const HOST = 'gn.test';
$tag = bin2hex(random_bytes(3));
foreach (['ap_queue', 'ap_followers', 'ap_actors', 'ap_seen', 'ap_reactions', 'ap_blocks', 'ap_sent', 'ap_rate', 'ap_keys'] as $tb) $db->exec('DELETE FROM ' . $tb);   // MySQL-Testdatenbank bleibt bestehen

// ---------- Testkonten (keine echten Konten) ----------
$role = (function () use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['ApT' . $tag]); return (int)$db->lastInsertId(); })();
$mk = function (string $p) use ($tag, $role): array { $u = auth_create($p . $tag, 'Test-Passwort-123!', $role, ucfirst($p) . ' Test'); return [$u, $p . '-' . $tag, 'usr_' . substr(hash('sha256', $p . $tag), 0, 8) . '-1111-2222-3333-' . substr(hash('sha256', $p . $tag), 8, 12)]; };
[$A, $slugA, $vrcA] = $mk('anna'); [$B, $slugB, $vrcB] = $mk('bea'); [$C, $slugC, $vrcC] = $mk('cleo'); [$D, $slugD, $vrcD] = $mk('dora');
foreach ([[$A, $vrcA], [$B, $vrcB], [$C, $vrcC], [$D, $vrcD]] as [$u, $vid]) $v->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$u, $vid, 'VR' . $u, '', time()]);
me_profile_save($A, ['public' => 1, 'slug' => $slugA, 'bio' => "Hallo <b>Welt</b>\nZeile 2", 'links' => 'https://example.org/a http://unsicher.example', 'pub' => ['since', 'bio', 'links']]);
me_profile_save($B, ['public' => 0, 'slug' => $slugB, 'bio' => 'privat']);
me_profile_save($C, ['public' => 1, 'slug' => $slugC, 'bio' => 'gesperrt']);
me_profile_save($D, ['public' => 1, 'slug' => $slugD, 'bio' => 'Dora', 'pub' => ['bio', 'vrc_link']]);
t(throws(fn() => ap_set($B, ['on' => 1]), '/öffentliche Profilseite/'), 'ap_set on ohne öffentliches Profil → Fehler');
$v->prepare('DELETE FROM comm_sanctions WHERE vrc_id = ?')->execute([strtolower($vrcC)]);
$v->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, ?, ?, ?)')->execute([strtolower($vrcC), 'Test', 'mod', time()]);   // C: in der Community gesperrt
ap_set($A, ['on' => 1]); ap_set($C, ['on' => 1]); ap_set($D, ['on' => 1]);
$d = me_get($B)['d']; $d['ap_on'] = 1; me_put($B, $d);   // B: Schalter an, aber Profil privat
// 18+-Daten im Nexus-Profil von A – dürfen nirgends auftauchen
$v->prepare('DELETE FROM comm_profiles WHERE vrc_id = ?')->execute([strtolower($vrcA)]);
$v->prepare("INSERT INTO comm_profiles (vrc_id, bio, pronouns, languages, interests, links, theme, avatar, banner, nsfw_bio, updated, facts, nsfw_facts) VALUES (?, '', '', '', '', '[]', '', '', '', 'NSFWBIO18', ?, '{}', '{}')")->execute([strtolower($vrcA), time()]);

function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function clear_rates(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); site_db()->exec('DELETE FROM ap_rate'); }

// ---------- Schema & Schlüssel ----------
t(count(array_intersect(['ap_keys', 'ap_followers', 'ap_actors', 'ap_queue', 'ap_seen', 'ap_reactions', 'ap_blocks', 'ap_sent', 'ap_rate'], db_tables($db))) === 9, 'Tabellen ap_* angelegt (' . $engine . ')');
t(in_array('ap', db_columns($v, 'comm_posts'), true), 'Spalte comm_posts.ap ergänzt');
$ka = ap_key_row($A);
t($ka && (int)$ka['live'] === 1 && strpos($ka['priv_enc'], 'sb1:') === 0 && stripos($ka['priv_enc'], 'PRIVATE') === false, 'Schlüssel erzeugt, privater Teil nur verschlüsselt (secretbox)');
t(strpos(ap_unseal($ka['priv_enc']), 'BEGIN PRIVATE KEY') !== false && (fileperms(DATA_DIR . '/keys/activitypub.key') & 0777) === 0600, 'Server-Schlüssel data/keys/activitypub.key mit 0600, Entschlüsseln klappt');
t(ap_key_row($B) === null && ap_key_row($C) === null, 'privates/gesperrtes Profil: kein Schlüssel, nicht live');

// ---------- Beiträge (Testdaten) ----------
$media = function (string $rating, string $status) use ($v, $vrcA): string { $id = bin2hex(random_bytes(12)); $v->prepare('INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id, strtolower($vrcA), 'image/png', 4, $rating, $status, time()]); @mkdir(DATA_DIR . '/community', 0700, true); file_put_contents(DATA_DIR . '/community/' . $id . '.bin', "\x89PNG"); return $id; };
$post = function (string $author, string $text, array $o = []) use ($v): int {
    $v->prepare('INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, ap) VALUES (?, ?, ?, ?, ?, ?, 0, ?, \'\', ?)')
      ->execute([strtolower($author), $o['rating'] ?? 'sfw', $text, json_encode($o['media'] ?? []), $o['parent'] ?? 0, time() - 100, $o['status'] ?? 'visible', $o['ap'] ?? 1]);
    return (int)$v->lastInsertId();
};
$mOk = $media('sfw', 'ok'); $mNsfw = $media('nsfw', 'ok'); $mPend = $media('sfw', 'pending');
$p1 = $post($vrcA, 'Erster Beitrag https://example.org/x', ['media' => [$mOk]]);
$p2 = $post($vrcA, 'GEHEIM18 nsfw', ['rating' => 'nsfw']);
$p3 = $post($vrcA, 'nicht geteilt', ['ap' => 0]);
$p4 = $post($vrcA, 'mit NSFW-Bild', ['media' => [$mNsfw]]);
$p5 = $post($vrcA, 'Antwort', ['parent' => $p1]);
$p6 = $post($vrcA, 'ausgeblendet', ['status' => 'hidden']);
$p7 = $post($vrcA, 'Triff mich in ' . $vrcA . ' und wrld_' . str_repeat('b', 8) . '-1111-2222-3333-' . str_repeat('c', 12) . ':123~private(' . $vrcA . ')');
$p8 = $post($vrcA, 'Bild wartet', ['media' => [$mPend]]);
$p9 = $post($vrcC, 'von gesperrter Person');
$R = fn($id) => ap_post_reason(ap_post_row($id));
t($R($p1) === '' && $R($p7) === '', 'ap_publishable_post: SFW, sichtbar, geteilt → ja');
t($R($p2) === 'rating' && $R($p3) === 'ap' && $R($p4) === 'media' && $R($p5) === 'parent' && $R($p6) === 'status' && $R($p8) === 'media' && $R($p9) === 'author',
  'ap_publishable_post: NSFW, nicht geteilt, NSFW-Bild, Antwort, ausgeblendet, Bild ungeprüft, gesperrte Person → nein');

// ---------- WebFinger / Actor / Outbox ----------
$wf = ap_webfinger('acct:' . $slugA . '@' . HOST);
t($wf && $wf['subject'] === 'acct:' . $slugA . '@' . HOST && $wf['links'][0]['href'] === 'https://gn.test/ap/u/' . $slugA, 'WebFinger: freigegebene Person');
t(ap_webfinger('acct:' . strtoupper($slugA) . '@GN.TEST') !== null && ap_webfinger('https://gn.test/ap/u/' . $slugA) !== null, 'WebFinger: Groß/klein egal, auch Actor-Adresse als resource');
t(ap_webfinger('acct:' . $slugA . '@fremd.example') === null && ap_webfinger('acct:' . $slugB . '@' . HOST) === null && ap_webfinger('acct:' . $slugC . '@' . HOST) === null && ap_webfinger('acct:gibtsnicht-' . $tag . '@' . HOST) === null,
  'WebFinger: fremder Host, privat, gesperrt, unbekannt → nichts (keine Unterscheidung)');
$locA = ap_local($slugA);
$actor = ap_actor_doc($locA);
$aj = ap_json($actor);
t($actor['type'] === 'Person' && $actor['preferredUsername'] === $slugA && $actor['name'] === 'Anna Test' && $actor['manuallyApprovesFollowers'] === true && $actor['discoverable'] === false, 'Actor: Grundfelder, Folgeanfragen bestätigen (Standard an), nicht auffindbar');
t(strpos($actor['summary'], '&lt;b&gt;Welt&lt;/b&gt;<br>') !== false && strpos($actor['summary'], '<b>') === false, 'Actor: Bio escapt, Zeilenumbruch als <br>');
t(count($actor['attachment']) === 1 && strpos($actor['attachment'][0]['value'], 'https://example.org/a') !== false && strpos($aj, 'unsicher') === false, 'Actor: nur https-Links');
t(preg_match('/^\d{4}-\d\d-\d\dT00:00:00Z$/', (string)$actor['published']) === 1, 'Actor: Mitglied seit nur als Datum');
$ajNoKey = ap_json(array_diff_key($actor, ['publicKey' => 1]));   // der Schlüssel (base64) kann zufällig jede Buchstabenfolge enthalten
t(strpos($ajNoKey, 'usr_') === false && strpos($ajNoKey, 'NSFWBIO18') === false && stripos($ajNoKey, 'nsfw') === false && stripos($ajNoKey, 'verified') === false, 'Actor: keine VRChat-ID, kein nsfw_bio, kein 18+-Status');
$locD = ap_local($slugD);
t(strpos(ap_json(ap_actor_doc($locD)), 'vrchat.com') === false, 'Actor: VRChat-Link auf der Profilseite freigegeben, aber ohne ap_vrchat_link → fehlt');
ap_set($D, ['vrchat_link' => 1]);
$dj = ap_json(ap_actor_doc(ap_local($slugD)));
t(strpos($dj, 'https://vrchat.com/home/user/' . $vrcD) !== false && substr_count($dj, 'usr_') === 1, 'Actor: mit beiden Freigaben nur der VRChat-Profil-Link');
ap_set($D, ['discoverable' => 1, 'approve' => 0]);
$dd = ap_actor_doc(ap_local($slugD));
t($dd['discoverable'] === true && $dd['indexable'] === true && $dd['manuallyApprovesFollowers'] === false, 'Actor: Schalter auffindbar / ohne Bestätigung');
$ob = ap_outbox($locA, null);
$pg = ap_outbox($locA, 'true');
$ids = array_map(fn($x) => $x['object']['id'], $pg['orderedItems']);
t($ob['type'] === 'OrderedCollection' && $ob['first'] === 'https://gn.test/ap/u/' . $slugA . '/outbox?page=true', 'Outbox: OrderedCollection mit first');
t($ids === ['https://gn.test/ap/p/' . $p7, 'https://gn.test/ap/p/' . $p1], 'Outbox: nur föderierbare Beiträge, absteigend ' . json_encode($ids));
$oj = ap_json($pg);
t(strpos($oj, 'GEHEIM18') === false && strpos($oj, $mNsfw) === false && strpos($oj, $mPend) === false && strpos($oj, '/ap/m/' . $mOk) !== false, 'Outbox: kein NSFW-Text, kein NSFW-/ungeprüftes Bild, SFW-Bild über /ap/m/');
t(stripos($oj, 'usr_') === false && stripos($oj, 'wrld_') === false && strpos($oj, '[VRChat-ID]') !== false, 'Outbox: VRChat-IDs und Instanzen aus Beitragstexten entfernt');
$note = ap_note(ap_post_row($p1), $slugA);
t($note['to'] === [AP_PUBLIC] && $note['cc'] === ['https://gn.test/ap/u/' . $slugA . '/followers'] && strpos($note['content'], 'rel="nofollow noopener noreferrer"') !== false && $note['sensitive'] === false, 'Note: öffentlich, cc Follower, Link mit rel=nofollow');
t(ap_note_lookup($p2) === null && ap_note_lookup($p4) === null && ap_note_lookup($p1) !== null, 'Note: 18+-Beitrag nicht abrufbar');
t(ap_media_lookup($mOk) !== null && ap_media_lookup($mNsfw) === null && ap_media_lookup($mPend) === null, 'Bilder: nur SFW-Bilder föderierter Beiträge');
$ni = ap_nodeinfo();
t($ni['software']['name'] === 'ghostnode' && $ni['protocols'] === ['activitypub'] && $ni['usage']['users']['total'] === $niBase + 2 && !isset($ni['usage']['users']['activeMonth']), 'NodeInfo: nur Zahl freigegebener Profile');

// ---------- SSRF-Schutz ----------
$RES = ['remote.example' => ['93.184.216.34'], 'other.example' => ['93.184.216.35'], 'evil.example' => ['10.0.0.5'], 'rebind.example' => ['93.184.216.36', '127.0.0.1'], 'v6.example' => ['2606:4700::1111'], 'v6bad.example' => ['fd00::1']];
$GLOBALS['__ap_resolve'] = fn($h) => $RES[$h] ?? [];
$MOCK = []; $SENT = []; $POSTCODE = 202;
$GLOBALS['__ap_http'] = function ($method, $url, $headers, $body) use (&$MOCK, &$SENT, &$POSTCODE) {
    if ($method === 'POST') { $SENT[] = ['url' => $url, 'headers' => $headers, 'body' => $body]; return ['code' => $POSTCODE, 'headers' => [], 'body' => '']; }
    return $MOCK[$url] ?? ['code' => 404, 'headers' => [], 'body' => ''];
};
$tgt = function (string $u) { try { ap_target($u); return 'ok'; } catch (ApError $e) { return $e->getMessage(); } };
t($tgt('https://remote.example/x') === 'ok' && $tgt('https://v6.example/') === 'ok', 'SSRF: öffentlicher Host (IPv4/IPv6) erlaubt');
t($tgt('http://remote.example/x') !== 'ok' && $tgt('https://remote.example:8443/x') !== 'ok' && $tgt('https://user:pw@remote.example/') !== 'ok', 'SSRF: http://, fremder Port, Zugangsdaten abgelehnt');
foreach (['https://10.0.0.1/', 'https://127.0.0.1/', 'https://[::1]/', 'https://[::ffff:127.0.0.1]/', 'https://169.254.169.254/', 'https://100.64.1.1/', 'https://192.168.1.1/', 'https://localhost/', 'https://evil.example/', 'https://rebind.example/', 'https://v6bad.example/', 'https://intranet/'] as $bad)
    t($tgt($bad) !== 'ok', 'SSRF: ' . $bad . ' abgelehnt');
$MOCK['https://remote.example/redir'] = ['code' => 302, 'headers' => ['location' => 'https://evil.example/geheim'], 'body' => ''];
$MOCK['https://remote.example/redir-ok'] = ['code' => 302, 'headers' => ['location' => '/ziel'], 'body' => ''];
$MOCK['https://remote.example/ziel'] = ['code' => 200, 'headers' => [], 'body' => '{"ok":1}'];
$MOCK['https://remote.example/gross'] = ['code' => 200, 'headers' => [], 'body' => str_repeat('x', AP_FETCH_MAX + 1)];
$MOCK['https://remote.example/r1'] = ['code' => 302, 'headers' => ['location' => 'https://remote.example/r2'], 'body' => ''];
$MOCK['https://remote.example/r2'] = ['code' => 302, 'headers' => ['location' => 'https://remote.example/r3'], 'body' => ''];
$MOCK['https://remote.example/r3'] = ['code' => 302, 'headers' => ['location' => 'https://remote.example/ziel'], 'body' => ''];
$r = ap_http('GET', 'https://remote.example/redir');
t($r['code'] === 0 && $r['error'] === 'interne Adresse', 'SSRF: Weiterleitung auf eine private IP wird neu geprüft und abgelehnt');
t(ap_http('GET', 'https://remote.example/redir-ok')['body'] === '{"ok":1}', 'Weiterleitung auf denselben öffentlichen Host klappt');
t(ap_http('GET', 'https://remote.example/r1')['error'] === 'zu viele Weiterleitungen', 'höchstens 2 Weiterleitungen');
t(ap_http('GET', 'https://remote.example/gross')['error'] === 'Antwort zu groß', 'Antwort über 1 MB wird verworfen');
t(ap_ip_public('93.184.216.34') && ap_ip_public('2606:4700::1111') && !ap_ip_public('198.18.0.1') && !ap_ip_public('fe80::1') && !ap_ip_public('64:ff9b::a00:1'), 'ap_ip_public: öffentlich/benchmark/link-local/NAT64');
$GLOBALS['__ap_http'] = null; unset($GLOBALS['__ap_http']);
t(ap_http('GET', 'https://127.0.0.1:443/')['error'] === 'interne Adresse', 'echter cURL-Weg: Loopback wird vor dem Verbinden abgelehnt');
$GLOBALS['__ap_http'] = function ($method, $url, $headers, $body) use (&$MOCK, &$SENT, &$POSTCODE) {
    if ($method === 'POST') { $SENT[] = ['url' => $url, 'headers' => $headers, 'body' => $body]; return ['code' => $POSTCODE, 'headers' => [], 'body' => '']; }
    return $MOCK[$url] ?? ['code' => 404, 'headers' => [], 'body' => ''];
};

// ---------- Fremde Mock-Actors mit Testschlüsseln ----------
$keys = [];
$person = function (string $name, string $host = 'remote.example') use (&$MOCK, &$keys) {
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($k, $priv);
    $id = 'https://' . $host . '/users/' . $name;
    $keys[$id] = $priv;
    $MOCK[$id] = ['code' => 200, 'headers' => [], 'body' => json_encode(['@context' => AP_CONTEXT, 'id' => $id, 'type' => 'Person', 'preferredUsername' => $name, 'name' => '<script>x</script>' . ucfirst($name),
        'inbox' => $id . '/inbox', 'endpoints' => ['sharedInbox' => 'https://' . $host . '/inbox'], 'publicKey' => ['id' => $id . '#main-key', 'owner' => $id, 'publicKeyPem' => openssl_pkey_get_details($k)['key']]])];
    return $id;
};
$bob = $person('bob'); $eve = $person('eve'); $carl = $person('carl'); $olga = $person('olga', 'other.example');
/** signierte Inbox-Anfrage bauen → [target, Kopfzeilen (klein)] */
function signed(string $priv, string $keyId, string $path, string $body, array $o = []): array {
    $date = gmdate('D, d M Y H:i:s', $o['time'] ?? time()) . ' GMT';
    $h = ['host' => $o['host'] ?? HOST, 'date' => $date, 'digest' => 'SHA-256=' . base64_encode(hash('sha256', $o['digest_body'] ?? $body, true)), 'content-type' => 'application/activity+json'];
    $list = $o['headers'] ?? ['(request-target)', 'host', 'date', 'digest', 'content-type'];
    $lines = [];
    foreach ($list as $x) $lines[] = $x === '(request-target)' ? '(request-target): post ' . $path : $x . ': ' . $h[$x];
    openssl_sign(implode("\n", $lines), $sig, $priv, OPENSSL_ALGO_SHA256);
    $h['signature'] = 'keyId="' . $keyId . '",algorithm="' . ($o['alg'] ?? 'rsa-sha256') . '",headers="' . implode(' ', $list) . '",signature="' . base64_encode($sig) . '"';
    if (isset($o['ct'])) $h['content-type'] = $o['ct'];
    return $h;
}
$inbox = function (string $actor, array $act, array $o = [], ?string $slug = null) use (&$keys) {
    clear_rates();
    $act += ['@context' => AP_CONTEXT[0], 'id' => $actor . '#act-' . bin2hex(random_bytes(6)), 'actor' => $actor];
    $body = $o['body'] ?? json_encode($act);
    $path = $slug !== null ? '/ap/u/' . $slug . '/inbox' : '/ap/inbox';
    $h = signed($o['priv'] ?? $keys[$o['signer'] ?? $actor], $o['keyId'] ?? (($o['signer'] ?? $actor) . '#main-key'), $o['path'] ?? $path, $body, $o);
    return [ap_inbox('POST', $path, $h, $body, $slug, '127.0.0.1')[0], $act];
};
$actA = 'https://gn.test/ap/u/' . $slugA; $actD = 'https://gn.test/ap/u/' . $slugD;
$fol = function (int $uid, string $actor) { $st = site_db()->prepare('SELECT state FROM ap_followers WHERE user_id = ? AND actor = ?'); $st->execute([$uid, $actor]); $r = $st->fetchColumn(); $st->closeCursor(); return $r; };
$queue = function (int $uid, string $kind = '') { $st = site_db()->prepare('SELECT * FROM ap_queue WHERE user_id = ?' . ($kind !== '' ? ' AND kind = ?' : '') . ' ORDER BY id'); $st->execute($kind !== '' ? [$uid, $kind] : [$uid]); return $st->fetchAll(PDO::FETCH_ASSOC); };

// ---------- Inbox: Signatur ----------
[$c, $f1] = $inbox($bob, ['type' => 'Follow', 'object' => $actA]);
t($c === 202 && $fol($A, $bob) === 'pending', 'Follow mit gültiger Signatur → 202, Anfrage wartet auf Bestätigung');
$st = $db->prepare('SELECT name, handle FROM ap_followers WHERE actor = ?'); $st->execute([$bob]); $fr = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
t($fr['name'] === 'xBob' && $fr['handle'] === '@bob@remote.example', 'fremder Name als reiner Text (ohne HTML), Handle aus dem Actor ' . json_encode($fr));
t(!$queue($A, 'accept'), 'mit Bestätigung: noch kein Accept');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['digest_body' => 'anderer Inhalt'])[0] === 401, 'falscher Digest → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['time' => time() - 13 * 3600])[0] === 401, 'Datum älter als 12 h → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['time' => time() + 13 * 3600])[0] === 401, 'Datum mehr als 12 h in der Zukunft → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['keyId' => $olga . '#main-key', 'signer' => $olga])[0] === 401, 'keyId-Host ≠ Actor-Host → 401');
t($inbox($bob, ['type' => 'Follow', 'object' => $actA], ['signer' => $eve])[0] === 401, 'Schlüssel gehört einem anderen Actor (Owner ≠ Actor) → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['headers' => ['(request-target)', 'host', 'date']])[0] === 401, 'Signatur ohne digest → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['headers' => ['(request-target)', 'date', 'digest']])[0] === 401, 'Signatur ohne host → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['host' => 'anderer.example'])[0] === 401, 'für einen anderen Server signiert (Host) → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['path' => '/ap/u/andere/inbox'])[0] === 401, 'anderes (request-target) → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['alg' => 'hmac-sha256'])[0] === 401, 'unbekannter Algorithmus → 401');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['ct' => 'text/plain'])[0] === 415, 'falscher Content-Type → 415');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA, 'pad' => str_repeat('x', AP_MAX_BODY)])[0] === 413, 'mehr als 256 KB → 413');
t($fol($A, $eve) === false, 'keine der abgelehnten Anfragen hat etwas gespeichert');
t($inbox($eve, ['type' => 'Follow', 'object' => $actA], ['alg' => 'hs2019'])[0] === 202 && $fol($A, $eve) === 'pending', 'hs2019 wird akzeptiert');
// Wiederholung derselben Aktivität: kein zweites Mal verarbeiten
$db->prepare('DELETE FROM ap_followers WHERE actor = ?')->execute([$bob]);
clear_rates();
$bodyF = json_encode($f1);
$h = signed($keys[$bob], $bob . '#main-key', '/ap/inbox', $bodyF);
t(ap_inbox('POST', '/ap/inbox', $h, $bodyF, null, '127.0.0.1')[0] === 202 && $fol($A, $bob) === false, 'Wiederholung (gleiche Aktivitäts-ID) → 202, aber nicht erneut verarbeitet');
t($inbox($bob, ['type' => 'Follow', 'object' => $actA, 'id' => 'https://anderer.example/x'])[0] === 400, 'Aktivitäts-ID auf fremdem Host → 400');
// Schlüsselwechsel: zwischengespeicherter Schlüssel passt nicht mehr → einmal frisch holen
$k2 = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($k2, $priv2);
$doc = json_decode($MOCK[$carl]['body'], true); $doc['publicKey']['publicKeyPem'] = openssl_pkey_get_details($k2)['key']; $MOCK[$carl]['body'] = json_encode($doc);
$inbox($carl, ['type' => 'Like', 'object' => 'https://gn.test/ap/p/' . $p1]);   // alter Schlüssel noch im Zwischenspeicher? (erster Abruf holt schon den neuen)
$keys[$carl] = $priv2;
t($inbox($carl, ['type' => 'Like', 'object' => 'https://gn.test/ap/p/' . $p7])[0] === 202, 'neuer Schlüssel wird nach Fehlschlag frisch geholt');

// ---------- Follow-Abläufe ----------
[$c] = $inbox($bob, ['type' => 'Follow', 'object' => $actA]);
$r = ap_follower_act($A, $bob, 'accept');
$acc = $queue($A, 'accept');
t($fol($A, $bob) === 'accepted' && count($acc) === 1 && $acc[0]['target_inbox'] === $bob . '/inbox', 'Anfrage annehmen → Accept an die persönliche Inbox');
$ab = json_decode($acc[0]['body'], true);
t($ab['type'] === 'Accept' && $ab['actor'] === $actA && $ab['object']['type'] === 'Follow' && $ab['object']['actor'] === $bob, 'Accept enthält das Follow');
[$c] = $inbox($carl, ['type' => 'Follow', 'object' => $actD]);
t($fol($D, $carl) === 'accepted' && count($queue($D, 'accept')) === 1, 'ohne Bestätigung (Schalter aus) → sofort Accept');
$inbox($carl, ['type' => 'Undo', 'object' => ['type' => 'Follow', 'actor' => $carl, 'object' => $actD]]);
t($fol($D, $carl) === false, 'Undo Follow → Follower entfernt');
$inbox($carl, ['type' => 'Follow', 'object' => $actD]);
$inbox($carl, ['type' => 'Block', 'object' => $actD]);
t($fol($D, $carl) === false, 'Block → Follower entfernt');
ap_block_add('domain', 'other.example', 0, 'Spam-Test');
t($inbox($olga, ['type' => 'Follow', 'object' => $actA])[0] === 403 && $fol($A, $olga) === false, 'Domain-Sperre (Admin) → 403');
ap_block_remove('domain', 'other.example', 0);
ap_follower_act($A, $eve, 'block_actor');
t($fol($A, $eve) === false && count($queue($A, 'reject')) === 1, 'eigene Sperre: Follower weg + Reject');
$inbox($eve, ['type' => 'Follow', 'object' => $actA]);
t($fol($A, $eve) === false && count($queue($A, 'reject')) === 2, 'gesperrter Actor folgt erneut → Reject');
t($inbox($bob, ['type' => 'Follow', 'object' => 'https://gn.test/ap/u/' . $slugB])[0] === 202 && $fol($B, $bob) === false, 'Follow auf privates Profil → nichts gespeichert');
t($inbox($bob, ['type' => 'Follow', 'object' => $actA], [], $slugB)[0] === 404, 'persönliche Inbox einer nicht freigegebenen Person → 404');
// Obergrenze 5000
$db->beginTransaction();
$ins = $db->prepare("INSERT INTO ap_followers (user_id, actor, inbox, shared_inbox, name, handle, state, follow_id, created) VALUES (?, ?, ?, '', '', '', 'accepted', '', ?)");
for ($i = 0; $i < AP_MAX_FOLLOWERS; $i++) $ins->execute([$D, 'https://masse.example/u/' . $i, 'https://masse.example/u/' . $i . '/inbox', time()]);
$db->commit();
$rj = count($queue($D, 'reject'));
$inbox($carl, ['type' => 'Follow', 'object' => $actD]);
t($fol($D, $carl) === false && count($queue($D, 'reject')) === $rj + 1, 'Follower-Obergrenze 5000 → Reject');
$db->prepare("DELETE FROM ap_followers WHERE user_id = ? AND actor LIKE 'https://masse.example/%'")->execute([$D]);
// Reaktionen, Antworten, Meldungen
$inbox($bob, ['type' => 'Like', 'object' => 'https://gn.test/ap/p/' . $p1]);
$inbox($bob, ['type' => 'Like', 'object' => 'https://gn.test/ap/p/' . $p1]);
$inbox($bob, ['type' => 'Announce', 'object' => 'https://gn.test/ap/p/' . $p2]);
$inbox($bob, ['type' => 'Create', 'object' => ['id' => 'https://remote.example/notes/1', 'type' => 'Note', 'inReplyTo' => 'https://gn.test/ap/p/' . $p1, 'content' => 'FREMDERTEXT']]);
$rc = $db->prepare('SELECT kind, COUNT(*) FROM ap_reactions WHERE post_id = ? GROUP BY kind'); $rc->execute([$p1]); $rk = $rc->fetchAll(PDO::FETCH_KEY_PAIR); $rc = null;
$all = json_encode($db->query('SELECT * FROM ap_reactions')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM ap_actors')->fetchAll(PDO::FETCH_ASSOC));
t((int)($rk['like'] ?? 0) === 1 && (int)($rk['reply'] ?? 0) === 1, 'Like je Actor einmal gezählt, Antwort nur gezählt');
$rj2 = json_encode($db->query('SELECT * FROM ap_reactions')->fetchAll(PDO::FETCH_ASSOC));
t(strpos($all, 'FREMDERTEXT') === false && strpos($rj2, 'remote.example') === false && strpos($rj2, 'bob') === false, 'keine fremden Inhalte gespeichert, Zähler ohne Namen/Adressen');
$cnt = $db->prepare('SELECT COUNT(*) FROM ap_reactions WHERE post_id = ?'); $cnt->execute([$p2]);
t((int)$cnt->fetchColumn() === 0, 'Reaktion auf 18+-Beitrag wird nicht gezählt'); $cnt = null;
$inbox($bob, ['type' => 'Flag', 'object' => [$actA, 'https://gn.test/ap/p/' . $p1], 'content' => str_repeat('Spam ', 300)]);
$rep = $v->prepare("SELECT reporter, reason FROM comm_reports WHERE post_id = ? AND reporter LIKE 'ap:%'"); $rep->execute([$p1]); $rp = $rep->fetch(PDO::FETCH_ASSOC); $rep = null;
t($rp && $rp['reporter'] === 'ap:remote.example' && mb_strlen($rp['reason']) <= 500 && strpos($rp['reason'], '[Fediverse: remote.example]') === 0, 'Flag → Meldung in der Moderations-Warteschlange (Absender-Domain, max. 500 Zeichen)');
$inbox($bob, ['type' => 'Update', 'object' => ['id' => $bob, 'type' => 'Person', 'name' => 'Gefälscht']]);
$st = $db->prepare('SELECT name FROM ap_followers WHERE actor = ?'); $st->execute([$bob]); $nm = $st->fetchColumn(); $st = null;
t($nm === 'xBob', 'Update(Person): Name wird frisch beim Absender geholt, nicht aus dem mitgeschickten Inhalt');

// ---------- Zustellung ----------
$SENT = [];
$POSTCODE = 202;
$res = ap_task();
$toBob = array_values(array_filter($SENT, fn($s) => $s['url'] === $bob . '/inbox'));
t(!$queue($A) && $toBob, 'Aufgabe stellt zu und leert die Warteschlange (' . $res . ')');
$hd = []; foreach ($toBob[0]['headers'] as $l) { [$k, $val] = explode(': ', $l, 2); $hd[strtolower($k)] = $val; }
$sp = ap_sig_parse($hd['signature']);
$str = '(request-target): post /users/bob/inbox' . "\nhost: remote.example\ndate: " . $hd['date'] . "\ndigest: " . $hd['digest'] . "\ncontent-type: application/activity+json";
t($sp['keyid'] === $actA . '#main-key' && $sp['headers'] === '(request-target) host date digest content-type' && openssl_verify($str, base64_decode($sp['signature']), $ka['pub_pem'], OPENSSL_ALGO_SHA256) === 1, 'ausgehend: rsa-sha256 über (request-target) host date digest content-type, mit eigenem Schlüssel prüfbar');
t($hd['digest'] === 'SHA-256=' . base64_encode(hash('sha256', $toBob[0]['body'], true)), 'ausgehend: Digest passt zum Inhalt');
// neuer Beitrag (automatisch teilen an) → Create an die geteilte Inbox
ap_set($A, ['posts_auto' => 1]);
$SENT = []; ap_task();
$px = $post($vrcA, 'Neuer Beitrag', ['ap' => 0]);
ap_post_created($px);
$cr = $queue($A, 'create');
t(count($cr) === 1 && $cr[0]['target_inbox'] === 'https://remote.example/inbox' && json_decode($cr[0]['body'], true)['object']['id'] === 'https://gn.test/ap/p/' . $px, 'neuer Beitrag → Create an die geteilte Inbox (je Ziel einmal)');
$pn = $post($vrcA, 'GEHEIM18 neu', ['rating' => 'nsfw', 'ap' => 0]);
ap_post_created($pn);
t(count($queue($A, 'create')) === 1 && ap_post_row($pn)['ap'] == 0, 'neuer 18+-Beitrag → nichts geteilt, nichts zugestellt');
t(throws(fn() => ap_post_share($A, $pn, true), '/18\+/'), 'ap_post_share: 18+-Beitrag → Fehler');
$v->prepare("UPDATE comm_posts SET rating = 'nsfw' WHERE id = ?")->execute([$px]);   // Moderation stuft um
ap_post_changed($px);
$dl = $queue($A, 'delete');
t(count($dl) === 1 && json_decode($dl[0]['body'], true)['object'] === ['id' => 'https://gn.test/ap/p/' . $px, 'type' => 'Tombstone'], 'auf 18+ umgestuft → sofort Delete (Tombstone)');
$py = $post($vrcA, 'Wird ausgeblendet', ['ap' => 0]); ap_post_created($py);
$v->prepare("UPDATE comm_posts SET status = 'hidden' WHERE id = ?")->execute([$py]);   // ohne Haken – der Abgleich der Aufgabe findet es
ap_task();
t(count(array_filter($SENT, fn($s) => strpos($s['body'], '"Delete"') !== false && strpos($s['body'], '/ap/p/' . $py) !== false)) === 1, 'Abgleich in der Aufgabe: ausgeblendeter Beitrag → Delete');
// Fehler → Wiederholung mit Wartezeit, 410 → Follower weg
$pz = $post($vrcA, 'Zielserver kaputt', ['ap' => 0]); ap_post_created($pz);
$POSTCODE = 500; ap_task();
$q = $queue($A, 'create');
t(count($q) === 1 && (int)$q[0]['tries'] === 1 && (int)$q[0]['next_at'] >= time() + 55 && strpos($q[0]['last_error'], '500') !== false, 'HTTP 500 → erneut in 1 min');
$db->prepare('UPDATE ap_queue SET next_at = 0 WHERE id = ?')->execute([$q[0]['id']]); ap_task();
$q = $queue($A, 'create');
t((int)$q[0]['tries'] === 2 && (int)$q[0]['next_at'] >= time() + 295, 'zweiter Fehler → 5 min');
$db->prepare('UPDATE ap_queue SET created = ?, next_at = 0 WHERE id = ?')->execute([time() - AP_GIVE_UP - 1, $q[0]['id']]); ap_task();
t(!$queue($A, 'create'), 'nach 3 Tagen aufgegeben');
$inbox($olga, ['type' => 'Follow', 'object' => $actD]);
$POSTCODE = 410; ap_task(); $POSTCODE = 202;
t($fol($D, $olga) === false, '410 vom Ziel → Follower entfernt');

// ---------- Ausschalten → Delete(Actor) ----------
$inbox($eve, ['type' => 'Undo', 'object' => ['type' => 'Block']]);
ap_block_remove('actor', $eve, $A);
$inbox($eve, ['type' => 'Follow', 'object' => $actA]); ap_follower_act($A, $eve, 'accept');
$pq = $post($vrcA, 'noch in der Warteschlange', ['ap' => 0]); ap_post_created($pq);
t(count($queue($A, 'create')) >= 1 && ap_followers_count($A) === 2, 'vor dem Ausschalten: 2 Follower, Zustellung wartet');
ap_set($A, ['on' => 0]);
$da = $queue($A);
$targets = array_column($da, 'target_inbox'); sort($targets);
t(count($queue($A, 'delete_actor')) === count($da) && $targets === ['https://remote.example/inbox'], 'Ausschalten → nur noch Delete(Actor) an die Follower-Inboxen (geteilte Inbox einmal), ausstehende Zustellungen verworfen');
$dab = json_decode($da[0]['body'], true);
t($dab['type'] === 'Delete' && $dab['object'] === $actA && $dab['actor'] === $actA, 'Delete(Actor): object = actor');
t(ap_webfinger('acct:' . $slugA . '@' . HOST) === null && ap_local($slugA) === null && ap_followers_count($A) === 0, 'danach: WebFinger nichts, Follower entfernt');
$SENT = []; ap_task();
t(count($SENT) === count($da) && !$queue($A), 'Delete(Actor) wird trotz „aus“ zugestellt');
ap_post_changed($p1); ap_post_created($post($vrcA, 'nach dem Ausschalten', ['ap' => 1]));
$SENT = []; ap_task();
t(!$SENT && !$queue($A), 'nach dem Ausschalten keine weiteren Zustellungen');
// Privat-Modus über das Datenschutz-Center, Community-Sperre, Kontolöschung
ap_set($A, ['on' => 1]);
$inbox($bob, ['type' => 'Follow', 'object' => $actA]); ap_follower_act($A, $bob, 'accept'); ap_task();
me_privacy_act($A, 'public_off', []);
t(count($queue($A, 'delete_actor')) === 1 && ap_local($slugA) === null, 'Profil privat (Datenschutz-Center) → sofort Delete(Actor)');
ap_task();
me_profile_save($A, ['public' => 1, 'slug' => $slugA, 'bio' => 'wieder da', 'pub' => ['bio']]);
t(ap_local($slugA) !== null && (int)ap_key_row($A)['live'] === 1, 'wieder öffentlich → wieder erreichbar (gleicher Schlüssel)');
$inbox($bob, ['type' => 'Follow', 'object' => $actA]); ap_follower_act($A, $bob, 'accept'); ap_task();
$v->prepare('DELETE FROM comm_sanctions WHERE vrc_id = ?')->execute([strtolower($vrcA)]);
$v->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, ?, ?, ?)')->execute([strtolower($vrcA), 'Test', 'mod', time()]);
$SENT = []; ap_task();
t(count(array_filter($SENT, fn($s) => strpos($s['body'], '"Delete"') !== false && strpos($s['body'], '"object":"' . $actA . '"') !== false)) === 1 && ap_local($slugA) === null, 'Community-Sperre → Abgleich schickt Delete(Actor)');
$v->prepare('DELETE FROM comm_sanctions WHERE vrc_id = ?')->execute([strtolower($vrcA)]);
ap_sync_user($A);
$inbox($bob, ['type' => 'Follow', 'object' => $actA]); ap_follower_act($A, $bob, 'accept'); ap_task();
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]); ap_sync_user($A);
t(count($queue($A, 'delete_actor')) === 1, 'Konto deaktiviert → Delete(Actor)');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]); ap_task(); ap_sync_user($A);
$inbox($bob, ['type' => 'Follow', 'object' => $actA]); ap_follower_act($A, $bob, 'accept'); ap_task();
ap_actor_off($A, true);
t((int)ap_key_row($A)['gone'] === 1 && count($queue($A, 'delete_actor')) === 1, 'Konto gelöscht → Delete(Actor), Schlüssel bleibt bis zur Zustellung');
ap_task();
t(ap_key_row($A) === null, 'nach der Zustellung: Schlüssel gelöscht (zuletzt)');

// ---------- App-Schnittstelle ----------
$s = ap_status($D);
t($s['ok'] && $s['enabled_site'] && $s['on'] && $s['handle'] === '@' . $slugD . '@' . HOST && $s['approve'] === false && $s['vrchat_link'] === true && isset($s['followers'], $s['pending']), 'ap_status: Felder für die App');
$fl = ap_followers_list($D, 'accepted');
t(isset($fl['items'], $fl['total']), 'ap_followers: Liste + Anzahl');
t(throws(fn() => ap_post_share($D, $p1, true), '/eigene/'), 'ap_post_share: fremder Beitrag → Fehler');

// ---------- eingebauter PHP-Server: ap.php mit Rewrite-Pfaden ----------
ap_set($A, ['on' => 1]); ap_sync_user($A);
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
file_put_contents($tmp . '/mock.json', json_encode(['resolve' => $RES, 'docs' => $MOCK]));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');
$m = json_decode(file_get_contents(' . var_export($tmp . '/mock.json', true) . '), true);
$GLOBALS["__ap_resolve"] = fn($h) => $m["resolve"][$h] ?? [];
$GLOBALS["__ap_http"] = function ($method, $url) use ($m) { return $method === "POST" ? ["code" => 202] : ($m["docs"][$url] ?? ["code" => 404]); };
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$map = ["#^/\.well-known/webfinger$#" => ["webfinger"], "#^/\.well-known/nodeinfo$#" => ["nodeinfo-links"], "#^/ap/nodeinfo/2\.1$#" => ["nodeinfo"], "#^/ap/inbox$#" => ["inbox"],
  "#^/ap/u/([a-z0-9][a-z0-9_-]{2,23})$#" => ["actor", "n"], "#^/ap/u/([a-z0-9][a-z0-9_-]{2,23})/(outbox|followers|following|inbox)$#" => [null, "n"], "#^/ap/p/([0-9]+)$#" => ["note", "id"], "#^/ap/m/([0-9a-f]{24})$#" => ["media", "id"]];
if (strpos($p, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($p, 13)); echo "ok"; exit; }
if (in_array($p, ["/me.php", "/admin.php"], true)) { $_SERVER["SCRIPT_NAME"] = $p; require ltrim($p, "/"); exit; }
foreach ($map as $rx => $to) if (preg_match($rx, $p, $mm)) { $_GET["r"] = $to[0] ?? $mm[2]; if (isset($to[1])) $_GET[$to[1]] = $mm[1]; $_SERVER["SCRIPT_NAME"] = "/ap.php"; require "ap.php"; exit; }
http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $method, string $path, array $hdr = [], ?string $body = null): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr];
    if ($body !== null) $o[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$AJ = ['Accept: application/activity+json'];
$bodies = '';
try {
    clear_rates();
    $r = req('GET', '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $slugA . '@' . HOST));
    t($r['code'] === 200 && stripos($r['head'], 'application/jrd+json') !== false && stripos($r['head'], 'Access-Control-Allow-Origin: *') !== false && $r['json']['subject'] === 'acct:' . $slugA . '@' . HOST, 'HTTP: WebFinger (jrd+json, CORS)');
    t(req('GET', '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $slugB . '@' . HOST))['code'] === 404, 'HTTP: WebFinger privat → 404');
    $r = req('GET', '/ap/u/' . $slugA, $AJ); $bodies .= $r['body'];
    t($r['code'] === 200 && stripos($r['head'], 'Content-Type: application/activity+json') !== false && stripos($r['head'], 'X-Content-Type-Options: nosniff') !== false && stripos($r['head'], 'max-age=300') !== false && $r['json']['publicKey']['id'] === $actA . '#main-key', 'HTTP: Actor als activity+json, nosniff, Cache 5 min');
    $r = req('GET', '/ap/u/' . $slugA, ['Accept: text/html']);
    t($r['code'] === 302 && preg_match('#Location: https?://[^\s]+/u/' . preg_quote($slugA, '#') . '#i', $r['head']), 'HTTP: Browser → Weiterleitung auf die Profilseite');
    $cb = req('GET', '/ap/u/' . $slugB, $AJ)['code']; $cc = req('GET', '/ap/u/' . $slugC, $AJ)['code'];
    t($cb === 404 && $cc === 404, 'HTTP: Actor privat/gesperrt (nie freigegeben) → 404 ' . $cb . '/' . $cc);
    ap_set($D, ['on' => 0]);
    t(req('GET', '/ap/u/' . $slugD, $AJ)['code'] === 410, 'HTTP: ausgeschaltetes Profil → 410 Gone');
    $r = req('GET', '/ap/u/' . $slugA . '/outbox?page=true', $AJ); $bodies .= $r['body'];
    t($r['code'] === 200 && ($r['json']['type'] ?? '') === 'OrderedCollectionPage', 'HTTP: Outbox-Seite');
    $r = req('GET', '/ap/u/' . $slugA . '/followers', $AJ);
    t($r['code'] === 200 && isset($r['json']['totalItems']) && !isset($r['json']['orderedItems']), 'HTTP: Follower nur als Zahl (Standard)');
    $r = req('GET', '/ap/u/' . $slugA . '/following', $AJ);
    t($r['code'] === 200 && $r['json']['totalItems'] === 0, 'HTTP: following leer');
    $r = req('GET', '/ap/p/' . $p1, $AJ); $bodies .= $r['body'];
    t($r['code'] === 200 && $r['json']['type'] === 'Note', 'HTTP: Note');
    t(req('GET', '/ap/p/' . $p2, $AJ)['code'] === 404 && req('GET', '/ap/m/' . $mNsfw)['code'] === 404, 'HTTP: 18+-Beitrag und NSFW-Bild → 404');
    $r = req('GET', '/ap/m/' . $mOk);
    t($r['code'] === 200 && stripos($r['head'], 'image/png') !== false, 'HTTP: SFW-Bild eines föderierten Beitrags');
    $r = req('GET', '/.well-known/nodeinfo'); $r2 = req('GET', '/ap/nodeinfo/2.1');
    t($r['code'] === 200 && $r['json']['links'][0]['href'] === 'https://gn.test/ap/nodeinfo/2.1' && $r2['json']['version'] === '2.1', 'HTTP: NodeInfo');
    // Inbox über HTTP (Rewrite-Pfad, echte Kopfzeilen)
    clear_rates();
    $act = ['@context' => AP_CONTEXT[0], 'id' => $carl . '#http-' . $tag, 'type' => 'Follow', 'actor' => $carl, 'object' => $actA];
    $body = json_encode($act);
    $h = signed($keys[$carl], $carl . '#main-key', '/ap/u/' . $slugA . '/inbox', $body);
    $hl = []; foreach ($h as $k => $val) $hl[] = ucfirst($k) . ': ' . $val;
    $r = req('POST', '/ap/u/' . $slugA . '/inbox', $hl, $body);
    t($r['code'] === 202 && $fol($A, $carl) === 'pending' && stripos($r['head'], 'no-store') !== false, 'HTTP: signiertes Follow an die persönliche Inbox → 202 (' . $r['code'] . ' ' . var_export($fol($A, $carl), true) . ')');
    $r = req('POST', '/ap/u/' . $slugA . '/inbox', $hl, $body);
    t($r['code'] === 202, 'HTTP: gleiche Anfrage noch einmal → 202 (Wiederholungsschutz)');
    $hl2 = $hl; $hl2[] = 'Date: ' . gmdate('D, d M Y H:i:s', time() - 86400) . ' GMT';
    t(req('POST', '/ap/inbox', array_merge(array_filter($hl, fn($x) => stripos($x, 'Date:') !== 0), ['Date: ' . gmdate('D, d M Y H:i:s', time() - 86400) . ' GMT']), $body)['code'] === 401, 'HTTP: veraltetes Datum → 401');
    t(req('GET', '/ap/inbox')['code'] === 405, 'HTTP: Inbox nur POST');
    // Authorized fetch
    set_setting('ap_authfetch', '1');
    t(req('GET', '/ap/u/' . $slugA . '/outbox', $AJ)['code'] === 401 && req('GET', '/ap/u/' . $slugA, $AJ)['code'] === 200, 'Authorized fetch: Outbox nur signiert, Actor bleibt offen');
    set_setting('ap_authfetch', '0');
    // global aus
    set_setting('ap_enabled', '0');
    t(req('GET', '/ap/u/' . $slugA, $AJ)['code'] === 404 && req('GET', '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $slugA . '@' . HOST))['code'] === 404, 'global aus → alles 404');
    set_setting('ap_enabled', '1');
    // Seiten: Mein Bereich → Fediverse und Admin → System (Karte)
    $owner = auth_create('own' . $tag, 'Test-Passwort-123!', (function () use ($db, $tag) { $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, 1)')->execute(['ApO' . $tag]); return (int)$db->lastInsertId(); })(), 'Owner');
    $jar = function (int $uid) use ($tmp) { $j = $tmp . '/jar' . $uid; @unlink($j); $ch = curl_init('http://127.0.0.1:' . $GLOBALS['port'] . '/__testlogin/' . $uid); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $j, CURLOPT_COOKIEFILE => $j]); curl_exec($ch); curl_close($ch); return $j; };
    $page = function (string $path, string $j, ?array $post = null) { $ch = curl_init('http://127.0.0.1:' . $GLOBALS['port'] . $path); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $j, CURLOPT_COOKIEFILE => $j, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => array_merge(['Origin: http://127.0.0.1:' . $GLOBALS['port']], (require_once __DIR__ . '/_csrf.php') ? test_csrf_hdr($j) : [])]);
        if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]); $b = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return [$c, $b]; };
    $ja = $jar($A);
    [$c, $b] = $page('/me.php?tab=fedi', $ja);
    t($c === 200 && strpos($b, '@' . $slugA . '@' . HOST) !== false && strpos($b, 'Fremde Server können Kopien behalten') !== false && strpos($b, 'xCarl') !== false && strpos($b, '<script>x') === false, 'Mein Bereich → Fediverse: Adresse, ehrlicher Hinweis, Anfrage (Text bereinigt)');
    [$c] = $page('/me.php', $ja, ['tab' => 'fedi', 'action' => 'ap_follower', 'do' => 'accept', 'actor' => $carl]);
    t($c === 200 && $fol($A, $carl) === 'accepted', 'Mein Bereich: Anfrage annehmen');
    [$c] = $page('/me.php', $ja, ['tab' => 'fedi', 'action' => 'ap_set', 'on' => '1', 'approve' => '1']);
    t($c === 200 && ap_prefs($A)['on'] && !ap_prefs($A)['posts_auto'], 'Mein Bereich: Schalter speichern (nicht angehakt = aus)');
    $jo = $jar($owner);
    [$c, $b] = $page('/admin.php?tab=system&k=foederation', $jo);
    t($c === 200 && strpos($b, 'id="activitypub"') !== false && strpos($b, '@' . $slugA) !== false && strpos($b, 'Gesperrte Instanzen') !== false, 'Admin → System: Karte Fediverse mit Personen und Sperrliste');
    [$c] = $page('/admin.php', $jo, ['tab' => 'system', 'action' => 'ap_save', 'do' => 'block', 'value' => 'spam.example', 'reason' => 'Test']);
    $bk = $db->prepare("SELECT COUNT(*) FROM ap_blocks WHERE kind = 'domain' AND value = 'spam.example' AND user_id = 0"); $bk->execute(); $bn = (int)$bk->fetchColumn(); $bk = null;
    t($bn === 1, 'Admin: Domain sperren');
    [$c] = $page('/admin.php', $ja, ['tab' => 'system', 'action' => 'ap_save', 'do' => 'toggle']);
    t(ap_enabled(), 'Admin-Aktion ohne Inhaber-Rechte ändert nichts');
    // Ratenbegrenzung (60/min je IP)
    clear_rates();
    $codes = []; for ($i = 0; $i < 125; $i++) $codes[] = req('GET', '/ap/u/' . $slugA, $AJ)['code'];
    t(in_array(429, $codes, true) && $codes[0] === 200, 'Ratenbegrenzung (60/min je IP) → 429');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . implode("\n", preg_grep('/Accepted|Closing|started/', explode("\n", (string)@file_get_contents($tmp . '/srv.log')), PREG_GREP_INVERT)) . "\n";
}

// ---------- 18+ nie: alle Antworten und Zustellungen durchsuchen ----------
$everything = $bodies . json_encode($db->query('SELECT body FROM ap_queue')->fetchAll(PDO::FETCH_COLUMN)) . implode('', array_column($SENT, 'body')) . ap_json(ap_outbox(ap_local($slugA), 'true'));
t(strpos($everything, 'GEHEIM18') === false && strpos($everything, 'NSFWBIO18') === false && strpos($everything, $mNsfw) === false && stripos($everything, 'verified') === false, 'nie 18+: kein NSFW-Text, kein nsfw_bio, kein NSFW-Bild, kein Verified-18+ in Antworten und Zustellungen');
t(stripos($everything, strtolower($vrcA)) === false, 'keine VRChat-ID ohne Freigabe in Antworten und Zustellungen');

function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
if (!$fails) rmrf($tmp);   // Wegwerf-Ordner (bei Fehlern bleibt er zum Nachsehen)
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
