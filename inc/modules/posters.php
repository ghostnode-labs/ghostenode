<?php
/**
 * VRChat-Poster: feste Bild-Adressen („Slots“) für Welten – das Bild dahinter lässt sich jederzeit tauschen.
 *
 *  - Beliebig viele Slots, je Slot beliebig viele Bilder (Verlauf, Rotation, Zeitplan).
 *  - Hochladen: im Browser (Drag & Drop, Einfügen, mehrere Dateien), per Bildlink (einmalig oder „live“ neu laden),
 *    per FTP (Eingangsordner je Slot) und per Schnittstelle (Token, z. B. ShareX/curl).
 *  - Öffentliche Adresse: p.php/<slug>.png – liefert das aktuelle Bild (für VRChat-Bildlader, Videoplayer-Poster …).
 *  - Rechte: global über Rollen (posters.view/upload/edit/manage) und je Slot bzw. je Bild für einzelne Benutzer.
 *    Gäste sehen nur öffentliche Slots/Bilder (nur ansehen).
 */
require_once __DIR__ . '/../core/common.php';
require_once __DIR__ . '/../core/auth.php';

const PS_LEVELS = ['none' => 0, 'view' => 1, 'upload' => 2, 'edit' => 3, 'manage' => 4];
const PS_LEVEL_LABEL = ['view' => '👁 Ansehen', 'upload' => '⬆ Hochladen', 'edit' => '✎ Bearbeiten', 'manage' => '👑 Verwalten'];
const PS_VIS = ['public' => '🌍 Öffentlich (auch Gäste)', 'users' => '🔑 Angemeldete mit Poster-Recht', 'private' => '🔒 Nur freigegebene Benutzer'];
const PS_MODES = ['fixed' => '📌 Festes Bild', 'rotate' => '🔁 Rotation', 'schedule' => '🗓 Nach Zeitplan'];
const PS_FITS = ['none' => 'Original (max. Größe)', 'contain' => 'Einpassen (Rand in Hintergrundfarbe)', 'cover' => 'Füllen (zuschneiden)', 'stretch' => 'Strecken'];
const PS_TYPES = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_GIF => 'image/gif', IMAGETYPE_WEBP => 'image/webp'];

function ps_db(): Db { return db_get('posters'); }

