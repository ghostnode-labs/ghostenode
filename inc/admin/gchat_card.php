<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „Browser-Chat“ (GhostCommunity E5). Schalter gchat_enabled (Standard aus): einschalten nur, wenn die Chat-Adresse
 * erreichbar ist und der Selbsttest besteht (inc/modules/gchat_tor.php, gct_switch); ausschalten geht immer. Sichtbar mit system.manage.
 */
require_once __DIR__ . '/../modules/gchat_tor.php';

/** Aktion der Karte → Recht (admin.php: guard_post) */
const GCH_ADMIN_ACTIONS = ['sv_gchat' => 'system.manage'];

function admin_gchat_post(?array $me, array $in): string { return gct_switch($me, ($in['an'] ?? '') === '1'); }

function sv_gchat_card(?array $me): string {
    if (!$me || !empty($me['preview'])) return '';
    $host = gcc_host(); $on = gcc_enabled();
    $row = fn(string $k, string $v) => '<div class="sv-k"><span>' . e($k) . '</span><b>' . $v . '</b></div>';
    $form = fn(bool $to, string $label) => '<form method="POST" style="display:inline">' . csrf_field() . zs_tab_fields() . '<input type="hidden" name="action" value="sv_gchat"><input type="hidden" name="an" value="' . ($to ? '1' : '0') . '">'
        . '<button class="btn btn-sm">' . e($label) . '</button></form>';
    return '<div class="panel sz-m" id="gchat"><div class="panel-title"><span>// Browser-Chat</span></div>'
        . $row('Verschlüsselter Chat im Browser', e($on ? 'an' : 'aus (Standard)') . ' ' . $form(!$on, $on ? 'Ausschalten' : 'Prüfen und einschalten'))
        . $row('Adresse', $host === '' ? 'nicht bestimmbar (Adresse der Webseite fehlt)' : '<code>' . e($host) . '</code>')
        . '<p class="muted small">Vorher als root: DNS-Eintrag setzen, dann <code>ghostnode gchat einrichten</code>. Beim Einschalten läuft ein Selbsttest (Adresse, Zertifikat, Kopfzeilen, gesperrte Seiten).</p></div>';
}
