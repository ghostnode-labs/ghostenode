<?php
/**
 * Gemeinsame Hilfsfunktionen für alle Nodes.
 * Liegt bewusst in /inc, damit index.php die Datei nicht als eigene Seite auflistet.
 */

// Deutsche Zeitzone verwenden – viele Server stehen auf UTC, dann wären alle Uhrzeiten 1–2 Std. daneben
date_default_timezone_set('Europe/Berlin');

// ---------- Ordnerstruktur ----------
// /            Seiten (URLs bleiben stabil)
// /inc/core    Grundlagen (Datenbank, Login, Seiten, Widgets)   /inc/modules  Fach-Module   /inc/tpl  Seiten-Vorlagen
// /assets/css  /assets/js   /widgets   /uploads (öffentliche Galerie-Bilder)   /clients (Nexus-Desktop-Client)   /tools (CLI)
// /data        alles Private – per .htaccess gesperrt:
//              db/ (SQLite)  json/ (Daten-Dokumente)  cache/  archive/  keys/ (Schlüssel)  uploads/ (private Bilder)  config.php
if (!defined('APP_ROOT')) define('APP_ROOT', dirname(__DIR__, 2));
if (!defined('DATA_DIR')) define('DATA_DIR', APP_ROOT . '/data');

/** Pfad im privaten Datenordner; legt Unterordner bei Bedarf an */
function data_path(string $rel): string {
    $p = DATA_DIR . '/' . ltrim($rel, '/');
    $d = substr($rel, -1) === '/' ? rtrim($p, '/') : dirname($p);
    if (!is_dir($d)) @mkdir($d, 0755, true);
    return $p;
}

/** Einmalig: Dateien der alten Ordnerstruktur an ihren neuen Platz verschieben */
function storage_upgrade(): void {
    if (is_file(DATA_DIR . '/.layout-v2')) return;
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    if (!is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");
    if (!is_file(DATA_DIR . '/index.html')) @file_put_contents(DATA_DIR . '/index.html', '');
    $move = function (string $from, string $to) {
        if (!file_exists($from) || file_exists($to)) return;
        if (!is_dir(dirname($to))) @mkdir(dirname($to), 0755, true);
        @rename($from, $to);
    };
    foreach (['budget_data.json', 'fix_subs_data.json', 'budget_settings.json', 'con_data.json', 'countdown_data.json', 'feed_sources.json'] as $f) $move(APP_ROOT . '/' . $f, DATA_DIR . '/json/' . $f);
    foreach (glob(APP_ROOT . '/links_*.json') ?: [] as $f) $move($f, DATA_DIR . '/json/' . basename($f));
    foreach (['feed_cache.json', 'linkcheck_cache.json', 'linkcheck_job.json'] as $f) $move(APP_ROOT . '/' . $f, DATA_DIR . '/cache/' . $f);
    foreach (glob(APP_ROOT . '/archive/*') ?: [] as $f) $move($f, DATA_DIR . '/archive/' . basename($f));
    foreach (glob(APP_ROOT . '/archive_budget/*') ?: [] as $f) $move($f, DATA_DIR . '/archive/budget/' . basename($f));
    foreach (glob(DATA_DIR . '/*.sqlite*') ?: [] as $f) $move($f, DATA_DIR . '/db/' . basename($f));
    foreach (glob(DATA_DIR . '/.*_key_*.php') ?: [] as $f) $move($f, DATA_DIR . '/keys/' . basename($f));
    $move(APP_ROOT . '/.openbanking.php', DATA_DIR . '/keys/openbanking.php');
    $move(DATA_DIR . '/furhub_img', DATA_DIR . '/uploads/furhub');
    foreach (['archive', 'archive_budget'] as $d) if (is_dir(APP_ROOT . '/' . $d) && !(glob(APP_ROOT . '/' . $d . '/*') ?: [])) @rmdir(APP_ROOT . '/' . $d);
    @file_put_contents(DATA_DIR . '/.layout-v2', date('c'));
}
storage_upgrade();
require_once __DIR__ . '/database.php';

/** JSON-Datei laden; bei fehlender oder kaputter Datei den Standardwert liefern. */
function load_json(string $path, $default) {
    $key = doc_key($path);   // MySQL-Modus: Dokument aus der Datenbank
    if ($key !== null) {
        $raw = doc_read($key);
        if ($raw === null) return $default;
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $default;
    }
    if (!is_file($path)) return $default;
    $decoded = json_decode((string)@file_get_contents($path), true);
    return is_array($decoded) ? $decoded : $default;
}

/**
 * JSON-Datei sicher speichern: erst in eine temporäre Datei schreiben, dann umbenennen.
 * So bleibt die alte Datei intakt, falls beim Schreiben etwas schiefgeht.
 */
function save_json(string $path, $data): bool {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $key = doc_key($path);
    if ($key !== null) return doc_write($key, $json);
    if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    return rename($tmp, $path);
}

/** Betrag im deutschen Format, z. B. 1.234,50 */
function eur($amount): string {
    return number_format((float)$amount, 2, ',', '.');
}

/** Kurzform für htmlspecialchars */
function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Deutscher Monatsname + Jahr, z. B. "November 2026" */
function german_month_year(?int $timestamp = null): string {
    $months = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli',
               'August', 'September', 'Oktober', 'November', 'Dezember'];
    $timestamp = $timestamp ?? time();
    return $months[(int)date('n', $timestamp)] . ' ' . date('Y', $timestamp);
}

