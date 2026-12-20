<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Rückbau der Webseiten-Föderation 9.2 (Etappe R6b): GhostSocials ist der einzige föderierende Server (Plan GhostSocials §10, Entscheidung der Besitzerin 2026-12-20).
 * Eigene Umsetzung nach W3C ActivityPub (Activity `Move`) und der Mastodon-Umzugsregel „Ziel nennt den alten Actor in alsoKnownAs“ (Mastodon-Dokumentation
 * „Moving or migrating accounts“; nur gelesen, kein Code übernommen).
 *
 * Ablauf je Actor (Zentrale → Fediverse-Karte „Föderation zu GhostSocials umziehen“ oder `php tools/apmove.php run`), jeder Schritt wiederholbar:
 *   1. keine Follower (angenommen)            → stillgelegt (retired): Delete(Actor) wie beim Ausschalten, danach 410.
 *   2. Konto bei GhostSocials verknüpft?      → signierter Aufruf `account.alias` (inc/modules/sozapi.php): GhostSocials trägt die Webseiten-Adresse als
 *      alsoKnownAs ein und nennt den Ziel-Actor. Nicht verknüpft → Stand „unlinked“, die Person bekommt EINE Nachricht ins interne Postfach, der Actor bleibt
 *      unverändert bestehen, bis sie sich bei GhostSocials mit ihrer GhostID anmeldet (nächster Lauf holt es nach, höchstens einmal je Tag).
 *   3. signierter `Move` (actor = object = alter Actor, target = GhostSocials-Actor) an alle Follower-Inboxen, GESTAFFELT (je 40 Ziele alle 30 s; die
 *      Aufgabe „activitypub“ stellt höchstens 200 je Lauf zu), vorhandene Create/Update-Aufträge verworfen.
 *   4. Alt-Antwort (legacy): ap_local() liefert null (keine neuen Beiträge, kein Outbox, keine Follower), WebFinger + Actor mit `movedTo`, Inbox nur Undo/Delete,
 *      12 Monate (legacy_until) – danach 410 und der Schlüssel wird gelöscht (apm_expire, von der Aufgabe „activitypub“ aufgerufen).
 * Nie 18+, nie VRChat-IDs: der Move trägt nur die beiden Actor-Adressen; die Alt-Antwort enthält weder Profilfelder noch Beiträge.
 */
require_once __DIR__ . '/activitypub.php';

const APM_STAGGER_PER = 40;       // Ziele je Staffel
const APM_STAGGER_SEC = 30;       // Sekunden zwischen den Staffeln
const APM_BATCH = 5;              // Actors je Lauf (Zentrale / Befehl)
const APM_RETRY_UNLINKED = 86400; // „nicht verknüpft“ höchstens einmal je Tag erneut fragen
const APM_LEGACY_MONTHS = 12;
const APM_MOVE_CONTEXT = ['movedTo' => ['@id' => 'as:movedTo', '@type' => '@id'], 'alsoKnownAs' => ['@id' => 'as:alsoKnownAs', '@type' => '@id']];

