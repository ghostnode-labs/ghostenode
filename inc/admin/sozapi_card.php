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
    $h = '<div class="panel sv-sozapi sz-m"><div class="panel-title"><span>// ' . gn_wolf_img(18) . ' GhostSocials: Verbindung zur Webseite</span></div>';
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

/**
 * R5d: „GhostSocials: gemeldete 18+-Beiträge“ – Nummer der Meldung, Anzahl, Zeit (dringende zuerst, mit Symbol und Wort gekennzeichnet; erledigte darunter); kein Inhalt, keine Konten. Nur für den wirksamen
 * 🔞 18+-Moderator (adult_mod_ok: Recht adult.moderate + eigenes gültiges Verified 18+, kein Not-Aus). Für alle anderen (und bei jedem Fehler) leerer
 * Text: kein verstecktes Element, kein Hinweis, dass es die Liste gibt. Bearbeitet wird in GhostSocials selbst.
 */
function sv_sozapi_adult_card(?array $viewer): string {
    $rows = sozapi_adult_reports_list($viewer);
    require_once __DIR__ . '/../modules/age18acc.php';
    if (!adult_mod_ok($viewer)) return '';
    $h = '<div class="panel sv-sozapi-adult sz-m"><div class="panel-title"><span>// 18+ ' . gn_wolf_img(18) . ' GhostSocials: gemeldete 18+-Beiträge</span></div>';
    if (!$rows) return $h . '<p class="muted">Keine gemeldeten Meldungen.</p></div>';
    $open = array_values(array_filter($rows, fn($r) => empty($r['done'])));
    $closed = array_values(array_filter($rows, fn($r) => !empty($r['done'])));
    $table = function (array $list): string {
        $t = '<div style="overflow-x:auto"><table class="ls-tbl"><thead><tr><th>Meldung</th><th>Beiträge</th><th>Zuletzt</th></tr></thead><tbody>';
        foreach ($list as $r) {
            $u = !empty($r['urgent']) && empty($r['done']);
            $t .= '<tr' . ($u ? ' data-urgent="1" style="font-weight:700"' : '') . '><td>' . ($u ? '<span class="sv-bad" style="border:2px solid currentColor;border-radius:6px;padding:1px 6px;margin-right:6px;white-space:nowrap">' . gn_ui('warnung') . ' DRINGEND</span> ' : '')
                . '#' . (int)$r['rid'] . '</td><td>' . (int)$r['cnt'] . '</td><td>' . e(date('d.m.Y H:i', (int)$r['last_ts'])) . '</td></tr>';
        }
        return $t . '</tbody></table></div>';
    };
    $urgent = count(array_filter($open, fn($r) => !empty($r['urgent'])));
    if ($urgent) $h .= '<p class="sv-bad" role="status"><strong>' . gn_ui('warnung') . ' Dringend: ' . $urgent . ($urgent === 1 ? ' Meldung' : ' Meldungen') . ' – bitte zuerst prüfen.</strong></p>';
    $h .= $open ? $table($open) : '<p class="muted">Keine offenen Meldungen.</p>';
    if ($closed) $h .= '<h4 style="margin:14px 0 6px">✓ Erledigt</h4>' . $table($closed);
    return $h . '<p class="muted small">Wird in GhostSocials bearbeitet (Moderation → Meldungen).</p></div>';
}
