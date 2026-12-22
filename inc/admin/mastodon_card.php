<?php
require_once __DIR__ . '/system_pages.php';   // Rücksprung auf die richtige Seite (zs_tab_fields)
/**
 * Admin → 🖥 Server: Karte „🐘 Mastodon“ – Anzeige, Links und der Auftrag „Eigene Anmeldung ein-/ausblenden“ (RootAdmin).
 * RootAdmin kommen mit IHREM über GhostID verknüpften Konto in die Verwaltung (Rolle Admin per Abgleich), nie über ein gemeinsames Konto. Daten: status.json → „mastodon“ (Agent liest /var/lib/ghostnode/mastodon.json,
 * das ghostnode-root.sh schreibt, und ergänzt die laufenden Container). Sichtbar nur im Bereich Server (Recht system.manage, prüft admin.php);
 * Änderungen gehen ausschließlich über „ghostnode mastodon …“ auf dem Server.
 */
require_once __DIR__ . '/pelican_card.php';   // sv_sso_rows (Anmelde-Teil, gemeinsam mit dem Panel)
require_once __DIR__ . '/../modules/mstdn.php';
require_once __DIR__ . '/sozapi_card.php';   // 🛰 GhostSocials: Verbindung zur Webseite (inc/modules/sozapi.php)

const MSTDN_ADMIN_ACTIONS = ['mstdn_save' => 'system.manage', 'mstdn_age_reset' => 'system.manage', 'mstdn_ip_remove' => 'system.manage', 'sozapi_ping' => 'system.manage'];

