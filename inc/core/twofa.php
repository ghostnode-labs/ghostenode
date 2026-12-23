<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔐 2FA-Hebel (Besitzerin, 2026-12-13) – eigene Umsetzung.
 *
 * 1. Hebel je Rolle („2FA-Pflicht“), gespeichert in der Einstellung „twofa_roles“ (JSON Rollen-ID → Stufe):
 *      login  – Zwei-Faktor beim Anmelden Pflicht (Konto muss 2FA/Passkey haben, sonst Einrichtung erzwungen) + alles wie „heikel“
 *      heikel – Anmelden ohne zweiten Faktor erlaubt, aber JEDE Änderung mit einem Recht (guard_post mit Recht, Zentrale) braucht eine
 *               Anmeldung, die einen zweiten Faktor bewiesen hat – bei der Anmeldung oder später mit „Diese Anmeldung bestätigen“
 *      aus    – keine Pflicht von dieser Rolle (nur die Rechte-Liste unten und der feste Boden gelten)
 *      passkey – (stärkste, Besitzerin 2026-12-13 „Windows-Hello-PIN oder 2FA-Key only“) wie „login“, dazu: die Admin-Zentrale (admin.php,
 *               Ansicht und Aktionen) nur nach einer frischen WebAuthn-Bestätigung MIT Prüfung am Gerät (userVerification = required: Windows
 *               Hello PIN/Biometrie, Plattform-Passkey, FIDO2-Schlüssel mit PIN); Code aus der App und Passwort allein zählen nie. Nach
 *               twofa_pk_idle Minuten (5–120, Standard 30) ohne Zentrale erneut. Der feste Boden verlangt dann Passwort + Passkey (statt Code).
 *               Einschalten nur mit eigenem Passkey (kein Aussperren); Konten ohne Passkey sehen nur „Mein Konto“, um einen einzurichten.
 *               Notfall nur als root: ghostnode login 2fa-hebel-zuruecksetzen (tools/login.php, protokolliert) – nie über das Web.
 *    Ohne Eintrag: Systemrollen „login“, wenn die Passwort-Richtlinie „2FA für Administratoren“ an ist, sonst „aus“ (= Verhalten wie bisher).
 *    Für ein Konto zählt die STRENGSTE seiner Rollen (nur Rollen der Art „normal“/„verwaltet“ – Trenner und Farbrollen geben nie Rechte).
 *    Wer 2FA eingerichtet hat, wird beim Anmelden weiter danach gefragt (eigene Sicherheitsstufe) – die Rolle erlaubt nur, sie erzwingt nichts weniger.
 * 2. Rechte-Liste „twofa_perms“: Rechte, deren Änderungen IMMER eine 2FA-bewiesene Anmeldung brauchen – unabhängig von der Rolle
 *    (Standard TWOFA_DEFAULT_PERMS: Datenbank, Backups, Sicherheit).
 * 3. Schalter der Besitzerin „twofa_owner_nologin“ (Wert = ihre Konto-ID): Anmeldung mit Passwort ohne zweiten Faktor – nur für SIE, nur mit
 *    Passwort + aktuellem 2FA/Passkey umschaltbar; für sie gilt dann „heikel“. Discord-Anmeldung fragt weiter nach dem zweiten Faktor.
 *
 * Ändern: nur die Besitzerin (nie RootAdmin, nie Admins, nie Admin-App/API/Bot), nur mit frischem Passwort + 2FA (sv_stepup, 5 Minuten), alles im
 * Audit-Log. Schutz SENKEN (Stufe niedriger, Recht aus der Liste nehmen, Schalter „ohne 2FA“ an) braucht zusätzlich die Freigabe auf ihrem
 * Gerät (Admin-App, Anfrage TWOFA_FG_ACTION wie age_grant/darkroom_weich), sobald auf dem Server ein Freigabe-Gerät eingetragen ist; ist die
 * Geräte-Liste fehlerhaft, geht Senken gar nicht (fail closed). Schutz ERHÖHEN gilt sofort.
 *
 * FESTER BODEN (TWOFA_HARD_FLOOR) – kein Hebel und kein Schalter senkt ihn: dafür ist IMMER eine frische Bestätigung mit Passwort + zweitem
 * Faktor (Code aus der App oder Passkey/Sicherheitsschlüssel, sv_stepup, 5 Minuten) nötig – auch nach einer Anmeldung ohne 2FA. Ohne
 * eingerichteten zweiten Faktor bleiben diese Bereiche im Web gesperrt (nie still umgangen).
 *
 * 🔐 BESITZERIN 2026-12-19 („Mache alles, was mit doppeltem 2FA zu tun hat, auf der gesamten Zentrale RAUS und mache nur so, dass der Account
 * 2FA benötigt“): es gibt KEINE erneute Abfrage von Passwort/2FA mehr (kein sv_stepup, kein „frisch bestätigen“, kein Zeitfenster). Überall, wo
 * früher frisch bestätigt wurde, gilt EINE Prüfung: twofa_admin_ok() = das Konto hat 2FA UND diese Anmeldung wurde mit 2FA bewiesen. Wer Rechte
 * der Zentrale hat (twofa_admin_rights), kommt ohne 2FA-Anmeldung nur auf „2FA einrichten“ bzw. „neu anmelden“ (twofa_admin_gate) – auch die
 * Besitzerin; der Schalter „Besitzerin-Login ohne 2FA“ (#71) ist abgeschaltet. GhostVPN ersetzt die Login-2FA nicht (#115 entfällt).
 * Die Texte unten zum „festen Boden“/„frisch, 5 Minuten“ beschreiben den alten Stand; twofa_fresh_ok()/twofa_floor_reason() bleiben als Namen.
 *
 * Grundsatz: „Anmeldung hatte 2FA“ ist nie mehr stillschweigend ein Ausweis – Stellen, die das brauchen, fragen twofa_session_proved()
 * (Login-Faktoren ODER eine Bestätigung in dieser Sitzung) bzw. twofa_fresh_ok() (frisch, 5 Minuten).
 */

const TWOFA_MODES = [
    'passkey' => ['Nur Passkey/Schlüssel', 'Admin-Zentrale nur nach frischer Bestätigung mit Passkey oder Sicherheitsschlüssel mit PIN/Biometrie (z. B. Windows Hello) – Code aus der App und Passwort allein zählen nicht. Gilt auch außerhalb der Zentrale (Änderungen mit Rechten, Backups, phpMyAdmin, Team-Postfächer)'],
    'login'  => ['2FA beim Anmelden', 'Zwei-Faktor beim Anmelden Pflicht (Einrichtung wird erzwungen) – Änderungen nur mit 2FA'],
    'heikel' => ['2FA für heikle Aktionen', 'Anmelden ohne 2FA erlaubt – jede Änderung mit Rechten braucht eine 2FA-Bestätigung in dieser Anmeldung'],
    'aus'    => ['keine Pflicht', 'Keine 2FA-Pflicht durch diese Rolle (Rechte-Liste und fester Boden gelten trotzdem)'],
];
const TWOFA_RANK = ['aus' => 0, 'heikel' => 1, 'login' => 2, 'passkey' => 3];
/** Stufe „passkey“: so viele Minuten ohne Admin-Zentrale, dann neue Bestätigung mit Passkey (Einstellung twofa_pk_idle, 5–120) */
const TWOFA_PK_IDLE_DEFAULT = 60;   // Besitzerin 2026-12-13: „Nach 60 Min Sperre, kein Logout.“ (inc/core/twofa_lock.php)
const TWOFA_PK_IDLE_MIN = 5;
const TWOFA_PK_IDLE_MAX = 120;
/** Aktionen der Admin-Zentrale, die ohne Passkey-Tor gehen (Abmelden, Vorschau beenden) */
const TWOFA_PK_GATE_FREE = ['logout', 'preview_end'];
/** eigenes Konto: Aktionen, die ein Konto der Stufe „passkey“ OHNE eingetragenen Passkey braucht, um einen einzurichten (kein Aussperren) */
const TWOFA_PK_SETUP_ACTIONS = ['account_save', 'totp_begin', 'totp_confirm', 'totp_disable', 'totp_recovery', 'recovery_ack', 'wa_rename', 'wa_cls', 'wa_delete', 'sec_level',
    'session_revoke', 'account_logout_everywhere', 'acc_email', 'acc_unlink', 'acc_first_pw', 'tf_stepup'];
/** GET-Parameter, die die Ansicht „Mein Konto“ im Einrichtungs-Modus (Stufe „passkey“ ohne Passkey) tragen darf */
const TWOFA_PK_SETUP_GET = ['tab', 'msg', 'error', 'totp', 'welcome', 'next'];
/** Standard der Rechte-Liste: Rechte, deren Bereiche schon bisher 2FA verlangen bzw. Sicherheit/Daten direkt betreffen */
const TWOFA_DEFAULT_PERMS = ['database.admin', 'database.manage', 'backup.download', 'security.manage'];
/** Freigabe-Anfrage (inc/modules/freigabe.php): Schutz senken – nur die Besitzerin, auf ihrem Gerät */
const TWOFA_FG_ACTION = 'twofa_senken';
/**
 * Aktionen mit Recht, die der Hebel nie blockiert: der Not-Aus (Panik darf nie hinter einer Bestätigung warten – CLAUDE.md: Panik/Stopp nie
 * schwächen) und die Bestätigungen selbst. Abmelden, eigene Sitzungen beenden, Vorschau beenden brauchen ohnehin kein Recht.
 * Bewusst NICHT frei: IP sperren, alle abmelden (sonst könnte, wer nur das Passwort hat, die Besitzerin aussperren).
 */
const TWOFA_GATE_EXEMPT = ['nsfw_off', 'tf_stepup', 'sv_reauth', 'rl_stepup', 'vg_reauth', 'idc_stepup', 'sv_vpn_reauth', 'sv_vpn_notfall'];   // 🛡 GhostVPN: Bestätigung bzw. Notfall-Login (3FA) prüfen selbst
/**
 * 🧱 Fester Boden: Bereich → wo es geprüft wird. Kein Hebel senkt ihn (frisches Passwort + 2FA, sv_stepup bzw. twofa_fresh_ok()).
 * 🛡 #115 (Besitzerin 2026-12-18): als zweiter Faktor zählt hier auch das eigene GhostVPN-Gerät (Passwort bleibt) – außer beim 2FA-Hebel selbst.
 */
const TWOFA_HARD_FLOOR = [   // Stand 2026-12-19: überall „Konto mit 2FA + Anmeldung mit 2FA“ (twofa_admin_ok) – keine erneute Abfrage
    'Verified 18+ manuell vergeben (Besitzerin bzw. RootAdmin)' => 'Nexus → Konten (nx_age_grant): 2FA-Anmeldung, 18+-Moderator, Nachweis-Notiz, max. NX_MANUAL_MAX_DAYS (183) Tage, Panik, Protokoll',
    '18+ Darkroom-Tor und Darkroom-Anmeldung' => 'Zwei-Faktor dieser Anmeldung, darkroom.php / oauth.php',
    'phpMyAdmin / direkter Datenbank-Zugriff' => 'pma.php (2FA-Anmeldung)',
    'RootAdmin und SuperAdmin ändern' => 'Server → RootAdmin, Rollen → SuperAdmin (2FA-Anmeldung)',
    'Admin-Geräte / Freigabe-Geräte' => 'Admin-Geräte ausstellen (2FA-Anmeldung); Freigabe-Geräte nur als root',
    'Backups herunterladen und wiederherstellen' => 'backup.php, Backup → Wiederherstellen (2FA-Anmeldung)',
    'Dienste und Server-Aufträge' => 'Dienste, RootAdmin, Backup-Ziele/Cloud-Zugänge (2FA-Anmeldung)',
    'Dieser 2FA-Hebel selbst' => 'nur die Besitzerin bzw. RootAdmin (2FA-Anmeldung)',
];

require_once __DIR__ . '/twofa_lock.php';   // 🔒 Sperre nach Leerlauf statt Abmelden

// ---------------------------------------------------------------- Stufen

function twofa_mode_ok(string $m): bool { return isset(TWOFA_RANK[$m]); }
/** gespeicherte Hebel: Rollen-ID → Stufe (nur gültige) */
function twofa_role_map(): array {
    $j = json_decode(setting('twofa_roles', ''), true);
    $o = [];
    if (is_array($j)) foreach ($j as $rid => $m) if ((int)$rid > 0 && is_string($m) && twofa_mode_ok($m)) $o[(int)$rid] = $m;
    return $o;
}
/** Stufe ohne eigenen Eintrag (wie bisher): Systemrolle + Richtlinie „2FA für Administratoren“ → login, sonst aus */
function twofa_role_default(array $role): string {
    return (int)($role['is_system'] ?? 0) === 1 && password_policy()['admin_2fa'] ? 'login' : 'aus';
}
/** Stufe einer Rolle (Eintrag oder Standard); Trenner/Farbrollen: immer aus */
function twofa_role_level(array $role): string {
    $k = (string)($role['kind'] ?? 'normal');
    if ($k === 'trenner' || $k === 'farbe') return 'aus';
    $map = twofa_role_map();
    return $map[(int)($role['id'] ?? 0)] ?? twofa_role_default($role);
}
/** strengste Stufe der ECHTEN Rollen und Einzelrechte des Kontos („Ansicht als Rolle“ senkt nie etwas) */
function twofa_user_role_level(array $u): string {
    $uid = (int)($u['id'] ?? 0);
    $rows = $uid > 0 ? roles_user_rows($uid) : [];
    if (!$rows && isset($u['role_id'])) { $r = role_row((int)$u['role_id']); if ($r) $rows = [$r]; }
    $best = 'aus';
    foreach ($rows as $r) { $l = twofa_role_level($r); if (TWOFA_RANK[$l] > TWOFA_RANK[$best]) $best = $l; }
    if ($uid > 0 && function_exists('uperm_twofa_level')) { $l = uperm_twofa_level($uid); if (TWOFA_RANK[$l] > TWOFA_RANK[$best]) $best = $l; }
    return $best;
}
/**
 * Schalter der Besitzerin „Anmeldung ohne 2FA“ (#71) – ABGESCHALTET (Besitzerin 2026-12-19: „nur so, dass der Account 2FA benötigt“): liefert
 * immer false, niemand kommt ohne 2FA in die Zentrale. Die gespeicherte Einstellung bleibt unbeachtet liegen (twofa_request setzt sie nur noch aus).
 */
function twofa_owner_nologin(): bool {
    return false;
}
/** früherer Stand des Schalters (nur Anzeige/Protokoll) */
function twofa_owner_nologin_stored(): bool {
    $v = setting('twofa_owner_nologin', '');
    if ($v === '' || !ctype_digit($v)) return false;
    $own = auth_owner_id();
    return $own > 0 && (int)$v === $own;
}
function twofa_is_owner_nologin(array $u): bool {
    return twofa_owner_nologin() && (int)($u['id'] ?? 0) === auth_owner_id();
}
/** wirksame Stufe des Kontos: Besitzerin mit Schalter → heikel; sonst die strengste Rolle */
function twofa_level(array $u): string {
    $role = twofa_user_role_level($u);
    if ($role === 'passkey' || twofa_is_owner_passkey($u)) return 'passkey';   // stärkste Stufe: kein Schalter senkt sie
    if (twofa_is_owner_nologin($u)) return 'heikel';
    return $role;
}
/** eigener Hebel der Besitzerin „nur Passkey“ (Einstellung twofa_owner_passkey = ihre Konto-ID) */
function twofa_is_owner_passkey(array $u): bool {
    $v = setting('twofa_owner_passkey', '');
    $own = auth_owner_id();
    return $v !== '' && ctype_digit($v) && $own > 0 && (int)$v === $own && (int)($u['id'] ?? 0) === $own;
}
/** Minuten ohne Admin-Zentrale bis zur neuen Passkey-Bestätigung */
function twofa_pk_idle(): int {
    $v = (int)setting('twofa_pk_idle', (string)TWOFA_PK_IDLE_DEFAULT);
    return max(TWOFA_PK_IDLE_MIN, min(TWOFA_PK_IDLE_MAX, $v ?: TWOFA_PK_IDLE_DEFAULT));
}
/** frische Passkey-Bestätigung MIT Prüfung am Gerät vermerken (webauthn.php, Modus „uvstep“) */
function twofa_pk_mark(array $u): void {
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    $_SESSION['pk_uv'] = ['uid' => (int)$u['id'], 'at' => time(), 'seen' => time()];
    twofa_session_mark($u, ['passkey']);
}
/** Passkey-Tor der Admin-Zentrale offen? (Bestätigung mit UV, zuletzt in der Zentrale vor höchstens twofa_pk_idle Minuten). $touch verlängert. */
function twofa_pk_gate_ok(?array $u, bool $touch = true): bool {
    if (!$u || empty($u['id']) || session_status() !== PHP_SESSION_ACTIVE) return false;
    $s = $_SESSION['pk_uv'] ?? null;
    if (!is_array($s) || (int)($s['uid'] ?? 0) !== (int)$u['id'] || (int)($_SESSION['auth']['uid'] ?? 0) !== (int)$u['id']) return false;
    // Leerlauf: seit 2026-12-13 über die Sperre (inc/core/twofa_lock.php) – sie sperrt die Sitzung nach twofa_pk_idle() Minuten ohne Aktivität
    // (statt die Seite durch das Tor zu ersetzen; Eingaben bleiben) und verwirft dabei pk_uv
    if (twofa_lock_eval($u)['locked']) return false;
    if ($touch) {   // Arbeit unter diesem Tor (auch auf Seiten außerhalb der Zentrale) zählt als Aktivität – Hintergrund-Abrufe nicht
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' || (function_exists('twofa_lock_is_activity') && twofa_lock_is_activity())) twofa_lock_eval($u, true);
        $_SESSION['pk_uv']['seen'] = time();
    }
    return true;
}
/** Passkey-Bestätigung mit UV in den letzten $ttl Sekunden (fester Boden auf Stufe „passkey“) */
function twofa_pk_fresh(array $u, int $ttl = 120): bool {
    $s = $_SESSION['pk_uv'] ?? null;
    return is_array($s) && (int)($s['uid'] ?? 0) === (int)($u['id'] ?? -1) && time() - (int)($s['at'] ?? 0) <= $ttl;
}
/**
 * Admin-Zentrale (admin.php, angemeldet): '' = weiter, 'gate' = Passkey-Bestätigung zeigen, 'setup' = nur „Mein Konto“, bis ein Passkey da ist.
 * $tab = gewünschter Bereich (GET), $action = POST-Aktion ('' bei GET).
 */
function twofa_admin_gate(?array $u, string $tab, string $action): string {
    if (!$u || empty($u['id'])) return '';
    // 🔐 Besitzerin 2026-12-19: Rechte der Zentrale nur mit 2FA-Anmeldung. Ohne 2FA am Konto: nur „Mein Konto“ zum Einrichten ('setup2fa');
    // mit 2FA, aber diese Anmeldung ohne: nur Abmelden/neu anmelden ('relogin'). Der Not-Aus (discord.php) liegt nicht hinter diesem Tor.
    $real = !empty($u['preview']) ? (user_load((int)$u['id']) ?: $u) : $u;
    if (twofa_admin_rights($real) && !twofa_session_2fa($real)) {
        if ($action !== '' && in_array($action, TWOFA_PK_GATE_FREE, true)) return '';
        $full = user_load((int)$u['id']) ?: $real;
        if (user_has_2fa($full)) return 'relogin';
        $getOk = $tab === 'account' && !array_diff(array_keys($_GET), TWOFA_PK_SETUP_GET);
        if ($action === '' ? $getOk : in_array($action, TWOFA_PK_SETUP_ACTIONS, true)) return '';
        return 'setup2fa';
    }
    // 🛡 GhostVPN-Pflicht (Besitzerin 2026-12-19: Standard aus; an bei Lockdown/Pflicht-Modus für alle ab Admin oder als Pflicht einer Rolle):
    // Zentrale nur über das eigene GhostVPN-Gerät – nur Abmelden geht (inc/modules/ghostvpn.php vpn_wall_blocks)
    if (function_exists('vpn_wall_blocks') && vpn_wall_blocks($real)) return $action !== '' && in_array($action, TWOFA_PK_GATE_FREE, true) ? '' : 'vpn';
    if (twofa_level($u) !== 'passkey') return '';
    if ($action !== '' && in_array($action, TWOFA_PK_GATE_FREE, true)) return '';
    if (webauthn_count((int)$u['id']) === 0) {   // kein Aussperren: nur das eigene Konto, um einen Passkey einzurichten
        // GET: nur die Ansicht „Mein Konto“ – keine Neben-Ausgänge derselben Seite (Prozessliste, Ausweis-/Video-Bilder, CSV-Export …)
        $getOk = $tab === 'account' && !array_diff(array_keys($_GET), TWOFA_PK_SETUP_GET);
        if ($action === '' ? $getOk : in_array($action, TWOFA_PK_SETUP_ACTIONS, true)) return '';
        return 'setup';
    }
    return twofa_pk_gate_ok($u) ? '' : 'gate';
}
/**
 * Wie viele Faktor-Arten die Anmeldung nach dem ersten Schritt braucht. $via = 'password' | 'discord' | 'passkey'.
 * Nur die Besitzerin mit Schalter, nur mit Passwort: 0. Sonst wie bisher (sec_required: eigene Stufe, eingerichteter Faktor).
 */
function twofa_login_factors(array $u, string $via = 'password'): int {
    if ($via === 'password' && twofa_is_owner_nologin($u)) return 0;
    return sec_required($u);
}
/** muss das Konto einen zweiten Faktor haben? (Rolle „login“, Stufe „passkey“; seit 2026-12-19 jede Person mit Rechten der Zentrale) */
function twofa_must_have(array $u): bool {
    return TWOFA_RANK[twofa_user_role_level($u)] >= TWOFA_RANK['login'] || twofa_is_owner_passkey($u) || twofa_admin_rights($u);
}
/**
 * Hat das Konto Rechte der Zentrale? (Besitzerin 2026-12-19: wer in die Verwaltung kommt, braucht 2FA beim Anmelden) – „Zentrale öffnen“
 * (admin.access), RootAdmin (Server-Liste) oder die Besitzerin. Echte Rechte (nie „Ansicht als Rolle“). Fehler → ja (fail closed).
 */
function twofa_admin_rights(array $u): bool {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0) return false;
    try {
        if ($uid === auth_owner_id()) return true;
        $perms = !empty($u['preview']) || !isset($u['permissions']) ? roles_user_permissions($uid) : (array)$u['permissions'];
        if (in_array('admin.access', $perms, true) || in_array('admin.access', uperm_active($uid), true)) return true;   // einzeln vergeben: zählt auch, solange es ohne 2FA noch nicht wirkt
        $row = !empty($u['preview']) || !isset($u['username']) ? user_load($uid) : $u;
        return $row !== null && roles_is_superuser(['id' => $uid, 'username' => (string)($row['username'] ?? '')], true);
    } catch (Throwable $e) { return true; }
}
/**
 * EINE Prüfung statt erneuter Abfragen (Besitzerin 2026-12-19): Konto hat 2FA (App-Code, Passkey oder Sicherheitsschlüssel) UND diese
 * Anmeldung wurde mit 2FA bewiesen (Faktoren der Anmeldung, twofa_session_proved). Gilt auch während „Ansicht als Rolle“ (die Vorschau-Rechte
 * begrenzen dann) – twofa_admin_ok() schließt die Vorschau aus.
 */
