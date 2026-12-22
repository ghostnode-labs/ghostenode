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
    'matrix'     => ['💬', 'GhostChat (Server)'],
    'nextcloud'  => ['☁️', 'GhostCloud'],
    'docs'       => ['📝', 'GhostPad'],
    'mail'       => ['✉️', 'GhostMail'],
    'fdroid'     => ['📦', 'F-Droid'],
];
/**
 * Dienste, die ihre eigene Seite (Reiter) behalten: Reiter => [Symbol, Name, Recht]. Sie stehen im Untermenü der Dienste und NICHT mehr einzeln im
 * Menü; die alten Adressen (admin.php?tab=dns …) gelten unverändert, das Menü markiert dann „Dienste“. Sichtbar nur mit dem Recht, das der Reiter schon hatte.
 * (Recht null = Sonderprüfung: GhostChat-Verwaltung nur RootAdmin/Besitzerin wie bisher.)
 */
const ZS_DIENST_TABS = [
    'ghostchat' => ['💬', 'GhostChat-Verwaltung', null], 'ghostbot' => ['🤖', 'GhostBot', 'discord.manage'], 'voice' => ['🎙', 'GhostVoice', 'voice.admin'], 'movie' => ['🎬', 'GhostMovie', 'movie.manage'],
    'dns' => ['🌐', 'DNS', 'system.manage'], 'database' => ['🗄️', 'Datenbank', 'database.manage'], 'pma' => ['🗄', 'phpMyAdmin', 'database.admin'],
];
/** Reihenfolge im Untermenü (Schlüssel aus ZS_DIENSTE und ZS_DIENST_TABS gemischt) */
const ZS_MENU_ORDER = ['uebersicht', 'pelican', 'mastodon', 'pixelfed', 'darkroom', 'matrix', 'ghostchat', 'nextcloud', 'docs', 'mail', 'voice', 'movie', 'ghostbot', 'fdroid', 'dns', 'database', 'pma'];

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

/** Ist der Reiter dieses Dienstes für die Person sichtbar? Gleiche Regel wie früher: das Recht des Reiters (GhostChat-Verwaltung: RootAdmin/Besitzerin) */
function zs_tab_visible(string $tab, ?array $me = null): bool {
    $me = $me ?? current_user();
    if (!$me || !isset(ZS_DIENST_TABS[$tab])) return false;
    if ($tab === 'ghostchat') return function_exists('mxa_is_rootadmin') && mxa_is_rootadmin($me);
    $perm = ZS_DIENST_TABS[$tab][2];
    return $perm !== null && can($perm);
}
/** Eigene Unterseiten (Karten dieser Seite), die diese Person sieht: nur mit system.manage (wie der frühere Server-Reiter); Übersicht nur RootAdmin/Besitzerin (wie der frühere Dienste-Reiter); GhostStrip nur wenn eingerichtet bzw. Besitzerin */
function zs_dienst_subs(?array $me = null): array {
    $me = $me ?? current_user();
    if (!$me || !can('system.manage')) return [];
    $out = ZS_DIENSTE;
    if (!function_exists('dst_allowed')) require_once __DIR__ . '/dienste_tab.php';
    if (!dst_allowed($me)) unset($out['uebersicht']);
    // 🔞 GhostStrip: gleiche Regel wie die Karten (sv_darkroom_card: nie in „Ansicht als Rolle“, nur eingerichtet; sv_chat18_card: nur Besitzerin) – sonst kein Hinweis, dass es ihn gibt
    $dr = empty($me['preview']) && ((function_exists('dr_conf') && dr_conf()) || (function_exists('dr_card_is_owner') && dr_card_is_owner($me)) || (function_exists('hb18_card_visible') && hb18_card_visible($me)));   // + 🔞 18+-Sperre (Besitzerin/RootAdmin)
    if (!$dr) unset($out['darkroom']);
    else gn_img_register('zs:darkroom', 'z1');
    return $out;
}
/** Gültige Unterseite aus ?d= (sonst die erste sichtbare); '' wenn die Person keine eigene Unterseite hat */
function zs_dienst_sub(string $d, ?array $me = null): string {
    $subs = zs_dienst_subs($me);
    if (isset($subs[$d])) return $d;
    return (string)(array_key_first($subs) ?? '');
}
/** Alle Einträge des Untermenüs in fester Reihenfolge: Schlüssel => [Symbol, Name, Adresse] (eigene Unterseiten + Reiter anderer Dienste, die die Person sehen darf) */
function zs_dienst_items(?array $me = null): array {
    $me = $me ?? current_user();
    $subs = zs_dienst_subs($me); $out = [];
    foreach (ZS_MENU_ORDER as $k) {
        if (isset($subs[$k])) $out[$k] = [$subs[$k][0], $subs[$k][1], zs_url('dienste', $k)];
        elseif (isset(ZS_DIENST_TABS[$k]) && zs_tab_visible($k, $me)) $out[$k] = [ZS_DIENST_TABS[$k][0], ZS_DIENST_TABS[$k][1], 'admin.php?tab=' . $k];
    }
    return $out;
}
/** Soll der Reiter „Dienste“ in der Navigation stehen? system.manage oder einer der Dienst-Reiter sichtbar */
function zs_dienste_visible(?array $me = null): bool {
    if (can('system.manage')) return true;
    foreach (array_keys(ZS_DIENST_TABS) as $t) if (zs_tab_visible($t, $me)) return true;
    return false;
}

/** Untermenü der Dienste: kompakte Linkleiste, aktuelle Seite mit aria-current */
function zs_submenu_html(array $items, string $cur): string {
    $h = zs_css() . '<nav class="zs-sub" aria-label="Dienste"><ul>';
    foreach ($items as $k => [$ic, $n, $url]) {
        $h .= '<li><a href="' . htmlspecialchars($url) . '"' . ($k === $cur ? ' class="on" aria-current="page"' : '') . '><span aria-hidden="true">' . gn_icon_html($ic, isset(ZS_DIENSTE[$k]) ? 'zs:' . $k : 'tab:' . $k, 18) . '</span> ' . htmlspecialchars($n) . '</a></li>';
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

/** Größenklasse (S/M/L/XL, 4er-Raster) der ersten Karte in $h setzen – Einzelkarten füllen so die Seite, breite Tabellen bekommen Platz (nur Darstellung) */
function zs_size(string $h, string $size): string {
    $n = 0;
    $h = preg_replace('/\bsz-(?:s|m|l|xl)\b/', 'sz-' . $size, $h, 1, $n);
    return $n ? $h : (string)preg_replace('/<div class="panel /', '<div class="panel sz-' . $size . ' ', $h, 1);
}