/** Nur http(s)-Links durchlassen (verhindert z. B. javascript:-Links aus fremden Feeds). */
function safe_url(string $url): string {
    return preg_match('#^https?://#i', trim($url)) ? trim($url) : '#';
}

/**
 * Betrag aus Formular oder CSV lesen. Versteht "12.50", "12,50" und "1.234,56".
 */
function parse_amount($raw): float {
    $s = preg_replace('/[^\d,.\-]/', '', trim((string)$raw));
    if ($s === '' || $s === '-') return 0.0;
    $lastComma = strrpos($s, ',');
    $lastDot = strrpos($s, '.');
    if ($lastComma !== false && ($lastDot === false || $lastComma > $lastDot)) {
        // Komma ist Dezimaltrenner -> Punkte sind Tausendertrenner
        $s = str_replace(['.', ','], ['', '.'], $s);
    } else {
        // Punkt ist Dezimaltrenner -> Kommas sind Tausendertrenner
        $s = str_replace(',', '', $s);
    }
    return round((float)$s, 2);
}

/** Deutsches Datum mit Wochentag, z. B. "Mi, 25. August 2027, 14:00 Uhr" */
function german_datetime(int $ts, bool $with_time = true): string {
    $days = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    $months = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli',
               'August', 'September', 'Oktober', 'November', 'Dezember'];
    $txt = $days[(int)date('w', $ts)] . ', ' . date('j', $ts) . '. ' . $months[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    return $with_time ? $txt . ', ' . date('H:i', $ts) . ' Uhr' : $txt;
}

/** Favicon als Emoji (data-URI), damit jede Seite im Browser-Tab erkennbar ist. */
/** 8.1: Mehrsprachig – Wörterbuch + Übersetzer einbinden (einmal pro Seite) */
function site_i18n_tags(): string {
    static $done = false; if ($done) return ''; $done = true;
    $v = @filemtime(APP_ROOT . '/assets/js/site-dict.js') ?: 1;
    $cv = '';   // 8.1: freigegebene Community-Übersetzungen (uebersetzen.php)
    try { $cv = function_exists('setting') ? (string)setting('i18ncomm_ver', '') : ''; } catch (Throwable $e) { $cv = ''; }
    return '<script src="assets/js/site-dict.js?v=' . $v . '" defer></script>' . ($cv !== '' ? '<script src="uebersetzen.php?js=1&amp;v=' . rawurlencode($cv) . '" defer></script>' : '') . '<script src="assets/js/site-i18n.js?v=' . (@filemtime(APP_ROOT . '/assets/js/site-i18n.js') ?: 1) . '" defer></script>';
}
/**
 * 8.1: Bild mit WebP-Variante (liegt neben dem Original eine .webp-Datei, bekommen Browser die kleinere Datei; sonst das Original).
 * $src relativ zur Webseite, z. B. „assets/img/landing/nexus-home.jpg“. Breite/Höhe (falls bekannt) verhindern Springen beim Laden.
 */
