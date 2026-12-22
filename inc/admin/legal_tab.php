<?php
declare(strict_types=1);
/**
 * Zentrale – Reiter „📜 Rechtstexte“ (Recht system.manage bzw. Besitzerin): Impressum (impressum.php) und eigene Abschnitte der
 * Datenschutzerklärung (datenschutz.php) bearbeiten, mit Vorschau vor dem Speichern, den letzten 10 Fassungen und Audit-Eintrag.
 * Logik und Sicherheit (Markdown-Light, Platzhalter, Speicher) in inc/modules/legal.php.
 */
require_once __DIR__ . '/../modules/legal.php';

const LEGAL_ADMIN_TABS = ['legal' => ['📜', 'Rechtstexte', 'system.manage']];
const LEGAL_ADMIN_ACTIONS = ['legal_imp_save' => 'system.manage', 'legal_imp_preview' => 'system.manage', 'legal_imp_template' => 'system.manage',
    'legal_ds_save' => 'system.manage', 'legal_ds_preview' => 'system.manage', 'legal_restore' => 'system.manage'];

function admin_legal_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user();
    if (!legal_may_edit($me)) throw new InvalidArgumentException('Dafür fehlt das Recht „system.manage“.');
    if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    switch ($act) {
        case 'legal_imp_save': return legal_save_impressum($in, $me);
        case 'legal_imp_preview':
            legal_profiles_parse(legal_clean_text((string)($in['imp_profiles'] ?? ''), 4000));
            $_SESSION['legal_draft'] = ['imp' => ['text' => legal_clean_text((string)($in['imp_text'] ?? ''), LEGAL_MAX_TEXT), 'profiles' => legal_clean_text((string)($in['imp_profiles'] ?? ''), 4000)]];
            return 'Vorschau unten – noch nicht gespeichert.';
        case 'legal_imp_template':
            $_SESSION['legal_draft'] = ['imp' => ['text' => trim(legal_default_impressum()), 'profiles' => legal_clean_text((string)($in['imp_profiles'] ?? ''), 4000)]];
            return 'Vorlage geladen – noch nicht gespeichert.';
        case 'legal_ds_save': return legal_save_datenschutz($in, $me);
        case 'legal_ds_preview':
            $_SESSION['legal_draft'] = ['ds' => legal_ds_from_input($in)];
            return 'Vorschau unten – noch nicht gespeichert.';
        case 'legal_restore': return legal_restore((string)($in['doc'] ?? ''), (int)($in['idx'] ?? -1), $me);
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_legal_view(): void {
    $pv = privacy_settings();
    $draft = $_SESSION['legal_draft'] ?? []; unset($_SESSION['legal_draft']);
    $imp = $draft['imp'] ?? ['text' => setting('legal_impressum_text', ''), 'profiles' => setting('legal_ext_profiles', '')];
    $impText = $imp['text'] !== '' ? $imp['text'] : trim(legal_default_impressum());
    $secs = array_key_exists('ds', $draft) ? $draft['ds'] : legal_ds_sections();
    $n = fn(string $s) => e($s);
    echo '<style>.lg-grid textarea{width:100%;font-family:var(--font-mono,monospace);font-size:.85rem;line-height:1.5}.lg-prev{border:1px dashed var(--accent-gold);border-radius:8px;padding:12px 16px;margin:10px 0}'
        . '.lg-prev h2,.lg-prev h3{margin:10px 0 6px}.lg-prev ul{margin:4px 0 8px 20px}.lg-sec{border:1px solid var(--border-color);border-radius:8px;padding:10px 12px;margin:10px 0}'
        . '.lg-row{display:flex;flex-wrap:wrap;gap:10px;align-items:end}.lg-row>*{min-width:0}.lg-ver{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:6px 0}.lg-ver form{margin:0}</style>';
    echo '<div class="grid2 lg-grid">';

    // ---- Impressum
    echo '<form method="POST" class="panel sz-xl" id="impressum"><input type="hidden" name="tab" value="legal">'
        . '<div class="panel-title"><span>// ' . gn_img('impressum', 22) . ' Impressum</span><a class="small" href="impressum.php" target="_blank" rel="noopener">Seite ansehen ↗</a></div>'
        . '<p class="muted small">Format: <code>## Überschrift</code>, <code>### Unterüberschrift</code>, Absätze mit Leerzeile, Listen mit <code>- </code>, <code>**fett**</code>, Links <code>[Text](https://…)</code>, <code>[Text](seite.php)</code> oder <code>mailto:</code>. Rohes HTML gibt es nicht. '
        . 'Platzhalter, die beim Anzeigen aus den Einstellungen gefüllt werden: <code>{{name}}</code> <code>{{adresse}}</code> <code>{{kontakt}}</code> <code>{{hoster}}</code> (Zentrale → System → Datenschutz – Verantwortlicher), '
        . '<code>{{dienste}}</code> (Liste der eingerichteten Dienste, automatisch) und <code>{{profile}}</code> (die Liste unten). Es ist keine Rechtsberatung – bitte den Text prüfen.</p>'
        . '<label class="field" for="lg-imp">Text (' . LEGAL_MAX_TEXT . ' Zeichen)</label><textarea id="lg-imp" name="imp_text" rows="24" maxlength="' . LEGAL_MAX_TEXT . '">' . $n($impText) . '</textarea>'
        . '<label class="field" for="lg-prof">Externe Profile für das Impressum – eine Zeile je Auftritt: <code>Plattform | https://…</code></label>'
        . '<textarea id="lg-prof" name="imp_profiles" rows="6" maxlength="4000" placeholder="' . $n(implode("\n", array_map(fn($p) => $p . ' | https://…', LEGAL_PROFILE_EXAMPLES))) . '">' . $n($imp['profiles']) . '</textarea>'
        . '<p class="muted small">Nur https-Adressen, höchstens ' . LEGAL_MAX_PROFILES . ' Zeilen. Beispiele: ' . $n(implode(', ', LEGAL_PROFILE_EXAMPLES)) . '. Erscheint dort, wo <code>{{profile}}</code> steht, mit <code>rel="noopener me"</code>.</p>'
        . '<div class="lg-row"><button class="btn btn-gold" name="action" value="legal_imp_save">Speichern</button> <button class="btn" name="action" value="legal_imp_preview">Vorschau</button> '
        . '<button class="btn" name="action" value="legal_imp_template">Vorlage laden</button></div>';
    if (isset($draft['imp'])) echo '<h3>Vorschau (nicht gespeichert)</h3><div class="lg-prev">' . legal_fill(legal_md($imp['text'] !== '' ? $imp['text'] : trim(legal_default_impressum()), 2), $pv) . '</div>';
    echo '</form>';

    // ---- Datenschutz: eigene Abschnitte
    echo '<form method="POST" class="panel sz-xl" id="datenschutz"><input type="hidden" name="tab" value="legal">'
        . '<div class="panel-title"><span>// ' . gn_img('moderation', 22) . ' Datenschutz – eigene Abschnitte</span><a class="small" href="datenschutz.php" target="_blank" rel="noopener">Seite ansehen ↗</a></div>'
        . '<p class="muted small">Die automatischen Abschnitte der Datenschutzerklärung (Tabellen zu Diensten und Apps) hängen am Code und bleiben. Hier kommen eigene Abschnitte dazu: Titel + Text (gleiches Format wie oben, Platzhalter erlaubt), '
        . 'Position oben oder unten, Reihenfolge nach der Zahl (klein = zuerst). Leere Titel und Texte werden entfernt. Höchstens ' . LEGAL_MAX_SECTIONS . ' Abschnitte.</p>';
    $slots = max(3, count($secs) + 1);
    for ($i = 0; $i < min($slots, LEGAL_MAX_SECTIONS); $i++) {
        $s = $secs[$i] ?? ['title' => '', 'text' => '', 'pos' => 'bottom', 'order' => ($i + 1) * 10];
        echo '<div class="lg-sec"><div class="lg-row"><div style="flex:1 1 260px"><label class="field" for="lg-t' . $i . '">Titel ' . ($i + 1) . '</label><input id="lg-t' . $i . '" type="text" name="ds_title[' . $i . ']" maxlength="100" value="' . $n($s['title']) . '"></div>'
            . '<div><label class="field" for="lg-p' . $i . '">Position</label><select id="lg-p' . $i . '" name="ds_pos[' . $i . ']"><option value="top"' . ($s['pos'] === 'top' ? ' selected' : '') . '>oben</option><option value="bottom"' . ($s['pos'] !== 'top' ? ' selected' : '') . '>unten</option></select></div>'
            . '<div><label class="field" for="lg-o' . $i . '">Reihenfolge</label><input id="lg-o' . $i . '" type="number" name="ds_order[' . $i . ']" min="0" max="999" value="' . (int)$s['order'] . '" style="width:90px"></div></div>'
            . '<label class="field" for="lg-x' . $i . '">Text</label><textarea id="lg-x' . $i . '" name="ds_text[' . $i . ']" rows="6" maxlength="' . LEGAL_MAX_SECTION_TEXT . '">' . $n($s['text']) . '</textarea></div>';
    }
    echo '<p class="muted small">Zum Hinzufügen weiterer Abschnitte: speichern, dann erscheint ein neues leeres Feld.</p>'
        . '<div class="lg-row"><button class="btn btn-gold" name="action" value="legal_ds_save">Speichern</button> <button class="btn" name="action" value="legal_ds_preview">Vorschau</button></div>';
    if (array_key_exists('ds', $draft)) {
        echo '<h3>Vorschau (nicht gespeichert)</h3>';
        foreach ($secs as $s) echo '<div class="lg-prev"><h2 data-no-i18n>' . e($s['title']) . '</h2>' . legal_fill(legal_md($s['text'], 3), $pv) . '<p class="muted small">Position: ' . ($s['pos'] === 'top' ? 'oben' : 'unten') . '</p></div>';
        if (!$secs) echo '<p class="muted">Keine Abschnitte – beim Speichern werden alle eigenen Abschnitte entfernt.</p>';
    }
    echo '</form>';

    // ---- Fassungen
    echo '<div class="panel sz-xl" id="fassungen"><div class="panel-title"><span>// Fassungen (die letzten ' . LEGAL_VERSIONS . ' je Text)</span></div>'
        . '<p class="muted small">Bei jeder Änderung wird der vorherige Stand abgelegt. „Wiederherstellen“ setzt ihn zurück; der aktuelle Stand wird dabei selbst eine Fassung.</p>';
    foreach (['impressum' => 'Impressum', 'datenschutz' => 'Datenschutz-Abschnitte'] as $doc => $label) {
        echo '<h3>' . e($label) . '</h3>';
        $vs = legal_versions($doc);
        if (!$vs) { echo '<p class="muted small">Noch keine Fassungen.</p>'; continue; }
        foreach ($vs as $i => $v) {
            echo '<div class="lg-ver"><span class="mono">' . e(date('d.m.Y H:i', (int)$v['t'])) . '</span><span class="muted small">von ' . e((string)($v['u'] ?: '–')) . '</span>'
                . '<form method="POST" data-confirm="Diese Fassung wiederherstellen?"><input type="hidden" name="tab" value="legal"><input type="hidden" name="action" value="legal_restore"><input type="hidden" name="doc" value="' . e($doc) . '"><input type="hidden" name="idx" value="' . (int)$i . '">'
                . '<button class="btn btn-sm">↩ Wiederherstellen</button></form></div>';
        }
    }
    echo '</div></div>';
}