// ---------------------------------------------------------------- Stand
function apm_row(int $uid): ?array {
    $st = site_db()->prepare('SELECT * FROM ap_move WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}
/** umgezogen oder stillgelegt? (heißer Pfad von ap_local; Fehler → true = nichts ausliefern, fail closed – sonst käme nach dem Umzug das alte Profil zurück) */
function apm_blocks(int $uid): bool {
    try {
        ap_schema();   // legt ap_move an (Schema 2); einmal je Anfrage
        $st = site_db()->prepare("SELECT 1 FROM ap_move WHERE user_id = ? AND state IN ('moved', 'retired')");
        $st->execute([$uid]);
        $has = $st->fetchColumn();
        $st->closeCursor();
        return $has !== false;
    } catch (Throwable $e) { error_log('apm_blocks: ' . $e->getMessage()); return true; }
}
function apm_put(int $uid, string $slug, array $f, ?int $now = null): void {
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO ap_move (user_id, slug, created) VALUES (?, ?, ?)')->execute([$uid, $slug, $now ?? time()]);
    $cols = ['slug', 'state', 'target', 'followers', 'aliased_at', 'moved_at', 'legacy_until', 'notified', 'last_try', 'note'];
    $set = []; $val = [];
    foreach ($f + ['slug' => $slug] as $k => $v) { if (!in_array($k, $cols, true)) continue; $set[] = $k . ' = ?'; $val[] = is_int($v) ? $v : (string)$v; }
    $val[] = $uid;
    $db->prepare('UPDATE ap_move SET ' . implode(', ', $set) . ' WHERE user_id = ?')->execute($val);
}
/** Für die Person (Mein Bereich): nur Stand und Ziel, nie Interna */
function apm_public(int $uid): ?array {
    try {
        $r = apm_row($uid);
        return $r ? ['state' => (string)$r['state'], 'target' => (string)$r['target'], 'legacy_until' => (int)$r['legacy_until']] : null;
    } catch (Throwable $e) { return null; }
}
/** Alt-Antwort für eine Adresse: null | ['uid','slug','state','target','live'] – live = umgezogen UND innerhalb der 12 Monate */
function apm_legacy(string $slug, ?int $now = null): ?array {
    $slug = strtolower($slug);
    if (!preg_match(ME_SLUG_RE, $slug)) return null;
    try {
        $st = site_db()->prepare("SELECT * FROM ap_move WHERE slug = ? AND state IN ('moved', 'retired')");
        $st->execute([$slug]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
    } catch (Throwable $e) { return null; }
    if (!$r) return null;
    return ['uid' => (int)$r['user_id'], 'slug' => $slug, 'state' => (string)$r['state'], 'target' => (string)$r['target'],
            'live' => $r['state'] === 'moved' && (int)$r['legacy_until'] >= ($now ?? time()) && apm_target_ok((string)$r['target'])];
}
/** Ziel-Actor von GhostSocials (Mastodon-Form /users/<Name> oder /ap/users/<Nummer>): https, kein Fremdformat, nie die eigene Webseite; ist die GhostSocials-Adresse bekannt (OIDC-App), muss der Host passen */
function apm_target_ok(string $t): bool {
    if (!ap_url_ok($t) || !preg_match('#^https://([a-z0-9.\-]+)(:\d+)?/(?:ap/)?users/[A-Za-z0-9_]{1,30}$#', $t, $m)) return false;
    if (strtolower($m[1] . ($m[2] ?? '')) === ap_host()) return false;
    try {
        require_once __DIR__ . '/../core/sitenav.php';
        $soc = sitenav_service_urls()['social'] ?? '';
        if ($soc !== '' && strtolower($m[1]) !== strtolower((string)parse_url($soc, PHP_URL_HOST))) return false;
    } catch (Throwable $e) { /* Adresse unbekannt: Format genügt */ }
    return true;
}

// ---------------------------------------------------------------- Alt-Antwort (Actor, WebFinger)
function apm_legacy_doc(array $lg): array {
    $id = ap_actor_url($lg['slug']);
    $k = ap_key_row($lg['uid']);
    return ['@context' => array_merge(AP_CONTEXT, [APM_MOVE_CONTEXT]), 'id' => $id, 'type' => 'Person', 'preferredUsername' => $lg['slug'],
        'url' => $lg['target'], 'inbox' => $id . '/inbox', 'endpoints' => ['sharedInbox' => ap_base() . '/ap/inbox'],
        'manuallyApprovesFollowers' => true, 'discoverable' => false, 'indexable' => false,
        'movedTo' => $lg['target'], 'alsoKnownAs' => [$lg['target']],
        'publicKey' => ['id' => $id . '#main-key', 'owner' => $id, 'publicKeyPem' => (string)($k['pub_pem'] ?? '')]];
}
function apm_legacy_webfinger(array $lg): array {
    return ['subject' => 'acct:' . $lg['slug'] . '@' . ap_host(), 'aliases' => [ap_actor_url($lg['slug'])],
            'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => ap_actor_url($lg['slug'])]]];
}
/** Alt-Antworten nach 12 Monaten beenden: Schlüssel löschen (der Eintrag bleibt für das 410) → Anzahl */
function apm_expire(?int $now = null): int {
    try {
        $db = site_db(); $now = $now ?? time(); $n = 0;
        $st = $db->prepare("SELECT user_id FROM ap_move WHERE state = 'moved' AND legacy_until < ?");
        $st->execute([$now]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) {
            $has = $db->prepare('SELECT COUNT(*) FROM ap_keys WHERE user_id = ?'); $has->execute([(int)$u]);
            if ((int)$has->fetchColumn() > 0) { $db->prepare('DELETE FROM ap_keys WHERE user_id = ?')->execute([(int)$u]); $n++; }
        }
        return $n;
    } catch (Throwable $e) { return 0; }
}

// ---------------------------------------------------------------- Umzug
/** Wer kommt in Frage: Actor mit Schlüssel, der ausgeliefert wird (live) oder Follower hat, noch nicht umgezogen/stillgelegt */
function apm_candidates(): array {
    ap_schema();
    $db = site_db(); $out = [];
    $rows = $db->query("SELECT k.user_id, k.slug, k.live, (SELECT COUNT(*) FROM ap_followers f WHERE f.user_id = k.user_id AND f.state = 'accepted') AS fol
        FROM ap_keys k LEFT JOIN ap_move m ON m.user_id = k.user_id WHERE k.gone = 0 AND (m.state IS NULL OR m.state NOT IN ('moved', 'retired')) ORDER BY k.user_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        if ((int)$r['live'] !== 1 && (int)$r['fol'] === 0) continue;
        $m = apm_row((int)$r['user_id']);
        $out[] = ['uid' => (int)$r['user_id'], 'slug' => (string)$r['slug'], 'live' => (int)$r['live'] === 1, 'followers' => (int)$r['fol'], 'state' => $m ? (string)$m['state'] : '', 'last_try' => $m ? (int)$m['last_try'] : 0];
    }
    return $out;
}
/** signierter Aufruf `account.alias` → geprüfte Antwort (wirft SozapiClientError bei Ausfall/Ablehnung) */
function apm_alias_call(int $uid, string $slug, string $op = 'set'): array {
    require_once __DIR__ . '/sozapi.php';
    return sozapi_call('account.alias', ['sub' => (string)$uid, 'alias' => ap_actor_url($slug), 'op' => $op === 'remove' ? 'remove' : 'set']);
}
/** Nachricht ins interne Postfach (wie idcheck.php / gsantrag.php); Tests: $GLOBALS['__apm_notify'] */
function apm_notify(int $uid, string $subject, string $text): bool {
    if ($uid <= 0) return false;
    if (isset($GLOBALS['__apm_notify']) && is_callable($GLOBALS['__apm_notify'])) return (bool)($GLOBALS['__apm_notify'])($uid, $subject, $text);
    try {
        require_once __DIR__ . '/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostNode Fediverse') . ' <noreply@' . inbox_domain() . ">\r\n"
            . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc($subject) . "\r\nMessage-ID: <apm-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
            . 'Date: ' . date('r') . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        return inbox_deliver($raw, inbox_address($uid), time()) === INBOX_EX_OK;
    } catch (Throwable $e) { return false; }
}
/**
 * Einen Actor umziehen (wiederholbar). → [Stand, Meldung]. Stand: moved | retired | unlinked | wait | skip. Wirft RuntimeException/SozapiClientError bei Ausfall
 * (der Stand bleibt dann wie er war: ohne Antwort von GhostSocials wird nichts gesendet).
 */
function apm_run_one(int $uid, bool $force = false, ?int $now = null): array {
    ap_schema();
    $now = $now ?? time();
    if (!ap_enabled()) throw new RuntimeException('ActivityPub ist ausgeschaltet.');
    $row = apm_row($uid);
    if ($row && in_array($row['state'], ['moved', 'retired'], true)) return [(string)$row['state'], 'schon erledigt'];
    $k = ap_key_row($uid);
    if (!$k || (int)$k['gone'] === 1 || (string)$k['slug'] === '') return ['skip', 'kein Actor'];
    $slug = (string)$k['slug'];
    $db = site_db();
    $inb = ap_follower_inboxes($uid);
    if (!$inb) {   // niemand zieht um → still schließen (Delete an offene Anfragen, danach 410)
        if ((int)$k['live'] !== 1) return ['skip', 'nicht ausgeliefert, keine Follower'];
        ap_actor_off($uid);
        apm_put($uid, $slug, ['state' => 'retired', 'moved_at' => $now, 'followers' => 0, 'note' => 'ohne Follower stillgelegt'], $now);
        apm_audit('Fediverse-Actor stillgelegt', '@' . $slug . ' (uid ' . $uid . '): keine Follower');
        return ['retired', 'ohne Follower stillgelegt'];
    }
    if (!$row || $row['state'] !== 'aliased') {
        if ($row && $row['state'] === 'unlinked' && !$force && (int)$row['last_try'] > $now - APM_RETRY_UNLINKED) return ['wait', 'wartet auf die Verknüpfung mit GhostSocials'];
        $r = apm_alias_call($uid, $slug, 'set');
        if (empty($r['linked'])) {
            $first = !$row || (int)$row['notified'] === 0;
            apm_put($uid, $slug, ['state' => 'unlinked', 'followers' => count($inb), 'last_try' => $now, 'note' => 'kein GhostSocials-Konto verknüpft'] + ($first ? ['notified' => 1] : []), $now);
            if ($first) apm_notify($uid, 'Dein Fediverse-Profil zieht zu GhostSocials um',
                "Hallo,\n\ndein Fediverse-Profil @{$slug}@" . ap_host() . " wird von der Webseite zu GhostSocials umgezogen – dort ist jetzt der einzige Ort für Fediverse-Beiträge.\n\n"
                . "Damit deine Follower mitziehen können, melde dich einmal bei GhostSocials mit deiner GhostID an (Menü „GhostSocials“). Danach läuft der Umzug von selbst; bis dahin bleibt dein Profil hier unverändert bestehen.\n\nGhostNode");
            apm_audit('Fediverse-Umzug wartet', '@' . $slug . ' (uid ' . $uid . '): kein GhostSocials-Konto verknüpft');
            return ['unlinked', 'kein GhostSocials-Konto verknüpft – Person benachrichtigt'];
        }
        $target = (string)($r['actor'] ?? '');
        if (!apm_target_ok($target)) throw new RuntimeException('Antwort von GhostSocials unbrauchbar (Ziel-Actor).');
        apm_put($uid, $slug, ['state' => 'aliased', 'target' => $target, 'followers' => count($inb), 'aliased_at' => $now, 'last_try' => $now, 'note' => ''], $now);
        $row = apm_row($uid);
    }
    $target = (string)$row['target'];
    if (!apm_target_ok($target)) throw new RuntimeException('Gespeichertes Ziel ungültig.');
    $actor = ap_actor_url($slug);
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM ap_queue WHERE user_id = ? AND kind NOT IN ('move', 'delete_actor')")->execute([$uid]);   // keine Beiträge/Updates mehr nach dem Umzug
        $inb = ap_follower_inboxes($uid);   // in der Transaktion neu lesen (nach dem ersten Schreiben): wer gerade noch angenommen wurde, bekommt den Move auch, bevor die Zeilen gehen
        $have = $db->prepare("SELECT COUNT(*) FROM ap_queue WHERE user_id = ? AND kind = 'move'"); $have->execute([$uid]);
        $n = (int)$have->fetchColumn() > 0 ? count($inb) : ap_enqueue($uid, 'move', ['id' => ap_new_id(), 'type' => 'Move', 'actor' => $actor, 'object' => $actor, 'target' => $target, 'to' => [$actor . '/followers']], $inb, APM_STAGGER_SEC, APM_STAGGER_PER);
        $db->prepare('UPDATE ap_keys SET live = 0 WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM ap_followers WHERE user_id = ?')->execute([$uid]);   // Datensparsamkeit: die Follower gehören jetzt GhostSocials
        $db->prepare('DELETE FROM ap_sent WHERE user_id = ?')->execute([$uid]);
        apm_put($uid, $slug, ['state' => 'moved', 'moved_at' => $now, 'legacy_until' => (int)strtotime('+' . APM_LEGACY_MONTHS . ' months', $now), 'followers' => $n, 'note' => ''], $now);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    apm_notify($uid, 'Dein Fediverse-Profil ist zu GhostSocials umgezogen',
        "Hallo,\n\ndein Fediverse-Profil @{$slug}@" . ap_host() . " ist zu GhostSocials umgezogen. Deine {$n} Follower-Server bekommen die Umzugsmeldung, die meisten Follower ziehen automatisch mit. "
        . 'Neue Beiträge schreibst du ab jetzt bei GhostSocials. Die alte Adresse zeigt noch ' . APM_LEGACY_MONTHS . " Monate lang nur den Hinweis auf den Umzug.\n\nGhostNode");
    apm_audit('Fediverse-Actor umgezogen', '@' . $slug . ' (uid ' . $uid . ') → ' . $target . ', ' . $n . ' Ziele');
    return ['moved', 'Move an ' . $n . ' Ziele eingereiht'];
}
function apm_audit(string $action, string $detail): void { try { audit($action, $detail); } catch (Throwable $e) { /* Protokoll stoppt nie */ } }
/** Mehrere Actors (höchstens $max, nur die, bei denen etwas passiert) → Text */
function apm_run(int $max = APM_BATCH, ?int $only = null, bool $force = false): string {
    $c = $only !== null ? array_values(array_filter(apm_candidates(), fn($x) => $x['uid'] === $only)) : apm_candidates();
    if (!$c) return 'Nichts umzuziehen.';
    $done = 0; $res = ['moved' => 0, 'retired' => 0, 'unlinked' => 0, 'wait' => 0, 'skip' => 0, 'error' => 0]; $err = '';
    foreach ($c as $x) {
        if ($done >= max(1, $max)) break;
        try {
            [$st] = apm_run_one($x['uid'], $force || $only !== null);
            $res[$st] = ($res[$st] ?? 0) + 1;
            if (!in_array($st, ['wait', 'skip'], true)) $done++;
        } catch (Throwable $e) {
            $res['error']++; $err = mb_substr(preg_replace('/[^\x20-\x7e\x{00c0}-\x{00ff}]/u', '?', $e->getMessage()) ?? '', 0, 120);
            site_db()->prepare('UPDATE ap_move SET note = ? WHERE user_id = ?')->execute([$err, $x['uid']]);
            if ($e instanceof SozapiClientError && $e->transport) break;   // GhostSocials antwortet nicht: nicht für jeden Actor erneut warten
            $done++;
        }
    }
    return $res['moved'] . ' umgezogen, ' . $res['retired'] . ' stillgelegt, ' . $res['unlinked'] . ' nicht verknüpft, ' . $res['wait'] . ' wartend, ' . $res['error'] . ' Fehler' . ($err !== '' ? ' (' . $err . ')' : '');
}
/** Für die Zentrale */
function apm_overview(): array {
    ap_schema();
    $db = site_db();
    $rows = $db->query("SELECT m.user_id, m.slug, m.state, m.target, m.followers, m.moved_at, m.legacy_until, m.note, u.username FROM ap_move m LEFT JOIN users u ON u.id = m.user_id ORDER BY m.slug")->fetchAll(PDO::FETCH_ASSOC);
    $q = $db->query("SELECT COUNT(*) FROM ap_queue WHERE kind = 'move'")->fetchColumn();
    return ['candidates' => apm_candidates(), 'rows' => $rows, 'move_queue' => (int)$q, 'frozen' => apm_microblog_frozen()];
}
/** Mikroblog der Webseite (comm_posts, Hauptfeed): eingefroren = keine neuen Beiträge/Antworten/Bearbeitungen, alte bleiben lesbar */
function apm_microblog_frozen(): bool { return setting('comm_microblog_frozen', '0') === '1'; }
