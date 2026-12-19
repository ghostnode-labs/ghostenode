<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „🔞 Darkroom – Sperre“ (Besitzerin 2026-12-13). Zeigt die Sperre (hart/weich) und die Registrierung des Darkrooms
 * (gespeichert + wirksam: „offen“ wirkt nur bei Sperre weich, sonst „pruefung“ – dr_reg_effective) und hat EINEN Schalter: Sperre umschalten.
 * Umschalten darf NUR die Besitzerin – gleiche Prüfung wie die manuelle Verified-18+-Vergabe (nx_age_is_owner: auth_account(), echt angemeldet,
 * nicht „Ansicht als Rolle“) plus frisches Passwort + 2FA (sv_stepup, 5 min). Jeder Versuch steht im Audit-Log (security).
 * Leitung 2026-12-13: hart → weich (Schutz sinkt) zusätzlich NUR mit Geräte-Freigabe der Besitzerin (Anfrage FG_DR_ACTION, wie age_grant;
 * ohne eingetragenes Freigabe-Gerät oder mit fehlerhafter Liste gar nicht – dann nur root im Terminal: ghostnode darkroom sperre weich).
 * weich → hart (Schutz steigt) sofort, ohne Gerät; offene „weich“-Anfragen werden dabei abgebrochen.
 * Sichtbar mit system.manage (wie die Server-Karten), nur wenn der Darkroom auf diesem Server eingerichtet ist (Tor-Einstellung lesbar).
 * Daten der Registrierung: /var/lib/ghostnode/darkroom.json (ghostnode-root.sh, 0640 root:Web-Benutzer, ohne Geheimnisse).
 */
require_once __DIR__ . '/../modules/darkroom.php';

/** Aktion der Karte → Recht (admin.php: guard_post); umschalten prüft zusätzlich die Besitzerin + Passwort/2FA */
const DR_ADMIN_ACTIONS = ['sv_dr_sperre' => 'system.manage', 'sv_dr_strip' => 'system.manage', 'sv_ch18' => 'system.manage'];   // sv_ch18: 🔞 GhostStrip Chat (nur die Besitzerin, prüft admin_chat18_post)

/**
 * POST „sv_dr_strip“: 🔞 GhostStrip an/aus bzw. Bild-Vorschau in Discord an/aus (inc/modules/strip.php). Einschalten (Schutz sinkt) NUR die
 * Besitzerin mit Passwort + 2FA (sv_stepup) und – sobald ein Freigabe-Gerät eingetragen ist – mit ihrer Geräte-Freigabe (FG_STRIP_ACTION, wie
 * Darkroom „weich“ und der 2FA-Hebel; Geräte-Liste fehlerhaft → gar nicht). Ausschalten (Schutz steigt) sofort, jede Person mit system.manage,
 * offene Anfragen verfallen. Jeder Versuch im Audit-Log (security).
 */
function admin_darkroom_strip_post(?array $me, array $in): string {
    require_once __DIR__ . '/../modules/strip.php';
    $what = (string)($in['was'] ?? ''); $on = ($in['an'] ?? '') === '1';
    $key = ['strip' => STRIP_ON_SETTING, 'vorschau' => STRIP_PREVIEW_SETTING][$what] ?? '';
    if ($key === '') throw new InvalidArgumentException('Unbekannte Einstellung.');
    $label = $what === 'strip' ? 'GhostStrip' : 'GhostStrip-Vorschau in Discord';
    if ($on) {
        if (!dr_card_is_owner($me)) {
            audit('GhostStrip: Einschalten abgelehnt', $label . ' – nicht die Besitzerin', 'security', $me);
            throw new InvalidArgumentException('Einschalten darf nur die Besitzerin.');
        }
        if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
        if (!sv_stepup_ok($me)) {
            if (trim((string)($in['password'] ?? '')) === '') throw new InvalidArgumentException('Bitte mit Passwort und 2FA bestätigen.');
            sv_stepup($me, (string)$in['password'], (string)($in['code'] ?? ''), !empty($in['wa_ok']));
        }
    }
    if (!function_exists('fg_create')) require_once __DIR__ . '/../modules/freigabe.php';
    if (!$on) fg_dr_cancel($me, FG_STRIP_ACTION, $what, $label . ' ausgeschaltet');   // Schutz steigt → offene Anfragen verfallen
    if (setting($key, '0') === ($on ? '1' : '0')) return $label . ' ist schon ' . ($on ? 'an' : 'aus') . '.';
    if ($on) {
        $ap = fg_approvers();
        if ($ap['state'] === 'fehler') {
            audit('GhostStrip: Einschalten abgelehnt', $label . ' – Liste der Freigabe-Geräte fehlerhaft', 'security', $me);
            throw new InvalidArgumentException('Die Liste der Freigabe-Geräte ist fehlerhaft – Schutz senken geht gerade nicht (als root prüfen: ghostnode freigabe geraet).');
        }
        if ($ap['state'] === 'an') {
            $r = fg_create($me, FG_STRIP_ACTION, $what, true);
            if (!empty($r['existing'])) return $label . ': die Anfrage wartet schon auf deine Freigabe in der Admin-App (bis ' . date('H:i', (int)$r['expires']) . ').';
            audit('GhostStrip: Einschalten angefragt', $label . ' – wartet auf die Geräte-Freigabe der Besitzerin (Anfrage ' . $r['rid'] . ')', 'security', $me);
            return '🔐 Bestätige in der Admin-App auf deinem Gerät („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann gilt: ' . $label . ' an.';
        }
    }
    set_setting($key, $on ? '1' : '0');
    audit('GhostStrip: ' . $label . ' ' . ($on ? 'an' : 'aus'), $what === 'vorschau' && $on ? 'Bilder gehen an Discord (US-Anbieter, CLOUD Act) – nur auf Servern, die es selbst einschalten' : '', 'security', $me);
    return $label . ' ist jetzt ' . ($on ? 'an' : 'aus') . '.';
}

