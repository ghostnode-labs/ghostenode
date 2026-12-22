<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Seitenbilder: jede mitgelieferte Seite, Vorlage, GhostCommunity-Ansicht, jeder Zentrale-Reiter und jede Unterseite hat ein
 * vorhandenes, eigenes Bild; 18+-Bilder stehen nicht in den öffentlichen Listen; eigene Emojis eigener Seiten bleiben.
 *   php tools/tests/seitenbilder_test.php   (SQLite in einem Wegwerf-Ordner)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpi-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
if (!defined('DATA_DIR')) define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/events.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/common.php';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/community.php';
require $root . '/tools/build-page-icons.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$dir = $root . '/assets/img/pages';

// ---------- Dateien ----------
$hash = []; $bad = []; $big = []; $old = [];
foreach (PI_MOTIVE as $name => $motif) {
    $f = "$dir/$name.svg";
    if (!is_file($f)) { $bad[] = $name; continue; }
    $s = file_get_contents($f);
    if ($s !== pi_svg($name, $motif)) $old[] = $name;
    if (strlen($s) >= 2048) $big[] = $name;
    if (@simplexml_load_string($s) === false || preg_match('/<(script|image|text)\b|href=/i', $s)) $bad[] = $name;
    $hash[md5(preg_replace('#<defs>.*?</defs>#s', '', $s))][] = $name;
}
t(!$bad, 'alle Bilder vorhanden und gültiges SVG ohne Skript/Text/Verweise ' . implode(' ', $bad));
t(!$old, 'Dateien entsprechen dem Generator (php tools/build-page-icons.php) ' . implode(' ', $old));
t(!$big, 'jedes Bild unter 2 KB ' . implode(' ', $big));
t(!array_filter($hash, fn($x) => count($x) > 1), 'kein Motiv doppelt');
t(count(glob("$dir/*.svg")) === count(PI_MOTIVE), 'keine verwaisten Dateien');
$have = fn(string $img) => $img === 'GhostSocials' || isset(PI_MOTIVE[$img]);
t(!array_filter(GN_PAGE_IMAGES, fn($x) => !$have($x)) && !array_filter(GN_EMOJI_IMAGES, fn($x) => !$have($x)), 'jede Zuordnung zeigt auf ein vorhandenes Bild');

/** Alle Schlüssel haben ein Bild und keine zwei dasselbe */
$set = function (array $keys, string $label) use ($have) {
    $seen = []; $err = [];
    foreach ($keys as $k) {
        $img = gn_is_wolf($k) ? 'GhostSocials' : gn_img_key($k);
        if ($img === null || !$have($img)) $err[] = "$k fehlt";
        elseif (isset($seen[$img]) && $img !== 'GhostSocials') $err[] = "$k = {$seen[$img]}";
        $seen[$img] = $k;
    }
    t(!$err, $label . ' (' . count($keys) . ') ' . implode(', ', $err));
};
$set(array_keys(PAGE_DEFAULTS), 'mitgelieferte Seiten: eigenes Bild');
$set(array_map(fn($k) => "tpl:$k", array_keys(PAGE_TEMPLATES)), 'Seitenvorlagen');
$set(array_map(fn($i) => 'gc:' . $i['id'], gc_items()), 'GhostCommunity-Ansichten');
$set(array_map(fn($k) => "gcg:$k", array_keys(gc_menu())), 'GhostCommunity-Gruppen');
$set(array_map(fn($k) => "grp:$k", array_merge(['private', 'other'], array_keys(SITENAV_GROUPS))), 'Gruppen in „Mehr“');

