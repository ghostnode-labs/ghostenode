<?php
/**
 * 9.4 Archiv aller Versionen und Ankündigungen (archiv.php).
 *
 * Eine Seite für alle Versionshinweise der GhostNode-Produkte – keine zweite Datenhaltung:
 *  - VRC Nexus      → cl_fetch()  (inc/modules/changelog.php, öffentliche GitHub-Releases, 30 min Zwischenspeicher)
 *  - D2 Nexus, Bot  → rel_fetch() (inc/modules/releases.php, ebenfalls GitHub-Releases mit Zwischenspeicher)
 *  - Webseite und Ankündigungen → Tabelle archive_notes in der Site-Datenbank (Admin → 🗄 Archiv, Recht archive.manage);
 *    GitHub kennt die Webseite nicht, und Ankündigungen sind keine Programm-Versionen.
 * Filter: Produkt, Jahr, Suche (Titel + Text); Dauerlink je Eintrag: archiv.php?p=<produkt>&v=<version oder Kürzel>.
 *
 * 🔞-Regel: Details zu 🔞-Funktionen stehen öffentlich nie im Archiv. Jede Zeile mit 🔞 wird zu „🔞 ***“ (samt eingerückter Unterpunkte,
 * bei einer Überschrift mit 🔞 der ganze Abschnitt) – egal ob der Text aus GitHub oder aus dem Admin kommt (ar_nsfw_clean).
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/changelog.php';
require_once __DIR__ . '/releases.php';

const AR_SCHEMA = '1';
const AR_PER_PAGE = 24;
/** Schlüssel => [Symbol, Name, Art]; Art: release = aus GitHub, note = eigene Einträge aus dem Admin */
const AR_PRODUCTS = [
    'vrc'  => ['🥽', 'VRC Nexus', 'release'],
    'd2'   => ['💠', 'D2 Nexus', 'release'],
    'bot'  => ['🤖', 'Discord-Bot', 'release'],
    'web'  => ['🌐', 'Webseite', 'note'],
    'news' => ['📢', 'Ankündigungen', 'note'],
];

class ArError extends RuntimeException {}

function ar_db(): PDO { ar_schema(); return site_db(); }

function ar_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('archive_schema', '0') === AR_SCHEMA && in_array('archive_notes', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS archive_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, product TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL,
        body TEXT NOT NULL DEFAULT '', published INTEGER NOT NULL DEFAULT 1, ts INTEGER NOT NULL DEFAULT 0, author_id INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_archive_notes_pt ON archive_notes (product, ts)');
    set_setting('archive_schema', AR_SCHEMA);
}

// ---------- 🔞-Schutz ----------
/** Markdown-Text von 🔞-Details befreien: Zeile → „🔞 ***“, Unterpunkte und Abschnitte darunter entfallen */
function ar_nsfw_clean(string $md): string {
    $md = str_replace("\r", '', $md);
    if (!str_contains($md, '🔞')) return $md;
    $out = []; $skipIndent = -1; $skipSection = false;
    foreach (explode("\n", $md) as $l) {
        $isHead = (bool)preg_match('/^#{1,6}\s/', $l);
        if ($isHead) { $skipSection = false; $skipIndent = -1; }
        if ($skipSection) continue;
        if ($skipIndent >= 0) {
            if (trim($l) === '') { $out[] = $l; continue; }
            if (strlen($l) - strlen(ltrim($l)) > $skipIndent) continue;
            $skipIndent = -1;
        }
        if (str_contains($l, '🔞')) {
            if ($isHead) { $out[] = preg_replace('/^(#{1,6}\s).*$/u', '$1🔞 ***', $l); $skipSection = true; continue; }
            $ind = strlen($l) - strlen(ltrim($l));
            $out[] = preg_match('/^(\s*[-*]\s+)/', $l, $m) ? $m[1] . '🔞 ***' : '🔞 ***';
            $skipIndent = $ind;
            continue;
        }
        $out[] = $l;
    }
    return implode("\n", $out);
}

// ---------- Hilfen ----------
function ar_product(string $p): ?array { return AR_PRODUCTS[$p] ?? null; }

/** Versions-Anzeige je Produkt (VRC Nexus: ab 10 Datums-Version) */
function ar_label(string $p, string $v): string {
    return $p === 'vrc' ? cl_ver($v) : (in_array($p, ['d2', 'bot'], true) ? 'v' . $v : $v);
}

