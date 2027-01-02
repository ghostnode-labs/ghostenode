<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → GhostSky: Konten des eigenen Bluesky-Servers (Root-Script „ghostnode sky konto …“, server/module/90-sky.sh).
 * Zugang wie bei „Dienste“: nur RootAdmin und die Besitzerin (dst_allowed), Anmeldung mit 2FA (sv_stepup_ok), nie in „Ansicht als Rolle“, nie aus
 * der Admin-App, nie mit Server-Code oder Fremd-Freigabe.
 * Weg: Formular (CSRF über guard_post) → admin_gsky_post baut den Auftrag → sv_request('ghostsky', …) (Audit) → Root-Agent prüft dieselbe Liste
 * (Block „gn-ghostsky-agent“: sky_parse) → Root-Script (prüft ein drittes Mal, Werte einzeln, nie durch eine Shell).
 * Passwörter gehen nie über das Web: anlegen und zurücksetzen laufen über die Zurücksetzen-Mail des Dienstes. Löschen gibt es nur in der Konsole.
 * Die E-Mail-Adresse steht nie im Auftrag – nur ein Abholschein (inc/modules/ghostsky.php).
 */
require_once __DIR__ . '/../modules/ghostsky.php';
require_once __DIR__ . '/sky_sicherung_card.php';   // Bluesky-Sicherung der Besitzerin (Karte nur für ihr Konto)

const GSKY_ADMIN_TABS = ['ghostsky' => ['🌤', 'GhostSky', 'system.manage']];
const GSKY_ADMIN_ACTIONS = ['gsky_do' => 'system.manage'];
const SV_GSKY_ACTIONS = ['ghostsky'];
const GSKY_NEW_RX = '/^(?!.*--)[a-z0-9][a-z0-9-]{1,16}[a-z0-9]$/D';
const GSKY_OLD_RX = '/^[a-z0-9][a-z0-9-]{1,16}[a-z0-9]$/D';
const GSKY_HANDLE_RX = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D';

/** dieselbe Prüfung wie der Tab „Dienste“ (RootAdmin oder Besitzerin, nie in der Vorschau) */
function gsky_allowed(?array $me): bool {
    if (!function_exists('dst_allowed')) require_once __DIR__ . '/dienste_tab.php';
    return dst_allowed($me);
}
function gsky_tab_visible(?array $me = null): bool { return gsky_allowed($me ?? current_user()); }

function gsky_new_ok(string $v): bool { return (bool)preg_match(GSKY_NEW_RX, $v); }
function gsky_handle_ok(string $v): bool { return strlen($v) <= 253 && (bool)preg_match(GSKY_HANDLE_RX, $v); }
/** vorhandenes Konto: eigener Name oder ganzer fremder Handle */
function gsky_k_ok(string $v): bool { return (bool)preg_match(GSKY_OLD_RX, $v) || gsky_handle_ok($v); }

/**
 * Auftrag → [Befehl, Werte, Art] oder null. Art: lesen | aendern | su. Gleiche Regeln: sky_parse im Agent.
 *   liste | anlegen NAME TICKET [reserviert] | sperren K | entsperren K ja | abmelden K ja | passwort K | name K HANDLE ja [reserviert]
 */
function gsky_parse(string $arg): ?array {
    if ($arg === '' || strlen($arg) > 600 || $arg !== trim($arg) || str_contains($arg, '  ') || !preg_match('/^[a-z0-9. -]+$/D', $arg)) return null;
    $v = explode(' ', $arg); $cmd = array_shift($v); $n = count($v);
    if ($cmd === 'liste' && !$n) return [$cmd, $v, 'lesen'];
    if ($cmd === 'anlegen' && ($n === 2 || $n === 3) && gsky_new_ok($v[0]) && preg_match('/^[0-9a-f]{32}$/D', $v[1]) && ($n === 2 || $v[2] === 'reserviert')) return [$cmd, $v, 'su'];
    if (($cmd === 'sperren' || $cmd === 'passwort') && $n === 1 && gsky_k_ok($v[0])) return [$cmd, $v, 'aendern'];
    if ($cmd === 'abmelden' && $n === 2 && gsky_k_ok($v[0]) && $v[1] === 'ja') return [$cmd, $v, 'aendern'];
    if ($cmd === 'entsperren' && $n === 2 && gsky_k_ok($v[0]) && $v[1] === 'ja') return [$cmd, $v, 'su'];
    if ($cmd === 'name' && ($n === 3 || $n === 4) && gsky_k_ok($v[0]) && (gsky_new_ok($v[1]) || gsky_handle_ok($v[1])) && $v[2] === 'ja' && ($n === 3 || $v[3] === 'reserviert')) return [$cmd, $v, 'su'];
    return null;
}
function gsky_arg_ok(string $arg): bool { return gsky_parse($arg) !== null; }
/** unbekannt → so streng wie möglich (gleich: sky_su_only im Agent) */
function gsky_su_only(string $arg): bool { $p = gsky_parse($arg); return !$p || $p[2] === 'su'; }

