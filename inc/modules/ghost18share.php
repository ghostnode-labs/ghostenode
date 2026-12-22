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
 * Feld-Freigabe des Ghost18Profils (g18_profile_show): je Feld aus | paar | freunde | alle18 (Standard: aus). „alle18“ = jede Person, die selbst das
 * Tor samt Einwilligung „Ghost18Profil“ besteht – auch ohne Bekanntschaft, nie Blockierte (beide Richtungen), nie bei Not-Aus/Ein-Klick-Privat/Bann;
 * Feld „Paar-Profil“: „alle18“ nur, wenn BEIDE Partner es so freigegeben haben, sonst wirkt es wie „freunde“ (g18s_fields_effective);
 * nur über g18s_profile_view / g18s_public_view (serverseitig hinter dem Tor) – keine API, keine Liste, keine Suche.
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
const G18P_LEVELS = ['aus' => 'aus', 'paar' => 'Paar', 'freunde' => 'Freunde', 'alle18' => 'Alle (nur Verified 18+)'];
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
        if (!acc18_is_real_owner($u) && !in_array(G18_PERM, roles_user_permissions($uid), true)) return false;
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
/** Fingerabdruck zum Vorlesen/Vergleichen: „ABCD 1234 …“ (Review E3: Schutz gegen untergeschobene Schlüssel nur durch Vergleich außerhalb der Webseite) */
function g18s_fp_show(string $fp): string { return trim(chunk_split(strtoupper(preg_replace('/[^0-9a-f]/i', '', $fp) ?? ''), 4, ' ')); }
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
    // Review E3: erst die Beziehung, dann der Freigabe-Stand – mit EINER Meldung für Fremde, damit niemand über die Fehlermeldung abfragen kann,
    // welche fremden Konten Ghost18/das Ghost18Profil eingeschaltet haben (vorher: „nicht freigegeben“ vs. „kennst“ = Aufzählung).
    $rel = $peer === $uid ? ['freunde' => false, 'paar' => false] : g18s_relation($uid, $peer);
    if (!$rel['freunde'] || !g18s_peer_ok($peer)) throw new G18Error('Nur für Personen, die du kennst und die gerade freigegeben sind.');
    if (!$rel[$kind]) throw new G18Error('Nur für dein bestätigtes Paar.');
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

/**
 * eigene Abgleich-Kopie ersetzen ({id: {l, r}} – nur Positivliste, 18++ nur mit 18++). → Anzahl. Wirft G18Error.
 * Harte Grenzen („nein“) werden NIE server-lesbar gespeichert (Review E3): für die Schnittmenge sind sie ohne Wirkung – ein Eintrag, der auf einer
 * Seite fehlt, fällt genauso heraus wie einer mit „nein“ –, sie wären aber die heikelsten Daten in einer Tabelle, die Admins/Backups lesen können.
 */
