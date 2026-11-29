<?php
/**
 * 9.3 Showcase-Seite mit wöchentlichen Highlights (showcase.php).
 *
 *  - Redaktion (Recht showcase.edit) wählt je ISO-Woche (z. B. 2026-W48) Einträge aus: Wettbewerbs-Gewinner, Tutorials, Plugins,
 *    VRChat-Welten/-Avatare, Beiträge oder beliebige Links (Portfolio) – jeweils mit eigenem Bild (Upload) oder dem Bild der Quelle.
 *  - Archiv aller vergangenen Wochen. Fremde Bilder werden nie direkt eingebunden (kein Nachladen von Fremdservern).
 *  - Vorschläge (abschaltbar, Einstellung sc_suggest): Gewinner beendeter Wettbewerbe, meist hilfreiche und meistgesehene Tutorials,
 *    meistgeladene Plugins des Marktplatzes – nur Inhalte, die es auf der Seite gibt und die öffentlich sind.
 */
require_once __DIR__ . '/gnmedia.php';
require_once __DIR__ . '/contests.php';
require_once __DIR__ . '/tutorials.php';

const SC_KINDS = ['contest' => ['🏆', 'Wettbewerbs-Gewinner'], 'tutorial' => ['📘', 'Tutorial'], 'plugin' => ['🧩', 'Plugin'], 'world' => ['🌍', 'VRChat-Welt'],
                  'avatar' => ['🧍', 'VRChat-Avatar'], 'post' => ['📝', 'Beitrag'], 'link' => ['🔗', 'Portfolio / Link']];
const SC_MAX_PER_WEEK = 24;

