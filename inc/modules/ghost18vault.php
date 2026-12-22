<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 E2 – Tresor (eigene Umsetzung). Der Server speichert und sieht NUR Chiffretext.
 *
 * Verschlüsselung passiert ausschließlich im Browser (assets/js/g18-crypto.js) mit demselben Blockformat wie der Einstellungs-Abgleich der App
 * (VRC Nexus backend/settingsync.js, Format „NXS2“): Kopf = "NXS2" + logN + r + p + Salz(16) (23 Byte, als AAD mit-authentifiziert),
 * IV(12), GCM-Tag(16), Chiffretext; Schlüssel = scrypt(Passwort, Salz, N=2^logN, r=8, p) → AES-256-GCM. Passwort und Schlüssel verlassen
 * den Browser nie. Der Server prüft nur die Form (Base64, Kopf, sichere scrypt-Werte, Größe) – nie den Inhalt.
 *
 * Speicher: Tabelle g18_vault (Migration 22, inc/core/site.php) – je Konto (user_id) und Bereich (kind) ein Block mit Version (ver) für die
 * Konflikt-Erkennung: Schreiben nur, wenn die mitgeschickte Grundversion noch die aktuelle ist (sonst Konflikt + aktueller Block zurück).
 *
 * Tor: Lesen/Schreiben nur über g18_feature_reason() des zugehörigen Bereichs (EIN Tor g18_gate + Einwilligung, wo der Bereich eine braucht);
 * Not-Aus sperrt wie das Tor (alle außer der Besitzerin). Löschen geht immer (auch bei Not-Aus, ohne Opt-in) – nur für sich selbst.
 * Widerruf der Einwilligung einer Funktion löscht deren Tresor-Blöcke; Ausschalten (Opt-out) löscht die Blöcke aller Funktionen mit Einwilligung.
 *
 * EIN Tresor für alles (Besitzerin 2026-12-19): ein Passwort entsperrt alle Bereiche zugleich (assets/js/g18-tresor.js: Abruf aller eigenen Blöcke
 * über act=all, eine scrypt-Rechnung je Salz; Blöcke mit anderem Salz, aber demselben Passwort werden im Browser mit dem Haupt-Schlüssel neu
 * verschlüsselt – nur wenn der neue Block sich wieder öffnen lässt, sonst bleibt der alte unverändert; nie wird etwas gelöscht). Offen-Dauer:
 * der Schlüssel liegt als NICHT exportierbarer CryptoKey in IndexedDB dieses Browsers – 2 Stunden (G18V_TTL) oder mit dem Recht G18V_PERM_DAUER
 * „dauerhaft (dieses Gerät)“. Passwort nie gespeichert, kein Schlüssel im Server/Cookie/localStorage. Gebunden an g18v_bind(): Sitzung (Abmelden),
 * Sperr-Zähler des Kontos (Ein-Klick-Privat, Opt-out, Tresor löschen, alles löschen: a94_g18_lock) und Not-Aus-Zähler (botlink_nsfw_set) –
 * passt die Bindung nicht mehr, verwirft der Browser den Schlüssel; die neutrale Seite (Tor zu) löscht ihn ebenfalls.
 */
require_once __DIR__ . '/ghost18.php';

