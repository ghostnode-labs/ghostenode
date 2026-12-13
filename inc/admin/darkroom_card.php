<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „🔞 Darkroom – Sperre“ (Besitzerin 2026-12-13). Zeigt die Sperre (hart/weich) und die Registrierung des Darkrooms
 * (gespeichert + wirksam: „offen“ wirkt nur bei Sperre weich, sonst „pruefung“ – dr_reg_effective) und hat EINEN Schalter: Sperre umschalten.
 * Umschalten darf NUR die Besitzerin – gleiche Prüfung wie die manuelle Verified-18+-Vergabe (nx_age_is_owner: auth_account(), echt angemeldet,
 * nicht „Ansicht als Rolle“) plus frisches Passwort + 2FA (sv_stepup, 5 min). Jeder Versuch steht im Audit-Log (security).
 * Sichtbar mit system.manage (wie die Server-Karten), nur wenn der Darkroom auf diesem Server eingerichtet ist (Tor-Einstellung lesbar).
 * Daten der Registrierung: /var/lib/ghostnode/darkroom.json (ghostnode-root.sh, 0640 root:Web-Benutzer, ohne Geheimnisse).
 */
require_once __DIR__ . '/../modules/darkroom.php';

/** Aktion der Karte → Recht (admin.php: guard_post); umschalten prüft zusätzlich die Besitzerin + Passwort/2FA */
const DR_ADMIN_ACTIONS = ['sv_dr_sperre' => 'system.manage'];

/** Stand des Darkrooms vom Root-Script (Registrierung gespeichert + Mailweg) oder null (Tests: Umgebung GN_DARKROOM_STATE) */
function dr_card_state(): ?array {
    $f = getenv('GN_DARKROOM_STATE');
    $f = is_string($f) && $f !== '' ? $f : '/var/lib/ghostnode/darkroom.json';
    if (!@is_file($f) || is_link($f)) return null;
    $d = json_decode((string)@file_get_contents($f), true);
    return is_array($d) ? $d : null;
}

/** Ist $me die Besitzerin? Gleiche Prüfung wie die manuelle 18+-Vergabe (inc/admin/nexus_tabs.php nx_age_is_owner) */
function dr_card_is_owner(?array $me): bool {
    if (!function_exists('nx_age_is_owner')) require_once __DIR__ . '/nexus_tabs.php';
    return nx_age_is_owner($me);
}

/** POST „sv_dr_sperre“ (Formular der Karte): nur die Besitzerin, mit Passwort + 2FA → Meldung; sonst InvalidArgumentException (protokolliert) */
function admin_darkroom_sperre_post(?array $me, array $in): string {
    $mode = (string)($in['sperre'] ?? '');
    if (!dr_card_is_owner($me)) {
        audit('Darkroom: Sperre umschalten abgelehnt', (!$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'nicht die Besitzerin')) . ' → ' . mb_substr($mode, 0, 10), 'security', $me);
        throw new InvalidArgumentException(dr_reason_text('besitzerin'));
    }
    if (!in_array($mode, DR_SPERREN, true)) throw new InvalidArgumentException('Sperre: nur „hart“ oder „weich“.');
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
    if (!sv_stepup_ok($me)) {
        if (trim((string)($in['password'] ?? '')) === '') throw new InvalidArgumentException('Bitte mit Passwort und 2FA bestätigen.');
        sv_stepup($me, (string)$in['password'], (string)($in['code'] ?? ''), !empty($in['wa_ok']));   // wirft bei Fehler (protokolliert, bremst)
    }
    $old = dr_sperre();
    dr_sperre_set($mode, $me, 'Zentrale (Besitzerin)');
    if ($old === $mode) return 'Sperre ist schon „' . $mode . '“.';
    return $mode === 'weich'
        ? 'Sperre „weich“: Einlass ohne Recht „🔞 Darkroom“ – Verified 18+, Zwei-Faktor und alle anderen Prüfungen bleiben. Laufende Sitzungen bleiben.'
        : 'Sperre „hart“: nur mit Recht „🔞 Darkroom“ – Sitzungen ohne Recht enden bei der nächsten Anfrage.';
}

