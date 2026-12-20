<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien – Ansicht der Besitzerin ohne Inhaltsfilter (Besitzerin 2026-12-20): für ihr echtes Konto im NSFW-Modus entfallen Galerie-Blacklist
 * und Unschärfe-Vorgabe; der Minderjährigenschutz (feste/harte Liste, Teilwörter, NFKC, Minderjährigen-Einträge der Blacklist) wirkt weiter.
 * Andere Konten, „Ansicht als Rolle“, Not-Aus und Discord-Posten bleiben unverändert. Nur Mocks ($GLOBALS['__net_http']), kein Netz, keine Konten.
 *   php tools/tests/medien_owner_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/medien_owner_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmo-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/medien.php';
require_once $root . '/inc/modules/medien_nsfw.php';
require_once $root . '/inc/modules/nsfwpixiv.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));

// ---- Konten: O = Besitzerin (ältestes Konto mit Rolle 1), A = andere Person mit 18+, R = weiteres Admin-Konto (Rolle 1, nicht Besitzerin)
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('mdo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MO' . $tag]); $r18 = (int)$db->lastInsertId();
foreach (['nsfw.browse', 'media.browse', 'discord.manage'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r18, $p]);
$A = auth_create('mda' . $tag, 'Test-Passwort-123!', $r18, 'Anna');
$R = auth_create('mdr' . $tag, 'Test-Passwort-123!', 1, 'Rita');
t(auth_owner_id() === $oid && $R !== $oid, 'Besitzerin = ältestes Konto mit Rolle 1 (' . $engine . ')');
$verify = function (int $uid, string $k) {
    $vid = 'usr_' . substr(md5($k . $uid), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'VR' . $k, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'VR' . $k, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
    set_setting('nsfw_age_' . $uid, date('c'));
    set_setting('media_mode_' . $uid, 'nsfw');
};
foreach ([[$oid, 'o'], [$A, 'a'], [$R, 'r']] as [$id, $k]) $verify($id, $k);
set_setting('discord_nsfw_off', '');
$load = function (int $id) { $u = user_load($id); $u['permissions'] = array_values(array_unique(array_merge((array)$u['permissions'], ['nsfw.browse', 'media.browse']))); return $u; };
$uO = $load($oid); $uA = $load($A); $uR = $load($R);

// ---- Galerie-Blacklist (gilt für alle): gemischt – Nicht-Minderjährige (gore, scat, vore) + Minderjährigen-Einträge, die NICHT in der festen Liste stehen
$c = nsfw_cfg(); $c['blacklist'] = ['gore', 'scat', 'vore', 'cute_loli', 'teen_girl', 'ｌｏｌｉｓ', 'tiny_shotas']; $c['blur'] = true; nsfw_cfg_save($c);

// ---- Tore
$gO = medien_gate($uO); $gA = medien_gate($uA); $gR = medien_gate($uR);
t($gO['mode'] === 'nsfw' && $gO['owner'] === true && $gO['free'] === true, 'Besitzerin im NSFW-Modus: Filter standardmäßig aus');
t($gA['mode'] === 'nsfw' && $gA['owner'] === false && $gA['free'] === false, 'andere Person (18+): Filter unverändert an');
$GLOBALS['__sa_superuser'] = true;   // auch wenn ein Konto als RootAdmin gilt
t(medien_gate($uR)['free'] === false && $gR['owner'] === false, 'weiteres Admin-/RootAdmin-Konto ist nie die Besitzerin');
unset($GLOBALS['__sa_superuser']);
$pv = $uO; $pv['preview'] = ['real_role' => 'Admin', 'role' => 'Mitglied'];
t(medien_gate($pv)['free'] === false && medien_gate($pv)['owner'] === false, '„Ansicht als Rolle“: Besitzerin bekommt die normalen Filter');
$in = $uO; $in['active'] = 0;
t(medien_gate($in)['free'] === false && medien_gate(null)['free'] === false, 'inaktives Konto / ohne Anmeldung (Bot, API, App-Token): nie ohne Filter');
set_setting('media_mode_' . $oid, 'sfw');
t(medien_gate($uO)['free'] === false && medien_gate($uO)['mode'] === 'sfw', 'SFW-Modus der Besitzerin: keine Änderung (SFW-Trennung bleibt)');
set_setting('media_mode_' . $oid, 'nsfw');
set_setting('discord_nsfw_off', '1');
t(medien_gate($uO)['mode'] === 'sfw' && medien_gate($uO)['free'] === false, 'Not-Aus: auch die Besitzerin nur SFW, kein ungefilterter Modus');
set_setting('discord_nsfw_off', '');

// ---- Mock e621
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$calls = []; $body = '';
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$calls, &$body) {
    $calls[] = urldecode($url);
    return ['code' => 200, 'headers' => ['content-type: application/json'], 'body' => $body, 'error' => ''];
};
$S = 'https://static1.e621.net/data/';
$post = fn(int $id, array $tags) => ['id' => $id, 'rating' => 'e', 'tags' => $tags, 'flags' => ['deleted' => false], 'stats' => ['score' => ['total' => 1], 'fav_count' => 0],
    'files' => ['meta' => ['ext' => 'png'], 'original' => ['url' => $S . $id . '.png', 'width' => 10, 'height' => 10], 'sample' => ['jpg' => $S . 's' . $id . '.jpg'], 'preview' => ['jpg' => $S . 'p' . $id . '.jpg'], 'video' => ['has' => false]]];
