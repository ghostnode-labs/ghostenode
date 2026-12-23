<?php
/**
 * Nexus-Konto & Altersfreigabe („Verified 18+“) – zentrales Konto der VRC-Nexus-App auf GhostNode.
 *
 *  - Konto = VRChat-User-ID. Verknüpfen (Besitzerin 2026-12-11) NUR über die GhostID: die App meldet sich mit GhostID an
 *    (OAuth, eingebaute App „GhostNode Apps“, Token gno_…) und ruft act=link_gn auf. Die VRChat-ID nimmt die Webseite ausschließlich
 *    aus dem VRChat-Konto, das dieser Benutzer auf der Webseite verbunden hat („mit VRChat anmelden“ = Nachweis, dass es seins ist,
 *    vrc_account()); die mitgeschickte ID dient nur zum Abgleich. Eine GhostID je VRChat-Konto (vrc_save_account()).
 *    Der frühere Nachweis per Code in der VRChat-Bio (link_start/link_finish, a=code/a=verify) ist abgeschaltet (410) – die Tabelle
 *    nexus_codes bleibt als Altbestand stehen. Der Weg ohne Nachweis (a=register) bleibt aus.
 *    Kein Passwort; je Gerät ein Konto-Token (nur als SHA-256 gespeichert, widerrufbar). Schon ausgegebene Geräte-Tokens bleiben gültig.
 *  - Altersfreigabe (9.4, Entscheidung der Besitzerin): NUR auf dem eigenen Webseiten-Profil (me.php#age, „18+ über VRChat
 *    bestätigen“). Die Webseite fragt das verbundene VRChat-Konto selbst ab und übernimmt nur VRChats eigene Altersverifizierung
 *    (ageVerificationStatus „18+“ bzw. ageVerified). Gültig NX_AGE_DAYS Tage (Einstellung „nexus_age_days“, Standard 90),
 *    danach neu bestätigen. Admins können entziehen, aber nicht vergeben. Die App meldet kein Alter mehr (a=age wird ignoriert).
 *    Ausnahme (Besitzerin, 2026-12-05; RootAdmins seit 2026-12-19): nur die Besitzerin (auth_account()) und RootAdmins in eigener 2FA-Sitzung
 *    (mit eigenem Verified 18+, nie für sich selbst; nie andere Admins, nie Admin-App/Bot/API) dürfen
 *    „Verified 18+“ manuell vergeben (age_src = 'manual') – in der Zentrale mit 2FA-Anmeldung, Nachweis-Notiz „Wie geprüft?“
 *    (10–300 Zeichen, nie Ausweisbilder), Haken „nachweislich volljährig“, 1–NX_MANUAL_MAX_DAYS Tage; sind Freigabe-Geräte auf dem
 *    Server eingetragen, zusätzlich mit Geräte-Freigabe (inc/modules/freigabe.php, Auftrag „age_grant“). Panik gilt auch hier, alles
 *    wird protokolliert; NSFW schaltet die Person selbst ein. Bestätigt sie später über VRChat, ersetzt „web“ die manuelle Freigabe.
 *    Grund (Besitzerin 2026-12-05): Vertrauen und persönliche Kenntnis – z. B. Freunde, deren Alter man sicher kennt –
 *    und als Rückfall, wenn die automatische VRChat-Prüfung einmal nicht funktioniert.
 *    Die Verantwortung für die Altersprüfung trägt die Besitzerin persönlich.
 *  - NSFW ist standardmäßig aus und nur mit gültiger Freigabe einschaltbar. NXK1 schaltet NSFW NICHT frei
 *    (NXK1 bleibt für Supporter, Moderatoren und Admin).
 * Tabellen im Modul „vrchat“ (Migrationen 10 und 22 in inc/modules/vrchat.php).
 */
require_once __DIR__ . '/vrchat.php';
require_once __DIR__ . '/nexuswarn.php';

const NX_MANUAL_MAX_DAYS = 183;      // Besitzerin 2026-12-05: höchstens 90 Tage; 2026-12-19: ein halbes Jahr (183 Tage) – bestehende Freigaben behalten ihr Ablaufdatum
const NX_AGE_DAYS = 90;              // 9.4: Standard-Gültigkeit der 18+-Bestätigung (Einstellung „nexus_age_days“, 7–365)
const NX_RECHECK_MIN = 60;           // 18+-Bestätigung auf dem Profil höchstens 1×/Minute
const NX_CONTACT_TTL = 30 * 86400;   // peer-Abfrage: Bezug zwischen zwei Konten gilt 30 Tage

class NxError extends RuntimeException {}
/** Fehler beim Verbinden über GhostNode: eigener HTTP-Status + Zusatzfelder für die App (z. B. gn_login, need_vrc, url) */
class NxLinkError extends NxError {
    public int $status; public array $extra;
    public function __construct(string $m, int $status = 400, array $extra = []) { parent::__construct($m); $this->status = $status; $this->extra = $extra; }
}

function nx_db(): PDO { return db_get('vrchat'); }
function nx_now(): int { return time(); }
function nx_uid_ok(string $id): bool { return (bool)preg_match(NW_UID, $id); }
/**
 * GhostID-Community-Identität (Besitzerin 2026-12-18: „GhostID = Nexus-Konto“, docs/ghostid-zugang.md): Konten OHNE VRChat bekommen in
 * GhostCommunity die feste Kennung „gn_<Konto-Nummer>“ im selben Schlüsselfeld (vrc_id). Kann nie mit einer VRChat-ID kollidieren
 * (NW_UID: usr_<UUID> oder 10 Zeichen [0-9a-z] ohne Unterstrich). nx_uid_ok() bleibt streng – 18+, Altersfreigabe, Verknüpfen, Chat,
 * Spielzeug & Co. nehmen weiter NUR echte VRChat-IDs. nx_cid_ok() gilt ausschließlich an SFW-Community-Stellen (Profil, Folgen,
 * Blockieren, Clubs, Moderation).
 */
const NX_GN_RX = '/^gn_[1-9][0-9]{0,9}$/';
function nx_gn_ok(string $id): bool { return (bool)preg_match(NX_GN_RX, $id); }
function nx_cid_ok(string $id): bool { return nx_uid_ok($id) || nx_gn_ok($id); }

/**
 * Öffentliche GhostID-Kennung (Besitzerin 2026-12-19): „gn_“ + 12 Zeichen Base32 (a–z, 2–7) aus random_bytes statt der fortlaufenden Konto-Nummer –
 * andere sehen damit weder Kontoalter noch -anzahl und können Kennungen nicht durchprobieren. Tabelle gid_public (Migration 21, lazy je Konto erzeugt).
 * Gespeicherte Daten bleiben unter gn_<Konto-Nummer>; nur Ausgabe an andere zeigt die öffentliche Kennung, Eingabe nimmt beide Formen (nx_cid_norm).
 * 12 Zeichen kollidieren nie mit der alten Form (höchstens 10 Ziffern) und nie mit VRChat-IDs.
 */
