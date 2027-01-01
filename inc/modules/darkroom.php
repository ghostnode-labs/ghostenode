<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 GhostNode Darkroom – das Tor vor der zweiten Pixelfed-Instanz auf darkroom.<domain> (18+). Eigene Umsetzung.
 *
 * Grundsatz: JEDE Anfrage an darkroom.<domain> (Seiten, API, OAuth, Medien unter storage/, Profilbilder, RSS, .well-known, ActivityPub)
 * prüft nginx mit auth_request gegen dieses Tor (tools/darkroom-tor.php, läuft im PHP-Pool der Webseite). Das Tor schützt auch ein
 * unverändertes Pixelfed – „Mit GhostID anmelden“ in Pixelfed (OIDC-App „darkroom“, Recht darkroom.access) ist nur die zweite Schicht.
 *
 * Ablauf (das Sitzungs-Cookie der Webseite gilt nur für <domain> – darkroom.<domain> bekommt es nie):
 *   1. darkroom.<domain>/… ohne gültige Tor-Sitzung → nginx 401 → „start“ → 302 https://<domain>/darkroom-gate.php?r=<Pfad>
 *   2. darkroom-gate.php (Webseite): angemeldet? Sicherheitsstufe dieser Anmeldung erfüllt? dr_issue_reason() = Recht darkroom.access (nur bei
 *      Sperre „hart“, siehe DR_SPERREN) +
 *      Verified 18+ (botsso_verified18: Nexus-Verifizierung, NSFW-Schalter, Ein-Klick-Privat, Not-Aus) + kein Not-Aus, keine Wartung, aktiv,
 *      nicht gebannt, nicht abgelaufen → Einlass-Ticket: zufällige Nonce (serverseitig gespeichert mit Konto, Sitzung der Webseite,
 *      Rücksprung, Host), höchstens DR_TICKET_TTL s gültig, nur einmal einlösbar, HMAC-SHA256 über {v, n, h, e} mit dem Schlüssel aus
 *      /etc/ghostnode/darkroom-tor.env (nie in Git, Datenbank, Protokoll oder argv). Im Link steht nur das Ticket – keine Kontodaten.
 *      Seit 2026-12-12: Ticket an den Browser gebunden (DR_BIND_COOKIE, siehe dort) – ein weitergegebener Einlass-Link hilft niemandem.
 *   3. 303 https://darkroom.<domain>/_gn_tor/einlass?t=<Ticket> → Ticket prüfen (Signatur, Host, Ablauf, Bindung) und atomar verbrauchen
 *      (DELETE … rowCount = 1), Konto sofort voll neu prüfen, dann eigene Sitzung: Cookie „__Host-gn-darkroom“ (HttpOnly, Secure,
 *      SameSite=Lax, Pfad /, ohne Domain) mit 32 Zufalls-Bytes; in der Datenbank steht nur der SHA-256-Wert. Rücksprung nur auf einen
 *      Pfad dieses Hosts (dr_clean_return).
 *   4. jede Anfrage: „pruefen“ → Sitzung da? Leerlauf ≤ DR_IDLE (gleitend), Gesamtdauer ≤ DR_MAX, Not-Aus/Wartung JEDES Mal, alle DR_RECHECK s
 *      volle Prüfung des Kontos (wie 2. plus: Sitzung der Webseite noch da, session_version unverändert). Abmelden auf der Webseite,
 *      „überall abmelden“, Passwortwechsel beenden die Tor-Sitzungen sofort (auth_logout / user_bump_sessions).
 * Fail closed: fehlt die Einstellung, ist der Schlüssel unsicher, ist die Datenbank weg oder wirft irgendetwas → kein Zugang.
 */

require_once __DIR__ . '/../core/pageicons.php';
const DR_PERM = 'darkroom.access';
const DR_IMG = 'z1';
foreach (['@darkroom', 'zs:darkroom', 'GhostStrip'] as $drK) gn_img_register($drK, DR_IMG);
unset($drK);
/**
 * 🔞 Sperre (Besitzerin 2026-12-13): wer außer den Pflichten (angemeldet, Verified 18+ mit eigenem NSFW-Schalter, Zwei-Faktor, aktiv, nicht
 * gebannt/abgelaufen, kein Not-Aus/Wartung) noch das Recht darkroom.access braucht.
 *   hart   (Standard, auch bei fehlender/unbekannter Einstellung) – zusätzlich Recht darkroom.access (vergibt nur die Besitzerin)
 *   weich  ohne das Recht – alles andere bleibt Pflicht; Verified 18+ fällt NIE weg
 * Gespeichert als Webseiten-Einstellung „darkroom_sperre“: gesetzt von „ghostnode darkroom install|update --sperre=…“ (tools/darkroom-oidc.php
 * sperre) oder von der Besitzerin in der Zentrale (inc/admin/darkroom_card.php). Gilt überall gleich: Tor (Einlass + Neu-Prüfung alle 2 min),
 * OIDC-App „darkroom“, Link auf der Webseite, Abgleich + Darkroom-Admin (dr_deny_reason ist die eine Stelle).
 */
const DR_SPERREN = ['hart', 'weich'];
const DR_SPERRE_SETTING = 'darkroom_sperre';
const DR_TICKET_TTL = 60;          // Einlass-Ticket: höchstens 60 s, nur einmal
const DR_IDLE = 900;               // Tor-Sitzung: 15 min ohne Anfrage → neu über die Webseite
const DR_MAX = 43200;              // Tor-Sitzung: spätestens nach 12 h neu über die Webseite
const DR_RECHECK = 120;            // volle Prüfung des Kontos spätestens alle 2 min (Recht, Verified 18+, Bann, Sitzung der Webseite …)
const DR_SEEN_STEP = 30;           // „zuletzt gesehen“ höchstens alle 30 s schreiben (Leerlauf gleitet trotzdem)
const DR_COOKIE = '__Host-gn-darkroom';
const DR_SIG_CONTEXT = 'gn-darkroom-tor-v1|';
/**
 * Bindung des Einlass-Tickets an DEN Browser, der den Darkroom geöffnet hat (Leitung 2026-12-12): „start“ auf darkroom.<domain> setzt dieses
 * kurzlebige Cookie (32 Zufalls-Bytes) und gibt der Webseite nur seinen Hash mit (?b=…); der Hash steht signiert im Ticket, der Einlass
 * vergleicht ihn mit dem Cookie (hash_equals) und löscht das Cookie. Ein weitergegebener Einlass-Link geht so in keinem anderen Browser.
 */
