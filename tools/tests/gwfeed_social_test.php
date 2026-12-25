<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 interne Ansicht, Quelle GhostSocials (inc/modules/gwfeed.php, signierter Aufruf „peer.list“ gegen eine Attrappe des Forks):
 * Tore, Freigabe, strenge Prüfung der Antwort, Ausfall/älterer Stand, harte Grenzen, Sperren, Blättern, Ausblenden, Melden, Moderation, CSP.
 *   php tools/tests/gwfeed_social_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/gwfeed_social_test.php    (Test-MySQL/MariaDB)
 */
require __DIR__ . '/lib/gwfeed_welt.php';
require_once $root . '/inc/modules/ghost18feed.php';
require_once $root . '/inc/admin/meld18_tab.php';

set_setting(GWF_ON_SETTING, '1');
foreach ([$A, $B, $C, $SU, $owner] as $x) $enter($x);
$ix([]);
$fp = fn(int $id, int $uid, string $text, array $extra = []) => $extra + ['id' => (string)$id, 'sub' => (string)$uid, 'at' => $now - 100000 + $id, 'user' => 'konto' . $uid, 'name' => 'Name ' . $uid, 'text' => $text, 'media' => [], 'video' => false];
$uA = $as($A);
t(gwf_social_url() === 'https://social.site.test/' && gwf_sources($uA) === ['strip', 'comm', 'social'], 'eingerichtet + Recht: drei Quellen (' . $engine . ')');
gwf_fork_reset();
t(gwf_page($uA)['items'] === [] && gwf_fork_calls() === [], 'ohne Freigabe wird GhostSocials nicht gefragt');

// ---------- Freigabe ----------
$uB = $as($B);
t(gwf_share_state($uB)['social'] === false && throws(fn() => gwf_share_set($uB, 'social', true), '/bestätige/'), 'Standard aus, nur mit Haken');
gwf_share_set($as($B), 'social', true, true);
t(gwf_share_on($B, 'social') && str_contains(gwf_share_text('social'), 'aus GhostSocials'), 'Freigabe erteilt');
gwf_share_set($as($C), 'social', true, true);

// ---------- Quelle ----------
$posts = [$fp(1001, $B, 'Testbeitrag G1', ['media' => [['w' => 10, 'h' => 20, 'alt' => 'ein Baum', 'path' => gwf_fork_path(5, $A)]]]),
    $fp(1002, $C, "Testbeitrag G2 @jemand@anderswo.test hallo @konto$C", ['video' => true]),
    $fp(1003, $B, 'Testbeitrag G3 mit Lolita'),
    $fp(1004, $B, 'kurz', ['check' => str_repeat('x ', 600) . ' lolicon']),
    $fp(1005, $NG, 'Testbeitrag ohne Freigabe')];
gwf_fork_set(['posts' => $posts]); gwf_fork_reset();
$u = $as($A); $pg = gwf_page($u);
$refs = array_map(fn($i) => $i['src'] . ':' . $i['ref'], $pg['items']);
t($refs === ['social:1002', 'social:1001'], 'nur freigegebene Konten, neueste zuerst; harte Grenzen auch im nicht gezeigten Rest: ' . implode(',', $refs));
$q = gwf_fork_calls()[0];
t($q['act'] === 'peer.list' && $q['viewer'] === (string)$A && $q['before'] === '' && !in_array((string)$NG, $q['subs'], true) && count($q['subs']) === 2, 'Anfrage: nur Konten mit Freigabe, mit der betrachtenden Person');
t($pg['items'][0]['text'] === "Testbeitrag G2 @… hallo @konto$C", 'fremde @Namen unkenntlich, eigener bleibt');
t($pg['items'][1]['media'][0]['url'] === 'https://social.site.test' . $posts[0]['media'][0]['path'] && $pg['items'][1]['link'] === 'https://social.site.test/@konto' . $B . '/1001', 'Bildadresse und Link auf GhostSocials');
$h = g18f_section_html($u, [], '');
t(str_contains($h, 'Bilder zeigen') && !str_contains($h, '/gn/m/') && str_contains($h, 'Video – in GhostSocials ansehen') && str_contains($h, '>GhostSocials</button>'), 'Ansicht: Bilder erst nach Klick, Video nur Hinweis, Filter');
$_SESSION['g18f_show'] = $A;
$h = g18f_section_html($u, [], '');
t(str_contains($h, '<img class="g18f-img" src="https://social.site.test/gn/m/5/') && str_contains($h, 'alt="ein Baum"') && str_contains($h, 'referrerpolicy="no-referrer"'), 'Ansicht: Bild direkt von GhostSocials, ohne Referrer');
t(str_contains(g18f_csp($u), "img-src 'self' data: https://social.site.test;") && g18f_csp($as($NG)) === '', 'CSP: nur diese Seite bekommt die Bildquelle');
unset($_SESSION['g18f_show']);

