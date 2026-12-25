<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Storagebox-Galerie: Dateien holen, Vorschauen erzeugen (GD), privater Zwischenspeicher in data/medien-box/cache (Obergrenze, älteste zuerst)
 * und Auslieferung mit Tor bei JEDEM Abruf und während langer Übertragungen. Fotos werden immer neu kodiert (keine EXIF-/GPS-Daten), GIF und
 * Video bleiben in Originalqualität, ihre Metadaten (Ort, Gerät, Kommentare) werden entfernt bzw. mit Nullen überschrieben.
 * Höchstens 3 SFTP-Verbindungen gleichzeitig, davon einer nur für die Großansicht (mbx_slot); wer keine bekommt, erhält 503 („gleich noch einmal“),
 * Vorschauen stehen dann auf der Wunschliste. 404 heißt: gibt es nicht. HEAD fragt nur nach dem Stand und holt nie etwas von der Box.
 */
require_once __DIR__ . '/medien_box.php';

const MBX_THUMB_PX = 480;
const MBX_VIEW_PX = 2560;
const MBX_RESERVE = 1073741824;             // so viel bleibt auf dem Server frei
const MBX_TRIES = 3;                          // so oft wird eine Vorschau versucht
const MBX_VIEW_WAIT = 8;                      // so lange wartet die Großansicht (Bild/GIF) höchstens auf einen Platz
const MBX_WAITERS = 3;                        // so viele Anfragen dürfen gleichzeitig warten (jede hält einen PHP-Prozess)
const MBX_GONE_SHORT = 60;                    // Merkzettel, wenn ein Ordner gerade nicht lesbar war
const MBX_RUNNING = 900;                      // so lange gilt ein Vorschau-Lauf höchstens als unterwegs
const MBX_CHUNK = 8388608;                   // höchstens so viel je Video-Anfrage: der Browser fragt weiter, jede Anfrage geht neu durchs Tor
const MBX_MAX_PIXELS = 50000000;               // Schutz vor Bild-Bomben
const MBX_MAX_SIDE = 20000;
const MBX_MAX_BYTES = ['bild' => 62914560, 'gif' => 104857600, 'video' => 1073741824];
const MBX_MIME = ['bild' => ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], 'gif' => ['image/gif'], 'video' => ['video/mp4', 'video/x-m4v', 'video/webm']];

/** Kennzeichen der Fassung (Größe + Zeit): geänderte Dateien bekommen neue Zwischenspeicher-Namen */
function mbx_ver(array $r): string { return substr(hash('sha256', $r['size'] . '|' . $r['mtime']), 0, 8); }
function mbx_cache_file(array $r, string $v): string { return mbx_dir('cache') . '/' . $r['id'] . '-' . mbx_ver($r) . '.' . $v; }

function mbx_cache_wipe(): void {
    foreach (['cache', 'want', 'tmp', 'gone'] as $s) foreach (glob(DATA_DIR . '/medien-box/' . $s . '/*') ?: [] as $f) @unlink($f);
    @unlink(DATA_DIR . '/medien-box/size');
}
function mbx_cache_drop(string $id): void {
    foreach (glob(DATA_DIR . '/medien-box/cache/' . preg_replace('/[^0-9a-f]/', '', $id) . '-*') ?: [] as $f) @unlink($f);
}

/** Merkzettel „gibt es nicht“ (MBX_GONE_WAIT gültig): ohne $v fehlt die Datei auf der Box, mit $v ließ sich diese Fassung nicht erzeugen */
function mbx_gone_file(array $r, string $v = ''): string { return mbx_dir('gone') . '/' . $r['id'] . '-' . mbx_ver($r) . ($v !== '' ? '.' . $v : ''); }
function mbx_mark(array $r, string $v, bool $short = false): void { @touch(mbx_gone_file($r, $v), time() - ($short ? MBX_GONE_WAIT - MBX_GONE_SHORT : 0)); }
function mbx_gone(array $r, string $v): bool {
    foreach ([mbx_gone_file($r), mbx_gone_file($r, $v)] as $f) { clearstatcache(true, $f); if (is_file($f) && filemtime($f) > time() - MBX_GONE_WAIT) return true; }
    return false;
}

