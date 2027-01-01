<?php
/**
 * 9.4 🔞 18+-Zentrale auf der Webseite (Gegenstück zu backend/nsfwhub.js in VRC Nexus):
 *  • Ein-Klick-Privat: Konto-Schalter „privat“ (Einstellung nx_priv_<vrc_id>, kein Schema-Umbau). Solange er an ist, gilt das Konto
 *    auf der Webseite als nicht 18+-freigegeben (nx_nsfw_allowed → false: Galerie, Nexus Web 18+, Toy-Relay, Partner-Abfragen),
 *    und die Apps übernehmen ihn (nx_public → „private“). Ein: von App, Uhr, Handy oder hier; aus: nur bewusst je Gerät/hier.
 *  • Export aller 18+-Daten eines Kontos als verschlüsselte Datei – gleiches Format wie die App („GN18“, PBKDF2-SHA256 200 000 +
 *    AES-256-GCM, Kopf als AAD); das Passwort wird nie gespeichert.
 *  • Löschen aller 18+-Daten (nur angemeldet + CSRF + Bestätigung, daten18.php). Altersstatus („Verified 18+“) bleibt – den verwaltet
 *    die Person auf me.php#age; NSFW wird ausgeschaltet. Die tägliche Server-Sicherung überschreibt sich nach 14 Tagen.
 *  • Community-Regeln 18+ an einem Ort (regeln18.php, nur Verified 18+).
 * Die Grenzen selbst liegen NICHT auf dem Server: sie werden Ende-zu-Ende verschlüsselt zwischen den Apps abgeglichen und dort
 * erzwungen (die Webseite sieht nur Chiffretext). Läuft mit SQLite und MySQL/MariaDB.
 */
require_once __DIR__ . '/nexusacct.php';

const A94_MAGIC = 'GN18';
const A94_VER = 1;
const A94_ITER = 200000;

// ---------- Ein-Klick-Privat ----------
/**
 * Formular-Aktion „Ein-Klick-Privat an“ (daten18.php, Knopf in g18.php) – eigener Name, steht in TWOFA_NO2FA_FREE: geht auch aus einer
 * Anmeldung ohne 2FA, weil sie nur den Schutz erhöht (nur das EIGENE verbundene Konto, keine Daten-Ausgabe). „Privat aus“ braucht weiter 2FA.
 */
const A94_PRIVATE_ON_ACT = 'a94_private_on';
function a94_private(string $vid): bool { return nx_private_on($vid); }
function a94_private_set(string $vid, bool $on, string $by): void {
    $vid = strtolower($vid);
    if (!nx_cid_ok($vid)) throw new NxError('Ungültige VRChat-User-ID.');
    set_setting('nx_priv_' . $vid, $on ? json_encode(['on' => 1, 'at' => time(), 'by' => mb_substr($by, 0, 30)]) : '');
    if ($on) a94_g18_lock_vid($vid);   // Ghost18-Tresor: gespeicherte Schlüssel in allen Browsern verwerfen (auch wenn Privat über die App kam)
    if (function_exists('nw_log')) nw_log($vid, $on ? '18+: Ein-Klick-Privat an' : '18+: Privat aus', $vid, $by);
}
/**
 * Ein-Klick-Privat für eine Person (GhostID-Konto) – an bzw. aus an JEDER eigenen Kennung (acc18_linked_vids) samt gn_<Konto>. Der Eintrag an
 * gn_<Konto> gehört nur diesem Konto: Er bleibt, wenn die VRChat-Verbindung der Webseite abläuft oder getrennt wird, und niemand sonst kann ihn
 * lösen – beendet ein anderes Konto mit derselben (geteilten/alten) VRChat-ID seinen Privat-Modus, bleibt diese Person hier privat. Beenden
 * kann sie ihn immer selbst (keine fremde Kennung nötig). $extra = Kennung des App-Geräts.
 */
function a94_private_person(int $uid, bool $on, string $by, string $extra = ''): void {
    require_once __DIR__ . '/age18acc.php';
    if ($uid <= 0 && $extra === '') throw new NxError('Nicht angemeldet.');
    $ids = $uid > 0 ? array_filter(acc18_linked_vids($uid), 'nx_cid_ok') : [];   // gn_<Konto> steht an erster Stelle
    if ($extra !== '') $ids[] = strtolower($extra);
    foreach (array_unique($ids) as $id) a94_private_set($id, $on, $by);
    if ($on) a94_g18_lock($uid);   // auch ohne jede VRChat-Verbindung
}

