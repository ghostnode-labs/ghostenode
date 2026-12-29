<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Wächter (Besitzerin 2026-12-22): keine Emojis als Symbole in der ausgelieferten Bedien-Oberfläche.
 * Rendert die wichtigsten Seiten und Ansichten als Gast, Mitglied, Admin und Besitzerin/RootAdmin (mit 18+) und prüft außerdem die Skripte.
 * Inhalte von Menschen, Spielinhalt und Texte außerhalb der Webseite stehen in der begründeten Ausnahmeliste.
 *   php tools/tests/emoji_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php tools/tests/emoji_test.php --liste    zusätzlich alle Funde
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnemo-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/index.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/tools/build-ui-icons.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$list = in_array('--liste', $argv, true);

/** Emoji = Bildzeichen oder Flaggen; typografische Zeichen (✓ ✕ ★ → ▶ © ™) zählen nicht */
const EMOJI_RE = '/(?![©®™‼⁉↔↕↖↗↘↙↩↪▪▫▶◀◻◼◽◾✓✕✗★☆])(?:\p{Extended_Pictographic}|[\x{1F1E6}-\x{1F1FF}])/u';

// ---------- Sprite ----------
t(file_get_contents("$root/assets/img/ui.svg") === ui_sprite() && file_get_contents("$root/assets/css/ui.css") === ui_css() && file_get_contents("$root/assets/js/ui-icons.js") === ui_js(), 'Sprite, Stile und Skript entsprechen dem Generator (php tools/build-ui-icons.php)');
t(count(UI_MOTIVE) >= 80 && count(UI_MOTIVE) <= 130 && @simplexml_load_string(ui_sprite()) !== false && !preg_match('/<(script|image|text)\b|href=/i', ui_sprite()), count(UI_MOTIVE) . ' Bedien-Zeichen, gültiges SVG ohne Skript/Text/Verweise');
$missing = [];
foreach (array_merge(glob("$root/*.php"), glob("$root/inc/*/*.php"), glob("$root/widgets/*/*.php"), glob("$root/assets/js/*.js")) as $f)
    if (preg_match_all('/\b(?:gn_ui|gnUi|gnUiEl)\(\'([a-z0-9-]+)\'/', (string)file_get_contents($f), $m)) foreach ($m[1] as $x) if (!isset(UI_MOTIVE[$x])) $missing[] = basename($f) . ':' . $x;
t(!$missing, 'jeder Aufruf nennt ein vorhandenes Zeichen ' . implode(' ', $missing));

// ---------- Ausgabe ----------
$db = site_db();
$mk = static function (string $name, int $role) { return auth_create($name, 'Test-Passwort-123!', $role, ucfirst($name)); };
$owner = $mk('besitzerin', 1);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Waechterrolle']); $memberRole = (int)$db->lastInsertId();
$member = $mk('mitglied', $memberRole);
$admin = $mk('verwaltung', 1);
file_put_contents(SV_SUPERUSERS_FILE, "besitzerin\n");
pages_sync();

$router = $tmp . '/router.php';
$dbCfg = isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '';   // auf MySQL dieselbe Datenbank wie der Test
file_put_contents($router, '<?php ' . $dbCfg . 'define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); chdir(' . var_export($root, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($p, "/"); if ($f === "") $f = "index.php";
if ($f === "__login") { require ' . var_export("$root/inc/core/pages.php", true) . '; require ' . var_export("$root/tools/tests/_2fa.php", true) . '; auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit; }
if ($f === "__netz") { $c = curl_init("http://192.0.2.1/"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]); curl_exec($c); echo (int)ini_get("allow_url_fopen"), " ", curl_error($c); exit; }
if (!preg_match("/^[A-Za-z0-9_-]+\.php$/", $f) || !is_file($f)) return false;
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
// Kein Netz und keine echten Dienste: cURL läuft in einen toten Proxy, Datei-Funktionen dürfen keine Adressen öffnen
$ohneNetz = array_merge(getenv(), array_fill_keys(['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy'], 'http://127.0.0.1:9'), ['no_proxy' => '127.0.0.1,localhost', 'NO_PROXY' => '127.0.0.1,localhost']);
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'allow_url_fopen=0', '-S', '127.0.0.1:' . $port, '-t', $root, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $ohneNetz);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
register_shutdown_function(static function () use (&$proc) { if (is_resource($proc)) proc_terminate($proc); });
$get = static function (string $path, string $jar) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . '/' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0', 'Accept-Language: de']]);
    $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); unset($ch);
    return [$code, $body];
};

