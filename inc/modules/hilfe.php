<?php
/**
 * 9.4 Hilfe-Wiki (hilfe.php): Hilfe-Artikel zu VRC Nexus & Co. in Deutsch, Englisch, Französisch und Japanisch.
 *
 *  - Je Artikel eine Sprachfassung (help_texts), Rückfall: gewünschte Sprache → Englisch → Deutsch → irgendeine; die Seite sagt, wenn eine Fassung fehlt.
 *  - Kategorien (help_cats) mit Titeln je Sprache, Suche (Titel, Stichwörter, Zusammenfassung, Text; alle Wörter müssen vorkommen),
 *    Verlinkung zwischen Artikeln mit [[slug]] oder [[slug|Text]].
 *  - Bearbeiten nur mit dem Recht help.edit (Admin → 📚 Hilfe-Wiki): jede Änderung ist eine Version (help_revs, letzte 60 je Artikel und Sprache),
 *    Vergleich mit Zeilen-Diff und Wiederherstellen (legt wieder eine neue Version an – nichts geht verloren).
 *  - Import: kleines Admin-Werkzeug nimmt hochgeladene Dateien (index.json + <sprache>/<artikel>.md, wie die Offline-Hilfe der App) entgegen;
 *    zur Laufzeit wird nie ein anderes Repository gelesen.
 *  - Text: kleines Markdown (## Überschriften, Listen, **fett**, *kursiv*, `Code`, ```Codeblöcke```, > Zitat, [Text](https://…)). ALLES wird
 *    zuerst als Text maskiert (kein HTML aus Artikeln), Links nur https/mailto bzw. interne Artikel. 🔞-Details werden beim Speichern entfernt
 *    (wie im Archiv: Zeile → „🔞 ***“); das Wiki ist öffentlich.
 *  - 🔞 Anleitungen (docs/hilfe/de/*.md) dürfen einen gekennzeichneten 18+-Block enthalten: Zeile „:::18+“ … Zeile „:::“ (nicht verschachtelt).
 *    Ausgeliefert wird er NUR über hw_md_guide($md, true) – hilfe.php ruft das nur, wenn die Person das zentrale 18+-Tor besteht
 *    (botsso_verified18 → v18_allowed: Verified 18+ auch manuell, NSFW an, kein Not-Aus, kein Ein-Klick-Privat). Überall sonst (hw_md, Wiki-Artikel,
 *    Import, Zusammenfassung, Karten, Suche, Beschreibung) wird er entfernt. Fail closed: fehlt das „:::“ oder steht darin ein zweites „:::18+“,
 *    fällt der ganze Rest ab dem öffnenden „:::18+“ weg.
 * Tabellen in der Site-Datenbank (SQLite und MySQL über die Db-Übersetzung); Einrichtung über hw_schema().
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/archive.php';   // ar_nsfw_clean

const HW_SCHEMA = '1';
const HW_LANGS = ['de' => 'Deutsch', 'en' => 'English', 'fr' => 'Français', 'ja' => '日本語'];
const HW_MAX_BODY = 12000;
const HW_KEEP_REVS = 60;
const HW_IMPORT_MAX_FILES = 120;
const HW_IMPORT_MAX_BYTES = 65536;

class HwError extends RuntimeException {}

function hw_db(): PDO { hw_schema(); return site_db(); }

function hw_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('help_schema', '0') === HW_SCHEMA && in_array('help_texts', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS help_cats (slug TEXT PRIMARY KEY, icon TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 0, titles TEXT NOT NULL DEFAULT '{}')");
    $db->exec("CREATE TABLE IF NOT EXISTS help_articles (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, cat TEXT NOT NULL DEFAULT '', icon TEXT NOT NULL DEFAULT '',
        sort INTEGER NOT NULL DEFAULT 0, hidden INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_help_articles_cat ON help_articles (cat, sort)');
    $db->exec("CREATE TABLE IF NOT EXISTS help_texts (id INTEGER PRIMARY KEY AUTOINCREMENT, article_id INTEGER NOT NULL, lang TEXT NOT NULL, title TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '',
        keywords TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '', rev INTEGER NOT NULL DEFAULT 1, updated INTEGER NOT NULL DEFAULT 0, updated_by INTEGER NOT NULL DEFAULT 0, UNIQUE (article_id, lang))");
    $db->exec("CREATE TABLE IF NOT EXISTS help_revs (id INTEGER PRIMARY KEY AUTOINCREMENT, article_id INTEGER NOT NULL, lang TEXT NOT NULL, rev INTEGER NOT NULL DEFAULT 1, title TEXT NOT NULL DEFAULT '',
        summary TEXT NOT NULL DEFAULT '', keywords TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '', saved INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_help_revs_art ON help_revs (article_id, lang, rev)');
    set_setting('help_schema', HW_SCHEMA);
}

// ---------- Hilfen ----------
function hw_q(string $sql, array $a = []): array { $st = hw_db()->prepare($sql); $st->execute($a); $r = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); return $r; }
function hw_cut(string $s, int $n, bool $multi = false): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $multi ? $s : str_replace(["\n", "\t"], ' ', $s));
    $s = $multi ? rtrim($s) : trim((string)preg_replace('/\s+/u', ' ', $s));
    return mb_substr($s, 0, $n);
}
function hw_slug(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    return substr($s, 0, 60);
}
function hw_lang(string $l, string $default = 'de'): string { $l = strtolower(substr(trim($l), 0, 2)); return isset(HW_LANGS[$l]) ? $l : $default; }
/** Sprache aus ?l=, sonst aus Accept-Language (kein Cookie, nichts gespeichert), sonst Deutsch */
function hw_pick_lang(?string $get, string $accept = ''): string {
    if ($get !== null && $get !== '') return hw_lang($get);
    foreach (explode(',', $accept) as $part) { $c = strtolower(substr(trim($part), 0, 2)); if (isset(HW_LANGS[$c])) return $c; }
    return 'de';
}
function hw_fallback_chain(string $lang): array { return array_values(array_unique([$lang, 'en', 'de', 'fr', 'ja'])); }
function hw_body_clean(string $body): string { return hw_cut(ar_nsfw_clean(hw18_strip(hw_cut($body, HW_MAX_BODY * 2, true))), HW_MAX_BODY, true); }   // Wiki ist öffentlich: 18+-Blöcke nie speichern