function twofa_session_2fa(?array $u): bool {
    if (!$u || empty($u['id']) || session_status() !== PHP_SESSION_ACTIVE) return false;
    if ((int)($_SESSION['auth']['uid'] ?? 0) !== (int)$u['id']) return false;
    if (!twofa_session_proved($u)) return false;
    if ((string)($u['totp_secret'] ?? '') !== '' || webauthn_count((int)$u['id']) > 0) return true;
    $st = site_db()->prepare('SELECT totp_secret FROM users WHERE id = ?'); $st->execute([(int)$u['id']]); $t = $st->fetchColumn(); $st->closeCursor();
    return ($t !== false && (string)$t !== '') || webauthn_count((int)$u['id']) > 0;
}
/** Aktion der Zentrale erlaubt? (2FA-Anmeldung, keine Vorschau) – ersetzt sv_stepup_ok/twofa_fresh_ok (ohne Zeitfenster, ohne Passwort-Abfrage) */
function twofa_admin_ok(?array $u): bool {
    return $u !== null && empty($u['preview']) && twofa_session_2fa($u) && !(function_exists('vpn_wall_blocks') && vpn_wall_blocks($u));   // 🛡 GhostVPN-Pflicht, falls an
}

// ---------------------------------------------------------------- Rechte-Liste

