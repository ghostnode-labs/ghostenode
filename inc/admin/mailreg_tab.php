<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → „✉️ GhostMail-Anträge“ (inc/modules/mailreg.php) und die Seite „Mein Bereich → GhostMail“ für Mitglieder.
 *  • Verwaltung (Recht mail.admin oder Besitzerin): offene Anträge genehmigen/ablehnen (Grund Pflicht), Fehler erneut versuchen, Postfächer sperren/entsperren.
 *  • Einstellungen (Besitzerin oder system.manage): Modus (Prüfung | automatisch), Domains, Postfächer je Konto, Speicher, Sende-Grenze, Mindestalter, 2FA-Pflicht.
 * Das Modul prüft das Recht bei JEDER Aktion noch einmal (nicht nur diese Maske). Enthält nie Geheimnisse (kein API-Schlüssel, keine Passwörter).
 * 4-Spalten-Raster (sz-*), Text ≥ 12px, Knöpfe ≥ 28px, keine Inline-Skripte.
 */
require_once __DIR__ . '/../modules/mailreg.php';

const MRG_ADMIN_TABS = ['mailreg' => ['✉️', 'GhostMail-Anträge', ['mail.admin']]];
const MRG_ADMIN_ACTIONS = ['mrg_approve' => 'mail.admin', 'mrg_reject' => 'mail.admin', 'mrg_retry' => 'mail.admin', 'mrg_lock' => 'mail.admin', 'mrg_unlock' => 'mail.admin', 'mrg_adopt' => 'mail.admin',
    'mrg_settings' => 'mail.admin'];   // mrg_settings: das Modul verlangt zusätzlich Besitzerin oder mail.admin + system.manage; mrg_adopt: Besitzerin oder RootAdmin

