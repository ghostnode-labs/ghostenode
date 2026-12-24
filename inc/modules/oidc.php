<?php
/**
 * 🔗 OpenID Connect auf „Mit GhostID anmelden“ (oauth.php) – für Apps, die nur OIDC sprechen (z. B. das Pelican-Gameserver-Panel
 * mit dem offiziellen Plugin „Generic OIDC Providers“). Ergänzt den bestehenden OAuth-Code-Ablauf, ändert ihn nicht:
 *   /.well-known/openid-configuration   Metadaten (Rewrite in .htaccess → oauth.php?r=oidc)
 *   /oauth/authorize|token|userinfo|jwks Endpunkte ohne „?“ im Pfad (OIDC-Bibliotheken hängen ihre Parameter mit „?“ an)
 *   id_token: RS256, Schlüssel in data/keys (einmal erzeugt, nie im Git), öffentlicher Teil unter /oauth/jwks.
 * Scopes: openid (Pflicht), profile (Name, Profilbild „picture“), email (E-Mail – sonst die interne Postfach-Adresse „u<ID>@post.<domain>“, inc/modules/inbox.php).
 * Apps können ein Recht verlangen (oauth_apps.req_perm, z. B. „panel.access“, „social.access“) – ohne dieses Recht keine Anmeldung.
 * Zweite Dienst-App: Mastodon (ghostnode mastodon install, tools/mastodon-oidc.php) – gleicher Ablauf, eigene client_id.
 * Weitere: Dokumente (CryptPad, ghostnode docs install, tools/docs-oidc.php, Recht docs.access), Nextcloud (ghostnode nextcloud install,
 * tools/nextcloud-oidc.php, Recht cloud.access, Weiterleitung https://cloud.<domain>/apps/user_oidc/code), Pixelfed (ghostnode pixelfed install,
 * tools/pixelfed-oidc.php, Recht pixelfed.access, Weiterleitung https://pixel.<domain>/auth/oidc/callback; Pixelfed liest E-Mail + Name über /oauth/userinfo),
 * 🔞 Darkroom (zweite Pixelfed-Instanz, ghostnode darkroom install, tools/darkroom-oidc.php, Recht darkroom.access + immer das Darkroom-Tor:
 * Verified 18+, kein Not-Aus – inc/modules/darkroom.php), 💬 GhostChat (Matrix-Homeserver Synapse, ghostnode matrix install, tools/matrix-oidc.php,
 * Recht chat.access, Weiterleitung https://matrix.<domain>/_synapse/client/oidc/callback, Startseite der App = Element Web auf chat.<domain>).
 */
require_once __DIR__ . '/oauth.php';

const OIDC_SCOPES = ['openid', 'profile', 'email'];
const OIDC_TTL = 600;
/** feste Kennung der Panel-App (Einstellung „pelican_oidc_client“ zeigt auf die client_id) */
const OIDC_PELICAN_NAME = 'GhostNode-Gameserver-Panel';
/** feste Kennung der Mastodon-App (Einstellung „mastodon_oidc_client“) */
const OIDC_MASTODON_NAME = 'GhostNode-Mastodon';
const OIDC_GHOSTSOZIALS_NAME = 'GhostSocials';
/** feste Kennung der Webmail-App (Roundcube, Einstellung „roundcube_oidc_client“, Recht mail.webmail – inc/modules/mailprog.php) */
const OIDC_ROUNDCUBE_NAME = 'GhostNode-Webmail';
/** feste Kennung der Mailcow-App (Mailcow-Oberfläche + SOGo, Einstellung „mailcow_oidc_client“ – inc/modules/mailcow.php) */
const OIDC_MAILCOW_NAME = 'GhostNode-Mail (Mailcow)';
/** feste Kennung der Dokumente-App (CryptPad mit dem offiziellen SSO-Plugin, Einstellung „docs_oidc_client“, Recht docs.access – inc/modules/docs.php) */
const OIDC_DOCS_NAME = 'GhostNode-GhostPad (CryptPad)';
/** feste Kennung der Nextcloud-App (App user_oidc, Einstellung „nextcloud_oidc_client“, Recht cloud.access – server/module/61-nextcloud.sh) */
const OIDC_NEXTCLOUD_NAME = 'GhostNode-GhostCloud (Nextcloud)';
/** feste Kennung der Pixelfed-App (Einstellung „pixelfed_oidc_client“, Recht pixelfed.access – server/module/66-pixelfed.sh) */
const OIDC_PIXELFED_NAME = 'GhostNode-Bilder (Pixelfed)';
/** feste Kennung der Darkroom-App (zweite Pixelfed-Instanz, 18+; Einstellung „darkroom_oidc_client“, Recht darkroom.access – server/module/68-darkroom.sh) */
const OIDC_DARKROOM_NAME = 'GhostNode-Darkroom (Pixelfed 18+)';
/** feste Kennung der Chat-App (Matrix/Synapse, Einstellung „matrix_oidc_client“, Recht chat.access – server/module/71-matrix.sh) */
const OIDC_MATRIX_NAME = 'GhostChat (Matrix)';
const OIDC_WEBMAIL_TTL = 43200;   // = MP_WEBMAIL_TTL: so lange gilt eine Roundcube-Sitzung (Roundcube beendet sie nach „expires_in“)

