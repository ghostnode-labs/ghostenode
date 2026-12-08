<?php
require_once __DIR__ . '/lib/rootsrc.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für ⬆️ Update-Freigabe per Passkey (inc/modules/updfreigabe.php, inc/admin/update_card.php, webauthn.php?a=upd_*, Claude-Werkzeug update_freigeben):
 * nur die Besitzerin fragt an (Passwort + 2FA in der Zentrale), nie während Not-Aus, nur vollständige Commits aus der Liste des Agents; nie auf einem
 * Gerät entschieden (fg_decide lehnt ab, App sieht die Anfrage nicht); Optionen (Challenge = SHA-256 des festen Textes, nur eingetragene Passkeys,
 * Nutzerprüfung Pflicht); Abschluss mit echter ES256-Signatur (Wegwerf-Schlüssel) → Auftragsdatei mit vollständiger Bestätigung, die der Python-Teil
 * des Root-Agents (upd_passkey_check) selbst annimmt; Ablehnungen (UV, Herkunft, Challenge, fremder Passkey, Wiederholung, abgelaufen);
 * Karte (escaped, Knöpfe nur für die Besitzerin, Einrichtungs-Hinweis); Claude legt nur Anfragen an.
 * Nur Attrappen: Agent-Ordner + Status in einem Wegwerf-Ordner, keine echten Konten.
 *   php tools/tests/updfreigabe_test.php            (SQLite)
 *   php my.php tools/tests/updfreigabe_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnuf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.61';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/modules/mcpconn_aktionen.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function why(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage(); } return '(kein Fehler)'; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema(); fg_schema();
set_setting('server_stepup', '0'); set_setting('discord_nsfw_off', '0'); set_setting('webauthn_rp_id', ''); set_setting('site_url', 'https://site.test');
$jobs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };

// ---------- Konten + Passkeys (ES256, Wegwerf-Schlüssel) ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(2));
$owner = auth_account(); if (!$owner) { auth_create('ufown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$db->prepare('INSERT INTO roles (name, is_system) VALUES (?, 0)')->execute(['UF' . $sfx]); $rid0 = (int)$db->lastInsertId();
foreach (['admin.access', 'system.manage'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid0, $p]);
$S = auth_create('ufsup' . $sfx, $PW, $rid0);
file_put_contents(SV_SUPERUSERS_FILE, $owner['username'] . "\nufsup$sfx\n");
$uO = user_load((int)$owner['id']); $uS = user_load($S);
t(sv_is_superuser($uO) && sv_is_superuser($uS) && uf_is_owner($uO) && !uf_is_owner($uS), 'Besitzerin + zweiter Superuser angelegt (' . $engine . ')');

final class UfKey {
    public $priv; public string $pem; public string $cred; public int $cnt = 0;
    public function __construct() {
        $this->priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->pem = openssl_pkey_get_details($this->priv)['key']; $this->cred = random_bytes(32);
    }
    /** Antwort wie aus dem Browser (navigator.credentials.get) */
    public function get(string $challenge, array $o = []): array {
        $flags = $o['flags'] ?? (PK_F_UP | PK_F_UV);
        $ad = hash('sha256', $o['rp'] ?? 'site.test', true) . chr($flags) . pack('N', $o['count'] ?? ++$this->cnt);
        $c = json_encode(['type' => 'webauthn.get', 'challenge' => pk_b64u($o['challenge'] ?? $challenge), 'origin' => $o['origin'] ?? 'https://site.test', 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
        openssl_sign($ad . hash('sha256', $c, true), $sig, $this->priv, OPENSSL_ALGO_SHA256);
        return ['id' => pk_b64u($o['cred'] ?? $this->cred), 'type' => 'public-key', 'clientDataJSON' => pk_b64u($c), 'authenticatorData' => pk_b64u($ad), 'signature' => pk_b64u($sig), 'userHandle' => ''];
    }
}
$store = function (int $uid, UfKey $k, string $name) use ($db) {
    $db->prepare("INSERT INTO webauthn_credentials (user_id, cred_hash, cred_id, public_key, alg, sign_count, name, cls, created) VALUES (?, ?, ?, ?, -7, 0, ?, 'passkey', ?)")
       ->execute([$uid, hash('sha256', $k->cred), pk_b64u($k->cred), $k->pem, $name, date('Y-m-d H:i:s')]);
};
$kO = new UfKey(); $kO2 = new UfKey(); $kS = new UfKey();
$store((int)$uO['id'], $kO, 'iPhone der Besitzerin'); $store((int)$uO['id'], $kO2, 'Zweiter Passkey'); $store($S, $kS, 'Passkey Superuser');
$fpO = uf_fp($kO->pem); $fpO2 = uf_fp($kO2->pem); $fpS = uf_fp($kS->pem);
$der = base64_decode((string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $kO->pem));
t(preg_match('/^[0-9a-f]{64}$/', $fpO) === 1 && $fpO === hash('sha256', $der) && $fpO !== $fpO2, 'Fingerabdruck = SHA-256 des SPKI (wie Root-Script/Agent)');

// ---------- Stand vom Agent (status.json) ----------
$C = [str_repeat('1', 40), str_repeat('2', 40)]; $INST = str_repeat('0', 40); $M = str_repeat('3', 40);
$status = function (string $state, array $keys) use ($C, $INST, $M) {
    file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => ''], 'backup' => ['keep_days' => 14],
        'update_info' => ['checked' => time(), 'passkeys' => ['state' => $state, 'count' => count($keys), 'keys' => $keys, 'error' => $state === 'fehler' ? 'Passkey-Ordner hat falsche Rechte' : ''],
            'teile' => ['webseite' => ['branch' => 'main', 'installed' => $INST, 'remote' => $C[1], 'ahead' => 2, 'error' => '',
                'commits' => [['sha' => $C[1], 'subject' => 'Neu: <script>alert(1)</script> & mehr', 'date' => '2026-12-08T10:00:00+01:00'], ['sha' => $C[0], 'subject' => 'eins', 'date' => '2026-12-07T10:00:00+01:00']]],
                'mastodon' => ['branch' => 'ghostnode', 'installed' => $INST, 'remote' => $M, 'ahead' => 1, 'error' => '', 'commits' => [['sha' => $M, 'subject' => 'Fork', 'date' => '']]]]]]));
};
$key = fn(UfKey $k, string $rp = 'site.test') => ['fp' => uf_fp($k->pem), 'cred' => pk_b64u($k->cred), 'rp' => $rp, 'alg' => -7];
$status('aus', []);
t(uf_info()['state'] === 'aus' && count(uf_info()['teile']) === 2, 'Stand: ohne Update-Passkeys „aus“, Teile gemeldet');

