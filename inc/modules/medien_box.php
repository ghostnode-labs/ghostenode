<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien-Quelle „Storagebox“ (Besitzerin 2026-12-23): Bilder, GIFs und Videos ihrer eigenen Storage Box in der 18+-Galerie ansehen – über
 * einen eigenen Sub-Account, der NUR LESEN darf. Sichtbar mit dem Recht medien.storagebox, immer zusätzlich zum vollen NSFW-Tor.
 *
 * Hier: Tor, Zugang (getrennt von der Medien-Ablage), Einlesen (Index), Anzeige-Suche, Ausblenden, Melden, Karte. Bilder ausliefern und
 * Zwischenspeicher: medien_box_bild.php. Aufgerufen nur von medien.php / medien_nsfw.php (Web) und tools/medien-box.php (Timer).
 * Der Browser sieht nie Rechner, Benutzer oder volle Pfade – nur eine Zufalls-Kennung, Dateiname und Ordner relativ zum Basisordner.
 * Test-Haken: wie medien_sftp.php ($GLOBALS['__ma_sftp_direct'], …), $GLOBALS['__mbx_limit'], $GLOBALS['__mbx_depth'].
 */
require_once __DIR__ . '/medien.php';
require_once __DIR__ . '/medien_ablage.php';
require_once __DIR__ . '/age18acc.php';
require_once __DIR__ . '/strip.php';   // strip_text_blocked (NFKC, fremde Buchstaben, Ziffern statt Buchstaben …)

const MBX_PERM = 'medien.storagebox';
const MBX_ID = 'eigen';                // Kennung im Browser: neutral (steht im öffentlichen Skript nsfw.js)
const MBX_SETTING = 'medien_box_cfg';
const MBX_STATE = 'medien_box_state';
const MBX_FLAG = 'medien_box_reindex';
const MBX_EVERY = 900;                 // neu einlesen alle 15 Minuten
const MBX_GONE_AT = 'medien_box_gone_at';  // zuletzt wegen einer fehlenden Datei neu eingelesen
const MBX_GONE_WAIT = 300;             // höchstens so oft (Sekunden)
const MBX_MAX_FILES = 200000;
const MBX_MAX_DEPTH = 10;
const MBX_MAX_DIRS = 30000;
const MBX_LS_CAP = 33554432;           // Ausgabe je Sitzung (32 MB); voll = Lauf gilt als unvollständig
const MBX_BUDGET = 900;
const MBX_EXT = ['jpg' => 'bild', 'jpeg' => 'bild', 'png' => 'bild', 'webp' => 'bild', 'avif' => 'bild', 'gif' => 'gif', 'mp4' => 'video', 'webm' => 'video'];
const MBX_SKIP = ['$recycle.bin', 'system volume information', 'thumbs.db', 'desktop.ini', 'lost+found'];
const MBX_CAP_DEFAULT_MB = 2048;
const MBX_RULES = 2;                   // hochzählen, wenn sich die Namensprüfung selbst ändert (neue Begriffe in den Listen erkennt mbx_rules von allein)
/**
 * Zusätzlich zu den gemeinsamen Listen, nur für Datei-/Ordnernamen (NFKC, klein, ohne unsichtbare Zeichen): Altersangaben unter 18 auf Englisch,
 * zusammengesetzte Wörter und weitere Sprachen. Im Zweifel gesperrt – ein Fehlalarm kostet nur ein Bild in der Galerie.
 */
const MBX_BLOCK_MORE = ['(?<!\d)(?:[1-9]|1[0-7])[\W_]*(?:years?|yrs?)[\W_]*olds?', '(?<!\d)(?:[1-9]|1[0-7])[\W_]*(?:years?|yrs?)(?![a-z])', '(?<![a-z])(?<!dragon[\W_])(?<!stone[\W_])(?<!ice[\W_])age[ds]?[\W_]*(?:[1-9]|1[0-7])(?!\d)', '(?<![a-z])under[\W_]*(?:1[0-8])(?!\d)',
    '(?<![a-z])(?:child|teen|kinder|young[\W_]*(?:teen|girl|boy|child|kid|cub))', '(?<![a-z])(?:cub|kid|kiddie|minor|young)s?[\W_]*(?:porn|sex|nude|naked|fuck|slut|yiff|rape|nsfw|girl|boy)', '^kind(?:\.[a-z0-9]+)?$',
    'лол[ие]', 'шот[ау]', 'школьни[цк]', 'малолет', 'реб[её]н', 'несовершеннолет', 'подрост', '(?<!\p{L})дет(?:и|ей|ск)', '로리', '쇼타', '미성년', '아동', '초등학생', '중학생', '여고생', '萝莉', '蘿莉', '正太', '未成年', '儿童', '兒童', '幼',
    '(?<!\p{L})niñ[oa]s?(?!\p{L})', 'colegiala', 'menor(?:es)?[\W_]*de[\W_]*(?:edad|idade)', 'bambin[aoei](?!\p{L})', 'ragazzin[aoei]', 'minorenn', 'crianças?', 'novinh[ao]', 'minderjarig', '(?<!\p{L})dziec[ik]', 'nieletni'];

// ---------------------------------------------------------------- Tor

/** Recht „Storagebox-Galerie“ (die Besitzerin hat es immer) – allein reicht es nie */
function mbx_has_perm(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    return acc18_is_real_owner($u) || in_array(MBX_PERM, (array)($u['permissions'] ?? []), true);
}

/**
 * Darf diese Person JETZT etwas von der Quelle sehen? Volles NSFW-Tor (Modus nsfw = angemeldet, nsfw.browse, Verified 18+, NSFW an, Not-Aus,
 * Ein-Klick-Privat, 18+-Auszeit, Altersbestätigung) UND das Recht. Jede Anfrage neu; jeder Fehler = nein.
 */
function mbx_may(?array $u, array $G): bool {
    try {
        return ($G['mode'] ?? '') === 'nsfw' && mbx_has_perm($u) && (int)($G['uid'] ?? 0) === (int)$u['id'] && v18_allowed($u);
    } catch (Throwable $e) { return false; }
}

/** nur das echte Konto der Besitzerin im NSFW-Modus (Zugang, neu einlesen) */
function mbx_owner(?array $u, array $G): bool { return acc18_is_real_owner($u) && mbx_may($u, $G); }