/** Aktionen der Karte: Rollen-Namen + Einstellungen nur RootAdmins, Zurücksetzen/Entfernen mit system.manage (alles protokolliert) */
function admin_mstdn_post(string $act, array $in): string {
    if (!isset(MSTDN_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $u = current_user();
    if (!$u || !empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if ($act === 'mstdn_save') {
        if (!function_exists('sv_is_superuser') || !sv_is_superuser($u)) throw new InvalidArgumentException('Nur RootAdmins können die Mastodon-Einstellungen ändern (ghostnode rootadmin @name).');
        $m = mstdn_role_map_save(is_array($in['mstdn_role'] ?? null) ? $in['mstdn_role'] : [], $u);
        return mstdn_settings_save($in, $u) . ' ' . $m;
    }
    if ($act === 'sozapi_ping') {
        if (!sozapi_enabled()) throw new InvalidArgumentException('GhostSocials-Schnittstelle ist nicht eingerichtet.');
        $r = sozapi_ping();
        audit('GhostSocials: ping', $r['ok'] ? 'ok ' . $r['ms'] . ' ms' : 'Fehler', $r['ok'] ? 'info' : 'warn', $u);
        return $r['ok'] ? 'ping ok (' . $r['ms'] . ' ms).' : 'ping fehlgeschlagen: ' . $r['error'];
    }
    if ($act === 'mstdn_age_reset') return mstdn_age_reset((int)($in['uid'] ?? 0), $u);
    $n = mstdn_ip_remove((string)($in['ip'] ?? ''), $u);
    return $n . ' IP-Sperre(n) entfernt.';
}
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
    $h = '<div class="panel sv-mastodon sz-m"><div class="panel-title"><span>// ' . gn_wolf_img(18) . ' GhostSocials (Mastodon)</span></div>'
        . $row('Adresse', e($dom))
        . $row('Version', e((string)($m['version'] ?? '?')));
    if (array_key_exists('unit', $m) && $m['unit'] !== null) $h .= $row('Dienst', $m['unit'] ? '● läuft' : '● aus', $m['unit'] ? 'sv-ok' : 'sv-bad');
    foreach (MSTDN_CARD_SERVICES as $k => $label) {
        if ($c === null) { $h .= $row($label, '–'); continue; }
        $on = !empty($c[$k]);
        $h .= $row($label, $on ? '● läuft' : '● aus', $on ? 'sv-ok' : 'sv-bad');
    }
    $h .= $row('Registrierung', e(MSTDN_CARD_REG[$reg] ?? '?'), $reg === 'offen' ? 'sv-warn' : '')
        . $row('Anmeldung mit GhostID', !empty($m['sso']) ? 'eingerichtet (Recht „social.access“)' : 'aus', !empty($m['sso']) ? 'sv-ok' : 'sv-warn')
        . sv_sso_rows(['url' => $url] + $m, 'mastodon', $btn, $super, $uid)
        . $row('Backup', !empty($m['media_backup']) ? 'Datenbank + Schlüssel + Medien' : 'Datenbank + Schlüssel (ohne Medien)');
    // R8: Version/Quell-Link, Update-Prüfung, automatische Updates (Kurzwerte aus dem Stand des Root-Scripts, streng geprüft)
    $tag = (string)($m['source_tag'] ?? '');
    if (preg_match('/^ghostsozial-v[0-9.]{1,20}$/', $tag)) $h .= $row('GhostSocials-Version', e('Mastodon ' . (string)($m['version'] ?? '?') . ' – GhostSozial v' . substr($tag, 13)));
    $h .= $row('Update-Prüfung (api.joinmastodon.org)', !empty($m['update_check']) ? 'an – US-Anbieter (Fastly-CDN, CLOUD Act)' : 'aus', !empty($m['update_check']) ? 'sv-warn' : 'sv-ok');
    if (($m['source'] ?? '') === 'ghostnode') {
        $auto = mstdn_autoup_on();
        $h .= $row('Automatische Updates', $auto ? 'an (Patch/Sicherheit nächste Nacht, Minor Nacht auf Freitag 03:30, neue Hauptversion nie)' : 'AUS (Zentrale)', $auto ? 'sv-ok' : 'sv-warn')
            . $row('Letztes automatisches Update', e(mstdn_autoup_last_text($m)), (($m['autoup_last'] ?? '') === 'kritisch') ? 'sv-bad' : (in_array($m['autoup_last'] ?? '', ['zurueckgerollt', 'abgebrochen', 'konflikt'], true) ? 'sv-warn' : ''));
    }
    if (!empty($m['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', (int)$m['updated'])) . ' · Updates mit <code>ghostnode update</code> (fest eingestellte Version, Backup vorher)</p>';
    if ($url !== '') $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm" href="' . e($url) . '" target="_blank" rel="noopener">Mastodon öffnen ↗</a></p>';
    $h .= '<p class="muted small">Registrierung ändern: <code>ghostnode mastodon register zu|antrag|offen</code> · Besitzer-Konto: <code>ghostnode mastodon admin @name E-MAIL</code> · mit GhostNode verknüpfen: <code>ghostnode mastodon sso verknuepfen @name WEBSEITEN-NAME</code></p>';
    return $h . '</div>' . sv_mstdn_admin_card($super);
}

/** Rollen, Altersfrage + IP-Sperren, Sperrliste – Einstellungen (RootAdmin) und Listen */
function sv_mstdn_admin_card(bool $super): string {
    $map = mstdn_role_map(); $ov = mstdn_gate_overview();
    $dis = $super ? '' : ' disabled';
    $f = fn(string $d) => '' . zs_tab_fields() . '<input type="hidden" name="action" value="' . $d . '">';
    $h = '<div class="panel sv-mastodon-gate sz-m"><div class="panel-title"><span>// ' . gn_wolf_img(18) . ' GhostSocials: Rollen, Alter, Sperrliste</span></div>'
        . '<form method="POST">' . $f('mstdn_save')
        . '<p class="muted small">Rollen in Mastodon (nur über GhostID verknüpfte Konten, Abgleich jede Minute): Recht „social.moderate“ → Moderator, Administratoren der Webseite → Admin, Besitzerin → Owner. Entzogen wird nur, was der Abgleich selbst vergeben hat; der letzte Owner bleibt immer.</p>';
    foreach (MSTDN_ROLE_LEVELS as $k => $def) $h .= '<label class="muted small" style="display:block;margin:4px 0">' . e($def) . ' → Name in Mastodon <input type="text" maxlength="40" name="mstdn_role[' . $k . ']" value="' . e($map[$k]) . '" style="min-height:28px"' . $dis . '></label>';
    $h .= '<p class="muted small" style="margin-top:10px">Altersfrage (ersetzt Verified 18+ nur für Mastodon): Dauer der IP-Sperre bei „Nein“ <input type="number" min="1" max="3650" name="mstdn_ip_days" value="' . (int)mstdn_ip_days() . '" style="width:6em;min-height:28px"' . $dis . '> Tage (IP nur als Hash)</p>'
        . '<label class="muted small" style="display:block;margin:4px 0"><input type="checkbox" name="mstdn_iftas_on" value="1"' . (mstdn_iftas_on() ? ' checked' : '') . $dis . '> IFTAS-Sperrliste (DNI) automatisch übernehmen – von Hand gesetzte Sperren bleiben unberührt</label>'
        . '<label class="muted small" style="display:block;margin:4px 0"><input type="hidden" name="mstdn_autoup_form" value="1"><input type="checkbox" name="mstdn_autoup_on" value="1"' . (mstdn_autoup_on() ? ' checked' : '') . $dis . '> Automatische Updates des GhostNode-Forks (Sicherheitsreleases in der nächsten Nacht, normale Releases in der Nacht auf Freitag 03:30; vorher Backup, bei Fehler Rücknahme + Meldung im Protokoll) – ausgeschaltet wird nichts mehr automatisch ausgerollt</label>'
        . '<label class="muted small" style="display:block;margin:4px 0">Quelle <input type="text" maxlength="300" name="mstdn_iftas_url" value="' . e(mstdn_iftas_url()) . '" style="width:100%;min-height:28px"' . $dis . '></label>'
        . ($super ? '<p><button class="btn btn-sm btn-gold" type="submit">Speichern</button></p>' : '<p class="muted small">Ändern: nur RootAdmins.</p>') . '</form>';
    $h .= '<p class="muted small">Bestätigt „ab 18“: ' . (int)$ov['adults'] . ' · „unter 18“ markiert: ' . count($ov['minors']) . ' · aktive IP-Sperren: ' . count($ov['ips']) . '</p>';
    if ($ov['minors']) {
        $h .= '<ul class="muted small">';
        foreach (array_slice($ov['minors'], 0, 50) as $m) $h .= '<li>@' . e($m['name']) . ' · ' . e(date('d.m.Y', $m['ts'])) . ' <form method="POST" style="display:inline">' . $f('mstdn_age_reset') . '<input type="hidden" name="uid" value="' . (int)$m['id'] . '"><button class="btn btn-sm" type="submit">zurücksetzen</button></form></li>';
        $h .= '</ul>';
    }
    if ($ov['ips']) {
        $h .= '<ul class="muted small">';
        foreach (array_slice($ov['ips'], 0, 50) as $i) $h .= '<li><code>' . e($i['id']) . '</code> bis ' . e(date('d.m.Y', $i['until'])) . ' <form method="POST" style="display:inline">' . $f('mstdn_ip_remove') . '<input type="hidden" name="ip" value="' . e($i['id']) . '"><button class="btn btn-sm" type="submit">entfernen</button></form></li>';
        $h .= '</ul><form method="POST">' . $f('mstdn_ip_remove') . '<input type="hidden" name="ip" value=""><button class="btn btn-sm" type="submit">alle IP-Sperren entfernen</button></form>';
    }
    return $h . '<p class="muted small">Sperrliste: <code>ghostnode mastodon sperrliste [status|jetzt|an|aus|probelauf]</code> · Updates: <code>ghostnode mastodon check</code> · <code>ghostnode mastodon autoupdate [status|jetzt|an|aus]</code> · Update-Prüfung: <code>ghostnode mastodon update-check [an|aus]</code></p></div>';
}

