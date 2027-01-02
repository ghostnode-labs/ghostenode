<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostTranslate: Wortliste (gemeinsam = user_id 0, sonst eigene je Person) und Schutz der Begriffe vor dem Übersetzen.
 * Eigene Umsetzung. Gelesen, nichts übernommen: DeepL-Doku (tag_handling=xml, ignore_tags) und LibreTranslate 1.11.0
 * (libretranslate/glossary.py: eigene Platzhalter der Form V0Z; argostranslatefiles/translatehtml.py und argostranslate/tags.py, AGPL-3.0/MIT).
 * Warum LibreTranslate NICHT mit format=html + translate="no": tags.py übersetzt dort Stücke getrennt bzw. gibt Texte über 200 Zeichen
 * unübersetzt zurück. Darum bekommt LibreTranslate Text mit V0Z-Platzhaltern, DeepL XML mit <x>0</x> (ignore_tags=x).
 * Immer geschützt (auch ohne Wortliste): Links, E-Mail-Adressen, @Namen, #Hashtags.
 */
const GT_WORDS_COMMON = 500;
const GT_WORDS_OWN = 200;
const GT_WORD_LEN = 80;

/** Links, Mail-Adressen, @Namen, #Hashtags */
const GT_KEEP_RE = '(?:https?://|www\.)[^\s<>"「」『』、。，）]*[^\s<>"「」『』、。，）.,;:!?\]\}\'()…]'
    . '|[A-Za-z0-9._+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+'
    . '|(?<![\p{L}\p{N}_])@[A-Za-z0-9_](?:[A-Za-z0-9_.\-]*[A-Za-z0-9_])?(?:@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+)?'
    . '|(?<![\p{L}\p{N}_&])#[\p{L}\p{M}\p{N}_ー]+';

/** Rand eines Worts: je nach Schrift des ersten/letzten Zeichens darf daneben kein Zeichen derselben Art stehen (Japanisch/Chinesisch hat keine Wortgrenzen) */
function gt_word_edge(string $char, bool $before): string {
    $set = preg_match('/[\p{Katakana}ー]/u', $char) ? '\p{Katakana}ー'
        : (preg_match('/\p{Hiragana}/u', $char) ? '\p{Hiragana}'
        : (preg_match('/\p{Han}/u', $char) ? ''
        : (preg_match('/\p{Hangul}/u', $char) ? '\p{Hangul}'
        : (preg_match('/[\p{L}\p{M}\p{N}_]/u', $char) ? '\p{Latin}\p{Greek}\p{Cyrillic}\p{Arabic}\p{Hebrew}\p{Thai}\p{M}\p{N}_' : ''))));
    return $set === '' ? '' : ($before ? '(?<![' . $set . '])' : '(?![' . $set . '])');
}

// ---------------------------------------------------------------- Liste

