<?php
declare(strict_types=1);
/**
 * Roadmap-Board (Roadmap.php): Hilfen für die vier Spalten „Verfolgt – Planung – In Arbeit – Fertig“ und die Versions-Übersicht.
 *
 *  - rm_topic_label(): Themenname ohne Versionsnummer (nur zur ANZEIGE – die internen Gruppennamen bleiben, denn Stimmen und Status
 *    hängen am Schlüssel rm_key(Gruppe, Punkt) und würden sonst verwaist).
 *  - rm_followed(): „Verfolgt“ = öffentliche Ideen aus dem Rückmelde-Center (feedback_items), für die mindestens ein Team-Mitglied
 *    (Recht feedback.manage) gestimmt hat („gefällt mir“ des Teams). Nur lesen, keine neue Tabelle. Nie Fehlermeldungen, nie
 *    zurückgehaltene/ausgeblendete, zusammengeführte, erledigte oder abgelehnte Einträge, nie Namen der Einreichenden.
 *  - rm_releases_cached(): Versionen aus dem Zwischenspeicher von changelog.php – hier nie ein Netzwerkaufruf.
 *  - rm_release_highlights(): Kurzfassung eines Release-Textes; 18+-Zeilen werden zu „🔞 ***“.
 */
require_once __DIR__ . '/roadmapvote.php';   // rm_adult()
require_once __DIR__ . '/changelog.php';     // cl_md(), cl_ver()

/** Themenname ohne führende Versionsnummer/-bereiche: „5.3 – Android 2.0“ → „Android 2.0“, „Bereits erschienen: 5.0 – 5.2“ → „Bereits erschienen“, „Phase 2 – Konto“ → „Konto“ */
function rm_topic_label(string $group): string {
    $g = trim($group);
    $ver = '\d+(?:\.\d+)*(?:\.x)?';
    $rng = $ver . '(?:\s*[–-]\s*' . $ver . ')?';
    $g = (string)preg_replace('/\s*[:–-]\s*' . $rng . '\s*$/u', '', $g);                       // „Bereits erschienen: 5.0 – 5.2“
    $g = (string)preg_replace('/^(?:v\s*)?' . $rng . '\s*(?:[–:-]\s*|\s+)/iu', '', $g);          // „5.3 – “, „6.0 – “, „9.9: “
    $g = (string)preg_replace('/^Phase\s+\d+\s*[–:-]\s*/iu', '', $g);                            // „Phase 0 – “
    $g = trim($g);
    return $g !== '' ? $g : trim($group);
}

/** Team-Mitglieder unter diesen Konto-IDs (Recht feedback.manage) */
function rm_team_ids(array $uids): array {
    $out = [];
    foreach (array_unique(array_map('intval', $uids)) as $u) if ($u > 0 && fb_is_team($u)) $out[] = $u;
    return $out;
}

/**
 * „Verfolgt“: [['id','title','product','product_label','votes'], …], meistgewählt zuerst. Fehlt das Rückmelde-Center (Modul oder Tabellen), kommt [].
 * Rein lesend; ruft bewusst nicht fb_schema() auf (kein Anlegen von Tabellen durch die Roadmap).
 */
function rm_followed(int $limit = 30): array {
    try {
        if (!is_file(__DIR__ . '/feedback.php')) return [];
        require_once __DIR__ . '/feedback.php';
        $db = site_db();
        $tabs = db_tables($db);
        if (!in_array('feedback_items', $tabs, true) || !in_array('feedback_votes', $tabs, true)) return [];
        $base = "i.kind = 'idea' AND i.hold = 0 AND i.merged_into = 0 AND i.status NOT IN ('done', 'rejected')";
        $st = $db->query('SELECT DISTINCT v.user_id FROM feedback_votes v JOIN feedback_items i ON i.id = v.item_id WHERE ' . $base);
        $team = rm_team_ids($st->fetchAll(PDO::FETCH_COLUMN));
        if (!$team) return [];
        $st = $db->query('SELECT i.* FROM feedback_items i WHERE ' . $base . ' AND EXISTS (SELECT 1 FROM feedback_votes v WHERE v.item_id = i.id AND v.user_id IN (' . implode(',', $team) . '))
            ORDER BY i.votes DESC, i.created DESC, i.id DESC LIMIT 200');
        $out = [];
        foreach ($st->fetchAll() as $r) {
            if (!fb_can_see($r, 0, false)) continue;                       // wie für einen Gast
            $title = (string)$r['title'];
            if (rm_adult('', $title)) continue;                             // 18+-Wörter nie auf der öffentlichen Seite
            $out[] = ['id' => (int)$r['id'], 'title' => $title, 'product' => (string)$r['product'], 'product_label' => (string)(FB_PRODUCTS[$r['product']] ?? ''), 'votes' => (int)$r['votes']];
            if (count($out) >= $limit) break;
        }
        return $out;
    } catch (Throwable $e) {
        error_log('rm_followed: ' . $e->getMessage());
        return [];
    }
}

/** Versionen aus dem Zwischenspeicher von changelog.php (nie Netzwerk); [] wenn noch nichts gespeichert ist */
function rm_releases_cached(): array {
    $f = DATA_DIR . '/cache/changelog_releases.json';
    $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($j)) return [];
    $out = [];
    foreach ($j as $r) if (is_array($r) && preg_match('/^\d+\.\d+\.\d+$/', (string)($r['v'] ?? ''))) $out[] = $r;
    usort($out, fn($a, $b) => version_compare((string)$b['v'], (string)$a['v']));
    return $out;
}

/** Kurzfassung eines Release-Textes → [Titel, HTML]; höchstens $max Listenpunkte der ersten Ebene, 18+-Zeilen als „🔞 ***“ */
function rm_release_highlights(string $body, int $max = 8): array {
    $md = str_replace("\r", '', $body);
    $keep = []; $n = 0; $heading = false;
    foreach (explode("\n", $md) as $l) {
        if (preg_match('/^\|/', $l)) break;                                  // Download-Tabelle: Ende des Textes
        if (preg_match('/^###\s+(.*)$/', $l, $h)) { if (!$heading) { $keep[] = rm_adult('', $h[1]) ? '### 🔞 ***' : $l; $heading = true; } continue; }   // erste Überschrift = Titel, weitere weglassen
        if (!preg_match('/^[-*]\s+(.*)$/', $l, $m)) continue;                // nur Punkte der ersten Ebene
        if ($n >= $max) break;
        $line = rm_adult('', $m[1]) ? '- 🔞 ***' : $l;
        if ($line === '- 🔞 ***' && end($keep) === $line) continue;           // mehrere 18+-Zeilen hintereinander nur einmal
        $keep[] = $line; $n++;
    }
    return cl_md(implode("\n", $keep));
}
