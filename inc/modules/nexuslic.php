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
 */
require_once __DIR__ . '/nexuswarn.php';
require_once __DIR__ . '/nexusacct.php';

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
const NL_SCHEMA = '3';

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
    set_setting('nexuslic_schema', NL_SCHEMA);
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
    nl_db()->prepare('UPDATE lic_keys SET token = ? WHERE id = ?')->execute([$ok ? trim($token) : '', $id]);
    return $ok;
}
/** 8.4: eigene Schlüssel für das Nexus-Konto zum Token – nur die eigene VRChat-ID, nie gesperrt/abgelaufen/Moderator */
function nl_mine(string $acct_token): array {
    nl_schema();
    $acc = nx_auth($acct_token);   // NxError → 401
    $vid = strtolower((string)$acc['vrc_id']);
    if (!nx_uid_ok($vid)) return ['keys' => [], 'at' => time()];
    $st = nl_db()->prepare("SELECT id, uid, roles, exp, token FROM lic_keys WHERE lower(uid) = ? AND revoked = 0 AND token <> '' AND (exp = 0 OR exp > ?) ORDER BY iat DESC LIMIT 20");
    $st->execute([$vid, time()]);
    $rev = nl_revoked();
    $keys = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array((string)$r['id'], $rev, true) || strtolower((string)$r['uid']) !== $vid) continue;
        if (!nl_token_ok((string)$r['token'], (string)$r['id'], $vid)) continue;   // nochmals: Unterschrift, gleiche ID/VRChat-ID, kein „mod“
        $keys[] = ['id' => (string)$r['id'], 'token' => (string)$r['token'], 'tags' => nl_tag_list((string)$r['roles']), 'exp' => (int)$r['exp']];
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
    $list = array_values(array_filter(nw_revoked(), fn($x) => $x !== $id));
    if ($on) $list[] = $id;
    set_setting('nexuswarn_revoked', implode(',', array_slice(array_values(array_unique($list)), 0, 2000)));
}
/** Schlüssel online prüfen */
function nl_check(string $token, string $version): array {
    nl_schema();
    try { $a = nw_auth($token); }
    catch (NwError $e) { return ['valid' => false, 'reason' => $e->getMessage()]; }
    if ($a['kid'] !== '') nl_db()->prepare('UPDATE lic_keys SET last_check = ?, checks = checks + 1, last_version = ? WHERE id = ?')->execute([time(), mb_substr(preg_replace('/[^0-9.]/', '', $version), 0, 20), $a['kid']]);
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
    return array_map(function ($r) { $r['delivered'] = ($r['token'] ?? '') !== ''; unset($r['token']); return $r; }, nl_db()->query('SELECT * FROM lic_keys ORDER BY iat DESC LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC));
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
    nl_db()->prepare("INSERT INTO lic_keys (id, uid, name, roles, iat, exp, note, revoked, revoked_src, updated, token, src, issued_by, replaced_by, ext) VALUES (?, ?, ?, ?, ?, ?, ?, 0, '', ?, ?, 'web', ?, '', 0)")
        ->execute([$id, $uid, nw_cut($name, 60), implode(',', $tags), $p['iat'], $exp, $note, time(), $tok, mb_substr($actor, 0, 80)]);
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
    nl_db()->prepare("UPDATE lic_keys SET exp = ?, token = ?, src = 'web', ext = ext + 1, updated = ? WHERE id = ?")->execute([$exp, $tok, time(), $r['id']]);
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
    nl_db()->prepare('UPDATE lic_keys SET replaced_by = ?, token = \'\' WHERE id = ?')->execute([$new['id'], $r['id']]);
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