/** Zusatz-Spalten für OIDC (additiv, SQLite + MySQL): oauth_codes.oidc (Nonce + Scopes), oauth_apps.req_perm */
function oidc_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    oa_schema();
    if (setting('oauth_schema_oidc', '0') === '1') return;
    $db = site_db();
    foreach (['oauth_codes' => ['oidc' => "TEXT NOT NULL DEFAULT ''"], 'oauth_apps' => ['req_perm' => "TEXT NOT NULL DEFAULT ''"]] as $t => $cols) {
        try { $have = db_columns($db, $t); } catch (Throwable $e) { $have = []; }
        foreach ($cols as $c => $def) if (!in_array($c, $have, true)) { try { $db->exec("ALTER TABLE $t ADD COLUMN $c $def"); } catch (Throwable $e) { /* schon da */ } }
    }
    set_setting('oauth_schema_oidc', '1');
}

function oidc_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** privater RS256-Schlüssel (PEM) – einmal erzeugt, danach nie überschrieben */
function oidc_key(): string {
    static $pem = null;
    if ($pem !== null) return $pem;
    $dir = DATA_DIR . '/keys';
    $file = (glob($dir . '/.oidc_rs256_*.php') ?: [])[0] ?? null;
    if ($file) {
        $p = (string)(secure_load($file, [])['pem'] ?? '');
        if ($p !== '' && openssl_pkey_get_private($p)) return $pem = $p;
        throw new RuntimeException('OIDC-Schlüssel in data/keys ist beschädigt – bitte prüfen (nicht einfach löschen: angemeldete Apps hängen daran).');
    }
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$k || !openssl_pkey_export($k, $p)) throw new RuntimeException('OIDC-Schlüssel konnte nicht erzeugt werden (OpenSSL).');
    secure_save($dir . '/.oidc_rs256_' . bin2hex(random_bytes(6)) . '.php', ['pem' => $p, 'created' => time()]);
    @chmod((glob($dir . '/.oidc_rs256_*.php') ?: [''])[0], 0600);
    return $pem = $p;
}
/** öffentlicher Schlüssel als JWK */
function oidc_jwk(): array {
    $d = openssl_pkey_get_details(openssl_pkey_get_private(oidc_key()));
    $n = oidc_b64u($d['rsa']['n']); $e = oidc_b64u($d['rsa']['e']);
    return ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => substr(oidc_b64u(hash('sha256', $n . '.' . $e, true)), 0, 16), 'n' => $n, 'e' => $e];
}
function oidc_jwks(): array { return ['keys' => [oidc_jwk()]]; }

/** Basis-Adresse der Webseite (ohne Schrägstrich am Ende) */
function oidc_base(): string { return rtrim(mk_base_url(), '/'); }

function oidc_discovery(): array {
    $b = oidc_base();
    return ['issuer' => $b, 'authorization_endpoint' => $b . '/oauth/authorize', 'token_endpoint' => $b . '/oauth/token', 'userinfo_endpoint' => $b . '/oauth/userinfo',
        'jwks_uri' => $b . '/oauth/jwks', 'revocation_endpoint' => $b . '/oauth/revoke', 'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code'],
        'subject_types_supported' => ['public'], 'id_token_signing_alg_values_supported' => ['RS256'], 'scopes_supported' => array_merge(OIDC_SCOPES, array_keys(WA_SCOPES)),
        'claims_supported' => ['sub', 'iss', 'aud', 'exp', 'iat', 'nonce', 'name', 'nickname', 'preferred_username', 'picture', 'email', 'email_verified'],
        'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none']];
}

/** OIDC-Teil einer authorize-Anfrage → ['s' => [openid, …], 'n' => nonce] oder null (kein OIDC) */
function oidc_request(array $q): ?array {
    $req = preg_split('/[\s,+]+/', (string)($q['scope'] ?? ''));
    if (!in_array('openid', $req, true)) return null;
    $nonce = (string)($q['nonce'] ?? '');
    if ($nonce !== '' && !preg_match('/^[\x21-\x7e]{1,128}$/', $nonce)) throw new InvalidArgumentException('nonce ungültig.');
    return ['s' => array_values(array_intersect(OIDC_SCOPES, $req)), 'n' => $nonce];
}

/**
 * E-Mail für das id_token: eigene (falls gesetzt und gültig), sonst die interne Postfach-Adresse u<ID>@post.<domain> (9.6) –
 * stabil je Konto (ID, nicht Name); Mails der Dienste landen dann im „📬 Postfach“ der Webseite statt verloren zu gehen.
 * Die eigene Adresse ist frei eintragbar: steht dort eine Adresse der Postfach-Domain (z. B. u<fremde ID>@post.<domain>), gilt immer die
 * interne Adresse DIESES Kontos – sonst könnte jemand bei Apps die Adresse eines anderen Kontos belegen oder vorzeigen.
 */
function oidc_email(array $u): string {
    $m = trim((string)($u['email'] ?? ''));
    require_once __DIR__ . '/inbox.php';
    if (filter_var($m, FILTER_VALIDATE_EMAIL) && strcasecmp(substr((string)strrchr($m, '@'), 1), inbox_domain()) !== 0) return $m;
    return inbox_address((int)$u['id']);
}

/**
 * 9.6: Standard-Claim „picture“ (OpenID Connect Core 1.0, Abschnitt 5.1) – absolute https-Adresse des Profilbilds der Webseite
 * (inc/modules/avatar.php, 512 px PNG). Die Version steckt im Link: ändert sich das Bild, ändert sich die Adresse (Zwischenspeicher).
 */
