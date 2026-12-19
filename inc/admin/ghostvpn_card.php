<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „🛡 GhostVPN“ (#89, Besitzerin 2026-12-18). Eigene Umsetzung für GhostNode Labs. Logik: inc/modules/ghostvpn.php.
 *
 * Zeigt: Stand der Wand (aus / Hinweis / Pflicht / aus bis … nach Notfall), ob DIESE Anfrage über das eigene Gerät kommt, die Geräte (ohne Schlüssel).
 * Ändern (nur über admin.php → guard_post, Recht system.manage; jede Aktion prüft hier noch einmal):
 *   sv_vpn_reauth   Passwort + ECHTE 2FA (GhostVPN zählt nicht, Ausnahme „vpn“ #115) – für die folgenden Aktionen
 *   sv_vpn_modus    Schalter aus/Hinweis/Pflicht + Notfall-Dauer – nur Besitzerin, echte 2FA; „Pflicht“ und Senken nur über das eigene Gerät
 *   sv_vpn_entzug   Gerät entziehen – Besitzerin jedes, andere nur eigene; fremde echte 2FA, eigenes auch über GhostVPN; wirkt sofort
 *   sv_vpn_notfall  „🛡 VPN-Wand ausschalten (3FA)“ – nur Besitzerin, Passwort + TOTP + Notfallcode (Konsole), 3 Versuche/h
 *   sv_vpn_wand_an  Wand sofort wieder an (Schutz steigt) – nur Besitzerin
 * Neue Geräte legt nur root auf der Konsole an (ghostnode vpn peer add NAME --konto=… --profil=split|voll): privater Schlüssel nie auf der Webseite.
 */
require_once __DIR__ . '/../modules/ghostvpn.php';

const VPN_ADMIN_ACTIONS = ['sv_vpn_reauth' => 'system.manage', 'sv_vpn_modus' => 'system.manage', 'sv_vpn_entzug' => 'system.manage', 'sv_vpn_notfall' => 'system.manage', 'sv_vpn_wand_an' => 'system.manage'];

function admin_vpn_post(string $act, array $in): string {
    $me = current_user();
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    try {
        switch ($act) {
            case 'sv_vpn_reauth':
                return sv_stepup($me, (string)($in['password'] ?? ''), (string)($in['code'] ?? ''), !empty($in['wa_ok']), 'vpn');   // echte 2FA (Ausnahme „vpn“, #115)
            case 'sv_vpn_modus':
                $h = trim((string)($in['stunden'] ?? ''));
                return vpn_set_mode($me, (string)($in['modus'] ?? ''), $h === '' ? null : (ctype_digit($h) ? (int)$h : -1));
            case 'sv_vpn_entzug':
                return vpn_revoke($me, (string)($in['name'] ?? ''));
            case 'sv_vpn_notfall':
                return vpn_notfall_off($me, $in);
            case 'sv_vpn_wand_an':
                return vpn_wand_on($me);
        }
    } catch (VpnError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function sv_vpn_form(string $act, string $inner, string $cls = 'sv-k'): string {
    return '<form method="POST" class="' . e($cls) . '" style="flex-wrap:wrap;justify-content:flex-start;gap:8px"><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="' . e($act) . '">' . $inner . '</form>';
}

/** Karte „🛡 GhostVPN“ ('' ohne Recht system.manage) */
function sv_vpn_card(?array $me): string {
    if (!$me || !in_array('system.manage', (array)($me['permissions'] ?? []), true)) return '';
    $s = vpn_state(); $mode = vpn_mode(); $eff = vpn_mode_effective(); $until = vpn_wand_until();
    $owner = vpn_is_owner($me); $mine = vpn_own_peer($me); $mfa = sv_stepup_ok($me, 'vpn'); $own = $mfa || sv_stepup_ok($me, 'vpn_hoch');   // 🛡 #115: eigenes Gerät entziehen auch über GhostVPN
    $stand = $mode === 'pflicht' && $until > 0 ? '<span class="sv-warn">● aus bis ' . e(date('d.m. H:i', $until)) . ' (Notfall)</span>'
        : ['aus' => '<span class="muted">● aus</span>', 'hinweis' => '<span class="sv-warn">● Hinweis</span>', 'pflicht' => '<span class="sv-ok">● Pflicht</span>'][$mode];
    $h = '<div class="panel sz-m sv-vpn" id="sv-vpn"><div class="panel-title"><span>// 🛡 GhostVPN</span>' . $stand . '</div>'
        . '<p class="muted small">WireGuard auf diesem Server. Bei „Pflicht“ gelten RootAdmin- und SuperAdmin-Rechte nur über das eigene, an das Konto gebundene Gerät – ohne VPN ist man normaler Admin. Die Besitzerin ist nie ausgesperrt; GhostServers (Pelican) bleibt unberührt. Über das eigene Gerät ersetzt es überall im Admin den 2FA-Code (das Passwort bleibt) – außer bei den 2FA-Einstellungen und beim Senken von GhostVPN (Wand, Modus, Geräte anderer): dort Code oder Passkey.</p>';
    if ($b = vpn_banner($me)) $h .= '<p class="sv-warn small" role="status">' . e($b) . '</p>';
    $h .= '<div class="sv-k"><span>Diese Anfrage</span><b>' . ($mine ? '🛡 über dein Gerät „' . e($mine['name']) . '“' : 'nicht über dein GhostVPN-Gerät') . '</b></div>';
    if (!$s || !$s['installed']) {
        return $h . '<p class="muted small">Noch nicht eingerichtet. Auf dem Server (als root): <code>ghostnode vpn install</code>, danach je Gerät <code>ghostnode vpn peer add NAME --konto=BENUTZER --profil=split</code> (QR-Code nur in der Konsole).</p></div>';
    }
    $h .= '<div class="sv-k"><span>Port</span><b>UDP ' . (int)$s['port'] . '</b></div>';
    $h .= '<div class="sv-k"><span>Weg über nginx</span><b>' . (vpn_front_ready() ? '<span class="sv-ok">● Nachweis eingerichtet</span>'
        : '<span class="sv-warn">● fehlt – am Server <code>ghostnode update</code> ausführen (bis dahin zählt kein Gerät)</span>') . '</b></div>';
    $peers = $s['peers']; $rev = vpn_revoked();
    if ($rev === null) { $h .= '<p class="sv-warn small" role="status">Liste entzogener Geräte gerade nicht lesbar (Datenbank) – bis dahin zählt kein Gerät.</p>'; $rev = []; }
    if (!$owner) $peers = array_values(array_filter($peers, fn($p) => $p['konto_id'] === (int)$me['id']));
    $h .= '<table class="sv-t"><thead><tr><th scope="col">Gerät</th><th scope="col">Konto</th><th scope="col">Profil</th><th scope="col">Zuletzt</th><th scope="col">Aktion</th></tr></thead><tbody>';
    if (!$peers) $h .= '<tr><td colspan="5" class="muted small">' . ($owner ? 'Noch keine Geräte.' : 'Du hast kein eigenes GhostVPN-Gerät.') . '</td></tr>';
    foreach ($peers as $p) {
        $gone = isset($rev[$p['pub']]);
        $act = $gone ? '<span class="muted small">entzogen</span>'
            : ($mfa || ($own && $p['konto_id'] === (int)$me['id']) ? sv_vpn_form('sv_vpn_entzug', '<input type="hidden" name="name" value="' . e($p['name']) . '"><button class="btn btn-sm btn-danger" onclick="return confirm(' . e(json_encode('Gerät „' . $p['name'] . '“ entziehen? Es zählt sofort nicht mehr.', JSON_UNESCAPED_UNICODE)) . ')">Entziehen</button>', 'sv-vpn-row')
                : '<span class="muted small">erst bestätigen</span>');
        $h .= '<tr><td><b>' . e($p['name']) . '</b>' . ($mine && $mine['pub'] === $p['pub'] ? ' <span class="sv-su-tag">jetzt</span>' : '') . '<br><span class="muted small">' . e($p['ip4']) . '</span></td>'
            . '<td>' . e($p['konto'] !== '' ? $p['konto'] : '#' . $p['konto_id']) . '</td><td>' . ($p['profil'] === 'voll' ? 'voll' : 'split') . '</td>'
            . '<td class="small">' . ($p['handshake'] > 0 ? e(date('d.m. H:i', $p['handshake'])) : '–') . '</td><td style="text-align:right">' . $act . '</td></tr>';
    }
    $h .= '</tbody></table>';
    if (!$mfa) $h .= sv_vpn_form('sv_vpn_reauth', '<span class="muted small" style="flex-basis:100%">Schalter und fremde Geräte brauchen Passwort + echte 2FA (Code oder Passkey; GhostVPN zählt hier nicht, gilt 5 Minuten):</span>'
        . sv_stepup_fields($me, 'vpn') . ' <button class="btn btn-sm">Bestätigen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span>');
    if (!$owner) return $h . '<p class="muted small">Neue Geräte legt die Besitzerin auf der Konsole an.</p></div>';
    // ---- nur die Besitzerin: Schalter, Wand, Notfall
    if ($mfa) {
        $opt = '';
        foreach (VPN_MODES as $k => $l) $opt .= '<option value="' . e($k) . '"' . ($k === $mode ? ' selected' : '') . '>' . e($l) . '</option>';
        $h .= sv_vpn_form('sv_vpn_modus', '<label class="field" for="sv-vpn-modus" style="flex-basis:100%">Schalter (nur du)</label><select id="sv-vpn-modus" name="modus">' . $opt . '</select>'
            . ' <label class="small" for="sv-vpn-std">Notfall-Dauer (h)</label><input id="sv-vpn-std" name="stunden" type="number" min="1" max="' . VPN_WAND_STD_MAX . '" value="' . vpn_wand_hours() . '" style="width:5em">'
            . ' <button class="btn btn-sm btn-gold">Speichern</button>');
        $h .= '<p class="muted small">„Pflicht“ und das Senken gehen nur über dein eigenes Gerät. Ohne VPN: Notfall unten.</p>';
    }
    if ($mode === 'pflicht' && $until > 0) $h .= sv_vpn_form('sv_vpn_wand_an', '<span class="small">Die Wand ist bis ' . e(date('d.m. H:i', $until)) . ' aus.</span> <button class="btn btn-sm">🛡 Wand jetzt wieder an</button>');
    if ($mode === 'pflicht') {
        $r = vpn_rate_state();
        $h .= '<details class="sv-vpn-notfall"' . ($mine ? '' : ' open') . '><summary>🛡 VPN-Wand ausschalten (3FA)</summary>'
            . '<p class="muted small">Nur wenn das VPN nicht geht (Server-WireGuard kaputt, Handy weg, unterwegs): Passwort + Code aus der Authenticator-App + Einmal-Notfallcode von der Konsole (<code>ghostnode vpn notfallcode</code>). Die Wand ist danach ' . vpn_wand_hours() . ' h aus und geht von selbst wieder an. Höchstens ' . VPN_RATE_MAX . ' Versuche je Stunde; jede Nutzung bekommst du per Mail. Empfohlen für später: ein Passkey oder YubiKey Bio mit Fingerabdruck als dritter Faktor.</p>'
            . ($r['locked_until'] > 0 ? '<p class="sv-bad small" role="alert">Gesperrt bis ' . e(date('H:i', $r['locked_until'])) . ' Uhr (zu viele Fehlversuche).</p>'
                : (!vpn_notfallcode_active() ? '<p class="sv-warn small">Kein Notfallcode vorhanden – auf dem Server: <code>ghostnode vpn notfallcode</code> (Notweg ohne Webseite: <code>ghostnode vpn wand aus</code>).</p>' : '')
                . sv_vpn_form('sv_vpn_notfall', '<input type="password" name="password" autocomplete="current-password" required placeholder="Passwort" aria-label="Passwort">'
                    . ' <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="\d{3} ?\d{3}" required placeholder="2FA-Code" aria-label="Code aus der Authenticator-App" style="width:8em">'
                    . ' <input name="notfallcode" autocomplete="off" spellcheck="false" required minlength="20" maxlength="32" placeholder="Notfallcode" aria-label="Einmal-Notfallcode von der Konsole" style="width:14em">'
                    . ' <button class="btn btn-sm btn-danger">VPN-Wand ausschalten</button>'))
            . '</details>';
    }
    return $h . '<p class="muted small">Neues Gerät (Konsole): <code>ghostnode vpn peer add NAME --konto=BENUTZER --profil=split|voll</code> · QR: <code>ghostnode vpn peer qr NAME</code></p></div>';
}
