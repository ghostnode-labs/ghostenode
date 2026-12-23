<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 E5 – Fernsteuerung im Browser (eigene Umsetzung). Ansicht: assets/js/g18-remote.js, Protokoll/Prüfung: assets/js/g18-remote-core.js,
 * Live-Weg: Live-Dienst (Repo vrc_nexus, apps/nexus-live, Verbindungsart „toyweb“), Prüfweg des Dienstes: g18live.php.
 *
 * Wer darf steuern: nur, wen die empfangende Person (owner) ausdrücklich freigibt – Grund „paar“ (bestätigtes Paar-Profil, adult_couples,
 * serverseitig geprüft – bei jeder Prüfung neu) oder „vertrauen“ (Person auf der eigenen Vertrauensliste mit „darf steuern“ – die Liste liegt
 * verschlüsselt im Tresor, der Server kann sie nicht lesen: die Seite schlägt nur solche Personen vor, die Freigabe selbst ist die bewusste
 * Entscheidung der empfangenden Person). Beide Seiten: offenes Konto-Tor (Verified 18+, Recht, Opt-in, kein Bann/Not-Aus/Wartung),
 * Einwilligung „Fernsteuerung“, nicht gegenseitig blockiert (chat_blocks). Freigabe mit eigener Obergrenze (0–100 %) und Ablauf;
 * jederzeit widerrufbar – von beiden Seiten.
 *
 * Schlüssel: die Steuernden erzeugen im Browser ein ECDSA-P-256-Schlüsselpaar je Freigabe (privater Schlüssel nicht extrahierbar, nur im
 * Browser). Beim Annehmen geht nur der öffentliche Schlüssel (65 Byte, unkomprimiert, Base64url) an den Server; die empfangende Seite holt ihn
 * mit der Freigabe-Liste und prüft jede Signatur selbst (Zeitstempel ≤ 10 s, Zähler steigt, Obergrenze). Fingerabdruck (kid) für beide sichtbar.
 *
 * Live-Anmeldung: kurzlebige Anmeldung (G18R_TOK_TTL) nach dem vollen Tor + Einwilligung + kein Not-Aus, gebunden an Konto UND Sitzung der
 * Webseite (Zeile in user_sessions muss noch da sein). Gespeichert nur als Hash. Der Live-Dienst fragt g18live.php (gemeinsamer Schlüssel
 * GN_LIVE_SECRET) und bekommt nur: eigene Kennung (box), ob empfangen werden darf, an wen gesendet werden darf (Kennungen) – keine Namen,
 * keine Befehle. Befehle laufen nur durch den Dienst und werden nirgends gespeichert.
 *
 * Speicher (Migration 24): g18_remote_grant, g18_remote_tok; Einstellung je Konto in user_kv (G18R_PREF): eigene Fern-Höchststärke (rmax).
 * App-Weg (VRC Nexus, nxp_toy_*): bleibt unverändert in nexus.php; Ghost18 zeigt dieselben Partner-Links hinter dem eigenen Tor (g18r_app_*).
 */
require_once __DIR__ . '/ghost18.php';

const G18R_PREF = 'g18_remote';
const G18R_DEF = ['rmax' => 30];
const G18R_TOK_TTL = 300;          // Sekunden – die Seite holt rechtzeitig eine neue Anmeldung
const G18R_GRANT_MAX = 10;         // gleichzeitig offene Freigaben je empfangender Person
const G18R_TRY_MAX = 20;          // Freigabe-Versuche je Stunde und Konto (gegen Durchprobieren)
const G18R_MAX_MIN = 43200;        // längster Ablauf: 30 Tage (0 = bis zum Widerruf)
const G18R_BASIS = ['paar' => 'Bestätigtes Paar', 'vertrauen' => 'Vertrauensliste („darf steuern“)'];
const G18R_STATUS = ['offen' => 'wartet auf Schlüssel', 'aktiv' => 'aktiv', 'beendet' => 'beendet', 'abgelaufen' => 'abgelaufen'];
const G18R_SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';   // DER-Kopf: öffentlicher P-256-Schlüssel (unkomprimiert)

// ---------------------------------------------------------------- Einstellungen

function g18r_cfg(int $uid): array {
    $c = G18R_DEF;
    try { $j = json_decode(user_pref($uid, G18R_PREF, ''), true); if (is_array($j) && isset($j['rmax'])) $c['rmax'] = max(0, min(100, (int)$j['rmax'])); }
    catch (Throwable $e) { $c['rmax'] = 0; }
    return $c;
}
function g18r_cfg_set(?array $me, array $in): array {
    if (($r = g18_feature_reason($me, 'remote')) !== '') throw new G18Error(g18_reason_text($r));
    $m = trim((string)($in['rmax'] ?? ''));
    if (!preg_match('/^\d{1,3}$/', $m) || (int)$m > 100) throw new G18Error('Fern-Höchststärke 0 bis 100 %.');
    $old = g18r_cfg((int)$me['id']);
    $c = ['rmax' => (int)$m];
    $keep = json_decode(user_pref((int)$me['id'], G18R_PREF, ''), true);   // Versuchs-Zähler bleibt (sonst ließe sich die Bremse zurücksetzen)
    user_pref_set((int)$me['id'], G18R_PREF, (string)json_encode($c + (is_array($keep) && isset($keep['try']) ? ['try' => $keep['try']] : [])));
    if ($old['rmax'] !== $c['rmax']) g18_log('Fern-Höchststärke', $me, $old['rmax'] . ' % → ' . $c['rmax'] . ' %');
    return $c;
}

/**
 * Bremse für Freigabe-Versuche (Prüfung E5): höchstens G18R_TRY_MAX je Stunde und Konto. Ein erfolgreiches Anlegen verrät zwangsläufig, dass die
 * Gegenseite das Tor besteht – die Bremse macht das Durchprobieren vieler Kennungen unpraktisch. Zähler liegt in derselben Einstellung (user_kv
 * g18_remote, Export/Löschen schon erfasst). Fehler beim Lesen → zählt als erschöpft (fail closed).
 */
