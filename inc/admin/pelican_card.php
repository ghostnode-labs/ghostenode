<?php
/**
 * Admin → 🖥 Server: Karte „🎮 GhostServers (Pelican)“ – Anzeige, Links und der Auftrag „Eigene Anmeldung ein-/ausblenden“.
 * Kein Login in das gemeinsame lokale Konto „admin“ (dessen Passwort bleibt nur auf dem Server): RootAdmin kommen mit IHREM Konto über
 * „Mit GhostID anmelden“ in den Admin-Bereich (Abgleich RootAdmin → Root Admin: ghostnode sso admin-sync). Daten: status.json → „pelican“ (Agent liest /var/lib/ghostnode/pelican.json + Dienststatus).
 * Sichtbar nur im Bereich Server (Recht system.manage, prüft admin.php).
 */
/**
 * Anmelde-Teil beider Dienst-Karten (Panel, Mastodon): Art der Anmeldung, Knopf „Eigene Anmeldung ein-/ausblenden“ (Server-Auftrag,
 * nur RootAdmins), Notfall-Adresse, „RootAdmin = Admin“ und – nur für RootAdmin – der Knopf in den Admin-Bereich mit dem EIGENEN Konto.
 * $btn = Auftrags-Knopf aus admin_server_view (prüft RootAdmin + Server-Code); ohne $btn nur Anzeige.
 */
function sv_sso_rows(array $d, string $svc, ?callable $btn, bool $super, int $uid): string {
    $isPel = $svc === 'pelican';
    $url = (string)($d['url'] ?? '');
    if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $url)) $url = '';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $sso = !empty($d['sso']); $auto = $sso && !empty($d['sso_auto']);
    $admins = array_values(array_filter((array)($d['admin_subs'] ?? []), fn($x) => is_string($x) && preg_match('/^\d{1,12}$/', $x)));
    $h = $row('Anmeldung', $auto ? 'nur GhostID (automatisch)' : ($sso ? 'GhostID + eigene' : 'nur eigene Konten'), $auto ? 'sv-ok' : ($sso ? '' : 'sv-warn'));
    if (!$sso) return $h;
    $act = $isPel ? 'pel_local_login' : 'mstdn_local_login';
    $h .= $row('Eigene Anmeldung', $auto ? 'ausgeblendet' : 'eingeblendet');
    if ($btn) $h .= '<p style="margin:6px 0">' . ($auto
        ? $btn($act, 'Eigene Anmeldung einblenden', 'Die normale Anmeldung (Name + Passwort) wieder auf der Login-Seite zeigen? GhostNode bleibt als Knopf.', 'an')
        : $btn($act, 'Eigene Anmeldung ausblenden', 'Login-Seite direkt zu „Mit GhostID anmelden“ leiten? Der Notfall-Zugang bleibt.', 'aus')) . '</p>';
    $h .= $row('RootAdmin = ' . ($isPel ? 'Panel-Admin' : 'Mastodon-Admin') . ' (über GhostID-Anmeldung)', e((string)count($admins)) . ' verknüpft');
    if ($url !== '') $h .= '<p class="muted small">Notfall: <code>' . e($url . ($isPel ? '/login?lokal=1' : '/auth/sign_in?lokal=1')) . '</code> zeigt immer die normale Anmeldung (z. B. für das ' . ($isPel ? 'lokale Konto „admin“' : 'Owner-Konto mit Passwort') . ').</p>';
    if ($super && $url !== '') {
        $linked = in_array((string)$uid, $admins, true);
        $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm btn-gold" href="' . e($url . ($isPel ? '/admin' : '/admin/dashboard')) . '" target="_blank" rel="noopener">' . ($isPel ? 'Panel-Admin' : 'Mastodon-Verwaltung') . ' öffnen ↗</a></p>';
        if (!$linked) $h .= '<p class="muted small">Dein Konto ist dort noch nicht als Admin verknüpft: einmal über GhostID anmelden, dann wirst du Admin (Abgleich spätestens nach 10 Minuten oder sofort mit <code>ghostnode sso admin-sync</code>).</p>';
    }
    return $h;
}

function sv_pelican_card(?array $p, ?callable $btn = null, bool $super = false, int $uid = 0): string {
    if (!$p || empty($p['installed'])) return '';
    $url = (string)($p['url'] ?? '');
    if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $url)) $url = '';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $svc = function ($on, string $off = 'aus') { return $on === null ? ['–', ''] : ($on ? ['● läuft', 'sv-ok'] : ['● ' . $off, 'sv-bad']); };
    [$q, $qc] = $svc($p['queue'] ?? null);
    [$wg, $wc] = $svc($p['wings'] ?? null, empty($p['wings_config']) ? 'wartet auf Node-Konfiguration' : 'aus');
    [$fp, $fc] = $svc($p['fpm'] ?? null);
    $h = '<div class="panel sv-pelican"><div class="panel-title"><span>// ' . gn_img('ghostservers', 22) . ' GhostServers (Pelican)</span></div>'
        . $row('Panel', e((string)($p['panel_version'] ?? '?')))
        . $row('Wings', e((string)($p['wings_version'] ?? '?')))
        . $row('PHP für das Panel', e((string)($p['php'] ?? '?')) . ' · ' . $fp, $fc)
        . $row('Warteschlange (Queue)', $q, $qc)
        . $row('Wings-Dienst', $wg, $wc)
        . $row('Datenbank', e((string)($p['db'] ?? '?')))
        . $row('Anmeldung mit GhostID', !empty($p['sso']) ? 'eingerichtet (Recht „panel.access“)' : 'aus', !empty($p['sso']) ? 'sv-ok' : 'sv-warn')
        . sv_sso_rows($p, 'pelican', $btn, $super, $uid);
    if (!empty($p['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', (int)$p['updated'])) . ' · Updates mit <code>ghostnode update</code> (fest eingestellte Versionen, Backup vorher)</p>';
    if ($url !== '') $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm" href="' . e($url) . '" target="_blank" rel="noopener">Panel öffnen ↗</a></p>';
    $h .= '<p class="muted small">Neue Port-Zuweisung (Allocation)? Server im Panel einmal <b>STOPPEN</b> und neu <b>STARTEN</b> – ein Neustart übernimmt neue Ports nicht.</p>';
    $h .= '<p class="muted small">Spielserver-Daten sichert das Panel selbst (Server → Backups) – nicht im täglichen Server-Backup.</p>';
    return $h . '</div>';
}
