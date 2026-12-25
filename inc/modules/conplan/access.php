<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPlaner: die EINE Stelle, an der der Zugang entschieden wird. Seite, Widget, Kachel und Kalender-Abo fragen nur diese Funktionen.
 * Offen für alle angemeldeten Konten mit dem Recht planer.use; jedes Konto sieht nur Eigenes (der Speicher bekommt die Konto-Nummer).
 * „Ansicht als Rolle“ bekommt nie echte Daten.
 */
require_once __DIR__ . '/../../core/auth.php';
if (!function_exists('page_is_site_owner')) require_once __DIR__ . '/../../core/pages.php';

/** Schalter „Planer für alle pausiert“ (nur Verwaltung); Wartung prüft die Webseite selbst, das Kalender-Abo zusätzlich hier */
function con_planer_on(): bool { return setting('planer_on', '1') === '1'; }

/** Konto-Nummer, deren Pläne die angemeldete Person nutzen darf; 0 = keine echten Daten */
function con_access(): int {
    $u = current_user();
    if (!$u || !empty($u['preview']) || !can('planer.use')) return 0;
    if (!con_planer_on() && !can('admin.access')) return 0;
    return (int)$u['id'];
}

/** Für die Seite: ohne Zugang abbrechen (Anmeldung, 403 bzw. Pause), bei POST Herkunft/CSRF prüfen; 0 = „Ansicht als Rolle“ (nur leer ansehen) */
function con_require_access(): int {
    require_permission('planer.use');
    if (!con_planer_on() && !can('admin.access')) render_notice_page(503, '⚠', 'GhostPlaner pausiert', 'Der GhostPlaner ist gerade ausgeschaltet. Deine Daten bleiben erhalten.');
    guard_post('planer.use');
    $uid = con_access();
    if (!$uid && $_SERVER['REQUEST_METHOD'] !== 'GET') render_notice_page(403, '⚠', 'Nur ansehen', 'In „Ansicht als Rolle“ wird nichts geändert.');
    return $uid;
}

/** Darf ein Konto ohne Sitzung (Kalender-Abo) gelesen werden? */
function con_account_open(int $uid): bool {
    require_once __DIR__ . '/../bans.php';
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u || empty($u['active']) || ban_user_banned($uid)) return false;
    if (!in_array('planer.use', (array)($u['permissions'] ?? []), true)) return false;
    return con_planer_on() && !site_settings()['maintenance'];
}

/** Anbindungen in andere Module: eigenes Recht nötig; das Budget gehört allein der Besitzerin */
function con_may(string $what): bool {
    if ($what === 'budget') return can('budget.access') && page_is_site_owner();
    if ($what === 'pause') return can('system.manage');
    return $what === 'countdown' ? can('countdown.edit') : ($what === 'calendar' && can('calendar.edit'));
}