/** Bereich (kind) => [Abschnitt in G18_SECTIONS, höchstens Byte Chiffretext] */
const G18V_KINDS = [
    'limits'  => ['grenzen',    65536],
    'fantasy' => ['fantasie',   262144],
    'block'   => ['sicherheit', 65536],
    'trust'   => ['vertrauen',  65536],
    'toys'    => ['labor',      131072],   // E4: eigene Muster (Muster-Code, ghost18toys.php) – Einwilligung „Labor“
    'kinks'   => ['profil',     131072],   // E3: Kink-Profil (alle Einträge mit Stufe/Rolle/Sichtbarkeit) – Quelle für Abgleich und Freigaben
    'keys'    => ['profil',     8192],     // E3: eigener privater Schlüssel zum Teilen (ECDH P-256, nur verschlüsselt)
    'collection' => ['sammlung', 131072],  // E3: Sammlung (nur Links)
];
const G18V_MAGIC = 'NXS2';
const G18V_HEAD = 23;          // Magic(4) + logN, r, p (3) + Salz(16)
const G18V_MIN = 51;           // Kopf + IV(12) + Tag(16)
const G18V_LOGN_MIN = 17;      // wie die App (settingsync.js MIN) – schwächere Werte nie annehmen
const G18V_LOGN_MAX = 20;
const G18V_TTL = 7200;                         // Standard-Offen-Dauer des Tresors im Browser (Sekunden) – 2 Stunden
const G18V_PERM_DAUER = 'ghost18.vault_dauerauf';  // Recht: „dauerhaft offen (dieses Gerät)“ wählen (vergibt nur die Besitzerin)
const G18V_PANIC_EPOCH = 'g18v_panic_epoch';   // Not-Aus-Zähler (gesetzt in botlink_nsfw_set beim Einschalten des Not-Aus)

/** Darf dieses Konto „dauerhaft offen“ wählen? Volles Tor + (Besitzerin oder Recht G18V_PERM_DAUER) – Rechte frisch aus der Datenbank (Entziehen wirkt sofort). Fehler → nein */
function g18v_dauer_allowed(?array $u): bool {
    try {
        if (g18_gate($u) !== '') return false;
        $uid = (int)$u['id'];
        $full = user_load($uid);
        if ($full && acc18_is_real_owner($full)) return true;
        return in_array(G18V_PERM_DAUER, roles_user_permissions($uid), true);
    } catch (Throwable $e) { error_log('ghost18: Recht Tresor-dauerhaft nicht prüfbar – ' . get_class($e)); return false; }
}

/** Sperr-Zähler des Kontos neu würfeln → jeder gespeicherte Tresor-Schlüssel dieses Kontos (alle Browser) wird verworfen */
function g18v_lock_bump(int $uid): void { a94_g18_lock($uid); }

/**
 * Bindung des im Browser gespeicherten Schlüssels (kein Geheimnis, nur ein Vergleichswert): Hash aus Konto, Sitzung dieser Anmeldung (Abmelden →
 * neue Sitzung), Sperr-Zähler des Kontos und Not-Aus-Zähler. '' ohne Anmeldung/Sitzung (der Browser verwirft dann alles).
 */
function g18v_bind(?array $u): string {
    try {
        if (!$u || empty($u['id']) || !empty($u['preview'])) return '';
        $uid = (int)$u['id']; $sid = current_session_id();
        if ($sid === '') return '';
        return substr(hash('sha256', 'g18v-bind-v1|' . $uid . '|' . $sid . '|' . user_pref($uid, A94_G18_EPOCH, '') . '|' . (string)setting(G18V_PANIC_EPOCH, '')), 0, 32);
    } catch (Throwable $e) { return ''; }
}

/** Einstellungen für den Browser (assets/js/g18-tresor.js) – nur nach bestandenem Tor; sonst Sperr-Signal */
function g18v_client_cfg(?array $u): array {
    if (g18_gate($u) !== '' || ($b = g18v_bind($u)) === '') return ['v' => 1, 'lock' => 1];
    return ['v' => 1, 'uid' => (int)$u['id'], 'bind' => $b, 'dauer' => g18v_dauer_allowed($u), 'ttl' => G18V_TTL];
}
/** dasselbe als HTML-Attribut-Wert (maskiert) */
function g18v_cfg_attr(?array $u): string { return e((string)json_encode(g18v_client_cfg($u), JSON_UNESCAPED_SLASHES)); }

/** Abschnitt → zugehörige Bereiche */
function g18v_kinds_of(string $section): array {
    return array_keys(array_filter(G18V_KINDS, fn($d) => $d[0] === $section));
}
function g18v_kind_ok(string $kind): bool { return isset(G18V_KINDS[$kind]); }

