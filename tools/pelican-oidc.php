<?php
/**
 * Gameserver-Panel (Pelican) ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite):
 *   php tools/pelican-oidc.php ensure --panel-url=https://panel.example.org [--rotate]
 *       legt die OIDC-App „Gameserver-Panel“ an (oder prüft sie), setzt die Panel-Adresse für Widget + Admin.
 *       Ausgabe (JSON, nur stdout → das Root-Script schreibt das Geheimnis nach /etc/ghostnode, nie ins Protokoll):
 *       {"client_id": "gnc_…", "secret": "gns_…" | "", "created": true|false}
 *   php tools/pelican-oidc.php remove     App löschen (alle Panel-Anmeldungen widerrufen), Panel-Adresse leeren
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';
require_once __DIR__ . '/../inc/modules/pelican.php';

$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
try {
    if ($cmd === 'ensure') {
        $url = pel_clean_url((string)($opt['panel-url'] ?? ''));
        if ($url === '' || strpos($url, 'https://') !== 0) throw new InvalidArgumentException('--panel-url=https://… fehlt oder ist ungültig.');
        $r = oidc_pelican_client($url . '/auth/oauth/callback/ghostnode', isset($opt['rotate']));
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        set_setting('pelican_url', $url);
        echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'remove') {
        $had = oidc_pelican_client_remove();
        set_setting('pelican_url', '');
        echo json_encode(['removed' => $had]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/pelican-oidc.php ensure --panel-url=https://panel.<domain> [--rotate] | remove\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