function twofa_perms(): array {
    $raw = setting('twofa_perms', '');
    if ($raw === '') return TWOFA_DEFAULT_PERMS;
    $j = json_decode($raw, true);
    if (!is_array($j)) return TWOFA_DEFAULT_PERMS;   // kaputt → Standard (nie „leer“)
    return array_values(array_intersect(array_keys(PERMISSIONS), array_map('strval', $j)));
}

// ---------------------------------------------------------------- Sitzung

/**
 * Hat DIESE Anmeldung einen zweiten Faktor bewiesen? (beim Login – Code, Passkey, Stick, Wiederherstellungscode – oder später mit einer
 * Bestätigung, die twofa_session_mark() einträgt). Sitzungen ohne Angabe der Faktoren zählen nicht (fail closed).
 */
function twofa_session_proved(?array $u): bool {
    if (!$u || empty($u['id']) || session_status() !== PHP_SESSION_ACTIVE) return false;
    if ((int)($_SESSION['auth']['uid'] ?? 0) !== (int)$u['id']) return false;
    $f = $_SESSION['auth']['factors'] ?? null;
    if (!is_array($f)) return false;
    return sec_done_types($f) !== [] || twofa_rec_counts($u);
}
/** Zählt der Wiederherstellungscode dieser Anmeldung als 2FA-Nachweis? Nicht auf der Stufe „passkey“ (dort zählt nur ein echter Faktor). */
function twofa_rec_counts(?array $u): bool { return !empty($_SESSION['auth']['rec']) && $u && twofa_level($u) !== 'passkey'; }
/**
 * Stellen außerhalb von admin.php (fester Boden, guard_post, Team-Postfach …): auf der Stufe „passkey“ zusätzlich die Passkey-Bestätigung wie
 * beim Tor der Zentrale. Besitzerin/RootAdmin werden nicht zusätzlich belastet (Hauptregel). '' = weiter, sonst Grund.
 */
