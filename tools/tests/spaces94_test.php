<?php
/**
 * Tests für Webseite 9.4: Community-Räume als Dienst (spaces.php, inc/modules/spaces.php) und automatisierte Moderation mit
 * Mensch-Kontrolle (inc/modules/automod.php, moderation.php, Admin → Auto-Moderation / Community-Räume).
 * Nur Testkonten, keine echten Daten.
 *   php tools/tests/spaces94_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/spaces94_test.php       (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gncs94-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data/cache', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/me.php';
require $root . '/inc/modules/feedback.php';
require $root . '/inc/modules/spaces.php';
require_once $root . '/inc/core/accounts.php';
acc_schema();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n, $r; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) { $fails++; if (getenv('DEBUG') && is_array($r ?? null) && isset($r['head'])) echo '   → ' . substr(str_replace("\n", ' ', $r['head'] . substr(strip_tags($r['body']), 0, 500)), 0, 800) . "\n"; } }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { if ($rx !== '' && !preg_match($rx, $e->getMessage()) && getenv('DEBUG')) echo '   (Meldung: ' . $e->getMessage() . ")\n"; return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function q1(string $sql, array $a = []) { $st = site_db()->prepare($sql); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return $v; }
function rl(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
function hits_reset(): void { site_db()->exec('DELETE FROM am_hits'); }
function sp(int $id): array { return cs_space_by_id($id); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
me_schema(); fb_schema(); cs_schema();
foreach (['community_wordfilter', 'spaces_enabled', 'spaces_max_per_user', 'spaces_min_age_days'] as $k) set_setting($k, '');
$tag = bin2hex(random_bytes(3));
$mkrole = function (array $perms) use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['CS' . $tag . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rPlain = $mkrole([]); $rRev = $mkrole(['admin.access', 'automod.review']); $rRev2 = $mkrole(['admin.access', 'automod.review']); $rMan = $mkrole(['admin.access', 'automod.manage']); $rSp = $mkrole(['admin.access', 'spaces.manage']);
$rAdmin = (int)$db->query('SELECT id FROM roles WHERE is_system = 1 ORDER BY id LIMIT 1')->fetchColumn();
$U = [];
foreach (['ann' => $rPlain, 'ben' => $rPlain, 'cat' => $rPlain, 'dan' => $rPlain, 'eve' => $rPlain, 'fay' => $rPlain, 'gus' => $rPlain, 'rev' => $rRev, 'rev2' => $rRev2, 'man' => $rMan, 'spm' => $rSp, 'adm' => $rAdmin] as $k => $r)
    $U[$k] = auth_create($k . $tag, 'Test-Passwort-123!', $r, ucfirst($k) . ' ' . $tag);
$L = fn(string $k) => user_load($U[$k]);
// Konten „alt“ machen (Kontoalter-Prüfungen werden extra getestet)
$db->prepare("UPDATE users SET created_at = ? WHERE id <> ?")->execute([date('Y-m-d H:i:s', time() - 30 * 86400), $U['gus']]);

// ---------- Grundlagen ----------
t(isset(PERMISSIONS['spaces.manage'], PERMISSIONS['automod.review'], PERMISSIONS['automod.manage']), 'neue Rechte spaces.manage, automod.review, automod.manage (' . $engine . ')');
t(isset(PAGE_DEFAULTS['spaces.php'], PAGE_DEFAULTS['moderation.php']) && PAGE_DEFAULTS['moderation.php'][4] === 'users', 'Seitenregister: spaces.php, moderation.php');
$tabs = db_tables($db);
t(!array_diff(['cs_spaces', 'cs_members', 'cs_events', 'cs_invites', 'cs_log', 'cs_posts', 'cs_reports', 'am_rules', 'am_queue', 'am_hits', 'am_reports'], $tabs), 'Tabellen angelegt');
t(array_keys(AM_ACTIONS) === ['flag', 'hold', 'hide'], 'Maschine kennt nur markieren / zurückhalten / ausblenden');
$c = am_config_clean(['words_action' => 'delete', 'links_action' => 'ban', 'reports_action' => 'delete', 'spam_action' => 'hide', 'enabled' => 1]);
t($c['words_action'] === 'hold' && $c['links_action'] === 'hold' && $c['reports_action'] === 'hide' && $c['spam_action'] === 'flag', 'Regeln: „löschen/sperren“ lassen sich nicht einstellen');
$amsrc = file_get_contents($root . '/inc/modules/automod.php');
t(!preg_match('/DELETE FROM (cs_posts|feedback_items|user_prefs|users|cs_members)/', $amsrc) && !preg_match('/cs_ban\(|cs_kick\(|fb_purge\(/', $amsrc), 'Auto-Moderation enthält keinen Weg zum Löschen von Inhalten oder Sperren');
$src = '';
foreach (['spaces.php', 'moderation.php', 'inc/modules/spaces.php', 'inc/modules/automod.php', 'inc/admin/am_tab.php', 'docs/tenants-framework.md'] as $f) $src .= file_get_contents($root . '/' . $f);
preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $src, $m);
t(!$m[0], 'keine fest eingetragene E-Mail-Adresse ' . json_encode($m[0]));
t(!preg_match('/\son[a-z]+="/i', file_get_contents($root . '/spaces.php') . file_get_contents($root . '/moderation.php') . file_get_contents($root . '/inc/admin/am_tab.php')), 'keine Inline-Ereignis-Handler (on…=) in den neuen Seiten');

// ---------- Raum anlegen: Opt-in, Grenzen ----------
rl();
$okIn = ['slug' => 'nachtfalter', 'name' => 'Nachtfalter Club', 'descr' => 'Ein Club für ruhige Abende.', 'join_mode' => 'apply', 'visibility' => 'public', 'terms' => '1', 'apply_question' => 'Wer hat dich eingeladen?'];
t(throws(fn() => cs_create($U['ann'], $okIn), '/nicht eingeschaltet/'), 'Dienst aus → kein Raum (Opt-in der Webseite)');
set_setting('spaces_enabled', '1');
t(throws(fn() => cs_create($U['gus'], array_merge($okIn, ['slug' => 'gusraum'])), '/mindestens 3 Tage/'), 'neues Konto: noch kein Raum');
t(throws(fn() => cs_create($U['ann'], array_diff_key($okIn, ['terms' => 1])), '/Bedingungen/'), 'Bedingungen müssen bestätigt werden');
t(throws(fn() => cs_create($U['ann'], array_merge($okIn, ['slug' => 'A b'])), '/Kürzel/'), 'Kürzel prüfen');
t(throws(fn() => cs_create($U['ann'], array_merge($okIn, ['slug' => 'admin'])), '/reserviert/'), 'reserviertes Kürzel');
t(throws(fn() => cs_create($U['ann'], array_merge($okIn, ['slug' => 'team'])), '/reserviert/'), 'reserviertes Kürzel „team“ für normales Konto gesperrt');
t(!roles_is_owner(user_load($U['ann'])), 'Testkonto ann ist nicht die Besitzerin');
$ownerId = roles_owner_id();
if ($ownerId > 0) {   // Besitzerin darf reservierte Kürzel anlegen (Einmal-Raum, danach aufräumen)
    $o = user_load($ownerId); $db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 30 * 86400), $ownerId]); rl();
    $okOwn = false; $idO = 0;
    try { $idO = cs_create($ownerId, array_merge($okIn, ['slug' => 'team', 'name' => 'Team-Raum'])); $okOwn = $idO > 0; } catch (Throwable $e) { echo '   (Besitzerin: ' . $e->getMessage() . ")\n"; }
    t($okOwn, 'Besitzerin darf reserviertes Kürzel „team“ anlegen');
    t(throws(fn() => me_profile_save($U['ann'], ['public' => 1, 'slug' => 'ghostnode']), '/reserviert/'), 'Profil-Adresse „ghostnode“ für normales Konto gesperrt');
    $okMe = true; try { me_profile_save($ownerId, ['public' => 1, 'slug' => 'ghostnode']); } catch (Throwable $e) { $okMe = false; echo '   (' . $e->getMessage() . ")\n"; }
    t($okMe, 'Besitzerin darf reservierte Profil-Adresse nutzen');
    if ($idO) { $db->prepare('DELETE FROM cs_members WHERE space_id = ?')->execute([$idO]); $db->prepare('DELETE FROM cs_spaces WHERE id = ?')->execute([$idO]); }
}
t(throws(fn() => cs_create($U['ann'], array_merge($okIn, ['vrc_group' => 'grp_<x>'])), '/Gruppen-ID/'), 'VRChat-Gruppen-ID prüfen');
t(throws(fn() => cs_create(0, $okIn), '/anmelden/'), 'ohne Konto kein Raum');
$A = cs_create($U['ann'], array_merge($okIn, ['vrc_group' => 'grp_12345678-1234-1234-1234-123456789abc']));
$B = cs_create($U['ben'], array_merge($okIn, ['slug' => 'sternwarte', 'name' => 'Sternwarte', 'join_mode' => 'open']));
t($A > 0 && $B > 0 && sp($A)['owner_id'] === $U['ann'] && cs_rank(sp($A), $U['ann']) === 4 && sp($A)['terms_version'] === CS_TERMS_VERSION, 'Räume angelegt, Besitzer:in mit Rang 4, Bedingungen gespeichert');
t(throws(fn() => cs_create($U['ann'], array_merge($okIn, ['slug' => 'zweiter-raum'])), '/24 Stunden/'), 'ein neuer Raum je 24 Std.');
t(throws(fn() => cs_create($U['cat'], array_merge($okIn, ['slug' => 'nachtfalter'])), '/vergeben/'), 'Kürzel eindeutig');
$db->prepare('UPDATE cs_spaces SET created = created - 172800 WHERE owner_id = ?')->execute([$U['ann']]);
set_setting('spaces_max_per_user', '1');
t(throws(fn() => cs_create($U['ann'], array_merge($okIn, ['slug' => 'zweiter-raum'])), '/Höchstens 1/'), 'höchstens N Räume je Konto');
set_setting('spaces_max_per_user', '');
t(q1("SELECT COUNT(*) FROM audit_log WHERE action = 'Community-Raum' AND detail LIKE ?", ['%nachtfalter%']) >= 1, 'Anlegen steht im Protokoll der Webseite');

// ---------- Mitgliedschaft ----------
rl();
$sA = sp($A); $sB = sp($B);
t(throws(fn() => cs_join($U['cat'], $sA, 'kurz'), '/mindestens 10/'), 'Anfrage braucht ein paar Worte');
t(str_contains(cs_join($U['cat'], $sA, 'Ich bin Cat und mag ruhige Abende.'), 'Anfrage') && cs_role($sA, $U['cat']) === 'pending' && cs_rank($sA, $U['cat']) === 0, 'Anfrage offen, noch kein Rang');
t(throws(fn() => cs_join($U['cat'], $sA, 'Noch einmal angefragt bitte.'), '/schon beim Team/'), 'keine doppelte Anfrage');
t(str_contains(cs_join($U['eve'], $sB, ''), 'Willkommen') && cs_rank($sB, $U['eve']) === 1, 'offener Raum: sofort Mitglied');
t(throws(fn() => cs_decide_application($U['eve'], $sA, $U['cat'], true), '/Rolle/'), 'Fremde (ohne Rolle in A) entscheiden keine Anfragen');
t(throws(fn() => cs_decide_application($U['ben'], $sA, $U['cat'], true), '/Rolle/'), 'Besitzer:in von B hat in A keine Rechte');
cs_decide_application($U['ann'], $sA, $U['cat'], true);
cs_join($U['dan'], $sA, 'Dan möchte auch gerne dabei sein.'); cs_decide_application($U['ann'], $sA, $U['dan'], true);
cs_join($U['fay'], $sA, 'Fay ist neu hier und neugierig.'); cs_decide_application($U['ann'], $sA, $U['fay'], true);
t(cs_rank($sA, $U['cat']) === 1 && cs_rank($sA, $U['dan']) === 1, 'Anfragen angenommen');

// ---------- Rollen (nur in diesem Raum) ----------
rl();
cs_set_role($U['ann'], $sA, $U['cat'], 'admin');
t(cs_rank($sA, $U['cat']) === 3 && cs_rank($sB, $U['cat']) === 0, 'Rolle „Verwaltung“ gilt nur in A');
t(throws(fn() => cs_set_role($U['cat'], $sA, $U['dan'], 'admin'), '/unter deiner eigenen/'), 'Verwaltung vergibt keine Verwaltung');
cs_set_role($U['cat'], $sA, $U['dan'], 'mod');
t(cs_rank($sA, $U['dan']) === 2, 'Verwaltung ernennt Moderation');
t(throws(fn() => cs_set_role($U['dan'], $sA, $U['fay'], 'mod'), '/Rolle/'), 'Moderation vergibt keine Rollen');
t(throws(fn() => cs_kick($U['cat'], $sA, $U['ann'], 'x'), '/nicht/'), 'die Besitzer:in kann niemand entfernen');
t(throws(fn() => cs_kick($U['dan'], $sA, $U['cat'], 'x'), '/niedrigerer Rolle/'), 'Moderation fasst Verwaltung nicht an');
t(throws(fn() => cs_kick($U['adm'], $sA, $U['fay'], 'x'), '/Rolle/'), 'Administrator der Webseite hat im Raum keine Rechte');
t(throws(fn() => cs_members_list($sA, $U['adm']), '/Rolle/') && throws(fn() => cs_log_list($sA, $U['spm']), '/Rolle/'), 'Webseiten-Admin/Plattform sehen weder Mitgliederliste noch Protokoll');
t(throws(fn() => cs_members_list($sB, $U['cat']), '/Rolle/'), 'Verwaltung von A sieht die Mitglieder von B nicht');
$ml = cs_members_list($sA, $U['fay']);
t(count($ml) === 4 && !isset($ml[0]['can']) && !isset($ml[0]['application']), 'Mitglied sieht Liste ohne Team-Daten');
$ml = cs_members_list($sA, $U['cat']);
$byId = array_column($ml, null, 'user_id');
t($byId[$U['fay']]['can']['ban'] && $byId[$U['fay']]['can']['roles'] === ['member', 'mod'] && !$byId[$U['ann']]['can']['kick'] && !$byId[$U['cat']]['can']['ban'], 'Team-Aktionen je Zeile nach Rang');

// ---------- Sperren, Einladungen ----------
rl();
t(throws(fn() => cs_ban($U['dan'], $sA, $U['fay'], ''), '/Grund/'), 'Sperre braucht einen Grund');
cs_ban($U['dan'], $sA, $U['fay'], 'Spam im Chat');
t(cs_role($sA, $U['fay']) === 'banned' && throws(fn() => cs_join($U['fay'], $sA, 'Bitte lasst mich wieder rein.'), '/gesperrt/'), 'gesperrt: kein erneuter Beitritt');
$code = cs_invite_new($U['cat'], $sA, 2, 7);
t(preg_match('/^[a-z0-9]{14}$/', $code) === 1 && throws(fn() => cs_invite_new($U['dan'], $sA, 1, 1), '/Rolle/'), 'Einladungslink: Verwaltung ja, Moderation nein');
t(throws(fn() => cs_invite_accept($U['fay'], $code), '/gesperrt/'), 'Einladung hebt eine Sperre nicht auf');
[$sx, $mm] = cs_invite_accept($U['eve'], $code);
t((int)$sx['id'] === $A && cs_rank(sp($A), $U['eve']) === 1, 'Einladung: direkt Mitglied (auch bei Anfrage-Raum)');
rl(); cs_invite_accept($U['ben'], $code);
t(throws(fn() => cs_invite_accept($U['gus'], $code), '/aufgebraucht/'), 'Einladung: höchstens N-mal nutzbar');
$c2 = cs_invite_new($U['ann'], $sA, 5, 1);
$db->prepare('UPDATE cs_invites SET expires = ? WHERE code = ?')->execute([time() - 5, $c2]);
t(cs_invite_find($c2) === null, 'abgelaufene Einladung ungültig');
rl();
cs_set_role($U['cat'], $sA, $U['dan'], 'member');
t(throws(fn() => cs_unban($U['dan'], sp($A), $U['fay']), '/Rolle/'), 'Mitglied hebt keine Sperre auf');
cs_set_role($U['cat'], $sA, $U['dan'], 'mod');
$db->prepare('UPDATE cs_members SET decided_by = ? WHERE space_id = ? AND user_id = ?')->execute([$U['cat'], $A, $U['fay']]);   // von der Verwaltung gesperrt
t(throws(fn() => cs_unban($U['dan'], sp($A), $U['fay']), '/sperrenden Person/'), 'Sperre der Verwaltung hebt Moderation nicht auf');
cs_unban($U['cat'], sp($A), $U['fay']);
t(cs_role(sp($A), $U['fay']) === '', 'Verwaltung hebt Sperre auf');
cs_ban($U['dan'], sp($A), $U['fay'], 'wieder gesperrt');

// ---------- Termine ----------
rl();
$e1 = cs_event_save($U['dan'], $sA, ['title' => 'Offener Abend', 'starts' => date('Y-m-d H:i', time() + 86400), 'visibility' => 'public', 'location' => 'Welt „Teehaus“']);
$e2 = cs_event_save($U['dan'], $sA, ['title' => 'Team-Treffen', 'starts' => date('Y-m-d H:i', time() + 2 * 86400), 'visibility' => 'members']);
t(throws(fn() => cs_event_save($U['eve'], $sA, ['title' => 'Nicht erlaubt', 'starts' => date('Y-m-d H:i', time() + 86400)]), '/Rolle/'), 'Mitglieder legen keine Termine an');
t(throws(fn() => cs_event_save($U['dan'], $sA, ['title' => 'Ende vorher', 'starts' => date('Y-m-d H:i', time() + 86400), 'ends' => date('Y-m-d H:i', time() + 3600)]), '/Ende/'), 'Ende nach Beginn');
$pubEv = array_map('intval', array_column(cs_events(sp($A), 0), 'id')); $memEv = array_map('intval', array_column(cs_events(sp($A), $U['eve']), 'id'));
t(in_array($e1, $pubEv) && !in_array($e2, $pubEv) && in_array($e2, $memEv), 'öffentliche Termine für alle, Mitglieder-Termine nur für Mitglieder');
t(array_column(cs_events(sp($B), 0), 'id') === [], 'Termine von A erscheinen nicht in B');
t(throws(fn() => cs_event_cancel($U['ben'], $sB, $e1), '/nicht gefunden/'), 'Termin von A über B absagen geht nicht');
cs_event_cancel($U['dan'], $sA, $e2);

// ---------- Auto-Moderation in Räumen ----------
rl(); hits_reset();
$sA = sp($A); $sB = sp($B);
am_config_save($A, ['enabled' => 1, 'words' => "schlimmwort\nzweitwort", 'words_action' => 'hold', 'links_max' => 1, 'links_action' => 'hold', 'short_action' => 'flag', 'new_days' => 0, 'spam_action' => 'flag', 'rate_n' => 4, 'rate_min' => 10, 'rate_action' => 'hold', 'reports_n' => 2, 'reports_action' => 'hide'], $U['cat']);
t(throws(fn() => cs_automod_save($U['dan'], $sA, ['enabled' => 1]), '/Rolle/'), 'Regeln einstellen: nur Verwaltung');
$p1 = cs_post_create($U['eve'], $sA, 'Hallo zusammen, schöner Abend heute!');
t($p1['state'] === 'visible' && $p1['action'] === 'none', 'normaler Beitrag sofort sichtbar');
$p2 = cs_post_create($U['eve'], $sA, 'Das ist ein s.c.h.l.i.m.m.w.o.r.t hier');
t($p2['state'] === 'held' && str_contains($p2['reason'], 'Wortliste'), 'Wortliste (auch mit Punkten) → zurückgehalten');
$p3 = cs_post_create($U['eve'], $sA, 'Schaut mal https://a.example/x und https://b.example/y');
t($p3['state'] === 'held', 'mehr Links als erlaubt → zurückgehalten');
$p4 = cs_post_create($U['dan'], $sA, 'Unser Server: discord.gg/abcdef');
t($p4['state'] === 'visible' && $p4['action'] === 'flag', 'Einladungslink → nur markiert (bleibt sichtbar)');
$p5 = cs_post_create($U['ben'], $sA, 'DAS IST ALLES IN GROSSBUCHSTABEN GESCHRIEBEN');
t($p5['action'] === 'flag' && $p5['state'] === 'visible', 'Großbuchstaben → markiert');
t(cs_post_create($U['ben'], $sB, 'Das ist ein schlimmwort in B')['state'] === 'visible', 'Wortliste von A gilt nicht in B (Regeln je Raum)');
hits_reset(); rl();
for ($i = 1; $i <= 5; $i++) $last = cs_post_create($U['dan'], $sA, 'Beitrag Nummer ' . $i . ' von Dan');
t($last['state'] === 'held' && str_contains($last['reason'], 'kurzer Zeit'), 'Raten-Ausreißer → zurückgehalten');
hits_reset(); rl();
foreach ([1, 2, 3] as $i) $d = cs_post_create($U['ben'], $sA, 'Kauft meine Sachen jetzt');
t($d['action'] === 'flag' && str_contains($d['reason'], 'gleicher Text'), 'gleicher Text mehrfach → markiert');
hits_reset(); rl();
// neue Konten mit Link
am_config_save($A, am_config($A) + ['new_days' => 7], $U['cat']);
$cfgA = am_config($A); $cfgA['new_days'] = 7; am_config_save($A, $cfgA, $U['cat']);
cs_join($U['gus'], $sB, '');
$db->prepare('UPDATE cs_members SET space_id = ? WHERE space_id = ? AND user_id = ?')->execute([$A, $B, $U['gus']]);   // gus testweise in A
t(cs_post_create($U['gus'], sp($A), 'Mein Link https://a.example/z')['state'] === 'held' && cs_post_create($U['eve'], sp($A), 'Mein Link https://a.example/q')['state'] === 'visible', 'Link von neuem Konto → zurückgehalten, älteres Konto nicht');
$cfgA['new_days'] = 0; am_config_save($A, $cfgA, $U['cat']);
// Sichtbarkeit
$boardEve = cs_board(sp($A), $U['eve']); $boardBen = cs_board(sp($A), $U['ben']);
$idsEve = array_column($boardEve, 'id'); $idsBen = array_column($boardBen, 'id');
t(in_array($p2['id'], $idsEve) && !in_array($p2['id'], $idsBen) && in_array($p1['id'], $idsBen), 'zurückgehaltene Beiträge sieht nur die Person selbst');
$own = array_values(array_filter($boardEve, fn($x) => $x['id'] === $p2['id']))[0];
t(str_contains($own['notice'], 'wartet auf Prüfung') && str_contains($own['notice'], 'Wortliste') && !str_contains($own['notice'], 'schlimmwort'), 'Hinweis an die Person: Stand + Grund, ohne das getroffene Wort');
t(throws(fn() => cs_board(sp($A), $U['gus'] + 100000), '/Rolle/') && throws(fn() => cs_board(sp($B), $U['cat']), '/Rolle/'), 'Pinnwand nur für Mitglieder des Raums');

// ---------- Prüfen: Rechte je Raum ----------
$qA = am_queue($L('dan'), $A);
t(count($qA) >= 6 && !array_filter($qA, fn($x) => $x['scope_id'] !== $A), 'Warteschlange von A enthält nur Einträge aus A');
t(throws(fn() => am_queue($L('ben'), $A), '/Prüfrechte/'), 'Besitzer:in von B sieht die Warteschlange von A nicht');
t(throws(fn() => am_queue($L('eve'), $A), '/Prüfrechte/'), 'einfache Mitglieder prüfen nicht');
t(throws(fn() => am_queue($L('adm'), $A), '/Prüfrechte/') && throws(fn() => am_queue($L('rev'), $A), '/Prüfrechte/'), 'Admin / automod.review der Webseite prüfen keine Räume');
t(!am_can_review($L('dan'), 0) && throws(fn() => am_queue($L('dan'), 0), '/Prüfrechte/'), 'Moderation eines Raums prüft nicht die Webseite');
$entry = fn(int $ref, string $kind = 'space_post') => (int)q1("SELECT id FROM am_queue WHERE kind = ? AND ref = ? ORDER BY id DESC LIMIT 1", [$kind, $ref]);
$q2 = $entry($p2['id']);
t(throws(fn() => am_decide($q2, $L('ben'), 'approve', ''), '/Prüfrechte/'), 'Entscheiden über fremden Raum verweigert');
t(throws(fn() => am_decide($q2, $L('dan'), 'reject', ''), '/Grund/'), 'Ablehnen braucht einen Grund');
t(throws(fn() => am_decide($entry($p4['id']), $L('dan'), 'approve', ''), '/eigene/'), 'über eigene Inhalte entscheidet jemand anderes');
am_decide($q2, $L('dan'), 'reject', 'Beleidigung');
t(cs_post($p2['id'])['state'] === 'rejected' && cs_post($p2['id']) !== null, 'Ablehnen: Beitrag bleibt verborgen, wird NICHT gelöscht');
t(throws(fn() => am_decide($q2, $L('cat'), 'approve', ''), '/schon entschieden/'), 'keine doppelte Entscheidung');
am_decide($entry($p3['id']), $L('dan'), 'approve', 'ok');
t(cs_post($p3['id'])['state'] === 'visible', 'Freigeben: sichtbar');
t(q1("SELECT COUNT(*) FROM cs_log WHERE space_id = ? AND action = 'Auto-Moderation'", [$A]) >= 2 && q1("SELECT COUNT(*) FROM audit_log WHERE action = 'Auto-Moderation' AND detail LIKE ?", ['%Nachtfalter%']) >= 2, 'Entscheidungen im Raum-Protokoll und im Protokoll der Webseite');

// ---------- Einspruch (Vier-Augen) ----------
rl();
$notes = am_notices($U['eve']);
$nRej = array_values(array_filter($notes, fn($x) => $x['id'] === $q2))[0] ?? null;
t($nRej && $nRej['status'] === 'rejected' && $nRej['decision'] === 'Beleidigung' && $nRej['can_appeal'] && !isset($nRej['detail']), 'Hinweis: abgelehnt mit Grund, Einspruch möglich, keine Prüfer-Details');
t(!array_filter(am_notices($U['ben']), fn($x) => $x['id'] === $q2), 'andere sehen den Hinweis nicht');
t(throws(fn() => am_appeal($q2, $U['ben'], 'Ich lege für Eve Einspruch ein.'), '/nicht gefunden/'), 'Einspruch nur durch die betroffene Person');
t(throws(fn() => am_appeal($q2, $U['eve'], 'kurz'), '/begründen/'), 'Einspruch braucht Begründung');
am_appeal($q2, $U['eve'], 'Das war ein Zitat aus einem Film, keine Beleidigung.');
t(throws(fn() => am_appeal($q2, $U['eve'], 'Noch ein Einspruch dazu bitte.'), '/schon Einspruch/'), 'nur ein Einspruch');
t(throws(fn() => am_appeal_decide($q2, $L('dan'), true, ''), '/Vier-Augen/'), 'Vier-Augen: wer abgelehnt hat, entscheidet nicht über den Einspruch');
t(throws(fn() => am_appeal_decide($q2, $L('cat'), false, ''), '/begründen/'), 'Ablehnen des Einspruchs braucht Begründung');
am_appeal_decide($q2, $L('cat'), true, 'Zitat, passt');
t(cs_post($p2['id'])['state'] === 'visible' && am_entry($q2)['appeal_status'] === 'accepted', 'Einspruch angenommen → sichtbar');
$p6 = cs_post_create($U['eve'], sp($A), 'Noch ein zweitwort Beitrag');
am_decide($entry($p6['id']), $L('dan'), 'reject', 'nicht erwünscht');
$db->prepare('UPDATE am_queue SET decided = ? WHERE id = ?')->execute([time() - 31 * 86400, $entry($p6['id'])]);
t(throws(fn() => am_appeal($entry($p6['id']), $U['eve'], 'Bitte noch einmal ansehen, danke.'), '/frist/i'), 'Einspruchsfrist 30 Tage');

// ---------- Meldungen → ausblenden bis zur Prüfung ----------
rl();
t(throws(fn() => cs_post_report($U['eve'], sp($A), $p1['id'], 'spam'), '/Eigene/'), 'eigene Inhalte nicht melden');
t(throws(fn() => cs_post_report($U['eve'], sp($A), $p1['id'], 'quatsch'), '/Grund/') , 'Meldegrund prüfen');
t(throws(fn() => cs_post_report($U['ben'], sp($B), $p1['id'], 'spam'), '/nicht gefunden/'), 'Beitrag aus A kann nicht über B gemeldet werden');
cs_post_report($U['dan'], sp($A), $p1['id'], 'spam');
cs_post_report($U['dan'], sp($A), $p1['id'], 'spam');   // gleiche Person zählt einmal
t(cs_post($p1['id'])['state'] === 'visible', 'eine Person zählt nur einmal');
$msgR = cs_post_report($U['ben'], sp($A), $p1['id'], 'abuse');
t(cs_post($p1['id'])['state'] === 'hidden' && str_contains($msgR, 'ausgeblendet'), 'Meldeschwelle erreicht → ausgeblendet bis zur Prüfung (nicht gelöscht)');
$qr = $entry($p1['id']);
t(am_entry($qr)['action'] === 'hide' && str_contains(am_entry($qr)['detail'], '2 Meldungen'), 'Eintrag in der Warteschlange mit Meldegründen');
am_decide($qr, $L('cat'), 'approve', 'harmlos');
t(cs_post($p1['id'])['state'] === 'visible', 'nach Freigabe wieder sichtbar');

// ---------- menschliche Moderation an Beiträgen ----------
rl();
t(throws(fn() => cs_post_mod($U['eve'], sp($A), $p4['id'], 'hide', 'weg damit'), '/Rolle/'), 'Mitglieder blenden nichts aus');
t(throws(fn() => cs_post_mod($U['dan'], sp($A), $p1['id'], 'hide', ''), '/Grund/'), 'Ausblenden braucht Grund');
cs_post_mod($U['dan'], sp($A), $p5['id'], 'hide', 'Großbuchstaben-Spam');
t(cs_post($p5['id'])['state'] === 'rejected' && array_filter(am_notices($U['ben']), fn($x) => $x['decision'] === 'Großbuchstaben-Spam'), 'Team blendet aus → Hinweis mit Grund an die Person');
t(throws(fn() => cs_post_delete_own($U['dan'], $p1['id']), '/nicht gefunden/'), 'fremde Beiträge löschen geht nicht');
$cm = cs_post_create($U['ben'], sp($A), 'Ein Kommentar zum Abend', $p1['id']);
t($cm['state'] === 'visible' && count(array_values(array_filter(cs_board(sp($A), $U['ben']), fn($x) => $x['id'] === $p1['id']))[0]['comments']) === 1, 'Kommentare');
t(throws(fn() => cs_post_create($U['ben'], sp($B), 'Kommentar über B', $p1['id']), '/nicht gefunden/'), 'Kommentar an Beitrag aus anderem Raum geht nicht');

// ---------- Webseite: Rückmeldungen und Profiltexte ----------
rl(); hits_reset();
set_setting('community_wordfilter', 'pfuiwort');
am_config_save(0, ['enabled' => 1, 'site_words' => 1, 'words_action' => 'hold', 'links_max' => 3, 'links_action' => 'hold', 'short_action' => 'flag', 'new_days' => 0, 'spam_action' => 'flag', 'rate_n' => 20, 'rate_min' => 10, 'rate_action' => 'hold', 'reports_n' => 3, 'reports_action' => 'hide'], $U['man']);
$fid = fb_create($U['fay'], ['kind' => 'idea', 'product' => 'web', 'title' => 'Idee mit Kurzlink drin', 'body' => 'Bitte schaut euch bit.ly/abc123 an, das wäre toll.', 'app_version' => '']);
t((int)fb_row($fid)['hold'] === 0 && $entry($fid, 'feedback') > 0, 'Rückmeldung mit Kurzlink: sichtbar, aber markiert');
$fid2 = fb_create($U['fay'], ['kind' => 'idea', 'product' => 'web', 'title' => 'Idee mit Pfuiwort drin', 'body' => 'Dieser Text enthält das pfuiwort und mehr.', 'app_version' => '']);
$qf = $entry($fid2, 'feedback');
t((int)fb_row($fid2)['hold'] === 1 && $qf > 0 && am_entry($qf)['scope_id'] == 0, 'Rückmeldung mit Wort der Webseiten-Liste: zurückgehalten + Warteschlange der Webseite');
t(throws(fn() => am_decide($qf, $L('dan'), 'approve', ''), '/Prüfrechte/'), 'Raum-Moderation prüft keine Webseiten-Einträge');
am_decide($qf, $L('rev'), 'approve', 'ok');
t((int)fb_row($fid2)['hold'] === 0, 'Freigabe durch automod.review → sichtbar');
// Profiltext
me_profile_save($U['gus'], ['slug' => 'gus' . $tag, 'public' => 1, 'bio' => 'Ich mag das pfuiwort sehr', 'pub' => ['bio']]);
$pub = me_public('gus' . $tag);
$qp = $entry($U['gus'], 'profile');
t($pub && $pub['bio'] === '' && $qp > 0 && me_bio_held(me_get($U['gus'])['d']), 'Profiltext zurückgehalten: öffentlich leer bis zur Prüfung');
am_decide($qp, $L('rev'), 'reject', 'Bitte ohne Schimpfwort');
t(me_public('gus' . $tag)['bio'] === '' && throws(fn() => am_appeal_decide($qp, $L('rev'), true, ''), '/Kein offener/'), 'abgelehnt: bleibt verborgen');
am_appeal($qp, $U['gus'], 'Das Wort ist ein Name aus einem Spiel.');
t(throws(fn() => am_appeal_decide($qp, $L('rev'), true, ''), '/Vier-Augen/'), 'Vier-Augen auch auf der Webseite');
am_appeal_decide($qp, $L('rev2'), true, 'Name aus Spiel');
t(me_public('gus' . $tag)['bio'] === 'Ich mag das pfuiwort sehr', 'Einspruch angenommen → Profiltext öffentlich');
me_profile_save($U['gus'], ['slug' => 'gus' . $tag, 'public' => 1, 'bio' => 'Ganz harmloser neuer Text', 'pub' => ['bio']]);
t(me_public('gus' . $tag)['bio'] === 'Ganz harmloser neuer Text', 'neuer harmloser Text sofort sichtbar');
set_setting('community_wordfilter', '');

// ---------- Export / Löschen / Plattform ----------
rl();
t(throws(fn() => cs_export($U['cat'], sp($A)), '/Rolle/') && throws(fn() => cs_export($U['adm'], sp($A)), '/Rolle/'), 'Export nur durch die Besitzer:in (auch nicht Admin der Webseite)');
$ex = cs_export($U['ann'], sp($A));
$exj = json_encode($ex);
t($ex['format'] === 'ghostnode-community-space-1' && count($ex['members']) >= 5 && count($ex['posts']) >= 5 && count($ex['events']) === 2 && isset($ex['automod']['rules']) && count($ex['automod']['queue']) >= 5, 'Export: Mitglieder, Beiträge, Termine, Auto-Moderation');
t(!str_contains($exj, 'Sternwarte') && !str_contains($exj, 'schlimmwort in B') && !str_contains($exj, 'password') && !str_contains($exj, 'pfuiwort'), 'Export enthält nichts aus anderen Räumen/der Webseite, keine Passwörter');
$ue = cs_export_user($U['eve']);
t(count($ue['memberships']) === 2 && count($ue['posts']) >= 3 && isset(me_export($L('eve'))['community_spaces'], me_export($L('eve'))['automod']), 'Export der Person (Datenschutz-Center) enthält Räume und Moderations-Hinweise');
// Plattform-Sperre
t(throws(fn() => cs_platform_suspend($L('rev'), $A, true, 'Test'), '/Recht/'), 'Sperren nur mit spaces.manage');
t(throws(fn() => cs_platform_suspend($L('spm'), $A, true, ''), '/Grund/'), 'Sperre braucht Grund');
cs_platform_suspend($L('spm'), $A, true, 'Missbrauchs-Meldung');
$sA = sp($A);
t(throws(fn() => cs_post_create($U['eve'], $sA, 'Darf ich noch schreiben?'), '/gesperrt/') && throws(fn() => cs_join($U['gus'], $sA, 'Hallo, ich möchte gern rein.'), '/gesperrt/') && !am_can_review($L('dan'), $A), 'gesperrter Raum: keine Aktionen, keine Prüfung');
t(is_array(cs_export($U['ann'], $sA)), 'gesperrter Raum: Besitzer:in kann weiter exportieren');
cs_platform_report($U['eve'], sp($B), 'scam', 'Phishing-Links');
$ov = cs_platform_overview($L('spm'));
t(count($ov['reports']) === 1 && !isset($ov['spaces'][0]['descr']) && !isset($ov['spaces'][0]['rules']), 'Plattform-Übersicht: Meldungen + Eckdaten, keine Inhalte');
cs_platform_suspend($L('spm'), $A, false, '');
// Konto löschen: Raum geht an die Verwaltung
rl();
$xs = cs_create($U['dan'], array_merge($okIn, ['slug' => 'dan-raum', 'name' => 'Dans Raum', 'join_mode' => 'open']));
cs_join($U['eve'], sp($xs), ''); cs_set_role($U['dan'], sp($xs), $U['eve'], 'admin');
$ys = cs_create($U['fay'], array_merge($okIn, ['slug' => 'fay-raum', 'name' => 'Fays Raum']));
$res = cs_delete_user($U['dan']); cs_delete_user($U['fay']);
t($res['moved'] === 1 && sp($xs)['owner_id'] === $U['eve'] && cs_space_by_id($ys) === null && cs_rank(sp($A), $U['dan']) === 0 && (int)q1('SELECT COUNT(*) FROM cs_posts WHERE user_id = ?', [$U['dan']]) === 0, 'Konto gelöscht: Raum an Verwaltung übertragen, ohne Nachfolge gelöscht, Beiträge weg');
t((int)q1('SELECT COUNT(*) FROM cs_log WHERE actor_id = ?', [$U['dan']]) === 0, 'Protokoll anonymisiert');
// Raum löschen
rl();
t(throws(fn() => cs_delete($U['cat'], sp($A), 'nachtfalter'), '/Rolle/'), 'Löschen nur durch die Besitzer:in');
t(throws(fn() => cs_delete($U['ann'], sp($A), 'falsch'), '/Kürzel/'), 'Löschen braucht Bestätigung mit dem Kürzel');
// ---------- HTTP (eingebauter PHP-Server, gleiche Datenbank) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["spaces.php", "moderation.php", "admin.php", "me.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; if (!is_file($jar)) req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    rl();
    $r = req('/spaces.php');
    t($r['code'] === 200 && str_contains($r['body'], 'class="cs-grid nx-masonry"') && preg_match('/class="cs-card sz-(s|m|l|xl)/', $r['body']) && str_contains($r['body'], 'Nachtfalter Club') && str_contains($r['body'], 'Sternwarte'), 'spaces.php: Liste im 4er-Raster');
    $r = req('/spaces.php?new=1');
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next='), 'Anlegen ohne Anmeldung → Anmeldung');
    $r = req('/spaces.php?s=nachtfalter');
    t($r['code'] === 200 && str_contains($r['body'], 'Offener Abend') && !str_contains($r['body'], 'Team-Treffen') && !str_contains($r['body'], 'tab=members') && !str_contains($r['body'], 'Hallo zusammen'), 'Gäste: Überblick + öffentliche Termine, keine Mitglieder/Pinnwand');
    $r = req('/spaces.php?s=nachtfalter&tab=members');
    t($r['code'] === 403 && !str_contains($r['body'], 'Cat ' . $tag), 'Gäste: Mitgliederliste verweigert (403)');
    $jb = $login('ben');   // Mitglied in A (über Einladung), Besitzer:in von B
    $r = req('/spaces.php?s=nachtfalter&tab=board', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'Hallo zusammen') && !str_contains($r['body'], 'tab=review') && !str_contains($r['body'], 'tab=settings'), 'Mitglied: Pinnwand, aber keine Team-Bereiche');
    $r = req('/spaces.php?s=nachtfalter&tab=review', $jb);
    t($r['code'] === 403 && !str_contains($r['body'], 'Prüf-Warteschlange'), 'Mitglied: Prüfen verweigert');
    // Querzugriff: Eintrag aus A über den eigenen Raum B entscheiden
    $pB = cs_post_create($U['eve'], sp($B), 'Hier ist ein Text mit vielen Links https://x.example/1 https://x.example/2 https://x.example/3 https://x.example/4');
    $qB = $entry($pB['id']);
    $pA = cs_post_create($U['eve'], sp($A), 'Wieder ein schlimmwort in A');
    $qA2 = $entry($pA['id']);
    rl();
    $r = req('/spaces.php', $jb, ['action' => 'am_decide', 's' => 'sternwarte', 'tab' => 'review', 'id' => $qA2, 'decision' => 'approve', 'reason' => ''], $same);
    t($r['code'] === 302 && am_entry($qA2)['status'] === 'open' && cs_post($pA['id'])['state'] === 'held', 'Querzugriff: Eintrag aus A über Raum B freigeben → verweigert');
    $r = req('/spaces.php', $jb, ['action' => 'am_decide', 's' => 'nachtfalter', 'tab' => 'review', 'id' => $qA2, 'decision' => 'approve', 'reason' => ''], $same);
    t(am_entry($qA2)['status'] === 'open', 'Mitglied ohne Rolle kann in A nicht entscheiden');
    $r = req('/spaces.php', $jb, ['action' => 'am_decide', 's' => 'sternwarte', 'tab' => 'review', 'id' => $qB, 'decision' => 'approve', 'reason' => ''], $same, false);
    t($r['code'] === 403 && am_entry($qB)['status'] === 'open', 'ohne CSRF-Token → 403');
    $r = req('/spaces.php', $jb, ['action' => 'am_decide', 's' => 'sternwarte', 'tab' => 'review', 'id' => $qB, 'decision' => 'approve', 'reason' => ''], $same);
    t(am_entry($qB)['status'] === 'approved' && cs_post($pB['id'])['state'] === 'visible', 'Besitzer:in von B entscheidet über Einträge in B');
    $r = req('/spaces.php?s=sternwarte&tab=review&q=done', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'x.example') && !str_contains($r['body'], 'schlimmwort in A'), 'Warteschlange von B zeigt nichts aus A');
    // Anlegen über das Formular
    $jc = $login('cat');
    $r = req('/spaces.php', $jc, ['action' => 'create', 'slug' => 'katzen-ecke', 'name' => 'Katzen-Ecke', 'descr' => 'Miau', 'join_mode' => 'invite', 'visibility' => 'unlisted', 'terms' => '1'], $same);
    t($r['code'] === 302 && str_contains($r['head'], 's=katzen-ecke') && cs_space('katzen-ecke') !== null, 'Raum über das Formular angelegt');
    $r = req('/spaces.php?s=katzen-ecke', $jc);
    t(str_contains($r['body'], 'noindex') && str_contains($r['body'], 'tab=data') && str_contains($r['body'], 'tab=settings'), 'Besitzer:in: alle Bereiche; nicht gelistet → noindex');
    $r = req('/spaces.php?s=katzen-ecke&tab=settings', $jc);
    t(str_contains($r['body'], 'name="reports_n"') && str_contains($r['body'], 'nie automatisch'), 'Einstellungen mit Regeln der Auto-Moderation');
    $r = req('/spaces.php', $jc, ['action' => 'export', 's' => 'katzen-ecke'], $same);
    $ej = json_decode($r['body'], true);
    t($r['code'] === 200 && str_contains($r['head'], 'attachment') && ($ej['space']['slug'] ?? '') === 'katzen-ecke', 'Export als Download');
    $r = req('/spaces.php', $jb, ['action' => 'export', 's' => 'katzen-ecke'], $same);
    t($r['code'] === 302 && !str_contains($r['body'], '"members"'), 'Export durch Fremde verweigert');
    $r = req('/spaces.php', $jc, ['action' => 'delete', 's' => 'katzen-ecke', 'confirm' => 'katzen-ecke'], $same);
    t(cs_space('katzen-ecke') === null && (int)q1("SELECT COUNT(*) FROM audit_log WHERE action = 'Community-Raum gelöscht' AND detail LIKE ?", ['%katzen-ecke%']) === 1, 'Raum gelöscht (mit Protokoll-Eintrag)');
    // Moderations-Hinweise
    $r = req('/moderation.php');
    t($r['code'] === 302, 'moderation.php ohne Anmeldung → Anmeldung');
    $je = $login('eve');
    $r = req('/moderation.php', $je);
    t($r['code'] === 200 && str_contains($r['body'], 'class="amp-grid nx-masonry"') && str_contains($r['body'], 'Raum „Nachtfalter Club“') && str_contains($r['body'], 'Wortliste') && !str_contains($r['body'], 'Kauft meine Sachen'), 'Hinweise: eigene Einträge mit Grund, nicht die anderer');
    t((int)q1('SELECT COUNT(*) FROM am_queue WHERE user_id = ? AND seen = 0', [$U['eve']]) === 0, 'Hinweise als gesehen markiert');
    $p7 = cs_post_create($U['eve'], sp($A), 'Und noch ein schlimmwort');
    am_decide($entry($p7['id']), $L('cat'), 'reject', 'Wortliste');
    $r = req('/moderation.php', $je, ['action' => 'appeal', 'id' => $entry($p7['id']), 'text' => 'Bitte noch einmal prüfen, war ein Versehen.'], $same);
    t($r['code'] === 302 && am_entry($entry($p7['id']))['appeal_status'] === 'open', 'Einspruch über moderation.php');
    $r = req('/moderation.php', $jb, ['action' => 'appeal', 'id' => $entry($p6['id']), 'text' => 'Ich lege für jemand anderen Einspruch ein.'], $same);
    t(am_entry($entry($p6['id']))['appeal_status'] === '', 'Einspruch für fremde Einträge verweigert');
    // Admin
    $jr = $login('rev');
    $r = req('/admin.php?tab=automod', $jr);
    t($r['code'] === 200 && preg_match('#// (<img class="gn-pi"[^>]*> )?Prüf-Warteschlange#', $r['body']) && !str_contains($r['body'], 'schlimmwort') && !str_contains($r['body'], 'name="reports_n"'), 'Admin Auto-Moderation: Warteschlange der Webseite, keine Raum-Einträge, keine Regeln ohne automod.manage');
    $r = req('/admin.php?tab=automod', $login('man'));
    t(str_contains($r['body'], 'name="reports_n"') && !str_contains($r['body'], 'Prüf-Warteschlange</span>'), 'mit automod.manage: Regeln');
    $r = req('/admin.php?tab=automod', $login('gus'));
    t(!preg_match('#// (<img class="gn-pi"[^>]*> )?Prüf-Warteschlange#', $r['body']), 'ohne Recht kein Tab');
    $fid3 = fb_create($U['gus'], ['kind' => 'idea', 'product' => 'web', 'title' => 'Mit vielen Links hier', 'body' => 'https://a.example/1 https://a.example/2 https://a.example/3 https://a.example/4 bitte', 'app_version' => '']);
    $qf3 = $entry($fid3, 'feedback');
    $r = req('/admin.php', $jr, ['action' => 'amq_decide', 'tab' => 'automod', 'id' => $qA2, 'decision' => 'approve', 'reason' => ''], $same);
    t(am_entry($qA2)['status'] === 'open', 'Admin-Tab entscheidet keine Raum-Einträge');
    $r = req('/admin.php', $jr, ['action' => 'amq_decide', 'tab' => 'automod', 'id' => $qf3, 'decision' => 'approve', 'reason' => ''], $same);
    t(am_entry($qf3)['status'] === 'approved' && (int)fb_row($fid3)['hold'] === 0, 'Admin-Tab: Webseiten-Eintrag freigegeben');
    $r = req('/admin.php', $login('man'), ['action' => 'amq_decide', 'tab' => 'automod', 'id' => $qf3, 'decision' => 'approve'], $same);
    t($r['code'] === 403 || str_contains($r['body'], 'Keine Berechtigung'), 'automod.manage allein darf nicht prüfen');
    $js = $login('spm');
    $r = req('/admin.php?tab=spaces', $js);
    t($r['code'] === 200 && str_contains($r['body'], 'Nachtfalter Club') && str_contains($r['body'], 'Missbrauchs-Meldungen') && str_contains($r['body'], 'Phishing-Links') && !str_contains($r['body'], 'Hallo zusammen'), 'Admin Community-Räume: Eckdaten + Meldungen, keine Inhalte');
    $r = req('/admin.php', $js, ['action' => 'csp_suspend', 'tab' => 'spaces', 'id' => $B, 'on' => 1, 'reason' => 'Phishing bestätigt'], $same);
    t(sp($B)['status'] === 'suspended', 'Admin sperrt Raum');
    $r = req('/spaces.php?s=sternwarte&tab=board', $jb);
    t($r['code'] === 403 && str_contains($r['body'], 'gesperrt') && !str_contains($r['body'], 'x.example'), 'gesperrter Raum: Inhalte nicht sichtbar');
    $r = req('/admin.php', $js, ['action' => 'csp_suspend', 'tab' => 'spaces', 'id' => $B, 'on' => 0], $same);
    t(sp($B)['status'] === 'active', 'Admin entsperrt Raum');
    $r = req('/admin.php', $jr, ['action' => 'csp_suspend', 'tab' => 'spaces', 'id' => $B, 'on' => 1, 'reason' => 'kein Recht'], $same);
    t(sp($B)['status'] === 'active', 'ohne spaces.manage kein Sperren');
} finally {
    proc_terminate($proc);
}
// Raum A endgültig löschen: auch Auto-Moderation weg, B unberührt
$bQueue = (int)q1('SELECT COUNT(*) FROM am_queue WHERE scope_id = ?', [$B]);
cs_delete($U['ann'], sp($A), 'nachtfalter');
t(cs_space_by_id($A) === null && !(int)q1('SELECT COUNT(*) FROM cs_posts WHERE space_id = ?', [$A]) && !(int)q1('SELECT COUNT(*) FROM cs_members WHERE space_id = ?', [$A]) && !(int)q1('SELECT COUNT(*) FROM am_queue WHERE scope_id = ?', [$A]) && !(int)q1('SELECT COUNT(*) FROM am_rules WHERE scope_id = ?', [$A]) && !(int)q1('SELECT COUNT(*) FROM cs_log WHERE space_id = ?', [$A]), 'Raum gelöscht: alle Daten inkl. Auto-Moderation weg');
t(cs_space_by_id($B) !== null && (int)q1('SELECT COUNT(*) FROM am_queue WHERE scope_id = ?', [$B]) === $bQueue, 'anderer Raum unberührt');
if (getenv('KEEP_TMP')) echo "tmp: $tmp\n"; else { foreach (['community_wordfilter', 'spaces_enabled', 'spaces_max_per_user', 'spaces_min_age_days'] as $k) @set_setting($k, ''); rmrf($tmp); }
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
