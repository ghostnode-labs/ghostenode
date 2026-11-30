<?php
/**
 * Admin → 🖥 Server: Karte „🐘 Mastodon“ – Anzeige, Links und der Auftrag „Eigene Anmeldung ein-/ausblenden“ (Superuser).
 * Superuser kommen mit IHREM über GhostNode verknüpften Konto in die Verwaltung (Rolle Admin per Abgleich), nie über ein gemeinsames Konto. Daten: status.json → „mastodon“ (Agent liest /var/lib/ghostnode/mastodon.json,
 * das ghostnode-root.sh schreibt, und ergänzt die laufenden Container). Sichtbar nur im Bereich Server (Recht system.manage, prüft admin.php);
 * Änderungen gehen ausschließlich über „ghostnode mastodon …“ auf dem Server.
 */
require_once __DIR__ . '/pelican_card.php';   // sv_sso_rows (Anmelde-Teil, gemeinsam mit dem Panel)
const MSTDN_CARD_SERVICES = ['web' => 'Web (Puma)', 'streaming' => 'Streaming', 'sidekiq' => 'Hintergrund (Sidekiq)', 'db' => 'PostgreSQL', 'redis' => 'Valkey (Cache)'];
const MSTDN_CARD_REG = ['zu' => 'geschlossen', 'antrag' => 'mit Freigabe', 'offen' => 'offen'];

function sv_mastodon_card(?array $m, ?callable $btn = null, bool $super = false, int $uid = 0): string {
    if (!$m || empty($m['installed'])) return '';
    $url = (string)($m['url'] ?? '');
    if (!preg_match('#^https://[a-z0-9.-]+$#i', $url)) $url = '';
    $dom = (string)($m['domain'] ?? '');
    if (!preg_match('/^[a-z0-9.-]{1,200}$/i', $dom)) $dom = '?';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $reg = (string)($m['registrations'] ?? '');
    $c = is_array($m['containers'] ?? null) ? $m['containers'] : null;
    $h = '<div class="panel sv-mastodon sz-m"><div class="panel-title"><span>// 🐘 Mastodon</span></div>'
        . $row('Adresse', e($dom))
        . $row('Version', e((string)($m['version'] ?? '?')));
    if (array_key_exists('unit', $m) && $m['unit'] !== null) $h .= $row('Dienst', $m['unit'] ? '● läuft' : '● aus', $m['unit'] ? 'sv-ok' : 'sv-bad');
    foreach (MSTDN_CARD_SERVICES as $k => $label) {
        if ($c === null) { $h .= $row($label, '–'); continue; }
        $on = !empty($c[$k]);
        $h .= $row($label, $on ? '● läuft' : '● aus', $on ? 'sv-ok' : 'sv-bad');
    }
    $h .= $row('Registrierung', e(MSTDN_CARD_REG[$reg] ?? '?'), $reg === 'offen' ? 'sv-warn' : '')
        . $row('Anmeldung mit GhostNode', !empty($m['sso']) ? 'eingerichtet (Recht „social.access“)' : 'aus', !empty($m['sso']) ? 'sv-ok' : 'sv-warn')
        . sv_sso_rows(['url' => $url] + $m, 'mastodon', $btn, $super, $uid)
        . $row('Backup', !empty($m['media_backup']) ? 'Datenbank + Schlüssel + Medien' : 'Datenbank + Schlüssel (ohne Medien)');
    if (!empty($m['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', (int)$m['updated'])) . ' · Updates mit <code>ghostnode update</code> (fest eingestellte Version, Backup vorher)</p>';
    if ($url !== '') $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm" href="' . e($url) . '" target="_blank" rel="noopener">Mastodon öffnen ↗</a></p>';
    $h .= '<p class="muted small">Registrierung ändern: <code>ghostnode mastodon register zu|antrag|offen</code> · Besitzer-Konto: <code>ghostnode mastodon admin @name E-MAIL</code> · mit GhostNode verknüpfen: <code>ghostnode mastodon sso verknuepfen @name WEBSEITEN-NAME</code></p>';
    return $h . '</div>';
}
