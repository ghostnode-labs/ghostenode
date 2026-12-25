<?php
/**
 * Tests für die GhostPad (CryptPad) auf der Webseite: Recht docs.access (einmalige Vorgabe für die Standardrolle), OIDC-App „docs“
 * (idempotent, exakte Weiterleitung /ssoauth, PKCE, nur mit Recht, gesperrte/gebannte Konten nie), Widget „📝 Dokumente“ (nur mit Recht,
 * nur Verweise), Leiste/„Mein Bereich“, Admin-Karte (nur system.manage, maskiert), Werkzeug tools/docs-oidc.php.
 * Nur Testdaten – kein echtes CryptPad, keine echten Konten.
 *   php tools/tests/docs_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/docs_test.php          (dieselben Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndocs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/core/widgets.php';
require __DIR__ . '/../../inc/modules/docs.php';
require __DIR__ . '/../../inc/admin/docs_card.php';
require_once __DIR__ . '/../../inc/admin/nav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) {
    foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} }
    foreach (['pelican_oidc_client', 'mastodon_oidc_client', 'docs_oidc_client'] as $k) set_setting($k, '');
    set_setting(DOCS_SEED_SETTING, '0');
    $db->exec("DELETE FROM role_permissions WHERE permission = 'docs.access'");
}

// ---------- Recht ----------
t(isset(PERMISSIONS['docs.access']) && isset(ROLE_PERM_TITLES['docs.access']) && in_array('docs.access', role_permissions(1, true), true), 'Recht docs.access existiert (mit Kurztitel), Administratoren (Systemrolle) haben es (' . $engine . ')');
t(!preg_match('/18|nsfw|🔞/i', PERMISSIONS['docs.access'][0]), 'Recht docs.access hat nichts mit 18+ zu tun');
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['DocT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UD = auth_create('doc' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'Doku-Nutzerin');
$UP = auth_create('dpn' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['panel.access']), 'Nur Panel');
$UOFF = auth_create('dof' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'Gesperrt');
$UBAN = auth_create('dbn' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'Gebannt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UOFF]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$UBAN, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$UBAN, time()]);

// ---------- Vorgabe: Standardrolle bekommt docs.access genau einmal ----------
$def = roles_default_id();
$hasDef = function () use ($db, $def) { $s = $db->prepare("SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission = 'docs.access'"); $s->execute([$def]); $c = (int)$s->fetchColumn(); $s->closeCursor(); return $c; };
t($def > 0 && $hasDef() === 0, 'vorher: Standardrolle ohne docs.access');
t(docs_access_seed() === true && $hasDef() === 1 && setting(DOCS_SEED_SETTING, '') === '1', 'erste Einrichtung: Standardrolle („Mitglied“) bekommt docs.access');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission = 'docs.access'")->execute([$def]);
t(docs_access_seed() === false && $hasDef() === 0, 'weggenommen bleibt weggenommen (Vorgabe nur einmal, danach entscheidet die Rollen-Verwaltung)');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$def, 'docs.access']);
$MEM = auth_create('dmb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $def, 'Mitglied');
t(in_array('docs.access', user_load($MEM)['permissions'], true), 'neues Mitglied (Standardrolle) hat docs.access');

// ---------- Dokumente-App (idempotent, getrennt von Panel/Mastodon) ----------
$red = 'https://docs.site.test/ssoauth';
$pel = oidc_pelican_client('https://panel.site.test/auth/oauth/callback/ghostnode');
$c1 = oidc_docs_client($red);
$c2 = oidc_docs_client($red);
$cnt = (int)$db->query('SELECT COUNT(*) FROM oauth_apps WHERE name = ' . $db->quote(OIDC_DOCS_NAME))->fetchColumn();
t($c1['created'] && preg_match('/^gnc_[0-9a-f]{24}$/', $c1['client_id']) && preg_match('/^gns_[0-9a-f]{48}$/', $c1['secret']) && !$c2['created'] && $c2['secret'] === '' && $c2['client_id'] === $c1['client_id'] && $cnt === 1,
    'Dokumente-App: einmal angelegt, zweiter Lauf ohne neues Geheimnis');
t($c1['client_id'] !== $pel['client_id'] && setting('docs_oidc_client', '') === $c1['client_id'], 'Dokumente-App getrennt von der Panel-App (eigene client_id + Einstellung)');
$app = oa_app_by_client($c1['client_id']);
t($app && $app['req_perm'] === 'docs.access' && (int)$app['user_id'] === 0 && !$app['public'] && $app['secret_hash'] === hash('sha256', $c1['secret']) && $app['redirects'] === [$red],
    'Dokumente-App: vertraulich, Geheimnis nur als Hash, Recht docs.access, genau eine Weiterleitung');
t(oidc_first_party($app), 'Dokumente-App ist eigene Dienst-App (keine Zustimmungs-Seite)');
t(throws(fn() => oidc_docs_client('http://docs.site.test/ssoauth')), 'nur https');

// ---------- Anmeldung: nur mit docs.access, nie gesperrt/gebannt ----------
$ud = user_load($UD); $up = user_load($UP); $uoff = user_load($UOFF); $uban = user_load($UBAN); $umem = user_load($MEM);
t(oidc_user_allowed($app, $ud) && oidc_user_allowed($app, $umem) && !oidc_user_allowed($app, $up) && !oidc_user_allowed($app, null), 'Recht: nur docs.access (panel.access reicht nicht)');
t(!oidc_user_allowed($app, $uoff), 'gesperrtes Konto (active = 0): keine Anmeldung');
t(!oidc_user_allowed($app, $uban), 'gebanntes Konto: keine Anmeldung');
t(!oidc_user_allowed(oa_app_by_client($pel['client_id']), $ud), 'docs.access öffnet nicht das Gameserver-Panel');
set_setting('oidc_require_2fa', '1'); t(!oidc_user_allowed($app, ['totp_secret' => ''] + $ud), 'mit oidc_require_2fa=1: ohne Zwei-Faktor keine Anmeldung (wie beim Panel)'); set_setting('oidc_require_2fa', '0');

// SSO-Plugin cryptpad/sso 1.0.0: scope „openid profile“, PKCE S256 + nonce (use_pkce/use_nonce Standard true), Client-Geheimnis per HTTP Basic
$verifier = str_repeat('d', 64);
$chal = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$q = ['client_id' => $c1['client_id'], 'redirect_uri' => $red, 'response_type' => 'code', 'scope' => 'openid profile', 'state' => 'x1', 'nonce' => 'docs-n0nce', 'code_challenge' => $chal, 'code_challenge_method' => 'S256'];
$req = oa_check_request($q);
t($req[1] === [] && ($req[5]['s'] ?? null) === ['openid', 'profile'], 'authorize: OIDC mit openid + profile, keine API-Rechte');
foreach (['https://docs.site.test/ssoauth/', 'https://docs.site.test/ssoauth?x=1', 'https://docs.site.test/SSOAUTH', 'https://evil.test/ssoauth', 'https://docs-sandbox.site.test/ssoauth'] as $bad)
    t(throws(fn() => oa_check_request(['redirect_uri' => $bad] + $q)), 'authorize: Weiterleitung nur exakt – abgelehnt: ' . $bad);
$code = oa_issue_code($app, $UD, $req[1], $red, $req[4], $req[5]);
t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'code_verifier' => str_repeat('x', 64)], $c1['client_id'], $c1['secret'])), 'Token: falscher PKCE-Verifier abgelehnt');
$code = oa_issue_code($app, $UD, $req[1], $red, $req[4], $req[5]);
$tok = oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'code_verifier' => $verifier], $c1['client_id'], $c1['secret']);
[$h64, $p64] = explode('.', $tok['id_token'] ?? '..');
$hd = json_decode(b64ud($h64), true); $pl = json_decode(b64ud($p64), true);
t(($hd['alg'] ?? '') === 'RS256' && ($pl['iss'] ?? '') === 'https://site.test' && ($pl['aud'] ?? '') === $c1['client_id'] && ($pl['sub'] ?? '') === (string)$UD && ($pl['nonce'] ?? '') === 'docs-n0nce',
    'id_token: RS256 (sso.js id_token_alg), iss = Webseite, aud = Dokumente-App, sub = Konto-ID, nonce');
t(($pl['name'] ?? '') === 'Doku-Nutzerin' && !isset($pl['email']), 'id_token: Claim „name“ (sso.js username_claim) – ohne E-Mail, weil nicht angefragt');
$code = oa_issue_code($app, $UD, $req[1], $red, $req[4], $req[5]);
t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'code_verifier' => $verifier], $c1['client_id'], 'gns_' . str_repeat('0', 48))), 'Token: falsches Client-Geheimnis abgelehnt');
foreach ([[$UP, 'ohne docs.access'], [$UOFF, 'gesperrt'], [$UBAN, 'gebannt']] as [$uid, $why])
    t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => oa_issue_code($app, $uid, $req[1], $red, $req[4], $req[5]), 'redirect_uri' => $red, 'code_verifier' => $verifier], $c1['client_id'], $c1['secret'])),
        'Token: Konto ' . $why . ' bekommt keins');
$rot = oidc_docs_client($red, true);
t($rot['client_id'] === $c1['client_id'] && $rot['secret'] !== '' && $rot['secret'] !== $c1['secret'] && oa_app_by_client($c1['client_id'])['secret_hash'] === hash('sha256', $rot['secret']), '--rotate: neues Geheimnis, altes ungültig');

// ---------- Leiste + „Mein Bereich“ ----------
sitenav_service_urls(true);
t(sitenav_service_urls()['docs'] === 'https://docs.site.test/' && docs_url() === 'https://docs.site.test/', 'Adresse der Dokumente aus der OIDC-App: https://docs.site.test/');
$ud = user_load($UD); $up = user_load($UP);
$items = fn(array $u) => array_merge(...array_map(fn($g) => $g[3], array_values(sitenav_model($u)['groups'])));
$keys = fn(array $u) => array_column($items($u), 'href', 'key');
t(($keys($ud)['@docs'] ?? '') === 'https://docs.site.test/' && !isset($keys($up)['@docs']), 'Mehr ▾ → Apps: „📝 Dokumente“ nur mit docs.access');
t(!in_array('@docs', array_column(sitenav_model($ud)['main'], 'key'), true), 'kurze Leiste bleibt unverändert (Dokumente nur unter „Mehr“)');
t(isset(array_column(admin_member_links($ud), 2, 1)['Dokumente']) && !isset(array_column(admin_member_links($up), 2, 1)['Dokumente']), 'Mein Bereich: Dokumente nur mit Recht');

// ---------- Widget ----------
$wm = widgets_available()['docs'] ?? null;
t($wm && $wm['permission'] === 'docs.access' && $wm['login'] === true && $wm['size'] === 'm' && empty($wm['error']), 'Widget „📝 Dokumente“: Recht docs.access, nur angemeldet, Größe M');
t(!widget_allowed($wm), 'Widget: für Gäste unsichtbar');
t(docs_widget_html($up) === '' && docs_widget_html(null) === '', 'Widget: ohne docs.access kein Inhalt');
$w = docs_widget_html($ud);
t(str_contains($w, 'href="https://docs.site.test/pad/"') && str_contains($w, 'href="https://docs.site.test/kanban/"') && str_contains($w, 'href="https://docs.site.test/drive/"') && str_contains($w, 'Meine Dokumente'), 'Widget: Neu-Knöpfe + „Meine Dokumente“');
t(substr_count($w, 'target="_blank" rel="noopener noreferrer"') === substr_count($w, '<a '), 'Widget: alle Verweise im neuen Tab, ohne Referrer');
t(str_contains($w, 'Ende-zu-Ende-verschlüsselt') && str_contains($w, 'GhostNode kann sie nicht lesen'), 'Widget: Hinweis Ende-zu-Ende-Verschlüsselung');
t(!str_contains($w, '/sheet/') && !str_contains($w, '/presentation/'), 'Widget: ohne Office-Teil keine Tabellen/Präsentationen');
set_setting('docs_office', '1');
t(str_contains(docs_widget_html($ud), 'href="https://docs.site.test/sheet/"'), 'Widget: mit Office-Teil auch Tabellen');
t(!preg_match('/<script|onclick=|javascript:/i', $w) && !preg_match('/nsfw|18\+|🔞/i', $w), 'Widget: kein Skript, nichts 18+');
t(str_contains(docs_widget_html($ud, ''), 'ghostnode docs install') && !str_contains(docs_widget_html($ud, 'javascript:alert(1)//'), 'javascript:'), 'Widget: ohne Dienst Hinweis, fremde Adressen nie als Link');

// ---------- Admin-Karte ----------
$st = ['installed' => true, 'url' => 'https://docs.site.test', 'sandbox' => 'https://docs-sandbox.site.test', 'version' => '2026.10.2<script>', 'sso' => true, 'enforced' => true, 'office' => false,
    'quota_mb' => 500, 'upload_mb' => 50, 'admins' => 1, 'unit' => true, 'updated' => time()];
$admin = ['id' => 1, 'permissions' => ['system.manage', 'admin.access']];
$html = sv_docs_card($st, $admin);
t(str_contains($html, 'class="panel sv-docs sz-m"') && str_contains($html, 'docs.site.test') && str_contains($html, 'docs-sandbox.site.test') && str_contains($html, '2026.10.2&lt;script&gt;') && !str_contains($html, '<script'), 'Admin-Karte: Adressen, Version maskiert, Größe sz-m');
t(str_contains($html, '500 MB') && str_contains($html, '● läuft') && str_contains($html, 'nur GhostID') && str_contains($html, 'Pflicht'), 'Admin-Karte: Speicher, Dienst, Anmeldung, CryptPad-Passwort');
t(str_contains($html, 'Systemrolle') && str_contains($html, 'docs.access') && str_contains($html, 'href="https://docs.site.test/admin/"'), 'Admin-Karte: wer Zugang hat (Rollen) + Link zur CryptPad-Verwaltung');
t(substr_count($html, '<form') === 1 && str_contains($html, 'name="action" value="docs_supporter_save"') && !preg_match('/name="action" value="(?!docs_supporter_save)/', $html), 'Admin-Karte: genau ein Formular (Supporter-Speicher), sonst nur Anzeige (Rest über ghostnode docs …)');
t(sv_docs_card($st, ['id' => 2, 'permissions' => ['admin.access']]) === '' && sv_docs_card($st, null) === '' && sv_docs_card($st, ['preview' => 3] + $admin) === '', 'Admin-Karte: nur mit system.manage (nicht in „Ansicht als Rolle“)');
t(sv_docs_card(null, $admin) === '' && sv_docs_card(['installed' => false], $admin) === '', 'Admin-Karte: unsichtbar ohne CryptPad');
$bad = sv_docs_card(['installed' => true, 'url' => 'javascript:alert(1)', 'sandbox' => 'https://x', 'quota_mb' => '5<b>'], $admin);
$bad = preg_replace('#<svg class="gn-ui".*?</svg>#', '', $bad);   // Bedien-Zeichen verweisen auf das eigene Sprite (href)
t(!str_contains($bad, 'href=') && !str_contains($bad, '5<b>') && !str_contains($bad, '5&lt;b') && str_contains($bad, '>?<'), 'Admin-Karte: fremdes Schema nie als Link, ungültige Werte als „?“');
$tab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/docs_card.php'") && str_contains($tab, "sv_docs_card(\$s['docs'] ?? null, \$cu)") && str_contains($tab, "'ghostnode-docs' => 'GhostPad (CryptPad)'"), 'Server-Bereich: Karte + Dienst in der Liste');


// ---------- Supporter-Speicher: CryptPad-Schlüssel, Export ----------
$mkkey = function (string $user = 'name') { $raw = random_bytes(32); $k = base64_encode($raw); return [$k, '[' . $user . '@docs.site.test/' . strtr($k, '/', '-') . ']']; };
[$k1, $in1] = $mkkey();
t(docs_key_canonical($in1) === $k1 && strlen($k1) === 44 && docs_key_canonical('  ' . $in1 . "\n") === $k1, 'Schlüssel: gültige Form → kanonisch (44 Zeichen, „-“ wird „/“)');
t(docs_key_canonical('[x@DOCS.Site.Test/' . strtr($k1, '/', '-') . ']') === $k1, 'Schlüssel: Host ohne Rücksicht auf Groß/Klein');
$bads = ['', 'abc', $k1, '[name@docs.site.test/' . substr($k1, 0, 43) . ']', '[name@docs.site.test/' . substr(strtr($k1, '/', '-'), 0, 42) . '!=]',
    '[name@evil.test/' . strtr($k1, '/', '-') . ']', '[name@docs-sandbox.site.test/' . strtr($k1, '/', '-') . ']', '[name@docs.site.test.evil.test/' . strtr($k1, '/', '-') . ']',
    "[na\nme@docs.site.test/" . strtr($k1, '/', '-') . ']', '[]@docs.site.test/' . strtr($k1, '/', '-'), '[name@docs.site.test/' . strtr($k1, '/', '-') . '"]', '[name@docs.site.test/' . str_repeat('A', 43) . '=]' . "'; DROP",
    '[name@docs.site.test/' . str_repeat('A', 42) . 'B=]', '[a]b@docs.site.test/' . strtr($k1, '/', '-') . ']', str_repeat('[', 500)];
$allbad = true; foreach ($bads as $b) { if (!throws(fn() => docs_key_canonical($b))) { $allbad = false; echo "   nicht abgelehnt: " . substr($b, 0, 60) . "\n"; } }
t($allbad, 'Schlüssel: falsche Form, fremder Host, kurz/lang, Steuerzeichen, Anführungszeichen, kein 32-Byte-Schlüssel → abgelehnt (' . count($bads) . ' Fälle)');
t(throws(fn() => docs_key_canonical($in1, ''), '/nicht eingerichtet/'), 'Schlüssel: ohne eingerichtete Dokumente keine Annahme');
t(docs_key_valid($k1) && !docs_key_valid($k1 . 'x') && !docs_key_valid(str_repeat('A', 44)) && !docs_key_valid('[x@h/' . $k1 . ']'), 'Schlüssel: Prüfung des kanonischen Werts');

$sup = role_by_slug('supporter');
t($sup !== null, 'Rolle „Supporter“ (slug supporter) ist vorhanden (' . $engine . ')');
require_once __DIR__ . '/../../inc/modules/gsantrag.php';
// „Mehr Speicher“ gibt es nur mit genehmigtem Antrag (Art „speicher“) – nie über die Rolle „Supporter“ (Besitzerin 2026-12-12)
$grant = fn(int $uid) => gsa_insert($uid, 'speicher', 'genehmigt', '', '', 'antrag', time());
$ungrant = fn(int $uid) => $db->prepare("UPDATE gsa_requests SET status = 'zurueckgezogen', slot = NULL WHERE user_id = ? AND kind = 'speicher' AND status = 'genehmigt'")->execute([$uid]);
$addrole = fn(int $uid, int $rid) => $db->prepare('INSERT ' . (db_is_mysql() ? 'IGNORE ' : 'OR IGNORE ') . 'INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $rid]);
$delrole = fn(int $uid, int $rid) => $db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$uid, $rid]);
$exp = fn() => docs_supporters_export();
$expkeys = fn() => array_column($exp()['entries'], 'key');
$ud = user_load($UD);
t(docs_key_get($UD) === '' && !docs_more_storage($UD) && !in_array($k1, $expkeys(), true), 'vorher: kein Schlüssel, kein „Mehr Speicher“, nicht im Export');
t(throws(fn() => docs_key_set($up, $in1), '/Zugang/'), 'ohne docs.access kein Schlüssel');
t(docs_key_set($ud, $in1) === $k1 && docs_key_get($UD) === $k1, 'Schlüssel speichern (Mein Bereich)');
$lastAudit = (string)$db->query("SELECT action FROM audit_log WHERE action LIKE 'Dokumente: CryptPad-Schlüssel%' ORDER BY id DESC LIMIT 1")->fetchColumn();
t($lastAudit === 'Dokumente: CryptPad-Schlüssel gespeichert', 'Schlüssel speichern: Audit-Eintrag');
t(!in_array($k1, $expkeys(), true), 'Export: Konto mit Schlüssel, aber ohne genehmigten Antrag → nicht enthalten');
$addrole($UD, (int)$sup['id']);
t(!docs_more_storage($UD) && !in_array($k1, $expkeys(), true) && docs_storage_for($UD)[2] === false, 'Rolle „Supporter“ (Ko-fi/Nexus) gibt KEINEN Speicher – nur ein Dank-Abzeichen');
$delrole($UD, (int)$sup['id']);
// Eindeutigkeit
$ud2 = user_load($UD); $umem = user_load($MEM);
t(throws(fn() => docs_key_set($umem, $in1), '/anderen Konto/'), 'Eindeutigkeit: derselbe Schlüssel für ein zweites Konto wird abgelehnt');
t(docs_key_set($ud, $in1) === $k1, 'Eindeutigkeit: dasselbe Konto darf denselben Schlüssel erneut speichern');
[$k2, $in2] = $mkkey('zwei');
t(docs_key_set($umem, $in2) === $k2 && docs_key_owner($k2) === $MEM && docs_key_owner($k2, $MEM) === null, 'zweites Konto mit eigenem Schlüssel; Besitzer-Suche');
// Groß-/Kleinschreibung: Schlüssel, der sich nur in der Schreibweise unterscheidet, ist ein anderer
$k2case = preg_replace_callback('/[A-Za-z]/', fn($m) => ctype_upper($m[0]) ? strtolower($m[0]) : strtoupper($m[0]), $k2, 1);
t($k2case !== $k2 && docs_key_owner($k2case) === null, 'Besitzer-Suche beachtet Groß/Klein (' . $engine . ')');

// Export: nur Supporter mit Schlüssel (+ Zugang, aktiv, nicht gebannt)
t($grant($UD) && docs_more_storage($UD), 'Konto bekommt „Mehr Speicher“ (genehmigter Antrag)');
$e = $exp();
t($e['ok'] === true && $e['v'] === 1 && $e['limit_mb'] === 5000 && in_array($k1, array_column($e['entries'], 'key'), true) && !in_array($k2, array_column($e['entries'], 'key'), true), 'Export: genehmigt mit Schlüssel enthalten, Mitglied ohne Genehmigung nicht');
$row = array_values(array_filter($e['entries'], fn($x) => $x['key'] === $k1))[0] ?? [];
t($row === ['key' => $k1, 'limit_mb' => 5000, 'plan' => 'supporter', 'note' => 'GhostNode-Supporter'], 'Export: Eintrag {key, limit_mb, plan, note} wie von CryptPad (SET_QUOTA) verlangt');
t($e['supporters'] >= 1 && $e['with_key'] === count($e['entries']) && $e['with_key'] <= $e['supporters'], 'Export: Zahlen genehmigt / mit Schlüssel');
// genehmigt ohne Schlüssel
$grant($UP);
$e2 = $exp();
t($e2['supporters'] === $e['supporters'] + 1 && $e2['with_key'] === $e['with_key'], 'Export: genehmigt ohne Schlüssel zählt, steht aber nicht in der Liste');
$ungrant($UP);
// Wert ändern
t(docs_supporter_mb() === 5000 && docs_fmt_mb(5000) === '5 GB' && docs_fmt_mb(1000) === '1 GB' && docs_fmt_mb(1500) === '1,5 GB' && docs_fmt_mb(500) === '500 MB', 'Supporter-Speicher: Standard 5000 MB, Anzeige in GB');
t(docs_supporter_save('8000', $ud) === 8000 && $exp()['limit_mb'] === 8000 && array_column($exp()['entries'], 'limit_mb') === array_fill(0, count($exp()['entries']), 8000), 'Supporter-Speicher ändern → Export folgt');
foreach (['0', '-5', '1e3', 'abc', '', '1000001', '5 0', '05'] as $badmb) t(throws(fn() => docs_supporter_save($badmb)), 'Supporter-Speicher: ungültig abgelehnt: „' . $badmb . '“');
set_setting(DOCS_SUPPORTER_SETTING, '99999999'); t(docs_supporter_mb() === 5000, 'Supporter-Speicher: kaputte Einstellung → Standard'); docs_supporter_save('5000');
// Anzeige in „Mein Bereich“
set_setting('docs_quota_mb', '1000');
t(docs_storage_for($UD) === [5000, '5 GB (genehmigt)', true] && docs_storage_for($MEM)[1] === '1 GB' && docs_storage_for($MEM)[2] === false, 'Anzeige: „5 GB (genehmigt)“ bzw. „1 GB“');
// gesperrt/gebannt/Zugang weg
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UD]); t(!in_array($k1, $expkeys(), true), 'Export: gesperrtes Konto fällt heraus'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UD]);
t(in_array($k1, $expkeys(), true), 'Export: wieder aktiv → wieder drin');
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$UD, time(), time()]);
$bid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$bid, (string)$UD, time()]);
t(!in_array($k1, $expkeys(), true), 'Export: gebanntes Konto fällt heraus');
$db->prepare('DELETE FROM ban_links WHERE ban_id = ?')->execute([$bid]); $db->prepare('DELETE FROM bans WHERE id = ?')->execute([$bid]);
t(in_array($k1, $expkeys(), true), 'Export: Bann aufgehoben → wieder drin');
// Genehmigung zurückgezogen → fällt heraus
$ungrant($UD);
t(!docs_more_storage($UD) && !in_array($k1, $expkeys(), true), 'Genehmigung zurückgezogen → nicht mehr im Export, Anzeige zurück auf Standard');
// die Rolle „Supporter“ als einzige Rolle (users.role_id) gibt ebenfalls nichts
$db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([(int)$sup['id'], $UD]);
t(!docs_more_storage($UD) && !in_array($k1, $expkeys(), true), 'Rolle „Supporter“ nur in users.role_id: weiterhin kein Speicher');
$db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([(int)$ud['role_id'], $UD]);
// Duplikate (Altlast): nur das älteste Konto
$grant($UD); $grant($MEM);
$db->prepare("UPDATE user_kv SET value = ? WHERE user_id = ? AND pkey = ?")->execute([$k1, $MEM, DOCS_KEY_PREF]);
$e3 = $exp();
t(count(array_keys(array_column($e3['entries'], 'key'), $k1, true)) === 1 && $e3['duplicates'] === 1, 'Export: derselbe Schlüssel bei zwei Konten (Altlast) → nur einmal, gezählt');
$db->prepare("UPDATE user_kv SET value = ? WHERE user_id = ? AND pkey = ?")->execute([$k2, $MEM, DOCS_KEY_PREF]);
$db->prepare("UPDATE user_kv SET value = 'kaputt\"; x' WHERE user_id = ? AND pkey = ?")->execute([$UD, DOCS_KEY_PREF]);
t(docs_key_get($UD) === '' && !in_array('kaputt"; x', $expkeys(), true), 'Export: beschädigter Schlüssel in der Datenbank wird nie ausgegeben');
docs_key_set(user_load($UD), $in1);
// Löschen
docs_key_clear($ud);
t(docs_key_get($UD) === '' && !in_array($k1, $expkeys(), true) && (string)$db->query("SELECT action FROM audit_log WHERE action LIKE 'Dokumente: CryptPad-Schlüssel%' ORDER BY id DESC LIMIT 1")->fetchColumn() === 'Dokumente: CryptPad-Schlüssel gelöscht', 'Schlüssel löschen: weg aus dem Export, Audit-Eintrag');
$ungrant($UD); $ungrant($MEM);
// Admin-Aktion
$su = ['id' => 1, 'permissions' => ['system.manage', 'admin.access']];
t(isset(DOCS_ADMIN_ACTIONS['docs_supporter_save']) && DOCS_ADMIN_ACTIONS['docs_supporter_save'] === 'system.manage', 'Admin-Aktion braucht system.manage');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, 'DOCS_ADMIN_ACTIONS[$act]') && str_contains($adm, 'admin_docs_post($act, $_POST)') && str_contains($adm, '+ DOCS_ADMIN_ACTIONS +'), 'admin.php: Aktion angeschlossen (mit Rechteprüfung über die Aktionsliste)');
$html2 = sv_docs_card($st, $admin);
t(str_contains($html2, 'Genehmigt mit Schlüssel') && str_contains($html2, 'name="docs_supporter_mb"') && str_contains($html2, 'value="5000"') && str_contains($html2, 'ohne Schlüssel'), 'Admin-Karte: genehmigt mit/ohne Schlüssel + Einstellung (5000 MB)');
// Mein Bereich + Werkzeug
$me = (string)file_get_contents(__DIR__ . '/../../me.php');
t(str_contains($me, "case 'docs_key_save'") && str_contains($me, "docs_key_set(\$me") && str_contains($me, "\$tab === 'docs'") && str_contains($me, 'docs_user_allowed($me)'), 'Mein Bereich: Reiter „Dokumente“ nur mit Zugang, Schlüssel speichern/löschen');
$qt = (string)file_get_contents(__DIR__ . '/../docs-quota.php');
t(str_contains($qt, "PHP_SAPI !== 'cli'") && str_contains($qt, 'docs_supporters_export'), 'tools/docs-quota.php: nur Kommandozeile');
$o = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../docs-quota.php') . ' 2>&1', $o, $rc);
t($rc === 2 && str_contains(implode("\n", $o), 'Aufruf'), 'tools/docs-quota.php: ohne Befehl → Aufruf-Hinweis, Exit 2');

// ---------- Werkzeug fürs Root-Script ----------
$tool = (string)file_get_contents(__DIR__ . '/../docs-oidc.php');
t(str_contains($tool, "PHP_SAPI !== 'cli'") && str_contains($tool, "'/ssoauth'") && !preg_match('/echo[^;]*secret_hash/', $tool), 'tools/docs-oidc.php: nur Kommandozeile, Weiterleitung /ssoauth, kein Hash in der Ausgabe');
$php = PHP_BINARY;
$out = []; exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/../docs-oidc.php') . ' ensure --url=http://docs.x.test 2>&1', $out, $rc);
t($rc === 1 && str_contains(implode("\n", $out), '--url'), 'tools/docs-oidc.php: http-Adresse abgelehnt');

// ---------- Umzug (ghostnode docs umziehen): neue Adresse, frühere wird weiter angenommen ----------
$move = 'https://cdocs.site.test';
$r = oidc_docs_client($move . '/ssoauth', false, $move . '/');
set_setting('docs_alt_host', 'docs.site.test'); sitenav_service_urls(true);
t($r['created'] === false && $r['secret'] === '' && docs_url() === $move . '/', 'Umzug: gleiche App (kein neues Geheimnis), Dienst-Adresse folgt – auch die Startseite der App (' . $engine . ')');
t(docs_alt_host() === 'docs.site.test', 'frühere Adresse gemerkt');
[$k9, $in9] = $mkkey();   // Schlüssel in der alten Schreibweise [name@docs.site.test/…]
t(docs_key_canonical($in9) === $k9 && docs_key_canonical(str_replace('@docs.', '@cdocs.', $in9)) === $k9, 'Schlüssel: alter und neuer Name angenommen');
t(throws(fn() => docs_key_canonical(str_replace('@docs.site.test', '@evil.test', $in9))) && throws(fn() => docs_key_canonical(str_replace('@docs.', '@docs-sandbox.', $in9))), 'Schlüssel: fremde Adressen weiter abgelehnt');
set_setting('docs_alt_host', 'docs.site.test/"><script>'); t(docs_alt_host() === '', 'kaputter Wert der früheren Adresse wird verworfen');
set_setting('docs_alt_host', '');
t(throws(fn() => docs_key_canonical($in9)), 'ohne frühere Adresse: alter Name abgelehnt');
$tool = (string)file_get_contents(__DIR__ . '/../docs-oidc.php');
t(str_contains($tool, "'alt-host'") && str_contains($tool, "set_setting('docs_alt_host'") && str_contains($tool, "\$url . '/')"), 'tools/docs-oidc.php: --alt-host und Startseite der App');

// ---------- GhostDocs (Collabora): nur wenn Office an ist UND die Person GhostCloud nutzen darf ----------
$UC = user_load(auth_create('gdc' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['cloud.access']), 'Cloud'));
$UN = user_load(auth_create('gdn' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'ohne Cloud'));
set_setting('ghostdocs_url', ''); $nc = oidc_nextcloud_client('https://cloud.site.test/apps/user_oidc/code'); sitenav_service_urls(true);
t(ghostdocs_url() === '' && !ghostdocs_allowed($UC) && !isset($keys($UC)['@gdocs']), 'Office aus: kein GhostDocs');
set_setting('ghostdocs_url', 'https://office.site.test/'); sitenav_service_urls(true);
t(ghostdocs_allowed($UC) && isset($keys($UC)['@gdocs']) && !ghostdocs_allowed($UN) && !isset($keys($UN)['@gdocs']) && !ghostdocs_allowed(null), 'Office an: GhostDocs nur mit Recht cloud.access');
// Einstieg: ohne Umzug direkt die GhostCloud-Dateien, nach dem Umzug docs.<domain> (leitet dorthin weiter)
set_setting('docs_alt_host', ''); sitenav_service_urls(true); t(ghostdocs_url() === 'https://cloud.site.test/apps/files/', 'Einstieg ohne Umzug: GhostCloud direkt');
set_setting('docs_alt_host', 'cdocs.site.test'); sitenav_service_urls(true); t(ghostdocs_url() === 'https://cloud.site.test/apps/files/', 'nach dem Rückweg (frühere Adresse cdocs.): GhostCloud direkt');
set_setting('docs_alt_host', 'docs.site.test'); sitenav_service_urls(true); t(ghostdocs_url() === 'https://docs.site.test/', 'nach dem Umzug: Einstieg docs.<domain>');
$wg = docs_widget_html(user_load(auth_create('gdb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access', 'cloud.access']), 'beides')), $move . '/');
t(str_contains($wg, 'href="https://docs.site.test/"') && str_contains($wg, 'verarbeitet der Server diese Dokumente lesbar') && !str_contains(docs_widget_html($UN, $move . '/'), 'GhostDocs'), 'Widget: GhostDocs mit klarem Unterschied, nur für Berechtigte');
set_setting('ghostdocs_url', 'javascript:alert(1)'); sitenav_service_urls(true); t(ghostdocs_url() === '', 'ungültige Adresse wird nie verlinkt');
set_setting('ghostdocs_url', 'https://office.site.test/'); oidc_nextcloud_client_remove(); sitenav_service_urls(true); t(ghostdocs_url() === '', 'ohne GhostCloud kein GhostDocs');
set_setting('ghostdocs_url', ''); set_setting('docs_alt_host', '');
$nt = (string)file_get_contents(__DIR__ . '/../nextcloud-oidc.php');
t(str_contains($nt, "\$cmd === 'office'") && str_contains($nt, "set_setting('ghostdocs_url'"), 'tools/nextcloud-oidc.php office');
$c1 = oidc_docs_client('https://docs.site.test/ssoauth', false, 'https://docs.site.test/') + $c1; sitenav_service_urls(true);

// ---------- Entfernen: nur die Dokumente-App ----------
t(oidc_docs_client_remove() === true && oa_app_by_client($c1['client_id']) === null && setting('docs_oidc_client', '') === '' && oa_app_by_client($pel['client_id']) !== null, 'remove: Dokumente-App weg, Panel-App bleibt');
sitenav_service_urls(true);
t(docs_url() === '' && !isset($keys($ud)['@docs']), 'nach remove: keine Verweise mehr');

$tsv = (string)file_get_contents(__DIR__ . '/../../assets/i18n/site.tsv');
t(str_contains($tsv, "Meine Dokumente\t") && str_contains($tsv, "Dokumente öffnen ↗\t"), 'Übersetzungen in site.tsv');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
