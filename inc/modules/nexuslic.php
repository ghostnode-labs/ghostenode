<?php
/**
 * Lizenzen 2.0 (VRC Nexus 5.6) – Register der Freischalt-Schlüssel (NXK1) und gemeinsame Sperrliste.
 *  - Die Besitzerin meldet aus der App, welche Schlüssel sie ausgestellt hat (nur Metadaten, nie private Schlüssel).
 *  - Sperren (aus App ODER Admin-Bereich der Webseite) landen in einer Liste, die jede App alle 6 h holt.
 *  - Apps können ihren Schlüssel online prüfen lassen (Unterschrift, Ablauf, Sperre).
 *  - 8.4 Tags: die Besitzer-App schickt beim Abgleich die signierten Schlüssel mit (Spalte token, nie Moderator-Schlüssel);
 *    a=mine gibt sie NUR an das Nexus-Konto mit derselben VRChat-ID heraus. Die Signatur prüft die App wie beim Eintippen.
 *    „owner“ ist kein vergebbares Tag – das Besitzer-Abzeichen kommt allein vom Owner-Lock (NW_OWNER_HASH).
 *  - 9.0 Verwaltung auf der Webseite (Admin → 🔑 Lizenzen & Tags, Recht licenses.manage): ausstellen, verlängern, Tags ändern, sperren,
 *    Notizen, Protokoll (lic_log), CSV. Unterschrieben wird mit einem eigenen Server-Schlüssel (nw_server_seed, nie im Git);
 *    der Server-Schlüssel stellt nie Moderator-Schlüssel und nie Schlüssel für das Besitzer-Konto aus (prüft auch nw_auth und die App).
 *    Rechte kommen weiter nur aus Rollen; kein Schlüssel ersetzt Verified 18+.
 *  - 9.9 Lizenzen 2.0: signierte Schlüssel werden nie mehr im Klartext gespeichert – nur AES-256-GCM-verschlüsselt (token_enc, Schlüssel
 *    „nexuslic“ in data/keys über inc/core/crypto.php, nicht in der Datenbank) plus SHA-256 (token_hash) zum Wiedererkennen. Grund: auf der
 *    Webseite ist ein NXK1-Schlüssel ein Anmelde-Nachweis (nw_auth: Warnliste, Community) – ein Datenbank-Abzug allein darf keinen liefern.
 *    Ein reiner Hash reicht nicht, weil a=mine den Schlüssel zustellen muss. Migration 4 verschlüsselt den Altbestand (Spalte token) und
 *    leert ihn; bis das geklappt hat (z. B. ohne openssl) bleibt der alte Wert als Übergang lesbar und Migration 4 wird erneut versucht.
 *    Geräte je Schlüssel (lic_devices: Geräte-ID der App nur als SHA-256, Name, Version, zuletzt gesehen), entfernen/wieder zulassen,
 *    Sperren entzieht alle Geräte (Entsperren gibt die durch die Sperre entzogenen zurück). Übertragen an eine andere GhostID
 *    (lic_transfers: Empfänger bestätigt, 7 Tage gültig, höchstens 3 Anfragen je Konto und Tag, nie gesperrte/abgelaufene/Moderator-
 *    Schlüssel; neuer Schlüssel für die VRChat-ID des Empfängers mit gleichen Tags und gleichem Ablauf, der alte wird gesperrt).
 *    Ablauf-Erinnerung N Tage vorher (Einstellung je Konto, Aufgabe „nexuslic“ → internes Postfach, je Schlüssel und Ablaufdatum einmal).
 *    Alles mit Protokoll (lic_log + audit); Schlüssel stehen nie im Protokoll.
 */
require_once __DIR__ . '/nexuswarn.php';
require_once __DIR__ . '/nexusacct.php';
require_once __DIR__ . '/../core/crypto.php';

/** 8.4: bekannte Tags (Rollen + rein optische) – Schlüssel => [Icon, Name, Farbe]; nur Anzeige, keine Rechte */
const NL_TAGS = ['supporter' => ['💖', 'Supporter', '#ff6b9d'], 'mod' => ['🛡', 'Moderator', '#38d5e6'], 'creator' => ['🎨', 'Creator', '#a78bfa'], 'beta' => ['🧪', 'Beta-Tester', '#4ade80'],
    'vip' => ['⭐', 'VIP', '#f5c242'], 'partner' => ['🤝', 'Partner', '#60a5fa'], 'event' => ['🎉', 'Event-Team', '#fb923c'], 'artist' => ['🖌', 'Künstler:in', '#f472b6'],
    // 9.0: weitere rein optische Tags (gleiche Liste wie ALL_TAGS in der App, backend/nsfw.js + renderer/js/nexus-tags.js)
    'translator' => ['🌐', 'Übersetzer:in', '#2dd4bf'], 'dev' => ['💻', 'Entwickler:in', '#a3e635'], 'streamer' => ['📺', 'Streamer:in', '#e879f9'], 'og' => ['🏅', 'Early Supporter', '#fda4af']];
/** Rollen (geben in der App Rechte, „mod“ = Moderation) – alles andere in NL_TAGS ist nur Abzeichen */
const NL_ROLES = ['supporter', 'mod', 'creator', 'beta'];
/** darf der Server-Schlüssel nie vergeben (Moderator-Rechte bleiben Handarbeit der Besitzerin in der App) */
const NL_WEB_DENY = ['mod'];
const NL_OWNER_TAG = ['👑', 'Besitzerin', '#f3c262'];
const NL_SCHEMA = '5';