/** Zeilen „GhostStrip“ der Karte (Anzeige + Schalter) */
function dr_card_strip_html(?array $me): string {
    require_once __DIR__ . '/../modules/strip.php';
    $on = setting(STRIP_ON_SETTING, '0') === '1'; $pv = strip_preview_allowed();
    $st = strip_stats(7); $why = strip_off_reason();
    $owner = dr_card_is_owner($me);
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
    $form = function (string $was, bool $to, string $label, bool $danger) use ($me, $owner): string {
        if ($to && !$owner) return '';
        return '<form method="POST" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">' . csrf_field()
            . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_dr_strip"><input type="hidden" name="was" value="' . e($was) . '"><input type="hidden" name="an" value="' . ($to ? '1' : '0') . '">'
            . ($to && !sv_stepup_ok($me) ? sv_stepup_fields($me) . ' ' : '')
            . '<button class="btn btn-sm' . ($danger ? ' btn-danger' : '') . '">' . e($label) . '</button></form>';
    };
    $row = fn(string $k, string $v) => '<div class="sv-k"><span>' . e($k) . '</span><b>' . $v . '</b></div>';
    return $row('🔞 GhostStrip', e($on ? ($why === '' ? 'an' : 'an, aber geschlossen: ' . strip_reason_text($why)) : 'aus (Standard)') . ' ' . $form('strip', !$on, $on ? 'Ausschalten' : 'Einschalten', !$on))
        . $row('Vorschau in Discord', e($pv ? 'erlaubt (Bilder gehen an Discord – US-Anbieter, CLOUD Act)' : 'aus – nur Links zur Webseite (Standard; Bilder in Discord lägen bei einem US-Anbieter, CLOUD Act)') . ' ' . $form('vorschau', !$pv, $pv ? 'Verbieten' : 'Erlauben', !$pv))
        . $row('Abrufe (7 Tage)', 'Webseite ' . (int)$st['web'] . ' · Bot ' . (int)$st['bot'])
        . '<p class="muted small">Nur Beiträge mit Freigabe der Person (Standard aus) und Sichtbarkeit „öffentlich“; nur NSFW-Seite und Bot mit eigenem Schlüssel. Einschalten nur die Besitzerin.</p>';
}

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
    if (!function_exists('fg_create')) require_once __DIR__ . '/../modules/freigabe.php';
    $old = dr_sperre();
    if ($mode === 'weich') {   // Schutz sinkt → nur mit Geräte-Freigabe der Besitzerin (fg_decide → fg_dr_apply schaltet)
        if ($old === 'weich') return 'Sperre ist schon „weich“.';
        $ap = fg_approvers();
        if ($ap['state'] !== 'an') {
            audit('Darkroom: Sperre weich abgelehnt', 'ohne Geräte-Freigabe nicht möglich (' . ($ap['state'] === 'fehler' ? 'Liste der Freigabe-Geräte fehlerhaft' : 'kein Freigabe-Gerät eingetragen') . ')', 'security', $me);
            throw new InvalidArgumentException('Sperre „weich“ senkt den Schutz und braucht die Freigabe auf deinem Gerät (Admin-App) – auf diesem Server ist '
                . ($ap['state'] === 'fehler' ? 'die Liste der Freigabe-Geräte fehlerhaft' : 'noch kein Freigabe-Gerät eingetragen') . '. Als root: ghostnode freigabe geraet add <fingerabdruck> – oder im Terminal: ghostnode darkroom sperre weich.');
        }
        $r = fg_create($me, FG_DR_ACTION, 'weich', true);
        if (!empty($r['existing'])) return 'Die Anfrage „Sperre weich“ wartet schon auf deine Freigabe in der Admin-App (bis ' . date('H:i', (int)$r['expires']) . ').';
        audit('Darkroom: Sperre weich angefragt', 'wartet auf die Geräte-Freigabe der Besitzerin (Anfrage ' . $r['rid'] . ')', 'security', $me);
        return '🔐 Bestätige in der Admin-App auf deinem Gerät („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann gilt Sperre „weich“.';
    }
    $cancel = fg_dr_cancel($me);   // Schutz steigt → sofort; offene „weich“-Anfragen verfallen
    dr_sperre_set($mode, $me, 'Zentrale (Besitzerin)');
    if ($old === $mode) return 'Sperre ist schon „' . $mode . '“.' . ($cancel ? ' Offene Anfrage „weich“ abgebrochen.' : '');
    return 'Sperre „hart“: nur mit Recht „🔞 Darkroom“ – Sitzungen ohne Recht enden bei der nächsten Anfrage.' . ($cancel ? ' Offene Anfrage „weich“ abgebrochen.' : '');
}

