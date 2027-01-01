<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Grauzonen-Gruppe (Besitzerin 2027-01-01): jedes Grauzonen-Werkzeug gibt es für andere nur als Einzelrecht UND mit „grauzone.gruppe“.
 * Läuft über ROLE_GREY_PERMS – ein neues Grauzonen-Recht ist automatisch dabei (und verlangt hier eine Probe für sein Werkzeug).
 *   php tools/tests/grauzone_gruppe_test.php   ·   php tools/ci/my.php tools/tests/grauzone_gruppe_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngg-' . bin2hex(random_bytes(3));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/core/userperms.php';
require_once $root . '/inc/modules/ghostsearch.php';
require_once $root . '/inc/modules/video_dl.php';
require_once $root . '/inc/modules/medien_webhook.php';
require_once $root . '/inc/modules/admindl.php';
require_once $root . '/inc/modules/medien_tg.php';
require_once $root . '/inc/modules/nsfwbluesky.php';
require_once $root . '/inc/modules/nsfw.php';
require_once $root . '/inc/admin/roles_tab.php';
require_once $root . '/inc/modules/webapi.php';
require_once $root . '/inc/modules/me.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data'); ob_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
register_shutdown_function(fn() => rmrf($tmp));

$db = site_db();
$tag = bin2hex(random_bytes(3));
$G = ROLE_GREY_GROUP;
$oid = auth_owner_id() ?: auth_create('ggo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GG' . $tag]); $role = (int)$db->lastInsertId();
foreach (['nsfw.browse', 'media.browse'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, $p]);
$F = auth_create('ggf' . $tag, 'Test-Passwort-123!', $role, 'Frieda');
$A = auth_create('gga' . $tag, 'Test-Passwort-123!', 1, 'Adam');
$SU = auth_create('ggsu' . $tag, 'Test-Passwort-123!', 1, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "ggsu$tag\n");
foreach ([$oid, $F, $A, $SU] as $id) test_2fa_account($id);
foreach ([$oid, $F] as $id) {   // volles 18+-Tor (für die 18+-Werkzeuge)
    $vid = 'usr_' . substr(md5('gg' . $id . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$id]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$id, $vid, 'VR' . $id, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'VR' . $id, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
    set_setting('nsfw_age_' . $id, date('c'));
}
set_setting('discord_nsfw_off', '');
$web = ['via' => 'web'];
$as = function (int $id) { $_SESSION = []; test_2fa_login($id); current_user(true); };
$deny = function (callable $f): string { try { $f(); return ''; } catch (RoleDenied $e) { return $e->getMessage(); } };

// Probe je Werkzeug: die echte Zugangsprüfung des Moduls (angemeldete Person)
$probe = [
    'search.use' => fn() => gs_allowed(current_user()),
    'media.dl_twitch' => fn() => in_array('twitch', vd_sources(current_user()), true),
    'media.dl_youtube' => fn() => in_array('youtube', vd_sources(current_user()), true),
    'media.webhook' => fn() => mwh_may(current_user()),
    'downloads.extra' => fn() => in_array('extra', adl_areas(current_user()), true),
    'medien.telegram' => fn() => mtg_has_perm(current_user()),
    'medien.ghostsky18' => fn() => nsfw_bsky_access() !== '',
];
$tools = array_values(array_diff(ROLE_GREY_PERMS, [$G]));
t($tools && !array_diff($tools, array_keys($probe)), 'jedes Grauzonen-Werkzeug hat eine Probe: ' . implode(', ', array_diff($tools, array_keys($probe))));
t($G === 'grauzone.gruppe' && isset(PERMISSIONS[$G], PERMISSION_META[$G], ROLE_PERM_TITLES[$G]) && in_array($G, ROLE_GREY_PERMS, true) && in_array($G, ROLE_SINGLE_ONLY_PERMS, true)
    && in_array($G, ROLE_OWNER_GRANT_PERMS, true) && in_array($G, UPERM_PLAIN, true) && ROLE_PERM_TITLES[$G] === 'Grauzonen-Gruppe'
    && PERMISSIONS[$G][0] === 'Voraussetzung für alle Grauzonen-Werkzeuge. Allein schaltet sie nichts frei.', 'Gruppe: eigenes Grauzonen-Recht in allen Listen');

// Gruppe: nur die Besitzerin sieht, vergibt, entzieht
foreach ([$A => 'Admin', $SU => 'RootAdmin'] as $id => $wer) {
    $x = user_load($id);
    t(!roles_can_grant($x, $G) && !uperm_visible($x, $G) && !in_array($G, $x['permissions'], true) && $deny(fn() => uperm_grant($x, $F, $G, null, '', $web)) === 'Dieses Recht gibt es nicht.', $wer . ' kann die Gruppe weder sehen noch vergeben, hat sie nicht');
}
t(!in_array($G, role_permissions(1, true), true), 'nie aus einer Systemrolle');

$zu = function (string $p) use ($as, $F, $probe): bool { $as($F); return !in_array($p, current_user()['permissions'], true) && !in_array($p, uperm_live($F), true) && !in_array($p, roles_user_permissions($F), true) && !$probe[$p](); };
$offen = function (string $p) use ($as, $F, $probe): bool { $as($F); return in_array($p, current_user()['permissions'], true) && in_array($p, uperm_live($F), true) && $probe[$p](); };
$drop = fn(string $p) => $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$F, $p]);
foreach ($tools as $p) {
    $drop($p); $drop($G);
    uperm_grant(user_load($oid), $F, $p, null, '', $web);
    t($zu($p) && in_array($p, uperm_active($F), true), "$p: nur das Recht → zu (bleibt gespeichert)");
    $drop($p); uperm_grant(user_load($oid), $F, $G, null, '', $web);
    t($zu($p), "$p: nur die Gruppe → zu");
    uperm_grant(user_load($oid), $F, $p, null, '', $web);
    t($offen($p), "$p: Recht + Gruppe → offen");
    $db->prepare('UPDATE user_permissions SET expires = ? WHERE user_id = ? AND permission = ?')->execute([time() - 1, $F, $G]);
    t($zu($p), "$p: Gruppe abgelaufen → sofort zu");
    uperm_grant(user_load($oid), $F, $G, null, '', $web);
    t($offen($p), "$p: wieder aufgenommen → wieder offen");
    $as($F);   // laufende Sitzung
    $lauf = $probe[$p](); uperm_revoke(user_load($oid), $F, $G, $web); $_SESSION = []; 
    t($lauf && $zu($p) && in_array($p, uperm_active($F), true), "$p: Gruppe entzogen → sofort zu, Recht bleibt gespeichert");
    $drop($p);
}

