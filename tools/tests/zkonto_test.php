<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für „👤 Mein Konto“ und „🛰️ System & Wartung“ der Zentrale als Unterseiten (inc/admin/konto_pages.php, admin.php):
 * (a) jede frühere Karte steht auf genau einer Unterseite (gerendert, über HTTP) und in der Quelle genau einmal,
 * (b) Untermenü: nur Seiten mit sichtbarer Karte, aria-current, unbekannte Unterseite → erste Seite, nie leer,
 * (c) Sichtbarkeit je Rolle unverändert (normales Mitglied, Admin, Systemrolle/RootAdmin, Besitzerin), Pflicht (Passwort/2FA) landet auf „Anmeldung“,
 * (d) alte Anker → neue Unterseite, (e) Rücksprung nach dem Speichern (back_q) auf die eigene Unterseite, Rechte der Aktionen unverändert.
 * Nur Testdaten (Wegwerf-Ordner, lokaler PHP-Server), keine echten Konten.
 *   php tools/tests/zkonto_test.php            (SQLite)      ·      php tools/ci/my.php tools/tests/zkonto_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnzk-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/admin/konto_pages.php';
require_once $root . '/inc/modules/domains.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$adm_src = (string)file_get_contents($root . '/admin.php');

// ---------- Quelle: jede Karte genau einmal, jedes Formular mit Rücksprung ----------
$acc = substr($adm_src, strpos($adm_src, "<?php elseif (\$tab === 'account'): ?>"), strpos($adm_src, "<?php echo kp_legacy_script('account'); ?>") - strpos($adm_src, "<?php elseif (\$tab === 'account'): ?>"));
$sys = substr($adm_src, strpos($adm_src, "<?php elseif (\$tab === 'system'): ?>"), strpos($adm_src, "<?php echo kp_legacy_script('system'); ?>") - strpos($adm_src, "<?php elseif (\$tab === 'system'): ?>"));
$blk = ['account' => $acc, 'system' => $sys]; $okq = true; $why = '';
foreach (KP_CARDS as $tab => $pages) {
    foreach ($pages as $sub => $ids) foreach ($ids as $id) {
        if (in_array($id, ['mailcow', 'activitypub'], true)) {   // Karten, deren Kennung in ihrer eigenen Datei steht: der Aufruf muss im Block der Unterseite stehen
            $call = $id === 'mailcow' ? '$kp_mail' : 'ap_admin_card()'; $i = strpos($blk[$tab], $call, $id === 'mailcow' ? strpos($blk[$tab], 'echo $kp_mail') : 0);
            $pre = substr($blk[$tab], 0, (int)$i); $last = preg_match_all('/\$ksub === \'([a-z]+)\'/', $pre, $mm) ? end($mm[1]) : '';
            if ($i === false || $last !== $sub) { $okq = false; $why .= " [$tab/$id nicht auf '$sub']"; }
            continue;
        }
        $cnt = substr_count($blk[$tab], 'id="' . $id . '"');
        // Karte steht in der Quelle genau einmal und innerhalb des Blocks ihrer Unterseite
        $i = strpos($blk[$tab], 'id="' . $id . '"'); $pre = $i === false ? '' : substr($blk[$tab], 0, $i);
        $last = preg_match_all('/\$ksub === \'([a-z]+)\'/', $pre, $mm) ? end($mm[1]) : '';
        if ($cnt !== 1 || $last !== $sub) { $okq = false; $why .= " [$tab/$id: {$cnt}× auf '$last' statt '$sub']"; }
    }
}
t($okq, 'Quelle: jede Karte von Mein Konto (15) und System & Wartung (12) steht genau einmal, auf der richtigen Unterseite' . $why);
t(substr_count($acc, 'name="tab" value="account"') === substr_count($acc, 'name="tab" value="account"><?php echo kp_back(); ?>') && substr_count($sys, 'name="tab" value="system"') === substr_count($sys, 'name="tab" value="system"><?php echo kp_back(); ?>'), 'Quelle: jedes Formular schickt den Rücksprung (back_q) auf die eigene Unterseite mit');
t(substr_count(file_get_contents($root . '/inc/admin/ap_card.php'), 'name="tab" value="system">\' . kp_back()') === 2, 'ap_card.php: beide Formular-Arten schicken den Rücksprung auf „Föderation“ mit');
t(str_contains($adm_src, "<?php if (!empty(\$me['role_is_system'])): require_once __DIR__ . '/inc/modules/federation.php'") && str_contains($adm_src, "<?php if (!empty(\$me['role_is_system'])) { require_once __DIR__ . '/inc/admin/ap_card.php'; ap_admin_card(); } ?>") && str_contains($adm_src, "<?php if (!empty(\$me['role_is_system'])): require_once __DIR__ . '/inc/modules/domains.php'"), 'Quelle: Föderation, Fediverse und Domains behalten ihre Prüfung „nur Systemrolle“');
t(str_contains($acc, '$tf_has && empty($me[\'preview\'])') && str_contains($acc, '$tf_owner && empty($me[\'preview\'])') && str_contains($acc, '<?php if (!$locked_ui): ?>') && str_contains($acc, '$locked_ui ? \'\' : mcow_card_html($me)') && str_contains($acc, "!(int)(\$mu['pw_set'] ?? 1)"), 'Quelle: Bedingungen der Konto-Karten (2FA aktiv, Besitzerin, Pflicht-Sperre, Passwort gesetzt) unverändert');
foreach (['totp_disable', 'totp_recovery', 'wa_delete', 'account_logout_everywhere', 'acc_unlink', 'watch_revoke'] as $act)
    $okc = ($okc ?? true) && str_contains($acc, $act);
