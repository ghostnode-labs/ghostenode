<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * GhostCommunity · Furry (Plan: docs/ghostcommunity-plan.md, Nachtrag Furry und LGBTQIA+) – jugendfrei, nie 18+.
 *
 *  • Fursona im Community-Profil: dieselben Daten wie im Furry Hub (Tabelle sonas der Furry-Hub-Datenbank, inc/modules/furhub.php) –
 *    keine doppelte Haltung. Neu (additiv, Furry-Hub-Migration 6): sonas.cvis = Sichtbarkeit in GhostCommunity (private | friends | all,
 *    Vorgabe im Formular private, in der Tabelle NULL = nie gewählt: der Furry Hub verhält sich dann wie bisher; private/friends blenden die Fursona auch dort für Fremde aus, fh_sona_visible) und sonas.ref_drop = Kennung des Ref-Sheet-Bilds bei GhostDrop (inc/modules/upload.php, nur eigene Uploads, nur SFW).
 *    Farben = die ersten drei Farbfelder der Fursona (look.main, look.second, look.markC). Die Fursona im Hub bleibt, wie sie war.
 *  • Sichtbarkeit: private = nur ich · friends = gegenseitiges Folgen (wie „Freunde“ in GhostCommunity) · all = alle angemeldeten
 *    GhostCommunity-Nutzer. Blockieren wirkt in beide Richtungen, gesperrte oder gelöschte Konten verschwinden.
 *  • Suche (Art, Farbe, Name): nur angemeldet, nur Profile mit Sichtbarkeit „all“, ohne Blockierte/Gesperrte, ohne Pronomen und andere
 *    sensible Angaben, höchstens FY_SEARCH_MAX Treffer, Bremse je Konto und Minute (FY_SEARCH_PER_MIN).
 *  • Cons: der Furry Hub kennt nur Links zu Cons (keine Termine); Termine kommen aus Club-Events mit Tag „Con“ (club_events.con,
 *    inc/modules/clubs.php) – die Links der Hub-Kategorien mit „Con“ erscheinen zusätzlich als Verweise.
 * Eigene Umsetzung; Barq (barq.app) nur als Idee für Fursona-Suche und Con-Kalender.
 */
require_once __DIR__ . '/furhub.php';
require_once __DIR__ . '/ghostid.php';

class FyError extends GidError {}
class FyDenied extends RuntimeException {}

const FY_VIS = ['private' => 'Nur ich', 'friends' => 'Freunde (gegenseitiges Folgen)', 'all' => 'Alle angemeldeten Nutzer'];
const FY_REF_MAX = 5 * 1048576;        // Ref-Sheet: höchstens 5 MB (GhostDrop selbst: Einstellung „Dateigröße“)
const FY_REF_TYPES = ['png', 'jpg', 'webp', 'gif'];
const FY_SEARCH_PER_MIN = 20;          // Suchen je Konto und Minute
const FY_SEARCH_MAX = 30;              // Treffer je Suche
const FY_SEARCH_SCAN = 600;            // so viele „all“-Zeilen werden je Suche höchstens gelesen
const FY_COLOR_WORDS = ['rot', 'orange', 'gelb', 'gruen', 'tuerkis', 'blau', 'lila', 'pink', 'braun', 'schwarz', 'weiss', 'grau'];
const FY_COLOR_ALIASES = [
    'red' => 'rot', 'rotbraun' => 'braun', 'yellow' => 'gelb', 'blond' => 'gelb', 'gold' => 'gelb', 'green' => 'gruen', 'grün' => 'gruen', 'cyan' => 'tuerkis',
    'türkis' => 'tuerkis', 'turquoise' => 'tuerkis', 'teal' => 'tuerkis', 'blue' => 'blau', 'purple' => 'lila', 'violett' => 'lila', 'violet' => 'lila',
    'rosa' => 'pink', 'magenta' => 'pink', 'brown' => 'braun', 'black' => 'schwarz', 'white' => 'weiss', 'weiß' => 'weiss', 'grey' => 'grau', 'gray' => 'grau', 'silber' => 'grau',
];

/** Spalten cvis und ref_drop gibt es erst nach der Furry-Hub-Migration 6 (fh_migrate läuft in db_get('furhub')) */
function fy_db(): PDO { return fh_db(); }