function g18s_match_put(?array $me, $entries): int {
    if (($r = g18s_reason($me)) !== '') throw new G18Error(g18_reason_text($r));
    $clean = array_filter(g18k_clean_entries($entries, g18s_pp_me($me)), fn($e) => $e['l'] !== 'nein');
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
/**
 * Wirksame Freigabe-Stufen (für andere Betrachter): das Feld „Paar-Profil“ (gemeinsamer Paarname) gehört beiden – „alle18“ gilt nur, wenn BEIDE
 * Partner des bestätigten Paares es so freigegeben haben (Besitzerin 2026-12-19). Sonst wird es auf „freunde“ zurückgestuft (alle18 schließt Freunde ein).
 * Kein Paar, Partner ohne Konto oder Fehler → zurückgestuft (fail closed).
 */
function g18s_fields_effective(int $uid, ?array $lv = null): array {
    $lv = $lv ?? g18s_fields_get($uid);
    if (($lv['couple'] ?? 'aus') === 'alle18' && !g18s_couple_both_all($uid)) $lv['couple'] = 'freunde';
    return $lv;
}
/** Hat auch der Partner im bestätigten Paar-Profil das Feld „Paar-Profil“ für „alle18“ freigegeben? */
function g18s_couple_both_all(int $uid): bool {
    try {
        $pc = g18s_partner_cid(g18s_cid($uid));
        $pu = $pc !== '' ? g18s_uid_of($pc) : 0;
        return $pu > 0 && $pu !== $uid && (g18s_fields_get($pu)['couple'] ?? 'aus') === 'alle18';
    } catch (Throwable $e) { return false; }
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
 * Profil von $peer für mich: nur Felder, die $peer für unsere Beziehung freigegeben hat (paar: nur Paar; freunde: Freunde und Paar;
 * alle18: jede Person mit bestandenem Tor + Einwilligung, auch Fremde – aber nie Blockierte), nur nicht leere.
 * null = nicht erlaubt (kein Tor, Not-Aus, Gegenüber nicht voll freigegeben, blockiert, oder Fremde ohne „alle18“-Feld – dieselbe Antwort, keine Aufzählung).
 * Eigene Ansicht ($peer = ich): alle Felder mit Freigabe-Stufe.
 */
function g18s_profile_view(?array $me, int $peer): ?array {
    if (g18s_reason($me) !== '' || nx_panic_on()) return null;
    $uid = (int)$me['id'];
    $vals = g18s_field_values($peer);
    $lv = g18s_fields_get($peer);
    if ($peer === $uid) { $o = []; foreach (G18P_FIELDS as $k => $l) $o[$k] = [$l, $vals[$k], $lv[$k]]; return $o; }
    $lv = g18s_fields_effective($peer, $lv);   // Paar-Profil „alle18“ nur, wenn beide Partner es so freigegeben haben
    $rel = g18s_relation($uid, $peer);
    // Abfragebremse VOR jeder Prüfung des Gegenübers – sonst verriete die Bremse, welche Kennungen ein Ghost18Profil haben
    if (!$rel['freunde'] && !g18s_view_budget($uid, $peer)) return null;
    if (!g18s_peer_ok($peer)) return null;
    if (!$rel['freunde']) {
        // Fremde: nur „alle18“, nur ohne Blockierung (eigene Sperrliste und die des Gegenübers); fehlt eine Kennung → zu (fail closed)
        $ca = g18s_cid($uid); $cb = g18s_cid($peer);
        if ($ca === '' || $cb === '' || g18s_blocked($ca, $cb)) return null;
    }
    $o = [];
    foreach (G18P_FIELDS as $k => $l) {
        if ($vals[$k] === '' || !g18s_level_sees($lv[$k], $rel)) continue;
        $o[$k] = [$l, $vals[$k], $lv[$k]];
    }
    return ($o || $rel['freunde']) ? $o : null;
}
/**
 * Nur die „alle18“-Felder von $peer für die Community-Ebene (community.php?v=profile&id=…): Betrachter besteht g18s_reason (Tor + Einwilligung; Verified 18+, Opt-in, kein Bann,
 * kein Not-Aus, kein Ein-Klick-Privat …), Gegenüber voll freigegeben (g18s_peer_ok), keine Blockierung in einer der beiden Richtungen.
 * null = nichts anzeigen (auch wenn es kein Feld gibt – kein Hinweis, dass ein Ghost18Profil existiert). Nur serverseitig, nie in JSON/APIs.
 */
function g18s_public_view(?array $me, int $peer): ?array {
    try {
        // dasselbe Tor wie die volle Ansicht: Tor + Einwilligung „Ghost18Profil“ (g18s_reason) – nicht nur g18_gate
        if (!$me || g18s_reason($me) !== '' || nx_panic_on() || $peer <= 0) return null;
        $uid = (int)$me['id'];
        // Abfragebremse vor jeder Prüfung des Gegenübers (Freunde/Paar zählen nicht); über der Grenze: still nichts (kein Hinweis auf ein Profil)
        if ($peer !== $uid && !g18s_relation($uid, $peer)['freunde'] && !g18s_view_budget($uid, $peer)) return null;
        if (!g18s_peer_ok($peer)) return null;
        if ($peer !== $uid) {
            $ca = g18s_cid($uid); $cb = g18s_cid($peer);
            if ($ca === '' || $cb === '' || g18s_blocked($ca, $cb)) return null;
        }
        $vals = g18s_field_values($peer); $lv = g18s_fields_effective($peer); $o = [];   // eigene Ansicht ebenso: zeigt, was andere wirklich sehen
        foreach (G18P_FIELDS as $k => $l) if ($lv[$k] === 'alle18' && $vals[$k] !== '') $o[$k] = [$l, $vals[$k]];
        return $o ?: null;
    } catch (Throwable $e) { return null; }
}
/** Block „🔞 Ghost18Profil“ für das Community-Profil der Kennung $cid – '' = nichts (dann steht auch nichts im HTML). */
function g18s_community_block_html(?array $me, string $cid): string {
    $peer = $cid !== '' ? g18s_uid_of($cid) : 0;
    $v = $peer > 0 ? g18s_public_view($me, $peer) : null;
    if (!$v) return '';
    $h = '<div class="gc-card gc-xprof sz-xl" id="gc-xprof"><div class="bd"><details class="gc-xdet"><summary><span aria-hidden="true">18+</span> Ghost18Profil</summary>'
        . '<dl class="gc-xdl">';
    foreach ($v as [$l, $x]) $h .= '<dt>' . e($l) . '</dt><dd data-no-i18n>' . nl2br(e($x), false) . '</dd>';
    return $h . '</dl><p><a class="btn btn-sm" href="g18.php?s=profil&amp;p=' . $peer . '">Volle Ansicht im Ghost18</a></p></details></div></div>';
}
const G18S_VIEW_MAX = 30;    // höchstens so viele verschiedene fremde Ghost18Profile je Betrachter …
const G18S_VIEW_WIN = 600;   // … in diesem Zeitfenster (Sekunden)
/**
 * Abfragebremse gegen Aufzählen (g18.php?s=profil&p=<id> bzw. community.php?id=… hochzählen): true = diese Fremdansicht ist erlaubt.
 * Zählt jede neue fremde Kennung – auch nicht vorhandene, ohne Ghost18 oder ohne Freigabe –, damit die Bremse selbst nichts verrät; dieselbe Person
 * zählt im Fenster nur einmal. Freunde/Paar und die eigene Ansicht prüft der Aufrufer vorher (nie gezählt). Ablage ohne Datenbank (gleich auf SQLite
 * und MySQL): je Betrachter eine Datei in data/g18rate, Konto und Gegenüber nur als HMAC (Schlüssel „g18rate“), nach dem Fenster verworfen.
 * Fehler → nicht erlaubt (fail closed).
 */
function g18s_view_budget(int $viewer, int $peer): bool {
    if ($viewer <= 0 || $peer <= 0) return false;
    if ($peer === $viewer) return true;
    $h = false;
    try {
        require_once __DIR__ . '/../core/crypto.php';
        $key = crypto_key('g18rate');
        $dir = DATA_DIR . '/g18rate';
        if (!is_dir($dir)) { @mkdir($dir, 0700, true); @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n"); }
        $f = $dir . '/v_' . substr(hash_hmac('sha256', 'v|' . $viewer, $key), 0, 32) . '.php';
        $h = @fopen($f, 'c+');
        if (!$h || !flock($h, LOCK_EX)) return false;
        $now = g18_now();
        $d = json_decode((string)preg_replace('/^<\?php[^\n]*\n/', '', (string)stream_get_contents($h)), true);
        if (!is_array($d) || !isset($d['w'], $d['s']) || !is_array($d['s']) || $now - (int)$d['w'] >= G18S_VIEW_WIN || $now < (int)$d['w']) $d = ['w' => $now, 's' => []];
        $p = substr(hash_hmac('sha256', 'p|' . $viewer . '|' . $peer, $key), 0, 20);
        $ok = in_array($p, $d['s'], true);
        if (!$ok && count($d['s']) < G18S_VIEW_MAX) { $d['s'][] = $p; $ok = true; }
        ftruncate($h, 0); rewind($h); fwrite($h, "<?php http_response_code(404); exit; ?>\n" . json_encode($d));
        if (mt_rand(1, 200) === 1) foreach (glob($dir . '/v_*.php') ?: [] as $x) if (time() - (int)@filemtime($x) > 2 * G18S_VIEW_WIN) @unlink($x);
        return $ok;
    } catch (Throwable $e) { error_log('ghost18: Abfragebremse – ' . get_class($e)); return false;
    } finally { if ($h) { @flock($h, LOCK_UN); @fclose($h); } }
}
/** Sieht eine Person mit dieser Beziehung ein Feld dieser Stufe? (Tor + Blockierung prüft der Aufrufer) */
function g18s_level_sees(string $lv, array $rel): bool {
    if ($lv === 'alle18') return true;
    if ($lv === 'freunde') return !empty($rel['freunde']);
    if ($lv === 'paar') return !empty($rel['paar']);
    return false;
}

// ---------------------------------------------------------------- Löschen

/** alle E3-Daten eines Kontos weg: Schlüssel, Freigaben (von und an), Abgleich-Kopie, Opt-ins (beide Richtungen), Feld-Freigabe. Nie werfend. */
function g18s_wipe(int $uid): void {
    if ($uid <= 0) return;
    foreach (['DELETE FROM g18_keys WHERE user_id = ?' => 1, 'DELETE FROM g18_share WHERE owner = ? OR peer = ?' => 2, 'DELETE FROM g18_kink_match WHERE user_id = ?' => 1,
        'DELETE FROM g18_match_optin WHERE a = ? OR b = ?' => 2, 'DELETE FROM g18_profile_show WHERE user_id = ?' => 1] as $sql => $n)
        try { site_db()->prepare($sql)->execute(array_fill(0, $n, $uid)); } catch (Throwable $e) { error_log('ghost18: Löschen (E3) – ' . get_class($e)); }
    try { require_once __DIR__ . '/../core/crypto.php'; @unlink(DATA_DIR . '/g18rate/v_' . substr(hash_hmac('sha256', 'v|' . $uid, crypto_key('g18rate')), 0, 32) . '.php'); } catch (Throwable $e) { /* Bremse läuft ohnehin ab */ }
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

// ---------------------------------------------------------------- Ansicht (nur nach bestandenem Tor + Einwilligung; Inhalte aus dem Tresor füllt erst der Browser)

const G18P_SECTIONS = ['profil', 'paar', 'vorlagen'];

/** Formular „Einwilligung widerrufen“ (löscht auch die Daten der Funktion) */
function g18p_revoke_html(string $s, string $note): string {
    return '<section class="panel sz-xl" aria-label="Einwilligung"><form method="post" action="g18.php" class="g18-form g18-row"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e($s) . '">'
        . '<button type="submit" class="btn btn-sm">Einwilligung widerrufen</button><span class="g18-small">' . e($note) . '</span></form></section>';
}
/** Abgleich-Schalter für eine Person */
function g18p_optin_form(int $peer, bool $on, string $back): string {
    return '<form method="post" action="g18.php" class="g18-inline"><input type="hidden" name="act" value="g18k_optin"><input type="hidden" name="s" value="profil">'
        . '<input type="hidden" name="peer" value="' . $peer . '"><input type="hidden" name="on" value="' . ($on ? '0' : '1') . '"><input type="hidden" name="back" value="' . e($back) . '">'
        . '<button type="submit" class="btn btn-sm">' . ($on ? 'Abgleich zurücknehmen' : 'Abgleich erlauben') . '</button></form>';
}
/** Tresor-Entsperren für Kinks/Schlüssel (dasselbe Passwort wie der übrige Tresor) */
function g18p_lock_html(): string {
    return '<form class="g18-form g18v-lock" data-g18k-lock autocomplete="off"><div class="g18-row">'
        . '<label>Tresor-Passwort <input type="password" name="pw" autocomplete="current-password" required minlength="1" maxlength="200"></label>'
        . '<label class="g18v-new" hidden>Passwort wiederholen <input type="password" name="pw2" autocomplete="new-password" maxlength="200"></label>'
        . '<button type="submit" class="btn btn-gold">Entsperren</button></div>'
        . '<p class="g18-small g18v-new" hidden>Neuer Tresor: mindestens 10 Zeichen. Das Passwort wird nirgends gespeichert.</p>'
        . '<progress class="g18v-prog" max="1" value="0" hidden></progress></form>';
}

/** Namen + Stufen für die Anzeige geteilter Blöcke im Browser (nur Positivliste, 18++ nur mit 18++) – als data-Attribute */
function g18p_names_attr(bool $pp): string {
    $n = [];
    foreach (g18k_items() as $id => [, $name, $tier]) if ($tier !== '18pp' || $pp) $n[$id] = $name;
    return ' data-g18k-names="' . e((string)json_encode((object)$n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '" data-g18k-levels="'
        . e((string)json_encode(['levels' => G18K_LEVELS, 'roles' => G18K_ROLES], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
}

/** Bereichs-Seite E3. $peer > 0: Ghost18Profil dieser Person (nur bekannt + freigegeben). */
function g18p_section_html(string $s, array $st, array $me, int $peer = 0): string {
    $uid = (int)$me['id'];
    if (g18s_reason($me) !== '' && $s === 'profil') return '';
    $pp = g18s_pp_me($me);
    if ($s === 'vorlagen') {
        return '<section class="panel sz-xl g18-hero" aria-labelledby="g18tp"><h2 id="g18tp"><span aria-hidden="true">' . gn_ui('buch') . '</span> Vorlagen</h2><div class="g18-intro">' . g18_text_html('vorlagen_intro', $st) . '</div>'
            . '<p class="g18-row"><a class="btn btn-sm" href="nexus.php">Vorlagen in Nexus Web öffnen</a><a class="btn btn-sm" href="g18.php?s=fantasie">Fantasien (Tresor)</a></p>'
            . '<p class="g18-small">Vorlagen liegen weiter in Nexus Web (18+ / ERP → Vorlagen) – dort mit Prüfung, Lizenz-Hinweis und Meldeweg.</p></section>'
            . g18p_revoke_html('vorlagen', 'Widerrufen nimmt den Bereich aus deinem Ghost18.');
    }
    if ($s === 'paar') {
        $cid = g18s_cid($uid); $partner = $cid !== '' ? g18s_partner_cid($cid) : '';
        $pUid = $partner !== '' ? g18s_uid_of($partner) : 0;
        $name = ''; $state = 'Kein bestätigtes Paar-Profil.';
        try { $q = nc_db()->prepare("SELECT name, status FROM adult_couples WHERE (a = ? OR b = ?) AND status IN ('pending','active') ORDER BY id DESC LIMIT 1"); $q->execute([$cid, $cid]);
            if ($r = $q->fetch(PDO::FETCH_ASSOC)) { $name = (string)$r['name']; $state = $r['status'] === 'active' ? 'Bestätigt' : 'Einladung offen'; } } catch (Throwable $e) { /* keine Tabelle */ }
        $ok = $pUid > 0 && !nx_panic_on() && g18s_peer_ok($pUid);
        $h = '<section class="panel sz-xl g18-hero" aria-labelledby="g18pa"><h2 id="g18pa"><span aria-hidden="true">' . gn_ui('herz') . '</span> Paar-Profil</h2><div class="g18-intro">' . g18_text_html('paar_intro', $st) . '</div></section>'
            . '<section class="panel sz-m" aria-labelledby="g18pa2"><h3 id="g18pa2">Euer Paar-Profil</h3><ul class="g18-list"><li><b data-no-i18n>' . e($name !== '' ? $name : '–') . '</b></li><li class="g18-small">' . e($state) . '</li>'
            . ($ok ? '<li>Mit <b data-no-i18n>' . e(g18s_name($pUid)) . '</b> · <a class="btn btn-sm" href="g18.php?s=profil&amp;p=' . $pUid . '">Ghost18Profil ansehen</a></li>' : '')
            . '</ul><p class="g18-row"><a class="btn btn-sm" href="nexus.php">In Nexus Web verwalten</a></p></section>'
            . '<section class="panel sz-m" aria-labelledby="g18pa3" data-g18k-partner="' . ($ok ? $pUid : 0) . '"' . g18p_names_attr($pp) . '><h3 id="g18pa3">Harte Grenzen deines Paares</h3>';
        if (!$ok) $h .= '<p class="g18-small">Erscheint, sobald ihr ein bestätigtes Paar seid und beide das Ghost18Profil eingeschaltet habt.</p>';
        elseif (!g18_consent_has($uid, 'profil')) $h .= '<p class="g18-small">Dafür braucht es deine Einwilligung im <a href="g18.php?s=profil">Ghost18Profil</a> (dort liegt dein Schlüssel).</p>';
        else $h .= '<p class="g18-small">Ende-zu-Ende verschlüsselt – nur mit deinem Tresor-Passwort lesbar.</p>' . g18p_lock_html() . '<ul class="g18-list g18k-out" aria-live="polite"></ul><p class="g18-small g18k-status" role="status"></p>';
        return $h . '</section>' . g18p_revoke_html('paar', 'Widerrufen nimmt den Bereich aus deinem Ghost18 – das Paar-Profil selbst bleibt in Nexus Web.');
    }
    // ---------- Ghost18Profil einer anderen Person ----------
    if ($peer > 0 && $peer !== $uid) {
        // Abfragebremse: für jede fremde Kennung gleich (auch nicht vorhandene) – die Meldung verrät nichts über die Person
        if (!g18s_relation($uid, $peer)['freunde'] && !g18s_view_budget($uid, $peer))
            return '<section class="panel sz-xl"><h2>Ghost18Profil</h2><p>Du hast in kurzer Zeit sehr viele Profile geöffnet. Bitte versuche es in ein paar Minuten noch einmal – Profile deiner Freunde und deines Paares gehen weiterhin.</p><p><a class="btn btn-sm" href="g18.php?s=profil">Zurück</a></p></section>';
        $view = g18s_profile_view($me, $peer);
        if ($view === null) return '<section class="panel sz-xl"><h2>Ghost18Profil</h2><p>Dieses Profil ist für dich nicht verfügbar.</p><p><a class="btn btn-sm" href="g18.php?s=profil">Zurück</a></p></section>';
        $name = g18s_name($peer);
        $h = '<section class="panel sz-xl g18-hero" aria-labelledby="g18pv"><h2 id="g18pv"><span aria-hidden="true">' . gn_ui('person') . '</span> <span data-no-i18n>' . e($name) . '</span></h2>'
            . '<p class="g18-row"><a class="btn btn-sm" href="g18.php?s=profil">← Mein Ghost18Profil</a></p></section>';
        $h .= '<section class="panel sz-m" aria-labelledby="g18pf"><h3 id="g18pf">Profil</h3>';
        if (!$view) $h .= '<p class="g18-small">Keine Felder für dich freigegeben.</p>';
        else { $h .= '<dl class="g18-dl">'; foreach ($view as [$l, $v]) $h .= '<dt>' . e($l) . '</dt><dd data-no-i18n>' . nl2br(e($v), false) . '</dd>'; $h .= '</dl>'; }
        $h .= '</section>';
        if (!g18s_relation($uid, $peer)['freunde']) return $h;   // Fremde (nur „Alle“-Felder): kein Abgleich, keine Freigaben
        $m = g18s_match($me, $peer);
        $h .= '<section class="panel sz-m" aria-labelledby="g18pm"><h3 id="g18pm">Kink-Abgleich</h3><p class="g18-small">' . g18_text_html('match_hint', $st) . '</p>';
        if ($m === null) {
            $mine = g18s_optin_has($uid, $peer);
            $h .= '<p>' . ($mine ? 'Du hast den Abgleich erlaubt – es fehlt noch die Zustimmung der anderen Person.' : 'Ihr habt den Abgleich noch nicht beide erlaubt.') . '</p>'
                . '<p class="g18-row">' . g18p_optin_form($peer, $mine, 'p') . '</p>';
        } else {
            if (!$m) $h .= '<p>Keine gemeinsamen Einträge.</p>';
            else {
                $h .= '<table class="g18-table"><thead><tr><th>Eintrag</th><th>Du</th><th><span data-no-i18n>' . e($name) . '</span></th></tr></thead><tbody>';
                foreach ($m as [, $label, , $ml, $mr, $tl, $tr]) $h .= '<tr><td data-no-i18n>' . e($label) . '</td><td>' . e(G18K_LEVELS[$ml] . ' · ' . G18K_ROLES[$mr]) . '</td><td>' . e(G18K_LEVELS[$tl] . ' · ' . G18K_ROLES[$tr]) . '</td></tr>';
                $h .= '</tbody></table>';
            }
            $h .= '<p class="g18-row">' . g18p_optin_form($peer, true, 'p') . '</p>';
        }
        $h .= '</section>';
        $h .= '<section class="panel sz-xl" aria-labelledby="g18ps" data-g18k-view="' . $peer . '"' . g18p_names_attr($pp) . '><h3 id="g18ps">Mit dir geteilt</h3>'
            . '<p class="g18-small">Ende-zu-Ende verschlüsselt – nur mit deinem Tresor-Passwort lesbar.</p>' . g18p_lock_html()
            . '<ul class="g18-list g18k-out" aria-live="polite"></ul><p class="g18-small g18k-status" role="status"></p></section>';
        return $h;
    }
    // ---------- eigenes Ghost18Profil ----------
    $cat = g18k_catalog($pp);
    $h = '<section class="panel sz-xl g18-hero" aria-labelledby="g18pr"><h2 id="g18pr"><span aria-hidden="true">' . gn_ui('person') . '</span> Ghost18Profil</h2><div class="g18-intro">' . g18_text_html('profil_intro', $st) . '</div>'
        . '<p class="g18-small">' . ($pp ? '✔ <span>18++ aktiv – zusätzliche Kategorien sichtbar.</span>' : g18_text_html('pp_hint', $st) . ' <a href="antrag.php?kat=pp">18++ beantragen</a>') . '</p></section>';
    $h .= '<section class="panel sz-xl" id="g18k" aria-labelledby="g18kh" data-g18k-editor data-g18k-pp="' . ($pp ? 1 : 0) . '" data-g18k-catalog="'
        . e((string)json_encode(['cats' => $cat, 'levels' => G18K_LEVELS, 'roles' => G18K_ROLES, 'vis' => G18K_VIS], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">'
        . '<h3 id="g18kh">🔐 <span>Kinks</span></h3><p>' . g18_text_html('kinks_intro', $st) . '</p><p class="g18-small">' . g18_text_html('kinks_vis_hint', $st) . '</p>'
        . '<noscript><p class="g18-msg g18-warn">Braucht JavaScript – verschlüsselt wird nur in deinem Browser.</p></noscript>' . g18p_lock_html()
        . '<div class="g18k-edit" hidden><div class="g18k-cats"></div><div class="g18-row"><button type="button" class="btn btn-sm" data-g18k="legacy">Aus dem 18+-Steckbrief übernehmen</button>'
        . '<button type="button" class="btn btn-sm btn-gold" data-g18k="save">Verschlüsselt speichern &amp; teilen</button><button type="button" class="btn btn-sm" data-g18k="lock">Sperren</button></div></div>'
        . '<p class="g18-small g18k-status" role="status" aria-live="polite"></p></section>';
    // Personen + Abgleich
    $peers = g18s_peers($me);
    $h .= '<section class="panel sz-m" aria-labelledby="g18pp"><h3 id="g18pp">Bekannte Personen</h3><p class="g18-small">' . g18_text_html('peers_hint', $st) . '</p>';
    if (!$peers) $h .= '<p class="g18-small">Noch niemand: Freunde (gegenseitig folgen oder 18+-Verbindung) bzw. dein Paar erscheinen hier, sobald sie Ghost18 und das Ghost18Profil eingeschaltet haben.</p>';
    else {
        $h .= '<ul class="g18-list">';
        foreach ($peers as $p) $h .= '<li><b data-no-i18n>' . e($p['name']) . '</b> <span class="g18-chip">' . ($p['paar'] ? '💞 <span>Paar</span>' : '👥 <span>Freunde</span>') . '</span>'
            . ($p['optin_me'] && $p['optin_them'] ? ' <span class="g18-chip ok">🔀 <span>Abgleich an</span></span>' : '')
            . ($p['fp'] !== '' ? ' <span class="g18-small" title="Schlüssel-Fingerabdruck – zum Vergleichen mit der Person" data-no-i18n>' . gn_ui('schluessel') . ' ' . e(g18s_fp_show($p['fp'])) . '</span>' : '')
            . ' <a class="btn btn-sm" href="g18.php?s=profil&amp;p=' . (int)$p['uid'] . '">Ansehen</a> ' . g18p_optin_form((int)$p['uid'], $p['optin_me'], '') . '</li>';
        $h .= '</ul>';
    }
    $h .= '<p class="g18-small">' . g18_text_html('match_hint', $st) . '</p></section>';
    // Feld-Freigabe
    $view = g18s_profile_view($me, $uid) ?? [];
    $h .= '<section class="panel sz-m" aria-labelledby="g18pf"><h3 id="g18pf">Feld-Freigabe</h3><p class="g18-small">' . g18_text_html('fields_hint', $st) . '</p>'
        . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18p_fields"><input type="hidden" name="s" value="profil"><table class="g18-table"><tbody>';
    foreach ($view as $k => [$l, $v, $lv]) {
        $h .= '<tr><td><label for="g18pf-' . e($k) . '">' . e($l) . '</label><div class="g18-small" data-no-i18n>' . e($v !== '' ? mb_strimwidth($v, 0, 80, '…') : '–') . '</div></td><td><select id="g18pf-' . e($k) . '" name="f[' . e($k) . ']">';
        foreach (G18P_LEVELS as $lk => $ll) $h .= '<option value="' . e($lk) . '"' . ($lk === $lv ? ' selected' : '') . '>' . e($ll) . '</option>';
        $h .= '</select></td></tr>';
    }
    if (($view['couple'][2] ?? '') === 'alle18' && !g18s_couple_both_all($uid))
        $h .= '<tr><td colspan="2" class="g18-small">Paar-Profil: für „Alle“ erst sichtbar, wenn auch dein Paar es auf „Alle“ stellt – bis dahin sehen es nur Freunde und dein Paar.</td></tr>';
    $h .= '</tbody></table><p class="g18-row"><button type="submit" class="btn btn-sm">Freigabe speichern</button></p></form>'
        . '<p class="g18-small">Die Werte kommen aus deinem 18+-Steckbrief in Nexus Web / VRC Nexus.</p>'
        . '<p class="g18-small"><span>„Alle (nur Verified 18+)“: sichtbar für jede Person, die selbst Verified 18+ ist und Ghost18 eingeschaltet hat – hier und eingeklappt in deinem Community-Profil, nie für Gäste oder Blockierte.</span> <span>Link zu deinem Ghost18Profil:</span> <a href="g18.php?s=profil&amp;p=' . $uid . '" data-no-i18n>g18.php?s=profil&amp;p=' . $uid . '</a></p></section>';
    return $h . g18p_revoke_html('profil', 'Widerrufen löscht auch dein Kink-Profil im Tresor, deinen Schlüssel, alle Freigaben und den Abgleich.');
}