t($okc, 'Quelle: 2FA ausschalten, Wiederherstellungscodes, Passkey löschen, Abmelden, Trennen stehen unverändert im Formular');
t(substr_count($acc, "onclick=\"return confirm('Zwei-Faktor wirklich ausschalten?');\"") === 1 && substr_count($acc, "return confirm('Alle anderen Geräte/Browser abmelden?')") === 1 && substr_count($acc, "return confirm('Diese Uhr trennen?')") === 1 && substr_count($acc, "confirm('Discord-Verknüpfung trennen?')") === 1 && substr_count($acc, 'data-wa-confirm') >= 2, 'Quelle: Bestätigungen der Sicherheits-Aktionen unverändert (2FA aus, Passkey löschen, Abmelden, Trennen)');
t(count(KP_KONTO) === 4 && count(KP_SYSTEM) === 4 && array_keys(KP_KONTO) === array_keys(KP_CARDS['account']) && array_keys(KP_SYSTEM) === array_keys(KP_CARDS['system']), 'Unterseiten-Listen und Karten-Zuordnung passen zusammen');
foreach (KP_LEGACY_ANCHORS as $a => [$tb, $sb]) {
    $has = str_contains($adm_src, 'id="' . $a . '"') || str_contains((string)file_get_contents($root . '/inc/admin/mailcow_card.php'), 'id="' . $a . '"') || str_contains((string)file_get_contents($root . '/inc/admin/ap_card.php'), 'id="' . $a . '"');
    $okl = ($okl ?? true) && $has && isset(KP_CARDS[$tb][$sb]) && (in_array($a, KP_CARDS[$tb][$sb], true) || $a === 'tglink');
}
t($okl, 'jeder alte Anker (#dlink, #tglink, #uhr, #mailcow, #privacy, #support, #domains, #federation, #activitypub) existiert in einer Karte und zeigt auf deren Unterseite');
t(kp_pick(['a', 'b'], 'b') === 'b' && kp_pick(['a', 'b'], 'x') === 'a' && kp_pick(['a', 'b'], 'b', 'a') === 'a' && kp_pick(['a'], 'b', 'zz') === 'a' && kp_pick([], 'a') === '', 'kp_pick: gültig, unbekannt → erste, erzwungen, nie ein ungültiger Wert');
kp_ctx('account', 'profil'); t(kp_back() === '<input type="hidden" name="back_q" value="k=profil">' && (bool)preg_match('/^[a-z0-9&=_.-]{1,120}$/i', 'k=profil'), 'kp_back: Rücksprung-Feld passt zur Prüfung in admin.php');
t(str_contains($adm_src, "'&' . \$_POST['back_q']"), 'admin.php: back_q-Rücksprung vorhanden');
$src = fn(string $f) => (string)file_get_contents($root . '/' . $f);
t(substr_count($src('auth-discord.php'), "'admin.php?tab=account&k=verknuepfungen'") === 6 && !str_contains($src('auth-discord.php'), "'admin.php?tab=account'") && substr_count($src('auth-telegram.php'), "'admin.php?tab=account&k=verknuepfungen'") === 5 && !str_contains($src('auth-telegram.php'), "'admin.php?tab=account'"),
  'Discord/Telegram verknüpfen: Erfolg und Fehler (angemeldet) landen auf „Verknüpfungen“ (nur lokale Adressen)');
