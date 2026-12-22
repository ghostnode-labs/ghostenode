<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Nextcloud auf der Webseite: Recht cloud.access (keine Vorgabe für Rollen, nur Systemrolle), OIDC-App „nextcloud“ (idempotent,
 * genau eine Weiterleitung /apps/user_oidc/code, vertraulich, nur mit Recht, gesperrte/gebannte Konten nie), Admin-Karte „☁️ Nextcloud“
 * (nur system.manage, maskiert, ohne Formular), Werkzeug tools/nextcloud-oidc.php. Nur Testdaten – kein echtes Nextcloud, keine echten Konten.
 *   php tools/tests/nextcloud_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nextcloud_test.php          (dieselben Tests gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnnc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/roles.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/admin/nextcloud_card.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) {
    foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} }
    foreach (['pelican_oidc_client', 'mastodon_oidc_client', 'docs_oidc_client', 'nextcloud_oidc_client'] as $k) set_setting($k, '');
    $db->exec("DELETE FROM role_permissions WHERE permission = 'cloud.access'");
}

// ---------- Recht ----------
t(isset(PERMISSIONS['cloud.access']) && isset(ROLE_PERM_TITLES['cloud.access']) && in_array('cloud.access', role_permissions(1, true), true), 'Recht cloud.access existiert (mit Kurztitel), Administratoren (Systemrolle) haben es (' . $engine . ')');
t(!preg_match('/18|nsfw|🔞/i', PERMISSIONS['cloud.access'][0]) && str_contains(PERMISSIONS['cloud.access'][0], 'nie mit Admin-Rechten'), 'Recht cloud.access: nichts mit 18+, Hinweis „nie Admin“');
$cnt = (int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = 'cloud.access'")->fetchColumn();
t($cnt === 0, 'keine Vorgabe: keine Rolle bekommt cloud.access von selbst (nur die Systemrolle hat alle Rechte)');
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['NcT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$RC = $mkrole(['cloud.access']);
$UC = auth_create('ncu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $RC, 'Cloud-Nutzerin');
$UD = auth_create('ncd' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access', 'social.access', 'panel.access']), 'Nur andere Dienste');
$UOFF = auth_create('nco' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['cloud.access']), 'Gesperrt');
$UBAN = auth_create('ncb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['cloud.access']), 'Gebannt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UOFF]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$UBAN, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$UBAN, time()]);

// ---------- Nextcloud-App (idempotent, getrennt von den anderen Diensten) ----------
$red = 'https://cloud.site.test/apps/user_oidc/code';
$docs = oidc_docs_client('https://docs.site.test/ssoauth');
$c1 = oidc_nextcloud_client($red);
$c2 = oidc_nextcloud_client($red);
$cnt = (int)$db->query('SELECT COUNT(*) FROM oauth_apps WHERE name = ' . $db->quote(OIDC_NEXTCLOUD_NAME))->fetchColumn();
t($c1['created'] && preg_match('/^gnc_[0-9a-f]{24}$/', $c1['client_id']) && preg_match('/^gns_[0-9a-f]{48}$/', $c1['secret']) && !$c2['created'] && $c2['secret'] === '' && $c2['client_id'] === $c1['client_id'] && $cnt === 1,
    'Nextcloud-App: einmal angelegt, zweiter Lauf ohne neues Geheimnis');
t($c1['client_id'] !== $docs['client_id'] && setting('nextcloud_oidc_client', '') === $c1['client_id'], 'Nextcloud-App getrennt von der Dokumente-App (eigene client_id + Einstellung)');
$app = oa_app_by_client($c1['client_id']);
t($app && $app['req_perm'] === 'cloud.access' && (int)$app['user_id'] === 0 && !$app['public'] && $app['secret_hash'] === hash('sha256', $c1['secret']) && $app['redirects'] === [$red],
    'Nextcloud-App: vertraulich, Geheimnis nur als Hash, Recht cloud.access, genau eine Weiterleitung');
t(oidc_first_party($app), 'Nextcloud-App ist eigene Dienst-App (keine Zustimmungs-Seite)');
t(throws(fn() => oidc_nextcloud_client('http://cloud.site.test/apps/user_oidc/code')), 'nur https');
$c3 = oidc_nextcloud_client($red, true);
t(!$c3['created'] && preg_match('/^gns_[0-9a-f]{48}$/', $c3['secret']) && $c3['secret'] !== $c1['secret'] && oa_app_by_client($c1['client_id'])['secret_hash'] === hash('sha256', $c3['secret']), '--rotate: neues Geheimnis, gleiche client_id');
$disc = oidc_discovery();
t(in_array('S256', $disc['code_challenge_methods_supported'], true) && in_array('preferred_username', $disc['claims_supported'], true) && in_array('email', $disc['claims_supported'], true), 'Discovery: PKCE (S256), preferred_username + email (user_oidc braucht sie)');

// ---------- Anmeldung: nur mit cloud.access, nie gesperrt/gebannt ----------
$app = oa_app_by_client($c1['client_id']);
$uc = user_load($UC); $ud = user_load($UD); $uoff = user_load($UOFF); $uban = user_load($UBAN);
t(oidc_user_allowed($app, $uc) && !oidc_user_allowed($app, $ud) && !oidc_user_allowed($app, null), 'Recht: nur cloud.access (docs/social/panel reichen nicht)');
t(!oidc_user_allowed($app, $uoff), 'gesperrtes Konto (active = 0): keine Anmeldung');
t(!oidc_user_allowed($app, $uban), 'gebanntes Konto: keine Anmeldung');
t(!oidc_user_allowed(oa_app_by_client($docs['client_id']), $uc), 'cloud.access öffnet nicht die Dokumente');
$tok = oidc_id_token($app, $uc, ['s' => ['openid', 'profile', 'email'], 'n' => 'nonce1']);
$pl = json_decode((string)base64_decode(strtr(explode('.', $tok)[1], '-_', '+/')), true);
t(($pl['preferred_username'] ?? '') === $uc['username'] && ($pl['aud'] ?? '') === $c1['client_id'] && ($pl['sub'] ?? '') === (string)$UC && !isset($pl['groups']) && !isset($pl['is_admin']),
    'id_token: preferred_username = GhostNode-Name, keine Gruppen/Admin-Angaben');

// ---------- Liste für den Abgleich (wer darf sich anmelden?) ----------
$subs = oidc_nextcloud_allowed_subs();
t(in_array((string)$UC, $subs, true) && !in_array((string)$UD, $subs, true) && !in_array((string)$UOFF, $subs, true) && !in_array((string)$UBAN, $subs, true),
    'Abgleich-Liste: nur cloud.access, ohne gesperrte/gebannte Konten');
t(count(array_filter($subs, fn($s) => !preg_match('/^[0-9]{1,12}$/', $s))) === 0, 'Abgleich-Liste: nur Konto-Nummern (= Kennung in Nextcloud)');
$UEXP = auth_create('nce' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $RC, 'Abgelaufen');
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $UEXP]);
t(!in_array((string)$UEXP, oidc_nextcloud_allowed_subs(), true), 'Abgleich-Liste: abgelaufenes Konto fehlt');
$uexp = user_load($UEXP);
t(!oidc_user_allowed($app, $uexp) && !oidc_user_allowed(['req_perm' => ''], $uexp) && !oidc_user_allowed(oa_app_by_client($docs['client_id']), $uexp),
    'abgelaufenes Konto: keine Anmeldung bei Nextcloud und keiner anderen Dienst-App (gilt auch beim Token-Austausch)');
