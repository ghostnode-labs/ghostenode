<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Seitenbilder: jede mitgelieferte Seite, Vorlage, GhostCommunity-Ansicht, jeder Zentrale-Reiter und jede Unterseite hat ein
 * vorhandenes, eigenes Bild; geschützte Bereiche melden ihres selbst an; eigene Emojis eigener Seiten und Texte von Leuten bleiben.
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
$names = array_map('basename', array_filter(glob("$dir/*"), 'is_file'));
t(!($x = preg_grep('/^[a-z0-9-]+\.svg$/D', $names, PREG_GREP_INVERT)), 'Dateinamen nur aus a–z, 0–9 und „-“ ' . implode(' ', $x));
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
t(!isset(GN_PAGE_IMAGES['tab:pp18']) && !isset(GN_PAGE_IMAGES['tab:meld18']), 'geschützte Reiter stehen nicht in der gemeinsamen Liste');
require_once $root . '/inc/admin/meld18_tab.php';
require_once $root . '/inc/admin/adultpp_tab.php';
$set(array_map(fn($k) => "tab:$k", $tabs), 'Zentrale-Reiter: eigenes Bild');
require_once $root . '/inc/admin/konto_pages.php';
require_once $root . '/inc/modules/darkroom.php';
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

// ---------- Überschriften: nichts einschleusen, nichts verändern ----------
$same = fn(string $x) => gn_heads($x, '', true) === $x;
$noimg = fn(string $x) => preg_replace('#<img class="gn-pi[^>]*> #', '', $x);
foreach ([
    'Attribut mit < und Emoji' => '<a title="<h3>🔔 x</h3>" data-x=\'<summary>🔔\'>y</a>',
    'maskierter Text' => '<p>&lt;h3&gt;🔔 x</p>',
    'Kommentar' => '<!-- <h3>🔔 x</h3> -->',
    'JSON im Skript' => '<script type="application/json">{"a":"<h3>🔔 x<\/h3>"}</script>',
    'Stil' => '<style>/* <h3>🔔 */</style>',
    'Textfeld' => '<textarea name="t"><h3>🔔 x</h3></textarea>',
    'Vorlage' => '<template><h3>🔔 x</h3></template>',
    'Feldwert' => '<form><input name="a" value="🔔 <h3>🔔"><button>🔔 ok</button></form>',
    'Name ohne Übersetzung' => '<h3 data-no-i18n>🔔 Name</h3>',
    'Text von Leuten' => '<summary class="btn user-content">🔔 Notiz</summary>',
    'Emoji mitten im Titel' => '<h3>Ton 🔔</h3>',
    'unbekanntes Emoji' => '<h3>🦄 Titel</h3>',
    'kaputtes Attribut' => '<p title="offen><h4>🔔 x</h4>',
    'kein gültiges UTF-8' => "<h1>A</h1><h3>🔔 \xff</h3>",
] as $name => $x) t($same($x), "unverändert: $name");
$x = "<h1>Titel</h1><p>\xff</p><b>Ende</b>";
t(gn_heads($x, 'assets') === $x, 'h1 bei kaputter Kodierung: Seite bleibt vollständig');
t(!preg_match('#onerror=|<script#', gn_heads('<h3>🔔 &lt;img src=x onerror=alert(1)&gt;</h3>', '', true) === '' ? 'onerror=' : preg_replace('#&lt;.*?&gt;#', '', gn_heads('<h3>🔔 &lt;img src=x onerror=alert(1)&gt;</h3>', '', true))), 'maskierter Text hinter dem Emoji bleibt maskiert');
t($noimg(gn_heads('<h3 title="a>b" class=\'c\'>🔔 Ton</h3>')) === '<h3 title="a>b" class=\'c\'>Ton</h3>', 'Attribute mit > bleiben, nur das Zeichen wird ersetzt');
t(str_contains(gn_heads('<h3><span aria-hidden="true">🔔</span> Ton</h3>'), '<span aria-hidden="true"><img'), 'Emoji im Schmuck-<span>: Bild an derselben Stelle');
t(substr_count(gn_heads('<h1>📦 A</h1><h1>📦 B</h1>', 'assets'), '<img') === 1, 'nur die erste h1');
t(gn_heads('<h1 class="user-content">📦 Titel</h1>', 'assets') === '<h1 class="user-content">📦 Titel</h1>', 'h1 mit Text von Leuten bleibt');
t(gn_heads('<h1><span aria-hidden="true"><img src="a.svg"></span> A</h1>', 'assets') === '<h1><span aria-hidden="true"><img src="a.svg"></span> A</h1>', 'h1 mit eigenem Bild bleibt');
$big = '<h1>📦 T</h1>' . str_repeat('<div class="panel" data-x="a &quot;b&quot;"><div class="panel-title"><span>// 🔐 2FA</span></div><p>Text ' . str_repeat('äö ', 60) . '</p></div>', 4000);
$t0 = hrtime(true); $r = gn_heads($big, 'assets'); $ms = (hrtime(true) - $t0) / 1e6;
t(substr_count($r, '<img') === 4001 && $ms < 1500, sprintf('große Seite (%.1f MB, 4000 Karten): %d ms', strlen($big) / 1e6, $ms));
$odd = str_repeat('<p title="x>y ', 20000); $t0 = hrtime(true); gn_heads($odd, 'assets'); $ms = (hrtime(true) - $t0) / 1e6;
t($ms < 1500, sprintf('viele offene Anführungszeichen: %d ms', $ms));
require_once $root . '/inc/core/format.php';
$note = format_text("# 🔔 Meins\n\n<h3>🔔 Zwei</h3>\n\n[spoiler=🔔 Drei]x[/spoiler]");
t(substr_count($note, '🔔') === 3 && gn_heads($note) === $note, 'Überschriften aus Notizen (Markdown, HTML, BBCode) behalten ihr Emoji');

