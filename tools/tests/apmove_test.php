<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests (R6b): Rückbau der Webseiten-Föderation – Umzug zu GhostSocials per `Move` (inc/modules/apmove.php, ap.php, activitypub.php, sozapi.php account.alias).
 * Verknüpft → Alias bei GhostSocials, gestaffelter signierter Move, Alt-Antwort (WebFinger + Actor mit movedTo, Inbox nur Undo/Delete, 12 Monate, dann 410);
 * nicht verknüpft → Nachricht + Actor bleibt; ohne Follower → stillgelegt; GhostSocials nicht erreichbar / unbrauchbare Antwort → nichts gesendet.
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, $GLOBALS['sozapi_transport'] (GhostSocials) und $GLOBALS['__ap_http'] (Fediverse) – kein Netz, nie echte Server.
 *   php tools/tests/apmove_test.php < /dev/null                    (SQLite)
 *   php tools/ci/my.php tools/tests/apmove_test.php < /dev/null    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnapmove-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
const SECRET_A = 'AAAAAAAAAA-test-secret-A-0123456789abcdefghijklmnop';
putenv('GN_SOZAPI_ENV=' . $tmp . '/none.env');
putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=' . SECRET_A); putenv('GN_SOZAPI_URL=http://127.0.0.1:18999');
putenv('GN_SOZAPI_KID_PREV'); putenv('GN_SOZAPI_SECRET_PREV');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/me.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/activitypub.php';
require $root . '/inc/modules/sozapi.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function clear_rates(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); site_db()->exec('DELETE FROM ap_rate'); }
const HOST = 'gn.test';
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $v = vrc_db();
me_schema(); ap_schema(); sozapi_cfg(true);
set_setting('ap_enabled', '1'); set_setting('ap_base', 'https://gn.test'); set_setting('ap_authfetch', '0'); set_setting('comm_microblog_frozen', '0');
foreach (['ap_queue', 'ap_followers', 'ap_actors', 'ap_seen', 'ap_reactions', 'ap_blocks', 'ap_sent', 'ap_rate', 'ap_keys', 'ap_move'] as $tb) $db->exec('DELETE FROM ' . $tb);
$tag = bin2hex(random_bytes(3));

