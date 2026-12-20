<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Clubs und Events „im Fediverse“ (Etappe R7, Vertrag: ghostsozials docs/PLAN.md §8 club.* und docs/clubs-r7.md).
 *
 * Clubs und Events bleiben in der Webseite (Verwaltung, Mitglieder, Rechte). GhostSocials veröffentlicht sie über je ein Dienstkonto
 * (Entscheidung A: `club_<adresse>`, Typ Service) – hier nur die ausgehende Seite:
 *   club.list    GhostSocials fragt: öffentliche, gelistete Clubs mit eingeschaltetem „im Fediverse“ (optional ein Club, Seiten à ≤ 100)
 *   club.events  GhostSocials fragt: kommende / gerade abgesagte öffentliche Events eines solchen Clubs
 *   club.sync    die Webseite sagt (Warteschlange sozapi_outbox): Club oder seine Events haben sich geändert → GhostSocials holt den Stand ab
 * Der Stand wird immer ABGEHOLT (signierte Antwort), nie aus dem club.sync-Körper übernommen: dieser trägt nur {club, op}.
 *
 * Nie ausgegeben: Mitgliederlisten, Mitgliederzahl, Anmeldungen (RSVP), Regeln, Einlass-Fragen, Beiträge/Galerie des Clubs, Planungs-Board,
 * Events „nur Mitglieder“, nichts aus 18+-Clubs (clubs.adult = 1 → nie, auch nicht als „entfernt“ mit Namen), nichts aus nicht gelisteten Clubs.
 * Der Club-Besitz („im Fediverse“) schaltet die Club-Leitung (Besitzer:in, Seiten-Moderation) selbst; 18+-Clubs können es nie einschalten.
 * Speicherung: additive Spalte clubs.fediverse + Tabelle club_fedi (was GhostSocials schon weiß), idempotent beim ersten Zugriff (SQLite + MySQL).
 */
require_once __DIR__ . '/sozapi.php';

const CFD_LIST_MAX = 100;
const CFD_EVENTS_MAX = 30;
const CFD_EVENT_AHEAD = 120 * 86400;
const CFD_EVENT_TAIL = 86400;       // beendete / abgesagte Events bleiben einen Tag sichtbar (damit GhostSocials die Absage mitbekommt)
const CFD_ACTIONS = ['create', 'update', 'event_save', 'event_cancel'];

function cfd_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('clubs_fedi_schema', '0') === '1') return;
    $db = cl_db();   // legt clubs inkl. adult/safe_space an (cl_db ruft cfd_schema() wieder auf – $done verhindert die Schleife)
    try { if (!in_array('fediverse', db_columns($db, 'clubs'), true)) $db->exec('ALTER TABLE clubs ADD COLUMN fediverse INTEGER NOT NULL DEFAULT 0'); } catch (Throwable $e) { /* gibt es schon */ }
    $db->exec('CREATE TABLE IF NOT EXISTS club_fedi (club_id INTEGER PRIMARY KEY, sent INTEGER NOT NULL DEFAULT 0, ts INTEGER NOT NULL DEFAULT 0)');
    set_setting('clubs_fedi_schema', '1');
}

/**
 * Adresse der Webseite (Einstellung site_url → GN_SITE_URL → aus der Anfrage); nie mit abschließendem Schrägstrich.
 * GhostSocials ruft sozapi.php oft über 127.0.0.1 auf – der Host-Kopf ist dann keine öffentliche Adresse; GhostSocials nimmt nur
 * https-Links auf den eigenen Webseiten-Host an (sonst wird der Club nicht veröffentlicht, aber auch nicht entfernt).
 */
function cfd_base(): string {
    foreach ([(string)setting('site_url', ''), (string)getenv('GN_SITE_URL')] as $s) {
        $s = rtrim(trim($s), '/');
        if (preg_match('#^https://[\w.\-]+(:\d+)?$#', $s)) return $s;
    }
    return rtrim(acc_base_url(), '/');
}
function cfd_text(string $s, int $max): string { return sozapi_clean_text($s, $max); }

