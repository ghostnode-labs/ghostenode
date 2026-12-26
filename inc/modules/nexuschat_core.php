<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Nexus-Privat-Chat: der gemeinsame Kern des Briefkastens. Zwei Hüllen rufen ch_action():
 *   nexuschat.php  – die App (Konto-Token, nx_auth); Anfragen und Antworten sind unverändert.
 *   gchatapi.php   – der Browser (GhostCommunity, Sitzung; Regeln in inc/modules/gcchat.php).
 * $acc = Konto-Zeile; im Browser zusätzlich '_web' => ['uid' => Konto-Nummer, 'preview' => bool, 'linked' => bool, 'fresh' => bool].
 *
 * Regeln für Clients, die einen Sendezähler führen (Browser immer; App freiwillig):
 *   send     seq (Ganzzahl ab 1) muss größer sein als alles bisher Angenommene; Lücken sind erlaubt. KEINE Antwort (oder 5xx/429) → genau dieselbe
 *            Anfrage noch einmal, gleiche seq, gleiche msgs, vorher nichts anderes: war sie schon angenommen, kommt {ok, again: true} ohne zweite
 *            Zustellung – auch wenn beide gleichzeitig ankommen. Nach einer eindeutigen Fehlerantwort gilt für die nächste Sendung eine neue Nummer.
 *            409 „rueckgespult“ {seq} = kleinere Nummer oder dieselbe mit anderem Inhalt (alter oder kopierter Stand): nichts zugestellt.
 *            Sitzungen verwerfen und neu verschlüsseln; weiter geht es mit neuer Instanz-Kennung + publish reset oder mit einer Nummer über seq.
 *            Sendungen, die NUR flüchtige Einträge (eph) enthalten, brauchen keine seq und verbrauchen keine.
 *            Browser: {ok, miss: [Geräte, die es nicht (mehr) gibt]}; Body über CH_BODY_MAX Zeichen → 400 „long“, nichts zugestellt.
 *   publish  reset (neue Instanz-Kennung) löscht die alten Einmal-Schlüssel und stellt den Zähler auf 0 → weiter ab 1. Dieselbe Anfrage darf beliebig
 *            wiederholt werden: mit schon gespeicherter Instanz-Kennung wird nichts mehr zurückgesetzt. opk.id steigt immer: Nummern, die der Server
 *            schon einmal hatte, nimmt er vom Browser nicht wieder an (sonst bekämen zwei Personen denselben Einmal-Schlüssel).
 * Entfernte Geräte (chat_dev_gone): Browser immer; App-Geräte nur, wenn die App mit publish gone = 1 meldet, dass sie 410 „removed“ versteht.
 * Der Server sieht nie Klartext, private Schlüssel oder Passwörter.
 */
require_once __DIR__ . '/nexusacct.php';
require_once __DIR__ . '/chatwait.php';
require_once __DIR__ . '/chatevents.php';

/** Fehler mit eigenem HTTP-Status, maschinenlesbarem Code und Zusatzfeldern */
class CcError extends NxError {
    public int $status; public string $key; public array $extra;
    public function __construct(int $status, string $message, string $key = '', array $extra = []) { parent::__construct($message); $this->status = $status; $this->key = $key; $this->extra = $extra; }
}

function ch_db(): PDO { return db_get('vrchat'); }
function ch_key(string $b64): string { $r = base64_decode($b64, true); if ($r === false || strlen($r) !== 32) throw new NxError('Schlüssel ungültig.'); return $r; }
/** öffentlicher X25519-Schlüssel: Punkte kleiner Ordnung (z. B. lauter Nullen) ergeben immer dasselbe Geheimnis – libsodium lehnt sie ab.
 *  Ein echt erzeugter Schlüssel ist nie so einer; wer damit scheitert, bräche nur beim Absender die Verschlüsselung. */
function ch_x25519(string $b64): string {
    $r = ch_key($b64);
    try { sodium_crypto_scalarmult(random_bytes(32), $r); } catch (SodiumException $e) { throw new NxError('Schlüssel ungültig.'); }
    return $r;
}
const CH_SHARED_TTL = 86400;      // „geteiltes Gerät“ im Browser: nach 24 h weg
const CH_OPK_MAX = 200;           // gespeicherte Einmal-Schlüssel je Gerät (die App legt höchstens 90 an)
const CH_APP_DEVICES = 10;
const CH_WEB_DEVICES = 4;
const CH_WEB_NEW_PER_DAY = 5;
const CH_BUNDLES_PER_HOUR = 60;   // Einmal-Schlüssel je Zielperson (nie für eigene Geräte): Browser danach 429, App danach Pakete ohne Einmal-Schlüssel
const CH_REMOVE_PER_HOUR = 20;
const CH_DEVICES_MANY = 50;       // Personen je devices_many
const CH_LOOKUPS_PER_MIN = 1500;  // abgefragte Personen (devices + devices_many) je Konto
const CH_BODY_MAX = 30000;        // eine Nachricht (wie BODY_MAX in assets/js/gchat-store.js)
const CH_GONE_KEEP = 400 * 86400;
const CH_WEB_IDLE = 60 * 86400;
/** Kurzzeit-Zähler (Fenster in Sekunden) in chat_wait_rate; Schlüssel nur als Prüfsumme (keine Kontaktlisten). true = über $max */
function ch_over(PDO $db, string $what, string $subject, int $max, int $window, int $add = 1): bool {
    $win = intdiv(time(), $window);
    $k = 'gcc' . $window . '|' . substr(hash('sha256', $what . '|' . $subject), 0, 40);
    $db->prepare('INSERT OR IGNORE INTO chat_wait_rate (k, day, n) VALUES (?, ?, 0)')->execute([$k, $win]);
    // $add auf einmal: nur wenn ALLE noch hineinpassen (sonst nichts gezählt). Grenze vorher abgezogen – „n + ?“ vergliche SQLite als Text
    $st = $db->prepare('UPDATE chat_wait_rate SET n = CASE WHEN day = ? THEN n + ' . $add . ' ELSE ' . $add . ' END, day = ? WHERE k = ? AND (day <> ? OR n <= ?)');
    $st->execute([$win, $win, $k, $win, $max - $add]);
    return $st->rowCount() < 1;
}
/** Geräte-Abfragen: gezählt werden Personen (devices = 1, devices_many = Anzahl), für Web und App eines Kontos gemeinsam */
function ch_lookup_brake(PDO $db, array $acc, int $persons): void {
    if (ch_over($db, 'lookup', strtolower((string)$acc['vrc_id']), CH_LOOKUPS_PER_MIN, 60, $persons)) throw new CcError(429, 'Zu viele Geräte-Abfragen – kurz warten.', 'rate');
}
/** Nacheinander ausführen (Zählen + Anlegen ohne Lücke), über alle PHP-Prozesse dieses Servers */
function ch_locked(string $name, callable $fn) {
    $dir = DATA_DIR . '/nexuswarn';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n"); }
    $h = @fopen($dir . '/lock_' . substr(hash('sha256', 'ch|' . $name), 0, 2), 'c');   // wenige feste Dateien
    if (!$h || !flock($h, LOCK_EX)) throw new CcError(503, 'Gerade ausgelastet – gleich noch einmal versuchen.', 'busy');
    try { return $fn(); } finally { flock($h, LOCK_UN); fclose($h); }
}
/** Alles oder nichts. Hat die Datenbank den Vorgang nur wegen einer gegenseitigen Sperre abgebrochen (MySQL: Deadlock), noch einmal von vorn. */
function ch_tx(PDO $db, callable $fn) {
    for ($i = 0; ; $i++) {
        $db->beginTransaction();
        try { $r = $fn(); $db->commit(); return $r; }
        catch (Throwable $e) {
            try { if ($db->inTransaction()) $db->rollBack(); } catch (Throwable $x) { /* Verbindung hat schon zurückgerollt */ }
            if ($i >= 3 || !$e instanceof PDOException || !preg_match('/\b(1213|40001)\b/', $e->getMessage())) throw $e;
            usleep(random_int(5000, 40000));
        }
    }
}
/** Gelegentliches Aufräumen beim Aufruf (sonst Aufgabe „nexuschat“); ein Fehler dabei stört die eigentliche Anfrage nie */
function ch_sweep(PDO $db): void {
    if (mt_rand(1, 100) !== 1) return;
    try { $db->prepare('DELETE FROM chat_inbox WHERE created < ?')->execute([time() - 30 * 86400]); ch_blob_cleanup($db); cw_cleanup($db); ch_events_cleanup($db); ch_web_cleanup(); }
    catch (Throwable $e) { error_log('nexuschat Aufräumen: ' . get_class($e)); }
}
/** Entfern-Vermerk: null = keiner, sonst Art des Geräts ('' = App, 'web' = Browser) */
function ch_gone(PDO $db, string $vrc, string $dev): ?string {
    $st = $db->prepare('SELECT kind FROM chat_dev_gone WHERE device_id = ? AND vrc_id = ?'); $st->execute([$dev, $vrc]);
    $v = $st->fetchColumn(); $st->closeCursor();
    return $v === false ? null : (string)$v;
}
/** Gerät samt Schlüsseln und Briefkasten entfernen */
function ch_delete_device(PDO $db, string $dev): void {
    foreach (['chat_opks WHERE device_id', 'chat_sig_opks WHERE device_id', 'chat_kyber_keys WHERE device_id', 'chat_inbox WHERE to_device', 'chat_eph WHERE to_device', 'chat_devices WHERE device_id'] as $t) $db->prepare('DELETE FROM ' . $t . ' = ?')->execute([$dev]);
}
/** Geteiltes Gerät nach 24 h: weg und vermerkt (kommt nicht von selbst zurück) */
function ch_expire_shared(PDO $db, string $vrc, string $dev): void {
    $db->prepare("INSERT OR IGNORE INTO chat_dev_gone (device_id, vrc_id, at, kind) VALUES (?, ?, ?, 'web')")->execute([$dev, $vrc, time()]);
    ch_delete_device($db, $dev);
}
/** Browser-Teil aufräumen: abgelaufene Kopplungen, geteilte Browser nach 24 h, Browser nach 60 Tagen Stille, Entfern-Vermerke nach 400 Tagen.
 *  Sicherungen laufen nicht ab. (Aufgabe „nexuschat“ und gelegentlich beim Aufruf.) */
