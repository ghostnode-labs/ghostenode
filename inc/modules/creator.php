<?php
declare(strict_types=1);
/**
 * 9.3 „Creator“: Creator-Seiten (Portfolio, Aufträge, Warteliste, Shop-Links), Statistik und das Auftrags-Board.
 *
 *  • Wer Creator ist: Recht „creator.page“ (Rollen) – optional zusätzlich das Nexus-Tag „creator“ (8.4, inc/modules/nexuslic.php)
 *    am verbundenen VRChat-Konto oder alle angemeldeten Konten (Admin → 🎨 Creator). Gesperrte Konten (Moderation) nie.
 *  • Öffentliche Adresse: creator.php?u=<adresse> – dieselbe Adresse wie das Profil /u/<adresse> (user_prefs.slug, inc/modules/me.php).
 *  • Bilder: nur PNG/JPG/WebP/GIF, immer mit GD neu kodiert (entfernt Metadaten und versteckte Inhalte, GIF wird ein Standbild),
 *    nie SVG; liegen privat unter data/creator/ und werden über creator.php?img=… mit festem Bild-Typ ausgeliefert.
 *  • Shop-Links nur https, nie interne Adressen; Klicks laufen über creator.php?go=<id> (nur gespeicherte Ziele – keine offene Weiterleitung).
 *    Keine Zahlungen auf der Seite, GhostNode nimmt keine Provision.
 *  • Statistik ohne IP-Adressen: Tageszähler je Creator; doppelte Aufrufe am selben Tag werden über einen Hash mit täglich neuem,
 *    danach verworfenem Zufallsschlüssel erkannt (Konto bzw. Browser-Kennung + Adresse, nie gespeichert). Bots und eigene Aufrufe zählen nicht.
 *  • Auftrags-Board: Anfragen (Kategorie, Budget als Text, Beschreibung, Frist), Creator bieten an; nur Fragende, Anbietende und die
 *    Moderation sehen Angebote. Rate-Limits, Meldungen, Entfernen durch die Moderation (Recht „creator.moderate“), Sperre fürs Board.
 *  • Keine 18+-Inhalte: der Bereich ist ausdrücklich SFW, Meldungen „18+-Inhalt“ führen zum Ausblenden.
 */
require_once APP_ROOT . '/inc/core/common.php';
require_once APP_ROOT . '/inc/modules/me.php';

const CR_SCHEMA = '1';
/** feste Kategorien für Portfolio und Board – eigene Kategorien kommen je Creator dazu */
const CR_CATS = ['avatar' => '🧍 Avatar', 'world' => '🌍 Welt', 'art' => '🎨 Kunst', 'asset' => '📦 Asset', 'other' => '✨ Sonstiges'];
const CR_LINK_KINDS = ['booth' => ['🛍', 'Booth'], 'gumroad' => ['🛒', 'Gumroad'], 'kofi' => ['☕', 'Ko-fi'], 'patreon' => ['🎗', 'Patreon'], 'jinxxy' => ['🧩', 'Jinxxy'],
    'payhip' => ['💳', 'Payhip'], 'itch' => ['🎮', 'itch.io'], 'site' => ['🌐', 'Eigene Webseite'], 'other' => ['🔗', 'Shop']];
/** Hostnamen → Shop-Art (nur zur Vorauswahl „automatisch“) */
const CR_LINK_HOSTS = ['booth.pm' => 'booth', 'gumroad.com' => 'gumroad', 'ko-fi.com' => 'kofi', 'patreon.com' => 'patreon', 'jinxxy.com' => 'jinxxy', 'payhip.com' => 'payhip', 'itch.io' => 'itch'];
const CR_METRICS = ['view' => 'Seitenaufrufe', 'item' => 'Portfolio-Aufrufe', 'click' => 'Link-Klicks', 'join' => 'Wartelisten-Beitritte'];
const CR_REPORT_REASONS = ['spam' => 'Spam / Werbung', 'scam' => 'Betrug / Abzocke', 'nsfw' => '18+-Inhalt (hier nicht erlaubt)', 'abuse' => 'Beleidigung / Belästigung', 'copy' => 'Fremde Arbeit / Urheberrecht', 'other' => 'Sonstiges'];
const CR_REPORT_KINDS = ['request' => 'Auftrag', 'offer' => 'Angebot', 'item' => 'Portfolio-Bild', 'page' => 'Creator-Seite', 'review' => 'Bewertung'];   // 9.9: „review“ (creator99.php)
/** Einstellungen (Admin → 🎨 Creator) – Schlüssel => Standard */
const CR_DEFAULTS = [
    'on' => '1', 'portfolio' => '1', 'wait' => '1', 'links' => '1', 'stats' => '1', 'board' => '1',
    'who' => 'perm_tag',            // perm = nur Recht creator.page · perm_tag = + Nexus-Tag „creator“ · all = alle angemeldeten Konten
    'max_items' => '60', 'max_mb' => '8', 'uploads_day' => '30', 'max_links' => '10', 'wait_max' => '100', 'joins_day' => '20',
    'req_day' => '3', 'req_open' => '5', 'offers_day' => '20', 'reports_day' => '10', 'req_days' => '90',
];
const CR_LIMITS = ['max_items' => [1, 500], 'max_mb' => [1, 25], 'uploads_day' => [1, 500], 'max_links' => [1, 30], 'wait_max' => [1, 1000], 'joins_day' => [1, 200],
    'req_day' => [1, 50], 'req_open' => [1, 100], 'offers_day' => [1, 500], 'reports_day' => [1, 100], 'req_days' => [7, 365]];
const CR_IMG_FULL = 2000;
/** vom Creator entfernt → so lange (Sekunden) kein neuer Eintrag auf derselben Liste */
const CR_WAIT_BLOCK = 30 * 86400;
const CR_IMG_THUMB = 640;
/** höchstens 16 Megapixel: GD braucht ~5 Byte je Pixel – so bleibt ein Upload sicher unter 256 MB Speicher */
const CR_IMG_MAXPX = 16000000;
/** genug Arbeitsspeicher für GD? Hebt das Limit bei Bedarf an (bis 256 MB), sonst false statt eines fatalen Fehlers */
function cr_mem_ok(int $need): bool {
    $raw = trim((string)ini_get('memory_limit'));
    if ($raw === '' || $raw === '-1') return true;
    $mul = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($raw, -1))] ?? 1;
    $lim = (int)$raw * $mul;
    if ($lim <= 0) return true;
    $want = memory_get_usage() + $need;
    if ($want <= $lim) return true;
    if ($want > 268435456) return false;
    return @ini_set('memory_limit', (string)max($want, 134217728)) !== false;
}

class CrError extends RuntimeException {}

function cr_db(): PDO { return site_db(); }

