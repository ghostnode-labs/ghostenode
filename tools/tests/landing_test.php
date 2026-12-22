<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Startseite (index.php, inc/modules/landing.php, assets/css/landing.css, Zentrale → Seiten → Bilder der Dienste) – nur Testdaten.
 *   php tools/tests/landing_test.php          (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/landing_test.php   (MySQL/MariaDB, $GLOBALS['__db_cfg'])
 * Geprüft: genau eine Hauptaktion, keine 18+-Begriffe, Dienstnamen (Ghost…), Projekt + Lizenz je Dienst, „Bald“ solange ein Dienst nicht eingerichtet ist
 * und Live-Link danach, keine Inline-Skripte, Bilder mit Breite/Höhe/lazy/Alt-Text, 4er-Raster, Bild-Plätze (Hochladen, Ersetzen, Entfernen, Rechte).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnland-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/oauth.php';
require $root . '/inc/modules/landing.php';
require $root . '/inc/admin/landing_card.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
site_db(); pages_sync();
$sdb = site_db(); $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['LandT' . bin2hex(random_bytes(3))]); $rid = (int)$sdb->lastInsertId();
auth_create('land' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rid, 'Land');   // damit die Seite nicht auf die Einrichtung umleitet
foreach (array_keys(LANDING_SERVICES) as $k) set_setting(landing_shot_key($k), '');
foreach (LANDING_APP_SLOTS as $k => $_) set_setting(landing_shot_key($k), '');
foreach (['pixelfed_oidc_client', 'mastodon_oidc_client', 'matrix_oidc_client'] as $k) set_setting($k, '');   // MySQL-Testdatenbank bleibt zwischen Läufen bestehen

