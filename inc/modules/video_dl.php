<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Video-Downloader für YouTube und Twitch in GhostMedia (Grauzonen-Werkzeug, Besitzerin 2026-12-24) – eigene Umsetzung, lädt mit dem Programm
 * yt-dlp (Unlicense, github.com/yt-dlp/yt-dlp) und ffmpeg.
 *
 * Rechte: „media.dl_twitch“ und „media.dl_youtube“ – nur als Einzelfreigabe der Besitzerin je Konto (nie Rolle, nie RootAdmin von selbst, nie
 * „Ansicht als Rolle“). Die Besitzerin (echtes Konto) hat beide immer.
 * YouTube für alle anderen: nur Videos mit Creative-Commons-Lizenz oder von Kanälen auf der Erlaubnis-Liste (OLG Hamburg 5 U 54/23, § 95a UrhG).
 * Für das echte Konto der Besitzerin gilt diese Regel nicht (Entscheidung 2026-12-24), dazu bis 4K, Playlists, 20 GB je Datei, keine Mengengrenzen.
 * Für alle gleich: keine DRM-Umgehung, keine Cookies/Anmeldung, keine Altersschranken-Umgehung, keine Live-Streams, nur öffentliche Videos.
 *
 * Ablauf: Die Seite reiht nur Quelle + geprüfte ID ein (Tabelle video_dl). tools/video-dl.php (Minuten-Timer, Webseiten-Benutzer) prüft Recht und
 * Regel direkt vor dem Laden erneut, lädt in einen Wegwerf-Ordner unter data/video-dl/ und legt die Datei dort bereit (24 h) bzw. – nur für
 * die Besitzerin – auf die Storage Box (Funktionen aus medien_ablage.php).
 * Nichts verrät das Werkzeug: Aufträge stehen in keinem Protokoll, Änderungen der Kanal-Liste nur in ihrer eigenen Liste, Übersetzungen nur hinter
 * dem Recht (inc/data/video_dl.tsv, nie im öffentlichen Wörterbuch).
 * Test-Haken: $GLOBALS['__vd_ytdlp'] = [Programm, Argument, …] statt yt-dlp, $GLOBALS['__vd_free'] = freier Platz, $GLOBALS['__vd_max'] = Größe je Datei,
 * $GLOBALS['__vd_sleep'] = Pause, $GLOBALS['__vd_recheck'] / ['__vd_sink'] = Prüfabstand und Ziel beim Ausliefern.
 */
require_once __DIR__ . '/medien_ablage.php';

const VD_PERMS = ['twitch' => 'media.dl_twitch', 'youtube' => 'media.dl_youtube'];
const VD_NAMES = ['twitch' => 'Twitch', 'youtube' => 'YouTube'];
const VD_QUALS = ['best' => 'Beste bis 1080p', '720' => '720p', 'ton' => 'Nur Ton (MP3)', 'tonorig' => 'Nur Ton (Original, M4A/Opus)'];
const VD_AUDIO = ['ton', 'tonorig'];      // nur Ton: Dateiname mit Titel
const VD_TITLE_MAX = 100;
const VD_QUAL_OWNER = ['uhd' => 'Beste (bis 4K)'];
const VD_EXTRACTORS = 'youtube,twitch:vod,twitch:clips';
const VD_BIN = '/usr/local/bin/yt-dlp';
const VD_MAX_BYTES = 2147483648;          // 2 GB je Datei
const VD_MAX_BYTES_OWNER = 21474836480;   // Besitzerin: 20 GB
const VD_MAX_LYING = 10737418240;         // je Konto zusammen 10 GB liegend (nicht Besitzerin)
const VD_MAX_OPEN = 5;                    // nicht Besitzerin
const VD_MAX_DAY = 20;                    // nicht Besitzerin
const VD_LIST_MAX = 200;                  // Videos je Playlist-Auftrag
const VD_FILE_TTL = 86400;                // „Auf mein Gerät“: 24 Stunden
const VD_KEEP = 2592000;                  // Einträge 30 Tage
const VD_TRIES = 2;
const VD_SETTING_CHANNELS = 'video_dl_kanaele';
const VD_CHANNEL_MAX = 150;
const VD_SETTING_CHANNEL_LOG = 'video_dl_kanal_log';
const VD_SETTING_PAUSE = 'video_dl_pause';   // Quelle bremst: {quelle: {bis, stufe}}
const VD_SETTING_TURN = 'video_dl_reihe';    // Reihum je Konto: {uid: laufende Nummer}
const VD_PAUSE_FIRST = 300;
const VD_PAUSE_MAX = 21600;                  // höchstens 6 Stunden
const VD_BRAKE_MAX = 5;                      // so oft darf die Quelle denselben Auftrag bremsen, dann ist er gescheitert
const VD_SETTING_SPACE = 'video_dl_platz';   // zu wenig Platz: {bis, stufe}
const VD_SPACE_MAX = 3600;                   // höchstens 1 Stunde warten
const VD_GAP = 5;                            // Sekunden zwischen zwei Videos derselben Quelle
const VD_STREAMS = 3;                        // gleichzeitige Abrufe je Konto
const VD_CHANNEL_RE = '/^UC[A-Za-z0-9_-]{22}$/D';
/** echter Inhaltstyp → Endung */
const VD_MIME = ['video/mp4' => 'mp4', 'video/x-m4v' => 'mp4', 'video/webm' => 'webm', 'video/x-matroska' => 'mkv', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a',
    'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/ogg' => 'ogg', 'application/ogg' => 'ogg', 'audio/webm' => 'webm'];
const VD_TYPES = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska', 'm4a' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'opus' => 'audio/ogg'];
const VD_NOT_FREE = 'Dieses Video ist nicht frei lizenziert und der Kanal ist nicht freigegeben.';
const VD_NOT_READY = 'Der Downloader ist auf dem Server noch nicht eingerichtet – der Auftrag wartet.';
const VD_DENIED = 'Nicht freigegeben.';

/** Auftrag abgelehnt oder gescheitert (fester deutscher Text, nie Ausgabe von yt-dlp) */
class VdFail extends RuntimeException {}
/** Die Quelle bremst oder hält uns für einen Bot: nicht der Auftrag ist schuld, die Quelle ruht eine Weile */
final class VdBusy extends VdFail {}

// ---------------------------------------------------------------- Rechte

/** nur das echte Konto der Besitzerin – nie „Ansicht als Rolle“, nie RootAdmin */
function vd_is_owner(?array $u): bool { return ma_allowed($u); }

/** erlaubte Quellen dieses Kontos → ['twitch', 'youtube'] (direkt aus den Einzelrechten, nie aus Rollen oder RootAdmin-Status) */
function vd_sources(?array $u): array {
    if (!$u || empty($u['id']) || !empty($u['preview']) || empty($u['active']) || (function_exists('user_expired') && user_expired($u))) return [];
    if (vd_is_owner($u)) return array_keys(VD_PERMS);
    $have = uperm_active((int)$u['id']);
    return array_keys(array_filter(VD_PERMS, fn($p) => in_array($p, $have, true)));
}

function vd_quals(bool $owner): array { return $owner ? VD_QUAL_OWNER + VD_QUALS : VD_QUALS; }
function vd_max(bool $owner): int { return (int)($GLOBALS['__vd_max'] ?? ($owner ? VD_MAX_BYTES_OWNER : VD_MAX_BYTES)); }

// ---------------------------------------------------------------- Adressen

/**
 * Adresse streng zerlegen → ['quelle', 'art' (video|clip|liste), 'vid']. Nur die Quellen in $sources; Playlists nur mit $lists.
 * Die Adresse für yt-dlp baut vd_url() allein aus diesen geprüften Teilen neu.
 */
function vd_parse(string $in, array $sources, bool $lists = false): array {
    $hint = [];
    if (in_array('youtube', $sources, true)) $hint[] = 'ein YouTube-Video (watch, youtu.be, shorts' . ($lists ? ', Playlist' : '') . ')';
    if (in_array('twitch', $sources, true)) $hint[] = 'ein Twitch-VOD oder -Clip';
    $no = new NsfwError('Diese Adresse geht nicht – erlaubt ist ' . implode(' oder ', $hint) . '.');
    $in = trim($in);
    if ($in === '' || strlen($in) > 300 || preg_match('/[^\x21-\x7e]|[\\\\"\'<>]/', $in)) throw $no;
    if (!preg_match('#^https?://#i', $in)) $in = 'https://' . $in;
    $p = parse_url($in);
    if (!is_array($p) || isset($p['user']) || isset($p['pass']) || isset($p['port'])) throw $no;
    $host = strtolower((string)($p['host'] ?? ''));
    $path = (string)($p['path'] ?? '');
    parse_str((string)($p['query'] ?? ''), $q);
    $yt = '[A-Za-z0-9_-]{11}';
    $r = null;
    if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
        if ($path === '/watch' && is_string($q['v'] ?? null) && preg_match('/^' . $yt . '$/D', $q['v'])) $r = ['youtube', 'video', $q['v']];
        elseif (preg_match('#^/shorts/(' . $yt . ')/?$#D', $path, $m)) $r = ['youtube', 'video', $m[1]];
        elseif ($lists && $path === '/playlist' && is_string($q['list'] ?? null) && preg_match('/^[A-Za-z0-9_-]{10,64}$/D', $q['list'])) $r = ['youtube', 'liste', $q['list']];
    } elseif ($host === 'youtu.be') {
        if (preg_match('#^/(' . $yt . ')/?$#D', $path, $m)) $r = ['youtube', 'video', $m[1]];
    } elseif ($host === 'clips.twitch.tv') {
        if (preg_match('#^/([A-Za-z0-9][A-Za-z0-9_-]{3,99})/?$#D', $path, $m)) $r = ['twitch', 'clip', $m[1]];
    } elseif (in_array($host, ['twitch.tv', 'www.twitch.tv', 'm.twitch.tv'], true)) {
        if (preg_match('#^/videos/(\d{1,20})/?$#D', $path, $m)) $r = ['twitch', 'video', $m[1]];
        elseif (preg_match('#^/[A-Za-z0-9_]{3,25}/clip/([A-Za-z0-9][A-Za-z0-9_-]{3,99})/?$#D', $path, $m)) $r = ['twitch', 'clip', $m[1]];
    }
    if ($r === null || !in_array($r[0], $sources, true)) throw $no;
    return ['quelle' => $r[0], 'art' => $r[1], 'vid' => $r[2]];
}

