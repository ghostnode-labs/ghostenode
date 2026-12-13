<?php
/**
 * RootAdmin → Admin in den Diensten (Gameserver-Panel, Mastodon, Pixelfed, 🔞 Darkroom, 💬 GhostChat) – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite).
 * Die Webseite gibt hier nur heraus, welches OIDC-„sub“ (= Konto-Nummer, siehe oidc_id_token) zu den RootAdmins gehört, und schreibt
 * das Ergebnis ins Protokoll. Welche Namen RootAdmins sind, bestimmt allein root (/etc/ghostnode/superusers, Eingabe über stdin).
 *   php tools/sso-admin.php subs < superusers        → {"subs": {"name": "<sub>", …}}  (nur aktive Konten MIT dem Recht des Dienstes)
 *        --dienst=pelican|mastodon|pixelfed|darkroom|matrix  Recht des Dienstes (panel.access, social.access, pixelfed.access, darkroom.access, chat.access)
 *                                                     muss vorhanden sein; Darkroom stattdessen dieselbe Prüfung wie das Tor beim Abgleich
 *                                                     (dr_deny_reason: Verified 18+, nicht gesperrt/gebannt/abgelaufen, Recht darkroom.access
 *                                                     bei Sperre „hart“) – sonst nie Admin; GhostChat (Besitzerin 2026-12-13, Entscheidung „A“): chat.access
 *                                                     UND dieselbe Tor-Prüfung wie der Darkroom (dr_deny_reason) UND Zwei-Faktor eingerichtet – ein
 *                                                     Synapse-Admin könnte sich per Admin-API in die 🔞-Räume setzen; ohne das fällt der Admin beim
 *                                                     nächsten Abgleich weg (entzogen wird nur, was der Abgleich selbst vergab)
 *   php tools/sso-admin.php user NAME                 → {"sub": "…", "username": "…", "email": "…"} (für „ghostnode mastodon sso verknuepfen“)
 *   php tools/sso-admin.php log --dienst=… < {"granted": [sub…], "revoked": [sub…]}   → Protokoll-Einträge (Admin → Protokoll)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';

const SSOA_ROOT = ['id' => null, 'username' => 'ghostnode-root'];
const SSOA_NAMES = ['pelican' => 'Gameserver-Panel', 'mastodon' => 'Mastodon', 'pixelfed' => 'Pixelfed', 'darkroom' => 'Darkroom', 'matrix' => 'GhostChat (Matrix)'];

/** Website-Konto zum Namen (ohne „@“, Groß/Klein egal) oder null */
function ssoa_user(string $name): ?array {
    $name = ltrim(trim($name), '@');
    if (!preg_match('/^[A-Za-z0-9_.@ -]{2,60}$/', $name)) return null;
    $st = site_db()->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?)');
    $st->execute([$name]);
    $id = (int)$st->fetchColumn();
    $u = $id ? user_load($id) : null;
    return $u && (!isset($u['active']) || (int)$u['active']) ? $u : null;
}
/** RootAdmin-Namen (eine Zeile je Name, # = Kommentar) → [name => sub] für Konten, die den Dienst nutzen dürfen */
function ssoa_subs(string $list, string $svc): array {
    $perm = OIDC_SERVICE_APPS[$svc][2];
    $out = [];
    foreach (preg_split('/\R/', $list) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#') continue;
        $u = ssoa_user($l);
        if (!$u) continue;
        if ($svc === 'darkroom') {   // 🔞 Admin nur mit Verified 18+ – genau die Prüfung des Abgleichs (Recht darkroom.access nur bei Sperre „hart“)
            require_once __DIR__ . '/../inc/modules/darkroom.php'; if (dr_deny_reason($u, true) !== '') continue;
        } elseif (!in_array($perm, $u['permissions'] ?? wa_permissions($u), true)) continue;
        if ($svc === 'matrix' && !ssoa_matrix_admin_ok($u)) continue;   // 💬 Synapse-Admin nur, wer selbst durchs 🔞-Tor käme (+ 2FA)
        $out[strtolower(ltrim($l, '@'))] = (string)$u['id'];
    }
    return $out;
}
/**
 * 💬 GhostChat: Synapse-Server-Admin (Admin-API: make_room_admin, Räume lesen, Konten) nur für RootAdmins, die JETZT selbst durch das Tor des
 * Darkroom kämen – dr_deny_reason($u, true): Verified 18+, nicht gesperrt/gebannt/abgelaufen, Recht darkroom.access bei Sperre „hart“ (Not-Aus
 * zählt hier nicht: der schließt GhostChat selbst) – UND Zwei-Faktor eingerichtet. Jeder Fehler → nein (fail closed).
 */
function ssoa_matrix_admin_ok(array $u): bool {
    try {
        require_once __DIR__ . '/../inc/modules/darkroom.php';
        return dr_deny_reason($u, true) === '' && dr_2fa_reason(user_load((int)$u['id']) ?: $u) === '';
    } catch (Throwable $e) {
        error_log('sso-admin: GhostChat-Admin-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return false;
    }
}
function ssoa_log(string $svc, array $r): int {
    $n = 0;
    foreach (['granted' => 'vergeben', 'revoked' => 'entzogen'] as $k => $verb) {
        foreach ((array)($r[$k] ?? []) as $sub) {
            if (!preg_match('/^\d{1,12}$/', (string)$sub)) continue;
            $u = user_load((int)$sub);
            audit('Dienst-Admin ' . $verb, SSOA_NAMES[$svc] . ': ' . ($u ? '@' . $u['username'] : '#' . $sub) . ' (RootAdmin über GhostNode-Anmeldung)', 'security', SSOA_ROOT);
            $n++;
        }
    }
    return $n;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $cmd = $argv[1] ?? '';
    $opt = [];
    foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
    $svc = (string)($opt['dienst'] ?? '');
    try {
        if (in_array($cmd, ['subs', 'log'], true) && !isset(SSOA_NAMES[$svc])) throw new InvalidArgumentException('--dienst=pelican|mastodon|pixelfed|darkroom|matrix fehlt.');
        if ($cmd === 'subs') { echo json_encode(['subs' => (object)ssoa_subs((string)stream_get_contents(STDIN), $svc)]), "\n"; exit(0); }
        if ($cmd === 'log') { echo json_encode(['logged' => ssoa_log($svc, json_decode((string)stream_get_contents(STDIN), true) ?: [])]), "\n"; exit(0); }
        if ($cmd === 'user') {
            $u = ssoa_user((string)($argv[2] ?? ''));
            if (!$u) throw new InvalidArgumentException('Kein aktives Konto mit diesem Namen auf der Webseite.');
            echo json_encode(['sub' => (string)$u['id'], 'username' => (string)$u['username'], 'email' => oidc_email($u)], JSON_UNESCAPED_UNICODE), "\n";
            exit(0);
        }
        fwrite(STDERR, "Aufruf: php tools/sso-admin.php subs|log --dienst=pelican|mastodon|pixelfed|darkroom|matrix  |  user NAME\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
        exit(1);
    }
}
