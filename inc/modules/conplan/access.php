<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Con-Rechner: die EINE Stelle, an der der Zugang entschieden wird. Seite, Widget und Kachel fragen nur diese Funktionen.
 * Heute: nur die Besitzerin der Webseite (mit dem Recht con.access). Wird der Planer später für alle Konten geöffnet, wird hier
 * ausgetauscht – die Daten sind schon je Konto getrennt.
 */
require_once __DIR__ . '/../../core/auth.php';
if (!function_exists('page_is_site_owner')) require_once __DIR__ . '/../../core/pages.php';

/** Konto-Nummer, deren Pläne die angemeldete Person nutzen darf; 0 = kein Zugang */
function con_access(): int {
    $u = current_user();
    if (!$u || !can('con.access') || !page_is_site_owner()) return 0;
    return (int)$u['id'];
}

/** Für die Seite: ohne Zugang abbrechen (Anmeldung bzw. 403), bei POST Herkunft/CSRF/2FA prüfen; liefert die Konto-Nummer */
function con_require_access(): int {
    require_permission('con.access');
    $uid = con_access();
    if (!$uid) render_notice_page(403, '🔒', 'Private Seite', 'Diese Seite ist privat und nur für die Besitzerin der Webseite.');   // 9.6 (Besitzerin): eigene Seite
    guard_post('con.access');
    return $uid;
}

/** Anbindungen in andere Module: eigenes Recht nötig; das Budget gehört allein der Besitzerin */
function con_may(string $what): bool {
    if ($what === 'budget') return can('budget.access') && page_is_site_owner();
    return $what === 'countdown' ? can('countdown.edit') : ($what === 'calendar' && can('calendar.edit'));
}
