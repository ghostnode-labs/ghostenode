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

/**
 * Links, Mail-Adressen, @Namen, #Hashtags – mit Umlauten und anderen Schriften. Ein @Name bleibt in seiner Schrift („@taroと“ endet vor と).
 * Links ohne http(s):// oder www. werden nicht erkannt (steht so in Hilfe und Datenschutz).
 */
const GT_KEEP_RE = '(?:https?://|www\.)[^\s<>"「」『』、。，）]*[^\s<>"「」『』、。，）.,;:!?\]\}\'()…]'
    . '|[\p{L}\p{M}\p{N}._+\-]+@[\p{L}\p{M}\p{N}\-]+(?:\.[\p{L}\p{M}\p{N}\-]+)+'
    . '|(?<![\p{L}\p{N}_])@(?:[\p{Latin}\p{Greek}\p{Cyrillic}\p{M}0-9_](?:[\p{Latin}\p{Greek}\p{Cyrillic}\p{M}0-9_.\-]*[\p{Latin}\p{Greek}\p{Cyrillic}\p{M}0-9_])?'
    . '|[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}ー\p{M}0-9_]+|[\p{L}\p{M}\p{N}_]+)(?:@[\p{L}\p{M}\p{N}\-]+(?:\.[\p{L}\p{M}\p{N}\-]+)+)?'
    . '|(?<![\p{L}\p{N}_&])#[\p{L}\p{M}\p{N}_ー]+';
/** vorhandene Zeichenfolgen, die wie ein Platzhalter aussehen */
const GT_TOKEN_RE = '[Vv][0-9]+[Zz]';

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
/**
 * Gemeinsame und eigene Liste. Die eigene Regel geht vor – außer sie legt nur Übersetzungen für andere Sprachen fest als $target,
 * dann gilt weiter die gemeinsame.
 */