/** Zwischenspeicher abgleichen: weg, was es auf der Box nicht mehr gibt, was geändert, ausgeblendet oder nach den heutigen Listen gesperrt ist */
function mbx_cache_sweep(): void {
    foreach (glob(DATA_DIR . '/medien-box/gone/*') ?: [] as $f) @unlink($f);   // nach dem Einlesen zählt der neue Stand
    $files = [];
    foreach (glob(DATA_DIR . '/medien-box/cache/*') ?: [] as $f) $files[explode('-', basename($f))[0]][] = $f;
    foreach (array_chunk(array_map('strval', array_keys($files)), 400) as $ids) {
        $st = site_db()->prepare('SELECT id, path, size, mtime FROM medien_box WHERE hidden = 0 AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $ok = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!mbx_blocked((string)$r['path'])) $ok[$r['id']] = $r['id'] . '-' . mbx_ver($r) . '.';
        foreach ($ids as $id) foreach ($files[$id] as $f) if (!isset($ok[$id]) || !str_starts_with(basename($f), $ok[$id])) @unlink($f);
    }
}

/** $added Byte dazugekommen; über der Obergrenze: älteste löschen, bis 90 % erreicht sind */
function mbx_cache_trim(int $added): void {
    $cap = mbx_cap_bytes();
    $f = mbx_dir() . '/size';
    $h = fopen($f, 'c+');
    if (!$h || !flock($h, LOCK_EX)) return;
    $total = (int)stream_get_contents($h) + $added;
    if ($total > $cap || !is_file($f) || $added === 0) {
        $files = [];
        $total = 0;
        clearstatcache();
        foreach (glob(mbx_dir('cache') . '/*') ?: [] as $p) { $s = (int)@filesize($p); $files[] = [(int)@filemtime($p), $p, $s]; $total += $s; }
        if ($total > $cap) {
            sort($files);
            foreach ($files as [, $p, $s]) { if ($total <= $cap * 0.9) break; if (@unlink($p)) $total -= $s; }
        }
    }
    ftruncate($h, 0); rewind($h); fwrite($h, (string)$total); fclose($h);
}

/** Inhalt wirklich prüfen → Mime oder '' */
function mbx_real_mime(string $file, string $kind): string {
    $m = class_exists('finfo') ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($file) : '';
    return in_array($m, MBX_MIME[$kind] ?? [], true) ? $m : '';
}

/** Maße prüfen, bevor irgendetwas dekodiert wird */
function mbx_dim_ok(string $file): bool {
    $i = @getimagesize($file);
    return $i !== false && $i[0] > 0 && $i[1] > 0 && $i[0] <= MBX_MAX_SIDE && $i[1] <= MBX_MAX_SIDE && $i[0] * $i[1] <= MBX_MAX_PIXELS;
}

/** Bild neu kodieren (WebP, ohne jede Metadaten), längste Seite höchstens $px. Schreibt $out; false = geht nicht. */
function mbx_render(string $file, string $mime, int $px, string $out, int $quality): bool {
    if (!function_exists('imagewebp') || !mbx_dim_ok($file)) return false;
    $old = (string)ini_get('memory_limit');
    @ini_set('memory_limit', '768M');
    $im = false;
    try {
        $fn = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng', 'image/webp' => 'imagecreatefromwebp',
            'image/gif' => 'imagecreatefromgif', 'image/avif' => 'imagecreatefromavif'][$mime] ?? '';
        if ($fn === '' || !function_exists($fn)) return false;
        $im = @$fn($file);
        if (!$im) return false;
        if (!imageistruecolor($im)) imagepalettetotruecolor($im);
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $o = (int)(@exif_read_data($file)['Orientation'] ?? 1);
            $rot = [3 => 180, 4 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90][$o] ?? 0;
            if ($rot !== 0 && ($t = imagerotate($im, $rot, 0))) { imagedestroy($im); $im = $t; }
            if (in_array($o, [2, 4, 5, 7], true)) imageflip($im, IMG_FLIP_HORIZONTAL);
        }
        $w = imagesx($im); $h = imagesy($im);
        if (max($w, $h) > $px) {
            $f = $px / max($w, $h);
            $n = imagecreatetruecolor(max(1, (int)round($w * $f)), max(1, (int)round($h * $f)));
            imagealphablending($n, false);
            imagesavealpha($n, true);
            imagecopyresampled($n, $im, 0, 0, 0, 0, imagesx($n), imagesy($n), $w, $h);
            imagedestroy($im);
            $im = $n;
        }
        imagesavealpha($im, true);
        $tmp = $out . '.' . bin2hex(random_bytes(4));
        if (!imagewebp($im, $tmp, $quality) || !filesize($tmp)) { @unlink($tmp); return false; }
        return rename($tmp, $out);
    } catch (Throwable $e) {
        error_log('storagebox: Bild – ' . get_class($e));
        return false;
    } finally {
        if ($im instanceof GdImage) imagedestroy($im);
        @ini_set('memory_limit', $old);
    }
}

