<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity, LGBTQIA+ (docs/ghostcommunity-plan.md, Nachtrag 2026-12-18): freiwillige Profilfelder, Safe-Space-/Pride-Schema, Melde-Vorrang.
 *
 * Profilfelder (Pronomen, Identität/Orientierung): NIE Pflicht. Weil Angaben zu Identität/Orientierung besondere Daten nach Art. 9 DSGVO sind,
 * lässt sich NICHTS speichern, bevor die Person ausdrücklich eingewilligt hat (gq_consent, protokolliert in gc_queer_log: nur Zeit/Fassung/Art,
 * nie Inhalt). Widerruf löscht die Angaben sofort. Sichtbarkeit je Feld: private (nur ich) · friends (gegenseitiges Folgen) · members
 * (alle Angemeldeten mit Recht community.use). Die Angaben liegen bewusst in EIGENEN Tabellen und NICHT in comm_profiles/nc_profile():
 * damit tauchen sie weder in Suche, Feed, öffentlichen Profilen (u.php, ActivityPub), siteapi/webapi/MCP noch in Bot-Ausgaben auf.
 * Fremde bekommen sie nur über gq_view() (Aktion queer_view der angemeldeten Community). Export (me_export) enthält sie, Kontolöschung
 * (gid_forget_user) löscht sie samt Protokoll.
 * Schema nur additiv und idempotent (wie clubs/adult): neue Tabellen + clubs.safe_space, club_events.pride, club_events.nolog, comm_reports.prio.
 *
 * NIE FÖDERIEREN (Prüfung 2026-12-19): gc_queer/gc_queer_log und alles aus gq_*() gehören NIE in ActivityPub (ap.php, inc/modules/activitypub.php,
 * die GhostCommunity-Föderation), GhostNode-Föderation (fed.php, federation.php), siteapi/webapi/MCP, Bot, Suche, Feeds oder öffentliche Profile –
 * auch nicht mit Sichtbarkeit „alle Angemeldeten“: das heißt nur Angemeldete DIESER Webseite. Wer föderiert, liest ausschließlich
 * me_public()/comm_posts.ap. GQ_FEDERATE bleibt false; tools/tests/gcqueer_test.php hält beides fest (Quelltext-Liste + Konstante).
 */
require_once __DIR__ . '/nexuscomm.php';

const GQ_CONSENT_VER = '1';
const GQ_FEDERATE = false;   // nie ändern – siehe oben „NIE FÖDERIEREN“
const GQ_PRIO_PER_DAY = 5;   // Bremse: höchstens so viele offene Vorrang-Meldungen je Person in 24 h, darüber normale Reihenfolge
const GQ_VIS = ['private' => 'Nur ich', 'friends' => 'Freunde (gegenseitiges Folgen)', 'members' => 'Alle Angemeldeten'];
const GQ_PRONOUN_HINTS = ['sie/ihr', 'er/ihm', 'dey/denen', 'they/them', 'keine Pronomen – Namen benutzen', 'frag mich'];
const GQ_CONSENT_TEXT = 'Ich willige ausdrücklich ein, dass GhostNode meine freiwilligen Angaben zu Pronomen und Identität/Orientierung speichert. '
    . 'Das sind besondere Daten nach Art. 9 DSGVO. Ich bestimme je Feld, wer sie sieht (nur ich, Freunde, alle Angemeldeten). '
    . 'Sie erscheinen nie in Suche, öffentlichen Profilen, Schnittstellen, Föderation oder Bot-Ausgaben. '
    . 'Ich kann die Einwilligung jederzeit widerrufen – dann werden die Angaben sofort gelöscht – und sie sind in meinem Datenexport enthalten.';
const GQ_SAFE_NOTE = 'Safe Space: Hier gilt „Kein Hass, keine Abwertung, kein Outing“. Verstöße melden – mit Vorrang.';
const GQ_REPORT_HATE = 'hate_queer';
const GQ_REPORT_HATE_LABEL = 'Hass gegen queere oder Furry-Menschen';

