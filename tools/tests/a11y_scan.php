<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.9 Durchlauf über alle öffentlichen Seiten: Barrierefreiheit (WCAG-Grundregeln) und fehlende Übersetzungen – eigene Umsetzung.
 *   php tools/tests/a11y_scan.php                    Bericht (Seiten für Gäste, in einer Wegwerf-Kopie der Datenbank)
 *   php tools/tests/a11y_scan.php --strict           zusätzlich Exit-Code 1, wenn „harte“ Funde übrig sind
 *   php tools/tests/a11y_scan.php --pages=a.php,b.php --i18n   nur diese Seiten, mit Liste der nicht übersetzten Texte
 *   php my.php tools/tests/a11y_scan.php             gegen ein lokales Test-MySQL/MariaDB
 * Die Seiten werden von einem eingebauten PHP-Server (127.0.0.1) ausgeliefert und als fertiges HTML ausgewertet – so zählen auch Texte und
 * Bedienelemente, die PHP erst zusammenbaut. Geprüft wird (WCAG 2.2): Sprache der Seite (3.1.1), Titel (2.4.2), Bilder mit Alt-Text (1.1.1),
 * Beschriftung von Formularfeldern (1.3.1/3.3.2/4.1.2), Namen von Knöpfen und Links (4.1.2/2.4.4), Überschriften-Reihenfolge (1.3.1/2.4.6),
 * doppelte IDs (4.1.1), Hauptbereich (2.4.1), positive tabindex-Werte (2.4.3). Übersetzungen: dieselbe Auflösung wie assets/js/site-i18n.js
 * (Wörterbuch assets/i18n/site*.tsv). Kontrast, Schriftgröße und Klickflächen prüft tools/tests/contrast_sweep.js im Browser.
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt = getopt('', ['strict', 'i18n', 'pages::', 'json']);
$tmp = sys_get_temp_dir() . '/gna11y-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';

// Konto anlegen, damit die Webseite als „eingerichtet“ gilt
$db = site_db();
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['A11yRole']);
auth_create('a11y' . bin2hex(random_bytes(2)), 'Test-Passwort-123!', (int)$db->lastInsertId(), 'A11y');

// Seiten: alle öffentlichen laut Seitenregister + bekannte öffentliche Einstiegsseiten
$pages = [];
foreach (PAGE_DEFAULTS as $f => $d) if (($d[4] ?? '') === 'public') $pages[] = $f;
foreach (['index.php', 'downloads.php', 'changelog.php', 'events.php', 'wiki.php', 'nexuswiki.php', 'vip.php', 'status.php', 'regeln.php', 'themes.php', 'uebersetzen.php', 'dev.php', 'search.php', 'creator.php', 'market.php', 'tutorials.php', 'showcase.php', 'furhub.php', 'medien.php', 'u.php'] as $f) if (is_file($root . '/' . $f)) $pages[] = $f;
$pages = array_values(array_unique(array_filter($pages, fn($f) => is_file($root . '/' . $f) && $f !== 'admin.php')));
if (!empty($opt['pages'])) $pages = array_values(array_intersect($pages, explode(',', (string)$opt['pages'])) ?: explode(',', (string)$opt['pages']));
sort($pages);

// Wörterbuch (wie tools/i18n-build.php: site.tsv + weitere site-*.tsv)
$dict = [];
foreach (array_merge([$root . '/assets/i18n/site.tsv'], glob($root . '/assets/i18n/site-*.tsv') ?: []) as $f) foreach (is_file($f) ? file($f, FILE_IGNORE_NEW_LINES) : [] as $line) {
    if ($line === '' || str_starts_with($line, '//')) continue;
    $c = explode("\t", $line);
    if (count($c) === 4) $dict[trim($c[0])] = true;
}
/** wahrscheinlich deutscher Fließtext/Beschriftung (Umlaut/ß, bekannte Funktionswörter oder Endungen) – Eigennamen, Technik-Begriffe und Zahlen sind kein Fund */
function a11y_german(string $t): bool {
    if (preg_match('/[äöüÄÖÜß]/u', $t)) return true;
    if (preg_match('/\b(und|oder|der|die|das|den|dem|des|ein|eine|einen|einer|mit|für|von|vom|zum|zur|zu|im|in|auf|aus|bei|nach|nicht|kein|keine|ist|sind|wird|werden|kann|dein|deine|deiner|dir|dich|du|Sie|ihr|wir|alle|neu|neue|neuer|noch|nur|auch|als|wie|wenn|dass|bitte|hier|mehr|alles|jetzt|zurück|weiter|speichern|löschen|suchen|öffnen|schließen|laden|senden|anmelden|abmelden)\b/iu', $t)) return true;
    if (preg_match('/\p{L}{4,}(ung|ungen|keit|heit|lich|isch|schaft|chen|lein)\b/u', $t)) return true;
    return false;
}
/** wie tr() in assets/js/site-i18n.js: ist der Text (oder sein Kern ohne Rand-Zeichen / mit # statt Zahlen) bekannt? */
function a11y_known(string $text, array $dict, int $depth = 0): bool {
    $t = trim((string)preg_replace('/\s+/u', ' ', $text));
    if ($t === '' || isset($dict[$t])) return true;
    preg_match('/^[^\p{L}\p{N}„"(]+/u', $t, $h); $h = $h[0] ?? '';
    $rest = substr($t, strlen($h));
    preg_match('/[\s:…→←▾▸▶◀·.!?)"“]+$/u', $rest, $tl); $tl = $tl[0] ?? '';
    $core = $tl !== '' ? substr($rest, 0, strlen($rest) - strlen($tl)) : $rest;
    if ($core !== '' && isset($dict[$core])) return true;
    $num = fn(string $s): string => (string)preg_replace('/\d+(?:[.,:]\d+)*/', '#', $s);
    if ($num($t) !== $t) foreach ([$t, $rest, $core] as $s) if (isset($dict[$num($s)])) return true;   // erst ungekürzt, dann ohne Rand-Zeichen
    if ($depth < 2 && $core !== '' && str_contains($core, ' · ')) { foreach (explode(' · ', $core) as $p) if (a11y_known($p, $dict, $depth + 1)) return true; }
    return false;
}