const DR_BIND_COOKIE = '__Host-gn-darkroom-bind';
const DR_BIND_TTL = 600;           // 10 min für Anmeldung + Zwei-Faktor auf der Webseite

/** Pfad der Einstellung (Tests: Umgebung GN_DARKROOM_CONF – setzt nur root bzw. der Test, nie ein Besucher) */
function dr_conf_file(): string {
    $f = getenv('GN_DARKROOM_CONF');
    return is_string($f) && $f !== '' ? $f : '/etc/ghostnode/darkroom-tor.env';
}

/**
 * Einstellung aus darkroom-tor.env (Format VAR='wert' wie save_kv im Root-Script): DR_HOST, DR_SITE, DR_KEY.
 * null = nicht eingerichtet oder unsicher (für Andere lesbar/schreibbar, Schlüssel zu kurz) → das Tor lässt niemanden durch.
 */
function dr_conf(bool $fresh = false): ?array {
    static $cache = [];
    $f = dr_conf_file();
    if (!$fresh && array_key_exists($f, $cache)) return $cache[$f];
    clearstatcache(true, $f);
    if (!@is_file($f) || is_link($f) || !@is_readable($f)) return $cache[$f] = null;
    $mode = @fileperms($f);
    if ($mode === false || ($mode & 0007)) return $cache[$f] = null;   // für Andere lesbar/schreibbar → Schlüssel gilt als verbrannt
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line) {
        if (preg_match("/^(DR_[A-Z_]+)='([^'\\n]*)'$/", trim($line), $m)) $c[$m[1]] = $m[2];
    }
    $host = strtolower($c['DR_HOST'] ?? '');
    $site = rtrim(strtolower($c['DR_SITE'] ?? ''), '/');
    $key = $c['DR_KEY'] ?? '';
    $ok = preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) && strlen($host) <= 200
        && preg_match('#^https://([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$#', $site) && $site !== 'https://' . $host
        && preg_match('/^[A-Za-z0-9]{48,256}$/', $key);
    return $cache[$f] = $ok ? ['host' => $host, 'site' => $site, 'key' => $key] : null;
}

/** eigene Tabellen (additiv, SQLite + MySQL, einmal angelegt) */
function dr_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('darkroom_schema', '0') !== '1' || !in_array('dr_sessions', db_tables($db), true)) {
        $db->exec("CREATE TABLE IF NOT EXISTS dr_tickets (nonce TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', ret TEXT NOT NULL DEFAULT '/',
            host TEXT NOT NULL DEFAULT '', expires INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS dr_sessions (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', sv INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL DEFAULT 0, seen INTEGER NOT NULL DEFAULT 0, checked INTEGER NOT NULL DEFAULT 0)");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_dr_sessions_user ON dr_sessions (user_id)');
        set_setting('darkroom_schema', '1');
    }
    $done = true;
}

function dr_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function dr_b64u_dec(string $s): string { $r = base64_decode(strtr($s, '-_', '+/'), true); return $r === false ? '' : $r; }

// ---------------------------------------------------------------- Entscheidung (eine Stelle für Tor, Abgleich und OIDC)

/** wirksame Sperre: „weich“ nur, wenn genau so gespeichert – alles andere (leer, unbekannt, Fehler) ist „hart“ (fail closed) */
function dr_sperre(): string {
    try { return setting(DR_SPERRE_SETTING, 'hart') === 'weich' ? 'weich' : 'hart'; } catch (Throwable $e) { return 'hart'; }
}
/** Braucht der Darkroom gerade das Recht darkroom.access? (Sperre hart) */
function dr_perm_needed(): bool { return dr_sperre() !== 'weich'; }

/**
 * Sperre umschalten (Root-Script über tools/darkroom-oidc.php oder die Besitzerin in der Zentrale – die Prüfung der Person macht der Aufrufer).
 * Alle Tor-Sitzungen werden zur sofortigen Neu-Prüfung markiert (checked = 0): weich → hart beendet bei der nächsten Anfrage jede Sitzung
 * ohne Recht; hart → weich beendet nichts. Audit-Log (security). → true = geändert
 */
function dr_sperre_set(string $mode, ?array $actor, string $via): bool {
    if (!in_array($mode, DR_SPERREN, true)) throw new InvalidArgumentException('Sperre: nur „hart“ oder „weich“.');
    $old = dr_sperre();
    $stored = setting(DR_SPERRE_SETTING, '');
    if ($old === $mode && $stored === $mode) return false;
    set_setting(DR_SPERRE_SETTING, $mode);
    try { if (setting('darkroom_schema', '0') === '1') site_db()->exec('UPDATE dr_sessions SET checked = 0'); } catch (Throwable $e) { error_log('darkroom: Neu-Prüfung nicht markiert – ' . $e->getMessage()); }
    audit('Darkroom: Sperre ' . $old . ' → ' . $mode, $via . ($mode === 'weich' ? ' – ohne Recht „🔞 Darkroom“, Verified 18+ + Zwei-Faktor bleiben Pflicht' : ' – nur mit Recht „🔞 Darkroom“; Sitzungen ohne Recht enden bei der nächsten Anfrage'), 'security', $actor);
    return $old !== $mode;
}