function g18r_try(int $uid): void {
    $h = intdiv(g18_now(), 3600);
    try { $j = json_decode(user_pref($uid, G18R_PREF, ''), true); } catch (Throwable $e) { throw new G18Error('Gerade nicht möglich – bitte später erneut.'); }
    $j = is_array($j) ? $j : [];
    $t = is_array($j['try'] ?? null) && (int)($j['try'][0] ?? -1) === $h ? [$h, (int)($j['try'][1] ?? 0)] : [$h, 0];
    if ($t[1] >= G18R_TRY_MAX) throw new G18Error('Zu viele Freigabe-Versuche – bitte in einer Stunde erneut.');
    $t[1]++;
    $j['try'] = $t; if (!isset($j['rmax'])) $j['rmax'] = G18R_DEF['rmax'];
    user_pref_set($uid, G18R_PREF, (string)json_encode($j));
}

// ---------------------------------------------------------------- Prüfungen

/** Live-Kennung eines Kontos (eigener Namensraum – nie gleich einer App-Kennung aus der VRChat-ID) */
function g18r_box(int $uid): string { return hash('sha256', 'g18web|' . $uid); }

/**
 * Konto-Tor OHNE Sitzung (für den Live-Dienst und die Gegenseite): wie g18_gate_base, aber die Teile, die nur in der eigenen Sitzung prüfbar sind
 * (Sicherheitsstufe, zweiter Faktor, Sitzung) wurden beim Ausstellen der Anmeldung geprüft und sind über die Sitzungs-Bindung abgedeckt.
 * Not-Aus gilt hier für ALLE (auch die Besitzerin) – Spielzeug. '' = ok, sonst Grund. Fehler → 'fehler' (fail closed).
 */
function g18r_account_reason(int $uid, bool $consent = true): string {
    try {
        if ($uid <= 0) return 'login';
        $u = user_load($uid);
        if (!$u || !(int)$u['active']) return 'gesperrt';
        if (user_expired($u)) return 'abgelaufen';
        if (g18_banned($uid)) return 'gebannt';
        if (acc18_excluded($u)) return 'dienst';
        if (setting('maintenance', '0') === '1') return 'wartung';
        if (g18t_panic()) return 'panik';
        $owner = acc18_is_real_owner($u);
        if (!$owner && !in_array(G18_PERM, roles_user_permissions($uid), true)) return 'recht';
        if (!botsso_verified18($u, $owner)) return 'alter';
        if (!empty($u['must_change_pw'])) return 'passwort';
        if (!g18_optin_on($uid)) return 'optin';
        if ($consent && !g18_consent_has($uid, 'remote')) return 'einwilligung';
        return '';
    } catch (Throwable $e) {
        error_log('ghost18 remote: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/** Kennungen einer Person für Sperren (VRChat-ID, GhostID intern gn_<Konto>) */
function g18r_ids(int $uid): array { $o = ['gn_' . $uid]; $v = g18_own_vid($uid); if ($v !== '') $o[] = $v; return $o; }

/** gegenseitig blockiert (Chat-Sperren in beide Richtungen)? Fehler → ja (fail closed) */
function g18r_blocked(int $a, int $b): bool {
    try {
        $ia = g18r_ids($a); $ib = g18r_ids($b);
        $ph = fn(array $x) => implode(',', array_fill(0, count($x), '?'));
        $st = nx_db()->prepare('SELECT 1 FROM chat_blocks WHERE (owner IN (' . $ph($ia) . ') AND blocked IN (' . $ph($ib) . ')) OR (owner IN (' . $ph($ib) . ') AND blocked IN (' . $ph($ia) . ')) LIMIT 1');
        $st->execute(array_merge($ia, $ib, $ib, $ia));
        $v = (bool)$st->fetchColumn(); $st->closeCursor();
        return $v;
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), 'chat_blocks') && (str_contains($e->getMessage(), 'no such table') || str_contains($e->getMessage(), "doesn't exist"))) return false;   // Chat nie eingerichtet
        error_log('ghost18 remote: Sperren nicht lesbar – ' . $e->getMessage());
        return true;
    }
}

/** bestätigtes (aktives) Paar-Profil zwischen den beiden Konten? Fehler → nein */
function g18r_couple(int $a, int $b): bool {
    try {
        $va = g18_own_vid($a); $vb = g18_own_vid($b);
        if ($va === '' || $vb === '' || $va === $vb) return false;
        $st = nx_db()->prepare("SELECT 1 FROM adult_couples WHERE status = 'active' AND ((a = ? AND b = ?) OR (a = ? AND b = ?)) LIMIT 1");
        $st->execute([$va, $vb, $vb, $va]);
        $v = (bool)$st->fetchColumn(); $st->closeCursor();
        return $v;
    } catch (Throwable $e) { return false; }
}

/** Person zu einer Eingabe: öffentliche GhostID (gn_…) oder VRChat-ID (usr_…, über das verbundene Webseiten-Konto). 0 = unbekannt/mehrdeutig. */
function g18r_resolve(string $ref): int {
    $ref = strtolower(trim($ref));
    if (preg_match('#^https?://\S*/(usr_[0-9a-f-]{36})#', $ref, $m)) $ref = $m[1];
    if (function_exists('gid_pub_ok') && gid_pub_ok($ref)) return gid_uid_of_pub($ref);
    if (!nx_uid_ok($ref)) return 0;
    try {
        $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE lower(vrc_id) = ?'); $st->execute([$ref]);
        $ids = array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
        return count($ids) === 1 ? $ids[0] : 0;
    } catch (Throwable $e) { return 0; }
}

