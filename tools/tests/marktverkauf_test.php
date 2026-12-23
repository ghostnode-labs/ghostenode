<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Verkaufsrecht im Marktplatz über das VRChat-Abzeichen „Verkäufer in der Creator-Economy“ (inc/modules/marktverkauf.php).
 * Nur Attrappen (erfundene Konten, erfundene VRChat-Antworten) – kein echtes VRChat.
 *   php tools/tests/marktverkauf_test.php < /dev/null           (SQLite)
 *   php tools/ci/my.php tools/tests/marktverkauf_test.php        (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmsl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.90';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/modules/marktverkauf.php';
require_once __DIR__ . '/../../inc/admin/market_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); mkt_schema();
$sfx = bin2hex(random_bytes(3)); $PW = 'Test-Passwort-123!';
$mem = (int)$db->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn();
$perms = fn(int $u) => roles_user_permissions($u);
$can = fn(int $u) => in_array('market.sell', roles_user_permissions($u), true);
$vid = fn(string $k) => 'usr_' . substr(md5($k . $sfx), 0, 8) . '-1111-2222-3333-444444444444';
$link = function (int $uid, string $v) { vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]); vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $v, 'V' . $uid, vrc_encrypt(['auth' => 'test']), time()]); };
$badge = fn(string $id = 'bdg_x', string $name = 'Creator Economy Seller') => ['badgeId' => $id, 'badgeName' => $name, 'badgeDescription' => '', 'showcased' => true];
$row = fn(int $uid) => (function () use ($db, $uid) { $s = $db->prepare('SELECT * FROM mkt_assets WHERE owner = ?'); $s->execute([$uid]); return $s->fetchAll(PDO::FETCH_ASSOC); })();
$asset = function (int $uid, int $sale) use ($db) {
    $db->prepare("INSERT INTO mkt_assets (owner, title, url, status, for_sale, created, updated) VALUES (?, 'Test', 'https://example.com/a', 'approved', ?, ?, ?)")->execute([$uid, $sale, time(), time()]);
    return (int)$db->lastInsertId();
};

// Schema
t(in_array('for_sale', db_columns($db, 'mkt_assets'), true) && in_array('sell_hidden', db_columns($db, 'mkt_assets'), true) && in_array('mkt_seller_badge', db_tables($db), true), 'Migration: Spalten for_sale/sell_hidden + Tabelle mkt_seller_badge (' . $engine . ')');
t(isset(PERMISSIONS['market.sell']) && PERMISSIONS['market.sell'][1] === 'Marktplatz' && isset(PERMISSION_META['market.sell']) && isset(ROLE_MANAGED['markt_verkaeufer']), 'Recht market.sell + verwaltete Rolle registriert');

// Erkennung
t(msl_badge_present(['badges' => [$badge()]]) === true, 'Erkennung: Standard-Namensmuster trifft');
t(msl_badge_present(['badges' => [['badgeId' => 'bdg_y', 'badgeName' => 'Early Adopter']]]) === false, 'Erkennung: anderes Abzeichen trifft nicht');
t(msl_badge_present(['badges' => []]) === false, 'Erkennung: leere Liste = kein Abzeichen');
t(msl_badge_present(['displayName' => 'X']) === null, 'Erkennung: ohne Abzeichen-Angabe = unbekannt (kein Raten)');
set_setting('mkt_seller_badges', 'bdg_custom-1');
t(msl_badge_present(['badges' => [['badgeId' => 'BDG_CUSTOM-1', 'badgeName' => 'x']]]) === true && msl_badge_present(['badges' => [$badge()]]) === false, 'Erkennung: eingestellte Kennung ersetzt das Muster');
set_setting('mkt_seller_badges', '');

// Konten
$owner = auth_create('besitzerin' . $sfx, $PW, 1, 'Besitzerin');
$A = auth_create('a' . $sfx, $PW, $mem, 'A'); $B = auth_create('b' . $sfx, $PW, $mem, 'B'); $C = auth_create('c' . $sfx, $PW, $mem, 'C'); $D = auth_create('d' . $sfx, $PW, $mem, 'D');
$link($A, $vid('a')); $link($B, $vid('b')); $link($D, $vid('d'));   // C: nicht verbunden
$vipBefore = in_array('vip.manage', $perms($A), true);

