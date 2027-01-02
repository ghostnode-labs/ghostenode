<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Regelmäßige Sicherung EINES Bluesky-Kontos (nur Besitzerin) auf dem eigenen Server – Karte: inc/admin/sky_sicherung_card.php,
 * Lauf: tools/zusatz93.php (Timer, Root-Script server/module/93-zusatz93.sh).
 *
 * Gesichert wird nur, was das AT-Protokoll ohne Anmeldung öffentlich liefert: com.atproto.sync.getRepo (CAR), listBlobs, getBlob – vom PDS
 * aus dem DID-Dokument. Kein Passwort, kein App-Passwort, kein OAuth. Direktnachrichten und private Einstellungen sind nicht dabei.
 *
 * Eigene Umsetzung; zum Verständnis gelesen (keine Code-Übernahme): atproto.com/specs/repository (Commit, MST), atproto.com/specs/sync,
 * atproto.com/specs/data-model (DAG-CBOR, CID, Blob), ipld.io/specs/transport/car/carv1/, ipld.io/specs/codecs/dag-cbor/spec/, RFC 8949.
 * Geprüft wird jede CID (sha2-256) und die DID im Commit; die SIGNATUR des Commits wird nicht geprüft (der Abruf läuft über TLS vom PDS).
 *
 * Mehrere Konten: „Mein Konto“ liegt wie bisher direkt im Ordner, jedes weitere in weitere/<Kennung aus der DID>/ mit denselben Dateien
 * (kein Umzug nötig; eine ältere Fassung übergeht den Unterordner). Alle Funktionen arbeiten im gerade gewählten Konto (skys_with).
 * Gemeinsam sind nur .sperre, auftrag, lauf.json (Reihum) und vorschlag.json. Weitere Konten: Minderjährigenschutz (sky_sicherung_filter.php),
 * Bilder/Videos nur auf Wunsch, eigene Grenze, nicht im Server-Backup; „Mein Konto“ kommt zuerst und sein Platz bleibt ihm.
 *
 * Ablage (0700, Webseiten-Benutzer; Dateien 0600, immer erst temporär, dann umbenannt):
 *   einstellungen.json  schreibt nur die Webseite      stand.json  schreibt nur der Lauf
 *   repo/<Zeit>.car + <Zeit>.json (Zahlen, genannte Blobs)      blobs/<cid>      auftrag, loeschen  Merker
 * Test-Haken (nur im selben Prozess setzbar): $GLOBALS['__sky_http'], '__skys_now', '__skys_clock', '__skys_sleep', '__skys_free',
 * '__skys_max_blob', '__skys_max_car', '__skys_max_refs', '__skys_max_refs_rec', '__skys_limit', '__skys_local' (Attrappen-Server auf 127.0.0.1), dazu die von netguard/atproto_oauth.
 */
require_once __DIR__ . '/atproto_oauth.php';

const SKYS_DIR = '/var/lib/ghostnode-zusatz93';   // neutral: Befehlszeilen und Dateinamen sieht man in der Zentrale
const SKYS_RUN_SECS = 1800;                 // Zeitgrenze je Lauf
const SKYS_RATE = 5000000;                  // höchstens 5 MB/s
const SKYS_MAX_BLOB = 209715200;            // 200 MB je Datei
const SKYS_MAX_CAR = 1073741824;            // 1 GB
const SKYS_FREE_MIN = 10737418240;          // 10 GB bleiben auf der Platte frei
const SKYS_LIMIT_DEF = 20;                  // GB gesamt (Vorgabe)
const SKYS_LIMIT_MAX = 2000;
const SKYS_MAX_BLOCK = 4194304;
const SKYS_MAX_BLOCKS = 2000000;
const SKYS_MAX_REFS = 500000;              // genannte Bilder/Videos je Datei
const SKYS_MAX_REFS_REC = 1000;            // … und je Datensatz
const SKYS_STUCK_DAYS = 3;                 // so viele Tage ohne Fortschritt wegen der Zeit → Hinweis in der Karte
const SKYS_MAX_ITEMS = 200000;              // Werte je CBOR-Block
const SKYS_MAX_ALL_ITEMS = 100000000;       // Werte je Datei beim Durchgehen (gegen Rechenzeit-Fallen)
const SKYS_URL_MAX = 8000;                  // Weiterleitungen mit langer Signatur
const SKYS_ROW_MAX = 25;                    // so viele Fehlschläge nacheinander, dann morgen weiter
const SKYS_DEFECT_DAYS = 5;                 // an so vielen Tagen gescheitert = beim Server defekt
const SKYS_CHECK_PARTS = 30;                // je Tag 1/30 der Dateien nachrechnen
const SKYS_BACKUP_MAX = 2147483648;         // Stände im Server-Backup (gleich: Modul 93)
const SKYS_BACKUP_STANDS = 3;
const SKYS_MAX_DEPTH = 64;
const SKYS_KEEP_DAYS = 30;
const SKYS_KEEP_MONTHS = 12;
const SKYS_BLOB_GRACE = 7776000;            // 90 Tage
const SKYS_RESUME = 600;                    // Pause bis zum Fortsetzen
const SKYS_EXTRA_MAX = 9;                   // dazu „Mein Konto“ = höchstens 10
const SKYS_EXTRA_LIMIT_DEF = 5;             // GB je weiterem Konto
const SKYS_EXTRA_SECS = 600;                // Zeitgrenze je weiterem Konto und Lauf
const SKYS_EXTRA_RESERVE = 2147483648;      // so viel der Gesamtgrenze bleibt immer für „Mein Konto“ frei
const SKYS_EXTRA_FREE = 5368709120;         // weitere Konten brauchen so viel mehr freien Platz
const SKYS_PAUSE = 5;                       // Sekunden zwischen zwei Konten

class SkysError extends RuntimeException {}
/** Platte bzw. Speicher: beendet den Lauf (andere Fehler eines einzelnen Bildes nicht) */
class SkysFatal extends SkysError {}
/** Lauf jetzt beenden, später fortsetzen (Zeitgrenze, Bremse des Servers) bzw. Abbruch von außen (wait < 0) */
class SkysStop extends RuntimeException {
    public function __construct(string $msg, public int $wait = SKYS_RESUME) { parent::__construct($msg); }
}
final class SkysCid { public function __construct(public string $bin) {} }
final class SkysBytes { public function __construct(public string $bin) {} }

// ---------------------------------------------------------------- Ablage
function skys_now(): int { return (int)($GLOBALS['__skys_now'] ?? time()); }
function skys_mono(): float { return isset($GLOBALS['__skys_clock']) ? (float)($GLOBALS['__skys_clock'])() : microtime(true); }
function skys_base(): string { $v = getenv('GN_SKY_SICHERUNG_DIR'); return is_string($v) && $v !== '' ? $v : SKYS_DIR; }
/** Ordner des gewählten Kontos */
function skys_dir(): string { $id = skys_current(); return skys_base() . ($id === '' ? '' : '/weitere/' . $id); }
/** '' = „Mein Konto“ */
function skys_current(): string { return (string)($GLOBALS['__skys_konto'] ?? ''); }
function skys_id(string $did): string { return substr(hash('sha256', $did), 0, 24); }
function skys_id_ok(string $id): bool { return (bool)preg_match('/^[0-9a-f]{24}$/D', $id); }
/** weitere Konten (Ordner mit Einstellungen), feste Reihenfolge */
function skys_extra_ids(): array {
    $o = [];
    foreach ((array)glob(skys_base() . '/weitere/*/einstellungen.json') as $f) if (skys_id_ok($id = basename(dirname($f)))) $o[] = $id;
    sort($o, SORT_STRING);
    return $o;
}
/** $fn im Konto $id ausführen ('' = „Mein Konto“); danach gilt wieder das vorige */
function skys_with(string $id, callable $fn): mixed {
    if ($id !== '' && !skys_id_ok($id)) throw new SkysError('Dieses Konto gibt es nicht.');
    $old = skys_current();
    $GLOBALS['__skys_konto'] = $id;
    try { return $fn(); } finally { $GLOBALS['__skys_konto'] = $old; }
}
/** legt der Server an (Root-Script); ohne Ordner tut nichts etwas */
function skys_ready(): bool { clearstatcache(); $d = skys_base(); return is_dir($d) && is_writable($d); }
function skys_sub(string $name): string {
    $d = skys_dir() . '/' . $name;
    if (!is_dir($d) && !@mkdir($d, 0700) && !is_dir($d)) throw new SkysError('Der Sicherungsordner lässt sich nicht anlegen.');
    return $d;
}
function skys_write(string $path, string $data): void {
    $tmp = dirname($path) . '/.tmp-' . bin2hex(random_bytes(6));
    $old = umask(0077);
    $h = @fopen($tmp, 'xb');
    $ok = $h && fwrite($h, $data) === strlen($data) && skys_sync($h);
    if ($h) fclose($h);
    $ok = $ok && @chmod($tmp, 0600) && @rename($tmp, $path);
    umask($old);
    if (!$ok) { @unlink($tmp); throw new SkysError('Schreiben im Sicherungsordner fehlgeschlagen (Platte voll?).'); }
}
/** wirklich auf die Platte, bevor umbenannt wird (sonst bleiben nach Stromausfall leere Dateien) */
function skys_sync($h): bool { return fflush($h) && (!function_exists('fsync') || fsync($h)); }
function skys_read(string $path): ?array {
    clearstatcache(true, $path);
    $j = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
    return is_array($j) ? $j : null;
}
function skys_cfg(): array {
    return (skys_read(skys_dir() . '/einstellungen.json') ?? []) + ['an' => false, 'did' => '', 'handle' => '', 'name' => '', 'limit_gb' => SKYS_LIMIT_DEF, 'an_seit' => 0, 'klein_stand' => '', 'vorschlag' => null, 'notiz' => '', 'bilder' => false, 'versteckt' => false];
}
function skys_cfg_save(array $c): void { skys_write(skys_dir() . '/einstellungen.json', (string)json_encode($c, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)); }
function skys_stand(): array {
    return (skys_read(skys_dir() . '/stand.json') ?? []) + ['letzter_ok' => 0, 'letzter_lauf' => 0, 'fehler' => '', 'fehler_zeit' => 0, 'geschrumpft' => false, 'geschrumpft_zeit' => 0,
        'ref_n' => null, 'ref_bytes' => null, 'ref_zeit' => '', 'klein_genutzt' => '', 'geprueft_tag' => '', 'fehlversuche' => [], 'defekt' => 0, 'offen' => 0, 'fehlend' => 0, 'zu_gross' => 0, 'blobs_n' => 0, 'bytes' => 0, 'unbenutzt' => [], 'abgelehnt' => false, 'zeit_tage' => 0, 'zeit_tag' => ''];
}
function skys_stand_save(array $s): void { skys_write(skys_dir() . '/stand.json', (string)json_encode($s, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)); }

