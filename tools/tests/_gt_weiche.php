<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Teil von ghosttranslate_test.php: Weiche je Zweck, privat nie DeepL, Zustimmung, Ausweichen ohne doppeltes Abbuchen, Wortliste. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$P = $mk('Wei', ['ghosttranslate.use']);   // ohne eigenen Schlüssel
$Q = $mk('Wow', ['ghosttranslate.use']);   // mit eigenem Schlüssel
tr_key_save($Q, 'deepl', 'own-pro-9999-bbbb-cccc-ddddeeeeffff');
set_setting('ghosttranslate_on', '1'); set_setting('ghosttranslate_deepl', '1'); set_setting('ghosttranslate_cache', '0');
set_setting('ghosttranslate_day', '100000'); set_setting('ghosttranslate_month', '400000');
$GLOBALS['__gt_env'] = $envBoth;
$reset = function () use (&$NET, $db, $envBoth) { $db->exec('DELETE FROM gt_usage'); $NET['log'] = []; $NET['code'] = 200; $NET['down'] = $NET['timeout'] = false; $NET['only'] = ''; $NET['mangle'] = null; $NET['raw'] = null; $GLOBALS['__gt_env'] = $envBoth; };
$who = function () use (&$NET) { return array_map(fn($l) => str_contains($l[0], '127.0.0.1') ? 'L' : (in_array('Authorization: DeepL-Auth-Key own-pro-9999-bbbb-cccc-ddddeeeeffff', $l[1], true) ? 'O' : 'D'), $NET['log']); };
$go = function (int $id, array $in) use ($tr): array { return $tr($id, $in + ['provider' => 'auto', 'zweck' => 'normal']); };
$day = fn(int $id) => gt_used('u' . $id, gt_period('day'));
$mon = fn() => gt_used('all', gt_period('month'));
$dl = function () use (&$NET) { return count(array_filter($NET['log'], fn($l) => str_contains($l[0], 'deepl'))); };
$lang = str_repeat('Das ist ein langer Satz. ', 20);   // 500 Zeichen

// ---- Zustimmung
$reset();
t(gt_auto_deepl($P) === '' && gt_auto_deepl($Q) === '', 'ohne Zustimmung nie DeepL, auch nicht mit eigenem Schlüssel');
$reset(); $go($Q, ['text' => 'Hallo']);
t($who() === ['L'], 'eigener Schlüssel ohne Zustimmung: auto bleibt auf dem eigenen Server');
gt_consent_save($Q, true);
t(gt_auto_deepl($Q) === 'own', 'mit Zustimmung der eigene Schlüssel');
$reset(); $go($P, ['text' => 'Hallo']);
t($who() === ['L'], 'auto ohne Zustimmung: eigener Server, auch bei „normal“');
gt_consent_save($P, true);
t(gt_auto_deepl($P) === 'deepl' && preg_match('/^1 \d{4}-\d\d-\d\d$/', (string)tr_pref_get($P, 'gt_auto_deepl')), 'Zustimmung mit Datum gespeichert');
set_setting('ghosttranslate_deepl', '0');
t(gt_auto_deepl($P) === '', 'zentrales DeepL aus: Zustimmung allein genügt nicht');
set_setting('ghosttranslate_deepl', '1');
gt_consent_save($Q, false);
$reset(); $go($Q, ['text' => 'Hallo']);
t(gt_auto_deepl($Q) === '' && $who() === ['L'], 'widerrufen: auto nimmt auch den eigenen Schlüssel nicht');
gt_consent_save($Q, true);

// ---- Weiche je Zweck
$case = function (int $id, array $in) use ($reset, $go, $who): string { $reset(); $go($id, $in); return implode('', $who()); };
t($case($P, ['text' => 'Hallo', 'zweck' => 'lesen']) === 'L', 'lesen, kurz: eigener Server');
t($case($P, ['text' => $lang, 'zweck' => 'lesen']) === 'D' && $case($P, ['text' => mb_substr($lang, 0, GT_LONG - 1), 'zweck' => 'lesen']) === 'L', 'lesen, ab ' . GT_LONG . ' Zeichen: DeepL');
t($case($P, ['text' => 'Hallo', 'zweck' => 'lesen', 'target' => 'JA']) === 'D' && $case($P, ['text' => 'Hallo', 'zweck' => 'lesen', 'source' => 'JA']) === 'D'
  && $case($P, ['text' => 'こんにちは', 'zweck' => 'lesen']) === 'D', 'lesen, Japanisch als Ziel, Quelle oder am Text erkannt: DeepL');
