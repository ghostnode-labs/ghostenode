<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 18+-Sperre – EIN Hebel mit drei Stufen für den ganzen 18+-Bereich (Besitzerin 2026-12-20, eigene Umsetzung).
 *
 *   Stufe 1  „🔒 Nur noch Team“        18+ nur für Team (Besitzerin, RootAdmin, jedes Konto mit einem Zentrale-/Admin-/Moderations-Recht), die
 *                                       ZUSÄTZLICH das normale 18+-Tor bestehen (Verified 18+, NSFW an, kein Not-Aus …). Alle anderen: so, als gäbe es 18+ nicht.
 *   Stufe 2  „🔞 18+ verifiziert“      heutiges Verhalten – STANDARD (auch wenn die Einstellung fehlt oder unlesbar ist, außer Fehler → Stufe 1, fail closed).
 *   Stufe 3  „🚪 Offen mit Warnung“    Jugendschutz (JMStV: pornografische Inhalte nur in geschlossener Benutzergruppe mit echter Altersprüfung):
 *                                       Stufe 3 öffnet KEINEN 18+-Inhalt für Unverifizierte. Gäste und angemeldete Unverifizierte, die eine 18+-Adresse
 *                                       aufrufen, bekommen statt „nichts“ eine Warn-/Einstiegsseite („Ab hier 18+ – Zugang nur nach Altersprüfung“) mit
 *                                       Konto anlegen + Alter prüfen / Anmelden / Zurück. Kein Inhalt, kein Bild, kein Titel, noindex, nicht in Suche, Feeds,
 *                                       OG-Daten, Sitemap, site-dict.js, öffentlichen APIs oder Föderation. Gelockert wird NUR „niemand darf wissen,
 *                                       dass es die Adresse gibt“ für direkte 18+-Adressen – nichts anderes.
 *
 * Fehlerseite „403 · 18+“ (Besitzerin 2026-12-23): auch in Stufe 2 bekommen Gäste und Ungeprüfte an direkten 18+-Adressen diese Seite (ohne Registrierung)
 * statt der bloßen Weiterleitung. In Stufe 1 bleibt alles so, als gäbe es 18+ nicht.
 * Not-Aus (Panik) gilt vor JEDER Stufe (bei Not-Aus keine Warnseite, alles wie bisher zu). Ein-Klick-Privat, 18+-Auszeit, Safeword bleiben unverändert.
 * Wo die Stufe wirkt (die EINE Stelle je Weg, alle 18+-Flächen hängen dahinter):
 *   v18_allowed()        inc/modules/age18acc.php   → botsso_verified18 → Webseite, Ghost18, Darkroom/GhostStrip, Medien-NSFW, Regeln, 18++, Telegram, Bot-Tor,
 *                                                      Rolle „verified18“ (GhostChat-🔞-Räume über den Abgleich), 18+-Hilfeblöcke
 *   nx_nsfw_allowed()    inc/modules/nexusacct.php  → App-Endpunkte (nexusacct, Toy-Relay, Nexus Web, Clubs, Partner-Abfragen)
 *   g18_gate_base()      inc/modules/ghost18.php    → Ghost18 (eigener Grund „team“)
 *   nsfw_visible()       inc/core/auth.php          → NSFW-Links in Link-Hubs/Suche (immer v18_allowed; Stufe 1 damit nur Team)
 * Seite „403 · 18+“ (Stufe 2 und 3): g18.php, regeln18.php, nsfw.php, medien.php?modus=nsfw, strip.php, chat18.php (Gäste + Ungeprüfte), daten18.php (nur Gäste).
 * Bilder, JSON-Aktionen, APIs und unbekannte Quellen antworten weiter neutral – dort nie ein 18+-Hinweis.
 * Umschalten: nur Besitzerin und RootAdmin (serverseitig, eigene 2FA-Anmeldung, eigenes Verified 18+), Protokoll mit alt → neu; Stufe 3 nur mit
 * Bestätigungshaken; danach ist die Aufgabe „roles“ (Rolle „Verified 18+“) sofort fällig. Gespeichert in der
 * Einstellung „adult_stage“ (additiv, SQLite + MySQL, fehlend = 2). Karte: inc/admin/hebel18_card.php.
 */