/** Sperre für Lauf bzw. Löschen; null = läuft gerade */
function skys_lock() {
    $h = @fopen(skys_base() . '/.sperre', 'c');
    if (!$h) throw new SkysError('Der Sicherungsordner ist nicht beschreibbar.');
    @chmod(skys_base() . '/.sperre', 0600);
    if (!flock($h, LOCK_EX | LOCK_NB)) { fclose($h); return null; }
    return $h;
}
function skys_running(): bool {
    if (!skys_ready()) return false;
    $h = skys_lock();
    if ($h === null) return true;
    flock($h, LOCK_UN); fclose($h);
    return false;
}
/** Auftrag für den Dienst (Knopf bzw. Fortsetzen) – die Seite wartet nicht. $konten: 'ich' bzw. Kennungen; wartende bleiben erhalten */
function skys_request(string $grund = 'knopf', int $nichtVor = 0, ?array $konten = null): void {
    $konten ??= [skys_current() ?: 'ich'];
    $old = skys_request_pending();
    if ($old) {
        $konten = array_values(array_unique(array_merge((array)($old['konten'] ?? ['ich']), $konten)));
        if (($old['grund'] ?? '') !== 'weiter') $grund = (string)$old['grund'];
        $nichtVor = min($nichtVor, (int)($old['nicht_vor'] ?? 0));
    }
    skys_write(skys_base() . '/auftrag', (string)json_encode(['grund' => $grund, 'nicht_vor' => $nichtVor, 'konten' => $konten]));
}
function skys_request_pending(): ?array { return skys_ready() ? skys_read(skys_base() . '/auftrag') : null; }

/** gespeicherte Stände, älteste zuerst → ['20270101-140500' => Pfad ohne Endung] */
function skys_stands(): array {
    $o = [];
    foreach ((array)glob(skys_dir() . '/repo/*.car') as $f) if (preg_match('/^(\d{8}-\d{6})\.car$/D', basename($f), $m)) $o[$m[1]] = substr($f, 0, -4);
    ksort($o, SORT_STRING);
    return $o;
}
/** Beiwerk eines Standes, nur vollständig und in der erwarteten Form (eine verfälschte Datei zählt wie keine) */
function skys_meta(string $path): ?array {
    $j = skys_read($path);
    if (!$j || !is_string($j['did'] ?? null) || !is_string($j['rev'] ?? null) || !is_array($j['blobs'] ?? null)) return null;
    foreach (['n', 'bytes', 'posts', 'likes', 'follows'] as $k) if (!is_int($j[$k] ?? null)) return null;
    return $j;
}
function skys_newest(): ?array {
    $s = skys_stands();
    while ($s) {
        $base = array_pop($s);
        $j = skys_meta($base . '.json');
        if ($j) return ['zeit' => basename($base), 'base' => $base] + $j;
    }
    return null;
}
/** Bytes aller gesicherten Dateien */
function skys_used(): int {
    $n = 0;
    foreach (array_merge((array)glob(skys_dir() . '/repo/*'), (array)glob(skys_dir() . '/blobs/*')) as $f) $n += (int)@filesize($f);
    return $n;
}
/** passen die neuesten Stände nicht alle ins Server-Backup? */
function skys_backup_short(): bool {
    $sum = 0;
    foreach (array_slice(array_values(skys_stands()), -SKYS_BACKUP_STANDS) as $base) $sum += (int)@filesize($base . '.car');
    return $sum > SKYS_BACKUP_MAX;
}
function skys_blob_name(string $n): bool { return (bool)preg_match('/^b[a-z2-7]{58}$/D', $n); }

/** alles des gewählten Kontos löschen (Aufrufer hält die Sperre); andere Konten bleiben */
function skys_wipe(): void {
    $d = skys_dir();
    foreach (['repo', 'blobs'] as $s) {
        foreach ((array)glob("$d/$s/{,.}*", GLOB_BRACE) as $f) if (is_file($f) || is_link($f)) @unlink($f);
        @rmdir("$d/$s");
    }
    foreach ((array)glob("$d/.tmp-*") as $f) @unlink($f);
    foreach (['einstellungen.json', 'stand.json', 'loeschen'] as $f) @unlink("$d/$f");
    if (skys_current() !== '') { @rmdir($d); @rmdir(dirname($d)); }
    elseif (!skys_extra_ids()) foreach (['auftrag', 'lauf.json', 'vorschlag.json'] as $f) @unlink("$d/$f");
}
/** Knopf „Sicherung löschen“ → true = sofort gelöscht, false = ein Lauf wird abgebrochen und löscht dann */
function skys_delete(): bool {
    $h = skys_lock();
    if ($h === null) { skys_write(skys_dir() . '/loeschen', '1'); skys_request('loeschen'); return false; }
    skys_wipe(); flock($h, LOCK_UN); fclose($h);
    return true;
}
/** wirklich alles: alle weiteren Konten und „Mein Konto“ */
function skys_delete_all(): bool {
    $now = true;
    foreach (array_merge(skys_extra_ids(), ['']) as $id) $now = skys_with($id, 'skys_delete') && $now;
    foreach (['vorschlag.json', 'lauf.json'] as $f) @unlink(skys_base() . '/' . $f);   // auch während eines Laufs sofort
    return $now;
}
/** vorgemerkte Löschungen ausführen (Aufrufer hält die Sperre): weitere Konten zuerst, dann „Mein Konto“ → Zeilen fürs Protokoll */
function skys_sweep(): array {
    $done = [];
    foreach (array_merge(skys_extra_ids(), ['']) as $id)
        skys_with($id, function () use (&$done) { if (is_file(skys_dir() . '/loeschen')) { skys_wipe(); $done[] = 'Sicherung gelöscht'; } });
    // nichts mehr da: auch die gemeinsamen Merker weg (z. B. „Alles löschen“, während „Mein Konto“ lief)
    if (!is_file(skys_base() . '/einstellungen.json') && !skys_extra_ids()) foreach (['auftrag', 'lauf.json', 'vorschlag.json'] as $f) @unlink(skys_base() . '/' . $f);
    return $done;
}
/** Bytes aller Konten */
function skys_used_extras(string $ohne = ''): int {
    $n = 0;
    foreach (skys_extra_ids() as $id) if ($id !== $ohne) $n += skys_with($id, 'skys_used');
    return $n;
}
/**
 * Platz des gewählten Kontos in Bytes (Obergrenze für seine Dateien). „Mein Konto“: die Gesamtgrenze – weitere Konten zählen dort NICHT mit.
 * Weitere: ihre eigene Grenze, aber nie mehr, als nach „Mein Konto“ (samt Reserve) und den anderen weiteren übrig ist.
 */
function skys_limit(): int {
    $total = (int)($GLOBALS['__skys_limit'] ?? max(1, min(SKYS_LIMIT_MAX, (int)skys_with('', 'skys_cfg')['limit_gb'])) * 1073741824);
    $id = skys_current();
    if ($id === '') return $total;
    $own = (int)($GLOBALS['__skys_limit_extra'] ?? max(1, min(SKYS_LIMIT_MAX, (int)skys_cfg()['limit_gb'])) * 1073741824);
    $rest = $total - min(SKYS_EXTRA_RESERVE, intdiv($total, 4)) - skys_with('', 'skys_used') - skys_used_extras($id);
    return max(0, min($own, $rest));
}

// ---------------------------------------------------------------- CID
const SKYS_B32 = 'abcdefghijklmnopqrstuvwxyz234567';
function skys_b32(string $bin): string {
    $o = ''; $buf = 0; $bits = 0;
    for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
        $buf = (($buf << 8) | ord($bin[$i])) & 0xffff; $bits += 8;
        while ($bits >= 5) { $bits -= 5; $o .= SKYS_B32[($buf >> $bits) & 31]; }
    }
    if ($bits > 0) $o .= SKYS_B32[($buf << (5 - $bits)) & 31];
    return $o;
}
function skys_b32_dec(string $s): string {
    $o = ''; $buf = 0; $bits = 0;
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $v = strpos(SKYS_B32, $s[$i]);
        if ($v === false) return '';
        $buf = (($buf << 5) | $v) & 0xffff; $bits += 5;
        if ($bits >= 8) { $bits -= 8; $o .= chr(($buf >> $bits) & 255); }
    }
    return $o;
}
/** binäre CIDv1 mit sha2-256: 01 codec 12 20 <32 Byte> → [codec, digest] oder null */
function skys_cid_parse(string $bin): ?array {
    if (strlen($bin) !== 36 || $bin[0] !== "\x01" || $bin[2] !== "\x12" || $bin[3] !== "\x20" || ($bin[1] !== "\x71" && $bin[1] !== "\x55")) return null;
    return [ord($bin[1]), substr($bin, 4)];
}
function skys_cid_str(string $bin): string { return 'b' . skys_b32($bin); }
/** Blob-CID (raw) als Text → sha256 oder '' – nur die kanonische Schreibweise (sie ist der Dateiname) */
function skys_blob_digest(string $cid): string {
    if (!skys_blob_name($cid)) return '';
    $bin = skys_b32_dec(substr($cid, 1));
    $p = skys_cid_parse($bin);
    return $p && $p[0] === 0x55 && skys_cid_str($bin) === $cid ? $p[1] : '';
}

