<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔒 Sperre nach Leerlauf – JSON-Schnittstelle für assets/js/lock.js (Regeln in inc/core/twofa_lock.php). Immer erreichbar, auch gesperrt.
 *   GET  ?a=state       {applies, locked, left, idle} – zählt NICHT als Aktivität
 *   POST ?a=ping        Aktivität auf der offenen Seite (Tastatur, Maus …) – verlängert nur, solange nicht gesperrt
 *   POST ?a=lock        jetzt sperren
 *   POST ?a=pk_options  Passkey-Bestätigung (userVerification = required) – nur gesperrt
 *   POST ?a=pk_finish   {credential} → entsperrt (UV-Flag Pflicht)
 *   POST ?a=pw          {password, code} → entsperrt (nur, wenn die 2FA-Stufe es erlaubt; nie auf Stufe „passkey“)
 * POST nur von der eigenen Seite (Herkunft + CSRF-Token).
 */
require_once __DIR__ . '/inc/core/pages.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function sp_out(array $d, int $code = 200): void {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$a = (string)($_GET['a'] ?? 'state');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post && !same_origin_request()) {
    audit('Anfrage abgelehnt', (request_origin_state() === false ? 'Fremde Herkunft' : 'CSRF-Token fehlt/falsch') . ' · sperre.php', 'security');
    sp_out(['error' => 'Anfrage abgelehnt – bitte die Seite neu laden.'], 403);
}
$me = current_user();
if (!$me) sp_out(['in' => false, 'applies' => false, 'locked' => false]);
$state = fn() => ['in' => true] + twofa_lock_eval($me);
if ($a === 'state') sp_out($state());
if (!$post) sp_out(['error' => 'Nur per POST.'], 405);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true, 16);
if (!is_array($in)) $in = $_POST;

try {
    switch ($a) {
        case 'ping':
            sp_out(['in' => true] + twofa_lock_eval($me, true));
        case 'lock':
            twofa_lock_now($me);
            sp_out($state());
        case 'pk_options':
        case 'pk_finish':
            $st = twofa_lock_eval($me);
            if (!$st['locked']) sp_out($state());
            $full = user_load((int)$me['id']);
            if (!twofa_lock_methods($full)['passkey']) sp_out(['error' => 'Für dein Konto ist kein Passkey eingetragen.'], 400);
            if (($t = twofa_lock_throttle($full, true)) !== '') sp_out(['error' => $t], 429);
            if ($a === 'pk_options') sp_out(['options' => webauthn_login_options('uvstep', (int)$full['id'])]);
            try {
                [$u, $row] = webauthn_login_finish('uvstep', is_array($in['credential'] ?? null) ? $in['credential'] : [], (int)$full['id']);   // UV-Flag Pflicht
            } catch (PkError $e) {
                twofa_lock_fail($full, 'Passkey: ' . $e->getMessage());
                sp_out(['error' => $e->getMessage()], 400);
            }
            twofa_lock_unlock_passkey($u, $row);
            sp_out(['ok' => true] + $state());
        case 'pw':
            if (!twofa_lock_eval($me)['locked']) sp_out($state());
            try { twofa_lock_unlock_password($me, (string)($in['password'] ?? ''), (string)($in['code'] ?? '')); }
            catch (InvalidArgumentException $e) { sp_out(['error' => $e->getMessage()], str_contains($e->getMessage(), 'warten') ? 429 : 403); }
            sp_out(['ok' => true] + $state());
    }
    sp_out(['error' => 'Unbekannte Aktion.'], 404);
} catch (PkError $e) {
    sp_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('sperre.php: ' . $e->getMessage());
    sp_out(['error' => 'Interner Fehler – bitte später noch einmal versuchen.'], 500);
}