/** Einträge eines Eigentümers (0 = gemeinsam) → [['id', 'term', 'trans' => [Code => Wort], 'nocase']] */
function gt_words_list(int $owner): array {
    $st = site_db()->prepare('SELECT id, term, trans, nocase FROM gt_words WHERE user_id = ? ORDER BY term, id'); $st->execute([$owner]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $t = json_decode((string)$r['trans'], true);
        $out[] = ['id' => (int)$r['id'], 'term' => (string)$r['term'], 'trans' => is_array($t) ? array_filter($t, 'is_string') : [], 'nocase' => (int)$r['nocase'] === 1];
    }
    return $out;
}
/** gemeinsame und eigene Liste; die eigene geht bei gleichem Begriff vor */
function gt_words_for(int $uid): array {
    $out = [];
    foreach (array_merge(gt_words_list(0), $uid > 0 ? gt_words_list($uid) : []) as $e) $out[mb_strtolower($e['term'])] = $e;
    return array_values($out);
}
/** feste Übersetzung für die Zielsprache (EN-GB findet auch EN-US) oder null */
function gt_word_target(array $trans, string $target): ?string {
    if (isset($trans[$target])) return $trans[$target];
    foreach (['EN-' => ['EN-US', 'EN-GB'], 'ZH' => []] as $prefix => $codes)
        if (str_starts_with($target, $prefix)) foreach ($codes as $c) if (isset($trans[$c])) return $trans[$c];
    return null;
}
/** $in: term, mode ('nie' | 'fest'), lang, translation, nocase. Gleicher Begriff (ohne Groß/Klein): ergänzen. → Meldung; GtError */
function gt_word_save(int $owner, array $in): string {
    $s = fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $bad = fn(string $v) => $v === '' || !mb_check_encoding($v, 'UTF-8') || mb_strlen($v) > GT_WORD_LEN || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $v);
    $term = $s('term');
    if ($bad($term)) throw new GtError('Begriff: 1 bis ' . GT_WORD_LEN . ' Zeichen in einer Zeile.');
    if (!preg_match('/\p{L}/u', $term) || (mb_strlen($term) < 2 && preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]/u', $term))) throw new GtError('Dieser Begriff ist zu kurz oder enthält keine Buchstaben.');
    $fixed = $s('mode') === 'fest';
    $lang = $s('lang'); $to = $s('translation');
    if ($fixed && !isset(TR_LANGS[$lang])) throw new GtError('Bitte eine Zielsprache wählen.');
    if ($fixed && $bad($to)) throw new GtError('Übersetzung: 1 bis ' . GT_WORD_LEN . ' Zeichen in einer Zeile.');
    $old = null; $list = gt_words_list($owner);
    foreach ($list as $e) if (mb_strtolower($e['term']) === mb_strtolower($term)) { $old = $e; break; }
    $max = $owner === 0 ? GT_WORDS_COMMON : GT_WORDS_OWN;
    if (!$old && count($list) >= $max) throw new GtError('Die Liste ist voll (höchstens ' . $max . ' Begriffe).');
    $trans = $fixed ? array_merge($old['trans'] ?? [], [$lang => $to]) : [];
    $row = [$term, (string)json_encode((object)$trans, JSON_UNESCAPED_UNICODE), empty($in['nocase']) ? 0 : 1];
    if ($old) site_db()->prepare('UPDATE gt_words SET term = ?, trans = ?, nocase = ? WHERE id = ? AND user_id = ?')->execute(array_merge($row, [$old['id'], $owner]));
    else site_db()->prepare('INSERT INTO gt_words (term, trans, nocase, user_id) VALUES (?, ?, ?, ?)')->execute(array_merge($row, [$owner]));
    return 'Begriff gespeichert.';
}
function gt_word_delete(int $owner, int $id): string {
    $st = site_db()->prepare('DELETE FROM gt_words WHERE id = ? AND user_id = ?'); $st->execute([$id, $owner]);
    if ($st->rowCount() < 1) throw new GtError('Diesen Begriff gibt es nicht.');
    return 'Begriff entfernt.';
}

/** Startliste aus der Datei (Migration 49) */
function gt_words_seed(PDO|Db $db, string $file): void {
    $have = $db->query('SELECT COUNT(*) FROM gt_words WHERE user_id = 0');
    $n = (int)$have->fetchColumn(); $have->closeCursor();
    if ($n > 0) return;
    $ins = $db->prepare('INSERT INTO gt_words (user_id, term, trans, nocase) VALUES (0, ?, ?, ?)');
    foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || $line[0] === '#') continue;
        [$term, $nocase, $pairs] = array_pad(explode("\t", $line), 3, '');
        $trans = [];
        foreach (array_filter(explode(';', $pairs)) as $p) { [$k, $v] = array_pad(explode('=', $p, 2), 2, ''); if ($v !== '') $trans[$k] = $v; }
        $ins->execute([$term, (string)json_encode((object)$trans, JSON_UNESCAPED_UNICODE), (int)$nocase]);
    }
}

// ---------------------------------------------------------------- Schützen und wieder einsetzen

/**
 * Text zerlegen → ['plain' => [Text, …], 'items' => [['out' => Wort, 'keep' => bool], …]] mit count(plain) = count(items) + 1.
 * 'keep' = Link/@Name/#Hashtag (oder ein vorhandenes „V0Z“), sonst ein Begriff der Wortliste.
 */
