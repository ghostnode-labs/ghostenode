<?php
/**
 * Nexus Community – Profile, Feed (SFW) und getrennter NSFW-Feed, Antworten, Reaktionen, Bilder, Melden, Moderation.
 *
 * Zugriff (alles serverseitig, jede Anfrage):
 *  - Konto-Token (nexusacct) ist Pflicht; gesperrte Konten kommen nicht rein, stummgeschaltete dürfen nicht posten.
 *  - NSFW (Beiträge, Antworten, Bilder, 18+-Profilteil) nur mit gültigem „Verified 18+“ UND eingeschaltetem NSFW (nx_nsfw_allowed).
 *    NSFW erscheint ausschließlich im eigenen NSFW-Feed (Entscheidung der Besitzerin) – nie in der normalen Timeline.
 *  - Moderatoren: NXK1-Schlüssel mit Recht „mod“ (oder Besitzerin), Schlüssel-ID = Konto-ID.
 *  - NSFW-Bilder werden erst nach Freigabe durch einen Moderator sichtbar (Vorab-Prüfung).
 * Tabellen im Modul „vrchat“ (Migration 11).
 */
require_once __DIR__ . '/nexusacct.php';

const NC_MAX_TEXT = 2000;
const NC_MINOR_LABEL = 'Verdacht auf Minderjährige';
const NC_HELD_TEXT = 'Der Beitrag ist wegen einer Meldung ausgeblendet – darüber entscheidet die Moderation der Zentrale.';
const NC_MAX_IMG = 5 * 1048576;
const NC_REACTIONS = ['❤️', '😂', '😮', '😢', '🔥', '👍', '🦊', '🐾'];
const NC_DRAFT_SECONDS = 2 * 86400;        // hochgeladenes Bild ohne Beitrag/Profil: so lange sieht es die Person selbst (und die Bild-Freigabe) und kann es verwenden
const NC_MEDIA_KEEP = 14 * 86400;          // Aufräumen: Dateien nicht mehr verwendeter Bilder frühestens so lange nach dem Sperren löschen
const NC_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

class NcError extends RuntimeException {}

function nc_db(): PDO { return db_get('vrchat'); }
function nc_dir(): string {
    $d = DATA_DIR . '/community';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    return $d;
}

// ---------- Wer fragt? ----------
/** Konto + optional Moderator-Schlüssel (NXK1 „mod“, gleiche ID) */
function nc_who(array $in): array {
    $a = nx_auth((string)($in['token'] ?? ''));
    $mod = false;
    if (!empty($in['key'])) { try { $k = nw_auth((string)$in['key']); $mod = $k['admin'] && in_array(strtolower((string)$a['vrc_id']), $k['uids'] ?? [$k['uid']], true); /* 3.4: auch Zweitkonten eines Multiaccount-Schlüssels */ } catch (Throwable $e) { $mod = false; } }
    $a['_mod'] = $mod;
    $a['_nsfw'] = nx_nsfw_allowed($a);
    $a['_mod18'] = $mod && nc_mod18_app($a);
    return $a;
}

// ---------- 🔞 in der Moderation: nur wirksame 18+-Moderatoren (adult_mod_ok) ----------
/**
 * Darf diese Anfrage 18+-Einträge moderieren? EINE Regel: adult_mod_ok (inc/modules/age18acc.php). Den Schalter „_mod18“ setzen nur die Einstiege
 * nc_who (App), nxweb_who (Webseite) und die Zentrale (nc_mod18_session) – fehlt er, gilt nein. Wer ihn nicht hat, bekommt 18+-Einträge weder
 * in Listen, Zählern, Bildern und Protokoll zu sehen noch wirken Aktionen darauf (Antwort wie „nicht gefunden“).
 */