function ps_migrate(PDO $db): void {
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 1) {
        $db->exec("
            CREATE TABLE IF NOT EXISTS slots (
                id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL DEFAULT '', folder TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '',
                owner INTEGER NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, visibility TEXT NOT NULL DEFAULT 'users', mode TEXT NOT NULL DEFAULT 'fixed', interval_min INTEGER NOT NULL DEFAULT 60,
                fit TEXT NOT NULL DEFAULT 'none', tw INTEGER NOT NULL DEFAULT 0, th INTEGER NOT NULL DEFAULT 0, bg TEXT NOT NULL DEFAULT '#000000', format TEXT NOT NULL DEFAULT 'png',
                active_image INTEGER NOT NULL DEFAULT 0, fallback_image INTEGER NOT NULL DEFAULT 0, token_hash TEXT NOT NULL DEFAULT '', cache_s INTEGER NOT NULL DEFAULT 60,
                hits INTEGER NOT NULL DEFAULT 0, last_hit INTEGER NOT NULL DEFAULT 0, sort INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, updated INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS images (
                id INTEGER PRIMARY KEY AUTOINCREMENT, slot_id INTEGER NOT NULL, file TEXT NOT NULL, mime TEXT NOT NULL, w INTEGER NOT NULL, h INTEGER NOT NULL, size INTEGER NOT NULL,
                sha1 TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'upload', source_url TEXT NOT NULL DEFAULT '', live INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL DEFAULT '',
                owner INTEGER NOT NULL DEFAULT 0, visibility TEXT NOT NULL DEFAULT 'inherit', enabled INTEGER NOT NULL DEFAULT 1, sort INTEGER NOT NULL DEFAULT 0,
                start_at INTEGER NOT NULL DEFAULT 0, end_at INTEGER NOT NULL DEFAULT 0, fetched INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS idx_ps_images_slot ON images(slot_id);
            CREATE TABLE IF NOT EXISTS slot_acl (slot_id INTEGER NOT NULL, user_id INTEGER NOT NULL, level TEXT NOT NULL, PRIMARY KEY (slot_id, user_id));
            CREATE TABLE IF NOT EXISTS image_acl (image_id INTEGER NOT NULL, user_id INTEGER NOT NULL, level TEXT NOT NULL, PRIMARY KEY (image_id, user_id));
            CREATE TABLE IF NOT EXISTS hits (slot_id INTEGER NOT NULL, day TEXT NOT NULL, n INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (slot_id, day));
            CREATE TABLE IF NOT EXISTS log (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, user_id INTEGER NOT NULL DEFAULT 0, slot_id INTEGER NOT NULL DEFAULT 0, action TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '');
            CREATE INDEX IF NOT EXISTS idx_ps_log_slot ON log(slot_id);
            PRAGMA user_version = 1;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 2) {
        // 9.3 Poster 2.0: Abrufe aus VRChat/Unity je Tag, Abrufe der festen Adressen ?i=N, Freigaben für Gruppen (Rolle der Webseite oder Nexus-Club)
        $cols = db_columns($db, 'hits');
        if (!in_array('vrc', $cols, true)) $db->exec('ALTER TABLE hits ADD COLUMN vrc INTEGER NOT NULL DEFAULT 0');
        $db->exec("
            CREATE TABLE IF NOT EXISTS hits_idx (slot_id INTEGER NOT NULL, day TEXT NOT NULL, idx INTEGER NOT NULL, n INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (slot_id, day, idx));
            CREATE TABLE IF NOT EXISTS slot_group_acl (slot_id INTEGER NOT NULL, kind TEXT NOT NULL, ref INTEGER NOT NULL, level TEXT NOT NULL, created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (slot_id, kind, ref));
            PRAGMA user_version = 2;
        ");
    }
}

// ---------- Einstellungen (Admin → 🖼 Poster) ----------
function ps_cfg(): array {
    return [
        'max_mb'     => max(1, min(100, (int)setting('ps_max_mb', '15'))),        // je Datei
        'max_dim'    => max(256, min(8192, (int)setting('ps_max_dim', '2048'))),  // VRChat lädt höchstens 2048 × 2048
        'quota_mb'   => max(0, (int)setting('ps_quota_mb', '500')),               // je Benutzer, 0 = unbegrenzt
        'ftp'        => setting('ps_ftp', '1') === '1',
        'links'      => setting('ps_links', '1') === '1',
        'live_min'   => max(5, (int)setting('ps_live_min', '30')),                // Bildlinks „live“ neu laden
        'keep'       => max(0, (int)setting('ps_keep', '0')),                     // alte Bilder je Slot behalten (0 = alle)
        'public_url' => rtrim(setting('ps_public_url', ''), '/'),                 // z. B. https://example.org (leer = automatisch)
        'groups'     => setting('ps_groups', '1') === '1',                        // 9.3: Freigaben für Rollen / Nexus-Clubs
        'group_cap'  => setting('ps_group_cap', '0') === '1',                     // 9.3: Gruppen-Freigaben durch Poster-Rollenrechte begrenzen
    ];
}

// ---------- Pfade ----------
function ps_dir(string $sub = ''): string {
    $d = DATA_DIR . '/uploads/posters' . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($d)) @mkdir($d, 0755, true);
    return $d;
}
/** FTP-Eingang: Ordner je Slot. Liegt im (gesperrten) data-Ordner – per FTP erreichbar, aus dem Web nicht. */
function ps_inbox(string $slug): string { return ps_dir('inbox') . '/' . $slug; }
function ps_inbox_rel(string $slug): string { return ltrim(str_replace(APP_ROOT, '', ps_inbox($slug)), '/'); }

function ps_base_url(): string {
    $c = ps_cfg();
    if ($c['public_url'] !== '') return $c['public_url'];
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}
function ps_public_url(array $slot, ?int $idx = null): string {
    return ps_base_url() . '/p.php/' . rawurlencode($slot['slug']) . '.' . ($slot['format'] === 'jpg' ? 'jpg' : 'png') . ($idx !== null ? '?i=' . $idx : '');
}

// ---------- Rechte ----------
/** Angemeldetes Konto – oder, solange ps_act_as() läuft (App-Anbindung über client.php, 9.9), das Konto des Geräte-Tokens */
function ps_user(): ?array { return $GLOBALS['__ps_acting'] ?? current_user(); }
/** Funktion für ein ausdrücklich übergebenes Konto ausführen: alle Rechteprüfungen dieses Moduls (ps_can, ps_need_slot …) gelten dann für genau dieses Konto */
function ps_act_as(array $user, callable $fn) {
    $had = array_key_exists('__ps_acting', $GLOBALS); $old = $GLOBALS['__ps_acting'] ?? null;
    $GLOBALS['__ps_acting'] = $user;
    try { return $fn(); } finally { if ($had) $GLOBALS['__ps_acting'] = $old; else unset($GLOBALS['__ps_acting']); }
}
function ps_uid(): int { $u = ps_user(); return $u ? (int)$u['id'] : 0; }

/** Wirksame Stufe eines Benutzers für einen Slot: none|view|upload|edit|manage */
function ps_slot_level(array $slot, ?array $user = null): string {
    $user = $user ?? ps_user();
    $vis = $slot['visibility'];
    if (!$user) return $vis === 'public' ? 'view' : 'none';
    $perms = $user['permissions'] ?? [];
    if (in_array('posters.manage', $perms, true)) return 'manage';
    $uid = (int)$user['id'];
    $lvl = 'none';
    if ((int)$slot['owner'] === $uid) $lvl = 'manage';
    else {
        $st = ps_db()->prepare('SELECT level FROM slot_acl WHERE slot_id = ? AND user_id = ?');
        $st->execute([(int)$slot['id'], $uid]);
        $a = (string)$st->fetchColumn();
        if (isset(PS_LEVELS[$a])) $lvl = $a;
        if (PS_LEVELS[$lvl] < 1 && ($vis === 'public' || ($vis === 'users' && in_array('posters.view', $perms, true)))) $lvl = 'view';
    }
    // Rollenrechte begrenzen: ohne „Hochladen“ höchstens ansehen, ohne „Bearbeiten“ höchstens hochladen
    $cap = in_array('posters.edit', $perms, true) ? 4 : (in_array('posters.upload', $perms, true) ? 2 : (in_array('posters.view', $perms, true) || $vis === 'public' ? 1 : 0));
    if ($lvl === 'manage' && $cap >= 3) return 'manage';
    $n = min(PS_LEVELS[$lvl], $cap);
    // 9.3: Freigabe für eine Gruppe (Rolle / Nexus-Club) – höchstens „Bearbeiten“; begrenzt durch die Rollenrechte nur, wenn der Admin das so einstellt
    $g = ps_group_level($slot, $user);
    if ($g > 0) $n = max($n, ps_cfg()['group_cap'] ? min($g, $cap) : $g);
    return (string)array_search($n, PS_LEVELS, true);
}
function ps_can(array $slot, string $need, ?array $user = null): bool { return PS_LEVELS[ps_slot_level($slot, $user)] >= PS_LEVELS[$need]; }

/** Darf der Benutzer dieses Bild sehen / bearbeiten? (Bild-Sichtbarkeit + Freigaben je Bild) */
function ps_image_level(array $img, array $slot, ?array $user = null): string {
    $user = $user ?? ps_user();
    $sl = ps_slot_level($slot, $user);
    $vis = $img['visibility'] === 'inherit' ? $slot['visibility'] : $img['visibility'];
    $acl = '';
    if ($user) {
        $st = ps_db()->prepare('SELECT level FROM image_acl WHERE image_id = ? AND user_id = ?');
        $st->execute([(int)$img['id'], (int)$user['id']]);
        $acl = (string)$st->fetchColumn();
    }
    if (PS_LEVELS[$sl] >= PS_LEVELS['edit']) return 'edit';
    if ($acl === 'edit' && $user && in_array('posters.upload', $user['permissions'], true)) return 'edit';
    if ($user && (int)$img['owner'] === (int)$user['id'] && PS_LEVELS[$sl] >= PS_LEVELS['upload']) return 'edit';   // eigene Uploads
    $see = $vis === 'public' || ($vis === 'users' && $user && in_array('posters.view', $user['permissions'], true)) || $acl !== '' || (PS_LEVELS[$sl] >= 2 && $vis !== 'private')
        || ($vis === 'users' && ps_group_level($slot, $user) >= 1);   // 9.3: über eine Gruppe freigegeben
    if ($vis === 'private' && PS_LEVELS[$sl] < 3 && $acl === '' && !($user && (int)$img['owner'] === (int)$user['id'])) $see = false;
    if (!$user && $vis !== 'public') $see = false;
    return $see ? 'view' : 'none';
}

function ps_log(int $slot, string $action, string $detail = ''): void {
    ps_db()->prepare('INSERT INTO log (ts, user_id, slot_id, action, detail) VALUES (?, ?, ?, ?, ?)')->execute([time(), ps_uid(), $slot, $action, mb_substr($detail, 0, 300)]);
}

// ---------- Slots ----------
function ps_slug_ok(string $s): bool { return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{2,47}$/', $s); }
function ps_new_slug(): string { return substr(strtolower(rtrim(strtr(base64_encode(random_bytes(9)), '+/', 'ab'), '=')), 0, 10); }

function ps_slot(int $id): ?array {
    $st = ps_db()->prepare('SELECT * FROM slots WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}
function ps_slot_by_slug(string $slug): ?array {
    $st = ps_db()->prepare('SELECT * FROM slots WHERE slug = ?');
    $st->execute([strtolower($slug)]);
    return $st->fetch() ?: null;
}
function ps_need_slot(int $id, string $need): array {
    $s = ps_slot($id);
    if (!$s || !ps_can($s, 'view')) throw new InvalidArgumentException('Slot nicht gefunden.');
    if (!ps_can($s, $need)) throw new InvalidArgumentException('Dafür fehlt dir das Recht in diesem Slot (' . (PS_LEVEL_LABEL[$need] ?? $need) . ').');
    return $s;
}

/** wie ps_need_slot, aber für einen ausdrücklich übergebenen Benutzer (Kalender/Statistik, Tests) */
function ps_need_slot_for(int $id, string $need, ?array $user): array {
    $s = ps_slot($id);
    if (!$s || !ps_can($s, 'view', $user)) throw new InvalidArgumentException('Slot nicht gefunden.');
    if (!ps_can($s, $need, $user)) throw new InvalidArgumentException('Dafür fehlt dir das Recht in diesem Slot (' . (PS_LEVEL_LABEL[$need] ?? $need) . ').');
    return $s;
}

function ps_slot_create(array $in): array {
    if (!in_array('posters.upload', (array)(ps_user()['permissions'] ?? []), true)) throw new InvalidArgumentException('Neue Slots brauchen das Recht „Poster hochladen“.');
    $slug = strtolower(trim((string)($in['slug'] ?? '')));
    if ($slug === '') $slug = ps_new_slug();
    if (!ps_slug_ok($slug)) throw new InvalidArgumentException('Adresse: 3–48 Zeichen, nur a–z, 0–9, - und _.');
    if (ps_slot_by_slug($slug)) throw new InvalidArgumentException('Diese Adresse ist schon vergeben.');
    $t = time();
    ps_db()->prepare('INSERT INTO slots (slug, title, folder, owner, visibility, created, updated, sort) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$slug, mb_substr(trim((string)($in['title'] ?? '')) ?: 'Poster ' . $slug, 0, 80), mb_substr(trim((string)($in['folder'] ?? '')), 0, 40), ps_uid(),
                   isset(PS_VIS[$in['visibility'] ?? '']) ? $in['visibility'] : 'users', $t, $t, $t]);
    $s = ps_slot_by_slug($slug);
    if (ps_cfg()['ftp']) @mkdir(ps_inbox($slug), 0755, true);
    ps_log((int)$s['id'], 'Slot angelegt', $slug);
    audit('Poster-Slot angelegt', $slug);
    return $s;
}

function ps_slot_save(int $id, array $in): array {
    $s = ps_need_slot($id, 'edit');
    $upd = [];
    if (isset($in['title'])) $upd['title'] = mb_substr(trim((string)$in['title']), 0, 80) ?: $s['title'];
    if (isset($in['folder'])) $upd['folder'] = mb_substr(trim((string)$in['folder']), 0, 40);
    if (isset($in['note'])) $upd['note'] = mb_substr(trim((string)$in['note']), 0, 500);
    if (isset($in['enabled'])) $upd['enabled'] = $in['enabled'] === '1' || $in['enabled'] === true ? 1 : 0;
    if (isset($in['visibility']) && isset(PS_VIS[$in['visibility']])) $upd['visibility'] = $in['visibility'];
    if (isset($in['mode']) && isset(PS_MODES[$in['mode']])) $upd['mode'] = $in['mode'];
    if (isset($in['interval_min'])) $upd['interval_min'] = max(1, min(10080, (int)$in['interval_min']));
    if (isset($in['fit']) && isset(PS_FITS[$in['fit']])) $upd['fit'] = $in['fit'];
    $max = ps_cfg()['max_dim'];
    if (isset($in['tw'])) $upd['tw'] = max(0, min($max, (int)$in['tw']));
    if (isset($in['th'])) $upd['th'] = max(0, min($max, (int)$in['th']));
    if (isset($in['bg']) && preg_match('/^#[0-9a-f]{6}$/i', (string)$in['bg'])) $upd['bg'] = strtolower($in['bg']);
    if (isset($in['format'])) $upd['format'] = $in['format'] === 'jpg' ? 'jpg' : 'png';
    if (isset($in['cache_s'])) $upd['cache_s'] = max(0, min(86400, (int)$in['cache_s']));
    if (isset($in['fallback_image'])) $upd['fallback_image'] = ps_own_image($id, (int)$in['fallback_image']);
    if (isset($in['slug']) && strtolower(trim((string)$in['slug'])) !== $s['slug']) {   // „Poster-URL ändern“
        $new = strtolower(trim((string)$in['slug']));
        if (!ps_slug_ok($new)) throw new InvalidArgumentException('Adresse: 3–48 Zeichen, nur a–z, 0–9, - und _.');
        if (ps_slot_by_slug($new)) throw new InvalidArgumentException('Diese Adresse ist schon vergeben.');
        if (is_dir(ps_inbox($s['slug']))) @rename(ps_inbox($s['slug']), ps_inbox($new));
        $upd['slug'] = $new;
        ps_log($id, 'Adresse geändert', $s['slug'] . ' → ' . $new);
    }
    if (!$upd) return $s;
    $upd['updated'] = time();
    $sql = implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($upd)));
    ps_db()->prepare('UPDATE slots SET ' . $sql . ' WHERE id = ?')->execute(array_merge(array_values($upd), [$id]));
    ps_cache_clear($id);
    ps_log($id, 'Einstellungen gespeichert', implode(', ', array_diff(array_keys($upd), ['updated'])));
    return ps_slot($id);
}
function ps_own_image(int $slot, int $img): int {
    if ($img <= 0) return 0;
    $st = ps_db()->prepare('SELECT id FROM images WHERE id = ? AND slot_id = ?');
    $st->execute([$img, $slot]);
    return (int)$st->fetchColumn();
}

function ps_slot_delete(int $id): void {
    $s = ps_need_slot($id, 'manage');
    $st = ps_db()->prepare('SELECT * FROM images WHERE slot_id = ?');
    $st->execute([$id]);
    foreach ($st->fetchAll() as $img) ps_image_unlink($img);
    foreach (['images WHERE slot_id', 'slot_acl WHERE slot_id', 'slot_group_acl WHERE slot_id', 'hits WHERE slot_id', 'hits_idx WHERE slot_id', 'slots WHERE id'] as $t) ps_db()->prepare('DELETE FROM ' . $t . ' = ?')->execute([$id]);
    ps_db()->prepare('DELETE FROM image_acl WHERE image_id NOT IN (SELECT id FROM images)')->execute();
    if (is_dir(ps_inbox($s['slug']))) { foreach (glob(ps_inbox($s['slug']) . '/*') ?: [] as $f) @unlink($f); @rmdir(ps_inbox($s['slug'])); }
    ps_cache_clear($id);
    ps_log($id, 'Slot gelöscht', $s['slug']);
    audit('Poster-Slot gelöscht', $s['slug']);
}

/** Neuer Token für die Upload-Schnittstelle – wird nur einmal angezeigt, gespeichert ist nur der Hash. */
function ps_token_new(int $id): string {
    ps_need_slot($id, 'edit');
    $t = 'ps_' . bin2hex(random_bytes(20));
    ps_db()->prepare('UPDATE slots SET token_hash = ? WHERE id = ?')->execute([hash('sha256', $t), $id]);
    ps_log($id, 'Upload-Token erneuert');
    return $t;
}
function ps_token_slot(string $slug, string $token): ?array {
    $s = ps_slot_by_slug($slug);
    if (!$s || $s['token_hash'] === '' || !hash_equals($s['token_hash'], hash('sha256', $token))) return null;
    return $s;
}

// ---------- Bilder speichern ----------
function ps_used_bytes(int $uid): int {
    $st = ps_db()->prepare('SELECT COALESCE(SUM(size), 0) FROM images WHERE owner = ?');
    $st->execute([$uid]);
    return (int)$st->fetchColumn();
}

/** Bilddaten prüfen, neu kodieren (entfernt Metadaten/versteckte Inhalte) und als Bild des Slots speichern. */
function ps_image_add(array $slot, string $bytes, string $source, array $meta = []): array {
    $c = ps_cfg();
    if (strlen($bytes) > $c['max_mb'] * 1048576) throw new InvalidArgumentException('Datei zu groß (max. ' . $c['max_mb'] . ' MB).');
    $info = @getimagesizefromstring($bytes);
    if (!$info || !isset(PS_TYPES[$info[2]])) throw new InvalidArgumentException('Nur PNG, JPG, WebP oder GIF.');
    if ($info[0] < 8 || $info[1] < 8 || $info[0] > 16384 || $info[1] > 16384) throw new InvalidArgumentException('Ungültige Bildgröße.');
    $owner = (int)($meta['owner'] ?? ps_uid());
    if ($c['quota_mb'] > 0 && $owner && ps_used_bytes($owner) + strlen($bytes) > $c['quota_mb'] * 1048576) throw new InvalidArgumentException('Dein Speicher ist voll (' . $c['quota_mb'] . ' MB) – lösche alte Bilder.');
    [$data, $mime, $w, $h] = ps_reencode($bytes, $info, $c['max_dim']);
    $sha = sha1($data);
    if (empty($meta['replace'])) {   // gleiche Datei im selben Slot nicht doppelt
        $st = ps_db()->prepare('SELECT * FROM images WHERE slot_id = ? AND sha1 = ?');
        $st->execute([(int)$slot['id'], $sha]);
        if ($dup = $st->fetch()) return $dup + ['duplicate' => true];
    }
    $file = bin2hex(random_bytes(12));
    if (file_put_contents(ps_dir('img') . '/' . $file, $data) === false) throw new RuntimeException('Bild konnte nicht gespeichert werden.');
    if (!empty($meta['replace'])) {   // „live“-Bildlink: Datei ersetzen, Eintrag bleibt
        $old = $meta['replace'];
        @unlink(ps_dir('img') . '/' . $old['file']);
        ps_db()->prepare('UPDATE images SET file = ?, mime = ?, w = ?, h = ?, size = ?, sha1 = ?, fetched = ? WHERE id = ?')->execute([$file, $mime, $w, $h, strlen($data), $sha, time(), (int)$old['id']]);
        ps_cache_clear((int)$slot['id']);
        return ps_image((int)$old['id']);
    }
    $sort = (int)ps_db()->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM images WHERE slot_id = ' . (int)$slot['id'])->fetchColumn();
    ps_db()->prepare('INSERT INTO images (slot_id, file, mime, w, h, size, sha1, source, source_url, live, title, owner, sort, fetched, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$slot['id'], $file, $mime, $w, $h, strlen($data), $sha, $source, (string)($meta['url'] ?? ''), !empty($meta['live']) ? 1 : 0,
                   mb_substr((string)($meta['title'] ?? ''), 0, 120), $owner, $sort, $source === 'url' ? time() : 0, time()]);
    $id = (int)ps_db()->lastInsertId();
    $img = ps_image($id);
    if (!empty($meta['activate']) || (int)$slot['active_image'] === 0) ps_db()->prepare('UPDATE slots SET active_image = ?, updated = ? WHERE id = ?')->execute([$id, time(), (int)$slot['id']]);
    ps_cache_clear((int)$slot['id']);
    ps_log((int)$slot['id'], 'Bild hinzugefügt', $source . ' · ' . $w . '×' . $h . ($img['title'] !== '' ? ' · ' . $img['title'] : ''));
    ps_trim((int)$slot['id']);
    return $img;
}

function ps_reencode(string $bytes, array $info, int $max): array {
    $mime = PS_TYPES[$info[2]]; $w = $info[0]; $h = $info[1];
    if (!function_exists('imagecreatefromstring') || $mime === 'image/gif' && $w <= $max && $h <= $max) return [$bytes, $mime, $w, $h];   // animierte GIFs unverändert
    $im = @imagecreatefromstring($bytes);
    if (!$im) throw new InvalidArgumentException('Bild ist beschädigt.');
    if ($w > $max || $h > $max) {
        $f = $max / max($w, $h);
        $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false); imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($im); $im = $dst; $w = $nw; $h = $nh;
    } else { imagealphablending($im, false); imagesavealpha($im, true); }
    ob_start();
    if ($mime === 'image/jpeg') { imagejpeg($im, null, 92); } else { imagepng($im, null, 6); $mime = 'image/png'; }
    $data = (string)ob_get_clean();
    imagedestroy($im);
    return [$data, $mime, $w, $h];
}