function twofa_pk_outside_reason(array $u): string {
    if (twofa_level($u) !== 'passkey' || roles_is_owner($u) || twofa_pk_gate_ok($u)) return '';
    return 'Deine 2FA-Stufe verlangt eine Bestätigung mit Passkey oder Sicherheitsschlüssel – bitte erst die Zentrale öffnen und dort bestätigen.';
}
/** Darf diese Sitzung Faktoren, Codes und Anmeldedaten ändern? Konten mit 2FA: nur 2FA-bewiesen oder mit frischer Passkey-Bestätigung. */
function twofa_factor_change_ok(array $u): bool {
    return !user_has_2fa($u) || twofa_session_proved($u) || webauthn_proof_classes((int)$u['id']) !== [];
}
/** Anmeldung über Discord/Telegram höchstens $ttl Sekunden alt? */
function twofa_external_fresh(array $u, int $ttl = 600): bool {
    return (int)($_SESSION['auth']['uid'] ?? 0) === (int)($u['id'] ?? -1) && time() - (int)($_SESSION['auth']['ext_at'] ?? 0) <= $ttl;
}
/** Darf jetzt Discord/Telegram verknüpft werden (neuer Weg ins Konto)? '' = ja. Ohne 2FA nur kurz nach der Anmeldung. */
function twofa_link_reason(array $u): string {
    if (user_has_2fa($u)) return twofa_factor_change_ok($u) ? '' : 'Diese Anmeldung lief ohne zweiten Faktor – bitte mit 2FA neu anmelden und dann verknüpfen.';
    $recent = (int)($_SESSION['auth']['uid'] ?? 0) === (int)$u['id'] && time() - (int)($_SESSION['auth']['login_at'] ?? 0) <= 600;
    return $recent || roles_is_owner($u) ? '' : 'Zum Verknüpfen bitte ab- und neu anmelden und es innerhalb von 10 Minuten tun.';
}
/**
 * Ist DIES eine Anmeldung, die den zweiten Faktor über den Schalter der Besitzerin übersprungen hat und ihn noch nicht nachgereicht hat?
 * (Markierung „no2fa“ setzt auth_login() – sie bleibt an der Sitzung, auch wenn der Schalter später wieder aus ist.)
 * Solche Sitzungen: Passwort/E-Mail/eigene Faktoren/API-Schlüssel/App-Anmeldungen und jede Änderung mit Recht erst nach Bestätigung.
 */