const HB18_KEY = 'adult_stage';
const HB18_TEAM = 1;
const HB18_VERIFIED = 2;
const HB18_WARN = 3;
const HB18_CONFIRM3 = 'Verstanden: Gäste sehen nur eine Warnseite, keine 18+-Inhalte';
/** Anzeige: Stufe => [Symbol, Name, Erklärung] */
const HB18_STAGES = [
    1 => ['🔒', 'Nur noch Team', '18+ nur für Team (Besitzerin, RootAdmin, Konten mit Zentrale-/Moderations-Recht) – und nur mit bestandenem 18+-Tor. Alle anderen bekommen kein 18+ (auch nicht mit Verified 18+).'],
    2 => ['🔞', '18+ verifiziert', 'Standard: 18+ für alle, die das 18+-Tor bestehen (Verified 18+, NSFW an, kein Not-Aus). Andere sehen an 18+-Adressen die Fehlerseite „403 · 18+“.'],
    3 => ['🚪', 'Offen mit Warnung', 'Gäste sehen an 18+-Adressen eine Warnseite mit Registrierung + Altersprüfung – keine Inhalte (Jugendschutz).'],
];
/** Rechte, die ein Konto zum „Team“ machen (zusätzlich: jedes Recht, das auf „.moderate“ endet, Besitzerin und RootAdmin) */
const HB18_TEAM_PERMS = ['admin.access', 'users.view', 'users.manage', 'roles.manage', 'system.manage', 'audit.view', 'audit.export', 'security.manage', 'sessions.manage',
    'bans.manage', 'automod.review', 'automod.manage', 'tutorials.review', 'feedback.manage', 'gameserver.approve', 'nexus.community', 'nexus.age', 'market.manage',
    'contests.manage', 'mail.admin', 'admin.mail.read', 'admin.mail.write', 'status.manage', 'announce.manage', 'database.manage', 'database.admin', 'vrcgroup.ban'];

/** Aktuelle Stufe 1..3. Fehlt die Einstellung oder ist der Wert unbekannt → 2 (Standard); Lesefehler → 1 (fail closed). */
function hb18_stage(): int {
    try {
        $v = trim(setting(HB18_KEY, ''));
        return in_array($v, ['1', '2', '3'], true) ? (int)$v : HB18_VERIFIED;
    } catch (Throwable $e) { return HB18_TEAM; }
}
/** Kurztext der Stufe für Zentrale/Status, z. B. „🔞 18+ verifiziert“ */
function hb18_label(?int $stage = null): string {
    $s = HB18_STAGES[$stage ?? hb18_stage()] ?? HB18_STAGES[HB18_VERIFIED];
    return $s[0] . ' ' . $s[1];
}