/** Alte Bilder über der eingestellten Anzahl entfernen (aktive, Ersatz- und geplante Bilder bleiben). */
function ps_trim(int $slot): void {
    $keep = ps_cfg()['keep'];
    if ($keep <= 0) return;
    $s = ps_slot($slot);
    $st = ps_db()->prepare('SELECT * FROM images WHERE slot_id = ? ORDER BY created DESC');
    $st->execute([$slot]);
    $n = 0;
    foreach ($st->fetchAll() as $img) {
        $n++;
        if ($n <= $keep || (int)$img['id'] === (int)$s['active_image'] || (int)$img['id'] === (int)$s['fallback_image'] || (int)$img['end_at'] > time()) continue;
        ps_image_unlink($img);
        ps_db()->prepare('DELETE FROM images WHERE id = ?')->execute([(int)$img['id']]);
    }
}

function ps_image(int $id): ?array {
    $st = ps_db()->prepare('SELECT * FROM images WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}
function ps_image_unlink(array $img): void { @unlink(ps_dir('img') . '/' . $img['file']); }

/** Hochgeladene Dateien (Browser): mehrere auf einmal */
function ps_upload_files(array $slot, array $files, array $meta = []): array {
    $out = []; $err = [];
    $list = [];
    if (isset($files['name']) && is_array($files['name'])) { foreach ($files['name'] as $i => $n) $list[] = ['name' => $n, 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]]; }
    elseif (isset($files['name'])) $list[] = $files;
    foreach ($list as $f) {
        try {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new InvalidArgumentException('Upload fehlgeschlagen (Code ' . (int)$f['error'] . ').');
            $out[] = ps_image_add($slot, (string)file_get_contents($f['tmp_name']), $meta['source'] ?? 'upload', $meta + ['title' => pathinfo((string)$f['name'], PATHINFO_FILENAME)]);
        } catch (Throwable $e) { $err[] = $f['name'] . ': ' . $e->getMessage(); }
    }
    return ['images' => $out, 'errors' => $err];
}

// ---------- Bildlink ----------
// 9.4: Abruf über den gemeinsamen SSRF-Schutz (inc/core/netguard.php: A+AAAA geprüft, IP festgenagelt, jede Weiterleitung neu geprüft)
function ps_net_opts(): array { return ['allow_local' => getenv('PS_ALLOW_LOCAL') === '1', 'ports' => getenv('PS_ALLOW_LOCAL') === '1' ? [] : NET_PORTS]; }   // allow_local nur für Tests
function ps_url_allowed(string $url): bool {
    require_once __DIR__ . '/../core/netguard.php';
    if (!preg_match('#^https?://#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
    return net_url_ok($url, ps_net_opts());
}
function ps_fetch(string $url): string {
    require_once __DIR__ . '/../core/netguard.php';
    if (!ps_url_allowed($url)) throw new InvalidArgumentException('Diese Adresse ist nicht erlaubt (nur öffentliche http(s)-Adressen).');
    $max = ps_cfg()['max_mb'] * 1048576;
    $r = net_fetch($url, ps_net_opts() + ['max' => $max, 'timeout' => 40, 'connect' => 10, 'redirects' => 4, 'agent' => 'GhostNode-Poster/1.0', 'headers' => ['Accept: image/*']]);
    if ($r['error'] === 'Antwort zu groß.') throw new InvalidArgumentException('Bild zu groß (max. ' . ps_cfg()['max_mb'] . ' MB).');
    if ($r['error'] === 'Zu viele Weiterleitungen.') throw new RuntimeException('Zu viele Weiterleitungen.');
    if ($r['code'] === 0 && $r['error'] !== '' && stripos($r['error'], 'erlaubt') !== false) throw new InvalidArgumentException('Diese Adresse ist nicht erlaubt (nur öffentliche http(s)-Adressen).');
    if ((int)$r['code'] !== 200 || $r['body'] === '') throw new RuntimeException('Bild konnte nicht geladen werden (HTTP ' . (int)$r['code'] . ').');
    return (string)$r['body'];
}
function ps_add_url(array $slot, string $url, bool $live, bool $activate): array {
    if (!ps_cfg()['links']) throw new InvalidArgumentException('Bildlinks sind in den Admin-Einstellungen ausgeschaltet.');
    $url = trim($url);
    return ps_image_add($slot, ps_fetch($url), 'url', ['url' => $url, 'live' => $live, 'activate' => $activate, 'title' => basename((string)parse_url($url, PHP_URL_PATH))]);
}

/** „Live“-Bildlinks neu laden (Aufgabe) – nur wenn sich das Bild geändert hat */
function ps_refresh_live(int $limit = 20): int {
    $c = ps_cfg();
    $st = ps_db()->prepare('SELECT * FROM images WHERE live = 1 AND fetched < ? ORDER BY fetched LIMIT ' . (int)$limit);
    $st->execute([time() - $c['live_min'] * 60]);
    $n = 0;
    foreach ($st->fetchAll() as $img) {
        $s = ps_slot((int)$img['slot_id']);
        if (!$s) continue;
        try {
            $bytes = ps_fetch($img['source_url']);
            $info = @getimagesizefromstring($bytes);
            if (!$info || !isset(PS_TYPES[$info[2]])) throw new RuntimeException('kein Bild');
            [$data] = ps_reencode($bytes, $info, $c['max_dim']);
            if (sha1($data) !== $img['sha1']) { ps_image_add($s, $bytes, 'url', ['replace' => $img, 'owner' => (int)$img['owner']]); ps_log((int)$s['id'], 'Live-Bild aktualisiert', $img['source_url']); $n++; }
            else ps_db()->prepare('UPDATE images SET fetched = ? WHERE id = ?')->execute([time(), (int)$img['id']]);
        } catch (Throwable $e) {
            ps_db()->prepare('UPDATE images SET fetched = ? WHERE id = ?')->execute([time(), (int)$img['id']]);
            ps_log((int)$s['id'], 'Live-Bild fehlgeschlagen', $e->getMessage());
        }
    }
    return $n;
}

// ---------- FTP-Eingang ----------
/** Neue Dateien aus den Eingangsordnern übernehmen (erst wenn sie 20 s nicht mehr verändert wurden – Upload fertig). */
function ps_ftp_import(?int $only_slot = null): array {
    if (!ps_cfg()['ftp']) return ['n' => 0, 'errors' => []];
    $n = 0; $err = [];
    $slots = $only_slot ? [ps_slot($only_slot)] : ps_db()->query('SELECT * FROM slots')->fetchAll();
    foreach (array_filter($slots) as $s) {
        $dir = ps_inbox($s['slug']);
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); continue; }
        $files = glob($dir . '/*.{png,PNG,jpg,JPG,jpeg,JPEG,webp,WEBP,gif,GIF}', GLOB_BRACE) ?: [];
        usort($files, fn($a, $b) => filemtime($a) <=> filemtime($b));
        foreach ($files as $f) {
            if (time() - filemtime($f) < 20 && !getenv('PS_FTP_NOW')) continue;
            try {
                ps_image_add($s, (string)file_get_contents($f), 'ftp', ['owner' => (int)$s['owner'], 'activate' => true, 'title' => pathinfo($f, PATHINFO_FILENAME)]);
                $n++;
            } catch (Throwable $e) { $err[] = $s['slug'] . '/' . basename($f) . ': ' . $e->getMessage(); }
            @unlink($f);
        }
    }
    return ['n' => $n, 'errors' => $err];
}

// ---------- Auswahl & Auslieferung ----------
/** Bilder, die gerade gezeigt werden dürfen (aktiv und im Zeitfenster), nach Reihenfolge */
function ps_live_images(int $slot): array {
    $t = time();
    $st = ps_db()->prepare('SELECT * FROM images WHERE slot_id = ? AND enabled = 1 AND (start_at = 0 OR start_at <= ?) AND (end_at = 0 OR end_at > ?) ORDER BY sort, id');
    $st->execute([$slot, $t, $t]);
    return $st->fetchAll();
}
/** Welches Bild liefert der Slot jetzt? ($idx = festes Bild Nr. idx der Liste, z. B. für mehrere Poster aus einem Slot) */
function ps_pick(array $s, ?int $idx = null): ?array {
    $list = ps_live_images((int)$s['id']);
    if ($idx !== null) return $list[$idx] ?? null;
    $pick = null;
    if ($s['mode'] === 'rotate' && $list) $pick = $list[intdiv(time(), max(60, (int)$s['interval_min'] * 60)) % count($list)];
    elseif ($s['mode'] === 'schedule') { foreach ($list as $i) if ((int)$i['start_at'] > 0 && (!$pick || (int)$i['start_at'] > (int)$pick['start_at'])) $pick = $i; }
    if (!$pick) foreach ($list as $i) if ((int)$i['id'] === (int)$s['active_image']) $pick = $i;
    if (!$pick && $s['mode'] !== 'fixed' && $list) $pick = $list[0];
    if (!$pick && (int)$s['fallback_image']) $pick = ps_image((int)$s['fallback_image']);
    if (!$pick && $list) $pick = $list[0];
    return $pick;
}

function ps_cache_clear(int $slot): void { foreach (glob(ps_dir('cache') . '/' . $slot . '_*') ?: [] as $f) @unlink($f); }

/** Bild für den Slot aufbereiten (Zielgröße, Einpassen/Füllen, Format) – Ergebnis wird zwischengespeichert. */
function ps_render(array $s, array $img): array {
    $fmt = $s['format'] === 'jpg' ? 'jpg' : 'png';
    $src = ps_dir('img') . '/' . $img['file'];
    $plain = ((int)$s['tw'] === 0 && (int)$s['th'] === 0) || $s['fit'] === 'none';
    if ($plain && (($fmt === 'png' && $img['mime'] === 'image/png') || ($fmt === 'jpg' && $img['mime'] === 'image/jpeg') || !function_exists('imagecreatefromstring'))) return [$src, $img['mime']];
    $key = $s['id'] . '_' . $img['id'] . '_' . substr(sha1($img['sha1'] . '|' . $s['fit'] . '|' . $s['tw'] . '|' . $s['th'] . '|' . $s['bg'] . '|' . $fmt), 0, 16) . '.' . $fmt;
    $out = ps_dir('cache') . '/' . $key;
    $mime = $fmt === 'jpg' ? 'image/jpeg' : 'image/png';
    if (is_file($out)) return [$out, $mime];
    $im = @imagecreatefromstring((string)file_get_contents($src));
    if (!$im) return [$src, $img['mime']];
    $w = imagesx($im); $h = imagesy($im);
    $tw = (int)$s['tw'] ?: (int)round($w * ((int)$s['th'] / max(1, $h)));
    $th = (int)$s['th'] ?: (int)round($h * ((int)$s['tw'] / max(1, $w)));
    if ($plain) { $tw = $w; $th = $h; }
    $dst = imagecreatetruecolor(max(1, $tw), max(1, $th));
    [$r, $g, $b] = sscanf($s['bg'], '#%02x%02x%02x');
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, $fmt === 'png' && $s['fit'] === 'contain' && strtolower($s['bg']) === '#000000' ? imagecolorallocatealpha($dst, 0, 0, 0, 127) : imagecolorallocate($dst, $r, $g, $b));
    imagealphablending($dst, true);
    if ($plain || $s['fit'] === 'stretch') imagecopyresampled($dst, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
    elseif ($s['fit'] === 'contain') { $f = min($tw / $w, $th / $h); $nw = (int)round($w * $f); $nh = (int)round($h * $f); imagecopyresampled($dst, $im, intdiv($tw - $nw, 2), intdiv($th - $nh, 2), 0, 0, $nw, $nh, $w, $h); }
    else { $f = max($tw / $w, $th / $h); $cw = (int)round($tw / $f); $ch = (int)round($th / $f); imagecopyresampled($dst, $im, 0, 0, intdiv($w - $cw, 2), intdiv($h - $ch, 2), $tw, $th, $cw, $ch); }
    if ($fmt === 'jpg') imagejpeg($dst, $out, 90); else imagepng($dst, $out, 6);
    imagedestroy($im); imagedestroy($dst);
    return [$out, $mime];
}

/** Texte der Platzhalter (englisch, weil international in VRChat gezeigt) */
const PS_PLACEHOLDER = [
    'empty' => ['COMING SOON', 'No image has been added to this poster yet.', 'Please check back later.'],
    'off'   => ['IMAGE UNAVAILABLE', 'This image is currently not available.', 'Please check back later.'],
];
/** Schrift für Platzhalter: eine vorhandene Systemschrift (fett), sonst die eingebaute GD-Pixelschrift */
function ps_font(): ?string {
    static $f = false;
    if ($f !== false) return $f;
    foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
              '/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf', '/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf', '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf'] as $c)
        if (is_readable($c)) return $f = $c;
    return $f = null;
}
/**
 * Platzhalter-Bild für einen Slot ohne Bild ('empty') oder ausgeschaltet ('off') → [Datei, MIME] oder null (ohne GD).
 * Größe/Format wie der Slot (Zielbreite/-höhe, sonst 1024×1024), im GhostNode-Look; wird im Cache-Ordner abgelegt.
 */
