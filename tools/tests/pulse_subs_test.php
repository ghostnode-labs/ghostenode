<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Nexus Pulse (9.6): Subreddit-Liste, 18+-Sperre, RSS-Ausgang – nur Mocks, kein Netz.  php tools/tests/pulse_subs_test.php  (SQLite; MySQL: my.php) */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnps-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../nexuspulse.php';   // im CLI nur Funktionen (np_rss_response)
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f): string { try { $f(); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; }
putenv('REDDIT_CLIENT_ID'); putenv('REDDIT_CLIENT_SECRET');

// Standardliste
$k = fn(array $l) => implode(',', array_column($l, 'key'));
t($k(np_subs_all()) === 'vrchat,vrchaterp', 'Standard: vrchat + vrchaterp');
t($k(np_subs(false)) === 'vrchat' && $k(np_subs(true)) === 'vrchat,vrchaterp', 'Standard: 18+ nur mit Freigabe');
t(np_sub('VRChat')['name'] === 'VRChat' && np_sub('VRchatERP')['adult'] === true && np_sub('nix') === null, 'Suche nach Schlüssel/Name (alt: VRChat, VRchatERP)');

// Prüfung
t(throws(fn() => np_subs_validate([['name' => 'a']])) !== '', 'Name zu kurz');
t(throws(fn() => np_subs_validate([['name' => str_repeat('a', 22)]])) !== '', 'Name zu lang');
t(throws(fn() => np_subs_validate([['name' => 'bad name']])) !== '' && throws(fn() => np_subs_validate([['name' => 'a/b']])) !== '' && throws(fn() => np_subs_validate([['name' => 'ä<b>']])) !== '', 'Leerzeichen/Sonderzeichen abgelehnt');
t(throws(fn() => np_subs_validate([['name' => 'Foo'], ['name' => 'FOO']])) !== '', 'Doppelte (ohne Groß-/Kleinschreibung) abgelehnt');
t(throws(fn() => np_subs_validate(array_map(fn($i) => ['name' => 'sub' . $i], range(1, 13)))) !== '', 'Mehr als 12 abgelehnt');
$v = np_subs_validate([['name' => ' Test_Sub ', 'adult' => '1'], ['name' => '', 'adult' => 1], ['name' => 'Zwei', 'enabled' => '0']]);
t(count($v) === 2 && $v[0] === ['key' => 'test_sub', 'name' => 'Test_Sub', 'adult' => true, 'enabled' => true] && $v[1]['enabled'] === false && $v[1]['adult'] === false, 'Normalisierung: Schlüssel klein, leere weg, Kennzeichen');

// Speichern + Lesen
np_subs_save([['name' => 'VRChat'], ['name' => 'VRchatERP', 'adult' => true], ['name' => 'VRChatMeme'], ['name' => 'Heimlich', 'adult' => true], ['name' => 'Aus', 'enabled' => false]]);
t($k(np_subs_all()) === 'vrchat,vrchaterp,vrchatmeme,heimlich,aus', 'gespeicherte Liste (JSON-Einstellung)');
t($k(np_subs(false)) === 'vrchat,vrchatmeme', 'ohne Freigabe: weder 18+ noch abgeschaltete');
t($k(np_subs(true)) === 'vrchat,vrchaterp,vrchatmeme,heimlich', 'mit Freigabe: 18+ ja, abgeschaltete nie');
t(np_sub('aus') === null, 'abgeschalteter Subreddit unbekannt');
set_setting('np_subs', '{kaputt');
t($k(np_subs_all()) === 'vrchat,vrchaterp', 'kaputte Einstellung → Standardliste');
np_subs_save([['name' => 'VRChat'], ['name' => 'VRchatERP', 'adult' => true], ['name' => 'VRChatMeme'], ['name' => 'Heimlich', 'adult' => true]]);

// Zwischenspeicher vorbelegen (kein Netz)
$post = fn($id, $title, $extra = []) => $extra + ['id' => 'reddit:t3_' . $id, 'src' => 'reddit', 'kind' => 'reddit', 'title' => $title, 'url' => 'https://www.reddit.com/r/VRChat/comments/' . $id . '/', 'author' => 'bob', 'ts' => 1764240000, 'text' => 'Text', 'img' => '', 'comments' => 0, 'nsfw' => false];
np_cached('VRChat_openrss', fn() => [
    $post('abc123', 'Titel mit <b> & "Anführungszeichen" \'x\'', ['text' => 'a < b && c > d "q"', 'img' => 'https://preview.redd.it/x.jpg?a=1&b=2']),
    $post('def456', 'Kein https-Bild', ['img' => 'http://evil.example/x.jpg']),
    $post('nsf789', 'Markierter Beitrag', ['nsfw' => true]),
    $post('ctl000', "Steuer\x01zeichen"),
    ['id' => 'x', 'title' => 'Fremder Link', 'url' => 'https://evil.example/r/VRChat/comments/x/'],
]);
np_cached('VRchatERP_a_openrss', fn() => [$post('erp111', 'Nur 18+', ['src' => 'erp', 'nsfw' => true])]);

$f = np_feed('vrchat', 'new');
t(count($f) === 5 && $f[0]['sub'] === 'VRChat', 'Feed aus dem Zwischenspeicher, mit Subreddit-Name');
$f = np_feed('VRchatERP', 'hot');
t(count($f) === 1 && $f[0]['id'] === 'reddit:t3_erp111', 'alter Name VRchatERP funktioniert weiter (App-kompatibel)');
$err = ''; try { np_feed('gibtsnicht', 'new'); } catch (RuntimeException $e) { $err = $e->getMessage(); }
t($err === 'Unbekannter Subreddit.', 'unbekannter Subreddit im Feed');

// RSS – 9.6: ohne offiziellen Reddit-Zugang abgeschaltet (Open RSS erlaubt keine Weitergabe)
putenv('REDDIT_CLIENT_ID'); putenv('REDDIT_CLIENT_SECRET');
t(np_rss_response('vrchat')[0] === 503, 'RSS: ohne offiziellen Reddit-Zugang abgeschaltet (503)');
set_setting('np_rss_public', '1');   // freigegeben (Erlaubnis) – Inhalt wie bisher
[$code, $xml, $ct] = np_rss_response('vrchat');
t($code === 200 && str_starts_with($ct, 'application/rss+xml'), 'RSS 200 mit Content-Type');
$d = simplexml_load_string($xml);
t($d !== false && (string)$d['version'] === '2.0', 'gültiges XML, RSS 2.0');
$items = $d->channel->item;
t(count($items) === 3, 'RSS: 18+-markierter Beitrag und Fremdlink fehlen (' . count($items) . ')');
t((string)$items[0]->title === 'Titel mit <b> & "Anführungszeichen" \'x\'' && (string)$items[0]->description === 'a < b && c > d "q"', 'RSS: <, &, Anführungszeichen korrekt escaped (kommen unverändert zurück)');
t(strpos($xml, '<b>') === false && strpos($xml, 'Titel mit &lt;b&gt; &amp;') !== false, 'RSS: im Rohtext kein unescaptes <b>');
t((string)$items[0]->link === 'https://www.reddit.com/r/VRChat/comments/abc123/' && (string)$items[0]->guid === 'reddit:t3_abc123' && (string)$items[0]->pubDate === gmdate('D, d M Y H:i:s', 1764240000) . ' GMT', 'RSS: Link, guid, pubDate');
t((string)$items[0]->enclosure['url'] === 'https://preview.redd.it/x.jpg?a=1&b=2' && strpos($xml, 'a=1&amp;b=2') !== false, 'RSS: https-Bild als enclosure + media:thumbnail, escaped');
t(!isset($items[1]->enclosure) && strpos($xml, 'evil.example/x.jpg') === false, 'RSS: http-Bild wird nicht ausgegeben');
t((string)$items[2]->title === 'Steuerzeichen', 'RSS: Steuerzeichen entfernt');

// 18+ nie
t(np_rss_response('vrchaterp')[0] === 404 && np_rss_response('VRchatERP')[0] === 404 && np_rss_response('heimlich')[0] === 404, 'RSS: 18+ → 404');
t(np_rss_response('gibtsnicht')[0] === 404 && np_rss_response('../etc')[0] === 404 && np_rss_response('')[0] === 404, 'RSS: unbekannt/ungültig → 404');
np_subs_save([['name' => 'VRChat', 'adult' => true], ['name' => 'VRChatMeme', 'enabled' => false]]);
t(np_rss_response('vrchat')[0] === 404, 'RSS: nachträglich als 18+ markiert → sofort 404');
t(np_rss_response('vrchatmeme')[0] === 404, 'RSS: abgeschaltet → 404');
t($k(np_subs(false)) === '', 'Liste ohne Freigabe leer, wenn alles 18+/aus');
np_cached('VRChat_a_openrss', fn() => [$post('adu000', 'Eigener 18+-Cache', ['src' => 'erp', 'nsfw' => true])]);
$f = np_feed('vrchat', 'new');
t(count($f) === 1 && $f[0]['id'] === 'reddit:t3_adu000', 'Cache-Schlüssel trennt 18+ von jugendfrei (kein Mischen alter Beiträge)');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . "\n";
exit($fails ? 1 : 0);