// ---------- 🔞 gekennzeichnete 18+-Blöcke (nur Anleitungen aus docs/hilfe/de, nur hinter dem Tor) ----------
const HW18_OPEN_RX = '/^\s*:::\s*18\s*\+{1,2}\s*$/u';   // „:::18+“ (tolerant: Leerzeichen, „18++“)
const HW18_CLOSE_RX = '/^\s*:::\s*$/u';
/**
 * Fail closed bei Tippfehlern: jede Zeile, die wie ein 18+-Marker AUSSIEHT (≥ 2 Doppelpunkte auch in Unicode-Varianten, davor BOM/unsichtbare
 * Zeichen, Zitat-/Listenzeichen; danach „18“, „１８“, „nsfw“, „🔞“, „adult“ …), öffnet ebenfalls einen Block – sonst stünde ein falsch
 * geschriebener Block öffentlich da. Schließen nur mit dem genauen „:::“ (HW18_CLOSE_RX).
 */
const HW18_LOOSE_RX = '/^[\s\x{FEFF}\x{200B}-\x{200D}\x{2060}>*\-]*(?:[:\x{FF1A}\x{FE55}\x{FE13}\x{2236}\x{A789}\x{02F8}\x{05C3}]\s*){2,}[^\pL\pN]{0,4}(?:18|\x{FF11}\x{FF18}|nsfw|adult|\x{1F51E}|ab\s*18|ü\s*18)/iu';
const HW18_TITLE = '🔞 Nur für Verified 18+';
/** Öffnet diese Zeile einen 18+-Block? Regex-Fehler zählt als ja (fail closed). */
function hw18_is_open(string $l): bool {
    $a = preg_match(HW18_OPEN_RX, $l); $b = preg_match(HW18_LOOSE_RX, $l);
    return $a !== 0 || $b !== 0;
}
/**
 * Markdown → Abschnitte [[bool istBlock, string text], …] in Reihenfolge. Fail closed: ein „:::18+“ ohne schließendes „:::“ oder mit einem
 * zweiten „:::18+“ darin → alles ab dem öffnenden „:::18+“ fällt weg. Ein einzelnes „:::“ außerhalb eines Blocks wird entfernt.
 * Ein „:::“ innerhalb eines ```-Codeblocks im 18+-Block schließt ihn nicht (sonst stünde der Rest öffentlich da).
 * Ungültiges UTF-8 wird vorher ersetzt (sonst scheitern die /u-Ausdrücke still und ein Marker würde übersehen).
 */
