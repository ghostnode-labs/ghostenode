<?php
/**
 * 9.3 Wettbewerbe und Game-Jams mit Abstimmung (Seite contests.php, Verwaltung Admin → 🏆 Community-Inhalte).
 *
 *  - Anlegen: Recht contests.create (eigene) bzw. contests.manage (alle). Titel, Thema, Regeln, Beginn / Einsendeschluss / Abstimmungsende,
 *    Kategorien, max. Einreichungen je Konto, Punkte je Kategorie (1 = eine Stimme je Kategorie, N = N Stimmen auf verschiedene Einreichungen).
 *  - Einreichen (Phase „Einreichen“): angemeldet, Mindest-Kontoalter (Einstellung ct_min_age_submit), Bild-Upload (geprüft, gnmedia.php),
 *    optional Links auf VRChat-Welt/-Avatar oder extern (nur https).
 *  - Abstimmen (Phase „Abstimmung“): nur angemeldete Konten mit Mindestalter (ct_min_age_vote), je Kategorie höchstens N Punkte,
 *    je Einreichung höchstens 1 Punkt, nie für eigene Einreichungen. Stimmen bleiben bis zum Abstimmungsende geheim – auch für Admins
 *    (die Moderation sieht nur, WER abgestimmt hat, nicht wofür, und kann alle Stimmen eines Kontos ungültig machen).
 *  - Ergebnis nach dem Abstimmungsende: Summe gültiger Punkte je Kategorie; Gleichstand = geteilter Platz (1, 1, 3 …).
 *  - Moderation: Einreichungen disqualifizieren/wieder zulassen, Stimmen eines Kontos ungültig machen; alles im Protokoll (audit).
 */
require_once __DIR__ . '/gnmedia.php';

const CT_KINDS = ['contest' => ['🏆', 'Wettbewerb'], 'jam' => ['🎮', 'Game-Jam']];
const CT_STATUS = ['draft' => 'Entwurf (nur für dich sichtbar)', 'published' => 'Veröffentlicht', 'cancelled' => 'Abgesagt'];
const CT_PHASES = ['upcoming' => ['⏳', 'Startet bald'], 'submit' => ['📥', 'Einreichen'], 'vote' => ['🗳', 'Abstimmung'], 'done' => ['🏁', 'Beendet'], 'cancelled' => ['⛔', 'Abgesagt']];
const CT_MAX_CATEGORIES = 10;

function ct_min_age(string $what): int { return max(0, min(365, (int)setting($what === 'vote' ? 'ct_min_age_vote' : 'ct_min_age_submit', $what === 'vote' ? '7' : '1'))); }