function nl_db(): PDO { return nw_db(); }
function nl_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('nexuslic_schema', '0') === NL_SCHEMA && in_array('lic_keys', db_tables(nl_db()), true)) return;
    $db = nl_db();
    $db->exec("CREATE TABLE IF NOT EXISTS lic_keys (id TEXT PRIMARY KEY, uid TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', roles TEXT NOT NULL DEFAULT '', iat INTEGER NOT NULL DEFAULT 0,
        exp INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '', revoked INTEGER NOT NULL DEFAULT 0, revoked_src TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0,
        last_check INTEGER NOT NULL DEFAULT 0, checks INTEGER NOT NULL DEFAULT 0, last_version TEXT NOT NULL DEFAULT '')");
    // Migration 2 (8.4): signierter Schlüssel zur automatischen Zustellung (SQLite + MySQL über die Db-Übersetzung)
    if (!in_array('token', db_columns($db, 'lic_keys'), true)) $db->exec("ALTER TABLE lic_keys ADD COLUMN token TEXT NOT NULL DEFAULT ''");
    // Migration 3 (9.0): Verwaltung auf der Webseite – Herkunft (app/web), ausgestellt von, ersetzt durch, Verlängerungen + Protokoll
    $cols = db_columns($db, 'lic_keys');
    foreach (["src TEXT NOT NULL DEFAULT 'app'", "issued_by TEXT NOT NULL DEFAULT ''", "replaced_by TEXT NOT NULL DEFAULT ''", 'ext INTEGER NOT NULL DEFAULT 0'] as $c)
        if (!in_array(strtok($c, ' '), $cols, true)) $db->exec('ALTER TABLE lic_keys ADD COLUMN ' . $c);
    $db->exec("CREATE TABLE IF NOT EXISTS lic_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, actor TEXT NOT NULL DEFAULT '', action TEXT NOT NULL DEFAULT '',
        kid TEXT NOT NULL DEFAULT '', uid TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '')");
    // Migration 4 (9.9): Schlüssel nur verschlüsselt + Hash, Geräte, Übertragungen, Erinnerungen (alles additiv)
    $cols = db_columns($db, 'lic_keys');
    foreach (["token_enc TEXT NOT NULL DEFAULT ''", "token_hash TEXT NOT NULL DEFAULT ''"] as $c)
        if (!in_array(strtok($c, ' '), $cols, true)) $db->exec('ALTER TABLE lic_keys ADD COLUMN ' . $c);
    $db->exec("CREATE TABLE IF NOT EXISTS lic_devices (id INTEGER PRIMARY KEY AUTOINCREMENT, kid TEXT NOT NULL, dev TEXT NOT NULL, name TEXT NOT NULL DEFAULT '',
        version TEXT NOT NULL DEFAULT '', first_seen INTEGER NOT NULL DEFAULT 0, last_seen INTEGER NOT NULL DEFAULT 0, removed INTEGER NOT NULL DEFAULT 0,
        removed_by TEXT NOT NULL DEFAULT '', removed_at INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS lic_transfers (id TEXT PRIMARY KEY, kid TEXT NOT NULL, from_uid INTEGER NOT NULL DEFAULT 0, from_vrc TEXT NOT NULL DEFAULT '',
        to_uid INTEGER NOT NULL DEFAULT 0, to_vrc TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending', new_kid TEXT NOT NULL DEFAULT '', done INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS lic_remind (id INTEGER PRIMARY KEY AUTOINCREMENT, kid TEXT NOT NULL, user_id INTEGER NOT NULL DEFAULT 0, exp INTEGER NOT NULL DEFAULT 0, ts INTEGER NOT NULL DEFAULT 0)");
    // Migration 5 (9.9, Prüfung): höchstens eine offene Übertragung je Schlüssel (pending_kid UNIQUE, NULL = nicht offen) + Indizes
    if (!in_array('pending_kid', db_columns($db, 'lic_transfers'), true)) $db->exec('ALTER TABLE lic_transfers ADD COLUMN pending_kid TEXT');
    $db->exec("UPDATE lic_transfers SET pending_kid = NULL WHERE status NOT IN ('pending', 'working')");
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_lic_transfers_pending ON lic_transfers(pending_kid)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lic_transfers_kid ON lic_transfers(kid, status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lic_devices_kid ON lic_devices(kid, dev)');
    // Übergang: Altbestand im Klartext verschlüsseln; klappt das nicht für alle, bleibt die Version stehen und es wird beim nächsten Aufruf erneut versucht
    if (nl_token_migrate()) set_setting('nexuslic_schema', NL_SCHEMA);
}
/** 9.9: signierten Schlüssel verschlüsseln (AES-256-GCM, Schlüssel in data/keys) → '' wenn das nicht sicher geht (dann wird nichts gespeichert) */
function nl_token_seal(string $tok): string {
    if ($tok === '') return '';
    $enc = crypto_encrypt('nexuslic', ['t' => $tok]);
    return str_starts_with($enc, 'gcm:') ? $enc : '';
}
/** 9.9: gespeicherten Schlüssel eines Eintrags lesen (verschlüsselt; Hash muss passen) – Altbestand im Klartext nur als Übergang */
function nl_token_get(array $r): string {
    $enc = (string)($r['token_enc'] ?? '');
    if ($enc !== '') {
        $d = crypto_decrypt('nexuslic', $enc);
        $t = is_array($d) ? (string)($d['t'] ?? '') : '';
        return $t !== '' && hash_equals((string)($r['token_hash'] ?? ''), hash('sha256', $t)) ? $t : '';
    }
    return (string)($r['token'] ?? '');
}
/** 9.9: Schlüssel zu einem Eintrag speichern ('' = keinen) – nie im Klartext; ohne sichere Verschlüsselung wird nichts gespeichert */
function nl_token_put(string $id, string $tok): bool {
    $enc = nl_token_seal($tok);
    nl_db()->prepare("UPDATE lic_keys SET token = '', token_enc = ?, token_hash = ? WHERE id = ?")->execute([$enc, $enc !== '' ? hash('sha256', $tok) : '', $id]);
    return $enc !== '';
}
/** Migration 4: Klartext-Schlüssel (Spalte token) verschlüsseln und leeren → true, wenn kein Klartext mehr übrig ist */
function nl_token_migrate(): bool {
    $db = nl_db();
    $left = 0; $moved = 0;
    $sqlite = !db_is_mysql();
    if ($sqlite) { try { $db->exec('PRAGMA secure_delete = ON'); } catch (Throwable $e) { /* ältere SQLite */ } }
    foreach ($db->query("SELECT id, token FROM lic_keys WHERE token <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $tok = (string)$r['token'];
        $enc = nl_token_seal($tok);   // erst verschlüsseln – nur wenn das sicher geklappt hat, die Zeile anfassen
        if ($enc === '') { $left++; continue; }   // Übergang: Klartext bleibt unverändert, nächster Versuch später
        $db->prepare("UPDATE lic_keys SET token = '', token_enc = ?, token_hash = ? WHERE id = ? AND token = ?")->execute([$enc, hash('sha256', $tok), (string)$r['id'], $tok]);
        $moved++;
    }
    // alte Seiten der Datei überschreiben, damit der Klartext nicht in freien Seiten liegen bleibt (MySQL: siehe docs/nexus-lizenzen.md)
    if ($moved && $sqlite) { try { $db->exec('VACUUM'); } catch (Throwable $e) { error_log('nexuslic: VACUUM nach Migration fehlgeschlagen: ' . $e->getMessage()); } }
    return $left === 0;
}
/** Inhalt eines NXK1-Schlüssels (ohne Prüfung der Unterschrift – die macht nw_auth) */
function nl_payload(string $token): ?array {
    if (strlen($token) > 4000 || !preg_match('/^NXK1\.([\w-]+)\.([\w-]+)$/', trim($token), $m)) return null;
    $p = json_decode(nw_b64u($m[1]), true);
    return is_array($p) ? $p : null;
}
/** zugestellt wird nur ein Schlüssel, der echt unterschrieben ist, zu genau diesem Eintrag (ID + VRChat-ID) passt und KEINE Moderator-Rolle trägt */
function nl_token_ok(string $token, string $id, string $uid): bool {
    $p = nl_payload($token);
    if (!$p || (string)($p['id'] ?? '') !== $id || strtolower((string)($p['uid'] ?? '')) !== strtolower($uid)) return false;
    if (in_array('mod', (array)($p['f'] ?? []), true)) return false;
    try { $a = nw_auth($token); } catch (Throwable $e) { return false; }
    return $a['kid'] === $id && $a['uid'] === strtolower($uid) && empty($a['owner']);
}
/** Schlüssel zu einem Eintrag merken (leer = nichts zustellen) */
function nl_store_token(string $id, string $uid, string $token): bool {
    nl_schema();
    $ok = $token !== '' && nl_token_ok($token, $id, $uid);
    return nl_token_put($id, $ok ? trim($token) : '') && $ok;
}
/** 8.4: eigene Schlüssel für das Nexus-Konto zum Token – nur die eigene VRChat-ID, nie gesperrt/abgelaufen/Moderator */
function nl_mine(string $acct_token, string $device = ''): array {
    nl_schema();
    $acc = nx_auth($acct_token);   // NxError → 401
    $vid = strtolower((string)$acc['vrc_id']);
    if (!nx_uid_ok($vid)) return ['keys' => [], 'at' => time()];
    $st = nl_db()->prepare("SELECT id, uid, roles, exp, token, token_enc, token_hash FROM lic_keys WHERE lower(uid) = ? AND revoked = 0 AND (token <> '' OR token_enc <> '') AND (exp = 0 OR exp > ?) ORDER BY iat DESC LIMIT 20");
    $st->execute([$vid, time()]);
    $rev = nl_revoked();
    $dh = nl_dev_hash($device);   // 9.9: auf diesem Gerät entfernte Schlüssel nicht wieder zustellen
    $gone = [];
    if ($dh !== '') { $g = nl_db()->prepare('SELECT kid FROM lic_devices WHERE dev = ? AND removed = 1'); $g->execute([$dh]); $gone = array_map('strval', $g->fetchAll(PDO::FETCH_COLUMN)); }
    $keys = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array((string)$r['id'], $rev, true) || strtolower((string)$r['uid']) !== $vid || in_array((string)$r['id'], $gone, true)) continue;
        $tok = nl_token_get($r);
        if (!nl_token_ok($tok, (string)$r['id'], $vid)) continue;   // nochmals: Unterschrift, gleiche ID/VRChat-ID, kein „mod“
        $keys[] = ['id' => (string)$r['id'], 'token' => $tok, 'tags' => nl_tag_list((string)$r['roles']), 'exp' => (int)$r['exp']];
    }
    return ['keys' => $keys, 'at' => time()];
}
function nl_tag_list(string $csv): array { return array_values(array_filter(array_unique(explode(',', $csv)), fn($t) => isset(NL_TAGS[$t]))); }
/** 8.4: aktive Tags einer VRChat-ID (für Profil-Abzeichen) – Besitzer-Abzeichen nur über den Owner-Lock */
function nl_tags_for(string $uid): array {
    $uid = strtolower($uid);
    if (!nx_uid_ok($uid)) return [];
    $tags = nw_is_owner($uid) ? ['owner'] : [];
    try {
        nl_schema();
        $st = nl_db()->prepare('SELECT id, roles FROM lic_keys WHERE lower(uid) = ? AND revoked = 0 AND (exp = 0 OR exp > ?)');
        $st->execute([$uid, time()]);
        $rev = nl_revoked();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!in_array((string)$r['id'], $rev, true)) foreach (nl_tag_list((string)$r['roles']) as $t) $tags[] = $t;
    } catch (Throwable $e) { /* ohne Register */ }
    $tags = array_values(array_unique($tags));
    $order = array_merge(['owner'], array_keys(NL_TAGS));
    usort($tags, fn($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));
    return $tags;
}
/** Tags als Abzeichen (Icon, Name, Farbe) */
function nl_tag_badges(string $uid): array {
    return array_map(function ($t) { $m = $t === 'owner' ? NL_OWNER_TAG : NL_TAGS[$t]; return ['tag' => $t, 'icon' => $m[0], 'title' => $m[1], 'color' => $m[2], 'desc' => $t === 'owner' ? 'Besitzerin von VRC Nexus' : 'Von der Besitzerin vergebenes Tag']; }, nl_tags_for($uid));
}
function nl_id(string $s): string { return preg_match('/^[0-9a-z]{4,40}$/', $s) ? $s : ''; }
/** alle gesperrten IDs (Register + Liste der Warnliste) */
function nl_revoked(): array {
    nl_schema();
    $ids = nw_revoked();
    foreach (nl_db()->query('SELECT id FROM lic_keys WHERE revoked = 1')->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[] = (string)$id;
    return array_values(array_unique($ids));
}
/** Sperre setzen/aufheben – hält die Liste für nw_auth (Warnliste, Community-Moderation) gleich */
function nl_set_revoked(string $id, bool $on, string $src): void {
    nl_schema();
    $id = nl_id($id);
    if ($id === '') throw new NwError('Ungültige Schlüssel-ID.');
    nl_db()->prepare('UPDATE lic_keys SET revoked = ?, revoked_src = ?, updated = ? WHERE id = ?')->execute([$on ? 1 : 0, $on ? $src : '', time(), $id]);
    // 9.9: Sperren entzieht alle Geräte; Entsperren gibt nur die zurück, die durch die Sperre entzogen wurden (von Hand entfernte bleiben weg)
    if ($on) nl_db()->prepare("UPDATE lic_devices SET removed = 1, removed_by = 'revoked', removed_at = ? WHERE kid = ? AND removed = 0")->execute([time(), $id]);
    else nl_db()->prepare("UPDATE lic_devices SET removed = 0, removed_by = '', removed_at = 0 WHERE kid = ? AND removed = 1 AND removed_by = 'revoked'")->execute([$id]);
    $list = array_values(array_filter(nw_revoked(), fn($x) => $x !== $id));
    if ($on) $list[] = $id;
    set_setting('nexuswarn_revoked', implode(',', array_slice(array_values(array_unique($list)), 0, 2000)));
}
/** Schlüssel online prüfen */
function nl_check(string $token, string $version, string $device = '', string $device_name = ''): array {
    nl_schema();
    try { $a = nw_auth($token); }
    catch (NwError $e) { return ['valid' => false, 'reason' => $e->getMessage()]; }
    $ver = mb_substr((string)preg_replace('/[^0-9.]/', '', $version), 0, 20);
    if ($a['kid'] !== '') nl_db()->prepare('UPDATE lic_keys SET last_check = ?, checks = checks + 1, last_version = ? WHERE id = ?')->execute([time(), $ver, $a['kid']]);
    // 9.9: Gerät merken (nur mit Geräte-ID der App) – entfernte Geräte bekommen „nicht gültig“, die App legt den Schlüssel dann weg
    if ($a['kid'] !== '' && $device !== '') {
        $d = nl_device_seen($a['kid'], $device, $device_name, $ver);
        if ($d === 'removed') return ['valid' => false, 'reason' => 'Dieses Gerät wurde für den Schlüssel entfernt (Lizenz-Verwaltung).', 'device_removed' => true, 'id' => $a['kid']];
    }
    return ['valid' => true, 'reason' => '', 'uid' => $a['uid'], 'id' => $a['kid']];
}
/** Besitzerin meldet ihre ausgestellten Schlüssel; Antwort: alle gesperrten IDs (auch die, die auf der Webseite gesperrt wurden) */
function nl_sync(string $key, array $entries, array $extra = []): array {
    nl_schema();
    $a = nw_auth($key);
    if (empty($a['owner'])) throw new NwError('Nur für die Besitzerin.');
    return nl_sync_apply($a, $entries, $extra);
}
/** Abgleich übernehmen (nach der Prüfung in nl_sync – nur Besitzerin) */
function nl_sync_apply(array $a, array $entries, array $extra = []): array {
    nl_schema();
    $db = nl_db();
    // 9.0: Zertifikat der Besitzerin für den Server-Schlüssel (bestätigen / zurückziehen) – nur über diesen Besitzer-Weg
    $cert_msg = '';
    if (!empty($extra['server_cert_revoked'])) { nl_cert_withdraw('app:' . $a['uid']); $cert_msg = 'withdrawn'; }
    elseif (is_string($extra['server_cert'] ?? null) && $extra['server_cert'] !== '') {
        try { nl_cert_store((string)$extra['server_cert'], 'app:' . $a['uid']); $cert_msg = 'stored'; } catch (NwError $e) { $cert_msg = 'rejected: ' . $e->getMessage(); }   // Abgleich läuft trotzdem
    }
    $up = $db->prepare('INSERT INTO lic_keys (id, uid, name, roles, iat, exp, note, revoked, revoked_src, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(id) DO UPDATE SET uid = excluded.uid, name = excluded.name, roles = excluded.roles, iat = excluded.iat, exp = excluded.exp, note = excluded.note, updated = excluded.updated');
    $n = 0;
    $cur = $db->prepare('SELECT revoked, revoked_src, src FROM lic_keys WHERE id = ?');
    foreach (array_slice($entries, 0, 2000) as $e) {
        if (!is_array($e)) continue;
        $id = nl_id((string)($e['id'] ?? ''));
        $uid = strtolower((string)($e['uid'] ?? ''));
        if ($id === '' || !preg_match(NW_UID, $uid)) continue;
        // 9.0: auf der Webseite verwaltete Schlüssel (ausgestellt/verlängert/geändert) überschreibt die App nicht – nur eine Sperre aus der App wird übernommen
        $cur->execute([$id]); $c0 = $cur->fetch(PDO::FETCH_ASSOC);
        if ($c0 && ($c0['src'] ?? 'app') === 'web') {
            if (!empty($e['revoked']) && !(int)$c0['revoked']) { nl_set_revoked($id, true, 'app'); nl_log('app:' . $a['uid'], 'Gesperrt (App)', $id, $uid); }
            $n++;
            continue;
        }
        $roles = implode(',', array_values(array_filter(array_map('strval', (array)($e['f'] ?? [])), fn($r) => preg_match('/^[a-z]{2,16}$/', $r))));
        $up->execute([$id, $uid, nw_cut((string)($e['name'] ?? ''), 60), $roles, (int)($e['iat'] ?? 0), (int)($e['exp'] ?? 0), nw_cut((string)($e['note'] ?? ''), 80), 0, '', time()]);
        // Sperre aus der App übernehmen; Entsperren aus der App hebt nur App-Sperren auf (Web-Sperren bleiben, bis sie auf der Webseite aufgehoben werden)
        $cur->execute([$id]); $c = $cur->fetch(PDO::FETCH_ASSOC);
        if (!empty($e['revoked']) && !(int)$c['revoked']) nl_set_revoked($id, true, 'app');
        if (empty($e['revoked']) && (int)$c['revoked'] && $c['revoked_src'] === 'app') nl_set_revoked($id, false, 'app');
        // 8.4: Schlüssel zur Zustellung (ältere Apps schicken keinen → bleibt unverändert; leer → nichts mehr zustellen)
        if (array_key_exists('token', $e)) nl_store_token($id, $uid, !empty($e['revoked']) ? '' : (string)$e['token']);
        $n++;
    }
    nw_log('app:' . $a['uid'], 'Lizenzen abgeglichen', '', $n . ' Schlüssel');
    // 9.0: auf der Webseite verwaltete Schlüssel zurück an die Besitzer-App (nur Inhalt, nie der Schlüssel selbst) + öffentlicher Server-Schlüssel
    $web = array_map(fn($r) => ['id' => (string)$r['id'], 'uid' => (string)$r['uid'], 'name' => (string)$r['name'], 'f' => array_values(array_filter(explode(',', (string)$r['roles']))),
        'iat' => (int)$r['iat'], 'exp' => (int)$r['exp'], 'note' => (string)$r['note'], 'revoked' => (bool)(int)$r['revoked'], 'replaced_by' => (string)$r['replaced_by'], 'ext' => (int)$r['ext'], 'by' => (string)$r['issued_by']],
        $db->query("SELECT * FROM lic_keys WHERE src = 'web' ORDER BY iat DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC));
    return ['ok' => true, 'count' => $n, 'revoked' => nl_revoked(), 'web' => $web, 'server_pub' => nw_server_pub(), 'cert' => $cert_msg] + nl_cert_public();
}
function nl_list(): array {
    nl_schema();
    // 8.4: den Schlüssel selbst nie ausgeben – nur, ob er automatisch zugestellt wird
    return array_map(function ($r) { $r['delivered'] = ($r['token'] ?? '') !== '' || ($r['token_enc'] ?? '') !== ''; unset($r['token'], $r['token_enc'], $r['token_hash']); return $r; }, nl_db()->query('SELECT * FROM lic_keys ORDER BY iat DESC LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC));
}

// =====================================================================
// 9.0: Verwaltung auf der Webseite (Admin → 🔑 Lizenzen & Tags)
// =====================================================================
/** Server-Schlüssel eingerichtet? (sonst nur Liste, Sperren, Notizen – Ausstellen/Verlängern/Tags ändern sind aus) */
function nl_can_sign(): bool { return nw_server_seed() !== '' && function_exists('sodium_crypto_sign_detached'); }
/** ist der aktuelle Server-Schlüssel in der Liste der Webseite angeheftet? (dieselbe Liste muss in der App stehen, damit Apps ihn annehmen) */
function nl_server_pinned(): bool { $p = nw_server_pub(); return $p !== '' && in_array($p, NW_SERVER_TRUSTED, true); }
function nl_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
/** NXK1-Schlüssel mit dem Server-Schlüssel unterschreiben (gleiches Format wie in der App) */
function nl_sign(array $payload): string {
    $seed = nw_server_seed();
    if ($seed === '') throw new NwError('Kein Server-Schlüssel eingerichtet – Ausstellen ist aus.');
    $body = nl_b64u((string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $kp = sodium_crypto_sign_seed_keypair($seed);
    $tok = 'NXK1.' . $body . '.' . nl_b64u(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($kp)));
    sodium_memzero($seed);
    return $tok;
}
/** Protokoll der Lizenz-Verwaltung (zusätzlich zum Webseiten-Protokoll) */
function nl_log(string $actor, string $action, string $kid = '', string $uid = '', string $detail = ''): void {
    try {
        nl_db()->prepare('INSERT INTO lic_log (ts, actor, action, kid, uid, detail) VALUES (?, ?, ?, ?, ?, ?)')->execute([time(), mb_substr($actor, 0, 80), mb_substr($action, 0, 60), mb_substr($kid, 0, 40), mb_substr($uid, 0, 64), nw_cut($detail, 300)]);
        if (mt_rand(1, 50) === 1) nl_db()->prepare('DELETE FROM lic_log WHERE ts < ?')->execute([time() - 730 * 86400]);
    } catch (Throwable $e) { /* Protokoll darf nie die Aktion stoppen */ }
}
function nl_log_list(int $limit = 200, string $kid = ''): array {
    nl_schema();
    $st = nl_db()->prepare('SELECT * FROM lic_log' . ($kid !== '' ? ' WHERE kid = ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(5000, $limit)));
    $st->execute($kid !== '' ? [$kid] : []);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function nl_row(string $id): ?array {
    nl_schema();
    $st = nl_db()->prepare('SELECT * FROM lic_keys WHERE id = ?');
    $st->execute([nl_id($id)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Status eines Register-Eintrags: revoked | expired | expiring (≤ 14 Tage) | valid */
function nl_status(array $r, ?int $now = null): string {
    $now = $now ?? time();
    if ((int)$r['revoked'] || in_array((string)$r['id'], nw_revoked(), true)) return 'revoked';
    if ((int)$r['exp'] && (int)$r['exp'] <= $now) return 'expired';
    if ((int)$r['exp'] && (int)$r['exp'] < $now + 14 * 86400) return 'expiring';
    return 'valid';
}
const NL_STATUS = ['valid' => ['✔', 'gültig'], 'expiring' => ['⏳', 'läuft bald ab'], 'expired' => ['⌛', 'abgelaufen'], 'revoked' => ['⛔', 'gesperrt']];
/** Tags aus Formular/CSV prüfen: nur bekannte, nie „owner“/„Besitzer…“, nie Rollen, die der Server nicht vergeben darf */
function nl_clean_tags($raw): array {
    $list = is_array($raw) ? $raw : explode(',', (string)$raw);
    $list = array_values(array_unique(array_filter(array_map(fn($t) => strtolower(trim((string)$t)), $list))));
    foreach ($list as $t) {
        if (preg_match('/^(owner|besitzer|besitzerin|admin|root)$/', $t)) throw new NwError('„Besitzerin“ ist kein vergebbares Tag – das bleibt fest an das Besitzer-Konto gebunden.');
        if (in_array($t, NL_WEB_DENY, true)) throw new NwError('Moderator-Schlüssel stellt nur die Besitzerin in der App aus (Moderations-Rechte bleiben Handarbeit).');
    }
    $tags = array_values(array_filter($list, fn($t) => isset(NL_TAGS[$t])));
    if (!$tags) throw new NwError('Mindestens eine Rolle oder ein Tag wählen.');
    return $tags;
}
function nl_clean_uid(string $uid): string {
    $uid = trim($uid);
    if (preg_match('#(usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})#i', $uid, $m)) $uid = $m[1];   // auch Profil-Links
    $uid = strtolower($uid);
    if (!preg_match(NW_UID, $uid)) throw new NwError('Bitte eine VRChat-User-ID (usr_…) oder einen Profil-Link angeben.');
    if (nw_is_owner($uid)) throw new NwError('Das Besitzer-Konto braucht keine Tags.');
    return $uid;
}
function nl_days_exp(int $days, int $base = 0): int {
    $days = max(0, min(3650, $days));
    if ($days === 0) return 0;
    $base = $base > time() ? $base : time();
    return $base + $days * 86400;
}
/** Neuen Schlüssel ausstellen (Server-Schlüssel) → ['id', 'token'] */
function nl_issue(string $uid, array $tags, int $days, string $name, string $note, string $actor, int $exp = -1): array {
    nl_schema();
    $uid = nl_clean_uid($uid);
    $tags = nl_clean_tags($tags);
    $id = bin2hex(random_bytes(6));
    $note = nw_cut($note, 80);
    $exp = $exp >= 0 ? $exp : nl_days_exp($days);
    $p = ['v' => 1, 'id' => $id, 'uid' => $uid, 'f' => $tags, 'iat' => time(), 'exp' => $exp, 'n' => $note];
    $tok = nl_sign($p);
    nl_db()->prepare("INSERT INTO lic_keys (id, uid, name, roles, iat, exp, note, revoked, revoked_src, updated, token, src, issued_by, replaced_by, ext) VALUES (?, ?, ?, ?, ?, ?, ?, 0, '', ?, '', 'web', ?, '', 0)")
        ->execute([$id, $uid, nw_cut($name, 60), implode(',', $tags), $p['iat'], $exp, $note, time(), mb_substr($actor, 0, 80)]);
    nl_token_put($id, $tok);   // 9.9: nur verschlüsselt + Hash
    nl_log($actor, 'Ausgestellt', $id, $uid, implode(', ', $tags) . ' · ' . ($exp ? 'bis ' . date('d.m.Y', $exp) : 'unbegrenzt'));
    return ['id' => $id, 'token' => $tok];
}
/** Verlängern: gleiche ID (Sperren gelten weiter), neues Ablaufdatum, neu unterschrieben (danach von der Webseite verwaltet) */
function nl_extend(string $id, int $days, string $actor): array {
    $r = nl_row($id);
    if (!$r) throw new NwError('Schlüssel nicht gefunden.');
    if (nl_status($r) === 'revoked') throw new NwError('Gesperrte Schlüssel erst entsperren.');
    $tags = array_values(array_filter(explode(',', (string)$r['roles'])));
    if (array_intersect($tags, NL_WEB_DENY)) throw new NwError('Moderator-Schlüssel bitte in der App verlängern.');
    if (nw_is_owner((string)$r['uid'])) throw new NwError('Das Besitzer-Konto braucht keine Tags.');
    $exp = nl_days_exp($days, (int)$r['exp']);
    $tok = nl_sign(['v' => 1, 'id' => (string)$r['id'], 'uid' => strtolower((string)$r['uid']), 'f' => $tags, 'iat' => time(), 'exp' => $exp, 'n' => nw_cut((string)$r['note'], 80)]);
    nl_db()->prepare("UPDATE lic_keys SET exp = ?, src = 'web', ext = ext + 1, updated = ? WHERE id = ?")->execute([$exp, time(), $r['id']]);
    nl_token_put((string)$r['id'], $tok);
    nl_log($actor, 'Verlängert', (string)$r['id'], (string)$r['uid'], $exp ? 'bis ' . date('d.m.Y', $exp) : 'unbegrenzt');
    return ['id' => (string)$r['id'], 'token' => $tok, 'exp' => $exp];
}
/** Tags ändern = neu ausstellen (gleiche Person, gleicher Ablauf), der alte Schlüssel wird gesperrt */
function nl_set_tags(string $id, array $tags, string $actor): array {
    $r = nl_row($id);
    if (!$r) throw new NwError('Schlüssel nicht gefunden.');
    $st = nl_status($r);
    if ($st === 'revoked' || $st === 'expired') throw new NwError('Nur gültige Schlüssel lassen sich ändern – sonst neu ausstellen.');
    if (array_intersect(explode(',', (string)$r['roles']), NL_WEB_DENY)) throw new NwError('Dieser Schlüssel enthält „Moderator“ – Tags bitte in der App der Besitzerin ändern.');
    $new = nl_issue((string)$r['uid'], $tags, 0, (string)$r['name'], (string)$r['note'], $actor, (int)$r['exp']);
    nl_set_revoked((string)$r['id'], true, 'web');
    nl_db()->prepare("UPDATE lic_keys SET replaced_by = ?, token = '', token_enc = '', token_hash = '' WHERE id = ?")->execute([$new['id'], $r['id']]);
    nl_log($actor, 'Tags geändert', (string)$r['id'], (string)$r['uid'], str_replace(',', ', ', (string)$r['roles']) . ' → ' . implode(', ', nl_clean_tags($tags)) . ' (neu: ' . $new['id'] . ')');
    return $new;
}
/** Tags je VRChat-Person setzen: gültiger Schlüssel → ändern, sonst neu ausstellen */
function nl_user_tags(string $uid, array $tags, int $days, string $name, string $note, string $actor): array {
    nl_schema();
    $uid = nl_clean_uid($uid);
    $st = nl_db()->prepare('SELECT * FROM lic_keys WHERE lower(uid) = ? AND revoked = 0 ORDER BY iat DESC');
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (nl_status($r) === 'revoked' || nl_status($r) === 'expired') continue;
        return nl_set_tags((string)$r['id'], $tags, $actor) + ['changed' => true];
    }
    return nl_issue($uid, $tags, $days, $name, $note, $actor) + ['changed' => false];
}
/** Sperren/Entsperren mit Protokoll */
function nl_admin_revoke(string $id, bool $on, string $actor): void {
    $r = nl_row($id);
    if (!$r) throw new NwError('Schlüssel nicht gefunden.');
    nl_set_revoked((string)$r['id'], $on, 'web');
    nl_log($actor, $on ? 'Gesperrt' : 'Entsperrt', (string)$r['id'], (string)$r['uid']);
}
/** interne Notiz/Name (im Register; der Text im signierten Schlüssel bleibt) */
function nl_set_note(string $id, string $name, string $note, string $actor): void {
    $r = nl_row($id);
    if (!$r) throw new NwError('Schlüssel nicht gefunden.');
    nl_db()->prepare('UPDATE lic_keys SET name = ?, note = ?, updated = ? WHERE id = ?')->execute([nw_cut($name, 60), nw_cut($note, 80), time(), $r['id']]);
    nl_log($actor, 'Notiz geändert', (string)$r['id'], (string)$r['uid'], nw_cut($note, 80));
}
/** gefilterte Liste für den Admin-Bereich (Suche: Name, VRChat-ID, Schlüssel-ID, Notiz, ausgestellt von) */
function nl_admin_list(array $f = []): array {
    $q = mb_strtolower(trim((string)($f['q'] ?? '')));
    $status = (string)($f['status'] ?? ''); $tag = (string)($f['tag'] ?? ''); $src = (string)($f['src'] ?? '');
    $now = time();
    $out = [];
    foreach (nl_list() as $r) {
        $r['status'] = nl_status($r, $now);
        $r['tags'] = array_values(array_filter(explode(',', (string)$r['roles'])));
        if ($status !== '' && $r['status'] !== $status) continue;
        if ($tag !== '' && !in_array($tag, $r['tags'], true)) continue;
        if ($src !== '' && ($r['src'] ?? 'app') !== $src) continue;
        if ($q !== '' && !str_contains(mb_strtolower($r['name'] . ' ' . $r['uid'] . ' ' . $r['id'] . ' ' . $r['note'] . ' ' . ($r['issued_by'] ?? '')), $q)) continue;
        $out[] = $r;
    }
    return $out;
}
/** CSV-Zelle gegen Formel-Einschleusung in Tabellenprogrammen schützen */
function nl_csv_cell($v): string { $v = (string)$v; return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; }
function nl_csv(array $rows): string {
    $h = fopen('php://temp', 'w+');
    fwrite($h, "\xEF\xBB\xBF");
    fputcsv($h, ['Schlüssel-ID', 'VRChat-ID', 'Name', 'Rollen/Tags', 'Status', 'Ausgestellt', 'Gültig bis', 'Quelle', 'Ausgestellt von', 'Notiz', 'Ersetzt durch', 'Verlängert', 'Zuletzt geprüft', 'App-Version'], ';', '"', '\\');
    foreach ($rows as $r) fputcsv($h, array_map('nl_csv_cell', [$r['id'], $r['uid'], $r['name'], str_replace(',', ', ', (string)$r['roles']), NL_STATUS[$r['status']][1] ?? $r['status'],
        $r['iat'] ? date('Y-m-d H:i', (int)$r['iat']) : '', $r['exp'] ? date('Y-m-d H:i', (int)$r['exp']) : 'unbegrenzt', ($r['src'] ?? 'app') === 'web' ? 'Webseite' : 'App',
        $r['issued_by'] ?? '', $r['note'], $r['replaced_by'] ?? '', (int)($r['ext'] ?? 0), $r['last_check'] ? date('Y-m-d H:i', (int)$r['last_check']) : '', $r['last_version']]), ';', '"', '\\');
    rewind($h);
    $s = (string)stream_get_contents($h);
    fclose($h);
    return $s;
}

// =====================================================================
// 9.0: Zertifikat der Besitzerin für den Server-Schlüssel (NXS1)
//   NXS1.<b64u(JSON {v:1, pub, iat, exp, purpose:"nexus-lic"})>.<b64u(Ed25519-Unterschrift mit dem Besitzer-Schlüssel)>
//   Die Besitzer-App unterschreibt es nach Bestätigung des Fingerabdrucks und lädt es über a=sync hoch. Jede App prüft es selbst
//   mit den fest eingebauten Besitzer-Schlüsseln – die Webseite reicht es nur weiter und kann es nicht fälschen.
//   Wechsel: neuen Server-Schlüssel erzeugen → Besitzerin bestätigt ihn in der App (neues Zertifikat ersetzt das alte) → alte Web-Schlüssel neu ausstellen.
//   Zurückziehen: Besitzerin zieht es in der App zurück → Apps vertrauen Webseiten-Schlüsseln nach dem nächsten Abgleich (≤ 6 h) nicht mehr.
// =====================================================================
const NL_CERT_PURPOSE = 'nexus-lic';
/** Zertifikat prüfen (Unterschrift der Besitzerin, Zweck, Ablauf, Ed25519-SPKI) → Inhalt; wirft NwError */
function nl_cert_check(string $cert): array {
    if (strlen($cert) > 2000 || !preg_match('/^NXS1\.([\w-]+)\.([\w-]+)$/', trim($cert), $m)) throw new NwError('Kein gültiges Server-Zertifikat.');
    $sig = nw_b64u($m[2]);
    $ok = false;
    if (strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES) foreach (nw_trusted() as $spki) {
        $pk = substr((string)base64_decode($spki), -SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        if (strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) continue;
        try { $ok = sodium_crypto_sign_verify_detached($sig, $m[1], $pk); } catch (Throwable $e) { $ok = false; }
        if ($ok) break;
    }
    if (!$ok) throw new NwError('Zertifikat nicht von der Besitzerin unterschrieben.');
    $p = json_decode(nw_b64u($m[1]), true);
    if (!is_array($p) || (int)($p['v'] ?? 0) !== 1 || ($p['purpose'] ?? '') !== NL_CERT_PURPOSE) throw new NwError('Zertifikat hat den falschen Zweck.');
    $der = base64_decode((string)($p['pub'] ?? ''), true);
    if (!is_string($der) || strlen($der) !== 44 || bin2hex(substr($der, 0, 12)) !== NW_SPKI_ED25519) throw new NwError('Zertifikat enthält keinen Ed25519-Schlüssel.');
    if ((int)($p['exp'] ?? 0) <= time()) throw new NwError('Zertifikat ist abgelaufen.');
    return $p;
}
function nl_cert_store(string $cert, string $actor): void {
    try { $p = nl_cert_check($cert); } catch (NwError $e) { nl_log($actor, 'Zertifikat abgelehnt', '', '', $e->getMessage()); throw $e; }
    set_setting('nexuslic_server_cert', trim($cert));
    set_setting('nexuslic_server_cert_revoked', '0');
    nl_log($actor, 'Server-Schlüssel bestätigt', '', '', substr($p['pub'], 0, 24) . '… bis ' . date('d.m.Y', (int)$p['exp']));
}
function nl_cert_withdraw(string $actor): void {
    set_setting('nexuslic_server_cert', '');
    set_setting('nexuslic_server_cert_revoked', '1');
    nl_log($actor, 'Server-Zertifikat zurückgezogen');
}
/** öffentlich ausgeliefert (a=revoked, a=serverkey, a=sync) */
function nl_cert_public(): array {
    return ['server_cert' => setting('nexuslic_server_cert', ''), 'server_cert_revoked' => setting('nexuslic_server_cert_revoked', '0') === '1', 'server_pub' => nw_server_pub()];
}
/** Stand für den Admin-Bereich: gültig? für den aktuellen Server-Schlüssel? bis wann? */
function nl_cert_status(): array {
    $c = setting('nexuslic_server_cert', '');
    if (setting('nexuslic_server_cert_revoked', '0') === '1') return ['state' => 'withdrawn', 'exp' => 0, 'pub' => '', 'reason' => 'von der Besitzerin zurückgezogen'];
    if ($c === '') return ['state' => 'none', 'exp' => 0, 'pub' => '', 'reason' => 'noch nicht bestätigt'];
    try { $p = nl_cert_check($c); } catch (NwError $e) { return ['state' => 'invalid', 'exp' => 0, 'pub' => '', 'reason' => $e->getMessage()]; }
    $cur = nw_server_pub();
    return ['state' => $cur !== '' && hash_equals($cur, (string)$p['pub']) ? 'ok' : 'other', 'exp' => (int)$p['exp'], 'pub' => (string)$p['pub'], 'reason' => ''];
}
/** Fingerabdruck eines öffentlichen Schlüssels zum Vergleichen (SHA-256 über SPKI/DER, erste 16 Bytes, Hex in Vierergruppen) – gleich wie in der App */
function nl_fingerprint(string $spki): string {
    $der = base64_decode($spki, true);
    return is_string($der) && $der !== '' ? implode(' ', str_split(strtoupper(substr(hash('sha256', $der), 0, 32)), 4)) : '';
}

// =====================================================================
// 9.9 Lizenzen 2.0: Geräte, Übersicht im Konto, Übertragen, Ablauf-Erinnerung
// =====================================================================
const NL_DEV_MAX = 25;              // gemerkte (nicht entfernte) Geräte je Schlüssel – darüber zählt die Prüfung, merkt aber nichts mehr
const NL_XFER_DAYS = 7;             // offene Übertragung verfällt nach 7 Tagen
const NL_XFER_DAY_LIMIT = 3;        // höchstens 3 Übertragungs-Anfragen je Konto und 24 Stunden
const NL_REMIND_CHOICES = [0, 3, 7, 14, 30];
const NL_REMIND_DEFAULT = 14;

/** Geräte-ID der App (zufällig je Installation) → SHA-256 mit Zweck; ungültig → '' */
function nl_dev_hash(string $device): string {
    return preg_match('/^[A-Za-z0-9_-]{16,128}$/', $device) ? hash('sha256', 'nexuslic-dev|' . $device) : '';
}
/** Gerät bei einer Prüfung merken → ok | removed | full | bad */
function nl_device_seen(string $kid, string $device, string $name, string $ver): string {
    $h = nl_dev_hash($device);
    if ($h === '') return 'bad';
    $db = nl_db();
    $name = nw_cut(preg_replace('/[\x00-\x1f]/u', '', $name) ?? '', 60);
    $st = $db->prepare('SELECT id, removed FROM lic_devices WHERE kid = ? AND dev = ?');
    $st->execute([$kid, $h]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if ($row) {
        if ((int)$row['removed']) return 'removed';
        $db->prepare('UPDATE lic_devices SET last_seen = ?, version = ?' . ($name !== '' ? ', name = ?' : '') . ' WHERE id = ?')
            ->execute($name !== '' ? [time(), $ver, $name, (int)$row['id']] : [time(), $ver, (int)$row['id']]);
        return 'ok';
    }
    $c = $db->prepare('SELECT COUNT(*) FROM lic_devices WHERE kid = ? AND removed = 0');
    $c->execute([$kid]);
    $full = (int)$c->fetchColumn() >= NL_DEV_MAX;
    $c->closeCursor();
    if ($full) return 'full';
    $db->prepare('INSERT INTO lic_devices (kid, dev, name, version, first_seen, last_seen, removed, removed_by, removed_at) VALUES (?, ?, ?, ?, ?, ?, 0, \'\', 0)')
        ->execute([$kid, $h, $name !== '' ? $name : 'Gerät', $ver, time(), time()]);
    return 'ok';
}
/** Geräte eines Schlüssels (ohne die gehashte Geräte-ID) */
function nl_devices(string $kid): array {
    nl_schema();
    $st = nl_db()->prepare('SELECT id, name, version, first_seen, last_seen, removed, removed_by, removed_at FROM lic_devices WHERE kid = ? ORDER BY removed, last_seen DESC LIMIT 100');
    $st->execute([$kid]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'version' => (string)$r['version'], 'first_seen' => (int)$r['first_seen'],
        'last_seen' => (int)$r['last_seen'], 'removed' => (bool)(int)$r['removed'], 'removed_by' => (string)$r['removed_by'], 'removed_at' => (int)$r['removed_at']], $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Gerät entfernen / wieder zulassen (Schlüssel-Zugehörigkeit prüft der Aufrufer: nl_key_of_vid) */
function nl_device_set(array $key, int $devId, bool $remove, string $actor): void {
    $kid = (string)$key['id'];
    if (!$remove && nl_status($key) === 'revoked') throw new NwError('Der Schlüssel ist gesperrt – Geräte lassen sich erst nach dem Entsperren wieder zulassen.');
    $st = nl_db()->prepare('UPDATE lic_devices SET removed = ?, removed_by = ?, removed_at = ? WHERE id = ? AND kid = ? AND removed = ?');
    $st->execute([$remove ? 1 : 0, $remove ? 'user' : '', $remove ? time() : 0, $devId, $kid, $remove ? 0 : 1]);
    if ($st->rowCount() !== 1) throw new NwError('Gerät nicht gefunden.');
    nl_log($actor, $remove ? 'Gerät entfernt' : 'Gerät wieder zugelassen', $kid, (string)$key['uid'], '#' . $devId);
}

/** VRChat-ID einer GhostID – nur, wenn sie eindeutig an genau diesem Konto hängt (Altbestand mit mehreren Konten: keine) */
function nl_user_vid(int $uid): string {
    if ($uid <= 0) return '';
    require_once __DIR__ . '/vrchat.php';
    $acc = vrc_account($uid);
    $vid = strtolower(trim((string)($acc['vrc_id'] ?? '')));
    if (!nx_uid_ok($vid)) return '';
    return vrc_users_for($vid) === [$uid] ? $vid : '';
}
/** Schlüssel, der zu dieser VRChat-ID gehört – sonst „nicht gefunden“ (gleiche Meldung, damit fremde IDs nichts verraten) */
function nl_key_of_vid(string $vid, string $kid): array {
    $r = nl_id($kid) !== '' ? nl_row($kid) : null;
    if (!$r || $vid === '' || strtolower((string)$r['uid']) !== strtolower($vid)) throw new NwError('Schlüssel nicht gefunden.');
    return $r;
}
/** Grund, warum ein Schlüssel nicht übertragbar ist ('' = geht) */
function nl_transfer_block(array $r): string {
    $st = nl_status($r);
    if ($st === 'revoked' || $st === 'expired') return 'Gesperrte oder abgelaufene Schlüssel lassen sich nicht übertragen.';
    if (array_intersect(explode(',', (string)$r['roles']), NL_WEB_DENY)) return 'Moderator-Schlüssel lassen sich nicht übertragen.';
    if (!nl_tag_list((string)$r['roles'])) return 'Der Schlüssel hat keine übertragbaren Tags.';
    if (!nl_can_sign()) return 'Übertragen ist gerade aus (auf der Webseite ist kein Server-Schlüssel eingerichtet).';
    return '';
}
/** Übersicht der Schlüssel einer VRChat-ID (ohne die Schlüssel selbst) – für die App (a=my) und „Mein Bereich“ */
function nl_vid_overview(string $vid): array {
    nl_schema();
    $st = nl_db()->prepare('SELECT * FROM lic_keys WHERE lower(uid) = ? ORDER BY iat DESC LIMIT 100');
    $st->execute([strtolower($vid)]);
    $now = time();
    $pend = nl_db()->prepare("SELECT id, to_uid, created, expires FROM lic_transfers WHERE kid = ? AND status = 'pending' AND expires > ?");
    $keys = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $status = nl_status($r, $now);
        $pend->execute([(string)$r['id'], $now]);
        $p = $pend->fetch(PDO::FETCH_ASSOC) ?: null;
        $pend->closeCursor();
        $keys[] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'tags' => nl_tag_list((string)$r['roles']), 'iat' => (int)$r['iat'], 'exp' => (int)$r['exp'],
            'status' => $status, 'days_left' => (int)$r['exp'] && $status !== 'expired' ? max(0, (int)ceil(((int)$r['exp'] - $now) / 86400)) : null,
            'src' => (string)($r['src'] ?? 'app'), 'replaced_by' => (string)($r['replaced_by'] ?? ''), 'devices' => nl_devices((string)$r['id']),
            'transfer_block' => nl_transfer_block($r), 'transfer_pending' => $p ? ['id' => (string)$p['id'], 'to_uid' => (int)$p['to_uid'], 'expires' => (int)$p['expires']] : null];
    }
    return ['vrc_id' => strtolower($vid), 'keys' => $keys, 'at' => $now];
}

// ---------- Übertragen an eine andere GhostID ----------
function nl_tid(string $s): string { return preg_match('/^[0-9a-f]{24}$/', $s) ? $s : ''; }
function nl_transfer_row(string $tid): ?array {
    if (nl_tid($tid) === '') return null;
    $st = nl_db()->prepare('SELECT * FROM lic_transfers WHERE id = ?');
    $st->execute([$tid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st->closeCursor();
    return $r;
}
/** offene, abgelaufene Anfragen als „abgelaufen“ markieren */
function nl_transfer_expire(): int {
    $st = nl_db()->prepare("UPDATE lic_transfers SET status = 'expired', pending_kid = NULL, done = ? WHERE status = 'pending' AND expires <= ?");
    $st->execute([time(), time()]);
    return $st->rowCount();
}
/** Empfänger über das interne Postfach benachrichtigen (wenn vorhanden; Fehler stoppen nichts) */
function nl_notify(int $uid, string $subject, string $text): bool {
    if ($uid <= 0) return false;
    if (isset($GLOBALS['__nl_notify']) && is_callable($GLOBALS['__nl_notify'])) return (bool)($GLOBALS['__nl_notify'])($uid, $subject, $text);   // Tests
    try {
        require_once __DIR__ . '/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostNode Lizenzen') . ' <noreply@' . inbox_domain() . ">\r\n"
            . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc($subject) . "\r\nMessage-ID: <lic-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
            . 'Date: ' . date('r') . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        return inbox_deliver($raw, inbox_address($uid), time()) === INBOX_EX_OK;
    } catch (Throwable $e) { return false; }
}
/** Übertragung anfragen (Absender = angemeldetes GhostID, dem der Schlüssel über seine VRChat-ID gehört) */
function nl_transfer_start(int $uid, string $kid, string $to, string $actor): array {
    nl_schema();
    $vid = nl_user_vid($uid);
    if ($vid !== '' && !vrc_session_ok(vrc_account($uid))) throw new NwError('Bitte zuerst bei VRChat neu anmelden – deine VRChat-Sitzung ist abgelaufen.');
    $r = nl_key_of_vid($vid, $kid);
    $why = nl_transfer_block($r);
    if ($why !== '') throw new NwError($why);
    nl_transfer_expire();
    $db = nl_db();
    $c = $db->prepare('SELECT COUNT(*) FROM lic_transfers WHERE from_uid = ? AND created > ?');
    $c->execute([$uid, time() - 86400]);
    $many = (int)$c->fetchColumn() >= NL_XFER_DAY_LIMIT;
    $c->closeCursor();
    if ($many || nw_rate_over('lict|' . $uid, 10)) throw new NwError('Höchstens ' . NL_XFER_DAY_LIMIT . ' Übertragungen am Tag – bitte morgen noch einmal.');
    $p = $db->prepare("SELECT COUNT(*) FROM lic_transfers WHERE kid = ? AND status = 'pending'");
    $p->execute([(string)$r['id']]);
    $open = (int)$p->fetchColumn() > 0;
    $p->closeCursor();
    if ($open) throw new NwError('Für diesen Schlüssel wartet schon eine Übertragung auf Bestätigung.');
    $to = trim($to);
    $u = $to !== '' && strlen($to) <= 64 ? site_db()->prepare('SELECT id, username, active FROM users WHERE lower(username) = lower(?)') : null;
    if ($u) { $q = $u; $q->execute([$to]); $u = $q->fetch(PDO::FETCH_ASSOC) ?: null; $q->closeCursor(); }
    if (!$u || !(int)$u['active']) throw new NwError('Keine aktive GhostID mit diesem Benutzernamen.');
    $toUid = (int)$u['id'];
    if ($toUid === $uid) throw new NwError('An dich selbst kannst du nicht übertragen.');
    $toVid = nl_user_vid($toUid);
    if ($toVid === '') throw new NwError('Das Empfänger-Konto hat kein (eindeutig) verbundenes VRChat-Konto – Schlüssel gehören immer zu einer VRChat-ID.');
    if (!vrc_session_ok(vrc_account($toUid))) throw new NwError('Das Empfänger-Konto muss sich erst neu bei VRChat anmelden.');
    if ($toVid === strtolower((string)$r['uid'])) throw new NwError('Das Empfänger-Konto hat dieselbe VRChat-ID.');
    if (nw_is_owner($toVid)) throw new NwError('An das Besitzer-Konto lässt sich nichts übertragen.');
    $tid = bin2hex(random_bytes(12));
    try {   // pending_kid ist UNIQUE: zwei gleichzeitige Anfragen für denselben Schlüssel → nur eine kommt durch
        $db->prepare("INSERT INTO lic_transfers (id, kid, from_uid, from_vrc, to_uid, to_vrc, created, expires, status, new_kid, done, pending_kid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', '', 0, ?)")
            ->execute([$tid, (string)$r['id'], $uid, strtolower((string)$r['uid']), $toUid, $toVid, time(), time() + NL_XFER_DAYS * 86400, (string)$r['id']]);
    } catch (PDOException $e) { throw new NwError('Für diesen Schlüssel wartet schon eine Übertragung auf Bestätigung.'); }
    nl_log($actor, 'Übertragung angefragt', (string)$r['id'], (string)$r['uid'], 'an GhostID #' . $toUid);
    audit('Nexus-Lizenz: Übertragung angefragt', (string)$r['id'] . ' → Konto #' . $toUid, 'security');
    nl_notify($toUid, 'Lizenz-Übertragung wartet auf dich', "Jemand möchte dir einen VRC-Nexus-Freischalt-Schlüssel (" . implode(', ', array_map(fn($t) => NL_TAGS[$t][1], nl_tag_list((string)$r['roles'])))
        . ") übertragen.\n\nAnnehmen oder ablehnen: Mein Bereich → Lizenzen (me.php?tab=lic). Die Anfrage gilt " . NL_XFER_DAYS . " Tage.");
    return ['id' => $tid, 'to' => (string)$u['username']];
}
/** Übertragung beantworten: accept/decline (Empfänger) oder cancel (Absender) */
function nl_transfer_answer(int $uid, string $tid, string $op, string $actor): array {
    nl_schema();
    nl_transfer_expire();
    $t = nl_transfer_row($tid);
    $mine = $t && (in_array($op, ['accept', 'decline'], true) ? (int)$t['to_uid'] === $uid : ($op === 'cancel' && (int)$t['from_uid'] === $uid));
    if (!$mine) throw new NwError('Übertragung nicht gefunden.');
    if ($t['status'] !== 'pending') throw new NwError($t['status'] === 'expired' ? 'Die Anfrage ist abgelaufen.' : 'Die Anfrage ist schon erledigt.');
    $db = nl_db();
    if ($op !== 'accept') {
        $st = $db->prepare("UPDATE lic_transfers SET status = ?, pending_kid = NULL, done = ? WHERE id = ? AND status = 'pending'");
        $st->execute([$op === 'decline' ? 'declined' : 'cancelled', time(), $t['id']]);
        if ($st->rowCount() !== 1) throw new NwError('Die Anfrage ist schon erledigt.');
        nl_log($actor, $op === 'decline' ? 'Übertragung abgelehnt' : 'Übertragung zurückgezogen', (string)$t['kid'], (string)$t['from_vrc']);
        audit($op === 'decline' ? 'Nexus-Lizenz: Übertragung abgelehnt' : 'Nexus-Lizenz: Übertragung zurückgezogen', (string)$t['kid'], 'security');
        return ['status' => $op === 'decline' ? 'declined' : 'cancelled'];
    }
    // vor der Transaktion: bei abgelaufener Sitzung bleibt die Anfrage offen
    require_once __DIR__ . '/vrchat.php';
    if (!vrc_session_ok(vrc_account($uid))) throw new NwError('Bitte zuerst bei VRChat neu anmelden – deine VRChat-Sitzung ist abgelaufen.');
    if (!vrc_session_ok(vrc_account((int)$t['from_uid']))) throw new NwError('Das Konto des Absenders muss sich erst neu bei VRChat anmelden.');
    // annehmen – alles in EINER Transaktion: Anfrage beanspruchen, alten Schlüssel per bedingtem UPDATE sperren (nur, wenn er noch
    // ungesperrt ist), neuen ausstellen. Zwei gleichzeitige Annahmen (oder zwei Anfragen) ergeben so höchstens EINEN neuen Schlüssel;
    // bei jedem Fehler wird alles zurückgerollt.
    $new = null; $r = null;
    $db->beginTransaction();
    try {
        $st = $db->prepare("UPDATE lic_transfers SET status = 'working' WHERE id = ? AND status = 'pending'");
        $st->execute([$t['id']]);
        if ($st->rowCount() !== 1) throw new NwError('Die Anfrage ist schon erledigt.');
        $r = nl_row((string)$t['kid']);
        if (!$r || strtolower((string)$r['uid']) !== (string)$t['from_vrc']) throw new NwError('Der Schlüssel gehört nicht mehr dem Absender.');
        $why = nl_transfer_block($r);
        if ($why !== '') throw new NwError($why);
        if (nl_user_vid((int)$t['from_uid']) !== (string)$t['from_vrc']) throw new NwError('Das Konto des Absenders ist nicht mehr mit diesem VRChat-Konto verbunden.');
        if (nl_user_vid($uid) !== (string)$t['to_vrc']) throw new NwError('Dein verbundenes VRChat-Konto hat sich geändert – bitte neu anfragen lassen.');
        $claim = $db->prepare("UPDATE lic_keys SET revoked = 1, revoked_src = 'web', token = '', token_enc = '', token_hash = '', updated = ? WHERE id = ? AND revoked = 0");
        $claim->execute([time(), (string)$r['id']]);
        if ($claim->rowCount() !== 1) throw new NwError('Der Schlüssel wurde inzwischen gesperrt oder schon übertragen.');
        $db->prepare("UPDATE lic_devices SET removed = 1, removed_by = 'revoked', removed_at = ? WHERE kid = ? AND removed = 0")->execute([time(), (string)$r['id']]);
        // Name/Notiz der bisherigen Person gehen nicht an den Empfänger („übertragen“)
        $new = nl_issue((string)$t['to_vrc'], nl_tag_list((string)$r['roles']), 0, '', 'übertragen', $actor, (int)$r['exp']);
        $db->prepare('UPDATE lic_keys SET replaced_by = ? WHERE id = ?')->execute([$new['id'], $r['id']]);
        $db->prepare("UPDATE lic_transfers SET status = 'accepted', pending_kid = NULL, new_kid = ?, done = ? WHERE id = ?")->execute([$new['id'], time(), $t['id']]);
        nl_log($actor, 'Übertragen', (string)$r['id'], (string)$r['uid'], 'an ' . $t['to_vrc'] . ' (neu: ' . $new['id'] . ')');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare("UPDATE lic_transfers SET status = 'failed', pending_kid = NULL, done = ? WHERE id = ? AND status = 'pending'")->execute([time(), $t['id']]);
        nl_log($actor, 'Übertragung fehlgeschlagen', (string)$t['kid'], (string)$t['from_vrc'], $e instanceof NwError ? $e->getMessage() : 'Fehler');
        if (!$e instanceof NwError) error_log('nexuslic: Übertragung fehlgeschlagen: ' . $e->getMessage());
        throw $e instanceof NwError ? $e : new NwError('Übertragen fehlgeschlagen.');
    }
    // nach dem Festschreiben: Sperrliste für nw_auth (Einstellungen, andere Datenbank) nachziehen – idempotent
    try { nl_set_revoked((string)$r['id'], true, 'web'); } catch (Throwable $e) { error_log('nexuslic: Sperrliste nach Übertragung nicht aktualisiert: ' . $r['id']); }
    audit('Nexus-Lizenz übertragen', (string)$r['id'] . ' → ' . $new['id'], 'security');
    nl_notify((int)$t['from_uid'], 'Lizenz übertragen', 'Dein VRC-Nexus-Freischalt-Schlüssel ' . $r['id'] . ' wurde übertragen und ist bei dir jetzt gesperrt.');
    return ['status' => 'accepted', 'id' => $new['id']];
}
/** offene Anfragen an dieses Konto */
function nl_transfers_in(int $uid): array {
    nl_schema();
    $st = nl_db()->prepare("SELECT t.id, t.kid, t.from_uid, t.created, t.expires, k.roles, k.exp FROM lic_transfers t LEFT JOIN lic_keys k ON k.id = t.kid WHERE t.to_uid = ? AND t.status = 'pending' AND t.expires > ? ORDER BY t.created DESC LIMIT 20");
    $st->execute([$uid, time()]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $u = user_load((int)$r['from_uid']);
        $out[] = ['id' => (string)$r['id'], 'kid' => (string)$r['kid'], 'from' => $u ? user_label($u) : 'unbekannt', 'tags' => nl_tag_list((string)($r['roles'] ?? '')), 'exp' => (int)($r['exp'] ?? 0), 'expires' => (int)$r['expires']];
    }
    return $out;
}
/** Übersicht für „Mein Bereich“ */
function nl_user_overview(int $uid): array {
    nl_schema();
    nl_transfer_expire();
    $vid = nl_user_vid($uid);
    $o = $vid !== '' ? nl_vid_overview($vid) : ['vrc_id' => '', 'keys' => []];
    return $o + ['linked' => $vid !== '', 'incoming' => nl_transfers_in($uid), 'remind' => nl_remind_days($uid), 'can_sign' => nl_can_sign()];
}

// ---------- Ablauf-Erinnerung ----------
function nl_remind_days(int $uid): int {
    $d = (int)user_pref($uid, 'lic_remind', (string)NL_REMIND_DEFAULT);
    return in_array($d, NL_REMIND_CHOICES, true) ? $d : NL_REMIND_DEFAULT;
}
function nl_remind_set(int $uid, int $days): int {
    if (!in_array($days, NL_REMIND_CHOICES, true)) throw new NwError('Ungültige Auswahl.');
    user_pref_set($uid, 'lic_remind', (string)$days);
    return $days;
}
/** fällige Erinnerungen (je Konto, Schlüssel und Ablaufdatum einmal) verschicken → Anzahl. $send(uid, betreff, text) für Tests */
function nl_remind_cron(int $max = 50, ?callable $send = null): int {
    nl_schema();
    nl_transfer_expire();
    $db = nl_db();
    $now = time();
    $st = $db->prepare('SELECT id, uid, roles, exp, revoked FROM lic_keys WHERE revoked = 0 AND exp > ? AND exp <= ? ORDER BY exp LIMIT 500');
    $st->execute([$now, $now + max(NL_REMIND_CHOICES) * 86400]);
    $seen = $db->prepare('SELECT COUNT(*) FROM lic_remind WHERE kid = ? AND user_id = ? AND exp = ?');
    $add = $db->prepare('INSERT INTO lic_remind (kid, user_id, exp, ts) VALUES (?, ?, ?, ?)');
    $sent = 0;
    require_once __DIR__ . '/vrchat.php';
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($sent >= $max) break;
        if (nl_status($r, $now) === 'revoked') continue;
        $users = vrc_users_for((string)$r['uid']);
        if (count($users) !== 1) continue;   // nur bei eindeutiger Zuordnung – nie an ein falsches Konto
        $uid = $users[0];
        $days = nl_remind_days($uid);
        if ($days === 0 || (int)$r['exp'] - $now > $days * 86400) continue;
        $seen->execute([(string)$r['id'], $uid, (int)$r['exp']]);
        $done = (int)$seen->fetchColumn() > 0;
        $seen->closeCursor();
        if ($done) continue;
        $left = max(1, (int)ceil(((int)$r['exp'] - $now) / 86400));
        $tags = implode(', ', array_map(fn($t) => NL_TAGS[$t][1], nl_tag_list((string)$r['roles']))) ?: 'ohne Tags';
        $subj = 'Dein VRC-Nexus-Schlüssel läuft in ' . $left . ($left === 1 ? ' Tag' : ' Tagen') . ' ab';
        $text = 'Dein Freischalt-Schlüssel ' . $r['id'] . ' (' . $tags . ') ist noch bis ' . date('d.m.Y', (int)$r['exp']) . " gültig.\n\nÜbersicht und Geräte: Mein Bereich → Lizenzen (me.php?tab=lic). Die Erinnerung stellst du dort ein.";
        $ok = $send ? (bool)$send($uid, $subj, $text) : nl_notify($uid, $subj, $text);
        if (!$ok) continue;   // nächster Lauf versucht es erneut
        $add->execute([(string)$r['id'], $uid, (int)$r['exp'], $now]);
        nl_log('task:nexuslic', 'Ablauf-Erinnerung', (string)$r['id'], (string)$r['uid'], 'Konto #' . $uid . ' · ' . $left . ' Tage');
        $sent++;
    }
    if (mt_rand(1, 20) === 1) $db->prepare('DELETE FROM lic_remind WHERE ts < ?')->execute([$now - 400 * 86400]);
    return $sent;
}
/** Hinweise für das Benachrichtigungs-Center (me_notes): bald ablaufende Schlüssel + offene Übertragungen */
function nl_user_notes(int $uid): array {
    $out = [];
    $vid = nl_user_vid($uid);
    $days = nl_remind_days($uid);
    if ($vid !== '' && $days > 0) {
        $st = nl_db()->prepare('SELECT id, roles, exp, revoked FROM lic_keys WHERE lower(uid) = ? AND revoked = 0 AND exp > ? AND exp <= ?');
        $st->execute([$vid, time(), time() + $days * 86400]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (nl_status($r) === 'revoked') continue;
            $left = max(1, (int)ceil(((int)$r['exp'] - time()) / 86400));
            $out[] = ['t' => (int)$r['exp'] - $days * 86400, 'icon' => '🔑', 'title' => 'Dein VRC-Nexus-Schlüssel läuft in ' . $left . ($left === 1 ? ' Tag' : ' Tagen') . ' ab', 'sub' => 'gültig bis ' . date('d.m.Y', (int)$r['exp']), 'href' => 'me.php?tab=lic'];
        }
    }
    foreach (nl_transfers_in($uid) as $t) $out[] = ['t' => (int)$t['expires'] - NL_XFER_DAYS * 86400, 'icon' => '🔑', 'title' => $t['from'] . ' möchte dir einen Schlüssel übertragen', 'sub' => 'Annehmen oder ablehnen', 'href' => 'me.php?tab=lic'];
    return $out;
}
