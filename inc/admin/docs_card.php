<?php
require_once __DIR__ . '/system_pages.php';   // Rücksprung auf die richtige Seite (zs_tab_fields)
/**
 * Admin → 🖥 Server: Karte „📝 GhostPad (CryptPad)“ – nur Anzeige: Stand des Dienstes, Adresse, Speicher je Konto, Anmeldung und wer Zugang hat
 * (Rollen mit docs.access). Daten: status.json → „docs“ (der Agent liest /var/lib/ghostnode/docs.json, das ghostnode-root.sh schreibt, und
 * ergänzt den Dienststatus). Sichtbar nur mit system.manage – das prüft die Karte selbst (zusätzlich zu admin.php), wie beim Gameserver-Panel
 * gilt: Änderungen gehen ausschließlich über „ghostnode docs …“ auf dem Server. Inhalte der Dokumente sieht hier niemand (Ende-zu-Ende-verschlüsselt).
 */
require_once __DIR__ . '/../modules/docs.php';

/** Aktion: Speicher bei genehmigtem „Mehr Speicher“-Antrag (Webseiten-Einstellung „docs_supporter_mb“, vom Root-Agent in CryptPad eingetragen – ghostnode docs supporter) */
const DOCS_ADMIN_ACTIONS = ['docs_supporter_save' => 'system.manage'];
function admin_docs_post(string $act, array $in): string {
    if ($act !== 'docs_supporter_save') throw new InvalidArgumentException('Unbekannte Aktion.');
    $u = current_user();
    if (!$u || !empty($u['preview']) || !in_array('system.manage', (array)($u['permissions'] ?? []), true)) throw new InvalidArgumentException('Dafür fehlt das Recht „System“.');
    $mb = docs_supporter_save((string)($in['docs_supporter_mb'] ?? ''), $u);
    return 'Mehr Speicher (genehmigt): ' . docs_fmt_mb($mb) . ' – der Server übernimmt es innerhalb einer Stunde (oder sofort: ghostnode docs supporter sync).';
}

