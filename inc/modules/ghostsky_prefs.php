<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 4a: die Einstellungen des Kontos (app.bsky.actor.getPreferences/putPreferences) – stumme Wörter,
 * ausgeblendete Beiträge, angeheftete und gespeicherte Feeds. Eigene Umsetzung; Felder nach den Lexicons (nur nachgelesen).
 *
 *  - ACHTUNG: putPreferences ersetzt ALLE Einstellungen des Kontos, auch die anderer Apps. Darum gibt es genau EINE Schreibstelle
 *    (gsp_prefs_update): frisch lesen, nur den eigenen Abschnitt ändern, alles andere Zeichen für Zeichen unverändert zurück
 *    (der JSON-Text wird zerlegt, nie neu kodiert – {} bleibt {}, Zahlen bleiben genau so), je Konto gesperrt, danach prüfen.
 *    Fehler, leeres oder unplausibles Ergebnis beim Lesen: nie schreiben.
 *  - Persönliche Angaben darin (Geburtsdatum) werden nie angezeigt, gespeichert oder protokolliert. Die 18+-Einstellungen von
 *    Bluesky werden weder geändert noch beachtet – unser eigenes Tor bleibt davon unberührt.
 *  - Stumme Wörter und ausgeblendete Beiträge wendet der Server auf alle Ansichten an (eigene Beiträge nie).
 */

const GSP_FEEDS = 'app.bsky.actor.defs#savedFeedsPrefV2';
const GSP_FEEDS_ALT = 'app.bsky.actor.defs#savedFeedsPref';
const GSP_WORDS = 'app.bsky.actor.defs#mutedWordsPref';
const GSP_HIDDEN = 'app.bsky.actor.defs#hiddenPostsPref';
/** stumme Wörter: Grenzen des Lexicons (mutedWord.value) und eine eigene für die Zahl */
const GSP_WORD_G = 1000;
const GSP_WORD_B = 10000;
const GSP_MAX_ITEMS = 1000;
/** größer wird nichts mehr, was wir schreiben: der Server nimmt höchstens rund 300 KB – und die Bluesky-App muss danach noch speichern können */
const GSP_MAX_BYTES = 250000;
const GSP_MAX_HIDDEN = 1000;     // ausgeblendete Beiträge
const GSP_TRIM = 100;            // so viele der ältesten blendet „aufräumen“ wieder ein
const GSP_PAGE_WORDS = 50;
const GSP_PAGE_HIDDEN = 25;
const GSP_LIST_MAX = 25;         // Listen-Namen je Aufruf der Feed-Übersicht
const GSP_LIST_SECONDS = 8;
const GSP_EXPIRY = ['24h' => 86400, '7d' => 604800, '30d' => 2592000];
const GSP_LOCK_WAIT = 15;
const GSP_NO_READ = 'Die Einstellungen ließen sich nicht sicher lesen – nichts wurde geändert.';

// ---------------------------------------------------------------- JSON zerlegen, ohne neu zu kodieren
/** Ende des Werts, der bei $i beginnt. Nur für bereits geprüftes JSON. */
function gsp_skip(string $s, int $i): int {
    $n = strlen($s);
    $c = $s[$i] ?? '';
    if ($c === '"') {
        for ($i++; $i < $n;) {
            $i += strcspn($s, '"\\', $i);
            if (($s[$i] ?? '') === '\\') { $i += 2; continue; }
            return $i + 1;
        }
        return $n;
    }
    if ($c === '{' || $c === '[') {
        $depth = 0;
        do {
            $i += strcspn($s, '"{}[]', $i);
            if ($i >= $n) return $n;
            $c = $s[$i];
            if ($c === '"') { $i = gsp_skip($s, $i); continue; }
            $depth += ($c === '{' || $c === '[') ? 1 : -1;
            $i++;
        } while ($depth > 0);
        return $i;
    }
    return $i + strcspn($s, ",}] \t\r\n", $i);
}
function gsp_ws(string $s, int $i): int { return $i + strspn($s, " \t\r\n", $i); }
function gsp_valid(string $raw): bool { json_decode($raw, false, 512); return json_last_error() === JSON_ERROR_NONE; }
/** Liste → Texte der Einträge, null = keine Liste */
function gsp_items(string $raw): ?array {
    if (!gsp_valid($raw)) return null;
    $i = gsp_ws($raw, 0);
    if (($raw[$i] ?? '') !== '[') return null;
    $o = [];
    for ($i = gsp_ws($raw, $i + 1); ($raw[$i] ?? ']') !== ']'; $i = gsp_ws($raw, ($raw[$i] ?? '') === ',' ? $i + 1 : $i)) {
        $e = gsp_skip($raw, $i);
        $o[] = substr($raw, $i, $e - $i);
        $i = $e;
    }
    return $o;
}
/** Objekt → [Name => [Text des Namens, Text des Werts]] in Reihenfolge, null = kein Objekt oder ein Name doppelt */
function gsp_map(string $raw): ?array {
    if (!gsp_valid($raw)) return null;
    $i = gsp_ws($raw, 0);
    if (($raw[$i] ?? '') !== '{') return null;
    $o = [];
    for ($i = gsp_ws($raw, $i + 1); ($raw[$i] ?? '}') !== '}'; $i = gsp_ws($raw, ($raw[$i] ?? '') === ',' ? $i + 1 : $i)) {
        $e = gsp_skip($raw, $i);
        $key = substr($raw, $i, $e - $i);
        $i = gsp_ws($raw, gsp_ws($raw, $e) + 1);   // hinter dem „:“
        $e = gsp_skip($raw, $i);
        $name = (string)json_decode($key);
        if (array_key_exists($name, $o)) return null;
        $o[$name] = [$key, substr($raw, $i, $e - $i)];
        $i = $e;
    }
    return $o;
}
function gsp_obj(array $map): string { return '{' . implode(',', array_map(fn($x) => $x[0] . ':' . $x[1], $map)) . '}'; }
function gsp_list(array $items): string { return '[' . implode(',', $items) . ']'; }
function gsp_enc(mixed $v): string { return (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); }
/** Feld setzen bzw. (null) entfernen */
function gsp_set(array &$map, string $name, mixed $value): void {
    if ($value === null) unset($map[$name]);
    else $map[$name] = [$map[$name][0] ?? gsp_enc($name), gsp_enc($value)];
}
function gsp_get_field(array $map, string $name): mixed { return isset($map[$name]) ? json_decode($map[$name][1], true) : null; }