function oidc_picture(array $u): string {
    try {
        require_once __DIR__ . '/avatar.php';
        $url = oidc_base() . '/' . user_avatar_url((int)$u['id'], 512, false, 'png');
        return preg_match('#^https://#', $url) ? $url : '';
    } catch (Throwable $e) { error_log('oidc_picture: ' . $e->getMessage()); return ''; }
}

/**
 * Dienste, die keine echte Adresse brauchen: Sie erkennen Konten nachweislich NICHT über die E-Mail wieder und bekommen darum nie die
 * private. Stand der geprüften Quelltexte: Pixelfed v0.15.2 (RemoteOidcController: user_oidc_mappings.oidc_id = sub, E-Mail nur aus userinfo),
 * Darkroom ebenso, GhostSocials (User::Omniauthable: Identity uid = sub), Synapse (subject_template = sub, E-Mail nicht angefragt),
 * Nextcloud user_oidc (mapping-uid = sub, nicht angefragt), CryptPad-SSO 1.0.0 (protocols/oidc.js: id = sub), Roundcube (gn_mail_address).
 * NICHT in der Liste: „pelican“ und „mastodon“ (Tor aus) – beide nutzen die E-Mail bei der ersten Anmeldung gegen vorhandene Konten (mit
 * einer anderen Adresse könnte ein zweites Konto entstehen) – und alle fremden Apps (dev.php).
 * Panel v1.0.0 legt neue Konten nur mit „email_verified“ an (heute scheitert das also). Erst freischalten, wenn alle vorhandenen Panel-
 * Konten im Panel-Profil mit GhostID verknüpft sind – sonst bekäme dieselbe Person beim ersten Anmelden ein zweites Konto.
 */
const OIDC_INTERNAL_MAIL_APPS = ['ghostsozials', 'pixelfed', 'darkroom', 'matrix', 'nextcloud', 'docs', 'roundcube'];
/** Kennung der Dienst-App (Schlüssel in OIDC_SERVICE_APPS) oder '' – nur Apps ohne Besitzer-Konto */
function oidc_service_of(array $app): string {
    if ((int)($app['user_id'] ?? -1) !== 0 || (string)($app['client_id'] ?? '') === '') return '';
    foreach (OIDC_SERVICE_APPS as $svc => $s) if (($c = setting($s[1], '')) !== '' && hash_equals($c, (string)$app['client_id'])) return $svc;
    return '';
}
/** interne Postfach-Adresse u<ID>@post.<domain> (je Konto eindeutig) – '' ohne gültige Domain */
function oidc_internal_email(int $uid): string {
    require_once __DIR__ . '/inbox.php';
    return inbox_domain() === 'post.ghostnode.invalid' ? '' : inbox_address($uid);
}
/**
 * DIE Regel für die E-Mail einer App – für id_token UND /oauth/userinfo: → ['email' => …, 'email_verified' => true], ['email' => …]
 * (ohne Aussage zur Prüfung) oder [] (keine E-Mail).
 *   Mailcow                → Adresse des Postfachs (darüber findet Mailcow das Postfach), ohne Postfach nichts
 *   OIDC_INTERNAL_MAIL_APPS → interne Adresse (gehört nachweislich dem Konto → email_verified)
 *   alle anderen           → wie bisher oidc_email(); die private Adresse prüft die Webseite nicht, darum ohne email_verified
 */
function oidc_email_claims(array $app, array $u): array {
    $svc = oidc_service_of($app);
    if ($svc === 'mailcow') { require_once __DIR__ . '/mailcow.php'; return mcow_email_claims((int)$u['id']); }
    if (!in_array($svc, OIDC_INTERNAL_MAIL_APPS, true)) return ['email' => oidc_email($u)];
    $m = oidc_internal_email((int)$u['id']);
    return $m === '' ? [] : ['email' => $m, 'email_verified' => true];
}

/** signiertes id_token (RS256) */
function oidc_id_token(array $app, array $u, array $o, ?int $now = null): string {
    $now = $now ?? time();
    $c = ['iss' => oidc_base(), 'sub' => (string)$u['id'], 'aud' => $app['client_id'], 'iat' => $now, 'exp' => $now + OIDC_TTL, 'auth_time' => $now];
    if (($o['n'] ?? '') !== '') $c['nonce'] = $o['n'];
    if (in_array('profile', $o['s'], true)) {
        $c['preferred_username'] = $c['nickname'] = (string)$u['username'];
        $c['name'] = ($u['display_name'] ?? '') !== '' ? (string)$u['display_name'] : (string)$u['username'];
        if (($p = oidc_picture($u)) !== '') $c['picture'] = $p;
    }
    if (in_array('email', $o['s'], true)) $c = array_merge($c, oidc_email_claims($app, $u));
    $jwk = oidc_jwk();
    $head = oidc_b64u(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $jwk['kid']]));
    $body = oidc_b64u(json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    if (!openssl_sign($head . '.' . $body, $sig, openssl_pkey_get_private(oidc_key()), OPENSSL_ALGO_SHA256)) throw new RuntimeException('id_token konnte nicht signiert werden.');
    return $head . '.' . $body . '.' . oidc_b64u($sig);
}

