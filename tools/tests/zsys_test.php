<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Gruppe „🖥️ System“ der Zentrale (inc/admin/system_pages.php, server_tab.php, backup_tab.php, nav.php):
 * (a) jede frühere Server-Karte steht auf genau einer neuen Seite, (b) alte Adressen/Anker + Rücksprung nach dem Speichern,
 * (c) ohne Systemrechte keine der neuen Reiter, (d) Sichtbarkeit von GhostStrip/18+ und Nur-RootAdmin-Karten unverändert (Admin / RootAdmin / Besitzerin).
 * Nur Mocks (Wegwerf-Ordner, Mock-Status), keine echten Konten.
 *   php tools/tests/zsys_test.php            (SQLite)      ·      php tools/ci/my.php tools/tests/zsys_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnzs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data'); define('SV_DIR', $tmp . '/agent'); define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require $root . '/inc/admin/backup_tab.php';
require $root . '/inc/admin/nav.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db();
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Zs' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; current_user(true); test_2fa_session($uid); };
$pw = 'Test-Passwort-123!'; $r6 = fn(string $p) => $p . bin2hex(random_bytes(3));
$SYS = $mkrole(['system.manage', 'admin.access']); $NOSYS = $mkrole(['admin.access']); $BKONLY = $mkrole(['admin.access', 'backup.download']);
$owner = auth_account(); if (!$owner) { auth_create($r6('zsown'), $pw, 1, 'Besitzerin'); $owner = auth_account(); }
$OWN = (int)$owner['id'];
$ADM = auth_create($adm = $r6('zsadm'), $pw, $SYS); $ROOT = auth_create($rt = $r6('zsroot'), $pw, $SYS);
$NS = auth_create($r6('zsns'), $pw, $NOSYS); $BK = auth_create($r6('zsbk'), $pw, $BKONLY);
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n" . $rt . "\n");
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'host' => 'testhost', 'services' => [['name' => 'nginx', 'active' => true]],
    'pelican' => ['installed' => true], 'mastodon' => ['installed' => true], 'pixelfed' => ['installed' => true], 'nextcloud' => ['installed' => true], 'docs' => ['installed' => true],
    'matrix' => ['installed' => true], 'mail' => ['on' => true], 'firewall' => ['on' => true, 'rules' => []], 'ssh' => ['active' => true, 'port' => '22', 'keys' => [], 'failed_24h' => 3, 'logins' => [], 'password' => 'no', 'root' => 'no'], 'backup' => ['keep_days' => 14]]));
$page = function (string $p, string $sub = '') { ob_start(); try { admin_server_view($p, $sub); } finally { $o = ob_get_clean(); } return $o; };
$src = fn(string $f) => (string)file_get_contents($root . '/' . $f);
$block = function (string $s, string $a, string $b) { $i = strpos($s, $a); $j = $i === false ? false : strpos($s, $b, $i); return $i === false || $j === false ? '' : substr($s, $i, $j - $i); };
$st = $src('inc/admin/server_tab.php'); $bk = $src('inc/admin/backup_tab.php');

