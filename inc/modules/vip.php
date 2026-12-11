<?php
/**
 * VIP-Listen für VRChat-Welten (VIP-Tafel „NexusVipBoard“ aus dem App-Repo, apps/unity-tools).
 *
 *  - Beliebig viele Listen (je Welt z. B. „VIP“ und „Ko-fi“), Einträge mit Gruppe, Notiz und optionalem Ablaufdatum.
 *  - Öffentlicher Text-Endpunkt vip.php?l=<slug> im Format „GRUPPE|Anzeigename“ (eine Zeile je Eintrag, # = Kommentar);
 *    vip.php?l=<slug>&fmt=names = nur Anzeigenamen (eine Zeile je Name, z. B. für die „Url“ einer Rolle im Security Keypad).
 *    Es werden NUR Anzeigename + Gruppe ausgeliefert – Notizen, Quelle, Ablaufdatum bleiben intern; abgelaufene/ungeprüfte fehlen.
 *  - Ko-fi-Webhook (kofi.php): POST mit Formularfeld „data“ (JSON), verification_token wird mit dem gespeicherten Token verglichen.
 *    Gespeichert werden nur Anzeigename (aus „vrc: Name“ in der Nachricht, sonst from_name), Art/Stufe und Datum –
 *    nie E-Mail, Betrag, Nachricht oder Transaktions-ID. Doppelte Zustellungen erkennt ein Hash der message_id.
 *  - Gist-Spiegel: schreibt die Listen in ein (geheimes) GitHub-Gist, weil gist.githubusercontent.com in VRChat zu den
 *    vertrauenswürdigen Adressen fürs String Loading gehört. Token nur als Server-Secret (GN_GIST_TOKEN) oder verschlüsselt im Admin.
 *
 * Tabellen liegen in der Site-Datenbank (SQLite oder MySQL über die Db-Übersetzung); Einrichtung/Migration über vip_schema().
 */
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over (Bremse je IP)

const VIP_SCHEMA = '4';
/** Sortierung der Einträge je Liste (in der Welt und im Admin) */
const VIP_SORTS = ['group' => 'Gruppe, dann Name', 'name' => 'Name A–Z', 'new' => 'Neueste zuerst', 'old' => 'Am längsten dabei zuerst', 'expires' => 'Läuft bald ab zuerst', 'manual' => 'Eigene Reihenfolge'];
const VIP_RATE = 60;          // Abrufe von vip.php je Minute und IP
const VIP_KOFI_RATE = 30;     // Webhook-Zustellungen je Minute und IP
const VIP_MAX_ENTRIES = 2000; // je Liste in der Ausgabe
const VIP_GIST_MIN_GAP = 60;  // Sekunden zwischen zwei Gist-Schreibvorgängen (Drosselung)
const VIP_KOFI_TYPES = ['Donation', 'Subscription', 'Commission'];   // „Shop Order“ nie in die VIP-Liste (eigene Liste, inc/modules/kofirole.php)

/** 9.3: Animationen der Abzeichen (Unity-Tafel liest das Feld „anim“; die Web-Vorschau achtet auf „weniger Bewegung“) */
const VIP_ANIMS = ['none' => 'Keine', 'shimmer' => '✨ Schimmern', 'pulse' => '💓 Pulsieren', 'glow' => '🌟 Leuchten'];
const VIP_BOARD_BG = '#0b0f14';   // Standard-Hintergrund der NexusVipBoard-Tafel
const VIP_MIN_CONTRAST = 4.5;

function vip_db(): PDO { return site_db(); }

/** Tabellen anlegen / migrieren (Version in settings.vip_schema) */
function vip_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = vip_db();
    if (setting('vip_schema', '0') === VIP_SCHEMA && in_array('vip_entries', db_tables($db), true)) return;
    // Migration 1
    $db->exec("CREATE TABLE IF NOT EXISTS vip_lists (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL DEFAULT '',
        world TEXT NOT NULL DEFAULT '', grp TEXT NOT NULL DEFAULT 'VIP', kofi INTEGER NOT NULL DEFAULT 0, gist INTEGER NOT NULL DEFAULT 1,
        created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS vip_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, list_id INTEGER NOT NULL, name TEXT NOT NULL, nkey TEXT NOT NULL,
        grp TEXT NOT NULL DEFAULT 'VIP', note TEXT NOT NULL DEFAULT '', expires INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'ok',
        source TEXT NOT NULL DEFAULT 'admin', created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, UNIQUE (list_id, nkey))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_vip_entries_list ON vip_entries (list_id, status)');
    $db->exec("CREATE TABLE IF NOT EXISTS vip_kofi_seen (mid TEXT PRIMARY KEY, ts INTEGER NOT NULL DEFAULT 0)");
    // Migration 2: Sortierung (je Liste) + eigene Reihenfolge (Einträge und Reiter)
    $lc = db_columns($db, 'vip_lists');
    if (!in_array('sort', $lc, true)) $db->exec("ALTER TABLE vip_lists ADD COLUMN sort TEXT NOT NULL DEFAULT 'group'");
    if (!in_array('pos', $lc, true)) $db->exec('ALTER TABLE vip_lists ADD COLUMN pos INTEGER NOT NULL DEFAULT 0');
    if (!in_array('pos', db_columns($db, 'vip_entries'), true)) $db->exec('ALTER TABLE vip_entries ADD COLUMN pos INTEGER NOT NULL DEFAULT 0');
    // Migration 3 (9.3 VIP-Tafel 2.0): Hintergrund der Tafel je Liste + Abzeichen-Farbe/Textfarbe/Animation je Gruppe
    if (!in_array('board_bg', db_columns($db, 'vip_lists'), true)) $db->exec("ALTER TABLE vip_lists ADD COLUMN board_bg TEXT NOT NULL DEFAULT '" . VIP_BOARD_BG . "'");
    $db->exec("CREATE TABLE IF NOT EXISTS vip_styles (list_id INTEGER NOT NULL, grp TEXT NOT NULL, color TEXT NOT NULL, text TEXT NOT NULL DEFAULT '', anim TEXT NOT NULL DEFAULT 'none',
        updated INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (list_id, grp))");
    // Migration 4 (Ko-fi-Zuordnung): gemerkte Zuordnung Ko-fi-Unterstützer → VRChat-Name (Schlüssel = Hash der E-Mail bzw. normalisierter Ko-fi-Name, nie die E-Mail selbst)
    $db->exec("CREATE TABLE IF NOT EXISTS vip_kofi_map (mkey TEXT PRIMARY KEY, kofi_name TEXT NOT NULL DEFAULT '', vrc_name TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0)");
    if (!in_array('kkey', db_columns($db, 'vip_entries'), true)) $db->exec("ALTER TABLE vip_entries ADD COLUMN kkey TEXT NOT NULL DEFAULT ''");
    set_setting('vip_schema', VIP_SCHEMA);
}

// ---------- Hilfen ----------

