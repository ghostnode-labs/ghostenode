<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „🌍 GhostTranslate“ (inc/modules/ghosttranslate.php): Schalter, Grenzen, Verbrauch, Anbieter-Stand. Sichtbar und änderbar
 * nur mit ghosttranslate.manage (Ändern zusätzlich nur mit Zwei-Faktor-Anmeldung), protokolliert. Der Schlüssel wird nie angezeigt.
 */
require_once __DIR__ . '/../modules/ghosttranslate.php';

const GT_ADMIN_TABS = ['ghosttranslate' => ['🌍', 'GhostTranslate', 'ghosttranslate.manage']];
const GT_ADMIN_ACTIONS = ['gt_settings' => 'ghosttranslate.manage', 'gt_word_add' => 'ghosttranslate.manage', 'gt_word_del' => 'ghosttranslate.manage'];

function admin_gt_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    try {
        if (!isset(GT_ADMIN_ACTIONS[$act])) throw new GtError('Unbekannte Aktion.');
        if (!$me || !empty($me['preview']) || !in_array('ghosttranslate.manage', (array)($me['permissions'] ?? []), true)) throw new GtError('Dafür fehlt deiner Rolle das Recht „GhostTranslate verwalten“.');
        if (!twofa_session_2fa($me)) throw new GtError('GhostTranslate einstellen geht nur mit einer Anmeldung mit Zwei-Faktor.');
        if ($act === 'gt_settings') return gt_settings_save($in);
        $msg = $act === 'gt_word_add' ? gt_word_save(0, $in) : gt_word_delete(0, (int)(is_string($in['id'] ?? null) ? $in['id'] : 0));
        audit('GhostTranslate: gemeinsame Wortliste', $act === 'gt_word_add' ? 'Begriff gespeichert' : 'Begriff entfernt');
        return $msg;
    } catch (GtError $e) { throw new InvalidArgumentException($e->getMessage()); }
}

