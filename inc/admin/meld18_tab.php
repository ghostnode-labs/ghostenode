<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → „🔞 Meldungen“ (nur wirksamer 18+-Moderator mit 2FA-Anmeldung – für alle anderen steht nichts davon im HTML).
 * Logik: inc/modules/gwfmod.php. Keine eingebetteten Vorschaubilder, kein Herunterladen; Bilder öffnen sich nur auf Klick.
 */
require_once __DIR__ . '/../modules/gwfmod.php';

const GWF_ADMIN_TABS = ['meld18' => ['🔞', 'Meldungen', 'adult.moderate']];
require_once __DIR__ . '/../core/pageicons.php';
gn_img_register('tab:meld18', 'z5');
const GWF_ADMIN_ACTIONS = ['gwf_mod' => 'adult.moderate'];
const GWF_SRC_LABEL = ['strip' => 'GhostStrip', 'comm' => 'Community', 'social' => 'GhostSocials', 'box' => 'Medien-Galerie'];
const GWF_ER_SHOW = 60;   // so viele Karten aus Räumen und Alben auf einmal
const GWF_MINOR_HINT = 'Verdacht auf Minderjährige: nichts weitergeben – nicht herunterladen, nicht speichern, keine Bildschirmfotos, nicht weiterleiten und nicht vervielfältigen.';

function gwf_tab_visible(?array $me): bool { return gwf_mod_may($me); }

function admin_gwf_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user();
    try {
        $do = (string)($in['do'] ?? ''); $id = (int)($in['id'] ?? 0);
        $stand = is_string($in['stand'] ?? null) ? $in['stand'] : '';   // fehlt sie, wird nichts entschieden
        if (str_starts_with($do, 'er_')) { require_once __DIR__ . '/../modules/encreport.php'; return er_team_decide($me, $id, substr($do, 3), (string)($in['note'] ?? '')); }
        if ($do === 'block') return gwf_reporter_block($me, $id);
        if ($do === 'unblock') return gwf_reporter_unblock($me, (string)($in['key'] ?? ''));
        if ($do === 'unlock') return gwf_share_unlock($me, $id);
        if ($do === 'seal') return gwf_seal_now($me, $id);
        if ($do === 'destroy') return gwf_destroy_now($me, $id, (string)($in['confirm'] ?? ''), $stand);
        if ($do === 'confirm') return gwf_confirm($me, $id);
        if ($do === 'authority' || $do === 'authority_off') return gwf_authority($me, $id, $do === 'authority', (string)($in['case'] ?? ''), (int)($in['at'] ?? 0));
        return gwf_decide($me, $id, $do, (int)($in['seen'] ?? 0), $stand);
    } catch (GwfError $e) { throw new InvalidArgumentException($e->getMessage()); }
}

/** [Status, Kopfzeilen, Inhalt] für admin.php?tab=meld18&gwf_img=… */
function gwf_mod_image_response(?array $me, int $reportId, string $mediaId): array {
    $m = gwf_mod_media($me, $reportId, $mediaId);
    if (!$m) return [404, ['Cache-Control: no-store'], ''];
    return [200, ['Content-Type: ' . $m[0], 'Cache-Control: private, no-store', 'X-Content-Type-Options: nosniff', 'Content-Disposition: inline',
        "Content-Security-Policy: default-src 'none'; sandbox", 'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, noimageindex'], $m[1]];
}