/** Anzeigename säubern: keine Steuerzeichen/Zeilenumbrüche, kein „|“, kein führendes „#“, max. 64 Zeichen */
function vip_clean_name(string $s): string {
    $s = preg_replace('/[\x00-\x1F\x7F|]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    $s = ltrim($s, '#');
    return trim(mb_substr($s, 0, 64));
}
/** Vergleichsschlüssel: Groß/Klein und Leerzeichen am Rand egal (wie in der Welt) */
function vip_nkey(string $name): string { return mb_strtolower(vip_clean_name($name)); }
/** Gruppe: A–Z, 0–9, _ und - (max. 20), Großbuchstaben */
function vip_clean_grp(string $g, string $default = 'VIP'): string {
    $g = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $g) ?? '');
    return substr($g !== '' ? $g : $default, 0, 20);
}
function vip_clean_slug(string $s): string { return substr(trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower($s)) ?? '', '-'), 0, 40); }
/** Datum „JJJJ-MM-TT“ (Ende des Tages) → Zeitstempel; leer = 0 (läuft nicht ab) */
function vip_parse_date(string $s): int {
    $s = trim($s);
    if ($s === '' || $s === '0') return 0;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new InvalidArgumentException('Ablaufdatum bitte als JJJJ-MM-TT.');
    return (int)strtotime($s . ' 23:59:59');
}
function vip_base_url(): string {
    $u = rtrim(setting('vip_public_url', ''), '/');
    if ($u !== '') return $u;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

// ---------- Listen ----------

function vip_lists(): array {
    vip_schema();
    return vip_db()->query("SELECT l.*, (SELECT COUNT(*) FROM vip_entries e WHERE e.list_id = l.id AND e.status = 'ok') AS n,
        (SELECT COUNT(*) FROM vip_entries e WHERE e.list_id = l.id AND e.status = 'pending') AS pending FROM vip_lists l ORDER BY l.pos, l.world, l.title, l.id")->fetchAll(PDO::FETCH_ASSOC);
}
function vip_list(int $id): ?array {
    vip_schema();
    $st = vip_db()->prepare('SELECT * FROM vip_lists WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function vip_list_by_slug(string $slug): ?array {
    vip_schema();
    $st = vip_db()->prepare('SELECT * FROM vip_lists WHERE slug = ?');
    $st->execute([vip_clean_slug($slug)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Liste anlegen/ändern → ID. $in: id, slug, title, world, grp, kofi, gist */
function vip_list_save(array $in): int {
    vip_schema();
    $db = vip_db();
    $id = (int)($in['id'] ?? 0);
    $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 80);
    $slug = vip_clean_slug((string)($in['slug'] ?? '') ?: $title);
    if ($slug === '') throw new InvalidArgumentException('Bitte einen Namen bzw. eine Kurzadresse (a–z, 0–9, -) angeben.');
    $st = $db->prepare('SELECT id FROM vip_lists WHERE slug = ? AND id <> ?');
    $st->execute([$slug, $id]);
    if ($st->fetchColumn()) throw new InvalidArgumentException('Die Kurzadresse „' . $slug . '“ gibt es schon.');
    $row = [$slug, $title !== '' ? $title : $slug, mb_substr(trim((string)($in['world'] ?? '')), 0, 80), vip_clean_grp((string)($in['grp'] ?? '')),
            !empty($in['kofi']) ? 1 : 0, !empty($in['gist']) ? 1 : 0, time()];
    $old = $id > 0 ? vip_list($id) : null;
    if ($id > 0 && !$old) throw new InvalidArgumentException('Liste nicht gefunden.');
    $sort = isset($in['sort']) ? (string)$in['sort'] : (string)($old['sort'] ?? 'group');
    if (!isset(VIP_SORTS[$sort])) $sort = 'group';
    $row[] = $sort;
    if ($id > 0) {
        $db->prepare('UPDATE vip_lists SET slug = ?, title = ?, world = ?, grp = ?, kofi = ?, gist = ?, updated = ?, sort = ? WHERE id = ?')->execute(array_merge($row, [$id]));
        if ($sort === 'manual' && ($old['sort'] ?? '') !== 'manual') vip_entries_freeze($id, (string)($old['sort'] ?? 'group'));
    } else {
        $pos = (int)$db->query('SELECT COALESCE(MAX(pos), 0) FROM vip_lists')->fetchColumn() + 1;
        $db->prepare('INSERT INTO vip_lists (slug, title, world, grp, kofi, gist, updated, sort, created, pos) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_merge($row, [time(), $pos]));
        $id = (int)$db->lastInsertId();
    }
    if (!empty($in['kofi'])) {   // nur eine Liste empfängt Ko-fi
        set_setting('vip_kofi_list', (string)$id);
        $db->prepare('UPDATE vip_lists SET kofi = 0 WHERE id <> ?')->execute([$id]);
    } elseif (setting('vip_kofi_list', '') === (string)$id) set_setting('vip_kofi_list', '');
    vip_changed();
    return $id;
}
/** Reiter-Reihenfolge: Liste um eine Stelle nach links (-1) oder rechts (+1) schieben */
function vip_list_move(int $id, int $dir): void {
    vip_schema();
    $ids = array_map(fn($l) => (int)$l['id'], vip_lists());
    $i = array_search($id, $ids, true);
    if ($i === false) throw new InvalidArgumentException('Liste nicht gefunden.');
    $j = $i + ($dir < 0 ? -1 : 1);
    if ($j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $up = vip_db()->prepare('UPDATE vip_lists SET pos = ? WHERE id = ?');
    foreach ($ids as $k => $lid) $up->execute([$k + 1, $lid]);
}
function vip_list_delete(int $id): void {
    vip_schema();
    vip_db()->prepare('DELETE FROM vip_entries WHERE list_id = ?')->execute([$id]);
    vip_db()->prepare('DELETE FROM vip_styles WHERE list_id = ?')->execute([$id]);
    vip_db()->prepare('DELETE FROM vip_lists WHERE id = ?')->execute([$id]);
    if (setting('vip_kofi_list', '') === (string)$id) set_setting('vip_kofi_list', '');
    vip_changed();
}

// ---------- Einträge ----------

/** ORDER BY für eine Sortierart (gleich in Welt und Admin) */
function vip_order_sql(string $sort): string {
    return match ($sort) {
        'name' => 'nkey, id',
        'new' => 'created DESC, id DESC',
        'old' => 'created, id',
        'expires' => 'CASE WHEN expires = 0 THEN 1 ELSE 0 END, expires, nkey',
        'manual' => 'pos, id',
        default => 'grp, nkey, id',
    };
}
function vip_list_sort(int $list_id): string {
    $l = vip_list($list_id);
    $s = (string)($l['sort'] ?? 'group');
    return isset(VIP_SORTS[$s]) ? $s : 'group';
}
/** Wechsel auf „eigene Reihenfolge“: bisherige Sortierung als Startreihenfolge übernehmen */
function vip_entries_freeze(int $list_id, string $from): void {
    $st = vip_db()->prepare('SELECT id FROM vip_entries WHERE list_id = ? ORDER BY ' . vip_order_sql($from));
    $st->execute([$list_id]);
    $up = vip_db()->prepare('UPDATE vip_entries SET pos = ? WHERE id = ?');
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k => $eid) $up->execute([$k + 1, (int)$eid]);
}
function vip_entries(int $list_id): array {
    vip_schema();
    $st = vip_db()->prepare("SELECT * FROM vip_entries WHERE list_id = ? ORDER BY CASE status WHEN 'pending' THEN 0 ELSE 1 END, " . vip_order_sql(vip_list_sort($list_id)));
    $st->execute([$list_id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** eigene Reihenfolge: Eintrag eine Stelle hoch (-1) / runter (+1), ganz nach oben (-2) / unten (+2) */
function vip_entry_move(int $id, int $dir): void {
    vip_schema();
    $en = vip_entry($id);
    if (!$en) throw new InvalidArgumentException('Eintrag nicht gefunden.');
    $lid = (int)$en['list_id'];
    if (vip_list_sort($lid) !== 'manual') { vip_entries_freeze($lid, vip_list_sort($lid)); vip_db()->prepare("UPDATE vip_lists SET sort = 'manual' WHERE id = ?")->execute([$lid]); }
    $st = vip_db()->prepare('SELECT id FROM vip_entries WHERE list_id = ? ORDER BY pos, id');
    $st->execute([$lid]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $i = array_search($id, $ids, true);
    array_splice($ids, $i, 1);
    $j = match (true) { $dir <= -2 => 0, $dir >= 2 => count($ids), default => max(0, min(count($ids), $i + ($dir < 0 ? -1 : 1))) };
    array_splice($ids, $j, 0, [$id]);
    $up = vip_db()->prepare('UPDATE vip_entries SET pos = ? WHERE id = ?');
    foreach ($ids as $k => $eid) $up->execute([$k + 1, $eid]);
    vip_changed();
}
function vip_entry(int $id): ?array {
    vip_schema();
    $st = vip_db()->prepare('SELECT * FROM vip_entries WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/**
 * Eintrag anlegen oder ändern (gleicher Name in derselben Liste = derselbe Eintrag) → ID.
 * $in: id?, name, grp, note, expires (Zeitstempel), status ok|pending, source admin|kofi
 */
function vip_entry_save(int $list_id, array $in): int {
    vip_schema();
    $list = vip_list($list_id);
    if (!$list) throw new InvalidArgumentException('Liste nicht gefunden.');
    $name = vip_clean_name((string)($in['name'] ?? ''));
    if (mb_strlen($name) < 1) throw new InvalidArgumentException('Bitte einen VRChat-Anzeigenamen angeben.');
    $key = vip_nkey($name);
    $grp = vip_clean_grp((string)($in['grp'] ?? ''), (string)$list['grp']);
    $note = mb_substr(trim(str_replace(["\r", "\n"], ' ', (string)($in['note'] ?? ''))), 0, 200);
    $exp = max(0, (int)($in['expires'] ?? 0));
    $status = ($in['status'] ?? 'ok') === 'pending' ? 'pending' : 'ok';
    $source = ($in['source'] ?? 'admin') === 'kofi' ? 'kofi' : 'admin';
    $db = vip_db();
    $id = (int)($in['id'] ?? 0);
    $st = $db->prepare('SELECT id FROM vip_entries WHERE list_id = ? AND nkey = ?');
    $st->execute([$list_id, $key]);
    $same = (int)$st->fetchColumn();
    if ($id > 0 && $same > 0 && $same !== $id) throw new InvalidArgumentException('„' . $name . '“ steht schon auf dieser Liste.');
    if ($id <= 0) $id = $same;
    if ($id > 0) {
        $db->prepare('UPDATE vip_entries SET name = ?, nkey = ?, grp = ?, note = ?, expires = ?, status = ?, updated = ? WHERE id = ? AND list_id = ?')
           ->execute([$name, $key, $grp, $note, $exp, $status, time(), $id, $list_id]);
    } else {
        $pos = $db->prepare('SELECT COALESCE(MAX(pos), 0) FROM vip_entries WHERE list_id = ?');
        $pos->execute([$list_id]);
        $created = (int)($in['created'] ?? 0) > 0 ? min(time(), (int)$in['created']) : time();
        $db->prepare('INSERT INTO vip_entries (list_id, name, nkey, grp, note, expires, status, source, created, updated, pos) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$list_id, $name, $key, $grp, $note, $exp, $status, $source, $created, time(), (int)$pos->fetchColumn() + 1]);
        $id = (int)$db->lastInsertId();
    }
    vip_changed();
    return $id;
}
function vip_entry_delete(int $id): void {
    vip_schema();
    vip_db()->prepare('DELETE FROM vip_entries WHERE id = ?')->execute([$id]);
    vip_changed();
}
function vip_entry_approve(int $id): void {
    vip_schema();
    vip_db()->prepare("UPDATE vip_entries SET status = 'ok', updated = ? WHERE id = ?")->execute([time(), $id]);
    vip_changed();
}

// ---------- 9.3: Abzeichen-Farben & Animationen je Gruppe ----------

/** Farbe „#abc“ / „#aabbcc“ (auch ohne #) → „#aabbcc“ oder '' wenn ungültig */
function vip_hex(string $c): string {
    $c = strtolower(trim($c));
    if ($c !== '' && $c[0] !== '#') $c = '#' . $c;
    if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $c, $m)) $c = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
    return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : '';
}
/** relative Helligkeit nach WCAG 2.x */
function vip_lum(string $hex): float {
    $f = function (int $v) { $c = $v / 255; return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4; };
    [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
    return 0.2126 * $f($r) + 0.7152 * $f($g) + 0.0722 * $f($b);
}
/** Kontrastverhältnis zweier Farben (1–21) */
function vip_contrast(string $a, string $b): float {
    [$x, $y] = [vip_lum($a), vip_lum($b)];
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}
/** Textfarbe für ein Abzeichen: Schwarz oder Weiß – was mehr Kontrast hat */
function vip_auto_text(string $bg): string { return vip_contrast('#000000', $bg) >= vip_contrast('#ffffff', $bg) ? '#000000' : '#ffffff'; }
/** Farbe so weit aufhellen/abdunkeln (Farbton bleibt), bis sie ≥ 4,5:1 zum Hintergrund hat */
function vip_fix_contrast(string $color, string $bg): string {
    if (vip_contrast($color, $bg) >= VIP_MIN_CONTRAST) return $color;
    [$r, $g, $b] = sscanf($color, '#%02x%02x%02x');
    // zuerst in die Richtung mit mehr Spielraum (dunkler Hintergrund → heller), dann die andere; bei mittleren Tönen gewinnt der kleinere Schritt
    $dirs = vip_lum($bg) < 0.18 ? [255, 0] : [0, 255];
    $best = null;
    foreach ($dirs as $to) for ($t = 0.05; $t <= 1.0001; $t += 0.05) {
        $c = sprintf('#%02x%02x%02x', (int)round($r + ($to - $r) * $t), (int)round($g + ($to - $g) * $t), (int)round($b + ($to - $b) * $t));
        if (vip_contrast($c, $bg) >= VIP_MIN_CONTRAST) { if ($best === null || $t < $best[1]) $best = [$c, $t]; break; }
    }
    return $best ? $best[0] : vip_auto_text($bg);   // Schwarz oder Weiß erreicht gegen jeden Hintergrund ≥ 4,58:1
}
function vip_board_bg(array $list): string { return vip_hex((string)($list['board_bg'] ?? '')) ?: VIP_BOARD_BG; }
function vip_list_bg_set(int $list_id, string $bg): void {
    vip_schema();
    $h = vip_hex($bg);
    if ($h === '') throw new InvalidArgumentException('Hintergrund bitte als Farbe #RRGGBB.');
    if (!vip_list($list_id)) throw new InvalidArgumentException('Liste nicht gefunden.');
    vip_db()->prepare('UPDATE vip_lists SET board_bg = ?, updated = ? WHERE id = ?')->execute([$h, time(), $list_id]);
    vip_changed();
}
/** Stile einer Liste → [GRUPPE => ['color', 'text', 'anim']] (sortiert nach Gruppe) */
function vip_styles(int $list_id): array {
    vip_schema();
    $st = vip_db()->prepare('SELECT grp, color, text, anim FROM vip_styles WHERE list_id = ? ORDER BY grp');
    $st->execute([$list_id]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['grp']] = ['color' => (string)$r['color'], 'text' => (string)$r['text'] ?: vip_auto_text((string)$r['color']), 'anim' => isset(VIP_ANIMS[$r['anim']]) ? (string)$r['anim'] : 'none'];
    return $out;
}
/**
 * Abzeichen einer Gruppe speichern. $in: grp, color, text ('' = automatisch Schwarz/Weiß), anim, fix (Farbe automatisch anpassen).
 * Prüft: Abzeichen-Farbe ≥ 4,5:1 zum Tafel-Hintergrund (sonst Fehler oder mit „fix“ angepasst), Textfarbe ≥ 4,5:1 zur Abzeichen-Farbe.
 * → gespeicherter Stil
 */
function vip_style_save(int $list_id, array $in): array {
    vip_schema();
    $list = vip_list($list_id);
    if (!$list) throw new InvalidArgumentException('Liste nicht gefunden.');
    $grp = vip_clean_grp((string)($in['grp'] ?? ''), '');
    if ($grp === '') throw new InvalidArgumentException('Bitte eine Gruppe angeben (A–Z, 0–9, _ und -).');
    $color = vip_hex((string)($in['color'] ?? ''));
    if ($color === '') throw new InvalidArgumentException('Farbe bitte als #RRGGBB (z. B. #f3c262).');
    $bg = vip_board_bg($list);
    $ratio = vip_contrast($color, $bg);
    if ($ratio < VIP_MIN_CONTRAST) {
        if (empty($in['fix'])) throw new InvalidArgumentException(sprintf('Kontrast der Farbe %s zum Tafel-Hintergrund %s ist nur %s:1 (nötig: 4,5:1). Wähle eine %s Farbe oder „automatisch anpassen“.',
            $color, $bg, number_format($ratio, 1, ',', ''), vip_lum($bg) < 0.18 ? 'hellere' : 'dunklere'));
        $color = vip_fix_contrast($color, $bg);
    }
    $text = trim((string)($in['text'] ?? '')) === '' ? '' : vip_hex((string)$in['text']);
    if (trim((string)($in['text'] ?? '')) !== '' && $text === '') throw new InvalidArgumentException('Textfarbe bitte als #RRGGBB oder leer (automatisch).');
    if ($text !== '' && vip_contrast($text, $color) < VIP_MIN_CONTRAST) throw new InvalidArgumentException(sprintf('Textfarbe %s auf %s hat nur %s:1 – leer lassen, dann wählt die Webseite Schwarz oder Weiß.', $text, $color, number_format(vip_contrast($text, $color), 1, ',', '')));
    $anim = (string)($in['anim'] ?? 'none');
    if (!isset(VIP_ANIMS[$anim])) throw new InvalidArgumentException('Unbekannte Animation.');
    $db = vip_db();
    $db->prepare('DELETE FROM vip_styles WHERE list_id = ? AND grp = ?')->execute([$list_id, $grp]);
    $db->prepare('INSERT INTO vip_styles (list_id, grp, color, text, anim, updated) VALUES (?, ?, ?, ?, ?, ?)')->execute([$list_id, $grp, $color, $text, $anim, time()]);
    vip_changed();
    return vip_styles($list_id)[$grp];
}
function vip_style_delete(int $list_id, string $grp): void {
    vip_schema();
    vip_db()->prepare('DELETE FROM vip_styles WHERE list_id = ? AND grp = ?')->execute([$list_id, vip_clean_grp($grp, '')]);
    vip_changed();
}
/** Gruppen einer Liste (Standardgruppe, Gruppen der Einträge, Gruppen mit Stil) */
function vip_groups(int $list_id): array {
    $l = vip_list($list_id);
    $st = vip_db()->prepare('SELECT DISTINCT grp FROM vip_entries WHERE list_id = ?');
    $st->execute([$list_id]);
    $g = array_merge($l ? [(string)$l['grp']] : [], array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), array_keys(vip_styles($list_id)));
    $g = array_values(array_unique(array_filter($g, fn($x) => $x !== '')));
    sort($g);
    return $g;
}
/**
 * Kommentarzeilen für die Tafel (alte Tafeln überspringen „#“-Zeilen → abwärtskompatibel):
 *   #@board bg=#0b0f14
 *   #@style VIP color=#f3c262 text=#000000 anim=shimmer
 * Nur wenn für die Liste Stile gesetzt sind (sonst bleibt der Text genau wie bisher).
 */
function vip_style_lines(array $list): string {
    $st = vip_styles((int)$list['id']);
    if (!$st) return '';
    $out = '#@board bg=' . vip_board_bg($list) . "
";
    foreach ($st as $g => $s) $out .= '#@style ' . $g . ' color=' . $s['color'] . ' text=' . $s['text'] . ' anim=' . $s['anim'] . "
";
    return $out;
}
/** JSON-Ausgabe (vip.php?l=…&fmt=json) – neue Felder optional, Einträge wie im Textformat */
function vip_json(array $list, string $grp = ''): array {
    return ['list' => (string)$list['slug'], 'title' => vip_clean_name((string)$list['title']), 'board' => ['bg' => vip_board_bg($list)],
            'groups' => (object)vip_styles((int)$list['id']), 'entries' => array_map(fn($r) => ['name' => $r[0], 'grp' => $r[1]], vip_active((int)$list['id'], $grp))];
}

// ---------- Ausgabe (Textformat für die Welt) ----------

/** aktive Einträge (freigegeben, nicht abgelaufen) → [[name, grp], …] */
function vip_active(int $list_id, string $grp = ''): array {
    vip_schema();
    $sql = "SELECT name, grp FROM vip_entries WHERE list_id = ? AND status = 'ok' AND (expires = 0 OR expires > ?)";
    $args = [$list_id, time()];
    if ($grp !== '') { $sql .= ' AND grp = ?'; $args[] = vip_clean_grp($grp); }
    $st = vip_db()->prepare($sql . ' ORDER BY ' . vip_order_sql(vip_list_sort($list_id)) . ' LIMIT ' . VIP_MAX_ENTRIES);
    $st->execute($args);
    return array_map(fn($r) => [(string)$r['name'], (string)$r['grp']], $st->fetchAll(PDO::FETCH_ASSOC));
}
/**
 * Text für die Welt. $fmt: '' = „GRUPPE|Name“ mit Kopfzeilen-Kommentar, 'names' = nur Namen (ohne Kommentare).
 * Absichtlich ohne Uhrzeit im Text, damit sich der Inhalt (und das Gist) nur ändert, wenn sich die Liste ändert.
 */
function vip_text(array $list, string $fmt = '', string $grp = ''): string {
    $rows = vip_active((int)$list['id'], $grp);
    if ($fmt === 'names') return implode("\n", array_map(fn($r) => $r[0], $rows)) . ($rows ? "\n" : '');
    $out = '# GhostNode VIP-Liste: ' . vip_clean_name((string)$list['title']) . "\n# Format: GRUPPE|Anzeigename\n" . vip_style_lines($list);
    foreach ($rows as $r) $out .= $r[1] . '|' . $r[0] . "\n";
    return $out;
}

// ---------- Geheimnisse (Ko-fi-Token, Gist-Token) ----------

/** Server-Secret (Umgebung) vor verschlüsselter Admin-Einstellung; nie im Code */
function vip_secret(string $which): string {
    $env = $which === 'kofi' ? 'GN_KOFI_TOKEN' : 'GN_GIST_TOKEN';
    $v = trim((string)getenv($env));
    if ($v !== '') return $v;
    $enc = setting('vip_' . $which . '_token_enc', '');
    if ($enc === '') return '';
    $d = crypto_decrypt('vip', $enc);
    return is_string($d) ? $d : '';
}
function vip_secret_source(string $which): string {
    if (trim((string)getenv($which === 'kofi' ? 'GN_KOFI_TOKEN' : 'GN_GIST_TOKEN')) !== '') return 'env';
    return setting('vip_' . $which . '_token_enc', '') !== '' ? 'admin' : '';
}
function vip_secret_set(string $which, string $value): void {
    $value = trim($value);
    set_setting('vip_' . $which . '_token_enc', $value === '' ? '' : crypto_encrypt('vip', $value));
}

// ---------- Ko-fi-Webhook ----------

/** Wörter, die nie als VRChat-Name gelten (Dank, Gruß, Lob …) – nur für die Erkennung ohne ausdrückliches „vrc:“ */
const VIP_KOFI_STOP = ['thanks', 'thank', 'thx', 'ty', 'you', 'danke', 'dankeschön', 'vielen', 'love', 'hi', 'hello', 'hallo', 'hey', 'nice', 'great', 'awesome', 'cool', 'lol', 'please', 'bitte',
    'keep', 'it', 'up', 'amazing', 'good', 'luck', 'best', 'wow', 'gg', 'enjoy', 'support', 'supporting', 'coffee', 'cheers', 'gracias', 'merci', 'vrc', 'vrchat', 'kofi', 'ko-fi', 'welcome',
    'yes', 'no', 'ja', 'nein', 'ok', 'okay', 'happy', 'congrats', 'big', 'fan', 'for', 'your', 'work', 'the', 'and', 'und', 'from', 'name', 'friend', 'anonymous', 'anonym', 'tip', 'donation'];
/** Rohtext eines Namenskandidaten säubern: Anführungszeichen/@ weg, Satzende abschneiden, Dank-Anhang abschneiden → Name oder '' */
function vip_kofi_pick(string $raw, bool $strict): string {
    $n = trim($raw);
    if (!$strict) $n = preg_replace('/\s+(?:and|und|&|thanks?|thank\s+you|danke|please|bitte|btw|lg|ps)\b.*$/iu', '', $n) ?? '';
    $n = trim($n, " \t\"'`´“”„‚‘’«»*_~<>");
    $n = ltrim($n, '@');
    $n = preg_replace('/[.!?…]+$/u', '', $n) ?? '';
    $n = vip_clean_name($n);
    if ($n === '' || mb_strlen($n) > 64 || preg_match('~https?://|www\.|[\w.+-]+@[\w-]+\.~iu', $n)) return '';
    $words = preg_split('/\s+/u', mb_strtolower($n)) ?: [];
    if (count($words) === 1 && in_array($words[0], VIP_KOFI_STOP, true)) return '';
    if ($strict) {
        if (mb_strlen($n) < 2 || mb_strlen($n) > 32 || count($words) > 2) return '';
        foreach ($words as $w) if (in_array($w, VIP_KOFI_STOP, true)) return '';
    }
    return $n;
}
/**
 * VRChat-Name aus der Ko-fi-Nachricht – sonst null. Erkannt: „vrc: X“, „vrchat: X“, „VRC X“ (am Zeilenanfang), „VRChat - X“, „VRChat name is X“,
 * „mein VRChat(-Name) ist X“, „in vrc: X“, „@X“ (nur wenn die Nachricht vrc/vrchat nennt) und eine Nachricht, die nur aus einem Namen besteht.
 */
function vip_kofi_vrc_name(string $msg): ?string {
    $msg = trim($msg);
    if ($msg === '') return null;
    $kw = '(?:vrc|vrchat)(?:[\s_-]*(?:display\s*|anzeige\s*|user\s*)?-?name)?(?:\s*\([^)]{1,12}\))?';
    $stop = '[^\r\n,;|()\[\]]{1,80}';
    // 1) mit Trenner (:, =, -, –, —, „is/ist“) – überall in der Nachricht
    if (preg_match('/(?:^|[^\pL\pN_])' . $kw . '\s*(?:(?:[:=\x{2013}\x{2014}-]|\bis\b|\bist\b)\s*)+(' . $stop . ')/iu', $msg, $m)) {
        $n = vip_kofi_pick($m[1], false);
        if ($n !== '') return $n;
    }
    // 2) „VRC X“ ohne Trenner: nur am Zeilenanfang, Rest der Zeile muss wie ein Name aussehen
    if (preg_match('/^\s*' . $kw . '\s+(' . $stop . ')$/imu', $msg, $m)) {
        $n = vip_kofi_pick($m[1], true);
        if ($n !== '') return $n;
    }
    // 3) „@Name“ – nur zusammen mit vrc/vrchat in der Nachricht
    if (preg_match('/(?:^|[^\pL\pN_])(?:vrc|vrchat)(?![\pL\pN])/iu', $msg) && preg_match('/(?:^|[^\pL\pN_.@])@([\pL\pN_][\pL\pN_.-]{1,31})/u', $msg, $m)) {
        $n = vip_kofi_pick(rtrim($m[1], '.-'), true);
        if ($n !== '') return $n;
    }
    // 4) die ganze Nachricht ist nur ein Name
    $one = trim($msg, "\"'`@ ");
    if (mb_strlen($msg) <= 34 && !preg_match('/[\r\n]/u', $msg) && preg_match('/^[\pL\pN_][\pL\pN _.-]{1,32}$/u', $one) && !preg_match('/\.\s|\.$|-$/u', $one)) {
        $n = vip_kofi_pick($msg, true);
        if ($n !== '') return $n;
    }
    return null;
}

// ---------- Ko-fi → VRChat-Name merken ----------

/** Schlüssel eines Ko-fi-Unterstützers: Hash der E-Mail (HMAC mit Seiten-Schlüssel, nie die E-Mail selbst) – sonst normalisierter Ko-fi-Name; '' = unbekannt */
function vip_kofi_key(array $j): string {
    $mail = strtolower(trim((string)($j['email'] ?? '')));
    if ($mail !== '' && strlen($mail) <= 254 && str_contains($mail, '@')) return 'e:' . hash_hmac('sha256', $mail, crypto_key('vip'));
    $nk = vip_nkey((string)($j['from_name'] ?? ''));
    return ($nk === '' || $nk === 'ko-fi supporter') ? '' : 'n:' . $nk;
}
function vip_kofi_map_get(string $key): ?string {
    if ($key === '') return null;
    vip_schema();
    $st = vip_db()->prepare('SELECT vrc_name FROM vip_kofi_map WHERE mkey = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return is_string($v) && $v !== '' ? $v : null;
}
function vip_kofi_map_set(string $key, string $kofi_name, string $vrc): void {
    $vrc = vip_clean_name($vrc);
    if ($key === '' || $vrc === '') throw new InvalidArgumentException('Ko-fi-Zuordnung braucht einen Namen.');
    vip_schema();
    $db = vip_db();
    $db->prepare('DELETE FROM vip_kofi_map WHERE mkey = ?')->execute([$key]);
    $db->prepare('INSERT INTO vip_kofi_map (mkey, kofi_name, vrc_name, created) VALUES (?, ?, ?, ?)')->execute([$key, mb_substr(vip_clean_name($kofi_name), 0, 64), $vrc, time()]);
}
function vip_kofi_map_delete(string $key): void { vip_schema(); vip_db()->prepare('DELETE FROM vip_kofi_map WHERE mkey = ?')->execute([$key]); }
function vip_kofi_map_list(): array {
    vip_schema();
    return vip_db()->query('SELECT mkey, kofi_name, vrc_name, created FROM vip_kofi_map ORDER BY created DESC, mkey')->fetchAll(PDO::FETCH_ASSOC);
}
/** Admin hat einen Ko-fi-Eintrag umbenannt → Zuordnung merken (Ko-fi-Schlüssel steht am Eintrag) */
function vip_kofi_learn_rename(array $old, string $new_name): bool {
    $new = vip_clean_name($new_name);
    if ($new === '' || ($old['source'] ?? '') !== 'kofi' || (string)($old['kkey'] ?? '') === '' || vip_nkey($new) === vip_nkey((string)$old['name'])) return false;
    vip_kofi_map_set((string)$old['kkey'], (string)$old['name'], $new);
    return true;
}
/** Von Hand angelegter Eintrag mit Notiz „Ko-fi: Name“ → Zuordnung nach Ko-fi-Name merken */
function vip_kofi_learn_note(string $note, string $vrc_name): bool {
    if (!preg_match('/ko-?fi(?:[\s-]*name)?\s*[:=]\s*([^·|;\r\n]{1,64})/iu', $note, $m)) return false;
    $k = vip_clean_name($m[1]);
    $nk = vip_nkey($k);
    if ($nk === '' || $nk === 'ko-fi supporter' || $nk === vip_nkey($vrc_name)) return false;
    vip_kofi_map_set('n:' . $nk, $k, $vrc_name);
    return true;
}
/** Eintrag aus dem Protokoll einem VRChat-Namen zuordnen: merkt die Zuordnung und benennt einen vorhandenen Eintrag mit dem Ko-fi-Namen um → Anzahl umbenannter Einträge */
function vip_kofi_assign(string $key, string $kofi_name, string $vrc): int {
    $vrc = vip_clean_name($vrc);
    if ($key === '' || $vrc === '') throw new InvalidArgumentException('Bitte einen VRChat-Namen angeben.');
    vip_kofi_map_set($key, $kofi_name, $vrc);
    $db = vip_db();
    $st = $db->prepare("SELECT id, list_id FROM vip_entries WHERE source = 'kofi' AND (kkey = ? OR (kkey = '' AND nkey = ?))");
    $st->execute([$key, vip_nkey($kofi_name)]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $e = vip_entry((int)$r['id']);
        if (!$e || vip_nkey((string)$e['name']) === vip_nkey($vrc)) continue;
        try { vip_entry_save((int)$e['list_id'], ['id' => (int)$e['id'], 'name' => $vrc, 'grp' => $e['grp'], 'note' => $e['note'], 'expires' => (int)$e['expires'], 'status' => $e['status'], 'source' => 'kofi']); $n++; }
        catch (InvalidArgumentException $x) { /* Zielname gibt es schon auf der Liste – Eintrag bleibt */ }
    }
    return $n;
}
function vip_kofi_cfg(): array {
    return ['list' => (int)setting('vip_kofi_list', '0'), 'review' => setting('vip_kofi_review', '0') === '1', 'grp' => vip_clean_grp(setting('vip_kofi_group', 'KOFI'), 'KOFI'),
            'sub_days' => max(1, (int)setting('vip_kofi_sub_days', '35')), 'don_days' => max(0, (int)setting('vip_kofi_don_days', '0')),
            'types' => array_values(array_intersect(VIP_KOFI_TYPES, explode(',', setting('vip_kofi_types', 'Donation,Subscription,Commission'))))];
}
/**
 * Ko-fi-Zustellung verarbeiten. $data = Inhalt des Formularfelds „data“ (JSON) → [HTTP-Code, Text].
 * 200 auch bei Duplikat/ignorierter Art (sonst stellt Ko-fi erneut zu); 401 bei falschem Token; 503 ohne eingerichteten Token.
 */
function vip_kofi_handle(string $data): array {
    vip_schema();
    $token = vip_secret('kofi');
    if ($token === '') return [503, 'Ko-fi ist nicht eingerichtet.'];
    $j = json_decode($data, true);
    if (!is_array($j)) return [400, 'Ungültige Daten.'];
    if (!hash_equals($token, trim((string)($j['verification_token'] ?? '')))) return [401, 'Falsches Token.'];
    $mid = (string)($j['message_id'] ?? '');
    if ($mid === '' || strlen($mid) > 100) return [400, 'message_id fehlt.'];
    $h = hash('sha256', 'kofi|' . $mid);
    $db = vip_db();
    $ins = $db->prepare('INSERT OR IGNORE INTO vip_kofi_seen (mid, ts) VALUES (?, ?)');
    $ins->execute([$h, time()]);
    if ($ins->rowCount() !== 1) return [200, 'Schon verarbeitet.'];
    if (mt_rand(1, 50) === 1) $db->prepare('DELETE FROM vip_kofi_seen WHERE ts < ?')->execute([time() - 180 * 86400]);
    // Ko-fi-Mitgliedschaft → Website-Rolle „Supporter“ und Shop-Bestellungen (inc/modules/kofirole.php). Fehler → Zustellung nicht als verarbeitet
    // merken (Ko-fi stellt neu zu); kr_handle ist dafür idempotent (Ablauf ab Zahlungszeit, „wartet“/Shop eindeutig je message_id).
    $role = '';
    try { require_once __DIR__ . '/kofirole.php'; $role = kr_handle($j); }
    catch (Throwable $e) {
        $db->prepare('DELETE FROM vip_kofi_seen WHERE mid = ?')->execute([$h]);
        audit('Ko-fi: Supporter-Rolle – Fehler', mb_substr($e->getMessage(), 0, 120), 'warn', ['id' => null, 'username' => 'ko-fi']);
        throw $e;
    }
    try { $r = vip_kofi_apply($j); }
    catch (Throwable $e) { $db->prepare('DELETE FROM vip_kofi_seen WHERE mid = ?')->execute([$h]); throw $e; }   // Fehler → Ko-fi darf erneut zustellen (Rolle: gleiche Zahlung = gleicher Ablauf, kein Doppel)
    if ($role !== '' && $r[0] === 200 && !str_starts_with($r[1], 'Shop-Bestellung')) $r[1] .= ' · ' . $role;
    return $r;
}
const VIP_KOFI_SELFTEST = 'GhostNode-Selbsttest';
/** Rohdaten einer Zustellung: Formularfeld „data“ (so sendet Ko-fi), sonst Rohtext (JSON oder „data=…“) */
function vip_kofi_body(array $post, string $raw): string {
    $d = (string)($post['data'] ?? '');
    if ($d !== '') return $d;
    $raw = trim($raw);
    if ($raw === '') return '';
    if ($raw[0] === '{') return $raw;
    parse_str($raw, $p);
    return (string)($p['data'] ?? '');
}
/** Protokoll der letzten Zustellungen (Admin → VIP-Listen → Einstellungen) – nur Zeit, Ergebnis, Art und Name; keine E-Mail, kein Betrag, kein Token */
function vip_kofi_log(int $code, string $msg, string $data = ''): void {
    $j = json_decode($data, true);
    $j = is_array($j) ? $j : [];
    $last = $GLOBALS['__vip_kofi_last'] ?? null;
    unset($GLOBALS['__vip_kofi_last']);
    $own = is_array($last) && $code === 200 && $last['mid'] !== '' && $last['mid'] === (string)($j['message_id'] ?? '');
    $name = $own ? (string)$last['name'] : ($code === 200 && isset($j['from_name']) ? (vip_kofi_vrc_name((string)($j['message'] ?? '')) ?? vip_clean_name((string)$j['from_name'])) : '');
    $log = json_decode(setting('vip_kofi_log', '[]'), true);
    $log = is_array($log) ? $log : [];
    $row = ['t' => time(), 'c' => $code, 'm' => mb_substr($msg, 0, 80), 'y' => mb_substr(vip_clean_name((string)($j['type'] ?? '')), 0, 30), 'n' => mb_substr($name, 0, 64)];
    // Herkunft des Namens (msg/map/kofi), Hash-Schlüssel (kein Klartext der E-Mail) und Ko-fi-Name – für „Name zuordnen“; p = wartet auf Prüfung
    if ($own) $row += ['s' => (string)$last['src'], 'k' => (string)$last['key'], 'f' => (string)$last['fname'], 'p' => !empty($last['pending']) ? 1 : 0];
    array_unshift($log, $row);
    set_setting('vip_kofi_log', json_encode(array_slice($log, 0, 25), JSON_UNESCAPED_UNICODE));
}
function vip_kofi_log_list(): array {
    $l = json_decode(setting('vip_kofi_log', '[]'), true);
    return is_array($l) ? $l : [];
}
/** Ergebnis einer Zustellung in verständlichem Deutsch → [Text, Stufe ok|warn|bad, Hinweis] */
function vip_kofi_status(array $x): array {
    $c = (int)($x['c'] ?? 0);
    $m = (string)($x['m'] ?? '');
    if ($c === 401) return ['falsches Token', 'bad', 'Das Verification Token in Ko-fi und hier ist verschieden – in Ko-fi unter API/Webhooks → Advanced neu kopieren und oben einfügen.'];
    if ($c === 503) return ['Ko-fi nicht eingerichtet', 'bad', 'Oben erst das Verification Token eintragen.'];
    if ($c === 429) return ['zu viele Anfragen', 'warn', 'Kurz warten; Ko-fi stellt später erneut zu.'];
    if ($c >= 500) return ['Serverfehler', 'bad', 'Ko-fi versucht es erneut; bleibt es so, ins Server-Log schauen.'];
    if ($c >= 400) return ['ungültige Zustellung', 'warn', 'Die Daten kamen nicht von Ko-fi oder waren unvollständig.'];
    if (str_starts_with($m, 'Art ignoriert')) return ['Art ignoriert', 'warn', 'Diese Art ist oben nicht angehakt – anhaken, wenn sie übernommen werden soll.'];
    if (str_starts_with($m, 'Keine Ko-fi-Liste')) return ['keine Liste', 'bad', 'Oben „Neue Unterstützer landen in“ wählen – sonst geht nichts in eine Liste.'];
    if (str_starts_with($m, 'Shop-Bestellung')) return ['Shop-Bestellung', 'ok', 'Steht unten unter „🛒 Ko-fi-Shop“ – nicht in der VIP-Liste.'];
    if (str_contains($m, 'Supporter: zur Prüfung vorgemerkt')) return ['Supporter – zur Prüfung vorgemerkt', 'warn', 'Zeitstempel fehlt/unplausibel – unten bei „💖 Supporter-Rolle“ prüfen und freigeben (nur Besitzerin/Superuser).'];
    if (str_contains($m, 'Supporter: wartet auf Verknüpfung')) return ['Supporter – wartet auf Verknüpfung', 'warn', 'Unten bei „💖 Supporter-Rolle“ einem Konto zuordnen (nur Besitzerin/Superuser).'];
    if (str_starts_with($m, 'Schon verarbeitet')) return ['doppelt zugestellt', 'ok', 'Ko-fi hat dieselbe Zahlung zweimal geschickt – nichts zu tun.'];
    if ($m === 'Kein Name.') return ['kein Name', 'warn', 'Anonyme Unterstützung ohne Namen – bei Bedarf von Hand eintragen.'];
    if (str_starts_with($m, 'Selbsttest')) return ['Selbsttest', 'ok', ''];
    if (!empty($x['p'])) return ['wartet auf Prüfung (privat oder „erst prüfen“)', 'warn', 'Unten bei „Wartet auf Prüfung“ mit „✔ Freigeben“ übernehmen.'];
    if (($x['s'] ?? '') === 'kofi') return ['ok – mit Ko-fi-Namen eingetragen', 'ok', 'Kein „vrc: Name“ in der Nachricht gefunden. Stimmt der Name nicht, mit „Name zuordnen“ den VRChat-Namen festlegen.'];
    return ['ok', 'ok', ''];
}
/** Einträge, die auf Freigabe warten (alle Listen) – für die Ko-fi-Übersicht */
function vip_kofi_pending(): array {
    vip_schema();
    return vip_db()->query("SELECT e.id, e.name, e.note, e.created, l.title AS list_title FROM vip_entries e JOIN vip_lists l ON l.id = e.list_id WHERE e.status = 'pending' ORDER BY e.updated DESC, e.id DESC")->fetchAll(PDO::FETCH_ASSOC);
}
/** Was fehlt, damit Ko-fi-Zustellungen in einer Liste landen? → Liste von Hinweisen (leer = alles eingerichtet) */
function vip_kofi_problems(): array {
    $c = vip_kofi_cfg();
    $p = [];
    if (vip_secret('kofi') === '') $p[] = 'Verification Token fehlt (Ko-fi → API/Webhooks → „Advanced“ → Verification Token).';
    if (!$c['list'] || !vip_list($c['list'])) $p[] = 'Keine Liste gewählt, in der neue Unterstützer landen.';
    if (!$c['types']) $p[] = 'Keine Art (Donation, Subscription …) zum Übernehmen angehakt.';
    return $p;
}
/** Selbsttest: schickt eine Test-Zustellung über das Internet an die eigene kofi.php → [ok, Text] (legt keinen Eintrag an) */
function vip_kofi_selftest(): array {
    $tok = vip_secret('kofi');
    if ($tok === '') return [false, 'Erst den Verification Token eintragen.'];
    $url = vip_base_url() . '/kofi.php';
    $body = http_build_query(['data' => json_encode(['verification_token' => $tok, 'message_id' => 'selftest-' . bin2hex(random_bytes(8)), 'type' => VIP_KOFI_SELFTEST, 'from_name' => 'GhostNode'])]);
    [$code, $out] = vip_http('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'User-Agent: GhostNode-Selbsttest'], $body);
    $out = trim(mb_substr((string)$out, 0, 120));
    if ($code === 200 && str_starts_with($out, 'Selbsttest OK')) return [true, 'Selbsttest erfolgreich: ' . $url . ' ist erreichbar und der Token stimmt.'];
    if ($code === 0) return [false, 'Selbsttest: ' . $url . ' war nicht erreichbar (DNS/HTTPS/Firewall?). Ko-fi kann die Adresse dann auch nicht erreichen.'];
    return [false, 'Selbsttest: ' . $url . ' antwortete mit HTTP ' . $code . ($out !== '' ? ' („' . $out . '“)' : '') . '.'];
}
/**
 * Frühere Unterstützer aus dem Ko-fi-Export (CSV, Ko-fi → Payments/Transactions → Export) übernehmen.
 * Spalten werden über die Kopfzeile erkannt (Name: From/Name/Supporter, Art: Type, Datum: Date, Nachricht: Message).
 * Ablauf wie beim Webhook, aber ab dem Datum der Zahlung; schon abgelaufene Zahlungen werden übersprungen.
 * → ['added' => n, 'updated' => n, 'skipped' => n]
 */
function vip_kofi_import_csv(string $csv, int $list_id): array {
    $list = vip_list($list_id);
    if (!$list) throw new InvalidArgumentException('Bitte eine Liste wählen.');
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', str_replace("\r\n", "\n", $csv)) ?? '';
    $lines = array_values(array_filter(explode("\n", $csv), fn($l) => trim($l) !== ''));
    if (count($lines) < 2) throw new InvalidArgumentException('Die CSV braucht eine Kopfzeile und mindestens eine Zeile.');
    $sep = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
    $head = array_map(fn($h) => strtolower(trim((string)$h)), str_getcsv($lines[0], $sep, '"', ''));
    $find = function (array $want) use ($head) { foreach ($head as $i => $h) foreach ($want as $w) if ($h === $w || str_starts_with($h, $w)) return $i; return null; };
    $ci = ['name' => $find(['from', 'name', 'supporter', 'buyer', 'customer']), 'type' => $find(['transactiontype', 'transaction type', 'type']),
           'date' => $find(['datetime', 'date', 'timestamp', 'time']), 'msg' => $find(['message', 'note'])];
    if ($ci['name'] === null) throw new InvalidArgumentException('Keine Namensspalte gefunden (erwartet z. B. „From“ oder „Name“).');
    $c = vip_kofi_cfg();
    $best = [];
    foreach (array_slice($lines, 1, 5000) as $line) {
        $r = str_getcsv($line, $sep, '"', '');
        $msg = $ci['msg'] !== null ? (string)($r[$ci['msg']] ?? '') : '';
        $name = vip_kofi_vrc_name($msg) ?? vip_clean_name((string)($r[$ci['name']] ?? ''));
        if ($name === '' || vip_nkey($name) === 'ko-fi supporter') continue;
        $type = $ci['type'] !== null ? trim((string)($r[$ci['type']] ?? '')) : 'Donation';
        $sub = stripos($type, 'sub') !== false || stripos($type, 'member') !== false;
        $ts = $ci['date'] !== null ? (int)strtotime((string)($r[$ci['date']] ?? '') . ' UTC') : 0;
        if ($ts <= 0 || $ts > time()) $ts = time();
        $exp = $sub ? $ts + $c['sub_days'] * 86400 : ($c['don_days'] === 0 ? 0 : $ts + $c['don_days'] * 86400);
        $k = vip_nkey($name);
        $prev = $best[$k] ?? null;
        $first = $prev ? min($prev['first'], $ts) : $ts;
        if (!$prev || $exp === 0 || ($prev['exp'] !== 0 && $exp > $prev['exp'])) $best[$k] = ['name' => $name, 'exp' => $exp, 'sub' => $sub, 'first' => $first];
        else $best[$k]['first'] = $first;
    }
    $res = ['added' => 0, 'updated' => 0, 'skipped' => 0];
    $GLOBALS['__vip_batch'] = true;
    try {
        foreach ($best as $k => $b) {
            if ($b['exp'] !== 0 && $b['exp'] <= time()) { $res['skipped']++; continue; }
            $st = vip_db()->prepare('SELECT * FROM vip_entries WHERE list_id = ? AND nkey = ?');
            $st->execute([$list_id, $k]);
            $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($old && ((int)$old['expires'] === 0 || ($b['exp'] !== 0 && (int)$old['expires'] >= $b['exp']))) { $res['skipped']++; continue; }
            vip_entry_save($list_id, ['id' => $old ? (int)$old['id'] : 0, 'name' => $old ? (string)$old['name'] : $b['name'], 'grp' => $old ? (string)$old['grp'] : $c['grp'],
                'note' => 'Ko-fi-Import ' . ($b['sub'] ? 'Abo' : 'Unterstützung') . ' · seit ' . date('d.m.Y', $b['first']), 'expires' => $b['exp'],
                'status' => $old ? (string)$old['status'] : 'ok', 'source' => 'kofi', 'created' => $b['first']]);
            $res[$old ? 'updated' : 'added']++;
        }
    } finally { unset($GLOBALS['__vip_batch']); }
    vip_changed();
    return $res;
}
/** Zustellung (Token geprüft, nicht doppelt) in die Ko-fi-Liste übernehmen */
function vip_kofi_apply(array $j): array {
    $db = vip_db();
    $c = vip_kofi_cfg();
    $type = (string)($j['type'] ?? '');
    if ($type === VIP_KOFI_SELFTEST) return [200, 'Selbsttest OK.'];
    if ($type === 'Shop Order') return [200, 'Shop-Bestellung (nicht in der VIP-Liste – Zentrale → VIP-Listen → Einstellungen → 🛒 Shop).'];
    if (!in_array($type, $c['types'], true)) return [200, 'Art ignoriert (' . mb_substr(vip_clean_name($type), 0, 30) . ').'];
    $list = $c['list'] > 0 ? vip_list($c['list']) : null;
    if (!$list) return [200, 'Keine Ko-fi-Liste gewählt.'];
    $vrc = vip_kofi_vrc_name((string)($j['message'] ?? ''));
    $kkey = vip_kofi_key($j);
    $mapped = $vrc === null ? vip_kofi_map_get($kkey) : null;
    $name = $vrc ?? $mapped ?? vip_clean_name((string)($j['from_name'] ?? ''));
    $GLOBALS['__vip_kofi_last'] = ['mid' => (string)($j['message_id'] ?? ''), 'name' => $name, 'src' => $vrc !== null ? 'msg' : ($mapped !== null ? 'map' : 'kofi'), 'key' => $kkey,
        'fname' => mb_substr(vip_clean_name((string)($j['from_name'] ?? '')), 0, 64), 'pending' => false];
    if ($name === '' || vip_nkey($name) === 'ko-fi supporter') return [200, 'Kein Name.'];
    $sub = $type === 'Subscription' || !empty($j['is_subscription_payment']);
    $st = $db->prepare('SELECT * FROM vip_entries WHERE list_id = ? AND nkey = ?');
    $st->execute([(int)$list['id'], vip_nkey($name)]);
    $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    // Ablauf: Abo = ab heute bzw. ab bisherigem Ablauf (der spätere Wert) + X Tage; Einzelzahlung = X Tage oder dauerhaft (0)
    if ($old && (int)$old['expires'] === 0) $exp = 0;
    elseif ($sub) $exp = max(time(), (int)($old['expires'] ?? 0)) + $c['sub_days'] * 86400;
    elseif ($c['don_days'] === 0) $exp = 0;
    else $exp = max(time(), (int)($old['expires'] ?? 0)) + $c['don_days'] * 86400;
    $tier = mb_substr(vip_clean_name((string)($j['tier_name'] ?? '')), 0, 40);
    $private = array_key_exists('is_public', $j) && empty($j['is_public']);
    $status = $old ? (string)$old['status'] : (($c['review'] || $private) ? 'pending' : 'ok');
    $note = 'Ko-fi ' . ($sub ? 'Abo' : $type) . ($tier !== '' ? ' · ' . $tier : '') . ' · ' . date('d.m.Y') . ($vrc !== null ? ' · Name aus Nachricht' : ($mapped !== null ? ' · Name aus Zuordnung' : '')) . ($private && !$old ? ' · privat – bitte prüfen' : '');
    vip_entry_save((int)$list['id'], ['id' => $old ? (int)$old['id'] : 0, 'name' => $name, 'grp' => $old ? (string)$old['grp'] : $c['grp'], 'note' => $note,
        'expires' => $exp, 'status' => $status, 'source' => 'kofi']);
    if ($kkey !== '') $db->prepare("UPDATE vip_entries SET kkey = ? WHERE list_id = ? AND nkey = ? AND source = 'kofi'")->execute([$kkey, (int)$list['id'], vip_nkey($name)]);
    $GLOBALS['__vip_kofi_last']['pending'] = $status === 'pending';
    audit('VIP-Liste: Ko-fi', $name . ' → ' . $list['slug'] . ($status === 'pending' ? ' (wartet auf Prüfung)' : ''), 'info', ['id' => null, 'username' => 'ko-fi']);
    return [200, 'OK'];
}

// ---------- Gist-Spiegel ----------

/** HTTP-Aufruf (für Tests austauschbar: $GLOBALS['__vip_http'] = fn($method, $url, $headers, $body) → [code, body]) */
function vip_http(string $method, string $url, array $headers, ?string $body): array {
    if (isset($GLOBALS['__vip_http']) && is_callable($GLOBALS['__vip_http'])) return ($GLOBALS['__vip_http'])($method, $url, $headers, $body);
    if (!function_exists('curl_init')) return [0, ''];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, is_string($raw) ? $raw : ''];
}
/** Dateien des Gists: <slug>.txt (GRUPPE|Name) und <slug>.names.txt (nur Namen) für alle Listen mit „Gist“ */
function vip_gist_files(): array {
    $files = [];
    foreach (vip_lists() as $l) {
        if (!(int)$l['gist']) continue;
        $files[$l['slug'] . '.txt'] = vip_text($l);
        $files[$l['slug'] . '.names.txt'] = vip_text($l, 'names') !== '' ? vip_text($l, 'names') : "\n";   // GitHub verweigert leere Dateien
    }
    if (!$files) $files['vip-liste.txt'] = "# GhostNode VIP-Liste (noch leer)\n";
    return $files;
}
function vip_gist_raw_url(string $file): string {
    $id = setting('vip_gist_id', ''); $owner = setting('vip_gist_owner', '');
    return $id !== '' && $owner !== '' ? 'https://gist.githubusercontent.com/' . rawurlencode($owner) . '/' . rawurlencode($id) . '/raw/' . rawurlencode($file) : '';
}
/** Nach jeder Änderung: Gist als „geändert“ markieren und (gedrosselt) gleich abgleichen */
function vip_changed(): void {
    set_setting('vip_gist_dirty', '1');
    if (setting('vip_gist_on', '0') === '1' && vip_secret('gist') !== '' && time() - (int)setting('vip_gist_last', '0') >= VIP_GIST_MIN_GAP && empty($GLOBALS['__vip_no_autosync']) && empty($GLOBALS['__vip_batch'])) {
        try { vip_gist_sync(); } catch (Throwable $e) { set_setting('vip_gist_result', 'Fehler: ' . mb_substr($e->getMessage(), 0, 200)); }
    }
}
/**
 * Listen ins Gist schreiben → Ergebnistext. Schreibt nur, wenn sich der Inhalt geändert hat (Hash) oder $force.
 * Legt das Gist beim ersten Mal an (geheim, nicht öffentlich gelistet – die Raw-Adresse funktioniert trotzdem).
 */
function vip_gist_sync(bool $force = false): string {
    vip_schema();
    if (setting('vip_gist_on', '0') !== '1') return 'Gist-Spiegel ist aus.';
    $token = vip_secret('gist');
    if ($token === '') return 'Kein Gist-Token (GN_GIST_TOKEN) – Listen bitte manuell ins Gist kopieren.';
    $files = vip_gist_files();
    $hash = hash('sha256', json_encode($files));
    if (!$force && $hash === setting('vip_gist_hash', '') && setting('vip_gist_id', '') !== '') { set_setting('vip_gist_dirty', '0'); return 'Gist ist aktuell.'; }
    $prev = json_decode(setting('vip_gist_files', '[]'), true) ?: [];
    $payload = [];
    foreach ($files as $n => $content) $payload[$n] = ['content' => $content];
    foreach ($prev as $n) if (is_string($n) && !isset($files[$n])) $payload[$n] = null;   // entfernte Listen löschen
    $headers = ['Accept: application/vnd.github+json', 'Authorization: Bearer ' . $token, 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: GhostNode-VIP', 'Content-Type: application/json'];
    $id = setting('vip_gist_id', '');
    set_setting('vip_gist_last', (string)time());
    if ($id === '') {
        foreach ($payload as $n => $v) if ($v === null) unset($payload[$n]);
        [$code, $raw] = vip_http('POST', 'https://api.github.com/gists', $headers, json_encode(['description' => 'GhostNode VIP-Listen (automatisch)', 'public' => false, 'files' => $payload]));
    } else {
        [$code, $raw] = vip_http('PATCH', 'https://api.github.com/gists/' . rawurlencode($id), $headers, json_encode(['files' => (object)$payload]));
    }
    $j = json_decode((string)$raw, true);
    if (($code !== 200 && $code !== 201) || !is_array($j) || !preg_match('/^[0-9a-f]{20,40}$/i', (string)($j['id'] ?? ''))) {
        $msg = 'GitHub antwortete ' . (int)$code . ($code === 401 ? ' (Token ungültig)' : ($code === 404 ? ' (Gist nicht gefunden oder Token ohne Gist-Recht)' : ''));
        set_setting('vip_gist_result', $msg);
        throw new RuntimeException($msg);
    }
    set_setting('vip_gist_id', (string)$j['id']);
    $owner = (string)($j['owner']['login'] ?? '');
    if (preg_match('/^[A-Za-z0-9-]{1,39}$/', $owner)) set_setting('vip_gist_owner', $owner);
    set_setting('vip_gist_hash', $hash);
    set_setting('vip_gist_files', json_encode(array_keys($files)));
    set_setting('vip_gist_dirty', '0');
    $r = 'Gist ' . ($id === '' ? 'angelegt' : 'aktualisiert') . ' (' . count($files) . ' Dateien) · ' . date('d.m. H:i');
    set_setting('vip_gist_result', $r);
    return $r;
}
/** Aufgabenplaner: abgleichen, wenn sich etwas geändert hat – auch durch abgelaufene Einträge (Hash-Vergleich) */
function vip_task(): string {
    if (setting('vip_gist_on', '0') !== '1') return 'Gist-Spiegel aus';
    return vip_gist_sync();
}
