<?php
/**
 * 🔗 OpenID Connect auf „Mit GhostNode anmelden“ (oauth.php) – für Apps, die nur OIDC sprechen (z. B. das Pelican-Gameserver-Panel
 * mit dem offiziellen Plugin „Generic OIDC Providers“). Ergänzt den bestehenden OAuth-Code-Ablauf, ändert ihn nicht:
 *   /.well-known/openid-configuration   Metadaten (Rewrite in .htaccess → oauth.php?r=oidc)
 *   /oauth/authorize|token|userinfo|jwks Endpunkte ohne „?“ im Pfad (OIDC-Bibliotheken hängen ihre Parameter mit „?“ an)
 *   id_token: RS256, Schlüssel in data/keys (einmal erzeugt, nie im Git), öffentlicher Teil unter /oauth/jwks.
 * Scopes: openid (Pflicht), profile (Name), email (E-Mail – sonst eine Ersatzadresse „u<ID>@users.ghostnode.invalid“).
 * Apps können ein Recht verlangen (oauth_apps.req_perm, z. B. „panel.access“) – ohne dieses Recht keine Anmeldung.
 */
require_once __DIR__ . '/oauth.php';

const OIDC_SCOPES = ['openid', 'profile', 'email'];
const OIDC_TTL = 600;
/** feste Kennung der Panel-App (Einstellung „pelican_oidc_client“ zeigt auf die client_id) */
const OIDC_PELICAN_NAME = '🎮 GhostNode-Gameserver-Panel';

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
        'claims_supported' => ['sub', 'iss', 'aud', 'exp', 'iat', 'nonce', 'name', 'nickname', 'preferred_username', 'email'],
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

/** E-Mail für das id_token: eigene (falls gesetzt und gültig), sonst eine nicht zustellbare Ersatzadresse (.invalid, RFC 2606) */
function oidc_email(array $u): string {
    $m = trim((string)($u['email'] ?? ''));
    return filter_var($m, FILTER_VALIDATE_EMAIL) ? $m : 'u' . (int)$u['id'] . '@users.ghostnode.invalid';
}

/** signiertes id_token (RS256) */
function oidc_id_token(array $app, array $u, array $o, ?int $now = null): string {
    $now = $now ?? time();
    $c = ['iss' => oidc_base(), 'sub' => (string)$u['id'], 'aud' => $app['client_id'], 'iat' => $now, 'exp' => $now + OIDC_TTL, 'auth_time' => $now];
    if (($o['n'] ?? '') !== '') $c['nonce'] = $o['n'];
    if (in_array('profile', $o['s'], true)) {
        $c['preferred_username'] = $c['nickname'] = (string)$u['username'];
        $c['name'] = ($u['display_name'] ?? '') !== '' ? (string)$u['display_name'] : (string)$u['username'];
    }
    if (in_array('email', $o['s'], true)) $c['email'] = oidc_email($u);
    $jwk = oidc_jwk();
    $head = oidc_b64u(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $jwk['kid']]));
    $body = oidc_b64u(json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    if (!openssl_sign($head . '.' . $body, $sig, openssl_pkey_get_private(oidc_key()), OPENSSL_ALGO_SHA256)) throw new RuntimeException('id_token konnte nicht signiert werden.');
    return $head . '.' . $body . '.' . oidc_b64u($sig);
}

/** Darf dieses Konto sich bei der App anmelden? (Recht der App, z. B. panel.access – bei jeder Anmeldung neu geprüft) */
function oidc_user_allowed(array $app, ?array $u): bool {
    $perm = (string)($app['req_perm'] ?? '');
    if ($perm === '') return true;
    if (!$u) return false;
    $perms = $u['permissions'] ?? wa_permissions($u);
    if (!in_array($perm, $perms, true)) return false;
    // Apps mit eigenem Recht (z. B. Gameserver-Panel) umgehen per SSO deren eigene Zwei-Faktor-Abfrage –
    // darum muss das Konto auf der Webseite Zwei-Faktor eingerichtet haben.
    return (string)($u['totp_secret'] ?? '') !== '';
}