function hw18_parts(string $md): array {
    if (!mb_check_encoding($md, 'UTF-8')) $md = mb_scrub($md, 'UTF-8');
    $parts = []; $buf = []; $blk = null; $fence = false;
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $md)) as $l) {
        if ($blk === null) {
            if (hw18_is_open($l)) { if ($buf) $parts[] = [false, implode("\n", $buf)]; $buf = []; $blk = []; $fence = false; continue; }
            if (preg_match(HW18_CLOSE_RX, $l)) continue;
            $buf[] = $l;
            continue;
        }
        if (preg_match('/^\s*```/', $l)) $fence = !$fence;
        if (hw18_is_open($l)) return $parts;                             // verschachtelt → Rest weg
        if (!$fence && preg_match(HW18_CLOSE_RX, $l)) { $parts[] = [true, implode("\n", $blk)]; $blk = null; continue; }
        $blk[] = $l;
    }
    if ($blk !== null) return $parts;                                  // nicht geschlossen → Rest weg
    if ($buf) $parts[] = [false, implode("\n", $buf)];
    return $parts;
}
/** Markdown ohne jeden 18+-Block (für alles Öffentliche: Suche, Karten, Beschreibung, Wiki, Export) */
function hw18_strip(string $md): string {
    return implode("\n\n", array_map(fn($p) => $p[1], array_filter(hw18_parts($md), fn($p) => !$p[0])));
}
/** Enthält der Text einen 18+-Marker (auch unbalanciert)? – nur zur Kennzeichnung, nie für die Freigabe */
function hw18_has(string $md): bool {
    if (!mb_check_encoding($md, 'UTF-8')) $md = mb_scrub($md, 'UTF-8');
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $md)) as $l) if (hw18_is_open($l)) return true;
    return false;
}
/**
 * DAS Tor für 18+-Blöcke der Anleitungen: angemeldet, nicht in „Ansicht als Rolle“ (wie g18_gate), zentrales 18+-Tor (botsso_verified18 →
 * v18_allowed: Verified 18+ auch manuell, NSFW an, kein Not-Aus, kein Ein-Klick-Privat, kein Bann/Dienstkonto). Jeder Fehler → nein.
 */
function hw18_viewer_ok(?array $me): bool {
    try {
        if (!$me || empty($me['id']) || !empty($me['preview'])) return false;
        require_once __DIR__ . '/botsso.php';
        return botsso_verified18($me);
    } catch (Throwable $e) { return false; }
}
/**
 * Anleitung rendern. $adult = Ergebnis des zentralen 18+-Tors für die anschauende Person (botsso_verified18) – nur dann erscheinen die Blöcke,
 * gerahmt und mit der Überschrift HW18_TITLE; sonst fehlen sie spurlos (kein Hinweis, keine Lücke).
 */
function hw_md_guide(string $md, bool $adult, string $lang = 'de', array $known = []): string {
    $out = []; $n = 0;
    foreach (hw18_parts($md) as [$isBlock, $text]) {
        if (!$isBlock) { $h = hw_md($text, $lang, $known); if ($h !== '') $out[] = $h; continue; }
        if (!$adult) continue;
        $n++;
        $out[] = '<section class="hw-18" aria-labelledby="hw18-' . $n . '"><h3 class="hw-18-h" id="hw18-' . $n . '">' . e(HW18_TITLE) . '</h3>' . "\n" . hw_md($text, $lang, $known) . '</section>';
    }
    return implode("\n", $out);
}

// ---------- Kategorien ----------
function hw_cats(string $lang = 'de'): array {
    $out = [];
    foreach (hw_q('SELECT slug, icon, sort, titles FROM help_cats ORDER BY sort, slug') as $r) {
        $t = json_decode((string)$r['titles'], true); $t = is_array($t) ? $t : [];
        $title = '';
        foreach (hw_fallback_chain($lang) as $l) if (!empty($t[$l])) { $title = (string)$t[$l]; break; }
        $out[] = ['slug' => (string)$r['slug'], 'icon' => (string)$r['icon'], 'sort' => (int)$r['sort'], 'titles' => $t, 'title' => $title !== '' ? $title : (string)$r['slug']];
    }
    return $out;
}
function hw_cat_save(string $slug, string $icon, int $sort, array $titles): string {
    $slug = hw_slug($slug);
    if ($slug === '') throw new HwError('Kategorie-Kennung fehlt.');
    $clean = [];
    foreach (HW_LANGS as $l => $_) { $t = hw_cut((string)($titles[$l] ?? ''), 60); if ($t !== '') $clean[$l] = $t; }
    if (!$clean) throw new HwError('Mindestens ein Titel nötig.');
    $db = hw_db();
    $db->prepare('INSERT OR REPLACE INTO help_cats (slug, icon, sort, titles) VALUES (?, ?, ?, ?)')->execute([$slug, mb_substr(hw_cut($icon, 8), 0, 4), max(0, min(999, $sort)), json_encode($clean, JSON_UNESCAPED_UNICODE)]);
    return $slug;
}
function hw_cat_delete(string $slug): void {
    $db = hw_db();
    $db->prepare("UPDATE help_articles SET cat = '' WHERE cat = ?")->execute([$slug]);
    $db->prepare('DELETE FROM help_cats WHERE slug = ?')->execute([$slug]);
}

// ---------- Artikel ----------
function hw_article_row(string $slug): ?array { $r = hw_q('SELECT * FROM help_articles WHERE slug = ?', [$slug]); return $r[0] ?? null; }
function hw_article_id(int $id): ?array { $r = hw_q('SELECT * FROM help_articles WHERE id = ?', [$id]); return $r[0] ?? null; }
/** Sprachfassungen eines Artikels: lang => Zeile */
function hw_texts(int $articleId): array {
    $o = [];
    foreach (hw_q('SELECT * FROM help_texts WHERE article_id = ?', [$articleId]) as $r) $o[(string)$r['lang']] = $r;
    return $o;
}

