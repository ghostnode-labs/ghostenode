<?php
/**
 * Lizenzen 2.0 – Schnittstelle für VRC Nexus (JSON, ohne Sitzung/Cookies).
 * <title>Nexus-Lizenzen</title>
 *   POST nexuslic.php?a=revoked                     → {"ids":[…]}                 (öffentlich: gesperrte Schlüssel-IDs)
 *   POST nexuslic.php?a=check   {"token","version"} → {"valid":bool,"reason":"…"}
 *   POST nexuslic.php?a=sync    {"key","entries"}   → {"count":n,"revoked":[…]}   (nur Besitzerin, mit eigenem kurzlebigen Schlüssel; 8.4: entries[].token zur Zustellung)
 *   POST nexuslic.php?a=mine    {"token"}           → {"keys":[{"id","token","tags","exp"}]}  (8.4: Nexus-Konto-Token; NUR Schlüssel der eigenen VRChat-ID, nie gesperrt/Moderator)
 *   POST nexuslic.php?a=serverkey                   → {"pub","configured","pinned","server_cert","server_cert_revoked"}  (9.0: öffentlicher Server-Schlüssel + Zertifikat der Besitzerin – nie der geheime)
 *   a=revoked liefert seit 9.0 zusätzlich server_cert / server_cert_revoked (Apps holen das alle 6 h mit der Sperrliste);
 *   a=sync nimmt von der Besitzerin server_cert (NXS1, mit dem Besitzer-Schlüssel unterschrieben) bzw. server_cert_revoked:true (Zurückziehen) an.
 */
require_once __DIR__ . '/inc/core/jsonguard.php'; json_guard();
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/nexuslic.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$out = function (array $o, int $code = 200) { json_guard_clean(); http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(['error' => 'Nur POST.'], 405);
$a = (string)($_GET['a'] ?? '');
if (nw_rate_over('lic|' . client_ip(), $a === 'sync' ? 20 : 120) || ($a === 'mine' && nw_rate_over('licm|' . client_ip(), 30))) $out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 2 * 1048576), true);
if (!is_array($in)) $in = [];
try {
    if ($a === 'revoked') $out(['ids' => nl_revoked(), 'at' => time()] + nl_cert_public());
    if ($a === 'check') $out(nl_check((string)($in['token'] ?? ''), (string)($in['version'] ?? '')));
    if ($a === 'sync') $out(nl_sync((string)($in['key'] ?? ''), is_array($in['entries'] ?? null) ? $in['entries'] : [], $in));
    if ($a === 'mine') $out(nl_mine((string)($in['token'] ?? '')));
    if ($a === 'serverkey') $out(['pub' => nw_server_pub(), 'configured' => nl_can_sign(), 'pinned' => nl_server_pinned(), 'at' => time()] + nl_cert_public());
    $out(['error' => 'Unbekannte Aktion.'], 400);
} catch (NxError $e) {
    $out(['error' => $e->getMessage()], 401);
} catch (NwError $e) {
    $out(['error' => $e->getMessage()], 403);
} catch (Throwable $e) {
    error_log('nexuslic: ' . $e->getMessage());
    $out(['error' => 'Serverfehler.'], 500);
}
