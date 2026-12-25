<?php
/**
 * GhostPad (CryptPad) ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite):
 *   php tools/docs-oidc.php ensure --url=https://cdocs.example.org [--rotate] [--office=0|1] [--quota-mb=N] [--alt-host=docs.example.org|]
 *       legt die OIDC-App „📝 GhostNode-GhostPad (CryptPad)“ an (oder prüft sie): Recht docs.access, genau eine Weiterleitung
 *       https://<adresse>/ssoauth (Callback des offiziellen SSO-Plugins cryptpad/sso, sso-utils.js: httpUnsafeOrigin + '/ssoauth').
 *       Beim ersten Lauf bekommt die Standardrolle „Mitglied“ einmalig docs.access (inc/modules/docs.php, docs_access_seed).
 *       Ausgabe (JSON, nur stdout → das Root-Script schreibt das Geheimnis nach /etc/ghostnode/docs.env und in CryptPads sso.js, beide 0600,
 *       nie ins Protokoll, nie auf den Bildschirm): {"client_id": "gnc_…", "secret": "gns_…" | "", "created": true|false, "seeded": true|false}
 *   php tools/docs-oidc.php remove     App löschen (alle Anmeldungen über GhostID widerrufen); die Daten in CryptPad bleiben
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/docs.php';

/** nur https://host (ohne Pfad, Abfrage, Port, Zugangsdaten) */
function docs_clean_url(string $u): string {
    $u = rtrim(trim($u), '/');
    if ($u === '' || strlen($u) > 200) return '';
    $p = parse_url($u);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['path']) || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
    return preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/i', $p['host']) ? 'https://' . strtolower($p['host']) : '';
}

$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
try {
    if ($cmd === 'ensure') {
        $url = docs_clean_url((string)($opt['url'] ?? ''));
        if ($url === '') throw new InvalidArgumentException('--url=https://cdocs.<domain> fehlt oder ist ungültig.');
        $r = oidc_docs_client($url . '/ssoauth', isset($opt['rotate']), $url . '/');
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        $r['seeded'] = docs_access_seed();
        if (isset($opt['alt-host'])) {   // frühere Adresse nach „ghostnode docs umziehen“ (leer = keine)
            $alt = $opt['alt-host'] === '' || $opt['alt-host'] === '1' ? '' : docs_clean_url('https://' . $opt['alt-host']);
            set_setting('docs_alt_host', (string)parse_url($alt, PHP_URL_HOST));
        }
        if (isset($opt['office'])) set_setting('docs_office', $opt['office'] === '1' ? '1' : '0');
        if (isset($opt['quota-mb']) && preg_match('/^[0-9]{1,7}$/', $opt['quota-mb'])) set_setting('docs_quota_mb', (string)(int)$opt['quota-mb']);
        echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'remove') {
        $had = oidc_docs_client_remove();
        set_setting('docs_office', '0');
        set_setting('docs_alt_host', '');
        echo json_encode(['removed' => $had]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/docs-oidc.php ensure --url=https://cdocs.<domain> [--rotate] [--office=0|1] [--quota-mb=N] [--alt-host=H] | remove\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
