<?php
/**
 * Voice 2.0 (Etappe 6) – Sprachräume auf dem eigenen Mumble-Server: Kanäle, Rechte, Einmal-Tokens, Abgleich.
 * Plan: App-Repo docs/VOICE2-PLAN.md. Die App (apps/vrc-nexus/backend/voice2.js) holt über die GhostID (gno_-Token):
 *
 *   POST api.php?r=voice/token     → {host, port, username, password: "gnv1.<payload>.<mac>", expires, ttl, panic_default}
 *                                    payload = base64url(JSON {v, uid, name, groups[], iat, exp, jti, aud}),
 *                                    mac = base64url(HMAC-SHA256(GN_VOICE_AUTH_SECRET, "gnv1." + payload)); 120 s, einmalig, aud = Sprach-Host.
 *   GET  api.php?r=voice/channels  → {channels: [{id, mumble_id, parent, parent_mumble_id, name, kind, adult, position, can_speak, can_moderate}], …}
 *                                    nur Kanäle, die das Konto sehen darf (gleiche Regeln wie die ACL); 18+ nur mit gn_v18.
 *                                    Voice-Admins: ?view=all|self|member|role:<id>|club:<id>|vrcgroup:<grp_…> (Standard all).
 *   GET  api.php?r=voice/sync      → für den Authenticator-Dienst (Server zu Server, eigener Schlüssel GN_VOICE_SYNC_SECRET,
 *   POST api.php?r=voice/sync        Signatur X-GN-Voice-Time + X-GN-Voice-Signature): Kanalbaum + ACL, Gruppen je Person,
 *                                    Server-Einstellungen; POST {op:"map"} meldet Mumble-Kanal-IDs, {op:"consume"} verbraucht ein Token.
 *
 * Gruppen (nur der Authenticator vergibt sie): gn_user, gn_admin (Recht voice.admin), gn_mod (voice.moderate), gn_role_<Rollen-ID>,
 * gn_club_<Club-ID> / gn_club_<Club-ID>_mod (Owner+Mod), gn_ev_<Event-ID> (offener Event-Raum), gn_vrcg_<VRChat-Gruppe> (zwischengespeichert), gn_v18 (Verified 18+ UND NSFW-Freigabe).
 * Club- und Event-Räume (Zugang, Namen am Server): clubvoice.php.
 * Gäste ohne GhostID: nie (kein Token, keine Kanalliste). Geheimnisse nur aus der Umgebung bzw. data/keys/voice.json – nie aus Git/DB.
 * Tokens stehen nur als SHA-256 der jti in voice_tokens; das Token selbst wird nirgends gespeichert oder protokolliert.
 * Tabellen in der Site-Datenbank (SQLite oder MySQL über die Db-Übersetzung); Einrichtung/Migration über vo_schema().
 * Version 2: Anwesenheit (nur Jetzt-Zustand), Befehle, Sperren; Club-Sprachräume in der Community-DB (clubs.php cl_voice_schema).
 */
require_once __DIR__ . '/webapi.php';   // WaError, wa_permissions, nw_rate_over

const VO_SCHEMA = '3';
const VO_TTL = 120;                   // Sekunden, die ein Sprach-Token gilt
const VO_EXT_TTL = 300;               // … als Code für ein Mumble-Programm (voiceext.php; der Dienst lehnt über 600 s ab, token.py MAX_TTL)
const VO_UID_OFFSET = 1000000;        // Mumble-user_id = Versatz + GhostNode-ID (keine Kollision mit SuperUser/Registrierungen)
const VO_SYNC_WINDOW = 300;           // erlaubte Uhrabweichung beim Abgleich (Sekunden)
const VO_PAYLOAD_MAX = 2900;          // Länge des base64url-Payloads (App prüft ≤ 3000)
const VO_GROUP_RX = '/^gn_[a-z0-9_]{1,60}$/';
const VO_MAX_LIST = 50;               // Gruppen je Liste (sehen/sprechen/moderieren)
const VO_SYNC_MAX_BODY = 800000;      // Byte: größte Anfrage an voice/sync (VO_LIVE_MAX_USERS Personen zu je ~100 Byte + Bestätigungen; unter 1 MB = nginx-Vorgabe)
const VO_LIVE_MAX_USERS = 5000;       // Personen je „live“-Meldung (wie max_users höchstens)
const VO_LIVE_MAX_DONE = 500;         // Befehls-Bestätigungen je „live“-Meldung
const VO_KINDS = ['public' => 'Öffentlich', 'club' => 'Club', 'event' => 'Event', 'vrcgroup' => 'VRChat-Gruppe', 'role' => 'Webseiten-Rolle', 'adult' => '18+', 'manual' => 'Eigener Kanal'];
const VO_PANIC = ['mute' => 'Mikro stumm + 18+-Kanäle verlassen (Standard)', 'disconnect' => 'Voice ganz trennen'];
const VO_DEFAULTS = [
    'enabled' => '1', 'host' => '', 'port' => '64738', 'panic_default' => 'mute',
    'auto_club' => '1', 'auto_vrcgroup' => '1', 'auto_role' => '1', 'vrcgroup_min' => '2',
    'welcome' => 'Willkommen in den GhostNode-Sprachräumen. Verbindung verschlüsselt, nicht Ende-zu-Ende.', 'bandwidth' => '72000', 'max_users' => '100',
    'token_rate' => '10', 'sync_ips' => '127.0.0.1,::1', 'foreign_clients' => 'admin', 'auto_last' => '0', 'last_sync' => '0',
];
/** Gäste ohne Konto sind fest aus (Entscheidung der Besitzerin) – kein Schalter, nur Anzeige */
const VO_GUESTS = false;

class VoError extends WaError {}

function vo_db(): PDO { return site_db(); }