/** Darf $partner (Steuernde) $owner (Empfangende) über diese Freigabe gerade steuern? '' = ja, sonst Grund */
function g18r_grant_reason(array $g): string {
    if (($g['status'] ?? '') !== 'aktiv') return 'freigabe';
    if ((int)$g['expires'] > 0 && (int)$g['expires'] <= g18_now()) return 'freigabe';
    if ((string)$g['pub'] === '') return 'freigabe';
    $o = (int)$g['owner']; $p = (int)$g['partner'];
    if (($r = g18r_account_reason($o)) !== '') return 'owner_' . $r;
    if (($r = g18r_account_reason($p)) !== '') return 'partner_' . $r;
    if (g18r_blocked($o, $p)) return 'gesperrt';
    if ($g['basis'] === 'paar' && !g18r_couple($o, $p)) return 'paar';
    return '';
}

// ---------------------------------------------------------------- Freigaben

function g18r_row(string $id): ?array {
    if (!preg_match('/^[0-9a-f]{20}$/', $id)) return null;
    $st = site_db()->prepare('SELECT * FROM g18_remote_grant WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}
/** abgelaufene Freigaben einmal als solche markieren (und die Gegenseite stoppen) */
function g18r_expire(array &$g): void {
    if (in_array($g['status'], ['offen', 'aktiv'], true) && (int)$g['expires'] > 0 && (int)$g['expires'] <= g18_now()) {
        site_db()->prepare("UPDATE g18_remote_grant SET status = 'abgelaufen', ended = ? WHERE id = ? AND status IN ('offen', 'aktiv')")->execute([(int)$g['expires'], $g['id']]);
        $g['status'] = 'abgelaufen'; $g['ended'] = (int)$g['expires'];
        g18r_live(g18r_box((int)$g['owner']), 'stop'); g18r_live(g18r_box((int)$g['partner']), 'refresh');
    }
}
/** öffentlicher Schlüssel: Base64url von 65 Byte (0x04 ‖ x ‖ y), ein gültiger Punkt auf P-256 → [Base64url, kid] */
function g18r_pub_check(string $b64u): array {
    $b64u = trim($b64u);
    if (!preg_match('/^[A-Za-z0-9_-]{86,88}$/', $b64u)) throw new G18Error('Öffentlicher Schlüssel ungültig.');
    $raw = base64_decode(strtr($b64u, '-_', '+/') . str_repeat('=', (4 - strlen($b64u) % 4) % 4), true);
    if (!is_string($raw) || strlen($raw) !== 65 || $raw[0] !== "\x04") throw new G18Error('Öffentlicher Schlüssel ungültig.');
    if (function_exists('openssl_pkey_get_public')) {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(G18R_SPKI) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $k = @openssl_pkey_get_public($pem);
        $d = $k ? openssl_pkey_get_details($k) : false;
        if (!$d || ($d['ec']['curve_name'] ?? '') !== 'prime256v1') throw new G18Error('Öffentlicher Schlüssel ungültig (kein P-256-Punkt).');
    }
    return [rtrim(strtr(base64_encode($raw), '+/', '-_'), '='), substr(hash('sha256', $raw), 0, 16)];
}
function g18r_name(int $uid): string {
    try { $u = user_load($uid); return $u ? mb_substr((string)($u['display_name'] ?: $u['username']), 0, 60) : ''; } catch (Throwable $e) { return ''; }
}

/** Freigabe anlegen (empfangende Person). $in: partner (gn_…/usr_…), basis, cap (0–100), minutes (0 = bis Widerruf), trust_ok */
function g18r_grant_create(?array $me, array $in): array {
    if (($r = g18_feature_reason($me, 'remote')) !== '') throw new G18Error(g18_reason_text($r));
    if (g18t_panic()) throw new G18Error(g18_reason_text('panik'));
    $uid = (int)$me['id'];
    // Reihenfolge (Prüfung E5): erst alles, was nur von der eigenen Eingabe abhängt, dann das Paar (kennt die anlegende Person ohnehin), ZULETZT das
    // Konto-Tor der Gegenseite – sonst verrät eine andere Fehlermeldung, dass die Gegenseite das Tor besteht (18+-Stand ausforschen).
    $basis = (string)($in['basis'] ?? '');
    if (!isset(G18R_BASIS[$basis])) throw new G18Error('Bitte wählen: bestätigtes Paar oder Vertrauensliste.');
    $cap = trim((string)($in['cap'] ?? ''));
    if (!preg_match('/^\d{1,3}$/', $cap) || (int)$cap < 1 || (int)$cap > 100) throw new G18Error('Obergrenze 1 bis 100 %.');
    $min = trim((string)($in['minutes'] ?? '60'));
    if (!preg_match('/^\d{1,5}$/', $min) || (int)$min > G18R_MAX_MIN || ((int)$min > 0 && (int)$min < 5)) throw new G18Error('Dauer 5 Minuten bis 30 Tage (0 = bis zum Widerruf).');
    if ($basis === 'vertrauen' && ($in['trust_ok'] ?? '') !== '1') throw new G18Error('Bitte bestätigen, dass die Person auf deiner Vertrauensliste steht und steuern darf.');
    $p = g18r_resolve((string)($in['partner'] ?? ''));
    if ($p <= 0) throw new G18Error('Person nicht gefunden – GhostID (gn_…) oder VRChat-ID (usr_…) eingeben.');
    if ($p === $uid) throw new G18Error('Dich selbst musst du nicht freigeben.');
    g18r_try($uid);   // Bremse gegen Durchprobieren fremder Konten (zählt jeden Versuch mit gültiger Eingabe, auch abgelehnte)
    if ($basis === 'paar' && !g18r_couple($uid, $p)) throw new G18Error('Ihr habt kein bestätigtes Paar-Profil – sonst die Vertrauensliste wählen.');
    // Gegenseite: gleiche Begründung für alle Fälle, damit niemand den 18+-Stand fremder Konten ausforschen kann
    $why = 'Diese Person kann gerade nicht freigegeben werden (beide brauchen Verified 18+, den eingeschalteten Bereich und keine Sperre).';
    if (g18r_account_reason($p, false) !== '' || g18r_blocked($uid, $p)) throw new G18Error($why);
    $db = site_db();
    $st = $db->prepare("SELECT * FROM g18_remote_grant WHERE owner = ? AND status IN ('offen', 'aktiv')"); $st->execute([$uid]);
    $open = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) { g18r_expire($g); if (in_array($g['status'], ['offen', 'aktiv'], true)) $open[] = $g; }
    if (array_filter($open, fn($g) => (int)$g['partner'] === $p)) throw new G18Error('Für diese Person gibt es schon eine offene Freigabe – erst beenden.');
    if (count($open) >= G18R_GRANT_MAX) throw new G18Error('Höchstens ' . G18R_GRANT_MAX . ' offene Freigaben.');
    $id = bin2hex(random_bytes(10)); $now = g18_now();
    $db->prepare("INSERT INTO g18_remote_grant (id, owner, partner, basis, cap, status, created, expires, accepted, pub, kid, ended, ended_by) VALUES (?, ?, ?, ?, ?, 'offen', ?, ?, 0, '', '', 0, 0)")
        ->execute([$id, $uid, $p, $basis, (int)$cap, $now, (int)$min > 0 ? $now + (int)$min * 60 : 0]);
    g18_log('Fernsteuerung freigegeben', $me, $basis . ', max. ' . (int)$cap . ' %, ' . ((int)$min ?: 'unbegrenzt') . ' min');
    g18r_live(g18r_box($p), 'refresh');
    return ['id' => $id];
}

/** Steuernde nehmen an bzw. tauschen den Schlüssel (neues Gerät): öffentlicher Schlüssel wird gespeichert, Freigabe wird aktiv */
function g18r_grant_accept(?array $me, string $id, string $pub): array {
    if (($r = g18_feature_reason($me, 'remote')) !== '') throw new G18Error(g18_reason_text($r));
    if (g18t_panic()) throw new G18Error(g18_reason_text('panik'));
    $g = g18r_row($id);
    if (!$g || (int)$g['partner'] !== (int)$me['id']) throw new G18Error('Freigabe nicht gefunden.');
    g18r_expire($g);
    if (!in_array($g['status'], ['offen', 'aktiv'], true)) throw new G18Error('Diese Freigabe ist ' . (G18R_STATUS[$g['status']] ?? 'zu') . '.');
    if (g18r_blocked((int)$g['owner'], (int)$g['partner'])) throw new G18Error('Freigabe nicht gefunden.');
    [$b, $kid] = g18r_pub_check($pub);
    site_db()->prepare("UPDATE g18_remote_grant SET pub = ?, kid = ?, status = 'aktiv', accepted = ? WHERE id = ? AND status IN ('offen', 'aktiv')")->execute([$b, $kid, g18_now(), $id]);
    g18_log($g['status'] === 'aktiv' ? 'Fernsteuer-Schlüssel getauscht' : 'Fernsteuer-Freigabe angenommen', $me, 'kid ' . $kid);
    g18r_live(g18r_box((int)$g['owner']), $g['status'] === 'aktiv' ? 'stop' : 'refresh');   // neuer Schlüssel: alles anhalten, Empfänger lädt neu
    g18r_live(g18r_box((int)$g['owner']), 'refresh');
    return ['id' => $id, 'kid' => $kid];
}

/** Beenden/Widerrufen – geht IMMER (auch ohne Tor/Einwilligung/bei Not-Aus), für beide Seiten. Stoppt die empfangende Seite. */
function g18r_grant_end(?array $me, string $id): array {
    if (!$me || empty($me['id'])) throw new G18Error(g18_reason_text('login'));   // Beenden geht auch in „Ansicht als Rolle“
    $g = g18r_row($id); $uid = (int)$me['id'];
    if (!$g || ((int)$g['owner'] !== $uid && (int)$g['partner'] !== $uid)) throw new G18Error('Freigabe nicht gefunden.');
    if (in_array($g['status'], ['offen', 'aktiv'], true)) {
        site_db()->prepare("UPDATE g18_remote_grant SET status = 'beendet', ended = ?, ended_by = ? WHERE id = ? AND status IN ('offen', 'aktiv')")->execute([g18_now(), $uid, $id]);
        g18_log('Fernsteuer-Freigabe beendet', $me, (int)$g['owner'] === $uid ? 'von der empfangenden Person' : 'von der steuernden Person');
    }
    g18r_live(g18r_box((int)$g['owner']), 'stop');
    g18r_live(g18r_box((int)$g['owner']), 'refresh');
    g18r_live(g18r_box((int)$g['partner']), 'refresh');
    return ['id' => $id, 'status' => 'beendet'];
}

/** alle Freigaben (beide Rollen) beenden und Anmeldungen löschen – Opt-out, Widerruf der Einwilligung, Konto löschen */
function g18r_end_all(int $uid, string $why = ''): int {
    if ($uid <= 0) return 0;
    $n = 0;
    try {
        $db = site_db();
        $st = $db->prepare("SELECT id, owner, partner FROM g18_remote_grant WHERE (owner = ? OR partner = ?) AND status IN ('offen', 'aktiv')"); $st->execute([$uid, $uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $up = $db->prepare("UPDATE g18_remote_grant SET status = 'beendet', ended = ?, ended_by = ? WHERE id = ?");
        foreach ($rows as $g) { $up->execute([g18_now(), $uid, $g['id']]); $n++; g18r_live(g18r_box((int)$g['owner']), 'stop'); g18r_live(g18r_box((int)$g['owner'] === $uid ? (int)$g['partner'] : (int)$g['owner']), 'refresh'); }
        $db->prepare('DELETE FROM g18_remote_tok WHERE user_id = ?')->execute([$uid]);
        g18r_live(g18r_box($uid), 'close');
    } catch (Throwable $e) { error_log('ghost18 remote: Beenden fehlgeschlagen – ' . $e->getMessage()); }
    return $n;
}

/** Liste für die eigene Seite (nur eigene Freigaben, beide Rollen). Öffentliche Schlüssel nur für die empfangende Seite (prüft damit selbst). */
function g18r_state(?array $me): array {
    if (($r = g18_feature_reason($me, 'remote')) !== '') throw new G18Error(g18_reason_text($r));
    $uid = (int)$me['id'];
    [$mine, $ctl] = g18r_lists($uid);
    return ['box' => g18r_box($uid), 'rmax' => g18r_cfg($uid)['rmax'], 'mine' => $mine, 'ctl' => $ctl, 'rev' => g18r_rev($uid), 'now' => g18_now()];
}
/** Freigaben eines Kontos (ohne Tor – die Aufrufer prüfen es) → [eingehend (mine), ausgehend (ctl)] */
function g18r_lists(int $uid): array {
    $st = site_db()->prepare('SELECT * FROM g18_remote_grant WHERE (owner = ? OR partner = ?) AND (status IN (\'offen\', \'aktiv\') OR ended > ?) ORDER BY created DESC LIMIT 60');
    $st->execute([$uid, $uid, g18_now() - 7 * 86400]);
    $mine = []; $ctl = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        g18r_expire($g);
        $own = (int)$g['owner'] === $uid; $other = $own ? (int)$g['partner'] : (int)$g['owner'];
        $why = $g['status'] === 'aktiv' ? g18r_grant_reason($g) : 'freigabe';
        $o = ['id' => $g['id'], 'basis' => $g['basis'], 'cap' => (int)$g['cap'], 'status' => $g['status'], 'created' => (int)$g['created'], 'expires' => (int)$g['expires'],
              'left' => (int)$g['expires'] > 0 ? max(0, (int)$g['expires'] - g18_now()) : null, 'kid' => (string)$g['kid'], 'name' => g18r_name($other),
              'gid' => function_exists('gid_pub_of') ? gid_pub_of($other) : '', 'ready' => $why === ''];
        if ($own) { $o['pub'] = $g['status'] === 'aktiv' ? (string)$g['pub'] : ''; $o['from'] = g18r_box($other); $mine[] = $o; }
        else { $o['to'] = g18r_box($other); $ctl[] = $o; }
    }
    return [$mine, $ctl];
}
/** Stand der eingehenden Freigaben (Kennung, Schlüssel, Grenze, Ablauf) – ändert sich etwas, lädt die empfangende Seite neu */
function g18r_rev(int $uid): string {
    try {
        $st = site_db()->prepare("SELECT id, status, cap, expires, kid, owner, partner, basis, pub FROM g18_remote_grant WHERE (owner = ? OR partner = ?) AND status IN ('offen', 'aktiv') ORDER BY id"); $st->execute([$uid, $uid]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
            // Prüfung E5: bei eingehenden aktiven Freigaben auch „gerade erlaubt?“ (Bann, Sperre, Paar aufgelöst, Einwilligung der Steuernden weg …) –
            // sonst merkt die empfangende Seite das erst beim nächsten Neu-Prüfen des Live-Dienstes (bis 30–60 s)
            $ready = (int)$g['owner'] === $uid && $g['status'] === 'aktiv' ? (g18r_grant_reason($g) === '' ? 1 : 0) : -1;
            $rows[] = [$g['id'], $g['status'], (int)$g['cap'], (int)$g['expires'], $g['kid'], $ready];
        }
        return substr(hash('sha256', json_encode($rows) . '|' . g18r_cfg($uid)['rmax']), 0, 16);
    } catch (Throwable $e) { return 'x'; }
}
/** Zusätze für den Herzschlag der Seite Fernsteuerung */
function g18r_beat_extra(int $uid): array { return ['rmax' => g18r_cfg($uid)['rmax'], 'rrev' => g18r_rev($uid)]; }

// ---------------------------------------------------------------- Live-Anmeldung

/** kurzlebige Anmeldung für den Live-Dienst ausstellen (volles Tor + Einwilligung + kein Not-Aus), an Konto + Sitzung gebunden */
function g18r_token_issue(?array $me): array {
    if (($r = g18_feature_reason($me, 'remote')) !== '') throw new G18Error(g18_reason_text($r));
    if (g18t_panic()) throw new G18Error(g18_reason_text('panik'));
    $sid = current_session_id();
    if ($sid === '') throw new G18Error(g18_reason_text('login'));
    $uid = (int)$me['id']; $db = site_db(); $now = g18_now();
    $db->prepare('DELETE FROM g18_remote_tok WHERE expires < ?')->execute([$now]);
    $st = $db->prepare('SELECT COUNT(*) FROM g18_remote_tok WHERE user_id = ?'); $st->execute([$uid]); $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n >= 20) $db->prepare('DELETE FROM g18_remote_tok WHERE user_id = ? AND created < ?')->execute([$uid, $now - 60]);   // höchstens ein paar gültige je Konto
    $tok = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO g18_remote_tok (hash, user_id, sid, created, expires) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tok), $uid, hash('sha256', $sid), $now, $now + G18R_TOK_TTL]);
    return ['token' => $tok, 'ttl' => G18R_TOK_TTL, 'box' => g18r_box($uid), 'live' => g18r_live_url()];
}