/** Gehört das Konto zum Team? Besitzerin, RootAdmin (Server-Liste) oder ein Team-Recht. „Ansicht als Rolle“ → nie. Fehler → nein. */
function hb18_team_uid(int $uid, ?array $u = null): bool {
    try {
        if ($uid <= 0) return false;
        if ($u !== null && !empty($u['preview'])) return false;
        $o = function_exists('roles_owner_id') ? roles_owner_id() : 0;
        if ($o > 0 && $uid === $o) return true;
        $full = user_load($uid);
        if (!$full || !(int)$full['active']) return false;
        if (roles_is_superuser($full)) return true;
        $perms = ($u !== null && isset($u['permissions'])) ? (array)$u['permissions'] : roles_user_permissions($uid);
        foreach ($perms as $p) {
            $p = (string)$p;
            if (in_array($p, HB18_TEAM_PERMS, true) || str_ends_with($p, '.moderate')) return true;
        }
        return false;
    } catch (Throwable $e) { return false; }
}
/** Stufentor je Konto: nur Stufe 1 schränkt ein (Team nötig). Ändert nie etwas an den übrigen Prüfungen. */
function hb18_user_ok(int $uid, ?array $u = null): bool {
    return hb18_stage() !== HB18_TEAM || hb18_team_uid($uid, $u);
}
/** Site-Konten, die zu einem Nexus-Konto gehören: gn_<Nr.> → genau dieses; VRChat-Konto → alle damit verbundenen Webseiten-Konten (leer = keines) */
function hb18_nexus_uids(string $vid): array {
    $vid = strtolower(trim($vid));
    if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $vid, $m)) return [(int)$m[1]];
    if ($vid === '') return [];
    if (!function_exists('vrc_users_for')) require_once __DIR__ . '/vrchat.php';
    return vrc_users_for($vid);
}
/** Stufentor für ein Nexus-Konto (App-Endpunkte): Stufe 1 → ALLE verbundenen Webseiten-Konten müssen Team sein, mindestens eines; Fehler/kein Konto → nein */
function hb18_nexus_ok(array $a): bool {
    if (hb18_stage() !== HB18_TEAM) return true;
    try {
        $uids = hb18_nexus_uids((string)($a['vrc_id'] ?? ''));
        if (!$uids) return false;
        foreach ($uids as $uid) if (!hb18_team_uid((int)$uid)) return false;
        return true;
    } catch (Throwable $e) { return false; }
}

// ---------------------------------------------------------------- Stufe 2 und 3: Seite „403 · 18+“

/** Bekommt diese Anfrage die Seite „403 · 18+“? Stufe 2 oder 3, KEIN Not-Aus, und die Person ist nicht (gültig) Verified 18+ – Gäste oder Angemeldete ohne Altersprüfung */
function hb18_warn_applies(?array $me): bool {
    try {
        if (!in_array(hb18_stage(), [HB18_VERIFIED, HB18_WARN], true)) return false;
        if (function_exists('nx_panic_on') ? nx_panic_on() : setting('discord_nsfw_off', '') === '1') return false;   // Not-Aus gewinnt immer
        if (!$me || empty($me['id'])) return true;
        if (!empty($me['preview'])) return false;
        require_once __DIR__ . '/age18acc.php'; require_once __DIR__ . '/bans.php';
        $uid = (int)$me['id']; $a = acc18_nexus($uid);
        if (acc18_service_flag($uid) || ban_user_banned($uid) || ($a && !empty($a['banned']))) return false;   // gebannt oder Dienst-Konto: wie bisher (eine Altersprüfung hilft dort nicht)
        return !v18_valid_uid($uid);   // geprüfte Personen (auch mit NSFW aus/Privat) behalten ihre bisherigen Hinweise
    } catch (Throwable $e) { return false; }
}
/** Zieladresse des Rücksprungs: nur der Dateiname (nie Abschnitt/Query – nichts aus der Anfrage wird gespiegelt) */
function hb18_next(string $script): string {
    $b = basename($script);
    return preg_match('/^[A-Za-z0-9_\-]+\.php$/', $b) ? $b : 'index.php';
}
/**
 * Warn-/Einstiegsseite (HTML). KEIN 18+-Inhalt, kein Titel/Bild/Vorschau – nur der feste Hinweis und die Wege zur Altersprüfung.
 * Gast: Anmelden, Zurück – in Stufe 3 zusätzlich Konto anlegen + Alter prüfen. Angemeldet ohne Altersprüfung: Alter prüfen (Mein Bereich), Zurück.
 */
