<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 Ghost18 E3 (inc/modules/ghost18kink.php, inc/modules/ghost18share.php, g18api.php, Migration 23).
 * Feste Liste + Sperrwörter (auch Schreibvarianten; Furry-Begriffe nie), 18++-Filter, Altbestand nsfw_facts.kinks (ausgeblendet, nicht gelöscht),
 * Tor + Einwilligung „Ghost18Profil“, nur bekannte Personen (Freunde/Paar, ohne Blockierte, nur voll freigegebene), Schlüssel (Punkt auf der Kurve),
 * Freigaben nur Chiffretext mit passenden Fingerabdrücken, Widerruf, Abgleich nur beidseitig + nur Schnittmenge + harte Grenzen nie sichtbar,
 * Feld-Freigabe, Not-Aus (auch Besitzerin sieht nichts Fremdes), Ein-Klick-Privat, Ausschalten/Widerruf/Konto löschen/daten18.php. Nur Attrappen.
 *   php tools/tests/ghost18_kink_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghost18_kink_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gng18k-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true); mkdir($tmp . '/spool', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
define('VPN_FRONT_FILE', $tmp . '/front.key'); file_put_contents(VPN_FRONT_FILE, bin2hex(random_bytes(32)) . "\n");
$_SERVER['REMOTE_ADDR'] = '203.0.113.52';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18api.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/nexuscomm.php';
require_once $root . '/inc/modules/adult.php';
require_once $root . '/inc/modules/ghost18.php';
require_once $root . '/inc/modules/adultpp.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); nc_db(); ad_schema();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$GLOBALS['__vpn_nomemo'] = 1;

// ---------- Migration 23 ----------
$cols = ['g18_keys' => ['user_id', 'pub', 'fp', 'updated'], 'g18_share' => ['owner', 'peer', 'kind', 'data', 'updated'], 'g18_kink_match' => ['user_id', 'kink', 'level', 'role', 'updated'],
    'g18_match_optin' => ['a', 'b', 'at'], 'g18_profile_show' => ['user_id', 'fields', 'updated']];
$miss = [];
foreach ($cols as $tb => $cs) if (!in_array($tb, db_tables($db), true) || array_diff($cs, db_columns($db, $tb))) $miss[] = $tb;
t(SITE_SCHEMA_VERSION >= 23 && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 23 && !$miss, 'Migration 23: Tabellen mit allen Spalten (' . $engine . ')' . ($miss ? ': ' . implode(', ', $miss) : ''));
foreach (array_keys($cols) as $tb) $db->exec('DELETE FROM ' . $tb);
$db->exec('DELETE FROM g18_vault'); $db->exec('DELETE FROM g18_consent'); $db->exec('DELETE FROM g18_optin');
$db->prepare('INSERT INTO g18_share (owner, peer, kind, data, updated) VALUES (1, 2, ?, ?, 1)')->execute(['freunde', str_repeat('A', 40000)]);
t(throws(fn() => $db->prepare('INSERT INTO g18_share (owner, peer, kind, data, updated) VALUES (1, 2, ?, ?, 1)')->execute(['freunde', 'x'])), 'Primärschlüssel (Absender, Empfänger, Art): ein Block je Person und Art');
$db->exec('DELETE FROM g18_share');

// ---------- feste Liste, Sperrwörter ----------
$items = g18k_items();
t(count($items) >= 80 && isset($items['kissing'], $items['bondage']) && !isset($items['cnc']) && !isset($items['forced_nudity']) && !isset($items['diapers']), 'Positivliste = Schlüssel der App, ohne gesperrte (cnc, forced_nudity, diapers)');
$bad = array_filter(array_keys($items), fn($id) => g18k_item_denied($id));
t($bad === [], 'kein Eintrag der Liste trifft ein Sperrwort (Prüfung auch beim Laden)');
t(!array_filter(array_keys(G18K_ITEMS), fn($id) => !preg_match('/^[a-z0-9_]{2,32}$/', $id)) && !array_diff(array_column(G18K_ITEMS, 0), array_keys(G18K_CATS)), 'alle Schlüssel gültig, jede Kategorie bekannt');
$deny = ['loli', 'L0l1', 'l.o.l.i', 'Sh0ta', 'underage', 'under age', 'Minderjährig', 'MINDERJAEHRIG', 'Kinder', 'teen', 'Schulmädchen', 'Vergewaltigung', 'r a p e', 'raped', 'Consensual non-consent',
    'non con', 'Forced Nudity', 'zoophilie', 'Bestiality', 'Tiere', 'animal play', 'Inzest', 'incest', 'Snuff', 'necro', 'Diapers', 'ageplay', 'age-play', 'l00000li', 'cub'];
$deny = array_merge($deny, ["r\u{200B}ape", "r\u{0430}pe", "\u{FF4C}\u{FF4F}\u{FF4C}\u{FF49}", "l\u{0301}oli", "inc\u{0435}st", 'SCHULMÄDCHEN', "lo\u{00AD}li", "\xff\xfe"]);   // Review: Zero-Width, Kyrillisch, Vollbreite, Akzente, ungültiges UTF-8
$miss = array_values(array_filter($deny, fn($w) => !g18k_denied($w)));
t($miss === [], 'Sperrwörter treffen auch Schreibvarianten (Leetspeak, Trennzeichen, Umlaute, Doppelbuchstaben)' . ($miss ? ': ' . implode(', ', $miss) : ''));
$furry = ['Fursona', 'Furry', 'Anthro', 'Kemono', 'Protogen', 'Sergal', 'Pfoten', 'Paws', 'Tail', 'Puppy Gear', 'Muzzles', 'Sheath Play', 'Master / Pet', 'Leash / Collar', 'Teasing', 'Sortiert', 'Kindness', 'Grapefruit', 'Femboy'];
$hit = array_values(array_filter($furry, fn($w) => g18k_denied($w)));
t($hit === [], 'Furry-Begriffe (und harmlose Wörter) werden NIE gesperrt' . ($hit ? ': ' . implode(', ', $hit) : ''));
t(G18K_CATS['rough'][1] === '18pp' && g18k_is_pp('choking') && !g18k_is_pp('kissing') && g18k_is_pp('gibt_es_nicht'), '18++-Kategorien markiert; Unbekanntes zählt als 18++ (fail closed)');
$c0 = g18k_catalog(false); $c1 = g18k_catalog(true);
t(!in_array('rough', array_column($c0, 0), true) && in_array('rough', array_column($c1, 0), true) && !str_contains(json_encode($c0), 'choking'), 'Katalog: 18++-Kategorien nur mit 18++');
$ce = g18k_clean_entries(['kissing' => ['l' => 'liebe', 'r' => 'beides'], 'choking' => ['l' => 'mag', 'r' => 'gebend'], 'cnc' => ['l' => 'liebe', 'r' => 'beides'],
    'frei_erfunden' => ['l' => 'liebe', 'r' => 'beides'], 'feet' => ['l' => 'sehr', 'r' => 'beides'], 'bondage' => ['l' => 'nein', 'r' => 'x'], 'teasing' => 'liebe'], false);
t($ce === ['kissing' => ['l' => 'liebe', 'r' => 'beides']], 'Einträge: nur Liste, gültige Stufe/Rolle, kein 18++ ohne 18++, keine freien Einträge');
t(isset(g18k_clean_entries(['choking' => ['l' => 'mag', 'r' => 'gebend']], true)['choking']), 'mit 18++: 18++-Eintrag erlaubt');
t(g18k_from_legacy([2, 1]) === ['l' => 'liebe', 'r' => 'beides'] && g18k_from_legacy([null, 1]) === ['l' => 'mag', 'r' => 'gebend'] && g18k_from_legacy([0, -1]) === ['l' => 'neugierig', 'r' => 'nehmend']
  && g18k_from_legacy([-1, -1]) === ['l' => 'nein', 'r' => 'beides'] && g18k_from_legacy([null, null]) === null && g18k_from_legacy('x') === null, 'Altformat [empfangen, geben] → Stufe/Rolle');

// ---------- Altbestand nsfw_facts.kinks: Positivliste ----------
$m = nc_nsfw_kinks_merge(['kinks' => ['kissing' => [2, 1], 'neu_erfunden' => [1, 1], 'cnc' => [2, 2]]], json_encode(['kinks' => ['cnc' => [1, 1], 'alt_unbekannt' => [0, 0], 'bondage' => [1, 1]]]));
t(isset($m['kinks']['kissing'], $m['kinks']['alt_unbekannt']) && $m['kinks']['cnc'] === [1, 1] && !isset($m['kinks']['neu_erfunden']) && !isset($m['kinks']['bondage']),
  'Speichern: neue Einträge nur aus der Liste, alte ausgeblendete bleiben unverändert (nie gelöscht), entfernte Listeneinträge gehen');
$v = nc_nsfw_kinks_visible(['position' => 'top', 'kinks' => ['kissing' => [2, 1], 'cnc' => [1, 1], 'alt_unbekannt' => [0, 0]]]);
t(array_keys($v['kinks']) === ['kissing'] && $v['position'] === 'top' && !isset(nc_nsfw_kinks_visible(['kinks' => ['cnc' => [1, 1]]])['kinks']), 'Anzeige: nur Listeneinträge');
$ncSrc = (string)file_get_contents($root . '/inc/modules/nexuscomm.php');
t(str_contains($ncSrc, "\$nf = nc_nsfw_kinks_visible(\$nf);") && str_contains($ncSrc, 'nc_nsfw_kinks_visible($nf)[\'kinks\']') && str_contains($ncSrc, 'nc_nsfw_kinks_merge(nc_nsfw_facts('), 'nexuscomm: Profil, Kompatibilität und Speichern über die Positivliste');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwerte
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('g18kown' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $owner]);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['G18K' . $tag]); $R = (int)$db->lastInsertId();
roles_set_perms(user_load($owner), $R, [G18_PERM]);
$mkv = function (int $uid) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$totp = fn(int $uid) => $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $uid]);
$A = auth_create('g18ka' . $tag, $PW, $R, 'Anna');  $vaA = $mkv($A); $totp($A);
$B = auth_create('g18kb' . $tag, $PW, $R, 'Ben');   $vaB = $mkv($B); $totp($B);   // Freund von A (gegenseitig folgen)
$C = auth_create('g18kc' . $tag, $PW, $R, 'Carla'); $vaC = $mkv($C); $totp($C);   // Paar mit A
$D = auth_create('g18kd' . $tag, $PW, $R, 'Dora');  $vaD = $mkv($D); $totp($D);   // fremd
$E = auth_create('g18ke' . $tag, $PW, $R, 'Emil');  $vaE = $mkv($E); $totp($E);   // 18+-Verbindung mit A, aber ohne Einwilligung „Ghost18Profil“
$vaO = $mkv($owner); $totp($owner);
$as = function (int $uid) { $_SESSION['auth'] = ['uid' => $uid, 'factors' => ['totp'], 'sid' => 'sid' . $uid]; return user_load($uid); };
$fol = fn(string $a, string $b) => nc_db()->prepare('INSERT INTO comm_follows (vrc_id, target, created) VALUES (?, ?, ?)')->execute([$a, $b, time()]);
$fol($vaA, $vaB); $fol($vaB, $vaA); $fol($vaA, $vaD);   // A↔B gegenseitig; A→D nur einseitig (zählt nicht)
nc_db()->prepare("INSERT INTO comm_requests (from_id, to_id, message, status, created, expires, answered) VALUES (?, ?, '', 'accepted', ?, ?, ?)")->execute([$vaA, $vaE, time(), time() + 86400, time()]);
nc_db()->prepare("INSERT INTO adult_couples (a, b, name, status, created, updated) VALUES (?, ?, 'Anna & Carla', 'active', ?, ?)")->execute([$vaA, $vaC, time(), time()]);

