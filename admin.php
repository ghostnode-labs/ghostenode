<?php
/**
 * Zentrale (früher „Admin-Zentrale“): für alle Mitglieder „Mein Bereich“ (Konto, Sicherheit, Postfach, Sozial/Panel), dazu je nach Recht die Verwaltung –
 * Ersteinrichtung, Login, Übersicht, Benutzer, Rollen & Rechte, Seiten, Protokoll, System, Mein Konto.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/me.php';   // 6.6: Startseite nach dem Anmelden
require_once __DIR__ . '/inc/modules/linkcheck.php';
require_once __DIR__ . '/inc/modules/countdown.php';
require_once __DIR__ . '/inc/modules/hub.php';
require_once __DIR__ . '/inc/admin/nexus_tabs.php';
require_once __DIR__ . '/inc/admin/poster_tab.php';
require_once __DIR__ . '/inc/admin/server_tab.php';
require_once __DIR__ . '/inc/admin/konto_pages.php';   // Mein Konto / System & Wartung: Unterseiten (Pillen-Untermenü, Rücksprung, alte Anker)
require_once __DIR__ . '/inc/admin/backup_tab.php';   // 💾 Backup: Server-, Cloud- und Webseiten-Backups an einer Stelle (ansehen: backup.download; auslösen: system.manage + RootAdmin)
require_once __DIR__ . '/inc/admin/vip_tab.php';
require_once __DIR__ . '/inc/admin/lic_tab.php';   // 9.0: Lizenzen & Tags (Recht licenses.manage)
require_once __DIR__ . '/inc/admin/ghostchat_tab.php';
require_once __DIR__ . '/inc/admin/pma_tab.php';   // phpMyAdmin über die Anmeldung der Webseite (Recht database.admin)
require_once __DIR__ . '/inc/admin/vrcgruppe_tab.php';   // 👥 VRChat-Gruppenkonto (Besitzerin + Step-up) und 🛡 Gruppen-Moderation (vrcgroup.moderate / vrcgroup.ban)
require_once __DIR__ . '/inc/admin/ghostsearch_tab.php';   // 🔎 GhostSearch (nur Besitzerin)
require_once __DIR__ . '/inc/admin/idcheck_tab.php';   // 🪪 Ausweis-Prüfung (18+ per Ausweis-Kopie, nur Besitzerin und RootAdmins mit 2FA-Anmeldung)
require_once __DIR__ . '/inc/admin/voice_tab.php';   // Voice 2.0: Sprachräume (Recht voice.admin)
require_once __DIR__ . '/inc/admin/voicemod_tab.php';   // 🔇 Sprach-Moderation (voice.moderate oder voice.admin)
require_once __DIR__ . '/inc/admin/market_tab.php';   // 9.3: Marktplatz 2.0 – Prüfung, Meldungen, Einstellungen (Recht market.manage)
require_once __DIR__ . '/inc/admin/creator_tab.php';   // 9.3: Creator-Seiten & Auftrags-Board (Recht creator.moderate)
require_once __DIR__ . '/inc/admin/community_tab.php';   // 9.3: Newsletter (newsletter.manage) + Kollab-Suche (collab.moderate)
require_once __DIR__ . '/inc/admin/landing_card.php';   // 🖼 Startseite: Bilder der Dienste (pages.manage)
require_once __DIR__ . '/inc/admin/movie_tab.php';   // 🎬 GhostMovie: Datenquelle, Zwischenspeicher, Schalter (movie.manage)
require_once __DIR__ . '/inc/admin/gamehub_tab.php';   // 🎮 GhostGames: Import, Feeds, Schalter, Prüf-Warteschlange (gamehub.moderate / system.manage)
require_once __DIR__ . '/inc/admin/c93_tab.php';     // 9.3: Wettbewerbe, Showcase, Tutorials (contests.manage / showcase.edit / tutorials.review)
require_once __DIR__ . '/inc/admin/w94b_tab.php';    // 9.4: Statistik (stats.view) + Hilfe-Wiki (help.edit)
require_once __DIR__ . '/inc/admin/w94_tab.php';     // 9.4: Rückmeldungen (feedback.manage) + Archiv (archive.manage)
require_once __DIR__ . '/inc/admin/avatar_tab.php';  // 9.6: Profilbilder moderieren (avatars.moderate)
require_once __DIR__ . '/inc/admin/meld18_tab.php';   // 🔞 Meldungen (nur wirksame 18+-Moderation)
require_once __DIR__ . '/inc/admin/adultpp_tab.php';   // 🔞 18++ (NUR die Besitzerin) und 📨 Team-Tickets (feedback.manage)
require_once __DIR__ . '/inc/admin/gsantrag_tab.php';  // 🎮 Anträge: Gameserver und mehr Speicher (gameserver.approve / Besitzerin)
require_once __DIR__ . '/inc/admin/legal_tab.php';   // 📜 Rechtstexte: Impressum + eigene Datenschutz-Abschnitte (system.manage / Besitzerin)
require_once __DIR__ . '/inc/admin/regeln_tab.php';   // 📜 Regel-Zentrale: Regeln je Dienst, Fassungen, Verteilen (rules.manage; 🔞 rz18_guard: Besitzerin/RootAdmin, 2FA-Anmeldung, 18+-Moderator)
require_once __DIR__ . '/inc/admin/upload_tab.php';  // 📤 GhostDrop: Zahlen, Einstellungen (system.manage), Meldungen (upload.moderate)
require_once __DIR__ . '/inc/admin/ghosttranslate_tab.php';  // 🌍 GhostTranslate: Schalter, Grenzen, Verbrauch (ghosttranslate.manage)
require_once __DIR__ . '/inc/admin/bahn_tab.php';   // GhostPlaner – Bahn: Schalter, Verbrauch (system.manage)
require_once __DIR__ . '/inc/admin/ghostlive_tab.php';  // 📺 GhostLive: Stand und Not-Stopp (live.moderate)
require_once __DIR__ . '/inc/admin/ghostlabels_tab.php';  // GhostLabels: Vergaben, Sperren, eigene Abzeichen (labels.manage / labels.flausch + 2FA)
require_once __DIR__ . '/inc/admin/ghostsky_tab.php';   // GhostSky: Konten des eigenen Bluesky-Servers (nur RootAdmin/Besitzerin)
require_once __DIR__ . '/inc/admin/ghostlinks_tab.php';  // 🔗 GhostLinks: Meldungen, Sperren, Regeln (ghostlinks.manage + 2FA)
require_once __DIR__ . '/inc/admin/dsp_tab.php';     // 9.6: Wegwerf-Mails (users.manage)
require_once __DIR__ . '/inc/admin/st_tab.php';      // 9.6: Status-Hinweise (status.manage, erbt von system.manage)
require_once __DIR__ . '/inc/admin/am_tab.php';      // 9.4: Auto-Moderation (automod.review / automod.manage) + Community-Räume (spaces.manage)
require_once __DIR__ . '/inc/admin/ext_tab.php';     // 9.6: optionale Zusatzmodule (📸 Instagram, Recht instagram.manage) – ohne Modul: „nicht installiert“
require_once __DIR__ . '/inc/admin/konto_dienste_card.php';   // Kontolöschung in den Diensten (Reiter Benutzer)
require_once __DIR__ . '/inc/admin/mailreg_tab.php';   // ✉️ GhostMail-Anträge (mail.admin / Besitzerin)
require_once __DIR__ . '/inc/admin/mailcow_card.php';   // 9.6: Karte „✉️ Mail“ in „Mein Konto“ (nur mit eingerichtetem Mailcow; Verwaltungs-Link nur mit mail.admin)
require_once __DIR__ . '/inc/admin/bans_tab.php';   // 9.6: 🚫 Banne & Sperren (Recht bans.manage)
require_once __DIR__ . '/inc/admin/logs_tab.php';
require_once __DIR__ . '/inc/admin/dns_tab.php';   // 🌐 DNS: eigene Nameserver ns1/ns2 (Aufträge an den Server-Agent, Recht system.manage + RootAdmin)
require_once __DIR__ . '/inc/admin/ghostbot_tab.php';   // 🤖 GhostBot-Plattformen (Telegram-Erlaubt-Liste, Recht discord.manage)
require_once __DIR__ . '/inc/admin/mcp_tab.php';   // 🧠 MCP-Zugänge (Tokens für KI-Clients → Obsidian-Vault; nur RootAdmins)
require_once __DIR__ . '/inc/admin/admindev_tab.php';   // 📱 Admin-Geräte (GhostNode Admin-App: Handy + Uhr; ausstellen nur RootAdmins)   // 9.6: 📋 Ereignis-Log, 🧾 Audit-Log (audit.view), 📣 Logs → Discord (system.manage)
require_once __DIR__ . '/inc/admin/debug_tab.php';   // 🐞 System → Debug (debug.*-Rechte)
require_once __DIR__ . '/inc/admin/roles_tab.php';   // 🛡️ Rollen wie bei Discord: mehrere Rollen, Rangfolge, Editor (Regeln: inc/core/roles.php)
require_once __DIR__ . '/inc/admin/nav.php';      // Aufbau wie die VRC-Nexus-App: Menü-Gruppen (eine Tabelle), Schnellinfo rechts
require_once __DIR__ . '/inc/core/accounts.php';
require_once __DIR__ . '/inc/modules/tglogin.php';   // Anmeldung mit Telegram (GhostID)
acc_schema();

/** Nur lokale Ziele für die Weiterleitung nach dem Login zulassen */
function safe_next(?string $next): string {
    return ($next && preg_match('/^[A-Za-z0-9_\-]+\.php(\?[A-Za-z0-9_\-=&%.+#]*)?$/', $next)) ? $next : 'admin.php';
}

$db = site_db();
$next = safe_next($_GET['next'] ?? $_POST['next'] ?? null);
$error = '';
$configured = auth_configured();
ip_block_check();
if (auth_has_cookie()) auth_session();
$pending = $_SESSION['auth_pending'] ?? null;
if ($pending && time() - $pending['t'] > 300) { unset($_SESSION['auth_pending']); $pending = null; }
$invite_code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['invite'] ?? $_POST['invite'] ?? '')));
// 🔐 Login-IP (ghostnode loginip): dort nur die Anmeldung für eine App (next = oauth.php?…), nie die Zentrale – Regeln in auth_login_ip_gate()
switch (auth_login_ip_gate($_SERVER, $next, $configured, is_logged_in(), isset($_GET['signup']) || isset($_POST['signup']) || isset($_GET['invite']) || isset($_POST['invite']))) {
    case 'redirect': header('Cache-Control: no-store'); header('Location: ' . $next); exit;
    case 'deny': http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); exit("Auf dieser Adresse gibt es nur die GhostID-Anmeldung für Apps.\n");
}
/** Weiterleitung ohne Rücksprung (Abbrechen, zu viele Codes, Bann): auf der Login-IP mit next=oauth.php… bzw. kurze Seite statt 404 */
$lip_go = function (string $url) use ($next): void {
    $u = auth_login_ip_url($_SERVER, $url, $next);
    if ($u === '') { header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); exit("Bitte dieses Fenster schließen und die Anmeldung in der App neu starten.\n"); }
    header('Location: ' . $u); exit;
};

// =====================================================================
// Ersteinrichtung & Login
// =====================================================================
if (!$configured) {
    $mode = 'setup';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['setup'])) {
        $u = trim($_POST['username'] ?? '');
        $error = auth_validate($u, $_POST['password'] ?? '', $_POST['password2'] ?? '');
        if (!$error && !same_origin_request()) $error = 'Anfrage abgelehnt.';
        if (!$error) {
            $id = auth_create($u, $_POST['password'], 1, $u);
            $user = user_load($id);
            auth_start_session($user);
            audit('Konto eingerichtet', 'Erster Administrator', 'security', $user);
            header('Location: admin.php?welcome=1');
            exit;
        }
    }
} elseif (!is_logged_in() && $pending) {
    // Weitere Schritte (9.7: so viele verschiedene Faktor-Arten, wie die Sicherheitsstufe verlangt): Code aus der App,
    // Passkey, Sicherheitsschlüssel – oder EIN Wiederherstellungscode als Ersatz für einen fehlenden Faktor
    $mode = 'totp';
    $locked = auth_locked_seconds();
    $pending = auth_pending() ?? $pending;
    $pv = user_load((int)$pending['uid']);
    $pv_av = $pv ? sec_available($pv) : ['totp' => false, 'passkey' => false, 'key' => false];
    $pv_done = sec_done_types((array)$pending['done']);
    $pv_need = $pv ? sec_required($pv) : 1;
    $pv_left = $pv ? sec_missing($pv_need, (array)$pending['done'], !empty($pending['rec'])) : 1;
    $pv_totp = $pv_av['totp'] && !in_array('totp', $pv_done, true);
    $pv_cls = array_values(array_filter(['passkey', 'key'], fn($c) => $pv_av[$c] && !in_array($c, $pv_done, true)));
    $pv_keys = count($pv_cls);
    $pv_rec = $pv && empty($pending['rec']) && recovery_left((int)$pv['id']) > 0;   // Codes gelten je Konto (App oder Passkey)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['totp_cancel'])) {
        unset($_SESSION['auth_pending']);
        $lip_go('admin.php');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['totp_login'])) {
        $pu = $pv;
        $code = (string)($_POST['code'] ?? '');
        $is_num = (bool)preg_match('/^\s*\d{3}\s?\d{3}\s*$/', $code);
        if ($locked) $error = 'Zu viele Fehlversuche – bitte warten.';   // Konto-Wartezeit der ersten Stufe gilt hier nicht (sonst könnten Fremde bremsen)
        elseif ($pu && ($w = auth_2fa_wait((int)$pu['id'])) > 0) $error = 'Zu viele falsche Codes – bitte ' . ($w > 90 ? ceil($w / 60) . ' Minuten' : $w . ' Sekunden') . ' warten. Mit Passkey oder Sicherheitsschlüssel geht es weiterhin.';
        elseif (!same_origin_request() || !$pu) $error = 'Anfrage abgelehnt.';
        elseif ($is_num && !$pv_totp) $error = $pv_av['totp'] ? 'Der Code aus der App ist bei dieser Anmeldung schon bestätigt – bitte einen anderen Faktor benutzen.' : 'Das ist kein gültiger Code.';
        elseif (!$is_num && !$pv_rec) $error = !empty($pending['rec']) ? 'Je Anmeldung geht nur ein Wiederherstellungscode.' : 'Das ist kein gültiger Code.';
        elseif ($how = totp_check_login($pu, $code)) {
            [$pu2, $complete] = auth_pending_add($how === 'recovery' ? 'recovery' : 'totp');
            auth_pending_ripe((int)($pu[$how === 'recovery' ? 'rec_ripe' : 'totp_ripe'] ?? 0));
            $left = null;
            if ($how === 'recovery') {
                $left = recovery_left((int)$pu['id']);
                audit('Wiederherstellungscode benutzt', 'ersetzt einen fehlenden Faktor · Stufe ' . SEC_LEVELS[sec_level($pu)][0] . ' bleibt · ' . $left . ' übrig', 'security', $pu);
            }
            if ($complete) {
                auth_pending_finish($pu, $how === 'recovery' ? 'mit Wiederherstellungscode' : '2FA');
                header('Location: ' . me_after_login($next));   // 6.6: eigene Startseite
            } else {
                header('Location: admin.php?next=' . urlencode($next) . '&msg=' . urlencode('Bestätigt – jetzt noch den nächsten Faktor.'));
            }
            // erst Sitzung sichern und antworten, dann benachrichtigen: ein hängender oder abbrechender Mailversand ändert an der Anmeldung nichts
            if ($left !== null) {
                ignore_user_abort(true);
                session_write_close();
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                recovery_used_notify($pu, $left);
            }
            exit;
        } elseif (!empty($GLOBALS['__totp_braked'])) {
            $error = 'Bitte kurz warten und dann noch einmal versuchen.';   // nicht geprüft, also auch kein Fehlversuch
        } else {
            auth_register_fail();   // der Zähler der zweiten Stufe steigt in totp_check_login()
            $_SESSION['auth_pending']['tries'] = ($pending['tries'] ?? 0) + 1;
            audit('2FA-Code falsch', 'Benutzer: ' . $pu['username'], 'security', $pu);
            if ($_SESSION['auth_pending']['tries'] >= 5) { unset($_SESSION['auth_pending']); $lip_go('admin.php?error=' . urlencode('Zu viele falsche Codes – bitte neu anmelden.')); }
            $error = 'Der Code stimmt nicht.';
        }
    }
} elseif (!is_logged_in() && (isset($_GET['signup']) || isset($_POST['signup']))) {
    // Offene Registrierung (Admin → System → Registrierung)
    $mode = 'signup';
    $locked = auth_locked_seconds();
    if (!acc_open()) $error = acc_reg_mode() === 'invite' ? 'Neue Konten gibt es gerade nur mit Einladungscode.' : 'Die Registrierung ist gerade geschlossen.';
    elseif ($locked) $error = 'Zu viele Fehlversuche – bitte warten.';
    elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
        $r = same_origin_request() ? acc_register($_POST) : 'Anfrage abgelehnt.';
        if (is_string($r)) { $error = $r; auth_register_fail(); }
        else { auth_finish_login($r, false, 'Registrierung'); require_once __DIR__ . '/inc/modules/mailcow.php'; header('Location: ' . (can('admin.access') ? 'admin.php?welcome=1' : mcow_welcome_url(current_user(), 'dashboard.php'))); exit; }
    }
} elseif (!is_logged_in() && (isset($_GET['invite']) || isset($_POST['invite']))) {
    // Registrierung mit Einladungscode
    $mode = 'register';
    $locked = auth_locked_seconds();
    $invite = ($locked || $invite_code === '') ? null : invite_find($invite_code);
    if (!$invite && !$locked && $invite_code !== '') { auth_register_fail(); $error = 'Dieser Einladungscode ist ungültig, abgelaufen oder schon aufgebraucht.'; }
    if ($locked) $error = 'Zu viele Fehlversuche – bitte warten.';
    if ($invite && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
        $u = trim($_POST['username'] ?? '');
        $error = auth_validate($u, $_POST['password'] ?? '', $_POST['password2'] ?? '');
        if (!$error && !same_origin_request()) $error = 'Anfrage abgelehnt.';
        if (!$error) {
            $d = $db->prepare('SELECT 1 FROM users WHERE username = ? COLLATE NOCASE');
            $d->execute([$u]);
            if ($d->fetchColumn() || auth_username_sperrfrist($u)) $error = 'Den Benutzernamen gibt es schon.';
        }
        if (!$error) {
            $db->beginTransaction();
            $upd = $db->prepare('UPDATE invites SET uses = uses + 1 WHERE code = ? AND uses < max_uses');
            $upd->execute([$invite['code']]);
            if ($upd->rowCount() !== 1) { $db->rollBack(); $error = 'Der Code wurde gerade aufgebraucht.'; }
            else {
                $id = auth_create($u, $_POST['password'], (int)$invite['role_id'], mb_substr(trim($_POST['display_name'] ?? ''), 0, 60));
                $db->prepare('UPDATE users SET invited_by = ?, note = ? WHERE id = ?')->execute([$invite['created_by'], 'Einladung ' . $invite['code'] . ($invite['note'] !== '' ? ' · ' . $invite['note'] : ''), $id]);
                $db->commit();
                $nu = user_load($id);
                audit('Registriert per Einladung', $u . ' · Rolle ' . $invite['role_name'] . ' · Code ' . $invite['code'], 'security', $nu);
                auth_finish_login($nu, false);
                require_once __DIR__ . '/inc/modules/mailcow.php';
                header('Location: ' . (can('admin.access') ? 'admin.php?welcome=1' : mcow_welcome_url(current_user(), 'dashboard.php')));
                exit;
            }
        }
    }
} elseif (!is_logged_in()) {
    $mode = 'login';
    $locked = auth_locked_seconds();
    if (isset($_GET['error'])) $error = (string)$_GET['error'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
        $res = false;
        if ($locked) $error = 'Zu viele Fehlversuche – bitte warten.';
        elseif (!same_origin_request()) $error = 'Anfrage abgelehnt.';
        elseif (($res = auth_login(trim($_POST['username'] ?? ''), $_POST['password'] ?? '', !empty($_POST['remember']))) === '2fa') {
            header('Location: admin.php?next=' . urlencode($next));
            exit;
        } elseif ($res) {
            // Ohne Admin-Zugang direkt zur gewünschten Seite bzw. zum Index
            header('Location: ' . me_after_login($next));   // 6.6: eigene Startseite
            exit;
        } else {
            if (!empty($_SESSION['ban_view']['ban'])) $lip_go('bann.php');   // 9.6: gebannt/gesperrt → Grund, Ende, Einspruch
            $locked = auth_locked_seconds();
            $error = $locked ? 'Zu viele Fehlversuche – Login für ' . ceil($locked / 60) . ' Minuten gesperrt.' : 'Benutzername oder Passwort falsch.';
        }
    }
} else {
    $mode = 'panel';
}

