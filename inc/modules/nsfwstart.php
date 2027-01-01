<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Startansicht „🏠 Start“ (Landingpage hinter dem 18+-Tor von nsfw.php) – eigene Umsetzung.
 *  - Alle Fließtexte kommen aus bearbeitbaren Textblöcken (Deutsch + Englisch), Schlüssel fest (NSFW_START_KEYS), damit ein externer
 *    Textgenerator sie als JSON füllen kann: {"de": {schlüssel: text, …}, "en": {…}}. Ohne Eintrag erscheint ein sichtbarer Platzhalter
 *    „[[Platzhalter: schlüssel – …]]“, damit die Besitzerin sieht, was fehlt.
 *  - Nur reiner Text: HTML wird entfernt, Steuerzeichen raus, Längen begrenzt (Titel 80, Einzeiler 200, Fußzeile 400, Einleitung/Regeln 800);
 *    ausgegeben wird immer maskiert (e()). Unbekannte Schlüssel oder Sprachen werden abgelehnt.
 *  - safety_footer und panic_notice bekommen einen festen Kernsatz vom Code angehängt, den kein Text entfernen kann.
 *  - Gespeichert in der Einstellung „nsfw_start_texts“ (SQLite und MySQL/MariaDB über setting()/set_setting()), Änderungen im Audit-Log.
 *  - Bearbeiten nur die Besitzerin (nsfw_social_owner(): RootAdmin-Sitzung) – Texte bearbeiten auf der Startansicht.
 * Sprache: der Browser zeigt Deutsch oder Englisch nach der Sprachwahl der Seite (localStorage „gnLang“, sonst Browsersprache);
 * alles außer Englisch fällt auf Deutsch zurück. Ohne JavaScript bleibt Deutsch sichtbar.
 */

require_once __DIR__ . '/quellbild.php';
require_once __DIR__ . '/medien_sfav.php';   // lesbare Beschriftung gespeicherter Suchen

/** Schlüssel → [Art (title|line|footer|block|list), Beschreibung für den Platzhalter (de), (en)] */
const NSFW_START_KEYS = [
    'hero_title'      => ['title', 'Titel der Galerie', 'gallery title'],
    'hero_subtitle'   => ['line', 'kurzer Untertitel', 'short subtitle'],
    'intro'           => ['block', 'Einleitung, 2–4 Sätze', 'intro, 2–4 sentences'],
    'rules_summary'   => ['list', 'Regeln kurz, 3–5 Zeilen', 'rules in short, 3–5 lines'],
    'source_e621'     => ['line', 'ein Satz zu e621', 'one sentence about e621'],
    'source_danbooru' => ['line', 'ein Satz zu Danbooru', 'one sentence about Danbooru'],
    'source_gelbooru' => ['line', 'ein Satz zu Gelbooru', 'one sentence about Gelbooru'],
    'source_rule34'   => ['line', 'ein Satz zu Rule34', 'one sentence about Rule34'],
    'source_yandere'  => ['line', 'ein Satz zu Yande.re', 'one sentence about Yande.re'],
    'source_konachan' => ['line', 'ein Satz zu Konachan', 'one sentence about Konachan'],
    'source_iwara'    => ['line', 'ein Satz zu Iwara', 'one sentence about Iwara'],
    'source_reddit'   => ['line', 'ein Satz zu Reddit', 'one sentence about Reddit'],
    'source_redgifs'  => ['line', 'ein Satz zu RedGIFs', 'one sentence about RedGIFs'],
    'source_x'        => ['line', 'ein Satz zu X', 'one sentence about X'],
    'source_pixiv'    => ['line', 'ein Satz zu Pixiv', 'one sentence about Pixiv'],
    'quickstart_hint' => ['line', 'Hinweis zu den Schnellstarts', 'hint for the quick starts'],
    'privacy_hint'    => ['line', 'Hinweis zur Privatsphäre', 'privacy hint'],
    'safety_footer'   => ['footer', 'Sicherheits-Fußzeile', 'safety footer'],
    'panic_notice'    => ['line', 'Text, wenn Panik an ist', 'text while panic is on'],
    'empty_favorites' => ['line', 'Text ohne Favoriten', 'text without favourites'],
    'empty_saved'     => ['line', 'Text ohne gespeicherte Suchen', 'text without saved searches'],
];
const NSFW_START_MAX = ['title' => 80, 'line' => 200, 'footer' => 400, 'block' => 800, 'list' => 800];
const NSFW_START_LANGS = ['de', 'en'];
/** Feste Kernsätze (nicht abschaltbar) – vom Code angehängt */
const NSFW_START_CORE = [
    'safety_footer' => ['de' => 'Panik schaltet alles ab. Inhalte mit Minderjährigen sind ausnahmslos verboten und werden gesperrt.',
                        'en' => 'Panic switches everything off. Content involving minors is strictly forbidden and gets blocked.'],
    'panic_notice'  => ['de' => 'Panik schaltet alles ab.', 'en' => 'Panic switches everything off.'],
];