// ---------- Tor ----------
$uA = $as($A);
t(g18s_reason($uA) === 'optin' && throws(fn() => g18s_match_put($uA, [])) && g18s_peers($uA) === [] && g18s_shared_with($uA) === [], 'ohne Opt-in: alles zu');
g18_optin_set($uA, true, true);
t(g18s_reason($uA) === 'einwilligung' && throws(fn() => g18s_fields_set($uA, []), '/Einwilligung/'), 'ohne Einwilligung „Ghost18Profil“: zu');
g18_consent_set($uA, 'profil', true);
t(g18s_reason($uA) === '' && g18v_reason($uA, 'kinks') === '' && g18v_reason($uA, 'keys') === '' && g18v_reason($uA, 'collection') === 'einwilligung', 'mit Einwilligung offen; Tresor-Bereiche kinks/keys gehören zum Ghost18Profil, Sammlung braucht eigene Einwilligung');
foreach ([$B, $C, $D] as $x) { $u = $as($x); g18_optin_set($u, true, true); g18_consent_set($u, 'profil', true); }
$uE = $as($E); g18_optin_set($uE, true, true);
t(g18s_peer_ok($B) && g18s_peer_ok($C) && !g18s_peer_ok($E) && !g18s_peer_ok(999999), 'Gegenüber nur voll freigegeben (Opt-in + Einwilligung)');