// ---------- Testkonten ----------
$role = (function () use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['ApmT' . $tag]); return (int)$db->lastInsertId(); })();
$mk = function (string $p) use ($tag, $role, $v): array {
    $u = auth_create($p . $tag, 'Test-Passwort-123!', $role, ucfirst($p) . ' Test');
    $vid = 'usr_' . substr(hash('sha256', $p . $tag), 0, 8) . '-1111-2222-3333-' . substr(hash('sha256', $p . $tag), 8, 12);
    $v->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$u, $vid, 'VR' . $u, '', time()]);
    me_profile_save($u, ['public' => 1, 'slug' => $p . '-' . $tag, 'bio' => 'Bio ' . $p, 'pub' => ['bio']]);
    ap_set($u, ['on' => 1]);
    return [$u, $p . '-' . $tag, $vid];
};
[$A, $slugA] = $mk('anna'); [$B, $slugB] = $mk('bea'); [$C, $slugC] = $mk('cleo'); [$D, $slugD] = $mk('dora'); [$E, $slugE] = $mk('emil');
$addF = function (int $uid, int $cnt, string $p, string $state = 'accepted') use ($db): void {
    for ($i = 0; $i < $cnt; $i++) {
        $a = 'https://' . $p . $i . '.example/users/u' . $i;
        $db->prepare('INSERT INTO ap_followers (user_id, actor, inbox, shared_inbox, name, handle, state, follow_id, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$uid, $a, $a . '/inbox', 'https://' . $p . $i . '.example/inbox', 'U' . $i, '@u' . $i . '@' . $p . $i . '.example', $state, 'f' . $i, time()]);
    }
};
$addF($A, 85, 'a'); $addF($A, 1, 'ap', 'pending'); $addF($B, 2, 'b'); $addF($D, 2, 'd'); $addF($E, 2, 'e');
$live = fn(int $uid) => (int)$db->query('SELECT live FROM ap_keys WHERE user_id = ' . $uid)->fetchColumn();
$cnt = fn(string $sql) => (int)$db->query($sql)->fetchColumn();

// ---------- Schema ----------
t(AP_SCHEMA === '2' && in_array('ap_move', db_tables($db), true) && setting('ap_schema') === '2', 'Tabelle ap_move (additiv, Schema 2) angelegt (' . $engine . ')');
t(count(array_intersect(['user_id', 'slug', 'state', 'target', 'followers', 'legacy_until', 'notified', 'last_try'], db_columns($db, 'ap_move'))) === 8, 'ap_move: Spalten für Stand, Ziel, Alt-Antwort-Ende, Benachrichtigung');
t(in_array('account.alias', SOZAPI_ACTS_OUT, true) && !sozapi_outgoing_ok('account.alias', ['sub' => '1', 'alias' => 'x', 'op' => 'set']), 'account.alias: erlaubter Aufruf, aber nie über die Warteschlange (nur synchron)');
t(count(array_filter([$A, $B, $C, $D, $E], fn($u) => ap_local_uid($u) !== null)) === 5 && $live($A) === 1, 'alle fünf Test-Actors sind live');

// ---------- Attrappen: GhostSocials (Rails) und Fediverse ----------
$keyTo = fn(string $s) => sozapi_key($s, SOZAPI_CTX_TO_SITE); $keyFrom = fn(string $s) => sozapi_key($s, SOZAPI_CTX_TO_SOZ);
$SOZ = ['calls' => [], 'reply' => [], 'fail' => [], 'badsig' => []];
$GLOBALS['sozapi_transport'] = function (string $url, string $body, array $headers) use (&$SOZ, $keyTo, $keyFrom): array {
    $h = []; foreach ($headers as $line) { [$k, $x] = explode(': ', $line, 2); $h[strtolower($k)] = $x; }
    if (!sozapi_sig_ok($body, $h['x-gn-sig'] ?? '', $keyFrom(SECRET_A))) return [401, '{"ok":false}', []];
    $q = json_decode($body, true); $SOZ['calls'][] = $q;
    $sub = (int)($q['sub'] ?? 0);
    if (isset($SOZ['fail'][$sub])) return [0, false, []];
    $raw = sozapi_json(['t' => 'r', 'n' => $q['n'], 'ts' => $q['ts'], 'act' => $q['act'], 'ok' => true] + ($SOZ['reply'][$sub] ?? ['linked' => false]));
    return [200, $raw, ['X-GN-Sig' => sozapi_sign($raw, isset($SOZ['badsig'][$sub]) ? $keyFrom(SECRET_A) : $keyTo(SECRET_A)), 'x-gn-kid' => 'k1']];
};
$NOTE = []; $GLOBALS['__apm_notify'] = function (int $uid, string $s, string $tx) use (&$NOTE): bool { $NOTE[] = [$uid, $s, $tx]; return true; };
$GLOBALS['__ap_resolve'] = fn($h) => ['93.184.216.34'];
$SENT = [];
$GLOBALS['__ap_http'] = function ($method, $url, $headers, $body) use (&$SENT) { if ($method === 'POST') { $SENT[] = ['url' => $url, 'headers' => $headers, 'body' => $body]; return ['code' => 202, 'headers' => [], 'body' => '']; } return ['code' => 404, 'headers' => [], 'body' => '']; };
$actA = 'https://gn.test/ap/u/' . $slugA;
$SOZ['reply'][$A] = ['linked' => true, 'actor' => 'https://social.test/users/anna', 'acct' => 'anna@social.test'];
$SOZ['reply'][$D] = ['linked' => true, 'actor' => 'https://social.test/users/dora', 'acct' => 'dora@social.test'];

// ---------- Ziel-Prüfung ----------
t(apm_target_ok('https://social.test/users/anna') && apm_target_ok('https://social.test:8443/users/a_b') && apm_target_ok('https://social.test/ap/users/116123456789012345'), 'Ziel: https://<Host>/users/<Name> und /ap/users/<Nummer> (Mastodon ab 4.4) sind gültig');
foreach (['http://social.test/users/a', 'https://gn.test/users/a', 'https://social.test/@a', 'https://social.test/users/a/b', 'https://u:p@social.test/users/a', 'https://social.test/users/' . str_repeat('a', 40), 'javascript:alert(1)', '', 'https://social.test/users/a b'] as $bad)
    t(!apm_target_ok($bad), 'Ziel abgelehnt: ' . ($bad === '' ? '(leer)' : $bad));

// Review R6b: ist die GhostSocials-App (OIDC) eingerichtet, muss der Ziel-Host genau deren Host sein
require_once $root . '/inc/modules/oauth.php'; require_once $root . '/inc/core/sitenav.php'; oa_schema();
$cidT = 'gnc_' . bin2hex(random_bytes(12));
$db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$A, 'GhostSocials Test', $cidT, '', json_encode(['https://social.test/auth/auth/openid_connect/callback']), 'https://social.test/', time()]);
set_setting('mastodon_oidc_client', $cidT); sitenav_service_urls(true);
t(sitenav_service_urls()['social'] === 'https://social.test/' && apm_target_ok('https://social.test/users/anna'), 'Ziel-Host = Host der GhostSocials-App → gültig');
t(!apm_target_ok('https://evil.test/users/anna') && !apm_target_ok('https://social.test.evil.test/users/anna') && !apm_target_ok('https://xsocial.test/users/anna'), 'Ziel auf einem fremden Host (auch Präfix/Suffix-Tricks) → abgelehnt, wenn die GhostSocials-Adresse bekannt ist');
set_setting('mastodon_oidc_client', ''); sitenav_service_urls(true);

