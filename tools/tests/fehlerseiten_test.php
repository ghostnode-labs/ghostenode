<?php
/** Statische Fehlerseiten errors/*.html + Einbindung (.htaccess, nginx im Root-Script) – nur Dateien prüfen, kein Netz. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
define('APP_ROOT', $root);
require $root . '/inc/core/errors.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$codes = [400, 401, 403, 404, 408, 429, 500, 502, 503, 504];
$htaccess = (string)file_get_contents($root . '/.htaccess');
$web = (string)file_get_contents($root . '/server/module/04-web.sh');
foreach ($codes as $c) {
    $s = (string)@file_get_contents("$root/errors/$c.html");
    t($s !== '', "$c: Datei vorhanden");
    t(strpos($s, '>' . $c . '</p>') !== false && strpos($s, ERROR_EXPLAIN[$c] ? htmlspecialchars(ERROR_EXPLAIN[$c], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '#') !== false, "$c: Nummer + Erklärung");
    t(stripos($s, '<script') === false && strpos($s, '<?') === false, "$c: kein Skript, kein PHP");
    t(!preg_match('~(src|href|url\()\s*=?\s*["\']?https?://~i', $s) && !preg_match('~@import|<link[^>]+stylesheet~i', $s), "$c: keine externen Ressourcen");
    t(strpos($s, '<html lang="de">') !== false && strpos($s, 'name="robots" content="noindex') !== false, "$c: lang=de, noindex");
    t(strpos($s, '<details class="ge-all"><summary>Alle Fehlercodes erklärt</summary>') !== false, "$c: Übersicht aller Codes");
    t(substr_count($s, 'class="ge-btn pri"') === 1, "$c: genau eine hervorgehobene Aktion");
    t(preg_match('~^ErrorDocument ' . $c . ' ~m', $htaccess) === 1, "$c: .htaccess ErrorDocument");
    t(strpos($web, "error_page $c /__gn_err/$c.html;") !== false, "$c: nginx error_page im Root-Script");
}
t(strpos(file_get_contents("$root/errors/401.html"), 'href="/admin.php"') !== false, '401: Anmelden → admin.php');
t(strpos(file_get_contents("$root/errors/503.html"), '/status.php') === false && strpos(file_get_contents("$root/errors/503.html"), 'Wartung – bitte später') !== false, '503: Wartungshinweis, kein Statuslink');
echo "\n$n Prüfungen, $fails Fehler\n";
exit($fails ? 1 : 0);