$inc = (string)file_get_contents(__DIR__ . '/../../inc/modules/oauth.php');
t(str_contains($inc, "if (!oidc_user_allowed(\$app, \$u)) throw new OaError('access_denied'"), 'Token-Austausch prüft oidc_user_allowed (damit auch Ablauf, Bann, Recht)');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission = 'cloud.access'")->execute([$RC]);
t(!in_array((string)$UC, oidc_nextcloud_allowed_subs(), true), 'Abgleich-Liste: Recht entzogen → Konto fehlt (wird in Nextcloud deaktiviert)');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RC, 'cloud.access']);
t(str_contains((string)file_get_contents(__DIR__ . '/../nextcloud-oidc.php'), "\$cmd === 'liste'"), 'tools/nextcloud-oidc.php: Befehl „liste“');

// ---------- Admin-Karte ----------
$st = ['installed' => true, 'url' => 'https://cloud.site.test', 'version' => '34.0.6', 'pinned' => '34.0.6', 'sso' => true, 'sso_auto' => true, 'mail' => 'aus', 'speicher' => false,
    'data_backup' => false, 'ready' => true, 'unit' => true, 'cron' => true, 'containers' => ['app' => true, 'redis' => false], 'updated' => time()];
$admin = ['id' => 1, 'permissions' => ['system.manage', 'admin.access']];
$html = sv_nextcloud_card($st, $admin);
t(str_contains($html, 'class="panel sv-nextcloud sz-m"') && str_contains($html, '>cloud.site.test<') && str_contains($html, '34.0.6'), 'Admin-Karte: Adresse, Version, Größe sz-m (4-Spalten-Raster)');
t(str_contains($html, 'an – nur GhostID (automatisch)') && str_contains($html, 'ghostnode nextcloud sso an|aus') && str_contains($html, 'Timer aktiv'), 'Admin-Karte: SSO an/aus + Befehl, Hintergrundjobs');
t(substr_count($html, '● läuft') === 2 && substr_count($html, '● aus') === 1, 'Admin-Karte: Dienst + Container (app läuft, Valkey aus)');
t(str_contains($html, 'Datenbank + config (Dateien nicht)') && str_contains($html, 'cloud.access') && str_contains($html, 'Systemrolle'), 'Admin-Karte: Backup-Umfang (Dateien nicht), Rollen mit Zugang');
t(str_contains($html, 'href="https://cloud.site.test/"') && str_contains($html, 'rel="noopener noreferrer"') && !str_contains($html, '<form') && !str_contains($html, '<script'), 'Admin-Karte: Link „Nextcloud öffnen“, kein Formular, kein Skript');
t(!preg_match('/gns_|secret|password|passwort:/i', $html), 'Admin-Karte: keine Geheimnisse');
t(str_contains(sv_nextcloud_card(['gesperrt' => 3] + $st, $admin), 'Ohne Recht deaktiviert') && !str_contains($html, 'Ohne Recht deaktiviert'), 'Admin-Karte: Zahl der vom Abgleich deaktivierten Konten (nur wenn gemeldet)');
$html2 = sv_nextcloud_card(['sso' => false, 'version' => '35.0.3', 'pinned' => '35.0.3', 'data_backup' => true, 'mail' => 'mailcow'] + $st, $admin);
t(str_contains($html2, '>aus<') && str_contains($html2, 'über Mailcow') && str_contains($html2, 'Datenbank + config + Dateien'), 'Admin-Karte: SSO aus, Mail über Mailcow, Datenordner im Backup');
t(str_contains($html, 'Hauptspeicher (Dateien)') && str_contains($html, '>lokal<') && str_contains($html, 'hauptspeicher storagebox --host='), 'Admin-Karte: Hauptspeicher lokal + Befehl für die Storage Box');
$hb = sv_nextcloud_card(['hauptspeicher' => 'storagebox', 'hauptspeicher_eingehaengt' => true, 'hauptspeicher_alte_kopie' => true, 'data_backup' => true] + $st, $admin);
t(str_contains($hb, 'Storage Box · eingehängt') && str_contains($hb, 'nur durch Snapshots der Storage Box') && !str_contains($hb, 'Datenbank + config + Dateien') && str_contains($hb, 'alte-kopie-loeschen') && str_contains($hb, 'Snapshots in der Hetzner Console'),
    'Admin-Karte: Hauptspeicher Storage Box eingehängt, Backup-Hinweis Snapshots (Dateien nicht im lokalen Backup), alte Kopie');
