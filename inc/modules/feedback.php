<?php
/**
 * 9.4 Rückmelde-Center für Ideen und Fehler (feedback.php).
 *
 *  - Angemeldete Konten melden Ideen oder Fehler: Art, Produkt/Bereich, Titel, Beschreibung, optional App-Version und ein Screenshot.
 *    Der Screenshot wird wie bei den Creator-Bildern geprüft und IMMER neu kodiert (PNG/JPG/WebP/GIF, kein SVG); er ist nur für die
 *    meldende Person und das Team sichtbar (Screenshots zeigen oft mehr als gedacht).
 *  - Status: neu → geprüft → geplant → erledigt oder abgelehnt; Antworten des Teams sieht, wer den Eintrag sehen darf.
 *  - Sichtbarkeit: Ideen sind öffentlich lesbar (Gäste eingeschlossen), ohne Namen der Einreichenden („Community“). Fehlermeldungen sehen nur
 *    die meldende Person und das Team (sie können Konto- und Geräte-Angaben enthalten).
 *  - Abstimmen: nur bei Ideen, eine Stimme je Konto (zurücknehmbar), nicht für die eigene Idee, nicht bei erledigten/abgelehnten/zusammengeführten.
 *  - Duplikate: das Team führt Ideen/Fehler zusammen – die Stimmen wandern auf den Ziel-Eintrag, der alte Eintrag zeigt „zusammengeführt mit #N“.
 *  - Wortfilter der Community (Einstellung „community_wordfilter“) hält neue Einträge bis zur Prüfung zurück; das Team kann ausblenden/löschen.
 *  - Ratenbegrenzung: je Konto 6 Aktionen/Minute, höchstens 5 neue Meldungen je 24 Std., 60 Stimmen je 24 Std.
 *  - Datenschutz: nur Konto-ID, Texte, Version, Screenshot und Zeitpunkte; Screenshots erledigter/abgelehnter Einträge werden nach 90 Tagen
 *    gelöscht (Aufgabe „feedback“). Export und Löschen über das Datenschutz-Center (me.php).
 *  - Keine 18+-Inhalte: das Formular weist darauf hin; Meldungen mit 🔞-Inhalt blendet das Team aus.
 *
 * Tabellen in der Site-Datenbank (SQLite oder MySQL über die Db-Übersetzung); Einrichtung/Migration über fb_schema().
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over

const FB_SCHEMA = '1';
const FB_MAX_NEW_DAY = 5;
const FB_MAX_VOTES_DAY = 60;
const FB_SHOT_KEEP_DAYS = 90;
const FB_SHOT_MAX_PX = 1600;
const FB_KINDS = ['idea' => '💡 Idee', 'bug' => '🐞 Fehler'];
const FB_PRODUCTS = ['vrc' => 'VRC Nexus (Windows)', 'android' => 'VRC Nexus (Android)', 'watch' => 'Nexus Watch', 'd2' => 'D2 Nexus', 'bot' => 'Discord-Bot', 'web' => 'Webseite', 'api' => 'API & Entwickler', 'other' => 'Sonstiges'];
const FB_STATUS = ['new' => 'neu', 'checked' => 'geprüft', 'planned' => 'geplant', 'done' => 'erledigt', 'rejected' => 'abgelehnt'];
/** hold: 0 = normal, 1 = vom Wortfilter zurückgehalten, 2 = vom Team ausgeblendet */
const FB_HOLD = [0 => '', 1 => 'wartet auf Prüfung', 2 => 'ausgeblendet'];

class FbError extends RuntimeException {}

function fb_db(): PDO { fb_schema(); return site_db(); }