$reset(); $GLOBALS['__gt_env'] = $envBoth + ['GN_LIBRETRANSLATE_LANGS' => 'de en']; $go($P, ['text' => 'Hallo', 'zweck' => 'lesen', 'target' => 'FR']);
t($who() === ['D'], 'lesen, Sprache fehlt auf dem eigenen Server: DeepL');
t($case($P, ['text' => 'Hallo', 'zweck' => 'normal']) === 'D' && $case($P, ['text' => 'Hallo', 'zweck' => 'veroeffentlichen']) === 'D', 'normal und veröffentlichen: DeepL zuerst');
t($case($Q, ['text' => 'Hallo']) === 'O' && $mon() === 0 && $day($Q) === 0, 'eigener Schlüssel vor dem zentralen, ohne Kontingent');
t($case($P, ['text' => $lang, 'zweck' => 'lesen']) === 'D' && $mon() === mb_strlen($lang) && $day($P) === mb_strlen($lang), 'zentrales DeepL: Tag und Monat einmal');

// ---- privat: nie DeepL
foreach (['privat', '', 'quatsch', null, 'PRIVAT'] as $z) {
    $reset();
    $r = $tr($P, ['text' => $lang, 'target' => 'JA', 'provider' => 'auto', 'zweck' => $z]);
    t($who() === ['L'] && $r['better'] === '', 'privat/unbekannt (' . var_export($z, true) . '): eigener Server, kein „Besser übersetzen“');
}
$reset(); $r = gt_translate($u($Q), ['text' => 'ohne Zweck', 'target' => 'DE']);
t($who() === ['L'], 'Zweck fehlt ganz: privat');
foreach (['deepl', 'own'] as $w) foreach (['privat', null] as $z) {
    $reset();
    $m = err(fn() => $tr($Q, ['text' => 'geheim', 'provider' => $w, 'zweck' => $z]));
    t(str_contains($m, 'nie benutzt') && !$NET['log'] && $day($Q) === 0, 'privat, ausdrücklich ' . $w . ': Absage ohne Aufruf');
}
foreach (['down', '500', '400', '456', 'timeout', 'reset', 'raw', 'leer'] as $f) {
    foreach (['auto', 'libre', ''] as $w) {
        $reset();
        if ($f === 'down') $NET['down'] = true; elseif (ctype_digit($f)) $NET['code'] = (int)$f; elseif ($f === 'raw') $NET['raw'] = 'kaputt';
        elseif ($f === 'leer') $NET['raw'] = '{"translatedText":""}'; else $NET['timeout'] = $f === 'reset' ? 'reset' : true;
        $m = err(fn() => $tr($Q, ['text' => 'geheim ' . $lang, 'provider' => $w, 'zweck' => 'privat', 'target' => 'JA']));
        t($m !== '' && $dl() === 0, 'privat, eigener Server gestört (' . $f . ', ' . ($w ?: 'Vorauswahl') . '): Fehler, nie DeepL');
    }
}
$reset(); $GLOBALS['__gt_env'] = ['GN_DEEPL_KEY' => $DK];
$m = err(fn() => $tr($Q, ['text' => 'geheim', 'provider' => 'auto', 'zweck' => 'privat']));
$m2 = err(fn() => $tr($Q, ['text' => 'geheim', 'provider' => '', 'zweck' => 'privat']));
t(str_contains($m, 'nicht eingerichtet') && str_contains($m2, 'nicht eingerichtet') && !$NET['log'], 'privat ohne eigenen Server: klare Absage, kein DeepL');
$reset(); $GLOBALS['__gt_env'] = $envBoth + ['GN_LIBRETRANSLATE_LANGS' => 'de en']; $NET['code'] = 400;
t(err(fn() => $tr($Q, ['text' => 'geheim', 'target' => 'FR', 'zweck' => 'privat', 'provider' => 'auto'])) !== '' && $dl() === 0, 'privat, Sprache fehlt: Fehler statt DeepL');

