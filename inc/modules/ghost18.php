<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 – Grundgerüst (Etappe E0, Plan: privates Repo admintools: docs/ghost18/) – eigene Umsetzung.
 *
 * Namen (Besitzerin 2026-12-18): Systemname G18_SYS („Ghost18“) überall außerhalb des Tors (Pfade, Rechte, Tabellen, Menüs, Suche, Startseite,
 * OG/Social, README). Anzeigename G18_DISPLAY nur in HTML, das NACH g18_gate() entsteht (g18_render_shell). Alle neutralen Seiten
 * (g18_render_neutral, g18_render_optin) nennen nur „Ghost18“ bzw. „🔞 ***“ – ein Test sucht den Anzeigenamen in allen Ausgaben ohne Tor.
 *
 * EIN Tor: g18_gate() – alles 18+ dieser Funktion geht da durch (Seite g18.php, später g18api.php, jede Aktion, jede Anfrage neu, fail closed).
 *   g18_gate_base()  Konto + Sitzung: angemeldet, keine Vorschau, aktiv, nicht abgelaufen/gebannt, kein Dienst-/Bot-Konto, keine Wartung,
 *                    Not-Aus (gilt für alle außer der Besitzerin – Klarstellung Lead/Besitzerin 2026-12-18), Recht ghost18.use (nie allein),
 *                    Verified 18+ über botsso_verified18 (die EINE 18+-Prüfung: Nexus oder manuelle Freigabe der Besitzerin, NSFW-Schalter,
 *                    Ein-Klick-Privat), Passwortwechsel fällig, Sicherheitsstufe dieser Anmeldung, zweiter Faktor dieser Anmeldung
 *                    (2FA wie beim Darkroom ODER das eigene, nicht entzogene GhostVPN-Gerät), Sitzung der Webseite (kein API-/Bot-/CLI-Zugang).
 *   g18_gate()       + bewusster Opt-in „Ghost18 einschalten“ mit Volljährigkeits-Bestätigung (Standard aus).
 *   g18_feature_reason() + Einwilligung je Funktion (g18_consent) vor der ersten Nutzung. Status, Regeln, Daten, Zentrale, Grenzen und
 *                    Sicherheit brauchen keine Einwilligung; Ausschalten und Widerrufen gehen immer (Schutz steigt).
 *
 * Speicher (Migration 20, inc/core/site.php): g18_optin, g18_consent – Schlüssel ist das Webseiten-Konto (user_id), weil Verified 18+ seit
 * 2026-12-18 auch ohne Nexus/VRChat am Webseiten-Konto hängen kann (inc/modules/age18acc.php). Abweichung vom Plan (dort VRChat-ID) – bewusst.
 *
 * Fließtexte im Bereich schreibt die Besitzerin mit Grok (CLAUDE.md „Texte für 18+-Bereiche“): feste Schlüssel G18_TEXT_KEYS, sichtbare
 * Platzhalter, „✎ Texte bearbeiten → JSON einfügen“ nur für die Besitzerin (Passwort + 2FA bzw. eigenes GhostVPN-Gerät über
 * adult_stepup_require), Bereinigung wie inc/modules/nsfwstart.php (nsfw_start_clean), Schutzsätze hängt der Code an. Auftrag: g18_text_prompt()
 * (Anleitung: privates Repo admintools: docs/ghost18/).
 */
require_once __DIR__ . '/nexusacct.php';
require_once __DIR__ . '/age18acc.php';
require_once __DIR__ . '/botsso.php';
require_once __DIR__ . '/darkroom.php';      // dr_2fa_reason: dieselbe Zwei-Faktor-Prüfung wie beim Darkroom
require_once __DIR__ . '/nsfwstart.php';     // nsfw_start_clean: dieselbe Text-Bereinigung wie die Startansicht der 18+-Galerie

const G18_SYS = 'Ghost18';
const G18_DISPLAY = 'GhostSex';
const G18_PERM = 'ghost18.use';
const G18_DEVICE_WEB = 'web';
const G18_TEXT_SETTING = 'g18_texts_json';

/**
 * Bereiche der Seitenleiste: Schlüssel => [Gruppe, Symbol, Name, Art, Etappe]
 * Art: home (Übersicht) · feature (braucht Einwilligung) · safe (Sicherheit/Status – ohne Einwilligung) · link (eigene Seite außerhalb) · app (nur VRC Nexus)
 */
const G18_GROUPS = ['start' => ['🏠', ''], 'toys' => ['🎮', 'Spielzeug'], 'profile' => ['🪪', 'Profil & Inhalte'], 'safety' => ['🛡', 'Sicherheit & Fürsorge']];
const G18_SECTIONS = [
    'overview'   => ['start',   '🏠', 'Übersicht',            'home',    'E1'],
    'toys'       => ['toys',    '🎮', 'Spielzeug',            'feature', 'E4'],
    'lust'       => ['toys',    '🔥', 'Lust & PCS',           'feature', 'E4'],
    'labor'      => ['toys',    '🧪', 'Labor',                'feature', 'E4'],
    'editor'     => ['toys',    '🎛', 'Editoren',             'feature', 'E4'],
    'kreativ'    => ['toys',    '🧰', 'Kreativ',              'feature', 'E4'],
    'extras'     => ['toys',    '✨', 'Extras',               'feature', 'E4'],
    'spiel'      => ['toys',    '🎲', 'Spielereien',          'feature', 'E4'],
    'remote'     => ['toys',    '🌐', 'Fernsteuerung',        'feature', 'E5'],
    'profil'     => ['profile', '🪪', 'Ghost18Profil',        'feature', 'E3'],
    'sammlung'   => ['profile', '🗂', 'Sammlung',             'feature', 'E3'],
    'fantasie'   => ['profile', '🎭', 'Fantasien',            'feature', 'E2'],
    'paar'       => ['profile', '💞', 'Paar-Profil',          'feature', 'E3'],
    'vorlagen'   => ['profile', '📚', 'Vorlagen',             'feature', 'E3'],
    'zentrale'   => ['safety',  '🧭', '18+-Zentrale',         'safe',    'E1'],
    'grenzen'    => ['safety',  '🛡', 'Grenzen & Sicherheit', 'safe',    'E2'],
    'vertrauen'  => ['safety',  '💗', 'Vertrauen & Fürsorge', 'feature', 'E2'],
    'sicherheit' => ['safety',  '🔐', 'Sicherheit',           'safe',    'E2'],
    'regeln'     => ['safety',  '📜', 'Regeln',               'link',    'regeln18.php'],
    'daten'      => ['safety',  '🔒', 'Daten & Privat',       'link',    'daten18.php'],
];