function vd_url(string $quelle, string $art, string $vid): string {
    if ($quelle === 'youtube') return $art === 'liste' ? 'https://www.youtube.com/playlist?list=' . $vid : 'https://www.youtube.com/watch?v=' . $vid;
    return $art === 'clip' ? 'https://clips.twitch.tv/' . $vid : 'https://www.twitch.tv/videos/' . $vid;
}

/** Dateiname <quelle>_<ID>.<endung> */
function vd_name(string $quelle, string $vid, string $ext): string {
    return (isset(VD_PERMS[$quelle]) ? $quelle : 'video') . '_' . substr((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', $vid), 0, 100) . '.' . (isset(VD_TYPES[$ext]) ? $ext : 'bin');
}

/**
 * Name einer Ton-Datei „Titel [ID].endung“ – Titel bereinigt nach denselben Zeichenregeln wie ma_folder. Leer, ungeeignet oder länger als
 * 100 Zeichen ⇒ <quelle>_<ID>.<endung>.
 */
function vd_title_name(string $title, string $quelle, string $vid, string $ext): string {
    if (class_exists('Normalizer')) { $n = Normalizer::normalize($title, Normalizer::FORM_C); $title = $n === false ? '' : $n; }
    $t = (string)preg_replace('/[^\p{L}\p{M}\p{N} _.()-]+/u', ' ', $title);
    $t = trim((string)preg_replace('/ {2,}/', ' ', $t), ' ');
    $t = rtrim((string)preg_replace('/^[^\p{L}\p{N}_(]+/u', '', $t), ' .');
    $name = $t . ' [' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $vid) . '].' . $ext;
    if ($t === '' || !isset(VD_TYPES[$ext]) || mb_strlen($t) > VD_TITLE_MAX || strlen($name) > 240 || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/i', $t)) return vd_name($quelle, $vid, $ext);
    return $name;
}
/** Anzeigename eines Eintrags */
function vd_row_name(array $r): string {
    if (($r['name'] ?? '') !== '') return (string)$r['name'];
    return ($r['art'] ?? '') === 'liste' ? 'Playlist ' . $r['vid'] : $r['quelle'] . '_' . $r['vid'];
}

// ---------------------------------------------------------------- Ordner und Dateien

function vd_workdir(string $sub = ''): string {
    $d = DATA_DIR . '/video-dl';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    if ($sub !== '') { $d .= '/' . $sub; if (!is_dir($d)) @mkdir($d, 0700, true); }
    return $d;
}
/** Pfad der bereitliegenden Datei eines Eintrags oder null */
function vd_file(array $row): ?string {
    if (($row['status'] ?? '') !== 'fertig' || ($row['ziel'] ?? '') !== 'geraet' || !preg_match('/^\d+-[a-f0-9]{16}\.[a-z0-9]{2,4}$/D', (string)$row['datei'])) return null;
    if ((int)$row['done'] + VD_FILE_TTL < time()) return null;
    $f = vd_workdir('dateien') . '/' . $row['datei'];
    return is_file($f) && !is_link($f) ? $f : null;
}
function vd_unlink(array $row): void {
    if (preg_match('/^\d+-[a-f0-9]{16}\.[a-z0-9]{2,4}$/D', (string)($row['datei'] ?? ''))) @unlink(vd_workdir('dateien') . '/' . $row['datei']);
}
function vd_rmtree(string $d): void {
    if (is_link($d) || !is_dir($d)) { @unlink($d); return; }
    foreach (scandir($d) ?: [] as $x) if ($x !== '.' && $x !== '..') vd_rmtree($d . '/' . $x);
    @rmdir($d);
}
function vd_dirsize(string $d): int {
    clearstatcache();
    $n = 0;
    foreach (@scandir($d) ?: [] as $x) if ($x !== '.' && $x !== '..' && is_file($d . '/' . $x)) $n += (int)@filesize($d . '/' . $x);
    return $n;
}
function vd_free(): float { return (float)($GLOBALS['__vd_free'] ?? (@disk_free_space(vd_workdir()) ?: 0)); }
function vd_size(int $b): string { return $b >= 1073741824 ? round($b / 1073741824) . ' GB' : max(1, round($b / 1048576)) . ' MB'; }

/** Abgelaufene Dateien, alte Einträge und herrenlose Dateien entfernen */
function vd_cleanup(): void {
    $db = site_db();
    $q = $db->prepare("SELECT * FROM video_dl WHERE status = 'fertig' AND ziel = 'geraet' AND datei <> '' AND done < ?");
    $q->execute([time() - VD_FILE_TTL]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { vd_unlink($r); $db->prepare("UPDATE video_dl SET status = 'weg', datei = '', bytes = 0 WHERE id = ?")->execute([$r['id']]); }
    $db->prepare("DELETE FROM video_dl WHERE status IN ('fertig', 'da', 'fehler', 'weg') AND created < ?")->execute([time() - VD_KEEP]);
    $keep = array_flip($db->query("SELECT datei FROM video_dl WHERE datei <> ''")->fetchAll(PDO::FETCH_COLUMN));
    foreach (glob(vd_workdir('dateien') . '/*') ?: [] as $f) if (!isset($keep[basename($f)]) && (int)@filemtime($f) < time() - 3600) @unlink($f);
}

// ---------------------------------------------------------------- Warteschlange

function vd_lying(int $uid): int {
    $q = site_db()->prepare("SELECT COALESCE(SUM(bytes), 0) FROM video_dl WHERE user_id = ? AND status = 'fertig' AND ziel = 'geraet' AND datei <> ''");
    $q->execute([$uid]);
    return (int)$q->fetchColumn();
}

/** Auftrag einreihen. $in: url, qual, ziel (geraet|speicher), ordner → ['msg', 'neu' => bool] */
function vd_add(array $u, array $in): array {
    $uid = (int)$u['id'];
    $sources = vd_sources($u);
    if (!$sources) throw new NsfwError('Unbekannte Aktion.');
    $owner = vd_is_owner($u);
    $p = vd_parse((string)($in['url'] ?? ''), $sources, $owner);
    $qual = (string)($in['qual'] ?? 'best');
    if (!isset(vd_quals($owner)[$qual])) throw new NsfwError('Diese Qualität gibt es nicht.');
    $ziel = 'geraet'; $folder = '';
    if (($in['ziel'] ?? '') === 'speicher') {
        if (!$owner) throw new NsfwError('Unbekanntes Ziel.');
        if (!ma_connected()) throw new NsfwError('Dein Speicher ist noch nicht verbunden (Einstellungen).');
        $ziel = 'speicher';
        $folder = ma_folder_pick($in['ordner'] ?? '', false);
    }
    $db = site_db();
    $q = $db->prepare("SELECT * FROM video_dl WHERE user_id = ? AND quelle = ? AND vid = ? AND qual = ? AND ziel = ? AND status IN ('neu', 'laedt', 'fertig')");
    $q->execute([$uid, $p['quelle'], $p['vid'], $qual, $ziel]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (ma_folder_key((string)$r['ordner']) !== ma_folder_key($folder)) continue;   // Ordnernamen nie in SQL vergleichen (MariaDB: „Füchse“ = „Fuchse“)
        if ($r['status'] !== 'fertig' || ($ziel === 'geraet' && vd_file($r) !== null)) return ['neu' => false, 'msg' => 'Steht schon in der Liste.'];
    }
    if (!$owner) {
        $c = $db->prepare("SELECT COUNT(*) FROM video_dl WHERE user_id = ? AND status IN ('neu', 'laedt')");
        $c->execute([$uid]);
        if ((int)$c->fetchColumn() >= VD_MAX_OPEN) throw new NsfwError('Höchstens ' . VD_MAX_OPEN . ' offene Aufträge – bitte warten.');
        $c = $db->prepare('SELECT COUNT(*) FROM video_dl WHERE user_id = ? AND created > ?');
        $c->execute([$uid, time() - 86400]);
        if ((int)$c->fetchColumn() >= VD_MAX_DAY) throw new NsfwError('Höchstens ' . VD_MAX_DAY . ' Downloads in 24 Stunden.');
        if (vd_lying($uid) >= VD_MAX_LYING) throw new NsfwError('Es liegen schon ' . vd_size(VD_MAX_LYING) . ' bereit – bitte erst speichern und löschen.');
    }
    $note = ($bis = vd_paused($p['quelle'])) ? vd_pause_text($p['quelle'], $bis) : (($bis = vd_space_until()) ? vd_space_text($bis) : '');
    $db->prepare("INSERT INTO video_dl (user_id, quelle, art, vid, qual, ziel, ordner, status, fehler, created) VALUES (?, ?, ?, ?, ?, ?, ?, 'neu', ?, ?)")
        ->execute([$uid, $p['quelle'], $p['art'], $p['vid'], $qual, $ziel, $folder, $note, time()]);
    if ($ziel === 'speicher') ma_folder_remember($folder, false);
    return ['neu' => true, 'msg' => ($p['art'] === 'liste' ? 'Playlist eingereiht (höchstens ' . VD_LIST_MAX . ' Videos).' : 'Eingereiht.') . (vd_ready() ? ($note !== '' ? ' ' . $note : '') : ' ' . VD_NOT_READY)];
}

/** Löschen bzw. abbrechen (eigener Eintrag) */
function vd_delete(int $uid, int $id): bool {
    $q = site_db()->prepare('SELECT * FROM video_dl WHERE id = ? AND user_id = ?');
    $q->execute([$id, $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!$r) return false;
    vd_unlink($r);
    site_db()->prepare("UPDATE video_dl SET status = 'weg', datei = '', bytes = 0 WHERE id = ?")->execute([$id]);
    return true;
}

/** Live-Zeilen: laufend, die nächsten wartenden, zuletzt fertige – nur erlaubte Quellen */
function vd_live(array $u): array {
    $sources = vd_sources($u);
    if (!$sources) return ['live' => [], 'offen' => 0];
    $in = ' AND quelle IN (' . implode(',', array_fill(0, count($sources), '?')) . ')';
    $args = array_merge([(int)$u['id']], $sources);
    $out = [];
    foreach (["status = 'laedt' ORDER BY id LIMIT 1", "status = 'neu' ORDER BY id LIMIT 3", "status IN ('fertig', 'da', 'fehler') ORDER BY done DESC, id DESC LIMIT 8"] as $w) {
        $q = site_db()->prepare('SELECT * FROM video_dl WHERE user_id = ?' . $in . ' AND ' . $w);
        $q->execute($args);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ready = vd_file($r) !== null;
            $name = vd_row_name($r);
            $x = ['id' => (int)$r['id'], 'name' => ($r['ordner'] !== '' ? $r['ordner'] . '/' : '') . $name, 'status' => (string)$r['status'], 'bytes' => (int)$r['bytes'],
                'ziel' => (string)$r['ziel'], 'grund' => in_array($r['status'], ['neu', 'fehler'], true) ? (string)$r['fehler'] : ''];
            if ($r['status'] === 'laedt') $x['lauf'] = vd_progress_read((int)$r['id']);
            if ($ready) $x += ['holen' => 'medien.php?vdl=' . (int)$r['id'], 'bis' => (int)$r['done'] + VD_FILE_TTL];
            $out[] = $x;
        }
    }
    $c = site_db()->prepare("SELECT COUNT(*) FROM video_dl WHERE user_id = ? AND status IN ('neu', 'laedt')" . $in);
    $c->execute($args);
    return ['live' => $out, 'offen' => (int)$c->fetchColumn()];
}

// ---------------------------------------------------------------- Kanäle mit Erlaubnis (nur die Besitzerin)

function vd_channels(): array {
    $q = site_db()->prepare('SELECT value FROM settings WHERE key = ?');
    $q->execute([VD_SETTING_CHANNELS]);
    $j = json_decode((string)$q->fetchColumn(), true); $q->closeCursor();
    return array_values(array_filter(is_array($j) ? $j : [], fn($c) => is_array($c) && preg_match(VD_CHANNEL_RE, (string)($c['id'] ?? ''))));
}
/** Änderungen an der Liste – eigene Aufzeichnung, nur die Besitzerin sieht sie (nie im allgemeinen Protokoll) */
function vd_channel_log(): array {
    $j = json_decode(setting(VD_SETTING_CHANNEL_LOG, '[]'), true);
    return is_array($j) ? $j : [];
}
function vd_channel_logged(string $what, string $id, string $note): void {
    $l = vd_channel_log();
    array_unshift($l, ['at' => time(), 'was' => $what, 'id' => $id, 'note' => $note]);
    set_setting(VD_SETTING_CHANNEL_LOG, (string)json_encode(array_slice($l, 0, 200), JSON_UNESCAPED_UNICODE));
}
function vd_channel_add(array $u, string $in, string $note): array {
    if (!vd_is_owner($u)) throw new NsfwError('Unbekannte Aktion.');
    $in = trim($in);
    if (preg_match('#^(?:https?://)?(?:www\.|m\.)?youtube\.com/channel/(UC[A-Za-z0-9_-]{22})/?(?:\?.*)?$#D', $in, $m)) $in = $m[1];
    if (!preg_match(VD_CHANNEL_RE, $in)) throw new NsfwError('Bitte die Kanal-ID eingeben (beginnt mit UC, 24 Zeichen) oder die Adresse youtube.com/channel/UC….');
    $note = mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $note)), 0, 120);
    if ($note === '') throw new NsfwError('Bitte eine Notiz eintragen (wer ist das, wie kam die Erlaubnis?).');
    $list = array_values(array_filter(vd_channels(), fn($c) => $c['id'] !== $in));
    if (count($list) >= VD_CHANNEL_MAX) throw new NsfwError('Höchstens ' . VD_CHANNEL_MAX . ' Kanäle.');
    $list[] = ['id' => $in, 'note' => $note, 'at' => time()];
    set_setting(VD_SETTING_CHANNELS, (string)json_encode($list, JSON_UNESCAPED_UNICODE));
    vd_channel_logged('eingetragen', $in, $note);
    return $list;
}
function vd_channel_del(array $u, string $id): array {
    if (!vd_is_owner($u)) throw new NsfwError('Unbekannte Aktion.');
    $all = vd_channels();
    $list = array_values(array_filter($all, fn($c) => $c['id'] !== $id));
    if (count($list) !== count($all)) {
        set_setting(VD_SETTING_CHANNELS, (string)json_encode($list, JSON_UNESCAPED_UNICODE));
        vd_channel_logged('entfernt', $id, '');
    }
    return $list;
}