// Vergeben
msl_record($A, $vid('a'), ['badges' => [$badge()]]);
t($can($A), 'verbundenes Konto mit Abzeichen: Recht market.sell automatisch');
t(!in_array('vip.manage', $perms($A), true) && $vipBefore === false, 'keine VIP-Nebenwirkung (vip.manage nicht vergeben)');
$rl = msl_role(false);
t($rl && array_values(role_permissions((int)$rl['id'])) === ['market.sell'] && (string)$rl['kind'] === 'verwaltet', 'Rolle trägt nur market.sell');
t(msl_source($A) === 'auto', 'Quelle = automatisch');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Verkaufsrecht automatisch vergeben'")->fetchColumn() >= 1, 'Prüfprotokoll: automatische Vergabe');
// ohne Abzeichen
msl_record($B, $vid('b'), ['badges' => [['badgeId' => 'bdg_y', 'badgeName' => 'Early Adopter']]]);
t(!$can($B), 'verbundenes Konto ohne Abzeichen: kein Recht');
// nicht verbunden / fremde ID
msl_record($C, $vid('c'), ['badges' => [$badge()]]);
t(!$can($C) && msl_role_state($C) === false, 'nicht verbundenes Konto bekommt nichts (auch mit passender Antwort)');
msl_record($D, $vid('andere'), ['badges' => [$badge()]]);
t(!$can($D), 'Datensatz einer anderen VRChat-ID zählt nicht');
// Verkaufs-Angebot nur mit Recht
$uA = array_replace(user_load($A), ['permissions' => $perms($A)]); $uB = array_replace(user_load($B), ['permissions' => $perms($B)]);
set_setting('mkt_daily_max', '100'); set_setting('mkt_assets_on', '1'); set_setting('mkt_assets_review', '0');
$in = ['title' => 'Mein Avatar', 'category' => 'avatar', 'licence' => 'view-only', 'url' => 'https://example.com/shop', 'for_sale' => '1'];
$r = mkt_asset_save($uA, $in); t($r['id'] > 0 && (int)mkt_asset($r['id'])['for_sale'] === 1, 'Verkaufs-Angebot mit Recht: gespeichert');
unset($GLOBALS['x']); foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f);
t(throws(fn() => mkt_asset_save($uB, $in), '/Recht/'), 'Verkaufs-Angebot ohne Recht: abgelehnt');
foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f);
t(mkt_asset_save($uB, ['for_sale' => '0'] + $in)['id'] > 0, 'normales (kostenloses) Asset ohne Recht bleibt möglich');
$idA = $r['id']; $idPlain = $asset($A, 0);
// Entzug: Abzeichen weg
msl_record($A, $vid('a'), ['badges' => []]);
t(!$can($A) && msl_source($A) === '', 'Abzeichen weg: Recht automatisch entzogen');
t((int)mkt_asset($idA)['sell_hidden'] === 1 && (int)mkt_asset($idPlain)['sell_hidden'] === 0, 'Verkaufs-Angebote ausgeblendet (nicht gelöscht), normales Asset unberührt');
t(!in_array($idA, array_column(mkt_assets(), 'id'), true) && in_array($idA, array_column(mkt_assets(['status' => '', 'owner' => $A, 'with_hidden' => true]), 'id'), true), 'Liste: öffentlich ohne, eigene Liste mit dem ausgeblendeten Angebot');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Verkaufsrecht automatisch entzogen'")->fetchColumn() >= 1 && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Verkaufs-Angebote ausgeblendet'")->fetchColumn() >= 1, 'Prüfprotokoll: Entzug + Ausblenden');
// Wiederkehr
msl_record($A, $vid('a'), ['badges' => [$badge()]]);
t($can($A) && (int)mkt_asset($idA)['sell_hidden'] === 0, 'Abzeichen wieder da: Recht + Angebot zurück');
// Antwort ohne Abzeichen-Angabe ändert nichts
msl_record($A, $vid('a'), ['displayName' => 'A']);
t($can($A), 'Antwort ohne „badges“ lässt den Stand unverändert');
// Trennen = Entzug
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$A]);
msl_apply($A);
t(!$can($A) && (int)mkt_asset($idA)['sell_hidden'] === 1, 'VRChat-Konto getrennt: Recht weg, Angebot ausgeblendet');
$link($A, $vid('a'));
roles_sync_managed($A);
t($can($A), 'stündlicher Abgleich (roles_sync_managed) stellt es bei erneuter Verbindung wieder her');
// Manuelles Recht bleibt unabhängig
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Manuell' . $sfx]); $mr = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$mr, 'market.sell']);
$db->prepare('INSERT ' . (db_is_mysql() ? 'IGNORE ' : 'OR IGNORE ') . 'INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$A, $mr]);
t(msl_source($A) === 'beides', 'Quelle: automatisch + manuell');
msl_record($A, $vid('a'), ['badges' => []]);
t($can($A) && msl_source($A) === 'manuell' && (int)mkt_asset($idA)['sell_hidden'] === 0, 'manuelles Recht bleibt beim Entzug des Abzeichens, Angebote bleiben sichtbar');
$db->prepare('INSERT ' . (db_is_mysql() ? 'IGNORE ' : 'OR IGNORE ') . 'INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$B, $mr]);
t($can($B) && msl_source($B) === 'manuell' && roles_sync_managed($B) >= 0 && $can($B), 'rein manuelles Recht übersteht den Abgleich');
t(in_array('Verkäufer', array_column(msl_list(), 'name'), true) === false && count(array_filter(msl_list(), fn($x) => $x['id'] === $B && $x['source'] === 'manuell')) === 1, 'Admin-Liste zeigt Quelle „manuell“');
t(str_contains(msl_hint($B, true), 'automatisch (VRChat') === false && str_contains(msl_hint($C, false), 'nichts mit VIP'), 'Hinweistexte (deutsch)');
// Rolle aufgeweitet → keine automatische Vergabe
$rl = msl_role(false);
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([(int)$rl['id'], 'vip.manage']);
t(msl_role_state($A) === null, 'Rolle um VIP aufgeweitet: Abgleich vergibt/entzieht nichts mehr (null)');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([(int)$rl['id'], 'vip.manage']);
// RootAdmin/Besitzerin unverändert
t(in_array('market.sell', $perms($owner), true), 'Besitzerin/Systemrolle unverändert: hat alle Rechte');
// Admin-Speichern
admin_market_post('mkt_sellbadge', ['badges' => 'bdg_abc, Creator Economy Seller <script>']);
t(setting('mkt_seller_badges') === 'bdg_abc, Creator Economy Seller script', 'Admin: Kennungen gespeichert und gesäubert');
set_setting('mkt_seller_badges', '');
// Prüfung (Nachtrag): Muster nur über den Namen, Tags nur system_*/admin_*
t(msl_badge_present(['badges' => [['badgeId' => 'bdg_z', 'badgeName' => 'Early Adopter', 'badgeDescription' => 'For Creator Economy sellers and buyers']]]) === false, 'Erkennung: Beschreibung allein zählt nicht');
set_setting('mkt_seller_badges', 'language_deu, system_ce_seller');
t(msl_badge_present(['tags' => ['language_deu']]) === null && msl_badge_present(['badges' => [], 'tags' => ['language_deu']]) === false, 'Erkennung: selbst setzbarer Tag (language_*) zählt nie');
t(msl_badge_present(['badges' => [], 'tags' => ['system_ce_seller']]) === true, 'Erkennung: VRChat-Tag system_* zählt, wenn eingestellt');
set_setting('mkt_seller_badges', '');
// Prüfung (Nachtrag): ausgeblendetes Angebot ist nicht öffentlich (Bewerten/Melden) und bleibt beim Bearbeiten durch die Verwaltung ausgeblendet
$E = auth_create('e' . $sfx, $PW, $mem, 'E'); $link($E, $vid('e'));
msl_record($E, $vid('e'), ['badges' => [$badge()]]);
foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f);
$idE = mkt_asset_save(array_replace(user_load($E), ['permissions' => $perms($E)]), $in)['id'];
msl_record($E, $vid('e'), ['badges' => []]);
t((int)mkt_asset($idE)['sell_hidden'] === 1 && !mkt_exists('asset', (string)$idE), 'ausgeblendetes Angebot gilt nicht als öffentlich (kein Bewerten/Melden)');
foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f);
mkt_asset_save(array_replace(user_load($owner), ['permissions' => $perms($owner)]), ['id' => $idE] + $in);
t((int)mkt_asset($idE)['sell_hidden'] === 1 && (int)mkt_asset($idE)['for_sale'] === 1, 'Bearbeiten durch die Verwaltung blendet ein Angebot ohne Verkaufsrecht nicht wieder ein');
// ================= Nacharbeit: Verfall, Profil, Trennen, Rollen, Bearbeiten ohne Recht =================
function admin_market_view_text(): string { return (string)file_get_contents(APP_ROOT . '/inc/admin/market_tab.php'); }
$rate = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };
$H = auth_create('h' . $sfx, $PW, $mem, 'H'); $link($H, $vid('h'));
$audit = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $db->quote($a))->fetchColumn();
// 1. Verfall nach 30 Tagen und Rückkehr
msl_record($H, $vid('h'), ['badges' => [$badge()]]);
t($can($H) && MSL_MAX_AGE_DAYS === 30, 'Verfall: frische Prüfung → Recht');
$db->prepare('UPDATE mkt_seller_badge SET checked = ? WHERE user_id = ?')->execute([time() - 31 * 86400, $H]);
t(msl_role_state($H) === false && msl_stale($H), 'Verfall: Prüfung älter als 30 Tage → Soll-Stand false');
roles_sync_managed($H);
t(!$can($H), 'Verfall: der stündliche Abgleich entzieht das Recht');
t(str_contains(msl_hint($H, false), 'Verkaufsrecht ruht') && str_contains(msl_hint($H, false), 'neu abgleichen'), 'Verfall: Hinweis „Verkaufsrecht ruht“');
msl_record($H, $vid('h'), ['badges' => [$badge()]]);   // nächster erfolgreicher vrc_sync
t($can($H) && !msl_stale($H), 'Verfall: nächster erfolgreicher Abgleich bringt das Recht zurück');
$ck = array_values(array_filter(msl_list(), fn($x) => $x['id'] === $H))[0] ?? null;
t($ck && $ck['checked'] > time() - 60, 'Admin-Liste zeigt das Datum der letzten Prüfung');
// 2. Öffentliches Profil: nur „vorhanden“, nie „nein“
$db->prepare('UPDATE mkt_seller_badge SET checked = ? WHERE user_id = ?')->execute([time() - 20 * 86400, $H]);
msl_record_for_vrc($vid('h'), ['badges' => []]);
t($can($H) && (int)$db->query("SELECT has_badge FROM mkt_seller_badge WHERE user_id = $H")->fetchColumn() === 1
  && (int)$db->query("SELECT checked FROM mkt_seller_badge WHERE user_id = $H")->fetchColumn() < time() - 19 * 86400, 'öffentliches Profil ohne Abzeichen ändert nichts (auch nicht „checked“)');
