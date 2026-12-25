<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → Benutzer: offene und zu prüfende Löschungen in den angeschlossenen Diensten (inc/modules/konto_dienste.php).
 * Nur sichtbar, wenn es welche gibt. GhostStrip und GhostVPN sehen nur Besitzerin und RootAdmins.
 */
require_once __DIR__ . '/../modules/konto_dienste.php';

function admin_kdl_post(string $act, array $in): string {
    if ($act === 'kdl_vormerken') { $l = array_filter((array)($in['kdl_uids'] ?? []), fn($x) => is_string($x) && ctype_digit($x)); return kdl_admin((array)current_user(), $act, (int)($in['kdl_anzahl'] ?? 0), implode(',', $l)); }
    return kdl_admin((array)current_user(), $act, (int)($in['kdl_id'] ?? 0), is_string($in['kdl_wert'] ?? null) ? $in['kdl_wert'] : '');
}

/** frühere Löschungen + gesperrte Namen – nur Besitzerin/RootAdmin, nur wenn es welche gibt */
function admin_kdl_extra(?array $me): string {
    if (!kdl_intern_ok($me)) return '';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES); $out = '';
    $kopf = fn(string $act) => '<form method="POST" action="admin.php?tab=users" class="inline"><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="' . $act . '">';
    try {
        require_once __DIR__ . '/../modules/namenssperre.php';
        $an = kdl_an(); $br = (int)kdl_frisch('kdl_bremse'); $sv = kdl_server(); $brg = kdl_frisch('kdl_bremse_grund'); $noch = kdl_sozial_zahl(); $nurs = kdl_sozial_gesperrt(); $probe = $sv['an'] && $sv['nur'];
        $out .= '<div class="panel" id="kdl-schalter"><div class="panel-title"><span>// Dienste mitlöschen</span><span class="bdg' . ($an && $sv['an'] ? ' ok' : '') . '">' . ($an ? ($probe ? 'Probelauf' : ($sv['an'] ? 'an' : 'wartet auf Freigabe')) : 'aus') . '</span></div>'
            . '<p class="muted small">Es zählt der Stand in dem Moment, in dem ein Konto gelöscht wird. Aus: GhostCloud, GhostMail, GhostChat und die übrigen Dienste stehen unten zur Entscheidung und laufen nie von selbst, auch nicht nach dem Einschalten. An: Der Server löscht sie nach der Bedenkzeit mit, höchstens für 10 Konten in 24 Stunden. In der Bedenkzeit lässt sich die Löschung in den Diensten zurücknehmen; das Konto auf der Webseite bleibt gelöscht.</p>'
            . '<p class="small"><b>Freigabe auf dem Server: ' . ($probe ? 'Probelauf für Konto ' . $h('#' . implode(', #', $sv['nur'])) . ' bis ' . $h(date('d.m. H:i', $sv['bis'])) : ($sv['an'] ? 'erteilt' : 'fehlt')) . '.</b> ' . ($probe ? 'Nur diese Konten werden gelöscht, alle anderen Aufträge bleiben liegen. Danach endet die Freigabe von selbst. ' : '') . ($sv['an'] ? 'Zurücknehmen: <code data-no-i18n>ghostnode konto-dienste aus</code>'
                : ($sv['grund'] === 'rueckspielung' ? ($sv['ts'] ? 'Am ' . $h(date('d.m. H:i', $sv['ts'])) : 'Inzwischen') . ' wurde eine andere Datenbank eingespielt, seitdem gilt keine Freigabe mehr. Prüfe erst die offenen Aufträge. ' : ($sv['grund'] === 'pause' ? 'Sie wurde automatisch weggenommen, weil der Server länger als 3 Stunden nicht nachgesehen hat (Ausfall oder altes Abbild). Prüfe erst die offenen Aufträge. ' : ($sv['grund'] === 'probelauf' ? 'Der Probelauf ist nach 24 Stunden beendet. ' : ($sv['grund'] === 'ungueltig' ? 'Die Freigabe-Datei ist ungültig (Besitzer, Rechte oder anderer Server). ' : ''))))
                . 'Ohne sie löscht der Server nichts, auch wenn hier „an“ steht. Erteilen, nur auf der Konsole: <code data-no-i18n>ghostnode konto-dienste an</code>') . '</p>'
            . ($br > kdl_now() - 86400 ? '<p class="small"><b>' . gn_ui('warnung') . ' Angehalten, zuletzt ' . $h(date('d.m. H:i', $br)) . ':</b> ' . $h(KDL_BREMSE_TEXT[$brg] ?? KDL_BREMSE_TEXT['voll']) . '. Bitte prüfen. '
                . ($brg === 'uhr' ? 'Erst die Uhrzeit des Servers richtigstellen, dann neu freigeben: <code data-no-i18n>ghostnode konto-dienste an</code>' : ($brg === 'unlesbar' ? 'Bis dahin wird nichts gelöscht.' : 'Es geht von selbst weiter, sobald wieder Platz ist.')) . '</p>' : '')
            . '<p class="small"><b>GhostSocials:</b> ' . ($an ? 'Neue Löschungen werden dort nur gesperrt. Gelöscht wird allein über den Auftrag.' : 'Solange „aus“ gilt, löscht GhostSocials jedes gemeldete Konto selbst nach 30 Tagen. Anhalten und Zurücknehmen wirken darauf nicht.')
            . ($noch ? ' <b>' . $noch . ' ' . ($noch === 1 ? 'Konto löscht' : 'Konten löscht') . ' GhostSocials noch selbst</b>, gemeldet, als „aus“ galt.' : '') . ($nurs ? ' <b>' . $nurs . ($nurs === 1 ? ' Konto ist' : ' Konten sind') . ' dort nur gesperrt</b> und ' . ($nurs === 1 ? 'wartet' : 'warten') . ' auf Auftrag oder Entscheidung.' : '') . ($an ? ' Das gilt auch weiter für Löschungen, die vor dem Einschalten gemeldet wurden.' : '') . '</p>'
            . $kopf('kdl_schalter') . '<label>Mitlöschen <select name="kdl_wert"><option value="aus"' . ($an ? '' : ' selected') . '>aus (selbst entscheiden)</option><option value="an"' . ($an ? ' selected' : '') . '>an</option></select></label> '
            . '<label>Bedenkzeit in Stunden <input type="number" name="kdl_id" min="0" max="72" value="' . kdl_bedenkzeit() . '" required></label> <button class="btn btn-sm">Speichern</button></form></div>';
        if ($l = kdl_entscheiden_liste($me)) {
            $bz = kdl_bedenkzeit();
            $out .= '<div class="panel" id="konto-entscheiden"><div class="panel-title"><span>// Zu entscheiden</span><span class="muted small">' . count($l) . (count($l) === 1 ? ' Konto' : ' Konten') . '</span></div>'
                . '<p class="muted small">Diese Konten wurden gelöscht, als „Dienste mitlöschen“ aus war. In den Diensten bleiben sie, bis du entscheidest, auch wenn der Schalter und die Server-Freigabe an sind. Nach dem Vormerken ' . ($bz ? 'beginnt die Bedenkzeit von ' . $bz . ' Stunden neu; so lange lässt es sich zurücknehmen.' : 'gibt es keine Bedenkzeit.') . '</p>'
                . str_replace(' class="inline"', ' data-confirm-anzahl="kdl_uids[]" data-confirm="Auch in allen Diensten endgültig löschen? Ausgewählte Konten: #"', $kopf('kdl_vormerken')) . '<input type="hidden" name="kdl_anzahl" value="0"><div class="table-wrap"><table class="tbl"><thead><tr><th>Auswahl</th><th>Gelöscht am</th><th>Aufträge</th></tr></thead><tbody>';
            foreach ($l as $r) $out .= '<tr><td><label class="check"><input type="checkbox" name="kdl_uids[]" value="' . (int)$r['uid'] . '"> <span class="mono">#' . (int)$r['uid'] . '</span></label>' . (($bis = kdl_sozial_frist((int)$r['uid'])) ? '<br><small>GhostSocials löscht selbst um den ' . $h(date('d.m.Y', $bis)) . '</small>' : '') . '</td><td>' . $h(date('d.m.Y', (int)$r['seit'])) . ($r['grund'] === 'rueckspielung' ? '<br><small class="muted">nach Rückspielung</small>' : ($r['grund'] === 'fehlt' ? '<br><small>Konto fehlt auf der Webseite, ohne dass es gelöscht wurde</small>' : ''))
                . (($t = kdl_now() - (int)$r['ab']) > KDL_LIEGT_MAX ? '<br><b class="small">wartet seit ' . intdiv($t, 86400) . ' Tagen</b>' : '') . '</td><td>' . (int)$r['n'] . '</td></tr>';
            $out .= '</tbody></table></div><button class="btn btn-sm btn-danger">Ausgewählte zur Löschung vormerken</button></form></div>';
        }
        if ($l = kdl_frueher_liste($me)) {
            $out .= '<details class="panel" id="konto-frueher"><summary><b>Frühere Löschungen – Dienste von Hand entscheiden</b> <span class="muted small">(' . count($l) . ')</span></summary>'
                . '<p class="muted small">Diese Konten wurden gelöscht, bevor die Dienste automatisch mitgelöscht wurden (damals war zugesagt, sie dort nur stillzulegen), oder ihre Dienste-Löschung wurde zurückgenommen. Von selbst passiert hier nichts. „Jetzt löschen“ entfernt die Konten in allen Diensten endgültig, auch Dateien und Postfach.</p><div class="table-wrap"><table class="tbl"><tbody>';
            foreach ($l as $r) $out .= '<tr><td class="mono">#' . (int)$r['uid'] . ($r['grund'] === 'zurueckgenommen' ? ' <small class="muted">zurückgenommen</small>' : ($r['grund'] === 'sozial' ? ' <small class="muted">in GhostSocials gesperrt, vor der Umstellung gelöscht</small>' : '')) . (($bis = kdl_sozial_frist((int)$r['uid'])) ? '<br><small>GhostSocials löscht selbst um den ' . $h(date('d.m.Y', $bis)) . '</small>' : '') . '</td><td class="actions">' . $kopf('kdl_alt') . '<input type="hidden" name="kdl_id" value="' . (int)$r['id'] . '"><label class="check small"><input type="checkbox" required> endgültig</label> <button class="btn btn-sm btn-danger">Jetzt löschen</button></form></td></tr>';
            $out .= '</tbody></table></div></details>';
        }
        if ($n = ns_zahl()) $out .= '<details class="panel" id="namens-sperre"><summary><b>Gesperrte Namen</b> <span class="muted small">(' . $n . ')</span></summary>'
            . '<p class="muted small">Benutzernamen und Mail-Adressen gelöschter Konten sind 12 Monate gesperrt. Gespeichert ist nur eine Prüfsumme, darum steht hier keine Liste. Zum Freigeben den Namen oder die Adresse eintippen.</p>'
            . $kopf('kdl_name_frei') . '<label>Name oder Adresse <input type="text" name="kdl_wert" maxlength="255" autocomplete="off" required></label> <button class="btn btn-sm">Freigeben</button></form></details>';
    } catch (Throwable $e) { error_log('admin_kdl_extra: ' . $e->getMessage()); }
    return $out;
}