// ---------------------------------------------------------------- DAG-CBOR (nur was DAG-CBOR erlaubt; enge Grenzen)
function skys_cbor(string $b, ?int &$items = null): mixed {
    $i = 0; $items = 0;
    $v = skys_cbor_item($b, $i, 0, $items);
    if ($i !== strlen($b)) throw new SkysError('Daten hinter dem Wert (CBOR).');
    return $v;
}
function skys_cbor_item(string $b, int &$i, int $depth, int &$items): mixed {
    $len = strlen($b);
    if ($depth > SKYS_MAX_DEPTH) throw new SkysError('Zu tief verschachtelt (CBOR).');
    if (++$items > SKYS_MAX_ITEMS) throw new SkysError('Zu viele Werte in einem Block (CBOR).');
    if ($i >= $len) throw new SkysError('Abgeschnittene Daten (CBOR).');
    $h = ord($b[$i++]); $major = $h >> 5; $info = $h & 31;
    if ($major === 7) {
        if ($info === 20) return false;
        if ($info === 21) return true;
        if ($info === 22) return null;
        if ($info === 27 && $i + 8 <= $len) { $f = unpack('E', substr($b, $i, 8))[1]; $i += 8; return $f; }
        throw new SkysError('Unerlaubter Wert (CBOR).');
    }
    if ($info < 24) $val = $info;
    elseif ($info <= 27) {
        $n = 1 << ($info - 24);
        if ($i + $n > $len) throw new SkysError('Abgeschnittene Daten (CBOR).');
        $val = 0;
        for ($k = 0; $k < $n; $k++) { if ($val > (PHP_INT_MAX >> 8)) throw new SkysError('Zahl zu groß (CBOR).'); $val = ($val << 8) | ord($b[$i++]); }
    } else throw new SkysError('Unbestimmte Länge ist nicht erlaubt (CBOR).');
    switch ($major) {
        case 0: return $val;
        case 1: return -1 - $val;
        case 2: case 3:
            if ($val > $len - $i) throw new SkysError('Länge größer als die Daten (CBOR).');
            $s = substr($b, $i, $val); $i += $val;
            return $major === 2 ? new SkysBytes($s) : $s;
        case 4:
            if ($val > $len - $i) throw new SkysError('Liste länger als die Daten (CBOR).');
            $a = [];
            for ($k = 0; $k < $val; $k++) $a[] = skys_cbor_item($b, $i, $depth + 1, $items);
            return $a;
        case 5:
            if ($val > intdiv($len - $i, 2)) throw new SkysError('Zuordnung länger als die Daten (CBOR).');
            $a = [];
            for ($k = 0; $k < $val; $k++) {
                $key = skys_cbor_item($b, $i, $depth + 1, $items);
                if (!is_string($key)) throw new SkysError('Schlüssel ist kein Text (CBOR).');
                $a[$key] = skys_cbor_item($b, $i, $depth + 1, $items);
            }
            return $a;
        default:   // 6: nur Tag 42 = CID (Bytes mit führender 0)
            if ($val !== 42) throw new SkysError('Unerlaubte Kennzeichnung (CBOR).');
            $c = skys_cbor_item($b, $i, $depth + 1, $items);
            if (!$c instanceof SkysBytes || ($c->bin[0] ?? '') !== "\0" || !skys_cid_parse(substr($c->bin, 1))) throw new SkysError('Ungültige CID (CBOR).');
            return new SkysCid(substr($c->bin, 1));
    }
}

// ---------------------------------------------------------------- CAR v1
/** Datei lesen, JEDEN Block nachrechnen, Commit und Baum prüfen. Blöcke bleiben auf der Platte (im Speicher nur Lage je sha256). */
final class SkysCar {
    private $h;
    private array $idx = [];
    private int $items = 0;
    private int $read = 0;
    private int $size = 0;
    private $stop;
    public string $rev = '';
    private string $root = '';
    private string $data = '';

    public function __construct(string $path, string $did, ?callable $stop = null) {
        $this->stop = $stop;
        $this->h = @fopen($path, 'rb');
        if (!$this->h) throw new SkysError('Sicherungsdatei nicht lesbar.');
        $size = $this->size = (int)fstat($this->h)['size'];
        $hl = $this->varint();
        if ($hl === null || $hl < 1 || $hl > 65536) throw new SkysError('Keine gültige CAR-Datei (Kopf).');
        $head = skys_cbor($this->bytes($hl));
        if (!is_array($head) || ($head['version'] ?? null) !== 1 || !is_array($head['roots'] ?? null) || count($head['roots']) !== 1 || !$head['roots'][0] instanceof SkysCid)
            throw new SkysError('Keine gültige CAR-Datei (Version/Wurzel).');
        $this->root = $head['roots'][0]->bin;
        $n = 0;
        while (($l = $this->varint()) !== null) {
            if ($l < 37 || $l > SKYS_MAX_BLOCK + 36 || ++$n > SKYS_MAX_BLOCKS) throw new SkysError('Ungültiger Block in der CAR-Datei.');
            $cid = skys_cid_parse($this->bytes(36));
            if (!$cid || $cid[0] !== 0x71) throw new SkysError('Unbekannte CID in der CAR-Datei.');
            $off = ftell($this->h);
            if ($off + $l - 36 > $size) throw new SkysError('Die CAR-Datei ist abgeschnitten.');
            $d = $this->bytes($l - 36);
            if (!hash_equals($cid[1], hash('sha256', $d, true))) throw new SkysError('Ein Block passt nicht zu seiner Prüfsumme – Datei verworfen.');
            $this->idx[$cid[1]] = ($off << 32) | ($l - 36);
            if ($n % 500 === 0) $this->halt();
        }
        $c = $this->block($this->root);
        if (!is_array($c) || ($c['did'] ?? null) !== $did) throw new SkysError('Die Sicherung gehört nicht zum eingetragenen Konto – verworfen.');
        if (!in_array($c['version'] ?? null, [2, 3], true) || !is_string($c['rev'] ?? null) || !preg_match('/^[2-7a-z]{13}$/D', $c['rev']) || !($c['data'] ?? null) instanceof SkysCid)
            throw new SkysError('Der Commit in der CAR-Datei ist ungültig.');
        $this->rev = $c['rev'];
        $this->data = $c['data']->bin;
    }
    public function __destruct() { if (is_resource($this->h)) fclose($this->h); }
    public function root(): string { return skys_cid_str($this->root); }

    private function varint(): ?int {
        $v = 0;
        for ($s = 0; $s < 35; $s += 7) {
            $c = fgetc($this->h);
            if ($c === false) { if ($s === 0) return null; break; }
            $v |= (ord($c) & 127) << $s;
            if (!(ord($c) & 128)) return $v;
        }
        throw new SkysError('Keine gültige CAR-Datei (Länge).');
    }
    private function bytes(int $n): string {
        $d = '';
        while (strlen($d) < $n) { $x = fread($this->h, $n - strlen($d)); if ($x === false || $x === '') throw new SkysError('Die CAR-Datei ist abgeschnitten.'); $d .= $x; }
        return $d;
    }
    private function block(string $cid): mixed {
        $p = skys_cid_parse($cid);
        $at = $p ? ($this->idx[$p[1]] ?? null) : null;
        if ($at === null || $p[0] !== 0x71) throw new SkysError('In der CAR-Datei fehlt ein Block – unvollständig, verworfen.');
        fseek($this->h, $at >> 32);
        // derselbe große Block darf nicht beliebig oft gelesen werden
        if (($this->read += $at & 0xffffffff) > 3 * $this->size + 67108864) throw new SkysError('Die CAR-Datei verweist übermäßig oft auf dieselben Daten – verworfen.');
        $n = 0;
        $v = skys_cbor($this->bytes($at & 0xffffffff), $n);
        if (($this->items += $n) > SKYS_MAX_ALL_ITEMS) throw new SkysError('Die CAR-Datei ist zu aufwendig zum Prüfen – verworfen.');
        if ($n > 1000 || ($this->items & 1023) < $n) $this->halt();
        return $v;
    }
    private function halt(): void { if ($this->stop && ($why = ($this->stop)()) !== '') skys_halt($why); }
    /** alle Einträge in Baum-Reihenfolge → [„sammlung/schlüssel“, Datensatz] */
    public function records(): Generator {
        $seen = [];
        yield from $this->node($this->data, 0, $seen);
    }
    private function node(string $cid, int $depth, array &$seen): Generator {
        if ($depth > SKYS_MAX_DEPTH || isset($seen[$cid])) throw new SkysError('Der Baum der CAR-Datei ist ungültig.');
        $seen[$cid] = true;
        $n = $this->block($cid);
        if (!is_array($n) || !is_array($n['e'] ?? null)) throw new SkysError('Der Baum der CAR-Datei ist ungültig.');
        if (($n['l'] ?? null) instanceof SkysCid) yield from $this->node($n['l']->bin, $depth + 1, $seen);
        $prev = '';
        foreach ($n['e'] as $e) {
            $p = $e['p'] ?? null; $k = $e['k'] ?? null; $v = $e['v'] ?? null;
            if (!is_int($p) || $p < 0 || $p > strlen($prev) || !$k instanceof SkysBytes || !$v instanceof SkysCid) throw new SkysError('Der Baum der CAR-Datei ist ungültig.');
            $key = substr($prev, 0, $p) . $k->bin;
            if (strlen($key) > 1024 || !preg_match('#^[A-Za-z0-9._~:-]+/[A-Za-z0-9._~:-]+$#D', $key)) throw new SkysError('Ungültiger Eintrag in der CAR-Datei.');
            $prev = $key;
            $rec = $this->block($v->bin);
            if (!is_array($rec)) throw new SkysError('Ungültiger Datensatz in der CAR-Datei.');
            yield [$key, $rec];
            if (($e['t'] ?? null) instanceof SkysCid) yield from $this->node($e['t']->bin, $depth + 1, $seen);
        }
    }
}
/** Blob-Verweise eines Datensatzes → [cid => Art] */
function skys_blob_refs(mixed $v, array &$out, int $depth = 0): void {
    if (!is_array($v) || $depth > SKYS_MAX_DEPTH) return;
    $cid = '';
    if (($v['$type'] ?? null) === 'blob' && ($v['ref'] ?? null) instanceof SkysCid) $cid = skys_cid_str($v['ref']->bin);
    elseif (is_string($v['cid'] ?? null) && is_string($v['mimeType'] ?? null) && count($v) === 2) $cid = $v['cid'];   // alte Form
    if ($cid !== '') { if (skys_blob_digest($cid) !== '') $out[$cid] = is_string($v['mimeType'] ?? null) ? mb_substr($v['mimeType'], 0, 100) : ''; return; }
    foreach ($v as $x) skys_blob_refs($x, $out, $depth + 1);
}
/**
 * vollständige Prüfung → ['rev', 'root', 'n', 'posts', 'likes', 'follows', 'blobs' => [cid => Art], 'profil' => Datensatz, 'gesperrt' => [cid => true]]
 * $gesperrt: fn(Datensatz): bool – Bilder/Videos dieser Datensätze stehen in 'gesperrt' (und nicht in 'blobs')
 */
