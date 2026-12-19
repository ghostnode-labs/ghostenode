<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 E3 – Ghost18Profil, Teilen (Ende-zu-Ende), Abgleich (eigene Umsetzung).
 *
 * Personen: nur wer sich kennt – „Freunde“ = gegenseitiges Folgen (GhostCommunity) oder eine angenommene 18+-Verbindung (comm_requests),
 * ohne Blockierung; „Paar“ = bestätigtes Paar-Profil (adult_couples, status 'active'). Keine Suche nach Fremden, keine Rangliste.
 * Gegenüber zählt nur, solange es selbst voll freigegeben ist (g18s_peer_ok: aktiv, nicht gebannt, kein Dienst-Konto, keine Wartung, kein Not-Aus,
 * Recht ghost18.use, Verified 18+ samt NSFW-Schalter/Ein-Klick-Privat, Opt-in, Einwilligung „Ghost18Profil“).
 *
 * Teilen (Sichtbarkeit „freunde“/„paar“): im Browser (assets/js/g18-crypto.js, g18-kink.js) – jedes Konto hat ein ECDH-P-256-Schlüsselpaar,
 * der private Schlüssel liegt verschlüsselt im eigenen Tresor (Bereich „keys“, Format NXS2 wie E2), der öffentliche hier (g18_keys).
 * Je Empfänger ein Block: "G18E" | 1 | Fingerabdruck Absender (8) | Fingerabdruck Empfänger (8) | Salz (16) | IV (12) | Chiffretext+Tag,
 * Schlüssel = HKDF-SHA-256(ECDH(eigener privater, fremder öffentlicher), Salz, "ghost18-share-v1:" + Art) → AES-256-GCM, Kopf (37 Byte) als AAD.
 * Der Server prüft nur Form + Fingerabdrücke, sieht nie Klartext. Widerruf = Block löschen; neuer Schlüssel = alle Blöcke von/zu diesem Konto weg.
 *
 * Abgleich (Sichtbarkeit „match“): nur diese Einträge liegen lesbar auf dem Server (g18_kink_match), nur für den Abgleich. Ergebnis nur bei
 * beidseitigem Opt-in (g18_match_optin in beide Richtungen), nur die Schnittmenge (beide nicht „nein“, Rollen passen) – harte Grenzen wirken als
 * Ausschluss, werden aber nie angezeigt. Nichts davon wird gespeichert; Widerruf wirkt sofort.
 *
 * Feld-Freigabe des Ghost18Profils (g18_profile_show): je Feld aus | paar | freunde (Standard: aus).
 * Not-Aus: alles Fremde (Freigaben, Abgleich, Profile anderer) bleibt leer – auch für die Besitzerin.
 */
require_once __DIR__ . '/ghost18.php';
require_once __DIR__ . '/ghost18kink.php';

const G18S_KINDS = ['freunde', 'paar'];
const G18S_MAGIC = 'G18E';
const G18S_HEAD = 37;            // Magic(4) + Version(1) + Fingerabdrücke(8+8) + Salz(16)
const G18S_MIN = 65;             // + IV(12) + Tag(16)
const G18S_MAX = 32768;
const G18S_P256_SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';   // DER-Kopf SubjectPublicKeyInfo für P-256, unkomprimierter Punkt
const G18P_LEVELS = ['aus' => 'aus', 'paar' => '💞 Paar', 'freunde' => '👥 Freunde'];
/** Felder des Ghost18Profils (aus dem 18+-Steckbrief und dem Paar-Profil) */
const G18P_FIELDS = ['position' => 'Rolle', 'behavior' => 'Verhalten', 'open_contact' => 'Offen für Kontakte', 'safer' => 'Safer Sex', 'can_host' => 'Kann Gastgeber sein',
    'nsfw_bio' => 'Profiltext', 'avatars' => 'Avatare', 'worlds' => 'Welten', 'couple' => 'Paar-Profil'];
const G18P_VALUES = ['top' => 'Top', 'vers_top' => 'Vers Top', 'versatile' => 'Versatile', 'vers_bottom' => 'Vers Bottom', 'bottom' => 'Bottom', 'side' => 'Side',
    'dominant' => 'Dominant', 'submissive' => 'Devot', 'switch' => 'Switch', 'yes' => 'Ja', 'no' => 'Nein', 'ask' => 'Frag mich',
    'always' => 'Immer', 'sometimes' => 'Manchmal', 'never' => 'Nie', 'talk' => 'Lass uns reden'];

