<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 👑 SuperAdmin – Kommandozeile für den Root-Server (nur CLI, nie über den Browser: tools/ ist per .htaccess gesperrt und das Skript prüft PHP_SAPI).
 * Aufruf über ghostnode-root.sh („ghostnode superadmin …“, Block „gn-superuser“) als Web-Benutzer:
 *   php tools/superadmin.php list           SuperAdmins (eine Zeile je Konto: NAME<TAB>aktiv|inaktiv) + „# Besitzerin: NAME“
 *   php tools/superadmin.php add NAME       Rolle „SuperAdmin“ vergeben
 *   php tools/superadmin.php del NAME       Rolle „SuperAdmin“ entziehen
 * Besitzerin 2026-12-19: „RootAdmin/SuperAdmin vergeben/entziehen: 2FA bleibt Pflicht – via Terminal frei.“ Im Terminal (root) ohne 2FA, weil
 * Konsolenzugang = Besitz. Es handelt im Namen der Besitzerin (auth_account) über die vorhandene Rollen-Logik roles_assign/roles_remove mit
 * Kontext „terminal“ (gilt nur im PHP-CLI, roles_ctx_terminal) – alle übrigen Regeln bleiben: nie an die Besitzerin, letzter aktiver Admin …
 * Jede Änderung steht im Audit-Log („… · über Terminal (root)“).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once __DIR__ . '/../inc/core/common.php';
require_once __DIR__ . '/../inc/core/auth.php';
require_once __DIR__ . '/../inc/core/roles.php';

$args = array_slice($argv, 1);
$cmd = (string)($args[0] ?? 'list');
$out = function (string $s) { fwrite(STDOUT, $s . "\n"); };
$fail = function (string $s, int $rc = 1) { fwrite(STDERR, "✖ $s\n"); exit($rc); };
/** Benutzername wie im Root-Script (su_py ok): 3–32 Zeichen, Buchstaben/Ziffern/_ . -, nie mit . oder - am Anfang */
$nameOk = fn(string $n) => (bool)preg_match('/^[\p{L}\p{N}_][\p{L}\p{N}_.\-]{2,31}$/u', $n);
/** Konto zum Namen (ohne „@“, Groß/Klein egal – auch bei Umlauten) */
$find = function (string $n): ?array {
    $n = mb_strtolower(ltrim(trim($n), '@'));
    foreach (site_db()->query('SELECT id, username FROM users') as $r) if (mb_strtolower((string)$r['username']) === $n) return user_load((int)$r['id']);
    return null;
};
try {
    $role = role_by_slug('superadmin');
    if (!$role) $fail('Rolle „SuperAdmin“ fehlt in der Datenbank (ghostnode update bzw. ghostnode migrate ausführen).');
    $owner = auth_account();
    switch ($cmd) {
        case 'list':
            foreach (roles_members((int)$role['id'], '', 1000) as $m) $out((string)$m['username'] . "\t" . ((int)$m['active'] ? 'aktiv' : 'inaktiv'));
            if ($owner) $out('# Besitzerin: ' . (string)$owner['username'] . ' (steht über SuperAdmin)');
            break;
        case 'add':
        case 'del':
            $name = ltrim((string)($args[1] ?? ''), '@');
            if ($name === '') $fail('Aufruf: ' . $cmd . ' NAME', 2);
            if (!$nameOk($name)) $fail('Ungültiger Benutzername: ' . $name . ' (3–32 Zeichen: Buchstaben, Ziffern, _ . -; nicht mit . oder - am Anfang)', 2);
            if (!$owner) $fail('Keine Besitzerin gefunden – SuperAdmin verwaltet nur sie.');
            $t = $find($name);
            if (!$t) $fail('Kein Konto „' . $name . '“ auf der Webseite.');
            $has = in_array((int)$role['id'], array_map(fn($x) => (int)$x['id'], roles_user_rows((int)$t['id'])), true);
            if ($cmd === 'add' && $has) { $out('„' . $t['username'] . '“ ist schon SuperAdmin – nichts geändert.'); break; }
            if ($cmd === 'del' && !$has) $fail('„' . $t['username'] . '“ ist kein SuperAdmin (Liste: ghostnode superadmin list).');
            $ctx = ['via' => 'terminal'];
            $msg = $cmd === 'add' ? roles_assign($owner, (int)$t['id'], (int)$role['id'], $ctx) : roles_remove($owner, (int)$t['id'], (int)$role['id'], $ctx);
            $out($msg . ' (über Terminal, ohne 2FA – im Audit-Log vermerkt)');
            break;
        default:
            $fail('Unbekannt: ' . $cmd . ' (list | add NAME | del NAME)', 2);
    }
} catch (RoleDenied $e) { $fail($e->getMessage()); }
catch (Throwable $e) { $fail('Fehler: ' . $e->getMessage()); }