const NX_GN_PUB_RX = '/^gn_[a-z2-7]{12}$/';
function gid_pub_ok(string $id): bool { return (bool)preg_match(NX_GN_PUB_RX, $id); }
function gid_pub_new(): string {
    $a = 'abcdefghijklmnopqrstuvwxyz234567'; $b = random_bytes(12); $s = '';
    for ($i = 0; $i < 12; $i++) $s .= $a[ord($b[$i]) & 31];
    return 'gn_' . $s;
}
/** Öffentliche Kennung eines Kontos (wird beim ersten Bedarf angelegt; '' bei unbekanntem Konto/Fehler). Merkt sich Ergebnisse je Anfrage
 *  ($GLOBALS['__gid_pub'], gid_forget_user leert den Eintrag) – lange Listen kosten so je Konto nur eine Abfrage. */
function gid_pub_of(int $uid): string {
    if ($uid <= 0) return '';
    $c = &$GLOBALS['__gid_pub'];
    if (!is_array($c)) $c = [];
    if (isset($c[$uid])) return $c[$uid];
    try {
        $db = site_db();
        $get = function () use ($db, $uid): string { $st = $db->prepare('SELECT pub FROM gid_public WHERE user_id = ?'); $st->execute([$uid]); $v = (string)$st->fetchColumn(); $st->closeCursor(); return $v; };
        if (($v = $get()) !== '') return $c[$uid] = $v;
        $st = $db->prepare('SELECT 1 FROM users WHERE id = ?'); $st->execute([$uid]); $ex = (bool)$st->fetchColumn(); $st->closeCursor();
        if (!$ex) return '';
        for ($i = 0; $i < 8; $i++) {
            try { $db->prepare('INSERT INTO gid_public (user_id, pub, created) VALUES (?, ?, ?)')->execute([$uid, gid_pub_new(), time()]); }
            catch (Throwable $e) { /* Kollision der Kennung oder paralleler Lauf: neu lesen/neu würfeln */ }
            if (($v = $get()) !== '') return $c[$uid] = $v;
        }
    } catch (Throwable $e) { error_log('gid_pub_of: ' . $e->getMessage()); }
    return '';
}
/** Konto-Nummer zur öffentlichen Kennung (0 = unbekannt) */
function gid_uid_of_pub(string $pub): int {
    $pub = strtolower(trim($pub));
    if (!gid_pub_ok($pub)) return 0;
    try { $st = site_db()->prepare('SELECT user_id FROM gid_public WHERE pub = ?'); $st->execute([$pub]); $u = (int)$st->fetchColumn(); $st->closeCursor(); return $u; }
    catch (Throwable $e) { return 0; }
}
/** EINGABE: öffentliche Kennung → intern gn_<Konto-Nummer>; alles andere (alt gn_<zahl>, VRChat-ID) nur klein geschrieben unverändert */
function nx_cid_norm(string $id): string {
    $id = strtolower(trim($id));
    if (gid_pub_ok($id)) { $u = gid_uid_of_pub($id); if ($u > 0) return 'gn_' . $u; }
    return $id;
}
/** Platzhalter für gn_<Nummer> ohne (noch vorhandenes) Konto: die Nummer geht nie nach außen; passt weder auf NX_GN_RX noch auf NX_GN_PUB_RX */
const NX_GN_GONE = 'gn_geloescht';
/** AUSGABE an andere: gn_<Konto-Nummer> → öffentliche Kennung; gelöschtes/unbekanntes Konto → NX_GN_GONE. VRChat-IDs und alles andere unverändert. */
function nx_cid_out(string $id): string {
    $id = strtolower($id);
    if (nx_gn_ok($id)) { $p = gid_pub_of((int)substr($id, 3)); return $p !== '' ? $p : NX_GN_GONE; }
    return $id;
}
/** Freitext (Protokoll-Details, Notizen): jede gn_<Konto-Nummer> darin → öffentliche Kennung (für Moderations-/Audit-Ansichten von Nicht-Admins) */
function nx_text_out(string $s): string {
    if (stripos($s, 'gn_') === false) return $s;
    return (string)preg_replace_callback('/\bgn_[1-9][0-9]{0,9}\b/i', fn($m) => nx_cid_out($m[0]), $s);
}

/** Felder in API-Antworten, die eine Kennung tragen (Konto-Kennung gn_<Nummer> wird hier zur öffentlichen Kennung). Nur Felder, die der Server
 *  selbst mit Kennungen füllt – nie Freitext (text, name, note, …), sonst ließe sich über einen Text „gn_5“ die Kennung von Konto 5 erfragen. */
const NX_OUT_KEYS = ['vrc_id' => 1, 'id' => 1, 'uid' => 1, 'author' => 1, 'owner' => 1, 'by' => 1, 'by_id' => 1, 'actor' => 1, 'target' => 1, 'with' => 1, 'me' => 1,
    'created_by' => 1, 'assignee' => 1, 'resolver' => 1, 'reporter' => 1, 'blocked' => 1, 'from' => 1, 'to' => 1, 'who' => 1, 'user' => 1,
    'done_by' => 1, 'set_by' => 1, 'opened_by' => 1, 'a_id' => 1, 'b_id' => 1];
/** AUSGABE zentral: gn_<Konto-Nummer> in Kennungs-Feldern einer API-Antwort (Web/GhostCommunity/App) → öffentliche Kennung; Texte/Namen bleiben unberührt.
 *  Listen erben den Feldnamen (['ids' => …] nicht, ['vrc_id' => [..]] schon); Tiefe begrenzt (Antworten sind flach, Schutz vor Endlos-Rekursion). */
function nx_out_public($v, string $key = '', int $depth = 0) {
    if (is_array($v)) {
        if ($depth > 32) return $v;
        $o = [];
        foreach ($v as $k => $x) $o[$k] = nx_out_public($x, is_string($k) ? $k : $key, $depth + 1);
        return $o;
    }
    if (is_string($v) && $key !== '' && isset(NX_OUT_KEYS[$key]) && nx_gn_ok(strtolower($v))) return nx_cid_out($v);
    return $v;
}