function sv_docs_card(?array $d, ?array $u): string {
    if (!$u || !empty($u['preview']) || !in_array('system.manage', (array)($u['permissions'] ?? []), true)) return '';
    if (!$d || empty($d['installed'])) return '';
    $host = fn($v) => is_string($v) && preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$#', $v) ? $v : '';
    $url = $host($d['url'] ?? ''); $sand = $host($d['sandbox'] ?? '');
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $num = fn($v) => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : null;
    $unit = $d['unit'] ?? null;
    [$st, $sc] = $unit === null ? ['–', ''] : ($unit ? ['● läuft', 'sv-ok'] : ['● aus', 'sv-bad']);
    $q = $num($d['quota_mb'] ?? null); $up = $num($d['upload_mb'] ?? null); $adm = $num($d['admins'] ?? null);
    $sso = !empty($d['sso']);
    $h = '<div class="panel sv-docs sz-m"><div class="panel-title"><span>// ' . gn_img('ghostpad', 22) . ' GhostPad (CryptPad)</span></div>'
        . $row('Adresse', $url !== '' ? e(substr($url, 8)) : '?')
        . $row('Sandbox-Adresse', $sand !== '' ? e(substr($sand, 8)) : '?')
        . $row('Version', e((string)($d['version'] ?? '?')))
        . $row('Dienst', $st, $sc)
        . $row('Anmeldung mit GhostID', $sso ? (!empty($d['enforced']) ? 'nur GhostID (Recht „docs.access“)' : 'GhostID + eigene Konten') : 'aus', $sso ? 'sv-ok' : 'sv-warn')
        . $row('Eigenes CryptPad-Passwort', $sso ? 'Pflicht (Schlüssel nur bei der Person)' : '–')
        . $row('Office (Tabellen, Word, Präsentationen)', !empty($d['office']) ? 'an' : 'aus')
        . (preg_match('/^[a-z0-9.-]+$/', (string)($d['alt_host'] ?? '')) && ($d['alt_host'] ?? '') !== '' ? $row('Frühere Adresse (leitet weiter)', e((string)$d['alt_host'])) : '')
        . $row('Speicher je Konto', $q !== null ? e((string)$q) . ' MB' : '?')
        . $row('Größte Datei', $up !== null ? e((string)$up) . ' MB' : '?')
        . $row('CryptPad-Admins', $adm !== null ? e((string)$adm) : '?');
    $roles = [];
    try { $roles = docs_access_roles(); } catch (Throwable $e) { $roles = []; }
    $h .= '<p class="muted small" style="margin:10px 0 4px">Zugang (Recht „docs.access“):</p>';
    if (!$roles) $h .= '<p class="muted small">keine Rolle – niemand kann sich anmelden.</p>';
    else {
        $h .= '<ul class="sv-docs-roles" style="margin:0;padding-left:18px">';
        foreach ($roles as $r) $h .= '<li>' . gn_sym((string)$r['icon']) . ' ' . e($r['name']) . ' <span class="muted small">· ' . ($r['system'] ? 'Systemrolle (alle Rechte)' : e((string)$r['members']) . ' Mitglied' . ($r['members'] === 1 ? '' : 'er')) . '</span></li>';
        $h .= '</ul>';
    }
    if ($x = uperm_extra_label('docs.access')) $h .= '<p class="muted small">' . e($x) . '</p>';
    $sup = ['supporters' => 0, 'with_key' => 0];
    try { $sup = docs_supporters_export(); } catch (Throwable $e) { /* ältere Datenbank ohne Rollen-Tabellen */ }
    $h .= '<p class="muted small" style="margin:10px 0 4px">Mehr Speicher auf Antrag (genehmigte Anträge unter Admin → Gameserver-Anträge, mit eingetragenem CryptPad-Schlüssel):</p>'
        . $row('Genehmigt mit Schlüssel', e((string)(int)$sup['with_key']) . ' von ' . e((string)(int)$sup['supporters']) . ' (ohne Schlüssel: ' . e((string)max(0, (int)$sup['supporters'] - (int)$sup['with_key'])) . ')')
        . '<form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:6px 0">' . zs_tab_fields() . '<input type="hidden" name="action" value="docs_supporter_save">'
        . '<label for="docs_supporter_mb">Speicher je genehmigtem Antrag (MB)</label><input type="number" id="docs_supporter_mb" name="docs_supporter_mb" min="1" max="' . DOCS_SUPPORTER_MAX_MB . '" step="1" value="' . e((string)docs_supporter_mb()) . '" style="width:7em;min-height:28px"> '
        . '<button class="btn btn-sm">Speichern</button></form>'
        . '<p class="muted small">Eigene Regeln der Besitzerin in der CryptPad-Verwaltung gehen immer vor und werden nie überschrieben. Abgleich stündlich vom Server (<code>ghostnode docs supporter status|sync</code>).</p>';
    if (!empty($d['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', (int)$d['updated'])) . ' · Updates mit <code>ghostnode update</code> (feste Version, Backup vorher) · Speicher: <code>ghostnode docs quota MB</code> · Admins: <code>ghostnode docs admin add …</code></p>';
    if ($url !== '') $h .= '<p style="margin:10px 0 0;display:flex;gap:6px;flex-wrap:wrap"><a class="btn btn-sm" href="' . e($url . '/drive/') . '" target="_blank" rel="noopener noreferrer">Dokumente öffnen ↗</a>'
        . '<a class="btn btn-sm" href="' . e($url . '/admin/') . '" target="_blank" rel="noopener noreferrer">CryptPad-Verwaltung ↗</a></p>';
    $h .= '<p class="muted small">Inhalte sind Ende-zu-Ende-verschlüsselt – auch Admins sehen sie nicht. Gesichert werden die verschlüsselten Daten täglich mit dem Server-Backup.</p>';
    return $h . '</div>';
}