// ---- Ausweichen ohne doppeltes Abbuchen
$text = 'Ein Satz zum Ausweichen';
$len = mb_strlen($text);
foreach ([['code' => 456, 'mon' => 0, 'note' => 'Kontingent'], ['code' => 429, 'mon' => 0, 'note' => 'nicht geklappt'], ['down' => true, 'mon' => 0, 'note' => 'nicht geklappt'],
          ['code' => 500, 'mon' => $len, 'note' => 'nicht geklappt'], ['timeout' => true, 'mon' => $len, 'note' => 'nicht geklappt']] as $f) {
    $reset(); $NET['only'] = 'deepl';
    foreach (['code', 'down', 'timeout'] as $k) if (isset($f[$k])) $NET[$k] = $f[$k];
    $r = $go($P, ['text' => $text]);
    t($r['provider'] === 'libre' && str_contains($r['note'], $f['note']) && str_ends_with($r['note'], 'auf dem GhostNode-Server.') && $who() === ['D', 'L'] && $day($P) === $len && $mon() === $f['mon'],
      'DeepL scheitert (' . json_encode(array_diff_key($f, ['mon' => 1, 'note' => 1])) . '): eigener Server, Tag einmal, Monat ' . $f['mon']);
}
$reset(); set_setting('ghosttranslate_month', '5');
$r = $go($P, ['text' => $text]);
t($r['provider'] === 'libre' && str_contains($r['note'], 'Kontingent') && $who() === ['L'] && $day($P) === $len && $mon() === 0, 'Monatsgrenze erreicht: eigener Server, kein DeepL-Aufruf');
set_setting('ghosttranslate_month', '400000');
$reset(); $NET['only'] = 'libre'; $NET['down'] = true;
$r = $go($P, ['text' => $text, 'zweck' => 'lesen']);
t($r['provider'] === 'deepl' && str_contains($r['note'], 'mit DeepL') && $who() === ['L', 'D'] && $day($P) === $len && $mon() === $len, 'eigener Server weg: DeepL mit Zustimmung, Tag einmal');
$reset(); $NET['only'] = 'libre'; $NET['timeout'] = true;
$go($P, ['text' => $text, 'zweck' => 'lesen']);
t($day($P) === $len && $mon() === $len, 'eigener Server Zeitüberschreitung (bleibt gebucht): beim Ausweichen nicht noch einmal');
gt_consent_save($P, false); $reset(); $NET['only'] = 'libre'; $NET['down'] = true;
t(err(fn() => $go($P, ['text' => $text, 'zweck' => 'lesen'])) !== '' && $dl() === 0 && $day($P) === 0, 'eigener Server weg, keine Zustimmung: Fehler, kein DeepL, nichts gebucht');
gt_consent_save($P, true);
$reset(); $NET['down'] = true;
t(err(fn() => $go($P, ['text' => $text])) !== '' && $day($P) === 0 && $mon() === 0 && count($NET['log']) === 2, 'beide nicht erreichbar: nichts gebucht');
$reset(); $NET['only'] = 'deepl'; $NET['code'] = 456;
$r = $go($Q, ['text' => $text]);
t($r['provider'] === 'libre' && $who() === ['O', 'L'] && $day($Q) === $len && $mon() === 0, 'eigener Schlüssel leer: eigener Server, dort normal gezählt');
$reset(); $NET['only'] = 'deepl'; $NET['code'] = 456;
t(err(fn() => $tr($P, ['text' => $text, 'provider' => 'deepl'])) !== '' && $who() === ['D'], 'ausdrücklich deepl: kein Ausweichen (wie bisher)');

// ---- „Besser übersetzen“
$reset();
t($go($P, ['text' => 'Hallo', 'zweck' => 'lesen'])['better'] === 'deepl' && $go($Q, ['text' => 'Hallo', 'zweck' => 'lesen'])['better'] === 'own'
  && $go($P, ['text' => 'Hallo'])['better'] === '', '„Besser übersetzen“ nur nach dem eigenen Server');
$req = gt_request($u($P), ['text' => 'Hallo', 'target' => 'DE', 'zweck' => 'lesen', 'provider' => 'auto']);
$bad = gt_request(null, ['text' => 'Hallo']);
t($req['by'] === 'Übersetzt auf dem GhostNode-Server' && isset($req['quota']['day_left']) && isset($bad['error']) && !isset($bad['quota']), 'gt_request für andere Seiten: Herkunft, Kontingent, Fehler ohne Ausnahme');