function nsfw_start_placeholder(string $key, string $lang): string {
    $d = NSFW_START_KEYS[$key] ?? ['line', $key, $key];
    return $lang === 'en' ? '[[Placeholder: ' . $key . ' – ' . $d[2] . ']]' : '[[Platzhalter: ' . $key . ' – ' . $d[1] . ']]';
}

/** gespeicherte Texte ['de' => [k => v], 'en' => [...]] (nur gültige, nicht leere Einträge) */
function nsfw_start_stored(): array {
    $j = json_decode((string)setting('nsfw_start_texts', ''), true);
    $out = ['de' => [], 'en' => []];
    foreach (NSFW_START_LANGS as $l) foreach ((array)($j[$l] ?? []) as $k => $v) {
        if (!isset(NSFW_START_KEYS[$k]) || !is_string($v)) continue;
        $c = nsfw_start_clean($k, $v);
        if ($c !== '' && mb_strlen($c) <= NSFW_START_MAX[NSFW_START_KEYS[$k][0]]) $out[$l][$k] = $c;
    }
    return $out;
}

/** Text eines Schlüssels (ohne Kernsatz) – gespeichert oder Platzhalter */
function nsfw_start_text(string $key, string $lang = 'de', ?array $stored = null): string {
    $lang = in_array($lang, NSFW_START_LANGS, true) ? $lang : 'de';
    $s = $stored ?? nsfw_start_stored();
    return $s[$lang][$key] ?? nsfw_start_placeholder($key, $lang);
}

/** Text + fester Kernsatz (safety_footer, panic_notice) */
function nsfw_start_full(string $key, string $lang = 'de', ?array $stored = null): string {
    $t = nsfw_start_text($key, $lang, $stored);
    $core = NSFW_START_CORE[$key][$lang === 'en' ? 'en' : 'de'] ?? '';
    return $core === '' ? $t : $t . ' ' . $core;
}

/**
 * reinen Text herstellen: HTML-Tags raus, Entities als Text, Steuerzeichen raus; Zeilen nur bei Einleitung/Regeln.
 * $kind: Art ausdrücklich vorgeben (title|line|footer|block|list) – so nutzen andere 18+-Textfelder (inc/modules/ghost18.php) dieselbe Bereinigung.
 */
function nsfw_start_clean(string $key, string $v, ?string $kind = null): string {
    $kind = $kind ?? (NSFW_START_KEYS[$key][0] ?? 'line');
    $v = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</li>', '</p>'], "\n", $v)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $v = strip_tags($v);   // auch Tags, die erst als Entity kamen (&lt;b&gt;)
    $v = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $v) ?? '';
    $v = str_replace("\r", '', $v);
    if ($kind === 'list') {
        $lines = array_values(array_filter(array_map(fn($l) => trim(preg_replace('/^\s*(?:[-•*·–]|\d+[.)])\s*/u', '', $l) ?? ''), explode("\n", $v)), 'strlen'));
        return implode("\n", array_slice($lines, 0, 8));
    }
    if ($kind === 'block') return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace('/[ \t]+/', ' ', $v) ?? '') ?? '');
    return trim(preg_replace('/\s+/u', ' ', $v) ?? '');
}

/**
 * JSON {"de":{…},"en":{…}} prüfen → ['texts' => bereinigt, 'errors' => [...]]. Nur bekannte Sprachen/Schlüssel, nur Zeichenketten,
 * Längen nach Art. Leerer Text = zurück auf Platzhalter. Nichts wird gespeichert.
 */