// ---------- Anfrage ----------
$_SESSION['sv_stepup'] = ['uid' => (int)$uO['id'], 'until' => time() + 300];
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/kein Passkey für Update-Freigaben eingetragen.*passkey add/'), 'ohne eingetragenen Update-Passkey: keine Anfrage (Hinweis auf den Befehl)');
$status('an', [$key($kO), $key($kS)]);   // kS: Passkey eines anderen Kontos (würde die Webseite nie anbieten)
t(uf_info()['state'] === 'an' && count(uf_info()['keys']) === 2, 'Stand: Passkeys vom Agent übernommen');
t(throws(fn() => uf_request($uS, 'webseite', $C[1]), '/nur die Besitzerin/'), 'anderer Superuser → keine Anfrage');
t(throws(fn() => uf_request($uO + ['preview' => 1], 'webseite', $C[1]), '/nur die Besitzerin/'), '„Ansicht als Rolle“ → keine Anfrage');
t(throws(fn() => uf_request($uO, 'webseite', substr($C[1], 0, 12)), '/vollständigen Commit/'), 'kurzer Commit → abgelehnt');
t(throws(fn() => uf_request($uO, 'webseite', str_repeat('9', 40)), '/kein neuer Stand/'), 'Commit nicht in der Liste des Agents (zurück/seitwärts) → abgelehnt');
t(throws(fn() => uf_request($uO, 'bot', $C[1]), '/Unbekannter Teil/'), 'unbekannter Teil → abgelehnt');
t(throws(fn() => uf_request($uO, 'mastodon', $C[1]), '/kein neuer Stand/'), 'Commit eines anderen Teils → abgelehnt');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/Not-Aus/'), 'Not-Aus → keine Anfrage');
set_setting('discord_nsfw_off', '0');
unset($_SESSION['sv_stepup']);
t(throws(fn() => uf_request($uO, 'webseite', $C[1]), '/Passwort und 2FA/'), 'Zentrale: ohne Passwort + 2FA → keine Anfrage');
$_SESSION['sv_stepup'] = ['uid' => (int)$uO['id'], 'until' => time() + 300];
$r1 = uf_request($uO, 'webseite', strtoupper($C[1]));
t($r1['action'] === 'update_commit' && $r1['arg'] === 'webseite ' . $C[1] && (int)$r1['self_req'] === 1 && $r1['status'] === 'offen' && !$jobs(), 'Anfrage angelegt (Besitzerin, offen, noch kein Auftrag)');
t(!empty(uf_request($uO, 'webseite', $C[1])['existing']), 'gleiche Anfrage noch einmal → dieselbe');
t(!array_filter(fg_open(), fn($r) => $r['action'] === 'update_commit') && count(uf_open()) === 1, 'App (fg_open) sieht Update-Anfragen nicht – nur die Zentrale');
$dev = ['id' => 1, 'user_id' => (int)$uO['id'], 'name' => 'Handy', 'kind' => 'phone', 'pubkey' => '', 'key_fp' => ''];
t(throws(fn() => fg_decide($uO, $dev, (string)$r1['rid'], true, 'AAAA'), '/nur mit dem Passkey/') && throws(fn() => fg_decide($uO, $dev, (string)$r1['rid'], false), '/nur mit dem Passkey/')
    && fg_row((string)$r1['rid'])['status'] === 'offen', 'Gerät (Admin-App/Uhr) kann Update-Anfragen weder freigeben noch ablehnen');
