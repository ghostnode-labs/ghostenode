<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für tools/superadmin.php („ghostnode superadmin …“ im Terminal) und den Kontext „terminal“ in inc/core/roles.php (roles_ctx_terminal).
 * Besitzerin 2026-12-19: „RootAdmin/SuperAdmin vergeben/entziehen: 2FA bleibt Pflicht – via Terminal frei.“ – im Terminal ohne 2FA, in der
 * Zentrale weiter nur mit frischer echter 2FA. Nur Attrappen (Wegwerf-Datenbank), keine echten Konten.
 *   php tools/tests/superadmin_cli_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/superadmin_cli_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsacli-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };

// ---------- Konten
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3));
$owner = auth_account(); if (!$owner) { auth_create('saown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$ANNA = auth_create('SaAnna' . $sfx, $PW, 1, 'Anna');          // Admin-Konto, soll SuperAdmin werden
$NORM = auth_create('sanorm' . $sfx, $PW, roles_default_id() ?: 1, 'Normal');
$S = role_by_slug('superadmin');
t((bool)$S, 'Rolle SuperAdmin vorhanden (' . $engine . ')');
$isSa = fn(int $uid) => in_array((int)$S['id'], array_map(fn($r) => (int)$r['id'], roles_user_rows($uid)), true);

// ---------- Kommandozeile (gleiche Datenbank)
$wrap = $tmp . '/wrap.php';
file_put_contents($wrap, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = ' . var_export($GLOBALS['__db_cfg'] ?? null, true) . '; if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' $argv = array_merge([' . var_export($root . '/tools/superadmin.php', true) . '], array_slice($argv, 1)); $_SERVER["argv"] = $argv; require ' . var_export($root . '/tools/superadmin.php', true) . ';');
$cli = function (array $a) use ($wrap) {
    $p = proc_open(array_merge([PHP_BINARY, $wrap], $a), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    fclose($pp[0]); $out = stream_get_contents($pp[1]); $err = stream_get_contents($pp[2]); $rc = proc_close($p);
    return [$rc, $out, $err];
};
$anna = (string)user_load($ANNA)['username'];
[$rc, $out] = $cli(['list']);
t($rc === 0 && !str_contains($out, $anna) && str_contains($out, '# Besitzerin: ' . $owner['username']), 'list: noch kein SuperAdmin, Besitzerin genannt');
$a0 = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Rolle vergeben' AND detail LIKE ?", ['%über Terminal (root)%']);
[$rc, $out, $err] = $cli(['add', '@' . strtolower($anna)]);
t($rc === 0 && $isSa($ANNA) && str_contains($out, 'ohne 2FA'), 'add @name (Groß/Klein egal, ohne 2FA) → SuperAdmin vergeben' . ($rc ? " ($err)" : ''));
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Rolle vergeben' AND detail LIKE ?", ['%über Terminal (root)%']) === $a0 + 1
  && (int)$one("SELECT user_id FROM audit_log WHERE action = 'Rolle vergeben' AND detail LIKE ? ORDER BY id DESC LIMIT 1", ['%über Terminal (root)%']) === $O, 'Audit „Rolle vergeben … · über Terminal (root)“ im Namen der Besitzerin');
[$rc, $out] = $cli(['list']); t($rc === 0 && str_contains($out, $anna . "\taktiv"), 'list zeigt den neuen SuperAdmin');
[$rc, $out] = $cli(['add', $anna]); t($rc === 0 && str_contains($out, 'schon SuperAdmin'), 'add doppelt → „schon SuperAdmin“, nichts geändert');
[$rc, , $err] = $cli(['add', (string)$owner['username']]); t($rc === 1 && str_contains($err, 'Besitzerin steht über SuperAdmin') && !$isSa($O), 'Besitzerin bekommt die Rolle nie');
[$rc, , $err] = $cli(['del', (string)$owner['username']]); t($rc === 1 && str_contains($err, 'kein SuperAdmin'), 'Besitzerin entziehen → nichts zu entziehen (sie steht darüber)');
[$rc, , $err] = $cli(['add', 'gibtsnicht' . $sfx]); t($rc === 1 && str_contains($err, 'Kein Konto'), 'unbekanntes Konto → Fehler');
foreach (['-x', '.ab', 'a', 'x;id', 'a$(id)'] as $bad) { [$rc] = $cli(['add', $bad]); t($rc === 2, 'ungültiger Name abgelehnt: ' . $bad); }
[$rc] = $cli(['add']); [$rc2] = $cli(['weg']); t($rc === 2 && $rc2 === 2, 'fehlender Name / unbekannter Befehl → Aufruf-Fehler');
[$rc, $out, $err] = $cli(['del', $anna]);
t($rc === 0 && !$isSa($ANNA) && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Rolle entzogen' AND detail LIKE ?", ['%über Terminal (root)%']) >= 1, 'del → SuperAdmin entzogen, Audit „über Terminal (root)“' . ($rc ? " ($err)" : ''));
[$rc, , $err] = $cli(['del', $anna]); t($rc === 1 && str_contains($err, 'kein SuperAdmin'), 'del ohne Rolle → Fehler');

// ---------- Kontext „terminal“: nur im CLI, nie über App/API/Web; Zentrale weiter nur mit frischer Bestätigung
t(roles_ctx_terminal(['via' => 'terminal']) && !roles_ctx_terminal(['via' => 'web', 'stepup' => true]) && !roles_ctx_terminal([]), 'roles_ctx_terminal: nur via „terminal“ (und nur im PHP-CLI)');
t(throws(fn() => roles_assign(user_load($O), $ANNA, (int)$S['id'], ['via' => 'web']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$isSa($ANNA), 'Zentrale ohne frische Bestätigung → verweigert');
t(throws(fn() => roles_assign(user_load($O), $ANNA, (int)$S['id'], ['via' => 'api', 'stepup' => true]), '/nie über/') && !$isSa($ANNA), 'API/App/Bot → verweigert');
t(throws(fn() => roles_assign(user_load($ANNA), $NORM, (int)$S['id'], ['via' => 'terminal']), '/nur die Besitzerin/') && !$isSa($NORM), 'auch „terminal“: nur im Namen der Besitzerin (andere Handelnde → verweigert)');
$src = (string)file_get_contents($root . '/inc/core/roles.php');
t(str_contains($src, "function roles_ctx_terminal(array \$ctx): bool { return (\$ctx['via'] ?? '') === 'terminal' && PHP_SAPI === 'cli'; }"), 'roles_ctx_terminal prüft PHP_SAPI === cli (Web nie)');
$hits = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    $p = (string)$f;
    if (!str_ends_with($p, '.php') || str_contains($p, '/tools/') || str_contains($p, '/.claude/') || str_contains($p, '/vendor/') || str_contains($p, '/data/')) continue;
    if (preg_match("/'via'\s*=>\s*'terminal'/", (string)file_get_contents($p))) $hits[] = substr($p, strlen($root) + 1);
}
t($hits === [], 'kein Web-Code übergibt „via => terminal“ (nur tools/superadmin.php)' . ($hits ? ': ' . implode(', ', $hits) : ''));
$tool = (string)file_get_contents($root . '/tools/superadmin.php');
t(str_contains($tool, "if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }") && trim((string)file_get_contents($root . '/tools/.htaccess')) === 'Require all denied', 'Werkzeug nur CLI, tools/ per .htaccess gesperrt');

echo "\n" . ($n - $fails) . "/$n Tests ok ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