function nsfw_start_parse(string $json): array {
    $errors = [];
    if (strlen($json) > 100000) return ['texts' => [], 'errors' => ['Zu lang (höchstens 100 000 Zeichen).']];
    $j = json_decode($json, true);
    if (!is_array($j)) return ['texts' => [], 'errors' => ['Kein gültiges JSON – erwartet {"de": {…}, "en": {…}}.']];
    $out = [];
    foreach ($j as $l => $block) {
        if (!in_array($l, NSFW_START_LANGS, true)) { $errors[] = 'Unbekannte Sprache „' . mb_substr((string)$l, 0, 20) . '“ (erlaubt: de, en).'; continue; }
        if (!is_array($block)) { $errors[] = '„' . $l . '“ muss ein Objekt sein.'; continue; }
        foreach ($block as $k => $v) {
            $k = (string)$k;
            if (!isset(NSFW_START_KEYS[$k])) { $errors[] = $l . ': unbekannter Schlüssel „' . mb_substr($k, 0, 40) . '“.'; continue; }
            if (is_array($v) && NSFW_START_KEYS[$k][0] === 'list') $v = implode("\n", array_map(fn($x) => is_scalar($x) ? (string)$x : '', $v));
            if (!is_string($v)) { $errors[] = $l . '.' . $k . ': muss Text sein.'; continue; }
            $c = nsfw_start_clean($k, $v);
            $max = NSFW_START_MAX[NSFW_START_KEYS[$k][0]];
            if (mb_strlen($c) > $max) { $errors[] = $l . '.' . $k . ': zu lang (' . mb_strlen($c) . ' von höchstens ' . $max . ' Zeichen).'; continue; }
            $out[$l][$k] = $c;
        }
    }
    return ['texts' => $out, 'errors' => $errors];
}