// =====================================================================
// Aktionen (angemeldet)
// =====================================================================
$me = current_user();
// 🔐 Zentrale nur mit 2FA-Anmeldung (Besitzerin 2026-12-19; setup2fa/relogin), 🛡 GhostVPN-Pflicht (vpn) und 2FA-Hebel Stufe „passkey“ (inc/core/twofa.php)
if ($mode === 'panel' && $me
    && ($tfGate = twofa_admin_gate($me, (string)($_GET['tab'] ?? ''), $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '')) !== '') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || ($_GET['sv_procs'] ?? '') === '1') {
        audit(['setup2fa' => 'Admin-Zentrale: 2FA fehlt am Konto', 'relogin' => 'Admin-Zentrale: Anmeldung ohne 2FA', 'vpn' => 'Admin-Zentrale: GhostVPN-Pflicht'][$tfGate] ?? 'Admin-Zentrale: Passkey-Bestätigung fehlt',
            'Aktion ' . mb_substr((string)($_POST['action'] ?? 'Ansicht'), 0, 60) . ' abgelehnt', 'security');
        header('Location: admin.php' . ($tfGate === 'setup' ? '?tab=account#passkeys' : ($tfGate === 'setup2fa' ? '?tab=account#tfa' : ''))); exit;
    }
    admin_twofa_gate_page($me, $tfGate);
    exit;
}
// 9.0: Prozessanzeige (htop-artig) im Bereich „🖥 Server“ – nur lesen, JSON, alle 2–3 s per fetch
if (($_GET['sv_procs'] ?? '') === '1' && $mode !== 'panel') { http_response_code(403); header('Content-Type: application/json; charset=utf-8'); exit(json_encode(['error' => 'Bitte anmelden.'])); }
if ($mode === 'panel' && ($_GET['sv_procs'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!can('system.manage') || !empty($me['preview']) || !same_origin_request()) { http_response_code(403); exit(json_encode(['error' => 'Kein Zugriff.'])); }
    session_write_close();   // parallele Seitenaufrufe nicht blockieren
    require_once __DIR__ . '/inc/modules/procs.php';
    echo json_encode(pr_report((int)$me['id'], (string)($_GET['sort'] ?? 'cpu'), mb_substr((string)($_GET['q'] ?? ''), 0, 60), sv_status()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if ($mode === 'panel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    $perm_for = [
        'toggle_nsfw' => 'settings.nsfw', 'user_save' => 'users.manage', 'user_delete' => 'users.manage', 'user_logout' => 'users.manage', 'user_bulk' => 'users.manage', 'user_pw_link' => 'users.manage',
        'role_save' => 'roles.manage', 'role_delete' => 'roles.manage', 'role_copy' => 'roles.manage', 'matrix_save' => 'roles.manage', 'preview_start' => 'roles.manage',
        'settings_save' => 'system.manage', 'privacy_save' => 'system.manage', 'support_save' => 'system.manage', 'clear_feed_cache' => 'system.manage', 'db_optimize' => 'system.manage',
        'reset_hub' => 'system.manage', 'logout_all' => 'system.manage', 'audit_prune' => 'system.manage', 'unlock_ips' => 'system.manage',
        'security_save' => 'security.manage', 'ip_add' => 'security.manage', 'ip_remove' => 'security.manage', 'ip_unlock' => 'security.manage', 'user_2fa_reset' => 'security.manage',
        'sessions_user_revoke' => 'sessions.manage', 'sessions_prune' => 'sessions.manage',
        'invite_create' => 'invites.manage', 'invite_delete' => 'invites.manage', 'announce_save' => 'announce.manage',
        'db_config' => 'database.manage', 'db_test' => 'database.manage', 'db_transfer' => 'database.manage', 'db_switch' => 'database.manage',
        'db_check' => 'database.manage', 'db_dump' => 'database.manage',
        'reg_save' => 'system.manage',
        'tasks_save' => 'system.manage', 'domains_save' => 'system.manage', 'fed_save' => 'system.manage', 'ap_save' => 'system.manage', 'task_run' => 'system.manage', 'tasks_newkey' => 'system.manage', 'backup_delete' => 'backup.download', 'backup_now' => 'backup.download',
        // Nexus (VRC Nexus: Konten, Warnliste, Community, Chat)
        'nx_service' => 'admin.access', 'nx_ban' => 'admin.access', 'nx_unban' => 'admin.access', 'nx_age_revoke' => 'nexus.age', 'nx_age_grant' => 'nexus.age', 'nx_age_grant_acc' => 'nexus.age', 'nx_age_revoke_acc' => 'nexus.age', 'nx_acc_service' => 'admin.access', 'nx_cadm' => 'nexus.community', 'nx_cron' => 'admin.access', 'nx_vrc_unlink' => 'admin.access',
        'nx_warn_settings' => 'admin.access', 'nx_warn_update' => 'admin.access', 'nx_warn_delete' => 'admin.access', 'nx_warn_clear' => 'admin.access', 'nx_warn_appeal' => 'admin.access',
        'nx_comm' => 'admin.access', 'nx_pulse_subs' => 'admin.access', 'nx_chat_remove' => 'admin.access',
        // VRChat-Poster
        'sv_do' => 'system.manage', 'sv_reauth' => 'system.manage', 'sv_fw_open' => 'system.manage', 'ps_settings' => 'posters.manage', 'ps_run' => 'posters.manage', 'ps_slot_toggle' => 'posters.manage',
    ] + array_fill_keys(VIP_ADMIN_ACTIONS, 'vip.manage') + array_fill_keys(LIC_ADMIN_ACTIONS, 'licenses.manage') + array_fill_keys(VO_ADMIN_ACTIONS, 'voice.admin') + array_fill_keys(MKT_ADMIN_ACTIONS, 'market.manage') + array_fill_keys(CR_ADMIN_ACTIONS, 'creator.moderate') + array_fill_keys(CR_VERIFY_ACTIONS, 'creator.verify')
      + array_fill_keys(NEWS_ADMIN_ACTIONS, 'newsletter.manage') + array_fill_keys(CB_ADMIN_ACTIONS, 'collab.moderate') + W94_ADMIN_ACTIONS + W94B_ADMIN_ACTIONS + AM_ADMIN_ACTIONS + AV_ADMIN_ACTIONS + UPL_ADMIN_ACTIONS + GL_ADMIN_ACTIONS + GT_ADMIN_ACTIONS + BAHN_ADMIN_ACTIONS + GS_ADMIN_ACTIONS + GLIVE_ADMIN_ACTIONS + GSA_ADMIN_ACTIONS + MRG_ADMIN_ACTIONS + DSP_ADMIN_ACTIONS + ST_ADMIN_ACTIONS + ext_admin_actions() + PLIM_ADMIN_ACTIONS + DOCS_ADMIN_ACTIONS + MSTDN_ADMIN_ACTIONS + BANS_ADMIN_ACTIONS + LOGS_ADMIN_ACTIONS + ADMDEV_ADMIN_ACTIONS + MCP_ADMIN_ACTIONS + GB_ADMIN_ACTIONS + SV_SU_ADMIN_ACTIONS + VPN_ADMIN_ACTIONS + UF_ADMIN_ACTIONS + VG_ADMIN_ACTIONS + IDC_ADMIN_ACTIONS + DR_ADMIN_ACTIONS + GCH_ADMIN_ACTIONS + HB18_ADMIN_ACTIONS + MXB_ADMIN_ACTIONS + DNS_ADMIN_ACTIONS + BK_ADMIN_ACTIONS;
    $perm_for += ROLES_ADMIN_ACTIONS;   // 🛡️ Rollen (inc/admin/roles_tab.php)
    $perm_for += array_fill_keys(VM_ADMIN_ACTIONS, can('voice.moderate') ? 'voice.moderate' : 'voice.admin');   // 🔇 eines der beiden Rechte genügt
    $perm_for += array_fill_keys(LBL_ADMIN_ACTIONS, can('labels.manage') ? 'labels.manage' : 'labels.flausch');   // GhostLabels: eines der beiden Rechte, das Modul prüft jede Aktion
    $perm_for += DEBUG_ADMIN_ACTIONS;   // 🐞 Debug: jede Aktion mit ihrem eigenen debug.*-Recht
    $perm_for += GWF_ADMIN_ACTIONS;   // 🔞 Meldungen (inc/admin/meld18_tab.php; das Modul prüft adult_mod_ok + 2FA)
    $perm_for += PP_ADMIN_ACTIONS;   // 🔞 18++ / 📨 Team-Tickets (Besitzerin bzw. Ticket-Recht prüft das Modul, Ablehnung wird protokolliert)
    $perm_for += LEGAL_ADMIN_ACTIONS;   // 📜 Rechtstexte
    $perm_for += RZ_ADMIN_ACTIONS;   // 📜 Regel-Zentrale (inc/admin/regeln_tab.php; 🔞 prüft das Modul: rz18_guard)
    $perm_for += LANDING_ADMIN_ACTIONS;   // 🖼 Startseite: Bilder der Dienste (inc/admin/landing_card.php)
    $perm_for += MV_ADMIN_ACTIONS;   // 🎬 GhostMovie (inc/admin/movie_tab.php)
    $perm_for += KDL_ADMIN_ACTIONS;   // Kontolöschung in den Diensten (inc/modules/konto_dienste.php)
    $perm_for += GH_ADMIN_ACTIONS;   // 🎮 GhostGames (inc/admin/gamehub_tab.php)
    $perm_for += GSKY_ADMIN_ACTIONS;   // GhostSky (RootAdmin/Besitzerin + 2FA prüft das Modul)
    $perm_for += DST_ADMIN_ACTIONS;   // 🧩 Dienste (inc/admin/dienste_tab.php, über sv_request; RootAdmin/Besitzerin + Step-up prüft das Modul)
    $perm_for += NCT_ADMIN_ACTIONS;   // ☁️ Nextcloud → Werkzeuge (inc/admin/nextcloud_tools.php, über sv_request)
    // Während „Ansicht als Rolle“ zählt für diese Aktionen die echte Rolle nicht – nur die Vorschau beenden geht immer.
    // 🎭 debug.preview_any: „Ansicht als Rolle“ ohne roles.manage (roles_preview_why prüft die Rolle)
    if ($act === 'preview_start' && dbg_preview_any_ok(current_user())) $perm_for[$act] = null;   // 🎭 debug.preview_any: Vorschau ohne roles.manage (roles_preview_why prüft weiter)
    guard_post($perm_for[$act] ?? null);
    $tab = $_POST['tab'] ?? 'overview';
    // Offener Passwortwechsel: nur das eigene Konto ist bedienbar
    if (!empty($me['must_change_pw']) && empty($me['preview']) && !in_array($act, ['logout', 'account_save', 'totp_begin', 'totp_confirm', 'totp_disable', 'totp_recovery', 'recovery_ack', 'wa_rename', 'wa_delete', 'wa_cls', 'sec_level', 'session_revoke', 'account_logout_everywhere', 'preview_end'], true)) {
        header('Location: admin.php?tab=account&error=' . urlencode('Bitte zuerst dein Passwort ändern.'));
        exit;
    }
    $msg = '';
    $i_am_admin = !empty($me['role_is_system']);
    /** Rangfolge (inc/core/roles.php): Konten mit gleich hoher oder höherer Rolle und die Besitzerin bearbeitet niemand sonst (sich selbst ja) */
    $assert_can_touch = function (array $target) use ($me) {
        if ((int)$target['id'] === (int)$me['id']) return;
        if ($w = roles_user_why($me, $target)) roles_deny($me, 'Konto @' . $target['username'] . ' bearbeiten', $w);
    };
    /** Rechte, die jemand vergeben darf: nur eigene (Admins: alle). Rechte, die man selbst nicht hat, bleiben unverändert. */
    $merge_perms = function (array $wanted, array $existing) use ($me, $i_am_admin): array {
        $all = array_keys(PERMISSIONS);
        $wanted = array_values(array_intersect($all, $wanted));
        if ($i_am_admin) return $wanted;
        $mine = $me['permissions'];
        return array_values(array_unique(array_merge(array_intersect($wanted, $mine), array_diff($existing, $mine))));
    };
    $role_row = function (int $rid) use ($db) {
        $st = $db->prepare('SELECT * FROM roles WHERE id = ?');
        $st->execute([$rid]);
        return $st->fetch() ?: null;
    };
    $admins_left = function (?int $except = null): int { return roles_admins_left((int)$except); };   // über alle Rollen (user_roles)

    try {
        // 🔐 Anmeldung ohne zweiten Faktor (Schalter der Besitzerin, inc/core/twofa.php): Passwort, E-Mail und eigene Faktoren erst nach einer
        // 2FA-Bestätigung dieser Anmeldung – sonst könnte, wer nur das Passwort kennt, einen eigenen Faktor eintragen oder sie aussperren
        if (in_array($act, ['account_save', 'acc_email', 'totp_begin', 'totp_confirm', 'totp_disable', 'totp_recovery', 'wa_cls'], true) && empty($me['preview'])
            && twofa_session_unproved(user_load((int)$me['id']) ?: $me) && ($act !== 'account_save' || ($_POST['password'] ?? '') !== '')) {
            audit('Konto-Änderung verweigert (2FA-Hebel)', $act . ' – Anmeldung ohne zweiten Faktor', 'security');
            throw new InvalidArgumentException('Diese Anmeldung lief ohne zweiten Faktor – bitte abmelden und mit 2FA neu anmelden, dann erneut speichern.');
        }
        // Faktoren, Codes und Anmeldedaten eines Kontos mit 2FA nur aus einer 2FA-Anmeldung oder mit frischer Passkey-Bestätigung
        // (totp_confirm ist durch den Nachweis aus totp_begin gedeckt)
        if (in_array($act, ['account_save', 'acc_email', 'acc_first_pw', 'acc_unlink', 'acc_tg_unlink', 'totp_begin', 'totp_disable', 'totp_recovery', 'wa_cls', 'wa_delete', 'sec_level'], true)
            && empty($me['preview']) && ($act !== 'account_save' || ($_POST['password'] ?? '') !== '') && !twofa_factor_change_ok(user_load((int)$me['id']) ?: $me)) {
            audit('Konto-Änderung verweigert', $act . ' – Anmeldung ohne zweiten Faktor', 'security');
            throw new InvalidArgumentException('Diese Anmeldung lief ohne zweiten Faktor – bitte mit einem Passkey bestätigen oder abmelden und mit 2FA neu anmelden.');
        }
        if (!empty($me['preview']) && (in_array($act, ['acc_email', 'acc_first_pw', 'acc_unlink', 'acc_tg_unlink', 'totp_begin', 'totp_confirm', 'totp_disable', 'totp_recovery', 'recovery_ack', 'wa_cls', 'wa_delete', 'sec_level'], true)
            || ($act === 'account_save' && ($_POST['password'] ?? '') !== '')
            || vo_admin_own($_POST, (int)$me['id']))) {
            throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
        }
        // Konto-Schutz: eigene Änderungen beobachten (Meldung + „Das war ich nicht“); Admin-Änderungen an fremden Konten nur melden
        // immer beobachten, auch in „Ansicht als Rolle“
        ks_watch((int)$me['id']);
        if (in_array($act, ['user_save', 'user_2fa_reset'], true) && (int)($_POST['id'] ?? 0) !== (int)$me['id']) ks_watch((int)($_POST['id'] ?? 0), false);
        // nur mit unreifem Faktor angemeldet: Trennen, Art ändern und eigenes 2FA zurücksetzen erst mit einer reifen Bestätigung
        if ((in_array($act, ['wa_cls', 'acc_unlink', 'acc_tg_unlink'], true) || (in_array($act, ['user_2fa_reset', 'user_save'], true) && (int)($_POST['id'] ?? 0) === (int)$me['id'] && ($act !== 'user_save' || ($_POST['password'] ?? '') !== '')))
            && ks_session_unripe() && ks_has_mature(user_load((int)$me['id'])) && !webauthn_proof_ripe((int)$me['id'])) {
            throw new InvalidArgumentException('Diese Anmeldung lief mit einem neuen Faktor, der erst 24 Stunden nach der Einrichtung als Bestätigung zählt – bitte mit deinem bisherigen Faktor neu anmelden.');
        }
        /**
         * Bestätigung am eigenen Konto (Passwort, Code oder Passkey) mit Bremse; RootAdmin/Besitzerin mit 2FA-Anmeldung: keine Abfrage (außer
         * die Anmeldung lief nur mit einem unreifen Faktor). $mature: neue Faktoren zählen erst nach 24 Stunden (kontoschutz.php).
         */
        $confirm_own = function (string $what, bool $owner_free = true, bool $mature = true) use ($me): void {
            $full = user_load((int)$me['id']);
            if ($owner_free && !ks_session_unripe() && twofa_session_proved($full) && roles_is_owner($full)) return;
            if (auth_account_wait((string)$full['username']) > 0 || auth_locked_seconds() > 0) throw new InvalidArgumentException('Zu viele Fehlversuche – bitte warten.');
            $given = (string)($_POST['confirm'] ?? $_POST['current'] ?? '');
            if (webauthn_reauth_ok($full, $given, !empty($_POST['wa_ok']), $mature)) { $GLOBALS['__ks_confirmed'] = true; return; }
            auth_register_fail(); auth_account_fail((string)$full['username'], $full);
            audit($what . ': Bestätigung falsch', '', 'security');
            if ((int)($full['pw_set'] ?? 1) === 0 && !user_has_2fa($full)) throw new InvalidArgumentException('Bitte ab- und neu mit Discord/Telegram anmelden (höchstens 10 Minuten alt) und dann erneut versuchen.');
            throw new InvalidArgumentException('Passwort oder Code ist falsch (oder Feld leer lassen und mit Passkey bestätigen).'
                . ($mature && ks_unripe_list($full) ? ' Neu eingerichtete Faktoren zählen erst nach 24 Stunden als Bestätigung.' : ''));
        };
        if ($act === 'tf_stepup') {   // früher: Passwort + 2FA erneut bestätigen – seit 2026-12-19 (Besitzerin) keine erneute Abfrage mehr
            if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
            $msg = sv_stepup($me);
            $act = '__done';
        }
        if ($act === 'tf_owner') {   // 🔐 Schalter der Besitzerin: Anmeldung mit Passwort ohne 2FA (an = Schutz sinkt → Geräte-Freigabe, falls eingetragen)
            $msg = twofa_request($me, 'besitzerin ' . (!empty($_POST['on']) ? 'ohne-2fa' : 'mit-2fa'));
            $act = '__done';
        }
        if ($act === 'tf_ownpk') {   // 🔐 eigener Hebel der Besitzerin: Admin-Zentrale nur mit Passkey (an = sofort, aus = Schutz sinkt → Geräte-Freigabe)
            $msg = twofa_request($me, 'besitzerin-passkey ' . (!empty($_POST['on']) ? 'an' : 'aus'));
            $act = '__done';
        }
        if (isset($perm_for[$act]) && strpos($act, 'nx_') === 0) { $msg = admin_nexus_post($act, $_POST); $act = '__done'; }
        if (isset(GWF_ADMIN_ACTIONS[$act])) { $msg = admin_gwf_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && strpos($act, 'ps_') === 0) { $msg = admin_poster_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && strpos($act, 'sv_') === 0) { $msg = admin_server_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && strpos($act, 'vip_') === 0) { $msg = admin_vip_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && strpos($act, 'lic_') === 0) { $msg = admin_lic_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && strpos($act, 'vo_') === 0) { $msg = admin_voice_post($act, $_POST); $act = '__done'; }
        if (in_array($act, VM_ADMIN_ACTIONS, true)) { $msg = admin_voicemod_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && strpos($act, 'mkt_') === 0) { $msg = admin_market_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && strpos($act, 'cr_') === 0) { $msg = admin_creator_post($act, $_POST); $act = '__done'; }
        if (isset($perm_for[$act]) && (strpos($act, 'news_') === 0 || strpos($act, 'cb_') === 0)) { $msg = admin_community_post($act, $_POST); $act = '__done'; }
        if (isset(W94B_ADMIN_ACTIONS[$act])) { $msg = admin_w94b_post($act, $_POST); $act = '__done'; }
        if (isset(W94_ADMIN_ACTIONS[$act])) { $msg = admin_w94_post($act, $_POST); $act = '__done'; }
        if (isset(AM_ADMIN_ACTIONS[$act])) { $msg = admin_am_post($act, $_POST); $act = '__done'; }
        if (isset(DSP_ADMIN_ACTIONS[$act])) { $msg = admin_dsp_post($act, $_POST); $act = '__done'; }   // 9.6: Wegwerf-Mails
        if (isset(ST_ADMIN_ACTIONS[$act])) { $msg = admin_st_post($act, $_POST); $act = '__done'; }   // 9.6: Status-Hinweise
        if (isset(AV_ADMIN_ACTIONS[$act])) { $msg = admin_av_post($act, $_POST); $act = '__done'; }   // 9.6: Profilbilder
        if (isset(UPL_ADMIN_ACTIONS[$act])) { $msg = admin_upl_post($act, $_POST); $act = '__done'; }   // 📤 GhostDrop
        if (isset(GT_ADMIN_ACTIONS[$act])) { $msg = admin_gt_post($act, $_POST); $act = '__done'; }   // 🌍 GhostTranslate
        if (isset(BAHN_ADMIN_ACTIONS[$act])) { $msg = admin_bahn_post($act, $_POST); $act = '__done'; }   // GhostPlaner – Bahn
        if (isset(GLIVE_ADMIN_ACTIONS[$act])) { $msg = admin_glive_post($act, $_POST); $act = '__done'; }   // 📺 GhostLive
        if (in_array($act, LBL_ADMIN_ACTIONS, true)) { $msg = admin_lbl_post($act, $_POST); $act = '__done'; }   // GhostLabels
        if (isset(GL_ADMIN_ACTIONS[$act])) { $msg = admin_gl_post($act, $_POST); $act = '__done'; }   // 🔗 GhostLinks
        if (isset(GSA_ADMIN_ACTIONS[$act])) { $msg = admin_gsa_post($act, $_POST); $act = '__done'; }   // 🎮 Anträge (Besitzerin/Recht prüft das Modul)
        if (isset(MRG_ADMIN_ACTIONS[$act])) { $msg = admin_mrg_post($act, $_POST); $act = '__done'; }   // ✉️ GhostMail-Anträge (Besitzerin/Recht prüft das Modul)
        if (isset(BANS_ADMIN_ACTIONS[$act])) { $msg = admin_bans_post($act, $_POST); $act = '__done'; }   // 9.6: Banne & Sperren
        if (isset(LOGS_ADMIN_ACTIONS[$act])) { $msg = admin_logs_post($act, $_POST); $act = '__done'; }   // 9.6: Logs → Discord
        if (isset(ADMDEV_ADMIN_ACTIONS[$act])) { $msg = admin_admindev_post($act, $_POST); $act = '__done'; }   // 📱 Admin-Geräte
        if (isset(BK_ADMIN_ACTIONS[$act])) { $msg = admin_bk_post($act, $_POST); $act = '__done'; }   // 💾 Backup: Server-Backup + Cloud-Ziele (über sv_request)
        if (isset(DNS_ADMIN_ACTIONS[$act])) { $msg = admin_dns_post($act, $_POST); $act = '__done'; }   // 🌐 DNS (über sv_request)
        if (isset(NCT_ADMIN_ACTIONS[$act])) { $msg = admin_nct_post($act, $_POST); $act = '__done'; }   // ☁️ Nextcloud-Werkzeuge (über sv_request)
        if (isset(GSKY_ADMIN_ACTIONS[$act])) { $msg = admin_gsky_post($act, $_POST); $act = '__done'; }   // GhostSky (über sv_request)
        if (array_key_exists($act, SKYS_ADMIN_ACTIONS)) { $msg = admin_skys_post($_POST); $act = '__done'; }   // Bluesky-Sicherung (nur Besitzerin, prüft das Modul)
        if (isset(DST_ADMIN_ACTIONS[$act])) { $msg = admin_dst_post($act, $_POST); $act = '__done'; }   // 🧩 Dienste (über sv_request)
        if (isset(GB_ADMIN_ACTIONS[$act])) { $msg = admin_gb_post($act, $_POST); $act = '__done'; }   // 🤖 GhostBot-Plattformen
        if (isset(MCP_ADMIN_ACTIONS[$act])) { $msg = admin_mcp_post($act, $_POST); $act = '__done'; }   // 🧠 MCP-Zugänge (RootAdmin-Prüfung in admin_mcp_post)
        if (isset(VG_ADMIN_ACTIONS[$act])) { $msg = admin_vg_post($act, $_POST); $act = '__done'; }   // 👥 VRChat-Gruppenkonto (Besitzerin/Step-up/Rechte prüft das Modul)
        if (isset(GS_ADMIN_ACTIONS[$act])) { $msg = admin_gs_post($act, $_POST); $act = '__done'; }   // 🔎 GhostSearch
        if (isset(IDC_ADMIN_ACTIONS[$act])) { $msg = admin_idc_post($act, $_POST); $act = '__done'; }
        if (isset(PP_ADMIN_ACTIONS[$act])) { $msg = admin_pp_post($act, $_POST); $act = '__done'; }   // 🔞 18++ / 📨 Team-Tickets   // 🪪 Ausweis-Prüfung (Besitzerin/RootAdmin + 2FA prüft das Modul, Ablehnung wird protokolliert)
        if (isset($perm_for[$act]) && ext_module_for_action($act) !== null) { $msg = admin_ext_post($act, $_POST); $act = '__done'; }   // 9.6: Zusatzmodule
        if (isset(PLIM_ADMIN_ACTIONS[$act])) { $msg = admin_plim_post($act, $_POST); $act = '__done'; }   // 9.6: Panel-Grenzen je Rolle (Server-Bereich)
        if (isset(DOCS_ADMIN_ACTIONS[$act])) { $msg = admin_docs_post($act, $_POST); $act = '__done'; }   // 📝 Dokumente: Supporter-Speicher
        if (isset(MSTDN_ADMIN_ACTIONS[$act])) { $msg = admin_mstdn_post($act, $_POST); $act = '__done'; }
        if (isset(DEBUG_ADMIN_ACTIONS[$act])) { $msg = admin_debug_post($act, $_POST); $act = '__done'; }
        if (isset(ROLES_ADMIN_ACTIONS[$act])) { $msg = admin_roles_post($act, $_POST); $act = '__done'; }
        if ($act === 'rl_selfcolor') { if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.'); $msg = roles_self_color((int)$me['id'], (int)($_POST['self_color'] ?? 0)); $act = '__done'; }   // Farbrolle selbst wählen (Mein Konto)   // 🛡️ Rollen (Rangfolge-Regeln in inc/core/roles.php)   // 9.6: Mastodon (Rollen, Altersfrage, Sperrliste)
        if (isset(RZ_ADMIN_ACTIONS[$act])) { $msg = admin_rz_post($act, $_POST); $act = '__done'; }   // 📜 Regel-Zentrale (Recht + Besitzerin prüft das Modul, Audit dort)
        if (isset(LEGAL_ADMIN_ACTIONS[$act])) { $msg = admin_legal_post($act, $_POST); $act = '__done'; }   // 📜 Rechtstexte (Recht + Besitzerin prüft das Modul, Audit dort)
        if (isset(LANDING_ADMIN_ACTIONS[$act])) { $msg = admin_landing_post($act, $_POST); $act = '__done'; }   // 🖼 Startseite: Bilder (Recht prüft das Modul)
        if (isset(MV_ADMIN_ACTIONS[$act])) { $msg = admin_mv_post($act, $_POST); $act = '__done'; }   // 🎬 GhostMovie (Rechte prüft das Modul)
        if (isset(KDL_ADMIN_ACTIONS[$act])) { $msg = admin_kdl_post($act, $_POST); $act = '__done'; }   // Kontolöschung in den Diensten
        if (isset(GH_ADMIN_ACTIONS[$act])) { $msg = admin_gh_post($act, $_POST); $act = '__done'; }   // 🎮 GhostGames (Rechte prüft das Modul)
        if (isset(C93_ADMIN_ACTIONS[$act])) { $msg = admin_c93_post($act, $_POST); $act = '__done'; }   // Rechte je Aktion in admin_c93_post
        switch ($act) {
            case 'ghostchat_change':
                $tab = 'ghostchat';
                $msg = gc_post($me, $_POST);
                break;
            case 'ghostchat_ann':
                $tab = 'ghostchat';
                $msg = gc_ann_post($me, $_POST);
                break;
            case 'logout':
                audit('Logout');
                auth_logout();
                header('Location: index.php?abgemeldet=1');   // dort endet auch das Push-Abo dieses Browsers (assets/js/abgemeldet.js)
                exit;

            case 'toggle_nsfw':
                $on = !site_settings()['show_nsfw'];
                save_site_setting('show_nsfw', $on);
                audit($on ? 'NSFW-Links angezeigt (nur für Verified 18+)' : 'NSFW-Links ausgeblendet (für alle)');
                header('Location: ' . safe_next($_POST['back'] ?? 'admin.php'));
                exit;

            // ----- Mein Konto -----
            case 'account_save':
                $display = mb_substr(trim($_POST['display_name'] ?? ''), 0, 60);
                $db->prepare('UPDATE users SET display_name = ? WHERE id = ?')->execute([$display, $me['id']]);
                $msg = 'Profil gespeichert.';
                if (($_POST['password'] ?? '') !== '') {
                    $row = $db->query('SELECT password_hash FROM users WHERE id = ' . (int)$me['id'])->fetchColumn();
                    if (auth_account_wait((string)$me['username']) > 0 || auth_locked_seconds() > 0) throw new InvalidArgumentException('Zu viele Fehlversuche – bitte warten.');
                    if (!password_verify((string)($_POST['current'] ?? ''), $row)) {
                        auth_register_fail(); auth_account_fail((string)$me['username'], $me);
                        audit('Passwort ändern: Bestätigung falsch', '', 'security');
                        throw new InvalidArgumentException('Das aktuelle Passwort ist falsch.');
                    }
                    $pwfull = user_load((int)$me['id']);
                    if (!ks_ripe($pwfull['pw_ripe'] ?? 0) && ks_has_mature($pwfull)) throw new InvalidArgumentException('Dein neues Passwort zählt erst 24 Stunden nach der Einrichtung als Bestätigung.');
                    if ($e = auth_validate_password($_POST['password'], $_POST['password2'] ?? '', $me['username'])) throw new InvalidArgumentException($e);
                    if (password_verify($_POST['password'], $row)) throw new InvalidArgumentException('Das neue Passwort muss sich vom alten unterscheiden.');
                    $db->prepare("UPDATE users SET password_hash = ?, password_changed = datetime('now','localtime'), must_change_pw = 0 WHERE id = ?")
                       ->execute([password_hash($_POST['password'], PASSWORD_DEFAULT), $me['id']]);
                    user_bump_sessions((int)$me['id']);   // alle Sitzungen und Push-Geräte; diese Anmeldung beginnt gleich neu
                    auth_start_session(user_load((int)$me['id']), !empty($_SESSION['auth']['remember']));
                    audit('Eigenes Passwort geändert', '', 'security');
                    $msg = 'Passwort geändert – andere Geräte wurden abgemeldet. Push-Meldungen bei Bedarf neu einschalten.';
                }
                break;

            // ----- Registrierung & Discord-Anmeldung (Admin → System) -----
            case 'reg_save':
                $m = (string)($_POST['reg_mode'] ?? 'invite');
                // zuerst verschlüsseln: geht das nicht, wird gar nichts gespeichert
                $dsec = ($sec = trim((string)($_POST['dlogin_secret'] ?? ''))) !== '' ? crypto_encrypt('dlogin', $sec) : null;
                set_setting('reg_mode', isset(ACC_REG_MODES[$m]) ? $m : 'invite');
                $rid = (int)($_POST['reg_role'] ?? 0);
                $rr = $rid ? $role_row($rid) : null;
                if ($rr && (int)$rr['is_system']) throw new InvalidArgumentException('Neue Konten dürfen nie automatisch Administrator werden.');
                if ($rr && role_kind($rr) !== 'normal') throw new InvalidArgumentException('Registrierung nur mit einer normalen Rolle (nicht „Gast“, Trenner, Farb- oder verwaltete Rolle).');
                if ($rr && array_intersect(role_permissions($rid), roles_restricted_grant_perms())) throw new InvalidArgumentException('Neue Konten bekommen nie automatisch ein 18+-Recht („18+ Darkroom“, „18+-Moderator“ …) – bitte eine Rolle ohne dieses Recht wählen.');
                // nur Rollen, deren Rechte man selbst (dauerhaft) hat – sonst käme man über ein neues Konto an fremde Rechte; die schon eingestellte bleibt
                if ($rr && !roles_actor_all($me) && $rid !== (int)setting('reg_role', '0') && ($lack = array_diff(role_permissions($rid), uperm_role_perms($me))))
                    throw new InvalidArgumentException('Diese Rolle hat Rechte, die du selbst nicht hast (' . implode(', ', array_slice($lack, 0, 3)) . ').');
                set_setting('reg_role', (string)($rr ? $rid : 0));
                set_setting('reg_email', !empty($_POST['reg_email']) ? '1' : '0');
                $ru = trim((string)($_POST['reg_rules_url'] ?? ''));
                set_setting('reg_rules_url', preg_match('#^https://\S{4,300}$#', $ru) ? $ru : '');
                set_setting('dlogin_on', !empty($_POST['dlogin_on']) ? '1' : '0');
                set_setting('dlogin_email', !empty($_POST['dlogin_email']) ? '1' : '0');
                $cid = trim((string)($_POST['dlogin_client_id'] ?? ''));
                if ($cid !== '' && !preg_match('/^\d{15,22}$/', $cid)) throw new InvalidArgumentException('Die Client-ID besteht nur aus Ziffern.');
                set_setting('dlogin_client_id', $cid);
                if ($dsec !== null) set_setting('dlogin_secret', $dsec);
                if (!empty($_POST['dlogin_secret_clear'])) set_setting('dlogin_secret', '');
                $rd = trim((string)($_POST['dlogin_redirect'] ?? ''));
                set_setting('dlogin_redirect', preg_match('#^https://[\w.\-]+(:\d+)?/\S*$#', $rd) ? $rd : '');
                audit('Registrierung/Discord-Anmeldung geändert', 'Modus ' . acc_reg_mode() . ' · Discord ' . (setting('dlogin_on', '0') === '1' ? 'an' : 'aus'), 'warn');
                $msg = 'Registrierung & Discord-Anmeldung gespeichert.' . (acc_reg_mode() === 'open' && !acc_reg_role() ? ' Ohne Standardrolle bleibt die offene Registrierung zu.' : '');
                break;

            // ----- Mein Konto: Discord & E-Mail -----
            case 'acc_unlink':
                acc_unlink_discord(user_load((int)$me['id']));
                audit('Discord getrennt', '', 'security');
                $msg = 'Discord getrennt.';
                break;
            case 'acc_tg_unlink':   // Anmeldung mit Telegram trennen (inc/modules/tglogin.php)
                tgl_unlink(user_load((int)$me['id']));
                audit('Telegram getrennt', '', 'security');
                try { require_once __DIR__ . '/inc/modules/telegram18.php'; t18_on_unlink(user_load((int)$me['id'])); } catch (Throwable $e) { /* Bot gleicht ohnehin alle 5 Minuten ab */ }
                $msg = 'Telegram getrennt.';
                break;
            case 'acc_first_pw':
                // nur kurz nach einer Anmeldung mit Discord/Telegram, sonst mit Code oder Passkey (webauthn_reauth_ok)
                if (!twofa_external_fresh($me)) $confirm_own('Erstes Passwort setzen', false);
                if ($e = acc_set_first_password(user_load((int)$me['id']), (string)($_POST['password'] ?? ''), (string)($_POST['password2'] ?? ''))) throw new InvalidArgumentException($e);
                $msg = 'Passwort gesetzt – du kannst dich jetzt auch mit Benutzername und Passwort anmelden.';
                break;
            case 'acc_email':
                $em = trim((string)($_POST['email'] ?? ''));
                if ($em !== '' && !filter_var($em, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Die E-Mail-Adresse sieht ungültig aus.');
                if ($em !== '' && strcasecmp($em, (string)($me['email'] ?? '')) !== 0) {   // 9.6: Wegwerf-Adressen sperren (nur bei Änderung)
                    require_once __DIR__ . '/inc/modules/disposable.php';
                    if (($de = dsp_check_email($em)) !== '') throw new InvalidArgumentException($de);
                }
                if (strcasecmp($em, (string)($me['email'] ?? '')) !== 0) $confirm_own('E-Mail ändern');
                if (strcasecmp($em, (string)($me['email'] ?? '')) !== 0) $db->prepare('UPDATE users SET email_verified = 0 WHERE id = ?')->execute([$me['id']]);   // neue Adresse = unbestätigt (Passwort-Links nur an bestätigte)
                $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([mb_substr($em, 0, 190), $me['id']]);
                $msg = 'E-Mail gespeichert.';
                break;

            // ----- Zwei-Faktor (eigenes Konto) -----
            case 'totp_begin':
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                if ((string)user_load((int)$me['id'])['totp_secret'] !== '') throw new InvalidArgumentException('Es ist schon eine Authenticator-App eingerichtet – bitte zuerst ausschalten, dann neu einrichten.');
                $confirm_own('Authenticator-App einrichten', true, false);
                $_SESSION['totp_setup'] = totp_new_secret();
                $_SESSION['totp_setup_ok'] = ['uid' => (int)$me['id'], 'at' => time()];
                $msg = '';
                header('Location: admin.php?tab=account&totp=setup#tfa');
                exit;

            case 'totp_confirm':
                $sec = (string)($_SESSION['totp_setup'] ?? '');
                $ok0 = $_SESSION['totp_setup_ok'] ?? null;
                if ($sec === '' || !is_array($ok0) || (int)$ok0['uid'] !== (int)$me['id'] || time() - (int)$ok0['at'] > 900) throw new InvalidArgumentException('Bitte die Einrichtung neu starten.');
                if (!totp_verify($sec, (string)($_POST['code'] ?? ''))) {
                    header('Location: admin.php?tab=account&totp=setup&error=' . urlencode('Der Code stimmt nicht – Uhrzeit am Handy prüfen und erneut versuchen.') . '#tfa');
                    exit;
                }
                if ((string)user_load((int)$me['id'])['totp_secret'] !== '') throw new InvalidArgumentException('Es ist schon eine Authenticator-App eingerichtet – bitte zuerst ausschalten, dann neu einrichten.');
                $tf_had = user_has_2fa(user_load((int)$me['id']) ?: $me);
                $_SESSION['totp_codes'] = totp_enable((int)$me['id'], $sec, $tf_had);   // Codes eines Passkey-Kontos nicht still ersetzen
                unset($_SESSION['totp_setup'], $_SESSION['totp_setup_ok']);
                // 🔐 erster zweiter Faktor gerade mit gültigem Code bewiesen → diese Anmeldung zählt als 2FA-Anmeldung (sonst müsste man sich nach
                // der Pflicht-Einrichtung der Zentrale sofort neu anmelden). Wer schon 2FA hatte, kommt hier ohnehin nur aus einer 2FA-Anmeldung hin.
                if (!$tf_had) twofa_session_mark(user_load((int)$me['id']) ?: $me, ['totp']);
                audit('Zwei-Faktor-Anmeldung eingeschaltet', '', 'security');
                header('Location: admin.php?tab=account&' . ($_SESSION['totp_codes'] ? 'totp=codes#notfallcodes' : 'msg=' . urlencode('Authenticator-App eingerichtet. Deine Wiederherstellungscodes gelten weiter.') . '#tfa'));
                exit;

            case 'totp_disable':
            case 'totp_recovery':
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                if ($act === 'totp_recovery' && !user_has_2fa(user_load((int)$me['id']))) throw new InvalidArgumentException('Wiederherstellungscodes gibt es erst mit Authenticator-App, Passkey oder Sicherheitsschlüssel.');
                // Passwort, Code oder Passkey (webauthn_reauth_ok; Stufe „passkey“: nur frischer Passkey) – mit Bremse
                $confirm_own($act === 'totp_recovery' ? 'Wiederherstellungscodes' : 'Zwei-Faktor ausschalten', false);
                if ($act === 'totp_disable') {
                    if ($b = webauthn_factor_remove_block(user_load((int)$me['id']), 'totp')) throw new InvalidArgumentException($b . ' (Sicherheit → Richtlinie)');
                    totp_disable((int)$me['id']);
                    audit('Zwei-Faktor-Anmeldung ausgeschaltet', '', 'security');
                    $msg = 'Zwei-Faktor-Anmeldung ausgeschaltet.';
                } else {
                    $_SESSION['totp_codes'] = recovery_issue((int)$me['id']);
                    audit('Neue Wiederherstellungscodes erzeugt', '', 'security');
                    header('Location: admin.php?tab=account&totp=codes#notfallcodes');
                    exit;
                }
                break;

            case 'recovery_ack':
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                recovery_ack((int)$me['id']);
                $msg = 'Wiederherstellungscodes gesichert.';
                break;

            // ----- 9.7: Passkeys & Sicherheitsschlüssel (eigenes Konto; Hinzufügen läuft über webauthn.php) -----
            case 'wa_rename':
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                $wk = webauthn_get((int)$me['id'], (int)($_POST['id'] ?? 0));
                if (!$wk) throw new InvalidArgumentException('Diesen Schlüssel gibt es nicht (mehr).');
                webauthn_rename((int)$me['id'], (int)$wk['id'], (string)($_POST['name'] ?? ''));
                audit('Passkey umbenannt', $wk['name'] . ' → ' . webauthn_clean_name((string)($_POST['name'] ?? ''), 'Schlüssel'), 'info');
                $msg = 'Name gespeichert.';
                break;

            case 'wa_cls':   // unklare Art nur zur strengeren „Sicherheitsschlüssel“ korrigieren
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                $wk = webauthn_get((int)$me['id'], (int)($_POST['id'] ?? 0));
                webauthn_set_class((int)$me['id'], (int)($_POST['id'] ?? 0), (string)($_POST['cls'] ?? ''));
                audit('Passkey-Art geändert', ($wk['name'] ?? '') . ' → Sicherheitsschlüssel', 'security');
                $msg = 'Als Sicherheitsschlüssel eingetragen.';
                break;

            case 'sec_level':   // 9.7: Sicherheitsstufe (Standard / 2FA / 3FA / 4FA) – jede Änderung mit den Faktoren der aktuellen Stufe
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                $full = user_load((int)$me['id']);
                if (auth_account_wait((string)$full['username']) > 0 || auth_locked_seconds() > 0) throw new InvalidArgumentException('Zu viele Fehlversuche – bitte warten.');
                $mature = ks_has_mature($full);   // neue Faktoren zählen erst nach der Reifezeit
                $proof = $mature && !webauthn_proof_ripe((int)$full['id']) ? [] : webauthn_proof_take((int)$full['id']);
                if ((string)$full['password_hash'] !== '' && (!$mature || ks_ripe($full['pw_ripe'] ?? 0)) && password_verify((string)($_POST['current'] ?? ''), (string)$full['password_hash'])) $proof[] = 'password';
                $code = trim((string)($_POST['code'] ?? ''));
                if ($code !== '' && preg_match('/^\d{3}\s?\d{3}$/', $code) && (string)$full['totp_secret'] !== '' && (!$mature || ks_ripe($full['totp_ripe'] ?? 0)) && totp_check_login($full, $code) === 'totp') $proof[] = 'totp';
                $old_level = sec_level($full);
                $new_level = (string)($_POST['level'] ?? '');
                try { sec_set_level($full, $new_level, $proof); }
                catch (InvalidArgumentException $e) {
                    if (!in_array('password', $proof, true) || sec_missing(sec_required($full), $proof) > 0) { auth_register_fail(); auth_account_fail((string)$full['username'], $full); }
                    audit('Sicherheitsstufe: Änderung abgelehnt', SEC_LEVELS[$old_level][0] . ' → ' . (SEC_LEVELS[$new_level][0] ?? '?') . ' · ' . $e->getMessage(), 'security');
                    throw $e;
                }
                $_SESSION['auth']['factors'] = array_values(array_unique(array_merge((array)($_SESSION['auth']['factors'] ?? ['password']), $proof)));
                audit('Sicherheitsstufe geändert', SEC_LEVELS[$old_level][0] . ' → ' . SEC_LEVELS[$new_level][0] . ' · bestätigt mit ' . implode(' + ', $proof), 'security');
                $msg = 'Sicherheitsstufe: ' . SEC_LEVELS[$new_level][0] . '.';
                break;

            case 'wa_delete':
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                $full = user_load((int)$me['id']);
                if (auth_account_wait((string)$full['username']) > 0 || auth_locked_seconds() > 0) throw new InvalidArgumentException('Zu viele Fehlversuche – bitte warten.');
                if (!webauthn_reauth_ok($full, (string)($_POST['confirm'] ?? ''), !empty($_POST['wa_ok']), true)) {
                    auth_register_fail(); auth_account_fail((string)$full['username'], $full);
                    audit('Passkey entfernen: Bestätigung falsch', '', 'security');
                    throw new InvalidArgumentException('Zum Entfernen bitte mit Passwort, 2FA-Code oder einem Passkey bestätigen.' . (ks_unripe_list($full) ? ' Neu eingerichtete Faktoren zählen erst nach 24 Stunden als Bestätigung.' : ''));
                }
                $wk = webauthn_delete($full, (int)($_POST['id'] ?? 0));
                audit('Passkey entfernt', $wk['name'] . ' · ' . webauthn_kind_label($wk), 'security');
                $msg = '„' . $wk['name'] . '“ entfernt.';
                break;

            case 'session_revoke':
                $sid = (string)($_POST['sid'] ?? '');
                $st = $db->prepare('SELECT s.user_id, u.username FROM user_sessions s JOIN users u ON u.id = s.user_id WHERE s.id = ?');
                $st->execute([$sid]);
                $row = $st->fetch();
                if (!$row) break;
                if ((int)$row['user_id'] !== (int)$me['id'] && !can('sessions.manage')) throw new InvalidArgumentException('Fremde Sitzungen darfst du nicht beenden.');
                if ((int)$row['user_id'] !== (int)$me['id']) $assert_can_touch(user_load((int)$row['user_id']));
                $db->prepare('DELETE FROM user_sessions WHERE id = ?')->execute([$sid]);
                audit('Sitzung beendet', $row['username'] . ($sid === current_session_id() ? ' (eigene)' : ''), 'security');
                $msg = 'Sitzung beendet.';
                break;

            case 'sessions_user_revoke':
                $uid = (int)($_POST['id'] ?? 0);
                if ($u = user_load($uid)) { $assert_can_touch($u); user_bump_sessions($uid); }
                if ($uid === (int)$me['id']) auth_start_session(user_load($uid), !empty($_SESSION['auth']['remember']));
                audit('Alle Sitzungen eines Benutzers beendet', $u['username'] ?? '#' . $uid, 'security');
                $msg = 'Alle Sitzungen beendet.';
                break;

            case 'sessions_prune':
                $n = $db->exec("DELETE FROM user_sessions WHERE last_seen < datetime('now','localtime','-" . max(1, (int)($_POST['days'] ?? 14)) . " days')");
                $msg = "$n alte Sitzungen entfernt.";
                break;

            // ----- Ansicht als Rolle -----
            case 'preview_start':
                $r = $role_row((int)($_POST['id'] ?? 0));
                if (!$r) break;
                if (($pwhy = roles_preview_why($me, $r)) !== '') roles_deny($me, 'Ansicht als „' . $r['name'] . '“', $pwhy);
                $_SESSION['auth']['preview'] = (int)$r['id'];
                audit('Ansicht als Rolle', $r['name']);
                header('Location: dashboard.php');
                exit;

            case 'preview_end':
                unset($_SESSION['auth']['preview']);
                header('Location: admin.php?tab=roles&msg=' . urlencode('Vorschau beendet.'));
                exit;

            // ----- ⌚ Uhr verbinden (Fluffogotchi auf der Nexus Watch; inc/modules/watchpet.php) – jedes Konto, nie in der Rollen-Vorschau -----
            case 'watch_check':
            case 'watch_confirm':
            case 'watch_cancel':
            case 'watch_revoke':
                if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
                require_once __DIR__ . '/inc/modules/watchpet.php';
                $tab = 'account';
                if ($act === 'watch_check') {
                    $wi = wp_pair_lookup((int)$me['id'], (string)($_POST['code'] ?? ''));
                    $_SESSION['wp_check'] = ['code' => $wi['code'], 'name' => $wi['name'], 'until' => $wi['expires'], 'created' => $wi['created'], 'from' => $wi['from']];
                    $msg = 'Uhr „' . $wi['name'] . '“ gefunden – bitte unten bestätigen.';
                } elseif ($act === 'watch_confirm') {
                    $wc = $_SESSION['wp_check'] ?? null; unset($_SESSION['wp_check']);
                    if (!is_array($wc) || (int)$wc['until'] < time()) throw new InvalidArgumentException('Bitte den Code erneut eingeben.');
                    $wi = wp_pair_confirm($me, (string)$wc['code']);
                    $msg = 'Uhr „' . $wi['name'] . '“ ist verbunden – sie meldet sich gleich von selbst.';
                } elseif ($act === 'watch_cancel') {
                    unset($_SESSION['wp_check']); $msg = 'Abgebrochen.';
                } else {
                    $n = wp_revoke((int)$me['id'], max(1, (int)($_POST['id'] ?? 0)));
                    audit('Uhr getrennt (Fluffogotchi)', $n . ' Gerät(e)', 'security');
                    $msg = $n ? 'Uhr getrennt – ihr Zugang gilt ab sofort nicht mehr.' : 'Nichts zu trennen.';
                }
                break;

            case 'account_logout_everywhere':
                $hadPush = false; try { require_once __DIR__ . '/inc/core/webpush.php'; $hadPush = (bool)webpush_list((int)$me['id']); } catch (Throwable $e) { /* Push optional */ }
                user_bump_sessions((int)$me['id']);
                auth_start_session(user_load((int)$me['id']), !empty($_SESSION['auth']['remember']));
                audit('Andere Geräte abgemeldet', '', 'security');
                $msg = 'Alle anderen Sitzungen wurden beendet.';
                try { if (webpush_delete_all((int)$me['id']) || $hadPush) $msg .= ' Push-Meldungen bei Bedarf neu einschalten.'; } catch (Throwable $e) { /* Push optional */ }
                break;

            // ----- Benutzer -----
            case 'user_save':
                $uid = (int)($_POST['id'] ?? 0);
                $username = trim($_POST['username'] ?? '');
                $role = (int)($_POST['role_id'] ?? 0);
                $active = !empty($_POST['active']) ? 1 : 0;
                $display = mb_substr(trim($_POST['display_name'] ?? ''), 0, 60);
                $note = mb_substr(trim($_POST['note'] ?? ''), 0, 200);
                $pw = (string)($_POST['password'] ?? '');
                // Rollen bestehender Konten ändern sich nur über die Rollen-Chips (user_role_add/_remove); neue Konten bekommen EINE Startrolle
                if (!$uid) {
                    $nr = $role_row($role);
                    if (!$nr) throw new InvalidArgumentException('Bitte eine Rolle wählen.');
                    if (role_kind($nr) !== 'normal') throw new InvalidArgumentException('Startrolle muss eine normale Rolle sein.');
                    if ($w = roles_assign_why($me, ['id' => 0, 'username' => ''], $nr, admin_roles_ctx())) roles_deny($me, 'Neues Konto mit Rolle „' . $nr['name'] . '“', $w);
                }
                $expires = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['expires_at'] ?? '') ? $_POST['expires_at'] . ' 23:59:59' : null;
                $must = !empty($_POST['must_change_pw']) ? 1 : 0;
                if (!preg_match('/^[\p{L}\p{N}_.\-]{3,32}$/u', $username)) throw new InvalidArgumentException('Benutzername: 3–32 Zeichen (Buchstaben, Zahlen, _ . -).');
                // 9.6: Systemadressen (admin, contact, no-reply …) sind für neue Namen gesperrt – ein bestehendes Konto darf seinen Namen behalten
                if (auth_username_reserved($username)) { $keep = $uid ? user_load($uid) : null; if (!$keep || mb_strtolower((string)$keep['username']) !== mb_strtolower($username)) throw new InvalidArgumentException('Dieser Benutzername ist für Systemadressen reserviert – bitte einen anderen wählen.'); }
                $alt = $uid ? (string)(user_load($uid)['username'] ?? '') : '';
                if (mb_strtolower($alt) !== mb_strtolower($username) && auth_username_sperrfrist($username)) throw new InvalidArgumentException('Dieser Name gehörte einem gelöschten Konto und ist noch gesperrt (12 Monate). Besitzerin und RootAdmins können ihn unter „Gesperrte Namen“ freigeben.');
                // 👑 Namen auf der RootAdmin-Liste bekommt kein anderes Konto (sonst wird es RootAdmin mit allen Rechten) – eigener Name bleibt
                if (roles_su_name_blocked($username, $uid)) { audit('Benutzername abgelehnt (RootAdmin-Liste)', mb_substr($username, 0, 40), 'security'); throw new InvalidArgumentException('Den Benutzernamen gibt es schon.'); }
                $dupe = $db->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE AND id <> ?');
                $dupe->execute([$username, $uid]);
                if ($dupe->fetchColumn()) throw new InvalidArgumentException('Den Benutzernamen gibt es schon.');
                if ($uid) {
                    // Den letzten aktiven Administrator nicht entmachten
                    $was = user_load($uid);
                    if (!$was) throw new InvalidArgumentException('Benutzer nicht gefunden.');
                    $assert_can_touch($was);
                    if ($active && !$was['active'] && ban_user_banned($uid)) throw new InvalidArgumentException('Dieses Konto ist gebannt bzw. gesperrt – bitte in „Banne“ aufheben.');   // 9.6
                    if ($was['role_is_system'] && $was['active'] && !$active && $admins_left($uid) === 0) throw new InvalidArgumentException('Es muss mindestens ein aktiver Administrator bleiben.');
                    if ($uid === roles_owner_id() && !$active) throw new InvalidArgumentException('Das Konto der Besitzerin bleibt aktiv.');
                    $rescue = '';
                    if ($pw !== '') {
                        if ($w = uperm_takeover_why($me, $was)) roles_deny($me, 'Passwort von @' . $was['username'] . ' setzen', $w);
                        if ($e = auth_validate_password($pw, $pw, $username)) throw new InvalidArgumentException($e);
                        if ($uid !== (int)$me['id']) $rescue = ks_rescue($uid);   // neues Passwort für ein fremdes Konto: vor dem Schließen die Zugänge seit der Änderung beenden
                    }
                    // Eingriff an einem fremden Konto (Name/Ablauf): ein älterer Rückgängig-Link darf ihn nicht zurücknehmen
                    if ($uid !== (int)$me['id'] && ((string)$was['username'] !== $username || (string)($was['expires_at'] ?? '') !== (string)($expires ?? ''))) ks_close($uid);
                    $db->prepare('UPDATE users SET username = ?, display_name = ?, active = ?, note = ?, expires_at = ?, must_change_pw = ? WHERE id = ?')->execute([$username, $display, $active, $note, $expires, $must, $uid]);
                    $role = (int)$was['role_id'];
                    if ($pw !== '') {
                        if ($uid !== (int)$me['id']) ks_close($uid);
                        $db->prepare("UPDATE users SET password_hash = ?, password_changed = datetime('now','localtime') WHERE id = ?")->execute([password_hash($pw, PASSWORD_DEFAULT), $uid]);
                        // eigenes Passwort über die Benutzerverwaltung: wie jedes neue erst nach der Reifezeit eine Bestätigung
                        if ($uid === (int)$me['id']) $db->prepare('UPDATE users SET pw_ripe = ? WHERE id = ?')->execute([ks_now() + KS_RIPE, $uid]);
                    }
                    if (strtolower((string)$was['username']) !== strtolower($username)) {   // 9.7: alte Mail-Adresse bleibt 90 Tage als Alias
                        require_once __DIR__ . '/inc/modules/inbox.php';
                        try { if (inbox_alias_on_rename($uid, (string)$was['username'], $username)) audit('Postfach: alte Adresse bleibt Alias', $was['username'] . ' → ' . $username . ' (' . MAIL_ALIAS_DAYS . ' Tage)', 'info'); } catch (Throwable $e) { error_log('inbox alias: ' . $e->getMessage()); }
                    }
                    if ($pw !== '' || !$active || (int)$was['role_id'] !== $role) user_bump_sessions($uid, $pw === '' && (bool)$active);   // neu anmelden lassen; nur Rollenwechsel behält die Push-Geräte
                    if (!$active) { try { require_once __DIR__ . '/inc/modules/vrchat.php'; vrc_nexus_revoke_gn($uid); } catch (Throwable $e) { /* ohne VRChat-Modul */ } try { require_once __DIR__ . '/inc/modules/watchpet.php'; wp_revoke_user($uid); } catch (Throwable $e) { /* Furry Hub nie benutzt */ } }   // über GhostID verbundene Nexus-Geräte widerrufen
                    if (!$active || !$was['active']) { require_once __DIR__ . '/inc/modules/me.php'; me_ap_sync($uid); }   // 9.2: deaktiviert → Fediverse-Profil sofort weg
                    if ($uid === (int)$me['id']) auth_start_session(user_load($uid), !empty($_SESSION['auth']['remember']));
                    audit('Benutzer geändert', $username . ($active ? '' : ' · deaktiviert') . ($pw !== '' ? ' · Passwort neu gesetzt' : ''), 'security');
                    $msg = 'Benutzer „' . $username . '“ gespeichert.' . ($rescue !== '' ? ' ' . $rescue : '');
                } else {
                    if ($e = auth_validate_password($pw, $pw, $username)) throw new InvalidArgumentException($e);
                    $new = auth_create($username, $pw, $role, $display);
                    $db->prepare('UPDATE users SET active = ?, note = ?, expires_at = ?, must_change_pw = ? WHERE id = ?')->execute([$active, $note, $expires, $must, $new]);
                    audit('Benutzer angelegt', $username . ' · Rolle #' . $role, 'security');
                    $msg = 'Benutzer „' . $username . '“ angelegt.';
                }
                break;

            case 'user_delete':
                $uid = (int)($_POST['id'] ?? 0);
                $u = user_load($uid);
                if (!$u) break;
                if ($uid === (int)$me['id']) throw new InvalidArgumentException('Du kannst dich nicht selbst löschen.');
                $assert_can_touch($u);
                if ($u['role_is_system'] && $admins_left($uid) === 0) throw new InvalidArgumentException('Es muss mindestens ein aktiver Administrator bleiben.');
                require_once __DIR__ . '/inc/modules/konto_loeschen.php';
                if ($why = kl_verboten($uid)) throw new InvalidArgumentException($why);
                $open = konto_loeschen($u);
                audit('Benutzer gelöscht', kl_pseudonym($uid), 'security');
                $msg = 'Benutzer „' . $u['username'] . '“ gelöscht.' . ($open ? ' Ein Teil der Daten ließ sich noch nicht entfernen – wird automatisch nachgeholt (Ereignis-Log).' : '') . ' Die Konten in den angeschlossenen Diensten löscht der Server als Nächstes.';
                break;

            case 'user_pw_link':   // 🔑 Neues Passwort senden: Einmal-Link an die eigenen Kanäle des Kontos (inc/modules/pwlink.php) – der Admin sieht weder Token noch Passwort
                require_once __DIR__ . '/inc/modules/pwlink.php';
                try { $r = pwl_send($me, (int)($_POST['id'] ?? 0)); } catch (PwlError $e) { throw new InvalidArgumentException($e->getMessage()); }
                if (!empty($r['none'])) throw new InvalidArgumentException('Kein Zustellweg – bitte Passwort erzeugen und persönlich weitergeben. (Das Konto hat keine bestätigte E-Mail-Adresse.)');
                $msg = 'Link zum Setzen eines neuen Passworts gesendet: ' . implode(', ', $r['to']) . (in_array('inbox', $r['sent'], true) ? ' + Hinweis im Postfach' : '') . ' · gültig 24 Stunden, einmal nutzbar.';
                break;

            case 'user_logout':
                $uid = (int)($_POST['id'] ?? 0);
                if ($u = user_load($uid)) $assert_can_touch($u);
                user_bump_sessions($uid);
                if ($uid === (int)$me['id']) auth_start_session(user_load($uid), !empty($_SESSION['auth']['remember']));
                audit('Sitzungen eines Benutzers beendet', '#' . $uid, 'security');
                $msg = 'Alle Sitzungen des Benutzers wurden beendet.';
                break;

            case 'user_bulk':
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
                $op = (string)($_POST['op'] ?? '');
                if (!$ids) throw new InvalidArgumentException('Bitte zuerst Benutzer auswählen.');
                $done = 0; $remove = []; $open = 0;
                $db->beginTransaction();
                foreach ($ids as $uid) {
                    $u = user_load($uid);
                    if (!$u) continue;
                    $assert_can_touch($u);
                    $self = $uid === (int)$me['id'];
                    switch ($op) {
                        case 'activate': if (ban_user_banned($uid)) continue 2; $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$uid]); break;   // 9.6: Gebannte nur über „🚫 Banne“
                        case 'deactivate':
                            if ($self) continue 2;
                            if ($u['role_is_system'] && $admins_left($uid) === 0) throw new InvalidArgumentException('Es muss mindestens ein aktiver Administrator bleiben.');
                            $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$uid]);
                            user_bump_sessions($uid);
                            try { require_once __DIR__ . '/inc/modules/vrchat.php'; vrc_nexus_revoke_gn($uid); } catch (Throwable $e) { /* ohne VRChat-Modul */ }   // über GhostID verbundene Nexus-Geräte widerrufen
                            try { require_once __DIR__ . '/inc/modules/watchpet.php'; wp_revoke_user($uid); } catch (Throwable $e) { /* Furry Hub nie benutzt */ }   // ⌚ Uhr-Tokens
                            break;
                        case 'logout': if (!$self) user_bump_sessions($uid); break;
                        case 'must_change': $db->prepare('UPDATE users SET must_change_pw = 1 WHERE id = ?')->execute([$uid]); break;
                        case 'role':   // Rolle HINZUFÜGEN (mehrere Rollen je Konto; Regeln in roles_assign)
                            if (!can('roles.manage')) throw new InvalidArgumentException('Rollen vergeben braucht das Recht „Rollen verwalten“.');
                            if (in_array((int)($_POST['role_id'] ?? 0), $u['role_ids'] ?? [], true)) continue 2;
                            roles_assign($me, $uid, (int)($_POST['role_id'] ?? 0), admin_roles_ctx());
                            break;
                        case 'expire':
                            $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') ? $_POST['date'] . ' 23:59:59' : null;
                            if ($uid !== (int)$me['id']) { ks_watch($uid, false); ks_close($uid); }
                            $db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([$d, $uid]);
                            break;
                        case 'delete':
                            if ($self) continue 2;
                            if ($u['role_is_system'] && $admins_left($uid) === 0) throw new InvalidArgumentException('Es muss mindestens ein aktiver Administrator bleiben.');
                            require_once __DIR__ . '/inc/modules/konto_loeschen.php';
                            if ($why = kl_verboten($uid)) throw new InvalidArgumentException($why);
                            $remove[] = $u;   // erst nach dem Prüfen ALLER Konten und außerhalb der Transaktion löschen
                            break;
                        default: throw new InvalidArgumentException('Unbekannte Aktion.');
                    }
                    $done++;
                }
                $db->commit();
                foreach ($remove as $u) if (konto_loeschen($u)) $open++;
                $labels = ['activate' => 'aktiviert', 'deactivate' => 'deaktiviert', 'logout' => 'abgemeldet', 'must_change' => 'müssen Passwort ändern', 'role' => 'Rolle hinzugefügt', 'expire' => 'Ablaufdatum gesetzt', 'delete' => 'gelöscht'];
                audit('Sammelaktion Benutzer', $done . ' × ' . ($labels[$op] ?? $op), 'security');
                $msg = $done . ' Benutzer: ' . ($labels[$op] ?? $op) . '.' . ($open ? ' Bei ' . $open . ' ließ sich ein Teil der Daten noch nicht entfernen – wird automatisch nachgeholt (Ereignis-Log).' : '') . ($op === 'delete' ? ' Die Konten in den angeschlossenen Diensten löscht der Server als Nächstes.' : '');
                break;

            case 'user_2fa_reset':
                $u = user_load((int)($_POST['id'] ?? 0));
                if (!$u) break;
                $assert_can_touch($u);
                if ($w = uperm_takeover_why($me, $u)) roles_deny($me, 'Zwei-Faktor von @' . $u['username'] . ' zurücksetzen', $w);
                $rescue = '';
                if ((int)$u['id'] !== (int)$me['id']) { $rescue = ks_rescue((int)$u['id']); ks_close((int)$u['id']); }
                totp_disable((int)$u['id']);
                $wn = webauthn_delete_all((int)$u['id']);   // 9.7: auch Passkeys/Sicherheitsschlüssel + Sicherheitsstufe zurück auf Standard
                $db->prepare("UPDATE users SET sec_level = '' WHERE id = ?")->execute([(int)$u['id']]);
                audit('Zwei-Faktor zurückgesetzt', $u['username'] . ($wn ? ' · ' . $wn . ' Passkey(s) entfernt' : ''), 'security');
                $msg = 'Zwei-Faktor für „' . $u['username'] . '“ zurückgesetzt.' . ($rescue !== '' ? ' ' . $rescue : '');
                break;

            // ----- Rollen -----
            case 'role_save':   // ältere Formulare: über die neuen Regeln (inc/core/roles.php)
                $rid = (int)($_POST['id'] ?? 0);
                if (!$rid) { $rid = roles_create($me, ['name' => (string)($_POST['name'] ?? ''), 'color' => (string)($_POST['color'] ?? ''), 'description' => (string)($_POST['description'] ?? '')]); $msg = 'Rolle angelegt.'; break; }
                $msg = roles_update($me, $rid, ['name' => (string)($_POST['name'] ?? ''), 'color' => (string)($_POST['color'] ?? ''), 'description' => (string)($_POST['description'] ?? '')]);
                $rr = $role_row($rid);
                if ($rr && !$rr['is_system'] && role_kind($rr) === 'normal') roles_set_perms($me, $rid, (array)($_POST['perms'] ?? []));
                break;

            case 'role_copy':
                roles_duplicate($me, (int)($_POST['id'] ?? 0));
                $msg = 'Rolle kopiert.';
                break;

            case 'matrix_save':
                $grid = (array)($_POST['m'] ?? []); $n = 0;
                foreach (array_keys((array)($_POST['present'] ?? [])) as $rid) { roles_set_perms($me, (int)$rid, array_keys((array)($grid[$rid] ?? []))); $n++; }
                $msg = $n . ' Rollen gespeichert.';
                break;

            // ----- Einladungen -----
            case 'invite_create':
                $r = $role_row((int)($_POST['role_id'] ?? 0));
                if (!$r) throw new InvalidArgumentException('Bitte eine Rolle wählen.');
                if (role_kind($r) !== 'normal') throw new InvalidArgumentException('Einladungen nur mit einer normalen Rolle.');
                if ($w = roles_assign_why($me, ['id' => 0, 'username' => ''], $r, admin_roles_ctx())) roles_deny($me, 'Einladung mit Rolle „' . $r['name'] . '“', $w);
                $code = invite_new((int)$r['id'], (int)($_POST['max_uses'] ?? 1), (int)($_POST['days'] ?? 7), mb_substr(trim($_POST['note'] ?? ''), 0, 120), $me['username']);
                audit('Einladung erstellt', $code . ' · Rolle ' . $r['name'], 'security');
                header('Location: admin.php?tab=invites&new=' . $code);
                exit;

            case 'invite_delete':
                $db->prepare('DELETE FROM invites WHERE code = ?')->execute([(string)($_POST['code'] ?? '')]);
                audit('Einladung gelöscht', (string)($_POST['code'] ?? ''));
                $msg = 'Einladung gelöscht.';
                break;

            // ----- Sicherheit -----
            case 'security_save':
                set_setting('pw_min', (string)max(8, min(64, (int)($_POST['pw_min'] ?? 8))));
                set_setting('pw_classes', (string)max(0, min(4, (int)($_POST['pw_classes'] ?? 0))));
                set_setting('pw_max_age', (string)max(0, min(3650, (int)($_POST['pw_max_age'] ?? 0))));
                set_setting('pw_common', !empty($_POST['pw_common']) ? '1' : '0');
                set_setting('pw_admin_2fa', !empty($_POST['pw_admin_2fa']) ? '1' : '0');
                audit('Sicherheits-Richtlinie gespeichert', 'min ' . setting('pw_min') . ' · Zeichenarten ' . setting('pw_classes') . ' · Höchstalter ' . setting('pw_max_age') . ' T.', 'security');
                $msg = 'Richtlinie gespeichert.';
                break;

            case 'ip_add':
                $ip = ip_rule_normalize((string)($_POST['ip'] ?? ''));
                if ($ip === '') throw new InvalidArgumentException('Ungültige Adresse. Beispiele: 203.0.113.7 · 203.0.113.0/24 · 2001:db8::/48');
                if (ip_match(client_ip(), $ip)) throw new InvalidArgumentException('Damit würdest du dich selbst aussperren (deine Adresse: ' . client_ip() . ').');
                $hours = (int)($_POST['hours'] ?? 0);
                $rules = array_values(array_filter(ip_rules(), function ($r) use ($ip) { return $r['ip'] !== $ip; }));
                $rules[] = ['ip' => $ip, 'note' => mb_substr(trim($_POST['note'] ?? ''), 0, 120), 'added' => date('Y-m-d H:i:s'), 'by' => $me['username'],
                            'until' => $hours > 0 ? date('Y-m-d H:i:s', time() + $hours * 3600) : ''];
                set_setting('ip_block', json_encode($rules, JSON_UNESCAPED_UNICODE));
                $db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
                audit('IP gesperrt', $ip . ($hours ? " · $hours Std." : ' · dauerhaft'), 'security');
                $msg = $ip . ' gesperrt.';
                break;

            case 'ip_remove':
                $ip = (string)($_POST['ip'] ?? '');
                set_setting('ip_block', json_encode(array_values(array_filter(ip_rules(), function ($r) use ($ip) { return $r['ip'] !== $ip; })), JSON_UNESCAPED_UNICODE));
                audit('IP-Sperre aufgehoben', $ip, 'security');
                $msg = 'Sperre für ' . $ip . ' aufgehoben.';
                break;

            case 'ip_unlock':
                $db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([(string)($_POST['ip'] ?? '')]);
                audit('Login-Sperre aufgehoben', (string)($_POST['ip'] ?? ''), 'security');
                $msg = 'Login-Sperre aufgehoben.';
                break;

            // ----- Ankündigung -----
            case 'announce_save':
                $text = mb_substr(trim($_POST['text'] ?? ''), 0, 500);
                $until = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $_POST['until'] ?? '') ? str_replace('T', ' ', $_POST['until']) . ':00' : '';
                $a = ['text' => isset($_POST['clear']) ? '' : $text, 'level' => in_array($_POST['level'] ?? '', ['info', 'success', 'warn', 'danger'], true) ? $_POST['level'] : 'info',
                      'until' => $until, 'audience' => in_array($_POST['audience'] ?? '', ['all', 'users', 'guests'], true) ? $_POST['audience'] : 'all',
                      'dismissible' => !empty($_POST['dismissible']), 'id' => substr(md5($text . $until . microtime()), 0, 10)];
                set_setting('announcement', json_encode($a, JSON_UNESCAPED_UNICODE));
                audit($a['text'] === '' ? 'Ankündigung entfernt' : 'Ankündigung gesetzt', mb_substr($a['text'], 0, 80));
                $msg = $a['text'] === '' ? 'Ankündigung entfernt.' : 'Ankündigung ist jetzt sichtbar.';
                break;

            case 'role_delete':
                $msg = roles_delete($me, (int)($_POST['id'] ?? 0));
                break;

            // ----- System -----
            case 'settings_save':
                save_site_setting('site_title', mb_substr(trim($_POST['site_title'] ?? '') ?: 'Startseite', 0, 60));
                save_site_setting('site_tagline', mb_substr(trim($_POST['site_tagline'] ?? ''), 0, 120));
                $maint = !empty($_POST['maintenance']);
                if ($maint !== site_settings()['maintenance']) audit($maint ? 'Wartungsmodus EIN' : 'Wartungsmodus AUS', '', 'warn');
                save_site_setting('maintenance', $maint);
                try { require_once __DIR__ . '/inc/modules/sozapi.php'; sozapi_state_changed('maintenance'); } catch (Throwable $e) { /* GhostSocials-Meldung optional */ }
                $dt = function ($v) { return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', (string)$v) ? str_replace('T', ' ', $v) . ':00' : ''; };
                set_setting('maintenance_from', $dt($_POST['maintenance_from'] ?? ''));
                set_setting('maintenance_until', $dt($_POST['maintenance_until'] ?? ''));
                save_site_setting('maintenance_message', mb_substr(trim($_POST['maintenance_message'] ?? ''), 0, 300) ?: 'Wir sind gleich wieder da.');
                set_setting('maintenance_notice_h', (string)max(0, min(168, (int)($_POST['maintenance_notice_h'] ?? 24))));   // 9.0: Vorankündigung
                $msg = 'Einstellungen gespeichert.';
                break;

            case 'privacy_save':   // Datenschutzerklärung: Angaben zum Verantwortlichen (inc/modules/privacy.php)
                require_once __DIR__ . '/inc/modules/privacy.php';
                privacy_save($_POST);
                audit('Datenschutz-Angaben geändert', '', 'info');
                $msg = 'Angaben für die Datenschutzerklärung gespeichert.';
                break;

            case 'support_save':   // ☕ Tip Us, Hoster-Fußzeile, Affiliate-Link (inc/core/support.php)
                require_once __DIR__ . '/inc/core/support.php';
                support_save($_POST);
                audit('Unterstützen-Links geändert', '', 'info');
                $msg = 'Einstellungen für Spendenknopf und Hoster-Hinweis gespeichert.';
                break;

            case 'clear_feed_cache':
                require_once __DIR__ . '/inc/modules/feed.php';
                $r = feed_refresh(null, true);
                audit('Feeds neu geladen');
                $msg = 'Alle Feeds wurden neu abgerufen' . (is_array($r) && isset($r['new']) ? ' – ' . (int)$r['new'] . ' neue Einträge.' : '.');
                break;

            case 'db_optimize':
                db_load_modules();
                $before = 0; $after = 0;
                foreach (array_keys(DB_MODULES) as $m) { $before += db_size(db_get($m)); db_optimize(db_get($m)); clearstatcache(); $after += db_size(db_get($m)); }
                audit('Datenbank optimiert');
                $msg = 'Datenbank optimiert (' . round($before / 1024) . ' → ' . round($after / 1024) . ' KB).';
                break;

            // ---------- Aufgabenplaner & automatische Backups ----------
            case 'tasks_save':
                require_once __DIR__ . '/inc/core/tasks.php';
                set_setting('tasks_mode', in_array($_POST['tasks_mode'] ?? '', ['pseudo', 'cron', 'off'], true) ? $_POST['tasks_mode'] : 'pseudo');
                foreach (array_keys(TASKS) as $tid) {
                    set_setting("task_{$tid}_on", !empty($_POST['task_on'][$tid]) ? '1' : '0');
                    $ev = (int)($_POST['task_every'][$tid] ?? 0);
                    if (isset(TASK_INTERVALS[$ev])) set_setting("task_{$tid}_every", (string)$ev);
                }
                set_setting('backup_keep', (string)max(1, min(60, (int)($_POST['backup_keep'] ?? 7))));
                // 8.1: Status-Webhook (Störungsmeldungen) – nur https; leer = aus
                $sw = trim((string)($_POST['status_webhook'] ?? ''));
                if ($sw === '' || preg_match('#^https://[^\s]{8,500}$#', $sw)) set_setting('status_webhook', $sw);
                $se = trim((string)($_POST['status_email'] ?? ''));
                if ($se === '' || filter_var($se, FILTER_VALIDATE_EMAIL)) set_setting('status_email', $se);
                if (($_POST['status_webhook_secret'] ?? '') === 'new') set_setting('status_webhook_secret', 'whsec_' . bin2hex(random_bytes(24)));
                set_setting('audit_keep_days', (string)max(30, min(3650, (int)($_POST['audit_keep_days'] ?? 365))));
                audit('Aufgabenplaner gespeichert');
                $msg = 'Aufgaben gespeichert.';
                break;
            case 'task_run':
                require_once __DIR__ . '/inc/core/tasks.php';
                $tid = (string)($_POST['task'] ?? '');
                if (!isset(TASKS[$tid])) throw new InvalidArgumentException('Unbekannte Aufgabe.');
                $res = tasks_run([$tid], true);
                if (!$res) throw new InvalidArgumentException('Es läuft gerade schon eine Aufgabe – bitte gleich noch einmal.');
                audit('Aufgabe von Hand gestartet', TASKS[$tid][1] . ': ' . $res[$tid]['text']);
                if (!$res[$tid]['ok']) throw new InvalidArgumentException(TASKS[$tid][1] . ': ' . $res[$tid]['text']);
                $msg = TASKS[$tid][0] . ' ' . TASKS[$tid][1] . ': ' . $res[$tid]['text'] . ' (' . $res[$tid]['seconds'] . ' s)';
                break;
            // ---------- 9.2: Fediverse / ActivityPub (nur Inhaber) ----------
            case 'ap_save': {
                if (empty($me['role_is_system'])) throw new InvalidArgumentException('Nur der Inhaber darf ActivityPub ändern.');
                require_once __DIR__ . '/inc/modules/activitypub.php';
                try { $msg = ap_admin_action($_POST); } catch (RuntimeException $e) { throw new InvalidArgumentException($e->getMessage()); }
                audit('ActivityPub', (string)($_POST['do'] ?? '') . ' – ' . $msg);
                break;
            }
            // ---------- 8.1: Föderation (nur Inhaber) ----------
            case 'fed_save': {
                if (empty($me['role_is_system'])) throw new InvalidArgumentException('Nur der Inhaber darf die Föderation ändern.');
                require_once __DIR__ . '/inc/modules/federation.php';
                $do = (string)($_POST['do'] ?? '');
                if ($do === 'toggle') { set_setting('fed_on', fed_on() ? '0' : '1'); if (fed_on()) fed_keypair(); $msg = fed_on() ? 'Föderation eingeschaltet.' : 'Föderation ausgeschaltet.'; audit($msg); }
                elseif ($do === 'add') { $pp = fed_peer_add((string)($_POST['url'] ?? '')); try { $n = fed_pull($pp['url']); $msg = 'Partner „' . $pp['name'] . '“ eingetragen, ' . $n . ' Einträge übernommen.'; } catch (Throwable $e) { $msg = 'Partner eingetragen, erster Abgleich fehlgeschlagen: ' . $e->getMessage(); } }
                elseif ($do === 'remove') { fed_peer_remove((string)($_POST['url'] ?? '')); $msg = 'Partner entfernt.'; }
                elseif ($do === 'remote') { set_setting('fed_remote', fed_remote_on() ? '0' : '1'); $msg = fed_remote_on() ? '18+-Prüfung für Fernsteuerung über Partner an.' : '18+-Prüfung über Partner aus.'; audit($msg); }
                elseif ($do === 'pull') { try { $msg = 'Abgeglichen: ' . fed_pull((string)($_POST['url'] ?? '')) . ' Einträge.'; } catch (RuntimeException $e) { throw new InvalidArgumentException($e->getMessage()); } }
                break;
            }
            // ---------- 8.1: Domains & Weiterleitungen (nur Inhaber – falsche Einträge könnten die Seite unerreichbar machen) ----------
            case 'domains_save': {
                if (empty($me['role_is_system'])) throw new InvalidArgumentException('Nur der Inhaber darf Domains ändern.');
                require_once __DIR__ . '/inc/modules/domains.php';
                $old = []; foreach (dom_cfg()['redirects'] as $r) $old[$r['from']] = (int)$r['hits'];
                $doms = []; foreach (preg_split('/\R/', (string)($_POST['dom_list'] ?? '')) as $l) { $p = preg_split('/\s+/', trim($l)); if ($p[0] === '') continue; $doms[] = ['host' => $p[0], 'mode' => in_array(strtolower($p[1] ?? ''), ['ausliefern', 'serve'], true) ? 'serve' : 'redirect']; }
                $reds = []; foreach (preg_split('/\R/', (string)($_POST['dom_redirects'] ?? '')) as $l) { $p = preg_split('/\s+/', trim($l)); if ($p[0] === '') continue; $f = '/' . trim(strtolower($p[0]), '/'); $reds[] = ['from' => $f, 'to' => $p[1] ?? '', 'code' => (int)($p[2] ?? 302), 'hits' => $old[$f] ?? 0]; }
                $main = dom_host((string)($_POST['dom_main'] ?? ''));
                $here = dom_host((string)($_SERVER['HTTP_HOST'] ?? ''));
                $cfg = dom_clean(['main' => $main, 'https' => !empty($_POST['dom_https']), 'domains' => $doms, 'redirects' => $reds]);
                if ($here !== '' && $main !== '' && $here !== $main && !in_array($here, array_column($cfg['domains'], 'host'), true) && dom_valid_host($here)) $msg = 'Hinweis: Du bist gerade über ' . $here . ' hier – diese Domain steht nicht in der Liste und wird nicht umgeleitet. ';
                dom_save($cfg);
                audit('Domains & Weiterleitungen gespeichert', ($main ?: '–') . ' · ' . count($cfg['domains']) . ' Domains · ' . count($cfg['redirects']) . ' Weiterleitungen');
                $msg = ($msg ?? '') . 'Domains & Weiterleitungen gespeichert.';
                break;
            }
            case 'tasks_newkey':
                set_setting('tasks_key', bin2hex(random_bytes(16)));
                audit('Cron-Schlüssel erneuert', '', 'security');
                $msg = 'Neuer Cron-Schlüssel erstellt – die alte Adresse funktioniert nicht mehr.';
                break;
            case 'backup_now':
                require_once __DIR__ . '/inc/core/backup.php';
                $r = backup_auto(max(1, (int)setting('backup_keep', '7')));
                if (!$r['ok']) throw new InvalidArgumentException('Backup fehlgeschlagen (fehlt die ZIP-Erweiterung?).');
                audit('Backup erstellt', $r['name']);
                $msg = 'Backup ' . $r['name'] . ' erstellt (' . round($r['size'] / 1024) . ' KB).';
                break;
            case 'backup_restore':   // 8.1: nur das Besitzer-Konto; vorher automatisch ein Sicherheits-Backup
                require_once __DIR__ . '/inc/core/backup.php';
                if (empty(current_user()['role_is_system'])) throw new InvalidArgumentException('Nur das Besitzer-Konto darf wiederherstellen.');
                if (($fw = twofa_floor_reason($me)) !== '') throw new InvalidArgumentException($fw);   // 🧱 fester Boden: frisches Passwort + 2FA
                if (($_POST['confirm'] ?? '') !== 'WIEDERHERSTELLEN') throw new InvalidArgumentException('Zur Bestätigung WIEDERHERSTELLEN eintippen.');
                $src = '';
                if (!empty($_FILES['zip']['tmp_name']) && is_uploaded_file($_FILES['zip']['tmp_name'])) $src = $_FILES['zip']['tmp_name'];
                else $src = (string)backup_file((string)($_POST['name'] ?? ''));
                if ($src === '' || !is_file($src)) throw new InvalidArgumentException('Backup nicht gefunden.');
                $parts = array_values(array_intersect(['db', 'json', 'uploads'], (array)($_POST['parts'] ?? ['db', 'json'])));
                if (!$parts) throw new InvalidArgumentException('Mindestens einen Teil wählen.');
                $r = backup_restore($src, $parts);
                audit('Backup wiederhergestellt', ($_POST['name'] ?? 'Upload') . ' · ' . implode(',', $parts) . ' · Sicherheits-Backup ' . $r['safety'], 'warn');
                $msg = 'Wiederhergestellt: ' . $r['db'] . ' Datenbank(en), ' . $r['json'] . ' JSON-Dateien, ' . $r['uploads'] . ' Bilder. Vorheriger Stand liegt als ' . $r['safety'] . ' bereit.';
                break;
            case 'backup_delete':
                require_once __DIR__ . '/inc/core/backup.php';
                $bf = backup_file((string)($_POST['name'] ?? ''));
                if (!$bf) throw new InvalidArgumentException('Backup nicht gefunden.');
                unlink($bf);
                audit('Backup gelöscht', basename($bf), 'warn');
                $msg = 'Backup gelöscht.';
                break;

            // ---------- Datenbank (SQLite / MySQL) ----------
            case 'db_config':
            case 'db_test':
                $new = ['host' => trim($_POST['db_host'] ?? ''), 'port' => (int)($_POST['db_port'] ?? 3306), 'name' => trim($_POST['db_name'] ?? ''),
                        'user' => trim($_POST['db_user'] ?? ''), 'prefix' => trim($_POST['db_prefix'] ?? ''), 'socket' => trim($_POST['db_socket'] ?? '')];
                if (($_POST['db_pass'] ?? '') !== '') $new['pass'] = (string)$_POST['db_pass'];
                if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $new['name'])) throw new InvalidArgumentException('Bitte einen gültigen Datenbanknamen angeben.');
                if (!preg_match('/^[a-z0-9_]{0,16}$/i', $new['prefix'])) throw new InvalidArgumentException('Präfix: nur Buchstaben, Ziffern und _ (max. 16).');
                if ($act === 'db_test') {
                    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) throw new InvalidArgumentException('Auf dem Server fehlt die PHP-Erweiterung pdo_mysql.');
                    try { $t = db_mysql_connect(array_merge(db_config(), $new)); }
                    catch (PDOException $e) { throw new InvalidArgumentException('Verbindung fehlgeschlagen: ' . preg_replace('/^SQLSTATE\[\w+\] \[\d+\] /', '', $e->getMessage())); }
                    $msg = 'Verbindung klappt – ' . $t->getAttribute(PDO::ATTR_SERVER_VERSION) . '. (Noch nicht gespeichert.)';
                    break;
                }
                if (db_is_mysql() && ($new['name'] !== db_config()['name'] || $new['prefix'] !== db_config()['prefix'] || $new['host'] !== db_config()['host']))
                    throw new InvalidArgumentException('MySQL ist gerade aktiv – Zugangsdaten bitte erst nach dem Zurückschalten auf SQLite ändern (oder Passwort allein).');
                db_config_save($new);
                audit('Datenbank-Zugang gespeichert', $new['user'] . '@' . ($new['socket'] ?: $new['host']) . '/' . $new['name'], 'security');
                $msg = 'MySQL-Zugang gespeichert.';
                break;

            case 'db_transfer':
                $to = ($_POST['to'] ?? '') === 'mysql' ? 'mysql' : 'sqlite';
                if (empty($_POST['overwrite_ok'])) throw new InvalidArgumentException('Bitte bestätigen, dass die Tabellen im Ziel überschrieben werden dürfen.');
                if ($to === db_driver()) throw new InvalidArgumentException('Das ist bereits die aktive Datenbank.');
                if ($to === 'mysql') {
                    if (db_config()['name'] === '') throw new InvalidArgumentException('Bitte zuerst den MySQL-Zugang speichern.');
                    try { db_mysql_connect(db_config()); } catch (PDOException $e) { throw new InvalidArgumentException('MySQL nicht erreichbar: ' . $e->getMessage()); }
                }
                $lines = [];
                try {
                    $sum = db_transfer(db_driver(), $to, function ($l) use (&$lines) { $lines[] = $l; });
                } catch (Throwable $e) {
                    $_SESSION['db_log'] = $lines;
                    throw new InvalidArgumentException('Umzug abgebrochen (die bisherige Datenbank ist unverändert aktiv): ' . $e->getMessage());
                }
                db_config_save(['driver' => $to]);
                $_SESSION['db_log'] = $lines;
                audit('Datenbank umgezogen', 'nach ' . ($to === 'mysql' ? 'MySQL' : 'SQLite') . ": {$sum['tables']} Tabellen, {$sum['rows']} Zeilen, {$sum['docs']} Dokumente", 'security');
                $msg = 'Umzug fertig – ' . $sum['tables'] . ' Tabellen, ' . $sum['rows'] . ' Zeilen und ' . $sum['docs'] . ' JSON-Dokumente. Aktiv ist jetzt ' . ($to === 'mysql' ? 'MySQL' : 'SQLite') . '.';
                break;

            case 'db_switch':
                $to = ($_POST['to'] ?? '') === 'mysql' ? 'mysql' : 'sqlite';
                if ($to === 'mysql') { try { db_mysql_connect(db_config()); } catch (PDOException $e) { throw new InvalidArgumentException('MySQL nicht erreichbar: ' . $e->getMessage()); } }
                db_config_save(['driver' => $to]);
                audit('Datenbank umgeschaltet (ohne Kopie)', $to, 'security');
                $msg = 'Aktiv ist jetzt ' . ($to === 'mysql' ? 'MySQL' : 'SQLite') . ' (ohne Daten zu kopieren).';
                break;

            case 'db_check':
                db_load_modules();
                $problems = [];
                foreach (array_keys(DB_MODULES) as $m) foreach (db_check(db_get($m)) as $p) $problems[] = $m . ': ' . $p;
                $_SESSION['db_log'] = $problems ?: ['Keine Probleme gefunden.'];
                $msg = $problems ? count($problems) . ' Auffälligkeit(en) gefunden – siehe Liste.' : 'Alle Datenbanken sind in Ordnung.';
                break;

            case 'db_dump':
                if (!db_is_mysql()) throw new InvalidArgumentException('Die SQL-Sicherung gibt es nur im MySQL-Modus (SQLite: Backup herunterladen).');
                $tmp = tempnam(sys_get_temp_dir(), 'sql');
                db_mysql_dump($tmp);
                audit('SQL-Sicherung heruntergeladen', '', 'security');
                header('Content-Type: application/sql; charset=utf-8');
                header('Content-Disposition: attachment; filename="dashboard_' . date('Y-m-d_His') . '.sql"');
                header('Content-Length: ' . filesize($tmp));
                readfile($tmp);
                unlink($tmp);
                exit;

            case 'reset_hub':
                $hub = basename($_POST['hub'] ?? '');
                if (in_array($hub, find_hub_files(), true)) {
                    $file = hub_data_file($hub);
                    if (is_file($file)) {
                        if (!is_dir(DATA_DIR . '/archive')) mkdir(DATA_DIR . '/archive', 0755, true);
                        rename($file, data_path('archive/') . pathinfo($file, PATHINFO_FILENAME) . '_backup_' . date('Y-m-d_His') . '.json');
                        audit('Hub zurückgesetzt', $hub, 'warn');
                        $msg = '„' . $hub . '“ wurde auf den Startbestand zurückgesetzt (Kopie im Ordner data/archive/).';
                    } else {
                        $msg = '„' . $hub . '“ nutzt bereits den Startbestand.';
                    }
                }
                break;

            case 'logout_all':
                $db->prepare('UPDATE users SET session_version = session_version + 1 WHERE id <> ?')->execute([$me['id']]);
                try { require_once __DIR__ . '/inc/modules/ghostpush.php'; gpush_revoke_all_except((int)$me['id']); } catch (Throwable $e) { /* GhostPush optional */ }
                audit('Alle anderen Benutzer abgemeldet', '', 'security');
                $msg = 'Alle anderen Benutzer wurden abgemeldet.';
                break;

            case 'unlock_ips':
                $db->exec('DELETE FROM login_attempts');
                audit('Login-Sperren aufgehoben', '', 'security');
                $msg = 'Alle Login-Sperren wurden aufgehoben.';
                break;

            case 'audit_prune':
                $days = max(7, (int)($_POST['days'] ?? 90));
                $n = $db->exec("DELETE FROM audit_log WHERE ts < datetime('now', '-$days days')");
                audit('Protokoll aufgeräumt', "$n Einträge älter als $days Tage gelöscht");
                $msg = "$n alte Einträge gelöscht.";
                break;
        }
        // Admin-App: wer kein Admin mehr ist (Rolle/Rechte geändert, deaktiviert, gelöscht), verliert sofort alle Geräteschlüssel
        if (in_array($_POST['action'] ?? '', ['user_save', 'user_delete', 'user_bulk', 'role_save', 'role_delete', 'role_copy', 'matrix_save', 'rl_save', 'rl_delete', 'rl_member_remove', 'user_role_remove', 'rl_copyperms', 'rl_reorder', 'rl_move', 'up_remove', 'up_add'], true)) adm_sweep('Rechte geändert');
    } catch (InvalidArgumentException | CryptoUnavailable $e) {
        if ($db->inTransaction()) $db->rollBack();
        header('Location: admin.php?tab=' . urlencode($tab) . (isset($_POST['back_user']) ? '&user=' . (int)$_POST['back_user'] : '') . (isset($_POST['back_q']) && preg_match('/^[a-z0-9&=_.-]{1,120}$/i', (string)$_POST['back_q']) ? '&' . $_POST['back_q'] : '') . '&error=' . urlencode($e->getMessage()));
        exit;
    }
    header('Location: admin.php?tab=' . urlencode($tab) . (isset($_POST['back_user']) ? '&user=' . (int)$_POST['back_user'] : '') . (isset($_POST['back_q']) && preg_match('/^[a-z0-9&=_.-]{1,120}$/i', (string)$_POST['back_q']) ? '&' . $_POST['back_q'] : '') . ($msg ? '&msg=' . urlencode($msg) : ''));
    exit;
}

