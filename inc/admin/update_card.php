<?php
require_once __DIR__ . '/system_pages.php';   // Rücksprung auf die richtige Seite (zs_tab_fields)
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „⬆️ Update freigeben“ (Besitzerin, 2026-12-08; Überarbeitung nach Sicherheits-Prüfung) – eigene Umsetzung.
 * Logik: inc/modules/updfreigabe.php, Prüfung im Root-Agent (Block gn-update-agent), Einmal-Pin in gn_git_update (Block gn-sec94).
 *
 * Die Karte fragt nur an und zeigt den Stand. Freigegeben wird NICHT hier, sondern auf der eigenen, statischen Freigabe-Seite
 * https://freigabe.<DOMAIN> mit dem eigenen Update-Passkey – die Karte verlinkt nur dorthin. Je Teil: installierter Commit, neuester Commit auf dem
 * festen Zweig und die neuen Commits (Betreffzeilen, escaped) vom Root-Agent. Ohne Update-Passkey, ohne Freigabe-Seite/DNS oder mit Update-Sperre
 * erklärt die Karte den nächsten Schritt und „Update anfragen“ bleibt aus. Der Weg über ein signiertes Tag vom PC bleibt unverändert.
 */
require_once __DIR__ . '/../modules/updfreigabe.php';

const UF_ADMIN_ACTIONS = ['sv_upd_req' => 'system.manage'];

/** Formular „Update anfragen“ → Meldung */
function sv_upd_post(array $in): string {
    $me = current_user();
    try { $r = uf_request($me, (string)($in['teil'] ?? ''), (string)($in['sha'] ?? '')); }
    catch (InvalidArgumentException $e) { audit('Server: Update-Freigabe nicht angefragt', mb_substr($e->getMessage(), 0, 160), 'security'); throw $e; }
    if (!empty($r['existing'])) return 'Diese Anfrage läuft schon – unten den Link zur Freigabe-Seite benutzen (bis ' . date('H:i', (int)$r['expires']) . ').';
    audit('Server: Update-Freigabe angefragt', (string)$r['arg'], 'security');
    return 'Update angefragt – der Server prüft den Commit und legt ihn innerhalb einer Minute auf die Freigabe-Seite. Dort mit deinem Update-Passkey freigeben (bis ' . date('H:i', (int)$r['expires']) . ').';
}

function sv_upd_short(string $sha): string { return $sha === '' ? '–' : '<code title="' . e($sha) . '">' . e(substr($sha, 0, 12)) . '</code>'; }