// ---------- manipulierte Antworten ----------
$evil = [$fp(1010, $B, 'ok', ['media' => [['path' => 'https://boese.test/x.png'], ['path' => '/gn/m/1/f/small/1/1/' . str_repeat('A', 43) . '?x'], ['path' => '/system/1/x.png'], ['path' => '/gn/m/1/f/original/1/1/' . str_repeat('A', 43)]]]),
    $fp(1011, $NG, 'fremdes Konto'), ['id' => '10a2', 'sub' => (string)$B, 'at' => 1, 'user' => 'x', 'text' => 'y'], $fp(1013, $B, 'z', ['user' => '"><script>'])];
gwf_fork_set(['posts' => $evil]);
$pg = gwf_page($as($A));
t(array_column($pg['items'], 'ref') === ['1010'] && $pg['items'][0]['media'] === [], 'fremde Konten, kaputte Einträge und andere Bildadressen werden verworfen');

// ---------- Ausfall, älterer Stand, falsche Signatur, kein Konto dort ----------
foreach (['down' => 'nicht erreichbar', 'old' => 'älterer Stand ohne die Schnittstelle', 'forged' => 'falsche Signatur'] as $mode => $what) {
    gwf_fork_set(['mode' => $mode, 'posts' => $posts]);
    $pg = gwf_page($as($A));
    t($pg['why'] === '' && $pg['sources'] === ['strip', 'comm'] && !array_filter($pg['items'], fn($i) => $i['src'] === 'social'), "$what: Quelle fehlt still, der Rest läuft");
}
gwf_fork_set(['linked' => false, 'posts' => $posts]);
$pg = gwf_page($as($A)); $h = g18f_section_html($as($A), [], '');
t($pg['sources'] === ['strip', 'comm'] && !str_contains($h, '>GhostSocials</button>') && !str_contains($h, 'Testbeitrag G1'), 'kein Konto dort: Quelle fehlt still');
gwf_fork_set(['posts' => $posts]);

// ---------- Tore ----------
gwf_fork_reset();
set_setting('discord_nsfw_off', '1');
t(gwf_page($as($A))['items'] === [] && gwf_fork_calls() === [], 'Not-Aus: nichts, keine Anfrage');
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '1');
t(gwf_page($as($owner))['items'] === [] && gwf_fork_calls() === [], 'Wartung: auch die Besitzerin nichts');
set_setting('maintenance', '0'); set_setting(GWF_ON_SETTING, '0');
t(gwf_page($as($A))['items'] === [] && gwf_fork_calls() === [], 'Hauptschalter aus: nichts');
set_setting(GWF_ON_SETTING, '1'); set_setting('mastodon_oidc_client', ''); sitenav_service_urls(true);
t(gwf_sources($as($A)) === ['strip', 'comm'], 'GhostSocials nicht eingerichtet: keine Quelle');
set_setting('mastodon_oidc_client', $cid); sitenav_service_urls(true);

// ---------- Urheber:in: nur solange sie selbst darf; Sperren ----------
$nx = fn(int $uid, string $set) => nx_db()->prepare('UPDATE nexus_accounts SET ' . $set . ' WHERE vrc_id = ?')->execute([$vidOf($uid)]);
$nx($B, 'nsfw_on = 0');
t(array_column(gwf_page($as($A), 'social')['items'], 'ref') === ['1002'], 'NSFW aus bei der Urheber:in: sofort weg');
$nx($B, 'nsfw_on = 1');
$cdb->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute(['gn_' . $B, 'gn_' . $A, time()]);
gwf_fork_reset();
$pg = gwf_page($as($A), 'social');
t(array_column($pg['items'], 'ref') === ['1002'] && !in_array((string)$B, gwf_fork_calls()[0]['subs'], true), 'blockiert: weder gezeigt noch angefragt');
$cdb->exec('DELETE FROM chat_blocks');