/**
 * Ghost18-Tresor (inc/modules/ghost18vault.php): Sperr-Zähler je Webseiten-Konto. Der Browser hält den Tresor-Schlüssel (nicht exportierbar) bis zu
 * 2 Stunden bzw. „dauerhaft“ – gebunden an diesen Zähler. Neuer Zufallswert = jeder gespeicherte Schlüssel dieses Kontos passt nicht mehr und wird
 * beim nächsten Aufruf bzw. der nächsten Abfrage (≤ 30 s) verworfen. Hier (und nicht im Tresor-Modul), damit Ein-Klick-Privat und „alles löschen“
 * ihn ohne das ganze Ghost18-Modul auslösen. Nie werfend.
 */
const A94_G18_EPOCH = 'g18_vault_epoch';   // Präfix g18_: bleibt aus dem allgemeinen Datenexport (me.php) – 18+-Trennung
function a94_g18_lock(int $uid): void {
    if ($uid <= 0) return;
    try { user_pref_set($uid, A94_G18_EPOCH, bin2hex(random_bytes(8))); } catch (Throwable $e) { error_log('ghost18: Tresor-Sperre nicht gesetzt – ' . get_class($e)); }
}
/** dasselbe für alle Webseiten-Konten, die mit dieser VRChat-ID verbunden sind (Ein-Klick-Privat gilt je VRChat-Konto) */
function a94_g18_lock_vid(string $vid): void {
    try {
        if (!function_exists('vrc_db') || !nx_uid_ok(strtolower($vid))) return;
        $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE LOWER(vrc_id) = ?'); $st->execute([strtolower($vid)]);
        $uids = $st->fetchAll(PDO::FETCH_COLUMN);
        $st = nx_db()->prepare('SELECT DISTINCT gn_uid FROM nexus_devices WHERE LOWER(vrc_id) = ? AND gn_uid > 0'); $st->execute([strtolower($vid)]);   // nur über die App verbunden
        foreach (array_unique(array_merge($uids, $st->fetchAll(PDO::FETCH_COLUMN))) as $uid) a94_g18_lock((int)$uid);
    } catch (Throwable $e) { error_log('ghost18: Tresor-Sperre (Privat) nicht gesetzt – ' . get_class($e)); }
}

// ---------- Verschlüsselte Export-Datei (Format wie die App) ----------
function a94_seal(array $obj, string $pass): string {
    if (mb_strlen($pass) < 10) throw new NxError('Das Export-Passwort braucht mindestens 10 Zeichen.');
    $salt = random_bytes(16); $iv = random_bytes(12);
    $key = hash_pbkdf2('sha256', $pass, $salt, A94_ITER, 32, true);
    $head = A94_MAGIC . chr(A94_VER) . $salt;
    $tag = '';
    $ct = openssl_encrypt((string)json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $head, 16);
    if ($ct === false) throw new NxError('Verschlüsseln fehlgeschlagen.');
    return $head . $iv . $tag . $ct;
}
function a94_open(string $bin, string $pass): array {
    if (strlen($bin) < 49 || substr($bin, 0, 4) !== A94_MAGIC || ord($bin[4]) !== A94_VER) throw new NxError('Keine 18+-Export-Datei.');
    $head = substr($bin, 0, 21);
    $key = hash_pbkdf2('sha256', $pass, substr($bin, 5, 16), A94_ITER, 32, true);
    $pt = openssl_decrypt(substr($bin, 49), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bin, 21, 12), substr($bin, 33, 16), $head);
    $j = $pt === false ? null : json_decode($pt, true);
    if (!is_array($j)) throw new NxError('Falsches Passwort oder beschädigte Datei.');
    return $j;
}

