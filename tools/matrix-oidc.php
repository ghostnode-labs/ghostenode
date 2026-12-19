<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 💬 GhostChat (Matrix/Synapse) ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite; Block „gn-matrix“,
 * server/module/71-matrix.sh):
 *   php tools/matrix-oidc.php ensure --url=https://matrix.example.org --web=https://chat.example.org [--foederation=0|1] [--rotate]
 *       legt die OIDC-App „💬 GhostChat (Matrix)“ an (oder prüft sie): Recht chat.access, genau eine Weiterleitung
 *       https://matrix.<domain>/_synapse/client/oidc/callback (Synapse: OIDC-Rückruf unter public_baseurl), Startseite = Element Web.
 *       Merkt sich Homeserver-Adresse und Föderation (Einstellungen „matrix_host“, „matrix_federation“) für /.well-known/matrix/* der
 *       Hauptdomain (matrixwk.php, inc/modules/matrix.php). Ausgabe (JSON, nur stdout → das Root-Script schreibt das Geheimnis nach
 *       /etc/ghostnode/matrix.env und in die Synapse-Einstellungen, nie ins Protokoll, nie auf den Bildschirm):
 *       {"client_id": "gnc_…", "secret": "gns_…" | "", "created": bool}
 *   php tools/matrix-oidc.php remove     App löschen (alle Anmeldungen über GhostID widerrufen), .well-known aus; Daten in Synapse bleiben
 *   php tools/matrix-oidc.php liste      nur lesen: {"v":1,"ok":true,"subs":["12",…],"gesperrt":["7",…]} – wer darf gerade chatten (Recht
 *       chat.access, aktiv, nicht gebannt, nicht abgelaufen) / wer wird sofort gesperrt (gesperrt, gebannt, abgelaufen). „sub“ = Konto-Nummer.
 *       Dazu "ersteller":["12",…] – wer davon Räume/Spaces anlegen darf (Recht chat.create, mx_creator_subs) → Erlaubt-Liste des Synapse-Moduls.
 *   php tools/matrix-oidc.php zustand    nur lesen: {"v":1,"panik":bool,"wartung":bool} – Not-Aus der Webseite (ghostnode matrix wache)
 *   php tools/matrix-oidc.php strip-plan     🔞 GhostStrip Chat (inc/modules/chat18.php ch18_plan): wer eingeladen wird, wer Moderation bekommt,
 *       Sperre (Not-Aus → bleibt bis zur Freigabe durch die Besitzerin), gewünschte Räume – für „ghostnode matrix strip sync“ (jede Minute)
 *   php tools/matrix-oidc.php strip-melden   Bericht des Abgleichs als JSON auf stdin (höchstens 256 KB) → {"v":1,"ok":true,"rooms":n}
 *   php tools/matrix-oidc.php erweiterungen --an=0|1 [--servername=D --lokal=http://127.0.0.1:PORT --web=https://chat.D --seite=https://D]   🧩 GhostExtensions
 *       (eigener Integrations-Manager, inc/modules/ghostext.php): an/aus + Matrix-Servername, lokale Synapse-Adresse (nur 127.0.0.1, für
 *       openid/userinfo) Element-Adresse (CORS/Einbetten) und Adresse der Webseite (dort liegt der Dienst). Ausgabe {"v":1,"an":bool}
 *   php tools/matrix-oidc.php bruecke-pruefen !RAUM …   🔗 nur lesen: {"v":1,"erlaubt":{"!RAUM":bool,…}} – darf eine Brücke (Discord/Telegram,
 *       Block „gn-matrixbruecke“) diesen Raum benutzen? = mx_bridge_allowed (nie 🔞-Räume/-Space, ungültige IDs und Fehler → false). Höchstens 200 IDs.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';
require_once __DIR__ . '/../inc/modules/matrix.php';
require_once __DIR__ . '/../inc/modules/chat18.php';

$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
try {
    if ($cmd === 'ensure') {
        $url = mx_clean_url((string)($opt['url'] ?? ''));
        $web = mx_clean_url((string)($opt['web'] ?? ''));
        if ($url === '' || $web === '') throw new InvalidArgumentException('--url=https://matrix.<domain> und --web=https://chat.<domain> fehlen oder sind ungültig.');
        $fed = (string)($opt['foederation'] ?? '0');
        if (!in_array($fed, ['0', '1'], true)) throw new InvalidArgumentException('--foederation=0|1');
        $r = oidc_matrix_client($url . '/_synapse/client/oidc/callback', $web . '/', isset($opt['rotate']));
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        set_setting('matrix_host', substr($url, 8));
        set_setting('matrix_federation', $fed);
        echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'liste') {
        $subs = oidc_service_allowed_subs('matrix');
        echo json_encode(['v' => 1, 'ok' => true, 'subs' => $subs, 'gesperrt' => oidc_service_blocked_subs(), 'ersteller' => mx_creator_subs($subs)]), "\n";
        exit(0);
    }
    if ($cmd === 'zustand') {
        echo json_encode(['v' => 1, 'panik' => oidc_site_panic(), 'wartung' => setting('maintenance', '0') === '1']), "\n";
        exit(0);
    }
    if ($cmd === 'strip-plan') {
        echo json_encode(ch18_plan(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    if ($cmd === 'strip-melden') {
        $in = json_decode((string)stream_get_contents(STDIN, 262144), true, 8);
        if (!is_array($in)) throw new InvalidArgumentException('Bericht: kein gültiges JSON.');
        echo json_encode(['v' => 1, 'ok' => true, 'rooms' => ch18_report($in)]), "\n";
        exit(0);
    }
    if ($cmd === 'bruecke-pruefen') {
        $ids = array_slice(array_values(array_filter(array_slice($argv, 2), 'is_string')), 0, 200);
        $out = [];
        foreach ($ids as $id) $out[$id] = mx_bridge_allowed($id);   // fail closed: Fehler → false
        echo json_encode(['v' => 1, 'erlaubt' => (object)$out], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    if ($cmd === 'erweiterungen') {
        $an = (string)($opt['an'] ?? '');
        if (!in_array($an, ['0', '1'], true)) throw new InvalidArgumentException('--an=0|1');
        if ($an === '1') {
            $sn = strtolower((string)($opt['servername'] ?? ''));
            $lok = (string)($opt['lokal'] ?? '');
            $web = mx_clean_url((string)($opt['web'] ?? ''));
            $seite = mx_clean_url((string)($opt['seite'] ?? ''));
            if (!preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $sn) || strlen($sn) > 200) throw new InvalidArgumentException('--servername=<domain> fehlt oder ist ungültig.');
            if (!preg_match('#^http://127\.0\.0\.1:[1-9][0-9]{1,4}$#', $lok)) throw new InvalidArgumentException('--lokal=http://127.0.0.1:PORT fehlt oder ist ungültig.');
            if ($web === '' || $seite === '') throw new InvalidArgumentException('--web=https://chat.<domain> und --seite=https://<domain> fehlen oder sind ungültig.');
            set_setting('matrix_server_name', $sn); set_setting('matrix_local_url', $lok); set_setting('matrix_web', $web); set_setting('matrix_ext_site', $seite);
        }
        set_setting('matrix_ext', $an);
        echo json_encode(['v' => 1, 'an' => $an === '1']), "\n";
        exit(0);
    }
    if ($cmd === 'remove') {
        $r = oidc_matrix_client_remove();
        set_setting('matrix_host', '');
        set_setting('matrix_federation', '0');
        set_setting('matrix_ext', '0');
        echo json_encode(['removed' => $r]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/matrix-oidc.php ensure --url=https://matrix.<domain> --web=https://chat.<domain> [--foederation=0|1] [--rotate] | remove | liste | zustand | strip-plan | strip-melden | erweiterungen --an=0|1 … | bruecke-pruefen !RAUM …\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
