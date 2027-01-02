<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Verdeckte Seiten der Besitzerin: für alle anderen genau die Antwort einer Adresse, die es nicht gibt (go.php). Gleiches Vorgehen wie
 * loona.php (inc/data/loona/seite.php, eigener Code): bis feststeht, wer fragt, verhält sich die Anfrage wie eine an go.php – Menü,
 * Sicherheits- und Sitzungsteile entscheiden schon beim Laden. Reihenfolge in der Seite:
 *   $echt = verdeckt_als_fehlend(); require common.php, pages.php;
 *   if (verdeckt_besitzerin()) { [$_SERVER, $_GET, $_POST, $_REQUEST] = $echt; … eigene Zugangsprüfung, Seite, exit; … verdeckt_als_fehlend(); }
 *   require __DIR__ . '/go.php';
 */

/** Anfrage auf „fehlende Adresse“ umstellen → die echten Werte zum Zurücksetzen */
function verdeckt_als_fehlend(): array {
    $echt = [$_SERVER, $_GET, $_POST, $_REQUEST];
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = preg_replace('#/[^/]*$#D', '/go.php', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    $_SERVER['REDIRECT_STATUS'] = '404';
    $_SERVER['REDIRECT_URL'] = explode('?', $uri, 2)[0];
    $_SERVER['REDIRECT_QUERY_STRING'] = (string)($_SERVER['QUERY_STRING'] ?? '');
    $_SERVER['QUERY_STRING'] = '';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = $_POST = $_REQUEST = [];
    return $echt;
}

/** Könnte das die Besitzerin sein? Liest die Sitzung nur (ohne Kopfzeilen, ohne zu speichern), current_user() bleibt unberührt. */
function verdeckt_besitzerin(): bool {
    if (!auth_has_cookie()) return false;
    $grenze = (string)session_cache_limiter();
    session_cache_limiter('');
    auth_session();
    $s = $_SESSION['auth'] ?? [];
    $gleiche = session_id() === ($_COOKIE[auth_cookie_name()] ?? null);
    session_abort();
    session_cache_limiter($grenze);
    unset($_SESSION);
    // PHP schickt beim zweiten Sitzungsstart dasselbe Cookie noch einmal und ohne Ablaufdatum – bei einer fehlenden Adresse kommt keines
    $alt = (string)($_COOKIE[auth_cookie_name()] ?? '');
    if ($gleiche) header_register_callback(static function () use ($alt): void {
        if (session_id() === '' || session_id() === $alt) header_remove('Set-Cookie');
    });
    if (empty($s['uid']) || !empty($s['preview'])) return false;
    require_once __DIR__ . '/roles.php';
    $u = user_load((int)$s['uid']);
    return $u !== null && roles_is_real_owner($u);
}
