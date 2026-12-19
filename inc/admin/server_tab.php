<?php
/**
 * Admin-Zentrale – Bereich „🖥 Server“ (Recht system.manage): Server-Dashboard für den GhostNode-Root-Server.
 * Liest den Status, den der Root-Agent (ghostnode-root.sh → /usr/local/sbin/ghostnode-agent) jede Minute schreibt,
 * und legt Aufträge ab, die der Agent als root ausführt – nur fest erlaubte (Dienst neu starten, Backup, Update, Prüfung,
 * Zertifikate, Wächter). Die Webseite selbst bekommt keine Root-Rechte. Auf Plesk/Webhosting ohne Agent: Hinweis.
 */

const SV_ADMIN_TABS = ['server' => ['🖥', 'Server', 'system.manage']];
if (!defined('SV_DIR')) define('SV_DIR', '/var/lib/ghostnode');   // Tests lenken auf einen Wegwerf-Ordner um
const SV_SERVICES = ['nginx', 'apache2', 'php-fpm', 'mariadb', 'ghostnode-live', 'ghostnode-bot', 'ghostnode-hr', 'coturn', 'mumble-server', 'vsftpd', 'cron', 'fail2ban', 'pelican-queue', 'pelican-wings', 'ghostnode-mastodon', 'postfix', 'rspamd'];
const SV_ACTIONS = ['backup' => '💾 Backup jetzt', 'update' => '⬆ Alles aktualisieren (GitHub)', 'update_dienste' => '⬆ Nur Dienste (ohne Systempakete)', 'check' => '🩺 Prüfung', 'certs' => '🔒 Zertifikate erneuern', 'watchdog' => '🐕 Wächter jetzt',
    'apt_upgrade' => '🧩 System-Updates einspielen', 'reboot' => '🔁 Server neu starten'];
/** ⬆️ „ghostnode update <dienst>“: nur diese festen Namen (Erlaubt-Liste; Agent: UPD_DIENSTE, Root-Script: UPD_DIENSTE im Block gn-update – ein Test vergleicht alle drei) */
const SV_UPD_DIENSTE = ['webseite', 'bot', 'lavalink', 'nexus-live', 'hyperate', 'mumble', 'pma', 'mastodon', 'pixelfed', 'darkroom', 'matrix', 'nextcloud', 'cryptpad', 'mailcow', 'pelican', 'wings', 'nitter', 'socialapi', 'mcp', 'instagram', 'fdroid', 'sylvan', 'dns', 'zweitdomain', 'webmail', 'postfach', 'freigabe', 'upload', 'videocheck', 'gamehub'];
/** Aufträge mit Argument (geprüft hier und noch einmal im Agent) */
const SV_ARG_ACTIONS = ['update_dienst', 'ssh_key_add', 'ssh_key_del', 'ssh_password', 'f2b_unban', 'logs', 'mail_server', 'pel_local_login', 'mstdn_local_login'];
/** 9.8: Firewall-Aufträge (Argumente: sv_fw_arg_ok in fw_card.php – gleiche Form prüfen der Agent und das Root-Script) */
const SV_FW_ACTIONS = ['fw_open', 'fw_close', 'fw_pelican'];
if (!defined('SV_SUPERUSERS_FILE')) define('SV_SUPERUSERS_FILE', '/etc/ghostnode/superusers');
require_once __DIR__ . '/../core/roles.php';   // sv_superusers / roles_is_superuser
const SV_LABELS = ['nginx' => 'nginx (Reverse Proxy)', 'apache2' => 'Apache (Webseite)', 'php-fpm' => 'PHP-FPM', 'mariadb' => 'MariaDB (Datenbank)',
    'ghostnode-live' => 'Live-Dienst (Echtzeit)', 'ghostnode-bot' => 'Discord-Bot', 'ghostnode-hr' => 'HypeRate-Weiterleitung', 'coturn' => 'TURN (Anrufe)', 'mumble-server' => 'Mumble (Voice)',
    'vsftpd' => 'Poster-FTPS', 'cron' => 'Cron', 'fail2ban' => 'fail2ban', 'pelican-queue' => 'Gameserver-Panel (Queue)', 'pelican-wings' => 'Gameserver-Wings', 'ghostnode-mastodon' => 'Mastodon (Docker)', 'ghostnode-docs' => 'GhostPad (CryptPad)', 'ghostnode-nextcloud' => 'Nextcloud (Docker)', 'postfix' => 'Postfix (Mail)', 'rspamd' => 'rspamd (Spamfilter)'];
require_once __DIR__ . '/pelican_card.php';
require_once __DIR__ . '/mastodon_card.php';
require_once __DIR__ . '/docs_card.php';   // 📝 GhostPad (CryptPad) – nur Anzeige, prüft system.manage selbst
require_once __DIR__ . '/pixelfed_card.php';   // 📸 Pixelfed – Anzeige + Aufträge pixelfed_update/pixelfed_backup (prüft system.manage selbst)
require_once __DIR__ . '/matrix_card.php';   // 💬 GhostChat – Anzeige + Aufträge matrix_update/matrix_backup (prüft system.manage selbst)
require_once __DIR__ . '/matrix_bruecken_card.php';   // 🔗 GhostChat-Brücken Discord/Telegram (Auftrag matrix_bruecke; nur RootAdmins/Besitzerin + Step-up)
require_once __DIR__ . '/darkroom_card.php';   // 🔞 Darkroom – Sperre hart/weich (nur die Besitzerin, Passwort + 2FA; weich zusätzlich Geräte-Freigabe)
require_once __DIR__ . '/nextcloud_card.php';   // ☁️ Nextcloud – nur Anzeige, prüft system.manage selbst
require_once __DIR__ . '/nextcloud_tools.php';   // ☁️ Nextcloud → Werkzeuge: feste occ-Aufgaben (Auftrag nc_tool, Agent-Block gn-nctool-agent)
require_once __DIR__ . '/dienste_tab.php';   // 🧩 Dienste: Mastodon/Pixelfed/Darkroom verwalten (Auftrag dienst, Agent-Block gn-dienste-agent; nur RootAdmins + Besitzerin)
require_once __DIR__ . '/cloud_card.php';
require_once __DIR__ . '/speicher_card.php';   // 🗄 Zusatzspeicher (Aufträge speicher_test/speicher_bereich, Anzeige im Bereich 💾 Backup & Speicher)
require_once __DIR__ . '/versionen_card.php';   // 🔄 Updates (ghostnode versionen, Block „gn-versionen“)
require_once __DIR__ . '/fdroid_card.php';
require_once __DIR__ . '/mail_card.php';
require_once __DIR__ . '/fw_card.php';
require_once __DIR__ . '/pellimits_card.php';   // 9.6: Panel-Grenzen je Rolle (Pelican, Plugin „User Creatable Servers“)
require_once __DIR__ . '/superuser_card.php';   // 👑 RootAdmin ernennen/entfernen (Agent-Aufträge superuser_add/superuser_del)
require_once __DIR__ . '/ghostvpn_card.php';   // 🛡 GhostVPN: Wand, Geräte, Notfall-Login (3FA) – Logik inc/modules/ghostvpn.php
require_once __DIR__ . '/dns_tab.php';   // 🌐 DNS: eigene Nameserver (Aufträge dns_*, Bereich „DNS“)
require_once __DIR__ . '/../modules/freigabe.php';   // 🔐 Freigabe-Anfragen (Admin-App bestätigt, Root-Agent prüft die Signatur)
require_once __DIR__ . '/update_card.php';
require_once __DIR__ . '/../modules/regeln.php';   // 📜 Regel-Zentrale: Auftrag „regeln“ (nur Zielname, nie Regeltext; Agent-Block gn-regeln-agent)   // ⬆️ Update-Freigabe per Passkey der Besitzerin (Root-Agent prüft die WebAuthn-Bestätigung selbst)

