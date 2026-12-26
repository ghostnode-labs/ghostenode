<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6 Erweiterte Protokolle (Besitzerin, 2026-12-04) – zwei getrennte Ströme plus Versand nach Discord über den GhostNode-Bot.
 *
 *  • Ereignis-Log (event_log): Betrieb, Dienste, Sicherheit, Fehler – einheitliches Format: Zeit, Bereich, Aktion, wer, Ziel, Ergebnis,
 *    Stufe (info|warn|error). Jeder bisherige audit()-Aufruf landet automatisch auch hier (Bereich wird aus dem Text abgeleitet).
 *  • Audit-Log (admin_audit): wer hat was in der Verwaltung getan (Rechte, Rollen, Banne, Einstellungen, Freigaben). NUR ANHÄNGEN:
 *    dieser Code ändert und löscht dort nichts (einzige Ausnahme: Pseudonymisieren bei einer Kontolöschung, log_audit_pseudonym); jede Zeile trägt eine SHA-256-Kette (prev_hash → row_hash; wird nie neu berechnet), log_audit_verify()
 *    zeigt nachträgliche Änderungen an. Zeilen kommen aus log_admin() und aus audit()-Aufrufen bei Verwaltungs-Aktionen in admin.php.
 *  • Das alte Protokoll (audit_log) bleibt unverändert bestehen – alte Einträge gehen nicht verloren, die Ansicht „📜 Protokoll“ bleibt.
 *
 * Nie im Log: Passwörter, Schlüssel/Tokens (log_scrub maskiert typische Muster), Mail-Inhalte, volle IP-Adressen (nur gekürzt: a.b.c.x
 * bzw. die ersten drei IPv6-Gruppen). 🔞-Ereignisse werden markiert (nsfw = 1) und nach Discord nur in den 18+-Kanal geschickt (in Discord
 * als altersbeschränkt markiert, gewählt nur mit 🔞 18+-Moderator) – maskiert „🔞 ***“ plus Klartext-Teil, den der Bot nur im live bestätigten
 * altersbeschränkten Kanal ausgibt (Besitzerin 2026-12-20; Einzelheiten nur nach LOG_NSFW_DETAIL_OK). Ohne 18+-Kanal und bei Not-Aus gar nicht.
 *
 * Versand: Warteschlange log_outbox → botlink_call('log', …) (signiert, Schlüssel „siteapi-v1“), sofort oder gesammelt alle N Minuten,
 * Wiederholung mit wachsender Wartezeit, nach 3 Tagen aufgegeben. Einstellungen je Strom und je Bereich (Kanal, an/aus, Mindest-Stufe, Sammeln).
 */
require_once __DIR__ . '/site.php';

/** Bereiche: Kennung => [Symbol, Name] */
const LOG_AREAS = [
    'bann'         => ['🚫', 'Bann & Sperren'],
    'anmeldung'    => ['🔑', 'Anmeldungen'],
    'rechte'       => ['🛡️', 'Rechte & Rollen'],
    'benutzer'     => ['👥', 'Benutzer'],
    'einstellung'  => ['⚙️', 'Einstellungen'],
    'mastodon'     => ['🐘', 'Mastodon'],
    'mail'         => ['✉️', 'Mail'],
    'panel'        => ['🎮', 'Panel'],
    'firewall'     => ['🧱', 'Firewall'],
    'backup'       => ['💾', 'Backups'],
    'profilbilder' => ['🖼', 'Profilbilder'],
    'social'       => ['🌐', 'GhostSocial API'],
    'nexus'        => ['🥽', 'Nexus'],
    'discord'      => ['💬', 'Discord'],
    'inhalte'      => ['🗂️', 'Inhalte & Moderation'],
    'warnliste'    => ['🚩', 'Warnliste & Mod-Meldungen'],   // 9.9: Nexus-Warnliste (sichtbare Warnungen, Einsprüche, Admin) → z. B. Mod-Kanal in Discord
    'nsfw'         => ['🔞', '18+'],
    'system'       => ['🛰️', 'System'],
];
const LOG_LEVELS = ['info' => 0, 'warn' => 1, 'error' => 2];
const LOG_LEVEL_NAMES = ['info' => 'Info', 'warn' => 'Warnung', 'error' => 'Fehler'];
const LOG_RESULTS = ['ok', 'fehler', 'abgelehnt'];
const LOG_DIGEST_STEPS = [0 => 'sofort', 5 => 'alle 5 min', 15 => 'alle 15 min', 60 => 'stündlich', 1440 => 'täglich'];
const LOG_GIVE_UP = 3 * 86400;
const LOG_IP_KEEP_DAYS = 90;   // altes Protokoll (audit_log): volle IP-Adresse und Browser-Kennung nach so vielen Tagen leeren (Speicherbegrenzung, Art. 5 Abs. 1 lit. e DSGVO)

/** Bereich aus dem Text eines alten audit()-Aufrufs ableiten (erste passende Regel gewinnt) */
function log_area_guess(string $action, string $detail = ''): string {
    $t = mb_strtolower($action . ' ' . $detail);
    $rules = [
        'nsfw' => '/🔞|18\+|nsfw|verified 18/u',
        'bann' => '/\bbann|gebannt|sperre (gesetzt|aufgehoben|verlängert)|bann-umgehung/u',
        'anmeldung' => '/login|anmeld|abmeld|logout|2fa|zwei-faktor|passkey|sicherheitsschlüssel|sitzung/u',
        'rechte' => '/\brolle|rechte|recht |superuser|rootadmin|freigabe/u',
        'mastodon' => '/mastodon|iftas|fediverse/u',
        'mail' => '/mail|postfach|mailcow/u',
        'panel' => '/pelican|gameserver|panel/u',
        'firewall' => '/firewall|\bport/u',
        'backup' => '/backup|sicherung/u',
        'profilbilder' => '/profilbild|avatar/u',
        'social' => '/social api/u',
        'discord' => '/discord|bot\b/u',
        'nexus' => '/nexus|vrchat|vrc/u',
        'benutzer' => '/benutzer|konto|registr|einladung/u',
        'einstellung' => '/einstellung|wartung|ankündigung|system/u',
        'inhalte' => '/seite|beitrag|poster|marktplatz|moderation|meldung|plugin/u',
    ];
    foreach ($rules as $area => $re) if (preg_match($re, $t)) return $area;
    return 'system';
}