// ---------- (a) jede frühere Server-Karte steht auf genau einer neuen Seite
$srv = $block($st, "<?php if (\$page === 'server'): ?>\n    <?php if (\$age", '/* server */'); $vpn = $block($st, "<?php if (\$page === 'vpn'): ?>", '/* vpn */'); $rta = $block($st, "<?php if (\$page === 'rootadmin'): ?>", '/* rootadmin */');
$dst = $block($st, "<?php if (\$page === 'dienste'): ?>", '/* dienste */');
$sub = function (string $k) use ($dst) { return $GLOBALS['block']($dst, "case '$k':", 'break;'); };
$map = [   // Karte (Funktion bzw. Überschrift) => [Seite, Quelltext-Block]
    '// System</span>' => $srv, '// Dienste</span>' => $srv, '// Aktionen</span>' => $srv, '// Geplante Aufgaben</span>' => $srv, 'sv_versionen_card(' => $srv, 'sv_upd_card()' => $srv, 'sv_procs_panel()' => $srv,
    '// Protokolle ansehen' => $srv, '// Aufträge aus dem Admin-Panel' => $srv, '// Protokoll (/var/log/ghostnode-cron.log)' => $srv,
    'sv_vpn_card(' => $vpn, 'sv_fg_card()' => $vpn, 'sv_fw_card(' => $vpn, '// SSH-Zugang' => $vpn, '// SSH-Schlüssel (root)' => $vpn, '// Gesperrte IPs (fail2ban)' => $vpn,
    'sv_su_card()' => $rta,
    'sv_pelican_card(' => $sub('pelican'), 'sv_plim_card(' => $sub('pelican'), 'sv_mastodon_card(' => $sub('mastodon'), 'sv_pixelfed_card(' => $sub('pixelfed'),
    'sv_darkroom_card(' => $sub('darkroom'), 'sv_chat18_card(' => $sub('darkroom'), 'sv_matrix_card(' => $sub('matrix'), 'sv_matrix_bruecken_card(' => $sub('matrix'),
    'sv_nextcloud_card(' => $sub('nextcloud'), 'sv_docs_card(' => $sub('docs'), 'sv_mail_card(' => $sub('mail'), 'sv_fdroid_card(' => $sub('fdroid'),
];
$ok = true; $bad = '';
foreach ($map as $card => $blk) {
    $inBlock = $blk !== '' && substr_count($blk, $card) === 1;
    $inFile = substr_count(preg_replace('/function [a-z_0-9]+\(/', 'function X(', $st), $card);   // genau eine Verwendung in server_tab.php (Funktions-Deklarationen zählen nicht)
    if (!$inBlock || $inFile !== ($card === 'sv_procs_panel()' ? 2 : 1)) { $ok = false; $bad .= " [$card block=" . ($inBlock ? 1 : 0) . " datei=$inFile]"; }
}
t($ok, 'jede frühere Server-Karte (29 Stück) steht auf genau einer Seite (Server, Dienste/…, VPN & Firewall, RootAdmin)' . $bad);
t(substr_count($st, 'sv_nextcloud_tools(') === 1 && str_contains($dst, "sv_nextcloud_tools("), 'Nextcloud-Werkzeuge nur auf der Unterseite GhostCloud');
t(substr_count($bk, "sv_cloud_card(") === 1 && substr_count($bk, 'bk_speicher_section(') === 1 && !str_contains($bk, "echo '</div>' . bk_speicher_section"), '☁ Cloud-Kopie auf Backup, 🗄 Zusatzspeicher nur auf der Seite Speicher');
t(!str_contains($srv, 'sv_su_card') && !str_contains($srv, 'sv_pelican_card') && !str_contains($srv, 'sv_fw_card') && !str_contains($vpn, 'sv_su_card'), 'Server-Seite: keine Dienst-, Firewall- oder RootAdmin-Karten mehr');
// Unterseiten: jede Dienste-Karte ist über genau eine Unterseite erreichbar, alle Unterseiten stehen in ZS_DIENSTE
preg_match_all("/case '([a-z]+)':/", $dst, $cm);
t(array_values(array_diff(array_keys(ZS_DIENSTE), ['uebersicht'])) === $cm[1], 'Untermenü = Fälle der Seite (' . implode(',', $cm[1]) . ')');

$login($ROOT);
$o = $page('server');
t(str_contains($o, '// System</span>') && str_contains($o, '// Dienste</span>') && str_contains($o, '// Aktionen</span>') && str_contains($o, '// Geplante Aufgaben</span>') && !str_contains($o, 'id="sv-su"') && !str_contains($o, 'id="sv-fw"') && !str_contains($o, 'class="zs-sub"'), 'Seite Server (gerendert): System, Dienste, Aktionen, Geplante Aufgaben – sonst nichts davon');
$o = $page('vpn'); t(str_contains($o, 'id="sv-fw"') && str_contains($o, '// SSH-Zugang') && str_contains($o, 'id="sv-vpn"') && !str_contains($o, '// Aktionen</span>'), 'Seite VPN & Firewall (gerendert): GhostVPN, Firewall, SSH');
$o = $page('rootadmin'); t(str_contains($o, 'id="sv-su"') && !str_contains($o, 'id="sv-fw"'), 'Seite RootAdmin (gerendert)');
$o = $page('dienste', 'pelican'); t(str_contains($o, 'class="zs-sub"') && str_contains($o, 'aria-current="page"') && str_contains($o, 'GhostServers') && str_contains($o, 'tab=dienste&amp;d=mastodon') && !str_contains($o, 'sv-darkroom'), 'Dienste/GhostServers: Untermenü mit aria-current, nur diese Karten');
$o = $page('dienste', 'gibtsnicht'); t(str_contains($o, 'aria-current="page"'), 'Dienste: unbekannte Unterseite → Standardseite, nie leer');
$o = $page('dienste', 'fdroid'); t(str_contains($o, 'class="zs-sub"') && str_contains($o, 'F-Droid'), 'Dienste/F-Droid rendert');

