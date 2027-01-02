<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Teil von ghosttranslate_test.php (über _gt_weiche.php): Zustimmung und Tarif, Widerruf, Schutz bei großen Listen, Abrechnung, Frist. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$db->exec('DELETE FROM gt_words'); set_setting('ghosttranslate_cache', '0');
$R = $mk('Rev', ['ghosttranslate.use']);
$FX = 'own-frei-9999-bbbb-cccc-ddddeeeeffff:fx'; $PRO = 'own-pro-7777-bbbb-cccc-ddddeeeeffff';
$word = function (int $owner, string $term, array $in = []) { return gt_word_save($owner, $in + ['term' => $term, 'mode' => 'nie', 'nocase' => '1']); };
$dl = function () use (&$NET) { return array_values(array_filter($NET['log'], fn($l) => str_contains($l[0], 'deepl'))); };
$sent = function () use (&$NET) { return implode("\n", array_column($NET['log'], 2)); };
$hook = $GLOBALS['__tr_http'];

// ---- M1: Zustimmung je Tarif
$reset(); tr_key_save($R, 'deepl', $FX);
$go($R, ['text' => 'Hallo']);
t($who() === ['L'] && !gt_consent($R), 'kostenloser eigener Schlüssel ohne Zustimmung: nie DeepL');
gt_consent_save($R, true);
t(gt_auto_deepl($R) === 'own' && str_ends_with((string)tr_pref_get($R, 'gt_auto_deepl'), ' fx'), 'Zustimmung zum kostenlosen Tarif wird so vermerkt');
tr_key_save($R, 'deepl', $PRO);
t(gt_auto_deepl($R) === '', 'anderer Tarif als bei der Zustimmung: neu fragen');
gt_consent_save($R, true);
t(gt_auto_deepl($R) === 'own' && !str_ends_with((string)tr_pref_get($R, 'gt_auto_deepl'), 'fx'), 'Zustimmung ohne fx');
tr_key_save($R, 'deepl', $FX); $reset(); $go($R, ['text' => 'Hallo']);
t(gt_auto_deepl($R) === '' && $who() === ['L'], 'später kostenlosen Schlüssel eingetragen: ohne neue Frage nicht dorthin');
tr_key_save($R, 'deepl', '');

// ---- M2: ohne Angabe = auto, Widerruf hält auch ohne eigenen Server
gt_consent_save($R, false); $reset(); $GLOBALS['__gt_env'] = ['GN_DEEPL_KEY' => $DK];
foreach (['', null, 'auto'] as $w) {
    $m = err(fn() => gt_translate($u($R), ['text' => 'Hallo', 'target' => 'EN-US', 'zweck' => 'normal'] + ($w === null ? [] : ['provider' => $w])));
    t($m !== '' && !$NET['log'], 'widerrufen, kein eigener Server, Anbieter ' . var_export($w, true) . ': kein DeepL');
}

// ---- S1: Widerruf während der Anfrage
gt_consent_save($R, true); $reset();
$GLOBALS['__tr_http'] = function (string $url, array $h, string $body) use ($R, &$NET): array {
    $NET['log'][] = [$url, $h, $body];
    if (str_contains($url, '127.0.0.1')) { gt_consent_save($R, false); return [500, '{}']; }
    return [200, '{"translations":[{"text":"DL"}]}'];
};
$m = err(fn() => $go($R, ['text' => 'Hallo', 'zweck' => 'lesen']));
t($m !== '' && !$dl() && count($NET['log']) === 1, 'Widerruf während der Anfrage: kein DeepL mehr');
$GLOBALS['__tr_http'] = $hook;

// ---- S7: zweite privat-Sicherung
$reset(); $GLOBALS['__gt_plan'] = ['deepl'];
$m = err(fn() => $tr($R, ['text' => 'geheim', 'zweck' => 'privat', 'provider' => 'auto']));
unset($GLOBALS['__gt_plan']);
t(str_contains($m, 'nie benutzt') && !$NET['log'] && $day($R) === 0, 'zweite Sicherung: selbst eine falsche Weiche schickt nie Privates an DeepL');

