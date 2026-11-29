<?php
/**
 * 9.3 Gemeinsame Bausteine für Wettbewerbe (contests.php), Showcase (showcase.php) und Tutorials (tutorials.php):
 *  - Datenbank-Einrichtung aller drei Bereiche (Site-Datenbank, SQLite oder MySQL über die Db-Übersetzung; Version in settings.c93_schema,
 *    nur hinzufügend – alte Daten bleiben)
 *  - geprüfte Bild-Uploads (PNG/JPG/WebP, neu kodiert ohne Metadaten), ausgeliefert über media.php?i=<id>
 *  - sichere Mini-Formatierung (fett, kursiv, Code, Listen, https-Links) – alles andere wird als Text angezeigt
 *  - Video-Einbettung nur YouTube (youtube-nocookie.com) / Vimeo (dnt=1), erst nach Klick – vorher keine Verbindung zu Fremdservern
 *  - Formular-Schlüssel (zusätzlich zur Herkunftsprüfung von guard_post), Bremse je Konto, Mindest-Kontoalter, Meldungen
 * 18+-Inhalte sind in allen drei Bereichen verboten (Regeln + Melden + Moderation); es gibt hier kein 18+-Tor.
 */
require_once __DIR__ . '/../core/pages.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over (Bremse je Minute)

const C93_SCHEMA = '1';
const GM_IMG_MAX_BYTES = 3 * 1024 * 1024;
const GM_IMG_MAX_SIDE = 4096;
const GM_IMG_MIN_SIDE = 16;
const GM_IMG_STORE_SIDE = 1600;          // größere Bilder werden verkleinert
const GM_REPORT_KINDS = ['entry' => 'Einreichung', 'tutorial' => 'Tutorial', 'showcase' => 'Showcase-Eintrag'];

function c93_db(): PDO { return site_db(); }

