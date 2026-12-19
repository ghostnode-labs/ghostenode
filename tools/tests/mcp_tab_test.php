<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → 🧠 MCP-Zugänge (inc/admin/mcp_tab.php + inc/modules/mcpvault.php).
 * Nur Mocks: RootAdmin-Liste und mcp-web.env liegen in einem Wegwerf-Ordner, der MCP-Dienst ist ein Platzhalter ($GLOBALS['__mcp_transport']).
 * Läuft auf beiden Treibern (Audit-Protokoll in der Datenbank):
 *   php tools/tests/mcp_tab_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/mcp_tab_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmcp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'www.example.org';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require $root . '/inc/admin/mcp_tab.php';
require $root . '/inc/admin/nav.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
$view = function (): string { ob_start(); admin_mcp_view(); return (string)ob_get_clean(); };

// ---------- Einstellungen: nur 127.0.0.1, gültiger Schlüssel
$key = str_repeat('k', 30) . bin2hex(random_bytes(10));
$env = $tmp . '/mcp-web.env';
putenv('GN_MCP_ENV=' . $env);
t(!mcp_ready(), 'ohne Datei: nicht eingerichtet');
file_put_contents($env, "GN_MCP_URL='https://evil.example:443'\nGN_MCP_ADMIN_KEY='$key'\n");
t(!mcp_ready() && mcp_cfg(true)['url'] === '', 'fremde Adresse → abgelehnt (Schlüssel geht nie nach außen)');
file_put_contents($env, "GN_MCP_URL='http://127.0.0.1:18099'\nGN_MCP_ADMIN_KEY='kurz'\n");
t(mcp_cfg(true)['key'] === '', 'zu kurzer Schlüssel → abgelehnt');
file_put_contents($env, "GN_MCP_URL='http://127.0.0.1:18099'\nGN_MCP_ADMIN_KEY='$key'\nEVIL=\$(touch $tmp/evil)\n");
t(mcp_cfg(true)['url'] === 'http://127.0.0.1:18099' && mcp_ready() && !file_exists("$tmp/evil"), 'gültige Datei gelesen, nie ausgeführt');
t(mcp_public_url() === 'https://mcp.example.org/mcp', 'Adresse für KI-Clients aus der Domain (ohne www)');

// ---------- Platzhalter-Dienst
$calls = []; $svcTokens = []; $down = false;
$GLOBALS['__mcp_transport'] = function (string $m, string $url, array $hd, ?string $body) use (&$calls, &$svcTokens, &$down, $key) {
    $calls[] = ['m' => $m, 'url' => $url, 'h' => $hd, 'b' => $body ? json_decode($body, true) : null];
    if ($down) return [0, ''];
    if (!in_array('Authorization: Bearer ' . $key, $hd, true)) return [401, '{"ok":false}'];
    $p = substr($url, strlen('http://127.0.0.1:18099/admin/'));
    $b = $body ? json_decode($body, true) : [];
    if ($m === 'POST' && $p === 'tokens') {
        $id = 't_' . bin2hex(random_bytes(6));
        $svcTokens[$id] = ['id' => $id, 'name' => $b['name'], 'scopes' => $b['write'] ? ['read', 'write'] : ['read'], 'created' => time(), 'created_by' => $b['by'], 'last_used' => 0, 'revoked' => 0];
        return [200, json_encode(['ok' => true, 'token' => 'gnmcp_' . str_repeat('A', 43), 'entry' => $svcTokens[$id]])];
    }
    if ($m === 'POST' && $p === 'tokens/revoke') {
        if (!isset($svcTokens[$b['id']])) return [400, '{"ok":false,"message":"Token nicht gefunden."}'];
        $svcTokens[$b['id']]['revoked'] = time(); $svcTokens[$b['id']]['revoked_by'] = $b['by'];
        return [200, json_encode(['ok' => true, 'entry' => $svcTokens[$b['id']]])];
    }
    if ($p === 'tokens') return [200, json_encode(['ok' => true, 'tokens' => array_values($svcTokens)])];
    if ($p === 'status') return [200, json_encode(['ok' => true, 'version' => '0.1.0', 'sessions' => 2, 'protected' => ['00-Core'], 'vault' => ['ready' => true, 'head' => 'abc1234', 'last_error' => '']])];
    if (str_starts_with($p, 'audit')) return [200, json_encode(['ok' => true, 'entries' => [['t' => '2026-12-04T10:00:00Z', 'client' => 'claude-desktop', 'tool' => 'memory_update', 'path' => 'Projekte/<b>x</b>.md', 'ok' => true, 'commit' => str_repeat('f', 40)],
        ['t' => '2026-12-04T10:01:00Z', 'client' => 'x', 'tool' => 'memory_create', 'path' => 'a.md', 'ok' => false, 'code' => 'sha_mismatch']]])];
    return [404, '{}'];
};
t(mcp_admin_call('GET', '../../etc') === [0, []] && mcp_admin_call('GET', 'tokens?x=1') === [0, []] && !$calls, 'nur bekannte Verwaltungs-Wege');