$netz = $get('__netz', "$tmp/netz.jar")[1];
t(str_starts_with($netz, '0 ') && str_contains($netz, '127.0.0.1'), 'Testserver ohne Netz (Abrufe scheitern am toten Proxy)');

$pages = ['index.php', 'downloads.php', 'changelog.php', 'Roadmap.php', 'market.php', 'events.php', 'calendar.php', 'countdown.php', 'feed.php', 'hilfe.php', 'doku.php', 'status.php', 'regeln.php', 'search.php?q=a',
    'furhub.php', 'gamehub.php', 'pcbau.php', 'ghostmovie.php', 'medien.php', 'poster.php', 'tutorials.php', 'showcase.php', 'contests.php', 'collab.php', 'spaces.php', 'creator.php', 'creatorboard.php', 'assets.php', 'avatarbasen.php',
    'wiki.php', 'api.php', 'dev.php', 'themes.php', 'uebersetzen.php', 'transparenz.php', 'lizenzen.php', 'infrastruktur.php', 'datenschutz.php', 'impressum.php', 'design.php', 'ghostbot.php', 'fdroid.php',
    'loona.php', 'loona.php?seite=ueber', 'loona.php?seite=furry', 'loona.php?seite=vrchat', 'loona.php?seite=gaming', 'loona.php?seite=technik', 'loona.php?seite=musik', 'loona.php?seite=conventions',
    'loona.php?seite=fursona', 'loona.php?seite=fursuit', 'loona.php?seite=flauschbande', 'loona.php?seite=sylvanclub', 'loona.php?seite=grenzen', 'loona.php?seite=privatsphaere', 'loona.php?seite=regeln', 'loona.php?seite=kontakt',
    '1linkseite.php', '2VRchat.php', '3hueter-Zentrale.php', 'd2nexus.php', 'dashboard.php', 'dashboard.php?edit=1', 'me.php', 'me.php?tab=look', 'me.php?tab=age', 'me.php?tab=profile', 'me.php?tab=privacy', 'me.php?tab=notes',
    'postfach.php', 'antrag.php', 'feedback.php', 'moderation.php', 'community.php', 'nexus.php', 'budget.php', 'planer.php', 'upload.php', 'linkcheck.php', 'discord.php', 'socialbot.php', 'nsfw.php', 'g18.php',
    'admin.php', 'admin.php?tab=overview', 'admin.php?tab=users', 'admin.php?tab=roles', 'admin.php?tab=invites', 'admin.php?tab=sessions', 'admin.php?tab=security', 'admin.php?tab=pages', 'admin.php?tab=audit',
    'admin.php?tab=database', 'admin.php?tab=system', 'admin.php?tab=account', 'admin.php?tab=account&k=verknuepfungen', 'admin.php?tab=dienste', 'admin.php?tab=server', 'admin.php?tab=backup', 'admin.php?tab=legal', 'admin.php?tab=regeln', 'admin.php?tab=vip'];

/**
 * Ausnahmen (begründet): Inhalte, die Menschen wählen oder schreiben – nie Bedienung.
 *  - .user-content / .emoji-wahl: Texte von Leuten, Emoji-Auswahl für selbst gewählte Zeichen
 *  - <input name="icon">: Eingabefeld für ein selbst gewähltes Zeichen (Vorgabewert)
 *  - data-…="{…}": Datensätze für Dialoge (nicht sichtbar)
 *  - .dc-av / .dc-name: Beispiel-Mitgliederliste der Startseite (nachgestellte Profilnamen mit eigenen Zeichen)
 */