function sc_items(string $week): array {
    c93_schema();
    $st = c93_db()->prepare('SELECT * FROM sc_items WHERE week = ? ORDER BY pos, id');
    $st->execute([$week]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function sc_item(int $id): ?array {
    $st = c93_db()->prepare('SELECT * FROM sc_items WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Wochen mit Einträgen (neueste zuerst), nur bis zur aktuellen Woche (künftige Wochen sieht nur die Redaktion) */
function sc_weeks(bool $withFuture = false): array {
    c93_schema();
    $rows = c93_db()->query('SELECT week, COUNT(*) AS n FROM sc_items GROUP BY week ORDER BY week DESC')->fetchAll(PDO::FETCH_ASSOC);
    $now = gm_week_now();
    return array_values(array_filter($rows, fn($r) => $withFuture || strcmp((string)$r['week'], $now) <= 0));
}

/** Eintrag aus einer Quelle der Seite (src = entry:ID | tutorial:ID | plugin:ID) – Daten kommen vom Server, nie vom Formular */
function sc_from_source(string $src): ?array {
    if (preg_match('/^entry:(\d+)$/', $src, $m)) {
        $en = ct_entry((int)$m[1]);
        $c = $en ? ct_contest((int)$en['contest_id']) : null;
        if (!$en || !$c || $en['status'] !== 'ok' || $c['status'] !== 'published' || ct_phase($c) !== 'done') return null;
        return ['kind' => 'contest', 'title' => $en['title'], 'description' => 'Gewinner bei „' . $c['title'] . '“ · von ' . gm_user_name((int)$en['user_id']),
                'url' => 'contests.php?c=' . rawurlencode($c['slug']) . '#e' . (int)$en['id'], 'image' => (string)$en['image']];
    }
    if (preg_match('/^tutorial:(\d+)$/', $src, $m)) {
        $t = tu_get((int)$m[1]);
        if (!$t || $t['status'] !== 'published') return null;
        return ['kind' => 'tutorial', 'title' => $t['title'], 'description' => $t['summary'] !== '' ? $t['summary'] : 'Tutorial von ' . gm_user_name((int)$t['author_id']),
                'url' => 'tutorials.php?t=' . rawurlencode($t['slug']), 'image' => tu_cover((int)$t['id'])];
    }
    if (preg_match('/^plugin:([a-z0-9._-]{1,80})$/i', $src, $m)) {
        foreach (sc_market() as $p) if ($p['id'] === $m[1]) return ['kind' => 'plugin', 'title' => $p['name'], 'description' => $p['desc'], 'url' => 'market.php#' . rawurlencode($p['id']), 'image' => ''];
        return null;
    }
    return null;
}
/** freigegebene Plugins des Marktplatzes mit Downloads (optional – ohne Marktplatz leer) */
function sc_market(): array {
    $out = [];
    try {
        require_once __DIR__ . '/market.php';
        foreach (mk_load() as $id => $p) {
            if (!is_array($p) || !function_exists('mk_latest')) continue;
            $v = mk_latest($p);
            if (!$v) continue;
            $out[] = ['id' => (string)($p['id'] ?? $id), 'name' => (string)($v['name'] ?? $id), 'desc' => gm_line((string)($v['description'] ?? ''), 200), 'downloads' => (int)($p['downloads'] ?? 0)];
        }
    } catch (Throwable $e) { /* Marktplatz nicht vorhanden */ }
    usort($out, fn($a, $b) => $b['downloads'] <=> $a['downloads']);
    return $out;
}

/** Eintrag anlegen/ändern → ID. $in: id, week, kind, title, description, url, src (Quelle der Seite), pos */
function sc_save(?array $u, array $in, $file = null): int {
    $u = gm_require_user($u);
    if (!gm_can($u, 'showcase.edit')) throw new InvalidArgumentException('Dafür fehlt dir das Recht „Showcase bearbeiten“.');
    c93_schema();
    gm_rate('sc-save', (int)$u['id'], 30);
    $db = c93_db();
    $id = (int)($in['id'] ?? 0);
    $old = $id > 0 ? sc_item($id) : null;
    if ($id > 0 && !$old) throw new InvalidArgumentException('Eintrag nicht gefunden.');
    $week = gm_week((string)($in['week'] ?? ($old['week'] ?? '')));
    if ($week === '') throw new InvalidArgumentException('Bitte eine Woche im Format JJJJ-Www (z. B. ' . gm_week_now() . ') wählen.');
    $src = trim((string)($in['src'] ?? ($old['src'] ?? '')));
    $data = null;
    if ($src !== '') { $data = sc_from_source($src); if (!$data) throw new InvalidArgumentException('Diese Quelle gibt es nicht (mehr) oder sie ist nicht öffentlich.'); }
    $kind = $data['kind'] ?? (isset(SC_KINDS[(string)($in['kind'] ?? '')]) ? (string)$in['kind'] : 'link');
    if (!$data && in_array($kind, ['contest', 'tutorial', 'plugin'], true)) throw new InvalidArgumentException('Gewinner, Tutorials und Plugins bitte über die Vorschläge übernehmen.');
    $title = gm_line((string)($in['title'] ?? '') ?: (string)($data['title'] ?? ''), 100);
    if (mb_strlen($title) < 2) throw new InvalidArgumentException('Bitte einen Titel angeben.');
    $desc = gm_line((string)($in['description'] ?? '') ?: (string)($data['description'] ?? ''), 300);
    if ($data) $url = $data['url'];
    elseif ($kind === 'world' || $kind === 'avatar') $url = gm_vrc_link((string)($in['url'] ?? ''), $kind);
    else $url = gm_https((string)($in['url'] ?? ''));
    if ($url === '') throw new InvalidArgumentException('Bitte einen Link angeben.');
    if (!$old) {
        $st = $db->prepare('SELECT COUNT(*) FROM sc_items WHERE week = ?'); $st->execute([$week]);
        if ((int)$st->fetchColumn() >= SC_MAX_PER_WEEK) throw new InvalidArgumentException('Höchstens ' . SC_MAX_PER_WEEK . ' Einträge je Woche.');
        if ($src !== '') { $st = $db->prepare('SELECT COUNT(*) FROM sc_items WHERE week = ? AND src = ?'); $st->execute([$week, $src]); if ((int)$st->fetchColumn()) throw new InvalidArgumentException('Diese Quelle steht in der Woche schon.'); }
    }
    $img = gm_img_store((int)$u['id'], $file);
    if ($img === '') $img = $old ? (string)$old['image'] : (string)($data['image'] ?? '');
    if ($old) {
        $db->prepare('UPDATE sc_items SET week = ?, kind = ?, title = ?, description = ?, url = ?, image = ?, src = ? WHERE id = ?')->execute([$week, $kind, $title, $desc, $url, $img, $src, $id]);
        if ($img !== (string)$old['image']) gm_img_delete((string)$old['image']);
    } else {
        $st = $db->prepare('SELECT COALESCE(MAX(pos), 0) + 1 FROM sc_items WHERE week = ?'); $st->execute([$week]);
        $db->prepare('INSERT INTO sc_items (week, kind, title, description, url, image, src, pos, created_by, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$week, $kind, $title, $desc, $url, $img, $src, (int)$st->fetchColumn(), (int)$u['id'], time()]);
        $id = (int)$db->lastInsertId();
    }
    audit($old ? 'Showcase-Eintrag geändert' : 'Showcase-Eintrag hinzugefügt', $week . ': ' . $title, 'info', $u);
    return $id;
}
function sc_delete(?array $u, int $id): void {
    $u = gm_require_user($u);
    if (!gm_can($u, 'showcase.edit') && !gm_can($u, 'contests.manage')) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    $it = sc_item($id);
    if (!$it) throw new InvalidArgumentException('Eintrag nicht gefunden.');
    c93_db()->prepare('DELETE FROM sc_items WHERE id = ?')->execute([$id]);
    gm_img_delete((string)$it['image']);
    audit('Showcase-Eintrag entfernt', $it['week'] . ': ' . $it['title'], 'info', $u);
}
function sc_move(?array $u, int $id, int $dir): void {
    $u = gm_require_user($u);
    if (!gm_can($u, 'showcase.edit')) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
    $it = sc_item($id);
    if (!$it) throw new InvalidArgumentException('Eintrag nicht gefunden.');
    $ids = array_map(fn($r) => (int)$r['id'], sc_items((string)$it['week']));
    $i = array_search($id, $ids, true);
    $j = $i + ($dir < 0 ? -1 : 1);
    if ($i === false || $j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $up = c93_db()->prepare('UPDATE sc_items SET pos = ? WHERE id = ?');
    foreach ($ids as $p => $x) $up->execute([$p + 1, $x]);
}

/** Vorschläge für eine Woche: [['src', 'kind', 'title', 'why'], …] ohne bereits gewählte */
function sc_suggestions(string $week, int $limit = 12): array {
    if (setting('sc_suggest', '1') !== '1') return [];
    $taken = array_flip(array_filter(array_column(sc_items($week), 'src')));
    $out = [];
    $add = function (string $src, string $kind, string $title, string $why) use (&$out, $taken) { if (!isset($taken[$src]) && !isset($out[$src])) $out[$src] = compact('src', 'kind', 'title', 'why'); };
    foreach (ct_recent_winners() as $w) $add('entry:' . (int)$w['entry']['id'], 'contest', $w['entry']['title'], '🏆 Platz 1' . ($w['tie'] ? ' (geteilt)' : '') . ' · ' . $w['contest']['title'] . ' · ' . $w['category']['name'] . ' · ' . $w['points'] . ' Punkte');
    foreach (tu_list(['sort' => 'helpful']) as $i => $t) { if ($i >= 4 || (int)$t['helpful_yes'] < 1) break; $add('tutorial:' . (int)$t['id'], 'tutorial', $t['title'], '👍 ' . (int)$t['helpful_yes'] . '× „hat geholfen“'); }
    foreach (tu_list(['sort' => 'views']) as $i => $t) { if ($i >= 4 || (int)$t['views'] < 1) break; $add('tutorial:' . (int)$t['id'], 'tutorial', $t['title'], '👁 ' . (int)$t['views'] . ' Aufrufe'); }
    foreach (array_slice(sc_market(), 0, 4) as $p) if ($p['downloads'] > 0) $add('plugin:' . $p['id'], 'plugin', $p['name'], '⬇ ' . $p['downloads'] . ' Downloads');
    return array_slice(array_values($out), 0, $limit);
}