// ---------- Rechte: nur RootAdmin
$pw = 'Test-Passwort-123!';
$uname = 'mcpadm' . bin2hex(random_bytes(3));
$uid = auth_create($uname, $pw, 1, 'MCP-Admin');
$x = user_load($uid);
$_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)];
t(current_user(true) !== null, 'Test-Admin angemeldet');
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n");
t(!mcp_tab_visible(), 'kein RootAdmin → Bereich unsichtbar');
t(throws(fn() => admin_mcp_post('mcp_issue', ['name' => 'claude']), '/Nur RootAdmins/') && !$calls, 'kein RootAdmin → kein Token');
t(throws(fn() => admin_mcp_post('mcp_revoke', ['id' => 't_000000000000']), '/Nur RootAdmins/') && !$calls, 'kein RootAdmin → kein Sperren');
t(str_contains($view(), 'nur RootAdmins') && !str_contains($view(), 'Token ausstellen'), 'Ansicht ohne RootAdmin: nur Hinweis');
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n@" . $uname . "\n");
t(mcp_tab_visible(), 'RootAdmin → Bereich sichtbar');

// ---------- Ausstellen nur mit erneuter Bestätigung
t(throws(fn() => admin_mcp_post('mcp_issue', ['name' => '<script>']), '/Name/') && !$calls, 'ungültiger Name → kein Aufruf');
t(throws(fn() => admin_mcp_post('mcp_issue', ['name' => 'claude', 'password' => 'falsch'])) && !$calls, 'ohne Bestätigung (Passwort/2FA) → kein Token');
test_2fa_session((int)($uid));   // Bestätigung wie nach sv_stepup()
$msg = admin_mcp_post('mcp_issue', ['name' => 'claude-desktop']);
$c = end($calls);
t(str_contains($msg, 'ausgestellt') && $c['m'] === 'POST' && $c['url'] === 'http://127.0.0.1:18099/admin/tokens' && $c['b'] === ['name' => 'claude-desktop', 'write' => true, 'by' => '@' . $uname], 'Token ausstellen: lesen + schreiben, ausgestellt von @Person');
t(($_SESSION['mcp_new']['token'] ?? '') === 'gnmcp_' . str_repeat('A', 43), 'neues Token nur in der Sitzung (einmal anzeigen)');
$a = $db->prepare("SELECT level, detail FROM audit_log WHERE action = 'MCP: Token ausgestellt' AND username = ? ORDER BY id DESC"); $a->execute([$uname]); $row = $a->fetch(PDO::FETCH_ASSOC);
t($row && $row['level'] === 'security' && str_contains($row['detail'], 'claude-desktop (lesen + schreiben, t_') && !str_contains($row['detail'], 'gnmcp_'), "Audit: Sicherheits-Eintrag ohne Token ($engine)");
$h1 = $view();
t(str_contains($h1, 'gnmcp_' . str_repeat('A', 43)) && str_contains($h1, 'nur dieses eine Mal'), 'Ansicht: neues Token einmal sichtbar');
t(!str_contains($view(), 'gnmcp_' . str_repeat('A', 43)), 'zweites Laden: Token weg');
$_SESSION['mcp_new'] = ['token' => 'gnmcp_' . str_repeat('B', 43), 'name' => 'x', 'write' => true, 'id' => 't_1', 'uid' => $uid + 999, 'until' => time() + 600];
t(!str_contains($view(), 'gnmcp_' . str_repeat('B', 43)), 'Token einer anderen Person wird nie gezeigt');
admin_mcp_post('mcp_issue', ['name' => 'Gemini Web', 'readonly' => '1']);
t(end($calls)['b']['write'] === false, 'Nur lesen → write=false');
t(!str_contains($h1, $key) && !str_contains($view(), $key), 'Verwaltungsschlüssel nie im HTML');