/**
 * MP4: Kästen mit Metadaten (udta, meta, uuid – Aufnahmeort, Gerät, XMP) in der Datei zu leerem Platz („free“, Nullen) machen; Bild und Ton bleiben
 * unberührt. Aufbau: ISO/IEC 14496-12. Eigene Messwert-Spuren mancher Kameras bleiben. false = kein lesbarer Aufbau.
 */
function mbx_mp4_clean(string $file): bool {
    $h = @fopen($file, 'r+b');
    if (!$h) return false;
    $left = 200000;   // höchstens so viele Kästen
    $moov = false;
    $walk = function (int $at, int $end) use (&$walk, &$left, &$moov, $h): bool {
        while ($at + 8 <= $end) {
            if (--$left < 0) return false;
            fseek($h, $at);
            $b = (string)fread($h, 16);
            if (strlen($b) < 8) return false;
            $size = unpack('N', $b)[1]; $type = substr($b, 4, 4); $head = 8;
            if ($size === 1) { if (strlen($b) < 16) return false; $size = unpack('J', substr($b, 8))[1]; $head = 16; }
            elseif ($size === 0) $size = $end - $at;
            if ($size < $head || $size > $end - $at) return false;
            if (in_array($type, ['udta', 'meta', 'uuid'], true)) {
                fseek($h, $at + 4); fwrite($h, 'free');
                fseek($h, $at + $head);
                for ($n = $size - $head; $n > 0; $n -= 65536) fwrite($h, str_repeat("\0", (int)min(65536, $n)));
            } elseif ($type === 'moov') {
                if (!$walk($at + $head, $at + $size)) return false;
                $moov = true;
            } elseif (in_array($type, ['trak', 'trak', 'mdia', 'minf', 'moof', 'traf'], true) && !$walk($at + $head, $at + $size)) return false;
            $at += $size;
        }
        return true;
    };
    $ok = $walk(0, (int)filesize($file)) || ($moov && $left >= 0);   // abgeschnittenes Ende nach dem Inhaltsverzeichnis: abspielbar und bereinigt
    fclose($h);
    return $ok && $moov;
}

/** GIF ohne Kommentare und fremde Erweiterungen (XMP …) nach $out schreiben; Bilder und Wiederholung bleiben. Aufbau: GIF89a. false = kein lesbarer Aufbau. */
function mbx_gif_clean(string $in, string $out): bool {
    $h = @fopen($in, 'rb'); $o = @fopen($out, 'wb');
    if (!$h || !$o) return false;
    $table = fn(int $flags): int => $flags & 0x80 ? 3 << (($flags & 7) + 1) : 0;
    $blocks = function (bool $keep) use ($h, $o): bool {   // Unterblöcke bis zum leeren
        do {
            $l = fgetc($h);
            if ($l === false) return false;
            $d = ord($l) ? fread($h, ord($l)) : '';
            if ($keep) fwrite($o, $l . $d);
        } while (ord($l) !== 0);
        return true;
    };
    $head = (string)fread($h, 13);
    $ok = strlen($head) === 13 && preg_match('/^GIF8[79]a/', $head) === 1; $frames = 0;
    if ($ok) { fwrite($o, $head); if ($n = $table(ord($head[10]))) fwrite($o, (string)fread($h, $n)); }
    while ($ok && ($c = fgetc($h)) !== false && $c !== ';') {
        if ($c === ',') {
            $d = (string)fread($h, 9);
            if (strlen($d) < 9) break;
            fwrite($o, $c . $d);
            if ($n = $table(ord($d[8]))) fwrite($o, (string)fread($h, $n));
            fwrite($o, (string)fgetc($h));
            $frames++;
            if (!$blocks(true)) break;
        } elseif ($c === '!') {
            $t = (string)fgetc($h); $l = (string)fgetc($h);
            if ($t === '' || $l === '') break;
            $d = ord($l) ? (string)fread($h, ord($l)) : '';
            $keep = $t === "\xf9" || ($t === "\xff" && in_array($d, ['NETSCAPE2.0', 'ANIMEXTS1.0'], true));
            if ($keep) fwrite($o, $c . $t . $l . $d);
            if (ord($l) && !$blocks($keep)) break;
        } else break;   // Unbekanntes: hier ist Schluss
    }
    if ($ok) fwrite($o, ';');
    fclose($h); fclose($o);
    return $ok && $frames > 0;
}