// ---- Wortliste
$db->exec('DELETE FROM gt_usage');
$seed = array_column(gt_words_list(0), null, 'term');
t(isset($seed['GhostNode'], $seed['VRChat'], $seed['Fursona'], $seed['Instanz']) && $seed['Instanz']['trans']['EN-US'] === 'instance' && !array_intersect(['GhostX', 'GhostStrip', 'Ghost18Profil'], array_keys($seed)), 'Startliste eingelesen, ohne 18+ und Grauzone');
$db->exec('DELETE FROM gt_words');
gt_word_save(0, ['term' => 'Ghost Node', 'mode' => 'nie', 'nocase' => '1']);
gt_word_save(0, ['term' => 'Welt', 'mode' => 'fest', 'lang' => 'EN-US', 'translation' => 'World<&>', 'nocase' => '1']);
gt_word_save(0, ['term' => 'OSC', 'mode' => 'nie']);
gt_word_save(0, ['term' => 'アバター', 'mode' => 'fest', 'lang' => 'EN-US', 'translation' => 'avatar', 'nocase' => '1']);
$mask = fn(string $s, string $to = 'EN-US', int $uid = 0) => gt_mask($s, gt_words_for($uid, $to), $to);
$outs = fn(string $s, string $to = 'EN-US', int $uid = 0) => array_column($mask($s, $to, $uid)['items'], 'out');
t($outs('ghost node, Welt und Weltraum, Umwelt; osc OSC') === ['ghost node', 'World<&>', 'OSC'], 'nur ganze Wörter, Groß/klein je Eintrag, feste Übersetzung');
t($outs('Welt', 'EN-GB') === ['World<&>'] && $outs('Welt', 'FR') === [], 'feste Übersetzung nur für ihre Sprache (EN-GB wie EN-US)');
t($outs('私のアバターです') === ['avatar'] && $outs('アバターワールド') === [] && $outs('OSCで遊ぶ') === ['OSC'], 'Japanisch: ohne Wortgrenzen, aber nicht mitten im Katakana-Wort');
t($outs('siehe https://example.org/a?b=1&c=2. (www.x.de) an @max.bsky.social #Fur_Con2, mail a@b.de V3Z!') === ['https://example.org/a?b=1&c=2', 'www.x.de', '@max.bsky.social', '#Fur_Con2', 'a@b.de', 'V3Z'], 'Links, @Namen, #Hashtags, Mail und vorhandene Platzhalter geschützt');
gt_word_save($P, ['term' => 'welt', 'mode' => 'fest', 'lang' => 'EN-US', 'translation' => 'planet', 'nocase' => '1']);
t($outs('Welt', 'EN-US', $P) === ['planet'] && $outs('Welt', 'EN-US', $Q) === ['World<&>'], 'eigene Liste geht vor, fremde eigene wirkt nie');
$db->exec('DELETE FROM gt_words WHERE user_id > 0');

$src = "Ghost Node <b>\"Welt\"</b> & 😀\n\n@max schau https://example.org/x?a=1&b=2 #fun";
foreach (['libre', 'deepl'] as $p) {
    $reset();
    $r = $tr($P, ['text' => $src, 'provider' => $p]);
    $b = json_decode($NET['log'][0][2], true);
    $sent = $p === 'libre' ? $b['q'] : $b['text'][0];
    t(!preg_match('~example\.org|@max|#fun|Ghost Node|Welt~', $sent) && substr_count($sent, "\n") === 2
      && ($p === 'libre' ? $b['format'] === 'text' && str_starts_with($sent, 'V0Z <b>"V1Z"</b> & 😀') : $b['tag_handling'] === 'xml' && $b['ignore_tags'] === ['x'] && str_starts_with($sent, '<x>0</x> &lt;b&gt;"<x>1</x>"&lt;/b&gt; &amp; 😀')),
      $p . ': Begriffe und Links als Platzhalter, übriger Text korrekt escaped');
    t($r['text'] === ($p === 'libre' ? 'LT(' : 'DL(') . "Ghost Node <b>\"World<&>\"</b> & 😀\n\n@max schau) https://example.org/x?a=1&b=2 #fun" && count($NET['log']) === 1, $p . ': alles exakt wieder eingesetzt');
}
$reset(); $r = $tr($P, ['text' => 'https://example.org @a #b', 'provider' => 'deepl']);
t($r['text'] === 'https://example.org @a #b' && !$NET['log'] && $day($P) === 0 && $mon() === 0, 'nur Links: kein Aufruf, nichts gebucht');

// ---- beschädigte Platzhalter: ein zweiter Anlauf, keine Reste, einmal gebucht
$strip = fn(string $s) => preg_replace('~<x>\d+</x>|V\d+Z~i', '', $s);
$mangles = ['fehlt' => $strip, 'doppelt' => fn($s) => preg_replace('~(<x>0</x>|V0Z)~', '$1 $1', $s), 'zerhackt' => fn($s) => preg_replace(['~<x>(\d+)</x>~', '~V(\d+)Z~'], ['<x>$1', 'V $1 Z'], $s),
            'fremd' => fn($s) => $s . (str_contains($s, '<x>') ? '<x>9</x>' : ' V9Z'), 'zeile' => fn($s) => str_replace("\n", ' ', $s)];