/**
 * Prüfweg des Live-Dienstes: Anmeldung → [HTTP-Code, Antwort]. Antwort nur: box (eigene Kennung), recv (darf empfangen), to (Kennungen der
 * Personen, die dieses Konto gerade steuern darf). Keine Namen, keine Inhalte. Jede Prüfung neu (Tor, Einwilligung, Sitzung, Freigaben, Paar, Sperren).
 */
function g18r_token_who(string $token): array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return [401, ['error' => 'Anmeldung ungültig.']];
    try {
        $db = site_db();
        $st = $db->prepare('SELECT user_id, sid, expires FROM g18_remote_tok WHERE hash = ?'); $st->execute([hash('sha256', $token)]);
        $t = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$t || (int)$t['expires'] <= g18_now()) return [401, ['error' => 'Anmeldung abgelaufen.']];
        $uid = (int)$t['user_id'];
        // Sitzung der Webseite muss noch bestehen (Abmelden / Sitzung beenden → Live-Verbindung fällt)
        $alive = false;
        $ss = $db->prepare('SELECT id FROM user_sessions WHERE user_id = ?'); $ss->execute([$uid]);
        foreach ($ss->fetchAll(PDO::FETCH_COLUMN) as $sid) if (hash_equals((string)$t['sid'], hash('sha256', (string)$sid))) { $alive = true; break; }
        if (!$alive) return [401, ['error' => 'Sitzung beendet.']];
        if (($r = g18r_account_reason($uid)) !== '') return [403, ['error' => 'Kein Zugang.', 'why' => $r]];
        $to = [];
        $gs = $db->prepare("SELECT * FROM g18_remote_grant WHERE partner = ? AND status = 'aktiv'"); $gs->execute([$uid]);
        foreach ($gs->fetchAll(PDO::FETCH_ASSOC) as $g) { g18r_expire($g); if (g18r_grant_reason($g) === '') $to[] = g18r_box((int)$g['owner']); }
        return [200, ['box' => g18r_box($uid), 'recv' => true, 'to' => array_values(array_unique($to))]];
    } catch (Throwable $e) {
        error_log('ghost18 remote: Live-Prüfung – ' . $e->getMessage());
        return [500, ['error' => 'Serverfehler.']];
    }
}