function twofa_session_unproved(array $u): bool {
    if (session_status() !== PHP_SESSION_ACTIVE || (int)($_SESSION['auth']['uid'] ?? 0) !== (int)($u['id'] ?? -1)) return false;
    // Review 2026-12-13: auch ohne Markierung, solange der Schalter für dieses Konto an ist (fail closed – z. B. wenn eine Sitzung neu
    // aufgebaut wurde und die Markierung fehlt)
    return (!empty($_SESSION['auth']['no2fa']) || twofa_is_owner_nologin($u)) && !twofa_session_proved($u);
}
/**
 * Aktionen OHNE Recht, die eine Anmeldung ohne zweiten Faktor (Schalter der Besitzerin) trotzdem ausführen darf: Abmelden, Not-Aus,
 * die Bestätigungen selbst, Ansicht/Darstellung. Alles andere (Webhooks, Profil, Tokens, Postfach …) erst nach der Bestätigung.
 */
const TWOFA_NO2FA_FREE = ['logout', 'preview_end', 'sitetheme', 'look', 'seen', 'session_revoke', 'account_logout_everywhere', 'watch_cancel', 'cancel_login',
    'lock_unlock', 'lock_ping', 'strip_optout', 'g18_optout', 'g18_revoke', 'a94_private_on', 'g18f_revoke'];   // strip_optout: 🔞 *** Freigabe zurücknehmen (Schutz steigt, inc/modules/strip.php); g18_optout/g18_revoke: 🔞 *** ausschalten/Einwilligung widerrufen (inc/modules/ghost18.php); a94_private_on: Ein-Klick-Privat an (nur eigenes Konto, inc/modules/adult94.php) – „private_off“ nie; g18f_revoke: 🔞 *** Freigaben zurücknehmen (inc/modules/ghost18feed.php)