/** Tor für einen Bereich: '' = ok, sonst Grund (g18_reason_text) */
function g18v_reason(?array $u, string $kind): string {
    if (!g18v_kind_ok($kind)) return 'unbekannt';
    return g18_feature_reason($u, G18V_KINDS[$kind][0]);
}

/**
 * Form eines Blocks prüfen (ohne Schlüssel – der Server kann und soll nicht entschlüsseln): '' = ok, sonst deutscher Grund.
 * Klartext (z. B. JSON) besteht diese Prüfung nie: Base64 + Kopf „NXS2“ + sichere scrypt-Werte + Mindestlänge.
 */
function g18v_blob_problem(string $kind, string $b64): string {
    if (!g18v_kind_ok($kind)) return 'Unbekannter Bereich.';
    if ($b64 === '' || !preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $b64) || strlen($b64) % 4 !== 0) return 'Kein gültiger verschlüsselter Block.';
    if (strlen($b64) > intdiv(G18V_KINDS[$kind][1] + 2, 3) * 4) return 'Der Block ist zu groß.';
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) < G18V_MIN) return 'Kein gültiger verschlüsselter Block.';
    if (strlen($bin) > G18V_KINDS[$kind][1]) return 'Der Block ist zu groß.';
    if (substr($bin, 0, 4) !== G18V_MAGIC) return 'Unbekanntes Tresor-Format.';
    $logN = ord($bin[4]); $r = ord($bin[5]); $p = ord($bin[6]);
    if ($logN < G18V_LOGN_MIN || $logN > G18V_LOGN_MAX || $r !== 8 || $p < 1 || $p > 4) return 'Unsichere Schlüssel-Werte abgelehnt.';
    return '';
}

/** Gerätename (nur Anzeige, z. B. „web“) */
function g18v_device(string $d): string {
    $d = preg_replace('/[^A-Za-z0-9 ._-]/', '', $d) ?? '';
    return mb_substr(trim($d), 0, 40) ?: G18_DEVICE_WEB;
}

/** ['ver' => int, 'data' => string, 'updated' => int, 'device' => string] oder null */
function g18v_row(int $uid, string $kind): ?array {
    $st = site_db()->prepare('SELECT ver, data, updated, device FROM g18_vault WHERE user_id = ? AND kind = ?'); $st->execute([$uid, $kind]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ? ['ver' => (int)$r['ver'], 'data' => (string)$r['data'], 'updated' => (int)$r['updated'], 'device' => (string)$r['device']] : null;
}

/** Übersicht ohne Inhalt: kind => [ver, updated, bytes] */
function g18v_meta(int $uid): array {
    $o = [];
    try {
        $st = site_db()->prepare('SELECT kind, ver, updated, data FROM g18_vault WHERE user_id = ? ORDER BY kind'); $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (g18v_kind_ok((string)$r['kind']))
            $o[(string)$r['kind']] = ['ver' => (int)$r['ver'], 'updated' => (int)$r['updated'], 'bytes' => intdiv(strlen((string)$r['data']) * 3, 4)];
    } catch (Throwable $e) { /* leer */ }
    return $o;
}

/** Block lesen (nur mit offenem Tor des Bereichs). Wirft G18Error. */
function g18v_get(?array $u, string $kind): array {
    if (($r = g18v_reason($u, $kind)) !== '') throw new G18Error(g18_reason_text($r));
    $row = g18v_row((int)$u['id'], $kind);
    return ['kind' => $kind, 'ver' => $row['ver'] ?? 0, 'updated' => $row['updated'] ?? 0, 'device' => $row['device'] ?? '', 'data' => $row['data'] ?? ''];
}

/**
 * EIN Tresor: alle eigenen Blöcke, deren Bereich (Tor + Einwilligung) gerade offen ist → [kind => ['ver', 'data']]. Bereiche ohne Einwilligung
 * verlassen den Server nie (wie g18v_probe). Wirft G18Error ohne Tor.
 */
function g18v_all(?array $u): array {
    if (($r = g18_gate($u)) !== '') throw new G18Error(g18_reason_text($r));
    $st = site_db()->prepare('SELECT kind, ver, data FROM g18_vault WHERE user_id = ? ORDER BY kind'); $st->execute([(int)$u['id']]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $k = (string)$row['kind'];
        if (g18v_kind_ok($k) && g18v_reason($u, $k) === '') $o[$k] = ['ver' => (int)$row['ver'], 'data' => (string)$row['data']];
    }
    return $o;
}

/**
 * Ein anderer eigener Block (kürzester) – nur zur Prüfung im Browser, dass beim ersten Anlegen eines Bereichs dasselbe Tresor-Passwort
 * benutzt wird (und für dasselbe Salz). Nur Chiffretext der eigenen Person, nur mit offenem Tor UND nur aus Bereichen, deren eigenes Tor
 * (samt Einwilligung) gerade offen ist – ein Block einer Funktion ohne (Web-)Einwilligung verlässt den Server nie (Review E2).
 */
function g18v_probe(?array $u, string $exceptKind): string {
    if (g18_gate($u) !== '') return '';
    try {
        $st = site_db()->prepare('SELECT kind, data FROM g18_vault WHERE user_id = ? AND kind <> ?'); $st->execute([(int)$u['id'], $exceptKind]);
        $best = '';
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = (string)$r['data']; $k = (string)$r['kind'];
            if (g18v_kind_ok($k) && g18v_reason($u, $k) === '' && g18v_blob_problem($k, $d) === '' && ($best === '' || strlen($d) < strlen($best))) $best = $d;
        }
        return $best;
    } catch (Throwable $e) { return ''; }
}

