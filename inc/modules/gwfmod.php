<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Interne Ansicht – Melden, Entscheidungen der 18+-Moderation und der neutrale Hinweis „Dringende Meldung wartet“. Eigene Umsetzung.
 * Ansicht → gwf_report(). Zentrale (inc/admin/meld18_tab.php) → gwf_mod_data(), gwf_decide(), gwf_reporter_block(), gwf_mod_media().
 *
 * Grundsätze: Es wird nichts kopiert (nur Quelle, Nummer, Konto-Nummern, Grund, Notiz). Melden verrät nichts: mit offenem Tor kommt für
 * jeden Beitrag dieselbe Antwort (gespeichert wird nur, was die Person gerade sehen darf). Entscheiden nur mit wirksamem 18+-Moderator
 * (adult_mod_ok) und 2FA-Anmeldung. Protokoll nur über log_record_nsfw, ohne gemeldete oder meldende Person und ohne Inhalt.
 */
require_once __DIR__ . '/gwfeed.php';

const GWF_REPORT_REASONS = ['minor' => 'möglicherweise minderjährig', 'consent' => 'ohne Einverständnis/heimlich', 'violence' => 'Gewalt', 'animal' => 'mit Tieren', 'other' => 'Sonstiges'];
const GWF_REPORT_INSTANT = ['minor', 'consent'];   // blendet sofort für alle aus
const GWF_REPORT_INSTANT_DAY = 5;                  // höchstens so viele sofort wirkende Meldungen je Person in 24 h
const GWF_REPORT_NOTE_MAX = 300;
const GWF_REPORT_THANKS = 'Danke – deine Meldung ist eingegangen.';
const GWF_NOTE_HELD = '18+-Meldung wird geprüft';  // comm_posts.mod_note: von hier ausgeblendet („wieder zeigen“ hebt nur diese auf)
const GWF_NOTE_FINAL = '18+-Meldung: ausgeblendet';
const GWF_URGENT_GAP = 600;                        // höchstens ein Hinweis je Person in 10 Minuten
const GWF_URGENT_SUBJECT = 'Dringende Meldung wartet';
const GWF_NORMAL_SUBJECT = 'Meldung wartet';       // nicht dringend: höchstens einmal am Tag
const GWF_NORMAL_GAP = 86400;
const GWF_NORMAL_SOON_GAP = 3600;                  // „Belästigung oder Drohung“: innerhalb einer Stunde
const GWF_EVIDENCE_SECONDS = 7776000;              // gelöschter Beitrag mit offener Meldung (andere Gründe als minor): höchstens 90 Tage
const GWF_MINOR_DAYS = 7;                          // „minderjährig“: unentschieden wird das Original nach so vielen Tagen gelöscht (Nachweis ohne Bild bleibt)
const GWF_ANON_INSTANT_DAY = 50;                   // Meldungen ohne zuordenbare Person (GhostStrip): so viele blenden je 24 h sofort aus
const GWF_MINOR_STEPS = 'Nichts herunterladen, nicht weiterschicken, nicht abfotografieren und keine Bildschirmfotos machen. Verständige die Polizei bzw. das BKA und trage das Aktenzeichen ein. Mit „Behörde verständigt“ wird die automatische Löschung angehalten, bis du sie wieder freigibst.';
const GWF_PEER_NORMAL = 0;                          // Meldung an GhostSocials: nur in die Meldeliste / dringend / dringend und dort verborgen
const GWF_PEER_URGENT = 1;
const GWF_PEER_HIDE = 2;
const GWF_BLOCKED_OPEN_MAX = 20;                    // offene „minderjährig“-Meldungen je gesperrter Person, mehr wird nicht gespeichert
const GWF_OWN_TEXT = 'Eigene Beiträge und eigene Meldungen entscheidet jemand anderes.';
const GWF_DESTROY_TEXT = 'Die Behörde ist noch nicht verständigt. Danach gibt es nur noch die Prüfsumme.';
const GWF_DESTROY_CONFIRM = 'vernichten';
const GWF_REMIND_SECONDS = 90 * 86400;
const GWF_OVERDUE_SECONDS = 30 * 86400;   // unbestätigter Fall so lange offen: „überfällig“ (nur Hinweis, nie Löschung)
const GWF_REMIND_SUBJECT = 'GhostNode: Erinnerung aus der Zentrale';
const GWF_DECISIONS = ['show' => 'wieder', 'hide' => 'ausgeblendet', 'revoke' => 'entzogen', 'delete' => 'geloescht'];

// ---------------------------------------------------------------- Melden

/**
 * Meldung der angemeldeten Person → immer GWF_REPORT_THANKS, solange das Tor der Ansicht offen und der Grund gültig ist (gibt es nicht,
 * verborgen, blockiert, Quelle zu, schon gemeldet: gleiche Antwort). Kein Zugang bzw. unbekannter Grund → GwfError (unabhängig vom Beitrag).
 */
function gwf_report(?array $u, string $src, string $ref, string $reason, string $note = ''): string {
    $uid = gwf_self($u);
    gwf_deps(); gwf_schema();
    if (gwf_reason($u) !== '') throw new GwfError('Kein Zugang.', 403);
    if (!isset(GWF_REPORT_REASONS[$reason])) throw new GwfError('Bitte einen Grund wählen.', 400);
    $item = gwf_find($u, $src, $ref);
    if ($item) gwf_report_store($uid, $item, $reason, mb_substr(trim(mb_scrub($note)), 0, GWF_REPORT_NOTE_MAX), roles_is_owner($u));
    return GWF_REPORT_THANKS;
}

function gwf_reporter_blocked(int $uid): bool {
    $st = site_db()->prepare('SELECT COUNT(*) FROM gwf_report_block WHERE user_id IN (' . implode(',', gwf_person_uids($uid)) . ')'); $st->execute();
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}

/** Stand von Text und Bildern eines Beitrags ('' = nicht bestimmbar) – nur zum Vergleich „seit der Freigabe unverändert?“ */
function gwf_fingerprint(string $src, string $ref, ?array $item = null): string {
    if ($src === 'comm') {
        require_once __DIR__ . '/nexuscomm.php';
        $p = nc_post_row((int)$ref);
        return $p ? hash('sha256', (string)$p['text'] . "\0" . (string)$p['media']) : '';
    }
    return (string)($item['fp'] ?? gwf_social_fp($item));
}
/**
 * GhostSocials nach „Wieder zeigen“: den Vergleichswert einmal holen, sobald die Freigabe dort angekommen ist. Gemerkt wird er nur, wenn der Beitrag
 * noch so ist wie bei der Meldung, über die entschieden wurde; gelingt der Abruf nicht, bleibt er leer (dann wirkt eine neue Meldung wie gewohnt).
 */
function gwf_released_social(string $ref, int $viewer): void {
    try {
        $db = site_db();
        $db->prepare("INSERT OR IGNORE INTO gwf_released (src, ref) VALUES ('social', ?)")->execute([$ref]);
        $db->prepare("UPDATE gwf_released SET fp = '', at = ?, viewer = 0, until_at = 0 WHERE src = 'social' AND ref = ?")->execute([gwf_now(), $ref]);
        $st = $db->prepare("SELECT COUNT(*) FROM gwf_jobs WHERE src = 'social' AND ref = ? AND act = 'release'"); $st->execute([$ref]);
        $waits = (int)$st->fetchColumn() > 0; $st->closeCursor();
        if ($waits) return;
        $st = $db->prepare("SELECT base FROM gwf_released WHERE src = 'social' AND ref = ?"); $st->execute([$ref]);
        $base = (string)$st->fetchColumn(); $st->closeCursor();
        $st = $db->prepare("SELECT MAX(author_uid) FROM gwf_reports WHERE src = 'social' AND ref = ?"); $st->execute([$ref]);
        $author = (int)$st->fetchColumn(); $st->closeCursor();
        if ($base === '' || $author <= 0 || gwf_social_fp(gwf_social_post($viewer, $author, $ref)) !== $base) return;
        $db->prepare("UPDATE gwf_released SET fp = ? WHERE src = 'social' AND ref = ?")->execute([$base, $ref]);
    } catch (Throwable $e) { error_log('gwfeed: Vergleichswert – ' . get_class($e)); }
}
/** hat die Zentrale genau diesen Stand freigegeben? */
function gwf_released_unchanged(array $item): bool {
    $st = site_db()->prepare('SELECT fp FROM gwf_released WHERE src = ? AND ref = ?'); $st->execute([$item['src'], $item['ref']]);
    $fp = (string)$st->fetchColumn(); $st->closeCursor();
    return $fp !== '' && $fp === gwf_fingerprint((string)$item['src'], (string)$item['ref'], $item);
}

/**
 * $item kommt aus gwf_find(), ist also für die meldende Person sichtbar. Je Person und Beitrag eine offene Meldung; ein dringenderer Grund
 * ersetzt den bisherigen. Kein sofortiges Ausblenden: Bremse erreicht, Melden gesperrt, oder dieselbe Person wurde zu diesem Beitrag schon
 * einmal entschieden (dann normale Reihenfolge – die Moderation hat ihn gesehen). Weitere GhostIDs derselben Person zählen mit.
 * $free: Besitzerin/RootAdmin – ohne Bremse und Sperre.
 */
function gwf_report_store(int $uid, array $item, string $reason, string $note, bool $free = false, bool $slow = false): void {
    $db = site_db(); $src = $item['src']; $ref = $item['ref']; $now = gwf_now();
    $instant = in_array($reason, GWF_REPORT_INSTANT, true);
    $slow = $slow || gwf_released_unchanged($item);   // von der Zentrale freigegeben und unverändert: nur Fall und Hinweis
    $state = $src === 'social' ? (string)($item['fp'] ?? gwf_social_fp($item)) : '';
    // anderer bzw. nicht bestimmbarer Stand als bei der letzten neuen Meldung: kein Vergleichswert
    if ($src === 'social') $db->prepare("UPDATE gwf_released SET base = '' WHERE src = 'social' AND ref = ? AND base <> ?")->execute([$ref, $state]);
    // ohne zuordenbare Person (uid 0) sind es verschiedene Menschen: nicht als „dieselbe“ bremsen oder sperren – nur je Beitrag und insgesamt
    $me = $uid > 0 ? implode(',', gwf_person_uids($uid)) : '0';
    $blocked = !$free && $uid > 0 && gwf_reporter_blocked($uid);
    // Gesperrte Person, „minderjährig“: nur vermerken – kein Ausblenden, keine Frist, kein dringender Hinweis, nichts am Beitrag
    $bb = $blocked && $reason === 'minor' ? 1 : 0;
    $st = $db->prepare("SELECT id, reason, status, instant, by_blocked FROM gwf_reports WHERE src = ? AND ref = ? AND reporter_uid IN ($me) ORDER BY id DESC"); $st->execute([$src, $ref]);
    $open = null; $decided = false;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { if ($r['status'] === 'open') $open ??= $r; else $decided = true; }
    if ($uid <= 0) $decided = false;
    if (!$open && $bb) {
        $c = $db->query("SELECT COUNT(*) FROM gwf_reports WHERE reporter_uid IN ($me) AND by_blocked = 1 AND status = 'open'");
        $n = (int)$c->fetchColumn(); $c->closeCursor();
        if ($n >= GWF_BLOCKED_OPEN_MAX) {   // nicht still verwerfen: die Moderation sieht, dass es mehr gab
            $last = $db->query("SELECT MAX(id) FROM gwf_reports WHERE reporter_uid IN ($me) AND by_blocked = 1 AND status = 'open'");
            $mid = (int)$last->fetchColumn(); $last->closeCursor();
            $db->prepare('UPDATE gwf_reports SET more = 1 WHERE id = ?')->execute([$mid]);
            return;
        }
    }
    // ein schwerer Grund wird nie durch einen leichteren derselben Person ersetzt
    $rank = fn(string $r) => ['minor' => 2, 'consent' => 1][$r] ?? 0;
    if ($open && $rank($reason) < $rank((string)$open['reason'])) {
        if ($uid <= 0 && $instant) gwf_urgent();
        return;
    }
    if ($open && $reason === 'minor' && $open['reason'] === 'consent') {
        $db->prepare('UPDATE gwf_reports SET reason = ?, by_blocked = ? WHERE id = ?')->execute([$reason, $bb, (int)$open['id']]);
        $was = (int)$open['instant'] === 1 && !$blocked;
        if (!$blocked) gwf_minor_register($src, $ref, (int)$item['uid'], $item['files'] ?? []);   // jetzt gilt die Regel für „minderjährig“
        if ($src === 'social') gwf_job_add('social', $ref, 'report', $blocked ? GWF_PEER_NORMAL : ($was ? GWF_PEER_HIDE : GWF_PEER_URGENT));
        if ($src === 'strip') gwf_trigger_strip();
    }
    if ($open && !((int)$open['by_blocked'] && !$blocked) && (!$instant || in_array($open['reason'], GWF_REPORT_INSTANT, true))) {
        if ($uid <= 0 && $instant) {   // ohne Zuordnung ist es vermutlich eine andere Person: wieder dringend
            if ($reason === 'minor') $db->prepare('UPDATE gwf_reports SET created = ? WHERE id = ?')->execute([$now, (int)$open['id']]);
            gwf_urgent();
        }
        return;
    }
    $want = $instant && !$blocked && !$decided && !$slow ? 1 : 0;   // $slow: eigene Bremse des Aufrufers erreicht
    if ($open) {
        $id = (int)$open['id'];
        $db->prepare('UPDATE gwf_reports SET reason = ?, note = ?, instant = ?, created = ?, by_blocked = ? WHERE id = ?')->execute([$reason, $note, $want, $now, $bb, $id]);
    } else {
        $db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created, status, instant, by_blocked) VALUES (?, ?, ?, ?, ?, ?, ?, 'open', ?, ?)")
            ->execute([$src, $ref, (int)$item['uid'], $uid, $reason, $note, $now, $want, $bb]);
        $id = (int)$db->lastInsertId();
        if ($src === 'social') {   // Stand nur bei einer wirklich neuen Meldung merken
            $db->prepare("INSERT OR IGNORE INTO gwf_released (src, ref) VALUES ('social', ?)")->execute([$ref]);
            $db->prepare("UPDATE gwf_released SET base = ?, at = ? WHERE src = 'social' AND ref = ?")->execute([$state, $now, $ref]);
        }
    }
    $counted = false;
    if ($want) {   // erst eintragen, dann ALLE zählen (auch die eigene Zeile): gleichzeitige Anfragen oder umgestufte ältere Meldungen kommen nie über die Grenze
        $c = $db->prepare("SELECT COUNT(*) FROM gwf_reports WHERE reporter_uid IN ($me) AND instant = 1 AND created > ?");
        $c->execute([$now - 86400]);
        $n = (int)$c->fetchColumn(); $c->closeCursor();
        if (!$free && $n > ($uid > 0 ? GWF_REPORT_INSTANT_DAY : GWF_ANON_INSTANT_DAY)) $db->prepare('UPDATE gwf_reports SET instant = 0 WHERE id = ?')->execute([$id]);
        else {
            $counted = true;
            gwf_hide($src, $ref, $reason, (int)$item['uid'], $uid);
            if ($src === 'comm') gwf_comm_status((int)$ref, GWF_NOTE_HELD);
        }
    }
    // „minderjährig“: Nachweis ohne Bild, nie eine Kopie; die Frist zur Löschung läuft nur bei einer Meldung, die auch sofort ausblendet
    if ($reason === 'minor' && !$bb) gwf_minor_register($src, $ref, (int)$item['uid'], $item['files'] ?? []);
    // GhostSocials: dort in die Meldeliste – sonst könnte die Person den Beitrag endgültig löschen. Dort verborgen wird nur bei „minderjährig“;
    // „ohne Einverständnis“ wirkt (Entscheidung der Besitzerin) nur in dieser Ansicht.
    if ($src === 'social') gwf_job_add('social', $ref, 'report', $blocked ? GWF_PEER_NORMAL : ($reason === 'minor' && $counted ? GWF_PEER_HIDE : ($instant ? GWF_PEER_URGENT : GWF_PEER_NORMAL)));
    if ($src === 'strip') gwf_trigger_strip();
    gwf_log('eingegangen', $id, null);
    if ($instant && !$blocked) gwf_urgent();
}

// ---------------------------------------------------------------- „minderjährig“: Nachweis ohne Bild, Fristen, Behörde

