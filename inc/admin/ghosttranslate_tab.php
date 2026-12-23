<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „🌍 GhostTranslate“ (inc/modules/ghosttranslate.php): Schalter, Grenzen, Verbrauch, Anbieter-Stand. Sichtbar und änderbar
 * nur mit ghosttranslate.manage (Ändern zusätzlich nur mit Zwei-Faktor-Anmeldung), protokolliert. Der Schlüssel wird nie angezeigt.
 */
require_once __DIR__ . '/../modules/ghosttranslate.php';

const GT_ADMIN_TABS = ['ghosttranslate' => ['🌍', 'GhostTranslate', 'ghosttranslate.manage']];
const GT_ADMIN_ACTIONS = ['gt_settings' => 'ghosttranslate.manage'];

function admin_gt_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    try {
        if ($act !== 'gt_settings') throw new GtError('Unbekannte Aktion.');
        if (!$me || !empty($me['preview']) || !in_array('ghosttranslate.manage', (array)($me['permissions'] ?? []), true)) throw new GtError('Dafür fehlt deiner Rolle das Recht „GhostTranslate verwalten“.');
        if (!twofa_session_2fa($me)) throw new GtError('GhostTranslate einstellen geht nur mit einer Anmeldung mit Zwei-Faktor.');
        return gt_settings_save($in);
    } catch (GtError $e) { throw new InvalidArgumentException($e->getMessage()); }
}

function admin_gt_view(): void {
    if (!can('ghosttranslate.manage')) return;
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $num = fn(int $n) => number_format($n, 0, ',', '.');
    $env = gt_env();
    $month = gt_used('all', gt_period('month'));
    $st = site_db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(chars), 0) AS c FROM gt_usage WHERE scope <> 'all' AND period = ? AND chars > 0"); $st->execute([gt_period('day')]);
    $today = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    echo '<style>.gta-f{margin:0;display:flex;flex-direction:column;align-items:flex-start;gap:10px}.gta-f input[type=number]{min-height:32px;max-width:220px}'
        . '@media (pointer:coarse){.gta-f .btn,.gta-f input[type=number]{min-height:44px}}</style><div class="gna-grid">';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Einstellungen</span></div>'
        . '<form method="POST" action="admin.php?tab=ghosttranslate" class="gta-f"><input type="hidden" name="tab" value="ghosttranslate"><input type="hidden" name="action" value="gt_settings">'
        . '<label><input type="checkbox" name="on" value="1"' . (gt_enabled() ? ' checked' : '') . '> GhostTranslate ist eingeschaltet</label>'
        . '<label><input type="checkbox" name="cache" value="1"' . (setting('ghosttranslate_cache', '1') === '1' ? ' checked' : '') . '> Zwischenspeicher (verschlüsselt, ' . GT_CACHE_DAYS . ' Tage)</label>'
        . '<label>Zeichen je Monat (alle zusammen)<br><input type="number" name="month" min="0" max="100000000" required value="' . gt_limit('month') . '"></label>'
        . '<label>Zeichen je Person und Tag<br><input type="number" name="day" min="0" max="10000000" required value="' . gt_limit('day') . '"></label>'
        . '<button class="btn">Speichern</button></form></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Verbrauch</span></div><p>Diesen Monat: <span data-no-i18n>' . $num($month) . ' / ' . $num(gt_limit('month')) . '</span></p>'
        . '<p>Heute: <span data-no-i18n>' . $num((int)$today['c']) . '</span> Zeichen<br>Konten, die heute übersetzt haben: <span data-no-i18n>' . (int)$today['n'] . '</span></p>';
    $usage = gt_deepl_usage($env['deepl']);
    if ($usage) echo '<p>Laut DeepL (Abrechnungszeitraum): <span data-no-i18n>' . $num($usage['count']) . ' / ' . $num($usage['limit']) . '</span></p>';
    elseif ($env['deepl'] !== '') echo '<p>DeepL meldet gerade keinen Verbrauch.</p>';
    echo '</div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Anbieter</span></div>'
        . '<p>LibreTranslate (eigener Server): ' . ($env['libre'] !== '' ? 'eingerichtet, Standard' : 'nicht eingerichtet') . '</p>'
        . '<p>DeepL (zentraler Schlüssel): ' . ($env['deepl'] === '' ? 'nicht eingerichtet' : (tr_deepl_free($env['deepl']) ? 'eingerichtet, kostenloser Tarif' : 'eingerichtet, Pro-Tarif')) . '</p>';
    if ($env['deepl'] !== '' && tr_deepl_free($env['deepl'])) echo '<p class="gta-warn"><b>Achtung:</b> Die Bedingungen des kostenlosen DeepL-Tarifs verbieten personenbezogene Daten und erlauben DeepL, Texte dauerhaft zu speichern. Für Texte von Mitgliedern den Pro-Tarif nehmen.</p>';
    echo '<p>Adresse und Schlüssel stehen nur auf dem Server (/etc/ghostnode/translate.env).</p></div></div>';
}