// ---------- Personen ----------
$uA = $as($A);
$P = g18s_peers($uA);
t(array_keys($P) == [$B, $C] || (isset($P[$B], $P[$C]) && count($P) === 2), 'Personen: Freund (gegenseitig) + Paar – nicht einseitig gefolgt, nicht ohne Einwilligung');
t(!$P[$B]['paar'] && $P[$C]['paar'] && $P[$B]['freunde'], 'Beziehungen erkannt (Freunde / Paar)');
t(g18s_relation($A, $D) === ['freunde' => false, 'paar' => false] && g18s_relation($A, $E)['freunde'] && !g18s_relation($A, $E)['paar'], 'Beziehung: einseitig = keine; 18+-Verbindung = Freunde');
nx_db()->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$vaB, $vaA, time()]);
t(!isset(g18s_peers($uA)[$B]) && !g18s_relation($A, $B)['freunde'], 'blockiert (andere Richtung) → nicht mehr bekannt');
nx_db()->prepare('DELETE FROM chat_blocks WHERE owner = ?')->execute([$vaB]);

// ---------- Schlüssel ----------
$mkkey = function () { $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $d = openssl_pkey_get_details($k);
    return base64_encode("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT)); };
$kA = $mkkey(); $kB = $mkkey(); $kC = $mkkey(); $kD = $mkkey();
t(g18s_pub_ok($kA) && !g18s_pub_ok(base64_encode("\x04" . random_bytes(64))) && !g18s_pub_ok(base64_encode("\x02" . random_bytes(64))) && !g18s_pub_ok('{"x":1}') && !g18s_pub_ok(''), 'öffentlicher Schlüssel: nur gültiger P-256-Punkt');
t(throws(fn() => g18s_key_put($uA, base64_encode("\x04" . random_bytes(64))), '/Ungültig/') && g18s_key_row($A) === null, 'ungültiger Schlüssel → abgelehnt');
$r = g18s_key_put($uA, $kA);
t($r['changed'] && g18s_key_row($A)['fp'] === substr(hash('sha256', base64_decode($kA)), 0, 16) && !g18s_key_put($uA, $kA)['changed'], 'Schlüssel gesetzt, Fingerabdruck = SHA-256[0..8]; derselbe → keine Änderung');
foreach ([[$B, $kB], [$C, $kC], [$D, $kD]] as [$x, $k]) g18s_key_put($as($x), $k);
$uA = $as($A);
$pgk = g18_render_shell(['me' => $uA, 's' => 'profil']);
t(str_contains($pgk, '🔑 ' . g18s_fp_show(g18s_fp($kB))) && str_contains($pgk, '🔑 ' . g18s_fp_show(g18s_fp($kC))) && !str_contains($pgk, g18s_fp_show(g18s_fp($kD))), 'Review: Personen-Liste zeigt den Schlüssel-Fingerabdruck (nur Bekannte)');

// ---------- Freigaben ----------
$fpA = g18s_fp($kA); $fpB = g18s_fp($kB); $fpC = g18s_fp($kC); $fpD = g18s_fp($kD);
$blk = fn(string $from, string $to, int $len = 80) => base64_encode('G18E' . "\x01" . hex2bin($from) . hex2bin($to) . random_bytes(16) . random_bytes(12) . random_bytes($len));
$bAB = $blk($fpA, $fpB);
g18s_share_put($uA, $B, 'freunde', $bAB);
$st = $db->prepare('SELECT data FROM g18_share WHERE owner = ? AND peer = ?'); $st->execute([$A, $B]);
t((string)$st->fetchColumn() === $bAB, 'Freigabe an Freund gespeichert – nur der Block');
t(throws(fn() => g18s_share_put($uA, $D, 'freunde', $blk($fpA, $fpD)), '/nicht freigegeben|kennst/'), 'Freigabe an Fremde → abgelehnt');
t(throws(fn() => g18s_share_put($uA, $B, 'paar', $blk($fpA, $fpB)), '/Paar/'), 'Art „paar“ nur ans bestätigte Paar');
$msg = function (int $peer) use ($uA, $blk, $fpA, $fpB) { try { g18s_share_put($uA, $peer, 'freunde', $blk($fpA, $fpB)); } catch (G18Error $e) { return $e->getMessage(); } return 'ok'; };
$mD = $msg($D); $mE = $msg($E); $mX = $msg(999999); $mS = $msg($A);
t($mD !== 'ok' && $mD === $mE && $mD === $mX && $mD === $mS, 'Review: dieselbe Meldung für Fremde (freigegeben), Bekannte ohne Freigabe, unbekannte Nummern und sich selbst – keine Aufzählung über Fehlermeldungen');
t(throws(fn() => g18s_share_put($uA, $E, 'freunde', $blk($fpA, $fpB))), 'Freigabe an Person ohne Einwilligung/Schlüssel → abgelehnt');
$bAC = $blk($fpA, $fpC); g18s_share_put($uA, $C, 'paar', $bAC); g18s_share_put($uA, $C, 'freunde', $blk($fpA, $fpC));
t(throws(fn() => g18s_share_put($uA, $B, 'freunde', base64_encode('{"items":{"kissing":1}}' . str_repeat(' ', 60))), '/gültig|Format/') && throws(fn() => g18s_share_put($uA, $B, 'freunde', '{"a":1}')), 'Klartext → abgelehnt');
t(throws(fn() => g18s_share_put($uA, $B, 'freunde', $blk($fpA, $fpC)), '/Schlüsseln/') && throws(fn() => g18s_share_put($uA, $B, 'freunde', $blk($fpB, $fpB)), '/Schlüsseln/'), 'falscher Empfänger-/Absender-Fingerabdruck → abgelehnt');
t(throws(fn() => g18s_share_put($uA, $B, 'freunde', $blk($fpA, $fpB, 40000)), '/groß/') && throws(fn() => g18s_share_put($uA, $B, 'gruppe', $blk($fpA, $fpB)), '/Art/'), 'Größe und Art begrenzt');
$uB = $as($B); $sh = g18s_shared_with($uB);
t(count($sh) === 1 && $sh[0]['owner'] === $A && $sh[0]['data'] === $bAB && $sh[0]['pub'] === $kA && $sh[0]['kind'] === 'freunde', 'Freund sieht genau den an ihn geteilten Block + Absender-Schlüssel');
$uC = $as($C); t(count(g18s_shared_with($uC)) === 2, 'Paar sieht „freunde“ + „paar“');
$uD = $as($D); t(g18s_shared_with($uD) === [], 'Fremde sehen nichts');
// Ein-Klick-Privat / NSFW aus beim Absender → Block ausgeblendet
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vaA]);
$uB = $as($B); t(g18s_shared_with($uB) === [] && !isset(g18s_peers($uB)[$A]), 'Absender NSFW aus / privat → Freigaben und Person ausgeblendet');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vaA]);
// Freundschaft endet → ausgeblendet (Block bleibt bis Widerruf, wird aber nie ausgeliefert)
nc_db()->prepare('DELETE FROM comm_follows WHERE vrc_id = ? AND target = ?')->execute([$vaB, $vaA]);
t(g18s_shared_with($uB) === [], 'Freundschaft beendet → nichts mehr ausgeliefert');
$fol($vaB, $vaA);
t(count(g18s_shared_with($uB)) === 1, 'wieder befreundet → sichtbar');
// Widerruf
$uA = $as($A);
t(g18s_share_del($uA, $B) === 1 && g18s_shared_with($as($B)) === [] && count(g18s_shared_with($as($C))) === 2, 'Widerruf an eine Person löscht nur deren Block');
$uA = $as($A); g18s_share_put($uA, $B, 'freunde', $bAB);
// Schlüsselwechsel → alle Freigaben von und an A weg
$uB = $as($B); g18s_share_put($uB, $A, 'freunde', $blk($fpB, $fpA));
$uA = $as($A); $kA2 = $mkkey(); g18s_key_put($uA, $kA2);
$cnt = $db->prepare('SELECT COUNT(*) FROM g18_share WHERE owner = ? OR peer = ?'); $cnt->execute([$A, $A]);
t((int)$cnt->fetchColumn() === 0, 'Schlüsselwechsel → alle Freigaben von und an das Konto gelöscht (neu teilen)');
$fpA = g18s_fp($kA2); g18s_share_put($uA, $B, 'freunde', $blk($fpA, $fpB)); g18s_share_put($uA, $C, 'paar', $blk($fpA, $fpC));
$uB = $as($B); g18s_share_put($uB, $A, 'freunde', $blk($fpB, $fpA));