/** Sperrgrund für eine schreibende Anfrage aus einer Anmeldung ohne zweiten Faktor ('' = weiter) – für Seiten ohne guard_post() */
function twofa_no2fa_reason(?array $u, string $action = ''): string {
    if (!$u || empty($u['id']) || !twofa_session_unproved($u)) return '';
    if (in_array($action, TWOFA_NO2FA_FREE, true) || in_array($action, TWOFA_GATE_EXEMPT, true)) return '';
    return 'Diese Anmeldung lief ohne zweiten Faktor – bitte abmelden und mit 2FA neu anmelden.';
}
/** bestätigte Faktoren in die Anmeldung übernehmen (nach Passwort + 2FA bzw. Passkey) */
function twofa_session_mark(array $u, array $types): void {
    if (session_status() !== PHP_SESSION_ACTIVE || (int)($_SESSION['auth']['uid'] ?? 0) !== (int)($u['id'] ?? -1)) return;
    $types = sec_done_types($types);
    if (!$types) return;
    $_SESSION['auth']['factors'] = array_values(array_unique(array_merge((array)($_SESSION['auth']['factors'] ?? ['password']), $types)));
    $_SESSION['auth']['mfa_at'] = time();
}
/**
 * frische Bestätigung (Passwort + 2FA, 5 Minuten – derselbe Stand wie sv_stepup_ok in inc/admin/server_tab.php). 🛡 #115 (Besitzerin 2026-12-18):
 * eine Bestätigung über das eigene GhostVPN-Gerät (Art „vpn“) zählt auch im festen Boden – außer in den Ausnahmen ($scope '2fa' = 2FA-Hebel,
 * 'vpn'), Entscheidung in vpn_2fa_session_ok() (inc/modules/ghostvpn.php). Ohne das Modul: nie (fail closed).
 */
function twofa_fresh_ok(?array $u, string|bool $scope = ''): bool {
    return twofa_admin_ok($u);   // 2026-12-19: keine frische Bestätigung mehr – 2FA-Anmeldung genügt ($scope ohne Wirkung)
}
/** fester Boden: '' = frisch bestätigt, sonst deutscher Grund (ohne 2FA: einrichten; sonst: bestätigen) */
function twofa_floor_reason(?array $u, string|bool $scope = ''): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if (twofa_admin_ok($u)) return twofa_pk_outside_reason($u);
    return twofa_admin_reason($u);
}

/** Grund, warum twofa_admin_ok() nein sagt (deutsch) */
function twofa_admin_reason(?array $u): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    $full = user_load((int)$u['id']);
    if (!$full || !user_has_2fa($full)) return 'Das geht nur mit Zwei-Faktor-Anmeldung – richte sie unter „Mein Konto → Zwei-Faktor“ ein (Authenticator-App, Passkey oder Sicherheitsschlüssel) und melde dich neu an.';
    if (twofa_session_2fa($u) && function_exists('vpn_wall_blocks') && vpn_wall_blocks($u)) return vpn_wall_reason($u);
    return 'Diese Anmeldung lief ohne zweiten Faktor – bitte abmelden und mit 2FA neu anmelden.';
}

/** Braucht eine Änderung mit diesem Recht eine 2FA-bewiesene Anmeldung? */
function twofa_perm_needs_proof(array $u, ?string $perm): bool {
    if ($perm === null || $perm === '') return false;
    if (in_array($perm, twofa_perms(), true)) return true;
    if (twofa_session_unproved($u)) return true;   // Anmeldung ohne 2FA (Schalter) – auch wenn der Schalter inzwischen aus ist
    // 🔐 Besitzerin 2026-12-19 („wer Zentrale-Rechte hat, braucht 2FA im Konto und beim Login“): Konten mit Rechten der Zentrale ändern mit
    // Rechten auch AUSSERHALB von admin.php (guard_post auf nexus*.php, botdash … ) nur aus einer 2FA-Anmeldung (Review 2026-12-19)
    if (twofa_admin_rights($u)) return true;
    return TWOFA_RANK[twofa_level($u)] >= TWOFA_RANK['heikel'];
}
/**
 * Aktion aus der Anfrage (Formularfeld „action“ bzw. „act“). Fail closed: nennen beide Felder etwas anderes oder ist eines kein Text, gilt
 * keine Aktion ('' – nie eine Ausnahme). Sonst könnte eine Anmeldung ohne 2FA mit action=logout (Ausnahme) eine Seite erreichen, die „act“
 * auswertet und etwas ganz anderes tut.
 */
function twofa_request_action(?array $post = null): string {
    $post ??= $_POST;
    $a = $post['action'] ?? null; $b = $post['act'] ?? null;
    if (($a !== null && !is_string($a)) || ($b !== null && !is_string($b))) return '';
    if ($a !== null && $b !== null && $a !== $b) return '';
    return (string)($a ?? $b ?? '');
}
/** Prüfung für guard_post(): '' = weiter, sonst deutscher Grund (403) */
function twofa_guard(?array $u, ?string $perm, string $action = ''): string {
    if (!$u) return '';
    if (($perm === null || $perm === '') && !empty($u['id'])) return twofa_no2fa_reason($u, $action);   // ohne Recht: nur Anmeldungen ohne 2FA (Schalter)
    if (!twofa_perm_needs_proof($u, $perm)) return '';
    if (in_array($action, TWOFA_GATE_EXEMPT, true)) return '';
    if (twofa_session_proved($u)) return twofa_pk_outside_reason($u);
    $full = user_load((int)$u['id']) ?: $u;
    if (!user_has_2fa($full)) return 'Dafür braucht dein Konto eine Zwei-Faktor-Anmeldung (Authenticator-App, Passkey oder Sicherheitsschlüssel) – unter „Mein Konto → Zwei-Faktor“ einrichten.';
    return 'Diese Anmeldung lief ohne zweiten Faktor – bitte abmelden und mit 2FA neu anmelden.';
}