function ch_web_cleanup(): int {
    $db = ch_db(); $n = 0; $now = time();
    $st = $db->prepare('DELETE FROM gcc_pair WHERE expires < ?'); $st->execute([$now]); $n += $st->rowCount();
    $st = $db->prepare("SELECT device_id, vrc_id FROM chat_devices WHERE kind = 'web' AND shared = 1 AND created < ?"); $st->execute([$now - CH_SHARED_TTL]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { ch_expire_shared($db, (string)$r['vrc_id'], (string)$r['device_id']); $n++; }
    $st = $db->prepare("SELECT device_id FROM chat_devices WHERE kind = 'web' AND last_seen < ?"); $st->execute([$now - CH_WEB_IDLE]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dev) { ch_delete_device($db, (string)$dev); $n++; }
    $st = $db->prepare('DELETE FROM chat_dev_gone WHERE at < ?'); $st->execute([$now - CH_GONE_KEEP]); $n += $st->rowCount();
    foreach ([60, 600, 3600] as $w) $db->prepare("DELETE FROM chat_wait_rate WHERE k LIKE 'gcc" . $w . "|%' AND day < ?")->execute([intdiv($now, $w) - 1]);
    return $n;
}
/** Instanz-Kennung eines Browsers (Zufall, liegt nur dort): gespeichert wird die Prüfsumme */
function ch_inst(array $in): string {
    $i = $in['inst'] ?? '';
    if (!is_string($i) || !preg_match('#^[A-Za-z0-9+/=_-]{16,128}$#D', $i)) throw new CcError(400, 'Instanz-Kennung fehlt.', 'inst');
    return hash('sha256', $i);
}
/**
 * Geräte-Zertifikat prüfen: Ed25519-Signatur eines schon angemeldeten Geräts desselben Kontos über
 * "nexus-devcert-v1" ‖ 0x00 ‖ u8(Länge uid) ‖ uid ‖ ik_sig Aussteller ‖ ik_sig neu ‖ ik_dh neu ‖ at (u64 BE, ms) → [by, sig, at]
 */
function ch_cert(PDO $db, string $vrc, string $dev, string $iks, string $ikd, $cert): array {
    $bad = fn() => new CcError(400, 'Geräte-Zertifikat ungültig.', 'cert');
    if (!is_array($cert) || !is_string($cert['by'] ?? null) || !is_string($cert['sig'] ?? null) || !is_int($cert['at'] ?? null)) throw $bad();
    $sig = base64_decode($cert['sig'], true); $at = $cert['at']; $by = $cert['by'];
    if ($sig === false || strlen($sig) !== 64 || $at <= 0 || $by === $dev || !preg_match('/^[0-9a-f]{16}$/D', $by)) throw $bad();
    $st = $db->prepare('SELECT ik_sig FROM chat_devices WHERE device_id = ? AND vrc_id = ?'); $st->execute([$by, $vrc]);
    $iss = base64_decode((string)$st->fetchColumn(), true); $st->closeCursor();
    $uid = strtolower($vrc);
    if ($iss === false || strlen($iss) !== 32 || !sodium_crypto_sign_verify_detached($sig, "nexus-devcert-v1\0" . chr(strlen($uid)) . $uid . $iss . $iks . $ikd . pack('J', $at), $iss)) throw $bad();
    return [$by, base64_encode($sig), $at];
}
/** Einen Einmal-Schlüssel entnehmen – jeder wird höchstens einmal ausgegeben (nur wer die Zeile wirklich löscht, bekommt ihn) */
function ch_take(PDO $db, string $table, string $id, string $cols, string $dev): ?array {
    $sel = $db->prepare('SELECT ' . $cols . ' FROM ' . $table . ' WHERE device_id = ? ORDER BY ' . $id . ' LIMIT 1');
    $del = $db->prepare('DELETE FROM ' . $table . ' WHERE device_id = ? AND ' . $id . ' = ?');
    for ($i = 0; $i < 40; $i++) {
        $sel->execute([$dev]); $row = $sel->fetch(PDO::FETCH_ASSOC); $sel->closeCursor();
        if (!$row) return null;
        $del->execute([$dev, $row[$id]]);
        if ($del->rowCount() === 1) return $row;
    }
    return null;
}
/**
 * Eigenes Gerät für Senden/Abholen/Bestätigen. App: nur App-Geräte. Browser: nur ein Web-Gerät dieser Anmeldung mit passender
 * Instanz-Kennung – nie den Briefkasten eines App-Geräts.
 */
function ch_dev(array $acc, string $dev, array $in = []): array {
    $web = $acc['_web'] ?? null;
    $st = ch_db()->prepare('SELECT * FROM chat_devices WHERE device_id = ? AND vrc_id = ?');
    $st->execute([$dev, $acc['vrc_id']]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$d || (!$web && (string)$d['kind'] !== '')) {
        if (!$d && ch_gone(ch_db(), (string)$acc['vrc_id'], $dev) !== null) throw new CcError(410, 'Dieses Gerät wurde entfernt.', 'removed');
        throw $web ? new CcError(404, 'Gerät nicht registriert.', 'unreg') : new NxError('Gerät nicht registriert.');   // unreg: einfach neu anmelden (publish)
    }
    if ($web) {
        if ((string)$d['kind'] !== 'web' || (int)$d['gn_uid'] !== $web['uid']) throw new CcError(403, 'Dieses Gerät gehört nicht zu dieser Anmeldung.', 'foreign');
        if (!hash_equals((string)$d['inst'], ch_inst($in))) throw new CcError(409, 'Dieses Gerät wird inzwischen an anderer Stelle benutzt.', 'anderswo');
        if (!empty($d['shared']) && (int)$d['created'] < time() - CH_SHARED_TTL) { ch_expire_shared(ch_db(), (string)$acc['vrc_id'], $dev); throw new CcError(410, 'Die Anmeldung auf diesem geteilten Gerät ist abgelaufen.', 'removed'); }
    }
    ch_db()->prepare('UPDATE chat_devices SET last_seen = ? WHERE device_id = ?')->execute([time(), $dev]);
    return $d;
}
function ch_blob_dir(): string {
    $d = DATA_DIR . '/chatblobs';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    return $d;
}
function ch_blob_cleanup(PDO $db): void {
    $old = $db->prepare('SELECT id FROM chat_blobs WHERE created < ?'); $old->execute([time() - 30 * 86400]);
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $id) { @unlink(ch_blob_dir() . '/' . $id . '.bin'); $db->prepare('DELETE FROM chat_blobs WHERE id = ?')->execute([$id]); }
}
function ch_opks(string $dev): int { $st = ch_db()->prepare('SELECT COUNT(*) FROM chat_opks WHERE device_id = ?'); $st->execute([$dev]); return (int)$st->fetchColumn(); }
const CH_PROTOS = ['nexus-v1', 'signal-v1', 'nexus-ses2'];
function ch_bin(string $b64, int $min, int $max, string $what): string {
    $r = base64_decode($b64, true);
    if ($r === false || strlen($r) < $min || strlen($r) > $max) throw new NxError($what . ' ungültig.');
    return $r;
}
function ch_protos(array $d): array { $p = array_values(array_intersect(CH_PROTOS, explode(',', (string)($d['protos'] ?? '')))); return $p ?: ['nexus-v1']; }
function ch_sig_ok(array $d): bool { return in_array('signal-v1', ch_protos($d), true) && (string)($d['sig_ik'] ?? '') !== '' && (string)($d['sig_spk'] ?? '') !== '' && (string)($d['sig_kyber'] ?? '') !== ''; }
/** Protokolle für die Anzeige nach außen: signal-v1 nur mit vollständigen Schlüsseln */
function ch_protos_out(array $d): array { return array_values(ch_sig_ok($d) ? ch_protos($d) : array_diff(ch_protos($d), ['signal-v1'])); }
function ch_sig_counts(string $dev): array {
    $a = ch_db()->prepare('SELECT COUNT(*) FROM chat_sig_opks WHERE device_id = ?'); $a->execute([$dev]);
    $b = ch_db()->prepare('SELECT COUNT(*) FROM chat_kyber_keys WHERE device_id = ?'); $b->execute([$dev]);
    return ['sig_opks' => (int)$a->fetchColumn(), 'sig_kybers' => (int)$b->fetchColumn()];
}
/** signal-v1-Teil von publish prüfen und speichern (Bindung an ik_sig wird hier geprüft, libsignal-Signaturen prüft der Client) */
function ch_sig_publish(PDO $db, string $dev, string $iks, array $sig, array $protos): void {
    $ik = ch_bin((string)($sig['ik'] ?? ''), 33, 33, 'Signal-Identität');
    $bind = ch_bin((string)($sig['bind'] ?? ''), 64, 64, 'Signal-Bindung');
    if (!sodium_crypto_sign_verify_detached($bind, 'nexus-signal-v1' . $ik, $iks)) throw new NxError('Signal-Identität ist nicht an dieses Gerät gebunden.');
    $reg = (int)($sig['reg'] ?? 0);
    if ($reg < 1 || $reg > 16380) throw new NxError('Registrierungs-ID ungültig.');
    $spk = (array)($sig['spk'] ?? []); $ky = (array)($sig['kyber'] ?? []);
    $spkJ = json_encode(['id' => (int)($spk['id'] ?? 0), 'pub' => base64_encode(ch_bin((string)($spk['pub'] ?? ''), 33, 33, 'Signierter Pre-Key')), 'sig' => base64_encode(ch_bin((string)($spk['sig'] ?? ''), 64, 64, 'Pre-Key-Signatur'))]);
    $kyJ = json_encode(['id' => (int)($ky['id'] ?? 0), 'pub' => base64_encode(ch_bin((string)($ky['pub'] ?? ''), 1000, 2000, 'Kyber-Pre-Key')), 'sig' => base64_encode(ch_bin((string)($ky['sig'] ?? ''), 64, 64, 'Kyber-Signatur'))]);
    $db->prepare('UPDATE chat_devices SET protos = ?, reg_id = ?, sig_ik = ?, sig_bind = ?, sig_spk = ?, sig_kyber = ? WHERE device_id = ?')
        ->execute([implode(',', $protos), $reg, base64_encode($ik), base64_encode($bind), $spkJ, $kyJ, $dev]);
    // Einmal-Schlüssel mit Obergrenze je Gerät (Speicher): darüber hinaus wird still nichts mehr angenommen
    $n = ch_sig_counts($dev);
    $io = $db->prepare('INSERT OR IGNORE INTO chat_sig_opks (device_id, opk_id, pub) VALUES (?, ?, ?)');
    foreach (array_slice((array)($sig['opks'] ?? []), 0, max(0, min(100, 300 - $n['sig_opks']))) as $o) $io->execute([$dev, (int)($o['id'] ?? 0), base64_encode(ch_bin((string)($o['pub'] ?? ''), 33, 33, 'Pre-Key'))]);
    $ik2 = $db->prepare('INSERT OR IGNORE INTO chat_kyber_keys (device_id, key_id, pub, sig) VALUES (?, ?, ?, ?)');
    foreach (array_slice((array)($sig['kybers'] ?? []), 0, max(0, min(40, 60 - $n['sig_kybers']))) as $o)
        $ik2->execute([$dev, (int)($o['id'] ?? 0), base64_encode(ch_bin((string)($o['pub'] ?? ''), 1000, 2000, 'Kyber-Pre-Key')), base64_encode(ch_bin((string)($o['sig'] ?? ''), 64, 64, 'Kyber-Signatur'))]);
}
/** libsignal-Paket für ein Gerät; verbraucht je einen Einmal-EC- und Einmal-Kyber-Schlüssel (sonst bzw. mit $take = false: Last-Resort-Kyber) */
function ch_sig_bundle(PDO $db, array $d, bool $take = true): array {
    $dev = $d['device_id'];
    $opk = $take ? ch_take($db, 'chat_sig_opks', 'opk_id', 'opk_id, pub', $dev) : null;
    $ky = $take ? ch_take($db, 'chat_kyber_keys', 'key_id', 'key_id, pub, sig', $dev) : null;
    $ky = $ky ? ['id' => (int)$ky['key_id'], 'pub' => $ky['pub'], 'sig' => $ky['sig']] : json_decode((string)$d['sig_kyber'], true);
    return ['reg' => (int)$d['reg_id'], 'ik' => $d['sig_ik'], 'bind' => $d['sig_bind'], 'spk' => json_decode((string)$d['sig_spk'], true), 'kyber' => $ky,
        'opk' => $opk ? ['id' => (int)$opk['opk_id'], 'pub' => $opk['pub']] : null];
}
/** Geräte mehrerer Personen in EINER Abfrage – dieselben Bedingungen wie ch_devices() */
function ch_devices_of(array $uids): array {
    if (!$uids) return [];
    $st = ch_db()->prepare('SELECT * FROM chat_devices WHERE vrc_id IN (' . implode(',', array_fill(0, count($uids), '?')) . ') AND last_seen > ? AND (shared = 0 OR created > ?) ORDER BY created');
    $st->execute(array_merge($uids, [time() - 60 * 86400, time() - CH_SHARED_TTL]));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** öffentliche Angaben eines Geräts (devices / devices_many); „zuletzt aktiv“ nur für die eigenen ($own) */
function ch_device_out(array $d, bool $own): array {
    return ['device' => $d['device_id'], 'ik_dh' => $d['ik_dh'], 'ik_sig' => $d['ik_sig'],
        'spk' => ['id' => (int)$d['spk_id'], 'pub' => $d['spk_pub'], 'sig' => $d['spk_sig']], 'created' => (int)$d['created'], 'protos' => ch_protos_out($d)] + ($own ? ['last_seen' => (int)$d['last_seen']] : [])
        + (ch_sig_ok($d) ? ['sig_ik' => $d['sig_ik'], 'sig_bind' => $d['sig_bind'], 'reg' => (int)$d['reg_id']] : [])
        + ($d['kind'] !== '' ? ['kind' => $d['kind']] : [])
        + ($d['cert_by'] !== '' ? ['cert' => ['by' => $d['cert_by'], 'sig' => $d['cert_sig'], 'at' => (int)$d['cert_at']]] : []);
}
/** Anzeigename für den Browser-Chat: ohne Steuer-, Richtungs- und unsichtbare Zeichen, eine Zeile, höchstens 40 Zeichen */
function ch_name_clean(string $n): string {
    $n = preg_replace('/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{0084}\x{0086}-\x{009F}\x{00AD}\x{061C}\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{3164}\x{FEFF}\x{FFA0}]/u', '', $n);
    return $n === null ? '' : mb_substr(trim((string)preg_replace('/\s+/u', ' ', $n)), 0, 40);
}
/**
 * Gespeicherte VRChat-Anzeigenamen (nexus_accounts, keine Anfrage an VRChat) für Personen, deren Geräte gerade ausgegeben werden. Auch bei
 * Blockierung: ein fehlender Name würde sie sonst verraten. Nur für den Browser-Chat (die App kennt die Namen selbst). → [Kennung => Name]
 */
function ch_names(array $uids): array {
    if (!$uids) return [];
    $st = ch_db()->prepare('SELECT vrc_id, display_name FROM nexus_accounts WHERE vrc_id IN (' . implode(',', array_fill(0, count($uids), '?')) . ')');
    $st->execute(array_values($uids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $n = ch_name_clean((string)$r['display_name']); if ($n !== '') $out[strtolower((string)$r['vrc_id'])] = $n; }
    return $out;
}
/** $gn !== null: nur Geräte, die über diese GhostID angemeldet wurden (9.9 Warte-Zustellung) */
function ch_devices(string $uid, ?int $gn = null): array {
    $st = ch_db()->prepare('SELECT * FROM chat_devices WHERE vrc_id = ? AND last_seen > ? AND (shared = 0 OR created > ?)' . ($gn !== null ? ' AND gn_uid = ?' : '') . ' ORDER BY created');
    $st->execute($gn !== null ? [$uid, time() - 60 * 86400, time() - CH_SHARED_TTL, $gn] : [$uid, time() - 60 * 86400, time() - CH_SHARED_TTL]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** 9.9: wait=1 → nur Geräte der GhostID, das die Warte-Anfrage angenommen hat (keine gültige Annahme → keine Geräte) */
function ch_devices_for(PDO $db, array $acc, string $uid, array $in): array {
    if (empty($in['wait'])) return ch_devices($uid);
    $gn = cw_accept_gn($db, (string)$acc['vrc_id'], $uid);
    return $gn > 0 ? ch_devices($uid, $gn) : [];
}


function ch_action(array $acc, string $a, array $in): array {
    $db = ch_db();
    switch ($a) {
        case 'publish': {
            $ikd = ch_x25519((string)($in['ik_dh'] ?? '')); $iks = ch_key((string)($in['ik_sig'] ?? ''));
            $spk = (array)($in['spk'] ?? []);
            $sp = ch_x25519((string)($spk['pub'] ?? '')); $sig = base64_decode((string)($spk['sig'] ?? ''), true);
            if ($sig === false || strlen($sig) !== 64 || !sodium_crypto_sign_verify_detached($sig, 'spk' . $sp . $ikd, $iks)) throw new NxError('Signatur des Pre-Keys ungültig.');
            $dev = substr(hash('sha256', $iks), 0, 16);
            $web = $acc['_web'] ?? null;
            $vrc = (string)$acc['vrc_id'];
            $inst = $web ? ch_inst($in) : '';
            $reset = !empty($in['reset']);
            $spkId = (int)($spk['id'] ?? 0);
            if ($web && (!is_int($spk['id'] ?? null) || $spkId < 1)) throw new CcError(400, 'Pre-Key-Nummer ungültig.', 'spk');
            // Einmal-Schlüssel vorher lesen; ein ungültiger bricht ab, die davor zählen (App wie bisher: das Gerät ist trotzdem angemeldet)
            $opks = []; $opkErr = null;
            foreach (array_slice((array)($in['opks'] ?? []), 0, 100) as $o) {
                try { ch_key((string)($o['pub'] ?? '')); }
                catch (NxError $e) { $opkErr = $e; break; }
                // unbrauchbarer Punkt: nur diesen Schlüssel nicht speichern (kein Fehler für die App), der Browser bekommt ihn zurückgemeldet
                try { $opks[] = [(int)($o['id'] ?? 0), base64_encode(ch_x25519((string)($o['pub'] ?? '')))]; }
                catch (NxError $e) { if ($web) $opkErr = $e; continue; }
                if ($web && (!is_int($o['id'] ?? null) || $o['id'] < 1)) $opkErr = new CcError(400, 'Einmal-Schlüssel ungültig.', 'opks');
            }
            if ($web) { if ($opkErr) throw $opkErr; usort($opks, fn($x, $y) => $x[0] <=> $y[0]); }
            ch_locked($vrc, function () use ($db, $acc, $in, $web, $vrc, $dev, $inst, $reset, $spkId, $ikd, $iks, $sp, $sig, $opks) {
                if (($was = ch_gone($db, $vrc, $dev)) !== null) {
                    if ($web || $was !== '' || !empty($in['gone'])) throw new CcError(410, 'Dieses Gerät wurde entfernt – bitte den Chat neu einrichten.', 'removed');
                    $db->prepare('DELETE FROM chat_dev_gone WHERE device_id = ? AND vrc_id = ?')->execute([$dev, $vrc]);   // ältere App-Version auf diesem Gerät: wie bisher
                }
                $ex = $db->prepare('SELECT vrc_id, kind, gn_uid, inst, shared, created, cert_by, cert_sig, cert_at, opk_top FROM chat_devices WHERE device_id = ?'); $ex->execute([$dev]);
                $row = $ex->fetch(PDO::FETCH_ASSOC); $ex->closeCursor();
                $owner = (string)($row['vrc_id'] ?? '');
                if ($owner !== '' && $owner !== $vrc) throw $web ? new CcError(403, 'Gerät gehört zu einem anderen Konto.', 'foreign') : new NxError('Gerät gehört zu einem anderen Konto.');
                if ($row && (($row['kind'] === 'web') !== (bool)$web || ($web && (int)$row['gn_uid'] !== $web['uid']))) throw new CcError(403, 'Dieses Gerät gehört nicht zu dieser Anmeldung.', 'foreign');
                $same = $row && $web && hash_equals((string)$row['inst'], $inst);
                if ($row && $web && !$reset && !$same) throw new CcError(409, 'Dieses Gerät wird inzwischen an anderer Stelle benutzt.', 'anderswo');
                if ($row && !empty($row['shared']) && (int)$row['created'] < time() - CH_SHARED_TTL) {
                    ch_expire_shared($db, $vrc, $dev);
                    throw new CcError(410, 'Die Anmeldung auf diesem geteilten Gerät ist abgelaufen.', 'removed');
                }
                // dasselbe Zertifikat noch einmal (Wiederholung): schon geprüft – der Aussteller darf inzwischen entfernt sein
                $cert = $in['cert'] ?? null;
                if ($cert !== null && !($row && is_array($cert) && $row['cert_by'] !== '' && [$cert['by'] ?? null, $cert['sig'] ?? null, $cert['at'] ?? null] === [$row['cert_by'], $row['cert_sig'], (int)$row['cert_at']]))
                    $cert = ch_cert($db, $vrc, $dev, $iks, $ikd, $cert);
                else $cert = null;
                $gn = $web ? $web['uid'] : cw_gn_uid($acc);   // 9.9: über welche GhostID zuletzt angemeldet
                if (!$row) {
                    if ($web) {
                        $c = $db->prepare("SELECT COUNT(*) FROM chat_devices WHERE vrc_id = ? AND kind = 'web' AND (shared = 0 OR created > ?)"); $c->execute([$vrc, time() - CH_SHARED_TTL]);
                        $have = (int)$c->fetchColumn(); $c->closeCursor();
                        if ($have >= CH_WEB_DEVICES) throw new CcError(400, 'Höchstens ' . CH_WEB_DEVICES . ' Browser – erst einen alten entfernen.', 'limit');
                        if (cw_day_over($db, 'gccd|' . hash('sha256', 'new|' . $web['uid']), CH_WEB_NEW_PER_DAY)) throw new CcError(429, 'Heute sind keine weiteren neuen Browser möglich.', 'rate');
                    } else {
                        $c = $db->prepare("SELECT COUNT(*) FROM chat_devices WHERE vrc_id = ? AND kind = '' AND last_seen > ?"); $c->execute([$vrc, time() - 60 * 86400]);
                        $have = (int)$c->fetchColumn(); $c->closeCursor();
                        if ($have >= CH_APP_DEVICES) throw new NxError('Höchstens 10 Geräte – erst ein altes entfernen.');
                    }
                }
                // Ab hier nur noch schreiben (SQLite: die Schreibsperre gleich mit dem ersten Befehl) – alles oder nichts
                ch_tx($db, function () use ($db, $in, $web, $vrc, $dev, $inst, $reset, $spkId, $ikd, $iks, $sp, $sig, $opks, $row, $same, $gn, $cert) {
                    if (!$row) {
                        $db->prepare('INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen, gn_uid, kind, inst, shared) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                            ->execute([$dev, $vrc, base64_encode($ikd), base64_encode($iks), $spkId, base64_encode($sp), base64_encode($sig), time(), time(), $gn, $web ? 'web' : '', $inst, $web && !empty($in['shared']) ? 1 : 0]);
                    } else $db->prepare('UPDATE chat_devices SET spk_id = ?, spk_pub = ?, spk_sig = ?, last_seen = ?, gn_uid = ? WHERE device_id = ?')->execute([$spkId, base64_encode($sp), base64_encode($sig), time(), $gn, $dev]);
                    $db->prepare('UPDATE chat_devices SET inst = ?, gone = ? WHERE device_id = ?')->execute([$inst, !$web && !empty($in['gone']) ? 1 : 0, $dev]);
                    if ($cert) $db->prepare('UPDATE chat_devices SET cert_by = ?, cert_sig = ?, cert_at = ? WHERE device_id = ?')->execute([$cert[0], $cert[1], $cert[2], $dev]);
                    $top = $row ? (int)$row['opk_top'] : 0;
                    if ($reset && !$same) {   // Browser mit derselben Instanz = Wiederholung nach verlorener Antwort: schon erledigt
                        foreach (['chat_opks', 'chat_sig_opks', 'chat_kyber_keys'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE device_id = ?')->execute([$dev]);
                        $db->prepare("UPDATE chat_devices SET seq = 0, sent = '' WHERE device_id = ?")->execute([$dev]);   // Sendezähler beginnt neu
                        $top = 0;
                    }
                    if ($web) $opks = array_values(array_filter($opks, fn($o) => $o[0] > $top));   // schon einmal gespeicherte (vielleicht vergebene) Nummern nie wieder
                    $opks = array_slice($opks, 0, max(0, CH_OPK_MAX - ch_opks($dev)));
                    $ins = $db->prepare('INSERT OR IGNORE INTO chat_opks (device_id, opk_id, pub) VALUES (?, ?, ?)');
                    foreach ($opks as $o) $ins->execute([$dev, $o[0], $o[1]]);
                    if ($web) $db->prepare('UPDATE chat_devices SET opk_top = ? WHERE device_id = ?')->execute([$opks ? $opks[count($opks) - 1][0] : $top, $dev]);
                });
                if (!$row) nw_log($vrc, 'Chat-Gerät angemeldet', $vrc, $dev . ($web ? ' (Browser)' : ''));
            });
            if ($opkErr) throw $opkErr;
            if ($web) unset($in['sig']);   // libsignal gibt es nur auf dem Desktop
            // 8.3: Protokoll-Liste + signal-v1-Schlüssel (fehlen bei alten Clients und auf Android → bleibt wie es war)
            if (isset($in['protos']) || isset($in['sig'])) {
                $protos = array_values(array_intersect(CH_PROTOS, array_map('strval', (array)($in['protos'] ?? []))));
                if ($web) $protos = array_values(array_diff($protos, ['signal-v1']));
                if (!in_array('nexus-v1', $protos, true)) array_unshift($protos, 'nexus-v1');
                $sigErr = '';
                if (is_array($in['sig'] ?? null) && in_array('signal-v1', $protos, true)) {
                    // fehlerhafter signal-v1-Teil darf die Anmeldung (nexus-v1) nicht verhindern
                    try { ch_sig_publish($db, $dev, $iks, $in['sig'], $protos); } catch (NxError $e) { $sigErr = $e->getMessage(); }
                }
                if ($sigErr !== '' || !is_array($in['sig'] ?? null)) $db->prepare('UPDATE chat_devices SET protos = ? WHERE device_id = ?')->execute([implode(',', array_diff($protos, ['signal-v1'])), $dev]);
            }
            $st = $db->prepare('SELECT * FROM chat_devices WHERE device_id = ?'); $st->execute([$dev]);
            $row = (array)$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
            return ['device' => $dev, 'opks' => ch_opks($dev), 'protos' => ch_protos_out($row)] + ch_sig_counts($dev) + (!empty($sigErr) ? ['sig_error' => $sigErr] : []) + ($reset ? ['reset' => true] : []) + ($web ? ['seq' => (int)($row['seq'] ?? 0)] : []);
        }
        case 'turn': {
            // Konfiguration NICHT im Repo: Umgebungsvariablen NEXUS_TURN_URLS / NEXUS_TURN_SECRET oder data/keys/turn.json {"urls":[…],"secret":"…"}
            $cfg = []; $f = DATA_DIR . '/keys/turn.json';
            if (is_file($f)) $cfg = (array)json_decode((string)file_get_contents($f), true);
            $urls = getenv('NEXUS_TURN_URLS') ? explode(',', (string)getenv('NEXUS_TURN_URLS')) : (array)($cfg['urls'] ?? []);
            $secret = (string)(getenv('NEXUS_TURN_SECRET') ?: ($cfg['secret'] ?? ''));
            $urls = array_values(array_filter(array_map('trim', $urls), fn($u) => preg_match('#^(stun|turns?):[\w.\-\[\]:]+(\?transport=(udp|tcp))?$#', $u)));
            $stun = array_values(array_filter($urls, fn($u) => strpos($u, 'stun:') === 0));
            $turn = array_values(array_filter($urls, fn($u) => strpos($u, 'turn') === 0));
            $ice = [];
            if ($stun) $ice[] = ['urls' => $stun];
            if ($turn && $secret !== '') {
                $user = (time() + 6 * 3600) . ':' . $acc['vrc_id'];           // 6 h gültig, an das Konto gebunden
                $ice[] = ['urls' => $turn, 'username' => $user, 'credential' => base64_encode(hash_hmac('sha1', $user, $secret, true))];
            }
            return ['ice' => $ice];
        }
        case 'devices': {
            $uid = strtolower((string)($in['uid'] ?? ''));
            if (!nx_uid_ok($uid)) throw new NxError('Ungültige VRChat-User-ID.');
            $own = $uid === strtolower((string)$acc['vrc_id']);   // „zuletzt aktiv“ nur für die eigenen Geräte (3.4 Geräte-Übersicht)
            ch_lookup_brake($db, $acc, 1);
            $out = ['devices' => array_map(fn($d) => ch_device_out($d, $own), ch_devices_for($db, $acc, $uid, $in))];
            if (!empty($acc['_web']) && !$own && $out['devices']) { $names = ch_names([$uid]); if (isset($names[$uid])) $out['name'] = $names[$uid]; }
            return $out;
        }
        case 'devices_many': {   // wie „devices“ für bis zu CH_DEVICES_MANY Personen in EINER Abfrage (ohne wait); ohne Gerät/unbekannt = leere Liste
            $uids = $in['uids'] ?? null;
            if (!is_array($uids) || !$uids || count($uids) > CH_DEVICES_MANY) throw new CcError(400, '1 bis ' . CH_DEVICES_MANY . ' Personen je Aufruf.', 'format');
            $items = []; $ask = [];
            foreach ($uids as $u) {
                $u = is_string($u) ? strtolower($u) : '';
                if (nx_uid_ok($u)) $ask[$u] = true; elseif (!gid_pub_ok($u)) throw new NxError('Ungültige VRChat-User-ID.');   // GhostID ohne VRChat: kein Chat-Gerät
                $items[$u] = [];
            }
            ch_lookup_brake($db, $acc, count($items));
            $me = strtolower((string)$acc['vrc_id']);
            foreach (ch_devices_of(array_map('strval', array_keys($ask))) as $d) {
                $u = strtolower((string)$d['vrc_id']);
                $items[$u][] = ch_device_out($d, $u === $me);
            }
            $out = ['items' => (object)$items];
            if (!empty($acc['_web'])) {
                $with = [];
                foreach ($items as $u => $list) if ($list && (string)$u !== $me) $with[] = (string)$u;
                $out['names'] = (object)ch_names($with);
            }
            return $out;
        }
        case 'bundles': {
            $uid = strtolower((string)($in['uid'] ?? ''));
            if (!nx_uid_ok($uid)) throw new NxError('Ungültige VRChat-User-ID.');
            if (!nx_account($uid)) throw new CcError(400, 'Diese Person hat (noch) kein Nexus-Konto.', 'NODEV');
            // Fremde Einmal-Schlüssel nicht leerziehen lassen. Die App bekommt danach weiter Pakete, nur ohne Einmal-Schlüssel (wie bei leerem Vorrat) – Senden scheitert nie daran
            $web = $acc['_web'] ?? null;
            $over = $uid !== strtolower((string)$acc['vrc_id']) && ch_over($db, $web ? 'bundles' : 'bundles_app', $acc['vrc_id'] . '|' . $uid, CH_BUNDLES_PER_HOUR, 3600);
            if ($over && $web) throw new CcError(429, 'Zu viele Anfragen für diese Person – später noch einmal.', 'rate', ['limit' => 'bundles']);
            $skip = array_map('strval', (array)($in['skip'] ?? []));
            $wantSig = !empty($in['sig']);   // Abfragender kann signal-v1
            $res = [];
            foreach (ch_devices_for($db, $acc, $uid, $in) as $d) {
                if (in_array($d['device_id'], $skip, true)) continue;
                $useSig = $wantSig && ch_sig_ok($d);
                $opk = false;
                if (!$useSig && !$over) {   // nexus-v1-Einmal-Schlüssel nur verbrauchen, wenn er gebraucht wird
                    $opk = ch_take($db, 'chat_opks', 'opk_id', 'opk_id, pub', $d['device_id']);
                }
                $res[] = ['device' => $d['device_id'], 'ik_dh' => $d['ik_dh'], 'ik_sig' => $d['ik_sig'], 'spk' => ['id' => (int)$d['spk_id'], 'pub' => $d['spk_pub'], 'sig' => $d['spk_sig']],
                    'opk' => $opk ? ['id' => (int)$opk['opk_id'], 'pub' => $opk['pub']] : null, 'protos' => ch_protos($d)] + ($useSig ? ['sig' => ch_sig_bundle($db, $d, !$over)] : []);
            }
            return ['bundles' => $res];
        }
        case 'send': {
            $from = ch_dev($acc, (string)($in['device'] ?? ''), $in);
            $msgs = (array)($in['msgs'] ?? []);
            if (!$msgs || count($msgs) > 50) throw new NxError('1 bis 50 Nachrichten je Aufruf.');
            $n = $db->prepare('SELECT COUNT(*) FROM chat_inbox WHERE from_uid = ? AND created > ?'); $n->execute([$acc['vrc_id'], time() - 3600]);
            $sentHour = (int)$n->fetchColumn(); $n->closeCursor();
            if ($sentHour > 3000) throw empty($acc['_web']) ? new NxError('Zu viele Nachrichten – kurz Pause.') : new CcError(429, 'Zu viele Nachrichten – kurz Pause.', 'rate');
            // Sendezähler (Browser immer, sonst freiwillig): ein zurückgespielter Stand würde Schlüssel und Nonce noch einmal benutzen
            // Ausnahme: nur flüchtige Pakete („schreibt gerade …“) tragen eigene Zufallsschlüssel, nie den Ratchet, und zählen nicht mit – sonst
            // käme ein Tipp-Hinweis zwischen eine Sendung und ihre Wiederholung und der Server meldete fälschlich „rueckgespult“
            $allEph = !array_filter($msgs, fn($m) => empty($m['eph']));
            $seq = $in['seq'] ?? null; $useSeq = !$allEph && ($seq !== null || !empty($acc['_web']));
            if ($useSeq && (!is_int($seq) || $seq < 1)) throw new CcError(400, 'Sendezähler fehlt.', 'seq');
            $chk = $db->prepare('SELECT * FROM chat_devices WHERE device_id = ? AND vrc_id = ?');
            $ins = $db->prepare('INSERT INTO chat_inbox (to_device, to_uid, from_uid, from_device, body, created) VALUES (?, ?, ?, ?, ?, ?)');
            $ok = 0; $miss = []; $blk = []; $poke = []; $ment = []; $put = []; $eph = [];
            $me = strtolower((string)$acc['vrc_id']);
            if (!empty($acc['_web'])) foreach ($msgs as $m) if (strlen((string)($m['body'] ?? '')) > CH_BODY_MAX) throw new CcError(400, 'Nachricht zu lang.', 'long');   // nie still weglassen
            foreach ($msgs as $m) {
                $to = strtolower((string)($m['to'] ?? '')); $dev = (string)($m['dev'] ?? ''); $body = (string)($m['body'] ?? '');
                if (!nx_uid_ok($to) || $body === '' || strlen($body) > CH_BODY_MAX) { $miss[] = $dev; continue; }
                $chk->execute([$dev, $to]);
                $drow = $chk->fetch(PDO::FETCH_ASSOC); $chk->closeCursor();
                if (!$drow) { $miss[] = $dev; continue; }   // erst die Geräteprüfung – sonst verriete „ok“ bei erfundenen Geräten die Blockierung
                $ok++;
                // 9.9: hat mich der Empfänger blockiert, wird still verworfen (zählt als „ok“ wie eine Zustellung – der Absender erfährt nichts)
                if (!isset($blk[$to])) $blk[$to] = cw_blocked($to, (string)$acc['vrc_id']);
                if ($blk[$to]) continue;
                if (!empty($m['eph'])) { $eph[] = [$to, $drow, $body]; continue; }
                $put[] = [$dev, $to, $acc['vrc_id'], $from['device_id'], $body, time()];
                if ($to !== $me) { $poke[$to] = 'chat'; if (!empty($m['mention'])) $ment[$to] = true; }
            }
            $again = false; $more = empty($acc['_web']) ? [] : ['miss' => $miss];
            if ($useSeq) {
                // Zähler und Nachrichten zusammen oder gar nicht: bricht etwas dazwischen ab, gilt die Nummer nicht als verbraucht
                $sum = substr(hash('sha256', serialize(array_map(fn($m) => [$m['to'] ?? '', $m['dev'] ?? '', $m['body'] ?? '', !empty($m['eph']), !empty($m['mention'])], $msgs))), 0, 32);
                $again = (string)$from['sent'] === $sum . ' ' . $ok;   // genau diese Sendung liegt schon (Antwort ging verloren), auch unter neuer Nummer
                $new = ch_tx($db, function () use ($db, $seq, $sum, $ok, $from, $again, $put, $ins): bool {
                    $up = $db->prepare('UPDATE chat_devices SET seq = ?, sent = ? WHERE device_id = ? AND seq < ?'); $up->execute([$seq, $sum . ' ' . $ok, $from['device_id'], $seq]);
                    $new = $up->rowCount() === 1;
                    if ($new && !$again) foreach ($put as $p) $ins->execute($p);
                    return $new;
                });
                if (!$new) {
                    $st = $db->prepare('SELECT seq, sent FROM chat_devices WHERE device_id = ?'); $st->execute([$from['device_id']]);
                    $was = $st->fetch(PDO::FETCH_ASSOC) ?: []; $st->closeCursor();
                    [$wasSum, $wasOk] = explode(' ', ($was['sent'] ?? '') . ' ');
                    if ((int)($was['seq'] ?? 0) === $seq && hash_equals($wasSum, $sum)) return ['ok' => (int)$wasOk, 'again' => true] + $more;
                    throw new CcError(409, 'Dieser Stand ist veraltet – die Sitzungen werden neu aufgebaut.', 'rueckgespult', ['seq' => (int)($was['seq'] ?? 0)]);
                }
                if ($again) return ['ok' => $ok, 'again' => true] + $more;
            } else foreach ($put as $p) $ins->execute($p);
            // Flüchtig („schreibt gerade …“): nie in den Briefkasten; nicht zustellbar (offline/zu viele) = still verworfen
            if ($eph && !nw_rate_over('che|' . $me, CH_EPH_RATE))
                foreach ($eph as [$to, $drow, $body]) if (ch_eph_put($db, $acc, $from, $drow, $body) && $to !== $me) $poke[$to] = $poke[$to] ?? 'chat_typing';
            foreach (array_keys($ment) as $to) ch_mention_note($db, $me, $to);
            foreach ($poke as $to => $kind) ch_live_notify((string)$to, $kind);
            return ['ok' => $ok] + $more;
        }
        case 'fetch': {
            $d = ch_dev($acc, (string)($in['device'] ?? ''), $in);
            $st = $db->prepare('SELECT id, from_uid, from_device, body, created FROM chat_inbox WHERE to_device = ? ORDER BY id LIMIT 200');
            $st->execute([$d['device_id']]);
            $msgs = array_map(fn($m) => ['id' => (int)$m['id'], 'from' => $m['from_uid'], 'from_dev' => $m['from_device'], 'body' => $m['body'], 'at' => (int)$m['created']], $st->fetchAll(PDO::FETCH_ASSOC));
            return ['msgs' => $msgs, 'opks' => ch_opks($d['device_id'])] + ch_sig_counts($d['device_id']) + ['eph' => ch_eph_take($db, $d['device_id'])];
        }
        case 'ack': {
            $d = ch_dev($acc, (string)($in['device'] ?? ''), $in);
            $del = $db->prepare('DELETE FROM chat_inbox WHERE id = ? AND to_device = ?');
            foreach (array_slice((array)($in['ids'] ?? []), 0, 500) as $id) $del->execute([(int)$id, $d['device_id']]);
            return ['ok' => true];
        }
        case 'blob_put': {
            $bin = base64_decode((string)($in['data'] ?? ''), true);
            if ($bin === false || strlen($bin) < 32 || strlen($bin) > 7 * 1048576) throw new NxError('Bild fehlt oder ist zu groß (max. 5 MB).');
            $allow = [];
            foreach (array_slice((array)($in['allow'] ?? []), 0, 60) as $u) { $u = strtolower((string)$u); if (nx_uid_ok($u)) $allow[$u] = true; }
            $allow[strtolower($acc['vrc_id'])] = true;
            $n = $db->prepare('SELECT COALESCE(SUM(size), 0) FROM chat_blobs WHERE owner = ? AND created > ?'); $n->execute([$acc['vrc_id'], time() - 86400]);
            $day = (int)$n->fetchColumn(); $n->closeCursor();   // offener Lesezeiger sperrt unter SQLite das folgende Schreiben
            if ($day + strlen($bin) > 200 * 1048576) throw empty($acc['_web']) ? new NxError('Tageslimit für Bilder erreicht (200 MB).') : new CcError(429, 'Tageslimit für Bilder erreicht (200 MB).', 'rate');
            $id = bin2hex(random_bytes(16));
            if (@file_put_contents(ch_blob_dir() . '/' . $id . '.bin', $bin) === false) throw new NxError('Speichern fehlgeschlagen.');
            $db->prepare('INSERT INTO chat_blobs (id, owner, allow, size, created) VALUES (?, ?, ?, ?, ?)')->execute([$id, $acc['vrc_id'], implode(',', array_keys($allow)), strlen($bin), time()]);
            return ['id' => $id];
        }
        case 'blob_get': {
            $id = (string)($in['id'] ?? '');
            if (!preg_match('/^[0-9a-f]{32}$/', $id)) throw new NxError('Unbekanntes Bild.');
            $st = $db->prepare('SELECT allow FROM chat_blobs WHERE id = ? AND created > ?'); $st->execute([$id, time() - 30 * 86400]);   // 9.9: nach 30 Tagen nie mehr ausliefern, auch wenn das Aufräumen noch nicht lief
            $allow = $st->fetchColumn(); $st->closeCursor();
            if ($allow === false || !in_array(strtolower($acc['vrc_id']), explode(',', (string)$allow), true)) throw new NxError('Bild nicht gefunden oder abgelaufen.');
            $bin = @file_get_contents(ch_blob_dir() . '/' . $id . '.bin');
            if ($bin === false) throw new NxError('Bild nicht gefunden oder abgelaufen.');
            return ['__blob' => $bin];
        }
        case 'blob_del': {   // 9.9: eigenen Chiffretext (Bild/Sprachnachricht) sofort löschen – nur wer hochgeladen hat
            $id = (string)($in['id'] ?? '');
            if (!preg_match('/^[0-9a-f]{32}$/', $id)) throw new NxError('Unbekannte Datei.');
            $st = $db->prepare('SELECT owner FROM chat_blobs WHERE id = ?'); $st->execute([$id]);
            $owner = $st->fetchColumn(); $st->closeCursor();
            if ($owner === false || strtolower((string)$owner) !== strtolower((string)$acc['vrc_id'])) throw new NxError('Datei nicht gefunden.');
            @unlink(ch_blob_dir() . '/' . $id . '.bin');
            $db->prepare('DELETE FROM chat_blobs WHERE id = ?')->execute([$id]);
            return ['ok' => true];
        }
        // ---- 9.9 Warte-Nachrichten (inc/modules/chatwait.php) ----
        case 'wait_put': {
            ch_dev($acc, (string)($in['device'] ?? ''));   // nur wer den Chat selbst eingerichtet hat
            $to = strtolower((string)($in['to'] ?? ''));
            return cw_put($db, $acc, $to, nx_uid_ok($to) && count(ch_devices($to)) > 0);
        }
        case 'wait_status': return cw_status($db, $acc, fn(string $u, int $gn) => count(ch_devices($u, $gn)));
        case 'wait_inbox': return cw_inbox($db, $acc);
        case 'wait_answer': return cw_answer($db, $acc, (string)($in['from'] ?? ''), (string)($in['answer'] ?? ''), (string)($in['note'] ?? ''));
        case 'wait_cancel':
        case 'wait_done': return cw_drop($db, $acc, (string)($in['to'] ?? ''));
        case 'blocks': return cw_blocks($db, $acc);
        case 'block': return cw_block($db, $acc, (string)($in['uid'] ?? ''), !empty($in['on']));
        case 'remove': {
            $dev = (string)($in['device'] ?? '');
            $web = $acc['_web'] ?? null;
            $own = $db->prepare('SELECT kind, gone FROM chat_devices WHERE device_id = ? AND vrc_id = ?'); $own->execute([$dev, $acc['vrc_id']]);
            $row = $own->fetch(PDO::FETCH_ASSOC); $own->closeCursor();
            if (!$row) throw $web ? new CcError(404, 'Gerät nicht gefunden.', 'missing') : new NxError('Gerät nicht gefunden.');
            $app = (string)$row['kind'] === '';
            // eine offene oder übernommene Browser-Sitzung allein soll keine App stilllegen
            if ($app && $web && !$web['fresh']) throw new CcError(403, 'Um ein App-Gerät zu entfernen, melde dich bitte noch einmal an.', 'confirm');
            if (ch_over($db, 'remove', (string)$acc['vrc_id'], CH_REMOVE_PER_HOUR, 3600)) throw new CcError(429, 'Zu viele Entfernungen – später noch einmal.', 'rate');
            $gone = !$app || (int)$row['gone'] === 1;   // Apps, die 410 nicht verstehen, dürfen sich wie bisher wieder anmelden
            ch_locked((string)$acc['vrc_id'], function () use ($db, $acc, $dev, $gone, $app) {
                if ($gone) $db->prepare('INSERT OR IGNORE INTO chat_dev_gone (device_id, vrc_id, at, kind) VALUES (?, ?, ?, ?)')->execute([$dev, $acc['vrc_id'], time(), $app ? '' : 'web']);
                ch_delete_device($db, $dev);
            });
            nw_log($acc['vrc_id'], 'Chat-Gerät entfernt', $acc['vrc_id'], $dev);
            return ['ok' => true] + ($web ? ['gone' => $gone] : []);   // gone = false: diese App kann sich von selbst wieder anmelden
        }
        // ---- Kopplung App ↔ Browser (inc/modules/gcchat.php): die App zeigt den Code, beide Seiten desselben Kontos ----
        case 'pair_open': case 'pair_cancel': case 'pair_put': case 'pair_get':
            require_once __DIR__ . '/gcchat.php';
            return gcc_pair($db, $acc, $a, $in);
    }
    throw new CcError(400, 'Unbekannte Aktion.');
}