/** 🔞-Ereignis? (Bereich nsfw oder typische Kennzeichen im Text) */
function log_is_nsfw(string $text, string $area = ''): bool {
    return $area === 'nsfw' || (bool)preg_match('/🔞|18\+|\bnsfw\b|verified 18|adult/iu', $text);
}

/** Geheimnisse und Adressen maskieren: API-Schlüssel/Tokens, lange Hex-/Base64-Folgen, Passwort-Angaben, E-Mail-Adressen, volle IPs */
function log_scrub(string $s, int $max = 500): string {
    $s = preg_replace('/\b(gn[a-z]_)[0-9a-f]{8,}\b/i', '$1…', $s);
    $s = preg_replace('/\b(Bearer|Token|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 •••', $s);
    $s = preg_replace('/((?:passwor[dt]|pass|pw|secret|geheimnis|schlüssel|key|token)\s*[:=]\s*)\S+/iu', '$1•••', $s);
    $s = preg_replace('/\b[0-9a-f]{24,}\b/i', '•••', $s);
    $s = preg_replace_callback('/\b[A-Za-z0-9_-]{40,}\b/', fn($m) => preg_match('/^(usr|wrld|avtr|grp|file)_[0-9a-f-]{36}$/', $m[0]) ? $m[0] : '•••', $s);   // VRChat-IDs sind keine Geheimnisse
    $s = preg_replace_callback('/\b([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+\.[A-Za-z]{2,})\b/', fn($m) => $m[1] . '…@' . $m[2], $s);
    return mb_substr(trim(log_mask_ips((string)$s)), 0, $max);
}

/** volle IP-Adressen (IPv4 und IPv6) in einem Text kürzen; Uhrzeiten, Versionen u. Ä. mit Doppelpunkten bleiben */
function log_mask_ips(string $s): string {
    $s = (string)preg_replace_callback('/(?<![0-9a-z:.])(?:[0-9a-f]{0,4}:){2,7}(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f]{0,4})(?![0-9a-z:])/i', fn($m) => preg_match('/[0-9a-f]/i', $m[0]) ? (log_ip_part($m[0]) ?: $m[0]) : $m[0], $s);
    return (string)preg_replace('/\b(\d{1,3}\.\d{1,3}\.\d{1,3})\.\d{1,3}\b/', '$1.x', $s);
}

/** IP-Adresse gekürzt (nie voll im Log): 203.0.113.x · 2001:db8:1::/48 */
function log_ip_part(string $ip): string {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return preg_replace('/\.\d+$/', '.x', $ip);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = inet_pton($ip);
        $g = array_slice(str_split(bin2hex($bin), 4), 0, 3);
        return implode(':', array_map(fn($x) => ltrim($x, '0') ?: '0', $g)) . '::/48';
    }
    return '';
}

function log_level(string $l): string {
    $l = strtolower($l);
    if ($l === 'security') return 'warn';
    if (in_array($l, ['fehler', 'err'], true)) return 'error';
    return isset(LOG_LEVELS[$l]) ? $l : 'info';
}

/** gemeinsame Aufbereitung einer Zeile */
function log_row(string $area, string $action, array $o): array {
    $u = $o['user'] ?? null;
    if ($u === null && !array_key_exists('actor', $o) && function_exists('current_user')) { try { $u = current_user(); } catch (Throwable $e) { $u = null; } }
    $area = isset(LOG_AREAS[$area]) ? $area : log_area_guess($action, (string)($o['detail'] ?? ''));
    $detail = (string)($o['detail'] ?? '');
    if (($via = (string)($GLOBALS['__log_via'] ?? '')) !== '') $detail = trim($detail . ' · ' . $via, ' ·');   // Admin-App: „über Admin-App (Gerät …)“
    $detail = log_scrub($detail);
    $target = log_scrub((string)($o['target'] ?? ''), 160);
    $action = log_scrub($action, 120);
    $result = in_array($o['result'] ?? 'ok', LOG_RESULTS, true) ? (string)($o['result'] ?? 'ok') : 'ok';
    $nsfw = !empty($o['nsfw']) || log_is_nsfw($action . ' ' . $detail . ' ' . $target, $area);
    return [
        'ts' => (int)($o['ts'] ?? time()), 'area' => $area, 'action' => $action,
        'actor_id' => isset($o['actor_id']) ? (int)$o['actor_id'] : (isset($u['id']) ? (int)$u['id'] : null),
        'actor' => mb_substr((string)($o['actor'] ?? ($u['username'] ?? '')), 0, 60), 'target' => $target, 'result' => $result,
        'level' => log_level((string)($o['level'] ?? 'info')), 'detail' => $detail, 'nsfw' => $nsfw ? 1 : 0,
    ];
}

