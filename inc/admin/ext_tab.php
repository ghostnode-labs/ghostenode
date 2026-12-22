<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale 9.6 – Bereiche der optionalen Zusatzmodule (inc/modules/ext.php), zurzeit „📸 Instagram“ (Recht instagram.manage).
 * Fehlt das Modul, zeigt die Karte „Modul nicht installiert“ und wie es auf dem Server eingerichtet wird – sonst übernimmt das Modul.
 * Aktionen → Rechte über ext_admin_actions() (admin.php prüft sie vor dem Ausführen, das Modul zusätzlich selbst).
 */
require_once __DIR__ . '/../modules/ext.php';

const EXT_ADMIN_TABS = ['instagram' => ['📸', 'Instagram', 'instagram.manage']];

function admin_ext_post(string $act, array $in): string {
    $id = ext_module_for_action($act);
    $fn = $id ? (ext_info($id)['admin_post'] ?? null) : null;
    if (!is_string($fn) || !function_exists($fn)) throw new InvalidArgumentException('Modul nicht installiert.');
    return (string)$fn($act, $in);
}

/** Karte „Modul nicht installiert“ bzw. Ladefehler (auch für Tests einzeln aufrufbar) */
function ext_admin_card(string $id): string {
    [$icon, $name] = EXT_MODULES[$id];
    $st = ext_state($id);
    $h = '<style>.sv-ok{color:var(--accent-green,#51e57e)}.sv-bad{color:#ff5c5c}.sv-warn{color:var(--accent-gold)}</style>'   // wie im Bereich „🖥 Server“ (Warm-Theme überschreibt)
       . '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_sym((string)$icon) . ' ' . e($name) . '</span>';
    if ($st['state'] === 'missing') {
        return $h . '<span class="sv-bad">● nicht installiert</span></div><p>Modul nicht installiert.</p>'
            . '<p class="muted small">Das Modul liegt in einem eigenen, privaten Repository. Einrichten auf dem Server (als root): <code>ghostnode instagram schluessel</code> '
            . '(öffentlichen Schlüssel bei GitHub als Deploy-Key eintragen, nur Lesen), dann <code>ghostnode instagram update</code>. Die Webseite läuft ohne das Modul unverändert.</p></div>';
    }
    if ($st['state'] === 'error') {
        return $h . '<span class="sv-bad">● Fehler</span></div><p class="sv-bad" role="alert">' . e($st['error']) . '</p>'
            . '<p class="muted small">Auf dem Server prüfen: <code>ghostnode instagram status</code> bzw. neu einspielen mit <code>ghostnode instagram update</code>.</p></div>';
    }
    return '';
}

function admin_ext_view(string $tab): void {
    if (!isset(EXT_MODULES[$tab])) return;
    $card = ext_admin_card($tab);
    if ($card !== '') { echo '<div class="grid2">' . $card . '</div>'; return; }
    $st = ext_state($tab);
    if (!empty($st['writable'])) echo '<div class="flash warn" role="status">Die Moduldateien sind für den Webserver beschreibbar – auf dem Server mit <code>ghostnode instagram update</code> root-eigen einspielen.</div>';
    if ($d = ext_dashboard($tab))   // 9.8: eigene Seite des Moduls (z. B. Social-Bot-Dashboard) – gleiche Rechte, alle Einstellungen an einer Stelle
        echo '<div class="flash ok" role="note">Alle Einstellungen, Kalender, Statistik und Protokoll gibt es jetzt auf einer eigenen Seite: <a href="' . e($d['page']) . '"><b>' . e($d['title']) . ' öffnen →</b></a></div>';
    $fn = ext_info($tab)['admin_view'] ?? null;
    if (is_string($fn) && function_exists($fn)) $fn(current_user());
}