/** Darf dieses Konto sich bei der App anmelden? (Recht der App, z. B. panel.access – bei jeder Anmeldung neu geprüft) */
function oidc_user_allowed(array $app, ?array $u): bool {
    // 9.6: gesperrte/gebannte Konten bekommen nie eine Anmeldung bei Diensten – auch Apps ohne eigenes Recht
    if ($u && ((isset($u['active']) && !(int)$u['active']) || oidc_user_banned((int)($u['id'] ?? 0)))) return false;
    // abgelaufene Konten (users.expires_at) bekommen weder Code noch Token – gilt für alle Dienst-Apps (authorize UND token-Austausch)
    if ($u && function_exists('user_expired') && user_expired($u)) return false;
    $perm = (string)($app['req_perm'] ?? '');
    if ($perm === '') return true;
    if (!$u) return false;
    // 🔞 Darkroom: GENAU dieselbe Prüfung wie das Tor (dr_deny_reason: Recht darkroom.access nur bei Sperre „hart“, Verified 18+ immer, kein
    // Not-Aus, keine Wartung …) + Zwei-Faktor, bei jeder Anmeldung – das Recht allein reicht nie, ohne Recht geht es nur bei Sperre „weich“
    if (in_array('darkroom.access', oidc_perm_list($perm), true)) {
        require_once __DIR__ . '/darkroom.php';
        if (dr_deny_reason($u) !== '') return false;
        return dr_2fa_reason(isset($u['totp_secret']) ? $u : (user_load((int)$u['id']) ?: $u)) === '';   // Zwei-Faktor IMMER (Konto); die Anmeldung selbst prüft oauth.php
    }
    $perms = $u['permissions'] ?? wa_permissions($u);
    if (!array_intersect(oidc_perm_list($perm), $perms)) return false;
    // Besitzerin 2026-11-30: Zwei-Faktor ist für „Mit GhostID anmelden“ NICHT mehr Pflicht (man meldet sich ja auf der Webseite an).
    // Wieder einschaltbar mit der Einstellung „oidc_require_2fa“ = 1. Hat ein Konto selbst eine Sicherheitsstufe gewählt (2FA/3FA/4FA),
    // gilt die weiterhin (Prüfung sec_session_ok in oauth.php).
    return setting('oidc_require_2fa', '0') === '1' ? user_has_2fa($u) : true;
}

/** 9.6: aktiver GhostNode-Bann (inc/modules/bans.php) – ohne Bann-Tabellen: false */
function oidc_user_banned(int $uid): bool {
    if ($uid <= 0) return false;
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { return false; }
}

// ---------------------------------------------------------------- Dienst-Apps (vom Root-Script angelegt: Gameserver-Panel, Mastodon)
/** feste Dienst-Apps: Kennung → [Name, Einstellung mit der client_id, Standard-Recht] */
const OIDC_SERVICE_APPS = [
    'pelican'  => [OIDC_PELICAN_NAME, 'pelican_oidc_client', 'panel.access'],
    'mastodon' => [OIDC_MASTODON_NAME, 'mastodon_oidc_client', 'social.access'],
    'ghostsozials' => [OIDC_GHOSTSOZIALS_NAME, 'ghostsozials_oidc_client', 'social.access'],   // GhostSocials (R1a): Weiterleitung genau https://social.<domain>/auth/oidc/callback; PKCE S256 + state + nonce Pflicht (oidc_hardened_check)
    'roundcube' => [OIDC_ROUNDCUBE_NAME, 'roundcube_oidc_client', 'mail.webmail'],
    'mailcow'  => [OIDC_MAILCOW_NAME, 'mailcow_oidc_client', 'mail.webmail|mail.send'],   // eines der beiden Rechte genügt („a|b“)
    'docs'     => [OIDC_DOCS_NAME, 'docs_oidc_client', 'docs.access'],   // CryptPad: Weiterleitung https://cdocs.<domain>/ssoauth (ghostnode docs install)
    'nextcloud' => [OIDC_NEXTCLOUD_NAME, 'nextcloud_oidc_client', 'cloud.access'],   // Nextcloud (user_oidc): Weiterleitung https://cloud.<domain>/apps/user_oidc/code
    'pixelfed' => [OIDC_PIXELFED_NAME, 'pixelfed_oidc_client', 'pixelfed.access'],   // Pixelfed (PF_OIDC_*): Weiterleitung https://pixel.<domain>/auth/oidc/callback
    'darkroom' => [OIDC_DARKROOM_NAME, 'darkroom_oidc_client', 'darkroom.access'],   // 🔞 Darkroom (zweites Pixelfed): Weiterleitung https://darkroom.<domain>/auth/oidc/callback
    'matrix'   => [OIDC_MATRIX_NAME, 'matrix_oidc_client', 'chat.access'],   // 💬 GhostChat (Synapse): Weiterleitung https://matrix.<domain>/_synapse/client/oidc/callback
];
/** Recht(e) einer App: „a“ oder „a|b“ (eines genügt) → Liste; leer = kein Recht nötig */
function oidc_perm_list(string $perm): array { return array_values(array_filter(explode('|', $perm), fn($p) => $p !== '')); }
/**
 * Dienst-App anlegen oder prüfen (idempotent). Gehört keinem Konto (user_id 0), vertraulich (Geheimnis nur als Hash), mit Recht.
 * → ['client_id' => …, 'secret' => neues Geheimnis oder '' (unverändert), 'created' => bool]
 * Ein neues Geheimnis gibt es nur beim Anlegen oder mit $rotate (z. B. wenn die Datei auf dem Server fehlt).
 */
