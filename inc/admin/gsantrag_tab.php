<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „🎮 Anträge“ (Gameserver und mehr Speicher, inc/modules/gsantrag.php):
 *  • Übersicht: offene/genehmigte/abgelehnte Anträge, belegte Plätze und Höchstzahl (Entscheidungsrecht), Upload-Kontingent für „Mehr Speicher“ (system.manage).
 *  • Offene Anträge (inkl. Warteliste): genehmigen (Gameserver nur mit freiem Platz), ablehnen (Grund Pflicht, sieht die Person), auf die Warteliste.
 *  • Genehmigte: Genehmigung zurückziehen (Grund Pflicht – Server werden gesperrt, nie gelöscht), Bestand „supporter“ je Konto auf die Stufe „genehmigt“ setzen.
 *  • Abgelehnte/zurückgezogene: Verlauf.
 * Entscheiden darf nur die Besitzerin oder wer das Recht „gameserver.approve“ hat (prüft das Modul bei JEDER Aktion, nicht nur diese Maske); Standard nur die
 * Admin-Systemrolle. Alles im Audit-Log. Die Grenzen der Stufe „genehmigt“ stellt der RootAdmin unter Admin → Server → Panel-Grenzen ein.
 */
require_once __DIR__ . '/../modules/gsantrag.php';
require_once __DIR__ . '/../modules/pellimits.php';
require_once __DIR__ . '/../modules/docs.php';

const GSA_ADMIN_TABS = ['antraege' => ['🎮', 'Anträge', ['gameserver.approve']]];
const GSA_ADMIN_ACTIONS = ['gsa_approve' => 'gameserver.approve', 'gsa_reject' => 'gameserver.approve', 'gsa_revoke' => 'gameserver.approve', 'gsa_wait' => 'gameserver.approve',
    'gsa_tier' => 'gameserver.approve', 'gsa_settings' => 'gameserver.approve', 'gsa_upload' => 'system.manage'];