// ---------- Blättern ----------
$many = []; for ($i = 1; $i <= 60; $i++) $many[] = $fp(2000 + $i, $i % 2 ? $B : $C, 'Testbeitrag ' . $i);
gwf_fork_set(['posts' => $many]);
$seen = []; $c = '';
for ($k = 0; $k < 6; $k++) { $pg = gwf_page($as($A), 'social', $c); foreach ($pg['items'] as $i) $seen[] = (int)$i['ref']; if ($pg['next'] === '') break; $c = $pg['next']; }
t($seen === range(2060, 2001), 'Blättern: alle genau einmal, in Reihenfolge (' . count($seen) . ')');
t(gwf_cursor_parse('o1.5') === ['social' => [1, '5']] && gwf_cursor_parse('o1.5_c1.5') === [] && gwf_cursor_parse('o1.abc') === [] && gwf_cursor_make(gwf_cursor_parse($c)) === $c, 'Blättermarke streng geprüft');
// alles auf der ersten Seite gefiltert: trotzdem weiterblättern
$bad = []; for ($i = 1; $i <= 100; $i++) $bad[] = $fp(3000 + $i, $B, 'lolicon ' . $i);
$bad[] = $fp(2999, $B, 'Testbeitrag dahinter');
gwf_fork_set(['posts' => $bad]);
$c = ''; $found = false;
for ($k = 0; $k < 5 && !$found; $k++) { $pg = gwf_page($as($A), 'social', $c); $found = in_array('2999', array_column($pg['items'], 'ref'), true); if ($pg['next'] === '' || $pg['next'] === $c) break; $c = $pg['next']; }
t($found, 'viel Gefiltertes: die Blättermarke rückt weiter, nichts geht verloren');