$posts = [$post(1, ['wolf']), $post(2, ['gore', 'wolf']), $post(3, ['scat']), $post(4, ['vore', 'fox']),
          $post(11, ['young', 'wolf']), $post(12, ['loli']), $post(13, ['teen']), $post(14, ['cub']), $post(15, ['cute_loli']), $post(16, ['teen_girl']),
          $post(17, ['tiny_shotas']), $post(18, ['young_(lore)']), $post(19, ['child_(character)']), $post(20, ['schoolgirl']), $post(21, ['baby'])];
$body = json_encode($posts);
$minorIds = ['11', '12', '13', '14', '15', '16', '17', '18', '19', '20', '21'];
$ids = fn(array $r) => array_column($r['posts'] ?? [], 'id');

$rA = medien_nsfw_api($gA, 'search', ['provider' => 'e621', 'q' => 'wolf']);
t($ids($rA) === ['1'], 'andere Person: Galerie-Blacklist + Minderjährigen-Liste wirken wie bisher (nur „wolf“ sichtbar)');
$qA = end($calls);
t(str_contains($qA, '-gore') && str_contains($qA, '-young'), 'andere Person: Anfrage schließt Blacklist und feste Liste aus');

$rO = medien_nsfw_api($gO, 'search', ['provider' => 'e621', 'q' => 'wolf']);
t($ids($rO) === ['1', '2', '3', '4'], 'Besitzerin: vorher gefilterte Tags (gore, scat, vore) sichtbar');
t(!array_intersect($ids($rO), $minorIds), 'Besitzerin: Minderjährigen-Tags weiter verborgen (young, loli, teen, cub, baby, schoolgirl, young_(lore), child_(…) + Minderjährigen-Einträge der Blacklist)');
$qO = end($calls);
t(!str_contains($qO, '-gore') && !str_contains($qO, '-scat') && str_contains($qO, '-young') && str_contains($qO, '-loli') && str_contains($qO, '-teen') && str_contains($qO, '-cute_loli'),
  'Besitzerin: Anfrage ohne Standard-Ausschlüsse, aber mit Minderjährigen-Ausschlüssen');
$blocked = [];
foreach (['loli', 'Loli', 'young_girl', 'girl_young', 'teen', 'TEEN', 'shota', 'cub', 'child', 'cp', 'female_child', '~loli'] as $q) {
    try { medien_nsfw_api($gO, 'search', ['provider' => 'e621', 'q' => 'wolf ' . $q]); } catch (NsfwError $e) { $blocked[] = $q; }
}
t(count($blocked) === 12, 'Besitzerin: Suche nach Minderjährigen-Begriffen (inkl. Varianten) bleibt gesperrt (' . count($blocked) . '/12)');
$okGore = true; try { medien_nsfw_api($gO, 'search', ['provider' => 'e621', 'q' => 'gore']); } catch (NsfwError $e) { $okGore = false; }
t($okGore, 'Besitzerin: Suche nach „gore“ erlaubt');

