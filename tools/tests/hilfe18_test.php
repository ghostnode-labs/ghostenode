<?php
/**
 * 🔞 Gekennzeichnete 18+-Blöcke („:::18+“ … „:::“) in den Mitglieder-Anleitungen (docs/hilfe/de/*.md, hilfe.php?seite=…):
 * nur für Personen, die das zentrale 18+-Tor bestehen (botsso_verified18), sonst spurlos weg; nie in Karten, Suche, Wiki, Import,
 * Beschreibung; fail closed bei unbalancierten Blöcken; Cache-Kopf. Nur Testdaten, Wegwerf-Ordner, eigener PHP-Server auf 127.0.0.1.
 *   php tools/tests/hilfe18_test.php                  (SQLite)
 *   php tools/ci/my.php tools/tests/hilfe18_test.php  (Test-MySQL/MariaDB)
 */
require __DIR__ . '/_w94b.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/botsso.php';
require_once $root . '/inc/modules/hilfe.php';
set_setting('discord_nsfw_off', '');

// ---------- Funktionen ----------
$md = "Oben\n\n:::18+\n## Geheim\nGEHEIM-1\n:::\n\nMitte\n:::18+\nGEHEIM-2\n:::\nUnten";
t(!str_contains(hw18_strip($md), 'GEHEIM') && str_contains(hw18_strip($md), 'Oben') && str_contains(hw18_strip($md), 'Mitte') && str_contains(hw18_strip($md), 'Unten')
    && !str_contains(hw18_strip($md), ':::'), 'hw18_strip: Blöcke und Marker weg, Rest bleibt');
$off = hw_md_guide($md, false);
t(!str_contains($off, 'GEHEIM') && !str_contains($off, 'hw-18') && !str_contains($off, '18+') && !str_contains($off, '🔞') && !str_contains($off, '<!--') && str_contains($off, 'Unten'), 'ohne Tor: kein Block, kein Hinweis, kein Kommentar');
$on = hw_md_guide($md, true);
t(str_contains($on, 'GEHEIM-1') && str_contains($on, 'GEHEIM-2') && substr_count($on, '<section class="hw-18"') === 2 && str_contains($on, 'Nur für Verified 18+')
    && !str_contains($on, ':::'), 'mit Tor: beide Blöcke gerahmt mit Überschrift');
