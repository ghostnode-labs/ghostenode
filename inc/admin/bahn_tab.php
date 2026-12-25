<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „GhostPlaner – Bahn“ (inc/modules/bahn.php): Schalter an/aus, Verbrauch heute, Pause der Quelle. Sichtbar und änderbar
 * nur mit system.manage (Ändern zusätzlich nur mit Zwei-Faktor-Anmeldung), protokolliert.
 */
require_once __DIR__ . '/../modules/bahn.php';

const BAHN_ADMIN_TABS = ['bahn' => ['🚆', 'GhostPlaner – Bahn', 'system.manage']];
const BAHN_ADMIN_ACTIONS = ['bahn_settings' => 'system.manage'];

function admin_bahn_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    if ($act !== 'bahn_settings') throw new InvalidArgumentException('Unbekannte Aktion.');
    if (!$me || !empty($me['preview']) || !in_array('system.manage', (array)($me['permissions'] ?? []), true)) throw new InvalidArgumentException('Dafür fehlt deiner Rolle das Recht „System“.');
    if (!twofa_session_2fa($me)) throw new InvalidArgumentException('Die Fahrplansuche einstellen geht nur mit einer Anmeldung mit Zwei-Faktor.');
    $on = !empty($in['on']);
    set_setting('bahn_on', $on ? '1' : '0');
    audit('GhostPlaner Bahn', $on ? 'eingeschaltet' : 'ausgeschaltet', 'info');
    return 'Gespeichert.';
}

function admin_bahn_view(?array $me = null): void {
    if (!can('system.manage')) return;
    $num = fn(int $n) => number_format($n, 0, ',', '.');
    $day = bahn_period('day');
    $url = bahn_site_url();
    $pause = bahn_paused_until();
    echo '<style>.bha-f{margin:0;display:flex;flex-direction:column;align-items:flex-start;gap:10px}@media (pointer:coarse){.bha-f .btn{min-height:44px}}</style><div class="gna-grid">';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Einstellungen</span></div>'
        . '<form method="POST" action="admin.php?tab=bahn" class="bha-f"><input type="hidden" name="tab" value="bahn"><input type="hidden" name="action" value="bahn_settings">'
        . '<label><input type="checkbox" name="on" value="1"' . (bahn_enabled() ? ' checked' : '') . '> Fahrplansuche ist eingeschaltet</label>'
        . '<p>Seite: <a href="bahn.php">bahn.php</a> (Recht „GhostPlaner“, noch nicht im Menü).</p>'
        . '<p>Die Quelle Transitous erlaubt nur nicht kommerzielle, quelloffene Nutzung. Vor größerer Nutzung dort nachfragen.</p>'
        . '<button class="btn">Speichern</button></form></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Verbrauch heute</span></div>'
        . '<p>Abrufe: <span data-no-i18n>' . $num(bahn_used('all', $day)) . ' / ' . $num(BAHN_LIMITS['all_day']) . '</span></p>'
        . '<p>Davon Verbindungssuchen: <span data-no-i18n>' . $num(bahn_used('plan', $day)) . ' / ' . $num(BAHN_LIMITS['all_plan_day']) . '</span></p>'
        . '<p>Antworten aus dem Zwischenspeicher zählen nicht.</p></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Quelle</span></div>'
        . '<p>' . ($pause ? 'Pause bis ' . e((new DateTimeImmutable('@' . $pause))->setTimezone(new DateTimeZone(BAHN_TZ))->format('H:i')) . ' Uhr (die Quelle war überlastet).' : 'Keine Pause.') . '</p>'
        . '<p>Kennung bei Abrufen: <code data-no-i18n>' . ($url !== '' ? e('GhostPlaner-Bahn/' . BAHN_VERSION . ' (+' . $url . ')') : '–') . '</code></p>'
        . ($url === '' ? '<p><b>Achtung:</b> Die Adresse der Webseite fehlt (Einstellung site_url bzw. GN_SITE_URL). Ohne sie wird nicht abgefragt.</p>' : '')
        . '</div></div>';
}
