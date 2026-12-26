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
$evil = [$fp(1010, $B, 'ok', ['media' => [['path' => 'https://boese.test/x.png'], ['path' => '/gn/m/1/f/small/1/1/' . str_repeat('A', 43) . '?x'], ['path' => '/system/1/x.png'], ['path' => '/gn/m/1/t/small/1/1/' . str_repeat('A', 43)]]]),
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
t($mp['exists'] && $mp['text'] === "Testbeitrag G1\nein Baum" && $mp['link'] === 'https://social.site.test/@konto' . $B . '/1001' && $mp['media'] === [], 'Zentrale: Text und Link, Bilder nur in GhostSocials');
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

// ---------- Meldungen aus GhostStrip selbst, aufbewahrte Kopien, Listen für den Export ----------
$enter($A); $enter($B); $enter($C);
$ix([$SP[1], $sp(2, $B, $now - 20, 'Testbeitrag S2'), $sp(3, $B, $now - 10, 'Testbeitrag S3')]); strip_optin_set($as($B), true);
$wipe = function () use ($db, $cdb) { foreach (['gwf_reports', 'gwf_hidden', 'gwf_strip_seen', 'gwf_evidence', 'gwf_jobs', 'gwf_report_block', 'gwf_notify', 'gwf_released'] as $tb) $db->exec('DELETE FROM ' . $tb); };
$wipe(); $db->exec('DELETE FROM gwf_strike');
$seenStrip = fn() => array_column(gwf_page($as($A), 'strip')['items'], 'ref');
$proof = ['sha256' => str_repeat('ab', 32), 'type' => 'image/jpeg', 'size' => 17];
$in = ['reports' => [['rid' => 1, 'id' => $sid(2), 'sub' => (string)$B, 'type' => 'underage', 'reporter' => (string)$C],
    ['rid' => 2, 'id' => $sid(3), 'sub' => (string)$B, 'type' => 'abusive', 'reporter' => ''],
    ['rid' => 3, 'id' => 'kaputt', 'sub' => (string)$B, 'type' => 'underage', 'reporter' => ''], ['rid' => 4, 'id' => $sid(1), 'sub' => (string)$B, 'type' => 'spam', 'reporter' => ''], 'x'],
    'files' => [$sid(2) => [$proof]]];
set_setting(GWF_ON_SETTING, '0');
$l = gwf_strip_inbound($in);
t((int)$db->query('SELECT COUNT(*) FROM gwf_reports')->fetchColumn() === 0 && $l === ['halten' => [], 'nie' => [], 'quelle' => [], 'loeschen' => [], 'beweis' => [], 'freigegeben' => []], 'Ansicht aus: nichts aus GhostStrip aufnehmen, nichts auftragen');
set_setting(GWF_ON_SETTING, '1');
$l = gwf_strip_inbound($in);
t($seenStrip() === [$sid(3), $sid(1)], 'Meldung aus GhostStrip: „minderjährig“ blendet sofort aus, andere Gründe nicht');
t($l['halten'] === [$sid(3)] && $l['nie'] === [$sid(2)] && $l['quelle'] === [$sid(2)] && $l['loeschen'] === [] && $l['beweis'] === [], 'Listen: andere Gründe aufbewahren; „minderjährig“ nie eine Kopie, an der Quelle verbergen: ' . json_encode($l));
$ev = gwf_evidence_row('strip', $sid(2));
t($ev && json_decode($ev['files'], true)[0]['sha256'] !== '' && (int)$ev['due'] === 0 && (int)$ev['posted'] > 0 && !str_contains(json_encode($ev), 'Testbeitrag'), 'Nachweis ohne Bild und ohne Text – GhostStrip: keine Frist ab Meldung');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "'")->fetchColumn();
mkdir("$SD/h/m", 0750, true); $fh = str_repeat('c', 32) . '.jpg'; file_put_contents("$SD/h/m/$fh", "\xff\xd8\xff\xe0held");
$held = $sp(2, $B, $now - 20, 'Testbeitrag S2 aufbewahrt'); $held['media'][0]['f'] = $fh; $held['since'] = time();
file_put_contents("$SD/h/index.json", json_encode(['v' => 1, 't' => time(), 'posts' => [$held]])); chmod("$SD/h/index.json", 0640);
$mo = $as($owner);
$mp = gwf_mod_post('strip', $sid(2), $mo);
t($mp['text'] === '' && $mp['media'] === [] && gwf_mod_media($mo, $rid, $fh) === null && gwf_mod_media($mo, $rid, $f1) === null, '„minderjährig“: nie eine Kopie zeigen, auch wenn noch eine daliegt');
gwf_decide($as($owner), $rid, 'show');
gwf_strip_inbound($in);
t(in_array($sid(2), $seenStrip(), true) && !gwf_evidence_row('strip', $sid(2)) && (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE src = 'strip' AND status = 'open' AND ref = '" . $sid(2) . "'")->fetchColumn() === 0, 'falscher Alarm: Regel endet; dieselbe Meldung dort kommt nicht wieder');
// selbst gelöscht (anderer Grund): aufbewahrte Kopie nur für die Moderation
gwf_report($as($A), 'strip', $sid(2), 'other'); $ix([$SP[1]]);
$mp = gwf_mod_post('strip', $sid(2), $as($owner));
t(!$mp['exists'] && $mp['text'] === 'Testbeitrag S2 aufbewahrt' && $mp['media'] === [$fh], 'Zentrale: gelöschter gemeldeter Beitrag mit Inhalt und Bild');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "' AND status = 'open'")->fetchColumn();
$img = gwf_mod_media($as($owner), $rid, $fh);
t($img !== null && $img[1] === "\xff\xd8\xff\xe0held" && gwf_mod_media($as($A), $rid, $fh) === null, 'Bild der Kopie nur für die 18+-Moderation');
t(!in_array($sid(2), $seenStrip(), true) && strip_media_file(strip_visible_posts(), $fh) === null, 'die Kopie erscheint weder in der Ansicht noch in GhostStrip');
$held['since'] = time() - 91 * 86400; file_put_contents("$SD/h/index.json", json_encode(['v' => 1, 't' => time(), 'posts' => [$held]]));
t(strip_held_posts() === [], 'älter als 90 Tage: nicht mehr lesbar');
$db->exec("UPDATE gwf_reports SET created = created - " . (GWF_EVIDENCE_SECONDS + 10) . " WHERE ref = '" . $sid(3) . "'");
t(!in_array($sid(3), gwf_strip_lists()['halten'], true), 'Aufbewahrung endet 90 Tage nach der letzten Meldung');

// ---------- Meldungen ohne Zuordnung (B4) ----------
$wipe(); $ix([$SP[1], $sp(2, $B, $now - 20, 'Testbeitrag S2'), $sp(3, $B, $now - 10, 'Testbeitrag S3')]);
$anon = fn(int $rid, int $i, string $type = 'underage') => ['rid' => $rid, 'id' => $sid($i), 'sub' => (string)$B, 'type' => $type, 'reporter' => ''];
for ($k = 1; $k <= GWF_REPORT_INSTANT_DAY + 3; $k++) gwf_strip_inbound(['reports' => [['rid' => $k, 'id' => sprintf('%024x', 500 + $k), 'sub' => (string)$B, 'type' => 'underage', 'reporter' => '']]]);
t((int)$db->query('SELECT COUNT(*) FROM gwf_reports WHERE instant = 1')->fetchColumn() === GWF_REPORT_INSTANT_DAY + 3, 'ohne Zuordnung: nicht wie eine einzige Person gebremst');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . sprintf('%024x', 501) . "'")->fetchColumn();
gwf_decide($as($owner), $rid, 'show');
gwf_strip_inbound(['reports' => [['rid' => 99, 'id' => sprintf('%024x', 501), 'sub' => (string)$B, 'type' => 'underage', 'reporter' => '']]]);
t(isset(gwf_hidden_set('strip', true)[sprintf('%024x', 501)]), 'ohne Zuordnung: eine frühere Entscheidung bremst die nächste Meldung nicht');
gwf_strip_inbound(['reports' => [['rid' => 99, 'id' => sprintf('%024x', 777), 'sub' => (string)$B, 'type' => 'underage', 'reporter' => '']]]);
t((int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE ref = '" . sprintf('%024x', 777) . "'")->fetchColumn() === 1, 'gleiche Nummer dort, anderer Beitrag (neu aufgesetzt): wird aufgenommen');

// ---------- „minderjährig“: Frist, Hinweis, Behörde (B1) ----------
$wipe(); $db->exec('DELETE FROM inbox_mail');
$conf = fn(string $src, string $ref) => gwf_confirm($as($owner), (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = '$src' AND ref = '$ref' AND status = 'open' AND reason = 'minor'")->fetchColumn());
$mk18 = function (string $text) use ($post, $media, $vB, $now): array { $m = $media($vB); return [$post($vB, $text, $now - 5, [$m]), $m]; };
gwf_share_set($as($B), 'comm', true, true);
[$K, $km] = $mk18('Testbeitrag FALL');
$sha = hash_file('sha256', nc_dir() . '/' . $km . '.bin');
gwf_report($as($A), 'comm', $K, 'minor');
$ev = gwf_evidence_row('comm', $K);
t($ev && json_decode($ev['files'], true)[0] === ['sha256' => $sha, 'type' => 'image/gif', 'size' => filesize(nc_dir() . '/' . $km . '.bin')] && gwf_media($as($A), $km) === null, 'Community: Nachweis mit SHA-256, Typ, Größe; Bild sofort gesperrt');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '$K' AND src = 'comm'")->fetchColumn();
$h = admin_gwf_html($as($owner));
t(str_contains($h, e(GWF_MINOR_STEPS)) && str_contains($h, $sha) && str_contains($h, 'name="case"') && str_contains($h, 'Inhalt öffnen') && !str_contains($h, 'Testbeitrag FALL'), 'Zentrale: Anleitung, Nachweis, Aktenzeichen; Text erst auf Öffnen');
$views = fn() => (int)$db->query("SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = '18+-Meldung: Inhalt angesehen'")->fetchColumn();
$v0 = $views(); $h = admin_gwf_html($as($owner), 0, $rid);
t(str_contains($h, 'Testbeitrag FALL') && $views() === $v0 + 1, 'Öffnen zeigt den Text und steht im 18+-Protokoll');
$mails = fn() => (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn();
gwf_urgent_send(); $n0 = $mails(); gwf_urgent_send();
t($mails() === $n0, 'derselbe Hinweis nicht sofort noch einmal');
$db->exec('UPDATE gwf_notify SET at = at - 86401 WHERE at > 0'); gwf_urgent_send();
t($mails() > $n0, 'unentschieden: nach einem Tag wieder ein dringender Hinweis');
t(gwf_minor_expire(time()) === 0 && is_file(nc_dir() . '/' . $km . '.bin'), 'vor der Frist bleibt das Original');
t(gwf_minor_expire(time() + 400 * 86400) === 0 && is_file(nc_dir() . '/' . $km . '.bin'), 'ohne Bestätigung nie eine Löschung');
gwf_confirm($as($owner), $rid);
t(gwf_minor_expire(time() + GWF_MINOR_DAYS * 86400 + 5) === 1 && !is_file(nc_dir() . '/' . $km . '.bin') && (string)nc_post_row((int)$K)['text'] === '' && gwf_evidence_row('comm', $K)['files'] !== '[]', 'nach ' . GWF_MINOR_DAYS . ' Tagen: Original weg, Nachweis bleibt');
// Behörde verständigt: versiegelt, Löschung angehalten
$kp = sodium_crypto_box_keypair(); file_put_contents("$tmp/beweis.pub", base64_encode(sodium_crypto_box_publickey($kp)) . "\n"); putenv("GN_BEWEIS_PUB=$tmp/beweis.pub");
[$K2, $k2m] = $mk18('Testbeitrag BEHOERDE'); $bytes = file_get_contents(nc_dir() . '/' . $k2m . '.bin');
gwf_report($as($A), 'comm', $K2, 'minor');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '$K2'")->fetchColumn();
t(throws(fn() => gwf_authority($as($A), $rid, true, 'x')), 'nur die 18+-Moderation');
gwf_authority($as($owner), $rid, true, 'AZ 12/34 <b>');
$sealed = gwf_seal_file((int)$K2);
$open = json_decode((string)sodium_crypto_box_seal_open((string)file_get_contents($sealed), $kp), true);
t(!is_file(nc_dir() . '/' . $k2m . '.bin') && (string)nc_post_row((int)$K2)['text'] === '' && !str_contains((string)file_get_contents($sealed), 'BEHOERDE') && $open['text'] === 'Testbeitrag BEHOERDE' && base64_decode($open['files'][0]['data']) === $bytes, 'Original nur noch mit dem privaten Schlüssel (root) lesbar');
t(gwf_evidence_row('comm', $K2)['case_no'] === 'AZ 12/34 b' && gwf_minor_expire(time() + 100 * 86400) === 0 && is_file($sealed), 'Aktenzeichen gespeichert, Löschung angehalten');
t(throws(fn() => gwf_decide($as($owner), $rid, 'show'), '/freigeben/') && throws(fn() => gwf_decide($as($owner), $rid, 'delete'), '/freigeben/'), 'solange angehalten: weder wieder zeigen noch löschen');
gwf_decide($as($owner), $rid, 'hide');
t(str_contains(admin_gwf_html($as($owner)), 'Löschung wieder freigeben') && is_file($sealed), 'nach der Entscheidung weiter unter „Behörde verständigt“');
gwf_authority($as($owner), $rid, false);
t(!is_file($sealed) && (int)gwf_evidence_row('comm', $K2)['gone_at'] > 0, 'freigegeben → gelöscht');
// selbst gelöscht: nie länger als bis zur Frist
[$K3, $k3m] = $mk18('Testbeitrag SELBST');
gwf_report($as($A), 'comm', $K3, 'minor'); $conf('comm', $K3);
t(gwf_comm_before_delete((int)$K3, true) === true && is_file(nc_dir() . '/' . $k3m . '.bin'), 'Selbst-Löschen: Original nur bis zur Frist');
gwf_minor_expire(time() + GWF_MINOR_DAYS * 86400 + 5);
t(!is_file(nc_dir() . '/' . $k3m . '.bin'), '… dann weg');
// Meldung ohne sofortige Wirkung (Bremse): keine Frist, aber beim Selbst-Löschen sofort weg
[$K4, $k4m] = $mk18('Testbeitrag BREMSE');
$db->prepare('INSERT INTO gwf_report_block (user_id, by_id, at) VALUES (?, 0, ?)')->execute([$A, time()]);
gwf_report($as($A), 'comm', $K4, 'minor');
t(gwf_evidence_row('comm', $K4) === null && gwf_comm_before_delete((int)$K4, true) === false && !is_file(nc_dir() . '/' . $k4m . '.bin'), 'gebremste Meldung löscht nichts von selbst; selbst gelöscht heißt weg (nie eine Kopie)');
$db->exec('DELETE FROM gwf_report_block');

// ---------- GhostSocials: Meldung dorthin, Nachweis, Löschen (B5) ----------
$wipe(); gwf_share_set($as($B), 'social', true, true); gwf_share_set($as($C), 'social', true, true);
gwf_fork_set(['posts' => $posts, 'files' => [$proof]]); gwf_fork_reset();
gwf_report($as($A), 'social', '1001', 'minor');
$q = array_values(array_filter(gwf_fork_calls(), fn($c) => $c['act'] === 'peer.report'));
t(($q[0]['by'] ?? null) === [(string)$A], 'peer.report nennt, wer gemeldet hat (nur Server zu Server)');
t(count($q) === 1 && $q[0]['id'] === '1001' && $q[0]['hide'] === true && json_decode(gwf_evidence_row('social', '1001')['files'], true) === [$proof] && (int)$db->query('SELECT COUNT(*) FROM gwf_jobs')->fetchColumn() === 0, 'dort verborgen und in der Meldeliste, Prüfsummen als Nachweis');
gwf_fork_reset();
gwf_report($as($A), 'social', '1002', 'other');
$q = array_values(array_filter(gwf_fork_calls(), fn($c) => $c['act'] === 'peer.report'));
t(count($q) === 1 && $q[0]['hide'] === false, 'andere Gründe: nur in die Meldeliste (damit Selbst-Löschen nichts entfernt)');
gwf_fork_set(['mode' => 'down', 'posts' => $posts]);
gwf_job_add('social', '1004', 'report');
t((int)$db->query('SELECT COUNT(*) FROM gwf_jobs')->fetchColumn() === 1, 'nicht erreichbar: Auftrag bleibt');
gwf_fork_set(['posts' => $posts]); $db->exec('UPDATE gwf_jobs SET next_at = 0');
t(gwf_jobs_run(time()) === 1 && (int)$db->query('SELECT COUNT(*) FROM gwf_jobs')->fetchColumn() === 0, 'später nachgeholt');
$conf('social', '1001'); gwf_fork_reset(); gwf_minor_expire(time() + GWF_MINOR_DAYS * 86400 + 5);
$q = array_column(gwf_fork_calls(), 'act');
t(in_array('peer.drop', $q, true) && (int)gwf_evidence_row('social', '1001')['gone_at'] > 0, 'nach der Frist dort endgültig gelöscht');

// ---------- Nachprüfung: dort freigegeben, wieder zeigen, Stufen, Verbleib (N3–N5, N7) ----------
$clean = function () use ($wipe, $db) { $wipe(); $db->exec('DELETE FROM gwf_hidden'); };
$calls = fn(string $act) => array_values(array_filter(gwf_fork_calls(), fn($c) => $c['act'] === $act));
$rid1 = fn(string $ref) => (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '$ref'")->fetchColumn();
$later = fn() => time() + GWF_MINOR_DAYS * 86400 + 5;
$clean(); gwf_fork_set(['posts' => $posts, 'files' => [$proof]]); gwf_fork_reset();
gwf_report($as($A), 'social', '1001', 'consent'); $q = $calls('peer.report');
t(($q[0]['hide'] ?? null) === false && ($q[0]['urgent'] ?? null) === true, '„ohne Einverständnis“: dort nur gemeldet, nicht verborgen');
gwf_report($as($A), 'social', '1002', 'other'); $q = $calls('peer.report');
t($q[1]['hide'] === false && $q[1]['urgent'] === false, '„Sonstiges“: dort normale Meldung, nicht dringend');
// dort freigegeben → keine Löschung nach der Frist
$clean(); gwf_report($as($A), 'social', '1001', 'minor'); $conf('social', '1001');
gwf_fork_set(['posts' => $posts, 'drop' => ['dropped' => false, 'released' => true]]); gwf_fork_reset();
gwf_minor_expire($later()); $ev = gwf_evidence_row('social', '1001');
t((int)$ev['gone_at'] === 0 && (int)$ev['due'] === 0 && (int)$ev['peer_released'] > 0 && $calls('peer.report') === [], 'in GhostSocials freigegeben: nicht erneut verborgen, nicht gelöscht, keine Frist mehr');
gwf_fork_reset(); gwf_minor_expire($later() + 86400);
t($calls('peer.drop') === [] && str_contains(admin_gwf_html($as($owner)), 'In GhostSocials freigegeben am'), 'kein weiterer Versuch; die Zentrale sagt, warum');
// nicht gefunden ist nicht „gelöscht“
$clean(); gwf_fork_set(['posts' => $posts]); gwf_report($as($A), 'social', '1001', 'minor'); $conf('social', '1001');
t(str_contains(admin_gwf_html($as($owner)), 'Dauerhaft ausblenden (Löschung läuft weiter)') && str_contains(admin_gwf_html($as($owner)), 'hält die Löschung nicht an'), 'N9: der Knopf sagt, dass die Löschung weiterläuft');
gwf_fork_set(['posts' => $posts, 'drop' => ['dropped' => false, 'found' => false]]); gwf_minor_expire($later());
$h = admin_gwf_html($as($owner));
t((int)gwf_evidence_row('social', '1001')['missing'] === 1 && str_contains($h, 'nicht mehr vorhanden') && !str_contains($h, 'Original gelöscht am'), 'dort nicht mehr vorhanden: getrennt von „gelöscht“ angezeigt');
// „Wieder zeigen“ ruft dort die Freigabe; Fehler sichtbar, wird nachgeholt
$clean(); gwf_fork_set(['posts' => $posts]); gwf_report($as($A), 'social', '1001', 'minor');
gwf_fork_set(['mode' => 'down', 'posts' => $posts]);
$msg = gwf_decide($as($owner), $rid1('1001'), 'show');
t(str_contains($msg, 'nicht erreichbar') && (int)$db->query("SELECT COUNT(*) FROM gwf_jobs WHERE act = 'release'")->fetchColumn() === 1 && str_contains(admin_gwf_html($as($owner)), 'Freigabe in GhostSocials noch nicht angekommen'), 'Freigabe dort fehlgeschlagen: gemeldet und vorgemerkt');
gwf_fork_set(['posts' => $posts]); gwf_fork_reset(); $db->exec('UPDATE gwf_jobs SET next_at = 0'); gwf_jobs_run(time());
t(count($calls('peer.release')) === 1 && $calls('peer.release')[0]['id'] === '1001' && (int)$db->query('SELECT COUNT(*) FROM gwf_jobs')->fetchColumn() === 0, 'später nachgeholt (peer.release)');
gwf_report($as($B === $A ? $B : $C), 'social', '1001', 'minor');
gwf_fork_set(['posts' => $posts, 'release' => ['released' => false, 'visible' => false, 'reason' => 'moderation']]);
$rid = (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND status = 'open'")->fetchColumn();
t($rid > 0 && str_contains(gwf_decide($as($owner), $rid, 'show'), 'dortige Moderation') && (int)$db->query('SELECT COUNT(*) FROM gwf_jobs')->fetchColumn() === 0, 'von GhostSocials selbst verborgen: Hinweis statt Freigabe');
// „ohne Einverständnis“ wird zu „minderjährig“: erst dann dort verbergen
$clean(); gwf_fork_set(['posts' => $posts]); gwf_report($as($A), 'social', '1001', 'consent'); gwf_fork_reset(); gwf_report_store($A, ['src' => 'social', 'ref' => '1001', 'uid' => $B], 'minor', '');   // schon ausgeblendet: dieselbe Meldung wird umgestuft
t(($calls('peer.report')[0]['hide'] ?? null) === true, 'Umstufung auf „minderjährig“ verbirgt auch dort');

// ---------- „Wieder zeigen“ sagt die Wahrheit über GhostSocials (F1) ----------
foreach ([[['released' => true, 'visible' => true], 'Wird wieder gezeigt.'], [['released' => true, 'visible' => false, 'reason' => 'author'], 'selbst gelöscht'],
    [['released' => true, 'visible' => false, 'reason' => 'gone'], 'gibt es in GhostSocials nicht mehr'], [['released' => false, 'visible' => false, 'reason' => 'moderation'], 'dortige Moderation'],
    [['released' => true], 'meldet die dortige Fassung nicht'], [['released' => false], 'dortige Moderation'], [['released' => true, 'visible' => false, 'reason' => 'moderation'], 'dortige Moderation']] as [$answer, $expect]) {
    $clean(); gwf_fork_set(['posts' => $posts]); gwf_report($as($A), 'social', '1001', 'minor'); gwf_fork_set(['posts' => $posts, 'release' => $answer]);
    $msg = gwf_decide($as($owner), $rid1('1001'), 'show');
    t(str_contains($msg, $expect) && (($answer['visible'] ?? false) || !str_contains($msg, 'Wird wieder gezeigt')), 'Antwort ' . json_encode($answer) . ' → ' . $msg);
}

// ---------- Tagesgrenze bei „minderjährig“: nie verworfen, immer dringend ----------
$clean(); $db->exec('DELETE FROM inbox_mail'); gwf_fork_set(['posts' => $posts]);
$minor = fn(int $by, int $i) => gwf_report_store($by, ['src' => 'comm', 'ref' => (string)(900000 + $i), 'uid' => $B], 'minor', '');
for ($i = 1; $i <= GWF_REPORT_INSTANT_DAY; $i++) $minor($A, $i);
$db->exec('UPDATE gwf_reports SET created = created - 7200'); $db->exec('UPDATE gwf_notify SET at = at - 3600 WHERE at > 0');
$before = gwf_urgent_latest($as($owner)); $mail0 = (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn();
$minor($A, 99);
$row = $db->query("SELECT instant, status FROM gwf_reports WHERE ref = '900099'")->fetch(PDO::FETCH_ASSOC);
t($row && (int)$row['instant'] === 0 && $row['status'] === 'open' && gwf_urgent_latest($as($owner)) > $before && (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn() > $mail0
    && (int)gwf_evidence_row('comm', '900099')['due'] === 0, 'über der Grenze (5 je Person): gespeichert, dringend, Hinweis – nur ohne sofortiges Ausblenden und ohne Frist');
$clean(); $db->exec('DELETE FROM inbox_mail');
for ($i = 1; $i <= GWF_ANON_INSTANT_DAY; $i++) $minor(0, $i);
$db->exec('UPDATE gwf_reports SET created = created - 7200'); $db->exec('UPDATE gwf_notify SET at = at - 3600 WHERE at > 0');
$before = gwf_urgent_latest($as($owner)); $mail0 = (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn();
$minor(0, 99);
t((int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE ref = '900099' AND status = 'open' AND instant = 0")->fetchColumn() === 1 && gwf_urgent_latest($as($owner)) > $before
    && (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn() > $mail0, 'über der Grenze (50 ohne Zuordnung): ebenso');
for ($i = 100; $i < 620; $i++) $db->prepare("INSERT INTO gwf_reports (src, ref, reason, created, status) VALUES ('comm', ?, 'other', ?, 'open')")->execute([(string)(900000 + $i), time()]);
$minor(0, 700);
t(in_array('900700', array_column(gwf_mod_data($as($owner))['open'], 'ref'), true), '… und auch bei über 500 offenen Meldungen in der Liste');
$clean();

// ---------- Server bestätigt Versiegeln und Löschen (N1, N2), selbst aufgehoben (N8), nach Löschung gemeldet ----------
$wipe(); $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_hidden'); $ix([$SP[1], $sp(2, $B, $now - 20, 'Testbeitrag S2'), $sp(3, $B, $now - 10, 'Testbeitrag S3')]);
$ref = $sid(2); $row = fn() => gwf_evidence_row('strip', $ref);
gwf_strip_inbound(['reports' => [['rid' => 1, 'id' => $ref, 'sub' => (string)$B, 'type' => 'underage', 'reporter' => '']]]);
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '$ref'")->fetchColumn();
gwf_authority($as($owner), $rid, true, 'AZ 1');
$h = admin_gwf_html($as($owner));
t((int)$row()['sealed_at'] === 0 && str_contains($h, 'noch nicht versiegelt') && !str_contains($h, 'Original versiegelt'), 'N1: „nur root“ erst, wenn der Server die Ablage bestätigt');
gwf_strip_inbound(['gone' => [$ref], 'sealed' => [$ref]]);
t((int)$row()['sealed_at'] > 0 && (int)$row()['gone_at'] === 0 && str_contains(admin_gwf_html($as($owner)), 'Original versiegelt'), 'versiegelt bestätigt; im Darkroom gelöscht heißt noch nicht gelöscht');
gwf_strip_inbound(['sealed' => []]);
$h = admin_gwf_html($as($owner));
t((int)$row()['sealed_at'] > 0 && str_contains($h, 'Ablage fehlt (zuletzt bestätigt am') && !str_contains($h, 'Original versiegelt'), 'M4: Server meldet keine Ablage mehr (z. B. nach Wiederherstellung): „Ablage fehlt“, nicht „versiegelt“');
gwf_strip_inbound(['sealed' => [$ref]]); $db->exec('UPDATE gwf_evidence SET sealed_at = sealed_at - 90000');
$h = admin_gwf_html($as($owner));
t(str_contains($h, 'versiegelt, zuletzt bestätigt am') && str_contains($h, 'seitdem nicht bestätigt') && !str_contains($h, 'Original versiegelt') && !str_contains($h, 'Ablage fehlt'), 'M4: seit einem Tag ohne Bestätigung: so benannt, nicht „fehlt“');
gwf_strip_inbound(['sealed' => [$ref]]); $db->exec('UPDATE gwf_evidence SET authority_at = authority_at - 100');
$M2 = $mk('m2', $R); $enter($M2); $db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$M2, $mkrole(['admin.access', 'adult.moderate', 'ghost18.use', 'community.use'])]); t(gwf_mod_may($as($M2)), '(Ausgangslage: zweite 18+-Moderation)');
$first = $row();
t(throws(fn() => gwf_authority($as($M2), $rid, true, 'AZ 9'), '/schon vermerkt/') && $row()['authority_at'] === $first['authority_at'] && $row()['authority_by'] === $first['authority_by'] && $row()['case_no'] === 'AZ 1', 'M6: Zeitpunkt, Person und Aktenzeichen bleiben');
gwf_authority($as($owner), $rid, false); $db->exec('UPDATE gwf_evidence SET gone_at = 0');
gwf_authority($as($owner), $rid, true, 'AZ 2');
t((int)$row()['sealed_at'] === 0 && (int)$row()['released_at'] === 0, 'W2: nach der Freigabe erneut „Behörde verständigt“: versiegelt und freigegeben zurückgesetzt');
gwf_strip_inbound(['unbekannt' => [$ref]]);
t((int)$row()['gone_at'] === 0 && str_contains(admin_gwf_html($as($owner)), 'nicht auffindbar'), 'W1: „nicht auffindbar“ steht so da, nie als gelöscht');
gwf_strip_inbound(['sealed' => [$ref]]);
gwf_authority($as($owner), $rid, false);
$l = gwf_strip_lists();
t($l['freigegeben'] === [$ref] && in_array($ref, $l['loeschen'], true) && $l['beweis'] === [], 'N2: freigegeben → eigene Liste, auch die Ablage für root');
gwf_strip_inbound(['gone' => [$ref]]);
t((int)$row()['gone_at'] === 0 && str_contains(admin_gwf_html($as($owner)), 'noch nicht bestätigt'), 'ohne Bestätigung der Ablage steht nicht „gelöscht“ da');
gwf_strip_inbound(['geloescht' => [$ref]]);
t((int)$row()['gone_at'] > 0 && gwf_strip_lists()['freigegeben'] === [], '… erst mit der Bestätigung');
$wipe(); $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_hidden');
gwf_strip_inbound(['reports' => [['rid' => 5, 'id' => $sid(3), 'sub' => (string)$B, 'type' => 'violence', 'reporter' => '', 'gone' => true]]]);
t((int)$db->query('SELECT urgent FROM gwf_reports')->fetchColumn() === 1 && (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn() > 0 && str_contains(admin_gwf_html($as($owner)), 'danach gelöscht'), 'gemeldet und sofort selbst gelöscht: Team bekommt trotzdem den Hinweis');
$wipe(); $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_hidden');
gwf_strip_inbound(['reports' => [['rid' => 6, 'id' => $sid(2), 'sub' => (string)$B, 'type' => 'underage', 'reporter' => '']]]);
$db->exec('UPDATE gwf_notify SET at = at - 3600 WHERE at > 0'); $db->exec('UPDATE gwf_reports SET created = created - 7200'); $n0 = (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn();
gwf_strip_inbound(['reopened' => [$sid(2), $sid(1)]]);
t((int)$db->query('SELECT COUNT(*) FROM gwf_reports WHERE urgent = 1')->fetchColumn() === 1 && (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn() > $n0
    && (int)$db->query('SELECT COUNT(*) FROM gwf_strike')->fetchColumn() === 0 && gwf_share_locked($B) === false, 'N8: Verbergen selbst aufgehoben → dringende Meldung, keine Sperre am Konto; fremde Nummern ignoriert');

// ---------- Ausfall: keine doppelten Aufrufe, Plätze und Bremse (B7) ----------
$wipe(); gwf_fork_set(['mode' => 'down', 'posts' => $posts]); gwf_fork_reset();
gwf_page($as($A)); gwf_page($as($A)); gwf_page($as($A), 'social');
t(count(gwf_fork_calls()) === 1, 'nach einem Fehlschlag eine Pause lang keine weiteren Aufrufe');
gwf_fork_set(['posts' => $posts]); gwf_fork_reset();
$slots = []; for ($k = 0; $k < GWF_SOCIAL_SLOTS; $k++) $slots[] = gwf_peer_slot();
$pg = gwf_page($as($A));
t(gwf_fork_calls() === [] && !in_array('social', $pg['sources'], true) && $pg['why'] === '', 'alle Plätze belegt: ohne diese Quelle, kein Warten');
foreach ($slots as $sl) { flock($sl, LOCK_UN); fclose($sl); }
// feste Uhr: sonst beginnt beim Minutenwechsel mitten in der Schleife ein neues Fenster
$GLOBALS['__g18_now'] = time(); gwf_fork_reset(); for ($k = 0; $k < GWF_SOCIAL_PAGES + 5; $k++) gwf_page($as($A), 'social');
unset($GLOBALS['__g18_now']);
t(count(gwf_fork_calls()) <= GWF_SOCIAL_PAGES, 'Bremse je Person: höchstens ' . GWF_SOCIAL_PAGES . ' je Minute (' . count(gwf_fork_calls()) . ')');
gwf_fork_set(['posts' => $posts]);
$pg = gwf_page($as($A), 'social');
t($pg['items'] !== [], 'danach wieder da');
// ohne „check“ (älterer Stand) oder zu lang: Beitrag wird nicht gezeigt
gwf_fork_set(['posts' => [['check' => null] + $fp(1101, $B, 'ohne Prüftext'), ['check' => str_repeat('x', GWF_CHECK_MAX + 1)] + $fp(1102, $B, 'zu lang'), $fp(1103, $B, 'gut')]]);
t(array_column(gwf_page($as($A), 'social')['items'], 'ref') === ['1103'], 'ohne vollen Text zum Prüfen wird nichts gezeigt');

// ---------- M1: nur Wirksames wirkt an der Quelle ----------
$q = fn() => gwf_strip_lists();
$clean(); $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_report_block');
$ix([$SP[1], $sp(2, $B, $now - 20, 'Testbeitrag S2'), $sp(3, $B, $now - 10, 'Testbeitrag S3')]);
for ($i = 1; $i <= GWF_REPORT_INSTANT_DAY; $i++) gwf_report_store($A, ['src' => 'strip', 'ref' => sprintf('%024x', 4000 + $i), 'uid' => $B], 'minor', '');
$mail0 = gwf_urgent_latest($as($owner));
$db->exec('UPDATE gwf_reports SET created = created - 100');
gwf_report($as($A), 'strip', $sid(2), 'minor');
t(!in_array($sid(2), $q()['quelle'], true) && !in_array($sid(2), $q()['nie'], true) && !in_array($sid(2), $q()['halten'], true) && in_array($sid(2), array_column(gwf_page($as($C), 'strip')['items'], 'ref'), true)
    && gwf_urgent_latest($as($owner)) > $mail0 - 100 && (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE ref = '" . $sid(2) . "' AND by_blocked = 0 AND instant = 0")->fetchColumn() === 1,
    'M1: über der Tagesgrenze weder an der Quelle noch in der Ansicht verborgen, aber dringend beim Team');
t(in_array(sprintf('%024x', 4001), $q()['quelle'], true) && in_array(sprintf('%024x', 4001), $q()['nie'], true), '… eine wirksame Meldung wirkt an der Quelle wie bisher');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "'")->fetchColumn();
gwf_authority($as($owner), $rid, true, 'AZ 7');
t(in_array($sid(2), $q()['quelle'], true) && $q()['beweis'] === [$sid(2)], '… „Behörde verständigt“ wirkt auch bei gebremster Meldung');
$clean();
gwf_report($as($A), 'strip', $sid(3), 'minor');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(3) . "'")->fetchColumn();
gwf_decide($as($owner), $rid, 'show');
gwf_report($as($A), 'strip', $sid(3), 'minor');
t(!in_array($sid(3), $q()['quelle'], true) && !in_array($sid(3), $q()['nie'], true) && !isset(gwf_hidden_set('strip', true)[$sid(3)])
    && (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE ref = '" . $sid(3) . "' AND status = 'open'")->fetchColumn() === 1, 'M1: nach „Wieder zeigen“ löst dieselbe Person nichts erneut aus (Meldung wartet)');

// ---------- M3: Behörde verständigt, aber das Original ist schon weg ----------
$clean(); gwf_report($as($A), 'strip', $sid(2), 'minor');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "'")->fetchColumn();
gwf_authority($as($owner), $rid, true, 'AZ 8');
gwf_strip_inbound(['gone' => [$sid(2)], 'sealed' => []]);
$ev = gwf_evidence_row('strip', $sid(2)); $h = admin_gwf_html($as($owner));
t((int)$ev['gone_at'] > 0 && (int)$ev['missing'] === 1 && str_contains($h, 'Original nicht mehr vorhanden') && !str_contains($h, '· Löschung angehalten') && !str_contains($h, '– Löschung angehalten'), 'M3: ohne Ablage gelöscht: „Original nicht mehr vorhanden“, nie „Löschung angehalten“');
t(throws(fn() => admin_gwf_post('gwf_mod', ['do' => 'authority', 'id' => $rid], $as($owner))) , '… und dann ist nichts mehr anzuhalten');

// ---------- Gesperrte Melder ----------
$blockA = function () use ($db, $A, $owner) { $db->prepare('INSERT OR IGNORE INTO gwf_report_block (user_id, by_id, at) VALUES (?, ?, ?)')->execute([$A, $owner, time()]); };
$mails = fn() => (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn();
$clean(); $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_report_block'); set_setting('er_team', '0'); $blockA();
[$G1, $g1m] = $mk18('Testbeitrag GESPERRT');
$n0 = gwf_open_count($as($owner));
gwf_report($as($A), 'comm', $G1, 'minor'); gwf_report($as($A), 'strip', $sid(2), 'minor');
t((int)$db->query('SELECT COUNT(*) FROM gwf_reports WHERE by_blocked = 1 AND instant = 0')->fetchColumn() === 2 && (int)$db->query('SELECT COUNT(*) FROM gwf_evidence')->fetchColumn() === 0
    && (string)nc_post_row((int)$G1)['status'] === 'visible' && !isset(gwf_hidden_set('comm', true)[$G1]) && is_file(nc_dir() . '/' . $g1m . '.bin'), 'gesperrte Person, „minderjährig“: vermerkt, nichts ausgeblendet, keine Frist');
t(!in_array($sid(2), $q()['quelle'], true) && !in_array($sid(2), $q()['nie'], true) && !in_array($sid(2), $q()['halten'], true), '… nicht in quelle, nie oder halten');
gwf_urgent_send();
t($mails() === 0 && gwf_urgent_latest($as($owner)) === 0 && !gwf_minor_open() && gwf_open_count($as($owner)) === $n0, '… kein dringender Hinweis, nicht mitgezählt');
t(gwf_comm_before_delete((int)$G1, false) === false, '… beim Löschen nichts aufbewahrt');
gwf_report_store($C, ['src' => 'comm', 'ref' => '999001', 'uid' => $B], 'other', ''); gwf_report_store($M2, ['src' => 'comm', 'ref' => '999002', 'uid' => $B], 'consent', '');
$d = gwf_mod_data($as($owner))['open']; $pos = array_flip(array_column($d, 'ref'));
t($pos['999002'] < $pos[$G1] && $pos[$G1] < $pos['999001'] && !$d[$pos[$G1]]['urgent'], 'Reihenfolge: dringende, dann von gesperrter Person, dann der Rest');
$clean(); $blockA(); $db->exec('DELETE FROM inbox_mail');
[$G2, $g2m] = $mk18('Testbeitrag GESPERRT2'); gwf_report($as($A), 'comm', $G2, 'minor');
$h = admin_gwf_html($as($owner));
t(str_contains($h, 'von gesperrter Person gemeldet') && str_contains($h, 'Inhalt öffnen') && !str_contains($h, 'Testbeitrag GESPERRT2'), 'Zentrale: „von gesperrter Person gemeldet“, Inhalt erst auf Öffnen');
$sent = gwf_blocked_send(); $n1 = $mails();
t($sent > 0 && $n1 === $sent, 'ein Sammelhinweis an das Team, auch wenn er_team aus ist');
gwf_report_store($A, ['src' => 'comm', 'ref' => '999003', 'uid' => $B], 'minor', ''); $db->exec('UPDATE gwf_reports SET created = created + 5');
t(gwf_blocked_send() === 0 && $mails() === $n1, 'höchstens einer am Tag');
$db->exec('UPDATE gwf_notify SET blocked_at = blocked_at - 90000 WHERE blocked_at > 0'); $db->exec('UPDATE gwf_reports SET created = ' . (time() - 5));
t(gwf_blocked_send() === $sent, 'am nächsten Tag für Neues wieder');
t(gwf_blocked_send() === 0, '… für schon Gemeldetes nicht');
$clean(); $blockA(); $db->exec('DELETE FROM inbox_mail');
gwf_report_store($A, ['src' => 'comm', 'ref' => '999004', 'uid' => $M2], 'minor', '');
$db->exec('UPDATE gwf_notify SET blocked_at = 0'); gwf_blocked_send();
$to = fn(int $u) => (int)$db->query('SELECT COUNT(*) FROM gwf_notify WHERE user_id = ' . $u . ' AND blocked_at > 0')->fetchColumn();
t($to($M2) === 0 && $to($owner) === 1 && !array_filter(gwf_mod_data($as($M2))['open'], fn($g) => $g['ref'] === '999004'), 'betrifft es die betrachtende Person selbst: kein Hinweis, gar nicht in der Karte');
$clean(); $blockA();
for ($i = 1; $i <= GWF_BLOCKED_OPEN_MAX + 3; $i++) gwf_report_store($A, ['src' => 'comm', 'ref' => (string)(999100 + $i), 'uid' => $B], 'minor', '');
t((int)$db->query('SELECT COUNT(*) FROM gwf_reports WHERE by_blocked = 1')->fetchColumn() === GWF_BLOCKED_OPEN_MAX, 'höchstens ' . GWF_BLOCKED_OPEN_MAX . ' offene je gesperrter Person');
// Pflicht: eine nicht gesperrte Person meldet denselben Beitrag → alles greift sofort
$clean(); $blockA(); $db->exec('DELETE FROM inbox_mail');
[$G3, $g3m] = $mk18('Testbeitrag DANACH');
gwf_report($as($A), 'comm', $G3, 'minor'); gwf_report($as($A), 'strip', $sid(2), 'minor');
gwf_report($as($C), 'comm', $G3, 'minor'); gwf_report($as($C), 'strip', $sid(2), 'minor');
t(isset(gwf_hidden_set('comm', true)[$G3]) && (string)nc_post_row((int)$G3)['status'] === 'hidden' && (int)gwf_evidence_row('comm', $G3)['due'] === 0 && $mails() > 0 && gwf_urgent_latest($as($owner)) > 0
    && in_array($sid(2), $q()['quelle'], true) && in_array($sid(2), $q()['nie'], true) && gwf_open_count($as($owner)) >= 2, 'danach meldet eine nicht gesperrte Person: sofort ausgeblendet, dringend, an der Quelle (Frist erst nach Bestätigen)');
// M2: gesperrte Melder lösen dort nie mehr als eine normale Meldung aus
$clean(); $blockA(); gwf_fork_set(['posts' => $posts]); gwf_fork_reset();
gwf_report($as($A), 'social', '1001', 'minor'); gwf_report($as($A), 'social', '1002', 'consent');
$c = $calls('peer.report');
t(count($c) === 2 && !array_filter($c, fn($x) => $x['hide'] !== false || $x['urgent'] !== false), 'M2: gesperrte Person → dort nur eine normale Meldung');
$clean(); $db->exec('DELETE FROM gwf_report_block');

// ---------- G1: „Verdacht bestätigen“ ----------
require_once $root . '/inc/modules/nexusweb.php'; $W = function (int $uid) use ($as): array { $as($uid); return nxweb_who($uid); };
$clean(); $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_report_block'); $blockA();
[$V1, $v1m] = $mk18('Testbeitrag BESTAETIGEN'); gwf_report($as($A), 'comm', $V1, 'minor');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '$V1'")->fetchColumn();
$h = admin_gwf_html($as($owner));
t(str_contains($h, 'name="do" value="confirm"') && str_contains($h, 'Verdacht bestätigen') && !str_contains($h, 'name="do" value="authority"'), 'G1: Knopf bei einer Meldung ohne Nachweis (Behörde noch nicht möglich)');
$prev = $as($owner); $prev['preview'] = 'Rolle';
t(throws(fn() => gwf_confirm($as($A), $rid)) && throws(fn() => gwf_confirm($as($NG), $rid)) && throws(fn() => gwf_confirm($prev, $rid)) && !gwf_evidence_row('comm', $V1), 'G1: nur die 18+-Moderation, nie in „Ansicht als Rolle“');
$lg = fn() => (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = '18+-Meldung: Verdacht bestätigt'")->fetchColumn();
$l0 = $lg(); admin_gwf_post('gwf_mod', ['do' => 'confirm', 'id' => $rid], $as($owner));
$ev = gwf_evidence_row('comm', $V1);
t($ev && (int)$ev['due'] > time() + (GWF_MINOR_DAYS - 1) * 86400 && isset(gwf_hidden_set('comm', true)[$V1]) && (string)nc_post_row((int)$V1)['status'] === 'hidden' && $lg() === $l0 + 1, 'G1: bestätigt → Nachweis, ausgeblendet, Frist, Protokoll');
$h = admin_gwf_html($as($owner));
t(!str_contains($h, 'name="do" value="confirm"') && str_contains($h, 'name="do" value="authority"') && throws(fn() => gwf_confirm($as($owner), $rid), '/schon/'), '… danach „Behörde verständigt“, kein zweites Bestätigen');
$clean();
for ($i = 1; $i <= GWF_REPORT_INSTANT_DAY; $i++) gwf_report_store($C, ['src' => 'strip', 'ref' => sprintf('%024x', 5000 + $i), 'uid' => $B], 'minor', '');
gwf_report_store($C, ['src' => 'strip', 'ref' => $sid(2), 'uid' => $B], 'minor', '');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "'")->fetchColumn();
t(!in_array($sid(2), gwf_strip_lists()['quelle'], true), '(Ausgangslage: über der Tagesgrenze)'); gwf_confirm($as($owner), $rid);
t(in_array($sid(2), gwf_strip_lists()['quelle'], true) && in_array($sid(2), gwf_strip_lists()['nie'], true) && (int)gwf_evidence_row('strip', $sid(2))['due'] > time(), 'G1: auch bei gebremster Meldung wirkt es (Quelle, Frist)');

// ---------- Selbstlöschung in der Community bei offenem „minderjährig“ ----------
$clean(); $blockA();
[$S1, $s1m] = $mk18('Testbeitrag SELBSTWEG');
$db->prepare('INSERT OR IGNORE INTO gwf_report_block (user_id, by_id, at) VALUES (?, ?, ?)')->execute([$C, $owner, time()]); $db->exec('DELETE FROM gwf_report_block WHERE user_id = ' . $C);
for ($i = 1; $i <= GWF_REPORT_INSTANT_DAY; $i++) gwf_report_store($C, ['src' => 'comm', 'ref' => (string)(990000 + $i), 'uid' => $B], 'minor', '');
gwf_report($as($C), 'comm', $S1, 'minor');
t((int)gwf_evidence_row('comm', $S1)['due'] === 0 && (string)nc_post_row((int)$S1)['status'] === 'visible', '(Ausgangslage: über der Tagesgrenze, noch sichtbar)');
nc_delete($W($B), (int)$S1);
$ev = gwf_evidence_row('comm', $S1);
t((string)nc_post_row((int)$S1)['status'] === 'deleted' && (string)nc_post_row((int)$S1)['text'] !== '' && is_file(nc_dir() . '/' . $s1m . '.bin') && gwf_media($as($C), $s1m) === null && (int)$ev['due'] === 0 && (int)$ev['self_deleted'] === 1,
    'selbst gelöscht: für alle weg, das Original bleibt (Frist erst nach Bestätigen)');
t(str_contains(admin_gwf_html($as($owner)), 'von der Person selbst gelöscht'), '… die Zentrale zeigt das so');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '$S1'")->fetchColumn();
gwf_decide($as($owner), $rid, 'hide');
t(is_file(nc_dir() . '/' . $s1m . '.bin') && gwf_minor_expire(time() + 400 * 86400) === 0 && is_file(nc_dir() . '/' . $s1m . '.bin'), 'ohne Bestätigung löscht auch „dauerhaft ausblenden“ nie etwas');
$conf('comm', $S1);
gwf_minor_expire(time() + GWF_MINOR_DAYS * 86400 + 5);
t(!is_file(nc_dir() . '/' . $s1m . '.bin') && (string)nc_post_row((int)$S1)['text'] === '', 'nach der Frist endgültig weg');
$clean(); $blockA();
[$S2x, $s2m] = $mk18('Testbeitrag SELBSTWEG2'); gwf_report($as($A), 'comm', $S2x, 'minor');
nc_delete($W($B), (int)$S2x);
t(!is_file(nc_dir() . '/' . $s2m . '.bin') && !gwf_evidence_row('comm', $S2x), 'Meldung nur von gesperrter Person: beim Selbst-Löschen sofort weg');
$clean(); $db->exec('DELETE FROM gwf_report_block');

// ---------- offener Verdacht: jedes Löschen wirkt wie Selbst-Löschen, das Original sieht niemand ----------
require_once $root . '/inc/modules/konto_loeschen.php';
$db->exec('DELETE FROM gwf_report_block');
$mw = fn(int $uid) => ['vrc_id' => $vidOf($uid), '_mod' => true, '_nsfw' => true, '_mod18' => true];
$there = fn(string $id, string $m) => (string)nc_post_row((int)$id)['status'] === 'deleted' && (string)nc_post_row((int)$id)['text'] !== '' && is_file(nc_dir() . '/' . $m . '.bin');
$dicht = function (string $id, string $m) use ($as, $owner, $mw, $db): bool {
    $rid = (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE ref = '$id' AND src = 'comm'")->fetchColumn();
    $o = gwf_mod_post('comm', $id, $as($owner));
    return $o['text'] === '' && $o['media'] === [] && gwf_mod_media($as($owner), $rid, $m) === null && throws(fn() => nc_media_get($mw($owner), $m))
        && !str_contains(admin_gwf_html($as($owner), 0, $rid), (string)nc_post_row((int)$id)['text']);
};
$case = function (string $text) use ($clean, $mk18, $as, $A, $db): array {
    $clean(); [$id, $m] = $mk18($text); gwf_report($as($A), 'comm', $id, 'minor');
    return [$id, $m, (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '$id' AND src = 'comm'")->fetchColumn()];
};
$open = fn(string $id) => (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE ref = '$id' AND src = 'comm' AND status = 'open'")->fetchColumn();
[$L1, $l1m, $r1] = $case('Testbeitrag LOESCH-ZENTRALE');
gwf_decide($as($owner), $r1, 'delete');
t($there($L1, $l1m) && $open($L1) === 1 && (int)gwf_evidence_row('comm', $L1)['self_deleted'] === 0 && !(int)gwf_evidence_row('comm', $L1)['gone_at'] && $dicht($L1, $l1m), 'Zentrale löscht: für alle weg, Original bis zur Frist, niemand sieht es, Fall offen');
$h = admin_gwf_html($as($owner));
t(str_contains($h, 'name="do" value="destroy"') && !str_contains($h, 'name="do" value="delete"') && str_contains($h, e(GWF_DESTROY_TEXT)), '… Karte: nur noch „Original jetzt vernichten“ mit eigener Rückfrage');
t(throws(fn() => nc_mod($mw($owner), 'unhide', ['id' => (int)$L1])) && throws(fn() => nc_mod($mw($owner), 'approve', ['id' => (int)$L1])) && throws(fn() => nc_mod($mw($owner), 'media_ok', ['media' => $l1m])) && throws(fn() => nc_mod($mw($owner), 'media_reject', ['media' => $l1m])) && $there($L1, $l1m), '… über die Community weder wieder sichtbar noch das Bild freigeben oder wegwerfen');
$conf('comm', $L1);
t(gwf_minor_expire(time() + GWF_MINOR_DAYS * 86400 + 5) >= 1 && !is_file(nc_dir() . '/' . $l1m . '.bin') && (string)nc_post_row((int)$L1)['text'] === '', '… nach der Frist endgültig weg');
[$L2, $l2m, $r2] = $case('Testbeitrag LOESCH-MODERATION');
nc_mod($mw($A), 'delete', ['id' => (int)$L2]);   // die meldende Person moderiert selbst: ihr Löschen ist kein Selbst-Löschen der Urheber:in
t($there($L2, $l2m) && $open($L2) === 1 && (int)gwf_evidence_row('comm', $L2)['self_deleted'] === 0 && $dicht($L2, $l2m), 'Community-Moderation löscht (auch die Melderin selbst): aufbewahrt, offen, nicht „selbst gelöscht“');
[$L3, $l3m, $r3] = $case('Testbeitrag LOESCH-SELBST');
nc_report($mw($C), (int)$L3, 'Testmeldung'); nc_delete($W($B), (int)$L3);
$q3 = nc_mod_queue($mw($owner));
t($there($L3, $l3m) && (int)gwf_evidence_row('comm', $L3)['self_deleted'] === 1 && $dicht($L3, $l3m) && !str_contains(json_encode($q3), 'LOESCH-SELBST'), 'selbst gelöscht: vermerkt, auch die Community-Warteschlange zeigt den Text nicht');
[$L4, $l4m, $r4] = $case('Testbeitrag LOESCH-KONTO');
kl_community(['cids' => [$vB], 'uid' => $B]);
t($there($L4, $l4m) && (string)nc_post_row((int)$L4)['author'] === '' && $dicht($L4, $l4m), 'Konto-Löschen: ohne Autor, Original bis zur Frist');
// sofort vernichten
[$L5, $l5m, $r5] = $case('Testbeitrag VERNICHTEN');
t(throws(fn() => gwf_destroy_now($as($owner), $r5, ''), '/Prüfsumme/') && throws(fn() => admin_gwf_post('gwf_mod', ['do' => 'destroy', 'id' => $r5, 'confirm' => '1'], $as($owner)), '/Prüfsumme/') && is_file(nc_dir() . '/' . $l5m . '.bin'), 'Vernichten nur mit der ausdrücklichen Bestätigung (vom Server verlangt)');
t(throws(fn() => gwf_destroy_now($as($A), $r5, GWF_DESTROY_CONFIRM)), '… nur die 18+-Moderation');
$before = (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = '18+-Meldung: Original sofort vernichtet, Behörde nicht verständigt'")->fetchColumn();
admin_gwf_post('gwf_mod', ['do' => 'destroy', 'id' => $r5, 'confirm' => GWF_DESTROY_CONFIRM, 'stand' => gwf_case_state('comm', $L5)], $as($owner));
$ev = gwf_evidence_row('comm', $L5);
t(!is_file(nc_dir() . '/' . $l5m . '.bin') && (string)nc_post_row((int)$L5)['text'] === '' && (int)$ev['gone_at'] > 0 && $ev['files'] !== '[]' && $open($L5) === 0
    && (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = '18+-Meldung: Original sofort vernichtet, Behörde nicht verständigt'")->fetchColumn() === $before + 1, '… weg bis auf die Prüfsumme, Meldung erledigt, protokolliert');
[$L6, $l6m, $r6] = $case('Testbeitrag BEHOERDE2');
gwf_authority($as($owner), $r6, true, 'AZ 6');
t(throws(fn() => gwf_destroy_now($as($owner), $r6, GWF_DESTROY_CONFIRM), '/Behörde/'), 'Behörde verständigt: kein Vernichten');
nc_delete($mw($A), (int)$L6);
t((string)nc_post_row((int)$L6)['status'] === 'deleted' && !(int)gwf_evidence_row('comm', $L6)['gone_at'], '… und Löschen durch die Moderation vernichtet nichts');
gwf_authority($as($owner), $r6, false);
// Protokoll: Zeilen zu eigenen Beiträgen fehlen der betroffenen Person
$clean(); $enter($M2); gwf_share_set($as($M2), 'comm', true, true); $vm2 = $vidOf($M2); $pm = $media($vm2); $P = $post($vm2, 'Testbeitrag PROTOKOLL', $now - 4, [$pm]);
gwf_report($as($A), 'comm', $P, 'consent');
nw_log($vidOf($A), 'Mod: Beitrag ausgeblendet', $vm2, '#' . $P . ' – freie Notiz GEHEIM1');
nw_log($vidOf($A), 'Mod: Beitrag – Notiz zur Sperre', $vm2, '#' . $P . ' – freie Notiz GEHEIM2');
nw_log($vidOf($A), 'Mod: Bild abgelehnt', $vm2, $pm);
$as($M2); $mine = json_encode(nc_mod_queue($mw($M2))['log'], JSON_UNESCAPED_UNICODE);
$as($owner); $all = json_encode(nc_mod_queue($mw($owner))['log'], JSON_UNESCAPED_UNICODE);
t(!str_contains($mine, 'GEHEIM') && !str_contains($mine, $pm) && str_contains($all, 'GEHEIM1') && str_contains($all, 'GEHEIM2') && str_contains($all, $pm), 'Protokoll: eigene Fälle samt Notiz fehlen der betroffenen Person, Besitzerin sieht alles');
$as($M2); t(!str_contains(json_encode(nw_admin_data(true)['log'], JSON_UNESCAPED_UNICODE), 'GEHEIM'), '… auch im Protokoll der Warnliste');
$clean(); $db->exec('DELETE FROM gwf_report_block');

// ---------- GhostSocials erfährt „Behörde verständigt“ (und die Freigabe davon) ----------
$clean(); gwf_fork_set(['posts' => $posts, 'files' => [$proof]]); gwf_report($as($C), 'social', '1002', 'minor');
$rid = (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '1002'")->fetchColumn();
gwf_fork_reset(); gwf_authority($as($owner), $rid, true, 'AZ 9'); gwf_jobs_run(time());
$a = array_values($calls('peer.authority'));
t(count($a) === 1 && $a[0]['id'] === '1002' && $a[0]['on'] === true, 'peer.authority: an');
gwf_fork_reset(); gwf_authority($as($owner), $rid, false); gwf_jobs_run(time());
$a = array_values($calls('peer.authority'));
t(count($a) === 1 && $a[0]['on'] === false, 'peer.authority: aufgehoben');
$clean();

// ---------- Markierung für GhostSocials, Behörden-Abgleich, Wiederholung nach Freigabe ----------
$clean(); $db->exec('DELETE FROM gwf_released'); gwf_fork_set(['posts' => $posts, 'files' => [$proof]]); gwf_fork_reset();
gwf_report($as($A), 'social', '1001', 'consent'); t(($calls('peer.report')[0]['minor'] ?? null) === false, '„ohne Einverständnis“: nicht als „minderjährig“ markiert');
for ($i = 1; $i <= GWF_REPORT_INSTANT_DAY; $i++) gwf_report_store($C, ['src' => 'strip', 'ref' => sprintf('%024x', 7000 + $i), 'uid' => $B], 'minor', '');
gwf_fork_reset(); gwf_report($as($C), 'social', '1002', 'minor'); $q = $calls('peer.report');
t(($q[0]['minor'] ?? null) === true && $q[0]['hide'] === false, '„minderjährig“ über der Tagesgrenze: nicht verborgen, aber ausdrücklich mitgeschickt');
$rid = (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '1002'")->fetchColumn();
gwf_confirm($as($owner), $rid); gwf_authority($as($owner), $rid, true, 'AZ 7'); gwf_jobs_run(time());
set_setting('gwf_authority_sync', '0'); gwf_fork_reset(); t(gwf_authority_sync(time()) === 1 && gwf_jobs_run(time()) >= 0 && ($calls('peer.authority')[0]['on'] ?? null) === true && gwf_authority_sync(time()) === 0, 'Behörden-Vermerk wird einmal am Tag abgeglichen');
gwf_authority($as($owner), $rid, false);
$clean(); $db->exec('DELETE FROM gwf_released'); gwf_report($as($A), 'social', '1001', 'minor'); gwf_decide($as($owner), (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '1001'")->fetchColumn(), 'show');
gwf_fork_reset(); gwf_report($as($C), 'social', '1001', 'minor'); $q = $calls('peer.report');
t(($q[0]['hide'] ?? null) === false && !isset(gwf_hidden_set('social', true)['1001']), 'GhostSocials: nach der Freigabe blendet eine weitere Meldung nicht erneut aus');
$clean(); $db->exec('DELETE FROM gwf_released');

// ---------- GhostStrip wie die anderen; „unverändert“ bei GhostSocials; Alt-Fristen; Texte; überfällig ----------
$clean(); $db->exec('DELETE FROM gwf_released'); $ix([$SP[1], $sp(2, $B, $now - 20, 'Testbeitrag S2')]);
gwf_report($as($A), 'strip', $sid(2), 'minor'); $rid = (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'strip' AND ref = '" . $sid(2) . "'")->fetchColumn();
t((int)gwf_evidence_row('strip', $sid(2))['due'] === 0 && in_array($sid(2), gwf_strip_lists()['quelle'], true) && !in_array($sid(2), gwf_strip_lists()['loeschen'], true) && gwf_minor_expire(time() + 400 * 86400) === 0, 'GhostStrip: an der Quelle verborgen, ohne Bestätigung nie gelöscht');
t(str_contains(gwf_decide($as($owner), $rid, 'hide'), 'noch nicht entschieden'), '… „ausblenden“ erledigt den Fall nicht');
t(!gwf_overdue('strip', $sid(2)) && !gwf_overdue_open($as($owner)), 'neuer Fall: nicht überfällig');
$db->exec("UPDATE gwf_reports SET created = created - 40 * 86400 WHERE src = 'strip'"); $db->exec("UPDATE gwf_evidence SET reported = reported - 40 * 86400 WHERE src = 'strip'");
[$U1] = $mk18('Testbeitrag NEUER'); gwf_report($as($C), 'comm', $U1, 'minor');
$h = admin_gwf_html($as($owner));
t(gwf_overdue('strip', $sid(2)) && gwf_mod_data($as($owner))['open'][0]['src'] === 'strip' && str_contains($h, 'Überfällig · ') && substr_count($h, 'Überfällig · ') === 1, 'nach 30 Tagen: oben und als „überfällig“');
$db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_notify'); gwf_urgent_send();
$txt = (string)json_encode(inbox_get($owner, (int)(inbox_list($owner, 5)[0]['id'] ?? 0)), JSON_UNESCAPED_UNICODE);
t(str_contains($txt, 'Überfälliges') && !str_contains($txt, 'Testbeitrag') && !str_contains($txt, 'minderj'), '… die tägliche Erinnerung sagt es, neutral');
t(gwf_minor_expire(time() + 400 * 86400) === 0, '… und gelöscht wird trotzdem nichts');
gwf_confirm($as($owner), $rid); t(!gwf_overdue('strip', $sid(2)) && (int)gwf_evidence_row('strip', $sid(2))['due'] > time(), 'bestätigt: Frist läuft, nicht mehr überfällig');
// S2: Löschen in der Zentrale verspricht ohne Bestätigung keine Frist
$clean(); [$D1] = $mk18('Testbeitrag OHNEFRIST'); gwf_report($as($A), 'comm', $D1, 'minor');
$m = gwf_decide($as($owner), (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'comm' AND ref = '$D1'")->fetchColumn(), 'delete');
t(str_contains($m, 'noch nicht bestätigt') && !str_contains($m, 'Frist'), 'Meldungstext ohne Versprechen einer Frist');
// S1: Fristen aus früheren Ständen ohne Bestätigung anhalten
$clean(); [$O1] = $mk18('Testbeitrag ALTFRIST'); gwf_report($as($A), 'comm', $O1, 'minor');
[$O2] = $mk18('Testbeitrag ALTFRIST2'); gwf_report($as($C), 'comm', $O2, 'minor');
$db->exec("UPDATE gwf_evidence SET due = 12345"); $db->exec("UPDATE gwf_evidence SET authority_at = 999 WHERE ref = '$O2'");
$db->exec('DROP TABLE gwf_released'); set_setting('gwf_schema', '10');
$mig = $tmp . '/mig.php'; file_put_contents($mig, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(' . var_export(json_encode($GLOBALS['__db_cfg'] ?? null), true) . ', true); if ($c) $GLOBALS["__db_cfg"] = $c; require ' . var_export($root . '/inc/core/pages.php', true) . '; require ' . var_export($root . '/inc/modules/gwfeed.php', true) . '; gwf_schema(); echo setting("gwf_schema", "0");');
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($mig));
t($out === '12' && (int)gwf_evidence_row('comm', $O1)['due'] === 0 && (int)gwf_evidence_row('comm', $O2)['due'] === 12345, 'Stand 11: unbestätigte Fristen auf 0, mit Behördenvermerk unverändert');
// M1: „unverändert“ aus ungekürztem, unmaskiertem Text und Bild-Nummern
$p = fn(string $check, array $ids, array $more = []) => $more + ['id' => '1001', 'sub' => (string)$B, 'at' => 1, 'user' => 'konto', 'name' => 'n', 'text' => mb_substr($check, 0, 1000), 'check' => $check,
    'media' => array_map(fn($i) => ['path' => '/gn/m/' . $i . '/f/small/1700000000/7/' . str_repeat('A', 43)], $ids), 'video' => false, 'edited_at' => null];
$fp = fn(array $x) => gwf_social_fp(gwf_peer_item($x, [(string)$B]));
$long = str_repeat('a ', 700);
t($fp($p($long, [1, 2])) !== '' && $fp($p($long, [1, 2])) === $fp(['media' => $p($long, [1, 2])['media']] + $p($long, [1, 2])), 'gleicher Stand, gleicher Wert');
t($fp($p($long, [1, 2])) !== $fp($p($long . 'x', [1, 2])) && $fp($p($long, [1, 2])) !== $fp($p($long, [1, 3])) && $fp($p($long, [1, 2])) !== $fp($p($long, [1])), 'Änderung hinter der gekürzten Anzeige oder ein Bildtausch zählt');
t($fp($p('hallo @jemand', [1])) === gwf_fingerprint('social', '1001', gwf_peer_item($p('hallo @jemand', [1]), [(string)$B])), 'mit @Erwähnung derselbe Text auf beiden Seiten');
t($fp($p('t', [1], ['video' => true])) === '' && gwf_social_fp(['check' => 't']) === '' && $fp(['media' => [['path' => '/x.png']]] + $p('t', [1])) === '', 'fehlende Angaben: zählt als geändert');
$clean(); $db->exec('DELETE FROM gwf_released');

// ---------- Vergleichswert: ab vier Bildern nie; bei GhostSocials erst nach der Freigabe dort ----------
t($fp($p('t', [1, 2, 3])) !== '' && $fp($p('t', [1, 2, 3, 4])) === '', 'ab vier gelieferten Bildern: zählt als geändert');
$val = fn() => (string)$db->query("SELECT fp FROM gwf_released WHERE src = 'social' AND ref = '1001'")->fetchColumn();
$show = function () use ($clean, $db, $as, $A, $owner, $posts): string {
    $clean(); $db->exec('DELETE FROM gwf_released'); gwf_fork_set(['posts' => $posts]); gwf_report($as($A), 'social', '1001', 'minor');
    return (string)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '1001'")->fetchColumn();
};
$rid = (int)$show(); gwf_fork_reset(); gwf_decide($as($owner), $rid, 'show');
$acts = array_column(gwf_fork_calls(), 'act');
t($val() !== '' && array_search('peer.release', $acts, true) !== false && array_search('peer.list', $acts, true) > array_search('peer.release', $acts, true), 'erst freigeben, dann den Stand holen und merken');
// nur der sofortige Abruf zählt: danach wird nichts nachgeholt
$edit = array_map(fn($x) => $x['id'] === '1001' ? ['check' => ($x['check'] ?? $x['text']) . ' neu', 'text' => $x['text'] . ' neu'] + $x : $x, $posts);
$hides = function () use ($as, $SU, $calls): bool {   // eine neue Meldung „minderjährig“ blendet wieder aus
    gwf_fork_reset(); gwf_report($as($SU), 'social', '1001', 'minor'); $q = $calls('peer.report');
    return ($q[0]['hide'] ?? null) === true && isset(gwf_hidden_set('social', true)['1001']);
};
require_once __DIR__ . '/../../inc/core/tasks.php';
$takt = function () use ($db): void { set_setting('gwf_peer_down', '0'); $db->exec('UPDATE gwf_jobs SET next_at = 0'); task_run('teamhinweis'); };
$rid = (int)$show(); gwf_fork_set(['posts' => []]); gwf_decide($as($owner), $rid, 'show');
t($val() === '', '(a) Abruf ohne Ergebnis: kein Wert');
gwf_fork_set(['posts' => $edit]); gwf_report($as($C), 'social', '1001', 'other'); $takt();
t($val() === '' && $hides(), '(a) bearbeitet, harmlose Zweitmeldung, Takt: kein Wert, eine neue Meldung blendet aus');
// erste Meldung ohne Ausblenden, sonst sähe dieselbe Person den Beitrag nicht mehr
$clean(); $db->exec('DELETE FROM gwf_released'); gwf_fork_set(['posts' => $posts]); gwf_report($as($A), 'social', '1001', 'other');
$rid = (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '1001'")->fetchColumn();
gwf_fork_set(['posts' => $edit]); gwf_report($as($A), 'social', '1001', 'minor'); gwf_decide($as($owner), $rid, 'show');
t($val() === '' && $hides(), '(b) dieselbe Person meldet nach einer Bearbeitung erneut: kein Wert, eine neue Meldung blendet aus');
$rid = (int)$show(); gwf_fork_set(['posts' => $edit]); gwf_decide($as($owner), $rid, 'show'); gwf_fork_set(['posts' => $posts]); $takt();
t($val() === '' && $hides(), '(c) während der Entscheidung getauscht und zurück: kein Wert, eine neue Meldung blendet aus');
$rid = (int)$show(); gwf_fork_set(['mode' => 'down', 'posts' => $posts]); gwf_decide($as($owner), $rid, 'show'); gwf_fork_set(['posts' => $posts]); $takt();
t($val() === '', 'nicht erreichbar: bleibt leer, auch im Takt');
$rid = (int)$show(); gwf_fork_set(['posts' => $posts]); gwf_report($as($A), 'social', '1001', 'minor'); gwf_decide($as($owner), $rid, 'show');
t($val() !== '' && !$hides(), 'unverändert erneut gemeldet: Wert gemerkt, keine erneute Ausblendung');
t((int)$db->query("SELECT viewer FROM gwf_released WHERE ref = '1001'")->fetchColumn() === 0, 'wer entschieden hat, steht nicht in der Tabelle');
gwf_cleanup(time() + GWF_KEEP_SECONDS + 60);
t((int)$db->query('SELECT COUNT(*) FROM gwf_released')->fetchColumn() === 0, 'nach einem Jahr entfernt');
$clean(); $db->exec('DELETE FROM gwf_released');
// Stand 11 → 12: eine bestätigte, laufende Frist bleibt
[$O3] = $mk18('Testbeitrag LAUFEND'); gwf_report($as($A), 'comm', $O3, 'minor'); $conf('comm', $O3); $due = (int)gwf_evidence_row('comm', $O3)['due'];
set_setting('gwf_schema', '11'); $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($mig));
t($due > 0 && $out === '12' && (int)gwf_evidence_row('comm', $O3)['due'] === $due, 'Stand 11 → 12 hält keine bestätigte Frist an');
$clean();

// ---------- Bearbeitungszeit: Hin- und Zurücktauschen gilt nie als freigegeben ----------
$old = $p('t', [1]); unset($old['edited_at']);
t($fp($old) === '' && $fp($p('t', [1], ['edited_at' => 'gestern'])) === '', 'Feld fehlt oder ungültig: kein Vergleichswert');
t($fp($p('t', [1])) !== '' && $fp($p('t', [1], ['edited_at' => 500])) !== '' && $fp($p('t', [1])) !== $fp($p('t', [1], ['edited_at' => 500])), 'nie bearbeitet ist gültig; dieselben Inhalte nach einer Bearbeitung sind ein anderer Stand');
$back = array_map(fn($x) => $x['id'] === '1001' ? ['edited_at' => 1700000000] + $x : $x, $posts);   // getauscht und zurück: gleicher Inhalt, neue Zeit
$rid = (int)$show(); gwf_fork_set(['posts' => $back]); gwf_decide($as($owner), $rid, 'show');
t($val() === '' && $hides(), 'während der Prüfung getauscht und zurück: nicht freigegeben, eine neue Meldung blendet aus');
$rid = (int)$show(); gwf_decide($as($owner), $rid, 'show'); gwf_fork_set(['posts' => $back]);
t($val() !== '' && $hides(), 'nach der Freigabe getauscht und zurück: eine neue Meldung blendet aus');

// ---------- Karte: Prüfsumme, „last“, Bearbeitung ----------
$decide = fn(string $do, int $id, array $g) => admin_gwf_post('gwf_mod', ['do' => $do, 'id' => $id, 'seen' => $g['last'] ?? 0, 'stand' => $g['stand'] ?? ''], $as($owner));
$card = function (string $ref) use ($as, $owner): array { foreach (gwf_mod_data($as($owner))['open'] as $g) if ($g['src'] === 'comm' && $g['ref'] === $ref) return $g; return []; };
$stale = fn(callable $f) => throws($f, '/Seit dem Öffnen hat sich etwas geändert/');
$open = fn(string $ref) => (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE src = 'comm' AND ref = '$ref' AND status = 'open'")->fetchColumn();
$clean(); [$O4] = $mk18('Testbeitrag ZWEI'); gwf_report($as($A), 'comm', $O4, 'other'); gwf_report($as($C), 'comm', $O4, 'minor');
$g = $card($O4);
t($g['last'] === (int)$db->query("SELECT MAX(id) FROM gwf_reports WHERE src = 'comm' AND ref = '$O4'")->fetchColumn(), '„Sonstiges“, danach „minderjährig“: angezeigt ist die höchste Meldungsnummer');
$decide('show', $g['id'], $g);
t($open($O4) === 0, '… und „Wieder zeigen“ geht nach dem Laden durch');
$clean(); [$O5] = $mk18('Testbeitrag HOCH'); gwf_report($as($A), 'comm', $O5, 'other'); $g = $card($O5); gwf_report($as($A), 'comm', $O5, 'minor');
t($card($O5)['last'] === $g['last'] && $stale(fn() => $decide('show', $g['id'], $g)) && $stale(fn() => $decide('delete', $g['id'], $g)) && $open($O5) === 1,
    'von derselben Person hochgestuft (keine neue Nummer): die alte Karte gibt nichts frei und löscht nichts');
t($stale(fn() => $decide('show', $g['id'], [])), 'ohne Prüfsumme wird nichts entschieden');
admin_gwf_post('gwf_mod', ['do' => 'confirm', 'id' => $g['id']], $as($owner));
t((int)gwf_evidence_row('comm', $O5)['due'] > 0, '„Verdacht bestätigen“ scheitert nicht an einer veralteten Karte');
t($stale(fn() => admin_gwf_post('gwf_mod', ['do' => 'destroy', 'id' => $g['id'], 'confirm' => GWF_DESTROY_CONFIRM, 'stand' => $g['stand']], $as($owner))), '… vernichtet wird mit ihr aber nichts');
$clean(); [$O6] = $mk18('Testbeitrag EDIT'); gwf_report($as($A), 'comm', $O6, 'other'); $g = $card($O6);
t(!str_contains(admin_gwf_html($as($owner)), 'nach der Meldung bearbeitet'), 'unbearbeitet: kein Vermerk');
$cdb->prepare('UPDATE comm_posts SET text = ?, edited = ? WHERE id = ?')->execute(['anders', time() + 5, (int)$O6]);
t($stale(fn() => $decide('show', $g['id'], $g)) && $open($O6) === 1, 'ohne neue Meldung bearbeitet: die alte Karte gibt nicht frei');
$h = admin_gwf_html($as($owner));
t(str_contains($h, 'nach der Meldung bearbeitet') && str_contains($h, 'name="stand" value="' . $card($O6)['stand'] . '"'), 'Karte: Vermerk und neue Prüfsumme');
$decide('hide', $g['id'], $card($O6));
$x = current(array_filter(gwf_mod_data($as($owner))['hidden'], fn($x) => $x['src'] === 'comm' && $x['ref'] === $O6));
t($stale(fn() => $decide('show', $x['id'], [])) && $decide('show', $x['id'], $x) !== '', '„Wieder zeigen“ bei dauerhaft Ausgeblendetem: ebenfalls nur mit Prüfsumme');
$clean();

// ---------- Ausblenden scheitert nie; „Behörde verständigt“ blendet aus; Freigabe nur für den angezeigten Vermerk ----------
$visible = fn(string $id) => (string)nc_post_row((int)$id)['status'] === 'visible';
foreach (['hide', 'revoke'] as $do) {
    $clean(); [$O7] = $mk18('Testbeitrag WECHSEL ' . $do); gwf_share_set($as($B), 'comm', true, true); gwf_report($as($A), 'comm', $O7, 'other'); $g = $card($O7); gwf_report($as($A), 'comm', $O7, 'minor');
    $db->prepare('DELETE FROM gwf_hidden WHERE ref = ?')->execute([$O7]);   // damit nur die Entscheidung ausblenden kann
    $decide($do, $g['id'], $g);
    t(isset(gwf_hidden_set('comm', true)[$O7]) && $open($O7) === 1, "alte Karte, ungesehen „minderjährig“: $do blendet aus, der Fall bleibt offen");
    gwf_share_set($as($B), 'comm', true, true);
}
$clean(); [$O8] = $mk18('Testbeitrag FUENF'); gwf_report($as($A), 'comm', $O8, 'minor'); $ok = 0;
for ($i = 1; $i <= 5; $i++) {
    $g = $card($O8);
    $cdb->prepare('UPDATE comm_posts SET text = ?, edited = ? WHERE id = ?')->execute(["Fassung $i", time() + $i, (int)$O8]);
    $db->prepare('DELETE FROM gwf_hidden WHERE ref = ?')->execute([$O8]);
    try { $decide('hide', $g['id'], $g); $ok += isset(gwf_hidden_set('comm', true)[$O8]) ? 1 : 0; } catch (Throwable $e) {}
}
t($ok === 5 && $open($O8) === 1, 'fünfmal bearbeitet, Ausblenden klappt jedes Mal: ' . $ok);
$mark = fn(int $id) => admin_gwf_post('gwf_mod', ['do' => 'authority', 'id' => $id, 'case' => 'AZ 1'], $as($owner));
$clean(); [$O9] = $mk18('Testbeitrag GEBREMST'); gwf_report_store($A, gwf_find($as($A), 'comm', $O9), 'minor', '', false, true);
putenv("GN_BEWEIS_PUB=$tmp/kein-schluessel.pub");
$was = $visible($O9) && !isset(gwf_hidden_set('comm', true)[$O9]); $mark((int)$card($O9)['id']);
t($was && !$visible($O9) && isset(gwf_hidden_set('comm', true)[$O9]) && !(int)gwf_evidence_row('comm', $O9)['sealed_at'], '„Behörde verständigt“, Community ohne Siegelschlüssel: ausgeblendet');
putenv("GN_BEWEIS_PUB=$tmp/beweis.pub");
$clean(); gwf_fork_set(['posts' => $posts]); gwf_report_store($A, gwf_find($as($A), 'social', '1001'), 'minor', '', false, true);
$was = !isset(gwf_hidden_set('social', true)['1001']); gwf_fork_reset(); $mark((int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'social' AND ref = '1001'")->fetchColumn()); $takt();
t($was && isset(gwf_hidden_set('social', true)['1001']) && array_filter($calls('peer.report'), fn($c) => ($c['hide'] ?? null) === true), '„Behörde verständigt“, GhostSocials: hier ausgeblendet und dort verborgen');
$clean(); [$OA] = $mk18('Testbeitrag VERMERK'); gwf_report($as($A), 'comm', $OA, 'minor'); $rid = (int)$card($OA)['id']; $mark($rid);
$at = (int)gwf_evidence_row('comm', $OA)['authority_at'];
$off = fn(array $more) => admin_gwf_post('gwf_mod', ['do' => 'authority_off', 'id' => $rid] + $more, $as($owner));
t(str_contains(admin_gwf_html($as($owner)), 'name="at" value="' . $at . '"') && $stale(fn() => $off([])), 'Freigabe ohne Angabe zum Vermerk: abgelehnt');
$db->prepare('UPDATE gwf_evidence SET authority_at = ? WHERE src = ? AND ref = ?')->execute([$at + 60, 'comm', $OA]);   // inzwischen freigegeben und neu vermerkt
t($stale(fn() => $off(['at' => $at])) && (int)gwf_evidence_row('comm', $OA)['authority_at'] === $at + 60, 'alte Karte nach neuem Vermerk: abgelehnt');
$off(['at' => $at + 60]);
t((int)gwf_evidence_row('comm', $OA)['authority_at'] === 0, 'mit dem angezeigten Vermerk: freigegeben');
$clean();

// ---------- schwerer Grund bleibt, „weitere nicht gespeichert“ ----------
$blockA();
for ($i = 1; $i <= GWF_BLOCKED_OPEN_MAX + 2; $i++) gwf_report_store($A, ['src' => 'comm', 'ref' => (string)(999200 + $i), 'uid' => $B], 'minor', '');
t((int)$db->query('SELECT COUNT(*) FROM gwf_reports WHERE more = 1')->fetchColumn() === 1 && str_contains(admin_gwf_html($as($owner)), 'weitere nicht gespeichert'), 'über 20: ein Vermerk statt stillem Verwerfen');
$clean();
gwf_report_store($C, ['src' => 'comm', 'ref' => '999300', 'uid' => $B], 'minor', ''); gwf_report_store($C, ['src' => 'comm', 'ref' => '999300', 'uid' => $B], 'other', '');
$db->exec('DELETE FROM gwf_report_block'); $blockA();
gwf_report_store($A, ['src' => 'comm', 'ref' => '999301', 'uid' => $B], 'minor', ''); $db->exec('DELETE FROM gwf_report_block');
gwf_report_store($A, ['src' => 'comm', 'ref' => '999301', 'uid' => $B], 'other', '');
t($db->query("SELECT reason FROM gwf_reports WHERE ref = '999300'")->fetchColumn() === 'minor' && $db->query("SELECT reason FROM gwf_reports WHERE ref = '999301'")->fetchColumn() === 'minor', 'ein schwerer Grund wird nie herabgestuft');

// ---------- Lesefehler der Ablage ----------
$clean(); gwf_report($as($C), 'strip', $sid(2), 'minor');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '" . $sid(2) . "'")->fetchColumn();
gwf_authority($as($owner), $rid, true, 'AZ 11');
gwf_strip_inbound(['gone' => [$sid(2)], 'sealed' => []]);
t((int)gwf_evidence_row('strip', $sid(2))['gone_at'] > 0, '(Ausgangslage: als „nicht mehr vorhanden“ vermerkt)');
gwf_strip_inbound(['sealed' => [$sid(2)]]);
$ev = gwf_evidence_row('strip', $sid(2));
t((int)$ev['gone_at'] === 0 && (int)$ev['missing'] === 0 && (int)$ev['sealed_at'] > 0, 'bestätigte Ablage setzt „nicht mehr vorhanden“ zurück');
$clean();

// ---------- eigener Fall (B9) ----------
$wipe();
$mb = $mk('mb', $R); $enter($mb);
$vmb = $vidOf($mb); $m9 = $media($vmb); $K9 = $post($vmb, 'Testbeitrag EIGEN', $now - 3, [$m9]); gwf_share_set($as($mb), 'comm', true, true);
gwf_report($as($A), 'comm', $K9, 'consent');
$rid = (int)$db->query("SELECT id FROM gwf_reports WHERE ref = '$K9'")->fetchColumn();
$Rm = $mkrole(['admin.access', 'adult.moderate', 'ghost18.use', 'community.use']);
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$mb, $Rm]);
$um = $as($mb);
t(gwf_mod_may($um), '(Ausgangslage: Moderation mit eigenem gemeldetem Beitrag)');
t(gwf_mod_post('comm', $K9, $um)['text'] === '' && gwf_mod_media($um, $rid, $m9) === null && gwf_mod_open($um, $rid) === null && !str_contains(admin_gwf_html($um), 'Testbeitrag EIGEN') && throws(fn() => gwf_decide($um, $rid, 'show')), 'eigener Fall: weder ansehen noch öffnen noch entscheiden');
t(gwf_mod_media($as($owner), $rid, $m9) !== null, '… andere Moderation schon');

// ---------- Freigabe-Sperre überlebt die Kontolöschung nur, solange die Person wiedererkennbar ist ----------
$db->exec('DELETE FROM gwf_strike');
$st = $db->prepare('INSERT INTO gwf_strike (src, ref, user_id, at) VALUES (?, ?, ?, ?)');
foreach (['1', '2'] as $x) $st->execute(['comm', $x, $mb, time()]);
t(gid_keep_link(['gn_' . $mb]) === true && gid_keep_link(['gn_' . $A]) === false, 'Sperre hält die VRChat-Zuordnung wie eine Sprach-Sperre');
set_setting('vrc_last_' . $mb, $vmb); gid_forget_user($mb); gwf_delete_user($mb);
t((int)$db->query("SELECT COUNT(*) FROM gwf_strike WHERE user_id = $mb")->fetchColumn() === 2, 'Konto gelöscht: Sperre bleibt (ohne Inhalt)');
$nb = $mk('nb', $R); set_setting('vrc_last_' . $nb, $vmb);
t(gwf_share_locked($nb), 'neues Konto mit demselben VRChat-Konto: weiter gesperrt');
foreach (['3', '4'] as $x) $st->execute(['comm', $x, $C, time()]);
gwf_delete_user($C);
t((int)$db->query("SELECT COUNT(*) FROM gwf_strike WHERE user_id = $C")->fetchColumn() === 0, 'ohne behaltene Zuordnung: nichts bleibt');

// Werkzeug des Root-Scripts (stdin → Antwort)
$sp2 = sys_get_temp_dir() . '/gwf-tool-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($sp2, '<?php $c = ' . var_export($GLOBALS['__db_cfg'] ?? null, true) . '; if ($c) $GLOBALS["__db_cfg"] = $c; define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); require ' . var_export($root . '/tools/darkroom-oidc.php', true) . ';');
session_write_close();
$pr = proc_open([PHP_BINARY, $sp2, 'strip-meldungen'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
fwrite($pipes[0], json_encode(['reports' => [['rid' => 4711, 'id' => $sid(1), 'sub' => (string)$B, 'type' => 'violence', 'reporter' => (string)$A]]])); fclose($pipes[0]);
$out = json_decode((string)stream_get_contents($pipes[1]), true); $err = (string)stream_get_contents($pipes[2]); proc_close($pr); @unlink($sp2);
t(($out['v'] ?? 0) === 1 && ($out['ok'] ?? false) === true && in_array($sid(1), $out['halten'] ?? [], true) && isset($out['nie'], $out['quelle'], $out['loeschen'], $out['beweis']), 'Werkzeug strip-meldungen: Listen über stdin' . ($out ? '' : ' – ' . substr($err, 0, 300)));

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
rmrf($tmp);
exit($fails ? 1 : 0);