msl_record_for_vrc($vid('h'), ['badges' => [$badge()]]);
t((int)$db->query("SELECT checked FROM mkt_seller_badge WHERE user_id = $H")->fetchColumn() > time() - 60, 'öffentliches Profil MIT Abzeichen erneuert „checked“');
msl_record($H, $vid('h'), ['badges' => []]);
t(!$can($H), 'ein „nein“ kommt aus /auth/user (vrc_sync)');
msl_record($H, $vid('h'), ['badges' => [$badge()]]);
// 3. Trennen/Löschen: Zeile weg + entzogen
$idH = $asset($H, 1);
t($can($H), 'vor dem Trennen: Recht da');
foreach (['vrc_disconnect' => fn() => vrc_disconnect($H, false), 'msl_forget' => function () use ($H) { vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$H]); msl_forget($H); }] as $name => $fn) {
    msl_record($H, $vid('h'), ['badges' => [$badge()]]);
    $link($H, $vid('h')); msl_apply($H);
    $db->prepare('UPDATE mkt_assets SET sell_hidden = 0 WHERE id = ?')->execute([$idH]);
    $fn();
    t((int)$db->query("SELECT COUNT(*) FROM mkt_seller_badge WHERE user_id = $H")->fetchColumn() === 0 && !$can($H) && (int)mkt_asset($idH)['sell_hidden'] === 1, "Trennen ($name): Abzeichen-Zeile gelöscht, Recht weg, Angebot ausgeblendet");
}
t(substr_count((string)file_get_contents(APP_ROOT . '/inc/modules/vrchat.php'), 'msl_forget($uid);') >= 2 && substr_count((string)file_get_contents(APP_ROOT . '/inc/modules/vrchat.php'), 'vrc_session_expire($acc') >= 2
  && substr_count((string)file_get_contents(APP_ROOT . '/admin.php'), 'konto_loeschen($u)') === 2 && str_contains((string)file_get_contents(APP_ROOT . '/inc/modules/me.php'), 'konto_loeschen($u)') && str_contains((string)file_get_contents(APP_ROOT . '/inc/modules/konto_loeschen.php'), "msl_forget(\$x['uid'])") && str_contains((string)file_get_contents(APP_ROOT . '/nexus.php'), 'vrc_require_me($acc, $me)'), 'Haken an abgelaufener Sitzung, Löschen (Admin, selbst) und nexus.php vorhanden');
