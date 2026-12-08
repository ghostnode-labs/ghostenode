<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🛠 Claude-Konnektor „Server-Aktionen“ (/mcp/aktionen, Besitzerin 2026-12-07) – eigene Umsetzung.
 *
 * Die Besitzerin bedient ihren Server über Claude wie über eine Fernsteuerung – aber nur über eine FESTE Liste, nie über eine freie Shell:
 *   lesen (Scope aktionen.read, ohne Freigabe):
 *     dienste, speicher            → direkt aus status.json des Root-Agents (nur lesen)
 *     pruefung, protokoll, tempo_status, mastodon_status, mastodon_quelle_status
 *                                  → Auftrag an den Root-Agent (check, logs <Dienst>, tempo_status, mstdn_status, mstdn_quelle status); Ergebnis über status_anfrage
 *   ändern (Scope aktionen.write, IMMER mit Freigabe der Besitzerin in der Admin-App):
 *     backup_starten, dienst_neustarten, wartung, update_starten, mastodon_quelle
 *                                  → Freigabe-Anfrage (inc/modules/freigabe.php, self_req FG_SELF_CLAUDE, 10 Minuten); erst nach der Bestätigung
 *                                    auf IHREM Gerät legt die Webseite den Auftrag mit der Geräte-Signatur und „via: claude“ ab. Der Root-Agent
 *                                    (Block gn-claude-agent) nimmt für Claude nur seine feste Liste an und prüft die Signatur selbst gegen die
 *                                    Schlüssel, die nur root einträgt. „Wartung an/aus“ setzt die Webseite selbst nach der Signaturprüfung.
 *   update_freigeben (aktionen.write, ⬆️ Besitzerin 2026-12-08): legt nur eine Anfrage „update_commit <teil> <40-Hex-Commit>“ an
 *                                  (inc/modules/updfreigabe.php). Freigegeben wird sie NIE über Claude, nie in der Admin-App und nie auf der Webseite –
 *                                  nur von der Besitzerin mit ihrem Update-Passkey auf der statischen Freigabe-Seite https://freigabe.<DOMAIN>;
 *                                  der Root-Agent prüft die WebAuthn-Bestätigung selbst.
 *   status_anfrage(id)             → wartet_auf_freigabe | freigegeben | abgelehnt | abgelaufen | wartet | laeuft | fertig | fehler | vom_server_abgelehnt
 * Regeln: nur die Besitzerin (MCC_OWNER_ONLY + Recht server.actions, 2FA, nie „Ansicht als Rolle“), Not-Aus sperrt alles, Wartung sperrt
 * Änderungen außer „Wartung aus“, Bremsen je Konto, Ausgaben geschwärzt (Geheimnisse, Tokens, Umgebungswerte, E-Mail-Adressen) und gekürzt,
 * jeder Aufruf im Protokoll (mcc_dispatch). Die Webseite (Web-Benutzer) bekommt dadurch keinen neuen Weg zu root: sie legt nur Auftragsdateien
 * mit Namen aus der festen Liste des Agents ab – wie die Admin-Zentrale.
 */
require_once __DIR__ . '/mcp_http.php';
require_once __DIR__ . '/mcpconn.php';

/** Dienste für Neustart und Protokoll (Teilmenge von SV_SERVICES und SERVICES im Agent – Test prüft das) */
const MCCA_SERVICES = ['nginx', 'apache2', 'php-fpm', 'mariadb', 'ghostnode-live', 'ghostnode-bot', 'ghostnode-hr', 'coturn', 'mumble-server', 'vsftpd', 'cron',
    'fail2ban', 'pelican-queue', 'pelican-wings', 'ghostnode-mastodon', 'postfix', 'rspamd'];
/** Werkzeug => [Auftrag für den Agent, Argument (fest oder aus der Eingabe), lesbarer Name] – nur lesende Aufträge */
const MCCA_READ_JOBS = [
    'pruefung'               => ['check', '', 'Prüfung (ghostnode check)'],
    'protokoll'              => ['logs', '*', 'Protokoll'],
    'tempo_status'           => ['tempo_status', '', 'Speedboost-Stand (ghostnode tempo status)'],
    'mastodon_status'        => ['mstdn_status', '', 'Mastodon-Zustand (ghostnode mastodon status)'],
    'mastodon_quelle_status' => ['mstdn_quelle', 'status', 'Mastodon-Quelle (ghostnode mastodon quelle status)'],
];
/** ⬆️ Teile für update_freigeben (gleich wie UF_TEILE in updfreigabe.php – Test prüft das; hier fest, damit die Werkzeugliste ohne das Modul auskommt) */
const UF_TEILE_MCP = ['webseite' => 'Webseite', 'mastodon' => 'Mastodon-Fork'];
const MCCA_OUT_LINES = 60;        // höchstens so viele Zeilen (der Agent behält ohnehin nur die letzten 60)
const MCCA_OUT_CHARS = 6000;      // höchstens so viele Zeichen Ausgabe je Antwort
const MCCA_LINE_CHARS = 300;      // je Zeile
const MCCA_JOB_TTL = 900;         // der Agent verwirft Aufträge, die älter als 15 Minuten sind
const MCCA_MAX_PENDING = 3;       // offene Lese-Aufträge je Konto