// ---------------------------------------------------------------- Aktionen der Seite (nur mit vd_sources() != [] aufrufen)

function vd_api(array $u, string $act, array $in): array {
    switch ($act) {
        case 'vdl_add':
            return vd_add($u, $in) + ['stand' => vd_live($u)];
        case 'vdl_status':
            return ['stand' => vd_live($u)];
        case 'vdl_delete':
            vd_delete((int)$u['id'], (int)($in['id'] ?? 0));
            return ['stand' => vd_live($u)];
        case 'vdl_channel_add':
            $list = vd_channel_add($u, (string)($in['kanal'] ?? ''), (string)($in['notiz'] ?? ''));
            return ['kanaele' => vd_channels_view($list), 'verlauf' => vd_channels_view(vd_channel_log())];
        case 'vdl_channel_del':
            $list = vd_channel_del($u, (string)($in['kanal'] ?? ''));
            return ['kanaele' => vd_channels_view($list), 'verlauf' => vd_channels_view(vd_channel_log())];
    }
    throw new NsfwError('Unbekannte Aktion.');
}
function vd_channels_view(array $list): array { return array_map(fn($c) => ['id' => (string)$c['id'], 'note' => (string)($c['note'] ?? ''), 'am' => date('d.m.Y H:i', (int)$c['at']), 'was' => (string)($c['was'] ?? '')], $list); }

// ---------------------------------------------------------------- Ausliefern („Auf mein Gerät“)