function skys_car_check(string $path, string $did, ?callable $stop = null, ?callable $gesperrt = null): array {
    $car = new SkysCar($path, $did, $stop);
    $z = ['n' => 0, 'posts' => 0, 'likes' => 0, 'follows' => 0];
    $by = ['app.bsky.feed.post' => 'posts', 'app.bsky.feed.like' => 'likes', 'app.bsky.graph.follow' => 'follows'];
    $blobs = []; $no = []; $profil = [];
    $max = (int)($GLOBALS['__skys_max_refs'] ?? SKYS_MAX_REFS); $maxRec = (int)($GLOBALS['__skys_max_refs_rec'] ?? SKYS_MAX_REFS_REC);
    foreach ($car->records() as [$key, $rec]) {
        if (++$z['n'] % 200 === 0 && $stop && ($why = $stop()) !== '') skys_halt($why);
        $col = strstr($key, '/', true);
        if (isset($by[$col])) $z[$by[$col]]++;
        if ($key === 'app.bsky.actor.profile/self') $profil = $rec;
        $own = [];
        skys_blob_refs($rec, $own);
        if (count($own) > $maxRec) throw new SkysError('Die CAR-Datei nennt zu viele Bilder und Videos – verworfen.');
        if ($own && $gesperrt && $gesperrt($rec)) $no += array_fill_keys(array_keys($own), true);
        $blobs += $own;
        if (count($blobs) > $max) throw new SkysError('Die CAR-Datei nennt zu viele Bilder und Videos – verworfen.');
    }
    return ['rev' => $car->rev, 'root' => $car->root()] + $z + ['blobs' => array_diff_key($blobs, $no), 'profil' => $profil, 'gesperrt' => $no];
}

// ---------------------------------------------------------------- lesbare Fassung
function skys_post_row(string $did, string $key, array $r): array {
    $links = []; $media = []; $quote = '';
    foreach ((array)($r['facets'] ?? []) as $f) foreach ((array)($f['features'] ?? []) as $x) if (is_string($x['uri'] ?? null)) $links[$x['uri']] = true;
    $embed = function ($e) use (&$embed, &$links, &$media, &$quote) {
        if (!is_array($e)) return;
        if (is_string($e['external']['uri'] ?? null)) $links[$e['external']['uri']] = true;
        $items = isset($e['images']) ? (array)$e['images'] : (isset($e['video']) ? [['image' => $e['video'], 'alt' => $e['alt'] ?? '']] : []);
        foreach ($items as $m) {
            $refs = [];
            skys_blob_refs($m['image'] ?? null, $refs);
            foreach ($refs as $cid => $mime) $media[] = ['datei' => 'blobs/' . $cid, 'art' => $mime, 'beschreibung' => is_string($m['alt'] ?? null) ? $m['alt'] : ''];
        }
        if (is_string($e['record']['uri'] ?? null)) $quote = $e['record']['uri'];
        if (is_string($e['record']['record']['uri'] ?? null)) $quote = $e['record']['record']['uri'];
        if (isset($e['media'])) $embed($e['media']);
    };
    $embed($r['embed'] ?? null);
    $s = fn($v) => is_string($v) ? $v : '';
    return ['uri' => 'at://' . $did . '/' . $key, 'zeit' => $s($r['createdAt'] ?? null), 'text' => $s($r['text'] ?? null), 'links' => array_map('strval', array_keys($links)), 'medien' => $media,
        'antwort_auf' => $s($r['reply']['parent']['uri'] ?? null), 'zitat' => $quote];
}
/** beitraege.json aus einem CAR stückweise ausgeben */
function skys_posts_json(SkysCar $car, string $did, callable $out): void {
    $out("[");
    $first = true;
    foreach ($car->records() as [$key, $rec]) {
        if (!str_starts_with($key, 'app.bsky.feed.post/')) continue;
        try { $row = skys_post_row($did, $key, $rec); }
        catch (Error $e) { $row = ['uri' => 'at://' . $did . '/' . $key, 'fehler' => 'Datensatz hat eine unerwartete Form – steht vollständig im CAR.']; }
        $out(($first ? "\n" : ",\n") . json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $first = false;
    }
    $out("\n]\n");
}

// ---------------------------------------------------------------- Abruf (SSRF-Schutz wie net_fetch, aber auf die Platte und gedrosselt)
/**
 * GET → ['code', 'headers', 'body' (nur ohne $sink, höchstens $max), 'bytes'] . $sink: offene Datei für die Antwort bei 200.
 * $stop(): string – Grund zum Abbrechen ('' = weiter); $max überschritten → SkysError.
 */
function skys_http(string $url, $sink, int $max, ?callable $stop = null): array {
    $o = ['schemes' => ['https'], 'ports' => [443], 'max_url' => SKYS_URL_MAX];
    if (!empty($GLOBALS['__skys_local'])) $o = ['schemes' => ['http', 'https'], 'allow_local' => true, 'max_url' => SKYS_URL_MAX];
    for ($hop = 0; $hop <= 3; $hop++) {
        try { [, $host, $port, $ip] = net_target($url, $o); }
        catch (NetGuardError $e) { throw new SkysError('Server-Adresse abgelehnt: ' . $e->getMessage()); }
        $r = isset($GLOBALS['__sky_http']) ? skys_http_fake($url, $ip, $sink, $max, $stop) : skys_http_curl($url, $host, $port, $ip, $sink, $max, $stop);
        if (in_array($r['code'], [301, 302, 303, 307, 308], true) && !empty($r['headers']['location'])) { $url = net_join($url, $r['headers']['location']); continue; }
        return $r;
    }
    throw new SkysError('Zu viele Weiterleitungen.');
}
function skys_http_fake(string $url, string $ip, $sink, int $max, ?callable $stop): array {
    if ($stop && ($why = $stop()) !== '') skys_halt($why);
    $r = (array)($GLOBALS['__sky_http'])($url, $ip);
    $r += ['code' => 0, 'headers' => [], 'body' => ''];
    if ($stop && ($why = $stop()) !== '') skys_halt($why);
    if (strlen($r['body']) > $max) throw new SkysError('Datei größer als erlaubt.');
    $n = strlen($r['body']);
    if ($sink !== null && $r['code'] === 200) { if (fwrite($sink, $r['body']) !== $n) throw new SkysFatal('Schreiben fehlgeschlagen (Platte voll?).'); $r['body'] = ''; }
    return ['code' => (int)$r['code'], 'headers' => $r['headers'], 'body' => $r['body'], 'bytes' => $n];
}
function skys_halt(string $why): never { throw new SkysStop($why, $why === 'zeit' ? SKYS_RESUME : -1); }
function skys_http_curl(string $url, string $host, int $port, string $ip, $sink, int $max, ?callable $stop): array {
    $hdr = []; $body = ''; $n = 0; $why = ''; $over = false; $wfail = false; $last = 0.0;
    $ch = curl_init($url);
    $check = function () use ($stop, &$why, &$last): bool {
        if ($stop && $why === '' && microtime(true) - $last >= 1) { $last = microtime(true); $why = $stop(); }
        return $why !== '';
    };
    curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => SKYS_RUN_SECS, CURLOPT_LOW_SPEED_LIMIT => 1000, CURLOPT_LOW_SPEED_TIME => 30,
        CURLOPT_NOSIGNAL => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
        CURLOPT_PROXY => '', CURLOPT_USERAGENT => 'GhostNode-Sicherung/1', CURLOPT_MAX_RECV_SPEED_LARGE => SKYS_RATE,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdr) { if (str_starts_with($h, 'HTTP/')) $hdr = []; $p = strpos($h, ':'); if ($p !== false) $hdr[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1)); return strlen($h); },
        CURLOPT_WRITEFUNCTION => function ($c, $d) use ($sink, $max, &$body, &$n, &$over, &$wfail, $check) {
            if ($check()) return 0;
            $n += strlen($d);
            if ($n > $max) { $over = true; return 0; }
            if ($sink === null) $body .= $d;
            elseif ((int)curl_getinfo($c, CURLINFO_RESPONSE_CODE) !== 200) { if (strlen($body) < 4096) $body .= $d; }   // nur für den Fehlercode
            elseif (fwrite($sink, $d) !== strlen($d)) { $wfail = true; return 0; }
            return strlen($d);
        },
        CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => function () use ($check) { return $check() ? 1 : 0; }]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $ok === false ? curl_error($ch) : '';
    curl_close($ch);
    if ($why !== '') skys_halt($why);
    if ($over) throw new SkysError('Datei größer als erlaubt.');
    if ($wfail) throw new SkysFatal('Schreiben fehlgeschlagen (Platte voll?).');
    if ($ok === false) throw new SkysError('Verbindung zum Server fehlgeschlagen' . ($err !== '' ? ' (' . mb_substr($err, 0, 120) . ')' : '') . '.');
    return ['code' => $code, 'headers' => $hdr, 'body' => $body, 'bytes' => $n];
}
function skys_sleep(float $s): void { if ($s <= 0) return; if (isset($GLOBALS['__skys_sleep'])) ($GLOBALS['__skys_sleep'])($s); else usleep((int)($s * 1e6)); }
/** Wartezeit aus Retry-After bzw. ratelimit-reset (Sekunden) */
function skys_retry_after(array $h): int {
    $v = trim((string)($h['retry-after'] ?? ''));
    if (preg_match('/^\d{1,9}$/D', $v)) $w = (int)$v;
    elseif ($v !== '' && ($t = strtotime($v)) !== false) $w = $t - skys_now();
    elseif (preg_match('/^\d{9,11}$/D', (string)($h['ratelimit-reset'] ?? ''))) $w = (int)$h['ratelimit-reset'] - skys_now();
    else $w = SKYS_RESUME;
    return max(1, min(86400, $w));
}
/** Abruf mit 429-Behandlung und Drosselung über den ganzen Lauf; $sink wird vor jedem Versuch geleert */
function skys_get(array &$run, string $url, $sink, int $max): array {
    for ($try = 0; ; $try++) {
        if ($sink !== null) { rewind($sink); ftruncate($sink, 0); }
        $t = skys_mono();
        $r = skys_http($url, $sink, $max, $run['stop']);
        skys_sleep($r['bytes'] / SKYS_RATE - (skys_mono() - $t));
        if ($r['code'] !== 429 && !($r['code'] === 503 && isset($r['headers']['retry-after']))) return $r;
        $w = skys_retry_after($r['headers']);
        if ($try >= 2 || $w > 60 || skys_mono() + $w >= $run['deadline']) throw new SkysStop('bremse', max($w, 60));
        skys_sleep($w);
    }
}