// ---------- Dienst-Konto (VRChat-Konto eines Dashboard-Benutzers) ----------
function nx_service_uid(): int { return (int)setting('nexus_service_uid', '0'); }
function nx_service(): array {
    $uid = nx_service_uid();
    $acc = $uid ? vrc_account($uid) : null;
    if (!$acc || !$acc['cookie_jar']) {
        // ohne Auswahl: erstes verbundenes VRChat-Konto eines Administrators (Systemrolle), sonst irgendeines
        $ids = [];
        try { $ids = site_db()->query('SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id ORDER BY r.is_system DESC, u.id')->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { $ids = []; }
        $ids = array_values(array_unique(array_merge($ids, site_db()->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
            vrc_db()->query('SELECT user_id FROM accounts ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN))));
        foreach ($ids as $id) { $x = vrc_account((int)$id); if ($x && $x['cookie_jar']) { $acc = $x; break; } }
    }
    if (!$acc || !$acc['cookie_jar']) throw new NxError('Die Webseite hat noch kein VRChat-Konto für die 18+-Prüfung – im Dashboard unter VRC Nexus ein VRChat-Konto verbinden.');
    return $acc;
}
/** Test-Haken (nur Tests, nie auf dem Server gesetzt): $GLOBALS['__nx_vrc_mock'] = fn(string $who, string $path): array */
function nx_vrc_mock(string $who, string $path): ?array {
    $m = $GLOBALS['__nx_vrc_mock'] ?? null;
    return is_callable($m) ? (array)$m($who, $path) : null;
}
/** VRChat-Profil über das Dienst-Konto (nur die nötigen Felder) */
function nx_vrc_user(string $vrc_id): array {
    $u = nx_vrc_mock('service', '/users/' . $vrc_id);
    if ($u === null) {
        $acc = nx_service();
        try { $u = vrc_call($acc, 'GET', '/users/' . rawurlencode($vrc_id)); }
        catch (VrcAuthError $e) { throw new NxError('Die VRChat-Sitzung des Dienst-Kontos ist abgelaufen – bitte im Dashboard neu verbinden.'); }
        catch (Throwable $e) { throw new NxError('VRChat-Profil nicht abrufbar: ' . $e->getMessage()); }
    }
    if (is_array($u['badges'] ?? null) && !empty($u['id'])) { try { require_once __DIR__ . '/marktverkauf.php'; msl_record_for_vrc((string)$u['id'], $u); } catch (Throwable $e) { /* optional */ } }   // Verkaufsrecht: dasselbe Profil, kein neuer Aufruf
    return ['id' => (string)($u['id'] ?? ''), 'name' => (string)($u['displayName'] ?? ''), 'bio' => (string)($u['bio'] ?? ''),
            'status' => (string)($u['statusDescription'] ?? ''),
            'age' => (string)($u['ageVerificationStatus'] ?? ''), 'age_verified' => ($u['ageVerified'] ?? false) === true];
}

// ---------- Konten ----------
function nx_account(string $vrc_id): ?array {
    $st = nx_db()->prepare('SELECT * FROM nexus_accounts WHERE vrc_id = ?');
    $st->execute([$vrc_id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Konto anlegen, falls es noch keins gibt (nur nach einem Nachweis aufrufen) */
function nx_account_ensure(string $vrc_id, string $name, string $how): array {
    if (!nx_account($vrc_id)) {
        nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, \'\', 0, 0, 0, 0)')
            ->execute([$vrc_id, mb_substr(trim($name), 0, 60), nx_now(), nx_now()]);
        nw_log($vrc_id, 'Nexus-Konto angelegt', $vrc_id, $how);
    } elseif (trim($name) !== '') nx_db()->prepare('UPDATE nexus_accounts SET display_name = ? WHERE vrc_id = ?')->execute([mb_substr(trim($name), 0, 60), $vrc_id]);
    return nx_account($vrc_id);
}
/** neues Geräte-Token für ein (nachgewiesenes) Konto */
function nx_device_token(string $vrc_id, string $device, int $gn_uid = 0): string {
    $token = bin2hex(random_bytes(32));
    nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $vrc_id, mb_substr(trim($device) ?: 'Gerät', 0, 60), nx_now(), nx_now(), max(0, $gn_uid)]);
    return $token;
}
/**
 * Besitzerin 2026-12-11: „Mit GhostID verbinden“ – der EINZIGE Weg zu einem Geräte-Token.
 * $key = [Schlüssel-Zeile, Benutzer] aus wa_auth() (inc/modules/webapi.php – gleiche Prüfung wie die Web-API: Token bekannt, Konto aktiv).
 * Zusätzlich: nur ein gno_-Token der eingebauten App „GhostNode Apps“ (VRC Nexus) mit Recht „read“ – keine eigenen API-Schlüssel,
 * keine fremden OAuth-Apps. Die VRChat-ID kommt NUR aus vrc_account(<Benutzer des Tokens>); $vrc_id der App dient nur zum Abgleich.
 * Vergibt NIE 18+ (nx_account_ensure legt Konten ohne Freigabe an; eine bestehende Freigabe bleibt, wie sie ist).
 */
function nx_link_gn(?array $key, string $vrc_id, string $device = ''): array {
    if (!$key) throw new NxLinkError('Bitte in VRC Nexus mit deiner GhostID anmelden.', 401, ['gn_login' => true]);
    [$k, $user] = $key;
    if (!nx_gn_app_key($k)) throw new NxLinkError('Das Nexus-Konto verbindest du nur über die VRC-Nexus-App mit deiner GhostID-Anmeldung – nicht mit einem eigenen API-Schlüssel oder einer fremden App.', 403, ['gn_login' => true]);
    if (!in_array('read', (array)$k['scopes'], true)) throw new NxLinkError('Der GhostID-Anmeldung fehlt das Recht „Lesen“ – bitte in der App neu bei GhostNode anmelden.', 403, ['gn_login' => true]);
    $uid = (int)$user['id'];
    if (nw_rate_over('lg|' . $uid, 6)) throw new NxLinkError('Zu viele Versuche für dieses Konto – kurz warten.', 429);
    $acc = vrc_account($uid);
    $vid = strtolower(trim((string)($acc['vrc_id'] ?? '')));
    if (!$acc || !nx_uid_ok($vid))
        throw new NxLinkError('Verbinde zuerst auf der Webseite dein VRChat-Konto (Dashboard → VRC Nexus → mit VRChat anmelden) und klicke danach noch einmal „Mit GhostID verbinden“.', 409, ['need_vrc' => true, 'url' => 'nexus.php']);
    $given = strtolower(trim($vrc_id));
    $name = trim((string)($acc['display_name'] ?? ''));
    if (!nx_uid_ok($given) || !hash_equals($vid, $given))
        throw new NxLinkError('Die App ist mit dem VRChat-Konto ' . (nx_uid_ok($given) ? $given : '(unbekannt)') . ' angemeldet, deine GhostID „' . (string)($user['username'] ?? '') . '“ ist aber mit '
            . ($name !== '' ? '„' . $name . '“ (' . $vid . ')' : $vid) . ' verbunden. Melde dich in der App mit diesem VRChat-Konto an oder verbinde auf der Webseite das richtige (Dashboard → VRC Nexus).', 409, ['mismatch' => true, 'url' => 'nexus.php']);
    if (count(vrc_users_for($vid)) > 1)   // Altbestand: dieselbe VRChat-ID an mehreren GhostIDs → nicht raten, Team löst es
        throw new NxLinkError('Dieses VRChat-Konto ist auf der Webseite mit mehreren GhostIDs verbunden. Pro VRChat-Konto ist nur eines erlaubt – trenne die Verbindung bei den anderen Konten (Dashboard → VRC Nexus) oder wende dich an das Team.', 409, ['ambiguous' => true]);
    $prev = nx_account($vid);
    if ($prev && !empty($prev['banned'])) throw new NxLinkError('Dieses Konto ist gesperrt.', 403);
    // Review 2026-12-18: Nexus-Sperre an einer anderen Kennung derselben Person (gn_<Konto>, früher verbundene VRChat-ID) – fail closed
    require_once __DIR__ . '/nexuscomm.php';
    try { $pb = nc_person_banned($vid); } catch (Throwable $e) { throw new NxLinkError('Sperren lassen sich gerade nicht prüfen – bitte später erneut versuchen.', 503); }
    if ($pb) throw new NxLinkError('Dieses Konto ist gesperrt.', 403);
    nx_gn_live_check($uid, $acc, $vid);   // die gespeicherte Verbindung allein ist kein dauerhafter Nachweis
    $a = nx_account_ensure($vid, $name, 'GhostID #' . $uid);
    if (!empty($a['banned'])) throw new NxLinkError('Dieses Konto ist gesperrt.', 403);
    $dev = mb_substr(trim($device), 0, 60);
    gid_merge_soft($uid, $vid);   // GhostCommunity: Daten eines bisherigen GhostID-Kontos (gn_<uid>) auf dieses Nexus-Konto übertragen
    if (!empty(nx_account($vid)['banned'])) throw new NxLinkError('Dieses Konto ist gesperrt.', 403);   // Sperre des gn_-Kontos gilt nach dem Zusammenführen mit
    nw_log($vid, 'Gerät verknüpft (GhostID)', $vid, $dev);
    audit('Nexus: Gerät verbunden (GhostNode)', $vid . ($dev !== '' ? ' · ' . $dev : ''), 'info', $user);
    return ['token' => nx_device_token($vid, $device, $uid), 'account' => nx_public(nx_account($vid))];
}
/**
 * Prüfung M1: die VRChat-Sitzung, die der Benutzer auf der Webseite verbunden hat, muss JETZT noch gültig sein und zu $vid gehören
 * (GET /auth/user mit seiner eigenen Sitzung; Test-Haken wie in nx_web_verify18). Abgelaufen/andere ID → 409 need_vrc, Netzfehler → 503.
 */
function nx_gn_live_check(int $uid, array $acc, string $vid): array {
    $relogin = 'Deine VRChat-Verbindung auf der Webseite ist nicht mehr gültig. Melde dich auf der Webseite neu mit VRChat an (Dashboard → VRC Nexus → mit VRChat anmelden) und klicke danach noch einmal „Mit GhostID verbinden“.';
    if (empty($acc['cookie_jar'])) throw new NxLinkError($relogin, 409, ['need_vrc' => true, 'url' => 'nexus.php']);
    try {
        $me = nx_vrc_mock('self:' . $uid, '/auth/user');
        if ($me === null) {
            $me = (array)vrc_call($acc, 'GET', '/auth/user');
        }
    } catch (VrcAuthError $e) {
        throw new NxLinkError($relogin, 409, ['need_vrc' => true, 'url' => 'nexus.php']);
    } catch (Throwable $e) {
        error_log('nexusacct link_gn: VRChat nicht erreichbar: ' . $e->getMessage());
        throw new NxLinkError('VRChat ist gerade nicht erreichbar – bitte gleich noch einmal versuchen.', 503);
    }
    if (empty($me['id']) && empty($me['requiresTwoFactorAuth'])) throw new NxLinkError('VRChat ist gerade nicht erreichbar – bitte gleich noch einmal versuchen.', 503);
    if (strtolower((string)($me['id'] ?? '')) !== $vid) throw new NxLinkError($relogin, 409, ['need_vrc' => true, 'url' => 'nexus.php']);
    return $me;
}
/**
 * Über GhostNode verbundenes Gerät (gn_uid > 0) noch gültig? Die GhostID muss aktiv sein und weiterhin mit dieser VRChat-ID
 * verbunden bzw. die ID an keinem anderen Konto hängen (Absicherung zusätzlich zum Widerruf an den Stellen Trennen/Sperren/Lösen/Löschen). Alte Geräte (gn_uid = 0) immer gültig.
 */
function nx_gn_device_ok(int $gn_uid, string $vid): bool {
    if ($gn_uid <= 0) return true;
    $u = site_db()->prepare('SELECT active FROM users WHERE id = ?'); $u->execute([$gn_uid]);
    $active = $u->fetchColumn(); $u->closeCursor();
    if ($active === false || !(int)$active) return false;
    // Nur ein ANDERES Konto an dieser VRChat-ID entzieht das Gerät – eine bloß abgelaufene VRChat-Sitzung der Webseite meldet die App nicht ab
    // (die Cookies sind weg, die Zuordnung bleibt; nur bei einer ID an mehreren GhostIDs fällt die Zeile weg); bewusstes Trennen/Lösen/Wechseln widerruft ohnehin über vrc_nexus_revoke_gn (Nachprüfung, mittel).
    $users = vrc_users_for($vid);
    return !$users || in_array($gn_uid, $users, true);
}
/** Ist dieser API-Schlüssel ein gno_-Token der eingebauten App „GhostNode Apps“? (wie vo_key_is_app in inc/modules/voice.php) */
function nx_gn_app_key(array $k): bool {
    if (strpos((string)($k['prefix'] ?? ''), 'gno_') !== 0) return false;
    require_once __DIR__ . '/oauth.php';
    oa_schema();
    $st = site_db()->prepare('SELECT COUNT(*) FROM oauth_grants g JOIN oauth_apps a ON a.id = g.app_id WHERE g.key_id = ? AND a.client_id = ?');
    $st->execute([(int)$k['id'], OA_APPS_CLIENT]);
    return (int)$st->fetchColumn() > 0;
}
/** Besitzerin 2026-12-11: die Bio-Prüfung ist ganz raus – alte Wege (link_start, link_finish, a=code, a=verify) bekommen 410 mit diesem Hinweis */
const NX_BIO_GONE = 'Die Prüfung über einen Code in der VRChat-Bio gibt es nicht mehr. Bitte VRC Nexus aktualisieren und das Nexus-Konto mit „Mit GhostID verbinden“ verbinden (deine GhostID muss mit deinem VRChat-Konto verbunden sein: Dashboard → VRC Nexus → mit VRChat anmelden).';
/** 9.4: Verbinden ohne Nachweis gibt es nicht mehr (alte App-Versionen bekommen diesen Hinweis) */
const NX_REGISTER_GONE = 'Diese App-Version verbindet das Nexus-Konto noch ohne Nachweis – das geht aus Sicherheitsgründen nicht mehr. Bitte VRC Nexus aktualisieren und das Konto mit „Mit GhostID verbinden“ neu verbinden.';
function nx_register(string $vrc_id, string $name, string $device): array { throw new NxError(NX_REGISTER_GONE); }
/**
 * GhostCommunity (docs/ghostid-zugang.md): gibt es zu dieser GhostID noch ein eigenes Community-Konto „gn_<uid>“, werden dessen Daten
 * auf die nachgewiesene VRChat-ID übertragen (inc/modules/ghostid.php, gid_merge). Ein Fehler hält das Verknüpfen nie auf – die Daten
 * bleiben dann unter gn_<uid> und werden beim nächsten Öffnen von GhostCommunity erneut übertragen.
 */
function gid_merge_soft(int $uid, string $vid): void {
    try {
        if ($uid <= 0 || !nx_uid_ok($vid) || !nx_account('gn_' . $uid)) return;
        require_once __DIR__ . '/ghostid.php';
        gid_merge($uid, $vid);
    } catch (Throwable $e) { error_log('gid_merge_soft: ' . $e->getMessage()); }
}
/** Konto-Token → Konto (sonst Fehler) */
function nx_auth(string $token): array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) throw new NxError('Nicht angemeldet.');
    $h = hash('sha256', $token);
    $st = nx_db()->prepare('SELECT vrc_id, gn_uid FROM nexus_devices WHERE token_hash = ?');
    $st->execute([$h]);
    $dev = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $st->closeCursor();
    $id = (string)($dev['vrc_id'] ?? '');
    if ($id === '') throw new NxError('Nicht angemeldet.');
    if (!nx_gn_device_ok((int)($dev['gn_uid'] ?? 0), $id)) {   // GhostID gesperrt/gelöscht oder VRChat getrennt → Gerät weg
        nx_db()->prepare('DELETE FROM nexus_devices WHERE token_hash = ?')->execute([$h]);
        throw new NxError('Nicht angemeldet.');
    }
    $a = nx_account($id);
    if (!$a) throw new NxError('Nicht angemeldet.');
    if (!empty($a['banned'])) throw new NxError('Dieses Konto ist gesperrt.');
    // Sperre an einer anderen Kennung derselben Person (früher verbundene VRChat-ID, gn_<Konto>) gilt auch für dieses Geräte-Token.
    // Je Anfrage gecacht ($GLOBALS['__nx_pban']); Lesefehler → fail closed (503).
    if (!array_key_exists($id, $GLOBALS['__nx_pban'] ?? [])) {
        require_once __DIR__ . '/nexuscomm.php';
        try { $GLOBALS['__nx_pban'][$id] = nc_person_banned($id); }
        catch (Throwable $e) { throw new NxLinkError('Sperren lassen sich gerade nicht prüfen – bitte später erneut versuchen.', 503); }
    }
    if ($GLOBALS['__nx_pban'][$id]) throw new NxError('Dieses Konto ist gesperrt.');
    nx_db()->prepare('UPDATE nexus_devices SET last_seen = ? WHERE token_hash = ?')->execute([nx_now(), $h]);
    nx_db()->prepare('UPDATE nexus_accounts SET last_seen = ? WHERE vrc_id = ?')->execute([nx_now(), $id]);
    $a['_token_hash'] = $h;
    $a['_gn_uid'] = max(0, (int)($dev['gn_uid'] ?? 0));   // GhostID, über die das Gerät angemeldet wurde (oben mit nx_gn_device_ok geprüft; 0 = altes Gerät)
    return $a;
}

/**
 * Ghost18 E6: Webseiten-Konto (GhostID) eines App-Geräts – nur für Geräte, die über „Mit GhostID verbinden“ entstanden sind (gn_uid > 0),
 * und nur, wenn die VRChat-ID GENAU an diesem einen Webseiten-Konto hängt. Sonst 0 (alte Geräte, mehrdeutig, getrennt, Fehler → fail closed).
 * $acc = Ergebnis von nx_auth() (enthält _token_hash). Das Token selbst wird nie gespeichert oder protokolliert.
 */
function nx_device_site_uid(array $acc): int {
    $h = (string)($acc['_token_hash'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $h)) return 0;
    try {
        $st = nx_db()->prepare('SELECT gn_uid, vrc_id FROM nexus_devices WHERE token_hash = ?'); $st->execute([$h]);
        $d = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$d) return 0;
        $uid = (int)$d['gn_uid']; $vid = strtolower((string)$d['vrc_id']);
        if ($uid <= 0 || $vid === '' || $vid !== strtolower((string)($acc['vrc_id'] ?? ''))) return 0;
        return vrc_users_for($vid) === [$uid] ? $uid : 0;
    } catch (Throwable $e) { error_log('nexusacct: Geräte-Konto nicht lesbar – ' . $e->getMessage()); return 0; }
}
/**
 * Ghost18 E6: 18++ für die App anzeigen? Nur wenn das 18++-Tor der verbundenen GhostID offen ist (adult_pp_allowed), das Nexus-Konto NSFW
 * darf (Verified 18+, Schalter an, nicht privat) und kein Not-Aus läuft. Fehler → nein.
 */
function nx_app_pp(array $acc): bool {
    try {
        if (nx_panic_on()) return false;
        $a = nx_account((string)($acc['vrc_id'] ?? ''));
        if (!$a || !empty($a['banned']) || !nx_nsfw_allowed($a)) return false;
        $uid = nx_device_site_uid($acc);
        if ($uid <= 0) return false;
        require_once __DIR__ . '/adultpp.php';
        $u = user_load($uid);
        return $u && adult_pp_allowed($u);
    } catch (Throwable $e) { return false; }
}

// ---------- Altersfreigabe ----------
/** Ende einer manuellen Freigabe der Besitzerin (0 = keine). Zählt nur mit age_src = 'manual'. */
function nx_manual_until(?array $a): int { return $a && ($a['age_src'] ?? '') === 'manual' ? max(0, (int)($a['age_manual_until'] ?? 0)) : 0; }
function nx_manual_active(?array $a): bool { return nx_manual_until($a) > nx_now() && !empty($a) && empty($a['banned']); }
/**
 * Eingaben einer manuellen Freigabe prüfen → [Notiz, Tage]. Pflicht: „Wie geprüft?“ (10–300 Zeichen, nur Text – keine Bilder/Daten-URLs),
 * Haken „nachweislich volljährig“, Tage 1–NX_MANUAL_MAX_DAYS (ganze Zahl).
 */
function nx_age_manual_input(array $in): array {
    $note = trim((string)preg_replace('/\s+/u', ' ', (string)($in['note'] ?? '')));
    $len = mb_strlen($note);
    if ($len < 10 || $len > 300) throw new NxError('Bitte unter „Wie geprüft?“ angeben, wie das Alter geprüft wurde (10 bis 300 Zeichen) – das wird protokolliert.');
    if (preg_match('~data:[a-z]+/|base64,|[A-Za-z0-9+/=]{120,}~i', $note)) throw new NxError('Nur eine kurze Beschreibung – niemals Ausweisbilder oder Ausweisdaten speichern.');
    if (empty($in['confirm'])) throw new NxError('Bitte bestätigen, dass die Person nachweislich volljährig ist.');
    $d = trim((string)($in['days'] ?? ''));
    if (!preg_match('/^\d{1,3}$/', $d) || (int)$d < 1 || (int)$d > NX_MANUAL_MAX_DAYS) throw new NxError('Gültigkeit: 1 bis ' . NX_MANUAL_MAX_DAYS . ' Tage.');
    return [$note, (int)$d];
}
/**
 * Manuelle Freigabe eintragen. NUR aufrufen, nachdem alle Prüfungen bestanden sind (Besitzerin, Passwort + 2FA, ggf. Geräte-Freigabe –
 * admin_nexus_age_grant() in inc/admin/nexus_tabs.php bzw. fg_decide() in inc/modules/freigabe.php). NSFW bleibt, wie es ist (aus).
 * → gültig bis
 */
function nx_age_grant_apply(string $vrc_id, int $days, string $note, string $by): int {
    $vrc_id = strtolower($vrc_id);
    if (!nx_uid_ok($vrc_id)) throw new NxError('Ungültige VRChat-User-ID.');
    if ($days < 1 || $days > NX_MANUAL_MAX_DAYS) throw new NxError('Gültigkeit: 1 bis ' . NX_MANUAL_MAX_DAYS . ' Tage.');
    $a = nx_account($vrc_id);
    if (!$a) throw new NxError('Zu dieser VRChat-ID gibt es noch kein Nexus-Konto – die Person muss VRC Nexus einmal mit ihrem Konto verbinden.');
    if (!empty($a['banned'])) throw new NxError('Das Konto ist gesperrt.');
    if (($a['age_src'] ?? '') === 'web' && nx_verified18($a)) throw new NxError('Diese Person ist schon über VRChat bestätigt – eine manuelle Freigabe ist nicht nötig.');
    if (!nx_verified18($a)) nx_pp_end($vrc_id, 'neue 18+-Freigabe nach Ende');   // 🔞 18++ endet mit Verified 18+ und kommt nicht von selbst zurück
    $until = nx_now() + $days * 86400;
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'manual', age_manual_until = ?, age_manual_by = ?, age_manual_note = ?, age_until = ?, age_status = 'manuell' WHERE vrc_id = ? AND banned = 0")
        ->execute([$until, mb_substr($by, 0, 80), mb_substr($note, 0, 300), $until, $vrc_id]);
    return $until;
}
/** Gültigkeit einer Bestätigung in Sekunden (Einstellung „nexus_age_days“, 7–365 Tage, Standard 90) */
function nx_age_valid(): int {
    $d = function_exists('setting') ? (int)setting('nexus_age_days', (string)NX_AGE_DAYS) : NX_AGE_DAYS;
    return max(7, min(365, $d ?: NX_AGE_DAYS)) * 86400;
}
/** 🔞 18++ (inc/modules/adultpp.php) aller mit dieser VRChat-ID verbundenen Konten beenden – darf die 18+-Prüfung nie stoppen */
function nx_pp_end(string $vrc_id, string $why): void {
    try { require_once __DIR__ . '/adultpp.php'; pp_end_for_vrc($vrc_id, $why); } catch (Throwable $e) { error_log('nexusacct: 18++ beenden fehlgeschlagen – ' . $e->getMessage()); }
}
/** Zählt dieser VRChat-Datensatz als Altersverifizierung? Nur VRChats eigenes Merkmal – keine Selbstauskunft. */
function nx_vrc_is_18(array $u): bool { return ($u['age'] ?? '') === '18+' || !empty($u['age_verified']); }
/** Freigabe entziehen (Admin, Ablauf, VRChat meldet keine Verifizierung mehr) – NSFW geht mit aus */
function nx_age_revoke(string $vrc_id, string $why): void {
    $prev = nx_account($vrc_id);
    nx_pp_end($vrc_id, 'Verified 18+ entzogen');
    nx_db()->prepare('UPDATE nexus_accounts SET age_status = ?, age_checked = ?, age_until = 0, nsfw_on = 0, age_src = \'\' WHERE vrc_id = ?')->execute([mb_substr($why, 0, 20), nx_now(), $vrc_id]);
    if ($prev && (int)$prev['age_until'] > 0) nw_log($vrc_id, 'Verified 18+ entzogen', $vrc_id, $why);
}
/**
 * Nur zum Entziehen: VRChat (über das Dienst-Konto) meldet keine Verifizierung → Freigabe weg. Vergibt NIE eine Freigabe –
 * das geht nur über nx_web_verify18() auf dem eigenen Profil. Rückgabe: ist (noch) freigegeben?
 */
function nx_apply_age(string $vrc_id, array $u): bool {
    $a = nx_account($vrc_id);
    if (!$a) return false;
    if (!nx_vrc_is_18($u)) {
        if (nx_manual_active($a)) return nx_verified18($a);   // manuelle Freigabe der Besitzerin: VRChat-Stand entzieht sie nicht (Entziehen geht ausdrücklich)
        nx_age_revoke($vrc_id, ($u['age'] ?? '') === '' ? 'hidden' : (string)$u['age']); return false;
    }
    nx_db()->prepare('UPDATE nexus_accounts SET age_checked = ? WHERE vrc_id = ?')->execute([nx_now(), $vrc_id]);
    return (int)$a['age_until'] > nx_now();
}
/** 9.4: a=age (Selbstauskunft der App) wird ignoriert – die Antwort zeigt nur den gespeicherten Stand */
function nx_report_age(array &$a, string $status): array { return nx_public($a); }
/** Gleiche Formel wie früher – nur noch zur Anzeige alter Werte */
function nx_age_status_ok(string $s): bool { $s = strtolower(trim($s)); return in_array($s, ['18+', 'plus18', '18plus', 'verified', 'true'], true) || (bool)preg_match('/^verified[_ -]?18\+?$/', $s); }

/**
 * 9.4 – die EINZIGE Stelle, die „Verified 18+“ vergibt: der angemeldete Webseiten-Benutzer klickt auf seinem eigenen Profil
 * (me.php#age) „18+ über VRChat bestätigen“. Die Webseite liest das mit diesem Benutzer verbundene VRChat-Konto (Anmeldung mit
 * VRChat auf der Webseite = Nachweis, dass es seins ist) und übernimmt nur VRChats eigenes Merkmal: über das Dienst-Konto
 * (GET /users/{id}), sonst – falls das Abzeichen im Profil verborgen ist – über die eigene VRChat-Sitzung (GET /auth/user).
 * Rückgabe: ['ok' => bool, 'msg' => Text, 'until' => Zeit]
 */
function nx_web_verify18(int $uid): array {
    $acc = vrc_account($uid);
    $vid = strtolower((string)($acc['vrc_id'] ?? ''));
    if (!$acc || !nx_uid_ok($vid)) throw new NxError('Verbinde zuerst dein VRChat-Konto mit der Webseite (Dashboard → VRC Nexus → mit VRChat anmelden).');
    // eine abgelaufene Sitzung bestätigt und verlängert nichts (auch nicht über das Dienst-Konto)
    if (!vrc_session_ok($acc)) throw new NxError('Bitte bei VRChat neu anmelden (Dashboard → VRC Nexus) und danach noch einmal bestätigen – deine VRChat-Sitzung ist abgelaufen.');
    $a = nx_account_ensure($vid, (string)($acc['me']['displayName'] ?? $acc['display_name'] ?? ''), 'Webseite');
    if (!empty($a['banned'])) throw new NxError('Dieses Konto ist gesperrt.');
    if ((int)$a['age_checked'] > nx_now() - NX_RECHECK_MIN && ($a['age_src'] ?? '') === 'web' && (int)$a['age_until'] > nx_now()) return ['ok' => true, 'msg' => 'Schon bestätigt.', 'until' => (int)$a['age_until']];
    if ((int)$a['age_checked'] > nx_now() - NX_RECHECK_MIN && nx_manual_active($a)) return ['ok' => false, 'msg' => 'Bitte kurz warten und dann noch einmal versuchen.', 'until' => 0];
    // vor einer Bestätigung über das Dienst-Konto: die eigene Sitzung muss JETZT gültig sein (gespeicherte Cookies allein reichen nicht)
    try { $me = nx_gn_live_check($uid, $acc, $vid); }
    catch (NxLinkError $e) {
        throw new NxError($e->status === 503 ? 'VRChat ist gerade nicht erreichbar – bitte gleich noch einmal versuchen.'
            : 'Bitte bei VRChat neu anmelden (Dashboard → VRC Nexus) und danach noch einmal bestätigen – deine VRChat-Sitzung ist nicht mehr gültig.');
    }
    $ok = false; $seen = '';
    try {
        $u = nx_vrc_user($vid);
        if (strtolower($u['id']) === $vid) { $ok = nx_vrc_is_18($u); $seen = $u['age']; }
    } catch (NxError $e) { $seen = ''; }
    if (!$ok) {   // Abzeichen verborgen → die eigene Sitzung sieht den echten Stand
        $ok = ($me['ageVerificationStatus'] ?? '') === '18+' || ($me['ageVerified'] ?? false) === true;
        $seen = $seen ?: (string)($me['ageVerificationStatus'] ?? '');
    }
    if (!$ok && nx_manual_active($a)) {   // fehlgeschlagener Versuch nimmt die manuelle Freigabe der Besitzerin nicht weg
        nx_db()->prepare('UPDATE nexus_accounts SET age_checked = ? WHERE vrc_id = ?')->execute([nx_now(), $vid]);
        return ['ok' => false, 'msg' => 'VRChat meldet für dein Konto (noch) keine Altersverifizierung (18+). Deine manuelle Freigabe bleibt bis ' . date('d.m.Y', nx_manual_until($a)) . ' gültig.', 'until' => 0];
    }
    if (!$ok) {
        nx_age_revoke($vid, $seen === '' ? 'nicht sichtbar' : $seen);
        return ['ok' => false, 'msg' => 'VRChat meldet für dein Konto keine abgeschlossene Altersverifizierung (18+). Schließe sie in VRChat ab (Einstellungen → Konto → Altersverifizierung) und versuche es danach noch einmal.', 'until' => 0];
    }
    if (!nx_verified18($a)) nx_pp_end($vid, 'neue 18+-Bestätigung nach Ende');   // 🔞 18++ endet mit Verified 18+ und kommt nicht von selbst zurück
    $until = nx_now() + nx_age_valid();
    nx_db()->prepare('UPDATE nexus_accounts SET age_status = ?, age_checked = ?, age_until = ?, age_src = ?, age_manual_until = 0 WHERE vrc_id = ?')->execute(['18+', nx_now(), $until, 'web', $vid]);
    nw_log($vid, 'Verified 18+ bestätigt (Profil)', $vid, 'bis ' . date('d.m.Y', $until));
    return ['ok' => true, 'msg' => 'Verified 18+ bestätigt – gültig bis ' . date('d.m.Y', $until) . '. NSFW schaltest du in der App oder in Nexus Web selbst ein.', 'until' => $until];
}
/** Stand für die Profilseite (ohne Netz) */
function nx_web_age_state(int $uid): array {
    $acc = vrc_account($uid);
    $vid = strtolower((string)($acc['vrc_id'] ?? ''));
    if (!$acc || !nx_uid_ok($vid)) return ['linked' => false];
    $a = nx_account($vid);
    $v = $a && nx_verified18($a);
    return ['linked' => true, 'vrc_id' => $vid, 'name' => (string)($acc['display_name'] ?? ''), 'verified' => $v,
        'manual' => $v && ($a['age_src'] ?? '') === 'manual', 'until' => (int)($a['age_until'] ?? 0), 'checked' => (int)($a['age_checked'] ?? 0), 'status' => (string)($a['age_status'] ?? ''), 'banned' => !empty($a['banned']), 'nsfw' => !empty($a['nsfw_on'])];
}
/**
 * gültige Freigabe? Zählt nur eine über das Profil bestätigte (age_src = web) oder eine manuelle der Besitzerin (age_src = manual,
 * age_manual_until läuft noch) – nie abgelaufen, nie gesperrt. Panik/Privat prüft nx_nsfw_allowed().
 */
function nx_verified18(array $a): bool {
    if (!empty($a['banned']) || (int)($a['age_until'] ?? 0) <= nx_now()) return false;
    $src = (string)($a['age_src'] ?? '');
    if ($src === 'web') return true;
    return $src === 'manual' && (int)($a['age_manual_until'] ?? 0) > nx_now() && trim((string)($a['age_manual_by'] ?? '')) !== '';
}
/** Darf dieses Konto NSFW-Inhalte bekommen? – von JEDEM NSFW-Endpunkt aufzurufen */
/** Panik der Webseite (Admin-App, Zentrale → Discord): 18+ ist dann ÜBERALL aus – Webseite, Apps, Toy-Relay, Voice, Bot (Owner 2026-12-05) */
function nx_panic_on(): bool { return function_exists('setting') && setting('discord_nsfw_off', '') === '1'; }
function nx_nsfw_allowed(array &$a, bool $ignorePanic = false): bool {
    if (!$ignorePanic && nx_panic_on()) return false;
    require_once __DIR__ . '/hebel18.php';
    if (!hb18_nexus_ok($a)) return false;   // 🔞 18+-Sperre Stufe 1 „Nur noch Team“ (Nexus-Konto → verbundene Webseiten-Konten)
    if (empty($a['nsfw_on'])) return false;
    if (nx_private_on((string)($a['vrc_id'] ?? ''))) return false;   // 9.4: Ein-Klick-Privat – 18+ auf der Webseite aus, für Partner „nicht verfügbar“
    if (!$ignorePanic) {   // 🔞 18+-Auszeit: eigenes Nexus-Konto der gerade gesperrten Sitzung → nein (inc/modules/auszeit18.php; ohne Sitzung nie)
        require_once __DIR__ . '/auszeit18.php';
        if (az18_nexus_blocked((string)($a['vrc_id'] ?? ''))) return false;
    }
    if (!nx_verified18($a)) return false;
    return !empty($a['nsfw_on']);
}
function nx_require_nsfw(array &$a): void {
    if (!nx_nsfw_allowed($a)) throw new NxError('NSFW ist für dieses Konto nicht freigegeben (Verified 18+ und NSFW-Schalter nötig).');
}
function nx_set_nsfw(array &$a, bool $on): array {
    if ($on) {
        if (!nx_verified18($a)) throw new NxError('NSFW lässt sich nur mit „Verified 18+“ einschalten: VRChat-Altersverifizierung abschließen und danach auf der Webseite unter „Mein Bereich“ → „18+ über VRChat bestätigen“ klicken.');
        nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$a['vrc_id']]);
    } else nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$a['vrc_id']]);
    nw_log($a['vrc_id'], $on ? 'NSFW eingeschaltet' : 'NSFW ausgeschaltet', $a['vrc_id']);
    $a = nx_account($a['vrc_id']);
    return nx_public($a);
}
function nx_recheck(array &$a): array { return nx_public($a); }   // 9.4: bestätigt wird nur auf dem eigenen Profil (me.php#age)
/** 9.4: Ein-Klick-Privat an? (Einstellung nx_priv_<vrc_id>, inc/modules/adult94.php) */
function nx_private_on(string $vid): bool {
    if ($vid === '') return false;
    $j = json_decode((string)setting('nx_priv_' . strtolower($vid), ''), true);
    return is_array($j) && !empty($j['on']);
}
/** Kontoinfo für die App (ohne Interna) */
function nx_public(array $a): array {
    $v = nx_verified18($a);
    return ['vrc_id' => $a['vrc_id'], 'name' => $a['display_name'], 'created' => (int)$a['created'],
        'verified18' => $v, 'age_source' => 'website', 'age_manual' => false,   // Besitzerin 2026-12-18: manuell nur in der Zentrale erkennbar – Apps sehen normales Verified 18+
        'age_status' => $a['age_status'], 'age_checked' => (int)$a['age_checked'], 'age_until' => $v ? (int)$a['age_until'] : 0,
        'age_confirm_url' => 'me.php#age',
        'nsfw_on' => $v && !empty($a['nsfw_on']) && !nx_panic_on(), 'panic' => nx_panic_on(), 'private' => nx_private_on((string)$a['vrc_id']),   // Panik: Apps sperren 18+ beim nächsten Abgleich (gespeicherter Schalter bleibt) 'roles' => array_values(array_filter([$v ? 'Verified 18+' : '', nw_is_owner($a['vrc_id']) ? 'Admin' : ''])),
        'avatar_url' => nx_avatar_url((string)$a['vrc_id'])];
}
/** 9.6: Profilbild der verbundenen GhostID (inc/modules/avatar.php, absolute Adresse, 512 px) – null ohne Konto auf der Webseite */
function nx_avatar_url(string $vrc_id): ?string {
    try { require_once __DIR__ . '/avatar.php'; return av_urls_for_vrc([$vrc_id], 512)[strtolower($vrc_id)] ?? null; } catch (Throwable $e) { return null; }
}
function nx_devices(array $a): array {
    $st = nx_db()->prepare('SELECT substr(token_hash, 1, 12) AS id, name, created, last_seen FROM nexus_devices WHERE vrc_id = ? ORDER BY last_seen DESC');
    $st->execute([$a['vrc_id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function nx_logout(array $a, string $device = ''): void {
    if ($device !== '') nx_db()->prepare('DELETE FROM nexus_devices WHERE vrc_id = ? AND substr(token_hash, 1, 12) = ?')->execute([$a['vrc_id'], $device]);
    else nx_db()->prepare('DELETE FROM nexus_devices WHERE token_hash = ?')->execute([$a['_token_hash']]);
}
/**
 * Hintergrund (cron): abgelaufene Freigaben aufräumen (NSFW aus) – neu bestätigt wird auf dem eigenen Profil. Manuelle Freigaben
 * (Besitzerin) laufen genauso ab (Status „abgelaufen (manuell)“; wer/Notiz bleiben zur Nachverfolgung stehen).
 * age_status steht ZUERST im SET: MySQL wertet die Zuweisungen von links nach rechts mit den neuen Werten aus.
 */
function nx_cron(int $max = 10): int {
    $st = nx_db()->prepare("UPDATE nexus_accounts SET age_status = CASE WHEN age_src = 'manual' THEN 'abgelaufen (manuell)' ELSE 'abgelaufen' END, nsfw_on = 0, age_until = 0, age_src = '', age_manual_until = 0
        WHERE (age_until > 0 AND age_until < ?) OR (age_src = 'manual' AND age_manual_until < ?)");
    $st->execute([nx_now(), nx_now()]);
    return $st->rowCount();
}

// ---------- peer-Abfrage (9.4): nur mit echtem Bezug ----------
/** Bezug merken: $a hat mit $b zu tun (kind: ask = a fragt nach b / msg = a hat b über das Relay erreicht / allow = a gibt b frei) */
function nx_contact_note(string $a, string $b, string $kind): void {
    if (!nx_uid_ok($a) || !nx_uid_ok($b) || $a === $b) return;
    $db = nx_db();
    $db->prepare('DELETE FROM nexus_contacts WHERE a = ? AND b = ? AND kind = ?')->execute([$a, $b, $kind]);
    $db->prepare('INSERT INTO nexus_contacts (a, b, kind, ts) VALUES (?, ?, ?, ?)')->execute([$a, $b, $kind, nx_now()]);
    if (random_int(1, 200) === 1) $db->prepare('DELETE FROM nexus_contacts WHERE ts < ?')->execute([nx_now() - NX_CONTACT_TTL]);
}
/**
 * Darf $asker den 18+/NSFW-Stand von $target erfahren? Nur wenn $target selbst einen Bezug zu $asker hat:
 * $target hat nach $asker gefragt oder ihn freigegeben (steht also auf dessen Freigabeliste), $target hat $asker über das Relay
 * eine Nachricht geschickt, oder beide sind in der Community verbunden bzw. haben einen aktiven Spielzeug-Link.
 */
function nx_peer_may_know(string $asker, string $target): bool {
    if ($asker === $target) return true;
    $st = nx_db()->prepare('SELECT 1 FROM nexus_contacts WHERE a = ? AND b = ? AND ts > ? LIMIT 1');
    $st->execute([$target, $asker, nx_now() - NX_CONTACT_TTL]);
    if ($st->fetchColumn()) return true;
    try {
        require_once __DIR__ . '/nexuscomm.php';
        if (nc_connected($asker, $target)) return true;
        $st = nx_db()->prepare("SELECT 1 FROM toy_links WHERE status IN ('active', 'paused') AND ((owner = ? AND partner = ?) OR (owner = ? AND partner = ?)) LIMIT 1");
        $st->execute([$asker, $target, $target, $asker]);
        if ($st->fetchColumn()) return true;
    } catch (Throwable $e) { /* Community-Tabellen fehlen → kein Bezug */ }
    return false;
}