t(!str_contains(hw_md($md, 'de', []), 'GEHEIM'), 'allgemeiner Renderer (Wiki, Admin-Vorschau) zeigt nie einen Block');
foreach ([
    'nicht geschlossen' => "Oben\n:::18+\nGEHEIM\nUnten",
    'verschachtelt'     => "Oben\n:::18+\nGEHEIM\n:::18+\nNOCH\n:::\nUnten\n:::\nDanach",
    'mit Leerzeichen'   => "Oben\n  :::  18+  \nGEHEIM\nUnten",
    'Windows-Zeilen'    => "Oben\r\n:::18+\r\nGEHEIM\r\nUnten",
] as $name => $bad) {
    foreach ([hw18_strip($bad), hw_md_guide($bad, false), hw_md_guide($bad, true)] as $h) t(!str_contains($h, 'GEHEIM') && !str_contains($h, 'NOCH') && !str_contains($h, 'Unten') && !str_contains($h, 'Danach') && str_contains($h, 'Oben'), 'fail closed (' . $name . '): Rest ab „:::18+“ weg');
}
// Prüfung 2026-12-19: Tippfehler-/Unicode-Varianten eines Markers dürfen den Block nie öffentlich machen (fail closed)
foreach ([
    'BOM'               => "Oben\n\u{FEFF}:::18+\nGEHEIM\n:::\nUnten",
    'Vollbreite :'      => "Oben\n\u{FF1A}\u{FF1A}\u{FF1A}18+\nGEHEIM\n:::\nUnten",
    'Vollbreite 18＋'    => "Oben\n:::\u{FF11}\u{FF18}\u{FF0B}\nGEHEIM\n:::\nUnten",
    'Emoji dahinter'    => "Oben\n:::18+ 🔞\nGEHEIM\n:::\nUnten",
    'vier Doppelpunkte' => "Oben\n::::18+\nGEHEIM\n:::\nUnten",
    'zwei Doppelpunkte' => "Oben\n::18+\nGEHEIM\n:::\nUnten",
    'einzeilig'         => "Oben\n:::18+:::\nGEHEIM\n:::\nUnten",
    'nsfw'              => "Oben\n:::NSFW\nGEHEIM\n:::\nUnten",
    'im Zitat'          => "Oben\n> :::18+\nGEHEIM\n> :::\nUnten",
    'in Liste'          => "Oben\n- :::18+\nGEHEIM\n:::\nUnten",
    'NBSP davor'        => "Oben\n\u{00A0}:::18+\nGEHEIM\n:::\nUnten",
    'Tab'               => "Oben\n:::\t18+\nGEHEIM\n:::\nUnten",
    'ungültiges UTF-8'  => "Oben\n:::18+\xFF\nGEHEIM\n:::\nUnten",
    'Codeblock im Block' => "Oben\n:::18+\n```\n:::\nGEHEIM\n```\nGEHEIM2\n:::\nUnten",
] as $name => $v) {
    $ok = true;
    foreach ([hw18_strip($v), hw_md_guide($v, false), hw_md($v, 'de', [])] as $h) if (str_contains($h, 'GEHEIM') || !str_contains($h, 'Oben')) $ok = false;
    t($ok && hw18_has($v), 'Marker-Variante „' . $name . '“: Block nie öffentlich');
}
t(str_contains(hw18_strip("Oben\n:::18+\n```\n:::\nGEHEIM\n```\n:::\nUnten"), 'Unten'), 'Codeblock im Block: schließendes „:::“ danach gilt');
foreach (['IPv6' => "::ffff:192.168.0.18", 'Uhrzeit' => 'Treffen 18:00', 'Hinweis-Box' => '::: tipp'] as $name => $l) t(!hw18_has($l) && str_contains(hw18_strip("A\n$l\nB"), $l), 'kein Fehlalarm: ' . $name);
t(hw18_has("a\n:::18+\nb") && !hw18_has("a\n:::\nb") && !hw18_has('nur Text'), 'hw18_has');
// Wiki ist öffentlich: speichern/importieren entfernt jeden Block → nie im Suchindex
$uid0 = $mkuser('wiki', $mkrole(['help.edit']));
hw_save(['slug' => 'test18' . $tag, 'lang' => 'de', 'title' => 'Testartikel', 'body' => "Sichtbar\n:::18+\nWIKIGEHEIM\n:::\nEnde"], $uid0);
$t18 = hw_get('test18' . $tag, 'de');
t($t18 && !str_contains((string)$t18['text']['body'], 'WIKIGEHEIM') && str_contains((string)$t18['text']['body'], 'Ende'), 'Wiki-Artikel: Block wird nie gespeichert (' . $engine . ')');
t(!hw_search('WIKIGEHEIM', 'de') && (bool)hw_search('Sichtbar', 'de'), 'Wiki-Suche findet den Block nie');
hw_import(['de/imp18' . $tag . '.md' => "---\ntitle: Import\n---\nA\n:::18+\nIMPORTGEHEIM\n"], $uid0);
$ti = hw_get('imp18' . $tag, 'de');
t($ti && !str_contains((string)$ti['text']['body'], 'IMPORTGEHEIM') && str_contains((string)$ti['text']['body'], 'A'), 'Import: Block (auch unbalanciert) nie im Wiki');
// Anleitungen: Liste/Karten nie mit Block
$guides = hw_guides();
$with18 = array_keys(array_filter($guides, fn($g) => !empty($g['has18'])));
t(in_array('ghostchat-sicher', $with18, true) && in_array('sicher-bei-ghostnode', $with18, true), 'beide Anleitungen haben einen 18+-Block');
$secret = [];   // je Anleitung ein Satz aus dem Block, der sonst nirgends steht
foreach ($with18 as $g) {
    $raw = (string)hw_guide_raw($g);
    foreach (hw18_parts($raw) as [$isB, $txt]) if ($isB) foreach (explode("\n", $txt) as $l) if (mb_strlen(trim($l)) > 40 && !str_contains(hw18_strip($raw), trim($l))) { $secret[$g][] = trim($l); }
    t(!empty($secret[$g]), 'Block-Text gefunden: ' . $g);
    t(!str_contains($guides[$g]['body'], ':::') && !str_contains($guides[$g]['summary'], ':::'), 'hw_guides: body/summary ohne Block: ' . $g);
    foreach ($secret[$g] ?? [] as $s) if (str_contains($guides[$g]['body'], $s) || str_contains($guides[$g]['summary'], $s)) t(false, 'Block-Text in hw_guides: ' . $s);
}
t(hw_guide_raw('../../CLAUDE') === null && hw_guide_raw('gibtsnicht') === null && hw_guide_raw('GHOSTCHAT') === null, 'hw_guide_raw: nur feste Namen');