// eingebauter Server
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($p, "/");
if (!preg_match("/^[A-Za-z0-9_-]+\.php$/", $f) || !is_file($f)) { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

const HARD = ['lang', 'title', 'img-alt', 'label', 'name', 'dup-id', 'tabindex'];
$report = []; $missing = [];
foreach ($pages as $f) {
    $ch = curl_init('http://127.0.0.1:' . $port . '/' . $f);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0', 'Accept-Language: de'], CURLOPT_FOLLOWLOCATION => false]);
    $html = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 200 || stripos($html, '<html') === false) { $report[$f] = ['_skip' => ['HTTP ' . $code . ($code >= 300 && $code < 400 ? ' (Weiterleitung, z. B. Anmeldung/Einrichtung nötig)' : '')]]; continue; }
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    $x = new DOMXPath($dom);
    $F = [];
    $add = function (string $k, string $msg) use (&$F) { $F[$k][] = $msg; };
    $desc = function (DOMElement $e): string { return '<' . $e->nodeName . ($e->getAttribute('id') !== '' ? ' id="' . $e->getAttribute('id') . '"' : '') . ($e->getAttribute('name') !== '' ? ' name="' . $e->getAttribute('name') . '"' : '') . ($e->getAttribute('class') !== '' ? ' class="' . mb_substr($e->getAttribute('class'), 0, 30) . '"' : '') . '>'; };
    // Sprache, Titel, Hauptbereich
    $htmlEl = $x->query('//html')->item(0);
    if (!$htmlEl instanceof DOMElement || trim($htmlEl->getAttribute('lang')) === '') $add('lang', 'html ohne lang');
    $title = $x->query('//title')->item(0);
    if (!$title || trim($title->textContent) === '') $add('title', 'kein <title>');
    if (!$x->query('//main | //*[@role="main"]')->length) $add('landmark', 'kein <main>');
    // Bilder
    foreach ($x->query('//img') as $e) { if (!$e->hasAttribute('alt') && $e->getAttribute('role') !== 'presentation') $add('img-alt', $desc($e) . ' ' . mb_substr($e->getAttribute('src'), 0, 60)); }
    foreach ($x->query('//input[@type="image"]') as $e) if (trim($e->getAttribute('alt')) === '') $add('img-alt', $desc($e));
    // Beschriftung von Feldern
    $labelFor = [];
    foreach ($x->query('//label[@for]') as $l) $labelFor[$l->getAttribute('for')] = true;
    foreach ($x->query('//input[not(@type="hidden" or @type="submit" or @type="button" or @type="reset" or @type="image")] | //select | //textarea') as $e) {
        /** @var DOMElement $e */
        $id = $e->getAttribute('id');
        $named = trim($e->getAttribute('aria-label')) !== '' || trim($e->getAttribute('aria-labelledby')) !== '' || ($id !== '' && isset($labelFor[$id])) || trim($e->getAttribute('title')) !== '';
        if (!$named) for ($p = $e->parentNode; $p; $p = $p->parentNode) if ($p instanceof DOMElement && $p->nodeName === 'label') { $named = true; break; }
        if (!$named) $add('label', $desc($e) . (trim($e->getAttribute('placeholder')) !== '' ? ' (nur Platzhalter „' . mb_substr($e->getAttribute('placeholder'), 0, 30) . '“)' : ''));
    }
    // Namen von Knöpfen und Links
    foreach ($x->query('//button | //a[@href] | //*[@role="button"]') as $e) {
        $name = trim($e->textContent) !== '' || trim($e->getAttribute('aria-label')) !== '' || trim($e->getAttribute('aria-labelledby')) !== '' || trim($e->getAttribute('title')) !== '';
        if (!$name) foreach ($x->query('.//img[@alt!=""] | .//*[@aria-label!=""] | .//svg/title', $e) as $_) { $name = true; break; }
        if (!$name) $add('name', $desc($e) . ' ' . mb_substr($e->getAttribute('href'), 0, 50));
    }
    foreach ($x->query('//input[@type="submit" or @type="button"]') as $e) if (trim($e->getAttribute('value')) === '' && trim($e->getAttribute('aria-label')) === '') $add('name', $desc($e));
    // Überschriften
    $prev = 0; $h1 = 0;
    foreach ($x->query('//h1|//h2|//h3|//h4|//h5|//h6') as $e) {
        $lv = (int)substr($e->nodeName, 1);
        if ($lv === 1) $h1++;
        if ($prev > 0 && $lv > $prev + 1) $add('heading-skip', 'h' . $prev . ' → h' . $lv . ' „' . mb_substr(trim($e->textContent), 0, 40) . '“');
        if (trim($e->textContent) === '') $add('heading-empty', $desc($e));
        $prev = $lv;
    }
    if ($h1 === 0) $add('h1', 'keine <h1>');
    // IDs, tabindex
    $seen = [];
    foreach ($x->query('//*[@id]') as $e) { $i = $e->getAttribute('id'); if (isset($seen[$i])) $add('dup-id', '#' . $i); $seen[$i] = true; }
    foreach ($x->query('//*[@tabindex]') as $e) if ((int)$e->getAttribute('tabindex') > 0) $add('tabindex', $desc($e));
    // Texte, die das Wörterbuch nicht kennt (nur lesbarer Text; gleiche Ausnahmen wie site-i18n.js)
    if (isset($opt['i18n'])) {
        $skip = fn(DOMNode $n) => (bool)$x->query('ancestor-or-self::*[self::script or self::style or self::textarea or self::code or self::pre or @data-no-i18n or contains(concat(" ", normalize-space(@class), " "), " user-content ") or @contenteditable]', $n)->length;
        foreach ($x->query('//text()') as $n) {
            $t = trim((string)preg_replace('/\s+/u', ' ', $n->nodeValue));
            if ($t === '' || !preg_match('/\p{L}{2,}/u', $t) || $skip($n)) continue;
            if (!a11y_known($t, $dict) && a11y_german($t)) $missing[$f][$t] = true;
        }
        foreach ($x->query('//*[@placeholder or @title or @aria-label or @alt]') as $e) {
            if ($skip($e)) continue;
            foreach (['placeholder', 'title', 'aria-label', 'alt'] as $a) { $t = trim($e->getAttribute($a)); if ($t !== '' && preg_match('/\p{L}{2,}/u', $t) && !a11y_known($t, $dict) && a11y_german($t)) $missing[$f][$t] = true; }
        }
    }
    $report[$f] = $F;
}
proc_terminate($proc);