/** Kürzel aus einem Titel: nur a–z, 0–9, Bindestrich */
function ar_slugify(string $t): string {
    $t = mb_strtolower($t);
    $t = strtr($t, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $t = (string)preg_replace('/[^a-z0-9]+/', '-', $t);
    return trim(substr(trim($t, '-'), 0, 50), '-');
}

/** Text → reiner Text für Suche/Auszug (Markdown-Zeichen weg) */
function ar_plain(string $md): string {
    $md = ar_nsfw_clean($md);
    $md = (string)preg_replace('/^\|.*$/m', ' ', $md);
    $md = (string)preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $md);
    $md = (string)preg_replace('/[#*`>_|]+/', ' ', $md);
    return trim((string)preg_replace('/\s+/u', ' ', $md));
}
function ar_excerpt(string $md, int $n = 200): string { return mb_strimwidth(ar_plain($md), 0, $n, ' …'); }

/** Titel + HTML eines Eintrags (kleines, sicheres Markdown wie der Changelog; 🔞-Details vorher entfernt) */
function ar_render(array $en): array {
    [$t, $h] = cl_md(ar_nsfw_clean((string)$en['body']));
    return [$t !== '' ? $t : (string)$en['title'], $h];
}

/** Titel aus der ersten „###“-Überschrift, sonst „Produkt Version“ */
function ar_title(string $p, string $v, string $body): string {
    $body = ar_nsfw_clean($body);
    if (preg_match('/^###\s+(.*)$/m', $body, $m)) {
        $t = trim((string)preg_replace('/^New in [\d.]+\s*[–-]\s*/u', '', $m[1]));
        $t = trim(str_replace(['*', '`'], '', $t));
        if ($t !== '' && !preg_match('/^New in [\d.]+$/', $t)) return mb_substr($t, 0, 140);
    }
    return AR_PRODUCTS[$p][1] . ' ' . ar_label($p, $v);
}

// ---------- Einträge einsammeln ----------
/** Alle Einträge (neueste zuerst). $only = nur diese Produkte. Fehlt GitHub, bleiben die übrigen Quellen. */
function ar_entries(?array $only = null): array {
    $out = [];
    foreach (AR_PRODUCTS as $p => [$ic, $name, $kind]) {
        if ($only !== null && !in_array($p, $only, true)) continue;
        if ($kind === 'release') {
            try { $rel = $p === 'vrc' ? cl_fetch() : rel_fetch($p); } catch (Throwable $e) { $rel = []; }
            foreach ($rel as $r) {
                $ts = strtotime((string)($r['date'] ?? '')) ?: 0;
                $out[] = ['p' => $p, 'v' => (string)$r['v'], 'label' => ar_label($p, (string)$r['v']), 'title' => ar_title($p, (string)$r['v'], (string)$r['body']), 'ts' => $ts,
                          'body' => (string)$r['body'], 'url' => (string)($r['url'] ?? ''), 'assets' => (array)($r['assets'] ?? []), 'pre' => !empty($r['pre']), 'kind' => 'release'];
            }
        } else {
            $st = ar_db()->prepare('SELECT * FROM archive_notes WHERE product = ? AND published = 1 ORDER BY ts DESC, id DESC');
            $st->execute([$p]);
            foreach ($st->fetchAll() as $n) {
                $out[] = ['p' => $p, 'v' => (string)$n['slug'], 'label' => $p === 'web' ? 'Webseite' : 'Ankündigung', 'title' => (string)$n['title'], 'ts' => (int)$n['ts'], 'body' => (string)$n['body'],
                          'url' => '', 'assets' => [], 'pre' => false, 'kind' => $p === 'web' ? 'web' : 'announce'];
            }
        }
    }
    usort($out, fn($a, $b) => $b['ts'] <=> $a['ts'] ?: strcmp($a['p'] . $b['v'], $b['p'] . $a['v']));
    return $out;
}

/** Jahre mit Einträgen, neueste zuerst */
function ar_years(array $entries): array {
    $y = [];
    foreach ($entries as $e) if ($e['ts'] > 0) $y[(int)date('Y', $e['ts'])] = true;
    krsort($y);
    return array_keys($y);
}

/** Filter: p = Produkt, year = Jahr, q = Suchtext (alle Wörter müssen vorkommen), pre = Vorabversionen zeigen */
function ar_filter(array $entries, array $f): array {
    $p = (string)($f['p'] ?? ''); $year = (int)($f['year'] ?? 0);
    $words = array_values(array_filter(preg_split('/\s+/u', mb_strtolower(mb_substr(trim((string)($f['q'] ?? '')), 0, 80))) ?: [], fn($w) => $w !== ''));
    return array_values(array_filter($entries, function ($e) use ($p, $year, $words) {
        if ($p !== '' && $e['p'] !== $p) return false;
        if ($year > 0 && ($e['ts'] <= 0 || (int)date('Y', $e['ts']) !== $year)) return false;
        if ($words) {
            $hay = mb_strtolower($e['label'] . ' ' . $e['title'] . ' ' . ar_plain($e['body']));
            foreach ($words as $w) if (!str_contains($hay, $w)) return false;
        }
        return true;
    }));
}