// ---- M3: volle Listen schützen weiter
$ins = $db->prepare('INSERT INTO gt_words (user_id, term, term_key, trans, nocase) VALUES (?, ?, ?, ?, 1)');
$fill = function (int $owner, int $count, callable $term) use ($ins) { for ($i = 0; $i < $count; $i++) { $w = $term($i); $ins->execute([$owner, $w, gt_word_key($w), '{}']); } };
$fill(0, 500, fn($i) => 'gemeinbegriff' . str_pad((string)$i, 4, '0', STR_PAD_LEFT));
$fill($R, 200, fn($i) => str_repeat('長', 70) . $i . '語');
$reset(); $src = 'gemeinbegriff0007 siehe https://geheim.example/t von max@example.org';
$r = $tr($R, ['text' => $src, 'provider' => 'deepl']);
t(!str_contains($sent(), 'geheim.example') && !str_contains($sent(), 'max@example') && !str_contains($sent(), 'gemeinbegriff0007') && str_contains($r['text'], 'https://geheim.example/t') && $r['note'] === '', 'volle Listen (700): Begriff, Link und Mail geschützt');
$huge = []; for ($i = 0; $i < 900; $i++) $huge[] = ['term' => str_repeat('q', 60) . $i, 'trans' => [], 'nocase' => true];
$allText = implode(' ', array_column($huge, 'term')) . ' https://geheim.example/x';
$m = gt_mask($allText, $huge, 'EN-US');
t($m['degraded'] ? in_array('https://geheim.example/x', array_column($m['items'], 'out'), true) : count($m['items']) === 901, 'zu großer Ausdruck: Links bleiben in jedem Fall geschützt (' . ($m['degraded'] ? 'Rückfall' : 'passt') . ')');
$db->exec('DELETE FROM gt_words');

// ---- S2, S3, K5
$keep = fn(string $s) => array_column(gt_mask($s, [], 'EN-US')['items'], 'out');
t($keep('@Jörg und @ルナ, max@müller.de, @taroと遊ぶ') === ['@Jörg', '@ルナ', 'max@müller.de', '@taro'], '@Namen und Mail mit Umlauten und anderen Schriften');
t($keep('V٣Z') === [], 'arabische Ziffern sind kein Platzhalter');
$word(0, 'Welt'); $reset(); $tr($R, ['text' => "die\x0B Welt\x01 ist\tgroß", 'provider' => 'deepl']);
$b = json_decode($NET['log'][0][2], true);
t(!preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $b['text'][0]) && str_contains($b['text'][0], "\t") && str_contains($b['text'][0], '<x>0</x>'), 'Steuerzeichen entfernt (XML bleibt gültig), Tabulator bleibt');

// ---- S6: eigene Regel ohne passende Zielsprache hebt die gemeinsame nicht auf
$db->exec('DELETE FROM gt_words'); $word(0, 'GhostNode');
$word($R, 'GhostNode', ['mode' => 'fest', 'lang' => 'JA', 'translation' => 'ゴースト']);
t(array_column(gt_mask('GhostNode', gt_words_for($R, 'EN-US'), 'EN-US')['items'], 'out') === ['GhostNode'] && array_column(gt_mask('GhostNode', gt_words_for($R, 'JA'), 'JA')['items'], 'out') === ['ゴースト'], 'eigene JA-Regel: bei EN gilt die gemeinsame weiter');

// ---- Messung mit den echten Modellen: klein zurück, Anfang/Ende, Zeilen nur aus Geschütztem
$db->exec('DELETE FROM gt_words'); foreach (['Loona', 'Fursuit', 'Wolfi'] as $w) $word(0, $w);
$reset(); $NET['mangle'] = fn(string $s) => strtolower($s) === $s ? $s : preg_replace_callback('/V\d+Z/', fn($m) => strtolower($m[0]), $s);
$r = $tr($R, ['text' => 'Komm mit Loona mit', 'provider' => 'libre']);
t($r['text'] === 'Komm mit Loona mit' && count($NET['log']) === 1 && $r['note'] === '', 'klein zurückgegebener Platzhalter wird angenommen');
$reset(); $r = $tr($R, ['text' => 'Komm mit v3z und Loona', 'provider' => 'libre']);
t(str_contains($r['text'], 'v3z') && !str_contains($sent(), 'v3z'), 'eigenes „v3z“ im Text bleibt unangetastet');
$lt = function (string $src) use ($reset, $tr, $R, &$NET) { $reset(); $r = $tr($R, ['text' => $src, 'provider' => 'libre']); return [$r['text'], $NET['log'] ? json_decode($NET['log'][0][2], true)['q'] : null]; };
foreach ([['Neu ist da. Loona Fursuit', 'Neu ist da.', 'LT(Neu ist da.) Loona Fursuit'],
          ['Schau mal https://example.org/a #fun', 'Schau mal', 'LT(Schau mal) https://example.org/a #fun'],
          ['@max @ida kommt ihr?', 'kommt ihr?', '@max @ida LT(kommt ihr?)'],
          ["Hallo\nLoona Fursuit Wolfi\nbis dann", "Hallo\nbis dann", "LT(Hallo\nLoona Fursuit Wolfi\nbis dann)"],
          ['Wolfi: bist du da', 'bist du da', 'Wolfi: LT(bist du da)']] as [$src, $q, $want]) {
    [$out, $got] = $lt($src);
    t($got === $q && $out === $want, 'außen angefügt: ' . json_encode($src, JSON_UNESCAPED_UNICODE) . ' → ' . json_encode([$got, $out], JSON_UNESCAPED_UNICODE));
}
[$out, $got] = $lt('Loona ist heute da');
t($got === 'V0Z ist heute da' && $out === 'LT(Loona ist heute da)', 'Wort am Satzanfang bleibt im Satz');
$mangleRest = fn(string $s) => preg_match('/V\d+Z/', $s) ? $s . ' V 7 Z' : 'ohne(' . $s . ')';
$reset(); $NET['mangle'] = $mangleRest; $r = $tr($R, ['text' => 'Komm mit Loona mit', 'provider' => 'libre']);
t($r['text'] === 'ohne(Komm mit Loona mit)' && count($NET['log']) === 2, 'zusätzlicher Platzhalterrest: nie anzeigen');