/** → null (nicht vorhanden bzw. nicht deins / Recht weg) | ['code', 'headers', 'file', 'start', 'len'] */
function vd_serve(?array $u, int $id, string $range = '', string $ifRange = ''): ?array {
    $sources = vd_sources($u);
    if (!$sources || $id <= 0) return null;
    $q = site_db()->prepare('SELECT * FROM video_dl WHERE id = ? AND user_id = ?');
    $q->execute([$id, (int)$u['id']]);
    $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!$r || !in_array($r['quelle'], $sources, true) || ($f = vd_file($r)) === null) return null;
    clearstatcache(true, $f);
    $size = (int)filesize($f);
    $ext = pathinfo($f, PATHINFO_EXTENSION);
    $h = ['Content-Type: ' . (VD_TYPES[$ext] ?? 'application/octet-stream'), 'Content-Disposition: attachment; filename="' . vd_name($r['quelle'], $r['vid'], $ext) . '"'
        . ($r['name'] !== '' && $r['name'] !== vd_name($r['quelle'], $r['vid'], $ext) ? "; filename*=UTF-8''" . rawurlencode((string)$r['name']) : ''),
        'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store', 'Accept-Ranges: bytes', "Content-Security-Policy: default-src 'none'",
        'X-Accel-Buffering: no'];   // nginx soll nicht erst alles puffern (sonst wirkt ein Entzug nicht und große Dateien landen in Zwischendateien)
    $etag = '"vd-' . (int)$r['id'] . '-' . $size . '-' . (int)$r['done'] . '"';   // fest, solange es dieselbe Datei ist
    $h[] = 'ETag: ' . $etag;
    if ($ifRange !== '' && trim($ifRange) !== $etag) $range = '';   // RFC 9110: passt If-Range nicht, kommt die ganze Datei
    $start = 0; $end = $size - 1; $code = 200;
    if (preg_match('/^bytes=(\d*)-(\d*)$/D', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $start = max(0, $size - (int)$m[2]);
        else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) return ['code' => 416, 'headers' => array_merge($h, ['Content-Range: bytes */' . $size]), 'file' => $f, 'start' => 0, 'len' => 0];
        $code = 206;
        $h[] = 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size;
    }
    $len = max(0, $end - $start + 1);
    $h[] = 'Content-Length: ' . $len;
    return ['code' => $code, 'headers' => $h, 'file' => $f, 'start' => $start, 'len' => $len];
}
/** $still(): während langer Abrufe etwa alle 5 s neu geprüft – false bricht ab (Recht entzogen, gelöscht) */
function vd_emit(array $r, bool $head, ?callable $still = null): void {
    if (!headers_sent()) { header_remove('Content-Security-Policy'); http_response_code($r['code']); foreach ($r['headers'] as $x) header($x); }
    if ($head || $r['len'] <= 0) return;
    @set_time_limit(0);
    $sink = $GLOBALS['__vd_sink'] ?? null;
    if ($sink === null) while (ob_get_level() > 0) @ob_end_clean();
    $fh = fopen($r['file'], 'rb');
    if (!$fh) return;
    fseek($fh, $r['start']);
    $every = (float)($GLOBALS['__vd_recheck'] ?? 5);
    for ($left = $r['len'], $next = microtime(true) + $every; $left > 0 && !connection_aborted();) {
        if ($still && microtime(true) >= $next) {
            if (!$still()) break;
            $next = microtime(true) + $every;
        }
        $d = fread($fh, (int)min(262144, $left));
        if ($d === false || $d === '') break;
        if ($sink) $sink($d); else { echo $d; flush(); }
        $left -= strlen($d);
    }
    fclose($fh);
}
/** Darf dieses Konto diese Datei JETZT noch abrufen? (frisch gelesen) */
function vd_may_still(int $uid, int $id): bool {
    ma_refresh();
    return vd_serve(user_load($uid), $id) !== null;
}
/** Höchstens VD_STREAMS gleichzeitige Abrufe je Konto → offene Sperrdatei (bis zum Ende behalten) oder null */
function vd_slot(int $uid) {
    $d = vd_workdir('abruf');
    for ($i = 0; $i < VD_STREAMS; $i++) {
        $fh = fopen($d . '/' . $uid . '-' . $i . '.lock', 'c');
        if ($fh && flock($fh, LOCK_EX | LOCK_NB)) return $fh;
        if ($fh) fclose($fh);
    }
    return null;
}

// ---------------------------------------------------------------- yt-dlp

function vd_bin(): array { return (array)($GLOBALS['__vd_ytdlp'] ?? [VD_BIN]); }
/** Programme vorhanden? (yt-dlp und ffmpeg) */
function vd_ready(): bool {
    if (isset($GLOBALS['__vd_ytdlp'])) return is_file((string)end($GLOBALS['__vd_ytdlp']));
    return @is_executable(VD_BIN) && (@is_executable('/usr/bin/ffmpeg') || @is_executable('/usr/local/bin/ffmpeg'));
}

/** feste Grund-Argumente: keine Konfiguration, keine Plugins, kein exec, keine Cookies, nur die drei Erkenner */
function vd_args(bool $list = false): array {
    return array_merge(vd_bin(), ['--ignore-config', '--no-config-locations', '--no-plugin-dirs', '--no-exec', $list ? '--yes-playlist' : '--no-playlist', '--no-cache-dir',
        '--no-cookies', '--no-cookies-from-browser', '--use-extractors', $list ? 'youtube:tab' : VD_EXTRACTORS, '--socket-timeout', '30', '--retries', '3', '--color', 'never']);
}
function vd_format(string $qual): array {
    // MP3 für einfache Abspieler: beste VBR-Qualität, Titel und Kanal/Interpret als ID3 v2.3 (zusätzlich v1)
    if ($qual === 'ton') return ['-f', 'ba/b', '-x', '--audio-format', 'mp3', '--audio-quality', '0', '--embed-metadata', '--no-embed-chapters', '--no-embed-info-json',
        '--postprocessor-args', 'Metadata:-id3v2_version 3 -write_id3v1 1'];
    if ($qual === 'tonorig') return ['-f', 'ba/b', '-x', '--audio-format', 'best'];   // ohne Umwandlung (M4A oder Opus)
    $h = $qual === 'uhd' ? 2160 : ($qual === '720' ? 720 : 1080);
    return ['-f', 'bv*[height<=?' . $h . ']+ba/b[height<=?' . $h . ']', '-S', 'res,vcodec:h264,acodec:aac', '--merge-output-format', 'mp4/webm/mkv'];
}

/**
 * Prozess ohne Shell, in eigener Prozessgruppe (ffmpeg wird mit beendet). $line je Ausgabezeile, $tick() etwa jede Sekunde – '' = weiter,
 * sonst Abbruch mit diesem Grund. → ['rc', 'out', 'err', 'abbruch']
 */
function vd_proc(array $argv, string $dir, int $timeout, ?callable $line = null, ?callable $tick = null): array {
    if (is_executable('/usr/bin/setsid')) array_unshift($argv, '/usr/bin/setsid');
    $env = ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8', 'HOME' => $dir, 'XDG_CONFIG_HOME' => $dir, 'TMPDIR' => $dir,
        'YTDLP_NO_PLUGINS' => '1', 'PYTHONNOUSERSITE' => '1'] + (array)($GLOBALS['__vd_env'] ?? []);
    $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, $env);
    if (!is_resource($p)) return ['rc' => 127, 'out' => '', 'err' => '', 'abbruch' => ''];
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $out = ''; $err = ''; $buf = ''; $rc = 124; $why = ''; $end = microtime(true) + $timeout; $due = 0.0; $pid = (int)proc_get_status($p)['pid'];
    $read = function () use (&$out, &$err, &$buf, $pipes, $line) {
        $d = (string)stream_get_contents($pipes[1]);
        if ($line) {
            $buf .= $d;
            while (($i = strpos($buf, "\n")) !== false) { $l = substr($buf, 0, $i); $buf = substr($buf, $i + 1); $line($l); if (strncmp($l, 'GNVD ', 5) !== 0 && strlen($out) < 65536) $out .= $l . "\n"; }
        } elseif (strlen($out) < 33554432) $out .= $d;
        $e = (string)stream_get_contents($pipes[2]);
        $err = substr($err . $e, -65536);
    };
    while (true) {
        $st = proc_get_status($p);
        $read();
        if (!$st['running']) { $rc = (int)$st['exitcode']; break; }
        if ($tick && microtime(true) >= $due) { $due = microtime(true) + 1.0; if (($why = (string)$tick()) !== '') break; }
        if (microtime(true) > $end) break;
        usleep(50000);
    }
    // die ganze Gruppe beenden (auch übrig gebliebene Kinder)
    if ($pid > 1 && function_exists('posix_kill')) @posix_kill(-$pid, 9);
    if (proc_get_status($p)['running']) proc_terminate($p, 9);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    return ['rc' => $rc, 'out' => $out, 'err' => $err, 'abbruch' => $why];
}

