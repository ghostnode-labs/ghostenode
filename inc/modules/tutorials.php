<?php
/**
 * 9.3 Tutorial-Bereich mit Videos und Schritten (Seite tutorials.php, Prüfung auch in Admin → 🏆 Community-Inhalte).
 *
 *  - Schreiben: Recht tutorials.write (eigene). Titel, Kurzbeschreibung, Kategorie (Liste in den Einstellungen), Schwierigkeit,
 *    geordnete Schritte (Text mit Mini-Formatierung, je ein Bild, optional ein Video von YouTube/Vimeo – Klick zum Laden).
 *  - Redaktion: Entwurf → „Zur Prüfung“ → Prüfer (tutorials.review) veröffentlicht oder lehnt mit Hinweis ab. Ändert die Autorin
 *    ein veröffentlichtes Tutorial, geht es wieder in die Prüfung (bis dahin unsichtbar). Prüfer-Änderungen bleiben veröffentlicht.
 *  - „Hat geholfen“: ja/nein je angemeldetem Konto (änderbar). Aufrufe höchstens einmal je 6 h und Besucher (Konto bzw. nicht umkehrbare IP-Kennung).
 */
require_once __DIR__ . '/gnmedia.php';

const TU_STATUS = ['draft' => ['📝', 'Entwurf'], 'review' => ['🔎', 'In Prüfung'], 'published' => ['✅', 'Veröffentlicht'], 'rejected' => ['↩', 'Überarbeiten']];
const TU_DIFF = ['leicht' => '🟢 Leicht', 'mittel' => '🟡 Mittel', 'schwer' => '🔴 Schwer'];
const TU_MAX_STEPS = 40;
const TU_DEFAULT_CATS = "VRChat-Welten\nAvatare\nUnity & Udon\nVRC Nexus\nStreaming\nSonstiges";

