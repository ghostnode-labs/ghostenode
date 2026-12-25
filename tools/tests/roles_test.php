<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für „Rollen wie bei Discord“ (inc/core/roles.php, inc/admin/roles_tab.php, Migration 12): mehrere Rollen je Konto,
 * Vereinigung der Rechte, Rangfolge (nur unter der eigenen höchsten Rolle, nur eigene Rechte vergeben, höhere Konten tabu,
 * Besitzerin unantastbar), SuperAdmin nur durch die Besitzerin mit frischer Bestätigung und nie über die API, verwaltete Rollen,
 * Trenner/Farbrollen ohne Rechte, Sortieren, Kompatibilität mit users.role_id, GhostNode-Rollensatz (additiv, idempotent),
 * Darstellung der Rollen-Seite (Bereiche, Reiter, Schalter, keine Inline-Skripte). Nur Attrappen – keine echten Konten.
 *   php tools/tests/roles_test.php                 (SQLite)
 *   php my.php tools/tests/roles_test.php          (gleiche Tests gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnroles-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '203.0.113.88';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/modules/webapi.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/roles_tab.php';
session_save_path($tmp); session_name('GNROLETEST'); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$throws = function (callable $f, string $part = '') { try { $f(); return false; } catch (Throwable $e) { return $part === '' || mb_stripos($e->getMessage(), $part) !== false; } };
$denied = function (string $part = '') use ($one) { return (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Rolle: Aktion verweigert' AND level = 'security'" . ($part !== '' ? ' AND detail LIKE ?' : ''), $part !== '' ? ['%' . $part . '%'] : []); };
$slug = fn(string $s) => role_by_slug($s);
$rid = fn(string $name) => (int)$one('SELECT id FROM roles WHERE name = ?', [$name]);

// ---------- Migration 12 + GhostNode-Rollensatz ----------
$cols = db_columns($db, 'roles');
t(!array_diff(['position', 'icon', 'hoist', 'mentionable', 'kind', 'slug'], $cols) && !array_diff(['user_id', 'role_id', 'added_at', 'added_by'], db_columns($db, 'user_roles'))
    && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 12, 'Migration 12: Spalten an roles + Tabelle user_roles (' . $engine . ')');
$order = array_map(fn($r) => $r['name'], roles_all());
$want = ['SuperAdmin', 'Admin', 'TEAM', 'Moderator', 'Support', 'Redakteur', 'Gameserver-Team', 'COMMUNITY', 'Creator', 'Supporter', 'VRChat verknüpft', 'Verified 18+', 'Mitglied', 'FARBEN', 'Cyan', 'Gold', 'Violett', 'Mint', 'Rose', 'Amber', 'Saphir', 'Gast'];   // 👤 Gast (Migration 15) ganz unten
t($order === $want, 'GhostNode-Rollensatz in Rangfolge: ' . implode(' › ', $order));
$adm = role_row(1);
t($adm['name'] === 'Admin' && $adm['icon'] === '🛡' && (int)$adm['is_system'] === 1 && (int)$adm['hoist'] === 1, 'Standardrolle „Administrator“ (unverändert) → „Admin“ 🛡, getrennt angezeigt');
t((int)$slug('superadmin')['is_system'] === 1 && $slug('superadmin')['icon'] === '👑' && role_kind($slug('sep_team')) === 'trenner' && role_kind($slug('farbe_cyan')) === 'farbe'
    && role_kind($slug('verified18')) === 'verwaltet' && role_kind($slug('creator')) === 'verwaltet' && role_kind($slug('supporter')) === 'verwaltet' && role_kind($slug('vrchat')) === 'verwaltet', 'SuperAdmin (System, 👑), Trenner, Farbrollen, verwaltete Rollen (18+, VRChat, Supporter, Creator)');
$hoisted = array_map(fn($r) => $r['name'], array_filter(roles_all(), fn($r) => (int)$r['hoist']));
t(array_values($hoisted) === ['Admin', 'Moderator', 'Support', 'Creator', 'Supporter'], 'Getrennt anzeigen: Admin, Moderator, Support, Creator, Supporter');
$mod = role_permissions($rid('Moderator')); $sup = role_permissions($rid('Support'));
t(in_array('nexus.community', $mod, true) && !array_intersect(['users.manage', 'roles.manage', 'system.manage', 'bans.manage'], $mod)
    && !array_diff($sup, ['users.view', 'audit.view', 'stats.view', 'push.use']) && count($sup) === 4 && (function ($l) { sort($l); return $l; })(role_permissions($rid('Gameserver-Team'))) === ['panel.access', 'push.use']
    && (function ($l) { sort($l); return $l; })(role_permissions($rid('Mitglied'))) === ['calendar.private', 'community.use', 'ghosttranslate.use', 'media.browse', 'planer.use', 'push.use'] && !role_permissions($slug('verified18')['id']), 'Rechte: Moderator ohne Verwaltung/System, Support nur ansehen, Gameserver = panel.access, Mitglied = private Termine + Medien (Migration 13) + GhostCommunity (Migration 19) + GhostPush (Migration 35) + GhostTranslate (Migration 36), 18+-Rolle leer');
$low = array_filter(roles_all(), fn($r) => roles_contrast(roles_color_fix($r['color'])[0], '#121c2a') < 4.5 || (role_kind($r) !== 'trenner' && roles_contrast($r['color'], '#0d131d') < 4.5));
t(!$low, 'Alle Rollenfarben ≥ 4.5:1 auf dunklem Grund (#121c2a / #0d131d)' . ($low ? ': ' . implode(', ', array_column($low, 'name')) : ''));
// idempotent + additiv: zweimal laufen lassen, eigene gleichnamige Rolle bleibt
$cnt = (int)$one('SELECT COUNT(*) FROM roles'); $pos = $db->query('SELECT id, position FROM roles ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
site_roles_seed($db); site_roles_seed($db);
t((int)$one('SELECT COUNT(*) FROM roles') === $cnt && $db->query('SELECT id, position FROM roles ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === $pos, 'Seed zweimal: nichts doppelt, Rangfolge unverändert');
$db->prepare('DELETE FROM roles WHERE slug = ?')->execute(['support']);
$db->prepare("INSERT INTO roles (name, description, color) VALUES ('Support', 'meine eigene', '#123456')")->execute();
site_roles_seed($db);
t((int)$one("SELECT COUNT(*) FROM roles WHERE name = 'Support'") === 1 && $one("SELECT description FROM roles WHERE name = 'Support'") === 'meine eigene' && !$slug('support'), 'Additiv: gleichnamige eigene Rolle wird weder ersetzt noch verändert');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$mem = $rid('Mitglied');
$early = auth_create('frueh', $PW, $mem, 'Frühe');        // älter als die Besitzerin
$owner = auth_create('besitzerin', $PW, 1, 'Besitzerin');
$adm2 = auth_create('admin2', $PW, 1, 'Admin Zwei');
$sa = auth_create('superadmin', $PW, $mem, 'Super');
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$sa, $slug('superadmin')['id']]); roles_sync_compat($sa);
// Team-Rollen für die Tests: Leitung (verwaltet Rollen) über Helfer über Gast
$mk = function (string $name, array $perms) use ($db) {
    $id = roles_create(user_load((int)auth_account()['id']), ['name' => $name, 'color' => '#7fd4a8']);
    $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$id]);
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rGast = $mk('Besucher', ['calendar.private']);   // eigene Test-Rolle (der Name „Gast“ gehört der Rolle für Besucher ohne Konto)
$rHelfer = $mk('Helfer', ['links.edit', 'feed.edit']);
$rLeitung = $mk('Leitung', ['roles.manage', 'users.manage', 'admin.access', 'links.edit']);
$O = fn() => user_load($owner);
t(roles_owner_id() === $owner && roles_rank($O()) === PHP_INT_MAX, 'Besitzerin = ältestes Konto mit Admin (nicht das ältere Mitglied), steht über allem');
roles_reorder($O(), [$rLeitung, $rHelfer, $rGast]);
$p = fn($id) => (int)role_row($id)['position'];
t($p($rLeitung) > $p($rHelfer) && $p($rHelfer) > $p($rGast) && $p($rGast) > $p($mem) && $p($rLeitung) < $p(1), 'Neue Rollen über der Standardrolle, sortierbar, nie über Admin');
$lead = auth_create('leitung', $PW, $mem, 'Leitung');
roles_assign($O(), $lead, $rLeitung, ['via' => 'web']);
$helfer = auth_create('helfer', $PW, $mem, 'Helfer');
$L = fn() => user_load($lead);

// ---------- mehrere Rollen, Vereinigung, Kompatibilität ----------
roles_assign($O(), $helfer, $rHelfer, ['via' => 'web']); roles_assign($O(), $helfer, $rGast, ['via' => 'web']);
$H = user_load($helfer);
t(count($H['roles']) === 3 && !array_diff(['links.edit', 'feed.edit', 'calendar.private'], $H['permissions']) && (int)$H['role_id'] === $rHelfer && $H['role_name'] === 'Helfer'
    && (int)$one('SELECT role_id FROM users WHERE id = ?', [$helfer]) === $rHelfer, 'Rechte = alle Rollen zusammen; users.role_id = höchste Rolle (Kompatibilität)');
$db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rGast, $helfer]);   // ältere Stelle setzt nur eine Rolle
$H = user_load($helfer);
t(array_map(fn($r) => (int)$r['id'], $H['roles']) === [$rGast] && !in_array('links.edit', $H['permissions'], true), 'Ältere Stelle ändert users.role_id → genau diese Rolle (nie mehr Rechte als gewollt)');
roles_assign($O(), $helfer, $rHelfer, ['via' => 'web']);
// Migration der Altdaten: Konto nur mit role_id, ohne user_roles
$legacy = (int)$one('SELECT MAX(id) FROM users') + 1;
$db->prepare("INSERT INTO users (id, username, display_name, password_hash, role_id) VALUES (?, 'altkonto', 'Alt', 'x', ?)")->execute([$legacy, $rHelfer]);
$c0 = (int)$one('SELECT COUNT(*) FROM user_roles');
site_roles_seed($db); $c1 = (int)$one('SELECT COUNT(*) FROM user_roles'); site_roles_seed($db);
t($c1 === $c0 + 1 && (int)$one('SELECT COUNT(*) FROM user_roles') === $c1 && (int)$one('SELECT role_id FROM user_roles WHERE user_id = ?', [$legacy]) === $rHelfer, 'Migration: users.role_id → user_roles, zweimal ausgeführt ohne Doppel');
t(wa_can(user_load($helfer), 'feed.edit') && in_array('links.edit', wa_permissions(['id' => $helfer, 'role_id' => $rHelfer]), true) && !wa_can(user_load($helfer), 'system.manage'), 'API (webapi): Rechte aus allen Rollen');

// ---------- Rangfolge ----------
$d0 = $denied();
t($throws(fn() => roles_assign($L(), $helfer, $rLeitung, ['via' => 'web']), 'gleich hoch') && $throws(fn() => roles_assign($L(), $helfer, 1, ['via' => 'web'])), 'Leitung vergibt keine Rolle auf/über dem eigenen Rang');
t($throws(fn() => roles_set_perms($L(), $rHelfer, ['links.edit', 'feed.edit', 'system.manage']), 'selbst hast') && !in_array('system.manage', role_permissions($rHelfer), true), 'Recht, das man nicht hat, wird nicht vergeben');
roles_set_perms($L(), $rHelfer, ['links.edit']);
t(role_permissions($rHelfer) === ['feed.edit', 'links.edit'] || (in_array('feed.edit', role_permissions($rHelfer), true) && in_array('links.edit', role_permissions($rHelfer), true)), 'Fehlende Rechte bleiben beim Abwählen erhalten (feed.edit hat die Leitung nicht)');
t(roles_user_why($L(), user_load($adm2)) !== '' && $throws(fn() => roles_assign($L(), $adm2, $rGast, ['via' => 'web']), 'höhere Rolle'), 'Höhergestelltes Konto (Admin) bleibt für die Leitung tabu');
t($throws(fn() => roles_delete($L(), $rLeitung)) && $throws(fn() => roles_delete($L(), 1)) && role_row($rLeitung) !== null, 'Eigene/höhere Rolle löschen: verweigert');
t($throws(fn() => roles_update($L(), 1, ['name' => 'Chef'])) && role_row(1)['name'] === 'Admin', 'Admin-Rolle ändern: verweigert');
$before = $p($rLeitung);
$throws(fn() => roles_reorder($L(), [$rGast, $rLeitung, $rHelfer]));
t($p($rLeitung) === $before && $p($rLeitung) < $p(1), 'Sortieren: eigene/höhere Rollen bleiben, nichts rutscht über den eigenen Rang');
roles_reorder($L(), [$rGast, $rHelfer]);
t($p($rGast) > $p($rHelfer) && $p($rHelfer) > $p($mem), 'Sortieren unterhalb des eigenen Rangs geht');
roles_move($L(), $rGast, 1);
t($p($rHelfer) > $p($rGast), 'Tastatur: ↓ tauscht mit der nächsten verschiebbaren Rolle');
t($throws(fn() => roles_remove($L(), $helfer, $mem, ['via' => 'web']), 'Standardrolle'), 'Standardrolle ist nicht entziehbar');
t($denied() >= $d0 + 6, 'Verweigerte Versuche stehen als „security“ im Protokoll (' . ($denied() - $d0) . ')');

// ---------- Besitzerin & Admin ----------
$A2 = fn() => user_load($adm2);
t($throws(fn() => roles_remove($A2(), $owner, 1, ['via' => 'web'])) && $throws(fn() => roles_assign($A2(), $owner, $rGast, ['via' => 'web']), 'Besitzerin'), 'Besitzerin unantastbar (auch für Admins)');
t($throws(fn() => roles_remove($O(), $owner, 1, ['via' => 'web']), 'Besitzerin'), 'Besitzerin behält ihre Admin-Rolle');
t($throws(fn() => roles_assign($O(), $early, 1, ['via' => 'web']), 'Besitzerin') && roles_owner_id() === $owner, 'Admin an ein älteres Konto: verweigert (würde die Besitzerin ändern)');
t(roles_user_why($A2(), user_load($helfer)) === '' && roles_user_why($A2(), user_load($owner)) !== '' && roles_user_why(user_load($adm2), user_load($adm2)) !== '', 'Admin bearbeitet Konten darunter, nicht gleichrangige (auch nicht andere Admins)');

// ---------- SuperAdmin ----------
$S = $slug('superadmin'); $SA = fn() => user_load($sa);
$tgt = auth_create('kandidat', $PW, 1, 'Kandidat');
t($throws(fn() => roles_assign($O(), $tgt, (int)$S['id'], ['via' => 'web', 'stepup' => false]), '2FA'), 'SuperAdmin ohne frische Bestätigung: verweigert');
t($throws(fn() => roles_assign($O(), $tgt, (int)$S['id'], ['via' => 'api', 'stepup' => true]), 'nie über'), 'SuperAdmin über API/App/Bot: verweigert');
t($throws(fn() => roles_assign($A2(), $tgt, (int)$S['id'], ['via' => 'web', 'stepup' => true]), 'nur die Besitzerin') && $throws(fn() => roles_assign($SA(), $tgt, (int)$S['id'], ['via' => 'web', 'stepup' => true])), 'SuperAdmin vergibt nur die Besitzerin (nicht Admin, nicht SuperAdmin)');
roles_assign($O(), $tgt, (int)$S['id'], ['via' => 'web', 'stepup' => true]);
$T = user_load($tgt);
t(in_array((int)$S['id'], $T['role_ids'], true) && (int)$T['role_id'] === (int)$S['id'] && count($T['permissions']) === count(array_diff(array_keys(PERMISSIONS), roles_owner_add_perms(), ROLE_ROOT_GRANT_PERMS, ROLE_SINGLE_ONLY_PERMS)) && !array_intersect($T['permissions'], roles_owner_add_perms()) && roles_owner_id() === $owner, 'Besitzerin mit Bestätigung: SuperAdmin vergeben, alle Rechte (außer den nur von der Besitzerin vergebenen), Besitzerin bleibt');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Rolle vergeben' AND level = 'security' AND detail LIKE 'SuperAdmin%'") === 1, 'SuperAdmin-Vergabe im Protokoll (security)');
t(roles_manage_why($SA(), role_row(1)) === '' && roles_user_why($SA(), $A2()) === '' && roles_user_why($SA(), $O()) !== '' && $throws(fn() => roles_update($SA(), (int)$S['id'], ['name' => 'X'])), 'SuperAdmin verwaltet Admin-Rolle und Admins, nie die Besitzerin oder die eigene Rolle');
t($throws(fn() => roles_delete($O(), (int)$S['id'])) && $throws(fn() => roles_remove($O(), $tgt, (int)$S['id'], ['via' => 'app', 'stepup' => true])), 'SuperAdmin: nie löschbar, Entzug nicht über App');
roles_remove($O(), $tgt, (int)$S['id'], ['via' => 'web', 'stepup' => true]);
t(!in_array((int)$S['id'], user_load($tgt)['role_ids'], true) && roles_update($O(), (int)$S['id'], ['icon' => '👑']) !== '', 'Besitzerin entzieht SuperAdmin; nur sie ändert die Rolle');

// ---------- verwaltete Rollen, Trenner, Farbrollen ----------
$V = $slug('verified18'); $VR = $slug('vrchat');
t($throws(fn() => roles_assign($O(), $helfer, (int)$V['id'], ['via' => 'web']), 'automatisch') && $throws(fn() => roles_assign($O(), $helfer, (int)$slug('sep_team')['id'], ['via' => 'web']), 'Trenner'), 'Verwaltete Rollen und Trenner: nicht von Hand vergebbar');
roles_sync_managed($helfer, ['verified18' => true, 'vrchat' => true, 'supporter' => false, 'creator' => null]);
$H = user_load($helfer);
t(in_array((int)$V['id'], $H['role_ids'], true) && in_array((int)$VR['id'], $H['role_ids'], true), 'Abgleich vergibt verwaltete Rollen');
t($throws(fn() => roles_remove($O(), $helfer, (int)$V['id'], ['via' => 'web']), 'automatisch'), 'Verwaltete Rolle nicht von Hand entziehbar');
$db->prepare("INSERT INTO role_permissions (role_id, permission) VALUES (?, 'nsfw.browse'), (?, 'links.edit')")->execute([(int)$V['id'], (int)$V['id']]);
$H = user_load($helfer);
t(!in_array('nsfw.browse', $H['permissions'], true) && $throws(fn() => roles_set_perms($O(), (int)$V['id'], ['nsfw.browse']), '18+') && $throws(fn() => roles_set_perms($L(), (int)$VR['id'], ['links.edit'])), '„Verified 18+“ gibt nie 18+-Rechte; Rechte verwalteter Rollen nur durch die Besitzerin');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([(int)$V['id']]);
roles_sync_managed($helfer, ['verified18' => false, 'vrchat' => null]);
$H = user_load($helfer);
t(!in_array((int)$V['id'], $H['role_ids'], true) && in_array((int)$VR['id'], $H['role_ids'], true), 'Abgleich entzieht; unbekannter Stand (null) ändert nichts');
$st = roles_managed_state($helfer);
t(array_key_exists('verified18', $st) && $st['vrchat'] === false && $st['supporter'] === false, 'Quellen ohne VRChat-Verbindung: nicht verknüpft, kein Supporter (ohne Netz)');
$cy = (int)$slug('farbe_cyan')['id'];
$db->prepare("INSERT INTO role_permissions (role_id, permission) VALUES (?, 'system.manage')")->execute([$cy]);
$db->prepare("INSERT INTO role_permissions (role_id, permission) VALUES (?, 'system.manage')")->execute([(int)$slug('sep_team')['id']]);
roles_assign($O(), $helfer, $cy, ['via' => 'web']);
$H = user_load($helfer);
t(!in_array('system.manage', $H['permissions'], true) && $H['role_color'] === role_row($cy)['color'] && (int)$H['role_id'] === $rHelfer, 'Trenner/Farbrollen geben nie Rechte; Farbrolle bestimmt nur die Farbe');
t($throws(fn() => roles_self_color($helfer, $cy), 'ausgeschaltet'), 'Farbrolle selbst wählen: aus, solange nicht eingeschaltet');
set_setting('roles_self_color', '1');
roles_self_color($helfer, (int)$slug('farbe_gold')['id']);
$H = user_load($helfer);
t(in_array((int)$slug('farbe_gold')['id'], $H['role_ids'], true) && !in_array($cy, $H['role_ids'], true) && $throws(fn() => roles_self_color($helfer, $rLeitung), 'keine Farbrolle'), 'Farbrolle selbst wählen: eine Farbe, nur Farbrollen');
t(roles_update($O(), $rGast, ['color' => '#101010']) !== '' && roles_contrast(role_row($rGast)['color']) >= 4.5, 'Zu dunkle Farbe wird beim Speichern aufgehellt (≥ 4.5:1)');

// ---------- Vorschau, Abzeichen ----------
$_SESSION['auth'] = ['uid' => $lead];
$pv = role_preview_apply($L(), 1);
t(!in_array('system.manage', $pv['permissions'], true) && empty($pv['role_is_system']) && $pv['role_ids'] === [1], 'Ansicht als Rolle: nie mehr Rechte als in echt');
unset($_SESSION['auth']);
$bh = roles_badges_html(roles_user_rows($owner), 4, $owner);
$bh2 = roles_badges_html(roles_user_rows($helfer), 1, $helfer);
t(strpos($bh, 'Besitzerin') !== false && strpos($bh, 'Admin') !== false && strpos($bh2, 'Besitzerin') === false && strpos($bh2, '+') !== false && strpos(roles_badges_html(roles_user_rows($helfer), 9, $helfer), 'Verified') === false, 'Abzeichen: 👑 Besitzerin zuerst, „+n“, 18+ nie öffentlich');

// ---------- Darstellung ----------
$_GET = ['tab' => 'roles', 'role' => (string)$rHelfer, 'rt' => 'perms'];
ob_start(); admin_roles_view($O()); $html = ob_get_clean();
t(strpos($html, 'rl-split') !== false && strpos($html, 'rl-list') !== false && strpos($html, 'rl-detail') !== false && substr_count($html, 'role="tab"') === 5
    && strpos($html, 'role="switch"') !== false && strpos($html, 'Ungespeicherte') !== false && strpos($html, 'Rolle bearbeiten – ') !== false && strpos($html, '＋ Rolle erstellen') !== false
    && strpos($html, 'Berechtigungen löschen') !== false && strpos($html, 'Mitglieder verwalten (') !== false && strpos($html, 'sz-xl') !== false, 'Rollen-Seite: zwei Bereiche, 5 Reiter (mit 🔑 Zugang), Schalter, Speicherleiste, ＋ Rolle erstellen, XL-Karte');
t(stripos($html, '<script') === false && !preg_match('/\son[a-z]+\s*=/i', $html), 'Rollen-Seite ohne Inline-Skripte/-Ereignisse');
t(substr_count($html, 'btn-gold') === 1, 'Genau eine hervorgehobene Aktion (Änderungen speichern)');
$BOTNAME = 'ghostnodebot' . bin2hex(random_bytes(2)); auth_create($BOTNAME, 'Test-Passwort-123!', 2, 'GhostNode Bot');   // Dienst-Konto wie auf dem Server
$_GET = ['tab' => 'roles', 'role' => (string)$V['id'], 'rt' => 'members'];
ob_start(); admin_roles_view($O()); $html = ob_get_clean();
t(strpos($html, 'Diese Rolle wird durch') !== false && strpos($html, '18+ manuell freigeben') !== false && strpos($html, 'value="nx_age_grant_acc"') !== false && strpos($html, 'name="age_grant_user"') === false
    && strpos($html, 'name="note"') !== false && strpos($html, 'max="183"') !== false, 'Verwaltete Rolle: Hinweis; Besitzerin sieht „＋ 18+ manuell freigeben…“ – Formular direkt hier (Notiz, max. 183 Tage), kein Umweg');
t(strpos($html, '@' . $BOTNAME . ')') === false && strpos($html, 'GhostNode Bot') === false, 'Auswahl: Bot-Konto „GhostNode Bot“ nie auswählbar');
ob_start(); admin_roles_view($A2()); $html = ob_get_clean();
t(strpos($html, '18+ manuell freigeben') === false, 'Manuelle 18+-Freigabe nur für die Besitzerin');
$_GET = ['tab' => 'roles', 'role' => (string)$rLeitung];
ob_start(); admin_roles_view($L()); $html = ob_get_clean();
t(strpos($html, 'nur ansehen') !== false && strpos($html, 'data-rl-bar') === false, 'Rolle auf eigenem Rang: nur ansehen, keine Speicherleiste');
$chips = admin_roles_chips($L(), user_load($helfer), roles_user_rows($helfer), true);
t(strpos($chips, 'user_role_add') !== false && strpos($chips, '>Leitung<') === false && strpos($chips, 'Admin<') === false, 'Rollen-Chips: ＋ zeigt nur vergebbare Rollen');

echo "\n" . ($n - $fails) . '/' . $n . " Tests ok (" . $engine . ")\n";
exit($fails ? 1 : 0);