/** Schlüssel → [Art (title|line|footer|block), Beschreibung de, en] – feste Schlüssel für den Textgenerator */
const G18_TEXT_KEYS = [
    'title'            => ['title',  'Überschrift der Übersicht', 'overview heading'],
    'intro'            => ['block',  'Einleitung der Übersicht, 2–4 Sätze', 'overview intro, 2–4 sentences'],
    'overview_hint'    => ['line',   'Hinweis: der Bereich wächst Schritt für Schritt', 'hint: the area grows step by step'],
    'consent_intro'    => ['line',   'Einleitung jeder Einwilligungs-Karte', 'intro of every consent card'],
    'consent_toys'     => ['line',   'Einwilligung: Spielzeug', 'consent: toys'],
    'consent_lust'     => ['line',   'Einwilligung: Lust & PCS', 'consent: arousal & PCS'],
    'consent_labor'    => ['line',   'Einwilligung: Labor (Muster)', 'consent: lab (patterns)'],
    'consent_editor'   => ['line',   'Einwilligung: Editoren', 'consent: editors'],
    'consent_kreativ'  => ['line',   'Einwilligung: Kreativ', 'consent: creative'],
    'consent_extras'   => ['line',   'Einwilligung: Extras', 'consent: extras'],
    'consent_spiel'    => ['line',   'Einwilligung: Spielereien', 'consent: games'],
    'consent_remote'   => ['line',   'Einwilligung: Fernsteuerung', 'consent: remote control'],
    'consent_profil'   => ['line',   'Einwilligung: Ghost18Profil', 'consent: Ghost18 profile'],
    'consent_sammlung' => ['line',   'Einwilligung: Sammlung', 'consent: collection'],
    'consent_fantasie' => ['line',   'Einwilligung: Fantasien', 'consent: fantasies'],
    'consent_paar'     => ['line',   'Einwilligung: Paar-Profil', 'consent: couple profile'],
    'consent_vorlagen' => ['line',   'Einwilligung: Vorlagen', 'consent: templates'],
    'consent_vertrauen' => ['line',  'Einwilligung: Vertrauen & Fürsorge', 'consent: trust & care'],
    'soon_hint'        => ['line',   'Text für Bereiche, die noch gebaut werden', 'text for areas still being built'],
    'footer'           => ['footer', 'Sicherheits-Fußzeile', 'safety footer'],
];
const G18_TEXT_MAX = ['title' => 80, 'line' => 200, 'footer' => 400, 'block' => 800];
const G18_TEXT_LANGS = ['de', 'en'];
/** feste Schutzsätze (nicht abschaltbar) – vom Code angehängt, nie Teil des bearbeitbaren Texts */
const G18_TEXT_CORE = [
    'footer'        => ['de' => 'Panik schaltet alles ab. Inhalte mit Minderjährigen, ohne Einwilligung, mit Tieren oder Illegales sind ausnahmslos verboten und werden gesperrt.',
                        'en' => 'Panic switches everything off. Content involving minors, without consent, involving animals or anything illegal is strictly forbidden and gets blocked.'],
    'consent_intro' => ['de' => 'Du kannst jede Einwilligung jederzeit widerrufen – Stopp, Safeword und Panik gehen immer.',
                        'en' => 'You can withdraw any consent at any time – stop, safeword and panic always work.'],
];
const G18_CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; media-src 'self'; "
    . "frame-src 'none'; worker-src 'self'; manifest-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'";

class G18Error extends RuntimeException {}

function g18_now(): int { return (int)($GLOBALS['__g18_now'] ?? time()); }   // Tests: $GLOBALS['__g18_now']

// ---------------------------------------------------------------- Kopfzeilen

/** Kopfzeilen jeder Ghost18-Antwort (auch neutral, auch Fehler): nie zwischenspeichern, nie indexieren, kein Referrer, eigene CSP ohne Inline-Skripte */
function g18_header_list(): array {
    return ['Cache-Control: no-store, max-age=0', 'Pragma: no-cache', 'X-Robots-Tag: noindex, nofollow, noarchive, noimageindex', 'Referrer-Policy: no-referrer',
        'X-Content-Type-Options: nosniff', 'X-Frame-Options: DENY', 'Content-Security-Policy: ' . G18_CSP,
        'Permissions-Policy: camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=(), interest-cohort=()'];
}
function g18_headers(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header_remove('Content-Security-Policy-Report-Only');   // die Grund-CSP der Webseite (inc/core/websec.php) erlaubt Inline-Skripte – hier nicht
    foreach (g18_header_list() as $h) header($h, true);
}

// ---------------------------------------------------------------- Tor

/** aktiver Bann – Fehler beim Lesen zählt als gebannt (fail closed) */
function g18_banned(int $uid): bool {
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { error_log('ghost18: Bann nicht lesbar – ' . $e->getMessage()); return true; }
}

/**
 * Zählt das eigene GhostVPN-Gerät als zweiter Faktor DIESER Anfrage? Eigener (an das Konto gebundener), nicht entzogener Peer zu REMOTE_ADDR
 * (vpn_own_peer – Kopfzeilen wie X-Forwarded-For zählen nie) und die Anfrage gehört zur Sitzung dieses Kontos. Fehler → nein.
 * TODO: später vpn_counts_as_2fa aus #115 nutzen (sobald es die zentrale Hilfsfunktion gibt) – bis dahin diese kleine lokale Prüfung.
 */
