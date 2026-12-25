<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → Benutzer: offene und zu prüfende Löschungen in den angeschlossenen Diensten (inc/modules/konto_dienste.php).
 * Nur sichtbar, wenn es welche gibt. GhostStrip und GhostVPN sehen nur Besitzerin und RootAdmins.
 */
require_once __DIR__ . '/../modules/konto_dienste.php';

function admin_kdl_post(string $act, array $in): string { return kdl_admin((array)current_user(), $act, (int)($in['kdl_id'] ?? 0)); }

function admin_kdl_card(?array $me): string {
    try { $l = kdl_liste($me); } catch (Throwable $e) { error_log('admin_kdl_card: ' . $e->getMessage()); return ''; }
    if (!$l) return '';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $darf = empty($me['preview']) && (in_array('users.manage', (array)($me['permissions'] ?? []), true) || kdl_intern_ok($me));
    $f = fn(string $act, int $id, string $text, string $frage = '') => '<form method="POST" action="admin.php?tab=users"' . ($frage !== '' ? ' data-confirm="' . $h($frage) . '"' : '') . '><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="' . $act
        . '"><input type="hidden" name="kdl_id" value="' . $id . '"><button class="btn btn-sm">' . $h($text) . '</button></form>';
    $pr = count(array_filter($l, fn($j) => $j['stand'] === 'pruefen'));
    $out = '<div class="panel" id="konto-dienste"><div class="panel-title"><span>// Löschungen in den Diensten</span><span class="muted small">' . count($l) . ' offen' . ($pr ? ' · <b>' . $pr . ' von Hand zu prüfen</b>' : '') . '</span></div>'
        . '<p class="muted small">Konten, die auf der Webseite schon gelöscht sind. Der Server löscht sie auch in den Diensten und wiederholt es bei Fehlern von selbst. Eine Zeile verschwindet, sobald der Dienst fertig ist.</p>'
        . '<div class="table-wrap"><table class="tbl"><thead><tr><th>Konto</th><th>Dienst</th><th>Stand</th><th>Grund</th><th></th></tr></thead><tbody>';
    foreach ($l as $j) {
        $id = (int)$j['id']; $hand = $j['stand'] === 'pruefen';
        $stand = $hand ? '<span class="bdg bad">von Hand prüfen</span>'
            : ((int)$j['versuche'] > 0 ? '<span class="bdg">Fehler · Versuch ' . (int)$j['versuche'] . '</span><br><small class="muted">nächster ab ' . $h(date('d.m. H:i', max(time(), (int)$j['next_try']))) . '</small>' : '<span class="bdg">offen</span>');
        $out .= '<tr><td class="mono">#' . (int)$j['uid'] . '</td><td><b>' . $h(KDL_DIENSTE[$j['dienst']][0] ?? $j['dienst']) . '</b>' . ($j['kennung'] !== '' ? '<br><small class="muted" data-no-i18n>' . $h($j['kennung']) . '</small>' : '')
            . ($j['grund'] === 'rueckspielung' ? '<br><small class="muted">nach Rückspielung</small>' : '') . '</td><td>' . $stand . '</td><td>' . ($j['err'] !== '' ? $h($j['err']) : '<span class="muted">–</span>') . '</td><td class="actions">'
            . ($darf ? $f('kdl_retry', $id, 'Erneut versuchen') . ($hand ? $f('kdl_done', $id, 'Von Hand erledigt', 'Hast du das Konto in diesem Dienst selbst gelöscht oder geprüft? Der Auftrag verschwindet danach.') : '') : '') . '</td></tr>';
    }
    return $out . '</tbody></table></div></div>';
}
