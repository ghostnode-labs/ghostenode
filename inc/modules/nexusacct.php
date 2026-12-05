<?php
/**
 * Nexus-Konto & Altersfreigabe („Verified 18+“) – zentrales Konto der VRC-Nexus-App auf GhostNode.
 *
 *  - Konto = VRChat-User-ID. Verknüpfen (9.4) nur mit Nachweis: act=link_start liefert einen Code („GN-“ + 6 Zeichen,
 *    10 Minuten gültig), die Person trägt ihn in ihre VRChat-Bio (oder Statusbeschreibung) ein, act=link_finish lässt die Webseite
 *    das Profil über ihr Dienst-Konto lesen – erst dann gibt es ein Konto-Token. Das gilt auch für bereits verknüpfte IDs
 *    (sonst könnte jemand ein fremdes Konto übernehmen). Der alte Weg ohne Nachweis (a=register) ist abgeschaltet.
 *    Kein Passwort; je Gerät ein Konto-Token (nur als SHA-256 gespeichert, widerrufbar).
 *  - Altersfreigabe (9.4, Entscheidung der Besitzerin): NUR auf dem eigenen Webseiten-Profil (me.php#age, „18+ über VRChat
 *    bestätigen“). Die Webseite fragt das verbundene VRChat-Konto selbst ab und übernimmt nur VRChats eigene Altersverifizierung
 *    (ageVerificationStatus „18+“ bzw. ageVerified). Gültig NX_AGE_DAYS Tage (Einstellung „nexus_age_days“, Standard 90),
 *    danach neu bestätigen. Admins können entziehen, aber nicht vergeben. Die App meldet kein Alter mehr (a=age wird ignoriert).
 *    Ausnahme (Besitzerin, 2026-12-05): NUR die Besitzerin (auth_account(), nie andere Admins/Superuser, nie Admin-App/Bot/API) darf
 *    „Verified 18+“ manuell vergeben (age_src = 'manual') – in der Zentrale mit Passwort + 2FA, Nachweis-Notiz „Wie geprüft?“
 *    (10–300 Zeichen, nie Ausweisbilder), Haken „nachweislich volljährig“, 1–NX_MANUAL_MAX_DAYS Tage; sind Freigabe-Geräte auf dem
 *    Server eingetragen, zusätzlich mit Geräte-Freigabe (inc/modules/freigabe.php, Auftrag „age_grant“). Panik gilt auch hier, alles
 *    wird protokolliert; NSFW schaltet die Person selbst ein. Bestätigt sie später über VRChat, ersetzt „web“ die manuelle Freigabe.
 *    Grund (Besitzerin 2026-12-05): Vertrauen und persönliche Kenntnis – z. B. Freunde, deren Alter sie sicher kennt –
 *    und als Rückfall, wenn die automatische VRChat-Prüfung einmal nicht funktioniert.
 *    Deshalb nur sie: die Verantwortung für die Altersprüfung trägt die Besitzerin persönlich.
 *  - NSFW ist standardmäßig aus und nur mit gültiger Freigabe einschaltbar. NXK1 schaltet NSFW NICHT frei
 *    (NXK1 bleibt für Supporter, Moderatoren und Admin).
 * Tabellen im Modul „vrchat“ (Migrationen 10 und 22 in inc/modules/vrchat.php).
 */
require_once __DIR__ . '/vrchat.php';
require_once __DIR__ . '/nexuswarn.php';

const NX_MANUAL_MAX_DAYS = 90;       // Besitzerin 2026-12-05: manuelle 18+-Freigabe höchstens 90 Tage
const NX_AGE_DAYS = 90;              // 9.4: Standard-Gültigkeit der 18+-Bestätigung (Einstellung „nexus_age_days“, 7–365)
const NX_CODE_TTL = 600;             // Verknüpfungs-Code 10 Minuten gültig
const NX_CODE_TRIES = 8;             // danach ist der Code verbraucht
const NX_RECHECK_MIN = 60;           // 18+-Bestätigung auf dem Profil höchstens 1×/Minute
const NX_CONTACT_TTL = 30 * 86400;   // peer-Abfrage: Bezug zwischen zwei Konten gilt 30 Tage

class NxError extends RuntimeException {}