function g18_vpn_counts_as_2fa(array $u): bool {
    try {
        if (empty($u['id']) || !empty($u['preview'])) return false;
        if ((int)($_SESSION['auth']['uid'] ?? 0) !== (int)$u['id']) return false;
        require_once __DIR__ . '/ghostvpn.php';
        return vpn_own_peer($u) !== null;
    } catch (Throwable $e) { error_log('ghost18: GhostVPN-Prüfung fehlgeschlagen – ' . $e->getMessage()); return false; }
}

/** zweiter Faktor dieser Anmeldung: echte 2FA (dr_2fa_reason, wie Darkroom) ODER eigenes GhostVPN-Gerät → '' oder Grund */
function g18_second_factor_reason(array $u): string {
    $r = dr_2fa_reason($u, true);
    if ($r === '' || $r === 'fehler') return $r;
    return g18_vpn_counts_as_2fa($u) ? '' : $r;
}

/** Konto + Sitzung (ohne Opt-in): '' = ok, sonst Grund (g18_reason_text). Reihenfolge = Plan 4.1, fail closed. */
function g18_gate_base(?array $u): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        if (!empty($u['preview'])) return 'vorschau';
        if (isset($u['active']) && !(int)$u['active']) return 'gesperrt';
        if (user_expired($u)) return 'abgelaufen';
        $uid = (int)$u['id'];
        if (g18_banned($uid)) return 'gebannt';
        $full = user_load($uid);
        if (!$full || !(int)$full['active']) return 'gesperrt';
        if (acc18_excluded($full)) return 'dienst';   // Dienst-/Bot-/System-Konto (Kennzeichen, kein Passwort, Name) – nie
        if (setting('maintenance', '0') === '1') return 'wartung';
        $owner = acc18_is_owner($full);
        if (!$owner && nx_panic_on()) return 'panik';   // Not-Aus: alle anderen sofort raus; die Besitzerin bleibt drin und darf ihn aufheben
        $perms = isset($u['permissions']) ? (array)$u['permissions'] : roles_user_permissions($uid);
        if (!$owner && !in_array(G18_PERM, $perms, true)) return 'recht';   // Besitzerin hat das Recht immer – allein reicht es nie
        if (!botsso_verified18($full, $owner)) return 'alter';
        if (!empty($full['must_change_pw'])) return 'passwort';
        // Sicherheitsstufe dieser Anmeldung: bei „Standard“ (ein Faktor, falls eingerichtet) zählt das eigene GhostVPN-Gerät als dieser Faktor;
        // eine ausdrücklich gewählte Stufe (2FA/3FA/4FA) verlangt immer die echten Faktoren
        if (!sec_session_ok($full) && !(sec_level($full) === '' && g18_vpn_counts_as_2fa($full))) return 'sicherheit';
        if (($z = g18_second_factor_reason($full)) !== '') return $z;
        if (current_session_id() === '') return 'login';   // nur echte Sitzungen der Webseite – nie API-Schlüssel, Bot, CLI
        return '';
    } catch (Throwable $e) {
        error_log('ghost18: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/** DAS Tor: Konto + Sitzung + Opt-in. '' = drin. */
function g18_gate(?array $u): string {
    $r = g18_gate_base($u);
    if ($r !== '') return $r;
    return g18_optin_on((int)$u['id']) ? '' : 'optin';
}

/** Tor + Einwilligung der Funktion ($section aus G18_SECTIONS); Bereiche ohne Einwilligung (home/safe/link) nur das Tor */
function g18_feature_reason(?array $u, string $section): string {
    $r = g18_gate($u);
    if ($r !== '') return $r;
    if (!isset(G18_SECTIONS[$section])) return 'unbekannt';
    if (!g18_needs_consent($section)) return '';
    return g18_consent_has((int)$u['id'], $section) ? '' : 'einwilligung';
}
function g18_needs_consent(string $section): bool { return (G18_SECTIONS[$section][3] ?? '') === 'feature'; }

/** deutsche Erklärung je Grund – neutral (ohne Anzeigename, ohne 18+-Inhalt) */
function g18_reason_text(string $why): string {
    return [
        'login' => 'Bitte zuerst auf der Webseite anmelden.',
        'vorschau' => 'Nicht während „Ansicht als Rolle“ – erst die Vorschau beenden.',
        'gesperrt' => 'Dein Konto ist gesperrt.',
        'abgelaufen' => 'Dein Konto ist abgelaufen.',
        'gebannt' => 'Für dein Konto gilt ein Bann.',
        'dienst' => 'Dienst- und Bot-Konten haben hier nie Zugang.',
        'wartung' => 'Die Webseite ist gerade in Wartung – dieser Bereich ist so lange geschlossen.',
        'panik' => 'Der Not-Aus der Webseite ist aktiv – alle 🔞-Bereiche sind geschlossen.',
        'recht' => 'Deinem Konto fehlt das Recht dafür (vergibt nur die Besitzerin).',
        'alter' => 'Nur mit „Verified 18+“ und eingeschaltetem NSFW-Schalter (Mein Bereich → 18+), nicht im Ein-Klick-Privat. Rollen oder Rechte allein reichen nie.',
        'passwort' => 'Bitte zuerst dein Passwort ändern.',
        'sicherheit' => 'Deine Sicherheitsstufe verlangt eine Anmeldung mit allen Faktoren – bitte unter „Mein Konto → Diese Anmeldung“ bestätigen.',
        'zweifaktor' => 'Dieser Bereich geht nur mit Zwei-Faktor-Anmeldung oder über dein eigenes GhostVPN-Gerät. Richte 2FA unter „Mein Konto → Zwei-Faktor“ ein.',
        'zweifaktor_anmeldung' => 'Diese Anmeldung lief ohne zweiten Faktor. Bitte unter „Mein Konto → Diese Anmeldung“ mit Passwort und 2FA bestätigen – oder über dein eigenes GhostVPN-Gerät öffnen.',
        'optin' => 'Dieser Bereich ist für dein Konto aus. Du kannst ihn selbst einschalten.',
        'einwilligung' => 'Für diese Funktion fehlt noch deine Einwilligung.',
        'unbekannt' => 'Diesen Bereich gibt es nicht.',
        'fehler' => 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.',
    ][$why] ?? 'Kein Zugang.';
}

// ---------------------------------------------------------------- Protokoll (nur Sicherheitsereignisse, nie Inhalte)

function g18_log(string $action, ?array $u, string $detail = '', string $level = 'info'): void {
    try {
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw('Ghost18: ' . $action, ['actor_id' => isset($u['id']) ? (int)$u['id'] : null, 'actor' => (string)($u['username'] ?? 'unbekannt'), 'detail' => $detail, 'level' => $level]);
    } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}

// ---------------------------------------------------------------- Opt-in

/** Ghost18 für dieses Konto eingeschaltet (mit bestätigter Volljährigkeit)? Fehler → nein */
function g18_optin_on(int $uid): bool {
    try {
        $st = site_db()->prepare('SELECT adult_ok FROM g18_optin WHERE user_id = ?'); $st->execute([$uid]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v !== false && (int)$v === 1;
    } catch (Throwable $e) { return false; }
}

/**
 * Einschalten (nur mit bestandenem Konto-Tor UND bestätigter Volljährigkeit) oder Ausschalten (geht immer, für sich selbst – Schutz steigt;
 * löscht dabei auch alle Einwilligungen). Wirft G18Error mit deutschem Grund.
 */
function g18_optin_set(?array $u, bool $on, bool $adultOk = false): void {
    if (!$u || empty($u['id']) || !empty($u['preview'])) throw new G18Error(g18_reason_text(!$u || empty($u['id']) ? 'login' : 'vorschau'));
    $uid = (int)$u['id']; $db = site_db();
    if (!$on) {
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM g18_consent WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$uid]);
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
        g18_log('ausgeschaltet', $u, 'Opt-in und alle Einwilligungen gelöscht');
        return;
    }
    if (($r = g18_gate_base($u)) !== '') throw new G18Error(g18_reason_text($r));
    if (!$adultOk) throw new G18Error('Bitte bestätige zuerst, dass du volljährig bist und den Bereich bewusst einschalten willst.');
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$uid]);
        $db->prepare('INSERT INTO g18_optin (user_id, adult_ok, on_at, updated) VALUES (?, 1, ?, ?)')->execute([$uid, g18_now(), g18_now()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    g18_log('eingeschaltet', $u, 'Volljährigkeit bestätigt');
}

// ---------------------------------------------------------------- Einwilligungen je Funktion

function g18_consent_has(int $uid, string $section, string $device = G18_DEVICE_WEB): bool {
    try {
        $st = site_db()->prepare('SELECT at FROM g18_consent WHERE user_id = ? AND feature = ? AND device = ?'); $st->execute([$uid, $section, $device]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v !== false;
    } catch (Throwable $e) { return false; }
}
/** [Funktion => Zeit] dieses Kontos (nur bekannte Funktionen) */
function g18_consent_list(int $uid, string $device = G18_DEVICE_WEB): array {
    try {
        $st = site_db()->prepare('SELECT feature, at FROM g18_consent WHERE user_id = ? AND device = ? ORDER BY feature'); $st->execute([$uid, $device]);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (g18_needs_consent((string)$r['feature'])) $o[(string)$r['feature']] = (int)$r['at'];
        return $o;
    } catch (Throwable $e) { return []; }
}
/** Einwilligung geben (nur mit vollem Tor) oder widerrufen (geht immer, für sich selbst). Wirft G18Error. */
function g18_consent_set(?array $u, string $section, bool $on, string $device = G18_DEVICE_WEB): void {
    if (!g18_needs_consent($section)) throw new G18Error('Für diesen Bereich gibt es keine Einwilligung.');
    if (!$u || empty($u['id']) || !empty($u['preview'])) throw new G18Error(g18_reason_text(!$u || empty($u['id']) ? 'login' : 'vorschau'));
    $uid = (int)$u['id']; $db = site_db();
    if (!$on) {
        $db->prepare('DELETE FROM g18_consent WHERE user_id = ? AND feature = ? AND device = ?')->execute([$uid, $section, $device]);
        g18_log('Einwilligung widerrufen', $u, $section);
        return;
    }
    if (($r = g18_gate($u)) !== '') throw new G18Error(g18_reason_text($r));
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_consent WHERE user_id = ? AND feature = ? AND device = ?')->execute([$uid, $section, $device]);
        $db->prepare('INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, ?, ?)')->execute([$uid, $section, $device, g18_now()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    g18_log('Einwilligung gegeben', $u, $section);
}

// ---------------------------------------------------------------- Texte (Grok, nur Besitzerin)

function g18_text_placeholder(string $key, string $lang): string {
    $d = G18_TEXT_KEYS[$key] ?? ['line', $key, $key];
    return $lang === 'en' ? '[[Placeholder: ' . $key . ' – ' . $d[2] . ']]' : '[[Platzhalter: ' . $key . ' – ' . $d[1] . ']]';
}
function g18_text_clean(string $key, string $v): string { return nsfw_start_clean($key, $v, G18_TEXT_KEYS[$key][0] ?? 'line'); }

/** gespeicherte Texte ['de' => [k => v], 'en' => […]] – nur gültige, nicht leere Einträge (beim Lesen erneut bereinigt) */
function g18_text_stored(): array {
    $out = ['de' => [], 'en' => []];
    try { $j = json_decode((string)setting(G18_TEXT_SETTING, ''), true); } catch (Throwable $e) { $j = null; }
    if (!is_array($j)) return $out;
    foreach (G18_TEXT_LANGS as $l) foreach ((array)($j[$l] ?? []) as $k => $v) {
        if (!isset(G18_TEXT_KEYS[$k]) || !is_string($v)) continue;
        $c = g18_text_clean($k, $v);
        if ($c !== '' && mb_strlen($c) <= G18_TEXT_MAX[G18_TEXT_KEYS[$k][0]]) $out[$l][$k] = $c;
    }
    return $out;
}
function g18_text(string $key, string $lang = 'de', ?array $stored = null): string {
    $lang = in_array($lang, G18_TEXT_LANGS, true) ? $lang : 'de';
    $s = $stored ?? g18_text_stored();
    return $s[$lang][$key] ?? g18_text_placeholder($key, $lang);
}

/** JSON {"de":{…},"en":{…}} prüfen → ['texts' => bereinigt, 'errors' => […]] – nur bekannte Sprachen/Schlüssel, Längen nach Art; speichert nichts */
function g18_text_parse(string $json): array {
    if (strlen($json) > 100000) return ['texts' => [], 'errors' => ['Zu lang (höchstens 100 000 Zeichen).']];
    $j = json_decode($json, true);
    if (!is_array($j)) return ['texts' => [], 'errors' => ['Kein gültiges JSON – erwartet {"de": {…}, "en": {…}}.']];
    $out = []; $errors = [];
    foreach ($j as $l => $block) {
        if (!in_array($l, G18_TEXT_LANGS, true)) { $errors[] = 'Unbekannte Sprache „' . mb_substr((string)$l, 0, 20) . '“ (erlaubt: de, en).'; continue; }
        if (!is_array($block)) { $errors[] = '„' . $l . '“ muss ein Objekt sein.'; continue; }
        foreach ($block as $k => $v) {
            $k = (string)$k;
            if (!isset(G18_TEXT_KEYS[$k])) { $errors[] = $l . ': unbekannter Schlüssel „' . mb_substr($k, 0, 40) . '“.'; continue; }
            if (!is_string($v)) { $errors[] = $l . '.' . $k . ': muss Text sein.'; continue; }
            $c = g18_text_clean($k, $v);
            $max = G18_TEXT_MAX[G18_TEXT_KEYS[$k][0]];
            if (mb_strlen($c) > $max) { $errors[] = $l . '.' . $k . ': zu lang (' . mb_strlen($c) . ' von höchstens ' . $max . ' Zeichen).'; continue; }
            $out[$l][$k] = $c;
        }
    }
    return ['texts' => $out, 'errors' => $errors];
}

/**
 * Texte speichern – NUR die Besitzerin, mit vollem Tor und frischer Bestätigung (Passwort + 2FA bzw. eigenes GhostVPN-Gerät:
 * adult_stepup_require, wie jede 18+-Vergabe der Besitzerin). Leerer Text = zurück auf den Platzhalter. Audit ohne Inhalt. Wirft G18Error.
 */
function g18_text_save(?array $me, array $in, array $texts): array {
    if (!acc18_is_owner($me)) throw new G18Error('Nur die Besitzerin darf diese Texte ändern.');
    if (($r = g18_gate($me)) !== '') throw new G18Error(g18_reason_text($r));
    try { adult_stepup_require($me, $in, 'die Texte dieses Bereichs'); } catch (Acc18Error $e) { throw new G18Error($e->getMessage()); }
    $cur = g18_text_stored(); $n = 0;
    foreach (G18_TEXT_LANGS as $l) foreach ((array)($texts[$l] ?? []) as $k => $v) {
        if (!isset(G18_TEXT_KEYS[$k]) || !is_string($v)) continue;
        if ($v === '') unset($cur[$l][$k]); else $cur[$l][$k] = $v;
        $n++;
    }
    set_setting(G18_TEXT_SETTING, json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    g18_log('Texte gespeichert', $me, $n . ' Felder (' . count($cur['de']) . ' de, ' . count($cur['en']) . ' en gesetzt)');
    return $cur;
}

/** Auftrag für den Textgenerator (DE + EN) – füllt genau die Schlüssel als JSON; die Schutzsätze hängt der Code selbst an */
function g18_text_prompt(): string {
    $keys = [];
    foreach (G18_TEXT_KEYS as $k => [$kind, $de, $en]) $keys[] = '- ' . $k . ' (' . $de . ' / ' . $en . '; max. ' . G18_TEXT_MAX[$kind] . ' Zeichen / characters)';
    $L = [
        'Schreibe die Texte für den 18+-Bereich „' . G18_DISPLAY . '“ einer Community-Webseite (VRChat-Umfeld). Der Bereich bündelt Funktionen für verifizierte Erwachsene: Spielzeug-Steuerung, Profil, Fantasien, Grenzen, Sicherheit und Fürsorge.',
        'Write the texts for the 18+ area "' . G18_DISPLAY . '" of a community website (VRChat context) for verified adults: toy control, profile, fantasies, limits, safety and care.',
        'Ton: ruhig, warm, erwachsen, respektvoll, nicht reißerisch, keine expliziten Beschreibungen. Zielgruppe: verifizierte Erwachsene (Verified 18+). / Tone: calm, warm, adult, respectful, not lurid, nothing explicit.',
        'Die Einwilligungs-Texte (consent_…) erklären in einem Satz, was die Funktion tut und dass sie freiwillig ist. / Consent texts explain in one sentence what the feature does and that it is voluntary.',
        'Schreibe Englisch natürlich, nicht Wort für Wort. / Write natural English, not word-for-word.',
        '',
        'Harte Grenzen / hard limits:',
        '- Nie Minderjährige, nichts Kindliches, keine Andeutungen in diese Richtung / never minors, nothing childlike, no hints in that direction.',
        '- Nur Einvernehmliches: Einwilligung (Consent), Grenzen und Safeword betonen; nichts verharmlosen, was ohne Einwilligung geschieht / consent only: stress consent, limits and safeword.',
        '- Keine Tiere (Furry/Fursona-Avatare sind keine Tiere und dürfen erwähnt werden), nichts Illegales / no animals (furry avatars are not animals), nothing illegal.',
        '- Keine Links, kein HTML, kein Markdown / no links, no HTML, no markdown.',
        '- Die Schutzsätze (Panik, Verbot von Minderjährigen/ohne Einwilligung/Tieren/Illegalem, Widerruf jederzeit) hängt die Seite selbst an – nicht wiederholen / these safety sentences are appended automatically – do not repeat them.',
        '',
        'Antworte NUR mit gültigem JSON genau in dieser Form, mit genau diesen Schlüsseln in beiden Sprachen / reply ONLY with valid JSON in exactly this form, with exactly these keys in both languages:',
        '{"de": {"title": "…", "intro": "…", …}, "en": {"title": "…", "intro": "…", …}}',
        '',
        'Schlüssel / keys:',
    ];
    return implode("\n", array_merge($L, $keys)) . "\n";
}

// ---------------------------------------------------------------- HTML

/** Kopf jeder Ghost18-Seite – nur eigene Dateien, keine Inline-Skripte; „data-no-sitenav“: kein Menü-/Hilfs-Einschub mit Inline-Code */
function g18_html_head(string $title, string $icon = '🔞', bool $dict = false): string {
    $css = ['tokens', 'components', 'hud', 'hig', 'masonry', 'hubside', 'theme-warm', 'g18'];
    $h = '<!DOCTYPE html><html lang="de" data-no-sitenav><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex, nofollow, noarchive"><meta name="referrer" content="no-referrer"><title>' . e($title) . '</title>';
    if (function_exists('emoji_favicon')) $h .= emoji_favicon($icon);
    foreach ($css as $c) $h .= '<link rel="stylesheet" href="assets/css/' . $c . '.css' . g18_asset_v('assets/css/' . $c . '.css') . '">';
    foreach (['masonry', 'site-theme', 'g18'] as $j) $h .= '<script src="assets/js/' . $j . '.js' . g18_asset_v('assets/js/' . $j . '.js') . '" defer></script>';
    if (function_exists('site_i18n_tags')) $h .= site_i18n_tags();
    // eigenes Wörterbuch nur auf Seiten hinter dem Tor (nach site-dict.js, vor dem Start von site-i18n.js – alle „defer“, Reihenfolge bleibt)
    if ($dict) $h .= '<script src="g18.php?dict=1&amp;v=' . (int)@filemtime(G18_DICT_FILE) . '" defer></script>';
    return $h . '</head>';
}
function g18_asset_v(string $f): string { $t = (int)@filemtime(dirname(__DIR__, 2) . '/' . $f); return $t ? '?v=' . $t : ''; }

// ---------------------------------------------------------------- Wörterbuch (nur hinter dem Tor)

/** Quelle der Übersetzungen für Texte hinter dem Tor – unter inc/ (über die Webseite gesperrt), nie in assets/js/site-dict.js */
const G18_DICT_FILE = __DIR__ . '/../data/ghost18.tsv';

/** Ghost18-Wörterbuch ['en' => [de => en], 'fr' => …, 'ja' => …] aus inc/data/ghost18.tsv (Format wie assets/i18n/site.tsv) */
function g18_dict(): array {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    foreach (is_file(G18_DICT_FILE) ? (array)file(G18_DICT_FILE, FILE_IGNORE_NEW_LINES) : [] as $line) {
        if ($line === '' || str_starts_with($line, '//')) continue;
        $c = explode("\t", $line);
        if (count($c) !== 4) continue;
        [$de, $en, $fr, $ja] = array_map('trim', $c);
        $out['en'][$de] = $en; $out['fr'][$de] = $fr; $out['ja'][$de] = $ja;
    }
    return $out;
}

/** JS, das das Ghost18-Wörterbuch in window.SiteDict einmischt – g18.php liefert es NUR nach bestandenem Tor (g18_gate) aus */
function g18_dict_js(): string {
    return "/* Ghost18 – nur hinter dem Tor */\n(function () { var D = " . json_encode(g18_dict(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
        . "; var S = window.SiteDict = window.SiteDict || {}; Object.keys(D).forEach(function (l) { S[l] = Object.assign({}, S[l] || {}, D[l]); }); })();\n";
}

/** Knopf „Ghost18 ausschalten“ (geht immer, auch ohne Tor) */
function g18_optout_form(): string {
    return '<form method="post" action="g18.php" class="g18-inline"><input type="hidden" name="act" value="g18_optout">'
        . '<button type="submit" class="btn btn-sm">⏻ Ghost18 ausschalten</button></form>';
}

/** neutrale Seite (kein Tor): nur Grund + Wege – nie Anzeigename, nie 18+-Inhalt, nie Anzahlen */
function g18_render_neutral(string $why, bool $optedIn = false): string {
    $h = g18_html_head(G18_SYS) . '<body class="g18-body g18-neutral"><main class="g18-wrap" id="main"><section class="panel g18-card" aria-labelledby="g18t">'
        . '<h1 id="g18t">🔞 ***</h1><p>' . e(g18_reason_text($why)) . '</p><p class="g18-row">';
    if ($why === 'login') $h .= '<a class="btn btn-gold" href="admin.php?next=g18.php">🔒 Anmelden</a>';
    elseif (in_array($why, ['zweifaktor', 'zweifaktor_anmeldung', 'sicherheit', 'passwort'], true)) $h .= '<a class="btn btn-gold" href="' . e(DR_2FA_SETUP) . '">🔐 Mein Konto</a>';
    elseif ($why === 'alter') $h .= '<a class="btn btn-gold" href="me.php#age">Mein Bereich</a>';
    $h .= '<a class="btn" href="index.php">Zur Startseite</a></p>';
    if ($optedIn) $h .= g18_optout_form();
    return $h . '</section></main></body></html>';
}

/** Opt-in (Konto-Tor bestanden, noch nicht eingeschaltet): neutral, mit Volljährigkeits-Bestätigung */
function g18_render_optin(string $msg = ''): string {
    return g18_html_head(G18_SYS) . '<body class="g18-body g18-neutral"><main class="g18-wrap" id="main"><section class="panel g18-card" aria-labelledby="g18t">'
        . '<h1 id="g18t">🔞 Ghost18</h1>'
        . ($msg !== '' ? '<p class="g18-msg" role="alert">' . e($msg) . '</p>' : '')
        . '<p>Dieser Bereich ist für dein Konto aus, bis du ihn selbst einschaltest.</p>'
        . '<p>Ausschalten geht jederzeit – dabei werden auch alle Einwilligungen gelöscht.</p>'
        . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_optin">'
        . '<label class="g18-check"><input type="checkbox" name="adult_ok" value="1" required> <span>Ich bin volljährig (18+) und schalte den Bereich bewusst für mein Konto ein.</span></label>'
        . '<p class="g18-row"><button type="submit" class="btn btn-gold">Ghost18 einschalten</button><a class="btn" href="regeln18.php">📜 Regeln 18+</a><a class="btn" href="daten18.php">🕶 Ein-Klick-Privat</a></p></form>'
        . '</section></main></body></html>';
}

/** Grok-Text in beiden Sprachen (maskiert; Englisch versteckt, g18.js schaltet nach der Sprachwahl um); Schutzsatz außerhalb des Texts */
function g18_text_html(string $key, ?array $stored = null): string {
    $kind = G18_TEXT_KEYS[$key][0] ?? 'line';
    $h = '';
    foreach (G18_TEXT_LANGS as $l) {
        $t = g18_text($key, $l, $stored);
        $body = $kind === 'block' ? nl2br(e($t), false) : e($t);
        $core = G18_TEXT_CORE[$key][$l] ?? '';
        $h .= '<span lang="' . $l . '" class="g18-t' . (strpos($t, '[[') === 0 ? ' g18-ph' : '') . '" data-g18-lang="' . $l . '" data-no-i18n' . ($l === 'de' ? '' : ' hidden') . '>'
            . $body . ($core !== '' ? ' <strong class="g18-core">' . e($core) . '</strong>' : '') . '</span>';
    }
    return $h;
}

/** Seitenleiste (nur hinter dem Tor) */
function g18_sidebar_html(string $active, bool $owner): string {
    $groups = [];
    foreach (G18_SECTIONS as $k => [$g, $ic, $name, $kind, $stage]) {
        $href = $kind === 'link' ? $stage : 'g18.php?s=' . $k;
        $cur = $k === $active ? ' aria-current="page"' : '';
        $groups[$g][] = '<a href="' . e($href) . '"' . $cur . '><span aria-hidden="true">' . $ic . '</span>' . e($name) . '</a>';
    }
    if ($owner) $groups['start'][] = '<a href="g18.php?s=texte"' . ($active === 'texte' ? ' aria-current="page"' : '') . '><span aria-hidden="true">✎</span>Texte bearbeiten</a>';
    $h = '<aside class="hs-side" aria-label="' . e(G18_DISPLAY) . '"><button type="button" class="hs-side-toggle" id="g18SideToggle" aria-expanded="false" aria-controls="g18Tabs">'
        . '<span aria-hidden="true">☰</span> <b>Menü</b></button><nav class="hs-tabs" id="g18Tabs" aria-label="Bereiche">';
    foreach (G18_GROUPS as $g => [$gi, $gl]) {
        if (empty($groups[$g])) continue;
        $label = $gl === '' ? G18_DISPLAY : $gl;
        $h .= '<div class="hs-sgroup" role="group" aria-labelledby="g18g-' . $g . '"><div class="hs-shead" id="g18g-' . $g . '"' . ($gl === '' ? ' data-no-i18n' : '') . '><span aria-hidden="true">' . $gi . '</span>' . e($label) . '</div>' . implode('', $groups[$g]) . '</div>';
    }
    return $h . '</nav></aside>';
}

/**
 * Seite hinter dem Tor. $ctx: me, s (Bereich), owner, panic (Not-Aus an – nur die Besitzerin sieht dann die Seite), consents, msg, preview.
 * Ruft g18_gate selbst noch einmal auf – ohne bestandenes Tor kommt nie der Anzeigename heraus (fail closed).
 */
function g18_render_shell(array $ctx): string {
    $me = $ctx['me'] ?? null;
    if (g18_gate($me) !== '') return g18_render_neutral('fehler');
    $s = (string)($ctx['s'] ?? 'overview');
    $owner = !empty($ctx['owner']);
    if ($s === 'texte' && !$owner) $s = 'overview';
    if ($s !== 'texte' && !isset(G18_SECTIONS[$s])) $s = 'overview';
    $st = g18_text_stored();
    $uid = (int)$me['id'];
    $h = g18_html_head(G18_DISPLAY, '🔞', true) . '<body class="g18-body hs-page"><a class="g18-skip" href="#main">Zum Inhalt springen</a><div class="g18-wrap hs-wrap"><div class="hs-shell" id="g18Shell">'
        . g18_sidebar_html($s, $owner) . '<main class="hs-main" id="main">';
    // feste Leiste oben: die eine hervorgehobene Aktion = Ein-Klick-Privat (Panik-Knopf der Seite); Ausschalten daneben
    $h .= '<div class="g18-top"><h1 class="g18-h1" data-no-i18n>🔞 ' . e(G18_DISPLAY) . '</h1><div class="g18-row">'
        . '<a class="btn g18-panic" href="daten18.php">🕶 Ein-Klick-Privat</a>' . g18_optout_form() . '</div></div>';
    if (!empty($ctx['panic'])) $h .= '<p class="g18-msg g18-warn" role="alert">⚠ Der Not-Aus ist aktiv – alle anderen sind draußen, nur du (Besitzerin) bist noch drin.</p>';
    if (!empty($ctx['msg'])) $h .= '<p class="g18-msg" role="status">' . e((string)$ctx['msg']) . '</p>';
    $h .= '<div class="g18-grid">';
    if ($s === 'overview') $h .= g18_overview_html($uid, $st, $owner, (array)($ctx['consents'] ?? []));
    elseif ($s === 'texte') $h .= g18_editor_html($st, $ctx['preview'] ?? null);
    else {
        [, $ic, $name, $kind, $stage] = G18_SECTIONS[$s];
        if ($kind === 'feature' && !g18_consent_has($uid, $s)) {
            $h .= '<section class="panel sz-xl g18-consent" aria-labelledby="g18c"><h2 id="g18c"><span aria-hidden="true">' . $ic . '</span> <span>' . e($name) . '</span> · <span>Einwilligung nötig</span></h2>'
                . '<p>' . g18_text_html('consent_intro', $st) . '</p><p>' . g18_text_html('consent_' . $s, $st) . '</p>'
                . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_consent"><input type="hidden" name="s" value="' . e($s) . '">'
                . '<button type="submit" class="btn btn-gold">Einwilligen</button></form></section>';
        } else {
            $h .= '<section class="panel sz-xl" aria-labelledby="g18p"><h2 id="g18p"><span aria-hidden="true">' . $ic . '</span> ' . e($name) . '</h2>'
                . '<p><span aria-hidden="true">🚧</span> <span>In Arbeit</span> · <span>Etappe</span> ' . e($stage) . '</p><p>' . g18_text_html('soon_hint', $st) . '</p>'
                . ($kind === 'feature' ? '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e($s) . '">'
                    . '<button type="submit" class="btn btn-sm">Einwilligung widerrufen</button></form>' : '')
                . '</section>';
        }
    }
    $h .= '<footer class="panel sz-xl g18-foot" aria-label="Sicherheit"><p>🛡 ' . g18_text_html('footer', $st) . '</p>'
        . '<p class="g18-small"><a href="regeln18.php">📜 Regeln 18+</a> · <a href="daten18.php">🔒 Daten & Ein-Klick-Privat</a></p></footer>';
    return $h . '</div></main></div></div></body></html>';
}

function g18_overview_html(int $uid, array $st, bool $owner, array $consents): string {
    $h = '<section class="panel sz-xl g18-hero" aria-labelledby="g18o"><h2 id="g18o">' . g18_text_html('title', $st) . '</h2>'
        . '<div class="g18-intro">' . g18_text_html('intro', $st) . '</div><p class="g18-small">' . g18_text_html('overview_hint', $st) . '</p>'
        . ($owner ? '<p><a class="btn btn-sm" href="g18.php?s=texte">✎ Texte bearbeiten</a></p>' : '') . '</section>';
    $h .= '<section class="panel sz-m" aria-labelledby="g18st"><h3 id="g18st">Status</h3><ul class="g18-chips">'
        . '<li class="g18-chip ok">✔ Verified 18+</li><li class="g18-chip ok">✔ Zweiter Faktor</li><li class="g18-chip ok">✔ Eingeschaltet</li></ul></section>';
    $h .= '<section class="panel sz-m" aria-labelledby="g18ci"><h3 id="g18ci">Einwilligungen</h3>';
    if (!$consents) $h .= '<p class="g18-small">Noch keine Einwilligung gegeben.</p>';
    else {
        $h .= '<ul class="g18-list">';
        foreach ($consents as $f => $at) {
            [, $ic, $name] = G18_SECTIONS[$f];
            $h .= '<li><span aria-hidden="true">' . $ic . '</span> ' . e($name) . ' <span class="g18-small">' . e(date('d.m.Y', $at)) . '</span>'
                . '<form method="post" action="g18.php" class="g18-inline"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e($f) . '">'
                . '<button type="submit" class="btn btn-sm">Widerrufen</button></form></li>';
        }
        $h .= '</ul>';
    }
    return $h . '</section>';
}

/** Editor der Besitzerin: JSON einfügen → Vorschau (Server prüft, speichert nicht) → speichern mit Passwort + 2FA; Grok-Auftrag zum Kopieren */
function g18_editor_html(array $st, ?array $preview): string {
    $h = '<section class="panel sz-xl g18-editor" aria-labelledby="g18ed"><h2 id="g18ed">✎ Texte bearbeiten (nur du)</h2>'
        . '<p class="g18-small">Nur reiner Text – HTML wird entfernt. Leerer Text = Platzhalter. Die Schutzsätze hängt die Seite immer selbst an.</p>'
        . '<form method="post" action="g18.php" class="g18-form"><label for="g18Json">JSON einfügen (de/en)</label>'
        . '<textarea id="g18Json" name="json" rows="8" spellcheck="false" data-no-i18n>' . e((string)($preview['json'] ?? '')) . '</textarea>'
        . '<div class="g18-row"><label>Passwort <input type="password" name="password" autocomplete="current-password"></label>'
        . '<label>2FA-Code <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10"></label></div>'
        . '<div class="g18-row"><button type="submit" name="act" value="g18_texts_preview" class="btn btn-sm">👁 Vorschau</button>'
        . '<button type="submit" name="act" value="g18_texts_save" class="btn btn-sm btn-gold">Speichern</button></div></form>';
    if (is_array($preview)) {
        $h .= '<div class="g18-preview" role="status"><h3>Vorschau</h3>';
        foreach ((array)($preview['errors'] ?? []) as $err) $h .= '<p class="g18-msg g18-warn" data-no-i18n>' . e((string)$err) . '</p>';
        $h .= '<table class="g18-table" data-no-i18n><thead><tr><th>Schlüssel</th><th>de</th><th>en</th></tr></thead><tbody>';
        foreach (G18_TEXT_KEYS as $k => $_) {
            $de = $preview['texts']['de'][$k] ?? null; $en = $preview['texts']['en'][$k] ?? null;
            if ($de === null && $en === null) continue;
            $h .= '<tr><td><code>' . e($k) . '</code></td><td>' . ($de === null ? '–' : nl2br(e($de), false)) . '</td><td>' . ($en === null ? '–' : nl2br(e($en), false)) . '</td></tr>';
        }
        $h .= '</tbody></table></div>';
    }
    $h .= '<details class="g18-details"><summary>🤖 Auftrag für Grok (DE + EN) – kopieren, Antwort oben einfügen</summary>'
        . '<textarea readonly rows="12" id="g18Prompt" aria-label="Auftrag für den Textgenerator" data-no-i18n>' . e(g18_text_prompt()) . '</textarea>'
        . '<button type="button" class="btn btn-sm" data-g18-copy="g18Prompt">📋 Kopieren</button></details>';
    $h .= '<details class="g18-details"><summary>Aktueller Stand je Schlüssel</summary><table class="g18-table" data-no-i18n><tbody>';
    foreach (G18_TEXT_KEYS as $k => [$kind]) $h .= '<tr><td><code>' . e($k) . '</code> <span class="g18-small">≤ ' . G18_TEXT_MAX[$kind] . '</span></td><td>' . e(g18_text($k, 'de', $st)) . '</td><td>' . e(g18_text($k, 'en', $st)) . '</td></tr>';
    return $h . '</tbody></table></details></section>';
}