t(throws(fn() => sv_request('update_commit', 'webseite ' . $C[1]), '/Unbekannter Auftrag/'), 'normaler Server-Auftrag „update_commit“ ohne Passkey unmöglich (sv_request)');

// ---------- Optionen ----------
$ch = uf_challenge($r1);
t($ch === hash('sha256', "gn-update-v1\n" . $r1['rid'] . "\n" . $r1['job_id'] . "\nwebseite\n" . $C[1] . "\n" . $r1['expires'], true), 'Challenge = SHA-256 von „gn-update-v1\\nAnfrage\\nAuftrag\\nteil\\nsha\\ngültig bis“');
$opt = uf_options($uO, (string)$r1['rid']);
t($opt['challenge'] === pk_b64u($ch) && $opt['rpId'] === 'site.test' && $opt['userVerification'] === 'required' && $opt['allowCredentials'] === [['type' => 'public-key', 'id' => pk_b64u($kO->cred)]],
    'Optionen: Challenge vom Server, rpId, UV Pflicht, nur eingetragene Passkeys der Besitzerin (nicht ihr zweiter, nicht fremde)');
t(throws(fn() => uf_options($uS, (string)$r1['rid']), '/nur die Besitzerin/'), 'Optionen: anderer Superuser → abgelehnt');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => uf_options($uO, (string)$r1['rid']), '/Not-Aus/') && throws(fn() => uf_finish($uO, (string)$r1['rid'], $kO->get($ch)), '/Not-Aus/'), 'Not-Aus: keine Optionen, keine Freigabe');
set_setting('discord_nsfw_off', '0');
$status('an', [$key($kO, 'other.test')]);
t(throws(fn() => uf_options($uO, (string)$r1['rid']), '/Keiner deiner Passkeys/'), 'Passkey für eine andere rpId eingetragen → nicht angeboten');
$status('an', [$key($kO), $key($kS)]);

// ---------- Abschluss: Ablehnungen ----------
$rid = (string)$r1['rid'];
t(throws(fn() => uf_finish($uO, $rid, $kO->get($ch, ['flags' => PK_F_UP])), '/PIN|Fingerabdruck/'), 'ohne Nutzerprüfung (UV) → abgelehnt');
t(throws(fn() => uf_finish($uO, $rid, $kO->get($ch, ['origin' => 'https://evil.test'])), '/Herkunft/'), 'fremde Herkunft → abgelehnt');
t(throws(fn() => uf_finish($uO, $rid, $kO->get($ch, ['rp' => 'evil.test'])), '/rpId/'), 'fremde rpId → abgelehnt');
t(throws(fn() => uf_finish($uO, $rid, $kO->get(hash('sha256', 'anderer Auftrag', true))), '/Challenge|Anfrage/'), 'Bestätigung für einen anderen Auftrag → abgelehnt');
t(throws(fn() => uf_finish($uO, $rid, $kO2->get($ch)), '/nicht für Update-Freigaben eingetragen/'), 'zweiter (nicht eingetragener) Passkey der Besitzerin → abgelehnt');
t(throws(fn() => uf_finish($uO, $rid, $kS->get($ch)), '/nicht für Update-Freigaben eingetragen/'), 'Passkey eines anderen Kontos → abgelehnt');
$bad = $kO->get($ch); $bad['signature'] = pk_b64u(str_repeat("\x30", 70));
t(throws(fn() => uf_finish($uO, $rid, $bad), '/Signatur/'), 'falsche Signatur → abgelehnt');
t(throws(fn() => uf_finish($uS, $rid, $kS->get($ch)), '/nur die Besitzerin/'), 'Abschluss durch anderen Superuser → abgelehnt');
t(fg_row($rid)['status'] === 'offen' && !$jobs(), 'nach Ablehnungen: Anfrage offen, kein Auftrag');