/** nur die Fehlerzeilen von yt-dlp (Warnungen davor sagen nichts über das Ergebnis); ohne solche Zeile die ganze Ausgabe */
function vd_error_lines(string $err): string { return implode("\n", preg_grep('/ERROR:/', explode("\n", $err)) ?: []); }
/** Bremst die Quelle oder hält sie uns für einen Bot? */
function vd_busy(string $err): bool { return preg_match('/HTTP Error 429|too many requests|rate.?limit|confirm you.{1,4}re not a bot/i', vd_error_lines($err)) === 1; }
/** Fehlerausgabe von yt-dlp → fester deutscher Text (die Ausgabe selbst wird nie weitergereicht) */
function vd_error(string $err, int $rc): string {
    $err = vd_error_lines($err) ?: $err;
    $map = [
        '/fragment/i' => 'Das Video ist unvollständig geladen (ein Stück fehlt) – bitte später noch einmal versuchen.',
        '/subscriber|vod_manifest_restricted|unauthorized_entitlements/i' => 'Nur für Abonnenten – das lässt sich nicht laden.',
        '/members[- ]only|channel\'s members|join this channel/i' => 'Nur für Kanalmitglieder – das lässt sich nicht laden.',
        '/confirm your age|age[- ]restricted|inappropriate for some users/i' => 'Altersbeschränkt – das lässt sich nicht laden.',
        '/private video|video is private/i' => 'Dieses Video ist privat.',
        '/DRM/' => 'Dieses Video ist geschützt (DRM) – das lässt sich nicht laden.',
        '/sign in|log ?in|cookies/i' => 'Die Quelle verlangt eine Anmeldung – ohne Konto lässt sich das nicht laden.',
        '/not available in your country|geo[- ]?restrict|blocked it in your country/i' => 'In dem Land des Servers gesperrt.',
        '/video unavailable|does not exist|no longer available|has been removed|HTTP Error 404|clip is no longer|Unable to download.*404/i' => 'Video nicht gefunden oder nicht mehr verfügbar.',
        '/No space left/i' => 'Auf dem Server ist zu wenig Platz.',
        '/Unable to download|timed out|Connection|resolve|network/i' => 'Die Quelle war nicht erreichbar – später noch einmal versuchen.',
        '/ffmpeg|ffprobe|Postprocessing|merge/i' => 'Umwandeln fehlgeschlagen (ffmpeg).',
    ];
    foreach ($map as $re => $msg) if (preg_match($re, $err)) return $msg;
    return $rc === 124 ? 'Zeitgrenze überschritten.' : 'Laden fehlgeschlagen.';
}

// ---------------------------------------------------------------- Fortschritt (wie ma_progress, eigene Datei: beide Läufe arbeiten nebeneinander)

function vd_progress(int $id, string $phase = '', int $bytes = 0, int $total = 0, bool $force = false): void {
    static $last = 0.0;
    $f = vd_workdir() . '/fortschritt.json';
    if ($id <= 0) { @unlink($f); $last = 0.0; return; }
    if (!$force && microtime(true) - $last < 0.5) return;
    $last = microtime(true);
    if (@file_put_contents($f . '.neu', (string)json_encode(['id' => $id, 'phase' => $phase, 'bytes' => $bytes, 'gesamt' => $total, 'zeit' => round($last, 2)])) !== false) @rename($f . '.neu', $f);
}
/** dieselbe Form wie ma_progress_read */
function vd_progress_read(int $id): ?array {
    $j = json_decode((string)@file_get_contents(vd_workdir() . '/fortschritt.json'), true);
    if (!is_array($j) || (int)($j['id'] ?? 0) !== $id || time() - (int)($j['zeit'] ?? 0) > 90) return null;
    $total = max(0, (int)($j['gesamt'] ?? 0));
    $bytes = max(0, (int)($j['bytes'] ?? 0));
    return ['phase' => ($j['phase'] ?? '') === 'ablegen' ? 'ablegen' : 'holen', 'bytes' => $total ? min($bytes, $total) : $bytes, 'gesamt' => $total, 'zeit' => (float)$j['zeit']];
}

// ---------------------------------------------------------------- Hintergrundlauf

/** Darf dieser Auftrag JETZT (weiter)laufen? Alles frisch gelesen. → '' | 'weg' (abgebrochen) | 'recht' | 'zugang' (Speicher geändert) */
function vd_still(array $row, ?array $c): string {
    ma_refresh();
    $q = site_db()->prepare('SELECT status FROM video_dl WHERE id = ?');
    $q->execute([(int)$row['id']]);
    $st = $q->fetchColumn(); $q->closeCursor();
    if ($st !== 'laedt') return 'weg';
    $u = user_load((int)$row['user_id']);
    if (!in_array($row['quelle'], vd_sources($u), true)) return 'recht';
    if ($row['ziel'] === 'speicher') {
        if (!vd_is_owner($u)) return 'recht';
        if ($c === null || ma_open((int)$row['user_id'], 'sfw', $c) !== '') return 'zugang';
    }
    if (($row['art'] === 'liste' || $row['qual'] === 'uhd') && !vd_is_owner($u)) return 'recht';
    return '';
}

/** yt-dlp ist gescheitert → passende Ausnahme */
function vd_throw(array $r): void {
    if (vd_busy($r['err'])) throw new VdBusy('Die Quelle bremst gerade.');
    throw new VdFail(vd_error($r['err'], $r['rc']));
}

/** Gehört die Antwort zum angefragten Video? (Twitch: VODs heißen „v123“, Clips tragen den Namen als display_id) */
function vd_same_id(array $row, array $j): bool {
    $id = (string)($j['id'] ?? '');
    if ($row['quelle'] === 'youtube') return $id === $row['vid'];
    if ($row['art'] === 'clip') return $id === $row['vid'] || (string)($j['display_id'] ?? '') === $row['vid'];
    return $id === 'v' . $row['vid'] || $id === $row['vid'];
}

/** Angaben zum Video (ohne Laden) und Regeln prüfen → ['size' => erwartete Bytes oder 0, 'title' => roher Titel, 'filter' => Bedingung fürs Laden] · wirft VdFail */
function vd_info(array $row, bool $owner, string $dir): array {
    $r = vd_proc(array_merge(vd_args(), ['--no-warnings', '-J'], vd_format($row['qual']), ['--', vd_url($row['quelle'], $row['art'], $row['vid'])]), $dir, 120);
    if ($r['rc'] !== 0) vd_throw($r);
    $j = json_decode($r['out'], true);
    if (!is_array($j) || ($j['_type'] ?? 'video') !== 'video') throw new VdFail('Das ist kein einzelnes Video.');
    if (!vd_same_id($row, $j)) throw new VdFail('Die Quelle hat ein anderes Video geliefert – abgebrochen.');
    if (!empty($j['is_live']) || in_array($j['live_status'] ?? '', ['is_live', 'is_upcoming', 'post_live'], true)) throw new VdFail('Laufende oder geplante Live-Streams lassen sich nicht laden.');
    if ((int)($j['age_limit'] ?? 0) >= 16) throw new VdFail('Altersbeschränkt – das lässt sich nicht laden.');
    if (!in_array($j['availability'] ?? null, [null, 'public', 'unlisted'], true)) throw new VdFail('Dieses Video ist nicht öffentlich.');
    if (!empty($j['_has_drm']) && empty($j['url']) && empty($j['requested_formats'])) throw new VdFail('Dieses Video ist geschützt (DRM) – das lässt sich nicht laden.');
    // YouTube: für alle außer der Besitzerin nur Creative Commons oder ein Kanal mit Erlaubnis – und yt-dlp prüft dieselbe Bedingung beim Laden noch einmal
    $filter = '!is_live';
    if ($row['quelle'] === 'youtube' && !$owner) {
        $channel = (string)($j['channel_id'] ?? '');
        if (is_string($j['license'] ?? null) && stripos($j['license'], 'creative commons') !== false) $filter .= " & license *= 'Creative Commons'";
        elseif (preg_match(VD_CHANNEL_RE, $channel) && in_array($channel, array_column(vd_channels(), 'id'), true)) $filter .= " & channel_id = '" . $channel . "'";
        else throw new VdFail(VD_NOT_FREE);
    }
    $size = 0;
    foreach ((array)($j['requested_formats'] ?? [$j]) as $f) if (is_array($f)) $size += (int)($f['filesize'] ?? $f['filesize_approx'] ?? 0);
    return ['size' => max(0, $size), 'title' => is_string($j['title'] ?? null) ? mb_substr($j['title'], 0, 500) : '', 'filter' => $filter];
}