function hb18_warn_html(?array $me, string $script): string {
    $next = hb18_next($script);
    $guest = !$me || empty($me['id']);
    $open = hb18_stage() === HB18_WARN;
    $btn = static fn(string $href, string $label, string $cls = '') => '<a class="btn ' . $cls . '" href="' . e($href) . '">' . e($label) . '</a>';
    $acts = $guest
        ? ($open ? $btn('admin.php?signup=1&next=me.php', 'Konto anlegen + Alter prüfen', 'btn-danger') : '') . $btn('admin.php?next=' . rawurlencode($next), 'Anmelden', 'btn-gold')
        : $btn('me.php#age', 'Alter prüfen', 'btn-danger');
    $acts .= $btn('index.php', 'Zurück');
    return '<!DOCTYPE html><html lang="de" data-no-sitenav><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex, nofollow, noarchive"><meta name="referrer" content="same-origin"><title>403 – ab 18 · GhostNode</title>'
        . (function_exists('emoji_favicon') ? emoji_favicon('sicherheit') : '')
        . '<link rel="stylesheet" href="assets/css/tokens.css"><link rel="stylesheet" href="assets/css/components.css"><link rel="stylesheet" href="assets/css/hud.css"><link rel="stylesheet" href="assets/css/hig.css">'
        . '<style>body.hb18{display:block;padding:0;margin:0;min-height:100vh}.hb18-wrap{box-sizing:border-box;width:100%;min-height:100vh;display:grid;place-items:center;padding:20px clamp(16px,4vw,64px)}'
        . '.hb18-card{box-sizing:border-box;width:100%;max-width:640px;border:1px solid #ff5d73;border-radius:12px;background:var(--panel-bg,#0e1620);padding:24px clamp(16px,4vw,32px)}'
        . '.hb18-card{text-align:center}.hb18-code{display:flex;align-items:center;justify-content:center;gap:clamp(14px,4vw,28px);margin:0 0 18px;font-weight:800;line-height:1}'
        . '.hb18-num{font-size:clamp(4rem,18vw,7rem);letter-spacing:.04em;color:var(--text-main,#e2e8f0)}.hb18-age{box-sizing:border-box;width:clamp(76px,20vw,116px);aspect-ratio:1;display:grid;place-items:center;border:clamp(6px,1.6vw,9px) solid #ff5d73;border-radius:50%;font-size:clamp(1.5rem,6vw,2.4rem);color:var(--text-main,#e2e8f0)}'
        . '.hb18-card h1{margin:0 0 10px;font-size:1.5rem;line-height:1.3;overflow-wrap:anywhere}.hb18-card p{margin:0 0 10px;line-height:1.6;overflow-wrap:anywhere}'
        . '.hb18-row{display:flex;flex-wrap:wrap;justify-content:center;gap:10px;margin-top:20px}.hb18-row .btn{min-height:44px;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;text-decoration:none}'
        . '.hb18-muted{color:var(--text-muted,#8696ab);font-size:.8125rem}</style></head>'
        . '<body class="hb18"><main class="hb18-wrap" id="main"><section class="hb18-card" role="alert" aria-labelledby="hb18t">'
        . '<div class="hb18-code" aria-hidden="true"><span class="hb18-num">403</span><span class="hb18-age">18+</span></div>'
        . '<h1 id="hb18t">Ab hier 18+ – Zugang nur nach Altersprüfung</h1>'
        . '<p>Dieser Bereich ist nur für volljährige Personen mit bestandener Altersprüfung. Ohne Prüfung gibt es hier nichts zu sehen.</p>'
        . ($guest ? '<p class="hb18-muted">' . ($open ? 'Du brauchst ein GhostNode-Konto. Danach prüfst du dein Alter (über VRChat oder per Ausweis mit Video-Prüfung).' : 'Du hast ein Konto mit bestandener Altersprüfung? Dann melde dich an.') . '</p>'
            : '<p class="hb18-muted">Dein Konto hat noch keine bestandene Altersprüfung. Du kannst sie unter „Mein Bereich“ starten.</p>')
        . '<p class="hb18-muted" lang="en">Adults only (18+) – age verification required.</p>'
        . '<div class="hb18-row">' . $acts . '</div></section></main></body></html>';
}
/** Auf einer 18+-Adresse: Gast oder ungeprüft → Seite „403 · 18+“ (403, noindex, no-store) und Ende. Sonst nichts (die Seite verhält sich wie bisher). */
function hb18_warn_exit(?array $me, string $script): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;   // nur echte Seitenaufrufe – Formulare, HEAD & Co. antworten wie bisher
    if (!hb18_warn_applies($me)) return;
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: same-origin');
    }
    echo hb18_warn_html($me, $script);
    exit;
}