// =====================================================================
// Daten für die Ansichten
// =====================================================================
if ($mode === 'panel') {
    pages_sync();
    $TABS = [
        'overview' => ['📊', 'Übersicht', 'admin.access'],
        'users'    => ['👥', 'Benutzer', ['users.view', 'users.manage']],
        'roles'    => ['🛡️', 'Rollen & Rechte', 'roles.manage'],
        'invites'  => ['🎟️', 'Einladungen', 'invites.manage'],
        'sessions' => ['🖥️', 'Sitzungen', 'sessions.manage'],
        'security' => ['🔐', 'Sicherheit', 'security.manage'],
        'pages'    => ['🗂️', 'Seiten', 'pages.manage'],
        'audit'    => ['📜', 'Protokoll', 'audit.view'],
        'database' => ['🗄️', 'Datenbank', 'database.manage'],
        'system'   => ['🛰️', 'System', 'system.manage'],
    ] + LEGAL_ADMIN_TABS + RZ_ADMIN_TABS + SV_ADMIN_TABS + DST_ADMIN_TABS + BK_ADMIN_TABS + SYS_ADMIN_TABS + DNS_ADMIN_TABS + DEBUG_ADMIN_TABS + PMA_ADMIN_TABS + NX_ADMIN_TABS + VG_ADMIN_TABS + (idc_tab_visible($me) ? IDC_ADMIN_TABS : []) + (gwf_tab_visible($me) ? GWF_ADMIN_TABS : []) + (pp_tab_visible($me) ? PP_ADMIN_TABS : []) + TT_ADMIN_TABS + LIC_ADMIN_TABS + PS_ADMIN_TABS + VIP_ADMIN_TABS + VO_ADMIN_TABS + VM_ADMIN_TABS + MKT_ADMIN_TABS + CR_ADMIN_TABS + C93_ADMIN_TABS + GH_ADMIN_TABS + MV_ADMIN_TABS + CM_ADMIN_TABS + W94_ADMIN_TABS + W94B_ADMIN_TABS + AM_ADMIN_TABS + AV_ADMIN_TABS + UPL_ADMIN_TABS + GL_ADMIN_TABS + GT_ADMIN_TABS + BAHN_ADMIN_TABS + (gs_tab_visible($me) ? GS_ADMIN_TABS : []) + GLIVE_ADMIN_TABS + LBL_ADMIN_TABS + (gsky_tab_visible($me) ? GSKY_ADMIN_TABS : []) + GSA_ADMIN_TABS + MRG_ADMIN_TABS + DSP_ADMIN_TABS + ST_ADMIN_TABS + EXT_ADMIN_TABS + BANS_ADMIN_TABS + LOGS_ADMIN_TABS + GB_ADMIN_TABS + ADMDEV_ADMIN_TABS + (mcp_tab_visible() ? MCP_ADMIN_TABS : []) + [
        'account'  => ['👤', 'Mein Konto', null],
    ];
    if (mxa_is_rootadmin($me)) {   // 💬 GhostChat: nur RootAdmins/Besitzerin (Regel „A“ und Bestätigung prüft der Reiter selbst, gc_view)
        $TABS['ghostchat'] = ['💬', 'GhostChat', null];
    }
    $TABS = array_filter($TABS, function ($t) { return $t[2] === null || count(array_filter((array)$t[2], 'can')) > 0; });
    // 🧩 Dienste: sichtbar mit system.manage (wie der frühere Server-Reiter) oder wenn einer der Dienst-Reiter (DNS, Datenbank, GhostBot …) sichtbar ist – die stehen nur noch dort im Menü
    if (!isset($TABS['dienste']) && array_intersect_key(ZS_DIENST_TABS, $TABS)) $TABS['dienste'] = DST_ADMIN_TABS['dienste'];
    $tab = $_GET['tab'] ?? (can('admin.access') ? 'overview' : 'account');
    if (!isset($TABS[$tab])) $tab = 'account';
    // Pflichten zuerst: Passwort ändern bzw. Zwei-Faktor für Admins einrichten
    $must_pw = !empty($me['must_change_pw']) && empty($me['preview']);
    $must_2fa = !$must_pw && empty($me['preview']) && user_2fa_required($me) && !user_has_2fa($me);   // 9.7: Passkey zählt · 🔐 2FA-Hebel: Rolle „login“
    if ($must_pw || $must_2fa) $tab = 'account';
    $pol = password_policy();

    // Filter des Protokolls (Ansicht & CSV-Export)
    $audit_where = function () {
        $where = []; $args = [];
        if (($q = trim($_GET['q'] ?? '')) !== '') { $where[] = '(action LIKE :q OR detail LIKE :q OR username LIKE :q OR ip LIKE :q)'; $args[':q'] = '%' . $q . '%'; }
        if (in_array($_GET['level'] ?? '', ['info', 'warn', 'security'], true)) { $where[] = 'level = :lvl'; $args[':lvl'] = $_GET['level']; }
        if (($uf = trim($_GET['user'] ?? '')) !== '') { $where[] = 'username = :u'; $args[':u'] = $uf; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '')) { $where[] = 'ts >= :from'; $args[':from'] = $_GET['from'] . ' 00:00:00'; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '')) { $where[] = 'ts <= :to'; $args[':to'] = $_GET['to'] . ' 23:59:59'; }
        return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $args];
    };
    if (isset($_GET['idc_img'])) {   // 🪪 Ausweis-Kopie: nur Besitzerin/RootAdmin + 2FA + Einmal-Link (alte Einwilligung: nur Besitzerin), nur im Speicher entschlüsselt, no-store (inc/modules/idcheck.php)
        [$ic, $ih, $ib] = idc_image_response($me, (string)$_GET['idc_img'], (string)($_GET['n'] ?? ''));
        http_response_code($ic); foreach ($ih as $hl) header($hl); echo $ib; exit;
    }
    if (isset($_GET['vc_img'])) {   // 🎥 Einzelbilder der Video-Hilfe: gleiche Regeln (Besitzerin/RootAdmin + 2FA + Einmal-Link, nur im Speicher), inc/modules/videocheck.php
        [$ic, $ih, $ib] = vc_image_response($me, (string)$_GET['vc_img'], (string)($_GET['n'] ?? ''));
        http_response_code($ic); foreach ($ih as $hl) header($hl); echo $ib; exit;
    }
    if ($tab === 'meld18' && !headers_sent()) header('Cache-Control: private, no-store');   // Meldungen (auch die Textansicht) nie zwischenspeichern
    if ($tab === 'meld18' && isset($_GET['gwf_img'])) {   // 🔞 Bild eines gemeldeten Beitrags – nur wirksame 18+-Moderation mit 2FA, nur Ansicht, nichts zwischengespeichert
        [$mc, $mh, $mb] = gwf_mod_image_response($me, (int)($_GET['r'] ?? 0), (string)$_GET['gwf_img']);
        http_response_code($mc); foreach ($mh as $hl) header($hl); echo $mb; exit;
    }
    if ($tab === 'meld18' && isset($_GET['er_img'])) {   // 🔞 geprüftes Bild einer Album-Meldung – gleiche Regeln
        [$mc, $mh, $mb] = gwf_er_image_response($me, (int)$_GET['er_img']);
        http_response_code($mc); foreach ($mh as $hl) header($hl); echo $mb; exit;
    }
    if ($tab === 'nx_comm' && isset($_GET['nx_img'])) {   // Vorschau für die Bild-Freigabe (nur Admins)
        try { $m18 = nc_mod18_session(); [$mime, $bin] = nc_media_get(['vrc_id' => 'web', '_mod' => true, '_nsfw' => $m18, '_mod18' => $m18], (string)$_GET['nx_img']); }
        catch (Throwable $e) { http_response_code(404); exit; }
        header('Content-Type: ' . $mime); header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff'); echo $bin; exit;
    }
    if ($tab === 'stats' && isset($_GET['export'])) {   // 9.4: Statistik als CSV (Tab nur mit stats.view sichtbar; hier nochmal geprüft)
        if (!can('stats.view') || !empty($me['preview'])) { http_response_code(403); exit('Kein Zugriff.'); }
        admin_stats_export();
        exit;
    }
    if ($tab === 'nx_lic' && isset($_GET['export'])) {   // 9.0: Lizenzen als CSV (Tab ist nur mit licenses.manage sichtbar – hier trotzdem nochmal geprüft)
        if (!can('licenses.manage') || !empty($me['preview'])) { http_response_code(403); exit('Kein Zugriff.'); }
        admin_lic_export();
        exit;
    }
    if ($tab === 'audit' && isset($_GET['export'])) {
        if (!can('audit.export')) { header('Location: admin.php?tab=audit&error=' . urlencode('Für den Export fehlt das Recht „Protokoll als CSV exportieren“.')); exit; }
        [$sqlw, $args] = $audit_where();
        audit('Protokoll exportiert', $sqlw !== '' ? 'gefiltert' : 'komplett');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="protokoll_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Zeit', 'Benutzer', 'Aktion', 'Details', 'Stufe', 'IP'], ';', '"', '\\');
        $st = $db->prepare('SELECT ts, username, action, detail, level, ip FROM audit_log' . $sqlw . ' ORDER BY id DESC');
        $st->execute($args);
        foreach ($st as $r) fputcsv($out, array_values($r), ';', '"', '\\');
        fclose($out);
        exit;
    }

    $wa_ids = array_flip(webauthn_user_ids());   // 9.7: Konten mit Passkey/Sicherheitsschlüssel (zählen als 2FA)
    $has2 = function (array $u) use ($wa_ids): bool { return (string)($u['totp_secret'] ?? '') !== '' || isset($wa_ids[(int)$u['id']]); };
    $lvl_badge = function (array $u): string { $b = sec_badge($u); return $b === '' ? '' : '<span class="bdg ok" title="Sicherheitsstufe ' . e(SEC_LEVELS[sec_level($u)][0]) . '">' . $b . '</span>'; };
    $roles = $db->query('SELECT r.*, (SELECT COUNT(*) FROM user_roles ur WHERE ur.role_id = r.id) AS user_count FROM roles r ORDER BY r.position DESC, r.id')->fetchAll();
    $roles_start = array_values(array_filter($roles, fn($r) => role_kind($r) === 'normal' && roles_assign_why($me, ['id' => 0, 'username' => ''], $r, ['via' => 'web']) === ''));   // vergebbare Startrollen
    $settings = site_settings();
    $flash = $_GET['msg'] ?? '';
    $flash_err = $_GET['error'] ?? '';

    if ($tab === 'overview') {
        $stats = [
            'users' => (int)$db->query('SELECT COUNT(*) FROM users WHERE active = 1')->fetchColumn(),
            'users_all' => (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'pages' => (int)$db->query('SELECT COUNT(*) FROM pages')->fetchColumn(),
            'custom' => (int)$db->query("SELECT COUNT(*) FROM pages WHERE kind = 'custom'")->fetchColumn(),
            'protected' => (int)$db->query("SELECT COUNT(*) FROM pages WHERE access <> 'public'")->fetchColumn(),
            'fails24' => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE level = 'security' AND action LIKE 'Login fehl%' AND ts > datetime('now','localtime','-1 day')")->fetchColumn(),
            'locked' => (int)$db->query('SELECT COUNT(*) FROM login_attempts WHERE count >= ' . AUTH_MAX_FAILS . ' AND last > ' . (time() - AUTH_LOCK_SECONDS))->fetchColumn(),
        ];
        $links = collect_hub_links();
        $links = array_diff_key($links, linkcheck_hidden_urls($links));   // 🔞 versteckte NSFW-Links (ohne 18+-Tor) nicht mitzählen
        $lc = load_linkcheck();
        $lc_bad = linkcheck_bad_count($lc);
        try {
            require_once __DIR__ . '/inc/modules/calendar.php';
            $cal_events = (int)cal_db()->query('SELECT COUNT(*) FROM events')->fetchColumn();
            $cal_subs = (int)cal_db()->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn();
        } catch (Throwable $e) { $cal_events = $cal_subs = 0; }
        [$upcoming] = sorted_countdowns(load_countdowns()['events']);

        // Aktivität der letzten 14 Tage
        $activity = [];
        for ($i = 13; $i >= 0; $i--) $activity[date('Y-m-d', strtotime("-$i days"))] = ['login' => 0, 'other' => 0, 'sec' => 0];
        foreach ($db->query("SELECT date(ts) AS d, action, level FROM audit_log WHERE ts >= date('now','localtime','-13 days')") as $r) {
            if (!isset($activity[$r['d']])) continue;
            if ($r['level'] === 'security' && stripos($r['action'], 'fehl') !== false) $activity[$r['d']]['sec']++;
            elseif ($r['action'] === 'Login') $activity[$r['d']]['login']++;
            else $activity[$r['d']]['other']++;
        }
        $recent = $db->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 8')->fetchAll();
        $stats['online'] = (int)$db->query("SELECT COUNT(DISTINCT user_id) FROM user_sessions WHERE last_seen > datetime('now','localtime','-15 minutes')")->fetchColumn();
        $stats['sessions'] = (int)$db->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();
        $stats['tfa'] = (int)$db->query("SELECT COUNT(*) FROM users u WHERE active = 1 AND (totp_secret <> '' OR EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_id = u.id))")->fetchColumn();
        $stats['blocked'] = count(ip_rules());
        $ann = announcement();
    }
    if ($tab === 'users' || $tab === 'overview' || $tab === 'security') {
        $users = $db->query("SELECT u.*, r.name AS role_name, r.color AS role_color, r.is_system,
                                    (SELECT COUNT(*) FROM user_sessions s WHERE s.user_id = u.id) AS session_count,
                                    (SELECT MAX(last_seen) FROM user_sessions s WHERE s.user_id = u.id) AS last_seen,
                                    EXISTS (SELECT 1 FROM user_sessions s WHERE s.user_id = u.id AND s.last_seen > datetime('now','localtime','-15 minutes')) AS online
                             FROM users u JOIN roles r ON r.id = u.role_id ORDER BY r.is_system DESC, r.position DESC, u.username")->fetchAll();
        $user_roles = roles_rows_for(array_column($users, 'id'));   // alle Rollen je Konto (höchste zuerst)
        $user_extra = can('roles.manage') ? uperm_counts($me) : [];   // einzelne Rechte je Konto (Kennzeichen „+N einzeln“, Filter)
    }
    $can_um = can('users.manage');
    if ($tab === 'users' && ($detail_id = (int)($_GET['user'] ?? 0))) {
        $detail = user_load($detail_id);
        if ($detail) {
            $st = $db->prepare("SELECT * FROM audit_log WHERE user_id = ? OR (username = ? AND action LIKE 'Login%') ORDER BY id DESC LIMIT 40");
            $st->execute([$detail_id, $detail['username']]);
            $detail_log = $st->fetchAll();
            $detail_sessions = sessions_list($detail_id);
            $detail_ips = $db->prepare("SELECT ip, COUNT(*) AS n, MAX(ts) AS last FROM audit_log WHERE user_id = ? AND action = 'Login' AND ip <> '' GROUP BY ip ORDER BY last DESC LIMIT 10");
            $detail_ips->execute([$detail_id]);
            $detail_ips = $detail_ips->fetchAll();
        }
    }
    if ($tab === 'invites') {
        $invites = $db->query("SELECT i.*, r.name AS role_name, r.color AS role_color,
                                      CASE WHEN i.uses >= i.max_uses THEN 'used' WHEN i.expires_at IS NOT NULL AND i.expires_at < " . $db->quote(date('Y-m-d H:i:s')) . " THEN 'expired' ELSE 'ok' END AS state
                               FROM invites i JOIN roles r ON r.id = i.role_id ORDER BY i.created_at DESC")->fetchAll();
        $invited = $db->query("SELECT username, display_name, note, created_at FROM users WHERE note LIKE 'Einladung %' ORDER BY id DESC LIMIT 20")->fetchAll();
        $base_url = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/admin.php?invite=';
    }
    if ($tab === 'sessions') $all_sessions = sessions_list();
    if ($tab === 'security') {
        $ip_rules = ip_rules();
        $locks = $db->query('SELECT * FROM login_attempts ORDER BY last DESC LIMIT 50')->fetchAll();
        $fail_ips = $db->query("SELECT ip, COUNT(*) AS n, MAX(ts) AS last, GROUP_CONCAT(DISTINCT REPLACE(detail, 'Benutzername: ', '')) AS names FROM audit_log
                                WHERE level = 'security' AND (action LIKE 'Login fehl%' OR action LIKE '2FA-Code%') AND ts > datetime('now','localtime','-7 days') GROUP BY ip ORDER BY n DESC LIMIT 15")->fetchAll();
    }
    if ($tab === 'roles') {
        $role_perms = [];
        foreach ($db->query('SELECT role_id, permission FROM role_permissions') as $r) $role_perms[(int)$r['role_id']][] = $r['permission'];
        $perm_groups = [];
        foreach (PERMISSIONS as $k => [$label, $group]) $perm_groups[$group][$k] = $label;
    }
    if ($tab === 'pages') {
        $pages = $db->query('SELECT p.*, c.name AS cat_name, c.icon AS cat_icon, u.username AS creator FROM pages p LEFT JOIN page_categories c ON c.id = p.category_id LEFT JOIN users u ON u.id = p.created_by ORDER BY c.sort, p.sort')->fetchAll();
        $role_names = array_column($roles, 'name', 'id');
    }
    if ($tab === 'audit') {
        [$sqlw, $args] = $audit_where();
        $page_no = max(1, (int)($_GET['page'] ?? 1));
        $audit_users = $db->query("SELECT DISTINCT username FROM audit_log WHERE username <> '' ORDER BY username COLLATE NOCASE LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
        $cnt = $db->prepare('SELECT COUNT(*) FROM audit_log' . $sqlw); $cnt->execute($args);
        $audit_total = (int)$cnt->fetchColumn();
        $st = $db->prepare('SELECT * FROM audit_log' . $sqlw . ' ORDER BY id DESC LIMIT 50 OFFSET ' . (($page_no - 1) * 50));
        $st->execute($args);
        $audit = $st->fetchAll();
    }
    if ($tab === 'database') {
        db_load_modules();
        $dbc = db_config();
        $db_mods = [];
        foreach (DB_MODULES as $m => $info) {
            $mdb = db_get($m);
            $tables = db_tables($mdb);
            $rows = 0;
            foreach ($tables as $t) { try { $rows += (int)$mdb->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn(); } catch (Throwable $e) { /* egal */ } }
            $db_mods[$m] = ['label' => $info['label'], 'where' => $mdb->mysql ? ($dbc['prefix'] . $info['prefix'] . '*') : 'data/db/' . $info['file'] . '_….sqlite',
                            'tables' => count($tables), 'rows' => $rows, 'size' => db_size($mdb), 'version' => (int)$mdb->query('PRAGMA user_version')->fetchColumn()];
        }
        $db_docs = count(json_glob(DATA_DIR . '/json/*.json')) + count(json_glob(DATA_DIR . '/archive/*.json')) + count(json_glob(DATA_DIR . '/archive/budget/*.json'));
        $db_server = db_server_info(site_db());
        $db_has_mysql = in_array('mysql', PDO::getAvailableDrivers(), true);
        $db_has_sqlite = in_array('sqlite', PDO::getAvailableDrivers(), true);
        $db_log = $_SESSION['db_log'] ?? null;
        unset($_SESSION['db_log']);
    }
    if ($tab === 'system') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $server_soft = (string)($_SERVER['SERVER_SOFTWARE'] ?? '');
        $sqlite = class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true);
        $checks = [
            ['HTTPS-Verbindung', $https, $https ? 'verschlüsselt' : 'Passwörter werden unverschlüsselt übertragen – HTTPS beim Hoster aktivieren!'],
            ['PHP-Version', version_compare(PHP_VERSION, '7.4', '>='), PHP_VERSION],
            ['Datenbank', true, db_server_info(site_db()) . (db_is_mysql() ? ' (MySQL-Modus)' : ' (Dateien in data/db)')],
            ['SQLite-Erweiterung', $sqlite || db_is_mysql(), $sqlite ? 'vorhanden' : (db_is_mysql() ? 'fehlt – nicht nötig im MySQL-Modus' : 'fehlt')],
            ['cURL (Feed, Link-Check, Abos, Bank)', function_exists('curl_multi_init'), function_exists('curl_multi_init') ? 'aktiv' : 'fehlt'],
            ['ZIP (Backup)', class_exists('ZipArchive'), class_exists('ZipArchive') ? 'aktiv' : 'fehlt – Backup als JSON'],
            ['Ordner beschreibbar', is_writable(DATA_DIR), is_writable(DATA_DIR) ? 'ja' : 'nein – Daten können nicht gespeichert werden'],
            ['.htaccess (Datenschutz)', is_file(__DIR__ . '/.htaccess'), stripos($server_soft, 'nginx') !== false ? 'nginx erkannt – .htaccess wirkt dort nicht!' : (is_file(__DIR__ . '/.htaccess') ? 'vorhanden' : 'fehlt')],
            ['Zeitzone', true, date_default_timezone_get() . ' · ' . date('d.m.Y H:i')],
        ];
        $storage = [];
        db_load_modules();
        foreach (DB_MODULES as $m => $info) $storage[$info['label']] = db_size(db_get($m));
        foreach (array_merge(json_glob(DATA_DIR . '/json/*.json'), glob(DATA_DIR . '/cache/*.json') ?: []) as $f) $storage[str_replace(APP_ROOT . '/', '', $f) . (doc_key($f) !== null ? ' (DB)' : '')] = json_size($f);
        $arch = array_merge(json_glob(DATA_DIR . '/archive/*.json'), json_glob(DATA_DIR . '/archive/budget/*.json'));
        $storage['data/archive/ (' . count($arch) . ' Dateien)'] = array_sum(array_map('json_size', $arch));
        arsort($storage);
        $hubs = find_hub_files();
        require_once __DIR__ . '/inc/core/tasks.php';
        require_once __DIR__ . '/inc/core/backup.php';
        $task_list = [];
        foreach (TASKS as $tid => $t) $task_list[$tid] = $t + ['c' => task_conf($tid)];
        $tasks_url = rtrim(dirname((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['SCRIPT_NAME'] ?? '/admin.php')), '/') . '/cron.php?key=' . tasks_key();
        $auto_backups = backup_list();
    }
    if ($tab === 'account') {
        $my_log = $db->prepare('SELECT * FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT 60');
        $my_log->execute([$me['id']]);
        $my_log = $my_log->fetchAll();
        $my_sessions = sessions_list((int)$me['id']);
        $totp_setup = ($_GET['totp'] ?? '') === 'setup' ? (string)($_SESSION['totp_setup'] ?? '') : '';
        $totp_codes = ($_GET['totp'] ?? '') === 'codes' ? ($_SESSION['totp_codes'] ?? []) : [];
        unset($_SESSION['totp_codes']);
        if ($totp_codes) header('Cache-Control: no-store');
        $recovery_left = recovery_left((int)$me['id']);
        $my_keys = webauthn_list((int)$me['id']);   // 9.7
        $my_pw = (int)(user_load((int)$me['id'])['pw_set'] ?? 1) !== 0;
    }

    // Befehlspalette (Strg+K)
    $palette = [];
    foreach ($TABS as $k => [$ic, $label]) $palette[] = ['icon' => $ic, 'label' => $label, 'hint' => 'Bereich', 'href' => 'admin.php?tab=' . $k] + (($n = gn_img_key('tab:' . $k)) ? ['img' => gn_img_url($n)] : []);
    if (can('users.manage')) $palette[] = ['icon' => '➕', 'label' => 'Benutzer anlegen', 'hint' => 'Aktion', 'href' => 'admin.php?tab=users#new'];
    if (can('invites.manage')) $palette[] = ['icon' => '🎟️', 'label' => 'Einladung erstellen', 'hint' => 'Aktion', 'href' => 'admin.php?tab=invites'];
    if (can('security.manage')) $palette[] = ['icon' => '🚫', 'label' => 'IP sperren', 'hint' => 'Aktion', 'href' => 'admin.php?tab=security#ipblock'];
    if (can('announce.manage')) $palette[] = ['icon' => '📢', 'label' => 'Ankündigung setzen', 'hint' => 'Aktion', 'href' => 'admin.php?tab=overview#announce'];
    $palette[] = ['icon' => '🔐', 'label' => 'Zwei-Faktor-Anmeldung', 'hint' => 'Mein Konto', 'href' => 'admin.php?tab=account#tfa'];
    if (can('pages.manage')) {
        $palette[] = ['icon' => '✨', 'label' => 'Neue Seite anlegen', 'hint' => 'Aktion', 'href' => 'dashboard.php?edit=1#new'];
        $palette[] = ['icon' => '✎', 'label' => 'Index bearbeiten & sortieren', 'hint' => 'Aktion', 'href' => 'dashboard.php?edit=1'];
    }
    foreach ($db->query('SELECT * FROM pages ORDER BY title') as $p) {
        if (page_access_ok($p) && page_visible_in_index($p, false)) $palette[] = ['icon' => $p['icon'] ?: '📄', 'label' => $p['title'], 'hint' => 'Seite', 'href' => page_href($p)] + (($n = gn_page_img_name($p)) ? ['img' => gn_img_url($n)] : []);   // Rechte + private Seiten wie im Menü
    }

    // Aufbau wie die App: Menü-Gruppen links, Schnellinfo rechts; eingeklappt/ausgeblendet merkt sich der Browser (Cookie, nur Darstellung)
    $nav_groups = admin_nav_groups($TABS);
    $member_links = admin_member_links($me);   // „Mein Bereich“: Profil, Postfach, Sozial/Panel (nur mit Recht + eingerichtetem Dienst)
    $nav_group = admin_nav_group_of($nav_groups, $tab);
    $locked_ui = $must_pw || $must_2fa;
    $info = $locked_ui ? null : admin_info_data($TABS);
    $nav_mini = ($_COOKIE['gn_adnav'] ?? '') === 'mini';
    $info_off = ($_COOKIE['gn_adinfo'] ?? '') === 'off';
}

/** Kleine Helfer für die Ansicht */
function ago(?string $ts): string {
    if (!$ts) return 'nie';
    $d = time() - strtotime($ts);
    if ($d < 60) return 'gerade eben';
    if ($d < 3600) return 'vor ' . floor($d / 60) . ' Min.';
    if ($d < 86400) return 'vor ' . floor($d / 3600) . ' Std.';
    if ($d < 86400 * 30) return 'vor ' . floor($d / 86400) . ' Tagen';
    return date('d.m.Y', strtotime($ts));
}
function avatar(array $u, string $cls = ''): string {
    $name = $u['display_name'] ?: $u['username'];
    // 9.6: Profilbild der Webseite (inc/modules/avatar.php – eigenes Bild, Fursona, Discord, VRChat oder Geistling in Rollenfarbe);
    // Sitzungs-Zeilen haben user_id, Benutzer-Zeilen id
    require_once __DIR__ . '/inc/modules/avatar.php';
    $uid = (int)($u['user_id'] ?? (is_numeric($u['id'] ?? null) ? $u['id'] : 0));
    $px = $cls === 'xl' ? 58 : ($cls === 'lg' ? 40 : 32);
    $img = $uid ? '<img class="av-img" src="' . e(user_avatar_url($uid, $px * 2)) . '" width="' . $px . '" height="' . $px . '" alt="' . e($name) . '" loading="lazy" decoding="async">' : '';
    return '<span class="av ' . $cls . ($img ? ' has-img' : '') . '" style="--rc: ' . e($u['role_color']) . ';">' . ($img ?: e(mb_strtoupper(mb_substr($name, 0, 1)))) . '</span>';
}
function bytes(int $b): string {
    return $b > 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : number_format($b / 1024, 1, ',', '.') . ' KB';
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Zentrale · GhostNode</title>
    <?php echo emoji_favicon('einstellungen'); ?>
    <link rel="stylesheet" href="assets/css/hud.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/hud.css'); ?>">
    <?php if (($tab ?? '') === 'ghostchat'): ?>
    <link rel="stylesheet" href="assets/css/ghostchat-admin.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/ghostchat-admin.css'); ?>">
    <script defer src="assets/js/ghostchat-admin.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/ghostchat-admin.js'); ?>"></script>
    <?php endif; ?>
    <?php if (($tab ?? '') === 'regeln'): ?>
    <link rel="stylesheet" href="assets/css/regeln-admin.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/regeln-admin.css'); ?>">
    <script defer src="assets/js/regeln-editor.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/regeln-editor.js'); ?>"></script>
    <?php endif; ?>
    <link rel="stylesheet" href="assets/css/admin.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/admin.css'); ?>">
    <link rel="stylesheet" href="assets/css/roles.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/roles.css'); ?>">
    <?php if ($mode !== 'panel'): // 🔞 Ghost18-Tresor: Anmeldeseite = Sperr-Signal – ein in diesem Browser gespeicherter Tresor-Schlüssel wird gelöscht, bevor sich jemand (neu) anmeldet ?>
    <script defer src="assets/js/g18-tresor.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/g18-tresor.js'); ?>"></script>
    <?php endif; ?>
</head>
<body class="<?php echo $mode === 'panel' ? 'panel-mode gna-app' . ($nav_mini ? ' gna-mini' : '') . ($info_off ? ' gna-noinfo' : '') : 'gate-mode'; ?>">

<?php if ($mode !== 'panel'): ?>
<div hidden data-g18v-cfg="{&quot;v&quot;:1,&quot;lock&quot;:1}"></div>
<!-- ======================= Einrichtung / Login / 2FA / Einladung ======================= -->
<?php $gate = [
    'setup'    => ['⚡', 'System // Erstinitialisierung', 'Admin anlegen', 'Lege das erste Konto an – es wird Administrator'],
    'login'    => ['🔒', 'System // Zugriff erforderlich', 'Anmelden', 'Melde dich mit deinem Benutzerkonto an'],
    'totp'     => ['🔐', 'System // Zweiter Faktor', 'Bestätigen', 'Code aus deiner Authenticator-App eingeben'],
    'register' => ['🎟️', 'System // Einladung', 'Konto erstellen', 'Du wurdest eingeladen – lege dein Konto an'],
    'signup'   => ['✨', 'GhostNode // Registrierung', 'Konto erstellen', 'Ein Konto für die ganze GhostNode-Webseite'],
][$mode];
if ($mode === 'totp') $gate[3] = ($pv_need > 1 ? SEC_LEVELS[sec_level($pv ?: [])][0] . ': noch ' . $pv_left . ' von ' . $pv_need . ' Faktoren – wähle selbst, welche' : 'Bestätige mit einem zweiten Faktor')
    . ' (' . implode(', ', array_filter([$pv_totp ? 'Code aus der App' : '', in_array('passkey', $pv_cls, true) ? 'Passkey' : '', in_array('key', $pv_cls, true) ? 'Sicherheitsschlüssel' : ''])) . ')'; ?>
<div class="wrapper">
    <div class="gate">
        <div class="gate-box">
            <div class="gate-orbit"><div class="gate-icon" aria-hidden="true"><?php echo gn_img(['setup' => 'rootadmin', 'login' => 'anmeldung', 'totp' => 'sicherheit', 'register' => 'einladungen', 'signup' => 'benutzer'][$mode] ?? 'sicherheit', 56, '', '', false); ?></div></div>
            <div class="hud-tag" style="justify-content: center;"><?php echo $gate[1]; ?></div>
            <h1><?php echo $gate[2]; ?></h1>
            <p class="subtitle"><?php echo $gate[3]; ?></p>

            <?php if ($error): ?><div class="err" role="alert"><?php echo e($error); ?></div><?php endif; ?>
            <?php if (!$error && isset($_GET['msg'])): ?><div class="info"><?php echo e((string)$_GET['msg']); ?></div><?php endif; ?>
            <?php if ($mode === 'login' && isset($_GET['denied']) && !$error): ?><div class="info">Für diese Änderung musst du angemeldet sein.</div><?php endif; ?>
            <?php if (in_array($mode, ['login', 'totp', 'register'], true) && !$error && ($locked ?? 0)): ?><div class="err">Zu viele Fehlversuche – für <?php echo ceil($locked / 60); ?> Minuten gesperrt.</div><?php endif; ?>
            <?php if ($mode === 'setup'): ?><div class="info">Willkommen! Das Dashboard hat noch kein Konto. Wer dieses Formular als Erstes ausfüllt, wird Administrator – also am besten direkt nach dem Hochladen erledigen.</div><?php endif; ?>

            <?php if ($mode === 'totp'): ?>
                <?php if ($pv_need > 1): ?><ol class="wa-steps" aria-label="Faktoren dieser Anmeldung"><?php foreach (SEC_FACTORS as $fk => $fl): if (!$pv_av[$fk]) continue; ?><li class="<?php echo in_array($fk, $pv_done, true) ? 'done' : ''; ?>"><?php echo in_array($fk, $pv_done, true) ? '✓' : '○'; ?> <?php echo e($fl); ?></li><?php endforeach; ?><?php if (!empty($pending['rec'])): ?><li class="done">✓ Wiederherstellungscode (ersetzt einen Faktor)</li><?php endif; ?></ol><?php endif; ?>
                <?php if (!empty($pv_keys)): ?>
                    <?php foreach ($pv_cls as $pc): ?><button type="button" class="btn <?php echo $pc === $pv_cls[0] ? 'btn-gold ' : ''; ?>wa-btn" data-wa-need data-wa-login="second" data-wa-cls="<?php echo $pc; ?>" hidden><?php echo $pc === 'key' ? 'Mit Sicherheitsschlüssel bestätigen' : 'Mit Passkey bestätigen'; ?></button><?php endforeach; ?>
                    <p class="muted small" data-wa-unsupported hidden>Dieser Browser kann keine Passkeys – nutze einen anderen Browser<?php echo !empty($pv_totp) ? ' oder den Code aus der App' : ''; ?>.</p>
                    <p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p>
                    <?php if (!empty($pv_totp) || !empty($pv_rec)): ?><div class="or-sep"><span>oder</span></div><?php endif; ?>
                <?php endif; ?>
                <form method="POST" autocomplete="off">
                    <input type="hidden" name="next" value="<?php echo e($next); ?>">
                    <?php if (!empty($pv_totp) || !empty($pv_rec)): ?>
                    <div class="field-wrap">
                        <label class="field" for="code"><?php echo $pv_totp ? ($pv_rec ? '6-stelliger Code oder Wiederherstellungscode' : '6-stelliger Code aus der App') : 'Wiederherstellungscode (ersetzt einen fehlenden Faktor)'; ?></label>
                        <input type="text" id="code" name="code" required <?php echo $pv_totp || empty($pv_keys) ? 'autofocus' : ''; ?> inputmode="<?php echo $pv_rec ? 'text' : 'numeric'; ?>" autocapitalize="none" spellcheck="false" autocomplete="one-time-code" maxlength="12" class="code-input" placeholder="<?php echo $pv_totp ? '123 456' : 'abcd-efgh'; ?>">
                    </div>
                    <button type="submit" name="totp_login" class="btn btn-gold" <?php echo ($locked ?? 0) ? 'disabled' : ''; ?>>Bestätigen</button>
                    <?php endif; ?>
                    <button type="submit" name="totp_cancel" class="btn" formnovalidate style="margin-top: 8px;">Abbrechen</button>
                </form>
                <p class="muted small" style="text-align: center;"><?php if (!empty($pv_rec)): ?>Gerät verloren? Nutze einen deiner Wiederherstellungscodes (Format <code>abcd-efgh</code>) oder bitte einen Administrator, die Zwei-Faktor-Anmeldung zurückzusetzen.<?php else: ?>Schlüssel verloren? Bitte einen Administrator, die Zwei-Faktor-Anmeldung zurückzusetzen.<?php endif; ?></p>
            <?php elseif ($mode === 'signup'): ?>
                <?php if (acc_open()): ?>
                    <?php if (acc_discord_ready()): ?><a class="btn btn-discord" href="auth-discord.php?go=register">Mit Discord registrieren</a><div class="or-sep"><span>oder</span></div><?php endif; ?>
                    <form method="POST" autocomplete="on">
                        <input type="hidden" name="signup" value="1"><input type="hidden" name="t" value="<?php echo time(); ?>">
                        <div class="hp" aria-hidden="true"><label>Webseite<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                        <div class="field-wrap"><label class="field" for="u">Benutzername</label><input type="text" id="u" name="username" required minlength="3" maxlength="32" autocomplete="username" autofocus value="<?php echo e($_POST['username'] ?? ''); ?>"></div>
                        <div class="field-wrap"><label class="field" for="dn">Anzeigename (optional)</label><input type="text" id="dn" name="display_name" maxlength="60" value="<?php echo e($_POST['display_name'] ?? ''); ?>"></div>
                        <div class="field-wrap"><label class="field" for="em">E-Mail <?php echo setting('reg_email', '0') === '1' ? '' : '(optional)'; ?></label><input type="email" id="em" name="email" maxlength="190" autocomplete="email" <?php echo setting('reg_email', '0') === '1' ? 'required' : ''; ?> value="<?php echo e($_POST['email'] ?? ''); ?>"></div>
                        <div class="field-wrap">
                            <label class="field" for="p">Passwort (mind. <?php echo password_policy()['min']; ?> Zeichen)</label>
                            <input type="password" id="p" name="password" required minlength="<?php echo password_policy()['min']; ?>" autocomplete="new-password" data-meter="1">
                            <button type="button" class="eye" data-eye="p" title="Passwort anzeigen"><?= gn_ui('auge') ?></button>
                            <div class="meter"><div></div></div><div class="meter-label"></div>
                        </div>
                        <div class="field-wrap"><label class="field" for="p2">Passwort wiederholen</label><input type="password" id="p2" name="password2" required autocomplete="new-password"></div>
                        <label class="check"><input type="checkbox" name="accept" value="1" required> Ich halte mich an die Regeln der Community<?php echo setting('reg_rules_url', '') !== '' ? ' (<a href="' . e(setting('reg_rules_url', '')) . '" target="_blank" rel="noopener">lesen</a>)' : ''; ?>.</label>
                        <button type="submit" name="register" class="btn btn-gold" <?php echo ($locked ?? 0) ? 'disabled' : ''; ?>>Konto erstellen</button>
                    </form>
                <?php endif; ?>
                <p class="muted small" style="text-align: center; margin-top: 14px;">Schon ein Konto? <a href="admin.php">Anmelden</a><?php echo acc_reg_mode() !== 'off' ? ' · <a href="admin.php?invite=-">Einladungscode</a>' : ''; ?></p>
            <?php elseif ($mode === 'register'): ?>
                <?php if (!empty($invite)): ?>
                    <div class="info">Einladung für die Rolle <b style="color: <?php echo e($invite['role_color']); ?>; --rc: <?php echo e($invite['role_color']); ?>;"><?php echo e($invite['role_name']); ?></b><?php echo $invite['created_by'] ? ' von <b>' . e($invite['created_by']) . '</b>' : ''; ?>.<?php echo $invite['expires_at'] ? ' Gültig bis ' . e(date('d.m.Y H:i', strtotime($invite['expires_at']))) . '.' : ''; ?></div>
                    <form method="POST" autocomplete="on">
                        <input type="hidden" name="invite" value="<?php echo e($invite_code); ?>">
                        <div class="field-wrap"><label class="field" for="u">Benutzername</label><input type="text" id="u" name="username" required minlength="3" maxlength="32" autocomplete="username" autofocus value="<?php echo e($_POST['username'] ?? ''); ?>"></div>
                        <div class="field-wrap"><label class="field" for="dn">Anzeigename (optional)</label><input type="text" id="dn" name="display_name" maxlength="60" value="<?php echo e($_POST['display_name'] ?? ''); ?>"></div>
                        <div class="field-wrap">
                            <label class="field" for="p">Passwort (mind. <?php echo password_policy()['min']; ?> Zeichen)</label>
                            <input type="password" id="p" name="password" required minlength="<?php echo password_policy()['min']; ?>" autocomplete="new-password" data-meter="1">
                            <button type="button" class="eye" data-eye="p" title="Passwort anzeigen"><?= gn_ui('auge') ?></button>
                            <div class="meter"><div></div></div><div class="meter-label"></div>
                        </div>
                        <div class="field-wrap"><label class="field" for="p2">Passwort wiederholen</label><input type="password" id="p2" name="password2" required autocomplete="new-password"></div>
                        <button type="submit" name="register" class="btn btn-gold">Konto erstellen</button>
                    </form>
                <?php else: ?>
                    <form method="GET"><div class="field-wrap"><label class="field" for="inv">Einladungscode</label><input type="text" id="inv" name="invite" required maxlength="20" class="code-input" autofocus></div><button class="btn btn-gold">Prüfen</button></form>
                <?php endif; ?>
            <?php else: ?>
            <form method="POST" autocomplete="on">
                <input type="hidden" name="next" value="<?php echo e($next); ?>">
                <div class="field-wrap">
                    <label class="field" for="u">Benutzername</label>
                    <input type="text" id="u" name="username" required minlength="3" maxlength="32" autocomplete="username" autofocus value="<?php echo e($_POST['username'] ?? ''); ?>">
                </div>
                <div class="field-wrap">
                    <label class="field" for="p"><?php echo $mode === 'setup' ? 'Neues Passwort (mind. 8 Zeichen)' : 'Passwort'; ?></label>
                    <input type="password" id="p" name="password" required <?php echo $mode === 'setup' ? 'minlength="8" autocomplete="new-password" data-meter="1"' : 'autocomplete="current-password"'; ?>>
                    <button type="button" class="eye" data-eye="p" title="Passwort anzeigen"><?= gn_ui('auge') ?></button>
                    <?php if ($mode === 'setup'): ?><div class="meter"><div></div></div><div class="meter-label"></div><?php endif; ?>
                </div>
                <?php if ($mode === 'setup'): ?>
                    <div class="field-wrap">
                        <label class="field" for="p2">Passwort wiederholen</label>
                        <input type="password" id="p2" name="password2" required minlength="8" autocomplete="new-password">
                    </div>
                    <button type="submit" name="setup" class="btn btn-gold" style="margin-top: 8px;">System initialisieren</button>
                <?php else: ?>
                    <label class="check"><input type="checkbox" name="remember" value="1"> Angemeldet bleiben (30 Tage)</label>
                    <button type="submit" name="login" class="btn btn-gold" <?php echo ($locked ?? 0) ? 'disabled' : ''; ?>>Zugriff anfordern</button>
                <?php endif; ?>
            </form>
            <?php if ($mode === 'login'): ?><div class="or-sep" data-wa-need hidden><span>oder</span></div><button type="button" class="btn wa-btn" data-wa-need data-wa-login="passwordless" hidden>Mit Passkey anmelden</button><button type="button" class="btn wa-btn" data-wa-need data-wa-login="passwordless" data-wa-cls="key" hidden>Mit Sicherheitsschlüssel anmelden</button><p class="muted small" data-wa-need hidden>Ohne Passwort nur mit PIN, Fingerabdruck oder Gesicht am Gerät bzw. Stick. Stick ohne gespeicherte Anmeldung? Erst oben den Benutzernamen eintragen.</p><p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p><?php endif; ?>
            <?php if ($mode === 'login' && acc_discord_ready()): ?><div class="or-sep"><span>oder</span></div><a class="btn btn-discord" href="auth-discord.php?go=login&amp;next=<?php echo e(rawurlencode($next)); ?>">Mit Discord anmelden</a><?php endif; ?>
            <?php if ($mode === 'login' && tgl_ready()): ?><div class="or-sep"><span>oder</span></div><a class="btn btn-telegram" href="auth-telegram.php?go=login&amp;next=<?php echo e(rawurlencode($next)); ?>">Mit Telegram anmelden</a><?php endif; ?>
            <?php if ($mode === 'login'): ?><p class="muted small" style="text-align: center; margin-top: 14px;"><?php if (acc_open()): ?>Neu hier? <a href="admin.php?signup=1">Konto erstellen</a> · <?php endif; ?><?php if (acc_reg_mode() !== 'off'): ?>Du hast einen Einladungscode? <a href="admin.php?invite=-">Einlösen</a><?php endif; ?></p><?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="gate-foot"><a href="index.php">&larr; Zur Startseite</a></div>
    </div>
</div>

<?php else: ?>
<!-- ======================= Zentrale (Mein Bereich für alle, Verwaltung je nach Recht) ======================= -->
<div class="shell gna-shell">
    <aside class="side gna-side" id="adSide" aria-label="Menü der Zentrale">
        <div class="gna-side-top">
            <a href="index.php" class="brand gna-brand" title="Zur Startseite"><span class="gna-logo" aria-hidden="true">◈</span><span class="gna-bt"><span class="nw">GHOST<b>NODE</b></span><small>Zentrale</small></span></a>
            <button type="button" class="gna-ibtn gna-mini-btn" data-gna-act="mini" aria-pressed="<?php echo $nav_mini ? 'true' : 'false'; ?>" aria-label="Menü einklappen" title="Menü ein-/ausklappen">⇤</button>
            <button type="button" class="gna-ibtn gna-close-btn" data-gna-act="nav-close" aria-label="Menü schließen" title="Schließen">✕</button>
        </div>
        <nav aria-label="Bereiche">
            <?php $mgmt_head = false; foreach ($nav_groups as $gid => [$gic, $gname, $keys]): ?>
                <?php if (!$mgmt_head && !in_array($gid, ADMIN_NAV_MINE, true)): $mgmt_head = true; ?><div class="gna-super" role="presentation"><span class="gna-sec-ic" aria-hidden="true"><?php echo gn_img('einstellungen', 20); ?></span><span class="gna-sec-t">Verwaltung</span></div><?php endif; ?>
                <?php $g_open = in_array($tab, $keys, true) || in_array(ADMIN_NAV_PARENT[$tab] ?? '', $keys, true) || ($gid === 'account' && !isset($TABS[$tab])); $g_n = count($keys) + ($gid === 'account' ? count($member_links) : 0); ?>
                <div class="gna-g<?php echo $g_open ? ' open' : ''; ?>" data-g="<?php echo e($gid); ?>">
                <button type="button" class="gna-sec gna-sec-btn" id="adg-<?php echo e($gid); ?>" data-gna-act="grp" aria-expanded="<?php echo $g_open ? 'true' : 'false'; ?>" aria-controls="adl-<?php echo e($gid); ?>" title="<?php echo e($gname); ?>"><span class="gna-sec-ic" aria-hidden="true"><?php echo gn_icon_html($gic, 'adg:' . $gid, 20); ?></span><span class="gna-sec-t"><?php echo e($gname); ?></span><span class="gna-sec-n" aria-label="<?php echo $g_n; ?> Einträge"><?php echo $g_n; ?></span><i class="gna-chev" aria-hidden="true">▸</i></button>
                <ul class="gna-grp" id="adl-<?php echo e($gid); ?>" aria-labelledby="adg-<?php echo e($gid); ?>">
                <?php foreach ($keys as $k): [$ic, $label] = $TABS[$k]; $lk = $locked_ui && $k !== 'account'; $nb = $info['open'][$k][2] ?? 0; ?>
                    <li><a href="admin.php?tab=<?php echo $k; ?>" class="<?php echo $tab === $k || (ADMIN_NAV_PARENT[$tab] ?? '') === $k ? 'active' : ''; ?><?php echo $lk ? ' locked' : ''; ?>"<?php echo $tab === $k || (ADMIN_NAV_PARENT[$tab] ?? '') === $k ? ' aria-current="page"' : ''; ?><?php echo $lk ? ' aria-disabled="true" tabindex="-1"' : ''; ?> title="<?php echo e($label); ?>"><span class="ni" aria-hidden="true"><?php echo gn_icon_html($ic, 'tab:' . $k, 22); ?></span><span class="nt"><?php echo e($label); ?></span><?php if ($nb): ?><span class="gna-badge" aria-label="<?php echo (int)$nb; ?> offen"><?php echo (int)$nb; ?></span><?php endif; ?></a></li>
                <?php endforeach; ?>
                <?php if ($gid === 'account') foreach ($member_links as [$lic, $llabel, $lhref]): ?>
                    <li><a href="<?php echo e($lhref); ?>" class="gna-link<?php echo $locked_ui ? ' locked' : ''; ?>"<?php echo $locked_ui ? ' aria-disabled="true" tabindex="-1"' : ''; ?><?php echo strpos($lhref, 'https://') === 0 ? ' rel="noreferrer"' : ''; ?> title="<?php echo e($llabel); ?>"><span class="ni" aria-hidden="true"><?php echo gn_member_icon($lic, $lhref, 22); ?></span><span class="nt"><?php echo e($llabel); ?></span><?php if (strpos($lhref, 'https://') === 0): ?><span class="gna-ext" aria-label="(eigener Dienst)">↗</span><?php endif; ?></a></li>
                <?php endforeach; ?>
                </ul>
                </div>
            <?php endforeach; ?>
        </nav>
        <div class="side-foot">
            <button type="button" class="side-link" id="paletteBtn" title="Befehle (Strg K)"><span class="ni" aria-hidden="true">⌘</span><span class="nt">Befehle <kbd>Strg K</kbd></span></button>
            <a href="index.php" class="side-link" title="Zur Startseite"><span class="ni" aria-hidden="true">←</span><span class="nt">Zur Startseite</span></a>
        </div>
    </aside>

    <main class="main gna-main" data-nxm-c4="760">
        <header class="topbar gna-top">
            <button type="button" class="gna-ibtn gna-menu-btn" data-gna-act="nav" aria-controls="adSide" aria-expanded="false" title="Bereiche der Zentrale"><span aria-hidden="true">▦</span> <span>Bereiche</span></button>
            <div class="gna-title">
                <div class="hud-tag gna-crumb">Zentrale<?php echo $nav_group !== '' && $nav_group !== $TABS[$tab][1] ? ' › ' . e($nav_group) : ''; ?></div>
                <h1><span aria-hidden="true"><?php [$h1t, $h1s] = in_array($tab, ['account', 'system'], true) ? kp_ctx() : ['', ''];
                    $h1k = $h1s !== '' && $h1t === $tab ? 'kp:' . $h1s : ($tab === 'dienste' ? 'zs:' . zs_dienst_sub((string)($_GET['d'] ?? ''), $me) : 'tab:' . $tab);
                    echo gn_icon_html($TABS[$tab][0], gn_img_key($h1k) !== null ? $h1k : 'tab:' . $tab, 32); ?></span> <?php echo e($TABS[$tab][1]); ?></h1>
            </div>
            <div class="gna-tools user-bar">
                <button type="button" class="btn btn-sm gna-search" data-gna-act="palette" title="Befehle und Bereiche suchen (Strg K)"><span aria-hidden="true">⌕</span><span class="gna-st"> Suchen</span> <kbd>Strg K</kbd></button>
                <button type="button" class="gna-ibtn gna-info-btn" data-gna-act="info" aria-controls="adInfo" aria-expanded="<?php echo $info_off ? 'false' : 'true'; ?>" aria-label="Schnellinfo ein-/ausblenden" title="Schnellinfo"><span aria-hidden="true"><?= gn_ui('info') ?></span><?php $open_n = $info ? array_sum(array_column($info['open'], 2)) : 0; if ($open_n): ?><span class="gna-badge gna-dot"><?php echo $open_n; ?></span><?php endif; ?></button>
                <div class="me">
                    <?php echo avatar($me, 'lg'); ?>
                    <div class="me-t"><b><?php echo e(user_label($me)); ?></b><?php $rk = user_rank($me); ?><small style="color: <?php echo e($rk['color']); ?>; --rc: <?php echo e($rk['color']); ?>;"><?php echo e($rk['label']); ?></small></div>
                    <form method="POST"><input type="hidden" name="action" value="logout"><button class="btn btn-sm btn-danger" title="Abmelden" aria-label="Abmelden">⏻</button></form>
                </div>
            </div>
        </header>

        <?php site_banners(); ?>
        <?php if ($must_pw): ?><div class="flash warn">🔑 <b>Bitte ändere jetzt dein Passwort.</b> <?php echo strtotime($me['password_changed']) < time() - max(1, $pol['max_age']) * 86400 && $pol['max_age'] ? 'Es ist älter als ' . $pol['max_age'] . ' Tage.' : 'Ein Administrator hat einen Passwortwechsel angefordert.'; ?> Bis dahin sind die anderen Bereiche gesperrt.</div><?php endif; ?>
        <?php if ($must_2fa): ?><div class="flash warn">🔐 <b>Zwei-Faktor-Anmeldung ist für Administratoren Pflicht.</b> Richte sie unten unter „Zwei-Faktor“ ein – bis dahin sind die anderen Bereiche gesperrt.</div><?php endif; ?>
        <?php if (isset($_GET['welcome'])): ?>
            <div class="welcome"><b>✓ SYSTEM INITIALISIERT.</b> Dein Administrator-Konto ist eingerichtet und du bist angemeldet. Unter <a href="admin.php?tab=users">Benutzer</a> kannst du weitere Konten anlegen, unter <a href="admin.php?tab=roles">Rollen &amp; Rechte</a> festlegen, wer was darf.</div>
        <?php endif; ?>
        <?php if ($flash): ?><div class="flash ok"><?php echo e($flash); ?></div><?php endif; ?>
        <?php if ($flash_err): ?><div class="flash err"><?php echo e($flash_err); ?></div><?php endif; ?>
        <?php if ($settings['maintenance']): ?><div class="flash warn">Wartungsmodus ist aktiv – Besucher sehen nur den Wartungshinweis. <?php if (can('system.manage')): ?><a href="admin.php?tab=system">Ausschalten</a><?php endif; ?></div><?php endif; ?>

<?php if (isset(ZS_DIENST_TABS[$tab])) echo zs_submenu_html(zs_dienst_items($me), $tab); ?>
<?php if ($tab === 'overview'): $open_tabs = $info['open'] ?? []; $open_first = array_key_first($open_tabs); ?>
        <div class="gna-grid nx-masonry">
            <a class="kpi sz-s" href="<?php echo isset($TABS['users']) ? 'admin.php?tab=users' : '#'; ?>"><span class="k">Benutzer</span><span class="v" data-count="<?php echo $stats['users']; ?>">0</span><span class="s"><?php echo $stats['users_all'] - $stats['users']; ?> deaktiviert · <?php echo count($roles); ?> Rollen</span><i aria-hidden="true"><?php echo gn_emoji_img('👥', 28); ?></i></a>
            <a class="kpi sz-s" href="<?php echo can('sessions.manage') ? 'admin.php?tab=sessions' : '#'; ?>"><span class="k">Gerade online</span><span class="v" data-count="<?php echo $stats['online']; ?>">0</span><span class="s"><?php echo $stats['sessions']; ?> Sitzungen · 2FA <?php echo $stats['tfa']; ?>/<?php echo $stats['users']; ?></span><i aria-hidden="true"><?php echo gn_emoji_img('🟢', 28); ?></i></a>
            <a class="kpi sz-s <?php echo $open_tabs ? 'warn' : ''; ?>" href="<?php echo $open_first ? 'admin.php?tab=' . e($open_first) : '#'; ?>"><span class="k">Offen</span><span class="v" data-count="<?php echo $open_n; ?>">0</span><span class="s"><?php echo $open_tabs ? count($open_tabs) . ' Bereich' . (count($open_tabs) === 1 ? '' : 'e') . ' · ' . e($open_tabs[$open_first][1]) : '✓ nichts zu prüfen'; ?></span><i aria-hidden="true"><?php echo gn_emoji_img('📥', 28); ?></i></a>
            <div class="kpi sz-s <?php echo $stats['fails24'] ? 'alert' : ''; ?>"><span class="k">Sicherheit</span><span class="v" data-count="<?php echo $stats['fails24']; ?>">0</span><span class="s">Fehlversuche (24 Std.) · <?php echo $stats['locked']; ?> IP gesperrt</span><i aria-hidden="true"><?php echo gn_emoji_img('🛡️', 28); ?></i></div>
            <a class="kpi sz-s" href="<?php echo isset($TABS['pages']) ? 'admin.php?tab=pages' : '#'; ?>"><span class="k">Seiten</span><span class="v" data-count="<?php echo $stats['pages']; ?>">0</span><span class="s"><?php echo $stats['custom']; ?> eigene · <?php echo $stats['protected']; ?> geschützt</span><i aria-hidden="true"><?php echo gn_emoji_img('🗂️', 28); ?></i></a>
            <a class="kpi sz-s" href="linkcheck.php"><span class="k">Links</span><span class="v" data-count="<?php echo count($links); ?>">0</span><span class="s <?php echo $lc_bad ? 'red' : ''; ?>"><?php echo $lc['checked_at'] ? ($lc_bad ? "$lc_bad kaputt" : '✓ alle erreichbar') : 'noch nicht geprüft'; ?></span><i aria-hidden="true"><?php echo gn_emoji_img('🔗', 28); ?></i></a>
            <a class="kpi sz-s" href="calendar.php"><span class="k">Termine</span><span class="v" data-count="<?php echo $cal_events; ?>">0</span><span class="s"><?php echo $cal_subs; ?> Abos · <?php echo $upcoming ? e($upcoming[0]['title'] . ' ' . relative_days($upcoming[0]['ts'])) : 'kein Countdown'; ?></span><i aria-hidden="true"><?php echo gn_emoji_img('📅', 28); ?></i></a>
            <div class="kpi sz-s"><span class="k">Status</span><span class="v small <?php echo $settings['maintenance'] ? 'gold' : 'green'; ?>"><?php echo $settings['maintenance'] ? 'Wartung' : 'Online'; ?></span><span class="s">NSFW-Links anzeigen (nur für Verified 18+): <?php echo $settings['show_nsfw'] ? 'an' : 'aus'; ?><?php echo $stats['blocked'] ? ' · ' . $stats['blocked'] . ' IP-Sperren' : ''; ?></span><i aria-hidden="true"><?php echo gn_emoji_img('🛰️', 28); ?></i></div>

            <?php if (can('announce.manage')): ?>
            <form method="POST" class="panel announce sz-xl" id="announce">
            <input type="hidden" name="tab" value="overview"><input type="hidden" name="action" value="announce_save">
            <div class="panel-title"><span>// <?php echo gn_img('socialbot', 22); ?> Ankündigung für alle</span><?php if (announcement_active($ann)): ?><span class="dot-ok">sichtbar</span><?php elseif (trim($ann['text']) !== ''): ?><span class="dot-off">abgelaufen / Zielgruppe</span><?php endif; ?></div>
            <textarea name="text" rows="2" maxlength="500" placeholder="z. B. Heute ab 22 Uhr Wartung · Neue Galerie online!"><?php echo e($ann['text']); ?></textarea>
            <div class="ann-row">
                <label>Stil <select name="level"><?php foreach (['info' => 'Info', 'success' => 'Erfolg', 'warn' => 'Warnung', 'danger' => 'Wichtig'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo $ann['level'] === $k ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></label>
                <label>Für <select name="audience"><?php foreach (['all' => 'alle', 'users' => 'nur Angemeldete', 'guests' => 'nur Besucher'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo $ann['audience'] === $k ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></label>
                <label>bis <input type="datetime-local" name="until" value="<?php echo $ann['until'] ? e(date('Y-m-d\TH:i', strtotime($ann['until']))) : ''; ?>"></label>
                <label class="check"><input type="checkbox" name="dismissible" value="1" <?php echo $ann['dismissible'] ? 'checked' : ''; ?>> wegklickbar</label>
                <span style="flex: 1;"></span>
                <?php if (trim($ann['text']) !== ''): ?><button type="submit" name="clear" value="1" class="btn btn-sm btn-danger" formnovalidate>Entfernen</button><?php endif; ?>
                <button class="btn btn-sm btn-gold">Veröffentlichen</button>
            </div>
            </form>
            <?php endif; ?>

            <section class="panel sz-m" aria-label="Aktivität der letzten 14 Tage">
                <div class="panel-title"><span>// Aktivität – 14 Tage</span><span class="legend"><i class="l1"></i>Logins <i class="l2"></i>Aktionen <i class="l3"></i>Fehlversuche</span></div>
                <?php $max = max(1, max(array_map(function ($a) { return $a['login'] + $a['other'] + $a['sec']; }, $activity))); ?>
                <div class="chart-wrap scroll-x"><svg class="chart" viewBox="0 0 560 170" role="img" aria-label="Aktivität der letzten 14 Tage">
                    <?php $i = 0; foreach ($activity as $day => $a): $x = 10 + $i * 39; $y = 140; ?>
                        <?php foreach ([['login', 'var(--accent-cyan)'], ['other', 'var(--accent-gold)'], ['sec', 'var(--accent-red)']] as [$k, $col]): $h = $a[$k] / $max * 120; if ($h <= 0) continue; $y -= $h; ?>
                            <rect x="<?php echo $x; ?>" y="<?php echo round($y, 1); ?>" width="26" height="<?php echo round($h, 1); ?>" fill="<?php echo $col; ?>" class="bar"><title><?php echo date('d.m.', strtotime($day)) . ': ' . $a[$k] . ' ' . ['login' => 'Logins', 'other' => 'Aktionen', 'sec' => 'Fehlversuche'][$k]; ?></title></rect>
                        <?php endforeach; ?>
                        <text x="<?php echo $x + 13; ?>" y="160" text-anchor="middle"><?php echo date('d.', strtotime($day)); ?></text>
                    <?php $i++; endforeach; ?>
                    <line x1="5" y1="140.5" x2="555" y2="140.5" />
                </svg></div>
            </section>
            <section class="panel sz-m" aria-label="Schnellzugriff">
                <div class="panel-title"><span>// Schnellzugriff</span></div>
                <div class="quick">
                    <?php foreach (admin_quick_actions() as [$qic, $qlabel, $qhref]): ?><a href="<?php echo e($qhref); ?>"><span class="qi" aria-hidden="true"><?php echo gn_emoji_img($qic, 28); ?></span><span><?php echo e($qlabel); ?></span></a><?php endforeach; ?>
                    <?php if (can('settings.nsfw')): ?>
                        <form method="POST"><input type="hidden" name="action" value="toggle_nsfw"><input type="hidden" name="back" value="admin.php"><button><span class="qi" aria-hidden="true">18+</span><span>NSFW-Links <?php echo $settings['show_nsfw'] ? 'ausblenden' : 'anzeigen (nur Verified 18+)'; ?></span></button></form>
                    <?php endif; ?>
                </div>
            </section>


            <section class="panel sz-m" aria-label="Zuletzt passiert">
                <div class="panel-title"><span>// Zuletzt passiert</span><?php if (can('audit.view')): ?><a href="admin.php?tab=audit" class="btn btn-sm">Alles</a><?php endif; ?></div>
                <div class="feed-list">
                    <?php foreach ($recent as $r): ?>
                        <div class="fl lv-<?php echo e($r['level']); ?>"><span class="fl-dot"></span><div><b><?php echo e(gn_klar((string)$r['action'])); ?></b><?php echo $r['detail'] !== '' ? ' <span class="muted">· ' . e(mb_substr($r['detail'], 0, 70)) . '</span>' : ''; ?><small><?php echo e($r['username'] ?: 'System'); ?> · <?php echo e(ago($r['ts'])); ?></small></div></div>
                    <?php endforeach; ?>
                    <?php if (!$recent): ?><div class="muted">Noch keine Einträge.</div><?php endif; ?>
                </div>
            </section>
            <section class="panel sz-m" aria-label="Team">
                <div class="panel-title"><span>// Team</span><?php if (isset($TABS['users'])): ?><a href="admin.php?tab=users" class="btn btn-sm">Verwalten</a><?php endif; ?></div>
                <div class="team scroll">
                    <?php foreach ($users as $u): ?>
                        <div class="tm <?php echo $u['active'] ? '' : 'off'; ?>"><?php echo avatar($u, !empty($u['online']) ? 'online' : ''); ?><div><b><?php echo e($u['display_name'] ?: $u['username']); ?></b><?php $rk = user_rank($u); ?><small style="color: <?php echo e($rk['color']); ?>; --rc: <?php echo e($rk['color']); ?>;"><?php echo e($rk['label']); ?></small></div><span class="muted"><?php echo e(ago($u['last_login'])); ?></span></div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>

<?php elseif ($tab === 'users'): ?>
        <?php echo admin_kdl_card($me) . admin_kdl_extra($me); ?>
        <?php if (!empty($detail)): $dd = $detail; ?>
        <div class="panel udetail">
            <div class="panel-title"><span>// Benutzer-Details</span><a href="admin.php?tab=users" class="btn btn-sm">✕ Schließen</a></div>
            <div class="ud-head">
                <?php echo avatar($dd, 'xl'); ?>
                <div>
                    <b><?php echo e(user_label($dd)); ?></b>
                    <small>@<?php echo e($dd['username']); ?> · <?php echo $dd['active'] ? '<span class="dot-ok">aktiv</span>' : '<span class="dot-off">deaktiviert</span>'; ?></small>
                    <small>dabei seit <?php echo e(date('d.m.Y', strtotime($dd['created_at']))); ?> · Passwort geändert <?php echo e(ago($dd['password_changed'])); ?><?php echo $dd['invited_by'] ? ' · eingeladen von ' . e($dd['invited_by']) : ''; ?></small>
                    <?php echo admin_roles_chips($me, $dd, $dd['roles'] ?? [], can('roles.manage')); ?>
                    <div class="badges">
                        <?php echo $has2($dd) ? '<span class="bdg ok">2FA aktiv</span>' : '<span class="bdg">ohne 2FA</span>'; ?><?php echo $lvl_badge($dd); ?>
                        <?php if ($dd['must_change_pw']): ?><span class="bdg warn">muss Passwort ändern</span><?php endif; ?>
                        <?php if ($dd['expires_at']): ?><span class="bdg <?php echo user_expired($dd) ? 'bad' : 'warn'; ?>"><?php echo user_expired($dd) ? 'abgelaufen' : 'läuft ab'; ?> <?php echo e(date('d.m.Y', strtotime($dd['expires_at']))); ?></span><?php endif; ?>
                        <?php if ($dd['note'] !== ''): ?><span class="bdg"><?= gn_ui('bearbeiten') ?> <?php echo e($dd['note']); ?></span><?php endif; ?>
                        <?php if (($v18l = v18_admin_label((int)$dd['id'])) !== ''): ?><span class="bdg">18+ <?php echo e($v18l); ?></span><?php endif; ?>
                    </div>
                </div>
                <div class="ud-actions">
                    <?php if ($can_um && ((int)$dd['id'] === (int)$me['id'] || roles_user_why($me, $dd) === '')): ?>
                        <button type="button" class="btn btn-sm btn-gold" data-user-edit="<?php echo e(json_encode(['id' => $dd['id'], 'username' => $dd['username'], 'display_name' => $dd['display_name'], 'role_id' => $dd['role_id'], 'active' => $dd['active'], 'note' => $dd['note'], 'expires_at' => $dd['expires_at'] ? substr($dd['expires_at'], 0, 10) : '', 'must_change_pw' => $dd['must_change_pw']])); ?>">Bearbeiten</button>
                    <?php endif; ?>
                    <?php if (can('security.manage') && $has2($dd)): ?>
                        <form method="POST" onsubmit="return confirm('Zwei-Faktor für diesen Benutzer zurücksetzen?');"><input type="hidden" name="tab" value="users"><input type="hidden" name="back_user" value="<?php echo (int)$dd['id']; ?>"><input type="hidden" name="action" value="user_2fa_reset"><input type="hidden" name="id" value="<?php echo (int)$dd['id']; ?>"><button class="btn btn-sm">2FA zurücksetzen</button></form>
                    <?php endif; ?>
                    <?php if (can('sessions.manage') && $detail_sessions): ?>
                        <form method="POST"><input type="hidden" name="tab" value="users"><input type="hidden" name="back_user" value="<?php echo (int)$dd['id']; ?>"><input type="hidden" name="action" value="sessions_user_revoke"><input type="hidden" name="id" value="<?php echo (int)$dd['id']; ?>"><button class="btn btn-sm btn-danger">⏻ Alle Geräte abmelden</button></form>
                    <?php endif; ?>
                    <?php if (can('audit.view')): ?><a class="btn btn-sm" href="admin.php?tab=audit&amp;user=<?php echo urlencode($dd['username']); ?>">Protokoll</a><?php endif; ?>
                    <?php if (acc18_is_owner($me) && (int)$dd['id'] !== (int)$me['id']): $svc = acc18_service_flag((int)$dd['id']); ?>
                        <?php if (!acc18_excluded($dd)): ?><a class="btn btn-sm" href="admin.php?tab=nx_accounts&amp;age_grant_user=<?php echo (int)$dd['id']; ?>#nx-grant-pre">＋ 18+ manuell freigeben…</a><?php endif; ?>
                        <form method="POST" data-confirm="<?php echo $svc ? 'Kennzeichen „Dienst-/Bot-Konto“ entfernen?' : 'Als Dienst-/Bot-Konto kennzeichnen? Es bekommt dann nie Verified 18+ oder 18++ – eine Konto-Freigabe endet sofort.'; ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="back_user" value="<?php echo (int)$dd['id']; ?>"><input type="hidden" name="action" value="nx_acc_service"><input type="hidden" name="uid" value="<?php echo (int)$dd['id']; ?>"><input type="hidden" name="on" value="<?php echo $svc ? '0' : '1'; ?>"><button class="btn btn-sm"><?php echo $svc ? 'Dienst-Konto: Kennzeichen entfernen' : 'Als Dienst-/Bot-Konto kennzeichnen'; ?></button></form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="grid3">
                <div>
                    <div class="sub-title">Geräte &amp; Sitzungen (<?php echo count($detail_sessions); ?>)</div>
                    <?php foreach ($detail_sessions as $se): [$dic, $dlb] = device_label($se['agent']); ?>
                        <div class="sess"><span class="sess-ic"><?php echo gn_sym($dic); ?></span><div><b><?php echo e($dlb); ?></b><small><?php echo e($se['ip']); ?> · aktiv <?php echo e(ago($se['last_seen'])); ?><?php echo $se['remember'] ? ' · 30 Tage' : ''; ?></small></div>
                            <?php if (can('sessions.manage')): ?><form method="POST"><input type="hidden" name="tab" value="users"><input type="hidden" name="back_user" value="<?php echo (int)$dd['id']; ?>"><input type="hidden" name="action" value="session_revoke"><input type="hidden" name="sid" value="<?php echo e($se['id']); ?>"><button class="btn btn-sm" title="Abmelden">⏻</button></form><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$detail_sessions): ?><div class="muted small">Keine aktive Sitzung.</div><?php endif; ?>
                </div>
                <div>
                    <div class="sub-title">Login-Adressen</div>
                    <?php foreach ($detail_ips as $ipr): ?><div class="kv"><span class="mono"><?php echo e($ipr['ip']); ?></span><span class="muted small"><?php echo (int)$ipr['n']; ?>× · <?php echo e(ago($ipr['last'])); ?></span></div><?php endforeach; ?>
                    <?php if (!$detail_ips): ?><div class="muted small">Noch keine Logins protokolliert.</div><?php endif; ?>
                </div>
                <div>
                    <div class="sub-title">Verlauf</div>
                    <div class="feed-list compact">
                        <?php foreach ($detail_log as $r): ?><div class="fl lv-<?php echo e($r['level']); ?>"><span class="fl-dot"></span><div><b><?php echo e(gn_klar((string)$r['action'])); ?></b><?php echo $r['detail'] !== '' ? ' <span class="muted">· ' . e(mb_substr($r['detail'], 0, 60)) . '</span>' : ''; ?><small><?php echo e(ago($r['ts'])); ?> · <?php echo e($r['ip']); ?></small></div></div><?php endforeach; ?>
                        <?php if (!$detail_log): ?><div class="muted small">Keine Einträge.</div><?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php echo admin_uperm_section($me, $dd); ?>
        <?php endif; ?>

        <div class="panel">
            <div class="panel-title"><span>// <?php echo count($users); ?> Benutzer</span><?php if ($can_um): ?><button type="button" class="btn btn-sm btn-gold" data-user-edit="new" id="newUserBtn">＋ Benutzer anlegen</button><?php endif; ?></div>
            <div class="u-toolbar">
                <input type="search" id="uSearch" placeholder="Suchen: Name, Notiz, IP …">
                <select id="uRole"><option value="">Alle Rollen</option><?php foreach ($roles as $r): ?><option value="<?php echo (int)$r['id']; ?>"><?php echo e($r['name']); ?></option><?php endforeach; ?></select>
                <select id="uState"><option value="">Alle</option><option value="active">aktiv</option><option value="off">deaktiviert</option><option value="online">gerade online</option><option value="no2fa">ohne 2FA</option><option value="expiring">mit Ablaufdatum</option><option value="must">Passwortwechsel offen</option><?php if (can('roles.manage')): ?><option value="einzeln">hat einzelne Rechte</option><?php endif; ?></select>
                <span class="muted small" id="uCount"></span>
            </div>
            <?php if ($can_um): ?>
            <form method="POST" class="bulk" id="bulkForm" hidden onsubmit="return this.op.value !== 'delete' || confirm('Ausgewählte Benutzer wirklich löschen? Auch ihre Konten in den Diensten (z. B. Dateien in der GhostCloud, Postfach) werden endgültig gelöscht.');">
                <input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="user_bulk">
                <b id="bulkN">0</b> ausgewählt:
                <select name="op" id="bulkOp">
                    <option value="activate">✓ aktivieren</option><option value="deactivate">⦸ deaktivieren</option><option value="logout">⏻ abmelden</option>
                    <option value="must_change">Passwortwechsel erzwingen</option><option value="role">Rolle hinzufügen …</option><option value="expire">Ablaufdatum setzen …</option><option value="delete">✕ löschen</option>
                </select>
                <select name="role_id" id="bulkRole" hidden aria-label="Rolle"><?php foreach ($roles_start as $r): ?><option value="<?php echo (int)$r['id']; ?>"><?php echo e($r['name']); ?></option><?php endforeach; ?></select>
                <input type="date" name="date" id="bulkDate" hidden title="leer = nie">
                <button class="btn btn-sm btn-gold">Ausführen</button>
                <button type="button" class="btn btn-sm" id="bulkClear">Auswahl aufheben</button>
            </form>
            <?php endif; ?>
            <div class="table-wrap">
                <table class="tbl" id="userTable">
                    <thead><tr><?php if ($can_um): ?><th class="cb"><input type="checkbox" id="uAll" title="Alle sichtbaren auswählen"></th><?php endif; ?><th>Benutzer</th><th>Rolle</th><th>Status</th><th>Letzter Login</th><th>Geräte</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($users as $u):
                        $online = !empty($u['online']);
                        $flags = trim(($u['active'] ? 'active' : 'off') . ($online ? ' online' : '') . (!$has2($u) ? ' no2fa' : '') . ($u['expires_at'] ? ' expiring' : '') . ($u['must_change_pw'] ? ' must' : '') . (!empty($user_extra[(int)$u['id']]) ? ' einzeln' : ''));
                        $touch = (int)$u['id'] === (int)$me['id'] || roles_user_why($me, $u + ['roles' => $user_roles[(int)$u['id']] ?? []]) === ''; ?>
                        <tr class="<?php echo $u['active'] ? '' : 'off'; ?>" data-role="<?php echo e(implode(' ', array_map(fn($x) => (int)$x['id'], $user_roles[(int)$u['id']] ?? [])) ?: (int)$u['role_id']); ?>" data-flags="<?php echo $flags; ?>" data-search="<?php echo e(mb_strtolower($u['username'] . ' ' . $u['display_name'] . ' ' . $u['note'] . ' ' . $u['last_ip'])); ?>">
                            <?php if ($can_um): ?><td class="cb"><?php if ($touch): ?><input type="checkbox" name="ids[]" value="<?php echo (int)$u['id']; ?>" form="bulkForm" class="u-cb"><?php endif; ?></td><?php endif; ?>
                            <td><a class="ucell" href="admin.php?tab=users&amp;user=<?php echo (int)$u['id']; ?>"><?php echo avatar($u, $online ? 'online' : ''); ?><div><b><?php echo e($u['display_name'] ?: $u['username']); ?></b><small>@<?php echo e($u['username']); ?><?php echo $u['id'] == $me['id'] ? ' · du' : ''; ?><?php echo $u['note'] !== '' ? ' · ' . e($u['note']) : ''; ?></small></div></a></td>
                            <td><?php echo admin_roles_chips($me, $u, $user_roles[(int)$u['id']] ?? [], can('roles.manage')); ?><?php if ($xn = $user_extra[(int)$u['id']] ?? 0): ?><a class="up-badge" href="admin.php?tab=users&amp;user=<?php echo (int)$u['id']; ?>#einzelrechte">+<?php echo (int)$xn; ?> einzeln</a><?php endif; ?></td>
                            <td>
                                <?php echo $u['active'] ? (user_expired($u) ? '<span class="dot-off">abgelaufen</span>' : '<span class="dot-ok">aktiv</span>') : '<span class="dot-off">deaktiviert</span>'; ?>
                                <span class="mini-badges"><?php echo $has2($u) ? '<i title="Zwei-Faktor aktiv">' . gn_ui('schloss') . '</i>' : ''; ?><?php echo $lvl_badge($u); ?><?php echo $u['must_change_pw'] ? '<i title="Muss Passwort ändern">' . gn_ui('schluessel') . '</i>' : ''; ?><?php echo (function_exists('dsp_email_listed') && dsp_email_listed((string)($u['email'] ?? ''))) ? '<i title="Wegwerf-E-Mail-Adresse (nur Hinweis)">' . gn_ui('verboten') . '</i>' : ''; ?><?php echo $u['expires_at'] && !user_expired($u) ? '<i title="Läuft ab am ' . e(date('d.m.Y', strtotime($u['expires_at']))) . '" role="img" aria-label="Befristet">' . gn_ui('sanduhr') . '</i>' : ''; ?></span>
                            </td>
                            <td><?php echo e(ago($u['last_login'])); ?><?php echo $u['last_ip'] ? '<small class="muted"> · ' . e($u['last_ip']) . '</small>' : ''; ?></td>
                            <td><?php echo (int)$u['session_count']; ?><?php echo $online ? ' <span class="dot-ok">online</span>' : ''; ?></td>
                            <td class="actions">
                                <a class="btn btn-sm" href="admin.php?tab=users&amp;user=<?php echo (int)$u['id']; ?>" title="Details">ⓘ</a>
                                <?php if ($can_um && $touch): ?>
                                <button type="button" class="btn btn-sm btn-gold" title="Bearbeiten" aria-label="Bearbeiten" data-user-edit="<?php echo e(json_encode(['id' => $u['id'], 'username' => $u['username'], 'display_name' => $u['display_name'], 'role_id' => $u['role_id'], 'active' => $u['active'], 'note' => $u['note'], 'expires_at' => $u['expires_at'] ? substr($u['expires_at'], 0, 10) : '', 'must_change_pw' => $u['must_change_pw']])); ?>"><?php echo gn_ui('bearbeiten'); ?></button>
                                <form method="POST"><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="user_logout"><input type="hidden" name="id" value="<?php echo (int)$u['id']; ?>"><button class="btn btn-sm" title="Alle Sitzungen beenden">⏻</button></form>
                                <?php if ($u['id'] != $me['id']): ?>
                                    <form method="POST" onsubmit="return confirm('Benutzer „<?php echo e(addslashes($u['username'])); ?>“ löschen? Auch die Konten in den Diensten (z. B. Dateien in der GhostCloud, Postfach) werden endgültig gelöscht.');"><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="user_delete"><input type="hidden" name="id" value="<?php echo (int)$u['id']; ?>"><button class="btn btn-sm btn-danger" title="Löschen">✕</button></form>
                                <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="modal-overlay" id="userModal" role="dialog" aria-modal="true">
            <form method="POST" class="modal-box" id="userForm" autocomplete="off">
                <button type="button" class="modal-close" data-close aria-label="Schließen">&times;</button>
                <div class="panel-title" id="userFormTitle">// Benutzer anlegen</div>
                <input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="user_save"><input type="hidden" name="id" value="">
                <div class="f2">
                    <div><label class="field">Benutzername *</label><input type="text" name="username" required minlength="3" maxlength="32" autocomplete="off"></div>
                    <div><label class="field">Anzeigename</label><input type="text" name="display_name" maxlength="60"></div>
                </div>
                <div id="rolePickWrap"><label class="field">Startrolle * <span class="muted small">(weitere Rollen danach über ＋ in der Liste)</span></label>
                <div class="role-pick">
                    <?php foreach ($roles_start as $r): ?>
                        <label class="rp" style="--rc: <?php echo e($r['color']); ?>;"><input type="radio" name="role_id" value="<?php echo (int)$r['id']; ?>" <?php echo $r['name'] === 'Mitglied' ? 'checked' : ''; ?>><span><b><?php echo e($r['name']); ?></b><small><?php echo e($r['description']); ?></small></span></label>
                    <?php endforeach; ?>
                </div></div>
                <label class="field" id="pwLabel">Passwort *</label>
                <div class="pw-row"><input type="text" name="password" id="userPw" minlength="8" autocomplete="new-password" spellcheck="false"><button type="button" class="btn btn-sm" id="genPw" title="Sicheres Passwort erzeugen">Erzeugen</button><button type="button" class="btn btn-sm" id="copyPw" title="Kopieren">⧉</button><button type="submit" class="btn btn-sm" id="sendPw" form="pwLinkForm" hidden title="Einmal-Link (24 h) an die eigene, bestätigte E-Mail-Adresse des Kontos senden – du siehst weder Link noch Passwort">Neues Passwort senden</button></div>
                <p class="muted small" id="pwHint">Mindestens <?php echo $pol['min']; ?> Zeichen<?php echo $pol['classes'] ? ', ' . $pol['classes'] . ' Zeichenarten' : ''; ?>. Gib es dem Benutzer sicher weiter – er kann es danach unter „Mein Konto“ ändern.</p>
                <p class="muted small" id="pwSendHint" hidden>Besser ohne Weitergeben: „Neues Passwort senden“ schickt dem Konto einen Einmal-Link (24 Stunden) an seine bestätigte E-Mail-Adresse. Du siehst weder Link noch Passwort; ältere Links werden ungültig.</p>
                <label class="field">Notiz (nur für Admins)</label>
                <input type="text" name="note" maxlength="200" placeholder="z. B. Discord-Name, Zweck des Kontos">
                <div class="f2">
                    <div><label class="field">Konto läuft ab am (optional)</label><input type="date" name="expires_at"></div>
                    <div><label class="field">&nbsp;</label><label class="check"><input type="checkbox" name="must_change_pw" value="1" checked> Muss Passwort beim nächsten Login ändern</label></div>
                </div>
                <label class="check"><input type="checkbox" name="active" value="1" checked> Konto aktiv</label>
                <button type="submit" class="btn btn-gold" style="width: 100%;">Speichern</button>
            </form>
            <form method="POST" id="pwLinkForm" hidden data-confirm="Link zum Setzen eines neuen Passworts an die eigenen Kanäle dieses Kontos senden? Ältere, noch offene Links werden ungültig."><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="user_pw_link"><input type="hidden" name="id" value=""></form>
        </div>

<?php elseif ($tab === 'roles'): ?>
        <?php admin_roles_view($me); ?>

<?php elseif ($tab === 'invites'): ?>
        <?php if (!empty($_GET['new'])): $nc = preg_replace('/[^A-Z0-9]/', '', $_GET['new']); ?>
            <div class="flash ok invite-new">Einladung erstellt: <code class="big-code"><?php echo e($nc); ?></code>
                <span class="inv-link"><input type="text" readonly value="<?php echo e($base_url . $nc); ?>" id="invLink"><button type="button" class="btn btn-sm" data-copy="#invLink">⧉ Link kopieren</button></span></div>
        <?php endif; ?>
        <div class="grid2">
            <form method="POST" class="panel">
                <input type="hidden" name="tab" value="invites"><input type="hidden" name="action" value="invite_create">
                <div class="panel-title"><span>// Neue Einladung</span></div>
                <p class="muted small" style="margin-top: 0;">Wer den Link öffnet, kann sich selbst ein Konto mit der gewählten Rolle anlegen – ohne dass du ein Passwort weitergeben musst.</p>
                <label class="field">Rolle</label>
                <select name="role_id"><?php foreach ($roles_start as $r): ?><option value="<?php echo (int)$r['id']; ?>" <?php echo $r['name'] === 'Mitglied' ? 'selected' : ''; ?>><?php echo e($r['name']); ?></option><?php endforeach; ?></select>
                <div class="f2">
                    <div><label class="field">Wie oft nutzbar</label><select name="max_uses"><?php foreach ([1, 3, 5, 10, 25, 100] as $n): ?><option value="<?php echo $n; ?>"><?php echo $n === 1 ? 'einmal' : $n . '×'; ?></option><?php endforeach; ?></select></div>
                    <div><label class="field">Gültig</label><select name="days"><option value="1">1 Tag</option><option value="7" selected>7 Tage</option><option value="30">30 Tage</option><option value="0">unbegrenzt</option></select></div>
                </div>
                <label class="field">Notiz</label><input type="text" name="note" maxlength="120" placeholder="z. B. für den Discord-Server">
                <button class="btn btn-gold" style="margin-top: 12px; width: 100%;">Einladung erstellen</button>
            </form>
            <div class="panel">
                <div class="panel-title"><span>// Zuletzt per Einladung registriert</span></div>
                <div class="feed-list">
                    <?php foreach ($invited as $iu): ?><div class="fl lv-info"><span class="fl-dot"></span><div><b><?php echo e($iu['display_name'] ?: $iu['username']); ?></b> <span class="muted">· <?php echo e($iu['note']); ?></span><small><?php echo e(ago($iu['created_at'])); ?></small></div></div><?php endforeach; ?>
                    <?php if (!$invited): ?><div class="muted">Noch niemand.</div><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="panel">
            <div class="panel-title"><span>// <?php echo count($invites); ?> Einladungen</span></div>
            <div class="table-wrap">
                <table class="tbl">
                    <thead><tr><th>Code</th><th>Rolle</th><th>Genutzt</th><th>Gültig bis</th><th>Von</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($invites as $i => $iv): ?>
                        <tr class="<?php echo $iv['state'] === 'ok' ? '' : 'off'; ?>">
                            <td><code class="mono"><?php echo e($iv['code']); ?></code><?php echo $iv['note'] !== '' ? '<br><small class="muted">' . e($iv['note']) . '</small>' : ''; ?></td>
                            <td><span class="role-pill" style="--rc: <?php echo e($iv['role_color']); ?>;"><?php echo e($iv['role_name']); ?></span></td>
                            <td><?php echo (int)$iv['uses']; ?> / <?php echo (int)$iv['max_uses']; ?> <?php echo ['ok' => '<span class="dot-ok">offen</span>', 'used' => '<span class="dot-off">aufgebraucht</span>', 'expired' => '<span class="dot-off">abgelaufen</span>'][$iv['state']]; ?></td>
                            <td><?php echo $iv['expires_at'] ? e(date('d.m.Y H:i', strtotime($iv['expires_at']))) : 'unbegrenzt'; ?></td>
                            <td><?php echo e($iv['created_by']); ?><small class="muted"> · <?php echo e(ago($iv['created_at'])); ?></small></td>
                            <td class="actions">
                                <?php if ($iv['state'] === 'ok'): ?><input type="hidden" id="inv<?php echo $i; ?>" value="<?php echo e($base_url . $iv['code']); ?>"><button type="button" class="btn btn-sm" data-copy="#inv<?php echo $i; ?>" title="Link kopieren">⧉</button><?php endif; ?>
                                <form method="POST"><input type="hidden" name="tab" value="invites"><input type="hidden" name="action" value="invite_delete"><input type="hidden" name="code" value="<?php echo e($iv['code']); ?>"><button class="btn btn-sm btn-danger" title="Löschen">✕</button></form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$invites): ?><tr><td colspan="6" class="muted">Noch keine Einladungen.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

<?php elseif ($tab === 'sessions'): ?>
        <div class="panel">
            <div class="panel-title"><span>// <?php echo count($all_sessions); ?> Sitzungen</span>
                <form method="POST" class="inline"><input type="hidden" name="tab" value="sessions"><input type="hidden" name="action" value="sessions_prune"><select name="days"><option value="7">inaktiv &gt; 7 Tage</option><option value="14" selected>inaktiv &gt; 14 Tage</option><option value="30">inaktiv &gt; 30 Tage</option></select><button class="btn btn-sm">Aufräumen</button></form>
            </div>
            <div class="table-wrap">
                <table class="tbl">
                    <thead><tr><th>Benutzer</th><th>Gerät</th><th>IP</th><th>Angemeldet</th><th>Zuletzt aktiv</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($all_sessions as $se): [$dic, $dlb] = device_label($se['agent']); $on = !empty($se['online']); ?>
                        <tr>
                            <td><a href="admin.php?tab=users&amp;user=<?php echo (int)$se['user_id']; ?>" class="ucell"><?php echo avatar($se, $on ? 'online' : ''); ?><div><b><?php echo e($se['display_name'] ?: $se['username']); ?></b><small>@<?php echo e($se['username']); ?></small></div></a></td>
                            <td title="<?php echo e($se['agent']); ?>"><?php echo gn_sym($dic) . ' ' . e($dlb); ?><?php echo $se['id'] === current_session_id() ? ' <span class="bdg ok">diese</span>' : ''; ?></td>
                            <td class="mono"><?php echo e($se['ip']); ?></td>
                            <td><?php echo e(ago($se['created'])); ?><?php echo $se['remember'] ? '<small class="muted"> · 30 Tage</small>' : ''; ?></td>
                            <td><?php echo $on ? '<span class="dot-ok">online</span>' : e(ago($se['last_seen'])); ?></td>
                            <td class="actions"><form method="POST"><input type="hidden" name="tab" value="sessions"><input type="hidden" name="action" value="session_revoke"><input type="hidden" name="sid" value="<?php echo e($se['id']); ?>"><button class="btn btn-sm btn-danger" title="Abmelden">⏻</button></form></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$all_sessions): ?><tr><td colspan="6" class="muted">Keine Sitzungen.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

<?php elseif ($tab === 'security'): ?>
        <div class="grid2">
            <form method="POST" class="panel">
                <input type="hidden" name="tab" value="security"><input type="hidden" name="action" value="security_save">
                <div class="panel-title"><span>// <?php echo gn_img('passwort', 22); ?> Passwort-Richtlinie</span></div>
                <div class="f2">
                    <div><label class="field">Mindestlänge</label><input type="number" name="pw_min" min="8" max="64" value="<?php echo $pol['min']; ?>"></div>
                    <div><label class="field">Zeichenarten (0–4)</label><select name="pw_classes"><?php foreach ([0 => 'egal', 2 => '2 von 4', 3 => '3 von 4', 4 => 'alle 4'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo $pol['classes'] === $k ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
                </div>
                <label class="field">Höchstalter (Tage, 0 = nie wechseln müssen)</label><input type="number" name="pw_max_age" min="0" max="3650" value="<?php echo $pol['max_age']; ?>">
                <label class="check"><input type="checkbox" name="pw_common" value="1" <?php echo $pol['common'] ? 'checked' : ''; ?>> Verbreitete Passwörter ablehnen (password, 12345678, qwertz …)</label>
                <label class="check"><input type="checkbox" name="pw_admin_2fa" value="1" <?php echo $pol['admin_2fa'] ? 'checked' : ''; ?>> Zwei-Faktor-Anmeldung für Administratoren Pflicht</label>
                <p class="muted small">Gilt als Standard für Systemrollen ohne eigenen 2FA-Hebel (<a href="admin.php?tab=roles#twofa">Rollen &amp; Rechte → 2FA-Hebel</a>, stellt nur die Besitzerin).</p>
                <p class="muted small">Zeichenarten: kleine Buchstaben, GROSSE Buchstaben, Ziffern, Sonderzeichen. Bestehende Passwörter bleiben gültig – die Regeln gelten beim nächsten Wechsel.</p>
                <button class="btn btn-gold" style="width: 100%;">Speichern</button>
            </form>
            <div class="panel" id="ipblock">
                <div class="panel-title"><span>// <?php echo gn_img('bann', 22); ?> IP-Sperrliste</span><span class="muted small">deine Adresse: <code><?php echo e(client_ip()); ?></code></span></div>
                <form method="POST" class="ip-add">
                    <input type="hidden" name="tab" value="security"><input type="hidden" name="action" value="ip_add">
                    <input type="text" name="ip" required placeholder="203.0.113.7 oder 203.0.113.0/24" maxlength="64" value="<?php echo e($_GET['ip'] ?? ''); ?>">
                    <select name="hours"><option value="1">1 Std.</option><option value="24">24 Std.</option><option value="168">7 Tage</option><option value="720">30 Tage</option><option value="0" selected>dauerhaft</option></select>
                    <input type="text" name="note" placeholder="Grund (optional)" maxlength="120">
                    <button class="btn btn-sm btn-danger">Sperren</button>
                </form>
                <?php foreach ($ip_rules as $r): ?>
                    <div class="kv"><span><code class="mono"><?php echo e($r['ip']); ?></code><small class="muted"> · <?php echo e($r['note'] ?: 'ohne Grund'); ?> · <?php echo e($r['by'] ?? ''); ?> <?php echo e(ago($r['added'])); ?> · <?php echo $r['until'] ? 'bis ' . e(date('d.m. H:i', strtotime($r['until']))) : 'dauerhaft'; ?></small></span>
                        <form method="POST"><input type="hidden" name="tab" value="security"><input type="hidden" name="action" value="ip_remove"><input type="hidden" name="ip" value="<?php echo e($r['ip']); ?>"><button class="btn btn-sm" title="Freigeben">✓ freigeben</button></form></div>
                <?php endforeach; ?>
                <?php if (!$ip_rules): ?><div class="muted small">Keine Sperren. Gesperrte Adressen sehen auf allen Seiten nur „Zugriff gesperrt“.</div><?php endif; ?>
            </div>
        </div>
        <div class="grid2">
            <div class="panel">
                <div class="panel-title"><span>// <?php echo gn_img('warn', 22); ?> Fehlversuche (7 Tage)</span></div>
                <?php foreach ($fail_ips as $f): $isb = ip_blocked($f['ip']); ?>
                    <div class="kv"><span><code class="mono"><?php echo e($f['ip']); ?></code> <b class="red"><?php echo (int)$f['n']; ?>×</b><small class="muted"> · <?php echo e(mb_substr((string)$f['names'], 0, 60)); ?> · <?php echo e(ago($f['last'])); ?></small></span>
                        <?php if ($isb): ?><span class="bdg bad">gesperrt</span><?php else: ?><a class="btn btn-sm btn-danger" href="admin.php?tab=security&amp;ip=<?php echo urlencode($f['ip']); ?>#ipblock">sperren</a><?php endif; ?></div>
                <?php endforeach; ?>
                <?php if (!$fail_ips): ?><div class="muted small">Keine fehlgeschlagenen Logins – sehr gut. ✓</div><?php endif; ?>
                <div class="sub-title" style="margin-top: 16px;">Login-Sperren (<?php echo AUTH_MAX_FAILS; ?> Fehler → <?php echo AUTH_LOCK_SECONDS / 60; ?> Min.)</div>
                <?php foreach ($locks as $l): $act_lock = $l['count'] >= AUTH_MAX_FAILS && $l['last'] > time() - AUTH_LOCK_SECONDS; ?>
                    <div class="kv"><span><code class="mono"><?php echo e($l['ip']); ?></code> · <?php echo (int)$l['count']; ?> Fehler<small class="muted"> · <?php echo e(date('d.m. H:i', (int)$l['last'])); ?></small> <?php echo $act_lock ? '<span class="bdg bad">gesperrt</span>' : ''; ?></span>
                        <form method="POST"><input type="hidden" name="tab" value="security"><input type="hidden" name="action" value="ip_unlock"><input type="hidden" name="ip" value="<?php echo e($l['ip']); ?>"><button class="btn btn-sm" title="Sperre aufheben" aria-label="Sperre aufheben"><?= gn_ui('offen') ?></button></form></div>
                <?php endforeach; ?>
                <?php if (!$locks): ?><div class="muted small">Keine.</div><?php endif; ?>
            </div>
            <div class="panel">
                <div class="panel-title"><span>// <?php echo gn_img('sicherheit', 22); ?> Zwei-Faktor-Status</span><span class="muted small"><?php echo count(array_filter($users, $has2)); ?>/<?php echo count($users); ?> geschützt</span></div>
                <?php foreach ($users as $u): ?>
                    <div class="kv"><span class="ucell"><?php echo avatar($u); ?><span><b><?php echo e($u['display_name'] ?: $u['username']); ?></b> <small class="muted"><?php echo e(user_rank($u)['label']); ?> · Passwort <?php echo e(ago($u['password_changed'])); ?></small></span></span>
                        <?php if ($has2($u)): ?>
                            <form method="POST" onsubmit="return confirm('Zwei-Faktor zurücksetzen?');"><input type="hidden" name="tab" value="security"><input type="hidden" name="action" value="user_2fa_reset"><input type="hidden" name="id" value="<?php echo (int)$u['id']; ?>"><span class="bdg ok">aktiv</span> <button class="btn btn-sm" title="Zurücksetzen">↺</button></form>
                        <?php else: ?><span class="bdg <?php echo $u['is_system'] ? 'warn' : ''; ?>">aus</span><?php endif; ?></div>
                <?php endforeach; ?>
            </div>
        </div>

<?php elseif ($tab === 'pages'): ?>
        <div class="panel">
            <div class="panel-title"><span>// <?php echo count($pages); ?> Seiten</span><span><a href="dashboard.php?edit=1#new" class="btn btn-sm btn-gold">＋ Neue Seite</a> <a href="dashboard.php?edit=1" class="btn btn-sm">Index sortieren</a></span></div>
            <div class="table-wrap">
                <table class="tbl">
                    <thead><tr><th>Seite</th><th>Kategorie</th><th>Art</th><th>Zugriff</th><th>Geändert</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($pages as $p): ?>
                        <tr class="<?php echo $p['hidden'] ? 'off' : ''; ?>">
                            <td><div class="ucell"><span class="pg-ic"><?php echo gn_page_icon_html($p, 20); ?></span><div><b><?php echo e($p['title']); ?></b><small><?php echo e($p['description'] ?: '–'); ?></small></div></div></td>
                            <td><?php echo (!empty($p['cat_icon']) ? gn_sym((string)$p['cat_icon']) . ' ' : '') . e($p['cat_name'] ?? 'ohne'); ?></td>
                            <td><?php echo $p['kind'] === 'file' ? '<span class="muted">Datei</span>' : e(PAGE_TEMPLATES[$p['template']][0] . ' ' . PAGE_TEMPLATES[$p['template']][1]); ?><?php echo $p['hidden'] ? ' <span class="muted small">· versteckt</span>' : ''; ?></td>
                            <td><?php echo e(PAGE_ACCESS[$p['access']]); ?><?php if ($p['access'] === 'roles'): ?><small class="muted"> · <?php echo e(implode(', ', array_map(function ($id) use ($role_names) { return $role_names[$id] ?? '?'; }, array_filter(explode(',', $p['allowed_roles']))))); ?></small><?php endif; ?></td>
                            <td><?php echo e(ago($p['updated_at'])); ?><?php echo $p['creator'] ? '<small class="muted"> · ' . e($p['creator']) . '</small>' : ''; ?></td>
                            <td class="actions"><a href="<?php echo e(page_href($p)); ?>" class="btn btn-sm" <?php echo $p['template'] === 'external' ? 'target="_blank" rel="noopener"' : ''; ?>>Öffnen</a> <a href="dashboard.php?edit=1#page-<?php echo (int)$p['id']; ?>" class="btn btn-sm btn-gold" title="Bearbeiten" aria-label="Bearbeiten"><?php echo gn_ui('bearbeiten'); ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php admin_landing_view(); ?>
        <div class="tpl-info">
            <?php foreach (PAGE_TEMPLATES as [$ic, $name, $desc]): ?><div class="panel"><b><?php echo gn_sym((string)$ic) . ' ' . e($name); ?></b><p class="muted small"><?php echo e($desc); ?></p></div><?php endforeach; ?>
        </div>

<?php elseif ($tab === 'audit'): ?>
        <form method="GET" class="audit-filter">
            <input type="hidden" name="tab" value="audit">
            <input type="search" name="q" value="<?php echo e($_GET['q'] ?? ''); ?>" placeholder="Suchen: Aktion, Benutzer, IP …">
            <select name="level"><option value="">Alle Stufen</option><?php foreach (['info' => 'Info', 'warn' => 'Warnung', 'security' => 'Sicherheit'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo ($_GET['level'] ?? '') === $k ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select>
            <select name="user"><option value="">Alle Benutzer</option><?php foreach ($audit_users as $au): ?><option value="<?php echo e($au); ?>" <?php echo ($_GET['user'] ?? '') === $au ? 'selected' : ''; ?>><?php echo e($au); ?></option><?php endforeach; ?></select>
            <input type="date" name="from" value="<?php echo e($_GET['from'] ?? ''); ?>" title="von">
            <input type="date" name="to" value="<?php echo e($_GET['to'] ?? ''); ?>" title="bis">
            <button class="btn btn-sm">Filtern</button>
            <?php if (array_filter([$_GET['q'] ?? '', $_GET['level'] ?? '', $_GET['user'] ?? '', $_GET['from'] ?? '', $_GET['to'] ?? ''])): ?><a href="admin.php?tab=audit" class="btn btn-sm">✕</a><?php endif; ?>
            <?php if (can('audit.export')): ?><a href="admin.php?<?php echo e(http_build_query(['tab' => 'audit', 'export' => 1] + array_intersect_key($_GET, array_flip(['q', 'level', 'user', 'from', 'to'])))); ?>" class="btn btn-sm">CSV</a><?php endif; ?>
        </form>
        <div class="panel">
            <div class="panel-title"><span>// <?php echo $audit_total; ?> Einträge</span><span class="muted small">Seite <?php echo $page_no; ?> von <?php echo max(1, ceil($audit_total / 50)); ?></span></div>
            <div class="table-wrap">
                <table class="tbl audit">
                    <thead><tr><th>Zeit</th><th>Benutzer</th><th>Aktion</th><th>IP</th></tr></thead>
                    <tbody>
                    <?php foreach ($audit as $a): ?>
                        <tr class="lvl-<?php echo e($a['level']); ?>" title="<?php echo e($a['agent']); ?>">
                            <td class="nowrap"><?php echo e(date('d.m.y H:i:s', strtotime($a['ts']))); ?></td>
                            <td><?php echo e($a['username'] ?: '–'); ?></td>
                            <td><span class="lvl"><?php echo ['info' => '●', 'warn' => '▲', 'security' => '◆'][$a['level']] ?? '●'; ?></span> <b><?php echo e(gn_klar((string)$a['action'])); ?></b><?php echo $a['detail'] !== '' ? '<br><small class="muted">' . e($a['detail']) . '</small>' : ''; ?></td>
                            <td class="mono"><?php echo e($a['ip']); ?><?php if ($a['level'] === 'security' && $a['ip'] && can('security.manage')): ?> <a href="admin.php?tab=security&amp;ip=<?php echo urlencode($a['ip']); ?>#ipblock" class="ip-act" title="IP sperren" aria-label="IP sperren"><?php echo gn_ui('verboten'); ?></a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$audit): ?><tr><td colspan="4" class="muted">Keine Einträge.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <?php $qs = function ($p) { return 'admin.php?' . http_build_query(['tab' => 'audit', 'q' => $_GET['q'] ?? '', 'level' => $_GET['level'] ?? '', 'user' => $_GET['user'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'page' => $p]); }; ?>
                <?php if ($page_no > 1): ?><a class="btn btn-sm" href="<?php echo e($qs($page_no - 1)); ?>">‹ Neuer</a><?php endif; ?>
                <?php if ($page_no * 50 < $audit_total): ?><a class="btn btn-sm" href="<?php echo e($qs($page_no + 1)); ?>">Älter ›</a><?php endif; ?>
            </div>
        </div>

<?php elseif ($tab === 'database'): ?>
        <div class="panel">
            <div class="panel-title"><span>// Aktive Datenbank: <?php echo db_is_mysql() ? 'MySQL / MariaDB' : 'SQLite'; ?></span><span class="muted small"><?php echo e($db_server); ?></span></div>
            <table class="tbl">
                <tr><th>Bereich</th><th>Speicherort</th><th>Tabellen</th><th>Einträge</th><th>Größe</th><th>Schema</th></tr>
                <?php foreach ($db_mods as $m => $d): ?>
                    <tr><td><b><?php echo e($d['label']); ?></b></td><td class="mono small"><?php echo e($d['where']); ?></td><td><?php echo $d['tables']; ?></td>
                        <td><?php echo number_format($d['rows'], 0, ',', '.'); ?></td><td class="mono"><?php echo bytes($d['size']); ?></td><td class="muted">v<?php echo $d['version']; ?></td></tr>
                <?php endforeach; ?>
                <tr><td><b>JSON-Daten</b> <span class="muted small">(Budget, Con, Countdowns, Link-Hubs, Archive)</span></td><td class="mono small"><?php echo db_is_mysql() ? e($dbc['prefix']) . 'documents' : 'data/json, data/archive'; ?></td><td>–</td><td><?php echo $db_docs; ?></td><td>–</td><td></td></tr>
            </table>
            <p class="muted small" style="margin-top: 10px;">Bleiben immer Dateien (mit Absicht): <b>Zwischenspeicher</b> (data/cache – entsteht neu), <b>Schlüssel</b> (data/keys – getrennt von der Datenbank, damit ein Datenbank-Leck allein keine Geheimnisse preisgibt), <b>Bilder</b> (data/uploads, uploads/).</p>
        </div>
        <?php if ($db_log): ?><div class="panel"><div class="panel-title"><span>// Ergebnis</span></div><pre class="dblog"><?php echo e(implode("\n", array_map('gn_klar', $db_log))); ?></pre></div><?php endif; ?>
        <div class="grid2">
            <form method="POST" class="panel" autocomplete="off">
                <input type="hidden" name="tab" value="database">
                <div class="panel-title"><span>// MySQL / MariaDB-Zugang</span><span class="muted small"><?php echo $db_has_mysql ? 'pdo_mysql vorhanden' : '<b class="red">pdo_mysql fehlt</b>'; ?></span></div>
                <div class="f2">
                    <div><label class="field">Server</label><input type="text" name="db_host" value="<?php echo e($dbc['host']); ?>" placeholder="localhost"></div>
                    <div><label class="field">Port</label><input type="number" name="db_port" value="<?php echo (int)$dbc['port']; ?>" min="1" max="65535"></div>
                </div>
                <div class="f2">
                    <div><label class="field">Datenbank</label><input type="text" name="db_name" value="<?php echo e($dbc['name']); ?>" required></div>
                    <div><label class="field">Tabellen-Präfix <span class="muted">(optional)</span></label><input type="text" name="db_prefix" value="<?php echo e($dbc['prefix']); ?>" placeholder="z. B. gn_" maxlength="16"></div>
                </div>
                <div class="f2">
                    <div><label class="field">Benutzer</label><input type="text" name="db_user" value="<?php echo e($dbc['user']); ?>" autocomplete="off"></div>
                    <div><label class="field">Passwort</label><input type="password" name="db_pass" value="" placeholder="<?php echo $dbc['pass'] !== '' ? '•••••• (unverändert)' : ''; ?>" autocomplete="new-password"></div>
                </div>
                <label class="field">Socket <span class="muted">(optional, statt Server/Port)</span></label><input type="text" name="db_socket" value="<?php echo e($dbc['socket']); ?>" placeholder="/run/mysqld/mysqld.sock">
                <div class="tools" style="margin-top: 12px;">
                    <button class="btn btn-sm" name="action" value="db_test">Verbindung testen</button>
                    <button class="btn btn-sm btn-gold" name="action" value="db_config">Speichern</button>
                </div>
                <p class="muted small">Gespeichert in <code>data/config.php</code> (gesperrt, nur Server lesbar). Das Passwort wird nie wieder angezeigt.</p>
            </form>
            <div class="panel">
                <div class="panel-title"><span>// Umzug</span></div>
                <?php $to = db_is_mysql() ? 'sqlite' : 'mysql'; ?>
                <form method="POST" onsubmit="return confirm('Jetzt alle Daten kopieren? Das dauert je nach Menge ein paar Sekunden.');">
                    <input type="hidden" name="tab" value="database"><input type="hidden" name="action" value="db_transfer"><input type="hidden" name="to" value="<?php echo $to; ?>">
                    <p><?php if ($to === 'mysql'): ?>Kopiert <b>alle</b> SQLite-Datenbanken und JSON-Dateien nach MySQL und schaltet danach um. Die SQLite-Dateien bleiben als Sicherung liegen.
                       <?php else: ?>Kopiert alle Daten aus MySQL zurück in SQLite-Dateien (data/db, data/json) und schaltet danach um. MySQL bleibt unverändert.<?php endif; ?></p>
                    <label class="check"><input type="checkbox" name="overwrite_ok" value="1"> Tabellen im Ziel dürfen überschrieben werden</label>
                    <button class="btn btn-gold" style="margin-top: 10px;" <?php echo ($to === 'mysql' && (!$db_has_mysql || $dbc['name'] === '')) || ($to === 'sqlite' && !$db_has_sqlite) ? 'disabled' : ''; ?>>
                        <?php echo $to === 'mysql' ? 'Nach MySQL umziehen' : 'Zurück zu SQLite'; ?></button>
                </form>
                <details style="margin-top: 14px;"><summary class="muted small">Nur umschalten (ohne Kopieren)</summary>
                    <form method="POST" onsubmit="return confirm('Ohne Kopie umschalten? Danach sind die Daten der anderen Datenbank aktiv.');" style="margin-top: 8px;">
                        <input type="hidden" name="tab" value="database"><input type="hidden" name="action" value="db_switch"><input type="hidden" name="to" value="<?php echo $to; ?>">
                        <button class="btn btn-sm btn-danger" <?php echo $to === 'mysql' && $dbc['name'] === '' ? 'disabled' : ''; ?>>⇄ Auf <?php echo $to === 'mysql' ? 'MySQL' : 'SQLite'; ?> umschalten</button>
                    </form>
                </details>
                <div class="panel-title" style="margin-top: 18px;"><span>// Werkzeuge</span></div>
                <div class="tools">
                    <form method="POST"><input type="hidden" name="tab" value="database"><input type="hidden" name="action" value="db_check"><button class="btn btn-sm">Prüfen</button></form>
                    <?php if (can('system.manage')): ?><form method="POST"><input type="hidden" name="tab" value="database"><input type="hidden" name="action" value="db_optimize"><button class="btn btn-sm">Optimieren</button></form><?php endif; ?>
                    <?php if (db_is_mysql()): ?><form method="POST"><input type="hidden" name="tab" value="database"><input type="hidden" name="action" value="db_dump"><button class="btn btn-sm">SQL-Sicherung</button></form><?php endif; ?>
                </div>
                <p class="muted small">Kommandozeile: <code>php tools/db.php status</code> · <code>to-mysql</code> · <code>to-sqlite</code> · <code>dump</code> · <code>check</code></p>
            </div>
        </div>

<?php elseif ($tab === 'system'): ?>
        <?php /* Unterseiten (inc/admin/konto_pages.php): Domains und Föderation nur für die Systemrolle wie bisher; die übrigen Seiten immer */
            $kp_vis = ['wartung', 'einstellungen'];
            if (!empty($me['role_is_system'])) { $kp_vis[] = 'domains'; $kp_vis[] = 'foederation'; }
            $ksub = kp_pick($kp_vis, (string)($_GET['k'] ?? ''));
            kp_ctx('system', $ksub);
            echo kp_submenu_html('system', KP_SYSTEM, $kp_vis, $ksub, 'System & Wartung'); ?>
        <?php if ($ksub === 'wartung'): ?>
        <div class="grid2">
            <form method="POST" class="panel" id="kc-webseite">
                <input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="settings_save">
                <div class="panel-title"><span>// Webseite</span></div>
                <label class="field">Titel der Startseite</label><input type="text" name="site_title" value="<?php echo e($settings['site_title']); ?>" maxlength="60">
                <label class="field">Untertitel</label><input type="text" name="site_tagline" value="<?php echo e($settings['site_tagline']); ?>" maxlength="120">
                <div class="maint <?php echo $settings['maintenance'] ? 'on' : ''; ?>">
                    <label class="check big"><input type="checkbox" name="maintenance" value="1" <?php echo $settings['maintenance_flag'] ? 'checked' : ''; ?>> Wartungsmodus</label>
                    <p class="muted small">Alle ohne Admin-Zugang sehen nur einen Hinweis. Anmelden bleibt möglich.<?php if ($settings['maintenance_flag'] && !$settings['maintenance']): ?> <b class="gold">Geplant – gerade nicht aktiv.</b><?php endif; ?></p>
                    <input type="text" name="maintenance_message" value="<?php echo e($settings['maintenance_message']); ?>" maxlength="300" placeholder="Hinweistext">
                    <div class="f2" style="margin-top: 8px;">
                        <div><label class="field">Ab (optional)</label><input type="datetime-local" name="maintenance_from" value="<?php echo $settings['maintenance_from'] ? e(date('Y-m-d\TH:i', strtotime($settings['maintenance_from']))) : ''; ?>"></div>
                        <div><label class="field">Bis (endet automatisch)</label><input type="datetime-local" name="maintenance_until" value="<?php echo $settings['maintenance_until'] ? e(date('Y-m-d\TH:i', strtotime($settings['maintenance_until']))) : ''; ?>"></div>
                    </div>
                    <div id="maint-plan" style="margin-top: 8px;"><label class="field">Vorankündigung für alle (Stunden vor „Ab“, 0 = aus)</label>
                        <input type="number" name="maintenance_notice_h" min="0" max="168" value="<?php echo (int)setting('maintenance_notice_h', '24'); ?>" style="max-width:120px">
                        <?php $mn = maintenance_notice(); if ($mn): ?><p class="small gold" style="margin:4px 0 0">Wird gerade angezeigt: „<?php echo e($mn['text']); ?>“</p><?php endif; ?></div>
                </div>
                <button class="btn btn-gold" style="margin-top: 12px;">Speichern</button>
            </form>
            <div class="panel" id="kc-systemstatus">
                <div class="panel-title"><span>// Systemstatus</span></div>
                <table class="sys">
                    <?php foreach ($checks as [$label, $ok, $detail]): ?>
                        <tr><td><span class="sdot <?php echo $ok ? 'ok' : 'bad'; ?>"></span><?php echo e($label); ?></td><td class="<?php echo $ok ? '' : 'red'; ?>"><?php echo e($detail); ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>
        <div class="grid2">
            <div class="panel" id="kc-speicher">
                <div class="panel-title"><span>// Speicher</span><span class="muted small"><?php echo bytes(array_sum($storage)); ?> gesamt</span></div>
                <?php $smax = max(1, max($storage ?: [1])); foreach ($storage as $name => $size): ?>
                    <div class="stor"><span><?php echo e($name); ?></span><span class="stor-bar"><i style="width: <?php echo round($size / $smax * 100); ?>%;"></i></span><span class="mono"><?php echo bytes((int)$size); ?></span></div>
                <?php endforeach; ?>
            </div>
            <div class="panel" id="kc-werkzeuge">
                <div class="panel-title"><span>// Werkzeuge</span></div>
                <div class="tools">
                    <form method="POST"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="clear_feed_cache"><button class="btn btn-sm">Feed neu laden</button></form>
                    <form method="POST" onsubmit="return confirm('Alle anderen Benutzer abmelden?');"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="logout_all"><button class="btn btn-sm btn-danger">⏻ Alle anderen abmelden</button></form>
                    <form method="POST"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="unlock_ips"><button class="btn btn-sm">Login-Sperren aufheben</button></form>
                    <form method="POST"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="db_optimize"><button class="btn btn-sm">Datenbank optimieren</button></form>
                    <form method="POST" onsubmit="return confirm('Protokolleinträge löschen?');"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="audit_prune"><select name="days" style="width: auto; padding: 4px 8px;"><option value="30">älter als 30 Tage</option><option value="90" selected>älter als 90 Tage</option><option value="365">älter als 1 Jahr</option></select><button class="btn btn-sm">Protokoll aufräumen</button></form>
                    <?php if (can('backup.download')): ?><a href="backup.php" class="btn btn-sm">Backup herunterladen</a><?php endif; ?>
                </div>
                <form method="POST" class="tools" style="margin-top: 14px;" onsubmit="return confirm('Alle im Browser gemachten Änderungen an diesem Hub verwerfen? (Eine Kopie landet im Ordner data/archive/)');">
                    <input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="reset_hub">
                    <select name="hub" style="width: auto;"><?php foreach ($hubs as $h): ?><option value="<?php echo e($h); ?>"><?php echo e($h); ?><?php echo is_file(hub_data_file($h)) ? ' (bearbeitet)' : ''; ?></option><?php endforeach; ?></select>
                    <button class="btn btn-sm btn-danger">Hub zurücksetzen</button>
                </form>
            </div>
        </div>
        <div class="grid2">
            <form method="POST" class="panel sz-xl" id="kc-aufgaben">
                <input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="tasks_save">
                <div class="panel-title"><span>// <?php echo gn_img('countdown', 22); ?> Aufgabenplaner</span><span class="muted small"><?php $lr = (int)setting('tasks_last_run', '0'); echo $lr ? 'zuletzt ' . e(date('d.m. H:i', $lr)) : 'noch nie gelaufen'; ?></span></div>
                <label class="field">Auslöser</label>
                <select name="tasks_mode">
                    <?php foreach (['pseudo' => 'Beim Seitenaufruf (ohne Einrichtung)', 'cron' => 'Echter Cron (Server ruft cron.php auf)', 'off' => 'Aus'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo tasks_mode() === $k ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?>
                </select>
                <table class="tbl tasks" style="margin-top: 12px;">
                    <tr><th></th><th>Aufgabe</th><th>Abstand</th><th>Zuletzt</th><th></th></tr>
                    <?php foreach ($task_list as $tid => $t): $c = $t['c']; ?>
                        <tr><td><input type="checkbox" name="task_on[<?php echo $tid; ?>]" value="1" <?php echo $c['on'] ? 'checked' : ''; ?> aria-label="<?php echo e($t[1]); ?> aktiv"></td>
                            <td><b><?php echo gn_sym((string)$t[0]) . ' ' . e($t[1]); ?></b><br><small class="muted"><?php echo e($t[2]); ?></small></td>
                            <td><select name="task_every[<?php echo $tid; ?>]" style="width: auto; padding: 4px 6px;"><?php foreach (TASK_INTERVALS as $mins => $l): ?><option value="<?php echo $mins; ?>" <?php echo $c['every'] === $mins ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></td>
                            <td class="small"><?php if ($c['last']): ?><span class="<?php echo $c['ok'] ? '' : 'red'; ?>"><?php echo gn_ui($c['ok'] ? 'ok' : 'fehler'); ?> <?php echo e(date('d.m. H:i', $c['last'])); ?></span><br><small class="muted"><?php echo e(mb_substr($c['result'], 0, 70)); ?></small><?php else: ?><span class="muted">–</span><?php endif; ?></td>
                            <td><button class="btn btn-sm" name="task" value="<?php echo $tid; ?>" title="Jetzt ausführen" onclick="this.form.elements.action.value='task_run'">▶</button></td></tr>
                    <?php endforeach; ?>
                </table>
                <div class="f2" style="margin-top: 10px;">
                    <div style="grid-column:1/-1"><label class="field">Status-Webhook (Störungen melden, z. B. Discord) – <a href="status.php" target="_blank">Status-Seite</a></label><input type="url" name="status_webhook" placeholder="https://discord.com/api/webhooks/…" value="<?php echo e(setting('status_webhook', '')); ?>">
                        <small class="muted">Signatur-Schlüssel: <?php echo setting('status_webhook_secret', '') !== '' ? '<code style="user-select:all">' . e(setting('status_webhook_secret', '')) . '</code>' : 'keiner'; ?> <label><input type="checkbox" name="status_webhook_secret" value="new"> neu erzeugen</label></small>
                        <label class="field" style="margin-top:6px">Störungen auch per E-Mail an</label><input type="email" name="status_email" placeholder="du@beispiel.de" value="<?php echo e(setting('status_email', '')); ?>"></div>
                    <div><label class="field">Automatische Backups behalten</label><input type="number" name="backup_keep" min="1" max="60" value="<?php echo (int)setting('backup_keep', '7'); ?>"></div>
                    <div><label class="field">Protokoll aufbewahren (Tage)</label><input type="number" name="audit_keep_days" min="30" max="3650" value="<?php echo (int)setting('audit_keep_days', '365'); ?>">
                        <small class="muted">IP-Adresse und Browser-Kennung im Protokoll werden nach 90 Tagen geleert. Das Audit-Log der Verwaltung wird nie gekürzt (Prüfsummen-Kette).</small></div>
                </div>
                <button class="btn btn-gold" style="margin-top: 12px;">Speichern</button>
                <details style="margin-top: 12px;"><summary class="muted small">Echten Cron einrichten</summary>
                    <p class="small">Kommandozeile (alle 5 Minuten): <code>*/5 * * * * php <?php echo e(APP_ROOT); ?>/cron.php</code></p>
                    <p class="small">Oder als Web-Adresse (z. B. cron-job.org):<br><code class="wrap"><?php echo e($tasks_url); ?></code></p>
                    <button class="btn btn-sm btn-danger" onclick="if (!confirm('Neuen Schlüssel erzeugen? Die alte Adresse funktioniert dann nicht mehr.')) return false; this.form.elements.action.value='tasks_newkey';">↻ Neuer Schlüssel</button>
                </details>
            </form>
            <div class="panel" id="kc-backups">
                <div class="panel-title"><span>// <?php echo gn_img('backup', 22); ?> Backups</span><span class="muted small">data/backups · <?php echo count($auto_backups); ?></span></div>
                <p class="muted small">Webseiten-Backups (Liste, Erstellen, Herunterladen, Wiederherstellen), Server-Backups und die Cloud-Kopie stehen jetzt gemeinsam im Bereich „Backup“. Wie viele Webseiten-Backups behalten werden, stellst du oben im Aufgabenplaner ein.</p>
                <a class="btn btn-sm" href="admin.php?tab=backup">Zum Bereich Backup</a>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($ksub === 'einstellungen'): ?>
        <div class="grid2">
<?php require_once __DIR__ . '/inc/modules/privacy.php'; $pvs = privacy_settings(); ?>
        <form method="POST" class="panel" id="privacy">
            <input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="privacy_save">
            <div class="panel-title"><span>// Datenschutz – Verantwortlicher</span><a class="small" href="datenschutz.php" target="_blank" rel="noopener">Seite ansehen ↗</a></div>
            <p class="muted small">Erscheint auf <a href="datenschutz.php">datenschutz.php</a> und <a href="impressum.php">impressum.php</a> (Texte bearbeiten: <a href="admin.php?tab=legal">Rechtstexte</a>). Leere Pflichtfelder (Name, Anschrift, Kontakt) zeigen dort den Hinweis „Angaben zum Verantwortlichen werden ergänzt“ – es wird nie eine Adresse aus dem Code übernommen.</p>
            <?php foreach (PRIVACY_KEYS as $pk => [$plabel, $pmax, $pmulti]): ?>
                <label class="field" for="pv-<?php echo e($pk); ?>"><?php echo e($plabel); ?></label>
                <?php if ($pmulti): ?><textarea id="pv-<?php echo e($pk); ?>" name="<?php echo e($pk); ?>" rows="3" maxlength="<?php echo (int)$pmax; ?>"><?php echo e($pvs[$pk]); ?></textarea>
                <?php else: ?><input id="pv-<?php echo e($pk); ?>" type="text" name="<?php echo e($pk); ?>" value="<?php echo e($pvs[$pk]); ?>" maxlength="<?php echo (int)$pmax; ?>"><?php endif; ?>
            <?php endforeach; ?>
            <p class="muted small"><?php echo $pvs['privacy_updated'] !== '' ? 'Zuletzt gespeichert: ' . e(date('d.m.Y', strtotime($pvs['privacy_updated']) ?: time())) : 'Noch nicht ausgefüllt.'; ?></p>
            <button class="btn btn-gold">Speichern</button>
        </form>
        <?php require_once __DIR__ . '/inc/core/support.php'; $spc = support_cfg(); ?>
        <form method="POST" class="panel" id="support">
            <input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="support_save">
            <div class="panel-title"><span>// Unterstützen &amp; Hoster</span><a class="small" href="infrastruktur.php" target="_blank" rel="noopener">Seite ansehen ↗</a></div>
            <p class="muted small">Schwebender Knopf „Tip Us“ (unten links) und Fußzeile „Gehostet bei MC-HOST24 · Affiliate-Link“ auf öffentlichen Seiten – nie in der Zentrale oder im 18+-Bereich. Nur Links, keine fremden Skripte. Leere Felder = Standardwert.</p>
            <label class="check"><input type="checkbox" name="support_tip_on" value="1" <?php echo $spc['tip'] ? 'checked' : ''; ?>> Spendenknopf und Link „Serverkosten direkt unterstützen“ zeigen</label>
            <label class="field" for="sp-kofi">Ko-fi-Name (ko-fi.com/…) – Standard <?php echo e(SUPPORT_DEFAULT_KOFI); ?></label>
            <input id="sp-kofi" type="text" name="support_kofi_name" value="<?php echo e(setting('support_kofi_name', '')); ?>" maxlength="40" placeholder="<?php echo e(SUPPORT_DEFAULT_KOFI); ?>">
            <label class="field" for="sp-don">Adresse der Serverkosten-Spende (https)</label>
            <input id="sp-don" type="url" name="support_donate_url" value="<?php echo e(setting('support_donate_url', '')); ?>" maxlength="300" placeholder="<?php echo e(SUPPORT_DEFAULT_DONATE); ?>">
            <label class="check" style="margin-top:10px"><input type="checkbox" name="support_aff_on" value="1" <?php echo $spc['aff'] ? 'checked' : ''; ?>> Hoster-Hinweis und Affiliate-Link zeigen (Fußzeile, Status, Infrastruktur)</label>
            <label class="field" for="sp-aff">Affiliate-Adresse (https)</label>
            <input id="sp-aff" type="url" name="support_aff_url" value="<?php echo e(setting('support_aff_url', '')); ?>" maxlength="300" placeholder="<?php echo e(SUPPORT_DEFAULT_AFF); ?>">
            <button class="btn btn-gold" style="margin-top:12px">Speichern</button>
        </form>
            <form method="POST" class="panel" autocomplete="off" id="kc-registrierung">
                <input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="reg_save">
                <div class="panel-title"><span>// <?php echo gn_img('showcase', 22); ?> Registrierung</span><span class="muted small"><?php echo e(ACC_REG_MODES[acc_reg_mode()]); ?></span></div>
                <?php if ($ga = acc_reg_auto_perms()): ?><p class="rl-note" role="note"><?= gn_ui('info') ?> Registrierung per E-Mail/Passwort ist automatisch an, weil Gäste Dienste nutzen dürfen: <?php echo e(implode(', ', array_map(fn($p) => ROLE_PERM_TITLES[$p] ?? (roles_access_perms()[$p][0] ?? $p), $ga))); ?>. Zum Abschalten die Dienst-Rechte der Rolle „Gast“ entfernen (Rollen → Gast → Zugang). Mail-Rechte lösen das nie aus.</p><?php endif; ?>
                <label class="field">Wer darf ein Konto erstellen?</label>
                <select name="reg_mode"><?php foreach (ACC_REG_MODES as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo acc_reg_mode_set() === $k ? 'selected' : ''; ?>><?php echo e($l); ?></option><?php endforeach; ?></select>
                <label class="field">Rolle für neue Konten (offene Registrierung &amp; Discord)</label>
                <select name="reg_role"><option value="0">– keine (Registrierung bleibt zu) –</option><?php foreach ($db->query('SELECT id, name, is_system, kind FROM roles ORDER BY name')->fetchAll() as $r): if ((int)$r['is_system'] || role_kind($r) !== 'normal') continue; ?><option value="<?php echo (int)$r['id']; ?>" <?php echo (int)setting('reg_role', '0') === (int)$r['id'] ? 'selected' : ''; ?>><?php echo e($r['name']); ?></option><?php endforeach; ?></select>
                <label class="check"><input type="checkbox" name="reg_email" value="1" <?php echo setting('reg_email', '0') === '1' ? 'checked' : ''; ?>> E-Mail-Adresse ist Pflicht</label>
                <label class="field">Regeln (Link, optional)</label><input type="url" name="reg_rules_url" value="<?php echo e(setting('reg_rules_url', '')); ?>" placeholder="https://…">
                <p class="muted small">Schutz: Honigtopf-Feld, Mindestzeit, höchstens 3 Konten pro IP und Tag, Login-Sperre bei Fehlversuchen. Neue Konten werden nie Administrator.</p>
                <div class="panel-title" style="margin-top: 16px;"><span>// <?php echo gn_img('ghostservers', 22); ?> Anmeldung mit Discord</span><?php echo acc_discord_ready() ? '<span class="dot-ok">bereit</span>' : '<span class="dot-off">aus</span>'; ?></div>
                <label class="check"><input type="checkbox" name="dlogin_on" value="1" <?php echo setting('dlogin_on', '0') === '1' ? 'checked' : ''; ?>> „Mit Discord anmelden“ anbieten</label>
                <label class="check"><input type="checkbox" name="dlogin_email" value="1" <?php echo setting('dlogin_email', '0') === '1' ? 'checked' : ''; ?>> E-Mail von Discord übernehmen (Scope „email“)</label>
                <label class="field">Client-ID <?php echo getenv('GN_DISCORD_CLIENT_ID') ? '(aus Umgebungsvariable)' : ''; ?></label><input type="text" name="dlogin_client_id" inputmode="numeric" value="<?php echo e(setting('dlogin_client_id', '')); ?>" <?php echo getenv('GN_DISCORD_CLIENT_ID') ? 'disabled' : ''; ?> placeholder="123456789012345678">
                <label class="field">Client-Secret <?php echo ['env' => '(aus Umgebungsvariable GN_DISCORD_CLIENT_SECRET)', 'admin' => '(gespeichert, verschlüsselt)', '' => ''][acc_discord_secret_source()]; ?></label>
                <input type="password" name="dlogin_secret" autocomplete="new-password" placeholder="<?php echo acc_discord_secret_source() ? '•••••• (leer = unverändert)' : 'aus dem Discord Developer Portal'; ?>" <?php echo acc_discord_secret_source() === 'env' ? 'disabled' : ''; ?>>
                <?php if (acc_discord_secret_source() === 'admin'): ?><label class="check small"><input type="checkbox" name="dlogin_secret_clear" value="1"> gespeichertes Secret löschen</label><?php endif; ?>
                <label class="field">Redirect-URL (im Developer Portal unter OAuth2 → Redirects eintragen)</label><input type="url" name="dlogin_redirect" value="<?php echo e(setting('dlogin_redirect', '')); ?>" placeholder="<?php echo e(acc_redirect_uri()); ?>">
                <p class="small" style="margin:6px 0 0">Diese Adresse wird gerade an Discord geschickt – genau so (inkl. https, ohne Schrägstrich am Ende) im Developer Portal unter <b>OAuth2 → Redirects</b> eintragen:<br><code style="user-select:all"><?php echo e(acc_redirect_uri()); ?></code></p>
                <p class="muted small">Meldet Discord „Ungültiges OAuth2 redirect_uri“, fehlt genau diese Zeile dort (oder sie weicht ab, z. B. http statt https oder mit www.).</p>
                <p class="muted small">Besser: Client-ID und Secret als Umgebungsvariablen <code>GN_DISCORD_CLIENT_ID</code> / <code>GN_DISCORD_CLIENT_SECRET</code> setzen. Ein hier eingetragenes Secret wird verschlüsselt gespeichert und nie wieder angezeigt.</p>
                <div class="panel-title" style="margin-top: 16px;"><span>// <?php echo gn_img('senden', 22); ?> Anmeldung mit Telegram</span><?php echo tgl_ready() ? '<span class="dot-ok">bereit</span>' : '<span class="dot-off">aus</span>'; ?></div>
                <p class="muted small">Eingerichtet nur auf dem Server: Bot-Token als Geheimnis <code>GN_TELEGRAM_LOGIN_TOKEN</code> (<code>ghostnode secrets</code>), optional der Bot-Name <code>GN_TELEGRAM_LOGIN_BOT</code><?php echo tgl_bot_name() !== '' ? ' (@' . e(tgl_bot_name()) . ')' : ''; ?>. Leer = „Mit Telegram anmelden“ ist unsichtbar. Beim BotFather mit <code>/setdomain</code> genau diese Domain eintragen: <code style="user-select:all"><?php echo e((string)parse_url(tgl_origin(), PHP_URL_HOST)); ?></code>. Anmelden können sich nur verknüpfte Konten – über Telegram entstehen keine neuen Konten; Zwei-Faktor gilt weiter.</p>
                <button class="btn btn-gold" style="margin-top: 10px;">Speichern</button>
            </form>
        </div>
        <?php endif; ?>
        <?php if ($ksub === 'foederation'): ?>
        <div class="grid2">
            <?php if (!empty($me['role_is_system'])): require_once __DIR__ . '/inc/modules/federation.php'; $fpeers = fed_peers(); $fon = fed_on(); ?>
            <div class="panel" id="federation">
                <div class="panel-title"><span>// <?php echo gn_img('foederation', 22); ?> Föderation</span><span class="muted small"><?php echo $fon ? 'an' : 'aus'; ?> · <?php echo count($fpeers); ?> Partner · <a href="fed.php">Übersicht</a></span></div>
                <p class="muted small">Tauscht öffentliche, gelistete Clubs (nie 18+) und Profile mit „Föderation erlaubt“ mit befreundeten GhostNode-Servern. Alles signiert (Ed25519); der Schlüssel eines Partners wird beim Eintragen angeheftet. Abgleich über die Aufgabe „Föderation“.</p>
                <form method="POST" style="display:inline"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="fed_save"><input type="hidden" name="do" value="toggle"><button class="btn btn-sm <?php echo $fon ? 'btn-danger' : 'btn-gold'; ?>"><?php echo $fon ? 'Ausschalten' : 'Einschalten'; ?></button></form>
                <?php if ($fon): ?><form method="POST" style="display:inline"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="fed_save"><input type="hidden" name="do" value="remote"><button class="btn btn-sm" title="Partner dürfen fragen, ob eine VRChat-ID hier eine gültige 18+-Freigabe hat (nur ja/nein), und dieser Server fragt Partner, wenn jemand Unbekanntes fernsteuern will.">18+ Fernsteuerung über Partner: <?php echo fed_remote_on() ? 'an' : 'aus'; ?></button></form> <?php endif; ?>
                <?php if ($fon): ?><small class="muted">Eigener Schlüssel: <code style="user-select:all"><?php echo e(fed_pubkey_b64()); ?></code></small><?php endif; ?>
                <?php foreach ($fpeers as $fp): ?>
                    <div class="stor"><span><?php echo gn_dot($fp['ok'] ? 'ok' : 'bad', $fp['ok'] ? 'erreichbar' : 'gestört') . ' <span class="small">' . ($fp['ok'] ? 'erreichbar' : 'gestört') . '</span>'; ?> <b><?php echo e($fp['name']); ?></b> <small class="muted"><?php echo e($fp['url']); ?></small></span>
                        <span class="small muted"><?php echo (int)$fp['count']; ?> Einträge<?php echo $fp['last'] ? ' · ' . e(date('d.m. H:i', (int)$fp['last'])) : ''; ?><?php echo $fp['msg'] ? ' · ' . e($fp['msg']) : ''; ?></span>
                        <span class="tools"><form method="POST"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="fed_save"><input type="hidden" name="do" value="pull"><input type="hidden" name="url" value="<?php echo e($fp['url']); ?>"><button class="btn btn-sm" title="Jetzt abgleichen">↻</button></form>
                        <form method="POST" onsubmit="return confirm('Partner entfernen?');"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="fed_save"><input type="hidden" name="do" value="remove"><input type="hidden" name="url" value="<?php echo e($fp['url']); ?>"><button class="btn btn-sm btn-danger">×</button></form></span></div>
                <?php endforeach; ?>
                <?php if ($fon): ?><form method="POST" style="display:flex;gap:6px;margin-top:10px"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="fed_save"><input type="hidden" name="do" value="add">
                    <input type="url" name="url" placeholder="https://partner.example" aria-label="Adresse des Partner-Servers" required style="flex:1"><button class="btn btn-sm btn-gold">Partner</button></form><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($me['role_is_system'])) { require_once __DIR__ . '/inc/admin/ap_card.php'; ap_admin_card(); } ?>
        </div>
        <?php endif; ?>
        <?php if ($ksub === 'domains'): ?>
        <div class="grid2">
            <?php if (!empty($me['role_is_system'])): require_once __DIR__ . '/inc/modules/domains.php'; $dc = dom_cfg(); ?>
            <form method="POST" class="panel" id="domains"><input type="hidden" name="tab" value="system"><?php echo kp_back(); ?><input type="hidden" name="action" value="domains_save">
                <div class="panel-title"><span>// <?php echo gn_img('domains', 22); ?> Domains &amp; Weiterleitungen</span><span class="muted small"><?php echo count($dc['domains']); ?> Domains · <?php echo count($dc['redirects']); ?> Kurz-Links</span></div>
                <p class="muted small">Alle Domains müssen in Plesk auf dieses Verzeichnis zeigen (Alias-Domain oder gleicher Dokumentenstamm) und ein Zertifikat haben. Neben-Domains leiten mit 301 auf die Haupt-Domain um – gleicher Pfad. Mit „ausliefern“ dahinter wird nicht umgeleitet.</p>
                <div class="f2">
                    <div><label class="field">Haupt-Domain</label><input name="dom_main" placeholder="ghostnode-labs.dev" value="<?php echo e($dc['main']); ?>">
                        <label class="small"><input type="checkbox" name="dom_https" value="1" <?php echo $dc['https'] ? 'checked' : ''; ?>> Weiterleitungen auf https://</label></div>
                    <div><label class="field">Neben-Domains (eine pro Zeile)</label><textarea name="dom_list" rows="3" placeholder="www.ghostnode-labs.dev&#10;alte-domain.de&#10;test.ghostnode-labs.dev ausliefern"><?php echo e(implode("\n", array_map(fn($d) => $d['host'] . ($d['mode'] === 'serve' ? ' ausliefern' : ''), $dc['domains']))); ?></textarea></div>
                    <div style="grid-column:1/-1"><label class="field">Kurz-Weiterleitungen: <code>/pfad ziel [301]</code> – Ziel https://… oder eine Seite wie downloads.php; Standard 302</label>
                        <textarea name="dom_redirects" rows="5" placeholder="/discord https://discord.gg/…&#10;/dl downloads.php 301&#10;/status status.php"><?php echo e(implode("\n", array_map(fn($r) => $r['from'] . ' ' . $r['to'] . ($r['code'] === 301 ? ' 301' : ''), $dc['redirects']))); ?></textarea>
                        <?php if ($dc['redirects']): ?><small class="muted">Aufrufe: <?php echo e(implode(' · ', array_map(fn($r) => $r['from'] . ' ' . (int)$r['hits'], $dc['redirects']))); ?></small><?php endif; ?></div>
                </div>
                <button class="btn btn-gold" style="margin-top: 12px;">Speichern</button>
            </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php echo kp_legacy_script('system'); ?>

<?php elseif (isset(NX_ADMIN_TABS[$tab])): ?>
        <?php admin_nexus_view($tab); ?>
<?php elseif (isset(LIC_ADMIN_TABS[$tab])): ?>
        <?php admin_lic_view(); ?>
<?php elseif (isset(PS_ADMIN_TABS[$tab])): ?>
        <?php admin_poster_view(); ?>
<?php elseif (isset(SV_ADMIN_TABS[$tab])): ?>
        <?php admin_server_view('server'); ?>
<?php elseif (isset(GSKY_ADMIN_TABS[$tab])): ?>
        <?php admin_gsky_view(); ?>
<?php elseif (isset(DST_ADMIN_TABS[$tab])): ?>
        <?php admin_server_view('dienste', (string)($_GET['d'] ?? '')); ?>
<?php elseif ($tab === 'speicher'): ?>
        <?php admin_speicher_view(); ?>
<?php elseif (isset(BK_ADMIN_TABS[$tab])): ?>
        <?php admin_bk_view(); ?>
<?php elseif (isset(SYS_ADMIN_TABS[$tab])): ?>
        <?php admin_server_view($tab); ?>
<?php elseif ($tab === 'debug'): ?>
        <?php admin_debug_view($me); ?>
<?php elseif (isset(DNS_ADMIN_TABS[$tab])): ?>
        <?php admin_dns_view(); ?>
<?php elseif ($tab === 'legal'): ?>
        <?php admin_legal_view(); ?>
<?php elseif ($tab === 'regeln'): ?>
        <?php admin_rz_view(); ?>
<?php elseif ($tab === 'ghostchat'): ?>
        <?php gc_view($me, $_GET); ?>
<?php elseif (isset(PMA_ADMIN_TABS[$tab])): ?>
        <?php admin_pma_view(); ?>
<?php elseif ($tab === 'idcheck'): ?>
        <?php admin_idc_view($me); ?>
<?php elseif ($tab === 'meld18'): ?>
        <?php admin_gwf_view($me); ?>
<?php elseif ($tab === 'pp18'): ?>
        <?php admin_pp_view($me); ?>
<?php elseif ($tab === 'tickets'): ?>
        <?php admin_tt_view($me); ?>
<?php elseif ($tab === 'vrcgruppe'): ?>
        <?php admin_vg_view($me); ?>
<?php elseif ($tab === 'vrcg_mod'): ?>
        <?php admin_vg_mod_view($me); ?>
<?php elseif (isset(VIP_ADMIN_TABS[$tab])): ?>
        <?php admin_vip_view(); ?>
<?php elseif (isset(VO_ADMIN_TABS[$tab])): ?>
        <?php admin_voice_view(); ?>
<?php elseif (isset(VM_ADMIN_TABS[$tab])): ?>
        <?php admin_voicemod_view(); ?>
<?php elseif (isset(MKT_ADMIN_TABS[$tab])): ?>
        <?php admin_market_view(); ?>
<?php elseif (isset(CR_ADMIN_TABS[$tab])): ?>
        <?php admin_creator_view(); ?>
<?php elseif (isset(CM_ADMIN_TABS[$tab])): ?>
        <?php admin_community_view($tab); ?>
<?php elseif (isset(W94B_ADMIN_TABS[$tab])): ?>
        <?php admin_w94b_view($tab); ?>
<?php elseif (isset(AM_ADMIN_TABS[$tab])): ?>
        <?php admin_am_view($tab); ?>
<?php elseif (isset(DSP_ADMIN_TABS[$tab])): ?>
        <?php admin_dsp_view(); ?>
<?php elseif (isset(ST_ADMIN_TABS[$tab])): ?>
        <?php admin_st_view(); ?>
<?php elseif (isset(AV_ADMIN_TABS[$tab])): ?>
        <?php admin_av_view(); ?>
<?php elseif (isset(GS_ADMIN_TABS[$tab])): ?>
        <?php admin_gs_view(); ?>
<?php elseif (isset(GT_ADMIN_TABS[$tab])): ?>
        <?php admin_gt_view(); ?>
<?php elseif (isset(BAHN_ADMIN_TABS[$tab])): ?>
        <?php admin_bahn_view(); ?>
<?php elseif (isset(GLIVE_ADMIN_TABS[$tab])): ?>
        <?php admin_glive_view(); ?>
<?php elseif (isset(LBL_ADMIN_TABS[$tab])): ?>
        <?php admin_lbl_view(); ?>
<?php elseif (isset(GL_ADMIN_TABS[$tab])): ?>
        <?php admin_gl_view(); ?>
    <?php elseif (isset(UPL_ADMIN_TABS[$tab])): ?>
        <?php admin_upl_view(); ?>
<?php elseif (isset(GSA_ADMIN_TABS[$tab])): ?>
        <?php admin_gsa_view(); ?>
<?php elseif (isset(MRG_ADMIN_TABS[$tab])): ?>
        <?php admin_mrg_view(); ?>
<?php elseif (isset(BANS_ADMIN_TABS[$tab])): ?>
        <?php admin_bans_view(); ?>
<?php elseif (isset(ADMDEV_ADMIN_TABS[$tab])): ?>
        <?php admin_admindev_view(); ?>
<?php elseif (isset(GB_ADMIN_TABS[$tab])): ?>
        <?php admin_gb_view(); ?>
<?php elseif (isset(MCP_ADMIN_TABS[$tab])): ?>
        <?php admin_mcp_view(); ?>
<?php elseif (isset(LOGS_ADMIN_TABS[$tab])): ?>
        <?php admin_logs_view($tab); ?>
<?php elseif (isset(EXT_ADMIN_TABS[$tab])): ?>
        <?php admin_ext_view($tab); ?>
<?php elseif (isset(W94_ADMIN_TABS[$tab])): ?>
        <?php admin_w94_view($tab); ?>
<?php elseif (isset(C93_ADMIN_TABS[$tab])): ?>
        <?php admin_c93_view(); ?>
<?php elseif (isset(MV_ADMIN_TABS[$tab])): ?>
        <?php admin_mv_view(); ?>
<?php elseif (isset(GH_ADMIN_TABS[$tab])): ?>
        <?php admin_gh_view(); ?>
<?php elseif ($tab === 'account'): ?>
        <?php /* Unterseiten (inc/admin/konto_pages.php) – Berechnungen, die früher mitten im Raster standen, jetzt vorab; Inhalt und Rechte der Karten unverändert */
            $mu = user_load((int)$me['id']);
            $tf_full = user_load((int)$me['id']) ?: $me; $tf_has = user_has_2fa($tf_full); $tf_proved = twofa_session_proved($tf_full); $tf_fresh = twofa_admin_ok($me); /* 🔐 Besitzerin 2026-12-19: keine erneute Abfrage – 2FA-Anmeldung genügt */ $tf_owner = roles_is_owner($me);
            $sl_full = user_load((int)$me['id']); $sl_cur = sec_level($sl_full); $sl_av = sec_available($sl_full); $sl_have = count(array_filter($sl_av)); $sl_need = sec_required($sl_full);
                  $sl_desc = ['' => 'Passwort + ein zweiter Faktor, falls einer eingerichtet ist (wie bisher)', '2fa' => 'Passwort + einer davon: Code, Passkey oder Sicherheitsschlüssel – du wählst beim Anmelden',
                              '3fa' => 'Passwort + zwei verschiedene Arten – du wählst beim Anmelden, welche zwei', '4fa' => 'Passwort + Code + Passkey + Sicherheitsschlüssel (alle drei)'];
            require_once __DIR__ . '/inc/modules/watchpet.php'; $my_watches = $locked_ui ? [] : wp_devices((int)$me['id']); $wp_chk = $_SESSION['wp_check'] ?? null; if (is_array($wp_chk) && (int)$wp_chk['until'] < time()) $wp_chk = null;
            $kp_mail = $locked_ui ? '' : mcow_card_html($me); /* 9.6: ✉️ Mail (Mailcow) */
            $kp_quick = $locked_ui ? [] : admin_member_links($me, true);
            $kp_vis = array_keys(KP_KONTO);   // jede Seite hat mindestens eine immer sichtbare Karte
            /* 2FA-Einrichtung/Wiederherstellungscodes (?totp=) nur auf „Anmeldung“ (die Codes stehen nur einmal in der Sitzung). Offene Pflicht (Passwort/2FA):
               Standardseite „Anmeldung“, die anderen Seiten bleiben wie früher erreichbar (z. B. „Geräte“: Abmelden ist während der Pflicht erlaubt) – gesperrt wird über $tab und die POST-Liste oben, nicht über die Unterseite. */
            $ksub = kp_pick($kp_vis, (string)($_GET['k'] ?? ''), ($totp_setup !== '' || $totp_codes) ? 'anmeldung' : '');
            kp_ctx('account', $ksub);
            echo kp_submenu_html('account', KP_KONTO, $kp_vis, $ksub, 'Mein Konto'); ?>
        <?php if ($ksub === 'profil' && $kp_quick): $quick = $kp_quick; ?>
        <nav class="gna-quick" aria-label="Schnellzugriff">
            <?php foreach ($quick as [$qic, $qlabel, $qhref, $qdesc]): ?><a class="gna-qt" href="<?php echo e($qhref); ?>"<?php echo strpos($qhref, 'https://') === 0 ? ' rel="noreferrer"' : ''; ?>><span class="gna-qi" aria-hidden="true"><?php echo gn_member_icon($qic, $qhref, 28); ?></span><span class="gna-qx"><b><?php echo e($qlabel); ?></b><small><?php echo e($qdesc); ?></small></span></a><?php endforeach; ?>
        </nav>
        <?php endif; ?>
        <div class="grid2">
            <?php if ($ksub === 'verknuepfungen'): ?>
            <?php echo $kp_mail; ?>
            <?php endif; ?>
            <?php if ($ksub === 'anmeldung'): ?>
            <form method="POST" class="panel" autocomplete="off" id="kc-profil">
                <input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="account_save">
                <div class="panel-title"><span>// Profil &amp; Passwort</span></div>
                <div class="profile"><?php echo avatar($me, 'xl'); ?><div><b><?php echo e(user_label($me)); ?></b><small>@<?php echo e($me['username']); ?></small><?php echo roles_badges_html($me['roles'] ?? [], 4, (int)$me['id']) ?: '<small style="color: ' . e(user_rank($me)['color']) . ';">' . e(user_rank($me)['label']) . '</small>'; ?><small>dabei seit <?php echo e(date('d.m.Y', strtotime($me['created_at']))); ?> · Passwort geändert <?php echo e(ago($me['password_changed'])); ?></small></div></div>
                <label class="field">Anzeigename</label><input type="text" name="display_name" value="<?php echo e($me['display_name']); ?>" maxlength="60">
                <?php if (roles_self_color_on() && ($rcc = roles_color_choices())): $myc = 0; foreach ($me['roles'] ?? [] as $x) if (role_kind($x) === 'farbe') $myc = (int)$x['id']; ?>
                    <label class="field" for="rlSelfColor">Namensfarbe (Farbrolle)</label>
                    <div class="rl-addm"><select id="rlSelfColor" name="self_color" form="rlSelfForm"><option value="0">Keine – Farbe der höchsten Rolle</option><?php foreach ($rcc as $x): ?><option value="<?php echo (int)$x['id']; ?>"<?php echo $myc === (int)$x['id'] ? ' selected' : ''; ?>><?php echo e($x['name']); ?></option><?php endforeach; ?></select><button class="btn btn-sm" form="rlSelfForm">Farbe übernehmen</button></div>
                <?php endif; ?>
                <div class="field-wrap"><label class="field">Neues Passwort <?php echo $must_pw ? '*' : '(leer = unverändert)'; ?> · mind. <?php echo $pol['min']; ?> Zeichen<?php echo $pol['classes'] ? ', ' . $pol['classes'] . ' Zeichenarten' : ''; ?></label><input type="password" name="password" id="np" minlength="<?php echo $pol['min']; ?>" autocomplete="new-password" data-meter="1" <?php echo $must_pw ? 'required autofocus' : ''; ?>><button type="button" class="eye" data-eye="np" title="Passwort anzeigen" aria-label="Passwort anzeigen"><?= gn_ui('auge') ?></button><div class="meter"><div></div></div><div class="meter-label"></div></div>
                <label class="field">Neues Passwort wiederholen</label><input type="password" name="password2" minlength="8" autocomplete="new-password">
                <label class="field">Aktuelles Passwort (nur bei Passwortwechsel)</label><input type="password" name="current" autocomplete="current-password">
                <button class="btn btn-gold" style="margin-top: 12px; width: 100%;">Speichern</button>
            </form>
            <?php if (roles_self_color_on()): ?><form method="POST" id="rlSelfForm" hidden><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="rl_selfcolor"></form><?php endif; ?>
            <?php endif; ?>
            <?php if ($ksub === 'geraete'): ?>
            <div class="panel" id="kc-aktivitaeten">
                <div class="panel-title"><span>// Meine letzten Aktivitäten</span></div>
                <div class="feed-list scroll">
                    <?php foreach ($my_log as $r): ?><div class="fl lv-<?php echo e($r['level']); ?>"><span class="fl-dot"></span><div><b><?php echo e(gn_klar((string)$r['action'])); ?></b><small><?php echo e(ago($r['ts'])); ?> · <?php echo e($r['ip']); ?></small></div></div><?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php if ($ksub === 'verknuepfungen'): ?>
            <div class="panel" id="dlink">
                <div class="panel-title"><span>// <?php echo gn_img('ghostservers', 22); ?> Discord</span><?php echo ($mu['discord_id'] ?? '') !== '' ? '<span class="dot-ok">verknüpft</span>' : '<span class="dot-off">nicht verknüpft</span>'; ?></div>
                <?php if (($mu['discord_id'] ?? '') !== ''): ?>
                    <div class="profile"><?php if ($mu['discord_avatar'] !== ''): ?><img src="<?php echo e($mu['discord_avatar']); ?>" alt="" class="dc-av" referrerpolicy="no-referrer"><?php endif; ?><div><b><?php echo e($mu['discord_name']); ?></b><small>Discord-ID <?php echo e($mu['discord_id']); ?></small></div></div>
                    <p class="muted small">Du kannst dich mit „Mit Discord anmelden“ einloggen. Zwei-Faktor gilt auch dort.</p>
                    <form method="POST" onsubmit="return confirm('Discord-Verknüpfung trennen?');"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="acc_unlink"><button class="btn btn-sm btn-danger" <?php echo (int)$mu['pw_set'] ? '' : 'disabled title="Erst ein Passwort setzen"'; ?>>Trennen</button></form>
                <?php elseif (acc_discord_ready()): ?>
                    <p class="muted">Verknüpfe dein Discord-Konto, um dich mit einem Klick anzumelden.</p>
                    <a class="btn btn-discord" href="auth-discord.php?go=link">Discord verknüpfen</a>
                <?php else: ?>
                    <p class="muted small">Die Discord-Anmeldung ist auf dieser Webseite noch nicht eingerichtet.</p>
                <?php endif; ?>
                <?php $tgl = tgl_link_of((int)$mu['id']); if ($tgl || tgl_ready()): ?>
                    <div class="panel-title" style="margin-top: 18px;" id="tglink"><span>// <?php echo gn_img('senden', 22); ?> Telegram</span><?php echo $tgl ? '<span class="dot-ok">verknüpft</span>' : '<span class="dot-off">nicht verknüpft</span>'; ?></div>
                    <?php if ($tgl): ?>
                        <div class="profile"><div><b><?php echo e($tgl['name'] !== '' ? $tgl['name'] : 'Telegram'); ?></b><small><?php echo $tgl['username'] !== '' ? '@' . e($tgl['username']) . ' · ' : ''; ?>Telegram-ID <?php echo e($tgl['tg_id']); ?></small></div></div>
                        <p class="muted small">Du kannst dich mit „Mit Telegram anmelden“ einloggen. Zwei-Faktor gilt auch dort.</p>
                        <form method="POST"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="acc_tg_unlink"><button class="btn btn-sm btn-danger" <?php echo ((int)$mu['pw_set'] || ($mu['discord_id'] ?? '') !== '') ? '' : 'disabled title="Erst ein Passwort setzen"'; ?>>Trennen</button></form>
                    <?php else: ?>
                        <p class="muted">Verknüpfe dein Telegram-Konto, um dich mit einem Klick anzumelden.</p>
                        <a class="btn btn-telegram" href="auth-telegram.php?go=link">Telegram verknüpfen</a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($ksub === 'anmeldung'): ?>
            <?php if (!(int)($mu['pw_set'] ?? 1)): ?>
            <div class="panel" id="passwort-setzen">
                <div class="panel-title"><span>// Passwort setzen</span></div>
                <p class="muted small">Dein Konto ist über Discord entstanden. Mit einem Passwort kannst du dich auch ohne Discord anmelden.</p>
                <?php $fp_ask = !twofa_external_fresh($me) && ($me['totp_secret'] !== '' || $my_keys); ?>
                <form method="POST" autocomplete="off"<?php echo $fp_ask && $my_keys ? ' data-wa-confirm data-wa-has="1"' : ''; ?>><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="acc_first_pw"><input type="hidden" name="wa_ok" value="">
                    <?php if ($fp_ask): ?><input type="password" name="confirm" autocomplete="one-time-code" placeholder="<?php echo $my_keys ? '2FA-Code (leer = mit Passkey)' : '2FA-Code'; ?>" aria-label="2FA-Code zur Bestätigung" style="margin-bottom: 8px;"><p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p><?php endif; ?>
                    <input type="password" name="password" required minlength="<?php echo $pol['min']; ?>" autocomplete="new-password" placeholder="Neues Passwort" data-meter="1"><div class="meter"><div></div></div><div class="meter-label"></div>
                    <input type="password" name="password2" required autocomplete="new-password" placeholder="Wiederholen" style="margin-top: 6px;">
                    <button class="btn btn-sm btn-gold" style="margin-top: 8px;">Passwort setzen</button></form>
            </div>
            <?php endif; ?>
            <?php endif; ?>
            <?php if ($ksub === 'profil'): ?>
            <div class="panel" id="kc-email">
            <div class="panel-title"><span>// E-Mail</span></div>
            <form method="POST" class="ip-add"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="acc_email"><input type="email" name="email" maxlength="190" value="<?php echo e($mu['email'] ?? ''); ?>" placeholder="name@beispiel.de" autocomplete="email"><input type="hidden" name="wa_ok" value=""><?php if (!roles_is_owner(user_load((int)$me['id'])) && ($my_pw || $my_keys || $me['totp_secret'] !== '')): ?><input type="password" name="confirm" autocomplete="current-password" placeholder="Passwort oder Code" aria-label="Passwort oder Code zur Bestätigung (nur bei Änderung)"><?php endif; ?><button class="btn btn-sm">Speichern</button></form>
            <p class="muted small">Nur für dich und die Admins sichtbar – nie öffentlich.</p>
            </div>
            <div class="panel" id="kc-konto">
                <div class="panel-title"><span>// Konto</span></div>
                <p class="muted small">Registriert <?php echo e(['form' => 'über das Formular', 'discord' => 'mit Discord'][$mu['registered_via'] ?? ''] ?? (($mu['invited_by'] ?? '') !== '' ? 'per Einladung' : 'durch einen Admin')); ?> · dabei seit <?php echo e(date('d.m.Y', strtotime($mu['created_at']))); ?></p>
            </div>
            <?php endif; ?>
            <?php if ($ksub === 'profil'): ?>
            <div class="panel" id="kc-rechte">
                <div class="panel-title"><span>// Meine Rechte</span></div>
                <div class="my-perms scroll">
                    <?php $lastg = ''; foreach (PERMISSIONS as $k => [$label, $grp]): if (!uperm_visible($me, $k)) continue; /* 18+-Rechte nennt die Liste nur, wer sie hat oder vergeben kann */ if ($grp !== $lastg): $lastg = $grp; ?><em><?php echo e($grp); ?></em><?php endif; ?><span class="<?php echo can($k) ? 'yes' : 'no'; ?>"><?php echo can($k) ? '✓' : '✕'; ?> <?php echo e($label); ?></span><?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php if ($ksub === 'anmeldung'): ?>
            <div class="panel" id="tfa">
                <div class="panel-title"><span>// <?php echo gn_img('sicherheit', 22); ?> Zwei-Faktor-Anmeldung</span><?php echo $me['totp_secret'] !== '' ? '<span class="dot-ok">aktiv</span>' : '<span class="dot-off">aus</span>'; ?></div>
                <?php if ($totp_setup !== ''): $uri = totp_uri($totp_setup, $me['username']); ?>
                    <ol class="steps">
                        <li>Öffne eine Authenticator-App (z. B. Aegis, 2FAS, Google Authenticator, Microsoft Authenticator, 1Password, Bitwarden).</li>
                        <li>Scanne den QR-Code oder tippe den Schlüssel ab:
                            <div class="qr-wrap"><canvas id="qrCanvas" data-qr="<?php echo e($uri); ?>" width="180" height="180"></canvas>
                                <div><code class="secret"><?php echo e(trim(chunk_split($totp_setup, 4, ' '))); ?></code><a class="btn btn-sm" href="<?php echo e($uri); ?>">In App öffnen</a></div></div></li>
                        <li>Gib den 6-stelligen Code aus der App ein:</li>
                    </ol>
                    <form method="POST" class="ip-add"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="totp_confirm"><input type="text" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123456" class="code-input" autofocus><button class="btn btn-sm btn-gold">Bestätigen &amp; einschalten</button></form>
                <?php elseif ($me['totp_secret'] === ''): ?>
                    <p class="muted">Schützt dein Konto zusätzlich: Beim Anmelden brauchst du neben dem Passwort einen wechselnden Code aus einer App auf deinem Handy. Selbst wer dein Passwort kennt, kommt so nicht hinein.</p>
                    <?php $tb_full = user_load((int)$me['id']); $tb_ask = !(twofa_session_proved($tb_full) && roles_is_owner($tb_full)) && ($my_pw || $my_keys); ?>
                    <?php if (!$my_pw && !$my_keys): ?><p class="muted small">Dein Konto hat kein Passwort: Deine Anmeldung mit Discord/Telegram darf dafür höchstens 10 Minuten alt sein, sonst bitte ab- und neu anmelden.</p><?php endif; ?>
                    <form method="POST"<?php echo $my_keys && $tb_ask ? ' data-wa-confirm data-wa-has="1"' : ''; ?>><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="totp_begin"><input type="hidden" name="wa_ok" value="">
                        <?php if ($tb_ask): ?><input type="password" name="confirm" <?php echo $my_keys ? '' : 'required '; ?>placeholder="<?php echo $my_keys ? 'Passwort oder Code (leer = mit Passkey)' : 'Passwort oder Code'; ?>" aria-label="Passwort oder Code zur Bestätigung" autocomplete="current-password" style="margin-bottom: 8px;"><?php endif; ?>
                        <button class="btn btn-gold" style="width: 100%;">Zwei-Faktor einrichten</button><p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p></form>
                <?php else: ?>
                    <p class="muted">Beim Anmelden wird nach dem Passwort ein Code aus deiner App abgefragt.</p>
                    <form method="POST" class="ip-add"<?php echo $my_keys ? ' data-wa-confirm data-wa-has="1"' : ''; ?>><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="wa_ok" value=""><input type="password" name="current" <?php echo $my_keys ? '' : 'required '; ?>placeholder="<?php echo $my_keys ? 'Passwort oder Code (leer = mit Passkey)' : 'Passwort oder Code'; ?>" aria-label="Passwort oder Code zur Bestätigung" autocomplete="current-password">
                        <button name="action" value="totp_disable" class="btn btn-sm btn-danger" onclick="return confirm('Zwei-Faktor wirklich ausschalten?');">Ausschalten</button></form>
                <?php endif; ?>
            </div>
            <?php if ($tf_has && empty($me['preview'])): ?>
            <div class="panel" id="tfa-session">
                <div class="panel-title"><span>// <?php echo gn_img('sicherheit', 22); ?> Diese Anmeldung</span><?php echo $tf_proved ? '<span class="dot-ok">mit 2FA angemeldet</span>' : '<span class="dot-off">ohne zweiten Faktor</span>'; ?></div>
                <?php if ($tf_proved): ?>
                    <p class="muted small">Diese Anmeldung hat einen zweiten Faktor bewiesen – die Zentrale fragt Passwort und 2FA nicht noch einmal ab.</p>
                <?php else: ?>
                    <p class="muted">Du bist ohne zweiten Faktor angemeldet. Bitte abmelden und mit 2FA neu anmelden – erst dann gehen Änderungen mit Rechten, dein Passwort, deine E-Mail und deine Faktoren.</p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($tf_owner && empty($me['preview'])): ?>
            <div class="panel" id="tfa-owner">
                <div class="panel-title"><span>// <?php echo gn_img('rootadmin', 22); ?> Anmeldung</span><span class="dot-ok">immer mit 2FA</span></div>
                <p class="muted small">Die Zentrale braucht immer eine Anmeldung mit zweitem Faktor – auch für dich. Die frühere „Anmeldung ohne 2FA“ gibt es nicht mehr.</p>
                <p class="muted small">Bequem und sicher: <b>„Mit Passkey anmelden“</b> (Fingerabdruck, Gesicht oder Geräte-PIN) – das ersetzt Passwort und Code in einem Schritt und zählt als zweiter Faktor.</p>
                <?php $tf_pk = twofa_is_owner_passkey($tf_full); $tf_nkeys = webauthn_count((int)$me['id']); ?>
                <div class="panel-title" style="margin-top: 18px;"><span>// <?php echo gn_img('passwort', 22); ?> Admin-Zentrale nur mit Passkey</span><?php echo $tf_pk ? '<span class="dot-ok">an</span>' : '<span class="dot-off">aus</span>'; ?></div>
                <p class="muted small">Wenn an, öffnet sich die Admin-Zentrale nur nach einer Bestätigung mit Passkey oder Sicherheitsschlüssel mit PIN/Biometrie (z. B. Windows-Hello-PIN) – Code aus der App und Passwort allein zählen nicht. Nach <?php echo twofa_pk_idle(); ?> Minuten ohne Aktivität wird die Sitzung gesperrt (nicht abgemeldet) und mit Passkey entsperrt. Auch der feste Boden fragt dann Passkey statt Code.</p>
                <p class="muted small"><?php echo $tf_nkeys >= 2 ? '✓ ' . $tf_nkeys . ' Passkeys/Schlüssel eingetragen.' : ($tf_nkeys === 1 ? 'Nur ein Passkey eingetragen – richte unbedingt einen zweiten ein (z. B. Windows Hello + Stick), sonst sperrst du dich bei Verlust aus.' : '✕ Noch kein Passkey – erst unten einrichten (am besten zwei).'); ?> Notfall nur als root: <code>ghostnode login 2fa-hebel-zuruecksetzen</code>.</p>
                <?php if ($tf_fresh && ($tf_pk || $tf_nkeys > 0)): ?>
                    <form method="POST" class="tf-step"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="tf_ownpk"><input type="hidden" name="on" value="<?php echo $tf_pk ? '0' : '1'; ?>">
                        <button class="btn btn-sm<?php echo $tf_pk ? ' btn-danger' : ''; ?>"><?php echo $tf_pk ? '„Nur Passkey“ ausschalten (Geräte-Freigabe)' : '„Nur Passkey“ einschalten'; ?></button></form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="panel" id="passkeys">
                <div class="panel-title"><span>// <?php echo gn_img('passwort', 22); ?> Passkeys &amp; Sicherheitsschlüssel</span><?php echo $my_keys ? '<span class="dot-ok">' . count($my_keys) . ' aktiv</span>' : '<span class="dot-off">keine</span>'; ?></div>
                <p class="muted">Anmelden mit Fingerabdruck, Gesicht oder Geräte-PIN – oder mit einem USB-/NFC-Stick (z. B. YubiKey). Ein Passkey zählt als zweiter Faktor; mit PIN oder Biometrie am Gerät klappt auch „Mit Passkey anmelden“ ganz ohne Passwort.</p>
                <p class="muted small">Tipp: Richte zwei ein (z. B. Handy und Stick), falls einer verloren geht.</p>
                <p class="muted small" data-wa-unsupported hidden>Dieser Browser kann keine Passkeys – zum Einrichten bitte einen aktuellen Browser nutzen.</p>
                <?php $mfull = user_load((int)$me['id']); foreach ($my_keys as $wk): $wkind = webauthn_kind($wk); $wa_block = webauthn_factor_remove_block($mfull, $wkind, (int)$wk['id']); ?>
                    <div class="wa-key">
                        <span class="wa-ic" aria-hidden="true"><?php echo $wkind === 'passkey' ? '🔑' : '🗝️'; ?></span>
                        <div class="wa-main">
                            <b><?php echo e($wk['name']); ?></b> <span class="bdg"><?php echo e(webauthn_kind_label($wk)); ?></span><?php if (!empty($wk['flagged'])): ?> <span class="bdg warn" title="Der Zähler des Schlüssels ist zurückgesprungen – möglicherweise wurde er kopiert."><?= gn_ui('warnung') ?> auffällig</span><?php endif; ?>
                            <small>hinzugefügt <?php echo e(ago($wk['created'])); ?> · <?php echo $wk['last_used'] ? 'zuletzt benutzt ' . e(ago($wk['last_used'])) : 'noch nie benutzt'; ?></small>
                            <details class="wa-more"><summary>Umbenennen oder entfernen</summary>
                                <form method="POST" class="ip-add"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="wa_rename"><input type="hidden" name="id" value="<?php echo (int)$wk['id']; ?>">
                                    <input type="text" name="name" maxlength="60" required value="<?php echo e($wk['name']); ?>" aria-label="Neuer Name"><button class="btn btn-sm">Umbenennen</button></form>
                                <?php if ($wkind === 'passkey' && !empty($wk['cls_amb'])): ?>
                                <form method="POST" class="ip-add"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="wa_cls"><input type="hidden" name="id" value="<?php echo (int)$wk['id']; ?>"><input type="hidden" name="cls" value="key">
                                    <span class="muted small">Art unklar – ist das ein Stick (YubiKey o. ä.)?</span><button class="btn btn-sm">Als Sicherheitsschlüssel eintragen</button></form>
                                <?php endif; ?>
                                <?php if ($wa_block): ?><p class="muted small"><?php echo e($wa_block); ?></p><?php else: ?>
                                <form method="POST" class="ip-add" data-wa-confirm data-wa-has="1"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="wa_delete"><input type="hidden" name="id" value="<?php echo (int)$wk['id']; ?>"><input type="hidden" name="wa_ok" value="">
                                    <input type="password" name="confirm" autocomplete="current-password" placeholder="Passwort oder 2FA-Code (leer = mit Passkey)" aria-label="Bestätigung: Passwort oder 2FA-Code, leer lassen für Passkey"><button class="btn btn-sm btn-danger">Entfernen</button></form>
                                <?php endif; ?>
                                <p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p>
                            </details>
                        </div>
                    </div>
                <?php endforeach; ?>
                <form method="POST" class="wa-add" data-wa-add data-wa-has="<?php echo $my_keys ? '1' : '0'; ?>">
                    <label class="field" for="waName">Name (z. B. „YubiKey blau“, „Handy“)</label>
                    <input type="text" id="waName" name="wa_name" maxlength="60" autocomplete="off" placeholder="Mein Passkey">
                    <?php if ($my_pw || $me['totp_secret'] !== '' || $my_keys): ?>
                        <label class="field" for="waConf">Passwort oder 2FA-Code zur Bestätigung<?php echo $my_keys ? ' (leer = mit vorhandenem Passkey bestätigen)' : ''; ?></label>
                        <input type="password" id="waConf" name="wa_confirm" autocomplete="current-password" <?php echo $my_keys ? '' : 'required'; ?>>
                    <?php endif; ?>
                    <button type="button" class="btn btn-gold wa-btn" data-wa-register data-wa-need hidden>＋ Passkey oder Sicherheitsschlüssel hinzufügen</button>
                    <p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p>
                </form>
            </div>
            <?php if ($totp_codes || (empty($me['preview']) && ($me['totp_secret'] !== '' || $my_keys))): ?>
            <div class="panel" id="notfallcodes">
                <div class="panel-title"><span>// Notfall-Codes (Wiederherstellungscodes)</span><?php echo $recovery_left > 2 ? '<span class="dot-ok">' . $recovery_left . ' übrig</span>' : '<span class="dot-off">' . ($recovery_left ? $recovery_left . ' übrig' : 'keine') . '</span>'; ?></div>
                <?php if ($totp_codes): ?>
                    <div class="flash ok" style="margin: 0 0 10px;">Speichere diese <b>Wiederherstellungscodes</b> jetzt an einem sicheren Ort – jeder funktioniert genau einmal, falls du dein Handy oder deinen Schlüssel verlierst. Sie werden nie wieder angezeigt.</div>
                    <div class="codes" id="recCodes" data-no-i18n><?php foreach ($totp_codes as $c): ?><code><?php echo e($c); ?></code><?php endforeach; ?></div>
                    <div class="rec-act"><button type="button" class="btn btn-sm" data-copy-text="<?php echo e(implode("\n", $totp_codes)); ?>">Codes kopieren</button>
                        <a class="btn btn-sm" download="ghostnode-wiederherstellungscodes.txt" href="data:text/plain;charset=utf-8,<?php echo rawurlencode(implode("\r\n", $totp_codes) . "\r\n"); ?>">Herunterladen</a></div>
                    <form method="POST"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="recovery_ack">
                        <label class="check rec-check"><input type="checkbox" required> Ich habe die Codes gesichert</label>
                        <button class="btn btn-sm btn-gold">Fertig</button></form>
                <?php else: ?>
                    <p class="muted">Wenn Handy oder Schlüssel weg sind: Passwort plus einer dieser Codes meldet dich an. Jeder Code gilt nur einmal.</p>
                    <?php if (twofa_level(user_load((int)$me['id'])) === 'passkey'): ?><p class="muted small">Auf deiner Stufe „Nur Passkey“ öffnet ein Notfall-Code nicht die Zentrale und erlaubt keine Änderung an deinen Faktoren. Passkey verloren? Dann kann ein Admin die Zwei-Faktor-Anmeldung zurücksetzen.<?php if (roles_is_owner($me)): ?> Als Besitzerin auf dem Server: <code>ghostnode login 2fa-hebel-zuruecksetzen</code>, danach neu anmelden und einen Passkey einrichten.<?php endif; ?></p><?php endif; ?>
                    <?php if ($recovery_left && recovery_unsaved((int)$me['id'])): ?><form method="POST" class="flash warn"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="recovery_ack"><span>Diese Codes wurden noch nicht als gesichert bestätigt. Hast du sie nicht, erzeuge neue.</span>
                        <label class="check rec-check"><input type="checkbox" required> Ich habe die Codes gesichert</label><button class="btn btn-sm">Bestätigen</button></form><?php endif; ?>
                    <?php if (!$recovery_left): ?><p class="flash warn">Für dein Konto gibt es noch keine Notfall-Codes. Ohne sie kommst du bei Verlust deines zweiten Faktors nicht mehr hinein.</p>
                    <?php elseif ($recovery_left <= 2): ?><p class="flash warn" role="status">Nur noch <?php echo $recovery_left; ?> von 8 Codes übrig – bitte neue erzeugen.</p>
                    <?php else: ?><p class="muted">Noch <b><?php echo $recovery_left; ?></b> von 8 Wiederherstellungscodes übrig.</p><?php endif; ?>
                    <?php if ($recovery_left): ?><p class="muted small">Neue Codes machen alle alten ungültig.</p><?php endif; ?>
                    <form method="POST" class="ip-add"<?php echo $my_keys ? ' data-wa-confirm data-wa-has="1"' : ''; ?>><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="wa_ok" value=""><input type="password" name="current" <?php echo $my_keys ? '' : 'required '; ?>placeholder="<?php echo $my_keys ? 'Passwort oder Code (leer = mit Passkey)' : 'Passwort oder Code'; ?>" aria-label="Passwort oder Code zur Bestätigung" autocomplete="current-password">
                        <button name="action" value="totp_recovery" class="btn btn-sm"><?php echo $recovery_left ? 'Neue Codes' : 'Notfall-Codes erstellen'; ?></button>
                        <p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p></form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php $ks_ev = empty($me['preview']) ? ks_events((int)$me['id']) : []; $ks_new = empty($me['preview']) ? ks_unripe_list(user_load((int)$me['id'])) : []; if ($ks_ev || $ks_new): ?>
            <div class="panel" id="aenderungen">
                <div class="panel-title"><span>// Letzte Änderungen</span></div>
                <?php if ($ks_new): ?><ul class="muted small ks-list"><?php foreach ($ks_new as $x): ?><li><b data-no-i18n><?php echo e($x['label']); ?></b> <span>zählt ab</span> <b data-no-i18n><?php echo e(date('d.m. H:i', $x['at'])); ?></b> <span>als Bestätigung</span></li><?php endforeach; ?></ul>
                <p class="muted small">Neue Faktoren gelten sofort zum Anmelden. Zum Entfernen anderer Faktoren oder zum Ändern von E-Mail und Passwort zählen sie erst nach 24 Stunden.</p><?php endif; ?>
                <?php if ($ks_ev): ?><ul class="small ks-list"><?php foreach ($ks_ev as $x): ?><li><b><?php echo e(ks_kinds_text((string)$x['kind'])); ?></b><br><span class="muted" data-no-i18n><?php echo e(date('d.m.Y H:i', (int)$x['created']) . ' · ' . $x['device']); ?></span></li><?php endforeach; ?></ul>
                <p class="muted small">Warst du das nicht? In der Meldung per E-Mail steht ein Link, der den vorherigen Stand wiederherstellt (72 Stunden gültig). Ohne E-Mail hilft ein Admin.</p><?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="panel" id="seclevel">
                <div class="panel-title"><span>// <?php echo gn_img('moderation', 22); ?> Sicherheitsstufe</span><span class="bdg ok"><?php echo e(SEC_LEVELS[$sl_cur][0]); ?></span></div>
                <p class="muted">Lege fest, wie viele Faktoren deine Anmeldung braucht. Welche du benutzt, entscheidest du bei jeder Anmeldung selbst. „Mit Passkey anmelden“ ersetzt das Passwort und zählt als Passkey – fehlende Faktoren werden danach abgefragt.</p>
                <ul class="wa-have" aria-label="Eingerichtete Faktoren"><?php foreach (SEC_FACTORS as $fk => $fl): ?><li class="<?php echo $sl_av[$fk] ? 'on' : ''; ?>"><?php echo $sl_av[$fk] ? '✓' : '✕'; ?> <?php echo e($fl); ?></li><?php endforeach; ?></ul>
                <form method="POST" class="wa-level" autocomplete="off"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="sec_level"><input type="hidden" name="wa_ok" value="">
                    <fieldset><legend class="field">Stufe wählen</legend>
                    <?php foreach (SEC_LEVELS as $lk => [$ln, $lnum]): $l_ok = $sl_have >= $lnum; ?>
                        <label class="wa-lv<?php echo $lk === $sl_cur ? ' cur' : ''; ?><?php echo $l_ok ? '' : ' off'; ?>"><input type="radio" name="level" value="<?php echo e($lk); ?>" <?php echo $lk === $sl_cur ? 'checked' : ''; ?> <?php echo $l_ok ? '' : 'disabled'; ?>>
                            <span><b><?php echo e($ln); ?></b><small><?php echo e($sl_desc[$lk]); ?><?php echo $l_ok ? '' : ' · noch nicht möglich: ' . $lnum . ' Arten nötig, ' . $sl_have . ' eingerichtet'; ?></small></span></label>
                    <?php endforeach; ?>
                    </fieldset>
                    <p class="muted small">Zum Ändern (auch zum Senken) bestätigst du mit Passwort<?php echo $sl_need ? ' und ' . ($sl_need === 1 ? 'einem Faktor' : $sl_need . ' verschiedenen Faktoren') . ' deiner aktuellen Stufe' : ''; ?>.</p>
                    <?php if ($my_pw): ?><input type="password" name="current" autocomplete="current-password" placeholder="Passwort" aria-label="Passwort zur Bestätigung" required><?php endif; ?>
                    <?php if ($sl_need && $sl_av['totp']): ?><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="2FA-Code" aria-label="2FA-Code aus der App" class="code-input"><?php endif; ?>
                    <?php if ($sl_need): foreach (['passkey' => 'Passkey bestätigen', 'key' => 'Sicherheitsschlüssel bestätigen'] as $c => $l): if ($sl_av[$c]): ?><button type="button" class="btn btn-sm" data-wa-need data-wa-prove="<?php echo $c; ?>" hidden><?php echo $l; ?></button> <?php endif; endforeach; endif; ?>
                    <button class="btn btn-gold wa-btn">Stufe speichern</button>
                    <p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p>
                </form>
            </div>
            <?php endif; ?>
            <?php if ($ksub === 'verknuepfungen'): ?>
            <?php if (!$locked_ui): ?>
            <div class="panel" id="uhr">
                <div class="panel-title"><span>// <?php echo gn_img('uhr', 22); ?> Uhr verbinden</span><?php echo $my_watches ? '<span class="dot-ok">' . count($my_watches) . ' verbunden</span>' : ''; ?></div>
                <p class="muted small">Für <b>Fluffogotchi</b> auf der Nexus-Watch-App (Wear OS): Auf der Uhr „Mit GhostID verbinden“ wählen und den 8-stelligen Code hier eingeben. Die Uhr bekommt einen eigenen Zugang nur für dein Haustier – nie für dein Konto oder andere Bereiche. Trennen geht jederzeit (unten bei „Meine Geräte“).</p>
                <?php if ($wp_chk): ?>
                    <p>Gerät: <b data-no-i18n><?php echo e($wp_chk['name']); ?></b> · Code <code data-no-i18n><?php echo e(wp_code_show($wp_chk['code'])); ?></code></p>
                    <p class="small"><span>Angefordert</span> <b data-no-i18n><?php echo e(date('d.m.Y H:i', (int)($wp_chk['created'] ?? 0))); ?></b> · <span>Herkunft (grob)</span> <code data-no-i18n><?php echo e((string)($wp_chk['from'] ?? '')); ?></code></p>
                    <p class="wp-warn"><b><?= gn_ui('warnung') ?> Gib nur Codes ein, die deine eigene Uhr gerade anzeigt.</b></p>
                    <form method="POST" class="ip-add"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="watch_confirm"><button class="btn btn-sm btn-gold">Diese Uhr verbinden</button></form>
                    <form method="POST" class="ip-add"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="watch_cancel"><button class="btn btn-sm">Abbrechen</button></form>
                <?php else: ?>
                    <p class="small"><b><?= gn_ui('warnung') ?> Gib nur Codes ein, die deine eigene Uhr gerade anzeigt.</b></p>
                    <form method="POST" class="ip-add" autocomplete="off"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="watch_check"><input type="text" id="wpCode" name="code" aria-label="Code von der Uhr" required maxlength="12" placeholder="ABCD-EFGH" autocapitalize="characters" spellcheck="false" class="code-input" data-no-i18n><button class="btn btn-sm btn-gold">Code prüfen</button></form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
            <?php if ($ksub === 'geraete'): ?>
            <div class="panel" id="kc-geraete">
                <div class="panel-title"><span>// <?php echo gn_img('sitzungen', 22); ?> Meine Geräte (<?php echo count($my_sessions) + count($my_watches); ?>)</span></div>
                <div class="sess-list scroll">
                <?php foreach ($my_sessions as $se): [$dic, $dlb] = device_label($se['agent']); $this_one = $se['id'] === current_session_id(); ?>
                    <div class="sess <?php echo $this_one ? 'this' : ''; ?>"><span class="sess-ic"><?php echo gn_sym($dic); ?></span><div><b><?php echo e($dlb); ?></b><?php echo $this_one ? ' <span class="bdg ok">dieses Gerät</span>' : ''; ?><small><?php echo e($se['ip']); ?> · angemeldet <?php echo e(ago($se['created'])); ?> · aktiv <?php echo e(ago($se['last_seen'])); ?></small></div>
                        <?php if (!$this_one): ?><form method="POST"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="session_revoke"><input type="hidden" name="sid" value="<?php echo e($se['id']); ?>"><button class="btn btn-sm" title="Abmelden">⏻</button></form><?php endif; ?></div>
                <?php endforeach; ?>
                </div>
                <?php foreach ($my_watches as $wd): ?>
                    <div class="sess"><span class="sess-ic"><?= gn_ui('uhr') ?></span><div><b data-no-i18n><?php echo e($wd['name']); ?></b> <span class="bdg">Uhr · Fluffogotchi</span><small>verbunden <?php echo e(date('d.m.Y', $wd['created'])); ?> · zuletzt <?php echo e(date('d.m.Y H:i', $wd['last_used'])); ?> · gültig bis <?php echo e(date('d.m.Y', $wd['expires'])); ?></small></div>
                        <form method="POST" onsubmit="return confirm('Diese Uhr trennen?');"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="watch_revoke"><input type="hidden" name="id" value="<?php echo (int)$wd['id']; ?>"><button class="btn btn-sm" title="Trennen" aria-label="Uhr trennen">Trennen</button></form></div>
                <?php endforeach; ?>
                <form method="POST" style="margin-top: 14px;" onsubmit="return confirm('Alle anderen Geräte/Browser abmelden?');"><input type="hidden" name="tab" value="account"><?php echo kp_back(); ?><input type="hidden" name="action" value="account_logout_everywhere"><button class="btn btn-sm btn-danger" style="width: 100%;">Alle anderen Geräte abmelden</button></form>
            </div>
            <?php endif; ?>
        </div>
        <?php echo kp_legacy_script('account'); ?>
<?php endif; ?>
    </main>

    <aside class="gna-info" id="adInfo" aria-label="Schnellinfo">
        <?php if ($info !== null): admin_info_view($info, $settings); else: ?>
            <div class="ai-head"><b>Schnellinfo</b><button type="button" class="gna-ibtn" data-gna-act="info-close" aria-label="Schnellinfo schließen" title="Schließen">✕</button></div>
            <div class="ai-body"><p class="ai-empty">Erst <a href="admin.php?tab=account">Mein Konto</a> absichern – dann erscheinen hier Status, Offenes und Aktivität.</p></div>
        <?php endif; ?>
    </aside>
    <div class="gna-scrim" data-gna-act="close" hidden></div>
</div>

<!-- Befehlspalette -->
<div class="palette" id="palette" hidden>
    <div class="palette-box">
        <input type="text" id="paletteInput" placeholder="Wohin? Seite, Bereich oder Aktion …" autocomplete="off">
        <div class="palette-list" id="paletteList"></div>
        <div class="palette-foot"><kbd>↑</kbd><kbd>↓</kbd> wählen · <kbd>Enter</kbd> öffnen · <kbd>Esc</kbd> schließen</div>
    </div>
</div>
<script>window.PALETTE = <?php echo json_encode($palette, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
<?php endif; ?>

<script src="assets/js/qr.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/qr.js'); ?>"></script>
<script src="assets/js/admin.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/admin.js'); ?>"></script>
<script src="assets/js/roles.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/roles.js'); ?>"></script>
<script src="assets/js/webauthn.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/webauthn.js'); ?>"></script>
<script src="assets/js/gender.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/gender.js'); ?>"></script>
</body>
</html>
