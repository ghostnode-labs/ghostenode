<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → Dienste → 🔞 GhostStrip: Karte „🔞 18+-Sperre“ – der EINE dreistufige Hebel für den ganzen 18+-Bereich (Logik: inc/modules/hebel18.php).
 * Sichtbar nur für Besitzerin und RootAdmin mit eigenem gültigem Verified 18+ (wie die übrigen 18+-Verwaltungskarten; nie in „Ansicht als Rolle“) –
 * für alle anderen steht nichts davon im HTML. Umschalten: POST „sv_hb18“, serverseitig geprüft (hb18_can_switch), protokolliert (alt → neu);
 * Stufe 3 nur mit Bestätigungshaken. Kein Inline-Skript; Auswahl als Radiogruppe (Tastatur: Pfeiltasten), Ziele ≥ 44 px.
 */
require_once __DIR__ . '/../modules/hebel18.php';

const HB18_ADMIN_ACTIONS = ['sv_hb18' => 'system.manage'];

/** Zeigt die Karte dieser Person? (Besitzerin/RootAdmin, nicht „Ansicht als Rolle“, eigenes gültiges Verified 18+) */
function hb18_card_visible(?array $me): bool { return hb18_can_switch($me); }

/** POST „sv_hb18“ → Meldung; sonst InvalidArgumentException (hb18_set protokolliert Ablehnungen) */
function admin_hb18_post(?array $me, array $in): string {
    $stage = (int)($in['stage'] ?? 0);
    return hb18_set($me, $stage, !empty($in['confirm3']));
}

/** Karte (HTML); '' für alle, die sie nicht sehen dürfen */
function sv_hebel18_card(?array $me): string {
    if (!hb18_card_visible($me)) return '';
    $cur = hb18_stage();
    $panic = function_exists('nx_panic_on') && nx_panic_on();
    $h = '<div class="panel sz-m sv-hb18"><div class="panel-title"><span>// 18+-Sperre – ein Hebel für alles</span></div>'
        . '<style>.sv-hb18 fieldset{border:0;margin:0;padding:0;min-width:0}.sv-hb18 .hb-seg{display:grid;gap:8px;grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}'
        . '.sv-hb18 .hb-opt{position:relative;display:flex;min-width:0}.sv-hb18 .hb-opt input{position:absolute;opacity:0;inset:0;width:100%;height:100%;margin:0;cursor:pointer}'
        . '.sv-hb18 .hb-opt label{flex:1;display:flex;flex-direction:column;justify-content:center;gap:2px;min-height:56px;box-sizing:border-box;padding:8px 12px;border:1px solid var(--border-color,#25344a);border-radius:10px;background:var(--panel-bg,#0e1620);color:var(--text,#e6edf6);cursor:pointer;overflow-wrap:anywhere}'
        . '.sv-hb18 .hb-opt input:checked+label{border-color:#ff5d73;box-shadow:0 0 0 2px #ff5d73 inset;font-weight:600}'
        . '.sv-hb18 .hb-opt input:focus-visible+label{outline:3px solid var(--accent-gold,#f3c262);outline-offset:2px}'
        . '.sv-hb18 .hb-desc{font-size:.75rem;color:var(--text-muted,#8696ab);font-weight:400}.sv-hb18 .hb-chk{display:flex;gap:8px;align-items:flex-start;min-height:44px;font-size:.875rem;margin-top:10px}'
        . '.sv-hb18 .hb-chk input{width:20px;height:20px;margin-top:2px;flex:none}.sv-hb18 .hb-red{color:#ff8a98}</style>'
        . '<div class="sv-k"><span>Aktuelle Stufe</span><b class="' . ($cur === HB18_TEAM ? 'sv-warn' : ($cur === HB18_WARN ? 'sv-bad' : 'sv-ok')) . '">' . e(hb18_label($cur)) . '</b></div>';
    if ($panic) $h .= '<p class="hb-red small" role="status">' . gn_ui('stopp') . ' Not-Aus ist an – 18+ ist für alle (außer dir) aus, egal welche Stufe; auch die Seite „403 · 18+“ erscheint dann nicht.</p>';
    $h .= '<form method="POST">' . csrf_field() . zs_tab_fields() . '<input type="hidden" name="action" value="sv_hb18">'
        . '<fieldset><legend class="muted small" style="margin-bottom:6px">Wer darf 18+ bekommen?</legend><div class="hb-seg" role="radiogroup" aria-label="18+-Sperre">';
    foreach (HB18_STAGES as $n => [$ic, $name, $desc]) {
        $h .= '<div class="hb-opt"><input type="radio" name="stage" id="hb18-s' . $n . '" value="' . $n . '"' . ($n === $cur ? ' checked' : '') . '>'
            . '<label for="hb18-s' . $n . '"><span>' . gn_sym((string)$ic) . ' ' . e($name) . '</span><span class="hb-desc">' . e($desc) . '</span></label></div>';
    }
    $h .= '</div></fieldset>'
        . '<label class="hb-chk"><input type="checkbox" name="confirm3" value="1"><span>' . e(HB18_CONFIRM3) . ' <span class="muted small">(nur für „Offen mit Warnung“ nötig)</span></span></label>'
        . '<p class="muted small">Not-Aus wirkt vor jeder Stufe. Ein-Klick-Privat, 18+-Auszeit und Safeword bleiben unverändert. Gäste und Ungeprüfte sehen an direkten 18+-Adressen in Stufe 2 die Fehlerseite „403 · 18+“. Stufe 3 öffnet nie 18+-Inhalte für Unverifizierte (Jugendschutz) – '
        . 'sie zeigt nur an direkten 18+-Adressen eine Warnseite mit Registrierung und Altersprüfung. Umschalten dürfen nur Besitzerin und RootAdmin; jede Änderung steht im 18+-Protokoll.</p>'
        . '<button class="btn btn-sm btn-gold" style="min-height:44px">Stufe speichern</button></form></div>';
    return $h;
}