/** Club darf nach außen: aktiv, gelistet, kein 18+-Club, „im Fediverse“ an. Reine Zeilenprüfung (SELECT * FROM clubs). */
function cfd_eligible(array $c): bool {
    return ($c['status'] ?? '') === 'active' && !empty($c['listed']) && empty($c['adult']) && !empty($c['fediverse']);
}
function cfd_club_row(int $id): ?array {
    cfd_schema();
    $st = nc_db()->prepare('SELECT * FROM clubs WHERE id = ?'); $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Ausgabe eines Clubs: nur öffentliche Felder */
function cfd_club_out(array $c): array {
    $banner = (string)$c['banner'];
    $img = preg_match('#^https://[^\s<>"\']{8,400}$#', $banner) ? $banner : '';
    return ['club' => (int)$c['id'], 'slug' => (string)$c['slug'], 'name' => cfd_text((string)$c['name'], 60), 'descr' => cfd_text((string)$c['descr'], 400),
        'lang' => (string)$c['lang'], 'topic' => (string)$c['topic'], 'url' => cfd_base() . '/nexus.php?club=' . rawurlencode((string)$c['slug']),
        'avatar' => $img, 'banner' => $img, 'created' => (int)$c['created']];
}

/** club.list: {club?: int, after?: int, limit?: 1..100} → {clubs:[…], next:int|null} */
function cfd_list(array $in): array {
    cfd_schema();
    $db = nc_db();
    $one = $in['club'] ?? null;
    if ($one !== null && (!is_int($one) || $one <= 0)) throw new SozapiError('bad_club');
    $after = $in['after'] ?? 0;
    if (!is_int($after) || $after < 0) throw new SozapiError('bad_after');
    $limit = $in['limit'] ?? CFD_LIST_MAX;
    if (!is_int($limit) || $limit < 1) throw new SozapiError('bad_limit');
    $limit = min($limit, CFD_LIST_MAX);
    $sql = "SELECT * FROM clubs WHERE status = 'active' AND listed = 1 AND adult = 0 AND fediverse = 1 AND id > ?";
    $args = [$after];
    if ($one !== null) { $sql .= ' AND id = ?'; $args[] = $one; }
    $st = $db->prepare($sql . ' ORDER BY id LIMIT ' . ($limit + 1)); $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $out = [];
    foreach ($rows as $r) if (cfd_eligible($r)) $out[] = cfd_club_out($r);
    return ['clubs' => $out, 'next' => $more && $rows ? (int)end($rows)['id'] : null];
}

/** club.events: {club: int} → {eligible: bool, events:[…]}; nicht berechtigter Club → eligible false, keine Events (kein Fehler, GhostSocials räumt auf) */
function cfd_events(array $in): array {
    cfd_schema();
    $id = $in['club'] ?? null;
    if (!is_int($id) || $id <= 0) throw new SozapiError('bad_club');
    $c = cfd_club_row($id);
    if (!$c || !cfd_eligible($c)) return ['eligible' => false, 'events' => []];
    $now = time();
    $st = nc_db()->prepare("SELECT * FROM club_events WHERE club_id = ? AND members_only = 0 AND status IN ('active','cancelled') AND ends >= ? AND starts <= ? ORDER BY starts, id LIMIT " . CFD_EVENTS_MAX);
    $st->execute([$id, $now - CFD_EVENT_TAIL, $now + CFD_EVENT_AHEAD]);
    $base = cfd_base();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $out[] = ['event' => (int)$e['id'], 'title' => cfd_text((string)$e['title'], 80), 'descr' => cfd_text((string)$e['descr'], 500), 'starts' => (int)$e['starts'], 'ends' => (int)$e['ends'],
            'place' => cfd_text((string)$e['place'], 160), 'status' => $e['status'] === 'cancelled' ? 'cancelled' : 'active',
            'url' => $base . '/nexus.php?club=' . rawurlencode((string)$c['slug']) . '&event=' . (int)$e['id']];
    }
    return ['eligible' => true, 'events' => $out];
}

// ---------------------------------------------------------------- Haken in cl_action (inc/modules/clubs.php)