function ps_placeholder(array $s, string $kind): ?array {
    if (!function_exists('imagecreatetruecolor') || !isset(PS_PLACEHOLDER[$kind])) return null;
    $tw = (int)$s['tw']; $th = (int)$s['th'];
    if ($tw <= 0 && $th <= 0) { $tw = $th = 1024; } elseif ($tw <= 0) { $tw = $th; } elseif ($th <= 0) { $th = $tw; }
    $tw = max(64, min(2048, $tw)); $th = max(64, min(2048, $th));
    $fmt = $s['format'] === 'jpg' ? 'jpg' : 'png';
    $font = ps_font();
    $out = ps_dir('cache') . '/ph2_' . $kind . '_' . $tw . 'x' . $th . ($font ? '_t' : '_g') . '.' . $fmt;
    $mime = $fmt === 'jpg' ? 'image/jpeg' : 'image/png';
    if (is_file($out)) return [$out, $mime];
    $im = imagecreatetruecolor($tw, $th);
    $acc = $kind === 'off' ? [255, 85, 85] : [56, 213, 230];
    // Hintergrund: dunkler Verlauf + feines Raster
    for ($y = 0; $y < $th; $y++) {
        $f = $y / max(1, $th - 1);
        imageline($im, 0, $y, $tw, $y, imagecolorallocate($im, (int)(6 + 8 * $f), (int)(9 + 12 * $f), (int)(14 + 18 * $f)));
    }
    $grid = imagecolorallocatealpha($im, $acc[0], $acc[1], $acc[2], 118);
    $step = max(16, (int)round(min($tw, $th) / 24));
    for ($x = 0; $x < $tw; $x += $step) imageline($im, $x, 0, $x, $th, $grid);
    for ($y = 0; $y < $th; $y += $step) imageline($im, 0, $y, $tw, $y, $grid);
    // Rahmen mit abgeschrägter Ecke
    $m = (int)round(min($tw, $th) * 0.05); $cut = (int)round(min($tw, $th) * 0.06);
    $c = imagecolorallocate($im, $acc[0], $acc[1], $acc[2]);
    imagesetthickness($im, max(2, (int)round(min($tw, $th) / 220)));
    imagepolygon($im, [$m, $m, $tw - $m - $cut, $m, $tw - $m, $m + $cut, $tw - $m, $th - $m, $m, $th - $m], $c);
    $white = imagecolorallocate($im, 235, 245, 250); $muted = imagecolorallocate($im, 140, 160, 175); $gold = imagecolorallocate($im, 243, 194, 98);
    [$t1, $t2, $t3] = PS_PLACEHOLDER[$kind];
    $u = min($tw, $th);
    $lines = [[$kind === 'off' ? '!' : '?', $c, $u * 0.16], [$t1, $white, $u * 0.075], [$t2, $muted, $u * 0.036], [$t3, $muted, $u * 0.036], ['GHOSTNODE · POSTER', $gold, $u * 0.026]];
    $gaps = [0.05, 0.05, 0.02, 0.08];
    if ($font) {
        // Schriftgröße verkleinern, bis jede Zeile in den Rahmen passt
        $maxw = $tw - 2 * $m - 2 * $cut;
        $box = function (string $t, float $sz) use ($font) { $b = imagettfbbox($sz, 0, $font, $t); return [abs($b[2] - $b[0]), abs($b[7] - $b[1])]; };
        foreach ($lines as &$l) { while ($box($l[0], $l[2])[0] > $maxw && $l[2] > 6) $l[2] *= 0.92; } unset($l);
        $lines[2][2] = $lines[3][2] = min($lines[2][2], $lines[3][2]);   // beide Hinweiszeilen gleich groß
        $hs = array_map(fn($l) => $box($l[0], $l[2])[1], $lines);
        $total = array_sum($hs) + $u * array_sum($gaps);
        $y = ($th - $total) / 2;
        foreach ($lines as $i => [$t, $col, $sz]) {
            $y += $hs[$i];
            imagettftext($im, $sz, 0, (int)round(($tw - $box($t, $sz)[0]) / 2), (int)round($y), $col, $font, $t);
            $y += $u * ($gaps[$i] ?? 0);
        }
    } else {
        // ohne Systemschrift: GD-Pixelschrift klein zeichnen und vergrößern
        $y = (int)($th * 0.3);
        foreach ($lines as $i => [$t, $col, $sz]) {
            $t = str_replace('·', '-', $t);
            $sw = imagefontwidth(5) * strlen($t); $sh = imagefontheight(5);
            $tmp = imagecreatetruecolor($sw, $sh);
            imagefill($tmp, 0, 0, imagecolorallocate($tmp, 0, 0, 0)); imagecolortransparent($tmp, imagecolorallocate($tmp, 0, 0, 0));
            $rgb = imagecolorsforindex($im, $col);
            imagestring($tmp, 5, 0, 0, $t, imagecolorallocate($tmp, $rgb['red'], $rgb['green'], $rgb['blue']));
            $k = max(1, min((int)floor(($tw - 2 * $m - 2 * $cut) / max(1, $sw)), (int)round($sz / $sh * 1.4)));
            imagecopyresized($im, $tmp, (int)(($tw - $sw * $k) / 2), $y, 0, 0, $sw * $k, $sh * $k, $sw, $sh);
            imagedestroy($tmp);
            $y += $sh * $k + (int)($u * ($gaps[$i] ?? 0));
        }
    }
    $fmt === 'jpg' ? imagejpeg($im, $out, 90) : imagepng($im, $out, 6);
    imagedestroy($im);
    return is_file($out) ? [$out, $mime] : null;
}