function nx_db(): PDO { return db_get('vrchat'); }
function nx_now(): int { return time(); }
function nx_uid_ok(string $id): bool { return (bool)preg_match(NW_UID, $id); }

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
    if (!$acc || !$acc['cookie_jar']) throw new NxError('Die Webseite hat noch kein VRChat-Konto zum Prüfen des Bio-Codes – im Dashboard unter VRC Nexus ein VRChat-Konto verbinden.');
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
function nx_device_token(string $vrc_id, string $device): string {
    $token = bin2hex(random_bytes(32));
    nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $vrc_id, mb_substr(trim($device) ?: 'Gerät', 0, 60), nx_now(), nx_now()]);
    return $token;
}
/** Code ohne verwechselbare Zeichen (0/O, 1/I) */
function nx_new_code(string $prefix): string {
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $c = '';
    for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)];
    return $prefix . $c;
}
function nx_code_store(string $vrc_id, string $code): array {
    $db = nx_db();
    $db->prepare('DELETE FROM nexus_codes WHERE vrc_id = ? OR expires < ?')->execute([$vrc_id, nx_now()]);
    $db->prepare('INSERT INTO nexus_codes (vrc_id, code, expires, tries) VALUES (?, ?, ?, 0)')->execute([$vrc_id, $code, nx_now() + NX_CODE_TTL]);
    return ['code' => $code, 'expires' => nx_now() + NX_CODE_TTL];
}
/** alter Bio-Code-Weg (ältere App-Versionen): Code „NX-…“ */
function nx_code(string $vrc_id): array {
    if (!nx_uid_ok($vrc_id)) throw new NxError('Ungültige VRChat-User-ID.');
    return nx_code_store($vrc_id, nx_new_code('NX-'));
}
/** 9.4 act=link_start: Code für den Nachweis („GN-“ + 6 Zeichen, 10 Minuten) – kommt in die VRChat-Bio oder Statusbeschreibung */
function nx_link_start(string $vrc_id): array {
    if (!nx_uid_ok($vrc_id)) throw new NxError('Ungültige VRChat-User-ID.');
    $r = nx_code_store($vrc_id, nx_new_code('GN-'));
    $a = nx_account($vrc_id);
    if ($a && !empty($a['banned'])) throw new NxError('Dieses Konto ist gesperrt.');
    return $r;
}
/**
 * Nachweis prüfen: gespeicherter Code (passend, nicht abgelaufen) UND er steht in Bio oder Statusbeschreibung des VRChat-Profils,
 * das die Webseite selbst über ihr Dienst-Konto liest. Gilt für neue wie für schon verknüpfte IDs.
 */