// ---------- Zentrale: Reiter aus den Quelltexten ----------
$tabs = [];
foreach (glob($root . '/inc/admin/*.php') as $f) {
    $src = file_get_contents($f);
    if (preg_match_all('/^const \w+_ADMIN_TABS = \[(.*?)\];/ms', $src, $m)) foreach ($m[1] as $body) if (preg_match_all('/\'(\w+)\'\s*=>\s*\[/', $body, $k)) $tabs = array_merge($tabs, $k[1]);
}
$admin = file_get_contents($root . '/admin.php');
if (preg_match('/\$TABS = \[(.*?)\] \+ LEGAL_ADMIN_TABS/s', $admin, $m) && preg_match_all('/\'(\w+)\'\s*=>\s*\[/', $m[1], $k)) $tabs = array_merge($tabs, $k[1]);
$tabs = array_unique(array_merge($tabs, ['account', 'ghostchat']));
t(count($tabs) > 60, 'Reiter der Zentrale gefunden (' . count($tabs) . ')');
t(gn_img_key('tab:pp18') === null && gn_img_key('tab:meld18') === null, '18+-Reiter stehen nicht in der öffentlichen Liste');
require_once $root . '/inc/admin/meld18_tab.php';
require_once $root . '/inc/admin/adultpp_tab.php';
$set(array_map(fn($k) => "tab:$k", $tabs), 'Zentrale-Reiter: eigenes Bild');
require_once $root . '/inc/admin/konto_pages.php';
gn_img_register('zs:darkroom', 'z1');
$set(array_map(fn($k) => "zs:$k", array_keys(ZS_DIENSTE)), 'Unterseiten „Dienste“');
$set(array_map(fn($k) => "kp:$k", array_merge(array_keys(KP_KONTO), array_keys(KP_SYSTEM))), 'Unterseiten Mein Konto / System');
preg_match('/^\$TABS = \[(.*)\];/m', file_get_contents($root . '/me.php'), $m);
preg_match_all('/\'(\w+)\' => \[/', $m[1] ?? '', $k);
t(count($k[1]) >= 14, 'Reiter in „Mein Bereich“ gefunden');
$set(array_map(fn($x) => "me:$x", array_merge($k[1], ['docs'])), 'Unterseiten „Mein Bereich“');
$set(['mv:start', 'mv:filme', 'mv:serien', 'mv:anime', 'mv:kalender', 'mv:bibliothek', 'mv:quellen'], 'GhostMovie-Ansichten');
$set(['GhostPictures', 'GhostChat', 'GhostVoice', 'GhostServers', 'GhostCloud', 'GhostPad', 'GhostMail', 'GhostDrop', 'GhostGames', 'GhostMovie', 'GhostBot', 'GhostVPN', 'GhostProfile', 'GhostID', 'GhostSocials'], 'Ghost-Dienste');

// ---------- Ausgabe ----------
t(str_contains(gn_icon_html('🧭', 'dashboard.php', 20), 'pages/dashboard.svg') && str_contains(gn_icon_html('🧭', 'dashboard.php'), 'alt="" aria-hidden="true"'), 'mitgeliefert: Bild statt Emoji, Schmuck für Screenreader unsichtbar');
t(str_contains(gn_img('budget', 24, 'Budget'), 'alt="Budget"') && !str_contains(gn_img('budget', 24, 'Budget'), 'aria-hidden'), 'allein stehend: Alternativtext');
$own = ['kind' => 'custom', 'template' => 'notes', 'slug' => 'x', 'icon' => '🦄'];
t(gn_page_icon_html($own) === '🦄', 'eigene Seite: bewusst gewähltes Emoji bleibt');
t(str_contains(gn_page_icon_html(['icon' => '📝'] + $own), 'pages/v-notizen.svg'), 'eigene Seite mit Vorlagen-Emoji: Vorlagenbild');
t(str_contains(gn_page_icon_html(['kind' => 'file', 'slug' => 'budget.php', 'icon' => '💶']), 'pages/budget.svg'), 'mitgelieferte Seite mit altem Emoji in der Datenbank: Bild');
t(str_contains(gn_icon_html('📄', 'unbekannt.php'), 'pages/seite.svg'), 'unbekannte Seite ohne eigenes Zeichen: Standardbild');
$h = gn_heads('<h1>📦 Titel</h1><h3>🔔 Ton</h3><h3 data-no-i18n>🔔 Name</h3><script>a="<h3>🔔 x</h3>";</script><div class="panel-title"><span>// 🔐 2FA</span></div>', 'assets');
t(str_contains($h, 'gn-pi-h1') && !str_contains($h, '📦') && str_contains($h, 'glocke-pers.svg') && str_contains($h, '>🔔 Name<') && str_contains($h, '"<h3>🔔 x</h3>"') && str_contains($h, '// <img') && !str_contains($h, '🔐'), 'Überschriften: Bilder; Inhalte von Leuten und Skripte unberührt');

// ---------- 18+ verrät nichts ----------
pages_sync();
$guest = sitenav_html();
t(!preg_match('#pages/z\d\.svg#', $guest), 'Menü für Gäste: keines der neutralen 18+-Bilder');
t(!array_filter(GN_PAGE_IMAGES + GN_EMOJI_IMAGES, fn($x) => preg_match('/^z\d$/', $x)), 'öffentliche Listen nennen z1–z9 nicht');

echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
