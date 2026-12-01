<?php
/**
 * 📱 Mail-Programme/Webmail ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite):
 *   php tools/mailprog.php set --programme=0|1 [--webmail=https://mail.<domain>|--webmail=]   Einstellungen „mailprog_on“ / „webmail_url“
 *   php tools/mailprog.php export        „adresse ids m|p|r“ je Zeile (Zustell-Karte, Postfach-Liste, Absender-Karte – keine Namen, keine Inhalte)
 *   php tools/mailprog.php status        an/aus, Zahl der App-Passwörter (keine Inhalte, keine Hashes)
 *   php tools/mailprog.php oidc ensure --url=https://mail.<domain> [--rotate]
 *       legt die OIDC-App „🌐 GhostNode-Webmail“ an (Recht mail.webmail, Weiterleitung <url>/index.php/login/oauth – so erwartet es
 *       Roundcube). Ausgabe (JSON, nur stdout → das Root-Script schreibt das Geheimnis nach /etc/ghostnode/roundcube.env, nie ins Protokoll):
 *       {"client_id": "gnc_…", "secret": "gns_…" | "", "created": true|false, "issuer": "https://…"}
 *   php tools/mailprog.php oidc remove   App löschen (alle Webmail-Anmeldungen widerrufen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';
require_once __DIR__ . '/../inc/modules/mailprog.php';

/** nur https://host (ohne Pfad, Abfrage, Zugangsdaten, Port) */
function mp_cli_url(string $u): string {
    $u = rtrim(trim($u), '/');
    if ($u === '' || strlen($u) > 200) return '';
    $p = parse_url($u);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['path']) || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
    return preg_match('/^[a-z0-9.-]+$/i', $p['host']) ? 'https://' . strtolower($p['host']) : '';
}

$cmd = $argv[1] ?? '';
$sub = $cmd === 'oidc' ? ($argv[2] ?? '') : '';
$opt = [];
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
try {
    if ($cmd === 'set') {
        if (isset($opt['programme'])) {
            if (!in_array($opt['programme'], ['0', '1'], true)) throw new InvalidArgumentException('--programme=0|1');
            set_setting('mailprog_on', $opt['programme']);
        }
        if (array_key_exists('webmail', $opt)) {
            $w = $opt['webmail'] === '' ? '' : mp_cli_url($opt['webmail']);
            if ($opt['webmail'] !== '' && $w === '') throw new InvalidArgumentException('--webmail=https://mail.<domain> ist ungültig.');
            set_setting('webmail_url', $w);
        }
        echo 'mailprog_on=' . setting('mailprog_on', '0') . "\nwebmail_url=" . (setting('webmail_url', '') ?: '-') . "\n";
        exit(0);
    }
    if ($cmd === 'export') {
        foreach (mp_export() as $l) echo $l, "\n";
        if (random_int(1, 30) === 1) mp_cleanup();
        exit(0);
    }
    if ($cmd === 'status') {
        $db = site_db();
        $n = (int)$db->query("SELECT COUNT(*) FROM mail_app_pw WHERE kind = 'app' AND revoked_at IS NULL")->fetchColumn();
        $k = (int)$db->query("SELECT COUNT(DISTINCT user_id) FROM mail_app_pw WHERE kind = 'app' AND revoked_at IS NULL")->fetchColumn();
        echo 'programme=' . (mp_enabled() ? 'an' : 'aus') . "\nhost=" . (mp_host() ?: '-') . "\napp_passwoerter=$n\nkonten=$k\nwebmail=" . (mp_webmail_url() ?: '-') . "\n";
        exit(0);
    }
    if ($cmd === 'oidc' && $sub === 'ensure') {
        $url = mp_cli_url((string)($opt['url'] ?? ''));
        if ($url === '') throw new InvalidArgumentException('--url=https://mail.<domain> fehlt oder ist ungültig.');
        $r = oidc_service_client('roundcube', $url . '/index.php/login/oauth', isset($opt['rotate']));
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        echo json_encode($r + ['issuer' => oidc_base()], JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'oidc' && $sub === 'remove') {
        echo json_encode(['removed' => oidc_service_client_remove('roundcube')]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/mailprog.php set --programme=0|1 [--webmail=URL] | export | status | oidc ensure --url=https://mail.<domain> [--rotate] | oidc remove\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
