<?php
/**
 * 9.2 Fediverse / ActivityPub – föderierte Profile und öffentliche Beiträge (eigene Umsetzung nach W3C ActivityPub,
 * ActivityStreams 2.0, WebFinger RFC 7033, HTTP Signatures draft-cavage-12, NodeInfo 2.1).
 *
 * Grundregeln (docs/update-9.2-fediverse.md im App-Repo):
 *  - Opt-in je Person (öffentliches Profil + Schalter ap_on), global erst nach Admin-Freigabe (ap_enabled, Standard aus).
 *  - Nur ausdrücklich Öffentliches: Felder, die auf u.php freigegeben sind (me_public()), und Beiträge mit comm_posts.ap = 1.
 *  - Nie 18+: eine einzige Prüfstelle für Beiträge – ap_post_reason() / ap_publishable_post(). Nie nsfw_bio, nie Verified 18+.
 *  - Nie LGBTQIA+-Angaben (Pronomen/Identität nach Art. 9 DSGVO, eigene Tabellen der GhostCommunity, Konstante GQ_FEDERATE = false) – auch
 *    nicht bei Sichtbarkeit „alle Angemeldeten“; ein Test der GhostCommunity (LGBTQIA+) bricht ab, sobald Föderations-Code sie liest.
 *  - Keine VRChat-IDs außer dem freigegebenen Profil-Link (und nur mit ap_vrchat_link); IDs in Beitragstexten werden ersetzt.
 *  - Privat / aus / gesperrt → sofort nicht mehr ausliefern (WebFinger 404, Actor 410) und Delete(Actor) an alle Follower.
 *  - Abrufe fremder Server nur über ap_http(): https, Port 443, nur öffentliche IPs (auch nach DNS, IP festgenagelt), 10 s, 1 MB, ≤ 2 Weiterleitungen.
 *  - Version 1 ist nur ausgehend: fremde Inhalte werden nie gespeichert oder angezeigt (nur Zähler, Name + Handle der Follower).
 * Die GhostNode-Föderation 8.1 (fed.php, Ed25519) bleibt davon unabhängig.
 * Rückbau (Etappe R6b, inc/modules/apmove.php): GhostSocials ist der einzige föderierende Server. Je Actor mit Followern wird per signiertem `Move` zum
 * GhostSocials-Konto der GhostID umgezogen, danach antwortet die Webseite 12 Monate nur schlank (WebFinger + Actor mit movedTo, Inbox nur Undo/Delete),
 * dann 410. Tabelle ap_move; ap_local() liefert für umgezogene/stillgelegte Actors null (keine neuen Beiträge, keine Follower, kein Outbox).
 * Tabellen in der Site-Datenbank (ap_*), Spalte comm_posts.ap im Modul „vrchat“. Einrichtung über ap_schema().
 */
require_once __DIR__ . '/../core/common.php';
require_once __DIR__ . '/me.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over()

const AP_SCHEMA = '2';
const AP_PAGE = 20;
const AP_MAX_FOLLOWERS = 5000;
const AP_MAX_BODY = 262144;            // eingehend: 256 KB
const AP_FETCH_MAX = 1048576;          // ausgehende Abrufe: 1 MB
const AP_DATE_SKEW = 43200;            // Date-Kopf: höchstens 12 h Abweichung
const AP_SEEN_TTL = 7 * 86400;         // Wiederholungsschutz: 7 Tage
const AP_KEY_TTL = 86400;              // fremde Schlüssel: 24 h im Zwischenspeicher
const AP_BACKOFF = [60, 300, 1800, 7200, 43200, 86400];
const AP_GIVE_UP = 3 * 86400;
const AP_RUN_MAX = 200;
const AP_PUBLIC = 'https://www.w3.org/ns/activitystreams#Public';
const AP_CONTEXT = ['https://www.w3.org/ns/activitystreams', 'https://w3id.org/security/v1'];
const AP_ACTOR_TYPES = ['Person', 'Service', 'Application', 'Group', 'Organization'];
const AP_USER_KEYS = ['on' => 'ap_on', 'approve' => 'ap_approve', 'posts_auto' => 'ap_posts', 'followers_public' => 'ap_followers_public', 'discoverable' => 'ap_discoverable', 'vrchat_link' => 'ap_vrchat_link'];

class ApError extends RuntimeException {}

// ---------------------------------------------------------------- Einrichtung
function ap_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('ap_schema', '0') === AP_SCHEMA && in_array('ap_queue', db_tables($db), true)) return;
    me_schema();
    foreach ([
        "CREATE TABLE IF NOT EXISTS ap_keys (user_id INTEGER PRIMARY KEY, slug TEXT NOT NULL DEFAULT '', pub_pem TEXT NOT NULL, priv_enc TEXT NOT NULL, created INTEGER NOT NULL,
            live INTEGER NOT NULL DEFAULT 0, gone INTEGER NOT NULL DEFAULT 0)",
        "CREATE TABLE IF NOT EXISTS ap_followers (user_id INTEGER NOT NULL, actor TEXT NOT NULL, inbox TEXT NOT NULL DEFAULT '', shared_inbox TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '',
            handle TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'pending', follow_id TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, PRIMARY KEY (user_id, actor))",
        "CREATE TABLE IF NOT EXISTS ap_actors (id TEXT PRIMARY KEY, inbox TEXT NOT NULL DEFAULT '', shared_inbox TEXT NOT NULL DEFAULT '', key_id TEXT NOT NULL DEFAULT '', key_pem TEXT NOT NULL DEFAULT '',
            name TEXT NOT NULL DEFAULT '', handle TEXT NOT NULL DEFAULT '', fetched INTEGER NOT NULL DEFAULT 0, fail INTEGER NOT NULL DEFAULT 0)",
        "CREATE TABLE IF NOT EXISTS ap_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT '', target_inbox TEXT NOT NULL, host TEXT NOT NULL DEFAULT '',
            body TEXT NOT NULL, tries INTEGER NOT NULL DEFAULT 0, next_at INTEGER NOT NULL, created INTEGER NOT NULL, last_error TEXT NOT NULL DEFAULT '')",
        'CREATE INDEX IF NOT EXISTS idx_ap_queue_next ON ap_queue(next_at)',
        'CREATE TABLE IF NOT EXISTS ap_seen (id TEXT PRIMARY KEY, at INTEGER NOT NULL)',
        'CREATE TABLE IF NOT EXISTS ap_reactions (post_id INTEGER NOT NULL, actor TEXT NOT NULL, kind TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (post_id, actor, kind))',
        "CREATE TABLE IF NOT EXISTS ap_blocks (kind TEXT NOT NULL, value TEXT NOT NULL, user_id INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL, PRIMARY KEY (kind, value, user_id))",
        'CREATE TABLE IF NOT EXISTS ap_sent (post_id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, at INTEGER NOT NULL)',
        'CREATE TABLE IF NOT EXISTS ap_rate (k TEXT PRIMARY KEY, win INTEGER NOT NULL, n INTEGER NOT NULL)',
        // R6b: Umzugs-Stand je Actor (additiv): unlinked | aliased | moved | retired
        "CREATE TABLE IF NOT EXISTS ap_move (user_id INTEGER PRIMARY KEY, slug TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT '', target TEXT NOT NULL DEFAULT '', followers INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL DEFAULT 0, aliased_at INTEGER NOT NULL DEFAULT 0, moved_at INTEGER NOT NULL DEFAULT 0, legacy_until INTEGER NOT NULL DEFAULT 0, notified INTEGER NOT NULL DEFAULT 0,
            last_try INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '')",
        'CREATE INDEX IF NOT EXISTS idx_ap_move_slug ON ap_move(slug)',
    ] as $q) $db->exec($q);
    // Spalte comm_posts.ap (Community-Datenbank, Modul „vrchat“) – nur ergänzen, nie ändern
    try {
        require_once __DIR__ . '/vrchat.php';
        $v = vrc_db();
        if (!in_array('ap', db_columns($v, 'comm_posts'), true)) $v->exec('ALTER TABLE comm_posts ADD COLUMN ap INTEGER NOT NULL DEFAULT 0');
    } catch (Throwable $e) { error_log('ap_schema: ' . $e->getMessage()); }
    set_setting('ap_schema', AP_SCHEMA);
}

function ap_enabled(): bool { return setting('ap_enabled', '0') === '1'; }
function ap_authfetch(): bool { return setting('ap_authfetch', '0') === '1'; }

/** Öffentliche Basis (nur Schema + Host): Admin-Einstellung ap_base, sonst Website-Adresse */
function ap_base(): string {
    $s = setting('ap_base', '');
    if (preg_match('#^https://[a-z0-9.\-]+(:\d+)?$#', $s)) return $s;
    $p = parse_url(me_site());
    return 'https://' . strtolower((string)($p['host'] ?? 'localhost')) . (isset($p['port']) ? ':' . (int)$p['port'] : '');
}
function ap_host(): string { $p = parse_url(ap_base()); return strtolower((string)$p['host']) . (isset($p['port']) ? ':' . (int)$p['port'] : ''); }
function ap_actor_url(string $slug): string { return ap_base() . '/ap/u/' . rawurlencode($slug); }
function ap_note_url(int $id): string { return ap_base() . '/ap/p/' . $id; }
function ap_new_id(): string { return ap_base() . '/ap/a/' . bin2hex(random_bytes(16)); }
function ap_json(array $d): string { return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }

// ---------------------------------------------------------------- Schlüssel
/** Server-Schlüssel (32 Byte) für die privaten RSA-Schlüssel – data/keys/activitypub.key, 0600, nie in Git */
function ap_server_key(): string {
    $f = DATA_DIR . '/keys/activitypub.key';
    if (!is_file($f)) {
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0700, true);
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), LOCK_EX);
        @chmod($tmp, 0600);
        if (!@rename($tmp, $f)) @unlink($tmp);   // zwei Anfragen gleichzeitig: die erste gewinnt
    }
    $k = base64_decode(trim((string)file_get_contents($f)), true);
    if ($k === false || strlen($k) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) throw new RuntimeException('ActivityPub-Schlüssel beschädigt.');
    return $k;
}
function ap_seal(string $plain): string {
    $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'sb1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, ap_server_key()));
}
function ap_unseal(string $s): string {
    $raw = strpos($s, 'sb1:') === 0 ? base64_decode(substr($s, 4), true) : false;
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) throw new RuntimeException('Schlüssel nicht lesbar.');
    $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), ap_server_key());
    if ($p === false) throw new RuntimeException('Schlüssel nicht lesbar.');
    return $p;
}
function ap_key_row(int $uid): ?array {
    ap_schema();
    $st = site_db()->prepare('SELECT * FROM ap_keys WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}
/** RSA-2048 je Person, beim ersten Einschalten erzeugt; privater Schlüssel nur verschlüsselt in der Datenbank */
function ap_keys_ensure(int $uid, string $slug): array {
    $r = ap_key_row($uid);
    if ($r) return $r;
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$k || !openssl_pkey_export($k, $priv)) throw new RuntimeException('Schlüssel konnte nicht erzeugt werden.');
    $pub = (string)openssl_pkey_get_details($k)['key'];
    site_db()->prepare('INSERT INTO ap_keys (user_id, slug, pub_pem, priv_enc, created, live, gone) VALUES (?, ?, ?, ?, ?, 0, 0)')->execute([$uid, $slug, $pub, ap_seal($priv), time()]);
    return ap_key_row($uid);
}

// ---------------------------------------------------------------- Wer ist freigegeben?
function ap_prefs(int $uid): array {
    $d = me_get($uid)['d'];
    return ['on' => !empty($d['ap_on']), 'approve' => !array_key_exists('ap_approve', $d) || !empty($d['ap_approve']), 'posts_auto' => !empty($d['ap_posts']),
            'followers_public' => !empty($d['ap_followers_public']), 'discoverable' => !empty($d['ap_discoverable']), 'vrchat_link' => !empty($d['ap_vrchat_link'])];
}
/** VRChat-ID der Website-Person (für Beiträge und Community-Sanktionen) – nie nach außen */
function ap_vrc_of(int $uid): string { $v = me_vrc($uid); return $v ? strtolower($v['id']) : ''; }
/** Website-Person zu einer VRChat-ID (Autor eines Beitrags); bei mehreren verbundenen Konten die mit freigegebenem Profil zuerst */
function ap_uid_of_vrc(string $vrc): int {
    if ($vrc === '') return 0;
    try {
        require_once __DIR__ . '/vrchat.php';
        $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE lower(vrc_id) = ? ORDER BY user_id');
        $st->execute([strtolower($vrc)]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return 0; }
    foreach ($ids as $id) if (ap_local_uid($id)) return $id;
    return $ids[0] ?? 0;
}
function ap_sanction(string $vrc): array {
    if ($vrc === '') return ['banned' => 0, 'mute_until' => 0];
    try {
        require_once __DIR__ . '/vrchat.php';
        $st = vrc_db()->prepare('SELECT banned, mute_until FROM comm_sanctions WHERE vrc_id = ?');
        $st->execute([$vrc]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        return $r ?: ['banned' => 0, 'mute_until' => 0];
    } catch (Throwable $e) { return ['banned' => 0, 'mute_until' => 0]; }
}
/** Freigegebene Person per Adresse → [uid, slug, pr (me_public), prefs] oder null. Hier entscheidet sich, ob überhaupt etwas ausgeliefert wird. */
function ap_local(string $slug): ?array {
    if (!ap_enabled()) return null;
    $pr = me_public($slug);   // öffentlich, Adresse gültig, Konto aktiv
    if (!$pr) return null;
    $st = site_db()->prepare('SELECT p.user_id, u.expires_at FROM user_prefs p JOIN users u ON u.id = p.user_id WHERE p.slug = ? AND p.public = 1 AND u.active = 1');
    $st->execute([$pr['slug']]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$r) return null;
    if ((string)($r['expires_at'] ?? '') !== '' && (strtotime((string)$r['expires_at']) ?: PHP_INT_MAX) < time()) return null;
    $uid = (int)$r['user_id'];
    if (apm_blocks($uid)) return null;   // R6b: umgezogen oder stillgelegt → nichts mehr ausliefern (nur die Alt-Antwort in apmove.php)
    $pf = ap_prefs($uid);
    if (!$pf['on']) return null;
    $vrc = ap_vrc_of($uid);
    if (!empty(ap_sanction($vrc)['banned'])) return null;   // Community-Sperre wirkt wie Ausschalten
    return ['uid' => $uid, 'slug' => $pr['slug'], 'pr' => $pr, 'prefs' => $pf, 'vrc' => $vrc];
}
function ap_local_uid(int $uid): ?array {
    me_schema();
    $st = site_db()->prepare('SELECT slug FROM user_prefs WHERE user_id = ?');
    $st->execute([$uid]);
    $s = (string)$st->fetchColumn();
    $st->closeCursor();
    return $s !== '' ? ap_local($s) : null;
}

// ---------------------------------------------------------------- Texte
function ap_clean(string $s, int $max): string {   // fremder Text → reiner Text (ohne HTML und Steuerzeichen), gekappt
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = (string)preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $s);
    return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $s)), 0, $max);
}
/** VRChat-IDs (Personen, Welten, Avatare, Gruppen, Instanzen) aus föderierten Texten entfernen (Regel 4) */
function ap_redact(string $s): string {
    return (string)preg_replace('/\b(?:usr|wrld|avtr|grp)_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?::[^\s]*)?/i', '[VRChat-ID]', $s);
}
/** eigener Text → HTML: escapt, Zeilenumbrüche als <br>, https-/http-Links als <a rel="nofollow noopener"> */
function ap_html(string $text): string {
    $text = ap_redact(str_replace("\r", '', $text));
    $parts = preg_split('/(https?:\/\/[^\s<>"\']{3,300})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $out = '';
    foreach ($parts as $i => $p) {
        if ($i % 2 === 1) { $u = htmlspecialchars($p, ENT_QUOTES, 'UTF-8'); $out .= '<a href="' . $u . '" rel="nofollow noopener noreferrer" target="_blank">' . $u . '</a>'; }
        else $out .= nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8'), false);
    }
    return '<p>' . str_replace("\n", '', $out) . '</p>';
}
function ap_iso(int $ts): string { return gmdate('Y-m-d\TH:i:s\Z', $ts); }

// ---------------------------------------------------------------- Actor
function ap_actor_doc(array $loc): array {
    $pr = $loc['pr']; $slug = $loc['slug']; $id = ap_actor_url($slug);
    $k = ap_keys_ensure($loc['uid'], $slug);
    $att = [];
    foreach (array_slice((array)$pr['links'], 0, 4) as $l) {
        if (!preg_match('#^https://[^\s<>"]{4,200}$#', (string)$l)) continue;
        $u = htmlspecialchars((string)$l, ENT_QUOTES, 'UTF-8');
        $att[] = ['type' => 'PropertyValue', 'name' => 'Link', 'value' => '<a href="' . $u . '" rel="me nofollow noopener noreferrer" target="_blank">' . htmlspecialchars(preg_replace('#^https://#', '', (string)$l), ENT_QUOTES, 'UTF-8') . '</a>'];
    }
    if ($pr['role'] !== '') $att[] = ['type' => 'PropertyValue', 'name' => 'Rolle', 'value' => htmlspecialchars(mb_substr($pr['role'], 0, 60), ENT_QUOTES, 'UTF-8')];
    // VRChat-Profil: nur wenn auf der Profilseite freigegeben UND für das Fediverse eigens eingeschaltet; sonst nichts aus VRChat
    if ($loc['prefs']['vrchat_link'] && preg_match('#^https://vrchat\.com/home/user/usr_[0-9a-f-]{36}$#i', (string)$pr['vrc_url'])) {
        $u = htmlspecialchars($pr['vrc_url'], ENT_QUOTES, 'UTF-8');
        $att[] = ['type' => 'PropertyValue', 'name' => 'VRChat', 'value' => '<a href="' . $u . '" rel="me nofollow noopener noreferrer" target="_blank">VRChat-Profil</a>'];
    }
    $doc = ['@context' => AP_CONTEXT, 'id' => $id, 'type' => 'Person', 'preferredUsername' => $slug, 'name' => mb_substr($pr['name'], 0, 60),
        'summary' => $pr['bio'] !== '' ? ap_html(mb_substr($pr['bio'], 0, 500)) : '', 'url' => me_profile_url($slug),
        'inbox' => $id . '/inbox', 'outbox' => $id . '/outbox', 'followers' => $id . '/followers', 'following' => $id . '/following',
        'endpoints' => ['sharedInbox' => ap_base() . '/ap/inbox'],
        'manuallyApprovesFollowers' => $loc['prefs']['approve'], 'discoverable' => $loc['prefs']['discoverable'], 'indexable' => $loc['prefs']['discoverable']];
    if ($pr['since'] !== '' && ($t = strtotime($pr['since']))) $doc['published'] = gmdate('Y-m-d', $t) . 'T00:00:00Z';   // nur das Datum
    if ($att) $doc['attachment'] = $att;
    $doc['publicKey'] = ['id' => $id . '#main-key', 'owner' => $id, 'publicKeyPem' => $k['pub_pem']];
    return $doc;
}

// ---------------------------------------------------------------- Beiträge (EINE Prüfstelle)
function ap_post_row(int $id): ?array {
    require_once __DIR__ . '/vrchat.php';
    ap_schema();
    $st = vrc_db()->prepare('SELECT * FROM comm_posts WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}
function ap_media_row(string $id): ?array {
    if (!preg_match('/^[0-9a-f]{24}$/', $id)) return null;
    require_once __DIR__ . '/vrchat.php';
    $st = vrc_db()->prepare('SELECT * FROM comm_media WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}
/**
 * Warum ein Beitrag NICHT föderiert werden darf ('' = darf). Einzige Stelle für die 18+-Regel:
 * sichtbar, rating 'sfw', Hauptbeitrag, ausdrücklich geteilt (ap = 1), jedes Bild 'sfw' + 'ok', Autor freigegeben, nicht gesperrt/stumm.
 * $uid: nur für diese Person (Outbox) – sonst wird der Autor über seine VRChat-Verbindung bestimmt.
 */
function ap_post_reason(array $p, int $uid = 0): string {
    if (($p['status'] ?? '') !== 'visible') return 'status';
    if (($p['rating'] ?? '') !== 'sfw') return 'rating';
    if ((int)($p['parent'] ?? 0) !== 0) return 'parent';
    if ((int)($p['ap'] ?? 0) !== 1) return 'ap';
    $media = json_decode((string)($p['media'] ?? '[]'), true);
    if (!is_array($media)) return 'media';
    foreach ($media as $m) { $r = ap_media_row((string)$m); if (!$r || $r['rating'] !== 'sfw' || $r['status'] !== 'ok') return 'media'; }
    $owner = ap_uid_of_vrc((string)$p['author']);
    if (!$owner || ($uid && $owner !== $uid) || !ap_local_uid($owner)) return 'author';
    $s = ap_sanction(strtolower((string)$p['author']));
    if (!empty($s['banned'])) return 'banned';
    if ((int)$s['mute_until'] > time()) return 'muted';
    return '';
}
function ap_publishable_post(array $p, int $uid = 0): bool { return ap_post_reason($p, $uid) === ''; }

function ap_note(array $p, string $slug): array {
    $actor = ap_actor_url($slug);
    $n = ['id' => ap_note_url((int)$p['id']), 'type' => 'Note', 'attributedTo' => $actor, 'to' => [AP_PUBLIC], 'cc' => [$actor . '/followers'],
          'content' => ap_html((string)$p['text']), 'url' => ap_note_url((int)$p['id']), 'published' => ap_iso((int)$p['created']), 'sensitive' => false];
    if ((int)$p['edited'] > 0) $n['updated'] = ap_iso((int)$p['edited']);
    $att = [];
    foreach ((array)json_decode((string)$p['media'], true) as $m) {
        $r = ap_media_row((string)$m);
        if ($r && $r['rating'] === 'sfw' && $r['status'] === 'ok') $att[] = ['type' => 'Image', 'mediaType' => (string)$r['mime'], 'url' => ap_base() . '/ap/m/' . $r['id']];   // ohne Besitzer in der Adresse
    }
    if ($att) $n['attachment'] = $att;
    return $n;
}
function ap_create_of(array $note): array {
    return ['id' => preg_replace('#/ap/p/(\d+)$#', '/ap/a/create-$1', $note['id']), 'type' => 'Create', 'actor' => $note['attributedTo'], 'published' => $note['published'],
            'to' => $note['to'], 'cc' => $note['cc'], 'object' => $note];
}
/** Beiträge einer freigegebenen Person, absteigend; $before = Cursor (Beitrags-ID) */
function ap_posts_of(array $loc, int $before = 0, int $limit = AP_PAGE): array {
    if ($loc['vrc'] === '') return [];
    require_once __DIR__ . '/vrchat.php';
    $sql = "SELECT * FROM comm_posts WHERE author = ? AND ap = 1 AND status = 'visible' AND rating = 'sfw' AND parent = 0" . ($before > 0 ? ' AND id < ?' : '') . ' ORDER BY id DESC LIMIT ' . (int)($limit * 3);
    $st = vrc_db()->prepare($sql);
    $st->execute($before > 0 ? [$loc['vrc'], $before] : [$loc['vrc']]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) { if (ap_publishable_post($p, $loc['uid'])) $out[] = $p; if (count($out) >= $limit) break; }
    return $out;
}
function ap_posts_count(array $loc): int {
    if ($loc['vrc'] === '') return 0;
    $st = vrc_db()->prepare("SELECT COUNT(*) FROM comm_posts WHERE author = ? AND ap = 1 AND status = 'visible' AND rating = 'sfw' AND parent = 0");
    $st->execute([$loc['vrc']]);
    return (int)$st->fetchColumn();
}
function ap_outbox(array $loc, ?string $page): array {
    $id = ap_actor_url($loc['slug']) . '/outbox';
    if ($page === null) return ['@context' => AP_CONTEXT[0], 'id' => $id, 'type' => 'OrderedCollection', 'totalItems' => ap_posts_count($loc), 'first' => $id . '?page=true'];
    $before = ctype_digit($page) ? (int)$page : 0;
    $rows = ap_posts_of($loc, $before);
    $out = ['@context' => AP_CONTEXT[0], 'id' => $id . '?page=' . ($before ?: 'true'), 'type' => 'OrderedCollectionPage', 'partOf' => $id,
            'orderedItems' => array_map(fn($p) => ap_create_of(ap_note($p, $loc['slug'])), $rows)];
    if (count($rows) === AP_PAGE) $out['next'] = $id . '?page=' . (int)end($rows)['id'];
    return $out;
}
/** einzelner Beitrag (für /ap/p/<id> und Like/Announce/Flag) → [post, loc] oder null */
function ap_note_lookup(int $id): ?array {
    $p = ap_post_row($id);
    if (!$p || !ap_publishable_post($p)) return null;
    $loc = ap_local_uid(ap_uid_of_vrc((string)$p['author']));
    return $loc ? [$p, $loc] : null;
}
/** Bild eines föderierten Beitrags → [mime, Datei] oder null */
function ap_media_lookup(string $mid): ?array {
    $m = ap_media_row($mid);
    if (!$m || $m['rating'] !== 'sfw' || $m['status'] !== 'ok') return null;
    $st = vrc_db()->prepare("SELECT * FROM comm_posts WHERE ap = 1 AND status = 'visible' AND rating = 'sfw' AND parent = 0 AND media LIKE ? ORDER BY id DESC LIMIT 20");
    $st->execute(['%"' . $mid . '"%']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if (!in_array($mid, (array)json_decode((string)$p['media'], true), true) || !ap_publishable_post($p)) continue;
        $f = DATA_DIR . '/community/' . $mid . '.bin';
        return is_file($f) ? [(string)$m['mime'], $f] : null;
    }
    return null;
}
function ap_followers_count(int $uid, string $state = 'accepted'): int {
    $st = site_db()->prepare('SELECT COUNT(*) FROM ap_followers WHERE user_id = ? AND state = ?');
    $st->execute([$uid, $state]);
    return (int)$st->fetchColumn();
}
function ap_followers_doc(array $loc): array {
    $id = ap_actor_url($loc['slug']) . '/followers';
    $out = ['@context' => AP_CONTEXT[0], 'id' => $id, 'type' => 'OrderedCollection', 'totalItems' => ap_followers_count($loc['uid'])];
    if ($loc['prefs']['followers_public']) {
        $st = site_db()->prepare("SELECT actor FROM ap_followers WHERE user_id = ? AND state = 'accepted' ORDER BY created DESC LIMIT 1000");
        $st->execute([$loc['uid']]);
        $out['orderedItems'] = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    return $out;
}
function ap_following_doc(array $loc): array {
    return ['@context' => AP_CONTEXT[0], 'id' => ap_actor_url($loc['slug']) . '/following', 'type' => 'OrderedCollection', 'totalItems' => 0, 'orderedItems' => []];
}

// ---------------------------------------------------------------- WebFinger & NodeInfo
/** resource → Adresse (slug) oder null; nur dieser Host */
function ap_webfinger_slug(string $res): ?string {
    $res = trim($res); $host = ap_host();
    if (preg_match('/^acct:@?([a-z0-9][a-z0-9_-]{2,23})@([a-z0-9.\-:]+)$/i', $res, $m)) return strtolower($m[2]) === $host ? strtolower($m[1]) : null;
    $b = preg_quote(ap_base(), '#');
    if (preg_match('#^' . $b . '/(?:ap/u/|u/|u\.php\?n=)([a-z0-9][a-z0-9_-]{2,23})$#i', $res, $m)) return strtolower($m[1]);
    return null;
}
function ap_webfinger(string $res): ?array {
    $slug = ap_webfinger_slug($res);
    $loc = $slug !== null ? ap_local($slug) : null;
    if (!$loc && $slug !== null && ($lg = apm_legacy($slug)) && $lg['live']) return apm_legacy_webfinger($lg);   // R6b: Alt-Antwort
    if (!$loc) return null;   // nicht freigegeben = gibt es nicht (keine Unterscheidung)
    return ['subject' => 'acct:' . $loc['slug'] . '@' . ap_host(), 'aliases' => [ap_actor_url($loc['slug']), me_profile_url($loc['slug'])],
            'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => ap_actor_url($loc['slug'])],
                        ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => me_profile_url($loc['slug'])]]];
}
function ap_nodeinfo(): array {
    $n = 0;
    foreach (site_db()->query("SELECT slug FROM user_prefs WHERE public = 1 AND slug <> ''")->fetchAll(PDO::FETCH_COLUMN) as $s) if (ap_local((string)$s)) $n++;
    require_once __DIR__ . '/../core/accounts.php';
    return ['version' => '2.1', 'software' => ['name' => 'ghostnode', 'version' => '9.2', 'homepage' => ap_base() . '/'],
            'protocols' => ['activitypub'], 'services' => ['inbound' => [], 'outbound' => []],
            'openRegistrations' => function_exists('acc_reg_mode') && acc_reg_mode() === 'open', 'usage' => ['users' => ['total' => $n]],
            'metadata' => ['nodeName' => setting('site_title', 'GhostNode') ?: 'GhostNode']];
}

// ---------------------------------------------------------------- Sichere Abrufe (SSRF-Schutz)
/** öffentliche Unicast-Adresse? (keine privaten, Loopback-, Link-Local-, CGNAT-, Doku-, Multicast-, reservierten Netze; IPv4 in IPv6 wird mitgeprüft) */
function ap_ip_public(string $ip): bool {
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    if (strlen($bin) === 16) {
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return ap_ip_public((string)inet_ntop(substr($bin, 12)));   // ::ffff:a.b.c.d
        $bad6 = ['::/128', '::1/128', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8'];
        foreach ($bad6 as $c) if (ap_in_cidr($bin, $c)) return false;
        return (ord($bin[0]) & 0xe0) === 0x20;   // nur 2000::/3 (globale Unicast-Adressen)
    }
    $bad4 = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
             '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'];
    foreach ($bad4 as $c) if (ap_in_cidr($bin, $c)) return false;
    return true;
}
function ap_in_cidr(string $bin, string $cidr): bool {
    [$net, $bits] = explode('/', $cidr); $nb = inet_pton($net); $bits = (int)$bits;
    if ($nb === false || strlen($nb) !== strlen($bin)) return false;
    $bytes = intdiv($bits, 8); $rest = $bits % 8;
    if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) return false;
    if ($rest === 0) return true;
    $mask = (0xff << (8 - $rest)) & 0xff;
    return (ord($bin[$bytes]) & $mask) === (ord($nb[$bytes]) & $mask);
}
/** DNS: alle A-/AAAA-Adressen (in Tests ersetzbar über $GLOBALS['__ap_resolve']) */
function ap_resolve(string $host): array {
    if (isset($GLOBALS['__ap_resolve'])) return (array)($GLOBALS['__ap_resolve'])($host);
    $ips = (array)@gethostbynamel($host);
    foreach ((array)@dns_get_record($host, DNS_AAAA) as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
    return array_values(array_unique(array_filter($ips)));
}
/** Ziel prüfen → [host, port, ip]; wirft ApError */
function ap_target(string $url): array {
    if (strlen($url) > 1000) throw new ApError('Adresse zu lang');
    $p = parse_url($url);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) throw new ApError('nur https-Adressen');
    $port = (int)($p['port'] ?? 443);
    if ($port !== 443) throw new ApError('nur Port 443');
    $host = strtolower(trim((string)$p['host'], '[]'));
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
    else {
        if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,62}\.)+[a-z][a-z0-9-]{1,62}$/', $host) || preg_match('/(^|\.)(localhost|local|internal|lan|home|arpa|test|invalid|onion)$/', $host)) throw new ApError('kein öffentlicher Host');
        $ips = ap_resolve($host);
    }
    if (!$ips) throw new ApError('Host nicht auflösbar');
    foreach ($ips as $ip) if (!ap_ip_public((string)$ip)) throw new ApError('interne Adresse');
    return [$host, $port, (string)$ips[0]];
}
/**
 * HTTP-Anfrage an einen fremden Server → ['code', 'headers' (klein), 'body', 'error'].
 * Jede Weiterleitung wird neu geprüft (höchstens 2, nur bei GET), die geprüfte IP wird festgenagelt (DNS-Rebinding).
 */
function ap_http(string $method, string $url, array $headers = [], string $body = ''): array {
    for ($hop = 0; $hop <= 2; $hop++) {
        try { [$host, $port, $ip] = ap_target($url); } catch (ApError $e) { return ['code' => 0, 'headers' => [], 'body' => '', 'error' => $e->getMessage()]; }
        $r = isset($GLOBALS['__ap_http']) ? ($GLOBALS['__ap_http'])($method, $url, $headers, $body) : ap_http_curl($method, $url, $host, $port, $ip, $headers, $body);
        $r += ['code' => 0, 'headers' => [], 'body' => '', 'error' => ''];
        if (strlen((string)$r['body']) > AP_FETCH_MAX) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Antwort zu groß'];
        if ($method === 'GET' && in_array((int)$r['code'], [301, 302, 303, 307, 308], true) && !empty($r['headers']['location'])) {
            $loc = (string)$r['headers']['location'];
            if (strpos($loc, '//') === 0) $loc = 'https:' . $loc;
            elseif ($loc !== '' && $loc[0] === '/') $loc = 'https://' . $host . $loc;
            $url = $loc;
            continue;
        }
        return $r;
    }
    return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'zu viele Weiterleitungen'];
}
function ap_http_curl(string $method, string $url, string $host, int $port, string $ip, array $headers, string $body): array {
    $buf = ''; $hdr = []; $over = false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_NOSIGNAL => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)],
        CURLOPT_USERAGENT => 'GhostNode-ActivityPub/1 (+' . ap_base() . '/)', CURLOPT_HTTPHEADER => $headers, CURLOPT_ENCODING => '',
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdr) { $p = strpos($h, ':'); if ($p !== false) $hdr[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1)); return strlen($h); },
        CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf, &$over) { $buf .= $d; if (strlen($buf) > AP_FETCH_MAX) { $over = true; return 0; } return strlen($d); }]);
    if ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch);
    curl_close($ch);
    if ($over) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Antwort zu groß'];
    return ['code' => $code, 'headers' => $hdr, 'body' => $buf, 'error' => $err];
}
/** JSON-Dokument eines fremden Servers (nur Objekte; JSON-LD wird nicht expandiert) */
function ap_get_json(string $url): array {
    $r = ap_http('GET', $url, ['Accept: application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"']);
    $j = $r['code'] === 200 ? json_decode((string)$r['body'], true) : null;
    return [$r['code'], is_array($j) ? $j : null, $r['error']];
}