function cr_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = cr_db();
    if (setting('creator_schema', '0') === CR_SCHEMA && in_array('creator_reports', db_tables($db), true)) return;
    // Migration 1 (9.3) – nur neue Tabellen, nichts Bestehendes wird verändert
    $db->exec("CREATE TABLE IF NOT EXISTS creator_pages (user_id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, headline TEXT NOT NULL DEFAULT '', about TEXT NOT NULL DEFAULT '',
        comm_status TEXT NOT NULL DEFAULT 'closed', comm_price TEXT NOT NULL DEFAULT '', comm_note TEXT NOT NULL DEFAULT '', slots_free INTEGER NOT NULL DEFAULT 0, slots_total INTEGER NOT NULL DEFAULT 0,
        wait_open INTEGER NOT NULL DEFAULT 0, cats TEXT NOT NULL DEFAULT '[]', hidden INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS creator_items (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, category TEXT NOT NULL DEFAULT 'other', title TEXT NOT NULL DEFAULT '',
        descr TEXT NOT NULL DEFAULT '', file TEXT NOT NULL, mime TEXT NOT NULL, w INTEGER NOT NULL DEFAULT 0, h INTEGER NOT NULL DEFAULT 0, size INTEGER NOT NULL DEFAULT 0,
        sort INTEGER NOT NULL DEFAULT 0, hidden INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_creator_items_user ON creator_items (user_id, sort)');
    $db->exec("CREATE TABLE IF NOT EXISTS creator_links (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT 'other', label TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL, sort INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_creator_links_user ON creator_links (user_id, sort)');
    $db->exec("CREATE TABLE IF NOT EXISTS creator_wait (id INTEGER PRIMARY KEY AUTOINCREMENT, creator_id INTEGER NOT NULL, user_id INTEGER NOT NULL, note TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'waiting', joined INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, UNIQUE (creator_id, user_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_creator_wait_user ON creator_wait (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS creator_stats (creator_id INTEGER NOT NULL, day TEXT NOT NULL, metric TEXT NOT NULL, ref INTEGER NOT NULL DEFAULT 0, n INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (creator_id, day, metric, ref))");
    $db->exec("CREATE TABLE IF NOT EXISTS creator_seen (h TEXT PRIMARY KEY, day TEXT NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS creator_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, category TEXT NOT NULL DEFAULT 'other', title TEXT NOT NULL,
        budget TEXT NOT NULL DEFAULT '', descr TEXT NOT NULL DEFAULT '', deadline TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL DEFAULT 0,
        updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_creator_requests_status ON creator_requests (status, created)');
    $db->exec("CREATE TABLE IF NOT EXISTS creator_offers (id INTEGER PRIMARY KEY AUTOINCREMENT, request_id INTEGER NOT NULL, user_id INTEGER NOT NULL, message TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'visible', created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, UNIQUE (request_id, user_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS creator_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, ref INTEGER NOT NULL, reporter INTEGER NOT NULL, reason TEXT NOT NULL DEFAULT 'other',
        detail TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL DEFAULT 0, handled_by TEXT NOT NULL DEFAULT '', handled_at INTEGER NOT NULL DEFAULT 0,
        UNIQUE (kind, ref, reporter))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_creator_reports_status ON creator_reports (status, created)');
    set_setting('creator_schema', CR_SCHEMA);
}

// ---------------------------------------------------------------- Einstellungen

function cr_cfg(string $k): string { return isset(CR_DEFAULTS[$k]) ? setting('creator_' . $k, CR_DEFAULTS[$k]) : ''; }
function cr_int(string $k): int { [$lo, $hi] = CR_LIMITS[$k] ?? [0, PHP_INT_MAX]; return max($lo, min($hi, (int)cr_cfg($k))); }
/** Bereich an? „on“ schaltet alles ab; Teilbereiche zusätzlich einzeln */
function cr_on(string $feature = 'on'): bool { return cr_cfg('on') === '1' && ($feature === 'on' || cr_cfg($feature) === '1'); }
function cr_settings_save(array $in): void {
    $GLOBALS['__cr_is'] = [];
    foreach (['on', 'portfolio', 'wait', 'links', 'stats', 'board'] as $k) set_setting('creator_' . $k, !empty($in[$k]) ? '1' : '0');
    set_setting('creator_who', in_array((string)($in['who'] ?? ''), ['perm', 'perm_tag', 'all'], true) ? (string)$in['who'] : 'perm_tag');
    foreach (CR_LIMITS as $k => [$lo, $hi]) if (isset($in[$k])) set_setting('creator_' . $k, (string)max($lo, min($hi, (int)$in[$k])));
}

/** Text säubern: Steuerzeichen weg (Zeilenumbrüche nur, wenn erlaubt), gekürzt */
function cr_text($s, int $max, bool $multiline = false): string {
    $s = str_replace("\r", '', (string)$s);
    $s = (string)preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u' : '/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', $multiline ? '' : ' ', $s);
    $s = $multiline ? (string)preg_replace("/\n{3,}/", "\n\n", $s) : (string)preg_replace('/ {2,}/', ' ', $s);
    return mb_substr(trim($s), 0, $max);
}

// ---------------------------------------------------------------- Wer ist Creator?

function cr_banned(int $uid): bool { return $uid > 0 && user_pref($uid, 'creator_ban') === '1'; }
function cr_ban_set(int $uid, bool $on): void { unset($GLOBALS['__cr_is'][$uid]); if ($on) user_pref_set($uid, 'creator_ban', '1'); else user_pref_delete($uid, 'creator_ban'); }

/** Trägt das verbundene VRChat-Konto das Nexus-Tag „creator“ (8.4)? */
function cr_has_tag(int $uid): bool {
    try {
        $v = me_vrc($uid);
        if (!$v) return false;
        require_once APP_ROOT . '/inc/modules/nexuslic.php';
        return in_array('creator', nl_tags_for($v['id']), true);
    } catch (Throwable $e) { return false; }
}
/** Darf dieses Konto eine Creator-Seite haben? ($u = user_load()/current_user()) */
function cr_is_creator(?array $u): bool {
    if (!$u || empty($u['active']) || !cr_on()) return false;
    $uid = (int)$u['id'];
    if (cr_banned($uid)) return false;
    if (in_array('creator.page', (array)($u['permissions'] ?? []), true)) return true;
    $who = cr_cfg('who');
    if ($who === 'all') return true;
    return $who === 'perm_tag' && cr_has_tag($uid);
}
/** je Aufruf zwischengespeichert (Verzeichnis prüft viele Konten); Sperren und Einstellungen leeren den Speicher */
function cr_uid_is_creator(int $uid): bool { return $GLOBALS['__cr_is'][$uid] ??= cr_is_creator(user_load($uid)); }
function cr_is_mod(?array $u): bool { return $u && in_array('creator.moderate', (array)($u['permissions'] ?? []), true); }

// ---------------------------------------------------------------- Formular-Schlüssel (zusätzlich zur Herkunftsprüfung in guard_post)

function cr_csrf(): string {
    auth_session();
    if (empty($_SESSION['cr_csrf']) || !is_string($_SESSION['cr_csrf'])) $_SESSION['cr_csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['cr_csrf'];
}
function cr_csrf_field(): string { return '<input type="hidden" name="cr_t" value="' . e(cr_csrf()) . '">'; }
function cr_csrf_ok(string $t): bool { return session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['cr_csrf']) && is_string($_SESSION['cr_csrf']) && hash_equals($_SESSION['cr_csrf'], $t); }

// ---------------------------------------------------------------- Creator-Seite

function cr_page_defaults(int $uid): array {
    return ['user_id' => $uid, 'enabled' => 0, 'headline' => '', 'about' => '', 'comm_status' => 'closed', 'comm_price' => '', 'comm_note' => '', 'slots_free' => 0, 'slots_total' => 0,
        'wait_open' => 0, 'cats' => '[]', 'hidden' => 0, 'created' => 0, 'updated' => 0];
}
function cr_page(int $uid): array {
    cr_schema();
    $st = cr_db()->prepare('SELECT * FROM creator_pages WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: cr_page_defaults($uid);
    foreach (['enabled', 'slots_free', 'slots_total', 'wait_open', 'hidden', 'created', 'updated'] as $k) $r[$k] = (int)$r[$k];
    $r['custom'] = array_values(array_filter(array_map('strval', (array)(json_decode((string)$r['cats'], true) ?: []))));
    return $r;
}
/** eigene Kategorien: höchstens 8, je 2–24 Zeichen, keine Dopplung mit den festen */
function cr_clean_cats($raw): array {
    $out = [];
    foreach (is_array($raw) ? $raw : preg_split('/[,\n]+/', (string)$raw) as $c) {
        $c = cr_text($c, 24);
        if (mb_strlen($c) < 2 || isset(CR_CATS[mb_strtolower($c)]) || in_array(mb_strtolower($c), array_map('mb_strtolower', $out), true)) continue;
        foreach (CR_CATS as $l) if (mb_strtolower(trim(preg_replace('/^\S+\s/u', '', $l))) === mb_strtolower($c)) continue 2;
        $out[] = $c;
        if (count($out) >= 8) break;
    }
    return $out;
}
/** alle Kategorien eines Creators: Schlüssel => Anzeige (eigene mit Präfix „x:“) */
function cr_cats(array $page): array {
    $all = CR_CATS;
    foreach ($page['custom'] as $c) $all['x:' . $c] = '🏷 ' . $c;
    return $all;
}
function cr_page_save(int $uid, array $in): array {
    cr_schema();
    $cur = cr_page($uid);
    $custom = cr_clean_cats($in['cats'] ?? $cur['custom']);
    $vals = [
        !empty($in['enabled']) ? 1 : 0, cr_text($in['headline'] ?? '', 120), cr_text($in['about'] ?? '', 3000, true),
        ($in['comm_status'] ?? '') === 'open' ? 'open' : 'closed', cr_text($in['comm_price'] ?? '', 80), cr_text($in['comm_note'] ?? '', 300),
        max(0, min(99, (int)($in['slots_free'] ?? 0))), max(0, min(99, (int)($in['slots_total'] ?? 0))), !empty($in['wait_open']) ? 1 : 0,
        json_encode($custom, JSON_UNESCAPED_UNICODE), time(),
    ];
    if ($vals[7] > 0 && $vals[6] > $vals[7]) $vals[6] = $vals[7];
    $db = cr_db();
    if ($cur['created']) {
        $db->prepare('UPDATE creator_pages SET enabled = ?, headline = ?, about = ?, comm_status = ?, comm_price = ?, comm_note = ?, slots_free = ?, slots_total = ?, wait_open = ?, cats = ?, updated = ? WHERE user_id = ?')
           ->execute(array_merge($vals, [$uid]));
    } else {
        $db->prepare('INSERT INTO creator_pages (enabled, headline, about, comm_status, comm_price, comm_note, slots_free, slots_total, wait_open, cats, updated, user_id, created) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute(array_merge($vals, [$uid, time()]));
    }
    // entfernte eigene Kategorie → Bilder landen unter „Sonstiges“
    $keep = array_map(fn($c) => 'x:' . $c, $custom);
    $st = $db->prepare("SELECT id, category FROM creator_items WHERE user_id = ? AND category LIKE 'x:%'");
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!in_array($r['category'], $keep, true)) $db->prepare("UPDATE creator_items SET category = 'other' WHERE id = ?")->execute([(int)$r['id']]);
    return cr_page($uid);
}
/** Adresse setzen (gleiche Regeln und derselbe Platz wie beim öffentlichen Profil; macht das Profil selbst NICHT öffentlich) */
function cr_slug_set(int $uid, string $slug): string {
    $slug = strtolower(trim($slug));
    if (!preg_match(ME_SLUG_RE, $slug)) throw new CrError('Adresse: 3–24 Zeichen, nur a–z, 0–9, - und _.');
    if (in_array($slug, ME_SLUG_RESERVED, true) && !roles_is_owner(user_load($uid) ?: [])) throw new CrError('Diese Adresse ist reserviert.');
    $st = site_db()->prepare('SELECT user_id FROM user_prefs WHERE slug = ? AND user_id <> ?');
    $st->execute([$slug, $uid]);
    if ($st->fetch()) throw new CrError('Diese Adresse ist schon vergeben.');
    $p = me_get($uid);
    me_put($uid, $p['d'], $slug);
    return $slug;
}
function cr_slug(int $uid): string { $s = (string)me_get($uid)['slug']; return preg_match(ME_SLUG_RE, $s) ? $s : ''; }
function cr_url(string $slug): string { return 'creator.php?u=' . rawurlencode($slug); }
/** kurze öffentliche Adresse zum Teilen – wie das Profil /u/<adresse> (Rewrite in .htaccess) */
function cr_share_url(string $slug): string { return me_site() . '/c/' . rawurlencode($slug); }

/** Ist die Seite gerade öffentlich? (eingeschaltet, nicht ausgeblendet, Konto aktiv und weiterhin Creator, Adresse vorhanden) */
function cr_live(array $page): bool { return cr_on() && $page['enabled'] === 1 && $page['hidden'] === 0 && $page['created'] > 0 && cr_uid_is_creator((int)$page['user_id']) && cr_slug((int)$page['user_id']) !== ''; }

/** Öffentliche Seite zu einer Adresse – null, wenn es sie nicht gibt; Besitzer und Moderation sehen auch nicht veröffentlichte Seiten */
function cr_public(string $slug, ?array $viewer): ?array {
    me_schema(); cr_schema();
    $slug = strtolower($slug);
    if (!preg_match(ME_SLUG_RE, $slug)) return null;
    $st = site_db()->prepare('SELECT p.user_id, u.display_name, u.username, u.active FROM user_prefs p JOIN users u ON u.id = p.user_id WHERE p.slug = ?');
    $st->execute([$slug]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || !(int)$r['active']) return null;
    $uid = (int)$r['user_id'];
    $page = cr_page($uid);
    $own = $viewer && (int)$viewer['id'] === $uid;
    $live = cr_live($page);
    if (!$live && !$own && !cr_is_mod($viewer)) return null;
    return ['uid' => $uid, 'slug' => $slug, 'name' => (string)($r['display_name'] ?: $r['username']), 'page' => $page, 'live' => $live, 'own' => $own];
}

/** Verzeichnis: alle öffentlichen Creator-Seiten (neueste Änderung zuerst) */
function cr_directory(int $limit = 200): array {
    me_schema(); cr_schema();
    $rows = site_db()->query('SELECT c.user_id, c.headline, c.comm_status, c.wait_open, c.slots_free, c.slots_total, c.updated, p.slug, u.display_name, u.username FROM creator_pages c
        JOIN users u ON u.id = c.user_id JOIN user_prefs p ON p.user_id = c.user_id WHERE c.enabled = 1 AND c.hidden = 0 AND u.active = 1 ORDER BY c.updated DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        if (!preg_match(ME_SLUG_RE, (string)$r['slug']) || !cr_uid_is_creator((int)$r['user_id'])) continue;
        $c = cr_db()->prepare('SELECT id FROM creator_items WHERE user_id = ? AND hidden = 0 ORDER BY sort, id LIMIT 1');
        $c->execute([(int)$r['user_id']]);
        $out[] = $r + ['name' => (string)($r['display_name'] ?: $r['username']), 'cover' => (int)$c->fetchColumn()];
    }
    return $out;
}

// ---------------------------------------------------------------- Portfolio

function cr_img_dir(): string {
    $d = DATA_DIR . '/creator';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
    return $d;
}
function cr_items(int $uid, string $cat = '', bool $all = false): array {
    cr_schema();
    $sql = 'SELECT * FROM creator_items WHERE user_id = ?' . ($all ? '' : ' AND hidden = 0');
    $a = [$uid];
    if ($cat !== '') { $sql .= ' AND category = ?'; $a[] = $cat; }
    $st = cr_db()->prepare($sql . ' ORDER BY sort, id');
    $st->execute($a);
    return array_map(fn($r) => array_merge($r, ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'w' => (int)$r['w'], 'h' => (int)$r['h'], 'hidden' => (int)$r['hidden'], 'sort' => (int)$r['sort']]), $st->fetchAll(PDO::FETCH_ASSOC));
}
function cr_item(int $id): ?array {
    cr_schema();
    $st = cr_db()->prepare('SELECT * FROM creator_items WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? array_merge($r, ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'hidden' => (int)$r['hidden'], 'sort' => (int)$r['sort']]) : null;
}
/** GD-Bild auf höchstens $max Pixel verkleinern und neu kodieren (WebP, sonst PNG) → [Bytes, Mime, Breite, Höhe] */
function cr_img_encode($im, int $w, int $h, int $max): array {
    if ($w > $max || $h > $max) {
        $f = $max / max($w, $h);
        $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
    } else { $nw = $w; $nh = $h; }
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start();
    $ok = function_exists('imagewebp') ? @imagewebp($dst, null, 85) : false;
    $mime = 'image/webp';
    if (!$ok) { ob_clean(); imagepng($dst, null, 6); $mime = 'image/png'; }
    $data = (string)ob_get_clean();
    imagedestroy($dst);
    if ($data === '') throw new CrError('Bild konnte nicht gespeichert werden.');
    return [$data, $mime, $nw, $nh];
}
/** Hochgeladenes Bild prüfen, IMMER neu kodieren (Groß- + Vorschaubild) und als Portfolio-Eintrag speichern */
function cr_item_add(int $uid, array $file, array $meta = [], bool $trusted_tmp = false): array {
    cr_schema();
    if (!cr_on('portfolio')) throw new CrError('Das Portfolio ist gerade ausgeschaltet.');
    $max = cr_int('max_mb') * 1048576;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new CrError(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE ? 'Datei zu groß.' : 'Upload fehlgeschlagen.');
    $tmp = (string)($file['tmp_name'] ?? '');
    // $trusted_tmp nur aus Tests/CLI – Formulareingaben können das nie setzen
    if (!($trusted_tmp && PHP_SAPI === 'cli') && !is_uploaded_file($tmp)) throw new CrError('Upload fehlgeschlagen.');
    $size = (int)@filesize($tmp);
    if ($size <= 0 || $size > $max) throw new CrError('Datei zu groß (max. ' . cr_int('max_mb') . ' MB).');
    $info = @getimagesize($tmp);
    $types = [IMAGETYPE_PNG => 1, IMAGETYPE_JPEG => 1, IMAGETYPE_GIF => 1, IMAGETYPE_WEBP => 1];
    if (!$info || !isset($types[$info[2]])) throw new CrError('Nur PNG, JPG, WebP oder GIF (kein SVG).');
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 16 || $h < 16 || $w > 8000 || $h > 8000 || $w * $h > CR_IMG_MAXPX) throw new CrError('Ungültige Bildgröße (16–8000 Pixel, höchstens ' . (int)(CR_IMG_MAXPX / 1000000) . ' Megapixel).');
    if (!function_exists('imagecreatefromstring')) throw new CrError('Bild-Upload braucht die PHP-Erweiterung GD.');
    if (!cr_mem_ok($w * $h * 5 + CR_IMG_FULL * CR_IMG_FULL * 5 + 32 * 1048576)) throw new CrError('Bild ist zu groß zum Verarbeiten – bitte kleiner speichern.');
    $n = cr_db()->prepare('SELECT COUNT(*) FROM creator_items WHERE user_id = ?'); $n->execute([$uid]);
    if ((int)$n->fetchColumn() >= cr_int('max_items')) throw new CrError('Dein Portfolio ist voll (' . cr_int('max_items') . ' Bilder) – lösche alte Bilder.');
    $n = cr_db()->prepare('SELECT COUNT(*) FROM creator_items WHERE user_id = ? AND created > ?'); $n->execute([$uid, time() - 86400]);
    if ((int)$n->fetchColumn() >= cr_int('uploads_day')) throw new CrError('Heute schon genug hochgeladen – bitte morgen weiter.');
    $im = @imagecreatefromstring((string)file_get_contents($tmp));
    if (!$im) throw new CrError('Bild ist beschädigt.');
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    [$full, $mime, $fw, $fh] = cr_img_encode($im, $w, $h, CR_IMG_FULL);
    [$thumb] = cr_img_encode($im, $w, $h, CR_IMG_THUMB);
    imagedestroy($im);
    $id = bin2hex(random_bytes(12));
    $dir = cr_img_dir();
    if (file_put_contents($dir . '/' . $id . '.f', $full) === false || file_put_contents($dir . '/' . $id . '.t', $thumb) === false) throw new CrError('Bild konnte nicht gespeichert werden.');
    $page = cr_page($uid);
    $cat = (string)($meta['category'] ?? 'other');
    if (!isset(cr_cats($page)[$cat])) $cat = 'other';
    $sort = (int)cr_db()->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM creator_items WHERE user_id = ' . $uid)->fetchColumn();
    cr_db()->prepare('INSERT INTO creator_items (user_id, category, title, descr, file, mime, w, h, size, sort, hidden, created) VALUES (?,?,?,?,?,?,?,?,?,?,0,?)')
        ->execute([$uid, $cat, cr_text($meta['title'] ?? '', 100), cr_text($meta['descr'] ?? '', 500, true), $id, $mime, $fw, $fh, strlen($full) + strlen($thumb), $sort, time()]);
    return cr_item((int)cr_db()->lastInsertId());
}
function cr_own_item(int $uid, int $id): array {
    $it = cr_item($id);
    if (!$it || $it['user_id'] !== $uid) throw new CrError('Bild nicht gefunden.');
    return $it;
}
function cr_item_update(int $uid, int $id, array $in): void {
    $it = cr_own_item($uid, $id);
    $cat = (string)($in['category'] ?? $it['category']);
    if (!isset(cr_cats(cr_page($uid))[$cat])) $cat = 'other';
    cr_db()->prepare('UPDATE creator_items SET title = ?, descr = ?, category = ? WHERE id = ?')->execute([cr_text($in['title'] ?? '', 100), cr_text($in['descr'] ?? '', 500, true), $cat, $it['id']]);
}
/** Reihenfolge: einen Platz nach oben (-1) oder unten (+1) */
function cr_item_move(int $uid, int $id, int $dir): void {
    cr_own_item($uid, $id);
    $list = cr_items($uid, '', true);
    $ids = array_column($list, 'id');
    $i = array_search($id, $ids, true);
    $j = $i + ($dir < 0 ? -1 : 1);
    if ($i === false || $j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $st = cr_db()->prepare('UPDATE creator_items SET sort = ? WHERE id = ?');
    foreach ($ids as $k => $x) $st->execute([$k + 1, $x]);
}
function cr_item_delete(int $uid, int $id): void {
    $it = cr_own_item($uid, $id);
    cr_item_unlink($it);
}
function cr_item_unlink(array $it): void {
    if (preg_match('/^[0-9a-f]{24}$/', (string)$it['file'])) { @unlink(cr_img_dir() . '/' . $it['file'] . '.f'); @unlink(cr_img_dir() . '/' . $it['file'] . '.t'); }
    cr_db()->prepare('DELETE FROM creator_items WHERE id = ?')->execute([(int)$it['id']]);
    cr_db()->prepare("DELETE FROM creator_stats WHERE metric = 'item' AND ref = ?")->execute([(int)$it['id']]);
}
/** Darf $viewer dieses Bild sehen? (öffentliche, nicht ausgeblendete Seite – oder eigene Bilder / Moderation) */
function cr_item_visible(array $it, ?array $viewer): bool {
    if ($viewer && ((int)$viewer['id'] === $it['user_id'] || cr_is_mod($viewer))) return true;
    return $it['hidden'] === 0 && cr_on('portfolio') && cr_live(cr_page($it['user_id']));
}

// ---------------------------------------------------------------- Shop-Links

/** nur https, gültiger öffentlicher Hostname (keine IP, kein localhost/intern), keine Zugangsdaten in der Adresse */
function cr_link_ok(string $url): bool {
    if (strlen($url) > 300 || !preg_match('#^https://[^\s<>"\'\\\\]+$#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
    $p = parse_url($url);
    $host = strtolower((string)($p['host'] ?? ''));
    if ($host === '' || isset($p['user']) || isset($p['pass']) || isset($p['port']) && !in_array((int)$p['port'], [443], true)) return false;
    if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) || !preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) return false;
    if (preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|test|invalid|example|onion)$/', $host)) return false;
    return true;
}
function cr_link_kind(string $url, string $kind): string {
    if (isset(CR_LINK_KINDS[$kind])) return $kind;
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    foreach (CR_LINK_HOSTS as $h => $k) if ($host === $h || str_ends_with($host, '.' . $h)) return $k;
    return 'site';
}
function cr_links(int $uid): array {
    cr_schema();
    $st = cr_db()->prepare('SELECT * FROM creator_links WHERE user_id = ? ORDER BY sort, id');
    $st->execute([$uid]);
    return array_map(fn($r) => array_merge($r, ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id']]), $st->fetchAll(PDO::FETCH_ASSOC));
}
function cr_link(int $id): ?array {
    cr_schema();
    $st = cr_db()->prepare('SELECT * FROM creator_links WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? array_merge($r, ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id']]) : null;
}
function cr_link_add(int $uid, array $in): array {
    if (!cr_on('links')) throw new CrError('Shop-Links sind gerade ausgeschaltet.');
    $url = trim((string)($in['url'] ?? ''));
    if (!cr_link_ok($url)) throw new CrError('Bitte eine öffentliche https-Adresse angeben (z. B. https://deinname.booth.pm).');
    if (count(cr_links($uid)) >= cr_int('max_links')) throw new CrError('Höchstens ' . cr_int('max_links') . ' Links.');
    $kind = cr_link_kind($url, (string)($in['kind'] ?? ''));
    $sort = (int)cr_db()->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM creator_links WHERE user_id = ' . $uid)->fetchColumn();
    cr_db()->prepare('INSERT INTO creator_links (user_id, kind, label, url, sort, created) VALUES (?,?,?,?,?,?)')->execute([$uid, $kind, cr_text($in['label'] ?? '', 60), $url, $sort, time()]);
    return cr_link((int)cr_db()->lastInsertId());
}
function cr_link_delete(int $uid, int $id): void {
    $l = cr_link($id);
    if (!$l || $l['user_id'] !== $uid) throw new CrError('Link nicht gefunden.');
    cr_db()->prepare('DELETE FROM creator_links WHERE id = ?')->execute([$id]);
    cr_db()->prepare("DELETE FROM creator_stats WHERE metric = 'click' AND ref = ?")->execute([$id]);
}
function cr_link_move(int $uid, int $id, int $dir): void {
    $ids = array_column(cr_links($uid), 'id');
    $i = array_search($id, $ids, true);
    $j = $i === false ? -1 : $i + ($dir < 0 ? -1 : 1);
    if ($i === false || $j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $st = cr_db()->prepare('UPDATE creator_links SET sort = ? WHERE id = ?');
    foreach ($ids as $k => $x) $st->execute([$k + 1, $x]);
}

// ---------------------------------------------------------------- Warteliste

function cr_wait_row(int $creator, int $uid): ?array {
    cr_schema();
    $st = cr_db()->prepare('SELECT * FROM creator_wait WHERE creator_id = ? AND user_id = ?');
    $st->execute([$creator, $uid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Platz auf der Warteliste (1 = als Nächstes) – 0 = nicht auf der Liste */
function cr_wait_position(int $creator, int $uid): int {
    $r = cr_wait_row($creator, $uid);
    if (!$r || $r['status'] !== 'waiting') return 0;
    $st = cr_db()->prepare("SELECT COUNT(*) FROM creator_wait WHERE creator_id = ? AND status = 'waiting' AND (joined < ? OR (joined = ? AND id < ?))");
    $st->execute([$creator, (int)$r['joined'], (int)$r['joined'], (int)$r['id']]);
    return (int)$st->fetchColumn() + 1;
}
function cr_wait_join(int $creator, array $user, string $note): int {
    cr_schema();
    $uid = (int)$user['id'];
    if (!cr_on('wait')) throw new CrError('Wartelisten sind gerade ausgeschaltet.');
    if ($uid === $creator) throw new CrError('Auf die eigene Warteliste geht nicht.');
    if (cr_banned($uid)) throw new CrError('Dein Konto ist für den Creator-Bereich gesperrt.');
    $page = cr_page($creator);
    if (!cr_live($page) || !$page['wait_open']) throw new CrError('Diese Warteliste ist gerade geschlossen.');
    $cur = cr_wait_row($creator, $uid);
    if ($cur && $cur['status'] === 'waiting') return cr_wait_position($creator, $uid);
    if ($cur && $cur['status'] === 'removed' && (int)$cur['updated'] > time() - CR_WAIT_BLOCK) throw new CrError('Der Creator hat dich von dieser Warteliste genommen – Eintragen geht erst später wieder.');
    $n = cr_db()->prepare("SELECT COUNT(*) FROM creator_wait WHERE creator_id = ? AND status = 'waiting'"); $n->execute([$creator]);
    if ((int)$n->fetchColumn() >= cr_int('wait_max')) throw new CrError('Die Warteliste ist voll.');
    $n = cr_db()->prepare('SELECT COUNT(*) FROM creator_wait WHERE user_id = ? AND joined > ?'); $n->execute([$uid, time() - 86400]);
    if ((int)$n->fetchColumn() >= cr_int('joins_day')) throw new CrError('Heute schon genug Wartelisten – bitte morgen wieder.');
    $note = cr_text($note, 300, true);
    // wieder eintragen = hinten anstellen (neue Zeile → neue, höhere ID auch bei gleicher Sekunde)
    if ($cur) cr_db()->prepare('DELETE FROM creator_wait WHERE id = ?')->execute([(int)$cur['id']]);
    cr_db()->prepare("INSERT INTO creator_wait (creator_id, user_id, note, status, joined, updated) VALUES (?, ?, ?, 'waiting', ?, ?)")->execute([$creator, $uid, $note, time(), time()]);
    cr_stat_hit($creator, 'join', 0, $user);
    return cr_wait_position($creator, $uid);
}
function cr_wait_leave(int $creator, int $uid): void {
    cr_db()->prepare("UPDATE creator_wait SET status = 'left', updated = ? WHERE creator_id = ? AND user_id = ? AND status = 'waiting'")->execute([time(), $creator, $uid]);
}
/** Liste für den Creator (wartend zuerst in Reihenfolge, dann erledigt) */
function cr_wait_list(int $creator, bool $done = false): array {
    cr_schema();
    $st = cr_db()->prepare('SELECT w.*, u.display_name, u.username, p.slug FROM creator_wait w JOIN users u ON u.id = w.user_id LEFT JOIN user_prefs p ON p.user_id = w.user_id AND p.public = 1
        WHERE w.creator_id = ? AND w.status ' . ($done ? "= 'done'" : "= 'waiting'") . ' ORDER BY ' . ($done ? 'w.updated DESC LIMIT 50' : 'w.joined, w.id'));
    $st->execute([$creator]);
    return array_map(fn($r) => array_merge($r, ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'name' => (string)($r['display_name'] ?: $r['username'])]), $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Creator: Eintrag als erledigt markieren oder entfernen */
function cr_wait_mark(int $creator, int $id, string $status): void {
    if (!in_array($status, ['done', 'removed'], true)) throw new CrError('Unbekannte Aktion.');
    $st = cr_db()->prepare("UPDATE creator_wait SET status = ?, updated = ? WHERE id = ? AND creator_id = ? AND status = 'waiting'");
    $st->execute([$status, time(), $id, $creator]);
    if (!$st->rowCount()) throw new CrError('Eintrag nicht gefunden.');
}
/** Wartelisten, auf denen ein Konto steht (für „Meine Wartelisten“) */
function cr_my_waits(int $uid): array {
    cr_schema();
    $st = cr_db()->prepare("SELECT w.creator_id, w.joined, p.slug, u.display_name, u.username FROM creator_wait w JOIN users u ON u.id = w.creator_id JOIN user_prefs p ON p.user_id = w.creator_id
        WHERE w.user_id = ? AND w.status = 'waiting' ORDER BY w.joined");
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = $r + ['name' => (string)($r['display_name'] ?: $r['username']), 'pos' => cr_wait_position((int)$r['creator_id'], $uid)];
    return $out;
}

// ---------------------------------------------------------------- Statistik (ohne IP-Adressen)

/** Bots, Vorschau-Abrufer, Vorab-Laden und Skripte zählen nicht */
function cr_is_bot(string $ua): bool {
    if (trim($ua) === '' || strlen($ua) < 12) return true;
    if (preg_match('/bot\b|bot\/|crawl|spider|slurp|scrap|preview|headless|lighthouse|pagespeed|facebookexternalhit|embedly|discordbot|whatsapp|telegram|curl|wget|python|httpclient|java\/|go-http|okhttp|axios|node-fetch|libwww|monitor|uptime|feedfetcher|validator|phantomjs|puppeteer|playwright|selenium/i', $ua)) return true;
    $purpose = strtolower((string)($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? $_SERVER['HTTP_X_MOZ'] ?? ''));
    return str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender');
}
/** Tagesschlüssel: jeden Tag neu, der alte (und alle Merk-Hashes) wird verworfen → nichts lässt sich später einer Person zuordnen */
function cr_day_salt(string $day): string {
    if (setting('creator_salt_day', '') !== $day || strlen(setting('creator_salt', '')) < 32) {
        set_setting('creator_salt', bin2hex(random_bytes(32)));
        set_setting('creator_salt_day', $day);
        cr_db()->prepare('DELETE FROM creator_seen WHERE day <> ?')->execute([$day]);
        cr_db()->prepare('DELETE FROM creator_stats WHERE day < ?')->execute([date('Y-m-d', strtotime($day . ' -400 days'))]);   // älter als ~13 Monate weg
    }
    return setting('creator_salt', '');
}
/**
 * Zähler erhöhen – höchstens einmal je Tag, Person (Konto oder Browser-Kennung) und Ziel. Eigene Aufrufe, Bots, ausgeschaltete Statistik: nichts.
 * Gespeichert wird nur der Tageszähler und ein Hash mit Tagesschlüssel (kein Klartext, keine IP).
 */
function cr_stat_hit(int $creator, string $metric, int $ref = 0, ?array $viewer = null): bool {
    if (!isset(CR_METRICS[$metric]) || $creator <= 0 || !cr_on('stats')) return false;
    if ($viewer && (int)$viewer['id'] === $creator) return false;
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($metric !== 'join' && cr_is_bot($ua)) return false;
    cr_schema();
    $day = date('Y-m-d');
    $who = $viewer ? 'u:' . (int)$viewer['id'] : 'g:' . client_ip() . '|' . mb_substr($ua, 0, 300) . '|' . (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
    $h = substr(hash_hmac('sha256', $day . '|' . $who . '|' . $creator . '|' . $metric . '|' . $ref, cr_day_salt($day)), 0, 40);
    $ins = cr_db()->prepare('INSERT OR IGNORE INTO creator_seen (h, day) VALUES (?, ?)');
    $ins->execute([$h, $day]);
    if ($ins->rowCount() < 1) return false;
    cr_db()->prepare('INSERT INTO creator_stats (creator_id, day, metric, ref, n) VALUES (?, ?, ?, ?, 1) ON CONFLICT(creator_id, day, metric, ref) DO UPDATE SET n = n + 1')
        ->execute([$creator, $day, $metric, $ref]);
    return true;
}
/** letzte $days Tage: je Kennzahl Tagesreihe + Summe, dazu die meistgesehenen Bilder und Links */
function cr_stats(int $creator, int $days = 30): array {
    cr_schema();
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $series = [];
    for ($i = $days - 1; $i >= 0; $i--) $series[date('Y-m-d', strtotime('-' . $i . ' days'))] = 0;
    $out = [];
    foreach (array_keys(CR_METRICS) as $m) $out[$m] = ['days' => $series, 'sum' => 0];
    $st = cr_db()->prepare('SELECT day, metric, SUM(n) AS n FROM creator_stats WHERE creator_id = ? AND day >= ? GROUP BY day, metric');
    $st->execute([$creator, $from]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($out[$r['metric']]['days'][$r['day']])) { $out[$r['metric']]['days'][$r['day']] = (int)$r['n']; $out[$r['metric']]['sum'] += (int)$r['n']; }
    $top = cr_db()->prepare('SELECT metric, ref, SUM(n) AS n FROM creator_stats WHERE creator_id = ? AND day >= ? AND metric IN (\'item\', \'click\') GROUP BY metric, ref ORDER BY n DESC');
    $top->execute([$creator, $from]);
    $out['top'] = ['item' => [], 'click' => []];
    foreach ($top->fetchAll(PDO::FETCH_ASSOC) as $r) if (count($out['top'][$r['metric']]) < 10) $out['top'][$r['metric']][(int)$r['ref']] = (int)$r['n'];
    return $out;
}
/**
 * Barrierearmes Säulendiagramm: Säulen als inline SVG (Titel + Beschreibung für Screenreader, jede Säule mit Tooltip),
 * Achsenbeschriftung als normaler Text daneben (bleibt auf dem Handy ≥ 12 px lesbar und wird nicht verzerrt); Werte zusätzlich als Tabelle.
 */
function cr_chart_svg(array $days, string $label): string {
    $vals = array_map('intval', array_values($days)); $keys = array_keys($days);
    $n = count($vals);
    if (!$n) return '';
    $max = max(1, ...$vals);
    $W = 600; $H = 160; $bw = $W / $n;
    $id = 'crc' . substr(md5($label . implode(',', $vals)), 0, 6);
    $sum = array_sum($vals);
    $peak = $sum ? $keys[array_search(max($vals), $vals, true)] : '';
    $desc = $label . ': ' . $sum . ' in ' . $n . ' Tagen' . ($peak !== '' ? ', höchster Wert ' . max($vals) . ' am ' . date('d.m.', strtotime($peak)) : '') . '.';
    $s = '<figure class="cr-fig"><div class="cr-plot"><div class="cr-y" aria-hidden="true"><span>' . $max . '</span><span>0</span></div>'
        . '<svg class="cr-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-labelledby="' . $id . 't ' . $id . 'd" preserveAspectRatio="none" focusable="false">'
        . '<title id="' . $id . 't">' . e($label) . '</title><desc id="' . $id . 'd">' . e($desc) . '</desc>'
        . '<line x1="0" y1="' . ($H - .5) . '" x2="' . $W . '" y2="' . ($H - .5) . '" class="cr-axis" vector-effect="non-scaling-stroke"/>';
    foreach ($vals as $i => $v) {
        $bh = $v ? max(2, round($v / $max * ($H - 6))) : 0;
        $s .= '<rect x="' . round($i * $bw + $bw * .12, 2) . '" y="' . ($H - $bh) . '" width="' . round($bw * .76, 2) . '" height="' . $bh . '" class="cr-bar"><title>' . e(date('d.m.', strtotime($keys[$i]))) . ': ' . $v . '</title></rect>';
    }
    $s .= '</svg></div><div class="cr-x" aria-hidden="true">';
    // fünf gleichmäßig verteilte Daten (erstes, letztes, dazwischen) – überlappen nie
    $marks = array_unique(array_map(fn($k) => (int)round($k * ($n - 1) / 4), range(0, 4)));
    foreach ($marks as $m) $s .= '<span>' . e(date('d.m.', strtotime($keys[$m]))) . '</span>';
    return $s . '</div></figure>';
}

// ---------------------------------------------------------------- Auftrags-Board

function cr_req_row(array $r): array {
    foreach (['id', 'user_id', 'created', 'updated'] as $k) $r[$k] = (int)$r[$k];
    $r['name'] = (string)(($r['display_name'] ?? '') ?: ($r['username'] ?? ''));
    $r['expired'] = $r['deadline'] !== '' && $r['deadline'] < date('Y-m-d');
    return $r;
}
function cr_req(int $id): ?array {
    cr_schema();
    $st = cr_db()->prepare('SELECT r.*, u.display_name, u.username, (SELECT COUNT(*) FROM creator_offers o WHERE o.request_id = r.id AND o.status = \'visible\') AS offers FROM creator_requests r JOIN users u ON u.id = r.user_id WHERE r.id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? cr_req_row($r) : null;
}
/** offene Aufträge (neueste zuerst), optional nach Kategorie; ältere als „req_days“ Tage und abgelaufene Fristen fallen heraus */
function cr_req_list(string $cat = '', int $limit = 100, int $user = 0): array {
    cr_schema();
    $sql = 'SELECT r.*, u.display_name, u.username, (SELECT COUNT(*) FROM creator_offers o WHERE o.request_id = r.id AND o.status = \'visible\') AS offers FROM creator_requests r JOIN users u ON u.id = r.user_id WHERE u.active = 1';
    $a = [];
    if ($user) { $sql .= " AND r.user_id = ? AND r.status <> 'removed'"; $a[] = $user; }
    else { $sql .= " AND r.status = 'open' AND r.created > ? AND (r.deadline = '' OR r.deadline >= ?)"; $a[] = time() - cr_int('req_days') * 86400; $a[] = date('Y-m-d'); }
    if (isset(CR_CATS[$cat])) { $sql .= ' AND r.category = ?'; $a[] = $cat; }
    $st = cr_db()->prepare($sql . ' ORDER BY r.created DESC, r.id DESC LIMIT ' . max(1, min(500, $limit)));
    $st->execute($a);
    return array_map('cr_req_row', $st->fetchAll(PDO::FETCH_ASSOC));
}
function cr_board_guard(array $user): void {
    if (!cr_on('board')) throw new CrError('Das Auftrags-Board ist gerade ausgeschaltet.');
    if (cr_banned((int)$user['id'])) throw new CrError('Dein Konto ist für den Creator-Bereich gesperrt.');
}
function cr_req_create(array $user, array $in): int {
    cr_schema();
    cr_board_guard($user);
    $uid = (int)$user['id'];
    $title = cr_text($in['title'] ?? '', 100);
    $descr = cr_text($in['descr'] ?? '', 2000, true);
    $cat = (string)($in['category'] ?? '');
    if (!isset(CR_CATS[$cat])) throw new CrError('Bitte eine Kategorie wählen.');
    if (mb_strlen($title) < 4) throw new CrError('Bitte einen Titel angeben (mindestens 4 Zeichen).');
    if (mb_strlen($descr) < 20) throw new CrError('Bitte beschreibe den Auftrag etwas genauer (mindestens 20 Zeichen).');
    $deadline = trim((string)($in['deadline'] ?? ''));
    if ($deadline !== '') {
        $d = DateTime::createFromFormat('!Y-m-d', $deadline);
        if (!$d || $d->format('Y-m-d') !== $deadline) throw new CrError('Frist bitte als Datum angeben.');
        if ($deadline < date('Y-m-d') || $deadline > date('Y-m-d', strtotime('+2 years'))) throw new CrError('Die Frist muss zwischen heute und in zwei Jahren liegen.');
    }
    $n = cr_db()->prepare('SELECT COUNT(*) FROM creator_requests WHERE user_id = ? AND created > ?'); $n->execute([$uid, time() - 86400]);
    if ((int)$n->fetchColumn() >= cr_int('req_day')) throw new CrError('Heute hast du schon genug Aufträge eingestellt – bitte morgen wieder.');
    $n = cr_db()->prepare("SELECT COUNT(*) FROM creator_requests WHERE user_id = ? AND status = 'open'"); $n->execute([$uid]);
    if ((int)$n->fetchColumn() >= cr_int('req_open')) throw new CrError('Du hast schon ' . cr_int('req_open') . ' offene Aufträge – schließe erst einen.');
    cr_db()->prepare("INSERT INTO creator_requests (user_id, category, title, budget, descr, deadline, status, created, updated) VALUES (?,?,?,?,?,?,'open',?,?)")
        ->execute([$uid, $cat, $title, cr_text($in['budget'] ?? '', 80), $descr, $deadline, time(), time()]);
    return (int)cr_db()->lastInsertId();
}
/** Fragende Person schließt ihren Auftrag (oder öffnet ihn wieder, solange er nicht entfernt ist) */
function cr_req_close(array $user, int $id, bool $close = true): void {
    $r = cr_req($id);
    if (!$r || $r['user_id'] !== (int)$user['id'] || $r['status'] === 'removed') throw new CrError('Auftrag nicht gefunden.');
    if (!$close) cr_board_guard($user);
    cr_db()->prepare('UPDATE creator_requests SET status = ?, updated = ? WHERE id = ?')->execute([$close ? 'closed' : 'open', time(), $id]);
}
/** Angebote: Fragende und Moderation sehen alle, Creator nur das eigene, alle anderen nur die Anzahl */
function cr_offers(array $req, ?array $viewer): array {
    if (!$viewer) return [];
    $uid = (int)$viewer['id'];
    $all = $req['user_id'] === $uid || cr_is_mod($viewer);
    $sql = 'SELECT o.*, u.display_name, u.username, p.slug FROM creator_offers o JOIN users u ON u.id = o.user_id LEFT JOIN user_prefs p ON p.user_id = o.user_id WHERE o.request_id = ?'
        . ($all ? '' : ' AND o.user_id = ?') . (cr_is_mod($viewer) ? '' : " AND o.status = 'visible'") . ' ORDER BY o.created';
    $st = cr_db()->prepare($sql);
    $st->execute($all ? [$req['id']] : [$req['id'], $uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $o['id'] = (int)$o['id']; $o['user_id'] = (int)$o['user_id'];
        $o['name'] = (string)($o['display_name'] ?: $o['username']);
        $o['page'] = preg_match(ME_SLUG_RE, (string)$o['slug']) && cr_live(cr_page($o['user_id'])) ? (string)$o['slug'] : '';
        $out[] = $o;
    }
    return $out;
}
function cr_offer_save(array $user, int $req_id, string $message): void {
    cr_schema();
    cr_board_guard($user);
    $uid = (int)$user['id'];
    if (!cr_is_creator($user)) throw new CrError('Angebote können nur Creator abgeben.');
    $r = cr_req($req_id);
    if (!$r || $r['status'] !== 'open' || $r['expired']) throw new CrError('Dieser Auftrag nimmt keine Angebote mehr an.');
    if ($r['user_id'] === $uid) throw new CrError('Auf den eigenen Auftrag kannst du nicht anbieten.');
    $message = cr_text($message, 1000, true);
    if (mb_strlen($message) < 10) throw new CrError('Bitte schreibe ein paar Worte zu deinem Angebot (mindestens 10 Zeichen).');
    $st = cr_db()->prepare('SELECT * FROM creator_offers WHERE request_id = ? AND user_id = ?'); $st->execute([$req_id, $uid]);
    $cur = $st->fetch(PDO::FETCH_ASSOC);
    if ($cur && $cur['status'] === 'removed') throw new CrError('Dein Angebot wurde von der Moderation entfernt.');
    if (!$cur) {
        $n = cr_db()->prepare('SELECT COUNT(*) FROM creator_offers WHERE user_id = ? AND created > ?'); $n->execute([$uid, time() - 86400]);
        if ((int)$n->fetchColumn() >= cr_int('offers_day')) throw new CrError('Heute schon genug Angebote – bitte morgen wieder.');
        cr_db()->prepare("INSERT INTO creator_offers (request_id, user_id, message, status, created, updated) VALUES (?, ?, ?, 'visible', ?, ?)")->execute([$req_id, $uid, $message, time(), time()]);
    } else cr_db()->prepare("UPDATE creator_offers SET message = ?, status = 'visible', updated = ? WHERE id = ?")->execute([$message, time(), (int)$cur['id']]);
}
function cr_offer_withdraw(array $user, int $req_id): void {
    cr_db()->prepare("DELETE FROM creator_offers WHERE request_id = ? AND user_id = ? AND status = 'visible'")->execute([$req_id, (int)$user['id']]);
}

// ---------------------------------------------------------------- Meldungen & Moderation

/** Gibt es den gemeldeten Inhalt (und darf $user ihn sehen)? → [Besitzer-ID, Kurztext] */
function cr_report_target(string $kind, int $ref): ?array {
    cr_schema();
    switch ($kind) {
        case 'request': $r = cr_req($ref); return $r ? [$r['user_id'], $r['title'] . ' – ' . mb_substr($r['descr'], 0, 200)] : null;
        case 'offer': $st = cr_db()->prepare('SELECT * FROM creator_offers WHERE id = ?'); $st->execute([$ref]); $o = $st->fetch(PDO::FETCH_ASSOC); return $o ? [(int)$o['user_id'], mb_substr((string)$o['message'], 0, 240)] : null;
        case 'item': $it = cr_item($ref); return $it ? [$it['user_id'], $it['title'] !== '' ? $it['title'] : 'Bild #' . $ref] : null;
        case 'page': $p = cr_page($ref); return $p['created'] ? [$ref, $p['headline'] !== '' ? $p['headline'] : 'Creator-Seite'] : null;
        case 'review': $rv = rvw_get($ref); return $rv && $rv['status'] === 'visible' ? [$rv['user_id'], str_repeat('★', $rv['stars']) . ' ' . mb_substr($rv['body'], 0, 220)] : null;   // 9.9
    }
    return null;
}
function cr_report(array $user, string $kind, int $ref, string $reason, string $detail): void {
    cr_schema();
    $uid = (int)$user['id'];
    if (!isset(CR_REPORT_KINDS[$kind])) throw new CrError('Unbekannter Inhalt.');
    if (!isset(CR_REPORT_REASONS[$reason])) $reason = 'other';
    if (cr_banned($uid)) throw new CrError('Dein Konto ist für den Creator-Bereich gesperrt.');
    $t = cr_report_target($kind, $ref);
    if (!$t) throw new CrError('Inhalt nicht gefunden.');
    if ($t[0] === $uid) throw new CrError('Eigene Inhalte kannst du nicht melden.');
    $n = cr_db()->prepare('SELECT COUNT(*) FROM creator_reports WHERE reporter = ? AND created > ?'); $n->execute([$uid, time() - 86400]);
    if ((int)$n->fetchColumn() >= cr_int('reports_day')) throw new CrError('Heute schon genug Meldungen – die Moderation schaut sich alles an.');
    cr_db()->prepare("INSERT OR IGNORE INTO creator_reports (kind, ref, reporter, reason, detail, status, created) VALUES (?, ?, ?, ?, ?, 'open', ?)")
        ->execute([$kind, $ref, $uid, $reason, cr_text($detail, 500, true), time()]);
}
function cr_reports(string $status = 'open', int $limit = 200): array {
    cr_schema();
    $st = cr_db()->prepare('SELECT r.*, u.display_name, u.username, (SELECT COUNT(*) FROM creator_reports x WHERE x.kind = r.kind AND x.ref = r.ref AND x.status = \'open\') AS same FROM creator_reports r LEFT JOIN users u ON u.id = r.reporter WHERE r.status = ? ORDER BY r.created DESC LIMIT ' . max(1, min(1000, $limit)));
    $st->execute([$status]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $t = cr_report_target((string)$r['kind'], (int)$r['ref']);
        $out[] = $r + ['id' => (int)$r['id'], 'owner' => $t[0] ?? 0, 'preview' => $t[1] ?? '(gelöscht)', 'reporter_name' => (string)(($r['display_name'] ?? '') ?: ($r['username'] ?? '?'))];
    }
    return $out;
}
/** Inhalt ausblenden/entfernen (true) oder wiederherstellen (false) */
function cr_mod_set(string $kind, int $ref, bool $remove): void {
    cr_schema();
    switch ($kind) {
        case 'request': cr_db()->prepare('UPDATE creator_requests SET status = ?, updated = ? WHERE id = ?')->execute([$remove ? 'removed' : 'closed', time(), $ref]); break;
        case 'offer': cr_db()->prepare('UPDATE creator_offers SET status = ?, updated = ? WHERE id = ?')->execute([$remove ? 'removed' : 'visible', time(), $ref]); break;
        case 'item': cr_db()->prepare('UPDATE creator_items SET hidden = ? WHERE id = ?')->execute([$remove ? 1 : 0, $ref]); break;
        case 'page': cr_db()->prepare('UPDATE creator_pages SET hidden = ? WHERE user_id = ?')->execute([$remove ? 1 : 0, $ref]); break;
        case 'review': rvw_mod_set($ref, $remove); break;   // 9.9
        default: throw new CrError('Unbekannter Inhalt.');
    }
}
/** Meldung erledigen: „remove“ = Inhalt entfernen (alle offenen Meldungen dazu sind dann erledigt), „dismiss“ = verwerfen */
function cr_report_resolve(int $id, string $action, string $by): void {
    cr_schema();
    $st = cr_db()->prepare('SELECT * FROM creator_reports WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new CrError('Meldung nicht gefunden.');
    if ($action === 'remove') {
        cr_mod_set((string)$r['kind'], (int)$r['ref'], true);
        cr_db()->prepare("UPDATE creator_reports SET status = 'done', handled_by = ?, handled_at = ? WHERE kind = ? AND ref = ? AND status = 'open'")->execute([$by, time(), $r['kind'], (int)$r['ref']]);
    } elseif ($action === 'dismiss') {
        cr_db()->prepare("UPDATE creator_reports SET status = 'dismissed', handled_by = ?, handled_at = ? WHERE id = ?")->execute([$by, time(), $id]);
    } else throw new CrError('Unbekannte Aktion.');
}
/** Übersicht für die Admin-Zentrale */
function cr_admin_overview(): array {
    cr_schema();
    $db = cr_db();
    $q = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
    return ['pages' => $q('SELECT COUNT(*) FROM creator_pages WHERE enabled = 1'), 'hidden' => $q('SELECT COUNT(*) FROM creator_pages WHERE hidden = 1'),
        'items' => $q('SELECT COUNT(*) FROM creator_items'), 'requests' => $q("SELECT COUNT(*) FROM creator_requests WHERE status = 'open'"),
        'reports' => $q("SELECT COUNT(*) FROM creator_reports WHERE status = 'open'"), 'waiting' => $q("SELECT COUNT(*) FROM creator_wait WHERE status = 'waiting'")];
}
function cr_admin_pages(): array {
    cr_schema(); me_schema();
    return array_map(fn($r) => $r + ['name' => (string)($r['display_name'] ?: $r['username'])], cr_db()->query('SELECT c.user_id, c.enabled, c.hidden, c.headline, c.updated, p.slug, u.display_name, u.username,
        (SELECT COUNT(*) FROM creator_items i WHERE i.user_id = c.user_id) AS items FROM creator_pages c JOIN users u ON u.id = c.user_id LEFT JOIN user_prefs p ON p.user_id = c.user_id ORDER BY c.updated DESC LIMIT 300')->fetchAll(PDO::FETCH_ASSOC));
}
/** von der Moderation ausgeblendete Bilder und entfernte Angebote (zum Wiederherstellen) */
function cr_admin_hidden(): array {
    cr_schema();
    $items = cr_db()->query('SELECT i.id, i.user_id, i.title, i.created, u.display_name, u.username FROM creator_items i LEFT JOIN users u ON u.id = i.user_id WHERE i.hidden = 1 ORDER BY i.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $offers = cr_db()->query("SELECT o.id, o.request_id, o.message, u.display_name, u.username FROM creator_offers o LEFT JOIN users u ON u.id = o.user_id WHERE o.status = 'removed' ORDER BY o.updated DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $nm = fn($r) => (string)(($r['display_name'] ?? '') ?: ($r['username'] ?? '?'));
    return ['items' => array_map(fn($r) => $r + ['name' => $nm($r)], $items), 'offers' => array_map(fn($r) => $r + ['name' => $nm($r)], $offers)];
}
function cr_admin_requests(): array {
    cr_schema();
    return array_map('cr_req_row', cr_db()->query('SELECT r.*, u.display_name, u.username, 0 AS offers FROM creator_requests r JOIN users u ON u.id = r.user_id ORDER BY r.created DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC));
}

// ---------------------------------------------------------------- Datenschutz (Export / Konto löschen)

function cr_export(int $uid): array {
    if (setting('creator_schema', '0') === '0') return [];
    cr_schema();
    $db = cr_db();
    $q = function (string $sql) use ($db, $uid) { $st = $db->prepare($sql); $st->execute([$uid]); return $st->fetchAll(PDO::FETCH_ASSOC); };
    return ['page' => cr_page($uid), 'portfolio' => $q('SELECT id, category, title, descr, w, h, created, hidden FROM creator_items WHERE user_id = ?'), 'links' => $q('SELECT kind, label, url FROM creator_links WHERE user_id = ?'),
        'my_waiting_lists' => $q('SELECT creator_id, note, status, joined FROM creator_wait WHERE user_id = ?'), 'board_requests' => $q('SELECT id, category, title, budget, descr, deadline, status, created FROM creator_requests WHERE user_id = ?'),
        'board_offers' => $q('SELECT request_id, message, status, created FROM creator_offers WHERE user_id = ?'), 'stats_days' => $q('SELECT day, metric, ref, n FROM creator_stats WHERE creator_id = ?')]
        + cr99_export($uid);
}
function cr_user_deleted(int $uid): void {
    if (setting('creator_schema', '0') === '0') return;
    cr_schema();
    cr99_user_deleted($uid);
    foreach (cr_items($uid, '', true) as $it) cr_item_unlink($it);
    $db = cr_db();
    foreach (['DELETE FROM creator_pages WHERE user_id = ?', 'DELETE FROM creator_links WHERE user_id = ?', 'DELETE FROM creator_wait WHERE user_id = ? OR creator_id = ' . $uid,
              'DELETE FROM creator_stats WHERE creator_id = ?', 'DELETE FROM creator_offers WHERE user_id = ?', 'DELETE FROM creator_offers WHERE request_id IN (SELECT id FROM (SELECT id FROM creator_requests WHERE user_id = ?) x)',
              'DELETE FROM creator_requests WHERE user_id = ?', 'DELETE FROM creator_reports WHERE reporter = ?'] as $sql)
        try { $db->prepare($sql)->execute([$uid]); } catch (Throwable $e) { error_log('cr_user_deleted: ' . $e->getMessage()); }
}

require_once __DIR__ . '/creator99.php';   // 9.9: Verifizierung, Bewertungen