/** Eintrag ins Ereignis-Log → id (0, wenn die Tabelle fehlt). $o: actor, actor_id, user, target, result, level, detail, nsfw, ts */
function log_event(string $area, string $action, array $o = []): int {
    try {
        $r = log_row($area, $action, $o);
        $raw = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $ip = ($raw === '' || preg_match('/^(127\.|::1$)/', $raw)) ? '' : log_ip_part($raw);   // Kommandozeile/Root-Script: keine IP
        $db = site_db();
        $db->prepare('INSERT INTO event_log (ts, area, action, actor_id, actor, target, result, level, detail, nsfw, ip_part) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$r['ts'], $r['area'], $r['action'], $r['actor_id'], $r['actor'], $r['target'], $r['result'], $r['level'], $r['detail'], $r['nsfw'], $ip]);
        $id = (int)$db->lastInsertId();
        log_queue('event', $id, $r);
        return $id;
    } catch (Throwable $e) { return 0; }
}

/** Prüfsumme einer Audit-Zeile (Kette) */
function log_audit_hash(string $prev, array $r): string {
    return hash('sha256', implode("\x1f", [$prev, $r['ts'], $r['area'], $r['action'], (string)$r['actor_id'], $r['actor'], $r['target'], $r['result'], $r['level'], $r['detail'], $r['nsfw']]));
}

/**
 * Eintrag ins Audit-Log (nur anhängen) → id.
 * Atomar auch bei gleichzeitigen Schreibern: (1) Sperre – MySQL/MariaDB GET_LOCK, SQLite BEGIN IMMEDIATE (Schreibsperre der Datei);
 * (2) die Datenbank selbst erzwingt die Kette: prev_hash ist UNIQUE (Migration 10) – wer mit einem veralteten Vorgänger schreibt,
 * scheitert und versucht es mit dem neuen Ende noch einmal (bis zu 10 Mal). So kann die Kette nie verzweigen.
 */
function log_admin(string $area, string $action, array $o = []): int {
    try {
        $r = log_row($area, $action, $o);
        $db = site_db();
        $mysql = db_is_mysql();
        $lock = $mysql ? 'gn_audit_' . substr(sha1($db->globalPrefix ?? ''), 0, 12) : '';
        for ($try = 0; $try < 10; $try++) {
            $own = false; $locked = false;
            try {
                if ($mysql) { $st = $db->rawQuery("SELECT GET_LOCK('" . $lock . "', 5)"); $locked = (int)$st->fetchColumn() === 1; $st->closeCursor(); }
                elseif (!$db->inTransaction()) { $db->rawExec('BEGIN IMMEDIATE'); $own = true; }
                $prev = (string)($db->query('SELECT row_hash FROM admin_audit ORDER BY id DESC LIMIT 1')->fetchColumn() ?: '');
                $h = log_audit_hash($prev, $r);
                $db->prepare('INSERT INTO admin_audit (ts, area, action, actor_id, actor, target, result, level, detail, nsfw, prev_hash, row_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                   ->execute([$r['ts'], $r['area'], $r['action'], $r['actor_id'], $r['actor'], $r['target'], $r['result'], $r['level'], $r['detail'], $r['nsfw'], $prev, $h]);
                $id = (int)$db->lastInsertId();
                if ($own) { $db->rawExec('COMMIT'); $own = false; }
                if ($locked) { $db->rawQuery("SELECT RELEASE_LOCK('" . $lock . "')")->closeCursor(); $locked = false; }
                log_queue('audit', $id, $r);
                return $id;
            } catch (Throwable $e) {
                if ($own) { try { $db->rawExec('ROLLBACK'); } catch (Throwable $x) { /* schon zu */ } }
                if ($locked) { try { $db->rawQuery("SELECT RELEASE_LOCK('" . $lock . "')")->closeCursor(); } catch (Throwable $x) { /* egal */ } }
                usleep(random_int(5000, 40000) * ($try + 1));   // Konflikt (anderer Schreiber war schneller) oder Datei gesperrt → neu lesen
            }
        }
    } catch (Throwable $e) { /* Protokoll darf nie die Seite stoppen */ }
    return 0;
}

/** Nachweise der Pseudonymisierung (nur anhängen): je geänderter Zeile die neue Prüfsumme und der Audit-Eintrag, der sie festhält – keine Personendaten */
function log_audit_red_schema(): void {
    $db = site_db();
    $db->exec('CREATE TABLE IF NOT EXISTS admin_audit_red (id INTEGER PRIMARY KEY AUTOINCREMENT, audit_id INTEGER NOT NULL, entry_id INTEGER NOT NULL, hash TEXT NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_admin_audit_red ON admin_audit_red (entry_id, audit_id)');
}
const LOG_RED_ACTION = 'Audit-Log pseudonymisiert (Kontolöschung)';
/** Felder einer Zeile, die in die Prüfsumme eingehen */
function log_audit_fields(array $row): array {
    return ['ts' => (int)$row['ts'], 'area' => (string)$row['area'], 'action' => (string)$row['action'], 'actor_id' => $row['actor_id'] === null ? null : (int)$row['actor_id'],
            'actor' => (string)$row['actor'], 'target' => (string)$row['target'], 'result' => (string)$row['result'], 'level' => (string)$row['level'], 'detail' => (string)$row['detail'], 'nsfw' => (int)$row['nsfw']];
}
/** Prüfsumme über alle Zeilen eines Vorgangs [audit_id => hash] (in Blöcken, damit log_scrub sie nicht für ein Geheimnis hält) */
function log_audit_red_sum(array $rows): string {
    ksort($rows); $s = '';
    foreach ($rows as $id => $h) $s .= $id . ':' . $h . "\n";
    return implode(' ', str_split(hash('sha256', $s), 16));
}

/**
 * EINZIGE Ausnahme vom „nur anhängen“ (Art. 17 DSGVO, inc/modules/konto_loeschen.php): Name/ID eines gelöschten Kontos durch ein Pseudonym ersetzen.
 * Die Kette wird dabei NIE neu berechnet: prev_hash/row_hash jeder Zeile bleiben die ursprünglichen Werte (ein früher notiertes Kettenende gilt weiter).
 * Geändert wird nur der Text der betroffenen Zeilen; ihre neue Prüfsumme steht in admin_audit_red, und ein neuer, selbst verketteter Eintrag hält Zahl und
 * Gesamt-Prüfsumme fest. log_audit_verify() nimmt eine geänderte Zeile nur mit diesem Nachweis an. Passte eine Zeile schon vorher nicht zu ihrer Prüfsumme,
 * bekommt sie keinen Nachweis und bleibt auffällig (nichts überdecken).
 * $map bekommt jede Zeile und gibt sie (geändert) zurück; $where/$args grenzen die Zeilen vorab ein. Wirft bei Fehlern (nichts geändert) → Zahl der Zeilen.
 */
function log_audit_pseudonym(callable $map, string $label, string $where = '1 = 1', array $args = []): int {
    log_audit_red_schema();   // vor der Transaktion (MySQL: CREATE beendet sie)
    $db = site_db();
    $mysql = db_is_mysql();
    $lock = $mysql ? 'gn_audit_' . substr(sha1($db->globalPrefix ?? ''), 0, 12) : '';
    $own = false; $locked = false; $n = 0; $red = [];
    try {
        if ($mysql) {
            $st = $db->rawQuery("SELECT GET_LOCK('" . $lock . "', 10)"); $locked = (int)$st->fetchColumn() === 1; $st->closeCursor();
            if (!$locked) throw new RuntimeException('Audit-Log gerade belegt');
        }
        if (!$db->inTransaction()) { $db->beginTransaction(); $own = true; }
        $db->exec('UPDATE admin_audit_red SET hash = hash WHERE id = 0');   // SQLite: Schreibsperre holen, bevor gelesen wird
        $st = $db->prepare('SELECT * FROM admin_audit WHERE ' . $where . ' ORDER BY id'); $st->execute($args);
        $up = $db->prepare('UPDATE admin_audit SET action = ?, actor_id = ?, actor = ?, target = ?, detail = ? WHERE id = ?');
        $last = $db->prepare('SELECT hash FROM admin_audit_red WHERE audit_id = ? ORDER BY id DESC LIMIT 1');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $r = log_audit_fields($row);
            $new = $map($r);
            if ($new === $r) continue;
            $up->execute([$new['action'], $new['actor_id'], $new['actor'], $new['target'], $new['detail'], $row['id']]); $n++;
            $h = log_audit_hash((string)$row['prev_hash'], $r);
            if ($h !== (string)$row['row_hash']) { $last->execute([$row['id']]); $l = (string)$last->fetchColumn(); $last->closeCursor(); if ($h !== $l) continue; }
            $red[(int)$row['id']] = log_audit_hash((string)$row['prev_hash'], $new);
        }
        if ($n > 0) {
            $eid = log_admin('system', LOG_RED_ACTION, ['actor' => 'System', 'actor_id' => null, 'target' => $label, 'level' => count($red) === $n ? 'info' : 'warn',
                'detail' => $n . ' Zeile(n) · Prüfsumme ' . log_audit_red_sum($red) . (count($red) === $n ? '' : ' · ' . ($n - count($red)) . ' davon passten schon vorher nicht zur Kette')]);
            if ($eid <= 0) throw new RuntimeException('Audit-Log: Nachweis ließ sich nicht schreiben');
            $ins = $db->prepare('INSERT INTO admin_audit_red (audit_id, entry_id, hash) VALUES (?, ?, ?)');
            foreach ($red as $id => $h) $ins->execute([$id, $eid, $h]);
        }
        if ($own) { $db->commit(); $own = false; }
    } catch (Throwable $e) {
        if ($own) { try { $db->rollBack(); } catch (Throwable $x) { /* schon zu */ } }
        throw $e;
    } finally {
        if ($locked) { try { $db->rawQuery("SELECT RELEASE_LOCK('" . $lock . "')")->closeCursor(); } catch (Throwable $x) { /* egal */ } }
    }
    return $n;
}

/**
 * Kette des Audit-Logs prüfen → ['ok' => bool, 'rows' => n, 'bad' => erste auffällige id oder 0, 'red' => belegt pseudonymisierte Zeilen].
 * Eine Zeile, deren Text nicht zur ursprünglichen Prüfsumme passt, gilt nur mit Nachweis (log_audit_pseudonym) – und nur, wenn alle Nachweise dieses Vorgangs
 * zusammen die Gesamt-Prüfsumme ergeben, die im verketteten Eintrag steht.
 */
function log_audit_verify(): array {
    $prev = ''; $n = 0; $bad = 0; $used = 0; $last = []; $sets = []; $entry = [];
    try {
        foreach (site_db()->query('SELECT audit_id, entry_id, hash FROM admin_audit_red ORDER BY id') as $x) {
            $last[(int)$x['audit_id']] = (string)$x['hash']; $sets[(int)$x['entry_id']][(int)$x['audit_id']] = (string)$x['hash'];
        }
    } catch (Throwable $e) { /* noch nie pseudonymisiert */ }
    foreach (site_db()->query('SELECT * FROM admin_audit ORDER BY id') as $row) {
        $n++; $id = (int)$row['id'];
        $h = log_audit_hash((string)$row['prev_hash'], log_audit_fields($row));
        $own = hash_equals($h, (string)$row['row_hash']);
        if (!$own && isset($last[$id]) && hash_equals($last[$id], $h)) $used++;
        elseif (!$own) $bad = $id;
        if ((string)$row['prev_hash'] !== $prev) $bad = $id;
        if ($bad) return ['ok' => false, 'rows' => $n, 'bad' => $bad, 'red' => $used];
        if (isset($sets[$id]) && $own && (string)$row['action'] === LOG_RED_ACTION) $entry[$id] = (string)$row['detail'];
        $prev = (string)$row['row_hash'];
    }
    foreach ($sets as $eid => $rows)
        if (!isset($entry[$eid]) || max(array_keys($rows)) >= $eid || !str_contains($entry[$eid], log_audit_red_sum($rows))) return ['ok' => false, 'rows' => $n, 'bad' => (int)min(array_keys($rows)), 'red' => $used];
    return ['ok' => true, 'rows' => $n, 'bad' => 0, 'red' => $used];
}

/** Verwaltungs-Aktion? (POST mit „action“ in admin.php, nicht der eigene Bereich „Mein Konto“) */
function log_is_admin_request(): bool {
    if (!empty($GLOBALS['__log_admin_ctx'])) return true;   // Aktion über die Admin-App (adminapi.php, signiert und geprüft)
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return false;   // Kommandozeile hat keine Anfrage-Methode
    if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'admin.php') return false;
    $act = (string)($_POST['action'] ?? '');
    if ($act === '' || in_array($act, ['logout', 'preview_end'], true)) return false;
    return ($_POST['tab'] ?? '') !== 'account';
}