$hb2 = sv_nextcloud_card(['hauptspeicher' => 'storagebox', 'hauptspeicher_eingehaengt' => false] + $st, $admin);
t(str_contains($hb2, '<b class="sv-bad">Storage Box · NICHT eingehängt</b>') && !str_contains($hb2, 'Alte lokale Kopie'), 'Admin-Karte: Storage Box nicht eingehängt → rot, ohne alte Kopie keine Zeile');
t(str_contains(sv_nextcloud_card(['hauptspeicher' => 'storagebox', 'hauptspeicher_eingehaengt' => '<x>'] + $st, $admin), 'Storage Box · ?'), 'Admin-Karte: ungültiger Mount-Stand → „?“');
$TB = 1099511627776;
$f = sv_nextcloud_card(['hauptspeicher' => 'storagebox', 'hauptspeicher_eingehaengt' => true, 'box_gesamt' => 20 * $TB, 'box_belegt' => 17 * $TB, 'budget' => 10 * $TB,
    'nutzung' => ['belegt' => 9 * $TB + 200, 'quota_summe' => 12 * $TB, 'unbegrenzt' => 0]] + $st, $admin);
t(str_contains($f, '<b class="sv-warn">17,0 TB von 20,0 TB (85 %)</b>') && str_contains($f, 'GhostCloud-Budget<') && str_contains($f, '<b class="sv-bad">9,0 TB von 10,0 TB (90 %)</b>'),
    'Admin-Karte: Füllstand Box (85 % → gelb) und Budget (90 % → rot) getrennt');