// ---------------------------------------------------------------- Lesen und die eine Schreibstelle
/** Antworttext von getPreferences → Einträge als Text; wirft, wenn das Ergebnis leer oder unplausibel ist */
function gsp_parse(string $body): array {
    $top = gsp_map($body);
    $items = isset($top['preferences']) ? gsp_items($top['preferences'][1]) : null;
    if (!$items) throw new AtpcError($items === [] ? 'Die Einstellungen sind leer – nichts wurde geändert. Bitte zuerst einmal in der Bluesky-App etwas einstellen.' : GSP_NO_READ, 'prefs');
    foreach ($items as $raw) {
        $m = gsp_map($raw);
        $type = $m === null ? null : gsp_get_field($m, '$type');
        if (!is_string($type) || $type === '') throw new AtpcError(GSP_NO_READ, 'prefs');
    }
    return $items;
}
function gsp_type(string $raw): string { return (string)gsp_get_field((array)gsp_map($raw), '$type'); }
/** Vergleichsform: Reihenfolge der Felder und „1.0“ gegen „1“ zählen nicht, {} bleibt von [] verschieden */
function gsp_canon(mixed $v): mixed {
    if ($v instanceof stdClass) { $a = (array)$v; ksort($a, SORT_STRING); return ['o', array_map('gsp_canon', $a)]; }
    if (is_array($v)) return array_map('gsp_canon', $v);
    return is_float($v) && floor($v) === $v && abs($v) < 9007199254740992 ? (int)$v : $v;
}
/** gespeichert ist genau das Gesendete (das vom Server errechnete Alter zählt nicht mit) */
function gsp_same(array $sent, array $got): bool {
    $norm = function (array $items): array {
        $o = [];
        foreach ($items as $raw) if (gsp_type($raw) !== 'app.bsky.actor.defs#declaredAgePref') $o[] = serialize(gsp_canon(json_decode($raw)));
        sort($o, SORT_STRING);
        return $o;
    };
    return $norm($sent) === $norm($got);
}
/**
 * Die EINE Stelle, die Einstellungen schreibt. $change(?string $eintrag, array $alle): ?string – bekommt den Text des letzten Eintrags der
 * Art $type (null = keiner) und gibt den neuen zurück bzw. null = nichts zu tun. $match(string): bool wählt bei mehreren Einträgen
 * derselben Art (contentLabelPref) den gemeinten. → true = geschrieben
 */