/** Öffentliche Auslieferung (p.php) – für VRChat, Browser & Co. */
function ps_serve(string $slug, ?int $idx = null): void {
    $s = ps_slot_by_slug($slug);
    if (!$s) { http_response_code(404); header('Cache-Control: no-store'); exit('Poster nicht gefunden.'); }
    // ausgeschaltet bzw. noch leer: Platzhalter-Bild (englisch, für VRChat-Besucher) statt Fehler – die Welt zeigt dann einen Hinweis statt nichts
    $img = (int)$s['enabled'] ? ps_pick($s, $idx) : null;
    if (!$img || !is_file(ps_dir('img') . '/' . $img['file'])) {
        $ph = ps_placeholder($s, (int)$s['enabled'] ? 'empty' : 'off');
        if (!$ph) { http_response_code(404); header('Cache-Control: max-age=30'); exit((int)$s['enabled'] ? 'Noch kein Bild.' : 'Poster nicht verfügbar.'); }
        [$file, $mime] = $ph;
        header('X-Poster-State: ' . ((int)$s['enabled'] ? 'empty' : 'off'));
        header('Content-Type: ' . $mime);
        header('Access-Control-Allow-Origin: *');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=60');
        header('Content-Length: ' . filesize($file));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($file);
        exit;
    }
    [$file, $mime] = ps_render($s, $img);
    $etag = '"' . substr(sha1($file . filemtime($file)), 0, 20) . '"';
    ps_count((int)$s['id'], $idx);
    header('Content-Type: ' . $mime);
    header('Access-Control-Allow-Origin: *');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'");
    header('Cache-Control: public, max-age=' . (int)$s['cache_s']);
    header('ETag: ' . $etag);
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
    header('Content-Length: ' . filesize($file));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($file);
    exit;
}

/** Kommt der Abruf aus VRChat (Unity-Bildlader)? Nur am Programm-Kennzeichen erkannt – nichts davon wird gespeichert. */
function ps_is_vrc_agent(string $ua): bool { return (bool)preg_match('/UnityPlayer|UnityWebRequest|VRChat/i', $ua); }
/**
 * Abruf zählen (je Tag) – billig: ein Upsert je Zähler, kein Join, keine IP, kein Benutzer-Agent gespeichert.
 * $idx = feste Adresse ?i=N (eigener Zähler, nur wenn benutzt).
 */