/** Von audit() aufgerufen: jeder alte Eintrag auch ins Ereignis-Log, Verwaltungs-Aktionen zusätzlich ins Audit-Log */
function log_from_audit(string $action, string $detail, string $level, ?array $u): void {
    if (!empty($GLOBALS['__log_no_mirror'])) return;
    $o = ['detail' => $detail, 'level' => $level, 'actor_id' => isset($u['id']) ? (int)$u['id'] : null, 'actor' => (string)($u['username'] ?? ''),
          'result' => preg_match('/fehlgeschlagen|fehler/iu', $action) ? 'fehler' : (preg_match('/abgelehnt|verweigert|gesperrt/iu', $action) ? 'abgelehnt' : 'ok')];
    $area = log_area_guess($action, $detail);
    log_event($area, $action, $o);
    if ($u && !empty($u['id']) && log_is_admin_request()) log_admin($area, $action, $o);
}

/**
 * Ein Vorgang, der in ALLE passenden Protokolle gehört (z. B. Bann): altes Protokoll (für die bisherige Ansicht), Ereignis-Log und –
 * wenn $admin – Audit-Log. Ohne Doppel-Einträge über den audit()-Spiegel.
 */
function log_record(string $area, string $action, array $o = [], bool $admin = true): void {
    $GLOBALS['__log_no_mirror'] = true;
    try {
        $u = isset($o['actor']) ? ['id' => $o['actor_id'] ?? null, 'username' => $o['actor']] : null;
        audit($action, trim(((string)($o['target'] ?? '') !== '' ? $o['target'] . ' · ' : '') . (string)($o['detail'] ?? ''), ' ·'), (string)($o['level'] ?? 'info') === 'info' ? 'info' : 'security', $u);
    } finally { $GLOBALS['__log_no_mirror'] = false; }
    log_event($area, $action, $o);
    if ($admin) log_admin($area, $action, $o);
}
/**
 * Wie log_record, aber für 18+-Vorgänge mit Personenbezug (Verified 18+ vergeben/entziehen, Ausweis-Prüfung; Lead 2026-12-11):
 * Einzelheiten (Ziel, Notiz, Grund) NUR ins Ereignis-Log und – $admin – ins Audit-Log, beide als 18+ markiert (maskiert, nach Discord
 * nur „🔞 ***“). Das alte audit_log (für audit.view unmaskiert sichtbar) bekommt nur „🔞 ***“ – ohne Person, Ziel oder Text.
 */