foreach (['libre', 'deepl'] as $p) foreach ($mangles as $name => $fn) {
    $reset(); $src = "Die Welt\nist groß";
    $NET['mangle'] = fn(string $s) => preg_match('~<x>|V\d+Z~', $s) ? $fn($s) : 'ohne(' . $s . ')';
    $r = $tr($P, ['text' => $src, 'provider' => $p]);
    t($r['text'] === "ohne($src)" && count($NET['log']) === 2 && str_contains($r['note'], 'Wortliste') && $day($P) === mb_strlen($src) && $mon() === ($p === 'deepl' ? 2 * mb_strlen($src) : 0),
      $p . ', Platzhalter ' . $name . ': einmal ohne Wortliste, keine Reste, einmal gebucht');
}
foreach (['libre', 'deepl'] as $p) {
    $reset(); $src = "Welt: https://example.org/x bitte\nund @max auch";
    $NET['mangle'] = fn(string $s) => preg_match('~<x>|V\d+Z~', $s) ? $strip($s) : 'T(' . $s . ')';
    $r = $tr($P, ['text' => $src, 'provider' => $p]);
    t($r['text'] === "T(Welt:) https://example.org/x T(bitte)\nT(und) @max T(auch)" && $day($P) === mb_strlen($src), $p . ': mit Links stückweise, Links und Zeilen exakt');
}
// Widerruf mitten im stückweisen zweiten Anlauf: kein weiteres Stück an DeepL
gt_consent_save($P, true); $reset(); $calls = 0;
$NET['mangle'] = function (string $s) use (&$calls, $strip, $P) { if (preg_match('~<x>|V\d+Z~', $s)) return $strip($s); if (++$calls === 2) gt_consent_save($P, false); return 'T(' . $s . ')'; };
$r = $go($P, ['text' => implode("\n", array_map(fn($i) => "Zeile $i für @max$i bitte", range(1, 8)))]);
t($dl() === 3 && $r['provider'] === 'libre' && str_contains($r['text'], '@max8'), 'Widerruf zwischen zwei Stücken: DeepL bekommt nichts mehr, der eigene Server macht fertig (' . $dl() . ')');
$n3 = $mon(); t($n3 > 0 && $n3 < 2 * mb_strlen($lang), 'nicht gesendete Stücke zurückgebucht');
gt_consent_save($P, true);
$reset(); $NET['mangle'] = function (string $s) use (&$NET, $strip) { $NET['down'] = true; return $strip($s); };
$m = err(fn() => $tr($P, ['text' => 'Die Welt', 'provider' => 'deepl']));
t($m !== '' && $day($P) === 8 && $mon() === 8, 'zweiter Anlauf sicher nicht berechnet: nur er wird zurückgebucht');
$reset(); $long = 'und ' . str_repeat('OSC ', 1200); $long = mb_substr($long, 0, GT_MAX_TEXT);
$r = $tr($P, ['text' => $long, 'provider' => 'libre']);
t(count($NET['log']) === 1 && mb_strlen(json_decode($NET['log'][0][2], true)['q']) <= GT_MAX_TEXT, 'Platzhalter sprengen die Zeichengrenze des eigenen Servers nicht');

// ---- Wortliste im Zwischenspeicher-Schlüssel
set_setting('ghosttranslate_cache', '1'); $db->exec('DELETE FROM gt_cache'); $reset();
$a = $tr($P, ['text' => 'Die Welt ist schön', 'provider' => 'libre']); $b = $tr($P, ['text' => 'Die Welt ist schön', 'provider' => 'libre']);
gt_word_save($P, ['term' => 'Welt', 'mode' => 'fest', 'lang' => 'EN-US', 'translation' => 'globe']);
$c = $tr($P, ['text' => 'Die Welt ist schön', 'provider' => 'libre']);
t($b['cached'] && !$c['cached'] && $c['text'] !== $a['text'], 'geänderte Wortliste: neuer Zwischenspeicher-Eintrag');