/** offene Anfrage „Sperre weich“ (Ablauf-Zeit) oder 0 – nur Anzeige */
function dr_card_pending(): int {
    try {
        if (!function_exists('fg_schema')) require_once __DIR__ . '/../modules/freigabe.php';
        fg_schema();
        $st = site_db()->prepare("SELECT MAX(expires) FROM admin_approvals WHERE action = ? AND status = 'offen' AND expires >= ?"); $st->execute([FG_DR_ACTION, fg_now()]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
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
        . $row('Immer Pflicht', 'angemeldet · Verified 18+ mit eigenem NSFW-Schalter · Zwei-Faktor · aktiv, nicht gebannt · kein Not-Aus/Wartung')
        . dr_card_strip_html($me);
    if ($stored === '') $h .= $row('Eigene Registrierung', 'unbekannt (Stand vom Server fehlt)');
    else {
        $h .= $row('Eigene Registrierung', e(dr_card_reg_text($eff)) . ($eff !== $stored ? ' <span class="muted small">(gespeichert: ' . e($stored) . ($stored === 'offen' && $sperre !== 'weich' && $mail ? ' – „offen“ nur bei Sperre weich' : (!$mail ? ' – ohne Mailversand aus' : '')) . ')</span>' : ''));
    }
    $h .= '<p class="muted small">Weich: wer durchs Tor kommt, braucht das Recht nicht mehr – Verified 18+ fällt nie weg. Auf „weich“ (Schutz sinkt) nur mit Freigabe '
        . 'auf dem Gerät der Besitzerin (Admin-App); auf „hart“ sofort. Umschalten wirkt bei der nächsten Prüfung '
        . '(hart → weich beendet keine Sitzung, weich → hart beendet Sitzungen ohne Recht). Registrierung „offen“ wirkt nur bei Sperre weich, sonst als „mit Prüfung“. '
        . 'Auf dem Server: <code>ghostnode darkroom sperre hart|weich</code>.</p>';
    if (dr_card_is_owner($me)) {
        if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
        $to = $sperre === 'weich' ? 'hart' : 'weich';
        if ($to === 'weich' && ($pend = dr_card_pending()) > 0) $h .= $row('Anfrage „weich“', 'wartet auf deine Freigabe in der Admin-App (bis ' . e(date('H:i', $pend)) . ')', 'sv-warn');
        $h .= '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px" onsubmit="return confirm(' . e(json_encode('Darkroom-Sperre auf „' . $to . '“ umschalten?', JSON_UNESCAPED_UNICODE)) . ')">'
            . csrf_field() . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_dr_sperre"><input type="hidden" name="sperre" value="' . e($to) . '">'
            . (sv_stepup_ok($me) ? '' : sv_stepup_fields($me) . ' ')
            . '<button class="btn btn-sm' . ($to === 'weich' ? ' btn-danger' : ' btn-gold') . '">' . ($to === 'weich' ? 'Sperre „weich“ anfragen (Geräte-Freigabe)' : 'Sperre auf „hart“ umschalten') . '</button>'
            . '<span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form>';
    } else {
        $h .= '<p class="muted small">' . e(dr_reason_text('besitzerin')) . '</p>';
    }
    return $h . '</div>';
}

// ---------------------------------------------------------------- 🔞 GhostStrip Chat (18+-Räume in GhostChat, inc/modules/chat18.php)
/**
 * POST „sv_ch18“: nur die Besitzerin (nx_age_is_owner) mit Passwort + 2FA (sv_stepup, 5 min). op = space (Space anlegen lassen) | raum
 * (Raum anlegen lassen, name) | freigeben (Sperre nach Not-Aus aufheben – nur über ihr eigenes GhostVPN-Gerät, dann ohne weitere Abfrage
 * (#115); nur ohne Not-Aus; mit eingetragenem Freigabe-Gerät nur über die
 * Geräte-Freigabe der Besitzerin, Anfrage chat18_frei; Liste der Geräte fehlerhaft → abgelehnt). Angelegt wird vom Root-Script beim nächsten
 * Abgleich (≤ 1 min, System-Konto). Jeder Versuch steht im Audit-Log (security).
 */
function admin_chat18_post(?array $me, array $in): string {
    require_once __DIR__ . '/../modules/chat18.php';
    $op = (string)($in['op'] ?? '');
    if (!dr_card_is_owner($me)) {
        audit('🔞 GhostStrip Chat: Verwaltung abgelehnt', (!$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'nicht die Besitzerin')) . ' → ' . mb_substr($op, 0, 12), 'security', $me);
        throw new InvalidArgumentException('Die 🔞-Räume verwaltet nur die Besitzerin.');
    }
    if (!in_array($op, ['space', 'raum', 'freigeben'], true)) throw new InvalidArgumentException('Unbekannte Aktion.');
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
    if ($op === 'freigeben') {
        // 🛡 #115 (Besitzerin 2026-12-18): Sperre nach Not-Aus aufheben – NUR die Besitzerin und NUR über ihr eigenes GhostVPN-Gerät, dann ohne
        // weitere Abfrage (kein Passwort/Code). Ohne eigenes Gerät: abgelehnt (auch mit Passwort + 2FA). Weiter gelten: Not-Aus der Webseite noch an
        // → abgelehnt; mit eingetragenem Freigabe-Gerät nur über die Geräte-Freigabe (Liste kaputt → abgelehnt) – ch18_release_request.
        $peer = function_exists('vpn_is_owner') && vpn_is_owner($me) ? vpn_2fa_peer($me, 'ch18') : null;
        if ($peer === null) {
            audit('🔞 GhostStrip Chat: Freigabe abgelehnt', 'nicht über das eigene GhostVPN-Gerät der Besitzerin', 'security', $me);
            throw new InvalidArgumentException('Die 🔞-Räume gibst du nach einem Not-Aus nur über dein eigenes GhostVPN-Gerät wieder frei – verbinde es und lade die Seite neu.');
        }
        vpn_2fa_audit($me, $peer, '🔞 GhostStrip Chat: Räume nach Not-Aus freigeben (Besitzerin, ohne weitere Abfrage)');
        return ch18_release_request($me);
    }
    if (!sv_stepup_ok($me)) {
        if (trim((string)($in['password'] ?? '')) === '') throw new InvalidArgumentException('Bitte mit Passwort und 2FA bestätigen.');
        sv_stepup($me, (string)$in['password'], (string)($in['code'] ?? ''), !empty($in['wa_ok']));
    }
    if (ch18_locked()) throw new InvalidArgumentException('Die 🔞-Räume sind nach einem Not-Aus gesperrt – erst freigeben.');
    if ($op === 'space') return ch18_space_wish($me) ? 'Space angefragt – das System-Konto legt ihn innerhalb einer Minute an.' : 'Der Space ist schon angelegt bzw. angefragt.';
    ch18_room_wish($me, (string)($in['name'] ?? ''));
    return 'Raum angefragt – das System-Konto legt ihn innerhalb einer Minute an und lädt alle Mitglieder ein.';
}

/** Karte „🔞 GhostStrip Chat“ – nur für die Besitzerin (sonst ''), nur wenn GhostChat eingerichtet ist ($installed: Stand matrix.json) */
function sv_chat18_card(?array $me, bool $installed): string {
    if (!$installed || !$me || !empty($me['preview']) || !dr_card_is_owner($me)) return '';
    try {
        require_once __DIR__ . '/../modules/chat18.php';
        $rooms = ch18_rooms(); $stat = ch18_status(); $lock = ch18_locked();
        $ops = (int)site_db()->query('SELECT COUNT(*) FROM chat18_optin')->fetchColumn();
    } catch (Throwable $e) { error_log('chat18 card: ' . $e->getMessage()); return ''; }
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $form = fn(string $op, string $inner, string $btn, string $cls = 'btn-gold', string $ask = '') => '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px"'
        . ($ask !== '' ? ' onsubmit="return confirm(' . e(json_encode($ask, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_ch18"><input type="hidden" name="op" value="' . e($op) . '">' . $inner
        . ($op === 'freigeben' || sv_stepup_ok($me) ? '' : sv_stepup_fields($me) . ' ') . '<button class="btn btn-sm ' . $cls . '">' . e($btn) . '</button></form>';   // 🛡 freigeben: nur über ihr GhostVPN-Gerät, ohne Abfrage (#115)
    $h = '<div class="panel sv-chat18 sz-m"><div class="panel-title"><span>// ' . e(CH18_NAME) . '</span></div>'
        . $row('Zustand', $lock ? 'gesperrt (Not-Aus) – alle entfernt, Räume blockiert' : 'frei', $lock ? 'sv-bad' : 'sv-ok')
        . $row('Zustimmungen', (string)$ops)
        . $row('Letzter Abgleich', isset($stat['time']) ? e(date('d.m.Y H:i', (int)$stat['time'])) . ' · ' . (int)($stat['invited'] ?? 0) . ' eingeladen · ' . (int)($stat['kicked'] ?? 0) . ' entfernt'
            . (!empty($stat['fehler']) ? ' · <span class="sv-warn">' . e(implode('; ', (array)$stat['fehler'])) . '</span>' : '') : 'noch keiner');
    $list = '';
    foreach ($rooms as $r) $list .= '<li>' . ($r['kind'] === 'space' ? '🗂 ' : '# ') . e((string)$r['name']) . ' <span class="muted small">(' . e((string)$r['status']) . ($r['room_id'] !== '' ? ' · ' . e((string)$r['room_id']) : '') . ')</span></li>';
    $h .= $list !== '' ? '<ul class="small" style="margin:6px 0 10px;padding-left:18px;overflow-wrap:anywhere">' . $list . '</ul>' : '<p class="muted small">Noch kein Space – unten anlegen (oder als root: <code>ghostnode matrix strip einrichten</code>).</p>';
    $h .= '<p class="muted small">Nur auf Einladung (durch das System-Konto), nie im Raumverzeichnis, keine Gäste, Verlauf erst ab Beitritt, Ende-zu-Ende-verschlüsselt, ohne Föderation, '
        . 'für Brücken und Bots gesperrt. Eingeladen wird, wer auf <a href="chat18.php">🔞 GhostChat-Räume</a> zugestimmt hat und durchs Darkroom-Tor kommt; alle anderen entfernt der Abgleich jede Minute. '
        . 'Moderation: Recht „' . e(CH18_PERM_MOD) . '“ (nur du vergibst es). Not-Aus → alle hinaus, Räume blockiert; freigeben nur du.</p>';
    if ($lock) {
        if (($pend = ch18_release_pending()) > 0) $h .= $row('Anfrage „freigeben“', 'wartet auf deine Freigabe in der Admin-App (bis ' . e(date('H:i', $pend)) . ')', 'sv-warn');
        $h .= function_exists('vpn_2fa_peer') && vpn_2fa_peer($me, 'ch18') !== null   // 🛡 #115: nur über ihr eigenes GhostVPN-Gerät, dann ohne weitere Abfrage
            ? $form('freigeben', '', 'Räume wieder freigeben (mit Freigabe-Gerät: Bestätigung in der Admin-App)', 'btn-danger', 'Sperre aufheben? Danach lädt der Abgleich wieder alle ein, die zugestimmt haben und durchs Tor kommen.')
            : '<p class="sv-warn small">🛡 Freigeben nach einem Not-Aus geht nur über dein eigenes GhostVPN-Gerät – verbinde es und lade die Seite neu.</p>';
    } else {
        if (!array_filter($rooms, fn($r) => $r['kind'] === 'space')) $h .= $form('space', '', 'Space anlegen');
        $h .= $form('raum', '<input type="text" name="name" maxlength="60" required placeholder="Raum-Name" aria-label="Name des neuen Raums" style="min-height:32px">', 'Raum anlegen');
    }
    $h .= '<span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span>';
    return $h . '</div>';
}
