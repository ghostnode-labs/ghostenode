<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „GhostPlaner – Bahn“ (inc/modules/bahn.php): Schalter an/aus, Verbrauch heute, Pause der Quelle. Sichtbar und änderbar
 * nur mit system.manage (Ändern zusätzlich nur mit Zwei-Faktor-Anmeldung), protokolliert. Eigene Server-Adresse und deren Hinweis: nur RootAdmin.
 */
require_once __DIR__ . '/../modules/bahn.php';

const BAHN_ADMIN_TABS = ['bahn' => ['🚆', 'GhostPlaner – Bahn', 'system.manage']];
const BAHN_ADMIN_ACTIONS = ['bahn_settings' => 'system.manage', 'bahn_pause_ende' => 'system.manage'];

function admin_bahn_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    if (!isset(BAHN_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    if (!$me || !empty($me['preview']) || !in_array('system.manage', (array)($me['permissions'] ?? []), true)) throw new InvalidArgumentException('Dafür fehlt deiner Rolle das Recht „System“.');
    if (!twofa_session_2fa($me)) throw new InvalidArgumentException('Die Fahrplansuche einstellen geht nur mit einer Anmeldung mit Zwei-Faktor.');
    if ($act === 'bahn_pause_ende') { bahn_pause_reset(); audit('GhostPlaner Bahn', 'Pause der Quelle beendet', 'info'); return 'Pause beendet.'; }
    $on = !empty($in['on']);
    $quelle = ($in['quelle'] ?? '') === 'eigen' ? 'eigen' : 'transitous';
    $neu = [];
    if (bahn_ist_root($me) && isset($in['url'])) {
        $s = fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
        if ($s('url') !== '' && !bahn_basis($s('url'))) throw new InvalidArgumentException('Die Adresse muss mit https:// beginnen oder auf 127.0.0.1 mit Port zeigen.');
        if ($s('hinweis_url') !== '' && bahn_url($s('hinweis_url')) === '') throw new InvalidArgumentException('Der Link zum Lizenzhinweis muss mit https:// beginnen.');
        $neu = ['bahn_url' => rtrim($s('url'), '/'), 'bahn_hinweis' => bahn_str($s('hinweis'), 300), 'bahn_hinweis_url' => $s('hinweis_url')];
    }
    $vorher = bahn_quelle()['base'];
    foreach ($neu + ['bahn_on' => $on ? '1' : '0', 'bahn_quelle' => $quelle] as $k => $v) set_setting($k, $v);
    if (bahn_quelle()['base'] !== $vorher) bahn_pause_reset();   // andere Quelle: alte Pause gilt nicht
    audit('GhostPlaner Bahn', ($on ? 'eingeschaltet' : 'ausgeschaltet') . ', Quelle ' . $quelle . ($neu ? ', Server-Angaben geändert' : ''), 'info');
    return 'Gespeichert.';
}

function admin_bahn_view(?array $me = null): void {
    if (!can('system.manage')) return;
    $me = $me ?? current_user();
    $num = fn(int $n) => number_format($n, 0, ',', '.');
    $day = bahn_period('day');
    $url = bahn_site_url();
    $pause = bahn_paused_until();
    $wahl = setting('bahn_quelle', 'transitous') === 'eigen' ? 'eigen' : 'transitous';
    $e = bahn_eigen();
    $zeit = fn(int $t) => e((new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone(BAHN_TZ))->format('d.m.Y H:i'));
    echo '<style>.bha-f{margin:0;display:flex;flex-direction:column;align-items:flex-start;gap:10px}.bha-f input[type=url],.bha-f input[type=text],.bha-f select{width:100%;max-width:460px;min-height:32px}@media (pointer:coarse){.bha-f .btn,.bha-f input,.bha-f select{min-height:44px}}</style><div class="gna-grid">';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Einstellungen</span></div>'
        . '<form method="POST" action="admin.php?tab=bahn" class="bha-f"><input type="hidden" name="tab" value="bahn"><input type="hidden" name="action" value="bahn_settings">'
        . '<p><b>Erst nach Zusage von Transitous einschalten.</b> Transitous erlaubt nur nicht kommerzielle, quelloffene Nutzung.</p>'
        . '<label><input type="checkbox" name="on" value="1"' . (bahn_enabled() ? ' checked' : '') . '> Fahrplansuche ist eingeschaltet</label>'
        . '<label>Quelle<br><select name="quelle"><option value="transitous">Transitous</option><option value="eigen"' . ($wahl === 'eigen' ? ' selected' : '') . '>Eigener Server (MOTIS)</option></select></label>';
    if (bahn_ist_root($me)) {
        $feld = fn(string $k, string $label, string $typ) => '<label>' . $label . '<br><input type="' . $typ . '" name="' . $k . '" maxlength="300" value="' . e(setting('bahn_' . $k, '')) . '"></label>'
            . ($e['env_' . $k] ? '<p>Zurzeit gilt der Wert aus der Server-Umgebung.</p>' : '');
        echo $feld('url', 'Adresse des eigenen Servers (https:// oder http://127.0.0.1:Port)', 'text')
            . $feld('hinweis', 'Quellen- und Lizenzhinweis der Daten (Pflicht)', 'text')
            . $feld('hinweis_url', 'Link zum Lizenzhinweis (https)', 'url');
    } else echo '<p>Adresse und Lizenzhinweis eines eigenen Servers trägt nur RootAdmin ein.</p>';
    if ($wahl === 'eigen' && !bahn_quelle()['bereit']) echo '<p><b>Achtung:</b> Für den eigenen Server fehlen Adresse oder Lizenzhinweis. Es wird nicht abgefragt.</p>';
    echo '<p>Seite: <a href="bahn.php">bahn.php</a> (Recht „GhostPlaner“, noch nicht im Menü).</p><button class="btn">Speichern</button></form></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Verbrauch heute</span></div>'
        . '<p>Abrufe: <span data-no-i18n>' . $num(bahn_used('all', $day)) . ' / ' . $num(BAHN_LIMITS['all_day']) . '</span></p>'
        . '<p>Davon Verbindungssuchen: <span data-no-i18n>' . $num(bahn_used('plan', $day)) . ' / ' . $num(BAHN_LIMITS['all_plan_day']) . '</span></p>'
        . '<p>Vorschläge beim Tippen: <span data-no-i18n>' . $num(bahn_used('vor', $day)) . ' / ' . $num(BAHN_LIMITS['vor_all_day']) . '</span></p>'
        . '<p>Antworten aus dem Zwischenspeicher zählen nicht.</p></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Quelle</span></div>'
        . (bahn_rejected_until() ? '<p><b>Achtung:</b> Die Quelle hat unsere Abfragen abgewiesen (401/403). Bitte beim Betreiber klären. Pause bis <span data-no-i18n>' . $zeit(bahn_rejected_until()) . '</span>.</p>'
            : '<p>' . ($pause ? 'Pause bis <span data-no-i18n>' . $zeit($pause) . '</span>.' : 'Keine Pause.') . '</p>')
        . ($pause ? '<form method="POST" action="admin.php?tab=bahn"><input type="hidden" name="tab" value="bahn"><input type="hidden" name="action" value="bahn_pause_ende"><button class="btn">Pause beenden</button></form>' : '')
        . '<p>Kennung bei Abrufen: <code data-no-i18n>' . ($url !== '' ? e('GhostPlaner-Bahn/' . BAHN_VERSION . ' (+' . $url . ')') : '–') . '</code></p>'
        . ($url === '' ? '<p><b>Achtung:</b> Die Adresse der Webseite fehlt (Einstellung site_url bzw. GN_SITE_URL). Ohne sie wird nicht abgefragt.</p>' : '')
        . '</div></div>';
}