/** Zusatzregeln für „ghostsky“ in sv_request bzw. fg_request. Fehler: InvalidArgumentException. */
function gsky_request_check(string $arg, ?array $as = null, ?array $me = null): void {
    $me = $me ?? $as ?? current_user();
    if ($as !== null) throw new InvalidArgumentException('GhostSky-Aufträge gehen nur in der Zentrale (mit 2FA-Anmeldung), nie aus der Admin-App.');
    if (!gsky_allowed($me)) throw new InvalidArgumentException('Die GhostSky-Verwaltung ist nur für RootAdmin und die Besitzerin.');
    if (!sv_is_superuser($me)) throw new InvalidArgumentException('Der Server kennt dich noch nicht als Besitzerin – einmal als root: ghostnode rootadmin besitzerin ' . (string)($me['username'] ?? 'NAME') . ' (dann darfst du hier alles, was RootAdmins dürfen).');
    if (!sv_stepup_ok($me, 'dienste')) throw new InvalidArgumentException(twofa_admin_reason($me));
    $p = gsky_parse($arg);
    if (!$p) throw new InvalidArgumentException('Ungültige Angabe.');
    require_once __DIR__ . '/../modules/nexusacct.php';
    if ($p[2] === 'su' && nx_panic_on()) throw new InvalidArgumentException('Not-Aus ist an – Konten anlegen, entsperren und Handles ändern gehen erst danach wieder.');
}

/** Stand vom Agent (status.json, Schlüssel „sky“), streng gefiltert; null = nicht eingerichtet */
function gsky_state(?array $status): ?array {
    $s = $status['sky'] ?? null;
    if (!is_array($s) || empty($s['installed'])) return null;
    $txt = fn($v, string $rx) => is_string($v) && preg_match($rx, $v) ? $v : '';
    $konten = [];
    foreach ((array)($s['konten'] ?? []) as $k) {
        if (!is_array($k)) continue;
        $name = $txt($k['name'] ?? null, '/^[a-z0-9.-]{3,253}$/D'); $st = $txt($k['status'] ?? null, '/^(ok|gesperrt)$/D');
        $did = $txt($k['did'] ?? null, '/^did:(plc:[a-z2-7]{24}|web:[a-z0-9.-]{1,200})$/D'); $handle = $txt($k['handle'] ?? null, '/^[a-z0-9.-]{3,253}$/D');
        if ($name !== '' && $st !== '' && $did !== '' && $handle !== '' && gsky_k_ok($name)) $konten[] = ['name' => $name, 'handle' => $handle, 'did' => $did, 'status' => $st];
    }
    return ['state' => $txt($s['state'] ?? null, '/^(an|aus|stumm)$/D') ?: 'stumm', 'version' => $txt($s['version'] ?? null, '/^[0-9.]{1,20}$/D'),
        'host' => $txt($s['host'] ?? null, '/^[a-z0-9.-]{4,253}$/D'), 'mail' => ($s['mail'] ?? false) === true,
        'anzahl' => max(count($konten), (int)($s['anzahl'] ?? 0)), 'konten' => $konten];
}
const GSKY_NO_MAIL = 'Auf diesem Server ist kein Mailversand eingerichtet – ohne Zurücksetzen-Mail kommt niemand an ein Passwort. SMTP bzw. Mailcow einrichten, dann: ghostnode sky update.';