/**
 * Registrierung im Darkroom, wie sie WIRKT (Besitzerin 2026-12-13): „offen“ nur bei Sperre weich – bei hart wird „offen“ zu „pruefung“
 * (der gespeicherte Wunsch bleibt); ohne Mailversand nach außen immer „aus“. Gleiche Regel wie pxf_reg im Root-Script (68-darkroom.sh).
 */
function dr_reg_effective(string $stored, string $sperre, bool $mail): string {
    if (!in_array($stored, ['pruefung', 'offen'], true) || !$mail) return 'aus';
    return $stored === 'offen' && $sperre !== 'weich' ? 'pruefung' : $stored;
}

/** aktiver GhostNode-Bann – Fehler beim Lesen zählt als gebannt (fail closed) */
function dr_banned(int $uid): bool {
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { error_log('darkroom: Bann nicht lesbar – ' . $e->getMessage()); return true; }
}

/**
 * Darf dieses Konto JETZT in den Darkroom? '' = ja, sonst Grund (Schlüssel für dr_reason_text).
 * $sync = true: für den Konto-Abgleich in Pixelfed – Not-Aus und Wartung zählen dort nicht (die schalten die ganze Instanz ab, Wache),
 * sonst würde ein Not-Aus alle Konten in Pixelfed sperren. Verified 18+ prüft immer botsso_verified18 (die eine 18+-Prüfung der Webseite).
 */
