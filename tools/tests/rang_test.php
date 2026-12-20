<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für user_rank() (inc/core/roles.php): höchster Rang neben dem Namen – nur Anzeige.
 * Besitzerin > RootAdmin > SuperAdmin > höchste Rolle; „Ansicht als Rolle“ zeigt die simulierte Rolle; öffentliche Seiten unverändert.
 * Nur Testdaten (Wegwerf-Ordner), keine echten Konten.
 *   php tools/tests/rang_test.php            (SQLite)      ·      php tools/ci/my.php tools/tests/rang_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnrang-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db(); $pw = 'Test-Passwort-123!';
$mk = function (string $name, int $pos) use ($db) { $db->prepare('INSERT INTO roles (name, color, position) VALUES (?, ?, ?)')->execute([$name, '#112233', $pos]); return (int)$db->lastInsertId(); };

$owner = auth_account();
if (!$owner) { auth_create('rgown' . bin2hex(random_bytes(2)), $pw, 1, 'Besitzerin'); $owner = auth_account(); }
$OWN = (int)$owner['id'];
$low = $mk('RgNiedrig' . bin2hex(random_bytes(2)), 3); $high = $mk('RgHoch' . bin2hex(random_bytes(2)), 40);
$super = (int)$db->query("SELECT id FROM roles WHERE slug = 'superadmin' ORDER BY id LIMIT 1")->fetchColumn();
if (!$super) { $db->prepare("INSERT INTO roles (name, slug, color, position, is_system) VALUES ('SuperAdmin', 'superadmin', '#aa0000', 99, 1)")->execute(); $super = (int)$db->lastInsertId(); }
$ROOT = auth_create($rn = 'rgroot' . bin2hex(random_bytes(2)), $pw, $low);
$SUP = auth_create('rgsup' . bin2hex(random_bytes(2)), $pw, $low);
$MUL = auth_create('rgmul' . bin2hex(random_bytes(2)), $pw, $low);
$PLAIN = auth_create('rgpl' . bin2hex(random_bytes(2)), $pw, $low);
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$SUP, $super]);
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$MUL, $high]);
foreach ([[$SUP, $super], [$MUL, $high]] as [$u, $r]) $db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$r, $u]);   // role_id = höchste Rolle (wie roles_user_reconcile erwartet)
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n" . $rn . "\n");

$rk = fn(int $id) => user_rank(user_load($id));
t($rk($OWN)['kind'] === 'owner' && str_contains($rk($OWN)['label'], 'Besitzerin'), 'Besitzerin → 👑 Besitzerin');
t($rk($ROOT)['kind'] === 'root' && str_contains($rk($ROOT)['label'], 'RootAdmin'), 'RootAdmin (Server-Liste) → RootAdmin');
t($rk($SUP)['kind'] === 'super' && $rk($SUP)['label'] === (string)$db->query("SELECT name FROM roles WHERE id = $super")->fetchColumn(), 'SuperAdmin-Rolle → SuperAdmin');
t($rk($MUL)['kind'] === 'role' && $rk($MUL)['label'] === (string)$db->query("SELECT name FROM roles WHERE id = $high")->fetchColumn(), 'mehrere Rollen → höchste');
$pl = user_load($PLAIN);
t($rk($PLAIN)['kind'] === 'role' && $rk($PLAIN)['label'] === $pl['role_name'], 'einzelne Rolle → deren Name');
// Listenzeile ohne roles-Schlüssel (wie in admin.php): gleiches Ergebnis
$row = ['id' => $MUL, 'username' => 'x', 'role_name' => 'Egal', 'role_color' => '#fff'];
t(user_rank($row)['kind'] === 'role' && user_rank($row)['label'] !== '', 'Listenzeile ohne Rollenliste → höchste Rolle aus der Datenbank');
// Ansicht als Rolle: simulierte Rolle, nie Besitzerin/RootAdmin
$prev = role_preview_apply(user_load($OWN), $low);
t($prev['preview'] && user_rank($prev)['kind'] === 'role' && user_rank($prev)['label'] === $prev['role_name'], 'Ansicht als Rolle (Besitzerin) → simulierte Rolle');
$prev2 = role_preview_apply(user_load($ROOT), $low);
t(user_rank($prev2)['kind'] === 'role', 'Ansicht als Rolle (RootAdmin) → simulierte Rolle');
t(user_rank(['id' => 0, 'role_name' => 'Gast', 'role_color' => '#abc'])['label'] === 'Gast', 'ohne Konto → role_name');
// Öffentliche Seiten: keine Nutzung von user_rank, Zeigen weiter nur die öffentliche Rolle bzw. die Besitzerin-Marke wie zuvor
foreach (['me.php', 'u.php', 'inc/modules/me.php', 'community.php', 'widgets/online/widget.php'] as $f) {
    $s = is_file("$root/$f") ? (string)file_get_contents("$root/$f") : '';
    t(!str_contains($s, 'user_rank('), "öffentlich unverändert: $f nutzt user_rank nicht");
}
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
rmrf($tmp);
echo "\n$n Prüfungen, $fails Fehler\n"; exit($fails ? 1 : 0);