function log_record_nsfw(string $action, array $o = [], bool $admin = true): void {
    $o['nsfw'] = 1;
    $lvl = (string)($o['level'] ?? 'info');
    $GLOBALS['__log_no_mirror'] = true;
    try { audit('🔞 ***', '', $lvl === 'info' ? 'info' : 'security', ['id' => null, 'username' => '']); }
    finally { $GLOBALS['__log_no_mirror'] = false; }
    try { log_event('nsfw', $action, $o); if ($admin) log_admin('nsfw', $action, $o); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}

// ---------------------------------------------------------------- Versand nach Discord

/** Einstellungen (Einstellung „log_discord“, JSON) mit Vorgaben */
function log_discord_conf(): array {
    $d = ['streams' => ['audit' => ['on' => false, 'channel' => '', 'min' => 'info', 'digest' => 0], 'event' => ['on' => false, 'channel' => '', 'min' => 'warn', 'digest' => 0]],
          'areas' => [], 'nsfw_channel' => ''];
    $j = json_decode(setting('log_discord', ''), true);
    if (!is_array($j)) return $d;
    foreach (['audit', 'event'] as $s) $d['streams'][$s] = log_discord_norm((array)($j['streams'][$s] ?? []), $d['streams'][$s]);
    foreach ((array)($j['areas'] ?? []) as $a => $c) if (isset(LOG_AREAS[$a]) && is_array($c)) $d['areas'][$a] = log_discord_norm($c, ['on' => true, 'channel' => '', 'min' => 'info', 'digest' => 0]) + ['inherit' => !empty($c['inherit'])];
    $d['nsfw_channel'] = preg_match('/^\d{15,22}$/', (string)($j['nsfw_channel'] ?? '')) ? (string)$j['nsfw_channel'] : '';
    return $d;
}
function log_discord_norm(array $c, array $def): array {
    return ['on' => (bool)($c['on'] ?? $def['on']), 'channel' => preg_match('/^\d{15,22}$/', (string)($c['channel'] ?? '')) ? (string)$c['channel'] : '',
            'min' => isset(LOG_LEVELS[$c['min'] ?? '']) ? (string)$c['min'] : $def['min'], 'digest' => isset(LOG_DIGEST_STEPS[(int)($c['digest'] ?? -1)]) ? (int)$c['digest'] : (int)$def['digest']];
}

/**
 * Textkanäle des Discord-Servers der Webseite über den Bot (Aktion „channels“).
 * Rückgabe: ['ok' => bool, 'channels' => [['id','name','nsfw'(bool)], …]]; Bot nicht erreichbar → ok=false.
 */
function log_discord_channels(): array {
    try {
        require_once APP_ROOT . '/inc/modules/botlink.php';
        $r = botlink_call('channels');
    } catch (Throwable $e) { return ['ok' => false, 'channels' => []]; }
    $out = [];
    foreach ((array)($r['channels'] ?? []) as $c) {
        if (!is_array($c) || !preg_match('/^\d{15,22}$/', (string)($c['id'] ?? ''))) continue;
        $out[] = ['id' => (string)$c['id'], 'name' => mb_substr((string)($c['name'] ?? ''), 0, 100), 'nsfw' => ($c['nsfw'] ?? false) === true];
    }
    return ['ok' => true, 'channels' => $out];
}

/** Einstellungen speichern (aus dem Formular der Zentrale) */
function log_discord_save(array $in, ?array $who = null): array {
    $c = ['streams' => [], 'areas' => [], 'nsfw_channel' => trim((string)($in['nsfw_channel'] ?? ''))];
    foreach (['audit', 'event'] as $s) $c['streams'][$s] = log_discord_norm((array)($in['streams'][$s] ?? []), ['on' => false, 'channel' => '', 'min' => 'info', 'digest' => 0]);
    foreach ((array)($in['areas'] ?? []) as $a => $v) {
        if (!isset(LOG_AREAS[$a]) || !is_array($v) || ($v['mode'] ?? 'inherit') === 'inherit') continue;
        $c['areas'][$a] = log_discord_norm(['on' => ($v['mode'] ?? '') === 'own'] + $v, ['on' => false, 'channel' => '', 'min' => 'info', 'digest' => 0]);
    }
    foreach ($c['streams'] as $k => $v) if ($v['on'] && $v['channel'] === '') throw new InvalidArgumentException('Für das ' . ($k === 'audit' ? 'Audit-Log' : 'Ereignis-Log') . ' fehlt die Kanal-ID.');
    foreach ($c['areas'] as $k => $v) if ($v['on'] && $v['channel'] === '' && $c['streams']['event']['channel'] === '') throw new InvalidArgumentException('Für den Bereich „' . LOG_AREAS[$k][1] . '“ fehlt die Kanal-ID (oder beim Ereignis-Log einen Kanal eintragen).');
    if ($c['nsfw_channel'] !== '' && !preg_match('/^\d{15,22}$/', $c['nsfw_channel'])) throw new InvalidArgumentException('Die 18+-Kanal-ID ist ungültig (nur Ziffern).');
    // 18+-Kanal: nur ein in Discord als 18+ (altersbeschränkt) markierter Kanal; Leeren immer erlaubt (Sicherheits-Richtung), unverändert ohne Botabfrage,
    // sonst nur mit 2FA-Anmeldung + wirksamem 🔞 18+-Moderator (adult_stepup_require: Besitzerin/RootAdmin/adult.moderate mit eigenem Verified 18+, kein Not-Aus) – fail closed
    if ($c['nsfw_channel'] !== '' && $c['nsfw_channel'] !== log_discord_conf()['nsfw_channel']) {
        require_once APP_ROOT . '/inc/modules/age18acc.php';
        if (!$who) throw new InvalidArgumentException('Den 18+-Kanal ändert nur ein angemeldetes Konto.');
        try { adult_stepup_require($who, [], 'den 18+-Log-Kanal'); } catch (Acc18Error $e) { throw new InvalidArgumentException($e->getMessage()); }
        $L = log_discord_channels();
        if (!$L['ok']) throw new InvalidArgumentException('Der 18+-Kanal kann gerade nicht geprüft werden (Bot nicht erreichbar) – bitte später nochmal versuchen.');
        $okNsfw = false;
        foreach ($L['channels'] as $ch) if ($ch['id'] === $c['nsfw_channel'] && $ch['nsfw']) { $okNsfw = true; break; }
        if (!$okNsfw) throw new InvalidArgumentException('Dieser Kanal ist in Discord nicht als 18+ (altersbeschränkt) markiert.');
    }
    $old18 = log_discord_conf()['nsfw_channel'];
    set_setting('log_discord', json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($c['nsfw_channel'] !== $old18) log_drop_nsfw('18+-Kanal geändert', $c['nsfw_channel']);   // Wartendes nie in den abgewählten Kanal
    log_record('einstellung', 'Log-Versand nach Discord geändert', ['actor_id' => $who['id'] ?? null, 'actor' => (string)($who['username'] ?? ''),
        'detail' => 'Audit: ' . ($c['streams']['audit']['on'] ? 'an' : 'aus') . ' · Ereignisse: ' . ($c['streams']['event']['on'] ? 'an' : 'aus') . ' · ' . count($c['areas']) . ' Bereich(e) eigen · 18+-Kanal ' . ($c['nsfw_channel'] !== '' ? 'gesetzt' : 'keiner')]);
    return log_discord_conf();
}

/**
 * Wohin geht ein Eintrag? → ['channel' => …, 'digest' => Minuten] oder null (nicht senden).
 * Audit-Strom: eigene Einstellung. Ereignis-Strom: Bereich mit eigener Einstellung, sonst die des Stroms.
 * 🔞: nur in den 18+-Kanal (ohne Kanal mit Freigabe → nie), Mindest-Stufe/Ein-Aus gelten trotzdem.
 */
function log_route(string $stream, string $area, string $level, bool $nsfw, ?array $conf = null): ?array {
    $conf = $conf ?? log_discord_conf();
    $c = $conf['streams'][$stream] ?? null;
    if ($stream === 'event' && isset($conf['areas'][$area])) $c = $conf['areas'][$area] + ['channel' => ''];
    if (!$c || empty($c['on'])) return null;
    if ((LOG_LEVELS[$level] ?? 0) < (LOG_LEVELS[$c['min']] ?? 0)) return null;
    $ch = $c['channel'] !== '' ? $c['channel'] : (string)($conf['streams'][$stream]['channel'] ?? '');
    if ($nsfw) { if (setting('discord_nsfw_off', '') === '1') return null; $ch = $conf['nsfw_channel']; }   // Not-Aus: keine 18+-Ereignisse
    if ($ch === '') return null;
    return ['channel' => $ch, 'digest' => (int)$c['digest']];
}

function log_queue(string $stream, int $id, array $r): void {
    if ($id <= 0 || $r['action'] === LOG_ROOT_ACTION) return;
    try {
        $rt = log_route($stream, $r['area'], $r['level'], (bool)$r['nsfw']);
        if (!$rt) return;
        $now = time();
        $due = $rt['digest'] > 0 ? (int)(ceil(($now + 1) / ($rt['digest'] * 60)) * $rt['digest'] * 60) : $now;
        site_db()->prepare('INSERT INTO log_outbox (stream, entry_id, area, channel, nsfw, digest, created, due) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                 ->execute([$stream, $id, $r['area'], $rt['channel'], (int)$r['nsfw'], $rt['digest'], $now, $due]);
    } catch (Throwable $e) { /* Versand darf nie das Protokoll stoppen */ }
}

/**
 * 🔞 Klartext nach Discord: „detail“ nur bei 18+-Vorgängen, deren Einzelheiten nachweislich nur Schalter, Zahlen, Codes oder Schlüssel-Namen sind
 * (Prüfung 2026-12-20). Alle anderen 18+-Vorgänge (manuelle Vergabe/Entzug von Verified 18+ bzw. 18++ mit Nachweis-Notiz, Ausweis-Prüfung,
 * Antworten auf Anträge, Vorlagen-Meldungen mit Melder-ID, über audit() als 18+ erkannte Einträge, künftige Aufrufer …) gehen ohne „detail“
 * hinaus – fail closed: Neues kommt erst nach Prüfung auf diese Liste.
 */
const LOG_NSFW_DETAIL_OK = ['Ghost18: ', '18+-Auszeit: ', 'Telegram 18+: ', 'Regeln 18+: ', '18+ GhostStrip Chat: ', '🔞 GhostStrip Chat: ', 'GhostBot Telegram: '];
function log_nsfw_detail_ok(string $action): bool {
    foreach (LOG_NSFW_DETAIL_OK as $p) if (strncmp($action, $p, strlen($p)) === 0) return true;
    return false;
}

/**
 * Eintrag für Discord (nie IPs). 🔞: standardmäßig nur „🔞 ***“; zusätzlich der „klartext“-Teil (Aktion, wer, Ziel, Ergebnis; „detail“ nur nach
 * LOG_NSFW_DETAIL_OK) – der Bot gibt ihn NUR aus, wenn er den Zielkanal live als altersbeschränkt bestätigt und 18+ nicht abgeschaltet ist; sonst „🔞 ***“.
 */
function log_discord_entry(array $row): array {
    if (!empty($row['nsfw'])) {
        $act = (string)$row['action'];
        return ['ts' => (int)$row['ts'], 'area' => 'nsfw', 'action' => '🔞 ***', 'actor' => '', 'target' => '', 'result' => '', 'level' => (string)$row['level'], 'detail' => '',
            'klartext' => ['area' => 'nsfw', 'area_label' => LOG_AREAS['nsfw'][1] ?? 'nsfw', 'action' => mb_substr($act, 0, 120), 'actor' => mb_substr((string)$row['actor'], 0, 60),
                           'target' => mb_substr((string)$row['target'], 0, 160), 'result' => (string)$row['result'],
                           'detail' => log_nsfw_detail_ok($act) ? mb_substr((string)$row['detail'], 0, 300) : '']];
    }
    return ['ts' => (int)$row['ts'], 'area' => (string)$row['area'], 'area_label' => LOG_AREAS[$row['area']][1] ?? $row['area'], 'action' => (string)$row['action'], 'actor' => (string)$row['actor'],
            'target' => (string)$row['target'], 'result' => (string)$row['result'], 'level' => (string)$row['level'], 'detail' => mb_substr((string)$row['detail'], 0, 300)];
}

/** Not-Aus der Webseite – frisch aus der Datenbank (setting() ist je Anfrage zwischengespeichert; ein langer Lauf sähe ihn sonst nicht). Im Zweifel: an. */
function log_panic_now(): bool {
    try {
        $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?');
        $st->execute(['discord_nsfw_off']);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v === '1';
    } catch (Throwable $e) { return true; }
}
/** Offene 18+-Einträge der Warteschlange verwerfen (Not-Aus, 18+-Kanal geändert/geleert) → Anzahl; $keepChannel ≠ '' behält die für diesen Kanal */
function log_drop_nsfw(string $why, string $keepChannel = ''): int {
    try {
        $sql = 'UPDATE log_outbox SET sent = -1, err = ? WHERE sent = 0 AND nsfw = 1';
        $p = [mb_substr($why, 0, 200)];
        if ($keepChannel !== '') { $sql .= ' AND channel <> ?'; $p[] = $keepChannel; }
        $st = site_db()->prepare($sql); $st->execute($p);
        return $st->rowCount();
    } catch (Throwable $e) { return 0; }
}

/** Fällige Einträge senden (Aufgabe „logs“). Für Tests: $send = function (array $data): void – sonst botlink_call('log', …). */
function log_send_due(int $limit = 200, ?callable $send = null): string {
    $db = site_db(); $now = time();
    // 🔞 Not-Aus: alle offenen 18+-Einträge verwerfen (auch noch nicht fällige) – nie, auch später nicht, senden.
    // 18+-Kanal geändert oder geleert: Einträge für den alten Kanal verwerfen (nie in einen abgewählten Kanal).
    $n18 = log_discord_conf()['nsfw_channel'];
    $panic = log_panic_now();
    if ($panic) log_drop_nsfw('Not-Aus');
    else log_drop_nsfw('18+-Kanal geändert', $n18);   // leer → alle offenen 18+-Einträge
    $st = $db->prepare('SELECT * FROM log_outbox WHERE sent = 0 AND due <= ? AND next_try <= ? ORDER BY id LIMIT ' . max(1, min(1000, $limit)));
    $st->execute([$now, $now]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 'nichts zu senden';
    if ($send === null) {
        require_once APP_ROOT . '/inc/modules/botlink.php';
        $send = function (array $d) { botlink_call('log', $d); };
    }
    $groups = [];
    foreach ($rows as $k => $r) if ((int)$r['nsfw'] && ($panic || $n18 === '' || (string)$r['channel'] !== $n18)) unset($rows[$k]);
    foreach ($rows as $r) $groups[$r['stream'] . '|' . $r['channel'] . '|' . (int)$r['digest'] . '|' . (int)$r['nsfw']][] = $r;
    $ok = 0; $bad = 0;
    foreach ($groups as $g) {
        $first = $g[0];
        $table = $first['stream'] === 'audit' ? 'admin_audit' : 'event_log';
        foreach (array_chunk($g, (int)$first['digest'] > 0 ? 50 : 10) as $chunk) {
            $entries = [];
            foreach ($chunk as $q) {
                $e = $db->prepare('SELECT * FROM ' . $table . ' WHERE id = ?'); $e->execute([(int)$q['entry_id']]);
                if ($row = $e->fetch(PDO::FETCH_ASSOC)) { $x = log_discord_entry($row); if (!(int)$first['nsfw']) unset($x['klartext']); $entries[] = $x; }   // Klartext nie in normale Ströme
            }
            $ids = array_map(fn($q) => (int)$q['id'], $chunk);
            $in = implode(',', $ids);
            if ((int)$first['nsfw'] && log_panic_now()) { log_drop_nsfw('Not-Aus'); continue; }   // Not-Aus während des Laufs
            try {
                if ($entries) $send(['stream' => (string)$first['stream'], 'channel' => (string)$first['channel'], 'nsfw' => (bool)$first['nsfw'], 'digest' => (int)$first['digest'] > 0, 'entries' => $entries]);
                $db->exec('UPDATE log_outbox SET sent = ' . $now . ", err = '' WHERE id IN (" . $in . ')');
                $ok += count($chunk);
            } catch (Throwable $ex) {
                $bad += count($chunk);
                $msg = mb_substr(log_scrub($ex->getMessage(), 200), 0, 200);
                foreach ($chunk as $q) {
                    $tries = (int)$q['tries'] + 1;
                    $gone = $now - (int)$q['created'] > LOG_GIVE_UP;
                    $db->prepare('UPDATE log_outbox SET tries = ?, next_try = ?, err = ?, sent = ? WHERE id = ?')
                       ->execute([$tries, $now + min(3600, 60 * (2 ** min(6, $tries))), $msg, $gone ? -1 : 0, (int)$q['id']]);
                }
            }
        }
    }
    return $ok . ' gesendet' . ($bad ? ', ' . $bad . ' warten auf Wiederholung' : '');
}

/** Stand der Warteschlange für die Zentrale */
function log_outbox_stats(): array {
    $db = site_db();
    return ['open' => (int)$db->query('SELECT COUNT(*) FROM log_outbox WHERE sent = 0')->fetchColumn(),
            'failed' => (int)$db->query('SELECT COUNT(*) FROM log_outbox WHERE sent = -1')->fetchColumn(),
            'retry' => (int)$db->query('SELECT COUNT(*) FROM log_outbox WHERE sent = 0 AND tries > 0')->fetchColumn(),
            'last_err' => (string)($db->query("SELECT err FROM log_outbox WHERE err <> '' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: '')];
}

/** Aufbewahrung von Ereignis-Log und altem Protokoll in Tagen (Einstellung „audit_keep_days“, mindestens 30) */
function log_keep_days(): int { return max(30, (int)setting('audit_keep_days', '365')); }

/** Altes Protokoll (audit_log): IP-Adresse und Browser-Kennung nach LOG_IP_KEEP_DAYS leeren (im Text „detail“ kürzen, z. B. bei Mail-Programmen), Einträge nach der eingestellten Frist löschen → gelöschte Zeilen */
function log_prune_audit(): int {
    $db = site_db();
    $old = "(ip <> '' OR agent <> '') AND ts < datetime('now','localtime','-" . LOG_IP_KEEP_DAYS . " days')";
    $up = $db->prepare('UPDATE audit_log SET detail = ? WHERE id = ?');
    foreach ($db->query("SELECT id, detail FROM audit_log WHERE " . $old . " AND (detail LIKE '%.%.%.%' OR detail LIKE '%:%:%')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = log_mask_ips((string)$r['detail']);
        if ($d !== (string)$r['detail']) $up->execute([$d, (int)$r['id']]);
    }
    $db->exec("UPDATE audit_log SET ip = '', agent = '' WHERE " . $old);
    return (int)$db->exec("DELETE FROM audit_log WHERE ts < datetime('now','localtime','-" . log_keep_days() . " days')");
}

/**
 * Aufräumen: Ereignis-Log nach der eingestellten Frist, gesendete/aufgegebene Warteschlangen-Zeilen nach 30 Tagen.
 * Das Audit-Log (admin_audit) nie: seine Prüfsummen-Kette beginnt beim ersten Eintrag, jedes Löschen würde log_audit_verify() brechen.
 */
function log_cleanup(): int {
    $db = site_db();
    $st = $db->prepare('DELETE FROM event_log WHERE ts < ?'); $st->execute([time() - log_keep_days() * 86400]); $n = $st->rowCount();
    $st = $db->prepare('DELETE FROM log_outbox WHERE sent <> 0 AND created < ?'); $st->execute([time() - 30 * 86400]);
    return $n + $st->rowCount();
}

/** diese Zeilen (Bildnummern zurückgehaltener Community-Bilder) sehen nur Besitzerin und RootAdmin; sie gehen auch nie nach Discord */
const LOG_ROOT_ACTION = 'Community: Bild gesperrt, Datei zurückgehalten';
/** Abfrage für die Ansichten. $f: q, area, level, result, actor, from, to (Y-m-d), page */
function log_query(string $stream, array $f, int $per = 50): array {
    $table = $stream === 'audit' ? 'admin_audit' : 'event_log';
    $w = []; $a = []; $me = function_exists('current_user') ? current_user() : null;
    require_once __DIR__ . '/roles.php';
    if (!$me || !roles_is_owner($me)) { $w[] = 'action <> ?'; $a[] = LOG_ROOT_ACTION; }
    if (($q = trim((string)($f['q'] ?? ''))) !== '') { $w[] = '(action LIKE ? OR detail LIKE ? OR target LIKE ? OR actor LIKE ?)'; array_push($a, "%$q%", "%$q%", "%$q%", "%$q%"); }
    if (isset(LOG_AREAS[$f['area'] ?? ''])) { $w[] = 'area = ?'; $a[] = $f['area']; }
    if (isset(LOG_LEVELS[$f['level'] ?? ''])) { $w[] = 'level = ?'; $a[] = $f['level']; }
    if (in_array($f['result'] ?? '', LOG_RESULTS, true)) { $w[] = 'result = ?'; $a[] = $f['result']; }
    if (($ac = trim((string)($f['actor'] ?? ''))) !== '') { $w[] = 'actor = ?'; $a[] = $ac; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['from'] ?? ''))) { $w[] = 'ts >= ?'; $a[] = strtotime($f['from'] . ' 00:00:00'); }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['to'] ?? ''))) { $w[] = 'ts <= ?'; $a[] = strtotime($f['to'] . ' 23:59:59'); }
    if ($hide = array_values(array_map(fn($i) => 'Meldung #' . (int)$i, $f['hide_reports'] ?? []))) {   // Meldungen, die die lesende Person selbst betreffen
        $w[] = 'target NOT IN (' . implode(',', array_fill(0, count($hide), '?')) . ')'; array_push($a, ...$hide);
    }
    $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $db = site_db();
    $c = $db->prepare('SELECT COUNT(*) FROM ' . $table . $where); $c->execute($a); $total = (int)$c->fetchColumn();
    $page = max(1, (int)($f['page'] ?? 1));
    $st = $db->prepare('SELECT * FROM ' . $table . $where . ' ORDER BY id DESC LIMIT ' . (int)$per . ' OFFSET ' . (($page - 1) * $per));
    $st->execute($a);
    return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per))];
}