function ps_count(int $slot, ?int $idx = null, ?string $ua = null): void {
    try {
        $db = ps_db();
        $day = date('Y-m-d');
        $vrc = ps_is_vrc_agent($ua ?? (string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ? 1 : 0;
        $db->prepare('UPDATE slots SET hits = hits + 1, last_hit = ? WHERE id = ?')->execute([time(), $slot]);
        $db->prepare('INSERT INTO hits (slot_id, day, n, vrc) VALUES (?, ?, 1, ?) ON CONFLICT (slot_id, day) DO UPDATE SET n = n + 1, vrc = vrc + ' . $vrc)->execute([$slot, $day, $vrc]);
        if ($idx !== null && $idx < 1000) $db->prepare('INSERT INTO hits_idx (slot_id, day, idx, n) VALUES (?, ?, ?, 1) ON CONFLICT (slot_id, day, idx) DO UPDATE SET n = n + 1')->execute([$slot, $day, $idx]);
    } catch (Throwable $e) { /* Zählen ist unwichtig */ }
}

/** Vorschau im Dashboard (Rechte je Bild beachten) */
function ps_thumb(int $id): void {
    $img = ps_image($id);
    $s = $img ? ps_slot((int)$img['slot_id']) : null;
    if (!$img || !$s || ps_image_level($img, $s) === 'none') { http_response_code(404); exit; }
    $f = ps_dir('img') . '/' . $img['file'];
    if (!is_file($f)) { http_response_code(404); exit; }
    header('Content-Type: ' . $img['mime']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

// ---------- Listen fürs Dashboard ----------
function ps_slot_public(array $s, ?array $user = null): array {
    $lvl = ps_slot_level($s, $user);
    $cur = ps_pick($s);
    $o = ['id' => (int)$s['id'], 'slug' => $s['slug'], 'title' => $s['title'], 'folder' => $s['folder'], 'note' => $s['note'], 'enabled' => (int)$s['enabled'], 'visibility' => $s['visibility'],
          'mode' => $s['mode'], 'interval_min' => (int)$s['interval_min'], 'fit' => $s['fit'], 'tw' => (int)$s['tw'], 'th' => (int)$s['th'], 'bg' => $s['bg'], 'format' => $s['format'],
          'cache_s' => (int)$s['cache_s'], 'active_image' => (int)$s['active_image'], 'fallback_image' => (int)$s['fallback_image'], 'hits' => (int)$s['hits'], 'last_hit' => (int)$s['last_hit'],
          'updated' => (int)$s['updated'], 'url' => ps_public_url($s), 'level' => $lvl, 'current' => $cur && ps_image_level($cur, $s, $user) !== 'none' ? (int)$cur['id'] : 0,
          'has_token' => $s['token_hash'] !== '', 'own' => $user && (int)$s['owner'] === (int)$user['id']];
    if ($user) { $o['owner_name'] = ps_user_name((int)$s['owner']); }
    if (PS_LEVELS[$lvl] >= PS_LEVELS['upload'] && ps_cfg()['ftp']) $o['ftp'] = ps_inbox_rel($s['slug']);
    return $o;
}
function ps_user_name(int $id): string {
    static $c = [];
    if (!isset($c[$id])) { $st = site_db()->prepare("SELECT CASE WHEN display_name <> '' THEN display_name ELSE username END FROM users WHERE id = ?"); $st->execute([$id]); $c[$id] = (string)($st->fetchColumn() ?: '–'); }
    return $c[$id];
}
function ps_slots_visible(): array {
    $u = ps_user();
    $out = [];
    foreach (ps_db()->query('SELECT * FROM slots ORDER BY folder, sort, id')->fetchAll() as $s) if (ps_can($s, 'view', $u)) $out[] = ps_slot_public($s, $u);
    return $out;
}
function ps_images_visible(array $s): array {
    $u = ps_user();
    $st = ps_db()->prepare('SELECT * FROM images WHERE slot_id = ? ORDER BY sort, id');
    $st->execute([(int)$s['id']]);
    $out = [];
    $t = time();
    foreach ($st->fetchAll() as $i) {
        $lv = ps_image_level($i, $s, $u);
        if ($lv === 'none') continue;
        $o = ['id' => (int)$i['id'], 'title' => $i['title'], 'w' => (int)$i['w'], 'h' => (int)$i['h'], 'size' => (int)$i['size'], 'mime' => $i['mime'], 'enabled' => (int)$i['enabled'],
              'visibility' => $i['visibility'], 'start_at' => (int)$i['start_at'], 'end_at' => (int)$i['end_at'], 'created' => (int)$i['created'], 'level' => $lv,
              'live_now' => (int)$i['enabled'] && (!$i['start_at'] || $i['start_at'] <= $t) && (!$i['end_at'] || $i['end_at'] > $t)];
        if ($u) { $o += ['source' => $i['source'], 'live' => (int)$i['live'], 'owner_name' => ps_user_name((int)$i['owner'])]; if ($lv === 'edit') $o['source_url'] = $i['source_url']; }
        $out[] = $o;
    }
    return $out;
}

/** Bild bearbeiten (Titel, aktiv, Sichtbarkeit, Zeitfenster) */
function ps_image_save(int $id, array $in): array {
    $img = ps_image($id);
    $s = $img ? ps_slot((int)$img['slot_id']) : null;
    if (!$img || !$s || ps_image_level($img, $s) !== 'edit') throw new InvalidArgumentException('Dieses Bild darfst du nicht bearbeiten.');
    $upd = [];
    if (isset($in['title'])) $upd['title'] = mb_substr(trim((string)$in['title']), 0, 120);
    if (isset($in['enabled'])) $upd['enabled'] = $in['enabled'] === '1' ? 1 : 0;
    if (isset($in['visibility']) && ($in['visibility'] === 'inherit' || isset(PS_VIS[$in['visibility']]))) $upd['visibility'] = $in['visibility'];
    if (isset($in['start_at'])) $upd['start_at'] = $in['start_at'] === '' ? 0 : max(0, (int)strtotime((string)$in['start_at']));
    if (isset($in['end_at'])) $upd['end_at'] = $in['end_at'] === '' ? 0 : max(0, (int)strtotime((string)$in['end_at']));
    if (isset($in['live'])) $upd['live'] = $in['live'] === '1' && $img['source_url'] !== '' ? 1 : 0;
    if ($upd) {
        ps_db()->prepare('UPDATE images SET ' . implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($upd))) . ' WHERE id = ?')->execute(array_merge(array_values($upd), [$id]));
        ps_cache_clear((int)$s['id']);
        ps_log((int)$s['id'], 'Bild bearbeitet', '#' . $id . ' ' . implode(', ', array_keys($upd)));
    }
    return ps_image($id);
}
function ps_image_delete(int $id): void {
    $img = ps_image($id);
    $s = $img ? ps_slot((int)$img['slot_id']) : null;
    if (!$img || !$s || ps_image_level($img, $s) !== 'edit') throw new InvalidArgumentException('Dieses Bild darfst du nicht löschen.');
    ps_image_unlink($img);
    ps_db()->prepare('DELETE FROM images WHERE id = ?')->execute([$id]);
    ps_db()->prepare('DELETE FROM image_acl WHERE image_id = ?')->execute([$id]);
    foreach (['active_image', 'fallback_image'] as $k) if ((int)$s[$k] === $id) ps_db()->prepare('UPDATE slots SET ' . $k . ' = 0 WHERE id = ?')->execute([(int)$s['id']]);
    ps_cache_clear((int)$s['id']);
    ps_log((int)$s['id'], 'Bild gelöscht', '#' . $id . ' ' . $img['title']);
}
function ps_activate(int $slot, int $img): void {
    $s = ps_need_slot($slot, 'edit');
    if (!ps_own_image($slot, $img)) throw new InvalidArgumentException('Bild gehört nicht zu diesem Slot.');
    ps_db()->prepare('UPDATE slots SET active_image = ?, updated = ? WHERE id = ?')->execute([$img, time(), $slot]);
    ps_cache_clear($slot);
    ps_log($slot, 'Aktives Bild gewechselt', '#' . $img);
}
function ps_reorder(int $slot, array $ids): void {
    ps_need_slot($slot, 'edit');
    $q = ps_db()->prepare('UPDATE images SET sort = ? WHERE id = ? AND slot_id = ?');
    foreach (array_values($ids) as $i => $id) $q->execute([$i + 1, (int)$id, $slot]);
    ps_log($slot, 'Reihenfolge geändert');
}
function ps_move_image(int $id, int $to): void {
    $img = ps_image($id);
    $s = $img ? ps_slot((int)$img['slot_id']) : null;
    if (!$img || !$s || ps_image_level($img, $s) !== 'edit') throw new InvalidArgumentException('Dieses Bild darfst du nicht verschieben.');
    ps_need_slot($to, 'upload');
    ps_db()->prepare('UPDATE images SET slot_id = ? WHERE id = ?')->execute([$to, $id]);
    foreach (['active_image', 'fallback_image'] as $k) if ((int)$s[$k] === $id) ps_db()->prepare('UPDATE slots SET ' . $k . ' = 0 WHERE id = ?')->execute([(int)$s['id']]);
    ps_cache_clear((int)$s['id']); ps_cache_clear($to);
    ps_log((int)$s['id'], 'Bild verschoben', '#' . $id . ' → Slot ' . $to);
}

// ---------- Freigaben ----------
function ps_users_list(): array { return site_db()->query("SELECT id, username, display_name FROM users WHERE active = 1 ORDER BY username")->fetchAll(); }
function ps_acl(int $slot): array {
    ps_need_slot($slot, 'manage');
    $st = ps_db()->prepare('SELECT user_id, level FROM slot_acl WHERE slot_id = ?');
    $st->execute([$slot]);
    return array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'name' => ps_user_name((int)$r['user_id']), 'level' => $r['level']], $st->fetchAll());
}
function ps_acl_set(int $slot, int $user, string $level): void {
    $s = ps_need_slot($slot, 'manage');
    if ($user === (int)$s['owner']) throw new InvalidArgumentException('Der Besitzer hat immer alle Rechte.');
    if (!user_load($user)) throw new InvalidArgumentException('Benutzer nicht gefunden.');
    if ($level === 'none') ps_db()->prepare('DELETE FROM slot_acl WHERE slot_id = ? AND user_id = ?')->execute([$slot, $user]);
    elseif (isset(PS_LEVEL_LABEL[$level])) {
        ps_db()->prepare('DELETE FROM slot_acl WHERE slot_id = ? AND user_id = ?')->execute([$slot, $user]);
        ps_db()->prepare('INSERT INTO slot_acl (slot_id, user_id, level) VALUES (?, ?, ?)')->execute([$slot, $user, $level]);
    } else throw new InvalidArgumentException('Unbekannte Stufe.');
    ps_log($slot, 'Freigabe', ps_user_name($user) . ': ' . $level);
}
function ps_owner_set(int $slot, int $user): void {
    ps_need_slot($slot, 'manage');
    if (!user_load($user)) throw new InvalidArgumentException('Benutzer nicht gefunden.');
    ps_db()->prepare('UPDATE slots SET owner = ? WHERE id = ?')->execute([$user, $slot]);
    ps_db()->prepare('DELETE FROM slot_acl WHERE slot_id = ? AND user_id = ?')->execute([$slot, $user]);
    ps_log($slot, 'Besitzer geändert', ps_user_name($user));
}
function ps_image_acl(int $img): array {
    $i = ps_image($img); $s = $i ? ps_slot((int)$i['slot_id']) : null;
    if (!$i || !$s || !ps_can($s, 'edit')) throw new InvalidArgumentException('Keine Berechtigung.');
    $st = ps_db()->prepare('SELECT user_id, level FROM image_acl WHERE image_id = ?');
    $st->execute([$img]);
    return array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'name' => ps_user_name((int)$r['user_id']), 'level' => $r['level']], $st->fetchAll());
}
function ps_image_acl_set(int $img, int $user, string $level): void {
    $i = ps_image($img); $s = $i ? ps_slot((int)$i['slot_id']) : null;
    if (!$i || !$s || !ps_can($s, 'edit')) throw new InvalidArgumentException('Keine Berechtigung.');
    if (!user_load($user)) throw new InvalidArgumentException('Benutzer nicht gefunden.');
    ps_db()->prepare('DELETE FROM image_acl WHERE image_id = ? AND user_id = ?')->execute([$img, $user]);
    if (in_array($level, ['view', 'edit'], true)) ps_db()->prepare('INSERT INTO image_acl (image_id, user_id, level) VALUES (?, ?, ?)')->execute([$img, $user, $level]);
    ps_log((int)$s['id'], 'Bild-Freigabe', '#' . $img . ' ' . ps_user_name($user) . ': ' . $level);
}

