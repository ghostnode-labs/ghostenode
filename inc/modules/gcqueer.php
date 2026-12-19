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
 * Schema nur additiv und idempotent (wie clubs/adult): neue Tabellen + clubs.safe_space, club_events.pride, comm_reports.prio.
 */
require_once __DIR__ . '/nexuscomm.php';

const GQ_CONSENT_VER = '1';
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
    if (setting('gcq_schema', '0') === '1') return;
    $db = nc_db();
    if (function_exists('cl_schema')) cl_schema();   // clubs + club_events müssen vor dem ALTER existieren
    $db->exec("
        CREATE TABLE IF NOT EXISTS gc_queer (vrc_id TEXT PRIMARY KEY, pronouns TEXT NOT NULL DEFAULT '', identity TEXT NOT NULL DEFAULT '',
            vis_pronouns TEXT NOT NULL DEFAULT 'private', vis_identity TEXT NOT NULL DEFAULT 'private', consent_at INTEGER NOT NULL DEFAULT 0,
            consent_ver TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS gc_queer_log (id INTEGER PRIMARY KEY AUTOINCREMENT, vrc_id TEXT NOT NULL, action TEXT NOT NULL, ver TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_gc_queer_log ON gc_queer_log(vrc_id);
    ");
    foreach ([['clubs', 'safe_space'], ['club_events', 'pride'], ['comm_reports', 'prio']] as [$t, $c]) {
        try { if (!in_array($c, db_columns($db, $t), true)) $db->exec("ALTER TABLE $t ADD COLUMN $c INTEGER NOT NULL DEFAULT 0"); } catch (Throwable $e) { /* gibt es schon */ }
    }
    set_setting('gcq_schema', '1');
}

function gq_clean(string $s, int $n): string { return nc_cut(preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', '', $s) ?? '', $n); }
function gq_vis(string $v): string { return isset(GQ_VIS[$v]) ? $v : 'private'; }
function gq_row(string $id): ?array { $st = gq_db()->prepare('SELECT * FROM gc_queer WHERE vrc_id = ?'); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
function gq_log(string $id, string $action): void { gq_db()->prepare('INSERT INTO gc_queer_log (vrc_id, action, ver, at) VALUES (?, ?, ?, ?)')->execute([$id, $action, GQ_CONSENT_VER, time()]); }

/** Eigene Angaben + Einwilligungsstand (für das Formular) */
function gq_own(array $who): array {
    $r = gq_row((string)$who['vrc_id']);
    return ['consent' => (bool)$r, 'consent_at' => (int)($r['consent_at'] ?? 0), 'pronouns' => (string)($r['pronouns'] ?? ''), 'identity' => (string)($r['identity'] ?? ''),
        'vis_pronouns' => gq_vis((string)($r['vis_pronouns'] ?? '')), 'vis_identity' => gq_vis((string)($r['vis_identity'] ?? '')),
        'consent_text' => GQ_CONSENT_TEXT, 'hints' => GQ_PRONOUN_HINTS, 'visibility' => GQ_VIS];
}
/** Einwilligung erteilen (legt leere Zeile an, privat) oder widerrufen (löscht Angaben sofort) */
function gq_consent(array $who, bool $on): array {
    $id = (string)$who['vrc_id']; $db = gq_db();
    $has = gq_row($id) !== null;
    if ($on && !$has) {
        $db->prepare("INSERT INTO gc_queer (vrc_id, pronouns, identity, vis_pronouns, vis_identity, consent_at, consent_ver, updated) VALUES (?, '', '', 'private', 'private', ?, ?, ?)")->execute([$id, time(), GQ_CONSENT_VER, time()]);
        gq_log($id, 'grant');
    } elseif (!$on && $has) {
        $db->prepare('DELETE FROM gc_queer WHERE vrc_id = ?')->execute([$id]);
        gq_log($id, 'revoke');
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
    if (!$r || gq_blocked_either($me, $target)) return $out;
    $friend = null;
    foreach (['pronouns' => 'vis_pronouns', 'identity' => 'vis_identity'] as $f => $v) {
        $vis = gq_vis((string)$r[$v]);
        if ($vis === 'members' || ($vis === 'friends' && ($friend ??= gq_friends($me, $target)))) $out[$f] = (string)$r[$f];
    }
    return $out;
}

/** Kennungen eines Kontos: GhostID + (falls verbunden) VRChat-ID */
function gq_ids(int $uid): array {
    $ids = ['gn_' . $uid];
    try { $st = nc_db()->prepare('SELECT vrc_id FROM accounts WHERE user_id = ?'); $st->execute([$uid]); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) if ($v !== '') $ids[] = strtolower((string)$v); } catch (Throwable $e) { /* ohne VRChat-Modul */ }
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