function oidc_service_client(string $svc, string $redirect, bool $rotate = false, ?string $perm = null, ?string $homepage = null): array {
    if (!isset(OIDC_SERVICE_APPS[$svc])) throw new InvalidArgumentException('Unbekannter Dienst: ' . $svc);
    [$name, $key, $defPerm] = OIDC_SERVICE_APPS[$svc];
    $perm = $perm ?? $defPerm;
    oidc_schema();
    foreach (oidc_perm_list($perm) ?: [''] as $one) if (!isset(PERMISSIONS[$one])) throw new InvalidArgumentException('Unbekanntes Recht: ' . $perm);
    $red = oa_clean_redirects($redirect);
    if (count($red) !== 1 || strpos($red[0], 'https://') !== 0) throw new InvalidArgumentException('Weiterleitung muss genau eine https-Adresse sein.');
    // Startseite der App (z. B. 💬 GhostChat: Element Web auf chat.<domain>, die Weiterleitung geht an matrix.<domain>) – nur https://host/
    if ($homepage !== null && !preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}/$#', $homepage)) throw new InvalidArgumentException('Startseite muss https://host/ sein.');
    $db = site_db();
    $app = null;
    $cid = setting($key, '');
    if ($cid !== '') $app = oa_app_by_client($cid);
    $secret = '';
    if (!$app) {
        $cid = 'gnc_' . bin2hex(random_bytes(12));
        $secret = 'gns_' . bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created, req_perm) VALUES (0, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$name, $cid, hash('sha256', $secret), json_encode($red, JSON_UNESCAPED_SLASHES), $homepage ?? preg_replace('#^(https://[^/]+).*$#', '$1', $red[0]), time(), $perm]);
        set_setting($key, $cid);
        audit('OAuth-App angelegt', $name . ' (' . $cid . ')', 'security', ['id' => null, 'username' => 'ghostnode-root']);
        return ['client_id' => $cid, 'secret' => $secret, 'created' => true];
    }
    $sets = ['redirects = ?', 'req_perm = ?', 'name = ?']; $vals = [json_encode($red, JSON_UNESCAPED_SLASHES), $perm, $name];
    if ($homepage !== null) { $sets[] = 'homepage = ?'; $vals[] = $homepage; }
    if ($rotate) { $secret = 'gns_' . bin2hex(random_bytes(24)); $sets[] = 'secret_hash = ?'; $vals[] = hash('sha256', $secret); }
    $vals[] = (int)$app['id'];
    $db->prepare('UPDATE oauth_apps SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    if ($rotate) audit('OAuth-App: neues Geheimnis', $name . ' (' . $cid . ')', 'security', ['id' => null, 'username' => 'ghostnode-root']);
    return ['client_id' => $cid, 'secret' => $secret, 'created' => false];
}
/** Dienst-App entfernen (ghostnode pelican|mastodon remove) – widerruft alle Anmeldungen */
function oidc_service_client_remove(string $svc): bool {
    if (!isset(OIDC_SERVICE_APPS[$svc])) throw new InvalidArgumentException('Unbekannter Dienst: ' . $svc);
    $key = OIDC_SERVICE_APPS[$svc][1];
    oidc_schema();
    $cid = setting($key, '');
    $app = $cid !== '' ? oa_app_by_client($cid) : null;
    if ($app) {
        $db = site_db();
        $g = $db->prepare('SELECT key_id FROM oauth_grants WHERE app_id = ?'); $g->execute([(int)$app['id']]);
        foreach ($g->fetchAll(PDO::FETCH_COLUMN) as $kid) $db->prepare('DELETE FROM api_keys WHERE id = ?')->execute([(int)$kid]);
        foreach (['oauth_grants', 'oauth_codes'] as $t) $db->prepare("DELETE FROM $t WHERE app_id = ?")->execute([(int)$app['id']]);
        $db->prepare('DELETE FROM oauth_apps WHERE id = ?')->execute([(int)$app['id']]);
    }
    set_setting($key, '');
    return (bool)$app;
}
/** Panel-App (Pelican, Recht panel.access) – unverändertes Verhalten */
function oidc_pelican_client(string $redirect, bool $rotate = false, string $perm = 'panel.access'): array { return oidc_service_client('pelican', $redirect, $rotate, $perm); }
function oidc_pelican_client_remove(): bool { return oidc_service_client_remove('pelican'); }
/** Dokumente-App (CryptPad, Recht docs.access) – legt nur ghostnode-root.sh über tools/docs-oidc.php an */
function oidc_docs_client(string $redirect, bool $rotate = false, ?string $homepage = null): array { return oidc_service_client('docs', $redirect, $rotate, null, $homepage); }
function oidc_docs_client_remove(): bool { return oidc_service_client_remove('docs'); }
/** Nextcloud-App (user_oidc, Recht cloud.access) – legt nur ghostnode-root.sh über tools/nextcloud-oidc.php an */
function oidc_nextcloud_client(string $redirect, bool $rotate = false): array { return oidc_service_client('nextcloud', $redirect, $rotate); }
function oidc_nextcloud_client_remove(): bool { return oidc_service_client_remove('nextcloud'); }
/**
 * Wer darf sich gerade bei Nextcloud anmelden? → Liste der „sub“ (Konto-Nummern = Kennung in Nextcloud). Gleiche Prüfung wie bei jeder
 * Anmeldung (Recht cloud.access, aktiv, nicht gebannt, ggf. 2FA) plus nicht abgelaufen. Nur lesen – für den Abgleich „ghostnode nextcloud sync“.
 */