// ---------- Ausblenden und Melden ----------
gwf_fork_set(['posts' => $posts]);
t(throws(fn() => gwf_own_hide($as($A), 'social', '1001', true), '/nicht gefunden/'), 'fremden Beitrag kann man nicht „hier nicht zeigen“');
gwf_own_hide($as($B), 'social', '1001', true);
t(!in_array('1001', array_column(gwf_page($as($A))['items'], 'ref'), true), 'eigenen Beitrag ausgeblendet');
gwf_own_hide($as($B), 'social', '1001', false);
$x = gwf_report($as($A), 'social', '1001', 'other');
$rows = fn(string $ref) => (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE src = 'social' AND ref = '$ref'")->fetchColumn();
t($x === GWF_REPORT_THANKS && $rows('1001') === 1, 'Meldung gespeichert');
t(gwf_report($as($A), 'social', '1005', 'minor') === GWF_REPORT_THANKS && $rows('1005') === 0, 'nicht sichtbarer Beitrag: gleiche Antwort, nichts gespeichert');
gwf_report($as($A), 'social', '1002', 'minor');
t(!in_array('1002', array_column(gwf_page($as($A))['items'], 'ref'), true), '„möglicherweise minderjährig“ blendet sofort aus');
$mod = $as($owner);
$mp = gwf_mod_post('social', '1001', $mod);
t($mp['exists'] && $mp['text'] === 'Testbeitrag G1' && $mp['link'] === 'https://social.site.test/@konto' . $B . '/1001' && $mp['media'] === [], 'Zentrale: Text und Link, Bilder nur in GhostSocials');
gwf_fork_set(['mode' => 'down']);
$mp = gwf_mod_post('social', '1001', $mod);
t($mp['exists'] && $mp['text'] === '' && $mp['link'] === 'https://social.site.test/', 'GhostSocials weg: nicht als „gelöscht“ ausgeben, Link bleibt');
gwf_fork_set(['posts' => $posts]);
$html = admin_gwf_html($as($owner));
t(str_contains($html, 'In GhostSocials ansehen') && str_contains($html, 'GhostSocials · ') && !str_contains($html, 'value="delete"'), 'Zentrale-Karte: Link, kein Löschen von hier');
$rid = (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '1001'")->fetchColumn();
gwf_decide($as($owner), $rid, 'revoke');
t(!gwf_share_on($B, 'social') && !in_array('1001', array_column(gwf_page($as($A))['items'], 'ref'), true), 'Freigabe entziehen wirkt');

// ---------- Export und Konto löschen ----------
$ex = gwf_export($as($C));
t(in_array('social', array_column($ex['freigaben'], 'src'), true), 'Export enthält die Freigabe');
gwf_delete_user($C);
t((int)$db->query("SELECT COUNT(*) FROM gwf_share WHERE user_id = $C")->fetchColumn() === 0, 'Konto löschen: Freigabe weg');

// ---------- Meldungen aus GhostStrip selbst und aufbewahrte Kopien ----------
$enter($A); $enter($B); $enter($C);
$ix([$SP[1], $sp(2, $B, $now - 20, 'Testbeitrag S2'), $sp(3, $B, $now - 10, 'Testbeitrag S3')]); strip_optin_set($as($B), true);
$db->exec('DELETE FROM gwf_reports'); $db->exec('DELETE FROM gwf_hidden'); $db->exec('DELETE FROM gwf_strip_seen');
$seenStrip = fn() => array_column(gwf_page($as($A), 'strip')['items'], 'ref');
$in = [['rid' => 1, 'id' => $sid(2), 'sub' => (string)$B, 'type' => 'underage', 'reporter' => (string)$C],
    ['rid' => 2, 'id' => $sid(3), 'sub' => (string)$B, 'type' => 'abusive', 'reporter' => ''],
    ['rid' => 3, 'id' => 'kaputt', 'sub' => (string)$B, 'type' => 'underage', 'reporter' => ''], ['rid' => 4, 'id' => $sid(1), 'sub' => (string)$B, 'type' => 'spam', 'reporter' => ''], 'x'];
$hold = gwf_strip_inbound($in); sort($hold);
t($hold === [$sid(2), $sid(3)] && $seenStrip() === [$sid(3), $sid(1)], 'Meldung aus GhostStrip: „minderjährig“ blendet sofort aus, andere Gründe nicht; offene werden aufbewahrt');
t((int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE src = 'strip'")->fetchColumn() === 2 && (string)$db->query("SELECT reason FROM gwf_reports WHERE ref = '" . $sid(2) . "'")->fetchColumn() === 'minor', 'als Meldungen der Moderation gespeichert');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "'")->fetchColumn();
gwf_decide($as($owner), $rid, 'show');
gwf_strip_inbound($in);
t(in_array($sid(2), $seenStrip(), true) && (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE src = 'strip' AND status = 'open' AND ref = '" . $sid(2) . "'")->fetchColumn() === 0, 'dieselbe Meldung dort kommt nach der Entscheidung nicht wieder');
// selbst gelöscht: Index ohne den Beitrag, aufbewahrte Kopie in h/
gwf_report($as($A), 'strip', $sid(2), 'other');
$ix([$SP[1]]); mkdir("$SD/h/m", 0750, true); $fh = str_repeat('c', 32) . '.jpg'; file_put_contents("$SD/h/m/$fh", "\xff\xd8\xff\xe0held");
$held = $sp(2, $B, $now - 20, 'Testbeitrag S2 aufbewahrt'); $held['media'][0]['f'] = $fh; $held['since'] = time();
file_put_contents("$SD/h/index.json", json_encode(['v' => 1, 't' => time(), 'posts' => [$held]])); chmod("$SD/h/index.json", 0640);
$mp = gwf_mod_post('strip', $sid(2), $as($owner));
t(!$mp['exists'] && $mp['text'] === 'Testbeitrag S2 aufbewahrt' && $mp['media'] === [$fh], 'Zentrale: gelöschter gemeldeter Beitrag mit Inhalt und Bild');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "' AND status = 'open'")->fetchColumn();
$img = gwf_mod_media($as($owner), $rid, $fh);
t($img !== null && $img[1] === "\xff\xd8\xff\xe0held" && gwf_mod_media($as($A), $rid, $fh) === null, 'Bild der Kopie nur für die 18+-Moderation');
t(!in_array($sid(2), $seenStrip(), true) && strip_media_file(strip_visible_posts(), $fh) === null, 'die Kopie erscheint weder in der Ansicht noch in GhostStrip');
$held['since'] = time() - 91 * 86400; file_put_contents("$SD/h/index.json", json_encode(['v' => 1, 't' => time(), 'posts' => [$held]]));
t(strip_held_posts() === [], 'älter als 90 Tage: nicht mehr lesbar');
$db->exec("UPDATE gwf_reports SET created = created - " . (GWF_EVIDENCE_SECONDS + 10) . " WHERE ref = '" . $sid(3) . "'");
t(!in_array($sid(3), gwf_strip_hold(), true), 'Aufbewahrung endet 90 Tage nach der letzten Meldung');
// Werkzeug des Root-Scripts (stdin → Antwort)
$sp2 = sys_get_temp_dir() . '/gwf-tool-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($sp2, '<?php $c = ' . var_export($GLOBALS['__db_cfg'] ?? null, true) . '; if ($c) $GLOBALS["__db_cfg"] = $c; define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); require ' . var_export($root . '/tools/darkroom-oidc.php', true) . ';');
session_write_close();
$pr = proc_open([PHP_BINARY, $sp2, 'strip-meldungen'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
fwrite($pipes[0], json_encode([['rid' => 77, 'id' => $sid(1), 'sub' => (string)$B, 'type' => 'violence', 'reporter' => (string)$C]])); fclose($pipes[0]);
$out = json_decode((string)stream_get_contents($pipes[1]), true); $err = (string)stream_get_contents($pipes[2]); proc_close($pr); @unlink($sp2);
t(($out['v'] ?? 0) === 1 && ($out['ok'] ?? false) === true && in_array($sid(1), $out['halten'] ?? [], true), 'Werkzeug strip-meldungen: nimmt die Liste über stdin an und nennt die aufzubewahrenden' . ($out ? '' : ' – ' . substr($err, 0, 300)));

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
rmrf($tmp);
exit($fails ? 1 : 0);
