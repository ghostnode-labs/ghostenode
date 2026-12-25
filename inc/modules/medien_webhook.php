<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks (Besitzerin): eigene Liste von Webhooks, an die man Bilder aus GhostMedia schicken kann. Eigene Umsetzung.
 *
 * Recht „media.webhook“: nur als Einzelfreigabe der Besitzerin je Konto (nie Rolle, nie RootAdmin von selbst, nie „Ansicht als Rolle“);
 * die Besitzerin (echtes Konto) hat es immer. Ohne Recht antwortet jede Aktion wie eine unbekannte und im HTML steht nichts davon.
 * Zwei Bereiche: „sfw“ und „nsfw“. Einträge des zweiten gibt es nur bei offenem 18+-Tor (in der Seite: NSFW-Modus; im Hintergrund:
 * medien_gate nsfw_ok + Altersbestätigung). Ein Bild gilt nur als „sfw“, wenn es die SFW-Prüfung besteht (medien_sfw_ok) – alles andere,
 * auch Unbekanntes, geht nur an 18+-Webhooks.
 *
 * Ablauf: Die Seite bekommt je Bild einen signierten Beleg (HMAC über Konto, Zeit, Quelle, Kennung – der Browser schickt nie eine Bild-Adresse).
 * Senden reiht ein (mwh_jobs/mwh_items). mwh_run() arbeitet ab (direkt nach dem Einreihen, beim Fortschritts-Abruf und in der Aufgabe
 * „medienversand“) und prüft vor JEDER Nachricht frisch: Recht, Not-Aus, Tor, Ziel an, Alterskennzeichnung, Beitrag (Minderjährigenschutz
 * ohne Ausnahme, auch für die Besitzerin). Die Bilder holt der Server selbst, entfernt Metadaten und lädt sie als Datei hoch (keine Hotlinks).
 *
 * Test-Haken: $GLOBALS['__mwh_now'] (Zeit), __net_http/__net_resolve (netguard), botlink_transport.
 */
require_once __DIR__ . '/medien.php';
require_once __DIR__ . '/medien_ablage.php';
require_once __DIR__ . '/medien_webhook_ziel.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/logs.php';

const MWH_PERM = 'media.webhook';
const MWH_MAX = 50;                 // Webhooks je Konto
const MWH_TEXT = 1500;              // Zeichen Zusatztext
const MWH_FILE = 10485760;          // je Datei
const MWH_UPLOAD = 25165824;        // je Nachricht zusammen (sonst wird aufgeteilt)
const MWH_SOURCE_MAX = 41943040;    // größtes Original, das geholt wird
const MWH_PER_MSG = 10;
const MWH_SELECT = 100;             // Bilder je Auftrag
const MWH_DAY = 300;                // Bild-Sendungen je Konto in 24 Stunden
const MWH_RATE = [[5, 5], [60, 30]];   // je Webhook: [Sekunden, Nachrichten]
const MWH_HIST = 50;
const MWH_KEEP = 2592000;           // 30 Tage
const MWH_TOKEN_TTL = 86400;
const MWH_TRIES = 4;
const MWH_BRAKES = 12;              // so oft darf Discord denselben Eintrag bremsen
/** Quellen, deren Bilder verschickt werden dürfen. „booru“: der Beitrag wird beim Senden frisch bei der Quelle abgefragt (id:…) */
const MWH_SOURCES = ['e621' => 'booru', 'e926' => 'booru', 'danbooru' => 'booru', 'gelbooru' => 'booru', 'rule34' => 'booru', 'yandere' => 'booru',
    'konachan' => 'booru', 'konachannet' => 'booru', 'waifuim' => 'beleg', 'waifupics' => 'beleg', 'eigen' => 'box'];
const MWH_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
const MWH_SINGLE = 'Zusammen zu groß – einzeln.';
const MWH_NOT_AGE = 'Der Kanal ist nicht altersbeschränkt – nicht gesendet.';
const MWH_NEED_OK = 'Bitte den Webhook bearbeiten und bestätigen: Der Kanal ist altersbeschränkt und nur für Erwachsene.';
const MWH_GONE = 'Der Beitrag ist nicht (mehr) verfügbar oder gesperrt.';

/** Fehler eines einzelnen Bildes; $spaeter = liegt nicht am Bild */
final class MwhSkip extends RuntimeException {
    public function __construct(string $msg, public bool $spaeter = false) { parent::__construct($msg); }
}

function mwh_now(): int { return (int)($GLOBALS['__mwh_now'] ?? time()); }

// ---------------------------------------------------------------- Recht und Tor

/** Darf dieses Konto JETZT? Direkt aus dem Einzelrecht (nie Rolle, nie RootAdmin-Status, nie „Ansicht als Rolle“) */
function mwh_may(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview']) || empty($u['active']) || (function_exists('user_expired') && user_expired($u))) return false;
    if (ma_allowed($u)) return true;   // das echte Konto der Besitzerin
    return in_array(MWH_PERM, uperm_active((int)$u['id']), true);
}

/** 18+-Tor ohne Sitzungs-Modus (Hintergrund): Recht nsfw.browse, Verified 18+, NSFW an, kein Not-Aus/Privat/Auszeit, Altersbestätigung */
function mwh_gate18(array $u): bool {
    try { $G = medien_gate($u); return !empty($G['nsfw_ok']) && !empty($G['age']); } catch (Throwable $e) { return false; }
}

/** Protokoll: SFW im allgemeinen, 18+ nur im 18+-Protokoll (dort steht sonst „🔞 ***“). Nie Titel oder Adresse. */
function mwh_protocol(array $u, string $what, string $detail, bool $adult): void {
    if ($adult) { log_record_nsfw('GhostMedia: ' . $what, ['actor_id' => (int)$u['id'], 'actor' => (string)($u['username'] ?? ''), 'detail' => $detail]); return; }
    audit('GhostMedia: ' . $what, $detail, 'info', $u);
}

// ---------------------------------------------------------------- Liste

