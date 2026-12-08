<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-App: Geräte auf dem Server verwalten – nur für ghostnode-root.sh („ghostnode admin-geraet neu|liste|sperren“, als Benutzer der Webseite).
 * root ist hier die ausstellende Stelle (wie „ghostnode sshkey“); die Webseite muss dafür nicht offen sein.
 *   php tools/admin-devices.php neu KONTO [--art=handy|uhr] [--name=…] [--tage=N] [--rechte=read,panic,…] [--uhr-gefaehrlich]
 *        → {"ok":true,"code":"ABCD-EFGH-JKLM","uri":"gnadmin://pair?…","device":"gnd_…","valid_until":ts,"account":"…","kind":"phone","scopes":[…]}
 *   php tools/admin-devices.php liste [KONTO]   → {"devices":[…]}
 *   php tools/admin-devices.php sperren GERÄT [GRUND]   → {"ok":true}
 *   php tools/admin-devices.php freigabe-schluessel FINGERABDRUCK   → {"pubkey":"<SPKI Base64>","fp":"…","device":"gnd_…","name":"…","kind":"phone",
 *        "owner":"…","superuser":true,"state":"aktiv","approve":true} – nur der öffentliche Teil; root prüft selbst, dass der SHA-256 zum Fingerabdruck passt
 *   php tools/admin-devices.php freigabe-liste   → {"devices":[{fp, name, kind, owner, superuser, state, approve}]} (Geräte mit Schlüssel)
 * Fehler: {"error":"…"} auf STDOUT und Rückgabewert 1 (Aufruf falsch: 2). Gibt nie Schlüssel aus – die Webseite hat keine privaten Schlüssel.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/admindev.php';

$args = array_slice($argv, 1);
$opt = []; $pos = [];
foreach ($args as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1'; else $pos[] = $a;
}
$cmd = (string)($pos[0] ?? '');
$out = function (array $j, int $rc = 0) { echo json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n"; exit($rc); };
try {
    switch ($cmd) {
        case 'neu': case 'new':
            $uid = ban_resolve_user((string)($pos[1] ?? ''));
            if ($uid <= 0) $out(['error' => 'Konto nicht gefunden.'], 1);
            $kind = ['handy' => 'phone', 'phone' => 'phone', 'uhr' => 'watch', 'watch' => 'watch'][strtolower((string)($opt['art'] ?? 'handy'))] ?? '';
            if ($kind === '') $out(['error' => 'Art: handy oder uhr.'], 2);
            $sc = array_values(array_filter(array_map('trim', explode(',', (string)($opt['rechte'] ?? '')))));
            if ($bad = array_diff($sc, array_keys(ADM_SCOPES))) $out(['error' => 'Unbekannte Freigabe: ' . implode(', ', $bad) . ' (möglich: ' . implode(', ', array_keys(ADM_SCOPES)) . ')'], 2);
            $r = adm_issue(null, $uid, ['name' => (string)($opt['name'] ?? ''), 'kind' => $kind, 'scopes' => $sc, 'days' => (int)($opt['tage'] ?? ADM_DAYS_DEFAULT), 'watch_dangerous' => isset($opt['uhr-gefaehrlich'])]);
            $out(['ok' => true, 'code' => $r['shown'], 'uri' => $r['uri'], 'device' => (string)$r['device']['pub_id'], 'valid_until' => $r['pair_expires'],
                  'account' => (string)(user_load($uid)['username'] ?? ''), 'kind' => $kind, 'scopes' => adm_scopes_parse((string)$r['device']['scopes']), 'expires' => (int)$r['device']['expires']]);
        case 'liste': case 'list':
            $uid = 0;
            if (($pos[1] ?? '') !== '') { $uid = ban_resolve_user((string)$pos[1]); if ($uid <= 0) $out(['error' => 'Konto nicht gefunden.'], 1); }
            $out(['devices' => array_map(fn($d) => adm_device_out($d), adm_devices($uid))]);
        case 'sperren': case 'revoke':
            $d = adm_device_by_pub((string)($pos[1] ?? ''));
            if (!$d) $out(['error' => 'Gerät nicht gefunden (Kennung gnd_…, siehe „liste“).'], 1);
            $why = trim(mb_substr((string)($pos[2] ?? ''), 0, 120)) ?: 'auf dem Server gesperrt';
            if (adm_revoke_row($d, $why, 'root')) {
                $u = user_load((int)$d['user_id']);
                log_record('rechte', 'Admin-App: Gerät gesperrt', ['actor' => 'root', 'actor_id' => null, 'target' => '@' . (string)($u['username'] ?? '?'), 'detail' => adm_device_label($d) . ' · ' . $why . ' · über ghostnode admin-geraet', 'level' => 'warn'], false);
            }
            $out(['ok' => true, 'device' => (string)$d['pub_id']]);
        case 'freigabe-schluessel':   // 🔐 ghostnode freigabe geraet add – öffentlichen Schlüssel zum Fingerabdruck holen (Gerät muss aktiv sein)
            $fp = strtolower((string)preg_replace('/[\s:]+/', '', (string)($pos[1] ?? '')));
            if (!preg_match('/^[0-9a-f]{64}$/', $fp)) $out(['error' => 'Fingerabdruck: 64 Hex-Zeichen (SHA-256, wie in der Zentrale/App).'], 2);
            $st = site_db()->prepare('SELECT * FROM admin_devices WHERE key_fp = ?'); $st->execute([$fp]); $d = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
            if (!$d || (string)$d['pubkey'] === '') $out(['error' => 'Kein gekoppeltes Admin-Gerät mit diesem Fingerabdruck.'], 1);
            $u = user_load((int)$d['user_id']);
            $out(['pubkey' => (string)$d['pubkey'], 'fp' => $fp, 'device' => (string)$d['pub_id'], 'name' => (string)$d['name'], 'kind' => (string)$d['kind'], 'owner' => (string)($u['username'] ?? ''),
                  'superuser' => adm_is_superuser($u), 'state' => adm_device_state($d), 'approve' => in_array('approve', adm_scopes_parse((string)$d['scopes']), true)]);
        case 'freigabe-liste':
            $list = [];
            foreach (adm_devices(0, true) as $d) {
                if ((string)$d['key_fp'] === '') continue;
                $u = user_load((int)$d['user_id']);
                $list[] = ['fp' => (string)$d['key_fp'], 'device' => (string)$d['pub_id'], 'name' => (string)$d['name'], 'kind' => (string)$d['kind'], 'owner' => (string)($u['username'] ?? ''),
                    'superuser' => adm_is_superuser($u), 'state' => adm_device_state($d), 'approve' => in_array('approve', adm_scopes_parse((string)$d['scopes']), true)];
            }
            $out(['devices' => $list]);
    }
} catch (AdmError $e) { $out(['error' => $e->getMessage()], 1); }
catch (Throwable $e) { fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n"); $out(['error' => 'Fehler auf der Webseite.'], 1); }
fwrite(STDERR, "Aufruf: php tools/admin-devices.php neu KONTO [--art=handy|uhr] [--name=…] [--tage=N] [--rechte=…] | liste [KONTO] | sperren GERÄT [GRUND] | freigabe-schluessel FP | freigabe-liste\n");
exit(2);
