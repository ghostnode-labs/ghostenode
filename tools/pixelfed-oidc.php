<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📸 Pixelfed ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite; Block „gn-pixelfed“, server/module/66-pixelfed.sh):
 *   php tools/pixelfed-oidc.php ensure --url=https://pixel.example.org [--rotate]
 *       legt die OIDC-App „📸 GhostNode-Bilder (Pixelfed)“ an (oder prüft sie): Recht pixelfed.access, genau eine Weiterleitung
 *       https://pixel.<domain>/auth/oidc/callback (Route RemoteOidcController@handleCallback von Pixelfed v0.15.2). Keine Vorgabe für Rollen –
 *       wer Pixelfed nutzen darf, entscheidet allein die Rollen-Verwaltung (Recht „pixelfed.access“, vergibt die Besitzerin).
 *       Ausgabe (JSON, nur stdout → das Root-Script schreibt das Geheimnis nach /etc/ghostnode/pixelfed.env und in die .env von Pixelfed,
 *       nie ins Protokoll, nie auf den Bildschirm): {"client_id": "gnc_…", "secret": "gns_…" | "", "created": bool}
 *   php tools/pixelfed-oidc.php remove     App löschen (alle Anmeldungen über GhostNode widerrufen); die Daten in Pixelfed bleiben
 *   php tools/pixelfed-oidc.php liste      nur lesen: wer darf sich gerade anmelden? {"v":1,"ok":true,"subs":["12",…],"gesperrt":["7",…]} – „sub“ = Konto-Nummer;
 *       „gesperrt“ = gesperrte/gebannte/abgelaufene Konten (werden in Pixelfed sofort gesperrt, ohne die Grenze von 25 je Lauf)
 *       (= Kennung in Pixelfed). Der Abgleich im Root-Script (ghostnode pixelfed sync, alle 10 min) deaktiviert damit Konten ohne Zugang.
 *   php tools/pixelfed-oidc.php zustand    nur lesen: {"v":1,"panik":bool,"wartung":bool} – Not-Aus der Webseite (ghostnode pixelfed wache,
 *       jede Minute: Not-Aus an → Pixelfed in Wartung + Föderation pausiert)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';

/** nur https://host (ohne Pfad, Abfrage, Port, Zugangsdaten) */
function pxf_clean_url(string $u): string {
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
        $url = pxf_clean_url((string)($opt['url'] ?? ''));
        if ($url === '') throw new InvalidArgumentException('--url=https://pixel.<domain> fehlt oder ist ungültig.');
        $r = oidc_pixelfed_client($url . '/auth/oidc/callback', isset($opt['rotate']));
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'liste') {
        echo json_encode(['v' => 1, 'ok' => true, 'subs' => oidc_pixelfed_allowed_subs(), 'gesperrt' => oidc_pixelfed_blocked_subs()]), "\n";
        exit(0);
    }
    if ($cmd === 'zustand') {
        echo json_encode(['v' => 1, 'panik' => oidc_site_panic(), 'wartung' => setting('maintenance', '0') === '1']), "\n";
        exit(0);
    }
    if ($cmd === 'remove') {
        echo json_encode(['removed' => oidc_pixelfed_client_remove()]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/pixelfed-oidc.php ensure --url=https://pixel.<domain> [--rotate] | remove | liste | zustand\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