/**
 * Block schreiben, nur wenn $base noch die aktuelle Version ist (0 = noch keiner). Rückgabe: ['ok' => true, 'ver' => neu] oder bei Konflikt
 * ['ok' => false, 'conflict' => true, 'ver' => aktuell, 'data' => aktueller Block]. Wirft G18Error (Tor, Form, Größe).
 */
function g18v_put(?array $u, string $kind, int $base, string $b64, string $device = G18_DEVICE_WEB): array {
    if (($r = g18v_reason($u, $kind)) !== '') throw new G18Error(g18_reason_text($r));
    if (($p = g18v_blob_problem($kind, $b64)) !== '') throw new G18Error($p);
    if ($base < 0) throw new G18Error('Ungültige Version.');
    $uid = (int)$u['id']; $db = site_db(); $now = g18_now(); $dev = g18v_device($device);
    $ok = false;
    try {
        if ($base === 0) {
            $db->prepare('INSERT INTO g18_vault (user_id, kind, ver, data, updated, device) VALUES (?, ?, 1, ?, ?, ?)')->execute([$uid, $kind, $b64, $now, $dev]);
            $ok = true;
        } else {
            $st = $db->prepare('UPDATE g18_vault SET data = ?, ver = ver + 1, updated = ?, device = ? WHERE user_id = ? AND kind = ? AND ver = ?');
            $st->execute([$b64, $now, $dev, $uid, $kind, $base]);
            $ok = $st->rowCount() === 1;
        }
    } catch (PDOException $e) { $ok = false; }   // Primärschlüssel: jemand anderes hat zuerst angelegt → Konflikt
    $row = g18v_row($uid, $kind);
    if (!$ok) return ['ok' => false, 'conflict' => true, 'ver' => $row['ver'] ?? 0, 'data' => $row['data'] ?? ''];
    return ['ok' => true, 'ver' => $row['ver'] ?? 1];
}