/** Platz auf dem Server für so viele Byte (zusätzlich zur Reserve)? */
function mbx_room(int $bytes): bool { return (float)($GLOBALS['__mbx_free'] ?? (@disk_free_space(mbx_dir()) ?: 0)) >= $bytes + MBX_RESERVE; }

/**
 * Mehrere Dateien mit EINER Anmeldung holen. $rows = Index-Zeilen. → [id => lokaler Pfad] (nur normale Dateien mit passender Größe).
 * Der Aufrufer löscht die Dateien. null = gar nicht gegangen; $why sagt warum ('platz' oder ein Schlüssel von MA_SFTP_MSG).
 * $gone = [id => true]: Die Verbindung klappte, aber die Datei liegt nicht (mehr) so da wie eingelesen – dann wird neu eingelesen (mbx_stale).
 * Nur nach einem vollständigen Einlese-Lauf: war der letzte unvollständig (z. B. Ordner ohne Leserecht), brächte neu einlesen nichts –
 * dann zählt jeder Versuch ganz normal. $why = 'ordner': ein Ordner ließ sich gerade nicht lesen (Merkzettel gelten dann nur kurz).
 */
function mbx_fetch(array $rows, int $timeout = 600, bool $background = false, ?string &$why = null, ?array &$gone = null): ?array {
    $why = ''; $gone = [];
    $c = mbx_cfg();
    $login = mbx_login($c);
    if ($login === null) return null;
    if ($background) $login['mux'] = true;
    if (!mbx_room(array_sum(array_map(fn($r) => (int)$r['size'], $rows)) * 2)) { $why = 'platz'; return null; }
    $tmp = mbx_dir('tmp');
    foreach (glob($tmp . '/*') ?: [] as $f) if ((int)@filemtime($f) < time() - 3600) @unlink($f);
    $cmds = []; $want = []; $dirs = []; $get = [];
    foreach ($rows as $r) {
        $path = './' . $r['path'];
        $local = $tmp . '/' . $r['id'] . '-' . bin2hex(random_bytes(4));
        if ((int)$r['size'] > (int)(MBX_MAX_BYTES[$r['kind']] ?? 0)) continue;
        $want[$r['id']] = [$path, $local, (int)$r['size'], $r];
        $dirs[dirname($path)] = true;
        $get[] = '-get ' . mbx_q($path) . ' ' . mbx_q($local);
    }
    if (!$want) return [];
    // Ansehen und Holen in einem Stapel; verwendet wird nur, was laut Liste eine normale Datei (nie eine Verknüpfung) mit der erwarteten Größe ist
    foreach (array_keys($dirs) as $d) $cmds[] = '-ls -ln ' . mbx_q($d);
    $r = mbx_sftp(array_merge($cmds, $get), $login, $timeout);
    if ($r['rc'] !== 0) {
        $why = ma_sftp_error($r);
        if (in_array($why, ['auth', 'hostkey'], true)) mbx_cfg_patch($c, ['ok' => 0, 'msg' => MA_SFTP_MSG[$why]]);
        foreach ($want as [, $local]) @unlink($local);
        return null;
    }
    $lists = mbx_parse_ls((string)$r['out'], array_keys($dirs));
    clearstatcache();
    $out = [];
    if (preg_match('/remote readdir|Permission denied/i', (string)$r['err'])) $why = 'ordner';
    $state = json_decode((string)setting(MBX_STATE, ''), true) ?: [];
    // abgeschnittene Liste sagt nichts über Fehlendes
    $sure = !empty($state['read'] ?? $state['ok'] ?? 0) && strlen((string)$r['out']) < MBX_LS_CAP;
    foreach ($want as $id => [$path, $local, $size, $row]) {
        $seen = null;
        foreach ($lists[dirname($path)] ?? [] as [$type, $s, , $name]) if (dirname($path) . '/' . $name === $path) { $seen = $type === '-' && $s === $size; break; }
        if ($seen && is_file($local) && !is_link($local) && filesize($local) === $size) $out[$id] = $local;
        else {
            if ($sure && ($seen === false || ($seen === null && !is_file($local)))) { $gone[$id] = true; mbx_mark($row, '', $why === 'ordner'); }
            @unlink($local);
        }
    }
    if ($gone) mbx_stale();
    return $out;
}

