<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * pages_sync(): der Standardtitel der Roadmap ersetzt nur den früher automatisch erzeugten Eintrag (Zeichen „📄“ aus der Datenbank),
 * nie einen selbst vergebenen Titel.
 *   php tools/tests/pages_icon_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpi-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$db = site_db(); pages_sync();
$titel = static fn(): string => (string)$db->query("SELECT title FROM pages WHERE slug = 'Roadmap.php'")->fetchColumn();
foreach (['' => 'ohne Zeichen', '🚀' => 'mit eigenem Zeichen'] as $icon => $was) {
    $db->prepare("UPDATE pages SET title = 'Mein Fahrplan', icon = ? WHERE slug = 'Roadmap.php'")->execute([$icon]);
    pages_sync();
    t($titel() === 'Mein Fahrplan', "eigener Titel bleibt ($was)");
}
$db->exec("UPDATE pages SET title = 'Roadmap · GHOST NODE', icon = '📄' WHERE slug = 'Roadmap.php'");
pages_sync();
t($titel() === PAGE_DEFAULTS['Roadmap.php'][0], 'früher automatisch erzeugter Eintrag bekommt den Standardtitel');
echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