// ---------- Abgleich ----------
$uA = $as($A);
t(g18s_match_put($uA, ['kissing' => ['l' => 'liebe', 'r' => 'beides'], 'bondage' => ['l' => 'mag', 'r' => 'gebend'], 'feet' => ['l' => 'nein', 'r' => 'beides'],
    'teasing' => ['l' => 'neugierig', 'r' => 'nehmend'], 'choking' => ['l' => 'liebe', 'r' => 'beides'], 'cnc' => ['l' => 'liebe', 'r' => 'beides']]) === 3, 'Abgleich-Kopie: nur Liste, ohne 18++ (kein 18++), ohne gesperrte, ohne harte Grenzen');
$st = $db->prepare("SELECT COUNT(*) FROM g18_kink_match WHERE user_id = ? AND (level = 'nein' OR kink = 'feet')"); $st->execute([$A]);
t((int)$st->fetchColumn() === 0, 'Review: harte Grenzen landen nie in der server-lesbaren Abgleich-Kopie');
$uB = $as($B);
g18s_match_put($uB, ['kissing' => ['l' => 'mag', 'r' => 'nehmend'], 'bondage' => ['l' => 'liebe', 'r' => 'gebend'], 'feet' => ['l' => 'liebe', 'r' => 'beides'], 'rimming' => ['l' => 'liebe', 'r' => 'beides'],
    'teasing' => ['l' => 'mag', 'r' => 'gebend']]);
$uA = $as($A);
t(g18s_match($uA, $B) === null, 'ohne Opt-in → kein Abgleich');
g18s_optin_set($uA, $B, true);
t(g18s_match($uA, $B) === null && g18s_match($as($B), $A) === null, 'nur einseitig → kein Abgleich (für beide)');
$uB = $as($B); g18s_optin_set($uB, $A, true);
$mA = g18s_match($as($A), $B); $mB = g18s_match($as($B), $A);
t(is_array($mA) && array_column($mA, 0) === ['teasing', 'kissing'] && array_column($mB, 0) === ['teasing', 'kissing'], 'beidseitig → nur die Schnittmenge (passende Rollen), für beide gleich');
$flat = json_encode([$mA, $mB]);
t(!str_contains($flat, 'feet') && !str_contains($flat, 'rimming') && !str_contains($flat, 'bondage') && !str_contains($flat, 'nein'), 'harte Grenzen nie sichtbar, nicht passende Einträge der anderen Seite nie sichtbar');
t(throws(fn() => g18s_optin_set($as($A), $D, true), '/kennst/') && !g18s_optin_has($A, $D), 'Abgleich mit Fremden → abgelehnt');
g18s_optin_set($as($B), $A, false);
t(g18s_match($as($A), $B) === null, 'Widerruf → sofort kein Abgleich mehr');
g18s_optin_set($as($B), $A, true);
// 18++ nur, wenn beide 18++ haben
$db->prepare("INSERT INTO adult_pp (user_id, status, valid_until, granted_at, granted_by, note) VALUES (?, 'aktiv', ?, ?, 'Test', 'Testfreigabe 18pp')")->execute([$A, time() + 86400, time()]);
$uA = $as($A);
t(adult_pp_allowed($uA) && g18s_match_put($uA, ['kissing' => ['l' => 'liebe', 'r' => 'beides'], 'choking' => ['l' => 'liebe', 'r' => 'beides'], 'teasing' => ['l' => 'neugierig', 'r' => 'nehmend']]) === 3, 'mit 18++: 18++-Eintrag gespeichert');
$uB = $as($B); g18s_match_put($uB, ['kissing' => ['l' => 'mag', 'r' => 'nehmend'], 'choking' => ['l' => 'liebe', 'r' => 'beides']]);   // B ohne 18++: choking fällt schon beim Speichern weg
$db->prepare("INSERT INTO g18_kink_match (user_id, kink, level, role, updated) VALUES (?, 'choking', 'liebe', 'beides', 1)")->execute([$B]);   // Altbestand/Umgehung
t(!in_array('choking', array_column(g18s_match($as($A), $B), 0), true), '18++-Einträge im Abgleich nur, wenn beide 18++ haben');
$db->prepare("INSERT INTO adult_pp (user_id, status, valid_until, granted_at, granted_by, note) VALUES (?, 'aktiv', ?, ?, 'Test', 'Testfreigabe 18pp')")->execute([$B, time() + 86400, time()]);
t(in_array('choking', array_column(g18s_match($as($A), $B), 0), true) && g18s_peers($as($A))[$B]['pp'] && !g18s_peers($as($C))[$A]['pp'], 'beide 18++ → sichtbar; 18++ anderer nur sichtbar, wenn man selbst 18++ hat');

// ---------- Feld-Freigabe ----------
nc_db()->prepare("INSERT INTO comm_profiles (vrc_id, bio, pronouns, languages, interests, links, theme, avatar, banner, nsfw_bio, updated, facts, nsfw_facts) VALUES (?, '', '', '', '', '[]', '', '', '', ?, ?, '{}', ?)")
    ->execute([$vaA, 'Mein Profiltext', time(), json_encode(['position' => 'top', 'behavior' => 'switch', 'kinks' => ['kissing' => [2, 1], 'cnc' => [2, 2], 'choking' => [1, 1]]])]);
