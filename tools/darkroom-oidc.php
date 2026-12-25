<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Darkroom (zweite Pixelfed-Instanz, 18+) ↔ Webseite – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite; Block
 * „gn-darkroom“, server/module/68-darkroom.sh). Gleiche Befehle wie tools/pixelfed-oidc.php, aber App „darkroom“ mit Recht darkroom.access:
 *   php tools/darkroom-oidc.php ensure --url=https://darkroom.example.org [--rotate]
 *       OIDC-App „🔞 GhostNode-Darkroom“ anlegen/prüfen: Recht darkroom.access, genau eine Weiterleitung …/auth/oidc/callback. Anmelden darf
 *       nur, wer JETZT auch durch das Tor dürfte (dr_deny_reason: Verified 18+, kein Not-Aus …) – siehe oidc_user_allowed.
 *       Ausgabe (JSON, nur stdout): {"client_id": "gnc_…", "secret": "gns_…" | "", "created": bool}
 *   php tools/darkroom-oidc.php remove     App löschen (alle Anmeldungen widerrufen) + alle Tor-Sitzungen beenden + Sperre zurück auf „hart“
 *   php tools/darkroom-oidc.php liste      {"v":1,"ok":true,"subs":[…],"gesperrt":[…]} – „gesperrt“ = gesperrt/gebannt/abgelaufen ODER ohne
 *       Verified 18+ (sofort gesperrt, ohne Grenze je Lauf); Not-Aus zählt hier nicht (der schaltet die ganze Instanz ab)
 *   php tools/darkroom-oidc.php zustand    {"v":1,"panik":bool,"wartung":bool,"sperre":"hart|weich"} – Not-Aus/Wartung der Webseite (ghostnode darkroom wache)
 *   php tools/darkroom-oidc.php strip-meldungen  (stdin: {reports,files,gone,sealed,geloescht,reopened}) → {"v":1,"ok":true,"halten":[…],"nie":[…],"quelle":[…],
 *       "loeschen":[…],"beweis":[…],"freigegeben":[…]} – Meldungen aus GhostStrip aufnehmen und sagen, was mit gemeldeten Beiträgen zu tun ist (gwf_strip_lists)
 *   php tools/darkroom-oidc.php strip-liste  {"v":1,"ok":true,"on":bool,"subs":[…]} – 🔞 GhostStrip: Konten mit Freigabe (strip_optin), die gerade ein
 *       Darkroom-Konto haben dürften; GhostStrip aus/Not-Aus/Wartung → on=false, keine (inc/modules/strip.php strip_export_subs)
 *   php tools/darkroom-oidc.php sperre [--modus=hart|weich]
 *       {"v":1,"sperre":"hart|weich","geaendert":bool} – Sperre lesen bzw. setzen (ghostnode darkroom install|update --sperre=…, ghostnode darkroom
 *       sperre …). Setzen nur hier als root-Werkzeug (Kommandozeile) oder durch die Besitzerin in der Zentrale; Audit-Log als „ghostnode-root“.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';
require_once __DIR__ . '/../inc/modules/darkroom.php';

/** nur https://host (ohne Pfad, Abfrage, Port, Zugangsdaten) */
function drt_clean_url(string $u): string {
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
        $url = drt_clean_url((string)($opt['url'] ?? ''));
        if ($url === '') throw new InvalidArgumentException('--url=https://darkroom.<domain> fehlt oder ist ungültig.');
        $r = oidc_darkroom_client($url . '/auth/oidc/callback', isset($opt['rotate']));
        oidc_key();
        echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'liste') {
        echo json_encode(['v' => 1, 'ok' => true, 'subs' => oidc_darkroom_allowed_subs(), 'gesperrt' => oidc_darkroom_blocked_subs(),
            'besitzerin' => roles_owner_id() > 0 ? [(string)roles_owner_id()] : []]), "\n";
        exit(0);
    }
    if ($cmd === 'zustand') {
        echo json_encode(['v' => 1, 'panik' => oidc_site_panic(), 'wartung' => setting('maintenance', '0') === '1', 'sperre' => dr_sperre()]), "\n";
        exit(0);
    }
    if ($cmd === 'strip-liste') {   // 🔞 GhostStrip-Export (Root, 68-darkroom.sh): Konten mit Freigabe, die gerade ein Darkroom-Konto haben dürften
        require_once __DIR__ . '/../inc/modules/strip.php';
        $r = strip_export_subs();
        echo json_encode(['v' => 1, 'ok' => true, 'on' => $r['on'], 'subs' => $r['subs'], 'ansicht' => setting('gwf_on', '0') === '1']), "\n";
        exit(0);
    }
    if ($cmd === 'strip-meldungen') {   // 🔞 Meldungen aus GhostStrip (Root, 68-darkroom.sh, JSON-Liste über stdin) → Antwort: Beiträge, die aufbewahrt werden
        require_once __DIR__ . '/../inc/modules/gwfmod.php';
        $in = json_decode((string)stream_get_contents(STDIN, 8388608), true, 6);
        if (!is_array($in)) throw new InvalidArgumentException('Liste nicht lesbar.');
        echo json_encode(['v' => 1, 'ok' => true] + gwf_strip_inbound($in)), "\n";
        exit(0);
    }
    if ($cmd === 'sperre') {
        $ch = false;
        if (isset($opt['modus'])) $ch = dr_sperre_set((string)$opt['modus'], ['id' => null, 'username' => 'ghostnode-root'], 'Root-Script (ghostnode darkroom)');
        echo json_encode(['v' => 1, 'sperre' => dr_sperre(), 'geaendert' => $ch]), "\n";
        exit(0);
    }
    if ($cmd === 'remove') {
        $removed = oidc_darkroom_client_remove();
        dr_revoke_all();
        dr_sperre_set('hart', ['id' => null, 'username' => 'ghostnode-root'], 'Root-Script (ghostnode darkroom remove)');   // neu einrichten = wieder Standard hart
        echo json_encode(['removed' => $removed]), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/darkroom-oidc.php ensure --url=https://darkroom.<domain> [--rotate] | remove | liste | zustand | strip-liste | strip-meldungen | sperre [--modus=hart|weich]\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