// ---------- Ansicht
$svcTokens[array_key_first($svcTokens)]['name'] = '<img src=x onerror=alert(1)>';
$h = $view();
t(str_contains($h, 'sz-xl') && str_contains($h, 'sz-m') && str_contains($h, 'sz-s') && str_contains($h, 'sz-l') && substr_count($h, '<div') === substr_count($h, '</div>'), '4er-Raster (sz-*), Tags geschlossen');
t(!str_contains($h, '<img src=x') && str_contains($h, '&lt;img src=x') && !str_contains($h, '<b>x</b>'), 'Namen und Pfade escaped');
t(str_contains($h, 'https://mcp.example.org/mcp') && str_contains($h, 'ghostnode-vault') && str_contains($h, 'claude mcp add --transport http ghostnode-vault') && str_contains($h, 'mcp-remote'), 'Anleitung: Name, Adresse, Claude Code, Konfigurationsdatei');
t(str_contains($h, '<th scope="col">Client</th>') && substr_count($h, 'name="action" value="mcp_revoke"') === 2 && str_contains($h, 'aria-label="Token „'), 'Tabelle mit Spaltenköpfen, Sperren je aktivem Token');
t(str_contains($h, 'abc1234') && str_contains($h, '00-Core') && str_contains($h, 'memory_update') && str_contains($h, 'sha_mismatch') && str_contains($h, 'fffffff'), 'Stand + letzte Änderungen (mit Commit)');

// ---------- Sperren
t(throws(fn() => admin_mcp_post('mcp_revoke', ['id' => '../x']), '/Unbekanntes Token/'), 'Sperren: nur gültige IDs');
$id = array_key_first($svcTokens);
$msg = admin_mcp_post('mcp_revoke', ['id' => $id]);
t(str_contains($msg, 'gesperrt') && !empty($svcTokens[$id]['revoked']) && end($calls)['b'] === ['id' => $id, 'by' => '@' . $uname], 'Sperren über die Verwaltung');
$a = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'MCP: Token gesperrt' AND username = ? AND level = 'security'"); $a->execute([$uname]);
t((int)$a->fetchColumn() === 1, "Audit: Sperren protokolliert ($engine)");
t(substr_count($view(), 'name="action" value="mcp_revoke"') === 1 && str_contains($view(), 'Gesperrt'), 'gesperrtes Token ohne Knopf, Zustand „Gesperrt“');
$down = true;
t(throws(fn() => admin_mcp_post('mcp_issue', ['name' => 'claude']), '/nicht erreichbar/'), 'Dienst aus → klare Meldung');
t(str_contains($view(), 'nicht erreichbar'), 'Ansicht: Dienst nicht erreichbar');
$down = false;
unlink($env); mcp_cfg(true);
t(str_contains($view(), 'ghostnode mcp install') && throws(fn() => admin_mcp_post('mcp_issue', ['name' => 'x']), '/nicht eingerichtet/'), 'nicht eingerichtet → Anleitung, keine Aktion');
// Verdrahtung in admin.php / Menü
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, "(mcp_tab_visible() ? MCP_ADMIN_TABS : [])") && str_contains($adm, 'isset(MCP_ADMIN_ACTIONS[$act])') && str_contains($adm, 'admin_mcp_view()') && in_array('mcp', ADMIN_NAV_GROUPS['system'][2], true), 'admin.php + Menü „System & Sicherheit“');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