function ps_hits(int $slot, int $days = 30): array {
    $st = ps_db()->prepare('SELECT day, n, vrc FROM hits WHERE slot_id = ? AND day >= ? ORDER BY day');
    $st->execute([$slot, date('Y-m-d', time() - $days * 86400)]);
    return $st->fetchAll();
}
function ps_log_list(int $slot): array {
    $st = ps_db()->prepare('SELECT ts, user_id, action, detail FROM log WHERE slot_id = ? ORDER BY id DESC LIMIT 100');
    $st->execute([$slot]);
    return array_map(fn($r) => ['ts' => (int)$r['ts'], 'user' => $r['user_id'] ? ps_user_name((int)$r['user_id']) : 'System', 'action' => $r['action'], 'detail' => $r['detail']], $st->fetchAll());
}

/** Aufgabe (cron.php / Aufgabenplaner): FTP-Eingang übernehmen + Live-Bildlinks neu laden */
function ps_task(): string {
    $f = ps_ftp_import();
    $l = ps_refresh_live(30);
    ps_prune_hits();
    return $f['n'] . ' per FTP übernommen' . ($f['errors'] ? ' (' . count($f['errors']) . ' Fehler)' : '') . ' · ' . $l . ' Live-Bilder aktualisiert';
}

/** 9.3: Zähler der festen Adressen ?i=N nur so lange behalten, wie die Statistik sie zeigt (90 Tage); Tageszähler „hits“ bleiben wie bisher */
function ps_prune_hits(): int {
    try { $st = ps_db()->prepare('DELETE FROM hits_idx WHERE day < ?'); $st->execute([date('Y-m-d', time() - 91 * 86400)]); return $st->rowCount(); }
    catch (Throwable $e) { return 0; }
}

/** Übersicht für die Admin-Zentrale */
function ps_stats(): array {
    $db = ps_db();
    return ['slots' => (int)$db->query('SELECT COUNT(*) FROM slots')->fetchColumn(), 'images' => (int)$db->query('SELECT COUNT(*) FROM images')->fetchColumn(),
            'bytes' => (int)$db->query('SELECT COALESCE(SUM(size), 0) FROM images')->fetchColumn(), 'hits' => (int)$db->query('SELECT COALESCE(SUM(hits), 0) FROM slots')->fetchColumn(),
            'live' => (int)$db->query('SELECT COUNT(*) FROM images WHERE live = 1')->fetchColumn()];
}

// ---------- 9.3: Freigaben für Gruppen (Rolle der Webseite oder Nexus-Club) ----------
const PS_GROUP_KINDS = ['role' => '🎭 Rolle', 'club' => '🏠 Nexus-Club'];
const PS_GROUP_LEVELS = ['view' => '👁 Ansehen', 'upload' => '⬆ Hochladen', 'edit' => '✎ Bearbeiten'];   // nie „Verwalten“ über Gruppen