// ---------- Konten ----------
$role = $mkrole(['nsfw.browse']);
$mkv = function (string $k, bool $verified) use ($mkuser, $role, $tag) {
    $u = $mkuser($k, $role);
    $v = 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$u]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$u, $v, $k, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$v]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0)")
        ->execute([$v, $k, time(), time(), $verified ? '18+' : '', time(), $verified ? time() + 86400 : 0]);
    if ($verified) nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$v]);
    return [$u, $v];
};
[$uOk, $vOk] = $mkv('erwachsen', true);
[$uNo] = $mkv('ohne', false);
[$uPriv, $vPriv] = $mkv('privat', true);
set_setting('nx_priv_' . $vPriv, json_encode(['on' => 1, 'at' => time(), 'by' => 'test']));
[$uOff, $vOff] = $mkv('nsfwaus', true);
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vOff]);
$uMan = $mkuser('manuell', $role);   // manuelle Konto-Freigabe der Besitzerin (ohne VRChat), gültig + NSFW an
site_db()->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, note, nsfw_on) VALUES (?, 'aktiv', ?, ?, 'Besitzerin', 'Test', 1)")->execute([$uMan, time() + 86400, time()]);
t(botsso_verified18(user_load($uOk)) && botsso_verified18(user_load($uMan)) && !botsso_verified18(user_load($uNo)) && !botsso_verified18(user_load($uPriv)) && !botsso_verified18(user_load($uOff)), 'Testkonten: zentrales Tor wie erwartet');

$pv = user_load($uOk); $pv['preview'] = ['real_role' => 'x', 'role' => 'Gast'];
t(hw18_viewer_ok(user_load($uOk)) && hw18_viewer_ok(user_load($uMan)) && !hw18_viewer_ok(null) && !hw18_viewer_ok($pv) && !hw18_viewer_ok(['id' => 0])
    && !hw18_viewer_ok(user_load($uNo)) && !hw18_viewer_ok(user_load($uPriv)) && !hw18_viewer_ok(user_load($uOff)), 'hw18_viewer_ok: Tor inkl. „Ansicht als Rolle“ → nie');