// ---------------------------------------------------------------- Lauf
function skys_free(): float { return isset($GLOBALS['__skys_free']) ? (float)$GLOBALS['__skys_free'] : (float)(@disk_free_space(skys_dir()) ?: 0); }
/** höchstens so groß darf die nächste Datei werden (Gesamtgrenze, Einzelgrenze, 10 GB frei) */
function skys_room(array $run, int $single): int {
    $free = skys_free() - SKYS_FREE_MIN - (skys_current() === '' ? 0 : SKYS_EXTRA_FREE);
    if ($free <= 1048576) throw new SkysError('Zu wenig freier Platz auf dem Server (mindestens 10 GB müssen frei bleiben).');
    $rest = $run['limit'] - $run['used'];
    if ($rest <= 0) throw new SkysError('Die Speichergrenze der Sicherung ist erreicht – Grenze erhöhen oder Sicherung löschen.');
    return (int)min($single, $rest, $free);
}
function skys_xrpc(array &$run, string $method, array $q): ?array {
    $r = skys_get($run, $run['pds'] . '/xrpc/' . $method . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986), null, 1048576);
    $j = $r['code'] === 200 ? json_decode($r['body'], true) : null;
    return is_array($j) ? $j : null;
}
/** Schrumpf-Schutz, bei JEDEM Lauf: der neueste Stand gegen den letzten normalen. Leer oder weniger als die Hälfte → nichts Älteres löschen */
function skys_shrink(array &$st, array $meta): void {
    $n = $st['ref_n']; $bytes = $st['ref_bytes'];
    if ($n === null || $bytes === null) {   // Stand-Datei fehlt: der größte vorhandene Stand desselben Kontos ist der Maßstab
        $n = (int)$meta['n']; $bytes = (int)$meta['bytes'];
        $files = array_merge(array_map(fn($b) => $b . '.json', array_values(skys_stands())), array_map(fn($b) => $b . '.json.defekt', array_values(skys_defect_stands())));
        foreach ($files as $f) {
            $j = skys_meta($f);
            if ($j && $j['did'] === $meta['did']) { $n = max($n, (int)($j['n'] ?? 0)); $bytes = max($bytes, (int)($j['bytes'] ?? 0)); }
        }
        // auch die Dateigrößen selbst: ein unlesbares Beiwerk darf den Maßstab nicht kleiner machen
        foreach ((array)glob(skys_dir() . '/repo/*') as $f) if (preg_match('/\.car(\.defekt)?$/D', $f)) $bytes = max($bytes, (int)@filesize($f));
    }
    if (($n > 0 && (int)$meta['n'] * 2 < $n) || ($bytes > 0 && (int)$meta['bytes'] * 2 < $bytes)) {
        if (!$st['geschrumpft']) $st['geschrumpft_zeit'] = skys_now();
        if ($st['ref_n'] === null) $st['ref_zeit'] = (string)$meta['zeit'];   // Maßstab neu ermittelt: ein älterer Stand darf ihn später nicht senken
        $st['geschrumpft'] = true; $st['ref_n'] = $n; $st['ref_bytes'] = $bytes;
    } else {
        $st['geschrumpft'] = false;
        // wird der neueste beiseitegelegt, macht ein älterer den Maßstab nicht kleiner (größer darf er immer werden)
        if ($st['ref_n'] === null || strcmp((string)$meta['zeit'], (string)$st['ref_zeit']) >= 0) { $st['ref_n'] = (int)$meta['n']; $st['ref_bytes'] = (int)$meta['bytes']; $st['ref_zeit'] = (string)$meta['zeit']; }
        else { $st['ref_n'] = max((int)$st['ref_n'], (int)$meta['n']); $st['ref_bytes'] = max((int)$st['ref_bytes'], (int)$meta['bytes']); }
    }
}
/** ist die neueste Sicherungsdatei unversehrt? $full = alles nachrechnen, sonst nur die Größe */
function skys_newest_ok(array $n, bool $full, ?callable $stop = null): bool {
    clearstatcache();
    if ((int)@filesize($n['base'] . '.car') !== (int)($n['bytes'] ?? -1)) return false;
    if (!$full) return true;
    $h = @hash_file('sha256', $n['base'] . '.car');
    if ($h === false) throw new SkysFatal('Ein gesicherter Stand ist nicht lesbar.');
    return hash_equals((string)($n['sha256'] ?? ''), $h);
}
/** vorhandene Dateien prüfen: neuester Stand immer nach Größe, einmal am Tag ganz, dazu 1/30 der Bilder/Videos. Beschädigtes wird neu geholt */
function skys_verify(array &$run, array &$st): void {
    $d = skys_dir();
    $today = gmdate('Ymd', skys_now());
    $daily = $st['geprueft_tag'] !== $today;
    while ($n = skys_newest()) {
        if (skys_newest_ok($n, $daily, $run['stop'])) break;
        if (!@rename($n['base'] . '.json', $n['base'] . '.json.defekt')) throw new SkysFatal('Umbenennen im Sicherungsordner fehlgeschlagen.');
        @rename($n['base'] . '.car', $n['base'] . '.car.defekt');
        $daily = true;
    }
    if (!$daily) return;
    $part = (int)(skys_now() / 86400) % SKYS_CHECK_PARTS;
    foreach ((array)glob("$d/blobs/b*") as $f) {
        $c = basename($f);
        if (!skys_blob_name($c) || crc32($c) % SKYS_CHECK_PARTS !== $part) continue;
        if (($why = ($run['stop'])()) !== '') skys_halt($why);
        if (!hash_equals(skys_blob_digest($c), (string)hash_file('sha256', $f, true))) @rename($f, $f . '.defekt');
    }
    $st['geprueft_tag'] = $today;
}
/** Fehlercodes des Servers für getRepo in klarem Deutsch */
function skys_repo_error(array $r): string {
    $code = json_decode((string)($r['body'] ?? ''), true)['error'] ?? '';
    return match ($code) {
        'RepoTakendown' => 'Das Konto ist beim Server gesperrt – die vorhandene Sicherung bleibt.',
        'RepoSuspended' => 'Das Konto ist beim Server vorübergehend gesperrt – die vorhandene Sicherung bleibt.',
        'RepoDeactivated' => 'Das Konto ist deaktiviert – die vorhandene Sicherung bleibt.',
        'RepoNotFound' => 'Der Server kennt dieses Konto nicht mehr – die vorhandene Sicherung bleibt.',
        default => 'Der Server des Kontos liefert die Daten nicht (Antwort ' . (int)$r['code'] . ').',
    };
}
/** neues CAR holen und prüfen; unveränderte rev → kein neuer Stand. Rückgabe: Stand (Beiwerk) */
function skys_run_repo(array &$run, array &$st): array {
    $new = skys_newest();
    $last = skys_xrpc($run, 'com.atproto.sync.getLatestCommit', ['did' => $run['did']]);
    if ($new && ($last['rev'] ?? null) === $new['rev']) return $new;
    $dir = skys_sub('repo');
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
    $max = (int)($GLOBALS['__skys_max_car'] ?? SKYS_MAX_CAR);
    // ein Stand darf die Grenze kurz überschreiten – danach wird geprüft und aufgeräumt; weitere Konten nur wenig (der Platz für „Mein Konto“ bleibt)
    $over = skys_current() === '' ? SKYS_MAX_CAR : min(SKYS_MAX_CAR, max(67108864, 2 * (int)($new['bytes'] ?? 0)));
    if (skys_current() !== '' && $run['limit'] <= 0) throw new SkysError('Für weitere Konten ist kein Platz frei – Grenze erhöhen oder etwas löschen.');
    $room = skys_room(['limit' => $run['limit'] + $over] + $run, $max);
    $h = fopen($tmp, 'xb');
    if (!$h) throw new SkysFatal('Schreiben im Sicherungsordner fehlgeschlagen.');
    try {
        chmod($tmp, 0600);
        $r = skys_get($run, $run['pds'] . '/xrpc/com.atproto.sync.getRepo?' . http_build_query(['did' => $run['did']], '', '&', PHP_QUERY_RFC3986), $h, $room);
        if (!skys_sync($h)) throw new SkysFatal('Schreiben fehlgeschlagen (Platte voll?).');
        fclose($h); $h = null;
        if ($r['code'] !== 200) throw new SkysError(skys_repo_error($r));
        $info = skys_car_check($tmp, $run['did'], $run['stop'], $run['filter']);
        if ($run['filter'] && ($run['filter'])($info['profil'])) { $st['abgelehnt'] = true; throw new SkysError('Das Profil fällt unter den Minderjährigenschutz – dieses Konto wird nicht gesichert. Bitte seine Sicherung löschen.'); }
        if ($new && $info['rev'] === $new['rev']) return $new;
        if ($new && strcmp($info['rev'], $new['rev']) < 0) throw new SkysError('Der Server liefert einen älteren Stand als den zuletzt gesicherten – verworfen.');
        if (($why = ($run['stop'])()) !== '') skys_halt($why);   // Konto gewechselt, „Aus“ oder Löschen während des Ladens
        $t = skys_now();
        // nach einer falsch gehenden Uhr muss der neue Stand trotzdem der neueste sein – und nie den Namen eines beiseitegelegten bekommen
        $names = array_merge(array_keys(skys_stands()), array_keys(skys_defect_stands()));
        $top = $names ? max($names) : null;
        if ($top !== null && ($p = DateTimeImmutable::createFromFormat('Ymd-His', (string)$top, new DateTimeZone('UTC')))) $t = max($t, $p->getTimestamp() + 1);
        $base = $dir . '/' . gmdate('Ymd-His', $t);
        $blobs = array_keys($info['blobs']);
        $media = count(array_filter($info['blobs'], fn($m) => preg_match('#^(image|video)/#', $m) === 1));
        $size = (int)filesize($tmp);
        $meta = ['did' => $run['did'], 'rev' => $info['rev'], 'root' => $info['root'], 'bytes' => $size, 'sha256' => hash_file('sha256', $tmp), 'n' => $info['n'], 'posts' => $info['posts'], 'likes' => $info['likes'],
            'follows' => $info['follows'], 'medien' => $media, 'blobs' => $blobs, 'gesperrt' => count($info['gesperrt'])];
        skys_write($base . '.json', (string)json_encode($meta));
        if (!rename($tmp, $base . '.car')) { @unlink($base . '.json'); throw new SkysFatal('Schreiben im Sicherungsordner fehlgeschlagen.'); }
        $run['used'] += $size;
        return ['zeit' => basename($base), 'base' => $base] + $meta;
    } finally {
        if (is_resource($h)) fclose($h);
        @unlink($tmp);
    }
}
/** alle Blobs, die der Server nennt (seitenweise) → [cid => true] */
function skys_run_list(array &$run): array {
    $all = []; $cursor = ''; $seen = [];
    for ($page = 0; $page < 4000; $page++) {
        $j = skys_xrpc($run, 'com.atproto.sync.listBlobs', ['did' => $run['did'], 'limit' => 500] + ($cursor !== '' ? ['cursor' => $cursor] : []));
        if (!$j || !is_array($j['cids'] ?? null)) throw new SkysError('Die Liste der Bilder und Videos ließ sich nicht abrufen.');
        foreach ($j['cids'] as $c) if (is_string($c) && skys_blob_digest($c) !== '') $all[$c] = true;
        $cursor = is_string($j['cursor'] ?? null) ? $j['cursor'] : '';
        if ($cursor === '' || !$j['cids']) return $all;
        if (isset($seen[$cursor]) || strlen($cursor) > 500 || count($all) > 500000) break;
        $seen[$cursor] = true;
    }
    throw new SkysError('Die Liste der Bilder und Videos endet nicht.');
}
function skys_run_blobs(array &$run, array &$st, array $want): void {
    $dir = skys_sub('blobs');
    $fails = array_intersect_key((array)$st['fehlversuche'], $want);   // cid => [Tage mit Fehlschlag, letzter Tag]
    $todo = [];
    foreach (array_keys($want) as $c) {
        $f = $dir . '/' . $c;
        clearstatcache(true, $f);
        if (is_file($f) && (filesize($f) > 0 || hash_equals(skys_blob_digest($c), hash('sha256', '', true)))) unset($fails[$c]);
        else $todo[] = $c;
    }
    usort($todo, fn($a, $b) => (int)($fails[$a][0] ?? 0) <=> (int)($fails[$b][0] ?? 0));   // was schon scheiterte, zuletzt
    $st['offen'] = count($todo); $st['fehlend'] = 0; $st['zu_gross'] = 0; $st['defekt'] = 0;
    $st['fehlversuche'] = $fails;
    foreach ($fails as $x) if ($x[0] >= SKYS_DEFECT_DAYS) { $st['defekt']++; $st['offen']--; }
    $bad = 0; $row = 0; $err = ''; $okN = 0; $neu = [];
    $max = (int)($GLOBALS['__skys_max_blob'] ?? SKYS_MAX_BLOB);
    $today = gmdate('Ymd', skys_now());
    foreach ($todo as $cid) {
        $room = skys_room($run, $max);
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
        $h = fopen($tmp, 'xb');
        if (!$h) throw new SkysFatal('Schreiben im Sicherungsordner fehlgeschlagen.');
        $known = (int)($st['fehlversuche'][$cid][0] ?? 0) >= SKYS_DEFECT_DAYS;
        try {
            chmod($tmp, 0600);
            $why = '';
            try {
                $r = skys_get($run, $run['pds'] . '/xrpc/com.atproto.sync.getBlob?' . http_build_query(['did' => $run['did'], 'cid' => $cid], '', '&', PHP_QUERY_RFC3986), $h, $room);
                if (!skys_sync($h)) throw new SkysFatal('Schreiben fehlgeschlagen (Platte voll?).');
                fclose($h); $h = null;
                $answer = $r['code'] === 400 ? json_decode((string)$r['body'], true) : null;
                if ($r['code'] === 404 || ($answer['error'] ?? '') === 'BlobNotFound' || ($answer['message'] ?? '') === 'Blob not found') {
                    $st['fehlend']++; if (!$known) $st['offen']--; $row = 0; continue;
                }
                if (str_starts_with((string)($answer['error'] ?? ''), 'Repo')) throw new SkysFatal(skys_repo_error($r));
                if ($r['code'] !== 200) $why = 'Antwort ' . $r['code'];
                elseif (!hash_equals(skys_blob_digest($cid), (string)hash_file('sha256', $tmp, true))) $why = 'Prüfsumme falsch, Datei verworfen';
            } catch (SkysFatal $e) { throw $e; }
            catch (SkysError $e) {
                if ($e->getMessage() === 'Datei größer als erlaubt.') {
                    if ($room < $max) throw new SkysFatal('Die Speichergrenze der Sicherung ist erreicht – Grenze erhöhen oder Sicherung löschen.');
                    $st['zu_gross']++; if (!$known) $st['offen']--; continue;
                }
                $why = $e->getMessage();
            }
            if ($why === '') {
                $size = (int)filesize($tmp);
                if (!rename($tmp, $dir . '/' . $cid)) throw new SkysFatal('Schreiben im Sicherungsordner fehlgeschlagen.');
                @unlink($dir . '/' . $cid . '.defekt');
                $run['used'] += $size; $row = 0; $okN++;
                if ($known) $st['defekt']--; else $st['offen']--;
                unset($st['fehlversuche'][$cid]);
                continue;
            }
            $neu[$cid] = $why;
            if (++$row >= SKYS_ROW_MAX) break;
        } finally {
            if (is_resource($h)) fclose($h);
            @unlink($tmp);
        }
    }
    if ($neu) {
        $err = (string)end($neu);
        if (!$okN && !skys_blob_probe($run, $dir, array_keys($want))) throw new SkysError('Der Server liefert gerade keine Bilder und Videos (' . $err . ').');
        foreach ($neu as $cid => $w) {   // der Abruf geht grundsätzlich → es liegt an diesen Dateien
            [$days, $last] = (array)($st['fehlversuche'][$cid] ?? [0, '']) + [0, ''];
            $known = $days >= SKYS_DEFECT_DAYS;
            if ($last !== $today) $days++;
            $st['fehlversuche'][$cid] = [$days, $today];
            if ($days < SKYS_DEFECT_DAYS) $bad++; elseif (!$known) { $st['defekt']++; $st['offen']--; }
        }
    }
    if ($bad) throw new SkysError($bad . ' Bild(er)/Video(s) nicht gesichert (' . $err . ').');
}
/** liefert der Server überhaupt Bilder? Probe: das kleinste schon gesicherte noch einmal holen und nachrechnen */
function skys_blob_probe(array &$run, string $dir, array $cids): bool {
    $best = ''; $size = PHP_INT_MAX;
    foreach ($cids as $c) { $n = @filesize("$dir/$c"); if ($n && $n < $size) { $best = $c; $size = $n; } }
    if ($best === '') return false;
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
    $h = @fopen($tmp, 'xb');
    if (!$h) throw new SkysFatal('Schreiben im Sicherungsordner fehlgeschlagen.');
    try {
        $r = skys_get($run, $run['pds'] . '/xrpc/com.atproto.sync.getBlob?' . http_build_query(['did' => $run['did'], 'cid' => $best], '', '&', PHP_QUERY_RFC3986), $h, SKYS_MAX_BLOB);
        fflush($h);
        return $r['code'] === 200 && hash_equals(skys_blob_digest($best), (string)hash_file('sha256', $tmp, true));
    } catch (SkysFatal $e) { throw $e; }
    catch (SkysError $e) { return false; }
    finally { fclose($h); @unlink($tmp); }
}
/** welche Stände eines Satzes (Name = Zeit, aufsteigend) bleiben: 30 Tage, je Monat der neueste für 12 Monate */
function skys_keep(array $names): array {
    $now = skys_now(); $keep = []; $month = [];
    $oldest = gmdate('Ym', strtotime(gmdate('Y-m-01', $now) . ' UTC -' . (SKYS_KEEP_MONTHS - 1) . ' months'));
    foreach ($names as $z) {
        $z = (string)$z;
        $t = DateTimeImmutable::createFromFormat('Ymd-His', $z, new DateTimeZone('UTC'));
        if (!$t || $t->getTimestamp() >= $now - SKYS_KEEP_DAYS * 86400) $keep[$z] = true;
        if (substr($z, 0, 6) >= $oldest) $month[substr($z, 0, 6)] = $z;   // der neueste des Monats gewinnt
    }
    foreach ($month as $z) $keep[$z] = true;
    return $keep;
}
/** wegen Beschädigung beiseitegelegte Stände → [Zeit => Pfad ohne Endung] */
function skys_defect_stands(): array {
    $o = [];
    foreach ((array)glob(skys_dir() . '/repo/*.defekt') as $f) if (preg_match('/^(\d{8}-\d{6})\.(car|json)\.defekt$/D', basename($f), $m)) $o[$m[1]] = dirname($f) . '/' . $m[1];
    ksort($o, SORT_STRING);
    return $o;
}
/** von vorhandenen (auch beiseitegelegten) Ständen genannte Bilder/Videos → [cid => true]; $klar = alle Beiwerke lesbar */
function skys_named_blobs(?bool &$klar = null): array {
    $used = []; $klar = true;
    foreach (array_merge(array_map(fn($b) => $b . '.json', array_values(skys_stands())), array_map(fn($b) => $b . '.json.defekt', array_values(skys_defect_stands()))) as $f) {
        $j = skys_meta($f);
        if (!$j) { $klar = false; continue; }
        foreach ($j['blobs'] as $c) $used[$c] = true;
    }
    return $used;
}
/**
 * Aufbewahrung. Gelöscht wird NUR, wenn es einen unversehrten, nicht geschrumpften neueren Stand desselben Kontos gibt und die Frist um ist.
 * $blobs = false: nur Stände (früh im Lauf); Bilder/Videos ohne Stand erst am Ende des Laufs und nach 90 Tagen.
 */
