<?php
/**
 * phpMyAdmin-Anmeldung („signon“) – nur für Konten mit dem Recht database.admin. Logik: inc/modules/pma.php.
 *   POST action=open (Formular in Admin → 🗄 Datenbank (phpMyAdmin)) → Sitzung für phpMyAdmin schreiben → Weiterleitung auf den geheimen Pfad
 *   GET  ?logout=1  (LogoutURL von phpMyAdmin) → Sitzung von phpMyAdmin beenden → zurück in den Admin
 *   GET  sonst      (SignonURL, z. B. nach Ablauf) → zurück zur Karte im Admin (nie automatisch anmelden)
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/pma.php';

ip_block_check();
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
$back = 'admin.php?tab=pma';
if (auth_has_cookie()) auth_session();

if (isset($_GET['logout'])) {
    if (pma_signon_end() && ($u = current_user())) audit('phpMyAdmin abgemeldet', '', 'security', $u);
    header('Location: ' . $back . '&msg=' . urlencode('Von phpMyAdmin abgemeldet.'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'open') {
    header('Location: ' . $back);
    exit;
}

// ---------- Öffnen: Anmeldung, Herkunft, Formular-Schlüssel, Recht, Zwei-Faktor, Einrichtung ----------
$me = current_user();
if (!$me) { header('Location: admin.php?next=' . urlencode($back)); exit; }
if (!pma_origin_ok()) {
    audit('phpMyAdmin verweigert', 'Fremde oder fehlende Herkunft: ' . mb_substr((string)($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '–'), 0, 200), 'security', $me);
    http_response_code(403);
    exit('Anfrage abgelehnt (fremde Herkunft).');
}
if (!pma_csrf_ok((string)($_POST['pma_token'] ?? ''))) {
    audit('phpMyAdmin verweigert', 'Formular-Schlüssel fehlt oder ist falsch', 'security', $me);
    http_response_code(403);
    exit('Anfrage abgelehnt (Formular abgelaufen – Seite neu laden).');
}
if (($why = pma_denied_reason($me)) !== null) {
    audit('phpMyAdmin verweigert', $why, 'security', $me);
    render_notice_page(403, '⛔', 'Kein Zugriff auf phpMyAdmin', $why);
}
$st = pma_status();
if ($st['state'] !== 'ready') {
    header('Location: ' . $back . '&error=' . urlencode($st['state'] === 'sqlite' ? 'Die Webseite nutzt SQLite – phpMyAdmin gibt es nur mit MariaDB/MySQL.' : 'phpMyAdmin ist auf diesem Server nicht eingerichtet (ghostnode pma update).'));
    exit;
}
// 🧱 fester Boden (inc/core/twofa.php): direkter Datenbank-Zugriff immer nur frisch mit Passwort + 2FA – nie allein, weil die Anmeldung
// irgendwann 2FA hatte (Schalter „Anmeldung ohne 2FA“ der Besitzerin)
if (($fw = twofa_floor_reason($me, 'pma')) !== '') {   // 🛡 #115: zweiter Faktor auch das eigene GhostVPN-Gerät (Passwort bleibt)
    audit('phpMyAdmin verweigert', $fw, 'security', $me);
    header('Location: ' . $back . '&error=' . urlencode($fw));
    exit;
}
try {
    $path = pma_signon($me, pma_conf());
} catch (Throwable $e) {
    audit('phpMyAdmin: Anmeldung fehlgeschlagen', $e->getMessage(), 'warn', $me);
    header('Location: ' . $back . '&error=' . urlencode($e->getMessage()));
    exit;
}
audit('phpMyAdmin geöffnet', 'DB-Benutzer ' . $st['user'] . ' · Datenbank ' . $st['db'] . ' · phpMyAdmin ' . $st['installed'], 'security', $me);
header('Location: ' . $path, true, 303);
exit;