function oidc_nextcloud_allowed_subs(): array {
    $app = ['req_perm' => OIDC_SERVICE_APPS['nextcloud'][2]];   // fest cloud.access – auch ohne angelegte App gleich streng
    $subs = [];
    foreach (site_db()->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if (!$u || user_expired($u) || !oidc_user_allowed($app, $u)) continue;
        $subs[] = (string)(int)$u['id'];
    }
    return $subs;
}
/** Pixelfed-App (Recht pixelfed.access) – legt nur ghostnode-root.sh über tools/pixelfed-oidc.php an */
function oidc_pixelfed_client(string $redirect, bool $rotate = false): array { return oidc_service_client('pixelfed', $redirect, $rotate); }
function oidc_pixelfed_client_remove(): bool { return oidc_service_client_remove('pixelfed'); }
/**
 * Wer darf sich gerade bei Pixelfed anmelden? → Liste der „sub“ (Konto-Nummern = Kennung in Pixelfed, user_oidc_mappings.oidc_id). Gleiche Prüfung
 * wie bei jeder Anmeldung (Recht pixelfed.access, aktiv, nicht gebannt, nicht abgelaufen). Nur lesen – für den Abgleich „ghostnode pixelfed sync“.
 */
function oidc_pixelfed_allowed_subs(): array {
    $app = ['req_perm' => OIDC_SERVICE_APPS['pixelfed'][2]];   // fest pixelfed.access – auch ohne angelegte App gleich streng
    $subs = [];
    foreach (site_db()->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if (!$u || user_expired($u) || !oidc_user_allowed($app, $u)) continue;
        $subs[] = (string)(int)$u['id'];
    }
    return $subs;
}
/**
 * Konten, die in Pixelfed SOFORT gesperrt werden (auch über die Grenze von 25 Sperren je Abgleich): gesperrt (active = 0), gebannt oder
 * abgelaufen – unabhängig vom Recht. → Liste der „sub“. Nur lesen.
 */
function oidc_pixelfed_blocked_subs(): array {
    $out = [];
    foreach (site_db()->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if (!$u) continue;
        if ((isset($u['active']) && !(int)$u['active']) || oidc_user_banned((int)$u['id']) || (function_exists('user_expired') && user_expired($u))) $out[] = (string)(int)$u['id'];
    }
    return $out;
}
/** Gehört dieser API-Schlüssel (Bearer-Token) zur Pixelfed-Dienst-App? (Token aus dem OIDC-Austausch dieser App) */
function oidc_pixelfed_key(array $key): bool {
    $cid = setting('pixelfed_oidc_client', '');
    if ($cid === '' || empty($key['id'])) return false;
    $st = site_db()->prepare('SELECT a.client_id, a.user_id FROM oauth_grants g JOIN oauth_apps a ON a.id = g.app_id WHERE g.key_id = ?');
    $st->execute([(int)$key['id']]);
    $a = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $a && (int)$a['user_id'] === 0 && hash_equals($cid, (string)$a['client_id']);
}
/**
 * Zusatz für /oauth/userinfo, nur für die Pixelfed-App: Pixelfed legt Konten mit der E-Mail aus userinfo an (Pflichtfeld, eindeutig).
 * Nie die private Adresse: immer die feste Postfach-Adresse u<ID>@<Domain des Postfachs> (inbox_address – genau die Domain, unter der das
 * Mail-System u<ID> zustellt: Einstellung „inbox_domain“, sonst post.<Host der Webseite>). Pixelfed prüft die Adresse mit „email:…,dns“ –
 * darum nur, wenn die Domain einen MX-, A- oder AAAA-Eintrag hat (Voraussetzung, server/ROOTSERVER.md); sonst keine E-Mail (Pixelfed legt
 * dann kein Konto an). Vorher noch einmal: Recht, aktiv, nicht gebannt. Andere Apps bekommen hier nichts.
 * $dns(Domain) → bool zum Austauschen in Tests.
 */
function oidc_pixelfed_email(int $uid, ?callable $dns = null): string {
    $addr = oidc_internal_email($uid);
    if ($addr === '') return '';
    $dom = substr($addr, strpos($addr, '@') + 1);
    $dns = $dns ?? fn(string $d) => checkdnsrr($d, 'MX') || checkdnsrr($d, 'A') || checkdnsrr($d, 'AAAA');
    return $dns($dom) ? $addr : '';
}
function oidc_pixelfed_userinfo_extra(array $key, array $user, ?callable $dns = null): array {
    try {
        if (!oidc_pixelfed_key($key)) return [];
        $u = user_load((int)$user['id']);
        if (!$u || !oidc_user_allowed(['req_perm' => OIDC_SERVICE_APPS['pixelfed'][2]], $u)) return [];
        $m = oidc_pixelfed_email((int)$u['id'], $dns);
        if ($m === '') { error_log('oidc_pixelfed: Postfach-Domain ohne MX/A-Eintrag – Pixelfed bekommt keine E-Mail'); return []; }
        return ['email' => $m, 'email_verified' => true];
    } catch (Throwable $e) { error_log('oidc_pixelfed_userinfo_extra: ' . $e->getMessage()); return []; }
}
/** 🔞 Darkroom-App (Tor-Prüfung dr_deny_reason: Recht darkroom.access bei Sperre „hart“) – legt nur ghostnode-root.sh über tools/darkroom-oidc.php an */
function oidc_darkroom_client(string $redirect, bool $rotate = false): array { return oidc_service_client('darkroom', $redirect, $rotate); }
function oidc_darkroom_client_remove(): bool { return oidc_service_client_remove('darkroom'); }
/**
 * Wer darf gerade ein Konto im Darkroom haben? → „sub“-Liste. Gleiche Prüfung wie das Tor (dr_deny_reason), aber ohne Not-Aus/Wartung –
 * die schalten die ganze Instanz ab (Wache), nicht einzelne Konten. Nur lesen – für „ghostnode darkroom sync“.
 */