// ---------- Fehlerfälle: nichts wird gesendet ----------
$SOZ['fail'][$D] = 1;
t(throws(fn() => apm_run_one($D), '/nicht erreichbar/') && apm_row($D) === null && !$cnt("SELECT COUNT(*) FROM ap_queue WHERE kind = 'move' AND user_id = $D") && ap_local_uid($D) !== null, 'GhostSocials nicht erreichbar → Fehler, kein Move, Actor bleibt live');
unset($SOZ['fail'][$D]); $SOZ['badsig'][$D] = 1;
t(throws(fn() => apm_run_one($D), '/nicht vertrauenswürdig/') && apm_row($D) === null && !$cnt("SELECT COUNT(*) FROM ap_queue WHERE user_id = $D"), 'Antwort mit falschem Schlüssel → verworfen, kein Move (fail closed)');
unset($SOZ['badsig'][$D]); $SOZ['reply'][$D]['actor'] = 'https://gn.test/users/dora';
t(throws(fn() => apm_run_one($D), '/unbrauchbar/') && apm_row($D) === null, 'Ziel-Actor auf der eigenen Webseite → verworfen');
$SOZ['reply'][$D]['actor'] = 'https://evil.test/hijack';
t(throws(fn() => apm_run_one($D), '/unbrauchbar/') && apm_row($D) === null && ap_local_uid($D) !== null, 'Ziel im falschen Format → verworfen, Actor unverändert');
$SOZ['reply'][$D]['actor'] = 'https://social.test/users/dora';
set_setting('ap_enabled', '0');
t(throws(fn() => apm_run_one($A), '/ausgeschaltet/') && apm_row($A) === null, 'ActivityPub aus → kein Umzug');
set_setting('ap_enabled', '1');

