<?php
require_once __DIR__ . '/lib/rootsrc.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für ⬆️ Update-Freigabe per Passkey – Webseiten-Teil (inc/modules/updfreigabe.php, inc/admin/update_card.php, freigabe-ablage.php → uf_ablage,
 * Claude-Werkzeug update_freigeben) nach der Überarbeitung (eigene statische Freigabe-Seite, eigener Update-Passkey):
 *   - nur die Besitzerin fragt an (Passwort + 2FA in der Zentrale), nie während Not-Aus/Sperre, nur vollständige Commits aus der Liste des Agents;
 *     die Webseite legt NUR den Auftrag ab (mit Anfrage-ID), freigeben kann sie nicht (kein Endpunkt, kein Gerät, kein sv_request)
 *   - Ablage: nur von https://freigabe.<DOMAIN> (CORS), nur für offene Angebote/Registrierungen, einmal, Form begrenzt
 *   - durchgehend: Python-Agent legt das Angebot ab → Antwort eines Wegwerf-Passkeys (ES256, rpId freigabe.site.test) → Ablage → Agent prüft selbst
 *     (Erfolg; Anmelde-Herkunft https://site.test und rpId der Hauptseite abgelehnt) → Ergebnis in der Zentrale (uf_sync)
 *   - Karte: Link zur Freigabe-Seite, escaped, Hinweise (Passkey, DNS, Sperre), nie ein Freigabe-Knopf auf der Webseite
 * Nur Attrappen in Wegwerf-Ordnern, keine echten Konten.
 *   php tools/tests/updfreigabe_test.php            (SQLite)
 *   php my.php tools/tests/updfreigabe_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnuf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true); mkdir($tmp . '/sv/upd-antworten', 0700, true);
mkdir($tmp . '/static/a', 0755, true); mkdir($tmp . '/static/r', 0755, true); file_put_contents($tmp . '/static/index.html', '<!doctype html>');
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('UF_STATIC_DIR', $tmp . '/static');
$_SERVER['REMOTE_ADDR'] = '203.0.113.61';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/modules/mcpconn_aktionen.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema(); fg_schema();
set_setting('server_stepup', '0'); set_setting('discord_nsfw_off', '0');
$jobs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$b64u = fn(string $b) => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(2));
$owner = auth_account(); if (!$owner) { auth_create('ufown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$db->prepare('INSERT INTO roles (name, is_system) VALUES (?, 0)')->execute(['UF' . $sfx]); $rid0 = (int)$db->lastInsertId();
foreach (['admin.access', 'system.manage'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid0, $p]);
$S = auth_create('ufsup' . $sfx, $PW, $rid0);
file_put_contents(SV_SUPERUSERS_FILE, $owner['username'] . "\nufsup$sfx\n");
$uO = user_load((int)$owner['id']); $uS = user_load($S);
t(sv_is_superuser($uO) && sv_is_superuser($uS) && uf_is_owner($uO) && !uf_is_owner($uS), 'Besitzerin + zweiter Superuser angelegt (' . $engine . ')');

// ---------- Stand vom Agent (status.json) ----------
$C = [str_repeat('1', 40), str_repeat('2', 40)]; $INST = str_repeat('0', 40); $M = str_repeat('3', 40);
$status = function (string $state, array $o = []) use ($C, $INST, $M) {
    file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => ''], 'backup' => ['keep_days' => 14],
        'update_info' => ['checked' => time(), 'host' => 'freigabe.site.test', 'seite' => $o['seite'] ?? true, 'sperre' => $o['sperre'] ?? false,
            'passkeys' => ['state' => $state, 'count' => $state === 'an' ? 1 : 0, 'fps' => $state === 'an' ? [str_repeat('a', 64)] : [], 'error' => $state === 'fehler' ? 'Passkey-Ordner hat falsche Rechte' : ''],
            'teile' => ['webseite' => ['branch' => 'main', 'installed' => $INST, 'remote' => $C[1], 'ahead' => 2, 'error' => '',
                'root_paths' => ['server/ghostnode-root.sh'], 'root_more' => 0,
                'commits' => [['sha' => $C[1], 'subject' => 'Neu: <script>alert(1)</script> & mehr', 'date' => '2026-12-08T10:00:00+01:00', 'author' => 'Mia <m@x>', 'merge' => true, 'signiert' => false, 'bereinigt' => true],
                              ['sha' => $C[0], 'subject' => 'eins', 'date' => '2026-12-07T10:00:00+01:00', 'author' => 'Mia <m@x>', 'merge' => false, 'signiert' => true, 'bereinigt' => false]]],
                'mastodon' => ['branch' => 'ghostnode', 'installed' => $INST, 'remote' => $M, 'ahead' => 1, 'error' => '', 'commits' => [['sha' => $M, 'subject' => 'Fork', 'date' => '']]]]]]));
};
$status('aus');
$inf = uf_info();
t($inf['state'] === 'aus' && $inf['host'] === 'freigabe.site.test' && count($inf['teile']) === 2 && $inf['teile']['webseite']['branch'] === 'main', 'Stand: Freigabe-Seite, Teile mit festem Zweig, ohne Update-Passkey „aus“');