// ---------------------------------------------------------------- Umschalten (Zentrale)

/** Darf diese Person die Stufe ändern? Nur Besitzerin und RootAdmin (roles_is_owner), nie „Ansicht als Rolle“, mit eigenem gültigem Verified 18+ */
function hb18_can_switch(?array $u): bool {
    try {
        if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
        if (!roles_is_owner($u)) return false;
        require_once __DIR__ . '/age18acc.php';
        return v18_valid_uid((int)$u['id']);
    } catch (Throwable $e) { return false; }
}
/** Stufe setzen: nur hb18_can_switch; Stufe 3 nur mit Bestätigung; Protokoll alt → neu (18+-Protokoll). Meldung oder InvalidArgumentException. */
function hb18_set(?array $me, int $stage, bool $confirm3): string {
    require_once __DIR__ . '/age18acc.php';
    $log = static function (string $a, string $detail, string $lvl) use ($me): void {
        acc18_log($a, ['actor_id' => (int)($me['id'] ?? 0) ?: null, 'actor' => (string)($me['username'] ?? '?'), 'detail' => $detail, 'level' => $lvl, 'result' => $lvl === 'info' ? 'ok' : 'abgelehnt']);
    };
    if (!hb18_can_switch($me)) {
        $log('18+-Sperre ändern abgelehnt', 'Stufe ' . $stage . ' – nicht Besitzerin/RootAdmin', 'warn');
        throw new InvalidArgumentException('Die 18+-Sperre schalten nur die Besitzerin und RootAdmins (mit eigenem Verified 18+).');
    }
    if (!function_exists('twofa_admin_ok') || !twofa_admin_ok($me)) {   // wie alle 18+-Verwaltungsaktionen (adult_stepup_require): Konto mit 2FA + diese Anmeldung mit 2FA
        $log('18+-Sperre ändern abgelehnt', 'Stufe ' . $stage . ' – Anmeldung ohne 2FA', 'warn');
        throw new InvalidArgumentException(function_exists('twofa_admin_reason') ? twofa_admin_reason($me) : 'Bitte mit Zwei-Faktor anmelden.');
    }
    if (!isset(HB18_STAGES[$stage])) throw new InvalidArgumentException('Unbekannte Stufe.');
    if ($stage === HB18_WARN && !$confirm3) {
        $log('18+-Sperre ändern abgelehnt', 'Stufe 3 ohne Bestätigung', 'warn');
        throw new InvalidArgumentException('Stufe 3 braucht den Haken: „' . HB18_CONFIRM3 . '“.');
    }
    $old = hb18_stage();
    if ($old === $stage && trim(setting(HB18_KEY, '')) === (string)$stage) return 'Die Sperre steht schon auf „' . hb18_label($stage) . '“.';
    set_setting(HB18_KEY, (string)$stage);
    try { require_once __DIR__ . '/sozapi.php'; sozapi_state_changed('lever'); } catch (Throwable $e) { /* GhostSocials-Meldung optional */ }
    // Rolle „Verified 18+“ (Anzeige, gibt nie Zugang) zeitnah angleichen: Aufgabe „roles“ beim nächsten Lauf fällig machen (Zugang selbst prüft jedes Tor sofort live)
    try { set_setting('task_roles_last', '0'); } catch (Throwable $e) { /* Abgleich läuft spätestens zur normalen Zeit */ }
    $log('18+-Sperre geändert', 'Stufe ' . $old . ' → ' . $stage . ' (' . HB18_STAGES[$old][1] . ' → ' . HB18_STAGES[$stage][1] . ')', 'info');
    return 'Die 18+-Sperre steht jetzt auf „' . hb18_label($stage) . '“.' . ($stage === HB18_TEAM ? ' Alle außer dem Team verlieren den Zugang sofort; die Rolle „Verified 18+“ folgt beim nächsten Abgleich (wenige Minuten).' : '');
}
