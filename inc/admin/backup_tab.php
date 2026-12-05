<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale – Bereich „💾 Backup“: EINE Stelle für alle Sicherungen.
 *   • Übersicht: letztes Server-Backup, nächster Lauf, Aufbewahrung, letztes Webseiten-Backup, Gesamtzustand (Symbol + Text, nie nur Farbe)
 *   • Server-Backups (/var/backups/ghostnode, vom Root-Agent gemeldet: nur Name/Größe/Zeit) + „Jetzt sichern“ (Agent-Auftrag „backup“)
 *   • Cloud-Ziele (ghostnode cloud …): Test, Jetzt hochladen, An/Aus je Ziel als Agent-Aufträge – Einrichten bleibt im Terminal
 *   • Webseiten-Backups (data/backups): Liste + Aktionen wie bisher im Bereich „System“ (gleiche Rechte, Wiederherstellen nur Besitzer-Konto)
 * Rechte: Ansehen = backup.download (oder system.manage, wie bisher im Server-/System-Bereich). Alles, was am Server etwas auslöst
 * (Backup, Cloud-Test/-Upload/-An/Aus), = system.manage + Superuser + Server-Code-Regel des Agents (sv_request) – nichts davon wird hier gelockert.
 * Server-Archive werden nie über die Webseite ausgeliefert (sehr groß, enthalten alles; verschlüsselt, Schlüssel nur offline).
 * Eigene Umsetzung für GhostNode.
 */
require_once __DIR__ . '/server_tab.php';

const BK_ADMIN_TABS = ['backup' => ['💾', 'Backup', ['backup.download', 'system.manage']]];
/** Aktion des Bereichs → Recht (admin.php: $perm_for + guard_post); Superuser und Server-Code prüft sv_request bzw. der Agent */
const BK_ADMIN_ACTIONS = ['bk_do' => 'system.manage'];
/** erlaubte Knöpfe → Agent-Auftrag */
const BK_DO = ['backup' => 'backup', 'cloud_test' => 'cloud_test', 'cloud_upload' => 'cloud_upload', 'cloud_on' => 'cloud_toggle', 'cloud_off' => 'cloud_toggle'];
/** Aufträge, die dieser Bereich in „Letzte Aufträge“ zeigt */
const BK_JOB_ACTIONS = ['backup', 'cloud_test', 'cloud_upload', 'cloud_toggle'];
const BK_KEEP_DAYS = 14;          // Standard von ghostnode-backup (ältere Agents melden keinen Wert)
const BK_SCHEDULE = [3, 17];      // täglich 03:17 (/etc/cron.d/ghostnode)
const BK_MAX_AGE = 129600;        // 36 h: danach gilt das letzte Server-Backup als zu alt
const BK_WEB_MAX_AGE = 691200;    // 8 Tage: Webseiten-Backup ohne Server-Agent
const BK_ARCHIVE_RX = '/^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar(\.age)?$/';
/** bekannte Hooks in /etc/ghostnode/backup.d (Name der Datei ohne .sh) */
const BK_HOOK_LABELS = ['mastodon' => 'Mastodon', 'mailcow' => 'Mailcow (Mail)', 'pelican' => 'Gameserver-Panel (Pelican)', 'sylvan' => 'Sylvan Club (Forum)', 'mailprog' => 'Mail-Programme (Dovecot)'];
/** immer enthalten (ghostnode-backup selbst) */
const BK_BASE_PARTS = ['Webseite: Datenbank, data/, uploads/', 'Discord-Bot: Daten', 'Mumble', 'Einstellungen (/etc/ghostnode)'];

/** darf die angemeldete Person den Bereich sehen? */
function bk_tab_visible(): bool { return can('backup.download') || can('system.manage'); }