/** Laden in den Wegwerf-Ordner → [Pfad, Endung nach echtem Inhalt] · wirft VdFail; null = abgebrochen (Grund in $why) */
function vd_fetch(array $row, int $max, array $info, string $dir, int $timeout, ?array $c, string &$why): ?array {
    $id = (int)$row['id']; $expect = $info['size'];
    $base = 0; $prev = 0; $prevTotal = 0; $ticks = 0;
    $line = function (string $l) use ($id, $expect, &$base, &$prev, &$prevTotal) {
        if (!preg_match('/^GNVD (\S+) (\S+) (\S+)/', $l, $m)) return;
        $n = (int)$m[1]; $t = (int)$m[2] ?: (int)$m[3];
        if ($n < $prev) $base += max($prev, $prevTotal);   // nächste Datei (Ton nach Bild)
        $prev = $n; $prevTotal = $t;
        vd_progress($id, 'holen', $base + $n, $t > 0 ? max($expect, $base + $t) : $expect);
    };
    $tick = function () use ($row, $c, $dir, $max, &$ticks) {
        if (vd_dirsize($dir) > 2 * $max + 52428800) return 'gross';
        if (vd_free() < MA_LOCAL_RESERVE) return 'platz';
        return ++$ticks % 5 === 0 ? vd_still($row, $c) : '';
    };
    $args = array_merge(vd_args(), ['--newline', '--progress', '--progress-template', 'download:GNVD %(progress.downloaded_bytes)s %(progress.total_bytes)s %(progress.total_bytes_estimate)s',
        '--max-filesize', (string)$max, '--abort-on-unavailable-fragments', '--no-mtime', '--match-filters', $info['filter'], '-P', 'home:' . $dir, '-P', 'temp:' . $dir, '-o', 'v.%(ext)s'],
        vd_format($row['qual']), ['--', vd_url($row['quelle'], $row['art'], $row['vid'])]);
    vd_progress($id, 'holen', 0, $expect, true);
    $r = vd_proc($args, $dir, $timeout, $line, $tick);
    $big = 'Die Datei ist größer als ' . vd_size($max) . '.';
    if ($r['abbruch'] === 'gross') throw new VdFail($big);
    if ($r['abbruch'] === 'platz') throw new VdFail('Auf dem Server ist zu wenig Platz.');
    if (($why = $r['abbruch']) !== '') return null;
    if (str_contains($r['out'], 'larger than max-filesize')) throw new VdFail($big);
    if ($r['rc'] !== 0) vd_throw($r);
    if (str_contains($r['out'], 'does not pass filter')) throw new VdFail($info['filter'] === '!is_live' ? 'Laufende Live-Streams lassen sich nicht laden.' : VD_NOT_FREE);
    clearstatcache();
    $file = ''; $size = 0;
    foreach (glob($dir . '/v.*') ?: [] as $f) {
        if (preg_match('/\.(part|ytdl|json|temp)$|\.part-Frag\d+$/i', $f) || is_link($f) || !is_file($f)) continue;
        if ((int)filesize($f) > $size) { $file = $f; $size = (int)filesize($f); }
    }
    if ($file === '') throw new VdFail('Die Quelle hat keine Datei geliefert.');
    if ($size > $max) throw new VdFail($big);
    $mime = class_exists('finfo') ? (string)(new finfo(FILEINFO_MIME_TYPE))->buffer((string)file_get_contents($file, false, null, 0, 65536)) : '';
    if (!isset(VD_MIME[$mime])) throw new VdFail('Keine Video- oder Tondatei.');
    $ext = VD_MIME[$mime];
    if (in_array($row['qual'], VD_AUDIO, true) && $ext === 'mp4') $ext = 'm4a';
    if ($ext === 'ogg' && str_ends_with($file, '.opus')) $ext = 'opus';
    if ($row['qual'] === 'ton' && $ext !== 'mp3') throw new VdFail('Umwandeln fehlgeschlagen (ffmpeg).');
    return [$file, $ext];
}

/** Playlist (nur Besitzerin) in einzelne Aufträge auflösen → Anzahl · wirft VdFail */
function vd_expand(array $row, string $dir): int {
    $r = vd_proc(array_merge(vd_args(true), ['--no-warnings', '-J', '--flat-playlist', '--playlist-end', (string)VD_LIST_MAX, '--', vd_url('youtube', 'liste', $row['vid'])]), $dir, 300);
    if ($r['rc'] !== 0) vd_throw($r);
    $j = json_decode($r['out'], true);
    if (is_array($j) && (string)($j['id'] ?? '') !== $row['vid']) throw new VdFail('Die Quelle hat eine andere Playlist geliefert – abgebrochen.');
    $ids = [];
    foreach ((array)($j['entries'] ?? []) as $e) {
        $v = is_array($e) ? (string)($e['id'] ?? '') : '';
        if (preg_match('/^[A-Za-z0-9_-]{11}$/D', $v)) $ids[$v] = true;
    }
    if (!$ids) throw new VdFail('Die Playlist ist leer oder nicht öffentlich.');
    $db = site_db();
    $dup = $db->prepare("SELECT ordner FROM video_dl WHERE user_id = ? AND quelle = 'youtube' AND vid = ? AND qual = ? AND ziel = ? AND status IN ('neu', 'laedt')");
    $ins = $db->prepare("INSERT INTO video_dl (user_id, quelle, art, vid, qual, ziel, ordner, status, created) VALUES (?, 'youtube', 'video', ?, ?, ?, ?, 'neu', ?)");
    $n = 0;
    foreach (array_slice(array_keys($ids), 0, VD_LIST_MAX) as $v) {
        $dup->execute([$row['user_id'], (string)$v, $row['qual'], $row['ziel']]);
        if (!in_array(ma_folder_key((string)$row['ordner']), array_map('ma_folder_key', $dup->fetchAll(PDO::FETCH_COLUMN)), true)) { $ins->execute([$row['user_id'], (string)$v, $row['qual'], $row['ziel'], $row['ordner'], time()]); $n++; }
    }
    return $n;
}

// ---------------------------------------------------------------- Reihenfolge und Bremse

function vd_json_setting(string $key): array { $j = json_decode(setting($key, '{}'), true); return is_array($j) ? $j : []; }

/** Quelle ruht → Zeitpunkt, sonst 0 */
function vd_paused(string $src): int {
    $bis = (int)(vd_json_setting(VD_SETTING_PAUSE)[$src]['bis'] ?? 0);
    return $bis > time() ? $bis : 0;
}
function vd_pause_text(string $src, int $bis): string { return VD_NAMES[$src] . ' bremst gerade – neuer Versuch ab ' . date('H:i', $bis) . ' Uhr.'; }
/** Quelle bremst: Wartezeit wächst (5, 15, 45 min … höchstens 6 h); wartende Aufträge sagen es */
function vd_pause(string $src): string {
    $all = vd_json_setting(VD_SETTING_PAUSE);
    $step = (int)($all[$src]['stufe'] ?? 0) + 1;
    $bis = time() + (int)min(VD_PAUSE_MAX, VD_PAUSE_FIRST * 3 ** min(10, $step - 1));
    $all[$src] = ['bis' => $bis, 'stufe' => $step];
    set_setting(VD_SETTING_PAUSE, (string)json_encode($all));
    $text = vd_pause_text($src, $bis);
    site_db()->prepare("UPDATE video_dl SET fehler = ? WHERE status = 'neu' AND quelle = ?")->execute([$text, $src]);
    return $text;
}
function vd_pause_clear(string $src): void {
    $all = vd_json_setting(VD_SETTING_PAUSE);
    if (!isset($all[$src])) return;
    unset($all[$src]);
    set_setting(VD_SETTING_PAUSE, (string)json_encode((object)$all));
}
/** Zu wenig Platz für das nächste Video → bis wann gewartet wird, sonst 0 */
function vd_space_until(): int {
    $bis = (int)(vd_json_setting(VD_SETTING_SPACE)['bis'] ?? 0);
    return $bis > time() ? $bis : 0;
}
function vd_space_text(int $bis): string { return 'Auf dem Server ist gerade zu wenig Platz – neuer Versuch ab ' . date('H:i', $bis) . ' Uhr.'; }
/** Platz reicht nicht: wachsende Wartezeit (5, 10, 20, 40 min, höchstens 1 h), keine weiteren Abfragen bei den Quellen */
function vd_space_wait(): void {
    $step = (int)(vd_json_setting(VD_SETTING_SPACE)['stufe'] ?? 0) + 1;
    $bis = time() + (int)min(VD_SPACE_MAX, VD_PAUSE_FIRST * 2 ** min(10, $step - 1));
    set_setting(VD_SETTING_SPACE, (string)json_encode(['bis' => $bis, 'stufe' => $step]));
    site_db()->prepare("UPDATE video_dl SET fehler = ? WHERE status = 'neu'")->execute([vd_space_text($bis)]);
}
/** Nächster Auftrag reihum je Konto: wer am längsten nicht dran war; je Konto die zurückgestellten (gebremst, zu groß) hinten, sonst der älteste
 * – $skip(Zeile) lässt Zeilen für diesen Lauf aus */