function sv_upd_card(): string {
    $me = current_user() ?: [];
    try { fg_expire(); uf_sync(); $inf = uf_info(); } catch (Throwable $e) { return ''; }
    $owner = uf_is_owner($me ?: null); $panic = uf_panic(); $on = $inf['state'] === 'an';
    $host = $inf['host'] !== '' ? $inf['host'] : 'freigabe.<domain>';
    $h = '<div class="panel sz-m sv-upd" id="sv-upd"><div class="panel-title"><span>// ' . gn_img('ghostdrop', 22) . ' Update freigeben</span><span class="' . ($on ? 'sv-ok' : ($inf['state'] === 'fehler' ? 'sv-bad' : 'sv-warn')) . '">'
        . ($on ? '● ' . count($inf['fps']) . ' Update-Passkey' . (count($inf['fps']) === 1 ? '' : 's') : ($inf['state'] === 'fehler' ? '● Fehler' : '○ nicht eingerichtet')) . '</span></div>'
        . '<p class="muted small">Zwei Wege für Updates: wie bisher ein <b>signiertes Tag vom PC</b> – oder hier einen bestimmten Commit anfragen und ihn auf der eigenen Freigabe-Seite <b>' . e($host) . '</b> mit deinem <b>Update-Passkey</b> freigeben. Der Server prüft die Bestätigung selbst und installiert nur Commits des festen Zweigs, die neuer sind als der installierte Stand.</p>'
        . '<p class="muted small">Grenze: Die Freigabe-Seite zeigt die Commits aus dem git des Servers (Betreffzeilen). Wer bei GitHub auf den Zweig schreiben kann, kann dort Commits ablegen – prüfe die Liste vor der Freigabe. Das signierte Tag vom PC bleibt der stärkere Weg.</p>';
    if ($inf['state'] === 'fehler') $h .= '<p class="sv-bad small" role="alert">' . gn_ui('warnung') . ' ' . e($inf['error'] ?: 'Passkey-Liste auf dem Server ist nicht in Ordnung.') . '</p>';
    if (!$inf['seite']) $h .= '<p class="sv-warn small">Die Freigabe-Seite <b>' . e($host) . '</b> ist noch nicht eingerichtet: DNS-Eintrag (A/AAAA) für <code>' . e($host) . '</code> auf diesen Server anlegen, dann als root <code>ghostnode update</code> (prüfen: <code>ghostnode check</code>).</p>';
    if (!$on) $h .= '<p class="sv-warn small">Einmal einrichten (als root im Terminal): <code>ghostnode freigabe passkey neu</code> – öffne den angezeigten Link auf deinem Gerät, erstelle den Update-Passkey und vergleiche den Fingerabdruck auf der Seite mit dem im Terminal. Die Anmelde-Passkeys der Webseite zählen dafür nie.</p>';
    if ($inf['sperre']) $h .= '<p class="sv-bad small" role="alert">Update-Sperre ist an (Not-Aus wurde gesehen) – aufheben nur als root: <code>ghostnode freigabe sperre aus</code>.</p>';
    if ($panic) $h .= '<p class="sv-bad small" role="alert">Not-Aus ist an – Update-Freigaben sind gesperrt.</p>';
    if (!$owner) $h .= '<p class="muted small">Updates freigeben kann nur die Besitzerin (mit ihrem Update-Passkey).</p>';
    $can = $owner && $on && !$panic && $inf['seite'] && !$inf['sperre'];
    $ok = $can && sv_stepup_ok($me ?: null);
    foreach (UF_TEILE as $teil => $label) {
        $t = $inf['teile'][$teil] ?? null;
        if (!$t) continue;
        $h .= '<div class="panel-title" style="margin-top:12px"><span>// ' . e($label) . '</span><span class="muted small">' . ($t['branch'] !== '' ? 'Zweig ' . e($t['branch']) : '') . '</span></div>'
            . '<div class="sv-k"><span>Installiert</span><b>' . sv_upd_short($t['installed']) . '</b></div>'
            . '<div class="sv-k"><span>Neuester auf dem Zweig</span><b>' . sv_upd_short($t['remote']) . ($t['ahead'] > 0 ? ' <span class="sv-warn small">' . (int)$t['ahead'] . ' neu</span>' : '') . '</b></div>';
        if ($t['error'] !== '') $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' ' . e($t['error']) . '</p>';
        if ($teil === 'mastodon') $h .= '<p class="sv-warn small">Beim Mastodon-Fork läuft der gesamte Code in Containern mit Zugriff auf die Mastodon-Datenbank und die Medien – die Root-Markierung ist hier nur eine Faustregel. Prüfe alle Änderungen.</p>';
        if ($t['root_paths']) $h .= '<p class="sv-warn small" role="alert">' . gn_ui('warnung') . ' Geändert wird Code, den der Server als root ausführt: ' . e(implode(', ', array_slice($t['root_paths'], 0, 8))) . (count($t['root_paths']) > 8 || $t['root_more'] > 0 ? ' …' : '') . '</p>';
        if (!$t['commits']) { $h .= '<p class="muted small">Aktuell – nichts freizugeben.</p>'; continue; }
        $h .= '<form method="POST" class="sv-upd-form">' . zs_tab_fields() . '<input type="hidden" name="action" value="sv_upd_req"><input type="hidden" name="teil" value="' . e($teil) . '">'
            . '<fieldset class="sv-upd-list"><legend class="small muted">Bis zu welchem Commit? (neueste zuerst)</legend>';
        foreach (array_slice($t['commits'], 0, 10) as $i => $c) {
            $id = 'sv-upd-' . $teil . '-' . $i;
            $h .= '<label class="sv-upd-c" for="' . $id . '"><input type="radio" id="' . $id . '" name="sha" value="' . e($c['sha']) . '"' . ($i === 0 ? ' checked' : '') . ($can ? '' : ' disabled') . '> '
                . '<code>' . e(substr($c['sha'], 0, 12)) . '</code> ' . ($c['merge'] ? '<span class="sv-su-tag">Merge</span> ' : '') . e($c['subject'])
                . ' <span class="muted small">' . e($c['author']) . ($c['date'] !== '' ? ' · ' . e(substr($c['date'], 0, 10)) : '') . ' · ' . ($c['signiert'] ? 'signiert' : 'nicht signiert') . ($c['bereinigt'] ? ' · Steuerzeichen entfernt' : '') . '</span></label>';
        }
        if (count($t['commits']) > 10 || $t['ahead'] > count($t['commits'])) $h .= '<p class="muted small">… weitere ältere Commits werden mit dem gewählten mitinstalliert.</p>';
        $h .= '</fieldset><button class="btn btn-sm"' . ($ok ? '' : ' disabled title="' . e(!$owner ? 'Nur die Besitzerin' : (!$on ? 'Erst einen Update-Passkey anlegen (Terminal)' : (!$inf['seite'] ? 'Freigabe-Seite fehlt (DNS, ghostnode update)' : ($panic || $inf['sperre'] ? 'Gesperrt (Not-Aus)' : 'Erst oben mit Passwort + 2FA bestätigen')))) . '"') . '>Update anfragen</button></form>';
    }
    if (!$inf['teile']) $h .= '<p class="muted small">Der Server meldet noch keinen Stand (wird alle 10 Minuten geprüft).</p>';
    if ($can && !$ok && $inf['teile']) $h .= '<p class="muted small">Anfragen gehen nur aus einer Anmeldung mit 2FA.</p>';
    $open = $owner ? uf_open() : [];
    if ($open) {
        $h .= '<div class="panel-title" style="margin-top:12px"><span>// Wartet auf deinen Update-Passkey</span></div><table class="sv-t"><tbody>';
        foreach ($open as $r) {
            $p = uf_arg((string)$r['arg']) ?? ['?', ''];
            $link = uf_link($r);
            $h .= '<tr><td>' . e(UF_TEILE[$p[0]] ?? $p[0]) . ' → ' . sv_upd_short($p[1]) . '<br><span class="muted small">' . ((int)$r['self_req'] === FG_SELF_CLAUDE ? 'über Claude angefragt · ' : '') . 'gültig bis ' . e(date('H:i', (int)$r['expires']))
                . ($r['agent_state'] === 'abgelehnt' || $r['agent_state'] === 'Fehler' ? ' · ' . e(mb_substr((string)$r['agent_note'], 0, 120)) : '') . '</span></td>'
                . '<td style="text-align:right">' . ($link !== '' ? '<a class="btn btn-sm btn-gold" href="' . e($link) . '" target="_blank" rel="noopener noreferrer">Zur Freigabe-Seite</a>' : '<span class="muted small">Server prüft den Commit …</span>') . '</td></tr>';
        }
        $h .= '</tbody></table>';
    }
    $rec = $owner ? array_values(array_filter(uf_recent(5), fn($r) => $r['status'] !== 'offen')) : [];
    if ($rec) {
        $h .= '<div class="panel-title" style="margin-top:12px"><span>// Letzte Update-Freigaben</span></div><table class="sv-t"><tbody>';
        foreach ($rec as $r) {
            $p = uf_arg((string)$r['arg']) ?? ['?', ''];
            $ag = (string)$r['agent_state'];
            $h .= '<tr><td>' . e(UF_TEILE[$p[0]] ?? $p[0]) . ' → ' . sv_upd_short($p[1]) . '<br><span class="muted small">' . e(date('d.m. H:i', (int)$r['created'])) . ($r['agent_note'] !== '' ? ' · ' . e(mb_substr((string)$r['agent_note'], 0, 120)) : '') . '</span></td>'
                . '<td style="text-align:right">' . e(FG_STATES[$r['status']] ?? (string)$r['status']) . ($ag !== '' ? '<br><span class="small ' . ($ag === 'abgelehnt' || $ag === 'Fehler' ? 'sv-bad' : 'sv-ok') . '">Server: ' . e($ag) . '</span>' : '') . '</td></tr>';
        }
        $h .= '</tbody></table>';
    }
    return $h . '</div>';
}