// ---- Favoriten der Besitzerin: Blacklist-Tags gehen, Minderjährige nie
$fp = fn(array $tags, string $id) => json_encode(['provider' => 'e621', 'id' => $id, 'url' => $S . $id . '.png', 'sample' => $S . $id . '.png', 'preview' => $S . $id . '.png', 'rating' => 'e', 'tags' => $tags]);
$favOk = true; try { medien_nsfw_api($gO, 'fav_toggle', ['post' => $fp(['gore'], '2')]); } catch (NsfwError $e) { $favOk = false; }
$favMinor = false; try { medien_nsfw_api($gO, 'fav_toggle', ['post' => $fp(['cute_loli'], '15')]); } catch (NsfwError $e) { $favMinor = true; }
$favOther = false; try { medien_nsfw_api($gA, 'fav_toggle', ['post' => $fp(['gore'], '2')]); } catch (NsfwError $e) { $favOther = true; }
t($favOk && $favMinor && $favOther, 'Favoriten: Besitzerin darf „gore“ merken, Minderjährige nie; andere Person unverändert gesperrt');

// ---- Discord-Posten: nie ohne Filter
try { medien_nsfw_api($gO, 'discord_post', ['post' => $fp(['gore'], '2')]); } catch (Throwable $e) { }
t(($GLOBALS['__nsfw_owner_free'] ?? null) === false, 'Discord-Posten: Filter der Besitzerin gelten dort weiter');

// ---- Sperrlisten-Trennung (Einheit)
$GLOBALS['__nsfw_owner_free'] = true;
$bl = nsfw_blacklist();
t(!array_diff(NSFW_FORCED_BLACKLIST, $bl) && !in_array('gore', $bl, true) && in_array('cute_loli', $bl, true) && in_array('teen_girl', $bl, true) && in_array('tiny_shotas', $bl, true) && in_array('ｌｏｌｉｓ', $bl, true),
  'Trennung: feste Liste vollständig + Minderjährigen-Einträge der Blacklist bleiben; gore/scat/vore entfallen');
$allBlocked = true;
foreach (array_unique(array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST)) as $b) {
    if (nsfw_allowed(['tags' => [$b], 'rating' => 'e'], 'all')) $allBlocked = false;
    if (!nsfw_social_blocked([str_replace('_', ' ', $b)], [])) $allBlocked = false;
    if (!strip_text_blocked('#' . $b, nsfw_user_blacklist_active())) $allBlocked = false;
}
t($allBlocked, 'Besitzerin ohne Filter: JEDER Begriff der festen und harten Liste blockiert weiter (Tags, Reddit/X/Pixiv-Texte, GhostStrip)');
t(!array_diff(STRIP_BLOCK_INFIX, NSFW_MINOR_INFIX), 'Teilwort-Liste der Medien enthält alle GhostStrip-Teilwörter');
$variants = ['#TeenLoli', 'lolis', 'ｌｏｌｉ', 'Ｔｅｅｎ', 'cute_shota', 'schoolgirls', 'Jailbait', 'female child', '#female_child', 'UNDERAGE', 'preteens', 'cub'];
$vb = array_filter($variants, fn($v) => strip_text_blocked($v, nsfw_user_blacklist_active()));
t(count($vb) === count($variants), 'GhostStrip (NFKC/Vollbreite/Teilwort/Wortfolge): Minderjährigen-Varianten weiter gesperrt (' . count($vb) . '/' . count($variants) . ')');
$probe = array_merge($variants, ['te en', 'school-girls', 'Under.Age', '#te_en', 'gore', 'wolf']);
$withFlag = array_map(fn($v) => strip_text_blocked($v) ? 1 : 0, $probe);
$GLOBALS['__nsfw_owner_free'] = false; $without = array_map(fn($v) => strip_text_blocked($v) ? 1 : 0, $probe); $GLOBALS['__nsfw_owner_free'] = true;
t($withFlag === $without, 'feste GhostStrip-Prüfung (strip_text_blocked ohne eigene Liste) mit/ohne Besitzerin identisch');
t(!strip_text_blocked('gore pic', nsfw_user_blacklist_active()) && nsfw_social_blocked(['cute teen pic'], []) && !nsfw_social_blocked(['gore pic'], []),
  'Besitzerin: GhostStrip/Reddit/X ohne Galerie-Blacklist, Minderjährige weiter gesperrt');