w94b_server(['hilfe.php']);
$page = fn(string $g, string $jar = '') => req('/hilfe.php?seite=' . $g, $jar);
$has = function (array $r, string $g) use ($secret): bool { foreach ($secret[$g] ?? [] as $s) if (str_contains($r['body'], e($s)) || str_contains($r['body'], $s)) return true; return str_contains($r['body'], 'hw-18"') || str_contains($r['body'], 'Nur für Verified 18+'); };
$jOk = w94b_login($uOk); $jNo = w94b_login($uNo); $jPriv = w94b_login($uPriv); $jOff = w94b_login($uOff); $jMan = w94b_login($uMan);
foreach ($with18 as $g) {
    $r = $page($g);
    t($r['code'] === 200 && !$has($r, $g) && !str_contains($r['body'], ':::') && str_contains($r['body'], 'Was ist das?'), $g . ': Gast sieht keinen Block, Rest der Seite da');
    t((bool)preg_match('/^Cache-Control:.*no-store/mi', $r['head']) && (bool)preg_match('/^Cache-Control:.*private/mi', $r['head']), $g . ': Cache-Control private, no-store');
    foreach (['ohne Verified 18+' => $jNo, 'Ein-Klick-Privat' => $jPriv, 'NSFW aus' => $jOff] as $who => $jar) t(!$has($page($g, $jar), $g), $g . ': ' . $who . ' sieht keinen Block');
    $r = $page($g, $jOk);
    t($r['code'] === 200 && $has($r, $g) && str_contains($r['body'], '<section class="hw-18"') && str_contains($r['body'], 'Nur für Verified 18+') && !str_contains($r['body'], ':::'), $g . ': Verified 18+ sieht den gerahmten Block');
    t((bool)preg_match('/^Cache-Control:.*no-store/mi', $r['head']), $g . ': auch Berechtigte no-store');
    t($has($page($g, $jMan), $g), $g . ': manuelle Freigabe der Besitzerin (gültig) sieht den Block');
    preg_match('/<meta name="description" content="([^"]*)"/', $r['body'], $m);
    $desc = html_entity_decode($m[1] ?? '');
    $leak = false; foreach ($secret[$g] ?? [] as $s) if (str_contains($desc, $s)) $leak = true;
    t(isset($m[1]) && !$leak && !str_contains($desc, '18+') && !str_contains($desc, '🔞'), $g . ': Beschreibung (OG/Meta) ohne Block, auch für Berechtigte');
}
set_setting('discord_nsfw_off', '1');
foreach ($with18 as $g) t(!$has($page($g, $jOk), $g) && !$has($page($g, $jMan), $g), $g . ': Not-Aus → niemand sieht den Block');
set_setting('discord_nsfw_off', '');
$r = req('/hilfe.php');
$leak = false; foreach ($secret as $g => $ss) foreach ($ss as $s) if (str_contains($r['body'], e($s)) || str_contains($r['body'], $s)) $leak = true;
t($r['code'] === 200 && !$leak && !str_contains($r['body'], 'hw-18"'), 'Übersicht/Karten ohne Block');
$r = req('/hilfe.php', $jOk);
$leak = false; foreach ($secret as $g => $ss) foreach ($ss as $s) if (str_contains($r['body'], $s)) $leak = true;
t(!$leak, 'Übersicht auch für Berechtigte ohne Block');
$r = req('/hilfe.php?q=' . rawurlencode('Einladung'), $jOk);
$leak = false; foreach ($secret as $g => $ss) foreach ($ss as $s) if (str_contains($r['body'], $s)) $leak = true;
t(!$leak, 'Suche (auch für Berechtigte) ohne Block');
$r = $page('ghostchat');
t((bool)preg_match('/^Cache-Control:.*no-store/mi', $r['head']) && (bool)preg_match('/^Vary:.*Cookie/mi', $r['head']), 'Anleitung ohne Block: gleicher Cache-Kopf (verrät nicht, welche Anleitung einen Block hat)');

// ---------- Rohdateien, Übersetzungen ----------
$ht = (string)file_get_contents($root . '/.htaccess');
t(str_contains($ht, 'RedirectMatch 404 ^.*/docs/hilfe/.*$'), '.htaccess: docs/hilfe nie roh über den Webserver');
t(trim((string)preg_replace('/^#.*$/m', '', (string)@file_get_contents($root . '/docs/.htaccess'))) === 'Require all denied', 'docs/.htaccess: ganzer Ordner docs/ gesperrt');
t(str_contains((string)file_get_contents($root . '/server/module/04-web.sh'), '(\\.git|data|inc|tools|server|ext|docs)(/|$)'), 'Apache-vhost: docs/ gesperrt (DirectoryMatch)');
$lnk = false; foreach (glob($root . '/*.php') ?: [] as $f) if (preg_match('#(href|src|action)=["\'](\./)?docs/#', (string)file_get_contents($f))) $lnk = true;
t(!$lnk, 'keine Seite verlinkt docs/ direkt');
$tsv = '';
foreach (glob($root . '/assets/i18n/*.tsv') ?: [] as $f) $tsv .= (string)file_get_contents($f);
$leak = false; foreach ($secret as $ss) foreach ($ss as $s) if (str_contains($tsv, $s)) $leak = true;
t(!$leak && !str_contains($tsv, 'Nur für Verified 18+') && !str_contains($tsv, ':::18+'), 'kein 18+-Text in assets/i18n/*.tsv');
$dict = (string)@file_get_contents($root . '/assets/js/site-dict.js');
$leak = false; foreach ($secret as $ss) foreach ($ss as $s) if (str_contains($dict, $s)) $leak = true;
t(!$leak && !str_contains($dict, 'Nur für Verified 18+'), 'kein 18+-Text in site-dict.js');
w94b_done();