/**
 * Anlegen/Ändern einer Sprachfassung (und der Artikel-Daten Kategorie, Symbol, Reihenfolge, versteckt).
 * $in: slug, lang, title, summary, keywords, body, cat, icon, sort, hidden, note. Gibt [articleId, rev] zurück; unveränderter Text legt keine neue Version an.
 */
function hw_save(array $in, int $uid, string $source = ''): array {
    $slug = hw_slug((string)($in['slug'] ?? ''));
    $lang = hw_lang((string)($in['lang'] ?? ''), '');
    if ($slug === '') throw new HwError('Kennung (Adresse) fehlt.');
    if ($lang === '') throw new HwError('Sprache fehlt.');
    $title = hw_cut((string)($in['title'] ?? ''), 120);
    if ($title === '') throw new HwError('Titel fehlt.');
    $summary = hw_cut((string)($in['summary'] ?? ''), 300);
    $keywords = hw_cut((string)($in['keywords'] ?? ''), 400);
    $body = hw_body_clean((string)($in['body'] ?? ''));
    $note = hw_cut((string)($in['note'] ?? $source), 120);
    $db = hw_db();
    $now = time();
    $a = hw_article_row($slug);
    $cat = array_key_exists('cat', $in) ? hw_slug((string)$in['cat']) : ($a['cat'] ?? '');
    $icon = array_key_exists('icon', $in) ? mb_substr(hw_cut((string)$in['icon'], 8), 0, 4) : ($a['icon'] ?? '');
    $sort = array_key_exists('sort', $in) ? max(0, min(9999, (int)$in['sort'])) : (int)($a['sort'] ?? 0);
    $hidden = array_key_exists('hidden', $in) ? (empty($in['hidden']) ? 0 : 1) : (int)($a['hidden'] ?? 0);
    if ($cat !== '' && !hw_q('SELECT slug FROM help_cats WHERE slug = ?', [$cat])) throw new HwError('Unbekannte Kategorie.');
    if (!$a) {
        $db->prepare('INSERT INTO help_articles (slug, cat, icon, sort, hidden, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$slug, $cat, $icon, $sort, $hidden, $now, $now]);
        $a = hw_article_row($slug);
    } else {
        $db->prepare('UPDATE help_articles SET cat = ?, icon = ?, sort = ?, hidden = ?, updated = ? WHERE id = ?')->execute([$cat, $icon, $sort, $hidden, $now, (int)$a['id']]);
    }
    $aid = (int)$a['id'];
    $old = hw_texts($aid)[$lang] ?? null;
    if ($old && $old['title'] === $title && $old['summary'] === $summary && $old['keywords'] === $keywords && $old['body'] === $body) return [$aid, (int)$old['rev']];
    $rev = $old ? (int)$old['rev'] + 1 : 1;
    if ($old) $db->prepare('UPDATE help_texts SET title = ?, summary = ?, keywords = ?, body = ?, rev = ?, updated = ?, updated_by = ? WHERE id = ?')->execute([$title, $summary, $keywords, $body, $rev, $now, $uid, (int)$old['id']]);
    else $db->prepare('INSERT INTO help_texts (article_id, lang, title, summary, keywords, body, rev, updated, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$aid, $lang, $title, $summary, $keywords, $body, $rev, $now, $uid]);
    $db->prepare('INSERT INTO help_revs (article_id, lang, rev, title, summary, keywords, body, saved, user_id, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$aid, $lang, $rev, $title, $summary, $keywords, $body, $now, $uid, $note]);
    // nur die letzten HW_KEEP_REVS Versionen behalten
    if ($rev > HW_KEEP_REVS) $db->prepare('DELETE FROM help_revs WHERE article_id = ? AND lang = ? AND rev <= ?')->execute([$aid, $lang, $rev - HW_KEEP_REVS]);
    return [$aid, $rev];
}
function hw_delete(int $aid): void {
    $db = hw_db();
    foreach (['help_revs', 'help_texts'] as $t) $db->prepare("DELETE FROM $t WHERE article_id = ?")->execute([$aid]);
    $db->prepare('DELETE FROM help_articles WHERE id = ?')->execute([$aid]);
}
function hw_delete_lang(int $aid, string $lang): void {
    $db = hw_db();
    $db->prepare('DELETE FROM help_texts WHERE article_id = ? AND lang = ?')->execute([$aid, $lang]);
}

/** Artikel zum Anzeigen: Fassung in der gewünschten Sprache oder der nächste Rückfall. null = gibt es nicht (oder versteckt, wenn $edit false). */
function hw_get(string $slug, string $lang, bool $edit = false): ?array {
    $a = hw_article_row(hw_slug($slug));
    if (!$a || (!$edit && !empty($a['hidden']))) return null;
    $texts = hw_texts((int)$a['id']);
    if (!$texts) return null;
    foreach (hw_fallback_chain($lang) as $l) if (isset($texts[$l])) { $t = $texts[$l]; break; }
    if (!isset($t)) $t = reset($texts);
    return ['article' => $a, 'text' => $t, 'lang' => (string)$t['lang'], 'fallback' => $t['lang'] !== $lang, 'langs' => array_keys($texts)];
}
/** Liste für Übersicht/Suche: je veröffentlichtem Artikel die Fassung in $lang (Rückfall) */
function hw_list(string $lang, bool $withHidden = false): array {
    $arts = hw_q('SELECT * FROM help_articles' . ($withHidden ? '' : ' WHERE hidden = 0') . ' ORDER BY sort, slug');
    $by = [];
    foreach (hw_q('SELECT * FROM help_texts') as $t) $by[(int)$t['article_id']][(string)$t['lang']] = $t;
    $out = [];
    foreach ($arts as $a) {
        $texts = $by[(int)$a['id']] ?? [];
        if (!$texts) continue;
        $t = null;
        foreach (hw_fallback_chain($lang) as $l) if (isset($texts[$l])) { $t = $texts[$l]; break; }
        $t ??= reset($texts);
        $out[] = ['slug' => (string)$a['slug'], 'cat' => (string)$a['cat'], 'icon' => (string)$a['icon'], 'sort' => (int)$a['sort'], 'hidden' => (int)$a['hidden'], 'id' => (int)$a['id'],
            'title' => (string)$t['title'], 'summary' => (string)$t['summary'], 'keywords' => (string)$t['keywords'], 'body' => (string)$t['body'], 'lang' => (string)$t['lang'], 'fallback' => $t['lang'] !== $lang, 'langs' => array_keys($texts)];
    }
    return $out;
}
/** Suche: alle Wörter müssen irgendwo vorkommen; Titel zählt am meisten. Gibt Treffer absteigend nach Punkten zurück. */
function hw_search(string $q, string $lang): array {
    $terms = array_values(array_filter(array_unique(preg_split('/\s+/u', mb_strtolower(hw_cut($q, 80))) ?: []), fn($t) => mb_strlen($t) >= 2));
    if (!$terms) return [];
    $res = [];
    foreach (hw_list($lang) as $a) {
        $score = 0; $ok = true;
        $f = ['title' => mb_strtolower($a['title']), 'kw' => mb_strtolower($a['keywords']), 'sum' => mb_strtolower($a['summary']), 'body' => mb_strtolower($a['body'])];
        foreach ($terms as $t) {
            $s = (mb_substr_count($f['title'], $t) ? 8 : 0) + (mb_substr_count($f['kw'], $t) ? 4 : 0) + (mb_substr_count($f['sum'], $t) ? 3 : 0) + min(3, mb_substr_count($f['body'], $t));
            if ($s === 0) { $ok = false; break; }
            $score += $s;
        }
        if (!$ok) continue;
        $a['score'] = $score;
        $a['snippet'] = hw_snippet($a['body'] !== '' ? $a['body'] : $a['summary'], $terms[0]);
        $res[] = $a;
    }
    usort($res, fn($x, $y) => $y['score'] <=> $x['score'] ?: strcmp($x['title'], $y['title']));
    return $res;
}
function hw_snippet(string $body, string $term, int $len = 140): string {
    $plain = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[#*`>\[\]|]+/u', ' ', $body)));
    $p = mb_stripos($plain, $term);
    $start = $p === false ? 0 : max(0, $p - 40);
    return ($start > 0 ? '… ' : '') . mb_substr($plain, $start, $len) . (mb_strlen($plain) > $start + $len ? ' …' : '');
}

// ---------- Versionen, Diff, Wiederherstellen ----------
function hw_revs(int $aid, string $lang): array { return hw_q('SELECT id, rev, title, saved, user_id, note FROM help_revs WHERE article_id = ? AND lang = ? ORDER BY rev DESC', [$aid, $lang]); }
function hw_rev(int $id): ?array { $r = hw_q('SELECT * FROM help_revs WHERE id = ?', [$id]); return $r[0] ?? null; }
/** Zeilen-Diff (LCS) → Liste von [Zeichen, Zeile] mit ' ' gleich, '-' entfernt, '+' neu. Sehr lange Texte: Zeilenvergleich ohne LCS. */
function hw_diff(string $old, string $new): array {
    $a = $old === '' ? [] : explode("\n", str_replace("\r", '', $old));
    $b = $new === '' ? [] : explode("\n", str_replace("\r", '', $new));
    $n = count($a); $m = count($b);
    if ($n * $m > 250000) {
        $ops = []; foreach ($a as $l) $ops[] = ['-', $l]; foreach ($b as $l) $ops[] = ['+', $l]; return $ops;
    }
    $L = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) for ($j = $m - 1; $j >= 0; $j--) $L[$i][$j] = $a[$i] === $b[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
    $ops = []; $i = $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) { $ops[] = [' ', $a[$i]]; $i++; $j++; }
        elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) { $ops[] = ['-', $a[$i++]]; }
        else { $ops[] = ['+', $b[$j++]]; }
    }
    while ($i < $n) $ops[] = ['-', $a[$i++]];
    while ($j < $m) $ops[] = ['+', $b[$j++]];
    return $ops;
}
function hw_diff_html(array $ops): string {
    $h = '<div class="hw-diff" role="group" aria-label="Unterschiede">';
    foreach ($ops as [$c, $l]) {
        $cls = $c === '+' ? 'hw-add' : ($c === '-' ? 'hw-del' : 'hw-same');
        $h .= '<div class="' . $cls . '"><span class="hw-sign" aria-hidden="true">' . ($c === ' ' ? '&nbsp;' : $c) . '</span>' . ($c === '+' ? '<span class="sr">neu: </span>' : ($c === '-' ? '<span class="sr">entfernt: </span>' : '')) . e($l === '' ? ' ' : $l) . '</div>';
    }
    return $h . '</div>';
}
function hw_restore(int $revId, int $uid): array {
    $r = hw_rev($revId);
    if (!$r) throw new HwError('Version nicht gefunden.');
    $a = hw_article_id((int)$r['article_id']);
    if (!$a) throw new HwError('Artikel nicht gefunden.');
    return hw_save(['slug' => $a['slug'], 'lang' => $r['lang'], 'title' => $r['title'], 'summary' => $r['summary'], 'keywords' => $r['keywords'], 'body' => $r['body'],
        'note' => 'Wiederhergestellt: Version ' . (int)$r['rev']], $uid);
}

// ---------- Markdown (klein, alles zuerst maskiert) ----------
function hw_url_ok(string $u): string { return preg_match('#^(https://[^\s<>"\'`]{3,500}|mailto:[^\s<>"\'`]{3,200})$#i', $u) ? $u : ''; }
/** Inline: Text maskieren, dann `code`, **fett**, *kursiv*, [[Artikel]], [Text](https://…) */
function hw_inline(string $s, string $lang, array $known): string {
    $held = [];
    $hold = function (string $html) use (&$held): string { $held[] = $html; return "\x01" . (count($held) - 1) . "\x02"; };
    $s = (string)preg_replace('/[\x01\x02]/', '', $s);
    $s = preg_replace_callback('/`([^`\n]+)`/u', fn($m) => $hold('<code>' . e($m[1]) . '</code>'), $s);
    $s = preg_replace_callback('/\[\[([a-z0-9-]{1,60})(?:\|([^\]\n]{1,80}))?\]\]/u', function ($m) use ($hold, $lang, $known) {
        $slug = $m[1]; $label = ($m[2] ?? '') !== '' ? $m[2] : ($known[$slug] ?? $slug);
        $cls = isset($known[$slug]) ? 'hw-link' : 'hw-link hw-missing';
        return $hold('<a class="' . $cls . '" href="hilfe.php?a=' . e($slug) . '&amp;l=' . e($lang) . '">' . e($label) . '</a>');
    }, $s);
    $s = preg_replace_callback('/\[([^\]\n]{1,200})\]\(([^)\s]{1,500})\)/u', function ($m) use ($hold) {
        $u = hw_url_ok($m[2]);
        return $u === '' ? e($m[1]) : $hold('<a href="' . e($u) . '" target="_blank" rel="noopener noreferrer">' . e($m[1]) . '</a>');
    }, $s);
    $s = e($s);
    $s = preg_replace('/\*\*([^*\n]+)\*\*/u', '<b>$1</b>', $s);
    $s = preg_replace('/(?<![\w*])\*([^*\n]+)\*(?![\w*])/u', '<i>$1</i>', $s);
    return (string)preg_replace_callback('/\x01(\d+)\x02/', fn($m) => $held[(int)$m[1]] ?? '', $s);
}
function hw_md(string $md, string $lang, ?array $known = null): string {
    $known ??= hw_known($lang);
    $lines = explode("\n", str_replace("\r", '', hw18_strip($md)));   // 🔞-Blöcke nie über den allgemeinen Renderer (nur hw_md_guide hinter dem Tor)
    $out = []; $para = []; $list = null; $code = null;
    $flushP = function () use (&$para, &$out, $lang, $known) { if ($para) { $out[] = '<p>' . implode('<br>', array_map(fn($l) => hw_inline($l, $lang, $known), $para)) . '</p>'; $para = []; } };
    $flushL = function () use (&$list, &$out) { if ($list) { $out[] = '</' . $list . '>'; $list = null; } };
    foreach ($lines as $l) {
        if ($code !== null) {
            if (preg_match('/^\s*```/', $l)) { $out[] = '<pre><code>' . e(implode("\n", $code)) . '</code></pre>'; $code = null; } else $code[] = $l;
            continue;
        }
        if (preg_match('/^\s*```/', $l)) { $flushP(); $flushL(); $code = []; continue; }
        if (trim($l) === '') { $flushP(); $flushL(); continue; }
        if (preg_match('/^(#{1,4})\s+(.+)$/u', $l, $m)) {
            $flushP(); $flushL();
            $lvl = min(4, strlen($m[1]) + 1);
            $out[] = '<h' . $lvl . ' id="' . e(hw_slug($m[2]) ?: 'abschnitt') . '">' . hw_inline($m[2], $lang, $known) . '</h' . $lvl . '>';
            continue;
        }
        if (preg_match('/^\s*(-{3,}|\*{3,})\s*$/', $l)) { $flushP(); $flushL(); $out[] = '<hr>'; continue; }
        if (preg_match('/^\s*>\s?(.*)$/u', $l, $m)) { $flushP(); $flushL(); $out[] = '<blockquote>' . hw_inline($m[1], $lang, $known) . '</blockquote>'; continue; }
        if (preg_match('/^\s*([-*])\s+(.+)$/u', $l, $m) || preg_match('/^\s*(\d{1,3})[.)]\s+(.+)$/u', $l, $m)) {
            $flushP();
            $tag = ctype_digit($m[1]) ? 'ol' : 'ul';
            if ($list !== $tag) { $flushL(); $list = $tag; $out[] = '<' . $tag . '>'; }
            $out[] = '<li>' . hw_inline($m[2], $lang, $known) . '</li>';
            continue;
        }
        $flushL(); $para[] = trim($l);
    }
    if ($code !== null) $out[] = '<pre><code>' . e(implode("\n", $code)) . '</code></pre>';
    $flushP(); $flushL();
    return implode("\n", $out);
}
/** slug => Titel (für die Verlinkung; versteckte Artikel zählen nicht) */
function hw_known(string $lang): array { $k = []; foreach (hw_list($lang) as $a) $k[$a['slug']] = $a['title']; return $k; }

// ---------- Import (hochgeladene Dateien wie in der Offline-Hilfe der App) ----------
/** "---\ntitle: …\nsummary: …\nkeywords: …\n---\nText" → [meta, body] */
function hw_front(string $md): array {
    $md = str_replace("\r", '', $md);
    $meta = [];
    if (preg_match('/^---\n(.*?)\n---\n?(.*)$/s', $md, $m)) {
        foreach (explode("\n", $m[1]) as $l) if (preg_match('/^([a-z]+):\s*(.*)$/i', $l, $x)) $meta[strtolower($x[1])] = trim($x[2]);
        return [$meta, ltrim($m[2], "\n")];
    }
    return [$meta, $md];
}
/**
 * Dateikopf „schalter: <Einstellung>“: die Anleitung gibt es nur, solange diese Einstellung an ist (Liste und Direktaufruf, sonst 404) –
 * für Dienste, die abgeschaltet nirgends auftauchen sollen. Nicht prüfbar → nein.
 */
function hw_guide_public(array $meta): bool {
    $k = (string)($meta['schalter'] ?? '');
    if ($k === '') return true;
    try { return setting($k, '0') === '1'; } catch (Throwable $e) { return false; }
}
/**
 * Nur lokale Anleitungen aus dem festen Verzeichnis, ohne Symlinks. 'body' ist IMMER ohne 18+-Blöcke; 'has18' sagt nur, dass es einen gibt
 * (für den Cache-Kopf). Den vollständigen Text liefert nur hw_guide_raw() – ausschließlich für hw_md_guide() nach bestandenem Tor.
 */
function hw_guides(): array {
    $dir = __DIR__ . '/../../docs/hilfe/de';
    $guides = [];
    if (!is_dir($dir) || !is_readable($dir)) return [];
    foreach (scandir($dir) ?: [] as $file) {
        if (!preg_match('/^([a-z0-9][a-z0-9_-]*)[.]md$/D', $file, $match)) continue;
        $path = $dir . '/' . $file;
        if (is_link($path) || !is_file($path) || !is_readable($path)) continue;
        $md = file_get_contents($path);
        if ($md === false) continue;
        [$meta, $body] = hw_front($md);
        if (($meta['title'] ?? '') === '' || !hw_guide_public($meta)) continue;
        $guides[$match[1]] = ['title' => $meta['title'], 'summary' => hw18_strip($meta['summary'] ?? ''), 'body' => hw18_strip($body), 'has18' => hw18_has($body)];
    }
    return $guides;
}
/** Volltext einer Anleitung (mit 18+-Blöcken) – nur für hw_md_guide(…, $adult) in hilfe.php; null = gibt es nicht */
function hw_guide_raw(string $name): ?string {
    if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $name)) return null;
    $path = __DIR__ . '/../../docs/hilfe/de/' . $name . '.md';
    if (is_link($path) || !is_file($path) || !is_readable($path)) return null;
    $md = file_get_contents($path);
    if ($md === false) return null;
    [$meta, $body] = hw_front($md);
    return ($meta['title'] ?? '') === '' || !hw_guide_public($meta) ? null : $body;
}