function gt_mask(string $text, array $words, string $target): array {
    $exact = []; $lower = []; $alts = [];
    usort($words, fn($a, $b) => mb_strlen($b['term']) <=> mb_strlen($a['term']) ?: strcmp($a['term'], $b['term']));
    foreach ($words as $e) {
        $out = null;
        if ($e['trans'] && ($out = gt_word_target($e['trans'], $target)) === null) continue;   // feste Übersetzung nur in anderen Sprachen: normal übersetzen
        if ($e['nocase']) $lower[mb_strtolower($e['term'])] = [$out]; else $exact[$e['term']] = [$out];
        $q = preg_quote($e['term'], '~');
        $alts[] = gt_word_edge(mb_substr($e['term'], 0, 1), true) . ($e['nocase'] ? '(?i:' . $q . ')' : $q) . gt_word_edge(mb_substr($e['term'], -1), false);
    }
    $re = '~(?<keep>' . GT_KEEP_RE . '|[Vv]\d+[Zz])' . ($alts ? '|(?:' . implode('|', $alts) . ')' : '') . '~u';
    $plain = []; $items = []; $pos = 0;
    if (@preg_match_all($re, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) { error_log('ghosttranslate: Wortliste nicht anwendbar'); $m = []; }
    foreach ($m as $hit) {
        [$found, $at] = $hit[0];
        $keep = isset($hit['keep']) && $hit['keep'][1] >= 0 && $hit['keep'][0] !== '';
        $e = $keep ? null : ($exact[$found] ?? $lower[mb_strtolower($found)] ?? null);
        if (!$keep && $e === null) continue;
        $plain[] = substr($text, $pos, $at - $pos);
        $items[] = ['out' => $e[0] ?? $found, 'keep' => $keep];
        $pos = $at + strlen($found);
    }
    $plain[] = substr($text, $pos);
    return ['plain' => $plain, 'items' => $items];
}
/** Text für den Anbieter: DeepL XML (<x>n</x>), LibreTranslate „VnZ“ */
function gt_masked_text(array $m, bool $xml): string {
    $out = '';
    foreach ($m['plain'] as $i => $p) {
        $out .= $xml ? htmlspecialchars($p, ENT_NOQUOTES | ENT_XML1, 'UTF-8') : $p;
        if (isset($m['items'][$i])) $out .= $xml ? '<x>' . $i . '</x>' : 'V' . $i . 'Z';
    }
    return $out;
}
/** Antwort wieder zusammensetzen; null = ein Platzhalter fehlt, ist doppelt oder beschädigt (dann wird nichts davon gezeigt) */
function gt_unmask(string $out, array $m, bool $xml): ?string {
    $parts = preg_split($xml ? '~<x>\s*(\d+)\s*</x>~' : '~V(\d+)Z~i', $out, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return null;
    $seen = []; $res = '';
    foreach ($parts as $k => $p) {
        if ($k % 2) {
            $i = (int)$p;
            if (!isset($m['items'][$i]) || isset($seen[$i])) return null;
            $seen[$i] = true; $res .= $m['items'][$i]['out'];
        } else {
            if ($xml && strpbrk($p, '<>') !== false) return null;
            if (!$xml && preg_match('~V\s*\d+\s*Z~i', $p)) return null;
            $res .= $xml ? html_entity_decode($p, ENT_QUOTES | ENT_XML1, 'UTF-8') : $p;
        }
    }
    return count($seen) === count($m['items']) ? $res : null;
}

// ---------------------------------------------------------------- Anzeige (uebersetzer.php und Zentrale)

/**
 * Liste mit Entfernen-Knöpfen und Formular zum Eintragen. $form(Aktion) liefert den Anfang des Formulars samt versteckten Feldern.
 * Begriffe sind fremder Inhalt: escaped und vom Seiten-Wörterbuch ausgenommen (data-no-i18n).
 */
function gt_words_panel(array $rows, callable $form, string $add, string $del, int $max): string {
    $h = fn(string $v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $out = '<p class="gt-note"><span data-no-i18n>' . count($rows) . ' / ' . $max . '</span> Begriffe</p>';
    if ($rows) {
        $out .= '<div class="gt-words" tabindex="0" role="region" aria-label="Wortliste"><table><thead><tr><th scope="col">Begriff</th><th scope="col">Regel</th><th scope="col">Groß/klein</th><th scope="col"><span class="gt-sr">Entfernen</span></th></tr></thead><tbody>';
        foreach ($rows as $e) {
            $rule = '';
            foreach ($e['trans'] as $code => $word) $rule .= '<div><span>' . $h(TR_LANGS[$code][1] ?? $code) . '</span>: <span data-no-i18n translate="no">' . $h($word) . '</span></div>';
            $out .= '<tr><td data-no-i18n translate="no">' . $h($e['term']) . '</td><td>' . ($rule ?: 'nie übersetzen') . '</td><td>' . ($e['nocase'] ? 'egal' : 'genau') . '</td><td>'
                . $form($del) . '<input type="hidden" name="id" value="' . $e['id'] . '"><button class="btn" type="submit">Entfernen</button></form></td></tr>';
        }
        $out .= '</tbody></table></div>';
    }
    $opt = '';
    foreach (TR_LANGS as $code => [, $name]) $opt .= '<option value="' . $h($code) . '">' . $h($name) . '</option>';
    return $out . $form($add) . '<div class="gt-addrow">'
        . '<label class="gt-f"><span>Begriff</span><input type="text" name="term" maxlength="' . GT_WORD_LEN . '" required autocomplete="off"></label>'
        . '<label class="gt-f"><span>Regel</span><select name="mode"><option value="nie">nie übersetzen</option><option value="fest">feste Übersetzung</option></select></label>'
        . '<label class="gt-f"><span>Zielsprache (bei fester Übersetzung)</span><select name="lang">' . $opt . '</select></label>'
        . '<label class="gt-f"><span>Übersetzung</span><input type="text" name="translation" maxlength="' . GT_WORD_LEN . '" autocomplete="off"></label>'
        . '<label class="gt-check"><input type="checkbox" name="nocase" value="1" checked> Groß- und Kleinschreibung egal</label>'
        . '<button class="btn" type="submit">Begriff speichern</button></div></form>';
}