/** Status des Agents oder null (kein Root-Server / Agent läuft nicht) */
function sv_status(): ?array {
    $f = SV_DIR . '/status.json';
    if (!@is_readable($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : null;
}
/** letzte Aufträge (neueste zuerst) */
function sv_results(int $n = 12): array {
    $out = [];
    foreach ((array)@glob(SV_DIR . '/results/*.json') as $f) { $j = json_decode((string)@file_get_contents($f), true); if (is_array($j)) $out[] = $j; }
    usort($out, fn($a, $b) => ($b['started'] ?? 0) <=> ($a['started'] ?? 0));
    return array_slice($out, 0, $n);
}
/** wartende Aufträge (noch nicht vom Agent abgeholt) */
function sv_pending(): array {
    $out = [];
    foreach ((array)@glob(SV_DIR . '/requests/*.json') as $f) { $j = json_decode((string)@file_get_contents($f), true); if (is_array($j)) $out[] = $j; }
    return $out;
}
function sv_arg_ok(string $action, string $arg): bool {
    if (in_array($action, SV_DNS_ACTIONS, true)) return sv_dns_arg_ok($action, $arg);   // 🌐 DNS (dns_tab.php)
    switch ($action) {
        case 'ssh_key_add': return (bool)preg_match('#^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) [A-Za-z0-9+/=]{40,1000}( [\x20-\x7e]{0,100})?$#', $arg);
        case 'ssh_key_del': return (bool)preg_match('#^SHA256:[A-Za-z0-9+/]{43}$#', $arg);
        case 'ssh_password': return in_array($arg, ['on', 'off'], true);
        case 'f2b_unban': return (bool)filter_var($arg, FILTER_VALIDATE_IP);
        case 'logs': return in_array($arg, SV_SERVICES, true);
        case 'update_dienst': return in_array($arg, SV_UPD_DIENSTE, true);   // ⬆️ ein Dienst aus der Erlaubt-Liste, nie freie Eingabe
        case 'pel_local_login': case 'mstdn_local_login': return in_array($arg, ['an', 'aus'], true);   // eigene Anmeldung ein-/ausblenden (SSO)
        case 'mail_server': return in_array($arg, ['an', 'aus'], true);   // 9.7: öffentlicher Mailserver (ghostnode mail an|aus)
        case 'fw_open': case 'fw_close': case 'fw_pelican': return sv_fw_arg_ok($action, $arg);   // 9.8: Firewall
        case 'cloud_test': case 'cloud_upload': case 'cloud_toggle': case 'cloud_list': case 'cloud_edit': case 'cloud_remove': case 'cloud_add': case 'cloud_wipe':
            return sv_cloud_arg_ok($action, $arg, sv_cloud_names(sv_status()['cloud'] ?? null));   // 💾 Backup: nur gemeldete Ziele (neu: nur freie Namen)
        case 'speicher_test': case 'speicher_bereich': return sv_speicher_arg_ok($action, $arg);   // 🗄 Zusatzspeicher (speicher_card.php)
        case 'backup_plan': return sv_backup_plan_ok($arg);   // 💾 „tage=N zeit=HH:MM“
        case 'superuser_add': case 'superuser_del': return sv_su_name_ok($arg);   // 👑 Benutzername (Agent + Root-Script prüfen gleich)
        case 'matrix_bruecke': return mxb_arg_ok($arg);   // 🔗 GhostChat-Brücken (matrix_bruecken_card.php)
        case 'dienst': return dst_arg_ok($arg);   // 🧩 Dienste: nur feste Befehle + geprüfte Werte (dienste_tab.php)
        case 'regeln': return rz_arg_ok($arg);   // 📜 Regeln verteilen: nur feste Zielnamen (regeln.php RZ_AGENT_ARGS)
        case 'nc_tool': return nct_arg_ok($arg);   // ☁️ Nextcloud-Werkzeuge: nur feste Namen + geprüfte Werte (nextcloud_tools.php)
    }
    return $arg === '';
}
// ---------- 9.4: erneute Anmeldung + Server-Code für alles, was den Server verändert ----------
const SV_STEPUP_TTL = 300;   // Passwort + 2FA gelten 5 Minuten
const SV_PLAIN = ['backup', 'check', 'watchdog', 'logs', 'backup_verify'];   // nur diese gehen ohne erneute Bestätigung (lesen/sichern/prüfen)
/** 💾 Backup-Bereich: Plan (Aufbewahrung/Uhrzeit) und Prüfung des neuesten Archivs (Agent prüft gleich) */
const SV_BK_ACTIONS = ['backup_plan', 'backup_verify'];
/** Aufträge mit Zugangsdaten bzw. Löschen von Zugängen: immer Passwort + 2FA (auch wenn die Zusatz-Bestätigung sonst aus ist) */
const SV_ALWAYS_STEPUP = ['cloud_add', 'cloud_remove', 'cloud_wipe', 'superuser_add', 'superuser_del'];   // 👑 RootAdmin: immer, auch bei ausgeschalteter Zusatz-Bestätigung
function sv_backup_plan_ok(string $arg): bool {
    $o = [];
    foreach (explode(' ', $arg) as $t) {
        if (!preg_match('/^(tage|zeit)=(.+)$/', $t, $m) || isset($o[$m[1]])) return false;
        $o[$m[1]] = $m[2];
    }
    if (!$o) return false;
    if (isset($o['tage']) && !(preg_match('/^[1-9][0-9]{0,2}$/', $o['tage']) && (int)$o['tage'] >= 3 && (int)$o['tage'] <= 365)) return false;
    return !isset($o['zeit']) || (bool)preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $o['zeit']);
}
/** verändert dieser Auftrag den Server? (dann Passwort + 2FA auf der Webseite UND Server-Code für den Agent) */
function sv_critical(string $action): bool { return sv_strict() && !in_array($action, SV_PLAIN, true); }
// sv_superusers() + roles_is_superuser() stehen in inc/core/roles.php (eine Stelle, auch für „RootAdmin = alle Rechte“, Besitzerin 2026-12-13);
// leer/fehlend/unlesbar = niemand ist RootAdmin
function sv_is_superuser(?array $u = null): bool { $u = $u ?? current_user(); return roles_is_superuser($u); }
/** 9.5.3 (Besitzerin): zusätzliche Bestätigung (Passwort + 2FA + Server-Code) nur, wenn ausdrücklich eingeschaltet – Standard aus */
function sv_strict(): bool { return setting('server_stepup', '0') === '1'; }
/** 9.6: verlangt der Agent einen Server-Code? (Schlüssel aus „ghostnode agent-2fa“ vorhanden – meldet der Agent im Status) */
function sv_otp_on(): bool { $s = sv_status(); return !empty($s['otp']); }
/**
 * Besitzerin, 2026-12-05: „Server-Code (ghostnode agent-2fa) nur für normale Admins – RootAdmin sind frei.“
 * RootAdmin: nie ein Server-Code (Schutz für Zugänge/RootAdmin: Passwort + 2FA, SV_ALWAYS_STEPUP). Normale Admins (Recht system.manage,
 * kein RootAdmin): JEDER Auftrag nur mit Server-Code – also nur, wenn der Agent ihn verlangt (Schlüssel eingerichtet); sonst nur Ansicht.
 * $action bleibt als Parameter (Aufrufer), entscheidet aber nicht mehr.
 */
function sv_needs_code(string $action, ?array $u = null): bool { return !sv_is_superuser($u); }
/**
 * Nur RootAdmins – auch mit Server-Code nie normale Admins (gleiche Liste/Regeln im Agent: SUPERUSER_ONLY + su_only(), der Agent entscheidet).
 * Zugänge (SSH, eigene Anmeldung in Panel/Mastodon, Cloud-Zugänge), RootAdmin, Ports öffnen, kürzere Backup-Aufbewahrung.
 */
const SV_SUPERUSER_ONLY = ['superuser_add', 'superuser_del', 'ssh_key_add', 'ssh_key_del', 'ssh_password', 'cloud_add', 'cloud_wipe', 'pel_local_login', 'mstdn_local_login', 'fw_open',
    // 🌐 DNS: alles, was Zonen oder Einträge ändert (Web/Mail könnten umgeleitet werden) – Prüfen/Vorschau/Export dürfen auch normale Admins mit Server-Code
    'dns_zone_add', 'dns_zone_del', 'dns_rr_add', 'dns_rr_del', 'dns_rr_edit', 'dns_takeover_on', 'dns_dnssec', 'dns_import',
    'dns_ext_add', 'dns_ext_del',   // externe Sekundär-Nameserver (Zonenübertragung an fremde Server)
    'dns_spiel_add',   // 🎮 Spiel-Adresse ohne Port (SRV + CNAME); Prüfen darf auch ein normaler Admin mit Code
    'speicher_bereich',   // 🗄 Zusatzspeicher: Bereiche auslagern/zurückholen (Daten ziehen um)
    'matrix_bruecke'];   // 🔗 GhostChat-Brücken: an/aus, verbinden/trennen (Daten gehen an externe Anbieter)
function sv_superuser_only(string $action, string $arg = ''): bool {
    if (in_array($action, SV_SUPERUSER_ONLY, true)) return true;
    $p = explode(' ', trim($arg));
    if ($action === 'cloud_remove') return ($p[1] ?? '') === 'zugang';                          // Zugang mit löschen
    if ($action === 'mstdn_quelle') return in_array($arg, ['original', 'ghostnode'], true);       // 🔌 Mastodon-Abbilder umschalten (wie su_only im Agent)
    if ($action === 'dienst') return dst_su_only($arg);                                         // 🧩 Rollen, entsperren, freigeben, Registrierung/Föderation/Import an (wie dst_su_only im Agent)
    if ($action === 'nc_tool') return nct_superuser_only($arg);                                   // ☁️ 2FA abschalten, Papierkorb/Versionen aller Konten (wie nct_su_only im Agent)
    if ($action === 'fw_pelican' || $action === 'mail_server') return $arg === 'an';             // Ports automatisch / Port 25 öffnen
    if ($action === 'backup_plan') {                                                              // kürzere Aufbewahrung (unbekannt → wie kürzer)
        foreach ($p as $t) if (preg_match('/^tage=(\d+)$/', $t, $m)) { $cur = sv_status()['backup']['keep_days'] ?? null; return !is_int($cur) || (int)$m[1] < $cur; }
    }
    return false;
}
/** darf diese Person überhaupt Server-Aufträge geben? RootAdmin immer; normale Admins (system.manage) nur mit eingerichtetem Server-Code */
function sv_can_act(?array $u = null): bool {
    $u = $u ?? current_user();
    if (!$u || !empty($u['preview'])) return false;
    if (sv_is_superuser($u)) return true;
    return in_array('system.manage', (array)($u['permissions'] ?? []), true) && (sv_otp_on() || fg_active());   // Server-Code oder 🔐 Freigabe-Anfrage
}
/**
 * Frische Bestätigung (5 Minuten)? $scope (🛡 #115, Besitzerin 2026-12-18): Bereich der Prüfung – '' bzw. ein Name wie 'rootadmin', 'zugaenge':
 * eine Bestätigung über das eigene GhostVPN-Gerät (Art „vpn“) zählt, solange die Anfrage noch vom selben Gerät kommt. Ausnahmen
 * (VPN_2FA_AUSNAHMEN: '2fa' = 2FA-Einstellungen, 'vpn' = GhostVPN senken/fremde Geräte, 'rootadmin'/'superadmin' = RootAdmin bzw. SuperAdmin
 * vergeben/entziehen (Besitzerin 2026-12-19; ohne 2FA nur im Terminal); true = '2fa'): nur Passwort + ECHTE 2FA.
 * Entscheidung an EINER Stelle: vpn_2fa_session_ok() in inc/modules/ghostvpn.php.
 */
function sv_stepup_ok(?array $u = null, string|bool $scope = ''): bool {
    $u = $u ?? current_user();
    $s = $_SESSION['sv_stepup'] ?? null;
    if (!($u && is_array($s) && (int)($s['uid'] ?? 0) === (int)$u['id'] && (int)($s['until'] ?? 0) > time() && empty($u['preview']))) return false;
    if ((string)($s['kind'] ?? 'mfa') !== 'vpn') return true;
    return function_exists('vpn_2fa_session_ok') && vpn_2fa_session_ok($u, $s, $scope);
}
/**
 * Passwort + zweite Faktoren (keine Wiederherstellungscodes) erneut prüfen → für SV_STEPUP_TTL Sekunden freigeschaltet.
 * 9.7: so viele verschiedene Faktor-Arten, wie die Sicherheitsstufe des Kontos verlangt (mindestens eine): Code aus der App und/oder
 * frische Bestätigungen mit Passkey/Sicherheitsschlüssel (webauthn.php?a=stepup_*, in der Sitzung, $passkey = Formular meldet sie).
 */
function sv_stepup(array $u, string $pass, string $code, bool $passkey = false, string|bool $scope = ''): string {
    $full = user_load((int)$u['id']);
    if (!$full || !user_has_2fa($full)) throw new InvalidArgumentException('Server-Aufträge gehen nur mit Zwei-Faktor-Anmeldung – bitte zuerst unter „Mein Konto“ 2FA oder einen Passkey einrichten.');
    if (auth_account_wait((string)$full['username']) > 0 || auth_locked_seconds() > 0) throw new InvalidArgumentException('Zu viele Fehlversuche – bitte warten.');
    $okp = (string)$full['password_hash'] !== '' && password_verify($pass, (string)$full['password_hash']);
    $done = webauthn_proof_take((int)$full['id']);
    // 🔐 2FA-Hebel Stufe „passkey“: nur Passwort + frische Passkey-Bestätigung MIT Prüfung am Gerät – der Code aus der App zählt nicht
    $pkLevel = function_exists('twofa_level') && twofa_level($full) === 'passkey';
    if (!$pkLevel && trim($code) !== '' && preg_match('/^\d{3}\s?\d{3}$/', trim($code)) && (string)$full['totp_secret'] !== '' && totp_check_login($full, $code) === 'totp') $done[] = 'totp';
    $need = max(1, sec_required($full));
    $okc = $pkLevel ? ($done !== [] && twofa_pk_fresh($full, PK_STEPUP_TTL)) : sec_satisfied($need, $done);
    // 🛡 GhostVPN (#115, Besitzerin 2026-12-18): die Anfrage kommt über das EIGENE, an dieses Konto gebundene VPN-Gerät → zählt als EIN zweiter
    // Faktor (Besitz des Geräteschlüssels) – ersetzt höchstens einen fehlenden. Nie in den Ausnahmen ($scope in VPN_2FA_AUSNAHMEN), nie auf Stufe
    // „Nur Passkey“, nie ohne 2FA am Konto. Ein eingegebener, aber falscher Code zählt als Fehlversuch (nie still übergangen).
    $vpn = !$okc && !$pkLevel && $okp && trim($code) === '' && function_exists('vpn_2fa_peer') ? vpn_2fa_peer($full, $scope) : null;
    if ($vpn !== null && sec_satisfied($need, $done, true)) {
        $_SESSION['sv_stepup'] = ['uid' => (int)$full['id'], 'until' => time() + SV_STEPUP_TTL, 'kind' => 'vpn', 'peer' => (string)$vpn['pub']];
        vpn_2fa_audit($full, $vpn, 'Bestätigung in der Zentrale: Passwort + GhostVPN-Gerät' . ($done ? ' + ' . implode(' + ', sec_done_types($done)) : '') . ' · 5 Minuten');
        return 'Bestätigt über dein GhostVPN-Gerät – gilt 5 Minuten (nicht für 2FA-Einstellungen, zum Senken von GhostVPN und für RootAdmin/SuperAdmin: dort Code oder Passkey).';
    }
    if (!$okp || !$okc) {
        // Ausnahme-Bereich über das eigene Gerät ohne Code: klar sagen, dass GhostVPN hier nicht zählt (zählt trotzdem als Fehlversuch – nie still)
        $vpnHere = $okp && !$okc && !$pkLevel && trim($code) === '' && $done === [] && function_exists('vpn_2fa_excepted') && vpn_2fa_excepted($scope) && vpn_2fa_peer($full) !== null;
        auth_register_fail(); auth_account_fail((string)$full['username'], $full);
        audit('Server: Bestätigung fehlgeschlagen', $okp ? 'zweite Faktoren fehlen/falsch (' . count(sec_done_types($done)) . ' von ' . $need . ')' : 'Passwort falsch', 'security');
        if ($vpnHere) throw new InvalidArgumentException('GhostVPN ersetzt die 2FA hier nicht – bitte 2FA-Code, Passkey oder Sicherheitsschlüssel. Gilt für: ' . VPN_2FA_AUSNAHMEN[vpn_2fa_scope($scope)]);
        if ($okp && $pkLevel) throw new InvalidArgumentException('Deine 2FA-Stufe „Nur Passkey/Schlüssel“ verlangt Passwort + Passkey oder Sicherheitsschlüssel mit PIN/Biometrie (z. B. Windows Hello) – der Code aus der App zählt hier nicht.');
        throw new InvalidArgumentException($okp && $need > 1 ? 'Deine Sicherheitsstufe verlangt ' . $need . ' verschiedene Faktoren (Code, Passkey, Sicherheitsschlüssel) – bitte alle bestätigen.' : 'Passwort oder 2FA-Code falsch.');
    }
    $_SESSION['sv_stepup'] = ['uid' => (int)$full['id'], 'until' => time() + SV_STEPUP_TTL, 'kind' => 'mfa'];
    if (function_exists('twofa_session_mark')) twofa_session_mark($full, sec_done_types($done));   // 🔐 zählt auch als 2FA-Beweis dieser Anmeldung (2FA-Hebel)
    audit('Server: erneut bestätigt (Passwort + ' . implode(' + ', sec_done_types($done)) . ')', '5 Minuten', 'security');
    return 'Bestätigt – Server-Aufträge sind für 5 Minuten freigeschaltet.';
}

/** 9.7: Eingaben für die Bestätigung je nach eingerichteten Faktoren und Sicherheitsstufe */
function sv_stepup_fields(array $u, string|bool $scope = ''): string {
    $full = isset($u['id']) ? user_load((int)$u['id']) : null;
    // 🛡 GhostVPN (#115): über das eigene Gerät genügt das Passwort – statt des Code-Felds ein Hinweis; außer in den Ausnahmen ($scope)
    $vpn = $full && function_exists('vpn_2fa_peer') && !(function_exists('twofa_level') && twofa_level($full) === 'passkey') && sec_required($full) <= 1 ? vpn_2fa_peer($full, $scope) : null;
    $av = $full ? sec_available($full) : ['totp' => false, 'passkey' => false, 'key' => false];
    $need = $full ? max(1, sec_required($full)) : 1;
    $keys = $av['passkey'] || $av['key'];
    $pkLevel = $full && function_exists('twofa_level') && twofa_level($full) === 'passkey';
    $h = '<input type="hidden" name="wa_ok" value=""><input type="password" name="password" autocomplete="current-password" required placeholder="Passwort" aria-label="Passwort">';
    if ($pkLevel) {   // 🔐 Stufe „passkey“: kein Code-Feld – nur Passkey/Sicherheitsschlüssel mit PIN/Biometrie
        foreach (['passkey' => '🔑 Passkey bestätigen', 'key' => '🗝️ Sicherheitsschlüssel bestätigen'] as $c => $l)
            if ($av[$c]) $h .= ' <button type="button" class="btn btn-sm" data-wa-need data-wa-prove="' . $c . '" hidden>' . $l . '</button>';
        return $h . ' <span class="muted small">Stufe „Nur Passkey/Schlüssel“: mit PIN, Fingerabdruck oder Gesicht (z. B. Windows Hello) – kein App-Code.</span>';
    }
    if ($vpn) return $h . ' <span class="muted small" role="status" data-vpn2fa><span>🛡 GhostVPN-Gerät ersetzt den 2FA-Code</span> („' . e($vpn['name']) . '“)</span>';
    if ($av['totp']) $h .= ' <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="\d{3} ?\d{3}"' . ($keys ? ' data-wa-optional' : ' required') . ' placeholder="2FA-Code" aria-label="2FA-Code" style="width:8em">';
    foreach (['passkey' => '🔑 Passkey bestätigen', 'key' => '🗝️ Sicherheitsschlüssel bestätigen'] as $c => $l)
        if ($av[$c]) $h .= ' <button type="button" class="btn btn-sm" data-wa-need data-wa-prove="' . $c . '" hidden>' . $l . '</button>';
    if ($need > 1) $h .= ' <span class="muted small">Deine Stufe ' . e(SEC_LEVELS[sec_level($full)][0]) . ': ' . $need . ' verschiedene Faktoren nötig.</span>';
    return $h;
}

/** bekannter Auftrag? (fest erlaubte Liste – der Agent hat seine eigene) */
function sv_action_known(string $action): bool {
    return isset(SV_ACTIONS[$action]) || isset(SV_PXF_ACTIONS[$action]) || isset(SV_MX_ACTIONS[$action]) || in_array($action, SV_ARG_ACTIONS, true) || in_array($action, SV_FW_ACTIONS, true) || in_array($action, SV_CLOUD_ACTIONS, true) || in_array($action, SV_BK_ACTIONS, true) || in_array($action, SV_SU_ACTIONS, true) || in_array($action, SV_DNS_ACTIONS, true) || in_array($action, SV_SPEICHER_ACTIONS, true) || in_array($action, SV_NCT_ACTIONS, true) || in_array($action, SV_DST_ACTIONS, true) || in_array($action, SV_MXB_ACTIONS, true) || in_array($action, SV_RZ_ACTIONS, true) || (strpos($action, 'restart:') === 0 && in_array(substr($action, 8), SV_SERVICES, true));
}
/**
 * Auftragsdatei für den Agent ablegen (atomar, nie für andere lesbar). $approval (🔐 Freigabe): ['rid', 'key', 'sig', 'exp', 'by'] – prüft der Agent
 * selbst gegen /etc/ghostnode/approvers. $extra['via'] = 'claude': Auftrag aus dem Claude-Konnektor (Agent: nur feste Liste, ändernde nur mit Freigabe).
 * Fehler: InvalidArgumentException.
 */
function sv_job_write(string $id, string $action, string $arg, string $by, string $otp = '', array $extra = [], ?array $approval = null): void {
    if (!preg_match('/^[0-9a-f]{16}$/', $id)) throw new InvalidArgumentException('Ungültige Auftrags-ID.');
    if (!@is_dir(SV_DIR . '/requests') || !@is_writable(SV_DIR . '/requests')) throw new InvalidArgumentException('Aufträge gehen nur auf dem GhostNode-Root-Server (Agent nicht gefunden).');
    $f = SV_DIR . '/requests/' . $id . '.json';
    $old = umask(0117);   // Auftragsdatei nie für andere lesbar (enthält ggf. den verschlüsselten Zugang)
    $okw = @file_put_contents($f . '.tmp', json_encode(['id' => $id, 'action' => $action, 'arg' => $arg, 'by' => $by, 'ts' => fg_now()] + ($otp !== '' ? ['otp' => $otp] : [])
        + (isset($extra['seal']) ? ['seal' => $extra['seal']] : []) + ($approval !== null ? ['approval' => $approval] : [])
        + (isset($extra['rid']) && preg_match('/^[0-9a-f]{16}$/', (string)$extra['rid']) ? ['rid' => (string)$extra['rid']] : [])   // ⬆️ Anfrage-ID (Angebot auf der Freigabe-Seite)
        + (($extra['via'] ?? '') === 'claude' ? ['via' => 'claude'] : []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;   // 🔌 Claude: Agent prüft dann nur seine feste Liste (gn-claude-agent)
    umask($old);
    if (!$okw || !@rename($f . '.tmp', $f)) { @unlink($f . '.tmp'); throw new InvalidArgumentException('Auftrag konnte nicht abgelegt werden.'); }
    @chmod($f, 0660);
}
/** $as: Person bei Aufträgen aus der Admin-App (adminapi.php) – ohne Sitzung, daher ohne „erneut bestätigen“ (Zusatz-Bestätigung an → abgelehnt) */
/** $extra (nur 💾 cloud_add): ['id' => 16 Hex-Zeichen, 'seal' => verschlüsselter Zugang (Base64)] – der Umschlag landet nur in der Auftragsdatei für den Agent */
function sv_request(string $action, string $arg = '', string $otp = '', ?array $as = null, array $extra = []): string {
    $me = $as ?? current_user();
    $arg = trim(preg_replace('/\s+/', ' ', $arg));
    if (!sv_action_known($action)) throw new InvalidArgumentException('Unbekannter Auftrag.');
    if ($extra && ($action !== 'cloud_add' || array_diff(array_keys($extra), ['id', 'seal']) || !preg_match('/^[0-9a-f]{16}$/', (string)($extra['id'] ?? '')) || !preg_match('#^[A-Za-z0-9+/]{300,1400}={0,2}$#', (string)($extra['seal'] ?? ''))))
        throw new InvalidArgumentException('Ungültige Angabe.');
    if (!sv_is_superuser($me)) {   // normale Admins: nur mit Recht „System“, eingerichtetem Server-Code und nie RootAdmin-Aufträge
        if (!$me || !empty($me['preview']) || !in_array('system.manage', (array)($me['permissions'] ?? []), true)) throw new InvalidArgumentException('Server-Aufträge brauchen das Recht „System“ (system.manage).');
        if (sv_superuser_only($action, $arg) && function_exists('vpn_wall_reason') && ($vw = vpn_wall_reason($me)) !== '') throw new InvalidArgumentException($vw);   // 🛡 GhostVPN-Wand
        if (sv_superuser_only($action, $arg)) throw new InvalidArgumentException('Das dürfen nur RootAdmins – auch mit Server-Code nicht. RootAdmin freischalten (auf dem Server, als root): ghostnode rootadmin @' . (string)($me['username'] ?? 'name'));
        if (!sv_otp_on()) throw new InvalidArgumentException('Du bist kein RootAdmin – Server-Aufträge gehen für dich nur mit Server-Code, und der ist auf diesem Server nicht eingerichtet (als root: ghostnode agent-2fa). Du kannst hier nur schauen.');
    }
    if (!sv_arg_ok($action, $arg)) throw new InvalidArgumentException($action === 'ssh_key_add' ? 'Das ist kein öffentlicher SSH-Schlüssel (Form: ssh-ed25519 AAAA… name). Nie den privaten Schlüssel einfügen!' : 'Ungültige Angabe.');
    if (in_array($action, SV_SU_ACTIONS, true)) sv_su_check($action, $arg, $me, $as);   // 👑 nie Admin-App, Server-Code eingerichtet, Step-up, Ziel/letzter RootAdmin
    if ($action === 'nc_tool') nct_request_check($arg, $as, $me);   // ☁️ geschützte Konten nur RootAdmins; Ändern immer mit Passwort + 2FA, nie Admin-App, nicht bei Not-Aus
    if ($action === 'dienst') dst_request_check($arg, $as, $me);   // 🧩 nur RootAdmins/Besitzerin, immer Passwort + 2FA, nie Admin-App; Darkroom: Tor-Prüfung der Person
    if ($action === 'matrix_bruecke') mxb_request_check($arg, $as, $me);   // 🔗 nur RootAdmins/Besitzerin, immer Passwort + 2FA, nie Admin-App; 🔞-Prüfung, Not-Aus
    if ($action === 'regeln' && rz_arg_is18($arg) && ($as !== null || !rz_is_owner($me))) throw new InvalidArgumentException('🔞-Regeln verteilt nur die Besitzerin – in der Zentrale (Regeln), mit Passwort + 2FA.');   // 🔗 nur RootAdmins/Besitzerin, immer Passwort + 2FA, nie Admin-App; 🔞-Prüfung, Not-Aus
    if (in_array($action, SV_ALWAYS_STEPUP, true) && ($as !== null || !sv_stepup_ok(null, in_array($action, SV_SU_ACTIONS, true) ? 'rootadmin' : 'zugaenge'))) throw new InvalidArgumentException($as !== null ? 'Zugänge anlegen oder löschen geht nur in der Zentrale (mit Passwort + 2FA).' : 'Bitte zuerst oben mit Passwort und 2FA bestätigen (gilt 5 Minuten) – nötig für Zugänge anlegen oder löschen.');
    if (sv_critical($action) && ($as !== null || !sv_stepup_ok())) throw new InvalidArgumentException($as !== null ? 'Die Zusatz-Bestätigung (Passwort + 2FA) ist eingeschaltet – diesen Auftrag bitte in der Zentrale geben.' : 'Bitte zuerst oben mit Passwort und 2FA-Code bestätigen (gilt 5 Minuten).');
    if (sv_needs_code($action, $me)) {   // Server-Code (prüft der Agent mit einem nur für root lesbaren Schlüssel)
        $otp = preg_replace('/\s+/', '', $otp);
        if (!preg_match('/^\d{6}$/', $otp)) throw new InvalidArgumentException('Bitte den 6-stelligen Server-Code eingeben (Authenticator-Eintrag „GhostNode Server“, eingerichtet mit „ghostnode agent-2fa“ auf dem Server).');
    } else $otp = '';
    if (!@is_dir(SV_DIR . '/requests') || !@is_writable(SV_DIR . '/requests')) throw new InvalidArgumentException('Aufträge gehen nur auf dem GhostNode-Root-Server (Agent nicht gefunden).');
    if (sv_is_superuser($me) && (sv_superuser_only($action, $arg) || ($action === 'nc_tool' && nct_needs_fg_su($arg))) && fg_required_for_superuser()) {
        // 🔐 Lead, 2026-12-05: sind Freigabe-Geräte eingetragen, bestätigt der RootAdmin kritische Aufträge zusätzlich auf seinem Gerät –
        // der Agent nimmt sie sonst nicht an (schützt gegen eine übernommene Webseite, die sich als RootAdmin ausgibt).
        $r = fg_create($me, $action, $arg, true, $extra);
        return !empty($r['existing']) ? 'Diese Bestätigung wartet schon – bitte in der Admin-App (Handy/Uhr) unter „Freigaben“ bestätigen.'
            : '🔐 Bestätige in der Admin-App: dieser Auftrag braucht deine Freigabe auf dem Handy oder der Uhr („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann führt der Server ihn aus.';
    }
    foreach (sv_pending() as $p) if (($p['action'] ?? '') === $action && ($p['arg'] ?? '') === $arg) return 'Auftrag wartet schon – der Server holt ihn innerhalb einer Minute ab.';
    $u = $me;
    $id = (string)($extra['id'] ?? bin2hex(random_bytes(8)));
    sv_job_write($id, $action, $arg, (string)($u['username'] ?? '?'), $otp, $extra);
    $shown = $action === 'ssh_key_add' ? implode(' ', array_slice(explode(' ', $arg), 2)) ?: 'Schlüssel' : fg_arg_logged($action, $arg);   // 🔞 Darkroom-Kontonamen nie ins Protokoll
    audit('Server: Auftrag', $action . ($shown !== '' ? ' ' . $shown : ''), in_array($action, ['update', 'update_dienste', 'update_dienst', 'pixelfed_update', 'matrix_update', 'reboot', 'apt_upgrade', 'ssh_key_add', 'ssh_key_del', 'ssh_password', 'f2b_unban', 'pel_local_login', 'mstdn_local_login', 'mail_server', 'fw_open', 'fw_close', 'fw_pelican', 'cloud_toggle', 'cloud_add', 'cloud_edit', 'cloud_remove', 'cloud_wipe', 'backup_plan', 'superuser_add', 'superuser_del'], true) || strpos($action, 'restart:') === 0 || ($action === 'nc_tool' && nct_kind($arg) !== 'lesen') || $action === 'dienst' || $action === 'matrix_bruecke' || (strpos($action, 'dns_') === 0 && !in_array($action, ['dns_export', 'dns_check', 'dns_takeover'], true)) ? 'security' : 'info', $u);
    return 'Auftrag angenommen – der Server führt ihn innerhalb einer Minute aus. Ergebnis erscheint unten.';
}

function admin_server_post(string $act, array $in): string {
    if ($act === 'sv_reauth') {   // scope 'rootadmin' (Karte 👑 RootAdmin): nur echte 2FA – ein strengerer Bereich aus dem Formular kann nie lockern
        $u = current_user(); if (!$u || !empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
        return sv_stepup($u, (string)($in['password'] ?? ''), (string)($in['code'] ?? ''), !empty($in['wa_ok']), ($in['scope'] ?? '') === 'rootadmin' ? 'rootadmin' : '');
    }
    if ($act === 'sv_fw_open') {   // 9.8: Formular „Port freigeben“ → ein Auftrag (auch mehrere Ports, damit ein Server-Code reicht)
        try { $arg = sv_fw_open_arg((string)($in['ports'] ?? ''), (string)($in['proto'] ?? ''), (string)($in['src'] ?? ''), (string)($in['comment'] ?? ''), (array)(sv_status()['firewall']['protected'] ?? [])); }
        catch (InvalidArgumentException $e) { audit('Server: Firewall-Freigabe abgelehnt', mb_substr($e->getMessage(), 0, 160), 'security'); throw $e; }
        return sv_request('fw_open', $arg, (string)($in['otp'] ?? ''));
    }
    if ($act === 'sv_dr_sperre') return admin_darkroom_sperre_post(current_user(), $in);   // 🔞 nur die Besitzerin (prüft die Karte)
    if ($act === 'sv_dr_strip') return admin_darkroom_strip_post(current_user(), $in);   // 🔞 GhostStrip: an nur die Besitzerin (Passwort + 2FA), aus jede Person mit system.manage
    if ($act === 'sv_ch18') return admin_chat18_post(current_user(), $in);   // 🔞 GhostStrip Chat: nur die Besitzerin (prüft die Karte)
    if ($act === 'sv_mxb') return admin_mxb_post(current_user(), $in);   // 🔗 GhostChat-Brücken (prüft die Karte: RootAdmins/Besitzerin + Step-up)
    if ($act === 'sv_do' && in_array((string)($in['do'] ?? ''), SV_MXB_ACTIONS, true)) throw new InvalidArgumentException('GhostChat-Brücken bitte über die Karte „🔗 GhostChat-Brücken“ (mit Bestätigung).');
    if (isset(SV_SU_ADMIN_ACTIONS[$act])) return sv_su_post($act, $in);   // 👑 RootAdmin ernennen/entfernen
    if (isset(VPN_ADMIN_ACTIONS[$act])) return admin_vpn_post($act, $in);   // 🛡 GhostVPN (Besitzerin/eigene Geräte + echte 2FA prüft die Karte)
    if (isset(UF_ADMIN_ACTIONS[$act])) return sv_upd_post($in);   // ⬆️ Update-Freigabe anfragen (freigegeben wird nur per Passkey)
    if ($act === 'sv_do' && in_array((string)($in['do'] ?? ''), SV_DST_ACTIONS, true)) throw new InvalidArgumentException('Dienste-Aufträge bitte über „🧩 Dienste“ (mit Bestätigung).');
    if ($act === 'sv_do' && in_array((string)($in['do'] ?? ''), SV_NCT_ACTIONS, true)) throw new InvalidArgumentException('Nextcloud-Werkzeuge bitte über „☁️ Nextcloud → Werkzeuge“ (mit Bestätigung).');
    if ($act === 'sv_do' && !empty($in['fg'])) return fg_request(current_user(), (string)($in['do'] ?? ''), (string)($in['arg'] ?? ''));   // 🔐 statt Server-Code
    if ($act === 'sv_do') return sv_request((string)($in['do'] ?? ''), (string)($in['arg'] ?? ''), (string)($in['otp'] ?? ''));
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function sv_bytes(float $b): string { foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) { if ($b < 1024 || $u === 'TB') return ($u === 'B' ? (int)$b : number_format($b, 1, ',', '.')) . ' ' . $u; $b /= 1024; } return ''; }
function sv_dur(int $s): string { $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60); return ($d ? $d . ' T ' : '') . ($d || $h ? $h . ' h ' : '') . $m . ' min'; }
function sv_bar(float $pct): string {
    $pct = max(0, min(100, $pct)); $c = $pct >= 90 ? '#ff5c5c' : ($pct >= 75 ? 'var(--accent-gold)' : 'var(--accent-cyan)');
    return '<div class="sv-bar"><i style="width:' . round($pct, 1) . '%;background:' . $c . '"></i></div>';
}

/** Grenze für die Warnung „fast voll“ (RAM und Platten), in Prozent */
const SV_WARN_PCT = 80;
/** belegter Anteil in % – mit „frei“ wie df (belegt / (belegt + frei für Benutzer)), sonst belegt / gesamt */
function sv_usage_pct(float $used, float $total, ?float $free = null): float {
    $base = $free !== null && $used + $free > 0 ? $used + $free : $total;
    return $base > 0 ? max(0.0, min(100.0, $used / $base * 100)) : 0.0;
}
/** Platten für die Anzeige: vom Agent (je Dateisystem: System, Webseite, Datenbank, Backups …), sonst „/“ aus dem alten Status
 *  plus das Dateisystem der Webseite selbst (disk_*_space – ohne Datenbank, gleich auf SQLite und MySQL) */
function sv_disks(?array $s, string $webRoot = APP_ROOT): array {
    $out = [];
    foreach ((array)($s['disks'] ?? []) as $d) {
        if (!is_array($d) || empty($d['total'])) continue;
        $out[] = ['label' => implode(', ', array_map('strval', (array)($d['labels'] ?? []))) ?: 'Platte', 'mount' => (string)($d['mount'] ?? ''),
            'total' => (float)$d['total'], 'used' => (float)($d['used'] ?? 0), 'free' => isset($d['free']) ? (float)$d['free'] : null];
    }
    if ($out) return $out;
    if (!empty($s['disk']['total'])) $out[] = ['label' => 'System', 'mount' => '/', 'total' => (float)$s['disk']['total'], 'used' => (float)($s['disk']['used'] ?? 0),
        'free' => isset($s['disk']['free']) ? (float)$s['disk']['free'] : null];
    $t = @disk_total_space($webRoot); $f = @disk_free_space($webRoot);
    if ($t && $f !== false && !($out && abs($out[0]['total'] - $t) < 1048576)) $out[] = ['label' => 'Webseite', 'mount' => $webRoot, 'total' => (float)$t, 'used' => (float)$t - (float)$f, 'free' => (float)$f];
    return $out;
}
/** Warnungen ab SV_WARN_PCT: RAM (gesamt − verfügbar) und jede Platte – Liste aus [Stufe warn|err, Text] */
function sv_usage_warnings(array $mem, array $disks, float $limit = SV_WARN_PCT): array {
    $w = [];
    $total = (float)($mem['total'] ?? 0); $used = max(0.0, $total - (float)($mem['avail'] ?? 0));
    if ($total > 0 && ($p = sv_usage_pct($used, $total)) >= $limit)
        $w[] = [$p >= 95 ? 'err' : 'warn', '⚠ Arbeitsspeicher zu ' . (int)floor($p) . ' % belegt (' . sv_bytes($used) . ' von ' . sv_bytes($total) . ') – Prozesse unten prüfen; die PHP- und Datenbank-Grenzen stellt „ghostnode update“ nach dem RAM ein (eigene Werte: /etc/ghostnode/tune.conf).'];
    foreach ($disks as $d) {
        $p = sv_usage_pct((float)$d['used'], (float)$d['total'], $d['free'] ?? null);
        if ($p < $limit) continue;
        $free = $d['free'] ?? max(0, $d['total'] - $d['used']);
        $w[] = [$p >= 95 ? 'err' : 'warn', '⚠ Festplatte ' . ($d['mount'] !== '' ? $d['mount'] . ' ' : '') . '(' . $d['label'] . ') zu ' . (int)floor($p) . ' % voll – noch ' . sv_bytes((float)$free) . ' frei. Alte Backups in /var/backups/ghostnode löschen oder die Platte vergrößern.'];
    }
    return $w;
}
/** RAM ohne Agent (z. B. Webhosting): /proc/meminfo, sonst nichts */
function sv_local_mem(string $root = '/proc'): array {
    require_once __DIR__ . '/../modules/procs.php';
    $m = pr_meminfo($root);
    return ['total' => (float)($m['total'] ?? 0), 'avail' => (float)(($m['total'] ?? 0) - ($m['used'] ?? 0))];
}
function sv_usage_flash(array $warnings): string {
    $h = '';
    foreach ($warnings as [$lvl, $txt]) $h .= '<p class="flash ' . ($lvl === 'err' ? 'err' : 'warn') . '" role="alert">' . e($txt) . '</p>';
    return $h;
}

/** 9.0: htop-artige Prozessanzeige (Daten: admin.php?sv_procs=1, Skript: assets/js/sv-procs.js) – nur Anzeige */
function sv_procs_panel(): string {
    return '<div class="panel sv-procs" id="svProcs"><div class="panel-title"><span>// Prozesse</span><span class="sv-p-state muted small" id="svpState">lädt …</span></div>'
        . '<div class="sv-p-head"><div class="sv-p-cores" id="svpCores"></div><div class="sv-p-sum">'
        . '<div class="sv-k"><span>Load 1 / 5 / 15</span><b id="svpLoad">–</b></div><div class="sv-k"><span>Arbeitsspeicher</span><b id="svpMemT">–</b></div><div class="sv-bar"><i id="svpMem"></i></div>'
        . '<div class="sv-k"><span>Swap</span><b id="svpSwapT">–</b></div><div class="sv-bar"><i id="svpSwap"></i></div>'
        . '<div class="sv-k"><span>Prozesse / Threads</span><b id="svpTasks">–</b></div><div class="sv-k"><span>Läuft seit</span><b id="svpUp">–</b></div></div></div>'
        . '<div class="sv-p-tools"><input type="search" id="svpQ" placeholder="Filtern (Befehl, Benutzer, PID) …" aria-label="Prozesse filtern" maxlength="60">'
        . '<label class="small muted"><input type="checkbox" id="svpPause"> Pause</label></div>'
        . '<div class="sv-p-scroll"><table class="sv-t sv-p-t"><thead><tr>'
        . '<th data-s="pid">PID</th><th>Benutzer</th><th data-s="cpu" class="on">CPU %</th><th data-s="mem">RAM %</th><th>RSS</th><th data-s="time">Laufzeit</th><th data-s="name">Befehl</th>'
        . '</tr></thead><tbody id="svpRows"><tr><td colspan="7" class="muted">lädt …</td></tr></tbody></table></div>'
        . '<p class="muted small">Top 30 · alle 3 s · nur Anzeige (Prozesse werden hier nie beendet).</p></div>';
}

/** 🔐 Wartet eine eigene Freigabe-Anfrage noch (offen oder freigegeben ohne Ergebnis des Servers)? → Seite lädt sich neu (Stand live) */
function sv_fg_waiting(): bool {
    $u = current_user(); if (!$u) return false;
    try { foreach (fg_recent((int)$u['id'], 5) as $r) if ($r['status'] === 'offen' || ($r['status'] === 'freigegeben' && $r['agent_state'] === '')) return true; } catch (Throwable $e) { /* Tabelle fehlt */ }
    return false;
}
/** 🔐 Karte „Freigaben“: Stand der Freigabe-Geräte auf dem Server, Geräte der RootAdmin mit Fingerabdruck, offene + eigene Anfragen */
function sv_fg_card(): string {
    $me = current_user(); if (!$me) return '';
    try { fg_expire(); fg_sync(); } catch (Throwable $e) { return ''; }
    $ap = fg_approvers(); $su = sv_is_superuser($me);
    $h = '<div class="panel sv-fg"><div class="panel-title"><span>// 🔐 Freigaben (Admin-App)</span><span class="' . ($ap['state'] === 'an' ? 'sv-ok' : ($ap['state'] === 'fehler' ? 'sv-bad' : 'sv-warn')) . '">'
        . ($ap['state'] === 'an' ? '● ' . $ap['count'] . ' Gerät' . ($ap['count'] === 1 ? '' : 'e') . ' eingetragen' : ($ap['state'] === 'fehler' ? '● Fehler' : '● keine Geräte')) . '</span></div>';
    if ($ap['state'] === 'fehler') $h .= '<p class="sv-bad small" role="alert">⚠ ' . e($ap['error'] ?: 'Freigabe-Liste auf dem Server ist nicht in Ordnung.') . ' Kritische Aufträge nimmt der Server so nicht an – als root: <code>ghostnode freigabe status</code></p>';
    if ($su) {
        $h .= $ap['state'] === 'an'
            ? '<p class="muted small">RootAdmin-Aufträge (Zugänge, RootAdmin, Ports öffnen, DNS ändern) bestätigst du zusätzlich in der Admin-App – der Server prüft die Signatur deines Geräts selbst. Neustarts, Backups usw. bleiben ohne.</p>'
            : '<p class="sv-warn small">Empfehlung: ein Freigabe-Gerät auf dem Server eintragen. Dann nimmt der Server RootAdmin-Aufträge nur noch mit Bestätigung auf deinem Handy/deiner Uhr an (Schutz, falls jemand die Webseite übernimmt), und normale Admins können „🔐 Freigabe anfragen“. Als root: <code>ghostnode freigabe geraet add &lt;fingerabdruck&gt;</code></p>';
        // Geräte der RootAdmin mit Freigabe „approve“ (Fingerabdruck wie in der App unter „Gerät“)
        $rows = '';
        try {
            require_once APP_ROOT . '/inc/modules/admindev.php';
            foreach (adm_devices(0, true) as $d) {
                if (adm_device_state($d) !== 'aktiv' || !in_array('approve', adm_scopes_parse((string)$d['scopes']), true) || (string)$d['key_fp'] === '') continue;
                $ou = user_load((int)$d['user_id']); if (!$ou || !sv_is_superuser($ou)) continue;
                $on = in_array((string)$d['key_fp'], $ap['fps'], true);
                $rows .= '<tr><td><b>' . e((string)$d['name']) . '</b> <span class="muted small">' . e(adm_kind_label((string)$d['kind'])) . ' · @' . e((string)$ou['username']) . '</span><br><code class="small" style="word-break:break-all">' . e(fg_fp_show((string)$d['key_fp'])) . '</code>'
                    . ($on ? '' : '<br><span class="muted small">als root: </span><code class="small" style="word-break:break-all">ghostnode freigabe geraet add ' . e((string)$d['key_fp']) . '</code>') . '</td>'
                    . '<td style="text-align:right" class="' . ($on ? 'sv-ok' : 'sv-warn') . '">' . ($on ? '✔ eingetragen' : 'nicht eingetragen') . '</td></tr>';
            }
        } catch (Throwable $e) { $rows = ''; }
        $h .= '<div class="panel-title" style="margin-top:10px"><span>// Geräte der RootAdmin</span></div>'
            . ($rows !== '' ? '<table class="sv-t">' . $rows . '</table><p class="muted small">Fingerabdruck vor dem Eintragen mit der Anzeige in der App vergleichen (Handy: Einstellungen, Uhr: Gerät) – nur root kann Geräte eintragen, nie die Webseite.</p>'
                : '<p class="muted small">Kein RootAdmin-Gerät mit der Freigabe „approve“ gekoppelt (📱 Admin-Geräte).</p>');
        $open = fg_open();
        if ($open) {
            $h .= '<div class="panel-title" style="margin-top:10px"><span>// Offen – in der Admin-App bestätigen</span></div><table class="sv-t">';
            $drok = null;
            foreach ($open as $r) $h .= '<tr><td>' . e(fg_label((string)$r['action'])) . ($r['arg'] !== '' ? ' <code class="small">' . e(fg_dr_dienst($r) && !($drok ??= fg_dr_viewer_ok($me)) ? 'darkroom …' : mb_substr((string)$r['arg'], 0, 60)) . '</code>' : '') . '<br><span class="muted small">von @' . e((string)$r['requester']) . ((int)$r['self_req'] === FG_SELF_CLAUDE ? ' (🔌 Claude – entscheidet nur die Besitzerin)' : ((int)$r['self_req'] ? ' (eigene Bestätigung)' : '')) . ' · bis ' . e(date('H:i', (int)$r['expires'])) . '</span></td></tr>';
            $h .= '</table>';
        }
    }
    $mine = fg_recent((int)$me['id'], 6);
    if ($mine) {
        $h .= '<div class="panel-title" style="margin-top:10px"><span>// Deine Anfragen</span></div><table class="sv-t" aria-live="polite">';
        foreach ($mine as $r) {
            $st = (string)$r['status'];
            $ag = $r['agent_state'] === 'angenommen' ? ' · Server: ✔ angenommen' : ($r['agent_state'] === 'abgelehnt' ? ' · Server: ✖ abgelehnt' . ($r['agent_note'] !== '' ? ' (' . $r['agent_note'] . ')' : '') : ($st === 'freigegeben' ? ' · Server prüft …' : ''));
            $h .= '<tr><td>' . e(fg_label((string)$r['action'])) . ($r['arg'] !== '' ? ' <code class="small">' . e(mb_substr((string)$r['arg'], 0, 60)) . '</code>' : '') . '<br><span class="muted small">' . e(date('d.m. H:i', (int)$r['created']))
                . ($r['decided_by'] !== '' ? ' · ' . e((string)$r['decided_by']) : '') . e($ag) . '</span></td><td style="text-align:right" class="' . ($st === 'freigegeben' ? 'sv-ok' : ($st === 'offen' ? 'sv-warn' : 'sv-bad')) . '">' . e(FG_STATES[$st] ?? $st) . '</td></tr>';
        }
        $h .= '</table>';
    }
    return $h . '</div>';
}

function admin_server_view(): void {
    $s = sv_status();
    $res = dst_results_visible(sv_results(), current_user()); $pend = array_values(array_filter(sv_pending(), fn($p) => ($p['action'] ?? '') !== 'dienst' || dst_allowed(current_user())));   // 🧩 Dienste-Ergebnisse nur RootAdmins/Besitzerin
    $when = fn($t) => $t ? date('d.m. H:i', (int)$t) : '–';
    $btn = function (string $do, string $label, string $confirm = '', string $arg = '') {
        if (!sv_can_act() || (!sv_is_superuser() && sv_superuser_only($do, $arg))) return '<button class="btn btn-sm" disabled title="' . (sv_can_act() ? 'Nur RootAdmins' : 'Nur RootAdmins oder Admins mit Server-Code (ghostnode agent-2fa) bzw. Freigabe-Gerät (ghostnode freigabe)') . '">' . e($label) . '</button>';
        $crit = sv_needs_code($do) && sv_otp_on();
        $fg = !sv_is_superuser() && fg_active();   // 🔐 normale Admins: statt Server-Code eine Freigabe in der Admin-App anfragen
        return '<form method="POST" style="display:inline"' . ($confirm ? ' onsubmit="return confirm(' . e(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
            . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_do"><input type="hidden" name="do" value="' . e($do) . '">'
            . ($arg !== '' ? '<input type="hidden" name="arg" value="' . e($arg) . '">' : '')
            . ($crit ? '<input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" size="7" required placeholder="Server-Code" aria-label="Server-Code (6 Ziffern)" style="width:7.5em"> ' : '')
            . ($crit || !$fg ? '<button class="btn btn-sm">' . e($label) . '</button>' : '')
            . ($fg ? ($crit ? ' ' : '') . '<button class="btn btn-sm" name="fg" value="1" formnovalidate title="' . e(fg_label($do) . ': statt Server-Code eine Freigabe anfragen – ein RootAdmin bestätigt in der Admin-App') . '">'
                . ($crit ? '🔐 Freigabe anfragen' : '🔐 ' . e($label)) . '</button>' : '')
            . '</form>';
    };
    $su = sv_stepup_ok();
    if (($vb = vpn_banner(current_user())) !== '') echo '<div class="panel"><p class="sv-warn" role="status">' . e($vb) . '</p></div>';   // 🛡 GhostVPN-Wand
    if (!sv_is_superuser()) echo '<div class="panel"><p class="sv-warn">' . (sv_can_act()
            ? '🔢 Du bist kein RootAdmin: Server-Aufträge gehen für dich nur mit dem <b>Server-Code</b> (Authenticator-Eintrag „GhostNode Server“)' . (fg_active() ? ' oder per <b>🔐 Freigabe anfragen</b> – ein RootAdmin bestätigt dann in der Admin-App' : '') . '. Zugänge, RootAdmin und Ports öffnen bleiben RootAdmins vorbehalten.'
            : '👁 Nur Ansicht: Du bist auf diesem Server kein RootAdmin. Mit dem Server-Code könntest du Server-Aufträge geben, sobald root ihn einrichtet (<code>ghostnode agent-2fa</code>); RootAdmin freischalten (als root): <code>ghostnode rootadmin @' . e((string)(current_user()['username'] ?? 'name')) . '</code>')
        . '</p></div>';
    if (sv_strict()) echo '<div class="panel" id="sv-stepup"><div class="panel-title"><span>// Bestätigung für Server-Aufträge</span><span class="' . ($su ? 'sv-ok' : 'sv-warn') . '">' . ($su ? '● bestätigt bis ' . e(date('H:i', (int)($_SESSION['sv_stepup']['until'] ?? 0))) : '● gesperrt') . '</span></div>'
        . '<p class="muted small">Alles, was den Server verändert (Updates, Neustarts, SSH, Firewall-Sperren), braucht dein Passwort + 2FA-Code (gilt 5 Minuten)' . (sv_is_superuser() ? '.' : ' und je Auftrag den <b>Server-Code</b> aus dem Authenticator-Eintrag „GhostNode Server“ (<code>ghostnode agent-2fa</code>). Den Server-Code prüft der Server selbst – ohne ihn führt er nichts aus.') . '</p>'
        . ($su ? '' : '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px"><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_reauth">'
            . sv_stepup_fields(current_user() ?: []) . ' <button class="btn btn-sm btn-gold">Bestätigen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form>')
        . '</div>';
    ?>
    <style>
        .sv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px}
        .sv-bar{height:8px;background:rgba(255,255,255,.08);border-radius:4px;overflow:hidden;margin:4px 0 10px}.sv-bar i{display:block;height:100%}
        .sv-k{display:flex;justify-content:space-between;gap:8px;font-size:.85rem}.sv-k span{color:var(--text-muted)}
        .sv-t{width:100%;border-collapse:collapse;font-size:.84rem}.sv-t td{padding:5px 4px;border-bottom:1px solid rgba(56,213,230,.12);vertical-align:middle}
        .sv-ok{color:var(--accent-green,#51e57e)}.sv-bad{color:#ff5c5c}.sv-warn{color:var(--accent-gold)}
        .sv-log{font-family:monospace;font-size:.75rem;white-space:pre-wrap;max-height:280px;overflow:auto;background:rgba(0,0,0,.25);padding:8px;margin:6px 0 0}
        .sv-actions{display:flex;flex-wrap:wrap;gap:6px}
        .sv-procs{grid-column:span 2;min-width:0}
        .sv-upd{min-width:0}.sv-upd-list{border:0;margin:8px 0;padding:0;min-width:0}.sv-upd-c{display:flex;gap:6px;align-items:center;min-height:28px;padding:2px 0;overflow-wrap:anywhere}
        .sv-upd-c input{flex:none;width:18px;height:18px}
        .sv-su{min-width:0}.sv-su-row{display:flex;flex-wrap:wrap;gap:6px;align-items:center;justify-content:flex-end}.sv-su-add{margin-top:12px;border-top:1px solid rgba(56,213,230,.12);padding-top:10px}
        .sv-su-add .sv-su-row{justify-content:flex-start;margin-top:6px}.sv-su-tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:.75rem;border:1px solid currentColor;color:var(--accent-gold)}
        @media (pointer:coarse){.sv-su .btn,.sv-su input{min-height:44px}}
        .sv-fw{grid-column:1/-1;min-width:0}.sv-fw-state{display:flex;flex-wrap:wrap;gap:6px 18px;margin:0 0 8px}.sv-fw-state span{color:var(--text-muted)}
        .sv-fw-scroll{overflow-x:auto;max-height:420px;overflow-y:auto}.sv-fw-t th{text-align:left;color:var(--text-muted);font-weight:700;padding:5px 4px}
        .sv-fw-t tr.sv-fw-sys td{color:var(--text-muted)}
        .sv-fw-badge{display:inline-block;padding:1px 8px;border-radius:999px;font-size:.75rem;border:1px solid currentColor;white-space:nowrap}
        .sv-fw-badge.sys{color:var(--text-muted)}.sv-fw-badge.man{color:var(--accent-cyan)}.sv-fw-badge.pel{color:var(--accent-gold)}
        .sv-fw-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin:10px 0 0}
        .sv-fw-form{margin-top:14px;border-top:1px solid rgba(56,213,230,.12);padding-top:10px}
        .sv-fw-presets{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:10px}
        .sv-fw-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;align-items:end}
        .sv-fw-fields label.field{display:flex;flex-direction:column;gap:4px;font-size:.85rem}
        .sv-fw-proto{border:0;margin:0;padding:0;display:flex;gap:12px;align-items:center;flex-wrap:wrap;font-size:.85rem}.sv-fw-proto legend{color:var(--text-muted);padding:0;margin-bottom:4px}
        .sv-fw-proto label{display:inline-flex;align-items:center;gap:4px;min-height:28px}
        .panel details summary,.sv-t code{overflow-wrap:anywhere;word-break:break-word}
        .nct{margin-top:16px}.nct-h{font-size:1.05rem;margin:0 0 4px}.nct-grid{margin-top:10px}
        .nct-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:end}
        .nct-f{display:flex;flex-direction:column;gap:4px;font-size:.85rem;min-width:0}.nct-f>span:first-child{color:var(--text-muted)}.nct-f[hidden]{display:none}
        .nct-f input,.nct-f select{min-height:28px;width:100%;min-width:0}.nct-q{display:flex;gap:6px}.nct-q input{flex:1}.nct-q select{width:auto}
        .nct-go{grid-column:1/-1}.nct-go .btn{min-height:28px}.nct-pre{max-height:320px;margin:6px 0 8px}.nct-res summary{min-height:28px;cursor:pointer}
        .nct-step{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px}.nct-step p{flex-basis:100%;margin:0}
        @media (pointer:coarse){.nct-f input,.nct-f select,.nct-go .btn,.nct-step .btn,.nct-res summary{min-height:44px}}
        @media (max-width:760px){.sv-procs{grid-column:auto}}
        .sv-p-head{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:14px;margin-bottom:10px}
        @media (max-width:560px){.sv-p-head{grid-template-columns:1fr}}
        .sv-p-cores{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:2px 12px;align-content:start;font-family:monospace;font-size:.75rem}
        .sv-p-core{display:grid;grid-template-columns:22px 1fr 44px;align-items:center;gap:4px}.sv-p-core .sv-bar{margin:0}.sv-p-core b{text-align:right;font-weight:400}
        .sv-p-tools{display:flex;gap:10px;align-items:center;margin-bottom:6px}.sv-p-tools input[type=search]{flex:1;min-width:0;padding:6px 10px;font-size:.82rem}
        .sv-p-scroll{overflow-x:auto;max-height:520px;overflow-y:auto;border:1px solid rgba(56,213,230,.12)}
        .sv-p-t{font-family:monospace;font-size:.76rem;white-space:nowrap}.sv-p-t th{position:sticky;top:0;background:#0a1018;text-align:left;padding:5px 6px;color:var(--text-muted);font-weight:700;cursor:default}
        .sv-p-t th[data-s]{cursor:pointer}.sv-p-t th[data-s]:hover{color:#fff}.sv-p-t th.on{color:var(--accent-gold)}.sv-p-t th.on::after{content:" ▾"}
        .sv-p-t td{padding:3px 6px}.sv-p-t td.n{text-align:right}.sv-p-t td.cmd{max-width:520px;overflow:hidden;text-overflow:ellipsis}
        .sv-p-t tr.hot td{color:var(--accent-gold)}.sv-p-t tr.r td:first-child{box-shadow:inset 2px 0 0 var(--accent-green,#51e57e)}
    </style>
    <?php if (!$s): ?>
        <?= sv_usage_flash(sv_usage_warnings(sv_local_mem(), sv_disks(null))) ?>
        <div class="panel"><div class="panel-title"><span>// Server</span></div>
            <p>Das Server-Dashboard gibt es auf dem <b>GhostNode-Root-Server</b>. Der Agent schreibt jede Minute den Status, und diese Seite liest ihn.</p>
            <p class="muted">Hier wurde kein Status gefunden (<code><?= e(SV_DIR) ?>/status.json</code>). Auf Plesk oder einem normalen Webhosting steht er nicht zur Verfügung.
                Auf dem Root-Server richtest du ihn so ein: <code>bash /root/ghostenode/server/ghostnode-root.sh update</code></p></div>
        <div class="sv-grid"><?= sv_procs_panel() ?></div>
        <script src="assets/js/sv-procs.js?v=<?= (int)@filemtime(APP_ROOT . '/assets/js/sv-procs.js') ?>"></script>
        <?php return; endif;
    $age = time() - (int)($s['time'] ?? 0);
    $mem = $s['mem'] ?? ['total' => 0, 'avail' => 0]; $memUsed = max(0, $mem['total'] - $mem['avail']);
    $disks = sv_disks($s);
    $cpus = max(1, (int)($s['cpus'] ?? 1)); $load = $s['load'] ?? [0, 0, 0];
    $cert = $s['cert'] ?? null; $certDays = $cert ? intdiv((int)$cert['until'] - time(), 86400) : null;
    $down = array_filter($s['services'] ?? [], fn($x) => empty($x['active']));
    ?>
    <?php if ($age > 180): ?><p class="flash err">⚠ Der Status ist <?= e(sv_dur($age)) ?> alt – läuft der Agent? (Cron: <code>* * * * * root /usr/local/sbin/ghostnode-agent</code>)</p><?php endif; ?>
    <?php if ($down): ?><p class="flash err">✖ Nicht aktiv: <?= e(implode(', ', array_map(fn($x) => SV_LABELS[$x['name']] ?? $x['name'], $down))) ?> – der Wächter startet Dienste nach 2 Fehlversuchen selbst neu, oder unten „↻“.</p><?php endif; ?>
    <?= sv_usage_flash(sv_usage_warnings($mem, $disks)) ?>
    <?php if (!empty($s['reboot_required'])): ?><p class="flash err">🔁 Ein Sicherheitsupdate braucht einen Neustart des Servers (per SSH: <code>reboot</code>).</p><?php endif; ?>

    <div class="sv-grid">
        <div class="panel"><div class="panel-title"><span>// System</span></div>
            <div class="sv-k"><span>Server</span><b><?= e($s['host'] ?? '') ?></b></div>
            <div class="sv-k"><span>System</span><b><?= e($s['os'] ?? '') ?></b></div>
            <div class="sv-k"><span>Läuft seit</span><b><?= e(sv_dur((int)($s['uptime'] ?? 0))) ?></b></div>
            <div class="sv-k"><span>Rolle</span><b><?= e($s['role'] ?? '') ?> · <?= e($s['domain'] ?? '') ?></b></div>
            <div class="sv-k" style="margin-top:10px"><span>CPU-Last (<?= $cpus ?> Kerne)</span><b><?= e(implode(' · ', array_map(fn($l) => number_format((float)$l, 2, ',', ''), $load))) ?></b></div>
            <?= sv_bar((float)$load[0] / $cpus * 100) ?>
            <div class="sv-k"><span>Arbeitsspeicher</span><b><?= e(sv_bytes($memUsed)) ?> / <?= e(sv_bytes($mem['total'])) ?></b></div>
            <?= sv_bar($mem['total'] ? $memUsed / $mem['total'] * 100 : 0) ?>
            <?php foreach ($disks as $d): ?>
            <div class="sv-k"><span>Festplatte <?= e($d['mount']) ?> (<?= e($d['label']) ?>)</span><b><?= e(sv_bytes($d['used'])) ?> / <?= e(sv_bytes($d['total'])) ?></b></div>
            <?= sv_bar(sv_usage_pct($d['used'], $d['total'], $d['free'])) ?>
            <?php endforeach; ?>
            <div class="sv-k"><span>Paket-Updates offen</span><b><?= isset($s['apt_upgradable']) && $s['apt_upgradable'] >= 0 ? (int)$s['apt_upgradable'] . ' (Sicherheitsupdates laufen automatisch)' : '–' ?></b></div>
            <div class="sv-k"><span>HTTPS-Zertifikat</span><b class="<?= $certDays === null ? 'sv-warn' : ($certDays < 14 ? 'sv-bad' : 'sv-ok') ?>"><?= $certDays === null ? 'noch keins' : 'gültig bis ' . e(date('d.m.Y', (int)$cert['until'])) . ' (' . $certDays . ' Tage)' ?></b></div>
            <p class="muted small">Stand: <?= e(date('H:i:s', (int)$s['time'])) ?> · aktualisiert sich jede Minute</p>
        </div>

        <div class="panel"><div class="panel-title"><span>// Dienste</span></div>
            <table class="sv-t">
            <?php foreach ($s['services'] ?? [] as $x): ?>
                <tr><td><?= !empty($x['active']) ? '<span class="sv-ok">●</span>' : '<span class="sv-bad">●</span>' ?> <?= e(SV_LABELS[$x['name']] ?? $x['name']) ?></td>
                    <td class="<?= !empty($x['active']) ? 'sv-ok' : 'sv-bad' ?>"><?= !empty($x['active']) ? 'läuft' : 'aus' ?></td>
                    <td style="text-align:right"><?= $btn('restart:' . $x['name'], '↻', 'Dienst „' . (SV_LABELS[$x['name']] ?? $x['name']) . '“ neu starten?') ?></td></tr>
            <?php endforeach; ?>
            </table>
        </div>

        <div class="panel"><div class="panel-title"><span>// Aktionen</span></div>
            <div class="sv-actions">
                <?php $confirms = ['update' => 'Webseite, Bot, HypeRate und Installer von GitHub aktualisieren? Dienste starten dabei kurz neu.',
                    'update_dienste' => 'Alle Dienste von GitHub aktualisieren – ohne Systempakete (die kommen mit „System-Updates einspielen“)? Dienste starten dabei kurz neu.',
                    'apt_upgrade' => 'Alle verfügbaren System-Updates jetzt einspielen? Das kann einige Minuten dauern.',
                    'reboot' => 'Server in 1 Minute neu starten? Webseite, Bot und alle Dienste sind dann kurz nicht erreichbar.'];
                foreach (SV_ACTIONS as $k => $label) echo $btn($k, $label, $confirms[$k] ?? ''); ?>
            </div>
            <details style="margin-top:8px"><summary class="small">⬆ Nur einen Dienst aktualisieren (ohne Systempakete)</summary>
                <div class="sv-actions" style="margin-top:6px">
                <?php foreach (SV_UPD_DIENSTE as $d) echo $btn('update_dienst', '⬆ ' . $d, 'Dienst „' . $d . '“ aktualisieren? Nur dieser Dienst, keine Systempakete; nicht eingerichtete Dienste werden übersprungen.', $d); ?>
                </div>
            </details>
            <?php if ($pend): ?><p class="sv-warn small" style="margin-top:10px">⏳ Wartet: <?= e(implode(', ', array_map(fn($p) => (string)($p['action'] ?? ''), $pend))) ?> – wird innerhalb einer Minute ausgeführt.</p><?php endif; ?>
            <div class="panel-title" style="margin-top:14px"><span>// Versionen</span></div>
            <table class="sv-t">
            <?php foreach (['webseite' => 'Webseite', 'bot' => 'Discord-Bot', 'hyperate' => 'HypeRate + Live', 'installer' => 'Installer'] as $k => $n): $v = $s['versions'][$k] ?? null; ?>
                <tr><td><?= e($n) ?></td><td><?= $v ? '<code>' . e($v['hash']) . '</code> <span class="muted small">' . e(date('d.m.Y', strtotime($v['date']))) . '</span>' : '–' ?></td></tr>
            <?php endforeach; ?>
            </table>
            <p class="muted small">Auto-Update holt jede Nacht um 04:41 alles von GitHub.</p>
        </div>

        <div class="panel"><div class="panel-title"><span>// Geplante Aufgaben</span></div>
            <table class="sv-t">
            <?php $names = ['aufgaben' => 'Aufgaben der Webseite (5 min)', 'waechter' => 'Wächter (5 min)', 'backup' => 'Backup (täglich, Zeit unter 💾 Backup)', 'update' => 'Auto-Update (04:41)'];
            foreach ($s['cron'] ?? [] as $c): if (strpos($c['name'], 'web-') === 0) continue; ?>
                <tr><td><?= e($names[$c['name']] ?? $c['name']) ?></td><td><?= e($when($c['time'])) ?></td><td class="<?= (int)$c['rc'] === 0 ? 'sv-ok' : 'sv-bad' ?>"><?= (int)$c['rc'] === 0 ? '✔' : '✖ ' . (int)$c['rc'] ?></td></tr>
            <?php endforeach; ?>
            </table>
            <div class="panel-title" style="margin-top:14px"><span>// Backups (/var/backups/ghostnode)</span><?php if (function_exists('bk_tab_visible') && bk_tab_visible()): ?><a class="btn btn-sm" href="admin.php?tab=backup">💾 Alles zu Backups</a><?php endif; ?></div>
            <table class="sv-t">
            <?php foreach (array_slice($s['backups'] ?? [], 0, 8) as $b): ?>
                <tr><td><code><?= e($b['name']) ?></code></td><td><?= $b['size'] ? e(sv_bytes($b['size'])) : 'Ordner' ?></td><td><?= e($when($b['time'])) ?></td></tr>
            <?php endforeach; if (empty($s['backups'])): ?><tr><td class="muted">noch keine</td></tr><?php endif; ?>
            </table>
        </div>
        <?= sv_versionen_card(is_array($s['available_updates'] ?? null) ? $s['available_updates'] : null, isset($s['versions_checked']) ? (int)$s['versions_checked'] : null) ?>
        <?= sv_cloud_card($s['cloud'] ?? null) ?>
        <?= sv_fdroid_card() ?>
        <?= sv_pelican_card($s['pelican'] ?? null, $btn, sv_is_superuser(), (int)(current_user()['id'] ?? 0)) ?>
        <?= sv_plim_card($s['pelican'] ?? null, plim_status(), sv_is_superuser()) ?>
        <?= sv_mastodon_card($s['mastodon'] ?? null, $btn, sv_is_superuser(), (int)(current_user()['id'] ?? 0)) ?>
        <?= sv_docs_card($s['docs'] ?? null, current_user()) ?>
        <?= sv_nextcloud_card($s['nextcloud'] ?? null, current_user()) ?>
        <?= sv_pixelfed_card($s['pixelfed'] ?? null, $btn, current_user()) ?>
        <?= sv_matrix_card($s['matrix'] ?? null, $btn, current_user()) ?>
        <?= sv_matrix_bruecken_card($s['matrix_bruecken'] ?? null, current_user(), !empty($s['matrix']['installed'])) ?>
        <?= sv_darkroom_card(current_user()) ?>
        <?= sv_chat18_card(current_user(), !empty($s['matrix']['installed'])) ?>
        <?php $mstats = null; try { require_once APP_ROOT . '/inc/modules/inbox.php'; $mstats = !empty($s['mail']['on']) ? mail_stats() : null; } catch (Throwable $e) { $mstats = null; } ?>
        <?= sv_mail_card($s['mail'] ?? null, $btn, $mstats) ?>
        <?= sv_su_card() ?>
        <?= sv_vpn_card(current_user()) ?>
        <?= sv_fg_card() ?>
        <?= sv_upd_card() ?>
        <?= sv_fw_card($s['firewall'] ?? null, sv_can_act() ? $btn : null, sv_is_superuser(), sv_needs_code('fw_open')) ?>
        <?= sv_procs_panel() ?>
    </div>
    <?= sv_nextcloud_tools($s['nextcloud'] ?? null, current_user(), $res) ?>
    <script src="assets/js/sv-procs.js?v=<?= (int)@filemtime(APP_ROOT . '/assets/js/sv-procs.js') ?>"></script>
    <script src="assets/js/sv-fw.js?v=<?= (int)@filemtime(APP_ROOT . '/assets/js/sv-fw.js') ?>"></script>

    <?php $ssh = $s['ssh'] ?? null; ?>
    <div class="sv-grid" style="margin-top:12px">
        <div class="panel"><div class="panel-title"><span>// SSH-Zugang</span><?php if ($ssh && empty($ssh['error'])): ?><span class="<?= !empty($ssh['active']) ? 'sv-ok' : 'sv-bad' ?>"><?= !empty($ssh['active']) ? '● läuft' : '● aus' ?></span><?php endif; ?></div>
            <?php if (!$ssh || !empty($ssh['error'])): ?><p class="muted">Noch keine SSH-Angaben – nach dem nächsten Update des Servers verfügbar.</p><?php else: ?>
            <div class="sv-k"><span>Port</span><b><?= e($ssh['port'] ?: '22') ?></b></div>
            <div class="sv-k"><span>Anmeldung als root</span><b><?= e(['yes' => 'erlaubt', 'prohibit-password' => 'nur mit Schlüssel', 'without-password' => 'nur mit Schlüssel', 'no' => 'aus'][$ssh['root']] ?? ($ssh['root'] ?: '?')) ?></b></div>
            <div class="sv-k"><span>Passwort-Login</span><b class="<?= $ssh['password'] === 'no' ? 'sv-ok' : 'sv-warn' ?>"><?= $ssh['password'] === 'no' ? 'aus (nur Schlüssel) ✔' : 'an' ?></b></div>
            <div class="sv-k"><span>Fehlversuche (24 h)</span><b class="<?= (int)($ssh['failed_24h'] ?? 0) > 50 ? 'sv-warn' : '' ?>"><?= $ssh['failed_24h'] === null ? '–' : (int)$ssh['failed_24h'] ?></b></div>
            <div class="sv-actions" style="margin:10px 0">
                <?= $ssh['password'] === 'no' ? $btn('ssh_password', '🔓 Passwort-Login wieder erlauben', 'Passwort-Login per SSH wieder erlauben?', 'on')
                    : $btn('ssh_password', '🔐 Passwort-Login abschalten (nur Schlüssel)', 'Passwort-Login abschalten? Danach geht SSH nur noch mit einem hinterlegten Schlüssel. Vorher prüfen, dass dein Schlüssel funktioniert!', 'off') ?>
            </div>
            <p class="muted small">Tipp: mit Schlüssel anmelden und den Passwort-Login abschalten – das stoppt die meisten Angriffe. Notfall-Zugang zur Webseite: <code>ghostnode-root.sh login …</code></p>
            <?php endif; ?>
        </div>

        <div class="panel"><div class="panel-title"><span>// SSH-Schlüssel (root)</span></div>
            <?php if ($ssh && empty($ssh['error'])): ?>
            <table class="sv-t">
            <?php foreach ($ssh['keys'] ?? [] as $k): ?>
                <tr><td><b><?= e($k['comment'] ?: 'ohne Namen') ?></b><br><code class="small" style="word-break:break-all"><?= e($k['type'] . ' ' . $k['fp']) ?></code></td>
                    <td style="text-align:right"><?= $btn('ssh_key_del', '✕', 'Diesen SSH-Schlüssel entfernen? Wer ihn benutzt, kommt danach nicht mehr per SSH rein.', $k['fp']) ?></td></tr>
            <?php endforeach; if (empty($ssh['keys'])): ?><tr><td class="muted">Noch kein Schlüssel hinterlegt.</td></tr><?php endif; ?>
            </table>
            <form method="POST" style="margin-top:10px"><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_do"><input type="hidden" name="do" value="ssh_key_add">
                <label class="field" for="sv-key">Öffentlichen Schlüssel hinzufügen (Inhalt von <code>id_ed25519.pub</code>)</label>
                <textarea id="sv-key" name="arg" rows="3" placeholder="ssh-ed25519 AAAA… dein-pc" style="width:100%;font-family:monospace;font-size:.78rem"></textarea>
                <button class="btn btn-sm" style="margin-top:6px"<?= sv_is_superuser() ? '' : ' disabled title="Nur RootAdmins"' ?>>＋ Schlüssel hinzufügen</button> <span class="muted small">nur RootAdmins</span></form>
            <p class="muted small">Schlüssel erzeugen (Windows/Mac/Linux): <code>ssh-keygen -t ed25519</code> – dann den Inhalt der <b>.pub</b>-Datei einfügen. Den privaten Schlüssel nie hier eintragen.</p>
            <p class="muted small">🔑 Mit Sicherheitsschlüssel (Stick, z. B. YubiKey): Stick einstecken und <code>ssh-keygen -t ed25519-sk</code> (ältere Sticks: <code>ssh-keygen -t ecdsa-sk</code>; mit <code>-O resident</code> liegt der Schlüssel auf dem Stick) – dann die <b>.pub</b>-Datei (beginnt mit <code>sk-ssh-ed25519@openssh.com</code>) einfügen. Bei jeder SSH-Anmeldung den Stick berühren.</p>
            <?php else: ?><p class="muted">Nach dem nächsten Update des Servers verfügbar.</p><?php endif; ?>
        </div>

        <div class="panel"><div class="panel-title"><span>// Gesperrte IPs (fail2ban)</span></div>
            <?php $f2b = $s['f2b'] ?? []; if (!$f2b): ?><p class="muted">fail2ban meldet nichts.</p><?php endif; ?>
            <?php foreach ($f2b as $j): ?>
                <div class="sv-k"><span><?= e($j['jail']) ?></span><b><?= count($j['banned']) ?> gesperrt · <?= (int)$j['total'] ?> insgesamt</b></div>
                <?php foreach ($j['banned'] as $ip): ?><div class="sv-k" style="padding-left:12px"><code><?= e($ip) ?></code><?= $btn('f2b_unban', 'entsperren', 'IP ' . $ip . ' entsperren?', $ip) ?></div><?php endforeach; ?>
            <?php endforeach; ?>
            <div class="panel-title" style="margin-top:14px"><span>// Firewall (ufw)</span></div>
            <div class="sv-log" style="max-height:180px"><?= e(implode("\n", $s['ufw'] ?? [])) ?: 'keine Angaben' ?></div>
        </div>

        <div class="panel"><div class="panel-title"><span>// Protokolle ansehen</span></div>
            <p class="muted small">Die letzten 80 Zeilen eines Dienstes – erscheinen unten bei „Aufträge“.</p>
            <div class="sv-actions"><?php foreach ($s['services'] ?? [] as $x) echo $btn('logs', '📜 ' . (SV_LABELS[$x['name']] ?? $x['name']), '', $x['name']); ?></div>
            <div class="panel-title" style="margin-top:14px"><span>// Letzte SSH-Anmeldungen</span></div>
            <div class="sv-log" style="max-height:200px"><?= e(implode("\n", $ssh['logins'] ?? [])) ?: 'keine Angaben' ?></div>
        </div>
    </div>

    <div class="panel" style="margin-top:12px"><div class="panel-title"><span>// Aufträge aus dem Admin-Panel</span></div>
        <?php if (!$res): ?><p class="muted">Noch keine.</p><?php endif; ?>
        <?php foreach ($res as $r): $st = (string)($r['state'] ?? ''); ?>
            <details<?= $st === 'läuft' ? ' open' : '' ?>><summary><b class="<?= $st === 'ok' ? 'sv-ok' : ($st === 'läuft' ? 'sv-warn' : 'sv-bad') ?>"><?= $st === 'ok' ? '✔' : ($st === 'läuft' ? '⏳' : '✖') ?></b>
                <?= e((string)($r['action'] ?? '')) ?><?= !empty($r['arg']) ? ' ' . e((string)$r['arg']) : '' ?> · <?= e($when($r['started'] ?? 0)) ?> · von <?= e((string)($r['by'] ?? '')) ?><?= isset($r['finished']) ? ' · ' . ((int)$r['finished'] - (int)$r['started']) . ' s' : '' ?></summary>
                <?php if (!empty($r['out'])): ?><div class="sv-log"><?= e((string)$r['out']) ?></div><?php endif; ?></details>
        <?php endforeach; ?>
    </div>

    <div class="panel" style="margin-top:12px"><div class="panel-title"><span>// Protokoll (/var/log/ghostnode-cron.log)</span></div>
        <div class="sv-log"><?= e(implode("\n", $s['cronlog'] ?? [])) ?: 'leer' ?></div>
    </div>
    <?php if ($pend || array_filter($res, fn($r) => ($r['state'] ?? '') === 'läuft') || sv_fg_waiting()): ?><script>setTimeout(() => location.reload(), 15000);</script><?php endif; ?>
    <?php
}
