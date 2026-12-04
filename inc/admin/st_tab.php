<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale 9.6 – „🩺 Status-Hinweise“ (Recht status.manage, erbt von system.manage): kurze öffentliche Hinweise auf status.php
 * (Titel + kurzer Text, optional zu einem Dienst), Zustand „Wir untersuchen“ / „Behoben – wird beobachtet“ / „Erledigt“, löschen.
 * Alles steht im Protokoll. Logik: inc/modules/status.php. Öffentlich erscheinen nur diese Texte – nie Rechner, Ports oder Fehlertexte.
 */
require_once __DIR__ . '/../modules/status.php';

const ST_ADMIN_TABS = ['status_notes' => ['🩺', 'Status-Hinweise', 'status.manage']];
const ST_ADMIN_ACTIONS = ['stn_add' => 'status.manage', 'stn_state' => 'status.manage', 'stn_delete' => 'status.manage'];

function admin_st_post(string $act, array $in): string {
    if (!can('status.manage')) throw new InvalidArgumentException('Dafür fehlt das Recht „status.manage“.');
    $me = current_user() ?? [];
    if ($act === 'stn_add') {
        $svc = (string)($in['svc'] ?? '');
        $id = st_note_add($svc, (string)($in['title'] ?? ''), (string)($in['body'] ?? ''), (string)($in['state'] ?? 'open'), (string)($me['username'] ?? ''));
        audit('Status-Hinweis angelegt', '#' . $id . ' ' . mb_substr(trim((string)($in['title'] ?? '')), 0, 80) . ($svc !== '' ? ' · ' . $svc : ''));
        return 'Hinweis veröffentlicht.';
    }
    $id = (int)($in['id'] ?? 0);
    if ($id <= 0) throw new InvalidArgumentException('Hinweis nicht gefunden.');
    if ($act === 'stn_state') {
        st_note_state($id, (string)($in['state'] ?? ''));
        audit('Status-Hinweis geändert', '#' . $id . ' → ' . (string)($in['state'] ?? ''));
        return 'Gespeichert.';
    }
    if ($act === 'stn_delete') {
        st_note_delete($id);
        audit('Status-Hinweis gelöscht', '#' . $id);
        return 'Hinweis gelöscht.';
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_st_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $notes = st_notes(0, true);
    $sum = st_summary();
    $f = fn(string $act) => '<form method="POST" action="admin.php?tab=status_notes" class="stn-f"><input type="hidden" name="tab" value="status_notes"><input type="hidden" name="action" value="' . $act . '">';
    echo '<div class="grid"><div class="panel sz-m"><div class="panel-title"><span>// Neuer Hinweis auf status.php</span></div>'
        . $f('stn_add') . '<label class="field" for="stn-title">Titel</label><input type="text" id="stn-title" name="title" maxlength="120" required>'
        . '<label class="field" for="stn-body">Kurzer Text (öffentlich – keine Rechner, Ports oder Fehlertexte)</label><textarea id="stn-body" name="body" rows="3" maxlength="2000"></textarea>'
        . '<label class="field" for="stn-svc">Betrifft</label><select id="stn-svc" name="svc"><option value="">Alle / allgemein</option>';
    foreach ($sum['services'] as $s) echo '<option value="' . $h($s['id']) . '">' . $h($s['name']) . '</option>';
    echo '</select><label class="field" for="stn-state">Zustand</label><select id="stn-state" name="state">';
    foreach (ST_NOTE_STATES as $k => $v) echo '<option value="' . $k . '">' . $h($v) . '</option>';
    echo '</select><p><button class="btn btn-primary">Veröffentlichen</button></p></form>'
        . '<p class="muted small">Die Seite: <a href="status.php" target="_blank" rel="noopener">status.php</a>. Offene Hinweise erscheinen oben, erledigte noch 14 Tage.</p></div>';
    echo '<div class="panel sz-l"><div class="panel-title"><span>// Hinweise (' . count($notes) . ')</span></div>';
    if (!$notes) echo '<p class="muted">Noch keine Hinweise.</p>';
    foreach ($notes as $n) {
        echo '<div class="stn-row"><b>' . $h($n['title']) . '</b> <small class="muted">' . $h(date('d.m.Y H:i', $n['created'])) . ' · ' . $h($n['author']) . ($n['svc'] !== '' ? ' · ' . $h($n['svc']) : '') . '</small>'
            . ($n['body'] !== '' ? '<p class="small">' . nl2br($h($n['body'])) . '</p>' : '')
            . '<div class="stn-acts">' . $f('stn_state') . '<input type="hidden" name="id" value="' . (int)$n['id'] . '"><select name="state" aria-label="Zustand von ' . $h($n['title']) . '">';
        foreach (ST_NOTE_STATES as $k => $v) echo '<option value="' . $k . '"' . ($k === $n['state'] ? ' selected' : '') . '>' . $h($v) . '</option>';
        echo '</select> <button class="btn">Speichern</button></form>'
            . $f('stn_delete') . '<input type="hidden" name="id" value="' . (int)$n['id'] . '"><button class="btn btn-danger" onclick="return confirm(\'Hinweis löschen?\')">Löschen</button></form></div></div>';
    }
    echo '<style>.stn-row{padding:10px 0;border-bottom:1px solid var(--border-color)}.stn-acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.stn-f{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0}'
        . '.stn-f input[type=text],.stn-f select,.stn-f textarea{min-height:32px;max-width:100%}.stn-f textarea{width:100%}.stn-f .btn{min-height:32px}@media (pointer:coarse){.stn-f .btn,.stn-f select{min-height:44px}}</style></div></div>';
}