/**
 * $files: Pfad (wie hochgeladen, z. B. "help/de/start.md" oder "index.json") => Inhalt. Kategorien und Artikel aus index.json, Texte aus <sprache>/<artikel>.md.
 * Bestehende Fassungen werden nur geändert, wenn sich der Text unterscheidet (neue Version, Hinweis „Import“). Gibt Zahlen und Hinweise zurück.
 */
function hw_import(array $files, int $uid): array {
    $res = ['cats' => 0, 'articles' => 0, 'texts' => 0, 'unchanged' => 0, 'skipped' => [], 'notes' => []];
    if (count($files) > HW_IMPORT_MAX_FILES) throw new HwError('Zu viele Dateien (höchstens ' . HW_IMPORT_MAX_FILES . ').');
    $index = null; $mds = [];
    foreach ($files as $path => $content) {
        $path = str_replace('\\', '/', (string)$path);
        if (strlen((string)$content) > HW_IMPORT_MAX_BYTES) { $res['skipped'][] = basename($path) . ' (zu groß)'; continue; }
        if (!mb_check_encoding((string)$content, 'UTF-8')) { $res['skipped'][] = basename($path) . ' (kein UTF-8)'; continue; }
        if (preg_match('#(^|/)index\.json$#', $path)) { $j = json_decode((string)$content, true); if (is_array($j)) $index = $j; else $res['skipped'][] = 'index.json (kein gültiges JSON)'; continue; }
        if (preg_match('#(^|/)(de|en|fr|ja)/([a-z0-9_-]{1,60})\.md$#i', $path, $m)) { $mds[strtolower($m[2])][strtolower($m[3])] = (string)$content; continue; }
        $res['skipped'][] = basename($path) . ' (unbekannte Datei)';
    }
    $arts = [];
    if ($index) {
        foreach ((array)($index['categories'] ?? []) as $i => $c) {
            if (!is_array($c) || empty($c['id'])) continue;
            try { hw_cat_save((string)$c['id'], (string)($c['icon'] ?? ''), ($i + 1) * 10, is_array($c['title'] ?? null) ? $c['title'] : []); $res['cats']++; } catch (HwError $e) { $res['notes'][] = 'Kategorie ' . $c['id'] . ': ' . $e->getMessage(); }
        }
        foreach ((array)($index['articles'] ?? []) as $i => $a) if (is_array($a) && !empty($a['id'])) $arts[hw_slug((string)$a['id'])] = ['cat' => (string)($a['cat'] ?? ''), 'icon' => (string)($a['icon'] ?? ''), 'sort' => ($i + 1) * 10];
    }
    $slugs = $arts ? array_keys($arts) : [];
    foreach ($mds as $l => $set) foreach (array_keys($set) as $s) if (!in_array(hw_slug($s), $slugs, true)) $slugs[] = hw_slug($s);
    foreach ($slugs as $slug) {
        $made = false;
        foreach (HW_LANGS as $lang => $_) {
            $raw = $mds[$lang][$slug] ?? null;
            if ($raw === null) continue;
            [$meta, $body] = hw_front($raw);
            $before = hw_article_row($slug) ? ((hw_texts((int)hw_article_row($slug)['id'])[$lang]['rev'] ?? 0)) : 0;
            $in = ['slug' => $slug, 'lang' => $lang, 'title' => $meta['title'] ?? $slug, 'summary' => $meta['summary'] ?? '', 'keywords' => $meta['keywords'] ?? '', 'body' => $body, 'note' => 'Import'];
            if (isset($arts[$slug])) {
                $cat = hw_slug($arts[$slug]['cat']);
                $in += ['cat' => hw_q('SELECT slug FROM help_cats WHERE slug = ?', [$cat]) ? $cat : '', 'icon' => $arts[$slug]['icon'], 'sort' => $arts[$slug]['sort']];
            }
            try {
                [, $rev] = hw_save($in, $uid);
                if ($rev === $before) $res['unchanged']++; else { $res['texts']++; $made = true; }
            } catch (HwError $e) { $res['notes'][] = $slug . '/' . $lang . ': ' . $e->getMessage(); }
        }
        if ($made) $res['articles']++;
        // index.json in einem späteren Durchgang (PHP begrenzt die Zahl der Dateien je Upload): Kategorie, Symbol, Reihenfolge bestehender Artikel nachtragen
        if (isset($arts[$slug]) && ($row = hw_article_row($slug))) {
            $cat = hw_slug($arts[$slug]['cat']);
            hw_db()->prepare('UPDATE help_articles SET cat = ?, icon = ?, sort = ? WHERE id = ?')->execute([hw_q('SELECT slug FROM help_cats WHERE slug = ?', [$cat]) ? $cat : (string)$row['cat'], $arts[$slug]['icon'] !== '' ? mb_substr(hw_cut($arts[$slug]['icon'], 8), 0, 4) : (string)$row['icon'], $arts[$slug]['sort'], (int)$row['id']]);
        }
    }
    return $res;
}
