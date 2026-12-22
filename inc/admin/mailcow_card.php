<?php
/**
 * Zentrale → Mein Konto: Karte „✉️ Mail“ (9.6, Mailcow statt eigenem Mail-Stack). Zeigt den Stand des eigenen Postfachs, die Wege
 * dorthin (Webmail/Kalender/Kontakte in SOGo, Postfach-Einstellungen mit App-Passwörtern) und die Angaben für Mail-Programme inkl.
 * CalDAV/CardDAV. Der Link zur Mailcow-Verwaltung und der Stand des Abgleichs erscheinen NUR mit dem Recht mail.admin.
 * Ohne eingerichtetes Mailcow (/etc/ghostnode/mailcow.env fehlt) gibt es keine Karte. Enthält nie Geheimnisse.
 * Daten: inc/modules/mailcow.php (mcow_env, mcow_box, mcow_last_sync). Einrichten/Umschalten nur auf dem Server: ghostnode mailcow …
 */
require_once __DIR__ . '/../modules/mailcow.php';

/** Daten der Karte (ohne HTML, für Tests) – null = keine Karte */
function mcow_card_model(?array $u): ?array {
    if (!$u || !mcow_installed()) return null;
    $perms = (array)($u['permissions'] ?? []);
    $admin = in_array('mail.admin', $perms, true);
    $box = mcow_box((int)$u['id']);
    $state = $box ? (int)$box['state'] : -1;
    if (!$admin && $state < 0 && mcow_box_state($u) < 1) return null;   // weder Postfach noch Aussicht darauf noch Verwaltung
    $urls = mcow_urls();
    $addr = $box ? (string)$box['address'] : '';
    $live = mcow_active();
    return ['live' => $live, 'host' => mcow_host(), 'address' => $addr, 'state' => $state, 'admin' => $admin,
        'sogo' => $live && $state === 1 ? $urls['sogo'] : '', 'ui' => $live && $state === 1 ? $urls['ui'] : '', 'admin_url' => $admin ? $urls['admin'] : '',
        'shared' => $admin && mail_enabled() ? MCOW_ADMIN_BOX . '@' . mail_domain() : '', 'sync' => $admin ? mcow_last_sync() : [],
        'caldav' => $addr !== '' ? 'https://' . mcow_host() . '/SOGo/dav/' . $addr . '/Calendar/personal/' : '',
        'carddav' => $addr !== '' ? 'https://' . mcow_host() . '/SOGo/dav/' . $addr . '/Contacts/personal/' : ''];
}