// ---------- Umzug A (verknüpft, 85 Follower) ----------
$SOZ['calls'] = []; $NOTE = [];
[$st, $msg] = apm_run_one($A);
t($st === 'moved', 'A: umgezogen (' . $msg . ')');
$ac = array_values(array_filter($SOZ['calls'], fn($c) => $c['act'] === 'account.alias'));
t(count($ac) === 1 && $ac[0]['sub'] === (string)$A && $ac[0]['alias'] === $actA && $ac[0]['op'] === 'set' && count($ac[0]) === 7, 'account.alias: nur sub, alias (Webseiten-Actor), op set (+ t, act, ts, n)');
$row = apm_row($A);
t($row['state'] === 'moved' && $row['target'] === 'https://social.test/users/anna' && (int)$row['followers'] === 85 && (int)$row['aliased_at'] > 0, 'Stand moved: Ziel, 85 Ziele (die offene Anfrage zählt nicht)');
t((int)$row['legacy_until'] >= time() + 360 * 86400 && (int)$row['legacy_until'] <= time() + 372 * 86400, 'Alt-Antwort bis ≈ 12 Monate');
t($live($A) === 0 && ap_local_uid($A) === null && $cnt("SELECT COUNT(*) FROM ap_followers WHERE user_id = $A") === 0, 'live aus, ap_local null, Follower-Zeilen entfernt (Datensparsamkeit)');
$mq = $db->query("SELECT * FROM ap_queue WHERE kind = 'move' AND user_id = $A")->fetchAll(PDO::FETCH_ASSOC);
$mb = json_decode($mq[0]['body'], true);
t(count($mq) === 85 && $mb['type'] === 'Move' && $mb['actor'] === $actA && $mb['object'] === $actA && $mb['target'] === 'https://social.test/users/anna' && !isset($mb['object']['type']), 'Move: 85 Aufträge; actor = object = alter Actor, target = GhostSocials-Actor');
// next_at und created lesen die Uhr je einzeln: über eine Sekundengrenze hinweg darf der Abstand um 1 s abweichen – die Staffel selbst nicht
$byId = $mq; usort($byId, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
$times = []; $off = [];
foreach ($byId as $i => $r) { $want = intdiv($i, 40) * 30; $times[$want] = ($times[$want] ?? 0) + 1; if (abs((int)$r['next_at'] - (int)$r['created'] - $want) > 1) $off[] = $i; }
t(!$off && $times === [0 => 40, 30 => 40, 60 => 5], 'Staffelung: 40 Ziele sofort, 40 nach 30 s, 5 nach 60 s (' . json_encode($times) . ($off ? ', falsch bei ' . implode(',', array_slice($off, 0, 5)) : '') . ')');
t(count($NOTE) === 1 && $NOTE[0][0] === $A && str_contains($NOTE[0][2], '85'), 'Person bekommt eine Nachricht über den Umzug');
$SENT = [];
$res = ap_task();
$mv = array_values(array_filter($SENT, fn($s) => (json_decode($s['body'], true)['type'] ?? '') === 'Move'));
t(count($mv) === 40 && str_contains($res, '40 zugestellt'), 'Zustellung: im ersten Lauf nur die erste Staffel (40) – Drosselung wirkt');
$sg = implode("\n", $mv[0]['headers']);
t(str_contains($sg, 'keyId="' . $actA . '#main-key"') && str_contains($sg, 'Digest: SHA-256=' . base64_encode(hash('sha256', $mv[0]['body'], true))), 'Move ist mit dem Schlüssel des alten Actors signiert (keyId, Digest)');
$sigLine = ''; foreach ($mv[0]['headers'] as $hh) if (stripos($hh, 'Signature: ') === 0) $sigLine = $hh;
$sp = ap_sig_parse(substr($sigLine, 11));
$kA = ap_key_row($A);
$lines = ['(request-target): post ' . parse_url($mv[0]['url'], PHP_URL_PATH)]; foreach (['host', 'date', 'digest', 'content-type'] as $hn) foreach ($mv[0]['headers'] as $hh) if (stripos($hh, $hn . ': ') === 0) $lines[] = strtolower($hn) . ': ' . substr($hh, strlen($hn) + 2);
t(openssl_verify(implode("\n", $lines), base64_decode($sp['signature']), $kA['pub_pem'], OPENSSL_ALGO_SHA256) === 1, 'Signatur des Move mit dem öffentlichen Schlüssel des Actors nachgeprüft');
$db->exec("UPDATE ap_queue SET next_at = " . (time() - 1) . " WHERE kind = 'move'");
$SENT = []; ap_task();
t(count(array_filter($SENT, fn($s) => (json_decode($s['body'], true)['type'] ?? '') === 'Move')) === 45 && !$cnt("SELECT COUNT(*) FROM ap_queue WHERE kind = 'move'"), 'später: der Rest (45) wird zugestellt, Warteschlange leer – der Move überlebt „nicht mehr freigegeben“');
[$st2] = apm_run_one($A);
t($st2 === 'moved' && count($SOZ['calls']) === 1, 'zweiter Aufruf ist wirkungslos (kein neuer Alias-Aufruf, kein zweiter Move)');
t(ap_sync_user($A) === 'moved' && $live($A) === 0 && ap_local_uid($A) === null, 'ap_sync_user schaltet einen umgezogenen Actor nie wieder ein');
ap_set($A, ['on' => 1]);
t(ap_local_uid($A) === null && $live($A) === 0 && !$cnt("SELECT COUNT(*) FROM ap_queue WHERE user_id = $A"), 'Person schaltet „Fediverse“ wieder an → trotzdem kein Actor, nichts eingereiht');

// ---------- B: nicht verknüpft ----------
$SOZ['calls'] = []; $NOTE = [];
[$st] = apm_run_one($B);
$rb = apm_row($B);
t($st === 'unlinked' && $rb['state'] === 'unlinked' && (int)$rb['notified'] === 1 && count($NOTE) === 1 && $NOTE[0][0] === $B && str_contains($NOTE[0][2], 'GhostSocials') && str_contains($NOTE[0][2], 'GhostID an'), 'B: nicht verknüpft → eine Nachricht mit Anleitung');
t(ap_local_uid($B) !== null && $live($B) === 1 && $cnt("SELECT COUNT(*) FROM ap_followers WHERE user_id = $B") === 2 && !$cnt("SELECT COUNT(*) FROM ap_queue WHERE user_id = $B"), 'B bleibt unverändert bestehen: live, Follower da, kein Move');
[$st] = apm_run_one($B);
t($st === 'wait' && count($SOZ['calls']) === 1 && count($NOTE) === 1, 'sofort erneut: nicht noch einmal fragen, nicht noch einmal benachrichtigen (höchstens einmal je Tag)');
$db->prepare('UPDATE ap_move SET last_try = ? WHERE user_id = ?')->execute([time() - 2 * 86400, $B]);
[$st] = apm_run_one($B);
t($st === 'unlinked' && count($SOZ['calls']) === 2 && count($NOTE) === 1, 'nach einem Tag: erneut gefragt, aber die Nachricht kommt nur einmal');
$SOZ['reply'][$B] = ['linked' => true, 'actor' => 'https://social.test/users/bea', 'acct' => 'bea@social.test'];
[$st] = apm_run_one($B, true);
t($st === 'moved' && apm_row($B)['state'] === 'moved' && $live($B) === 0 && $cnt("SELECT COUNT(*) FROM ap_queue WHERE kind = 'move' AND user_id = $B") === 2, 'B meldet sich bei GhostSocials an → nächster Lauf zieht um (2 Ziele)');

// ---------- C: ohne Follower ----------
$callsBefore = count($SOZ['calls']);
[$st] = apm_run_one($C);
t($st === 'retired' && apm_row($C)['state'] === 'retired' && $live($C) === 0 && ap_local_uid($C) === null && count($SOZ['calls']) === $callsBefore, 'C: ohne Follower stillgelegt – kein Aufruf bei GhostSocials nötig');

// ---------- Sammellauf (apm_run) ----------
$SOZ['calls'] = [];
$cands = array_column(apm_candidates(), 'uid');
t($cands === [$D, $E] || $cands === [$E, $D] || (count($cands) === 2 && in_array($D, $cands) && in_array($E, $cands)), 'Kandidaten: nur noch D und E (A, B umgezogen, C stillgelegt)');
$SOZ['fail'][$D] = 1;
$out = apm_run(5);
t(str_contains($out, '1 Fehler') && count($SOZ['calls']) === 1, 'Sammellauf: GhostSocials nicht erreichbar → bricht nach dem ersten Fehler ab, wartet nicht für jeden Actor (' . $out . ')');
t(count($SOZ['calls']) === 1 && apm_row($E) === null, 'Sammellauf: E wurde nach dem Transportfehler nicht mehr versucht');
unset($SOZ['fail'][$D]);
$SOZ['reply'][$E] = ['linked' => true, 'actor' => 'https://social.test/users/emil', 'acct' => 'emil@social.test'];
$out = apm_run(1);
t(str_contains($out, '1 umgezogen') && count(apm_candidates()) === 1, 'Sammellauf mit Obergrenze 1: genau ein Actor je Lauf (' . $out . ')');
$out = apm_run(5);
t(str_contains($out, '1 umgezogen') && !apm_candidates() && apm_run(5) === 'Nichts umzuziehen.', 'danach ist alles erledigt');
$ov = apm_overview();
t(count(array_filter($ov['rows'], fn($r) => $r['state'] === 'moved')) === 4 && count(array_filter($ov['rows'], fn($r) => $r['state'] === 'retired')) === 1, 'Übersicht: 4 umgezogen, 1 stillgelegt');

// ---------- Review R6b: ActivityPub aus, während Moves ausstehen ----------
$nMoveE = $cnt("SELECT COUNT(*) FROM ap_queue WHERE kind = 'move'");
$db->exec("UPDATE ap_queue SET next_at = " . (time() - 1));
$db->prepare("INSERT INTO ap_queue (user_id, kind, target_inbox, host, body, tries, next_at, created, last_error) VALUES (?, 'accept', ?, ?, ?, 0, ?, ?, '')")->execute([$D, 'https://x0.example/inbox', 'x0.example', '{}', time() - 1, time()]);
set_setting('ap_enabled', '0');
$SENT = []; $res = ap_task();
$types = array_map(fn($s) => json_decode($s['body'], true)['type'] ?? '', $SENT);
t($nMoveE > 0 && count($SENT) === $nMoveE && array_unique($types) === ['Move'] && !$cnt("SELECT COUNT(*) FROM ap_queue WHERE kind = 'move'") && $cnt("SELECT COUNT(*) FROM ap_queue WHERE kind = 'accept'") === 1 && str_contains($res, 'ActivityPub ist aus'),
  'ActivityPub aus: ausstehende Moves werden noch zugestellt (' . count($SENT) . '), sonst nichts (' . $res . ')');
set_setting('ap_enabled', '1');
$db->exec("DELETE FROM ap_queue WHERE kind = 'accept'");

// Review R6b: Adresse eines umgezogenen Actors kann niemand anders übernehmen (sonst übernähme er die Alt-Antwort)
$db->prepare('UPDATE user_prefs SET slug = ? WHERE user_id = ?')->execute(['anna-neu-' . $tag, $A]);
t(throws(fn() => me_profile_save($D, ['public' => 1, 'slug' => $slugA, 'pub' => []]), '/vergeben/'), 'umbenannter, umgezogener Actor: seine alte Adresse ist für andere gesperrt');
t(apm_legacy($slugA) !== null && ap_local('anna-neu-' . $tag) === null, 'umbenannt: Alt-Antwort bleibt unter der alten Adresse, die neue liefert nichts');
$db->prepare('UPDATE user_prefs SET slug = ? WHERE user_id = ?')->execute([$slugA, $A]);
me_profile_save($A, ['public' => 1, 'slug' => $slugA, 'bio' => 'Bio anna', 'pub' => ['bio']]);
t(apm_legacy($slugA) !== null, 'die Person selbst darf ihre alte Adresse wieder nehmen');

// ---------- Alt-Antwort: Funktionen ----------
$lgA = apm_legacy($slugA);
t($lgA && $lgA['live'] && $lgA['target'] === 'https://social.test/users/anna', 'apm_legacy: A lebt in der Alt-Antwort');
$wf = ap_webfinger('acct:' . $slugA . '@' . HOST);
t($wf && $wf['subject'] === 'acct:' . $slugA . '@' . HOST && $wf['links'][0]['href'] === $actA && count($wf['links']) === 1, 'WebFinger: nur self-Link auf den alten Actor');
$doc = apm_legacy_doc($lgA); $dj = json_encode($doc);
t($doc['movedTo'] === 'https://social.test/users/anna' && $doc['alsoKnownAs'] === ['https://social.test/users/anna'] && $doc['type'] === 'Person' && $doc['publicKey']['id'] === $actA . '#main-key'
    && str_contains($doc['publicKey']['publicKeyPem'], 'BEGIN PUBLIC KEY') && !isset($doc['outbox']) && !isset($doc['summary']) && !isset($doc['attachment']) && !isset($doc['followers']), 'Actor-Dokument: movedTo + alsoKnownAs, Schlüssel; kein Outbox, keine Profilfelder');
t(!str_contains($dj, 'Bio anna') && stripos($dj, 'usr_') === false && stripos($dj, 'verified') === false, 'Alt-Actor enthält weder Bio noch VRChat-ID noch 18+-Angaben');
t(ap_local($slugA) === null && ap_note_lookup(1) === null, 'ap_local für umgezogene Actors null (keine Beiträge, keine Follower)');
$kk = 'https://remote.example/users/rem'; $MKP = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($MKP, $MPRIV);
$MOCKDOC = ['@context' => AP_CONTEXT, 'id' => $kk, 'type' => 'Person', 'preferredUsername' => 'rem', 'inbox' => $kk . '/inbox', 'publicKey' => ['id' => $kk . '#main-key', 'owner' => $kk, 'publicKeyPem' => openssl_pkey_get_details($MKP)['key']]];
$GLOBALS['__ap_http'] = function ($method, $url, $headers, $body) use (&$SENT, $kk, $MOCKDOC) { if ($method === 'POST') { $SENT[] = ['url' => $url, 'headers' => $headers, 'body' => $body]; return ['code' => 202, 'headers' => [], 'body' => '']; } return $url === $kk ? ['code' => 200, 'headers' => [], 'body' => json_encode($MOCKDOC)] : ['code' => 404, 'headers' => [], 'body' => '']; };
function signed_req(string $priv, string $keyId, string $path, string $body): array {
    $date = gmdate('D, d M Y H:i:s') . ' GMT';
    $h = ['host' => HOST, 'date' => $date, 'digest' => 'SHA-256=' . base64_encode(hash('sha256', $body, true)), 'content-type' => 'application/activity+json'];
    openssl_sign("(request-target): post $path\nhost: " . HOST . "\ndate: $date\ndigest: " . $h['digest'] . "\ncontent-type: application/activity+json", $sig, $priv, OPENSSL_ALGO_SHA256);
    $h['signature'] = 'keyId="' . $keyId . '",algorithm="rsa-sha256",headers="(request-target) host date digest content-type",signature="' . base64_encode($sig) . '"';
    return $h;
}
$inb = function (array $act, ?string $slug) use ($kk, $MPRIV) {
    clear_rates();
    $act += ['@context' => AP_CONTEXT[0], 'id' => $kk . '#a-' . bin2hex(random_bytes(5)), 'actor' => $kk];
    $body = json_encode($act); $path = $slug !== null ? '/ap/u/' . $slug . '/inbox' : '/ap/inbox';
    return ap_inbox('POST', $path, signed_req($MPRIV, $kk . '#main-key', $path, $body), $body, $slug, '127.0.0.1')[0];
};
$followRow = fn(int $u) => $cnt("SELECT COUNT(*) FROM ap_followers WHERE user_id = $u");
t($inb(['type' => 'Follow', 'object' => $actA], $slugA) === 202 && $followRow($A) === 0 && !$cnt("SELECT COUNT(*) FROM ap_queue WHERE user_id = $A"), 'Alt-Inbox: Follow wird nicht mehr angenommen (202, nichts gespeichert, keine Antwort)');
t($inb(['type' => 'Follow', 'object' => $actA], null) === 202 && $followRow($A) === 0, 'geteilte Inbox: Follow an einen umgezogenen Actor ebenso wirkungslos');
t($inb(['type' => 'Create', 'object' => ['type' => 'Note', 'id' => $kk . '/n1', 'inReplyTo' => 'https://gn.test/ap/p/1']], $slugA) === 202 && !$cnt('SELECT COUNT(*) FROM ap_reactions'), 'Alt-Inbox: Create/Like/Announce nie gespeichert');
$GETS = 0; $httpBefore = $GLOBALS['__ap_http'];
$GLOBALS['__ap_http'] = function ($method, $url, $headers, $body) use (&$GETS, $httpBefore) { if ($method === 'GET') $GETS++; return $httpBefore($method, $url, $headers, $body); };
clear_rates();
$fb = json_encode(['@context' => AP_CONTEXT[0], 'id' => 'https://other.example/a/1', 'type' => 'Follow', 'actor' => 'https://other.example/users/x', 'object' => $actA]);
t(ap_inbox('POST', '/ap/u/' . $slugA . '/inbox', ['content-type' => 'application/activity+json', 'signature' => 'keyId="https://other.example/users/x#main-key",signature="eA=="'], $fb, $slugA, '127.0.0.1')[0] === 202 && $GETS === 0,
  'Alt-Inbox: Follow ohne gültige Signatur → 202 ohne Schlüsselabruf beim Fremden (Review R6b)');
$GLOBALS['__ap_http'] = $httpBefore;
$db->prepare('INSERT INTO ap_followers (user_id, actor, inbox, shared_inbox, name, handle, state, follow_id, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$A, $kk, $kk . '/inbox', '', 'R', '@rem', 'accepted', 'f1', time()]);
t($inb(['type' => 'Undo', 'object' => ['type' => 'Follow', 'actor' => $kk, 'object' => $actA, 'id' => $kk . '#f']], $slugA) === 202 && $followRow($A) === 0, 'Alt-Inbox: Undo(Follow) räumt auf');
t($inb(['type' => 'Delete', 'object' => $kk], $slugA) === 202, 'Alt-Inbox: Delete des fremden Actors angenommen');
$bodyBad = json_encode(['@context' => AP_CONTEXT[0], 'id' => $kk . '#x', 'type' => 'Undo', 'actor' => $kk, 'object' => $kk . '#f']);
$hBad = signed_req($MPRIV, $kk . '#main-key', '/ap/u/' . $slugA . '/inbox', $bodyBad . ' ');
clear_rates();
t(ap_inbox('POST', '/ap/u/' . $slugA . '/inbox', $hBad, $bodyBad, $slugA, '127.0.0.1')[0] === 401, 'Alt-Inbox: Signatur wird weiter geprüft (geänderter Körper → 401)');
set_setting('ap_enabled', '0');
t($inb(['type' => 'Undo', 'object' => $kk . '#g'], $slugA) === 202 && ap_inbox('POST', '/ap/inbox', [], '{}', null, '127.0.0.1')[0] === 404, 'ActivityPub aus: die Alt-Inbox antwortet weiter, die geteilte Inbox nicht');
set_setting('ap_enabled', '1');

// ---------- Ablauf nach 12 Monaten ----------
$db->prepare('UPDATE ap_move SET legacy_until = ? WHERE user_id = ?')->execute([time() - 10, $B]);
$lgB = apm_legacy($slugB);
t($lgB && !$lgB['live'] && $lgB['state'] === 'moved' && ap_webfinger('acct:' . $slugB . '@' . HOST) === null && ap_was_live($slugB), 'abgelaufen: nicht mehr live, WebFinger leer, Adresse gilt als „war da“ (410)');
t(apm_expire() === 1 && ap_key_row($B) === null && apm_row($B) !== null && ap_was_live($slugB) && apm_expire() === 0, 'Ablauf: Schlüssel gelöscht, Eintrag bleibt (410 bleibt), nicht doppelt');
$res = ap_task();
t(!str_contains($res, 'Fehler'), 'ap_task läuft weiter ohne Schlüssel des abgelaufenen Actors');
// Konto gelöscht: Eintrag weg
ap_actor_off($E, true);
t(apm_row($E) === null && ap_key_row($E) === null, 'Konto gelöscht: ap_move-Eintrag und Schlüssel entfernt');

// ---------- HTTP (ap.php) ----------
$MOCKS = json_encode(['resolve' => ['x' => 1]]);
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$map = ["#^/\.well-known/webfinger$#" => ["webfinger"], "#^/ap/u/([a-z0-9][a-z0-9_-]{2,23})$#" => ["actor", "n"], "#^/ap/u/([a-z0-9][a-z0-9_-]{2,23})/(outbox|followers|following)$#" => [null, "n"], "#^/ap/inbox$#" => ["inbox"]];
foreach ($map as $rx => $to) if (preg_match($rx, $p, $mm)) { $_GET["r"] = $to[0] ?? $mm[2]; if (isset($to[1])) $_GET[$to[1]] = $mm[1]; $_SERVER["SCRIPT_NAME"] = "/ap.php"; require "ap.php"; exit; }
http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $method, string $path, array $hdr = []): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$AJ = ['Accept: application/activity+json'];
try {
    clear_rates();
    $r = req('GET', '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $slugA . '@' . HOST));
    t($r['code'] === 200 && stripos($r['head'], 'application/jrd+json') !== false && ($r['json']['subject'] ?? '') === 'acct:' . $slugA . '@' . HOST, 'HTTP: WebFinger eines umgezogenen Actors → 200');
    $r = req('GET', '/ap/u/' . $slugA, $AJ);
    t($r['code'] === 200 && ($r['json']['movedTo'] ?? '') === 'https://social.test/users/anna' && stripos($r['head'], 'application/activity+json') !== false && !isset($r['json']['summary']), 'HTTP: Actor mit movedTo (activity+json)');
    $r = req('GET', '/ap/u/' . $slugA, ['Accept: text/html']);
    t($r['code'] === 302 && stripos($r['head'], 'Location: https://social.test/users/anna') !== false, 'HTTP: Browser → Weiterleitung zum GhostSocials-Konto');
    t(req('GET', '/ap/u/' . $slugA . '/outbox?page=true', $AJ)['code'] === 410 && req('GET', '/ap/u/' . $slugA . '/followers', $AJ)['code'] === 410, 'HTTP: Outbox und Follower → 410');
    t(req('GET', '/ap/u/' . $slugC, $AJ)['code'] === 410 && req('GET', '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $slugC . '@' . HOST))['code'] === 404, 'HTTP: stillgelegter Actor → Actor 410, WebFinger 404');
    t(req('GET', '/ap/u/' . $slugB, $AJ)['code'] === 410 && req('GET', '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $slugB . '@' . HOST))['code'] === 410, 'HTTP: abgelaufene Alt-Antwort → 410 (Actor und WebFinger)');
    t(req('GET', '/ap/u/niemand-' . $tag, $AJ)['code'] === 404, 'HTTP: unbekannter Name → 404 (unverändert)');
    set_setting('ap_enabled', '0');
    t(req('GET', '/ap/u/' . $slugA, $AJ)['code'] === 200 && req('GET', '/ap/u/' . $slugA . '/outbox', $AJ)['code'] === 404, 'HTTP: bei ausgeschaltetem ActivityPub antwortet weiter nur die Alt-Antwort');
    set_setting('ap_enabled', '1');
} finally { proc_terminate($proc); if ($fails) echo "--- Server-Log ---\n" . implode("\n", preg_grep('/Accepted|Closing|started/', explode("\n", (string)@file_get_contents($tmp . '/srv.log')), PREG_GREP_INVERT)) . "\n"; }

// ---------- Quelle: kein 18+, keine VRChat-IDs im Move ----------
$all = implode('', array_column($db->query("SELECT body FROM ap_queue")->fetchAll(PDO::FETCH_ASSOC), 'body')) . implode('', array_column($SENT, 'body'));
t(stripos($all, 'usr_') === false && stripos($all, 'nsfw') === false, 'Move-Aktivitäten enthalten keine VRChat-ID und nichts 18+');
$src = (string)file_get_contents($root . '/inc/modules/apmove.php');
t(!preg_match('/nsfw|adult|18\+/i', preg_replace('#/\*.*?\*/#s', '', $src) ?? ''), 'Quelle apmove.php: keine 18+-Logik');

function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
if (!$fails) rmrf($tmp);
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