/** öffentliche Adresse des Live-Dienstes (WebSocket) – GN_LIVE_PUBLIC oder dieselbe Domain unter /live/ws */
function g18r_live_url(): string {
    $env = trim((string)getenv('GN_LIVE_PUBLIC'));
    if (preg_match('#^wss://[a-z0-9.\-]+(:\d{2,5})?/[\w/.\-]*$#i', $env)) return $env;
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    return $host !== '' ? 'wss://' . $host . '/live/ws' : '';
}
/** CSP der Seite Fernsteuerung: wie die Spielzeug-Seiten (Loopback-Brücke) plus genau der Live-Dienst (wss) */
function g18r_csp(array $toysCfg): string {
    $csp = g18t_csp($toysCfg);
    if (!preg_match('#^(wss://[a-z0-9.\-]+(?::\d{2,5})?)/#i', g18r_live_url(), $m)) return $csp;
    return preg_replace("/connect-src 'self' /", "connect-src 'self' " . strtolower($m[1]) . ' ', $csp, 1);
}

/** Live-Dienst anstupsen: ev = stop (Empfänger stoppt alles) | refresh (Rechte neu prüfen) | close (Verbindungen schließen). Fehler stören nie. */
function g18r_live(string $box, string $ev): void {
    if (!preg_match('/^[0-9a-f]{64}$/', $box) || !in_array($ev, ['stop', 'refresh', 'close'], true)) return;
    if (isset($GLOBALS['__g18r_live_log'])) { $GLOBALS['__g18r_live_log'][] = [$box, $ev]; return; }
    $secret = (string)getenv('GN_LIVE_SECRET');
    if (strlen($secret) < 32) return;
    $url = rtrim((string)(getenv('GN_LIVE_URL') ?: 'http://127.0.0.1:18093'), '/') . '/live/toyweb';
    if (!preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?/#', $url)) return;   // nur der lokale Dienst
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 0.8, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-GhostNode-Live: " . $secret . "\r\n", 'content' => json_encode(['box' => $box, 'ev' => $ev])]]);
    @file_get_contents($url, false, $ctx);
}

// ---------------------------------------------------------------- App-Weg (VRC Nexus, nxp_toy_*) hinter dem Ghost18-Tor

/** Nexus-Konto zur VRChat-Verbindung – null, wenn keins (dann zeigt die Seite nur einen Hinweis) */
function g18r_app_who(array $me): ?array {
    try {
        require_once __DIR__ . '/nexusplus.php';
        if (g18_own_vid((int)$me['id']) === '') return null;
        return nxweb_who((int)$me['id']);
    } catch (Throwable $e) { return null; }
}
/** Partner-Links der App (dieselben Daten wie nexus.php) – Tor + Einwilligung „Fernsteuerung“ */
function g18r_app_state(?array $me): array {
    if (($r = g18_feature_reason($me, 'remote')) !== '') throw new G18Error(g18_reason_text($r));
    $who = g18r_app_who($me);
    if (!$who) return ['none' => true];
    try { return nxp_toy_status($who); } catch (NcError $e) { throw new G18Error($e->getMessage()); }
}
/**
 * Aktion auf einem App-Link: accept | pause | resume | end | stop | create. Stopp, Pause und Beenden gehen immer (auch ohne Einwilligung/Tor/18+-Freigabe,
 * nur am eigenen Link); ohne offenes Tor enthält die Antwort nur die Meldung. „Ansicht als Rolle“: nur stop, pause, end (nie Weiter, Annehmen, Anlegen oder Stärke) – die Antwort enthält dort nur die Meldung.
 */
function g18r_app_do(?array $me, string $do, array $in): array {
    $safe = in_array($do, ['stop', 'pause', 'end'], true);
    if (!$me || empty($me['id'])) throw new G18Error(g18_reason_text('login'));
    $pv = !empty($me['preview']);
    if ($pv && !in_array($do, ['stop', 'pause', 'end'], true)) throw new G18Error(g18_reason_text('vorschau'));
    $r = $pv ? 'vorschau' : g18_feature_reason($me, 'remote');
    if (!$safe && $r !== '') throw new G18Error(g18_reason_text($r));
    $who = g18r_app_who($me);
    if (!$who) throw new G18Error('Kein Nexus-Konto mit VRChat verbunden.');
    try {
        if ($do === 'stop') return nxp_toy_send($who, (string)($in['target'] ?? ''), 'stop', []);
        if ($do === 'create') return nxp_link_create($who, $in);
        if (!in_array($do, ['accept', 'pause', 'resume', 'end'], true)) throw new G18Error('Unbekannte Aktion.');
        $res = nxp_link_do($who, (string)($in['id'] ?? ''), $do);
        return $r !== '' ? ['msg' => (string)($res['msg'] ?? '')] : $res;
    } catch (NcError $e) { throw new G18Error($e->getMessage()); }
}

// ---------------------------------------------------------------- Ghost18 E6: Empfang in VRC Nexus (Nexus-Konto-Token der App)
// Die App ist reiner EMPFÄNGER derselben Browser-Freigaben (Repo vrc_nexus: backend/g18remote.js prüft jede Signatur selbst; Live-Dienst
// Verbindungsart „toyapp“). Sie bekommt dieselbe Kennung wie der Browser des Kontos – beide führen aus; Stopp/Schließen gilt für beide.

const G18R_APP_RATE = 30;   // Prüfungen je Minute und App-Gerät (Live-Dienst prüft alle 30 s je Verbindung neu)

/**
 * Zweiter Faktor des Kontos für den App-Empfang (Besitzerin 2026-12-19, Regel 2026-12-18 „GhostVPN-Gerät ersetzt 2FA“): das Webseiten-Konto hat
 * 2FA eingerichtet (TOTP oder Passkey/Sicherheitsschlüssel, user_has_2fa) ODER besitzt ein eigenes, aktives, nicht entzogenes GhostVPN-Gerät.
 * Die App hat keine Sitzung der Webseite – deshalb die Prüfung auf Kontoebene (nicht dr_2fa_reason/vpn_own_peer, die an DIESE Anfrage bzw.
 * Anmeldung gebunden sind und VPN-Nutzerinnen hier aussperren würden). 2FA entfernt oder Gerät entzogen → nächste Prüfung des Live-Dienstes
 * (alle 30 s) bzw. nächste Listen-Abfrage lehnt ab. GhostVPN abgebaut („ghostnode vpn remove“), Entzugsliste nicht lesbar, Fehler → nein.
 */
function g18r_app_second_factor(array $u): bool {
    try {
        if (empty($u['id']) || (isset($u['active']) && !(int)$u['active'])) return false;
        if (!function_exists('user_has_2fa')) require_once dirname(__DIR__) . '/core/webauthn.php';
        if (user_has_2fa($u)) return true;
        require_once __DIR__ . '/ghostvpn.php';
        $s = vpn_state();
        if (!$s || empty($s['installed']) || vpn_revoked() === null) return false;   // doppelt zu vpn_peers_of (dort seit E6 ebenfalls fail closed)
        return vpn_peers_of((int)$u['id']) !== [];
    } catch (Throwable $e) {
        error_log('ghost18 remote: Zweiter-Faktor-Prüfung der App fehlgeschlagen – ' . $e->getMessage());
        return false;
    }
}

/**
 * Webseiten-Konto eines App-Geräts, wenn Empfang gerade erlaubt ist – sonst 0. Bedingungen: Gerät über GhostID verbunden und die VRChat-ID
 * hängt genau an diesem Konto (nx_device_site_uid), Nexus-Konto nicht gesperrt und NSFW erlaubt (Verified 18+, Schalter an, nicht privat,
 * kein Not-Aus), volles Konto-Tor + Einwilligung „Fernsteuerung“ (g18r_account_reason) und zweiter Faktor des Kontos (2FA eingerichtet oder
 * eigenes GhostVPN-Gerät, g18r_app_second_factor). Fehler → 0 (fail closed).
 */
function g18r_app_uid(array $acc): int {
    try {
        $vid = strtolower((string)($acc['vrc_id'] ?? ''));
        $a = nx_account($vid);
        if (!$a || !empty($a['banned']) || !nx_nsfw_allowed($a)) return 0;
        $uid = nx_device_site_uid($acc);
        if ($uid <= 0 || g18_own_vid($uid) !== $vid) return 0;
        if (g18r_account_reason($uid) !== '') return 0;
        $u = user_load($uid);
        return ($u && g18r_app_second_factor($u)) ? $uid : 0;
    } catch (Throwable $e) {
        error_log('ghost18 remote: App-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 0;
    }
}

/**
 * Prüfweg des Live-Dienstes für den App-Empfang (g18live.php, kind „app“): Nexus-Konto-Token → [HTTP-Code, Antwort].
 * Antwort nur {box, recv} – nie Ziele (die App sendet nicht), keine Namen; Ablehnung 403 ohne Grund. Token wird nie protokolliert.
 */
function g18r_app_token_who(string $token): array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return [401, ['error' => 'Anmeldung ungültig.']];
    if (nw_rate_over('g18a|' . substr(hash('sha256', $token), 0, 24), G18R_APP_RATE)) return [429, ['error' => 'Zu viele Anfragen.']];
    try { $acc = nx_auth($token); }
    catch (NxLinkError $e) { return [503, ['error' => 'Gerade nicht prüfbar.']]; }
    catch (NxError $e) { return [401, ['error' => 'Anmeldung ungültig.']]; }
    catch (Throwable $e) { error_log('ghost18 remote: App-Anmeldung – ' . $e->getMessage()); return [500, ['error' => 'Serverfehler.']]; }
    $uid = g18r_app_uid($acc);
    if ($uid <= 0) return [403, ['error' => 'Kein Zugang.']];
    return [200, ['box' => g18r_box($uid), 'recv' => true]];
}

/**
 * Eigene eingehende Freigaben für die App (nexusacct.php?a=g18_remote) – dieselbe Liste wie g18r_state()['mine'], nur die Felder, die die App
 * braucht, plus eigene Fern-Höchststärke. Kein Zugang → G18Error (die App leert dann ihre Liste).
 */
function g18r_app_incoming(array $acc): array {
    $uid = g18r_app_uid($acc);
    if ($uid <= 0) throw new G18Error('Fernsteuerung ist für dieses Konto gerade nicht freigegeben.');
    $keep = array_flip(['id', 'status', 'ready', 'pub', 'cap', 'expires', 'from', 'name']);
    return ['mine' => array_map(fn(array $g) => array_intersect_key($g, $keep), g18r_lists($uid)[0]), 'rmax' => g18r_cfg($uid)['rmax']];
}

// ---------------------------------------------------------------- HTML (nur nach bestandenem Tor)

/** Seite Fernsteuerung (Einwilligung vorhanden) – Listen füllt der Browser (g18-remote.js) aus g18api.php act=r_state */
function g18r_section_html(array $st, array $me, bool $panic): string {
    $uid = (int)$me['id']; $cfg = g18t_cfg($uid); $rc = g18r_cfg($uid); $cons = g18t_consents($uid);
    $h = g18t_bar_html('remote', $cfg, $st, true, $panic);
    $h .= '<section class="panel sz-xl g18-hero" aria-labelledby="g18rh"><h2 id="g18rh"><span aria-hidden="true">' . gn_ui('welt') . '</span> Fernsteuerung</h2>'
        . '<div class="g18-intro">' . g18_text_html('remote_hint', $st) . '</div>'
        . (!$cons['toys'] ? '<p class="g18-small">Für echte Geräte zusätzlich die Einwilligung <a href="g18.php?s=toys">Spielzeug</a> geben – der Test-Modus geht ohne.</p>' : '')
        . '</section>';
    $bases = ''; foreach (G18R_BASIS as $k => $v) $bases .= '<option value="' . e($k) . '">' . e($v) . '</option>';
    // Empfangen
    $h .= '<section class="panel sz-m" aria-labelledby="g18rr"><h3 id="g18rr">📥 <span>Empfangen</span></h3><p class="g18-small">' . g18_text_html('remote_recv_hint', $st) . '</p>'
        . '<div class="g18-row"><button type="button" class="btn btn-gold" data-g18r="recv" aria-pressed="false">Fernsteuerung empfangen</button>'
        . '<button type="button" class="btn btn-sm g18r-red" data-g18r="red">' . gn_ui('stopp') . ' Rot (Safeword)</button></div>'
        . '<p class="g18-chip" data-g18r="recvstate" role="status" aria-live="polite">Empfang aus</p>'
        . '<p class="g18-small" data-g18r="apphint">Empfang läuft auch in der App, wenn sie verbunden ist – beide führen aus.</p>'
        . '<form class="g18-form" data-g18r="rmaxform"><div class="g18-row"><label>Fern-Höchststärke (%) <input type="number" name="rmax" min="0" max="100" step="5" value="' . (int)$rc['rmax'] . '" required></label>'
        . '<button type="submit" class="btn btn-sm">Speichern</button></div><p class="g18-small">Gilt für alle, die dich steuern – nie über der Grenze der Zentrale (' . (int)$cfg['max'] . ' %).</p></form></section>';
    // Freigaben (wer darf mich steuern)
    $h .= '<section class="panel sz-m" aria-labelledby="g18rg"><h3 id="g18rg">🔑 <span>Wer darf mich steuern</span></h3><p class="g18-small">' . g18_text_html('remote_grant_hint', $st) . '</p>'
        . '<form class="g18-form" data-g18r="grantform"><label>Person (GhostID gn_… oder VRChat-ID usr_…) <input type="text" name="partner" maxlength="80" required autocomplete="off" spellcheck="false" data-no-i18n></label>'
        . '<div class="g18-row"><label>Grund <select name="basis">' . $bases . '</select></label>'
        . '<label>Obergrenze (%) <input type="number" name="cap" min="1" max="100" step="5" value="30" required></label>'
        . '<label>Dauer <select name="minutes"><option value="30">30 Minuten</option><option value="60" selected>1 Stunde</option><option value="240">4 Stunden</option><option value="1440">1 Tag</option><option value="10080">7 Tage</option><option value="0">bis zum Widerruf</option></select></label></div>'
        . '<label class="g18-check"><input type="checkbox" name="trust_ok" value="1"> <span>Die Person steht auf meiner Vertrauensliste und darf steuern</span></label>'
        . '<p class="g18-small" data-g18r="trustpick"></p>'
        . '<p class="g18-row"><button type="submit" class="btn btn-sm">Freigeben</button></p></form>'
        . '<ul class="g18-list" data-g18r="mine"><li class="g18-small">Lädt …</li></ul></section>';
    // Ich steuere
    $h .= '<section class="panel sz-xl" aria-labelledby="g18rc"><h3 id="g18rc">🎮 <span>Ich steuere</span></h3><p class="g18-small">' . g18_text_html('remote_ctl_hint', $st) . '</p>'
        . '<div class="g18r-ctl" data-g18r="ctl"><p class="g18-small">Lädt …</p></div></section>';
    // App-Weg
    $h .= '<section class="panel sz-xl" aria-labelledby="g18ra"><h3 id="g18ra">📱 <span>Partner-Links der App</span></h3><p class="g18-small">' . g18_text_html('remote_app_hint', $st) . '</p>'
        . '<div data-g18r="app"><p class="g18-small">Lädt …</p></div></section>';
    if (g18_consent_has($uid, 'vertrauen')) $h .= g18v_card_html('trust', $st);   // Vertrauensliste („darf steuern“) für Vorschläge – nur im Browser entschlüsselt
    $h .= '<div hidden id="g18Remote" data-box="' . e(g18r_box($uid)) . '" data-rmax="' . (int)$rc['rmax'] . '" data-live="' . e(g18r_live_url()) . '" data-panic="' . ($panic ? '1' : '0') . '"></div>';
    $h .= '<div hidden id="g18Toys" data-s="remote" data-host="' . e($cfg['host']) . '" data-port="' . (int)$cfg['port'] . '" data-max="' . (int)$cfg['max'] . '"'
        . ' data-auto="' . ($cfg['auto'] ? '1' : '0') . '" data-panic="' . ($panic ? '1' : '0') . '" data-every="' . G18T_BEAT_MS . '"'
        . ' data-consent="' . e((string)json_encode($cons)) . '"></div>';
    $h .= '<section class="panel sz-xl" aria-label="Einwilligung"><form method="post" action="g18.php" class="g18-form g18-row"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="remote">'
        . '<button type="submit" class="btn btn-sm">Einwilligung widerrufen</button><span class="g18-small">Widerrufen beendet alle Freigaben (beide Richtungen).</span></form></section>';
    return $h;
}