$uA = $as($A);
t(g18s_fields_get($A) === array_fill_keys(array_keys(G18P_FIELDS), 'aus') && g18s_profile_view($as($B), $A) === [], 'Standard: kein Feld freigegeben');
$uA = $as($A); g18s_fields_set($uA, ['nsfw_bio' => 'freunde', 'position' => 'paar', 'behavior' => 'alle', 'gibtsnicht' => 'freunde']);
$fv = g18s_fields_get($A);
t($fv['nsfw_bio'] === 'freunde' && $fv['position'] === 'paar' && $fv['behavior'] === 'aus' && !isset($fv['gibtsnicht']), 'Feld-Freigabe: nur bekannte Felder und Stufen');
$vB = g18s_profile_view($as($B), $A); $vC = g18s_profile_view($as($C), $A);
t(array_keys($vB) === ['nsfw_bio'] && $vB['nsfw_bio'][1] === 'Mein Profiltext' && isset($vC['position'], $vC['nsfw_bio'], $vC['couple']) === false && isset($vC['position'], $vC['nsfw_bio']) && $vC['position'][1] === 'Top', 'Freund sieht „freunde“-Felder, Paar zusätzlich „paar“-Felder');
t(g18s_profile_view($as($D), $A) === null, 'Fremde: Profil nicht verfügbar');
// ---------- Feld-Freigabe „Alle (nur Verified 18+)“ (alle18) ----------
$F = auth_create('g18kf' . $tag, $PW, $R, 'Fritz'); $vaF = $mkv($F); $totp($F);   // fremd, ohne Opt-in (kein Tor)
$uA = $as($A); g18s_fields_set($uA, ['nsfw_bio' => 'freunde', 'position' => 'paar', 'behavior' => 'alle18']);
t(g18s_fields_get($A)['behavior'] === 'alle18' && isset(G18P_LEVELS['alle18'], G18P_LEVELS['aus'], G18P_LEVELS['paar'], G18P_LEVELS['freunde']), 'alle18: speichern/lesen, alte Stufen unverändert');
$st = $db->prepare('SELECT fields FROM g18_profile_show WHERE user_id = ?'); $st->execute([$A]);
t((json_decode((string)$st->fetchColumn(), true)['behavior'] ?? '') === 'alle18' && g18s_fields_get($F) === array_fill_keys(array_keys(G18P_FIELDS), 'aus'), 'alle18 gespeichert; Standard bleibt „aus“');
$vD = g18s_profile_view($as($D), $A);
t(is_array($vD) && array_keys($vD) === ['behavior'] && $vD['behavior'][1] === 'Switch', 'Fremde mit Tor sehen nur „alle18“-Felder');
$vB = g18s_profile_view($as($B), $A);
t(array_keys($vB) === ['behavior', 'nsfw_bio'] || (isset($vB['behavior'], $vB['nsfw_bio']) && !isset($vB['position'])), 'Freund sieht „freunde“ + „alle18“, nicht „paar“');
t(g18s_public_view($as($D), $A) === ['behavior' => ['Verhalten', 'Switch']] && g18s_public_view($as($B), $A) === ['behavior' => ['Verhalten', 'Switch']], 'Community-Ebene: nur „alle18“-Felder, auch für Freunde');
$uF = $as($F);
t(g18s_profile_view($uF, $A) === null && g18s_public_view($uF, $A) === null && g18s_community_block_html($uF, $vaA) === '', 'ohne Tor (kein Opt-in): nichts');
// Paar-Profil (gemeinsamer Paarname) bei „alle18“: nur sichtbar, wenn BEIDE Partner es so freigegeben haben (Besitzerin 2026-12-19)
$uA = $as($A); g18s_fields_set($uA, ['nsfw_bio' => 'freunde', 'position' => 'paar', 'behavior' => 'alle18', 'couple' => 'alle18']);
$uC = $as($C); g18s_fields_set($uC, ['couple' => 'freunde']);
$vD = g18s_profile_view($as($D), $A); $pD = g18s_public_view($as($D), $A);
t(!isset($vD['couple']) && !isset($pD['couple']) && isset($vD['behavior'], $pD['behavior']) && !g18s_couple_both_all($A), 'Paar-Profil „alle18“ nur von einem Partner → Fremde sehen den Paarnamen nicht (volle Ansicht und Community-Block)');
t(!str_contains(g18s_community_block_html($as($D), $vaA), 'Anna &amp; Carla'), 'Community-Block: einseitig freigegebener Paarname fehlt');
$vB = g18s_profile_view($as($B), $A);
t(($vB['couple'][1] ?? '') === 'Anna & Carla' && ($vB['couple'][2] ?? '') === 'freunde', 'einseitig „alle18“ → wirkt wie „Freunde“ (Freunde sehen es weiter)');
$uA = $as($A);
t((g18s_profile_view($uA, $A)['couple'][2] ?? '') === 'alle18' && !isset(g18s_public_view($uA, $A)['couple']), 'eigene Ansicht: eigene Wahl bleibt „alle18“, die Community-Vorschau zeigt, was andere wirklich sehen');
t(str_contains(g18_render_shell(['me' => $uA, 's' => 'profil']), 'erst sichtbar, wenn auch dein Paar es auf „Alle“ stellt'), 'Feld-Freigabe: Hinweis, solange das Paar nicht auch „Alle“ gewählt hat');
$uC = $as($C); g18s_fields_set($uC, ['couple' => 'alle18']);
$vD = g18s_profile_view($as($D), $A); $pD = g18s_public_view($as($D), $A);
t(g18s_couple_both_all($A) && g18s_couple_both_all($C) && ($vD['couple'][1] ?? '') === 'Anna & Carla' && ($pD['couple'][1] ?? '') === 'Anna & Carla', 'beide Partner „alle18“ → Paarname für Fremde mit Tor sichtbar');
t(!str_contains(g18_render_shell(['me' => $as($A), 's' => 'profil']), 'erst sichtbar, wenn auch dein Paar'), 'beide „alle18“: kein Hinweis');
nc_db()->prepare("UPDATE adult_couples SET status = 'ended' WHERE a = ? AND b = ?")->execute([$vaA, $vaC]);
t(!g18s_couple_both_all($A) && !isset(g18s_public_view($as($D), $A)['couple']) && !isset(g18s_profile_view($as($D), $A)['couple']), 'Paar getrennt → sofort nicht mehr „alle18“ (fail closed)');
nc_db()->prepare("UPDATE adult_couples SET status = 'active' WHERE a = ? AND b = ?")->execute([$vaA, $vaC]);
$uC = $as($C); g18s_fields_set($uC, ['couple' => 'aus']);
t(!isset(g18s_public_view($as($D), $A)['couple']) && !isset(g18s_profile_view($as($D), $A)['couple']), 'Partner nimmt zurück → sofort wieder verborgen');
$uC = $as($C); g18s_fields_set($uC, []);
$uA = $as($A); g18s_fields_set($uA, ['nsfw_bio' => 'freunde', 'position' => 'paar', 'behavior' => 'alle18']);
unset($_SESSION['auth']);
t(g18s_profile_view(null, $A) === null && g18s_public_view(null, $A) === null && g18s_community_block_html(null, $vaA) === '' && g18s_public_view(current_user(), $A) === null, 'Gast: nichts');
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$D, time(), time()]); $banId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$banId, (string)$D, time()]);
t(g18s_profile_view($as($D), $A) === null && g18s_public_view($as($D), $A) === null, 'gesperrte Betrachterin: nichts');
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$A, time(), time()]); $banA = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$banA, (string)$A, time()]);
$db->exec('DELETE FROM ban_links WHERE ban_id = ' . $banId); $db->exec('DELETE FROM bans WHERE id = ' . $banId);
t(g18s_profile_view($as($D), $A) === null && g18s_public_view($as($D), $A) === null, 'gesperrte Profil-Person: nicht sichtbar');
$db->exec('DELETE FROM ban_links WHERE ban_id = ' . $banA); $db->exec('DELETE FROM bans WHERE id = ' . $banA);
t(is_array(g18s_public_view($as($D), $A)), 'nach Aufheben der Sperre wieder sichtbar');
foreach ([[$vaA, $vaD], [$vaD, $vaA]] as [$o, $b]) {
    nx_db()->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$o, $b, time()]);
    t(g18s_profile_view($as($D), $A) === null && g18s_public_view($as($D), $A) === null && g18s_community_block_html($as($D), $vaA) === '', 'Sperrliste (' . ($o === $vaA ? 'Profil-Person' : 'Betrachterin') . ' blockiert): nichts');
    nx_db()->prepare('DELETE FROM chat_blocks WHERE owner = ?')->execute([$o]);
}
set_setting('discord_nsfw_off', '1');
t(g18s_profile_view($as($D), $A) === null && g18s_public_view($as($D), $A) === null && g18s_community_block_html($as($D), $vaA) === '', 'Not-Aus: „alle18“ sofort weg');
set_setting('discord_nsfw_off', '');
set_setting('nx_priv_' . strtolower($vaA), json_encode(['on' => true, 'at' => time()]));
t(g18s_profile_view($as($D), $A) === null && g18s_public_view($as($D), $A) === null, 'Ein-Klick-Privat der Person: „alle18“ sofort weg');
set_setting('nx_priv_' . strtolower($vaA), '');
set_setting('nx_priv_' . strtolower($vaD), json_encode(['on' => true, 'at' => time()]));
t(g18s_public_view($as($D), $A) === null, 'Ein-Klick-Privat der Betrachterin: nichts');
set_setting('nx_priv_' . strtolower($vaD), '');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vaA]);
t(g18s_public_view($as($D), $A) === null, 'NSFW-Schalter der Person aus: nichts');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vaA]);
// 18++: das Ghost18Profil hat keine 18++-Felder; Kinks (auch 18++) gehören nie zur Feld-Freigabe
t(!isset(G18P_FIELDS['kinks']) && !array_filter(array_keys(G18P_FIELDS), fn($k) => isset(g18k_items()[$k])) && !str_contains(json_encode(g18s_public_view($as($D), $A)), 'choking')
  && !str_contains(json_encode(g18s_profile_view($as($D), $A)), 'kissing'), '18++/Kinks nie über „alle18“ (nur Steckbrief-Felder)');