// ---------------------------------------------------------------- Personen

/** Community-Kennung des Kontos (VRChat-ID oder gn_<Konto>) – '' bei Fehler */
function g18s_cid(int $uid): string {
    try { require_once __DIR__ . '/ghostid.php'; return strtolower((string)gid_ident($uid)[0]); } catch (Throwable $e) { return ''; }
}
/** Konto zur Community-Kennung (0 = keins/mehrdeutig) */
function g18s_uid_of(string $cid): int {
    try {
        require_once __DIR__ . '/ghostid.php';
        $cid = strtolower($cid);
        if (($u = gid_uid_of($cid)) > 0) return $u;
        if (!nx_uid_ok($cid)) return 0;
        $us = vrc_users_for($cid);
        return count($us) === 1 ? $us[0] : 0;
    } catch (Throwable $e) { return 0; }
}
/** blockiert (in eine der beiden Richtungen)? Fehler → ja */
function g18s_blocked(string $a, string $b): bool {
    try { require_once __DIR__ . '/ghostid.php'; return isset(gid_block_set($a)[strtolower($b)]); } catch (Throwable $e) { return true; }
}
/** Freundes-Kennungen: gegenseitiges Folgen + angenommene 18+-Verbindung, ohne Blockierte */
function g18s_friend_cids(string $cid): array {
    if ($cid === '') return [];
    $o = [];
    try {
        $st = nc_db()->prepare('SELECT f.target FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id WHERE f.vrc_id = ? LIMIT 2000');
        $st->execute([$cid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $o[strtolower((string)$x)] = 1;
    } catch (Throwable $e) { /* keine Tabelle */ }
    try {
        $st = nc_db()->prepare("SELECT from_id, to_id FROM comm_requests WHERE status = 'accepted' AND (from_id = ? OR to_id = ?) LIMIT 2000");
        $st->execute([$cid, $cid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[strtolower((string)($r['from_id'] === $cid ? $r['to_id'] : $r['from_id']))] = 1;
    } catch (Throwable $e) { /* keine Tabelle */ }
    unset($o[$cid]);
    try { require_once __DIR__ . '/ghostid.php'; $bl = gid_block_set($cid); } catch (Throwable $e) { return []; }
    return array_keys(array_diff_key($o, $bl));
}
/** Partner im bestätigten Paar-Profil ('' = keins) */
function g18s_partner_cid(string $cid): string {
    if ($cid === '') return '';
    try {
        $st = nc_db()->prepare("SELECT a, b FROM adult_couples WHERE (a = ? OR b = ?) AND status = 'active' ORDER BY id DESC LIMIT 1");
        $st->execute([$cid, $cid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return '';
        $p = strtolower((string)($r['a'] === $cid ? $r['b'] : $r['a']));
        return g18s_blocked($cid, $p) ? '' : $p;
    } catch (Throwable $e) { return ''; }
}
/** Beziehung zwischen zwei Konten: ['freunde' => bool, 'paar' => bool] (Paar zählt auch als Freunde fürs Teilen) */
function g18s_relation(int $a, int $b): array {
    $no = ['freunde' => false, 'paar' => false];
    if ($a <= 0 || $b <= 0 || $a === $b) return $no;
    $ca = g18s_cid($a); $cb = g18s_cid($b);
    if ($ca === '' || $cb === '') return $no;
    $paar = g18s_partner_cid($ca) === $cb;
    $fr = $paar || in_array($cb, g18s_friend_cids($ca), true);
    return ['freunde' => $fr, 'paar' => $paar];
}

/** Ist dieses Konto als Gegenüber gerade voll freigegeben? (ohne Sitzung – das Tor des Gegenübers selbst prüft seine Anfragen) Fehler → nein */
function g18s_peer_ok(int $uid): bool {
    try {
        if ($uid <= 0 || nx_panic_on() || setting('maintenance', '0') === '1') return false;
        $u = user_load($uid);
        if (!$u || !(int)$u['active'] || user_expired($u) || g18_banned($uid) || acc18_excluded($u)) return false;
        if (!acc18_is_owner($u) && !in_array(G18_PERM, roles_user_permissions($uid), true)) return false;
        if (!botsso_verified18($u)) return false;
        return g18_optin_on($uid) && g18_consent_has($uid, 'profil');
    } catch (Throwable $e) { return false; }
}
/** 18++ des Gegenübers (ohne Sitzung) – nur gefragt, wenn auch die betrachtende Person 18++ hat */
function g18s_pp_of(int $uid): bool {
    try { require_once __DIR__ . '/adultpp.php'; return !nx_panic_on() && pp_active($uid); } catch (Throwable $e) { return false; }
}
function g18s_pp_me(?array $me): bool {
    try { require_once __DIR__ . '/adultpp.php'; return adult_pp_allowed($me); } catch (Throwable $e) { return false; }
}
function g18s_name(int $uid): string {
    $u = user_load($uid);
    return $u ? mb_substr(trim((string)($u['display_name'] ?: $u['username'])), 0, 60) : '';
}

/** Tor für alles in diesem Modul: '' = ok (Tor + Einwilligung „Ghost18Profil“) */
function g18s_reason(?array $me): string { return g18_feature_reason($me, 'profil'); }

/**
 * Personen, die ich kenne und die gerade voll freigegeben sind: uid => [name, freunde, paar, pub, fp, pp, optin_me, optin_them]
 * Bei Not-Aus oder ohne Tor: [].
 */
function g18s_peers(?array $me): array {
    if (g18s_reason($me) !== '' || nx_panic_on()) return [];
    $uid = (int)$me['id']; $cid = g18s_cid($uid);
    if ($cid === '') return [];
    $partner = g18s_partner_cid($cid);
    $cids = g18s_friend_cids($cid);
    if ($partner !== '' && !in_array($partner, $cids, true)) $cids[] = $partner;
    $ppMe = g18s_pp_me($me);
    $out = [];
    foreach ($cids as $c) {
        $p = g18s_uid_of($c);
        if ($p <= 0 || $p === $uid || isset($out[$p]) || !g18s_peer_ok($p)) continue;
        $k = g18s_key_row($p);
        $out[$p] = ['uid' => $p, 'name' => g18s_name($p), 'freunde' => true, 'paar' => $c === $partner, 'pub' => $k['pub'] ?? '', 'fp' => $k['fp'] ?? '',
            'pp' => $ppMe && g18s_pp_of($p), 'optin_me' => g18s_optin_has($uid, $p), 'optin_them' => g18s_optin_has($p, $uid)];
    }
    uasort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $out;
}

// ---------------------------------------------------------------- Schlüssel

/** öffentlicher P-256-Schlüssel (Base64, unkomprimierter Punkt, 65 Byte) gültig? Prüft, dass der Punkt auf der Kurve liegt (OpenSSL). Fehler → nein */
function g18s_pub_ok(string $b64): bool {
    if (!preg_match('#^[A-Za-z0-9+/]{87}=$#', $b64)) return false;
    $raw = base64_decode($b64, true);
    if ($raw === false || strlen($raw) !== 65 || $raw[0] !== "\x04") return false;
    if (!function_exists('openssl_pkey_get_public')) return false;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(G18S_P256_SPKI) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $k = @openssl_pkey_get_public($pem);
    if ($k === false) { while (openssl_error_string() !== false) { /* leeren */ } return false; }
    $d = openssl_pkey_get_details($k);
    return is_array($d) && ($d['ec']['curve_name'] ?? '') === 'prime256v1';
}
/** Fingerabdruck = erste 8 Byte SHA-256 des Rohschlüssels, hex */
function g18s_fp(string $b64): string { return substr(hash('sha256', (string)base64_decode($b64, true)), 0, 16); }
function g18s_key_row(int $uid): ?array {
    try {
        $st = site_db()->prepare('SELECT pub, fp, updated FROM g18_keys WHERE user_id = ?'); $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        return $r ? ['pub' => (string)$r['pub'], 'fp' => (string)$r['fp'], 'updated' => (int)$r['updated']] : null;
    } catch (Throwable $e) { return null; }
}
/** eigenen öffentlichen Schlüssel setzen. Neuer Schlüssel → alle Freigaben von und an dieses Konto weg (nicht mehr lesbar). Wirft G18Error. */
function g18s_key_put(?array $me, string $pub): array {
    if (($r = g18s_reason($me)) !== '') throw new G18Error(g18_reason_text($r));
    if (!g18s_pub_ok($pub)) throw new G18Error('Ungültiger öffentlicher Schlüssel.');
    $uid = (int)$me['id']; $fp = g18s_fp($pub); $old = g18s_key_row($uid);
    if ($old && $old['fp'] === $fp) return ['fp' => $fp, 'changed' => false];
    $db = site_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_keys WHERE user_id = ?')->execute([$uid]);
        $db->prepare('INSERT INTO g18_keys (user_id, pub, fp, updated) VALUES (?, ?, ?, ?)')->execute([$uid, $pub, $fp, g18_now()]);
        $db->prepare('DELETE FROM g18_share WHERE owner = ? OR peer = ?')->execute([$uid, $uid]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    g18_log('Schlüssel gesetzt', $me, $old ? 'gewechselt – Freigaben gelöscht' : 'neu');
    return ['fp' => $fp, 'changed' => true];
}

// ---------------------------------------------------------------- Freigaben (nur Chiffretext)

/** Form prüfen: '' = ok. $fpFrom/$fpTo: erwartete Fingerabdrücke (hex) */
function g18s_blob_problem(string $b64, string $fpFrom, string $fpTo): string {
    if ($b64 === '' || !preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $b64) || strlen($b64) % 4 !== 0) return 'Kein gültiger verschlüsselter Block.';
    if (strlen($b64) > intdiv(G18S_MAX + 2, 3) * 4) return 'Der Block ist zu groß.';
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) < G18S_MIN) return 'Kein gültiger verschlüsselter Block.';
    if (strlen($bin) > G18S_MAX) return 'Der Block ist zu groß.';
    if (substr($bin, 0, 4) !== G18S_MAGIC || $bin[4] !== "\x01") return 'Unbekanntes Format.';
    if (bin2hex(substr($bin, 5, 8)) !== $fpFrom || bin2hex(substr($bin, 13, 8)) !== $fpTo) return 'Der Block passt nicht zu den aktuellen Schlüsseln – bitte neu laden.';
    return '';
}

/** Freigabe an eine Person speichern (ersetzt die vorige gleicher Art). Wirft G18Error. */
function g18s_share_put(?array $me, int $peer, string $kind, string $b64): void {
    if (($r = g18s_reason($me)) !== '') throw new G18Error(g18_reason_text($r));
    if (nx_panic_on()) throw new G18Error(g18_reason_text('panik'));
    if (!in_array($kind, G18S_KINDS, true)) throw new G18Error('Unbekannte Art.');
    $uid = (int)$me['id'];
    if ($peer === $uid || !g18s_peer_ok($peer)) throw new G18Error('Diese Person ist gerade nicht freigegeben.');
    $rel = g18s_relation($uid, $peer);
    if (!$rel[$kind]) throw new G18Error($kind === 'paar' ? 'Nur für dein bestätigtes Paar.' : 'Nur für Personen, die du kennst (Freunde oder Paar).');
    $mine = g18s_key_row($uid); $theirs = g18s_key_row($peer);
    if (!$mine || !$theirs) throw new G18Error('Schlüssel fehlt – bitte neu laden.');
    if (($p = g18s_blob_problem($b64, $mine['fp'], $theirs['fp'])) !== '') throw new G18Error($p);
    $db = site_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_share WHERE owner = ? AND peer = ? AND kind = ?')->execute([$uid, $peer, $kind]);
        $db->prepare('INSERT INTO g18_share (owner, peer, kind, data, updated) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $peer, $kind, $b64, g18_now()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
/** eigene Freigaben löschen (Widerruf) – geht immer für sich selbst. $peer 0 = alle, $kind '' = alle Arten → Anzahl */
function g18s_share_del(?array $me, int $peer = 0, string $kind = ''): int {
    if (!$me || empty($me['id']) || !empty($me['preview'])) throw new G18Error(g18_reason_text(!$me || empty($me['id']) ? 'login' : 'vorschau'));
    $sql = 'DELETE FROM g18_share WHERE owner = ?'; $a = [(int)$me['id']];
    if ($peer > 0) { $sql .= ' AND peer = ?'; $a[] = $peer; }
    if ($kind !== '') { $sql .= ' AND kind = ?'; $a[] = $kind; }
    $st = site_db()->prepare($sql); $st->execute($a);
    return $st->rowCount();
}
/** an wen habe ich gerade geteilt? [peer => [Arten]] */
function g18s_my_shares(int $uid): array {
    $o = [];
    try {
        $st = site_db()->prepare('SELECT peer, kind FROM g18_share WHERE owner = ? ORDER BY peer'); $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['peer']][] = (string)$r['kind'];
    } catch (Throwable $e) { /* leer */ }
    return $o;
}
/**
 * Was mir geteilt wurde – nur von Personen, die gerade voll freigegeben sind und zu denen die Beziehung (noch) besteht, nur Blöcke, die zu den
 * aktuellen Schlüsseln beider passen. Bei Not-Aus oder ohne Tor: []. Liste von [owner, name, kind, data, pub, updated].
 */
function g18s_shared_with(?array $me): array {
    if (g18s_reason($me) !== '' || nx_panic_on()) return [];
    $uid = (int)$me['id']; $mine = g18s_key_row($uid);
    if (!$mine) return [];
    $out = []; $rel = []; $ok = [];
    try {
        $st = site_db()->prepare('SELECT owner, kind, data, updated FROM g18_share WHERE peer = ? ORDER BY owner, kind'); $st->execute([$uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    foreach ($rows as $r) {
        $o = (int)$r['owner']; $k = (string)$r['kind'];
        if (!in_array($k, G18S_KINDS, true)) continue;
        $ok[$o] ??= g18s_peer_ok($o);
        if (!$ok[$o]) continue;
        $rel[$o] ??= g18s_relation($uid, $o);
        if (!$rel[$o][$k]) continue;
        $their = g18s_key_row($o);
        if (!$their || g18s_blob_problem((string)$r['data'], $their['fp'], $mine['fp']) !== '') continue;
        $out[] = ['owner' => $o, 'name' => g18s_name($o), 'kind' => $k, 'data' => (string)$r['data'], 'pub' => $their['pub'], 'updated' => (int)$r['updated']];
    }
    return $out;
}

// ---------------------------------------------------------------- Abgleich

/** eigene Abgleich-Kopie ersetzen ({id: {l, r}} – nur Positivliste, 18++ nur mit 18++). → Anzahl. Wirft G18Error. */
function g18s_match_put(?array $me, $entries): int {
    if (($r = g18s_reason($me)) !== '') throw new G18Error(g18_reason_text($r));
    $clean = g18k_clean_entries($entries, g18s_pp_me($me));
    $uid = (int)$me['id']; $db = site_db(); $now = g18_now();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_kink_match WHERE user_id = ?')->execute([$uid]);
        $ins = $db->prepare('INSERT INTO g18_kink_match (user_id, kink, level, role, updated) VALUES (?, ?, ?, ?, ?)');
        foreach ($clean as $id => $e) $ins->execute([$uid, $id, $e['l'], $e['r'], $now]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return count($clean);
}
function g18s_match_rows(int $uid): array {
    try {
        $st = site_db()->prepare('SELECT kink, level, role FROM g18_kink_match WHERE user_id = ?'); $st->execute([$uid]);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['kink']] = ['l' => (string)$r['level'], 'r' => (string)$r['role']];
        return $o;
    } catch (Throwable $e) { return []; }
}
function g18s_optin_has(int $a, int $b): bool {
    try { $st = site_db()->prepare('SELECT 1 FROM g18_match_optin WHERE a = ? AND b = ?'); $st->execute([$a, $b]); $v = $st->fetchColumn(); $st->closeCursor(); return $v !== false; }
    catch (Throwable $e) { return false; }
}
/** Abgleich mit $peer erlauben (nur mit Tor, nur bekannte + freigegebene Person) oder zurücknehmen (geht immer). Wirft G18Error. */
function g18s_optin_set(?array $me, int $peer, bool $on): void {
    if (!$me || empty($me['id']) || !empty($me['preview'])) throw new G18Error(g18_reason_text(!$me || empty($me['id']) ? 'login' : 'vorschau'));
    $uid = (int)$me['id'];
    site_db()->prepare('DELETE FROM g18_match_optin WHERE a = ? AND b = ?')->execute([$uid, $peer]);
    if (!$on) { g18_log('Abgleich zurückgenommen', $me); return; }
    if (($r = g18s_reason($me)) !== '') throw new G18Error(g18_reason_text($r));
    if ($peer === $uid || !g18s_peer_ok($peer) || !g18s_relation($uid, $peer)['freunde']) throw new G18Error('Abgleich nur mit Personen, die du kennst und die freigegeben sind.');
    site_db()->prepare('INSERT INTO g18_match_optin (a, b, at) VALUES (?, ?, ?)')->execute([$uid, $peer, g18_now()]);
    g18_log('Abgleich erlaubt', $me);
}
/** Rollen passen: gebend ↔ nehmend, „beides“ passt zu allem */
function g18s_roles_fit(string $a, string $b): bool { return $a === 'beides' || $b === 'beides' || $a !== $b; }
/**
 * Schnittmenge mit $peer – null, wenn nicht erlaubt (kein Tor, Not-Aus, nicht beidseitig, nicht bekannt, nicht freigegeben).
 * Nur Einträge, die bei BEIDEN in der Abgleich-Kopie stehen, beide nicht „nein“ und Rollen passen; 18++ nur, wenn beide 18++ haben.
 * Liste von [id, Name, Kategorie, meine Stufe, meine Rolle, deren Stufe, deren Rolle] – nie Einträge, die nicht passen.
 */
function g18s_match(?array $me, int $peer): ?array {
    if (g18s_reason($me) !== '' || nx_panic_on()) return null;
    $uid = (int)$me['id'];
    if ($peer === $uid || !g18s_optin_has($uid, $peer) || !g18s_optin_has($peer, $uid) || !g18s_peer_ok($peer) || !g18s_relation($uid, $peer)['freunde']) return null;
    $pp = g18s_pp_me($me) && g18s_pp_of($peer);
    $a = g18s_match_rows($uid); $b = g18s_match_rows($peer); $items = g18k_items();
    $out = [];
    foreach ($a as $id => $x) {
        if (!isset($b[$id], $items[$id]) || (g18k_is_pp($id) && !$pp)) continue;
        $y = $b[$id];
        if ($x['l'] === 'nein' || $y['l'] === 'nein' || !isset(G18K_LEVELS[$x['l']], G18K_LEVELS[$y['l']]) || !g18s_roles_fit($x['r'], $y['r'])) continue;
        $out[] = [$id, $items[$id][1], $items[$id][0], $x['l'], $x['r'], $y['l'], $y['r']];
    }
    usort($out, fn($p, $q) => [$p[2], $p[1]] <=> [$q[2], $q[1]]);
    return $out;
}

// ---------------------------------------------------------------- Feld-Freigabe des Ghost18Profils

function g18s_fields_get(int $uid): array {
    $o = array_fill_keys(array_keys(G18P_FIELDS), 'aus');
    try {
        $st = site_db()->prepare('SELECT fields FROM g18_profile_show WHERE user_id = ?'); $st->execute([$uid]);
        $j = json_decode((string)$st->fetchColumn(), true);
        if (is_array($j)) foreach ($j as $k => $v) if (isset($o[$k]) && isset(G18P_LEVELS[$v])) $o[$k] = $v;
    } catch (Throwable $e) { /* Standard: alles aus */ }
    return $o;
}
/** Feld-Freigabe setzen (nur mit Tor). Unbekannte Felder/Stufen fallen weg. Wirft G18Error. */
function g18s_fields_set(?array $me, array $in): array {
    if (($r = g18s_reason($me)) !== '') throw new G18Error(g18_reason_text($r));
    $o = array_fill_keys(array_keys(G18P_FIELDS), 'aus');
    foreach ($in as $k => $v) if (isset($o[$k]) && is_string($v) && isset(G18P_LEVELS[$v])) $o[$k] = $v;
    $uid = (int)$me['id']; $db = site_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_profile_show WHERE user_id = ?')->execute([$uid]);
        $db->prepare('INSERT INTO g18_profile_show (user_id, fields, updated) VALUES (?, ?, ?)')->execute([$uid, json_encode($o), g18_now()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return $o;
}
/** Werte der Profil-Felder eines Kontos (aus dem 18+-Steckbrief) – Feld => Text ('' = leer). Kinks gehören NICHT dazu (eigene Freigabe). */
function g18s_field_values(int $uid): array {
    $o = array_fill_keys(array_keys(G18P_FIELDS), '');
    $cid = g18s_cid($uid);
    if ($cid === '') return $o;
    try {
        $st = nc_db()->prepare('SELECT nsfw_bio, nsfw_facts FROM comm_profiles WHERE vrc_id = ?'); $st->execute([$cid]);
        $p = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $nf = json_decode((string)($p['nsfw_facts'] ?? '{}'), true) ?: [];
        foreach (['position', 'behavior', 'open_contact', 'safer'] as $k) { $v = (string)($nf[$k] ?? ''); $o[$k] = G18P_VALUES[$v] ?? ''; }
        $o['can_host'] = !empty($nf['can_host']) ? 'Ja' : '';
        $o['nsfw_bio'] = mb_substr(trim((string)($p['nsfw_bio'] ?? '')), 0, 1000);
        foreach (['avatars', 'worlds'] as $k) $o[$k] = implode(', ', array_filter(array_map(fn($x) => mb_substr((string)($x['name'] ?? ''), 0, 60), array_slice((array)($nf[$k] ?? []), 0, 12))));
    } catch (Throwable $e) { /* leer */ }
    try {
        $st = nc_db()->prepare("SELECT name FROM adult_couples WHERE (a = ? OR b = ?) AND status = 'active' ORDER BY id DESC LIMIT 1"); $st->execute([$cid, $cid]);
        $o['couple'] = mb_substr((string)($st->fetchColumn() ?: ''), 0, 60);
    } catch (Throwable $e) { /* kein Paar */ }
    return $o;
}
/**
 * Profil von $peer für mich: nur Felder, die $peer für unsere Beziehung freigegeben hat (paar: nur Paar; freunde: Freunde und Paar), nur nicht leere.
 * null = nicht erlaubt (kein Tor, Not-Aus, nicht bekannt, nicht freigegeben). Eigene Ansicht ($peer = ich): alle Felder mit Freigabe-Stufe.
 */
function g18s_profile_view(?array $me, int $peer): ?array {
    if (g18s_reason($me) !== '' || nx_panic_on()) return null;
    $uid = (int)$me['id'];
    $vals = g18s_field_values($peer);
    $lv = g18s_fields_get($peer);
    if ($peer === $uid) { $o = []; foreach (G18P_FIELDS as $k => $l) $o[$k] = [$l, $vals[$k], $lv[$k]]; return $o; }
    if (!g18s_peer_ok($peer)) return null;
    $rel = g18s_relation($uid, $peer);
    if (!$rel['freunde']) return null;
    $o = [];
    foreach (G18P_FIELDS as $k => $l) {
        if ($vals[$k] === '' || $lv[$k] === 'aus' || ($lv[$k] === 'paar' && !$rel['paar'])) continue;
        $o[$k] = [$l, $vals[$k], $lv[$k]];
    }
    return $o;
}

// ---------------------------------------------------------------- Löschen

/** alle E3-Daten eines Kontos weg: Schlüssel, Freigaben (von und an), Abgleich-Kopie, Opt-ins (beide Richtungen), Feld-Freigabe. Nie werfend. */
function g18s_wipe(int $uid): void {
    if ($uid <= 0) return;
    foreach (['DELETE FROM g18_keys WHERE user_id = ?' => 1, 'DELETE FROM g18_share WHERE owner = ? OR peer = ?' => 2, 'DELETE FROM g18_kink_match WHERE user_id = ?' => 1,
        'DELETE FROM g18_match_optin WHERE a = ? OR b = ?' => 2, 'DELETE FROM g18_profile_show WHERE user_id = ?' => 1] as $sql => $n)
        try { site_db()->prepare($sql)->execute(array_fill(0, $n, $uid)); } catch (Throwable $e) { error_log('ghost18: Löschen (E3) – ' . get_class($e)); }
}

/** Altbestand des eigenen 18+-Steckbriefs (nsfw_facts.kinks) im neuen Format – nur Positivliste, 18++ nur mit 18++. Zum Übernehmen in den Tresor. */
function g18s_legacy_kinks(?array $me): array {
    if (g18s_reason($me) !== '') return [];
    $cid = g18s_cid((int)$me['id']);
    if ($cid === '') return [];
    try {
        $st = nc_db()->prepare('SELECT nsfw_facts FROM comm_profiles WHERE vrc_id = ?'); $st->execute([$cid]);
        $nf = json_decode((string)$st->fetchColumn(), true) ?: [];
    } catch (Throwable $e) { return []; }
    $pp = g18s_pp_me($me); $o = [];
    foreach (g18k_legacy_visible((array)($nf['kinks'] ?? [])) as $id => $v) {
        if (g18k_is_pp($id) && !$pp) continue;
        if ($e = g18k_from_legacy($v)) $o[$id] = $e + ['v' => 'privat'];
    }
    return $o;
}