function tu_categories(): array {
    $out = [];
    foreach (explode("\n", setting('tu_categories', TU_DEFAULT_CATS)) as $c) { $c = gm_line($c, 40); if ($c !== '' && !in_array($c, $out, true)) $out[] = $c; }
    return $out ?: ['Sonstiges'];
}
function tu_get(int $id): ?array {
    c93_schema();
    $st = c93_db()->prepare('SELECT * FROM tu_tutorials WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function tu_by_slug(string $slug): ?array {
    c93_schema();
    $st = c93_db()->prepare('SELECT * FROM tu_tutorials WHERE slug = ?');
    $st->execute([gm_slug($slug, 80)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function tu_steps(int $tid): array {
    $st = c93_db()->prepare('SELECT * FROM tu_steps WHERE tutorial_id = ? ORDER BY pos, id');
    $st->execute([$tid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function tu_is_author(?array $u, array $t): bool { return $u !== null && (int)$t['author_id'] === (int)$u['id'] && gm_can($u, 'tutorials.write'); }
function tu_can_edit(?array $u, array $t): bool { return tu_is_author($u, $t) || gm_can($u, 'tutorials.review'); }
function tu_can_view(?array $u, array $t): bool { return $t['status'] === 'published' || tu_can_edit($u, $t); }

/** Veröffentlichte Tutorials, gefiltert */
function tu_list(array $f = []): array {
    c93_schema();
    $where = ["status = 'published'"]; $args = [];
    if (($f['cat'] ?? '') !== '') { $where[] = 'category = ?'; $args[] = (string)$f['cat']; }
    if (isset(TU_DIFF[(string)($f['diff'] ?? '')])) { $where[] = 'difficulty = ?'; $args[] = (string)$f['diff']; }
    $q = gm_line((string)($f['q'] ?? ''), 60);
    if (mb_strlen($q) >= 2) { $where[] = '(title LIKE ? OR summary LIKE ?)'; $args[] = '%' . addcslashes($q, '%_\\') . '%'; $args[] = '%' . addcslashes($q, '%_\\') . '%'; }
    $order = ['new' => 'published DESC', 'helpful' => 'helpful_yes DESC, published DESC', 'views' => 'views DESC, published DESC'][(string)($f['sort'] ?? 'new')] ?? 'published DESC';
    $st = c93_db()->prepare('SELECT * FROM tu_tutorials WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $order . ' LIMIT 200');
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function tu_mine(int $uid): array {
    $st = c93_db()->prepare('SELECT * FROM tu_tutorials WHERE author_id = ? ORDER BY updated DESC');
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function tu_queue(): array {
    c93_schema();
    return c93_db()->query("SELECT * FROM tu_tutorials WHERE status = 'review' ORDER BY updated")->fetchAll(PDO::FETCH_ASSOC);
}
/** erstes Bild eines Tutorials (Vorschau) */
function tu_cover(int $tid): string {
    $st = c93_db()->prepare("SELECT image FROM tu_steps WHERE tutorial_id = ? AND image <> '' ORDER BY pos, id LIMIT 1");
    $st->execute([$tid]);
    return (string)$st->fetchColumn();
}

/** Ändert die Autorin (ohne Prüfrecht) ein veröffentlichtes/geprüftes Tutorial → zurück in die Prüfung */
function tu_touch(?array $u, array $t): void {
    $st = $t['status'];
    if (!gm_can($u, 'tutorials.review') && in_array($st, ['published', 'review'], true)) $st = 'review';
    c93_db()->prepare('UPDATE tu_tutorials SET updated = ?, status = ? WHERE id = ?')->execute([time(), $st, (int)$t['id']]);
}

/** Tutorial anlegen/ändern (Kopfdaten) → ID */
function tu_save(?array $u, array $in): int {
    $u = gm_require_user($u);
    c93_schema();
    $db = c93_db();
    $id = (int)($in['id'] ?? 0);
    $old = $id > 0 ? tu_get($id) : null;
    if ($id > 0 && !$old) throw new InvalidArgumentException('Tutorial nicht gefunden.');
    if ($old ? !tu_can_edit($u, $old) : !gm_can($u, 'tutorials.write')) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    gm_rate('tu-save', (int)$u['id'], 20);
    $title = gm_line((string)($in['title'] ?? ''), 100);
    if (mb_strlen($title) < 4) throw new InvalidArgumentException('Bitte einen Titel (mind. 4 Zeichen) angeben.');
    $cat = gm_line((string)($in['category'] ?? ''), 40);
    if (!in_array($cat, tu_categories(), true)) $cat = tu_categories()[0];
    $diff = isset(TU_DIFF[(string)($in['difficulty'] ?? '')]) ? (string)$in['difficulty'] : 'leicht';
    $summary = gm_line((string)($in['summary'] ?? ''), 300);
    if ($old) {
        $db->prepare('UPDATE tu_tutorials SET title = ?, summary = ?, category = ?, difficulty = ? WHERE id = ?')->execute([$title, $summary, $cat, $diff, $id]);
        tu_touch($u, $old);
    } else {
        $base = gm_slug($title, 70) ?: 'tutorial';
        $slug = $base;
        for ($i = 2; tu_by_slug($slug); $i++) $slug = $base . '-' . $i;
        $db->prepare('INSERT INTO tu_tutorials (slug, title, summary, category, difficulty, author_id, status, created, updated) VALUES (?, ?, ?, ?, ?, ?, \'draft\', ?, ?)')
           ->execute([$slug, $title, $summary, $cat, $diff, (int)$u['id'], time(), time()]);
        $id = (int)$db->lastInsertId();
        audit('Tutorial angelegt', $title, 'info', $u);
    }
    return $id;
}

/** Schritt anlegen/ändern → Schritt-ID */
function tu_step_save(?array $u, array $t, array $in, $file = null): int {
    $u = gm_require_user($u);
    if (!tu_can_edit($u, $t)) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    gm_rate('tu-save', (int)$u['id'], 20);
    $db = c93_db();
    $sid = (int)($in['step'] ?? 0);
    $steps = tu_steps((int)$t['id']);
    $old = null;
    foreach ($steps as $s) if ((int)$s['id'] === $sid) $old = $s;
    if ($sid > 0 && !$old) throw new InvalidArgumentException('Schritt nicht gefunden.');
    if (!$old && count($steps) >= TU_MAX_STEPS) throw new InvalidArgumentException('Höchstens ' . TU_MAX_STEPS . ' Schritte je Tutorial.');
    $title = gm_line((string)($in['title'] ?? ''), 100);
    $body = gm_text((string)($in['body'] ?? ''), 8000);
    if ($title === '' && $body === '') throw new InvalidArgumentException('Ein Schritt braucht einen Titel oder Text.');
    $video = gm_video_parse((string)($in['video'] ?? ''));
    $img = gm_img_store((int)$u['id'], $file);
    if ($old) {
        $db->prepare('UPDATE tu_steps SET title = ?, body = ?, video = ? WHERE id = ?')->execute([$title, $body, $video, $sid]);
        if ($img !== '' || !empty($in['image_remove'])) {
            $db->prepare('UPDATE tu_steps SET image = ? WHERE id = ?')->execute([$img, $sid]);
            gm_img_delete((string)$old['image']);
        }
    } else {
        $pos = $steps ? max(array_map(fn($s) => (int)$s['pos'], $steps)) + 1 : 1;
        $db->prepare('INSERT INTO tu_steps (tutorial_id, pos, title, body, image, video) VALUES (?, ?, ?, ?, ?, ?)')->execute([(int)$t['id'], $pos, $title, $body, $img, $video]);
        $sid = (int)$db->lastInsertId();
    }
    tu_touch($u, $t);
    return $sid;
}
function tu_step_delete(?array $u, array $t, int $sid): void {
    $u = gm_require_user($u);
    if (!tu_can_edit($u, $t)) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    foreach (tu_steps((int)$t['id']) as $s) if ((int)$s['id'] === $sid) {
        c93_db()->prepare('DELETE FROM tu_steps WHERE id = ?')->execute([$sid]);
        gm_img_delete((string)$s['image']);
        tu_touch($u, $t);
        return;
    }
    throw new InvalidArgumentException('Schritt nicht gefunden.');
}
/** Schritt um eine Stelle nach oben (-1) oder unten (+1) */
function tu_step_move(?array $u, array $t, int $sid, int $dir): void {
    $u = gm_require_user($u);
    if (!tu_can_edit($u, $t)) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    $steps = tu_steps((int)$t['id']);
    $ids = array_map(fn($s) => (int)$s['id'], $steps);
    $i = array_search($sid, $ids, true);
    if ($i === false) throw new InvalidArgumentException('Schritt nicht gefunden.');
    $j = $i + ($dir < 0 ? -1 : 1);
    if ($j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $up = c93_db()->prepare('UPDATE tu_steps SET pos = ? WHERE id = ?');
    foreach ($ids as $p => $id) $up->execute([$p + 1, $id]);
    tu_touch($u, $t);
}

/** Zur Prüfung einreichen (Autorin) */
function tu_submit(?array $u, array $t): void {
    $u = gm_require_user($u);
    if (!tu_can_edit($u, $t)) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    if (!in_array($t['status'], ['draft', 'rejected'], true)) throw new InvalidArgumentException('Das Tutorial ist schon in Prüfung oder veröffentlicht.');
    if (!tu_steps((int)$t['id'])) throw new InvalidArgumentException('Bitte zuerst mindestens einen Schritt anlegen.');
    c93_db()->prepare("UPDATE tu_tutorials SET status = 'review', updated = ? WHERE id = ?")->execute([time(), (int)$t['id']]);
    audit('Tutorial zur Prüfung eingereicht', $t['title'], 'info', $u);
}
/** Prüfen: veröffentlichen, ablehnen (mit Hinweis) oder zurückziehen (veröffentlichtes wieder auf Entwurf) */
function tu_review(?array $u, array $t, string $decision, string $note = ''): void {
    $u = gm_require_user($u);
    if (!gm_can($u, 'tutorials.review')) throw new InvalidArgumentException('Dafür fehlt dir das Recht „Tutorials prüfen“.');
    $note = gm_line($note, 500);
    $db = c93_db();
    if ($decision === 'publish') {
        if (!tu_steps((int)$t['id'])) throw new InvalidArgumentException('Ein Tutorial ohne Schritte kann nicht veröffentlicht werden.');
        $db->prepare("UPDATE tu_tutorials SET status = 'published', review_note = '', reviewer_id = ?, published = CASE WHEN published > 0 THEN published ELSE ? END, updated = ? WHERE id = ?")
           ->execute([(int)$u['id'], time(), time(), (int)$t['id']]);
        audit('Tutorial veröffentlicht', $t['title'], 'info', $u);
    } elseif ($decision === 'reject') {
        if (mb_strlen($note) < 3) throw new InvalidArgumentException('Bitte einen Hinweis für die Überarbeitung angeben.');
        $db->prepare("UPDATE tu_tutorials SET status = 'rejected', review_note = ?, reviewer_id = ?, updated = ? WHERE id = ?")->execute([$note, (int)$u['id'], time(), (int)$t['id']]);
        audit('Tutorial zur Überarbeitung zurück', $t['title'] . ': ' . $note, 'info', $u);
    } elseif ($decision === 'unpublish') {
        $db->prepare("UPDATE tu_tutorials SET status = 'rejected', review_note = ?, reviewer_id = ?, updated = ? WHERE id = ?")->execute([$note !== '' ? $note : 'Von der Redaktion zurückgezogen.', (int)$u['id'], time(), (int)$t['id']]);
        audit('Tutorial zurückgezogen', $t['title'] . ($note !== '' ? ': ' . $note : ''), 'warn', $u);
    } else throw new InvalidArgumentException('Unbekannte Entscheidung.');
}
/** Tutorial löschen (Autorin: eigene; Prüfer: alle) */
function tu_delete(?array $u, array $t): void {
    $u = gm_require_user($u);
    if (!tu_can_edit($u, $t)) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    $steps = tu_steps((int)$t['id']);
    $db = c93_db();
    foreach (['DELETE FROM tu_steps WHERE tutorial_id = ?', 'DELETE FROM tu_feedback WHERE tutorial_id = ?', 'DELETE FROM tu_seen WHERE tutorial_id = ?', 'DELETE FROM tu_tutorials WHERE id = ?'] as $sql) $db->prepare($sql)->execute([(int)$t['id']]);
    foreach ($steps as $s) gm_img_delete((string)$s['image']);
    audit('Tutorial gelöscht', $t['title'], 'warn', $u);
}

/** Besucher-Kennung für Feedback/Aufrufe: Konto oder (Gäste) nicht umkehrbare IP-Kennung */
function tu_voter(?array $u): string { return $u ? 'u:' . (int)$u['id'] : 'g:' . gm_ip_hash(); }

/** „Hat geholfen?“ – eine Antwort je Besucher, änderbar; Zähler werden neu berechnet */
function tu_feedback(?array $u, array $t, bool $helpful): void {
    $u = gm_require_user($u);   // nur angemeldet (Gäste bekommen kein Cookie, also auch keinen Formular-Schlüssel)
    if ($t['status'] !== 'published') throw new InvalidArgumentException('Tutorial nicht gefunden.');
    gm_rate('tu-fb', (int)$u['id'], 10);
    if ((int)$t['author_id'] === (int)$u['id']) throw new InvalidArgumentException('Für eigene Tutorials kannst du nicht abstimmen.');
    $db = c93_db();
    $db->prepare('INSERT INTO tu_feedback (tutorial_id, voter, helpful, created) VALUES (?, ?, ?, ?) ON CONFLICT(tutorial_id, voter) DO UPDATE SET helpful = excluded.helpful, created = excluded.created')
       ->execute([(int)$t['id'], tu_voter($u), $helpful ? 1 : 0, time()]);
    $db->prepare('UPDATE tu_tutorials SET helpful_yes = (SELECT COUNT(*) FROM tu_feedback WHERE tutorial_id = ? AND helpful = 1), helpful_no = (SELECT COUNT(*) FROM tu_feedback WHERE tutorial_id = ? AND helpful = 0) WHERE id = ?')
       ->execute([(int)$t['id'], (int)$t['id'], (int)$t['id']]);
}
function tu_my_feedback(?array $u, int $tid): ?bool {
    $st = c93_db()->prepare('SELECT helpful FROM tu_feedback WHERE tutorial_id = ? AND voter = ?');
    $st->execute([$tid, tu_voter($u)]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v === 1;
}
/** Aufruf zählen (höchstens einmal je Besucher und 6 Stunden; nicht für die Autorin) */
function tu_count_view(?array $u, array $t): void {
    if ($t['status'] !== 'published' || ($u && (int)$u['id'] === (int)$t['author_id'])) return;
    $db = c93_db();
    $v = tu_voter($u);
    $st = $db->prepare('SELECT ts FROM tu_seen WHERE tutorial_id = ? AND voter = ?');
    $st->execute([(int)$t['id'], $v]);
    $ts = $st->fetchColumn();
    if ($ts !== false && (int)$ts > time() - 6 * 3600) return;
    $db->prepare('INSERT INTO tu_seen (tutorial_id, voter, ts) VALUES (?, ?, ?) ON CONFLICT(tutorial_id, voter) DO UPDATE SET ts = excluded.ts')->execute([(int)$t['id'], $v, time()]);
    $db->prepare('UPDATE tu_tutorials SET views = views + 1 WHERE id = ?')->execute([(int)$t['id']]);
    if (random_int(1, 200) === 1) $db->prepare('DELETE FROM tu_seen WHERE ts < ?')->execute([time() - 7 * 86400]);
}
