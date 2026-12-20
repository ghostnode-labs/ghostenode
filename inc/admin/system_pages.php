<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → Gruppe „🖥️ System“: eigene Seiten statt einer langen Server-Seite (Besitzerin, 2026-12-20).
 *   🖥 Server (server) · 💾 Backup (backup) · 🗄 Speicher (speicher) · 🧩 Dienste (dienste, Unterseite ?d=…) · 🛡 VPN & Firewall (vpn) · 👑 RootAdmin (rootadmin, Gruppe „Benutzer & Rechte“).
 * Reine Darstellung: Jede Karte behält ihre eigenen Rechte-/Besitzerin-/RootAdmin-Prüfungen, jede POST-Aktion ihren Handler (admin.php $perm_for + guard_post).
 * Diese Datei kennt nur: Unterseiten, Rücksprung nach dem Speichern (Formularfelder tab + back_q), alte Adressen/Anker → neue Seite.
 */

/** Eigene Reiter der Gruppe „System“ ohne eigene Datei (Ansicht: admin_server_view in server_tab.php); alle wie bisher mit Recht system.manage */
const SYS_ADMIN_TABS = ['vpn' => ['🛡', 'VPN & Firewall', 'system.manage'], 'rootadmin' => ['👑', 'RootAdmin', 'system.manage']];

/** Unterseiten von „🧩 Dienste“: Schlüssel => [Symbol, Name]. Jede Dienste-Karte steht auf genau einer. */
const ZS_DIENSTE = [
    'uebersicht' => ['🧩', 'Übersicht'],
    'pelican'    => ['🎮', 'GhostServers'],
    'mastodon'   => ['🐘', 'GhostSocials'],
    'pixelfed'   => ['📷', 'GhostPictures'],
    'darkroom'   => ['🔞', 'GhostStrip'],
    'matrix'     => ['💬', 'GhostChat'],
    'nextcloud'  => ['☁️', 'GhostCloud'],
    'docs'       => ['📝', 'GhostPad'],
    'mail'       => ['✉️', 'GhostMail'],
    'fdroid'     => ['📦', 'F-Droid'],
];
/** Eigene Reiter anderer Dienste (Verwaltung unverändert dort): Reiter => Name – die Übersicht verlinkt sie, wenn die Person den Reiter sieht */
const ZS_DIENST_LINKS = ['ghostchat' => ['💬', 'GhostChat-Verwaltung (Synapse)'], 'ghostbot' => ['🤖', 'GhostBot'], 'dns' => ['🌐', 'DNS (eigene Nameserver)'],
    'database' => ['🗄️', 'Datenbank'], 'pma' => ['🗄', 'phpMyAdmin'], 'voice' => ['🎙', 'GhostVoice'], 'movie' => ['🎬', 'GhostMovie']];
/** Alte Adresse (Anker nach #) → [Reiter, Unterseite]. Der Anker bleibt gleich; ein Mini-Skript springt von der alten Seite dorthin. */
const ZS_LEGACY_ANCHORS = [
    'sv-matrix-admin' => ['dienste', 'matrix'], 'nc-werkzeuge' => ['dienste', 'nextcloud'], 'docs_supporter_mb' => ['dienste', 'docs'],
    'sv-su' => ['rootadmin', ''], 'sv-vpn' => ['vpn', ''], 'sv-fw' => ['vpn', ''], 'svFwForm' => ['vpn', ''],
    'zusatzspeicher' => ['speicher', ''], 'cloud-import' => ['speicher', ''],
];

/** Aktuelle Seite (für den Rücksprung nach dem Speichern): [Reiter, Unterseite] */
function zs_ctx(?string $tab = null, string $sub = ''): array {
    static $c = ['server', ''];
    if ($tab !== null) $c = [$tab, $sub];
    return $c;
}
/** Versteckte Felder jedes Karten-Formulars: zurück auf genau die Seite, auf der die Karte steht (admin.php liest tab und back_q) */
function zs_tab_fields(): string {
    [$t, $d] = zs_ctx();
    return '<input type="hidden" name="tab" value="' . htmlspecialchars($t, ENT_QUOTES) . '">'
        . ($d !== '' ? '<input type="hidden" name="back_q" value="d=' . htmlspecialchars($d, ENT_QUOTES) . '">' : '');
}
/** Adresse einer Seite */
function zs_url(string $tab, string $sub = ''): string { return 'admin.php?tab=' . $tab . ($sub !== '' ? '&d=' . $sub : ''); }

/** Gültige Unterseite aus ?d= (Standard: Übersicht für RootAdmin/Besitzerin, sonst die erste weitere) */
function zs_dienst_sub(string $d, ?array $me = null): string {
    $subs = zs_dienst_subs($me);
    if (isset($subs[$d])) return $d;
    return (string)array_key_first($subs);
}
/** Unterseiten, die diese Person sieht: Übersicht nur RootAdmin/Besitzerin (wie der frühere Reiter), GhostStrip nur wenn der Dienst eingerichtet ist bzw. für die Besitzerin */
function zs_dienst_subs(?array $me = null): array {
    $me = $me ?? current_user();
    $out = ZS_DIENSTE;
    if (!function_exists('dst_allowed')) require_once __DIR__ . '/dienste_tab.php';
    if (!dst_allowed($me)) unset($out['uebersicht']);
    if (function_exists('dr_conf') && !dr_conf() && !(function_exists('dr_card_is_owner') && dr_card_is_owner($me))) unset($out['darkroom']);
    return $out;
}

/** Untermenü der Dienste: kompakte Linkleiste, aktuelle Seite mit aria-current */
function zs_submenu_html(array $subs, string $cur): string {
    $h = '<nav class="zs-sub" aria-label="Dienste"><ul>';
    foreach ($subs as $k => [$ic, $n]) {
        $h .= '<li><a href="' . htmlspecialchars(zs_url('dienste', $k)) . '"' . ($k === $cur ? ' class="on" aria-current="page"' : '') . '><span aria-hidden="true">' . $ic . '</span> ' . htmlspecialchars($n) . '</a></li>';
    }
    return $h . '</ul></nav>';
}
function zs_css(): string {
    return '<style>.zs-sub{margin:0 0 14px}.zs-sub ul{list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;gap:6px}'
        . '.zs-sub a{display:inline-flex;align-items:center;gap:6px;min-height:32px;padding:4px 12px;border:1px solid rgba(56,213,230,.25);border-radius:999px;text-decoration:none;color:var(--text,inherit);font-size:.85rem}'
        . '.zs-sub a:hover{border-color:var(--accent-cyan)}.zs-sub a.on{background:rgba(56,213,230,.14);border-color:var(--accent-cyan);font-weight:700}.zs-sub a:focus-visible{outline:2px solid var(--accent-gold);outline-offset:2px}'
        . '@media (pointer:coarse){.zs-sub a{min-height:44px}}.zs-links{display:flex;flex-wrap:wrap;gap:6px}</style>';
}
/** Skript für alte Adressen mit Anker (admin.php?tab=server#sv-su …): springt zur neuen Seite. Die Zuordnung steht als data-Attribut (kein Inline-Skript). */
function zs_legacy_script(): string {
    $map = [];
    foreach (ZS_LEGACY_ANCHORS as $a => [$t, $d]) $map[$a] = zs_url($t, $d);
    return '<script src="assets/js/zsys-legacy.js?v=' . (int)@filemtime(APP_ROOT . '/assets/js/zsys-legacy.js') . '" data-map="' . htmlspecialchars((string)json_encode($map), ENT_QUOTES) . '"></script>';
}