function gwf_h_btn(string $do, int $id, string $label, string $cls = '', string $confirm = '', array $extra = []): string {
    $x = '';
    foreach ($extra as $k => $v) $x .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    return '<form method="POST"' . ($confirm !== '' ? ' onsubmit="return confirm(\'' . e($confirm) . '\')"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="tab" value="meld18"><input type="hidden" name="action" value="gwf_mod"><input type="hidden" name="do" value="' . e($do) . '"><input type="hidden" name="id" value="' . $id . '">' . $x
        . '<button class="btn btn-sm ' . $cls . '" style="min-height:44px">' . $label . '</button></form>';
}

/** sofort vernichten: das Wort muss eingetippt werden (der Server prüft es) */
function gwf_h_destroy(int $id, string $stand): string {
    return '<form method="POST" onsubmit="return confirm(\'' . e(GWF_DESTROY_TEXT) . '\')" style="display:flex;flex-wrap:wrap;gap:8px;flex-basis:100%">' . csrf_field()
        . '<input type="hidden" name="tab" value="meld18"><input type="hidden" name="action" value="gwf_mod"><input type="hidden" name="do" value="destroy"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="stand" value="' . e($stand) . '">'
        . '<p class="small" style="flex-basis:100%;margin:0">' . e(GWF_DESTROY_TEXT) . ' Zum Bestätigen „' . e(GWF_DESTROY_CONFIRM) . '“ eintippen.</p>'
        . '<input type="text" name="confirm" required autocomplete="off" aria-label="Zum Bestätigen ' . e(GWF_DESTROY_CONFIRM) . ' eintippen" style="min-height:44px;flex:1;min-width:160px">'
        . '<button class="btn btn-sm btn-danger" style="min-height:44px">Original jetzt vernichten</button></form>';
}
/** Nachweis ohne Bild und was mit dem Original geschieht (Fall „minderjährig“) */
function gwf_h_evidence(array $g, array $ev, ?array $a, callable $when): string {
    $h = '<p><b>' . e(GWF_MINOR_STEPS) . '</b></p><ul class="small" style="overflow-wrap:anywhere">'
        . '<li>Beitragsnummer: ' . e(GWF_SRC_LABEL[$g['src']] ?? $g['src']) . ' ' . e($g['ref']) . '</li><li>Konto: ' . e($a ? '@' . $a['username'] : 'nicht mehr vorhanden') . '</li>'
        . '<li>Beitrag vom ' . ((int)$ev['posted'] ? $when((int)$ev['posted']) : 'unbekannt') . ' · gemeldet ' . $when((int)$ev['reported']) . ' · Grund: ' . e(GWF_REPORT_REASONS['minor']) . '</li>';
    foreach ((array)json_decode((string)$ev['files'], true) as $f) $h .= '<li>Datei: ' . e((string)($f['type'] ?? '')) . ', ' . (int)($f['size'] ?? 0) . ' Byte, SHA-256 ' . e((string)($f['sha256'] ?? '')) . '</li>';
    $h .= '</ul>';
    if ((int)$ev['gone_at']) $h .= (int)$ev['missing'] ? '<p>Original nicht mehr vorhanden (festgestellt am ' . $when((int)$ev['gone_at']) . ') – nicht durch diese Frist gelöscht.</p>' : '<p>Original gelöscht am ' . $when((int)$ev['gone_at']) . '.</p>';
    elseif ((int)$ev['missing'] === 2) $h .= '<p>Original auf dem Server nicht auffindbar – nicht als gelöscht bestätigt. Bitte in GhostStrip selbst nachsehen.</p>';
    elseif ((int)$ev['authority_at']) $h .= '<p>Behörde verständigt am ' . $when((int)$ev['authority_at']) . ($ev['case_no'] !== '' ? ' · Aktenzeichen ' . e((string)$ev['case_no']) : '') . ' – Löschung angehalten.</p>';
    elseif ((int)$ev['released_at']) $h .= '<p>Löschung freigegeben am ' . $when((int)$ev['released_at']) . ' – der Server hat sie noch nicht bestätigt.</p>';
    elseif (!(int)$ev['due'] && (int)$ev['peer_released']) $h .= '<p>In GhostSocials freigegeben am ' . $when((int)$ev['peer_released']) . ' – keine automatische Löschung.</p>';
    else $h .= '<p>' . ((int)$ev['due'] ? 'Ohne weitere Entscheidung wird das Original am ' . $when((int)$ev['due']) . ' gelöscht.' : 'Keine automatische Löschung: Der Verdacht ist noch nicht bestätigt.') . '</p>';
    if (!$g['own'] && !(int)$ev['gone_at'] && !(int)$ev['authority_at'])
        $h .= '<form method="POST" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:8px">' . csrf_field() . '<input type="hidden" name="tab" value="meld18"><input type="hidden" name="action" value="gwf_mod"><input type="hidden" name="do" value="authority"><input type="hidden" name="id" value="' . $g['id'] . '">'
            . '<input type="text" name="case" maxlength="80" placeholder="Aktenzeichen" aria-label="Aktenzeichen" style="min-height:44px;flex:1;min-width:160px"><button class="btn btn-sm" style="min-height:44px">Behörde verständigt</button></form>';
    return $h;
}

/** [Status, Kopfzeilen, Inhalt] für admin.php?tab=meld18&er_img=… (geprüftes Bild zu einer Album-Meldung) */
function gwf_er_image_response(?array $me, int $id): array {
    require_once __DIR__ . '/../modules/encreport.php';
    $m = er_team_image($me, $id);
    if (!$m) return [404, ['Cache-Control: no-store'], ''];
    return [200, ['Content-Type: ' . $m[0], 'Cache-Control: private, no-store', 'X-Content-Type-Options: nosniff', 'Content-Disposition: inline',
        "Content-Security-Policy: default-src 'none'; sandbox", 'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, noimageindex'], $m[1]];
}

/** Karten der Meldungen aus verschlüsselten Räumen und Alben (dringend) und aus Einzelchats; $open = bewusst geöffnete Meldung. Nie mit der meldenden Person. */
function gwf_er_html(array $me, int $open): string {
    require_once __DIR__ . '/../modules/encreport.php';
    $h = '';
    $rows = er_team_open($me); $more = count($rows) - GWF_ER_SHOW;
    if ($more > 0 && !in_array($open, array_column(array_slice($rows, 0, GWF_ER_SHOW), 'id'))) usort($rows, fn($a, $b) => ((int)$b['id'] === $open) <=> ((int)$a['id'] === $open));   // die geöffnete bleibt sichtbar
    foreach (array_slice($rows, 0, GWF_ER_SHOW) as $r) {
        $id = (int)$r['id']; $album = $r['kind'] === 'album'; $dm = $r['kind'] === 'dm'; $urgent = (int)$r['urgent'] === 1;
        $h .= '<div class="panel sz-m" id="er-' . $id . '"><div class="panel-title"><span>// ' . gn_img('warn', 22) . ' ' . ($urgent ? 'Dringend · ' : '') . ($dm ? 'Einzelchat' : ($album ? 'Album' : 'Raum')) . ' · ' . e(date('d.m.Y H:i', (int)$r['created'])) . '</span></div>'
            . ($urgent ? '<p role="alert"><b>' . gn_ui('warnung') . ' ' . e(GWF_MINOR_HINT) . '</b></p>' : '')
            . '<p>' . ((int)$r['verified'] ? 'bestätigt' : '<b>' . gn_ui('warnung') . ' nicht bestätigt</b> <span class="muted small">– Angaben der meldenden Person, nicht nachgeprüft</span>') . '</p>'
            . ($dm ? '<p class="muted small">Die meldende Person hat die Nachrichten selbst geschickt; der Text kann gefälscht sein. Von Bildern und Sprachnachrichten liegt nur ein Platzhalter vor. Es folgt nichts von selbst.</p>' : '')
            . '<p style="overflow-wrap:anywhere">Begründung: ' . nl2br(e((string)$r['reason'])) . '</p>';
        if ($open === $id && ($full = er_team_view($me, $id))) {
            $a = er_team_account($me, $full);
            $h .= '<p style="overflow-wrap:anywhere">Gemeldetes Konto: <b data-no-i18n>' . e($a['name']) . '</b>' . ($a['user'] !== '' ? ' <span class="muted" data-no-i18n>@' . e($a['user']) . '</span>' : '');
            foreach ($a['links'] as $t => $url) $h .= ' <a class="btn btn-sm" style="min-height:44px" href="' . e($url) . '">' . e($t) . '</a>';
            $h .= '</p>';
            if ($album) $h .= (int)$r['size'] > 0 ? '<p><a class="btn btn-sm" style="min-height:44px" href="admin.php?tab=meld18&amp;er_img=' . $id . '" target="_blank" rel="noopener noreferrer" onclick="return confirm(\'' . e(GWF_MINOR_HINT) . '\')">Bild ansehen</a></p>'
                : '<p class="muted">Kein Bild gespeichert – nur der Verweis: Album #' . (int)$r['place'] . ', Bild #' . (int)$r['item'] . '.</p>';
            elseif ($dm) foreach (json_decode((string)$full['content'], true) ?: [] as $m) $h .= '<p class="muted small" style="margin:8px 0 0">' . (($m['from'] ?? '') === 'them' ? 'Gemeldetes Konto' : 'Meldende Person')
                . ' · ' . e(date('d.m.Y H:i', intdiv((int)($m['at'] ?? 0), 1000))) . (empty($m['group']) ? '' : ' · in Gruppe') . '</p><blockquote style="overflow-wrap:anywhere;margin:4px 0 8px">' . nl2br(e((string)($m['text'] ?? ''))) . '</blockquote>';
            else $h .= '<blockquote style="overflow-wrap:anywhere;margin:8px 0">' . nl2br(e((string)$full['content'])) . '</blockquote>';
        } else $h .= '<p><a class="btn btn-sm" style="min-height:44px" href="admin.php?tab=meld18&amp;er=' . $id . '#er-' . $id . '">Inhalt öffnen</a></p>';
        $h .= '<form method="POST" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:8px">' . csrf_field()
            . '<input type="hidden" name="tab" value="meld18"><input type="hidden" name="action" value="gwf_mod"><input type="hidden" name="do" value="er_done"><input type="hidden" name="id" value="' . $id . '">'
            . '<input type="text" name="note" maxlength="200" required placeholder="kurzer Vermerk" aria-label="Vermerk" style="min-height:44px;flex:1;min-width:160px">'
            . '<button class="btn btn-sm" style="min-height:44px">Erledigt</button></form>'
            . ($dm ? '' : gwf_h_btn('er_remove', $id, 'Beitrag entfernen', 'btn-danger', 'Beitrag endgültig entfernen?')) . '</div>';
    }
    if ($more > 0) $h .= '<div class="panel sz-m"><p>' . gn_ui('warnung') . ' ' . $more . ' weitere Meldungen – sie erscheinen, sobald die ersten entschieden sind.</p></div>';
    return $h;
}

function admin_gwf_view(?array $me): void { echo admin_gwf_html($me, (int)($_GET['er'] ?? 0), (int)($_GET['gw'] ?? 0)); }

/** '' ohne Recht */
function admin_gwf_html(?array $me, int $erOpen = 0, int $gwOpen = 0): string {
    if (!gwf_mod_may($me)) return '';
    $d = gwf_mod_data($me);
    $when = fn(int $t) => e(date('d.m.Y H:i', $t));
    $drUrl = '';
    try { require_once __DIR__ . '/../modules/darkroom.php'; $drUrl = dr_link_url($me); } catch (Throwable $e) { /* ohne Link */ }
    $h = '<div class="panel sz-xl"><div class="panel-title"><span>// 18+ Hinweis</span></div><p><b>' . e(GWF_MINOR_HINT) . '</b></p>'
        . '<p class="muted small">Gespeichert werden Quelle, Nummer, Grund und Notiz. Gemeldete Inhalte bleiben bis zur Entscheidung erhalten (höchstens 90 Tage), auch wenn die Person sie löscht; dafür bleibt bei GhostStrip die vorhandene Kopie liegen. Bei „möglicherweise minderjährig“ nie eine Kopie: nur ein Nachweis ohne Bild (Prüfsumme, Typ, Größe, Nummer, Konto, Zeiten). Es wird nichts gelöscht, solange der Verdacht nicht bestätigt ist; nach „Verdacht bestätigen“ wird das Original nach ' . GWF_MINOR_DAYS . ' Tagen gelöscht (eigene Dateien der Galerie nie von selbst). Meldungen aus verschlüsselten Räumen und Alben sowie aus Einzelchats enthalten den gemeldeten Inhalt (höchstens 90 Tage). Wer gemeldet hat, wird nicht angezeigt.</p>';
    if ($d['other']['community']) $h .= '<p>Community-Moderation: ' . (int)$d['other']['community'] . ' Beiträge mit dringender 18+-Meldung – <a href="admin.php?tab=nx_comm">öffnen</a></p>';
    if ($d['other']['vorlagen']) $h .= '<p>18+-Vorlagen (Moderation in der App): ' . (int)$d['other']['vorlagen'] . ' mit Hinweis auf Minderjährige</p>';
    $h .= '</div>';
    // dringend aus GhostSocials: auch hier zeigen – die Karte unter „Dienste“ erreicht nicht jede 18+-Moderation, der Hinweis führt aber in die Zentrale
    $er = gwf_er_html($me, $erOpen);
    $h .= $er;
    require_once __DIR__ . '/sozapi_card.php';
    if (array_filter(sozapi_adult_reports_list($me), fn($r) => !empty($r['urgent']) && empty($r['done']))) $h .= sv_sozapi_adult_card($me);
    if (!$d['open'] && $er === '') $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Offene Meldungen</span></div><p class="muted">Keine offenen Meldungen.</p></div>';
    foreach ($d['open'] as $g) {
        $p = $g['post']; $minor = in_array('minor', array_column($g['reports'], 'reason'), true);
        $a = $g['author_uid'] > 0 ? user_load($g['author_uid']) : null;
        $h .= '<div class="panel sz-m"><div class="panel-title"><span>// ' . (!empty($g['overdue']) ? 'Überfällig · ' : '') . ($g['urgent'] ? 'Dringend · ' : '') . e(GWF_SRC_LABEL[$g['src']] ?? $g['src']) . ' · ' . $when($g['created']) . '</span></div>';
        if ($minor) $h .= '<p role="alert"><b>' . gn_ui('warnung') . ' ' . e(GWF_MINOR_HINT) . '</b></p>';
        $ev = $g['evidence'];
        if ($g['minor']) {   // auch ohne Nachweis (gesperrte Person): Inhalt erst auf Öffnen
            if ($ev) $h .= gwf_h_evidence($g, $ev, $a, $when);
            if (in_array($gwOpen, array_column($g['reports'], 'id'), true) && ($op = gwf_mod_open($me, $gwOpen))) $p = $op;
            elseif (!$g['own']) $h .= '<p><a class="btn btn-sm" style="min-height:44px" href="admin.php?tab=meld18&amp;gw=' . $g['id'] . '" onclick="return confirm(\'' . e(GWF_MINOR_HINT) . '\')">Inhalt öffnen</a></p>';
        }
        if ($minor && $g['src'] === 'box') $h .= '<p>Original liegt noch in der Storage Box – dort selbst löschen oder Behörde verständigen. Es wird nicht automatisch gelöscht. Nicht umbenennen oder verschieben: Die Datei gilt dann als neu und erscheint wieder.</p>';
        $h .= '<p class="muted small">' . ($g['src'] === 'box' ? 'Eigene Datei der Galerie' : 'Konto: ' . e($a ? '@' . $a['username'] : 'nicht mehr vorhanden'))
            . ($p['exists'] ? ($g['src'] === 'comm' && $p['status'] !== '' ? ' · Stand in der Community: ' . e($p['status'] === 'visible' ? 'sichtbar' : ($p['status'] === 'hidden' ? 'ausgeblendet' : $p['status'])) : '')
                : ' · Beitrag an der Quelle gelöscht' . ($p['text'] !== '' || $p['media'] ? ' – der Inhalt bleibt nur bis zur Entscheidung und nur hier sichtbar' : ''))
            . ($p['edited'] > $g['created'] ? ' · <b>nach der Meldung bearbeitet</b>' : '') . '</p>';
        if ($p['text'] !== '') $h .= '<p style="overflow-wrap:anywhere">' . nl2br(e(mb_substr($p['text'], 0, 500))) . '</p>';
        foreach ($p['media'] as $i => $m) $h .= '<a class="btn btn-sm" style="min-height:44px" href="admin.php?tab=meld18&amp;r=' . $g['id'] . '&amp;gwf_img=' . e($m) . '" target="_blank" rel="noopener noreferrer"' . ($minor ? ' onclick="return confirm(\'' . e(GWF_MINOR_HINT) . '\')"' : '') . '>Bild ' . ($i + 1) . ' ansehen</a> ';
        $weg = $g['src'] === 'comm' && $ev && gwf_comm_retained((int)$g['ref']);
        if ($ev && (int)$ev['self_deleted']) $h .= '<p>Beitrag von der Person selbst gelöscht – für alle weg.</p>';
        if ($weg) $h .= '<p>Der Beitrag ist gelöscht. Das Original wird nur noch aufbewahrt und kann von niemandem angesehen werden.</p>';
        if ($g['src'] !== 'box' && $minor && gwf_confirmable($ev)) {
            $rid = array_values(array_filter($g['reports'], fn($x) => $x['reason'] === 'minor'))[0]['id'];
            $h .= '<p class="small">Noch nicht bestätigt: Ohne Bestätigung wird nichts gelöscht. „Verdacht bestätigen“ startet die Frist von ' . GWF_MINOR_DAYS . ' Tagen.</p>' . gwf_h_btn('confirm', $rid, 'Verdacht bestätigen', 'btn-gold', 'Beitrag ausblenden und die Frist zur Löschung beginnen?');
        }
        $h .= '<ul>';
        foreach ($g['reports'] as $r) {
            $h .= '<li style="overflow-wrap:anywhere">' . e(GWF_REPORT_REASONS[$r['reason']] ?? $r['reason']) . ' · ' . $when($r['created']) . ($r['by_blocked'] ? ' · <b>von gesperrter Person gemeldet</b>' . ($r['more'] ? ' · weitere nicht gespeichert' : '') : '') . ($r['note'] !== '' ? ' · „' . e($r['note']) . '“' : '')
                . ($r['dismissed'] ? ' <span class="muted small">(frühere Meldungen dieser Person ohne Befund: ' . $r['dismissed'] . ')</span>' : '')
                . ($r['can_block'] ? gwf_h_btn('block', $r['id'], 'Melden dieser Person bremsen', '', 'Ihre Meldungen blenden dann nichts mehr sofort aus. Weiter?') : '') . '</li>';
        }
        if ($g['own']) { $h .= '</ul><p class="muted">' . e(GWF_OWN_TEXT) . '</p></div>'; continue; }
        // Ausblenden ist keine Entscheidung gegen die Frist
        $runs = $ev && (int)$ev['due'] && !(int)$ev['gone_at'] && !(int)$ev['authority_at'];
        if ($runs) $h .= '</ul><p class="small">„Dauerhaft ausblenden“ hält die Löschung nicht an: Das Original wird trotzdem am ' . $when((int)$ev['due']) . ' gelöscht.</p><ul>';
        $h .= '</ul><div class="tools" style="display:flex;flex-wrap:wrap;gap:8px">'
            . (!$g['may_show'] ? '<p class="muted small">Ansehen und wieder zeigen kann das nur, wer Zugriff auf diese Quelle hat – ausblenden kannst du es.</p>' : gwf_h_btn('show', $g['id'], $p['exists'] ? 'Wieder zeigen' : 'Kein Verstoß', '', '', ['seen' => $g['last'], 'stand' => $g['stand']])) . gwf_h_btn('hide', $g['id'], $runs ? 'Dauerhaft ausblenden (Löschung läuft weiter)' : 'Dauerhaft ausblenden', 'btn-gold', $runs ? 'Ausblenden hält die Löschung nicht an – das Original wird nach Ablauf der Frist trotzdem gelöscht. Weiter?' : '', ['stand' => $g['stand']])
            . ($g['author_uid'] > 0 ? gwf_h_btn('revoke', $g['id'], 'Freigabe entziehen', 'btn-danger', 'Freigabe dieser Quelle entziehen und Beitrag ausblenden?', ['stand' => $g['stand']]) : '')
            . ($g['src'] === 'comm' && $p['exists'] && !$weg ? gwf_h_btn('delete', $g['id'], 'In der Community löschen', 'btn-danger', $g['minor'] || $minor ? 'Beitrag für alle löschen? Das Original bleibt aufbewahrt, der Fall bleibt offen.' : 'Beitrag endgültig löschen?', ['stand' => $g['stand']]) : '')
            . ($g['src'] === 'comm' && ($ev || $minor) && !($ev && ((int)$ev['authority_at'] || (int)$ev['gone_at'])) && gwf_comm_suspect((int)$g['ref']) ? gwf_h_destroy($g['id'], $g['stand']) : '')
            . ($g['src'] === 'social' && ($p['link'] ?? '') !== '' ? '<a class="btn btn-sm" style="min-height:44px" href="' . e($p['link']) . '" target="_blank" rel="noopener noreferrer">In GhostSocials ansehen ↗</a>' : '')
            . ($g['src'] === 'strip' && $drUrl !== '' && $p['user'] !== '' ? '<a class="btn btn-sm" style="min-height:44px" href="' . e($drUrl . rawurlencode($p['user'])) . '" target="_blank" rel="noopener noreferrer">In der GhostStrip-Verwaltung löschen ↗</a>' : '')
            . '</div></div>';
    }
    if ($d['authority']) {
        $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Behörde verständigt</span></div><p class="muted small">„Nur root“ steht nur dort, wo das Original wirklich versiegelt ist.</p>';
        foreach ($d['authority'] as $x) {
            $at = $x['sealed_at'] ? $when($x['sealed_at']) : '';
            $state = $x['gone'] ? 'Original nicht mehr vorhanden' : 'Löschung angehalten · ' . ($x['src'] === 'social' ? 'Original bleibt in GhostSocials zurückgehalten (nicht versiegelt)'
                : ['ja' => 'Original versiegelt, nur noch der Server-Betreiber (root) kann es lesen', 'alt' => 'versiegelt, zuletzt bestätigt am ' . $at . ', seitdem nicht bestätigt',
                    'fehlt' => 'Ablage fehlt' . ($at !== '' ? ' (zuletzt bestätigt am ' . $at . ')' : ''), 'nein' => 'noch nicht versiegelt'][$x['sealed']]);
            $h .= '<div>' . e(GWF_SRC_LABEL[$x['src']] ?? $x['src']) . ' · ' . $when($x['at']) . ($x['case'] !== '' ? ' · Aktenzeichen ' . e($x['case']) : '') . ($x['self_deleted'] ? ' · von der Person selbst gelöscht' : '') . ' · ' . $state
                . ($x['sealed'] !== 'ja' && $x['src'] === 'comm' && !$x['own'] && !$x['gone'] ? gwf_h_btn('seal', $x['id'], 'Jetzt versiegeln') : '')
                . ($x['own'] ? '' : gwf_h_btn('authority_off', $x['id'], 'Löschung wieder freigeben', '', 'Das Original wird dann gelöscht. Weiter?', ['at' => $x['at']])) . '</div>';
        }
        $h .= '</div>';
    }
    if ($d['pending']) $h .= '<div class="panel sz-s"><div class="panel-title"><span>// Ausstehend</span></div><p>' . gn_ui('warnung') . ' Freigabe in GhostSocials noch nicht angekommen: ' . (int)$d['pending'] . '. Sie wird nachgeholt.</p></div>';
    if ($d['hidden']) {
        $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Dauerhaft ausgeblendet</span></div>';
        foreach ($d['hidden'] as $x) $h .= '<div>' . e(GWF_SRC_LABEL[$x['src']] ?? $x['src']) . ' · ' . $when($x['resolved']) . ($x['result'] === 'entzogen' ? ' · Freigabe entzogen' : '') . ($x['own'] ? '' : gwf_h_btn('show', $x['id'], 'Wieder zeigen', '', '', ['stand' => $x['stand']])) . '</div>';
        $h .= '</div>';
    }
    if ($d['blocked']) {
        $h .= '<div class="panel sz-s"><div class="panel-title"><span>// Gebremstes Melden</span></div>';
        foreach ($d['blocked'] as $b) $h .= '<div>seit ' . $when((int)$b['at']) . gwf_h_btn('unblock', 0, 'Aufheben', '', '', ['key' => $b['key']]) . '</div>';
        $h .= '</div>';
    }
    if ($d['locked']) {
        $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Freigeben gesperrt</span></div><p class="muted small">Nach zwei wegen „minderjährig“ oder „ohne Einverständnis“ entzogenen Freigaben kann die Person nicht selbst neu freigeben.</p>';
        foreach ($d['locked'] as $l) {
            $a = user_load($l['user_id']);
            $h .= '<div>' . e($a ? '@' . $a['username'] : 'Konto nicht mehr vorhanden') . ' · seit ' . $when($l['at']) . ($l['user_id'] === (int)$me['id'] && !roles_is_owner($me) ? '' : gwf_h_btn('unlock', $l['user_id'], 'Freigeben wieder erlauben', '', 'Die Person kann danach selbst neu freigeben. Weiter?')) . '</div>';
        }
        $h .= '</div>';
    }
    return $h;
}