/** POST gsky_do: Formular → sv_request('ghostsky', …). Recht + CSRF prüft admin.php (guard_post). */
function admin_gsky_post(string $act, array $in): string {
    if ($act !== 'gsky_do') throw new InvalidArgumentException('Unbekannte Aktion.');
    $me = current_user();
    if (!gsky_allowed($me)) {
        audit('GhostSky: abgelehnt', 'kein RootAdmin/keine Besitzerin' . (!empty($me['preview']) ? ' (Ansicht als Rolle)' : ''), 'security', $me);
        throw new InvalidArgumentException('Die GhostSky-Verwaltung ist nur für RootAdmin und die Besitzerin.');
    }
    $s = fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $cmd = $s('befehl'); $ticket = '';
    try {
        $st = gsky_state(sv_status());
        if (!$st) throw new InvalidArgumentException('GhostSky ist auf diesem Server nicht eingerichtet (ghostnode sky install).');
        if (!in_array($cmd, ['liste', 'anlegen', 'sperren', 'entsperren', 'abmelden', 'passwort', 'name'], true)) throw new InvalidArgumentException('Unbekannte Aufgabe.');
        if (in_array($cmd, ['anlegen', 'abmelden', 'passwort'], true) && !$st['mail']) throw new InvalidArgumentException(GSKY_NO_MAIL);
        $res = $s('reserviert') === '1' ? ['reserviert'] : [];
        $k = ltrim(strtolower($s('konto')), '@');
        if (!in_array($cmd, ['liste', 'anlegen'], true) && !gsky_k_ok($k)) throw new InvalidArgumentException('Ungültiges Konto.');
        switch ($cmd) {
            case 'liste': $parts = [$cmd]; break;
            case 'anlegen':
                $name = strtolower($s('name')); $mail = $s('email');
                if (!gsky_new_ok($name)) throw new InvalidArgumentException('Ungültiger Kontoname – 3 bis 18 Zeichen: a–z, 0–9, einzelne Bindestriche, nicht am Rand.');
                if (!gsky_mail_ok($mail) || ($st['host'] !== '' && str_ends_with(strtolower($mail), '@' . $st['host']))) throw new InvalidArgumentException('Bitte eine gültige E-Mail-Adresse angeben – dorthin geht die Mail zum Setzen des Passworts.');
                foreach ($st['konten'] as $x) if ($x['name'] === $name) throw new InvalidArgumentException('Diesen Kontonamen gibt es schon.');
                gsky_request_check(implode(' ', array_merge([$cmd, $name, str_repeat('0', 32)], $res)), null, $me);   // erst alle Prüfungen, dann die Adresse ablegen
                $ticket = gsky_mail_put($name, $mail);
                $parts = array_merge([$cmd, $name, $ticket], $res);
                break;
            case 'sperren': case 'passwort': $parts = [$cmd, $k]; break;
            case 'entsperren': case 'abmelden':
                if ($s('alle') !== '1') throw new InvalidArgumentException('Bitte zuerst das Häkchen setzen: dabei werden ALLE Konten abgemeldet.');
                $parts = [$cmd, $k, 'ja'];
                break;
            default:   // name
                if ($s('ja') !== '1') throw new InvalidArgumentException('Bitte zuerst das Häkchen zum Handle-Wechsel setzen.');
                $neu = rtrim(ltrim(strtolower($s('handle')), '@'), '.');
                if (!gsky_new_ok($neu) && !gsky_handle_ok($neu)) throw new InvalidArgumentException('Ungültiger Handle.');
                $parts = array_merge([$cmd, $k, $neu, 'ja'], $res);
        }
        $arg = implode(' ', $parts);
        gsky_request_check($arg, null, $me);
        return sv_request('ghostsky', $arg, '');
    } catch (InvalidArgumentException $e) {
        if ($ticket !== '') gsky_setting_drop(GSKY_MAIL_PREFIX . $ticket);
        audit('GhostSky: abgelehnt', mb_substr($cmd, 0, 20) . ': ' . mb_substr($e->getMessage(), 0, 160), 'security', $me);
        throw $e;
    }
}

