<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Unterstützen & Hoster-Hinweis (Besitzerin 2026-12-11) – alles nur Links, keine fremden Skripte, Bilder oder iframes:
 *   A) schwebender Spendenknopf „☕ Tip Us“ unten links (Hauptaktion: Ko-fi; kleiner Pfeil öffnet ein Menü mit der Serverkosten-Spende),
 *   B) Fußzeile „Gehostet bei MC-HOST24 · Affiliate-Link“ (gekennzeichnet, rel=sponsored),
 *   C) Texte/Links der Seite infrastruktur.php und der Karte „Unser Hoster“ auf status.php.
 * Eingehängt zentral in a11y_fix() (inc/core/sitenav.php) – nur auf öffentlichen Inhaltsseiten (SUPPORT_PAGES), nie in der Zentrale,
 * im 18+-Bereich oder auf Seiten mit Seitenleisten. Einstellungen (Admin → System → „Unterstützen & Hoster“):
 *   support_tip_on (1/0), support_kofi_name, support_donate_url, support_aff_on (1/0), support_aff_url.
 * Gestaltung: Hintergrund #323842, Text #fff (11,8:1), Ziel ≥ 36 px (Touch 44 px), Fokus sichtbar, mobil nur das Symbol.
 */

/** Öffentliche Inhaltsseiten ohne eigene Seitenleiste, auf denen Knopf und Fußzeile erscheinen (alles andere: nie) */
const SUPPORT_PAGES = ['index.php', 'downloads.php', 'changelog.php', 'Roadmap.php', 'market.php', 'poster.php', 'events.php', 'wiki.php', 'status.php', 'infrastruktur.php', 'lizenzen.php',
    'api.php', 'themes.php', 'uebersetzen.php', 'doku.php', 'hilfe.php', 'datenschutz.php', 'archiv.php', 'contests.php', 'showcase.php', 'tutorials.php', 'gamehub.php', 'collab.php', 'pcbau.php',
    'countdown.php', 'fdroid.php', 'assets.php', 'creator.php', 'newsletter.php', 'feedback.php', 'moderation.php', 'design.php', 'linkcheck.php', 'search.php'];
/** Nie: Zentrale, Datenbank-Anmeldung, 18+-Bereiche (nsfw/daten18/regeln18, Medien mit 18+-Schalter) – hat Vorrang vor SUPPORT_PAGES */
const SUPPORT_NEVER = ['admin.php', 'pma.php', 'postfach.php', 'nsfw.php', 'darkroom-gate.php', 'chatadmin-gate.php', 'gchat-gate.php', 'gchat.php', 'gchat-einlass.php', 'strip.php', 'stripapi.php', 'g18.php', 'g18api.php', 'daten18.php', 'regeln18.php', 'medien.php', 'nexus.php', 'nexusclubs.php', 'nexuswiki.php', 'dashboard.php', 'me.php', 'u.php'];

const SUPPORT_DEFAULT_KOFI = 'ghostnodelabs';
const SUPPORT_DEFAULT_DONATE = 'https://mc-host24.de/donate/ghostnode';
const SUPPORT_DEFAULT_AFF = 'https://mc-host24.de/cmp/195074';

/** Nur https-Adressen ohne Anführungszeichen/Leerzeichen/Steuerzeichen (landen in href) */
function support_url_ok(string $u): bool {
    return (bool)preg_match('#^https://[a-z0-9]([a-z0-9.-]{0,120}[a-z0-9])?(:\d{2,5})?(/[A-Za-z0-9._~%/+@:=,;!$&*()-]{0,200})?(\?[A-Za-z0-9._~%/+@:=,;!$&*()-]{0,200})?$#iD', $u);
}
function support_kofi_name_ok(string $n): bool { return (bool)preg_match('/^[A-Za-z0-9_.-]{2,40}$/', $n); }

/** Einstellungen mit geprüften Rückfallwerten: ['tip' => bool, 'kofi' => url, 'donate' => url, 'aff' => bool, 'aff_url' => url] */
function support_cfg(): array {
    $name = trim(setting('support_kofi_name', ''));
    $don = trim(setting('support_donate_url', ''));
    $aff = trim(setting('support_aff_url', ''));
    return [
        'tip' => setting('support_tip_on', '1') !== '0',
        'kofi' => 'https://ko-fi.com/' . (support_kofi_name_ok($name) ? $name : SUPPORT_DEFAULT_KOFI),
        'donate' => support_url_ok($don) ? $don : SUPPORT_DEFAULT_DONATE,
        'aff' => setting('support_aff_on', '1') !== '0',
        'aff_url' => support_url_ok($aff) ? $aff : SUPPORT_DEFAULT_AFF,
    ];
}