function mwh_rows(int $uid): array {
    $q = site_db()->prepare('SELECT * FROM mwh_hooks WHERE user_id = ? ORDER BY pos, id');
    $q->execute([$uid]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
/** eigener Eintrag (fremde Nummer oder 18+ bei geschlossenem Tor: wie nicht vorhanden) */
function mwh_row(int $uid, int $id, bool $open): ?array {
    $q = site_db()->prepare('SELECT * FROM mwh_hooks WHERE id = ? AND user_id = ?');
    $q->execute([$id, $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    return $r && ($open || $r['bereich'] === 'sfw') ? $r : null;
}
function mwh_need(int $uid, int $id, bool $open): array {
    return mwh_row($uid, $id, $open) ?? throw new NsfwError('Unbekannter Webhook.');
}
/** Anzeige – ohne Adresse */
function mwh_view(array $r): array {
    return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'n' => $r['bereich'] === 'nsfw', 'aktiv' => (int)$r['aktiv'] === 1, 'absender' => (string)$r['absender'],
        'maske' => '…' . (string)$r['ende'], 'used' => (int)$r['used'], 'fehler' => (string)$r['fehler']];
}
function mwh_list(int $uid, bool $open): array {
    return array_values(array_map('mwh_view', array_filter(mwh_rows($uid), fn($r) => $open || $r['bereich'] === 'sfw')));
}
/** Adresse entschlüsseln → zerlegt oder null */
function mwh_target(array $r): ?array {
    $url = crypto_decrypt('medien_webhook', (string)$r['adresse']);
    return is_string($url) ? mwh_ziel()->parse($url) : null;
}

function mwh_clean(string $s, int $max): string {
    return mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f\p{Cf}]+/u', ' ', mb_scrub($s, 'UTF-8'))), 0, $max);
}

/** Anlegen (id leer) oder bearbeiten. Adresse leer beim Bearbeiten = behalten. */
function mwh_save(array $u, array $in, bool $open): array {
    $uid = (int)$u['id'];
    $id = (int)($in['id'] ?? 0);
    $old = $id > 0 ? mwh_need($uid, $id, $open) : null;
    $name = mwh_clean((string)($in['name'] ?? ''), 60);
    if ($name === '') throw new NsfwError('Bitte einen Namen eintragen.');
    $area = (string)($in['bereich'] ?? 'sfw');
    if ($area !== 'sfw' && !($area === 'nsfw' && $open)) throw new NsfwError('Unbekannter Bereich.');
    $sender = mwh_clean((string)($in['absender'] ?? ''), 80);
    if ($sender !== '' && preg_match('/discord|clyde|```|^(everyone|here)$|[@#:]/iu', $sender)) throw new NsfwError('Diesen Absendernamen lässt Discord nicht zu.');
    $active = !empty($in['aktiv']) ? 1 : 0;
    $new = trim((string)($in['url'] ?? ''));
    if ($old === null && $new === '') throw new NsfwError('Bitte die Webhook-Adresse eintragen.');
    // einmalige ausdrückliche Bestätigung je neuem Ziel im 18+-Bereich (mit Zeitpunkt gespeichert)
    $confirm = $area === 'nsfw' && ($old === null || $new !== '' || $old['bereich'] !== 'nsfw' || (int)$old['alter_ok'] === 0);
    if ($confirm && empty($in['alter_ok'])) throw new NsfwError('Bitte bestätigen: Der Kanal ist altersbeschränkt und nur geprüfte Erwachsene haben Zugriff.');
    $set = ['name' => $name, 'bereich' => $area, 'absender' => $sender, 'aktiv' => $active, 'updated' => mwh_now()];
    if ($confirm) $set['alter_ok'] = mwh_now(); elseif ($area !== 'nsfw') $set['alter_ok'] = 0;
    if ($new !== '') {
        $z = mwh_ziel()->parse($new);
        if ($z === null) throw new NsfwError('Das ist keine gültige Discord-Webhook-Adresse (https://discord.com/api/webhooks/…).');
        $info = mwh_ziel()->info($z);
        if ($info['st'] === 'weg') throw new NsfwError('Discord kennt diesen Webhook nicht.');
        $ref = $info['channel'] !== '' ? $info['channel'] : $z['id'];
        $set += ['adresse' => crypto_encrypt('medien_webhook', MwhDiscord::full($z)), 'ende' => substr($ref, -4), 'channel_id' => $info['channel'], 'guild_id' => $info['guild'],
            'fehler' => '', 'sperre' => 0, 'takte' => ''];
    } elseif ($active && $old !== null && (int)$old['aktiv'] === 0) $set['fehler'] = '';
    // prüfbar und nicht altersbeschränkt: schon beim Speichern ablehnen
    if ($confirm) {
        $check = $new !== '' ? $z : mwh_target($old);
        if ($check !== null && mwh_age_check($check, ['channel_id' => (string)($old['channel_id'] ?? ''), 'guild_id' => (string)($old['guild_id'] ?? '')]) === 'nein')
            throw new NsfwError('Der Kanal ist nicht altersbeschränkt.');
    }
    $db = site_db();
    if ($old === null) {
        $rows = mwh_rows($uid);
        if (count($rows) >= MWH_MAX) throw new NsfwError('Die Liste ist voll – bitte erst einen Eintrag löschen.');
        $set += ['user_id' => $uid, 'created' => mwh_now(), 'pos' => $rows ? max(array_map(fn($r) => (int)$r['pos'], $rows)) + 1 : 1];
        $db->prepare('INSERT INTO mwh_hooks (' . implode(', ', array_keys($set)) . ') VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')')->execute(array_values($set));
    } else {
        $db->prepare('UPDATE mwh_hooks SET ' . implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($set))) . ' WHERE id = ? AND user_id = ?')->execute([...array_values($set), $id, $uid]);
    }
    mwh_protocol($u, $old === null ? 'Webhook angelegt' : 'Webhook geändert', $name, $area === 'nsfw' || ($old !== null && $old['bereich'] === 'nsfw'));
    return ['msg' => 'Gespeichert.', 'hooks' => mwh_list($uid, $open)];
}