// ---------- 18+-Daten eines Kontos ----------
/** alle Abfragen [Bereich => [SQL zum Lesen, SQL zum Löschen, Parameter]] – nur Daten, die zu dieser Person gehören */
function a94_sources(string $vid): array {
    $v = strtolower($vid);
    return [
        'toy_links'        => ['SELECT * FROM toy_links WHERE owner = ? OR partner = ?', 'DELETE FROM toy_links WHERE owner = ? OR partner = ?', [$v, $v]],
        'toy_log'          => ['SELECT * FROM toy_log WHERE owner = ? OR actor = ?', 'DELETE FROM toy_log WHERE owner = ? OR actor = ?', [$v, $v]],
        'toy_rate'         => ['SELECT * FROM toy_rate WHERE vrc_id = ?', 'DELETE FROM toy_rate WHERE vrc_id = ?', [$v]],
        'adult_couples'    => ['SELECT * FROM adult_couples WHERE a = ? OR b = ?', 'DELETE FROM adult_couples WHERE a = ? OR b = ?', [$v, $v]],
        'adult_tpl_votes'  => ['SELECT * FROM adult_tpl_votes WHERE vrc_id = ? OR tpl_id IN (SELECT id FROM adult_templates WHERE author = ?)', 'DELETE FROM adult_tpl_votes WHERE vrc_id = ? OR tpl_id IN (SELECT id FROM adult_templates WHERE author = ?)', [$v, $v]],
        'adult_templates'  => ['SELECT * FROM adult_templates WHERE author = ?', 'DELETE FROM adult_templates WHERE author = ?', [$v]],
        'adult_tpl_reports' => ['SELECT tpl_id, reason, note, created, resolved, outcome FROM adult_tpl_reports WHERE vrc_id = ?', 'DELETE FROM adult_tpl_reports WHERE vrc_id = ?', [$v]],   // 9.9: eigene Meldungen (Meldungen ÜBER eigene Vorlagen bleiben als Beleg, ohne Personenbezug)
        'adult_req_limits' => ['SELECT * FROM adult_req_limits WHERE req_id IN (SELECT id FROM comm_requests WHERE from_id = ? OR to_id = ?)', 'DELETE FROM adult_req_limits WHERE req_id IN (SELECT id FROM comm_requests WHERE from_id = ? OR to_id = ?)', [$v, $v]],
        'adult_clubs'      => ['SELECT m.* FROM club_members m WHERE m.vrc_id = ? AND m.club_id IN (SELECT id FROM clubs WHERE adult = 1)', 'DELETE FROM club_members WHERE vrc_id = ? AND club_id IN (SELECT id FROM clubs WHERE adult = 1)', [$v]],
    ];
}
/** Ghost18 am Webseiten-Konto (Migrationen 20/22/23/24): [Bereich => [SQL lesen, SQL löschen]] – Parameter: user_id (für jedes „?“). Tresor/Freigaben = nur Chiffretext. */
function a94_g18_sources(): array {
    return [
        'g18_vault'   => ['SELECT kind, ver, updated, device, data FROM g18_vault WHERE user_id = ? ORDER BY kind', 'DELETE FROM g18_vault WHERE user_id = ?'],
        'g18_consent' => ['SELECT feature, device, at FROM g18_consent WHERE user_id = ? ORDER BY feature', 'DELETE FROM g18_consent WHERE user_id = ?'],
        'g18_optin'   => ['SELECT adult_ok, on_at, updated FROM g18_optin WHERE user_id = ?', 'DELETE FROM g18_optin WHERE user_id = ?'],
        'g18_toys'    => ["SELECT pkey, value FROM user_kv WHERE user_id = ? AND pkey = 'g18_toys'", "DELETE FROM user_kv WHERE user_id = ? AND pkey = 'g18_toys'"],   // E4: Brücke + Höchststärke
        // E3 (Migration 23): Schlüssel (nur öffentlich), eigene Freigaben (Chiffretext; Löschen auch die an mich), Abgleich-Kopie, Opt-ins, Feld-Freigabe
        'g18_keys'        => ['SELECT pub, fp, updated FROM g18_keys WHERE user_id = ?', 'DELETE FROM g18_keys WHERE user_id = ?'],
        'g18_share'       => ['SELECT peer, kind, data, updated FROM g18_share WHERE owner = ? ORDER BY peer, kind', 'DELETE FROM g18_share WHERE owner = ? OR peer = ?'],
        'g18_kink_match'  => ['SELECT kink, level, role, updated FROM g18_kink_match WHERE user_id = ? ORDER BY kink', 'DELETE FROM g18_kink_match WHERE user_id = ?'],
        'g18_match_optin' => ['SELECT b, at FROM g18_match_optin WHERE a = ? ORDER BY b', 'DELETE FROM g18_match_optin WHERE a = ? OR b = ?'],
        'g18_profile_show' => ['SELECT fields, updated FROM g18_profile_show WHERE user_id = ?', 'DELETE FROM g18_profile_show WHERE user_id = ?'],
        'g18_remote'  => ["SELECT pkey, value FROM user_kv WHERE user_id = ? AND pkey = 'g18_remote'", "DELETE FROM user_kv WHERE user_id = ? AND pkey = 'g18_remote'"],   // E5: eigene Fern-Höchststärke
        'g18_tlang'   => ["SELECT pkey, value FROM user_kv WHERE user_id = ? AND pkey = 'g18_tlang'", "DELETE FROM user_kv WHERE user_id = ? AND pkey = 'g18_tlang'"],   // gewählte Textfassung („de Sexuel“)
        'g18_remote_grant' => ['SELECT id, owner, partner, basis, cap, status, created, expires, accepted, kid, ended FROM g18_remote_grant WHERE owner = ? OR partner = ? ORDER BY created', 'DELETE FROM g18_remote_grant WHERE owner = ? OR partner = ?'],   // E5: Freigaben (beide Rollen, ohne Schlüssel)
        'g18_remote_tok' => ['SELECT created, expires FROM g18_remote_tok WHERE user_id = ?', 'DELETE FROM g18_remote_tok WHERE user_id = ?'],   // E5: Live-Anmeldungen (nur Zeiten)
        'mwh_items' => ['SELECT status, created FROM mwh_items WHERE user_id = ? AND nsfw = 1 ORDER BY id', 'DELETE FROM mwh_items WHERE user_id = ? AND nsfw = 1'],   // GhostMedia-Webhooks: 18+-Teil (nie Adressen)
        'mwh_jobs'  => ['SELECT nachricht, status, created FROM mwh_jobs WHERE user_id = ? AND nsfw = 1 ORDER BY id', 'DELETE FROM mwh_jobs WHERE user_id = ? AND nsfw = 1'],
        'mwh_hooks' => ["SELECT name, absender, aktiv, ende, channel_id, guild_id, created, used FROM mwh_hooks WHERE user_id = ? AND bereich = 'nsfw' ORDER BY pos, id", "DELETE FROM mwh_hooks WHERE user_id = ? AND bereich = 'nsfw'"],
        'mwh_log'   => ['SELECT hook_name, bilder, ok, hinweis, at FROM mwh_log WHERE user_id = ? AND nsfw = 1 ORDER BY id', 'DELETE FROM mwh_log WHERE user_id = ? AND nsfw = 1'],
        'medien_ablage' => ["SELECT quelle, post_id, url, name, ordner, status, fehler, bytes, created, done FROM medien_ablage WHERE user_id = ? AND modus = 'nsfw' ORDER BY id", "DELETE FROM medien_ablage WHERE user_id = ? AND modus = 'nsfw'"],   // Medien-Ablage (nur Besitzerin): Aufträge ohne Belege
    ];
}
function a94_schema(): void {
    try { require_once __DIR__ . '/clubs.php'; if (function_exists('cl_db')) cl_db(); } catch (Throwable $e) { /* Clubs nicht eingerichtet */ }
}
/** Website-Einstellungen (Galerie) der GhostID */
function a94_site_keys(int $uid): array { return $uid > 0 ? ['nsfw_favs_' . $uid, 'nsfw_saved_' . $uid, 'nsfw_sfav_' . $uid, 'nsfw_age_' . $uid] : []; }

