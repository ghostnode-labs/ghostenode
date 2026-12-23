<?php
/**
 * Admin → 🖥 Server: Karte „📧 Mailserver“ (9.7, Phase 2 des Postfachs) – Anzeige + die Aufträge „Mailserver an/aus“ (nur RootAdmins,
 * Server-Auftrag mail_server an|aus, geprüft hier, in server_tab.php und noch einmal im Agent).
 * Daten: status.json → „mail“ (der Agent liest /var/lib/ghostnode/mail.json, das „ghostnode mail …“ schreibt – ohne Schlüssel – und
 * ergänzt Postfix/rspamd, Warteschlange und die Zahlen der letzten 24 h aus dem Postfix-Protokoll) + Summen aus der Datenbank (mail_stats).
 * DNS-Prüfungen stammen aus „ghostnode mail check“ (stündlich). Einrichten/Ändern sonst nur auf dem Server: ghostnode mail …
 */
const MAIL_CARD_DNS = ['mx' => 'MX', 'a' => 'A (mail.)', 'spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC', 'ptr' => 'PTR (Rückwärts)'];

function sv_mail_card(?array $m, ?callable $btn = null, ?array $stats = null): string {
    if (!$m) return '';   // alter Agent oder Postfach nie eingerichtet
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $dom = (string)($m['domain'] ?? '');
    if (!preg_match('/^[a-z0-9.-]{1,200}$/i', $dom)) $dom = '';
    $on = !empty($m['on']);
    $h = '<div class="panel sv-mail sz-m"><div class="panel-title"><span>// ' . gn_img('ghostmail', 22) . ' Mailserver</span><span class="' . ($on ? 'sv-ok' : 'sv-bad') . '">' . ($on ? '● an' : '● aus') . '</span></div>';
    if (!$on) {
        $h .= '<p class="muted small">Nur das interne Postfach läuft (Postfix nimmt nur lokal an, Port 25 bleibt zu). Eingeschaltet bekommt jedes Konto die Adresse <code>name@' . e($dom ?: 'domain') . '</code>, Port 25 wird geöffnet, rspamd filtert Spam und signiert ausgehende Mails (DKIM).</p>'
            . '<p class="sv-warn small">' . gn_ui('warnung') . ' Vor dem Einschalten die DNS-Einträge anlegen (<code>ghostnode mail dns</code>). Der MX-Eintrag leitet ALLE Mails für die Domain hierher – Postfächer bei einem anderen Anbieter bekommen dann nichts mehr.</p>';
        if ($btn) $h .= '<p style="margin:8px 0 0">' . $btn('mail_server', 'Mailserver einschalten', 'Öffentlichen Mailserver einschalten? Port 25 wird geöffnet; der MX-Eintrag muss auf diesen Server zeigen.', 'an') . '</p>';
        return $h . '</div>';
    }
    $svc = fn($x) => $x === null ? ['–', ''] : ($x ? ['● läuft', 'sv-ok'] : ['● aus', 'sv-bad']);
    [$pf, $pfc] = $svc($m['postfix'] ?? null); [$rs, $rsc] = $svc($m['rspamd'] ?? null);
    $sel = (string)($m['dkim_selector'] ?? ''); if (!preg_match('/^[a-z0-9-]{1,40}$/', $sel)) $sel = '?';
    $h .= $row('Adressen', '<code>name@' . e($dom) . '</code>')
        . $row('Postfix', $pf, $pfc) . $row('Spamfilter (rspamd)', $rs, $rsc)
        . $row('Virenscan (ClamAV)', !empty($m['virus']) ? 'an' : 'aus')
        . $row('Sperrlisten (Spamhaus)', !empty($m['rbl']) ? 'an' : 'aus')
        . $row('Ausgang', !empty($m['relay']) ? 'über das SMTP-Konto (Relay)' : 'direkt (Port 25)', !empty($m['relay']) ? '' : 'sv-ok')
        . $row('TLS-Zertifikat', !empty($m['tls']) ? 'mail.' . e($dom) : 'noch keins (nur unverschlüsselt)', !empty($m['tls']) ? 'sv-ok' : 'sv-warn')
        . $row('DKIM', !empty($m['dkim']) ? 'Selektor ' . e($sel) . ' (2048 Bit)' : 'kein Schlüssel', !empty($m['dkim']) ? 'sv-ok' : 'sv-bad');
    $q = $m['queue'] ?? null;
    $h .= $row('Warteschlange', is_int($q) ? e((string)$q) . ' Mail(s)' : '–', is_int($q) && $q > 50 ? 'sv-warn' : '');
    $l = is_array($m['last24'] ?? null) ? $m['last24'] : [];
    $n = fn($k) => isset($l[$k]) && is_int($l[$k]) ? (string)$l[$k] : '–';
    $h .= $row('Letzte 24 h (Postfix)', e($n('in')) . ' an, ' . e($n('out')) . ' raus, ' . e($n('rejected')) . ' abgewiesen, ' . e($n('bounced')) . ' unzustellbar');
    if ($stats) $h .= $row('Letzte 24 h (Postfächer)', e((string)(int)$stats['in']) . ' zugestellt, ' . e((string)(int)$stats['spam']) . ' als Spam markiert, ' . e((string)(int)$stats['sent']) . ' Empfänger angeschrieben');
    $dns = is_array($m['dns'] ?? null) ? $m['dns'] : [];
    $h .= '<div class="panel-title" style="margin-top:12px"><span>// DNS-Prüfung</span>' . (!empty($m['dns_time']) ? '<span class="muted small">' . e(date('d.m. H:i', (int)$m['dns_time'])) . '</span>' : '') . '</div>';
    foreach (MAIL_CARD_DNS as $k => $label) {
        $v = (string)($dns[$k] ?? '');
        $h .= $row($label, $v === 'ok' ? 'passt' : ($v === '' ? '–' : ($v === 'fehlt' ? 'fehlt' : 'stimmt nicht')), $v === 'ok' ? 'sv-ok' : ($v === '' ? '' : 'sv-bad'));
    }
    $h .= '<p class="muted small">Port 25 von außen lässt sich vom Server selbst nicht prüfen (z. B. mit einem externen SMTP-Test). Einträge: <code>ghostnode mail dns</code> · prüfen: <code>ghostnode mail check</code> · Ausgang testen: <code>ghostnode mail test-ausgang</code></p>';
    if ($btn) $h .= '<p style="margin:8px 0 0">' . $btn('mail_server', 'Mailserver ausschalten', 'Öffentlichen Mailserver ausschalten? Port 25 wird geschlossen, nur das interne Postfach bleibt. Mails von außen werden dann nicht mehr angenommen.', 'aus') . '</p>';
    return $h . '</div>';
}