/** Tabellen anlegen / migrieren (Version in settings.voice_schema) */
function vo_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = vo_db();
    if (setting('voice_schema', '0') === VO_SCHEMA && in_array('voice_locks', db_tables($db), true)) return;
    // Migration 1
    $db->exec("CREATE TABLE IF NOT EXISTS voice_settings (k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT '')");
    $db->exec("CREATE TABLE IF NOT EXISTS voice_channels (id INTEGER PRIMARY KEY AUTOINCREMENT, mumble_id INTEGER NOT NULL DEFAULT -1, parent INTEGER NOT NULL DEFAULT 0,
        name TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'manual', ref TEXT NOT NULL DEFAULT '', auto INTEGER NOT NULL DEFAULT 0, custom INTEGER NOT NULL DEFAULT 0,
        see TEXT NOT NULL DEFAULT '[]', speak TEXT NOT NULL DEFAULT '[]', moderate TEXT NOT NULL DEFAULT '[]', adult INTEGER NOT NULL DEFAULT 0,
        position INTEGER NOT NULL DEFAULT 0, descr TEXT NOT NULL DEFAULT '', archived INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS voice_tokens (jti_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, host TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0,
        expires INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0, used_at INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_voice_tokens_exp ON voice_tokens (expires)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_voice_tokens_user ON voice_tokens (user_id, created)');
    $db->exec("CREATE TABLE IF NOT EXISTS voice_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, user_id INTEGER NOT NULL DEFAULT 0, action TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_voice_audit_at ON voice_audit (at)');
    // Zwischenspeicher: VRChat-Gruppen je Konto (VRChat-API beim Ausstellen wäre zu langsam/rate-limitiert; Aufgabe „voice“ füllt ihn)
    $db->exec("CREATE TABLE IF NOT EXISTS voice_vrcgroups (user_id INTEGER NOT NULL, grp_id TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, grp_id))");
    // Migration 2 (rein ergänzend). Anwesenheit: nur der Jetzt-Zustand, nie ein Verlauf (gcvoice.php gv_presence). channel_id = voice_channels.id
    // Eine Zeile je Konto genügt: murmur lässt je user_id nur eine Verbindung zu und trennt die ältere („Disconnecting ghost“), auch App ↔ Browser.
    // Im Moment des Wechsels kann eine Meldung beide Sitzungen enthalten → beim Schreiben ersetzen, nie doppelt einfügen.
    $db->exec("CREATE TABLE IF NOT EXISTS voice_presence (user_id INTEGER PRIMARY KEY, session INTEGER NOT NULL DEFAULT 0, channel_id INTEGER NOT NULL DEFAULT 0, client TEXT NOT NULL DEFAULT '',
        muted INTEGER NOT NULL DEFAULT 0, deaf INTEGER NOT NULL DEFAULT 0, since INTEGER NOT NULL DEFAULT 0, seen INTEGER NOT NULL DEFAULT 0)");
    // Befehle: session = 0 heißt „jede Sitzung dieses Kontos“ (Sperre: trifft auch, wer gerade neu verbunden hat), sonst nur genau diese Sitzung
    $db->exec("CREATE TABLE IF NOT EXISTS voice_commands (id INTEGER PRIMARY KEY AUTOINCREMENT, created INTEGER NOT NULL DEFAULT 0, by_id INTEGER NOT NULL DEFAULT 0, action TEXT NOT NULL,
        user_id INTEGER NOT NULL DEFAULT 0, session INTEGER NOT NULL DEFAULT 0, channel_id INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'new',
        result TEXT NOT NULL DEFAULT '', done_at INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_voice_commands_state ON voice_commands (state, id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_voice_commands_user ON voice_commands (user_id, created)');
    $db->exec("CREATE TABLE IF NOT EXISTS voice_locks (user_id INTEGER PRIMARY KEY, until INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT '', by_id INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
    // Migration 3 (rein ergänzend, Sprach-Moderation): src_channel = Kanal, in dem die Person war (der Dienst bekommt ihn nicht, channel_id bleibt das Ziel);
    // adult = in einem 18+-Kanal geschehen (bleibt so, auch wenn der Kanal später keiner mehr ist); gone = Konto gelöscht, Sperre gilt nur noch für die Person
    foreach ([['voice_commands', 'src_channel'], ['voice_commands', 'adult'], ['voice_locks', 'adult'], ['voice_locks', 'gone']] as [$table, $col]) {
        if (in_array($col, db_columns($db, $table), true)) continue;
        try { $db->exec("ALTER TABLE $table ADD COLUMN $col INTEGER NOT NULL DEFAULT 0"); }
        catch (Throwable $e) { if (!in_array($col, db_columns($db, $table), true)) throw $e; }   // gleichzeitige Anfrage war schneller
    }
    // club_voice, club_voice_rooms, club_events.voice (Community-DB) legt cl_db() selbst an (cl_voice_schema) – bewusst nicht hier: ist die
    // Community-DB gestört, müssen Anmeldung und Abgleich der Sprachräume weiterlaufen
    set_setting('voice_schema', VO_SCHEMA);
}

// ---------------------------------------------------------------- Einstellungen

function &vo_settings_cache(): ?array { static $c = null; return $c; }
function vo_settings(): array {
    $c = &vo_settings_cache();
    if ($c === null) {
        vo_schema();
        $c = VO_DEFAULTS;
        foreach (vo_db()->query('SELECT k, v FROM voice_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset(VO_DEFAULTS[$r['k']])) $c[$r['k']] = (string)$r['v'];
    }
    return $c;
}
function vo_setting(string $k): string { return vo_settings()[$k] ?? ''; }
function vo_set(array $kv): void {
    vo_schema();
    $st = vo_db()->prepare('INSERT INTO voice_settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
    foreach ($kv as $k => $v) if (isset(VO_DEFAULTS[$k])) $st->execute([$k, (string)$v]);
    $c = &vo_settings_cache(); $c = null;
}
function vo_on(string $k): bool { return vo_setting($k) === '1'; }
/** Sprach-Host: Umgebung (Root-Server: VOICE_HOST) hat Vorrang vor der Admin-Einstellung */
function vo_host(): string {
    $h = strtolower(trim((string)getenv('GN_VOICE_HOST')) ?: vo_setting('host'));
    return preg_match('/^[a-z0-9.\-]{1,253}$/', $h) && strpos($h, '.') !== false ? $h : '';
}
function vo_port(): int { $p = (int)vo_setting('port'); return $p >= 1 && $p <= 65535 ? $p : 64738; }
/** Panik-Standard: alles außer „disconnect“ = „mute“ (Mindestwirkung A, nie weniger) */
function vo_panic_default(): string { return vo_setting('panic_default') === 'disconnect' ? 'disconnect' : 'mute'; }

// ---------------------------------------------------------------- Geheimnisse (nie im Repo, nie in der Datenbank)

const VO_SECRET_ENV = ['auth' => 'GN_VOICE_AUTH_SECRET', 'sync' => 'GN_VOICE_SYNC_SECRET'];
function vo_keys_file(): string { return (string)(getenv('GN_VOICE_KEYS_FILE') ?: DATA_DIR . '/keys/voice.json'); }
/** Schlüssel 'auth' (Token-HMAC) bzw. 'sync' (Abgleich); zu kurz (< 32 Zeichen) gilt als fehlend */
function vo_secret(string $which): string {
    $v = trim((string)getenv(VO_SECRET_ENV[$which] ?? ''));
    if ($v === '' && is_readable(vo_keys_file())) {
        $j = json_decode((string)@file_get_contents(vo_keys_file()), true);
        $v = is_array($j) ? trim((string)($j[$which . '_secret'] ?? '')) : '';
    }
    return strlen($v) >= 32 ? $v : '';
}
function vo_secret_source(string $which): string {
    if (vo_secret($which) === '') return '';
    return trim((string)getenv(VO_SECRET_ENV[$which])) !== '' ? 'env' : 'file';
}

// ---------------------------------------------------------------- Token (Format „gnv1“)

function vo_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function vo_b64u_dec(string $s): string { $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); return $r === false ? '' : $r; }
function vo_token_make(array $payload, string $secret): string {
    $p = vo_b64u((string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return 'gnv1.' . $p . '.' . vo_b64u(hash_hmac('sha256', 'gnv1.' . $p, $secret, true));
}
/** Prüfung wie im Authenticator (Referenz + Tests): Format, MAC (konstante Zeit), Ablauf, Host. → Payload oder null */
function vo_token_verify(string $tok, string $secret, string $aud, ?int $now = null): ?array {
    if ($secret === '' || !preg_match('/^gnv1\.([A-Za-z0-9_-]{8,3000})\.([A-Za-z0-9_-]{16,200})$/', $tok, $m)) return null;
    if (!hash_equals(vo_b64u(hash_hmac('sha256', 'gnv1.' . $m[1], $secret, true)), $m[2])) return null;
    $p = json_decode(vo_b64u_dec($m[1]), true);
    $now = $now ?? time();
    if (!is_array($p) || (int)($p['v'] ?? 0) !== 1 || (int)($p['exp'] ?? 0) < $now || (int)($p['iat'] ?? 0) > $now + 30 || !hash_equals($aud, (string)($p['aud'] ?? ''))) return null;
    return $p;
}

// ---------------------------------------------------------------- Gruppen je Konto

function vo_name_clean(string $s, int $max = 40): string {
    $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F<>]+/u', '', $s) ?? '') ?? '');
    return mb_substr($s, 0, $max);
}
/** Anmeldename für Mumble: nur unkritische Zeichen (murmur prüft den Namen gegen seinen Ausdruck) + ID → eindeutig */
function vo_login_name(array $user): string {
    $base = preg_replace('/[^A-Za-z0-9_.\-]+/', '', (string)($user['username'] ?? '')) ?? '';
    return mb_substr($base !== '' ? $base : 'gn', 0, 40) . '-' . (int)$user['id'];
}
function vo_grp_norm(string $grp): string { return preg_match('/^grp_[0-9a-f-]{36}$/i', $grp) ? 'gn_vrcg_' . str_replace('-', '', strtolower(substr($grp, 4))) : ''; }

/** VRChat-Teil: verknüpfte VRChat-ID → Verified 18+ & NSFW-Freigabe. Clubs und Event-Räume gelten auch ohne VRChat (clubvoice.php). Fehler → nichts davon (fail-closed). */
function vo_vrc_part(int $uid): array {
    $out = ['vrc_id' => '', 'v18' => false, 'clubs' => [], 'events' => [], 'banned' => false, 'unreadable' => false];   // unreadable: Stand nicht lesbar, Rechte fehlen nur deshalb
    try {
        require_once __DIR__ . '/nexusacct.php';
        $st = vrc_db()->prepare('SELECT vrc_id FROM accounts WHERE user_id = ?');
        $st->execute([$uid]);
        $vid = strtolower((string)$st->fetchColumn());
        require_once __DIR__ . '/age18acc.php';   // EINE 18+-Quelle: Nexus oder manuelle Freigabe der Besitzerin am Konto
        if ($vid !== '' && nx_uid_ok($vid)) {
            $out['vrc_id'] = $vid;
            $a = nx_account($vid);
            if ($a && !empty($a['banned'])) { $out['banned'] = true; return $out; }
        }
        $out['v18'] = v18_allowed(['id' => $uid]);
        require_once __DIR__ . '/clubvoice.php';
        $acc = clv_access($uid);   // Sperren und Mitgliedschaft jedes Mal neu; Prüfung nicht möglich → keine Club-Kanäle
        $out['clubs'] = $acc['clubs']; $out['events'] = $acc['events'];
    } catch (Throwable $e) {
        error_log('voice: VRChat-Teil nicht lesbar (' . get_class($e) . ')');
        $out['v18'] = false; $out['clubs'] = []; $out['events'] = []; $out['unreadable'] = true;
    }
    return $out;
}

/** Alles, was über ein Konto entscheidet: Gruppen, 18+, Admin → für Token, Kanalliste und Abgleich */
function vo_user_ctx(array $user): array {
    vo_schema();
    $uid = (int)$user['id'];
    $perms = wa_permissions($user);
    $admin = in_array('voice.admin', $perms, true);
    $g = ['gn_user'];
    if ($admin) $g[] = 'gn_admin';
    if ($admin || in_array('voice.moderate', $perms, true)) $g[] = 'gn_mod';
    foreach (array_unique(array_merge([(int)$user['role_id']], array_map(fn($r) => (int)$r['id'], roles_user_rows($uid)))) as $rid) $g[] = 'gn_role_' . $rid;   // je Rolle eine Gruppe
    $vrc = vo_vrc_part($uid);
    foreach ($vrc['clubs'] as $cid => $mod) { $g[] = 'gn_club_' . $cid; if ($mod) $g[] = 'gn_club_' . $cid . '_mod'; }
    $events = $vrc['events'];
    if ($admin) {   // Voice-Admins bekommen die Gruppe jedes offenen Event-Raums
        try { require_once __DIR__ . '/clubvoice.php'; $events = array_merge($events, array_keys(clv_open_events())); }
        catch (Throwable $e) { error_log('voice: Event-Räume nicht lesbar (' . get_class($e) . ')'); $vrc['unreadable'] = true; }
    }
    foreach ($events as $eid) $g[] = 'gn_ev_' . $eid;
    if ($vrc['vrc_id'] !== '' && !$vrc['banned']) {
        $st = vo_db()->prepare("SELECT grp_id FROM voice_vrcgroups WHERE user_id = ? AND grp_id <> '' ORDER BY grp_id");
        $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $grp) if (($n = vo_grp_norm((string)$grp)) !== '') $g[] = $n;
    }
    if ($vrc['v18']) $g[] = 'gn_v18';
    return ['uid' => $uid, 'name' => vo_name_clean(user_label($user)) ?: 'gn-' . $uid, 'login' => vo_login_name($user), 'groups' => array_values(array_unique($g)),
            'v18' => $vrc['v18'], 'admin' => $admin, 'vrc_id' => $vrc['vrc_id'], 'unreadable' => $vrc['unreadable']];
}

// ---------------------------------------------------------------- Kanäle

function vo_list_parse($v): array {
    if (is_string($v)) { $d = json_decode($v, true); $v = is_array($d) ? $d : preg_split('/[\s,;]+/', $v); }
    $out = [];
    foreach ((array)$v as $x) { $x = strtolower(trim((string)$x)); if ($x !== '' && preg_match(VO_GROUP_RX, $x)) $out[] = $x; }
    return array_slice(array_values(array_unique($out)), 0, VO_MAX_LIST);
}
function vo_row(array $r): array {
    foreach (['id', 'mumble_id', 'parent', 'auto', 'custom', 'adult', 'position', 'archived', 'created', 'updated'] as $k) $r[$k] = (int)$r[$k];
    foreach (['see', 'speak', 'moderate'] as $k) $r[$k] = vo_list_parse((string)$r[$k]);
    if ($r['kind'] === 'adult') $r['adult'] = 1;
    return $r;
}
function vo_channels_all(bool $archived = true): array {
    vo_schema();
    $rows = vo_db()->query('SELECT * FROM voice_channels' . ($archived ? '' : ' WHERE archived = 0') . ' ORDER BY position, name, id')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) { $r = vo_row($r); $out[$r['id']] = $r; }
    return $out;
}
function vo_channel(int $id): ?array {
    vo_schema();
    $st = vo_db()->prepare('SELECT * FROM voice_channels WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? vo_row($r) : null;
}
/** Wer sieht/betritt den Kanal: leere Liste = alle Konten (gn_user) */
function vo_eff_see(array $c): array { return $c['see'] ?: ['gn_user']; }
function vo_eff_speak(array $c): array { return $c['speak'] ?: vo_eff_see($c); }
/** 18+ – auch geerbt vom Elternkanal */
function vo_is_adult(array $c, array $all): bool {
    for ($i = 0; $i < 64 && $c; $i++) { if ($c['adult']) return true; $c = $c['parent'] ? ($all[$c['parent']] ?? null) : null; }
    return false;
}
/** Name am Server: 18+-Kanäle neutral (Abschnitt 5.1 – der Server schickt den Baum allen); $neutral = clv_neutral() für Club-/Event-Kanäle */
function vo_server_name(array $c, array $all, array $neutral = []): string { return vo_is_adult($c, $all) ? 'R-' . $c['id'] : ($neutral[$c['id']] ?? $c['name']); }

/**
 * Sichtbare Kanäle für eine Gruppen-Liste (Filter wie die ACL). 18+ nur mit $v18 – auch bei $all (gilt für Admins genauso).
 * Ein Kanal erscheint nur, wenn auch alle Elternkanäle sichtbar sind (Traverse).
 */
function vo_visible(array $groups, bool $v18, bool $all = false): array {
    $rows = vo_channels_all(false);
    $memo = [];
    $ok = function (int $id, int $depth = 0) use (&$ok, &$memo, $rows, $groups, $v18, $all): bool {
        if (isset($memo[$id])) return $memo[$id];
        $c = $rows[$id] ?? null;
        if (!$c || $depth > 64) return $memo[$id] = false;
        $memo[$id] = false;   // Schutz gegen Kreise
        $self = (!$c['adult'] || $v18) && ($all || array_intersect(vo_eff_see($c), $groups));
        return $memo[$id] = $self && ($c['parent'] === 0 || $ok($c['parent'], $depth + 1));
    };
    $out = [];
    foreach ($rows as $id => $c) {
        if (!$ok($id)) continue;
        $out[] = ['id' => $id, 'mumble_id' => $c['mumble_id'], 'parent' => $c['parent'], 'parent_mumble_id' => $c['parent'] ? (int)($rows[$c['parent']]['mumble_id'] ?? -1) : 0,
            'name' => $c['name'], 'kind' => $c['kind'], 'adult' => vo_is_adult($c, $rows), 'position' => $c['position'], 'description' => $c['descr'],
            'can_speak' => (bool)array_intersect(vo_eff_speak($c), $groups) || in_array('gn_admin', $groups, true),
            'can_moderate' => (bool)array_intersect($c['moderate'], $groups) || (bool)array_intersect(['gn_admin', 'gn_mod'], $groups)];
    }
    // Sammelkanal „Events“ nur zeigen, wenn darunter etwas sichtbar ist
    $kids = array_flip(array_column($out, 'parent'));
    return array_values(array_filter($out, fn($c) => !($c['kind'] === 'event' && $rows[$c['id']]['ref'] === 'root' && !isset($kids[$c['id']]))));
}

/** Admin-Sichten: self | all | member | role:<id> | club:<id> | vrcgroup:<grp_…> → [Gruppen, alle?, Beschriftung] */
function vo_view_groups(array $ctx, string $view): array {
    if ($view === 'self') return [$ctx['groups'], false, 'eigene Rechte'];
    if ($view === 'all') return [$ctx['groups'], true, 'alle Kanäle'];
    if ($view === 'member') return [['gn_user'], false, 'normales Mitglied'];
    if (preg_match('/^role:(\d{1,9})$/', $view, $m)) return [['gn_user', 'gn_role_' . (int)$m[1]], false, 'Rolle #' . (int)$m[1]];
    if (preg_match('/^club:(\d{1,9})$/', $view, $m)) return [['gn_user', 'gn_club_' . (int)$m[1]], false, 'Club #' . (int)$m[1]];
    if (preg_match('/^vrcgroup:(grp_[0-9a-f-]{36})$/i', $view, $m)) return [['gn_user', vo_grp_norm($m[1])], false, 'VRChat-Gruppe'];
    throw new VoError('Unbekannte Ansicht (self, all, member, role:<id>, club:<id>, vrcgroup:<grp_…>).', 400);
}

/** voice/channels für ein Konto. Nicht-Admins bekommen immer nur die eigene Sicht. */
function vo_channels_for(array $user, string $view = ''): array {
    vo_schema();
    vo_auto_maybe();
    $ctx = vo_user_ctx($user);
    $view = strtolower(trim($view));
    if (!$ctx['admin']) {
        if ($view !== '' && $view !== 'self') throw new VoError('Andere Ansichten gibt es nur mit dem Recht „Sprachräume verwalten“.', 403);
        $view = 'self';
    } elseif ($view === '') $view = 'all';
    [$groups, $all, $label] = vo_view_groups($ctx, $view);
    return ['channels' => vo_visible($groups, $ctx['v18'], $all), 'view' => $view, 'view_label' => $label, 'adult_allowed' => $ctx['v18'],
            'panic_default' => vo_panic_default(), 'host' => vo_host(), 'port' => vo_port(), 'e2e' => false];
}

/** Kanal speichern (Admin). Automatische Kanäle: Art/Bezug bleiben, Änderungen markieren den Kanal als „angepasst“. */
function vo_channel_save(array $in): int {
    vo_schema();
    $db = vo_db();
    $id = (int)($in['id'] ?? 0);
    $old = $id > 0 ? vo_channel($id) : null;
    if ($id > 0 && !$old) throw new InvalidArgumentException('Kanal nicht gefunden.');
    $name = vo_name_clean((string)($in['name'] ?? ''), 60);
    if ($name === '') throw new InvalidArgumentException('Bitte einen Namen eingeben.');
    $kind = $old ? $old['kind'] : (string)($in['kind'] ?? 'manual');
    if (!$old && !in_array($kind, ['public', 'manual', 'adult'], true)) throw new InvalidArgumentException('Neue Kanäle: Öffentlich, Eigener Kanal oder 18+. Club-, Gruppen- und Rollen-Kanäle entstehen automatisch.');
    $parent = max(0, (int)($in['parent'] ?? 0));
    if ($parent) {
        $all = vo_channels_all();
        if (!isset($all[$parent])) throw new InvalidArgumentException('Elternkanal nicht gefunden.');
        for ($p = $parent, $i = 0; $p && $i < 64; $i++) { if ($id && $p === $id) throw new InvalidArgumentException('Ein Kanal kann nicht in sich selbst liegen.'); $p = $all[$p]['parent'] ?? 0; }
    }
    $adult = $kind === 'adult' || !empty($in['adult']) ? 1 : 0;
    $vals = [$name, $kind, $parent, json_encode(vo_list_parse($in['see'] ?? [])), json_encode(vo_list_parse($in['speak'] ?? [])), json_encode(vo_list_parse($in['moderate'] ?? [])),
             $adult, max(-1000, min(1000, (int)($in['position'] ?? 0))), vo_name_clean((string)($in['descr'] ?? ''), 200), !empty($in['archived']) ? 1 : 0, time()];
    if ($old) {
        $db->prepare('UPDATE voice_channels SET name = ?, kind = ?, parent = ?, see = ?, speak = ?, moderate = ?, adult = ?, position = ?, descr = ?, archived = ?, updated = ?, custom = ? WHERE id = ?')
            ->execute(array_merge($vals, [$old['auto'] ? 1 : 0, $id]));
        return $id;
    }
    $db->prepare('INSERT INTO voice_channels (name, kind, parent, see, speak, moderate, adult, position, descr, archived, updated, created, auto, custom, ref) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, \'\')')
        ->execute(array_merge($vals, [time()]));
    return (int)$db->lastInsertId();
}
/** Löschen: eigene Kanäle immer, automatische nur archivierte (sonst legt der Abgleich sie neu an). Unterkanäle rücken eine Ebene hoch. */
function vo_channel_delete(int $id): array {
    $c = vo_channel($id);
    if (!$c) throw new InvalidArgumentException('Kanal nicht gefunden.');
    if ($c['auto'] && !$c['archived']) throw new InvalidArgumentException('Automatische Kanäle erst archivieren (oder den Schalter der Art ausschalten), dann löschen.');
    $db = vo_db();
    $db->prepare('UPDATE voice_channels SET parent = ?, updated = ? WHERE parent = ?')->execute([$c['parent'], time(), $id]);
    $db->prepare('DELETE FROM voice_channels WHERE id = ?')->execute([$id]);
    return $c;
}

// ---------------------------------------------------------------- automatische Kanäle (je Club, je VRChat-Gruppe, je Rolle)

function vo_auto_maybe(): void { if (time() - (int)vo_setting('auto_last') >= 60) { try { vo_auto_sync(); } catch (Throwable $e) { error_log('voice: Abgleich der automatischen Kanäle: ' . $e->getMessage()); } } }

/** Soll-Liste je Art → [ref => [name, adult, see, speak, moderate, Eltern-Ref (nur Unterräume und Event-Räume)]] */
function vo_auto_wanted(): array {
    $want = ['public' => ['lobby' => ['GhostNode', 0, ['gn_user'], [], ['gn_mod']]], 'club' => [], 'event' => [], 'role' => [], 'vrcgroup' => []];
    if (vo_on('auto_club')) {
        require_once __DIR__ . '/clubvoice.php';
        $want = array_replace($want, clv_wanted());
    }
    if (vo_on('auto_role')) {
        foreach (site_db()->query('SELECT id, name, slug FROM roles WHERE is_system = 0 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $g = 'gn_role_' . (int)$r['id'];
            // Raum der Rolle „Verified 18+“ = geschützter Raum: neutraler Name am Server, nur mit gn_v18 – nie im Browser oder in fremden Programmen
            $want['role'][(string)(int)$r['id']] = [vo_name_clean((string)$r['name'], 60) ?: 'Rolle ' . (int)$r['id'], (string)$r['slug'] === 'verified18' ? 1 : 0, [$g], [$g], ['gn_mod']];
        }
    }
    if (vo_on('auto_vrcgroup')) {
        $min = max(1, min(1000, (int)vo_setting('vrcgroup_min')));   // als Zahl ins SQL (SQLite vergleicht gebundene Texte nie mit COUNT)
        foreach (vo_db()->query("SELECT grp_id, MAX(name) AS name, COUNT(*) AS n FROM voice_vrcgroups WHERE grp_id <> '' GROUP BY grp_id HAVING COUNT(*) >= " . $min . ' ORDER BY grp_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $g = vo_grp_norm((string)$r['grp_id']);
            if ($g !== '') $want['vrcgroup'][(string)$r['grp_id']] = [vo_name_clean((string)$r['name'], 60) ?: 'VRChat-Gruppe', 0, [$g], [$g], ['gn_mod']];
        }
    }
    return $want;
}
/**
 * Abgleich: fehlende anlegen, verschwundene archivieren (nie löschen), Namen/Rechte nachziehen, solange ein Admin den Kanal nicht angepasst hat.
 * Zwei Durchgänge: erst Kanäle ohne Elternvorgabe, dann Unterräume und Event-Räume. Archivierte Unterräume/Event-Räume werden für neue
 * wiederverwendet (sonst wüchse der Kanalbaum am Server mit jedem Event); archivierte Club-/Event-Kanäle heißen neutral.
 */
function vo_auto_sync(): array {
    vo_schema();
    $db = vo_db();
    $want = vo_auto_wanted();
    $n = ['neu' => 0, 'geändert' => 0, 'archiviert' => 0];
    // $extra: doppelt angelegt (gleichzeitiger Abgleich). Es bleibt immer derselbe: der offene, sonst der älteste – sonst tauschten beide bei jedem Abgleich
    $auto = array_filter(vo_channels_all(), fn($c) => $c['auto']);
    usort($auto, fn($a, $b) => [$a['archived'], $a['id']] <=> [$b['archived'], $b['id']]);
    $rows = []; $extra = [];
    foreach ($auto as $c) { $k = $c['kind'] . '|' . $c['ref']; if (isset($rows[$k])) $extra[] = $c; else $rows[$k] = $c; }
    // wiederverwendbar: archiviert, nicht angepasst, nicht gewünscht – Gruppe 'event' bzw. 'club:<Club>:' (Unterräume bleiben beim selben Club)
    $slot = fn(string $kind, string $ref): string => $kind === 'event' && $ref !== 'root' ? 'event' : ($kind === 'club' && ($p = strpos($ref, ':')) !== false ? 'club:' . substr($ref, 0, $p) : '');
    $free = [];
    foreach ($rows as $k => $c) if ($c['archived'] && !$c['custom'] && ($s = $slot($c['kind'], $c['ref'])) !== '' && !isset($want[$c['kind']][$c['ref']])) $free[$s][$k] = $c;
    $now = time(); $ids = [];
    foreach ([false, true] as $children) foreach ($want as $kind => $list) {
        foreach ($list as $ref => $w) {
            if (isset($w[5]) !== $children) continue;
            [$name, $adult, $see, $speak, $mod] = $w;
            $ref = (string)$ref;
            $parent = $children ? ($ids[$kind . '|' . $w[5]] ?? 0) : null;   // null = Elternkanal nicht vorgegeben (Admin-Wahl bleibt)
            if ($children && !$parent) continue;
            $c = $rows[$kind . '|' . $ref] ?? null;
            unset($rows[$kind . '|' . $ref]);
            if (!$c && ($s = $slot($kind, $ref)) !== '' && !empty($free[$s])) {
                $k = array_key_first($free[$s]); $c = $free[$s][$k]; unset($free[$s][$k], $rows[$k]);
                $db->prepare('UPDATE voice_channels SET ref = ? WHERE id = ?')->execute([$ref, $c['id']]);
            }
            if (!$c) {
                $db->prepare('INSERT INTO voice_channels (name, kind, ref, auto, custom, see, speak, moderate, adult, position, parent, created, updated) VALUES (?, ?, ?, 1, 0, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$name, $kind, $ref, json_encode($see), json_encode($speak), json_encode($mod), $adult, $kind === 'public' ? -100 : 0, (int)$parent, $now, $now]);
                $ids[$kind . '|' . $ref] = (int)$db->lastInsertId();
                $n['neu']++;
                continue;
            }
            $ids[$kind . '|' . $ref] = $c['id'];
            // 18+ folgt dem Club immer (ein 18+-Club macht den Kanal 18+); ein von Admins gesetztes 18+ bleibt
            $a = $adult || ($c['custom'] && $c['adult']) ? 1 : 0;
            $pid = $parent === null || $c['custom'] ? $c['parent'] : $parent;
            $new = $c['custom'] ? [$c['name'], $a, $c['see'], $c['speak'], $c['moderate'], $pid] : [$name, $a, $see, $speak, $mod, $pid];
            if ($c['archived'] || $new !== [$c['name'], $c['adult'], $c['see'], $c['speak'], $c['moderate'], $c['parent']]) {
                $db->prepare('UPDATE voice_channels SET name = ?, adult = ?, see = ?, speak = ?, moderate = ?, parent = ?, archived = 0, updated = ? WHERE id = ?')
                    ->execute([$new[0], $new[1], json_encode($new[2]), json_encode($new[3]), json_encode($new[4]), $new[5], $now, $c['id']]);
                $n['geändert']++;
            }
        }
    }
    foreach (array_merge(array_values($rows), $extra) as $c) {
        if ($c['archived']) continue;
        $name = $c['name'];
        if (!$c['custom'] && ($c['kind'] === 'club' || $c['kind'] === 'event')) { require_once __DIR__ . '/clubvoice.php'; $name = clv_neutral_name($c['kind'], $c['ref'], $c['id']) ?: $name; }
        $db->prepare('UPDATE voice_channels SET archived = 1, name = ?, updated = ? WHERE id = ?')->execute([$name, $now, $c['id']]);
        $n['archiviert']++;
    }
    vo_set(['auto_last' => (string)$now]);
    if ($n['neu'] || $n['archiviert']) vo_audit(0, 'auto', $n['neu'] . ' neu, ' . $n['geändert'] . ' geändert, ' . $n['archiviert'] . ' archiviert');
    return $n;
}

// ---------------------------------------------------------------- Sprach-Token ausstellen

/** Nur das gno_-Token der eingebauten App „GhostNode Apps“ (VRC Nexus) – keine eigenen API-Schlüssel, keine fremden OAuth-Apps */
function vo_key_is_app(array $key): bool {
    if (strpos((string)($key['prefix'] ?? ''), 'gno_') !== 0) return false;
    require_once __DIR__ . '/oauth.php';
    oa_schema();
    $st = site_db()->prepare('SELECT COUNT(*) FROM oauth_grants g JOIN oauth_apps a ON a.id = g.app_id WHERE g.key_id = ? AND a.client_id = ?');
    $st->execute([(int)$key['id'], OA_APPS_CLIENT]);
    return (int)$st->fetchColumn() > 0;
}
function vo_need_app(?array $key): array {
    if (!$key) throw new VoError('Sprachräume gibt es nur mit einer GhostID – bitte in VRC Nexus bei GhostNode anmelden.', 401);
    if (!vo_key_is_app($key[0])) throw new VoError('Den Sprach-Zugang gibt es nur über die VRC-Nexus-App (Anmeldung mit der GhostID).', 403);
    if (!in_array('read', (array)$key[0]['scopes'], true)) throw new VoError('Der Anmeldung fehlt das Recht „Lesen“ – bitte in der App neu bei GhostNode anmelden.', 403);
    return $key[1];
}

/**
 * $opt['no_adult']: ohne gn_v18 (GhostVoice Web – der Browser-Sprachraum ist nie 18+, auch wenn die Brücke verschoben würde).
 * $opt['ext']: Code für ein gewöhnliches Mumble-Programm (voiceext.php): Gruppe gn_ext, 300 s, immer ohne gn_v18.
 */
function vo_issue(array $user, array $opt = []): array {
    vo_schema();
    $secret = vo_secret('auth');
    $host = vo_host();
    if (!vo_on('enabled')) throw new VoError('Die Sprachräume sind gerade ausgeschaltet.', 503);
    if ($secret === '' || $host === '') throw new VoError('Die Sprachräume sind auf dieser Webseite noch nicht eingerichtet.', 503);
    $uid = (int)$user['id'];
    if (isset($user['active']) && !(int)$user['active']) throw new VoError('Konto gesperrt.', 403);
    if (nw_rate_over('voice_token|' . $uid, max(1, min(120, (int)vo_setting('token_rate'))))) {
        vo_audit($uid, 'rate', 'Zu viele Token-Anfragen');
        throw new VoError('Zu viele Sprach-Anmeldungen – bitte eine Minute warten.', 429);
    }
    require_once __DIR__ . '/gcvoice.php';
    if ($lock = gv_blocking_lock($uid)) throw new VoError(gv_lock_message($lock), $lock['unreadable'] ? 503 : 403);
    $ctx = vo_user_ctx($user);
    $now = time();
    $jti = vo_b64u(random_bytes(16));
    $groups = $ctx['groups'];
    $ext = !empty($opt['ext']);
    $ttl = $ext ? VO_EXT_TTL : VO_TTL;
    if ($ext) $groups[] = 'gn_ext';
    if ($ext || !empty($opt['no_adult'])) { $groups = array_values(array_diff($groups, ['gn_v18'])); $ctx['v18'] = false; }
    // Payload begrenzen: zuerst VRChat-Gruppen, dann Club-Gruppen weglassen (weniger Zugang, nie mehr)
    $mk = fn(array $g) => ['v' => 1, 'uid' => $uid, 'name' => $ctx['name'], 'groups' => array_values($g), 'iat' => $now, 'exp' => $now + $ttl, 'jti' => $jti, 'aud' => $host];
    $len = fn(array $g) => strlen(vo_b64u((string)json_encode($mk($g), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    $dropped = 0;
    foreach (['gn_vrcg_', 'gn_club_', 'gn_ev_'] as $pre) {
        while ($len($groups) > VO_PAYLOAD_MAX && ($i = vo_last_with($groups, $pre)) !== null) { array_splice($groups, $i, 1); $dropped++; }
    }
    if ($len($groups) > VO_PAYLOAD_MAX) throw new VoError('Zu viele Gruppen für ein Sprach-Token.', 500);
    $tok = vo_token_make($mk($groups), $secret);
    vo_db()->prepare('INSERT INTO voice_tokens (jti_hash, user_id, host, created, expires, used, used_at) VALUES (?, ?, ?, ?, ?, 0, 0)')
        ->execute([hash('sha256', $jti), $uid, $host, $now, $now + $ttl]);
    vo_audit($uid, 'token', 'Sprach-Zugang für ' . $host . ' (' . count($groups) . ' Gruppen' . ($ctx['v18'] ? ', 18+' : '') . ($ext ? ', Mumble-Programm' : '') . ($dropped ? ', ' . $dropped . ' weggelassen' : '') . ')');
    return ['host' => $host, 'port' => vo_port(), 'username' => $ctx['login'], 'password' => $tok, 'expires' => $now + $ttl, 'ttl' => $ttl, 'panic_default' => vo_panic_default()];
}
function vo_last_with(array $list, string $prefix): ?int { for ($i = count($list) - 1; $i >= 0; $i--) if (strpos($list[$i], $prefix) === 0) return $i; return null; }

// ---------------------------------------------------------------- Abgleich mit dem Authenticator-Dienst (Server zu Server)

function vo_sync_ip_ok(): bool {
    $ip = client_ip();
    $list = array_filter(array_map('trim', explode(',', vo_setting('sync_ips'))));
    if (in_array('*', $list, true)) return true;
    if (!empty($_SERVER['SERVER_ADDR'])) $list[] = (string)$_SERVER['SERVER_ADDR'];   // eigener Host
    return in_array($ip, $list, true);
}
/** Signatur: X-GN-Voice-Time = Unix-Zeit, X-GN-Voice-Signature = hex(HMAC-SHA256(GN_VOICE_SYNC_SECRET, Zeit "\n" Methode "\n" Pfad "\n" Inhalt)) */
function vo_sync_sign(string $secret, string $ts, string $method, string $path, string $raw): string { return hash_hmac('sha256', $ts . "\n" . strtoupper($method) . "\n" . $path . "\n" . $raw, $secret); }
function vo_sync_auth(string $method, string $path, string $raw): void {
    $sec = vo_secret('sync');
    if ($sec === '') throw new VoError('Abgleich nicht eingerichtet (GN_VOICE_SYNC_SECRET fehlt).', 503);
    if (hash_equals($sec, vo_secret('auth'))) throw new VoError('Abgleich-Schlüssel und Token-Schlüssel müssen verschieden sein.', 503);
    if (!vo_sync_ip_ok()) { vo_audit(0, 'sync_denied', 'Adresse nicht erlaubt: ' . client_ip()); throw new VoError('Abgleich von dieser Adresse nicht erlaubt.', 403); }
    $ts = (string)($_SERVER['HTTP_X_GN_VOICE_TIME'] ?? '');
    $sig = strtolower((string)($_SERVER['HTTP_X_GN_VOICE_SIGNATURE'] ?? ''));
    if (!preg_match('/^\d{9,11}$/', $ts) || abs(time() - (int)$ts) > VO_SYNC_WINDOW || !preg_match('/^[0-9a-f]{64}$/', $sig)
        || !hash_equals(vo_sync_sign($sec, $ts, $method, $path, $raw), $sig)) {
        vo_audit(0, 'sync_denied', 'Signatur ungültig oder abgelaufen (' . client_ip() . ')');
        throw new VoError('Abgleich: Signatur ungültig.', 401);
    }
}

/** Gruppen-Beschreibungen für Admin-Oberfläche und Abgleich */
function vo_group_labels(): array {
    $out = ['gn_user' => 'Alle GhostIDs', 'gn_admin' => 'Voice-Admins (Recht voice.admin)', 'gn_mod' => 'Voice-Moderation (voice.moderate)', 'gn_v18' => 'Verified 18+ und NSFW-Freigabe'];
    foreach (site_db()->query('SELECT id, name FROM roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) $out['gn_role_' . (int)$r['id']] = 'Rolle „' . $r['name'] . '“';
    foreach (vo_channels_all() as $c) {
        if ($c['kind'] === 'event' && ctype_digit($c['ref'])) $out['gn_ev_' . $c['ref']] = 'Event „' . $c['name'] . '“';
        if ($c['kind'] === 'club' && ctype_digit($c['ref'])) { $out['gn_club_' . $c['ref']] = 'Club „' . $c['name'] . '“'; $out['gn_club_' . $c['ref'] . '_mod'] = 'Club-Leitung „' . $c['name'] . '“'; }
        if ($c['kind'] === 'vrcgroup' && ($g = vo_grp_norm($c['ref'])) !== '') $out[$g] = 'VRChat-Gruppe „' . $c['name'] . '“';
    }
    return $out;
}

/** Was der Authenticator braucht: Server-Einstellungen, Kanalbaum mit fertiger ACL, Gruppen je Person (Konten mit Token der letzten 24 h und alle gerade Verbundenen) */
function vo_sync_export(): array {
    vo_schema();
    $t0 = time();   // Stand der Daten: ein danach ausgestelltes Token ist neuer (Dienst: core.py check_user)
    vo_auto_maybe();
    $all = vo_channels_all();
    require_once __DIR__ . '/clubvoice.php';
    $neutral = clv_neutral($all);   // Namen, die nicht in den Kanalbaum dürfen (jedes verbundene Programm sieht ihn ganz)
    $ch = [];
    foreach ($all as $c) {
        $adult = vo_is_adult($c, $all);
        $ch[] = ['id' => $c['id'], 'mumble_id' => $c['mumble_id'], 'parent' => $c['parent'], 'parent_mumble_id' => $c['parent'] ? (int)($all[$c['parent']]['mumble_id'] ?? -1) : 0,
            'server_name' => vo_server_name($c, $all, $neutral), 'description' => $adult || isset($neutral[$c['id']]) ? '' : $c['descr'], 'kind' => $c['kind'], 'position' => $c['position'], 'archived' => (bool)$c['archived'],
            // fertige ACL (fail-closed): @all darf nichts; gn_admin sieht/betritt alles; archiviert = niemand außer gn_admin; 18+ = zusätzlich nur gn_v18 (auch für Admins)
            'acl' => ['enter' => $c['archived'] ? ['gn_admin'] : array_values(array_unique(array_merge(vo_eff_see($c), ['gn_admin']))),
                      'speak' => $c['archived'] ? [] : array_values(array_unique(array_merge(vo_eff_speak($c), ['gn_admin']))),
                      'moderate' => array_values(array_unique(array_merge($c['moderate'], ['gn_admin', 'gn_mod']))),
                      // Event-Raum: Pflicht-Gruppe auch archiviert → wer nach dem Ende noch drin sitzt, wird getrennt
                      'require' => array_merge($adult ? ['gn_v18'] : [], $c['kind'] === 'event' && ctype_digit($c['ref']) ? ['gn_ev_' . $c['ref']] : [])]];
    }
    $users = [];
    $st = vo_db()->prepare('SELECT DISTINCT user_id FROM voice_tokens WHERE created > ? ORDER BY user_id LIMIT 500');
    $st->execute([time() - 86400]);
    // dazu alle Anwesenden: wer länger verbunden ist, als sein Token in der Liste bleibt, muss weiter geprüft werden – und alle mit Sprach-Sperre,
    // damit sie auch nach einem Neustart des Dienstes oder ohne „live“ beim ersten Abgleich greift
    require_once __DIR__ . '/gcvoice.php';
    $here = gv_presence(); $locked = gv_locked_uids();
    require_once __DIR__ . '/voiceext.php';
    $members = vx_policy() === 'members';
    $uids = array_values(array_unique(array_merge(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), array_keys($here), array_keys($locked))));
    require_once __DIR__ . '/nexuscomm.php';
    // Die Kennungen je Person brauchen mehrere Prüfungen je Konto: einmal gebündelt lesen und für diesen Abgleich merken (gleiche Ergebnisse)
    nc_person_cached(function () use (&$users, $uids, $all, $here, $locked, $members) {
        nc_person_prime(array_map(fn($u) => 'gn_' . $u, $uids));
        foreach ($uids as $uid) {
            $u = site_db()->prepare('SELECT * FROM users WHERE id = ?'); $u->execute([(int)$uid]);
            $row = $u->fetch(PDO::FETCH_ASSOC);
            $active = $row && (!isset($row['active']) || (int)$row['active']) && !isset($locked[(int)$uid]);   // Sprach-Sperre → Dienst trennt
            $ctx = $active ? vo_user_ctx($row) : null;
            // Rechte gerade nicht lesbar (Community-DB gestört): „stale“ = der Dienst prüft weiter gegen den Stand der Anmeldung und trennt nicht (core.py).
            // Nur wer in einem 18+-Kanal ist, geht den strengen Weg: ohne lesbare Freigabe kein 18+.
            $stale = $ctx && $ctx['unreadable'] && !(($c = $all[$here[(int)$uid]['channel_id'] ?? 0] ?? null) && vo_is_adult($c, $all));
            // „ext“: false = dieses Konto darf (nicht mehr) per Code in einem fremden Programm sein (Recht, Community-Sperre, Bann). Nicht lesbar →
            // nicht melden (trennt niemanden). Bei „nur Admins“ genügt die Prüfung der Admins: alle anderen trennt schon die Regel.
            $noExt = $ctx && vx_policy() !== 'none' && ($members || $ctx['admin']) && ($full = user_load((int)$uid)) && vx_blocked($full, true) !== '';
            $users[] = ['uid' => (int)$uid, 'mumble_uid' => VO_UID_OFFSET + (int)$uid, 'active' => $active, 'name' => $ctx['name'] ?? '', 'groups' => $ctx['groups'] ?? []] + ($stale ? ['stale' => true] : []) + ($noExt ? ['ext' => false] : []);
        }
    });
    $s = vo_settings();
    vo_set(['last_sync' => (string)time()]);
    return ['v' => 1, 'time' => $t0,
        'server' => ['enabled' => vo_on('enabled'), 'host' => vo_host(), 'port' => vo_port(), 'welcome' => (string)$s['welcome'], 'bandwidth' => max(8000, min(320000, (int)$s['bandwidth'])),
                     'max_users' => max(1, min(5000, (int)$s['max_users'])), 'guests' => VO_GUESTS, 'foreign_clients' => vx_policy(), 'ext_off' => vx_off(),
                     'token_ttl' => VO_TTL, 'uid_offset' => VO_UID_OFFSET, 'panic_default' => vo_panic_default()],
        'groups' => vo_group_labels(), 'channels' => $ch, 'users' => $users];
}
/** POST voice/sync: {op:"map", map:[{id, mumble_id}]} | {op:"consume", jti, uid} | {op:"live", users?, done?} (→ gcvoicelive.php gv_live). $ts = signierte Zeit der Anfrage */
function vo_sync_post(array $in, int $ts = 0): array {
    vo_schema();
    $db = vo_db();
    switch ((string)($in['op'] ?? '')) {
        case 'map': {
            $n = 0;
            $st = $db->prepare('UPDATE voice_channels SET mumble_id = ?, updated = ? WHERE id = ?');
            foreach (array_slice((array)($in['map'] ?? []), 0, 5000) as $m) {
                $id = (int)($m['id'] ?? 0); $mid = (int)($m['mumble_id'] ?? -1);
                if ($id > 0 && $mid >= -1 && $mid < 2147483647) { $st->execute([$mid, time(), $id]); $n += $st->rowCount(); }
            }
            return ['ok' => true, 'updated' => $n];
        }
        case 'consume': {
            $jti = (string)($in['jti'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $jti)) throw new VoError('jti ungültig.', 400);
            $st = $db->prepare('UPDATE voice_tokens SET used = 1, used_at = ? WHERE jti_hash = ? AND user_id = ? AND used = 0 AND expires >= ?');
            $st->execute([time(), hash('sha256', $jti), (int)($in['uid'] ?? 0), time()]);
            $ok = $st->rowCount() === 1;
            vo_audit((int)($in['uid'] ?? 0), $ok ? 'connect' : 'connect_denied', $ok ? 'Token eingelöst' : 'Token unbekannt, abgelaufen oder schon benutzt');
            return ['ok' => $ok];
        }
        case 'live': {   // Anwesenheit und Befehle: Logik in gcvoicelive.php; ohne die Datei wie eine unbekannte Aktion
            require_once __DIR__ . '/gchooks.php';
            if (!($fn = gch_fn(['gcvoicelive.php', 'gv_live']))) break;
            // ts: gv_live muss in seiner Transaktion nur Neueres als zuletzt annehmen – sonst überschreibt eine verspätete oder wiederholte
            // Anfrage (Fenster VO_SYNC_WINDOW) den Stand und verbraucht Befehle
            $live = ['op' => 'live', 'ts' => $ts];
            // fehlendes „users“ heißt „unverändert“, eine leere Liste „niemand da“ – beides so weiterreichen
            foreach (['users' => VO_LIVE_MAX_USERS, 'done' => VO_LIVE_MAX_DONE] as $k => $max) {
                if (!array_key_exists($k, $in) || $in[$k] === null) continue;
                if (!is_array($in[$k]) || count($in[$k]) > $max) throw new VoError('„' . $k . '“: Liste mit höchstens ' . $max . ' Einträgen erwartet.', 400);
                $live[$k] = array_values($in[$k]);
            }
            return $fn($live);
        }
    }
    throw new VoError('Unbekannte Aktion (map, consume, live).', 400);
}

// ---------------------------------------------------------------- API-Weiche (aus wa_route)

function vo_api(string $method, string $path, ?array $key, string $raw): array {
    if ($path === 'voice/sync' && strlen($raw) > VO_SYNC_MAX_BODY) throw new VoError('Anfrage zu groß.', 413);
    vo_schema();
    switch ("$method $path") {
        case 'POST voice/token': return vo_issue(vo_need_app($key));
        case 'GET voice/channels': return vo_channels_for(vo_need_app($key), (string)($_GET['view'] ?? ''));
        case 'GET voice/sync': vo_sync_auth($method, $path, $raw); return vo_sync_export();
        case 'POST voice/sync': {
            vo_sync_auth($method, $path, $raw);
            $in = json_decode($raw, true);
            if (!is_array($in)) throw new VoError('JSON erwartet.', 400);
            return vo_sync_post($in, (int)($_SERVER['HTTP_X_GN_VOICE_TIME'] ?? 0));
        }
    }
    throw new VoError('Unbekannter Endpunkt: ' . $method . ' /' . $path, 404);
}

// ---------------------------------------------------------------- Tokens, Protokoll, Aufgabe

function vo_audit(int $uid, string $action, string $detail = ''): void {
    // Meldung an Gesperrte (gcvoice.php GV_LOCK_PREFIX): der Grund ist freier Text der Moderation und gehört nicht ins Protokoll –
    // und neutral, weil das Protokoll auch Sperren aus 18+-Kanälen beträfe, die der Leser in der Sprach-Moderation nicht sieht
    if (strpos($detail, 'Sprach-Sperre · ') === 0) $detail = 'Kein Zugang';
    try {
        vo_db()->prepare('INSERT INTO voice_audit (at, user_id, action, detail) VALUES (?, ?, ?, ?)')
            ->execute([time(), $uid, mb_substr($action, 0, 40), mb_substr(preg_replace('/gn[vok][1_][A-Za-z0-9._-]+/', '***', $detail) ?? '', 0, 300)]);
    } catch (Throwable $e) { /* Protokoll darf nie den Ablauf stören */ }
}
function vo_audit_recent(int $n = 30): array {
    vo_schema();
    $st = vo_db()->prepare('SELECT a.at, a.user_id, a.action, a.detail, u.username FROM voice_audit a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT ?');
    $st->execute([max(1, min(200, $n))]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function vo_token_stats(): array {
    vo_schema();
    $now = time();
    $q = fn(string $w, array $a = []) => (function () use ($w, $a) { $st = vo_db()->prepare('SELECT COUNT(*) FROM voice_tokens WHERE ' . $w); $st->execute($a); return (int)$st->fetchColumn(); })();
    return ['open' => $q('used = 0 AND expires >= ?', [$now]), 'used' => $q('used = 1'), 'expired' => $q('used = 0 AND expires < ?', [$now]), 'total' => $q('1 = 1')];
}
/** Letzte Tokens für die Admin-Liste – nie der Hash, nie das Token */
function vo_tokens_recent(int $n = 20): array {
    vo_schema();
    $st = vo_db()->prepare('SELECT t.user_id, u.username, t.host, t.created, t.expires, t.used, t.used_at FROM voice_tokens t LEFT JOIN users u ON u.id = t.user_id ORDER BY t.created DESC LIMIT ?');
    $st->execute([max(1, min(200, $n))]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Abgelaufene Tokens löschen (nach $grace Sekunden; die letzten 24 h braucht der Abgleich für die Personenliste) */
function vo_tokens_cleanup(int $grace = 86400): int {
    vo_schema();
    $st = vo_db()->prepare('DELETE FROM voice_tokens WHERE expires < ?');
    $st->execute([time() - max(0, $grace)]);
    return $st->rowCount();
}
/** Offene Tokens sofort ungültig machen (Abgleich/consume lehnt sie dann ab) */
function vo_tokens_revoke_open(?int $uid = null): int {
    vo_schema();
    $st = vo_db()->prepare('UPDATE voice_tokens SET used = 1, used_at = ? WHERE used = 0 AND expires >= ?' . ($uid ? ' AND user_id = ?' : ''));
    $st->execute($uid ? [time(), time(), $uid] : [time(), time()]);
    return $st->rowCount();
}

/** VRChat-Gruppen eines Kontos neu einlesen (Zwischenspeicher). Ohne VRChat-Verknüpfung: Merker-Zeile, damit nicht ständig neu gefragt wird. */
function vo_vrcgroups_refresh(int $uid): int {
    vo_schema();
    $list = [];
    if (isset($GLOBALS['__vo_vrc_groups']) && is_callable($GLOBALS['__vo_vrc_groups'])) $list = (array)($GLOBALS['__vo_vrc_groups'])($uid);
    else {
        require_once __DIR__ . '/vrchat.php';
        $acc = vrc_account($uid);
        // abgelaufene Sitzung: wie ohne Verbindung (leere Merker-Zeile, keine Abfrage) – Gruppen-Zugang braucht eine gültige Anmeldung
        if (vrc_session_ok($acc) && !empty($acc['vrc_id'])) $list = (array)vrc_call($acc, 'GET', '/users/' . rawurlencode((string)$acc['vrc_id']) . '/groups');
    }
    $rows = [];
    foreach (array_slice($list, 0, 200) as $g) {
        $id = strtolower((string)(is_array($g) ? ($g['groupId'] ?? $g['id'] ?? '') : ''));
        if (preg_match('/^grp_[0-9a-f-]{36}$/', $id)) $rows[$id] = vo_name_clean((string)($g['name'] ?? ''), 60);
    }
    $db = vo_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM voice_vrcgroups WHERE user_id = ?')->execute([$uid]);
        $ins = $db->prepare('INSERT INTO voice_vrcgroups (user_id, grp_id, name, updated) VALUES (?, ?, ?, ?)');
        foreach ($rows as $id => $name) $ins->execute([$uid, $id, $name, time()]);
        if (!$rows) $ins->execute([$uid, '', '', time()]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return count($rows);
}
/** Fällige Konten (Voice in den letzten 7 Tagen benutzt, Stand älter als 6 h) – höchstens $max je Lauf */
function vo_vrcgroups_due(int $max = 10): array {
    $st = vo_db()->prepare("SELECT DISTINCT a.user_id FROM voice_audit a WHERE a.action = 'token' AND a.at > ? AND a.user_id > 0
        AND NOT EXISTS (SELECT 1 FROM voice_vrcgroups g WHERE g.user_id = a.user_id AND g.updated > ?) ORDER BY a.user_id LIMIT ?");
    $st->execute([time() - 7 * 86400, time() - 6 * 3600, max(1, $max)]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
/** Aufgabe „voice“ (Aufgabenplaner / cron.php): Tokens aufräumen, VRChat-Gruppen nachladen, automatische Kanäle abgleichen */
function vo_task(): string {
    vo_schema();
    $del = vo_tokens_cleanup();
    $st = vo_db()->prepare('DELETE FROM voice_audit WHERE at < ?'); $st->execute([time() - 90 * 86400]);
    require_once __DIR__ . '/gcvoice.php';
    gv_presence_purge();   // fällt der Sprachdienst aus, bleibt keine alte Anwesenheit liegen
    $g = 0; $err = 0;
    foreach (vo_vrcgroups_due(10) as $uid) { try { vo_vrcgroups_refresh($uid); $g++; } catch (Throwable $e) { $err++; } }
    $a = vo_auto_sync();
    return $del . ' alte Tokens gelöscht, ' . $g . ' Konten mit VRChat-Gruppen' . ($err ? ' (' . $err . ' nicht erreichbar)' : '') . ', Kanäle: ' . $a['neu'] . ' neu, ' . $a['archiviert'] . ' archiviert';
}
