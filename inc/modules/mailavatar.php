<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.6 Profilbilder im Webmail (SOGo in Mailcow): avatar-mail.php?h=<md5> + ?s=<px> + ?d=<gravatar-d>.
 *
 * Wie SOGo Avatare holt (nur gelesen, nichts übernommen; Alinto/sogo, Zweig master):
 *   • UI/WebServerResources/js/Common/Gravatar.service.js – baut 'https://www.gravatar.com/avatar/' + md5(Adresse) + '?s=<px>&d=<alt>'
 *     (feste Adresse im Quelltext, MD5 der Adresse genau so, wie sie im Briefkopf steht – ohne Kleinschreibung/Trim; d=404 ohne Ersatzbild)
 *   • UI/WebServerResources/js/Common/sgAvatarImage.directive.js – holt die Adresse per $http (Accept: image/*); bei Fehler bleibt das
 *     Symbol, bei Erfolg wird das Bild gezeigt. Nur wenn SOGoGravatarEnabled gilt (SoObjects/SOGo/SOGoDefaults.plist: Vorgabe NO).
 *   • Kontaktfotos (vCard PHOTO) laufen dort getrennt über sg-src, nicht über Gravatar.
 * Der nginx-Block vor Mailcow (server/ghostnode-root.sh, Block „gn-mailcow“) ersetzt die Gravatar-Adresse im SOGo-JavaScript durch
 * https://mail.<domain>/gn-avatar/ und reicht die Anfragen hierher – der Browser fragt nie gravatar.com.
 *
 * Nur Postfächer der Webseite (mailcow_box, Stand > 0, aktives Konto, Adresse in der Haupt-Domain). Andere Adressen bekommen immer
 * dieselbe Antwort (404 bzw. bei d≠404 ein neutrales Bild) – so verrät die Antwort nicht, ob es eine Adresse gibt, die kein Konto ist.
 * Das Bild ist das Profilbild des Kontos (av_bytes; ohne eigenes Bild der Geistling; von der Moderation entfernte Bilder sind weg).
 * Wirkt nie auf 18+-Bereiche: es werden nur Profilbilder ausgeliefert, nie Daten aus nsfw.php.
 */
require_once __DIR__ . '/avatar.php';
require_once __DIR__ . '/inbox.php';

/** MD5 der Adresse, wie SOGo/Gravatar sie bildet (Kleinschreibung, ohne Rand-Leerzeichen) */
function mav_hash(string $addr): string { return md5(strtolower(trim($addr))); }

/** [md5 => Konto-Nummer] aller freigegebenen Postfächer (je Anfrage einmal) */
function mav_map(bool $reset = false): array {
    static $map = null;
    if ($reset) { $map = null; return []; }
    if ($map !== null) return $map;
    $map = [];
    $main = mail_domain();
    if ($main === '') return $map;
    try {
        $rows = site_db()->query('SELECT b.user_id, b.address FROM mailcow_box b JOIN users u ON u.id = b.user_id WHERE b.state > 0 AND u.active = 1')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return $map; }   // Tabelle fehlt: Mailcow nie eingerichtet
    foreach ($rows as $r) {
        $a = strtolower(trim((string)$r['address']));
        if (!preg_match('/^[^@\s]{1,64}@([a-z0-9.-]{1,253})$/', $a, $m) || $m[1] !== $main) continue;
        $map[mav_hash($a)] = (int)$r['user_id'];
    }
    return $map;
}

/** Konto zu einem MD5-Wert, 0 wenn keines (oder das Konto abgelaufen/gesperrt ist) */
function mav_uid(string $hash): int {
    if (!preg_match('/^[0-9a-f]{32}$/', $hash)) return 0;
    $uid = mav_map()[$hash] ?? 0;
    if ($uid <= 0) return 0;
    $u = user_load($uid);
    return $u && (int)$u['active'] === 1 && !user_expired($u) ? $uid : 0;
}

/** neutrales Ersatzbild (grauer Kreis) für d≠404 – für alle unbekannten Adressen gleich */
function mav_neutral_svg(): string {
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64"><rect width="64" height="64" fill="#1a2433"/>'
        . '<circle cx="32" cy="25" r="11" fill="#8696ab"/><path d="M10 64c0-14 10-22 22-22s22 8 22 22z" fill="#8696ab"/></svg>';
}

/** Antwort zusammenstellen → [Status, Köpfe, Rumpf] (ohne Ausgabe – damit testbar) */
function mav_response(array $q, array $server): array {
    $h = ['X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'", 'Cross-Origin-Resource-Policy' => 'same-origin'];
    $uid = mav_uid((string)($q['h'] ?? ''));
    if ($uid <= 0) {
        $d = (string)($q['d'] ?? '404');
        $h['Cache-Control'] = 'public, max-age=600';
        if ($d === '404' || $d === '') return [404, $h + ['Content-Type' => 'text/plain; charset=utf-8'], ''];
        return [200, $h + ['Content-Type' => 'image/svg+xml'], mav_neutral_svg()];
    }
    $px = av_size((int)($q['s'] ?? 48));
    $fmt = stripos((string)($server['HTTP_ACCEPT'] ?? ''), 'image/webp') !== false ? 'webp' : 'png';
    $st = av_state($uid);
    [$bytes, $mime] = av_bytes($uid, $px, $fmt);
    $etag = '"m' . $st['v'] . '-' . $px . '-' . substr($mime, 6) . '"';
    $h += ['Vary' => 'Accept', 'ETag' => $etag, 'Cache-Control' => 'public, max-age=3600'];
    if (trim((string)($server['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) return [304, $h, ''];
    return [200, $h + ['Content-Type' => $mime, 'Content-Length' => (string)strlen($bytes)], $bytes];
}

/** avatar-mail.php: Bild ausliefern (kein Cookie, keine Sitzung nötig; kurze Zwischenspeicherung, damit Änderungen bald sichtbar sind) */
function mav_serve(array $q, array $server): void {
    [$code, $headers, $body] = mav_response($q, $server);
    http_response_code($code);
    foreach ($headers as $k => $v) header($k . ': ' . $v);
    if (($server['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $body;
    exit;
}