function vd_next(callable $skip): ?array {
    $turn = vd_json_setting(VD_SETTING_TURN);
    $best = null;
    foreach (site_db()->query("SELECT * FROM video_dl WHERE status = 'neu' ORDER BY hinten, id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($skip($r)) continue;
        if ($best === null || (int)($turn[$r['user_id']] ?? 0) < (int)($turn[$best['user_id']] ?? 0)) $best = $r;
    }
    if ($best !== null) {
        $turn[$best['user_id']] = max([0, ...array_map('intval', array_values($turn))]) + 1;
        set_setting(VD_SETTING_TURN, (string)json_encode((object)$turn));
    }
    return $best;
}

/** Ein Lauf (Minuten-Timer). $budget: so lange werden neue Aufträge angefangen. → Textzeile fürs Protokoll (ohne Adressen und Geheimnisse) */
function vd_run(int $budget = 540): string {
    $lock = fopen(vd_workdir() . '/lauf.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'läuft schon';
    $db = site_db();
    vd_cleanup();
    foreach (glob(vd_workdir('tmp') . '/*') ?: [] as $d) vd_rmtree($d);   // Reste eines abgebrochenen Laufs (die Sperre ist unsere)
    vd_progress(0);
    $db->exec("UPDATE video_dl SET status = CASE WHEN versuche + 1 >= " . VD_TRIES . " THEN 'fehler' ELSE 'neu' END, fehler = 'Der Lauf wurde unterbrochen.', versuche = versuche + 1 WHERE status = 'laedt'");
    if (!(int)$db->query("SELECT COUNT(*) FROM video_dl WHERE status = 'neu'")->fetchColumn()) return '';
    if (!vd_ready()) {
        $db->prepare("UPDATE video_dl SET fehler = ? WHERE status = 'neu'")->execute([VD_NOT_READY]);
        return 'yt-dlp oder ffmpeg fehlt – die Aufträge warten';
    }
    $sleep = $GLOBALS['__vd_sleep'] ?? 'sleep';
    $end = time() + $budget; $done = 0; $fail = 0; $seen = []; $asked = [];
    $box = '';   // nach dem ersten Fehler der Storage Box: kein weiterer Speicher-Auftrag in diesem Lauf
    $boxWait = function (string $text) use ($db, &$box) {
        $box = $text;
        $db->prepare("UPDATE video_dl SET fehler = ? WHERE status = 'neu' AND ziel = 'speicher'")->execute([$text]);
    };
    $boxBroken = function (string $kind, array $c) use ($boxWait) {
        $text = MA_SFTP_MSG[$kind] ?? MA_SFTP_MSG['fehler'];
        if (in_array($kind, ['auth', 'hostkey'], true)) ma_wait($c, $text, true);   // wie ma_run: Zugang gilt als getrennt, bis er neu getestet ist
        $boxWait($text);
    };
    $skip = function (array $r) use (&$seen, &$box) { return isset($seen[(int)$r['id']]) || ($box !== '' && $r['ziel'] === 'speicher') || vd_paused((string)$r['quelle']) > 0; };
    while (time() < $end) {
        vd_cleanup();   // abgelaufene Dateien auch während eines langen Laufs löschen
        if (vd_space_until()) break;
        $row = vd_next($skip);
        if (!$row) break;
        $seen[$id = (int)$row['id']] = true;
        if (vd_free() < MA_LOCAL_RESERVE) {   // Grundreserve: gar nicht erst bei der Quelle fragen
            $db->prepare("UPDATE video_dl SET fehler = 'Auf dem Server ist gerade zu wenig Platz – der Auftrag wartet.' WHERE status = 'neu'")->execute();
            break;
        }
        $c = $row['ziel'] === 'speicher' ? ma_cfg() : null;
        if ($c !== null && vd_is_owner(user_load((int)$row['user_id'])) && !ma_connected($c)) { $boxWait('Der Speicher ist nicht verbunden – der Auftrag wartet (Einstellungen prüfen).'); continue; }
        $set = function (string $status, string $msg = '', string $file = '', int $bytes = 0, string $label = '') use ($db, $id) {
            // nur solange der Eintrag nicht inzwischen gelöscht wurde
            $db->prepare("UPDATE video_dl SET status = ?, fehler = ?, datei = ?, bytes = ?, name = ?, done = ? WHERE id = ? AND status <> 'weg'")
                ->execute([$status, mb_substr($msg, 0, 200), $file, $bytes, $label, in_array($status, ['fertig', 'da', 'fehler'], true) ? time() : 0, $id]);
        };
        $again = function (string $msg) use ($db, $id, $row, $set) {
            $db->prepare('UPDATE video_dl SET versuche = versuche + 1 WHERE id = ?')->execute([$id]);
            $set((int)$row['versuche'] + 1 >= VD_TRIES ? 'fehler' : 'neu', $msg);
        };
        $db->prepare("UPDATE video_dl SET status = 'laedt', fehler = '' WHERE id = ? AND status = 'neu'")->execute([$id]);
        $no = vd_still($row, $c);
        if ($no === 'weg') continue;
        if ($no === 'recht') { $set('fehler', VD_DENIED); $fail++; continue; }
        if ($no === 'zugang') { $set('fehler', 'Der Speicher ist nicht verbunden.'); $fail++; continue; }
        $owner = vd_is_owner(user_load((int)$row['user_id']));
        $src = (string)$row['quelle'];
        $dir = vd_workdir('tmp') . '/j' . $id . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $login = null; $teil = '.gnvd-' . $id . '.teil'; $queried = false;
        $ask = function () use (&$asked, $src, $sleep, &$queried) {   // Pause zwischen zwei Videos derselben Quelle
            if (isset($asked[$src]) && ($gap = VD_GAP - (time() - $asked[$src])) > 0) $sleep($gap);
            $queried = true;
        };
        try {
            if ($row['art'] === 'liste') {
                $ask();
                vd_expand($row, $dir);
                vd_pause_clear($src);
                $db->prepare('DELETE FROM video_dl WHERE id = ?')->execute([$id]);
                continue;
            }
            $max = vd_max($owner);
            if (!$owner) {
                $left = VD_MAX_LYING - vd_lying((int)$row['user_id']);
                if ($left < 1048576) throw new VdFail('Es liegt schon zu viel bereit – bitte erst speichern und löschen.');
                $max = min($max, $left);
            }
            $target = ''; $have = []; $free = null;
            if ($c !== null) {   // erst den Speicher ansehen: nicht laden, was schon da ist oder nicht passt
                if (($login = ma_login($c)) === null) throw new VdFail('Der Speicher ist nicht verbunden.');
                $login['mux'] = 'video';   // eine Anmeldung für mehrere Befehle, eigene Verbindung (nie die von ma_run)
                $why = null;
                $names = ma_box_list($login, $why);
                if ($names === null) { $set('neu'); $boxBroken($why ?: 'fehler', $c); continue; }
                foreach ($names as $n) if (preg_match('/^\.gnvd-\d+\.teil$/D', $n)) ma_sftp(['-rm ' . ma_q($n)], $login, 30);
                $have = array_fill_keys(array_map('mb_strtolower', $names), true);
                if ($row['ordner'] !== '') {
                    $dirs = null;
                    $o = ma_box_folder($login, ma_folder((string)$row['ordner']), $dirs);
                    if (isset($o['warten'])) {
                        if (empty($o['zaehlt'])) $set('neu', $o['warten']); else $again($o['warten']);
                        $kind = (string)array_search($o['warten'], MA_SFTP_MSG, true);
                        $boxBroken($kind !== '' ? $kind : 'fehler', $c);
                        continue;
                    }
                    if (isset($o['fehler'])) throw new VdFail($o['fehler']);
                    $target = $o['name'] . '/'; $have = $o['have'];
                }
                $old = '';
                foreach (['ton' => ['mp3'], 'tonorig' => ['m4a', 'opus', 'ogg']][$row['qual']] ?? ['mp4', 'webm', 'mkv'] as $e) {
                    $plain = mb_strtolower(vd_name($row['quelle'], $row['vid'], $e));
                    $tail = in_array($row['qual'], VD_AUDIO, true) ? mb_strtolower(' [' . $row['vid'] . '].' . $e) : null;   // Ton: „Titel [ID].endung“
                    foreach (array_keys($have) as $h) if ((string)$h === $plain || ($tail !== null && str_ends_with((string)$h, $tail))) $old = $plain;
                }
                if ($old !== '') { $set('da'); $done++; continue; }
                $free = ma_box_free($login);
                if ($free !== null && $free < MA_MARGIN) { $set('neu'); $boxWait('Der Speicher ist voll – der Auftrag wartet.'); continue; }
            }
            $ask();
            $info = vd_info($row, $owner, $dir);
            if ($info['size'] > $max) throw new VdFail('Die Datei ist größer als ' . vd_size($max) . '.');
            if (vd_free() < MA_LOCAL_RESERVE + 2 * ($info['size'] ?: 1073741824)) {   // keine weiteren Abfragen; dieser Auftrag danach hinter die anderen
                $set('neu'); $db->prepare('UPDATE video_dl SET hinten = hinten + 1 WHERE id = ?')->execute([$id]);
                vd_space_wait();
                break;
            }
            if (vd_json_setting(VD_SETTING_SPACE)) set_setting(VD_SETTING_SPACE, '{}');
            if ($free !== null && $free < $info['size'] + MA_MARGIN) throw new VdFail('Im Speicher ist zu wenig Platz.');
            if (($no = vd_still($row, $c)) !== '') { if ($no !== 'weg') $set('fehler', VD_DENIED); continue; }
            $why = '';
            $got = vd_fetch($row, $max, $info, $dir, $owner ? 14400 : 3600, $c, $why);
            if ($got !== null) $why = vd_still($row, $c);   // vor dem Ablegen noch einmal prüfen
            if ($why !== '') { if ($why !== 'weg') $set('fehler', VD_DENIED); continue; }
            vd_pause_clear($src);
            [$file, $ext] = $got;
            $label = in_array($row['qual'], VD_AUDIO, true) ? vd_title_name($info['title'], $row['quelle'], $row['vid'], $ext) : vd_name($row['quelle'], $row['vid'], $ext);
            clearstatcache();
            $size = (int)filesize($file);
            if ($c === null) {
                $name = $id . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
                if (!rename($file, vd_workdir('dateien') . '/' . $name)) throw new VdFail('Die Datei ließ sich nicht ablegen.');
                @chmod(vd_workdir('dateien') . '/' . $name, 0600);
                $set('fertig', '', $name, $size, $label); $done++;   // inzwischen gelöschter Eintrag: die Datei räumt vd_cleanup als herrenlos weg
                continue;
            }
            $free = ma_box_free($login);
            if ($free !== null && $free < $size + MA_MARGIN) throw new VdFail('Im Speicher ist zu wenig Platz.');
            vd_progress($id, 'ablegen', 0, $size, true);
            $put = ma_box_put($login, $file, $size, $teil, $target . $label,
                function (int $pid) use ($id, $file, $size) { if (($pos = ma_read_pos($pid, $file)) !== null) vd_progress($id, 'ablegen', $pos, $size); },
                fn() => vd_still($row, $c), min(14400, max(900, intdiv($size, 1048576))));
            if ($put !== 'fertig' && $put !== 'da') { if ($put !== 'weg') $set('fehler', VD_DENIED); continue; }
            $set($put, '', '', $put === 'fertig' ? $size : 0, $label); $done++;
        } catch (VdBusy $e) {   // meist nicht der Auftrag: hinter die anderen, nach VD_BRAKE_MAX Bremsungen gescheitert; die Quelle ruht
            $db->prepare('UPDATE video_dl SET gebremst = gebremst + 1, hinten = hinten + 1 WHERE id = ?')->execute([$id]);
            if ((int)$row['gebremst'] + 1 >= VD_BRAKE_MAX) { $set('fehler', 'Die Quelle hat diesen Auftrag ' . VD_BRAKE_MAX . '-mal gebremst – bitte später neu einreihen.'); $fail++; }
            else $set('neu');
            vd_pause($src);
        } catch (VdFail $e) {
            $set('fehler', $e->getMessage()); $fail++;
        } catch (MaBoxError $e) {
            if ($login !== null) ma_sftp(['-rm ' . ma_q($teil)], $login, 20);
            $again(MA_SFTP_MSG[$e->getMessage()] ?? MA_SFTP_MSG['fehler']); $fail++;
            $boxBroken($e->getMessage(), $c);
        } catch (RuntimeException $e) {   // Ablegen (ma_box_put, feste Texte): zählt als Versuch
            if ($login !== null) ma_sftp(['-rm ' . ma_q($teil)], $login, 20);
            $again($e->getMessage()); $fail++;
            if ($c !== null) $boxWait(MA_SFTP_MSG['fehler']);
        } catch (Throwable $e) {
            if ($login !== null) ma_sftp(['-rm ' . ma_q($teil)], $login, 20);
            error_log('video-dl: ' . get_class($e) . ' ' . $e->getFile() . ':' . $e->getLine());
            $set('fehler', 'Laden fehlgeschlagen.'); $fail++;
        } finally {
            if ($queried) $asked[$src] = time();
            vd_rmtree($dir);
            vd_progress(0);
        }
    }
    vd_cleanup();
    return $done + $fail > 0 ? 'geladen ' . $done . ', Fehler ' . $fail : '';
}

// ---------------------------------------------------------------- Export und Konto-Löschung

/** Datenexport (Mein Bereich): eigene Aufträge ohne interne Dateinamen */
function vd_export(int $uid): array {
    $q = site_db()->prepare('SELECT quelle, art, vid, qual, ziel, ordner, name, status, fehler, bytes, created, done FROM video_dl WHERE user_id = ? ORDER BY id');
    $q->execute([$uid]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
/** Konto wird gelöscht: Dateien und Einträge weg */
function vd_purge_user(int $uid): void {
    $q = site_db()->prepare('SELECT datei FROM video_dl WHERE user_id = ?');
    $q->execute([$uid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) vd_unlink($r);
    site_db()->prepare('DELETE FROM video_dl WHERE user_id = ?')->execute([$uid]);
}

// ---------------------------------------------------------------- Oberfläche (nur ausgeben, wenn vd_sources() != [])

/** Kasten in der rechten Leiste */
function vd_side_html(array $u): string {
    $sources = vd_sources($u);
    if (!$sources) return '';
    $owner = vd_is_owner($u);
    $names = implode(' und ', array_map(fn($s) => VD_NAMES[$s], array_reverse($sources)));
    $who = count($sources) > 1 ? 'US-Anbieter (Google, Amazon)' : 'US-Anbieter (' . ($sources[0] === 'youtube' ? 'Google' : 'Amazon') . ')';
    $opts = '';
    foreach (vd_quals($owner) as $k => $label) $opts .= '<option value="' . $k . '"' . ($k === 'best' ? ' selected' : '') . '>' . e($label) . '</option>';
    $place = $sources === ['twitch'] ? 'Twitch-VOD oder -Clip' : ($sources === ['youtube'] ? 'YouTube-Video' : 'YouTube- oder Twitch-Adresse');
    return '<section class="mdl-box mda-recent vdl-box" id="vdlBox" aria-labelledby="vdlT"><h2 id="vdlT">Video-Downloader</h2>'
        . '<p class="vdl-note">' . e($names . ' – ' . $who . ', CLOUD Act.') . '</p>'
        . ($owner ? '<p class="vdl-note vdl-priv">Nur für dich privat – nicht weitergeben.</p>' : '')
        . (vd_ready() ? '' : '<p class="vdl-note">Der Downloader ist auf dem Server noch nicht eingerichtet.</p>')
        . '<form id="vdlForm" class="vdl-form" autocomplete="off">'
        . '<label>Adresse<input type="url" name="url" id="vdlUrl" maxlength="300" placeholder="' . e($place) . '" spellcheck="false" required></label>'
        . '<label>Qualität<select name="qual" id="vdlQual">' . $opts . '</select></label>'
        . ($owner ? '<label>Ziel<select name="ziel" id="vdlZiel"><option value="geraet">Auf mein Gerät</option><option value="speicher">In meinen Speicher</option></select></label>'
            . '<p class="vdl-note" id="vdlOrdnerHint" hidden>Ordner: wie oben unter „Speichern“ gewählt.</p>' : '')
        . '<button type="submit" class="btn btn-sm btn-gold">Herunterladen</button></form>'
        . '<p class="vdl-msg" id="vdlMsg" role="status" aria-live="polite"></p><ul id="vdlList"></ul></section>';
}

/** Reiter „Einstellungen“ der Besitzerin: Kanäle mit Erlaubnis */
function vd_channels_card_html(string $class): string {
    return '<section class="' . e($class) . ' mda-card vdl-card" id="vdlChannels" aria-labelledby="vdlChT"><h2 id="vdlChT">Kanäle mit Erlaubnis</h2>'
        . '<p class="vdl-note">Für andere mit YouTube-Recht lädt der Server nur Videos mit Creative-Commons-Lizenz oder von Kanälen auf dieser Liste – trage nur eigene Kanäle und Kanäle ein, deren Inhaber zugestimmt haben.</p>'
        . '<form id="vdlChForm" autocomplete="off"><label>Kanal-ID (UC…)<input type="text" name="kanal" maxlength="120" spellcheck="false" autocapitalize="none" required></label>'
        . '<label>Notiz (wer, wie zugestimmt)<input type="text" name="notiz" maxlength="120" required></label>'
        . '<div class="mda-row"><button type="submit" class="btn btn-sm">Eintragen</button></div></form>'
        . '<p class="vdl-msg" id="vdlChMsg" role="status"></p><ul class="mda-loglist" id="vdlChList"></ul>'
        . '<details><summary>Änderungen an der Liste</summary><ul class="mda-loglist" id="vdlChLog"></ul></details>'
        . '<details><summary>So findest du die Kanal-ID</summary><p>Auf YouTube den Kanal öffnen, „Mehr“ unter der Beschreibung, dann „Kanal teilen“ und „Kanal-ID kopieren“.</p></details></section>';
}

/** Übersetzungen für die Seite (inc/data/video_dl.tsv) – nur im Datenblock freigeschalteter Konten */
function vd_i18n(): array {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    foreach (@file(APP_ROOT . '/inc/data/video_dl.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || str_starts_with($line, '//')) continue;
        $c = array_map('trim', explode("\t", $line));
        if (count($c) === 4) { $out['en'][$c[0]] = $c[1]; $out['fr'][$c[0]] = $c[2]; $out['ja'][$c[0]] = $c[3]; }
    }
    return $out;
}

/** Datenblock, Stylesheets und Skript */
function vd_assets_html(array $u): string {
    $sources = vd_sources($u);
    if (!$sources) return '';
    $owner = vd_is_owner($u);
    $data = ['youtube' => in_array('youtube', $sources, true), 'owner' => $owner, 'stand' => vd_live($u), 'i18n' => vd_i18n()] + ($owner ? ['kanaele' => vd_channels_view(vd_channels()), 'verlauf' => vd_channels_view(vd_channel_log())] : []);
    return '<link rel="stylesheet" href="assets/css/medien-ablage.css"><link rel="stylesheet" href="assets/css/video-dl.css"><script type="application/json" id="vdlData">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script><script src="assets/js/video-dl.js"></script>';
}