function img_pic(string $src, string $alt, string $loading = 'lazy', string $extra = ''): string {
    $webp = preg_replace('/\.(jpe?g|png)$/i', '.webp', $src);
    $dims = '';
    $file = APP_ROOT . '/' . ltrim($src, '/');
    if (is_file($file) && ($sz = @getimagesize($file))) $dims = ' width="' . (int)$sz[0] . '" height="' . (int)$sz[1] . '"';
    $img = '<img src="' . e($src) . '" alt="' . e($alt) . '" loading="' . e($loading) . '" decoding="async"' . $dims . ($extra !== '' ? ' ' . $extra : '') . '>';
    return $webp !== $src && is_file(APP_ROOT . '/' . ltrim($webp, '/')) ? '<picture><source srcset="' . e($webp) . '" type="image/webp">' . $img . '</picture>' : $img;
}
require_once __DIR__ . '/brand.php';
function emoji_favicon(string $icon = ''): string {
    // Bildname (oder leer) = Seitenbild der Datei; bekannte Zeichen = deren Bild; nur ein selbst gewähltes, unbekanntes Zeichen bleibt
    $icon = GN_EMOJI_IMAGES[str_replace("\u{FE0F}", '', $icon)] ?? $icon;
    if ($icon === '' || preg_match('/^[a-z0-9-]+$/D', $icon)) {
        $name = gn_img_key(basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))) ?? ($icon !== '' ? $icon : 'startseite');
        if ($name === 'GhostSocials') return wolf_favicon();
        return '<link rel="icon" type="image/svg+xml" href="' . gn_img_url($name) . '">' . favicon_watch();
    }
    return '<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>' . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . '</text></svg>">' . favicon_watch();
}
/** Tab-Symbol mit dem Wolfskopf (GhostCommunity, GhostSocials) */
function wolf_favicon(): string {
    return '<link rel="icon" type="image/png" sizes="32x32" href="assets/img/brand/wolf-32.png"><link rel="icon" type="image/png" sizes="128x128" href="assets/img/brand/wolf-128.png">'
        . '<link rel="apple-touch-icon" href="assets/img/brand/wolf-256.png">' . favicon_watch();
}
/** Skripte, die jede Seite mit Tab-Symbol mitbekommt */
function favicon_watch(): string {
    // Sitzungs-Wächter: nur wenn ein Anmelde-Cookie da ist (Besucher bekommen nichts); meldet bei Ablauf automatisch ab
    $watch = auth_has_cookie() ? '<script src="assets/js/session-watch.js" defer></script>' : '';
    // 🔒 Sperre nach Leerlauf (inc/core/twofa_lock.php): Sperr-Ebene über der Seite, nur wo sie gilt
    if ($watch !== '' && function_exists('twofa_lock_script_tag')) { try { $watch .= twofa_lock_script_tag(); } catch (Throwable $e) { /* nie die Seite stören */ } }
    // 🔞 18+-Auszeit (inc/modules/auszeit18.php): Timer nur auf 18+-Seiten mit eingeschalteter Auszeit
    if ($watch !== '' && function_exists('az18_script_tag')) { try { $watch .= az18_script_tag(); } catch (Throwable $e) { /* nie die Seite stören */ } }
    return $watch;
}

// 8.1: Neben-Domains → Haupt-Domain (Admin → System → Domains)
if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST'])) {
    // 8.2.1: nicht, während site.php selbst noch geladen wird (dann fehlen dort Konstanten wie SITE_SCHEMA_VERSION und die
    // Datenbank-Einrichtung bräche auf einer frischen Datenbank ab) – site.php holt den Schutz am Ende nach
    if (!defined('SITE_SCHEMA_VERSION') && in_array(realpath(__DIR__ . '/site.php'), get_included_files(), true)) $GLOBALS['__dom_guard_pending'] = true;
    else { try { require_once __DIR__ . '/site.php'; require_once APP_ROOT . '/inc/modules/domains.php'; dom_guard(); } catch (Throwable $e) { /* nie blockieren */ } }
}

// Webseite 2.0: einheitliches Menü auf allen Seiten
require_once __DIR__ . '/sitenav.php';
sitenav_start();
// 9.4: Sicherheits-Header und CSRF-Token für alle Seiten (inc/core/websec.php)
require_once __DIR__ . '/websec.php';
websec_start();
// 9.3: unbehandelte Fehler → saubere 500er-Seite mit Fehler-ID
require_once __DIR__ . '/errors.php';
errors_install_handlers();