/** Admin: Einstellungen speichern (ungültige Eingaben → Standard) */
function support_save(array $in): void {
    set_setting('support_tip_on', !empty($in['support_tip_on']) ? '1' : '0');
    set_setting('support_aff_on', !empty($in['support_aff_on']) ? '1' : '0');
    $n = trim((string)($in['support_kofi_name'] ?? ''));
    set_setting('support_kofi_name', support_kofi_name_ok($n) ? $n : '');
    $d = trim((string)($in['support_donate_url'] ?? ''));
    set_setting('support_donate_url', support_url_ok($d) ? $d : '');
    $a = trim((string)($in['support_aff_url'] ?? ''));
    set_setting('support_aff_url', support_url_ok($a) ? $a : '');
}

function support_page_ok(string $script): bool {
    return !in_array($script, SUPPORT_NEVER, true) && in_array($script, SUPPORT_PAGES, true);
}

const SUPPORT_AFF_NOTE = 'Wir erhalten eine Provision, wenn du über diesen Link bestellst – für dich ändert sich am Preis nichts.';
/** Besitzerin 2026-12-12: Ko-fi und Spenden sind freiwillig und geben nichts – Gameserver und mehr Speicher gibt es nur auf Antrag */
const SUPPORT_VOLUNTARY_NOTE = 'Freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung.';
const SUPPORT_DONATE_NOTE = 'Geht direkt als Guthaben an unseren Server bei MC-HOST24 – keine Supporter-Vorteile, da wir die Spende nicht zuordnen können. Bezahlung über externe Anbieter (u. a. US-Anbieter Stripe/PayPal).';

function support_button_html(array $c): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    return '<div class="gn-tip" id="gn-tip">'
        . '<a class="gn-tip-main" href="' . $h($c['kofi']) . '" target="_blank" rel="noopener noreferrer" title="' . $h(SUPPORT_VOLUNTARY_NOTE) . '" aria-label="Tip Us – Ko-fi, öffnet in neuem Tab"><span aria-hidden="true">' . gn_ui('herz') . '</span><span class="gn-tip-t">Tip Us</span></a>'
        . '<button type="button" class="gn-tip-more" aria-expanded="false" aria-controls="gn-tip-menu" aria-label="Weitere Möglichkeiten zu unterstützen"><span aria-hidden="true">▴</span></button>'
        . '<div class="gn-tip-menu" id="gn-tip-menu" role="group" aria-label="Weitere Möglichkeiten zu unterstützen">'
        . '<p>' . $h(SUPPORT_VOLUNTARY_NOTE) . '</p>'
        . '<a href="' . $h($c['donate']) . '" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">' . gn_ui('monitor') . '</span> <span>Serverkosten direkt unterstützen</span></a>'
        . '<p>' . $h(SUPPORT_DONATE_NOTE) . '</p></div></div>';
}

function support_footer_html(array $c): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    return '<footer class="gn-sfoot' . ($c['tip'] ? ' has-tip' : '') . '" aria-label="Hoster"><p><span aria-hidden="true">' . gn_ui('monitor') . '</span> <a href="infrastruktur.php">Gehostet bei MC-HOST24</a> · '
        . '<a href="' . $h($c['aff_url']) . '" target="_blank" rel="noopener sponsored" title="' . $h(SUPPORT_AFF_NOTE) . '">Affiliate-Link</a></p>'
        . '<p class="gn-sfoot-s">' . $h(SUPPORT_AFF_NOTE) . '</p></footer>';
}

/** Knopf + Fußzeile in die fertige Seite einsetzen (vor </body>); wirft nie, ändert nichts auf nicht erlaubten Seiten oder bei Doppelaufruf */
function support_inject(string $buf, string $script): string {
    try {
        if (function_exists('dbg_inject')) $buf = dbg_inject($buf);   // 🐞 debug.panel (nur mit Recht)
        if (!support_page_ok($script) || strpos($buf, 'class="gn-tip"') !== false || strpos($buf, 'class="gn-sfoot') !== false) return $buf;
        $bp = strripos($buf, '</body>');
        if ($bp === false) return $buf;
        $c = support_cfg();
        if (!$c['tip'] && !$c['aff']) return $buf;
        $v = static fn(string $f) => (int)(@filemtime(APP_ROOT . '/' . $f) ?: 1);
        $add = ($c['aff'] ? support_footer_html($c) : '') . ($c['tip'] ? support_button_html($c) : '')
            . '<link rel="stylesheet" href="assets/css/support.css?v=' . $v('assets/css/support.css') . '">'
            . ($c['tip'] ? '<script src="assets/js/support.js?v=' . $v('assets/js/support.js') . '" defer></script>' : '');
        return substr($buf, 0, $bp) . $add . substr($buf, $bp);
    } catch (Throwable $e) {
        error_log('support: ' . $e->getMessage());
        return $buf;
    }
}