// Entzug mitten in einer Anfrage wirkt auf die Proben, die frisch lesen
uperm_grant(user_load($oid), $F, $G, null, '', $web);
foreach ($tools as $p) uperm_grant(user_load($oid), $F, $p, null, '', $web);
$as($F); $vorher = array_filter($tools, fn($p) => $probe[$p]());
$drop($G);
$frisch = ['search.use', 'media.dl_twitch', 'media.dl_youtube', 'media.webhook', 'downloads.extra', 'medien.ghostsky18'];
t(count($vorher) === count($tools) && !array_filter($frisch, fn($p) => $probe[$p]()), 'Gruppe weg in laufender Anfrage: Werkzeuge mit frischer Prüfung sofort zu');
current_user(true);
t(!array_filter($tools, fn($p) => $probe[$p]()), 'nächste Anfrage derselben Sitzung: alle zu');
$s = uperm_session_filter(user_load($F));
t(!array_intersect($s['permissions'], $tools), 'Sitzungs-Rechte ohne jedes Werkzeug');

// Schutzregel bleibt streng: vergebene Rechte zählen auch ohne Gruppe
t(uperm_takeover_why(user_load($A), user_load($F)) !== '' && uperm_takeover_why(user_load($SU), user_load($F)) !== '', 'Zugangsdaten: auch ohne Gruppe nur die Besitzerin');

// Besitzerin: ohne Gruppe und ohne Einzelrecht
$db->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$oid]);
$as($oid);
t(!uperm_active($oid) && !array_filter($tools, fn($p) => !$probe[$p]()), 'Besitzerin: alles offen ohne Gruppe und Einzelrecht');

// Verwaltung: Hinweis beim Vergeben, keine automatische Aufnahme
$drop($G);
foreach ($tools as $p) $drop($p);
$msg = uperm_grant(user_load($oid), $F, 'search.use', null, '', $web);
t(str_contains($msg, 'Grauzonen-Gruppe') && !in_array($G, uperm_active($F), true), 'Vergeben ohne Gruppe: Hinweis, keine automatische Aufnahme');
$as($oid);
$h = admin_uperm_section(current_user(), user_load($F));
t(str_contains($h, '<h3>Grauzone</h3>') && str_contains($h, 'wirkt erst mit Grauzonen-Gruppe') && str_contains($h, 'Nicht in der Grauzonen-Gruppe') && str_contains($h, 'Freigaben ohne Gruppe (1)') && str_contains($h, '@ggf' . $tag)
    && str_contains($h, 'value="grauzone.gruppe"') && strpos($h, 'id="up_grauzone_gruppe"') < strpos($h, 'id="up_search_use"'), 'Besitzerin: Block „Grauzone“ mit Gruppe oben, Hinweis und Übersicht');