// ---------------------------------------------------------------- Farben

/** „#rrggbb“ → Farbwort (FY_COLOR_WORDS) nach Helligkeit, Sättigung und Farbton */
function fy_color_word(string $hex): string {
    if (!preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m)) return '';
    [$r, $g, $b] = [hexdec($m[1]) / 255, hexdec($m[2]) / 255, hexdec($m[3]) / 255];
    $mx = max($r, $g, $b); $mn = min($r, $g, $b); $l = ($mx + $mn) / 2; $d = $mx - $mn;
    if ($l < 0.12) return 'schwarz';
    if ($l > 0.92) return 'weiss';
    $s = $d == 0.0 ? 0.0 : $d / (1 - abs(2 * $l - 1));
    if ($s < 0.14) return 'grau';
    if ($mx === $r) $h = fmod((($g - $b) / $d), 6.0);
    elseif ($mx === $g) $h = (($b - $r) / $d) + 2;
    else $h = (($r - $g) / $d) + 4;
    $h = fmod($h * 60 + 360, 360);
    if ($h >= 12 && $h < 45 && $l < 0.42) return 'braun';
    if ($h < 12 || $h >= 345) return $l < 0.2 && $s < 0.5 ? 'braun' : 'rot';
    if ($h < 45) return 'orange';
    if ($h < 70) return 'gelb';
    if ($h < 165) return 'gruen';
    if ($h < 200) return 'tuerkis';
    if ($h < 255) return 'blau';
    if ($h < 290) return 'lila';
    return 'pink';
}
/** Suchwort oder „#rrggbb“ → Farbwort ('' = keine Farbe) */
function fy_color_query(string $q): string {
    $q = mb_strtolower(trim($q));
    if ($q === '') return '';
    if (preg_match('/^#?([0-9a-f]{6})$/', $q, $m)) return fy_color_word('#' . $m[1]);
    $q = FY_COLOR_ALIASES[$q] ?? $q;
    return in_array($q, FY_COLOR_WORDS, true) ? $q : '';
}
/** Die drei Farbfelder einer Fursona (nur gültige Werte) */
function fy_colors(array $look): array {
    $out = [];
    foreach (['main', 'second', 'markC'] as $k) {
        $v = (string)($look[$k] ?? '');
        $out[] = preg_match('/^#[0-9a-f]{6}$/i', $v) ? strtolower($v) : '';
    }
    return $out;
}

// ---------------------------------------------------------------- Lesen