/** Protokoll nur im maskierten 18+-Bereich (im allgemeinen Protokoll steht „🔞 ***“) */
function mbx_log(string $what, string $detail = ''): void {
    require_once __DIR__ . '/../core/logs.php';
    $u = current_user();
    log_record_nsfw('Storagebox-Galerie: ' . $what, ['actor_id' => $u ? (int)$u['id'] : null, 'actor' => (string)($u['username'] ?? ''), 'detail' => $detail]);
}

// ---------------------------------------------------------------- Zugang

/** Rohtext aus der Datenbank (nie der Zwischenspeicher: Hintergrundläufe dauern Minuten, währenddessen kann sich alles ändern) */
function mbx_cfg_raw(): string {
    $q = site_db()->prepare('SELECT value FROM settings WHERE key = ?');
    $q->execute([MBX_SETTING]);
    $v = $q->fetchColumn(); $q->closeCursor();
    return $v === false ? '' : (string)$v;
}
/** Zugang – gilt nur für das Konto, das ihn eingetragen hat, solange es das der Besitzerin ist (sonst leer) */
function mbx_cfg(?string $raw = null): array {
    $c = json_decode($raw ?? mbx_cfg_raw(), true);
    return is_array($c) && (int)($c['uid'] ?? 0) > 0 && (int)$c['uid'] === roles_owner_id() ? $c : [];
}
function mbx_cfg_store(array $c): void { set_setting(MBX_SETTING, $c ? (string)json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ''); }
/** Felder ändern, NUR wenn noch derselbe Zugang gespeichert ist – ein entfernter oder neuer Zugang bleibt, wie er ist */
function mbx_cfg_patch(array $c, array $set): bool {
    for ($i = 0; $i < 3; $i++) {
        $raw = mbx_cfg_raw(); $now = mbx_cfg($raw);
        if (!$now || ($now['pw'] ?? null) !== ($c['pw'] ?? null) || ($now['host'] ?? '') !== ($c['host'] ?? '')) return false;
        $new = (string)json_encode($set + $now, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($new === $raw) return true;
        $q = site_db()->prepare('UPDATE settings SET value = ? WHERE key = ? AND value = ?');
        $q->execute([$new, MBX_SETTING, $raw]);
        if ($q->rowCount() > 0) { $s = &setting_cache(); $s[MBX_SETTING] = $new; return true; }
    }
    return false;
}
/** Hintergrund: gilt noch alles? Frisch gelesen: derselbe Zugang, aktiv, kein Not-Aus */
function mbx_alive(array $c): bool {
    ma_refresh();
    $now = mbx_cfg();
    return mbx_connected($now) && ($now['pw'] ?? null) === ($c['pw'] ?? null) && ($now['host'] ?? '') === ($c['host'] ?? '') && !nx_panic_on();
}
function mbx_connected(?array $c = null): bool { $c = $c ?? mbx_cfg(); return !empty($c['user']) && !empty($c['pw']) && !empty($c['known']) && !empty($c['ok']); }
function mbx_cap_bytes(): int { return max(100, min(20480, (int)(mbx_cfg()['cap_mb'] ?? MBX_CAP_DEFAULT_MB))) * 1048576; }

/** Zugang mit entschlüsseltem Passwort oder null */
function mbx_login(?array $c = null): ?array {
    $c = $c ?? mbx_cfg();
    $pw = isset($c['pw']) ? crypto_decrypt('medien_box', (string)$c['pw']) : null;
    return is_string($pw) && !empty($c['known']) && !empty($c['host']) && !empty($c['user']) ? ['host' => $c['host'], 'user' => $c['user'], 'pass' => $pw, 'known' => $c['known']] : null;
}

/** Speichern (Passwort leer = behalten). → Hinweistext */
function mbx_cfg_save(array $in): string {
    $host = strtolower(trim((string)($in['host'] ?? '')));
    $user = strtolower(trim((string)($in['user'] ?? '')));
    $pw = (string)($in['password'] ?? '');
    $cap = (int)($in['cap_mb'] ?? MBX_CAP_DEFAULT_MB);
    if (!preg_match('/^u\d{1,12}-sub\d{1,4}$/D', $user)) throw new NsfwError('Benutzer: bitte einen Sub-Account der Form uNNNNN-subN (nie das Hauptkonto).');
    if (!preg_match('/^u\d{1,12}-sub\d{1,4}\.your-storagebox\.de$/D', $host) || $host !== $user . '.your-storagebox.de') throw new NsfwError('Rechnername: bitte ' . $user . '.your-storagebox.de (muss zum Benutzer passen).');
    if ($cap < 100 || $cap > 20480) throw new NsfwError('Zwischenspeicher: bitte 100 bis 20480 MB.');
    if (($ab = (string)(ma_cfg()['user'] ?? '')) !== '' && $ab === $user) throw new NsfwError('Diesen Sub-Account benutzt schon „Mein Speicher“ (dort darf geschrieben werden) – bitte einen eigenen anlegen, der nur lesen darf.');
    $used = ma_used();
    if ($used !== null && isset($used[$user])) throw new NsfwError('Dieser Sub-Account ist schon vergeben (' . mb_substr((string)$used[$user], 0, 80) . ') – bitte einen eigenen anlegen.');
    $c = mbx_cfg();
    $same = ($c['host'] ?? '') === $host && ($c['user'] ?? '') === $user;
    if ($pw === '' && (!$same || empty($c['pw']))) throw new NsfwError('Bitte das Passwort des Sub-Accounts eingeben.');
    if (strlen($pw) > 200 || preg_match('/[\x00\r\n]/', $pw)) throw new NsfwError('Dieses Passwort geht nicht.');
    if ($pw !== '' && !function_exists('openssl_encrypt')) throw new NsfwError('Verschlüsselung fehlt (PHP-Erweiterung openssl) – nicht gespeichert.');
    $keep = $same && $pw === '';   // nur die Größe geändert: Prüfstand bleibt
    mbx_cfg_store(['uid' => roles_owner_id(), 'host' => $host, 'user' => $user, 'pw' => $pw !== '' ? crypto_encrypt('medien_box', $pw) : $c['pw'], 'known' => $same ? (string)($c['known'] ?? '') : '',
        'ok' => $keep ? (int)($c['ok'] ?? 0) : 0, 'msg' => $keep ? (string)($c['msg'] ?? '') : '', 'cap_mb' => $cap, 'at' => time()]);
    if (!$same) { mbx_index_clear(); require_once __DIR__ . '/medien_box_bild.php'; mbx_cache_wipe(); }   // anderer Zugang: alter Stand gehört nicht dazu
    mbx_log('Zugang geändert');
    return $keep ? 'Gespeichert.' : 'Gespeichert. Jetzt „Verbindung testen“.' . ($used === null ? ' Hinweis: Ob der Sub-Account schon anderweitig benutzt wird, ließ sich nicht prüfen.' : '');
}

function mbx_cfg_remove(): void {
    mbx_cfg_store([]);
    mbx_index_clear();
    set_setting(MBX_STATE, '');
    set_setting(MBX_FLAG, '');
    require_once __DIR__ . '/medien_box_bild.php';
    mbx_cache_wipe();
    mbx_log('Zugang entfernt');
}

/** Index leeren – die Liste „ausgeblendet“ bleibt (Bezug Pfad + Größe) */
function mbx_index_clear(): void { site_db()->exec('DELETE FROM medien_box'); }

/** Eine eingelesene Datei liegt nicht (mehr) so auf der Box: Einlesen vormerken, höchstens alle MBX_GONE_WAIT Sekunden */
function mbx_stale(): void {
    ma_refresh();
    if (time() - (int)setting(MBX_GONE_AT, '0') < MBX_GONE_WAIT) return;
    set_setting(MBX_GONE_AT, (string)time());
    set_setting(MBX_FLAG, '1');
}

/** Verbindung testen: Hostschlüssel (beim ersten Mal bestätigen), Lesen – und Schreiben MUSS abgelehnt werden. → Antwort für die Seite */
function mbx_test(string $confirm = ''): array {
    $c = mbx_cfg();
    if (empty($c['user']) || empty($c['pw'])) throw new NsfwError('Zuerst Rechnername, Benutzer und Passwort speichern.');
    if (empty($c['known'])) {
        $k = ma_keyscan($c['host'], 6);
        if ($k === null) return ['ok' => false, 'msg' => MA_SFTP_MSG['netz']];
        if (!in_array($k['fp'], MA_HOSTKEYS, true)) return ['ok' => false, 'msg' => 'Fingerabdruck ' . $k['fp'] . ' stimmt nicht mit dem von Hetzner veröffentlichten überein – abgebrochen.'];
        if ($confirm !== $k['fp']) return ['ok' => false, 'confirm' => $k['fp'], 'msg' => 'Erste Verbindung: Fingerabdruck ' . $k['fp'] . ' (ED25519) – er stimmt mit dem von Hetzner veröffentlichten überein.'];
        if (!mbx_cfg_patch($c, ['known' => $k['line']])) throw new NsfwError('Der Zugang wurde inzwischen geändert.');
        $c['known'] = $k['line'];
    }
    $login = mbx_login($c);
    if ($login === null) throw new NsfwError('Das gespeicherte Passwort ist nicht lesbar – bitte neu eingeben.');
    $done = function (bool $ok, string $msg) use ($c): array {
        mbx_cfg_patch($c, ['ok' => $ok ? 1 : 0, 'msg' => $ok ? '' : $msg, 'at' => time()]);
        if ($ok) set_setting(MBX_FLAG, '1');
        return ['ok' => $ok, 'msg' => $msg];
    };
    // Lesen und Schreibversuch in EINER Anmeldung; „-put“ bricht den Stapel nicht ab – entscheidend ist, ob die Datei danach da ist
    $work = ma_workdir();
    $name = '.gnmbx-pruef-' . bin2hex(random_bytes(5));
    $local = $work . '/' . $name;
    file_put_contents($local, "GhostNode Schreibtest\n");
    $r = ma_sftp(['ls -1', '-put ' . ma_q($local) . ' ' . ma_q($name), 'ls -1a', '-rm ' . ma_q($name)], $login, 20);   // gleich wieder entfernen, auch wenn danach etwas schiefgeht
    @unlink($local);
    if (($why = ma_sftp_error($r)) !== '') return $done(false, MA_SFTP_MSG[$why]);
    if (in_array($name, array_map('trim', preg_split('/\r?\n/', (string)$r['out']) ?: []), true)) {
        $rm = ma_sftp(['-rm ' . ma_q($name), 'ls -1a'], $login, 15);
        $gone = $rm['rc'] === 0 && !in_array($name, array_map('trim', preg_split('/\r?\n/', (string)$rm['out']) ?: []), true);
        return $done(false, 'Dieser Sub-Account darf SCHREIBEN – nicht aktiviert. In der Hetzner Console beim Sub-Account „Nur lesen“ einschalten und erneut testen.'
            . ($gone ? ' Die Prüfdatei wurde entfernt.' : ' Die Prüfdatei „' . $name . '“ ließ sich nicht entfernen – bitte selbst löschen.'));
    }
    // nur eine ausdrückliche Ablehnung zählt
    if (!preg_match('/Permission denied|Failure|read.only|unsupported|not permitted/i', (string)$r['err'])) return $done(false, 'Der Schreibtest ließ sich nicht abschließen – bitte erneut testen.');
    return $done(true, 'Verbunden – Lesen geht, Schreiben wird abgelehnt. Das Einlesen beginnt in etwa einer Minute.');
}

// ---------------------------------------------------------------- Namen und Prüfung

/** Minderjährigenschutz für Datei- und ALLE Ordnernamen – gilt für jede Person, auch Besitzerin und RootAdmin. Im Zweifel gesperrt. */
function mbx_blocked(string $rel): bool {
    if (!mb_check_encoding($rel, 'UTF-8')) return true;
    require_once __DIR__ . '/nsfwsocial.php';
    foreach (explode('/', $rel) as $part) {
        if ($part === '') continue;
        if (strip_text_blocked($part) || nsfw_minor_term($part)) return true;   // auch japanische Begriffe
        $t = (string)preg_replace('/\p{Cf}+/u', '', $part);
        if (class_exists('Normalizer')) $t = (string)Normalizer::normalize($t, Normalizer::FORM_KC);
        $m = preg_match('/' . implode('|', MBX_BLOCK_MORE) . '/u', mb_strtolower($t));
        if ($m !== 0) return true;   // Treffer oder nicht prüfbar
    }
    return nsfw_social_blocked([$rel], [], [], NSFW_FORCED_BLACKLIST);
}
/** Kennzahl aller Listen der Namensprüfung: ändert sich eine, prüft der nächste Lauf jeden schon eingelesenen Eintrag neu */
function mbx_rules(): int {
    static $n = null;
    require_once __DIR__ . '/nsfwpixiv.php';
    return $n ??= (int)(crc32((string)json_encode([MBX_RULES, MBX_BLOCK_MORE, NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST, NSFW_MINOR_WORDS, NSFW_MINOR_INFIX, NSFW_MINOR_INFIX_MORE,
        NSFW_MINOR_DEFR_PARTS, NSFW_MINOR_DEFR_WORDS, NSFW_MINOR_AGE_RX, NSFW_MINOR_DEFR_STRONG, NSFW_PIXIV_BLOCK_JA, NSFW_PIXIV_BLOCK_RX, STRIP_BLOCK_INFIX])) & 0x7fffffff);
}

function mbx_phash(string $path): string { return hash('sha256', $path); }
function mbx_hkey(string $path, int $size): string { return hash('sha256', $path . "\0" . $size); }
function mbx_lower(string $s): string {
    if (class_exists('Normalizer') && ($n = Normalizer::normalize($s, Normalizer::FORM_C)) !== false) $s = $n;
    return mb_strtolower($s);
}

/** Pfad für eine sftp-Zeile: in Anführungszeichen (sftp nimmt darin auch * ? [ ] wörtlich), Steuerzeichen nie */
function mbx_q(string $s): string {
    if (preg_match('/[\x00-\x1f\x7f]/', $s)) throw new RuntimeException('Unzulässiger Pfad.');
    return '"' . addcslashes($s, '"\\') . '"';
}

/**
 * Zeilen von „ls -ln <ordner>“ → [[typ, größe, zeit, name]] je Ordner. sftp stellt jedem Namen den angefragten Ordner voran; so lassen sich
 * viele Ordner in EINER Sitzung lesen. Zeilen, die zu keinem Ordner passen, werden verworfen.
 */
function mbx_parse_ls(string $out, array $dirs): array {
    $want = array_fill_keys($dirs, []);
    $now = time();
    foreach (explode("\n", $out) as $l) {
        if (!preg_match('/^([-dlbcps])\S{9,10}\s+\S+\s+\S+\s+\S+\s+(\d+) ([A-Z][a-z]{2}) ([ \d]\d) (\d\d:\d\d| \d{4}) (.+)$/D', rtrim($l, "\r"), $m)) continue;
        $p = $m[6];
        $i = strrpos($p, '/');
        if ($i === false) continue;
        $dir = substr($p, 0, $i); $name = substr($p, $i + 1);
        if (!isset($want[$dir]) || $name === '' || $name === '.' || $name === '..') continue;
        if (str_contains($m[5], ':')) {
            $t = (int)strtotime("{$m[4]} {$m[3]} " . gmdate('Y', $now) . " {$m[5]} UTC");
            if ($t > $now + 172800) $t = (int)strtotime("{$m[4]} {$m[3]} " . (gmdate('Y', $now) - 1) . " {$m[5]} UTC");
        } else $t = (int)strtotime("{$m[4]} {$m[3]} " . trim($m[5]) . ' 00:00 UTC');
        $want[$dir][] = [$m[1], (int)$m[2], $t, $name];
    }
    return $want;
}

/** sftp mit UTF-8 (sonst maskiert „ls“ Umlaute) und großem Ausgabepuffer */
function mbx_sftp(array $cmds, array $login, int $timeout): array {
    return ma_sftp($cmds, $login, $timeout, ['env' => ['LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8', 'TZ' => 'UTC'], 'cap' => MBX_LS_CAP]);
}

// ---------------------------------------------------------------- Einlesen

/**
 * Verbindungs-Sperre: höchstens 3 gleichzeitig. $max = 2 (Vorschauen, Vorab-Lauf, Einlesen): nur die Plätze 0 und 1, Platz 1 zuerst –
 * Platz 2 bleibt immer für die Großansicht (Bild/GIF) frei ($max = 3 nimmt ihn zuerst); $max = 1 (Video): nur Platz 0. → Griff (fclose gibt frei) oder null
 */
function mbx_slot(int $wait = 0, int $max = 3) {
    $d = mbx_dir();
    $end = time() + $wait;
    do {
        for ($i = $max - 1; $i >= 0; $i--) {
            $h = fopen($d . '/slot-' . $i . '.lock', 'c');
            if ($h && flock($h, LOCK_EX | LOCK_NB)) return $h;
            if ($h) fclose($h);
        }
        if (time() >= $end) return null;
        usleep(200000);
    } while (true);
}

/** Arbeits- und Zwischenspeicher-Ordner (in data/, nie im öffentlichen Teil erreichbar), 0700 */
function mbx_dir(string $sub = ''): string {
    $d = DATA_DIR . '/medien-box' . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}

/**
 * Ein kompletter Einlese-Lauf. Verschwundene Einträge werden nur entfernt, wenn alle Ordner fehlerfrei gelesen wurden.
 * → ['ok' => Lauf vollständig, 'msg' => Text, 'count', 'blocked', 'unreadable', 'limit']
 */
function mbx_index(int $budget = MBX_BUDGET): array {
    ma_refresh();
    $c = mbx_cfg();
    $login = mbx_login($c);
    if ($login === null || !mbx_alive($c)) return ['ok' => false, 'msg' => 'Kein Zugang.', 'count' => 0];
    $login['mux'] = true;   // ein Lauf, eine Anmeldung
    $slot = mbx_slot((int)($GLOBALS['__mbx_wait'] ?? 60), 2);
    if ($slot === null) { set_setting(MBX_FLAG, '1'); return ['ok' => false, 'msg' => 'Alle Verbindungen belegt – nächster Lauf.', 'count' => 0]; }   // der Wunsch bleibt stehen
    require_once __DIR__ . '/medien_box_bild.php';
    try { return mbx_index_run($c, $login, $budget); } finally { fclose($slot); mbx_cache_sweep(); }
}

function mbx_index_run(array $c, array $login, int $budget): array {
    $db = site_db();
    $maxFiles = (int)($GLOBALS['__mbx_limit'] ?? MBX_MAX_FILES);
    $maxDepth = (int)($GLOBALS['__mbx_depth'] ?? MBX_MAX_DEPTH);
    $state = json_decode((string)setting(MBX_STATE, ''), true) ?: [];
    $run = (int)($state['run'] ?? 0) + 1;
    $known = [];
    foreach ($db->query('SELECT id, phash, size, mtime, chk FROM medien_box')->fetchAll(PDO::FETCH_NUM) as $r) $known[$r[1]] = [$r[0], (int)$r[2], (int)$r[3], (int)$r[4]];
    $hidden = array_fill_keys($db->query('SELECT hkey FROM medien_box_hidden')->fetchAll(PDO::FETCH_COLUMN), true);
    $ins = $db->prepare('INSERT INTO medien_box (id, path, phash, folder, name, search, size, mtime, kind, hidden, seen, rnd, chk, thumb) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)');
    $upd = $db->prepare('UPDATE medien_box SET size = ?, mtime = ?, hidden = ?, seen = ?, chk = ?, thumb = ? WHERE id = ?');
    $keep = $db->prepare('UPDATE medien_box SET seen = ?, hidden = ? WHERE id = ?');
    $del = $db->prepare('DELETE FROM medien_box WHERE id = ?');
    $rules = mbx_rules(); $total = count($known); $rows = 0;
    $queue = [['.', 0]]; $dirs = 0; $count = 0; $blocked = 0; $unreadable = 0; $limit = ''; $problem = '';
    $end = time() + $budget;
    while ($queue) {
        if (time() > $end) { $problem = 'Zeit für diesen Lauf aufgebraucht.'; break; }
        $batch = array_splice($queue, 0, 25);
        $cmds = [];
        foreach ($batch as [$d]) $cmds[] = '-ls -ln ' . mbx_q($d);
        $cmds[] = 'pwd';
        $r = mbx_sftp($cmds, $login, 180);
        if ($r['rc'] !== 0 || !str_contains((string)$r['out'], 'Remote working directory:') || strlen((string)$r['out']) >= MBX_LS_CAP) {
            $why = ma_sftp_error($r);
            $problem = $why !== '' ? MA_SFTP_MSG[$why] : 'Die Liste kam nicht vollständig an.';
            if (in_array($why, ['auth', 'hostkey'], true)) mbx_cfg_patch($c, ['ok' => 0, 'msg' => MA_SFTP_MSG[$why]]);   // nicht weiter anklopfen
            break;
        }
        if (!mbx_alive($c)) { $problem = 'gestoppt'; break; }   // Zugang entfernt/geändert oder Not-Aus: nichts mehr schreiben
        if (preg_match('/^(Can\'t ls|Couldn\'t|remote readdir|Failed)|Permission denied|not found/mi', (string)$r['err'])) $problem = 'Mindestens ein Ordner ließ sich nicht lesen.';
        $lists = mbx_parse_ls((string)$r['out'], array_column($batch, 0));
        $db->beginTransaction();
        foreach ($batch as [$dir, $depth]) {
            $dirs++;
            foreach ($lists[$dir] as [$type, $size, $mtime, $name]) {
                if ($name[0] === '.' || in_array(strtolower($name), MBX_SKIP, true)) continue;
                if ($type !== 'd' && $type !== '-') continue;   // Verknüpfungen und Sonderdateien nie
                // „ls“ schreibt nicht darstellbare Bytes als \ooo – so ein Name ließe sich nicht wieder abrufen
                if (!mb_check_encoding($name, 'UTF-8') || preg_match('/\\\\[0-7]{3}|[\x00-\x1f\x7f]/', $name) || str_contains($name, '/')) { $unreadable++; continue; }
                $path = $dir . '/' . $name;
                $rel = substr($path, 2);
                if (strlen($rel) > 2000) { $unreadable++; continue; }
                if ($type === 'd') {
                    if (mbx_blocked($rel)) { $blocked++; continue; }   // ganzer Ordner bleibt draußen
                    if ($depth + 1 >= $maxDepth) { $limit = 'Ordner tiefer als ' . $maxDepth . ' Ebenen wurden nicht gelesen.'; continue; }
                    if ($dirs + count($queue) >= MBX_MAX_DIRS) { $limit = 'Mehr als ' . MBX_MAX_DIRS . ' Ordner – der Rest fehlt.'; continue; }
                    $queue[] = [$path, $depth + 1];
                    continue;
                }
                $kind = MBX_EXT[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
                if ($kind === null || $size <= 0) continue;
                if (++$rows % 500 === 0) { $db->commit(); $db->beginTransaction(); }   // nie lange schreibend sperren
                if (!isset($known[mbx_phash($rel)]) && $total >= $maxFiles) { $limit = 'Mehr als ' . number_format($maxFiles, 0, ',', '.') . ' Dateien – der Rest fehlt.'; continue; }
                $ph = mbx_phash($rel);
                $old = $known[$ph] ?? null;
                if (($old === null || $old[3] !== $rules) && mbx_blocked($rel)) {
                    $blocked++;
                    if ($old !== null) { $del->execute([$old[0]]); unset($known[$ph]); $total--; }
                    continue;
                }
                $count++;
                $h = isset($hidden[mbx_hkey($rel, $size)]) ? 1 : 0;
                if ($old === null) {
                    $folder = str_contains($rel, '/') ? substr($rel, 0, strrpos($rel, '/')) : '';
                    $ins->execute([bin2hex(random_bytes(12)), $rel, $ph, $folder, $name, mbx_lower($rel), $size, $mtime, $kind, $h, $run, random_int(1, 999999999), $rules]);
                    $total++;
                } elseif ($old[1] !== $size || $old[2] !== $mtime || $old[3] !== $rules) $upd->execute([$size, $mtime, $h, $run, $rules, 0, $old[0]]);
                else $keep->execute([$run, $h, $old[0]]);
            }
        }
        $db->commit();
    }
    if ($problem === 'gestoppt') return ['ok' => false, 'msg' => 'gestoppt', 'count' => $count, 'blocked' => $blocked, 'unreadable' => $unreadable, 'limit' => ''];
    $read = $problem === '' && !$queue;   // alles gelesen – was fehlt, gibt es nicht mehr (eine Obergrenze hält nur Neues draußen)
    $complete = $read && $limit === '';
    if ($read) $db->prepare('DELETE FROM medien_box WHERE seen < ?')->execute([$run]);
    // nach einem behobenen Problem (z. B. Ordner wieder lesbar): aufgegebene Vorschauen einmal neu versuchen
    if ($read && $state && empty($state['read'] ?? $state['ok'] ?? 0)) $db->exec('UPDATE medien_box SET thumb = 0 WHERE thumb < 0');
    $msg = trim($problem . ' ' . $limit);
    set_setting(MBX_STATE, (string)json_encode(['run' => $run, 'at' => time(), 'ok' => $complete ? 1 : 0, 'read' => $read ? 1 : 0, 'msg' => $msg,
        'count' => (int)$db->query('SELECT COUNT(*) FROM medien_box')->fetchColumn(), 'blocked' => $blocked, 'unreadable' => $unreadable], JSON_UNESCAPED_UNICODE));
    return ['ok' => $complete, 'msg' => $msg, 'count' => $count, 'blocked' => $blocked, 'unreadable' => $unreadable, 'limit' => $limit];
}

/** Ein Timer-Lauf (jede Minute): einlesen, wenn fällig oder verlangt; fehlende Vorschauen vorab erzeugen. → Protokollzeile */
function mbx_run(): string {
    require_once __DIR__ . '/medien_box_bild.php';
    ma_refresh();
    if (nx_panic_on() || !mbx_connected()) {   // entfernter Zugang bzw. anderes Besitzerinnen-Konto: auch der Index verschwindet
        mbx_cache_wipe();
        if (!mbx_cfg()) mbx_index_clear();
        return '';
    }
    $lock = fopen(mbx_dir() . '/lauf.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'läuft schon';
    $state = json_decode((string)setting(MBX_STATE, ''), true) ?: [];
    $line = '';
    if (setting(MBX_FLAG, '') === '1' || time() - (int)($state['at'] ?? 0) >= MBX_EVERY) {
        set_setting(MBX_FLAG, '');
        $r = mbx_index();
        $line = 'eingelesen: ' . (int)$r['count'] . ' Dateien' . ($r['msg'] !== '' ? ' – ' . $r['msg'] : '');
    }
    $n = mbx_prefetch(480);
    return trim($line . ($n ? ' · Vorschauen: ' . $n : ''), ' ·');
}

// ---------------------------------------------------------------- Anzeige

/** eine sichtbare Zeile (geprüft) oder null: unbekannt, ausgeblendet, gesperrter Name */
function mbx_item(string $id): ?array {
    if (!preg_match('/^[0-9a-f]{24}$/D', $id)) return null;
    $st = site_db()->prepare('SELECT * FROM medien_box WHERE id = ? AND hidden = 0');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st->closeCursor();
    return $r && !mbx_blocked((string)$r['path']) ? $r : null;
}

/** Zeile im Format der Galerie (wie andere Quellen; ohne jede Angabe zur Box) */
function mbx_post(array $r): array {
    $id = (string)$r['id'];
    $u = 'medien.php?box=' . $id;
    $video = $r['kind'] === 'video';
    $t = $video ? 'assets/img/box-video.svg' : $u . '&k=t';
    $v = $u . '&k=v';
    $ext = strtolower(pathinfo((string)$r['name'], PATHINFO_EXTENSION));
    return ['key' => MBX_ID . ':' . $id, 'provider' => MBX_ID, 'id' => $id, 'url' => $v, 'sample' => $v, 'preview' => $t,
        'v_url' => $v, 'v_sample' => $v, 'v_preview' => $t, 'x_url' => $v, 'x_sample' => $v, 'x_preview' => $t,
        'ext' => $r['kind'] === 'gif' ? 'gif' : $ext, 'video' => $video, 'w' => 0, 'h' => 0, 'rating' => 'e', 'score' => 0, 'favs' => 0,
        'tags' => [], 'artists' => [], 'sources' => [], 'page' => '', 'title' => (string)$r['name'], 'folder' => (string)$r['folder'],
        'size' => (int)$r['size'], 'at' => gmdate('Y-m-d', (int)$r['mtime']), 'fav' => false];
}

/** Suche über den Index. $cursor nur bei „zufällig“ (Startwert, damit Seiten zusammenpassen). */
function mbx_search(string $q, string $order, string $folder, int $page, int $limit, string $cursor = ''): array {
    $db = site_db();
    $where = 'hidden = 0'; $args = [];
    $folder = trim($folder, '/');
    $like = fn(string $s) => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
    if ($folder !== '') { $where .= " AND (folder = ? OR folder LIKE ? ESCAPE '!')"; $args[] = $folder; $args[] = $like($folder) . '/%'; }
    foreach (array_slice(preg_split('/\s+/u', mbx_lower(mb_substr(trim($q), 0, 200))) ?: [], 0, 8) as $w) {
        if ($w === '') continue;
        $neg = strlen($w) > 1 && $w[0] === '-';
        if ($neg) $w = substr($w, 1);
        $where .= ' AND search ' . ($neg ? 'NOT ' : '') . "LIKE ? ESCAPE '!'";
        $args[] = '%' . $like($w) . '%';
    }
    $limit = max(1, min(48, $limit));
    $page = max(1, min(100000, $page));
    $seed = preg_match('/^\d{1,9}$/D', $cursor) ? (int)$cursor : random_int(1, 999999999);
    $by = ['old' => 'mtime ASC, id ASC', 'name' => 'name ASC, id ASC', 'random' => '((rnd + ' . $seed . ') % 1000000007), id'][$order] ?? 'mtime DESC, id DESC';
    $st = $db->prepare('SELECT * FROM medien_box WHERE ' . $where . ' ORDER BY ' . $by . ' LIMIT ' . ($limit + 1) . ' OFFSET ' . (($page - 1) * $limit));
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    $out = []; $hidden = 0; $own = nsfw_user_blacklist_active();   // Sperrliste der Galerie: nur in der Liste, wie bei den anderen Quellen
    foreach (array_slice($rows, 0, $limit) as $r) {
        if (mbx_blocked((string)$r['path']) || ($own && nsfw_social_blocked([(string)$r['path']], [], [], $own))) { $hidden++; continue; }
        $out[] = mbx_post($r);
    }
    return ['posts' => $out, 'more' => $more, 'hidden' => $hidden, 'notes' => [], 'cursor' => $order === 'random' ? (string)$seed : '', 'why' => []];
}

/** Ordner für die Auswahl (nur solche mit sichtbaren Dateien, Namen relativ zum Basisordner) */
function mbx_folders(): array {
    // nur Einträge, die mit den heutigen Listen geprüft sind (der ganze Pfad, also auch jeder Ordner darüber)
    $l = site_db()->query("SELECT DISTINCT folder FROM medien_box WHERE hidden = 0 AND folder <> '' AND chk = " . mbx_rules())->fetchAll(PDO::FETCH_COLUMN);
    $all = [];
    foreach ($l as $f) {   // auch die Ordner darüber anbieten
        $p = '';
        foreach (explode('/', (string)$f) as $part) { $p = $p === '' ? $part : $p . '/' . $part; $all[$p] = true; }
    }
    $all = array_map('strval', array_keys($all));
    natcasesort($all);
    return array_slice(array_values($all), 0, 2000);
}

/** Quelle für die Galerie-Liste – null = steht nirgends (kein Recht, Tor zu oder noch nicht verbunden) */
function mbx_source(?array $u, array $G): ?array {
    if (!mbx_may($u, $G) || !mbx_connected()) return null;
    return ['name' => 'Storagebox', 'icon' => '🔞', 'hint' => 'Deine eigenen Dateien – Suche in Datei- und Ordnernamen (mit -wort ausschließen), leer = alles.',
        'nsfw' => true, 'sfw' => false, 'fmt' => 'box', 'auto' => false, 'cats' => null, 'needs_key' => false, 'user' => '', 'has_key' => false];
}

/** Antwort auf act=search&provider=storagebox oder null (wie unbekannte Quelle) */
function mbx_search_api(?array $u, array $G, array $in): ?array {
    if (!mbx_may($u, $G) || !mbx_connected()) return null;
    $page = (int)($in['page'] ?? 1);
    $r = mbx_search((string)($in['q'] ?? ''), (string)($in['order'] ?? 'new'), mb_substr((string)($in['folder'] ?? ''), 0, 2000), $page, (int)($in['limit'] ?? 40), (string)($in['cursor'] ?? ''));
    if ($page <= 1) $r['folders'] = mbx_folders();
    $r['mod'] = acc18_is_real_owner($u) || adult_mod_ok($u);
    return $r;
}

// ---------------------------------------------------------------- Ausblenden und Melden

/** dauerhaft ausblenden (Bezug Pfad + Größe: übersteht neue Einlese-Läufe) */
function mbx_hide(array $r, int $by, string $reason): void {
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO medien_box_hidden (hkey, ref, name, reason, by_id, at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([mbx_hkey((string)$r['path'], (int)$r['size']), (string)$r['id'], mb_substr((string)$r['path'], -200), $reason, $by, time()]);
    // schon von Hand ausgeblendet und nun gemeldet/entschieden: dann hebt es nur noch die Moderation auf
    if ($reason === 'meldung') $db->prepare('UPDATE medien_box_hidden SET reason = ?, ref = ? WHERE hkey = ?')->execute([$reason, (string)$r['id'], mbx_hkey((string)$r['path'], (int)$r['size'])]);
    $db->prepare('UPDATE medien_box SET hidden = 1 WHERE id = ?')->execute([(string)$r['id']]);
    require_once __DIR__ . '/medien_box_bild.php';
    mbx_cache_drop((string)$r['id']);
}
function mbx_unhide_ref(string $ref): void {
    $db = site_db();
    $db->prepare('DELETE FROM medien_box_hidden WHERE ref = ?')->execute([$ref]);
    $db->prepare('UPDATE medien_box SET hidden = 0 WHERE id = ?')->execute([$ref]);
}

/** Entscheidung der 18+-Moderation (gwfmod.php) übernehmen */
function mbx_decided(string $ref, string $do, int $by): void {
    if ($do === 'show') { mbx_unhide_ref($ref); return; }
    $st = site_db()->prepare('SELECT * FROM medien_box WHERE id = ?');
    $st->execute([$ref]);
    if ($r = $st->fetch(PDO::FETCH_ASSOC)) mbx_hide($r, $by, 'meldung');
    else site_db()->prepare("UPDATE medien_box_hidden SET reason = 'meldung' WHERE ref = ?")->execute([$ref]);
}

/** Meldung über den 18+-Meldeweg. „minderjährig“: dringend, sofort ausgeblendet, ohne Tagesgrenze. */
function mbx_report(array $u, string $id, string $reason, string $note): string {
    require_once __DIR__ . '/gwfmod.php';
    gwf_deps(); gwf_schema();
    if (!isset(GWF_REPORT_REASONS[$reason])) throw new NsfwError('Bitte einen Grund wählen.');
    $r = mbx_item($id);
    if ($r) {
        $now = in_array($reason, GWF_REPORT_INSTANT, true);
        gwf_report_store((int)$u['id'], ['src' => 'box', 'ref' => $id, 'uid' => 0], $reason, mb_substr(trim(mb_scrub($note)), 0, GWF_REPORT_NOTE_MAX), roles_is_owner($u) || $reason === 'minor');
        if ($now && ($reason === 'minor' || gwf_hidden_rows('box', $id))) mbx_hide($r, (int)$u['id'], 'meldung');
    }
    return GWF_REPORT_THANKS;
}

/** Aktionen box_* → Antwort oder null (= unbekannte Aktion für diese Person) */
function mbx_api(?array $u, array $G, string $act, array $in): ?array {
    if (!mbx_may($u, $G)) return null;
    $owner = mbx_owner($u, $G);
    $mod = $owner || adult_mod_ok($u);
    switch ($act) {
        case 'box_report':
            return ['msg' => mbx_report($u, (string)($in['id'] ?? ''), (string)($in['reason'] ?? ''), (string)($in['note'] ?? ''))];
        case 'box_hide':
            if (!$mod) return null;
            if (!($r = mbx_item((string)($in['id'] ?? '')))) throw new NsfwError('Nicht gefunden.');
            mbx_hide($r, (int)$u['id'], 'hand');
            mbx_log('Datei ausgeblendet', 'Kennung ' . $r['id']);
            return ['msg' => 'Ausgeblendet.'];
        case 'box_unhide':
            if (!$owner) return null;
            foreach (site_db()->query("SELECT ref FROM medien_box_hidden WHERE reason = 'hand'")->fetchAll(PDO::FETCH_COLUMN) as $ref) mbx_unhide_ref((string)$ref);
            set_setting(MBX_FLAG, '1');
            mbx_log('selbst Ausgeblendetes wieder eingeblendet');
            return ['msg' => 'Wieder eingeblendet.', 'card' => mbx_card_state()];
        case 'box_cfg':
            if (!$owner) return null;
            if (!empty($in['remove'])) { mbx_cfg_remove(); return ['ok' => true, 'msg' => 'Zugang entfernt.', 'card' => mbx_card_state()]; }
            $msg = mbx_cfg_save($in);
            return ['ok' => true, 'msg' => $msg, 'card' => mbx_card_state()];
        case 'box_test':
            if (!$owner) return null;
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            @set_time_limit(60);
            return mbx_test((string)($in['confirm'] ?? '')) + ['card' => mbx_card_state()];
        case 'box_reindex':
            if (!$owner) return null;
            if (!mbx_connected()) throw new NsfwError('Zuerst den Zugang verbinden und testen.');
            set_setting(MBX_FLAG, '1');
            return ['msg' => 'Vorgemerkt – das Einlesen beginnt in etwa einer Minute.', 'card' => mbx_card_state()];
    }
    return null;
}

// ---------------------------------------------------------------- Karte

/** Zustand ohne Passwort */
function mbx_card_state(): array {
    $c = mbx_cfg();
    $s = json_decode((string)setting(MBX_STATE, ''), true) ?: [];
    $hand = (int)site_db()->query("SELECT COUNT(*) FROM medien_box_hidden WHERE reason = 'hand'")->fetchColumn();
    $info = empty($s['at']) ? 'Noch nicht eingelesen.' : 'Zuletzt eingelesen ' . date('d.m.Y H:i', (int)$s['at']) . ' · ' . (int)$s['count'] . ' Dateien'
        . ((int)($s['blocked'] ?? 0) ? ' · ' . (int)$s['blocked'] . ' gesperrt (Namensprüfung)' : '')
        . ((int)($s['unreadable'] ?? 0) ? ' · ' . (int)$s['unreadable'] . ' mit nicht lesbarem Namen' : '')
        . (($s['msg'] ?? '') !== '' ? ' – unvollständig: ' . $s['msg'] : '');
    return ['host' => (string)($c['host'] ?? ''), 'user' => (string)($c['user'] ?? ''), 'has_pw' => !empty($c['pw']), 'verbunden' => mbx_connected($c),
        'msg' => (string)($c['msg'] ?? ''), 'cap_mb' => (int)($c['cap_mb'] ?? MBX_CAP_DEFAULT_MB), 'info' => $info, 'hand' => $hand];
}

/** Karte in den Einstellungen – nur für die Besitzerin ausgeben */
function mbx_card_html(string $class): string {
    $s = mbx_card_state();
    $state = $s['verbunden'] ? 'Verbunden (nur lesen)' : ($s['msg'] !== '' ? $s['msg'] : ($s['has_pw'] ? 'Noch nicht getestet' : 'Noch nicht verbunden'));
    return '<section class="' . e($class) . ' mbx-card" id="mbxCard" aria-labelledby="mbxCardT"><h2 id="mbxCardT">Storagebox-Galerie (nur lesen)</h2>'
        . '<p class="mbx-note">Wer das Recht „Storagebox-Galerie“ hat, sieht alles unter dem Basisordner dieses Sub-Accounts. Lege dort nichts Privates hinein.</p>'
        . '<p class="mbx-state' . ($s['verbunden'] ? ' ok' : '') . '" id="mbxState" role="status">' . e($state) . '</p>'
        . '<p class="mbx-info" id="mbxInfo">' . e($s['info']) . '</p>'
        . '<div id="mbxForm" data-form>'
        . '<label>Rechnername<input type="text" id="mbxHost" value="' . e($s['host']) . '" placeholder="u000000-sub2.your-storagebox.de" spellcheck="false" autocapitalize="none" autocomplete="off"></label>'
        . '<label>Benutzer<input type="text" id="mbxUser" value="' . e($s['user']) . '" placeholder="u000000-sub2" spellcheck="false" autocapitalize="none" autocomplete="off"></label>'
        . '<label>Passwort<input type="password" id="mbxPw" autocomplete="new-password" placeholder="' . ($s['has_pw'] ? 'leer lassen = behalten' : 'Passwort des Sub-Accounts') . '"></label>'
        . '<label>Zwischenspeicher (MB)<input type="number" id="mbxCap" min="100" max="20480" step="1" value="' . (int)$s['cap_mb'] . '"></label>'
        . '<div class="mbx-row"><button type="button" class="btn btn-sm" data-mbx="save">Speichern</button><button type="button" class="btn btn-sm" data-mbx="test">Verbindung testen</button>'
        . '<button type="button" class="btn btn-sm" data-mbx="reindex">Jetzt neu einlesen</button><button type="button" class="btn btn-sm" data-mbx="remove">entfernen</button>'
        . '<button type="button" class="btn btn-sm" data-mbx="unhide"' . ($s['hand'] ? '' : ' hidden') . '>selbst Ausgeblendetes wieder zeigen</button></div></div>'
        . '<details><summary>So legst du den Sub-Account an</summary><ol>'
        . '<li>Hetzner Console → deine Storage Box → „Sub-accounts“ → ein NEUER Sub-Account (nicht der von „Mein Speicher“).</li>'
        . '<li>Basisordner: genau der Ordner, den du hier sehen willst.</li>'
        . '<li>Einschalten: „SSH-Unterstützung“, „Externe Erreichbarkeit“ und unbedingt „Nur lesen“.</li>'
        . '<li>Passwort setzen, hier eintragen, speichern, testen. Der Test versucht zu schreiben und muss abgelehnt werden.</li></ol></details></section>';
}

/** Stylesheet, Datenblock und Skript – nur ausgeben, wenn die Person die Quelle oder die Karte bekommt */
function mbx_assets_html(array $G, ?array $u): string {
    require_once __DIR__ . '/gwfmod.php';
    // Texte nur von hier (hinter dem Tor) – das Skript selbst ist öffentlich und nennt keine
    $t = ['reasons' => GWF_REPORT_REASONS, 'instant' => GWF_REPORT_INSTANT, 'reason' => 'Grund', 'note' => 'Notiz (freiwillig)', 'send' => 'Meldung senden', 'report' => 'Melden', 'hide' => 'Ausblenden',
        'ask' => 'Diese Datei dauerhaft aus der Galerie ausblenden? Auf der Box bleibt sie.',
        'fetch' => 'Bild wird geholt …', 'fetchv' => 'Video wird geholt …', 'none' => 'Keine Vorschau möglich',
        'gone' => mbx_owner($u, $G) ? 'Die Datei ließ sich nicht holen – verschoben, gelöscht oder nicht lesbar? In den Einstellungen → „Jetzt neu einlesen“.'
            : 'Die Datei ließ sich nicht holen. Bitte später noch einmal probieren.',
        'slow' => 'Noch nicht fertig geholt.', 'slowall' => 'Nicht alle Vorschauen sind geladen.', 'again' => 'Noch einmal versuchen'];
    return '<link rel="stylesheet" href="assets/css/medien-box.css"><script type="application/json" id="mbxText">' . json_encode($t, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script><script src="assets/js/medien-box.js"></script>';
}
