<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „⬆️ Update freigeben“ (Besitzerin, 2026-12-08) – eigene Umsetzung. Logik: inc/modules/updfreigabe.php,
 * Prüfung im Root-Agent (Block gn-update-agent), Einmal-Pin in gn_git_update (Block gn-sec94).
 *
 * Je Teil (Webseite, Mastodon-Fork): installierter Commit, neuester Commit auf dem Zweig und die neuen Commits (Betreffzeilen, escaped) – alles
 * vom Root-Agent gemeldet (nur lesen). „Update anfragen“ legt eine Anfrage an (nur Besitzerin, Passwort + 2FA); freigegeben wird sie NUR mit
 * ihrem Passkey („🔑 Mit Passkey freigeben“, assets/js/webauthn.js → webauthn.php?a=upd_*). Ohne eingetragenen Update-Passkey erklärt die Karte
 * den einmaligen Befehl im Terminal und die Knöpfe bleiben aus. Der Weg über ein signiertes Tag vom PC bleibt unverändert.
 */
require_once __DIR__ . '/../modules/updfreigabe.php';

const UF_ADMIN_ACTIONS = ['sv_upd_req' => 'system.manage'];

/** Formular „Update anfragen“ → Meldung */
function sv_upd_post(array $in): string {
    $me = current_user();
    try { $r = uf_request($me, (string)($in['teil'] ?? ''), (string)($in['sha'] ?? '')); }
    catch (InvalidArgumentException $e) { audit('Server: Update-Freigabe nicht angefragt', mb_substr($e->getMessage(), 0, 160), 'security'); throw $e; }
    if (!empty($r['existing'])) return 'Diese Anfrage wartet schon – bitte unten mit deinem Passkey freigeben (bis ' . date('H:i', (int)$r['expires']) . ').';
    audit('Server: Update-Freigabe angefragt', (string)$r['arg'], 'security');
    return '⬆️ Update angefragt – jetzt unten „🔑 Mit Passkey freigeben“ (gültig bis ' . date('H:i', (int)$r['expires']) . '). Ohne Passkey passiert nichts.';
}

function sv_upd_short(string $sha): string { return $sha === '' ? '–' : '<code title="' . e($sha) . '">' . e(substr($sha, 0, 12)) . '</code>'; }