t(nsfw_pixiv_blocked(['ロリ'], []) && nsfw_social_blocked([], ['cub']), 'Pixiv (japanische Liste) und Schlagwörter: Minderjährige weiter gesperrt');
foreach (['gore', 'scat', 'vore', 'big_breasts', 'eighteen', 'futanari', 'latex', 'feet'] as $w) if (nsfw_minor_term($w)) t(false, 'nsfw_minor_term: „' . $w . '“ fälschlich als Minderjährige');
// Prüfung 2026-12-20: Minderjährigen-Einträge, die NICHT in der festen Liste stehen, dürfen in der Ansicht der Besitzerin nie aus der Blacklist fallen
$keep = ['cubs', 'minors', 'teenage', 'teenaged', 'pedo', 'pedophile', 'paedophilia', 'kindergarten', 'kiddie', 'little_girl', 'cute_little_boy', 'schoolboy', 'babies',
         'infants', 'childlike', 'under_age', 'tween', 'adolescent', 'juvenile', 'prepubescent', 'youth', 'randoseru', 'l0li', 'sh0ta', '1oli', 'ｃｕｂｓ',
         'ロリ', '幼女', 'ショタ', '小学生', 'jk', 'grade_school', 'high_school', 'ageplay', 'toddlercon', 'u18'];
$miss = array_values(array_filter($keep, fn($w) => !nsfw_minor_term($w)));
t(!$miss, 'nsfw_minor_term: Mehrzahl, Wortfolgen, Ziffern-Ersatz, Japanisch und weitere Begriffe bleiben gesperrt' . ($miss ? ' – fehlt: ' . implode(', ', $miss) : ''));
$c2 = nsfw_cfg(); $c2['blacklist'] = array_merge(['gore'], $keep); nsfw_cfg_save($c2);
$act = nsfw_user_blacklist_active();
t(!in_array('gore', $act, true) && count($act) === count(array_unique(array_map('nsfw_norm_tag', $keep))), 'Besitzerin: alle diese Einträge bleiben in ihrer wirksamen Blacklist, nur „gore“ entfällt');
nsfw_cfg_save($c);
t(nsfw_minor_term('cute_loli') && nsfw_minor_term('teen_girl') && nsfw_minor_term('ｌｏｌｉｓ') && nsfw_minor_term('Young Girl') && nsfw_minor_term('tiny_shotas') && !nsfw_minor_term('gore'),
  'nsfw_minor_term erkennt Minderjährigen-Einträge (Wortfolge, Vollbreite, Teilwort)');
$GLOBALS['__nsfw_owner_free'] = false;
$bl = nsfw_blacklist();
t(in_array('gore', $bl, true) && strip_text_blocked('gore pic', nsfw_user_blacklist_active()) && nsfw_social_blocked(['gore pic'], []), 'ohne Besitzerin-Flag: Galerie-Blacklist wirkt überall wie bisher');

// ---- Schalter „Filter“ (nur Besitzerin)
$h = medien_owner_filter_html($gO);
t(str_contains($h, 'Filter: aus (Besitzerin)') && str_contains($h, 'Minderjährigenschutz bleibt immer aktiv') && str_contains($h, 'role="switch"') && medien_owner_filter_html($gA) === '',
  'Schalter nur für die Besitzerin, mit Hinweis auf den Minderjährigenschutz');
$err = ''; try { medien_nsfw_api($gA, 'owner_filter', ['filter' => 'aus']); } catch (NsfwError $e) { $err = $e->getMessage(); }
t($err === 'Unbekannte Aktion.', 'andere Person: Schalter-Aktion unbekannt');
medien_nsfw_api($gO, 'owner_filter', ['filter' => 'an']);
$gO2 = medien_gate($uO);
t($gO2['owner'] && !$gO2['free'], 'Besitzerin schaltet Filter an');
$rO2 = medien_nsfw_api($gO2, 'search', ['provider' => 'e621', 'q' => 'wolf']);
t($ids($rO2) === ['1'], 'Filter an: Besitzerin sieht wie alle anderen gefiltert');
t(str_contains(medien_owner_filter_html($gO2), 'Filter: an'), 'Schalter zeigt „Filter: an“');
medien_nsfw_api($gO2, 'owner_filter', ['filter' => 'aus']);
t(medien_gate($uO)['free'] === true, 'Filter wieder aus');