/** aus der geholten Datei die Fassung erzeugen (t = Vorschau, v = Ansicht). → Datei im Zwischenspeicher oder '' */
function mbx_make(array $r, string $v, string $local): string {
    $mime = mbx_real_mime($local, (string)$r['kind']);
    if ($mime === '') return '';
    $out = mbx_cache_file($r, $v);
    if ($v === 't') $ok = mbx_render($local, $mime, MBX_THUMB_PX, $out, 78);
    elseif ($r['kind'] === 'bild') $ok = mbx_render($local, $mime, MBX_VIEW_PX, $out, 88);
    else {   // GIF/Video: Originalqualität ohne Metadaten; was sich nicht lesen lässt, wird nicht ausgeliefert
        if ($r['kind'] === 'gif' && !mbx_dim_ok($local)) return '';
        $tmp = $local;
        if ($r['kind'] === 'gif') { $tmp = $local . '.g'; $ok = mbx_gif_clean($local, $tmp); }
        else $ok = $mime === 'video/webm' || mbx_mp4_clean($local);
        $ok = $ok && @rename($tmp, $out);
        if (!$ok) @unlink($tmp);
    }
    if (!$ok) return '';
    if ($v === 't') @file_put_contents($out . '.sha', (string)hash_file('sha256', $local));   // Fassung, aus der die Vorschau entstand (Webhook-Bestätigung)
    @chmod($out, 0600);
    @touch($out);
    mbx_cache_trim((int)filesize($out));
    return is_file($out) ? $out : '';
}

/** Läuft gerade ein Vorschau-Versuch für diese Datei? Dann ist der schon gezählte Versuch noch nicht entschieden. */
function mbx_running(string $id): bool {
    foreach (glob(mbx_dir('tmp') . '/' . preg_replace('/[^0-9a-f]/', '', $id) . '.run*') ?: [] as $f) { clearstatcache(true, $f); if ((int)@filemtime($f) > time() - MBX_RUNNING) return true; }
    return false;
}

/**
 * Vorschauen für mehrere Zeilen (eine Anmeldung). → Zahl erzeugter. Jeder Versuch wird VORHER gezählt (auch ein Absturz zählt), nach
 * MBX_TRIES ist Schluss: eine kaputte Datei blockiert nie den Lauf. Netz-/Anmeldefehler und fehlende Dateien ($gone) zählen nicht.
 */
function mbx_thumbs(array $rows, bool $background = false, ?array &$gone = null, ?bool &$down = null): int {
    $gone = []; $down = false;
    if (!$rows) return 0;
    $mark = '.run-' . bin2hex(random_bytes(4));   // je Lauf eigene Zeichen: ein zweiter Lauf räumt sie nicht ab
    foreach ($rows as $r) @touch(mbx_dir('tmp') . '/' . $r['id'] . $mark);
    try { return mbx_thumbs_run($rows, $background, $gone, $down); }
    finally { foreach ($rows as $r) @unlink(mbx_dir('tmp') . '/' . $r['id'] . $mark); }   // erst nach Datei UND Zähler
}

function mbx_thumbs_run(array $rows, bool $background, array &$gone, bool &$down): int {
    $set = site_db()->prepare('UPDATE medien_box SET thumb = ? WHERE id = ?');
    foreach ($rows as $r) $set->execute([(int)$r['thumb'] - 1, $r['id']]);
    $why = '';
    $got = mbx_fetch($rows, 600, $background, $why, $gone);
    if ($got === null) {
        $down = true;
        if ($why !== 'zeit' && $why !== 'fehler') foreach ($rows as $r) $set->execute([(int)$r['thumb'], $r['id']]);
        return 0;
    }
    $n = 0;
    foreach ($rows as $r) {
        $f = isset($got[$r['id']]) ? mbx_make($r, 't', $got[$r['id']]) : '';
        if ($f !== '') { $set->execute([1, $r['id']]); $n++; }
        elseif (isset($got[$r['id']])) $set->execute([-MBX_TRIES, $r['id']]);   // Datei da, aber nicht lesbar
        elseif (isset($gone[$r['id']])) $set->execute([(int)$r['thumb'], $r['id']]);   // fehlt: erst neu einlesen
        if (isset($got[$r['id']])) @unlink($got[$r['id']]);
        @unlink(mbx_dir('want') . '/' . $r['id']);
    }
    return $n;
}