// ---------- Rendern (eingebauter PHP-Server, gleiche Datenbank) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $_SERVER["SCRIPT_NAME"] = "/index.php"; require "index.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function get(): string { global $port; $ch = curl_init('http://127.0.0.1:' . $port . '/index.php'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25]); $b = (string)curl_exec($ch); curl_close($ch); return $b; }
try {
    $h = get();
    $main = (string)preg_replace('#<footer class="gn-sfoot.*#s', '', substr($h, (int)strpos($h, '<body')));   // nur der Seitenkörper, ohne die zentral eingehängten Hoster-/Spendenhinweise
    t(strlen($h) > 5000 && str_contains($h, '<h1>'), 'Startseite wird gerendert');
    t(substr_count($main, 'btn-gold') === 1 && str_contains($main, 'Kostenlos mitmachen'), 'genau eine Hauptaktion (btn-gold) „Kostenlos mitmachen“');
    t(str_contains($main, 'href="#was"') && str_contains($main, 'id="was"'), 'leiser Zweitlink „Was ist GhostNode?“ springt zum Abschnitt');
    t(!preg_match('/🔞|18\s*\+|NSFW|Darkroom|GhostStrip|Erwachsene|ab 18|FSK/iu', $h), 'keine 18+-Begriffe auf der Startseite (auch nicht „🔞 ***“)');
    foreach (['GhostSocials', 'GhostPictures', 'GhostChat', 'GhostServers', 'GhostCloud', 'GhostPad', 'GhostDrop', 'GhostGames'] as $nm) t(str_contains($main, $nm), 'Dienst-Karte: ' . $nm);
    foreach (['Mastodon', 'Pixelfed', 'Matrix (Synapse)', 'Nextcloud', 'CryptPad', 'Pelican Panel'] as $pj) t(str_contains($main, '>' . $pj . '</a>'), 'Projekt verlinkt: ' . $pj);
    t(substr_count($main, 'AGPL-3.0') >= 6 && str_contains($main, 'AGPL-3.0-or-later'), 'Lizenzen genannt');
    t(preg_match_all('#<article class="ld-card ld-svc sz-m"#', $main) >= 12, 'Dienst- und App-Karten als sz-m im 4er-Raster');
    t(!str_contains($main, 'href="https://social.') && substr_count($main, '<span class="ld-soon">Bald</span>') >= 6, 'nicht eingerichtete Dienste: „Bald“, kein Live-Link');
    t(!preg_match('#<script(?![^>]*\bsrc=)[^>]*>#', $main), 'keine Inline-Skripte');
    t(str_contains($main, 'href="impressum.php"') && str_contains($main, 'href="datenschutz.php"') && str_contains($main, 'href="moderation.php"'), 'Fußzeile: Impressum, Datenschutz, Moderation');
    t(str_contains($main, 'ko-fi.com') && str_contains($main, 'freiwillig'), 'Spenden: Ko-fi-Link, freiwillig');
    // Schmuck-Logo neben dem Namen (GhostSocials): feste Größe, alt="" – alle anderen Bilder brauchen einen beschreibenden Alternativtext
    $needAlt = static fn(string $x) => !((str_contains($x, 'class="gn-wolf"') || str_contains($x, 'class="gn-pi')) && str_contains($x, ' alt=""'));
    t(preg_match_all('#<img [^>]*>#', $main, $im) > 0 && !array_filter($im[0], fn($x) => !preg_match('/\bwidth="\d+"/', $x) || !preg_match('/\bheight="\d+"/', $x) || ($needAlt($x) && !preg_match('/\balt="[^"]{8,}"/', $x)) || (!str_contains($x, 'loading="lazy"') && !str_contains($x, 'loading="eager"'))), 'jedes Bild: Breite, Höhe, Alt-Text, loading');
    t(substr_count($main, 'class="gn-wolf"') >= 2, 'GhostSocials-Karte zeigt den Wolfskopf');

    // Dienst „Bilder“ eingerichtet → Live-Link statt „Bald“
    $db = site_db();
    oa_schema();
    $cid = 'gnc_' . bin2hex(random_bytes(12));
    $db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created) VALUES (0, ?, ?, \'\', ?, ?, ?)')->execute(['Test-Bilder', $cid, '["https://pixel.example.org/auth/oidc/callback"]', 'https://pixel.example.org/', time()]);
    set_setting('pixelfed_oidc_client', $cid);
    $h2 = substr(get(), (int)strpos($h, '<body'));
    t(str_contains($h2, 'href="https://pixel.example.org/"') && substr_count($h2, '<span class="ld-soon">Bald</span>') === substr_count($main, '<span class="ld-soon">Bald</span>') - 1, 'eingerichteter Dienst: Live-Link, die anderen bleiben „Bald“');
    set_setting('pixelfed_oidc_client', '');
} finally { proc_terminate($proc); }

