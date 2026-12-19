<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Ghost18 – Prüfweg NUR für den Live-Dienst (apps/nexus-live, Verbindungsart „toyweb“). Keine Sitzung, keine Cookies.
 *   POST g18live.php {"token":"<64 hex>"} + Kopf X-GhostNode-Live: <GN_LIVE_SECRET>  →  {"box","recv","to":[…]} (Logik: g18r_token_who)
 *   E6 App-Empfang (Verbindungsart „toyapp“): {"token":<Nexus-Konto-Token>,"kind":"app"}  →  {"box","recv"} oder 403 ohne Grund
 *        (Logik: g18r_app_token_who – GhostID-Gerät, Nexus-NSFW, volles Tor + Einwilligung „Fernsteuerung“, kein Not-Aus; Bremse je Gerät)
 * Ohne gültigen gemeinsamen Schlüssel immer 403 – auch das Format der Antwort verrät dann nichts.
 */
require_once __DIR__ . '/inc/core/jsonguard.php'; json_guard();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

function g18live_out(array $o, int $code = 200): void { json_guard_clean(); http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

$secret = (string)getenv('GN_LIVE_SECRET');
$ok = strlen($secret) >= 32 && hash_equals(hash('sha256', $secret), hash('sha256', (string)($_SERVER['HTTP_X_GHOSTNODE_LIVE'] ?? '')));
if (!$ok) g18live_out(['error' => 'Nur für den Live-Dienst.'], 403);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') g18live_out(['error' => 'Nur POST.'], 405);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 4000), true);
if (!is_array($in)) g18live_out(['error' => 'JSON erwartet.'], 400);

require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/ghost18.php';
$kind = (string)($in['kind'] ?? '');
if ($kind !== '' && $kind !== 'app') g18live_out(['error' => 'Unbekannte Art.'], 400);
[$code, $j] = $kind === 'app' ? g18r_app_token_who((string)($in['token'] ?? '')) : g18r_token_who((string)($in['token'] ?? ''));
g18live_out($j, $code);