t(uperm_grey_waiting() === [$F => ['search.use']], 'Übersicht: betroffene Konten');
uperm_grant(user_load($oid), $F, $G, null, '', $web);
$h = admin_uperm_section(current_user(), user_load($F));
t(str_contains($h, 'Mitglied der Grauzonen-Gruppe.') && !str_contains($h, 'wirkt erst mit') && uperm_grey_waiting() === [], 'mit Gruppe: kein Hinweis');
$as($SU);
$h = admin_uperm_section(current_user(), user_load($F));
t(str_contains($h, 'id="einzelrechte"') && !preg_match('/Grauzone|grauzone|search\.use|GhostSearch|Bluesky|ghostsky/', $h) && str_contains($h, 'Einzelne Rechte (0)') && (uperm_counts(user_load($SU))[$F] ?? 0) === 0, 'RootAdmin: kein Block, keine Zahl, keine Namen');
$log = json_encode($db->query('SELECT username, action, detail FROM audit_log')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
t(!preg_match('/grauzone\.|Grauzonen|search\.use|ghostsky/i', $log), 'allgemeines Protokoll ohne Gruppe und Werkzeuge');

// Web-API: Grauzonen-Rechte stehen in keiner Antwort
uperm_grant(user_load($oid), $F, $G, null, '', $web);
uperm_grant(user_load($oid), $F, 'search.use', null, '', $web);
$geheim = fn(array $p) => array_values(array_intersect($p, roles_secret_perms()));
$as($oid);
$me = wa_route('GET', 'me', [['id' => 1, 'scopes' => ['read', 'admin']], user_load($oid)]);
t(in_array('admin.access', $me['permissions'], true) && $geheim($me['permissions']) === [], 'API „me“: ohne Grauzonen- und verdeckte Rechte');
$ov = wa_route('GET', 'admin/overview', [['id' => 1, 'scopes' => ['read', 'admin']], user_load($oid)]);
t(in_array('admin.access', $ov['permissions'], true) && $geheim($ov['permissions']) === [], 'API „admin/overview“: ebenso');

// GhostSearch: Entzug der Gruppe beendet offene Such-Sitzungen sofort
set_setting('ghostsearch_schema', '0'); gs_schema();
$offene = function () use ($db, $F): int { $q = $db->prepare('SELECT COUNT(*) FROM gs_sessions WHERE user_id = ?'); $q->execute([$F]); return (int)$q->fetchColumn(); };
$neue = function () use ($F) { gs_session_create($F, '', 0); };
$neue(); uperm_followup($F, 'search.use');
t($offene() === 1, 'Folgeaktion mit bestehendem Recht lässt die Sitzung');
uperm_revoke(user_load($oid), $F, $G, $web);
t($offene() === 0, 'Gruppe entzogen: Such-Sitzung beendet');
uperm_grant(user_load($oid), $F, $G, null, '', $web);
$neue(); $db->prepare("DELETE FROM user_permissions WHERE user_id = ? AND permission = 'search.use'")->execute([$F]); uperm_followup($F, 'search.use');
t($offene() === 0, 'Recht weg: Such-Sitzung beendet');

// Datenexport ohne Verified 18+: GhostSky 18+ nur neutral (wie andere 18+-Rechte)
$N = auth_create('ggn' . $tag, 'Test-Passwort-123!', 1, 'Nora');
uperm_grant(user_load($oid), $N, 'medien.ghostsky18', null, 'geheim', $web);
$ex = json_encode(me_export(user_load($N))['einzelne_rechte'] ?? [], JSON_UNESCAPED_UNICODE);
t(uperm_is_adult('medien.ghostsky18') && str_contains($ex, 'auf Anfrage') && !preg_match('/ghostsky|Bluesky|geheim/i', $ex), 'Export ohne 18+-Tor: neutral');

// Reiter „Zugang“: verdeckte Rechte antworten wie unbekannte (kein eigener Fehler, kein Name im Protokoll)
$zug = function (string $p) use ($A, $role): string { try { return 'n' . roles_set_access(user_load($A), $role, [$p]); } catch (Throwable $e) { return get_class($e) . ':' . $e->getMessage(); } };
$soll = $zug('quatsch.recht'); $ab = [];
foreach (roles_secret_perms() as $p) if ($zug($p) !== $soll) $ab[] = $p;
t(!$ab, 'Zugang: verdeckte Rechte wie unbekannte (' . $soll . ($ab ? ' – abweichend: ' . implode(', ', $ab) : '') . ')');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . ' (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
ob_end_flush();
exit($fails ? 1 : 0);