t(str_contains($f, '12,0 TB für 10,0 TB – überbucht'), 'Admin-Karte: Summe der Quotas gegen das Budget, Überbuchung sichtbar');
$f2 = sv_nextcloud_card(['hauptspeicher' => 'storagebox', 'hauptspeicher_eingehaengt' => true, 'box_gesamt' => 20 * $TB, 'box_belegt' => 2 * $TB, 'nutzung' => ['belegt' => $TB, 'quota_summe' => 0, 'unbegrenzt' => 3]] + $st, $admin);
t(str_contains($f2, 'GhostCloud-Budget (ganze Box)') && str_contains($f2, '<b class="sv-ok">2,0 TB von 20,0 TB (10 %)</b>') && str_contains($f2, '3 ohne Grenze'), 'Admin-Karte: ohne Budget = ganze Box, Konten ohne Grenze');
t(!str_contains(sv_nextcloud_card(['hauptspeicher' => 'storagebox', 'box_gesamt' => '20', 'box_belegt' => -1] + $st, $admin), 'Storage Box gesamt'), 'Admin-Karte: ungültige Füllstand-Werte → keine Zeile');
$html3 = sv_nextcloud_card(['version' => '34.0.6', 'pinned' => '35.0.3'] + $st, $admin);
t(str_contains($html3, '(fest: 35.0.3)'), 'Admin-Karte: feste Version, wenn sie noch nicht läuft');
t(sv_nextcloud_card($st, ['id' => 2, 'permissions' => ['admin.access']]) === '' && sv_nextcloud_card($st, null) === '' && sv_nextcloud_card($st, ['preview' => 3] + $admin) === '', 'Admin-Karte: nur mit system.manage (nicht in „Ansicht als Rolle“)');
t(sv_nextcloud_card(null, $admin) === '' && sv_nextcloud_card(['installed' => false], $admin) === '', 'Admin-Karte: unsichtbar ohne Nextcloud');
$bad = sv_nextcloud_card(['installed' => true, 'url' => 'javascript:alert(1)', 'version' => '34<b>'], $admin);
$bad = preg_replace('#<svg class="gn-ui".*?</svg>#', '', $bad);   // Bedien-Zeichen verweisen auf das eigene Sprite (href)
t(!str_contains($bad, 'href=') && !str_contains($bad, '34<b>') && !str_contains($bad, '34&lt;b') && str_contains($bad, '>?<'), 'Admin-Karte: fremdes Schema nie als Link, ungültige Werte als „?“');
$roleNames = array_column(sv_nc_access_roles(), 'id');
t(in_array($RC, $roleNames, true) && !in_array((int)user_load($UD)['role_id'], $roleNames, true), 'Rollen mit Zugang: genau die mit cloud.access (+ Systemrolle)');
$tab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/nextcloud_card.php'") && str_contains($tab, "sv_nextcloud_card(\$s['nextcloud'] ?? null, \$cu)") && str_contains($tab, "'ghostnode-nextcloud' => 'Nextcloud (Docker)'"), 'Server-Bereich: Karte + Dienst in der Liste');

// ---------- Werkzeug fürs Root-Script ----------
$tool = (string)file_get_contents(__DIR__ . '/../nextcloud-oidc.php');
t(str_contains($tool, "PHP_SAPI !== 'cli'") && str_contains($tool, "'/apps/user_oidc/code'") && !preg_match('/echo[^;]*secret_hash/', $tool), 'tools/nextcloud-oidc.php: nur Kommandozeile, Weiterleitung /apps/user_oidc/code, kein Hash in der Ausgabe');
$out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../nextcloud-oidc.php') . ' ensure --url=http://cloud.x.test 2>&1', $out, $rc);
t($rc === 1 && str_contains(implode("\n", $out), '--url'), 'tools/nextcloud-oidc.php: http-Adresse abgelehnt');
$out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../nextcloud-oidc.php') . ' ensure --url=https://cloud.x.test/pfad 2>&1', $out, $rc);
t($rc === 1, 'tools/nextcloud-oidc.php: Adresse mit Pfad abgelehnt');
$out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../nextcloud-oidc.php') . ' 2>&1', $out, $rc);
t($rc === 2 && str_contains(implode("\n", $out), 'Aufruf'), 'tools/nextcloud-oidc.php: ohne Befehl → Aufruf-Hinweis, Exit 2');

// ---------- Entfernen: nur die Nextcloud-App ----------
t(oidc_nextcloud_client_remove() === true && oa_app_by_client($c1['client_id']) === null && setting('nextcloud_oidc_client', '') === '' && oa_app_by_client($docs['client_id']) !== null, 'remove: Nextcloud-App weg, Dokumente-App bleibt');
t(oidc_nextcloud_client_remove() === false, 'remove zweimal: nichts mehr da');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