function fb_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('feedback_schema', '0') === FB_SCHEMA && in_array('feedback_items', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS feedback_items (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT 'idea', product TEXT NOT NULL DEFAULT 'other',
        title TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', app_version TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'new', shot TEXT NOT NULL DEFAULT '',
        merged_into INTEGER NOT NULL DEFAULT 0, hold INTEGER NOT NULL DEFAULT 0, votes INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, closed INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_feedback_items_user ON feedback_items (user_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_feedback_items_kind ON feedback_items (kind, status, hold)');
    $db->exec('CREATE TABLE IF NOT EXISTS feedback_votes (item_id INTEGER NOT NULL, user_id INTEGER NOT NULL, created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (item_id, user_id))');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_feedback_votes_user ON feedback_votes (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS feedback_replies (id INTEGER PRIMARY KEY AUTOINCREMENT, item_id INTEGER NOT NULL, user_id INTEGER NOT NULL DEFAULT 0, body TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_feedback_replies_item ON feedback_replies (item_id)');
    set_setting('feedback_schema', FB_SCHEMA);
}

// ---------- Hilfen ----------
function fb_cut(string $s, int $n): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $s);
    return trim(mb_substr(trim((string)preg_replace("/\n{3,}/", "\n\n", $s)), 0, $n));
}
function fb_line(string $s, int $n): string { return fb_cut(str_replace("\n", ' ', $s), $n); }
function fb_filtered(string $text): bool {
    $words = array_filter(array_map(fn($w) => mb_strtolower(trim($w)), explode(',', (string)setting('community_wordfilter', ''))), fn($w) => mb_strlen($w) >= 2);
    if (!$words) return false;
    $t = mb_strtolower($text); $sq = (string)preg_replace('/[\s._*\-]+/u', '', $t);
    foreach ($words as $w) if (str_contains($t, $w) || str_contains($sq, (string)preg_replace('/\s+/u', '', $w))) return true;
    return false;
}
/** 9.4: Regeln der Auto-Moderation (Bereich Webseite) – Fehler dort stören das Melden nie */
function fb_automod(int $uid, string $text, bool $record): array {
    try { require_once __DIR__ . '/automod.php'; return am_evaluate(0, 'feedback', $uid, $text, $record); } catch (Throwable $e) { error_log('fb_automod: ' . $e->getMessage()); return ['action' => 'none', 'reasons' => [], 'detail' => '']; }
}
function fb_automod_queue(int $id, int $uid, array $verdict, string $text): void {
    try { if ($verdict['action'] !== 'none') am_enqueue(0, 'feedback', $id, $uid, $verdict, $text); } catch (Throwable $e) { error_log('fb_automod_queue: ' . $e->getMessage()); }
}
function fb_user_ok(int $uid): array {
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u || empty($u['active'])) throw new FbError('Bitte anmelden.');
    return $u;
}
function fb_rate(int $uid): void { if (nw_rate_over('fb|' . $uid, 6)) throw new FbError('Zu viele Aktionen – bitte kurz warten.'); }
function fb_is_team(int $uid): bool {
    if ($uid <= 0) return false;
    $u = user_load($uid);
    return $u && !empty($u['active']) && in_array('feedback.manage', (array)($u['permissions'] ?? []), true);
}
function fb_row(int $id): ?array {
    $st = fb_db()->prepare('SELECT * FROM feedback_items WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}
function fb_shot_dir(): string {
    $d = DATA_DIR . '/feedback';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
    return $d;
}
function fb_shot_unlink(string $shot): void {
    if (preg_match('/^[0-9a-f]{24}\.(webp|png)$/', $shot)) @unlink(fb_shot_dir() . '/' . $shot);
}

/** Darf diese Person den Eintrag sehen? ($team = hat feedback.manage) */
function fb_can_see(array $it, int $viewer, bool $team): bool {
    if ($team) return true;
    if ($viewer > 0 && (int)$it['user_id'] === $viewer) return true;
    return $it['kind'] === 'idea' && (int)$it['hold'] === 0;
}

/** Ansicht eines Eintrags für $viewer (Namen/Screenshot/Fehlermeldungen nur für Eigentümer:in und Team) */
function fb_pub(array $it, int $viewer, bool $team, array $names = []): array {
    $own = $viewer > 0 && (int)$it['user_id'] === $viewer;
    return ['id' => (int)$it['id'], 'kind' => (string)$it['kind'], 'product' => (string)$it['product'], 'title' => (string)$it['title'], 'body' => (string)$it['body'],
        'app_version' => (string)$it['app_version'], 'status' => (string)$it['status'], 'votes' => (int)$it['votes'], 'merged_into' => (int)$it['merged_into'], 'hold' => (int)$it['hold'],
        'created' => (int)$it['created'], 'updated' => (int)$it['updated'], 'own' => $own, 'has_shot' => $it['shot'] !== '' && ($own || $team),
        'author' => ($own || $team) ? (string)($names[(int)$it['user_id']] ?? '') : ''];
}
function fb_names(array $uids): array {
    $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
    if (!$uids) return [];
    $st = site_db()->prepare('SELECT id, display_name, username FROM users WHERE id IN (' . implode(',', array_fill(0, count($uids), '?')) . ')');
    $st->execute($uids);
    $o = [];
    foreach ($st->fetchAll() as $r) $o[(int)$r['id']] = (string)($r['display_name'] !== '' ? $r['display_name'] : $r['username']);
    return $o;
}

// ---------- Screenshot ----------
/** Upload prüfen und neu kodieren → Dateiname (24 Hex + .webp/.png). $trusted_tmp nur aus Tests/CLI. */
function fb_shot_store(array $file, bool $trusted_tmp = false): string {
    require_once __DIR__ . '/creator.php';   // cr_img_encode, cr_mem_ok (gleiche, geprüfte Bildverarbeitung)
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new FbError(in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Screenshot zu groß (max. 3 MB).' : 'Upload fehlgeschlagen.');
    $tmp = (string)($file['tmp_name'] ?? '');
    if (!($trusted_tmp && PHP_SAPI === 'cli') && !is_uploaded_file($tmp)) throw new FbError('Upload fehlgeschlagen.');
    $size = (int)@filesize($tmp);
    if ($size <= 0 || $size > 3 * 1048576) throw new FbError('Screenshot zu groß (max. 3 MB).');
    $info = @getimagesize($tmp);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) throw new FbError('Nur PNG, JPG, WebP oder GIF (kein SVG).');
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 16 || $h < 16 || $w > 8000 || $h > 8000 || $w * $h > 16000000) throw new FbError('Ungültige Bildgröße (16–8000 Pixel).');
    if (!function_exists('imagecreatefromstring')) throw new FbError('Screenshots brauchen die PHP-Erweiterung GD.');
    if (!cr_mem_ok($w * $h * 5 + FB_SHOT_MAX_PX * FB_SHOT_MAX_PX * 5 + 32 * 1048576)) throw new FbError('Bild ist zu groß zum Verarbeiten – bitte kleiner speichern.');
    $im = @imagecreatefromstring((string)file_get_contents($tmp));
    if (!$im) throw new FbError('Bild ist beschädigt.');
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    try { [$data, $mime] = cr_img_encode($im, $w, $h, FB_SHOT_MAX_PX); } catch (Throwable $e) { throw new FbError('Bild konnte nicht gespeichert werden.'); }
    imagedestroy($im);
    $name = bin2hex(random_bytes(12)) . ($mime === 'image/webp' ? '.webp' : '.png');
    if (file_put_contents(fb_shot_dir() . '/' . $name, $data) === false) throw new FbError('Bild konnte nicht gespeichert werden.');
    return $name;
}
/** Bytes + Mime eines Screenshots (nur mit Sichtrecht aufrufen) */
function fb_shot_read(array $it): ?array {
    $s = (string)$it['shot'];
    if (!preg_match('/^[0-9a-f]{24}\.(webp|png)$/', $s) || !is_file(fb_shot_dir() . '/' . $s)) return null;
    return [(string)file_get_contents(fb_shot_dir() . '/' . $s), str_ends_with($s, '.webp') ? 'image/webp' : 'image/png'];
}

// ---------- Melden ----------
function fb_clean(array $in): array {
    $kind = (string)($in['kind'] ?? '');
    if (!isset(FB_KINDS[$kind])) throw new FbError('Bitte wählen: Idee oder Fehler.');
    $prod = (string)($in['product'] ?? '');
    if (!isset(FB_PRODUCTS[$prod])) throw new FbError('Bitte das Produkt bzw. den Bereich wählen.');
    $title = fb_line((string)($in['title'] ?? ''), 100);
    if (mb_strlen($title) < 5) throw new FbError('Titel: mindestens 5 Zeichen.');
    $body = fb_cut((string)($in['body'] ?? ''), 3000);
    if (mb_strlen($body) < 20) throw new FbError('Beschreibung: mindestens 20 Zeichen – was ' . ($kind === 'bug' ? 'ist passiert, und wie kann man es nachstellen?' : 'wünschst du dir, und wozu?'));
    $ver = fb_line((string)($in['app_version'] ?? ''), 24);
    if ($ver !== '' && !preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-+_ ]*$/', $ver)) throw new FbError('Version: nur Ziffern, Buchstaben, Punkt und Bindestrich (z. B. 11.2.0).');
    return ['kind' => $kind, 'product' => $prod, 'title' => $title, 'body' => $body, 'app_version' => $ver];
}

/** Neue Meldung (mit optionalem Screenshot) → id */
function fb_create(int $uid, array $in, ?array $file = null, ?int $now = null, bool $trusted_tmp = false): int {
    $now = $now ?? time();
    fb_user_ok($uid);
    fb_rate($uid);
    $c = fb_clean($in);
    $db = fb_db();
    $n = $db->prepare('SELECT COUNT(*) FROM feedback_items WHERE user_id = ? AND created > ?'); $n->execute([$uid, $now - 86400]);
    if ((int)$n->fetchColumn() >= FB_MAX_NEW_DAY) throw new FbError('Heute schon ' . FB_MAX_NEW_DAY . ' Meldungen geschickt – bitte morgen weiter.');
    $d = $db->prepare('SELECT COUNT(*) FROM feedback_items WHERE user_id = ? AND title = ? AND created > ?'); $d->execute([$uid, $c['title'], $now - 86400]);
    if ((int)$d->fetchColumn()) throw new FbError('Diese Meldung hast du heute schon geschickt.');
    $shot = '';
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) $shot = fb_shot_store($file, $trusted_tmp);
    $hold = fb_filtered($c['title'] . "\n" . $c['body']) ? 1 : 0;
    $am = fb_automod($uid, $c['title'] . "\n" . $c['body'], true);   // 9.4: Auto-Moderation (nur markieren/zurückhalten, nie löschen)
    if (in_array($am['action'], ['hold', 'hide'], true)) $hold = 1;
    $db->prepare('INSERT INTO feedback_items (user_id, kind, product, title, body, app_version, status, shot, merged_into, hold, votes, created, updated, closed) VALUES (?,?,?,?,?,?,?,?,0,?,0,?,?,0)')
        ->execute([$uid, $c['kind'], $c['product'], $c['title'], $c['body'], $c['app_version'], 'new', $shot, $hold, $now, $now]);
    $id = (int)$db->lastInsertId();
    fb_automod_queue($id, $uid, $am, $c['title'] . "\n" . $c['body']);
    return $id;
}

/** Eigene Meldung ändern, solange sie „neu“ ist (Titel, Text, Version) */
function fb_update(int $uid, int $id, array $in): void {
    fb_user_ok($uid); fb_rate($uid);
    $it = fb_row($id);
    if (!$it || (int)$it['user_id'] !== $uid) throw new FbError('Meldung nicht gefunden.');
    if ($it['status'] !== 'new' || (int)$it['merged_into'] > 0) throw new FbError('Die Meldung wird schon bearbeitet – bitte schreibe stattdessen eine neue oder frage im Team nach.');
    $c = fb_clean(array_merge($in, ['kind' => $it['kind'], 'product' => $in['product'] ?? $it['product']]));
    $am = fb_automod($uid, $c['title'] . "\n" . $c['body'], false);
    $hold = (int)$it['hold'] === 2 ? 2 : (fb_filtered($c['title'] . "\n" . $c['body']) || in_array($am['action'], ['hold', 'hide'], true) ? 1 : 0);
    fb_automod_queue($id, $uid, $am, $c['title'] . "\n" . $c['body']);
    fb_db()->prepare('UPDATE feedback_items SET product = ?, title = ?, body = ?, app_version = ?, hold = ?, updated = ? WHERE id = ?')
        ->execute([$c['product'], $c['title'], $c['body'], $c['app_version'], $hold, time(), $id]);
}

/** Eigene Meldung löschen (mit Stimmen, Antworten, Screenshot) */
function fb_delete_own(int $uid, int $id): void {
    fb_user_ok($uid); fb_rate($uid);
    $it = fb_row($id);
    if (!$it || (int)$it['user_id'] !== $uid) throw new FbError('Meldung nicht gefunden.');
    fb_purge([$id]);
}
function fb_purge(array $ids): void {
    $db = fb_db();
    foreach ($ids as $id) {
        $id = (int)$id;
        $it = fb_row($id);
        if (!$it) continue;
        fb_shot_unlink((string)$it['shot']);
        $db->prepare('DELETE FROM feedback_votes WHERE item_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM feedback_replies WHERE item_id = ?')->execute([$id]);
        $db->prepare('UPDATE feedback_items SET merged_into = 0 WHERE merged_into = ?')->execute([$id]);
        $db->prepare('DELETE FROM feedback_items WHERE id = ?')->execute([$id]);
    }
}

// ---------- Abstimmen ----------
function fb_votes_recount(int $id): int {
    $db = fb_db();
    $st = $db->prepare('SELECT COUNT(*) FROM feedback_votes WHERE item_id = ?'); $st->execute([$id]);
    $n = (int)$st->fetchColumn();
    $db->prepare('UPDATE feedback_items SET votes = ? WHERE id = ?')->execute([$n, $id]);
    return $n;
}
/** Stimme geben bzw. zurücknehmen → [abgestimmt?, Anzahl] */
function fb_vote(int $uid, int $id, ?int $now = null): array {
    $now = $now ?? time();
    fb_user_ok($uid); fb_rate($uid);
    $it = fb_row($id);
    if (!$it || !fb_can_see($it, $uid, false)) throw new FbError('Idee nicht gefunden.');
    if ($it['kind'] !== 'idea') throw new FbError('Abstimmen geht nur bei Ideen.');
    if ((int)$it['user_id'] === $uid) throw new FbError('Für die eigene Idee kannst du nicht abstimmen.');
    if ((int)$it['merged_into'] > 0) throw new FbError('Diese Idee wurde mit einer anderen zusammengeführt – bitte dort abstimmen.');
    if (in_array($it['status'], ['done', 'rejected'], true)) throw new FbError('Über diese Idee wird nicht mehr abgestimmt.');
    if ((int)$it['hold'] !== 0) throw new FbError('Idee nicht gefunden.');
    $db = fb_db();
    $has = $db->prepare('SELECT COUNT(*) FROM feedback_votes WHERE item_id = ? AND user_id = ?'); $has->execute([$id, $uid]);
    if ((int)$has->fetchColumn()) {
        $db->prepare('DELETE FROM feedback_votes WHERE item_id = ? AND user_id = ?')->execute([$id, $uid]);
        return [false, fb_votes_recount($id)];
    }
    $n = $db->prepare('SELECT COUNT(*) FROM feedback_votes WHERE user_id = ? AND created > ?'); $n->execute([$uid, $now - 86400]);
    if ((int)$n->fetchColumn() >= FB_MAX_VOTES_DAY) throw new FbError('Heute schon sehr viele Stimmen vergeben – bitte morgen weiter.');
    try { $db->prepare('INSERT INTO feedback_votes (item_id, user_id, created) VALUES (?,?,?)')->execute([$id, $uid, $now]); }
    catch (PDOException $e) { /* gleichzeitig doppelt geklickt: die zweite Stimme zählt nicht (Primärschlüssel) */ }
    return [true, fb_votes_recount($id)];
}

// ---------- Listen und Ansicht ----------
/** Liste: Filter kind, product, status, q, sort (votes|new), mine=1 (eigene), team=1 (alle, nur mit Recht), hold=1 (Warteschlange) */
function fb_list(array $f, int $viewer = 0, bool $team = false, int $limit = 100): array {
    fb_schema();
    $w = []; $a = [];
    $mine = !empty($f['mine']) && $viewer > 0;
    if ($mine) { $w[] = 'user_id = ?'; $a[] = $viewer; }
    elseif ($team && !empty($f['team'])) { /* alles */ }
    else { $w[] = "kind = 'idea'"; $w[] = 'hold = 0'; $w[] = 'merged_into = 0'; }
    if (!empty($f['kind']) && isset(FB_KINDS[$f['kind']])) { $w[] = 'kind = ?'; $a[] = $f['kind']; }
    if (!empty($f['product']) && isset(FB_PRODUCTS[$f['product']])) { $w[] = 'product = ?'; $a[] = $f['product']; }
    if (!empty($f['status']) && isset(FB_STATUS[$f['status']])) { $w[] = 'status = ?'; $a[] = $f['status']; }
    if (!empty($f['hold'])) { $w[] = 'hold > 0'; }
    $q = trim((string)($f['q'] ?? ''));
    $term = str_replace(['\\', '%', '_'], '', mb_substr($q, 0, 60));   // Platzhalter nie als Joker
    if ($term !== '') { $like = '%' . $term . '%'; $w[] = '(title LIKE ? OR body LIKE ?)'; array_push($a, $like, $like); }
    $order = ($f['sort'] ?? '') === 'new' || $mine ? 'created DESC, id DESC' : 'votes DESC, created DESC, id DESC';
    $st = site_db()->prepare('SELECT * FROM feedback_items' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY ' . $order . ' LIMIT ' . max(1, min(300, $limit)));
    $st->execute($a);
    $rows = $st->fetchAll();
    $names = ($mine || $team) ? fb_names(array_column($rows, 'user_id')) : [];
    $voted = fb_voted($viewer, array_column($rows, 'id'));
    return array_map(fn($r) => fb_pub($r, $viewer, $team, $names) + ['voted' => isset($voted[(int)$r['id']])], $rows);
}
function fb_voted(int $uid, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($uid <= 0 || !$ids) return [];
    $st = fb_db()->prepare('SELECT item_id FROM feedback_votes WHERE user_id = ? AND item_id IN (' . implode(',', $ids) . ')');
    $st->execute([$uid]);
    return array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
}
/** Einzelansicht mit Antworten (null = nicht sichtbar) */
function fb_view(int $id, int $viewer = 0, bool $team = false): ?array {
    $it = fb_row($id);
    if (!$it || !fb_can_see($it, $viewer, $team)) return null;
    $names = fb_names([(int)$it['user_id']]);
    $out = fb_pub($it, $viewer, $team, $names);
    $r = fb_db()->prepare('SELECT * FROM feedback_replies WHERE item_id = ? ORDER BY id'); $r->execute([$id]);
    $out['replies'] = array_map(fn($x) => ['id' => (int)$x['id'], 'body' => (string)$x['body'], 'created' => (int)$x['created']], $r->fetchAll());
    $out['voted'] = isset(fb_voted($viewer, [$id])[$id]);
    if ($out['merged_into'] > 0) { $t = fb_row($out['merged_into']); $out['merged_title'] = $t ? (string)$t['title'] : ''; $out['merged_visible'] = $t && fb_can_see($t, $viewer, $team); }
    $m = fb_db()->prepare('SELECT COUNT(*) FROM feedback_items WHERE merged_into = ?'); $m->execute([$id]);
    $out['merged_count'] = (int)$m->fetchColumn();
    return $out;
}

// ---------- Team ----------
function fb_team_check(array $actor): void {
    if (!in_array('feedback.manage', (array)($actor['permissions'] ?? []), true)) throw new FbError('Dafür fehlt das Recht „Rückmelde-Center verwalten“.');
}
function fb_set_status(int $id, string $status, array $actor): string {
    fb_team_check($actor);
    if (!isset(FB_STATUS[$status])) throw new FbError('Unbekannter Status.');
    $it = fb_row($id);
    if (!$it) throw new FbError('Meldung nicht gefunden.');
    $now = time();
    fb_db()->prepare('UPDATE feedback_items SET status = ?, updated = ?, closed = ? WHERE id = ?')->execute([$status, $now, in_array($status, ['done', 'rejected'], true) ? $now : 0, $id]);
    audit('Rückmelde-Center: Status', '#' . $id . ' → ' . $status);
    return 'Status: ' . FB_STATUS[$status] . '.';
}
function fb_reply(int $id, string $text, array $actor): string {
    fb_team_check($actor);
    $text = fb_cut($text, 2000);
    if (mb_strlen($text) < 2) throw new FbError('Bitte eine Antwort schreiben.');
    if (!fb_row($id)) throw new FbError('Meldung nicht gefunden.');
    fb_db()->prepare('INSERT INTO feedback_replies (item_id, user_id, body, created) VALUES (?,?,?,?)')->execute([$id, (int)($actor['id'] ?? 0), $text, time()]);
    fb_db()->prepare('UPDATE feedback_items SET updated = ? WHERE id = ?')->execute([time(), $id]);
    return 'Antwort gespeichert.';
}
/** Duplikat zusammenführen: $id geht in $target auf (Stimmen wandern mit, jede Person zählt einmal) */
function fb_merge(int $id, int $target, array $actor): string {
    fb_team_check($actor);
    $src = fb_row($id); $dst = fb_row($target);
    if (!$src || !$dst) throw new FbError('Meldung nicht gefunden.');
    if ($id === $target) throw new FbError('Eine Meldung kann nicht mit sich selbst zusammengeführt werden.');
    if ($src['kind'] !== $dst['kind']) throw new FbError('Nur Ideen mit Ideen oder Fehler mit Fehlern zusammenführen.');
    for ($i = 0; $i < 10 && (int)$dst['merged_into'] > 0; $i++) { $dst = fb_row((int)$dst['merged_into']); if (!$dst) throw new FbError('Ziel nicht gefunden.'); }
    $target = (int)$dst['id'];
    if ($target === $id) throw new FbError('Kreisverweis – bitte ein anderes Ziel wählen.');
    $db = fb_db();
    $v = $db->prepare('SELECT user_id, created FROM feedback_votes WHERE item_id = ?'); $v->execute([$id]);
    $ins = $db->prepare('INSERT INTO feedback_votes (item_id, user_id, created) VALUES (?,?,?)');
    $has = $db->prepare('SELECT COUNT(*) FROM feedback_votes WHERE item_id = ? AND user_id = ?');
    foreach ($v->fetchAll() as $r) {
        if ((int)$r['user_id'] === (int)$dst['user_id']) continue;   // die einreichende Person des Ziels zählt nicht doppelt
        $has->execute([$target, (int)$r['user_id']]);
        if (!(int)$has->fetchColumn()) $ins->execute([$target, (int)$r['user_id'], (int)$r['created']]);
    }
    $db->prepare('DELETE FROM feedback_votes WHERE item_id = ?')->execute([$id]);
    $db->prepare('UPDATE feedback_items SET merged_into = ?, votes = 0, updated = ? WHERE id = ?')->execute([$target, time(), $id]);
    $db->prepare('UPDATE feedback_items SET merged_into = ? WHERE merged_into = ?')->execute([$target, $id]);
    $db->prepare('INSERT INTO feedback_replies (item_id, user_id, body, created) VALUES (?,?,?,?)')->execute([$id, (int)($actor['id'] ?? 0), 'Zusammengeführt mit #' . $target . ' – bitte dort weiterverfolgen und abstimmen.', time()]);
    fb_votes_recount($target);
    audit('Rückmelde-Center: zusammengeführt', '#' . $id . ' → #' . $target);
    return 'Zusammengeführt mit #' . $target . ' (' . fb_row($target)['votes'] . ' Stimmen).';
}
function fb_unmerge(int $id, array $actor): string {
    fb_team_check($actor);
    if (!fb_row($id)) throw new FbError('Meldung nicht gefunden.');
    fb_db()->prepare('UPDATE feedback_items SET merged_into = 0, updated = ? WHERE id = ?')->execute([time(), $id]);
    audit('Rückmelde-Center: Zusammenführung gelöst', '#' . $id);
    return 'Zusammenführung gelöst (Stimmen bleiben beim Ziel).';
}
/** do: hide (hold=2) | unhide (hold=0) | delete */
function fb_moderate(int $id, string $do, array $actor): string {
    fb_team_check($actor);
    if (!fb_row($id)) throw new FbError('Meldung nicht gefunden.');
    if ($do === 'delete') { fb_purge([$id]); audit('Rückmelde-Center: gelöscht', '#' . $id); return 'Meldung gelöscht.'; }
    if (!in_array($do, ['hide', 'unhide'], true)) throw new FbError('Unbekannte Aktion.');
    fb_db()->prepare('UPDATE feedback_items SET hold = ?, updated = ? WHERE id = ?')->execute([$do === 'hide' ? 2 : 0, time(), $id]);
    audit('Rückmelde-Center: ' . ($do === 'hide' ? 'ausgeblendet' : 'freigegeben'), '#' . $id);
    return $do === 'hide' ? 'Ausgeblendet.' : 'Freigegeben.';
}
function fb_counts(): array {
    $o = ['new' => 0, 'held' => 0, 'open' => 0, 'ideas' => 0, 'bugs' => 0];
    $db = fb_db();
    $o['new'] = (int)$db->query("SELECT COUNT(*) FROM feedback_items WHERE status = 'new' AND merged_into = 0")->fetchColumn();
    $o['held'] = (int)$db->query('SELECT COUNT(*) FROM feedback_items WHERE hold = 1')->fetchColumn();
    $o['open'] = (int)$db->query("SELECT COUNT(*) FROM feedback_items WHERE status IN ('new','checked','planned') AND merged_into = 0")->fetchColumn();
    $o['ideas'] = (int)$db->query("SELECT COUNT(*) FROM feedback_items WHERE kind = 'idea'")->fetchColumn();
    $o['bugs'] = (int)$db->query("SELECT COUNT(*) FROM feedback_items WHERE kind = 'bug'")->fetchColumn();
    return $o;
}

// ---------- Aufgabe, Datenschutz ----------
/** Aufgabe „feedback“: Screenshots erledigter/abgelehnter Meldungen nach 90 Tagen löschen */
function fb_task(?int $now = null): string {
    $now = $now ?? time();
    $db = fb_db();
    $st = $db->prepare("SELECT id, shot FROM feedback_items WHERE shot <> '' AND ((status IN ('done','rejected') AND closed > 0 AND closed < ?) OR (merged_into > 0 AND updated < ?))");
    $st->execute([$now - FB_SHOT_KEEP_DAYS * 86400, $now - FB_SHOT_KEEP_DAYS * 86400]);
    $n = 0;
    foreach ($st->fetchAll() as $r) { fb_shot_unlink((string)$r['shot']); $db->prepare("UPDATE feedback_items SET shot = '' WHERE id = ?")->execute([(int)$r['id']]); $n++; }
    return $n . ' alte Screenshots gelöscht';
}
/** Datenexport: eigene Meldungen samt Antworten und Screenshot (Base64, wenn klein), abgegebene Stimmen */
function fb_export(int $uid): array {
    $db = fb_db();
    $st = $db->prepare('SELECT * FROM feedback_items WHERE user_id = ? ORDER BY id'); $st->execute([$uid]);
    $items = [];
    foreach ($st->fetchAll() as $it) {
        $r = $db->prepare('SELECT body, created FROM feedback_replies WHERE item_id = ? ORDER BY id'); $r->execute([(int)$it['id']]);
        $shot = fb_shot_read($it);
        $items[] = ['id' => (int)$it['id'], 'kind' => $it['kind'], 'product' => $it['product'], 'title' => $it['title'], 'body' => $it['body'], 'app_version' => $it['app_version'], 'status' => $it['status'],
            'merged_into' => (int)$it['merged_into'], 'votes' => (int)$it['votes'], 'created' => (int)$it['created'], 'updated' => (int)$it['updated'], 'replies' => $r->fetchAll(),
            'screenshot' => $shot && strlen($shot[0]) <= 2097152 ? 'data:' . $shot[1] . ';base64,' . base64_encode($shot[0]) : ($shot ? 'vorhanden (zu groß für den Export)' : '')];
    }
    $v = $db->prepare('SELECT item_id, created FROM feedback_votes WHERE user_id = ?'); $v->execute([$uid]);
    return ['items' => $items, 'votes' => $v->fetchAll()];
}
/** Konto gelöscht oder „Alle löschen“ im Datenschutz-Center: eigene Meldungen samt Stimmen/Antworten/Screenshots weg, eigene Stimmen weg, Antworten als Team anonymisiert */
function fb_delete_user(int $uid): int {
    $db = fb_db();
    $st = $db->prepare('SELECT id FROM feedback_items WHERE user_id = ?'); $st->execute([$uid]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    fb_purge($ids);
    $v = $db->prepare('SELECT item_id FROM feedback_votes WHERE user_id = ?'); $v->execute([$uid]);
    $voted = array_map('intval', $v->fetchAll(PDO::FETCH_COLUMN));
    $db->prepare('DELETE FROM feedback_votes WHERE user_id = ?')->execute([$uid]);
    foreach ($voted as $i) fb_votes_recount($i);
    $db->prepare('UPDATE feedback_replies SET user_id = 0 WHERE user_id = ?')->execute([$uid]);
    return count($ids);
}
function fb_count_user(int $uid): array {
    $db = fb_db();
    $a = $db->prepare('SELECT COUNT(*) FROM feedback_items WHERE user_id = ?'); $a->execute([$uid]);
    $b = $db->prepare('SELECT COUNT(*) FROM feedback_votes WHERE user_id = ?'); $b->execute([$uid]);
    return ['items' => (int)$a->fetchColumn(), 'votes' => (int)$b->fetchColumn()];
}
