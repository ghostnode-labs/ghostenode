<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server → Dienste → 🐘 GhostSocials: Karte „🛰 Verbindung zur Webseite“ – Stand der Server-Schnittstelle (inc/modules/sozapi.php):
 * eingerichtet, Ziel, Schlüssel-Kennung (nie das Geheimnis), letzter Aufruf von GhostSocials, letzter ping, Warteschlange, OIDC-App.
 * Nur Anzeige + „ping jetzt“ (Recht system.manage, Aktion sozapi_ping in mastodon_card.php, protokolliert). Keine Geheimnisse im HTML.
 */
require_once __DIR__ . '/../modules/sozapi.php';

function sv_sozapi_card(bool $canAct = false): string {
    $s = sozapi_status();
    $when = fn(int $t) => $t > 0 ? date('d.m.Y H:i:s', $t) : '–';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $h = '<div class="panel sv-sozapi sz-m"><div class="panel-title"><span>// 🛰 GhostSocials: Verbindung zur Webseite</span></div>';
    if (!$s['configured']) {
        return $h . '<p class="muted">Nicht eingerichtet. Die gemeinsamen Schlüssel stehen nur in <code>/etc/ghostnode/ghostsozials-web.env</code> (Webseiten-Seite) bzw. der GhostSocials-env – nie hier.</p></div>';
    }
    $stale = $s['last_in'] > 0 && $s['last_in'] < time() - 900;
    $h .= $row('Schnittstelle', 'eingerichtet', 'sv-ok')
        . $row('Schlüssel-Kennung', e($s['kid']) . ($s['prev_kid'] !== '' ? ' (alte Kennung ' . e($s['prev_kid']) . ' noch gültig – Wechsel läuft)' : ''))
        . $row('Ziel (Webseite → GhostSocials)', $s['url_set'] ? e($s['target']) : 'nicht gesetzt', $s['url_set'] ? '' : 'sv-warn')
        . $row('Letzter Aufruf von GhostSocials', e($when($s['last_in'])) . ($s['last_in_kid'] !== '' ? ' · Kennung ' . e($s['last_in_kid']) : ''), $s['last_in'] === 0 || $stale ? 'sv-warn' : 'sv-ok')
        . $row('Letzter ping', $s['ping_ts'] > 0 ? ($s['ping_ok'] ? '● ok · ' . (int)$s['ping_ms'] . ' ms · ' : '● Fehler · ') . e($when($s['ping_ts'])) . ($s['ping_ok'] || $s['ping_err'] === '' ? '' : ' · ' . e($s['ping_err'])) : '–', $s['ping_ts'] > 0 ? ($s['ping_ok'] ? 'sv-ok' : 'sv-bad') : '')
        . $row('Warteschlange', (int)$s['open'] . ' offen' . ($s['failed'] ? ' · ' . (int)$s['failed'] . ' aufgegeben' : ''), $s['failed'] ? 'sv-warn' : '')
        . $row('Anmeldung mit GhostID (OIDC)', $s['oidc'] ? 'eingerichtet (Recht „social.access“, PKCE Pflicht)' : 'App fehlt (<code>php tools/ghostsozials-oidc.php ensure --url=https://social.&lt;domain&gt;</code>)', $s['oidc'] ? 'sv-ok' : 'sv-warn');
    if ($canAct && $s['url_set']) $h .= '<form method="POST" style="margin-top:10px">' . zs_tab_fields() . '<input type="hidden" name="action" value="sozapi_ping"><button class="btn btn-sm" type="submit">ping jetzt</button></form>';
    return $h . '<p class="muted small">Fällt GhostSocials oder diese Verbindung aus, gilt dort „nicht erlaubt“ (Tor zu, Schreiben nach 5 Minuten zu). Schlüsselwechsel: neue Kennung + Geheimnis eintragen, alte als <code>_PREV</code> stehen lassen, später entfernen.</p></div>';
}
