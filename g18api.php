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
 *   E3 (Ghost18Profil, Tor + Einwilligung „Ghost18Profil“): GET act=g18k_state | g18k_legacy; POST act=g18k_key_put (pub) | g18k_match_put (entries)
 *        | g18k_share_put (peer, kind, data – nur Chiffretext) | g18k_share_del (peer, kind – Widerruf, geht immer)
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
        // ---------- E3: Ghost18Profil – Schlüssel, Freigaben (nur Chiffretext), Abgleich-Kopie (inc/modules/ghost18share.php) ----------
        case 'g18k_state':   // eigener Schlüssel, bekannte + freigegebene Personen, an mich geteilte Blöcke (Tor + Einwilligung „Ghost18Profil“)
            if (($why = g18s_reason($me)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            $k = g18s_key_row((int)$me['id']);
            g18api_out(200, ['ok' => true, 'uid' => (int)$me['id'], 'pp' => g18s_pp_me($me), 'key' => $k ? ['pub' => $k['pub'], 'fp' => $k['fp']] : null,
                'peers' => array_values(g18s_peers($me)), 'shared' => g18s_shared_with($me), 'mine' => g18s_my_shares((int)$me['id']), 'panic' => nx_panic_on()]);
        case 'g18k_legacy':  // eigener alter 18+-Steckbrief im neuen Format (nur Positivliste)
            if (($why = g18s_reason($me)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            g18api_out(200, ['ok' => true, 'items' => (object)g18s_legacy_kinks($me)]);
        case 'g18k_key_put':
            if ($method !== 'POST') g18api_out(405, ['ok' => false]);
            if (($why = g18s_reason($me)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            g18api_out(200, ['ok' => true] + g18s_key_put($me, (string)($_POST['pub'] ?? '')));
        case 'g18k_match_put':
            if ($method !== 'POST') g18api_out(405, ['ok' => false]);
            if (($why = g18s_reason($me)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            $in = json_decode((string)($_POST['entries'] ?? '{}'), true);
            g18api_out(200, ['ok' => true, 'count' => g18s_match_put($me, is_array($in) ? $in : [])]);
        case 'g18k_share_put':
            if ($method !== 'POST') g18api_out(405, ['ok' => false]);
            if (($why = g18s_reason($me)) !== '') g18api_out(403, ['ok' => false, 'why' => $why, 'error' => g18_reason_text($why)]);
            g18s_share_put($me, (int)($_POST['peer'] ?? 0), (string)($_POST['kind'] ?? ''), (string)($_POST['data'] ?? ''));
            g18api_out(200, ['ok' => true]);
        case 'g18k_share_del':   // Widerruf – geht immer (nur eigene Freigaben)
            if ($method !== 'POST') g18api_out(405, ['ok' => false]);
            $kd = (string)($_POST['kind'] ?? '');
            if ($kd !== '' && !in_array($kd, G18S_KINDS, true)) throw new G18Error('Unbekannte Art.');
            g18api_out(200, ['ok' => true, 'deleted' => g18s_share_del($me, (int)($_POST['peer'] ?? 0), $kd)]);
        default:
            g18api_out(400, ['ok' => false, 'error' => 'Unbekannte Aktion.']);
    }
} catch (G18Error $e) {
    g18api_out(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('ghost18 api: ' . $e->getMessage());
    g18api_out(500, ['ok' => false, 'error' => 'Interner Fehler.']);
}