function oidc_darkroom_allowed_subs(): array {
    require_once __DIR__ . '/darkroom.php';
    $subs = [];
    foreach (site_db()->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if ($u && dr_deny_reason($u, true) === '') $subs[] = (string)(int)$u['id'];
    }
    return $subs;
}
/** Konten, die im Darkroom SOFORT gesperrt werden: gesperrt, gebannt, abgelaufen oder ohne Verified 18+ (ein Fehler beim Prüfen zählt mit) */
function oidc_darkroom_blocked_subs(): array {
    require_once __DIR__ . '/darkroom.php';
    $out = [];
    foreach (site_db()->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if (!$u) continue;
        if (in_array(dr_deny_reason($u, true), ['gesperrt', 'abgelaufen', 'gebannt', 'alter', 'fehler'], true)) $out[] = (string)(int)$u['id'];
    }
    return $out;
}
/** 💬 GhostChat-App (Synapse, Recht chat.access) – legt nur ghostnode-root.sh über tools/matrix-oidc.php an; Startseite = Element Web (chat.<domain>) */
function oidc_matrix_client(string $redirect, string $homepage, bool $rotate = false): array { return oidc_service_client('matrix', $redirect, $rotate, null, $homepage); }
function oidc_matrix_client_remove(): bool { return oidc_service_client_remove('matrix'); }
/**
 * Wer darf gerade ein Konto im Dienst $svc haben? → „sub“-Liste (Konto-Nummern). Gleiche Prüfung wie bei jeder Anmeldung (Recht der App,
 * aktiv, nicht gebannt, nicht abgelaufen). Nur lesen – für die Abgleiche des Root-Scripts (z. B. „ghostnode matrix sync“).
 */
function oidc_service_allowed_subs(string $svc): array {
    if (!isset(OIDC_SERVICE_APPS[$svc])) throw new InvalidArgumentException('Unbekannter Dienst: ' . $svc);
    $app = ['req_perm' => OIDC_SERVICE_APPS[$svc][2]];   // festes Recht – auch ohne angelegte App gleich streng
    $subs = [];
    foreach (site_db()->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if (!$u || user_expired($u) || !oidc_user_allowed($app, $u)) continue;
        $subs[] = (string)(int)$u['id'];
    }
    return $subs;
}
/** Konten, die SOFORT gesperrt werden (gesperrt, gebannt, abgelaufen – unabhängig vom Recht) – gleiche Liste wie bei Pixelfed */
function oidc_service_blocked_subs(): array { return oidc_pixelfed_blocked_subs(); }
/** Gehört dieser API-Schlüssel (Bearer-Token) zur Dienst-App $svc? (Token aus dem OIDC-Austausch dieser App) */
function oidc_service_key(string $svc, array $key): bool {
    $cid = isset(OIDC_SERVICE_APPS[$svc]) ? setting(OIDC_SERVICE_APPS[$svc][1], '') : '';
    if ($cid === '' || empty($key['id'])) return false;
    $st = site_db()->prepare('SELECT a.client_id, a.user_id FROM oauth_grants g JOIN oauth_apps a ON a.id = g.app_id WHERE g.key_id = ?');
    $st->execute([(int)$key['id']]);
    $a = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $a && (int)$a['user_id'] === 0 && hash_equals($cid, (string)$a['client_id']);
}
/** /oauth/userinfo-Zusatz nur für die Darkroom-App: E-Mail (Pflicht in Pixelfed) wie bei Pixelfed – nur, wenn das Konto JETZT durchs Tor dürfte */
function oidc_darkroom_userinfo_extra(array $key, array $user, ?callable $dns = null): array {
    try {
        if (!oidc_service_key('darkroom', $key)) return [];
        $u = user_load((int)$user['id']);
        if (!$u || !oidc_user_allowed(['req_perm' => OIDC_SERVICE_APPS['darkroom'][2]], $u)) return [];
        $m = oidc_pixelfed_email((int)$u['id'], $dns);
        if ($m === '') { error_log('oidc_darkroom: Postfach-Domain ohne MX/A-Eintrag – Darkroom bekommt keine E-Mail'); return []; }
        return ['email' => $m, 'email_verified' => true];
    } catch (Throwable $e) { error_log('oidc_darkroom_userinfo_extra: ' . $e->getMessage()); return []; }
}
/** /oauth/userinfo-Zusatz für GhostSocials: dieselbe interne Adresse wie im id_token – nur, wenn das Konto sich JETZT anmelden dürfte */
function oidc_ghostsozials_userinfo_extra(array $key, array $user): array {
    try {
        if (!oidc_service_key('ghostsozials', $key)) return [];
        $u = user_load((int)$user['id']);
        if (!$u || !oidc_user_allowed(['req_perm' => OIDC_SERVICE_APPS['ghostsozials'][2]], $u)) return [];
        return oidc_email_claims(['user_id' => 0, 'client_id' => setting('ghostsozials_oidc_client', '')], $u);
    } catch (Throwable $e) { error_log('oidc_ghostsozials_userinfo_extra: ' . $e->getMessage()); return []; }
}
/** Not-Aus der Webseite (Panik-Schalter, gleiche Einstellung wie Agent und Bot) – Pixelfed geht dann in Wartung (ghostnode pixelfed wache) */
function oidc_site_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }
/** Angabe „expires_in“ der Token-Antwort: Roundcube hält seine Sitzung genau so lange (kein refresh_token) – dort 12 h, sonst 10 min */
function oidc_expires_in(array $app): int {
    $rc = setting('roundcube_oidc_client', '');
    return $rc !== '' && (int)($app['user_id'] ?? -1) === 0 && hash_equals($rc, (string)($app['client_id'] ?? '')) ? OIDC_WEBMAIL_TTL : OIDC_TTL;
}
/**
 * GhostSocials-App (Recht social.access, PLAN §8): strenger als andere Dienst-Apps – Authorization Code NUR mit PKCE (S256), state (≥ 16 Zeichen) und
 * nonce, Weiterleitung muss ausdrücklich angegeben werden und exakt der eingetragenen entsprechen, nur Identität (openid/profile), keine API-Rechte.
 * Gilt bei authorize (oa_check_request) UND beim Token-Austausch (Code ohne Challenge wird nie eingelöst).
 */