function a94_collect(int $uid, string $vid): array {
    a94_schema();
    $out = ['kind' => 'ghostnode-18plus', 'v' => 1, 'at' => date('c'), 'vrc_id' => strtolower($vid), 'data' => []];
    if ($vid !== '' && nx_uid_ok(strtolower($vid))) {
        $acc = nx_account(strtolower($vid));
        if ($acc) $out['data']['account'] = ['nsfw_on' => (bool)$acc['nsfw_on'], 'verified18' => nx_verified18($acc), 'private' => a94_private($vid)];
        foreach (a94_sources($vid) as $k => [$sel, , $p]) {
            try { $st = nx_db()->prepare($sel); $st->execute($p); $rows = $st->fetchAll(PDO::FETCH_ASSOC); if ($rows) $out['data'][$k] = $rows; }
            catch (Throwable $e) { /* Tabelle gibt es hier nicht */ }
        }
    }
    foreach (a94_site_keys($uid) as $k) { $v = (string)setting($k, ''); if ($v !== '') { $j = json_decode($v, true); $out['data'][preg_replace('/_\d+$/', '', $k)] = $j ?? $v; } }
    foreach (a94_g18_sources() as $k => [$sel]) {   // Ghost18 (Webseiten-Konto): Opt-in, Einwilligungen, Tresor – der Tresor nur als Chiffretext
        try { $st = site_db()->prepare($sel); $st->execute(array_fill(0, substr_count($sel, '?'), $uid)); $rows = $st->fetchAll(PDO::FETCH_ASSOC); if ($rows) $out['data'][$k] = $rows; } catch (Throwable $e) { /* Tabelle fehlt */ }
    }
    $out['areas'] = array_keys($out['data']);
    return $out;
}
/** Anzahl Einträge je Bereich (für die Übersicht, ohne Inhalte) */
function a94_counts(int $uid, string $vid): array {
    $c = [];
    foreach (a94_collect($uid, $vid)['data'] as $k => $v) {
        if ($k === 'nsfw_sfav' && is_array($v)) { if ($n = count((array)($v['s'] ?? [])) + count((array)($v['t'] ?? []))) $c[$k] = $n; }
        else $c[$k] = is_array($v) && array_is_list($v) ? count($v) : 1;
    }
    return $c;
}
/**
 * Neutraler Hinweis für „Mein Bereich“ (sonst ''): Weg zu daten18.php, wenn die 18+-Seiten für dieses Konto gerade zu sind – Ein-Klick-Privat
 * beenden bzw. vorhandene eigene Daten exportieren/löschen (geht immer, auch nach Ablauf der Altersprüfung). Wer nichts davon hat, sieht nichts.
 */
