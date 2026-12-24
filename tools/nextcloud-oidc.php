<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Nextcloud ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite; Block „gn-nextcloud“, server/module/61-nextcloud.sh):
 *   php tools/nextcloud-oidc.php ensure --url=https://cloud.example.org [--rotate]
 *       legt die OIDC-App „☁️ GhostNode-GhostCloud (Nextcloud)“ an (oder prüft sie): Recht cloud.access, genau eine Weiterleitung
 *       https://cloud.<domain>/apps/user_oidc/code (Route login#code der App user_oidc). Keine Vorgabe für Rollen – wer Nextcloud nutzen darf,
 *       entscheidet allein die Rollen-Verwaltung (Recht „cloud.access“).
 *       Ausgabe (JSON, nur stdout → das Root-Script schreibt das Geheimnis nach /etc/ghostnode/nextcloud.env, 0600, und gibt es an
 *       Nextcloud nur über eine Umgebungsvariable weiter – nie ins Protokoll, nie auf den Bildschirm): {"client_id": "gnc_…", "secret": "gns_…" | "", "created": bool}
 *   php tools/nextcloud-oidc.php remove     App löschen (alle Anmeldungen über GhostID widerrufen); die Daten in Nextcloud bleiben
 *   php tools/nextcloud-oidc.php liste      nur lesen: wer darf sich gerade anmelden? {"v":1,"ok":true,"subs":["12",…]} – „sub“ = Konto-Nummer
 *       (= Kennung in Nextcloud). Gleiche Prüfung wie bei jeder Anmeldung (oidc_user_allowed: Recht cloud.access, aktiv, nicht gebannt, ggf. 2FA)
 *       plus nicht abgelaufen. Der Abgleich im Root-Script (ghostnode nextcloud sync, alle 10 min) deaktiviert damit Nextcloud-Konten ohne Zugang.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';

/** nur https://host (ohne Pfad, Abfrage, Port, Zugangsdaten) */
function nc_clean_url(string $u): string {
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
        $url = nc_clean_url((string)($opt['url'] ?? ''));
        if ($url === '') throw new InvalidArgumentException('--url=https://cloud.<domain> fehlt oder ist ungültig.');
        $r = oidc_nextcloud_client($url . '/apps/user_oidc/code', isset($opt['rotate']));
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'liste') {
        echo json_encode(['v' => 1, 'ok' => true, 'subs' => oidc_nextcloud_allowed_subs()]), "\n";
        exit(0);
    }
    if ($cmd === 'office') {   // GhostDocs (Collabora) in Leiste, Widget und Status zeigen: --url=https://docs.<domain> | --aus
        $url = isset($opt['aus']) ? '' : nc_clean_url((string)($opt['url'] ?? ''));
        if (!isset($opt['aus']) && $url === '') throw new InvalidArgumentException('--url=https://docs.<domain> fehlt oder ist ungültig (oder --aus).');
        set_setting('ghostdocs_url', $url === '' ? '' : $url . '/');
        echo json_encode(['ok' => true, 'url' => $url]), "\n";
        exit(0);
    }
    if ($cmd === 'remove') {
        echo json_encode(['removed' => oidc_nextcloud_client_remove()]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/nextcloud-oidc.php ensure --url=https://cloud.<domain> [--rotate] | office --url=https://docs.<domain>|--aus | remove | liste\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
