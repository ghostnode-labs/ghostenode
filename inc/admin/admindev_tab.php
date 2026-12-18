<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → „📱 Admin-Geräte“ (System & Sicherheit, Recht admin.access): Geräteschlüssel der GhostNode Admin-App (Handy + Uhr).
 * Jede Person mit Admin-Recht sieht und sperrt ihre eigenen Geräte. Nur RootAdmins stellen neue aus (auch für andere Admins) –
 * dabei werden Passwort + 2FA erneut abgefragt (sv_stepup, gilt 5 Minuten) – und sehen/sperren alle Geräte (außer denen der Besitzerin).
 * Logik und Schutz: inc/modules/admindev.php. QR-Code zeichnet assets/js/qr.js (data-qr, ohne externe Bibliothek).
 */
require_once __DIR__ . '/../modules/admindev.php';

const ADMDEV_ADMIN_TABS = ['admindev' => ['📱', 'Admin-Geräte', 'admin.access']];
const ADMDEV_ADMIN_ACTIONS = ['adm_issue' => 'admin.access', 'adm_revoke' => 'admin.access'];

function admin_admindev_post(string $act, array $in): string {
    $me = current_user();
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    try {
        if ($act === 'adm_revoke') return adm_revoke($me, (string)($in['device'] ?? ''), (string)($in['why'] ?? ''))['message'];
        if ($act === 'adm_issue') {
            if (!adm_is_superuser($me)) throw new InvalidArgumentException('Nur RootAdmins dürfen Admin-Geräte ausstellen – deine eigenen Geräte siehst und sperrst du hier.');
            if (!sv_stepup_ok($me, 'admingeraete')) sv_stepup($me, (string)($in['password'] ?? ''), (string)($in['code'] ?? ''), !empty($in['wa_ok']), 'admingeraete');   // 2FA erneut (wirft bei Fehler) – 🛡 #115: eigenes GhostVPN-Gerät ersetzt den Code
            $uid = ban_resolve_user((string)($in['who'] ?? ''));
            if ($uid <= 0) throw new InvalidArgumentException('Konto nicht gefunden.');
            $r = adm_issue($me, $uid, ['name' => (string)($in['name'] ?? ''), 'kind' => (string)($in['kind'] ?? 'phone'), 'scopes' => array_keys(array_filter((array)($in['scopes'] ?? []))),
                'days' => (int)($in['days'] ?? ADM_DAYS_DEFAULT), 'watch_dangerous' => !empty($in['watch_dangerous'])]);
            $_SESSION['adm_new'] = ['shown' => $r['shown'], 'uri' => $r['uri'], 'until' => $r['pair_expires'], 'device' => (string)$r['device']['pub_id'], 'uid' => (int)$me['id']];
            return 'Gerät ausgestellt – Einmal-Code unten (10 Minuten gültig).';
        }
    } catch (AdmError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_admindev_view(): void {
    $me = current_user();
    if (!$me) return;
    $su = adm_is_superuser($me);
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $dt = fn($t) => (int)$t > 0 ? date('d.m.Y H:i', (int)$t) : '–';
    $form = fn(string $act) => '<form method="POST" action="admin.php?tab=admindev" class="ad-f"><input type="hidden" name="tab" value="admindev"><input type="hidden" name="action" value="' . $h($act) . '">';
    echo '<style>.ad-f{display:flex;flex-direction:column;gap:10px;margin:0}.ad-f label{display:flex;flex-direction:column;gap:4px;font-size:.85rem;color:var(--text-muted)}'
        . '.ad-f input:not([type=checkbox]),.ad-f select{min-height:36px;box-sizing:border-box;width:100%}.ad-f .btn{min-height:36px}.ad-row{display:flex;flex-wrap:wrap;gap:10px}.ad-row>*{flex:1 1 160px}'
        . '.ad-f label.ad-cb{flex-direction:row;align-items:center;gap:8px;color:var(--text-main,inherit);min-height:28px}.ad-f fieldset{border:1px solid var(--border-color);border-radius:8px;padding:8px 12px;margin:0}'
        . '.ad-f legend{font-size:.85rem;color:var(--text-muted);padding:0 4px}.ad-tbl{width:100%;border-collapse:collapse;font-size:.88rem}.ad-tbl th,.ad-tbl td{text-align:left;padding:8px 6px;border-bottom:1px solid var(--border-color);vertical-align:top}'
        . '.ad-tbl th{color:var(--text-muted);font-weight:600}.ad-scroll{overflow-x:auto}.ad-st{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}'
        . '.ad-st.aktiv{color:var(--accent-green,#50fa7b)}.ad-st.wartet{color:var(--accent-gold)}.ad-st.gesperrt,.ad-st.abgelaufen{color:var(--text-muted)}.ad-inline{display:flex;gap:6px;flex-wrap:wrap;margin:0}'
        . '.ad-code{font-family:var(--font-mono,monospace);font-size:1.6rem;letter-spacing:.08em;margin:6px 0}.ad-qr{display:flex;flex-wrap:wrap;gap:16px;align-items:center}.ad-qr canvas{background:#fff;padding:8px;border-radius:8px;max-width:100%}'
        . '@media (pointer:coarse){.ad-f input:not([type=checkbox]),.ad-f select,.ad-f .btn,.ad-inline .btn,.ad-f label.ad-cb{min-height:44px}}</style>';
    echo '<div class="grid">';
    // frisch ausgestellter Code (einmal anzeigen, nur für die ausstellende Person, solange gültig)
    $new = $_SESSION['adm_new'] ?? null;
    unset($_SESSION['adm_new']);
    if (is_array($new) && (int)($new['uid'] ?? 0) === (int)$me['id'] && (int)$new['until'] > time()) {
        echo '<div class="panel sz-xl" role="status"><div class="panel-title"><span>// Einmal-Code für die Admin-App</span></div><div class="ad-qr">'
            . '<canvas width="220" height="220" data-qr="' . $h($new['uri']) . '" role="img" aria-label="QR-Code zum Anmelden der Admin-App"></canvas><div>'
            . '<p>In der Admin-App „Gerät anmelden“ wählen und den QR-Code scannen oder den Code eintippen:</p><p class="ad-code">' . $h($new['shown']) . '</p>'
            . '<p class="muted small">Gültig bis ' . $h(date('H:i', (int)$new['until'])) . ' Uhr (10 Minuten), nur einmal verwendbar. Der Code wird nur jetzt angezeigt. Gerät: <code>' . $h($new['device']) . '</code></p>'
            . '</div></div></div>';
    }
    $table = function (array $list, bool $owner) use ($h, $dt, $form, $me): string {
        if (!$list) return '<p class="muted">Noch keine Geräte.</p>';
        $o = '<div class="ad-scroll"><table class="ad-tbl"><thead><tr><th scope="col">Gerät</th>' . ($owner ? '<th scope="col">Person</th>' : '') . '<th scope="col">Freigaben</th><th scope="col">Zustand</th>'
            . '<th scope="col">Zuletzt benutzt</th><th scope="col">Gültig bis</th><th scope="col">Aktion</th></tr></thead><tbody>';
        $ownerId = adm_owner_id();
        foreach ($list as $d) {
            $st = adm_device_state($d);
            $mayRevoke = (int)$d['revoked'] === 0 && ((int)$d['user_id'] === (int)$me['id'] || (adm_is_superuser($me) && (int)$d['user_id'] !== $ownerId));
            $o .= '<tr><td>' . ($d['kind'] === 'watch' ? '⌚ ' : '📱 ') . $h($d['name']) . '<br><code class="small">' . $h($d['pub_id']) . '</code></td>'
                . ($owner ? '<td>@' . $h($d['owner_name'] ?? '?') . '</td>' : '')
                . '<td>' . $h(adm_scopes_label(adm_scopes_parse((string)$d['scopes']))) . '</td>'
                . '<td><span class="ad-st ' . $h($st) . '">' . $h(ucfirst($st)) . '</span>' . ($d['revoke_reason'] !== '' ? '<br><span class="muted small">' . $h($d['revoke_reason']) . '</span>' : '') . '</td>'
                . '<td>' . $h($dt($d['last_used'])) . '</td><td>' . $h($dt($d['expires'])) . '</td><td>'
                . ($mayRevoke ? $form('adm_revoke') . '<input type="hidden" name="device" value="' . $h($d['pub_id']) . '"><button class="btn btn-sm btn-danger" aria-label="Gerät „' . $h($d['name']) . '“ sperren">Gerät sperren</button></form>' : '')
                . '</td></tr>';
        }
        return $o . '</tbody></table></div>';
    };
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Meine Admin-Geräte</span></div>' . $table(adm_devices((int)$me['id']), false)
        . '<p class="muted small">Uhr oder Handy verloren? Hier sofort sperren – auch aus der Handy-App. Ein Bann oder der Entzug des Admin-Rechts sperrt alle Geräte automatisch.</p></div>';
    if ($su) {
        $scopes = '';
        foreach (ADM_SCOPES as $k => $l) $scopes .= '<label class="ad-cb"><input type="checkbox" name="scopes[' . $h($k) . ']" value="1"> ' . $h($l) . '</label>';
        echo '<div class="panel sz-m"><div class="panel-title"><span>// Gerät hinzufügen</span></div>' . $form('adm_issue')
            . '<div class="ad-row"><label>Konto (Admin)<input type="text" name="who" required placeholder="Benutzername oder #Nummer" autocomplete="off"></label>'
            . '<label>Gerätename<input type="text" name="name" maxlength="60" placeholder="z. B. Pixel Watch"></label></div>'
            . '<div class="ad-row"><label>Art<select name="kind"><option value="phone">Handy</option><option value="watch">Uhr</option></select></label>'
            . '<label>Gültig (Tage)<input type="number" name="days" min="1" max="' . ADM_DAYS_MAX . '" value="' . ADM_DAYS_DEFAULT . '"></label></div>'
            . '<fieldset><legend>Freigaben (leer = Vorgabe: Uhr ansehen + Panik + Bestätigen · Handy alles, begrenzt durch die Rechte der Person)</legend>' . $scopes
            . '<label class="ad-cb"><input type="checkbox" name="watch_dangerous" value="1"> Uhr darf gefährliche Aktionen (nur mit Freigabe „Gefährliche Aktionen“)</label></fieldset>'
            . (sv_stepup_ok($me, 'admingeraete') ? '<p class="muted small">✓ Bestätigt (gilt noch einige Minuten).</p>' : '<div><p class="muted small">Zur Sicherheit Passwort und 2FA erneut bestätigen:</p><div class="ad-inline">' . sv_stepup_fields($me, 'admingeraete') . '</div></div>')
            . '<button class="btn btn-gold">📱 Gerät ausstellen</button></form>'
            . '<p class="muted small">Auch auf dem Server: <code>ghostnode admin-geraet neu</code>. Die App erzeugt ihren Schlüssel selbst – die Webseite sieht nie den privaten Teil.</p></div>';
        echo '<div class="panel sz-xl"><div class="panel-title"><span>// Alle Admin-Geräte</span></div>' . $table(adm_devices(0), true) . '</div>';
    } else {
        echo '<div class="panel sz-m"><div class="panel-title"><span>// Neues Gerät</span></div><p>Neue Admin-Geräte stellen nur RootAdmins aus. Bitte eine Person mit RootAdmin-Recht fragen.</p></div>';
    }
    echo '</div>';
}