function mcca_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('mcca_schema', '') === '1' && in_array('mcc_actions', db_tables(site_db()), true)) return;
    $db = site_db();
    $db->exec("CREATE TABLE IF NOT EXISTS mcc_actions (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT NOT NULL UNIQUE, rid TEXT NOT NULL DEFAULT '', user_id INTEGER NOT NULL DEFAULT 0,
        family TEXT NOT NULL DEFAULT '', tool TEXT NOT NULL DEFAULT '', action TEXT NOT NULL DEFAULT '', arg TEXT NOT NULL DEFAULT '', zeilen INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mcc_actions_user ON mcc_actions (user_id, created)');
    set_setting('mcca_schema', '1');
}
function mcca_sv(): void {
    if (!function_exists('sv_status')) require_once APP_ROOT . '/inc/admin/server_tab.php';
    if (!function_exists('fg_create')) require_once __DIR__ . '/freigabe.php';
}

// ---------------------------------------------------------------- Schwärzen + Kürzen

/** Ausgabe des Servers für Claude: ohne Steuerzeichen, Geheimnisse, Tokens, Umgebungswerte, E-Mail-Adressen; Zeilen und Länge begrenzt */
function mcca_redact(string $s): string {
    $s = (string)preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', $s);
    $s = (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $s);
    $s = (string)preg_replace('/-----BEGIN [A-Z0-9 ]+-----.*?(-----END [A-Z0-9 ]+-----|$)/s', '[Schlüssel entfernt]', $s);
    $s = (string)preg_replace('#(\w+://)[^/\s:@]+:[^/\s@]+@#u', '$1•••@', $s);                                                      // Zugang in Adressen
    $s = (string)preg_replace('/\b(Bearer|Basic|Token|Bot)\s+[A-Za-z0-9._~+\/=-]{6,}/i', '$1 •••', $s);                            // Kopfzeilen
    $s = (string)preg_replace('/(?i)(pass(?:wor[dt])?|passwd|pwd|secret|geheimnis|token|api[-_]?key|apikey|auth\w*|cookie|session\w*|credential\w*|private[-_]?key|key)([^\n=:]{0,40}?)(\sset to\s|\s*[=:]\s*)([\'"]?)[^\s\'",;]{3,}/u',
        '$1$2$3$4•••', $s);                                                                                                         // name=wert / name: wert
    $s = (string)preg_replace('/\b([A-Z][A-Z0-9_]{2,})=(?!•••)\S+/', '$1=•••', $s);                                                // Umgebungswerte (FOO=bar)
    $s = (string)preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', '•••@•••', $s);                   // E-Mail-Adressen
    $s = (string)preg_replace_callback('/[A-Za-z0-9_+=-]{32,}/', fn($m) => preg_match('/\d/', $m[0]) && preg_match('/[A-Za-z]/', $m[0]) ? '•••' : $m[0], $s);   // lange Schlüssel/Tokens
    $s = (string)preg_replace('/\bgnm(at|rt)_\S+|\bgn[a-z]{1,3}_[A-Za-z0-9_-]{16,}/', '•••', $s);                                    // eigene Token-Formen
    return $s;
}
/** → [Text, gekürzt?] – nur die letzten $max Zeilen, je Zeile und gesamt begrenzt */
function mcca_cap(string $s, int $max = MCCA_OUT_LINES): array {
    $lines = preg_split('/\r?\n/', mcca_redact($s)) ?: [];
    while ($lines && trim((string)end($lines)) === '') array_pop($lines);
    $cut = count($lines) > $max;
    $lines = array_slice($lines, -max(1, $max));
    $lines = array_map(function ($l) use (&$cut) { if (mb_strlen($l) > MCCA_LINE_CHARS) { $cut = true; return mb_substr($l, 0, MCCA_LINE_CHARS) . '…'; } return $l; }, $lines);
    $out = implode("\n", $lines);
    if (mb_strlen($out) > MCCA_OUT_CHARS) { $out = mb_substr($out, -MCCA_OUT_CHARS); $cut = true; }
    return [$out, $cut];
}
/** ghostnode check: nur ✖/⚠-Zeilen und die Schlusszeile */
function mcca_check_summary(string $out): array {
    $keep = []; $fails = 0; $warns = 0;
    foreach (preg_split('/\r?\n/', mcca_redact($out)) ?: [] as $l) {
        $t = trim($l);
        if ($t === '') continue;
        if (str_contains($t, '✖')) { $keep[] = $t; if (!preg_match('/Prüfung\(en\) fehlgeschlagen/u', $t)) $fails++; }
        elseif (str_contains($t, '⚠')) { $keep[] = $t; $warns++; }
        elseif (str_contains($t, 'Alles in Ordnung')) $keep[] = $t;
    }
    [$txt, $cut] = mcca_cap(implode("\n", array_values(array_unique($keep))));
    return [$txt, $cut, $fails, $warns];
}