function fy_vis_ok(string $v): string { return isset(FY_VIS[$v]) ? $v : 'private'; }
function fy_row(int $uid): ?array {
    $st = fy_db()->prepare('SELECT * FROM sonas WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}
/** Adresse des Ref-Sheets bei GhostDrop ('' = keins, gesperrt/gelöscht oder Dienst nicht eingerichtet) */
function fy_ref_url(string $dropId): string {
    if ($dropId === '') return '';
    try {
        require_once __DIR__ . '/upload.php';
        if (!upl_configured()) return '';
        $r = upl_row($dropId);
        if (!$r || (string)$r['status'] !== 'active') return '';
        return (string)upl_links($r)['direct'];
    } catch (Throwable $e) { return ''; }
}
/** Eigene Fursona zum Bearbeiten (null = noch keine) */
function fy_own(int $uid): ?array {
    $r = fy_row($uid);
    if (!$r) return null;
    $look = json_decode((string)$r['look'], true) ?: [];
    return ['name' => (string)$r['name'], 'species' => (string)$r['species'], 'bio' => (string)$r['bio'], 'colors' => fy_colors($look),
        'vis' => fy_vis_ok((string)($r['cvis'] ?? 'private')), 'ref' => fy_ref_url((string)($r['ref_drop'] ?? '')), 'has_ref' => (string)($r['ref_drop'] ?? '') !== '',
        'updated' => (int)$r['updated']];
}

/** Gegenseitiges Folgen zwischen zwei Community-Kennungen (= „Freunde“, wie gid_friends) */
function fy_mutual(string $a, string $b): bool {
    $a = strtolower($a); $b = strtolower($b);
    if ($a === '' || $b === '' || $a === $b) return false;
    $st = nc_db()->prepare('SELECT COUNT(*) FROM comm_follows WHERE (vrc_id = ? AND target = ?) OR (vrc_id = ? AND target = ?)');
    $st->execute([$a, $b, $b, $a]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n >= 2;
}
/** Konto-Nummer einer Community-Kennung (gn_<Nr> oder verknüpfte VRChat-ID, nur wenn eindeutig und wirklich so verbunden), 0 = unbekannt */
function fy_uid_of_cid(string $cid): int {
    $cid = strtolower(trim($cid));
    $u = gid_uid_of($cid);
    if ($u > 0) return $u;
    if (!nx_uid_ok($cid)) return 0;
    try {
        $users = vrc_users_for($cid);
        if (count($users) !== 1) return 0;
        $uid = (int)$users[0];
        return gid_ident($uid)[0] === $cid ? $uid : 0;
    } catch (Throwable $e) { return 0; }
}
/**
 * Konto aktiv, kein Dienst-Konto, nicht gesperrt: Community-Bann, Community-/Server-Sperre oder Auszeit, GhostNode-Bann (bans.php) an
 * irgendeiner Kennung der Person (gid_person_sanctioned). Entscheidung Lead 2026-12-19: Fursonas gesperrter Personen sind für andere
 * unsichtbar (Suche und Ansicht). Prüfung nicht möglich → unsichtbar (fail closed).
 */
function fy_account_ok(int $uid, string $cid): bool {
    $st = site_db()->prepare('SELECT active FROM users WHERE id = ?');
    $st->execute([$uid]);
    $a = $st->fetchColumn(); $st->closeCursor();
    if ($a === false || (int)$a !== 1) return false;
    if (function_exists('acc18_service_flag') && acc18_service_flag($uid)) return false;
    try { return !gid_person_sanctioned($cid); } catch (Throwable $e) { return false; }
}

/** Anzeigeform für andere: nie Pronomen, Ref-Link, Eigenschaften oder Galerie – nur Name, Art, Farben, Kurztext, Ref-Sheet */
function fy_public(array $r, string $cid, string $owner, bool $full): array {
    $look = json_decode((string)$r['look'], true) ?: [];
    $cols = fy_colors($look);
    return ['id' => $cid, 'owner' => $owner, 'name' => (string)$r['name'], 'species' => (string)$r['species'], 'colors' => array_values(array_filter($cols)),
        'words' => array_values(array_unique(array_filter(array_map('fy_color_word', $cols)))),
        'bio' => $full ? (string)$r['bio'] : mb_substr((string)$r['bio'], 0, 140),
        'ref' => $full ? fy_ref_url((string)($r['ref_drop'] ?? '')) : '', 'vis' => fy_vis_ok((string)($r['cvis'] ?? 'private'))];
}

/** Fursona einer anderen (oder der eigenen) Person im Profil: null, wenn es sie nicht gibt oder du sie nicht sehen darfst – ohne Unterschied nach außen */
function fy_profile(array $who, string $cid): ?array {
    $cid = strtolower($cid);
    $me = strtolower((string)$who['vrc_id']);
    $uid = fy_uid_of_cid($cid);
    if ($uid <= 0) return null;
    $r = fy_row($uid);
    if (!$r) return null;
    $mine = $cid === $me;
    $names = fh_user_names();
    if (!isset($names[$uid])) return null;
    if (!$mine) {
        if (gid_blocked_either($me, $cid) || !fy_account_ok($uid, $cid)) return null;
        $v = fy_vis_ok((string)($r['cvis'] ?? 'private'));
        if ($v === 'private' || ($v === 'friends' && !fy_mutual($me, $cid))) return null;
    }
    return fy_public($r, $cid, (string)$names[$uid]['name'], true);
}

// ---------------------------------------------------------------- Speichern

function fy_save(array $user, array $in): array {
    $uid = (int)$user['id'];
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 40);
    if ($name === '') throw new FyError('Deine Fursona braucht einen Namen.');
    $species = mb_substr(trim((string)($in['species'] ?? '')), 0, 40);
    $bio = mb_substr(trim((string)($in['bio'] ?? '')), 0, 500);
    $vis = fy_vis_ok((string)($in['vis'] ?? 'private'));
    $new = [];
    $c = $in['colors'] ?? [];
    if (!is_array($c)) $c = [];
    foreach (['main' => 0, 'second' => 1, 'markC' => 2] as $k => $i) {
        $v = strtolower(trim((string)($c[$i] ?? '')));
        if ($v !== '' && !preg_match('/^#[0-9a-f]{6}$/', $v)) throw new FyError('Farben bitte als #rrggbb angeben.');
        if ($v !== '') $new[$k] = $v;
    }
    $row = fy_row($uid);
    if (!$row) {
        fh_sona_save($uid, ['name' => $name, 'species' => $species, 'bio' => $bio, 'look' => $new]);   // gleiche Prüfungen/Defaults wie im Furry Hub
    } else {
        $look = fh_clean_look(array_merge(json_decode((string)$row['look'], true) ?: [], $new), $uid);
        fy_db()->prepare('UPDATE sonas SET name = ?, species = ?, bio = ?, look = ?, updated = ? WHERE user_id = ?')
            ->execute([$name, $species, $bio, json_encode($look), time(), $uid]);
    }
    fy_db()->prepare('UPDATE sonas SET cvis = ? WHERE user_id = ?')->execute([$vis, $uid]);
    return fy_own($uid) ?? [];
}

/** Sichtbarkeit allein ändern (z. B. wieder auf „nur ich“) */
function fy_set_vis(int $uid, string $vis): void {
    if (!fy_row($uid)) throw new FyError('Du hast noch keine Fursona.');
    fy_db()->prepare('UPDATE sonas SET cvis = ? WHERE user_id = ?')->execute([fy_vis_ok($vis), $uid]);
}

// ---------------------------------------------------------------- Ref-Sheet über GhostDrop

/**
 * Ref-Sheet speichern (Bytes). Prüft Fursona vorhanden, „nur jugendfrei“ bestätigt, Größe ≤ FY_REF_MAX und Art (PNG/JPEG/WebP/GIF an den
 * ersten Bytes); alles Weitere (Neu-Kodieren, Kontingent, Sperren, Bremse, Protokoll) macht GhostDrop (upl_store). Das alte Bild wird gelöscht.
 */
function fy_ref_store(array $user, string $bytes, string $name, string $ip, bool $sfw): array {
    require_once __DIR__ . '/upload.php';
    $uid = (int)$user['id'];
    $row = fy_row($uid);
    if (!$row) throw new FyError('Lege zuerst deine Fursona an.');
    if (!$sfw) throw new FyError('Bitte bestätige, dass das Bild jugendfrei ist.');
    if ($bytes === '' ) throw new FyError('Keine Datei ausgewählt.');
    if (strlen($bytes) > FY_REF_MAX) throw new FyError('Das Ref-Sheet ist zu groß (höchstens 5 MB).');
    if (!in_array(upl_sniff($bytes), FY_REF_TYPES, true)) throw new FyError('Nur PNG, JPEG, WebP oder GIF.');
    try { $r = upl_store($user, $bytes, $name, 'never', $ip); }
    catch (UplError $e) { throw new FyError($e->getMessage()); }
    $old = (string)($row['ref_drop'] ?? '');
    fy_db()->prepare('UPDATE sonas SET ref_drop = ?, updated = ? WHERE user_id = ?')->execute([(string)$r['row']['id'], time(), $uid]);
    if ($old !== '' && $old !== (string)$r['row']['id']) { try { upl_delete_own($user, $old); } catch (Throwable $e) { /* war schon weg */ } }
    return ['ref' => (string)$r['links']['direct'], 'msg' => 'Ref-Sheet gespeichert.'];
}
/** Ref-Sheet aus $_FILES */
function fy_ref_upload(array $user, array $file, string $ip, bool $sfw): array {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new FyError('Das Ref-Sheet ist zu groß (höchstens 5 MB).');
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) throw new FyError('Upload fehlgeschlagen.');
    if ((int)@filesize((string)$file['tmp_name']) > FY_REF_MAX) throw new FyError('Das Ref-Sheet ist zu groß (höchstens 5 MB).');
    $bytes = (string)file_get_contents((string)$file['tmp_name'], false, null, 0, FY_REF_MAX + 1);
    return fy_ref_store($user, $bytes, (string)($file['name'] ?? ''), $ip, $sfw);
}
function fy_ref_remove(array $user): array {
    require_once __DIR__ . '/upload.php';
    $uid = (int)$user['id'];
    $row = fy_row($uid);
    $old = (string)($row['ref_drop'] ?? '');
    if ($old === '') return ['msg' => 'Es ist kein Ref-Sheet gespeichert.'];
    fy_db()->prepare("UPDATE sonas SET ref_drop = '' WHERE user_id = ?")->execute([$uid]);
    try { upl_delete_own($user, $old); } catch (Throwable $e) { /* war schon weg */ }
    return ['msg' => 'Ref-Sheet entfernt.'];
}

// ---------------------------------------------------------------- Löschen / Export (DSGVO)

/** Fursona-Daten der GhostCommunity-Seite einer Person löschen: Sichtbarkeitswahl zurücksetzen (NULL) und Ref-Sheet entfernen (die Hub-Fursona bleibt) */
function fy_forget(array $user): void {
    $uid = (int)$user['id'];
    if (!fy_row($uid)) return;
    fy_ref_remove($user);
    fy_db()->prepare('UPDATE sonas SET cvis = NULL WHERE user_id = ?')->execute([$uid]);   // zurück auf „nie gewählt“ (Hub wie vorher)
}

/**
 * Kontolöschung (aufgerufen aus gid_forget_user): Ref-Sheet bei GhostDrop löschen (gesperrte Dateien bleiben wie sonst in der Quarantäne),
 * Fursona-Zeile und Likes des Furry Hubs entfernen. Mehrfach aufrufbar; Fehler im Furry Hub (nie benutzt) sind egal.
 */
function fy_forget_account(int $uid): void {
    if ($uid <= 0 || !fh_db_present()) return;
    $row = fy_row($uid);
    if (!$row) return;
    $old = (string)($row['ref_drop'] ?? '');
    if ($old !== '') {
        try { require_once __DIR__ . '/upload.php'; upl_delete_own(['id' => $uid, 'username' => 'Kontolöschung'], $old); } catch (Throwable $e) { /* schon weg, gesperrt oder Dienst aus – upl_delete_user räumt den Rest */ }
    }
    fy_db()->prepare('DELETE FROM sona_likes WHERE sona_user = ?')->execute([$uid]);
    fy_db()->prepare('DELETE FROM sonas WHERE user_id = ?')->execute([$uid]);
}

// ---------------------------------------------------------------- Suche

/**
 * Fursona-Suche: nach Name/Art (Text q, species) und Farbe (Wort oder #rrggbb). Nur angemeldet (gid_who), nur cvis = 'all', ohne Blockierte
 * (beide Richtungen), ohne gesperrte/gelöschte Konten, ohne dich selbst. Bremse je Konto: FY_SEARCH_PER_MIN pro Minute.
 */
function fy_search(array $who, array $in): array {
    $uid = (int)($who['_gid'] ?? 0);
    if ($uid <= 0) throw new FyError('Bitte anmelden.');
    if (nw_rate_over('fysearch|' . $uid, FY_SEARCH_PER_MIN)) throw new FyError('Zu viele Suchen – bitte kurz warten.');
    $q = mb_substr(trim((string)($in['q'] ?? '')), 0, 40);
    $sp = mb_substr(trim((string)($in['species'] ?? '')), 0, 40);
    $colRaw = mb_substr(trim((string)($in['color'] ?? '')), 0, 20);
    $col = fy_color_query($colRaw);
    if ($colRaw !== '' && $col === '') throw new FyError('Farbe: ein Wort wie „rot“, „blau“, „grau“ oder #rrggbb.');
    $like = fn(string $s) => '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';   // Fluchtzeichen „!“ (Backslash wäre in MySQL-Zeichenketten selbst ein Fluchtzeichen)
    $sql = "SELECT * FROM sonas WHERE cvis = 'all' AND user_id <> ?";
    $args = [$uid];
    if ($q !== '') { $sql .= " AND (name LIKE ? ESCAPE '!' OR species LIKE ? ESCAPE '!')"; $args[] = $like($q); $args[] = $like($q); }
    if ($sp !== '') { $sql .= " AND species LIKE ? ESCAPE '!'"; $args[] = $like($sp); }
    $st = fy_db()->prepare($sql . ' ORDER BY updated DESC LIMIT ' . FY_SEARCH_SCAN);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $me = strtolower((string)$who['vrc_id']);
    $bl = gid_block_set($me);
    $names = fh_user_names();
    $out = [];
    foreach ($rows as $r) {
        if (count($out) >= FY_SEARCH_MAX) break;
        $ou = (int)$r['user_id'];
        if (!isset($names[$ou])) continue;
        $pub = fy_public($r, '', (string)$names[$ou]['name'], false);
        if ($col !== '' && !in_array($col, $pub['words'], true)) continue;
        try { $cid = gid_ident($ou)[0]; } catch (Throwable $e) { continue; }
        if (isset($bl[strtolower($cid)]) || !fy_account_ok($ou, $cid)) continue;
        $pub['id'] = $cid;
        $out[] = $pub;
    }
    return ['items' => $out, 'max' => FY_SEARCH_MAX, 'words' => FY_COLOR_WORDS];
}

// ---------------------------------------------------------------- Cons

/** Kommende Con-Termine (Club-Events mit Tag „Con“) im Community-Kalender */
function fy_cons(array $who, int $days = 180): array {
    require_once __DIR__ . '/clubs.php';
    return cl_calendar($who, ['days' => $days, 'con' => '1'])['items'];
}
/** Verweise aus dem Furry Hub (Kategorien mit „Con“ im Namen, ohne 18+) – nur Titel und https-Adresse, keine Termine */
function fy_con_links(): array {
    $cats = [];
    try { if (!defined('FURHUB_EMBED')) define('FURHUB_EMBED', true); $cats = (function () { return include __DIR__ . '/../../furry.php'; })(); } catch (Throwable $e) { $cats = []; }
    $out = [];
    foreach (is_array($cats) ? $cats : [] as $cat => $links) {
        if (!preg_match('/\bCons?\b|Conventions|Furcons/iu', (string)$cat) || preg_match('/nsfw|18\+|adult/i', (string)$cat)) continue;
        foreach ((array)$links as $l) {
            if (!empty($l['nsfw']) || safe_url((string)($l['url'] ?? '')) === '#') continue;
            $out[] = ['title' => mb_substr((string)($l['title'] ?? ''), 0, 80), 'url' => (string)$l['url'], 'icon' => (string)($l['icon'] ?? '🎪'), 'cat' => (string)$cat];
            if (count($out) >= 40) return $out;
        }
    }
    return $out;
}
/** Furry-Clubs (Thema „furry“, gelistet, nie 18+) */
function fy_clubs(array $who): array {
    require_once __DIR__ . '/clubs.php';
    return cl_list($who, ['topic' => 'furry'])['items'];
}

// ---------------------------------------------------------------- Aktionen für GhostCommunity (gid_action)

function fy_action(array $who, string $act, array $in, array $user): array {
    $user['id'] = (int)$who['_gid'];
    switch ($act) {
        case 'fursona': {
            $id = nx_cid_norm((string)($in['id'] ?? ''));
            if ($id === '' || $id === strtolower((string)$who['vrc_id'])) return ['fursona' => fy_own($user['id']), 'vis' => FY_VIS];
            return ['fursona' => fy_profile($who, $id)];
        }
        case 'fursona_save': return ['fursona' => fy_save($user, $in), 'msg' => 'Fursona gespeichert.'];
        case 'fursona_vis': fy_set_vis($user['id'], (string)($in['vis'] ?? '')); return ['fursona' => fy_own($user['id']), 'msg' => 'Sichtbarkeit gespeichert.'];
        case 'fursona_search': return fy_search($who, $in);
        case 'fursona_ref_remove': return fy_ref_remove($user);
        case 'furry_cons': return ['items' => fy_cons($who), 'links' => fy_con_links()];
        case 'furry_clubs': return ['items' => fy_clubs($who)];
    }
    throw new FyError('Unbekannte Aktion.');
}