/** dem Root-Export sagen, dass er sofort laufen soll (68-darkroom.sh prüft die Datei jede Minute) */
function gwf_trigger_strip(): void { @touch(DATA_DIR . '/strip-jetzt'); }

/** [Prüfsumme, Typ, Größe] je Datei des Beitrags, soweit die Webseite sie lesen kann – nichts wird kopiert → ['posted' => Zeit, 'files' => [...]] */
function gwf_proof(string $src, string $ref): array {
    $out = ['posted' => 0, 'files' => []];
    try {
        if ($src === 'comm') {
            require_once __DIR__ . '/nexuscomm.php';
            $p = nc_post_row((int)$ref);
            if (!$p) return $out;
            $out['posted'] = (int)$p['created'];
            foreach ((array)json_decode((string)$p['media'] ?: '[]', true) as $id) {
                if (!is_string($id) || !preg_match('/^[0-9a-f]{24}$/D', $id)) continue;
                $f = nc_dir() . '/' . $id . '.bin'; $m = nc_media_row($id);
                if ($m && is_file($f)) $out['files'][] = ['sha256' => hash_file('sha256', $f), 'type' => (string)$m['mime'], 'size' => filesize($f)];
            }
        } elseif ($src === 'strip') {
            require_once __DIR__ . '/strip.php';
            foreach ([[strip_index()['posts'], '/m/'], [strip_held_posts(), '/h/m/']] as [$posts, $dir]) foreach ($posts as $p) {
                if ($p['id'] !== $ref || $out['files']) continue;
                $out['posted'] = (int)$p['at'];
                foreach ($p['media'] as $m) { $f = strip_dir() . $dir . $m['f']; if (is_file($f) && !is_link($f)) $out['files'][] = ['sha256' => hash_file('sha256', $f), 'type' => (string)$m['mime'], 'size' => filesize($f)]; }
            }
        }
    } catch (Throwable $e) { error_log('gwfeed: Nachweis – ' . get_class($e)); }
    return $out;
}
/** nur wohlgeformte Angaben übernehmen (von GhostSocials bzw. dem Root-Export) */
function gwf_clean_files($files): array {
    $out = [];
    foreach (array_slice(is_array($files) ? $files : [], 0, 20) as $f)
        if (is_array($f) && is_string($f['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $f['sha256']) && is_string($f['type'] ?? null) && preg_match('~^[a-z0-9.+/-]{1,60}$~D', $f['type']) && is_int($f['size'] ?? null) && $f['size'] >= 0)
            $out[] = ['sha256' => $f['sha256'], 'type' => $f['type'], 'size' => $f['size']];
    return $out;
}
function gwf_evidence_row(string $src, string $ref): ?array {
    gwf_schema();
    $st = site_db()->prepare('SELECT * FROM gwf_evidence WHERE src = ? AND ref = ?'); $st->execute([$src, $ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}
/** [ref => Zeile] aller Nachweise dieser Quelle: davon wird nie eine Kopie gehalten oder gezeigt */
function gwf_minor_set(string $src): array {
    gwf_schema();
    $st = site_db()->prepare('SELECT * FROM gwf_evidence WHERE src = ?'); $st->execute([$src]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['ref']] = $r;
    return $out;
}
function gwf_minor_register(string $src, string $ref, int $authorUid, array $files = []): void {
    if (!in_array($src, ['comm', 'strip', 'social'], true)) return;   // nur diese Quellen haben eine Frist; alles andere zeigte sonst eine, die nichts ausführt
    gwf_schema();
    $db = site_db(); $now = gwf_now();
    $p = gwf_proof($src, $ref);
    $files = gwf_clean_files($files) ?: $p['files'];
    // nie von selbst: die Frist beginnt in allen Quellen erst mit „Verdacht bestätigen“ (gwf_confirm)
    $db->prepare('INSERT OR IGNORE INTO gwf_evidence (src, ref, author_uid, posted, reported, reason, files, due) VALUES (?, ?, ?, ?, ?, \'minor\', ?, ?)')
        ->execute([$src, $ref, $authorUid, $p['posted'], $now, json_encode($files), 0]);
    if ($files) $db->prepare("UPDATE gwf_evidence SET files = ? WHERE src = ? AND ref = ? AND files = '[]'")->execute([json_encode($files), $src, $ref]);
    if ($p['posted']) $db->prepare('UPDATE gwf_evidence SET posted = ? WHERE src = ? AND ref = ? AND posted = 0')->execute([$p['posted'], $src, $ref]);
}
/** unbestätigter Fall, der schon länger als GWF_OVERDUE_SECONDS offen ist? */
function gwf_overdue(string $src, string $ref): bool {
    if (!in_array($src, ['comm', 'strip', 'social'], true)) return false;
    $st = site_db()->prepare("SELECT MIN(created) FROM gwf_reports WHERE src = ? AND ref = ? AND status = 'open' AND reason = 'minor' AND by_blocked = 0"); $st->execute([$src, $ref]);
    $first = (int)$st->fetchColumn(); $st->closeCursor();
    if ($first <= 0) return false;
    $ev = gwf_evidence_row($src, $ref);
    if (!gwf_confirmable($ev)) return false;
    if ($ev && (int)$ev['reported'] > 0) $first = min($first, (int)$ev['reported']);
    return $first <= gwf_now() - GWF_OVERDUE_SECONDS;
}
/** gibt es für $me einen überfälligen Fall? */
function gwf_overdue_open(?array $me = null): bool {
    foreach (site_db()->query("SELECT DISTINCT src, ref FROM gwf_reports WHERE status = 'open' AND reason = 'minor' AND by_blocked = 0")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (gwf_overdue((string)$r['src'], (string)$r['ref']) && (!$me || !gwf_mod_own($me, (string)$r['src'], (string)$r['ref']))) return true;
    return false;
}
/** wartet ein „minderjährig“-Fall, über den noch niemand entschieden hat? (dann täglich ein Hinweis; auch eigene Dateien – dort ohne Frist) */
function gwf_minor_open(?array $me = null): bool {
    foreach (site_db()->query("SELECT src, ref FROM gwf_reports WHERE status = 'open' AND reason = 'minor' AND by_blocked = 0 AND src IN ('comm', 'strip', 'social', 'box')")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (!$me || !gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) return true;
    return false;
}
/** fällige Originale löschen (nie bei „Behörde verständigt“) → Zahl; GhostStrip löscht der Root-Export (gwf_strip_lists), GhostSocials ein Auftrag */
function gwf_minor_expire(int $now): int {
    gwf_schema();
    $st = site_db()->prepare("SELECT * FROM gwf_evidence WHERE gone_at = 0 AND authority_at = 0 AND due > 0 AND due <= ?"); $st->execute([$now]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        try {
            if ($r['src'] === 'comm') { gwf_comm_destroy((int)$r['ref']); gwf_evidence_gone('comm', (string)$r['ref']); $n++; }
            elseif ($r['src'] === 'social') gwf_job_add('social', (string)$r['ref'], 'drop');
            elseif ($r['src'] === 'strip') gwf_trigger_strip();
        } catch (Throwable $e) { error_log('gwfeed: Frist – ' . get_class($e)); }
    }
    return $n;
}
function gwf_evidence_gone(string $src, string $ref): void {
    site_db()->prepare('UPDATE gwf_evidence SET gone_at = ? WHERE src = ? AND ref = ? AND gone_at = 0')->execute([gwf_now(), $src, $ref]);
}
/** Community: Original endgültig entfernen (Bilder und Text), Meldungen und Nachweis bleiben */
function gwf_comm_destroy(int $id): void {
    require_once __DIR__ . '/nexuscomm.php';
    $p = nc_post_row($id);
    if ($p) gwf_comm_reject_media((string)$p['media'], true);
    nc_db()->prepare("UPDATE comm_posts SET status = 'deleted', text = '', media = '[]' WHERE id = ?")->execute([$id]);
    @unlink(gwf_seal_file($id));
    if (is_file(gwf_seal_file($id))) throw new RuntimeException('versiegelte Ablage nicht löschbar');
}
/** öffentlicher Schlüssel zum Versiegeln (der private liegt nur für root lesbar, ghostnode-root.sh) → 32 Byte oder '' */
function gwf_seal_key(): string {
    $f = (string)(getenv('GN_BEWEIS_PUB') ?: '/etc/ghostnode/beweis.pub');
    $k = @is_readable($f) ? base64_decode(trim((string)@file_get_contents($f)), true) : false;
    return function_exists('sodium_crypto_box_seal') && is_string($k) && strlen($k) === 32 ? $k : '';
}
function gwf_seal_file(int $id): string { require_once __DIR__ . '/nexuscomm.php'; return nc_dir() . '/beweis-' . $id . '.sealed'; }
/** Community-Original so ablegen, dass nur root es wieder lesen kann (tools/beweis-oeffnen.php), und die lesbaren Fassungen entfernen → true */
function gwf_comm_seal(int $id): bool {
    require_once __DIR__ . '/nexuscomm.php';
    $key = gwf_seal_key(); $p = nc_post_row($id);
    if ($key === '' || !$p) return false;
    if (is_file(gwf_seal_file($id))) return true;
    $files = [];
    foreach ((array)json_decode((string)$p['media'] ?: '[]', true) as $m) {
        $f = is_string($m) && preg_match('/^[0-9a-f]{24}$/D', $m) ? nc_dir() . '/' . $m . '.bin' : '';
        if ($f !== '' && is_file($f)) $files[] = ['name' => $m, 'mime' => (string)(nc_media_row($m)['mime'] ?? ''), 'data' => base64_encode((string)file_get_contents($f))];
    }
    $blob = sodium_crypto_box_seal((string)json_encode(['post' => $id, 'author' => (string)$p['author'], 'created' => (int)$p['created'], 'text' => (string)$p['text'], 'files' => $files]), $key);
    if (file_put_contents(gwf_seal_file($id), $blob) !== strlen($blob)) { @unlink(gwf_seal_file($id)); return false; }
    @chmod(gwf_seal_file($id), 0600);
    gwf_comm_reject_media((string)$p['media'], true);
    nc_db()->prepare("UPDATE comm_posts SET status = CASE WHEN status = 'deleted' THEN status ELSE 'hidden' END, text = '', media = '[]' WHERE id = ?")->execute([$id]);
    return true;
}
/**
 * Stand der Ablage → 'ja' (versiegelt), 'alt' (GhostStrip: seit über einem Tag nicht bestätigt), 'fehlt' (war da, ist es nicht mehr), 'nein'.
 * Community: die Datei selbst; GhostStrip: was der Server bestätigt hat.
 */
function gwf_sealed(string $src, string $ref, int $at, bool $lost): string {
    if ($src === 'comm') return is_file(gwf_seal_file((int)$ref)) ? 'ja' : ($at > 0 ? 'fehlt' : 'nein');
    if ($src !== 'strip' || $at <= 0) return 'nein';
    return $lost ? 'fehlt' : ($at > gwf_now() - 86400 ? 'ja' : 'alt');
}
/** „Behörde verständigt“ setzen (hält die Löschung an, Original nur noch für root) bzw. freigeben (dann wird es gelöscht) */
function gwf_authority(?array $me, int $reportId, bool $on, string $case = '', ?int $seenAt = null): string {
    gwf_mod_need($me);
    $r = gwf_report_row($reportId);
    $src = (string)($r['src'] ?? ''); $ref = (string)($r['ref'] ?? '');
    $ev = $r ? gwf_evidence_row($src, $ref) : null;
    if ($r && gwf_mod_own($me, $src, $ref)) { gwf_log('eigener Fall verweigert', $reportId, $me); $ev = null; }   // für sie wie nicht vorhanden
    if (!$ev) throw new GwfError('Meldung nicht gefunden.', 404);
    $case = mb_substr(trim((string)preg_replace(['/[^\p{L}\p{N} .\/_:-]+/u', '/ {2,}/'], ' ', $case)), 0, 80);
    if ($on) {
        if ((int)$ev['gone_at']) throw new GwfError('Das Original ist nicht mehr da – der Nachweis ohne Bild bleibt.', 409);
        if ((int)$ev['authority_at']) throw new GwfError('Die Behörde ist hier schon vermerkt – Zeitpunkt und Person bleiben.', 409);
        $lost = 0;   // fehlen Dateien des Nachweises schon, muss die Moderation das wissen (vor dem Versiegeln prüfen)
        if ($src === 'comm') {
            $have = array_column(gwf_proof('comm', $ref)['files'], 'sha256');
            foreach ((array)json_decode((string)$ev['files'], true) as $f) if (!in_array((string)($f['sha256'] ?? ''), $have, true)) $lost++;
            if ($lost) gwf_log('„Behörde verständigt“: Dateien fehlen bereits (' . $lost . ')', $reportId, $me);
        }
        $fehlt = $lost ? ' Achtung: ' . $lost . ' Datei(en) des Nachweises sind nicht mehr da – dafür gibt es nur noch die Prüfsumme.' : '';
        site_db()->prepare('UPDATE gwf_evidence SET authority_at = ?, authority_by = ?, case_no = ?, sealed_at = 0, sealed_lost = 0, released_at = 0 WHERE src = ? AND ref = ? AND authority_at = 0')->execute([gwf_now(), (int)$me['id'], $case, $src, $ref]);
        // wie „Verdacht bestätigen“: ein noch sichtbarer Beitrag (gebremste Meldung) ist danach nirgends mehr zu sehen
        $st = site_db()->prepare('SELECT MAX(author_uid) FROM gwf_reports WHERE src = ? AND ref = ?'); $st->execute([$src, $ref]);
        $author = (int)$st->fetchColumn(); $st->closeCursor();
        site_db()->prepare('DELETE FROM gwf_released WHERE src = ? AND ref = ?')->execute([$src, $ref]);
        gwf_hide($src, $ref, 'minor', $author, (int)$me['id']);
        if ($src === 'comm') gwf_comm_status((int)$ref, GWF_NOTE_HELD);
        if ($src === 'social') gwf_job_add('social', $ref, 'report', GWF_PEER_HIDE);
        if ($src === 'box') { require_once __DIR__ . '/medien_box.php'; mbx_decided($ref, 'hide', (int)$me['id']); }
        if ($src === 'comm' && gwf_comm_seal((int)$ref)) site_db()->prepare('UPDATE gwf_evidence SET sealed_at = ? WHERE src = ? AND ref = ? AND sealed_at = 0')->execute([gwf_now(), $src, $ref]);
        if ($src === 'strip') gwf_trigger_strip();
        if ($src === 'social') gwf_peer_authority($ref, true);
        gwf_log('Behörde verständigt', $reportId, $me);
        if ($src === 'comm') return ((int)gwf_evidence_row($src, $ref)['sealed_at'] ? 'Vermerkt: Die Löschung ist angehalten, das Original ist versiegelt.'
            : 'Vermerkt: Die Löschung ist angehalten. Versiegeln ging noch nicht (Schlüssel fehlt: ghostnode update) – danach „Jetzt versiegeln“.') . $fehlt;
        return $src === 'strip' ? 'Vermerkt: Die Löschung ist angehalten. Versiegelt wird beim nächsten Export-Lauf.' : 'Vermerkt: Die Löschung ist angehalten.';
    }
    if (!(int)$ev['authority_at']) throw new GwfError('Hier ist keine Behörde vermerkt.', 409);
    // die Freigabe gilt dem Vermerk, der in der Karte stand – nicht einem, der inzwischen neu gesetzt wurde
    if ($seenAt !== null && $seenAt !== (int)$ev['authority_at']) throw new GwfError('Seit dem Öffnen hat sich etwas geändert – bitte erst ansehen.', 409);
    site_db()->prepare('UPDATE gwf_evidence SET authority_at = 0, authority_by = 0, released_at = ?, due = ?, missing = 0 WHERE src = ? AND ref = ?')->execute([gwf_now(), gwf_now(), $src, $ref]);
    if ($src === 'social') gwf_peer_authority($ref, false);
    gwf_minor_expire(gwf_now());
    gwf_log('Löschung wieder freigegeben', $reportId, $me);
    return (int)(gwf_evidence_row($src, $ref)['gone_at'] ?? 0) ? 'Freigegeben – das Original ist gelöscht.' : 'Freigegeben – das Original wird gelöscht. „Gelöscht“ steht erst da, wenn der Server es bestätigt hat.';
}

/** Fälle „Behörde verständigt“, deren Original noch aufbewahrt wird: alle 90 Tage eine neutrale Erinnerung an die 18+-Moderation → Zahl der Nachrichten */
function gwf_authority_remind(int $now): int {
    $sent = 0;
    try {
        require_once __DIR__ . '/inbox.php';
        require_once __DIR__ . '/../core/accounts.php';
        gwf_schema();
        $old = $now - GWF_REMIND_SECONDS;
        $st = site_db()->prepare('SELECT src, ref FROM gwf_evidence WHERE authority_at > 0 AND gone_at = 0 AND authority_at <= ? AND reminded_at <= ?'); $st->execute([$old, $old]);
        $cases = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$cases) return 0;
        $done = [];
        foreach (gwf_urgent_recipients() as $uid) {
            $me = user_load($uid);
            $mine = $me ? array_filter($cases, fn(array $c) => !gwf_mod_own($me, (string)$c['src'], (string)$c['ref'])) : [];
            if (!$mine || !gwf_hint_mail($uid, GWF_REMIND_SUBJECT, 'In der Zentrale ist ein vermerkter Vorgang noch offen. Bitte melde dich dort an und prüfe den Stand.')) continue;
            $sent++;
            foreach ($mine as $c) $done[$c['src'] . ':' . $c['ref']] = $c;
        }
        $up = site_db()->prepare('UPDATE gwf_evidence SET reminded_at = ? WHERE src = ? AND ref = ?');
        foreach ($done as $c) $up->execute([$now, $c['src'], $c['ref']]);
    } catch (Throwable $e) { error_log('gwfeed: Erinnerung – ' . get_class($e)); }
    return $sent;
}
/**
 * „Verdacht bestätigen“: eine „minderjährig“-Meldung ohne Wirkung (gesperrte Person, über der Tagesgrenze) gilt jetzt – Nachweis, ausblenden,
 * Frist; danach lässt sich „Behörde verständigt“ setzen.
 */
function gwf_confirm(?array $me, int $reportId): string {
    gwf_mod_need($me);
    $r = gwf_report_row($reportId);
    if ($r && gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) { gwf_log('eigener Fall verweigert', $reportId, $me); $r = null; }
    $src = (string)($r['src'] ?? ''); $ref = (string)($r['ref'] ?? '');
    if (!$r || $r['status'] !== 'open' || $r['reason'] !== 'minor' || !in_array($src, ['comm', 'strip', 'social'], true)) throw new GwfError('Meldung nicht gefunden.', 404);
    $ev = gwf_evidence_row($src, $ref);
    if (!gwf_confirmable($ev)) throw new GwfError('Hier läuft die Regel schon.', 409);
    $st = site_db()->prepare('SELECT MAX(author_uid) FROM gwf_reports WHERE src = ? AND ref = ?'); $st->execute([$src, $ref]);
    $author = (int)$st->fetchColumn(); $st->closeCursor();
    site_db()->prepare("UPDATE gwf_reports SET by_blocked = 0, urgent = 1 WHERE src = ? AND ref = ? AND status = 'open' AND reason = 'minor'")->execute([$src, $ref]);
    gwf_minor_register($src, $ref, $author);
    site_db()->prepare('UPDATE gwf_evidence SET due = ?, peer_released = 0 WHERE src = ? AND ref = ? AND due = 0')->execute([gwf_now() + GWF_MINOR_DAYS * 86400, $src, $ref]);   // hier beginnt die Frist
    site_db()->prepare('DELETE FROM gwf_released WHERE src = ? AND ref = ?')->execute([$src, $ref]);
    gwf_hide($src, $ref, 'minor', $author, (int)$me['id']);
    if ($src === 'comm') {
        gwf_comm_status((int)$ref, GWF_NOTE_HELD);
        if ((nc_post_row((int)$ref)['status'] ?? '') === 'deleted') gwf_evidence_self_deleted((int)$ref);
    }
    if ($src === 'social') gwf_job_add('social', $ref, 'report', GWF_PEER_HIDE);
    if ($src === 'strip') gwf_trigger_strip();
    gwf_log('Verdacht bestätigt', $reportId, $me);
    return 'Bestätigt: ausgeblendet, die Frist läuft. „Behörde verständigt“ hält die Löschung an.';
}
/** noch ohne Wirkung? (kein Nachweis bzw. einer ohne laufende Frist, ohne Behörde, Original noch da) */
function gwf_confirmable(?array $ev): bool {
    return !$ev || (!(int)$ev['due'] && !(int)$ev['authority_at'] && !(int)$ev['gone_at']);
}
function gwf_evidence_self_deleted(int $id): void {
    site_db()->prepare("UPDATE gwf_evidence SET self_deleted = 1 WHERE src = 'comm' AND ref = ?")->execute([(string)$id]);
}
/** Nummern der Meldungen, die $me selbst betreffen (für Ansichten außerhalb der Karte, z. B. das Protokoll) */
function gwf_own_report_ids(array $me): array {
    if (setting('gwf_schema', '0') === '0' || roles_is_owner($me)) return [];
    gwf_schema();
    $out = []; $mine = [];
    foreach (site_db()->query('SELECT id, src, ref FROM gwf_reports ORDER BY id DESC LIMIT 2000')->fetchAll(PDO::FETCH_ASSOC) as $r)
        if ($mine[$r['src'] . ':' . $r['ref']] ??= gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) $out[] = (int)$r['id'];
    return $out;
}

/** „Jetzt versiegeln“ (Community, wenn es beim Vermerken nicht ging) – ändert nichts an „Behörde verständigt“, eigener Protokolleintrag */
function gwf_seal_now(?array $me, int $reportId): string {
    gwf_mod_need($me);
    $r = gwf_report_row($reportId);
    $ev = $r ? gwf_evidence_row((string)$r['src'], (string)$r['ref']) : null;
    if ($r && gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) { gwf_log('eigener Fall verweigert', $reportId, $me); $ev = null; }
    if (!$ev || $r['src'] !== 'comm' || !(int)$ev['authority_at'] || (int)$ev['gone_at']) throw new GwfError('Hier gibt es nichts zu versiegeln.', 409);
    if (!gwf_comm_seal((int)$r['ref'])) throw new GwfError('Versiegeln ging nicht (Schlüssel fehlt: ghostnode update).', 409);
    site_db()->prepare("UPDATE gwf_evidence SET sealed_at = ?, sealed_lost = 0 WHERE src = 'comm' AND ref = ?")->execute([gwf_now(), (string)$r['ref']]);
    gwf_log('Original versiegelt', $reportId, $me);
    return 'Das Original ist versiegelt.';
}

// ---------------------------------------------------------------- Aufträge an GhostSocials (melden / löschen)

function gwf_job_add(string $src, string $ref, string $act, int $level = 0, bool $run = true): void {
    gwf_schema();
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO gwf_jobs (src, ref, act, hide, created) VALUES (?, ?, ?, ?, ?)')->execute([$src, $ref, $act, $level, gwf_now()]);
    $db->prepare('UPDATE gwf_jobs SET hide = ?, next_at = 0 WHERE src = ? AND ref = ? AND act = ? AND hide < ?')->execute([$level, $src, $ref, $act, $level]);
    // eine neue Meldung überholt eine noch ausstehende Freigabe dort
    if ($act === 'report' && $level === GWF_PEER_HIDE) $db->prepare("DELETE FROM gwf_jobs WHERE src = ? AND ref = ? AND act = 'release'")->execute([$src, $ref]);
    if (!$run) return;
    static $queued = false;
    if (PHP_SAPI === 'cli') { gwf_jobs_run(gwf_now()); return; }
    if ($queued) return;
    $queued = true;
    register_shutdown_function(function () {   // nach der Antwort: die Dauer verrät nichts
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        gwf_jobs_run(gwf_now());
    });
}
/**
 * Einen Auftrag ausführen → 'ok' (erledigt; bei einer Freigabe auch 'visible', 'moderation', 'author', 'gone') oder 'wait' (bleibt, später
 * noch einmal). Nie werfend.
 */
function gwf_job_run(array $j, int $now): string {
    $db = site_db();
    $ref = (string)$j['ref'];
    $key = [(string)$j['src'], $ref, (string)$j['act']];
    $done = fn() => $db->prepare('DELETE FROM gwf_jobs WHERE src = ? AND ref = ? AND act = ?')->execute($key);
    $gone = fn(int $missing) => $db->prepare("UPDATE gwf_evidence SET gone_at = ?, missing = ? WHERE src = 'social' AND ref = ? AND gone_at = 0")->execute([$now, $missing, $ref]);
    try {
        require_once __DIR__ . '/sozapi.php';
        if (!sozapi_enabled()) return 'wait';
        $out = 'ok';
        if ($j['act'] === 'report') {
            $level = (int)$j['hide'];
            $st = $db->prepare("SELECT DISTINCT reporter_uid FROM gwf_reports WHERE src = 'social' AND ref = ? AND status = 'open' AND reporter_uid > 0"); $st->execute([$ref]);
            $by = [];
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) foreach (gwf_person_uids((int)$x) as $u) $by[(string)$u] = true;
            $st = $db->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = 'social' AND ref = ? AND status = 'open' AND reason = 'minor' AND by_blocked = 0"); $st->execute([$ref]);
            $minor = (int)$st->fetchColumn() > 0; $st->closeCursor();
            $r = sozapi_call('peer.report', ['id' => $ref, 'hide' => $level === GWF_PEER_HIDE, 'urgent' => $level >= GWF_PEER_URGENT, 'minor' => $minor || gwf_evidence_row('social', $ref) !== null] + ($by ? ['by' => array_slice(array_map('strval', array_keys($by)), 0, 50)] : []));
            if (($r['found'] ?? false) === true && gwf_evidence_row('social', $ref)) {
                $files = gwf_clean_files($r['files'] ?? []);
                if ($files) $db->prepare("UPDATE gwf_evidence SET files = ? WHERE src = 'social' AND ref = ? AND files = '[]'")->execute([json_encode($files), $ref]);
                if (is_int($r['at'] ?? null)) $db->prepare("UPDATE gwf_evidence SET posted = ? WHERE src = 'social' AND ref = ? AND posted = 0")->execute([$r['at'], $ref]);
            }
        } elseif ($j['act'] === 'authority') {   // solange vermerkt, gibt dort niemand frei und niemand löscht
            $r = sozapi_call('peer.authority', ['id' => $ref, 'on' => (int)$j['hide'] === 1]);
            if (($r['ok'] ?? false) !== true) throw new RuntimeException('keine Antwort');
        } elseif ($j['act'] === 'release') {
            $r = sozapi_call('peer.release', ['id' => $ref]);
            if (!is_bool($r['released'] ?? null)) throw new RuntimeException('keine Antwort');
            // ältere Fassung dort: ohne „visible“/„reason“
            $why = is_string($r['reason'] ?? null) ? $r['reason'] : '';
            if (($r['visible'] ?? null) === true) $out = 'visible';
            elseif (!$r['released']) $out = 'moderation';
            else $out = in_array($why, ['author', 'gone', 'moderation'], true) ? $why : 'ok';
        } else {
            $ev = gwf_evidence_row('social', $ref);
            if ($ev && !(int)$ev['authority_at']) {   // inzwischen „Behörde verständigt“ oder „kein Verstoß“: nicht löschen
                $r = sozapi_call('peer.drop', ['id' => $ref]);
                if (($r['released'] ?? false) === true)   // dort freigegeben: keine Frist mehr, nichts wird gelöscht
                    $db->prepare("UPDATE gwf_evidence SET due = 0, peer_released = ? WHERE src = 'social' AND ref = ?")->execute([$now, $ref]);
                elseif (($r['found'] ?? true) === false) $gone(1);   // dort nicht mehr vorhanden – nicht durch diese Frist gelöscht
                elseif (($r['dropped'] ?? false) === true) $gone(0);
                else {   // dort noch nicht zurückgehalten: erst (erneut) verbergen lassen
                    sozapi_call('peer.report', ['id' => $ref, 'hide' => true, 'urgent' => true, 'minor' => true]);
                    throw new RuntimeException('nicht gelöscht');
                }
            }
        }
        $done();
        return $out;
    } catch (Throwable $e) {
        error_log('gwfeed: Auftrag – ' . get_class($e));
        $tries = (int)$j['tries'] + 1;
        if ($now - (int)$j['created'] > 30 * 86400 && $j['act'] === 'report') $done();
        else $db->prepare('UPDATE gwf_jobs SET tries = ?, next_at = ? WHERE src = ? AND ref = ? AND act = ?')->execute(array_merge([$tries, $now + min(3600, 60 * (2 ** min(6, $tries)))], $key));
        return 'wait';
    }
}
/** fällige Aufträge ausführen (auch Aufgabe „teamhinweis“) → Zahl der erledigten. Nie werfend. */
function gwf_jobs_run(int $now): int {
    $n = 0;
    try {
        require_once __DIR__ . '/sozapi.php';
        if (!sozapi_enabled()) return 0;
        $st = site_db()->prepare("SELECT * FROM gwf_jobs WHERE next_at <= ? ORDER BY created LIMIT 10"); $st->execute([$now]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) if (gwf_job_run($j, $now) !== 'wait') $n++;
    } catch (Throwable $e) { error_log('gwfeed: Aufträge – ' . get_class($e)); }
    return $n;
}
/** „Wieder zeigen“: auch dort freigeben → ehrliche Rückmeldung (gezeigt nur, wenn GhostSocials „sichtbar“ sagt) */
function gwf_peer_authority(string $ref, bool $on): void {
    site_db()->prepare("DELETE FROM gwf_jobs WHERE src = 'social' AND ref = ? AND act = 'authority'")->execute([$ref]);
    gwf_job_add('social', $ref, 'authority', $on ? 1 : 0);
}
/** einmal am Tag jeden noch geltenden Behörden-Vermerk erneut nach GhostSocials schicken (falls dort etwas verloren ging) → Zahl */
function gwf_authority_sync(int $now): int {
    if ($now - (int)setting('gwf_authority_sync', '0') < 86400) return 0;
    gwf_schema(); set_setting('gwf_authority_sync', (string)$now);
    $refs = site_db()->query("SELECT ref FROM gwf_evidence WHERE src = 'social' AND authority_at > 0 AND gone_at = 0")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($refs as $ref) gwf_peer_authority((string)$ref, true);
    return count($refs);
}
function gwf_peer_release(string $ref): string {
    $db = site_db();
    $db->prepare("DELETE FROM gwf_jobs WHERE src = 'social' AND ref = ? AND act IN ('report', 'drop', 'release')")->execute([$ref]);
    gwf_job_add('social', $ref, 'release', 0, false);
    $st = $db->prepare("SELECT * FROM gwf_jobs WHERE src = 'social' AND ref = ? AND act = 'release'"); $st->execute([$ref]);
    $j = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    $st = $j ? gwf_job_run($j, gwf_now()) : 'wait';
    return ['visible' => 'Wird wieder gezeigt.',
        'ok' => 'Freigegeben. Ob der Beitrag in GhostSocials wieder sichtbar ist, meldet die dortige Fassung nicht.',
        'moderation' => 'Hier keine Sperre mehr. In GhostSocials hält die dortige Moderation den Beitrag verborgen – das entscheidet sie.',
        'author' => 'Freigegeben – sichtbar ist der Beitrag nicht: Die Person hat ihn in GhostSocials selbst gelöscht.',
        'gone' => 'Freigegeben – den Beitrag gibt es in GhostSocials nicht mehr.',
        'wait' => 'Hier keine Sperre mehr. GhostSocials ist gerade nicht erreichbar: Die Freigabe dort wird nachgeholt (steht unter „Ausstehend“).'][$st];
}

/** 18+-Protokoll: nur die Nummer der Meldung; $by = entscheidende Person (beim Melden niemand – auch keine IP) */
function gwf_log(string $what, int $reportId, ?array $by): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    if ($by === null) unset($_SERVER['REMOTE_ADDR']);
    try {
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw('18+-Meldung: ' . $what, ['actor_id' => $by ? (int)$by['id'] : null, 'actor' => $by ? (string)($by['username'] ?? '') : '', 'target' => $reportId ? 'Meldung #' . $reportId : ''], $by !== null);
    } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
    finally { if ($by === null && $ip !== null) $_SERVER['REMOTE_ADDR'] = $ip; }
}

// ---------------------------------------------------------------- Meldungen aus GhostStrip selbst (Darkroom)

const GWF_STRIP_TYPES = ['underage' => 'minor', 'violence' => 'violence', 'terrorism' => 'violence', 'abusive' => 'other'];

/**
 * Stand aus dem Root-Export aufnehmen und ihm sagen, was zu tun ist. $in: {reports: [{rid,id,sub,type,reporter}], files: {id: [...]},
 * gone: [dort gelöschte], sealed: [nur noch für root]}. Offene Meldungen des Darkrooms werden wie Meldungen der Ansicht behandelt
 * („minderjährig“ blendet sofort aus und löst den Hinweis aus) – nur bei eingeschalteter Ansicht, jede je Beitrag nur einmal.
 */
function gwf_strip_inbound(array $in): array {
    gwf_deps(); gwf_schema();
    $db = site_db();
    $files = is_array($in['files'] ?? null) ? $in['files'] : [];
    foreach (setting(GWF_ON_SETTING, '0') === '1' && is_array($in['reports'] ?? null) ? array_slice($in['reports'], 0, 500) : [] as $r) {
        $rid = is_array($r) ? ($r['rid'] ?? null) : null;
        if (!is_int($rid) || $rid <= 0 || !is_string($r['id'] ?? null) || !gwf_ref_ok('strip', $r['id']) || !is_string($r['sub'] ?? null) || !preg_match('/^(0|[1-9][0-9]{0,11})$/D', $r['sub']) || ($r['sub'] === '0' && ($r['type'] ?? '') !== 'underage')
            || !is_string($r['type'] ?? null) || !isset(GWF_STRIP_TYPES[$r['type']])) continue;
        $st = $db->prepare('INSERT OR IGNORE INTO gwf_strip_seen (rid, ref, at) VALUES (?, ?, ?)'); $st->execute([$rid, $r['id'], gwf_now()]);
        if ($st->rowCount() < 1) continue;
        try {
            $by = is_string($r['reporter'] ?? null) && preg_match('/^[1-9][0-9]{0,11}$/D', $r['reporter']) && user_load((int)$r['reporter']) ? (int)$r['reporter'] : 0;
            $lost = ($r['gone'] ?? false) === true;   // der Beitrag ist dort schon gelöscht (nur noch aus dem Meldeprotokoll bekannt)
            gwf_report_store($by, ['src' => 'strip', 'ref' => $r['id'], 'uid' => (int)$r['sub'], 'files' => gwf_clean_files($files[$r['id']] ?? [])], GWF_STRIP_TYPES[$r['type']], $lost ? 'Meldung aus GhostStrip – der Beitrag wurde dort danach gelöscht' : 'Meldung aus GhostStrip');
            if ($lost) {   // auch dann erfährt das Team davon
                $st = $db->prepare("UPDATE gwf_reports SET urgent = 1, created = ? WHERE src = 'strip' AND ref = ? AND status = 'open' AND by_blocked = 0"); $st->execute([gwf_now(), $r['id']]);
                if ($st->rowCount()) gwf_urgent();
            }
        } catch (Throwable $e) {
            $db->prepare('DELETE FROM gwf_strip_seen WHERE rid = ? AND ref = ?')->execute([$rid, $r['id']]);   // nächster Lauf versucht es erneut
            error_log('gwfeed: Meldung aus GhostStrip – ' . get_class($e));
        }
    }
    foreach ($files as $ref => $f) if (($f = gwf_clean_files($f)) && gwf_ref_ok('strip', (string)$ref))
        $db->prepare("UPDATE gwf_evidence SET files = ? WHERE src = 'strip' AND ref = ? AND files = '[]'")->execute([json_encode($f), (string)$ref]);
    $refs = fn(string $k) => array_values(array_filter(array_slice(is_array($in[$k] ?? null) ? $in[$k] : [], 0, 5000), fn($x) => is_string($x) && gwf_ref_ok('strip', $x)));
    // „nur noch root“ erst, wenn der Server die Ablage bestätigt – und nur, solange er sie weiter meldet (z. B. nach einer Wiederherstellung)
    if (is_array($in['sealed'] ?? null)) {
        $there = $refs('sealed');
        // die Ablage ist da: dann ist das Original nicht „weg“ (z. B. nach einem Lesefehler)
        foreach ($there as $ref) $db->prepare("UPDATE gwf_evidence SET sealed_at = ?, sealed_lost = 0, gone_at = 0, missing = 0 WHERE src = 'strip' AND ref = ? AND authority_at > 0")->execute([gwf_now(), $ref]);
        foreach (array_keys(gwf_minor_set('strip')) as $ref) if (!in_array((string)$ref, $there, true))
            $db->prepare("UPDATE gwf_evidence SET sealed_lost = 1 WHERE src = 'strip' AND ref = ? AND authority_at > 0 AND sealed_at > 0")->execute([(string)$ref]);
        // Behörde verständigt, keine Ablage, und das Darkroom hat das Original nicht mehr: nichts ist „angehalten“
        foreach ($refs('gone') as $ref) if (!in_array($ref, $there, true))
            $db->prepare("UPDATE gwf_evidence SET gone_at = ?, missing = 1 WHERE src = 'strip' AND ref = ? AND gone_at = 0 AND authority_at > 0")->execute([gwf_now(), $ref]);
    }
    foreach ($refs('unbekannt') as $ref) $db->prepare("UPDATE gwf_evidence SET missing = 2 WHERE src = 'strip' AND ref = ? AND gone_at = 0")->execute([$ref]);
    // im Darkroom gelöscht: bei versiegelter Ablage ist das Original damit noch nicht weg
    foreach ($refs('gone') as $ref) $db->prepare("UPDATE gwf_evidence SET gone_at = ?, missing = 0 WHERE src = 'strip' AND ref = ? AND gone_at = 0 AND authority_at = 0 AND released_at = 0")->execute([gwf_now(), $ref]);
    // nach der Freigabe: der Server hat auch die Ablage gelöscht
    foreach ($refs('geloescht') as $ref) $db->prepare("UPDATE gwf_evidence SET gone_at = ?, missing = 0 WHERE src = 'strip' AND ref = ? AND gone_at = 0 AND authority_at = 0 AND released_at > 0")->execute([gwf_now(), $ref]);
    foreach ($refs('reopened') as $ref) gwf_strip_reopened($ref);
    return gwf_strip_lists();
}
/** Die Person hat das Verbergen in GhostStrip selbst aufgehoben (dort wird erneut verbergen): dringend melden, sonst nichts an ihrem Konto */
function gwf_strip_reopened(string $ref): void {
    if (!in_array($ref, gwf_strip_lists()['quelle'], true)) return;
    $db = site_db(); $now = gwf_now();
    $note = 'Das Verbergen wurde in GhostStrip selbst aufgehoben';
    $st = $db->prepare("UPDATE gwf_reports SET created = ?, urgent = 1 WHERE src = 'strip' AND ref = ? AND status = 'open' AND note = ?"); $st->execute([$now, $ref, $note]);
    if ($st->rowCount() < 1) {
        $st = $db->prepare("SELECT reason, author_uid FROM gwf_reports WHERE src = 'strip' AND ref = ? ORDER BY id DESC"); $st->execute([$ref]);
        $last = $st->fetch(PDO::FETCH_ASSOC) ?: ['reason' => 'other', 'author_uid' => 0]; $st->closeCursor();
        $db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created, status, instant, urgent) VALUES ('strip', ?, ?, 0, ?, ?, ?, 'open', 0, 1)")
            ->execute([$ref, (int)$last['author_uid'], (string)$last['reason'], $note, $now]);
    }
    gwf_urgent();
}

/**
 * Listen für den Root-Export (Beitrags-Nummern):
 *   halten   offene Meldung (nicht „minderjährig“): vorhandene Kopie bis zur Entscheidung, höchstens 90 Tage
 *   nie      „minderjährig“ (wirksam, siehe quelle, oder schon gelöscht): nie eine Kopie anlegen oder aufbewahren, vorhandene sofort löschen
 *   quelle   in GhostStrip selbst verbergen (von der Moderation bzw. wegen einer Meldung ausgeblendet)
 *   loeschen dort endgültig löschen (Frist um)          beweis   Behörde verständigt: Original nur noch für root
 *   freigegeben nach „Behörde verständigt“ wieder freigegeben: auch die Ablage für root löschen (Bestätigung: geloescht)
 */
function gwf_strip_lists(): array {
    gwf_schema();
    $ok = fn(array $a) => array_values(array_unique(array_filter(array_map('strval', $a), fn($x) => gwf_ref_ok('strip', $x))));
    $ev = gwf_minor_set('strip');
    $st = site_db()->query("SELECT ref FROM gwf_reports WHERE src = 'strip' AND status = 'open' AND by_blocked = 0 GROUP BY ref HAVING MAX(created) >= " . (gwf_now() - GWF_EVIDENCE_SECONDS));
    $halten = array_diff(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), array_map('strval', array_keys($ev)));
    $del = []; $proof = []; $free = [];
    // an der Quelle verbergen nur, was die Ansicht selbst ausgeblendet hat oder wo eine Frist, eine Behörde oder eine Freigabe läuft –
    // eine gebremste Meldung (über der Tagesgrenze) verbirgt nirgends von selbst
    $source = array_keys(gwf_moderated_refs('strip')); $never = [];
    foreach ($ev as $ref => $r) {
        $runs = !(int)$r['gone_at'] && ((int)$r['due'] > 0 || (int)$r['released_at']);
        if ($runs || (int)$r['authority_at']) $source[] = $ref;
        if ((int)$r['gone_at']) $never[] = $ref;
        if ((int)$r['released_at'] && !(int)$r['authority_at'] && !(int)$r['gone_at']) $free[] = $ref;
        if ((int)$r['authority_at']) $proof[] = $ref;
        elseif (!(int)$r['gone_at'] && (int)$r['due'] > 0 && (int)$r['due'] <= gwf_now()) $del[] = $ref;
    }
    return ['halten' => $ok($halten), 'nie' => $ok(array_merge($never, array_filter($source, fn($x) => isset($ev[$x])))), 'quelle' => $ok($source), 'loeschen' => $ok($del), 'beweis' => $ok($proof), 'freigegeben' => $ok($free)];
}

// ---------------------------------------------------------------- Community (comm_posts) gleich halten

/** Beitrag von hier aus verbergen (nur sichtbare bzw. schon von hier verborgene – Entscheidungen der Community-Moderation bleiben) */
function gwf_comm_status(int $id, string $note): void {
    require_once __DIR__ . '/nexuscomm.php';
    nc_db()->prepare("UPDATE comm_posts SET status = 'hidden', mod_note = ? WHERE id = ? AND (status = 'visible' OR (status = 'hidden' AND mod_note = ?))")->execute([$note, $id, GWF_NOTE_HELD]);
}
function gwf_comm_restore(int $id): void {
    require_once __DIR__ . '/nexuscomm.php';
    nc_db()->prepare("UPDATE comm_posts SET status = 'visible', mod_note = '' WHERE id = ? AND status = 'hidden' AND mod_note IN (?, ?)")->execute([$id, GWF_NOTE_HELD, GWF_NOTE_FINAL]);
}
/**
 * Vor dem Löschen an der Quelle: war der Beitrag gemeldet oder hier ausgeblendet, seine Bilder sperren (status „rejected“) – nach dem Löschen steht
 * am Beitrag keine Bildliste mehr, dasselbe Bild wäre sonst über einen anderen Beitrag wieder erreichbar.
 * → true = Text und Bildliste bleiben stehen (der Beitrag ist gelöscht), danach räumt gwf_comm_purge() auf; sonst werden die Bilddateien gleich gelöscht.
 * Offener Verdacht „minderjährig“ (gwf_comm_suspect): gilt für JEDES Löschen, gleich wer – das Original bleibt bis zum Ende der Frist, niemand kann
 * es ansehen. Sonst bleibt der Inhalt nur, wenn eine Person ihren eigenen Fall löscht ($self), solange eine Meldung offen ist.
 * $author: die Urheber:in löscht selbst (nur dann wird „selbst gelöscht“ vermerkt).
 */
function gwf_comm_before_delete(int $id, bool $self, bool $author = false): bool {
    if ($id <= 0 || setting('gwf_schema', '0') === '0') return false;
    require_once __DIR__ . '/nexuscomm.php';
    gwf_schema();
    if (!gwf_comm_reported($id) && !gwf_comm_moderated($id)) return false;
    $ev = gwf_evidence_row('comm', (string)$id);
    $suspect = gwf_comm_suspect($id, $ev);
    if ($suspect) {
        if (!$ev && gwf_comm_minor_open($id)) gwf_minor_register('comm', (string)$id, gwf_comm_author_uid($id));   // Prüfsumme festhalten, solange es geht
        if ($author) gwf_evidence_self_deleted($id);
        $ev = gwf_evidence_row('comm', (string)$id);
    }
    // „minderjährig“: nie länger als bis zur Frist bzw. zur Behörden-Sperre aufbewahren; ohne laufende Frist sofort weg
    $keep = $suspect || ($self && gwf_comm_reported($id, true) && (!$ev || (int)$ev['authority_at'] || ((int)$ev['due'] > gwf_now() && !(int)$ev['gone_at'])));
    if ($ev && !$keep) gwf_evidence_gone('comm', (string)$id);
    gwf_comm_reject_media((string)(nc_post_row($id)['media'] ?? ''), !$keep && !nc_report_open($id));   // offene Meldung der Community: nur sperren, die Datei löscht nc_media_cleanup() nach der Frist
    return $keep;
}
/** offene „minderjährig“-Meldung zu diesem Beitrag (ohne die gesperrter Personen)? */
function gwf_comm_minor_open(int $id): bool {
    $st = site_db()->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = 'comm' AND ref = ? AND status = 'open' AND reason = 'minor' AND by_blocked = 0"); $st->execute([(string)$id]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/** offener Verdacht „minderjährig“: offene Meldung oder ein Nachweis, den die Zentrale nicht zurückgenommen hat – solange das Original noch da ist */
function gwf_comm_suspect(int $id, ?array $ev = null): bool {
    $ev ??= gwf_evidence_row('comm', (string)$id);
    if ($ev && (int)$ev['gone_at']) return false;
    return $ev !== null || gwf_comm_minor_open($id);
}
/** Nummern aller Community-Beiträge mit offenem Verdacht (für Wege, die viele Beiträge auf einmal leeren) */
function gwf_comm_suspect_ids(): array {
    if (setting('gwf_schema', '0') === '0') return [];
    gwf_schema();
    $ids = site_db()->query("SELECT ref FROM gwf_evidence WHERE src = 'comm' AND gone_at = 0 UNION SELECT ref FROM gwf_reports WHERE src = 'comm' AND status = 'open' AND reason = 'minor' AND by_blocked = 0")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map('intval', $ids), fn(int $id) => gwf_comm_suspect($id)));
}
/** gelöschter Beitrag, dessen Original nur noch wegen des Verdachts aufbewahrt wird: niemand sieht ihn an */
function gwf_comm_retained(int $id): bool {
    if ($id <= 0 || setting('gwf_schema', '0') === '0') return false;
    require_once __DIR__ . '/nexuscomm.php';
    gwf_schema();
    return (nc_post_row($id)['status'] ?? '') === 'deleted' && gwf_comm_suspect($id);
}
/** Bild eines solchen zurückgehaltenen Originals? (auch über die bekannte Adresse nicht abrufbar) */
function gwf_comm_media_retained(string $media): bool {
    foreach (gwf_comm_suspect_ids() as $id) {
        require_once __DIR__ . '/nexuscomm.php';
        $p = nc_post_row($id);
        if ($p && $p['status'] === 'deleted' && in_array($media, (array)json_decode((string)$p['media'] ?: '[]', true), true)) return true;
    }
    return false;
}
function gwf_comm_reject_media(string $json, bool $unlink): void {
    foreach ((array)json_decode($json ?: '[]', true) as $m) {
        if (!is_string($m) || !preg_match('/^[0-9a-f]{24}$/D', $m)) continue;
        nc_db()->prepare("UPDATE comm_media SET status = 'rejected' WHERE id = ?")->execute([$m]);
        if ($unlink) @unlink(nc_dir() . '/' . $m . '.bin');
    }
}
/** entschieden (oder Frist um): Rest eines von der Urheber:in gelöschten Beitrags endgültig entfernen */
function gwf_comm_purge(int $id): void {
    require_once __DIR__ . '/nexuscomm.php';
    $p = nc_post_row($id);
    if (!$p || $p['status'] !== 'deleted' || ((string)$p['text'] === '' && (string)$p['media'] === '[]')) return;
    $ev = gwf_evidence_row('comm', (string)$id);
    if ($ev && (int)$ev['authority_at']) return;   // Behörde verständigt: erst nach der Freigabe
    // Verdacht „minderjährig“: erst nach der Frist, gleich wer gelöscht hat und auch wenn die Meldung vorher anders erledigt wird („dauerhaft ausblenden“)
    // unbestätigt (keine Frist): nie von selbst
    if ($ev && !(int)$ev['gone_at'] && (!(int)$ev['due'] || (int)$ev['due'] > gwf_now())) return;
    gwf_comm_reject_media((string)$p['media'], true);
    nc_db()->prepare("UPDATE comm_posts SET text = '', media = '[]' WHERE id = ? AND status = 'deleted'")->execute([$id]);
    if ($ev) gwf_evidence_gone('comm', (string)$id);
}
/** gelöschte Beiträge mit offener Meldung: Inhalt höchstens GWF_EVIDENCE_SECONDS nach der letzten Meldung behalten → Zahl */
function gwf_evidence_expire(int $now): int {
    $n = 0;
    $st = site_db()->query("SELECT ref FROM gwf_reports WHERE src = 'comm' AND status = 'open' GROUP BY ref HAVING MAX(created) < " . ($now - GWF_EVIDENCE_SECONDS));   // Zahl direkt: SQLite vergleicht ein Aggregat mit einem Text-Parameter falsch
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ref) {
        require_once __DIR__ . '/nexuscomm.php';
        $p = nc_post_row((int)$ref);
        if ($p && $p['status'] === 'deleted' && ((string)$p['text'] !== '' || (string)$p['media'] !== '[]')) { gwf_comm_purge((int)$ref); $n++; }
    }
    return $n;
}
/** Bild eines hier von der Moderation bzw. wegen einer Meldung ausgeblendeten Beitrags? (gilt für jeden Beitrag mit diesem Bild) */
function gwf_comm_media_held(string $id): bool {
    if (setting('gwf_schema', '0') === '0') return false;
    return isset(gwf_moderated_media()[$id]);
}
/** eine andere Stelle hat selbst ausgeblendet/zurückgehalten → unsere Markierung weg, damit „wieder zeigen“ sie nicht aufhebt */
function gwf_comm_unmark(int $id): void {
    nc_db()->prepare("UPDATE comm_posts SET mod_note = '' WHERE id = ? AND mod_note IN (?, ?)")->execute([$id, GWF_NOTE_HELD, GWF_NOTE_FINAL]);
}
/** wurde der Beitrag je gemeldet? $open: nur offene Meldungen */
function gwf_comm_reported(int $id, bool $open = false): bool {
    $st = site_db()->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = 'comm' AND ref = ?" . ($open ? " AND status = 'open' AND by_blocked = 0" : '')); $st->execute([(string)$id]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/** wegen einer Meldung hier ausgeblendet? */
function gwf_comm_held(int $id): bool {
    if (setting('gwf_schema', '0') === '0') return false;
    gwf_schema();
    return gwf_comm_reported($id) && gwf_comm_moderated($id);
}
function gwf_comm_moderated(int $id): bool {
    foreach (gwf_hidden_rows('comm', (string)$id) as $r) if ($r['reason'] !== GWF_HIDE_SELF) return true;
    return false;
}
/** offene Meldungen zu einem Beitrag erledigen → Zahl */
function gwf_reports_close(string $src, string $ref, string $result, int $byUid): int {
    $st = site_db()->prepare("UPDATE gwf_reports SET status = 'done', resolver = ?, resolved = ?, result = ? WHERE src = ? AND ref = ? AND status = 'open'");
    $st->execute([$byUid, gwf_now(), $result, $src, $ref]);
    $n = $st->rowCount();
    if ($src === 'comm') gwf_comm_purge((int)$ref);
    return $n;
}
/** frühere „ausgeblendet/entzogen“-Entscheidungen zu diesem Beitrag gelten als zurückgenommen */
function gwf_reports_undo(string $src, string $ref, int $byUid): void {
    site_db()->prepare("UPDATE gwf_reports SET result = 'wieder', resolved = ?, resolver = ? WHERE src = ? AND ref = ? AND result IN ('ausgeblendet', 'entzogen')")->execute([gwf_now(), $byUid, $src, $ref]);
}
/**
 * Geht die Entscheidung über diesen Beitrag die Person selbst an – eigener Beitrag oder eigene offene Meldung? Besitzerin/RootAdmin: nie
 * ($exempt). $cids = ihre Community-Kennungen, $uids = ihre Konto-Nummern. Nicht prüfbar → ja.
 */
function gwf_own_case(string $src, string $ref, array $cids, array $uids): bool {
    $st = site_db()->prepare('SELECT author_uid, reporter_uid FROM gwf_reports WHERE src = ? AND ref = ?'); $st->execute([$src, $ref]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (in_array((int)$r['author_uid'], $uids, true) || in_array((int)$r['reporter_uid'], $uids, true)) return true;
    if ($src !== 'comm' || !$cids) return false;
    require_once __DIR__ . '/nexuscomm.php';
    return in_array(strtolower((string)(nc_post_row((int)$ref)['author'] ?? '')), $cids, true);
}
/** dasselbe für die 18+-Moderation der Zentrale */
function gwf_mod_own(array $me, string $src, string $ref): bool {
    if (roles_is_owner($me)) return false;
    try { [$cids, $uids] = gwf_mod_cids($me); return gwf_own_case($src, $ref, $cids, $uids); }
    catch (Throwable $e) { error_log('gwfeed: eigener Fall – ' . get_class($e)); return true; }
}
/** Community-Kennungen und Konto-Nummern der Person in der Zentrale → [cids, uids] */
function gwf_mod_cids(array $me): array {
    require_once __DIR__ . '/nexuscomm.php';
    $uids = gwf_person_uids((int)$me['id']); $cids = [];
    foreach ($uids as $x) $cids = array_merge($cids, nc_person_ids('gn_' . $x));
    return [$cids, $uids];
}
/** von „eigenen Fällen“ ausgenommen: Besitzerin und RootAdmin ($who aus App oder Webseite) */
function gwf_exempt(array $who): bool {
    require_once __DIR__ . '/../core/roles.php';
    $me = function_exists('current_user') ? current_user() : null;
    return nw_is_owner((string)($who['vrc_id'] ?? '')) || ($me && roles_is_owner($me));
}
/** … dasselbe wie gwf_mod_cids für $who */
function gwf_who_ids(array $who): array {
    require_once __DIR__ . '/nexuscomm.php';
    $me = function_exists('current_user') ? current_user() : null;
    $uids = $me ? [(int)$me['id']] : [];
    if (!empty($who['_uid'])) $uids[] = (int)$who['_uid'];
    $cids = nc_person_ids((string)($who['vrc_id'] ?? ''));
    foreach ($cids as $c) if (preg_match('/^gn_([1-9][0-9]{0,9})$/D', $c, $m)) $uids[] = (int)$m[1];
    foreach (array_unique($uids) as $u) $uids = array_merge($uids, gwf_person_uids($u));
    foreach (array_unique($uids) as $u) $cids = array_merge($cids, nc_person_ids('gn_' . $u));
    return [$cids, $uids];
}
/** … und für die Community-Moderation ($who aus App oder Webseite): gemeldeter 18+-Beitrag, der die handelnde Person selbst angeht? */
function gwf_comm_own(array $who, int $id): bool {
    if ($id <= 0 || setting('gwf_schema', '0') === '0') return false;
    gwf_schema();
    if (!gwf_comm_reported($id, true) && !gwf_comm_held($id)) return false;
    try {
        if (gwf_exempt($who)) return false;
        [$cids, $uids] = gwf_who_ids($who);
        return gwf_own_case('comm', (string)$id, $cids, $uids);
    } catch (Throwable $e) { error_log('gwfeed: eigener Fall – ' . get_class($e)); return true; }
}
/** löscht wirklich die Urheber:in (auch unter ihrer anderen Kennung)? – nicht schon, weil sie den Beitrag gemeldet hat */
function gwf_comm_is_author(array $who, array $p): bool {
    $a = strtolower((string)($p['author'] ?? ''));
    if ($a === '') return false;
    if ($a === strtolower((string)($who['vrc_id'] ?? ''))) return true;
    try { return in_array($a, array_map('strtolower', gwf_who_ids($who)[0]), true); }
    catch (Throwable $e) { error_log('gwfeed: eigener Beitrag – ' . get_class($e)); return false; }
}
/**
 * Community-Meldung mit Verdacht „minderjährig“ (gleich welche Einstufung, auch aus einem unverschlüsselten Community-Raum): zusätzlich ein Fall
 * der internen Ansicht. $explicit (der Grund wurde ausdrücklich gewählt): wirkt wie eine Meldung dort – sofort ausblenden und Frist, mit derselben
 * Bremse (Tagesgrenze, gesperrte Meldende ohne Wirkung). Sonst (Treffer im freien Text) nur Fall und Hinweis; ausblenden und Frist erst mit
 * „Verdacht bestätigen“. Beim Löschen bleibt das Original in beiden Fällen aufbewahrt.
 */
function gwf_comm_minor_case(array $p, array $who, bool $explicit = false): void {
    require_once __DIR__ . '/rooms.php';
    gwf_deps(); gwf_schema();
    $ref = (string)(int)$p['id'];
    // Konto der meldenden Person: Verknüpfung, sonst die angemeldete Sitzung bzw. die App-Anmeldung
    $me = function_exists('current_user') ? current_user() : null;
    $uid = rm_site_uid((string)$who['vrc_id']) ?: (int)($who['_uid'] ?? $me['id'] ?? 0);
    $author = rm_site_uid((string)$p['author']);
    $db = site_db();
    if ($explicit) {
        $free = nw_is_owner((string)$who['vrc_id']) || ($me && roles_is_owner($me));
        $slow = false;
        if ($uid <= 0 && !$free) {   // ohne Konto der Webseite: Tagesgrenze je Kennung an den Community-Meldungen
            $c = nc_db()->prepare("SELECT COUNT(*) FROM comm_reports WHERE reporter = ? AND created > ? AND reason LIKE '%Minderj%'"); $c->execute([(string)$who['vrc_id'], time() - 86400]);
            $slow = (int)$c->fetchColumn() > GWF_REPORT_INSTANT_DAY; $c->closeCursor();
        }
        // ein früherer Treffer im freien Text wird durch die ausdrückliche Meldung ersetzt
        $db->prepare("DELETE FROM gwf_reports WHERE src = 'comm' AND ref = ? AND status = 'open' AND reason = 'minor' AND instant = 0 AND by_blocked = 0 AND reporter_uid = ?")->execute([$ref, $uid]);
        gwf_report_store($uid, ['src' => 'comm', 'ref' => $ref, 'uid' => $author, 'files' => []], 'minor', '', $free, $slow);
        if ((nc_post_row((int)$ref)['status'] ?? '') === 'hidden') { nc_ap((int)$ref); if (function_exists('rm_live_post')) rm_live_post($p, 'del'); }
        return;
    }
    $st = $db->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = 'comm' AND ref = ? AND status = 'open' AND reason = 'minor' AND reporter_uid = ?"); $st->execute([$ref, $uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n) return;
    $blocked = $uid > 0 && gwf_reporter_blocked($uid) ? 1 : 0;
    $db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created, status, instant, by_blocked) VALUES ('comm', ?, ?, ?, 'minor', '', ?, 'open', 0, ?)")
        ->execute([$ref, $author, $uid, gwf_now(), $blocked]);
    $id = (int)$db->lastInsertId();
    if (!$blocked) gwf_minor_register('comm', $ref, $author);
    gwf_log('aus der Community übernommen', $id, null);
    if (!$blocked) gwf_urgent();
}
/** beim Umstufen: offene Community-Meldungen mit Verdacht, zu denen es noch keinen Fall gibt, nachziehen. Nie werfend. */
function gwf_comm_adopt(int $id): void {
    try {
        require_once __DIR__ . '/nexuscomm.php';
        $p = nc_post_row($id);
        if (!$p) return;
        $st = nc_db()->prepare("SELECT reporter, reason FROM comm_reports WHERE post_id = ? AND status = 'open'"); $st->execute([$id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (gwf_urgent_text((string)$r['reason'])) gwf_comm_minor_case($p, ['vrc_id' => (string)$r['reporter']]);
    } catch (Throwable $e) { error_log('gwfeed: Nachziehen – ' . get_class($e)); }
}
/** wegen einer Meldung ausgeblendet: außer der 18+-Moderation hebt das niemand auf, in Community-Räumen auch deren Team nicht */
function gwf_comm_unhide_blocked(array $who, int $id): bool {
    if (setting('gwf_schema', '0') !== '0' && gwf_comm_suspect($id)) return true;   // „minderjährig“, Frist, Behörde: frei gibt nur die Zentrale
    if (!gwf_comm_held($id)) return false;
    require_once __DIR__ . '/rooms.php';
    $p = nc_post_row($id);
    return !nc_mod18($who) || !$p || !rm_is_public_post($p);
}
/** vor Entscheidungen der Community-Moderation (ausblenden, wieder zeigen, freigeben, umstufen) */
function gwf_comm_guard(array $who, int $id): void {
    if (gwf_comm_own($who, $id)) throw new NcError(GWF_OWN_TEXT);
}
/** Konto-Nummer aus den Meldungen bzw. Ausblendungen dieses Beitrags (0 = unbekannt) */
function gwf_comm_author_uid(int $id): int {
    $st = site_db()->prepare("SELECT MAX(author_uid) FROM gwf_reports WHERE src = 'comm' AND ref = ?"); $st->execute([(string)$id]);
    $uid = (int)$st->fetchColumn(); $st->closeCursor();
    return $uid;
}
/** Entscheidung der Community-Moderation (nc_mod) übernehmen: ausblenden/löschen erledigt, wieder zeigen (nur 18+-Moderation) hebt auf */
function gwf_comm_decided(int $id, string $do, bool $m18, array $who): void {
    if (!$m18 || $id <= 0 || setting('gwf_schema', '0') === '0') return;
    try {
        gwf_schema();
        if ($do === 'delete' && gwf_comm_minor_open($id)) return;   // Verdacht offen: die Meldung bleibt, die 18+-Moderation entscheidet den Fall
        require_once __DIR__ . '/rooms.php';
        if (gwf_comm_minor_open($id) && ($x = nc_post_row($id)) && !rm_is_public_post($x)) return;   // Community-Raum: dessen Team erledigt das nicht für die Zentrale
        $p = nc_post_row($id);
        if (!$p || !nc_post_is18($p) || gwf_comm_own($who, $id)) return;   // eigener Beitrag/eigene Meldung: bleibt offen, das entscheidet jemand anderes
        // offener Verdacht: ausgeblendet ja, der Fall bleibt offen und in der Zentrale
        if ($do === 'hide' && gwf_comm_minor_open($id)) { gwf_hide('comm', (string)$id, 'mod', gwf_comm_author_uid($id)); return; }
        // ausgeblendet: auch hier sperren, sonst bliebe dasselbe Bild über einen anderen Beitrag erreichbar
        if ($do === 'hide') gwf_hide('comm', (string)$id, 'mod', gwf_comm_author_uid($id));
        if ($do === 'unhide' || $do === 'approve') {
            gwf_unhide('comm', (string)$id);
            gwf_reports_undo('comm', (string)$id, 0);
            $n = gwf_reports_close('comm', (string)$id, 'community:wieder', 0);
        } else $n = gwf_reports_close('comm', (string)$id, 'community:' . $do, 0);
        if ($n) gwf_log('über die Community-Moderation erledigt', 0, null);
    } catch (Throwable $e) { error_log('gwfeed: Abgleich – ' . get_class($e)); }
}

// ---------------------------------------------------------------- Hinweis ans Team

/** Verdacht auf Minderjährige im freien Grund einer Community-Meldung (dort gibt es keine feste Auswahl dafür) */
function gwf_urgent_text(string $reason, string $category = ''): bool {
    return $category === 'minor' || (bool)preg_match('/minderj|unter\s*18(?!\d)|under.?age|kinder.?porn|child.?porn|zu jung|too young|schulm(?:ä|ae)dchen|schuljunge'
        . '|(?<![\p{L}])(?:minors?|kind|kinder|kiddy|csam|jailbait)(?![\p{L}])'
        // „sieht aus wie 15“, „looks 15“, „ist erst 14“, „14 Jahre alt“ (Zahl unter 18)
        . '|(?<![\p{L}])(?:sieht|siehst|wirkt|looks?|seems?)\s+(?:\p{L}+\s+){0,3}?(?:1[0-7]|[5-9])(?![\d.,:%])'
        . '|(?<![\p{L}])(?:ist erst|is only|grade mal)\s+(?:1[0-7]|[5-9])(?!\d)'
        . '|(?<![\d.,])(?:1[0-7]|[5-9])\s*(?:jahre?\s+alt|years?\s+old|y\.?o\.?(?![\p{L}]))/iu', $reason);
}
/**
 * $old = schon offene Meldung derselben Person zu diesem Beitrag: noch ein Hinweis nur, wenn sie dadurch erst dringend wird; ein neuer Verdacht auf
 * Minderjährige wird dann angehängt (sonst sähe die Moderation nur den alten Grund).
 */
function gwf_comm_report_urgent(array $p, string $reason, string $category, int $prio, ?array $old = null): void {
    $minor = gwf_urgent_text($reason, $category);
    if (!$prio && !$minor) return;
    require_once __DIR__ . '/rooms.php';
    // Vorrang: nur öffentliche 18+-Beiträge (Räume moderiert ihr eigenes Team). Verdacht „minderjährig“: immer.
    if (!$minor && (!nc_post_is18($p) || !rm_is_public_post($p))) return;
    if ($old) {
        $minor = $minor && !gwf_urgent_text((string)$old['reason']);
        if (!$minor && (!$prio || !empty($old['prio']))) return;
        if ($minor) nc_db()->prepare('UPDATE comm_reports SET reason = ? WHERE id = ?')->execute([nc_cut(mb_substr((string)$old['reason'], 0, 140) . ' | ' . $reason, 300), (int)$old['id']]);
        nc_db()->prepare('UPDATE comm_reports SET created = ? WHERE id = ?')->execute([time(), (int)$old['id']]);   // erst jetzt dringend: ab jetzt neu für den Hinweis
    }
    gwf_urgent();
}

/** Hinweis auslösen. Im Web erst nach der Antwort – so verrät auch die Dauer der Anfrage nichts. Nie werfend. */
function gwf_urgent(): void {
    static $queued = false;
    if (PHP_SAPI === 'cli') { gwf_urgent_send(); return; }
    if ($queued) return;
    $queued = true;
    register_shutdown_function(function () {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // sonst wartet die nächste Anfrage der meldenden Person auf den Versand
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        gwf_urgent_send();
    });
}

/** Besitzerin und alle Konten, für die adult_mod_ok gilt → [Konto-Nummer] */
function gwf_urgent_recipients(): array {
    require_once __DIR__ . '/../core/accounts.php';
    require_once __DIR__ . '/../core/roles.php';
    require_once __DIR__ . '/age18acc.php';
    $db = site_db();
    $ids = [roles_owner_id()];
    $st = $db->query("SELECT ur.user_id FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id WHERE rp.permission = 'adult.moderate'
        UNION SELECT u.id FROM users u JOIN role_permissions rp ON rp.role_id = u.role_id WHERE rp.permission = 'adult.moderate'");
    $ids = array_merge($ids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), uperm_holders('adult.moderate'));
    foreach (array_merge(sv_superusers(), [sv_owner_anchor()]) as $n) if ($n !== '') $ids = array_merge($ids, roles_su_holders(roles_su_norm($n)));
    $out = [];
    foreach (array_unique($ids) as $id) {
        if ($id <= 0) continue;
        $a = user_load($id);
        if ($a && !empty($a['active']) && !user_expired($a) && adult_mod_ok($a)) $out[] = (int)$id;
    }
    return $out;
}

/**
 * Zeit der neuesten offenen dringenden Meldung (alle Stellen), 0 = keine. Mit $me: nur was diese Person nicht selbst angeht (weder gemeldet noch
 * gemeldet worden – Regel wie in der Ansicht; Besitzerin/RootAdmin nur, soweit sie die Meldung dort ohnehin sehen).
 */
function gwf_urgent_latest(?array $me = null): int {
    $t = 0;
    foreach (site_db()->query("SELECT src, ref, reporter_uid, MAX(created) AS t FROM gwf_reports WHERE status = 'open' AND by_blocked = 0 AND (urgent = 1 OR reason IN ('" . implode("','", GWF_REPORT_INSTANT) . "')) GROUP BY src, ref, reporter_uid")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if ((int)$r['t'] > $t && !gwf_reporter_blocked((int)$r['reporter_uid']) && !($me && gwf_mod_own($me, (string)$r['src'], (string)$r['ref']))) $t = (int)$r['t'];
    require_once __DIR__ . '/sozapi.php';   // GhostSocials nennt keine Personen
    return max($t, gwf_other_urgent($me)['latest'], sozapi_urgent_latest($me));
}
/**
 * Aufgabe „teamhinweis“ (alle 5 Minuten): wartet eine dringende Meldung, die neuer ist als der letzte Hinweis an eine berechtigte Person – wegen der
 * Bündelung, eines Versandfehlers, des Not-Aus oder weil sie erst jetzt berechtigt ist –, wird der Hinweis nachgeholt → Zahl
 */
function gwf_urgent_retry(): int {
    require_once __DIR__ . '/sozapi.php';
    // GhostSocials und Räume/Alben melden auch ohne eingerichtete interne Ansicht
    if (setting('gwf_schema', '0') === '0' && setting('er_team', '0') === '0' && !sozapi_urgent_latest()) return 0;
    gwf_schema();
    return gwf_urgent_latest() > 0 ? gwf_urgent_send() : 0;
}

/**
 * Meldungen gesperrter Personen („minderjährig“) lösen keinen dringenden Hinweis aus – höchstens ein Sammelhinweis am Tag (auch ohne er_team),
 * und nur an Berechtigte, die davon etwas entscheiden dürfen (nicht selbst betroffen) → Zahl
 */
function gwf_blocked_send(): int {
    $sent = 0;
    try {
        gwf_schema();
        $db = site_db(); $now = gwf_now();
        $rows = $db->query("SELECT src, ref, MAX(created) AS t FROM gwf_reports WHERE status = 'open' AND by_blocked = 1 GROUP BY src, ref")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return 0;
        require_once __DIR__ . '/inbox.php';
        require_once __DIR__ . '/../core/accounts.php';
        foreach (gwf_urgent_recipients() as $uid) {
            try {
                $me = user_load($uid);
                if (!$me) continue;
                $new = 0;
                foreach ($rows as $r) if (!gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) $new = max($new, (int)$r['t']);
                if (!$new) continue;
                $db->prepare('INSERT OR IGNORE INTO gwf_notify (user_id, at) VALUES (?, 0)')->execute([$uid]);
                $st = $db->prepare('SELECT blocked_at FROM gwf_notify WHERE user_id = ?'); $st->execute([$uid]); $last = (int)$st->fetchColumn(); $st->closeCursor();
                if ($now - $last < 86400 || $new <= $last) continue;
                $q = $db->prepare('UPDATE gwf_notify SET blocked_at = ? WHERE user_id = ? AND blocked_at = ?'); $q->execute([$now, $uid, $last]);
                if ($q->rowCount() < 1) continue;
                if (gwf_hint_mail($uid, GWF_NORMAL_SUBJECT, 'In der Zentrale wartet eine Meldung. Bitte melde dich dort an.')) $sent++;
                else $db->prepare('UPDATE gwf_notify SET blocked_at = ? WHERE user_id = ?')->execute([$last, $uid]);
            } catch (Throwable $e) { error_log('gwfeed: Hinweis – ' . get_class($e)); }
        }
    } catch (Throwable $e) { error_log('gwfeed: Hinweis – ' . get_class($e)); }
    return $sent;
}

/** neutrale Nachricht ins interne Postfach → true = zugestellt */
function gwf_hint_mail(int $uid, string $subject, string $text): bool {
    require_once __DIR__ . '/inbox.php';
    $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $now = gwf_now();
    $raw = 'From: ' . $enc('GhostNode') . ' <noreply@' . inbox_domain() . ">\r\n"
        . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc($subject) . "\r\nMessage-ID: <gwf-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
        . 'Date: ' . date('r', $now) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text));
    return inbox_deliver($raw, inbox_address($uid), $now) === INBOX_EX_OK;
}

/**
 * Nachricht ins interne Postfach (mit dessen Web-Push) – ohne Inhalt, Quelle, Grund oder Namen; gebündelt je Person. Nur wenn für DIESE Person eine
 * dringende Meldung wartet, die neuer ist als ihr letzter Hinweis (gemeldete und meldende Person bekommen keinen).
 */
function gwf_urgent_send(): int {
    $sent = 0;
    try {
        require_once __DIR__ . '/inbox.php';
        require_once __DIR__ . '/../core/accounts.php';
        gwf_schema();
        $db = site_db(); $now = gwf_now();
        foreach (gwf_urgent_recipients() as $uid) {
            $claimed = false;
            try {
                $me = user_load($uid);
                $latest = $me ? gwf_urgent_latest($me) : 0;
                if ($latest <= 0) continue;
                $db->prepare('INSERT OR IGNORE INTO gwf_notify (user_id, at) VALUES (?, 0)')->execute([$uid]);
                // neuer als der letzte Hinweis – oder ein „minderjährig“-Fall ist seit einem Tag nicht entschieden
                $q = $db->prepare('UPDATE gwf_notify SET at = ? WHERE user_id = ? AND at <= ? AND (at < ? OR at <= ?)');
                $q->execute([$now, $uid, $now - GWF_URGENT_GAP, $latest, gwf_minor_open($me) ? $now - 86400 : -1]);
                if ($q->rowCount() < 1) continue;
                $claimed = true;
                set_setting('inbox_push_' . $uid, '0');   // der Push dieses Hinweises fällt nicht unter die 5-Minuten-Pause anderer Mails
                if (gwf_hint_mail($uid, GWF_URGENT_SUBJECT, 'In der Zentrale wartet eine dringende Meldung. Bitte melde dich dort an.' . (gwf_overdue_open($me) ? ' Darunter ist Überfälliges.' : ''))) $sent++;
                else $db->prepare('UPDATE gwf_notify SET at = 0 WHERE user_id = ?')->execute([$uid]);
            } catch (Throwable $e) {
                error_log('gwfeed: Hinweis – ' . get_class($e));
                if ($claimed) $db->prepare('UPDATE gwf_notify SET at = 0 WHERE user_id = ?')->execute([$uid]);   // nicht zugestellt → nachholen
            }
        }
    } catch (Throwable $e) { error_log('gwfeed: Hinweis – ' . get_class($e)); }
    return $sent;
}

/**
 * Nicht dringende Meldungen aus Einzelchats (Aufgabe „teamhinweis“): neutrale Nachricht an die Berechtigten, höchstens einmal am Tag; bei
 * „Belästigung oder Drohung“ spätestens nach einer Stunde. Nur für Meldungen, die neuer sind als der letzte solche Hinweis → Zahl
 */
function gwf_normal_send(): int {
    if (setting('er_team', '0') !== '1') return 0;
    $sent = 0;
    try {
        require_once __DIR__ . '/inbox.php';
        require_once __DIR__ . '/../core/accounts.php';
        require_once __DIR__ . '/encreport.php';
        gwf_schema();
        $db = site_db(); $now = gwf_now();
        if (!in_array('norm_at', db_columns($db, 'gwf_notify'), true)) {   // additiv
            try { $db->exec('ALTER TABLE gwf_notify ADD COLUMN norm_at INTEGER NOT NULL DEFAULT 0'); }
            catch (Throwable $e) { if (!in_array('norm_at', db_columns($db, 'gwf_notify'), true)) throw $e; }
        }
        foreach (gwf_urgent_recipients() as $uid) {
            try {
                $me = user_load($uid);
                if (!$me) continue;
                $db->prepare('INSERT OR IGNORE INTO gwf_notify (user_id, at) VALUES (?, 0)')->execute([$uid]);
                $st = $db->prepare('SELECT norm_at FROM gwf_notify WHERE user_id = ?'); $st->execute([$uid]); $last = (int)$st->fetchColumn(); $st->closeCursor();
                $new = array_filter(er_team_open($me), fn($r) => !(int)$r['urgent'] && (int)$r['created'] > $last);
                if (!$new) continue;
                $gap = in_array('harass', array_column($new, 'code'), true) ? GWF_NORMAL_SOON_GAP : GWF_NORMAL_GAP;
                if ($now - $last < $gap) continue;
                $q = $db->prepare('UPDATE gwf_notify SET norm_at = ? WHERE user_id = ? AND norm_at = ?'); $q->execute([$now, $uid, $last]);
                if ($q->rowCount() < 1) continue;
                if (gwf_hint_mail($uid, GWF_NORMAL_SUBJECT, 'In der Zentrale wartet eine Meldung. Bitte melde dich dort an.')) $sent++;
                else $db->prepare('UPDATE gwf_notify SET norm_at = ? WHERE user_id = ?')->execute([$last, $uid]);
            } catch (Throwable $e) { error_log('gwfeed: Hinweis – ' . get_class($e)); }
        }
    } catch (Throwable $e) { error_log('gwfeed: Hinweis – ' . get_class($e)); }
    return $sent;
}

// ---------------------------------------------------------------- 18+-Moderation

/** darf die Karte sehen: wirksamer 18+-Moderator in einer Anmeldung mit 2FA */
function gwf_mod_may(?array $me): bool {
    try {
        require_once __DIR__ . '/age18acc.php';
        if (!adult_mod_ok($me)) return false;
        if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/../admin/server_tab.php';
        return sv_stepup_ok($me);
    } catch (Throwable $e) { return false; }
}
function gwf_mod_need(?array $me): void {
    if (!gwf_mod_may($me)) throw new GwfError('Dafür brauchst du das Recht „18+-Moderator“, ein gültiges Verified 18+ und eine Anmeldung mit 2FA.', 403);
}

/** Zähler anderer Stellen mit dringenden Meldungen (nur Zahlen) und die Zeit der neuesten */
function gwf_other_urgent(?array $me = null): array {
    $o = ['community' => 0, 'vorlagen' => 0, 'raeume' => 0, 'latest' => 0];
    // eigene Kennungen der Person ([] = nichts ausnehmen); nicht prüfbar (null) → alles gilt als eigener Fall
    require_once __DIR__ . '/../core/roles.php';
    $mine = [];
    if ($me && !roles_is_owner($me)) { try { $mine = array_map('strtolower', gwf_mod_cids($me)[0]); } catch (Throwable $e) { error_log('gwfeed: eigener Fall – ' . get_class($e)); $mine = null; } }
    $foreign = fn(string ...$who): bool => $mine !== null && !array_intersect(array_map('strtolower', $who), $mine);
    try {   // verschlüsselte Räume und Alben; mit $me ohne die eigenen Fälle
        require_once __DIR__ . '/encreport.php';
        $x = er_team_stat($me);
        $o['raeume'] = $x['n']; $o['latest'] = $x['latest'];
    } catch (Throwable $e) { error_log('gwfeed: Zähler – ' . get_class($e)); }
    try {
        require_once __DIR__ . '/nexuscomm.php';
        require_once __DIR__ . '/rooms.php';
        $seen = [];
        // r.*: die Spalte „prio“ gibt es erst, wenn die Community sie angelegt hat
        foreach (nc_db()->query("SELECT r.*, p.rating, p.media, p.room_id, p.author AS post_author FROM comm_reports r JOIN comm_posts p ON p.id = r.post_id WHERE r.status = 'open' ORDER BY r.id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC) as $r)
            if ((!empty($r['prio']) || gwf_urgent_text((string)$r['reason'])) && nc_post_is18($r) && rm_is_public_post($r) && $foreign((string)$r['reporter'], (string)$r['post_author'])) { $seen[(int)$r['post_id']] = true; $o['latest'] = max($o['latest'], (int)$r['created']); }
        $o['community'] = count($seen); $o['community_refs'] = array_keys($seen);
    } catch (Throwable $e) { error_log('gwfeed: Zähler – ' . get_class($e)); }
    try {
        require_once __DIR__ . '/adult99.php';
        $seen = [];
        foreach (nc_db()->query("SELECT r.tpl_id, r.vrc_id, r.created, t.author FROM adult_tpl_reports r LEFT JOIN adult_templates t ON t.id = r.tpl_id WHERE r.resolved = 0 AND r.reason = 'minor'")->fetchAll(PDO::FETCH_ASSOC) as $x)
            if ($foreign((string)$x['vrc_id'], (string)$x['author'])) { $seen[(int)$x['tpl_id']] = true; $o['latest'] = max($o['latest'], (int)$x['created']); }
        $o['vorlagen'] = count($seen);
    } catch (Throwable $e) { /* Tabelle gibt es erst mit der ersten Vorlage */ }
    return $o;
}
/** Zahl für die Zentrale – 0 ohne Recht */
function gwf_open_count(?array $me): int {
    if (!gwf_mod_may($me)) return 0;
    gwf_schema();
    $o = gwf_other_urgent($me);
    $n = count(array_filter(site_db()->query("SELECT src, ref FROM gwf_reports WHERE status = 'open' AND by_blocked = 0 GROUP BY src, ref")->fetchAll(PDO::FETCH_ASSOC),
        fn($r) => !gwf_mod_own($me, (string)$r['src'], (string)$r['ref']) && !($r['src'] === 'comm' && in_array((int)$r['ref'], $o['community_refs'] ?? [], true))));
    require_once __DIR__ . '/sozapi.php';
    return $n + $o['community'] + $o['vorlagen'] + $o['raeume'] + sozapi_urgent_open($me);
}

/** Stand des gemeldeten Beitrags für $me (nichts wird gespeichert) → ['exists', 'status', 'text', 'user', 'media' => [Kennung], 'edited' => Zeit] */
function gwf_mod_post(string $src, string $ref, ?array $me = null): array {
    $o = ['exists' => false, 'status' => '', 'text' => '', 'user' => '', 'media' => [], 'edited' => 0, 'link' => ''];
    if ($me && gwf_mod_own($me, $src, $ref)) return ['exists' => true] + $o;   // eigener Fall: weder Inhalt noch Link
    try {
        $minor = gwf_evidence_row($src, $ref);
        if ($src === 'strip' && $minor) {   // nie eine Kopie zeigen – ansehen höchstens am Original in der GhostStrip-Verwaltung
            require_once __DIR__ . '/darkroom.php';
            return ['exists' => !(int)$minor['gone_at'], 'link' => dr_link_url($me)] + $o;
        }
        if ($src === 'social') {   // Inhalt nur, soweit GhostSocials ihn dieser Person zeigt; sonst bleibt der Link dorthin („exists“ = unbekannt → ja)
            $o['exists'] = true;
            $st = site_db()->prepare("SELECT MAX(author_uid) FROM gwf_reports WHERE src = 'social' AND ref = ?"); $st->execute([$ref]);
            $author = (int)$st->fetchColumn(); $st->closeCursor();
            $o['link'] = gwf_social_url();
            if ($me && $author > 0 && $o['link'] !== '' && ($x = gwf_social_post((int)$me['id'], $author, $ref))) {
                $o['text'] = $x['check'] ?? $x['text']; $o['user'] = $x['user']; $o['edited'] = (int)($x['edited_at'] ?? 0); $o['link'] .= '@' . $x['user'] . '/' . $x['id'];
            }
        } elseif ($src === 'comm') {
            require_once __DIR__ . '/nexuscomm.php';
            $p = nc_post_row((int)$ref);
            if ($p && gwf_comm_retained((int)$ref)) return ['status' => 'deleted'] + $o;   // weder Text noch Bilder
            if ($p) $o = ['exists' => $p['status'] !== 'deleted', 'status' => (string)$p['status'], 'text' => (string)$p['text'], 'user' => '', 'edited' => (int)$p['edited'],   // gelöscht: Rest nur, solange eine Meldung offen ist
                'media' => array_values(array_filter((array)(json_decode((string)$p['media'] ?: '[]', true) ?: []), 'is_string'))];
        } elseif ($src === 'box') {
            require_once __DIR__ . '/medien_box.php';
            $st = site_db()->prepare('SELECT path, kind, hidden FROM medien_box WHERE id = ?'); $st->execute([$ref]);
            if ($p = $st->fetch(PDO::FETCH_ASSOC)) $o = ['exists' => true, 'status' => '', 'user' => '', 'edited' => 0, 'media' => $p['kind'] !== 'video' && mbx_has_perm($me) ? [$ref] : [],
                'text' => (mbx_has_perm($me) ? (string)$p['path'] : basename((string)$p['path'])) . ($p['kind'] === 'video' ? ' (Video)' : '')];   // Ordner und Bild nur, wer die Quelle selbst sehen darf
        } elseif ($src === 'strip') {
            require_once __DIR__ . '/strip.php';
            foreach (strip_index()['posts'] as $p) if ($p['id'] === $ref) $o = ['exists' => true, 'status' => '', 'text' => $p['caption'], 'user' => $p['user'], 'media' => array_column($p['media'], 'f'), 'edited' => 0, 'link' => ''];
            if (!$o['exists']) foreach (strip_held_posts() as $p) if ($p['id'] === $ref)   // dort gelöscht bzw. nicht mehr freigegeben: aufbewahrte Kopie, nur hier
                $o = ['exists' => false, 'status' => '', 'text' => $p['caption'], 'user' => $p['user'], 'media' => array_column($p['media'], 'f'), 'edited' => 0, 'link' => ''];
        }
    } catch (Throwable $e) { error_log('gwfeed: Beitrag zur Meldung – ' . get_class($e)); }
    return $o;
}

/** „Wieder zeigen“: bei eigenen Dateien (box) nur, wer sie selbst ansehen darf – ausblenden darf jede 18+-Moderation */
function gwf_mod_may_show(?array $me, string $src): bool {
    if ($src !== 'box') return true;
    require_once __DIR__ . '/medien_box.php';
    return mbx_has_perm($me);
}

/** eine Meldung oder null */
function gwf_report_row(int $id): ?array {
    gwf_schema();
    $st = site_db()->prepare('SELECT * FROM gwf_reports WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}

/** offene Meldungen als Text je Beitrag ["quelle:nummer" => Nummer, Grund, Zeit …] – Grundlage für gwf_case_state */
function gwf_case_rows(?string $src = null, ?string $ref = null): array {
    $st = site_db()->prepare("SELECT id, src, ref, reason, created FROM gwf_reports WHERE status = 'open'" . ($src !== null ? ' AND src = ? AND ref = ?' : '') . ' ORDER BY id');
    $st->execute($src !== null ? [$src, $ref] : []);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = $r['src'] . ':' . $r['ref']; $out[$k] = ($out[$k] ?? '') . $r['id'] . ':' . $r['reason'] . ':' . $r['created'] . ';'; }
    return $out;
}
/** Prüfsumme dessen, worüber entschieden wird: offene Meldungen, bei der Community auch Text, Bilder und Bearbeitungszeit */
function gwf_case_state(string $src, string $ref, ?string $rows = null): string {
    $x = "$src:$ref|" . ($rows ?? (gwf_case_rows($src, $ref)["$src:$ref"] ?? ''));
    if ($src === 'comm') { require_once __DIR__ . '/nexuscomm.php'; $x .= '|' . gwf_fingerprint('comm', $ref) . ':' . (int)(nc_post_row((int)$ref)['edited'] ?? 0); }
    return hash('sha256', $x);
}
/** Entscheidung aus der Karte ($stand = mitgeschickte Prüfsumme, null = interner Aufruf ohne Karte): nur über das, was dort stand */
function gwf_case_unchanged(string $src, string $ref, ?string $stand): void {
    if ($stand !== null && !hash_equals(gwf_case_state($src, $ref), $stand)) throw new GwfError('Seit dem Öffnen hat sich etwas geändert – bitte erst ansehen.', 409);
}

/**
 * Daten der Karte → ['open' => je Beitrag eine Gruppe (dringende zuerst), 'hidden' => zuletzt dauerhaft ausgeblendete, 'blocked' => Meldesperren,
 * 'locked' => gesperrte Freigaben, 'other' => Zähler anderer Stellen]. Wer gemeldet hat, ist nicht enthalten (Meldesperren nur mit
 * undurchsichtigem Schlüssel). 'own' = geht die betrachtende Person selbst an: ohne Notizen, entscheiden nur andere.
 */
function gwf_mod_data(?array $me): array {
    gwf_mod_need($me);
    gwf_deps(); gwf_schema();
    $db = site_db(); $groups = [];
    $states = gwf_case_rows();   // vor Meldungen und Inhalten gelesen: ändert sich danach etwas, passt die Prüfsumme nicht mehr
    // Fälle, die die betrachtende Person selbst betreffen, gibt es für sie nicht (außer Besitzerin/RootAdmin)
    $mine = []; $own = function (string $src, string $ref) use ($me, &$mine): bool { return $mine["$src:$ref"] ??= gwf_mod_own($me, $src, $ref); };
    $self = roles_is_owner($me) ? [] : gwf_person_uids((int)$me['id']);
    foreach ($db->query("SELECT * FROM gwf_reports WHERE status = 'open' ORDER BY CASE WHEN by_blocked = 1 THEN 1 WHEN urgent = 1 OR reason = 'minor' THEN 0 ELSE 2 END, id LIMIT 500")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = $r['src'] . ':' . $r['ref'];
        if ($own((string)$r['src'], (string)$r['ref'])) continue;
        $groups[$k] ??= ['evidence' => gwf_evidence_row((string)$r['src'], (string)$r['ref']), 'id' => (int)$r['id'], 'src' => (string)$r['src'], 'ref' => (string)$r['ref'], 'author_uid' => 0, 'created' => (int)$r['created'], 'last' => 0, 'urgent' => false, 'blocked' => false, 'own' => gwf_mod_own($me, (string)$r['src'], (string)$r['ref']), 'reports' => []];
        $groups[$k]['last'] = max($groups[$k]['last'], (int)$r['id']);
        if ((int)$r['author_uid'] > 0) $groups[$k]['author_uid'] = (int)$r['author_uid'];
        if ((int)$r['by_blocked']) $groups[$k]['blocked'] = true;
        elseif (in_array($r['reason'], GWF_REPORT_INSTANT, true) || (int)$r['urgent']) $groups[$k]['urgent'] = true;
        $d = $db->prepare("SELECT COUNT(*) FROM gwf_reports WHERE reporter_uid = ? AND result = 'wieder' AND reporter_uid > 0"); $d->execute([(int)$r['reporter_uid']]);
        $groups[$k]['reports'][] = ['id' => (int)$r['id'], 'reason' => (string)$r['reason'], 'note' => $groups[$k]['own'] ? '' : (string)$r['note'], 'created' => (int)$r['created'], 'by_blocked' => (int)$r['by_blocked'] === 1, 'more' => (int)$r['more'] === 1,
            'dismissed' => (int)$d->fetchColumn(), 'can_block' => !$groups[$k]['own'] && (int)$r['reporter_uid'] > 0 && !gwf_reporter_blocked((int)$r['reporter_uid'])];
        $d->closeCursor();
    }
    $open = array_values($groups);
    foreach ($open as &$g) $g['overdue'] = gwf_overdue($g['src'], $g['ref']);
    unset($g);
    $rank = fn(array $g) => $g['overdue'] ? -1 : ($g['urgent'] ? 0 : ($g['blocked'] ? 1 : 2));
    usort($open, fn($a, $b) => ($rank($a) <=> $rank($b)) ?: ($a['id'] <=> $b['id']));
    foreach ($open as &$g) $g['stand'] = gwf_case_state($g['src'], $g['ref'], $states[$g['src'] . ':' . $g['ref']] ?? '');
    unset($g);
    foreach ($open as &$g) {   // „minderjährig“: Inhalt erst auf ausdrückliches Öffnen (gwf_mod_open)
        $g['minor'] = $g['evidence'] || ($g['blocked'] && $g['src'] !== 'box');
        $g['post'] = $g['minor'] ? ['exists' => !(int)($g['evidence']['gone_at'] ?? 0), 'status' => '', 'text' => '', 'user' => '', 'media' => [], 'edited' => $g['src'] === 'comm' ? gwf_comm_edited((int)$g['ref']) : 0, 'link' => ''] : gwf_mod_post($g['src'], $g['ref'], $me);
        $g['may_show'] = gwf_mod_may_show($me, $g['src']);
    }
    unset($g);
    $authority = [];
    foreach ($db->query('SELECT e.self_deleted, e.src, e.ref, e.authority_at, e.case_no, e.sealed_at, e.sealed_lost, e.gone_at, (SELECT MIN(r.id) FROM gwf_reports r WHERE r.src = e.src AND r.ref = e.ref) AS rid FROM gwf_evidence e WHERE e.authority_at > 0 ORDER BY e.authority_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) as $x)
        if (!$own((string)$x['src'], (string)$x['ref'])) $authority[] = ['self_deleted' => (int)$x['self_deleted'] === 1, 'id' => (int)$x['rid'], 'src' => (string)$x['src'], 'at' => (int)$x['authority_at'], 'case' => (string)$x['case_no'], 'sealed' => gwf_sealed((string)$x['src'], (string)$x['ref'], (int)$x['sealed_at'], (int)$x['sealed_lost'] === 1), 'sealed_at' => (int)$x['sealed_at'], 'gone' => (int)$x['gone_at'] > 0, 'own' => gwf_mod_own($me, (string)$x['src'], (string)$x['ref'])];
    $hidden = []; $seen = [];
    foreach ($db->query("SELECT id, src, ref, author_uid, resolved, result FROM gwf_reports WHERE status = 'done' ORDER BY resolved DESC, id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = $r['src'] . ':' . $r['ref'];
        if (isset($seen[$k]) || isset($groups[$k]) || $own((string)$r['src'], (string)$r['ref'])) continue;
        $seen[$k] = true;
        if (in_array($r['result'], ['ausgeblendet', 'entzogen'], true) && count($hidden) < 20) $hidden[] = ['id' => (int)$r['id'], 'src' => (string)$r['src'], 'ref' => (string)$r['ref'], 'resolved' => (int)$r['resolved'], 'result' => (string)$r['result'], 'stand' => gwf_case_state((string)$r['src'], (string)$r['ref'], $states[$k] ?? ''), 'own' => !gwf_mod_may_show($me, (string)$r['src'])];
    }
    $blocked = [];
    foreach ($db->query('SELECT user_id, at FROM gwf_report_block ORDER BY at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) as $r) if (!in_array((int)$r['user_id'], $self, true)) $blocked[] = ['key' => gwf_block_key((int)$r['user_id']), 'at' => (int)$r['at']];
    $locked = array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'n' => (int)$r['n'], 'at' => (int)$r['at']],
        $db->query('SELECT user_id, COUNT(*) AS n, MAX(at) AS at FROM gwf_strike GROUP BY user_id HAVING COUNT(*) >= ' . GWF_STRIKES . ' ORDER BY at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC));
    $locked = array_values(array_filter($locked, fn($l) => !in_array($l['user_id'], $self, true)));
    $pending = count(array_filter($db->query("SELECT src, ref FROM gwf_jobs WHERE act = 'release'")->fetchAll(PDO::FETCH_ASSOC), fn($j) => !$own((string)$j['src'], (string)$j['ref'])));
    return ['pending' => $pending, 'open' => $open, 'hidden' => $hidden, 'blocked' => $blocked, 'locked' => $locked, 'authority' => $authority, 'other' => gwf_other_urgent($me)];
}
/** Zeit der letzten Bearbeitung eines Community-Beitrags (ohne Inhalt) */
function gwf_comm_edited(int $id): int { require_once __DIR__ . '/nexuscomm.php'; return (int)(nc_post_row($id)['edited'] ?? 0); }
/** undurchsichtiger Schlüssel einer Meldesperre – die Konto-Nummer steht nie im HTML */
function gwf_block_key(int $uid): string { return substr(hash_hmac('sha256', 'gwf-block|' . $uid, crypto_key('csrf')), 0, 32); }

/** Inhalt eines „minderjährig“-Falls bewusst ansehen: jeder Aufruf steht im 18+-Protokoll → wie gwf_mod_post oder null */
function gwf_mod_open(?array $me, int $reportId): ?array {
    if (!gwf_mod_may($me)) return null;
    $r = gwf_report_row($reportId);
    if (!$r || gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) return null;
    gwf_log('Inhalt angesehen', $reportId, $me);
    return gwf_mod_post((string)$r['src'], (string)$r['ref'], $me);
}

/** Freigabe der Urheber:in für diese Quelle zurücknehmen */
function gwf_revoke_share(int $uid, string $src): void {
    gwf_deps(); gwf_schema();
    if ($src === 'strip') { strip_schema(); site_db()->prepare('DELETE FROM strip_optin WHERE user_id = ?')->execute([$uid]); }
    else site_db()->prepare('DELETE FROM gwf_share WHERE user_id = ? AND src = ?')->execute([$uid, $src]);
    gwf_share_log($uid, $src, 'aus');
}

/** Quelle löschen – nur Community (GhostStrip löscht man in dessen Verwaltung) */
function gwf_delete_source(array $me, int $postId): void {
    require_once __DIR__ . '/nexuscomm.php';
    $m18 = nc_mod18_session();
    $who = ['vrc_id' => 'web', '_mod' => true, '_nsfw' => $m18, '_mod18' => $m18];
    $p = nc_post_row($postId);
    if (!$p || $p['status'] === 'deleted') return;
    try { nc_delete($who, $postId); } catch (NcError $e) { throw new GwfError($e->getMessage(), 403); }
    nc_db()->prepare("UPDATE comm_reports SET status = 'done', resolver = 'web', result = 'delete' WHERE post_id = ? AND status = 'open'")->execute([$postId]);
}

/**
 * Entscheidung zu allen offenen Meldungen eines Beitrags ($reportId = eine davon): 'show' wieder zeigen · 'hide' dauerhaft ausblenden ·
 * 'revoke' Freigabe entziehen (und ausblenden) · 'delete' an der Quelle löschen (nur Community). Bei schon dauerhaft Ausgeblendetem geht nur 'show'.
 * Eigene Beiträge und eigene Meldungen entscheidet jemand anderes (außer Besitzerin/RootAdmin). $seen = Nummer der letzten angezeigten Meldung:
 * kam seitdem eine neue dazu, wird nicht ungesehen „wieder gezeigt“.
 * $stand = Prüfsumme der Karte (gwf_case_state): nötig für 'show' und 'delete'.
 */
function gwf_decide(?array $me, int $reportId, string $do, int $seen = 0, ?string $stand = null): string {
    gwf_mod_need($me);
    if (!isset(GWF_DECISIONS[$do])) throw new GwfError('Unbekannte Aktion.', 400);
    $r = gwf_report_row($reportId);
    if ($r && gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) { gwf_log('eigener Fall verweigert', $reportId, $me); $r = null; }   // für sie wie nicht vorhanden
    if (!$r || ($r['status'] !== 'open' && !($do === 'show' && in_array($r['result'], ['ausgeblendet', 'entzogen'], true)))) throw new GwfError('Meldung nicht gefunden oder schon entschieden.', 404);
    $src = (string)$r['src']; $ref = (string)$r['ref'];
    $st = site_db()->prepare('SELECT MAX(author_uid) FROM gwf_reports WHERE src = ? AND ref = ?'); $st->execute([$src, $ref]);
    $author = (int)$st->fetchColumn(); $st->closeCursor();
    if ($do === 'show' && !gwf_mod_may_show($me, $src)) throw new GwfError('Wieder zeigen kann das nur, wer den Inhalt selbst ansehen darf.', 403);
    if ($do === 'show' && $seen > 0) {
        $st = site_db()->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = ? AND ref = ? AND status = 'open' AND id > ?"); $st->execute([$src, $ref, $seen]);
        $new = (int)$st->fetchColumn(); $st->closeCursor();
        if ($new) throw new GwfError('Zu diesem Beitrag kam gerade eine neue Meldung – bitte erst ansehen und dann entscheiden.', 409);
    }
    // Ausblenden und Entziehen scheitern nie an einer alten Karte (sonst hielte ständiges Bearbeiten den Beitrag sichtbar); freigeben und löschen schon
    if (in_array($do, ['show', 'delete'], true)) gwf_case_unchanged($src, $ref, $stand);
    $stale = $stand !== null && !hash_equals(gwf_case_state($src, $ref), $stand);
    if ($do === 'delete' && $src !== 'comm') throw new GwfError('Diese Quelle wird in ihrer eigenen Verwaltung gelöscht.', 400);
    $ev = gwf_evidence_row($src, $ref);
    if ($ev && (int)$ev['authority_at'] && in_array($do, ['show', 'delete'], true)) throw new GwfError('Behörde verständigt: zuerst die Löschung wieder freigeben.', 409);
    if ($do === 'revoke' && $author <= 0) throw new GwfError('Zu diesem Beitrag gibt es kein Konto mehr.', 404);
    if ($do === 'show') {
        if ($ev) {   // falscher Alarm: die Regel für „minderjährig“ endet, ausstehende Löschung entfällt
            site_db()->prepare('DELETE FROM gwf_evidence WHERE src = ? AND ref = ?')->execute([$src, $ref]);
            if ($src === 'strip') gwf_trigger_strip();
        }
        // freigegeben: spätere Meldungen blenden den unveränderten Beitrag nicht noch einmal aus
        // GhostSocials: dort ist der Beitrag noch verborgen – der Wert wird erst nach der Freigabe geholt (gwf_released_social)
        $fp = $src === 'social' ? '' : gwf_fingerprint($src, $ref);
        if ($fp !== '') {
            site_db()->prepare('DELETE FROM gwf_released WHERE src = ? AND ref = ?')->execute([$src, $ref]);
            site_db()->prepare('INSERT INTO gwf_released (src, ref, fp, at) VALUES (?, ?, ?, ?)')->execute([$src, $ref, $fp, gwf_now()]);
        }
        gwf_unhide($src, $ref);
        if ($src === 'comm') gwf_comm_restore((int)$ref);
        gwf_reports_undo($src, $ref, (int)$me['id']);
    } else {
        gwf_hide($src, $ref, 'mod', $author, (int)$me['id']);   // zuerst: auch die Bilder sind damit gesperrt
        if ($do === 'delete') {
            // offener Verdacht: für alle weg, Original erst nach der Frist, der Fall bleibt offen (sofort vernichten nur über gwf_destroy_now)
            if (gwf_comm_suspect((int)$ref)) {
                gwf_delete_source($me, (int)$ref);
                gwf_log('für alle gelöscht, Original bleibt aufbewahrt', $reportId, $me);
                return (int)(gwf_evidence_row('comm', $ref)['due'] ?? 0) ? 'Für alle gelöscht. Das Original wird erst nach der Frist endgültig gelöscht, der Fall bleibt offen.'
                    : 'Für alle gelöscht. Das Original bleibt aufbewahrt, der Fall bleibt offen – der Verdacht ist noch nicht bestätigt.';
            }
            gwf_delete_source($me, (int)$ref); gwf_evidence_gone('comm', $ref);
        }
        if ($src === 'strip') gwf_trigger_strip();
        if ($do === 'revoke') {
            $st = site_db()->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = ? AND ref = ? AND status = 'open' AND reason IN ('" . implode("','", GWF_REPORT_INSTANT) . "')"); $st->execute([$src, $ref]);
            $grave = (int)$st->fetchColumn(); $st->closeCursor();
            if ($grave) site_db()->prepare('INSERT OR IGNORE INTO gwf_strike (src, ref, user_id, at) VALUES (?, ?, ?, ?)')->execute([$src, $ref, $author, gwf_now()]);
            gwf_revoke_share($author, $src);
        }
        if ($src === 'comm' && $do !== 'delete') {
            gwf_comm_status((int)$ref, GWF_NOTE_FINAL);
            nc_db()->prepare("UPDATE comm_reports SET status = 'done', resolver = 'web', result = 'hide' WHERE post_id = ? AND status = 'open'")->execute([(int)$ref]);
        }
    }
    // ohne bestätigten Verdacht wird nichts gelöscht und der Fall bleibt offen (tägliche Erinnerung), bis bestätigt oder freigegeben ist
    if (in_array($do, ['hide', 'revoke'], true) && in_array($src, ['comm', 'social', 'strip'], true) && gwf_confirmable(gwf_evidence_row($src, $ref))) {
        $st = site_db()->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = ? AND ref = ? AND status = 'open' AND reason = 'minor' AND by_blocked = 0"); $st->execute([$src, $ref]);
        $open = (int)$st->fetchColumn(); $st->closeCursor();
        if ($open) {
            gwf_log('ausgeblendet, Verdacht noch nicht entschieden', $reportId, $me);
            return 'Ausgeblendet. Der Verdacht ist noch nicht entschieden: „Verdacht bestätigen“ oder „Wieder zeigen“.';
        }
    }
    if ($src === 'box') { require_once __DIR__ . '/medien_box.php'; mbx_decided($ref, $do, (int)$me['id']); }
    // ausgeblendet aus einer alten Karte: eine „minderjährig“-Meldung, die womöglich niemand gesehen hat, wird nicht mit geschlossen
    if ($stale && in_array($do, ['hide', 'revoke'], true)) {
        $st = site_db()->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = ? AND ref = ? AND status = 'open' AND reason = 'minor'"); $st->execute([$src, $ref]);
        $open = (int)$st->fetchColumn(); $st->closeCursor();
        if ($open) {
            gwf_log('ausgeblendet, Fall bleibt offen (Stand geändert)', $reportId, $me);
            return 'Ausgeblendet. Seit dem Öffnen kam etwas dazu – der Fall bleibt offen, bitte erst ansehen.';
        }
    }
    gwf_reports_close($src, $ref, GWF_DECISIONS[$do], (int)$me['id']);
    gwf_log(['show' => 'wieder gezeigt', 'hide' => 'dauerhaft ausgeblendet', 'revoke' => 'Freigabe entzogen', 'delete' => 'an der Quelle gelöscht'][$do], $reportId, $me);
    if ($do === 'show' && $src === 'social') {
        $msg = gwf_peer_release($ref);
        gwf_released_social($ref, (int)$me['id']);
        return $msg;
    }
    if ($do === 'show' && $src === 'comm' && (nc_post_row((int)$ref)['status'] ?? '') === 'hidden') return 'Hier wieder frei – in der Community hat ihn eine andere Stelle ausgeblendet.';
    if ($do === 'revoke' && gwf_share_locked($author)) return 'Freigabe entzogen und ausgeblendet. Neu freigeben kann die Person erst, wenn die 18+-Moderation es erlaubt.';
    return ['show' => 'Wird wieder gezeigt.', 'hide' => 'Dauerhaft ausgeblendet.', 'revoke' => 'Freigabe entzogen und ausgeblendet.', 'delete' => 'Gelöscht.'][$do];
}
/**
 * Zurückgehaltenes bzw. noch sichtbares Community-Original bei Verdacht „minderjährig“ sofort vernichten, obwohl die Behörde noch nicht verständigt
 * ist – nur mit der ausdrücklichen Rückfrage (GWF_DESTROY_CONFIRM, vom Server verlangt). Es bleibt nur die Prüfsumme.
 */
function gwf_destroy_now(?array $me, int $reportId, string $confirm, ?string $stand = null): string {
    gwf_mod_need($me);
    $r = gwf_report_row($reportId);
    if ($r && gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) { gwf_log('eigener Fall verweigert', $reportId, $me); $r = null; }
    if (!$r || $r['src'] !== 'comm') throw new GwfError('Meldung nicht gefunden.', 404);
    $id = (int)$r['ref'];
    $ev = gwf_evidence_row('comm', (string)$id);
    if ($ev && (int)$ev['authority_at']) throw new GwfError('Behörde verständigt: zuerst die Löschung wieder freigeben.', 409);
    if (!gwf_comm_suspect($id, $ev)) throw new GwfError('Hier gibt es nichts zu vernichten.', 409);
    if ($confirm !== GWF_DESTROY_CONFIRM) throw new GwfError(GWF_DESTROY_TEXT . ' Bitte die Rückfrage bestätigen.', 400);
    gwf_case_unchanged('comm', (string)$id, $stand);
    $author = gwf_comm_author_uid($id);
    gwf_hide('comm', (string)$id, 'mod', $author, (int)$me['id']);
    if (!$ev) gwf_minor_register('comm', (string)$id, $author);   // Prüfsumme festhalten, solange es die Dateien noch gibt
    gwf_delete_source($me, $id);
    gwf_comm_destroy($id);
    gwf_evidence_gone('comm', (string)$id);
    nc_db()->prepare("UPDATE comm_reports SET status = 'done', resolver = 'web', result = 'delete' WHERE post_id = ? AND status = 'open'")->execute([$id]);
    gwf_reports_close('comm', (string)$id, GWF_DECISIONS['delete'], (int)$me['id']);
    gwf_log('Original sofort vernichtet, Behörde nicht verständigt', $reportId, $me);
    return 'Das Original ist vernichtet. Es bleibt nur die Prüfsumme.';
}
/** Sperre „neu freigeben“ aufheben (nie für sich selbst, außer Besitzerin/RootAdmin) – die Person gibt danach selbst frei, der Zähler beginnt neu */
function gwf_share_unlock(?array $me, int $uid): string {
    gwf_mod_need($me); gwf_schema();
    $ids = gwf_person_uids($uid);
    if (in_array((int)$me['id'], $ids, true) && !roles_is_owner($me)) throw new GwfError('Keine solche Sperre.', 404);
    $st = site_db()->prepare('DELETE FROM gwf_strike WHERE user_id IN (' . implode(',', $ids) . ')'); $st->execute();
    if ($st->rowCount() < 1) throw new GwfError('Keine solche Sperre.', 404);
    gwf_log('Freigeben wieder erlaubt', 0, $me);
    return 'Die Person kann wieder selbst freigeben.';
}

/** Melden sperren (Person aus Meldung $reportId, ohne sie zu nennen): ihre Meldungen blenden nichts mehr aus und lösen keinen Hinweis aus */
function gwf_reporter_block(?array $me, int $reportId): string {
    gwf_mod_need($me);
    $r = gwf_report_row($reportId);
    if (!$r || (int)$r['reporter_uid'] <= 0 || gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) throw new GwfError('Meldung nicht gefunden.', 404);
    site_db()->prepare('INSERT OR IGNORE INTO gwf_report_block (user_id, by_id, at) VALUES (?, ?, ?)')->execute([(int)$r['reporter_uid'], (int)$me['id'], gwf_now()]);
    gwf_log('Melde-Sperre gesetzt', $reportId, $me);
    return 'Meldungen dieser Person blenden nichts mehr sofort aus.';
}
function gwf_reporter_unblock(?array $me, string $key): string {
    gwf_mod_need($me); gwf_schema();
    $uid = 0; $self = roles_is_owner($me) ? [] : gwf_person_uids((int)$me['id']);
    foreach (site_db()->query('SELECT user_id FROM gwf_report_block')->fetchAll(PDO::FETCH_COLUMN) as $x) if (hash_equals(gwf_block_key((int)$x), $key) && !in_array((int)$x, $self, true)) $uid = (int)$x;
    $st = site_db()->prepare('DELETE FROM gwf_report_block WHERE user_id = ?'); $st->execute([$uid]);
    if ($st->rowCount() < 1) throw new GwfError('Keine solche Sperre.', 404);
    gwf_log('Melde-Sperre aufgehoben', 0, $me);
    return 'Sperre aufgehoben.';
}

/** Bild eines gemeldeten Beitrags zum Ansehen (nur Bilder genau dieses Beitrags, nur solange die Meldung offen ist, je Abruf geprüft und protokolliert) → [Typ, Inhalt] oder null */
function gwf_mod_media(?array $me, int $reportId, string $mediaId): ?array {
    if (!gwf_mod_may($me)) return null;
    try {
        $r = gwf_report_row($reportId);
        if (!$r || $r['status'] !== 'open' || gwf_mod_own($me, (string)$r['src'], (string)$r['ref'])) return null;
        if ($r['src'] === 'strip' && gwf_evidence_row('strip', (string)$r['ref'])) return null;
        $post = gwf_mod_post((string)$r['src'], (string)$r['ref'], $me);
        if (!in_array($mediaId, $post['media'], true)) return null;
        if ($r['src'] === 'box') {   // nur wer die Quelle selbst sehen darf
            require_once __DIR__ . '/medien_box_bild.php';
            $img = mbx_mod_bytes($me, (string)$r['ref']);
            if ($img) gwf_log('Bild angesehen', $reportId, $me);
            return $img;
        }
        if ($r['src'] === 'comm') {
            $m = nc_media_row($mediaId);
            if (!$m || gwf_comm_media_retained($mediaId) || !preg_match('/^[0-9a-f]{24}$/D', $mediaId) || !isset(NC_MIMES[$m['mime']])) return null;
            $path = nc_dir() . '/' . $m['id'] . '.bin'; $mime = (string)$m['mime'];
        } else {
            $file = strip_media_file(strip_index()['posts'], $mediaId) ?? strip_held_media(strip_held_posts(), $mediaId);
            if (!$file) return null;
            $path = $file['path']; $mime = $file['mime'];
        }
        $bin = @file_get_contents($path);
        if (!is_string($bin) || $bin === '') return null;
        gwf_log('Bild angesehen', $reportId, $me);
        return [$mime, $bin];
    } catch (Throwable $e) { error_log('gwfeed: Bild zur Meldung – ' . get_class($e)); return null; }
}
