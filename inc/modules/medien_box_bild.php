<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Storagebox-Galerie: Dateien holen, Vorschauen erzeugen (GD), privater Zwischenspeicher in data/medien-box/cache (Obergrenze, älteste zuerst)
 * und Auslieferung mit Tor bei JEDEM Abruf. Fotos werden immer neu kodiert (keine EXIF-/GPS-Daten), GIF und Video im Original.
 * Höchstens 3 SFTP-Verbindungen gleichzeitig; wer keine bekommt, erhält 503 („gleich noch einmal“) und steht auf der Wunschliste.
 */
require_once __DIR__ . '/medien_box.php';

const MBX_THUMB_PX = 480;
const MBX_VIEW_PX = 2560;
const MBX_RESERVE = 1073741824;             // so viel bleibt auf dem Server frei
const MBX_TRIES = 3;                          // so oft wird eine Vorschau versucht
const MBX_MAX_PIXELS = 50000000;               // Schutz vor Bild-Bomben
const MBX_MAX_SIDE = 20000;
const MBX_MAX_BYTES = ['bild' => 62914560, 'gif' => 104857600, 'video' => 1073741824];
const MBX_MIME = ['bild' => ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], 'gif' => ['image/gif'], 'video' => ['video/mp4', 'video/x-m4v', 'video/webm']];

/** Kennzeichen der Fassung (Größe + Zeit): geänderte Dateien bekommen neue Zwischenspeicher-Namen */
function mbx_ver(array $r): string { return substr(hash('sha256', $r['size'] . '|' . $r['mtime']), 0, 8); }
function mbx_cache_file(array $r, string $v): string { return mbx_dir('cache') . '/' . $r['id'] . '-' . mbx_ver($r) . '.' . $v; }