// ---------- Abschluss: gültig → Auftrag mit Bestätigung für den Agent ----------
$res = uf_finish($uO, $rid, $kO->get($ch));
$j = $jobs(); $row = fg_row($rid);
t($res['ok'] && $row['status'] === 'freigegeben' && $row['key_fp'] === $fpO && count($j) === 1, 'gültig → freigegeben, ein Auftrag');
$a = $j[0]['approval'] ?? [];
t($j[0]['id'] === $row['job_id'] && $j[0]['action'] === 'update_commit' && $j[0]['arg'] === 'webseite ' . $C[1] && $j[0]['by'] === $uO['username'] && !isset($j[0]['via'])
    && $a['kind'] === 'passkey' && $a['rid'] === $rid && $a['fp'] === $fpO && $a['exp'] === (int)$row['expires'] && $a['id'] === pk_b64u($kO->cred)
    && isset($a['cdj'], $a['ad'], $a['sig']), 'Auftragsdatei: Bestätigung vollständig (Anfrage, Fingerabdruck, Ablauf, clientDataJSON, authenticatorData, Signatur)');
t((int)$db->query('SELECT sign_count FROM webauthn_credentials WHERE cred_hash = ' . $db->quote(hash('sha256', $kO->cred)))->fetchColumn() === $kO->cnt, 'Zähler der Webseite nachgezogen');
t(throws(fn() => uf_finish($uO, $rid, $kO->get($ch)), '/schon/'), 'Wiederholung → abgelehnt (Anfrage schon freigegeben)');