function skys_prune(array &$st, bool $blobs = true): void {
    // was ein vorhandener Stand nennt, verliert eine früher begonnene Frist – auch wenn dieser Lauf sonst nichts aufräumen darf
    foreach (array_keys(skys_named_blobs()) as $c) unset($st['unbenutzt'][$c], $st['unbenutzt'][$c . '.defekt']);
    if ($st['geschrumpft']) return;
    $stands = skys_stands();
    $n = skys_newest();
    if (!$stands || !$n || $n['base'] !== $stands[array_key_last($stands)] || !skys_newest_ok($n, true)) return;
    $top = (string)array_key_last($stands);
    // je Satz eigene Fristen: Beschädigtes verdrängt nie einen guten Stand und umgekehrt
    foreach ([[$stands, ['.car', '.json']], [skys_defect_stands(), ['.car.defekt', '.json.defekt']]] as [$set, $ends]) {
        $keep = skys_keep(array_keys($set));
        foreach ($set as $z => $base) {
            if (isset($keep[(string)$z]) || strcmp((string)$z, $top) >= 0) continue;
            $j = skys_meta($base . $ends[1]);
            if (!$j || $j['did'] !== $n['did']) continue;   // unklar, wem er gehört → behalten
            foreach ($ends as $e) @unlink($base . $e);
        }
    }
    if (!$blobs) return;
    $used = skys_named_blobs($klar);
    if (!$klar) return;   // unklar, was gebraucht wird → keine Bilder anfassen
    $now = skys_now(); $un = [];
    foreach ((array)glob(skys_dir() . '/blobs/*') as $f) {
        $key = basename($f);
        $c = preg_replace('/\.defekt$/D', '', $key);
        if (!skys_blob_name($c) || isset($used[$c])) continue;
        $since = (int)($st['unbenutzt'][$key] ?? $now);
        if ($now - $since >= SKYS_BLOB_GRACE) @unlink($f); else $un[$key] = $since;
    }
    $st['unbenutzt'] = $un;
}
/** nicht nachts (Server-Backup) und nicht zur Mittagszeit von selbst weitermachen → frühester Zeitpunkt */
function skys_quiet_until(int $t): int {
    $d = (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('Europe/Berlin'));
    $m = (int)$d->format('G') * 60 + (int)$d->format('i');
    if ($m >= 150 && $m < 300) return $d->setTime(5, 5)->getTimestamp();
    if ($m >= 715 && $m < 765) return $d->setTime(12, 50)->getTimestamp();
    return $t;
}
/** ein Lauf über das gewählte Konto (Aufrufer hält die Sperre) */
function skys_run_one(float $deadline): string {
        $d = skys_dir();
        $cfg = skys_cfg();
        if (!$cfg['an'] || !atp_valid_did((string)$cfg['did']) || skys_stand()['abgelehnt']) return '';   // abgelehnt: bleibt liegen, bis sie löscht
        foreach (array_merge((array)glob("$d/.tmp-*"), (array)glob("$d/repo/.tmp-*"), (array)glob("$d/blobs/.tmp-*")) as $f) @unlink($f);

        $st = skys_stand();
        $st['letzter_lauf'] = skys_now();
        $filter = null;
        if (skys_current() !== '') { require_once __DIR__ . '/sky_sicherung_filter.php'; $filter = 'skys_filter_blocked'; }
        $bilder = skys_current() === '' || !empty($cfg['bilder']);
        $run = ['did' => (string)$cfg['did'], 'deadline' => $deadline, 'used' => skys_used(), 'limit' => skys_limit(), 'pds' => '', 'filter' => $filter,
            'stop' => function () use ($deadline, $d, $cfg): string {
                clearstatcache();
                if (is_file("$d/loeschen")) return 'loeschen';
                $c = skys_cfg();
                if (empty($c['an'])) return 'aus';
                if ($c['did'] !== $cfg['did']) return 'konto';
                return skys_mono() >= $deadline ? 'zeit' : '';
            }];
        $line = 'gesichert';
        $voll = $deadline - skys_mono() >= SKYS_EXTRA_SECS - 5;   // hatte dieses Konto seine ganze Zeit?
        $fortschritt = fn(): array => [skys_newest()['zeit'] ?? '', count((array)glob("$d/blobs/b*"))];
        $vorher = $fortschritt();
        try {
            if (($n = skys_newest()) && ($n['did'] ?? '') !== $run['did']) throw new SkysError('Im Sicherungsordner liegt die Sicherung eines anderen Kontos – zuerst herunterladen und löschen.');
            skys_verify($run, $st);
            if ($n = skys_newest()) {
                // „Das war Absicht“ gilt genau für den gesehenen Stand – und nicht mehr, sobald je ein neuerer da war (auch ein beiseitegelegter)
                if ($st['geschrumpft'] && $cfg['klein_stand'] === $n['zeit'] && $st['klein_genutzt'] !== $n['zeit'] && !array_filter(array_keys(skys_defect_stands()), fn($z) => strcmp((string)$z, $n['zeit']) > 0)) {
                    $st['geschrumpft'] = false; $st['ref_n'] = (int)$n['n']; $st['ref_bytes'] = (int)$n['bytes']; $st['ref_zeit'] = (string)$n['zeit'];
                    $st['klein_genutzt'] = (string)$n['zeit'];   // jede Bestätigung wirkt nur einmal
                }
                skys_shrink($st, $n); skys_stand_save($st);
            }
            $run['pds'] = atp_did_doc($run['did'], microtime(true) + ATP_DEADLINE)['pds'];
            $meta = skys_run_repo($run, $st);
            skys_shrink($st, $meta); skys_stand_save($st);   // sofort festhalten – ein Abbruch danach darf den Schutz nicht verlieren
            skys_prune($st, false); $run['used'] = skys_used(); skys_stand_save($st);   // nur Stände
            // weitere Konten: nur, was geprüfte Datensätze nennen (listBlobs würde Gesperrtes mitbringen), und nur, wenn Bilder/Videos an sind
            $list = skys_current() === '' ? skys_run_list($run) : [];
            $want = $list + array_fill_keys((array)$meta['blobs'], true);
            $new = array_values(array_unique(array_merge((array)$meta['blobs'], array_keys($list))));
            if (count($new) !== count($meta['blobs'])) skys_write($meta['base'] . '.json', (string)json_encode(['blobs' => $new] + array_diff_key($meta, ['zeit' => 1, 'base' => 1])));
            // Ungenutztes VOR dem Holen wegräumen (die Blobliste steht jetzt im Beiwerk) – sonst bliebe eine volle Grenze für immer voll
            skys_prune($st); $run['used'] = skys_used(); skys_stand_save($st);
            $run['limit'] = skys_limit();
            if ($bilder) skys_run_blobs($run, $st, $want); else { $st['offen'] = 0; $st['fehlend'] = 0; $st['zu_gross'] = 0; $st['defekt'] = 0; }
            $st['abgelehnt'] = false;
            $st['letzter_ok'] = skys_now(); $st['fehler'] = ''; $st['zeit_tage'] = 0;
        } catch (SkysStop $e) {
            if ($e->getMessage() === 'zeit' && skys_current() !== '') {
                $heute = gmdate('Ymd', skys_now());
                if ($fortschritt() !== $vorher) $st['zeit_tage'] = 0;
                elseif ($voll && $st['zeit_tag'] !== $heute) { $st['zeit_tage']++; $st['zeit_tag'] = $heute; }
            }
            if ($e->wait >= 0 && skys_current() !== '') $line = 'später weiter';   // weitere Konten: am nächsten Tag
            elseif ($e->wait >= 0) {
                skys_request('weiter', skys_quiet_until(skys_now() + $e->wait), ['ich']);
                $line = $e->getMessage() === 'bremse' ? 'Server bremst – später weiter' : 'Zeitgrenze erreicht – später weiter';
            } else $line = 'abgebrochen';
        } catch (SkysError | AtpError $e) {
            $st['fehler'] = mb_substr($e->getMessage(), 0, 300); $st['fehler_zeit'] = skys_now();
            $line = 'Fehler: ' . $st['fehler'];
        } catch (Throwable $e) {   // nie still verschwinden: die Karte soll es zeigen
            $st['fehler'] = 'Unerwarteter Fehler – Einzelheiten im Server-Protokoll.'; $st['fehler_zeit'] = skys_now();
            $line = 'Fehler: ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine();
        }
        if (is_file("$d/loeschen")) { skys_wipe(); return 'Sicherung gelöscht'; }
        if (!is_file("$d/einstellungen.json")) return $line;
        $st['blobs_n'] = count(array_filter((array)glob("$d/blobs/b*"), fn($f) => skys_blob_name(basename($f)))); $st['bytes'] = skys_used();
        skys_stand_save($st);
        return $line;
}
/** ein Lauf; $daily = vom Tages-Timer (alle Konten, „Mein Konto“ zuerst), sonst nur mit Auftrag. Rückgabe: Zeile fürs Protokoll ('' = nichts zu tun) */
function skys_run(bool $daily = false): string {
    if (!skys_ready()) return 'Sicherungsordner fehlt oder ist nicht beschreibbar.';
    // ein Seitenaufruf hält die Sperre nur einen Augenblick – kurz warten statt den Tageslauf zu verlieren
    for ($i = 0; ($lock = skys_lock()) === null && $i < 10; $i++) usleep(500000);
    if ($lock === null) return 'läuft schon';
    try {
        $d = skys_base();
        $done = skys_sweep();
        $req = skys_request_pending();
        if (!$daily && (!$req || (int)($req['nicht_vor'] ?? 0) > skys_now())) return implode(' · ', $done);
        if (!$daily && ($req['grund'] ?? '') === 'weiter' && ($q = skys_quiet_until(skys_now())) > skys_now()) { @unlink("$d/auftrag"); skys_request('weiter', $q, (array)($req['konten'] ?? ['ich'])); return implode(' · ', $done); }
        @unlink("$d/auftrag");
        $extras = skys_extra_ids();
        if ($daily) {   // reihum: dort weiter, wo der letzte Lauf aufgehört hat
            $last = (string)((skys_read("$d/lauf.json") ?? [])['reihum'] ?? '');
            $extras = array_merge(array_values(array_filter($extras, fn($x) => strcmp($x, $last) > 0)), array_values(array_filter($extras, fn($x) => strcmp($x, $last) <= 0)));
            $ids = array_merge([''], $extras);
        } else {
            $want = (array)($req['konten'] ?? ['ich']);
            $ids = array_merge(in_array('ich', $want, true) ? [''] : [], array_values(array_intersect($extras, $want)));
        }
        $end = skys_mono() + SKYS_RUN_SECS; $lines = []; $n = 0;
        foreach ($ids as $id) {
            if ($id !== '') {
                if ($end - skys_mono() < 60) break;   // Gesamtzeit um: die übrigen beim nächsten Lauf
                if ($n) skys_sleep(SKYS_PAUSE);
            }
            if (skys_with($id, fn() => is_file(skys_dir() . '/loeschen') || !is_file(skys_dir() . '/einstellungen.json'))) continue;   // gelöscht bzw. vorgemerkt
            $n++;
            // VOR dem Lauf merken: ein Konto, das den Prozess abschießt, sperrt sonst die nachfolgenden für immer aus
            if ($id !== '' && $daily) skys_write("$d/lauf.json", (string)json_encode(['reihum' => $id]));
            try {
                $line = skys_with($id, fn() => skys_run_one($id === '' ? $end : min($end, skys_mono() + SKYS_EXTRA_SECS)));
            } catch (Throwable $e) {   // ein Konto stört die anderen nie
                error_log('sicherung: ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
                $line = 'Fehler';
            }
            if ($line !== '') $lines[] = $line;
        }
        $done = array_merge($done, skys_sweep());   // während des Laufs gelöscht
        return implode(' · ', array_merge($done, $lines));
    } finally {
        flock($lock, LOCK_UN); fclose($lock);
    }
}

// ---------------------------------------------------------------- Konto
/** Handle oder DID auflösen und Anzeigenamen holen → ['did', 'handle', 'name'] */
function skys_resolve(string $input): array {
    if (strlen($input) > 300) throw new SkysError('Bitte einen Handle oder eine DID angeben.');
    try { $id = atp_identity($input, microtime(true) + ATP_DEADLINE); }
    catch (AtpError $e) { throw new SkysError($e->getMessage()); }
    $name = ''; $profil = [];
    try {
        $r = atp_fetch('GET', $id['pds'] . '/xrpc/com.atproto.repo.getRecord?' . http_build_query(['repo' => $id['did'], 'collection' => 'app.bsky.actor.profile', 'rkey' => 'self'], '', '&', PHP_QUERY_RFC3986), [], '', microtime(true) + 8);
        $j = $r['code'] === 200 ? json_decode($r['body'], true) : null;
        if (is_array($j['value'] ?? null)) $profil = $j['value'];
        if (is_string($profil['displayName'] ?? null)) $name = mb_substr($profil['displayName'], 0, 100);
    } catch (RuntimeException $e) { /* ohne Anzeigenamen geht es auch */ }
    return ['did' => $id['did'], 'handle' => $id['handle'], 'name' => $name, 'profil' => $profil];
}
/** gibt es schon gesicherte Daten eines anderen Kontos? */
function skys_other_account(string $did): bool {
    if (skys_current() === '' && in_array(skys_id($did), skys_extra_ids(), true)) return true;
    $old = (string)skys_cfg()['did'];
    if ($old !== '' && $old !== $did && (skys_stands() || glob(skys_dir() . '/blobs/b*'))) return true;
    $n = skys_newest();
    return $n !== null && ($n['did'] ?? '') !== $did;
}

/** weiteres Konto prüfen (Minderjährigenschutz am Profil) und als Vorschlag merken */
function skys_extra_check(string $input): array {
    require_once __DIR__ . '/sky_sicherung_filter.php';
    $v = skys_resolve($input);
    if (!skys_with('', 'skys_cfg')['did']) throw new SkysError('Zuerst „Mein Konto“ eintragen.');
    if ($v['did'] === skys_with('', 'skys_cfg')['did']) throw new SkysError('Das ist schon „Mein Konto“.');
    if (in_array(skys_id($v['did']), skys_extra_ids(), true)) throw new SkysError('Dieses Konto ist schon in der Liste.');
    if (count(skys_extra_ids()) >= SKYS_EXTRA_MAX) throw new SkysError('Höchstens 10 Konten.');
    if (skys_filter_blocked($v['profil'], [$v['handle']])) throw new SkysError('Das Profil fällt unter den Minderjährigenschutz – dieses Konto wird nicht gesichert.');
    $s = ['did' => $v['did'], 'handle' => $v['handle'], 'name' => $v['name'], 'versteckt' => skys_profile_private($v['profil']), 'zeit' => skys_now()];
    skys_write(skys_base() . '/vorschlag.json', (string)json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE));
    return $s;
}
/** bestätigten Vorschlag als weiteres Konto anlegen → Kennung */
function skys_extra_add(string $did, string $notiz, bool $bilder, int $ttl): string {
    $v = skys_read(skys_base() . '/vorschlag.json');
    if (!$v || !hash_equals((string)($v['did'] ?? ''), $did) || skys_now() - (int)($v['zeit'] ?? 0) > $ttl) throw new SkysError('Bitte das Konto noch einmal prüfen.');
    $id = skys_id($did);
    if ($did === skys_with('', 'skys_cfg')['did'] || in_array($id, skys_extra_ids(), true)) throw new SkysError('Dieses Konto ist schon in der Liste.');
    if (count(skys_extra_ids()) >= SKYS_EXTRA_MAX) throw new SkysError('Höchstens 10 Konten.');
    foreach (['weitere', 'weitere/' . $id] as $sub) { $d = skys_base() . '/' . $sub; if (!is_dir($d) && !@mkdir($d, 0700) && !is_dir($d)) throw new SkysError('Der Sicherungsordner lässt sich nicht anlegen.'); }
    skys_with($id, function () use ($v, $notiz, $bilder) {
        skys_cfg_save(['did' => $v['did'], 'handle' => $v['handle'], 'name' => $v['name'], 'versteckt' => !empty($v['versteckt']), 'notiz' => mb_substr(trim($notiz), 0, 60), 'bilder' => $bilder,
            'an' => true, 'an_seit' => skys_now(), 'limit_gb' => SKYS_EXTRA_LIMIT_DEF] + skys_cfg());
    });
    @unlink(skys_base() . '/vorschlag.json');
    return $id;
}