// ---------------------------------------------------------------- Darstellung
function gsky_form(string $cmd, string $konto = '', string $confirm = ''): string {
    return '<form method="POST" action="admin.php?tab=ghostsky" class="gsky-f"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="tab" value="ghostsky"><input type="hidden" name="action" value="gsky_do"><input type="hidden" name="befehl" value="' . e($cmd) . '">'
        . ($konto !== '' ? '<input type="hidden" name="konto" value="' . e($konto) . '">' : '');
}
function gsky_panel(string $size, string $title): string { return '<div class="panel ' . $size . '"><div class="panel-title"><span>// ' . e($title) . '</span></div>'; }

/** Zeile eines Kontos mit seinen Aktionen */
function gsky_row(array $k, array $st, bool $off): string {
    $dis = $off ? ' disabled' : ''; $nomail = $off || !$st['mail'] ? ' disabled' : '';
    $locked = $k['status'] === 'gesperrt';
    $all = '<label class="gsky-c"><input type="checkbox" name="alle" value="1" required' . $dis . '> <span>Ja, alle Konten abmelden</span></label>';
    $h = '<div class="gsky-row"><p><b data-no-i18n>@' . e($k['handle']) . '</b> <span class="' . ($locked ? 'sv-bad' : 'sv-ok') . '">' . gn_ui($locked ? 'schloss' : 'haken') . ' ' . ($locked ? 'gesperrt' : 'aktiv') . '</span><br>'
        . '<code class="small" data-no-i18n>' . e($k['did']) . '</code></p><div class="gsky-acts">';
    if ($locked) {
        $h .= gsky_form('entsperren', $k['name']) . '<p class="small sv-warn">' . gn_ui('warnung') . ' Beim Entsperren wird der Sitzungsschlüssel des Servers erneuert: ALLE Konten müssen sich neu anmelden.</p>'
            . $all . '<button class="btn btn-sm"' . $dis . '>Entsperren</button></form>';
    } else {
        $h .= gsky_form('sperren', $k['name'], 'Dieses Konto sperren? Anmelden geht dann nicht mehr.') . '<button class="btn btn-sm btn-danger"' . $dis . '>Sperren</button></form>'
            . gsky_form('passwort', $k['name'], 'Mail an die jetzt beim Konto hinterlegte Adresse senden? Bei Verdacht auf Übernahme nicht – dann nur sperren.') . '<button class="btn btn-sm"' . $nomail . '>Passwort per Mail</button></form>';
    }
    $h .= '</div>';
    $takeover = '<p class="small sv-warn">' . gn_ui('warnung') . ' Die Mail geht an die Adresse, die jetzt beim Konto hinterlegt ist. Verdacht auf Übernahme? Hier nur Sperren, dann in der Konsole: '
        . '<code data-no-i18n>ghostnode sky konto abmelden ' . e($k['name']) . ' --email=ADRESSE</code></p>';
    if (!$locked) {
        $h .= $takeover;
        $h .= '<details><summary>Alle Sitzungen beenden</summary>' . gsky_form('abmelden', $k['name'])
            . '<p class="small sv-warn">' . gn_ui('warnung') . ' Setzt ein neues Passwort, beendet alle Anmeldungen und App-Passwörter dieses Kontos und schickt die Zurücksetzen-Mail. Der Sitzungsschlüssel des Servers wird erneuert: ALLE Konten müssen sich neu anmelden.</p>'
            . $takeover . $all . '<button class="btn btn-sm"' . $nomail . '>Abmelden</button></form></details>'
            . '<details><summary>Handle ändern</summary>' . gsky_form('name', $k['name'])
            . '<label class="gsky-l"><span>Neuer Handle (Kontoname oder eigene Domain)</span><input type="text" name="handle" required maxlength="253" autocomplete="off" spellcheck="false" placeholder="anna.example.org"' . $dis . '></label>'
            . '<p class="muted small">Eine eigene Domain muss nachweislich auf die Kennung zeigen (DNS-Eintrag) – das prüft der Server.</p>'
            . '<label class="gsky-c"><input type="checkbox" name="reserviert" value="1"' . $dis . '> <span>Reservierter Name (Projekt-Konto)</span></label>'
            . '<label class="gsky-c"><input type="checkbox" name="ja" value="1" required' . $dis . '> <span>Ja, Handle ändern (alte Profil-Links gehen nicht mehr)</span></label>'
            . '<button class="btn btn-sm"' . $dis . '>Ändern</button></form></details>';
    }
    return $h . '<p class="muted small">Endgültig löschen geht nur in der Konsole: <code data-no-i18n>ghostnode sky konto loeschen ' . e($k['name']) . '</code></p></div>';
}