function nx_link_proof(string $vrc_id, string $given = ''): array {
    if (!nx_uid_ok($vrc_id)) throw new NxError('Ungültige VRChat-User-ID.');
    $st = nx_db()->prepare('SELECT code, tries FROM nexus_codes WHERE vrc_id = ? AND expires >= ?');
    $st->execute([$vrc_id, nx_now()]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $code = (string)($row['code'] ?? '');
    if ($code === '') throw new NxError('Kein gültiger Code – bitte in der App neu anfordern (10 Minuten gültig).');
    if ((int)$row['tries'] >= NX_CODE_TRIES) { nx_db()->prepare('DELETE FROM nexus_codes WHERE vrc_id = ?')->execute([$vrc_id]); throw new NxError('Zu viele Versuche – bitte einen neuen Code anfordern.'); }
    nx_db()->prepare('UPDATE nexus_codes SET tries = tries + 1 WHERE vrc_id = ?')->execute([$vrc_id]);
    if ($given !== '' && !hash_equals(strtoupper($code), strtoupper(trim($given)))) throw new NxError('Der Code passt nicht – bitte den zuletzt angezeigten Code verwenden.');
    $u = nx_vrc_user($vrc_id);
    if (strtolower($u['id']) !== $vrc_id) throw new NxError('VRChat-Profil passt nicht.');
    if (stripos($u['bio'], $code) === false && stripos($u['status'], $code) === false)
        throw new NxError('Der Code ' . $code . ' steht (noch) nicht in deiner VRChat-Bio oder Statusbeschreibung. VRChat braucht manchmal ein paar Sekunden – bitte gleich noch einmal.');
    nx_db()->prepare('DELETE FROM nexus_codes WHERE vrc_id = ?')->execute([$vrc_id]);
    return $u;
}
/** 9.4 act=link_finish: Nachweis → Konto anlegen/holen → Geräte-Token */
function nx_link_finish(string $vrc_id, string $code, string $device = ''): array {
    if (!preg_match('/^GN-[A-Z0-9]{6}$/i', trim($code))) throw new NxError('Code ungültig (Form: GN-ABC123).');
    $u = nx_link_proof($vrc_id, $code);
    $a = nx_account_ensure($vrc_id, $u['name'], 'Nachweis per Code');
    if (!empty($a['banned'])) throw new NxError('Dieses Konto ist gesperrt.');
    nw_log($vrc_id, 'Gerät verknüpft (Nachweis)', $vrc_id, mb_substr(trim($device), 0, 60));
    return ['token' => nx_device_token($vrc_id, $device), 'account' => nx_public(nx_account($vrc_id))];
}
/** alter Bio-Code-Weg (a=verify, Code „NX-…“) – ebenfalls mit Nachweis */
function nx_verify(string $vrc_id, string $device): array {
    $u = nx_link_proof($vrc_id);
    $a = nx_account_ensure($vrc_id, $u['name'], 'Nachweis per Bio-Code');
    if (!empty($a['banned'])) throw new NxError('Dieses Konto ist gesperrt.');
    return ['token' => nx_device_token($vrc_id, $device), 'account' => nx_public(nx_account($vrc_id))];
}
/** 9.4: Verbinden ohne Nachweis gibt es nicht mehr (alte App-Versionen bekommen diesen Hinweis) */
const NX_REGISTER_GONE = 'Diese App-Version verbindet das Nexus-Konto noch ohne Nachweis – das geht aus Sicherheitsgründen nicht mehr. Bitte VRC Nexus aktualisieren und das Konto mit dem Code in der VRChat-Bio neu verbinden.';
function nx_register(string $vrc_id, string $name, string $device): array { throw new NxError(NX_REGISTER_GONE); }
/** Konto-Token → Konto (sonst Fehler) */
function nx_auth(string $token): array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) throw new NxError('Nicht angemeldet.');
    $h = hash('sha256', $token);
    $st = nx_db()->prepare('SELECT vrc_id FROM nexus_devices WHERE token_hash = ?');
    $st->execute([$h]);
    $id = (string)$st->fetchColumn();
    if ($id === '') throw new NxError('Nicht angemeldet.');
    $a = nx_account($id);
    if (!$a) throw new NxError('Nicht angemeldet.');
    if (!empty($a['banned'])) throw new NxError('Dieses Konto ist gesperrt.');
    nx_db()->prepare('UPDATE nexus_devices SET last_seen = ? WHERE token_hash = ?')->execute([nx_now(), $h]);
    nx_db()->prepare('UPDATE nexus_accounts SET last_seen = ? WHERE vrc_id = ?')->execute([nx_now(), $id]);
    $a['_token_hash'] = $h;
    return $a;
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
/** Zählt dieser VRChat-Datensatz als Altersverifizierung? Nur VRChats eigenes Merkmal – keine Selbstauskunft. */
function nx_vrc_is_18(array $u): bool { return ($u['age'] ?? '') === '18+' || !empty($u['age_verified']); }
/** Freigabe entziehen (Admin, Ablauf, VRChat meldet keine Verifizierung mehr) – NSFW geht mit aus */
function nx_age_revoke(string $vrc_id, string $why): void {
    $prev = nx_account($vrc_id);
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
    $a = nx_account_ensure($vid, (string)($acc['me']['displayName'] ?? $acc['display_name'] ?? ''), 'Webseite');
    if (!empty($a['banned'])) throw new NxError('Dieses Konto ist gesperrt.');
    if ((int)$a['age_checked'] > nx_now() - NX_RECHECK_MIN && ($a['age_src'] ?? '') === 'web' && (int)$a['age_until'] > nx_now()) return ['ok' => true, 'msg' => 'Schon bestätigt.', 'until' => (int)$a['age_until']];
    if ((int)$a['age_checked'] > nx_now() - NX_RECHECK_MIN && nx_manual_active($a)) return ['ok' => false, 'msg' => 'Bitte kurz warten und dann noch einmal versuchen.', 'until' => 0];
    $ok = false; $seen = '';
    try {
        $u = nx_vrc_user($vid);
        if (strtolower($u['id']) === $vid) { $ok = nx_vrc_is_18($u); $seen = $u['age']; }
    } catch (NxError $e) { $seen = ''; }
    if (!$ok) {   // Abzeichen verborgen → die eigene Sitzung sieht den echten Stand
        try {
            $me = nx_vrc_mock('self:' . $uid, '/auth/user');
            if ($me === null && !empty($acc['cookie_jar'])) $me = (array)vrc_call($acc, 'GET', '/auth/user');
            if ($me && strtolower((string)($me['id'] ?? '')) === $vid) {
                $ok = ($me['ageVerificationStatus'] ?? '') === '18+' || ($me['ageVerified'] ?? false) === true;
                $seen = $seen ?: (string)($me['ageVerificationStatus'] ?? '');
            }
        } catch (Throwable $e) { /* bleibt bei der Antwort des Dienst-Kontos */ }
    }
    if (!$ok && nx_manual_active($a)) {   // fehlgeschlagener Versuch nimmt die manuelle Freigabe der Besitzerin nicht weg
        nx_db()->prepare('UPDATE nexus_accounts SET age_checked = ? WHERE vrc_id = ?')->execute([nx_now(), $vid]);
        return ['ok' => false, 'msg' => 'VRChat meldet für dein Konto (noch) keine Altersverifizierung (18+). Deine manuelle Freigabe bleibt bis ' . date('d.m.Y', nx_manual_until($a)) . ' gültig.', 'until' => 0];
    }
    if (!$ok) {
        nx_age_revoke($vid, $seen === '' ? 'nicht sichtbar' : $seen);
        return ['ok' => false, 'msg' => 'VRChat meldet für dein Konto keine abgeschlossene Altersverifizierung (18+). Schließe sie in VRChat ab (Einstellungen → Konto → Altersverifizierung) und versuche es danach noch einmal.', 'until' => 0];
    }
    $until = nx_now() + nx_age_valid();
    nx_db()->prepare('UPDATE nexus_accounts SET age_status = ?, age_checked = ?, age_until = ?, age_src = ?, age_manual_until = 0 WHERE vrc_id = ?')->execute(['18+', nx_now(), $until, 'web', $vid]);
    nw_log($vid, 'Verified 18+ bestätigt (Profil)', $vid, 'bis ' . date('d.m.Y', $until));
    return ['ok' => true, 'msg' => '✔ Verified 18+ bestätigt – gültig bis ' . date('d.m.Y', $until) . '. NSFW schaltest du in der App oder in Nexus Web selbst ein.', 'until' => $until];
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
    if (empty($a['nsfw_on'])) return false;
    if (nx_private_on((string)($a['vrc_id'] ?? ''))) return false;   // 9.4: Ein-Klick-Privat – 18+ auf der Webseite aus, für Partner „nicht verfügbar“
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
        'verified18' => $v, 'age_source' => 'website', 'age_manual' => $v && ($a['age_src'] ?? '') === 'manual', 'age_status' => $a['age_status'], 'age_checked' => (int)$a['age_checked'], 'age_until' => $v ? (int)$a['age_until'] : 0,
        'age_confirm_url' => 'me.php#age',
        'nsfw_on' => $v && !empty($a['nsfw_on']) && !nx_panic_on(), 'panic' => nx_panic_on(), 'private' => nx_private_on((string)$a['vrc_id']),   // Panik: Apps sperren 18+ beim nächsten Abgleich (gespeicherter Schalter bleibt) 'roles' => array_values(array_filter([$v ? 'Verified 18+' : '', nw_is_owner($a['vrc_id']) ? 'Admin' : ''])),
        'avatar_url' => nx_avatar_url((string)$a['vrc_id'])];
}
/** 9.6: Profilbild des verbundenen GhostNode-Kontos (inc/modules/avatar.php, absolute Adresse, 512 px) – null ohne Konto auf der Webseite */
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