// ---------- Übersetzung hinter einem Bild ----------
$js = $tmp . '/i18n.js';
file_put_contents($js, <<<'JS'
const fs = require('fs'), vm = require('vm');
const src = fs.readFileSync(process.argv[2], 'utf8').replace("if (document.readyState", "window.__t = { tr, trPic }; if (1) {} else if (document.readyState");
const el = (cls, text = '', prev = null, parent = null) => ({ cls, textContent: text, previousElementSibling: prev, parentElement: parent, lastElementChild: null, matches(s) { return !!cls && s.split(',').some(x => x.trim().endsWith('.' + cls) || x.trim() === cls); } });
const node = (v, prev = null, parent = null) => ({ nodeValue: v, previousElementSibling: prev, parentElement: parent });
const w = { SiteDict: { en: { '🔔 Hinweise': '🔔 Notices', '✓ Weg': '✓ gone', '🔒 Zu': '🔒 closed', '🚪 Zu': '🚪 shut', '← Zurück': '← Back' } } };
vm.runInNewContext(src, { window: w, document: {}, navigator: { language: 'en' }, localStorage: { getItem: () => 'en' }, WeakMap, MutationObserver: class {}, NodeFilter: {} });
const T = w.__t, pic = el('gn-pi'), out = [];
const wrap = el('gi'); wrap.lastElementChild = pic;
out.push(T.trPic(node(' Hinweise', pic)) === 'Notices', T.trPic(node('Hinweise', null, el('gt', 'Hinweise', wrap))) === 'Notices');
out.push(T.tr('Hinweise') === null, T.trPic(node('Hinweise')) === null, T.trPic(node('Hinweise', el('b', 'Name'))) === null);
out.push(T.trPic(node('Zu', pic)) === null, T.trPic(node('Zurück', pic)) === null, T.trPic(node('constructor', pic)) === null);
console.log(out.map(Number).join(''));
JS);
$node = trim((string)shell_exec('command -v node'));
if ($node === '') echo "übersprungen: node fehlt\n";
else t(trim((string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($js) . ' ' . escapeshellarg($root . '/assets/js/site-i18n.js') . ' 2>&1')) === '11111111', 'Übersetzung ohne Emoji nur direkt hinter einem Seitenbild, nie bei freiem Text oder doppeldeutigen Einträgen');

// ---------- geschützte Bereiche verraten nichts ----------
pages_sync();
$guest = sitenav_html();
t(!preg_match('#pages/z\d\.svg#', $guest), 'Menü für Gäste: keines der neutralen Bilder');
t(strpos($guest, '.gn-drop{display:none') < strpos($guest, 'class="gn-drop"') && !preg_match('#<img class="gn-pi[^>]*loading="eager"#', $guest), 'Bilder im geschlossenen „Mehr“ laden erst beim Öffnen (Stile vor dem Menü, lazy)');
t(!array_filter(GN_PAGE_IMAGES + GN_EMOJI_IMAGES, fn($x) => preg_match('/^z\d$/', $x)), 'gemeinsame Liste nennt z1–z9 nicht');
t(!preg_match('/(?<!i)18(?!n)|adult|nsfw|darkroom|ghoststrip|\bz\d/i', (string)file_get_contents($root . '/inc/core/pageicons.php')), 'gemeinsame Tabelle nennt keinen geschützten Bereich');
$hit = [];
foreach (array_merge(glob($root . '/*.php'), glob($root . '/inc/core/*.php'), glob($root . '/widgets/*/*.php')) as $f)
    if (preg_match("/(?:gn_img\\(|'img' => )'z\\d'|pages\\/z\\d/", (string)file_get_contents($f)) && !in_array(basename($f), ['regeln18.php', 'chat18.php', 'daten18.php', 'auszeit18.php'], true)) $hit[] = basename($f);
foreach (array_merge(glob($root . '/assets/js/*.js'), glob($root . '/*.js'), glob($root . '/*.webmanifest')) as $f) if (preg_match('#pages/z\d|[\'"]z[1-9]\.svg#', (string)file_get_contents($f))) $hit[] = basename($f);
t(!$hit, 'keine Zuordnung in öffentlichen Seiten, Skripten, Service-Worker oder Manifest ' . implode(' ', $hit));

echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