function gt_words_for(int $uid, string $target = ''): array {
    $out = [];
    foreach (array_merge(gt_words_list(0), $uid > 0 ? gt_words_list($uid) : []) as $e) {
        $k = mb_strtolower($e['term']);
        if (isset($out[$k]) && $target !== '' && $e['trans'] && gt_word_target($e['trans'], $target) === null) continue;
        $out[$k] = $e;
    }
    return array_values($out);
}
/** feste Übersetzung für die Zielsprache (EN-GB findet auch EN-US) oder null */
function gt_word_target(array $trans, string $target): ?string {
    if (isset($trans[$target])) return $trans[$target];
    if (str_starts_with($target, 'EN-')) return $trans['EN-US'] ?? $trans['EN-GB'] ?? null;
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
    // Sperre je Liste: gleichzeitige Anfragen dürfen die Höchstzahl nicht überschreiten (zusätzlich eindeutiger Index je Begriff)
    $lock = @fopen(data_path('cache/gt_words_' . $owner . '.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new GtError('Die Wortliste ist gerade nicht beschreibbar – bitte noch einmal versuchen.');
    try {
    $old = null; $list = gt_words_list($owner);
    foreach ($list as $e) if (mb_strtolower($e['term']) === mb_strtolower($term)) { $old = $e; break; }
    $max = $owner === 0 ? GT_WORDS_COMMON : GT_WORDS_OWN;
    if (!$old && count($list) >= $max) throw new GtError('Die Liste ist voll (höchstens ' . $max . ' Begriffe).');
    $trans = $fixed ? array_merge($old['trans'] ?? [], [$lang => $to]) : [];
    $row = [$term, (string)json_encode((object)$trans, JSON_UNESCAPED_UNICODE), empty($in['nocase']) ? 0 : 1];
    if ($old) site_db()->prepare('UPDATE gt_words SET term = ?, trans = ?, nocase = ? WHERE id = ? AND user_id = ?')->execute(array_merge($row, [$old['id'], $owner]));
    else site_db()->prepare('INSERT INTO gt_words (term, trans, nocase, user_id, term_key) VALUES (?, ?, ?, ?, ?)')->execute(array_merge($row, [$owner, gt_word_key($term)]));
    return 'Begriff gespeichert.';
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
/** Prüfsumme des kleingeschriebenen Begriffs für den eindeutigen Index (unabhängig von der Sortierung der Datenbank) */
function gt_word_key(string $term): string { return hash('sha256', mb_strtolower($term)); }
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
    $ins = $db->prepare('INSERT INTO gt_words (user_id, term, term_key, trans, nocase) VALUES (0, ?, ?, ?, ?)');
    foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || $line[0] === '#') continue;
        [$term, $nocase, $pairs] = array_pad(explode("\t", $line), 3, '');
        $trans = [];
        foreach (array_filter(explode(';', $pairs)) as $p) { [$k, $v] = array_pad(explode('=', $p, 2), 2, ''); if ($v !== '') $trans[$k] = $v; }
        $ins->execute([$term, gt_word_key($term), (string)json_encode((object)$trans, JSON_UNESCAPED_UNICODE), (int)$nocase]);
    }
}

// ---------------------------------------------------------------- Schützen und wieder einsetzen

/**
 * Text zerlegen → ['plain' => [Text, …], 'items' => [['out' => Wort, 'keep' => bool], …], 'degraded' => bool] mit count(plain) = count(items) + 1.
 * 'keep' = Link/@Name/#Hashtag (oder ein vorhandenes „V0Z“), sonst ein Begriff der Wortliste. Nie ungeschützt: klappt die Wortliste nicht,
 * bleiben wenigstens Links und Namen geschützt ('degraded'); klappt auch das nicht, wird nichts gesendet (GtError).
 */
function gt_mask(string $text, array $words, string $target): array {
    $exact = []; $lower = []; $alts = [];
    usort($words, fn($a, $b) => mb_strlen($b['term']) <=> mb_strlen($a['term']) ?: strcmp($a['term'], $b['term']));
    $lc = mb_strtolower($text);
    foreach ($words as $e) {
        if (!str_contains($lc, mb_strtolower($e['term']))) continue;   // nur was vorkommt – sonst wird der Ausdruck für PCRE zu groß
        $out = null;
        if ($e['trans'] && ($out = gt_word_target($e['trans'], $target)) === null) continue;   // feste Übersetzung nur in anderen Sprachen: normal übersetzen
        if ($e['nocase']) $lower[mb_strtolower($e['term'])] = [$out]; else $exact[$e['term']] = [$out];
        $q = preg_quote($e['term'], '~');
        $alts[] = gt_word_edge(mb_substr($e['term'], 0, 1), true) . ($e['nocase'] ? '(?i:' . $q . ')' : $q) . gt_word_edge(mb_substr($e['term'], -1), false);
    }
    $keepRe = '(?<keep>' . GT_KEEP_RE . '|' . GT_TOKEN_RE . ')';
    $plain = []; $items = []; $pos = 0; $degraded = false;
    $ok = @preg_match_all('~' . $keepRe . ($alts ? '|(?:' . implode('|', $alts) . ')' : '') . '~u', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    if ($ok === false) {
        error_log('ghosttranslate: Wortliste nicht anwendbar'); $degraded = true;
        if (@preg_match_all('~' . $keepRe . '~u', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) throw new GtError('Dieser Text lässt sich nicht sicher übersetzen. Bitte kürze oder teile ihn.');
    }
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
    return ['plain' => $plain, 'items' => $items, 'degraded' => $degraded];
}

/**
 * Was gar nicht erst zum Übersetzer muss (gemessen mit den Modellen des eigenen Servers: Platzhalter allein oder hinter dem Satzende gehen
 * verloren): Zeilen nur aus geschützten Teilen; am Zeilenende Links/@/# bzw. alles Geschützte hinter einem Satzzeichen; am Zeilenanfang
 * Anrede mit @/# bzw. Geschütztes vor einem Satzzeichen oder Doppelpunkt. Wörter mitten im Satz bleiben (Satzbau).
 * → ['send' => Maske ohne diese Teile, 'lines' => [[davor, mitsenden?, danach], …]]
 */
function gt_frame(array $mask): array {
    $lines = [[]];   // je Zeile: Liste aus Text (string) und Platzhaltern (int = Nummer)
    foreach ($mask['plain'] as $i => $p) {
        foreach (explode("\n", $p) as $k => $part) { if ($k) $lines[] = []; if ($part !== '') $lines[count($lines) - 1][] = $part; }
        if (isset($mask['items'][$i])) $lines[count($lines) - 1][] = $i;
    }
    $plain = ['']; $items = []; $out = []; $sent = 0;
    $join = function (array $toks) use ($mask): string { $s = ''; foreach ($toks as $t) $s .= is_int($t) ? $mask['items'][$t]['out'] : $t; return $s; };
    foreach ($lines as $toks) {
        $has = (bool)array_filter($toks, 'is_int');
        $letters = (bool)array_filter($toks, fn($t) => is_string($t) && preg_match('/\p{L}/u', $t));
        if ($has && !$letters) { $out[] = [$join($toks), false, '']; continue; }
        $head = ''; $tail = '';
        if ($has) {
            // Anfang: alles bis zum ersten Buchstaben
            $a = 0; while ($a < count($toks) && (is_int($toks[$a]) || !preg_match('/\p{L}/u', $toks[$a]))) $a++;
            $first = is_string($toks[$a] ?? null) && preg_match('/^[^\p{L}\p{N}]+/u', $toks[$a], $mm) ? $mm[0] : '';
            $run = array_slice($toks, 0, $a); $runItems = array_filter($run, 'is_int');
            if ($runItems) {
                $hail = !array_filter($runItems, fn($i) => !$mask['items'][$i]['keep'] || !preg_match('/^[@#]/', $mask['items'][$i]['out']));
                if ($hail || preg_match('/[.!?:。！？：…]/u', $first)) {
                    $head = $join($run) . $first;
                    $toks = array_slice($toks, $a); $toks[0] = substr($toks[0], strlen($first));
                }
            }
            // Ende: alles nach dem letzten Buchstaben
            $b = count($toks) - 1; while ($b >= 0 && (is_int($toks[$b]) || !preg_match('/\p{L}/u', $toks[$b]))) $b--;
            $run = array_slice($toks, $b + 1); $runItems = array_filter($run, 'is_int');
            if ($runItems && $b >= 0) {
                $last = preg_match('/[^\p{L}\p{N}]*$/u', (string)$toks[$b], $mm) ? $mm[0] : '';
                $allKeep = !array_filter($runItems, fn($i) => !$mask['items'][$i]['keep'] || preg_match('/^' . GT_TOKEN_RE . '$/', $mask['items'][$i]['out']));
                $stop = (bool)preg_match('/[.!?。！？…]/u', $last);
                if ($allKeep || $stop) {
                    preg_match('/\s*$/u', (string)$toks[$b], $ws);
                    $cut = substr($toks[$b], 0, strlen($toks[$b]) - strlen($ws[0]));
                    $tail = $ws[0] . $join($run);
                    $toks = array_slice($toks, 0, $b + 1); $toks[$b] = $cut;
                }
            }
        }
        if ($sent++) $plain[count($plain) - 1] .= "\n";
        foreach ($toks as $t) {
            if (is_int($t)) { $items[] = $mask['items'][$t]; $plain[] = ''; }
            else $plain[count($plain) - 1] .= $t;
        }
        $out[] = [$head, true, $tail];
    }
    return ['send' => ['plain' => $plain, 'items' => $items], 'lines' => $out];
}
/** Übersetzung der gesendeten Zeilen wieder einfügen; null = Zeilenzahl passt nicht */
function gt_unframe(array $frame, string $res): ?string {
    $cores = explode("\n", $res);
    if (count($cores) !== count(array_filter(array_column($frame['lines'], 1)))) return null;
    $out = [];
    foreach ($frame['lines'] as [$head, $send, $tail]) $out[] = $head . ($send ? array_shift($cores) : '') . $tail;
    return implode("\n", $out);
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
    // klein zurückgegebene Platzhalter („v0z“) zählen: eigene „V0Z“ des Textes sind selbst maskiert, verwechseln ist nicht möglich
    $parts = preg_split($xml ? '~<x>\s*([0-9]+)\s*</x>~' : '~V([0-9]+)Z~i', $out, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return null;
    $seen = []; $res = '';
    foreach ($parts as $k => $p) {
        if ($k % 2) {
            $i = (int)$p;
            if (!isset($m['items'][$i]) || isset($seen[$i])) return null;
            $seen[$i] = true; $res .= $m['items'][$i]['out'];
        } else {
            if ($xml && strpbrk($p, '<>') !== false) return null;
            if (!$xml && preg_match('~V\s*[0-9]+\s*Z~i', $p)) return null;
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