function oidc_ghostsozials_client(string $redirect, bool $rotate = false): array { return oidc_service_client('ghostsozials', $redirect, $rotate); }
function oidc_ghostsozials_client_remove(): bool { return oidc_service_client_remove('ghostsozials'); }
function oidc_is_ghostsozials(array $app): bool {
    $c = setting('ghostsozials_oidc_client', '');
    return $c !== '' && (int)($app['user_id'] ?? -1) === 0 && hash_equals($c, (string)($app['client_id'] ?? ''));
}
/** wirft InvalidArgumentException, wenn die authorize-Anfrage für die GhostSocials-App nicht streng genug ist */
function oidc_hardened_check(array $app, array $q): void {
    if (!oidc_is_ghostsozials($app)) return;
    if ((string)($q['redirect_uri'] ?? '') === '') throw new InvalidArgumentException('redirect_uri fehlt.');
    if (strlen((string)($q['state'] ?? '')) < 16) throw new InvalidArgumentException('state fehlt oder ist zu kurz.');
    if (trim((string)($q['nonce'] ?? '')) === '' || !in_array('openid', preg_split('/[\s,+]+/', (string)($q['scope'] ?? '')), true)) throw new InvalidArgumentException('OIDC mit nonce ist Pflicht.');
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', (string)($q['code_challenge'] ?? '')) || (string)($q['code_challenge_method'] ?? '') !== 'S256') throw new InvalidArgumentException('PKCE (S256) ist Pflicht.');
    if (preg_split('/[\s,+]+/', trim((string)($q['scope'] ?? ''))) !== array_values(array_intersect(preg_split('/[\s,+]+/', trim((string)($q['scope'] ?? ''))), OIDC_SCOPES))) throw new InvalidArgumentException('Nur die Bereiche openid, profile, email.');
}
/** Mastodon-App (Recht social.access) */
function oidc_mastodon_client(string $redirect, bool $rotate = false): array { return oidc_service_client('mastodon', $redirect, $rotate); }
function oidc_mastodon_client_remove(): bool { return oidc_service_client_remove('mastodon'); }

// ---------------------------------------------------------------- Nahtlose Anmeldung (SSO) für die eigenen Dienst-Apps
// Eigene Umsetzung nach OpenID Connect Core 1.0, Abschnitt 3.1.2.1 (Parameter „prompt“) und 3.1.2.6 (Fehler login_required,
// consent_required, interaction_required) – nur die Spezifikation gelesen, kein fremder Code.
/**
 * Ist das eine eigene Dienst-App (Gameserver-Panel, Mastodon)? Nur Apps ohne Besitzer-Konto (user_id 0), deren client_id in der
 * Einstellung einer OIDC_SERVICE_APPS steht – die legt allein ghostnode-root.sh an. Diese Apps brauchen keine Zustimmungs-Seite.
 */
function oidc_first_party(array $app): bool {
    if ((int)($app['user_id'] ?? -1) !== 0 || (string)($app['client_id'] ?? '') === '') return false;
    foreach (OIDC_SERVICE_APPS as $s) if (setting($s[1], '') === $app['client_id']) return true;
    return false;
}
/** „prompt“ einer authorize-Anfrage → Liste (none, login, consent, select_account); none zusammen mit anderen Werten ist ungültig */
function oidc_prompt(array $q): array {
    $p = array_values(array_unique(array_filter(preg_split('/\s+/', trim((string)($q['prompt'] ?? ''))) ?: [])));
    $p = array_values(array_intersect($p, ['none', 'login', 'consent', 'select_account']));
    if (in_array('none', $p, true) && count($p) > 1) throw new InvalidArgumentException('prompt=none darf nicht mit anderen Werten kombiniert werden.');
    return $p;
}
/** prompt=login: erfüllt, wenn die Anmeldung NACH der erzwungenen Abmeldung stattfand (Marke „oa_relogin“ in der Sitzung) */
function oidc_login_fresh(): bool {
    $mark = $_SESSION['oa_relogin'] ?? null;
    return $mark !== null && (int)($_SESSION['auth']['since'] ?? 0) >= (int)$mark;
}