function gq_db(): PDO { gq_schema(); return nc_db(); }
function gq_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('gcq_schema', '0') === '2') return;
    $db = nc_db();
    if (function_exists('cl_schema')) cl_schema();   // clubs + club_events müssen vor dem ALTER existieren
    $db->exec("
        CREATE TABLE IF NOT EXISTS gc_queer (vrc_id TEXT PRIMARY KEY, pronouns TEXT NOT NULL DEFAULT '', identity TEXT NOT NULL DEFAULT '',
            vis_pronouns TEXT NOT NULL DEFAULT 'private', vis_identity TEXT NOT NULL DEFAULT 'private', consent_at INTEGER NOT NULL DEFAULT 0,
            consent_ver TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS gc_queer_log (id INTEGER PRIMARY KEY AUTOINCREMENT, vrc_id TEXT NOT NULL, action TEXT NOT NULL, ver TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_gc_queer_log ON gc_queer_log(vrc_id);
    ");
    foreach ([['clubs', 'safe_space'], ['club_events', 'pride'], ['club_events', 'nolog'], ['comm_reports', 'prio']] as [$t, $c]) {
        try { if (!in_array($c, db_columns($db, $t), true)) $db->exec("ALTER TABLE $t ADD COLUMN $c INTEGER NOT NULL DEFAULT 0"); } catch (Throwable $e) { /* gibt es schon */ }
    }
    set_setting('gcq_schema', '2');
}

// ---------------------------------------------------------------- Sensible Events und Clubs: nie im Freundes-Log, nie im Gemeinsamen Netzwerk (Art. 9 DSGVO)

/**
 * Hinweise auf sensible Themen in Event-Titel/-Text und Club-Name/-Adresse/-Text: zweites Netz neben den Merkmalen „Safe Space“ und „Pride“, weil
 * Clubs sie vergessen können. Lieber ein Eintrag zu wenig. Erkennt nicht alles – entscheidend bleibt das Merkmal. Einzige Wortliste der Community.
 * „Politik“ fehlt bewusst: „Keine Politik“ steht in vielen Club-Texten.
 */
const GQ_SENSITIVE = '~queer|lgbt|lsbt|pride|\bcsd\b|\bgay|schwul|lesb|sapphic|\bbi\b|bisex|pansex|asexu|aromant|intersex|\binter\*|\btrans\b|trans[ *_-]?(gender|ident|sex|frau|mann|mädchen|masc|fem|person)|\benby\b|non[ -]?bin|nicht[ -]?bin|coming[ -]?out|regenbogen|rainbow(?! ?six)'
    . '|selbsthilfe|self[ -]?help|therap|depress|sui[zc]id|psychi|psychos|mental[ -]?health|neurodiver|behinder|disabilit|\bhiv\b|autis|\badh[sd]\b|addict|\bsucht(hilfe|beratung|kranke)|traumati|essstörung'
    . '|gottesdienst|\bgebet|bibel|islam|muslim|moschee|\bchrist(en|lich|ian|ians|ianity)|kirche|church|jüdisch|jewish|synagog|buddhis|\bpartei\b|gewerkschaft|[\x{1F3F3}\x{1F308}\x{26A7}]~iu';

/** Weist einer der Texte auf ein sensibles Thema hin? Nicht prüfbar (z. B. kaputtes UTF-8) → ja */
function gq_sensitive_text(string ...$t): bool { return preg_match(GQ_SENSITIVE, implode("\n", $t)) !== 0; }
/** Club mit sensiblem Bezug? $c = name, slug (Bindestriche zählen als Leerzeichen), descr, safe_space */
function gq_club_sensitive(array $c): bool {
    return !empty($c['safe_space']) || gq_sensitive_text((string)$c['name'], str_replace('-', ' ', (string)$c['slug']), (string)$c['descr']);
}
/** Darf dieses Event in ein Log? $e = Event mit club_name, club_descr, safe_space, adult, listed (GQ_LOG_COLS). Text nicht prüfbar → nein */
function gq_loggable(array $e): bool {
    return empty($e['nolog']) && empty($e['pride']) && empty($e['safe_space']) && empty($e['adult']) && !empty($e['listed'])
        && !gq_sensitive_text((string)$e['title'], (string)$e['descr'])
        && !gq_club_sensitive(['name' => $e['club_name'], 'slug' => $e['club_slug'] ?? '', 'descr' => $e['club_descr'], 'safe_space' => $e['safe_space']]);
}
/** Auswahl für gq_loggable(); $e und $c sind die Aliase in „FROM club_events e JOIN clubs c“ */
const GQ_LOG_COLS = 'e.id, e.title, e.descr, e.ends, e.pride, e.nolog, c.name AS club_name, c.slug AS club_slug, c.descr AS club_descr, c.safe_space, c.adult, c.listed';
/**
 * Merkt dauerhaft (club_events.nolog), welche Events eines Clubs nie in ein Log dürfen. clubs.php ruft das VOR und NACH jeder Änderung an Club oder
 * Event auf – so bleibt ein Event gesperrt, auch wenn „Safe Space“, „Pride“, 18+ oder ein eindeutiger Titel später verschwindet.
 * Nicht gelistet sperrt nur schon beendete Events (ein Club darf vor der Veröffentlichung planen).
 */
function gq_mark_events(int $clubId): void {
    $db = gq_db();
    $st = $db->prepare('SELECT ' . GQ_LOG_COLS . ' FROM club_events e JOIN clubs c ON c.id = e.club_id WHERE e.club_id = ? AND e.nolog = 0'); $st->execute([$clubId]);
    $up = $db->prepare('UPDATE club_events SET nolog = 1 WHERE id = ?');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) if (!gq_loggable(['listed' => (int)$e['ends'] >= time() ? 1 : $e['listed']] + $e)) $up->execute([(int)$e['id']]);
}

function gq_clean(string $s, int $n): string { return nc_cut(preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', '', $s) ?? '', $n); }
function gq_vis(string $v): string { return isset(GQ_VIS[$v]) ? $v : 'private'; }
function gq_row(string $id): ?array { $st = gq_db()->prepare('SELECT * FROM gc_queer WHERE vrc_id = ?'); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
function gq_log(string $id, string $action): void { gq_db()->prepare('INSERT INTO gc_queer_log (vrc_id, action, ver, at) VALUES (?, ?, ?, ?)')->execute([$id, $action, GQ_CONSENT_VER, time()]); }

/** Eigene Angaben + Einwilligungsstand (für das Formular). Liegen Angaben noch unter einer früheren Kennung derselben Person
 *  (z. B. VRChat getrennt → wieder gn_<Konto>), wandern sie zur aktuellen – sonst ließe sich die Einwilligung nicht mehr widerrufen. */
function gq_own(array $who): array {
    $id = (string)$who['vrc_id'];
    $r = gq_row($id);
    if (!$r && ($uid = (int)($who['_gid'] ?? 0)) > 0) {
        if (vo_active()) { foreach (gq_ids($uid) as $old) if ($r = gq_row($old)) break; }   // „Ansicht als Rolle“: alte Zeile nur lesen
        else { gq_adopt($uid, $id); $r = gq_row($id); }
    }
    return ['consent' => (bool)$r, 'consent_at' => (int)($r['consent_at'] ?? 0), 'pronouns' => (string)($r['pronouns'] ?? ''), 'identity' => (string)($r['identity'] ?? ''),
        'vis_pronouns' => gq_vis((string)($r['vis_pronouns'] ?? '')), 'vis_identity' => gq_vis((string)($r['vis_identity'] ?? '')),
        'consent_text' => GQ_CONSENT_TEXT, 'hints' => GQ_PRONOUN_HINTS, 'visibility' => GQ_VIS];
}
function gq_adopt(int $uid, string $cur): void {
    $db = gq_db();
    foreach (gq_ids($uid) as $old) {
        if ($old === $cur || !gq_row($old)) continue;
        $db->prepare('UPDATE gc_queer SET vrc_id = ? WHERE vrc_id = ?')->execute([$cur, $old]);
        $db->prepare('UPDATE gc_queer_log SET vrc_id = ? WHERE vrc_id = ?')->execute([$cur, $old]);
        return;
    }
}
/** Einwilligung erteilen (legt leere Zeile an, privat) oder widerrufen (löscht Angaben sofort – unter ALLEN Kennungen der Person) */
function gq_consent(array $who, bool $on): array {
    $id = (string)$who['vrc_id']; $db = gq_db();
    $has = gq_row($id) !== null;
    if ($on && !$has) {
        $st = $db->prepare("INSERT OR IGNORE INTO gc_queer (vrc_id, pronouns, identity, vis_pronouns, vis_identity, consent_at, consent_ver, updated) VALUES (?, '', '', 'private', 'private', ?, ?, ?)");
        $st->execute([$id, time(), GQ_CONSENT_VER, time()]);
        if ($st->rowCount()) gq_log($id, 'grant');
    } elseif (!$on) {
        $ids = ($uid = (int)($who['_gid'] ?? 0)) > 0 ? array_values(array_unique(array_merge([$id], gq_ids($uid)))) : [$id];
        $gone = 0;
        foreach ($ids as $x) { $st = $db->prepare('DELETE FROM gc_queer WHERE vrc_id = ?'); $st->execute([$x]); $gone += $st->rowCount(); }
        if ($gone || $has) gq_log($id, 'revoke');
    }
    return ['queer' => gq_own($who), 'msg' => $on ? 'Einwilligung gespeichert.' : 'Einwilligung widerrufen – deine Angaben sind gelöscht.'];
}
function gq_save(array $who, array $in): array {
    $id = (string)$who['vrc_id'];
    if (!gq_row($id)) throw new NcError('Bitte zuerst ausdrücklich einwilligen – vorher wird nichts gespeichert.');
    gq_db()->prepare('UPDATE gc_queer SET pronouns = ?, identity = ?, vis_pronouns = ?, vis_identity = ?, updated = ? WHERE vrc_id = ?')
        ->execute([gq_clean((string)($in['pronouns'] ?? ''), 40), gq_clean((string)($in['identity'] ?? ''), 60), gq_vis((string)($in['vis_pronouns'] ?? '')), gq_vis((string)($in['vis_identity'] ?? '')), time(), $id]);
    return ['queer' => gq_own($who), 'msg' => 'Gespeichert.'];
}
function gq_blocked_either(string $a, string $b): bool {
    $st = gq_db()->prepare('SELECT COUNT(*) FROM chat_blocks WHERE (owner = ? AND blocked = ?) OR (owner = ? AND blocked = ?)'); $st->execute([$a, $b, $b, $a]);
    return (int)$st->fetchColumn() > 0;
}
function gq_friends(string $a, string $b): bool {
    $st = gq_db()->prepare('SELECT COUNT(*) FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id WHERE f.vrc_id = ? AND f.target = ?'); $st->execute([$a, $b]);
    return (int)$st->fetchColumn() > 0;
}
/** Was darf der Betrachter von der Person sehen? Nur die freigegebenen, nicht leeren Felder – nie, dass es versteckte gibt. */
function gq_view(array $who, string $target): array {
    $me = (string)$who['vrc_id']; $target = nx_cid_norm($target);
    if ($target === '' || $target === $me) return ['target' => $me, 'pronouns' => (string)(gq_row($me)['pronouns'] ?? ''), 'identity' => (string)(gq_row($me)['identity'] ?? '')];
    $out = ['target' => $target, 'pronouns' => '', 'identity' => ''];
    $r = gq_row($target);
    if (!$r || gq_blocked_either($me, $target) || !gq_current_owner($target)) return $out;   // veraltete Kennung (VRChat getrennt, Konto inaktiv) → nichts
    if (gq_sanctioned($target)) return $out;   // Entscheidung Lead 2026-12-19: Angaben gesperrter/gebannter Personen sind für andere ausgeblendet (die eigenen bleiben)
    $friend = null;
    foreach (['pronouns' => 'vis_pronouns', 'identity' => 'vis_identity'] as $f => $v) {
        $vis = gq_vis((string)$r[$v]);
        if ($vis === 'members' || ($vis === 'friends' && ($friend ??= gq_friends($me, $target)))) $out[$f] = (string)$r[$f];
    }
    return $out;
}

/** Person gesperrt (Community-Bann, Sperre/Auszeit, GhostNode-Bann an irgendeiner ihrer Kennungen)? Prüfung nicht möglich → ja (nichts zeigen) */
function gq_sanctioned(string $id): bool {
    require_once __DIR__ . '/ghostid.php';
    try { return gid_person_sanctioned($id); } catch (Throwable $e) { error_log('gcqueer sanctioned: ' . get_class($e)); return true; }
}
/** Ist die Kennung gerade die Community-Kennung eines aktiven Kontos? (sonst: veraltete Zeile, z. B. nach dem Trennen von VRChat) */
function gq_current_owner(string $id): bool {
    require_once __DIR__ . '/ghostid.php';
    try {
        $uids = ($u = gid_uid_of($id)) > 0 ? [$u] : [];
        if (!$uids) {
            if (function_exists('vrc_users_for')) $uids = vrc_users_for($id);
            $st = nc_db()->prepare('SELECT DISTINCT gn_uid FROM nexus_devices WHERE vrc_id = ? AND gn_uid > 0'); $st->execute([$id]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $g) $uids[] = (int)$g;
        }
        foreach (array_unique($uids) as $u) {
            $a = site_db()->prepare('SELECT active FROM users WHERE id = ?'); $a->execute([(int)$u]); $act = $a->fetchColumn(); $a->closeCursor();
            if ($act !== false && (int)$act && gid_ident((int)$u)[0] === $id) return true;
        }
    } catch (Throwable $e) { error_log('gcqueer owner: ' . get_class($e)); }
    return false;   // im Zweifel nichts zeigen
}
/** Kennungen eines Kontos: GhostID + VRChat-IDs (jetzt verbunden, App-Geräte, zuletzt verbunden) – eine VRChat-ID nur, wenn kein ANDERES Konto daran hängt */
function gq_ids(int $uid): array {
    $ids = ['gn_' . $uid]; $cand = [];
    try {
        foreach (['SELECT vrc_id FROM accounts WHERE user_id = ?', 'SELECT DISTINCT vrc_id FROM nexus_devices WHERE gn_uid = ?'] as $sql) {
            try { $st = nc_db()->prepare($sql); $st->execute([$uid]); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) $cand[] = strtolower(trim((string)$v)); } catch (Throwable $e) { /* ohne VRChat-Modul */ }
        }
        $cand[] = strtolower(trim(setting('vrc_last_' . $uid)));
        foreach (array_unique($cand) as $v) {
            if ($v === '' || !nx_uid_ok($v)) continue;
            $others = function_exists('vrc_users_for') ? array_diff(vrc_users_for($v), [$uid]) : [];
            $st = nc_db()->prepare('SELECT COUNT(*) FROM nexus_devices WHERE vrc_id = ? AND gn_uid > 0 AND gn_uid <> ?'); $st->execute([$v, $uid]);
            if (!$others && !(int)$st->fetchColumn()) $ids[] = $v;
        }
    } catch (Throwable $e) { error_log('gcqueer ids: ' . get_class($e)); }
    return array_values(array_unique($ids));
}
function gq_export_user(int $uid): array {
    $out = ['data' => [], 'consent_log' => []];
    try {
        $db = gq_db();
        foreach (gq_ids($uid) as $id) {
            if ($r = gq_row($id)) $out['data'][] = $r;
            $st = $db->prepare('SELECT action, ver, at FROM gc_queer_log WHERE vrc_id = ? ORDER BY id'); $st->execute([$id]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) $out['consent_log'][] = $l;
        }
    } catch (Throwable $e) { error_log('gcqueer export: ' . $e->getMessage()); }
    return $out;
}
function gq_delete_user(int $uid): void {
    try {
        $db = gq_db();
        foreach (gq_ids($uid) as $id) { $db->prepare('DELETE FROM gc_queer WHERE vrc_id = ?')->execute([$id]); $db->prepare('DELETE FROM gc_queer_log WHERE vrc_id = ?')->execute([$id]); }
    } catch (Throwable $e) { error_log('gcqueer delete: ' . $e->getMessage()); }
}
/** Beim Zusammenführen GhostID → VRChat-ID: Zeile übertragen, sonst (Ziel hat schon eine) die der GhostID verwerfen */
function gq_merge(string $gn, string $vid): void {
    $db = gq_db();
    if (!gq_row($gn)) { $db->prepare('UPDATE gc_queer_log SET vrc_id = ? WHERE vrc_id = ?')->execute([$vid, $gn]); return; }
    if (!gq_row($vid)) $db->prepare('UPDATE gc_queer SET vrc_id = ? WHERE vrc_id = ?')->execute([$vid, $gn]);
    else $db->prepare('DELETE FROM gc_queer WHERE vrc_id = ?')->execute([$gn]);
    $db->prepare('UPDATE gc_queer_log SET vrc_id = ? WHERE vrc_id = ?')->execute([$vid, $gn]);
}
