<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🛡 GhostVPN – Kommandozeile für den Root-Server (nur CLI, nie über den Browser). Aufruf über ghostnode-root.sh (Block „gn-vpn“) als Web-Benutzer:
 *   php tools/vpn.php status                    Modus, Wand, Notfallcode vorhanden? (eine Zeile je Wert, KEY=WERT)
 *   php tools/vpn.php schutz aus|hinweis|pflicht Modus setzen (root = Vertrauen, ohne Rückfrage; Audit + Mail an die Besitzerin)
 *   php tools/vpn.php wand aus [STUNDEN]        Wand für N Stunden aus (Standard: Notfall-Dauer der Einstellung) · wand an
 *   php tools/vpn.php notfallcode               neuen Einmal-Notfallcode erzeugen (nur hier sichtbar; gespeichert nur als SHA-256)
 *   php tools/vpn.php konto NAME                Konto für ein neues Gerät prüfen → „ID<TAB>NAME<TAB>ART“ (besitzerin|rootadmin|superadmin)
 *   php tools/vpn.php entzogen                  öffentliche Schlüssel entzogener Geräte (eine Zeile je Schlüssel) – für „ghostnode vpn sync“
 *   php tools/vpn.php protokoll WAS TEXT        Audit + Mail für „Gerät angelegt|Gerät entfernt“ (vom Root-Script, ohne Schlüssel)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once __DIR__ . '/../inc/core/common.php';
require_once __DIR__ . '/../inc/core/auth.php';
require_once __DIR__ . '/../inc/core/roles.php';
require_once __DIR__ . '/../inc/core/webauthn.php';
require_once __DIR__ . '/../inc/modules/ghostvpn.php';

$args = array_slice($argv, 1);
$cmd = (string)($args[0] ?? 'status');
$out = function (string $s) { fwrite(STDOUT, $s . "\n"); };
$fail = function (string $s) { fwrite(STDERR, "✖ $s\n"); exit(1); };
try {
    switch ($cmd) {
        case 'status':
            $until = vpn_wand_until();
            $out('MODUS=' . vpn_mode());
            $out('WIRKT=' . vpn_mode_effective());
            $out('WAND_AUS_BIS=' . $until . ($until ? ' (' . date('d.m.Y H:i', $until) . ')' : ''));
            $out('NOTFALL_STUNDEN=' . vpn_wand_hours());
            $out('NOTFALLCODE=' . (vpn_notfallcode_active() ? 'vorhanden' : 'keiner'));
            $rv = vpn_revoked(); $out('ENTZOGEN=' . ($rv === null ? 'nicht lesbar' : count($rv)));
            $out('NGINX_NACHWEIS=' . (vpn_front_ready() ? 'bereit' : 'fehlt (ghostnode update ausführen – bis dahin zählt kein Gerät)'));
            break;
        case 'schutz':
            $m = (string)($args[1] ?? '');
            if (!isset(VPN_MODES[$m])) $fail('Aufruf: schutz aus|hinweis|pflicht');
            vpn_console_mode($m);
            $out('Modus: ' . VPN_MODES[$m]);
            break;
        case 'wand':
            $w = (string)($args[1] ?? '');
            if ($w === 'an') { vpn_wand_on(null, 'Konsole (root)'); vpn_mail_owner('GhostVPN: Wand über die Konsole wieder an', 'Auf der Konsole (root) wurde die VPN-Wand wieder eingeschaltet.'); $out('Wand an.'); break; }
            if ($w !== 'aus') $fail('Aufruf: wand aus [STUNDEN] | wand an');
            $h = (string)($args[2] ?? '');
            if ($h !== '' && !ctype_digit($h)) $fail('Stunden: ganze Zahl 1–' . VPN_WAND_STD_MAX);
            $until = vpn_console_wand_off($h === '' ? vpn_wand_hours() : (int)$h);
            $out('Wand aus bis ' . date('d.m.Y H:i', $until) . (vpn_mode() !== 'pflicht' ? ' (Hinweis: Modus ist „' . VPN_MODES[vpn_mode()] . '“ – die Wand wirkt ohnehin nicht)' : ''));
            break;
        case 'notfallcode':
            $out(vpn_notfallcode_new());
            break;
        case 'konto':
            [$id, $name, $art] = vpn_konto_for_peer((string)($args[1] ?? ''));
            $out($id . "\t" . $name . "\t" . $art);
            break;
        case 'protokoll':   // vom Root-Script: „Gerät angelegt|Gerät entfernt“ + Angaben (ohne Schlüssel) → Audit + Mail an die Besitzerin
            $what = (string)($args[1] ?? ''); $detail = mb_substr(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string)($args[2] ?? '')), 0, 200);
            if (!in_array($what, ['Gerät angelegt', 'Gerät entfernt'], true)) $fail('Aufruf: protokoll „Gerät angelegt|Gerät entfernt“ TEXT');
            vpn_log('GhostVPN: ' . $what, null, 'root · ' . $detail);
            vpn_mail_owner('GhostVPN: ' . $what, 'Auf dem Server (root): ' . $what . ' – ' . $detail . '.');
            $out('ok');
            break;
        case 'entzogen':
            foreach (vpn_revoked_pubs() as $p) $out($p);
            break;
        default:
            $fail('Unbekannt: ' . $cmd . ' (status | schutz … | wand aus|an | notfallcode | konto NAME | entzogen)');
    }
} catch (VpnError $e) { $fail($e->getMessage()); }
catch (Throwable $e) { $fail('Fehler: ' . $e->getMessage()); }