/** Ausgabe auf das Eigene reduzieren: Skripte, Stile, Kommentare und Inhalte von Menschen zählen hier nicht */
function emoji_strip(string $html): string {
    $html = preg_replace('#<!--.*?-->|<(script|style)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
    $html = preg_replace('#\sdata-[a-z-]+="(?:\{|\[|&quot;)[^"]*"#', '', $html) ?? $html;
    $html = preg_replace('#<input\b[^>]*\bname="icon"[^>]*>|<span class="dc-(?:av|name)"[^>]*>(?:<span[^>]*>[^<]*</span>|[^<])*</span>#i', '', $html) ?? $html;
    return preg_replace('#<(\w+)\b[^>]*(?:class="[^"]*\b(?:user-content|emoji-wahl)\b[^"]*"|data-user-content)[^>]*>.*?</\1>#is', '', $html) ?? $html;
}
/** Knöpfe und Links der fertigen Seite ohne Namen (weder Text noch aria-label, title oder Bild mit alt) */
function namenlos(string $html): array {
    $d = new DOMDocument(); libxml_use_internal_errors(true); $d->loadHTML('<?xml encoding="utf-8">' . $html); libxml_clear_errors();
    $out = [];
    foreach ((new DOMXPath($d))->query('//button | //a[@href]') as $el) {
        $name = trim($el->textContent . $el->getAttribute('aria-label') . $el->getAttribute('aria-labelledby') . $el->getAttribute('title'));
        foreach ($el->getElementsByTagName('img') as $img) $name .= trim($img->getAttribute('alt'));
        // von Skripten erst gefüllt: an id oder data-… erkennbar und ohne jeden Inhalt
        $js = !$el->firstChild && ($el->getAttribute('id') !== '' || preg_match('/ data-/', $d->saveHTML($el)));
        if ($name === '' && !$js) $out[] = mb_substr((string)preg_replace('/\s+/', ' ', $d->saveHTML($el)), 0, 120);
    }
    return $out;
}
$found = []; $seen = 0; $broken = []; $ohne = [];
foreach (['gast' => 0, 'mitglied' => $member, 'verwaltung' => $admin, 'besitzerin' => $owner] as $who => $uid) {
    $jar = "$tmp/$who.jar";
    if ($uid) $get('__login?u=' . $uid, $jar);
    foreach ($pages as $p) {
        [$code, $html] = $get($p, $jar);
        if ($code >= 500 || preg_match('/<b>(Fatal error|Warning|Parse error)<\/b>/', $html)) $broken[] = "$who $p ($code)";
        if (stripos($html, '<html') === false) continue;
        $seen++;
        foreach (namenlos($html) as $x) $ohne[$x][] = "$who $p";
        foreach (explode("\n", emoji_strip($html)) as $line) {
            if (!preg_match_all(EMOJI_RE, $line, $m, PREG_OFFSET_CAPTURE)) continue;
            foreach ($m[0] as [$e, $at]) $found[$e . ' ' . trim(mb_strcut($line, max(0, $at - 50), 100))][] = "$who $p";
        }
    }
}
proc_terminate($proc);
// ---------- Skripte: Texte ohne Emojis ----------
// Ausnahmen (begründet): furhub*.js (Fluffogotchi- und Furry-Spiele: Zeichen sind Spielinhalt); eine Zeichenkette, die NUR aus dem Zeichen
// besteht, ist ein Datenwert (Liste → gnSym() an der Ausgabe) oder eine Auswahl, die Menschen selbst treffen (Emoji-Auswahl, Reaktionen).
$js = [];
foreach (glob("$root/assets/js/*.js") as $f) {
    if (preg_match('/^(site-dict|ui-icons|furhub)/', basename($f))) continue;
    $src = (string)preg_replace_callback('#/\*.*?\*/#s', static fn($m) => str_repeat("\n", substr_count($m[0], "\n")), (string)file_get_contents($f));
    $src = (string)preg_replace('#(^|[\s;,{}()])//[^\n]*#m', '$1', $src);
    $src = (string)preg_replace('/([\'"])(?:\p{Extended_Pictographic}|[\x{1F1E6}-\x{1F1FF}]|\x{FE0F}|\x{200D})+\1/u', "''", $src);
    foreach (explode("\n", $src) as $i => $line) if (preg_match(EMOJI_RE, $line)) $js[] = basename($f) . ':' . ($i + 1);
}
t(!$js, 'keine Emojis in Texten der Skripte ' . implode(' ', array_slice($js, 0, 10)));

// ---------- Knöpfe und Links: nie leer, ein Zeichen allein braucht einen Namen (auch in Skript- und PHP-Quellen) ----------
/** Knöpfe/Links im Quelltext: ohne Inhalt, oder nur ein Zeichen ohne Namen */
function leere_knoepfe(string $src): array {
    $src = (string)preg_replace_callback('#/\*.*?\*/#s', static fn($m) => str_repeat("\n", substr_count($m[0], "\n")), $src);
    // PHP-Blöcke und JS-Vergleiche/Pfeile so ersetzen, dass nur das Tag-Ende ein ">" ist
    $s = (string)preg_replace_callback('#<\?(?:php|=)(.*?)\?>#s', static fn($m) => '«' . str_replace(['<', '>'], ['‹', '›'], $m[1]) . '»' . str_repeat("\n", 0), $src);
    $s = str_replace(['=>', '->', ' > ', ' < ', ' >= ', ' <= '], ['=›', '-›', ' › ', ' ‹ ', ' ›= ', ' ‹= '], $s);
    $out = [];
    if (!preg_match_all('#<(button|a)\b([^<>]*)>((?:(?!<(?:button|a)\b).){0,400}?)</\1>#s', $s, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return $out;
    foreach ($m as $x) {
        $tag = $x[1][0]; $attr = $x[2][0]; $body = $x[3][0];
        $icon = '#\b(?:gnUiEl|gnUi|gnDot|gn_ui|gn_dot)\([^()]*(?:\([^()]*\))?[^()]*\)|<svg\b.*?</svg>|<i\b[^<>]*>\s*</i>|<span\b[^<>]*aria-hidden[^<>]*>[^<]*</span>#s';
        $rest = preg_replace($icon, '', $body, -1, $icons);
        $rest = preg_replace('#«\s*(?:echo\s+)?|;?\s*»|\becho\b|[\'"`+;\s]|\\\\n#u', '', (string)$rest);
        if ($rest !== '') continue;
        $named = preg_match('#\b(?:aria-label|aria-labelledby|title|data-label)\s*=#', $attr);
        // ohne Zeichen und ohne Text: immer ein Fehler (auch mit Namen ist nichts zu sehen), außer ein Stil zeichnet den Inhalt
        if ($icons === 0 && preg_match('#\bclass="[^"]*\b(?:mini-switch|rl-preset)\b#i', $attr) && $named) continue;
        if ($icons > 0 && $named) continue;
        $out[] = substr_count(substr($s, 0, $x[0][1]), "\n") + 1 . ': ' . mb_substr(preg_replace('/\s+/', ' ', $x[0][0]), 0, 140);
    }
    return $out;
}
$leer = [];
foreach (array_merge(glob("$root/*.php"), glob("$root/inc/*/*.php"), glob("$root/widgets/*/*.php"), glob("$root/assets/js/*.js")) as $f) {
    if (preg_match('/^(site-dict|ui-icons|furhub)/', basename($f))) continue;
    foreach (leere_knoepfe((string)file_get_contents($f)) as $l) $leer[] = basename($f) . ':' . $l;
}
t(leere_knoepfe("'<button type=\"button\" data-x>' + '' + '</button>'") !== [] && leere_knoepfe("'<button data-x>' + gnUi('kreuz') + '</button>'") !== []
    && leere_knoepfe("'<button aria-label=\"Löschen\">' + gnUi('kreuz') + '</button>'") === [], 'Prüfung erkennt leere und namenlose Knöpfe');
t(!$leer, 'keine leeren oder namenlosen Knöpfe/Links in den Quellen ' . implode(' | ', array_slice($leer, 0, 8)));
t(!$ohne, 'keine Knöpfe/Links ohne Namen auf den Seiten (' . count($ohne) . ') ' . implode(' | ', array_map(fn($k) => $k . ' [' . $ohne[$k][0] . ']', array_slice(array_keys($ohne), 0, 8))));

// Stile: furhub.css gehört zu den Furry-Spielen (Spielinhalt)
$css = [];
foreach (glob("$root/assets/css/*.css") as $f) if (basename($f) !== 'furhub.css' && preg_match_all('/content:\s*([\'"])(.*?)\1/u', (string)file_get_contents($f), $m)) foreach ($m[2] as $c) if (preg_match(EMOJI_RE, $c)) $css[] = basename($f) . ' ' . $c;
t(!$css, 'keine Emojis in Stil-Texten ' . implode(' | ', array_slice($css, 0, 5)));

t(!$broken, 'keine Fehlerseiten oder PHP-Meldungen ' . implode(', ', array_slice($broken, 0, 8)));
t($seen > 150, "$seen Seitenansichten geprüft");
if ($list) foreach ($found as $k => $at) echo '     ' . $k . '   [' . $at[0] . (count($at) > 1 ? ' +' . (count($at) - 1) : '') . "]\n";
t(!$found, 'keine Emojis in der ausgelieferten Oberfläche (' . count($found) . ' Stellen; --liste zeigt sie)');
echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