/** eigene Blöcke löschen (geht immer – auch bei Not-Aus/ohne Opt-in; nie während „Ansicht als Rolle“). [] = alle. → Anzahl */
function g18v_delete(?array $u, array $kinds = []): int {
    if (!$u || empty($u['id']) || !empty($u['preview'])) throw new G18Error(g18_reason_text(!$u || empty($u['id']) ? 'login' : 'vorschau'));
    $n = g18v_wipe((int)$u['id'], $kinds);
    if (!$kinds) g18v_lock_bump((int)$u['id']);   // ganzer Tresor weg → gespeicherte Schlüssel in allen Browsern verwerfen
    g18_log('Tresor gelöscht', $u, $kinds ? implode(',', $kinds) : 'alle');
    return $n;
}
/** ohne Prüfung (für Widerruf, Opt-out, daten18.php) – nur bekannte Bereiche, [] = alle */
function g18v_wipe(int $uid, array $kinds = []): int {
    if ($uid <= 0) return 0;
    $db = site_db();
    if (!$kinds) { $st = $db->prepare('DELETE FROM g18_vault WHERE user_id = ?'); $st->execute([$uid]); return $st->rowCount(); }
    $n = 0;
    foreach (array_unique($kinds) as $k) if (g18v_kind_ok((string)$k)) { $st = $db->prepare('DELETE FROM g18_vault WHERE user_id = ? AND kind = ?'); $st->execute([$uid, (string)$k]); $n += $st->rowCount(); }
    return $n;
}

/**
 * Konto gelöscht (me_delete, admin.php): ALLE Ghost18-Daten des Kontos weg – Tresor, Einwilligungen, Opt-in, E3-Tabellen (Review E2: vorher blieben sie
 * nach dem Löschen des Kontos liegen). Ohne Prüfung, nie werfend (fehlende Tabellen werden übergangen).
 */
function g18_delete_user(int $uid): void {
    if ($uid <= 0) return;
    foreach (['g18_vault', 'g18_consent', 'g18_optin'] as $t)
        try { site_db()->prepare('DELETE FROM ' . $t . ' WHERE user_id = ?')->execute([$uid]); } catch (Throwable $e) { error_log('ghost18: Löschen beim Konto-Löschen – ' . get_class($e)); }
    try { user_pref_delete($uid, 'g18_toys'); user_pref_delete($uid, 'g18_remote'); user_pref_delete($uid, 'g18_tlang'); } catch (Throwable $e) { error_log('ghost18: Löschen beim Konto-Löschen – ' . get_class($e)); }   // E4, E5
    try { g18r_end_all($uid, 'Konto gelöscht'); site_db()->prepare('DELETE FROM g18_remote_grant WHERE owner = ? OR partner = ?')->execute([$uid, $uid]); } catch (Throwable $e) { error_log('ghost18: Löschen beim Konto-Löschen – ' . get_class($e)); }   // E5
    g18s_wipe($uid);   // E3: Schlüssel, Freigaben (von und an), Abgleich-Kopie, Opt-ins, Feld-Freigabe
    try { require_once __DIR__ . '/gwfeed.php'; gwf_delete_user($uid); } catch (Throwable $e) { error_log('ghost18: Löschen beim Konto-Löschen – ' . get_class($e)); }
}

/** Export: nur Chiffretext (mit dem Tresor-Passwort verschlüsselt), nur mit offenem Tor. JSON-fähiges Array. */
function g18v_export(?array $u): array {
    if (($r = g18_gate($u)) !== '') throw new G18Error(g18_reason_text($r));
    $st = site_db()->prepare('SELECT kind, ver, updated, device, data FROM g18_vault WHERE user_id = ? ORDER BY kind'); $st->execute([(int)$u['id']]);
    $blocks = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) if (g18v_kind_ok((string)$row['kind']))
        $blocks[] = ['kind' => (string)$row['kind'], 'ver' => (int)$row['ver'], 'updated' => (int)$row['updated'], 'device' => (string)$row['device'], 'data' => (string)$row['data']];
    g18_log('Tresor exportiert', $u, (string)count($blocks));
    return ['kind' => 'ghostnode-g18-vault', 'v' => 1, 'format' => G18V_MAGIC, 'at' => gmdate('c', g18_now()), 'blocks' => $blocks];
}

// ---------------------------------------------------------------- Ansicht (nur nach bestandenem Tor; Inhalte füllt erst der Browser nach dem Entsperren)