// ---------------------------------------------------------------- Panel-App (vom Root-Script angelegt)
/**
 * Panel-App anlegen oder prüfen (idempotent). Gehört keinem Konto (user_id 0), vertraulich (Geheimnis nur als Hash), Recht panel.access.
 * → ['client_id' => …, 'secret' => neues Geheimnis oder '' (unverändert), 'created' => bool]
 * Ein neues Geheimnis gibt es nur beim Anlegen oder mit $rotate (z. B. wenn die Datei auf dem Server fehlt).
 */
function oidc_pelican_client(string $redirect, bool $rotate = false, string $perm = 'panel.access'): array {
    oidc_schema();
    if (!isset(PERMISSIONS[$perm])) throw new InvalidArgumentException('Unbekanntes Recht: ' . $perm);
    $red = oa_clean_redirects($redirect);
    if (count($red) !== 1 || strpos($red[0], 'https://') !== 0) throw new InvalidArgumentException('Weiterleitung muss genau eine https-Adresse sein.');
    $db = site_db();
    $app = null;
    $cid = setting('pelican_oidc_client', '');
    if ($cid !== '') $app = oa_app_by_client($cid);
    $secret = '';
    if (!$app) {
        $cid = 'gnc_' . bin2hex(random_bytes(12));
        $secret = 'gns_' . bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created, req_perm) VALUES (0, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([OIDC_PELICAN_NAME, $cid, hash('sha256', $secret), json_encode($red, JSON_UNESCAPED_SLASHES), preg_replace('#^(https://[^/]+).*$#', '$1', $red[0]), time(), $perm]);
        set_setting('pelican_oidc_client', $cid);
        audit('OAuth-App angelegt', OIDC_PELICAN_NAME . ' (' . $cid . ')', 'security', ['id' => null, 'username' => 'ghostnode-root']);
        return ['client_id' => $cid, 'secret' => $secret, 'created' => true];
    }
    $sets = ['redirects = ?', 'req_perm = ?', 'name = ?']; $vals = [json_encode($red, JSON_UNESCAPED_SLASHES), $perm, OIDC_PELICAN_NAME];
    if ($rotate) { $secret = 'gns_' . bin2hex(random_bytes(24)); $sets[] = 'secret_hash = ?'; $vals[] = hash('sha256', $secret); }
    $vals[] = (int)$app['id'];
    $db->prepare('UPDATE oauth_apps SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    if ($rotate) audit('OAuth-App: neues Geheimnis', OIDC_PELICAN_NAME . ' (' . $cid . ')', 'security', ['id' => null, 'username' => 'ghostnode-root']);
    return ['client_id' => $cid, 'secret' => $secret, 'created' => false];
}
/** Panel-App entfernen (ghostnode pelican remove) – widerruft alle Anmeldungen */
function oidc_pelican_client_remove(): bool {
    oidc_schema();
    $cid = setting('pelican_oidc_client', '');
    $app = $cid !== '' ? oa_app_by_client($cid) : null;
    if ($app) {
        $db = site_db();
        $g = $db->prepare('SELECT key_id FROM oauth_grants WHERE app_id = ?'); $g->execute([(int)$app['id']]);
        foreach ($g->fetchAll(PDO::FETCH_COLUMN) as $kid) $db->prepare('DELETE FROM api_keys WHERE id = ?')->execute([(int)$kid]);
        foreach (['oauth_grants', 'oauth_codes'] as $t) $db->prepare("DELETE FROM $t WHERE app_id = ?")->execute([(int)$app['id']]);
        $db->prepare('DELETE FROM oauth_apps WHERE id = ?')->execute([(int)$app['id']]);
    }
    set_setting('pelican_oidc_client', '');
    return (bool)$app;
}