// ---------------------------------------------------------------- Fremde Actors & Schlüssel
function ap_url_host(string $u): string { $p = parse_url($u); return strtolower((string)($p['host'] ?? '')) . (isset($p['port']) ? ':' . (int)$p['port'] : ''); }
function ap_id_of($v): string { if (is_array($v)) $v = $v['id'] ?? ''; return is_string($v) ? $v : ''; }
function ap_url_ok(string $u): bool { return strlen($u) <= 300 && (bool)preg_match('#^https://[a-z0-9.\-]+(:\d+)?(/[^\s<>"]*)?$#i', $u); }
function ap_cached_actor(string $id): ?array {
    $st = site_db()->prepare('SELECT * FROM ap_actors WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}
/** Actor-Dokument auswerten und zwischenspeichern (nur bekannte Felder, Texte bereinigt, Inbox auf demselben Host) */
function ap_store_actor(array $doc): ?array {
    $id = ap_id_of($doc['id'] ?? '');
    if (!ap_url_ok($id) || !in_array((string)($doc['type'] ?? ''), AP_ACTOR_TYPES, true)) return null;
    $host = ap_url_host($id);
    $inbox = ap_id_of($doc['inbox'] ?? '');
    $shared = ap_id_of($doc['endpoints']['sharedInbox'] ?? '');
    if (!ap_url_ok($inbox) || ap_url_host($inbox) !== $host) return null;
    if ($shared !== '' && (!ap_url_ok($shared) || ap_url_host($shared) !== $host)) $shared = '';
    $keyId = ''; $pem = '';
    foreach ((isset($doc['publicKey']['id']) ? [$doc['publicKey']] : (array)($doc['publicKey'] ?? [])) as $k) {
        if (!is_array($k) || ap_id_of($k['owner'] ?? $id) !== $id || !is_string($k['publicKeyPem'] ?? null)) continue;
        if (ap_pem_ok($k['publicKeyPem'])) { $keyId = ap_id_of($k['id'] ?? ''); $pem = $k['publicKeyPem']; break; }
    }
    $user = ap_clean((string)($doc['preferredUsername'] ?? ''), 60);
    $row = ['id' => $id, 'inbox' => $inbox, 'shared_inbox' => $shared, 'key_id' => mb_substr($keyId, 0, 400), 'key_pem' => $pem,
            'name' => ap_clean((string)($doc['name'] ?? ''), 80) ?: $user, 'handle' => $user !== '' ? '@' . $user . '@' . $host : $id, 'fetched' => time(), 'fail' => 0];
    $db = site_db();
    $db->prepare('DELETE FROM ap_actors WHERE id = ?')->execute([$id]);
    $db->prepare('INSERT INTO ap_actors (id, inbox, shared_inbox, key_id, key_pem, name, handle, fetched, fail) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_values($row));
    return $row;
}
function ap_pem_ok(string $pem): bool {
    $k = @openssl_pkey_get_public($pem);
    if (!$k) return false;
    $d = openssl_pkey_get_details($k);
    return ($d['type'] ?? -1) === OPENSSL_KEYTYPE_RSA && (int)($d['bits'] ?? 0) >= 2048;
}
/** fremden Actor holen (Zwischenspeicher 24 h) */
function ap_actor_get(string $id, bool $fresh = false): ?array {
    if (!ap_url_ok($id)) return null;
    $c = ap_cached_actor($id);
    if ($c && !$fresh && (int)$c['fetched'] > time() - AP_KEY_TTL) return $c;
    if (nw_rate_over('apkey|all', 30)) return $c;   // fremde Abrufe insgesamt begrenzt
    [$code, $doc] = ap_get_json($id);
    if ($doc && ap_id_of($doc['id'] ?? '') === $id) return ap_store_actor($doc) ?? $c;
    if ($c) site_db()->prepare('UPDATE ap_actors SET fail = fail + 1 WHERE id = ?')->execute([$id]);
    return $code === 410 ? null : $c;
}
/** Schlüssel zu keyId → ['owner', 'pem', 'gone'] (Actor-Dokument mit publicKey oder eigenes Schlüssel-Dokument mit owner) */
function ap_key_for(string $keyId, bool $fresh = false): ?array {
    if (!ap_url_ok($keyId)) return null;
    if (!$fresh) {
        $st = site_db()->prepare('SELECT * FROM ap_actors WHERE key_id = ? AND fetched > ?');
        $st->execute([$keyId, time() - AP_KEY_TTL]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if ($c && $c['key_pem'] !== '') return ['owner' => $c['id'], 'pem' => $c['key_pem'], 'cached' => true];
    }
    if (nw_rate_over('apkey|all', 30)) return null;
    $docUrl = (string)preg_replace('/#.*$/', '', $keyId);
    [$code, $doc] = ap_get_json($docUrl);
    if (!$doc) return $code === 410 ? ['owner' => '', 'pem' => '', 'gone' => true] : null;
    if (in_array((string)($doc['type'] ?? ''), AP_ACTOR_TYPES, true)) {
        $a = ap_store_actor($doc);
        return $a && $a['key_id'] === $keyId ? ['owner' => $a['id'], 'pem' => $a['key_pem'], 'cached' => false] : null;
    }
    // eigenes Schlüssel-Dokument: Besitzer muss den Schlüssel selbst nennen
    $owner = ap_id_of($doc['owner'] ?? '');
    if (ap_id_of($doc['id'] ?? '') !== $keyId || $owner === '' || !is_string($doc['publicKeyPem'] ?? null)) return null;
    $a = ap_actor_get($owner, true);
    return $a && $a['key_id'] === $keyId && $a['key_pem'] === $doc['publicKeyPem'] ? ['owner' => $a['id'], 'pem' => $a['key_pem'], 'cached' => false] : null;
}

// ---------------------------------------------------------------- HTTP-Signaturen
function ap_sig_parse(string $h): array {
    $out = [];
    if (preg_match_all('/([a-zA-Z]+)="([^"]*)"/', $h, $m, PREG_SET_ORDER)) foreach ($m as $x) $out[strtolower($x[1])] = $x[2];
    if (preg_match_all('/([a-zA-Z]+)=(\d+)(?:,|$)/', $h, $m, PREG_SET_ORDER)) foreach ($m as $x) $out[strtolower($x[1])] ??= $x[2];
    return $out;
}
/** Digest-Kopf (RFC 3230) oder Content-Digest (RFC 9530) passt zum Body? */
function ap_digest_ok(array $h, string $body): bool {
    $want = base64_encode(hash('sha256', $body, true));
    if (isset($h['digest'])) foreach (explode(',', $h['digest']) as $d) { $d = trim($d); if (stripos($d, 'sha-256=') === 0 && hash_equals($want, substr($d, 8))) return true; }
    if (isset($h['content-digest']) && preg_match('/sha-256=:([A-Za-z0-9+\/=]+):/i', $h['content-digest'], $m) && hash_equals($want, $m[1])) return true;
    return false;
}
/**
 * Eingehende Signatur prüfen (draft-cavage-12, rsa-sha256 / hs2019). $h = Kopfzeilen klein geschrieben.
 * → ['ok' => bool, 'error' => …, 'owner' => Actor des Schlüssels, 'gone' => fremder Actor gelöscht]
 */
function ap_verify(string $method, string $target, array $h, string $body, string $actor, bool $needDigest = true): array {
    $sig = ap_sig_parse((string)($h['signature'] ?? (preg_match('/^Signature\s+(.*)$/i', (string)($h['authorization'] ?? ''), $m) ? $m[1] : '')));
    $keyId = (string)($sig['keyid'] ?? '');
    if ($keyId === '' || !isset($sig['signature'])) return ['ok' => false, 'error' => 'keine Signatur'];
    $alg = strtolower((string)($sig['algorithm'] ?? 'hs2019'));
    if (!in_array($alg, ['rsa-sha256', 'hs2019'], true)) return ['ok' => false, 'error' => 'Algorithmus'];
    $list = preg_split('/\s+/', strtolower(trim((string)($sig['headers'] ?? 'date')))) ?: [];
    foreach (['(request-target)', 'host', 'date'] as $need) if (!in_array($need, $list, true)) return ['ok' => false, 'error' => 'Kopf ' . $need . ' fehlt in der Signatur'];
    if ($needDigest && !in_array('digest', $list, true) && !in_array('content-digest', $list, true)) return ['ok' => false, 'error' => 'Digest fehlt in der Signatur'];
    if (strtolower(trim((string)($h['host'] ?? ''))) !== ap_host()) return ['ok' => false, 'error' => 'falscher Host'];   // für einen anderen Server signiert
    $t = strtotime((string)($h['date'] ?? '')) ?: 0;
    if (!$t || abs(time() - $t) > AP_DATE_SKEW) return ['ok' => false, 'error' => 'Datum außerhalb des Zeitfensters'];
    if ($needDigest && !ap_digest_ok($h, $body)) return ['ok' => false, 'error' => 'Digest passt nicht'];
    $lines = [];
    foreach ($list as $name) {
        if ($name === '(request-target)') $lines[] = '(request-target): ' . strtolower($method) . ' ' . $target;
        elseif ($name === '(created)' || $name === '(expires)') { $k = trim($name, '()'); if (!isset($sig[$k])) return ['ok' => false, 'error' => 'Kopf ' . $name]; $lines[] = $name . ': ' . $sig[$k]; }
        elseif (isset($h[$name])) $lines[] = $name . ': ' . trim((string)$h[$name]);
        else return ['ok' => false, 'error' => 'Kopf ' . $name . ' fehlt'];
    }
    if (isset($sig['expires']) && (int)$sig['expires'] < time()) return ['ok' => false, 'error' => 'Signatur abgelaufen'];
    if (ap_url_host($keyId) === '' || ap_url_host($keyId) !== ap_url_host($actor)) return ['ok' => false, 'error' => 'Schlüssel-Host passt nicht zum Actor'];
    $raw = base64_decode((string)$sig['signature'], true);
    if ($raw === false) return ['ok' => false, 'error' => 'Signatur unlesbar'];
    $str = implode("\n", $lines);
    $key = ap_key_for($keyId);
    if ($key && !empty($key['gone'])) return ['ok' => false, 'error' => 'Actor gelöscht', 'gone' => true];
    if (!$key) return ['ok' => false, 'error' => 'Schlüssel nicht abrufbar'];
    if ($key['owner'] !== $actor) return ['ok' => false, 'error' => 'Schlüssel gehört nicht zum Actor'];
    $ok = openssl_verify($str, $raw, $key['pem'], OPENSSL_ALGO_SHA256) === 1;
    if (!$ok && !empty($key['cached'])) {   // Schlüsselwechsel: einmal frisch holen
        $key = ap_key_for($keyId, true);
        if ($key && empty($key['gone']) && $key['owner'] === $actor) $ok = openssl_verify($str, $raw, $key['pem'], OPENSSL_ALGO_SHA256) === 1;
    }
    return $ok ? ['ok' => true, 'owner' => $actor, 'key_id' => $keyId] : ['ok' => false, 'error' => 'Signatur ungültig'];
}
/** ausgehende Anfrage signieren → Kopfzeilen (rsa-sha256 über (request-target) host date digest content-type) */
function ap_sign(int $uid, string $keyId, string $method, string $url, string $body, ?int $now = null): array {
    $k = ap_key_row($uid);
    if (!$k) throw new RuntimeException('kein Schlüssel');
    $p = parse_url($url);
    $host = strtolower((string)$p['host']) . (isset($p['port']) && (int)$p['port'] !== 443 ? ':' . (int)$p['port'] : '');
    $target = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    $date = gmdate('D, d M Y H:i:s', $now ?? time()) . ' GMT';
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    $ct = 'application/activity+json';
    $str = '(request-target): ' . strtolower($method) . ' ' . $target . "\nhost: " . $host . "\ndate: " . $date . "\ndigest: " . $digest . "\ncontent-type: " . $ct;
    if (!openssl_sign($str, $sig, ap_unseal((string)$k['priv_enc']), OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signieren fehlgeschlagen');
    return ['Host: ' . $host, 'Date: ' . $date, 'Digest: ' . $digest, 'Content-Type: ' . $ct, 'Accept: application/activity+json',
            'Signature: keyId="' . $keyId . '",algorithm="rsa-sha256",headers="(request-target) host date digest content-type",signature="' . base64_encode($sig) . '"'];
}

// ---------------------------------------------------------------- Sperren & Bremsen
function ap_blocked(string $actor, int $uid = 0): bool {
    $host = ap_url_host($actor);
    $st = site_db()->prepare("SELECT COUNT(*) FROM ap_blocks WHERE ((kind = 'domain' AND (value = ? OR ? LIKE ('%.' || value))) OR (kind = 'actor' AND value = ?)) AND (user_id = 0 OR user_id = ?)");
    $st->execute([$host, $host, $actor, $uid]);
    return (int)$st->fetchColumn() > 0;
}
function ap_block_add(string $kind, string $value, int $uid, string $reason): void {
    $value = $kind === 'domain' ? strtolower(trim(preg_replace('#^https?://#i', '', trim($value)), '/ ')) : trim($value);
    if ($kind === 'domain' && !preg_match('/^[a-z0-9]([a-z0-9-]*\.)+[a-z0-9-]{2,}(:\d+)?$/', $value)) throw new RuntimeException('Ungültige Domain.');
    if ($kind === 'actor' && !ap_url_ok($value)) throw new RuntimeException('Ungültiger Actor.');
    $db = site_db();
    $db->prepare('DELETE FROM ap_blocks WHERE kind = ? AND value = ? AND user_id = ?')->execute([$kind, $value, $uid]);
    $db->prepare('INSERT INTO ap_blocks (kind, value, user_id, reason, at) VALUES (?, ?, ?, ?, ?)')->execute([$kind, $value, $uid, mb_substr(ap_clean($reason, 200), 0, 200), time()]);
    // bestehende Follower aus dem gesperrten Bereich entfernen (bei eigener Sperre mit Reject, damit der fremde Server es weiß)
    $q = $uid ? 'SELECT * FROM ap_followers WHERE user_id = ?' : 'SELECT * FROM ap_followers';
    $st = $db->prepare($q); $st->execute($uid ? [$uid] : []);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $hit = $kind === 'actor' ? $f['actor'] === $value : (ap_url_host($f['actor']) === $value || str_ends_with(ap_url_host($f['actor']), '.' . $value));
        if (!$hit) continue;
        if ($uid) ap_reject($f);
        $db->prepare('DELETE FROM ap_followers WHERE user_id = ? AND actor = ?')->execute([$f['user_id'], $f['actor']]);
    }
}
/** Zähler je Schlüssel und Zeitfenster (für Grenzen über eine Minute hinaus) */
function ap_rate_over(string $key, int $max, int $window): bool {
    $k = hash('sha256', $key); $win = intdiv(time(), $window);
    $db = site_db();
    $st = $db->prepare('SELECT win, n FROM ap_rate WHERE k = ?'); $st->execute([$k]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r || (int)$r['win'] !== $win) { $db->prepare('DELETE FROM ap_rate WHERE k = ?')->execute([$k]); $db->prepare('INSERT INTO ap_rate (k, win, n) VALUES (?, ?, 1)')->execute([$k, $win]); return 1 > $max; }
    $db->prepare('UPDATE ap_rate SET n = n + 1 WHERE k = ?')->execute([$k]);
    return (int)$r['n'] + 1 > $max;
}

// ---------------------------------------------------------------- Eingang (Inbox)
/**
 * Eine Inbox-Anfrage verarbeiten → [HTTP-Code, Body]. $slug = persönliche Inbox (oder null = geteilte Inbox).
 * Reihenfolge: Größe/Typ/Bremse → Signatur (Date, Digest, Schlüssel = Actor) → Sperren → Wiederholung → Verarbeitung.
 */
function ap_inbox(string $method, string $target, array $h, string $body, ?string $slug, string $ip): array {
    ap_schema();
    $legacy = $slug !== null ? apm_legacy($slug) : null;   // R6b: umgezogener Actor in der Alt-Antwort: nur Undo/Delete
    $legacy = $legacy && $legacy['live'] ? $legacy : null;
    if (!ap_enabled() && !$legacy) return [404, ''];
    if ($method !== 'POST') return [405, ''];
    if ($slug !== null && !$legacy && !ap_local($slug)) return [ap_was_live($slug) ? 410 : 404, ''];
    if (strlen($body) > AP_MAX_BODY || (int)($h['content-length'] ?? 0) > AP_MAX_BODY) return [413, ''];
    $ct = strtolower((string)($h['content-type'] ?? ''));
    if (strpos($ct, 'application/activity+json') !== 0 && !(strpos($ct, 'application/ld+json') === 0)) return [415, ''];
    if (nw_rate_over('apin-ip|' . $ip, 300)) return [429, ''];
    $sig = ap_sig_parse((string)($h['signature'] ?? ''));
    $srcHost = ap_url_host((string)($sig['keyid'] ?? ''));
    if ($srcHost !== '' && nw_rate_over('apin-host|' . $srcHost, 120)) return [429, ''];
    $act = json_decode($body, true);
    if (!is_array($act) || !is_string($act['type'] ?? null)) return [400, ''];
    $actor = ap_id_of($act['actor'] ?? '');
    $aid = ap_id_of($act['id'] ?? '');
    if (!ap_url_ok($actor) || $aid === '' || strlen($aid) > 1000 || ap_url_host($aid) !== ap_url_host($actor)) return [400, ''];
    if (nw_rate_over('apin-actor|' . $actor, 30)) return [429, ''];
    if ($legacy && !in_array($act['type'], ['Undo', 'Delete'], true)) return [202, ''];   // R6b: Follow, Like, Create … werden nach dem Umzug nie mehr angenommen – vor der Signaturprüfung, damit Fremde keine Schlüsselabrufe auslösen
    $v = ap_verify($method, $target, $h, $body, $actor);
    if (!$v['ok']) {
        // gelöschter fremder Actor meldet sich ab: Schlüssel ist weg (410) – Follower-Einträge entfernen ist harmlos
        if (!empty($v['gone']) && $act['type'] === 'Delete' && ap_id_of($act['object'] ?? '') === $actor) { ap_forget_actor($actor); return [202, '']; }
        return [401, ''];
    }
    $local = $slug !== null ? ap_local($slug) : null;
    if (ap_blocked($actor, $local['uid'] ?? 0)) return [403, ''];
    $seen = hash('sha256', $aid);
    $st = site_db()->prepare('SELECT COUNT(*) FROM ap_seen WHERE id = ?'); $st->execute([$seen]);
    if ((int)$st->fetchColumn() > 0) return [202, ''];   // schon verarbeitet (Wiederholung) → nichts doppelt tun
    site_db()->prepare('INSERT OR IGNORE INTO ap_seen (id, at) VALUES (?, ?)')->execute([$seen, time()]);
    try { return ap_process($act, $actor, $local); }
    catch (Throwable $e) { error_log('ap_inbox: ' . $e->getMessage()); return [202, '']; }
}
function ap_was_live(string $slug): bool {
    $st = site_db()->prepare('SELECT COUNT(*) FROM ap_keys WHERE slug = ?'); $st->execute([strtolower($slug)]);
    return (int)$st->fetchColumn() > 0 || apm_legacy($slug) !== null;   // R6b: auch umgezogene Adressen (Schlüssel nach 12 Monaten gelöscht) → 410
}
/** lokaler Actor aus einer Objekt-Adresse (…/ap/u/<slug>) */
function ap_local_by_actor_url(string $u): ?array {
    $b = preg_quote(ap_base(), '#');
    return preg_match('#^' . $b . '/ap/u/([a-z0-9][a-z0-9_-]{2,23})$#', $u, $m) ? ap_local($m[1]) : null;
}
function ap_post_id_of_url(string $u): int {
    $b = preg_quote(ap_base(), '#');
    return preg_match('#^' . $b . '/ap/p/(\d{1,12})$#', $u, $m) ? (int)$m[1] : 0;
}
function ap_forget_actor(string $actor): void {
    $db = site_db();
    $db->prepare('DELETE FROM ap_followers WHERE actor = ?')->execute([$actor]);
    $db->prepare('DELETE FROM ap_actors WHERE id = ?')->execute([$actor]);
}
function ap_process(array $act, string $actor, ?array $local): array {
    $type = $act['type']; $obj = $act['object'] ?? null; $oid = ap_id_of($obj);
    $db = site_db();
    switch ($type) {
        case 'Follow': {
            $loc = ap_local_by_actor_url($oid);
            if (!$loc || ($local && $local['uid'] !== $loc['uid'])) return [202, ''];   // nicht (mehr) freigegeben → nichts preisgeben
            if (ap_rate_over('apfollow|' . ap_url_host($actor) . '|' . $loc['uid'], 20, 3600)) return [429, ''];
            $a = ap_actor_get($actor);
            if (!$a) return [202, ''];
            $row = ['user_id' => $loc['uid'], 'actor' => $actor, 'inbox' => $a['inbox'], 'shared_inbox' => $a['shared_inbox'], 'name' => $a['name'], 'handle' => $a['handle'],
                    'state' => 'pending', 'follow_id' => mb_substr(ap_id_of($act['id']), 0, 1000), 'created' => time()];
            $ex = $db->prepare('SELECT state FROM ap_followers WHERE user_id = ? AND actor = ?'); $ex->execute([$loc['uid'], $actor]); $was = $ex->fetchColumn(); $ex->closeCursor();
            if (ap_blocked($actor, $loc['uid']) || ($was === false && ap_followers_count($loc['uid']) + ap_followers_count($loc['uid'], 'pending') >= AP_MAX_FOLLOWERS)) { ap_reject($row); return [202, '']; }
            $row['state'] = $was === 'accepted' || !$loc['prefs']['approve'] ? 'accepted' : 'pending';
            $db->prepare('DELETE FROM ap_followers WHERE user_id = ? AND actor = ?')->execute([$loc['uid'], $actor]);
            $db->prepare('INSERT INTO ap_followers (user_id, actor, inbox, shared_inbox, name, handle, state, follow_id, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_values($row));
            if ($row['state'] === 'accepted') ap_accept($row, $loc['slug']);
            return [202, ''];
        }
        case 'Undo': {
            $inner = is_array($obj) ? $obj : [];
            $itype = (string)($inner['type'] ?? '');
            if ($itype !== '' && ap_id_of($inner['actor'] ?? $actor) !== $actor) return [202, ''];
            if ($itype === 'Follow' || $itype === '') {
                $target = ap_id_of($inner['object'] ?? '');
                if ($target !== '') { $l = ap_local_by_slug_any($target); if ($l) $db->prepare('DELETE FROM ap_followers WHERE user_id = ? AND actor = ?')->execute([$l, $actor]); }
                else $db->prepare('DELETE FROM ap_followers WHERE actor = ? AND follow_id = ?')->execute([$actor, $oid]);
            } elseif ($itype === 'Like' || $itype === 'Announce') {
                $pid = ap_post_id_of_url(ap_id_of($inner['object'] ?? ''));
                if ($pid) $db->prepare('DELETE FROM ap_reactions WHERE post_id = ? AND actor = ? AND kind = ?')->execute([$pid, hash('sha256', $actor), strtolower($itype)]);
            }
            return [202, ''];
        }
        case 'Delete':
            if ($oid === $actor) ap_forget_actor($actor);
            return [202, ''];   // gelöschte fremde Beiträge: wir speichern keine
        case 'Update':
            if (is_array($obj) && $oid === $actor && in_array((string)($obj['type'] ?? ''), AP_ACTOR_TYPES, true)) {
                $a = ap_actor_get($actor, true);   // nie dem mitgeschickten Inhalt trauen – frisch beim Absender holen
                if ($a) $db->prepare('UPDATE ap_followers SET inbox = ?, shared_inbox = ?, name = ?, handle = ? WHERE actor = ?')->execute([$a['inbox'], $a['shared_inbox'], $a['name'], $a['handle'], $actor]);
            }
            return [202, ''];
        case 'Like': case 'Announce': {
            $pid = ap_post_id_of_url($oid);
            if ($pid && ap_note_lookup($pid)) $db->prepare('INSERT OR IGNORE INTO ap_reactions (post_id, actor, kind, at) VALUES (?, ?, ?, ?)')->execute([$pid, hash('sha256', $actor), strtolower($type), time()]);
            return [202, ''];
        }
        case 'Create': {   // V1: Antworten werden nur gezählt, nie gespeichert
            $pid = is_array($obj) ? ap_post_id_of_url(ap_id_of($obj['inReplyTo'] ?? '')) : 0;
            if ($pid && ap_note_lookup($pid)) $db->prepare('INSERT OR IGNORE INTO ap_reactions (post_id, actor, kind, at) VALUES (?, ?, ?, ?)')->execute([$pid, hash('sha256', $actor . '|' . $oid), 'reply', time()]);
            return [202, ''];
        }
        case 'Flag': {
            if (ap_rate_over('apflag|' . ap_url_host($actor), 10, 3600)) return [429, ''];
            $objs = is_array($obj) && !isset($obj['id']) && !isset($obj['type']) ? $obj : [$obj];
            $reason = mb_substr('[Fediverse: ' . ap_url_host($actor) . '] ' . ap_clean((string)($act['content'] ?? ''), 460), 0, 500);
            $posts = []; $actors = [];
            foreach (array_slice($objs, 0, 20) as $o) { $u = ap_id_of($o); if ($pid = ap_post_id_of_url($u)) $posts[$pid] = 1; elseif (ap_local_by_actor_url($u)) $actors[] = $u; }
            require_once __DIR__ . '/vrchat.php';
            foreach (array_keys($posts) as $pid) {
                if (!ap_post_row($pid)) continue;
                vrc_db()->prepare("INSERT INTO comm_reports (post_id, reporter, reason, created, status, resolver, result) VALUES (?, ?, ?, ?, 'open', '', '')")->execute([$pid, 'ap:' . ap_url_host($actor), $reason, time()]);
            }
            if (!$posts && $actors) audit('ActivityPub-Meldung', implode(', ', array_map(fn($u) => basename($u), $actors)) . ' – ' . $reason, 'warn', ['id' => null, 'username' => 'Fediverse']);
            return [202, ''];
        }
        case 'Block': {
            $l = ap_local_by_slug_any($oid);
            if ($l) $db->prepare('DELETE FROM ap_followers WHERE user_id = ? AND actor = ?')->execute([$l, $actor]);
            return [202, ''];
        }
    }
    return [202, ''];   // Move und alles Unbekannte: verwerfen
}
/** Person zu einer eigenen Actor-Adresse, auch wenn sie gerade nicht freigegeben ist (für Undo/Block) */
function ap_local_by_slug_any(string $u): int {
    $b = preg_quote(ap_base(), '#');
    if (!preg_match('#^' . $b . '/ap/u/([a-z0-9][a-z0-9_-]{2,23})$#', $u, $m)) return 0;
    $st = site_db()->prepare('SELECT user_id FROM ap_keys WHERE slug = ?'); $st->execute([$m[1]]);
    return (int)$st->fetchColumn();
}

// ---------------------------------------------------------------- Ausgang (Warteschlange)
function ap_enqueue(int $uid, string $kind, array $activity, array $inboxes, int $stagger = 0, int $per = 50): int {
    $activity = ['@context' => AP_CONTEXT] + $activity;
    $body = ap_json($activity);
    $n = 0; $seen = [];
    $db = site_db();
    foreach ($inboxes as $ib) {
        if (!is_string($ib) || !ap_url_ok($ib) || isset($seen[$ib])) continue;
        $seen[$ib] = 1;
        if (ap_blocked($ib)) continue;
        $db->prepare('INSERT INTO ap_queue (user_id, kind, target_inbox, host, body, tries, next_at, created, last_error) VALUES (?, ?, ?, ?, ?, 0, ?, ?, \'\')')
           ->execute([$uid, $kind, $ib, ap_url_host($ib), $body, time() + ($stagger > 0 ? intdiv($n, max(1, $per)) * $stagger : 0), time()]);   // $stagger: je $per Ziele eine Staffel (R6b: Umzug gedrosselt)
        $n++;
    }
    return $n;
}
/** Ziel-Inboxen aller Follower (geteilte Inbox, falls vorhanden; je Ziel einmal) */
function ap_follower_inboxes(int $uid, bool $all = false): array {
    $st = site_db()->prepare('SELECT inbox, shared_inbox FROM ap_followers WHERE user_id = ?' . ($all ? '' : " AND state = 'accepted'"));
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['shared_inbox'] !== '' ? $r['shared_inbox'] : $r['inbox']] = 1;
    return array_keys($out);
}
function ap_follow_obj(array $f, string $slug): array {
    return ['id' => (string)$f['follow_id'], 'type' => 'Follow', 'actor' => (string)$f['actor'], 'object' => ap_actor_url($slug)];
}
function ap_accept(array $f, string $slug): void {
    ap_enqueue((int)$f['user_id'], 'accept', ['id' => ap_new_id(), 'type' => 'Accept', 'actor' => ap_actor_url($slug), 'object' => ap_follow_obj($f, $slug)], [$f['inbox']]);
}
function ap_reject(array $f): void {
    $k = ap_key_row((int)$f['user_id']);
    if (!$k || !ap_local_uid((int)$f['user_id'])) return;   // nicht freigegeben → kein Reject (wir verraten nichts)
    ap_enqueue((int)$f['user_id'], 'reject', ['id' => ap_new_id(), 'type' => 'Reject', 'actor' => ap_actor_url($k['slug']), 'object' => ap_follow_obj($f, $k['slug'])], [$f['inbox']]);
}

// ---------------------------------------------------------------- Ereignisse
/** Profil geändert / Schalter umgelegt / Konto gesperrt: Zustand abgleichen (sofort wirksam) */
function ap_sync_user(int $uid): string {
    ap_schema();
    if (apm_blocks($uid)) return 'moved';   // R6b: umgezogen/stillgelegt bleibt es (kein Wieder-Einschalten, kein Delete)
    $k = ap_key_row($uid);
    $loc = ap_local_uid($uid);
    if ($loc) {
        if ($k && (int)$k['live'] === 1 && $k['slug'] !== $loc['slug']) { ap_actor_off($uid); $k = ap_key_row($uid); }   // neue Adresse = neuer Actor
        if (!$k) { $k = ap_keys_ensure($uid, $loc['slug']); }
        if ((int)$k['live'] !== 1) { site_db()->prepare('UPDATE ap_keys SET live = 1, gone = 0, slug = ? WHERE user_id = ?')->execute([$loc['slug'], $uid]); return 'on'; }
        $inb = ap_follower_inboxes($uid);
        if ($inb) ap_enqueue($uid, 'update', ['id' => ap_new_id(), 'type' => 'Update', 'actor' => ap_actor_url($loc['slug']), 'to' => [AP_PUBLIC], 'object' => ap_actor_doc($loc)], $inb);
        return 'update';
    }
    if ($k && (int)$k['live'] === 1) { ap_actor_off($uid); return 'off'; }
    return 'none';
}
/**
 * Ausschalten (privat, ap_on aus, Konto gesperrt/gelöscht): ausstehende Zustellungen verwerfen, Delete(Actor) an alle bekannten
 * Follower-Inboxen, Follower und Beitrags-Merker entfernen. $purge (Konto gelöscht): Schlüssel nach der letzten Zustellung löschen.
 */
function ap_actor_off(int $uid, bool $purge = false): int {
    ap_schema();
    $k = ap_key_row($uid);
    $db = site_db();
    $db->prepare('DELETE FROM ap_queue WHERE user_id = ?')->execute([$uid]);
    $n = 0;
    if ($k && ((int)$k['live'] === 1 || ap_follower_inboxes($uid, true))) {
        $actor = ap_actor_url($k['slug']);
        $n = ap_enqueue($uid, 'delete_actor', ['id' => $actor . '#delete-' . time(), 'type' => 'Delete', 'actor' => $actor, 'to' => [AP_PUBLIC], 'object' => $actor], ap_follower_inboxes($uid, true));
    }
    $db->prepare('DELETE FROM ap_followers WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM ap_sent WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM ap_blocks WHERE user_id = ? AND ? = 1')->execute([$uid, $purge ? 1 : 0]);
    if ($k) $db->prepare('UPDATE ap_keys SET live = 0, gone = ? WHERE user_id = ?')->execute([$purge ? 1 : (int)$k['gone'], $uid]);
    if ($purge) $db->prepare('DELETE FROM ap_move WHERE user_id = ?')->execute([$uid]);   // R6b: Konto gelöscht → auch der Alt-Eintrag (WebFinger/Actor dann 404)
    if ($k && $purge && !$n) $db->prepare('DELETE FROM ap_keys WHERE user_id = ?')->execute([$uid]);   // nichts mehr zu signieren → Schlüssel zuletzt löschen
    return $n;
}
/** Beitrag neu/bearbeitet/geteilt/ausgeblendet/gelöscht/umgestuft → Create, Update oder Delete an die Follower */
function ap_post_changed(int $pid): string {
    ap_schema();
    if (!ap_enabled()) return 'off';
    $p = ap_post_row($pid);
    $st = site_db()->prepare('SELECT user_id FROM ap_sent WHERE post_id = ?'); $st->execute([$pid]); $sentUid = (int)$st->fetchColumn(); $st->closeCursor();
    $reason = $p ? ap_post_reason($p) : 'gone';
    if ($reason === '') {
        $uid = ap_uid_of_vrc((string)$p['author']);
        $loc = ap_local_uid($uid);
        $note = ap_note($p, $loc['slug']);
        $inb = ap_follower_inboxes($uid);
        if (!$sentUid) {
            site_db()->prepare('INSERT OR IGNORE INTO ap_sent (post_id, user_id, at) VALUES (?, ?, ?)')->execute([$pid, $uid, time()]);
            if ($inb) ap_enqueue($uid, 'create', ap_create_of($note), $inb);
            return 'create';
        }
        if ($inb) ap_enqueue($uid, 'update', ['id' => ap_new_id(), 'type' => 'Update', 'actor' => $note['attributedTo'], 'to' => $note['to'], 'cc' => $note['cc'], 'object' => $note], $inb);
        return 'update';
    }
    if ($sentUid && $reason !== 'muted') {   // stumm = nur keine neuen Zustellungen; alles andere → sofort Delete
        site_db()->prepare('DELETE FROM ap_sent WHERE post_id = ?')->execute([$pid]);
        $k = ap_key_row($sentUid);
        if ($k && (int)$k['live'] === 1) {
            $actor = ap_actor_url($k['slug']);
            $inb = ap_follower_inboxes($sentUid);
            if ($inb) ap_enqueue($sentUid, 'delete', ['id' => ap_new_id(), 'type' => 'Delete', 'actor' => $actor, 'to' => [AP_PUBLIC], 'object' => ['id' => ap_note_url($pid), 'type' => 'Tombstone']], $inb);
        }
        return 'delete';
    }
    return 'none';
}
/** neuer Community-Beitrag: „Neue öffentliche Beiträge teilen“ der Person übernehmen (nur sfw-Hauptbeiträge) */
function ap_post_created(int $pid): string {
    ap_schema();
    $p = ap_post_row($pid);
    if (!$p || $p['rating'] !== 'sfw' || (int)$p['parent'] !== 0) return 'none';
    $loc = ap_local_uid(ap_uid_of_vrc((string)$p['author']));
    if ($loc && $loc['prefs']['posts_auto']) vrc_db()->prepare('UPDATE comm_posts SET ap = 1 WHERE id = ?')->execute([$pid]);
    return ap_post_changed($pid);
}
/** Haken aus Community/Profil/Admin: nie die eigentliche Aktion stören */
function ap_hook(callable $fn): void { try { if (setting('ap_schema', '0') !== '0' || ap_enabled()) $fn(); } catch (Throwable $e) { error_log('activitypub: ' . $e->getMessage()); } }
function ap_hook_user(int $uid): void { ap_hook(fn() => ap_sync_user($uid)); }
function ap_hook_user_deleted(int $uid): void { ap_hook(fn() => ap_actor_off($uid, true)); }
function ap_hook_post(int $pid, bool $new = false): void { ap_hook(fn() => $new ? ap_post_created($pid) : ap_post_changed($pid)); }
function ap_hook_vrc(string $vrc): void { ap_hook(function () use ($vrc) { require_once __DIR__ . '/vrchat.php'; $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE lower(vrc_id) = ?'); $st->execute([strtolower($vrc)]); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) ap_sync_user((int)$u); }); }

// ---------------------------------------------------------------- Zustellung (Aufgabe „activitypub“)
function ap_deliver_one(array $q): array {
    $act = json_decode((string)$q['body'], true) ?: [];
    $keyId = (string)($act['actor'] ?? '') . '#main-key';
    $hdr = ap_sign((int)$q['user_id'], $keyId, 'POST', (string)$q['target_inbox'], (string)$q['body']);
    return ap_http('POST', (string)$q['target_inbox'], $hdr, (string)$q['body']);
}
function ap_task(int $max = AP_RUN_MAX): string {
    ap_schema();
    $db = site_db();
    $db->prepare('DELETE FROM ap_seen WHERE at < ?')->execute([time() - AP_SEEN_TTL]);
    $db->prepare('DELETE FROM ap_rate WHERE win < ?')->execute([intdiv(time(), 3600) - 48]);
    $exp = apm_expire();   // R6b: Alt-Antwort nach 12 Monaten beenden (Schlüssel löschen, danach 410) – auch bei ausgeschaltetem ActivityPub
    if (!ap_enabled()) {
        // R6b: ausgeschaltet → nichts Neues, aber schon eingereihte Umzugsmeldungen (Move) werden noch zugestellt: die Follower-Zeilen sind nach dem Umzug
        // gelöscht, ein nach AP_GIVE_UP verworfener Move wäre für immer verloren. Ein Move trägt nur die beiden Actor-Adressen.
        [$ok, $fail, $drop] = ap_deliver_due($max, 'move');
        return 'ActivityPub ist aus' . ($ok + $fail + $drop ? ' – Umzug: ' . $ok . ' zugestellt, ' . $fail . ' später erneut, ' . $drop . ' verworfen' : '') . ($exp ? ', ' . $exp . ' Alt-Antworten beendet' : '');
    }
    // Abgleich: Personen, die nicht mehr freigegeben sind (z. B. vom Admin deaktiviert, Community-Sperre) → Delete(Actor)
    $off = 0;
    foreach ($db->query('SELECT user_id FROM ap_keys WHERE live = 1')->fetchAll(PDO::FETCH_COLUMN) as $u) if (!ap_local_uid((int)$u)) { ap_actor_off((int)$u); $off++; }
    // Abgleich: geteilte Beiträge, die nicht mehr föderiert werden dürfen (Moderation, 18+, ausgeblendet) → Delete
    $del = 0;
    foreach ($db->query('SELECT post_id FROM ap_sent ORDER BY at LIMIT 1000')->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $p = ap_post_row((int)$pid); $why = $p ? ap_post_reason($p) : 'gone';
        if ($why !== '' && $why !== 'muted' && ap_post_changed((int)$pid) === 'delete') $del++;
    }
    [$ok, $fail, $drop] = ap_deliver_due($max);
    // Schlüssel gelöschter Konten zuletzt entfernen (wenn nichts mehr zuzustellen ist)
    foreach ($db->query('SELECT user_id FROM ap_keys WHERE gone = 1')->fetchAll(PDO::FETCH_COLUMN) as $u) {
        $c = $db->prepare('SELECT COUNT(*) FROM ap_queue WHERE user_id = ?'); $c->execute([(int)$u]);
        if (!(int)$c->fetchColumn()) $db->prepare('DELETE FROM ap_keys WHERE user_id = ? AND gone = 1')->execute([(int)$u]);
    }
    return $ok . ' zugestellt, ' . $fail . ' später erneut, ' . $drop . ' verworfen' . ($off ? ', ' . $off . ' Profile abgemeldet' : '') . ($del ? ', ' . $del . ' Beiträge zurückgezogen' : '') . ($exp ? ', ' . $exp . ' Alt-Antworten beendet' : '');
}
/** fällige Aufträge zustellen (höchstens $max; $kind = nur diese Art) → [zugestellt, später erneut, verworfen] */
function ap_deliver_due(int $max, ?string $kind = null): array {
    $db = site_db();
    $st = $db->prepare('SELECT * FROM ap_queue WHERE next_at <= ?' . ($kind !== null ? ' AND kind = ?' : '') . ' ORDER BY next_at, id LIMIT ' . (int)$max);
    $st->execute($kind !== null ? [time(), $kind] : [time()]);
    $ok = 0; $fail = 0; $drop = 0; $badHost = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $q) {
        $id = (int)$q['id'];
        if ((!in_array($q['kind'], ['delete_actor', 'move'], true) && !ap_local_uid((int)$q['user_id'])) || ap_blocked((string)$q['target_inbox']) || (int)$q['created'] < time() - AP_GIVE_UP) {
            $db->prepare('DELETE FROM ap_queue WHERE id = ?')->execute([$id]); $drop++; continue;
        }
        if (isset($badHost[$q['host']])) continue;   // Ziel antwortet gerade nicht → in diesem Lauf nicht weiter warten
        try { $r = ap_deliver_one($q); } catch (Throwable $e) { $r = ['code' => 0, 'error' => $e->getMessage()]; }
        $code = (int)$r['code'];
        if ($code >= 200 && $code < 300) { $db->prepare('DELETE FROM ap_queue WHERE id = ?')->execute([$id]); $ok++; continue; }
        if ($code === 410) {   // Ziel gibt es nicht mehr → Follower dazu entfernen
            $db->prepare('DELETE FROM ap_followers WHERE user_id = ? AND (inbox = ? OR shared_inbox = ?)')->execute([(int)$q['user_id'], $q['target_inbox'], $q['target_inbox']]);
            $db->prepare('DELETE FROM ap_queue WHERE id = ?')->execute([$id]); $drop++; continue;
        }
        if ($code === 0) $badHost[$q['host']] = 1;
        $tries = (int)$q['tries'] + 1;
        $db->prepare('UPDATE ap_queue SET tries = ?, next_at = ?, last_error = ? WHERE id = ?')
           ->execute([$tries, time() + AP_BACKOFF[min($tries - 1, count(AP_BACKOFF) - 1)], mb_substr(($code ? 'HTTP ' . $code : '') . ' ' . (string)($r['error'] ?? ''), 0, 200), $id]);
        $fail++;
    }
    return [$ok, $fail, $drop];
}

// ---------------------------------------------------------------- Person: Einstellungen & Follower (Mein Bereich, App)
function ap_status(int $uid): array {
    ap_schema();
    $p = me_get($uid); $pf = ap_prefs($uid);
    $loc = ap_local_uid($uid);
    return ['ok' => true, 'enabled_site' => ap_enabled(), 'on' => $pf['on'], 'live' => (bool)$loc, 'handle' => $p['slug'] !== '' ? '@' . $p['slug'] . '@' . ap_host() : '',
            'profile_public' => (int)$p['public'] === 1 && $p['slug'] !== '', 'approve' => $pf['approve'], 'posts_auto' => $pf['posts_auto'], 'followers_public' => $pf['followers_public'],
            'discoverable' => $pf['discoverable'], 'vrchat_link' => $pf['vrchat_link'], 'followers' => ap_followers_count($uid), 'pending' => ap_followers_count($uid, 'pending'),
            'move' => apm_public($uid)];   // R6b: null | {state, target, legacy_until}
}
function ap_set(int $uid, array $in): array {
    ap_schema();
    $p = me_get($uid); $d = $p['d'];
    foreach (AP_USER_KEYS as $k => $col) if (array_key_exists($k, $in)) $d[$col] = !empty($in[$k]) && $in[$k] !== '0' ? 1 : 0;
    if (!empty($in['on']) && $in['on'] !== '0') {
        if ((int)$p['public'] !== 1 || $p['slug'] === '') throw new RuntimeException('Erst die öffentliche Profilseite einschalten.');
    }
    $wasApprove = ap_prefs($uid)['approve'];
    me_put($uid, $d);
    if ($wasApprove && empty($d['ap_approve'])) {   // Bestätigung ausgeschaltet → offene Anfragen annehmen
        $loc = ap_local_uid($uid);
        $st = site_db()->prepare("SELECT * FROM ap_followers WHERE user_id = ? AND state = 'pending'"); $st->execute([$uid]);
        foreach ($loc ? $st->fetchAll(PDO::FETCH_ASSOC) : [] as $f) { site_db()->prepare("UPDATE ap_followers SET state = 'accepted' WHERE user_id = ? AND actor = ?")->execute([$uid, $f['actor']]); ap_accept($f, $loc['slug']); }
    }
    ap_sync_user($uid);
    return ap_status($uid);
}
function ap_followers_list(int $uid, string $state = 'accepted', int $page = 1, int $per = 50): array {
    ap_schema();
    $state = $state === 'pending' ? 'pending' : 'accepted';
    $page = max(1, $page);
    $st = site_db()->prepare('SELECT actor, handle, name, created, state FROM ap_followers WHERE user_id = ? AND state = ? ORDER BY created DESC LIMIT ' . (int)$per . ' OFFSET ' . (int)(($page - 1) * $per));
    $st->execute([$uid, $state]);
    $items = array_map(fn($r) => ['actor' => $r['actor'], 'handle' => ap_clean($r['handle'], 140), 'name' => ap_clean($r['name'], 80), 'since' => (int)$r['created'], 'state' => $r['state']], $st->fetchAll(PDO::FETCH_ASSOC));
    return ['items' => $items, 'total' => ap_followers_count($uid, $state), 'page' => $page];
}
function ap_follower_act(int $uid, string $actor, string $do): array {
    ap_schema();
    $db = site_db();
    $st = $db->prepare('SELECT * FROM ap_followers WHERE user_id = ? AND actor = ?'); $st->execute([$uid, $actor]);
    $f = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if ($do === 'block_domain' || $do === 'block_actor') {
        ap_block_add($do === 'block_domain' ? 'domain' : 'actor', $do === 'block_domain' ? ap_url_host($actor) : $actor, $uid, 'eigene Sperre');
        return ['ok' => true, 'msg' => 'Gesperrt.'];
    }
    if (!$f) throw new RuntimeException('Follower nicht gefunden.');
    if ($do === 'accept') {
        $loc = ap_local_uid($uid);
        if (!$loc) throw new RuntimeException('Dein Fediverse-Profil ist gerade aus.');
        $db->prepare("UPDATE ap_followers SET state = 'accepted' WHERE user_id = ? AND actor = ?")->execute([$uid, $actor]);
        if ($f['state'] !== 'accepted') ap_accept($f, $loc['slug']);
        return ['ok' => true, 'msg' => 'Angenommen.'];
    }
    if ($do === 'reject' || $do === 'remove') {
        ap_reject($f);
        $db->prepare('DELETE FROM ap_followers WHERE user_id = ? AND actor = ?')->execute([$uid, $actor]);
        return ['ok' => true, 'msg' => $do === 'reject' ? 'Abgelehnt.' : 'Entfernt.'];
    }
    throw new RuntimeException('Unbekannte Aktion.');
}
function ap_blocks_of(int $uid): array {
    $st = site_db()->prepare('SELECT kind, value, reason, at FROM ap_blocks WHERE user_id = ? ORDER BY at DESC'); $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function ap_block_remove(string $kind, string $value, int $uid): void { site_db()->prepare('DELETE FROM ap_blocks WHERE kind = ? AND value = ? AND user_id = ?')->execute([$kind, $value, $uid]); }
/** einzelnen eigenen Beitrag teilen / nicht mehr teilen – 18+ nie */
function ap_post_share(int $uid, int $pid, bool $share): array {
    ap_schema();
    $p = ap_post_row($pid);
    $vrc = ap_vrc_of($uid);
    if (!$p || $vrc === '' || strtolower((string)$p['author']) !== $vrc || $p['status'] === 'deleted') throw new RuntimeException('Nur eigene Beiträge.');
    if ($p['rating'] !== 'sfw') throw new RuntimeException('18+-Beiträge werden nie im Fediverse geteilt.');
    if ((int)$p['parent'] !== 0) throw new RuntimeException('Antworten werden nicht geteilt.');
    vrc_db()->prepare('UPDATE comm_posts SET ap = ? WHERE id = ?')->execute([$share ? 1 : 0, $pid]);
    $r = ap_post_changed($pid);
    return ['ok' => true, 'post_id' => $pid, 'share' => $share, 'federated' => ap_publishable_post(ap_post_row($pid))] + ($r !== 'none' ? ['event' => $r] : []);
}

// ---------------------------------------------------------------- Admin
function ap_admin_overview(): array {
    ap_schema();
    $db = site_db();
    $people = [];
    foreach ($db->query("SELECT p.user_id, p.slug, u.username FROM user_prefs p JOIN users u ON u.id = p.user_id WHERE p.slug <> '' ORDER BY p.slug")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!ap_prefs((int)$r['user_id'])['on']) continue;
        $people[] = ['uid' => (int)$r['user_id'], 'slug' => $r['slug'], 'username' => $r['username'], 'live' => (bool)ap_local((string)$r['slug']),
                     'followers' => ap_followers_count((int)$r['user_id']), 'pending' => ap_followers_count((int)$r['user_id'], 'pending')];
    }
    $q = $db->query('SELECT COUNT(*) AS n, SUM(CASE WHEN tries > 0 THEN 1 ELSE 0 END) AS failing, MIN(created) AS oldest FROM ap_queue')->fetch(PDO::FETCH_ASSOC);
    return ['enabled' => ap_enabled(), 'authfetch' => ap_authfetch(), 'base' => ap_base(), 'people' => $people,
            'blocks' => $db->query('SELECT kind, value, reason, at FROM ap_blocks WHERE user_id = 0 ORDER BY at DESC')->fetchAll(PDO::FETCH_ASSOC),
            'queue' => ['n' => (int)$q['n'], 'failing' => (int)$q['failing'], 'oldest' => (int)$q['oldest']],
            'move' => apm_overview(),
            'errors' => $db->query("SELECT id, host, kind, tries, next_at, last_error FROM ap_queue WHERE tries > 0 ORDER BY next_at LIMIT 20")->fetchAll(PDO::FETCH_ASSOC)];
}
function ap_admin_action(array $in): string {
    ap_schema();
    switch ((string)($in['do'] ?? '')) {
        case 'toggle':
            $on = !ap_enabled();
            if ($on) { $p = parse_url(me_site()); set_setting('ap_base', 'https://' . strtolower((string)($p['host'] ?? ''))); ap_server_key(); }
            set_setting('ap_enabled', $on ? '1' : '0');
            foreach (site_db()->query('SELECT user_id FROM user_prefs')->fetchAll(PDO::FETCH_COLUMN) as $u) if ($on && ap_prefs((int)$u)['on']) ap_sync_user((int)$u);
            return $on ? 'ActivityPub eingeschaltet (' . ap_base() . ').' : 'ActivityPub ausgeschaltet – nichts wird mehr ausgeliefert oder zugestellt (nur noch ausstehende Umzugsmeldungen und die Alt-Antwort umgezogener Profile).';
        case 'authfetch': set_setting('ap_authfetch', ap_authfetch() ? '0' : '1'); return ap_authfetch() ? 'Authorized fetch an: Outbox, Beiträge und Follower nur mit gültiger Signatur.' : 'Authorized fetch aus.';
        case 'block': ap_block_add('domain', (string)($in['value'] ?? ''), 0, (string)($in['reason'] ?? '')); return 'Domain gesperrt.';
        case 'unblock': ap_block_remove((string)($in['kind'] ?? 'domain') === 'actor' ? 'actor' : 'domain', (string)($in['value'] ?? ''), 0); return 'Sperre aufgehoben.';
        case 'user_off': {
            $uid = (int)($in['uid'] ?? 0);
            $p = me_get($uid); $d = $p['d']; $d['ap_on'] = 0; me_put($uid, $d);
            ap_sync_user($uid);
            return 'Fediverse-Profil ausgeschaltet (Delete an alle Follower).';
        }
        // R6b: Umzug zu GhostSocials (inc/modules/apmove.php) – nur Inhaber/RootAdmin (admin.php prüft role_is_system), Audit in admin.php
        case 'move_run': {
            $uid = (int)($in['uid'] ?? 0);
            return 'Umzug: ' . apm_run($uid > 0 ? 1 : max(1, min(50, (int)($in['max'] ?? APM_BATCH))), $uid > 0 ? $uid : null);
        }
        case 'microblog_freeze': {
            $on = !apm_microblog_frozen();
            set_setting('comm_microblog_frozen', $on ? '1' : '0');
            return $on ? 'Mikroblog der Webseite eingefroren: keine neuen Beiträge, Antworten oder Bearbeitungen – alte Beiträge bleiben lesbar.' : 'Mikroblog der Webseite wieder offen.';
        }
        case 'queue_clear': site_db()->exec('DELETE FROM ap_queue WHERE tries > 0'); return 'Fehlgeschlagene Zustellungen verworfen.';
        case 'run': return ap_task();
    }
    throw new RuntimeException('Unbekannte Aktion.');
}

require_once __DIR__ . '/apmove.php';   // R6b: Umzug zu GhostSocials + Alt-Antwort (ruft zurück in dieses Modul)