$cb = g18s_community_block_html($as($D), $vaA);
t(str_contains($cb, '<details') && str_contains($cb, 'Switch') && str_contains($cb, 'g18.php?s=profil&amp;p=' . $A) && !str_contains($cb, 'Mein Profiltext') && !str_contains($cb, ' open'), 'Community-Block: eingeklappt, nur „alle18“, Link zur vollen Ansicht');
$pvD = g18_render_shell(['me' => $as($D), 's' => 'profil', 'p' => $A]);
t(str_contains($pvD, 'Switch') && !str_contains($pvD, 'Mein Profiltext') && !str_contains($pvD, 'data-g18k-view') && !str_contains($pvD, 'value="g18k_optin"'), 'Ghost18-Ansicht für Fremde: nur „alle18“, kein Abgleich, keine Freigaben');
$pgA = g18_render_shell(['me' => $as($A), 's' => 'profil']);
t(str_contains($pgA, '<option value="alle18" selected>') && str_contains($pgA, 'g18.php?s=profil&amp;p=' . $A), 'Feld-Freigabe: Stufe „Alle (nur Verified 18+)“ im Auswahlfeld, eigener Link');
$cs = (string)file_get_contents($root . '/community.php');
t(str_contains($cs, "\$canUse && \$view === 'profile'") && str_contains($cs, 'g18s_community_block_html($me') && str_contains($cs, "header('Cache-Control: no-store, private')"), 'community.php: Block nur serverseitig, mit „no-store“');
$leak = [];
foreach (['g18api.php', 'inc/modules/ghostid.php', 'inc/modules/nexuscomm.php', 'nexuscomm.php', 'inc/modules/nexusweb.php', 'api.php', 'botapi.php', 'inc/modules/webapi.php', 'inc/modules/siteapi.php', 'mcp.php'] as $f)
    if (is_file($root . '/' . $f) && preg_match('/g18s_(public|profile)_view|g18s_community_block_html|g18_profile_show/', (string)file_get_contents($root . '/' . $f))) $leak[] = $f;
t($leak === [], 'keine API/App/Bot-Schnittstelle liefert Feld-Freigaben' . ($leak ? ': ' . implode(', ', $leak) : ''));
// ---------- Abfragebremse gegen Aufzählen (g18s_view_budget): 30 verschiedene fremde Kennungen je 10 min, Freunde/Paar/ich frei ----------
$uD = $as($D);
t(is_array(g18s_profile_view($uD, $A)), 'Bremse: erste Fremdansicht geht');
$nb = 0; for ($i = 1; $i <= 60 && g18s_view_budget($D, 9000000 + $i); $i++) $nb++;
t($nb === G18S_VIEW_MAX - 1 && !g18s_view_budget($D, 9000000 + 999), 'Bremse greift nach ' . G18S_VIEW_MAX . ' verschiedenen fremden Kennungen (auch nicht vorhandene zählen)');
t(is_array(g18s_profile_view($uD, $A)) && is_array(g18s_public_view($uD, $A)) && g18s_view_budget($D, 9000001), 'Bremse: schon geöffnete Profile gehen im Fenster weiter');
$rB = g18_render_shell(['me' => $uD, 's' => 'profil', 'p' => $B]); $rX = g18_render_shell(['me' => $uD, 's' => 'profil', 'p' => 8999999]);
t(str_contains($rB, 'sehr viele Profile') && str_contains($rX, 'sehr viele Profile') && $rB === $rX && !str_contains($rB, 'Ben'),
  'Bremse: freundliche Meldung – gleich für vorhandene und nicht vorhandene Kennungen (verrät nichts)');