/** Texte der Registrierung */
function dr_card_reg_text(string $r): string {
    return ['aus' => 'aus', 'pruefung' => 'mit Prüfung (Antrag, die Moderation prüft)', 'offen' => 'offen (jede Person, die durchs Tor kommt)'][$r] ?? 'aus';
}

/** Karte (HTML) – '' ohne system.manage, in der Vorschau oder ohne eingerichteten Darkroom */
function sv_darkroom_card(?array $me, ?array $state = null): string {
    if (!$me || !empty($me['preview']) || !in_array('system.manage', (array)($me['permissions'] ?? []), true)) return '';
    if (!dr_conf()) return '';
    $state = $state ?? dr_card_state();
    $sperre = dr_sperre();
    $stored = is_array($state) && in_array($state['reg'] ?? null, ['aus', 'pruefung', 'offen'], true) ? (string)$state['reg'] : '';
    $mail = is_array($state) && !empty($state['reg_mail']);
    $eff = $stored === '' ? '' : dr_reg_effective($stored, $sperre, $mail);
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $h = '<div class="panel sv-darkroom sz-m"><div class="panel-title"><span>// 🔞 Darkroom – Sperre</span></div>'
        . $row('Sperre', $sperre === 'weich' ? 'weich – ohne Recht „🔞 Darkroom“' : 'hart – nur mit Recht „🔞 Darkroom“', $sperre === 'weich' ? 'sv-warn' : 'sv-ok')
        . $row('Immer Pflicht', 'angemeldet · Verified 18+ mit eigenem NSFW-Schalter · Zwei-Faktor · aktiv, nicht gebannt · kein Not-Aus/Wartung');
    if ($stored === '') $h .= $row('Eigene Registrierung', 'unbekannt (Stand vom Server fehlt)');
    else {
        $h .= $row('Eigene Registrierung', e(dr_card_reg_text($eff)) . ($eff !== $stored ? ' <span class="muted small">(gespeichert: ' . e($stored) . ($stored === 'offen' && $sperre !== 'weich' && $mail ? ' – „offen“ nur bei Sperre weich' : (!$mail ? ' – ohne Mailversand aus' : '')) . ')</span>' : ''));
    }
    $h .= '<p class="muted small">Weich: wer durchs Tor kommt, braucht das Recht nicht mehr – Verified 18+ fällt nie weg. Umschalten wirkt bei der nächsten Prüfung '
        . '(hart → weich beendet keine Sitzung, weich → hart beendet Sitzungen ohne Recht). Registrierung „offen“ wirkt nur bei Sperre weich, sonst als „mit Prüfung“. '
        . 'Auf dem Server: <code>ghostnode darkroom sperre hart|weich</code>.</p>';
    if (dr_card_is_owner($me)) {
        if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
        $to = $sperre === 'weich' ? 'hart' : 'weich';
        $h .= '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px" onsubmit="return confirm(' . e(json_encode('Darkroom-Sperre auf „' . $to . '“ umschalten?', JSON_UNESCAPED_UNICODE)) . ')">'
            . csrf_field() . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_dr_sperre"><input type="hidden" name="sperre" value="' . e($to) . '">'
            . (sv_stepup_ok($me) ? '' : sv_stepup_fields($me) . ' ')
            . '<button class="btn btn-sm' . ($to === 'weich' ? ' btn-danger' : ' btn-gold') . '">Sperre auf „' . e($to) . '“ umschalten</button>'
            . '<span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form>';
    } else {
        $h .= '<p class="muted small">' . e(dr_reason_text('besitzerin')) . '</p>';
    }
    return $h . '</div>';
}