function admin_gsa_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    $need = GSA_ADMIN_ACTIONS[$act] ?? null;   // Recht hier noch einmal prüfen (nicht nur in admin.php) – die Besitzerin gilt im Modul
    if ($need === null) throw new InvalidArgumentException('Unbekannte Aktion.');
    $id = (int)($in['id'] ?? 0);
    switch ($act) {
        case 'gsa_approve': return gsa_approve($me, $id, (string)($in['note'] ?? ''));
        case 'gsa_reject':  return gsa_reject($me, $id, (string)($in['note'] ?? ''));
        case 'gsa_revoke':  return gsa_revoke($me, $id, (string)($in['note'] ?? ''));
        case 'gsa_wait':    return gsa_waitlist($me, $id);
        case 'gsa_tier':    return gsa_set_tier($me, $id, (string)($in['tier'] ?? ''));
        case 'gsa_settings': return gsa_settings_save($me, ['max' => $in['max'] ?? '']);
        case 'gsa_upload':  return gsa_upload_save($me, (string)($in['upload_mb'] ?? ''));
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_gsa_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $me = current_user() ?? [];
    $decide = gsa_can_decide($me); $sys = can('system.manage');
    $f = fn(string $act, int $id = 0) => '<form method="POST" action="admin.php?tab=antraege" class="gsa-f"><input type="hidden" name="tab" value="antraege"><input type="hidden" name="action" value="' . $act . '">'
        . ($id ? '<input type="hidden" name="id" value="' . $id . '">' : '');
    $d = fn(int $t) => $t > 0 ? date('d.m.Y H:i', $t) : '–';
    $who = fn(array $r) => ($r['username'] ?? '') !== '' ? '@' . $h($r['username']) . ' <small class="muted">#' . (int)$r['user_id'] . '</small>' : '<span class="muted">gelöschtes Konto #' . (int)$r['user_id'] . '</span>';
    echo '<style>.gsa-f{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:4px 0}.gsa-f input[type=text],.gsa-f input[type=number]{min-height:32px;min-width:160px;flex:1}.gsa-f .btn{min-height:32px}'
        . '.gsa-row{padding:12px 0;border-bottom:1px solid var(--border-color)}.gsa-row:last-child{border-bottom:0}.gsa-why{white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0;padding:8px 10px;border-left:3px solid var(--border-color)}'
        . '.gsa-acts{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-start}.gsa-kv{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;margin:0;font-size:.9rem}.gsa-kv dt{color:var(--text-muted)}.gsa-kv dd{margin:0}'
        . '.gsa-chip{display:inline-block;padding:2px 8px;border:1px solid var(--border-color);font-size:.75rem}@media (pointer:coarse){.gsa-f .btn,.gsa-f input{min-height:44px}}</style>';
    $cnt = gsa_counts(); $used = gsa_used(); $max = gsa_max();
    echo '<div class="grid">';
    // Übersicht
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('ghostservers', 22) . ' Anträge</span></div><dl class="gsa-kv">'
        . '<dt>Offen</dt><dd>' . (int)$cnt['offen'] . ' · Warteliste ' . (int)$cnt['warteliste'] . '</dd>'
        . '<dt>Genehmigt</dt><dd>' . (int)$cnt['genehmigt'] . '</dd><dt>Abgelehnt/zurückgezogen</dt><dd>' . (int)$cnt['abgelehnt'] . '</dd>'
        . '<dt>Gameserver-Plätze</dt><dd><b>' . $used . ' von ' . $max . '</b> belegt (' . gsa_free() . ' frei)</dd></dl>';
    if ($decide) echo $f('gsa_settings') . '<label for="gsaMax">Höchstzahl genehmigter Gameserver</label><input type="number" id="gsaMax" name="max" min="0" max="' . GSA_MAX_LIMIT . '" step="1" value="' . $max . '" style="max-width:8em"><button class="btn btn-sm">Speichern</button></form>';
    echo '<p class="muted small">Voll → neue Gameserver-Anträge kommen auf die Warteliste, Genehmigen ist dann gesperrt. Die Grenzen der Stufe „' . $h(PLIM_TIERS['genehmigt']) . '“ (Standard 1 Server, 2 Kerne, 4 GB RAM, 20 GB Platte) stellt der RootAdmin unter Admin → Server → Panel-Grenzen ein; '
        . 'der Abgleich im Panel läuft jede Minute. Panel-Konten ohne genehmigten Antrag können sich anmelden und eingeladene Server bedienen, aber keine eigenen anlegen.</p>';
    if ($sys) echo $f('gsa_upload') . '<label for="gsaUp">Upload-Kontingent bei „Mehr Speicher“ (MB)</label><input type="number" id="gsaUp" name="upload_mb" min="1" max="' . GSA_UPLOAD_MAX_MB . '" step="1" value="' . gsa_upload_mb() . '" style="max-width:9em"><button class="btn btn-sm">Speichern</button></form>'
        . '<p class="muted small">CryptPad-Speicher bei „Mehr Speicher“: ' . $h(docs_fmt_mb(docs_supporter_mb())) . ' (Admin → Server → Dokumente).</p>';
    if (!gsa_role_ok()) echo '<p class="sv-bad small" role="alert">' . gn_ui('warnung') . ' Die Rolle „Gameserver (genehmigt)“ hat mehr als das Recht panel.access – Genehmigungen vergeben sie so nicht, bis das korrigiert ist (Admin → Rollen).</p>';
    echo '</div>';
    // Offene
    $open = gsa_list('offen');
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Offene Anträge (' . count($open) . ')</span></div>';
    if (!$open) echo '<p class="muted">Keine offenen Anträge.</p>';
    foreach ($open as $r) {
        $id = (int)$r['id']; $k = GSA_KINDS[(string)$r['kind']] ?? ['', $r['kind']];
        $blocked = ($r['kind'] === 'gameserver' && gsa_free() <= 0);
        echo '<div class="gsa-row"><div><b>' . $h($k[0] . ' ' . $k[1]) . '</b> · ' . $who($r) . ' · ' . $h($d((int)$r['created'])) . ' <span class="gsa-chip">' . ($r['status'] === 'warteliste' ? 'Warteliste' : 'offen') . '</span>'
            . ((int)($r['active'] ?? 1) ? '' : ' <span class="gsa-chip">Konto inaktiv</span>') . '</div>'
            . ((string)$r['game'] !== '' ? '<div>Spiel: <b data-no-i18n>' . $h($r['game']) . '</b></div>' : '')
            . '<div class="gsa-why" data-no-i18n>' . $h($r['reason']) . '</div><div class="gsa-acts">';
        if ($blocked) echo '<p class="muted small" style="max-width:26em">Alle ' . $max . ' Plätze belegt – Genehmigen erst nach einem freien Platz oder höherer Höchstzahl.</p>';
        else echo $f('gsa_approve', $id) . '<input type="text" name="note" maxlength="' . GSA_NOTE_MAX . '" placeholder="Hinweis an die Person (optional)" aria-label="Hinweis an die Person (optional)"><button class="btn btn-gold">✓ Genehmigen</button></form>';
        echo $f('gsa_reject', $id) . '<input type="text" name="note" required minlength="3" maxlength="' . GSA_NOTE_MAX . '" placeholder="Grund (sieht die Person)" aria-label="Grund der Ablehnung"><button class="btn btn-danger">✕ Ablehnen</button></form>';
        if ($r['status'] === 'offen' && $r['kind'] === 'gameserver') echo $f('gsa_wait', $id) . '<button class="btn">Auf die Warteliste</button></form>';
        echo '</div></div>';
    }
    echo '</div>';
    // Genehmigte
    $ok = gsa_list('genehmigt');
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Genehmigt (' . count($ok) . ')</span></div>';
    if (!$ok) echo '<p class="muted">Noch nichts genehmigt.</p>';
    foreach ($ok as $r) {
        $id = (int)$r['id']; $k = GSA_KINDS[(string)$r['kind']] ?? ['', $r['kind']];
        $gs = $r['kind'] === 'gameserver'; $tl = ['genehmigt' => PLIM_TIERS['genehmigt'], 'supporter' => PLIM_TIERS['supporter'], 'redakteure' => PLIM_TIERS['redakteure']];
        echo '<div class="gsa-row"><div><b>' . $h($k[0] . ' ' . $k[1]) . '</b> · ' . $who($r) . ' · seit ' . $h($d((int)$r['decided_at'])) . ' <span class="gsa-chip">' . ($r['origin'] === 'bestand' ? 'Bestand (übernommen)' : 'Antrag') . '</span>'
            . ($gs ? ' <span class="gsa-chip">Stufe: ' . $h($tl[(string)$r['tier']] ?? PLIM_TIERS['genehmigt']) . '</span>' . (gsa_takes_slot($r) ? ' <span class="gsa-chip">belegt einen Platz</span>' : '') : '') . '</div>'
            . ((string)$r['game'] !== '' ? '<div>Spiel: <b data-no-i18n>' . $h($r['game']) . '</b></div>' : '')
            . ((string)$r['note'] !== '' ? '<div class="gsa-why" data-no-i18n>' . $h($r['note']) . '</div>' : '') . '<div class="gsa-acts">';
        echo $f('gsa_revoke', $id) . '<input type="text" name="note" required minlength="3" maxlength="' . GSA_NOTE_MAX . '" placeholder="Grund (sieht die Person)" aria-label="Grund für das Zurückziehen"><button class="btn btn-danger">Genehmigung zurückziehen</button></form>';
        if ($gs && $decide) {
            echo $f('gsa_tier', $id) . '<select name="tier" aria-label="Stufe für Genehmigung ' . $id . '" style="min-height:32px">';
            foreach (GSA_TIERS as $tk => $tt) echo '<option value="' . $h($tk) . '"' . ((string)$r['tier'] === $tk ? ' selected' : '') . '>' . $h($tt) . '</option>';
            echo '</select><button class="btn" title="Vorhandene Server werden nie gelöscht; Bestand → „genehmigt“ braucht einen freien Platz">Stufe setzen</button></form>';
        }
        echo '</div></div>';
    }
    if ($ok) echo '<p class="muted small">Zurückziehen: Bei Gameservern wird die Rolle entzogen, der Abgleich sperrt die eigenen Server der Person im Panel – auch wenn sie das Panel über eine andere Rolle weiter nutzen darf (nie löschen – Löschen nur von Hand im Panel).</p>';
    echo '</div>';
    // Verlauf
    $no = gsa_list('abgelehnt', '', 100);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Abgelehnt / zurückgezogen (' . count($no) . ')</span></div>';
    if (!$no) echo '<p class="muted">Nichts.</p>';
    $lab = ['abgelehnt' => 'abgelehnt', 'zurueckgezogen' => 'zurückgezogen', 'storniert' => 'von der Person zurückgezogen'];
    foreach ($no as $r) {
        $k = GSA_KINDS[(string)$r['kind']] ?? ['', $r['kind']];
        echo '<div class="gsa-row"><div><b>' . $h($k[0] . ' ' . $k[1]) . '</b> · ' . $who($r) . ' · ' . $h($d((int)$r['updated'])) . ' <span class="gsa-chip">' . $h($lab[(string)$r['status']] ?? $r['status']) . '</span></div>'
            . ((string)$r['note'] !== '' ? '<div class="gsa-why" data-no-i18n>' . $h($r['note']) . '</div>' : '') . '</div>';
    }
    echo '</div></div>';
}