/** Vorschauen vorab erzeugen (neueste zuerst, Wunschliste davor); hört auf, sobald sich Zugang oder Not-Aus ändern */
function mbx_prefetch(int $budget): int {
    $end = time() + $budget; $n = 0;
    $skip = []; $empty = 0;   // in diesem Lauf schon versucht; Stapel in Folge, in denen Dateien fehlten
    ma_refresh();
    $c = mbx_cfg();
    while (time() < $end && mbx_alive($c)) {
        $rows = mbx_wanted(8, null);
        if (count($rows) < 8) {
            clearstatcache();
            if ((int)@file_get_contents(mbx_dir() . '/size') > mbx_cap_bytes() * 0.8) { if (!$rows) break; }
            else {
                $st = site_db()->query('SELECT * FROM medien_box WHERE thumb <= 0 AND thumb > -' . MBX_TRIES . " AND hidden = 0 AND kind <> 'video' AND size <= " . MBX_MAX_BYTES['bild'] . ($skip ? " AND id NOT IN ('" . implode("','", array_keys($skip)) . "')" : '')
                    . ' ORDER BY mtime DESC LIMIT ' . (8 - count($rows)));
                $have = array_column($rows, 'id');
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!in_array($r['id'], $have, true)) $rows[] = $r;
            }
        }
        if (!$rows) break;
        $rows = mbx_group($rows);
        $slot = mbx_slot(5, 2);
        if ($slot === null) break;
        $gone = [];
        $down = false;
        $got = mbx_thumbs($rows, true, $gone, $down);
        fclose($slot);
        if (!mbx_alive($c)) { mbx_cache_wipe(); break; }
        if ($down) break;   // Box nicht erreichbar: nächster Lauf
        $n += $got;
        $skip += array_fill_keys(array_column($rows, 'id'), true);   // je Lauf nur ein Versuch; Kennungen sind eigene Zufalls-Hexwerte
        if ($got > 0) $empty = 0;
        elseif ($gone && ++$empty >= 3) break;   // Stand veraltet: erst neu einlesen
    }
    return $n;
}

/** höchstens 80 MB je Sitzung */
function mbx_group(array $rows): array {
    $sum = 0; $out = [];
    foreach ($rows as $r) { if ($out && $sum + (int)$r['size'] > 83886080) break; $sum += (int)$r['size']; $out[] = $r; }
    return $out;
}

/** bis zu $max gewünschte, sichtbare Bilder ohne Vorschau (Wunschliste) */
function mbx_wanted(int $max, ?string $except): array {
    $rows = [];
    foreach (glob(mbx_dir('want') . '/*') ?: [] as $f) {
        if (count($rows) >= $max) break;
        $id = basename($f);
        $r = $id === $except ? null : mbx_item($id);
        if (!$r || $r['kind'] === 'video' || (int)$r['thumb'] <= -MBX_TRIES || is_file(mbx_cache_file($r, 't')) || mbx_gone($r, 't')) { if ($id !== $except) @unlink($f); continue; }
        $rows[] = $r;
    }
    return $rows;
}

/** Tor noch einmal frisch prüfen (nach langem Holen kann sich alles geändert haben) */
function mbx_still_may(int $uid): bool {
    ma_refresh();
    $u = user_load($uid);
    return $u !== null && !empty($u['active']) && mbx_connected() && mbx_may($u, medien_gate($u));
}

/** Warteplatz für die Großansicht oder null (dann sofort „gleich noch einmal“) – so bindet schnelles Blättern nicht alle PHP-Prozesse */
function mbx_ticket() {
    for ($i = 0; $i < MBX_WAITERS; $i++) {
        $h = fopen(mbx_dir() . '/warte-' . $i . '.lock', 'c');
        if ($h && flock($h, LOCK_EX | LOCK_NB)) return $h;
        if ($h) fclose($h);
    }
    return null;
}