// ---- M4: zweiter Anlauf kostet Monat, Tag nur einmal
$db->exec('DELETE FROM gt_words'); $word(0, 'Welt');
$strip = fn(string $s) => preg_replace('~<x>\d+</x>~', '', $s);
$text = 'Die Welt ist groß ' . str_repeat('und schön ', 20); $len = mb_strlen($text);
$reset(); set_setting('ghosttranslate_month', (string)$len); $NET['mangle'] = $strip;
$m = err(fn() => $tr($R, ['text' => $text, 'provider' => 'deepl']));
t(str_contains($m, 'Kontingent') && count($NET['log']) === 1 && $mon() === $len && $day($R) === $len, 'Monatsgrenze erlaubt keinen zweiten Anlauf: ein Aufruf, echte Zeichen gebucht');
gt_consent_save($R, true); tr_key_save($R, 'deepl', ''); $reset(); $NET['mangle'] = fn(string $s) => str_contains($s, '<x>') ? $strip($s) : $s;
$r = $go($R, ['text' => $text]);
t($r['provider'] === 'libre' && str_contains($r['note'], 'Kontingent') && count($dl()) === 1 && $mon() === $len && $day($R) === $len, 'auto: dann der eigene Server');
set_setting('ghosttranslate_month', '400000');
$lines = str_repeat("Zeile mit Welt und @max dabei\n", 40) . 'Ende'; $len = mb_strlen($lines);
$reset(); $NET['mangle'] = $strip;
$m = err(fn() => $tr($R, ['text' => $lines, 'provider' => 'deepl']));
t($m !== '' && count($NET['log']) === 1 && $mon() === $len, 'mehr als ' . GT_SEGMENTS . ' Stücke: DeepL bekommt keinen zweiten Anlauf');
$reset(); $NET['mangle'] = fn(string $s) => str_contains($s, 'V0Z') ? 'kaputt' : 'ganz(' . $s . ')';
$r = $tr($R, ['text' => $lines, 'provider' => 'libre']);
t($r['text'] === "ganz($lines)" && count($NET['log']) === 2, 'mehr Stücke beim eigenen Server: ein Aufruf mit dem ganzen Text');
$few = "Welt: https://example.org/x bitte\nund die Welt auch"; [, , $chars] = gt_pieces($few);
$reset(); $NET['mangle'] = fn(string $s) => str_contains($s, '<x>') ? $strip($s) : $s;
$tr($R, ['text' => $few, 'provider' => 'deepl']);
t($mon() === mb_strlen($few) + $chars && $day($R) === mb_strlen($few), 'Monat = wirklich gesendete Zeichen, Tag der Person einmal');

