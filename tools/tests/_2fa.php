<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test-Hilfe (nur Tests, nie im Betrieb geladen): Besitzerin 2026-12-19 – die Zentrale fragt Passwort/2FA nicht mehr erneut ab, sondern
 * verlangt „Konto mit 2FA + Anmeldung mit 2FA“ (twofa_admin_ok). Früher setzten Tests $_SESSION['sv_stepup'] (5-Minuten-Bestätigung);
 * heute tragen sie mit test_2fa_session() die Faktoren der Anmeldung ein (wie auth_pending_finish nach Code-Eingabe) und geben dem Konto
 * einen Platzhalter-Schlüssel, falls es noch keinen zweiten Faktor hat. test_2fa_off() = Anmeldung nur mit Passwort.
 */
function test_2fa_account(int $uid): void {
    $st = site_db()->prepare('SELECT totp_secret FROM users WHERE id = ?'); $st->execute([$uid]); $t = $st->fetchColumn(); $st->closeCursor();
    if ($t === false || (string)$t === '') site_db()->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['TESTTESTTESTTEST', $uid]);
}
/** diese Anmeldung (Sitzung des Kontos $uid) gilt als mit 2FA angemeldet */
function test_2fa_session(int $uid): void {
    test_2fa_account($uid);
    // Die Sitzung muss laufen (twofa_session_2fa prüft eine aktive Sitzung) – Tests starten sie vor der ersten Ausgabe: test_2fa_boot()
    $x = user_load($uid);
    // früher galt sv_stepup je Konto-ID – heute hängt der 2FA-Beweis an der Anmeldung dieses Kontos; passt die Sitzung nicht (anderes Konto oder
    // fremde Sitzungs-Version), wird sie für dieses Konto neu aufgebaut
    $sidUser = -1;
    if (isset($_SESSION['auth']['sid']) && (string)$_SESSION['auth']['sid'] !== '') {
        try { $st = site_db()->prepare('SELECT user_id FROM user_sessions WHERE id = ?'); $st->execute([(string)$_SESSION['auth']['sid']]); $v = $st->fetchColumn(); $st->closeCursor(); $sidUser = $v === false ? -1 : (int)$v; } catch (Throwable $e) { $sidUser = -1; }
    }
    if ((int)($_SESSION['auth']['uid'] ?? 0) !== $uid || (isset($_SESSION['auth']['version']) && ((int)$_SESSION['auth']['version'] !== (int)($x['session_version'] ?? 0) || $sidUser !== $uid))) {
        $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)($x['session_version'] ?? 0), 'last' => time(), 'since' => time(), 'remember' => false,
            'sid' => function_exists('session_row_create') ? session_row_create($uid, false) : ''];
    }
    $_SESSION['auth']['factors'] = ['password', 'totp'];
    unset($_SESSION['auth']['no2fa']);
    if (function_exists('current_user') && isset($_SESSION['auth']['version'])) current_user(true);   // Tests mit Teil-Sitzung (ohne version) nicht verwerfen
}
/** Anmeldung nur mit Passwort (kein 2FA-Beweis) */
function test_2fa_off(): void {
    if (isset($_SESSION['auth'])) $_SESSION['auth']['factors'] = ['password'];
    unset($_SESSION['sv_stepup']);
}
/** Router der Test-Server: anmelden wie früher, aber mit 2FA-Beweis */
function test_2fa_login(int $uid): void {
    $u = user_load($uid);
    if (!$u) return;
    auth_start_session($u);
    test_2fa_session($uid);
}
/** am Anfang eines CLI-Tests (vor jeder Ausgabe): Sitzung ohne Cookies starten */
function test_2fa_boot(string $dir): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_save_path($dir); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();
}