function sv_upd_card(): string {
    $me = current_user() ?: [];
    try { fg_expire(); fg_sync(); $inf = uf_info(); } catch (Throwable $e) { return ''; }
    $owner = uf_is_owner($me ?: null); $panic = uf_panic(); $on = $inf['state'] === 'an';
    $h = '<div class="panel sz-m sv-upd" id="sv-upd"><div class="panel-title"><span>// ⬆️ Update freigeben</span><span class="' . ($on ? 'sv-ok' : ($inf['state'] === 'fehler' ? 'sv-bad' : 'sv-warn')) . '">'
        . ($on ? '● ' . count($inf['keys']) . ' Passkey' . (count($inf['keys']) === 1 ? '' : 's') : ($inf['state'] === 'fehler' ? '● Fehler' : '○ nicht eingerichtet')) . '</span></div>'
        . '<p class="muted small">Zwei Wege für Updates: wie bisher ein <b>signiertes Tag vom PC</b> (Schlüssel in <code>update-signers</code>) – oder hier einen bestimmten Commit anfragen und ihn mit dem <b>Passkey der Besitzerin</b> freigeben. Der Server prüft die Passkey-Bestätigung selbst und installiert nur Commits auf dem Zweig, die neuer sind als der installierte Stand.</p>';
    if ($inf['state'] === 'fehler') $h .= '<p class="sv-bad small" role="alert">⚠ ' . e($inf['error'] ?: 'Passkey-Liste auf dem Server ist nicht in Ordnung.') . '</p>';
    if (!$on) {
        $h .= '<p class="sv-warn small">Einmal einrichten (als root im Terminal): <code>ghostnode freigabe passkey add &lt;fingerabdruck&gt;</code> – der Server holt nur den öffentlichen Schlüssel eines Passkeys der Besitzerin, rechnet den Fingerabdruck selbst nach und fragt zur Bestätigung.</p>';
        if ($owner) {
            $rows = '';
            foreach (webauthn_list((int)$me['id']) as $c) {
                $fp = uf_fp((string)$c['public_key']);
                if ($fp === '' || !empty($c['flagged'])) continue;
                $rows .= '<tr><td><b>' . e((string)$c['name']) . '</b> <span class="muted small">' . e(webauthn_kind_label($c)) . '</span><br><code class="small" style="word-break:break-all">' . e(fg_fp_show($fp)) . '</code></td></tr>';
            }
            $h .= $rows !== '' ? '<p class="muted small">Deine Passkeys (Fingerabdruck für den Befehl):</p><table class="sv-t"><tbody>' . $rows . '</tbody></table>'
                : '<p class="muted small">Du hast noch keinen Passkey – zuerst unter „Mein Konto“ einen hinzufügen.</p>';
        }
    }
    if ($panic) $h .= '<p class="sv-bad small" role="alert">Not-Aus ist an – Update-Freigaben sind gesperrt.</p>';
    if (!$owner) $h .= '<p class="muted small">👁 Updates freigeben kann nur die Besitzerin (mit ihrem Passkey).</p>';
    $can = $owner && $on && !$panic;
    $ok = $can && sv_stepup_ok($me ?: null);
    foreach (UF_TEILE as $teil => $label) {
        $t = $inf['teile'][$teil] ?? null;
        if (!$t) continue;
        $h .= '<div class="panel-title" style="margin-top:12px"><span>// ' . e($label) . '</span><span class="muted small">' . ($t['branch'] !== '' ? 'Zweig ' . e($t['branch']) : '') . '</span></div>'
            . '<div class="sv-k"><span>Installiert</span><b>' . sv_upd_short($t['installed']) . '</b></div>'
            . '<div class="sv-k"><span>Neuester auf dem Zweig</span><b>' . sv_upd_short($t['remote']) . ($t['ahead'] > 0 ? ' <span class="sv-warn small">' . (int)$t['ahead'] . ' neu</span>' : '') . '</b></div>';
        if ($t['error'] !== '') $h .= '<p class="sv-warn small">⚠ ' . e($t['error']) . '</p>';
        if (!$t['commits']) { $h .= '<p class="muted small">Aktuell – nichts freizugeben.</p>'; continue; }
        $h .= '<form method="POST" class="sv-upd-form"><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_upd_req"><input type="hidden" name="teil" value="' . e($teil) . '">'
            . '<fieldset class="sv-upd-list"><legend class="small muted">Bis zu welchem Commit? (neueste zuerst)</legend>';
        foreach (array_slice($t['commits'], 0, 10) as $i => $c) {
            $id = 'sv-upd-' . $teil . '-' . $i;
            $h .= '<label class="sv-upd-c" for="' . $id . '"><input type="radio" id="' . $id . '" name="sha" value="' . e($c['sha']) . '"' . ($i === 0 ? ' checked' : '') . ($can ? '' : ' disabled') . '> '
                . '<code>' . e(substr($c['sha'], 0, 12)) . '</code> ' . e($c['subject']) . ($c['date'] !== '' ? ' <span class="muted small">' . e(substr($c['date'], 0, 10)) . '</span>' : '') . '</label>';
        }
        if (count($t['commits']) > 10 || $t['ahead'] > count($t['commits'])) $h .= '<p class="muted small">… weitere ältere Commits werden mit dem gewählten mitinstalliert.</p>';
        $h .= '</fieldset><button class="btn btn-sm"' . ($ok ? '' : ' disabled title="' . e(!$owner ? 'Nur die Besitzerin' : (!$on ? 'Erst einen Update-Passkey eintragen (Terminal)' : ($panic ? 'Not-Aus ist an' : 'Erst oben mit Passwort + 2FA bestätigen'))) . '"') . '>Update anfragen</button></form>';
    }
    if (!$inf['teile']) $h .= '<p class="muted small">Der Server meldet noch keinen Stand (wird alle 10 Minuten geprüft).</p>';
    if ($can && !$ok && $inf['teile']) $h .= '<p class="muted small">Anfragen braucht dein Passwort + 2FA (gilt 5 Minuten) – Formular „Bestätigen“ oben im Server-Bereich bzw. bei 👑 Superuser.</p>';
    $open = $owner ? uf_open() : [];
    if ($open) {
        $h .= '<div class="panel-title" style="margin-top:12px"><span>// Wartet auf deinen Passkey</span></div><table class="sv-t"><tbody>';
        foreach ($open as $r) {
            $p = uf_arg((string)$r['arg']);
            $h .= '<tr><td>' . e(UF_TEILE[$p[0]] ?? $p[0]) . ' → ' . sv_upd_short($p[1]) . '<br><span class="muted small">' . ((int)$r['self_req'] === FG_SELF_CLAUDE ? 'über Claude angefragt · ' : '') . 'gültig bis ' . e(date('H:i', (int)$r['expires'])) . '</span></td>'
                . '<td style="text-align:right"><button type="button" class="btn btn-sm btn-gold" data-wa-need hidden data-wa-update="' . e((string)$r['rid']) . '"' . ($can ? '' : ' disabled') . '>🔑 Mit Passkey freigeben</button>'
                . '<span class="muted small" data-wa-unsupported hidden>Dieser Browser kann keine Passkeys.</span></td></tr>';
        }
        $h .= '</tbody></table><p class="wa-status small" data-wa-status role="status" aria-live="polite" hidden></p>';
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