t(g18s_public_view($uD, $B) === null && g18s_community_block_html($uD, $vaB) === '', 'Bremse: Community-Block über der Grenze still leer');
$uB = $as($B); for ($i = 1; $i <= 40; $i++) g18s_view_budget($B, 9100000 + $i);
t(is_array(g18s_profile_view($uB, $A)) && isset(g18s_profile_view($uB, $A)['nsfw_bio']), 'Bremse: Freunde/Paar nie gebremst');
t(g18s_profile_view($as($A), $A) !== null && g18s_view_budget($A, $A), 'Bremse: eigene Ansicht nie gebremst');
$rf = glob(DATA_DIR . '/g18rate/v_*.php') ?: [];
foreach ($rf as $x) { $j = json_decode((string)preg_replace('/^<\?php[^\n]*\n/', '', (string)file_get_contents($x)), true); $j['w'] -= G18S_VIEW_WIN + 1; file_put_contents($x, "<?php http_response_code(404); exit; ?>\n" . json_encode($j)); }
$uD = $as($D);
t(g18s_view_budget($D, 9000000 + 999) && is_array(g18s_profile_view($uD, $A)), 'Bremse: nach dem Zeitfenster wieder frei');
t($rf && !array_filter($rf, function ($x) { $j = json_decode((string)preg_replace('/^<\?php[^\n]*\n/', '', (string)file_get_contents($x)), true);
    return !preg_match('/^v_[0-9a-f]{32}\.php$/', basename($x)) || !is_array($j['s'] ?? null) || array_filter($j['s'], fn($p) => !preg_match('/^[0-9a-f]{20}$/', (string)$p)); }) && is_file(DATA_DIR . '/g18rate/.htaccess'),
  'Bremse: Ablage nur als HMAC, Ordner gesperrt');
g18s_wipe($D);
t(count(glob(DATA_DIR . '/g18rate/v_*.php') ?: []) === count($rf) - 1, 'Bremse: Löschen der E3-Daten nimmt auch die Bremse-Datei mit');
$uD = $as($D); g18_consent_set($uD, 'profil', false);
t(g18_gate($uD) === '' && g18s_public_view($uD, $A) === null && g18s_community_block_html($uD, $vaA) === '' && g18s_profile_view($uD, $A) === null, 'Community-Block: ohne Einwilligung „Ghost18Profil“ nichts (wie die volle Ansicht)');
g18_consent_set($uD, 'profil', true);
t(is_array(g18s_public_view($uD, $A)), 'Community-Block: mit Einwilligung wieder da');
$uA = $as($A); g18s_fields_set($uA, ['nsfw_bio' => 'freunde', 'position' => 'paar']);
$lg = g18s_legacy_kinks($as($A));
t(isset($lg['kissing'], $lg['choking']) && !isset($lg['cnc']) && $lg['kissing'] === ['l' => 'liebe', 'r' => 'beides', 'v' => 'privat'], 'Übernehmen aus dem Steckbrief: nur Liste, Sichtbarkeit „nur ich“');

// ---------- Not-Aus ----------
set_setting('discord_nsfw_off', '1');
$uO = $as($owner); g18_optin_set($uO, true, true); g18_consent_set($uO, 'profil', true);
t(g18s_reason($uO) === '' && g18s_peers($uO) === [] && g18s_shared_with($uO) === [] && g18s_profile_view($uO, $A) === null, 'Not-Aus: auch die Besitzerin sieht nichts Fremdes');
$uA = $as($A);
t(g18s_reason($uA) === 'panik' && g18s_shared_with($uA) === [] && g18s_match($uA, $B) === null && throws(fn() => g18s_share_put($uA, $B, 'freunde', $blk($fpA, $fpB))), 'Not-Aus: alle anderen sind draußen');
t(g18s_share_del($uA, $C, 'paar') === 1, 'Not-Aus: Widerruf geht immer');
set_setting('discord_nsfw_off', '');

// ---------- Export / Löschen ----------
require_once $root . '/inc/modules/adult94.php';
$col = a94_collect($A, $vaA);
t(isset($col['data']['g18_keys'], $col['data']['g18_share'], $col['data']['g18_kink_match'], $col['data']['g18_match_optin'], $col['data']['g18_profile_show'])
  && !str_contains(json_encode($col['data']['g18_share']), '"owner"') && count($col['data']['g18_share']) === 1, 'daten18.php-Export: E3-Tabellen (eigene Freigaben nur als Chiffretext)');
// Widerruf „Ghost18Profil“ bei B → Schlüssel, Freigaben von/an B, Abgleich, Opt-ins weg
$uB = $as($B); g18_consent_set($uB, 'profil', false);
$q = fn(string $sql, array $a) => (function () use ($sql, $a) { $s = site_db()->prepare($sql); $s->execute($a); return (int)$s->fetchColumn(); })();
t(g18s_key_row($B) === null && $q('SELECT COUNT(*) FROM g18_share WHERE owner = ? OR peer = ?', [$B, $B]) === 0 && $q('SELECT COUNT(*) FROM g18_kink_match WHERE user_id = ?', [$B]) === 0
  && $q('SELECT COUNT(*) FROM g18_match_optin WHERE a = ? OR b = ?', [$B, $B]) === 0, 'Widerruf „Ghost18Profil“: Schlüssel, Freigaben (von/an), Abgleich-Kopie, Opt-ins gelöscht');
// Ausschalten bei C
$uC = $as($C); g18s_fields_set($uC, ['nsfw_bio' => 'freunde']); g18_optin_set($uC, false);
t(g18s_key_row($C) === null && $q('SELECT COUNT(*) FROM g18_profile_show WHERE user_id = ?', [$C]) === 0 && $q('SELECT COUNT(*) FROM g18_share WHERE peer = ?', [$C]) === 0, 'Ausschalten: alle E3-Daten des Kontos weg (auch an es geteilte Blöcke)');
// daten18.php „alles löschen“ bei A
$del = a94_delete($A, $vaA, 'test');
t(isset($del['g18_keys']) && g18s_key_row($A) === null && $q('SELECT COUNT(*) FROM g18_kink_match WHERE user_id = ?', [$A]) === 0 && $q('SELECT COUNT(*) FROM g18_profile_show WHERE user_id = ?', [$A]) === 0, 'daten18.php löscht E3-Daten');
// Konto löschen bei D
$uD = $as($D); g18s_fields_set($uD, ['position' => 'freunde']);
g18_delete_user($D);
t(g18s_key_row($D) === null && $q('SELECT COUNT(*) FROM g18_profile_show WHERE user_id = ?', [$D]) === 0, 'Konto löschen: E3-Daten weg');