function admin_mrg_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    if (!isset(MRG_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $id = (int)($in['id'] ?? 0);
    switch ($act) {
        case 'mrg_approve':  return mrg_approve($me, $id, (string)($in['note'] ?? ''));
        case 'mrg_reject':   return mrg_reject($me, $id, (string)($in['note'] ?? ''));
        case 'mrg_retry':    return mrg_retry($me, $id);
        case 'mrg_adopt':    return mrg_adopt($me, $id, !empty($in['confirm']), (string)($in['created'] ?? ''));   // zweistufig: Bestätigung + bestätigte Anlagezeit
        case 'mrg_lock':     return mrg_lock($me, $id, true, (string)($in['note'] ?? ''));
        case 'mrg_unlock':   return mrg_lock($me, $id, false);
        case 'mrg_settings': return mrg_settings_save($me, $in);
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_mrg_view(?callable $domainStatus = null, ?int $adoptId = null, ?callable $transport = null): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $me = current_user() ?? [];
    $cfg = mrg_can_configure($me);
    $f = fn(string $act, int $id = 0) => '<form method="POST" action="admin.php?tab=mailreg" class="mrg-f"><input type="hidden" name="tab" value="mailreg"><input type="hidden" name="action" value="' . $act . '">'
        . ($id ? '<input type="hidden" name="id" value="' . $id . '">' : '');
    $d = fn(int $t) => $t > 0 ? date('d.m.Y H:i', $t) : '–';
    $who = fn(array $r) => ($r['username'] ?? '') !== '' ? '@' . $h($r['username']) . ' <small class="muted">#' . (int)$r['user_id'] . '</small>' : '<span class="muted">gelöschtes Konto #' . (int)$r['user_id'] . '</span>';
    echo '<style>.mrg-f{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:4px 0}.mrg-f input[type=text],.mrg-f input[type=number],.mrg-f select{min-height:32px;min-width:140px;flex:1}.mrg-f .btn{min-height:32px}'
        . '.mrg-row{padding:12px 0;border-bottom:1px solid var(--border-color)}.mrg-row:last-child{border-bottom:0}.mrg-acts{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-start;margin-top:6px}'
        . '.mrg-kv{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;margin:0;font-size:.875rem}.mrg-kv dt{color:var(--text-muted)}.mrg-kv dd{margin:0;overflow-wrap:anywhere}'
        . '.mrg-chip{display:inline-block;padding:2px 8px;border:1px solid var(--border-color);font-size:.75rem}.mrg-set label{font-size:.875rem;display:block;margin-top:6px}'
        . '@media (pointer:coarse){.mrg-f .btn,.mrg-f input,.mrg-f select{min-height:44px}}</style>';
    $cnt = mrg_counts();
    $ds = $domainStatus ? $domainStatus() : mrg_domain_status();
    echo '<div class="grid">';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('ghostmail', 22) . ' GhostMail-Anträge</span></div><dl class="mrg-kv">'
        . '<dt>Offen</dt><dd>' . (int)$cnt['offen'] . '</dd><dt>Fehler</dt><dd>' . (int)$cnt['fehler'] . '</dd><dt>Aktiv</dt><dd>' . (int)$cnt['aktiv'] . ' · ruhend ' . (int)$cnt['ruhend'] . ' · gesperrt ' . (int)$cnt['gesperrt'] . '</dd>'
        . '<dt>Modus</dt><dd><b>' . (mrg_mode() === 'auto' ? 'automatisch' : 'Verwaltung prüft') . '</b></dd><dt>Funktion</dt><dd>' . (mrg_enabled() ? '<span class="sv-ok">an</span>' : '<span class="sv-warn">aus (Mailcow nicht eingerichtet, keine Domain oder abgeschaltet)</span>') . '</dd></dl>'
        . '<p class="muted small">Genehmigen legt das Postfach in Mailcow an (zunächst ausgeschaltet, dann Sende-Grenze, dann an). Das Passwort legt die Person selbst fest – es wird nie angezeigt oder gespeichert. Zugang zu Mailcow bleibt auf dem Server (Schlüssel nur in mailcow.env).</p></div>';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Domains</span></div>';
    if (!$ds) echo '<p class="muted">Keine Domain eingestellt.</p>';
    foreach ($ds as $dom => $x) echo '<div class="mrg-row"><b data-no-i18n>' . $h($dom) . '</b> '
        . ($x['mailcow'] ? ($x['active'] ? '<span class="mrg-chip sv-ok">in Mailcow</span>' : '<span class="mrg-chip sv-warn">in Mailcow, aus</span>') : '<span class="mrg-chip sv-warn">noch nicht in Mailcow</span>')
        . ($x['dkim'] === true ? ' <span class="mrg-chip">DKIM da</span>' : ($x['dkim'] === false ? ' <span class="mrg-chip sv-warn">DKIM fehlt</span>' : '')) . '</div>';
    echo '<p class="muted small">Neue Domain auf dem Server einrichten: <code>ghostnode mailcow domain add &lt;domain&gt;</code> (zeigt den DKIM-Eintrag), DNS (MX, SPF, DKIM, DMARC) trägst du selbst ein. Erst danach genehmigen – ohne Domain in Mailcow schlägt das Anlegen fehl (Fehler, wiederholbar).</p></div>';
    $kf = mcow_zweit_konflikte(); $ls = mcow_last_sync(); $msgs = (array)($ls['msgs'] ?? []);
    if (mcow_all_domains() || $kf) {
        echo '<div class="panel sz-xl"><div class="panel-title"><span>// Zweite Adresse für alle (' . $h(implode(', ', mcow_all_domains()) ?: 'aus') . ') – ' . count($kf) . ' Konflikt(e)</span></div>';
        foreach ($msgs as $m) echo '<p class="sv-warn" data-no-i18n>' . $h($m) . '</p>';
        if (!$kf) echo '<p class="muted">Keine belegten Adressen.</p>';
        foreach ($kf as $k) echo '<div class="mrg-row"><b data-no-i18n>' . $h($k['a'] ?? '') . '</b> · ' . $who(['username' => (string)(user_load((int)($k['uid'] ?? 0))['username'] ?? ''), 'user_id' => (int)($k['uid'] ?? 0)]) . ' · ' . $h($k['g'] ?? '') . '</div>';
        echo '<p class="muted small">Belegte Adressen werden übersprungen – nichts wird umgebogen. Wer sie bekommen soll, klärst du von Hand in Mailcow.</p></div>';
    }
    if ($cfg) {
        echo '<div class="panel sz-l mrg-set"><div class="panel-title"><span>// Einstellungen</span></div>' . $f('mrg_settings')
            . '<label for="mrgMode">Modus</label><select id="mrgMode" name="mode"><option value="approval"' . (mrg_mode() === 'approval' ? ' selected' : '') . '>Verwaltung prüft (Vorgabe)</option><option value="auto"' . (mrg_mode() === 'auto' ? ' selected' : '') . '>Automatisch anlegen</option></select>'
            . '<label for="mrgDom">Domains (kommagetrennt; leer = Hauptdomain)</label><input type="text" id="mrgDom" name="domains" maxlength="400" value="' . $h(setting('mailreg_domains', '')) . '" data-no-i18n placeholder="ghostnode-labs.dev, spukpost.de">'
            . '<label for="mrgAll">Zusätzliche Domains für alle Konten (kommagetrennt; leer = aus)</label><input type="text" id="mrgAll" name="all_domains" maxlength="400" value="' . $h(setting('mailcow_all_domains', '')) . '" data-no-i18n>'
            . '<p class="muted small">Jedes Konto bekommt dort zusätzlich seinen Namen als zweite Adresse desselben Postfachs (spätestens nach dem nächsten Abgleich, alle 5 Minuten). Nur Domains, die es in Mailcow gibt. Leeren schaltet diese Adressen ab, gelöscht wird nichts.</p>'
            . '<label for="mrgPer">Postfächer je Konto</label><input type="number" id="mrgPer" name="per_account" min="1" max="5" value="' . mrg_per_account() . '">'
            . '<label for="mrgQ">Speicher je Postfach (MB)</label><input type="number" id="mrgQ" name="quota_mb" min="100" max="10240" value="' . mrg_quota_mb() . '">'
            . '<label for="mrgRl">Sende-Grenze (Mails je Stunde, 1 bis 1000)</label><input type="number" id="mrgRl" name="rl_per_hour" min="1" max="1000" value="' . mrg_rl_per_hour() . '">'
            . '<label for="mrgAge">Mindestalter des Kontos (Tage)</label><input type="number" id="mrgAge" name="min_age_days" min="0" max="3650" value="' . mrg_min_age_days() . '">'
            . '<label class="check" for="mrg2fa"><input type="checkbox" id="mrg2fa" name="require_2fa" value="1"' . (mrg_require_2fa() ? ' checked' : '') . '> Zwei-Faktor im Konto verlangen</label>'
            . '<label class="check" for="mrgOn"><input type="checkbox" id="mrgOn" name="enabled" value="1"' . (setting('mailreg_enabled', '1') !== '0' ? ' checked' : '') . '> Funktion eingeschaltet</label>'
            . '<div class="mrg-f"><button class="btn btn-gold">Speichern</button></div></form><p class="muted small">Einstellungen ändern darf nur die Besitzerin – oder wer „mail.admin“ UND „system.manage“ hat. Eine geänderte Sende-Grenze setzt die Aufgabe bei allen aktiven Postfächern neu (und ohnehin einmal am Tag).</p></div>';
    }
    $adoptId = $adoptId ?? (int)($_GET['adopt'] ?? 0);
    $canAdopt = mrg_can_adopt($me);
    if ($adoptId > 0 && $canAdopt && ($ar = mrg_get($adoptId)) && ($pf = mrg_adopt_proof($ar, $transport)) !== null) {   // Schritt 2: Bestätigung mit Adresse, Mailcow-Name, Anlagezeit
        echo '<div class="panel sz-xl" id="mrgAdopt"><div class="panel-title"><span>// Vorhandenes Postfach übernehmen – bitte prüfen</span></div><dl class="mrg-kv">'
            . '<dt>Adresse</dt><dd data-no-i18n><b>' . $h($pf['address']) . '</b></dd><dt>Konto</dt><dd>' . $who(['username' => (string)(user_load((int)$ar['user_id'])['username'] ?? ''), 'user_id' => (int)$ar['user_id']]) . '</dd>'
            . '<dt>Name in Mailcow</dt><dd data-no-i18n>' . $h($pf['name']) . '</dd><dt>In Mailcow angelegt</dt><dd data-no-i18n>' . $h($pf['created']) . ' (' . $h($d($pf['created_ts'])) . ')</dd>'
            . '<dt>Genehmigt</dt><dd>' . $h($d($pf['decided_at'])) . '</dd></dl>'
            . '<p class="muted small">Das Postfach wurde nach der Genehmigung angelegt und trägt den Namen dieses Kontos – vermutlich hat das Anlegen geklappt, die Antwort kam aber nicht an. Beim Übernehmen wird das bisherige Passwort sofort ersetzt, das Postfach bekommt die Sende-Grenze und gehört danach diesem Konto. Passt etwas nicht, nicht übernehmen, sondern in Mailcow von Hand klären.</p>'
            . $f('mrg_adopt', $adoptId) . '<input type="hidden" name="created" value="' . $h($pf['created']) . '" data-no-i18n>'
            . '<label class="check" for="mrgAdoptOk"><input type="checkbox" id="mrgAdoptOk" name="confirm" value="1" required> Adresse, Name und Anlagezeit geprüft – übernehmen</label>'
            . '<button class="btn btn-danger">Postfach übernehmen</button></form>'
            . '<form method="GET" action="admin.php" class="mrg-f"><input type="hidden" name="tab" value="mailreg"><button class="btn">Abbrechen</button></form></div>';
    }
    $open = mrg_list(['offen', 'fehler']);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Offene Anträge und Fehler (' . count($open) . ')</span></div>';
    if (!$open) echo '<p class="muted">Nichts offen.</p>';
    foreach ($open as $r) {
        $id = (int)$r['id'];
        echo '<div class="mrg-row"><div><b data-no-i18n>' . $h($r['address']) . '</b> · ' . $who($r) . ' · ' . $h($d((int)$r['created'])) . ' <span class="mrg-chip">' . ($r['status'] === 'fehler' ? 'Fehler' : 'offen') . '</span>'
            . ((int)($r['active'] ?? 1) ? '' : ' <span class="mrg-chip">Konto inaktiv</span>') . ' <span class="mrg-chip">' . (int)$r['quota_mb'] . ' MB</span></div>';
        if ($r['status'] === 'fehler') echo '<div class="muted small" data-no-i18n>Letzter Fehler (' . (int)$r['tries'] . '×): ' . $h($r['last_err']) . '</div>';
        echo '<div class="mrg-acts">';
        $stuck = $r['status'] === 'offen' && (int)$r['decided_by'] !== 0;   // genehmigt, Anlegen nicht fertig geworden
        if ($stuck) echo '<div class="muted small">Genehmigt, das Anlegen in Mailcow wurde aber nicht abgeschlossen – die Aufgabe holt es nach, oder „Erneut versuchen“.</div>';
        if ($r['status'] === 'offen' && !$stuck) echo $f('mrg_approve', $id) . '<input type="text" name="note" maxlength="' . MRG_NOTE_MAX . '" placeholder="Hinweis (optional)" aria-label="Hinweis an die Person (optional)"><button class="btn btn-gold">✓ Genehmigen</button></form>'
            . $f('mrg_reject', $id) . '<input type="text" name="note" required minlength="3" maxlength="' . MRG_NOTE_MAX . '" placeholder="Grund (sieht die Person)" aria-label="Grund der Ablehnung"><button class="btn btn-danger">✕ Ablehnen</button></form>';
        else {
            echo $f('mrg_retry', $id) . '<button class="btn btn-gold">↻ Erneut versuchen</button></form>';
            if ($canAdopt && mrg_adopt_proof($r, $transport) !== null) echo '<form method="GET" action="admin.php#mrgAdopt" class="mrg-f"><input type="hidden" name="tab" value="mailreg"><input type="hidden" name="adopt" value="' . $id . '"><button class="btn" title="Nur Besitzerin/RootAdmin: das Postfach wurde nach der Genehmigung in Mailcow angelegt und trägt den Namen des Kontos.">Vorhandenes Postfach übernehmen …</button></form>';   // Schritt 1: nur Ansicht (GET), übernommen wird erst nach Bestätigung
            echo $f('mrg_reject', $id) . '<input type="text" name="note" required minlength="3" maxlength="' . MRG_NOTE_MAX . '" placeholder="Grund (sieht die Person)" aria-label="Grund der Ablehnung"><button class="btn btn-danger">✕ Ablehnen</button></form>';
        }
        echo '</div></div>';
    }
    echo '</div>';
    $act = mrg_list(['aktiv', 'ruhend', 'gesperrt']);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Postfächer (' . count($act) . ')</span></div>';
    if (!$act) echo '<p class="muted">Noch keine Postfächer.</p>';
    foreach ($act as $r) {
        $id = (int)$r['id'];
        echo '<div class="mrg-row"><div><b data-no-i18n>' . $h($r['address']) . '</b> · ' . $who($r) . ' · seit ' . $h($d((int)$r['decided_at'] ?: (int)$r['created'])) . ' <span class="mrg-chip">' . $h(['aktiv' => 'aktiv', 'ruhend' => 'ruhend (Konto gilt nicht)', 'gesperrt' => 'gesperrt'][$r['status']]) . '</span>'
            . ((int)$r['pw_set'] > 0 ? ' <span class="mrg-chip">Passwort gesetzt</span>' : ' <span class="mrg-chip">Passwort noch nicht gesetzt</span>') . '</div>';
        if ((string)$r['note'] !== '') echo '<div class="muted small" data-no-i18n>' . $h($r['note']) . '</div>';
        echo '<div class="mrg-acts">';
        if ($r['status'] === 'gesperrt') echo $f('mrg_unlock', $id) . '<button class="btn">Entsperren</button></form>';
        else echo $f('mrg_lock', $id) . '<input type="text" name="note" required minlength="3" maxlength="' . MRG_NOTE_MAX . '" placeholder="Grund (sieht die Person)" aria-label="Grund für die Sperre"><button class="btn btn-danger">Sperren</button></form>';
        echo '</div></div>';
    }
    echo '<p class="muted small">Sperren schaltet das Postfach in Mailcow aus – gelöscht wird nie etwas (Löschen nur von Hand in Mailcow).</p></div>';
    $no = mrg_list(['abgelehnt', 'storniert'], 50);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Abgelehnt / zurückgezogen (' . count($no) . ')</span></div>';
    if (!$no) echo '<p class="muted">Nichts.</p>';
    foreach ($no as $r) echo '<div class="mrg-row"><b data-no-i18n>' . $h($r['address']) . '</b> · ' . $who($r) . ' · ' . $h($d((int)$r['updated'])) . ' <span class="mrg-chip">' . ($r['status'] === 'abgelehnt' ? 'abgelehnt' : 'zurückgezogen') . '</span>'
        . ((string)$r['note'] !== '' ? '<div class="muted small" data-no-i18n>' . $h($r['note']) . '</div>' : '') . '</div>';
    echo '</div></div>';
}

/** „Mein Bereich → GhostMail“ als HTML (Karten im me.php-Stil; Formulare mit CSRF-Feld über csrf_inject, keine Inline-Skripte) */
function mrg_me_html(array $u, ?string $msg = null, string $wunschDomain = ''): string {   // $wunschDomain: Vorauswahl (Mail-Startseite), zählt nur, wenn freigegeben
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $p = mrg_profile($u);
    $code = fn(string $s) => '<code data-no-i18n>' . $e($s) . '</code>';
    $o = '<style>.mrg-me .mrg-chip{display:inline-block;padding:2px 8px;border:1px solid var(--border-color);font-size:.75rem}.mrg-me li{font-size:.875rem;margin:4px 0;overflow-wrap:anywhere}'
        . '.mrg-me .mrg-acts{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}.mrg-me .mrg-acts .btn{min-height:44px;display:inline-flex;align-items:center}</style><div class="mrg-me">';
    $o .= '<div class="me-card"><h3>' . gn_img('ghostmail', 22) . ' GhostMail – eigene Adresse</h3><p class="muted">Zusätzlich zu deiner automatischen Adresse kannst du ein Postfach mit selbst gewähltem Namen beantragen'
        . ($p['mode'] === 'auto' ? ' – es wird sofort angelegt.' : ' – die Verwaltung prüft den Antrag und du bekommst die Entscheidung als Nachricht in dein Postfach.')
        . ' Speicher ' . (int)$p['quota_mb'] . ' MB' . ($p['rl'] > 0 ? ', höchstens ' . (int)$p['rl'] . ' gesendete Mails pro Stunde' : '') . '.</p></div>';
    // Beide Adressen des automatischen Postfachs (Zusatz-Domains für alle)
    if ($zw = mcow_zweit_for($u)) {
        $o .= '<div class="me-card"><h3>' . gn_img('postfach', 22) . ' Deine Adressen – ein Postfach, ' . (count($zw) + 1) . ' Adressen</h3><ul><li>' . $code(inbox_user_address($u)) . '</li>';
        foreach ($zw as $a => $bereit) $o .= '<li>' . $code($a) . ($bereit ? '' : ' <span class="muted">– als Absender noch nicht wählbar (neue Adressen sind nach wenigen Minuten aktiv)</span>') . '</li>';
        $o .= '</ul><p class="muted">' . (mcow_box_state(user_load((int)$u['id'])) === 1
            ? 'Anmeldung im Webmail mit „Mit GhostID anmelden“; beide Adressen sind dort als Absender wählbar.'
            : (in_array(true, $zw, true) || mcow_box((int)$u['id']) ? 'Empfangen geht schon.' : 'Dein Postfach wird gerade eingerichtet (wenige Minuten).') . ' Fürs Anmelden im Webmail und zum Senden schaltet dich die Verwaltung frei.') . '</p>';
        if ($p['host'] !== '') $o .= '<p class="muted">Mail-Programm: Benutzername ' . $code(inbox_user_address($u)) . ' mit einem App-Passwort aus den <a href="' . $e($p['urls']['ui']) . '" rel="noreferrer">Postfach-Einstellungen</a> · IMAP ' . $code($p['host']) . ' Port ' . $code('993') . ' (SSL/TLS) · SMTP Port ' . $code('587') . ' (STARTTLS) oder ' . $code('465') . '.</p>';
        $o .= '</div>';
    }
    foreach ($p['rows'] as $r) {
        $st = (string)$r['status'];
        $o .= '<div class="me-card"><h3>' . $code((string)$r['address']) . ' <span class="mrg-chip">' . $e(['offen' => 'wird geprüft', 'aktiv' => 'aktiv', 'fehler' => 'wird eingerichtet', 'ruhend' => 'ruhend', 'gesperrt' => 'gesperrt', 'abgelehnt' => 'abgelehnt', 'storniert' => 'zurückgezogen'][$st] ?? $st) . '</span></h3>';
        if ($st === 'offen') $o .= '<p class="muted">Gestellt am ' . $e(date('d.m.Y', (int)$r['created'])) . '.</p><form method="POST" class="me-row"><input type="hidden" name="tab" value="ghostmail"><input type="hidden" name="action" value="mrg_cancel"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn btn-sm">Antrag zurückziehen</button></form>';
        elseif ($st === 'fehler') $o .= '<p class="muted">Die Verwaltung bzw. die Aufgabe richtet das Postfach in Kürze ein – du bekommst eine Nachricht, sobald es bereit ist.</p><form method="POST" class="me-row"><input type="hidden" name="tab" value="ghostmail"><input type="hidden" name="action" value="mrg_cancel"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn btn-sm">Antrag zurückziehen</button></form>';
        elseif ($st === 'ruhend') $o .= '<p class="bad">Dein Konto gilt gerade nicht (gesperrt, gebannt oder abgelaufen) – das Postfach ist ausgeschaltet und kommt von selbst zurück.</p>';
        elseif ($st === 'gesperrt') $o .= '<p class="bad">Das Postfach wurde gesperrt' . ((string)$r['note'] !== '' ? ': ' . $e($r['note']) : '.') . '</p>';
        elseif ($st === 'abgelehnt') $o .= '<p class="bad">Abgelehnt' . ((string)$r['note'] !== '' ? ': ' . $e($r['note']) : '.') . '</p>';
        elseif ($st === 'aktiv') {
            $o .= '<p class="ok">✓ Bereit.' . ((int)$r['pw_set'] > 0 ? '' : ' <b>Lege jetzt dein Passwort fest</b> – vorher kann sich niemand anmelden.') . '</p>';
            $o .= '<div class="mrg-acts">' . ($p['urls']['sogo'] !== '' ? '<a class="btn btn-gold" href="' . $e($p['urls']['sogo']) . '" rel="noreferrer">Webmail, Kalender &amp; Kontakte öffnen</a>' : '')
                . ($p['urls']['ui'] !== '' ? '<a class="btn" href="' . $e($p['urls']['ui']) . '" rel="noreferrer">Postfach-Einstellungen &amp; App-Passwörter</a>' : '') . '</div>';
            $o .= '<form method="POST" class="me-card" autocomplete="off"><input type="hidden" name="tab" value="ghostmail"><input type="hidden" name="action" value="mrg_password"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><h3>' . gn_img('passwort', 22) . ' Passwort ' . ((int)$r['pw_set'] > 0 ? 'ändern' : 'festlegen') . '</h3>';
            if (($p['need_2fa'] || $p['has_2fa']) && !$p['session_2fa']) $o .= '<p class="bad">Zum Setzen des Passworts musst du mit Zwei-Faktor angemeldet sein – bitte neu anmelden.</p>';
            $o .= '<div class="me-row"><label for="mrgPw' . (int)$r['id'] . '">Neues Passwort (mindestens ' . MRG_PW_MIN . ' Zeichen)</label><input type="password" id="mrgPw' . (int)$r['id'] . '" name="pw" minlength="' . MRG_PW_MIN . '" maxlength="' . MRG_PW_MAX . '" required autocomplete="new-password"></div>'
                . '<div class="me-row"><label for="mrgPw2' . (int)$r['id'] . '">Noch einmal</label><input type="password" id="mrgPw2' . (int)$r['id'] . '" name="pw2" minlength="' . MRG_PW_MIN . '" maxlength="' . MRG_PW_MAX . '" required autocomplete="new-password"></div>'
                . '<p class="muted">Das Passwort geht einmal an den Mailserver und wird bei GhostNode nirgends gespeichert oder protokolliert. Für Mail-Programme und Handy kannst du in den Postfach-Einstellungen zusätzlich App-Passwörter anlegen.</p>'
                . '<div class="me-row"><button class="btn btn-gold">Passwort speichern</button></div></form>';
            if ($p['host'] !== '') $o .= '<details open><summary>' . gn_img('admingeraete', 22) . ' Mail-Programm einrichten</summary><ul>'
                . '<li>Benutzername: ' . $code((string)$r['address']) . ' · Passwort: das oben festgelegte (oder ein App-Passwort)</li>'
                . '<li>Eingang (IMAP): ' . $code($p['host']) . ', Port ' . $code('993') . ', SSL/TLS · POP3: Port ' . $code('995') . ', SSL/TLS</li>'
                . '<li>Ausgang (SMTP): ' . $code($p['host']) . ', Port ' . $code('587') . ' (STARTTLS) oder ' . $code('465') . ' (SSL/TLS), mit Anmeldung</li>'
                . '<li>Thunderbird und Outlook finden die Werte automatisch, wenn du nur die Adresse eingibst.</li></ul></details>';
        }
        $o .= '</div>';
    }
    if ($p['can_request']) {
        if ($p['block']) $o .= '<div class="me-card"><p class="bad">' . $e($p['block']) . '</p></div>';
        else {
            $o .= '<form method="POST" class="me-card"><input type="hidden" name="tab" value="ghostmail"><input type="hidden" name="action" value="mrg_request"><h3>' . gn_img('ghostpad', 22) . ' Postfach beantragen</h3>'
                . '<div class="me-row"><label for="mrgName">Name vor dem @ (' . MRG_LOCAL_MIN . '–' . MRG_LOCAL_MAX . ' Zeichen: a–z, 0–9, . _ -)</label><input type="text" id="mrgName" name="name" minlength="' . MRG_LOCAL_MIN . '" maxlength="' . MRG_LOCAL_MAX . '" required autocomplete="off" autocapitalize="none" spellcheck="false" pattern="[a-z0-9]+([._-][a-z0-9]+)*" data-no-i18n></div>'
                . '<div class="me-row"><label for="mrgDomain">Domain</label><select id="mrgDomain" name="domain">';
            foreach ($p['domains'] as $d) $o .= '<option value="' . $e($d) . '"' . ($d === strtolower($wunschDomain) ? ' selected' : '') . ' data-no-i18n>@' . $e($d) . '</option>';
            $o .= '</select></div><p class="muted">Reservierte Namen (admin, support, info, team …), Namen anderer Konten und teamähnliche Namen sind nicht möglich.</p><p class="muted">Regeln:</p><ul class="muted">';
            foreach (MRG_RULES as $x) $o .= '<li>' . $e($x) . '</li>';
            $o .= '</ul><div class="me-row"><label class="check mrg-nomin" for="mrgRules"><input type="checkbox" id="mrgRules" name="rules" value="1" required> Ich habe die Regeln gelesen und bestätige sie.</label></div>'
                . '<div class="me-row"><button class="btn btn-gold">Antrag senden</button></div></form>';
        }
    } elseif (!$p['enabled'] && !$p['rows']) $o .= '<div class="me-card"><p class="muted">GhostMail-Postfächer sind gerade nicht verfügbar.</p></div>';
    elseif ($p['at_limit']) $o .= '<div class="me-card"><p class="muted">Du hast die Höchstzahl an Postfächern erreicht.</p></div>';
    return $o . '</div>';
}
