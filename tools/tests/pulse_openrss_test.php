<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Nexus Pulse ohne Reddit-Schlüssel über Open RSS (9.6) – nur Beispiel-Feeds, kein Netz.  php tools/tests/pulse_openrss_test.php */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpr-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nexuspulse.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
putenv('REDDIT_CLIENT_ID'); putenv('REDDIT_CLIENT_SECRET');
t(!np_reddit_api(), 'ohne Schlüssel → Open RSS');
$rss = '<?xml version="1.0"?><rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:media="http://search.yahoo.com/mrss/"><channel><title>r/VRChat</title>'
  . '<item><title>Neue Welt &amp; Avatar</title><link>https://www.reddit.com/r/VRChat/comments/abc123/neue_welt/</link><pubDate>Mon, 30 Nov 2026 10:00:00 GMT</pubDate>'
  . '<dc:creator>/u/kuenstlerin</dc:creator><media:thumbnail url="https://preview.redd.it/x.jpg"/><description><![CDATA[<p>Hallo <b>Welt</b></p><script>alert(1)</script>]]></description></item>'
  . '<item><title>Böser Link</title><link>https://evil.example/r/VRChat/comments/zzz/</link></item>'
  . '<item><title>Bild im Text</title><link>https://www.reddit.com/r/VRChat/comments/def456/x/</link><description><![CDATA[<img src="https://i.redd.it/y.png"> Text]]></description></item>'
  . '</channel></rss>';
$o = np_openrss('VRChat', 'reddit', $rss);
t(count($o) === 2, 'zwei gültige Beiträge, fremder Link verworfen');
t($o[0]['id'] === 'reddit:t3_abc123' && $o[0]['url'] === 'https://www.reddit.com/r/VRChat/comments/abc123/' && $o[0]['title'] === 'Neue Welt & Avatar', 'Kennung, Link, Titel');
t($o[0]['author'] === 'kuenstlerin' && $o[0]['img'] === 'https://preview.redd.it/x.jpg' && $o[0]['ts'] === strtotime('2026-11-30 10:00:00 UTC'), 'Autor ohne /u/, Vorschaubild, Zeit');
t(strpos($o[0]['text'], '<') === false && $o[0]['text'] === 'Hallo Welt' && $o[0]['comments'] === 0 && $o[0]['nsfw'] === false, 'Text ohne HTML, keine Kommentare, nicht 18+');
t($o[1]['img'] === 'https://i.redd.it/y.png', 'Bild aus dem Text');
t(np_openrss('VRchatERP', 'erp', $rss)[0]['nsfw'] === true, 'ERP-Feed als 18+ markiert');
$atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><title>Atom</title><link href="https://www.reddit.com/r/VRChat/comments/ghi789/a/"/><author><name>/u/bob</name></author><updated>2026-11-29T08:00:00+00:00</updated><content type="html">&lt;p&gt;Hi&lt;/p&gt;</content></entry></feed>';
$a = np_openrss('VRChat', 'reddit', $atom);
t(count($a) === 1 && $a[0]['id'] === 'reddit:t3_ghi789' && $a[0]['author'] === 'bob' && $a[0]['text'] === 'Hi', 'Atom-Feed');
$xxe = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&x;</title></item></channel></rss>';
$err = ''; try { np_openrss('VRChat', 'reddit', $xxe); } catch (RuntimeException $e) { $err = $e->getMessage(); }
t($err !== '', 'Feed mit Entitäten wird abgelehnt (kein XXE)');
$err = ''; try { np_comments('vrchat', 'abc123'); } catch (RuntimeException $e) { $err = $e->getMessage(); }
t(strpos($err, 'Reddit-Schlüssel') !== false, 'Kommentare ohne Schlüssel: verständliche Meldung');
putenv('REDDIT_CLIENT_ID=x'); putenv('REDDIT_CLIENT_SECRET=y');
t(np_reddit_api(), 'mit Schlüssel → offizielle API');
echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . "\n";
exit($fails ? 1 : 0);