// ---- Seite: Unschärfe-Vorgabe aus für die Besitzerin, an für andere
$page = function (array $G) { ob_start(); try { medien_nsfw_page($G, ''); } catch (Throwable $e) { ob_end_clean(); return 'ERR ' . $e->getMessage(); } return (string)ob_get_clean(); };
$pO = $page(medien_gate($uO)); $pA = $page($gA);
$nsData = function (string $html) { return preg_match('#<script type="application/json" id="nsData">(.*?)</script>#s', $html, $m) ? json_decode($m[1], true) : null; };
$dO = $nsData($pO); $dA = $nsData($pA);
t(is_array($dO) && $dO['blur'] === false && is_array($dA) && $dA['blur'] === true, 'Seite: Unschärfe-Vorgabe für die Besitzerin aus, für andere unverändert an' . (is_array($dO) ? '' : ' – ' . substr($pO, 0, 120)));
t(str_contains($pO, 'Filter: aus (Besitzerin)') && !str_contains($pA, 'Filter: aus'), 'Seite: Schalter nur in der Ansicht der Besitzerin');

// ---- Einstellungen der Galerie gelten für alle: nur Besitzerin/RootAdmin (Prüfung 2026-12-20; vorher reichte nsfw.browse + Verified 18+)
$before = setting('nsfw_cfg', '{}');
$err = ''; try { medien_nsfw_api($gA, 'settings_save', ['blacklist' => '', 'proxy' => '1', 'default' => 'rule34', 'user_e621' => 'evil', 'key_e621' => 'k']); } catch (NsfwError $e) { $err = $e->getMessage(); }
t($err !== '' && setting('nsfw_cfg', '{}') === $before, 'andere Person (18+): settings_save abgelehnt, Blacklist/Proxy/Quelle/Schlüssel unverändert');
$err = ''; try { medien_nsfw_api(medien_gate($uR), 'settings_save', ['blacklist' => '']); } catch (NsfwError $e) { $err = $e->getMessage(); }
t($err !== '' && setting('nsfw_cfg', '{}') === $before, 'Admin-Rolle ohne RootAdmin: settings_save abgelehnt');
$gPv = medien_gate($pv);
$err = ''; try { medien_nsfw_api($gPv, 'settings_save', ['blacklist' => '']); } catch (NsfwError $e) { $err = $e->getMessage(); }
t(empty($gPv['cfg_admin']) && $err !== '' && setting('nsfw_cfg', '{}') === $before, '„Ansicht als Rolle“ der Besitzerin: settings_save abgelehnt');
t(medien_gate(null)['cfg_admin'] === false, 'ohne Anmeldung: nie Verwaltung');
$gAdm = medien_gate($uO);
$r = medien_nsfw_api($gAdm, 'settings_save', ['blacklist' => 'gore scat vore', 'default' => 'e621']);
$cNow = nsfw_cfg();
t($gAdm['cfg_admin'] === true && ($r['msg'] ?? '') === 'Gespeichert.' && $cNow['blacklist'] === ['gore', 'scat', 'vore'], 'Besitzerin: settings_save gespeichert');
nsfw_key_set('e621', 'ownuser', 'secretkey');
$pO = $page(medien_gate($uO)); $pA = $page($gA);
t(str_contains($pO, 'name="blacklist"') && str_contains($pO, 'name="key_e621"') && str_contains($pO, 'name="proxy"') && str_contains($pO, 'name="default"'),
  'Seite der Besitzerin: Felder für Blacklist, Schlüssel, Proxy, Standard-Quelle');
t(!str_contains($pA, 'name="blacklist"') && !str_contains($pA, 'name="key_') && !str_contains($pA, 'name="user_') && !str_contains($pA, 'name="proxy"') && !str_contains($pA, 'name="default"')
  && str_contains($pA, 'id="diagBtn"') && str_contains($pA, 'verwalten die Besitzerin und RootAdmin'), 'Seite anderer Personen: keine globalen Felder im HTML, Bilder-Test bleibt');
$dA = $nsData($pA); $dO = $nsData($pO);
t(is_array($dA) && ($dA['providers']['e621']['user'] ?? 'x') === '' && !empty($dA['providers']['e621']['has_key']) && is_array($dO) && ($dO['providers']['e621']['user'] ?? '') === 'ownuser',
  'Konto-Name des API-Schlüssels nur für die Verwaltung im Seiten-JSON');
nsfw_key_set('e621', '', null);

rmrf($tmp);
echo "\n" . ($n - $fails) . "/$n ok ($engine)\n";
exit($fails ? 1 : 0);