function gsp_prefs_update(array $ctx, string $type, callable $change, ?callable $match = null): bool {
    // eigene Sperre je Konto (DID); die Sperre der Token-Erneuerung bleibt frei
    $lock = fopen(data_path('cache/gsw-prefs-' . substr(hash('sha256', $ctx['me']), 0, 32) . '.lock'), 'c');
    if (!$lock) throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
    for ($until = microtime(true) + GSP_LOCK_WAIT; !flock($lock, LOCK_EX | LOCK_NB);) {
        if (microtime(true) > $until) { fclose($lock); throw new AtpcError('Deine Einstellungen werden gerade geändert – bitte noch einmal versuchen.', 'busy'); }
        usleep(100000);
    }
    try {
        $read = atpc_prefs_raw($ctx['uid'], $ctx['acc']);
        $items = gsp_parse($read);
        $at = null;
        foreach ($items as $i => $raw) if (gsp_type($raw) === $type && ($match === null || $match($raw))) $at = $i;
        $new = $change($at === null ? null : $items[$at], $items);
        if ($new === null || ($at !== null && $new === $items[$at])) return false;
        if (gsp_map($new) === null || gsp_type($new) !== $type) throw new AtpcError(GSP_NO_READ, 'prefs');
        if ($at === null) $items[] = $new; else $items[$at] = $new;
        $body = '{"preferences":' . gsp_list($items) . '}';
        if (!gsp_valid($body)) throw new AtpcError(GSP_NO_READ, 'prefs');
        // Verkleinern (Aufräumen) bleibt immer möglich
        if (strlen($body) > GSP_MAX_BYTES && strlen($body) >= strlen($read)) throw new AtpcError('Deine Einstellungen wären dann zu groß für den Server – nichts wurde geändert. Entferne zuerst alte stumme Wörter oder ausgeblendete Beiträge.', 'prefs');
        try { atpc_write($ctx['uid'], $ctx['acc'], 'app.bsky.actor.putPreferences', [], $body, 'application/json'); }
        catch (AtpcError $e) {
            if ($e->why === 'unknown') throw new AtpcError('Keine Antwort vom Server – bitte neu laden und prüfen, ob die Änderung gespeichert ist.', 'unknown');
            throw $e;
        } finally { atpc_cache_drop($ctx['acc']); }
        try { $ok = gsp_same($items, gsp_parse(atpc_prefs_raw($ctx['uid'], $ctx['acc']))); }
        catch (AtpError $e) { $ok = false; }
        if (!$ok) throw new AtpcError('Gespeichert, aber beim Nachlesen sieht es anders aus – bitte prüfe deine Einstellungen.', 'verify');
        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
/** Einträge der Liste „items“ eines Abschnitts (gelesen, zum Anzeigen); [] = Abschnitt fehlt */
function gsp_read_items(array $ctx, string $type): array {
    $o = [];
    foreach (gsw_arr(gsw_get($ctx, 'app.bsky.actor.getPreferences')['preferences'] ?? null) as $p) if (is_array($p) && ($p['$type'] ?? '') === $type) $o = gsw_arr($p['items'] ?? null);
    return array_values($o);
}
/** Abschnitt als [Felder, Texte der items] zum Ändern; fehlt er, wird er neu angelegt */
function gsp_section(?string $entry, string $type): array {
    $map = $entry === null ? ['$type' => [gsp_enc('$type'), gsp_enc($type)], 'items' => [gsp_enc('items'), '[]']] : gsp_map($entry);
    $items = isset($map['items']) ? gsp_items($map['items'][1]) : null;
    if ($items === null) throw new AtpcError(GSP_NO_READ, 'prefs');
    return [$map, $items];
}
function gsp_section_out(array $map, array $items): string { $map['items'][1] = gsp_list($items); return gsp_obj($map); }

// ---------------------------------------------------------------- Stumme Wörter und ausgeblendete Beiträge anwenden
/** Vergleichsform: ohne unsichtbare Trennzeichen, Zeichenformen vereinheitlicht, Groß/Klein (auch ß/SS) egal */
function gsp_norm(string $s): string {
    $s = mb_scrub($s, 'UTF-8');
    $s = (string)preg_replace('/[\x{00AD}\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}]/u', '', $s);
    if (class_exists('Normalizer') && is_string($n = Normalizer::normalize($s, Normalizer::FORM_KC))) $s = $n;
    return mb_convert_case($s, MB_CASE_FOLD, 'UTF-8');
}
/** wie er gespeichert wird: getrimmt, ohne führendes „#“ und Umbrüche */
function gsp_word_clean(string $v): string {
    return trim((string)preg_replace(['/^#(?!\x{FE0F})/u', '/[\r\n\x{00AD}\x{2060}\x{200D}\x{200C}\x{200B}]+/u'], ['', ' '], trim(mb_scrub($v, 'UTF-8'))));
}
/** Rohdaten → nur die gültigen Wörter, fertig zum Vergleichen */
function gsp_compile(array $items): array {
    $o = [];
    foreach ($items as $w) {
        if (!is_array($w) || !is_string($w['value'] ?? null)) continue;
        // abgelaufen? Ein unlesbares Datum gilt weiter
        if (is_string($w['expiresAt'] ?? null) && ($t = strtotime($w['expiresAt'])) !== false && $t <= atpc_now()) continue;
        $v = trim(gsp_norm(gsp_word_clean($w['value'])));
        if ($v === '') continue;
        $o[] = ['v' => $v, 'content' => in_array('content', (array)($w['targets'] ?? []), true), 'nofollow' => ($w['actorTarget'] ?? '') === 'exclude-following'];
    }
    return $o;
}
/** Steht das Wort als Wort im Text? In Schriften ohne Wortzwischenräume (Japanisch, Chinesisch …) genügt das Vorkommen. */
function gsp_in_text(string $word, string $text): bool {
    if (!str_contains($text, $word)) return false;
    if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $word)) return true;
    // Grenze nur dort, wo das Wort selbst mit Buchstabe oder Ziffer beginnt bzw. endet; Nachbarn aus obigen Schriften zählen als Grenze
    $letter = '[^\P{L}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]|[\p{N}\p{M}]';
    $pre = preg_match('/^[\p{L}\p{N}]/u', $word) ? '(?<!' . $letter . ')' : '';
    $post = preg_match('/[\p{L}\p{M}\p{N}]$/u', $word) ? '(?!' . $letter . ')' : '';
    return preg_match('/' . $pre . preg_quote($word, '/') . $post . '/u', $text) === 1;
}
function gsp_words_hit(array $words, array $texts, array $tags, bool $following): bool {
    if (!$words) return false;
    $text = gsp_norm(implode("\n", $texts));
    $tags = array_map(fn($t) => gsp_norm(ltrim((string)$t, '#')), $tags);
    foreach ($words as $w) {
        if ($w['nofollow'] && $following) continue;
        if (in_array($w['v'], $tags, true) || ($w['content'] && gsp_in_text($w['v'], $text))) return true;
    }
    return false;
}
/** einmal je Anfrage laden (im Kontext gemerkt) */
function gsp_mutes(array &$ctx): array {
    if (isset($ctx['mutes'])) return $ctx['mutes'];
    $m = ['words' => [], 'hidden' => [], 'failed' => false];
    try {
        $m['words'] = gsp_compile(gsp_read_items($ctx, GSP_WORDS));
        $m['hidden'] = array_fill_keys(array_filter(gsp_read_items($ctx, GSP_HIDDEN), 'is_string'), true);
    } catch (AtpError $e) {
        if ($e instanceof AtpcError && $e->why === 'expired') throw $e;
        $m['failed'] = true;
    }
    return $ctx['mutes'] = $m;
}
/** Beitrag (PostView bzw. viewRecord) ausgeblendet oder mit stummem Wort? Eigene nie. */
function gsp_muted(array $p, array &$ctx): bool {
    $a = gsw_arr($p['author'] ?? null);
    if (($a['did'] ?? '') === ($ctx['me'] ?? '')) return false;
    $m = gsp_mutes($ctx);
    if (isset($m['hidden'][gsw_str($p['uri'] ?? '')])) return true;
    $rec = gsw_arr($p['record'] ?? $p['value'] ?? null);
    $texts = [gsw_str($rec['text'] ?? '')];
    $embeds = gsw_arr($p['embed'] ?? null) ? [gsw_arr($p['embed'])] : array_filter(gsw_arr($p['embeds'] ?? null), 'is_array');
    foreach ($embeds as $e) $texts = array_merge($texts, gsw_embed_texts($e));
    return gsp_words_hit($m['words'], $texts, gsw_record_tags($rec), !empty(gsw_arr($a['viewer'] ?? null)['following']));
}
/** freie Texte ohne Beitrag (Trends) */
function gsp_muted_text(array $texts, array $tags, array &$ctx): bool { return gsp_words_hit(gsp_mutes($ctx)['words'], $texts, $tags, false); }