// ---------- (b) alte Adressen, Anker, Rücksprung
t(isset(SV_ADMIN_TABS['server']) && isset(DST_ADMIN_TABS['dienste']) && isset(BK_ADMIN_TABS['backup']) && isset(SYS_ADMIN_TABS['vpn']), 'Alte Reiter „server“, „dienste“, „backup“ bleiben gültig (Adresse admin.php?tab=server geht weiter)');
$js = $src('assets/js/zsys-legacy.js'); $okA = true; $why = '';
foreach (ZS_LEGACY_ANCHORS as $a => [$tab, $d]) {
    $cardSrc = '';
    foreach (glob($root . '/inc/admin/*.php') as $f) if (str_contains((string)file_get_contents($f), 'id="' . $a . '"')) $cardSrc .= basename($f) . ' ';
    if ($cardSrc === '' || !isset(['dienste' => 1, 'rootadmin' => 1, 'vpn' => 1, 'speicher' => 1][$tab])) { $okA = false; $why .= " $a"; }
}
t($okA, 'jeder alte Anker (#sv-su, #sv-fw, #zusatzspeicher …) existiert in einer Karte und zeigt auf einen neuen Reiter' . $why);
t(ZS_LEGACY_ANCHORS['sv-matrix-admin'] === ['dienste', 'matrix'] && ZS_LEGACY_ANCHORS['sv-su'] === ['rootadmin', ''] && ZS_LEGACY_ANCHORS['zusatzspeicher'] === ['speicher', ''] && ZS_LEGACY_ANCHORS['cloud-import'][0] === 'speicher', 'Anker-Zuordnung: GhostChat-Admin, RootAdmin, Zusatzspeicher, Umzug');
t(str_contains($js, 'location.replace') && str_contains($js, 'data-map') && !str_contains($js, 'eval('), 'Weiterleitungs-Skript: externe Datei, Zuordnung als data-Attribut');
t(str_contains($page('server'), 'zsys-legacy.js') && str_contains($page('server'), 'data-map='), 'Seite Server lädt das Weiterleitungs-Skript');
zs_ctx('dienste', 'pelican'); $f = zs_tab_fields();
t(str_contains($f, 'name="tab" value="dienste"') && str_contains($f, 'name="back_q" value="d=pelican"') && (bool)preg_match('/^[a-z0-9&=_.-]{1,120}$/i', 'd=pelican'), 'Rücksprung: Formulare auf Dienste/GhostServers kehren dorthin zurück (back_q passt zur Prüfung in admin.php)');
zs_ctx('vpn'); t(zs_tab_fields() === '<input type="hidden" name="tab" value="vpn">', 'Rücksprung: Seite VPN → tab=vpn ohne back_q');
$adm_src = $src('admin.php');
t(str_contains($adm_src, "'&' . \$_POST['back_q']") && str_contains($adm_src, 'admin_server_view(\'dienste\', (string)($_GET[\'d\'] ?? \'\'))') && str_contains($adm_src, 'admin_speicher_view()'), 'admin.php: back_q-Rücksprung, Dienste-Unterseite ?d=, Speicher-Ansicht');
$leftover = 0; foreach (glob($root . '/inc/admin/*_card.php') as $f) if (str_contains((string)file_get_contents($f), 'name="tab" value="server"')) $leftover++;
t($leftover === 0 && !str_contains($st, 'name="tab" value="server"'), 'keine Karte schickt mehr fest „tab=server“ zurück (Rücksprung immer auf die eigene Seite)');

