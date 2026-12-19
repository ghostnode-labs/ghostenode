<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 – Schnittstelle des Tresors (E2) für die eigene Seite (assets/js/g18-vault.js). Logik: inc/modules/ghost18vault.php.
 * Nur Chiffretext – der Server sieht nie Klartext, Passwort oder Schlüssel.
 *   GET  act=ping                 Tor noch offen? (Seite sperrt den Tresor und leert die Ansicht, sobald nicht – z. B. bei Not-Aus)
 *   GET  act=get&kind=<bereich>   eigener Block + Version (Tor + Einwilligung des Bereichs); ohne Block ggf. ein anderer eigener Block zum Passwort-Abgleich
 *   GET  act=toys_beat&s=<bereich> E4 Herzschlag der Spielzeug-Seiten (≤ 5 s): Tor + Einwilligung + kein Not-Aus (auch nicht für die Besitzerin),
 *                                 Höchststärke der Zentrale, Einwilligungen – bei „nein“ stoppt der Treiber im Browser alles (Totmann)
 *   POST act=g18v_put             kind, base (Version, auf der die Änderung beruht), data (Base64-Block), device – Konflikt → 409 + aktueller Block
 *   POST act=g18v_del             kind (leer = alle eigenen Blöcke) – geht immer (auch bei Not-Aus / ohne Opt-in), nur für sich selbst
 *   POST act=g18v_export          Download aller eigenen Blöcke (Chiffretext) als JSON – nur mit offenem Tor
 * Jede Anfrage: angemeldet + CSRF-Token der Sitzung (auch GET, Kopf „X-CSRF-Token“) + eigene Herkunft; jede Antwort: no-store, noindex, strenge CSP.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/ghost18.php';

ip_block_check();
g18_headers();
auth_require_setup();
g18_headers();
$me = current_user();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

function g18api_out(int $code, array $j): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!$me) g18api_out(403, ['ok' => false, 'why' => 'login', 'error' => g18_reason_text('login')]);
if ($method === 'POST') guard_post();   // angemeldet + CSRF + Herkunft + 2FA-Regeln, sonst 403
elseif ($method === 'GET') { if (!same_origin_request() || !csrf_valid()) g18api_out(403, ['ok' => false, 'why' => 'csrf', 'error' => 'Anfrage abgelehnt – bitte die Seite neu laden.']); }
else g18api_out(405, ['ok' => false, 'error' => 'Methode nicht erlaubt.']);

$act = (string)($method === 'POST' ? ($_POST['act'] ?? '') : ($_GET['act'] ?? ''));
$kind = (string)($method === 'POST' ? ($_POST['kind'] ?? '') : ($_GET['kind'] ?? ''));
try {
    switch ($act) {
        case 'ping':
            $why = g18_gate($me);
            g18api_out($why === '' ? 200 : 403, ['ok' => $why === '', 'why' => $why]);
        case 'toys_beat':
            [$code, $j] = g18t_beat($me, (string)($_GET['s'] ?? ''));
            g18api_out($code, $j);
        case 'get':
            if (($why = g18v_reason($me, $kind)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            $r = g18v_get($me, $kind);
            g18api_out(200, ['ok' => true] + $r + ($r['data'] === '' ? ['probe' => g18v_probe($me, $kind)] : []));
        case 'g18v_put':
            if ($method !== 'POST') g18api_out(405, ['ok' => false]);
            if (($why = g18v_reason($me, $kind)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            $r = g18v_put($me, $kind, (int)($_POST['base'] ?? -1), (string)($_POST['data'] ?? ''), (string)($_POST['device'] ?? G18_DEVICE_WEB));
            g18api_out($r['ok'] ? 200 : 409, $r + ['kind' => $kind]);
        case 'g18v_del':
            if ($method !== 'POST') g18api_out(405, ['ok' => false]);
            if ($kind !== '' && !g18v_kind_ok($kind)) throw new G18Error('Unbekannter Bereich.');
            $n = g18v_delete($me, $kind === '' ? [] : [$kind]);
            g18api_out(200, ['ok' => true, 'deleted' => $n]);
        case 'g18v_export':
            if ($method !== 'POST') g18api_out(405, ['ok' => false]);
            if (($why = g18_gate($me)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            $j = json_encode(g18v_export($me), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="ghostnode-tresor-' . gmdate('Y-m-d', g18_now()) . '.json"');
            echo $j;
            exit;
        default:
            g18api_out(400, ['ok' => false, 'error' => 'Unbekannte Aktion.']);
    }
} catch (G18Error $e) {
    g18api_out(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('ghost18 api: ' . $e->getMessage());
    g18api_out(500, ['ok' => false, 'error' => 'Interner Fehler.']);
}