// ---- Grenzen, Eingaben, Rechte
$db->exec('DELETE FROM gt_words');
$no = fn(array $in) => err(fn() => gt_word_save($P, $in + ['mode' => 'nie'])) !== '';
t($no(['term' => '']) && $no(['term' => str_repeat('a', 81)]) && $no(['term' => "a\nb"]) && $no(['term' => '123']) && $no(['term' => 'ア']) && $no(['term' => 'ab', 'mode' => 'fest', 'lang' => 'XX', 'translation' => 'c'])
  && $no(['term' => 'ab', 'mode' => 'fest', 'lang' => 'FR', 'translation' => str_repeat('a', 81)]) && $no(['term' => ['x']]) && !$no(['term' => str_repeat('ä', 80)]), 'Eingaben der Wortliste geprüft');
$db->exec('DELETE FROM gt_words');
foreach ([[$P, GT_WORDS_OWN], [0, GT_WORDS_COMMON]] as [$owner, $max]) {
    $ins = $db->prepare('INSERT INTO gt_words (user_id, term, term_key) VALUES (?, ?, ?)');
    for ($i = 0; $i < $max - 1; $i++) $ins->execute([$owner, 'wort' . $i . 'x', gt_word_key('wort' . $i . 'x')]);
    gt_word_save($owner, ['term' => 'letzter', 'mode' => 'nie']);
    t(err(fn() => gt_word_save($owner, ['term' => 'zuviel', 'mode' => 'nie'])) !== '' && err(fn() => gt_word_save($owner, ['term' => 'Letzter', 'mode' => 'fest', 'lang' => 'FR', 'translation' => 'dernier'])) === '', 'höchstens ' . $max . ' Begriffe, Ändern geht weiter');
}
$t0 = microtime(true); gt_mask(str_repeat('ein ganz normaler Satz ', 200), gt_words_for($P), 'FR');
t(microtime(true) - $t0 < 2, 'volle Listen bleiben schnell');
$db->exec('DELETE FROM gt_words');
gt_word_save($P, ['term' => 'Geheimwort', 'mode' => 'nie']); gt_word_save(0, ['term' => 'Gemein', 'mode' => 'nie']);
$pid = gt_words_list($P)[0]['id']; $cid = gt_words_list(0)[0]['id'];
t(err(fn() => gt_word_delete($Q, $pid)) !== '' && err(fn() => gt_word_delete($P, $cid)) !== '' && count(gt_words_list($P)) === 1 && count(gt_words_list(0)) === 1, 'fremde und gemeinsame Einträge nicht löschbar');
test_2fa_session($M);
t(err(fn() => admin_gt_post('gt_word_add', ['term' => 'Nein', 'mode' => 'nie'], $u($M))) !== '' && err(fn() => admin_gt_post('gt_word_del', ['id' => (string)$cid], $u($M))) !== '', 'gemeinsame Liste: ohne Recht nichts');
test_2fa_session($A); test_2fa_off();
t(str_contains(err(fn() => admin_gt_post('gt_word_add', ['term' => 'Nein', 'mode' => 'nie'], $u($A))), 'Zwei-Faktor'), 'gemeinsame Liste: ohne 2FA nichts');
test_2fa_session($A);
admin_gt_post('gt_word_add', ['term' => 'Neu', 'mode' => 'nie'], $u($A));
ob_start(); admin_gt_view($u($A)); $html = ob_get_clean();
t(str_contains($html, 'Gemeinsame Wortliste') && str_contains($html, 'Neu') && !str_contains($html, 'Geheimwort'), 'Zentrale zeigt nur die gemeinsame Liste');
$dump = json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, 'Geheimwort'), 'eigene Begriffe stehen in keinem Protokoll');

// ---- Export und Löschung
gt_consent_save($P, true);
$x = me_export($u($P))['ghosttranslate_einstellungen'] ?? [];
t(array_column($x['wortliste'] ?? [], 'begriff') === ['Geheimwort'] && ($x['deepl_automatisch']['erlaubt'] ?? null) === true && !str_contains(json_encode(me_export($u($Q))), 'Geheimwort'), 'Datenexport: eigene Wortliste und Zustimmung, nur die eigene');
gt_delete_user($P); gt_delete_user(0);
t(!gt_words_list($P) && tr_pref_get($P, 'gt_auto_deepl') === null && count(gt_words_list(0)) === 2, 'Löschung: eigene Wortliste und Zustimmung weg, gemeinsame bleibt');
require __DIR__ . '/_gt_pruefung.php';
set_setting('ghosttranslate_day', '10000'); $db->exec('DELETE FROM gt_cache'); $db->exec('DELETE FROM gt_usage');
$reset(); $db->exec('DELETE FROM gt_words');