/** ['status' => …, 'headers' => [Zeilen], 'file' => Pfad|'' , 'from' => Byte, 'len' => Byte]. $probe (HEAD): nur der Stand, nichts holen. */
function mbx_serve(?array $u, array $G, string $id, string $k, string $range = '', bool $probe = false): array {
    $head = ['Cache-Control: private, no-store', 'X-Content-Type-Options: nosniff', "Content-Security-Policy: default-src 'none'; sandbox",
        'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, noimageindex'];
    $out = fn(int $st, array $h = [], string $file = '', int $from = 0, int $len = 0) => ['status' => $st, 'headers' => array_merge($head, $h), 'file' => $file, 'from' => $from, 'len' => $len];
    $later = $out(503, ['Retry-After: 3']);
    if (!mbx_may($u, $G) || !mbx_connected()) return $out(404);
    $r = mbx_item($id);
    if (!$r || !in_array($k, ['t', 'v'], true) || ($k === 't' && $r['kind'] === 'video')) return $out(404);
    $v = $k === 't' ? 't' : ($r['kind'] === 'bild' ? 'v' : 'o');
    $file = mbx_cache_file($r, $v);
    clearstatcache();
    if ($k === 't' && (int)$r['thumb'] <= -MBX_TRIES && !is_file($file)) {   // aufgegeben – oder läuft der letzte Versuch noch?
        if (mbx_running($id)) return $later;
        $r = mbx_item($id);
        clearstatcache();
        if (!$r || ((int)$r['thumb'] <= -MBX_TRIES && !is_file($file))) return $out(404);
    }
    if (!is_file($file)) {
        if ((int)$r['size'] > MBX_MAX_BYTES[$r['kind']] || ($v === 'o' && (int)$r['size'] > mbx_cap_bytes() * 0.9)) return $out(404);
        if (mbx_gone($r, $v)) return $out(404);
        if ($probe) return $later;
        @set_time_limit(900);
        ignore_user_abort(true);   // ein langes Video wird zu Ende geholt, auch wenn der Browser schon aufgibt
        // Vorschau: nie warten (viele Kacheln auf einmal). Großansicht: kurz, und nur wenige zugleich. Videos nehmen nur Platz 0.
        $video = $r['kind'] === 'video';
        $max = $k === 't' ? 2 : ($video ? 1 : 3);
        $name = mbx_dir('tmp') . '/' . $r['id'] . '-' . $v . '.lock';   // je Fassung; bleibt liegen (Löschen ließe zwei Inhaber zu), mbx_fetch räumt auf
        $lock = fopen($name, 'c');
        $mine = $lock && flock($lock, LOCK_EX | LOCK_NB);
        $slot = $mine ? mbx_slot(0, $max) : null;
        if ($slot === null && $k !== 't' && $lock && ($ticket = mbx_ticket()) !== null) {
            $end = time() + ($video ? 2 : MBX_VIEW_WAIT);
            while ($slot === null && time() < $end) {
                usleep(200000);
                clearstatcache();
                if (is_file($file)) break;
                $mine = $mine || flock($lock, LOCK_EX | LOCK_NB);
                if ($mine) $slot = mbx_slot(0, $max);
            }
            fclose($ticket);
        }
        clearstatcache();
        if (!is_file($file)) {
            $try = mbx_gone_file($r, $v) . '.try';   // liegt sie noch da, ist der letzte Versuch mittendrin abgebrochen (Speicher, Zeit)
            if ($mine && $v !== 't' && is_file($try)) mbx_mark($r, $v);
            if ($slot === null || mbx_gone($r, $v)) {
                if ($slot !== null) fclose($slot);
                if ($mine && mbx_gone($r, $v)) return $out(404);
                if ($k === 't') @touch(mbx_dir('want') . '/' . $r['id']);
                return $later;
            }
            @touch($name);
            try {
                if ($v === 't') {
                    mbx_thumbs(mbx_group(array_merge([$r], mbx_wanted(7, (string)$r['id']))));
                } else {
                    $gone = []; $why = '';
                    $got = mbx_fetch([$r], 900, false, $why, $gone);
                    if (isset($got[$r['id']])) {
                        @touch($try);
                        if (mbx_make($r, $v, $got[$r['id']]) === '') mbx_mark($r, $v);   // da, aber nicht lesbar
                        @unlink($try);
                        @unlink($got[$r['id']]);
                    } elseif ($got !== null && !isset($gone[$r['id']])) mbx_mark($r, $v, $why === 'ordner');   // gelistet, aber nicht zu holen
                }
            } finally { fclose($slot); }
        } elseif ($slot !== null) fclose($slot);
        if ($lock) fclose($lock);
        clearstatcache();
        if (!is_file($file)) {   // endgültig nur, was fehlt oder sich nicht lesen lässt – alles andere: gleich noch einmal
            $busy = $k === 't' && mbx_running($id);   // erst fragen, dann Zeile und Datei frisch lesen
            $now = mbx_item($id);
            clearstatcache();
            if (!is_file($file)) return !$now || mbx_gone($now, $v) || ($k === 't' && !$busy && (int)$now['thumb'] <= -MBX_TRIES) ? $out(404) : $later;
        }
        if (!mbx_still_may((int)$u['id']) || !mbx_item($id)) { mbx_cache_drop($id); return $out(404); }
    }
    $mime = $v === 't' || $v === 'v' ? 'image/webp' : mbx_real_mime($file, (string)$r['kind']);
    if ($mime === '') return $out(404);
    $size = (int)filesize($file);
    $h = ['Content-Type: ' . $mime, 'Content-Disposition: inline'];
    if ($v !== 'o') return $out(200, array_merge($h, ['Content-Length: ' . $size]), $file, 0, $size);
    $h[] = 'Accept-Ranges: bytes';
    if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $m) && ($m[1] !== '' || $m[2] !== '')) {
        $from = $m[1] === '' ? max(0, $size - (int)$m[2]) : (int)$m[1];
        $to = $m[1] === '' || $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
        if ($r['kind'] === 'video') $to = min($to, $from + MBX_CHUNK - 1);
        if ($from >= $size || $from > $to) return $out(416, ['Content-Range: bytes */' . $size]);
        return $out(206, array_merge($h, ['Content-Range: bytes ' . $from . '-' . $to . '/' . $size, 'Content-Length: ' . ($to - $from + 1)]), $file, $from, $to - $from + 1);
    }
    return $out(200, array_merge($h, ['Content-Length: ' . $size]), $file, 0, $size);
}