function nc_mod18(array $who): bool { return !empty($who['_mod']) && ($who['_mod18'] ?? false) === true; }
/** Webseite: die Person der Sitzung (inkl. „Ansicht als Rolle“ → nein); $uid = muss genau dieses Konto sein */
function nc_mod18_session(int $uid = 0): bool {
    try {
        $u = function_exists('current_user') ? current_user() : null;
        if (!$u || ($uid > 0 && (int)$u['id'] !== $uid)) return false;
        require_once __DIR__ . '/age18acc.php';
        return adult_mod_ok($u);
    } catch (Throwable $e) { return false; }
}
/** App: das Webseiten-Konto des Geräts („Mit GhostID verbinden“, eindeutig verknüpft – nx_device_site_uid); alte/mehrdeutige Geräte und Fehler → nein */
function nc_mod18_app(array $acc): bool {
    try {
        $uid = nx_device_site_uid($acc);
        if ($uid <= 0) return false;
        require_once __DIR__ . '/age18acc.php';
        $u = user_load($uid);
        return $u !== null && acc18_block($u) === '' && adult_mod_ok($u);   // ohne Web-Sitzung: Konto-Zustand (aktiv, nicht abgelaufen/gesperrt) hier prüfen
    } catch (Throwable $e) { return false; }
}
/** 18+-Eintrag? Einstufung des Beitrags oder eines seiner Bilder (nach „zurück zu SFW“ können Bilder 18+ bleiben) */
function nc_post_is18(array $p): bool {
    if (($p['rating'] ?? 'nsfw') !== 'sfw') return true;
    foreach (json_decode((string)($p['media'] ?? '') ?: '[]', true) ?: [] as $m) { $r = nc_media_row((string)$m); if ($r && $r['rating'] !== 'sfw') return true; }
    return false;
}
/** Beitrag zu einer Meldung (comm_reports.id) oder null */
function nc_report_post(int $report): ?array {
    $st = nc_db()->prepare('SELECT p.* FROM comm_reports r JOIN comm_posts p ON p.id = r.post_id WHERE r.id = ?'); $st->execute([$report]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Protokollzeilen ohne 18+-Bezug (für alle ohne nc_mod18). Nicht (mehr) zuzuordnen → weglassen. */
function nc_log_sfw(array $rows): array {
    return array_values(array_filter($rows, function (array $l): bool {
        $a = (string)$l['action']; $d = (string)$l['detail'];
        if (in_array($a, ['Mod: als NSFW umgestuft', 'Admin: als SFW eingestuft', 'Mod: Weltbeschreibung entfernt'], true)) return false;
        if ($a === 'Admin: Profil zurückgesetzt') return !preg_match('/^[a-z, ]*\bnsfw\b/', $d);
        $id = preg_match('/^#(\d+)/', $d, $m) ? (int)$m[1] : 0;
        if (strncmp($a, 'Mod: Beitrag ', 13) === 0) { $p = $id ? nc_post_row($id) : null; return $p !== null && !nc_post_is18($p); }
        if ($a === 'Mod: Meldung erledigt') { $p = $id ? nc_report_post($id) : null; return $p !== null && !nc_post_is18($p); }
        if (strncmp($a, 'Mod: Bild ', 10) === 0) { $r = nc_media_row($d); return $r !== null && $r['rating'] === 'sfw'; }
        return true;
    }));
}
/**
 * Protokollzeilen zu eigenen gemeldeten Beiträgen fehlen für die betroffene Person (samt freier Notiz); Besitzerin/RootAdmin sehen alles.
 * Nur Beiträge mit einer Meldung der internen Ansicht – sonst bleibt das Protokoll, wie es ist.
 */
function nc_log_own(array $rows, array $who): array {
    if (!$rows || setting('gwf_schema', '0') === '0') return $rows;
    require_once __DIR__ . '/gwfmod.php';
    try {
        if (gwf_exempt($who)) return $rows;
        gwf_schema();
        $refs = site_db()->query("SELECT DISTINCT ref FROM gwf_reports WHERE src = 'comm'")->fetchAll(PDO::FETCH_COLUMN);
        if (!$refs) return $rows;
        [$cids, $uids] = gwf_who_ids($who);
        $cids = array_values(array_filter($cids));   // ohne leere Kennung (Platzhalter gelöschter Konten)
        $own = []; $media = [];
        foreach ($refs as $ref) if (gwf_own_case('comm', (string)$ref, $cids, $uids)) {
            $own[(int)$ref] = true;
            foreach ((array)json_decode((string)(nc_post_row((int)$ref)['media'] ?? '') ?: '[]', true) as $m) $media[(string)$m] = true;
        }
    } catch (Throwable $e) { error_log('nexus: Protokoll – ' . get_class($e)); return []; }   // nicht prüfbar → nichts zeigen
    return array_values(array_filter($rows, function (array $l) use ($own, $media): bool {
        $a = (string)$l['action']; $d = (string)$l['detail'];
        if (strncmp($a, 'Mod: Bild ', 10) === 0) return !isset($media[$d]);
        if (!preg_match('/#(\d+)/', $d, $m)) return true;
        if ($a === 'Mod: Meldung erledigt') return !isset($own[(int)(nc_report_post((int)$m[1])['id'] ?? 0)]);
        return !isset($own[(int)$m[1]]);
    }));
}
/** Liegt etwas Offenes, das nur 18+-Moderatoren sehen? Nur für den neutralen Hinweis der Zentrale – nie mit Anzahl oder Art */
function nc_mod18_waiting(): bool {
    require_once __DIR__ . '/gcqueer.php'; gq_schema();
    $db = nc_db(); $pub = rm_in(rm_public_pids());
    $any = function (string $sql) use ($db): bool { foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $p) if (nc_post_is18($p)) return true; return false; };
    if (nc_media_waiting($db->query("SELECT id, owner, created FROM comm_media WHERE status = 'pending' AND rating <> 'sfw' ORDER BY created DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC))) return true;
    return $any("SELECT DISTINCT p.id, p.rating, p.media FROM comm_reports r JOIN comm_posts p ON p.id = r.post_id WHERE r.status = 'open' AND p.room_id IN ($pub) AND (p.rating <> 'sfw' OR p.media <> '[]')")
        || $any("SELECT id, rating, media FROM comm_posts WHERE status = 'pending' AND room_id IN ($pub) AND (rating <> 'sfw' OR media <> '[]')");
}
/** Betrifft diese Moderations-Eingabe einen 18+-Eintrag (Beitrag, Bild, Meldung)? – vor der Aktion fragen; auch Umstufen zählt */
function nc_mod_target18(array $in): bool {
    if (in_array((string)($in['do'] ?? ''), ['nsfw', 'sfw', 'wnote_del'], true)) return true;
    $p = !empty($in['id']) ? nc_post_row((int)$in['id']) : (!empty($in['report']) ? nc_report_post((int)$in['report']) : null);
    $m = !empty($in['media']) && is_string($in['media']) ? nc_media_row($in['media']) : null;
    return ($p && nc_post_is18($p)) || ($m && $m['rating'] !== 'sfw');
}
/** Kennungen der moderierenden Person (auch ihre anderen) – [] = nichts ausnehmen (Besitzerin/RootAdmin), null = nicht prüfbar */
function nc_own_cids(array $who): ?array {
    require_once __DIR__ . '/gwfmod.php';
    try { return gwf_exempt($who) ? [] : array_values(array_unique(array_filter(array_map('strtolower', gwf_who_ids($who)[0]), 'strlen'))); }
    catch (Throwable $e) { error_log('nexus: eigener Fall – ' . get_class($e)); return null; }
}
/** eigener Beitrag der Person, zu dem es Meldungen gibt? Darüber entscheidet jemand anderes */
function nc_own_reported(array $who, array $p): bool {
    $st = nc_db()->prepare('SELECT COUNT(*) FROM comm_reports WHERE post_id = ?'); $st->execute([(int)$p['id']]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    if (!$n) return false;
    $own = nc_own_cids($who);
    return $own === null || in_array(strtolower((string)$p['author']), $own, true);
}
/** Meldungen ohne die über eigene Beiträge */
function nc_reports_foreign(array $who, array $rows): array {
    $own = $rows ? nc_own_cids($who) : [];
    return $own === null ? [] : array_values(array_filter($rows, fn(array $r) => !in_array(strtolower((string)$r['author']), $own, true)));
}
/** Protokollzeilen ohne die zu eigenen gemeldeten Beiträgen (samt Notiz und Bildern) */
function nc_log_foreign(array $who, array $rows): array {
    $own = $rows ? nc_own_cids($who) : [];
    if ($own === null) return [];
    if (!$own) return $rows;
    $st = nc_db()->prepare('SELECT r.id AS rid, p.id, p.media FROM comm_reports r JOIN comm_posts p ON p.id = r.post_id WHERE p.author IN (' . implode(', ', array_fill(0, count($own), '?')) . ')'); $st->execute($own);
    $posts = []; $reports = []; $media = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $posts[(int)$r['id']] = true; $reports[(int)$r['rid']] = true; foreach (nc_media_ids((string)$r['media']) as $m) $media[$m] = true; }
    return array_values(array_filter($rows, function (array $l) use ($posts, $reports, $media): bool {
        $a = (string)$l['action']; $d = (string)$l['detail'];
        if (strncmp($a, 'Mod: Bild ', 10) === 0) return !isset($media[$d]);
        if ($a === 'Meldung erledigt' || !preg_match('/^#(\d+)/', $d, $m)) return true;   // ohne „Mod:“ = verschlüsselter Kanal, eigene Nummern
        return $a === 'Mod: Meldung erledigt' ? !isset($reports[(int)$m[1]]) : !isset($posts[(int)$m[1]]);
    }));
}
/** Admin-Protokoll der Zentrale: 18+ nur im geschützten 18+-Protokoll (altes Protokoll „🔞 ***“), alles andere wie bisher */
function nc_mod_audit(bool $is18, string $detail): void {
    if (!$is18) { audit('Nexus-Community', $detail, 'info'); return; }
    require_once __DIR__ . '/../core/logs.php';
    $u = current_user();
    log_record_nsfw('Nexus-Community', ['actor_id' => isset($u['id']) ? (int)$u['id'] : null, 'actor' => (string)($u['username'] ?? ''), 'detail' => $detail]);
}
/** Neutrale Zeile der Zentrale (oder '') */
function nc_mod18_hint(bool $m18): string {
    if ($m18) return '';
    try { return nc_mod18_waiting() ? '<p class="muted">Weitere Einträge warten auf berechtigte Moderation</p>' : ''; } catch (Throwable $e) { return ''; }
}
/** gid_merges (Sicherung beim Zusammenführen gn_<Konto> → VRChat-ID, ghostid.php) – bei Bedarf angelegt; auch Quelle der Verbindungs-Geschichte */
function nc_gid_merges_schema(): void { vrc_gid_merges_schema(); }
/**
 * Alle Kennungen derselben Person – Sperren/Auszeiten (global: comm_sanctions, nexus_accounts.banned; je Raum: comm_srv_sanctions) gelten für jede davon,
 * sonst wäre VRChat trennen/verbinden (Wechsel zwischen usr_… und gn_<Konto>) eine Bann-Umgehung.
 * Eine Verbindung GhostID-Konto u ↔ VRChat-ID v besteht oder bestand, wenn sie in einer dieser Quellen steht:
 *   accounts (jetzt auf der Webseite verbunden) · Einstellung vrc_last_<u> (zuletzt auf der Webseite verbundene ID, bleibt nach dem Trennen/Ablaufen)
 *   · nexus_devices.gn_uid („Mit GhostID verbinden“) · gid_merges (Zusammenführungen und frühere Verbindungen, ghostid.php / vrc_save_account).
 * Person = GhostID-Konto: gn_<u> → gn_<u> + jedes v mit (u, v);  v → v + gn_<u> + jedes v' mit (u, v') für jedes u mit (u, v).
 * Nie über ein weiteres GhostID-Konto hinaus (keine Ketten: Unbeteiligte werden nie mitgesperrt); innerhalb eines Kontos ist die Menge für jede
 * Kennung gleich, also sieht beim Aufheben über eine Kennung jede andere dasselbe. Alle Quellen stammen aus verifizierten VRChat-Anmeldungen.
 * Lesefehler → NcError (fail closed: lieber ablehnen als eine Sperre übersehen).
 * Dieselbe Regel gibt es gebündelt für Listen im Modul „Gemeinsames Netzwerk“ der GhostCommunity – Änderungen hier dort nachziehen (dessen Test vergleicht beide).
 * $GLOBALS['__nc_person_cache'] (nur als Array gesetzt, z. B. in rm_members) merkt sich Ergebnisse für lange Listen innerhalb eines Aufrufs.
 */
function nc_person_ids(string $id): array {
    $id = nx_cid_norm($id);   // öffentliche GhostID-Kennung → gn_<Konto>: Sperren hängen an den gespeicherten Kennungen
    if (!nx_cid_ok($id)) return $id === '' ? [] : [$id];
    if (is_array($GLOBALS['__nc_person_cache'] ?? null) && isset($GLOBALS['__nc_person_cache'][$id])) return $GLOBALS['__nc_person_cache'][$id];
    $out = [$id];
    try {
        $db = nc_db();
        nc_gid_merges_schema();
        $col = function (string $sql, $arg) use ($db): array { $st = $db->prepare($sql); $st->execute([$arg]); $r = $st->fetchAll(PDO::FETCH_COLUMN); $st->closeCursor(); return $r; };
        // VRChat-IDs eines GhostID-Kontos (jetzt verbunden, App-Geräte, Verbindungs-Geschichte, zuletzt verbunden)
        $vids = function (int $uid) use ($col): array {
            $r = [];
            foreach (['SELECT vrc_id FROM accounts WHERE user_id = ?', 'SELECT DISTINCT vrc_id FROM nexus_devices WHERE gn_uid = ?', 'SELECT DISTINCT vrc_id FROM gid_merges WHERE user_id = ?'] as $sql)
                foreach ($col($sql, $uid) as $v) $r[] = strtolower(trim((string)$v));
            $r[] = strtolower(trim(setting('vrc_last_' . $uid)));
            return $r;
        };
        // Gelöschte Konten (gid_forget_user, Review 2026-12-19): ihre Zuordnung steht mit user_id = 0 und alter gn_id in gid_merges – so wird sie nie
        // einem neuen Konto zugeschrieben, das dieselbe Nummer bekommt (MySQL AUTO_INCREMENT nach Neustart/Umzug). gn_<K> zählt nur, solange es Konto K nicht gibt.
        $alive = function (int $uid): bool { $st = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id = ?'); $st->execute([$uid]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0; };
        $gone = fn(string $gn): array => array_map(fn($v) => strtolower(trim((string)$v)), $col('SELECT DISTINCT vrc_id FROM gid_merges WHERE user_id = 0 AND gn_id = ?', $gn));
        if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $id, $m)) {
            $out = array_merge($out, $vids((int)$m[1]));
            if (($gv = $gone($id)) && !$alive((int)$m[1])) $out = array_merge($out, $gv);
        } else {
            foreach ($col('SELECT DISTINCT gn_id FROM gid_merges WHERE user_id = 0 AND LOWER(vrc_id) = ?', $id) as $g) {
                $g = strtolower((string)$g);
                if (!preg_match('/^gn_([1-9][0-9]{0,9})$/', $g, $gm)) continue;
                if (!$alive((int)$gm[1])) $out[] = $g;   // Nummer neu vergeben → nur die VRChat-IDs der gelöschten Person, nie das neue Konto
                $out = array_merge($out, $gone($g));
            }
            $uids = [];
            foreach (['SELECT DISTINCT user_id FROM accounts WHERE LOWER(vrc_id) = ?', 'SELECT DISTINCT gn_uid FROM nexus_devices WHERE LOWER(vrc_id) = ? AND gn_uid > 0', 'SELECT DISTINCT user_id FROM gid_merges WHERE LOWER(vrc_id) = ?'] as $sql)
                foreach ($col($sql, $id) as $u) if ((int)$u > 0) $uids[(int)$u] = true;
            foreach (setting_cache() as $k => $v) if (strncmp((string)$k, 'vrc_last_', 9) === 0 && strtolower(trim((string)$v)) === $id && preg_match('/^[1-9][0-9]{0,9}$/', substr((string)$k, 9))) $uids[(int)substr((string)$k, 9)] = true;
            // Review 2026-12-18: auch die übrigen VRChat-IDs DESSELBEN GhostID-Kontos – sonst hebt „auf der Webseite ein anderes VRChat-Konto
            // verbinden“ (ohne Trennen) eine Sperre der ersten ID auf. Weiter nicht: keine Ketten über andere GhostID-Konten.
            foreach (array_keys($uids) as $u) { $out[] = 'gn_' . $u; $out = array_merge($out, $vids($u)); }
        }
    } catch (Throwable $e) {
        error_log('nc_person_ids: ' . $e->getMessage());
        throw new NcError('Sperren lassen sich gerade nicht prüfen – bitte später erneut versuchen.');
    }
    $out = array_values(array_unique(array_filter($out, fn($x) => $x !== '' && nx_cid_ok($x))));
    if (is_array($GLOBALS['__nc_person_cache'] ?? null)) $GLOBALS['__nc_person_cache'][$id] = $out;
    return $out;
}
/** Zeilen einer Abfrage mit einer „(?)“-Liste, in Teilen zu 500 Werten */
function nc_rows_in(PDO $db, string $sql, array $vals): array {
    $out = [];
    foreach (array_chunk(array_values(array_unique($vals)), 500) as $part) {
        $st = $db->prepare(str_replace('(?)', '(' . implode(', ', array_fill(0, count($part), '?')) . ')', $sql)); $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $out[] = $r;
    }
    return $out;
}
/**
 * nc_person_ids() für viele Kennungen mit einer festen Zahl von Abfragen: [Kennung (klein geschrieben) => alle Kennungen derselben Person].
 * Gleiche Regeln und Quellen wie dort – wer eine Quelle ändert, ändert beide (gcvoicewho_test.php vergleicht sie). Lesefehler → NcError.
 */
function nc_person_ids_many(array $ids): array {
    $low = fn($v) => strtolower(trim((string)$v));
    $gnUid = fn(string $x): int => preg_match('/^gn_([1-9][0-9]{0,9})$/', $x, $m) ? (int)$m[1] : 0;
    $key = [];   // gefragte Kennung => gespeicherte Kennung
    foreach ($ids as $x) $key[$low($x)] = nx_cid_norm((string)$x);
    $gn = $vr = [];
    foreach ($key as $id) if (nx_cid_ok($id)) { if ($u = $gnUid($id)) $gn[$id] = $u; else $vr[$id] = true; }
    try {
        $db = nc_db();
        nc_gid_merges_schema();
        $last = [];   // Konto => zuletzt auf der Webseite verbundene VRChat-ID
        foreach (setting_cache() as $k => $v) if (strncmp((string)$k, 'vrc_last_', 9) === 0 && ($u = $gnUid('gn_' . substr((string)$k, 9)))) $last[$u] = $low($v);
        $uids = [];   // VRChat-ID => [Konto => true], jetzt oder früher
        foreach (['SELECT vrc_id, user_id FROM accounts WHERE LOWER(vrc_id) IN (?)', 'SELECT vrc_id, gn_uid FROM nexus_devices WHERE gn_uid > 0 AND LOWER(vrc_id) IN (?)',
            'SELECT vrc_id, user_id FROM gid_merges WHERE user_id > 0 AND LOWER(vrc_id) IN (?)'] as $sql)
            foreach (nc_rows_in($db, $sql, array_keys($vr)) as [$v, $u]) if ((int)$u > 0) $uids[$low($v)][(int)$u] = true;
        foreach ($last as $u => $v) if (isset($vr[$v])) $uids[$v][$u] = true;
        $all = $gn;
        foreach ($uids as $set) $all = array_merge($all, array_keys($set));
        $vids = [];   // Konto => VRChat-IDs
        foreach (['SELECT user_id, vrc_id FROM accounts WHERE user_id IN (?)', 'SELECT gn_uid, vrc_id FROM nexus_devices WHERE gn_uid IN (?)', 'SELECT user_id, vrc_id FROM gid_merges WHERE user_id IN (?)'] as $sql)
            foreach (nc_rows_in($db, $sql, $all) as [$u, $v]) $vids[(int)$u][] = $low($v);
        foreach ($all as $u) if (isset($last[$u])) $vids[$u][] = $last[$u];
        // gelöschte Konten: Zuordnung mit user_id = 0 unter der alten gn_-Kennung; die zählt nur, solange es die Nummer nicht wieder gibt
        $goneOf = $gone = $alive = [];
        foreach (nc_rows_in($db, 'SELECT vrc_id, gn_id FROM gid_merges WHERE user_id = 0 AND LOWER(vrc_id) IN (?)', array_keys($vr)) as [$v, $g]) if ($gnUid($low($g))) $goneOf[$low($v)][$low($g)] = true;
        $gids = array_keys($gn);
        foreach ($goneOf as $set) $gids = array_merge($gids, array_keys($set));
        foreach (nc_rows_in($db, 'SELECT gn_id, vrc_id FROM gid_merges WHERE user_id = 0 AND gn_id IN (?)', $gids) as [$g, $v]) $gone[$low($g)][] = $low($v);
        foreach (nc_rows_in(site_db(), 'SELECT id FROM users WHERE id IN (?)', array_map($gnUid, array_keys($gone))) as [$u]) $alive['gn_' . (int)$u] = true;
    } catch (Throwable $e) {
        error_log('nc_person_ids_many: ' . $e->getMessage());
        throw new NcError('Sperren lassen sich gerade nicht prüfen – bitte später erneut versuchen.');
    }
    $out = [];
    foreach ($key as $ask => $id) {
        if (!nx_cid_ok($id)) { $out[$ask] = $id === '' ? [] : [$id]; continue; }
        $al = [$id];
        if (isset($gn[$id])) {
            $al = array_merge($al, $vids[$gn[$id]] ?? []);
            if (!isset($alive[$id])) $al = array_merge($al, $gone[$id] ?? []);
        } else {
            foreach (array_keys($goneOf[$id] ?? []) as $g) { if (!isset($alive[$g])) $al[] = $g; $al = array_merge($al, $gone[$g] ?? []); }
            foreach (array_keys($uids[$id] ?? []) as $u) { $al[] = 'gn_' . $u; $al = array_merge($al, $vids[$u] ?? []); }
        }
        $out[$ask] = array_values(array_unique(array_filter($al, fn($x) => $x !== '' && nx_cid_ok($x))));
    }
    return $out;
}
/**
 * Den Merker von nc_person_cached() für viele Kennungen vorab füllen (auch für die dabei gefundenen VRChat-IDs): feste Zahl von Abfragen,
 * dieselben Ergebnisse wie einzeln (nc_person_ids_many). Nur innerhalb von nc_person_cached wirksam; nicht lesbar → jede Kennung liest selbst.
 */
function nc_person_prime(array $ids): void {
    if (!is_array($GLOBALS['__nc_person_cache'] ?? null)) return;
    try {
        $all = nc_person_ids_many($ids);
        $more = array_values(array_unique(array_filter(array_merge([], ...array_values($all)), fn($x) => !isset($all[$x]))));
        if ($more) $all += nc_person_ids_many($more);
        foreach ($all as $id => $persons) $GLOBALS['__nc_person_cache'][nx_cid_norm((string)$id)] = $persons;
    } catch (NcError $e) { error_log('nc_person_prime: ' . $e->getMessage()); }
}
/** $f mit Merker für nc_person_ids ausführen (lange Listen: Mitglieder, Kanäle) – verschachtelt sicher, danach wieder ohne Merker */
function nc_person_cached(callable $f) {
    if (is_array($GLOBALS['__nc_person_cache'] ?? null)) return $f();
    $GLOBALS['__nc_person_cache'] = [];
    try { return $f(); } finally { unset($GLOBALS['__nc_person_cache']); }
}
/** Globale Sanktion (Community) – über alle Kennungen der Person (nc_person_ids), das Strengere gewinnt */
function nc_sanction(string $id): array {
    $al = nc_person_ids($id);
    $o = ['vrc_id' => $id, 'mute_until' => 0, 'banned' => 0, 'note' => ''];
    if (!$al) return $o;
    $st = nc_db()->prepare('SELECT * FROM comm_sanctions WHERE vrc_id IN (' . implode(',', array_fill(0, count($al), '?')) . ')');
    $st->execute($al);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $o['mute_until'] = max((int)$o['mute_until'], (int)$r['mute_until']);
        $o['banned'] = max((int)$o['banned'], (int)$r['banned']);
        if ($o['note'] === '' && trim((string)$r['note']) !== '') $o['note'] = (string)$r['note'];
        foreach (['by_id', 'at'] as $k) if (array_key_exists($k, $r) && !array_key_exists($k, $o)) $o[$k] = $r[$k];
    }
    return $o;
}
/** Nexus-Sperre (nexus_accounts.banned) an irgendeiner Kennung der Person? (fail closed über nc_person_ids) */
function nc_person_banned(string $id): bool {
    $al = nc_person_ids($id);
    if (!$al) return false;
    $st = nc_db()->prepare('SELECT COUNT(*) FROM nexus_accounts WHERE banned <> 0 AND vrc_id IN (' . implode(',', array_fill(0, count($al), '?')) . ')');
    $st->execute($al); $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
function nc_can_post(array $who): void {
    $s = nc_sanction($who['vrc_id']);
    if (!empty($s['banned'])) throw new NcError('Du bist in der Community gesperrt.');
    if ((int)$s['mute_until'] > time()) throw new NcError('Du bist stummgeschaltet bis ' . date('d.m.Y H:i', (int)$s['mute_until']) . '.');
}
function nc_require_mod(array $who): void { if (empty($who['_mod'])) throw new NcError('Nur für Moderatoren.'); }
/** Rang in der globalen Moderation: 1 = Mod (App-Schlüssel „mod“ bzw. Recht nexus.community), 2 = Admin der Zentrale (_rank vom Aufrufer gesetzt). */
function nc_mod_rank(array $who): int { return max(empty($who['_mod']) ? 0 : 1, (int)($who['_rank'] ?? 0)); }
/** Webseiten-Konten einer Person (gn_<Konto> direkt, VRChat-ID über die Verknüpfung). */
function nc_site_uids(string $id): array {
    $out = [];
    foreach (nc_person_ids($id) as $al) {
        if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $al, $m)) $out[] = (int)$m[1];
        elseif (function_exists('vrc_users_for')) foreach (vrc_users_for($al) as $u) $out[] = (int)$u;
    }
    return array_values(array_unique(array_filter($out)));
}
/**
 * Ist die Person selbst Moderator? Ja, wenn ein Webseiten-Konto von ihr das Recht nexus.community oder admin.access hat, oder wenn sie in den
 * letzten 180 Tagen als Moderator gehandelt hat (App-Mods haben einen Schlüssel, der serverseitig nicht gelistet ist – ihre Mod-Einträge im Protokoll belegen ihn).
 */
function nc_target_is_mod(string $target): bool {
    foreach (nc_site_uids($target) as $uid) {
        try { $p = roles_user_permissions($uid); } catch (Throwable $e) { $p = []; }
        if (in_array('nexus.community', $p, true) || in_array('admin.access', $p, true)) return true;
    }
    $al = nc_person_ids($target);
    try {
        // „Mod: Beitrag gelöscht“ zählt nicht: das schreibt auch das Team eines Community-Raums (nc_delete über rm_can_mod_post) – sonst könnte sich
        // jede Person mit eigenem Raum durch Löschen eines Beitrags (z. B. vom Zweitkonto) 180 Tage vor den globalen Mods schützen
        $st = nw_db()->prepare("SELECT COUNT(*) FROM warn_log WHERE action LIKE 'Mod:%' AND action <> 'Mod: Beitrag gelöscht' AND ts > ? AND actor IN (" . implode(',', array_fill(0, count($al), '?')) . ')');
        $st->execute(array_merge([time() - 180 * 86400], $al));
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}
/** Zentrale: Admins sanktionieren nur Konten mit niedrigerem Rang als dem eigenen (Besitzerin immer). */
function nc_rank_guard(int $actorUid, string $target): void {
    $actor = user_load($actorUid);
    if (!$actor || roles_is_owner($actor)) return;
    $mine = roles_rank($actor);
    foreach (nc_site_uids($target) as $uid) if ($uid !== $actorUid && roles_rank_of_uid($uid) >= $mine)
        throw new NcError('Diese Person steht im Rang gleich oder über dir – das kann nur jemand mit höherem Rang.');
}
function nc_need_nsfw(array $who): void { if (empty($who['_nsfw'])) throw new NcError(nc_nsfw_denied($who, 'NSFW ist für dieses Konto nicht freigegeben (Verified 18+ und NSFW-Schalter nötig).')); }
/** Ist die laufende Webseiten-Sitzung nur nach Inaktivität gesperrt (und sonst berechtigt), sagt die Meldung das – sonst unverändert $sonst. Die App (ohne Sitzung) nie. */
function nc_nsfw_denied(array $who, string $sonst): string {
    try {
        require_once __DIR__ . '/auszeit18.php';
        if (function_exists('current_user') && az18_nexus_blocked((string)($who['vrc_id'] ?? '')) && az18_reopen_due(current_user()))
            return 'Nach Inaktivität gesperrt – auf auszeit18.php mit deinem Passwort wieder öffnen.';
    } catch (Throwable $e) { error_log('nc_nsfw_denied: ' . get_class($e)); }
    return $sonst;
}
/**
 * Ziel einer Moderation/Sperre: Kennung (usr_… / gn_…) ODER Benutzername des Webseiten-Kontos („@name“ bzw. „name“, Groß/Klein egal).
 * Ein Name wird serverseitig über users.username zu gn_<Konto> aufgelöst; die bestehende Sperr-Logik (nc_person_ids) erfasst dann alle Kennungen
 * der Person. Unbekannt/nicht eindeutig → Fehler, es wird nichts gesperrt. → [Kennung, Audit-Hinweis ('' wenn direkt eine Kennung eingegeben wurde)]
 * Review 2026-12-19: „@…“ ist immer ein Name. Ohne „@“ gilt eine Kennung nur, wenn kein ANDERES Konto genau so heißt (Benutzernamen dürfen wie
 * „gn_5“ oder eine alte 10-stellige VRChat-ID aussehen) – sonst Fehler statt falscher Person. Namen werden in PHP verglichen (mb_strtolower, wie
 * roles_su_holders): SQLite-NOCASE kennt nur A–Z, MySQL-Kollationen setzen „ü“ = „u“. Dienst-/Bot-Konten nie per Name.
 */
function nc_name_holders(string $name): array {
    $norm = mb_strtolower($name); $out = [];
    try {
        $cols = db_columns(site_db(), 'users'); $svc = in_array('service_account', $cols, true);
        foreach (site_db()->query('SELECT id, username' . ($svc ? ', service_account' : '') . ' FROM users')->fetchAll(PDO::FETCH_ASSOC) as $r)
            if (mb_strtolower((string)$r['username']) === $norm) $out[] = $r;
    } catch (Throwable $e) { error_log('nc_name_holders: ' . $e->getMessage()); throw new NcError('Der Benutzername lässt sich gerade nicht prüfen – nichts gesperrt.'); }
    return $out;
}
function nc_resolve_target(string $in): array {
    $raw = trim($in);
    $forced = $raw !== '' && $raw[0] === '@';
    $name = trim(ltrim($raw, '@'));
    $id = strtolower($raw);
    if (!$forced && gid_pub_ok($id) && ($n = nx_cid_norm($id)) !== $id) return [$n, ''];   // öffentliche GhostID-Kennung → gn_<Konto>
    if (!$forced && $id !== '' && nx_cid_ok($id)) {
        foreach (nc_name_holders($raw) as $h)   // gleichnamiges ANDERES Konto → nicht raten
            if (!preg_match('/^gn_([1-9][0-9]{0,9})$/', $id, $m) || (int)$m[1] !== (int)$h['id'])
                throw new NcError('„' . mb_substr($raw, 0, 40) . '“ ist zugleich eine Kennung und ein Benutzername – für den Namen „@' . mb_substr($raw, 0, 40) . '“ eingeben. Nichts gesperrt.');
        return [$id, ''];
    }
    if ($name === '' || mb_strlen($name) > 64 || !preg_match('/^[\p{L}\p{N}_.\-]+$/u', $name)) throw new NcError('Ungültige Kennung oder Benutzername – nichts gesperrt.');
    $rows = nc_name_holders($name);
    if (!$rows) throw new NcError('Benutzername „' . mb_substr($name, 0, 40) . '“ nicht gefunden – nichts gesperrt.');
    if (count($rows) > 1) throw new NcError('Benutzername „' . mb_substr($name, 0, 40) . '“ ist nicht eindeutig – bitte die Kennung (usr_… / gn_…) angeben. Nichts gesperrt.');
    $uid = (int)$rows[0]['id'];
    if ($uid <= 0) throw new NcError('Benutzername „' . mb_substr($name, 0, 40) . '“ nicht gefunden – nichts gesperrt.');
    if (!empty($rows[0]['service_account']) || (function_exists('nx_service_uid') && nx_service_uid() === $uid))
        throw new NcError('„' . mb_substr($name, 0, 40) . '“ ist ein Dienst-/Bot-Konto – per Name nicht sperrbar, bitte die Kennung angeben. Nichts gesperrt.');
    $gn = 'gn_' . $uid;
    return [$gn, 'Eingabe „' . mb_substr($raw, 0, 40) . '“ → ' . nx_cid_out($gn) . ' (' . (string)$rows[0]['username'] . ')'];   // Protokoll lesen auch Raum-Teams: nie die Konto-Nummer
}
function nc_cut(string $s, int $n): string { return mb_substr(trim(str_replace("\r", '', $s)), 0, $n); }
/** 9.2: Fediverse (ActivityPub) über Änderungen informieren – Create/Update/Delete; stört die Community-Aktion nie */
function nc_ap(int $id, bool $new = false, string $vrc = ''): void {
    if (setting('ap_schema', '0') === '0' && setting('ap_enabled', '0') !== '1') return;
    try { require_once __DIR__ . '/activitypub.php'; if ($vrc !== '') ap_hook_vrc($vrc); else ap_hook_post($id, $new); } catch (Throwable $e) { error_log('nc_ap: ' . $e->getMessage()); }
}

// ---------- Profile ----------
/** Steckbrief: nur feste Werte (Liste in der App), alles andere wird verworfen */
const NC_FACT_SETS = [
    'orientation' => ['', 'ace', 'hetero', 'gay', 'bi', 'lesbian', 'pan', 'questioning', 'other'],
    'relationship' => ['', 'single', 'taken', 'open', 'complicated', 'married'],
    'looking' => ['', 'yes', 'no'],
];
const NC_GENDERS = ['female', 'male', 'trans_female', 'trans_male', 'nonbinary'];
const NC_NSFW_SETS = [
    'position' => ['', 'top', 'vers_top', 'versatile', 'vers_bottom', 'bottom', 'side'],
    'behavior' => ['', 'dominant', 'submissive', 'switch', 'versatile'],
    'open_contact' => ['', 'yes', 'no', 'ask'],
    'safer' => ['', 'always', 'sometimes', 'never', 'talk'],
    'visibility' => ['', 'connections', 'hidden'],        // Sichtbarkeit: '' = alle Verified 18+ mit NSFW an, 'connections' = nur angenommene Anfragen (6.0), 'hidden' = nur ich
];
function nc_facts(array $in): array {
    $out = [];
    foreach (NC_FACT_SETS as $k => $set) { $v = (string)($in[$k] ?? ''); if ($v !== '' && in_array($v, $set, true)) $out[$k] = $v; }
    $g = array_values(array_intersect(NC_GENDERS, array_map('strval', (array)($in['gender'] ?? []))));
    if ($g) $out['gender'] = $g;
    $o = nc_cut((string)($in['gender_other'] ?? ''), 40);
    if ($o !== '') $out['gender_other'] = $o;
    return $out;
}
function nc_nsfw_facts(array $in): array {
    $out = [];
    foreach (NC_NSFW_SETS as $k => $set) { $v = (string)($in[$k] ?? ''); if ($v !== '' && in_array($v, $set, true)) $out[$k] = $v; }
    if (!empty($in['can_host'])) $out['can_host'] = true;
    $kinks = [];
    foreach ((array)($in['kinks'] ?? []) as $k => $v) {
        if (count($kinks) >= 200 || !preg_match('/^[a-z0-9_]{2,32}$/', (string)$k) || !is_array($v)) continue;
        $r = isset($v[0]) && is_numeric($v[0]) ? max(-1, min(2, (int)$v[0])) : null;
        $g = isset($v[1]) && is_numeric($v[1]) ? max(-1, min(2, (int)$v[1])) : null;
        if ($r !== null || $g !== null) $kinks[(string)$k] = [$r, $g];
    }
    if ($kinks) $out['kinks'] = $kinks;
    // 5.1: NSFW-Avatare und -Welten im 18+-Profil (nur IDs und Namen, Bilder holt die App selbst bei VRChat)
    foreach (['avatars' => 'avtr', 'worlds' => 'wrld'] as $k => $pre) {
        $l = [];
        foreach ((array)($in[$k] ?? []) as $x) {
            if (count($l) >= 12 || !is_array($x)) continue;
            $id = strtolower((string)($x['id'] ?? ''));
            if (!preg_match('/^' . $pre . '_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) || isset($l[$id])) continue;
            $l[$id] = ['id' => $id, 'name' => nc_cut((string)($x['name'] ?? ''), 60), 'note' => nc_cut((string)($x['note'] ?? ''), 120)];
        }
        if ($l) $out[$k] = array_values($l);
    }
    return $out;
}
/**
 * Ghost18 E3: Kinks nur aus der festen Liste (inc/modules/ghost18kink.php, Sperrwörter per Code). Neue Einträge außerhalb der Liste fallen weg;
 * vorhandene Schlüssel ohne Listeneintrag bleiben gespeichert (nie gelöscht), werden aber nirgends mehr angezeigt oder abgeglichen.
 */
function nc_nsfw_kinks_merge(array $new, string $oldJson): array {
    require_once __DIR__ . '/ghost18kink.php';
    $old = json_decode($oldJson, true) ?: [];
    $k = g18k_legacy_merge((array)($new['kinks'] ?? []), (array)($old['kinks'] ?? []));
    if ($k) $new['kinks'] = $k; else unset($new['kinks']);
    return $new;
}
/** Anzeige: nur Kinks der festen Liste (Ghost18 E3) */
function nc_nsfw_kinks_visible(array $nf): array {
    require_once __DIR__ . '/ghost18kink.php';
    if (isset($nf['kinks']) && is_array($nf['kinks'])) { $nf['kinks'] = g18k_legacy_visible($nf['kinks']); if (!$nf['kinks']) unset($nf['kinks']); }
    return $nf;
}
/** 5.1: nur Avatare/Welten des 18+-Profils setzen (der Rest bleibt, wie er ist) */
function nc_profile_items(array $who, array $in): array {
    if (!$who['_nsfw']) throw new NcError(nc_nsfw_denied($who, 'NSFW ist nicht freigegeben.'));
    $db = nc_db();
    $ex = $db->prepare('SELECT nsfw_facts FROM comm_profiles WHERE vrc_id = ?'); $ex->execute([$who['vrc_id']]);
    $row = $ex->fetch(PDO::FETCH_ASSOC);
    $nf = $row ? (json_decode((string)$row['nsfw_facts'], true) ?: []) : [];
    foreach (['avatars', 'worlds'] as $k) if (array_key_exists($k, $in)) $nf[$k] = (array)$in[$k];
    $nf = nc_nsfw_facts($nf);
    $j = json_encode($nf ?: (object)[]);
    if ($row) $db->prepare('UPDATE comm_profiles SET nsfw_facts = ?, updated = ? WHERE vrc_id = ?')->execute([$j, time(), $who['vrc_id']]);
    else $db->prepare("INSERT INTO comm_profiles (bio, pronouns, languages, interests, links, theme, avatar, banner, nsfw_bio, updated, facts, nsfw_facts, vrc_id) VALUES ('', '', '', '', '[]', '', '', '', '', ?, '{}', ?, ?)")->execute([time(), $j, $who['vrc_id']]);
    return ['avatars' => $nf['avatars'] ?? [], 'worlds' => $nf['worlds'] ?? []];
}
function nc_profile(array $who, string $id): array {
    $id = nx_cid_norm($id);
    if (!nx_cid_ok($id)) throw new NcError('Ungültige Kennung.');   // SFW-Profil: auch GhostID-Konten (gn_…)
    $acc = nx_account($id);
    if (!$acc) throw new NcError('Diese Person hat (noch) kein Nexus-Konto.');
    $st = nc_db()->prepare('SELECT * FROM comm_profiles WHERE vrc_id = ?');
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $own = $id === $who['vrc_id'];
    $out = ['vrc_id' => $id, 'name' => $acc['display_name'], 'bio' => $p['bio'] ?? '', 'pronouns' => $p['pronouns'] ?? '', 'languages' => $p['languages'] ?? '',
        'interests' => $p['interests'] ?? '', 'links' => json_decode($p['links'] ?? '[]', true) ?: [], 'theme' => $p['theme'] ?? '', 'avatar' => $p['avatar'] ?? '', 'banner' => $p['banner'] ?? '',
        'verified18' => nx_verified18($acc), 'joined' => (int)$acc['created'], 'own' => $own,
        'facts' => json_decode($p['facts'] ?? '{}', true) ?: (object)[]];
    try { require_once __DIR__ . '/avatar.php'; $av = av_urls_for_vrc([$id], 512); if (isset($av[$id])) $out['avatar_url'] = $av[$id]; } catch (Throwable $e) { /* ohne Profilbild */ }   // 9.6
    // 18+-Profilteil nur für freigegebene Betrachter (und nur, wenn die Person selbst NSFW an hat)
    $nf = json_decode($p['nsfw_facts'] ?? '{}', true) ?: [];
    $vis = (string)($nf['visibility'] ?? '');
    if ($own || ($who['_nsfw'] && !empty($acc['nsfw_on']) && nx_verified18($acc) && $vis !== 'hidden' && ($vis !== 'connections' || nc_connected($who['vrc_id'], $id)))) {
        $out['nsfw_bio'] = $p['nsfw_bio'] ?? '';
        $nf = nc_nsfw_kinks_visible($nf);   // Ghost18 E3: Positivliste (ausgeblendet, nicht gelöscht)
        $out['nsfw_facts'] = $nf ?: (object)[];
    }
    $c = nc_db()->prepare("SELECT COUNT(*) FROM comm_posts WHERE author = ? AND status = 'visible' AND parent = 0 AND rating = 'sfw'");
    $c->execute([$id]);
    $out['posts'] = (int)$c->fetchColumn();
    if ($who['_nsfw'] && !$own) $out['link18'] = nc_link_state($who['vrc_id'], $id);   // 6.0: Stand der 18+-Anfrage zwischen uns
    $f = nc_db()->prepare('SELECT (SELECT COUNT(*) FROM comm_follows WHERE target = ?), (SELECT COUNT(*) FROM comm_follows WHERE vrc_id = ?), (SELECT COUNT(*) FROM comm_follows WHERE vrc_id = ? AND target = ?)');
    $f->execute([$id, $id, $who['vrc_id'], $id]);
    [$out['followers'], $out['following'], $out['i_follow']] = array_map('intval', $f->fetch(PDO::FETCH_NUM));
    $out['i_follow'] = (bool)$out['i_follow'];
    // 8.4: von der Besitzerin vergebene Tags als Abzeichen (nur Anzeige, keine Rechte; 👑 nur über den Owner-Lock)
    try { require_once __DIR__ . '/nexuslic.php'; $out['tags'] = nl_tags_for($id); } catch (Throwable $e) { $out['tags'] = []; }
    return $out;
}
function nc_profile_save(array $who, array $in): array {
    $links = array_values(array_filter(array_map(fn($l) => nc_cut((string)$l, 200), (array)($in['links'] ?? [])), fn($l) => preg_match('#^https://[\w.\-]+(/\S*)?$#', $l)));
    $st = nc_db()->prepare('SELECT avatar, banner FROM comm_profiles WHERE vrc_id = ?'); $st->execute([$who['vrc_id']]); $pics = $st->fetch(PDO::FETCH_NUM) ?: []; $st->closeCursor();
    foreach (['avatar', 'banner'] as $k) if (!empty($in[$k]) && in_array((string)$in[$k], $pics, true) && (nc_media_row((string)$in[$k])['status'] ?? '') === 'rejected') $in[$k] = '';   // bisheriges Bild inzwischen gesperrt: Profil ohne dieses Bild speichern
    foreach (['avatar', 'banner'] as $k) if (!empty($in[$k]) && !nc_media_owned($who, (string)$in[$k], 'sfw')) throw new NcError(nc_media_old($who, (string)$in[$k]) ?: 'Profilbild/Banner muss ein eigenes SFW-Bild sein.');
    $vals = [nc_cut((string)($in['bio'] ?? ''), 1000), nc_cut((string)($in['pronouns'] ?? ''), 40), nc_cut((string)($in['languages'] ?? ''), 100), nc_cut((string)($in['interests'] ?? ''), 300),
        json_encode(array_slice($links, 0, 6)), preg_replace('/[^a-z0-9\-]/', '', (string)($in['theme'] ?? '')), (string)($in['avatar'] ?? ''), (string)($in['banner'] ?? ''),
        $who['_nsfw'] ? nc_cut((string)($in['nsfw_bio'] ?? ''), 1000) : null, time()];
    $db = nc_db();
    $ex = $db->prepare('SELECT nsfw_bio, facts, nsfw_facts FROM comm_profiles WHERE vrc_id = ?'); $ex->execute([$who['vrc_id']]);
    $old = $ex->fetch(PDO::FETCH_ASSOC);
    if ($vals[8] === null) $vals[8] = $old ? (string)$old['nsfw_bio'] : '';   // ohne Freigabe bleibt der 18+-Teil unverändert
    // Steckbrief: nur wenn mitgeschickt (ältere Apps kennen ihn nicht); 18+-Teil nur mit Freigabe
    $vals[] = array_key_exists('facts', $in) ? json_encode(nc_facts((array)$in['facts']) ?: (object)[]) : ($old ? (string)$old['facts'] : '{}');
    $vals[] = array_key_exists('nsfw_facts', $in) && $who['_nsfw'] ? json_encode(nc_nsfw_kinks_merge(nc_nsfw_facts((array)$in['nsfw_facts']), $old ? (string)$old['nsfw_facts'] : '{}') ?: (object)[]) : ($old ? (string)$old['nsfw_facts'] : '{}');
    if ($old) $db->prepare('UPDATE comm_profiles SET bio = ?, pronouns = ?, languages = ?, interests = ?, links = ?, theme = ?, avatar = ?, banner = ?, nsfw_bio = ?, updated = ?, facts = ?, nsfw_facts = ? WHERE vrc_id = ?')->execute(array_merge($vals, [$who['vrc_id']]));
    else $db->prepare('INSERT INTO comm_profiles (bio, pronouns, languages, interests, links, theme, avatar, banner, nsfw_bio, updated, facts, nsfw_facts, vrc_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_merge($vals, [$who['vrc_id']]));
    return nc_profile($who, $who['vrc_id']);
}

// ---------- Welten (3.2): NSFW-Beschreibungen ----------
function nc_world_id(string $w): string { $w = strtolower(trim($w)); if (!preg_match('/^wrld_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $w)) throw new NcError('Ungültige Welt-ID.'); return $w; }
/** Beschreibungen nur für Verified 18+ mit NSFW an – sonst nur der Hinweis, dass es welche gibt (keine Inhalte) */
function nc_world(array $who, string $world): array {
    $world = nc_world_id($world);
    $c = nc_db()->prepare('SELECT COUNT(*) FROM comm_world_notes WHERE world_id = ?'); $c->execute([$world]);
    $out = ['world' => $world, 'nsfw' => !empty($who['_nsfw']), 'count' => (int)$c->fetchColumn()];
    if (empty($who['_nsfw'])) return $out;
    $st = nc_db()->prepare('SELECT n.author, n.text, n.updated, a.display_name FROM comm_world_notes n LEFT JOIN nexus_accounts a ON a.vrc_id = n.author WHERE n.world_id = ? ORDER BY n.updated DESC LIMIT 50');
    $st->execute([$world]);
    $out['notes'] = array_map(fn($r) => ['author' => $r['author'], 'name' => (string)($r['display_name'] ?? ''), 'text' => $r['text'], 'updated' => (int)$r['updated'], 'own' => $r['author'] === $who['vrc_id']], $st->fetchAll(PDO::FETCH_ASSOC));
    return $out;
}
function nc_world_note(array $who, string $world, string $text): array {
    nc_need_nsfw($who);
    nc_can_post($who);
    $world = nc_world_id($world);
    $text = nc_cut($text, 2000);
    $db = nc_db();
    $db->prepare('DELETE FROM comm_world_notes WHERE world_id = ? AND author = ?')->execute([$world, $who['vrc_id']]);
    if ($text !== '') $db->prepare('INSERT INTO comm_world_notes (world_id, author, text, created, updated) VALUES (?, ?, ?, ?, ?)')->execute([$world, $who['vrc_id'], $text, time(), time()]);
    return nc_world($who, $world);
}

// ---------- Bilder ----------
function nc_upload(array $who, array $in): array {
    nc_can_post($who);
    $rating = ($in['rating'] ?? 'sfw') === 'nsfw' ? 'nsfw' : 'sfw';
    if ($rating === 'nsfw') nc_need_nsfw($who);
    $bin = base64_decode((string)($in['data'] ?? ''), true);
    if ($bin === false || $bin === '') throw new NcError('Kein Bild.');
    if (strlen($bin) > NC_MAX_IMG) throw new NcError('Bild zu groß (max. 5 MB).');
    $info = @getimagesizefromstring($bin);
    $mime = $info['mime'] ?? '';
    if (!isset(NC_MIMES[$mime])) throw new NcError('Nur JPG, PNG, WebP oder GIF.');
    $n = nc_db()->prepare('SELECT COUNT(*) FROM comm_media WHERE owner = ? AND created > ?');
    $n->execute([$who['vrc_id'], time() - 86400]);
    if ((int)$n->fetchColumn() >= 50 && !$who['_mod']) throw new NcError('Zu viele Bilder heute.');
    $id = bin2hex(random_bytes(12));
    file_put_contents(nc_dir() . '/' . $id . '.bin', $bin);
    // NSFW-Bilder: erst nach Moderator-Freigabe sichtbar
    $status = $rating === 'nsfw' && !nc_mod18($who) ? 'pending' : 'ok';   // ohne Prüfung nur 18+-Moderatoren
    nc_db()->prepare('INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id, $who['vrc_id'], $mime, strlen($bin), $rating, $status, time()]);
    return ['id' => $id, 'status' => $status, 'rating' => $rating];
}
function nc_media_row(string $id): ?array {
    if (!preg_match('/^[0-9a-f]{24}$/', $id)) return null;
    $st = nc_db()->prepare('SELECT * FROM comm_media WHERE id = ?'); $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function nc_media_owned(array $who, string $id, string $rating): bool { $m = nc_media_row($id); return $m && $m['owner'] === $who['vrc_id'] && ($rating === 'nsfw' || $m['rating'] === 'sfw') && nc_media_usable($m); }
/** Bildnummern aus der Bildliste eines Beitrags */
function nc_media_ids(string $json): array {
    return array_values(array_unique(array_filter((array)json_decode($json ?: '[]', true), fn($m) => is_string($m) && preg_match('/^[0-9a-f]{24}$/D', $m))));
}
/**
 * Wo steht das Bild? 2 = in einem Profil oder vorhandenen Beitrag, 1 = nur noch an einem gelöschten Beitrag (dessen Inhalt wegen einer Meldung
 * aufbewahrt wird), 0 = nirgends. $all = false: nur Profil und Beiträge der Besitzerin des Bildes (über den Index, für Listen).
 */
function nc_media_state(string $id, string $owner, bool $all = true): int {
    $db = nc_db(); $like = '%"' . $id . '"%';
    $one = function (string $sql, array $a) use ($db): int { $st = $db->prepare($sql); $st->execute($a); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; };
    // Bilder verwendet nur, wem sie gehören – das ganze Verzeichnis nur, wenn dort nichts steht
    if ($one('SELECT COUNT(*) FROM comm_profiles WHERE vrc_id = ? AND (avatar = ? OR banner = ?)', [$owner, $id, $id])) return 2;
    if ($one("SELECT 1 FROM comm_posts WHERE author = ? AND status <> 'deleted' AND media LIKE ? LIMIT 1", [$owner, $like])) return 2;
    if (!$all) return 0;
    $s = $one("SELECT MAX(CASE WHEN status <> 'deleted' THEN 2 ELSE 1 END) FROM comm_posts WHERE media LIKE ?", [$like]);
    return $s < 2 && $one('SELECT COUNT(*) FROM comm_profiles WHERE avatar = ? OR banner = ?', [$id, $id]) ? 2 : $s;
}
/** frisch hochgeladen und noch nirgends verwendet? ($state aus nc_media_state) */
function nc_media_draft(array $m, int $state): bool { return $state === 0 && (int)$m['created'] > time() - NC_DRAFT_SECONDS; }
/** darf das Bild (noch) in einen Beitrag oder ein Profil? Gesperrte und die gelöschter Beiträge nicht */
function nc_media_usable(array $m): bool {
    if ($m['status'] === 'rejected') return false;
    $s = nc_media_state((string)$m['id'], (string)$m['owner']);
    return $s === 2 || nc_media_draft($m, $s);
}
/** Meldung zu einem eigenen Bild, das nicht (mehr) verwendbar ist; '' = nicht zu alt, es gilt der allgemeine Text */
function nc_media_old(array $who, string $id): string {
    $m = nc_media_row($id);
    return $m && $m['owner'] === $who['vrc_id'] && (int)$m['created'] <= time() - NC_DRAFT_SECONDS ? 'Das Bild wurde vor über zwei Tagen hochgeladen. Bitte noch einmal auswählen.' : '';
}
/** Bilder, die auf Freigabe warten, ohne die abgelaufenen Uploads ohne Beitrag */
function nc_media_waiting(array $rows): array {
    return array_values(array_filter($rows, fn(array $m) => (int)$m['created'] > time() - NC_DRAFT_SECONDS || nc_media_state((string)$m['id'], (string)$m['owner'], false) === 2));
}
/** offene Meldung der Community zu diesem Beitrag? */
function nc_report_open(int $id): bool {
    $st = nc_db()->prepare("SELECT COUNT(*) FROM comm_reports WHERE post_id = ? AND status = 'open'"); $st->execute([$id]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/** Bilder der Beiträge zu einer Bedingung: [Bildnummer => Beitragsnummer] – vor dem Löschen merken, danach nc_media_drop() */
function nc_media_of(string $where, array $args): array {
    $st = nc_db()->prepare("SELECT id, media FROM comm_posts WHERE media <> '[]' AND " . $where); $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) foreach (nc_media_ids((string)$p['media']) as $m) $out[$m] = (int)$p['id'];
    return $out;
}
/** … davon die mit offener Meldung */
function nc_media_reported(string $where, array $args): array { return nc_media_of('(' . $where . ") AND id IN (SELECT post_id FROM comm_reports WHERE status = 'open')", $args); }
/**
 * Bilder ($ids = Bildnummern) eben gelöschter Beiträge bzw. zurückgesetzter Profile sperren und die Dateien entfernen – außer ein anderer
 * vorhandener Beitrag oder ein Profil verwendet sie noch. $hold = [Bildnummer => Beitragsnummer] mit offener Meldung: nur sperren, die Datei
 * löscht nc_media_cleanup() nach der Frist. Steht das Bild noch am gelöschten Beitrag (Aufbewahrung wegen einer 18+-Meldung), bleibt sie
 * ebenfalls; die entfernt dann inc/modules/gwfmod.php.
 */
function nc_media_drop(array $ids, array $hold = []): void {
    require_once __DIR__ . '/../core/logs.php';
    foreach (array_unique(array_map('strval', $ids)) as $id) {
        if (!($m = nc_media_row($id))) continue;
        $f = nc_dir() . '/' . $id . '.bin';
        if (isset($hold[$id]) && is_file($f)) nc_media_note($id, (int)$hold[$id]);
        $state = fn(): int => nc_media_state($id, (string)$m['owner']);
        if ($state() === 2) continue;
        nc_db()->prepare("UPDATE comm_media SET status = 'rejected' WHERE id = ?")->execute([$id]);
        $s = $state();   // gerade eben neu verwendet? (nc_create prüft umgekehrt nach dem Speichern, ob das Bild gesperrt ist)
        if ($s === 2) { nc_db()->prepare('UPDATE comm_media SET status = ? WHERE id = ?')->execute([$m['status'], $id]); continue; }
        if ($s !== 0) continue;
        if (!is_file($f)) continue;
        if (isset($hold[$id]) || nc_media_noted($id)) @touch($f); else @unlink($f);
    }
}
/** steht das Bild schon als zurückgehalten im Protokoll (gemeldeter Beitrag gelöscht, solange ein anderer es noch zeigte)? */
function nc_media_noted(string $id): bool {
    $st = site_db()->prepare('SELECT COUNT(*) FROM event_log WHERE ts > ? AND action = ? AND detail = ?'); $st->execute([time() - 90 * 86400, LOG_ROOT_ACTION, nc_media_blocks($id)]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/** Bildnummer in Blöcken: sonst hält log_scrub sie für ein Geheimnis */
function nc_media_blocks(string $id): string { return 'Bild ' . implode(' ', str_split($id, 8)); }
/** Bildnummer eines zurückgehaltenen Bildes ins 18+-Protokoll – diese Zeilen sehen nur Besitzerin und RootAdmin (log_query), ohne Person und Adresse */
function nc_media_note(string $id, int $post): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? null; unset($_SERVER['REMOTE_ADDR']);
    try { log_event('nsfw', LOG_ROOT_ACTION, ['actor_id' => null, 'actor' => '', 'nsfw' => 1, 'target' => 'Beitrag #' . $post, 'detail' => nc_media_blocks($id)]); }
    finally { if ($ip !== null) $_SERVER['REMOTE_ADDR'] = $ip; }
}
/**
 * Aufräumen (Aufgabe „nexuschat“): je Lauf $max Bilder ansehen. Nirgends mehr verwendet und kein frischer Entwurf → sperren; die Datei geht
 * NC_MEDIA_KEEP nach dem Sperren, frühestens so lange nach dem ersten Lauf. Was noch an einem Beitrag steht (auch aufbewahrt), bleibt. → [gesperrt, gelöscht]
 */
function nc_media_cleanup(int $max = 500, ?int $now = null): array {
    $now ??= time(); $db = nc_db(); $locked = 0; $gone = 0; $max = max(1, $max);
    $since = (int)setting('nc_media_clean_since', '0');
    if ($since <= 0) { $since = $now; set_setting('nc_media_clean_since', (string)$now); }
    $st = $db->prepare('SELECT * FROM comm_media WHERE id > ? ORDER BY id LIMIT ' . $max); $st->execute([setting('nc_media_clean_pos', '')]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC); $used = null;
    foreach ($rows as $m) {
        $id = (string)$m['id']; $f = nc_dir() . '/' . $id . '.bin'; $rej = $m['status'] === 'rejected';
        if ((int)$m['created'] > $now - NC_DRAFT_SECONDS) continue;
        if ($rej && ($now < $since + NC_MEDIA_KEEP || !is_file($f) || (int)filemtime($f) > $now - NC_MEDIA_KEEP)) continue;   // schon weg oder Frist läuft
        if ($used === null) {   // einmal je Lauf alle Bildlisten lesen, statt je Bild alle Beiträge zu durchsuchen
            $used = nc_media_of('1 = 1', []);
            foreach ($db->query("SELECT avatar, banner FROM comm_profiles WHERE avatar <> '' OR banner <> ''")->fetchAll(PDO::FETCH_NUM) as $p) foreach ($p as $x) $used[(string)$x] = 0;
        }
        if (isset($used[$id])) continue;
        if (!$rej) {
            $db->prepare("UPDATE comm_media SET status = 'rejected' WHERE id = ?")->execute([$id]);
            if (nc_media_state($id, (string)$m['owner'], false) === 2) { $db->prepare('UPDATE comm_media SET status = ? WHERE id = ?')->execute([$m['status'], $id]); continue; }   // eben erst verwendet
            if (is_file($f)) @touch($f, $now);   // ab hier zählt die Frist
            $locked++;
        } else {   // direkt vor dem Löschen frisch nachsehen: Sperre inzwischen zurückgenommen, weil das Bild neu verwendet wird?
            $m = nc_media_row($id);
            if (!$m || $m['status'] !== 'rejected' || nc_media_state($id, (string)$m['owner'], false) === 2) continue;
            if (@unlink($f)) $gone++;
        }
    }
    set_setting('nc_media_clean_pos', count($rows) < $max ? '' : (string)$rows[count($rows) - 1]['id']);
    return [$locked, $gone];
}
/** Kopfzeilen für die Auslieferung: 18+ nie zwischenspeichern, sonst vor jeder Anzeige nachfragen (Gelöschtes verschwindet sofort) → true = 304, nichts senden */
function nc_media_headers(string $id, string $mime, string $rating): bool {
    header('Content-Type: ' . $mime); header('X-Content-Type-Options: nosniff');
    if ($rating !== 'sfw') { header('Cache-Control: private, no-store'); return false; }
    $tag = '"' . $id . '"';
    header('Cache-Control: private, no-cache'); header('ETag: ' . $tag);
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) !== $tag) return false;
    http_response_code(304);
    return true;
}
/**
 * Hängt das Bild nur an ausgeblendeten bzw. wartenden Beiträgen, sehen es nur die Urheber:in und die dafür zuständige Moderation; bei offenem
 * Verdacht „minderjährig“ nur die 18+-Moderation (wie bei den übrigen dort zurückgehaltenen Bildern).
 */
function nc_media_need_shown(array $who, array $m): void {
    $id = (string)$m['id'];
    // der Regelfall zuerst, über die Indizes: ein Profil oder sichtbarer Beitrag der Person, der das Bild gehört
    $shown = function (string $sql, array $a): bool { $st = nc_db()->prepare($sql); $st->execute($a); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0; };
    if ($shown('SELECT COUNT(*) FROM comm_profiles WHERE vrc_id = ? AND (avatar = ? OR banner = ?)', [$m['owner'], $id, $id])) return;
    if ($shown("SELECT 1 FROM comm_posts WHERE author = ? AND status = 'visible' AND media LIKE ? LIMIT 1", [$m['owner'], '%"' . $id . '"%'])) return;
    if ($shown('SELECT COUNT(*) FROM comm_profiles WHERE avatar = ? OR banner = ?', [$id, $id])) return;
    $st = nc_db()->prepare("SELECT * FROM comm_posts WHERE media LIKE ? AND status <> 'deleted'"); $st->execute(['%"' . $id . '"%']);
    $posts = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($posts as $p) if ($p['status'] === 'visible') return;
    if (setting('gwf_schema', '0') !== '0') foreach ($posts as $p) if (gwf_comm_suspect((int)$p['id'])) {
        if (nc_mod18($who)) return;
        throw new NcError('Bild nicht gefunden.');
    }
    if ($m['owner'] === $who['vrc_id'] || ($m['status'] === 'pending' && $who['_mod'])) return;
    require_once __DIR__ . '/rooms.php';
    foreach ($posts as $p) if ((!empty($who['_mod']) && (rm_is_public_post($p) || nc_room_escalated($p))) || rm_can_mod_post($who, $p)) return;
    throw new NcError('Bild nicht gefunden.');
}
/** Beitrag aus einem Community-Raum, dessen Urheber:in dort selbst moderiert: über Meldungen dazu entscheidet (auch) die Zentrale */
function nc_room_escalated(array $p): bool {
    require_once __DIR__ . '/rooms.php';
    if (rm_is_public_post($p)) return false;
    $r = rm_of_post($p);
    if (!$r || !$r['server'] || $r['enc']) return false;
    try { return rm_access(['vrc_id' => (string)$p['author'], '_mod' => false, '_nsfw' => false], $r)['mod']; }   // nur die Rechte im Raum, kein 18+-Tor
    catch (Throwable $e) { error_log('nexus: Raum-Moderation – ' . get_class($e)); return true; }   // nicht prüfbar: lieber zusätzlich an die Zentrale
}
/** Bild ausliefern – mit Zugriffsprüfung (NSFW nur freigegeben, „pending“ nur für Besitzer und Moderatoren) */
function nc_media_get(array $who, string $id): array {
    $m = nc_media_row($id);
    if (!$m || $m['status'] === 'rejected') throw new NcError('Bild nicht gefunden.');
    require_once __DIR__ . '/gwfmod.php';
    if (gwf_comm_media_retained((string)$m['id'])) throw new NcError('Bild nicht gefunden.');   // zurückgehaltenes Original: für niemanden
    if (!nc_mod18($who) && gwf_comm_media_held((string)$m['id'])) throw new NcError('Bild nicht gefunden.');   // wegen einer 18+-Meldung ausgeblendet – auch an anderen Beiträgen und mit bekannter Adresse
    if ($m['rating'] === 'nsfw' && $m['status'] === 'pending' && $m['owner'] !== $who['vrc_id'] && !nc_mod18($who)) throw new NcError('Bild nicht gefunden.');
    if ($m['rating'] === 'nsfw') nc_need_nsfw($who);
    if ($m['status'] === 'pending' && $m['owner'] !== $who['vrc_id'] && !$who['_mod']) throw new NcError('Bild wartet auf Freigabe.');
    // Beitrag gelöscht → Bild weg, auch wenn die Datei noch liegt; frisch hochgeladen: nur die Person selbst und die Bild-Freigabe
    $s = nc_media_state((string)$m['id'], (string)$m['owner']);
    if ($s !== 2 && !(nc_media_draft($m, $s) && ($m['owner'] === $who['vrc_id'] || ($m['status'] === 'pending' && $who['_mod'])))) throw new NcError('Bild nicht gefunden.');
    if ($s === 2) nc_media_need_shown($who, $m);
    $f = nc_dir() . '/' . $m['id'] . '.bin';
    if (!is_file($f)) throw new NcError('Bild nicht gefunden.');
    return [$m['mime'], (string)file_get_contents($f), (string)$m['rating']];
}

// ---------- Beiträge ----------
/** Platzhalter eines gelöschten Kontos (konto_loeschen.php): leerer Beitrag ohne Autor, unter dem Antworten anderer erreichbar bleiben */
function nc_placeholder(array $p): bool { return $p['status'] === 'deleted' && (string)$p['author'] === ''; }
function nc_row(array $p, array $who, array $names): array {
    $media = json_decode($p['media'] ?: '[]', true) ?: []; $weg = nc_placeholder($p);
    return ['id' => (int)$p['id'], 'author' => $p['author'], 'name' => $weg ? 'Gelöschtes Konto' : ($names[$p['author']] ?? ''), 'rating' => $p['rating'], 'text' => $weg ? 'Beitrag gelöscht' : ($p['status'] === 'deleted' ? '' : $p['text']),
        'media' => $p['status'] === 'deleted' ? [] : $media, 'parent' => (int)$p['parent'], 'created' => (int)$p['created'], 'edited' => (int)$p['edited'], 'status' => $p['status'],
        'replies' => (int)($p['replies'] ?? 0), 'reactions' => $p['_reactions'] ?? [], 'mine' => $p['_mine'] ?? [], 'own' => $p['author'] === $who['vrc_id'], 'saved' => !empty($p['_saved']), 'tags' => $p['status'] === 'deleted' ? [] : nc_tags($p['text'])];
}
function nc_decorate(array $rows, array $who): array {
    if (!$rows) return [];
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $in = implode(',', $ids);
    $re = nc_db()->query("SELECT post_id, emoji, COUNT(*) AS n FROM comm_reactions WHERE post_id IN ($in) GROUP BY post_id, emoji")->fetchAll(PDO::FETCH_ASSOC);
    $mine = nc_db()->prepare("SELECT post_id, emoji FROM comm_reactions WHERE vrc_id = ? AND post_id IN ($in)"); $mine->execute([$who['vrc_id']]);
    $only = empty($who['_nsfw']) ? " AND rating = 'sfw'" : '';   // einzeln umgestufte Antworten: für alle ohne 18+-Freigabe auch nicht in der Zahl
    $rc = nc_db()->query("SELECT parent, COUNT(*) AS n FROM comm_posts WHERE parent IN ($in) AND status = 'visible'$only GROUP BY parent")->fetchAll(PDO::FETCH_KEY_PAIR);
    $authors = array_values(array_unique(array_map(fn($r) => $r['author'], $rows)));
    $q = nc_db()->prepare('SELECT vrc_id, display_name FROM nexus_accounts WHERE vrc_id IN (' . implode(',', array_fill(0, count($authors), '?')) . ')'); $q->execute($authors);
    $names = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    $sv = nc_db()->prepare("SELECT post_id FROM comm_saves WHERE vrc_id = ? AND post_id IN ($in)"); $sv->execute([$who['vrc_id']]);
    $saved = array_flip(array_map('intval', $sv->fetchAll(PDO::FETCH_COLUMN)));
    $by = []; foreach ($re as $r) $by[$r['post_id']][$r['emoji']] = (int)$r['n'];
    $my = []; foreach ($mine->fetchAll(PDO::FETCH_ASSOC) as $r) $my[$r['post_id']][] = $r['emoji'];
    // 9.6: Profilbild der Webseite (GhostNode ist die einzige Quelle) für Autorinnen mit verbundener GhostID – sonst fehlt avatar_url
    try { require_once __DIR__ . '/avatar.php'; $avs = av_urls_for_vrc($authors); } catch (Throwable $e) { $avs = []; }
    return array_map(function ($r) use ($by, $my, $rc, $who, $names, $saved, $avs) { $r['_reactions'] = $by[$r['id']] ?? []; $r['_mine'] = $my[$r['id']] ?? []; $r['replies'] = $rc[$r['id']] ?? 0; $r['_saved'] = isset($saved[(int)$r['id']]);
        $o = nc_row($r, $who, $names); if (isset($avs[strtolower((string)$r['author'])])) $o['avatar_url'] = $avs[strtolower((string)$r['author'])]; return $o; }, $rows);
}
/**
 * Feed: rating = sfw (Timeline) oder nsfw (eigener Feed, nur freigegeben).
 * 5.3: q = Volltextsuche, tag = #Hashtag, mode = following (nur Leute, denen ich folge) | saved (meine Merkliste)
 */
function nc_feed(array $who, string $rating, int $before = 0, string $author = '', array $opt = []): array {
    [$rsql, $rargs] = rm_feed_scope($who, $opt + ['author' => $author], $rating);   // 9.5 Chaträume: Raum (nur SFW) oder alter Feed
    if ($rating === 'nsfw') nc_need_nsfw($who); else $rating = 'sfw';
    $sql = "SELECT p.* FROM comm_posts p WHERE p.rating = ? AND p.parent = 0 AND (p.status = 'visible' OR (p.status = 'pending' AND p.author = ?)"
        . " OR (p.status = 'deleted' AND p.author = '' AND EXISTS (SELECT 1 FROM comm_posts k WHERE k.parent = p.id AND k.status = 'visible'" . (empty($who['_nsfw']) ? " AND k.rating = 'sfw'" : '') . ")))" . $rsql;   // letzteres: Platzhalter
    $args = array_merge([$rating, $who['vrc_id']], $rargs);
    if ($before > 0) { $sql .= ' AND p.id < ?'; $args[] = $before; }
    if ($author !== '' && nx_cid_ok(nx_cid_norm($author))) { $sql .= ' AND p.author = ?'; $args[] = nx_cid_norm($author); }
    $q = nc_cut((string)($opt['q'] ?? ''), 80);
    if ($q !== '') { $sql .= " AND p.text LIKE ? ESCAPE '\\'"; $args[] = '%' . addcslashes($q, '%_\\') . '%'; }
    $tag = nc_tag((string)($opt['tag'] ?? ''));
    if ($tag !== '') { $sql .= " AND (' ' || lower(p.text) || ' ') LIKE ? ESCAPE '\\'"; $args[] = '%#' . addcslashes($tag, '%_\\') . '%'; }
    $mode = (string)($opt['mode'] ?? '');
    if ($mode === 'following') { $sql .= ' AND p.author IN (SELECT target FROM comm_follows WHERE vrc_id = ?)'; $args[] = $who['vrc_id']; }
    if ($mode === 'saved') { $sql .= ' AND p.id IN (SELECT post_id FROM comm_saves WHERE vrc_id = ?)'; $args[] = $who['vrc_id']; }
    $st = nc_db()->prepare($sql . ' ORDER BY p.id DESC LIMIT 30');
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($tag !== '') $rows = array_values(array_filter($rows, fn($r) => in_array($tag, nc_tags($r['text']), true)));   // genau dieser Hashtag, nicht nur der Anfang
    return nc_decorate($rows, $who);
}
/** Hashtag normalisieren (ohne #, klein, Buchstaben/Ziffern/_) */
function nc_tag(string $t): string { $t = mb_strtolower(ltrim(trim($t), '#')); return preg_match('/^[\p{L}\p{N}_]{2,32}$/u', $t) ? $t : ''; }
function nc_tags(string $text): array {
    preg_match_all('/(?:^|[^\p{L}\p{N}_&#])#([\p{L}\p{N}_]{2,32})/u', $text, $m);
    return array_values(array_unique(array_map('mb_strtolower', $m[1])));
}
function nc_post_row(int $id): ?array { $st = nc_db()->prepare('SELECT * FROM comm_posts WHERE id = ?'); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
function nc_visible(array $who, array $p, bool $placeholder = false): void {   // $placeholder: nur zum Lesen des Verlaufs unter einem gelöschten Beitrag
    if ($p['rating'] === 'nsfw') nc_need_nsfw($who);
    $room = rm_of_post($p);   // 9.5: Raum lesen dürfen (Community-Räume nur Mitglieder, ausgeschlossen = kein Zugriff)
    if (!$room) throw new NcError('Beitrag nicht verfügbar.');
    $acc = rm_need($who, $room, 'read');
    if ($placeholder && nc_placeholder($p)) return;
    if ($p['status'] !== 'visible' && $p['author'] !== $who['vrc_id'] && (!$acc['mod'] || (nc_post_is18($p) && !nc_mod18($who)))) throw new NcError('Beitrag nicht verfügbar.');
}
function nc_thread(array $who, int $id): array {
    $p = nc_post_row($id);
    if (!$p) throw new NcError('Beitrag nicht gefunden.');
    nc_visible($who, $p, true);
    $st = nc_db()->prepare("SELECT * FROM comm_posts WHERE parent = ? AND (status = 'visible' OR author = ?)" . (empty($who['_nsfw']) ? " AND rating = 'sfw'" : '') . ' ORDER BY id LIMIT 200');   // 🔞 Antworten (einzeln umgestuft oder Beitrag zurück zu SFW) nur mit 18+-Freigabe
    $st->execute([$id, $who['vrc_id']]);
    return ['post' => nc_decorate([$p], $who)[0], 'replies' => nc_decorate($st->fetchAll(PDO::FETCH_ASSOC), $who)];
}
/**
 * R6b: Mikroblog des Hauptfeeds (Raum 0, SFW) – GhostSocials ist der Ort für kurze Beiträge. Eingefroren (Zentrale → Fediverse, Einstellung comm_microblog_frozen):
 * keine neuen Beiträge, Antworten, Bearbeitungen oder Reaktionen; alte Beiträge bleiben lesbar, Löschen und Melden bleiben möglich. Chaträume, Clubs und der
 * getrennte 18+-Feed sind nicht betroffen.
 */
function nc_microblog_frozen(): bool { return setting('comm_microblog_frozen', '0') === '1'; }
function nc_microblog_msg(): string {
    $u = '';
    try { require_once __DIR__ . '/../core/sitenav.php'; $u = (string)(sitenav_service_urls()['social'] ?? ''); } catch (Throwable $e) { $u = ''; }
    return 'Kurze Beiträge schreibst du jetzt in GhostSocials' . ($u !== '' ? ' (' . $u . ')' : '') . ' – hier bleiben die alten Beiträge nur lesbar.';
}
function nc_create(array $who, array $in): array {
    nc_can_post($who);
    $text = nc_cut((string)($in['text'] ?? ''), NC_MAX_TEXT);
    $media = array_values(array_unique(array_filter(array_map('strval', (array)($in['media'] ?? [])))));
    if ($text === '' && !$media) throw new NcError('Leerer Beitrag.');
    if (count($media) > 4) throw new NcError('Höchstens 4 Bilder.');
    $parent = (int)($in['parent'] ?? 0);
    $rating = ($in['rating'] ?? 'sfw') === 'nsfw' ? 'nsfw' : 'sfw';
    $pp = null;
    if ($parent) { $pp = nc_post_row($parent); if (!$pp || $pp['parent']) throw new NcError('Antwort nicht möglich.'); nc_visible($who, $pp); $rating = $pp['rating']; }   // Antworten erben die Einstufung
    [$room, $roomPid] = rm_before_post($who, $in, $pp);   // 9.5: Raum, Rechte, Langsam-Modus, Raten
    if ($roomPid === 0 && $rating === 'sfw' && nc_microblog_frozen()) throw new NcError(nc_microblog_msg());   // R6b
    if ($roomPid !== 0 && $rating === 'nsfw') throw new NcError('Chaträume sind nie 18+ – 18+-Beiträge gehören in den getrennten NSFW-Feed.');
    if ($rating === 'nsfw') nc_need_nsfw($who);
    $pending = false;
    foreach ($media as $m) {
        $row = nc_media_row($m);
        if (!$row || $row['owner'] !== $who['vrc_id'] || !nc_media_usable($row)) throw new NcError(nc_media_old($who, $m) ?: 'Unbekanntes Bild.');
        if ($row['rating'] === 'nsfw' && $rating !== 'nsfw') throw new NcError('NSFW-Bilder gehören in den NSFW-Feed.');
        if ($row['status'] === 'pending') $pending = true;
    }
    $n = nc_db()->prepare('SELECT COUNT(*) FROM comm_posts WHERE author = ? AND created > ?');
    $n->execute([$who['vrc_id'], time() - 3600]);
    if ((int)$n->fetchColumn() >= ($roomPid === 0 ? 60 : RM_RATE_HOUR) && !$who['_mod']) throw new NcError('Zu viele Beiträge – kurz Pause.');
    $verdict = $rating === 'sfw' ? rm_automod($who, $room, $text) : ['action' => 'none'];   // 9.5: Auto-Moderation (nur markieren/zurückhalten)
    $held = ($verdict['action'] ?? 'none') === 'hold' && !rm_access($who, $room)['mod'];
    $mentions = $rating === 'sfw' ? rm_mentions($who, $room, $text) : '';   // 9.5: @Name / @Rolle / @alle
    nc_db()->prepare('INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, ?, ?, ?, ?, ?, 0, ?, \'\', ?, ?)')
        ->execute([$who['vrc_id'], $rating, $text, json_encode($media), $parent, time(), $pending || $held ? 'pending' : 'visible', $roomPid, $mentions]);
    $id = (int)nc_db()->lastInsertId();
    foreach ($media as $m) if ((nc_media_row($m)['status'] ?? 'rejected') === 'rejected') {   // inzwischen gesperrt (gleichzeitig gelöscht): kein Beitrag ohne sein Bild
        nc_db()->prepare('DELETE FROM comm_posts WHERE id = ?')->execute([$id]);
        throw new NcError(nc_media_old($who, $m) ?: 'Unbekanntes Bild.');
    }
    rm_automod_queue($who, $room, $id, $held ? $verdict : (($verdict['action'] ?? '') === 'flag' ? $verdict : ['action' => 'none']), $text);
    if ($roomPid === 0) nc_ap($id, true);   // Fediverse nur wie bisher für den alten Feed
    if (!$pending && !$held) rm_live($room, 'new', $id);
    return ['post' => nc_decorate([nc_post_row($id)], $who)[0], 'msg' => $pending ? 'Gepostet – das NSFW-Bild wird vor dem Erscheinen von einem Moderator geprüft.' : ($held ? 'Gesendet – die Nachricht erscheint nach einer kurzen Prüfung durch die Moderation.' : 'Gepostet.')];
}
function nc_edit(array $who, int $id, string $text): array {
    $p = nc_post_row($id);
    if (!$p || $p['author'] !== $who['vrc_id'] || $p['status'] === 'deleted') throw new NcError('Nur eigene Beiträge.');
    require_once __DIR__ . '/gwfmod.php';
    if (gwf_comm_held($id)) throw new NcError('Der Beitrag ist ausgeblendet und lässt sich gerade nicht bearbeiten.');   // sonst ließe sich der gemeldete Text vor der Prüfung austauschen
    nc_can_post($who);
    $room = rm_of_post($p);
    if ((int)($p['room_id'] ?? 0) === 0 && $p['rating'] === 'sfw' && nc_microblog_frozen()) throw new NcError(nc_microblog_msg());   // R6b
    if ($room) { $acc = rm_need($who, $room, 'read'); if (!$acc['write']) throw new NcError($acc['why'] ?: 'Du kannst hier gerade nicht schreiben.'); }
    $text = nc_cut($text, NC_MAX_TEXT);
    $verdict = $room && $p['rating'] === 'sfw' ? rm_automod($who, $room, $text, false) : ['action' => 'none'];   // 9.5: auch Änderungen prüfen
    $held = ($verdict['action'] ?? 'none') === 'hold' && !rm_access($who, $room)['mod'];
    nc_db()->prepare('UPDATE comm_posts SET text = ?, edited = ?' . ($held ? ", status = 'pending'" : '') . ' WHERE id = ?')->execute([$text, time(), $id]);
    if ($room && ($verdict['action'] ?? 'none') !== 'none') rm_automod_queue($who, $room, $id, $verdict, $text);
    nc_ap($id);
    if ($room) rm_live_post($p, $held ? 'del' : 'edit');
    return ['post' => nc_decorate([nc_post_row($id)], $who)[0]];
}
function nc_delete(array $who, int $id): array {
    $p = nc_post_row($id);
    $zentrale = $p && !empty($who['_mod']) && nc_report_open($id) && nc_room_escalated($p);   // gemeldete Raum-Moderation
    if (!$p || ($p['author'] !== $who['vrc_id'] && ((!rm_can_mod_post($who, $p) && !$zentrale) || (nc_post_is18($p) && !nc_mod18($who))))) throw new NcError('Nur eigene Beiträge.');   // 9.5: Moderation je Raum
    require_once __DIR__ . '/gwfmod.php';
    $author = gwf_comm_is_author($who, $p);
    $keep = gwf_comm_before_delete($id, $author || gwf_comm_own($who, $id), $author);   // gemeldet bzw. ausgeblendet: die Bilder bleiben gesperrt; offener Fall → Inhalt bleibt aufbewahrt
    nc_db()->prepare("UPDATE comm_posts SET status = 'deleted'" . ($keep ? '' : ", text = '', media = '[]'") . ', rating = ? WHERE id = ?')->execute([nc_post_is18($p) ? 'nsfw' : 'sfw', $id]);   // SFW-Beitrag mit 18+-Bild: die Einstufung bleibt für Meldung und Protokoll erhalten
    $pics = nc_media_ids((string)$p['media']); nc_media_drop($pics, nc_report_open($id) ? array_fill_keys($pics, $id) : []);
    try { require_once __DIR__ . '/automod.php'; am_content_gone('room_msg', $id); } catch (Throwable $e) { /* egal */ }
    nc_ap($id);
    rm_live_post($p, 'del');
    if ($p['author'] !== $who['vrc_id']) nw_log($who['vrc_id'], 'Mod: Beitrag gelöscht', $p['author'], '#' . $id);
    return ['ok' => true, 'msg' => 'Gelöscht.'];
}
function nc_react(array $who, int $id, string $emoji): array {
    if (!in_array($emoji, NC_REACTIONS, true)) throw new NcError('Unbekannte Reaktion.');
    $p = nc_post_row($id);
    if (!$p) throw new NcError('Beitrag nicht gefunden.');
    nc_visible($who, $p);
    if ((int)($p['room_id'] ?? 0) === 0 && $p['rating'] === 'sfw' && nc_microblog_frozen()) throw new NcError(nc_microblog_msg());   // R6b
    $db = nc_db();
    $st = $db->prepare('DELETE FROM comm_reactions WHERE post_id = ? AND vrc_id = ? AND emoji = ?'); $st->execute([$id, $who['vrc_id'], $emoji]);
    if (!$st->rowCount()) $db->prepare('INSERT INTO comm_reactions (post_id, vrc_id, emoji, created) VALUES (?, ?, ?, ?)')->execute([$id, $who['vrc_id'], $emoji, time()]);
    return ['post' => nc_decorate([nc_post_row($id)], $who)[0]];
}
/** 🏳️‍🌈 Melde-Vorrang: Grund „Hass gegen queere oder Furry-Menschen“ (category=hate_queer oder genau dieser Text) → comm_reports.prio = 1, steht oben in der Warteschlange */
function nc_report(array $who, int $id, string $reason, string $category = ''): array {
    require_once __DIR__ . '/gcqueer.php'; gq_schema();
    $p = nc_post_row($id);
    if (!$p) throw new NcError('Beitrag nicht gefunden.');
    // durch die eigene Meldung ausgeblendet: noch einmal melden ist kein Fehler
    $st = nc_db()->prepare("SELECT COUNT(*) FROM comm_reports WHERE post_id = ? AND reporter = ? AND status = 'open'"); $st->execute([$id, $who['vrc_id']]);
    $again = (int)$st->fetchColumn(); $st->closeCursor();
    if ($again && $p['status'] === 'hidden' && setting('gwf_schema', '0') !== '0') { require_once __DIR__ . '/gwfmod.php'; if (gwf_comm_held($id)) return ['ok' => true, 'msg' => 'Schon gemeldet.']; }
    nc_visible($who, $p);
    $reason = nc_cut($reason, 300);
    if ($category === '' && trim($reason) === NC_MINOR_LABEL) $category = 'minor';   // Apps ohne Kategorie schicken genau den Text der Auswahl
    $prio = ($category === GQ_REPORT_HATE || mb_stripos($reason, GQ_REPORT_HATE_LABEL) === 0) ? 1 : 0;
    if ($prio && mb_stripos($reason, GQ_REPORT_HATE_LABEL) !== 0) $reason = nc_cut(GQ_REPORT_HATE_LABEL . ($reason !== '' ? ' – ' . $reason : ''), 300);
    if ($category === 'minor') {   // die Kategorie wird nicht gespeichert – der Grund muss sie tragen, sonst ginge die Dringlichkeit verloren
        require_once __DIR__ . '/gwfmod.php';
        if (!gwf_urgent_text($reason)) $reason = nc_cut('Verdacht auf Minderjährige' . ($reason !== '' ? ' – ' . $reason : ''), 300);
    }
    if ($reason === '') throw new NcError('Bitte kurz den Grund angeben.');
    if ($prio) {   // Bremse: Vorrang nur ordnet die Warteschlange (blendet nichts zusätzlich aus); wer ihn massenhaft setzt, fällt in die normale Reihenfolge
        $pc = nc_db()->prepare("SELECT COUNT(*) FROM comm_reports WHERE reporter = ? AND prio = 1 AND status = 'open' AND created > ?"); $pc->execute([$who['vrc_id'], time() - 86400]);
        if ((int)$pc->fetchColumn() >= GQ_PRIO_PER_DAY) $prio = 0;
    }
    $ex = nc_db()->prepare("SELECT * FROM comm_reports WHERE post_id = ? AND reporter = ? AND status = 'open' ORDER BY id LIMIT 1"); $ex->execute([$id, $who['vrc_id']]);
    $old = $ex->fetch(PDO::FETCH_ASSOC) ?: null; $ex->closeCursor();
    // dringende Meldung: Verdacht „minderjährig“ immer an die Zentrale (Fall + Hinweis, gleich welche Einstufung und wo), Vorrang nur zu öffentlichen
    // 18+-Beiträgen – neutraler Hinweis, ändert die Antwort nicht.
    // Erst NACH dem Eintragen: der Hinweis zählt je Empfänger:in die offenen Meldungen, die sie oder ihn nicht selbst angehen.
    $hint = function () use ($who, $p, $reason, $category, $prio, $old): void {
        try {
            require_once __DIR__ . '/gwfmod.php';
            // ausdrücklich gewählter Grund: sofort ausblenden mit Frist (Bremse wie in der internen Ansicht); Treffer im freien Text: nur der Fall
            if (gwf_urgent_text($reason, $category)) gwf_comm_minor_case($p, $who, $category === 'minor');
            gwf_comm_report_urgent($p, $reason, $category, $prio, $old);
        } catch (Throwable $e) { error_log('nexus report: ' . get_class($e)); }
    };
    if ($old) {
        if ($prio) nc_db()->prepare("UPDATE comm_reports SET prio = 1 WHERE post_id = ? AND reporter = ? AND status = 'open'")->execute([$id, $who['vrc_id']]);
        $hint();
        return ['ok' => true, 'msg' => 'Schon gemeldet.'];
    }
    nc_db()->prepare("INSERT INTO comm_reports (post_id, reporter, reason, created, status, resolver, result, prio) VALUES (?, ?, ?, ?, 'open', '', '', ?)")->execute([$id, $who['vrc_id'], $reason, time(), $prio]);
    $hint();
    rm_after_report($p);   // 9.5: Meldeschwelle → ausblenden bis zur Prüfung
    return ['ok' => true, 'msg' => 'Gemeldet – danke! Ein Moderator sieht es sich an.'];
}

// ---------- Moderation ----------
/** Offene Meldungen, wartende Beiträge und Bilder, Sperren, Protokoll – 18+-Einträge nur für wirksame 18+-Moderatoren (nc_mod18), sonst fehlen sie ganz; Format immer gleich */
function nc_mod_queue(array $who): array {
    nc_require_mod($who);
    require_once __DIR__ . '/gcqueer.php'; gq_schema();
    $db = nc_db();
    $m18 = nc_mod18($who); $sfw = $m18 ? '' : " AND rating = 'sfw'"; $sfwP = $m18 ? '' : " AND p.rating = 'sfw'";
    $pub = rm_in(rm_public_pids());   // 9.5: Community-Räume moderiert ihr eigenes Team – nie die globale Community-Moderation
    $all = $db->query("SELECT r.*, p.author, p.rating, p.text, p.status AS post_status, p.media, p.room_id FROM comm_reports r JOIN comm_posts p ON p.id = r.post_id WHERE r.status = 'open'$sfwP ORDER BY r.prio DESC, r.id LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    $public = array_map('intval', rm_public_pids());
    // Community-Räume nur, wenn die gemeldete Person dort selbst moderiert
    $reports = array_slice(nc_reports_foreign($who, array_values(array_filter($all, fn(array $x) => in_array((int)$x['room_id'], $public, true) || nc_room_escalated($x)))), 0, 200);
    $pending = $db->query("SELECT * FROM comm_posts WHERE status = 'pending' AND room_id IN ($pub)$sfw ORDER BY id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    $media = nc_media_waiting($db->query("SELECT id, owner, mime, size, rating, created FROM comm_media WHERE status = 'pending'$sfw ORDER BY created LIMIT 200")->fetchAll(PDO::FETCH_ASSOC));
    if (!$m18) { $ok = fn(array $x) => !nc_post_is18($x); $reports = array_values(array_filter($reports, $ok)); $pending = array_values(array_filter($pending, $ok)); }
    require_once __DIR__ . '/gwfmod.php';   // gemeldete Beiträge, die die moderierende Person selbst betreffen, fehlen für sie ganz
    $reports = array_values(array_filter($reports, fn(array $x) => !gwf_comm_own($who, (int)$x['post_id'])));
    $pending = array_values(array_filter($pending, fn(array $x) => !gwf_comm_own($who, (int)$x['id'])));
    // zurückgehaltene Originale gelöschter Beiträge zeigt auch die Community-Moderation nicht
    $reports = array_map(fn(array $x) => $x['post_status'] === 'deleted' && gwf_comm_retained((int)$x['post_id']) ? ['text' => '', 'media' => '[]'] + $x : $x, $reports);
    $sanctions = $db->query('SELECT * FROM comm_sanctions WHERE banned = 1 OR mute_until > ' . time())->fetchAll(PDO::FETCH_ASSOC);
    $log = nc_log_foreign($who, $db->query("SELECT * FROM warn_log WHERE action LIKE 'Mod:%' ORDER BY id DESC LIMIT " . ($m18 ? 200 : 600))->fetchAll(PDO::FETCH_ASSOC));
    if (!$m18) $log = array_slice(nc_log_sfw($log), 0, 200);
    $log = nc_log_own($log, $who);
    return ['reports' => $reports, 'pending' => nc_decorate($pending, $who), 'media' => $media, 'sanctions' => $sanctions, 'log' => $log];
}
function nc_mod(array $who, string $do, array $in): array {
    nc_require_mod($who);
    $db = nc_db();
    $id = (int)($in['id'] ?? 0);
    $note = nc_cut((string)($in['note'] ?? ''), 300);
    $p = $id ? nc_post_row($id) : null;
    $m18 = nc_mod18($who); $mine = $p && nc_own_reported($who, $p);
    if ($p && !$m18 && nc_post_is18($p)) $p = null;   // 🔞 ohne 18+-Moderator: wie „nicht gefunden“ – für jede Aktion
    if ($do === 'media_ok' && (nc_media_row((string)($in['media'] ?? ''))['status'] ?? '') === 'rejected') throw new NcError('Bild nicht gefunden.');   // Gesperrtes bleibt gesperrt
    if ($p && $mine && in_array($do, ['unhide', 'approve'], true)) throw new NcError(GWF_OWN_TEXT);
    if ($p && $p['status'] !== 'deleted' && in_array($do, ['unhide', 'approve'], true)) { require_once __DIR__ . '/gwfmod.php'; if (gwf_comm_unhide_blocked($who, $id)) throw new NcError(NC_HELD_TEXT); }   // eigenen gemeldeten Beitrag zeigt nur jemand anderes wieder
    if ($p && !rm_is_public_post($p) && !(nc_report_open($id) && nc_room_escalated($p))) throw new NcError('Diese Nachricht gehört zu einem Community-Raum – dort moderiert dessen Team.');   // 9.5
    if ($p && in_array($do, ['hide', 'unhide', 'approve'], true)) { require_once __DIR__ . '/gwfmod.php'; gwf_comm_guard($who, $id); }   // gemeldeter eigener 18+-Beitrag: entscheidet jemand anderes
    if ($p && $p['status'] !== 'deleted' && in_array($do, ['hide', 'unhide', 'approve'], true)) { try { require_once __DIR__ . '/automod.php'; am_resolved('room_msg', $id, $do !== 'hide', 'app'); } catch (Throwable $e) { /* egal */ } rm_live_post($p, $do === 'hide' ? 'del' : 'new'); }
    switch ($do) {
        case 'hide': case 'unhide': case 'approve':
            if (!$p || $p['status'] === 'deleted') throw new NcError('Beitrag nicht gefunden.');   // Gelöschtes wird nie wieder sichtbar
            $db->prepare('UPDATE comm_posts SET status = ?, mod_note = ? WHERE id = ?')->execute([$do === 'hide' ? 'hidden' : 'visible', $note, $id]);
            if ($do === 'approve') foreach (json_decode($p['media'] ?: '[]', true) ?: [] as $m) $db->prepare("UPDATE comm_media SET status = 'ok' WHERE id = ? AND status <> 'rejected'")->execute([$m]);
            nw_log($who['vrc_id'], 'Mod: Beitrag ' . ['hide' => 'ausgeblendet', 'unhide' => 'wieder sichtbar', 'approve' => 'freigegeben'][$do], $p['author'], '#' . $id . ($note ? ' – ' . $note : ''));
            nc_ap($id);
            break;
        case 'nsfw':   // falsch als SFW gepostet → in den NSFW-Feed (inkl. Antworten und Bilder)
            if (!$p) throw new NcError('Beitrag nicht gefunden.');
            // rated_by_mod zuerst setzen (MySQL wertet SET von links aus): was die Person nicht selbst als 18+ eingestuft hat, bleibt aus der gemeinsamen Ansicht
            $db->prepare("UPDATE comm_posts SET rated_by_mod = CASE WHEN rating <> 'nsfw' THEN 1 ELSE rated_by_mod END, rating = 'nsfw' WHERE id = ? OR parent = ?")->execute([$id, $id]);
            $rm = $db->prepare('SELECT media FROM comm_posts WHERE id = ? OR parent = ?'); $rm->execute([$id, $id]);
            foreach ($rm->fetchAll(PDO::FETCH_COLUMN) as $ms) foreach (json_decode((string)$ms ?: '[]', true) ?: [] as $m) $db->prepare("UPDATE comm_media SET rating = 'nsfw' WHERE id = ?")->execute([$m]);
            nw_log($who['vrc_id'], 'Mod: als NSFW umgestuft', $p['author'], '#' . $id);
            require_once __DIR__ . '/gwfmod.php'; gwf_comm_adopt($id);
            nc_ap($id);   // 18+ → sofort Delete im Fediverse
            break;
        case 'delete':
            $r = nc_delete($who, $id);
            if ($p && $p['author'] !== $who['vrc_id'] && !$mine) $db->prepare("UPDATE comm_reports SET status = 'done', resolver = ?, result = 'delete' WHERE post_id = ? AND status = 'open'")->execute([$who['vrc_id'], $id]);   // eigener Beitrag: Meldung bleibt offen
            require_once __DIR__ . '/gwfmod.php'; gwf_comm_decided($id, 'delete', $m18, $who);
            return $r;
        case 'media_ok': case 'media_reject':
            $m = nc_media_row((string)($in['media'] ?? ''));
            require_once __DIR__ . '/gwfmod.php';
            if (!$m || (!$m18 && $m['rating'] !== 'sfw') || gwf_comm_media_retained((string)$m['id'])) throw new NcError('Bild nicht gefunden.');
            // offener Verdacht oder eigener gemeldeter Beitrag: an diesem Bild ändert die Community-Moderation nichts
            $st = $db->prepare('SELECT * FROM comm_posts WHERE media LIKE ?'); $st->execute(['%"' . $m['id'] . '"%']);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $pp) {
                if (nc_own_reported($who, $pp)) throw new NcError(GWF_OWN_TEXT);
                if (setting('gwf_schema', '0') !== '0' && gwf_comm_suspect((int)$pp['id'])) throw new NcError('Bild nicht gefunden.');
            }
            $db->prepare('UPDATE comm_media SET status = ? WHERE id = ?')->execute([$do === 'media_ok' ? 'ok' : 'rejected', $m['id']]);
            if ($do === 'media_reject') {
                $gemeldet = nc_media_reported('media LIKE ?', ['%"' . $m['id'] . '"%']);
                $f = nc_dir() . '/' . $m['id'] . '.bin';
                // gemeldet (auch nur bei der Community): nur sperren, die Datei bleibt – das Aufräumen löscht sie, wenn die Meldung entschieden ist
                if (!isset($gemeldet[(string)$m['id']])) @unlink($f);
                elseif (is_file($f)) { nc_media_note((string)$m['id'], $gemeldet[(string)$m['id']]); @touch($f); }
            }
            // Beiträge, deren Bilder jetzt alle geprüft sind, erscheinen
            foreach ($db->query("SELECT id, rating, media FROM comm_posts WHERE status = 'pending'")->fetchAll(PDO::FETCH_ASSOC) as $pp) {
                $ms = json_decode($pp['media'] ?: '[]', true) ?: [];
                if (!in_array($m['id'], $ms, true)) continue;
                if (!$m18 && nc_post_is18(['rating' => $pp['rating'], 'media' => $pp['media']])) continue;
                $left = 0; foreach ($ms as $x) { $r = nc_media_row($x); if ($r && $r['status'] === 'pending') $left++; }
                if (!$left) { $db->prepare("UPDATE comm_posts SET status = 'visible', media = ? WHERE id = ?")->execute([json_encode(array_values(array_filter($ms, function ($x) { $r = nc_media_row($x); return $r && $r['status'] === 'ok'; }))), $pp['id']]); nc_ap((int)$pp['id']); }
            }
            nw_log($who['vrc_id'], $do === 'media_ok' ? 'Mod: Bild freigegeben' : 'Mod: Bild abgelehnt', $m['owner'], $m['id']);
            break;
        case 'mute': case 'ban': case 'unban':
            $via = '';
            if (trim((string)($in['vrc_id'] ?? '')) !== '') [$target, $via] = nc_resolve_target((string)$in['vrc_id']);   // Kennung oder @Benutzername
            else $target = strtolower((string)($p['author'] ?? ''));   // Autor des Beitrags (immer eine Kennung, nie ein Name)
            if ($via !== '') $note = nc_cut($via . ($note !== '' ? ' · ' . $note : ''), 300);   // Protokoll nennt Eingabe + aufgelöste Person
            if (!nx_cid_ok($target)) throw new NcError('Ungültige Kennung.');   // auch GhostID-Konten (gn_…) sanktionierbar
            if (nw_is_owner($target)) throw new NcError('Die Besitzerin kann nicht gesperrt werden.');
            if ($target === $who['vrc_id']) throw new NcError('Dich selbst kannst du nicht sperren.');
            foreach (nc_person_ids($target) as $al) {   // auch über die andere Kennung derselben Person: nie die Besitzerin, nie man selbst
                if (nw_is_owner($al)) throw new NcError('Die Besitzerin kann nicht gesperrt werden.');
                if ($al === strtolower((string)$who['vrc_id'])) throw new NcError('Dich selbst kannst du nicht sperren.');
            }
            if (nc_mod_rank($who) < 2 && !nw_is_owner((string)$who['vrc_id']) && nc_target_is_mod($target))   // Rangordnung: Mods sperren keine Mods
                throw new NcError('Andere Moderatoren können nur Admins der Zentrale oder die Besitzerin sperren.');
            if (!empty($who['_uid'])) nc_rank_guard((int)$who['_uid'], $target);   // Zentrale: nur Konten unter dem eigenen Rang
            // 🔞 Sperre aus einem 18+-Eintrag heraus: die Notiz steht nur an der Zeile des Beitrags (nc_log_sfw), nicht in der Liste der Sperren, die alle Mods sehen
            $src = $p ?? (!empty($in['report']) ? nc_report_post((int)$in['report']) : null);
            if ($m18 && $src && $note !== '' && nc_post_is18($src)) { nw_log($who['vrc_id'], 'Mod: Beitrag – Notiz zur Sperre', $target, '#' . (int)$src['id'] . ' – ' . $note); $note = $via; }
            $s = nc_sanction($target);   // über alle Kennungen der Person (VRChat-ID ↔ gn_<Konto>)
            $mute = $do === 'mute' ? time() + max(1, min(24 * 90, (int)($in['hours'] ?? 24))) * 3600 : ($do === 'unban' ? 0 : (int)$s['mute_until']);
            $ban = $do === 'ban' ? 1 : ($do === 'unban' ? 0 : (int)$s['banned']);
            // eine Zeile je Person: Einträge unter den anderen Kennungen fallen in diese zusammen (Aufheben hebt so auch die der anderen Kennung auf)
            $al = nc_person_ids($target);
            $db->prepare('DELETE FROM comm_sanctions WHERE vrc_id IN (' . implode(',', array_fill(0, count($al), '?')) . ')')->execute($al);
            $db->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$target, $mute, $ban, $note, $who['vrc_id'], time()]);
            nw_log($who['vrc_id'], 'Mod: ' . ['mute' => 'stummgeschaltet', 'ban' => 'gesperrt', 'unban' => 'Sperre aufgehoben'][$do], $target, $note . ($do === 'mute' ? ' bis ' . date('d.m.Y H:i', $mute) : ''));
            nc_ap(0, false, $target);   // gesperrt → im Fediverse wie ausgeschaltet (Delete(Actor))
            break;
        case 'wnote_del':   // 3.2: NSFW-Weltbeschreibung entfernen
            $w = nc_world_id((string)($in['world'] ?? '')); $a = nx_cid_norm((string)($in['vrc_id'] ?? ''));
            $wd = $m18 ? $db->prepare('DELETE FROM comm_world_notes WHERE world_id = ? AND author = ?') : null;   // immer 18+
            if ($wd) $wd->execute([$w, $a]);
            if (!$wd || !$wd->rowCount()) throw new NcError('Weltbeschreibung nicht gefunden.');
            nw_log($who['vrc_id'], 'Mod: Weltbeschreibung entfernt', $a, $w . ($note ? ' – ' . $note : ''));
            break;
        case 'resolve':
            $rp = nc_report_post((int)($in['report'] ?? 0));
            if (!$rp || (!$m18 && nc_post_is18($rp)) || nc_own_reported($who, $rp)) throw new NcError('Meldung nicht gefunden.');
            $db->prepare("UPDATE comm_reports SET status = 'done', resolver = ?, result = ? WHERE id = ?")->execute([$who['vrc_id'], $note ?: 'erledigt', (int)($in['report'] ?? 0)]);
            nw_log($who['vrc_id'], 'Mod: Meldung erledigt', '', '#' . (int)($in['report'] ?? 0));
            break;
        default: throw new NcError('Unbekannte Aktion.');
    }
    // Umgestuft ohne 18+-Recht: Alle Meldungen bleiben offen – ab jetzt kann nur noch die berechtigte Moderation den Beitrag prüfen
    $offen = $do === 'nsfw' && !$m18;
    if ($p && in_array($do, ['hide', 'unhide', 'approve'], true)) { require_once __DIR__ . '/gwfmod.php'; gwf_comm_decided($id, $do, $m18, $who); }   // beide Stellen gleich halten
    if (in_array($do, ['hide', 'nsfw'], true) && $id && !$offen && !$mine) $db->prepare("UPDATE comm_reports SET status = 'done', resolver = ?, result = ? WHERE post_id = ? AND status = 'open'")->execute([$who['vrc_id'], $do, $id]);
    return ['ok' => true, 'msg' => 'Erledigt.'];
}

// ---------- 5.3: Merken, Folgen, Trends, Antworten an mich ----------
function nc_save(array $who, int $id, bool $on): array {
    $p = nc_post_row($id);
    if (!$p || $p['parent']) throw new NcError('Beitrag nicht gefunden.');
    nc_visible($who, $p);
    if ($on) {
        $n = nc_db()->prepare('SELECT COUNT(*) FROM comm_saves WHERE vrc_id = ?'); $n->execute([$who['vrc_id']]);
        if ((int)$n->fetchColumn() >= 500) throw new NcError('Merkliste ist voll (500).');
        nc_db()->prepare('INSERT OR IGNORE INTO comm_saves (vrc_id, post_id, created) VALUES (?, ?, ?)')->execute([$who['vrc_id'], $id, time()]);
    } else nc_db()->prepare('DELETE FROM comm_saves WHERE vrc_id = ? AND post_id = ?')->execute([$who['vrc_id'], $id]);
    return ['saved' => $on, 'msg' => $on ? 'Gemerkt.' : 'Nicht mehr gemerkt.'];
}
function nc_follow(array $who, string $target, bool $on): array {
    $target = nx_cid_norm($target);
    if (!nx_cid_ok($target) || $target === $who['vrc_id']) throw new NcError('Ungültige Person.');
    if ($on) {
        if (!nx_account($target)) throw new NcError('Diese Person hat (noch) kein Nexus-Konto.');
        $n = nc_db()->prepare('SELECT COUNT(*) FROM comm_follows WHERE vrc_id = ?'); $n->execute([$who['vrc_id']]);
        if ((int)$n->fetchColumn() >= 1000) throw new NcError('Du folgst schon 1000 Leuten.');
        $st = nc_db()->prepare('INSERT OR IGNORE INTO comm_follows (vrc_id, target, created) VALUES (?, ?, ?)'); $st->execute([$who['vrc_id'], $target, time()]);
    } else { $st = nc_db()->prepare('DELETE FROM comm_follows WHERE vrc_id = ? AND target = ?'); $st->execute([$who['vrc_id'], $target]); }
    require_once __DIR__ . '/gchooks.php'; gch_fire('follow', (string)$who['vrc_id'], $target, $on, $st->rowCount() > 0);
    return ['following' => $on, 'msg' => $on ? 'Du folgst jetzt.' : 'Nicht mehr gefolgt.'];
}
function nc_follows(array $who): array {
    $st = nc_db()->prepare('SELECT f.target AS vrc_id, a.display_name AS name, f.created FROM comm_follows f LEFT JOIN nexus_accounts a ON a.vrc_id = f.target WHERE f.vrc_id = ? ORDER BY f.created DESC LIMIT 1000');
    $st->execute([$who['vrc_id']]);
    return ['items' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
/** Trends der letzten 7 Tage: Hashtags, meistbeachtete Beiträge, aktive Leute (nur SFW, außer der Feed ist nsfw und freigegeben) */
function nc_trends(array $who, string $rating = 'sfw'): array {
    if ($rating === 'nsfw') nc_need_nsfw($who); else $rating = 'sfw';
    $since = time() - 7 * 86400;
    $pub = rm_in(rm_public_pids());   // 9.5: nur öffentliche Räume
    $st = nc_db()->prepare("SELECT text FROM comm_posts WHERE rating = ? AND status = 'visible' AND created > ? AND room_id IN ($pub) ORDER BY id DESC LIMIT 2000");
    $st->execute([$rating, $since]);
    $tags = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) foreach (nc_tags((string)$t) as $g) $tags[$g] = ($tags[$g] ?? 0) + 1;
    arsort($tags);
    $tp = nc_db()->prepare("SELECT p.*, (SELECT COUNT(*) FROM comm_reactions r WHERE r.post_id = p.id) + 2 * (SELECT COUNT(*) FROM comm_posts c WHERE c.parent = p.id AND c.status = 'visible') AS score
        FROM comm_posts p WHERE p.rating = ? AND p.parent = 0 AND p.status = 'visible' AND p.created > ? AND p.room_id IN ($pub) ORDER BY score DESC, p.id DESC LIMIT 5");
    $tp->execute([$rating, $since]);
    $top = array_values(array_filter($tp->fetchAll(PDO::FETCH_ASSOC), fn($r) => (int)$r['score'] > 0));
    $pp = nc_db()->prepare("SELECT p.author AS vrc_id, a.display_name AS name, COUNT(*) AS n FROM comm_posts p LEFT JOIN nexus_accounts a ON a.vrc_id = p.author
        WHERE p.rating = ? AND p.status = 'visible' AND p.created > ? AND p.room_id IN ($pub) GROUP BY p.author ORDER BY n DESC LIMIT 5");
    $pp->execute([$rating, $since]);
    $out = [];
    foreach (array_slice($tags, 0, 10, true) as $g => $n) $out[] = ['tag' => (string)$g, 'n' => $n];
    return ['tags' => $out, 'top' => nc_decorate($top, $who), 'people' => array_map(fn($r) => ['vrc_id' => $r['vrc_id'], 'name' => (string)$r['name'], 'n' => (int)$r['n']], $pp->fetchAll(PDO::FETCH_ASSOC))];
}
/** Antworten auf meine Beiträge (neueste zuerst) + Zahl der ungelesenen; seen=1 setzt den Lesestand */
function nc_inbox(array $who, bool $markSeen = false): array {
    $st = nc_db()->prepare("SELECT r.* FROM comm_posts r JOIN comm_posts p ON p.id = r.parent
        WHERE p.author = ? AND r.author != ? AND r.status = 'visible' AND (r.rating = 'sfw' OR ?) ORDER BY r.id DESC LIMIT 40");
    $st->execute([$who['vrc_id'], $who['vrc_id'], $who['_nsfw'] ? 1 : 0]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $s = nc_db()->prepare('SELECT replies_seen FROM comm_seen WHERE vrc_id = ?'); $s->execute([$who['vrc_id']]);
    $seen = (int)$s->fetchColumn();
    $unread = count(array_filter($rows, fn($r) => (int)$r['id'] > $seen));
    if ($markSeen && $rows) nc_db()->prepare('INSERT INTO comm_seen (vrc_id, replies_seen) VALUES (?, ?) ON CONFLICT(vrc_id) DO UPDATE SET replies_seen = excluded.replies_seen')->execute([$who['vrc_id'], (int)$rows[0]['id']]);
    return ['items' => nc_decorate($rows, $who), 'unread' => $unread, 'seen' => $seen];
}

// ---------- 6.0 (18+): Profil-Anfragen, Verbindungen, Kompatibilität, Consent-Check ----------
const NC_REQ_DAYS = 14;
function nc_pair(string $a, string $b): array { return strcmp($a, $b) < 0 ? [$a, $b] : [$b, $a]; }
function nc_connected(string $a, string $b): bool {
    if ($a === $b) return true;
    $st = nc_db()->prepare("SELECT 1 FROM comm_requests WHERE status = 'accepted' AND ((from_id = ? AND to_id = ?) OR (from_id = ? AND to_id = ?)) LIMIT 1");
    $st->execute([$a, $b, $b, $a]);
    return (bool)$st->fetchColumn();
}
/** Stand zwischen zwei Personen: none | sent | received | connected (+ Anfrage-ID) */
function nc_link_state(string $me, string $other): array {
    $st = nc_db()->prepare("SELECT * FROM comm_requests WHERE ((from_id = ? AND to_id = ?) OR (from_id = ? AND to_id = ?)) AND (status = 'accepted' OR (status = 'pending' AND expires > ?)) ORDER BY id DESC LIMIT 1");
    $st->execute([$me, $other, $other, $me, time()]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['state' => 'none'];
    if ($r['status'] === 'accepted') return ['state' => 'connected', 'id' => (int)$r['id']];
    return ['state' => $r['from_id'] === $me ? 'sent' : 'received', 'id' => (int)$r['id']];
}
/** Darf diese Person 18+-Anfragen bekommen? (Verified 18+, NSFW an, nicht gesperrt, offen für Kontakt) */
function nc_req_target(string $id): array {
    $acc = nx_account($id);
    if (!$acc || !empty($acc['banned']) || !nx_nsfw_allowed($acc)) throw new NcError('Diese Person kann gerade keine 18+-Anfragen bekommen.');
    $st = nc_db()->prepare('SELECT nsfw_facts FROM comm_profiles WHERE vrc_id = ?'); $st->execute([$id]);
    $nf = json_decode((string)$st->fetchColumn(), true) ?: [];
    if (($nf['open_contact'] ?? '') === 'no' || ($nf['visibility'] ?? '') === 'hidden') throw new NcError('Diese Person nimmt gerade keine Anfragen an.');
    return $acc;
}
function nc_req_send(array $who, string $to, string $message, string $limits = ''): array {
    nc_need_nsfw($who); nc_can_post($who);
    $to = strtolower(trim($to));
    if (!nx_uid_ok($to) || $to === $who['vrc_id']) throw new NcError('Ungültige Person.');
    nc_req_target($to);
    $db = nc_db();
    $ls = nc_link_state($who['vrc_id'], $to);
    if ($ls['state'] === 'connected') throw new NcError('Ihr seid schon verbunden.');
    if ($ls['state'] !== 'none') throw new NcError($ls['state'] === 'sent' ? 'Deine Anfrage wartet noch auf Antwort.' : 'Diese Person hat dir schon eine Anfrage geschickt – schau in deine Anfragen.');
    $n = $db->prepare("SELECT COUNT(*) FROM comm_requests WHERE from_id = ? AND created > ?"); $n->execute([$who['vrc_id'], time() - 86400]);
    if ((int)$n->fetchColumn() >= 20) throw new NcError('Höchstens 20 Anfragen pro Tag.');
    $d = $db->prepare("SELECT COUNT(*) FROM comm_requests WHERE from_id = ? AND to_id = ? AND status = 'declined' AND answered > ?"); $d->execute([$who['vrc_id'], $to, time() - 30 * 86400]);
    if ((int)$d->fetchColumn() > 0) throw new NcError('Diese Person hat vor Kurzem abgelehnt – erneut geht erst nach 30 Tagen.');
    $db->prepare('INSERT INTO comm_requests (from_id, to_id, message, status, created, expires) VALUES (?, ?, ?, \'pending\', ?, ?)')
        ->execute([$who['vrc_id'], $to, nc_cut($message, 500), time(), time() + NC_REQ_DAYS * 86400]);
    if (trim($limits) !== '') { require_once __DIR__ . '/adult.php'; ad_req_limits_set((int)$db->lastInsertId(), $limits); }   // 7.3.2: Grenzen-Vorschau
    return ['link18' => nc_link_state($who['vrc_id'], $to), 'msg' => 'Anfrage geschickt.'];
}
function nc_req_row(int $id): ?array { $st = nc_db()->prepare('SELECT * FROM comm_requests WHERE id = ?'); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
function nc_req_answer(array $who, int $id, bool $accept): array {
    nc_need_nsfw($who);
    $r = nc_req_row($id);
    if (!$r || $r['to_id'] !== $who['vrc_id'] || $r['status'] !== 'pending' || (int)$r['expires'] < time()) throw new NcError('Anfrage nicht (mehr) offen.');
    if ($accept) nc_req_target($r['from_id']);
    nc_db()->prepare('UPDATE comm_requests SET status = ?, answered = ? WHERE id = ?')->execute([$accept ? 'accepted' : 'declined', time(), $id]);
    return ['msg' => $accept ? 'Angenommen – ihr seid jetzt verbunden.' : 'Abgelehnt. Die andere Person sieht nur „nicht angenommen“.'];
}
/** Zurückziehen (eigene offene Anfrage) oder Verbindung lösen (beide Seiten) */
function nc_req_withdraw(array $who, int $id): array {
    $r = nc_req_row($id);
    if (!$r || ($r['from_id'] !== $who['vrc_id'] && $r['to_id'] !== $who['vrc_id'])) throw new NcError('Nicht gefunden.');
    if ($r['status'] === 'pending' && $r['from_id'] === $who['vrc_id']) { nc_db()->prepare("UPDATE comm_requests SET status = 'withdrawn', answered = ? WHERE id = ?")->execute([time(), $id]); return ['msg' => 'Anfrage zurückgezogen.']; }
    if ($r['status'] === 'accepted') {
        nc_db()->prepare("UPDATE comm_requests SET status = 'ended', answered = ? WHERE id = ?")->execute([time(), $id]);
        $other = $r['from_id'] === $who['vrc_id'] ? $r['to_id'] : $r['from_id'];
        nc_db()->prepare("UPDATE comm_sessions SET status = 'ended', ended = ?, ended_by = ?, end_reason = 'unlinked' WHERE status IN ('proposed', 'ready') AND ((a_id = ? AND b_id = ?) OR (a_id = ? AND b_id = ?))")->execute([time(), $who['vrc_id'], $who['vrc_id'], $other, $other, $who['vrc_id']]);
        return ['msg' => 'Verbindung gelöst.'];
    }
    throw new NcError('Nichts zu tun.');
}
function nc_names(array $ids): array {
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) return [];
    $q = nc_db()->prepare('SELECT vrc_id, display_name FROM nexus_accounts WHERE vrc_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'); $q->execute($ids);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}
function nc_req_list(array $who): array {
    nc_need_nsfw($who);
    $me = $who['vrc_id'];
    $st = nc_db()->prepare("SELECT * FROM comm_requests WHERE (to_id = ? OR from_id = ?) AND (status IN ('pending', 'accepted') OR answered > ?) ORDER BY id DESC LIMIT 300");
    $st->execute([$me, $me, time() - 30 * 86400]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $names = nc_names(array_merge(array_column($rows, 'from_id'), array_column($rows, 'to_id')));
    require_once __DIR__ . '/adult.php';
    $lim = ad_req_limits_get(array_map(fn($r) => (int)$r['id'], array_filter($rows, fn($r) => $r['status'] === 'pending')));   // 7.3.2
    $in = $out = $con = [];
    foreach ($rows as $r) {
        $other = $r['from_id'] === $me ? $r['to_id'] : $r['from_id'];
        $e = ['id' => (int)$r['id'], 'vrc_id' => $other, 'name' => (string)($names[$other] ?? ''), 'created' => (int)$r['created'], 'answered' => (int)$r['answered'], 'expires' => (int)$r['expires']];
        if ($r['status'] === 'accepted') { $con[] = $e + ['since' => (int)$r['answered']]; continue; }
        if ($r['status'] === 'pending' && (int)$r['expires'] < time()) $r['status'] = 'expired';
        if ($r['to_id'] === $me) { if ($r['status'] === 'pending') $in[] = $e + ['message' => $r['message'], 'limits' => (string)($lim[$r['id']] ?? '')]; }
        else $out[] = $e + ['message' => $r['message'], 'status' => $r['status'] === 'declined' ? 'not_accepted' : $r['status']];   // Ablehnung ohne Details
    }
    // 6.7: Erinnerung – offene Anfragen an mich, die schon über 3 Tage warten (laufen nach 14 Tagen ab)
    $remind = count(array_filter($in, fn($r) => $r['created'] < time() - 3 * 86400));
    return ['incoming' => $in, 'outgoing' => $out, 'connections' => $con, 'sessions' => nc_sess_list($who), 'remind' => $remind];
}
/** Kompatibilität aus den Vorlieben (kinks: [empfangen, geben], −1 nein … 2 sehr gern) – nur für Verbundene */
function nc_compat(array $who, string $other): array {
    nc_need_nsfw($who);
    $other = strtolower(trim($other));
    if (!nc_connected($who['vrc_id'], $other) || $other === $who['vrc_id']) throw new NcError('Kompatibilität gibt es nur für Verbindungen (beide haben zugestimmt).');
    $get = function ($id) { $st = nc_db()->prepare('SELECT nsfw_facts FROM comm_profiles WHERE vrc_id = ?'); $st->execute([$id]); $nf = json_decode((string)$st->fetchColumn(), true) ?: []; return (array)(nc_nsfw_kinks_visible($nf)['kinks'] ?? []); };   // E3: nur Positivliste
    $a = $get($who['vrc_id']); $b = $get($other);
    $match = $maybe = $conflict = [];
    foreach (array_intersect(array_keys($a), array_keys($b)) as $k) {
        // ich empfange ↔ du gibst, ich gebe ↔ du empfängst
        foreach ([[0, 1], [1, 0]] as [$i, $j]) {
            $x = $a[$k][$i] ?? null; $y = $b[$k][$j] ?? null;
            if ($x === null || $y === null) continue;
            $e = ['k' => $k, 'dir' => $i === 0 ? 'me' : 'you', 'a' => $x, 'b' => $y];
            if ($x >= 1 && $y >= 1) { if ($x + $y >= 3) $match[] = $e; else $maybe[] = $e; }
            elseif (($x === -1 && $y >= 1) || ($y === -1 && $x >= 1)) $conflict[] = ['k' => $k, 'dir' => $i === 0 ? 'me' : 'you'];
        }
    }
    $tot = count($match) + count($maybe) + count($conflict);
    return ['score' => $tot ? (int)round((count($match) + 0.5 * count($maybe)) / $tot * 100) : null, 'match' => $match, 'maybe' => $maybe, 'conflict' => $conflict,
            'note' => 'Nur ein Gesprächsanfang – redet immer direkt über Grenzen.'];
}
// ---------- Consent-Check vor einer gemeinsamen Session ----------
function nc_terms(array $in): array {
    $light = in_array($in['light'] ?? '', ['green', 'yellow', 'red'], true) ? $in['light'] : 'yellow';
    return ['light' => $light, 'limits' => nc_cut((string)($in['limits'] ?? ''), 500), 'safeword' => nc_cut((string)($in['safeword'] ?? ''), 40) ?: 'Rot',
            'minutes' => max(5, min(240, (int)($in['minutes'] ?? 30))), 'toys' => !empty($in['toys']), 'at' => time()];
}
function nc_sess_row(int $id): ?array { $st = nc_db()->prepare('SELECT * FROM comm_sessions WHERE id = ?'); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
function nc_sess_pub(array $s, string $me): array {
    $mineA = $s['a_id'] === $me;
    $st = $s['status'] === 'ready' && (int)$s['ends'] < time() ? 'ended' : $s['status'];
    return ['id' => (int)$s['id'], 'with' => $mineA ? $s['b_id'] : $s['a_id'], 'mine' => json_decode($mineA ? $s['a_terms'] : $s['b_terms'], true) ?: null,
            'theirs' => json_decode($mineA ? $s['b_terms'] : $s['a_terms'], true) ?: null, 'proposed_by_me' => $mineA, 'status' => $st, 'created' => (int)$s['created'],
            'ready' => (int)$s['ready'], 'ends' => (int)$s['ends'], 'ended' => (int)$s['ended'], 'ended_by_me' => $s['ended_by'] === $me, 'end_reason' => $s['end_reason']];
}
function nc_sess_list(array $who): array {
    $st = nc_db()->prepare("SELECT * FROM comm_sessions WHERE (a_id = ? OR b_id = ?) AND (status IN ('proposed', 'ready') OR ended > ?) ORDER BY id DESC LIMIT 50");
    $st->execute([$who['vrc_id'], $who['vrc_id'], time() - 7 * 86400]);
    return array_map(fn($s) => nc_sess_pub($s, $who['vrc_id']), $st->fetchAll(PDO::FETCH_ASSOC));
}
function nc_sess_start(array $who, string $other, array $terms): array {
    nc_need_nsfw($who);
    $other = strtolower(trim($other));
    if (!nc_connected($who['vrc_id'], $other) || $other === $who['vrc_id']) throw new NcError('Consent-Check nur mit Verbindungen.');
    nc_req_target($other);
    $t = nc_terms($terms);
    if ($t['light'] === 'red') throw new NcError('Bei Rot startet keine Session.');
    $db = nc_db();
    $db->prepare("UPDATE comm_sessions SET status = 'ended', ended = ?, ended_by = ?, end_reason = 'replaced' WHERE status = 'proposed' AND a_id = ? AND b_id = ?")->execute([time(), $who['vrc_id'], $who['vrc_id'], $other]);
    $db->prepare('INSERT INTO comm_sessions (a_id, b_id, a_terms, status, created) VALUES (?, ?, ?, \'proposed\', ?)')->execute([$who['vrc_id'], $other, json_encode($t, JSON_UNESCAPED_UNICODE), time()]);
    return ['session' => nc_sess_pub(nc_sess_row((int)$db->lastInsertId()), $who['vrc_id']), 'msg' => 'Consent-Check geschickt – startet erst, wenn beide zugestimmt haben.'];
}
function nc_sess_answer(array $who, int $id, bool $agree, array $terms): array {
    nc_need_nsfw($who);
    $s = nc_sess_row($id);
    if (!$s || $s['b_id'] !== $who['vrc_id'] || $s['status'] !== 'proposed') throw new NcError('Kein offener Consent-Check.');
    if (!$agree) { nc_db()->prepare("UPDATE comm_sessions SET status = 'ended', ended = ?, ended_by = ?, end_reason = 'declined' WHERE id = ?")->execute([time(), $who['vrc_id'], $id]); return ['msg' => 'Nein ist okay – nichts startet.']; }
    $t = nc_terms($terms);
    if ($t['light'] === 'red') throw new NcError('Bei Rot startet keine Session.');
    $a = json_decode($s['a_terms'], true) ?: [];
    $min = min((int)($a['minutes'] ?? 30), $t['minutes']);   // die kürzere Zeit gilt
    nc_db()->prepare("UPDATE comm_sessions SET b_terms = ?, status = 'ready', ready = ?, ends = ? WHERE id = ?")->execute([json_encode($t, JSON_UNESCAPED_UNICODE), time(), time() + $min * 60, $id]);
    return ['session' => nc_sess_pub(nc_sess_row($id), $who['vrc_id']), 'msg' => 'Beide haben zugestimmt – ' . $min . ' min, Safewords gelten sofort.'];
}
/** Beenden – jederzeit, von beiden Seiten, ohne Begründung (Safeword) */
function nc_sess_end(array $who, int $id, string $reason): array {
    $s = nc_sess_row($id);
    if (!$s || ($s['a_id'] !== $who['vrc_id'] && $s['b_id'] !== $who['vrc_id'])) throw new NcError('Nicht gefunden.');
    if (!in_array($s['status'], ['proposed', 'ready'], true)) return ['msg' => 'Schon beendet.'];
    $reason = in_array($reason, ['safeword', 'done', 'cancel'], true) ? $reason : 'done';
    nc_db()->prepare("UPDATE comm_sessions SET status = 'ended', ended = ?, ended_by = ?, end_reason = ? WHERE id = ?")->execute([time(), $who['vrc_id'], $reason, $id]);
    return ['msg' => $reason === 'safeword' ? 'Safeword – beendet.' : 'Beendet.'];
}

// 9.5 Chaträume (Feed = Raum „#allgemein“)
require_once __DIR__ . '/rooms.php';