/** speichern (nur Besitzerin – prüft der Aufrufer UND hier): übernimmt die geprüften Texte, leere setzen auf den Platzhalter zurück */
function nsfw_start_save(array $texts): array {
    if (!nsfw_social_owner()) throw new NsfwError('Nur die Besitzerin darf die Texte der Startansicht ändern.');
    $cur = nsfw_start_stored(); $n = 0;
    foreach (NSFW_START_LANGS as $l) foreach ((array)($texts[$l] ?? []) as $k => $v) {
        if (!isset(NSFW_START_KEYS[$k]) || !is_string($v)) continue;
        if ($v === '') unset($cur[$l][$k]); else $cur[$l][$k] = $v;
        $n++;
    }
    set_setting('nsfw_start_texts', json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if (function_exists('audit')) audit('NSFW-Galerie: Texte der Startansicht gespeichert', $n . ' Felder (' . count($cur['de']) . ' de, ' . count($cur['en']) . ' en gesetzt)');
    return $cur;
}

/** alle Texte für den Browser (Vorschau/Editor): je Sprache Text, Platzhalter-Kennzeichen und Kernsatz */
function nsfw_start_export(?array $stored = null): array {
    $s = $stored ?? nsfw_start_stored(); $out = [];
    foreach (NSFW_START_LANGS as $l) foreach (NSFW_START_KEYS as $k => $_) $out[$l][$k] = ['text' => nsfw_start_text($k, $l, $s), 'set' => isset($s[$l][$k]), 'core' => NSFW_START_CORE[$k][$l] ?? '', 'ph' => nsfw_start_placeholder($k, $l)];
    return $out;
}

/** HTML eines Textblocks in beiden Sprachen (immer maskiert; Kernsatz außerhalb des bearbeitbaren Teils) */
function nsfw_start_html(string $key, ?array $stored = null, string $tag = 'span'): string {
    $kind = NSFW_START_KEYS[$key][0] ?? 'line';
    $h = '';
    foreach (NSFW_START_LANGS as $l) {
        $t = nsfw_start_text($key, $l, $stored);
        $ph = strpos($t, '[[') === 0 ? ' nl-ph' : '';
        if ($kind === 'list') $body = '<ul class="nl-list">' . implode('', array_map(fn($x) => '<li>' . e($x) . '</li>', explode("\n", $t))) . '</ul>';
        elseif ($kind === 'block') $body = nl2br(e($t), false);
        else $body = e($t);
        $core = NSFW_START_CORE[$key][$l] ?? '';
        $w = $kind === 'list' || $kind === 'block' ? 'div' : $tag;
        $in = $w === 'div' ? 'div' : 'span';
        $h .= '<' . $w . ' lang="' . $l . '" class="nl-l"' . ($l === 'de' ? '' : ' hidden') . '><' . $in . ' class="nl-v' . $ph . '" data-k="' . e($key) . '" data-l="' . $l . '" data-kind="' . $kind . '">' . $body . '</' . $in . '>'
            . ($core !== '' ? ' <strong class="nl-core">' . e($core) . '</strong>' : '') . '</' . $w . '>';
    }
    return $h;
}

// ---------- Inhalt der Startansicht ----------

/** Freigabe-Abzeichen einer Quelle: [Text, Art (all|own|grey)] – nur zur Anzeige */
function nsfw_start_badge(string $id): array {
    if ($id === 'pixiv') return ['Grauzone · nur du', 'grey'];
    if ($id === 'bluesky') return [nsfw_bsky_access() === 'owner' ? 'nur du + Freigeschaltete · US' : 'freigeschaltet · US', 'own'];
    if ($id === 'strip') return ['Darkroom · mit 2FA', 'own'];   // 🔞 GhostStrip (erscheint nur mit vollem Tor)
    if (in_array($id, ['reddit', 'x'], true)) return nsfw_social_access($id) === 'alle' ? ['Grauzone · für alle', 'grey'] : ['Grauzone · nur du', 'grey'];
    if ($id === 'redgifs') return nsfw_social_access('redgifs') === 'alle' ? ['für alle', 'all'] : ['nur du', 'own'];
    if ($id === 'iwara' && setting('nsfw_iwara_erlaubt', '0') !== '1') return ['nur du', 'own'];
    return ['für alle', 'all'];
}

/** „Verified 18+ bis …“ (Unix-Zeit oder 0) – Test-Haken $GLOBALS['__nsfw_start_until'] */
function nsfw_start_until(array $u): int {
    if (isset($GLOBALS['__nsfw_start_until'])) return (int)$GLOBALS['__nsfw_start_until'];
    try {
        require_once __DIR__ . '/nexusacct.php';
        $acc = vrc_account((int)($u['id'] ?? 0));
        $a = $acc ? nx_account(strtolower((string)($acc['vrc_id'] ?? ''))) : null;
        if (!$a) return 0;
        $t = (int)($a['age_until'] ?? 0);
        if (($a['age_src'] ?? '') === 'manual') $t = min($t, (int)($a['age_manual_until'] ?? 0));
        return max(0, $t);
    } catch (Throwable $e) { return 0; }
}

/**
 * HTML der Startansicht. $providers wie in nsfw.php (nur die für diese Person erlaubten Quellen!), $ctx: uid, owner, blur,
 * reddit (Liste|null), x (Liste|null), until (Unix-Zeit), saved, favs (schon gefiltert), keys_missing.
 */
function nsfw_start_render(array $providers, array $ctx): string {
    $st = nsfw_start_stored();
    $T = fn(string $k, string $tag = 'span') => nsfw_start_html($k, $st, $tag);
    $own = nsfw_user_blacklist();
    $until = (int)($ctx['until'] ?? 0);
    $h = '<div class="nl-grid" id="nlGrid" data-no-i18n>';
    // Hero (XL) – die eine hervorgehobene Aktion: zur Suche
    $h .= '<section class="panel sz-xl nl-hero" aria-labelledby="nlTitle"><h2 id="nlTitle">18+ ' . $T('hero_title') . '</h2>'
        . '<p class="nl-sub">' . $T('hero_subtitle') . '</p><div class="nl-intro">' . $T('intro') . '</div>'
        . '<div class="nl-rules">' . $T('rules_summary') . '<a class="nl-link" href="regeln18.php">Regeln 18+ lesen</a></div>'
        . '<ul class="nl-chips" aria-label="Status">'
        . '<li class="nl-chip ok">Verified 18+' . ($until > 0 ? ' bis ' . e(date('d.m.Y', $until)) : '') . '</li>'
        . '<li class="nl-chip ok">Panik aus</li>'
        . '<li class="nl-chip">deine Sperrliste: ' . count($own) . ' Begriff' . (count($own) === 1 ? '' : 'e') . ' (+ ' . count(NSFW_FORCED_BLACKLIST) . ' feste)</li></ul>'
        . '<div class="nl-acts"><button type="button" class="btn btn-gold nl-go" data-tabgo="search">Zur Suche</button>'
        . (!empty($ctx['owner']) ? '<button type="button" class="btn btn-sm" id="nlEditBtn" aria-expanded="false" aria-controls="nlEditor">Texte bearbeiten</button>' : '') . '</div></section>';
    // Schnellstarts (M)
    $h .= '<section class="panel sz-m nl-quick" aria-labelledby="nlQ"><h3 id="nlQ">Schnellstart</h3><p class="ns-small">' . $T('quickstart_hint') . '</p>';
    $saved = array_slice(array_values(array_filter((array)($ctx['saved'] ?? []), fn($s) => is_array($s) && isset($providers[$s['provider'] ?? '']))), 0, 6);
    $h .= '<h4>Gespeicherte Suchen</h4>' . ($saved ? '<div class="nl-row">' . implode('', array_map(fn($s) => '<button type="button" class="ns-chip" data-runsaved="' . e((string)$s['id']) . '" title="' . e((string)($s['q'] ?? '')) . '">' . quellbild((string)$s['provider'], 18) . ' ' . e(msf_label($s, (string)($providers[$s['provider']]['name'] ?? ''))) . '</button>', $saved)) . '</div>'
        : '<p class="ns-small">' . $T('empty_saved') . '</p>');
    $favs = (array)($ctx['favs'] ?? []);
    $h .= '<h4>Favoriten <span class="nl-count">' . count($favs) . '</span></h4>';
    if ($favs) {
        $h .= '<div class="nl-favs">';
        foreach (array_slice($favs, 0, 4) as $f) {
            $v = nsfw_view($f);
            $h .= '<button type="button" class="nl-fav" data-tabgo="favs" aria-label="Favoriten öffnen"><img src="' . e($v['v_preview']) . '" data-fb="' . e(json_encode([$v['x_preview']], JSON_UNESCAPED_SLASHES)) . '" alt="" loading="lazy" referrerpolicy="no-referrer"></button>';
        }
        $h .= '</div>';
    } else $h .= '<p class="ns-small">' . $T('empty_favorites') . '</p>';
    $chips = [];
    if (isset($providers['redgifs']) && defined('NSFW_REDGIFS_FURRY_TAGS')) foreach (NSFW_REDGIFS_FURRY_TAGS as $t) $chips[] = ['redgifs', $t, $t];
    if (isset($providers['pixiv'])) $chips[] = ['pixiv', '', 'Rangliste'];
    foreach (array_slice((array)($ctx['reddit']['subs'] ?? []), 0, 8) as $s) $chips[] = ['reddit', (string)$s['name'], 'r/' . $s['name']];
    foreach (array_slice((array)($ctx['x']['accounts'] ?? []), 0, 8) as $a) $chips[] = ['x', (string)$a['name'], '@' . $a['name']];
    if (!empty($ctx['x']['tags_on'])) foreach (array_slice((array)($ctx['x']['tags'] ?? []), 0, 8) as $t) $chips[] = ['x', '#' . $t, '#' . $t];
    foreach ($providers as $id => $p) foreach (array_slice((array)($p['chips'] ?? []), 0, 8) as $c) $chips[] = [(string)$id, (string)$c, (string)$c];   // Quellen mit eigener Liste
    if ($chips) $h .= '<h4>Direkt los</h4><div class="nl-row">' . implode('', array_map(fn($c) => '<button type="button" class="ns-chip" data-quick="' . e($c[0]) . '" data-q="' . e($c[1]) . '">' . e($c[2]) . '</button>', $chips)) . '</div>';
    $h .= '</section>';
    // Einstellungen (M)
    $missing = (array)($ctx['keys_missing'] ?? []);
    $h .= '<section class="panel sz-m nl-set" aria-labelledby="nlS"><h3 id="nlS">Einstellungen</h3>'
        . '<label class="ns-check"><input type="checkbox" id="nlBlur"' . (!empty($ctx['blur']) ? ' checked' : '') . '> Unschärfe für Vorschaubilder</label>'
        . '<div class="nl-row"><button type="button" class="btn btn-sm" data-tabgo="settings" data-focus="blacklist">Sperrliste (' . count($own) . ')</button>'
        . '<button type="button" class="btn btn-sm" data-tabgo="settings">API-Schlüssel</button></div>'
        . ($missing ? '<p class="ns-small">' . gn_ui('schluessel') . ' ' . e(implode(' und ', $missing)) . ' brauch' . (count($missing) === 1 ? 't' : 'en') . ' einen kostenlosen API-Schlüssel – unter Einstellungen eintragen.</p>' : '')
        . '<h4>Privatsphäre</h4><p class="ns-small">' . $T('privacy_hint') . '</p>'
        . '<div class="nl-row"><a class="btn btn-sm" href="daten18.php">Ein-Klick-Privat</a><button type="button" class="btn btn-sm" data-tabgo="settings">Bilder über deinen Server</button></div></section>';
    // Quellen (S-Kacheln)
    foreach ($providers as $id => $p) {
        [$bt, $bk] = nsfw_start_badge($id);
        $desc = isset(NSFW_START_KEYS['source_' . $id]) ? $T('source_' . $id) : e($p['hint']);
        $h .= '<article class="panel sz-s nl-src" aria-labelledby="nls-' . e($id) . '"><h3 id="nls-' . e($id) . '">' . quellbild((string)$id, 24) . ' ' . e($p['name']) . '</h3>'
            . '<p class="nl-badges"><span class="nl-badge ' . $bk . '">' . e($bt) . '</span>' . (!empty($p['needs_key']) ? '<span class="nl-badge key">Schlüssel nötig</span>' : '') . '</p>'
            . '<p class="ns-small">' . $desc . '</p>'
            . '<button type="button" class="btn btn-sm" data-open="' . e($id) . '" aria-label="' . e($p['name']) . ' in der Suche öffnen">Öffnen</button></article>';
    }
    // Sicherheit (XL)
    $h .= '<footer class="panel sz-xl nl-safe" aria-label="Sicherheit"><p>' . gn_ui('schild') . ' ' . $T('safety_footer') . '</p>'
        . '<p class="ns-small"><kbd>⇧</kbd> + <kbd>P</kbd> = sofort weg · <a href="regeln18.php">' . gn_ui('warnung') . ' Melden &amp; Hilfe (Regeln 18+)</a> · <a href="daten18.php">Ein-Klick-Privat</a></p></footer>';
    $h .= '</div>';
    return $h;
}

/**
 * Fertiger Auftrag für einen Textgenerator (Besitzerin 2026-12-05: Texte schreibt sie mit Grok) – füllt genau die Schlüssel als JSON.
 * Harte Grenzen stehen im Auftrag; der Kernsatz wird ohnehin vom Code angehängt und gehört nicht in die Antwort.
 */
function nsfw_start_prompt(): string {
    $keys = [];
    foreach (NSFW_START_KEYS as $k => [$kind, $de, $en]) $keys[] = '- ' . $k . ' (' . $de . ' / ' . $en . '; max. ' . NSFW_START_MAX[$kind] . ' Zeichen' . ($kind === 'list' ? ', 3–5 Zeilen, mit \n getrennt' : '') . ')';
    $L = [
        'Schreibe die Texte für die Startseite des 18+-Bereichs „GhostNode Galerie“ einer Community-Webseite (Kunst- und Bildersuche über e621, Danbooru, Gelbooru, Rule34, Yande.re, Konachan, Iwara, Reddit, RedGIFs, X und Pixiv).',
        'Ton: ruhig, freundlich, erwachsen, nicht reißerisch, keine expliziten Beschreibungen. Zielgruppe: verifizierte Erwachsene (Verified 18+).',
        'Write the same texts in English as well (natural English, not word-for-word).',
        '',
        'Harte Grenzen / hard limits:',
        '- Nie Minderjährige, nichts Kindliches, keine Andeutungen in diese Richtung / never minors, nothing childlike, no hints in that direction.',
        '- Einvernehmlichkeit (Consent) und Respekt betonen; nichts verharmlosen, was ohne Einwilligung geschieht / stress consent and respect.',
        '- Keine Links, kein HTML, kein Markdown / no links, no HTML, no markdown.',
        '- Die Sicherheits-Sätze („Panik schaltet alles ab.“ und das Verbot von Inhalten mit Minderjährigen) hängt die Seite selbst an – nicht wiederholen / these safety sentences are appended automatically – do not repeat them.',
        '',
        'Antworte NUR mit gültigem JSON genau in dieser Form, mit genau diesen Schlüsseln in beiden Sprachen / reply ONLY with valid JSON in exactly this form:',
        '{"de": {"hero_title": "…", "hero_subtitle": "…", …}, "en": {"hero_title": "…", "hero_subtitle": "…", …}}',
        '',
        'Schlüssel / keys:',
    ];
    return implode("\n", array_merge($L, $keys)) . "\n";
}

/** Editor der Besitzerin (nur rendern, wenn nsfw_social_owner()) */
function nsfw_start_editor_html(): string {
    $st = nsfw_start_stored();
    $rows = '';
    foreach (NSFW_START_KEYS as $k => [$kind]) {
        $max = NSFW_START_MAX[$kind];
        $rows .= '<div class="nl-erow"><div class="nl-ekey"><code>' . e($k) . '</code> <span class="ns-small">≤ ' . $max . '</span></div>';
        foreach (NSFW_START_LANGS as $l) {
            $val = e($st[$l][$k] ?? '');
            $lbl = e($k . ' (' . $l . ')');
            $rows .= in_array($kind, ['block', 'list'], true)
                ? '<textarea rows="3" maxlength="' . $max . '" data-ek="' . e($k) . '" data-el="' . $l . '" aria-label="' . $lbl . '" placeholder="' . e(nsfw_start_placeholder($k, $l)) . '">' . $val . '</textarea>'
                : '<input type="text" maxlength="' . $max . '" data-ek="' . e($k) . '" data-el="' . $l . '" value="' . $val . '" aria-label="' . $lbl . '" placeholder="' . e(nsfw_start_placeholder($k, $l)) . '">';
        }
        $rows .= '</div>';
    }
    return '<section class="panel sz-xl nl-editor" id="nlEditor" hidden aria-labelledby="nlEd"><h3 id="nlEd">Texte der Startansicht (nur du)</h3>'
        . '<p class="ns-small">Nur reiner Text – HTML wird entfernt. Leeres Feld = Platzhalter. Der Kernsatz bei safety_footer und panic_notice wird immer angehängt.</p>'
        . '<label class="field" for="nlJson">JSON einfügen (de/en)</label>'
        . '<textarea id="nlJson" rows="6" spellcheck="false" placeholder="{&quot;de&quot;: {&quot;hero_title&quot;: &quot;…&quot;}, &quot;en&quot;: {&quot;hero_title&quot;: &quot;…&quot;}}"></textarea>'
        . '<div class="nl-row"><button type="button" class="btn btn-sm" id="nlPreview">Vorschau</button><button type="button" class="btn btn-sm btn-gold" id="nlSaveJson">JSON speichern</button><span class="ns-small" id="nlEdMsg" role="status" aria-live="polite"></span></div>'
        . '<details class="nl-fields"><summary>Auftrag für Grok (DE + EN) – kopieren, Antwort oben einfügen</summary><textarea readonly rows="10" class="nl-prompt" aria-label="Auftrag für den Textgenerator">' . e(nsfw_start_prompt()) . '</textarea></details>'
        . '<details class="nl-fields"><summary>Einzelne Felder bearbeiten</summary><div class="nl-erows">' . $rows . '</div>'
        . '<div class="nl-row"><button type="button" class="btn btn-sm" id="nlPreviewF">Vorschau</button><button type="button" class="btn btn-sm btn-gold" id="nlSaveF">Felder speichern</button></div></details></section>';
}

/** Seite bei Panik: nur „18+ ist gerade aus (Panik)“ + Text (beide Sprachen) – keine Quelle, kein Bild, keine Liste */
function nsfw_start_panic_html(): string {
    $st = nsfw_start_stored();
    return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex, nofollow">'
        . '<meta name="referrer" content="no-referrer"><title>18+ ist gerade aus</title><link rel="stylesheet" href="assets/css/hud.css"><link rel="stylesheet" href="assets/css/nsfw.css"></head>'
        . '<body class="ns-body"><main class="wrapper nl-panic" id="main" data-no-i18n><section class="panel" aria-labelledby="pt"><h1 id="pt">18+ ist gerade aus (Panik)</h1>'
        . '<p lang="de">' . e(nsfw_start_full('panic_notice', 'de', $st)) . '</p><p lang="en" class="ns-small">' . e(nsfw_start_full('panic_notice', 'en', $st)) . '</p>'
        . '<p><a class="btn" href="index.php">Zur Startseite</a></p></section></main></body></html>';
}