function admin_kdl_card(?array $me): string {
    try { $l = kdl_liste($me); } catch (Throwable $e) { error_log('admin_kdl_card: ' . $e->getMessage()); return ''; }
    if (!$l) return '';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $darf = empty($me['preview']) && (in_array('users.manage', (array)($me['permissions'] ?? []), true) || kdl_intern_ok($me));
    $f = fn(string $act, int $id, string $text, bool $pruef = false) => '<form method="POST" action="admin.php?tab=users"><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="' . $act
        . '"><input type="hidden" name="kdl_id" value="' . $id . '">' . ($pruef ? '<label class="check small"><input type="checkbox" required> bestätigt</label> ' : '') . '<button class="btn btn-sm">' . $h($text) . '</button></form>';
    $pr = count(array_filter($l, fn($j) => $j['stand'] === 'pruefen')); $ue = count(array_filter($l, fn($j) => kdl_ueberfaellig($j) > 0));
    $out = '<div class="panel" id="konto-dienste"><div class="panel-title"><span>// Löschungen in den Diensten</span><span class="muted small">' . count($l) . ' offen' . ($pr ? ' · <b>' . $pr . ' von Hand zu prüfen</b>' : '') . '</span></div>'
        . ($ue ? '<p class="small"><b>' . gn_ui('warnung') . ' ' . $ue . ($ue === 1 ? ' Auftrag liegt' : ' Aufträge liegen') . ' seit mehr als 14 Tagen.</b> Zugesagt ist die Löschung spätestens innerhalb eines Monats (Art. 17 DSGVO). Bitte freigeben oder von Hand erledigen.</p>' : '')
        . '<p class="muted small">Konten, die auf der Webseite schon gelöscht sind. ' . (kdl_an() && !kdl_server()['an'] ? '<b>Die Freigabe auf dem Server fehlt:</b> Die Aufträge werden nur gesammelt.' : (kdl_an() && !kdl_automatisch() ? '<b>Auf dem Server läuft ein Probelauf:</b> Er löscht nur die Konten #' . implode(', #', kdl_server()['nur']) . '. Alle anderen Aufträge werden gesammelt.' : (kdl_an() ? 'Der Server löscht sie nach der Bedenkzeit auch in den Diensten und wiederholt es bei Fehlern von selbst. Eine Zeile verschwindet, sobald der Dienst fertig ist.' : '<b>Das Mitlöschen ist ausgeschaltet:</b> Die Aufträge werden nur gesammelt.'))) . '</p>'
        . '<div class="table-wrap"><table class="tbl"><thead><tr><th>Konto</th><th>Dienst</th><th>Stand</th><th>Grund</th><th></th></tr></thead><tbody>';
    $intern = kdl_intern_ok($me); $gesehen = [];
    foreach ($l as $j) {
        $id = (int)$j['id']; $hand = $j['stand'] === 'pruefen';
        $ruht = (int)$j['halt'] === 1; $warte = (int)$j['ab'] > kdl_now(); $konto = '';
        if ($intern && empty($gesehen[(int)$j['uid']])) {   // Knöpfe für das ganze Konto stehen in seiner ersten Zeile
            $gesehen[(int)$j['uid']] = true;
            $konto = $f($ruht ? 'kdl_weiter' : 'kdl_halt', $id, $ruht ? 'Fortsetzen' : 'Anhalten') . ($warte ? $f('kdl_zurueck', $id, 'Zurücknehmen', true) : '');
        }
        $stand = $ruht ? '<span class="bdg">angehalten</span>' : ($warte && !$hand ? '<span class="bdg">Bedenkzeit</span><br><small class="muted">bis ' . $h(date('d.m. H:i', (int)$j['ab'])) . '</small>' : ($hand ? '<span class="bdg bad">von Hand prüfen</span>'
            : ((int)$j['versuche'] > 0 ? '<span class="bdg">Fehler · Versuch ' . (int)$j['versuche'] . '</span><br><small class="muted">nächster ab ' . $h(date('d.m. H:i', max(time(), (int)$j['next_try']))) . '</small>' : '<span class="bdg">offen</span>')));
        $out .= '<tr><td class="mono">#' . (int)$j['uid'] . $konto . '</td><td><b>' . $h(KDL_DIENSTE[$j['dienst']][0] ?? $j['dienst']) . '</b>' . ($j['kennung'] !== '' ? '<br><small class="muted" data-no-i18n>' . $h($j['kennung']) . '</small>' : '')
            . ($j['grund'] === 'rueckspielung' ? '<br><small class="muted">nach Rückspielung</small>' : '') . ($j['dienst'] === 'mastodon' && ($bis = kdl_sozial_frist((int)$j['uid'])) ? '<br><small>löscht selbst um den ' . $h(date('d.m.Y', $bis)) . ', auch wenn hier angehalten oder zurückgenommen wird</small>' : '') . '</td><td>' . $stand . (($tage = kdl_ueberfaellig($j)) ? '<br><b class="small">seit ' . $tage . ' Tagen fällig, noch nie ausgeführt</b>' : '') . '</td><td>' . ($j['err'] !== '' ? $h($j['err']) : '<span class="muted">–</span>') . '</td><td class="actions">'
            . ($darf ? $f('kdl_retry', $id, 'Erneut versuchen') . ($hand ? $f('kdl_done', $id, 'Von Hand erledigt', true) : '') : '') . '</td></tr>';
    }
    return $out . '</tbody></table></div></div>';
}