function ct_contest(int $id): ?array {
    c93_schema();
    $st = c93_db()->prepare('SELECT * FROM ct_contests WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function ct_contest_by_slug(string $slug): ?array {
    c93_schema();
    $st = c93_db()->prepare('SELECT * FROM ct_contests WHERE slug = ?');
    $st->execute([gm_slug($slug)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function ct_phase(array $c, ?int $now = null): string {
    $now = $now ?? time();
    if ($c['status'] === 'cancelled') return 'cancelled';
    if ($now < (int)$c['starts']) return 'upcoming';
    if ($now < (int)$c['sub_end']) return 'submit';
    if ($now < (int)$c['vote_end']) return 'vote';
    return 'done';
}
function ct_can_edit(?array $u, array $c): bool {
    return gm_can($u, 'contests.manage') || (gm_can($u, 'contests.create') && (int)$c['created_by'] === (int)($u['id'] ?? 0));
}
function ct_visible(?array $u, array $c): bool { return $c['status'] !== 'draft' || ct_can_edit($u, $c); }
/** Alle Wettbewerbe, die die Person sehen darf (laufende zuerst) */
function ct_list(?array $u): array {
    c93_schema();
    $all = c93_db()->query('SELECT c.*, (SELECT COUNT(*) FROM ct_entries e WHERE e.contest_id = c.id AND e.status = \'ok\') AS n_entries FROM ct_contests c ORDER BY c.vote_end DESC, c.id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $order = ['submit' => 0, 'vote' => 1, 'upcoming' => 2, 'done' => 3, 'cancelled' => 4];
    $out = array_values(array_filter($all, fn($c) => ct_visible($u, $c)));
    usort($out, fn($a, $b) => [$order[ct_phase($a)], ct_phase($a) === 'done' ? -(int)$a['vote_end'] : (int)$a['vote_end']] <=> [$order[ct_phase($b)], ct_phase($b) === 'done' ? -(int)$b['vote_end'] : (int)$b['vote_end']]);
    return $out;
}
function ct_categories(int $cid): array {
    $st = c93_db()->prepare('SELECT * FROM ct_categories WHERE contest_id = ? ORDER BY pos, id');
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Wettbewerb anlegen/ändern → ID */
function ct_contest_save(?array $u, array $in, $file = null): int {
    $u = gm_require_user($u);
    $db = c93_db();
    c93_schema();
    $id = (int)($in['id'] ?? 0);
    $old = $id > 0 ? ct_contest($id) : null;
    if ($id > 0 && !$old) throw new InvalidArgumentException('Wettbewerb nicht gefunden.');
    if ($old ? !ct_can_edit($u, $old) : !(gm_can($u, 'contests.create') || gm_can($u, 'contests.manage'))) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    $title = gm_line((string)($in['title'] ?? ''), 100);
    if (mb_strlen($title) < 3) throw new InvalidArgumentException('Bitte einen Titel (mind. 3 Zeichen) angeben.');
    $slug = gm_slug((string)($in['slug'] ?? '') ?: $title);
    if ($slug === '') $slug = 'wettbewerb-' . substr(bin2hex(random_bytes(3)), 0, 6);
    $st = $db->prepare('SELECT id FROM ct_contests WHERE slug = ? AND id <> ?');
    $st->execute([$slug, $id]);
    if ($st->fetchColumn()) throw new InvalidArgumentException('Die Kurzadresse „' . $slug . '“ gibt es schon.');
    $kind = isset(CT_KINDS[(string)($in['kind'] ?? '')]) ? (string)$in['kind'] : 'contest';
    $status = isset(CT_STATUS[(string)($in['status'] ?? '')]) ? (string)$in['status'] : 'draft';
    $starts = gm_parse_dt((string)($in['starts'] ?? ''), 'Beginn');
    $subEnd = gm_parse_dt((string)($in['sub_end'] ?? ''), 'Einsendeschluss');
    $voteEnd = gm_parse_dt((string)($in['vote_end'] ?? ''), 'Ende der Abstimmung');
    if ($subEnd <= $starts) throw new InvalidArgumentException('Der Einsendeschluss muss nach dem Beginn liegen.');
    if ($voteEnd <= $subEnd) throw new InvalidArgumentException('Das Ende der Abstimmung muss nach dem Einsendeschluss liegen.');
    $max = max(1, min(10, (int)($in['max_entries'] ?? 1)));
    $points = max(1, min(5, (int)($in['points'] ?? 1)));
    $cats = [];
    foreach (preg_split('/\r?\n|,/', (string)($in['categories'] ?? '')) as $c) { $c = gm_line($c, 60); if ($c !== '' && !in_array(mb_strtolower($c), array_map('mb_strtolower', $cats), true)) $cats[] = $c; }
    if (!$cats) $cats = ['Gesamt'];
    if (count($cats) > CT_MAX_CATEGORIES) throw new InvalidArgumentException('Höchstens ' . CT_MAX_CATEGORIES . ' Kategorien.');
    $row = [$slug, $kind, $title, gm_line((string)($in['theme'] ?? ''), 160), gm_text((string)($in['rules'] ?? ''), 6000), $starts, $subEnd, $voteEnd, $max, $points, $status, time()];
    // nach Beginn der Abstimmung keine Änderung an Punkten/Kategorien mehr (sonst würden abgegebene Stimmen anders zählen)
    $voted = 0;
    if ($old) { $v = $db->prepare("SELECT COUNT(*) FROM ct_votes WHERE contest_id = ?"); $v->execute([$id]); $voted = (int)$v->fetchColumn(); }
    if ($voted && (int)$old['points'] !== $points) throw new InvalidArgumentException('Es wurde schon abgestimmt – die Punkte je Kategorie lassen sich nicht mehr ändern.');
    // Zeitplan nach Beginn der Abstimmung sperren: sonst ließe sich das Ende vorziehen (Ergebnis sehen) und danach wieder öffnen
    if ($old && $old['status'] === 'published') {
        $ph = ct_phase($old);
        if ($ph === 'done' && ($starts !== (int)$old['starts'] || $subEnd !== (int)$old['sub_end'] || $voteEnd !== (int)$old['vote_end']))
            throw new InvalidArgumentException('Der Wettbewerb ist beendet – der Zeitplan lässt sich nicht mehr ändern.');
        if ($ph === 'vote' && ($starts !== (int)$old['starts'] || $subEnd !== (int)$old['sub_end']))
            throw new InvalidArgumentException('Die Abstimmung läuft – Beginn und Einsendeschluss lassen sich nicht mehr ändern.');
        if ($ph === 'vote' && $voteEnd !== (int)$old['vote_end'] && $voteEnd < time() + 3600)
            throw new InvalidArgumentException('Die Abstimmung läuft – ihr Ende kann frühestens in einer Stunde liegen.');
    }
    $img = gm_img_store((int)$u['id'], $file);
    $prev = '';
    $db->beginTransaction();
    try {
        if ($old) {
            $db->prepare('UPDATE ct_contests SET slug = ?, kind = ?, title = ?, theme = ?, rules = ?, starts = ?, sub_end = ?, vote_end = ?, max_entries = ?, points = ?, status = ?, updated = ? WHERE id = ?')
               ->execute(array_merge($row, [$id]));
        } else {
            $db->prepare('INSERT INTO ct_contests (slug, kind, title, theme, rules, starts, sub_end, vote_end, max_entries, points, status, updated, created_by, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
               ->execute(array_merge($row, [(int)$u['id'], time()]));
            $id = (int)$db->lastInsertId();
        }
        // Kategorien abgleichen: gleiche Namen behalten (Stimmen bleiben), neue anlegen, entfernte nur ohne Stimmen löschen
        $have = [];
        foreach (ct_categories($id) as $c) $have[mb_strtolower($c['name'])] = $c;
        foreach ($cats as $pos => $name) {
            $k = mb_strtolower($name);
            if (isset($have[$k])) { $db->prepare('UPDATE ct_categories SET name = ?, pos = ? WHERE id = ?')->execute([$name, $pos, (int)$have[$k]['id']]); unset($have[$k]); }
            else $db->prepare('INSERT INTO ct_categories (contest_id, name, pos) VALUES (?, ?, ?)')->execute([$id, $name, $pos]);
        }
        foreach ($have as $c) {
            $v = $db->prepare('SELECT COUNT(*) FROM ct_votes WHERE category_id = ?'); $v->execute([(int)$c['id']]);
            if ((int)$v->fetchColumn() > 0) throw new InvalidArgumentException('Die Kategorie „' . $c['name'] . '“ hat schon Stimmen und kann nicht entfernt werden.');
            $db->prepare('DELETE FROM ct_categories WHERE id = ?')->execute([(int)$c['id']]);
        }
        if ($img !== '') {
            $prev = $old ? (string)$old['image'] : '';   // altes Bild erst nach dem Speichern löschen
            $db->prepare('UPDATE ct_contests SET image = ? WHERE id = ?')->execute([$img, $id]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($img !== '') gm_img_delete($img);
        throw $e;
    }
    if ($prev !== '') gm_img_delete($prev);
    audit($old ? 'Wettbewerb geändert' : 'Wettbewerb angelegt', $title . ' (' . $slug . ', ' . $status . ')', 'info', $u);
    return $id;
}
/** Wettbewerb samt Einreichungen und Stimmen löschen (nur contests.manage; Bestätigung mit Kurzadresse) */
function ct_contest_delete(?array $u, int $id, string $confirm): void {
    $u = gm_require_user($u);
    $c = ct_contest($id);
    if (!$c) throw new InvalidArgumentException('Wettbewerb nicht gefunden.');
    if (!gm_can($u, 'contests.manage')) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    if ($confirm !== $c['slug']) throw new InvalidArgumentException('Zum Löschen bitte die Kurzadresse „' . $c['slug'] . '“ eintippen.');
    $db = c93_db();
    $imgs = $db->prepare('SELECT image FROM ct_entries WHERE contest_id = ?'); $imgs->execute([$id]);
    $list = array_merge($imgs->fetchAll(PDO::FETCH_COLUMN), [(string)$c['image']]);
    foreach (['DELETE FROM ct_votes WHERE contest_id = ?', 'DELETE FROM ct_entries WHERE contest_id = ?', 'DELETE FROM ct_categories WHERE contest_id = ?', 'DELETE FROM ct_contests WHERE id = ?'] as $sql) $db->prepare($sql)->execute([$id]);
    foreach ($list as $i) gm_img_delete((string)$i);
    audit('Wettbewerb gelöscht', $c['title'] . ' (' . $c['slug'] . ')', 'warn', $u);
}

// ---------- Einreichungen ----------

function ct_entry(int $id): ?array {
    $st = c93_db()->prepare('SELECT * FROM ct_entries WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function ct_entries(int $cid, bool $withDq = false): array {
    c93_schema();
    $st = c93_db()->prepare('SELECT * FROM ct_entries WHERE contest_id = ?' . ($withDq ? '' : " AND status = 'ok'") . ' ORDER BY created, id');
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function ct_user_entries(int $cid, int $uid): array {
    $st = c93_db()->prepare('SELECT * FROM ct_entries WHERE contest_id = ? AND user_id = ? ORDER BY id');
    $st->execute([$cid, $uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Einreichung anlegen oder eigene ändern (nur in der Phase „Einreichen“) → ID */
function ct_entry_save(?array $u, array $c, array $in, $file = null): int {
    $u = gm_require_user($u);
    $uid = (int)$u['id'];
    if ($c['status'] !== 'published' || ct_phase($c) !== 'submit') throw new InvalidArgumentException('Einreichen ist gerade nicht möglich.');
    $id = (int)($in['id'] ?? 0);
    $old = $id > 0 ? ct_entry($id) : null;
    if ($id > 0 && (!$old || (int)$old['user_id'] !== $uid || (int)$old['contest_id'] !== (int)$c['id'])) throw new InvalidArgumentException('Einreichung nicht gefunden.');
    if ($old && $old['status'] !== 'ok') throw new InvalidArgumentException('Diese Einreichung wurde disqualifiziert.');
    if (gm_account_days($u) < ct_min_age('submit')) throw new InvalidArgumentException('Dein Konto ist noch zu neu zum Einreichen (mind. ' . ct_min_age('submit') . ' Tage).');
    gm_rate('ct-entry', $uid, 6);
    if (!$old && count(ct_user_entries((int)$c['id'], $uid)) >= (int)$c['max_entries']) throw new InvalidArgumentException('Du hast schon die höchste Zahl an Einreichungen (' . (int)$c['max_entries'] . ').');
    $title = gm_line((string)($in['title'] ?? ''), 80);
    if (mb_strlen($title) < 3) throw new InvalidArgumentException('Bitte einen Titel (mind. 3 Zeichen) angeben.');
    $row = [$title, gm_text((string)($in['description'] ?? ''), 2000), gm_vrc_link((string)($in['link_world'] ?? ''), 'world'),
            gm_vrc_link((string)($in['link_avatar'] ?? ''), 'avatar'), gm_https((string)($in['link_ext'] ?? '')), time()];
    if (empty($in['rules_ok']) && !$old) throw new InvalidArgumentException('Bitte bestätige die Regeln (eigenes Werk, keine 18+-Inhalte).');
    $img = gm_img_store($uid, $file);
    if ($img === '' && !$old) throw new InvalidArgumentException('Bitte ein Bild deiner Einreichung hochladen (PNG, JPG oder WebP).');
    $db = c93_db();
    if ($old) {
        $db->prepare('UPDATE ct_entries SET title = ?, description = ?, link_world = ?, link_avatar = ?, link_ext = ?, updated = ? WHERE id = ?')->execute(array_merge($row, [$id]));
        if ($img !== '') { $db->prepare('UPDATE ct_entries SET image = ? WHERE id = ?')->execute([$img, $id]); gm_img_delete((string)$old['image']); }
    } else {
        $db->prepare('INSERT INTO ct_entries (title, description, link_world, link_avatar, link_ext, updated, contest_id, user_id, image, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute(array_merge($row, [(int)$c['id'], $uid, $img, time()]));
        $id = (int)$db->lastInsertId();
    }
    audit($old ? 'Einreichung geändert' : 'Einreichung angelegt', $c['title'] . ': ' . $title, 'info', $u);
    return $id;
}
/** Eigene Einreichung zurückziehen (nur in der Phase „Einreichen“) */
function ct_entry_withdraw(?array $u, int $id): void {
    $u = gm_require_user($u);
    $en = ct_entry($id);
    $c = $en ? ct_contest((int)$en['contest_id']) : null;
    if (!$en || !$c || (int)$en['user_id'] !== (int)$u['id']) throw new InvalidArgumentException('Einreichung nicht gefunden.');
    if (ct_phase($c) !== 'submit') throw new InvalidArgumentException('Zurückziehen geht nur bis zum Einsendeschluss.');
    c93_db()->prepare('DELETE FROM ct_entries WHERE id = ?')->execute([$id]);
    gm_img_delete((string)$en['image']);
    audit('Einreichung zurückgezogen', $c['title'] . ': ' . $en['title'], 'info', $u);
}
/** Moderation: disqualifizieren (mit Grund) oder wieder zulassen */
function ct_entry_moderate(?array $u, int $id, bool $dq, string $reason = ''): void {
    $u = gm_require_user($u);
    $en = ct_entry($id);
    $c = $en ? ct_contest((int)$en['contest_id']) : null;
    if (!$en || !$c) throw new InvalidArgumentException('Einreichung nicht gefunden.');
    if (!ct_can_edit($u, $c)) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    $reason = gm_line($reason, 300);
    if ($dq && mb_strlen($reason) < 3) throw new InvalidArgumentException('Bitte einen Grund für die Disqualifikation angeben.');
    c93_db()->prepare('UPDATE ct_entries SET status = ?, dq_reason = ?, updated = ? WHERE id = ?')->execute([$dq ? 'disqualified' : 'ok', $dq ? $reason : '', time(), $id]);
    audit($dq ? 'Einreichung disqualifiziert' : 'Einreichung wieder zugelassen', $c['title'] . ': ' . $en['title'] . ' (#' . $id . ')' . ($dq ? ' – ' . $reason : ''), 'warn', $u);
}

// ---------- Abstimmung ----------

/** Eigene Stimmen: [category_id => [entry_id, …]] */
function ct_my_votes(int $cid, int $uid): array {
    $st = c93_db()->prepare("SELECT category_id, entry_id FROM ct_votes WHERE contest_id = ? AND user_id = ? AND status = 'ok'");
    $st->execute([$cid, $uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['category_id']][] = (int)$r['entry_id'];
    return $out;
}
function ct_voter_blocked(int $cid, int $uid): bool {
    $st = c93_db()->prepare("SELECT COUNT(*) FROM ct_votes WHERE contest_id = ? AND user_id = ? AND status = 'void'");
    $st->execute([$cid, $uid]);
    return (int)$st->fetchColumn() > 0;
}
/** Warum darf diese Person (noch) nicht abstimmen? null = darf */
function ct_vote_denied(?array $u, array $c): ?string {
    if (!$u) return 'Abstimmen können nur angemeldete Konten.';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if ($c['status'] !== 'published' || ct_phase($c) !== 'vote') return 'Die Abstimmung ist gerade nicht offen.';
    $min = ct_min_age('vote');
    if (gm_account_days($u) < $min) return 'Dein Konto ist noch zu neu zum Abstimmen (mind. ' . $min . ' Tage alt).';
    if (ct_voter_blocked((int)$c['id'], (int)$u['id'])) return 'Deine Stimmen in diesem Wettbewerb wurden von der Moderation gesperrt.';
    return null;
}
/**
 * Stimmen einer Kategorie setzen (ersetzt die bisherigen des Kontos in dieser Kategorie).
 * $entryIds: höchstens „points“ verschiedene, gültige, fremde Einreichungen dieses Wettbewerbs; leer = Stimmen zurücknehmen.
 */
function ct_vote(?array $u, array $c, int $catId, array $entryIds): void { ct_vote_all($u, $c, [$catId => $entryIds], false); }
/**
 * Stimmen mehrerer Kategorien auf einmal setzen (Formular): erst alles prüfen, dann in EINER Transaktion schreiben.
 * $sel: [category_id => [entry_id, …]]; mit $all = true zählen fehlende Kategorien als „keine Stimme“.
 */
function ct_vote_all(?array $u, array $c, array $sel, bool $all = true): void {
    if ($why = ct_vote_denied($u, $c)) throw new InvalidArgumentException($why);
    $uid = (int)$u['id'];
    $cid = (int)$c['id'];
    $cats = [];
    foreach (ct_categories($cid) as $x) $cats[(int)$x['id']] = $x;
    foreach (array_keys($sel) as $k) if (!isset($cats[(int)$k])) throw new InvalidArgumentException('Kategorie nicht gefunden.');
    gm_rate('ct-vote', $uid, 30);
    $valid = [];
    foreach (ct_entries($cid) as $en) $valid[(int)$en['id']] = (int)$en['user_id'];
    $plan = [];
    foreach ($cats as $catId => $cat) {
        if (!$all && !array_key_exists($catId, $sel)) continue;
        $raw = is_array($sel[$catId] ?? null) ? $sel[$catId] : [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), fn($x) => $x > 0)));
        if (count($ids) > (int)$c['points']) throw new InvalidArgumentException('In „' . $cat['name'] . '“ hast du ' . (int)$c['points'] . ((int)$c['points'] === 1 ? ' Stimme.' : ' Stimmen (je Einreichung eine).'));
        foreach ($ids as $eid) {
            if (!isset($valid[$eid])) throw new InvalidArgumentException('Diese Einreichung gibt es nicht (mehr).');
            if ($valid[$eid] === $uid) throw new InvalidArgumentException('Für eigene Einreichungen kannst du nicht abstimmen.');
        }
        $plan[$catId] = $ids;
    }
    $db = c93_db();
    $db->beginTransaction();
    try {
        $del = $db->prepare("DELETE FROM ct_votes WHERE category_id = ? AND user_id = ? AND status = 'ok'");
        $ins = $db->prepare('INSERT INTO ct_votes (contest_id, category_id, entry_id, user_id, points, iph, created) VALUES (?, ?, ?, ?, 1, ?, ?)');
        foreach ($plan as $catId => $ids) {
            $del->execute([$catId, $uid]);
            foreach ($ids as $eid) $ins->execute([$cid, $catId, $eid, $uid, gm_ip_hash(), time()]);
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
/**
 * Moderation: alle Abstimmenden eines Wettbewerbs – OHNE ihre Wahl (Stimmgeheimnis).
 * Je Konto: Anzahl Stimmen, Kontoalter, ob dieselbe IP-Kennung bei anderen Abstimmenden vorkommt, gesperrt ja/nein.
 */
function ct_voters(int $cid): array {
    $st = c93_db()->prepare("SELECT user_id, COUNT(*) AS n, SUM(CASE WHEN status = 'void' THEN 1 ELSE 0 END) AS nvoid, MIN(created) AS first, MAX(iph) AS iph FROM ct_votes WHERE contest_id = ? GROUP BY user_id ORDER BY MIN(created)");
    $st->execute([$cid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $ipc = [];
    $all = c93_db()->prepare('SELECT DISTINCT user_id, iph FROM ct_votes WHERE contest_id = ?');
    $all->execute([$cid]);
    foreach ($all->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['iph'] !== '') $ipc[$r['iph']][(int)$r['user_id']] = 1;
    $out = [];
    foreach ($rows as $r) {
        $u = user_load((int)$r['user_id']);
        $shared = 0;
        $q = c93_db()->prepare('SELECT DISTINCT iph FROM ct_votes WHERE contest_id = ? AND user_id = ?');
        $q->execute([$cid, (int)$r['user_id']]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $h) if ($h !== '' && isset($ipc[$h])) $shared = max($shared, count($ipc[$h]) - 1);
        $out[] = ['user_id' => (int)$r['user_id'], 'name' => gm_user_name((int)$r['user_id']), 'n' => (int)$r['n'], 'void' => (int)$r['nvoid'] > 0,
                  'days' => $u ? gm_account_days($u) : 0.0, 'shared_ip' => $shared, 'first' => (int)$r['first']];
    }
    return $out;
}
/** Moderation: alle Stimmen eines Kontos in einem Wettbewerb ungültig machen bzw. wiederherstellen */
function ct_voter_void(?array $u, int $cid, int $voter, bool $void): int {
    $u = gm_require_user($u);
    $c = ct_contest($cid);
    if (!$c) throw new InvalidArgumentException('Wettbewerb nicht gefunden.');
    if (!ct_can_edit($u, $c)) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    $st = c93_db()->prepare('UPDATE ct_votes SET status = ? WHERE contest_id = ? AND user_id = ? AND status = ?');
    $st->execute([$void ? 'void' : 'ok', $cid, $voter, $void ? 'ok' : 'void']);
    $n = $st->rowCount();
    audit($void ? 'Stimmen ungültig gemacht' : 'Stimmen wiederhergestellt', $c['title'] . ': Konto ' . gm_user_name($voter) . ' (#' . $voter . '), ' . $n . ' Stimmen', 'warn', $u);
    return $n;
}

/** Wie viele Konten haben abgestimmt (Zahl ist auch während der Abstimmung unkritisch) */
function ct_voter_count(int $cid): int {
    $st = c93_db()->prepare("SELECT COUNT(DISTINCT user_id) FROM ct_votes WHERE contest_id = ? AND status = 'ok'");
    $st->execute([$cid]);
    return (int)$st->fetchColumn();
}

/**
 * Ergebnis – erst nach dem Abstimmungsende (vorher null, auch für Admins).
 * [['category' => …, 'rows' => [['entry' => …, 'points' => n, 'place' => p, 'tie' => bool], …]], …]
 * Gleichstand: gleicher Platz, der nächste Platz wird übersprungen (1, 1, 3). Reihenfolge bei Gleichstand: frühere Einreichung zuerst (nur Anzeige).
 */
function ct_results(array $c, ?int $now = null): ?array {
    if ($c['status'] !== 'published' || ct_phase($c, $now) !== 'done') return null;
    $cid = (int)$c['id'];
    $entries = ct_entries($cid);
    $st = c93_db()->prepare("SELECT v.category_id, v.entry_id, SUM(v.points) AS pts FROM ct_votes v JOIN ct_entries e ON e.id = v.entry_id
        WHERE v.contest_id = ? AND v.status = 'ok' AND e.status = 'ok' AND v.user_id <> e.user_id GROUP BY v.category_id, v.entry_id");
    $st->execute([$cid]);
    $pts = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $pts[(int)$r['category_id']][(int)$r['entry_id']] = (int)$r['pts'];
    $out = [];
    foreach (ct_categories($cid) as $cat) {
        $rows = [];
        foreach ($entries as $en) $rows[] = ['entry' => $en, 'points' => $pts[(int)$cat['id']][(int)$en['id']] ?? 0];
        usort($rows, fn($a, $b) => [$b['points'], (int)$a['entry']['created'], (int)$a['entry']['id']] <=> [$a['points'], (int)$b['entry']['created'], (int)$b['entry']['id']]);
        $place = 0; $prev = null;
        foreach ($rows as $i => &$r) {
            if ($prev !== $r['points']) { $place = $i + 1; $prev = $r['points']; }
            $r['place'] = $place;
        }
        unset($r);
        $count = array_count_values(array_column($rows, 'place'));
        foreach ($rows as &$r) $r['tie'] = $r['points'] > 0 && ($count[$r['place']] ?? 0) > 1;
        unset($r);
        $out[] = ['category' => $cat, 'rows' => $rows];
    }
    return $out;
}

/** Gewinner (Platz 1 mit mind. 1 Punkt) aus Wettbewerben, die in den letzten $days Tagen geendet haben – für Showcase-Vorschläge */
function ct_recent_winners(int $days = 45): array {
    c93_schema();
    $st = c93_db()->prepare("SELECT * FROM ct_contests WHERE status = 'published' AND vote_end <= ? AND vote_end > ? ORDER BY vote_end DESC LIMIT 10");
    $st->execute([time(), time() - $days * 86400]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        foreach ((array)ct_results($c) as $res) foreach ($res['rows'] as $r) if ($r['place'] === 1 && $r['points'] > 0)
            $out[] = ['contest' => $c, 'category' => $res['category'], 'entry' => $r['entry'], 'points' => $r['points'], 'tie' => $r['tie']];
    }
    return $out;
}