/** Tabellen aller drei Bereiche anlegen / migrieren (idempotent, nur hinzufügend) */
function c93_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = c93_db();
    if (setting('c93_schema', '0') === C93_SCHEMA && in_array('tu_steps', db_tables($db), true)) return;
    // Migration 1 (9.3)
    $db->exec("CREATE TABLE IF NOT EXISTS gm_images (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL DEFAULT 0, mime TEXT NOT NULL DEFAULT '', w INTEGER NOT NULL DEFAULT 0,
        h INTEGER NOT NULL DEFAULT 0, size INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_gm_images_user ON gm_images (user_id, created)');
    $db->exec("CREATE TABLE IF NOT EXISTS gm_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, ref INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0,
        reason TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0, UNIQUE (kind, ref, user_id))");
    // Wettbewerbe
    $db->exec("CREATE TABLE IF NOT EXISTS ct_contests (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, kind TEXT NOT NULL DEFAULT 'contest', title TEXT NOT NULL DEFAULT '',
        theme TEXT NOT NULL DEFAULT '', rules TEXT NOT NULL DEFAULT '', starts INTEGER NOT NULL DEFAULT 0, sub_end INTEGER NOT NULL DEFAULT 0, vote_end INTEGER NOT NULL DEFAULT 0,
        max_entries INTEGER NOT NULL DEFAULT 1, points INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'draft', image TEXT NOT NULL DEFAULT '',
        created_by INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS ct_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, contest_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', pos INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ct_categories_c ON ct_categories (contest_id, pos)');
    $db->exec("CREATE TABLE IF NOT EXISTS ct_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, contest_id INTEGER NOT NULL, user_id INTEGER NOT NULL, title TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '', image TEXT NOT NULL DEFAULT '', link_world TEXT NOT NULL DEFAULT '', link_avatar TEXT NOT NULL DEFAULT '', link_ext TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'ok', dq_reason TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ct_entries_c ON ct_entries (contest_id, status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ct_entries_u ON ct_entries (contest_id, user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS ct_votes (id INTEGER PRIMARY KEY AUTOINCREMENT, contest_id INTEGER NOT NULL, category_id INTEGER NOT NULL, entry_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL, points INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'ok', iph TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0,
        UNIQUE (category_id, user_id, entry_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ct_votes_cu ON ct_votes (contest_id, user_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ct_votes_e ON ct_votes (entry_id, status)');
    // Showcase
    $db->exec("CREATE TABLE IF NOT EXISTS sc_items (id INTEGER PRIMARY KEY AUTOINCREMENT, week TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'link', title TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', image TEXT NOT NULL DEFAULT '', src TEXT NOT NULL DEFAULT '', pos INTEGER NOT NULL DEFAULT 0,
        created_by INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_sc_items_week ON sc_items (week, pos)');
    // Tutorials
    $db->exec("CREATE TABLE IF NOT EXISTS tu_tutorials (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '',
        category TEXT NOT NULL DEFAULT '', difficulty TEXT NOT NULL DEFAULT 'leicht', author_id INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'draft',
        review_note TEXT NOT NULL DEFAULT '', reviewer_id INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0, helpful_yes INTEGER NOT NULL DEFAULT 0,
        helpful_no INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, published INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_tu_status ON tu_tutorials (status, published)');
    $db->exec("CREATE TABLE IF NOT EXISTS tu_steps (id INTEGER PRIMARY KEY AUTOINCREMENT, tutorial_id INTEGER NOT NULL, pos INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL DEFAULT '',
        body TEXT NOT NULL DEFAULT '', image TEXT NOT NULL DEFAULT '', video TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_tu_steps_t ON tu_steps (tutorial_id, pos)');
    $db->exec("CREATE TABLE IF NOT EXISTS tu_feedback (tutorial_id INTEGER NOT NULL, voter TEXT NOT NULL, helpful INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (tutorial_id, voter))");
    $db->exec("CREATE TABLE IF NOT EXISTS tu_seen (tutorial_id INTEGER NOT NULL, voter TEXT NOT NULL, ts INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (tutorial_id, voter))");
    set_setting('c93_schema', C93_SCHEMA);
}

// ---------- kleine Hilfen ----------

function gm_slug(string $s, int $max = 60): string {
    $s = strtr(mb_strtolower(trim($s)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    return substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-'), 0, $max);
}
/** Einzeiliger Text: keine Steuerzeichen, Leerraum zusammengefasst, gekürzt */
function gm_line(string $s, int $max): string {
    $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_convert_encoding($s, 'UTF-8', 'UTF-8'));
    return trim(mb_substr(trim((string)preg_replace('/\s+/u', ' ', $s)), 0, $max));
}
/** Mehrzeiliger Text: Zeilenumbrüche bleiben, sonst keine Steuerzeichen, gekürzt */
function gm_text(string $s, int $max): string {
    $s = str_replace(["\r\n", "\r"], "\n", mb_convert_encoding($s, 'UTF-8', 'UTF-8'));
    $s = (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', '', $s);
    $s = (string)preg_replace("/\n{3,}/", "\n\n", $s);
    return trim(mb_substr($s, 0, $max));
}
/** Datum+Uhrzeit aus <input type="datetime-local"> (Ortszeit des Servers) → Zeitstempel */
function gm_parse_dt(string $s, string $label): int {
    $s = trim($s);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/', $s, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59)
        throw new InvalidArgumentException('„' . $label . '“ bitte als Datum mit Uhrzeit angeben.');
    return (int)mktime((int)$m[4], (int)$m[5], 0, (int)$m[2], (int)$m[3], (int)$m[1]);
}
function gm_dt_input(int $ts): string { return $ts > 0 ? date('Y-m-d\TH:i', $ts) : ''; }
function gm_dt(int $ts): string { return $ts > 0 ? date('d.m.Y, H:i', $ts) . ' Uhr' : '–'; }
/** https-Link prüfen (keine Zugangsdaten in der Adresse, keine lokalen Ziele) – leer erlaubt */
function gm_https(string $u): string {
    $u = trim($u);
    if ($u === '') return '';
    if (strlen($u) > 500 || !preg_match('#^https://[^\s<>"\'\\\\]+$#i', $u) || !filter_var($u, FILTER_VALIDATE_URL)) throw new InvalidArgumentException('Links bitte als vollständige https://-Adresse.');
    $p = parse_url($u);
    if (!$p || empty($p['host']) || isset($p['user']) || isset($p['pass'])) throw new InvalidArgumentException('Ungültiger Link.');
    $h = strtolower($p['host']);
    if ($h === 'localhost' || filter_var($h, FILTER_VALIDATE_IP) || !str_contains($h, '.')) throw new InvalidArgumentException('Links bitte auf eine öffentliche Webseite.');
    return $u;
}
/** VRChat-Welt oder -Avatar: ID (wrld_…/avtr_…) oder Link auf vrchat.com → einheitlicher Link; leer erlaubt */
function gm_vrc_link(string $s, string $kind): string {
    $s = trim($s);
    if ($s === '') return '';
    $pre = $kind === 'avatar' ? 'avtr' : 'wrld';
    if (!preg_match('/\b(' . $pre . '_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\b/i', $s, $m)
        || (str_contains($s, '://') && !preg_match('#^https://(www\.)?vrchat\.com/#i', $s)))
        throw new InvalidArgumentException($kind === 'avatar' ? 'VRChat-Avatar bitte als avtr_…-ID oder Link auf vrchat.com.' : 'VRChat-Welt bitte als wrld_…-ID oder Link auf vrchat.com.');
    return 'https://vrchat.com/home/' . ($kind === 'avatar' ? 'avatar' : 'world') . '/' . strtolower($m[1]);
}
/** ISO-Woche „JJJJ-Www“ prüfen (gibt die normalisierte Woche zurück oder '') */
function gm_week(string $w): string {
    if (!preg_match('/^(\d{4})-W(\d{2})$/', trim($w), $m)) return '';
    $d = (new DateTimeImmutable('now'))->setISODate((int)$m[1], (int)$m[2]);
    return $d->format('o-\WW') === trim($w) ? trim($w) : '';
}
function gm_week_now(?int $ts = null): string { return date('o-\WW', $ts ?? time()); }
/** Montag–Sonntag einer ISO-Woche als Text */
function gm_week_label(string $w): string {
    if (!gm_week($w)) return $w;
    [$y, $n] = explode('-W', $w);
    $d = (new DateTimeImmutable('today'))->setISODate((int)$y, (int)$n, 1);
    return 'KW ' . (int)$n . ' / ' . $y . ' · ' . $d->format('d.m.') . '–' . $d->modify('+6 days')->format('d.m.Y');
}
function gm_week_shift(string $w, int $weeks): string {
    [$y, $n] = explode('-W', $w);
    return (new DateTimeImmutable('today'))->setISODate((int)$y, (int)$n, 1)->modify(($weeks >= 0 ? '+' : '') . $weeks . ' weeks')->format('o-\WW');
}

/** Anzeigename eines Kontos */
function gm_user_name(int $uid): string {
    static $c = [];
    if (isset($c[$uid])) return $c[$uid];
    $st = site_db()->prepare('SELECT username, display_name FROM users WHERE id = ?');
    $st->execute([$uid]);
    $r = $st->fetch();
    return $c[$uid] = $r ? ((string)$r['display_name'] !== '' ? (string)$r['display_name'] : (string)$r['username']) : 'Gelöschtes Konto';
}
/** Alter eines Kontos in Tagen (aus users.created_at) */
function gm_account_days(array $u): float {
    $t = strtotime((string)($u['created_at'] ?? '')) ?: time();
    return max(0, (time() - $t) / 86400);
}
/** Schreibende Aktionen: angemeldet, nicht während „Ansicht als Rolle“ */
function gm_require_user(?array $u): array {
    if (!$u) throw new InvalidArgumentException('Bitte zuerst anmelden.');
    if (!empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“ – erst die Vorschau beenden.');
    return $u;
}
function gm_can(?array $u, string $perm): bool { return $u !== null && in_array($perm, $u['permissions'] ?? [], true); }
/** Bremse je Konto (pro Minute) */
function gm_rate(string $what, int $uid, int $max): void {
    if (nw_rate_over('gm-' . $what . '|' . $uid, $max)) throw new InvalidArgumentException('Zu viele Anfragen – bitte kurz warten.');
}
/** Kurzer Kennwert der IP (nur zum Erkennen doppelter Abstimmungen; nicht umkehrbar) */
function gm_ip_hash(): string { return substr(hash_hmac('sha256', client_ip(), crypto_key('gnmedia')), 0, 16); }

// ---------- Formular-Schlüssel (zusätzlich zu guard_post / Herkunftsprüfung) ----------
function gm_csrf(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) auth_session();
    if (empty($_SESSION['gm_csrf']) || !is_string($_SESSION['gm_csrf'])) $_SESSION['gm_csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['gm_csrf'];
}
function gm_csrf_field(): string { return '<input type="hidden" name="_t" value="' . e(gm_csrf()) . '">'; }
function gm_csrf_ok(string $t): bool {
    $s = (string)($_SESSION['gm_csrf'] ?? '');
    return $s !== '' && $t !== '' && hash_equals($s, $t);
}
/** POST einer der drei Seiten prüfen: angemeldet, gleiche Herkunft, Formular-Schlüssel */
function gm_guard_post(): void {
    guard_post();
    if (!gm_csrf_ok((string)($_POST['_t'] ?? ''))) {
        audit('Anfrage abgelehnt', 'Formular-Schlüssel fehlt/falsch auf ' . basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), 'security');
        http_response_code(403);
        exit('Anfrage abgelehnt (Formular abgelaufen – bitte die Seite neu laden).');
    }
}
/** Rückmeldung nach dem Speichern (Post/Redirect/Get) */
function gm_flash(string $msg, bool $err = false): void { $_SESSION['gm_flash'] = [$msg, $err]; }
function gm_flash_html(): string {
    $f = $_SESSION['gm_flash'] ?? null;
    unset($_SESSION['gm_flash']);
    if (!is_array($f)) return '';
    return '<div class="gm-flash' . ($f[1] ? ' err' : '') . '" role="' . ($f[1] ? 'alert' : 'status') . '">' . ($f[1] ? '⚠ ' : '✔ ') . e((string)$f[0]) . '</div>';
}
function gm_redirect(string $to): void { header('Location: ' . $to, true, 303); exit; }

// ---------- Bilder ----------

function gm_img_dir(): string {
    $d = DATA_DIR . '/uploads/gnmedia';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
    return $d;
}
function gm_img_id_ok(string $id): bool { return (bool)preg_match('/^[0-9a-f]{24}$/', $id); }
function gm_img_url(string $id): string { return gm_img_id_ok($id) ? 'media.php?i=' . $id : ''; }
function gm_img_tag(string $id, string $alt, string $cls = '', string $loading = 'lazy'): string {
    if (!gm_img_id_ok($id)) return '';
    $st = c93_db()->prepare('SELECT w, h FROM gm_images WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) return '';
    return '<img src="' . e(gm_img_url($id)) . '" alt="' . e($alt) . '" width="' . (int)$r['w'] . '" height="' . (int)$r['h'] . '" loading="' . e($loading) . '" decoding="async"' . ($cls !== '' ? ' class="' . e($cls) . '"' : '') . '>';
}

/**
 * Hochgeladenes Bild prüfen und speichern → Bild-ID. Leerer Upload → ''.
 * Nur PNG, JPG und WebP; Größe/Abmessungen begrenzt; mit GD neu kodiert (entfernt Metadaten und versteckte Inhalte).
 * $file ist ein Eintrag aus $_FILES; für Tests kann $GLOBALS['__gm_test_upload'] die Prüfung is_uploaded_file ersetzen.
 */
function gm_img_store(int $uid, $file): string {
    c93_schema();
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || (string)($file['tmp_name'] ?? '') === '') return '';
    $tmp = (string)$file['tmp_name'];
    $uploaded = !empty($GLOBALS['__gm_test_upload']) ? is_file($tmp) : is_uploaded_file($tmp);
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$uploaded) throw new InvalidArgumentException('Bild-Upload fehlgeschlagen.');
    $size = (int)@filesize($tmp);
    if ($size <= 0 || $size > GM_IMG_MAX_BYTES) throw new InvalidArgumentException('Das Bild ist zu groß (max. 3 MB).');
    $info = @getimagesize($tmp);
    $types = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_WEBP => 'image/webp'];
    if (!$info || !isset($types[$info[2]])) throw new InvalidArgumentException('Nur Bilder im Format PNG, JPG oder WebP.');
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w > GM_IMG_MAX_SIDE || $h > GM_IMG_MAX_SIDE || $w < GM_IMG_MIN_SIDE || $h < GM_IMG_MIN_SIDE) throw new InvalidArgumentException('Ungültige Bildgröße (16–4096 Pixel je Seite).');
    $max = (int)setting('gm_img_per_day', '40');
    $st = c93_db()->prepare('SELECT COUNT(*) FROM gm_images WHERE user_id = ? AND created > ?');
    $st->execute([$uid, time() - 86400]);
    if ((int)$st->fetchColumn() >= max(1, $max)) throw new InvalidArgumentException('Heute schon zu viele Bilder hochgeladen – bitte morgen weiter.');
    $id = bin2hex(random_bytes(12));
    $dest = gm_img_dir() . '/' . $id;
    $mime = $types[$info[2]];
    $done = false;
    if (function_exists('imagecreatefromstring')) {
        $im = @imagecreatefromstring((string)file_get_contents($tmp));
        if (!$im) throw new InvalidArgumentException('Das Bild ist beschädigt.');
        if ($w > GM_IMG_STORE_SIDE || $h > GM_IMG_STORE_SIDE) {
            $f = GM_IMG_STORE_SIDE / max($w, $h);
            $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
            $dst = imagecreatetruecolor($nw, $nh);
            imagealphablending($dst, false); imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($im); $im = $dst; $w = $nw; $h = $nh;
        } else { imagealphablending($im, false); imagesavealpha($im, true); }
        if (function_exists('imagewebp') && @imagewebp($im, $dest, 86)) { $mime = 'image/webp'; $done = true; }
        elseif (@imagepng($im, $dest, 7)) { $mime = 'image/png'; $done = true; }
        imagedestroy($im);
    }
    if (!$done && !(!empty($GLOBALS['__gm_test_upload']) ? copy($tmp, $dest) : move_uploaded_file($tmp, $dest))) throw new InvalidArgumentException('Bild konnte nicht gespeichert werden.');
    c93_db()->prepare('INSERT INTO gm_images (id, user_id, mime, w, h, size, created) VALUES (?, ?, ?, ?, ?, ?, ?)')
           ->execute([$id, $uid, $mime, $w, $h, (int)filesize($dest), time()]);
    return $id;
}
function gm_img_delete(string $id): void {
    if (!gm_img_id_ok($id)) return;
    // nur löschen, wenn das Bild nirgends mehr verwendet wird (z. B. Showcase übernimmt das Bild einer Einreichung)
    $db = c93_db();
    $n = 0;
    foreach (['SELECT COUNT(*) FROM ct_entries WHERE image = ?', 'SELECT COUNT(*) FROM ct_contests WHERE image = ?', 'SELECT COUNT(*) FROM sc_items WHERE image = ?', 'SELECT COUNT(*) FROM tu_steps WHERE image = ?'] as $sql) {
        $st = $db->prepare($sql); $st->execute([$id]); $n += (int)$st->fetchColumn();
    }
    if ($n > 0) return;
    @unlink(gm_img_dir() . '/' . $id);
    $db->prepare('DELETE FROM gm_images WHERE id = ?')->execute([$id]);
}
/** Gehört das Bild diesem Konto? (für Übernahme bestehender Bilder) */
function gm_img_owner(string $id): ?int {
    if (!gm_img_id_ok($id)) return null;
    $st = c93_db()->prepare('SELECT user_id FROM gm_images WHERE id = ?');
    $st->execute([$id]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}
function gm_img_serve(string $id): void {
    c93_schema();
    if (!gm_img_id_ok($id)) { http_response_code(404); exit; }
    $st = c93_db()->prepare('SELECT mime FROM gm_images WHERE id = ?');
    $st->execute([$id]);
    $mime = (string)$st->fetchColumn();
    $file = gm_img_dir() . '/' . $id;
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) || !is_file($file)) { http_response_code(404); exit; }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($file));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($file);
    exit;
}

// ---------- Sichere Mini-Formatierung ----------

/**
 * Text mit wenigen Formaten → HTML. Erlaubt: **fett**, *kursiv*, `Code`, Listen (- / 1.), Leerzeile = Absatz,
 * [Text](https://…) als Link (rel=nofollow ugc). Alles andere (auch HTML) wird als Text angezeigt. Keine Bilder, keine Einbettungen.
 */
function gm_format(string $s): string {
    $s = gm_text($s, 20000);
    if ($s === '') return '';
    $inline = function (string $t): string {
        $t = htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $codes = [];
        $t = (string)preg_replace_callback('/`([^`\n]{1,200})`/', function ($m) use (&$codes) { $codes[] = '<code>' . $m[1] . '</code>'; return "\x01" . (count($codes) - 1) . "\x02"; }, $t);
        $t = (string)preg_replace_callback('/\[([^\]\n]{1,200})\]\((https:\/\/[^\s()<>"]{1,500})\)/', function ($m) use (&$codes) {
            $codes[] = '<a href="' . $m[2] . '" target="_blank" rel="noopener noreferrer nofollow ugc">' . $m[1] . '</a>'; return "\x01" . (count($codes) - 1) . "\x02"; }, $t);
        $t = (string)preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $t);
        $t = (string)preg_replace('/(?<![\*\w])\*(?=\S)(.+?)(?<=\S)\*(?![\*\w])/u', '<em>$1</em>', $t);
        for ($i = 0; $i < 3 && strpos($t, "\x01") !== false; $i++) $t = (string)preg_replace_callback('/\x01(\d+)\x02/', fn($m) => $codes[(int)$m[1]] ?? '', $t);
        return $t;
    };
    $out = '';
    foreach (preg_split("/\n{2,}/", $s) as $block) {
        $lines = explode("\n", $block);
        $ul = array_filter($lines, fn($l) => preg_match('/^\s*[-*•]\s+/u', $l)) && count(array_filter($lines, fn($l) => !preg_match('/^\s*[-*•]\s+/u', $l))) === 0;
        $ol = !$ul && count(array_filter($lines, fn($l) => !preg_match('/^\s*\d{1,3}[.)]\s+/', $l))) === 0;
        if ($ul || $ol) {
            $out .= $ul ? '<ul>' : '<ol>';
            foreach ($lines as $l) $out .= '<li>' . $inline((string)preg_replace($ul ? '/^\s*[-*•]\s+/u' : '/^\s*\d{1,3}[.)]\s+/', '', $l)) . '</li>';
            $out .= $ul ? '</ul>' : '</ol>';
        } else {
            $out .= '<p>' . implode('<br>', array_map($inline, $lines)) . '</p>';
        }
    }
    return $out;
}
function gm_plain(string $s, int $max = 200): string {
    $t = (string)preg_replace(['/\[([^\]]*)\]\([^)]*\)/', '/[*`]+/', '/^\s*([-•]|\d+[.)])\s+/m', '/\s+/u'], ['$1', '', '', ' '], $s);
    return mb_strlen(trim($t)) > $max ? mb_substr(trim($t), 0, $max - 1) . '…' : trim($t);
}

// ---------- Video: nur YouTube / Vimeo, erst nach Klick ----------

/** Link oder ID → 'youtube:ID' / 'vimeo:ID'; leer erlaubt, sonst Fehler */
function gm_video_parse(string $u): string {
    $u = trim($u);
    if ($u === '') return '';
    if (preg_match('#^(?:https?://)?(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtube-nocookie\.com/embed/|youtu\.be/)([A-Za-z0-9_-]{11})(?:[?&\#/].*)?$#i', $u, $m)) return 'youtube:' . $m[1];
    if (preg_match('#^(?:https?://)?(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d{5,12})(?:[?\#/].*)?$#i', $u, $m)) return 'vimeo:' . $m[1];
    throw new InvalidArgumentException('Videos nur von YouTube oder Vimeo (Link auf das Video).');
}
/** Platzhalter mit Hinweis; das iframe entsteht erst per Klick (assets/js/gnmedia.js) */
function gm_video_html(string $v, string $title): string {
    if (!preg_match('/^(youtube|vimeo):([A-Za-z0-9_-]{5,12})$/', $v, $m)) return '';
    [$kind, $id] = [$m[1], $m[2]];
    $src = $kind === 'youtube' ? 'https://www.youtube-nocookie.com/embed/' . $id . '?rel=0&autoplay=1' : 'https://player.vimeo.com/video/' . $id . '?dnt=1&autoplay=1';
    $ext = $kind === 'youtube' ? 'https://www.youtube.com/watch?v=' . $id : 'https://vimeo.com/' . $id;
    $name = $kind === 'youtube' ? 'YouTube' : 'Vimeo';
    $host = $kind === 'youtube' ? 'youtube-nocookie.com' : 'player.vimeo.com';
    return '<div class="gm-video" data-src="' . e($src) . '" data-title="' . e($title) . '">'
        . '<div class="gm-video-ph"><span class="gm-video-ic" aria-hidden="true">▶</span>'
        . '<p><b>Video von ' . $name . '</b><br><span class="muted">Erst nach dem Klick wird eine Verbindung zu <span data-no-i18n>' . $host . '</span> aufgebaut; dabei gelten die Datenschutzregeln von ' . $name . '. Vorher wird nichts geladen.</span></p>'
        . '<div class="gm-video-acts"><button type="button" class="btn gm-video-load">▶ Video laden</button>'
        . '<a class="btn btn-sm" href="' . e($ext) . '" target="_blank" rel="noopener noreferrer">Auf ' . $name . ' öffnen ↗</a></div></div></div>';
}

// ---------- Melden ----------
function gm_report(?array $u, string $kind, int $ref, string $reason): void {
    c93_schema();
    $u = gm_require_user($u);
    if (!isset(GM_REPORT_KINDS[$kind]) || $ref <= 0) throw new InvalidArgumentException('Unbekannter Inhalt.');
    gm_rate('report', (int)$u['id'], 5);
    $reason = gm_line($reason, 300);
    if (mb_strlen($reason) < 3) throw new InvalidArgumentException('Bitte kurz den Grund angeben.');
    c93_db()->prepare('INSERT OR IGNORE INTO gm_reports (kind, ref, user_id, reason, created) VALUES (?, ?, ?, ?, ?)')->execute([$kind, $ref, (int)$u['id'], $reason, time()]);
    audit('Inhalt gemeldet', GM_REPORT_KINDS[$kind] . ' #' . $ref . ': ' . $reason, 'warn', $u);
}
function gm_reports_open(): array {
    c93_schema();
    return c93_db()->query('SELECT * FROM gm_reports WHERE done = 0 ORDER BY created DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
}
function gm_report_done(int $id): void { c93_db()->prepare('UPDATE gm_reports SET done = 1 WHERE id = ?')->execute([$id]); }

/**
 * Kartenbreiten im 4er-Raster so anpassen, dass rechts keine Lücke bleibt (auch im 2er-Raster):
 * erst kleine Karten (S) auf M, dann die letzte Karte strecken. $w: Liste von 1..4.
 */
function gm_fill(array $w): array {
    if (!$w) return $w;
    for ($i = count($w) - 1; $i >= 0 && array_sum($w) % 2; $i--) if ($w[$i] === 1) $w[$i] = 2;
    $need = (4 - array_sum($w) % 4) % 4;
    // erst mehrere kleine Karten auf M (gleichmäßiger), erst danach eine Karte über die halbe Breite strecken
    foreach ([2, 4] as $cap) for ($i = count($w) - 1; $i >= 0 && $need > 0; $i--) { $add = min($need, $cap - $w[$i]); if ($add > 0) { $w[$i] += $add; $need -= $add; } }
    return $w;
}
function gm_sz(int $w): string { return 'sz-' . ['s', 's', 'm', 'l', 'xl'][max(1, min(4, $w))]; }

// ---------- Seitengerüst der drei Seiten ----------
function gm_page_head(string $title, string $icon, string $desc = ''): void {
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Content-Type-Options: nosniff');
    // Einbettungen nur von youtube-nocookie.com / player.vimeo.com (und erst nach Klick, siehe gnmedia.js)
    header("Content-Security-Policy: frame-src https://www.youtube-nocookie.com https://player.vimeo.com; object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' · GhostNode</title>' . ($desc !== '' ? '<meta name="description" content="' . e($desc) . '">' : '')
        . emoji_favicon($icon) . '<link rel="stylesheet" href="assets/css/hud.css"><link rel="stylesheet" href="assets/css/community.css"></head>'
        . '<body class="cm"><main class="wrapper cm-wrap" id="main">' . gm_flash_html();
}
function gm_page_foot(): void { echo '</main><script src="assets/js/gnmedia.js"></script></body></html>'; }
/** kleines Formular (POST, Formular-Schlüssel, Aktion) – $attrs z. B. data-confirm="…" */
function gm_form(string $action, array $hidden = [], string $attrs = '', bool $files = false): string {
    $h = '<form method="POST"' . ($files ? ' enctype="multipart/form-data"' : '') . $attrs . '>' . gm_csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    return $h;
}
/** „Melden“ als aufklappbares Mini-Formular */
function gm_report_form(string $kind, int $ref, string $back): string {
    return '<details class="cm-report"><summary class="small muted">⚑ Melden</summary>' . gm_form('report', ['kind' => $kind, 'ref' => $ref, 'back' => $back], ' class="cm-form"')
        . '<label class="field" for="rp' . $kind . $ref . '">Grund</label><input id="rp' . $kind . $ref . '" name="reason" maxlength="300" required placeholder="z. B. fremdes Werk, 18+-Inhalt, Spam">'
        . '<div class="cm-row"><button class="btn btn-sm">Meldung senden</button></div></form></details>';
}
/** Rücksprung nach einer Aktion: „back“ aus dem Formular oder die aufrufende Seite – nur auf $page selbst (keine offene Weiterleitung) */
function gm_back(string $page, string $fallback): string {
    $ok = fn(string $s) => (bool)preg_match('/^' . preg_quote($page, '/') . '(\?[A-Za-z0-9_=&%.\-]*)?(#[A-Za-z0-9_-]*)?$/', $s);
    $b = (string)($_POST['back'] ?? '');
    if ($ok($b)) return $b;
    $r = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($r !== '' && same_origin_request()) {
        $p = parse_url($r);
        $s = basename((string)($p['path'] ?? '')) . (isset($p['query']) ? '?' . $p['query'] : '');
        if ($ok($s)) return $s;
    }
    return $fallback;
}