function a94_me_hint(?array $u): string {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return '';
    $uid = (int)$u['id'];
    try {
        require_once __DIR__ . '/age18acc.php'; require_once __DIR__ . '/auszeit18.php';
        if (acc18_private($uid)) return '<div class="me-card" id="privat-an">Dein Privat-Modus ist an. <a href="' . (az18_blocked($uid) ? 'auszeit18.php?next=daten18.php' : 'daten18.php') . '">Ansehen oder beenden</a></div>';
        if (az18_blocked($uid) || v18_allowed($u)) return '';   // Auszeit: eigener Hinweis; offen: Links stehen in den Seiten selbst
        // nur wer selbst schon einmal geprüft war – Einträge, die andere über jemanden angelegt haben, lösen den Hinweis nie aus
        $a = acc18_nexus($uid);
        if (!v18_valid_uid($uid) && !acc18_row($uid) && (string)($a['age_old'] ?? '') === '' && !preg_match('/^(18\\+|manuell|abgelaufen|entzogen)/u', (string)($a['age_status'] ?? ''))) return '';
        $va = vrc_account($uid); $n = a94_counts($uid, strtolower((string)($va['vrc_id'] ?? '')));
        unset($n['account']); $n = array_filter($n);   // leere Listen zählen nicht
        return $n ? '<div class="me-card" id="eigene-daten">Von dir sind noch private Daten gespeichert. <a href="daten18.php">Ansehen, exportieren oder löschen</a></div>' : '';
    } catch (Throwable $e) { error_log('adult94: Hinweis – ' . get_class($e)); return ''; }
}
/** alles 18+ dieses Kontos löschen → Anzahl gelöschter Einträge je Bereich */
function a94_delete(int $uid, string $vid, string $by = 'web'): array {
    a94_schema();
    $n = [];
    $vid = strtolower($vid);
    if ($vid !== '' && nx_uid_ok($vid)) {
        try { if (function_exists('ad99_before_account_delete')) ad99_before_account_delete($vid); } catch (Throwable $e) { /* Vorlagen nicht eingerichtet */ }   // 9.9: Sperr-Hash vor dem Löschen
        foreach (a94_sources($vid) as $k => [, $del, $p]) {
            try { $st = nx_db()->prepare($del); $st->execute($p); $n[$k] = $st->rowCount(); } catch (Throwable $e) { /* Tabelle gibt es hier nicht */ }
        }
        try { nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vid]); } catch (Throwable $e) { /* kein Konto */ }
        set_setting('nx_priv_' . $vid, '');   // NSFW ist hier eben ausgeschaltet; der Eintrag an gn_<Konto> bleibt, bis die Person ihn selbst beendet
        if (function_exists('nw_log')) nw_log($vid, '18+: alle 18+-Daten gelöscht', $vid, $by);
    }
    if ($uid > 0) try { site_db()->prepare('UPDATE age_manual_acc SET nsfw_on = 0 WHERE user_id = ?')->execute([$uid]); } catch (Throwable $e) { error_log('adult94: Konto-Schalter – ' . get_class($e)); }   // NSFW-Schalter der Konto-Freigabe
    foreach (a94_site_keys($uid) as $k) if ((string)setting($k, '') !== '') { set_setting($k, ''); $n[$k] = 1; }
    if ($uid > 0) try { require_once __DIR__ . '/gwfeed.php'; gwf_share_wipe($uid); /* nicht in $n: die Schlüssel landen mit Namen im Protokoll */ } catch (Throwable $e) { error_log('adult94: Freigaben – ' . get_class($e)); }
    a94_g18_lock($uid);   // Ghost18-Tresor: gespeicherte Schlüssel in allen Browsern verwerfen
    if ($uid > 0 && function_exists('g18r_end_all')) g18r_end_all($uid, 'Daten gelöscht');   // E5: Gegenseiten sofort stoppen, Live-Verbindungen zu (vor dem Löschen der Zeilen)
    if ($uid > 0 && $uid === roles_owner_id()) { try { require_once __DIR__ . '/medien_ablage.php'; ma_folder_forget(true); } catch (Throwable $e) { error_log('a94_delete ordner: ' . $e->getMessage()); } }   // Merkzettel der Ordnernamen
    if ($uid > 0) foreach (a94_g18_sources() as $k => [, $del]) {
        try { $st = site_db()->prepare($del); $st->execute(array_fill(0, substr_count($del, '?'), $uid)); $n[$k] = $st->rowCount(); } catch (Throwable $e) { /* Tabelle fehlt */ }
    }
    return array_filter($n);
}

