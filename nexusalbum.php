<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.9 📸 Foto-Alben – Schnittstelle für die VRC-Nexus-App (JSON, ohne Sitzung/Cookies). Ende-zu-Ende verschlüsselt: hier liegt nur Chiffretext.
 * <title>Foto-Alben</title>
 *
 * Jede Anfrage: POST ?a=<aktion> mit {"token": Konto-Token (nexusacct), "key": optional NXK1 „mod“}
 *   list · targets (Clubs/Events, für die ich Alben anlegen darf) · create {name, kind:"friends"|"club"|"event", club, event, members[]} · members {album} → {epoch, members:[{vrc_id, devices}]}
 *   invite/remove {album, vrc_id} · accept/decline {album} (Einladung) · leave {album} · delete {album}
 *   put {album, pid, kid, epoch, dev, ct(b64 Chiffretext), meta(b64 Chiffretext)} · photos {album, before} → {items, more, next} · photo {album, photo} · get {album, photo} → Chiffretext (binär)
 *   photo_delete {album, photo} · report {album, photo, plain(b64), ts, rsig, ik_sig?, reason, unverified?} → {verified, unverified} (nicht bestätigt: kein Bild gespeichert) · reports {album} → {items:[{…, verified, unverified, notice, image, gone}]} · report_image {id} → geprüftes Bild · report_resolve {id, do}
 *   upgrade {album, confirm} (auch GhostID-Konten ohne VRChat zulassen). Apps ab Album-Format 2b schicken mv:2 in jeder Anfrage (create: neues Album mit mv 2);
 *   ohne mv:2 fehlen mv-2-Alben in „list“ und jede Aktion darauf wird abgelehnt.
 * Logik: inc/modules/albums.php.
 */
require_once __DIR__ . '/inc/core/jsonguard.php'; json_guard();
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/albums.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$out = function (array $o, int $code = 200) { json_guard_clean(); header('Content-Type: application/json; charset=utf-8'); http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(['error' => 'Nur POST.'], 405);
$a = (string)($_GET['a'] ?? '');
if (nw_rate_over('al|' . client_ip(), $a === 'get' ? 600 : 120)) $out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);
$max = $a === 'put' || $a === 'report' ? (int)(al_set('album_max_mb') * 1048576 * 1.4) + 65536 : 65536;
$in = json_decode((string)file_get_contents('php://input', false, null, 0, $max), true);
if (!is_array($in)) $out(['error' => 'JSON erwartet.'], 400);
try {
    $who = nc_who($in);
    $r = al_app_action($who, $a, $in);
    if (isset($r['__bin'])) { [$mime, $bin] = $r['__bin']; json_guard_clean(); header('Content-Type: ' . $mime); header('Content-Length: ' . strlen($bin)); echo $bin; exit; }
    $out($r);
} catch (NxError | NcError $e) {
    $out(['error' => $e->getMessage()], $e->getMessage() === 'Nicht angemeldet.' ? 401 : 400);
} catch (Throwable $e) {
    error_log('nexusalbum: ' . $e->getMessage());
    $out(['error' => 'Serverfehler.'], 500);
}