// ---------------------------------------------------------------- Stumme Wörter ändern
/** Kennung eines Eintrags: id, bei alten ohne id eine Prüfsumme (der Wortlaut steht nie in Attributen) */
function gsp_word_key(array $w): string { return is_string($w['id'] ?? null) && $w['id'] !== '' ? $w['id'] : 'h:' . substr(hash('sha256', gsw_str($w['value'] ?? '')), 0, 20); }
function gsp_word_save(array $ctx, array $in): array {
    $value = gsp_word_clean(gsw_str($in['value'] ?? ''));
    if ($value === '') throw new AtpcError('Bitte ein Wort angeben.');
    if (gsw_graphemes($value) > GSP_WORD_G || strlen($value) > GSP_WORD_B) throw new AtpcError('Der Eintrag ist zu lang.');
    $key = gsw_str($in['key'] ?? '');
    $targets = ($in['target'] ?? '') === 'tag' ? ['tag'] : ['content', 'tag'];
    $who = ($in['nofollow'] ?? '') === '1' ? 'exclude-following' : 'all';
    $ablauf = gsw_str($in['expiry'] ?? '');
    if ($ablauf !== '' && $ablauf !== 'keep' && !isset(GSP_EXPIRY[$ablauf])) throw new AtpcError('Unbekannte Aktion.');
    $until = isset(GSP_EXPIRY[$ablauf]) ? gmdate('Y-m-d\TH:i:s', atpc_now() + GSP_EXPIRY[$ablauf]) . '.000Z' : null;
    gsw_limit($ctx);
    gsp_prefs_update($ctx, GSP_WORDS, function (?string $entry) use ($value, $key, $targets, $who, $ablauf, $until) {
        [$map, $items] = gsp_section($entry, GSP_WORDS);
        $found = false;
        // dasselbe Wort mit gleichem Ziel nicht ein zweites Mal; ein abgelaufener Eintrag wird stattdessen erneuert
        $same = fn(array $w) => gsp_norm(gsp_word_clean(gsw_str($w['value'] ?? ''))) === gsp_norm($value) && in_array('content', (array)($w['targets'] ?? []), true) === in_array('content', $targets, true);
        foreach ($items as $raw) {
            $w = (array)json_decode($raw, true);
            if (!$same($w) || ($key !== '' && gsp_word_key($w) === $key)) continue;
            if ($key === '' && !gsp_compile([$w])) { $key = gsp_word_key($w); break; }
            throw new AtpcError('Dieses Wort ist schon eingetragen.');
        }
        foreach ($items as $i => $raw) {
            $w = gsp_map($raw);
            if ($w === null || $key === '' || gsp_word_key((array)json_decode($raw, true)) !== $key) continue;
            gsp_set($w, 'value', $value);
            gsp_set($w, 'targets', $targets);
            gsp_set($w, 'actorTarget', $who);
            if ($ablauf !== 'keep') gsp_set($w, 'expiresAt', $until);
            $items[$i] = gsp_obj($w);
            $found = true;
            break;
        }
        if ($key !== '' && !$found) throw new AtpcError('Der Eintrag ist nicht mehr da – bitte neu laden.', 'gone');
        if (!$found) {
            if (count($items) >= GSP_MAX_ITEMS) throw new AtpcError('Zu viele stumme Wörter – bitte alte löschen.');
            $items[] = gsp_enc(['id' => atpc_tid(), 'value' => $value, 'targets' => $targets, 'actorTarget' => $who] + ($until !== null ? ['expiresAt' => $until] : []));
        }
        return gsp_section_out($map, $items);
    });
    return ['ok' => true];
}
function gsp_word_delete(array $ctx, array $in): array {
    $key = gsw_str($in['key'] ?? '');
    if ($key === '') throw new AtpcError('Unbekannte Aktion.');
    gsw_limit($ctx);
    gsp_prefs_update($ctx, GSP_WORDS, function (?string $entry) use ($key) {
        if ($entry === null) return null;
        [$map, $items] = gsp_section($entry, GSP_WORDS);
        $left = array_values(array_filter($items, fn($raw) => gsp_word_key((array)json_decode($raw, true)) !== $key));
        return count($left) === count($items) ? null : gsp_section_out($map, $left);
    });
    return ['ok' => true];
}
/** Beitrag ausblenden bzw. wieder einblenden */
function gsp_hide_post(array $ctx, array $in): array {
    $uri = gsw_uri_from($in, 'app.bsky.feed.post');
    $on = ($in['on'] ?? '') === '1';
    if ($on && gsw_parts($uri)[0] === $ctx['me']) throw new AtpcError('Eigene Beiträge lassen sich nicht ausblenden.');
    gsw_limit($ctx);
    gsp_prefs_update($ctx, GSP_HIDDEN, function (?string $entry) use ($uri, $on) {
        if ($entry === null && !$on) return null;
        [$map, $items] = gsp_section($entry, GSP_HIDDEN);
        $left = array_values(array_filter($items, fn($raw) => json_decode($raw) !== $uri));
        if ($on) {
            if (count($left) !== count($items)) return null;
            if (count($items) >= GSP_MAX_HIDDEN) throw new AtpcError('Du hast schon sehr viele Beiträge ausgeblendet. Räume zuerst unter „Stumm & blockiert“, Reiter „Ausgeblendet“, auf.');
            $left[] = gsp_enc($uri);
        }
        elseif (count($left) === count($items)) return null;
        return gsp_section_out($map, $left);
    });
    return ['ok' => true];
}