// ---------- (c) ohne Systemrechte keine neuen Reiter
$tabsFor = function (int $uid) use ($login) {
    $login($uid);
    $T = BK_ADMIN_TABS + SV_ADMIN_TABS + DST_ADMIN_TABS + SYS_ADMIN_TABS;
    return array_filter($T, fn($t) => $t[2] === null || count(array_filter((array)$t[2], 'can')) > 0);   // gleicher Filter wie in admin.php
};
t(array_keys($tabsFor($NS)) === [], 'Admin ohne Systemrechte: keiner der Reiter Server, Backup, Speicher, Dienste, VPN & Firewall, RootAdmin');
t(!isset(admin_nav_groups($tabsFor($NS) + ['overview' => []])['server']), 'Menü: Gruppe „System“ fehlt dann ganz');
t(array_keys($tabsFor($BK)) === ['backup'], 'Nur Recht backup.download: nur 💾 Backup (wie bisher), kein Speicher/Server/Dienste');
t(array_keys($tabsFor($ADM)) === ['backup', 'speicher', 'server', 'dienste', 'vpn', 'rootadmin'] || count($tabsFor($ADM)) === 6, 'system.manage: alle sechs Reiter');
$g = admin_nav_groups($tabsFor($ADM) + ['users' => [], 'roles' => []]);
t($g['server'][1] === 'System' && $g['server'][2] === ['server', 'backup', 'speicher', 'dienste', 'vpn'] && in_array('rootadmin', $g['people'][2], true) && !in_array('rootadmin', $g['server'][2], true), 'Menü: Gruppe „System“ (Server, Backup, Speicher, Dienste, VPN & Firewall); RootAdmin unter „Benutzer & Rechte“');
t(array_keys(array_filter(ADMIN_NAV_GROUPS, fn($x) => $x[1] === 'System')) === ['server'] && ADMIN_NAV_GROUPS['people'][1] === 'Benutzer & Rechte', 'Gruppennamen eindeutig: „System“ nur einmal');
// die Aktionen (POST) behalten ihre Rechte
t(str_contains($adm_src, "'sv_do' => 'system.manage'") && str_contains($adm_src, '$perm_for += DST_ADMIN_ACTIONS;') && SV_SU_ADMIN_ACTIONS === ['sv_su_add' => 'system.manage', 'sv_su_del' => 'system.manage'] && BK_ADMIN_ACTIONS['bk_speicher'] === 'system.manage', 'POST-Rechte unverändert (sv_do, dst_do, RootAdmin-Karte, bk_speicher = system.manage)');

// ---------- (d) Sichtbarkeit je Rolle unverändert
$subsFor = function (int $uid) use ($login) { $login($uid); return array_keys(zs_dienst_subs(current_user())); };
t(!in_array('uebersicht', $subsFor($ADM), true) && in_array('pelican', $subsFor($ADM), true), 'normaler Admin: keine „Übersicht“ (frühere Dienste-Seite nur RootAdmin/Besitzerin), aber die Dienst-Karten wie bisher');
t(in_array('uebersicht', $subsFor($ROOT), true) && in_array('uebersicht', $subsFor($OWN), true), 'RootAdmin und Besitzerin: „Übersicht“ sichtbar');
t(zs_dienst_sub('', current_user()) === 'uebersicht' && ($login($ADM) || true) && zs_dienst_sub('', current_user()) === 'pelican', 'Standardseite: Übersicht für RootAdmin/Besitzerin, sonst die erste Unterseite');
$login($ADM); $me = current_user();
t(sv_darkroom_card($me) === '' && sv_chat18_card($me, true) === '' && !isset(zs_dienst_subs($me)['darkroom']), 'GhostStrip: normaler Admin ohne eingerichteten Darkroom – weder Karte noch Unterseite');
$login($OWN); $me = current_user();
t(isset(zs_dienst_subs($me)['darkroom']), 'GhostStrip: Besitzerin sieht die Unterseite');
$login($ROOT); $me = current_user();
t((sv_chat18_card($me, true) === '' || dr_card_is_owner($me)) && dst_allowed($me), 'GhostStrip-Chat: Karte nur, wenn die Person laut Karte Besitzerin ist (dr_card_is_owner); RootAdmin: Dienste-Verwaltung ja');
$login($ADM); $me = current_user(); ob_start(); admin_dienste_view($me); $o = ob_get_clean();
t(str_contains($o, 'nur für RootAdmin und die Besitzerin') && !str_contains($o, 'dst-card'), 'Übersicht: normaler Admin sieht auch bei direktem Aufruf nur den Hinweis');
$o = $page('rootadmin'); t(str_contains($o, 'nur RootAdmins') || !str_contains($o, 'value="sv_su_add"'), 'RootAdmin-Karte: normaler Admin ohne Ernennen-Formular');
$o = $page('dienste', 'uebersicht'); t(!str_contains($o, 'dst-card') && str_contains($o, 'aria-current="page"'), 'Normaler Admin auf ?d=uebersicht: Ersatz-Unterseite, keine Dienste-Karten der RootAdmins');

// ---------- ohne Agent-Status: nie leere Seiten
unlink(SV_DIR . '/status.json');
foreach (['server', 'vpn', 'rootadmin'] as $p) t(str_contains($page($p), 'GhostNode-Root-Server'), "ohne Agent: Seite $p zeigt den Hinweis statt leer zu bleiben");
t(str_contains($page('dienste', 'pelican'), 'GhostNode-Root-Server'), 'ohne Agent: Dienste-Unterseite zeigt den Hinweis');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
