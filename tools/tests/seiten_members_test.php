<?php
/**
 * Zugriff „members“ (nur angemeldet, für Gäste unsichtbar): Migration 48 erweitert die CHECK-Regel von pages.access ohne Datenverlust
 * (wiederholbar, bei Abbruch bleibt die alte Tabelle), und der Wert wirkt in Menü, Suche, Startseite, Web-API und beim Direktaufruf.
 * Pflichtseiten bleiben offen. Echte Aufrufe ohne Anmeldung über den eingebauten PHP-Server, nur Testdaten.
 *   php tools/tests/seiten_members_test.php            (SQLite) · php tools/ci/my.php tools/tests/seiten_members_test.php (Test-MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmembers-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_save_path($tmp); session_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }

$db = site_db();
$mysql = db_is_mysql();
page_cat_schema();
pages_sync();
if (!auth_configured()) auth_create('mitglied' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', (int)$db->query('SELECT id FROM roles WHERE is_system = 1 ORDER BY id')->fetchColumn(), 'Test');
$rows = $db->query('SELECT slug, access, allowed_roles, category_id FROM pages')->fetchAll(PDO::FETCH_ASSOC);
$ALT = "'public', 'users', 'roles'";

/** Stand vor Migration 48 herstellen (alte Regel, user_version 47). $tabellenRegel: MariaDB mit Regel an der Tabelle statt an der Spalte */
$alt = function (bool $tabellenRegel = false) use ($db, $mysql, $ALT): void {
    if ($mysql) {
        foreach ($db->rawQuery("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pages' AND CONSTRAINT_TYPE = 'CHECK' AND CONSTRAINT_NAME = 'pages_alt_chk'")->fetchAll(PDO::FETCH_COLUMN) as $c)
            $db->rawExec("ALTER TABLE pages DROP CONSTRAINT `$c`");
        $def = "MEDIUMTEXT COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public'";
        $db->rawExec($tabellenRegel ? "ALTER TABLE pages MODIFY access $def, ADD CONSTRAINT pages_alt_chk CHECK (access IN ($ALT))" : "ALTER TABLE pages MODIFY access $def CHECK (access IN ($ALT))");
    } else {
        $sql = (string)$db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'pages'")->fetchColumn();
        $sql = preg_replace('/(access\s+IN\s*\()[^)]*(\))/i', '${1}' . $ALT . '$2', $sql);
        $sql = preg_replace('/^CREATE TABLE\s+"?pages"?/', 'CREATE TABLE pages_alt', $sql);
        $db->exec($sql); $db->exec('INSERT INTO pages_alt SELECT * FROM pages'); $db->exec('DROP TABLE pages'); $db->exec('ALTER TABLE pages_alt RENAME TO pages');
    }
    $db->exec('PRAGMA user_version = 47');
};
$kann = function (string $wert) use ($db): bool {
    try { $db->prepare("UPDATE pages SET access = ? WHERE slug = 'mm-alt'")->execute([$wert]); return true; } catch (PDOException $e) { return false; }
};
$abzug = fn() => $db->query('SELECT * FROM pages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

$mk = $db->prepare("INSERT INTO pages (slug, kind, template, title, description, icon, category_id, sort, access, hidden, content) VALUES (?, 'custom', 'notes', ?, 'Beschreibung Zebra', '', NULL, 1, ?, 0, ?)");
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
    // ---------- Migration mit vorhandenen Daten ----------
    $mk->execute(['mm-alt', 'Alt', 'users', '{"text":"Umlaute äöü ✓ \' \" \\\\"}']);
    $wegId = 0;
    foreach ($mysql ? [false, true] : [false] as $tab) {
        $alt($tab);
        if (!$wegId) { $mk->execute(['mm-weg', 'Weg', 'public', '{}']); $wegId = (int)$db->lastInsertId(); $db->exec("DELETE FROM pages WHERE slug = 'mm-weg'"); }
        $was = $tab ? 'Regel an der Tabelle' : 'Regel an der Spalte';
        t(!$kann('members') && $kann('users'), "vorher: „members“ lässt sich nicht speichern ($was)");
        $vor = $abzug();
        if (!$mysql) {   // Abbruch mitten in der Migration: alles bleibt beim Alten
            $db->beginTransaction(); site_pages_access_members($db); $db->rollBack();
            t($abzug() === $vor && !$kann('members'), 'Abbruch (Rollback): alte Tabelle unverändert');
        }
        site_migrate($db);
        t((int)$db->query('PRAGMA user_version')->fetchColumn() === SITE_SCHEMA_VERSION && $abzug() === $vor, "Migration: alle Zeilen unverändert ($was)");
        t($kann('members') && $kann('users') && $kann('roles') && $kann('public') && !$kann('quatsch'), "danach: alle vier Werte, sonst nichts ($was)");
        $db->exec("UPDATE pages SET access = 'members' WHERE slug = 'mm-alt'");
        $vor = $abzug();
        $db->exec('PRAGMA user_version = 47'); site_migrate($db); site_pages_access_members($db);
        t($abzug() === $vor && $kann('members') && !$kann('quatsch'), "wiederholt: ohne Änderung ($was)");
        $db->exec("UPDATE pages SET access = 'users' WHERE slug = 'mm-alt'");
    }
    $mk->execute(['mm-neu', 'Neu', 'public', '{}']);
    t((int)$db->lastInsertId() > $wegId, 'Nummer einer gelöschten Seite wird nicht neu vergeben');
    $f = page_fields_from_post(['title' => 'Mitglieder', 'access' => 'members']);
    $db->prepare('UPDATE pages SET title = ?, access = ? WHERE slug = ?')->execute([$f['title'], $f['access'], 'mm-neu']);
    t(page_get('mm-neu')['access'] === 'members', 'Seitenverwaltung: „members“ wird gespeichert');

    // ---------- Wirkung für Gäste ----------
    $db->exec("UPDATE pages SET access = 'public', allowed_roles = '' WHERE kind = 'file'");
    $db->exec("UPDATE page_categories SET members_only = 0"); page_cat_closed(0, true);
    $menu = fn(?array $u) => json_encode(sitenav_model($u), JSON_UNESCAPED_SLASHES);
    foreach (['market.php', 'changelog.php', 'feedback.php', 'moderation.php', 'upload.php'] as $s) t(str_contains($get('index.php')[1], 'href="' . $s . '"') || str_contains($get('index.php')[1], 'next=' . $s), "offen: Startseite verweist auf $s");
    t(str_contains($menu(null), '"market.php"'), 'offen: Menü mit Marktplatz');
    $db->exec("UPDATE pages SET access = 'members' WHERE slug IN ('market.php', 'changelog.php', 'feedback.php', 'moderation.php', 'upload.php', 'impressum.php', 'datenschutz.php', 'regeln.php')");
    $db->exec("UPDATE pages SET access = 'members' WHERE slug = 'mm-neu'");
    [, $start] = $get('index.php');
    foreach (['market.php', 'changelog.php', 'feedback.php', 'moderation.php', 'upload.php'] as $s) t(!str_contains($start, 'href="' . $s) && !str_contains($start, 'next=' . $s), "Startseite: für Gäste kein Verweis auf $s");
    t(!str_contains($start, 'id="dienst-upload"'), 'Startseite: keine Karte (auch kein „Bald“) für den unsichtbaren Dienst');
    foreach (['market.php', 'changelog.php', 'mm-neu'] as $s) t(!str_contains($menu(null), $s), "Menü: Gast sieht $s nicht");
    foreach (['market.php', 'changelog.php', 'feedback.php'] as $s) {
        [$code, , $to] = $get($s);
        t($code === 302 && str_contains($to, 'admin.php?next=' . $s), "Direktaufruf $s führt zur Anmeldung ($code)");
    }
    [$code, $body, $to] = $get('page.php?p=mm-neu');
    t($code === 302 && str_contains($to, 'admin.php?next=page.php') && !str_contains($body, 'Zebra'), "eigene Seite: Direktaufruf führt zur Anmeldung ($code)");
    foreach (['impressum.php', 'datenschutz.php', 'regeln.php'] as $s) t($get($s)[0] === 200, "Pflichtseite $s bleibt offen");
    foreach (['Markt', 'Zebra', 'Changelog'] as $q) {
        [, $body] = $get('search.php?json=1&q=' . $q);
        t(!preg_match('#market\.php|changelog\.php|mm-neu#', $body), "Suche „{$q}“: für Gäste nichts davon");
    }
    t(!page_visible_in_index(page_get('market.php'), false), 'Übersichten (Dashboard, Web-API ohne Konto): verborgen');
    $GLOBALS['__wa_user'] = ['id' => 1];
    t(page_visible_in_index(page_get('market.php'), false), 'Web-API mit Schlüssel (bekannte Person): sichtbar');
    unset($GLOBALS['__wa_user']);

    // ---------- Widgets zeigen Gästen nichts von Seiten, die sie nicht öffnen dürfen ----------
    require_once $root . '/inc/core/widgets.php';
    $wm = []; foreach (['countdowns', 'calendar', 'market', 'feed', 'rss', 'nexus', 'clock'] as $w) $wm[$w] = require $root . '/widgets/' . $w . '/widget.php';
    $db->exec("UPDATE pages SET access = 'public' WHERE kind = 'file'");
    t(count(array_filter($wm, 'widget_allowed')) === 7, 'Widgets: Seiten offen → für Gäste sichtbar');
    $db->exec("UPDATE pages SET access = 'members' WHERE slug IN ('countdown.php', 'calendar.php', 'market.php', 'feed.php', 'changelog.php', 'nexus.php')");
    t(array_keys(array_filter($wm, 'widget_allowed')) === ['clock'] && !widget_page_open('changelog.php') && !widget_page_open('nexus.php') && widget_page_open('events.php'), 'Widgets: Seiten nur für Angemeldete → für Gäste weg');

    // ---------- Angemeldet ----------
    $x = user_load((int)$db->query('SELECT id FROM users ORDER BY id')->fetchColumn());
    t(page_visible_in_index(page_get('market.php'), false) === false, 'noch Gast');
    $_SESSION['auth'] = ['uid' => (int)$x['id'], 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create((int)$x['id'], false)];
    $u = current_user(true);
    t($u !== null && page_access_ok(page_get('market.php')) && page_visible_in_index(page_get('mm-neu'), false), 'angemeldet: sichtbar und offen');
    t(str_contains($menu($u), 'market.php') && str_contains($menu($u), 'mm-neu'), 'angemeldet: im Menü');
    t(count(array_filter($wm, 'widget_allowed')) === 7 && widget_page_open('nexus.php'), 'angemeldet: Widgets wieder da');
} finally {
    proc_terminate($proc); proc_close($proc);
    $db->exec("DELETE FROM pages WHERE slug LIKE 'mm-%'");
    $r = $db->prepare('UPDATE pages SET access = ?, allowed_roles = ?, category_id = ? WHERE slug = ?');
    foreach ($rows as $p) $r->execute([$p['access'], $p['allowed_roles'], $p['category_id'], $p['slug']]);
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