/**
 * Felder je Bereich – Form der Einträge wie in der App (VRC Nexus: nsfwsafe.js Grenzen/Fantasien, safety.js Sperrliste, nsfwcare.js Vertrauen),
 * damit die App dieselben Blöcke lesen kann (E6). Feld: [Schlüssel, Art (text|area|select|uid|check|number|pairs), Bezeichnung, max, Auswahl/Teile, Pflicht].
 * items: Liste (je Eintrag id + at), settings: einzelne Werte (Schlüssel mit Punkt = verschachtelt).
 */
const G18V_LIMIT_CATS = ['Allgemein', 'Berührung', 'Sprache & Rollen', 'Spielzeug', 'Kleidung & Avatar', 'Öffentlichkeit', 'Intensität', 'Tabus'];
function g18v_schema(string $kind): array {
    $cats = array_combine(G18V_LIMIT_CATS, G18V_LIMIT_CATS);
    $S = [
        'limits' => ['max' => 200, 'idp' => 'l', 'add' => '+ Grenze', 'items' => [
            ['label', 'text', 'Grenze', 60, null, true], ['cat', 'select', 'Bereich', 0, $cats], ['level', 'select', 'Stufe', 0, ['yes' => 'Ja', 'maybe' => 'Vielleicht', 'no' => 'Nein']],
            ['note', 'text', 'Notiz', 200]],
            'settings' => [['safeword.word', 'text', 'Safeword', 40]]],
        'fantasy' => ['max' => 50, 'idp' => 'f', 'add' => '+ Fantasie', 'items' => [
            ['title', 'text', 'Titel', 60, null, true], ['place', 'text', 'Ort', 80], ['mood', 'text', 'Stimmung', 80],
            ['roles', 'pairs', 'Rollen', 4, [['name', 'Name', 40], ['desc', 'Beschreibung', 200]]], ['limits', 'area', 'Grenzen', 300], ['safeword', 'text', 'Safeword', 40]],
            'settings' => []],
        'block' => ['max' => 500, 'idp' => '', 'add' => '+ Person', 'items' => [
            ['id', 'uid', 'VRChat-ID (usr_…)', 41, null, true], ['name', 'text', 'Name', 60], ['note', 'text', 'Notiz', 200]],
            'settings' => []],
        'trust' => ['max' => 50, 'idp' => '', 'add' => '+ Person', 'items' => [
            ['id', 'uid', 'VRChat-ID (usr_…)', 41, null, true], ['name', 'text', 'Name', 40],
            ['level', 'select', 'Stufe', 0, ['partner' => 'Partner', 'trusted' => 'Vertraut', 'known' => 'Bekannt']], ['note', 'text', 'Notiz', 200],
            ['steer', 'check', 'Darf Spielzeug steuern', 0]],   // E5: Vorschlag auf der Seite Fernsteuerung (die Freigabe selbst gibt man dort bewusst)
            'settings' => [['aftercare.on', 'check', 'Aftercare-Erinnerung', 0], ['aftercare.delay_min', 'number', 'Minuten danach', 120], ['aftercare.after_safeword', 'check', 'Auch nach dem Safeword', 0]]],
        'toys' => ['max' => 100, 'idp' => 'p', 'add' => '+ Muster', 'items' => [
            ['name', 'text', 'Name', 40, null, true], ['code', 'area', 'Muster-Code', 2000, null, true], ['note', 'text', 'Notiz', 120]],
            'settings' => []],
        // E3 Sammlung: nur Links (https), keine Dateien – Beitreten/Tragen passiert dort, wo der Link hinführt
        'collection' => ['max' => 300, 'idp' => 'c', 'add' => '+ Eintrag', 'items' => [
            ['title', 'text', 'Titel', 80, null, true], ['type', 'select', 'Art', 0, ['avatar' => 'Avatar', 'welt' => 'Welt', 'outfit' => 'Outfit', 'gruppe' => 'Gruppe', 'sonst' => 'Sonstiges']],
            ['url', 'url', 'Link (https)', 300], ['note', 'text', 'Notiz', 200]],
            'settings' => []],
    ];
    return ($S[$kind] ?? []) + ['kind' => $kind, 'bytes' => G18V_KINDS[$kind][1] ?? 0];
}