function mcow_card_html(?array $u): string {
    $m = mcow_card_model($u);
    if (!$m) return '';
    $row = fn(string $k, string $v) => '<div class="mcw-k"><span>' . e($k) . '</span><b>' . $v . '</b></div>';
    $code = fn(string $s) => '<code data-no-i18n>' . e($s) . '</code>';
    $ext = fn(string $url, string $label, bool $gold = false) => '<a class="btn' . ($gold ? ' btn-gold' : '') . ' mcw-btn" href="' . e($url) . '" rel="noreferrer">' . e($label) . '</a>';
    $h = '<div class="panel mcw sz-m" id="mailcow"><style>'
        . '.mcw-k{display:flex;justify-content:space-between;gap:12px;font-size:.875rem;padding:3px 0}.mcw-k span{color:var(--text-muted,#8696ab)}.mcw-k b{font-weight:600;text-align:right;overflow-wrap:anywhere}'
        . '.mcw-acts{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0 4px}.mcw-btn{min-height:44px;display:inline-flex;align-items:center}'
        . '.mcw details{margin-top:10px}.mcw summary{cursor:pointer;min-height:28px;font-size:.875rem}.mcw li{font-size:.875rem;margin:4px 0;overflow-wrap:anywhere}'
        . '.mcw .sv-ok{color:var(--accent-green,#51e57e)}.mcw .sv-bad{color:#ff5c5c}.mcw .sv-warn{color:var(--accent-gold)}'   // wie Admin → Server; das Warm-Theme hat dafür eigene, kontrastgeprüfte Farben
        . '</style><div class="panel-title"><span>// ' . gn_img('ghostmail', 22) . ' GhostMail</span><span class="' . ($m['live'] ? 'sv-ok' : 'sv-warn') . '">' . ($m['live'] ? '● Mailcow aktiv' : '● Umstieg in Vorbereitung') . '</span></div>';
    $st = [1 => ['an', 'sv-ok'], 2 => ['nur Empfang – Anmeldung gesperrt (Recht fehlt)', 'sv-warn'], 0 => ['gesperrt', 'sv-bad'], -1 => ['wird angelegt (Abgleich alle 5 min)', 'sv-warn']][$m['state']];
    if ($m['address'] !== '') $h .= $row('Deine Adresse', $code($m['address']));
    $h .= $row('Postfach', '<span class="' . $st[1] . '">' . e($st[0]) . '</span>') . $row('Mailserver', $code($m['host']));
    if (!$m['live']) $h .= '<p class="muted small">Mailcow läuft noch neben dem bisherigen Mailserver. Bis zum Umschalten bleibt alles wie gewohnt (Postfach der Webseite, bisherige App-Passwörter).</p>';
    $acts = '';
    if ($m['sogo'] !== '') $acts .= $ext($m['sogo'], 'Webmail, Kalender & Kontakte öffnen', true) . $ext($m['ui'], 'Postfach-Einstellungen & App-Passwörter');
    $acts .= '<a class="btn mcw-btn" href="postfach.php">Zum Postfach</a>';
    if (function_exists('mrg_tab_visible') && mrg_tab_visible($u)) $acts .= '<a class="btn mcw-btn" href="me.php?tab=ghostmail">Eigene Adresse (GhostMail)</a>';
    if ($m['admin_url'] !== '') $acts .= $ext($m['admin_url'], 'Mailcow-Verwaltung');
    $h .= '<div class="mcw-acts">' . $acts . '</div>';
    if ($m['live'] && $m['state'] === 1) {
        $h .= '<details><summary>' . gn_img('admingeraete', 22) . ' Mail-Programm, Kalender und Kontakte einrichten</summary><ul>'
            . '<li>Benutzername: ' . $code($m['address']) . ' – Passwort: ein <b>App-Passwort</b> aus „Postfach-Einstellungen & App-Passwörter“ (nie das Passwort der Webseite).</li>'
            . '<li>Eingang (IMAP): ' . $code($m['host']) . ', Port ' . $code('993') . ', SSL/TLS · POP3: Port ' . $code('995') . ', SSL/TLS</li>'
            . '<li>Ausgang (SMTP): ' . $code($m['host']) . ', Port ' . $code('587') . ' (STARTTLS) oder ' . $code('465') . ' (SSL/TLS), mit Anmeldung</li>'
            . '<li>Filter (Sieve): Port ' . $code('4190') . ' · Thunderbird und Outlook finden die Werte automatisch, wenn du nur die Adresse eingibst.</li>'
            . '<li>Kalender (CalDAV): ' . $code($m['caldav']) . '</li>'
            . '<li>Kontakte (CardDAV): ' . $code($m['carddav']) . '</li>'
            . '<li>Handy (Exchange ActiveSync): Server ' . $code($m['host']) . ', Benutzername = Adresse, App-Passwort.</li>'
            . '</ul></details>';
    }
    if ($m['live'] && $m['state'] === 1 && in_array('mail.mcp', (array)($u['permissions'] ?? []), true)) {   // 📬 Claude-Konnektor (inc/modules/mcpconn_mail.php)
        require_once __DIR__ . '/../modules/mcpconn.php';
        $h .= '<details><summary>' . gn_img('konnektor', 22) . ' In Claude nutzen (Konnektor)</summary><ul>'
            . '<li>In Claude: Einstellungen → Konnektoren → „Eigenen Konnektor hinzufügen“, Adresse ' . $code(mcc_resource('mail')) . ', verbinden und hier mit Zwei-Faktor erlauben.</li>'
            . '<li>Claude liest und durchsucht nur dein eigenes Postfach (nie das Admin-Postfach) und legt höchstens Antwort-Entwürfe in „Drafts“ an – gesendet wird nie, du sendest selbst aus dem Webmail.</li>'
            . '<li>Trennen: Mein Profil → Datenschutz. <a href="api.php#claude-mail">Mehr</a></li></ul></details>';
    }
    if ($m['admin']) {
        $h .= '<details><summary>' . gn_img('moderation', 22) . ' Admin-Postfach</summary><ul>'
            . '<li>Gemeinsames Postfach ' . $code($m['shared']) . ' (auch admin@, mail@, postmaster@, abuse@ und DMARC-Berichte). Im Webmail und im Mail-Programm steht es unter „Shared“ bzw. „Geteilte Ordner“.</li>'
            . '<li>Antworten: als Absender die Adresse wählen, an die geschrieben wurde. System-Mails gehen als no-reply@ raus.</li>'
            . '<li>Zugriff hat jede Rolle mit dem Recht „mail.admin“ – der Abgleich setzt die Freigabe automatisch.</li>'
            . '<li>Profilbilder im Webmail: SOGo zeigt das GhostNode-Profilbild bei Postfächern dieser Seite (oben links und bei Absendern); gravatar.com wird nie angefragt. Bei Absendern mit großgeschriebener Adresse bleibt das Symbol. Ein-/Ausschalten auf dem Server: <code>ghostnode mailcow avatar an|aus</code>.</li></ul>';
        $s = $m['sync'];
        $h .= $s ? '<p class="muted small">Letzter Abgleich: ' . e(date('d.m.Y H:i', (int)$s['t'])) . ' · ' . (int)$s['boxes'] . ' Postfächer · ' . (!empty($s['ok']) ? '<span class="sv-ok">ok</span>' : '<span class="sv-bad">' . (int)$s['errors'] . ' Fehler</span>') . '</p>'
            : '<p class="muted small">Noch kein Abgleich gelaufen.</p>';
        $h .= '<p class="muted small">Einrichten, Umschalten und Zurückschalten nur auf dem Server: <code>ghostnode mailcow status</code></p></details>';
    }
    return $h . '</div>';
}
