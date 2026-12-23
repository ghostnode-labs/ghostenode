<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔑 Passkeys & Sicherheitsschlüssel – JSON-Schnittstelle für assets/js/webauthn.js (Prüfungen in inc/core/webauthn.php).
 * Nur POST, nur von der eigenen Seite (Origin + CSRF-Token der Sitzung, siehe same_origin_request()).
 *   ?a=reg_options    angemeldet: Optionen für einen neuen Schlüssel (Bestätigung: Passwort/2FA-Code oder frische Passkey-Bestätigung)
 *   ?a=reg_finish     angemeldet: Schlüssel prüfen und speichern
 *   ?a=stepup_options angemeldet: Bestätigung mit einem eigenen Passkey (für Löschen, Server-Bereich …)
 *   ?a=stepup_finish
 *   ?a=login_options  Gast: mode = second (zweiter Faktor nach dem Passwort) | passwordless (Anmelden nur mit Passkey, UV Pflicht)
 *   ?a=login_finish
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/me.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function wn_out(array $d, int $code = 200): void {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function wn_next(?string $n): string {
    return ($n && preg_match('/^[A-Za-z0-9_\-]+\.php(\?[A-Za-z0-9_\-=&%.+#]*)?$/', $n)) ? $n : 'admin.php';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wn_out(['error' => 'Nur POST.'], 405);
if (ip_blocked()) wn_out(['error' => 'Zugriff gesperrt.'], 403);
if (!same_origin_request()) {
    audit('Anfrage abgelehnt', (request_origin_state() === false ? 'Fremde Herkunft' : 'CSRF-Token fehlt/falsch') . ' · webauthn.php', 'security');
    wn_out(['error' => 'Anfrage abgelehnt – bitte die Seite neu laden.'], 403);
}
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true, 16);
if (!is_array($in)) $in = [];
$a = (string)($_GET['a'] ?? '');
// 🔐 Login-IP (ghostnode loginip): dort nur die beiden Anmelde-Schritte – zweite Absicherung zu nginx (auth_login_ip_gate in inc/core/auth.php)
if ((string)($_SERVER['HTTP_X_GN_LOGIN_IP'] ?? '') !== '' && !in_array($a, ['login_options', 'login_finish'], true)) wn_out(['error' => 'Nicht gefunden.'], 404);
$cred = is_array($in['credential'] ?? null) ? $in['credential'] : [];
auth_session();

try {
    // ---------- angemeldet ----------
    if (in_array($a, ['reg_options', 'reg_finish', 'stepup_options', 'stepup_finish'], true)) {
        $me = current_user();
        if (!$me) wn_out(['error' => 'Bitte zuerst anmelden.'], 403);
        if (!empty($me['preview'])) wn_out(['error' => 'Nicht während „Ansicht als Rolle“.'], 403);
        $me = user_load((int)$me['id']);
        if ($a === 'reg_options' && !twofa_factor_change_ok($me)) {   // reg_finish braucht die Challenge von hier
            audit('Passkey hinzufügen: Sitzung ohne zweiten Faktor', '', 'security', $me);
            wn_out(['error' => 'Diese Anmeldung lief ohne zweiten Faktor – bitte mit einem vorhandenen Passkey bestätigen (Feld leer lassen) oder mit 2FA neu anmelden.'], 403);
        }
        if ($a === 'reg_options') {
            if (auth_account_wait((string)$me['username']) > 0 || auth_locked_seconds() > 0) wn_out(['error' => 'Zu viele Fehlversuche – bitte warten.'], 429);
            if (!webauthn_reauth_ok($me, (string)($in['confirm'] ?? ''), !empty($in['passkey']))) {
                auth_register_fail(); auth_account_fail((string)$me['username'], $me);
                audit('Passkey hinzufügen: Bestätigung falsch', '', 'security', $me);
                wn_out(['error' => (int)($me['pw_set'] ?? 1) !== 0 ? 'Passwort oder Code falsch – bitte zur Bestätigung eingeben.'
                    : (!user_has_2fa($me) ? 'Bitte ab- und neu mit Discord/Telegram anmelden (höchstens 10 Minuten alt) und dann erneut versuchen.'
                        : 'Setze zuerst ein Passwort – oder bestätige mit einem vorhandenen Passkey bzw. dem Code aus der App.')], 403);
            }
            wn_out(['options' => webauthn_reg_options($me)]);
        }
        if ($a === 'reg_finish') {
            ks_watch((int)$me['id']);
            $had = user_has_2fa($me);
            $row = webauthn_reg_finish($me, $cred, (string)($in['name'] ?? ''));
            $out = ['ok' => true, 'msg' => '„' . $row['name'] . '“ wurde hinzugefügt (' . webauthn_kind_label($row) . ').'
                . ((int)($me['pw_set'] ?? 1) === 0 ? ' Setze zuerst ein Passwort: Ohne Passwort kommst du bei Verlust nur über Discord/Telegram und einen Wiederherstellungscode hinein.' : '')];
            if (!$had) {   // erster zweiter Faktor: Wiederherstellungscodes einmalig mitgeben (Anzeige in assets/js/webauthn.js)
                require_once __DIR__ . '/inc/core/security.php';
                $out['codes'] = recovery_issue((int)$me['id']);
                audit('Neue Wiederherstellungscodes erzeugt', 'erster zweiter Faktor (Passkey)', 'security', $me);
                // wie beim Einrichten der Authenticator-App: der erste Faktor wurde gerade in dieser Anmeldung bewiesen
                twofa_session_mark(user_load((int)$me['id']) ?: $me, [webauthn_kind($row)]);
            }
            wn_out($out);
        }
        if (auth_pk_wait() > 0) wn_out(['error' => 'Zu viele Fehlversuche – bitte warten.'], 429);
        $cls = in_array($in['cls'] ?? '', ['passkey', 'key'], true) ? [(string)$in['cls']] : [];
        // 🔐 2FA-Hebel Stufe „passkey“ (inc/core/twofa.php): Bestätigung nur MIT Prüfung am Gerät (PIN/Biometrie, userVerification = required)
        $uvMode = function_exists('twofa_level') && twofa_level($me) === 'passkey' ? 'uvstep' : 'stepup';
        if ($a === 'stepup_options') wn_out(['options' => webauthn_login_options($uvMode, (int)$me['id'], $cls)]);
        [$u, $row] = webauthn_login_finish($uvMode, $cred, (int)$me['id']);
        webauthn_proof_add((int)$u['id'], webauthn_kind($row), ks_ripe($row['ripe_at'] ?? 0));
        if ($uvMode === 'uvstep') { twofa_pk_mark($u); audit('Admin-Zentrale: mit Passkey (PIN/Biometrie) bestätigt', $row['name'], 'security', $u); }
        audit('Mit Passkey bestätigt', $row['name'] . ' · ' . webauthn_kind_label($row), 'info', $u);
        // noch nicht bestätigte Schlüssel-Arten (für 3FA/4FA nacheinander) – der Code aus der App kommt über das Formular
        $av = sec_available($u);
        $open = array_values(array_filter(['passkey', 'key'], fn($c) => $av[$c] && !in_array($c, webauthn_proof_classes((int)$u['id']), true)));
        wn_out(['ok' => true, 'cls' => webauthn_kind($row), 'proved' => webauthn_proof_classes((int)$u['id']), 'open' => $open, 'need' => sec_required($u), 'totp' => $av['totp']]);
    }

    // ---------- Anmeldung (Gast) ----------
    if ($a === 'login_options' || $a === 'login_finish') {
        if (current_user()) wn_out(['error' => 'Du bist schon angemeldet.', 'next' => 'admin.php'], 409);
        $mode = (string)($in['mode'] ?? '') === 'second' ? 'second' : 'passwordless';
        $locked = auth_pk_wait();   // eigene Bremse: falsche Passwörter sperren den Passkey nie
        if ($locked > 0) wn_out(['error' => 'Zu viele Fehlversuche – Login für ' . ceil($locked / 60) . ' Minuten gesperrt.'], 429);
        $pending = auth_pending();
        if ($mode === 'second' && !$pending) {
            unset($_SESSION['auth_pending']);
            wn_out(['error' => 'Die Anmeldung ist abgelaufen – bitte neu anmelden.', 'restart' => true], 400);
        }
        $uid = $mode === 'second' ? (int)$pending['uid'] : 0;
        $cls = [];
        if ($mode === 'second') {   // nur Arten anbieten, die bei dieser Anmeldung noch fehlen
            $av = sec_available(user_load($uid) ?: []);
            $want = in_array($in['cls'] ?? '', ['passkey', 'key'], true) ? [(string)$in['cls']] : ['passkey', 'key'];
            $cls = array_values(array_filter($want, fn($c) => $av[$c] && !in_array($c, (array)($pending['done'] ?? []), true)));
            if (!$cls) wn_out(['error' => 'Diese Art ist bei dieser Anmeldung schon bestätigt – bitte einen anderen Faktor benutzen.'], 400);
        }
        $hint = 0;
        if ($mode === 'passwordless' && ($un = trim((string)($in['username'] ?? ''))) !== '' && mb_strlen($un) <= 64) {   // Stick ohne gespeicherten Schlüssel: erst der Name
            $st = site_db()->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE'); $st->execute([$un]);
            $hint = (int)$st->fetchColumn();
            $cls = in_array($in['cls'] ?? '', ['passkey', 'key'], true) ? [(string)$in['cls']] : [];
        }
        if ($a === 'login_options') wn_out(['options' => webauthn_login_options($mode, $uid, $cls, $hint), 'csrf' => csrf_token()]);
        try {
            [$u, $row, $sig] = webauthn_login_finish($mode, $cred, $uid);
            if ($mode === 'second' && !in_array(webauthn_kind($row), $cls, true)) throw new PkError('Diese Art ist bei dieser Anmeldung schon bestätigt – bitte einen anderen Faktor benutzen.');
        } catch (PkError $e) {
            if ($mode === 'second') {
                $_SESSION['auth_pending']['tries'] = (int)($pending['tries'] ?? 0) + 1;
                if ($_SESSION['auth_pending']['tries'] >= 5) { unset($_SESSION['auth_pending']); wn_out(['error' => 'Zu viele Fehlversuche – bitte neu anmelden.', 'restart' => true], 400); }
            }
            throw $e;
        }
        $next = wn_next((string)($in['next'] ?? ''));
        $kind = webauthn_kind($row);
        if ($mode === 'passwordless') {
            // Passkey mit Prüfung am Gerät (UV) ersetzt das Passwort und zählt als dieser Faktor – den Rest der Stufe fragt admin.php ab
            if (sec_required($u) > 1) {
                auth_pending_begin($u, !empty($in['remember']), ['password', $kind]);
                if ($sig['uv'] === true) $_SESSION['auth_pending']['pk_uv'] = true;
                auth_pending_ripe((int)($row['ripe_at'] ?? 0));
                audit('Passkey ohne Passwort: weitere Faktoren nötig', SEC_LEVELS[sec_level($u)][0], 'info', $u);
                wn_out(['ok' => true, 'more' => true, 'next' => 'admin.php?next=' . rawurlencode($next)]);
            }
            auth_finish_login($u, !empty($in['remember']), 'Passkey ohne Passwort', ['password', $kind]);
            if ($sig['uv'] === true) twofa_pk_mark($u);
            if (!ks_ripe($row['ripe_at'] ?? 0)) $_SESSION['auth']['unripe_until'] = (int)$row['ripe_at'];
            wn_out(['ok' => true, 'next' => me_after_login($next)]);
        }
        [, $complete] = auth_pending_add($kind);
        if ($sig['uv'] === true) $_SESSION['auth_pending']['pk_uv'] = true;
        auth_pending_ripe((int)($row['ripe_at'] ?? 0));
        if (!$complete) wn_out(['ok' => true, 'more' => true, 'next' => 'admin.php?next=' . rawurlencode($next)]);
        auth_pending_finish($u, '2FA (' . ($kind === 'key' ? 'Sicherheitsschlüssel' : 'Passkey') . ')');
        wn_out(['ok' => true, 'next' => me_after_login($next)]);
    }
    wn_out(['error' => 'Unbekannte Aktion.'], 404);
} catch (PkError $e) {
    wn_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('webauthn.php: ' . $e->getMessage());
    wn_out(['error' => 'Interner Fehler – bitte später noch einmal versuchen.'], 500);
}