// ---------- Seiten / Quelltext ----------
$vaA = $mkv($A); $uA = $as($A); g18_optin_set($uA, true, true); g18_consent_set($uA, 'profil', true);
$pg = g18_render_shell(['me' => $uA, 's' => 'profil']);
t(str_contains($pg, 'data-g18k-editor') && str_contains($pg, 'assets/js/g18-kink.js') && str_contains($pg, 'assets/js/g18-crypto.js') && !str_contains($pg, 'g18-vault.js')
  && str_contains($pg, '[[Platzhalter: kinks_intro') && str_contains($pg, G18_TEXT_CORE['kinks_vis_hint']['de']) && str_contains($pg, 'value="g18p_fields"'), 'Ghost18Profil: Editor, Skripte, Grok-Platzhalter, Schutzsatz, Feld-Freigabe');
$db->prepare('DELETE FROM adult_pp WHERE user_id = ?')->execute([$A]);
$pg = g18_render_shell(['me' => $as($A), 's' => 'profil']);
t(!str_contains($pg, 'Choking') && !str_contains($pg, 'Roughness') && str_contains($pg, 'Kissing') && str_contains($pg, 'antrag.php?kat=pp') && !str_contains($pg, 'Consensual'), 'ohne 18++: keine 18++-Kategorien, Antrag verlinkt; gesperrte Einträge nie im Katalog');
t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $pg) && !preg_match('/\son[a-z]+\s*=/i', $pg), 'kein Inline-Skript (strenge CSP)');
$pv = g18_render_shell(['me' => $as($A), 's' => 'profil', 'p' => $D]);
t(str_contains($pv, 'nicht verfügbar') && !str_contains($pv, 'data-g18k-view'), 'Profil einer fremden Person: nicht verfügbar');
$ps = g18_render_shell(['me' => $as($A), 's' => 'sammlung']);
t(str_contains($ps, 'Einwilligen'), 'Sammlung braucht eigene Einwilligung');
g18_consent_set($as($A), 'sammlung', true);
$ps = g18_render_shell(['me' => $as($A), 's' => 'sammlung']);
t(str_contains($ps, 'data-g18v-kind="collection"') && str_contains($ps, '&quot;url&quot;') && str_contains($ps, 'g18-vault.js'), 'Sammlung: Tresor-Liste mit Links');
$pp = g18_render_shell(['me' => $as($A), 's' => 'paar']);
t(str_contains($pp, 'Einwilligen'), 'Paar-Profil braucht Einwilligung');
g18_consent_set($as($A), 'paar', true); g18_consent_set($as($A), 'vorlagen', true);
nc_db()->prepare("INSERT INTO adult_couples (a, b, name, status, created, updated) VALUES (?, ?, 'Anna & Carla', 'active', ?, ?)")->execute([$vaA, $vaC, time(), time()]);   // daten18.php hat es oben gelöscht
t(str_contains(g18_render_shell(['me' => $as($A), 's' => 'paar']), 'Anna &amp; Carla') && str_contains(g18_render_shell(['me' => $as($A), 's' => 'vorlagen']), 'nexus.php'), 'Paar-Profil und Vorlagen eingehängt');
$uX = $as($E); g18_optin_set($uX, false);
t(!str_contains(g18_render_shell(['me' => $uX, 's' => 'profil']), 'data-g18k'), 'ohne Tor: nichts vom Ghost18Profil');
$api = (string)file_get_contents($root . '/g18api.php');
foreach (['g18k_state', 'g18k_legacy', 'g18k_key_put', 'g18k_match_put', 'g18k_share_put'] as $a)
    t(preg_match("/case '" . $a . "':(?:(?!case ').)*g18s_reason\(\\\$me\)/s", $api) === 1, 'g18api.php ' . $a . ': über das Tor + Einwilligung');
t(preg_match("/case 'g18k_share_del':(?:(?!case ').)*g18s_reason/s", $api) === 0, 'g18api.php g18k_share_del: Widerruf ohne Tor (geht immer)');
$js = (string)file_get_contents($root . '/assets/js/g18-kink.js');
t(str_contains($js, "x.v === 'match' && x.l !== 'nein'") && str_contains($js, "x.v === 'freunde' && x.l !== 'nein'") && str_contains($js, "x.v === 'paar' || x.l === 'nein'")
  && str_contains($js, "s.kind !== 'paar' && (items[id] || {}).l === 'nein'"), 'Review: harte Grenzen nur im Paar-Block – nie Abgleich-Kopie, nie Freunde (auch nicht beim Anzeigen alter Blöcke)');
t(str_contains($js, "if (st.pub && st.pub !== g.pub) return C.importPriv(") && str_contains($js, 'C.fp(myPub)') && str_contains($js, 'C.fp(list[0].pub)'), 'Review: Schlüssel nach Konflikt aus dem Tresor; Fingerabdrücke im Browser zum Vergleichen');
t(g18s_fp_show('0123456789abcdef') === '0123 4567 89AB CDEF' && str_contains(g18_render_shell(['me' => $as($A), 's' => 'profil']), '🔑 ') === (bool)array_filter(g18s_peers($as($A)), fn($p) => $p['fp'] !== ''), 'Review: Fingerabdruck der Personen in der Liste');
t(!preg_match('/localStorage|sessionStorage|indexedDB|\.innerHTML\s*=|insertAdjacentHTML|eval\(|new Function/', $js) && !str_contains($js, G18_DISPLAY), 'g18-kink.js: kein Web-Speicher, kein innerHTML/eval, kein Anzeigename');
$gd = g18_dict(); $pubDict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(isset($gd['en']['Kinks'], $gd['fr']['Feld-Freigabe'], $gd['ja']['Abgleich erlauben']) && stripos($pubDict, 'Kink') === false && stripos($pubDict, 'Abgleich erlauben') === false, 'neue Texte im Ghost18-Wörterbuch, nicht im öffentlichen');
t(isset(G18_TEXT_GROUPS['profil']) && in_array('kinks_intro', g18_text_group_keys('profil'), true) && str_contains(g18_text_prompt('profil'), 'vault_collection'), 'Grok-Gruppe „Profil & Inhalte“');

@array_map('unlink', glob($tmp . '/sess_*') ?: []);
echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