function gsky_view(array $me, ?array $status, array $results, string $mehr = ''): string {
    $su = sv_is_superuser($me); $st = gsky_state($status);
    $off = !$su || !sv_stepup_ok($me, 'dienste');
    $h = '<style>.gsky-f{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}.gsky-l{display:grid;gap:4px;width:100%;min-width:0}.gsky-l span{color:var(--text-muted)}'
        . '.gsky-l input{min-height:32px;width:100%;box-sizing:border-box}.gsky-c{display:flex;gap:8px;align-items:center;min-height:28px;width:100%}.gsky-row{padding:10px 0;border-bottom:1px solid var(--border-color);overflow-wrap:anywhere}'
        . '.gsky-row p{margin:0 0 6px}.gsky-acts{display:flex;flex-wrap:wrap;gap:8px}.gsky-row details{margin:8px 0}.gsky-row summary,.gsky-res summary{display:list-item;cursor:pointer;line-height:20px;padding:6px 0}.gsky-cmd code{display:block;margin:0 0 6px;overflow-wrap:anywhere}'
        . '@media (pointer:coarse){.gsky-f .btn,.gsky-l input,.gsky-c{min-height:44px}.gsky-row summary,.gsky-res summary{padding:12px 0}}</style>';
    if (!$st) {
        return $h . '<div class="grid2">' . gsky_panel('sz-m', 'GhostSky') . '<p>Auf diesem Server nicht eingerichtet (oder der Server hat noch keinen Stand gemeldet).</p><p>Auf dem Server als root: <code>ghostnode sky install</code></p></div>' . $mehr . '</div>';
    }
    if (!$su) $h .= '<p class="sv-warn small" role="status">Als Besitzerin darfst du alles, was RootAdmins dürfen – der Server kennt dich dafür aber erst nach einem Eintrag. Bis dahin nur Ansicht. Einmal als root: <code>ghostnode rootadmin besitzerin ' . e((string)($me['username'] ?? '')) . '</code></p>';
    elseif ($off) $h .= '<p class="sv-warn small" role="status">' . gn_ui('schloss') . ' ' . e(twofa_admin_reason($me)) . '</p>';
    $h .= '<div class="grid2">';
    // Stand
    $z = ['an' => ['sv-ok', 'haken', 'läuft'], 'aus' => ['sv-warn', 'kreuz', 'abgeschaltet'], 'stumm' => ['sv-bad', 'warnung', 'nicht erreichbar']][$st['state']];
    $h .= gsky_panel('sz-s', 'Stand') . '<p class="' . $z[0] . '">' . gn_ui($z[1]) . ' ' . $z[2] . '</p>'
        . '<p>Version: <span data-no-i18n>' . e($st['version'] ?: '?') . '</span></p><p>Konten: ' . (int)$st['anzahl'] . '</p>'
        . ($st['host'] !== '' ? '<p>Adresse: <span data-no-i18n>' . e($st['host']) . '</span></p>' : '')
        . ($st['mail'] ? '<p>Mailversand eingerichtet</p>' : '<p class="sv-warn">' . gn_ui('warnung') . ' Kein Mailversand</p>') . '</div>';
    // Anlegen
    $dis = $off || !$st['mail'] ? ' disabled' : '';
    $h .= gsky_panel('sz-m', 'Konto anlegen');
    if (!$st['mail']) $h .= '<p class="sv-warn small" role="status">' . e(GSKY_NO_MAIL) . '</p>';
    $h .= gsky_form('anlegen') . '<label class="gsky-l"><span>Kontoname (3–18 Zeichen: a–z, 0–9, Bindestrich)</span><input type="text" name="name" required minlength="3" maxlength="18" pattern="[a-z0-9][a-z0-9\-]{1,16}[a-z0-9]" autocomplete="off" spellcheck="false"' . $dis . '></label>'
        . '<label class="gsky-l"><span>E-Mail-Adresse (Pflicht)</span><input type="email" name="email" required maxlength="254" autocomplete="off"' . $dis . '></label>'
        . '<label class="gsky-c"><input type="checkbox" name="reserviert" value="1"' . $dis . '> <span>Reservierter Name (Projekt-Konto)</span></label>'
        . '<p class="muted small">Ein Passwort wird hier nie angezeigt: die Person bekommt eine Mail und setzt es selbst.</p>'
        . '<p class="muted small">Sag der neuen Person: Anbieter <code data-no-i18n>' . e($st['host'] !== '' ? $st['host'] : 'sky.<domain>') . '</code> und den Kontonamen. Der Code in der Mail gilt 15 Minuten, danach in der App „Passwort vergessen“ wählen. Beiträge sind öffentlich: keine 18+-Inhalte.</p>'
        . '<button class="btn btn-gold"' . $dis . '>Konto anlegen</button></form></div>';
    // Konten
    $h .= gsky_panel('sz-xl', 'Konten');
    if (!$st['konten']) $h .= '<p class="muted">Noch keine Konten.</p>';
    foreach ($st['konten'] as $k) $h .= gsky_row($k, $st, $off);
    $h .= gsky_form('liste') . '<p class="muted small">Die Liste meldet der Server jede Minute.</p><button class="btn btn-sm"' . ($off ? ' disabled' : '') . '>Liste vom Server holen</button></form></div>';
    // Hilfe
    $h .= gsky_panel('sz-m', 'Nur in der Konsole') . '<div class="gsky-cmd small">';
    foreach (['ghostnode sky status', 'ghostnode sky konto loeschen NAME', 'ghostnode sky konto abmelden NAME --email=ADRESSE', 'ghostnode sky konto passwort NAME', 'ghostnode sky update'] as $c) $h .= '<code data-no-i18n>' . e($c) . '</code>';
    $h .= '</div><p class="muted small">Dort auch: ein neues Passwort direkt am Terminal und die E-Mail-Adresse eines Kontos ändern.</p></div>';
    // Ergebnis
    $h .= gsky_panel('sz-m', 'Ergebnis');
    $mine = array_slice(array_values(array_filter($results, fn($r) => ($r['action'] ?? '') === 'ghostsky')), 0, 5);
    if (!$mine) $h .= '<p class="muted small">Noch keine GhostSky-Aufträge.</p>';
    foreach ($mine as $i => $r) {
        $z = (string)($r['state'] ?? ''); $out = (string)($r['out'] ?? '');
        $h .= '<details class="gsky-res"' . ($i === 0 ? ' open' : '') . '><summary><span class="' . ($z === 'ok' ? 'sv-ok' : ($z === 'läuft' ? 'sv-warn' : 'sv-bad')) . '">' . gn_ui($z === 'ok' ? 'haken' : ($z === 'läuft' ? 'sanduhr' : 'kreuz'))
            . ' ' . e($z) . '</span> <span data-no-i18n>' . e(mb_substr(fg_arg_logged('ghostsky', (string)($r['arg'] ?? '')), 0, 100) . ' · ' . date('d.m. H:i', (int)($r['started'] ?? 0))) . '</span></summary>'
            . ($out !== '' ? '<pre class="sv-log" tabindex="0" data-no-i18n>' . e(mb_substr($out, -4000)) . '</pre>' : '') . '</details>';
    }
    return $h . '</div>' . $mehr . '</div>';
}
function admin_gsky_view(?array $me = null): void {
    $me = $me ?? current_user();
    if (!gsky_allowed($me)) { echo '<div class="panel"><p class="muted">Die GhostSky-Verwaltung ist nur für RootAdmin und die Besitzerin.</p></div>'; return; }
    gsky_mail_purge();
    echo gsky_view($me, sv_status(), sv_results(30), skys_cards($me));
}