$link($H, $vid('h'));
// 4. Rollenvergabe/-entzug blendet aus/ein
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Verk' . $sfx]); $vr = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$vr, 'market.sell']);
$act = array_replace(user_load($owner), ['permissions' => roles_user_permissions($owner)]);
$F = auth_create('f' . $sfx, $PW, $mem, 'F'); $idF = $asset($F, 1);
$db->prepare('UPDATE mkt_assets SET sell_hidden = 1 WHERE id = ?')->execute([$idF]);
$a0 = $audit('Angebote wieder sichtbar');
try { roles_assign($act, $F, $vr); } catch (Throwable $e) { echo "assign: " . $e->getMessage() . "\n"; }
t($can($F) && (int)mkt_asset($idF)['sell_hidden'] === 0 && $audit('Angebote wieder sichtbar') === $a0 + 1, 'Rollenvergabe blendet Angebote ein + Audit „🛒 Angebote wieder sichtbar“');
try { roles_remove($act, $F, $vr); } catch (Throwable $e) { echo "remove: " . $e->getMessage() . "\n"; }
t(!$can($F) && (int)mkt_asset($idF)['sell_hidden'] === 1, 'Rollenentzug blendet Angebote aus');
roles_assign($act, $F, $vr);
roles_set_perms($act, $vr, []);   // Recht der Rolle entfernt → alle Inhaber gebündelt
t(!$can($F) && (int)mkt_asset($idF)['sell_hidden'] === 1, 'Rechte der Rolle geändert (market.sell weg): Inhaber ausgeblendet');
roles_set_perms($act, $vr, ['market.sell']);
t($can($F) && (int)mkt_asset($idF)['sell_hidden'] === 0, 'Rechte der Rolle geändert (market.sell dazu): Inhaber wieder sichtbar');
// 5. Bearbeiten ohne Recht behält for_sale; Knopf „kostenlos“
$G = auth_create('g' . $sfx, $PW, $mem, 'G'); $idG = $asset($G, 1);
$db->prepare('UPDATE mkt_assets SET sell_hidden = 1 WHERE id = ?')->execute([$idG]);
$uG = array_replace(user_load($G), ['permissions' => roles_user_permissions($G)]);
$rate();
mkt_asset_save($uG, ['id' => $idG, 'title' => 'Neu benannt', 'category' => 'avatar', 'licence' => 'view-only', 'url' => 'https://example.com/neu']);   // ohne for_sale-Haken, ohne Recht
$ag = mkt_asset($idG);
t($ag['title'] === 'Neu benannt' && $ag['for_sale'] === 1 && $ag['sell_hidden'] === 1, 'Bearbeiten ohne Recht: for_sale und sell_hidden bleiben, kein stilles Kostenlos');
$rate();
t(throws(fn() => mkt_asset_make_free(array_replace($uB, ['id' => $B]), $idG), '/Berechtigung/'), '„Als kostenlos weiterführen“: fremde Person abgelehnt');
$f0 = $audit('Asset-Sammlung: als kostenlos weitergeführt');
mkt_asset_make_free($uG, $idG);
$ag = mkt_asset($idG);
t($ag['for_sale'] === 0 && $ag['sell_hidden'] === 0 && $audit('Asset-Sammlung: als kostenlos weitergeführt') === $f0 + 1 && in_array($idG, array_column(mkt_assets(), 'id'), true), 'Knopf „kostenlos“: for_sale=0, sichtbar, Audit');
t(throws(fn() => mkt_asset_make_free($uG, $idG), '/schon/'), 'Knopf „kostenlos“ nur für Verkaufs-Angebote');
t(str_contains((string)file_get_contents(APP_ROOT . '/assets.php'), 'data-free') && str_contains((string)file_get_contents(APP_ROOT . '/assets.php'), "case 'free'"), 'Knopf in der Oberfläche + API-Aktion');
t(str_contains(admin_market_view_text(), 'badgeId bekannt ist, hier eintragen'), 'Admin-Karte: Hinweis zur echten badgeId');
// ================= Prüfung der Nacharbeit (Verhalten statt Textsuche) =================
// a) deaktiviertes Konto: Verkaufs-Angebote öffentlich weg (Liste, ?go/?img-Prüfung, Bewerten), kostenlose bleiben; Reaktivieren bringt sie zurück
$K = auth_create('k' . $sfx, $PW, $mem, 'K');
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$K, $vr]);
$idKs = $asset($K, 1); $idKf = $asset($K, 0);
$pub = fn(int $id) => in_array($id, array_column(mkt_assets(), 'id'), true) && mkt_asset_public(mkt_asset($id)) && mkt_exists('asset', (string)$id);
t($pub($idKs) && $pub($idKf), 'aktives Konto mit Recht: Verkaufs-Angebot + kostenloses öffentlich');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$K]);
t(!$pub($idKs) && $pub($idKf) && (int)mkt_asset($idKs)['for_sale'] === 1, 'deaktiviert: Verkaufs-Angebot öffentlich weg (nicht geändert), kostenloses bleibt');
t(in_array($idKs, array_column(mkt_assets(['status' => '', 'owner' => $K, 'with_hidden' => true]), 'id'), true), 'deaktiviert: eigene/Verwaltungs-Liste zeigt es weiter');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$K]);
t($pub($idKs), 'reaktiviert: Verkaufs-Angebot wieder öffentlich');
// b) Konto selbst löschen: Abzeichen-Zeile weg, Verkaufs-Angebot nicht mehr öffentlich, kein Abbruch
$L = auth_create('l' . $sfx, $PW, $mem, 'L'); $link($L, $vid('l'));
msl_record($L, $vid('l'), ['badges' => [$badge()]]); $idL = $asset($L, 1);
t($can($L) && $pub($idL), 'vor dem Löschen: Recht + Angebot öffentlich');
$uL = user_load($L); $uL['password_hash'] = (string)$db->query("SELECT password_hash FROM users WHERE id = $L")->fetchColumn();
try { require_once APP_ROOT . '/inc/modules/me.php'; me_delete($uL, 'l' . $sfx, $PW); $delOk = true; } catch (Throwable $e) { $delOk = false; echo 'me_delete: ' . $e->getMessage() . "\n"; }
t($delOk && (int)$db->query("SELECT COUNT(*) FROM mkt_seller_badge WHERE user_id = $L")->fetchColumn() === 0 && !$pub($idL), 'Konto gelöscht (me_delete): Abzeichen-Zeile weg, Verkaufs-Angebot nicht mehr öffentlich');
// c) Verbinden: die Anmelde-Antwort (/auth/user) bringt das Recht sofort mit (auch nach Trennen durch abgelaufene Sitzung)
$M = auth_create('m' . $sfx, $PW, $mem, 'M');
vrc_save_account($M, ['id' => $vid('m'), 'displayName' => 'M', 'badges' => [$badge()]], ['auth' => 'x']);
t($can($M), 'vrc_save_account mit Abzeichen in der Anmelde-Antwort: Recht sofort');
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$M]); msl_forget($M);   // wie die 401-Abmeldung in vrc_call
t(!$can($M), '401-Abmeldung: Recht weg');
vrc_save_account($M, ['id' => $vid('m'), 'displayName' => 'M', 'badges' => [$badge()]], ['auth' => 'y']);
t($can($M), 'erneutes Verbinden bringt das Recht ohne eigenen Abgleich zurück');
// d) Rollen-Abgleich bei Konten ohne Verkaufs-Angebote: nichts zu tun, kein Fehler; Fehler je Konto brechen die Rollen-Aktion nicht ab
$N = auth_create('n' . $sfx, $PW, $mem, 'N');
$a1 = $audit('Verkaufs-Angebote ausgeblendet');
roles_market_recheck([$N, 0, -5, 999999999]);
t($audit('Verkaufs-Angebote ausgeblendet') === $a1, 'roles_market_recheck: Konten ohne Angebote/ungültige IDs → nichts, kein Fehler');

echo "\n$n Tests, $fails fehlgeschlagen ($engine)\n";
exit($fails ? 1 : 0);