/** die ältesten ausgeblendeten Beiträge wieder einblenden (nur auf Klick); n = angezeigte Anzahl, damit ein zweiter Klick nach verlorener Antwort nicht noch mehr einblendet */
function gsp_hidden_trim(array $ctx, array $in): array {
    gsw_limit($ctx);
    $n = gsw_str($in['n'] ?? '');
    $done = gsp_prefs_update($ctx, GSP_HIDDEN, function (?string $entry) use ($n) {
        if ($entry === null) return null;
        [$map, $items] = gsp_section($entry, GSP_HIDDEN);
        if (!$items) return null;
        if ((string)count($items) !== $n || count($items) <= GSP_TRIM) throw new AtpcError('Die Liste hat sich geändert – bitte neu laden.');
        return gsp_section_out($map, array_slice($items, GSP_TRIM));
    });
    if (!$done) throw new AtpcError('Keine ausgeblendeten Beiträge.');
    return ['ok' => true];
}

// ---------------------------------------------------------------- Feeds
/** gespeicherte Feeds (angeheftet oder nicht), in der gespeicherten Reihenfolge */
function gsp_saved_feeds(array $ctx): array { return array_values(array_filter(gsp_read_items($ctx, GSP_FEEDS), 'is_array')); }
/** Feed-Adresse aus dem Eingabefeld: at://… oder https://bsky.app/profile/…/feed/… */
function gsp_feed_address(array $ctx, string $in): string {
    $in = trim($in);
    if (str_starts_with($in, 'at://')) { $p = gsw_parts($in); if ($p && $p[1] === 'app.bsky.feed.generator') return $in; }
    elseif (preg_match('#^https://bsky\.app/profile/([A-Za-z0-9:.%-]{3,253})/feed/([A-Za-z0-9._~:-]{1,512})/?$#D', $in, $m)) {
        $did = $m[1];
        if (!atp_valid_did($did)) $did = atp_valid_handle($did) ? gsw_str(gsw_get($ctx, 'app.bsky.actor.getProfile', ['actor' => $did])['did'] ?? '') : '';
        if (atp_valid_did($did)) return gsw_uri_from(['did' => $did, 'rkey' => $m[2]], 'app.bsky.feed.generator');
    }
    throw new AtpcError('Bitte die Adresse eines Feeds angeben (https://bsky.app/profile/…/feed/…).');
}
/** nur, was auch angezeigt werden darf (Name und Ersteller durch dieselben Filter) */
function gsp_feed_check(array $ctx, string $uri): void {
    $v = gsw_arr(gsw_arr(gsw_get_fresh($ctx, 'app.bsky.feed.getFeedGenerators', ['feeds' => [$uri]])['feeds'] ?? null)[0] ?? null);
    if (!$v || ($v['uri'] ?? '') !== $uri || !gsw_thing_ok($v, $ctx)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
}
/** nur eine Liste, die auch angezeigt werden darf und als Feed taugt */
function gsp_list_check(array $ctx, string $uri): void {
    $l = gsl_list($ctx, $uri, true);
    if (gsl_is_mod($l) || !gsw_thing_ok($l, $ctx)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
}
/** angeheftete zuerst (wie die Bluesky-App), sonst bleibt die Reihenfolge */
function gsp_pinned_first(array $items): array {
    $a = []; $b = [];
    foreach ($items as $raw) { if (gsp_get_field((array)gsp_map($raw), 'pinned') === true) $a[] = $raw; else $b[] = $raw; }
    return array_merge($a, $b);
}
/** feed_pin (on), feed_move (neben „vor“), feed_remove, feed_add (adresse) */
function gsp_feed_change(array $ctx, string $act, array $in): array {
    $id = gsw_str($in['id'] ?? '');
    $on = ($in['on'] ?? '') === '1';
    $uri = '';
    if ($act === 'feed_add') { $uri = gsp_feed_address($ctx, gsw_str($in['adresse'] ?? '')); $on = true; }
    elseif ($act === 'feed_pin' && $id === '') $uri = gsw_uri_from($in, ($in['kind'] ?? '') === 'list' ? 'app.bsky.graph.list' : 'app.bsky.feed.generator');
    elseif ($id === '') throw new AtpcError('Unbekannte Aktion.');
    $kind = $uri !== '' && gsw_parts($uri)[1] === 'app.bsky.graph.list' ? 'list' : 'feed';
    if ($uri !== '' && $on) { if ($kind === 'list') gsp_list_check($ctx, $uri); else gsp_feed_check($ctx, $uri); }
    gsw_limit($ctx);
    gsp_prefs_update($ctx, GSP_FEEDS, function (?string $entry, array $all) use ($act, $id, $on, $uri, $in, $kind) {
        if ($entry === null) {
            // nur die alte Form vorhanden: eine neue Liste würde die bisherigen Feeds in anderen Apps verdecken
            foreach ($all as $raw) if (gsp_type($raw) === GSP_FEEDS_ALT) throw new AtpcError('Deine Feeds liegen noch in der alten Form – bitte öffne einmal die Feeds in der Bluesky-App.', 'prefs');
            if ($uri === '' || !$on) return null;
        }
        [$map, $items] = gsp_section($entry, GSP_FEEDS);
        if ($entry === null) $items[] = gsp_enc(['id' => atpc_tid(), 'type' => 'timeline', 'value' => 'following', 'pinned' => true]);
        $field = fn(string $raw, string $f) => gsp_get_field((array)gsp_map($raw), $f);
        $at = null;
        foreach ($items as $i => $raw) if ($id !== '' ? $field($raw, 'id') === $id : $field($raw, 'value') === $uri) { $at = $i; break; }
        if ($at === null) {
            if ($uri === '') throw new AtpcError('Der Eintrag ist nicht mehr da – bitte neu laden.', 'gone');
            if (!$on) return null;
            if (count($items) >= GSP_MAX_ITEMS) throw new AtpcError('Zu viele Feeds – bitte alte entfernen.');
            $items[] = gsp_enc(['id' => atpc_tid(), 'type' => $kind, 'value' => $uri, 'pinned' => true]);
            return gsp_section_out($map, gsp_pinned_first($items));
        }
        $timeline = $field($items[$at], 'type') === 'timeline';
        if ($act === 'feed_move') {
            $to = null;
            foreach ($items as $i => $raw) if ($field($raw, 'id') === gsw_str($in['vor'] ?? '')) { $to = $i; break; }
            // nur innerhalb von „angeheftet“ bzw. „gespeichert“
            if ($to === null || $to === $at || $field($items[$to], 'pinned') !== $field($items[$at], 'pinned')) return null;
            $moved = array_splice($items, $at, 1);
            array_splice($items, $to, 0, $moved);
            return gsp_section_out($map, $items);
        }
        if ($act === 'feed_remove' || ($act === 'feed_pin' && !$on)) {
            if ($timeline) throw new AtpcError('„Folge ich“ lässt sich nicht lösen oder entfernen.');
        }
        if ($act === 'feed_remove') { array_splice($items, $at, 1); return gsp_section_out($map, $items); }
        $m = gsp_map($items[$at]);
        gsp_set($m, 'pinned', $on);
        $items[$at] = gsp_obj($m);
        return gsp_section_out($map, gsp_pinned_first($items));
    });
    return ['ok' => true];
}
/** Knopf „Anheften“ bzw. „Lösen“ im Kopf eines Feeds */
function gsp_feed_button(string $uri, array $ctx, string $kind = 'feed'): string {
    if (!$ctx['write']) return '';
    try { $pinned = (bool)array_filter(gsp_saved_feeds($ctx), fn($i) => ($i['value'] ?? '') === $uri && !empty($i['pinned'])); }
    catch (AtpError $e) { return ''; }
    return '<p><button type="button" class="btn btn-sm" data-ord="feed_pin"' . gsw_ref($uri) . ($kind === 'list' ? ' data-kind="list"' : '') . ' data-on="' . ($pinned ? '' : '1') . '">' . gn_ui('anheften') . ' <span>' . ($pinned ? 'Feed lösen' : ($kind === 'list' ? 'Als Feed anheften' : 'Feed anheften')) . '</span></button></p>';
}
/** Übersicht „Feeds“: angeheftet und gespeichert */
function gsp_view_feeds(array $ctx): array {
    $items = gsp_saved_feeds($ctx);
    $uris = [];
    foreach ($items as $i) if (($i['type'] ?? '') === 'feed' && gsw_parts(gsw_str($i['value'] ?? ''))) $uris[] = $i['value'];
    $views = [];
    if ($uris) foreach (atpc_xrpc_list($ctx['uid'], $ctx['acc'], 'app.bsky.feed.getFeedGenerators', 'feeds', $uris, 'feeds', gsla_accept($ctx), $partial) as $v)
        if (is_array($v)) $views[gsw_str($v['uri'] ?? '')] = $v;
    $can = $ctx['write'] && !gsw_write_blocked();
    $groups = [true => [], false => []];
    // Listen-Namen einzeln abrufen: begrenzte Zahl und Gesamtzeit, der Rest erscheint ohne Namen
    $asked = 0; $until = microtime(true) + GSP_LIST_SECONDS; $unnamed = 0;
    foreach ($items as $i) {
        $type = gsw_str($i['type'] ?? ''); $uri = gsw_str($i['value'] ?? '');
        if (!is_string($i['id'] ?? null)) continue;
        if ($type === 'timeline') $row = ['name' => 'Folge ich', 'own' => false, 'go' => ['home', ' data-src="following"'], 'av' => '', 'icon' => 'haus'];
        elseif ($type === 'feed' && isset($views[$uri])) {
            $v = $views[$uri];
            if (!gsw_thing_ok($v, $ctx)) continue;
            $row = ['name' => gsw_str($v['displayName'] ?? ''), 'own' => true, 'go' => ['feed', gsw_ref($uri)], 'av' => gsw_cdn($v['avatar'] ?? ''), 'icon' => 'liste'];
        } elseif ($type === 'list' && gsw_parts($uri) && ($asked >= GSP_LIST_MAX || microtime(true) > $until)) {
            $unnamed++;
            $row = ['name' => 'Liste', 'own' => false, 'go' => ['list', gsw_ref($uri)], 'av' => '', 'icon' => 'liste'];
        } elseif ($type === 'list' && gsw_parts($uri)) {
            $asked++;
            try { $v = gsw_arr(gsw_get($ctx, 'app.bsky.graph.getList', ['list' => $uri, 'limit' => 1])['list'] ?? null); }
            catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; $v = []; }
            if (!$v || !gsw_thing_ok($v, $ctx)) { if (!$v) $ctx['hidden']++; continue; }
            $row = ['name' => gsw_str($v['name'] ?? ''), 'own' => true, 'go' => ['list', gsw_ref($uri)], 'av' => gsw_cdn($v['avatar'] ?? ''), 'icon' => 'liste'];
        } else { $ctx['hidden']++; continue; }
        $groups[!empty($i['pinned'])][] = $row + ['id' => $i['id'], 'type' => $type];
    }
    $html = '';
    foreach ([[true, 'Angeheftet'], [false, 'Gespeichert']] as [$pinned, $title]) {
        if (!$groups[$pinned]) continue;
        $html .= '<h3>' . $title . '</h3>';
        $g = $groups[$pinned];
        foreach ($g as $k => $r) {
            $id = ' data-id="' . e($r['id']) . '"';
            $name = $r['own'] ? ' data-no-i18n' : '';
            $btn = fn(string $ord, string $icon, string $text, string $attrs, bool $off = false) => '<button type="button" class="gsw-act" data-ord="' . $ord . '"' . $id . $attrs . ($off ? ' disabled' : '') . '>' . gn_ui($icon) . ' <span>' . $text . '</span></button>';
            $html .= '<article class="gsw-row gsw-feedrow">' . ($r['av'] !== '' ? '<img class="gsw-av" src="' . e($r['av']) . '" width="44" height="44" alt="" loading="lazy" referrerpolicy="no-referrer">' : '<span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui($r['icon']) . '</span>')
                . '<div><button type="button" class="gsw-who" data-go="' . $r['go'][0] . '"' . $r['go'][1] . '><b' . $name . '>' . e($r['name']) . '</b></button>'
                . (!$can || !$ctx['ord'] ? '' : '<div class="gsw-tools">'
                    . $btn('feed_move', 'hoch', 'Nach oben', ' data-vor="' . e($g[$k - 1]['id'] ?? '') . '" data-dir="hoch"', $k === 0)
                    . $btn('feed_move', 'runter', 'Nach unten', ' data-vor="' . e($g[$k + 1]['id'] ?? '') . '" data-dir="runter"', $k === count($g) - 1)
                    . ($r['type'] === 'timeline' ? '' : $btn('feed_pin', 'anheften', $pinned ? 'Lösen' : 'Anheften', ' data-on="' . ($pinned ? '' : '1') . '"')
                        . $btn('feed_remove', 'loeschen', 'Entfernen', '')) . '</div>')
                . '</div></article>';
        }
    }
    $head = '<h2>Feeds</h2>' . ($unnamed ? gsw_note('Bei einigen Listen wird der Name hier nicht geladen.') : '');
    if (!$ctx['write']) $head .= gsw_note('Nur lesen – zum Ändern „Schreiben erlauben“.');
    elseif (!$ctx['ord']) $head .= gsp_allow_form($ctx);
    elseif ($can) $head .= '<form class="gsw-search" data-ordform="feed_add"><label class="gsw-f gsw-q"><span>Feed hinzufügen (Adresse)</span><input type="url" name="adresse" required maxlength="700" placeholder="https://bsky.app/profile/…/feed/…" autocomplete="off"></label>'
        . '<button type="submit" class="btn">' . gn_ui('plus') . ' <span>Hinzufügen</span></button></form>';
    return gsw_result('Feeds', $head, $html, $ctx, null, '', 'Noch keine gespeicherten Feeds.');
}

// ---------------------------------------------------------------- Ansicht: stumme Wörter und ausgeblendete Beiträge
/** Formular zum Hinzufügen bzw. (edit) zum Ändern – die Werte trägt beim Ändern erst der Browser ein */
function gsp_word_form(bool $edit = false): string {
    $opt = fn(string $v, string $n) => '<option value="' . $v . '">' . $n . '</option>';
    return '<form class="gsw-wform" data-ordform="word_save"><input type="hidden" name="key" value="">'
        . '<label class="gsw-f"><span>Wort oder Hashtag</span><input type="text" name="value" required maxlength="' . GSP_WORD_G . '" autocomplete="off"></label>'
        . '<label class="gsw-f"><span>Gilt für</span><select name="target">' . $opt('beides', 'Text und Tags') . $opt('tag', 'Nur Tags') . '</select></label>'
        . '<label class="gsw-f"><span>Ablauf</span><select name="expiry">' . ($edit ? $opt('keep', 'Unverändert') : '') . $opt('', 'Immer') . $opt('24h', '24 Stunden') . $opt('7d', '7 Tage') . $opt('30d', '30 Tage') . '</select></label>'
        . '<label class="gsw-check"><input type="checkbox" name="nofollow" value="1"> <span>Nicht bei Personen, denen ich folge</span></label>'
        . '<button type="submit" class="btn btn-sm">' . ($edit ? 'Speichern' : 'Hinzufügen') . '</button></form>';
}
/** Seitenanfang aus der Fortsetzungs-Marke */
function gsp_offset(array $in): int { $c = gsw_cursor($in); return ctype_digit($c) ? min(100000, (int)$c) : 0; }
function gsp_view_words(array $ctx, string $head, array $in): array {
    $can = $ctx['write'] && $ctx['ord'] && !gsw_write_blocked();
    $from = gsp_offset($in);
    $items = '';
    if ($from === 0) {
        if (!$ctx['write']) $head .= gsw_note('Nur lesen – zum Ändern „Schreiben erlauben“.');
        elseif (!$ctx['ord']) $head .= gsp_allow_form($ctx);
        elseif ($can) $head .= gsp_word_form() . '<template id="gswWordT">' . gsp_word_form(true) . '</template>';
    } else $head = '';
    // neueste zuerst
    $all = array_reverse(array_values(array_filter(gsp_read_items($ctx, GSP_WORDS), fn($w) => is_array($w) && is_string($w['value'] ?? null))));
    foreach (array_slice($all, $from, GSP_PAGE_WORDS) as $w) {
        $until = is_string($w['expiresAt'] ?? null) ? strtotime($w['expiresAt']) : false;
        $content = in_array('content', (array)($w['targets'] ?? []), true);
        $info = '<span>' . ($content ? 'Text und Tags' : 'Nur Tags') . '</span>'
            . ($until === false ? '' : ' · <span>' . ($until <= atpc_now() ? 'abgelaufen' : 'bis') . '</span> ' . gsw_time($w['expiresAt']))
            . (($w['actorTarget'] ?? '') === 'exclude-following' ? ' · <span>nicht bei Personen, denen ich folge</span>' : '');
        // Begriffe aus der Schutz-Sperre werden nicht wiederholt – auch nicht in Attributen
        $blocked = sb_blocked($w['value']);
        $name = $blocked ? '<b>Gesperrter Begriff</b>' : '<b data-no-i18n>' . e($w['value']) . '</b>';
        $key = ' data-key="' . e(gsp_word_key($w)) . '"';
        $items .= '<article class="gsw-row gsw-word"><div>' . $name . '<p class="gsw-note">' . $info . '</p>'
            . (!$can ? '' : '<div class="gsw-tools">' . ($blocked ? '' : '<button type="button" class="gsw-act gsw-wedit"' . $key . ' data-value="' . e($w['value']) . '" data-target="' . ($content ? 'beides' : 'tag') . '" data-nofollow="' . (($w['actorTarget'] ?? '') === 'exclude-following' ? '1' : '') . '">' . gn_ui('bearbeiten') . ' <span>Ändern</span></button>')
                . '<button type="button" class="gsw-act" data-ord="word_delete"' . $key . '>' . gn_ui('loeschen') . ' <span>Löschen</span></button></div>') . '</div></article>';
    }
    return gsw_result('Stumm & blockiert', $head, $items, $ctx, ['act' => 'order', 'tab' => 'words'], count($all) > $from + GSP_PAGE_WORDS ? (string)($from + GSP_PAGE_WORDS) : '', 'Noch keine stummen Wörter.');
}
function gsp_view_hidden(array $ctx, string $head, array $in): array {
    $raw = gsp_read_items($ctx, GSP_HIDDEN);
    $uris = array_reverse(array_values(array_filter($raw, fn($u) => is_string($u) && gsw_parts($u))));
    $can = $ctx['write'] && $ctx['ord'] && !gsw_write_blocked();
    $from = gsp_offset($in);
    if ($from === 0) {
        if (!$ctx['write']) $head .= gsw_note('Nur lesen – zum Ändern „Schreiben erlauben“.');
        elseif (!$ctx['ord']) $head .= gsp_allow_form($ctx);
        elseif ($can && count($raw) > GSP_TRIM) $head .= '<p class="gsw-note"><b>' . count($raw) . '</b> <span>ausgeblendete Beiträge, höchstens</span> <b>' . GSP_MAX_HIDDEN . '</b></p>'
            . '<p><button type="button" class="btn btn-sm" data-ord="hidden_trim" data-n="' . count($raw) . '">' . gn_ui('auge') . ' <span>Die ältesten 100 wieder einblenden</span></button></p>';
    } else $head = '';
    $page = array_slice($uris, $from, GSP_PAGE_HIDDEN);
    $posts = [];
    if ($page) foreach (atpc_xrpc_list($ctx['uid'], $ctx['acc'], 'app.bsky.feed.getPosts', 'uris', $page, 'posts', gsla_accept($ctx), $partial) as $p) if (is_array($p)) $posts[gsw_str($p['uri'] ?? '')] = $p;
    $items = '';
    foreach ($page as $u) {
        $p = $posts[$u] ?? null;
        // dieselben Filter wie sonst (18+, Schutz), nur das Ausblenden selbst nicht
        if ($p !== null && gsw_post_verdict($p, $ctx) !== 'ok') { $ctx['hidden']++; continue; }
        $a = gsw_arr($p['author'] ?? null);
        $items .= '<article class="gsw-row"><div>' . ($p === null ? '<p class="gsw-note">Dieser Beitrag wurde gelöscht oder ist nicht abrufbar.</p>'
            : gsw_who($a) . gsw_warn_wrap('<p data-no-i18n>' . e(mb_substr(gsw_str(gsw_arr($p['record'] ?? null)['text'] ?? ''), 0, 200)) . '</p>', gsw_post_warn($p, $ctx)))
            . ($can ? '<button type="button" class="gsw-act" data-ord="hidepost" data-on=""' . gsw_ref($u) . '>' . gn_ui('auge') . ' <span>Wieder einblenden</span></button>' : '') . '</div></article>';
    }
    return gsw_result('Stumm & blockiert', $head, $items, $ctx, ['act' => 'order', 'tab' => 'hidden'], count($uris) > $from + GSP_PAGE_HIDDEN ? (string)($from + GSP_PAGE_HIDDEN) : '', 'Keine ausgeblendeten Beiträge.');
}