function admin_gt_view(?array $me = null): void {
    if (!can('ghosttranslate.manage')) return;
    $me = $me ?? current_user();
    $num = fn(int $n) => number_format($n, 0, ',', '.');
    $env = gt_env();
    $month = gt_used('all', gt_period('month'));
    $st = site_db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(chars), 0) AS c FROM gt_usage WHERE scope LIKE 'u%' AND period = ? AND chars > 0"); $st->execute([gt_period('day')]);
    $today = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    echo '<style>.gta-f{margin:0;display:flex;flex-direction:column;align-items:flex-start;gap:10px}.gta-f input[type=number]{min-height:32px;max-width:220px}'
        . '@media (pointer:coarse){.gta-f .btn,.gta-f input[type=number]{min-height:44px}}</style><div class="gna-grid">';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Einstellungen</span></div>'
        . '<form method="POST" action="admin.php?tab=ghosttranslate" class="gta-f"><input type="hidden" name="tab" value="ghosttranslate"><input type="hidden" name="action" value="gt_settings">'
        . '<label><input type="checkbox" name="on" value="1"' . (gt_enabled() ? ' checked' : '') . '> GhostTranslate ist eingeschaltet</label>'
        . '<label><input type="checkbox" name="deepl" value="1"' . (gt_central_on() ? ' checked' : '') . '> Zentrales DeepL (Schlüssel von GhostNode) einschalten</label>'
        . '<p>Vorher bei DeepL klären, ob eine Übersetzungsseite für Mitglieder mit eurem Vertrag erlaubt ist (DeepL-Bedingungen, Ziffer 8.1.1 f).</p>'
        . '<label><input type="checkbox" name="cache" value="1"' . (setting('ghosttranslate_cache', '1') === '1' ? ' checked' : '') . '> Zwischenspeicher (verschlüsselt, ' . GT_CACHE_DAYS . ' Tage)</label>'
        . '<label>Zeichen je Monat über das zentrale DeepL (alle zusammen)<br><input type="number" name="month" min="0" max="100000000" required value="' . gt_limit('month') . '"></label>'
        . '<label>Zeichen je Person und Tag<br><input type="number" name="day" min="0" max="10000000" required value="' . gt_limit('day') . '"></label>'
        . '<button class="btn">Speichern</button></form></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Verbrauch</span></div><p>Zentrales DeepL diesen Monat: <span data-no-i18n>' . $num($month) . ' / ' . $num(gt_limit('month')) . '</span></p>'
        . '<p>Heute: <span data-no-i18n>' . $num((int)$today['c']) . '</span> Zeichen<br>Konten, die heute übersetzt haben: <span data-no-i18n>' . (int)$today['n'] . '</span></p>';
    $usage = gt_central_usage($me);
    if ($usage) echo '<p>Laut DeepL (Abrechnungszeitraum): <span data-no-i18n>' . $num($usage['count']) . ' / ' . $num($usage['limit']) . '</span></p>';
    elseif (gt_central_ready() && $me && empty($me['preview'])) echo '<p>DeepL meldet gerade keinen Verbrauch.</p>';
    echo '<p>Die Monatsgrenze zählt je Kalendermonat. Der Abrechnungszeitraum bei DeepL kann an einem anderen Tag beginnen.</p></div>';
    $state = $env['deepl'] === '' ? 'nicht eingerichtet' : (tr_deepl_free($env['deepl']) ? 'kostenloser Tarif, wird nicht benutzt' : (gt_central_on() ? 'eingeschaltet' : 'Schlüssel eingetragen, ausgeschaltet'));
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Anbieter</span></div>'
        . '<p>LibreTranslate (eigener Server): ' . ($env['libre'] !== '' ? 'eingerichtet, Standard' : 'nicht eingerichtet') . '</p>'
        . '<p>DeepL (zentraler Schlüssel): ' . $state . '</p>';
    if ($env['deepl'] !== '' && tr_deepl_free($env['deepl'])) echo '<p><b>Achtung:</b> Der eingetragene Schlüssel gehört zum kostenlosen DeepL-Tarif (:fx). Er wird nicht benutzt, weil dort keine personenbezogenen Daten erlaubt sind und DeepL Texte dauerhaft speichern darf. Für das zentrale DeepL braucht es einen Pro-Schlüssel.</p>';
    echo '<p>Adresse und Schlüssel stehen nur auf dem Server (/etc/ghostnode/translate.env).</p></div>';
    $form = fn(string $act) => '<form method="POST" action="admin.php?tab=ghosttranslate"><input type="hidden" name="tab" value="ghosttranslate"><input type="hidden" name="action" value="gt_' . $act . '">';
    echo '<style>.gt-words{max-height:420px;overflow:auto}.gt-words table{width:100%;border-collapse:collapse}.gt-words th,.gt-words td{text-align:left;padding:6px 8px;border-bottom:1px solid var(--border-color)}.gt-words form{margin:0}'
        . '.gt-words .btn,.gt-addrow .btn,.gt-addrow input[type=text],.gt-addrow select{min-height:32px}.gt-addrow{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end}.gt-addrow .gt-f{display:flex;flex-direction:column;gap:4px;flex:1 1 180px;margin:0}'
        . '.gt-check{display:flex;gap:8px;align-items:center;min-height:32px}.gt-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}'
        . '@media (pointer:coarse){.gt-words .btn,.gt-addrow .btn,.gt-addrow input[type=text],.gt-addrow select,.gt-check{min-height:44px}}</style>';
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Gemeinsame Wortliste</span></div><p>Gilt für alle und für beide Übersetzer. Keine 18+-Begriffe und keine Personennamen ohne Einverständnis eintragen.</p>'
        . gt_words_panel(gt_words_list(0), fn(string $a) => $form($a === 'add' ? 'word_add' : 'word_del'), 'add', 'del', GT_WORDS_COMMON) . '</div></div>';
}