function mbx_cache_wipe(): void {
    foreach (['cache', 'want', 'tmp'] as $s) foreach (glob(DATA_DIR . '/medien-box/' . $s . '/*') ?: [] as $f) @unlink($f);
    @unlink(DATA_DIR . '/medien-box/size');
}
function mbx_cache_drop(string $id): void {
    foreach (glob(DATA_DIR . '/medien-box/cache/' . preg_replace('/[^0-9a-f]/', '', $id) . '-*') ?: [] as $f) @unlink($f);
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

/** Platz auf dem Server für so viele Byte (zusätzlich zur Reserve)? */
function mbx_room(int $bytes): bool { return (float)($GLOBALS['__mbx_free'] ?? (@disk_free_space(mbx_dir()) ?: 0)) >= $bytes + MBX_RESERVE; }

/**
 * Mehrere Dateien mit EINER Anmeldung holen. $rows = Index-Zeilen. → [id => lokaler Pfad] (nur normale Dateien mit passender Größe).
 * Der Aufrufer löscht die Dateien. null = gar nicht gegangen; $why sagt warum ('platz' oder ein Schlüssel von MA_SFTP_MSG).
 */
function mbx_fetch(array $rows, int $timeout = 600, bool $background = false, ?string &$why = null): ?array {
    $why = '';
    $c = mbx_cfg();
    $login = mbx_login($c);
    if ($login === null) return null;
    if ($background) $login['mux'] = true;
    if (!mbx_room(array_sum(array_map(fn($r) => (int)$r['size'], $rows)) * 2)) { $why = 'platz'; return null; }
    $tmp = mbx_dir('tmp');
    foreach (glob($tmp . '/*') ?: [] as $f) if (filemtime($f) < time() - 3600) @unlink($f);
    $cmds = []; $want = []; $dirs = []; $get = [];
    foreach ($rows as $r) {
        $path = './' . $r['path'];
        $local = $tmp . '/' . $r['id'] . '-' . bin2hex(random_bytes(4));
        if ((int)$r['size'] > (int)(MBX_MAX_BYTES[$r['kind']] ?? 0)) continue;
        $want[$r['id']] = [$path, $local, (int)$r['size']];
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
    foreach ($want as $id => [$path, $local, $size]) {
        $ok = false;
        foreach ($lists[dirname($path)] ?? [] as [$type, $s, , $name]) if (dirname($path) . '/' . $name === $path) { $ok = $type === '-' && $s === $size; break; }
        if ($ok && is_file($local) && !is_link($local) && filesize($local) === $size) $out[$id] = $local;
        else @unlink($local);
    }
    return $out;
}

/** aus der geholten Datei die Fassung erzeugen (t = Vorschau, v = Ansicht). → Datei im Zwischenspeicher oder '' */
function mbx_make(array $r, string $v, string $local): string {
    $mime = mbx_real_mime($local, (string)$r['kind']);
    if ($mime === '') return '';
    $out = mbx_cache_file($r, $v);
    if ($v === 't') $ok = mbx_render($local, $mime, MBX_THUMB_PX, $out, 78);
    elseif ($r['kind'] === 'bild') $ok = mbx_render($local, $mime, MBX_VIEW_PX, $out, 88);
    else {   // GIF/Video im Original
        if ($r['kind'] === 'gif' && !mbx_dim_ok($local)) return '';
        $ok = @rename($local, $out) || @copy($local, $out);
    }
    if (!$ok) return '';
    @chmod($out, 0600);
    @touch($out);
    mbx_cache_trim((int)filesize($out));
    return is_file($out) ? $out : '';
}

/**
 * Vorschauen für mehrere Zeilen (eine Anmeldung). → Zahl erzeugter. Jeder Versuch wird VORHER gezählt (auch ein Absturz zählt), nach
 * MBX_TRIES ist Schluss: eine kaputte Datei blockiert nie den Lauf. Nur Netz-/Anmeldefehler zählen nicht.
 */
function mbx_thumbs(array $rows, bool $background = false): int {
    if (!$rows) return 0;
    $set = site_db()->prepare('UPDATE medien_box SET thumb = ? WHERE id = ?');
    foreach ($rows as $r) $set->execute([(int)$r['thumb'] - 1, $r['id']]);
    $why = '';
    $got = mbx_fetch($rows, 600, $background, $why);
    if ($got === null) {
        if ($why !== 'zeit' && $why !== 'fehler') foreach ($rows as $r) $set->execute([(int)$r['thumb'], $r['id']]);
        return 0;
    }
    $n = 0;
    foreach ($rows as $r) {
        $f = isset($got[$r['id']]) ? mbx_make($r, 't', $got[$r['id']]) : '';
        if ($f !== '') { $set->execute([1, $r['id']]); $n++; }
        elseif (isset($got[$r['id']])) $set->execute([-MBX_TRIES, $r['id']]);   // Datei da, aber nicht lesbar
        if (isset($got[$r['id']])) @unlink($got[$r['id']]);
        @unlink(mbx_dir('want') . '/' . $r['id']);
    }
    return $n;
}

/** Vorschauen vorab erzeugen (neueste zuerst, Wunschliste davor); hört auf, sobald sich Zugang oder Not-Aus ändern */
function mbx_prefetch(int $budget): int {
    $end = time() + $budget; $n = 0;
    ma_refresh();
    $c = mbx_cfg();
    while (time() < $end && mbx_alive($c)) {
        $rows = mbx_wanted(8, null);
        if (count($rows) < 8) {
            clearstatcache();
            if ((int)@file_get_contents(mbx_dir() . '/size') > mbx_cap_bytes() * 0.8) { if (!$rows) break; }
            else {
                $st = site_db()->query('SELECT * FROM medien_box WHERE thumb <= 0 AND thumb > -' . MBX_TRIES . " AND hidden = 0 AND kind <> 'video' AND size <= " . MBX_MAX_BYTES['bild'] . ' ORDER BY mtime DESC LIMIT ' . (8 - count($rows)));
                $have = array_column($rows, 'id');
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!in_array($r['id'], $have, true)) $rows[] = $r;
            }
        }
        if (!$rows) break;
        $rows = mbx_group($rows);
        $slot = mbx_slot(5);
        if ($slot === null) break;
        $got = mbx_thumbs($rows, true);
        fclose($slot);
        if (!mbx_alive($c)) { mbx_cache_wipe(); break; }
        if ($got === 0) break;   // Box weg oder nur kaputte Dateien: nächster Lauf
        $n += $got;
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
        if (!$r || $r['kind'] === 'video' || (int)$r['thumb'] <= -MBX_TRIES || is_file(mbx_cache_file($r, 't'))) { if ($id !== $except) @unlink($f); continue; }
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

/** ['status' => …, 'headers' => [Zeilen], 'file' => Pfad|'' , 'from' => Byte, 'len' => Byte] */
function mbx_serve(?array $u, array $G, string $id, string $k, string $range = ''): array {
    $head = ['Cache-Control: private, no-store', 'X-Content-Type-Options: nosniff', "Content-Security-Policy: default-src 'none'; sandbox",
        'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, noimageindex'];
    $out = fn(int $st, array $h = [], string $file = '', int $from = 0, int $len = 0) => ['status' => $st, 'headers' => array_merge($head, $h), 'file' => $file, 'from' => $from, 'len' => $len];
    $later = $out(503, ['Retry-After: 3']);
    if (!mbx_may($u, $G) || !mbx_connected()) return $out(404);
    if (nx_panic_on()) { mbx_cache_wipe(); return $out(404); }
    $r = mbx_item($id);
    if (!$r || !in_array($k, ['t', 'v'], true) || ($k === 't' && $r['kind'] === 'video')) return $out(404);
    $v = $k === 't' ? 't' : ($r['kind'] === 'bild' ? 'v' : 'o');
    $file = mbx_cache_file($r, $v);
    clearstatcache();
    if (!is_file($file)) {
        if ((int)$r['size'] > MBX_MAX_BYTES[$r['kind']] || ($v === 'o' && (int)$r['size'] > mbx_cap_bytes() * 0.9) || ($k === 't' && (int)$r['thumb'] <= -MBX_TRIES)) return $out(404);
        @set_time_limit(900);
        ignore_user_abort(true);   // ein langes Video wird zu Ende geholt, auch wenn der Browser schon aufgibt
        $lock = fopen(mbx_dir('tmp') . '/' . $r['id'] . '.lock', 'c');
        $slot = $lock && flock($lock, LOCK_EX | LOCK_NB) ? mbx_slot(2) : null;
        if ($slot === null) {
            if ($k === 't') @touch(mbx_dir('want') . '/' . $r['id']);
            return $later;
        }
        try {
            if ($v === 't') {
                mbx_thumbs(mbx_group(array_merge([$r], mbx_wanted(7, (string)$r['id']))));
            } else {
                $got = mbx_fetch([$r], 900);
                if ($got === null) return $later;
                if (isset($got[$r['id']])) { mbx_make($r, $v, $got[$r['id']]); @unlink($got[$r['id']]); }
            }
        } finally { fclose($slot); fclose($lock); @unlink(mbx_dir('tmp') . '/' . $r['id'] . '.lock'); }
        clearstatcache();
        if (!is_file($file)) return $out(404);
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
        if ($from >= $size || $from > $to) return $out(416, ['Content-Range: bytes */' . $size]);
        return $out(206, array_merge($h, ['Content-Range: bytes ' . $from . '-' . $to . '/' . $size, 'Content-Length: ' . ($to - $from + 1)]), $file, $from, $to - $from + 1);
    }
    return $out(200, array_merge($h, ['Content-Length: ' . $size]), $file, 0, $size);
}

/** Antwort ausgeben (medien.php) */
function mbx_emit(array $res, bool $body = true): void {
    http_response_code($res['status']);
    header_remove('Expires');
    header_remove('Pragma');
    foreach ($res['headers'] as $h) header($h);
    if (!$body || $res['file'] === '') return;
    $f = @fopen($res['file'], 'rb');
    if (!$f) return;
    fseek($f, $res['from']);
    $left = $res['len'];
    while ($left > 0 && !feof($f) && !connection_aborted()) {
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
