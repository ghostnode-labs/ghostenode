<?php
/**
 * 🔗 „Mit GhostID anmelden“ (8.1) – OAuth 2.0 mit Autorisierungscode + PKCE.
 * <title>Anmelden mit GhostID</title>
 *   GET  oauth.php?r=authorize&client_id=…&redirect_uri=…&scope=read&state=…&code_challenge=…&code_challenge_method=S256
 *   POST oauth.php?r=token      grant_type=authorization_code, code, redirect_uri, client_id (+ client_secret oder code_verifier)
 *   GET  oauth.php?r=userinfo   Authorization: Bearer gno_…
 *   POST oauth.php?r=revoke     token=gno_…
 *   GET  oauth.php?r=meta       Server-Metadaten (RFC 8414)
 *   OpenID Connect (inc/modules/oidc.php): /.well-known/openid-configuration (= ?r=oidc), /oauth/authorize|token|userinfo|jwks|revoke (Rewrite in .htaccess)
 * Doku: api.php#oauth · Apps anlegen: dev.php#oauth
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/oauth.php';
require_once __DIR__ . '/inc/modules/market.php';   // mk_base_url

$r = (string)($_GET['r'] ?? 'authorize');
$json = function (array $o, int $code = 200): void {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('Pragma: no-cache');
    header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Headers: Authorization, Content-Type');
    http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS' && $r !== 'authorize') { header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Headers: Authorization, Content-Type'); header('Access-Control-Allow-Methods: GET, POST'); http_response_code(204); exit; }

if ($r === 'meta') {
    $b = mk_base_url() . '/oauth.php';
    $json(['issuer' => mk_base_url(), 'authorization_endpoint' => $b . '?r=authorize', 'token_endpoint' => $b . '?r=token', 'userinfo_endpoint' => $b . '?r=userinfo',
        'revocation_endpoint' => $b . '?r=revoke', 'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code'],
        'code_challenge_methods_supported' => ['S256'], 'scopes_supported' => array_keys(WA_SCOPES), 'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none']]);
}
if ($r === 'oidc') $json(oidc_discovery());
if ($r === 'jwks') { try { $json(oidc_jwks()); } catch (Throwable $e) { error_log('oidc: ' . $e->getMessage()); $json(['error' => 'server_error'], 500); } }
if ($r === 'token') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $json(['error' => 'invalid_request', 'error_description' => 'POST erwartet.'], 405);
    require_once __DIR__ . '/inc/modules/nexuswarn.php';
    if (nw_rate_over('oauth|' . client_ip(), 30)) $json(['error' => 'slow_down', 'error_description' => 'Zu viele Anfragen.'], 429);
    try { $json(oa_token($_POST, (string)($_SERVER['PHP_AUTH_USER'] ?? ''), (string)($_SERVER['PHP_AUTH_PW'] ?? ''))); }
    catch (OaError $e) { $json(['error' => $e->err, 'error_description' => $e->getMessage()], $e->status); }
    catch (Throwable $e) { error_log('oauth: ' . $e->getMessage()); $json(['error' => 'server_error'], 500); }
}
if ($r === 'revoke') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') oa_revoke_token((string)($_POST['token'] ?? ''));
    $json(['ok' => true]);
}
if ($r === 'userinfo') {
    try {
        $k = wa_auth();
        if (!$k) $json(['error' => 'invalid_token'], 401);
        [$key, $user] = $k;
        $info = ['sub' => (string)$user['id'], 'preferred_username' => $user['username'], 'name' => ($user['display_name'] ?? '') !== '' ? $user['display_name'] : $user['username'], 'scope' => implode(' ', $key['scopes'])];
        require_once __DIR__ . '/inc/modules/oidc.php';
        if (($pic = oidc_picture($user)) !== '') $info['picture'] = $pic;   // 9.6: Profilbild der Webseite (GhostNode ist die einzige Quelle)
        // 9.6 Webmail: nur die Dienst-App „roundcube“ bekommt zusätzlich die Mail-Adresse und ein kurzlebiges Sitzungspasswort (inc/modules/mailprog.php)
        if (setting('roundcube_oidc_client', '') !== '') { require_once __DIR__ . '/inc/modules/mailprog.php'; $info += mp_userinfo_extra($key, $user); }
        // 9.6 Mailcow: nur die Dienst-App „mailcow“ bekommt die Adresse des Postfachs als „email“ (+ Profilbild, falls vorhanden) – inc/modules/mailcow.php
        if (setting('mailcow_oidc_client', '') !== '') { require_once __DIR__ . '/inc/modules/mailcow.php'; $info = mcow_userinfo_extra($key, $user) + $info; }
        // 📸 Pixelfed: nur die Dienst-App „pixelfed“ bekommt die E-Mail (Pflichtfeld beim Anlegen des Kontos dort) – inc/modules/oidc.php
        if (setting('pixelfed_oidc_client', '') !== '') $info = oidc_pixelfed_userinfo_extra($key, $user) + $info;
        // 🔞 Darkroom: nur die Dienst-App „darkroom“, nur mit bestandener Tor-Prüfung (Verified 18+ …) – inc/modules/oidc.php
        if (setting('darkroom_oidc_client', '') !== '') $info = oidc_darkroom_userinfo_extra($key, $user) + $info;
        // 🐘 GhostSocials: dieselbe interne Adresse wie im id_token – inc/modules/oidc.php
        if (setting('ghostsozials_oidc_client', '') !== '') $info = oidc_ghostsozials_userinfo_extra($key, $user) + $info;
        $json($info);
    } catch (WaError $e) { $json(['error' => 'invalid_token', 'error_description' => $e->getMessage()], $e->status); }
}

// ---------------------------------------------------------------- Zustimmungs-Seite
// über /oauth/authorize (OIDC) gekommen → auf die normale Adresse umleiten (relative Pfade für CSS & Formular)
if (preg_match('#/oauth/authorize(\?|$)#', (string)($_SERVER['REQUEST_URI'] ?? ''))) {
    $q = $_GET; unset($q['r']);
    header('Location: ' . mk_base_url() . '/oauth.php?' . http_build_query(['r' => 'authorize'] + $q), true, 302); exit;
}
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
auth_require_setup();
$err = ''; $req = null; $prompt = [];
try { $req = oa_check_request($_GET); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
/** Antwort an die App (nur nach geprüfter Weiterleitungs-Adresse): Code oder OIDC-Fehler, immer mit state */
$back = function (array $p) use (&$req): void {
    if ((string)$req[3] !== '') $p['state'] = $req[3];
    header('Cache-Control: no-store');
    header('Location: ' . oa_redirect_url($req[2], $p), true, 302); exit;
};
if ($req) { try { $prompt = oidc_prompt($_GET); } catch (InvalidArgumentException $e) { $back(['error' => 'invalid_request', 'error_description' => $e->getMessage()]); } }
$none = in_array('none', $prompt, true);
$toLogin = function (): void { header('Location: admin.php?next=' . urlencode('oauth.php?' . http_build_query($_GET))); exit; };
$u = current_user();
// nicht angemeldet: Anmeldeseite der Webseite, danach (next=, auch über 2FA/Passkey/Discord) zurück hierher – bei prompt=none Fehler an die App
if ($req && !$u) {
    if ($none) $back(['error' => 'login_required']);
    if (in_array('login', $prompt, true)) { auth_session(); $_SESSION['oa_relogin'] = time(); }
    $toLogin();
}
// prompt=login: frische Anmeldung erzwingen (abmelden, Marke setzen, neu anmelden – danach geht es mit derselben Anfrage weiter)
if ($req && in_array('login', $prompt, true) && !oidc_login_fresh()) {
    audit('App-Anmeldung: neu anmelden', $req[0]['name'] . ' verlangt eine frische Anmeldung (prompt=login)');
    auth_logout(); auth_session(); $_SESSION['oa_relogin'] = time();
    $toLogin();
}
// 🔐 Anmeldung ohne zweiten Faktor (Schalter der Besitzerin, inc/core/twofa.php): keine App-Anmeldung (= dauerhafter Zugang), bevor 2FA nachgereicht ist
if ($req && twofa_session_unproved(user_load((int)$u['id']) ?: $u)) {
    audit('App-Anmeldung verweigert', $req[0]['name'] . ' – Anmeldung ohne zweiten Faktor (2FA-Hebel)', 'security');
    if ($none) $back(['error' => 'interaction_required']);
    header('Location: admin.php?tab=account&error=' . urlencode('Für die Anmeldung bei „' . $req[0]['name'] . '“ bitte abmelden und mit 2FA neu anmelden – danach die App-Anmeldung neu starten.') . '#tfa-session');
    exit;
}
if ($req && !oidc_user_allowed($req[0], $u)) {   // App verlangt ein Recht (z. B. panel.access für das Gameserver-Panel) + Zwei-Faktor
    $rp = (string)($req[0]['req_perm'] ?? '');
    $hasPerm = (bool)array_intersect(oidc_perm_list($rp), $u['permissions'] ?? wa_permissions($u));   // „a|b“: eines genügt (Mailcow)
    $drWhy = '';
    // 🔞 Darkroom: immer der Grund des Tors (Recht nur bei Sperre „hart“, Verified 18+, Not-Aus, Zwei-Faktor …) – auch ohne Recht (Sperre „weich“)
    if (in_array('darkroom.access', oidc_perm_list($rp), true)) { require_once __DIR__ . '/inc/modules/darkroom.php'; $drWhy = dr_deny_reason($u) ?: dr_2fa_reason(user_load((int)$u['id']) ?: $u) ?: 'fehler'; }
    if ($drWhy !== '') {   // 🔞 Darkroom: das Tor sagt nein – Grund nennen
        audit('App-Anmeldung verweigert', $req[0]['name'] . ' – ' . dr_reason_text($drWhy), 'security');
        if ($none) $back(['error' => 'access_denied']);
        $err = dr_reason_text($drWhy);
    } elseif ($hasPerm) {   // Recht da, aber keine Zwei-Faktor-Anmeldung – eigene, klare Meldung statt „fehlende Freigabe“
        audit('App-Anmeldung verweigert', $req[0]['name'] . ' – keine Zwei-Faktor-Anmeldung', 'warn');
        if ($none) $back(['error' => 'interaction_required']);
        $err = 'Für „' . $req[0]['name'] . '“ brauchst du eine Zwei-Faktor-Anmeldung auf der Webseite (Code aus der Authenticator-App, Passkey oder Sicherheitsschlüssel). Richte sie unter „Mein Konto“ ein und versuche es dann noch einmal.';
    } else {
        audit('App-Anmeldung verweigert', $req[0]['name'] . ' – fehlendes Recht ' . $rp, 'warn');
        if ($none) $back(['error' => 'access_denied']);
        $err = 'Deinem Konto fehlt die Freigabe für „' . $req[0]['name'] . '“ (' . (PERMISSIONS[oidc_perm_list($rp)[0] ?? $rp][0] ?? $rp) . '). Bitte bei der Verwaltung anfragen.';
    }
    $req = null;
}
// „Ansicht als Rolle“: keine Anmelde-Codes, keine Zustimmung, keine Altersfrage – auch nicht per GET (eigene Dienst-Apps)
if ($req && vo_active()) {
    if ($none) $back(['error' => 'access_denied']);
    $err = VO_MSG;
    $req = null;
}
// 9.7: Apps mit eigenem Recht (Gameserver-Panel, Mastodon) nur, wenn DIESE Anmeldung die Sicherheitsstufe des Kontos erfüllt (2FA/3FA/4FA)
if ($req && (string)($req[0]['req_perm'] ?? '') !== '' && !sec_session_ok(user_load((int)$u['id']) ?: $u)) {
    audit('App-Anmeldung verweigert', $req[0]['name'] . ' – Sicherheitsstufe ' . SEC_LEVELS[sec_level(user_load((int)$u['id']) ?: $u)][0] . ' bei dieser Anmeldung nicht erfüllt', 'security');
    if ($none) $back(['error' => 'login_required']);
    $err = 'Deine Sicherheitsstufe „' . SEC_LEVELS[sec_level(user_load((int)$u['id']) ?: $u)][0] . '“ verlangt für „' . $req[0]['name'] . '“ eine Anmeldung mit allen Faktoren dieser Stufe. Bitte auf der Webseite abmelden und mit allen Faktoren neu anmelden.';
    $req = null;
}
// 🔞 Darkroom: Zwei-Faktor IMMER – auch DIESE Anmeldung muss mit zweitem Faktor gelaufen sein (inc/modules/darkroom.php)
if ($req && in_array('darkroom.access', oidc_perm_list((string)($req[0]['req_perm'] ?? '')), true)) {
    require_once __DIR__ . '/inc/modules/darkroom.php';
    if (($drZ = dr_2fa_reason(user_load((int)$u['id']) ?: $u, true)) !== '') {
        audit('App-Anmeldung verweigert', $req[0]['name'] . ' – ' . dr_reason_text($drZ), 'security');
        if ($none) $back(['error' => 'interaction_required']);
        $err = dr_reason_text($drZ);
        $req = null;
    }
}
// 9.6: Mastodon – Altersfrage vor der ersten Anmeldung (NICHT Verified 18+). Nein/unter 18 → kein Mastodon, IP nur als Hash gesperrt (inc/modules/mstdn.php)
// Gilt für die Mastodon-Kennung immer – auch falls sie (falsch eingerichtet) nicht als eigene Dienst-App zählt und über die Zustimmungs-Seite liefe.
$askAge = false; $ageAnswered = false;
if ($req) {
    require_once __DIR__ . '/inc/modules/mstdn.php';
    if (mstdn_is_app($req[0])) {
        $gate = mstdn_gate($u);
        if ($gate === 'ask' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($_POST['do'] ?? '', ['age_yes', 'age_no'], true)) {
            guard_post();
            $okN = !empty($_POST['nonce']) && hash_equals((string)($_SESSION['oa_nonce'] ?? ''), (string)$_POST['nonce']);
            unset($_SESSION['oa_nonce']);
            $gate = $okN ? mstdn_age_answer($u, $_POST['do'] === 'age_yes') : 'ask';
            $ageAnswered = $okN;
        }
        if ($gate === 'deny') {
            audit('App-Anmeldung verweigert', $req[0]['name'] . ' – Altersfrage/Sperre', 'security');
            if ($none) $back(['error' => 'access_denied']);
            $err = 'Mastodon steht für dieses Konto nicht zur Verfügung.';
            $req = null;
        } elseif ($gate === 'ask') {
            if ($none) $back(['error' => 'interaction_required']);
            $askAge = true;
        }
    }
}
// SSO: eigene Dienst-Apps (Panel, Mastodon) ohne Zustimmungs-Seite – angemeldet, Recht + Sicherheitsstufe geprüft (oben) → sofort zurück.
// Fremde Apps behalten die Zustimmung (prompt=none → consent_required, es gibt keine gespeicherte Zustimmung).
$auto = $req && !$askAge && oidc_first_party($req[0]) && !in_array('consent', $prompt, true);
if ($req && $none && !$auto && !$askAge) $back(['error' => 'consent_required']);
if ($auto) {
    [$app, $scopes, $red, $state, $ch, $oidc] = $req;
    $code = oa_issue_code($app, (int)$u['id'], $scopes, $red, $ch, $oidc);
    unset($_SESSION['oa_relogin']);
    audit('App verbunden', $app['name'] . ' (automatisch – eigene App' . ($scopes ? ', ' . implode(', ', $scopes) : '') . ')');
    $back(['code' => $code]);
}
if ($req && !$askAge && !$ageAnswered && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {   // nach der Altersfrage (z. B. prompt=consent) erst die Zustimmungs-Seite zeigen
    guard_post();
    [$app, $scopes, $red, $state, $ch, $oidc] = $req;
    $nonce = (string)($_POST['nonce'] ?? '');
    $ok = $nonce !== '' && hash_equals((string)($_SESSION['oa_nonce'] ?? ''), $nonce);
    unset($_SESSION['oa_nonce']);
    if (!$ok) $err = 'Die Anfrage ist abgelaufen – bitte noch einmal versuchen.';
    else {
        $p = ($_POST['do'] ?? '') === 'allow' ? ['code' => oa_issue_code($app, (int)$u['id'], $scopes, $red, $ch, $oidc)] : ['error' => 'access_denied'];
        if ($state !== '') $p['state'] = $state;
        if (isset($p['code']) && $scopes !== [] && !oidc_first_party($app)) ks_access((int)$u['id'], 'access_app');   // fremde App mit Rechten: dauerhafter Zugang
        if (isset($p['code'])) { audit('App verbunden', $app['name'] . ' (' . implode(', ', $scopes) . ')'); unset($_SESSION['oa_relogin']); }
        header('Location: ' . oa_redirect_url($red, $p));
        exit;
    }
}
$_SESSION['oa_nonce'] = bin2hex(random_bytes(16));
$owner = $req ? user_load((int)$req[0]['user_id']) : null;
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ANMELDEN MIT GHOST NODE</title>
<?php echo emoji_favicon('linksammlung'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.oa-box{max-width:460px;margin:40px auto;background:var(--panel-bg);border:1px solid var(--border-color);padding:22px}
.oa-box h1{font-size:1.2rem;margin:0 0 6px}.oa-app{font-size:1.1rem;color:var(--accent-gold,#f3c262)}
.oa-sc{list-style:none;padding:0;margin:14px 0}.oa-sc li{padding:8px 0;border-bottom:1px solid var(--border-color)}.oa-sc small{display:block;color:var(--text-muted)}
.oa-btns{display:flex;gap:10px;margin-top:16px}.oa-btns .btn{flex:1;text-align:center}
.oa-note{color:var(--text-muted);font-size:.8rem;margin-top:12px;line-height:1.5}.oa-note a{color:var(--accent-cyan)}.oa-err{color:#ff5d73}
</style>
</head>
<body>
<div class="wrapper">
<div class="oa-box">
<?php if ($err !== ''): ?>
    <h1>Anmelden mit GhostID</h1>
    <p class="oa-err"><?= gn_ui('warnung') ?> <?= e($err) ?></p>
    <p class="oa-note">Wenn du von einer App hierher geschickt wurdest, melde den Fehler bitte dort. <a href="index.php">Zur Startseite</a></p>
<?php elseif ($askAge): ?>
    <h1><?= gn_wolf_img(36) ?> GhostSocials</h1>
    <p>Bevor du Mastodon nutzt, brauchen wir eine kurze Angabe:</p>
    <p><b>Bist du mindestens 18 Jahre alt?</b></p>
    <p class="oa-note">Das ist nur für Mastodon und ersetzt keine Altersprüfung (Verified 18+) – es schaltet nirgends 18+-Inhalte frei.</p>
    <p class="oa-note">Bei „Nein“ bleibt Mastodon für dein Konto dauerhaft aus; zum Schutz vor Umgehung merken wir uns deine Verbindung für begrenzte Zeit nur als nicht rückrechenbaren Hash. Bitte antworte ehrlich.</p>
    <p class="oa-note"><a href="datenschutz.php" target="_blank" rel="noopener">Datenschutz</a> · <a href="hilfe.php" target="_blank" rel="noopener">Hilfe und Regeln</a></p>
    <form method="post" class="oa-btns">
        <input type="hidden" name="nonce" value="<?= e($_SESSION['oa_nonce']) ?>">
        <button class="btn" name="do" value="age_no">Nein</button>
        <button class="btn btn-gold" name="do" value="age_yes">Ja, ich bin mindestens 18</button>
    </form>
<?php else: [$app, $scopes, $red] = $req; $host = parse_url($red, PHP_URL_HOST); $wantMail = in_array('email', $req[5]['s'] ?? [], true); ?>
    <h1>Anmelden mit GhostID</h1>
    <p><?php $soc = in_array(oidc_service_of($app), ['mastodon', 'ghostsozials'], true); if ($soc) echo gn_wolf_img(28) . ' '; ?><span class="oa-app" data-no-i18n><?= e($soc ? (string)preg_replace('/^🐘\s*/u', '', (string)$app['name']) : $app['name']) ?></span> möchte auf dein Konto <b data-no-i18n><?= e($u['display_name'] ?: $u['username']) ?></b> zugreifen.</p>
    <ul class="oa-sc">
        <li>Deinen Namen und deine Konto-Nummer sehen<small>immer dabei</small></li>
        <?php if ($wantMail): ?><li><?php if (in_array(oidc_service_of($app), array_merge(OIDC_INTERNAL_MAIL_APPS, ['mailcow']), true)): ?>Deine Postfach-Adresse auf diesem Server<small>nie deine private E-Mail-Adresse</small><?php else: ?>Deine E-Mail-Adresse<small><?= filter_var((string)($u['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? 'für dein Konto in der App' : 'du hast keine hinterlegt – die App bekommt deine interne Postfach-Adresse auf diesem Server' ?></small><?php endif; ?></li><?php endif; ?>
        <?php foreach ($scopes as $s): ?><li><?= gn_ui($s === 'community' ? 'chat' : ($s === 'presence' ? 'punkt' : 'buch')) ?> <?= e(WA_SCOPES[$s][0]) ?><small><?= e(WA_SCOPES[$s][1]) ?></small></li><?php endforeach; ?>
    </ul>
    <p class="oa-note">Kein Zugriff auf Passwort, <?= $wantMail ? '' : 'E-Mail, ' ?>18+-Bereiche oder Einstellungen. Weiterleitung an <b data-no-i18n><?= e($host) ?></b>.
        App von <span data-no-i18n><?= e($owner ? ($owner['display_name'] ?: $owner['username']) : ((int)$req[0]['user_id'] === 0 ? 'GhostNode' : '?')) ?></span><?php if ($app['homepage']): ?> · <a href="<?= e($app['homepage']) ?>" target="_blank" rel="noopener">Webseite</a><?php endif; ?>.
        Widerrufen jederzeit unter <a href="me.php?tab=privacy">Mein Profil → Datenschutz</a>.</p>
    <form method="post" class="oa-btns">
        <input type="hidden" name="nonce" value="<?= e($_SESSION['oa_nonce']) ?>">
        <button class="btn" name="do" value="deny">Ablehnen</button>
        <button class="btn btn-gold" name="do" value="allow">Erlauben</button>
    </form>
<?php endif; ?>
</div>
</div>
<?php echo site_i18n_tags(); ?>
</body>
</html>