/** ein Eintrag über den Dauerlink (Produkt + Version/Kürzel) mit Nachbarn im selben Produkt */
function ar_find(string $p, string $v, ?array $entries = null): ?array {
    if (!isset(AR_PRODUCTS[$p]) || $v === '' || strlen($v) > 80) return null;
    $list = array_values(array_filter($entries ?? ar_entries([$p]), fn($e) => $e['p'] === $p));
    foreach ($list as $i => $e) {
        if ($e['v'] === $v) return $e + ['newer' => $list[$i - 1] ?? null, 'older' => $list[$i + 1] ?? null];
    }
    return null;
}

/** Dauerlink */
function ar_link(array $e): string { return 'archiv.php?p=' . rawurlencode($e['p']) . '&v=' . rawurlencode($e['v']); }

// ---------- eigene Einträge (Webseite, Ankündigungen) ----------
function ar_note_clean(array $in): array {
    $p = (string)($in['product'] ?? '');
    if (!in_array($p, ['web', 'news'], true)) throw new ArError('Bitte „Webseite“ oder „Ankündigung“ wählen.');
    $title = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($in['title'] ?? '')));
    if (mb_strlen($title) < 4 || mb_strlen($title) > 140) throw new ArError('Titel: 4 bis 140 Zeichen.');
    $body = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace("\r", '', (string)($in['body'] ?? ''))));
    if (mb_strlen($body) < 10 || mb_strlen($body) > 20000) throw new ArError('Text: 10 bis 20000 Zeichen.');
    $date = (string)($in['date'] ?? '');
    $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? (strtotime($date . ' 12:00:00') ?: 0) : 0;
    if ($ts <= 0) throw new ArError('Datum: bitte JJJJ-MM-TT.');
    $clean = ar_nsfw_clean($body);
    return ['product' => $p, 'title' => $title, 'body' => $clean, 'ts' => $ts, 'published' => !empty($in['published']) ? 1 : 0, 'nsfw_cut' => $clean !== str_replace("\r", '', $body)];
}
/** speichern (id 0 = neu); liefert [id, Hinweis] */
function ar_note_save(array $in, array $actor, int $id = 0): array {
    $c = ar_note_clean($in);
    $db = ar_db(); $now = time();
    if ($id > 0) {
        $st = $db->prepare('SELECT id FROM archive_notes WHERE id = ?'); $st->execute([$id]);
        if (!$st->fetchColumn()) throw new ArError('Eintrag nicht gefunden.');
        $db->prepare('UPDATE archive_notes SET product = ?, title = ?, body = ?, published = ?, ts = ?, updated = ? WHERE id = ?')->execute([$c['product'], $c['title'], $c['body'], $c['published'], $c['ts'], $now, $id]);
    } else {
        $base = date('Ymd', $c['ts']) . '-' . (ar_slugify($c['title']) ?: 'eintrag'); $slug = $base; $i = 2;
        $ck = $db->prepare('SELECT COUNT(*) FROM archive_notes WHERE slug = ?');
        while (true) { $ck->execute([$slug]); if (!(int)$ck->fetchColumn()) break; $slug = $base . '-' . $i++; }
        $db->prepare('INSERT INTO archive_notes (product, slug, title, body, published, ts, author_id, created, updated) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$c['product'], $slug, $c['title'], $c['body'], $c['published'], $c['ts'], (int)($actor['id'] ?? 0), $now, $now]);
        $id = (int)$db->lastInsertId();
    }
    audit('Archiv: Eintrag gespeichert', '#' . $id . ' ' . $c['title']);
    return [$id, $c['nsfw_cut'] ? '🔞-Details wurden entfernt (öffentlich steht dort „🔞 ***“).' : ''];
}
function ar_note_delete(int $id): void {
    ar_db()->prepare('DELETE FROM archive_notes WHERE id = ?')->execute([$id]);
    audit('Archiv: Eintrag gelöscht', '#' . $id);
}
function ar_note(int $id): ?array {
    $st = ar_db()->prepare('SELECT * FROM archive_notes WHERE id = ?'); $st->execute([$id]);
    return $st->fetch() ?: null;
}
function ar_notes_all(): array {
    return ar_db()->query('SELECT * FROM archive_notes ORDER BY ts DESC, id DESC')->fetchAll();
}