function mwh_delete(array $u, int $id, bool $open): array {
    $uid = (int)$u['id'];
    $r = mwh_need($uid, $id, $open);
    mwh_cancel_items('hook_id = ? AND user_id = ?', [$id, $uid], 'Webhook gelöscht.');
    site_db()->prepare('DELETE FROM mwh_hooks WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    mwh_protocol($u, 'Webhook gelöscht', (string)$r['name'], $r['bereich'] === 'nsfw');
    return ['msg' => 'Gelöscht.', 'hooks' => mwh_list($uid, $open)];
}

/** eine Stelle nach oben/unten (nur unter den sichtbaren Einträgen) */
function mwh_move(int $uid, int $id, int $dir, bool $open): array {
    mwh_need($uid, $id, $open);
    $all = mwh_rows($uid);
    $vis = array_values(array_filter($all, fn($r) => $open || $r['bereich'] === 'sfw'));
    $i = array_search($id, array_map(fn($r) => (int)$r['id'], $vis), true);
    $j = $i + ($dir < 0 ? -1 : 1);
    if ($i !== false && isset($vis[$j])) {
        $ids = array_map(fn($r) => (int)$r['id'], $all);
        $a = array_search($id, $ids, true); $b = array_search((int)$vis[$j]['id'], $ids, true);
        [$ids[$a], $ids[$b]] = [$ids[$b], $ids[$a]];
        $q = site_db()->prepare('UPDATE mwh_hooks SET pos = ? WHERE id = ? AND user_id = ?');
        foreach ($ids as $p => $x) $q->execute([$p + 1, $x, $uid]);
    }
    return ['hooks' => mwh_list($uid, $open)];
}

// ---------------------------------------------------------------- Belege

function mwh_sign(array $pl): string {
    $b = ma_b64((string)json_encode($pl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $b . '.' . substr(hash_hmac('sha256', 'medien-webhook-v1|' . $b, nsfw_proxy_secret()), 0, 40);
}
/** → Inhalt eines gültigen, frischen Belegs DIESES Kontos oder null */
function mwh_verify(string $token, int $uid): ?array {
    [$b, $s] = explode('.', $token, 2) + [1 => ''];
    if (strlen($token) > 12000 || !hash_equals(substr(hash_hmac('sha256', 'medien-webhook-v1|' . $b, nsfw_proxy_secret()), 0, 40), $s)) return null;
    $pl = json_decode((string)base64_decode(strtr($b, '-_', '+/')), true);
    if (!is_array($pl) || $uid <= 0 || ($pl['b'] ?? 0) !== $uid || !isset(MWH_SOURCES[$pl['q'] ?? '']) || !is_string($pl['i'] ?? null) || !is_int($pl['s'] ?? null) || !is_int($pl['z'] ?? null)) return null;
    return mwh_now() - $pl['z'] <= MWH_TOKEN_TTL && $pl['z'] <= mwh_now() + 300 ? $pl : null;
}

/**
 * Beleg für einen Beitrag, den der Server gerade selbst ausgegeben hat. $fresh = frisch von der Quelle durch den Filter; sonst stammen die
 * Angaben aus gespeicherten Daten des Browsers (Favoriten): dann nur Quellen, die beim Senden frisch abgefragt werden – „sfw“ höchstens bei
 * gültiger Server-Signatur (die Schlagwörter sind davon nicht gedeckt, darum nie ohne neue Abfrage).
 */
function mwh_issue(array $p, int $uid, bool $fresh): ?array {
    $q = (string)($p['provider'] ?? '');
    $id = (string)($p['id'] ?? '');
    $kind = MWH_SOURCES[$q] ?? null;
    if ($kind === null || $id === '' || !empty($p['video'])) return null;
    $ext = strtolower((string)($p['ext'] ?? ''));
    if ($ext === '') $ext = ma_ext_of((string)($p['url'] ?? ''), '');
    if (!in_array($ext, MWH_EXT, true) || ($kind === 'booru' && !preg_match('/^\d{1,12}$/D', $id)) || (!$fresh && $kind !== 'booru')) return null;
    $signed = is_string($p['sig'] ?? null) && $p['sig'] !== '' && hash_equals(medien_sfw_sig($p), $p['sig']);
    $sfw = 0;
    if (($fresh || $signed) && $kind !== 'box') {
        $old = $GLOBALS['__nsfw_owner_free'] ?? null;
        $GLOBALS['__nsfw_owner_free'] = false;
        $sfw = medien_sfw_ok($p) ? 1 : 0;
        $GLOBALS['__nsfw_owner_free'] = $old;
    }
    $pl = ['b' => $uid, 'z' => mwh_now(), 'q' => $q, 'i' => $id, 's' => $sfw];
    if ($kind === 'beleg') $pl += ['u' => (string)($p['url'] ?? ''), 'g' => array_slice(array_values(array_map('strval', (array)($p['tags'] ?? []))), 0, 80), 't' => mb_substr((string)($p['title'] ?? ''), 0, 200),
        'r' => (string)($p['rating'] ?? 'e'), 'a' => array_slice(array_values(array_map('strval', (array)($p['artists'] ?? []))), 0, 5), 'p' => (string)($p['page'] ?? '')];
    return ['wh' => mwh_sign($pl), 'whs' => $sfw];
}

/** Antwort einer Suche ($fresh) bzw. der Favoriten um die Belege ergänzen (nur mit Recht aufgerufen) */
function mwh_annotate(array $posts, int $uid, bool $fresh): array {
    foreach ($posts as &$p) {
        if (!is_array($p)) continue;
        unset($p['wh'], $p['whs']);
        if ($x = mwh_issue($p, $uid, $fresh)) $p += $x;
    }
    unset($p);
    return $posts;
}

// ---------------------------------------------------------------- Einreihen

function mwh_lock(string $name, bool $wait) {
    $d = DATA_DIR . '/medien-webhook';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    $h = fopen($d . '/' . $name . '.lock', 'c');
    if ($h && flock($h, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) return $h;
    if ($h) fclose($h);
    return null;
}

function mwh_sent_today(int $uid): int {
    $q = site_db()->prepare("SELECT COUNT(*) FROM mwh_items WHERE user_id = ? AND created > ? AND status IN ('neu', 'gesendet')");
    $q->execute([$uid, mwh_now() - 86400]);
    return (int)$q->fetchColumn();
}

/** $in: tokens (JSON), hooks (JSON [id]), text, quelle, spoiler → ['job' => id, 'msg'] */
function mwh_enqueue(array $u, array $in, bool $open): array {
    $uid = (int)$u['id'];
    if (nx_panic_on()) throw new NsfwError('Gerade ist der Versand gesperrt.');
    $tokens = json_decode((string)($in['tokens'] ?? '[]'), true);
    $ids = json_decode((string)($in['hooks'] ?? '[]'), true);
    if (!is_array($tokens) || !$tokens || !is_array($ids) || !$ids) throw new NsfwError('Bitte Bilder und mindestens einen Webhook auswählen.');
    if (count($tokens) > MWH_SELECT) throw new NsfwError('Höchstens ' . MWH_SELECT . ' Bilder auf einmal.');
    $imgs = [];
    foreach ($tokens as $t) {
        $pl = is_string($t) ? mwh_verify($t, $uid) : null;
        if ($pl === null) throw new NsfwError('Ein Bild ist veraltet oder ungültig – bitte die Liste neu laden.');
        $imgs[$pl['q'] . ':' . $pl['i']] = $pl;
    }
    $hooks = [];
    foreach (array_unique(array_map('intval', array_filter($ids, 'is_scalar'))) as $id) {
        $h = mwh_need($uid, $id, $open);
        if ((int)$h['aktiv'] !== 1) throw new NsfwError('„' . $h['name'] . '“ ist ausgeschaltet.');
        $hooks[] = $h;
    }
    if (!$hooks) throw new NsfwError('Unbekannter Webhook.');
    $restricted = array_filter($imgs, fn($p) => $p['s'] !== 1);
    if ($restricted && array_filter($hooks, fn($h) => $h['bereich'] !== 'nsfw')) throw new NsfwError('Nicht für SFW-Webhooks geeignete Bilder: ' . count($restricted));
    $text = mb_substr(trim(str_replace("\r", '', mb_scrub((string)($in['text'] ?? ''), 'UTF-8'))), 0, MWH_TEXT + 1);
    if (mb_strlen($text) > MWH_TEXT) throw new NsfwError('Der Text ist zu lang (höchstens ' . MWH_TEXT . ' Zeichen).');
    $lock = mwh_lock('u' . $uid, true);
    try {
        $n = count($imgs) * count($hooks);
        if (mwh_sent_today($uid) + $n > MWH_DAY) throw new NsfwError('Höchstens ' . MWH_DAY . ' Bilder am Tag.');
        $adult = (bool)$restricted || (bool)array_filter($hooks, fn($h) => $h['bereich'] === 'nsfw');
        $db = site_db();
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO mwh_jobs (user_id, nsfw, nachricht, quelle, spoiler, hinweis, status, created) VALUES (?, ?, ?, ?, ?, '', 'offen', ?)")
                ->execute([$uid, $adult ? 1 : 0, $text, !empty($in['quelle']) ? 1 : 0, !empty($in['spoiler']) ? 1 : 0, mwh_now()]);
            $job = (int)$db->lastInsertId();
            $ins = $db->prepare("INSERT INTO mwh_items (job_id, user_id, hook_id, nsfw, daten, status, fehler, created) VALUES (?, ?, ?, ?, ?, 'neu', '', ?)");
            foreach ($hooks as $h) foreach ($imgs as $pl)
                $ins->execute([$job, $uid, (int)$h['id'], $h['bereich'] === 'nsfw' || $pl['s'] !== 1 ? 1 : 0, (string)json_encode($pl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), mwh_now()]);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    } finally { if ($lock) fclose($lock); }
    return ['job' => $job, 'msg' => 'Eingereiht: ' . $n];
}

// ---------------------------------------------------------------- Abbrechen

/** wartende Einträge beenden */
function mwh_cancel_items(string $where, array $args, string $why): void {
    site_db()->prepare("UPDATE mwh_items SET status = 'abbruch', fehler = ?, done = ?, daten = '' WHERE status = 'neu' AND " . $where)->execute([$why, mwh_now(), ...$args]);
}
/** alles Wartende eines Kontos (Recht entzogen) */
function mwh_stop_user(int $uid, string $why = 'Recht entzogen.'): void {
    mwh_cancel_items('user_id = ?', [$uid], $why);
    mwh_close_jobs();
}
/** Not-Aus: alles Wartende aller Konten */
function mwh_stop_all(string $why = 'Not-Aus.'): void {
    mwh_cancel_items('1 = 1', [], $why);
    mwh_close_jobs();
}
function mwh_cancel(int $uid, int $job): array {
    $q = site_db()->prepare("UPDATE mwh_jobs SET status = 'abgebrochen', done = ?, nachricht = '' WHERE id = ? AND user_id = ? AND status = 'offen'");
    $q->execute([mwh_now(), $job, $uid]);
    mwh_cancel_items('job_id = ? AND user_id = ?', [$job, $uid], 'Abgebrochen.');
    return ['msg' => 'Abgebrochen.'];
}
function mwh_close_jobs(): void {
    site_db()->prepare("UPDATE mwh_jobs SET status = 'fertig', done = ?, nachricht = '' WHERE status = 'offen' AND NOT EXISTS (SELECT 1 FROM mwh_items i WHERE i.job_id = mwh_jobs.id AND i.status = 'neu')")->execute([mwh_now()]);
}

// ---------------------------------------------------------------- Bild holen und vorbereiten

/** Beitrag frisch bei der Quelle abfragen oder null. Alle Filter der Quelle gelten, auch die Blacklist (auch für die Besitzerin). */
function mwh_refetch(string $q, string $id): ?array {
    $r = nsfw_search($q, 'id:' . $id, 'all', 'new', 1, 5);
    foreach ($r['posts'] as $p) if ((string)$p['id'] === $id && $p['provider'] === $q) return $p;
    return null;
}

/** Minderjährigenschutz + Sperrliste – nie abschaltbar, auch nicht für die Besitzerin */
function mwh_clean_post(array $p): bool {
    $tags = array_map(fn($t) => nsfw_norm_tag((string)$t), (array)($p['tags'] ?? []));
    $post = ['tags' => $tags, 'title' => (string)($p['title'] ?? ''), 'rating' => (string)($p['rating'] ?? 'e')];
    return nsfw_allowed($post, 'all') && !array_intersect($tags, array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST))
        && !nsfw_minor_defr(implode(' | ', array_map('strval', (array)($p['artists'] ?? []))));
}

/** Bild vom Server der Quelle (nur feste Rechner, auch bei Weiterleitungen) */
function mwh_download(string $url, string $q, bool $sfw): string {
    if (!ma_url_ok($url, $sfw ? 'sfw' : 'nsfw', $q)) throw new MwhSkip('Diese Bild-Adresse ist nicht erlaubt.');
    [$referer] = nsfw_image_rules($url, MWH_SOURCE_MAX);
    $r = net_fetch($url, ['schemes' => ['https'], 'ports' => [443], 'redirects' => 2, 'connect' => 8, 'timeout' => 40, 'max' => MWH_SOURCE_MAX, 'agent' => nsfw_user_agent(),
        'host_ok' => fn(string $h): bool => ma_host_ok($h, $sfw ? 'sfw' : 'nsfw', $q),
        'headers' => array_values(array_filter(['Accept: image/*', $referer !== '' ? 'Referer: ' . $referer : '']))]);
    if ((string)$r['error'] === 'Antwort zu groß.') throw new MwhSkip('Das Original ist zu groß.');
    if ((int)$r['code'] === 404 || (int)$r['code'] === 410) throw new MwhSkip(MWH_GONE);
    if ((int)$r['code'] !== 200 || (string)$r['body'] === '') throw new MwhSkip('Das Bild ließ sich gerade nicht laden.', true);
    return (string)$r['body'];
}

/** animiertes WebP: nur die Metadaten-Abschnitte (EXIF, XMP) aus dem RIFF-Behälter nehmen (https://developers.google.com/speed/webp/docs/riff_container) */
function mwh_webp_strip(string $d): ?string {
    if (strlen($d) < 12 || substr($d, 0, 4) !== 'RIFF' || substr($d, 8, 4) !== 'WEBP') return null;
    $out = ''; $i = 12; $n = strlen($d);
    while ($i + 8 <= $n) {
        $type = substr($d, $i, 4);
        $len = unpack('V', substr($d, $i + 4, 4))[1];
        $full = $len + ($len & 1);
        if ($i + 8 + $len > $n) return null;
        $chunk = substr($d, $i, 8 + $full);
        if ($type === 'VP8X' && $len >= 1) $chunk[8] = chr(ord($chunk[8]) & ~0x0c);   // Merker EXIF/XMP aus
        if ($type !== 'EXIF' && $type !== 'XMP ') $out .= $chunk;
        $i += 8 + $full;
    }
    return 'RIFF' . pack('V', strlen($out) + 4) . 'WEBP' . $out;
}

/** echter Typ, ohne Metadaten (EXIF/Ort), höchstens 10 MB (Standbilder werden dafür verkleinert) → ['data', 'mime', 'ext'] */
function mwh_image(string $data): array {
    require_once __DIR__ . '/medien_box_bild.php';
    $mime = class_exists('finfo') ? (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($data) : '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'], true)) throw new MwhSkip('Keine Bilddatei – nur Bilder, GIF und WebP.');
    $in = tempnam(sys_get_temp_dir(), 'gnmw'); $out = $in . '.o';
    try {
        if ($in === false || file_put_contents($in, $data) !== strlen($data)) throw new MwhSkip('Auf dem Server ist gerade zu wenig Platz.', true);
        if ($mime === 'image/gif') {
            if (!mbx_dim_ok($in) || !mbx_gif_clean($in, $out)) throw new MwhSkip('Dieses GIF lässt sich nicht lesen.');
            $d = (string)file_get_contents($out);
            if (strlen($d) > MWH_FILE) throw new MwhSkip('Größer als 10 MB – GIFs werden nicht verkleinert.');
            return ['data' => $d, 'mime' => $mime, 'ext' => 'gif'];
        }
        if ($mime === 'image/webp' && str_contains(substr($data, 0, 4096), 'ANIM')) {
            $d = mwh_webp_strip($data);
            if ($d === null || !mbx_dim_ok($in)) throw new MwhSkip('Dieses WebP lässt sich nicht lesen.');
            if (strlen($d) > MWH_FILE) throw new MwhSkip('Größer als 10 MB – bewegte Bilder werden nicht verkleinert.');
            return ['data' => $d, 'mime' => $mime, 'ext' => 'webp'];
        }
        foreach ([[4096, 90], [2560, 85], [1600, 80]] as [$px, $quality]) {
            if (!mbx_render($in, $mime, $px, $out, $quality)) throw new MwhSkip('Dieses Bild lässt sich nicht verarbeiten (zu groß oder unlesbar).');
            $d = (string)file_get_contents($out);
            if (strlen($d) <= MWH_FILE) return ['data' => $d, 'mime' => 'image/webp', 'ext' => 'webp'];
        }
        throw new MwhSkip('Auch verkleinert noch größer als 10 MB.');
    } finally { if ($in !== false) { @unlink($in); @unlink($out); } }
}

/** ein Bild für EIN Ziel: frisch prüfen und holen → ['file' => [...], 'source' => Zeile]. $target18 = Ziel ist im 18+-Bereich. */
function mwh_prepare(array $pl, array $u, bool $target18): array {
    $uid = (int)$u['id'];
    $q = (string)($pl['q'] ?? '');
    $kind = MWH_SOURCES[$q] ?? null;
    if ($kind === null) throw new MwhSkip(MWH_GONE);
    $old = $GLOBALS['__nsfw_owner_free'] ?? null;
    $GLOBALS['__nsfw_owner_free'] = false;   // beim Verschicken gelten alle Filter
    try {
        if ($kind === 'box') {
            if (!$target18) throw new MwhSkip('Dieses Bild darf nicht an einen SFW-Webhook.');
            require_once __DIR__ . '/medien_box.php';
            require_once __DIR__ . '/medien_box_bild.php';
            $G = medien_gate($u);
            if (!empty($G['nsfw_ok']) && !empty($G['age'])) $G['mode'] = 'nsfw';
            $r = mbx_may($u, $G) && mbx_connected() ? mbx_item((string)$pl['i']) : null;
            if (!$r || $r['kind'] === 'video') throw new MwhSkip(MWH_GONE);
            if (nsfw_minor_defr((string)$r['path'])) throw new MwhSkip(MWH_GONE);
            $slot = mbx_slot(5);
            if ($slot === null) throw new MwhSkip('Der Speicher ist gerade beschäftigt.', true);
            try {
                $got = mbx_fetch([$r], 120);
                if (!isset($got[$r['id']])) throw new MwhSkip('Die Datei ließ sich gerade nicht holen.', true);
                $data = (string)file_get_contents($got[$r['id']]);
                @unlink($got[$r['id']]);
            } finally { fclose($slot); }
            $img = mwh_image($data);
            return ['file' => ['name' => 'bild-' . bin2hex(random_bytes(4)) . '.' . $img['ext'], 'mime' => $img['mime'], 'data' => $img['data']], 'source' => ''];
        }
        if ($kind === 'booru') {
            try { $p = mwh_refetch($q, (string)$pl['i']); }
            catch (NsfwError $e) { throw new MwhSkip('Die Quelle ist gerade nicht erreichbar.', true); }
            if ($p === null) throw new MwhSkip(MWH_GONE);
            $sfw = medien_sfw_ok($p);
        } else {
            $p = ['provider' => $q, 'id' => (string)$pl['i'], 'url' => (string)($pl['u'] ?? ''), 'tags' => (array)($pl['g'] ?? []), 'title' => (string)($pl['t'] ?? ''),
                'rating' => (string)($pl['r'] ?? 'e'), 'artists' => (array)($pl['a'] ?? []), 'page' => (string)($pl['p'] ?? '')];
            $sfw = ($pl['s'] ?? 0) === 1 && $p['rating'] === 's' && medien_sfw_url_ok($p['url']);
        }
        if (!mwh_clean_post($p)) throw new MwhSkip(MWH_GONE);
        if (!$target18 && !$sfw) throw new MwhSkip('Dieses Bild darf nicht an einen SFW-Webhook.');
        if (!in_array(ma_ext_of((string)$p['url'], strtolower((string)($p['ext'] ?? ''))), MWH_EXT, true)) throw new MwhSkip('Keine Bilddatei – nur Bilder, GIF und WebP.');
        $img = mwh_image(mwh_download((string)$p['url'], $q, !$target18));
        $page = (string)($p['page'] ?? '');
        $src = preg_match('#^https://[^\s<>"\'|]{1,300}$#D', $page) ? '<' . $page . '>' : '';
        $by = mwh_clean(str_replace(['@', '`', '*', '_', '~', '|', '<', '>', '[', ']'], ' ', implode(', ', array_slice(array_map('strval', (array)($p['artists'] ?? [])), 0, 3))), 100);
        if ($by !== '') $src = trim($src . ' · Urheber: ' . $by, ' ·');
        return ['file' => ['name' => preg_replace('/[^A-Za-z0-9_-]+/', '_', $q . '_' . $pl['i']) . '.' . $img['ext'], 'mime' => $img['mime'], 'data' => $img['data']], 'source' => $src];
    } finally { $GLOBALS['__nsfw_owner_free'] = $old; }
}

// ---------------------------------------------------------------- Bremse, Alterskennzeichnung

/** Wie lange muss dieses Ziel noch warten? (Sperre von Discord, eigene Grenzen) → Zeitpunkt, 0 = frei */
function mwh_wait_until(array $h): int {
    $now = mwh_now();
    $until = (int)$h['sperre'] > $now ? (int)$h['sperre'] : 0;
    $t = array_values(array_filter(array_map('intval', explode(',', (string)$h['takte'])), fn($x) => $x > $now - 60));
    foreach (MWH_RATE as [$sec, $max]) {
        $in = array_values(array_filter($t, fn($x) => $x > $now - $sec));
        if (count($in) >= $max) $until = max($until, $in[count($in) - $max] + $sec);
    }
    return $until;
}
function mwh_hit(array $h): void {
    $now = mwh_now();
    $t = array_values(array_filter(array_map('intval', explode(',', (string)$h['takte'])), fn($x) => $x > $now - 60));
    $t[] = $now;
    site_db()->prepare('UPDATE mwh_hooks SET takte = ? WHERE id = ?')->execute([implode(',', array_slice($t, -60)), (int)$h['id']]);
}

/**
 * Vor jedem 18+-Versand (und beim Speichern): Ziel noch da? Meldet der GhostBot den Kanal als nicht altersbeschränkt, wird abgelehnt.
 * Der Bot kennt nur Text- und Ankündigungskanäle seiner Server (siteapi „channels“). → ['ok'|'weg'|'nein'|'unklar']
 */
function mwh_age_check(array $z, array $h): string {
    $info = mwh_ziel()->info($z);
    if ($info['st'] === 'weg') return 'weg';
    $channel = $info['channel'] !== '' ? $info['channel'] : (string)$h['channel_id'];
    $guild = $info['guild'] !== '' ? $info['guild'] : (string)$h['guild_id'];
    if ($channel === '' || $guild === '') return 'unklar';
    require_once __DIR__ . '/botlink.php';
    try {
        if (!botlink_ready()) return 'unklar';
        foreach ((array)(botlink_call('channels', ['guild' => $guild])['channels'] ?? []) as $c)
            if (is_array($c) && (string)($c['id'] ?? '') === $channel) return !empty($c['nsfw']) ? 'ok' : 'nein';
    } catch (Throwable $e) { return 'unklar'; }
    return 'unklar';
}

// ---------------------------------------------------------------- Abarbeiten

/** Darf an dieses Ziel JETZT gesendet werden? Frisch gelesen. → Konto und Eintrag oder null (Wartendes wird dann beendet) */
function mwh_still(int $uid, int $hook, int $job): ?array {
    ma_refresh();
    if (nx_panic_on()) { mwh_stop_all(); return null; }
    $u = user_load($uid);
    if (!mwh_may($u)) { mwh_stop_user($uid); return null; }
    $q = site_db()->prepare('SELECT status FROM mwh_jobs WHERE id = ?');
    $q->execute([$job]);
    $st = (string)$q->fetchColumn(); $q->closeCursor();
    if ($st !== 'offen') { mwh_cancel_items('job_id = ?', [$job], 'Abgebrochen.'); return null; }
    $h = mwh_row($uid, $hook, true);
    if ($h === null || (int)$h['aktiv'] !== 1) { mwh_cancel_items('hook_id = ? AND user_id = ?', [$hook, $uid], 'Webhook ausgeschaltet.'); return null; }
    return ['u' => $u, 'h' => $h];
}

function mwh_note(int $job, string $text): void {
    site_db()->prepare('UPDATE mwh_jobs SET hinweis = ? WHERE id = ?')->execute([$text, $job]);
}
function mwh_history(array $u, array $h, int $count, bool $ok, string $note, bool $adult): void {
    site_db()->prepare('INSERT INTO mwh_log (user_id, hook_id, hook_name, nsfw, bilder, ok, hinweis, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$u['id'], (int)$h['id'], (string)$h['name'], $adult ? 1 : 0, $count, $ok ? 1 : 0, $note, mwh_now()]);
    mwh_protocol($u, $ok ? 'Bilder an Webhook gesendet' : 'Versand an Webhook fehlgeschlagen', $h['name'] . ' · Bilder: ' . $count . ' · ' . ($adult ? 'NSFW' : 'SFW'), $adult);
}
function mwh_disable(array $u, array $h, string $why): void {
    site_db()->prepare('UPDATE mwh_hooks SET aktiv = 0, fehler = ? WHERE id = ?')->execute([$why, (int)$h['id']]);
    mwh_cancel_items('hook_id = ? AND user_id = ?', [(int)$h['id'], (int)$u['id']], $why);
}

/** eine Nachricht (höchstens 10 Bilder) für [Auftrag, Ziel] bearbeiten */
function mwh_step(int $job, int $hookId, int $uid): void {
    $x = mwh_still($uid, $hookId, $job);
    if ($x === null) return;
    ['u' => $u, 'h' => $h] = $x;
    $db = site_db();
    $target18 = $h['bereich'] === 'nsfw';
    $where = "job_id = ? AND hook_id = ? AND status = 'neu'";
    if ($target18 && !mwh_gate18($u)) { mwh_cancel_items('hook_id = ? AND user_id = ?', [$hookId, $uid], 'Der Bereich dafür ist geschlossen.'); return; }
    $set = function (int $id, string $status, string $why = '') use ($db) {
        $db->prepare("UPDATE mwh_items SET status = ?, fehler = ?, done = ?, daten = '' WHERE id = ? AND status = 'neu'")->execute([$status, $why, mwh_now(), $id]);
    };
    $later = function (array $row, string $why, int $sec, int $max) use ($db, $set) {
        if ((int)$row['versuche'] + 1 >= $max) { $set((int)$row['id'], 'fehler', $why); return; }
        $db->prepare("UPDATE mwh_items SET versuche = versuche + 1, ab = ?, fehler = ? WHERE id = ? AND status = 'neu'")->execute([mwh_now() + $sec, $why, (int)$row['id']]);
    };
    $z = mwh_target($h);
    if ($z === null) { mwh_disable($u, $h, 'Adresse nicht mehr lesbar – bitte neu eintragen.'); return; }
    if ($target18) {
        $age = mwh_age_check($z, $h);
        if ($age === 'weg') { mwh_disable($u, $h, 'Discord kennt diesen Webhook nicht mehr – er ist jetzt ausgeschaltet.'); return; }
        if ($age === 'nein' || ($age === 'unklar' && (int)$h['alter_ok'] === 0)) {   // „nicht prüfbar“ nur mit gespeicherter Bestätigung
            $why = $age === 'nein' ? MWH_NOT_AGE : MWH_NEED_OK;
            $db->prepare('UPDATE mwh_hooks SET fehler = ? WHERE id = ?')->execute([$why, $hookId]);
            mwh_history($u, $h, 0, false, $why, true);
            mwh_cancel_items('hook_id = ? AND user_id = ?', [$hookId, $uid], $why);
            return;
        }
        if ($age === 'unklar') mwh_note($job, 'Altersbeschränkung des Kanals nicht prüfbar.');
    }
    $q = $db->prepare('SELECT * FROM mwh_items WHERE ' . $where . ' AND ab <= ? ORDER BY id LIMIT ' . MWH_PER_MSG);
    $q->execute([$job, $hookId, mwh_now()]);
    $files = []; $used = []; $sources = []; $sum = 0; $adult = $target18;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($files && ($row['fehler'] === MWH_SINGLE || $used[0]['fehler'] === MWH_SINGLE)) break;   // nach „zu groß“ einzeln
        $pl = json_decode((string)$row['daten'], true);
        try {
            if (!is_array($pl)) throw new MwhSkip(MWH_GONE);
            $p = mwh_prepare($pl, $u, $target18);
        } catch (MwhSkip $e) {
            if ($e->spaeter) $later($row, $e->getMessage(), 30, MWH_TRIES); else $set((int)$row['id'], 'fehler', $e->getMessage());
            continue;
        } catch (Throwable $e) {
            error_log('medien-webhook: ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
            $set((int)$row['id'], 'fehler', 'Vorbereiten fehlgeschlagen.');
            continue;
        }
        if ($files && $sum + strlen($p['file']['data']) > MWH_UPLOAD) break;   // Rest kommt in der nächsten Nachricht
        $sum += strlen($p['file']['data']);
        $files[] = $p['file']; $used[] = $row;
        if ($p['source'] !== '') $sources[] = $p['source'];
    }
    if (!$files) return;
    if (($x = mwh_still($uid, $hookId, $job)) === null) return;   // Holen dauert: noch einmal prüfen
    ['u' => $u, 'h' => $h] = $x;
    if ($target18 !== ($h['bereich'] === 'nsfw') || ($target18 && !mwh_gate18($u))) return;
    $q = $db->prepare('SELECT * FROM mwh_jobs WHERE id = ?');
    $q->execute([$job]);
    $j = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    $q = $db->prepare("SELECT COUNT(*) FROM mwh_items WHERE job_id = ? AND hook_id = ? AND status = 'gesendet'");
    $q->execute([$job, $hookId]);
    $content = (int)$q->fetchColumn() === 0 ? (string)$j['nachricht'] : '';
    if ((int)$j['quelle'] === 1) foreach ($sources as $s) {
        $line = ($content === '' ? '' : "\n") . 'Quelle: ' . $s;
        if (mb_strlen($content . $line) <= 2000) $content .= $line;
    }
    if ((int)$j['spoiler'] === 1) foreach ($files as &$f) $f['name'] = 'SPOILER_' . $f['name'];
    unset($f);
    $payload = [];
    if ($content !== '') $payload['content'] = $content;
    if ((string)$h['absender'] !== '') $payload['username'] = (string)$h['absender'];
    mwh_hit($h);
    $r = mwh_ziel()->send($z, $payload, $files);
    if ($r['warten'] > 0) {
        $db->prepare('UPDATE mwh_hooks SET sperre = ? WHERE id = ?')->execute([mwh_now() + $r['warten'], $hookId]);
        if ($r['global']) $db->prepare('UPDATE mwh_hooks SET sperre = ? WHERE user_id = ?')->execute([mwh_now() + $r['warten'], $uid]);
    }
    if ($r['st'] === 'ok') {
        foreach ($used as $row) $db->prepare("UPDATE mwh_items SET status = 'gesendet', fehler = '', done = ?, daten = '' WHERE id = ?")->execute([mwh_now(), (int)$row['id']]);
        $db->prepare("UPDATE mwh_hooks SET used = ?, fehler = '' WHERE id = ?")->execute([mwh_now(), $hookId]);
        mwh_history($u, $h, count($used), true, '', $adult);
    } elseif ($r['st'] === 'bremse') {
        foreach ($used as $row) $later($row, $r['text'], max(1, $r['warten']), MWH_BRAKES);
    } elseif ($r['st'] === 'weg') {
        mwh_history($u, $h, count($used), false, $r['text'], $adult);
        mwh_disable($u, $h, $r['text']);
    } elseif ($r['st'] === 'spaeter') {
        $db->prepare('UPDATE mwh_hooks SET fehler = ? WHERE id = ?')->execute([$r['text'], $hookId]);
        foreach ($used as $row) $later($row, $r['text'], 30 * ((int)$row['versuche'] + 1), MWH_TRIES);
    } elseif ($r['st'] === 'gross' && count($used) > 1) {
        foreach ($used as $row) $db->prepare("UPDATE mwh_items SET fehler = ? WHERE id = ? AND status = 'neu'")->execute([MWH_SINGLE, (int)$row['id']]);
    } else {
        $db->prepare('UPDATE mwh_hooks SET fehler = ? WHERE id = ?')->execute([$r['text'], $hookId]);
        foreach ($used as $row) $set((int)$row['id'], 'fehler', $r['text']);
        mwh_history($u, $h, count($used), false, $r['text'], $adult);
    }
}

/** Ein Lauf. $uid = null: alle Konten (Aufgabe). → Zahl bearbeiteter Nachrichten */
function mwh_run(?int $uid = null, int $budget = 20): int {
    $lock = mwh_lock('lauf', false);
    if (!$lock) return 0;
    $n = 0;
    try {
        @set_time_limit($budget + 300);
        mwh_cleanup();
        $db = site_db();
        $end = time() + $budget; $skip = [];
        do {
            ma_refresh();
            $q = $db->prepare("SELECT i.job_id, i.hook_id, i.user_id FROM mwh_items i WHERE i.status = 'neu' AND i.ab <= ?" . ($uid !== null ? ' AND i.user_id = ?' : '') . ' ORDER BY i.id');
            $q->execute($uid !== null ? [mwh_now(), $uid] : [mwh_now()]);
            $next = null;
            while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
                if (isset($skip[$r['job_id'] . ':' . $r['hook_id']])) continue;
                $h = mwh_row((int)$r['user_id'], (int)$r['hook_id'], true);
                if ($h !== null && mwh_wait_until($h) > 0) { $skip[$r['job_id'] . ':' . $r['hook_id']] = true; continue; }
                $next = $r;
                break;
            }
            $q->closeCursor();
            if ($next === null) break;
            mwh_step((int)$next['job_id'], (int)$next['hook_id'], (int)$next['user_id']);
            $n++;
        } while (time() < $end && $n < 200);
        mwh_close_jobs();
    } finally { fclose($lock); }
    return $n;
}

function mwh_cleanup(): void {
    $db = site_db();
    $old = mwh_now() - MWH_KEEP;
    $db->prepare('DELETE FROM mwh_items WHERE created < ?')->execute([$old]);
    $db->prepare('DELETE FROM mwh_jobs WHERE created < ?')->execute([$old]);
    $db->prepare('DELETE FROM mwh_log WHERE at < ?')->execute([$old]);
}

// ---------------------------------------------------------------- Stand, Verlauf, Test, Aktionen

/** eigene Aufträge: laufende und die letzten fertigen (18+ nur bei offenem Tor) */
function mwh_jobs(int $uid, bool $open): array {
    $q = site_db()->prepare('SELECT * FROM mwh_jobs WHERE user_id = ?' . ($open ? '' : ' AND nsfw = 0') . ' ORDER BY id DESC LIMIT 5');
    $q->execute([$uid]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $c = site_db()->prepare('SELECT status, COUNT(*) AS n FROM mwh_items WHERE job_id = ? GROUP BY status');
        $c->execute([$j['id']]);
        $by = array_column($c->fetchAll(PDO::FETCH_ASSOC), 'n', 'status') + ['neu' => 0, 'gesendet' => 0, 'fehler' => 0, 'abbruch' => 0];
        $e = site_db()->prepare("SELECT fehler FROM mwh_items WHERE job_id = ? AND fehler <> '' ORDER BY done DESC, id DESC LIMIT 1");
        $e->execute([$j['id']]);
        $err = (string)$e->fetchColumn(); $e->closeCursor();
        $out[] = ['id' => (int)$j['id'], 'status' => (string)$j['status'], 'gesamt' => array_sum(array_map('intval', $by)), 'gesendet' => (int)$by['gesendet'], 'fehler' => (int)$by['fehler'],
            'abbruch' => (int)$by['abbruch'], 'offen' => (int)$by['neu'], 'hinweis' => (string)$j['hinweis'], 'grund' => $err, 'at' => (int)$j['created']];
    }
    return $out;
}

function mwh_log_view(int $uid, bool $open): array {
    $q = site_db()->prepare('SELECT hook_name, nsfw, bilder, ok, hinweis, at FROM mwh_log WHERE user_id = ? AND at >= ?' . ($open ? '' : ' AND nsfw = 0') . ' ORDER BY id DESC LIMIT ' . MWH_HIST);
    $q->execute([$uid, mwh_now() - MWH_KEEP]);
    return array_map(fn($r) => ['name' => (string)$r['hook_name'], 'n' => (int)$r['nsfw'] === 1, 'bilder' => (int)$r['bilder'], 'ok' => (int)$r['ok'] === 1, 'hinweis' => (string)$r['hinweis'], 'at' => (int)$r['at']],
        $q->fetchAll(PDO::FETCH_ASSOC));
}

/** Testnachricht (nur Text) */
function mwh_test(array $u, int $id, bool $open): array {
    $h = mwh_need((int)$u['id'], $id, $open);
    if (nx_panic_on()) throw new NsfwError('Gerade ist der Versand gesperrt.');
    if (mwh_wait_until($h) > 0) throw new NsfwError('Kurz warten – zu viele Nachrichten an diesen Webhook.');
    $z = mwh_target($h) ?? throw new NsfwError('Adresse nicht mehr lesbar – bitte neu eintragen.');
    $adult = $h['bereich'] === 'nsfw';
    $note = '';
    if ($adult) {
        if (!mwh_gate18($u)) throw new NsfwError('Unbekannter Webhook.');
        $age = mwh_age_check($z, $h);
        if ($age === 'nein') throw new NsfwError(MWH_NOT_AGE);
        if ($age === 'unklar' && (int)$h['alter_ok'] === 0) throw new NsfwError(MWH_NEED_OK);
        if ($age === 'unklar') $note = ' Altersbeschränkung des Kanals nicht prüfbar.';
    }
    mwh_hit($h);
    $payload = ['content' => 'Testnachricht von GhostMedia.'] + ((string)$h['absender'] !== '' ? ['username' => (string)$h['absender']] : []);
    $r = mwh_ziel()->send($z, $payload, []);
    $db = site_db();
    if ($r['warten'] > 0) $db->prepare('UPDATE mwh_hooks SET sperre = ? WHERE id = ?')->execute([mwh_now() + $r['warten'], $id]);
    if ($r['st'] === 'weg') { mwh_disable($u, $h, $r['text']); return ['msg' => $r['text'], 'bad' => true, 'hooks' => mwh_list((int)$u['id'], $open)]; }
    $db->prepare('UPDATE mwh_hooks SET fehler = ?, used = ? WHERE id = ?')->execute([$r['st'] === 'ok' ? '' : $r['text'], $r['st'] === 'ok' ? mwh_now() : (int)$h['used'], $id]);
    mwh_protocol($u, 'Testnachricht an Webhook', (string)$h['name'], $adult);
    return ['msg' => $r['st'] === 'ok' ? 'Testnachricht gesendet.' . $note : $r['text'], 'bad' => $r['st'] !== 'ok', 'hooks' => mwh_list((int)$u['id'], $open)];
}

/** Aktionen wh_* – nur aufrufen, wenn mwh_may() gilt. $open = die Seite ist im NSFW-Modus (volles Tor). */
function mwh_api(array $u, string $act, array $in, bool $open): array {
    $uid = (int)$u['id'];
    $id = (int)($in['id'] ?? 0);
    switch ($act) {
        case 'wh_list': return ['hooks' => mwh_list($uid, $open)];
        case 'wh_save': return mwh_save($u, $in, $open);
        case 'wh_delete': return mwh_delete($u, $id, $open);
        case 'wh_move': return mwh_move($uid, $id, (int)($in['dir'] ?? 1), $open);
        case 'wh_test':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            return mwh_test($u, $id, $open);
        case 'wh_send':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $r = mwh_enqueue($u, $in, $open);
            mwh_run($uid, 15);
            return $r + ['jobs' => mwh_jobs($uid, $open)];
        case 'wh_status':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            mwh_run($uid, 10);
            return ['jobs' => mwh_jobs($uid, $open), 'hooks' => mwh_list($uid, $open)];
        case 'wh_cancel': return mwh_cancel($uid, (int)($in['job'] ?? 0)) + ['jobs' => mwh_jobs($uid, $open)];
        case 'wh_log': return ['verlauf' => mwh_log_view($uid, $open)];
    }
    throw new NsfwError('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- Export

/** liegen noch Einträge dieses Kontos vor? (Datenschutzseite) */
function mwh_has_data(int $uid): bool {
    foreach (['mwh_hooks', 'mwh_jobs', 'mwh_log'] as $t) {
        $q = site_db()->prepare('SELECT 1 FROM ' . $t . ' WHERE user_id = ? LIMIT 1');
        $q->execute([$uid]);
        $x = $q->fetchColumn(); $q->closeCursor();
        if ($x) return true;
    }
    return false;
}

/** Datenexport (Mein Bereich): nur der SFW-Teil, nie Adressen – der Rest steht im Export hinter dem Tor (a94_g18_sources) */
function mwh_export(int $uid): array {
    $q = site_db()->prepare("SELECT name, absender, aktiv, ende, created, used FROM mwh_hooks WHERE user_id = ? AND bereich = 'sfw' ORDER BY pos, id");
    $q->execute([$uid]);
    $h = $q->fetchAll(PDO::FETCH_ASSOC);
    $log = mwh_log_view($uid, false);
    return $h || $log ? ['webhooks' => $h, 'verlauf' => $log] : [];
}

// ---------------------------------------------------------------- Oberfläche (nur ausgeben, wenn mwh_may())

/** Übersetzungen (inc/data/medien_webhook.tsv) – nur im Datenblock freigeschalteter Konten; alles nach „//18+“ nur bei offenem Tor */
function mwh_i18n(bool $open): array {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    foreach (@file(APP_ROOT . '/inc/data/medien_webhook.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '//18+' && !$open) break;
        if ($line === '' || str_starts_with($line, '//')) continue;
        $c = array_map('trim', explode("\t", $line));
        if (count($c) === 4) { $out['en'][$c[0]] = $c[1]; $out['fr'][$c[0]] = $c[2]; $out['ja'][$c[0]] = $c[3]; }
    }
    return $out;
}

/** Kasten in der rechten Leiste */
function mwh_side_html(): string {
    return '<section class="mdl-box mwh-box" id="mwhBox" aria-labelledby="mwhT"><h2 id="mwhT">Webhooks</h2>'
        . '<div class="mwh-acts" id="mwhSelBar"></div>'
        . '<button type="button" class="btn btn-sm" id="mwhManage">Liste verwalten</button>'
        . '<p class="mwh-msg" id="mwhMsg" role="status" aria-live="polite"></p><ul class="mwh-jobs" id="mwhJobs"></ul></section>';
}

/** Karte in den Einstellungen. $open: 18+-Bereich wählbar (nur im NSFW-Modus) */
function mwh_card_html(string $class, bool $open): string {
    $area = $open ? '<label>Bereich<select name="bereich"><option value="sfw">SFW</option><option value="nsfw">NSFW</option></select></label>'
        . '<label class="mwh-check mwh-age" hidden><input type="checkbox" name="alter_ok" value="1"> Der Kanal ist altersbeschränkt und nur geprüfte Erwachsene haben Zugriff.</label>'
        : '<input type="hidden" name="bereich" value="sfw">';
    return '<section class="' . e($class) . ' mwh-card" id="mwhCard" aria-labelledby="mwhCardT"><h2 id="mwhCardT">Meine Webhooks</h2>'
        . '<p class="mwh-note">Discord ist ein US-Anbieter: Nach dem US CLOUD Act und FISA können US-Behörden auf Daten dieser Firma zugreifen. Bilder gehen nur dorthin, wenn du sie selbst sendest.</p>'
        . '<ul class="mwh-list" id="mwhList"></ul>'
        . '<form id="mwhForm" autocomplete="off"><h3 id="mwhFormT">Neuer Webhook</h3><input type="hidden" name="id" value="">'
        . '<label>Name<input type="text" name="name" maxlength="60" required></label>'
        . '<label>Webhook-Adresse<input type="password" name="url" maxlength="300" autocomplete="off" spellcheck="false"></label>'
        . '<label>Absendername (freiwillig)<input type="text" name="absender" maxlength="80"></label>' . $area
        . '<label class="mwh-check"><input type="checkbox" name="aktiv" value="1" checked> Eingeschaltet</label>'
        . '<div class="mwh-acts"><button type="submit" class="btn btn-sm btn-gold">Speichern</button><button type="button" class="btn btn-sm" id="mwhReset" hidden>Neuen Eintrag anlegen</button></div></form>'
        . '<p class="mwh-msg" id="mwhCardMsg" role="status" aria-live="polite"></p>'
        . '<details><summary>So geht es</summary><ol><li>In Discord: Kanal bearbeiten, „Integrationen“, „Webhooks“, neuen Webhook anlegen und die Adresse kopieren.</li>'
        . '<li>Hier einfügen. Die Adresse wird verschlüsselt gespeichert und nie wieder angezeigt.</li>'
        . '<li>An einem Bild „An Webhook senden“ wählen – oder mehrere Bilder auswählen. Höchstens 10 MB je Bild und 300 Bilder am Tag.</li></ol></details>'
        . '<details id="mwhLogBox"><summary>Verlauf (letzte 50, 30 Tage)</summary><ul class="mwh-jobs" id="mwhLog"></ul></details></section>';
}

function mwh_assets_html(array $u, bool $open): string {
    $uid = (int)$u['id'];
    $data = ['hooks' => mwh_list($uid, $open), 'jobs' => mwh_jobs($uid, $open), 'open' => $open, 'textMax' => MWH_TEXT, 'selMax' => MWH_SELECT, 'i18n' => mwh_i18n($open)] + ($open ? ['tag' => 'NSFW'] : []);
    return '<link rel="stylesheet" href="assets/css/medien-webhook.css"><script type="application/json" id="mwhData">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script><script src="assets/js/medien-webhook.js"></script>';
}