// ---------- Root-Agent prüft dieselbe Bestätigung selbst (Python-Teil, Wegwerf-Ordner) ----------
$upk = $tmp . '/upk'; mkdir($upk, 0700);
file_put_contents("$upk/$fpO.pem", $kO->pem); chmod("$upk/$fpO.pem", 0600);
file_put_contents("$upk/$fpO.conf", "alg=-7\ncred=" . pk_b64u($kO->cred) . "\nrp=site.test\n"); chmod("$upk/$fpO.conf", 0600);
$agent = file_get_contents(__DIR__ . '/../../server/libexec/ghostnode-agent.py');
$agent = "ROOT_SCRIPT='/x'\nAPP_GROUP='root'\n" . substr($agent, strpos($agent, "\n", strpos($agent, 'APP_GROUP = ')) + 1);
file_put_contents("$tmp/agent.py", $agent);
file_put_contents("$tmp/check.py", '
import sys, json, importlib.util, os
T = sys.argv[1]; job = json.load(open(sys.argv[2]))
spec = importlib.util.spec_from_file_location("agent", T + "/agent.py"); a = importlib.util.module_from_spec(spec); sys.argv = ["agent"]; spec.loader.exec_module(a)
a.UPD_PASSKEYS = T + "/upk"; a.UPD_COUNTS = T + "/counts.json"; a.APPROVALS_USED = T + "/used.json"
ok3 = a.upd_passkey_check(job["approval"], job["id"], job["arg"].replace("webseite", "mastodon"), domain="site.test")
ok4 = a.upd_passkey_check(job["approval"], job["id"], job["arg"], domain="evil.test")
ok1 = a.upd_passkey_check(job["approval"], job["id"], job["arg"], domain="site.test")
ok2 = a.upd_passkey_check(job["approval"], job["id"], job["arg"], domain="site.test")
print(json.dumps([ok1, ok2, ok3, ok4], ensure_ascii=False))');
$jf = glob(SV_DIR . '/requests/*.json')[0];
$out = shell_exec('python3 -I ' . escapeshellarg("$tmp/check.py") . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($jf) . ' 2>&1');
$py = json_decode((string)$out, true);
t(is_array($py) && $py[0][0] === true, 'Root-Agent nimmt die von der Webseite abgelegte Bestätigung selbst an (' . trim((string)$out) . ')');
t(is_array($py) && $py[1][0] === false && str_contains($py[1][1], 'schon benutzt'), 'Root-Agent: dieselbe Bestätigung nur einmal');
t(is_array($py) && $py[2][0] === false && str_contains($py[2][1], 'Challenge'), 'Root-Agent: Bestätigung gilt nicht für einen anderen Teil (Challenge)');
t(is_array($py) && $py[3][0] === false && str_contains($py[3][1], 'Herkunft'), 'Root-Agent: Herkunft muss https://DOMAIN aus der Root-Konfiguration sein');
$clear();

// ---------- Ablauf ----------
$r2 = uf_request($uO, 'mastodon', $M);
$ch2 = uf_challenge($r2);
$db->prepare('UPDATE admin_approvals SET expires = ? WHERE rid = ?')->execute([time() - 5, $r2['rid']]);
t(throws(fn() => uf_finish($uO, (string)$r2['rid'], $kO->get($ch2)), '/abgelaufen|nicht gefunden|schon/') && !$jobs(), 'abgelaufene Anfrage → nicht freigebbar');

// ---------- Ergebnis des Agents (fg_sync) ----------
file_put_contents(SV_DIR . '/results/' . $row['job_id'] . '.json', json_encode(['id' => $row['job_id'], 'state' => 'abgelehnt', 'out' => 'Signatur des Passkeys ungültig.']));
fg_sync();
t(fg_row($rid)['agent_state'] === 'abgelehnt' && str_contains((string)fg_row($rid)['agent_note'], 'Passkey'), 'Ergebnis des Agents übernommen (abgelehnt + Grund)');

// ---------- Karte ----------
auth_start_session($uO); $me = current_user(true);
$_SESSION['sv_stepup'] = ['uid' => (int)$uO['id'], 'until' => time() + 300];
t($me && (int)$me['id'] === (int)$uO['id'], 'Karte: als Besitzerin angemeldet');
$r3 = uf_request($uO, 'webseite', $C[0]);
$card = sv_upd_card();
t(str_contains($card, 'class="panel sz-m sv-upd"') && str_contains($card, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; mehr') && !str_contains($card, '<script>alert'), 'Karte: 4-Spalten-Raster (sz-m), Betreffzeilen escaped');
t(str_contains($card, 'signiertes Tag vom PC'), 'Karte: beide Wege erklärt');
{
    t(str_contains($card, 'data-wa-update="' . $r3['rid'] . '"') && str_contains($card, 'Mit Passkey freigeben') && !str_contains($card, 'onclick') && !str_contains($card, '<script'), 'Karte (Besitzerin): Knopf „Mit Passkey freigeben“ über data-Attribut, kein Inline-Skript');
    t(preg_match('/name="sha" value="' . $C[1] . '" checked/', $card) === 1 && str_contains($card, 'value="sv_upd_req"'), 'Karte: neuester Commit vorausgewählt, Formular „Update anfragen“');
}
$status('aus', []);
$card2 = sv_upd_card();
t(str_contains($card2, 'ghostnode freigabe passkey add') && str_contains($card2, 'nicht eingerichtet') && str_contains($card2, 'data-wa-update="' . $r3['rid'] . '" disabled'), 'Karte ohne Update-Passkey: Einrichtungs-Befehl, Knöpfe aus');
t(str_contains($card2, fg_fp_show($fpO)) && preg_match('/<button class="btn btn-sm" disabled[^>]*>Update anfragen/', $card2) === 1, 'Karte ohne Update-Passkey: Fingerabdrücke der eigenen Passkeys, „Update anfragen“ aus');
$status('an', [$key($kO)]);

// ---------- Claude-Konnektor: nur Anfrage ----------
$tools = array_column(mcca_tools($uO, ['family' => 'claude', 'client' => ['name' => 'Test']]), null, 'name');
t(isset($tools['update_freigeben']) && $tools['update_freigeben']['scope'] === 'aktionen.write' && $tools['update_freigeben']['inputSchema']['properties']['commit']['pattern'] === '^[0-9a-f]{40}$'
    && array_keys(UF_TEILE_MCP) === array_keys(UF_TEILE), 'Claude: Werkzeug update_freigeben (Schreib-Recht, nur 40-Hex, gleiche Teile)');
$db->exec("UPDATE admin_approvals SET status = 'abgelaufen' WHERE status = 'offen'");
unset($_SESSION['sv_stepup']);   // Claude braucht kein Passwort + 2FA – freigegeben wird ohnehin nur mit dem Passkey
$cr = null; $err = why(function () use ($tools, &$cr, $C) { $cr = ($tools['update_freigeben']['handler'])(['teil' => 'webseite', 'commit' => $C[1]]); });
$rowC = $cr ? fg_row((string)(fg_recent((int)$uO['id'], 1)[0]['rid'] ?? '')) : null;
t($cr && ($cr['data']['status'] ?? '') === 'wartet_auf_freigabe' && $rowC && (int)$rowC['self_req'] === FG_SELF_CLAUDE && $rowC['action'] === 'update_commit' && !$jobs(), 'Claude: legt nur eine Anfrage an (' . ($cr['text'] ?? $err) . ')');
t(str_contains((string)($cr['text'] ?? ''), 'Passkey') && str_contains((string)($cr['text'] ?? ''), 'Admin-Zentrale'), 'Claude: Antwort nennt den Passkey in der Zentrale');
t(throws(fn() => ($tools['update_freigeben']['handler'])(['teil' => 'webseite', 'commit' => substr($C[1], 0, 7)]), '/vollständigen Commit/'), 'Claude: kurzer Commit → abgelehnt');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => ($tools['update_freigeben']['handler'])(['teil' => 'webseite', 'commit' => $C[0]]), '/Not-Aus/'), 'Claude: Not-Aus → keine Anfrage');
set_setting('discord_nsfw_off', '0');
$chC = uf_challenge($rowC);
$resC = uf_finish($uO, (string)$rowC['rid'], $kO->get($chC));
$jC = $jobs();
t($resC['ok'] && count($jC) === 1 && ($jC[0]['via'] ?? '') === 'claude' && ($jC[0]['approval']['kind'] ?? '') === 'passkey', 'Claude-Anfrage: Freigabe nur mit dem Passkey in der Zentrale, Auftrag mit „via: claude“');
t(throws(fn() => fg_decide($uO, $dev, (string)$rowC['rid'], true, 'AAAA')), 'Claude-Anfrage: auch nicht auf dem Gerät freigebbar');

// ---------- Werkzeug fürs Terminal (tools/admin-devices.php passkey-schluessel) ----------
$pre = $tmp . '/prepend.php';
file_put_contents($pre, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : ''));
$cli = function (array $args) use ($pre): array {
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'auto_prepend_file=' . $pre, '-d', 'display_errors=stderr', __DIR__ . '/../../tools/admin-devices.php'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]); $o = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); return [proc_close($p), json_decode((string)$o, true)];
};
[$rc, $o] = $cli(['passkey-schluessel', fg_fp_show($fpO)]);
t($rc === 0 && $o['fp'] === $fpO && $o['pubkey'] === base64_encode($der) && $o['alg'] === -7 && $o['cred'] === pk_b64u($kO->cred) && $o['is_owner'] === true && $o['rp'] === 'site.test'
    && $o['owner'] === $uO['username'] && !str_contains(json_encode($o), 'PRIVATE'), 'Terminal-Werkzeug: öffentlicher Schlüssel, Algorithmus, Schlüssel-ID, rpId – nur Besitzerin');
[$rc, $o] = $cli(['passkey-schluessel', $fpS]);
t($rc === 1 && str_contains((string)($o['error'] ?? ''), 'Kein Passkey der Besitzerin'), 'Terminal-Werkzeug: Passkey eines anderen Kontos → Fehler');
[$rc, $o] = $cli(['passkey-liste']);
t($rc === 0 && count($o['passkeys']) === 2 && !in_array($fpS, array_column($o['passkeys'], 'fp'), true), 'Terminal-Werkzeug: Liste nur mit Passkeys der Besitzerin');

echo "\nupdfreigabe_test ($engine): $n Tests, $fails Fehler\n";
@array_map('unlink', glob($tmp . '/*/*/*') ?: []); exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