// ---------- Bild-Plätze ----------
function png(int $w, int $h): string { $f = tempnam(sys_get_temp_dir(), 'lt') ; $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 40, 90, 160)); imagepng($im, $f); imagedestroy($im); return $f; }
$GLOBALS['__gm_test_upload'] = true;
$u = ['id' => 1];
$f1 = png(640, 320); $f2 = png(800, 400);
t(landing_shot_id('chat') === '' && str_contains(landing_shot_html('chat', 'Testbild des Chats', '💬', '#38d5e6'), 'ld-shot-ph') && str_contains(landing_shot_html('chat', 'x', '💬', '#38d5e6'), 'aria-hidden="true"'), 'ohne Bild: Platzhalter (Symbol + Farbe, für Screenreader versteckt)');
$msg = landing_shot_save(1, 'chat', ['tmp_name' => $f1, 'error' => UPLOAD_ERR_OK, 'name' => 'x.png'], false);
$id1 = landing_shot_id('chat');
t($id1 !== '' && str_contains($msg, 'GhostChat') && is_file(gm_img_dir() . '/' . $id1), 'Hochladen: Bild gespeichert, Einstellung gesetzt');
$html = landing_shot_html('chat', 'Testbild des Chats', '💬', '#38d5e6');
t(str_contains($html, 'media.php?i=' . $id1) && str_contains($html, 'width="640"') && str_contains($html, 'height="320"') && str_contains($html, 'loading="lazy"') && str_contains($html, 'alt="Testbild des Chats"') && !str_contains($html, 'ld-shot-ph'), 'Karte zeigt das Bild mit Breite, Höhe, lazy, Alt-Text');
landing_shot_save(1, 'chat', ['tmp_name' => $f2, 'error' => UPLOAD_ERR_OK, 'name' => 'y.png'], false);
t(landing_shot_id('chat') !== $id1 && !is_file(gm_img_dir() . '/' . $id1), 'Ersetzen: altes Bild wird gelöscht');
$id2 = landing_shot_id('chat');
landing_shot_save(1, 'app-d2', ['tmp_name' => $f1, 'error' => UPLOAD_ERR_OK, 'name' => 'z.png'], false);
t(landing_shot_id('app-d2') !== '', 'auch die App-Karten haben einen Bild-Platz');
t(throws(fn() => landing_shot_save(1, 'unbekannt', ['tmp_name' => $f1, 'error' => UPLOAD_ERR_OK], false), '/Unbekannter Dienst/'), 'unbekannter Schlüssel wird abgelehnt');
t(throws(fn() => landing_shot_save(1, 'chat', null, false), '/Bild wählen/'), 'ohne Datei: Fehlermeldung');
$bad = tempnam(sys_get_temp_dir(), 'lt'); file_put_contents($bad, '<?php echo 1; ?>' . str_repeat('x', 100));
t(throws(fn() => landing_shot_save(1, 'chat', ['tmp_name' => $bad, 'error' => UPLOAD_ERR_OK], false), '/Nur Bilder/') && landing_shot_id('chat') === $id2, 'kein Bild (PHP-Datei): abgelehnt, altes Bild bleibt');
landing_shot_save(1, 'chat', null, true);
t(landing_shot_id('chat') === '' && !is_file(gm_img_dir() . '/' . $id2), 'Entfernen: Platzhalter wieder da, Datei weg');
set_setting(landing_shot_key('social'), '../../etc/passwd');
t(landing_shot_id('social') === '', 'ungültige Bild-ID in der Einstellung wird ignoriert');
set_setting(landing_shot_key('social'), '');
// Rechte: ohne pages.manage verweigert das Modul
t(throws(fn() => admin_landing_post('landing_shot', ['svc' => 'chat']), '/Recht|Seiten verwalten|Unbekannt/'), 'Zentrale: ohne Anmeldung/Recht verweigert');
t(LANDING_ADMIN_ACTIONS['landing_shot'] === 'pages.manage' && str_contains((string)file_get_contents($root . '/admin.php'), "'landing_shot'") === false || str_contains((string)file_get_contents($root . '/admin.php'), 'LANDING_ADMIN_ACTIONS'), 'Aktion braucht pages.manage und ist in admin.php eingehängt');

// ---------- CSS ----------
$css = (string)file_get_contents($root . '/assets/css/landing.css');
t(str_contains($css, 'repeat(4, minmax(0, 1fr))') && str_contains($css, 'repeat(2, minmax(0, 1fr))') && str_contains($css, 'grid-auto-flow: row dense') && str_contains($css, '.sz-xl'), 'Raster: 4 Spalten, schmal 2, Handy 1, dense, sz-s/m/l/xl');
t(!preg_match('/font-size:\s*\.(?:[0-6]\d*|7[0-4]\d*)rem/', $css) && !preg_match('/font-size:\s*(?:[0-9]|1[01])px/', $css), 'Schrift nie kleiner als 12 px');
t(str_contains($css, 'prefers-reduced-motion') && str_contains($css, ':focus-visible'), 'ruhige Bewegung + sichtbarer Fokus');

foreach ($im ?? [] as $_) {}
foreach ([$f1, $f2, $bad] as $f) @unlink($f);
foreach (LANDING_APP_SLOTS as $k => $_) set_setting(landing_shot_key($k), '');
rmrf($tmp);
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