function dr_deny_reason(?array $u, bool $sync = false): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        if (!empty($u['preview'])) return 'vorschau';
        if (isset($u['active']) && !(int)$u['active']) return 'gesperrt';
        if (user_expired($u)) return 'abgelaufen';
        if (dr_banned((int)$u['id'])) return 'gebannt';
        require_once __DIR__ . '/nexusacct.php';
        if (!$sync && setting('maintenance', '0') === '1') return 'wartung';
        if (!$sync && nx_panic_on()) return 'panik';
        if (dr_perm_needed()) {   // Sperre hart: Recht darkroom.access; weich: ohne – Verified 18+ unten gilt IMMER
            $perms = isset($u['permissions']) ? (array)$u['permissions'] : roles_user_permissions((int)$u['id']);
            if (!in_array(DR_PERM, $perms, true)) return 'recht';
        }
        require_once __DIR__ . '/botsso.php';
        if (!botsso_verified18($u, $sync)) return 'alter';
        return '';
    } catch (Throwable $e) {
        error_log('darkroom: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/**
 * Link „🔞 Darkroom“ für das Menü und die 18+-Startseite: nur, wenn das Tor diese Person JETZT einlassen würde (dr_deny_reason: Recht
 * darkroom.access nur bei Sperre hart, Verified 18+ mit eigenem NSFW-Schalter, kein Not-Aus/Wartung, nicht gesperrt/gebannt/abgelaufen) UND der Darkroom
 * eingerichtet ist (Adresse der OIDC-App „darkroom“, sitenav_service_urls). Sonst '' – dann erscheint nichts davon im HTML.
 * Ohne das Recht wird gar nichts weiter geprüft (Menü auf jeder Seite: keine Abfragen für alle anderen).
 */
function dr_link_url(?array $u): string {
    try {
        if (!$u || empty($u['id']) || !empty($u['preview'])) return '';
        if (dr_perm_needed()) {   // Sperre hart: ohne Recht keine weiteren Abfragen
            $perms = isset($u['permissions']) ? (array)$u['permissions'] : roles_user_permissions((int)$u['id']);
            if (!in_array(DR_PERM, $perms, true)) return '';
        }
        if (!function_exists('sitenav_service_urls')) require_once __DIR__ . '/../core/sitenav.php';
        $url = (string)(sitenav_service_urls()['darkroom'] ?? '');
        if (!preg_match('#^https://[a-z0-9.-]+/$#', $url)) return '';   // Darkroom nicht eingerichtet: keine 18+-Abfragen (Sperre weich, jede Seite)
        return dr_deny_reason($u) === '' ? $url : '';
    } catch (Throwable $e) {
        error_log('darkroom: Link-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return '';
    }
}

/**
 * Prüfung beim Ausstellen eines Tickets (Webseite, mit der laufenden Anmeldung): dr_deny_reason + Passwortwechsel fällig + Sicherheitsstufe
 * DIESER Anmeldung (sec_session_ok wie bei den Dienst-Apps mit eigenem Recht) + Zwei-Faktor, falls die Webseite ihn für Apps verlangt.
 */
function dr_issue_reason(?array $u): string {
    $r = dr_deny_reason($u);
    if ($r !== '') return $r;
    try {
        if (!empty($u['must_change_pw'])) return 'passwort';
        $full = user_load((int)$u['id']) ?: $u;
        if (function_exists('sec_session_ok') && !sec_session_ok($full)) return 'sicherheit';
        if (($z = dr_2fa_reason($full, true)) !== '') return $z;   // Zwei-Faktor IMMER (unabhängig von oidc_require_2fa)
        if (current_session_id() === '') return 'login';
        return '';
    } catch (Throwable $e) {
        error_log('darkroom: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/**
 * 🔞 Zwei-Faktor ist für den Darkroom IMMER Pflicht (Leitung 2026-12-12, wie phpMyAdmin) – unabhängig von „oidc_require_2fa“.
 * 'zweifaktor' = Konto hat keinen zweiten Faktor (Authenticator-App, Passkey, Sicherheitsschlüssel);
 * mit $session = true zusätzlich 'zweifaktor_anmeldung' = DIESE Anmeldung der Webseite lief ohne zweiten Faktor (oder ist eine alte Sitzung
 * ohne Angabe der Faktoren). Ein Wiederherstellungscode zählt als zweiter Faktor (wie bei der Anmeldung selbst). Fehler → 'fehler'.
 */
function dr_2fa_reason(array $u, bool $session = false): string {
    try {
        if (!function_exists('user_has_2fa')) require_once dirname(__DIR__) . '/core/webauthn.php';
        if (!user_has_2fa($u)) return 'zweifaktor';
        if (!$session) return '';
        if ((int)($_SESSION['auth']['uid'] ?? 0) !== (int)($u['id'] ?? -1)) return 'zweifaktor_anmeldung';
        $f = $_SESSION['auth']['factors'] ?? null;
        if (!is_array($f)) return 'zweifaktor_anmeldung';
        $rec = function_exists('twofa_rec_counts') ? twofa_rec_counts($u) : !empty($_SESSION['auth']['rec']);
        return (sec_done_types($f) || $rec) ? '' : 'zweifaktor_anmeldung';
    } catch (Throwable $e) {
        error_log('darkroom: Zwei-Faktor-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}
/** Adresse der Zwei-Faktor-Einrichtung auf der Webseite (relativ zur Webseite) */
const DR_2FA_SETUP = 'admin.php?tab=account#tfa';

/** deutsche Erklärung je Grund */
function dr_reason_text(string $why): string {
    return [
        'login' => 'Bitte zuerst auf der Webseite anmelden.',
        'vorschau' => 'Nicht während „Ansicht als Rolle“ – erst die Vorschau beenden.',
        'gesperrt' => 'Dein Konto ist gesperrt.',
        'abgelaufen' => 'Dein Konto ist abgelaufen.',
        'gebannt' => 'Für dein Konto gilt ein Bann.',
        'wartung' => 'Die Webseite ist gerade in Wartung – der Darkroom ist so lange geschlossen.',
        'panik' => 'Der Not-Aus der Webseite ist aktiv – alle 🔞-Bereiche sind geschlossen.',
        'recht' => 'Deinem Konto fehlt das Recht „🔞 Darkroom“ (vergibt nur die Besitzerin).',
        'besitzerin' => 'Die Sperre des Darkrooms schaltet nur die Besitzerin um.',
        'alter' => 'Nur mit „Verified 18+“ und eingeschaltetem NSFW-Schalter (Mein Bereich → 18+). Rollen oder Rechte allein reichen nie.',
        'passwort' => 'Bitte zuerst dein Passwort ändern.',
        'sicherheit' => 'Deine Sicherheitsstufe verlangt eine Anmeldung mit allen Faktoren – bitte auf der Webseite abmelden und mit allen Faktoren neu anmelden.',
        'zweifaktor' => 'Der Darkroom geht nur mit Zwei-Faktor-Anmeldung. Richte sie unter „Mein Konto → Zwei-Faktor“ ein (Authenticator-App, Passkey oder Sicherheitsschlüssel) und öffne den Darkroom dann noch einmal.',
        'zweifaktor_anmeldung' => 'Diese Anmeldung lief ohne zweiten Faktor. Bitte abmelden und mit 2FA neu anmelden – oder mit Passkey neu anmelden.',
        'aus' => 'Der Darkroom ist auf diesem Server nicht eingerichtet.',
        'abgemeldet' => 'Deine Anmeldung auf der Webseite ist beendet.',
        'fehler' => 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.',
    ][$why] ?? 'Kein Zugang.';
}

// ---------------------------------------------------------------- Datenschutz-Angaben (daten18.php)

/**
 * Karte „welche Daten, wozu, wie lange, wie löschen“ für daten18.php. Gleiches Tor wie der Link zum Dienst (dr_link_url): für alle anderen ''
 * – nichts davon im HTML. data-no-i18n: die Texte gehören nie ins öffentliche Wörterbuch (site-dict.js). Jede Angabe steht so im Code
 * (dieses Modul, inc/modules/oidc.php, inc/modules/strip.php, server/module/68-darkroom.sh) – bei Änderungen dort hier mitziehen.
 */
function dr_daten18_card(?array $u): string {
    if (dr_link_url($u) === '') return '';
    return '<section class="a94-card sz-xl" id="darkroom" data-no-i18n><h2>🔞 Darkroom: deine Daten dort</h2><ul class="a94-list">'
        . '<li><b>Zweck:</b> ein eigener 18+-Bilderdienst auf unserem Server, getrennt von der übrigen Webseite und ohne Föderation mit anderen Servern.</li>'
        . '<li><b>Konto:</b> entsteht bei der Anmeldung mit GhostID: Konto-Nummer, Name, Benutzername, Profilbild und deine interne Postfach-Adresse.</li>'
        . '<li><b>Inhalte:</b> was du dort hochlädst und schreibst. Diese Angaben können dein Sexualleben betreffen (Art. 9 DSGVO); du entscheidest selbst, was du einstellst.</li>'
        . '<li><b>Zugang:</b> ein Einlass-Ticket (einmalig, höchstens ' . DR_TICKET_TTL . ' Sekunden) und eine Sitzung (gespeichert: Prüfsumme des Cookies, Konto, Sitzung der Webseite, Zeitpunkte). Sie endet nach ' . (int)(DR_IDLE / 60) . ' Minuten ohne Aktivität, spätestens nach ' . (int)(DR_MAX / 3600) . ' Stunden; Reste werden beim Aufräumen gelöscht.</li>'
        . '<li><b>Server-Protokoll:</b> IP-Adresse, Zeitpunkt, aufgerufene Adresse und Browser-Kennung, in einer eigenen Datei auf unserem Server; Löschung wie bei den <a href="datenschutz.php#sicherung">Protokollen der Webseite</a>.</li>'
        . '<li><b>E-Mails:</b> nur zur Bestätigung, falls dort eine eigene Registrierung eingeschaltet ist.</li>'
        . '<li><b>GhostStrip (nur mit deiner Freigabe, Standard aus):</b> deine öffentlichen Beiträge mit Bildern, Anzeigename, Benutzername, Text und Zeit erscheinen auch im 18+-Bereich der Webseite und über den GhostNode-Bot im 18+-Discord (Discord: US-Anbieter, CLOUD Act). Freigabe zurücknehmen wirkt beim nächsten Abruf.</li>'
        . '<li><b>Speicherdauer:</b> Konto und Inhalte, bis sie gelöscht werden. Ohne Zugang (z. B. abgelaufene Altersbestätigung, Bann) wird das Konto dort gesperrt, nicht gelöscht. Sicherungen nur verschlüsselt; die tägliche Server-Sicherung wird nach 14 Tagen gelöscht (Voreinstellung).</li>'
        . '<li><b>Löschen:</b> eigene Beiträge löschst du im Dienst selbst. Löschst du dein GhostNode-Konto, wird auch dein Konto hier samt Bildern und Texten zur Löschung vorgemerkt, wie bei den anderen Diensten: nach einer Bedenkzeit und sobald das Team es freigegeben hat; bis dahin ist es gesperrt. Der Benutzername bleibt hier reserviert. Achtung: „Alle 18+-Daten löschen“ auf dieser Seite entfernt die Daten dort <b>nicht</b>. Nur dieses Konto löschen: <a href="datenschutz.php#verantwortlicher">Datenschutz-Kontakt</a>.</li>'
        . '</ul></section>';
}

// ---------------------------------------------------------------- Rücksprung (nur Pfade auf darkroom.<domain>)

/** Pfad + Abfrage dieses Hosts oder „/“ – nie eine andere Adresse (kein offener Redirect), nie die Tor-Pfade selbst */
function dr_clean_return(string $r): string {
    if ($r === '' || strlen($r) > 2000) return '/';
    if ($r[0] !== '/' || (strlen($r) > 1 && ($r[1] === '/' || $r[1] === '\\'))) return '/';
    if (preg_match('/[\x00-\x20\x7f\\\\]/', $r)) return '/';
    if (preg_match('#^/+_gn_tor(/|$)#i', $r)) return '/';
    $p = parse_url('https://x.invalid' . $r);
    if (!is_array($p) || ($p['host'] ?? '') !== 'x.invalid' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '/';
    return $r;
}

// ---------------------------------------------------------------- Einlass-Ticket (Webseite → darkroom.<domain>)

function dr_sign(string $payload, string $key): string { return dr_b64u(hash_hmac('sha256', DR_SIG_CONTEXT . $payload, $key, true)); }

/** Bindungs-Wert prüfen (Cookie-Wert bzw. dessen Hash: je 43 Zeichen base64url) */
function dr_bind_ok(string $v): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $v); }
/** Hash des Bindungs-Cookies (nur der steht im Link und im Ticket) */
function dr_bind_hash(string $raw): string { return dr_b64u(hash('sha256', 'gn-darkroom-bind|' . $raw, true)); }
/** Set-Cookie-Kopf des Bindungs-Cookies ('' = löschen) */
function dr_bind_cookie_header(string $raw): string {
    return DR_BIND_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . DR_BIND_TTL) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}

/** Ticket ausstellen (nur nach dr_issue_reason() === '') → „<payload>.<signatur>“; $bind = Hash des Bindungs-Cookies (Pflicht) */
function dr_ticket_issue(array $u, string $wsid, string $ret, array $c, string $bind, ?int $now = null): string {
    $now = $now ?? time();
    if (!preg_match('/^[0-9a-f]{16,64}$/', $wsid)) throw new InvalidArgumentException('Keine gültige Sitzung der Webseite.');
    if (!dr_bind_ok($bind)) throw new InvalidArgumentException('Keine Browser-Bindung.');
    dr_schema();
    $db = site_db();
    if (random_int(1, 20) === 1) $db->prepare('DELETE FROM dr_tickets WHERE expires < ?')->execute([$now - 300]);
    $nonce = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO dr_tickets (nonce, user_id, wsid, ret, host, expires) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([$nonce, (int)$u['id'], $wsid, dr_clean_return($ret), $c['host'], $now + DR_TICKET_TTL]);
    $p = dr_b64u(json_encode(['v' => 1, 'n' => $nonce, 'h' => $c['host'], 'e' => $now + DR_TICKET_TTL, 'b' => $bind], JSON_UNESCAPED_SLASHES));
    return $p . '.' . dr_sign($p, $c['key']);
}

/**
 * Ticket prüfen und verbrauchen → Ticket-Zeile (user_id, wsid, ret) oder null. Signatur, Version, Host (Einstellung UND Anfrage), Ablauf,
 * Nonce: genau ein DELETE gewinnt (rowCount = 1) – ein zweites Einlösen (auch gleichzeitig) scheitert.
 */
function dr_ticket_redeem(string $tok, string $reqHost, array $c, string $bindRaw, ?int $now = null): ?array {
    $now = $now ?? time();
    if (!preg_match('/^([A-Za-z0-9_-]{20,400})\.([A-Za-z0-9_-]{43})$/', $tok, $m)) return null;
    if (!hash_equals(dr_sign($m[1], $c['key']), $m[2])) return null;
    $d = json_decode(dr_b64u_dec($m[1]), true);
    if (!is_array($d) || ($d['v'] ?? 0) !== 1 || !is_string($d['n'] ?? null) || !preg_match('/^[0-9a-f]{32}$/', $d['n'])) return null;
    if (!is_string($d['h'] ?? null) || !hash_equals($c['host'], $d['h']) || strtolower($reqHost) !== $c['host']) return null;
    $e = $d['e'] ?? null;
    if (!is_int($e) || $e < $now || $e > $now + DR_TICKET_TTL) return null;
    // Browser-Bindung: nur der Browser mit dem passenden Cookie (vor dem Verbrauchen – ein fremder Versuch verbrennt das Ticket nicht)
    if (!is_string($d['b'] ?? null) || !dr_bind_ok($d['b']) || !dr_bind_ok($bindRaw) || !hash_equals($d['b'], dr_bind_hash($bindRaw))) return null;
    dr_schema();
    $db = site_db();
    $st = $db->prepare('SELECT nonce, user_id, wsid, ret, host, expires FROM dr_tickets WHERE nonce = ?');
    $st->execute([$d['n']]);
    $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row || (int)$row['expires'] < $now || !hash_equals($c['host'], (string)$row['host']) || (int)$row['user_id'] <= 0) return null;
    $del = $db->prepare('DELETE FROM dr_tickets WHERE nonce = ?');
    $del->execute([$d['n']]);
    if ($del->rowCount() !== 1) return null;   // jemand anderes hat es gerade eingelöst
    $row['ret'] = dr_clean_return((string)$row['ret']);
    return $row;
}

// ---------------------------------------------------------------- Tor-Sitzung (Cookie auf darkroom.<domain>)

/** Sitzungs-Version des Kontos (Passwortwechsel / überall abmelden erhöhen sie) */
function dr_user_sv(int $uid): ?int {
    $st = site_db()->prepare('SELECT session_version FROM users WHERE id = ?'); $st->execute([$uid]);
    $v = $st->fetchColumn(); $st->closeCursor();
    return $v === false ? null : (int)$v;
}

/**
 * Sitzung der Webseite, aus der das Ticket kam, besteht noch – nicht abgemeldet, nicht beendet UND nicht von selbst abgelaufen?
 * Abgelaufen = länger ohne Aktivität als AUTH_IDLE_TIMEOUT (bzw. AUTH_REMEMBER bei „angemeldet bleiben“) laut user_sessions.last_seen.
 * last_seen schreibt die Webseite höchstens einmal pro Minute (session_row_touch) – darum 2 min Spielraum (nie strenger als die Webseite).
 * Der Vergleich läuft in der Datenbank (datetime('now','localtime') wie beim Schreiben von last_seen) – keine Zeitzonen-Verschiebung
 * zwischen PHP und MySQL/SQLite.
 */
function dr_ws_alive(string $wsid, int $uid): bool {
    if ($wsid === '') return false;
    $idle = (int)AUTH_IDLE_TIMEOUT + 120; $rem = (int)AUTH_REMEMBER + 120;
    $st = site_db()->prepare("SELECT user_id FROM user_sessions WHERE id = ? AND (last_seen >= datetime('now','localtime','-$idle seconds')
        OR (remember = 1 AND last_seen >= datetime('now','localtime','-$rem seconds')))"); $st->execute([$wsid]);
    $v = $st->fetchColumn(); $st->closeCursor();
    return $v !== false && (int)$v === $uid;
}

/** volle Prüfung einer Tor-Sitzung bzw. eines eingelösten Tickets ('' = gültig) */
function dr_revalidate(int $uid, string $wsid, ?int $sv): string {
    try {
        $u = user_load($uid);
        if (!$u) return 'login';
        if ($sv !== null && (int)$u['session_version'] !== $sv) return 'abgemeldet';
        if (!dr_ws_alive($wsid, $uid)) return 'abgemeldet';
        return dr_deny_reason($u) ?: dr_2fa_reason($u);   // Zwei-Faktor entfernt → Tor-Sitzung endet bei der nächsten Neu-Prüfung
    } catch (Throwable $e) {
        error_log('darkroom: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/** Tor-Sitzung anlegen → Cookie-Wert (nur der SHA-256-Wert steht in der Datenbank) */
function dr_session_create(int $uid, string $wsid, int $sv, ?int $now = null): string {
    $now = $now ?? time();
    dr_schema();
    $raw = dr_b64u(random_bytes(32));
    site_db()->prepare('INSERT INTO dr_sessions (id, user_id, wsid, sv, created, seen, checked) VALUES (?, ?, ?, ?, ?, ?, ?)')
             ->execute([hash('sha256', $raw), $uid, $wsid, $sv, $now, $now, $now]);
    return $raw;
}

function dr_session_delete(string $raw): void {
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $raw)) return;
    dr_schema();
    site_db()->prepare('DELETE FROM dr_sessions WHERE id = ?')->execute([hash('sha256', $raw)]);
}

/**
 * Bei JEDER Anfrage (nginx auth_request): '' = durchlassen, sonst Grund. Ungültige Sitzungen werden gelöscht.
 * Not-Aus und Wartung jedes Mal; alles andere spätestens alle DR_RECHECK s.
 */
function dr_session_check(string $raw, ?int $now = null): string {
    $now = $now ?? time();
    try {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $raw)) return 'keine';
        dr_schema();
        $db = site_db();
        $id = hash('sha256', $raw);
        $st = $db->prepare('SELECT user_id, wsid, sv, created, seen, checked FROM dr_sessions WHERE id = ?'); $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$s) return 'keine';
        $kill = function (string $why) use ($db, $id): string { $db->prepare('DELETE FROM dr_sessions WHERE id = ?')->execute([$id]); return $why; };
        if ($now - (int)$s['created'] > DR_MAX || (int)$s['created'] > $now + 60) return $kill('ablauf');
        if ($now - (int)$s['seen'] > DR_IDLE) return $kill('leerlauf');
        require_once __DIR__ . '/nexusacct.php';
        if (nx_panic_on()) { $db->exec('DELETE FROM dr_sessions'); return 'panik'; }   // Not-Aus: alle Tor-Sitzungen sofort weg
        if (setting('maintenance', '0') === '1') return 'wartung';
        if ($now - (int)$s['checked'] >= DR_RECHECK || (int)$s['checked'] > $now + 60) {
            $why = dr_revalidate((int)$s['user_id'], (string)$s['wsid'], (int)$s['sv']);
            if ($why !== '') return $kill($why);
            $db->prepare('UPDATE dr_sessions SET checked = ?, seen = ? WHERE id = ?')->execute([$now, $now, $id]);
        } elseif ($now - (int)$s['seen'] >= DR_SEEN_STEP) {
            $db->prepare('UPDATE dr_sessions SET seen = ? WHERE id = ?')->execute([$now, $id]);
        }
        return '';
    } catch (Throwable $e) {
        error_log('darkroom: Tor-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/** Tor-Sitzungen beenden: einer Sitzung der Webseite (Abmelden), eines Kontos (Passwortwechsel, überall abmelden), alle */
function dr_revoke_ws(string $wsid): void {
    if ($wsid === '' || setting('darkroom_schema', '0') !== '1') return;
    site_db()->prepare('DELETE FROM dr_sessions WHERE wsid = ?')->execute([$wsid]);
}
function dr_revoke_user(int $uid): void {
    if ($uid <= 0 || setting('darkroom_schema', '0') !== '1') return;
    site_db()->prepare('DELETE FROM dr_sessions WHERE user_id = ?')->execute([$uid]);
}
/**
 * Aufräumen (Aufgabe „🧹 Aufräumen“, inc/core/tasks.php): abgelaufene Einlass-Tickets und Tor-Sitzungen über Leerlauf/Höchstdauer löschen.
 * Gültigkeit prüft das Tor ohnehin bei jeder Anfrage – hier geht es nur um Reste. → Anzahl gelöschter Zeilen
 */
function dr_cleanup(?int $now = null): int {
    if (setting('darkroom_schema', '0') !== '1') return 0;
    $now = $now ?? time();
    $db = site_db();
    $a = $db->prepare('DELETE FROM dr_tickets WHERE expires < ?'); $a->execute([$now]);
    $b = $db->prepare('DELETE FROM dr_sessions WHERE created < ? OR seen < ? OR created > ?'); $b->execute([$now - DR_MAX, $now - DR_IDLE, $now + 60]);
    return $a->rowCount() + $b->rowCount();
}
function dr_revoke_all(): void {
    if (setting('darkroom_schema', '0') !== '1') return;
    site_db()->exec('DELETE FROM dr_sessions');
}

// ---------------------------------------------------------------- Tor auf darkroom.<domain> (tools/darkroom-tor.php)

/** Set-Cookie-Kopf der Tor-Sitzung ('' = löschen) */
function dr_cookie_header(string $raw): string {
    return DR_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . DR_MAX) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}

/** kleine Textseite (ohne Skripte, ohne fremde Quellen) */
function dr_page(string $title, string $text, string $link = '', string $linkText = ''): string {
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow,noarchive"><title>' . $h($title) . '</title><style>'
        . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b111a;color:#e6edf5;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}'
        . 'main{max-width:34rem;margin:24px;padding:28px;border-radius:14px;background:#121c2a}h1{font-size:1.3rem;margin:0 0 .6rem}p{margin:0 0 1rem;color:#c9d4e3}'
        . 'a{display:inline-block;min-height:44px;line-height:44px;padding:0 18px;border-radius:10px;background:#38d5e6;color:#04121a;font-weight:600;text-decoration:none}'
        . 'a:focus-visible{outline:3px solid #ffd166;outline-offset:3px}</style></head><body><main><h1>' . $h($title) . '</h1><p>' . $h($text) . '</p>'
        . ($link !== '' ? '<a href="' . $h($link) . '">' . $h($linkText) . '</a>' : '') . '</main></body></html>';
}

/** Schlüssel des Abmelde-Formulars: an DIESE Tor-Sitzung gebunden (HMAC über den Hash des Cookies) – fremde Seiten kennen ihn nie */
function dr_logout_token(string $raw, array $c): string { return dr_sign('abmelden|' . hash('sha256', $raw), $c['key']); }

/** Bestätigungsseite „Aus dem Darkroom abmelden?“ (Formular per POST, ohne Skripte) */
function dr_logout_page(string $token, string $site): string {
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow,noarchive"><title>Aus dem Darkroom abmelden</title><style>'
        . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b111a;color:#e6edf5;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}'
        . 'main{max-width:34rem;margin:24px;padding:28px;border-radius:14px;background:#121c2a}h1{font-size:1.3rem;margin:0 0 .6rem}p{margin:0 0 1rem;color:#c9d4e3}'
        . 'button,a{display:inline-block;min-height:44px;line-height:44px;padding:0 18px;border:0;border-radius:10px;font:600 1rem system-ui,sans-serif;cursor:pointer;text-decoration:none}'
        . 'button{background:#38d5e6;color:#04121a}a{color:#e6edf5;margin-left:8px}'
        . 'button:focus-visible,a:focus-visible{outline:3px solid #ffd166;outline-offset:3px}</style></head><body><main><h1>Aus dem Darkroom abmelden?</h1>'
        . '<p>Die Sitzung im Darkroom endet. Deine Anmeldung auf der Webseite bleibt.</p>'
        . '<form method="post" action="/_gn_tor/abmelden?k=' . $h($token) . '"><button type="submit">Abmelden</button>'
        . '<a href="' . $h($site . '/') . '">Abbrechen</a></form></main></body></html>';
}

/**
 * Eine Anfrage an das Tor → [Status, Köpfe, Inhalt]. $aktion kommt nur aus nginx (fastcgi_param GN_DARKROOM_TOR), nie vom Besucher:
 *   pruefen   auth_request bei jeder Anfrage: 204 = durch, 401 = zur Webseite (dort steht der Grund)
 *   start     401-Fehlerseite von nginx: GET/HEAD → 302 auf darkroom-gate.php der Webseite (mit Rücksprung), sonst 401
 *   einlass   Ticket einlösen → Cookie + 303 auf den Rücksprung
 *   abmelden  GET/HEAD: Bestätigungsseite (beendet nichts – kein Abmelden per Bild/Link von fremden Seiten); POST: nur von dieser Seite
 *             (Origin bzw. Sec-Fetch-Site same-origin) mit dem Schlüssel der Sitzung → Tor-Sitzung beenden → 303 zur Webseite
 */
function dr_tor(string $aktion, array $srv, array $cookies, array $get, ?int $now = null): array {
    $base = ['Cache-Control: no-store', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, nofollow, noarchive', 'X-Content-Type-Options: nosniff'];
    $c = dr_conf();
    if (!$c) return [503, array_merge($base, ['Content-Type: text/plain; charset=utf-8']), dr_reason_text('aus')];
    $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($srv['HTTP_HOST'] ?? '')));
    if ($host !== $c['host']) return [403, $base, ''];
    $method = strtoupper((string)($srv['REQUEST_METHOD'] ?? 'GET'));
    $gate = $c['site'] . '/darkroom-gate.php';
    $html = 'Content-Type: text/html; charset=utf-8';
    switch ($aktion) {
        case 'pruefen':
            $why = dr_session_check((string)($cookies[DR_COOKIE] ?? ''), $now);
            return $why === '' ? [204, $base, ''] : [401, $base, ''];
        case 'start':
            if ($method !== 'GET' && $method !== 'HEAD') return [401, array_merge($base, ['Content-Type: text/plain; charset=utf-8']), 'Nicht angemeldet – bitte den Darkroom neu öffnen.'];
            $r = dr_clean_return((string)($srv['REQUEST_URI'] ?? '/'));
            $bind = (string)($cookies[DR_BIND_COOKIE] ?? '');
            if (!dr_bind_ok($bind)) $bind = dr_b64u(random_bytes(32));   // vorhandenes weiter nutzen (mehrere Tabs)
            $q = ($r === '/' ? '' : 'r=' . rawurlencode($r) . '&') . 'b=' . dr_bind_hash($bind);
            return [302, array_merge($base, ['Set-Cookie: ' . dr_bind_cookie_header($bind), 'Location: ' . $gate . '?' . $q]), ''];
        case 'einlass':
            if ($method !== 'GET') return [405, $base, ''];
            try {
                require_once __DIR__ . '/nexuswarn.php';
                if (function_exists('nw_rate_over') && nw_rate_over('darkroom-einlass|' . (string)($srv['REMOTE_ADDR'] ?? ''), 30)) return [429, $base, ''];
            } catch (Throwable $e) { return [503, $base, '']; }
            $t = dr_ticket_redeem((string)($get['t'] ?? ''), $host, $c, (string)($cookies[DR_BIND_COOKIE] ?? ''), $now);
            if (!$t) return [403, array_merge($base, [$html]), dr_page('Einlass ungültig', 'Der Einlass-Link ist abgelaufen, wurde schon benutzt oder gehört zu einem anderen Browser.', 'https://' . $c['host'] . '/', 'Neu öffnen')];
            $uid = (int)$t['user_id'];
            $sv = dr_user_sv($uid);
            $why = $sv === null ? 'login' : dr_revalidate($uid, (string)$t['wsid'], $sv);
            if ($why !== '') {
                try { audit('Darkroom: Einlass verweigert', dr_reason_text($why), 'security', user_load($uid) ?: ['id' => $uid, 'username' => '#' . $uid]); } catch (Throwable $e) { /* nie das Tor öffnen */ }
                return [403, array_merge($base, [$html]), dr_page('Kein Zugang', dr_reason_text($why))];
            }
            $raw = dr_session_create($uid, (string)$t['wsid'], (int)$sv, $now);
            try { audit('Darkroom: Einlass', $c['host'], 'security', user_load($uid)); } catch (Throwable $e) { /* Protokoll ist kein Tor */ }
            return [303, array_merge($base, ['Set-Cookie: ' . dr_cookie_header($raw), 'Set-Cookie: ' . dr_bind_cookie_header(''), 'Location: ' . $t['ret']]), ''];
        case 'abmelden':
            $raw = (string)($cookies[DR_COOKIE] ?? '');
            $done = [303, array_merge($base, ['Set-Cookie: ' . dr_cookie_header(''), 'Location: ' . $c['site'] . '/']), ''];
            if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $raw)) return $done;   // keine Sitzung: nur das Cookie wegräumen
            // form-action erlaubt auch die Webseite: die Antwort auf das Formular leitet (303) dorthin weiter – Browser prüfen form-action auch für Weiterleitungen
            if ($method === 'GET' || $method === 'HEAD')
                return [200, array_merge(str_replace('Referrer-Policy: no-referrer', 'Referrer-Policy: same-origin', $base), [$html, "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' " . $c['site'] . "; frame-ancestors 'none'"]), dr_logout_page(dr_logout_token($raw, $c), $c['site'])];
            if ($method !== 'POST') return [405, $base, ''];
            $origin = (string)($srv['HTTP_ORIGIN'] ?? '');
            $fetch = strtolower((string)($srv['HTTP_SEC_FETCH_SITE'] ?? ''));
            $sameOrigin = $origin !== '' ? hash_equals('https://' . $c['host'], strtolower($origin)) : $fetch === 'same-origin';
            if (!$sameOrigin || !hash_equals(dr_logout_token($raw, $c), (string)($get['k'] ?? ''))) return [403, array_merge($base, ['Content-Type: text/plain; charset=utf-8']), 'Abmelden nur über die Schaltfläche im Darkroom.'];
            dr_session_delete($raw);
            return $done;
    }
    return [404, $base, ''];
}