/** vor der Aktion: „im Fediverse“ nur durch die Club-Leitung und nie für 18+-Clubs / nicht gelistete Clubs */
function cfd_before(array $who, string $a, array $in): void {
    if (!in_array($a, ['create', 'update'], true) || !array_key_exists('fediverse', $in)) return;
    $want = !empty($in['fediverse']) && $in['fediverse'] !== '0' && $in['fediverse'] !== 'false';
    $c = $a === 'update' ? cl_get((string)($in['club'] ?? '')) : null;
    if ($c && (string)($c['fediverse'] ?? '0') === ($want ? '1' : '0')) return;   // keine Änderung
    if ($c && !in_array(cl_role($c, $who), ['owner', 'site_mod'], true)) throw new NcError('„Im Fediverse“ ändert nur die Club-Besitzerin bzw. der Club-Besitzer.');
    if (!$want) return;
    $adult = array_key_exists('adult', $in) ? (!empty($in['adult']) && $in['adult'] !== '0') : !empty($c['adult']);
    if ($adult) throw new NcError('18+-Clubs erscheinen nie im Fediverse.');
    $listed = array_key_exists('listed', $in) ? (!empty($in['listed']) && $in['listed'] !== '0') : ($c ? !empty($c['listed']) : true);
    if (!$listed) throw new NcError('Nur im Verzeichnis gelistete Clubs können im Fediverse erscheinen.');
}
/** nach der Aktion: Schalter speichern, GhostSocials benachrichtigen. Wirft nie. */
function cfd_after(array $who, string $a, array $in, array &$res): void {
    if (!in_array($a, CFD_ACTIONS, true)) return;
    try {
        cfd_schema();
        $id = 0;
        if ($a === 'event_cancel') $id = (int)(cl_event_row((int)($in['id'] ?? 0))['club_id'] ?? 0);
        elseif (isset($res['club']['id'])) $id = (int)$res['club']['id'];
        else { $c = cl_get((string)($in['club'] ?? '')); $id = (int)$c['id']; }
        if ($id <= 0) return;
        if (in_array($a, ['create', 'update'], true) && array_key_exists('fediverse', $in)) {
            $want = !empty($in['fediverse']) && $in['fediverse'] !== '0' && $in['fediverse'] !== 'false' ? 1 : 0;
            nc_db()->prepare('UPDATE clubs SET fediverse = ? WHERE id = ?')->execute([$want, $id]);
            if (isset($res['club']) && is_array($res['club'])) $res['club']['fediverse'] = (bool)$want;   // die Antwort der Aktion wurde vor dem Speichern gebaut
        }
        cfd_notify($id);
    } catch (Throwable $e) { error_log('clubfedi: ' . get_class($e) . ' ' . substr(preg_replace('/[^\x20-\x7e]/', '?', $e->getMessage()) ?? '', 0, 160)); }
}
/**
 * GhostSocials sagen, dass sich ein Club geändert hat: berechtigt → upsert; nicht (mehr) berechtigt und GhostSocials kennt ihn → remove.
 * Ohne eingerichtete Schnittstelle passiert nichts (und es wird nichts als „gesendet“ vermerkt). Wirft nie.
 */
function cfd_notify(int $id): bool {
    try {
        cfd_schema();
        if (!sozapi_enabled()) return false;
        $c = cfd_club_row($id);
        if (!$c) return false;
        $db = nc_db();
        $st = $db->prepare('SELECT sent FROM club_fedi WHERE club_id = ?'); $st->execute([$id]);
        $sent = $st->fetchColumn(); $st->closeCursor();
        if (cfd_eligible($c)) $op = 'upsert';
        elseif ($sent !== false && (int)$sent === 1) $op = 'remove';
        else return false;
        if (!sozapi_enqueue('club.sync', ['club' => $id, 'op' => $op], 'club:' . $id . ':' . $op)) return false;
        $db->prepare('DELETE FROM club_fedi WHERE club_id = ?')->execute([$id]);
        $db->prepare('INSERT INTO club_fedi (club_id, sent, ts) VALUES (?, ?, ?)')->execute([$id, $op === 'upsert' ? 1 : 0, time()]);
        return true;
    } catch (Throwable $e) { error_log('clubfedi: notify – ' . get_class($e)); return false; }
}
