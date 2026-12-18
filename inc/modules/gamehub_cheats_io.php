<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Cheats-JSON (Format „ghostnode-cheats-v1“, docs/gamehub-cheats-json.md): Prüfen (Trockenlauf), Importieren, Rückgängig, Export.
 * Nur für gamehub.moderate. Gleiche Regeln wie beim Einreichen (gh_cheat_text), Spielzuordnung nie geraten, Dubletten übersprungen.
 */
require_once __DIR__ . '/gamehub.php';

const GH_CIO_FORMAT = 'ghostnode-cheats-v1';
const GH_CIO_MAX_BYTES = 2097152;
const GH_CIO_MAX_ROWS = 5000;
const GH_CIO_DEPTH = 6;

function gh_cio_allowed(?array $u): void {
    if (!$u) throw new GhRule('Bitte zuerst anmelden.');
    if (!gh_is_moderator($u)) { audit('Aktion verweigert', 'Fehlendes Recht: gamehub.moderate (Cheats-Import)', 'warn', $u); throw new GhRule('Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS['gamehub.moderate'][0] ?? 'gamehub.moderate') . '“.'); }
}

/** JSON sicher lesen und das Gerüst streng prüfen → ['source', 'rows'] */
function gh_cio_parse(string $raw): array {
    if (strlen($raw) > GH_CIO_MAX_BYTES) throw new GhRule('Die Datei ist zu groß (höchstens 2 MB).');
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
    try { $j = json_decode($raw, true, GH_CIO_DEPTH, JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { throw new GhRule(stripos($e->getMessage(), 'depth') !== false ? 'Das JSON ist zu tief verschachtelt (höchstens ' . GH_CIO_DEPTH . ' Ebenen).' : 'Kein gültiges JSON.'); }
    if (!is_array($j) || array_is_list($j) || ($j['format'] ?? null) !== GH_CIO_FORMAT) throw new GhRule('Falsches Format – erwartet wird „' . GH_CIO_FORMAT . '“.');
    $src = $j['source'] ?? null;
    if (!is_string($src) || trim($src) === '') throw new GhRule('„source“ (Herkunft) ist Pflicht.');
    if (mb_strlen($src) > 100 || preg_match('/[\x00-\x1F]/', $src)) throw new GhRule('„source“ ist zu lang (höchstens 100 Zeichen) oder enthält Steuerzeichen.');
    $rows = $j['cheats'] ?? null;
    if (!is_array($rows) || !array_is_list($rows)) throw new GhRule('„cheats“ muss eine Liste sein.');
    if (count($rows) > GH_CIO_MAX_ROWS) throw new GhRule('Zu viele Einträge (höchstens ' . GH_CIO_MAX_ROWS . ').');
    return ['source' => trim($src), 'rows' => $rows];
}

/** Spiel zuordnen: QID > Steam-ID > Titel(+Jahr); nur eindeutig → [qid, '']; sonst [0, Grund] */
function gh_cio_game($g, Db $db): array {
    if (!is_array($g) || array_is_list($g) && $g) return [0, 'Spielangabe fehlt oder hat falsche Form'];
    if (isset($g['qid'])) {
        $q = is_string($g['qid']) ? gh_qid_parse($g['qid']) : 0;
        if ($q <= 0) return [0, 'QID ungültig'];
        return gh_game($q, $db) ? [$q, ''] : [0, 'QID nicht gefunden'];
    }
    if (isset($g['steam'])) {
        if (!(is_int($g['steam']) && $g['steam'] > 0) && !(is_string($g['steam']) && preg_match('/^\d{1,10}$/', $g['steam']))) return [0, 'Steam-ID ungültig'];
        $st = $db->prepare('SELECT qid FROM games WHERE steam_id = ? AND deleted = 0 LIMIT 3'); $st->execute([(string)$g['steam']]);
        $r = $st->fetchAll(PDO::FETCH_COLUMN);
        return count($r) === 1 ? [(int)$r[0], ''] : [0, $r ? 'Steam-ID nicht eindeutig' : 'Steam-ID nicht gefunden'];
    }
    if (isset($g['title'])) {
        if (!is_string($g['title']) || ($n = gh_norm($g['title'])) === '') return [0, 'Titel ungültig'];
        $year = $g['year'] ?? null;
        if ($year !== null && !(is_int($year) && $year >= 1940 && $year <= 2100)) return [0, 'Jahr ungültig'];
        $sql = 'SELECT qid FROM games WHERE deleted = 0 AND (n_en = ? OR n_de = ?)' . ($year !== null ? ' AND rel_year = ?' : '') . ' LIMIT 3';
        $st = $db->prepare($sql); $st->execute($year !== null ? [$n, $n, $year] : [$n, $n]);
        $r = $st->fetchAll(PDO::FETCH_COLUMN);
        return count($r) === 1 ? [(int)$r[0], ''] : [0, $r ? 'Titel nicht eindeutig (mehrere Spiele)' : 'Titel nicht gefunden'];
    }
    return [0, 'Spielangabe: qid, steam oder title nötig'];
}

/** Trockenlauf: je Zeile new | dup | rejected (+Grund); nichts wird geschrieben → ['source', 'items' => [[status, reason, row, qid, platform, kind, title, text, version]], 'new', 'dup', 'rejected'] */
function gh_cio_plan(string $raw, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $p = gh_cio_parse($raw);
    $seen = []; $existing = []; $games = []; $items = []; $cnt = ['new' => 0, 'dup' => 0, 'rejected' => 0];
    foreach ($p['rows'] as $i => $r) {
        $it = ['n' => $i + 1, 'status' => 'rejected', 'reason' => '', 'qid' => 0, 'platform' => '', 'kind' => '', 'title' => '', 'text' => '', 'version' => ''];
        try {
            if (!is_array($r) || array_is_list($r)) throw new GhRule('Eintrag ist kein Objekt');
            foreach (['kind', 'title', 'text'] as $k) if (!isset($r[$k]) || !is_string($r[$k])) throw new GhRule('Feld „' . $k . '“ fehlt oder ist kein Text');
            foreach (['platform', 'version'] as $k) if (isset($r[$k]) && !is_string($r[$k])) throw new GhRule('Feld „' . $k . '“ ist kein Text');
            [$q, $why] = gh_cio_game($r['game'] ?? null, $db);
            if ($q <= 0) throw new GhRule($why);
            $it['qid'] = $q;
            if (!isset(GH_CHEAT_KINDS[$r['kind']])) throw new GhRule('kind muss code, konsole oder tipp sein');
            $games[$q] = $games[$q] ?? gh_game($q, $db);
            if (gh_multi_only($games[$q])) throw new GhRule('Spiel ist laut Wikidata nur Mehrspieler');
            $it['kind'] = $r['kind'];
            $it['title'] = gh_cheat_text($r['title'], 3, GH_CHEAT_TITLE_MAX, 'Titel', false);
            $it['text'] = gh_cheat_text($r['text'], 3, GH_CHEAT_BODY_MAX, 'Text', true);
            foreach (['platform', 'version'] as $k) { $v = gm_line((string)($r[$k] ?? ''), 41); if ($v !== '') gh_cheat_text($v, 1, 40, $k === 'platform' ? 'Plattform' : 'Version', false); $it[$k] = $v; }
            if (!isset($existing[$q])) { $st = $db->prepare('SELECT platform, body FROM cheats WHERE game = ?'); $st->execute([$q]); $existing[$q] = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) $existing[$q][mb_strtolower($e['platform']) . '|' . gh_norm((string)$e['body'])] = 1; }
            $key = mb_strtolower($it['platform']) . '|' . gh_norm($it['text']);
            if (isset($existing[$q][$key]) || isset($seen[$q][$key])) { $it['status'] = 'dup'; $it['reason'] = 'gibt es schon'; $cnt['dup']++; }
            else { $it['status'] = 'new'; $seen[$q][$key] = 1; $cnt['new']++; }
        } catch (GhRule $e) { $it['reason'] = $e->getMessage(); $cnt['rejected']++; }
        $items[] = $it;
    }
    return ['source' => $p['source'], 'items' => $items] + $cnt;
}

/** Importieren: nur neue Zeilen; pending, oder bei $approve direkt freigegeben (nur Moderation). → Bericht + 'import_id' */
function gh_cio_commit(?array $u, string $raw, bool $approve = false, ?Db $db = null): array {
    $u = gm_require_user($u);
    gh_cio_allowed($u);
    if (($why = gh_pause_reason()) !== '') throw new GhRule($why);
    $db = $db ?: gh_db();
    $plan = gh_cio_plan($raw, $db);
    $now = time();
    $db->prepare('INSERT INTO cheat_imports (uid, source, created, n_new, n_dup, n_rejected, approved, status) VALUES (?, ?, ?, ?, ?, ?, ?, \'active\')')
       ->execute([(int)$u['id'], $plan['source'], $now, $plan['new'], $plan['dup'], $plan['rejected'], $approve ? 1 : 0]);
    $iid = (int)$db->lastInsertId();
    $ins = $db->prepare('INSERT INTO cheats (game, platform, kind, title, body, version, author, status, created, reviewed_by, reviewed, import_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $db->beginTransaction();
    try {
        foreach ($plan['items'] as $it) if ($it['status'] === 'new')
            $ins->execute([$it['qid'], $it['platform'], $it['kind'], $it['title'], $it['text'], $it['version'], (int)$u['id'], $approve ? 'approved' : 'pending', $now, $approve ? (int)$u['id'] : 0, $approve ? $now : 0, $iid]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $db->prepare("UPDATE cheat_imports SET status = 'failed' WHERE id = ?")->execute([$iid]); throw new GhRule('Import fehlgeschlagen – nichts übernommen.'); }
    audit('GhostGames: Cheats-Import', '#' . $iid . ' · Quelle „' . mb_substr($plan['source'], 0, 80) . '“ · ' . $plan['new'] . ' neu, ' . $plan['dup'] . ' doppelt, ' . $plan['rejected'] . ' abgelehnt' . ($approve ? ' · direkt freigegeben' : ''), 'info', $u);
    return $plan + ['import_id' => $iid];
}

function gh_cio_list(?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM cheat_imports ORDER BY id DESC LIMIT 30'); $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Import komplett zurücknehmen: alle seine Beiträge (samt Stimmen/Meldungen) weg */
function gh_cio_undo(?array $u, int $id, ?Db $db = null): int {
    $u = gm_require_user($u);
    gh_cio_allowed($u);
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM cheat_imports WHERE id = ?'); $st->execute([$id]);
    $imp = $st->fetch(PDO::FETCH_ASSOC);
    if (!$imp || $imp['status'] !== 'active') throw new GhRule('Import nicht gefunden oder schon rückgängig gemacht.');
    $st = $db->prepare('SELECT id FROM cheats WHERE import_id = ?'); $st->execute([$id]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $cid) foreach (['DELETE FROM cheat_votes WHERE cheat = ?', 'DELETE FROM cheat_reports WHERE cheat = ?', 'DELETE FROM cheats WHERE id = ?'] as $sql) $db->prepare($sql)->execute([(int)$cid]);
    $db->prepare("UPDATE cheat_imports SET status = 'undone' WHERE id = ?")->execute([$id]);
    audit('GhostGames: Cheats-Import rückgängig', '#' . $id . ' · ' . count($ids) . ' Beiträge entfernt', 'warn', $u);
    return count($ids);
}

/** Export freigegebener Cheats (alle oder eines Spiels) im selben Format → JSON-Text */
function gh_cio_export(int $qid = 0, ?Db $db = null): string {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT c.game, c.platform, c.kind, c.title, c.body, c.version FROM cheats c JOIN games g ON g.qid = c.game WHERE c.status = 'approved' AND g.deleted = 0" . ($qid > 0 ? ' AND c.game = ?' : '') . ' ORDER BY c.game, c.id LIMIT ' . GH_CIO_MAX_ROWS);
    $st->execute($qid > 0 ? [$qid] : []);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[] = ['game' => ['qid' => gh_qid_label((int)$r['game'])], 'platform' => $r['platform'], 'kind' => $r['kind'], 'title' => $r['title'], 'text' => $r['body'], 'version' => $r['version']];
    return json_encode(['format' => GH_CIO_FORMAT, 'source' => 'GhostGames Export ' . date('Y-m-d'), 'cheats' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}