/** Antwort ausgeben (medien.php). $still = Tor noch offen? – bei langen Übertragungen alle 2 Sekunden gefragt, sonst Abbruch */
function mbx_emit(array $res, bool $body = true, ?callable $still = null): void {
    http_response_code($res['status']);
    header_remove('Expires');
    header_remove('Pragma');
    foreach ($res['headers'] as $h) header($h);
    if (!$body || $res['file'] === '') return;
    $f = @fopen($res['file'], 'rb');
    if (!$f) return;
    fseek($f, $res['from']);
    $left = $res['len']; $next = microtime(true) + 2;
    while ($left > 0 && !feof($f) && !connection_aborted()) {
        if ($still !== null && microtime(true) >= $next) { if (!$still()) break; $next = microtime(true) + 2; }
        $d = fread($f, (int)min(262144, $left));
        if ($d === false || $d === '') break;
        echo $d;
        $left -= strlen($d);
        if (ob_get_level()) @ob_flush();
        flush();
    }
    fclose($f);
}

/** Bild zu einer Meldung in der Zentrale – nur wer die Quelle selbst sehen darf → [Mime, Inhalt] oder null */
function mbx_mod_bytes(array $me, string $ref): ?array {
    if (!mbx_has_perm($me) || !v18_allowed($me) || !mbx_connected()) return null;
    $st = site_db()->prepare('SELECT * FROM medien_box WHERE id = ?');
    $st->execute([$ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$r || $r['kind'] === 'video' || mbx_blocked((string)$r['path'])) return null;
    $slot = mbx_slot(5);
    if ($slot === null) return null;
    $bin = null;
    $got = mbx_fetch([$r]);
    if (isset($got[$r['id']])) {
        $mime = mbx_real_mime($got[$r['id']], (string)$r['kind']);
        $tmp = $got[$r['id']] . '.m';
        if ($mime !== '' && mbx_render($got[$r['id']], $mime, MBX_VIEW_PX, $tmp, 85)) $bin = ['image/webp', (string)file_get_contents($tmp)];
        @unlink($tmp); @unlink($got[$r['id']]);
    }
    fclose($slot);
    return $bin;
}