/** Server-Archive (neueste zuerst): neuer Agent → „backup.archives“, älterer → „backups“ (nur passende Dateinamen) */
function bk_archives(?array $s): array {
    $raw = is_array($s['backup']['archives'] ?? null) ? $s['backup']['archives'] : (is_array($s['backups'] ?? null) ? $s['backups'] : []);
    $out = [];
    foreach (array_slice($raw, 0, 30) as $a) {
        if (!is_array($a)) continue;
        $n = (string)($a['name'] ?? '');
        if (!preg_match(BK_ARCHIVE_RX, $n)) continue;
        $out[] = ['name' => $n, 'size' => is_int($a['size'] ?? null) && $a['size'] >= 0 ? $a['size'] : 0,
            'time' => is_int($a['time'] ?? null) && $a['time'] > 0 ? $a['time'] : 0, 'enc' => str_ends_with($n, '.age')];
    }
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}
/** letzter Lauf von ghostnode-backup (Cron „backup“ oder Auftrag „web-backup“) → ['time', 'rc', 'web'] oder null */
function bk_last_run(?array $s): ?array {
    $best = null;
    foreach ((array)($s['cron'] ?? []) as $c) {
        if (!is_array($c) || !in_array($c['name'] ?? '', ['backup', 'web-backup'], true)) continue;
        $t = (int)($c['time'] ?? 0);
        if ($t > 0 && (!$best || $t > $best['time'])) $best = ['time' => $t, 'rc' => (int)($c['rc'] ?? 1), 'web' => ($c['name'] ?? '') === 'web-backup'];
    }
    return $best;
}
/** nächster planmäßiger Lauf (täglich 03:17 Serverzeit) */
function bk_next_run(int $now): int {
    [$h, $m] = BK_SCHEDULE;
    $t = mktime($h, $m, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
    return $t > $now ? $t : mktime($h, $m, 0, (int)date('n', $now), (int)date('j', $now) + 1, (int)date('Y', $now));
}
function bk_keep_days(?array $s): int { $k = $s['backup']['keep_days'] ?? null; return is_int($k) && $k > 0 && $k <= 3650 ? $k : BK_KEEP_DAYS; }
/** Hooks (Name → Bezeichnung); unbekannte Namen bleiben als Name stehen */
function bk_hooks(?array $s): array {
    $out = [];
    foreach (array_slice((array)($s['backup']['hooks'] ?? []), 0, 20) as $h) if (is_string($h) && preg_match('/^[a-z0-9_-]{1,40}$/', $h)) $out[$h] = BK_HOOK_LABELS[$h] ?? $h;
    return $out;
}

/**
 * Gesamtzustand: ['level' => ok|warn|bad, 'items' => [[Stufe, Text], …]].
 * Mit Agent zählen Server-Backup, Verschlüsselung und Cloud-Kopie; ohne Agent (Webhosting) die Webseiten-Backups.
 */
function bk_health(?array $s, array $web, int $now): array {
    $it = [];
    if ($s) {
        if ($now - (int)($s['time'] ?? 0) > 180) $it[] = ['warn', 'Server-Status ist veraltet – läuft der Agent?'];
        $arch = bk_archives($s); $last = bk_last_run($s);
        if (!$arch) $it[] = ['bad', 'Noch kein Server-Backup vorhanden.'];
        elseif ($now - $arch[0]['time'] > BK_MAX_AGE) $it[] = ['bad', 'Letztes Server-Backup ist älter als 36 Stunden.'];
        if ($last && !in_array($last['rc'], [0, 3], true)) $it[] = ['bad', 'Letzter Backup-Lauf fehlgeschlagen (Code ' . $last['rc'] . ').'];
        elseif ($last && $last['rc'] === 3) $it[] = ['warn', 'Backup gespeichert, aber der Spiegel in die alte MySQL fehlte.'];
        if ($arch && !$arch[0]['enc']) $it[] = ['bad', 'Neuestes Server-Backup ist unverschlüsselt. Beheben: öffentlichen age-Schlüssel (age1…) in /etc/ghostnode/backup-recipients.txt eintragen (Anleitung: server/SECURITY.md), dann „ghostnode backup“ ausführen. Unverschlüsselte Backups lädt die Cloud-Kopie nie hoch.'];
        $targets = sv_cloud_targets($s['cloud'] ?? null);
        $on = array_values(array_filter($targets, fn($t) => $t['enabled']));
        if (!$on) $it[] = ['warn', $targets ? 'Alle Cloud-Ziele sind aus – die Backups liegen nur auf diesem Server.' : 'Keine Cloud-Kopie eingerichtet – die Backups liegen nur auf diesem Server.'];
        foreach ($on as $t) {
            if ($t['rc'] !== null && $t['rc'] !== 0) $it[] = ['warn', 'Cloud-Ziel „' . $t['name'] . '“: letzter Upload fehlgeschlagen.'];
            elseif ($t['ok_time'] === 0 || $now - $t['ok_time'] > CLOUD_CARD_MAX_AGE) $it[] = ['warn', 'Cloud-Ziel „' . $t['name'] . '“: seit mehr als 2 Tagen keine erfolgreiche Kopie.'];
        }
    } else {
        if (!$web) $it[] = ['bad', 'Noch kein Webseiten-Backup vorhanden.'];
        elseif ($now - (int)$web[0]['time'] > BK_WEB_MAX_AGE) $it[] = ['warn', 'Letztes Webseiten-Backup ist älter als 8 Tage – Aufgabe „Automatisches Backup“ einschalten.'];
    }
    $lvl = 'ok';
    foreach ($it as [$l]) if ($l === 'bad') { $lvl = 'bad'; break; } elseif ($l === 'warn') $lvl = 'warn';
    return ['level' => $lvl, 'items' => $it];
}

/** Knopf-Recht: [darf auslösen, Grund für gesperrte Knöpfe] */
function bk_can_act(): array {
    $u = current_user();
    if (!can('system.manage')) return [false, 'Nur mit dem Recht „System“ (system.manage)'];
    if (!$u || !empty($u['preview'])) return [false, 'Nicht während „Ansicht als Rolle“'];
    if (!sv_is_superuser($u)) return [false, 'Nur Superuser (ghostnode superuser @name)'];
    return [true, ''];
}
/** Feld „Server-Code“, wenn der Agent ihn für diesen Auftrag verlangt */
function bk_otp_field(string $action): string {
    return sv_needs_code($action) ? '<input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" size="7" required placeholder="Server-Code" aria-label="Server-Code (6 Ziffern)" style="width:7.5em"> ' : '';
}

/** POST: nur die Knöpfe aus BK_DO → sv_request (Superuser, Argumente, Step-up, Server-Code, Agent-Ordner, Audit) */
function admin_bk_post(string $act, array $in): string {
    if ($act !== 'bk_do') throw new InvalidArgumentException('Unbekannte Aktion.');
    $do = (string)($in['do'] ?? '');
    if (!isset(BK_DO[$do])) throw new InvalidArgumentException('Unbekannter Auftrag.');
    $u = current_user();
    if (!$u || !empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    $otp = (string)($in['otp'] ?? '');
    if ($do === 'backup') return sv_request('backup', '', $otp);
    $name = trim((string)($in['target'] ?? ''));
    $targets = sv_cloud_targets(sv_status()['cloud'] ?? null);
    $t = null; foreach ($targets as $x) if ($x['name'] === $name && preg_match(CLOUD_NAME_RX, $name)) $t = $x;
    if (!$t) {
        audit('Backup: Cloud-Auftrag abgelehnt', 'unbekanntes Ziel ' . mb_substr($name, 0, 40), 'security');
        throw new InvalidArgumentException('Dieses Cloud-Ziel gibt es nicht. Neue Ziele nur auf dem Server: ghostnode cloud einrichten NAME');
    }
    if ($do === 'cloud_upload' && !$t['enabled']) throw new InvalidArgumentException('Ziel „' . $name . '“ ist aus – erst einschalten.');
    if ($do === 'cloud_on' && $t['enabled']) return 'Ziel „' . $name . '“ ist schon an.';
    if ($do === 'cloud_off' && !$t['enabled']) return 'Ziel „' . $name . '“ ist schon aus.';
    $arg = $do === 'cloud_on' ? $name . ' an' : ($do === 'cloud_off' ? $name . ' aus' : $name);
    return sv_request(BK_DO[$do], $arg, $otp);
}

// ---------------------------------------------------------------- Karten
function bk_when(int $t): string { return $t > 0 ? e(date('d.m.Y H:i', $t)) : 'noch nie'; }

/** $limited: Person ohne system.manage – nur Webseiten-Backups (Server-/Cloud-Details brauchen das Recht „System“) */
function bk_overview_card(?array $s, array $web, int $now, bool $limited = false): string {
    if ($limited) $s = null;
    $hl = bk_health($s, $web, $now);
    [$cls, $sym, $txt] = ['ok' => ['sv-ok', '✔', 'Alles in Ordnung'], 'warn' => ['sv-warn', '▲', 'Achtung – bitte prüfen'], 'bad' => ['sv-bad', '✖', 'Handlungsbedarf']][$hl['level']];
    $h = '<div class="panel sz-xl bk-ov"><div class="panel-title"><span>// Übersicht</span><span class="bk-health ' . $cls . '" role="status"><span aria-hidden="true">' . $sym . '</span> ' . $txt . '</span></div><div class="bk-kv">';
    if ($s) {
        $arch = bk_archives($s); $last = bk_last_run($s); $a0 = $arch[0] ?? null;
        $state = !$last ? ['', '–'] : ($last['rc'] === 0 ? ['sv-ok', '✔ ok'] : ($last['rc'] === 3 ? ['sv-warn', '▲ ok, Spiegel fehlte'] : ['sv-bad', '✖ Fehler (Code ' . $last['rc'] . ')']));
        $h .= '<div class="sv-k"><span>Letztes Server-Backup</span><b>' . ($a0 ? bk_when($a0['time']) . ' · ' . e(sv_bytes((float)$a0['size'])) . ($a0['enc'] ? ' · 🔒 verschlüsselt' : ' · ⚠ unverschlüsselt') : 'noch keins') . '</b></div>'
            . '<div class="sv-k"><span>Letzter Lauf</span><b class="' . $state[0] . '">' . ($last ? bk_when($last['time']) . ' · ' : '') . $state[1] . '</b></div>'
            . '<div class="sv-k"><span>Nächster Lauf</span><b>' . bk_when(bk_next_run($now)) . ' (täglich 03:17)</b></div>'
            . '<div class="sv-k"><span>Aufbewahrung Server</span><b>' . bk_keep_days($s) . ' Tage · ' . count($arch) . ' Archive</b></div>';
        $targets = sv_cloud_targets($s['cloud'] ?? null);
        $on = array_filter($targets, fn($t) => $t['enabled']);
        $okt = max(array_merge([0], array_column($on, 'ok_time')));
        $h .= '<div class="sv-k"><span>Cloud-Kopie</span><b>' . ($targets ? count($on) . ' von ' . count($targets) . ' Zielen an · letzter Erfolg ' . bk_when($okt) : 'nicht eingerichtet') . '</b></div>';
    } elseif ($limited) {
        $h .= '<div class="sv-k"><span>Server-Backups</span><b>Details nur mit dem Recht „System“</b></div>';
    } else {
        $h .= '<div class="sv-k"><span>Server-Backups</span><b>nur auf dem GhostNode-Root-Server</b></div>';
    }
    $w0 = $web[0] ?? null;
    $h .= '<div class="sv-k"><span>Letztes Webseiten-Backup</span><b>' . ($w0 ? bk_when((int)$w0['time']) . ' · ' . e(sv_bytes((float)$w0['size'])) : 'noch keins') . '</b></div>'
        . '<div class="sv-k"><span>Aufbewahrung Webseite</span><b>die neuesten ' . max(1, (int)setting('backup_keep', '7')) . ' · ' . count($web) . ' vorhanden</b></div></div>';
    if ($hl['items']) {
        $h .= '<ul class="bk-issues">';
        foreach ($hl['items'] as [$l, $t]) $h .= '<li class="' . ($l === 'bad' ? 'sv-bad' : 'sv-warn') . '"><span aria-hidden="true">' . ($l === 'bad' ? '✖' : '▲') . '</span> ' . e($t) . '</li>';
        $h .= '</ul>';
    } else $h .= $s ? '<p class="sv-ok small"><span aria-hidden="true">✔</span> Server-Backup aktuell, verschlüsselt und in der Cloud.</p>' : '<p class="sv-ok small"><span aria-hidden="true">✔</span> Webseiten-Backup aktuell.</p>';
    return $h . '</div>';
}

function bk_server_card(array $s, array $pend): string {
    [$can, $why] = bk_can_act();
    $arch = bk_archives($s);
    $total = is_int($s['backup']['total'] ?? null) ? $s['backup']['total'] : array_sum(array_column($arch, 'size'));
    $h = '<div class="panel sz-l"><div class="panel-title"><span>// Server-Backups</span><span class="muted small">' . e((string)($s['backup']['dir'] ?? '/var/backups/ghostnode')) . ' · ' . count($arch) . ' · ' . e(sv_bytes((float)$total)) . '</span></div>';
    $h .= '<div class="sv-p-scroll"><table class="sv-t bk-t"><thead><tr><th scope="col">Archiv</th><th scope="col">Datum</th><th scope="col">Größe</th><th scope="col">Schutz</th></tr></thead><tbody>';
    foreach (array_slice($arch, 0, 15) as $a)
        $h .= '<tr><td><code>' . e($a['name']) . '</code></td><td>' . bk_when($a['time']) . '</td><td>' . e(sv_bytes((float)$a['size'])) . '</td><td class="' . ($a['enc'] ? 'sv-ok' : 'sv-warn') . '">' . ($a['enc'] ? '🔒 verschlüsselt' : '⚠ unverschlüsselt') . '</td></tr>';
    if (!$arch) $h .= '<tr><td colspan="4" class="muted">Noch keine Archive.</td></tr>';
    $h .= '</tbody></table></div>';
    $h .= '<p class="muted small">Die Archive liegen nur auf dem Server (nur root) und werden mit age verschlüsselt – der private Schlüssel liegt nie auf dem Server. Sie enthalten alles und sind sehr groß, deshalb gibt es <b>keinen Download über die Webseite</b>. Holen: per SSH/SFTP aus <code>/var/backups/ghostnode</code> oder aus einem Cloud-Ziel.</p>';
    $wait = array_filter($pend, fn($p) => ($p['action'] ?? '') === 'backup');
    $h .= '<div class="bk-row">';
    if ($can) $h .= '<form method="POST"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_do"><input type="hidden" name="do" value="backup">'
        . bk_otp_field('backup') . '<button class="btn btn-sm btn-gold">💾 Jetzt sichern</button></form>';
    else $h .= '<button class="btn btn-sm" disabled title="' . e($why) . '">💾 Jetzt sichern</button> <span class="muted small">' . e($why) . '</span>';
    if ($wait) $h .= '<span class="sv-warn small">⏳ Backup-Auftrag wartet – der Server holt ihn innerhalb einer Minute ab.</span>';
    return $h . '</div></div>';
}

function bk_parts_card(array $s): string {
    $h = '<div class="panel sz-s"><div class="panel-title"><span>// Enthalten</span></div><ul class="bk-list">';
    foreach (BK_BASE_PARTS as $p) $h .= '<li>✔ ' . e($p) . '</li>';
    foreach (bk_hooks($s) as $k => $l) $h .= '<li>✔ ' . e($l) . (isset(BK_HOOK_LABELS[$k]) ? '' : ' <span class="muted small">(backup.d/' . e($k) . '.sh)</span>') . '</li>';
    $h .= '</ul>';
    if (!isset($s['backup']['hooks'])) $h .= '<p class="muted small">Zusatzteile (Mastodon, Mailcow, Pelican …) meldet der Agent nach dem nächsten <code>ghostnode update</code>.</p>';
    return $h . '<p class="muted small">Zusatzrollen hängen sich über <code>/etc/ghostnode/backup.d/*.sh</code> ein. Pelican-Gameserver sichert das Panel selbst.</p></div>';
}

function bk_cloud_card(array $s, int $now): string {
    [$can, $why] = bk_can_act();
    $c = $s['cloud'] ?? null;
    $targets = sv_cloud_targets($c);
    $h = '<div class="panel sz-l"><div class="panel-title"><span>// ☁ Cloud-Ziele</span><span class="muted small">' . ($targets ? count(array_filter($targets, fn($t) => $t['enabled'])) . ' von ' . count($targets) . ' Zielen an' : 'nicht eingerichtet') . '</span></div>';
    if (!$targets) return $h . '<p class="muted">Noch kein Cloud-Ziel. Eine zweite, verschlüsselte Kopie in Google Drive, OneDrive, Dropbox, S3/B2 oder einer Storage Box schützt auch, wenn der Server ausfällt.</p>'
        . '<p class="muted small">Einrichten nur im Terminal des Servers (rclone fragt den Zugang interaktiv ab): <code>ghostnode cloud einrichten NAME</code></p></div>';
    $h .= '<div class="sv-p-scroll"><table class="sv-t bk-t"><thead><tr><th scope="col">Ziel</th><th scope="col">Zustand</th><th scope="col">Letzter Upload</th><th scope="col">Anzahl</th><th scope="col">Aktionen</th></tr></thead><tbody>';
    foreach ($targets as $t) {
        $label = CLOUD_CARD_TYPES[$t['type']] ?? ($t['type'] !== '' ? $t['type'] : '?');
        $res = $t['last'] === null ? ['sv-warn', 'noch keiner'] : ($t['rc'] === 0 ? ['sv-ok', '✔ ok'] : ($t['rc'] === 2 ? ['sv-bad', '✖ abgelehnt'] : ['sv-bad', '✖ Fehler']));
        $size = is_int($t['last']['size'] ?? null) && $t['last']['size'] > 0 ? ' · ' . e(sv_bytes((float)$t['last']['size'])) : '';
        $stale = $t['enabled'] && ($t['ok_time'] === 0 || $now - $t['ok_time'] > CLOUD_CARD_MAX_AGE);
        $h .= '<tr><td><b>' . e($t['name']) . '</b> · ' . e($label) . '<br><code class="small">' . e($t['remote'] . ':' . $t['dir']) . '</code>'
            . ($t['lock_days'] > 0 ? '<br><span class="muted small">Object Lock ' . $t['lock_days'] . ' Tage</span>' : '') . '</td>'
            . '<td class="' . ($t['enabled'] ? 'sv-ok' : 'muted') . '">' . ($t['enabled'] ? '● an' : '○ aus') . '</td>'
            . '<td><span class="' . $res[0] . '">' . $res[1] . '</span>' . ($t['time'] > 0 ? '<br><span class="muted small">' . bk_when($t['time']) . $size . '</span>' : '')
            . '<br><span class="small' . ($stale ? ' sv-warn' : ' muted') . '">Erfolg: ' . bk_when($t['ok_time']) . '</span>'
            . ($t['msg'] !== '' && $t['rc'] !== null && $t['rc'] !== 0 ? '<br><span class="sv-bad small">' . e($t['msg']) . '</span>' : '') . '</td>'
            . '<td>' . ($t['count'] !== null ? $t['count'] : '–') . ($t['keep'] !== null ? ' / ' . $t['keep'] : '') . ($t['total'] !== null ? '<br><span class="muted small">' . e(sv_bytes((float)$t['total'])) . '</span>' : '') . '</td><td>';
        if ($can) {
            $h .= '<form method="POST" class="bk-acts"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_do"><input type="hidden" name="target" value="' . e($t['name']) . '">'
                . bk_otp_field('cloud_test')
                . '<button class="btn btn-sm" name="do" value="cloud_test">Test</button>'
                . '<button class="btn btn-sm" name="do" value="cloud_upload"' . ($t['enabled'] ? '' : ' disabled title="Ziel ist aus"') . '>Jetzt hochladen</button>'
                . ($t['enabled'] ? '<button class="btn btn-sm btn-danger" name="do" value="cloud_off" onclick="return confirm(' . e(json_encode('Cloud-Kopie „' . $t['name'] . '“ ausschalten? Die Backups liegen dann nur noch auf dem Server (vorhandene Kopien in der Cloud bleiben).', JSON_UNESCAPED_UNICODE)) . ')">Aus</button>'
                    : '<button class="btn btn-sm" name="do" value="cloud_on">An</button>')
                . '</form>';
        } else $h .= '<span class="muted small" title="' . e($why) . '">nur Ansicht</span>';
        $h .= '</td></tr>';
    }
    $h .= '</tbody></table></div>';
    if (!empty($c) && empty($c['rclone']) && array_filter($targets, fn($t) => $t['enabled'])) $h .= '<p class="sv-warn small" role="alert">⚠ rclone fehlt auf dem Server – <code>ghostnode update</code></p>';
    if (!$can) $h .= '<p class="muted small">' . e($why) . '.</p>';
    return $h . '<p class="muted small">Nur verschlüsselte Backups (.tar.age) verlassen den Server; Zugangsdaten (rclone.conf) bleiben nur root lesbar und werden hier nie gezeigt. '
        . 'Neues Ziel oder Zugang ändern nur im Terminal: <code>ghostnode cloud einrichten NAME</code></p></div>';
}

function bk_restore_card(): string {
    return '<div class="panel sz-s"><div class="panel-title"><span>// Zurückholen</span></div><ol class="bk-list bk-steps">'
        . '<li>Archiv holen: per SFTP aus <code>/var/backups/ghostnode</code> oder <code>ghostnode cloud liste NAME</code></li>'
        . '<li>Nur auf deinem eigenen PC entschlüsseln: <code>age -d -i schluessel.txt ghostnode-….tar.age &gt; backup.tar</code></li>'
        . '<li>Einspielen als root auf dem Server – vorher <code>ghostnode backup</code>.</li></ol>'
        . '<p class="muted small">Der private age-Schlüssel gehört nie auf den Server.</p></div>';
}

/** Webseiten-Backups (data/backups) – gleiche Formulare, Rechte und Bestätigungen wie bisher im Bereich „System“ */
function bk_web_card(array $web, ?array $me): string {
    $dl = can('backup.download'); $owner = !empty($me['role_is_system']);
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// 💾 Webseiten-Backups</span><span class="muted small">data/backups · ' . count($web) . '</span></div>';
    if (!$web) $h .= '<p class="muted small">Noch keine. Aufgabe „Automatisches Backup“ einschalten oder jetzt eines erstellen.</p>';
    foreach (array_slice($web, 0, 15) as $b) {
        $h .= '<div class="stor"><span>📦 ' . e(date('d.m.Y H:i', (int)$b['time'])) . '</span><span class="mono small">' . e(sv_bytes((float)$b['size'])) . '</span><span class="tools">';
        if ($dl) $h .= '<a class="btn btn-sm" href="backup.php?auto=' . urlencode((string)$b['name']) . '" aria-label="Herunterladen" title="Herunterladen">⇩</a>'
            . '<form method="POST" onsubmit="return confirm(\'Backup löschen?\');"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_delete"><input type="hidden" name="name" value="' . e((string)$b['name']) . '"><button class="btn btn-sm btn-danger" aria-label="Löschen" title="Löschen">×</button></form>';
        if ($owner) $h .= '<form method="POST" onsubmit="var c=prompt(\'Datenbank und JSON-Daten auf den Stand vom ' . e(date('d.m.Y H:i', (int)$b['time'])) . ' zurücksetzen? Vorher wird automatisch ein Sicherheits-Backup angelegt. Zum Bestätigen WIEDERHERSTELLEN eintippen:\');if(c===null)return false;this.confirm.value=c;return true;">'
            . '<input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_restore"><input type="hidden" name="confirm" value=""><input type="hidden" name="parts[]" value="db"><input type="hidden" name="parts[]" value="json"><input type="hidden" name="name" value="' . e((string)$b['name']) . '"><button class="btn btn-sm" title="Wiederherstellen" aria-label="Wiederherstellen">↺</button></form>';
        $h .= '</span></div>';
    }
    if ($dl) $h .= '<div class="bk-row"><form method="POST"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_now"><button class="btn btn-sm">💾 Jetzt Backup erstellen</button></form>'
        . '<a href="backup.php" class="btn btn-sm">⇩ Vollständiges Backup herunterladen</a></div>';
    if ($owner) $h .= '<details style="margin-top: 12px;"><summary class="small">↺ Backup-Datei hochladen und wiederherstellen</summary>'
        . '<form method="POST" enctype="multipart/form-data" style="margin-top: 8px;"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_restore">'
        . '<input type="file" name="zip" accept=".zip" required aria-label="Backup-Datei (.zip)">'
        . '<div class="small" style="margin: 6px 0;"><label><input type="checkbox" name="parts[]" value="db" checked> Datenbank</label> <label><input type="checkbox" name="parts[]" value="json" checked> JSON-Daten</label> <label><input type="checkbox" name="parts[]" value="uploads"> Bilder</label></div>'
        . '<input type="text" name="confirm" placeholder="WIEDERHERSTELLEN eintippen" aria-label="Zum Bestätigen WIEDERHERSTELLEN eintippen" autocomplete="off" required> <button class="btn btn-sm btn-danger">↺ Wiederherstellen</button>'
        . '<p class="muted small">Vorher wird automatisch ein Sicherheits-Backup des aktuellen Stands angelegt. Nur Dateien aus GhostNode-Backups werden übernommen (Datenbanken werden auf Beschädigung geprüft).</p></form></details>';
    return $h . '<p class="muted small" style="margin-top: 10px;">Enthält Datenbank(en) und JSON-Daten, keine Bilder und keine Schlüssel (data/keys – bitte getrennt sichern). Ein vollständiges Backup mit Bildern gibt es über „Vollständiges Backup herunterladen“. Wie viele behalten werden, steht unter System → Aufgabenplaner.</p></div>';
}

function bk_jobs_card(array $res, array $pend): string {
    $res = array_values(array_filter($res, fn($r) => in_array((string)($r['action'] ?? ''), BK_JOB_ACTIONS, true)));
    $pend = array_values(array_filter($pend, fn($p) => in_array((string)($p['action'] ?? ''), BK_JOB_ACTIONS, true)));
    $out = can('system.manage');   // Ausgabe der Aufträge nur mit dem Recht „System“ (wie im Bereich Server)
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// Letzte Aufträge</span><span class="muted small">Backup &amp; Cloud</span></div>';
    if ($pend) $h .= '<p class="sv-warn small">⏳ Wartet: ' . e(implode(', ', array_map(fn($p) => (string)($p['action'] ?? '') . (($p['arg'] ?? '') !== '' ? ' ' . $p['arg'] : ''), $pend))) . '</p>';
    if (!$res) $h .= '<p class="muted small">Noch keine.</p>';
    foreach (array_slice($res, 0, 8) as $r) {
        $st = (string)($r['state'] ?? '');
        [$c, $sy] = $st === 'ok' ? ['sv-ok', '✔'] : ($st === 'läuft' ? ['sv-warn', '⏳'] : ['sv-bad', '✖']);
        $line = '<b class="' . $c . '">' . $sy . ' ' . e($st) . '</b> ' . e((string)($r['action'] ?? '')) . (!empty($r['arg']) ? ' ' . e((string)$r['arg']) : '')
            . ' · ' . bk_when((int)($r['started'] ?? 0)) . ' · von ' . e((string)($r['by'] ?? '')) . (isset($r['finished']) ? ' · ' . max(0, (int)$r['finished'] - (int)($r['started'] ?? 0)) . ' s' : '');
        $h .= $out && !empty($r['out']) ? '<details' . ($st === 'läuft' ? ' open' : '') . '><summary>' . $line . '</summary><div class="sv-log">' . e((string)$r['out']) . '</div></details>' : '<p class="small">' . $line . '</p>';
    }
    return $h . '</div>';
}

function admin_bk_view(): void {
    require_once APP_ROOT . '/inc/core/backup.php';
    $s = sv_status(); $web = backup_list(); $now = time(); $me = current_user();
    echo '<style>.sv-ok{color:var(--accent-green,#51e57e)}.sv-bad{color:#ff5c5c}.sv-warn{color:var(--accent-gold)}'
        . '.sv-k{display:flex;justify-content:space-between;gap:8px;font-size:.85rem}.sv-k span{color:var(--text-muted)}'
        . '.sv-t{width:100%;border-collapse:collapse;font-size:.84rem}.sv-t td{padding:5px 4px;border-bottom:1px solid rgba(56,213,230,.12);vertical-align:top}'
        . '.bk-t th{text-align:left;color:var(--text-muted);font-size:.78rem;padding:4px}.sv-p-scroll{overflow-x:auto}'
        . '.sv-log{font-family:monospace;font-size:.75rem;white-space:pre-wrap;max-height:240px;overflow:auto;background:rgba(0,0,0,.25);padding:8px;margin:6px 0 0}'
        . '.bk-kv{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:6px 24px}.bk-health{font-weight:700}'
        . '.bk-issues{margin:10px 0 0;padding-left:0;list-style:none;font-size:.85rem}.bk-issues li{margin:3px 0}'
        . '.bk-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}.bk-row form{display:inline-flex;gap:6px;align-items:center}'
        . '.bk-acts{display:flex;flex-wrap:wrap;gap:4px;align-items:center}.bk-list{margin:0;padding-left:0;list-style:none;font-size:.85rem}.bk-list li{margin:3px 0}'
        . '.bk-steps{list-style:decimal;padding-left:1.2em}.bk-t code,.bk-steps code{overflow-wrap:anywhere}</style>';
    if ($s && sv_strict() && can('system.manage')) {
        $su = sv_stepup_ok();
        echo '<div class="panel"><div class="panel-title"><span>// Bestätigung für Server-Aufträge</span><span class="' . ($su ? 'sv-ok' : 'sv-warn') . '">' . ($su ? '● bestätigt bis ' . e(date('H:i', (int)($_SESSION['sv_stepup']['until'] ?? 0))) : '● gesperrt') . '</span></div>'
            . '<p class="muted small">Cloud-Aufträge brauchen dein Passwort + 2FA (gilt 5 Minuten) und je Auftrag den Server-Code.</p>'
            . ($su || !$me ? '' : '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="sv_reauth">'
                . sv_stepup_fields($me) . ' <button class="btn btn-sm">Bestätigen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form>')
            . '</div>';
    }
    $sys = can('system.manage');   // Server-, Cloud- und Auftragsdetails nur mit dem Recht „System“ (geringste Rechte)
    echo '<div class="gna-grid nx-masonry">' . bk_overview_card($s, $web, $now, !$sys);
    if (!$sys) {
        echo bk_web_card($web, $me)
            . '<div class="panel sz-m"><div class="panel-title"><span>// Server &amp; Cloud</span></div><p>Server-Backups, Cloud-Ziele und Aufträge sieht nur, wer das Recht „System“ (system.manage) hat.</p>'
            . '<p class="muted small">Hier siehst du die Backups der Webseite. Fragen zu Server-Backups bitte an die Administration.</p></div>';
    } elseif ($s) {
        $pend = sv_pending();
        echo bk_server_card($s, $pend) . bk_parts_card($s) . bk_cloud_card($s, $now) . bk_restore_card() . bk_web_card($web, $me) . bk_jobs_card(sv_results(40), $pend);
    } else {
        echo bk_web_card($web, $me)
            . '<div class="panel sz-m"><div class="panel-title"><span>// Server-Backups</span></div><p>Server-Backups und die Cloud-Kopie gibt es auf dem <b>GhostNode-Root-Server</b> (täglich 03:17, verschlüsselt, 14 Tage).</p>'
            . '<p class="muted small">Hier wurde kein Status des Server-Agents gefunden – auf Plesk oder einem normalen Webhosting gibt es ihn nicht. Dort bitte die Webseiten-Backups regelmäßig herunterladen.</p></div>';
    }
    echo '</div>';
    $running = $s && $sys && array_filter(sv_results(12), fn($r) => ($r['state'] ?? '') === 'läuft' && in_array((string)($r['action'] ?? ''), BK_JOB_ACTIONS, true));
    if ($s && $sys && ($running || array_filter(sv_pending(), fn($p) => in_array((string)($p['action'] ?? ''), BK_JOB_ACTIONS, true)))) echo '<script>setTimeout(() => location.reload(), 15000);</script>';
}