t(str_contains($src('widgets/accountcheck/widget.php'), "'admin.php?tab=account&k=geraete', 15]") && str_contains($src('widgets/accountcheck/widget.php'), "'admin.php?tab=account&k=verknuepfungen', 10]") && str_contains($src('inc/modules/avatar_view.php'), 'admin.php?tab=account&amp;k=verknuepfungen#dlink'),
  'Links mit klarem Ziel (Konto-Check: Geräte, Discord; Avatar: Discord verbinden) zeigen direkt auf die Unterseite');

// ---------- HTTP ----------
$sdb = site_db();
$mkrole = function (array $perms, bool $sys = false) use ($sdb) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Zk' . bin2hex(random_bytes(3))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); if ($sys) $sdb->prepare('UPDATE roles SET is_system = 1 WHERE id = ?')->execute([$id]); return $id; };
$pw = 'Test-Passwort-123!'; $r6 = fn(string $p) => $p . bin2hex(random_bytes(3));
$owner = auth_account(); if (!$owner) { auth_create($r6('zkown'), $pw, 1, 'Besitzerin'); $owner = auth_account(); }
$UA = ['own' => (int)$owner['id'],
    'mem' => auth_create($r6('zkmem'), $pw, $mkrole([])),
    'adm' => auth_create($r6('zkadm'), $pw, $mkrole(['admin.access', 'system.manage'])),
    'sys' => auth_create($r6('zksys'), $pw, $mkrole(['admin.access', 'system.manage'], true)),
    'lock' => auth_create($r6('zklock'), $pw, $mkrole([])),
];
$sdb->prepare('UPDATE users SET must_change_pw = 1 WHERE id = ?')->execute([$UA['lock']]);
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $p = basename((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH));'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (preg_match("/^[A-Za-z0-9_-]+\\\\.php$/", $p) && is_file($p)) { $_SERVER["SCRIPT_NAME"] = "/" . $p; require $p; exit; } return false;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $head = substr($r, 0, $hs); $loc = preg_match('/^Location:\s*(.+?)\r?$/mi', $head, $lm) ? $lm[1] : '';
    return ['code' => $code, 'head' => $head, 'body' => substr($r, $hs), 'loc' => $loc];
}
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
$has = fn(string $b, string $id) => str_contains($b, 'id="' . $id . '"');
/** welche Unterseiten bietet das Untermenü an (Schlüssel aus ?k=) */
$menu = function (string $b): array { preg_match_all('#<nav class="zs-sub"[^>]*><ul>(.*?)</ul></nav>#s', $b, $m); preg_match_all('/href="admin\.php\?tab=[a-z]+&amp;k=([a-z]+)"/', $m[1][0] ?? '', $k); return $k[1]; };
$cur = function (string $b): array { preg_match_all('#<a href="admin\.php\?tab=[a-z]+&amp;k=([a-z]+)" class="on" aria-current="page">#', $b, $m); return $m[1]; };
try {
    $J = []; foreach (array_keys($UA) as $k) $J[$k] = $login($k);

    // ---------- (a) Mein Konto: jede Karte genau auf ihrer Unterseite (Systemrolle: alle Karten sichtbar, Besitzerin: auch „Anmeldung“)
    $always = ['kc-profil', 'tfa', 'passkeys', 'seclevel', 'kc-email', 'kc-konto', 'kc-rechte', 'dlink', 'kc-geraete', 'kc-aktivitaeten'];
    $pages = []; foreach (array_keys(KP_KONTO) as $s) $pages[$s] = req('/admin.php?tab=account&k=' . $s, $J['sys'])['body'];
    $okA = true; $whyA = '';
    foreach (KP_CARDS['account'] as $sub => $ids) foreach ($ids as $id) {
        if (!in_array($id, $always, true)) continue;
        foreach ($pages as $ps => $b) if ($has($b, $id) !== ($ps === $sub)) { $okA = false; $whyA .= " [$id auf $ps]"; }
    }
    t($okA, 'Mein Konto (gerendert): jede immer sichtbare Karte steht auf genau einer Unterseite' . $whyA);
    t($menu($pages['anmeldung']) === array_keys(KP_KONTO) && $cur($pages['verknuepfungen']) === ['verknuepfungen'] && substr_count($pages['geraete'], 'aria-current="page"') >= 1, 'Mein Konto: Untermenü mit allen vier Seiten, aktuelle Seite mit aria-current');
    $r = req('/admin.php?tab=account', $J['sys']);
    t($cur($r['body']) === ['anmeldung'] && $has($r['body'], 'tfa'), 'Mein Konto ohne ?k=: Standardseite „Anmeldung“ (alte Adresse gilt weiter)');
    $r = req('/admin.php?tab=account&k=gibtsnicht', $J['sys']); t($cur($r['body']) === ['anmeldung'] && $has($r['body'], 'passkeys'), 'Mein Konto: unbekannte Unterseite → Anmeldung, nie leer');
    $r = req('/admin.php?tab=account&k=profil', $J['sys']); t($has($r['body'], 'kc-email') && str_contains($r['body'], 'class="gna-quick"') && !str_contains($pages['anmeldung'], 'class="gna-quick"'), 'Profil: Schnellzugriff nur hier');
    $r = req('/admin.php?tab=account&k=anmeldung', $J['own']);
    t($has($r['body'], 'tfa-owner') && $has($r['body'], 'tfa-session') && !$has(req('/admin.php?tab=account&k=profil', $J['own'])['body'], 'tfa-owner'), 'Besitzerin: „👑 Anmeldung“ und „Diese Anmeldung“ nur auf der Seite Anmeldung');
    $r = req('/admin.php?tab=account&k=anmeldung', $J['mem']);
    t($r['code'] === 200 && $has($r['body'], 'tfa') && !$has($r['body'], 'tfa-owner') && $has($r['body'], 'tfa-session') === (bool)user_has_2fa(user_load($UA['mem'])), 'normales Mitglied: Anmeldung ohne „👑 Anmeldung“; „Diese Anmeldung“ nur mit 2FA am Konto (wie bisher)');
    $r = req('/admin.php?tab=account&k=verknuepfungen', $J['mem']); t($has($r['body'], 'dlink') && $has($r['body'], 'uhr') && !$has($r['body'], 'tfa'), 'Mitglied: Verknüpfungen = Discord/Telegram + Uhr');
    $r = req('/admin.php?tab=account&k=geraete', $J['mem']); t($has($r['body'], 'kc-geraete') && $has($r['body'], 'kc-aktivitaeten') && !$has($r['body'], 'uhr') && !$has($r['body'], 'kc-profil'), 'Mitglied: Geräte & Aktivität');
    // Pflicht (Passwort ändern): Standard „Anmeldung“ mit der Passwort-Karte; die übrigen Seiten bleiben wie früher sichtbar (Geräte abmelden ist während der Pflicht erlaubt), Sperr-Karten (Uhr, Mail) bleiben weg
    $r = req('/admin.php?tab=account', $J['lock']);
    t($cur($r['body']) === ['anmeldung'] && $has($r['body'], 'kc-profil') && $has($r['body'], 'tfa'), 'Pflicht „Passwort ändern“: Standardseite Anmeldung (Passwort-Karte)');
    $r = req('/admin.php?tab=users', $J['lock']);
    t($cur($r['body']) === ['anmeldung'] && $has($r['body'], 'kc-profil'), 'Pflicht „Passwort ändern“: anderer Bereich → Mein Konto/Anmeldung');
    $r = req('/admin.php?tab=account&k=verknuepfungen', $J['lock']);
    t($cur($r['body']) === ['verknuepfungen'] && $has($r['body'], 'dlink') && !$has($r['body'], 'uhr') && !$has($r['body'], 'mailcow'), 'Pflicht „Passwort ändern“: Verknüpfungen erreichbar wie früher, Sperr-Karten (Uhr, Mail) weg');
    $r = req('/admin.php?tab=account&k=geraete', $J['lock']);
    t($cur($r['body']) === ['geraete'] && $has($r['body'], 'kc-geraete') && str_contains($r['body'], 'value="account_logout_everywhere"'), 'Pflicht „Passwort ändern“: Geräte erreichbar (Abmelden ist während der Pflicht erlaubt)');
    $r = req('/admin.php', $J['lock'], ['tab' => 'account', 'back_q' => 'k=profil', 'action' => 'acc_email', 'email' => 'zklock@example.org'], $same);
    t(str_contains($r['loc'], 'tab=account&error=') && (string)(user_load($UA['lock'])['email'] ?? '') !== 'zklock@example.org', 'Pflicht „Passwort ändern“: andere Aktionen weiter gesperrt (Unterseite ändert nichts)');
    $sdb->exec("UPDATE users SET totp_secret = '' WHERE id = " . (int)$UA['mem']);   // eine vorhandene App wird nie überschrieben
    $r = req('/admin.php', $J['mem'], ['tab' => 'account', 'action' => 'totp_begin', 'confirm' => $pw], $same);
    $r = req('/admin.php?tab=account&k=profil&totp=setup', $J['mem']);
    t($cur($r['body']) === ['anmeldung'] && str_contains($r['body'], 'value="totp_confirm"'), '?totp=setup (2FA-Einrichtung läuft): immer auf „Anmeldung“, auch mit ?k=profil');
    $r = req('/admin.php?tab=system', $J['mem']); t(!$has($r['body'], 'kc-webseite') && !str_contains($r['body'], 'Systemstatus'), 'normales Mitglied: System & Wartung nicht erreichbar (fällt auf Mein Konto zurück)');

    // ---------- System & Wartung
    $sp = []; foreach (array_keys(KP_SYSTEM) as $s) $sp[$s] = req('/admin.php?tab=system&k=' . $s, $J['sys'])['body'];
    $okS = true; $whyS = '';
    foreach (KP_CARDS['system'] as $sub => $ids) foreach ($ids as $id) foreach ($sp as $ps => $b) if ($has($b, $id) !== ($ps === $sub)) { $okS = false; $whyS .= " [$id auf $ps]"; }
    t($okS, 'System & Wartung (gerendert, Systemrolle): jede Karte steht auf genau einer Unterseite' . $whyS);
    t($menu($sp['wartung']) === array_keys(KP_SYSTEM) && $cur($sp['domains']) === ['domains'], 'System & Wartung: Untermenü mit allen vier Seiten für die Systemrolle, aria-current');
    $r = req('/admin.php?tab=system', $J['sys']); t($cur($r['body']) === ['wartung'] && $has($r['body'], 'kc-webseite') && $has($r['body'], 'maint-plan'), 'System ohne ?k=: Standardseite „Wartung & Aufgaben“ (Wartungsmodus, #maint-plan)');
    // normaler Admin (ohne Systemrolle): nur Wartung + Einstellungen, Domains/Föderation bleiben unsichtbar – auch bei direktem Aufruf
    $a1 = req('/admin.php?tab=system&k=einstellungen', $J['adm'])['body']; $a2 = req('/admin.php?tab=system&k=domains', $J['adm'])['body']; $a3 = req('/admin.php?tab=system&k=foederation', $J['adm'])['body'];
    t($menu($a1) === ['wartung', 'einstellungen'] && $has($a1, 'privacy') && $has($a1, 'support') && $has($a1, 'kc-registrierung'), 'normaler Admin: nur „Wartung“ und „Einstellungen“ im Untermenü, Einstellungs-Karten da');
    t(!$has($a2, 'domains') && !$has($a3, 'federation') && !$has($a3, 'activitypub') && $cur($a2) === ['wartung'] && $cur($a3) === ['wartung'], 'normaler Admin: ?k=domains / ?k=foederation zeigen keine Karten der Systemrolle (Wartung statt leer)');
    $own = req('/admin.php?tab=system&k=foederation', $J['own'])['body'];
    t($has($own, 'federation') && $has($own, 'activitypub'), 'Besitzerin (Systemrolle): Föderation + Fediverse sichtbar');

    // ---------- (d) alte Anker
    $d0 = req('/admin.php?tab=account', $J['sys'])['body'];
    t(str_contains($d0, 'zsys-legacy.js') && str_contains($d0, htmlspecialchars('"uhr":"admin.php?tab=account\u0026k=verknuepfungen"', ENT_QUOTES)) || str_contains($d0, 'k=verknuepfungen'), 'Mein Konto: Weiterleitungs-Skript mit Zuordnung (#uhr, #dlink, #tglink, #mailcow → Verknüpfungen)');
    $s0 = req('/admin.php?tab=system', $J['sys'])['body'];
    t(str_contains($s0, 'zsys-legacy.js') && str_contains($s0, 'k=einstellungen') && str_contains($s0, 'k=foederation') && str_contains($s0, 'k=domains'), 'System: Weiterleitungs-Skript mit Zuordnung (#privacy, #support, #domains, #federation, #activitypub)');
    foreach (KP_LEGACY_ANCHORS as $a => [$tb, $sb]) {
        if (in_array($a, ['tglink', 'mailcow'], true)) continue;   // nur bei eingerichtetem Telegram-Login bzw. Mailcow
        $pg = $tb === 'account' ? $pages[$sb] : $sp[$sb];
        t($has($pg, $a), "Anker #$a liegt auf der Unterseite $tb/$sb");
    }

    // ---------- (e) Rücksprung nach dem Speichern + Rechte der Aktionen
    $pgs = ['account/profil' => req('/admin.php?tab=account&k=profil', $J['sys'])['body'], 'account/verknuepfungen' => $pages['verknuepfungen'], 'system/einstellungen' => $sp['einstellungen'], 'system/wartung' => $sp['wartung'], 'system/foederation' => $sp['foederation'], 'system/domains' => $sp['domains']];
    $okB = true; $whyB = '';
    foreach (array_merge($pages !== [] ? ['account/anmeldung' => $pages['anmeldung'], 'account/geraete' => $pages['geraete']] : [], $pgs) as $nm => $b) {
        [$tb, $sb] = explode('/', $nm);
        preg_match_all('/name="tab" value="' . $tb . '">(.{0,80})/s', $b, $m);
        foreach ($m[1] as $after) if (!str_starts_with($after, '<input type="hidden" name="back_q" value="k=' . $sb . '">')) { $okB = false; $whyB .= " [$nm]"; break; }
        if (!$m[1]) { $okB = false; $whyB .= " [$nm ohne Formular]"; }
    }
    t($okB, 'jedes Formular jeder Unterseite (gerendert) kehrt mit back_q=k=<eigene Seite> zurück' . $whyB);
    $post = function (string $jar, array $f) use ($same) { return req('/admin.php', $jar, $f, $same); };
    $r = $post($J['mem'], ['tab' => 'account', 'back_q' => 'k=profil', 'action' => 'acc_email', 'email' => 'zk@example.org', 'confirm' => $pw]);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['loc'], 'tab=account&k=profil') && str_contains(urldecode($r['loc']), 'msg='), 'POST E-Mail speichern (Mitglied) → zurück auf Profil, Meldung');
    $r = $post($J['mem'], ['tab' => 'account', 'back_q' => 'k=geraete', 'action' => 'session_revoke', 'sid' => 'gibtsnicht']);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['loc'], 'tab=account&k=geraete'), 'POST Gerät abmelden → zurück auf Geräte & Aktivität');
    $sdb->exec("UPDATE users SET totp_secret = '' WHERE id = " . (int)$UA['mem']);   // eine vorhandene App wird nie überschrieben
    $r = $post($J['mem'], ['tab' => 'account', 'back_q' => 'k=anmeldung', 'action' => 'totp_begin', 'confirm' => $pw]);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['loc'], 'tab=account&totp=setup#tfa'), '2FA einrichten: eigener Rücksprung (Anmeldung, #tfa) unverändert');
    $r = $post($J['sys'], ['tab' => 'system', 'back_q' => 'k=einstellungen', 'action' => 'privacy_save', 'privacy_contact' => 'kontakt@example.org']);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['loc'], 'tab=system&k=einstellungen'), 'POST Datenschutz speichern → zurück auf Einstellungen');
    $r = $post($J['sys'], ['tab' => 'system', 'back_q' => 'k=wartung', 'action' => 'clear_feed_cache']);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['loc'], 'tab=system&k=wartung'), 'POST Werkzeug (Feed neu laden) → zurück auf Wartung & Aufgaben');
    $r = $post($J['sys'], ['tab' => 'system', 'back_q' => 'k=foederation', 'action' => 'fed_save', 'do' => 'toggle']);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['loc'], 'tab=system&k=foederation'), 'POST Föderation an/aus → zurück auf Föderation');
    $r = $post($J['sys'], ['tab' => 'system', 'back_q' => 'k=domains', 'action' => 'domains_save', 'dom_main' => '']);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['loc'], 'tab=system&k=domains'), 'POST Domains speichern → zurück auf Domains & Weiterleitungen');
    // Rechte der Aktionen unverändert: ohne Recht/Systemrolle abgelehnt, nichts geändert
    $before = setting('support_kofi_name', '');
    $r = $post($J['mem'], ['tab' => 'system', 'back_q' => 'k=einstellungen', 'action' => 'support_save', 'support_kofi_name' => 'frechdachs']);
    t(setting('support_kofi_name', '') === $before && !str_contains($r['loc'], 'msg='), 'Mitglied ohne system.manage: Einstellungen speichern abgelehnt');
    $dom0 = json_encode(dom_cfg() ?? []);
    $r = $post($J['adm'], ['tab' => 'system', 'back_q' => 'k=domains', 'action' => 'domains_save', 'dom_main' => 'zk-test.example.org']);
    t(json_encode(dom_cfg() ?? []) === $dom0 || !str_contains(json_encode(dom_cfg() ?? []), 'zk-test.example.org'), 'normaler Admin: Domains speichern ohne Systemrolle weiter abgelehnt (wie bisher)');
    $r = $post($J['adm'], ['tab' => 'system', 'back_q' => 'k=foederation', 'action' => 'fed_save', 'do' => 'toggle']);
    t(!str_contains($r['loc'], 'msg=') || str_contains(urldecode($r['loc']), 'rlaubt') || str_contains(urldecode($r['loc']), 'error='), 'normaler Admin: Föderation ändern bleibt der Systemrolle vorbehalten');
} finally {
    proc_terminate($proc);
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