// ---------- Anfrage ----------
$_SESSION['sv_stepup'] = ['uid' => (int)$uO['id'], 'until' => time() + 300];
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/ghostnode freigabe passkey neu/'), 'ohne Update-Passkey: keine Anfrage (Hinweis auf „passkey neu“)');
$status('an', ['seite' => false]);
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/DNS-Eintrag/'), 'ohne Freigabe-Seite (DNS): keine Anfrage');
$status('an', ['sperre' => true]);
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/sperre aus/'), 'Update-Sperre (Not-Aus gesehen): keine Anfrage');
$status('an');
t(throws(fn() => uf_request($uS, 'webseite', $C[1]), '/nur die Besitzerin/'), 'anderer Superuser → keine Anfrage');
t(throws(fn() => uf_request($uO + ['preview' => 1], 'webseite', $C[1]), '/nur die Besitzerin/'), '„Ansicht als Rolle“ → keine Anfrage');
t(throws(fn() => uf_request($uO, 'webseite', substr($C[1], 0, 12)), '/vollständigen Commit/'), 'kurzer Commit → abgelehnt');
t(throws(fn() => uf_request($uO, 'webseite', str_repeat('9', 40)), '/kein neuer Stand/'), 'Commit nicht in der Liste des Agents → abgelehnt');
t(throws(fn() => uf_request($uO, 'mastodon', $C[1]), '/kein neuer Stand/'), 'Commit eines anderen Teils → abgelehnt');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/Not-Aus/'), 'Not-Aus → keine Anfrage');
set_setting('discord_nsfw_off', '0');
unset($_SESSION['sv_stepup']);
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/Passwort und 2FA/'), 'Zentrale: ohne Passwort + 2FA → keine Anfrage');
$_SESSION['sv_stepup'] = ['uid' => (int)$uO['id'], 'until' => time() + 300];
$r1 = uf_request($uO, 'webseite', strtoupper($C[1]));
$j = $jobs();
t($r1['action'] === 'update_commit' && $r1['arg'] === 'webseite ' . $C[1] && $r1['status'] === 'offen' && count($j) === 1 && $j[0]['id'] === $r1['job_id'] && $j[0]['rid'] === $r1['rid']
    && $j[0]['action'] === 'update_commit' && !isset($j[0]['approval']) && !isset($j[0]['via']), 'Anfrage: Auftrag mit Anfrage-ID für den Agent, ohne jede Freigabe');
t(!empty(uf_request($uO, 'webseite', $C[1])['existing']) && count($jobs()) === 1, 'gleiche Anfrage noch einmal → dieselbe, kein zweiter Auftrag');
t(!array_filter(fg_open(), fn($r) => $r['action'] === 'update_commit') && count(uf_open()) === 1, 'Admin-App (fg_open) sieht Update-Anfragen nicht');
$dev = ['id' => 1, 'user_id' => (int)$uO['id'], 'name' => 'Handy', 'kind' => 'phone', 'pubkey' => '', 'key_fp' => ''];
t(throws(fn() => fg_decide($uO, $dev, (string)$r1['rid'], true, 'AAAA'), '/Passkey/') && fg_row((string)$r1['rid'])['status'] === 'offen', 'Gerät (Admin-App/Uhr) kann Update-Anfragen nie freigeben');
t(throws(fn() => sv_request('update_commit', 'webseite ' . $C[1]), '/Unbekannter Auftrag/'), 'sv_request kennt update_commit nicht');
t(!function_exists('uf_options') && !function_exists('uf_finish') && !str_contains((string)file_get_contents(__DIR__ . '/../../webauthn.php'), 'upd_') && !str_contains((string)file_get_contents(__DIR__ . '/../../assets/js/webauthn.js'), 'data-wa-update'),
    'die Hauptseite hat keinen Weg mehr, eine Update-Freigabe abzufragen (kein Endpunkt, kein Skript)');
