<?php
/**
 * Pflicht- und Infoseiten bleiben für Gäste offen, egal was in der Seitenverwaltung steht (Vorfall 30.12.2026: Kategorie „Nur für Angemeldete“
 * sperrte Impressum und Datenschutz). Echte Aufrufe ohne Anmeldung über den eingebauten PHP-Server, nur Testdaten.
 *   php tools/tests/pflichtseiten_test.php            (SQLite) · php my.php tools/tests/pflichtseiten_test.php (Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpflicht-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }

$db = site_db();
page_cat_schema();
pages_sync();
if (!auth_configured()) auth_create('pflicht' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', (int)$db->query('SELECT id FROM roles WHERE is_system = 1 ORDER BY id')->fetchColumn(), 'Test');
$rows = $db->query('SELECT slug, access, allowed_roles, category_id FROM pages')->fetchAll(PDO::FETCH_ASSOC);
$cats = $db->query('SELECT id, members_only FROM page_categories')->fetchAll(PDO::FETCH_ASSOC);

file_put_contents($tmp . '/cfg.json', json_encode($cfg));
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' chdir(' . var_export($root, true) . '); $f = basename(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)); if (!preg_match("/^[A-Za-z0-9]+\.php$/D", $f) || !is_file($f)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$get = function (string $f) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . '/' . $f);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $b = (string)curl_exec($ch); $r = [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $b, (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL)]; curl_close($ch);
    return $r;
};
try {
    foreach (['impressum.php', 'datenschutz.php', 'transparenz.php', 'regeln.php'] as $f) t(in_array($f, PAGE_ALWAYS_PUBLIC, true), "Liste enthält $f");
    foreach (['moderation.php', 'admin.php', 'dashboard.php', 'budget.php', 'regeln18.php', 'daten18.php', 'loona.php'] as $f) t(!in_array($f, PAGE_ALWAYS_PUBLIC, true), "Liste enthält nie $f");
    foreach (['Kategorie nur für Angemeldete' => ['public', 1], 'Zugriff „nur angemeldet“' => ['users', 0], 'Zugriff „roles“ + Kategorie' => ['roles', 1]] as $name => [$access, $mo]) {
        $db->exec("UPDATE pages SET access = '$access', allowed_roles = ''");
        $db->exec('UPDATE page_categories SET members_only = ' . $mo);
        $db->prepare('UPDATE pages SET category_id = ? WHERE category_id IS NULL')->execute([(int)$cats[0]['id']]);
        foreach (PAGE_ALWAYS_PUBLIC as $f) {
            [$code, $body, $to] = $get($f);
            t($code === 200 && $to === '' && str_contains($body, '</html>'), "$name: Gast sieht $f ($code $to)");
        }
        foreach (PAGE_GUEST_OPEN as $f) {
            [$code, , $to] = $get($f);
            t($access === 'public' ? $code === 200 : $code === 302, "$name: Gast " . ($access === 'public' ? 'sieht' : 'sieht nicht') . " $f ($code)");
        }
        [$code, , $to] = $get('feedback.php');
        t($code === 302 && str_contains($to, 'admin.php?next=feedback.php'), "$name: andere Seiten bleiben gesperrt ($code)");
        [$code, , $to] = $get('moderation.php');
        t($code === 302 && str_contains($to, 'admin.php?next=moderation.php'), "$name: eigene Moderations-Hinweise bleiben privat ($code)");
    }
    // Wartungsmodus: Pflichtseiten bleiben erreichbar, ohne Menü und ohne Verweise in gesperrte Bereiche; alles andere bleibt zu
    set_setting('maintenance', '1'); set_setting('maintenance_from', ''); set_setting('maintenance_until', '');
    t(site_settings()['maintenance'] === true || setting('maintenance', '0') === '1', 'Wartung an');
    foreach (PAGE_ALWAYS_PUBLIC as $f) {
        [$code, $body, $to] = $get($f);
        t($code === 200 && $to === '' && str_contains($body, '</html>') && !str_contains($body, 'Wartungsarbeiten</h1>'), "Wartung: Gast sieht $f ($code)");
        preg_match_all('#<a\b[^>]*?\shref="([^"]*)"#i', $body, $m);
        $zu = array_values(array_filter($m[1], fn($h) => !preg_match('~^(#|https?:|mailto:|tel:|//)~i', $h) && preg_match('~(\.php|/)([?#]|$)~', $h) && !in_array(basename((string)strtok($h, '?#')), PAGE_ALWAYS_PUBLIC, true)));
        t(!$zu && !str_contains($body, 'class="gn-nav"'), "Wartung: $f ohne Menü und ohne Verweise in gesperrte Bereiche" . ($zu ? ': ' . implode(' ', array_slice($zu, 0, 5)) : ''));
    }
    t(str_contains($get('impressum.php')[1], 'href="datenschutz.php"'), 'Wartung: Verweise zwischen Pflichtseiten bleiben');
    foreach (['index.php', 'feedback.php', 'linkcheck.php', 'medien.php', 'page.php?p=x'] as $f) t($get($f)[0] === 503, "Wartung: $f bleibt gesperrt");
    set_setting('maintenance', '0');
    t(str_contains($get('impressum.php')[1], 'class="gn-nav"'), 'ohne Wartung wieder mit Menü');

    // Link-Check: Gäste sehen nur Links aus Seiten, die sie selbst öffnen dürfen
    $db->exec("UPDATE pages SET access = 'public', allowed_roles = ''");
    $db->exec('UPDATE page_categories SET members_only = 0');
    require_once $root . '/inc/modules/hub.php';
    $mk = $db->prepare("INSERT INTO pages (slug, kind, template, title, description, icon, category_id, sort, access, hidden) VALUES (?, 'custom', 'links', ?, '', '', ?, 1, ?, ?)");
    foreach ([['pflicht-offen', 'Offener Hub', 'public', 0], ['pflicht-rolle', 'Geheimer Hub', 'roles', 0], ['pflicht-versteckt', 'Versteckter Hub', 'public', 1]] as [$sl, $ti, $ac, $hi]) {
        $mk->execute([$sl, $ti, (int)$cats[0]['id'], $ac, $hi]);
        save_json(hub_data_file('page_' . $sl), ['Kategorie ' . $sl => [['title' => 'Titel ' . $sl, 'url' => 'https://' . $sl . '.example/'], ['title' => 'Gemeinsam ' . $sl, 'url' => 'https://gemeinsam.example/']]]);
    }
    [$code, $body] = $get('linkcheck.php');
    t($code === 200 && str_contains($body, 'pflicht-offen.example') && str_contains($body, 'Gemeinsam pflicht-offen'), 'Link-Check: Links offener Hubs sichtbar');
    foreach (['pflicht-rolle', 'pflicht-versteckt', 'Geheimer Hub', 'Versteckter Hub'] as $x) t(!str_contains($body, $x), "Link-Check: für Gäste nichts aus „{$x}“");
    // mit gespeicherten Prüfergebnissen (der Normalfall auf dem Server) – jede Zustandsart einmal
    require_once $root . '/inc/modules/linkcheck.php';
    $lr = fn(int $c, string $f = '') => ['code' => $c, 'status' => classify_status($c), 'final_url' => $f, 'error' => $c ? '' : 'nicht erreichbar', 'ms' => 5];
    foreach ([[200, 'https://www.pflicht-offen.example/x', 'data-state="ok"'], [200, 'https://neu.beispiel.example/', 'data-state="moved"'], [404, '', 'data-state="broken"'], [0, '', 'data-state="dead"'], [403, '', 'data-state="blocked"']] as [$c, $f, $want]) {
        save_json(LINKCHECK_CACHE, ['checked_at' => time(), 'results' => ['https://pflicht-offen.example/' => $lr($c, $f)]]);
        [$code, $body] = $get('linkcheck.php');
        t($code === 200 && str_contains($body, $want), "Link-Check mit Ergebnissen: $want ($code)");
    }
    @unlink(LINKCHECK_CACHE);
    $db->exec('UPDATE page_categories SET members_only = 1');
    t(!str_contains($get('linkcheck.php')[1], 'pflicht-offen'), 'Link-Check: Hub in Mitglieder-Kategorie bleibt für Gäste verborgen');
    t(!str_contains($get('index.php')[1], 'pflicht-offen'), 'Menü: Seiten aus Mitglieder-Kategorien stehen für Gäste nicht drin');
    // eigene Seite in Mitglieder-Kategorie: auch per Direktlink zu; Startseite zeigt Dienste mit Schloss statt „Bald“; API-Schlüssel sieht alles
    [$code, , $to] = $get('page.php?p=pflicht-offen');
    t($code === 302 && str_contains($to, 'admin.php?next=page.php'), "eigene Seite in Mitglieder-Kategorie: Direktlink führt zur Anmeldung ($code)");
    t(str_contains($get('index.php')[1], 'next=gamehub.php'), 'Startseite: GhostGames aus Mitglieder-Kategorie führt zur Anmeldung, nicht „Bald“');
    page_cat_closed(0, true);
    $row = page_get('pflicht-offen');
    t(!page_visible_in_index($row, false) && page_visible_in_index($row, false, true), 'Gast: Seite verborgen, mit $ignoreCat sichtbar');
    $GLOBALS['__wa_user'] = ['id' => 1];
    t(page_visible_in_index($row, false), 'Web-API mit Schlüssel (ohne Sitzung): Kategorie-Sperre gilt nicht');
    unset($GLOBALS['__wa_user']);
    // aufgegangene Seite: nur, wenn auch die Zielseite offen ist
    $db->exec('UPDATE page_categories SET members_only = 0'); page_cat_closed(0, true);
    if ($fur = page_get('furry.php')) {
        t(page_merged_open($fur), 'furry.php: offen, solange Furry Hub offen ist');
        $db->exec("UPDATE pages SET access = 'users' WHERE slug = 'furhub.php'");
        t(!page_merged_open($fur), 'furry.php: Links verborgen, wenn Furry Hub zu ist');
        $db->exec("UPDATE pages SET access = 'public' WHERE slug = 'furhub.php'");
    }
    // Gäste-Suche in den Medien: Zwischenspeicher
    require_once $root . '/inc/modules/medien.php';
    $calls = 0; $load = function () use (&$calls) { return ['posts' => [['id' => ++$calls]]]; };
    $s = fn(string $q, string $o = 'new', string $p = 'e926', ?callable $l = null) => medien_gast_search($p, $q, $o, 1, 40, '', $l ?? $load);
    $a = $s('fox'); $b = $s(' fox ', 'quatsch'); $c = $s('wolf');
    t($calls === 2 && $a === $b && $c !== $a, 'Medien: gleiche Gäste-Suche (auch andere Schreibweise) kommt aus dem Zwischenspeicher');
    $files = glob(DATA_DIR . '/cache/medien-gast/*.json');
    t(count($files) === 2 && !preg_grep('/fox|wolf/', $files), 'Medien: Suchbegriff nicht im Dateinamen');
    foreach ($files as $f) touch($f, time() - 400);
    clearstatcache(); $s('fox');
    t($calls === 3, 'Medien: nach 5 Minuten neu');
    $n0 = $calls; $s('', 'new', 'waifuim'); $s('', 'new', 'waifuim');
    t($calls === $n0 + 2, 'Medien: Quellen mit Zufallsbildern nie gemerkt');
    $n0 = $calls; $s('fox', 'random'); $s('fox', 'random');
    t($calls === $n0 + 2, 'Medien: „zufällig“ nie gemerkt');
    $leer = 0; $el = function () use (&$leer) { $leer++; return ['posts' => []]; };
    $s('nichts', 'new', 'e926', $el); $s('nichts', 'new', 'e926', $el);
    t($leer === 2, 'Medien: leere Ergebnisse nie gemerkt');
    $err = function (callable $f): string { try { $f(); return ''; } catch (NsfwError $e) { return $e->getMessage(); } };
    t($err(fn() => $s('fox', 'new', 'rule34')) === 'Unbekannte Quelle.' && $err(fn() => $s("fox\xff")) === 'Ungültige Suche.', 'Medien: gesperrte Quelle und kaputte Zeichen abgelehnt');
    $n0 = $calls; $s('fox'); $gleich = $calls === $n0;
    $cfg0 = nsfw_cfg(); nsfw_cfg_save(['blacklist' => array_merge((array)$cfg0['blacklist'], ['pflichttest_tag'])] + $cfg0);
    t($gleich && in_array('pflichttest_tag', nsfw_blacklist(), true), 'Medien: Test-Sperrwort aktiv'); $s('fox');
    t($calls === $n0 + 1, 'Medien: geänderte Sperrliste wirkt sofort');
    nsfw_cfg_save($cfg0);
    $db->exec('UPDATE page_categories SET members_only = 1');
    // einmaliges Öffnen: nur beim ersten Mal, danach zählt die Seitenverwaltung
    set_setting('pages_guest_open', '0');
    $db->exec("UPDATE pages SET access = 'users' WHERE slug IN ('medien.php', 'feedback.php')");
    pages_sync();
    t(page_get('medien.php')['access'] === 'public' && page_get('feedback.php')['access'] === 'users', 'einmalig geöffnet: medien.php, andere Seiten unverändert');
    $db->exec("UPDATE pages SET access = 'users' WHERE slug = 'medien.php'");
    pages_sync();
    t(page_get('medien.php')['access'] === 'users', 'danach wieder schließbar');
    t(str_contains((string)file_get_contents($root . '/lizenzen.php'), "empty(\$GLOBALS['__gn_wartung_pflicht']) && hw18_viewer_ok("), 'Wartung: lizenzen.php ohne den geschützten Teil');
    t(!page_always_public(['kind' => 'custom', 'slug' => 'impressum.php']), 'gilt nur für Dateiseiten, nicht für selbst angelegte');
    [$code, $body] = $get('index.php');
    foreach (['impressum.php', 'datenschutz.php', 'regeln.php', 'transparenz.php'] as $f) t($code === 200 && str_contains($body, 'href="' . $f . '"'), "Startseite verlinkt $f für Gäste");
} finally {
    proc_terminate($proc); proc_close($proc);
    $u = $db->prepare('UPDATE pages SET access = ?, allowed_roles = ?, category_id = ? WHERE slug = ?');   // MySQL-Testdatenbank bleibt bestehen
    foreach ($rows as $r) $u->execute([$r['access'], $r['allowed_roles'], $r['category_id'], $r['slug']]);
    $db->exec("DELETE FROM pages WHERE slug LIKE 'pflicht-%'");
    foreach ($cats as $c) $db->prepare('UPDATE page_categories SET members_only = ? WHERE id = ?')->execute([(int)$c['members_only'], (int)$c['id']]);
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