$hard = 0; $soft = 0;
if (isset($opt['json'])) { echo json_encode(['report' => $report, 'missing' => array_map('array_keys', $missing)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n"; }
else {
    echo "Seiten geprüft: " . count($pages) . "\n";
    foreach ($report as $f => $F) {
        if (isset($F['_skip'])) { echo "  ~ $f: " . $F['_skip'][0] . "\n"; continue; }
        foreach ($F as $k => $list) { $n = count($list); in_array($k, HARD, true) ? $hard += $n : $soft += $n; echo ($F ? '  ' : '') . ($k && in_array($k, HARD, true) ? '✖' : '·') . " $f [$k] ×$n: " . implode(' | ', array_slice($list, 0, 3)) . ($n > 3 ? ' …' : '') . "\n"; }
    }
    if (isset($opt['i18n'])) { $m = array_sum(array_map('count', $missing)); echo "\nNicht übersetzte Texte: $m in " . count($missing) . " Seiten\n"; foreach ($missing as $f => $l) echo "  $f: " . count($l) . "\n"; }
    echo "\nHarte Funde: $hard, weiche Hinweise: $soft\n";
}
if (isset($opt['i18n']) && !empty($opt['pages'])) { foreach ($missing as $f => $l) { echo "\n== $f ==\n"; foreach (array_keys($l) as $t) echo $t . "\n"; } }
exit(isset($opt['strict']) && $hard > 0 ? 1 : 0);