/** Bereichs-Seite des Tresors (Grenzen, Fantasien, Sicherheit, Vertrauen & Fürsorge) – nur Gerüst, kein Inhalt */
function g18v_section_html(string $s, array $st, int $uid): string {
    [, $ic, $name, $kind0] = G18_SECTIONS[$s];
    $h = '<section class="panel sz-xl g18-hero" aria-labelledby="g18vt"><h2 id="g18vt"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> ' . e($name) . '</h2>'
        . '<div class="g18-intro">' . g18_text_html('vault_intro', $st) . '</div></section>';
    foreach (g18v_kinds_of($s) as $kind) $h .= g18v_card_html($kind, $st);
    if ($s === 'sicherheit') $h .= g18v_manage_html($st, $uid);
    if ($kind0 === 'feature')
        $h .= '<section class="panel sz-xl" aria-label="Einwilligung"><form method="post" action="g18.php" class="g18-form g18-row"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e($s) . '">'
            . '<button type="submit" class="btn btn-sm">Einwilligung widerrufen</button><span class="g18-small">Widerrufen löscht auch die Tresor-Daten dieser Funktion.</span></form></section>';
    return $h;
}

/** eine Tresor-Karte (Entsperren, Einträge, Speichern) – nur Gerüst, der Inhalt entsteht im Browser */
function g18v_card_html(string $kind, array $st): string {
    $id = 'g18v-' . $kind;
    return '<section class="panel sz-xl g18v" id="' . $id . '" data-g18v-kind="' . e($kind) . '" data-g18v-schema="' . e((string)json_encode(g18v_schema($kind), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '" aria-labelledby="' . $id . '-h">'
        . '<h3 id="' . $id . '-h"><span>Tresor</span></h3><p>' . g18_text_html('vault_' . $kind, $st) . '</p>'
        . '<noscript><p class="g18-msg g18-warn">Der Tresor braucht JavaScript – entschlüsselt wird nur in deinem Browser.</p></noscript>'
        . '<form class="g18-form g18v-lock" data-g18v-lock autocomplete="off"><div class="g18-row">'
        . '<label>Tresor-Passwort <input type="password" name="pw" autocomplete="current-password" required minlength="1" maxlength="200"></label>'
        . '<label class="g18v-new" hidden>Passwort wiederholen <input type="password" name="pw2" autocomplete="new-password" maxlength="200"></label>'
        . '<button type="submit" class="btn btn-gold">Entsperren</button></div>'
        . '<p class="g18-small">Empfehlung: dasselbe Passwort wie für den Abgleich in VRC Nexus – dann lesen App und Webseite dieselben Daten.</p>'
        . '<p class="g18-small g18v-new" hidden>Neuer Tresor: mindestens 10 Zeichen. Das Passwort wird nirgends gespeichert.</p>'
        . '<progress class="g18v-prog" max="1" value="0" hidden></progress>'
        . '<div class="g18v-foreign" hidden><p class="g18-msg g18-warn">Dieser Bereich ist noch mit einem anderen Passwort verschlüsselt. Gib es oben ein – der Bereich wird dann mit deinem Tresor-Schlüssel neu verschlüsselt (nichts wird gelöscht).</p>'
        . '<button type="button" class="btn btn-sm" data-g18v="drop">Nur diesen Bereich löschen</button></div></form>'
        . '<div class="g18v-edit" hidden><div class="g18v-settings"></div><ul class="g18-list g18v-items"></ul>'
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18v="add">Hinzufügen</button>'
        . '<button type="button" class="btn btn-sm btn-gold" data-g18v="save">Verschlüsselt speichern</button>'
        . '<button type="button" class="btn btn-sm" data-g18v="lock">Jetzt sperren</button></div></div>'
        . '<p class="g18-small g18v-status" role="status" aria-live="polite"></p></section>';
}

/**
 * Tresor-Leiste (jede Seite hinter dem Tor): Zustand (gesperrt / offen bis … / dauerhaft offen), „🔒 Jetzt sperren“ und – wo entsperrt werden kann
 * ($unlock) – die Wahl der Offen-Dauer. „Dauerhaft offen (dieses Gerät)“ nur mit dem Recht G18V_PERM_DAUER (der Browser prüft das Flag aus
 * data-g18v-cfg bei jedem Aufruf und alle 30 s erneut über act=ping). Texte stehen im DOM (Übersetzung), das Skript schaltet nur sichtbar/unsichtbar.
 */
function g18v_bar_html(?array $u, bool $unlock): string {
    $dauer = g18v_dauer_allowed($u);
    $h = '<section class="panel sz-xl g18v-bar" data-g18v-bar data-g18v-cfg="' . g18v_cfg_attr($u) . '" aria-labelledby="g18vb"><div class="g18-row">'
        . '<h2 id="g18vb" class="g18v-bar-h">🔐 <span>Tresor</span></h2>'
        . '<p class="g18v-bar-state" role="status" aria-live="polite">'
        . '<span data-g18v-state="locked">🔒 <span>Gesperrt</span></span>'
        . '<span data-g18v-state="open" hidden>🔓 <span>Offen bis</span> <time data-g18v-until></time></span>'
        . '<span data-g18v-state="dauer" hidden>🔓 <span>Dauerhaft offen (dieses Gerät)</span></span></p>';
    if ($unlock) {
        $h .= '<fieldset class="g18v-mode"><legend>Nach dem Entsperren offen lassen</legend>'
            . '<label class="g18-check"><input type="radio" name="g18v_mode" value="2h" checked> <span>2 Stunden</span></label>'
            . ($dauer ? '<label class="g18-check"><input type="radio" name="g18v_mode" value="dauer"> <span>Dauerhaft offen (dieses Gerät)</span></label>' : '')
            . '</fieldset>';
    }
    return $h . '<button type="button" class="btn btn-sm" data-g18v-lockall>Jetzt sperren</button></div>'
        . '<p class="g18-small">Ein Passwort öffnet alle Bereiche. Not-Aus, Ein-Klick-Privat, Abmelden, Ausschalten und „Jetzt sperren“ sperren sofort.</p></section>';
}

/** Tresor verwalten: Stand je Bereich (ohne Inhalt), verschlüsselter Export, alles löschen */
function g18v_manage_html(array $st, int $uid): string {
    $meta = g18v_meta($uid);
    $h = '<section class="panel sz-xl" aria-labelledby="g18vm"><h3 id="g18vm">🗄 <span>Tresor verwalten</span></h3><p>' . g18_text_html('vault_manage', $st) . '</p>';
    if (!$meta) $h .= '<p class="g18-small">Noch nichts im Tresor gespeichert.</p>';
    else {
        $h .= '<table class="g18-table"><thead><tr><th>Bereich</th><th>Version</th><th>Größe</th><th>Geändert</th></tr></thead><tbody>';
        foreach ($meta as $k => $m) $h .= '<tr><td>' . e(G18_SECTIONS[G18V_KINDS[$k][0]][2]) . '</td><td>' . (int)$m['ver'] . '</td><td>' . e(number_format($m['bytes'] / 1024, 1, ',', '.')) . ' KB</td><td>' . e(date('d.m.Y H:i', $m['updated'])) . '</td></tr>';
        $h .= '</tbody></table>';
    }
    return $h . '<div class="g18-row"><form method="post" action="g18api.php" class="g18-inline"><input type="hidden" name="act" value="g18v_export"><button type="submit" class="btn btn-sm">Verschlüsselt exportieren</button></form></div>'
        . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18v_wipe"><input type="hidden" name="s" value="sicherheit">'
        . '<div class="g18-row"><label class="g18-check"><input type="checkbox" name="sure" value="1" required> <span>Ganzen Tresor unwiderruflich löschen</span></label>'
        . '<label>„LÖSCHEN“ eintippen <input type="text" name="confirm" autocomplete="off" required maxlength="20"></label>'
        . '<button type="submit" class="btn btn-sm g18-panic">Tresor löschen</button></div></form></section>';
}