// ---------------------------------------------------------------- Ändern (nur die Besitzerin)

/** Änderung als festes Argument (signiert das Gerät): „rolle <id> <stufe>“ | „besitzerin ohne-2fa|mit-2fa“ | „rechte-weg <a,b>“ | „rechte-dazu <a,b>“ */
function twofa_arg_parse(string $arg): ?array {
    if (preg_match('/^rolle (\d{1,9}) (passkey|login|heikel|aus)$/', $arg, $m)) return ['kind' => 'rolle', 'rid' => (int)$m[1], 'mode' => $m[2]];
    if (preg_match('/^besitzerin-passkey (an|aus)$/', $arg, $m)) return ['kind' => 'ownpk', 'on' => $m[1] === 'an'];
    if (preg_match('/^leerlauf (\d{1,3})$/', $arg, $m) && (int)$m[1] >= TWOFA_PK_IDLE_MIN && (int)$m[1] <= TWOFA_PK_IDLE_MAX) return ['kind' => 'idle', 'min' => (int)$m[1]];
    if (preg_match('/^besitzerin (ohne-2fa|mit-2fa)$/', $arg, $m)) return ['kind' => 'besitzerin', 'on' => $m[1] === 'ohne-2fa'];
    if (preg_match('/^sperre (seite|zentrale)$/', $arg, $m)) return ['kind' => 'sperre', 'on' => $m[1] === 'seite'];
    if (preg_match('/^rechte-(weg|dazu) ([a-z0-9_.]+(?:,[a-z0-9_.]+){0,79})$/', $arg, $m)) {
        $p = explode(',', $m[2]);
        if (array_diff($p, array_keys(PERMISSIONS)) || count(array_unique($p)) !== count($p)) return null;
        return ['kind' => 'rechte', 'add' => $m[1] === 'dazu', 'perms' => $p];
    }
    return null;
}
/** senkt diese Änderung den Schutz (verglichen mit dem jetzigen Stand)? */
function twofa_change_lowers(array $c): bool {
    if ($c['kind'] === 'rolle') { $r = role_row($c['rid']); return !$r || TWOFA_RANK[$c['mode']] < TWOFA_RANK[twofa_role_level($r)]; }
    if ($c['kind'] === 'besitzerin') return $c['on'];
    if ($c['kind'] === 'ownpk') return !$c['on'];
    if ($c['kind'] === 'idle') return $c['min'] > twofa_pk_idle();
    if ($c['kind'] === 'sperre') return !$c['on'];
    return !$c['add'];
}
/** Text fürs Protokoll */
function twofa_change_label(array $c): string {
    if ($c['kind'] === 'rolle') { $r = role_row($c['rid']); return 'Rolle „' . ($r['name'] ?? '#' . $c['rid']) . '“: ' . TWOFA_MODES[$c['mode']][0]; }
    if ($c['kind'] === 'besitzerin') return $c['on'] ? 'Besitzerin: Anmeldung ohne 2FA AN' : 'Besitzerin: Anmeldung ohne 2FA AUS (2FA beim Anmelden)';
    if ($c['kind'] === 'ownpk') return $c['on'] ? 'Besitzerin: Admin-Zentrale nur mit Passkey AN' : 'Besitzerin: Admin-Zentrale nur mit Passkey AUS';
    if ($c['kind'] === 'idle') return 'Sperre nach ' . $c['min'] . ' Minuten ohne Aktivität (Passkey-Stufe: danach neue Bestätigung)';
    if ($c['kind'] === 'sperre') return $c['on'] ? 'Sperre nach Leerlauf: ganze angemeldete Seite' : 'Sperre nach Leerlauf: nur Admin-Zentrale';
    return ($c['add'] ? 'Rechte-Liste + ' : 'Rechte-Liste − ') . implode(', ', $c['perms']);
}
/** Änderung schreiben (Prüfungen macht der Aufrufer) → Meldung */
function twofa_apply(array $c, ?array $actor, string $via): string {
    if ($c['kind'] === 'rolle') {
        $r = role_row($c['rid']);
        if (!$r) throw new InvalidArgumentException('Rolle nicht gefunden.');
        $map = twofa_role_map(); $map[(int)$r['id']] = $c['mode'];
        set_setting('twofa_roles', json_encode($map, JSON_UNESCAPED_UNICODE));
    } elseif ($c['kind'] === 'ownpk') {
        $own = auth_owner_id();
        if ($own <= 0) throw new InvalidArgumentException('Keine Besitzerin eingetragen.');
        set_setting('twofa_owner_passkey', $c['on'] ? (string)$own : '');
    } elseif ($c['kind'] === 'idle') {
        set_setting('twofa_pk_idle', (string)$c['min']);
    } elseif ($c['kind'] === 'sperre') {
        set_setting('twofa_lock_site', $c['on'] ? '1' : '0');
    } elseif ($c['kind'] === 'besitzerin') {
        $own = auth_owner_id();
        if ($own <= 0) throw new InvalidArgumentException('Keine Besitzerin eingetragen.');
        set_setting('twofa_owner_nologin', $c['on'] ? (string)$own : '');
    } else {
        $cur = twofa_perms();
        $new = $c['add'] ? array_values(array_unique(array_merge($cur, $c['perms']))) : array_values(array_diff($cur, $c['perms']));
        set_setting('twofa_perms', json_encode(array_values(array_intersect(array_keys(PERMISSIONS), $new))));
    }
    audit('2FA-Hebel geändert', twofa_change_label($c) . ' · ' . $via, 'security', $actor);
    return twofa_change_label($c) . '.';
}

/**
 * Änderung anfragen (Zentrale). $me muss die Besitzerin sein (echt, keine Vorschau) und frisch bestätigt (Passwort + 2FA, sv_stepup).
 * Schutz erhöhen → sofort. Schutz senken → mit eingetragenem Freigabe-Gerät nur über ihre Geräte-Freigabe; fehlerhafte Geräte-Liste → nie;
 * ohne Freigabe-Gerät → sofort (Passwort + 2FA reichen, protokolliert). → Meldung; Fehler: InvalidArgumentException (protokolliert)
 */