// ---- M4: Gesamtfrist
$reset(); $GLOBALS['__gt_clock'] = 1000.0; $timeouts = [];
$GLOBALS['__tr_http'] = function (string $url, array $h, string $body, array $curl) use (&$NET, &$timeouts): array {
    $NET['log'][] = [$url, $h, $body]; $timeouts[] = $curl[CURLOPT_TIMEOUT]; $GLOBALS['__gt_clock'] += 70;
    return [500, '{}'];
};
$m = err(fn() => $go($R, ['text' => 'Hallo', 'zweck' => 'lesen']));
t($timeouts === [100, 15] && $m !== '', 'Zeitgrenze je Aufruf aus dem Rest der Anfrage (' . implode(',', $timeouts) . ')');
$reset(); $timeouts = []; $GLOBALS['__gt_clock'] = 1000.0;
$GLOBALS['__tr_http'] = function (string $url, array $h, string $body, array $curl) use (&$NET, &$timeouts): array {
    $NET['log'][] = [$url, $h, $body]; $timeouts[] = $curl[CURLOPT_TIMEOUT]; $GLOBALS['__gt_clock'] += count($NET['log']) === 1 ? 106 : 1;
    return [500, '{}'];
};
err(fn() => $go($R, ['text' => 'Hallo', 'zweck' => 'lesen']));
t(count($NET['log']) === 1, 'zu wenig Zeit übrig: kein weiterer Anbieter');
$reset(); $GLOBALS['__gt_clock'] = 1000.0;
$GLOBALS['__tr_http'] = function (string $url, array $h, string $body) use (&$NET): array {
    $NET['log'][] = [$url, $h, $body]; $GLOBALS['__gt_clock'] += 108;
    return [200, '{"translatedText":"ohne Platzhalter"}'];
};
$m = err(fn() => $tr($R, ['text' => 'Die Welt ist groß', 'provider' => 'libre']));
t($m !== '' && count($NET['log']) === 1, 'zu wenig Zeit übrig: kein zweiter Anlauf');
unset($GLOBALS['__gt_clock']); $GLOBALS['__tr_http'] = $hook;

// ---- K2, K4, K9, K1
$db->exec('DELETE FROM gt_words'); $word(0, 'Loona'); set_setting('ghosttranslate_day', '0'); $reset();
$r = $tr($R, ['text' => 'Loona @max https://example.org', 'provider' => 'deepl']);
t($r['provider'] === 'none' && str_starts_with(gt_by_text('none'), 'Nichts zu übersetzen') && !$NET['log'], 'nur Links und Begriffe: kein „mit DeepL“, auch bei leerem Kontingent');
set_setting('ghosttranslate_day', '100000');
set_setting('ghosttranslate_cache', '1'); $db->exec('DELETE FROM gt_cache'); $reset();
$tr($R, ['text' => 'Loona mag Wolfi sehr', 'provider' => 'libre']);
$db->exec('DELETE FROM gt_words'); $word(0, 'Wolfi', ['mode' => 'fest', 'lang' => 'EN-US', 'translation' => 'Loona']);
t(!$tr($R, ['text' => 'Loona mag Wolfi sehr', 'provider' => 'libre'])['cached'], 'gleiche Ersatzwörter an anderer Stelle: neuer Eintrag');
set_setting('ghosttranslate_cache', '0'); $db->exec('DELETE FROM gt_cache');
$reset(); set_setting('ghosttranslate_month', '0'); $NET['down'] = true;
$m = err(fn() => $go($R, ['text' => 'Hallo']));
t(str_contains($m, 'Monatskontingent') && str_contains($m, 'nicht geklappt'), 'beide Gründe werden genannt');
set_setting('ghosttranslate_month', '400000'); $reset();
$db->exec('DELETE FROM gt_words');
$dup = err(fn() => $ins->execute([$R, 'A', gt_word_key('a'), '{}'])) . err(fn() => $ins->execute([$R, 'a', gt_word_key('a'), '{}']));
t($dup !== '', 'eindeutiger Index: keine doppelten Begriffe');
$db->exec('DELETE FROM gt_words'); $fill($R, GT_WORDS_OWN - 3, fn($i) => 'voll' . $i . 'x');
$start = (string)(microtime(true) + 1.0);
$cmd = db_is_mysql() ? [PHP_BINARY, $root . '/tools/ci/my.php', $root . '/tools/tests/ghosttranslate_test.php', 'words', $tmp, $start, (string)$R] : [PHP_BINARY, $root . '/tools/tests/ghosttranslate_test.php', 'words', $tmp, $start, (string)$R];
$procs = []; for ($i = 0; $i < 4; $i++) { $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); $procs[] = [$p, $pipes]; }
foreach ($procs as [$p, $pipes]) { stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($p); }
t(count(gt_words_list($R)) === GT_WORDS_OWN, 'gleichzeitiges Speichern: Höchstzahl hält (' . count(gt_words_list($R)) . ')');
$db->exec('DELETE FROM gt_words'); gt_consent_save($R, false);