// ---------- Regeln ----------
/** Community-Regeln 18+ (eine Stelle für App, Bot und Webseite) */
function a94_rules(): array {
    return [
        ['🔞', 'Nur Erwachsene', 'Der 18+-Bereich ist nur für Personen mit „Verified 18+“ (VRChat-Altersverifizierung, auf dem eigenen GhostNode-Profil bestätigt). Keine Ausnahmen, keine geteilten Konten.'],
        ['🤝', 'Einverständnis zuerst', 'Frag vorher, frag nach, respektiere ein Nein. Einverständnis gilt für genau diese Situation und kann jederzeit zurückgenommen werden – auch mitten in einer Szene.'],
        ['🚦', 'Grenzen & Ampel', 'Grenzen werden vorher abgesprochen und nie „ausgetestet“. Grün = weiter · Gelb = langsamer · Rot = sofort Stopp. Ein Safeword beendet alles, ohne Diskussion.'],
        ['🎮', 'Fernsteuerung & Spielzeug', 'Steuere nur, wer dich ausdrücklich auf die Freigabeliste gesetzt hat. Die Grenzen der anderen Person gelten immer; Stopp und Panik gehen vor.'],
        ['🕶', 'Privatsphäre', 'Keine Aufnahmen, Screenshots oder Weitergabe ohne Zustimmung aller Beteiligten. Teile keine echten Namen, Adressen oder Kontaktdaten anderer.'],
        ['🚫', 'Absolut verboten', 'Jede Darstellung oder Andeutung Minderjähriger (auch „junge“ Avatare in sexuellem Zusammenhang), Druck, Erpressung, Belästigung, Hassrede, Gewalt ohne ausdrückliches Einverständnis, illegale Inhalte.'],
        ['🧭', 'Öffentliche Orte', '18+ bleibt in 18+-Instanzen, 18+-Clubs und 18+-Kanälen. In öffentlichen Welten, normalen Kanälen und auf Streams: nichts Explizites, auch nicht in der Chatbox.'],
        ['🛡', 'Melden & Hilfe', 'Melde Verstöße über „Melden“ in Nexus Web, im Discord (Ticket) oder in der App (Sicherheit → Melden). Im Notfall: Panik-Knopf – alles 18+ ist sofort aus.'],
        ['⚖', 'Folgen', 'Verstöße führen je nach Schwere zu Verwarnung, Ausschluss aus 18+-Bereichen, Sperre des Nexus-Kontos und – bei Straftaten – zur Meldung an die zuständigen Stellen.'],
    ];
}
