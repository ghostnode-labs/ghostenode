<?php
/**
 * Mastodon ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite):
 *   php tools/mastodon-oidc.php ensure --url=https://social.example.org [--rotate]
 *       legt die OIDC-App „🐘 GhostNode-Mastodon“ an (oder prüft sie), Recht social.access, Weiterleitung
 *       https://social.<domain>/auth/auth/openid_connect/callback (Mastodon: OmniAuth OpenID Connect).
 *       Ausgabe (JSON, nur stdout → das Root-Script schreibt das Geheimnis nach /etc/ghostnode/mastodon.env, nie ins Protokoll):
 *       {"client_id": "gnc_…", "secret": "gns_…" | "", "created": true|false}
 *   php tools/mastodon-oidc.php remove     App löschen (alle Mastodon-Anmeldungen über GhostNode widerrufen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';

/** nur https://host (ohne Pfad, Abfrage, Zugangsdaten) */
function mstdn_clean_url(string $u): string {
    $u = rtrim(trim($u), '/');
    if ($u === '' || strlen($u) > 200) return '';
    $p = parse_url($u);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['path']) || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
    return preg_match('/^[a-z0-9.-]+$/i', $p['host']) ? 'https://' . strtolower($p['host']) : '';
}

$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
try {
    if ($cmd === 'ensure') {
        $url = mstdn_clean_url((string)($opt['url'] ?? ''));
        if ($url === '') throw new InvalidArgumentException('--url=https://social.<domain> fehlt oder ist ungültig.');
        $r = oidc_mastodon_client($url . '/auth/auth/openid_connect/callback', isset($opt['rotate']));
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'remove') {
        echo json_encode(['removed' => oidc_mastodon_client_remove()]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/mastodon-oidc.php ensure --url=https://social.<domain> [--rotate] | remove\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