t(!str_contains((string)file_get_contents(__DIR__ . '/../../tools/admin-devices.php'), 'passkey-schluessel'), 'Terminal-Werkzeug liefert keine Anmelde-Passkeys mehr (alter Weg entfernt)');

// ---------- durchgehend: Agent legt Angebot ab → Passkey → Ablage → Agent prüft selbst ----------
// Der Agent läuft auf dem Server als root und prüft Besitzer root (Passkey-Ordner, Superuser-Liste, Freigabe-Seite) und chown – als anderer
// Benutzer kann er kein Angebot ablegen. Klar melden statt eines Folgefehlers (CI: tools/ci/php-tests.sh startet diesen Test mit sudo).
if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    t(false, 'Agent-Teil läuft nur als root (wie auf dem Server) – Test als root starten, z. B. sudo -E php tools/tests/updfreigabe_test.php');
    echo "\nupdfreigabe_test ($engine): $n Tests, $fails Fehler\n"; exec('rm -rf ' . escapeshellarg($tmp)); exit(1);
}
$ag = $tmp . '/ag'; @mkdir($ag . '/etc/update-passkeys', 0700, true); chmod($ag . '/etc/update-passkeys', 0700); chmod($ag . '/etc', 0755); chmod($ag, 0755);
$priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($priv)['key'];
$priv2 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem2 = openssl_pkey_get_details($priv2)['key'];
$fpOf = fn(string $p) => hash('sha256', base64_decode((string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $p)));
$cred = random_bytes(24); $cred2 = random_bytes(24);
foreach ([[$pem, $cred, 'freigabe.site.test'], [$pem2, $cred2, 'site.test']] as [$p, $c, $rp]) {   // zweiter = Passkey der Hauptseite (darf nie gelten)
    $fp = $fpOf($p); file_put_contents("$ag/etc/update-passkeys/$fp.pem", $p); file_put_contents("$ag/etc/update-passkeys/$fp.conf", "alg=-7\ncred=" . $b64u($c) . "\nrp=$rp\n");
    chmod("$ag/etc/update-passkeys/$fp.pem", 0600); chmod("$ag/etc/update-passkeys/$fp.conf", 0600);
}
$agent = (string)file_get_contents(__DIR__ . '/../../server/libexec/ghostnode-agent.py');
file_put_contents("$tmp/agent.py", "ROOT_SCRIPT='/x'\nAPP_GROUP='root'\n" . substr($agent, strpos($agent, "\n", strpos($agent, 'APP_GROUP = ')) + 1));
file_put_contents("$tmp/ag.py", '
import sys, json, importlib.util, os, glob
T, AG, SV, ST, CMD = sys.argv[1:6]
spec = importlib.util.spec_from_file_location("agent", T + "/agent.py"); a = importlib.util.module_from_spec(spec); sys.argv = ["agent"]; spec.loader.exec_module(a)
a.root_script_ok = lambda: (True, ""); a.upd_web_panic = lambda: False
a.RES = SV + "/results"; a.LOG = AG + "/agent.log"; a.APPROVALS_USED = AG + "/used.json"; a.SUPERUSERS = SV + "/../superusers"
a.UPD_PASSKEYS = AG + "/etc/update-passkeys"; a.UPD_COUNTS = AG + "/etc/counts.json"; a.UPD_LOCK = AG + "/etc/sperre"; a.UPD_WEB = ST; a.UPD_ANSWERS = SV + "/upd-antworten"
a.UPD_PENDING = AG + "/offen"; a.UPD_PIN_DIR = AG + "/pins"; a.conf = lambda: {"DOMAIN": "site.test", "WEB_DIR": AG + "/web"}
a.upd_target = lambda teil, sha, fetch=True: (True, {"branch": "main", "installed": "0" * 40, "commits": [{"sha": sha, "subject": "Neu <b>", "date": "", "author": "t <t@x>", "committer": "t <t@x>", "merge": False, "signiert": False, "bereinigt": False}], "ahead": 1, "merges": 0, "root_paths": [], "root_more": 0})
calls = []; a.sh = lambda cmd, t=20, inp=None: (calls.append(" ".join(cmd[4:])), (0, "ok"))[1]
if CMD == "angebot":
    for f in sorted(glob.glob(SV + "/requests/*.json")):
        r = json.load(open(f)); os.unlink(f)
        a.upd_offer(r, r["id"], r["arg"], r["by"], 0)
    print(json.dumps({"ok": True}))
else:
    a.upd_answers(0); print(json.dumps({"calls": calls}))');
$py = function (string $cmd) use ($tmp, $ag) {
    return json_decode((string)shell_exec('python3 -I ' . escapeshellarg("$tmp/ag.py") . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($ag) . ' ' . escapeshellarg(SV_DIR) . ' ' . escapeshellarg(UF_STATIC_DIR) . ' ' . $cmd . ' 2>&1'), true);
};
$res = fn(string $job) => json_decode((string)@file_get_contents(SV_DIR . '/results/' . $job . '.json'), true);
$py('angebot');
$page = json_decode((string)@file_get_contents(UF_STATIC_DIR . '/a/' . $r1['rid'] . '.json'), true);
t(is_array($page) && $page['rp'] === 'freigabe.site.test' && $page['sha'] === $C[1] && $page['post'] === 'https://site.test/freigabe-ablage.php' && ($res($r1['job_id'])['state'] ?? '') === 'läuft',
    'Agent legt das Angebot auf die Freigabe-Seite (rpId freigabe.<DOMAIN>, Commit, Ablage-Adresse)');
uf_sync(); $row = fg_row((string)$r1['rid']);
t($row['agent_state'] === 'angeboten' && str_contains((string)$row['agent_note'], 'https://freigabe.site.test/#a=' . $r1['rid']) && uf_link($row) === 'https://freigabe.site.test/#a=' . $r1['rid'], 'Zentrale: Stand „angeboten“ + Link zur Freigabe-Seite');
$assert = function (array $page, $key, string $credId, string $origin, string $rp, int $cnt, int $flags = 0x05) use ($b64u) {
    $ad = hash('sha256', $rp, true) . chr($flags) . pack('N', $cnt);
    $c = json_encode(['type' => 'webauthn.get', 'challenge' => $page['challenge'], 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    openssl_sign($ad . hash('sha256', $c, true), $sig, $key, OPENSSL_ALGO_SHA256);
    return ['t' => 'a', 'rid' => $page['rid'], 'id' => $b64u($credId), 'cdj' => $b64u($c), 'ad' => $b64u($ad), 'sig' => $b64u($sig)];
};
$FO = 'https://freigabe.site.test';
// Ablage: Herkunft, Form, offene Angebote, einmal
$body = json_encode($assert($page, $priv, $cred, $FO, 'freigabe.site.test', 1));
[$code] = uf_ablage('POST', 'https://site.test', $body); t($code === 403, 'Ablage: Herkunft der Hauptseite → 403');
[$code] = uf_ablage('POST', 'https://evil.test', $body); t($code === 403, 'Ablage: fremde Herkunft → 403');
[$code] = uf_ablage('GET', $FO, ''); t($code === 405, 'Ablage: nur POST');
[$code, $hdr] = uf_ablage('OPTIONS', $FO, ''); t($code === 204 && ($hdr['Access-Control-Allow-Origin'] ?? '') === $FO, 'Ablage: CORS nur für die Freigabe-Seite');
[$code] = uf_ablage('POST', $FO, str_repeat('x', UF_ABLAGE_MAX + 1)); t($code === 413, 'Ablage: zu groß → 413');
[$code] = uf_ablage('POST', $FO, json_encode(['t' => 'a', 'rid' => str_repeat('f', 16), 'id' => 'AA', 'cdj' => 'AA', 'ad' => 'AA', 'sig' => 'AA'])); t($code === 404, 'Ablage: kein offenes Angebot → 404');
[$code] = uf_ablage('POST', $FO, json_encode(['t' => 'a', 'rid' => $r1['rid'], 'id' => '<x>', 'cdj' => 'AA', 'ad' => 'AA', 'sig' => 'AA'])); t($code === 400, 'Ablage: Form falsch → 400');
[$code, $hdr, $out] = uf_ablage('POST', $FO, $body);
t($code === 200 && !empty($out['ok']) && is_file(SV_DIR . '/upd-antworten/a-' . $r1['rid'] . '.json') && fg_row((string)$r1['rid'])['status'] === 'offen', 'Ablage: Antwort gespeichert – die Webseite gibt dabei nichts frei');
[$code] = uf_ablage('POST', $FO, $body); t($code === 409, 'Ablage: zweite Antwort → 409 (überschreibt nie)');
$out = $py('pruefen');
t(($res($r1['job_id'])['state'] ?? '') === 'ok' && ($out['calls'] ?? []) === ['bash /x update --yes'], 'Agent prüft die abgelegte Antwort selbst → Update gestartet (' . json_encode($out) . ' ' . json_encode($res($r1['job_id'])) . ')');
uf_sync(); $row = fg_row((string)$r1['rid']);
t($row['status'] === 'freigegeben' && $row['agent_state'] === 'angenommen' && str_contains((string)$row['agent_note'], 'Passkey-Freigabe'), 'Zentrale: Ergebnis übernommen (freigegeben, angenommen)');
// Anmelde-Herkunft und Passkey der Hauptseite werden vom Agent abgelehnt
$try = function (string $origin, string $rp, $key, string $credId, int $cnt) use ($uO, $C, $py, $res, $assert, $FO, $db) {
    $db->exec("UPDATE admin_approvals SET status = 'abgelaufen' WHERE status = 'offen'");
    $r = uf_request($uO, 'webseite', $C[0]); $py('angebot');
    $page = json_decode((string)file_get_contents(UF_STATIC_DIR . '/a/' . $r['rid'] . '.json'), true);
    [$code] = uf_ablage('POST', $FO, json_encode($assert($page, $key, $credId, $origin, $rp, $cnt)));
    $out = $py('pruefen'); $x = $res($r['job_id']);
    return [$code, $x['state'] ?? '', (string)($x['out'] ?? ''), $out['calls'] ?? null];
};
[$code, $st, $why, $calls] = $try('https://site.test', 'site.test', $priv, $cred, 5);
t($code === 200 && $st === 'abgelehnt' && str_contains($why, 'Herkunft') && $calls === [], 'Agent: Bestätigung mit Herkunft der Hauptseite (https://site.test) → abgelehnt');
[$code, $st, $why, $calls] = $try($FO, 'site.test', $priv, $cred, 6);
t($st === 'abgelehnt' && str_contains($why, 'rpId') && $calls === [], 'Agent: rpId der Hauptseite → abgelehnt');
[$code, $st, $why, $calls] = $try($FO, 'freigabe.site.test', $priv2, $cred2, 7);
t($st === 'abgelehnt' && str_contains($why, 'gehört nicht zu freigabe.site.test') && $calls === [], 'Agent: Anmelde-Passkey (rpId der Hauptseite) zählt nie');
[$code, $st, $why, $calls] = $try($FO, 'freigabe.site.test', $priv, $cred, 8);
t($st === 'ok' && $calls === ['bash /x update --yes'], 'Agent: danach wieder gültig (Zähler steigt)');

// ---------- Registrierung: Ablage nur für offene Registrierungen ----------
$reg = str_repeat('b', 16);
[$code] = uf_ablage('POST', $FO, json_encode(['t' => 'r', 'reg' => $reg, 'id' => 'AAAA', 'cdj' => 'AAAA', 'att' => 'AAAA'])); t($code === 404, 'Ablage Registrierung: ohne offene Registrierung → 404');
file_put_contents(UF_STATIC_DIR . '/r/' . $reg . '.json', '{}');
[$code] = uf_ablage('POST', $FO, json_encode(['t' => 'r', 'reg' => $reg, 'id' => 'AAAA', 'cdj' => 'AAAA', 'att' => 'AAAA']));
[$code2] = uf_ablage('POST', $FO, json_encode(['t' => 'r', 'reg' => $reg, 'id' => 'BBBB', 'cdj' => 'BBBB', 'att' => 'BBBB']));
t($code === 200 && $code2 === 409 && str_contains((string)file_get_contents(SV_DIR . '/upd-antworten/r-' . $reg . '.json'), 'AAAA'), 'Ablage Registrierung: einmal, nie überschrieben');

// ---------- Karte ----------
auth_start_session($uO); $me = current_user(true);
$_SESSION['sv_stepup'] = ['uid' => (int)$uO['id'], 'until' => time() + 300];
$db->exec("UPDATE admin_approvals SET status = 'abgelaufen' WHERE status = 'offen'");
$r3 = uf_request($uO, 'webseite', $C[0]); $py('angebot');
$card = sv_upd_card();
t(str_contains($card, 'class="panel sz-m sv-upd"') && str_contains($card, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; mehr') && !str_contains($card, '<script>alert'), 'Karte: 4-Spalten-Raster (sz-m), Betreffzeilen escaped');
t(str_contains($card, 'href="https://freigabe.site.test/#a=' . $r3['rid'] . '"') && str_contains($card, 'Zur Freigabe-Seite') && !str_contains($card, 'data-wa-') && !str_contains($card, '<script'), 'Karte: nur Link zur Freigabe-Seite, kein Freigabe-Knopf/Skript auf der Webseite');
t(str_contains($card, 'signiertes Tag vom PC') && str_contains($card, 'git des Servers'), 'Karte: beide Wege und die Grenze ehrlich erklärt');
t(str_contains($card, 'als root ausführt: server/ghostnode-root.sh') && str_contains($card, '>Merge</span>') && str_contains($card, 'nicht signiert') && str_contains($card, '· signiert') && str_contains($card, 'Steuerzeichen entfernt') && str_contains($card, 'Mia &lt;m@x&gt;'),
    'Karte: Warnung bei server/, Merge-, Signatur- und Steuerzeichen-Markierung, Autor escaped');
t(str_contains($card, 'läuft der gesamte Code in Containern mit Zugriff auf die Mastodon-Datenbank'), 'Karte: Mastodon-Fork – Root-Markierung nur Faustregel, alle Änderungen prüfen');
t(preg_match('/name="sha" value="' . $C[1] . '" checked/', $card) === 1 && str_contains($card, 'value="sv_upd_req"'), 'Karte: neuester Commit vorausgewählt, Formular „Update anfragen“');
$status('aus', ['seite' => false, 'sperre' => true]);
$card2 = sv_upd_card();
t(str_contains($card2, 'ghostnode freigabe passkey neu') && str_contains($card2, 'DNS-Eintrag') && str_contains($card2, 'sperre aus') && preg_match('/<button class="btn btn-sm" disabled[^>]*>Update anfragen/', $card2) === 1,
    'Karte ohne Passkey/DNS mit Sperre: Befehle erklärt, „Update anfragen“ aus');
$status('an');

// ---------- Claude-Konnektor: nur Anfrage ----------
$tools = array_column(mcca_tools($uO, ['family' => 'claude', 'client' => ['name' => 'Test']]), null, 'name');
t(isset($tools['update_freigeben']) && $tools['update_freigeben']['scope'] === 'aktionen.write' && $tools['update_freigeben']['inputSchema']['properties']['commit']['pattern'] === '^[0-9a-f]{40}$'
    && array_keys(UF_TEILE_MCP) === array_keys(UF_TEILE), 'Claude: Werkzeug update_freigeben (Schreib-Recht, nur 40-Hex, gleiche Teile)');
$db->exec("UPDATE admin_approvals SET status = 'abgelaufen' WHERE status = 'offen'"); $clear();
unset($_SESSION['sv_stepup']);
$cr = ($tools['update_freigeben']['handler'])(['teil' => 'webseite', 'commit' => $C[1]]);
$jc = $jobs();
t(($cr['data']['status'] ?? '') === 'wartet_auf_freigabe' && count($jc) === 1 && ($jc[0]['via'] ?? '') === 'claude' && !isset($jc[0]['approval']) && str_contains((string)$cr['text'], 'freigabe.site.test'),
    'Claude: legt nur Anfrage + Auftrag (via claude, ohne Freigabe) an, Antwort nennt die Freigabe-Seite');
t(throws(fn() => ($tools['update_freigeben']['handler'])(['teil' => 'webseite', 'commit' => substr($C[1], 0, 7)]), '/vollständigen Commit/'), 'Claude: kurzer Commit → abgelehnt');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => ($tools['update_freigeben']['handler'])(['teil' => 'webseite', 'commit' => $C[0]]), '/Not-Aus/'), 'Claude: Not-Aus → keine Anfrage');
set_setting('discord_nsfw_off', '0');

echo "\nupdfreigabe_test ($engine): $n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