// ---------------------------------------------------------------- Prüfungen

function mcca_iso(int $t): string { return $t > 0 ? date('c', $t) : ''; }
/** Besitzerin + Superuser + Root-Agent – sonst verständlicher Fehler */
function mcca_require(array $u, bool $agent = true): void {
    $own = auth_account();
    if (!$own || (int)$own['id'] !== (int)$u['id'] || !empty($u['preview'])) throw new McpToolError('Nur die Besitzerin der Webseite darf Server-Aktionen benutzen.');
    mcca_sv();
    if ($agent && sv_status() === null) throw new McpToolError('Kein Root-Agent gefunden – Server-Aktionen gehen nur auf dem GhostNode-Root-Server.');
    if (!sv_is_superuser($u)) throw new McpToolError('Server-Aufträge gibt nur ein Superuser – auf dem Server als root: ghostnode superuser @' . (string)$u['username']);
}
function mcca_present_services(): array {
    $s = sv_status();
    return array_values(array_filter(array_map(fn($x) => is_array($x) ? (string)($x['name'] ?? '') : '', (array)($s['services'] ?? [])), fn($n) => in_array($n, MCCA_SERVICES, true)));
}
function mcca_new_id(): string { return bin2hex(random_bytes(8)); }
function mcca_row(string $id, int $uid): ?array {
    if (!preg_match('/^[0-9a-f]{16}$/', $id)) return null;
    mcca_schema();
    $st = site_db()->prepare('SELECT * FROM mcc_actions WHERE job_id = ? AND user_id = ?'); $st->execute([$id, $uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
function mcca_result(string $job): ?array {
    if (!preg_match('/^[0-9a-f]{16}$/', $job)) return null;
    $f = SV_DIR . '/results/' . $job . '.json';
    $j = @is_readable($f) ? json_decode((string)@file_get_contents($f, false, null, 0, 262144), true) : null;
    return is_array($j) ? $j : null;
}

// ---------------------------------------------------------------- lesen (direkt)

function mcca_dienste(array $u): array {
    mcca_require($u);
    $s = sv_status();
    $rows = [];
    foreach ((array)($s['services'] ?? []) as $x) {
        if (!is_array($x) || !preg_match('/^[a-z0-9@._-]{2,60}$/', (string)($x['name'] ?? ''))) continue;
        $n = (string)$x['name'];
        $rows[] = ['name' => $n, 'label' => (string)(SV_LABELS[$n] ?? $n), 'active' => (bool)($x['active'] ?? false), 'restartable' => in_array($n, MCCA_SERVICES, true)];
    }
    $down = array_values(array_filter($rows, fn($r) => !$r['active']));
    $age = time() - (int)($s['time'] ?? 0);
    return ['text' => count($rows) - count($down) . ' von ' . count($rows) . ' Diensten aktiv' . ($down ? ' · aus/gestört: ' . implode(', ', array_column($down, 'label')) : '') . ($age > 300 ? ' (Stand veraltet)' : '') . '.',
        'data' => ['checked' => mcca_iso((int)($s['time'] ?? 0)), 'stale' => $age > 300, 'services' => $rows, 'reboot_required' => !empty($s['reboot_required'])]];
}
function mcca_speicher(array $u): array {
    mcca_require($u);
    $s = sv_status();
    $mt = (float)($s['mem']['total'] ?? 0); $ma = (float)($s['mem']['avail'] ?? 0);
    $mem = ['total_bytes' => (int)$mt, 'available_bytes' => (int)$ma, 'used_pct' => $mt > 0 ? round(100 * ($mt - $ma) / $mt, 1) : null];
    $swap = ['total_bytes' => (int)($s['swap']['total'] ?? 0), 'free_bytes' => (int)($s['swap']['free'] ?? 0)];
    $disks = [];
    foreach (sv_disks($s) as $d) $disks[] = ['label' => mb_substr($d['label'], 0, 80), 'mount' => mb_substr($d['mount'], 0, 120), 'total_bytes' => (int)$d['total'], 'used_bytes' => (int)$d['used'],
        'free_bytes' => $d['free'] !== null ? (int)$d['free'] : null, 'used_pct' => $d['total'] > 0 ? round(100 * $d['used'] / $d['total'], 1) : null];
    $load = array_map('floatval', array_slice((array)($s['load'] ?? []), 0, 3));
    $txt = 'RAM ' . ($mem['used_pct'] ?? '?') . ' % belegt (' . sv_bytes($ma) . ' frei)';
    foreach ($disks as $d) $txt .= ' · ' . $d['label'] . ' ' . ($d['used_pct'] ?? '?') . ' %';
    return ['text' => $txt . ($load ? ' · Last ' . implode(' / ', $load) : '') . '.',
        'data' => ['checked' => mcca_iso((int)($s['time'] ?? 0)), 'memory' => $mem, 'swap' => $swap, 'disks' => $disks, 'load' => $load, 'cpus' => (int)($s['cpus'] ?? 0), 'uptime_s' => (int)($s['uptime'] ?? 0)]];
}

// ---------------------------------------------------------------- lesen über den Agent

function mcca_read_job(array $u, array $ctx, string $tool, array $a): array {
    mcca_require($u);
    [$action, $arg, $name] = MCCA_READ_JOBS[$tool];
    $zeilen = 0;
    if ($arg === '*') {   // protokoll: Dienst aus der festen Liste (Schema-enum, hier noch einmal)
        $arg = (string)($a['dienst'] ?? '');
        if (!in_array($arg, MCCA_SERVICES, true)) throw new McpToolError('Unbekannter Dienst.');
        if (!in_array($arg, mcca_present_services(), true)) throw new McpToolError('Diesen Dienst gibt es auf diesem Server nicht.');
        $zeilen = max(1, min(MCCA_OUT_LINES, (int)($a['zeilen'] ?? 40)));
        $name .= ' ' . (SV_LABELS[$arg] ?? $arg);
    }
    mcca_schema();
    $db = site_db(); $now = time(); $uid = (int)$u['id'];
    $st = $db->prepare("SELECT * FROM mcc_actions WHERE user_id = ? AND rid = '' AND created > ? ORDER BY id DESC"); $st->execute([$uid, $now - MCCA_JOB_TTL]);
    $open = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), function ($r) { $j = mcca_result((string)$r['job_id']); return $j === null || ($j['state'] ?? '') === 'läuft'; }));
    foreach ($open as $r) if ($r['action'] === $action && $r['arg'] === $arg && (int)$r['zeilen'] === $zeilen)
        return ['text' => 'Dieser Auftrag läuft schon (Kennung ' . $r['job_id'] . ') – Ergebnis mit status_anfrage abrufen.', 'data' => ['id' => (string)$r['job_id'], 'status' => 'wartet', 'existing' => true], 'audit' => $action . ' ' . $arg . ' → ' . $r['job_id'] . ' (läuft schon)'];
    if (count($open) >= MCCA_MAX_PENDING) throw new McpToolError('Es laufen schon ' . MCCA_MAX_PENDING . ' Aufträge – bitte erst deren Ergebnis abwarten (status_anfrage).');
    if (mcc_rate_over('akj|' . $uid, 6)) throw new McpToolError('Zu viele Aufträge – bitte eine Minute warten.');
    $id = mcca_new_id();
    try { sv_job_write($id, $action, $arg, (string)$u['username'], '', ['via' => 'claude']); }
    catch (InvalidArgumentException $e) { throw new McpToolError($e->getMessage()); }
    $db->prepare('INSERT INTO mcc_actions (job_id, rid, user_id, family, tool, action, arg, zeilen, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$id, '', $uid, mcc_tag((string)$ctx['family']), $tool, $action, $arg, $zeilen, $now]);
    return ['text' => $name . ': Auftrag angenommen (Kennung ' . $id . '). Der Server führt ihn innerhalb einer Minute aus – Ergebnis mit status_anfrage abrufen.',
        'data' => ['id' => $id, 'status' => 'wartet', 'action' => $name], 'audit' => $action . ($arg !== '' ? ' ' . $arg : '') . ' → ' . $id];
}

// ---------------------------------------------------------------- ändern (nur mit Freigabe)

/** Werkzeug + Eingabe → [Auftrag, Argument, lesbarer Name] (feste Liste; Eingaben sind schon gegen das Schema geprüft, hier noch einmal) */
function mcca_change_spec(string $tool, array $a): array {
    switch ($tool) {
        case 'backup_starten': return ['backup', '', '💾 Backup jetzt'];
        case 'update_starten': return ['update', '', '⬆ ghostnode update'];
        case 'dienst_neustarten':
            $d = (string)($a['dienst'] ?? '');
            if (!in_array($d, MCCA_SERVICES, true)) throw new McpToolError('Unbekannter Dienst.');
            if (!in_array($d, mcca_present_services(), true)) throw new McpToolError('Diesen Dienst gibt es auf diesem Server nicht.');
            return ['restart:' . $d, '', '↻ Neu starten: ' . (SV_LABELS[$d] ?? $d)];
        case 'wartung':
            $m = (string)($a['modus'] ?? '');
            if (!in_array($m, ['an', 'aus'], true)) throw new McpToolError('Modus: an oder aus.');
            return [FG_MAINT_ACTION, $m, '🛠 Wartungsmodus ' . $m];
        case 'mastodon_quelle':
            $q = (string)($a['quelle'] ?? '');
            if (!in_array($q, ['original', 'ghostnode'], true)) throw new McpToolError('Quelle: original oder ghostnode.');
            return ['mstdn_quelle', $q, 'Mastodon-Quelle: ' . $q];
    }
    throw new McpToolError('Unbekannte Aktion.');
}
function mcca_change(array $u, array $ctx, string $tool, array $a): array {
    mcca_require($u, true);
    [$action, $arg, $name] = mcca_change_spec($tool, $a);
    $maint = (bool)site_settings()['maintenance'];
    if ($action === FG_MAINT_ACTION && ($arg === 'an') === $maint) return ['text' => 'Der Wartungsmodus ist schon ' . $arg . ' – nichts zu tun.', 'data' => ['status' => 'unveraendert', 'maintenance' => $maint]];
    if ($maint && !($action === FG_MAINT_ACTION && $arg === 'aus')) throw new McpToolError('Wartungsmodus ist aktiv – über Claude geht gerade nur „Wartung aus“.');
    if (!fg_active()) throw new McpToolError('Auf dem Server ist kein Freigabe-Gerät eingetragen – ohne Bestätigung in der Admin-App gibt es keine Änderungen über Claude. Als root: ghostnode freigabe geraet add <fingerabdruck>');
    $uid = (int)$u['id'];
    mcca_schema(); fg_expire();
    foreach (fg_recent($uid, 50) as $r)   // gleiche Anfrage wartet schon → dieselbe Kennung
        if ($r['status'] === 'offen' && (int)$r['self_req'] === FG_SELF_CLAUDE && $r['action'] === $action && $r['arg'] === $arg && (int)$r['expires'] >= fg_now()) {
            $st = site_db()->prepare('SELECT job_id FROM mcc_actions WHERE rid = ? AND user_id = ?'); $st->execute([(string)$r['rid'], $uid]);
            if ($job = $st->fetchColumn()) return ['text' => 'Diese Anfrage wartet schon auf deine Freigabe (Kennung ' . $job . ', bis ' . date('H:i', (int)$r['expires']) . ').',
                'data' => ['id' => (string)$job, 'status' => 'wartet_auf_freigabe', 'expires' => mcca_iso((int)$r['expires']), 'existing' => true], 'audit' => $action . ' ' . $arg . ' → ' . $job . ' (wartet schon)'];
        }
    if (mcc_rate_over('akw|' . $uid, 5)) throw new McpToolError('Zu viele Änderungs-Anfragen – bitte eine Minute warten.');
    $id = mcca_new_id();
    try { $row = fg_create($u, $action, $arg, true, ['id' => $id, 'client' => (string)($ctx['client']['name'] ?? '')], true); }
    catch (InvalidArgumentException $e) { throw new McpToolError($e->getMessage()); }
    if ((string)$row['job_id'] !== $id) throw new McpToolError('Anfrage konnte nicht angelegt werden.');
    site_db()->prepare('INSERT INTO mcc_actions (job_id, rid, user_id, family, tool, action, arg, zeilen, created) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)')
       ->execute([$id, (string)$row['rid'], $uid, mcc_tag((string)$ctx['family']), $tool, $action, $arg, time()]);
    return ['text' => '🔐 ' . $name . ': wartet auf Freigabe. Bitte in der Admin-App (Handy/Uhr) unter „Freigaben“ bestätigen – gültig bis ' . date('H:i', (int)$row['expires'])
            . '. Kennung ' . $id . ' (Stand mit status_anfrage). Ohne deine Bestätigung passiert nichts.',
        'data' => ['id' => $id, 'status' => 'wartet_auf_freigabe', 'action' => $name, 'expires' => mcca_iso((int)$row['expires'])], 'audit' => $action . ($arg !== '' ? ' ' . $arg : '') . ' → Anfrage ' . $id];
}

/** ⬆️ Update-Freigabe anfragen (nur Anfrage – freigegeben wird nur mit dem Passkey der Besitzerin in der Zentrale) */
function mcca_update(array $u, array $ctx, array $a): array {
    mcca_require($u, true);
    require_once __DIR__ . '/updfreigabe.php';
    $teil = (string)($a['teil'] ?? ''); $sha = strtolower((string)($a['commit'] ?? ''));
    if (!isset(UF_TEILE[$teil])) throw new McpToolError('Teil: webseite oder mastodon.');
    if (!preg_match('/^[0-9a-f]{40}$/', $sha)) throw new McpToolError('Bitte den vollständigen Commit (40 Hex-Zeichen) angeben – nie einen gekürzten.');
    if ((bool)site_settings()['maintenance']) throw new McpToolError('Wartungsmodus ist aktiv – über Claude geht gerade nur „Wartung aus“.');
    $uid = (int)$u['id'];
    mcca_schema(); fg_expire();
    foreach (fg_recent($uid, 50) as $r)
        if ($r['status'] === 'offen' && (int)$r['self_req'] === FG_SELF_CLAUDE && $r['action'] === UF_ACTION && $r['arg'] === $teil . ' ' . $sha && (int)$r['expires'] >= fg_now()) {
            $st = site_db()->prepare('SELECT job_id FROM mcc_actions WHERE rid = ? AND user_id = ?'); $st->execute([(string)$r['rid'], $uid]);
            if ($job = $st->fetchColumn()) return ['text' => 'Diese Update-Anfrage wartet schon auf deinen Passkey (Kennung ' . $job . ', bis ' . date('H:i', (int)$r['expires']) . ').',
                'data' => ['id' => (string)$job, 'status' => 'wartet_auf_freigabe', 'expires' => mcca_iso((int)$r['expires']), 'existing' => true], 'audit' => UF_ACTION . ' ' . $teil . ' ' . $sha . ' → ' . $job . ' (wartet schon)'];
        }
    if (mcc_rate_over('akw|' . $uid, 5)) throw new McpToolError('Zu viele Änderungs-Anfragen – bitte eine Minute warten.');
    $id = mcca_new_id();
    try { $row = uf_request($u, $teil, $sha, true, ['id' => $id, 'client' => (string)($ctx['client']['name'] ?? '')]); }
    catch (InvalidArgumentException $e) { throw new McpToolError($e->getMessage()); }
    if ((string)$row['job_id'] !== $id) throw new McpToolError('Anfrage konnte nicht angelegt werden.');
    site_db()->prepare('INSERT INTO mcc_actions (job_id, rid, user_id, family, tool, action, arg, zeilen, created) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)')
       ->execute([$id, (string)$row['rid'], $uid, mcc_tag((string)$ctx['family']), 'update_freigeben', UF_ACTION, $teil . ' ' . $sha, time()]);
    return ['text' => '⬆️ Update ' . UF_TEILE[$teil] . ' → ' . substr($sha, 0, 12) . ': wartet auf Freigabe. Der Server legt das Angebot auf die Freigabe-Seite ' . (uf_info()['host'] ?: 'freigabe.<domain>') . ' – dort mit deinem Update-Passkey bestätigen (Link auch in der Admin-Zentrale → 🖥 Server → ⬆️ Update freigeben), gültig bis '
            . date('H:i', (int)$row['expires']) . '. Kennung ' . $id . ' (Stand mit status_anfrage). Claude kann nie selbst freigeben.',
        'data' => ['id' => $id, 'status' => 'wartet_auf_freigabe', 'action' => 'update_commit ' . $teil . ' ' . $sha, 'expires' => mcca_iso((int)$row['expires'])], 'audit' => UF_ACTION . ' ' . $teil . ' ' . $sha . ' → Anfrage ' . $id];
}

// ---------------------------------------------------------------- Stand einer Anfrage

const MCCA_STATUS_TEXT = ['wartet_auf_freigabe' => '⏳ wartet auf deine Freigabe in der Admin-App', 'freigegeben' => '✅ freigegeben – der Server holt den Auftrag innerhalb einer Minute ab',
    'abgelehnt' => '❌ abgelehnt', 'abgelaufen' => '⌛ abgelaufen (keine Entscheidung bzw. nicht abgeholt)', 'wartet' => '⏳ wartet auf den Server (innerhalb einer Minute)',
    'laeuft' => '▶ läuft', 'fertig' => '✔ fertig', 'fehler' => '✖ mit Fehler beendet', 'vom_server_abgelehnt' => '✖ vom Server abgelehnt'];

function mcca_status(array $u, string $id): array {
    $own = auth_account();
    if (!$own || (int)$own['id'] !== (int)$u['id']) throw new McpToolError('Nur die Besitzerin der Webseite darf Server-Aktionen benutzen.');
    mcca_sv();
    $row = mcca_row($id, (int)$u['id']);
    if (!$row) throw new McpToolError('Anfrage nicht gefunden.');
    $now = time();
    $data = ['id' => (string)$row['job_id'], 'tool' => (string)$row['tool'], 'action' => fg_label((string)$row['action']) . ((string)$row['arg'] !== '' ? ' ' . (string)$row['arg'] : ''), 'created' => mcca_iso((int)$row['created'])];
    $status = '';
    if ((string)$row['rid'] !== '') {
        fg_expire(); fg_sync();
        if ((string)$row['action'] === 'update_commit') { require_once __DIR__ . '/updfreigabe.php'; uf_sync(); }   // ⬆️ Ergebnis des Agents (Angebot/Update)
        $ap = fg_row((string)$row['rid']);
        if (!$ap) $status = 'abgelaufen';
        else {
            $data['expires'] = mcca_iso((int)$ap['expires']);
            if ((int)$ap['decided'] > 0) $data['decided'] = mcca_iso((int)$ap['decided']);
            if ($ap['status'] === 'offen') $status = 'wartet_auf_freigabe';
            elseif ($ap['status'] === 'abgelehnt' || $ap['status'] === 'abgelaufen') $status = (string)$ap['status'];
            elseif ($ap['agent_state'] === 'angewendet') { $status = 'fertig'; $data['note'] = mcca_redact((string)$ap['agent_note']); }
            elseif ($ap['agent_state'] === 'Fehler') { $status = 'fehler'; $data['note'] = mcca_redact((string)$ap['agent_note']); }
            else $status = 'freigegeben';
        }
    }
    if ($status === '' || $status === 'freigegeben') {
        $j = mcca_result((string)$row['job_id']);
        if ($j === null) $status = $status === 'freigegeben' ? 'freigegeben' : ((int)$row['created'] < $now - MCCA_JOB_TTL ? 'abgelaufen' : 'wartet');
        else {
            $st = (string)($j['state'] ?? '');
            $status = $st === 'läuft' ? 'laeuft' : ($st === 'ok' ? 'fertig' : ($st === 'abgelehnt' ? 'vom_server_abgelehnt' : 'fehler'));
            if (!empty($j['started'])) $data['started'] = mcca_iso((int)$j['started']);
            if (!empty($j['finished'])) $data['finished'] = mcca_iso((int)$j['finished']);
            if (isset($j['rc']) && is_int($j['rc'])) $data['rc'] = $j['rc'];
            $out = (string)($j['out'] ?? '');
            if ($out !== '') {
                if ((string)$row['action'] === 'check' && $status !== 'vom_server_abgelehnt') {
                    [$txt, $cut, $f, $w] = mcca_check_summary($out);
                    $data += ['output' => $txt, 'output_truncated' => $cut, 'failed' => $f, 'warnings' => $w, 'output_kind' => 'nur ✖/⚠-Zeilen'];
                } else {
                    [$txt, $cut] = mcca_cap($out, (int)$row['zeilen'] > 0 ? (int)$row['zeilen'] : MCCA_OUT_LINES);
                    $data += ['output' => $txt, 'output_truncated' => $cut];
                }
            }
        }
    }
    $data['status'] = $status;
    $data['status_text'] = MCCA_STATUS_TEXT[$status] ?? $status;
    $txt = $data['action'] . ': ' . $data['status_text'] . (isset($data['rc']) ? ' (rc ' . $data['rc'] . ')' : '') . (($data['output'] ?? '') !== '' ? "\n" . $data['output'] : '');
    return ['text' => $txt, 'data' => $data, 'audit' => $data['id'] . ' → ' . $status];
}

// ---------------------------------------------------------------- Werkzeuge

function mcca_tools(array $user, array $ctx): array {
    $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    $job = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
    $rw = ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false];
    $none = ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false];
    $svc = ['type' => 'string', 'enum' => MCCA_SERVICES, 'description' => 'Dienst aus der festen Liste: ' . implode(', ', MCCA_SERVICES)];
    $r = fn(string $tool) => fn($a) => mcca_read_job($user, $ctx, $tool, $a);
    $w = fn(string $tool) => fn($a) => mcca_change($user, $ctx, $tool, $a);
    $wn = ' Ändert den Server erst, wenn die Besitzerin in der Admin-App freigibt (10 Minuten gültig) – Claude kann nie selbst freigeben. Antwort: Kennung für status_anfrage.';
    return [
        ['name' => 'dienste', 'title' => 'Dienste', 'scope' => 'aktionen.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mcca_dienste($user),
         'description' => 'Zustand der Server-Dienste (aktiv/aus) laut Root-Agent (jede Minute aktualisiert). Nur lesen.'],
        ['name' => 'speicher', 'title' => 'Speicher und RAM', 'scope' => 'aktionen.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mcca_speicher($user),
         'description' => 'RAM, Swap, Plattenbelegung je Dateisystem, Last und Laufzeit. Nur lesen.'],
        ['name' => 'pruefung', 'title' => 'Prüfung starten', 'scope' => 'aktionen.read', 'annotations' => $job, 'inputSchema' => $none, 'handler' => $r('pruefung'),
         'description' => 'Startet „ghostnode check“ (ändert nichts). Ergebnis mit status_anfrage: nur die ✖/⚠-Zeilen und die Schlusszeile.'],
        ['name' => 'protokoll', 'title' => 'Protokoll lesen', 'scope' => 'aktionen.read', 'annotations' => $job, 'handler' => $r('protokoll'),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['dienst'],
            'properties' => ['dienst' => $svc, 'zeilen' => ['type' => 'integer', 'minimum' => 1, 'maximum' => MCCA_OUT_LINES, 'description' => 'letzte Zeilen (1–' . MCCA_OUT_LINES . ', Standard 40)']]],
         'description' => 'Letzte Zeilen des Protokolls eines Dienstes aus der festen Liste (keine freien Pfade). Geheimnisse und E-Mail-Adressen geschwärzt. Ergebnis mit status_anfrage.'],
        ['name' => 'tempo_status', 'title' => 'Speedboost-Stand', 'scope' => 'aktionen.read', 'annotations' => $job, 'inputSchema' => $none, 'handler' => $r('tempo_status'),
         'description' => '„ghostnode tempo status“: welche Speedboost-Punkte an sind. Ergebnis mit status_anfrage.'],
        ['name' => 'mastodon_status', 'title' => 'Mastodon-Zustand', 'scope' => 'aktionen.read', 'annotations' => $job, 'inputSchema' => $none, 'handler' => $r('mastodon_status'),
         'description' => '„ghostnode mastodon status“. Ergebnis mit status_anfrage.'],
        ['name' => 'mastodon_quelle_status', 'title' => 'Mastodon-Quelle', 'scope' => 'aktionen.read', 'annotations' => $job, 'inputSchema' => $none, 'handler' => $r('mastodon_quelle_status'),
         'description' => '„ghostnode mastodon quelle status“: offizielle Abbilder oder GhostNode-Fork. Ergebnis mit status_anfrage.'],
        ['name' => 'status_anfrage', 'title' => 'Stand einer Anfrage', 'scope' => 'aktionen.read', 'annotations' => $ro, 'handler' => fn($a) => mcca_status($user, (string)$a['id']),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id'], 'properties' => ['id' => ['type' => 'string', 'pattern' => '^[0-9a-f]{16}$', 'description' => 'Kennung aus einer Antwort']]],
         'description' => 'Stand einer Anfrage: wartet_auf_freigabe, freigegeben, abgelehnt, abgelaufen, wartet, laeuft, fertig, fehler oder vom_server_abgelehnt – mit gekürzter, geschwärzter Ausgabe.'],
        ['name' => 'backup_starten', 'title' => 'Backup starten', 'scope' => 'aktionen.write', 'annotations' => $rw, 'inputSchema' => $none, 'handler' => $w('backup_starten'),
         'description' => 'Server-Backup jetzt starten (ghostnode-backup).' . $wn],
        ['name' => 'dienst_neustarten', 'title' => 'Dienst neu starten', 'scope' => 'aktionen.write', 'annotations' => $rw, 'handler' => $w('dienst_neustarten'),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['dienst'], 'properties' => ['dienst' => $svc]],
         'description' => 'Einen Dienst aus der festen Liste neu starten.' . $wn],
        ['name' => 'wartung', 'title' => 'Wartungsmodus', 'scope' => 'aktionen.write', 'annotations' => $rw, 'handler' => $w('wartung'),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['modus'], 'properties' => ['modus' => ['type' => 'string', 'enum' => ['an', 'aus'], 'description' => 'an oder aus']]],
         'description' => 'Wartungsmodus der Webseite an- oder ausschalten (Besucher sehen dann die Wartungsseite).' . $wn],
        ['name' => 'update_starten', 'title' => 'ghostnode update', 'scope' => 'aktionen.write', 'annotations' => $rw, 'inputSchema' => $none, 'handler' => $w('update_starten'),
         'description' => '„ghostnode update“: Webseite, Dienste und Installer auf den neuesten geprüften Stand bringen.' . $wn],
        ['name' => 'update_freigeben', 'title' => 'Update eines bestimmten Commits anfragen', 'scope' => 'aktionen.write', 'annotations' => $rw, 'handler' => fn($a) => mcca_update($user, $ctx, $a),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['teil', 'commit'], 'properties' => [
            'teil' => ['type' => 'string', 'enum' => array_keys(UF_TEILE_MCP), 'description' => 'webseite = Webseite (mit Installer), mastodon = GhostNode-Fork von Mastodon'],
            'commit' => ['type' => 'string', 'pattern' => '^[0-9a-f]{40}$', 'description' => 'vollständiger Commit (40 Hex-Zeichen), neuer als der installierte Stand, auf dem Zweig']]],
         'description' => 'Fragt ein Update auf genau diesen Commit an. Freigegeben wird es NUR von der Besitzerin mit ihrem Update-Passkey auf der eigenen Freigabe-Seite des Servers (nicht in der Admin-App, nicht auf der Webseite, nie über Claude); der Server prüft die Bestätigung selbst. Antwort: Kennung für status_anfrage.'],
        ['name' => 'mastodon_quelle', 'title' => 'Mastodon-Quelle umschalten', 'scope' => 'aktionen.write', 'annotations' => $rw, 'handler' => $w('mastodon_quelle'),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['quelle'], 'properties' => ['quelle' => ['type' => 'string', 'enum' => ['original', 'ghostnode'], 'description' => 'original = offizielle Abbilder, ghostnode = eigener signierter Fork']]],
         'description' => '„ghostnode mastodon quelle original|ghostnode“ (kann bauen und Mastodon neu starten).' . $wn],
    ];
}