function twofa_request(?array $me, string $arg): string {
    if (!$me || empty($me['id'])) throw new InvalidArgumentException('Bitte anmelden.');
    $deny = function (string $why) use ($me, $arg) { audit('2FA-Hebel: Änderung abgelehnt', mb_substr($arg, 0, 120) . ' – ' . $why, 'security', $me); throw new InvalidArgumentException($why); };
    if (!empty($me['preview'])) $deny('Nicht während „Ansicht als Rolle“.');
    if (!roles_is_owner($me)) $deny('Den 2FA-Hebel stellt nur die Besitzerin bzw. RootAdmin (eigene 2FA-Anmeldung) – Admins nicht.');
    $c = twofa_arg_parse($arg);
    if (!$c) $deny('Ungültige Angabe.');
    if ($c['kind'] === 'besitzerin' && $c['on']) $deny('Die Anmeldung ohne 2FA gibt es nicht mehr (Besitzerin 2026-12-19: die Zentrale braucht immer eine 2FA-Anmeldung).');
    if ($c['kind'] === 'rolle' && !role_row($c['rid'])) $deny('Rolle nicht gefunden.');
    // Schutz IHRES Kontos (Review 2026-12-19): „Admin-Zentrale nur mit Passkey“ der Besitzerin stellt nur sie selbst – RootAdmin nicht
    // (sonst könnte er sie aussperren oder ihren Schutz senken)
    if ($c['kind'] === 'ownpk' && !roles_is_real_owner($me)) $deny('„Nur Passkey“ der Besitzerin stellt nur sie selbst.');
    if (!twofa_fresh_ok($me, '2fa')) $deny(twofa_floor_reason($me, '2fa'));   // 🛡 Ausnahme: 2FA-Hebel nur mit echter 2FA (GhostVPN zählt nicht)
    // kein Aussperren: „nur Passkey“ für sich selbst (oder eine eigene Rolle) nur mit mindestens einem eingetragenen Passkey/Schlüssel
    $pkOn = ($c['kind'] === 'ownpk' && $c['on']) || ($c['kind'] === 'rolle' && $c['mode'] === 'passkey' && in_array($c['rid'], array_map(fn($r) => (int)$r['id'], roles_user_rows((int)$me['id'])), true));
    if ($pkOn && webauthn_count((int)$me['id']) === 0) $deny('„Nur Passkey“ geht erst mit mindestens einem eingetragenen Passkey oder Sicherheitsschlüssel (Mein Konto → Passkeys) – besser zwei, sonst sperrst du dich aus.');
    if (!twofa_change_lowers($c)) return twofa_apply($c, $me, 'Zentrale (' . (roles_is_real_owner($me) ? 'Besitzerin' : 'RootAdmin') . ', 2FA-Anmeldung)');
    if (!function_exists('fg_approvers')) require_once APP_ROOT . '/inc/modules/freigabe.php';
    $ap = fg_approvers_for($me);   // 👑 RootAdmin-Sitzung: ohne Geräte-Freigabe (Hauptregel 2026-12-19)
    if ($ap['state'] === 'fehler') $deny('Die Liste der Freigabe-Geräte ist fehlerhaft – Schutz senken geht gerade nicht (als root prüfen: ghostnode freigabe geraet).');
    if ($ap['state'] !== 'an') return twofa_apply($c, $me, 'Zentrale (' . (roles_is_real_owner($me) ? 'Besitzerin' : 'RootAdmin') . ', 2FA-Anmeldung' . (!empty($ap['root']) ? ', RootAdmin ohne Geräte-Freigabe' : ', kein Freigabe-Gerät eingetragen') . ')');
    $r = fg_create($me, TWOFA_FG_ACTION, $arg, true);
    if (!empty($r['existing'])) return 'Diese Änderung wartet schon auf deine Freigabe in der Admin-App (bis ' . date('H:i', (int)$r['expires']) . ').';
    audit('2FA-Hebel: Senken angefragt', twofa_change_label($c) . ' – wartet auf die Geräte-Freigabe der Besitzerin (Anfrage ' . $r['rid'] . ')', 'security', $me);
    return 'Schutz senken: bitte in der Admin-App auf deinem Gerät bestätigen („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann gilt: ' . twofa_change_label($c) . '.';
}

/**
 * 🆘 Notfall nur als root auf dem Server (tools/login.php „2fa-hebel-zuruecksetzen“ → ghostnode login 2fa-hebel-zuruecksetzen): Passkey-Hebel der
 * Besitzerin aus, Anmeldung ohne 2FA aus, ihre Rollen mit „nur Passkey“ → „2FA beim Anmelden“ (2FA bleibt Pflicht). Protokolliert. Nie aus dem Web.
 * → Liste der Änderungen
 */
function twofa_root_reset(): array {
    if (PHP_SAPI !== 'cli') throw new RuntimeException('Nur auf dem Server (Kommandozeile).');
    $own = auth_owner_id();
    $done = [];
    if (setting('twofa_owner_passkey', '') !== '') { set_setting('twofa_owner_passkey', ''); $done[] = 'Besitzerin: nur Passkey aus'; }
    if (setting('twofa_owner_nologin', '') !== '') { set_setting('twofa_owner_nologin', ''); $done[] = 'Besitzerin: Anmeldung ohne 2FA aus'; }
    if ($own > 0) {
        $map = twofa_role_map();
        foreach (roles_user_rows($own) as $r) if (($map[(int)$r['id']] ?? '') === 'passkey') { $map[(int)$r['id']] = 'login'; $done[] = 'Rolle „' . $r['name'] . '“: nur Passkey → 2FA beim Anmelden'; }
        set_setting('twofa_roles', json_encode($map, JSON_UNESCAPED_UNICODE));
    }
    audit('2FA-Hebel: Notfall-Rücksetzung (root, Server)', $done ? implode(' · ', $done) : 'nichts zu ändern', 'security', ['id' => null, 'username' => 'root (Server)']);
    return $done;
}