/** Aktive, nicht-18+ Nexus-Clubs, in denen das Konto (über die verbundene VRChat-ID) Mitglied ist → [club_id => Name] */
function ps_user_clubs(int $uid): array {
    static $c = [];
    if (isset($c[$uid])) return $c[$uid];
    $c[$uid] = [];
    if ($uid <= 0) return [];
    try {
        $vdb = db_get('vrchat');
        $tables = db_tables($vdb);
        if (!in_array('accounts', $tables, true) || !in_array('club_members', $tables, true)) return [];
        $st = $vdb->prepare('SELECT vrc_id FROM accounts WHERE user_id = ?');
        $st->execute([$uid]);
        $vid = (string)$st->fetchColumn();
        $st->closeCursor();
        if ($vid === '') return [];
        $adult = in_array('adult', db_columns($vdb, 'clubs'), true);
        $st = $vdb->prepare("SELECT c.id, c.name FROM club_members m JOIN clubs c ON c.id = m.club_id WHERE m.vrc_id IN (?, ?) AND m.status = 'active' AND c.status = 'active'" . ($adult ? ' AND c.adult = 0' : ''));
        $st->execute([$vid, strtolower($vid)]);
        foreach ($st->fetchAll() as $r) $c[$uid][(int)$r['id']] = (string)$r['name'];
    } catch (Throwable $e) { /* ohne Nexus-Module: keine Clubs */ }
    return $c[$uid];
}
/** Club für eine Freigabe: existiert, aktiv, nie 18+ */
function ps_club_ok(int $id): ?array {
    try {
        $vdb = db_get('vrchat');
        if (!in_array('clubs', db_tables($vdb), true)) return null;
        $adult = in_array('adult', db_columns($vdb, 'clubs'), true);
        $st = $vdb->prepare("SELECT id, name, listed FROM clubs WHERE id = ? AND status = 'active'" . ($adult ? ' AND adult = 0' : ''));
        $st->execute([$id]);
        return $st->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}
function ps_group_rows(int $slot): array {
    if (!array_key_exists($slot, $GLOBALS['__ps_gacl'] ?? [])) {
        $st = ps_db()->prepare('SELECT kind, ref, level FROM slot_group_acl WHERE slot_id = ?');
        $st->execute([$slot]);
        $GLOBALS['__ps_gacl'][$slot] = $st->fetchAll();
    }
    return $GLOBALS['__ps_gacl'][$slot];
}
/** Höchste Stufe (0–3), die der Benutzer über Gruppen-Freigaben in diesem Slot hat */
function ps_group_level(array $slot, ?array $user): int {
    if (!$user || !ps_cfg()['groups']) return 0;
    $rows = ps_group_rows((int)$slot['id']);
    if (!$rows) return 0;
    $best = 0;
    foreach ($rows as $r) {
        if (!isset(PS_GROUP_LEVELS[$r['level']])) continue;
        $hit = $r['kind'] === 'role' ? in_array((int)$r['ref'], $user['role_ids'] ?? [(int)($user['role_id'] ?? 0)], true) : ($r['kind'] === 'club' && isset(ps_user_clubs((int)$user['id'])[(int)$r['ref']]));
        if ($hit) $best = max($best, PS_LEVELS[$r['level']]);
    }
    return min($best, PS_LEVELS['edit']);
}
function ps_group_name(string $kind, int $ref): string {
    if ($kind === 'role') { $st = site_db()->prepare('SELECT name FROM roles WHERE id = ?'); $st->execute([$ref]); return (string)($st->fetchColumn() ?: 'Rolle #' . $ref); }
    $c = ps_club_ok($ref);
    return $c ? (string)$c['name'] : 'Club #' . $ref . ' (nicht verfügbar)';
}
function ps_group_acl(int $slot): array {
    ps_need_slot($slot, 'manage');
    return array_map(fn($r) => ['kind' => $r['kind'], 'ref' => (int)$r['ref'], 'level' => $r['level'], 'name' => ps_group_name($r['kind'], (int)$r['ref'])], ps_group_rows($slot));
}
/** Auswahl für „Mit Gruppe teilen“: alle Rollen; Clubs = eigene Clubs (mit „alle Slots verwalten“ auch alle gelisteten) – nie 18+ */
function ps_group_options(?array $user = null): array {
    $user = $user ?? ps_user();
    $roles = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name']], site_db()->query('SELECT id, name FROM roles ORDER BY name')->fetchAll());
    $clubs = $user ? ps_user_clubs((int)$user['id']) : [];
    if ($user && in_array('posters.manage', $user['permissions'] ?? [], true)) {
        try {
            $vdb = db_get('vrchat');
            if (in_array('clubs', db_tables($vdb), true)) {
                $adult = in_array('adult', db_columns($vdb, 'clubs'), true);
                foreach ($vdb->query("SELECT id, name FROM clubs WHERE status = 'active' AND listed = 1" . ($adult ? ' AND adult = 0' : '') . ' ORDER BY name LIMIT 500')->fetchAll() as $r) $clubs[(int)$r['id']] = (string)$r['name'];
            }
        } catch (Throwable $e) { /* egal */ }
    }
    asort($clubs, SORT_NATURAL | SORT_FLAG_CASE);
    return ['roles' => $roles, 'clubs' => array_map(fn($id, $n) => ['id' => $id, 'name' => $n], array_keys($clubs), array_values($clubs)), 'on' => ps_cfg()['groups']];
}
function ps_group_set(int $slot, string $kind, int $ref, string $level): void {
    ps_need_slot($slot, 'manage');
    if (!ps_cfg()['groups']) throw new InvalidArgumentException('Gruppen-Freigaben sind in den Admin-Einstellungen ausgeschaltet.');
    if (!isset(PS_GROUP_KINDS[$kind])) throw new InvalidArgumentException('Unbekannte Gruppenart.');
    if ($level !== 'none' && !isset(PS_GROUP_LEVELS[$level])) throw new InvalidArgumentException('Gruppen bekommen höchstens „Bearbeiten“.');
    if ($level !== 'none') {
        if ($kind === 'role') { $st = site_db()->prepare('SELECT id FROM roles WHERE id = ?'); $st->execute([$ref]); if (!$st->fetchColumn()) throw new InvalidArgumentException('Rolle nicht gefunden.'); }
        else {
            if (!ps_club_ok($ref)) throw new InvalidArgumentException('Club nicht gefunden.');
            $u = ps_user();
            if (!in_array('posters.manage', $u['permissions'] ?? [], true) && !isset(ps_user_clubs((int)$u['id'])[$ref])) throw new InvalidArgumentException('Teilen kannst du nur mit Clubs, in denen du Mitglied bist.');
        }
    }
    ps_db()->prepare('DELETE FROM slot_group_acl WHERE slot_id = ? AND kind = ? AND ref = ?')->execute([$slot, $kind, $ref]);
    if ($level !== 'none') ps_db()->prepare('INSERT INTO slot_group_acl (slot_id, kind, ref, level, created) VALUES (?, ?, ?, ?, ?)')->execute([$slot, $kind, $ref, $level, time()]);
    unset($GLOBALS['__ps_gacl'][$slot]);
    ps_log($slot, 'Gruppen-Freigabe', (PS_GROUP_KINDS[$kind]) . ' ' . ps_group_name($kind, $ref) . ': ' . $level);
}

// ---------- 9.3: Zeitplan-Kalender ----------
/**
 * Geplante Bilder (mit „Zeigen ab“ oder „Zeigen bis“) im Zeitraum [$from, $to) aus allen sichtbaren Slots, dazu Konflikte:
 *  - Modus „Nach Zeitplan“: überlappende Zeitfenster zweier aktiver Bilder → in der Überschneidung gewinnt das spätere „Zeigen ab“.
 *  - Modus „Festes Bild“: Zeitfenster begrenzen nur (Hinweis), Modus „Rotation“: Überschneidungen teilen sich die Rotation (kein Konflikt).
 */
function ps_schedule(int $from, int $to, int $only_slot = 0, ?array $user = null): array {
    if ($to <= $from || $to - $from > 100 * 86400) throw new InvalidArgumentException('Zeitraum ungültig (höchstens 100 Tage).');
    $u = $user ?? ps_user();
    $items = []; $conf = []; $slots = [];
    $q = $only_slot ? [ps_need_slot_for($only_slot, 'view', $u)] : ps_db()->query('SELECT * FROM slots ORDER BY folder, title, id')->fetchAll();
    foreach ($q as $s) {
        $lvl = ps_slot_level($s, $u);
        if (PS_LEVELS[$lvl] < 1) continue;
        $st = ps_db()->prepare('SELECT * FROM images WHERE slot_id = ? AND (start_at > 0 OR end_at > 0) AND (start_at = 0 OR start_at < ?) AND (end_at = 0 OR end_at > ?) ORDER BY start_at, id');
        $st->execute([(int)$s['id'], $to, $from]);
        $mine = [];
        foreach ($st->fetchAll() as $i) {
            $il = ps_image_level($i, $s, $u);
            if ($il === 'none') continue;
            $mine[] = $i;
            $items[] = ['id' => (int)$i['id'], 'slot' => (int)$s['id'], 'title' => $i['title'] !== '' ? $i['title'] : 'Bild ' . $i['id'], 'start' => (int)$i['start_at'], 'end' => (int)$i['end_at'],
                        'enabled' => (int)$i['enabled'], 'edit' => $il === 'edit'];
        }
        $slots[] = ['id' => (int)$s['id'], 'title' => $s['title'], 'mode' => $s['mode'], 'level' => $lvl, 'folder' => $s['folder']];
        $on = array_values(array_filter($mine, fn($i) => (int)$i['enabled']));
        if ($s['mode'] === 'fixed' && $on) $conf[] = ['slot' => (int)$s['id'], 'type' => 'mode', 'text' => 'Modus „Festes Bild“: Zeitfenster wirken nur als Begrenzung – für einen Zeitplan den Modus „Nach Zeitplan“ wählen.'];
        if ($s['mode'] !== 'schedule') continue;
        for ($a = 0; $a < count($on); $a++) for ($b = $a + 1; $b < count($on); $b++) {
            [$x, $y] = [$on[$a], $on[$b]];
            $s1 = max((int)$x['start_at'], (int)$y['start_at'], $from);
            $e1 = min((int)$x['end_at'] ?: PHP_INT_MAX, (int)$y['end_at'] ?: PHP_INT_MAX, $to);
            if ($s1 >= $e1) continue;
            $win = (int)$x['start_at'] >= (int)$y['start_at'] ? $x : $y;
            $lose = $win === $x ? $y : $x;
            $conf[] = ['slot' => (int)$s['id'], 'type' => 'overlap', 'a' => (int)$win['id'], 'b' => (int)$lose['id'], 'from' => $s1, 'to' => $e1 === PHP_INT_MAX ? 0 : $e1,
                       'text' => '„' . ($win['title'] ?: 'Bild ' . $win['id']) . '“ verdeckt „' . ($lose['title'] ?: 'Bild ' . $lose['id']) . '“'];
        }
    }
    return ['from' => $from, 'to' => $to, 'items' => $items, 'conflicts' => $conf, 'slots' => $slots];
}
/** Bild eines Slots für einen Zeitraum einplanen (Formular oder Ziehen im Kalender); optional den Slot auf „Nach Zeitplan“ stellen */
function ps_plan(int $slot, int $img, string $start, string $end, bool $set_mode = false): array {
    $s = ps_need_slot($slot, 'view');
    if (!ps_own_image($slot, $img)) throw new InvalidArgumentException('Bild gehört nicht zu diesem Slot.');
    if ($set_mode && $s['mode'] !== 'schedule' && !ps_can($s, 'edit')) throw new InvalidArgumentException('Den Modus ändern darf nur, wer den Slot bearbeiten darf.');
    $a = $start === '' ? 0 : (int)strtotime($start);
    $b = $end === '' ? 0 : (int)strtotime($end);
    if ($start !== '' && $a <= 0 || $end !== '' && $b <= 0) throw new InvalidArgumentException('Datum/Uhrzeit nicht lesbar.');
    if ($a > 0 && $b > 0 && $b <= $a) throw new InvalidArgumentException('„Zeigen bis“ muss nach „Zeigen ab“ liegen.');
    ps_image_save($img, ['start_at' => $start, 'end_at' => $end]);   // prüft das Recht je Bild
    if ($set_mode && $s['mode'] !== 'schedule') ps_slot_save($slot, ['mode' => 'schedule']);   // braucht „Bearbeiten“
    ps_log($slot, 'Zeitplan', '#' . $img . ' ' . ($a ? date('d.m.Y H:i', $a) : '…') . ' – ' . ($b ? date('d.m.Y H:i', $b) : '…'));
    return ps_image($img);
}

// ---------- 9.3: Statistik ----------
/** Abrufe je Tag (gesamt + aus VRChat/Unity) der letzten $days Tage für einen Slot oder alle Slots, in denen man „Bearbeiten“ hat */
function ps_stats_data(int $days = 30, int $only_slot = 0, ?array $user = null): array {
    $days = max(7, min(90, $days));
    $u = $user ?? ps_user();
    $ids = []; $titles = [];
    if ($only_slot) { $s = ps_need_slot_for($only_slot, 'edit', $u); $ids[] = (int)$s['id']; $titles[(int)$s['id']] = $s['title']; }
    else foreach (ps_db()->query('SELECT * FROM slots ORDER BY folder, title, id')->fetchAll() as $s) if (ps_can($s, 'edit', $u)) { $ids[] = (int)$s['id']; $titles[(int)$s['id']] = $s['title']; }
    $start = date('Y-m-d', time() - ($days - 1) * 86400);
    $series = [];
    for ($i = $days - 1; $i >= 0; $i--) $series[date('Y-m-d', time() - $i * 86400)] = ['day' => date('Y-m-d', time() - $i * 86400), 'n' => 0, 'vrc' => 0];
    $per = [];
    $idx = [];
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        foreach (ps_db()->query("SELECT slot_id, day, n, vrc FROM hits WHERE slot_id IN ($in) AND day >= '" . $start . "'")->fetchAll() as $r) {
            if (!isset($series[$r['day']])) continue;
            $series[$r['day']]['n'] += (int)$r['n']; $series[$r['day']]['vrc'] += (int)$r['vrc'];
            $sid = (int)$r['slot_id'];
            $per[$sid] = ($per[$sid] ?? ['id' => $sid, 'title' => $titles[$sid] ?? '', 'n' => 0, 'vrc' => 0]);
            $per[$sid]['n'] += (int)$r['n']; $per[$sid]['vrc'] += (int)$r['vrc'];
        }
        if ($only_slot) foreach (ps_db()->query("SELECT idx, SUM(n) AS n FROM hits_idx WHERE slot_id = " . (int)$only_slot . " AND day >= '" . $start . "' GROUP BY idx ORDER BY idx")->fetchAll() as $r) $idx[] = ['idx' => (int)$r['idx'], 'n' => (int)$r['n']];
    }
    usort($per, fn($a, $b) => $b['n'] <=> $a['n']);
    $tot = array_sum(array_column($series, 'n'));
    return ['days' => $days, 'series' => array_values($series), 'total' => $tot, 'vrc' => array_sum(array_column($series, 'vrc')), 'slots' => array_values($per), 'idx' => $idx, 'count' => count($ids)];
}
