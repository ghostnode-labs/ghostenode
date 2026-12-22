<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: Schnittstelle des verschlüsselten Browser-Chats – NUR auf der eigenen Chat-Adresse (gcc_host(), sonst 404).
 *   POST gchatapi.php?a=<aktion>   JSON (album_put: multipart mit Datei „ct“)   Kopf „X-CSRF-Token“ + Origin der Chat-Adresse
 * Aktionen: GCC_WEB_ACTS (inc/modules/gcchat.php), die der verschlüsselten Räume/Alben (enc_…, album_… – dieselben wie community.php),
 *   GCC_ROOM_ACTS (Server- und Kanal-Liste, nur lesen; Feld e2e = 1 für die 🔒-Kanäle) und logout (nur die Sitzung dieser Adresse).
 * Fehler: {error, code?, retry?}; retry = gleich oder nach Anmeldung noch einmal. Der Server sieht nie Klartext, Schlüssel oder Passwörter.
 */
require_once __DIR__ . '/inc/core/jsonguard.php'; json_guard();
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/gcchat.php';
require_once __DIR__ . '/inc/modules/gchat_tor.php';   // Anmeldung auf dieser Adresse (gcc_tor_session)
require_once __DIR__ . '/inc/modules/gchooks.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Content-Type: application/json; charset=utf-8');

function gca_out(array $o, int $code = 200): void { json_guard_clean(); http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE); exit; }
function gca_err(int $code, string $message, string $key = '', array $extra = []): void {
    gca_out(['error' => $message] + ($key !== '' ? ['code' => $key] : []) + ($code === 401 || $code === 429 || $code >= 500 ? ['retry' => true] : []) + $extra, $code);
}

// Auf jeder anderen Adresse gibt es diese Schnittstelle nicht
if (gcc_host() === '' || strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== gcc_host()) gca_err(404, 'Nicht gefunden.');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') gca_err(405, 'Nur POST.');

try {
    $a = is_string($_GET['a'] ?? null) ? $_GET['a'] : '';
    $pack = gch_prefix($a);
    $pack = $pack === 'enc_' || $pack === 'album_' ? $pack : '';
    if (!auth_configured()) gca_err(404, 'Nicht gefunden.');
    ip_block_check();
    $always = $a === 'backup_del';   // die eigene Sicherung lässt sich immer löschen (auch bei abgeschaltetem Dienst, Sperre, Wartung)
    if (!gcc_enabled() && !$always && $a !== 'logout') gca_err(503, 'Der Browser-Chat ist noch nicht freigeschaltet.', 'off');
    if (!gcc_origin_ok()) gca_err(403, 'Anfrage abgelehnt (fremde Herkunft).', 'csrf');
    $s = gcc_session();
    $user = $s['user'] ?? null;
    if (!$user) gca_err(401, 'Bitte anmelden.', 'locked');
    $given = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ((string)$s['csrf'] === '' || !hash_equals((string)$s['csrf'], $given)) gca_err(403, 'Anfrage abgelehnt – bitte die Seite neu laden.', 'csrf');
    if ($a === 'logout') {   // nur die Sitzung dieser Adresse beenden (die Webseite bleibt angemeldet) – geht immer
        gct_session_delete((string)($_COOKIE[GCC_COOKIE] ?? ''));
        header('Set-Cookie: ' . gct_cookie_header('out'), false);   // Merker statt Löschen: neu hinein nur auf Klick
        gca_out(['ok' => true]);
    }
    if (!empty($user['must_change_pw']) && empty($user['preview'])) gca_err(403, 'Bitte zuerst dein Passwort ändern.', 'forbidden');
    if (!$always) {
        if (site_settings()['maintenance'] && !in_array('admin.access', (array)($user['permissions'] ?? []), true)) gca_err(503, (string)site_settings()['maintenance_message'], 'maintenance');
        if (empty($user['_gct']) && function_exists('twofa_guard') && ($why = twofa_guard($user, 'community.use', 'gchat')) !== '') gca_err(403, $why, 'forbidden');
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $uid = (int)$user['id'];
    [$bucket, $perMin] = GC_RATE[$pack] ?? ['gcc', GCC_REQ_PER_MIN];
    if (nw_rate_over($bucket . '|' . $uid, $perMin)) gca_err(429, 'Zu viele Anfragen – kurz warten.', 'rate');

    $multi = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0;
    if ($multi) { $in = $_POST; unset($in['_files']); if ($_FILES) $in['_files'] = $_FILES; }
    else {
        $in = json_decode((string)file_get_contents('php://input', false, null, 0, GCC_BODY_MAX[$a] ?? 1048576), true);
        if (!is_array($in)) gca_err(400, 'JSON erwartet.', 'format');
        unset($in['_files']);
    }

    if ($always) {
        $vid = '';
        try { $vid = gid_linked_vid($uid); } catch (Throwable $e) { /* Löschen geht trotzdem */ }
        if (!empty($user['preview'])) gca_err(403, 'Nicht während „Ansicht als Rolle“.', 'preview');
        gca_out(gcc_backup_del(ch_db(), $uid, $vid !== '' ? $vid : 'gn_' . $uid, $in));
    }
    $acc = gcc_who($user, $s['fresh']);
    if ($a === 'album_get' && nx_panic_on()) gca_err(503, 'Not-Aus: Bilder und Sprachnachrichten sind gerade gesperrt.', 'panic');   // wie blob_get
    if ($pack !== '' || in_array($a, GCC_ROOM_ACTS, true)) {   // verschlüsselte Räume und Alben (und die Kanal-Liste dazu): dieselbe Weiche wie community.php
        // ohne laufende VRChat-Verbindung wäre man hier eine andere Kennung als im Chat
        if (!$acc['_web']['linked']) gca_err(403, 'Melde dich auf der Webseite neu mit VRChat an (Dashboard → VRC Nexus).', 'need_vrc');
        $r = gid_action($user, $a, $in);
        if (isset($r['__bin'])) { json_guard_clean(); gch_send_bin((array)$r['__bin']); exit; }
        gca_out($r);
    }
    $r = gcc_web_action($acc, $a, $in);
    if (isset($r['__blob'])) { json_guard_clean(); gch_send_bin(['application/octet-stream', $r['__blob']]); exit; }
    // „Kein Gerät“ für eine andere Person ausdrücklich nennen (Vertrag: NODEV)
    if ($a === 'devices' && !$r['devices'] && strtolower((string)($in['uid'] ?? '')) !== $acc['vrc_id']) $r['code'] = 'NODEV';
    gca_out(nx_out_public($r));
} catch (CcError $e) {
    gca_err($e->status, $e->getMessage(), $e->key, $e->extra);
} catch (WaError $e) {
    gca_err((int)$e->status, $e->getMessage(), $e->status === 429 ? 'rate' : '');
} catch (NcError | NxError $e) {
    gca_err(400, gid_msg($e->getMessage()));
} catch (Throwable $e) {
    error_log('gchatapi: ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());   // ohne Inhalte
    gca_err(500, 'Serverfehler.');
}
