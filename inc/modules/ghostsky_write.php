<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 2: Schreiben (Reagieren, Beiträge, Entwürfe, Übernahme aus GhostMedia). Eigene Umsetzung; Felder und Grenzen
 * nach den Lexicons app.bsky.* (nur nachgelesen), Video-Ablauf nach docs.bsky.app/docs/tutorials/video.
 *
 *  - Nur auf Klick, nur mit gsw_may() (Aufrufer), nur mit Schreib-Zustimmung der Verbindung (atpc_can), nie bei Not-Aus/Wartung.
 *  - Der Browser schickt eigene Aktionsnamen, Kennungen (DID/rkey) und Inhalte – Datensätze, Adressen und Blobs baut nur der Server.
 *  - Schutz Minderjähriger auch für EIGENE Beiträge; 18+ nur mit vollem Tor und nie auf dem eigenen GhostSky-Server.
 *  - Doppeltes Absenden: Einmal-Kennung je Formular, rkey (TID) steht vor dem Senden fest – ein Wiederholen trifft denselben Datensatz.
 */
require_once __DIR__ . '/ghostsky_web.php';
require_once __DIR__ . '/ghostsky.php';   // gsky_conf(): eigener GhostSky-Server

const GSW_PARTS_MAX = 10;
const GSW_TEXT_G = 300;              // app.bsky.feed.post: maxGraphemes
const GSW_TEXT_B = 3000;             // maxLength (Bytes)
const GSW_ALT = 1000;
const GSW_IMG_BYTES = 1900000;       // app.bsky.embed.images: maxSize 2000000
const GSW_IMG_SIDE = 2000;
const GSW_IMG_PIXELS = 24000000;     // Schutz vor Dekompressionsbomben
const GSW_THUMB_BYTES = 950000;      // app.bsky.embed.external: maxSize 1000000
const GSW_VIDEO_MAX = 52428800;      // 50 MB (liegt beim Senden im Arbeitsspeicher)
const GSW_VIDEO_HOST = 'https://video.bsky.app';
const GSW_SELF_LABELS = ['sexual' => 'Anzüglich', 'nudity' => 'Nacktheit', 'porn' => 'Pornografie', 'graphic-media' => 'Drastische Bilder'];
const GSW_PER_MIN = 30;
const GSW_PER_DAY = 300;
const GSW_PLAN_MAX = 40000;          // Byte je Sende-Stand bzw. Entwurf (TEXT-Spalte)
const GSW_DRAFTS = 50;
const GSW_NOT_SENT = 'Wird nicht gesendet: Der Inhalt verstößt gegen den Schutz Minderjähriger.';

function gsw_write_blocked(): bool {
    require_once __DIR__ . '/nsfwsocial.php';
    require_once __DIR__ . '/../core/security.php';
    return nsfw_social_panic() || (setting('maintenance', '0') === '1' && maintenance_window_active());
}
function gsw_need_write(array $ctx): void {
    if (gsw_write_blocked()) throw new AtpcError('Gerade ist das Schreiben gesperrt (Not-Aus oder Wartung).');
    if (!$ctx['write']) throw new AtpcError('Dafür fehlt die Schreib-Berechtigung dieser Verbindung.', 'right');
}
/** Bremse: Schreibaktionen je Minute; $posts zählt zusätzlich gegen die Tagesgrenze */
function gsw_limit(array $ctx, int $posts = 0): void {
    if (nw_rate_over('atpc-w|' . $ctx['acc'], GSW_PER_MIN)) throw new AtpcError('Zu viele Änderungen – bitte eine Minute warten.', 'rate');
    if ($posts < 1) return;
    $key = 'gsw_day_' . $ctx['uid'];
    $day = date('Y-m-d', atpc_now());
    $j = json_decode(setting($key, ''), true);
    $n = is_array($j) && ($j['d'] ?? '') === $day ? (int)$j['n'] : 0;
    if ($n + $posts > GSW_PER_DAY) throw new AtpcError('Höchstens ' . GSW_PER_DAY . ' Beiträge am Tag.', 'rate');
    set_setting($key, (string)json_encode(['d' => $day, 'n' => $n + $posts]));
}
/** Liegt das Konto auf unserem eigenen GhostSky-Server? (dort keine 18+-Inhalte) */
function gsw_own_server(array $ctx): bool {
    $pds = (string)parse_url((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], PHP_URL_HOST);
    $c = gsky_conf();
    if ($c && strcasecmp($pds, (string)parse_url($c['SKY_URL'], PHP_URL_HOST)) === 0) return true;
    $site = (string)parse_url(atpc_site(), PHP_URL_HOST);
    return $site !== '' && strcasecmp($pds, 'sky.' . preg_replace('/^www\./i', '', $site)) === 0;
}
/** eigener Inhalt: Schutz Minderjähriger (immer), 18+ nur mit Tor und nicht auf dem eigenen Server. Wirft AtpcError. */
function gsw_guard_content(array $ctx, array $texts, array $tags, array $labels): void {
    $texts = array_values(array_filter(array_map('strval', $texts), fn($x) => trim($x) !== ''));
    $all = array_merge($texts, $tags);
    foreach (array_merge($all, count($all) > 1 ? [implode("\n", $all), implode(' ', $all)] : []) as $s) if (sb_blocked((string)$s)) throw new AtpcError(GSW_NOT_SENT, 'blocked');
    $adult = (bool)array_intersect($labels, GSW_ADULT);
    if (!$adult && !gsw_adult_stems(implode(' ', $all))) return;
    if (gsw_own_server($ctx)) throw new AtpcError('Auf deinem eigenen GhostSky-Server sind 18+-Inhalte nicht erlaubt.', 'blocked');
    if (!$adult) return;
    if (!gsw_adult_open($ctx['user'])) throw new AtpcError('Für 18+-Kennzeichnungen muss dein 18+-Tor offen sein.', 'blocked');
    require_once __DIR__ . '/nsfw.php';
    require_once __DIR__ . '/nsfwbluesky.php';
    if (nsfw_bsky_blocked($texts, [], $tags, nsfw_bsky_cfg($ctx['uid'])['block'])) throw new AtpcError(GSW_NOT_SENT, 'blocked');
}

/**
 * Sperre auf dem eigenen Server: nur ganze Wortanfänge („Sussex“, „murren“ bleiben frei). Für „darf das zu DeepL?“ gilt
 * weiter das weitere gsw_adult_words() – dort ist zu vorsichtig richtig.
 */
function gsw_adult_stems(string $text): bool {
    return preg_match('/🔞|18\s*\+(?!\d)|(?<!\d)\+\s*18(?!\d)|(?<![\p{L}])(?:(?:gruppen|cyber|hardcore|furry)?(?:sex(?!t|ta)|porn)|nsfw|nudes?(?![\p{L}])|nackt|kinky?(?![\p{L}])|fetisch|fetish|yiff|murr(?![\p{L}])|murrsuit)/iu', $text) !== 0;
}

// ---------------------------------------------------------------- Text
function gsw_graphemes(string $s): int { $n = grapheme_strlen($s); return $n === null || $n === false ? mb_strlen($s) : $n; }
function gsw_text_in(mixed $v): string {
    $t = is_string($v) ? str_replace("\r\n", "\n", $v) : '';
    if (!mb_check_encoding($t, 'UTF-8')) throw new AtpcError('Der Text ist unlesbar.');
    $t = trim($t);
    if (gsw_graphemes($t) > GSW_TEXT_G || strlen($t) > GSW_TEXT_B) throw new AtpcError('Der Text ist zu lang (höchstens ' . GSW_TEXT_G . ' Zeichen).');
    return $t;
}
/** Facets selbst berechnen: Links, @Handles (nur auflösbare), #Tags – Positionen in UTF-8-BYTES. $resolve: fn(handle): string DID|'' */
function gsw_facets(string $text, callable $resolve): array {
    $out = []; $used = [];
    $add = function (int $a, int $len, array $f) use (&$out, &$used) {
        foreach ($used as [$x, $y]) if ($a < $y && $a + $len > $x) return;
        $used[] = [$a, $a + $len];
        $out[] = ['index' => ['byteStart' => $a, 'byteEnd' => $a + $len], 'features' => [$f]];
    };
    preg_match_all('~(?<![\p{L}\p{N}])https?://[^\s<>"]+~iu', $text, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as [$u, $a]) {
        $u = (string)preg_replace('/[.,;:!?)\]»“”\'’…]+$/u', '', $u);
        if (gsw_url_ok($u)) $add($a, strlen($u), ['$type' => 'app.bsky.richtext.facet#link', 'uri' => $u]);
    }
    preg_match_all('~(?<![\p{L}\p{N}_.@/-])@((?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)~u', $text, $m, PREG_OFFSET_CAPTURE);
    foreach (array_slice($m[0], 0, 20, true) as $i => [$full, $a]) {
        $h = strtolower($m[1][$i][0]);
        if (atp_valid_handle($h) && ($did = (string)$resolve($h)) !== '') $add($a, strlen($full), ['$type' => 'app.bsky.richtext.facet#mention', 'did' => $did]);
    }
    preg_match_all('~(?<![\p{L}\p{N}_&/#])[#＃]([\p{L}\p{M}\p{N}_]+)~u', $text, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as $i => [$full, $a]) {
        $t = $m[1][$i][0];
        if (!preg_match('/^\p{N}+$/u', $t) && mb_strlen($t) <= 64) $add($a, strlen($full), ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => $t]);
    }
    usort($out, fn($x, $y) => $x['index']['byteStart'] <=> $y['index']['byteStart']);
    return $out;
}
function gsw_resolver(array $ctx): callable {
    return function (string $h) use ($ctx): string {
        try { $d = gsw_str(gsw_get($ctx, 'app.bsky.actor.getProfile', ['actor' => $h])['did'] ?? ''); } catch (AtpError $e) { return ''; }
        return atp_valid_did($d) ? $d : '';
    };
}

// ---------------------------------------------------------------- Bilder und Video
/** neu kodiert (damit ohne EXIF/GPS und sonstige Zusätze), gedreht laut Aufnahme, verkleinert → [jpeg, breite, höhe] */
function gsw_image_prepare(string $bytes, int $max = GSW_IMG_BYTES, int $side = GSW_IMG_SIDE): array {
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) throw new AtpcError('Nur Bilder (JPEG, PNG, WebP, GIF).');
    if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > GSW_IMG_PIXELS) throw new AtpcError('Das Bild ist zu groß (höchstens 24 Megapixel).');
    $im = @imagecreatefromstring($bytes);
    if (!$im) throw new AtpcError('Das Bild ist unlesbar.');
    $turn = 1;
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $x = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
        $turn = (int)($x['Orientation'] ?? 1);
    }
    $angle = [3 => 180, 4 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90][$turn] ?? 0;
    if ($angle !== 0) $im = imagerotate($im, $angle, 0) ?: $im;
    if (in_array($turn, [2, 4, 5, 7], true)) imageflip($im, IMG_FLIP_HORIZONTAL);
    $w = imagesx($im); $h = imagesy($im);
    $f = min(1.0, $side / max($w, $h));
    for ($round = 0; $round < 8; $round++) {
        $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
        $t = imagecreatetruecolor($nw, $nh);
        imagefill($t, 0, 0, imagecolorallocate($t, 255, 255, 255));   // durchsichtige Stellen weiß (JPEG)
        imagecopyresampled($t, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        foreach ([90, 82, 72] as $q) {
            ob_start(); imagejpeg($t, null, $q); $out = (string)ob_get_clean();
            if (strlen($out) > 0 && strlen($out) <= $max) return [$out, $nw, $nh];
        }
        $f *= 0.75;
    }
    throw new AtpcError('Das Bild ließ sich nicht klein genug machen.');
}
/**
 * MP4 vor dem Senden bereinigen (eigene Umsetzung nach ISO/IEC 14496-12, nur nachgelesen) – nach Erlaubt-Liste:
 * es bleiben nur die Blöcke, die Bild und Ton zum Abspielen brauchen; alles andere (udta, meta, uuid, free, skip, Unbekanntes)
 * wird zu leerem „free“ gleicher Größe. Aufnahmezeiten und Spurnamen werden genullt. In „mdat“ bleiben nur die Bytes, die zu
 * einer Bild- oder Tonspur gehören: Datenspuren (z. B. GPS von Action-Kameras) und lose Anhänge werden genullt.
 * Als Bildspur bleiben nur H.264, H.265, AV1 und VP9; andere Spuren (auch Titelbilder) werden samt Beschreibung geleert.
 * Nicht angefasst wird, was im Bild- oder Tonstrom selbst steckt (z. B. SEI-Angaben mancher Kameras).
 * Alle Größen und Verweise bleiben gleich. null = kein MP4 oder nicht sicher zu bereinigen.
 */
function gsw_mp4_clean(string $d): ?string {
    $n = strlen($d);
    if ($n < 16 || substr($d, 4, 4) !== 'ftyp') return null;
    static $allow = [   // Elternblock => erlaubte Kinder
        '' => ['ftyp', 'moov', 'mdat', 'moof', 'mfra', 'sidx', 'styp'],
        'moov' => ['mvhd', 'trak', 'mvex'], 'mvex' => ['mehd', 'trex'], 'trak' => ['tkhd', 'edts', 'mdia'], 'edts' => ['elst'],
        'mdia' => ['mdhd', 'hdlr', 'elng', 'minf'], 'minf' => ['vmhd', 'smhd', 'dinf', 'stbl', 'hdlr', 'nmhd', 'gmhd', 'hmhd', 'sthd'], 'dinf' => ['dref'],
        'stbl' => ['stsd', 'stts', 'stss', 'stps', 'ctts', 'cslg', 'stsc', 'stsz', 'stz2', 'stco', 'co64', 'sgpd', 'sbgp', 'sdtp', 'subs', 'saiz', 'saio'],
        'moof' => ['mfhd', 'traf'], 'traf' => ['tfhd', 'tfdt', 'trun', 'sbgp', 'sgpd', 'sdtp', 'subs', 'saiz', 'saio'], 'mfra' => ['tfra', 'mfro'],
    ];
    $u32 = function (int $p) use (&$d): int { return unpack('N', substr($d, $p, 4))[1]; };
    $boxes = 0;
    $tracks = [];   // Kennung => ['hdlr', 'stsc', 'sizes', 'chunks']
    $trex = [];     // Kennung => Standardgröße
    $frags = [];    // je moof: [Anfang, [traf …]]
    $mdat = [];     // [Anfang, Ende] der Nutzdaten
    $cur = 0;
    // immer an Ort und Stelle: die ganze Datei je Block zu kopieren, würde bei vielen Blöcken dauern
    $zero = function (int $p, int $len) use (&$d): void { for ($i = 0; $i < $len; $i++) $d[$p + $i] = "\0"; };
    $blank = function (int $pos, int $head, int $size) use (&$d, $zero): void {   // Block → leeres „free“ gleicher Größe
        foreach (['f', 'r', 'e', 'e'] as $i => $c) $d[$pos + 4 + $i] = $c;
        $zero($pos + $head, $size - $head);
    };
    $walk = function (int $pos, int $end, string $parent) use (&$walk, &$d, &$boxes, &$tracks, &$trex, &$frags, &$mdat, &$cur, $allow, $u32, $zero, $blank): bool {
        while ($pos + 8 <= $end) {
            if (++$boxes > 100000) return false;
            $size = $u32($pos);
            $type = substr($d, $pos + 4, 4);
            $head = 8;
            if ($size === 1) { if ($pos + 16 > $end) return false; $size = unpack('J', substr($d, $pos + 8, 8))[1]; $head = 16; }
            elseif ($size === 0) $size = $end - $pos;
            if ($size < $head || $size > $end - $pos) return false;
            $b = $pos + $head; $e = $pos + $size; $len = $size - $head;
            if (!in_array($type, $allow[$parent], true)) { $blank($pos, $head, $size); $pos = $e; continue; }
            $v = $len >= 4 ? ord($d[$b]) : 0;
            if ($type === 'mdat') $mdat[] = [$b, $e];
            elseif ($type === 'mvhd' || $type === 'mdhd' || $type === 'tkhd') {
                $w = $v === 1 ? 16 : 8;   // Erstell- und Änderungszeit
                if ($len < 4 + $w + 4) return false;
                $zero($b + 4, $w);
                if ($type === 'tkhd') { $cur = $u32($b + 4 + $w); if (isset($tracks[$cur])) return false; $tracks[$cur] = ['hdlr' => '', 'stsc' => [], 'sizes' => [], 'chunks' => [], 'stsd' => null, 'trak' => null]; }
            } elseif ($type === 'hdlr') {
                if ($len < 24) return false;
                if ($parent === 'mdia') { if (!isset($tracks[$cur])) return false; $tracks[$cur]['hdlr'] = substr($d, $b + 8, 4); }
                $zero($b + 24, $len - 24);   // Name der Spur
            } elseif ($type === 'stsd') {
                if (!isset($tracks[$cur]) || $len < 8) return false;
                $tracks[$cur]['stsd'] = [$b, $e];
            } elseif ($type === 'dref') {
                if ($len < 8) return false;
                for ($p = $b + 8, $i = 0, $c = $u32($b + 4); $i < $c; $i++, $p += $es) {
                    // nur „liegt in dieser Datei“; Pfade und Namen (z. B. alte Mac-„alis“) leeren
                    if ($p + 12 > $e || ($es = $u32($p)) < 12 || $es > $e - $p || !($u32($p + 8) & 1)) return false;
                    $zero($p + 12, $es - 12);
                }
            } elseif ($type === 'trex') {
                if ($len < 24) return false;
                $trex[$u32($b + 4)] = $u32($b + 16);
            } elseif ($type === 'stsc' || $type === 'stco' || $type === 'co64') {
                $w = $type === 'stsc' ? 12 : ($type === 'stco' ? 4 : 8);
                if (!isset($tracks[$cur]) || $len < 8 || ($c = $u32($b + 4)) > intdiv($len - 8, $w)) return false;
                for ($i = 0; $i < $c; $i++) {
                    $p = $b + 8 + $i * $w;
                    if ($type === 'stsc') $tracks[$cur]['stsc'][] = [$u32($p), $u32($p + 4)];
                    else $tracks[$cur]['chunks'][] = $type === 'stco' ? $u32($p) : unpack('J', substr($d, $p, 8))[1];
                }
            } elseif ($type === 'stsz') {
                if (!isset($tracks[$cur]) || $len < 12) return false;
                $all = $u32($b + 4); $c = $u32($b + 8);
                if ($c > 2000000 || (!$all && $c > intdiv($len - 12, 4))) return false;
                $tracks[$cur]['sizes'] = $all ? array_fill(0, $c, $all) : ($c ? array_values(unpack('N' . $c, substr($d, $b + 12, 4 * $c))) : []);
            } elseif ($type === 'stz2') {
                if (!isset($tracks[$cur]) || $len < 12) return false;
                $bits = ord($d[$b + 7]); $c = $u32($b + 8);
                if (!in_array($bits, [4, 8, 16], true) || $c > 2000000 || intdiv($c * $bits + 7, 8) > $len - 12) return false;
                for ($i = 0; $i < $c; $i++) $tracks[$cur]['sizes'][] = $bits === 16 ? unpack('n', substr($d, $b + 12 + 2 * $i, 2))[1]
                    : ($bits === 8 ? ord($d[$b + 12 + $i]) : (ord($d[$b + 12 + ($i >> 1)]) >> ($i & 1 ? 0 : 4)) & 15);
            } elseif ($type === 'moof') { $frags[] = [$pos, []]; if (!$walk($b, $e, $type)) return false; }
            elseif ($type === 'traf') { if (!$frags) return false; $frags[count($frags) - 1][1][] = ['tfhd' => null, 'runs' => []]; if (!$walk($b, $e, $type)) return false; }
            elseif ($type === 'tfhd' || $type === 'trun') {
                $f = count($frags) - 1;
                $t = $f >= 0 ? count($frags[$f][1]) - 1 : -1;
                if ($t < 0 || $len < 8) return false;
                $flags = $u32($b) & 0xFFFFFF;
                $p = $b + 4;
                $read = function (bool $has, int $w = 4) use (&$p, $e, $u32, &$d): ?int {
                    if (!$has) return null;
                    if ($p + $w > $e) return -1;
                    $x = $w === 8 ? unpack('J', substr($d, $p, 8))[1] : $u32($p);
                    $p += $w;
                    return $x;
                };
                if ($type === 'tfhd') {
                    $id = $read(true); $base = $read((bool)($flags & 1), 8); $read((bool)($flags & 2)); $read((bool)($flags & 8));
                    $def = $read((bool)($flags & 0x10));
                    if ($base === -1 || $def === -1) return false;
                    $frags[$f][1][$t]['tfhd'] = ['id' => $id, 'base' => $base, 'size' => $def, 'moofbase' => (bool)($flags & 0x20000)];
                } else {
                    $c = $read(true); $off = $read((bool)($flags & 1)); $read((bool)($flags & 4));
                    if ($off === -1 || $c > 2000000) return false;
                    $w = 4 * count(array_filter([$flags & 0x100, $flags & 0x200, $flags & 0x400, $flags & 0x800]));
                    if ($c * $w > $e - $p) return false;
                    $sizes = [];
                    if ($flags & 0x200) for ($i = 0; $i < $c; $i++) $sizes[] = $u32($p + $i * $w + ($flags & 0x100 ? 4 : 0));
                    $frags[$f][1][$t]['runs'][] = ['n' => $c, 'off' => $off === null ? null : ($off >= 0x80000000 ? $off - 0x100000000 : $off), 'sizes' => ($flags & 0x200) ? $sizes : null];
                }
            } elseif ($type === 'trak') {
                $before = array_keys($tracks);
                if (!$walk($b, $e, $type)) return false;
                $new = array_values(array_diff(array_keys($tracks), $before));
                if (count($new) !== 1) return false;
                $tracks[$new[0]]['trak'] = [$pos, $head, $size];
            } elseif (isset($allow[$type]) && !$walk($b, $e, $type)) return false;
            $pos = $e;
        }
        return $pos === $end;
    };
    if (!$walk(0, $n, '')) return null;

    // Beschreibung der Spuren (stsd): bleibt nur, was Bild und Ton brauchen
    $kept = []; $video = false;
    foreach ($tracks as $id => $t) {
        $kind = $t['hdlr'];
        $entries = [];
        if (($kind === 'vide' || $kind === 'soun') && $t['stsd']) {
            [$b, $e] = $t['stsd'];
            $stsdVersion = ord($d[$b]);
            for ($p = $b + 8, $i = 0, $c = $u32($b + 4); $i < $c; $i++, $p += $es) {
                if ($p + 16 > $e || ($es = $u32($p)) < 16 || $es > $e - $p) return null;
                $entries[] = [$p, $es, substr($d, $p + 4, 4)];
            }
        }
        $ok = (bool)$entries;
        if ($kind === 'vide') foreach ($entries as $x) $ok = $ok && in_array($x[2], ['avc1', 'avc3', 'hvc1', 'hev1', 'av01', 'vp09'], true);
        if (!$ok) {   // Datenspur, Titelbild o. Ä.: die Spur verschwindet, ihre Daten werden unten genullt
            if ($t['trak']) $blank(...$t['trak']);
            continue;
        }
        $kept[$id] = true;
        $video = $video || $kind === 'vide';
        foreach ($entries as [$p, $es]) {
            $end = $p + $es;
            if ($kind === 'vide') {
                if ($es < 86) return null;
                $zero($p + 16, 16);   // Herstellerfelder
                $zero($p + 50, 32);   // Name des Kompressors (oft Gerät oder Programm)
                $at = $p + 86;
                $known = ['avcC', 'hvcC', 'lhvC', 'av1C', 'vpcC', 'btrt', 'pasp', 'colr', 'clap', 'fiel', 'mdcv', 'clli', 'SmDm', 'CoLL', 'dvcC', 'dvvC'];
            } else {
                if ($es < 36) return null;
                $ver = unpack('n', substr($d, $p + 16, 2))[1];
                $zero($p + 20, 4);    // Hersteller
                // Zusatzbytes nur bei QuickTime (stsd-Version 0); die ISO-Fassung „Version 1“ hat keine
                $at = $p + 36 + ($stsdVersion === 0 ? ($ver === 1 ? 16 : ($ver === 2 ? 36 : 0)) : 0);
                if ($at > $end) return null;
                $known = ['esds', 'btrt', 'dOps', 'dfLa', 'alac', 'dac3', 'dec3', 'dmlp', 'chnl', 'chan', 'srat', 'pcmC', 'wave'];
            }
            while ($at + 8 <= $end) {
                $s = $u32($at); $type = substr($d, $at + 4, 4);
                if ($s < 8 || $s > $end - $at) break;
                if (!in_array($type, $known, true)) $blank($at, 8, $s);
                elseif ($type === 'wave') for ($q = $at + 8; $q + 8 <= $at + $s; $q += $w) {
                    if (($w = $u32($q)) < 8 || $w > $at + $s - $q) { $zero($q, $at + $s - $q); break; }
                    if (!in_array(substr($d, $q + 4, 4), ['frma', 'mp4a', 'alac', 'esds', 'enda', "\0\0\0\0"], true)) $blank($q, 8, $w);
                }
                $at += $s;
            }
            if ($at < $end && trim(substr($d, $at, $end - $at), "\0") !== '') return null;   // unlesbarer Rest: nicht raten, ablehnen
        }
    }
    if (!$video) return null;
    $av = fn(int $id): bool => isset($kept[$id]);

    // Bytes, die zu Bild oder Ton gehören
    $keep = [];
    foreach ($tracks as $id => $t) {
        if (!$av($id) || !$t['sizes']) continue;
        $s = 0; $total = count($t['sizes']);
        $j = -1; $runs = count($t['stsc']);   // stsc ist aufsteigend: ein mitlaufender Zeiger genügt
        for ($i = 1; $i < $runs; $i++) if ($t['stsc'][$i][0] <= $t['stsc'][$i - 1][0]) return null;
        foreach ($t['chunks'] as $c => $off) {
            while ($j + 1 < $runs && $t['stsc'][$j + 1][0] <= $c + 1) $j++;
            $per = $j < 0 ? 0 : $t['stsc'][$j][1];
            if ($per < 1 || $per > $total - $s) return null;
            $len = 0;
            for ($i = 0; $i < $per; $i++) $len += $t['sizes'][$s++];
            if ($off < 0 || $off > $n - $len) return null;
            $keep[] = [$off, $off + $len];
        }
        if ($s !== $total) return null;
    }
    foreach ($frags as [$moof, $trafs]) {
        $prevEnd = $moof;
        foreach ($trafs as $i => $tr) {
            $h = $tr['tfhd'];
            if (!$h || !isset($tracks[$h['id']])) return null;
            $base = $h['base'] ?? ($h['moofbase'] || $i === 0 ? $moof : $prevEnd);
            $at = $base;
            foreach ($tr['runs'] as $r) {
                if ($r['off'] !== null) $at = $base + $r['off'];
                $len = $r['sizes'] !== null ? array_sum($r['sizes']) : $r['n'] * ($h['size'] ?? $trex[$h['id']] ?? 0);
                if ($len > 0) {
                    if ($at < 0 || $at > $n - $len) return null;
                    if ($av($h['id'])) $keep[] = [$at, $at + $len];
                    $at += $len;
                } elseif ($r['n'] > 0) return null;
            }
            $prevEnd = $at;
        }
    }
    if (!$keep) return null;
    sort($keep);

    // in „mdat“ alles übrige nullen (in einem Durchgang, damit auch viele kleine Lücken schnell gehen)
    $out = ''; $done = 0; $k = 0; $count = count($keep);
    foreach ($mdat as [$from, $to]) {
        $out .= substr($d, $done, $from - $done);
        $at = $from;
        while ($at < $to) {
            while ($k < $count && $keep[$k][1] <= $at) $k++;
            $s = $k < $count ? max($at, min($to, $keep[$k][0])) : $to;
            if ($s > $at) { $out .= str_repeat("\0", $s - $at); $at = $s; continue; }
            $stop = min($to, $keep[$k][1]);
            $out .= substr($d, $at, $stop - $at);
            $at = $stop;
        }
        $done = $to;
    }
    return $out . substr($d, $done);
}
/** Blob hochladen → Verweis für den Datensatz */
function gsw_blob(array $ctx, string $bytes, string $mime): array {
    $j = atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.uploadBlob', [], $bytes, $mime);
    $b = $j['blob'] ?? null;
    if (!is_array($b) || !isset($b['ref']['$link'])) throw new AtpcError('Der Server hat die Datei nicht angenommen.');
    return $b;
}

// ---------------------------------------------------------------- Linkkarte
/** Seite nur vom Server abrufen (SSRF-Schutz, Größen- und Zeitgrenze) → ['uri', 'title', 'description', 'image' (Adresse)] */
function gsw_card(string $url): array {
    if (!gsw_url_ok($url)) throw new AtpcError('Bitte eine vollständige Adresse mit http(s) angeben.');
    $o = ['redirects' => 3, 'max' => 2097152, 'timeout' => 8, 'connect' => 5, 'deadline' => microtime(true) + 12, 'schemes' => ['http', 'https'], 'ports' => [80, 443],
        'headers' => ['Accept: text/html']];
    $r = net_fetch($url, $o);
    if ((int)$r['code'] !== 200 || !str_contains((string)($r['type'] ?? ''), 'html')) throw new AtpcError('Zu dieser Adresse lässt sich keine Karte laden.');
    $html = substr((string)$r['body'], 0, 524288);
    if (preg_match('/charset=["\']?\s*([A-Za-z0-9_-]+)/i', ($r['headers']['content-type'] ?? '') . ' ' . substr($html, 0, 4096), $c) && strcasecmp($c[1], 'utf-8') !== 0
        && in_array(strtoupper($c[1]), array_map('strtoupper', mb_list_encodings()), true)) $html = (string)mb_convert_encoding($html, 'UTF-8', $c[1]);
    $html = mb_scrub($html, 'UTF-8');
    $meta = [];
    preg_match_all('/<meta\b[^>]{0,2000}>/i', $html, $m);
    foreach ($m[0] as $tag) {
        preg_match_all('/([a-zA-Z:_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $a, PREG_SET_ORDER);
        $at = [];
        foreach ($a as $x) $at[strtolower($x[1])] = $x[2] !== '' ? $x[2] : (($x[3] ?? '') !== '' ? $x[3] : ($x[4] ?? ''));
        $k = strtolower($at['property'] ?? $at['name'] ?? '');
        if ($k !== '' && isset($at['content']) && !isset($meta[$k])) $meta[$k] = $at['content'];
    }
    $clean = fn(string $s, int $max) => mb_substr(trim((string)preg_replace('/[\s\p{Cc}]+/u', ' ', html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, $max);
    $title = $meta['og:title'] ?? $meta['twitter:title'] ?? (preg_match('#<title[^>]*>(.{0,1000}?)</title>#is', $html, $t) ? $t[1] : '');
    $img = html_entity_decode((string)($meta['og:image'] ?? $meta['twitter:image'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return ['uri' => $url, 'title' => $clean((string)$title, 300) ?: (string)parse_url($url, PHP_URL_HOST), 'description' => $clean((string)($meta['og:description'] ?? $meta['description'] ?? ''), 1000),
        'image' => $img !== '' ? net_join((string)$r['url'], $img) : ''];
}
/** Vorschaubild der Karte → [jpeg] oder null (eine Karte ohne Bild ist in Ordnung) */
function gsw_card_thumb(string $url): ?string {
    if (!gsw_url_ok($url)) return null;
    $r = net_fetch($url, ['redirects' => 3, 'max' => 5242880, 'timeout' => 8, 'connect' => 5, 'deadline' => microtime(true) + 12, 'schemes' => ['http', 'https'], 'ports' => [80, 443], 'headers' => ['Accept: image/*']]);
    if ((int)$r['code'] !== 200) return null;
    try { return gsw_image_prepare((string)$r['body'], GSW_THUMB_BYTES, 1200)[0]; } catch (AtpcError $e) { return null; }
}

// ---------------------------------------------------------------- Video-Dienst
function gsw_service_token(array $ctx, string $aud, string $lxm, int $ttl): string {
    $t = atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.server.getServiceAuth', ['aud' => $aud, 'lxm' => $lxm, 'exp' => (string)(time() + $ttl)])['token'] ?? '';
    if (!is_string($t) || !preg_match('/^[\x21-\x7e]{1,8000}$/D', $t)) throw new AtpcError('Der Server hat keinen Zugang für den Video-Dienst ausgestellt.');
    return $t;
}
function gsw_video_call(string $method, string $path, array $headers, string $body = '', int $timeout = 20): array {
    $r = net_fetch(GSW_VIDEO_HOST . $path, ['method' => $method, 'headers' => array_merge(['Accept: application/json'], $headers), 'body' => $body, 'redirects' => 0, 'max' => 65536,
        'timeout' => $timeout, 'connect' => 8, 'schemes' => ['https'], 'ports' => [443]]);
    $j = json_decode((string)$r['body'], true);
    return [(int)$r['code'], is_array($j) ? $j : []];
}
function gsw_video_upload(array $ctx, string $bytes): array {
    gsw_need_write($ctx);
    gsw_limit($ctx);
    if (strlen($bytes) > GSW_VIDEO_MAX) throw new AtpcError('Das Video ist zu groß (höchstens 50 MB).');
    $clean = gsw_mp4_clean($bytes);
    if ($clean === null) throw new AtpcError('Dieses Video lässt sich nicht sicher bereinigen (Aufnahmeort, Gerät). Bitte als normales MP4-Video neu speichern.');
    [$code, $lim] = gsw_video_call('GET', '/xrpc/app.bsky.video.getUploadLimits', ['Authorization: Bearer ' . gsw_service_token($ctx, 'did:web:video.bsky.app', 'app.bsky.video.getUploadLimits', 60)]);
    if ($code !== 200) throw new AtpcError('Der Video-Dienst ist gerade nicht erreichbar.');
    if (empty($lim['canUpload'])) throw new AtpcError('Der Video-Dienst nimmt gerade keine Videos von diesem Konto an (Tagesgrenze oder E-Mail nicht bestätigt).');
    $pds = (string)parse_url((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], PHP_URL_HOST);
    $tok = gsw_service_token($ctx, 'did:web:' . $pds, 'com.atproto.repo.uploadBlob', 1800);
    [$code, $j] = gsw_video_call('POST', '/xrpc/app.bsky.video.uploadVideo' . atpc_query(['did' => $ctx['me'], 'name' => bin2hex(random_bytes(6)) . '.mp4']),
        ['Authorization: Bearer ' . $tok, 'Content-Type: video/mp4', 'Content-Length: ' . strlen($clean)], $clean, 180);
    $st = gsw_arr($j['jobStatus'] ?? null) ?: $j;   // „schon hochgeladen“ (409) nennt die Auftragsnummer ohne Hülle
    $job = gsw_str($st['jobId'] ?? '');
    if (!in_array($code, [200, 409], true) || !preg_match('/^[A-Za-z0-9._:-]{1,200}$/D', $job)) throw new AtpcError('Der Video-Dienst hat das Video nicht angenommen.');
    $id = 'v' . bin2hex(random_bytes(16));
    atpc_q('INSERT INTO atpc_pub (user_id, einmal, session_id, data, updated) VALUES (?, ?, ?, ?, ?)', [$ctx['uid'], $id, $ctx['acc'], crypto_encrypt('atproto_draft', ['job' => $job, 'blob' => null]), atpc_now()]);
    return ['ok' => true, 'video' => $id];
}
/** Stand eines Videos dieses Kontos; fertig → Blob merken (der Browser bekommt ihn nie) */
function gsw_video_state(array $ctx, string $id): array {
    $row = preg_match('/^v[0-9a-f]{32}$/D', $id) ? atpc_row('SELECT * FROM atpc_pub WHERE user_id = ? AND einmal = ? AND session_id = ?', [$ctx['uid'], $id, $ctx['acc']]) : null;
    $d = $row ? atpc_decrypt('atproto_draft', (string)$row['data']) : null;
    if (!is_array($d)) throw new AtpcError('Das Video ist nicht mehr da – bitte neu hochladen.');
    if ($d['blob']) return ['state' => 'fertig', 'progress' => 100, 'blob' => $d['blob']];
    [$code, $j] = gsw_video_call('GET', '/xrpc/app.bsky.video.getJobStatus' . atpc_query(['jobId' => $d['job']]), []);
    $st = gsw_arr($j['jobStatus'] ?? null);
    if ($code !== 200 || !$st) return ['state' => 'wartet', 'progress' => 0, 'blob' => null];
    $state = gsw_str($st['state'] ?? '');
    if ($state === 'JOB_STATE_FAILED') return ['state' => 'fehler', 'progress' => 0, 'blob' => null];
    $blob = $st['blob'] ?? null;
    if ($state === 'JOB_STATE_COMPLETED' && is_array($blob) && isset($blob['ref']['$link'])) {
        atpc_q('UPDATE atpc_pub SET data = ?, updated = ? WHERE user_id = ? AND einmal = ?', [crypto_encrypt('atproto_draft', ['job' => $d['job'], 'blob' => $blob]), atpc_now(), $ctx['uid'], $id]);
        return ['state' => 'fertig', 'progress' => 100, 'blob' => $blob];
    }
    return ['state' => 'wartet', 'progress' => max(0, min(99, (int)($st['progress'] ?? 0))), 'blob' => null];
}

// ---------------------------------------------------------------- Beiträge, auf die sich etwas bezieht
/** frisch holen; nur, was auch angezeigt werden darf */
function gsw_target_post(array $ctx, string $uri): array {
    $p = gsw_arr(gsw_arr(gsw_get_fresh($ctx, 'app.bsky.feed.getPosts', ['uris' => [$uri]])['posts'] ?? null)[0] ?? null);
    if (!$p || gsw_str($p['uri'] ?? '') === '' || gsw_str($p['cid'] ?? '') === '' || gsw_post_verdict($p, $ctx) !== 'ok') throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    return $p;
}
function gsw_get_fresh(array $ctx, string $nsid, array $p): array { return atpc_xrpc($ctx['uid'], $ctx['acc'], $nsid, $p, gsla_accept($ctx), true); }
function gsw_strong(array $p): array { return ['uri' => gsw_str($p['uri'] ?? ''), 'cid' => gsw_str($p['cid'] ?? '')]; }
function gsw_now_iso(): string { return gmdate('Y-m-d\TH:i:s.', atpc_now()) . '000Z'; }
/** 'did|rkey' → Beitrags-URI oder '' */
function gsw_ref_in(mixed $v): string {
    if (!is_string($v) || $v === '') return '';
    [$did, $rkey] = explode('|', $v, 2) + [1 => ''];
    return gsw_uri_from(['did' => $did, 'rkey' => $rkey], 'app.bsky.feed.post');
}

// ---------------------------------------------------------------- Reagieren
/** gefällt mir / teilen / folgen: Datensatz anlegen bzw. den eigenen wieder löschen. $rec = rkey aus einer früheren Antwort */
function gsw_toggle_record(array $ctx, string $coll, bool $on, string $existing, array $record, string $rec): array {
    $own = gsw_parts($existing);
    $have = $own && $own[0] === $ctx['me'] && $own[1] === $coll ? $own[2] : '';
    if ($on) {
        if ($have !== '') return ['ok' => true, 'rec' => $have];
        $rkey = atpc_tid();
        atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.createRecord', ['collection' => $coll, 'rkey' => $rkey, 'record' => ['$type' => $coll] + $record + ['createdAt' => gsw_now_iso()]]);
        return ['ok' => true, 'rec' => $rkey];
    }
    $rkey = $rec !== '' && atpc_rkey_ok($rec) ? $rec : $have;
    // immer nur im eigenen Bestand (repo setzt der Kern), nur in dieser Sammlung
    if ($rkey !== '') atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => $coll, 'rkey' => $rkey]);
    return ['ok' => true, 'rec' => ''];
}
function gsw_react(array $ctx, string $act, array $in): array {
    gsw_need_write($ctx);
    $on = ($in['on'] ?? '') === '1';
    $rec = gsw_str($in['rec'] ?? '');
    gsw_limit($ctx);
    // Zurücknehmen mit eigener Kennung braucht den fremden Beitrag nicht (auch wenn er gelöscht oder ausgeblendet ist)
    $coll = ['follow' => 'app.bsky.graph.follow', 'like' => 'app.bsky.feed.like', 'repost' => 'app.bsky.feed.repost'][$act] ?? '';
    if ($coll !== '' && !$on && $rec !== '' && atpc_rkey_ok($rec)) {
        $r = gsw_toggle_record($ctx, $coll, false, '', [], $rec);
        if ($act === 'follow') gsl_follow_forget($ctx, $rec);
        atpc_cache_drop($ctx['acc']);
        return $r;
    }
    if ($act === 'follow') {
        $p = gsw_get_fresh($ctx, 'app.bsky.actor.getProfile', ['actor' => gsw_actor_in($in)]);
        $did = gsw_str($p['did'] ?? '');
        if (!atp_valid_did($did) || $did === $ctx['me']) throw new AtpcError('Unbekannte Aktion.');
        if ($on && gsw_actor_verdict($p, $ctx) !== 'ok') throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
        $r = gsl_follow_one($ctx, $did, $on, fn() => gsw_toggle_record($ctx, 'app.bsky.graph.follow', $on, gsw_str(gsw_arr($p['viewer'] ?? null)['following'] ?? ''), ['subject' => $did], $rec));
        atpc_cache_drop($ctx['acc'], ['getProfile', 'getTimeline']);
        return $r;
    }
    $uri = gsw_uri_from($in, 'app.bsky.feed.post');
    if ($act === 'mute') {
        $p = gsw_target_post($ctx, $uri);
        $root = gsw_str(gsw_arr(gsw_arr(gsw_arr($p['record'] ?? null)['reply'] ?? null)['root'] ?? null)['uri'] ?? '') ?: $uri;
        if (!gsw_parts($root)) $root = $uri;
        atpc_write($ctx['uid'], $ctx['acc'], $on ? 'app.bsky.graph.muteThread' : 'app.bsky.graph.unmuteThread', ['root' => $root]);
        atpc_cache_drop($ctx['acc'], ['getPostThread', 'getPosts', 'listNotifications']);
        return ['ok' => true];
    }
    $p = gsw_target_post($ctx, $uri);
    $v = gsw_arr($p['viewer'] ?? null);
    if ($act === 'bookmark') {
        atpc_write($ctx['uid'], $ctx['acc'], $on ? 'app.bsky.bookmark.createBookmark' : 'app.bsky.bookmark.deleteBookmark', $on ? gsw_strong($p) : ['uri' => $uri]);
        atpc_cache_drop($ctx['acc'], ['getBookmarks', 'getPosts', 'getTimeline', 'getPostThread']);
        return ['ok' => true];
    }
    $r = $act === 'like'
        ? gsw_toggle_record($ctx, 'app.bsky.feed.like', $on, gsw_str($v['like'] ?? ''), ['subject' => gsw_strong($p)], $rec)
        : gsw_toggle_record($ctx, 'app.bsky.feed.repost', $on, gsw_str($v['repost'] ?? ''), ['subject' => gsw_strong($p)], $rec);
    atpc_cache_drop($ctx['acc'], ['getPosts', 'getTimeline', 'getPostThread', 'getAuthorFeed', 'getActorLikes', 'getFeed', 'getListFeed']);
    return $r;
}
/** eigenen Beitrag löschen (samt zugehöriger Antwort-/Zitat-Regel) */
function gsw_delete(array $ctx, array $in): array {
    gsw_need_write($ctx);
    $uri = gsw_uri_from($in, 'app.bsky.feed.post');
    [$did, , $rkey] = gsw_parts($uri);
    if ($did !== $ctx['me']) throw new AtpcError('Nur eigene Beiträge lassen sich löschen.');
    gsw_limit($ctx);
    atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.feed.post', 'rkey' => $rkey]);
    foreach (['app.bsky.feed.threadgate', 'app.bsky.feed.postgate'] as $c)
        try { atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => $c, 'rkey' => $rkey]); } catch (AtpError $e) { /* gab es nicht */ }
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true];
}

// ---------------------------------------------------------------- Aus GhostMedia
/** Beleg aus GhostMedia → frisch geprüftes Bild. $restrict: aus der 18+-Auswahl. → [bytes, quelle, adult, rating] */
function gsw_media_item(array $ctx, string $token, bool $restrict): array {
    require_once __DIR__ . '/medien_webhook.php';
    $pl = mwh_verify($token, $ctx['uid']);
    // nur Quellen, deren Dateien der Server weitergeben darf: keine eigene Ablage, keine Kanäle
    if ($pl === null || !in_array(MWH_SOURCES[$pl['q']] ?? '', ['booru', 'beleg'], true)) throw new AtpcError('Ein Bild ist veraltet oder darf nicht weitergegeben werden – bitte neu auswählen.');
    $adult = $restrict || ($pl['s'] ?? 0) !== 1;
    if ($adult && (!gsw_adult_open($ctx['user']) || !mwh_gate18($ctx['user']))) throw new AtpcError('Für 18+-Kennzeichnungen muss dein 18+-Tor offen sein.', 'blocked');
    try { $f = mwh_prepare($pl, $ctx['user'], $adult); }
    catch (MwhSkip $e) { throw new AtpcError($e->getMessage(), 'blocked'); }
    return [(string)$f['file']['data'], trim(str_replace(['<', '>'], '', (string)$f['source'])), $adult];
}
/** Vorschau für das Fenster: Bilder, Vorschlag mit Quelle/Urheber, 18+-Pflicht */
function gsw_media_info(array $ctx, array $in): array {
    gsw_need_write($ctx);
    $tokens = json_decode(gsw_str($in['tokens'] ?? ''), true);
    if (!is_array($tokens) || !$tokens || count($tokens) > 4) throw new AtpcError('Höchstens 4 Bilder je Beitrag.');
    gsw_limit($ctx);
    $items = []; $src = []; $adult = false;
    foreach ($tokens as $t) {
        [$bytes, $source, $a] = gsw_media_item($ctx, gsw_str($t), ($in['nsfw'] ?? '') === '1');
        $items[] = 'data:image/jpeg;base64,' . base64_encode(gsw_image_prepare($bytes, 60000, 320)[0]);
        if ($source !== '') $src[$source] = $source;
        $adult = $adult || $a;
    }
    return ['ok' => true, 'images' => $items, 'suggestion' => mb_substr(implode("\n", $src), 0, 250), 'adult' => $adult];
}

// ---------------------------------------------------------------- Senden
/** hochgeladene Dateien eines Feldes (img0, img1 …) → Liste der Bytes */
function gsw_files(array $files, string $field, int $max, int $bytes): array {
    $f = $files[$field] ?? null;
    if (!$f) return [];
    $o = [];
    foreach ((array)($f['error'] ?? []) as $i => $err) {
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        $tmp = (string)(((array)$f['tmp_name'])[$i] ?? '');
        if ($err !== UPLOAD_ERR_OK || !gsw_uploaded($tmp) || filesize($tmp) > $bytes) throw new AtpcError('Eine Datei ist zu groß oder kam nicht an.');
        $o[(int)$i] = (string)file_get_contents($tmp);
    }
    if (count($o) > $max) throw new AtpcError('Höchstens ' . $max . ' Bilder je Beitrag.');
    ksort($o);
    return $o;
}
/** Test-Haken: im Kommandozeilen-Test gibt es keine echten Uploads */
function gsw_uploaded(string $tmp): bool { return PHP_SAPI === 'cli' && !empty($GLOBALS['__gsw_files']) ? is_file($tmp) : is_uploaded_file($tmp); }

/** Eingaben prüfen, Dateien hochladen, Datensätze bauen → fertiger Sende-Plan */
function gsw_plan(array $ctx, array $in, array $files): array {
    $parts = json_decode(gsw_str($in['parts'] ?? ''), true);
    if (!is_array($parts) || !$parts || count($parts) > GSW_PARTS_MAX || !array_is_list($parts)) throw new AtpcError('Bitte 1 bis ' . GSW_PARTS_MAX . ' Beiträge schreiben.');
    $labels = array_values(array_intersect(array_keys(GSW_SELF_LABELS), explode(',', gsw_str($in['labels'] ?? ''))));
    $lang = strtolower(trim(gsw_str($in['lang'] ?? '')));
    if ($lang !== '' && !preg_match('/^[a-z]{2,3}$/D', $lang)) throw new AtpcError('Unbekannte Sprache.');
    $replyUri = gsw_ref_in($in['reply'] ?? '');
    $quoteUri = gsw_ref_in($in['quote'] ?? '');

    // 1. alles prüfen, bevor irgendetwas hochgeladen wird
    $work = []; $posts = count($parts); $adultMedia = false;
    foreach ($parts as $i => $p) {
        $p = gsw_arr($p);
        $text = gsw_text_in($p['text'] ?? '');
        $images = gsw_files($files, 'img' . $i, 4, 12582912);
        $alts = array_map(fn($a) => mb_substr(trim(gsw_str($a)), 0, GSW_ALT), array_values(gsw_arr($p['alts'] ?? null)));
        $video = gsw_str($p['video'] ?? '');
        $card = trim(gsw_str($p['card'] ?? ''));
        $media = array_values(array_filter(gsw_arr($p['media'] ?? null), 'is_string'));
        if (count($images) + count($media) > 4) throw new AtpcError('Höchstens 4 Bilder je Beitrag.');
        if ($video !== '' && ($images || $media)) throw new AtpcError('Bilder und Video zusammen gehen nicht.');
        $blob = null;
        if ($video !== '') {
            $s = gsw_video_state($ctx, $video);
            if ($s['state'] !== 'fertig') throw new AtpcError('Das Video ist noch nicht fertig verarbeitet.');
            $blob = $s['blob'];
        }
        $fetched = [];
        foreach ($media as $t) {
            [$bytes, , $a] = gsw_media_item($ctx, $t, ($in['nsfw'] ?? '') === '1');
            $fetched[] = $bytes; $adultMedia = $adultMedia || $a;
        }
        $c = $card !== '' && !$images && !$fetched && $video === '' ? gsw_card($card) : null;
        if ($text === '' && !$images && !$fetched && $video === '' && !$c) throw new AtpcError('Ein Beitrag ist leer.');
        $work[] = ['text' => $text, 'images' => array_merge(array_values($images), $fetched), 'alts' => $alts, 'video' => $blob, 'card' => $c];
    }
    $labels = gsw_media_labels($labels, $adultMedia);
    // Antwort- und Zitat-Ziel zuerst holen: eigener Text und Bezug werden GEMEINSAM geprüft („… for trade“ zu einem Kinderbild)
    $reply = null; $quote = null; $refTexts = []; $refTags = [];
    $ref = function (array $p) use (&$refTexts, &$refTags): void {
        $rec = gsw_arr($p['record'] ?? null);
        $refTexts[] = gsw_str($rec['text'] ?? '');
        array_push($refTexts, ...gsw_embed_texts(gsw_arr($p['embed'] ?? null)));
        array_push($refTags, ...gsw_record_tags($rec));
    };
    if ($replyUri !== '') {
        $p = gsw_target_post($ctx, $replyUri);
        if (!empty(gsw_arr($p['viewer'] ?? null)['replyDisabled'])) throw new AtpcError('Auf diesen Beitrag darfst du nicht antworten.');
        $root = gsw_arr(gsw_arr(gsw_arr($p['record'] ?? null)['reply'] ?? null)['root'] ?? null);
        $reply = ['root' => gsw_parts(gsw_str($root['uri'] ?? '')) && gsw_str($root['cid'] ?? '') !== '' ? ['uri' => $root['uri'], 'cid' => $root['cid']] : gsw_strong($p), 'parent' => gsw_strong($p)];
        $ref($p);
    }
    if ($quoteUri !== '') {
        $p = gsw_target_post($ctx, $quoteUri);
        if (!empty(gsw_arr($p['viewer'] ?? null)['embeddingDisabled'])) throw new AtpcError('Dieser Beitrag darf nicht zitiert werden.');
        if (array_intersect(gsw_post_labels($p, $ctx), GSW_ADULT) && gsw_own_server($ctx)) throw new AtpcError('Auf deinem eigenen GhostSky-Server sind 18+-Inhalte nicht erlaubt.', 'blocked');
        $quote = gsw_strong($p);
        $ref($p);
    }
    $texts = []; $tags = [];
    foreach ($work as $w) {
        $texts[] = $w['text'];
        array_push($texts, ...$w['alts']);
        if ($w['card']) array_push($texts, $w['card']['title'], $w['card']['description'], $w['card']['uri']);
        preg_match_all('/[#＃]([\p{L}\p{M}\p{N}_]+)/u', $w['text'], $m);
        $tags = array_merge($tags, $m[1]);
    }
    gsw_guard_content($ctx, array_merge($texts, $refTexts), array_values(array_unique(array_merge($tags, $refTags))), $labels);
    $gate = gsw_gate_in($ctx, gsw_str($in['gate'] ?? 'all'));
    gsw_limit($ctx, $posts);

    // 2. hochladen und Datensätze bauen
    $resolve = gsw_resolver($ctx);
    $out = [];
    foreach ($work as $i => $w) {
        $rec = ['$type' => 'app.bsky.feed.post', 'text' => $w['text'], 'createdAt' => gsw_now_iso()];
        if ($f = gsw_facets($w['text'], $resolve)) $rec['facets'] = $f;
        if ($lang !== '') $rec['langs'] = [$lang];
        if ($labels) $rec['labels'] = ['$type' => 'com.atproto.label.defs#selfLabels', 'values' => array_map(fn($l) => ['val' => $l], $labels)];
        $embed = null;
        if ($w['images']) {
            $list = [];
            foreach ($w['images'] as $n => $bytes) {
                [$jpg, $wd, $ht] = gsw_image_prepare($bytes);
                $list[] = ['image' => gsw_blob($ctx, $jpg, 'image/jpeg'), 'alt' => $w['alts'][$n] ?? '', 'aspectRatio' => ['width' => $wd, 'height' => $ht]];
            }
            $embed = ['$type' => 'app.bsky.embed.images', 'images' => $list];
        } elseif ($w['video']) $embed = ['$type' => 'app.bsky.embed.video', 'video' => $w['video']] + (($w['alts'][0] ?? '') !== '' ? ['alt' => $w['alts'][0]] : []);
        elseif ($w['card']) {
            $x = ['uri' => $w['card']['uri'], 'title' => $w['card']['title'], 'description' => $w['card']['description']];
            if (($thumb = gsw_card_thumb($w['card']['image'])) !== null) $x['thumb'] = gsw_blob($ctx, $thumb, 'image/jpeg');
            $embed = ['$type' => 'app.bsky.embed.external', 'external' => $x];
        }
        if ($i === 0 && $quote) {
            $q = ['$type' => 'app.bsky.embed.record', 'record' => $quote];
            $embed = $embed ? ['$type' => 'app.bsky.embed.recordWithMedia', 'record' => $q, 'media' => $embed] : $q;
        }
        if ($embed) $rec['embed'] = $embed;
        $out[] = ['rkey' => atpc_tid(), 'record' => $rec, 'tried' => false, 'done' => null];
    }
    return ['kind' => 'post', 'parts' => $out, 'reply' => $reply, 'gate' => $replyUri === '' ? $gate : null, 'gateDone' => false,
        'noQuotes' => ($in['quotes'] ?? '1') === '0', 'draft' => (int)($in['draft'] ?? 0)];
}
/** Aus der 18+-Auswahl ist eine 18+-Kennzeichnung Pflicht: „Nacktheit“ oder „Drastische Bilder“ allein reichen nicht */
function gsw_media_labels(array $labels, bool $adult): array {
    if ($adult && !array_intersect($labels, ['porn', 'sexual'])) $labels[] = 'porn';
    return $labels;
}
/** 'all' → keine Regel (null) · 'none' → niemand · sonst mention,follower,following,list:did|rkey */
function gsw_gate_in(array $ctx, string $v): ?array {
    if ($v === '' || $v === 'all') return null;
    if ($v === 'none') return [];
    $allow = [];
    foreach (array_slice(explode(',', $v), 0, 5) as $x) {
        if (in_array($x, ['mention', 'follower', 'following'], true)) $allow[$x] = ['$type' => 'app.bsky.feed.threadgate#' . $x . 'Rule'];
        elseif (str_starts_with($x, 'list:')) {
            [$did, $rkey] = explode('|', substr($x, 5), 2) + [1 => ''];
            if ($did !== $ctx['me']) throw new AtpcError('Nur eigene Listen.');
            $allow[$x] = ['$type' => 'app.bsky.feed.threadgate#listRule', 'list' => gsw_uri_from(['did' => $did, 'rkey' => $rkey], 'app.bsky.graph.list')];
        } else throw new AtpcError('Unbekannte Aktion.');
    }
    return array_values($allow);
}
/** legt einen Datensatz an; war er beim letzten Versuch vielleicht schon angekommen, wird erst nachgesehen → ['uri', 'cid'] */
function gsw_put(array $ctx, string $coll, string $rkey, array $record, bool $tried): array {
    $uri = 'at://' . $ctx['me'] . '/' . $coll . '/' . $rkey;
    $pds = (string)atpc_load($ctx['uid'], $ctx['acc'])['pds'];
    // "nachsehen ging nicht" ist nie "nicht angekommen": auch Adress- oder Namensfehler zählen als unbekannt
    if ($tried && ($cid = gsw_record_seen($pds, $ctx['me'], $coll, $rkey)) !== '') return ['uri' => $uri, 'cid' => $cid];
    try {
        $j = atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.createRecord', ['collection' => $coll, 'rkey' => $rkey, 'record' => $record]);
        return ['uri' => $uri, 'cid' => gsw_str($j['cid'] ?? '')];
    } catch (AtpcError $e) {
        if (!in_array($e->why, ['unknown', 'denied'], true)) throw $e;
        try { $cid = gsw_record_seen($pds, $ctx['me'], $coll, $rkey); } catch (AtpcError $x) { throw $e; }
        if ($cid !== '') return ['uri' => $uri, 'cid' => $cid];
        throw $e;
    }
}
function gsw_record_seen(string $pds, string $did, string $coll, string $rkey): string {
    try { return atpc_record_cid($pds, $did, $coll, $rkey); }
    catch (AtpcError $e) { throw $e; }
    catch (AtpError $e) { throw new AtpcError('Keine Antwort vom Server – bitte noch einmal versuchen.', 'unknown'); }
}
const GSW_BUSY = 'Wird gerade gesendet – bitte kurz warten.';
const GSW_ALT_STAND = 'alt';   // Sende-Stand nach 2 Tagen: Inhalt weg, Kennung bleibt gesperrt (atpc_purge)
/** Sende-Stand schreiben, nur solange die eigene Sperre gilt; verlängert sie dabei. false = ein anderer hat übernommen. */
function gsw_store(array $ctx, string $once, int &$lock, array $plan): bool {
    $next = max($lock + 1, time() + 300);   // immer ein neuer Wert, MySQL zählt sonst 0 Zeilen
    if (atpc_q('UPDATE atpc_pub SET data = ?, updated = ?, lock_until = ? WHERE user_id = ? AND einmal = ? AND lock_until = ?',
        [crypto_encrypt('atproto_draft', $plan), atpc_now(), $next, $ctx['uid'], $once, $lock])->rowCount() !== 1) return false;
    $lock = $next;
    return true;
}
/** Plan abarbeiten, Stand nach jedem Schritt speichern */
function gsw_run(array $ctx, string $once, array $plan, int &$lock, bool $resuming = false): array {
    $save = function () use (&$plan, &$lock, $ctx, $once): void {   // per Verweis: gespeichert wird der Stand von JETZT
        if (!gsw_store($ctx, $once, $lock, $plan)) throw new AtpcError(GSW_BUSY, 'busy');
    };
    $total = count($plan['parts']);
    $online = 0;
    try {
        foreach ($plan['parts'] as $i => &$part) {
            if (!$part['done']) {
                $rec = $part['record'];
                if ($i === 0 && $plan['reply']) $rec['reply'] = $plan['reply'];
                elseif ($i > 0) $rec['reply'] = ['root' => $plan['reply']['root'] ?? $plan['parts'][0]['done'], 'parent' => $plan['parts'][$i - 1]['done']];
                $tried = $part['tried'];
                $part['tried'] = true; $save();
                $part['done'] = gsw_put($ctx, 'app.bsky.feed.post', $part['rkey'], $rec, $tried);
                $save();
            }
            $online++;
            // Antwort-Regel und Zitat-Sperre gleich nach dem Beitrag: bricht der Thread danach ab, gelten sie schon
            if ($i === 0 && $plan['gate'] !== null && !$plan['gateDone']) {
                $again = !empty($plan['gateTried']);
                $plan['gateTried'] = true; $save();
                gsw_put($ctx, 'app.bsky.feed.threadgate', $part['rkey'], ['$type' => 'app.bsky.feed.threadgate', 'post' => $part['done']['uri'], 'allow' => $plan['gate'], 'createdAt' => $part['record']['createdAt']], $again);
                $plan['gateDone'] = true; $save();
            }
            if ($plan['noQuotes'] && empty($part['noQuotesDone'])) {
                $save();
                gsw_put($ctx, 'app.bsky.feed.postgate', $part['rkey'], ['$type' => 'app.bsky.feed.postgate', 'post' => $part['done']['uri'], 'embeddingRules' => [['$type' => 'app.bsky.feed.postgate#disableRule']], 'createdAt' => $part['record']['createdAt']], true);
                $part['noQuotesDone'] = true; $save();
            }
        }
        unset($part);
    } catch (AtpError $e) {   // auch Fehler der Anmelde-Erneuerung (Namensverzeichnis weg): dann wurde nichts ausgeführt
        unset($part);
        $why = $e instanceof AtpcError ? $e->why : '';
        atpc_cache_drop($ctx['acc']);
        if ($why === 'busy') return ['ok' => false, 'error' => GSW_BUSY, 'why' => $why, 'resume' => true];
        // sicher nichts angekommen: Stand verwerfen, damit ein geänderter Text auch wirklich geändert gesendet wird. Ein schon
        // gespeicherter Stand bleibt aber (er kann Bilder enthalten, die das Fenster nicht mehr hat) – außer der Server lehnt ihn ab.
        $resume = $online > 0 || $why === 'unknown' || ($resuming && $why !== 'denied');
        if ($resume) gsw_store($ctx, $once, $lock, $plan);
        else atpc_q('DELETE FROM atpc_pub WHERE user_id = ? AND einmal = ? AND lock_until = ?', [$ctx['uid'], $once, $lock]);
        $rules = $online === $total;   // alle Beiträge da, es fehlte nur noch eine Regel
        $msg = $rules ? 'Die Beiträge sind online, aber die Antwort- oder Zitat-Regel fehlt noch.' : ($online > 0 ? 'Abgebrochen: ' . $online . ' von ' . $total . ' Beiträgen sind online.' : $e->getMessage());
        // verworfener Stand mit Anhängen: eigene Zeile im Fenster (einzeln, damit sie übersetzt wird)
        $lost = $resuming && !$resume && array_filter(gsw_plan_media($plan), fn($m) => $m['bilder'] || $m['video']) ? ['zusatz' => 'Bilder und Video bitte neu auswählen.'] : [];
        return $lost + ['ok' => false, 'error' => $msg . ($online > 0 ? ' ' . $e->getMessage() : ''), 'why' => $why, 'online' => $online, 'total' => $total, 'resume' => $resume];
    }
    gsw_draft_drop($ctx['uid'], $once, (int)$plan['draft']);
    atpc_cache_drop($ctx['acc']);
    $p = gsw_parts($plan['parts'][0]['done']['uri']);
    return ['ok' => true, 'online' => $total, 'total' => $total, 'did' => $p[0], 'rkey' => $p[2]];
}
/** nach dem Senden: der mitgeschickte Entwurf und jeder mit derselben Kennung */
function gsw_draft_drop(int $uid, string $once, int $id): void {
    foreach (gsw_draft_rows($uid) as $r) {
        $d = (int)$r['id'] === $id ? null : atpc_decrypt('atproto_draft', (string)$r['data']);
        if ((int)$r['id'] === $id || (is_array($d) && ($d['einmal'] ?? '') === $once)) atpc_q('DELETE FROM atpc_draft WHERE id = ? AND user_id = ?', [(int)$r['id'], $uid]);
    }
}
/** Fingerabdruck dessen, was im Formular bestätigt wurde (Text, Bilder, Einstellungen). Wirft nie – Längen prüft gsw_plan(). */
function gsw_input_print(array $in, array $files): string {
    $norm = fn(mixed $v): string => trim(str_replace("\r\n", "\n", gsw_str($v)));
    $parts = [];
    foreach (array_slice(array_values(gsw_arr(json_decode(gsw_str($in['parts'] ?? ''), true))), 0, GSW_PARTS_MAX) as $i => $p) {
        $p = gsw_arr($p);
        $f = $files['img' . $i] ?? [];
        $sums = [];
        foreach ((array)($f['tmp_name'] ?? []) as $tmp) $sums[] = is_string($tmp) && is_file($tmp) ? hash_file('sha256', $tmp) : '';
        $parts[] = [$norm($p['text'] ?? ''), $norm($p['card'] ?? ''), array_values(array_filter(gsw_arr($p['media'] ?? null), 'is_string')),
            $sums, array_map($norm, array_values(gsw_arr($p['alts'] ?? null))), gsw_str($p['video'] ?? '')];
    }
    $o = [$parts];
    foreach (['labels' => '', 'lang' => '', 'gate' => 'all', 'quotes' => '1', 'reply' => '', 'quote' => ''] as $k => $def) $o[] = gsw_str($in[$k] ?? $def);
    return hash('sha256', (string)json_encode($o, JSON_INVALID_UTF8_SUBSTITUTE));
}
/** Wie viel eines gespeicherten Plans ist wirklich online? (fragt bei unklarem Ausgang nach) */
function gsw_plan_online(array $ctx, array $plan): int {
    $pds = (string)atpc_load($ctx['uid'], $ctx['acc'])['pds'];
    $n = 0;
    foreach ($plan['parts'] as $x)
        if ($x['done'] || ($x['tried'] && gsw_record_seen($pds, $ctx['me'], 'app.bsky.feed.post', $x['rkey']) !== '')) $n++;
    return $n;
}
/** Anhänge je Teil eines gespeicherten Plans (zum Anzeigen vor dem Bestätigen) → [['bilder' => n, 'video' => bool]] */
function gsw_plan_media(array $plan): array {
    return array_map(function (array $x): array {
        $e = gsw_arr($x['record']['embed'] ?? null);
        if (($e['$type'] ?? '') === 'app.bsky.embed.recordWithMedia') $e = gsw_arr($e['media'] ?? null);
        return ['bilder' => count(gsw_arr($e['images'] ?? null)), 'video' => ($e['$type'] ?? '') === 'app.bsky.embed.video'];
    }, $plan['parts']);
}
/** '' = kein Stand, sonst der gespeicherte (verschlüsselte) Inhalt oder GSW_ALT_STAND */
function gsw_stand(int $uid, string $once): string {
    return preg_match('/^[0-9a-f]{32}$/D', $once) ? (string)(atpc_row('SELECT data FROM atpc_pub WHERE user_id = ? AND einmal = ?', [$uid, $once])['data'] ?? '') : '';
}
function gsw_publish(array $ctx, array $in, array $files): array {
    gsw_need_write($ctx);
    $once = gsw_str($in['einmal'] ?? '');
    if (!preg_match('/^[0-9a-f]{32}$/D', $once)) throw new AtpcError('Unbekannte Aktion.');
    ignore_user_abort(true);
    @set_time_limit(300);
    // Platz belegen: ein zweites Absenden mit derselben Kennung wartet bzw. setzt fort
    atpc_q('INSERT OR IGNORE INTO atpc_pub (user_id, einmal, session_id, data, updated) VALUES (?, ?, ?, ?, ?)', [$ctx['uid'], $once, $ctx['acc'], '', atpc_now()]);
    $lock = time() + 300 + random_int(0, 99);   // eigener Wert: nur wer ihn hat, darf speichern und freigeben
    if (atpc_q('UPDATE atpc_pub SET lock_until = ? WHERE user_id = ? AND einmal = ? AND lock_until < ?', [$lock, $ctx['uid'], $once, time()])->rowCount() !== 1)
        return ['ok' => false, 'error' => GSW_BUSY, 'why' => 'busy', 'resume' => true];
    $keep = true;   // bis feststeht, dass nichts gespeichert ist, wird der Stand nie verworfen
    try {
        $row = atpc_row('SELECT * FROM atpc_pub WHERE user_id = ? AND einmal = ?', [$ctx['uid'], $once]);
        $data = (string)$row['data'];
        $keep = $data !== '';   // steht VOR allem, was werfen kann
        if ($data === GSW_ALT_STAND) { throw new AtpcError('Sende-Stand abgelaufen – bitte prüfe, was online ist, und schreib dann einen neuen Beitrag.', 'alt'); }
        if ((int)$row['session_id'] !== $ctx['acc']) {
            // dasselbe Bluesky-Konto (DID) neu verbunden: weiter geht's; ein anderes nie. Die Zeile gehört immer zu dieser GhostID.
            $old = $data !== '' ? atpc_decrypt('atproto_draft', $data) : null;
            if ($data !== '' && (!is_array($old) || ($old['did'] ?? '') !== $ctx['me'])) throw new AtpcError('Dieser Beitrag gehört zu einem anderen Konto – bitte dort fortsetzen.', 'konto');
            atpc_q('UPDATE atpc_pub SET session_id = ? WHERE user_id = ? AND einmal = ? AND lock_until = ?', [$ctx['acc'], $ctx['uid'], $once, $lock]);
        }
        $print = gsw_input_print($in, $files);
        $resuming = ($in['weiter'] ?? '') === '1';   // das Fenster steht auf „Fortsetzen“
        // Fortsetzen ohne gespeicherten Stand: nie still neu aufbauen (ein Entwurf behält z. B. keine Bilder)
        if ($data === '' && $resuming) return ['ok' => false, 'why' => 'leer', 'resume' => false,
            'error' => 'Es liegt kein angefangener Sende-Stand vor – von diesem Beitrag ist nichts online. Prüfe den Inhalt (auch Bilder und Video) und klicke dann auf „Senden“.'];
        $plan = null;
        if ($data !== '') {
            $plan = atpc_decrypt('atproto_draft', $data);
            if (!is_array($plan) || ($plan['kind'] ?? '') !== 'post') throw new AtpcError('Unbekannte Aktion.');
            $open = function () use ($plan, $ctx): void {
                foreach ($plan['parts'] as $x) if (array_intersect(array_column($x['record']['labels']['values'] ?? [], 'val'), GSW_ADULT) && !gsw_adult_open($ctx['user'])) throw new AtpcError('Für 18+-Kennzeichnungen muss dein 18+-Tor offen sein.', 'blocked');
            };
            // anderer Inhalt als beim gespeicherten Stand: nie unbemerkt den alten senden
            if (($plan['print'] ?? '') !== $print && gsw_str($in['stand'] ?? '') !== ($plan['print'] ?? '')) {
                $online = gsw_plan_online($ctx, $plan);
                // abgeschickt, Ausgang noch offen: das kann noch ankommen – mit neuen Kennungen gäbe es den Beitrag dann zweimal
                $pending = (bool)array_filter($plan['parts'], fn($x) => $x['tried'] && !$x['done']);
                if ($online > 0 || $resuming || $pending) {
                    $open();   // auch das Anzeigen des Stands braucht das offene Tor
                    return ['ok' => false, 'why' => 'anders', 'resume' => true, 'online' => $online, 'total' => count($plan['parts']), 'stand' => (string)($plan['print'] ?? ''),
                        'texte' => array_map(fn($x) => (string)($x['record']['text'] ?? ''), $plan['parts']), 'anhang' => gsw_plan_media($plan),
                        'error' => $online > 0 ? 'Von diesem Beitrag ist schon etwas online, mit dem Stand vor deiner Änderung. Er steht jetzt wieder im Fenster: „Fortsetzen“ sendet genau diesen Stand zu Ende.'
                            : 'Dein Fenster weicht vom gespeicherten Sende-Stand ab (ein Entwurf behält z. B. keine Bilder vom Gerät). Der gespeicherte Stand steht jetzt im Fenster: „Fortsetzen“ sendet genau diesen.'];
                }
                $plan = null;   // nie etwas abgeschickt und frei abgeschickt: mit dem neuen Inhalt von vorn
                $keep = false;
            }
        }
        if ($plan === null) {
            $plan = gsw_plan($ctx, $in, $files) + ['print' => $print, 'did' => $ctx['me']];
            $data = '';   // neu gebaut, nicht fortgesetzt
            if (strlen((string)json_encode($plan)) > GSW_PLAN_MAX) throw new AtpcError('Der Thread ist zu umfangreich – bitte aufteilen.');
            if (!gsw_store($ctx, $once, $lock, $plan)) return ['ok' => false, 'error' => GSW_BUSY, 'why' => 'busy', 'resume' => true];
            $keep = true;
        } else $open();
        if ((int)($in['draft'] ?? 0) > 0) $plan['draft'] = (int)$in['draft'];   // Entwurf kann erst nach dem ersten Versuch entstanden sein
        return gsw_run($ctx, $once, $plan, $lock, $data !== '');
    } finally {
        if (!$keep) atpc_q('DELETE FROM atpc_pub WHERE user_id = ? AND einmal = ? AND lock_until = ?', [$ctx['uid'], $once, $lock]);   // nichts gesendet: korrigieren und neu absenden
        else atpc_q('UPDATE atpc_pub SET lock_until = 0 WHERE user_id = ? AND einmal = ? AND lock_until = ?', [$ctx['uid'], $once, $lock]);
    }
}

// ---------------------------------------------------------------- Übersetzen vor dem Absenden (nur Vorschlag)
function gsw_suggest(array $ctx, array $in): array {
    if (!$ctx['translate']) throw new AtpcError('Unbekannte Aktion.');
    $text = gsw_text_in($in['text'] ?? '');
    $lang = strtolower(gsw_str($in['target'] ?? 'en'));
    if ($text === '' || !preg_match('/^[a-z]{2}$/D', $lang)) throw new AtpcError('Bitte zuerst einen Text schreiben.');
    // alles 18+-Nahe (Kennzeichnung, Bilder aus der 18+-Auswahl, 18+-Bezug) bleibt auf dem eigenen Server
    $priv = array_intersect(explode(',', gsw_str($in['labels'] ?? '')), GSW_ADULT) || ($in['nsfw'] ?? '') === '1';
    $texts = [$text]; $tags = [];
    foreach (['reply', 'quote'] as $k) {
        if (($uri = gsw_ref_in($in[$k] ?? '')) === '') continue;
        try { $p = gsw_arr(gsw_arr(gsw_get($ctx, 'app.bsky.feed.getPosts', ['uris' => [$uri]])['posts'] ?? null)[0] ?? null); }
        catch (AtpError $e) { $p = []; }
        if (!$p) { $priv = true; continue; }   // Bezug unbekannt: vorsichtshalber nur eigener Server
        $rec = gsw_arr($p['record'] ?? null);
        $priv = $priv || array_intersect(gsw_post_labels($p, $ctx), GSW_ADULT);
        array_push($texts, gsw_str($rec['text'] ?? ''), ...gsw_embed_texts(gsw_arr($p['embed'] ?? null)));
        array_push($tags, ...gsw_record_tags($rec));
    }
    $all = array_values(array_filter(array_merge($texts, $tags), fn($x) => trim((string)$x) !== ''));
    foreach (array_merge($all, count($all) > 1 ? [implode("\n", $all), implode(' ', $all)] : []) as $s) if (sb_blocked((string)$s)) throw new AtpcError(GSW_NOT_SENT, 'blocked');
    $priv = $priv || gsw_adult_words(implode(' ', $all));
    try { $r = gt_translate($ctx['user'], ['text' => $text, 'target' => gsw_translate_target($lang), 'source' => '', 'zweck' => $priv ? 'privat' : 'veroeffentlichen',
        'provider' => !$priv && function_exists('gt_plan') ? 'auto' : 'libre']); }
    catch (GtError $e) { throw new AtpcError($e->getMessage()); }
    return ['ok' => true, 'text' => (string)$r['text']];
}

// ---------------------------------------------------------------- Entwürfe (nur auf unserem Server, verschlüsselt)
/** nur bekannte Felder; Bilder von der Festplatte werden nicht gespeichert, aus GhostMedia nur die Belege */
function gsw_draft_clean(array $d): array {
    $str = fn(mixed $v, int $max) => mb_substr(mb_scrub(gsw_str($v), 'UTF-8'), 0, $max);
    $parts = [];
    foreach (array_slice(array_values(gsw_arr($d['parts'] ?? null)), 0, GSW_PARTS_MAX) as $p) {
        $p = gsw_arr($p);
        $parts[] = ['text' => $str($p['text'] ?? '', 1000), 'card' => $str($p['card'] ?? '', 2000),
            'media' => array_values(array_map(fn($t) => $str($t, 12000), array_slice(array_filter(gsw_arr($p['media'] ?? null), 'is_string'), 0, 4)))];
    }
    return ['parts' => $parts ?: [['text' => '', 'card' => '', 'media' => []]], 'labels' => $str($d['labels'] ?? '', 100), 'lang' => $str($d['lang'] ?? '', 3),
        'gate' => $str($d['gate'] ?? 'all', 600), 'quotes' => ($d['quotes'] ?? '1') === '0' ? '0' : '1', 'reply' => $str($d['reply'] ?? '', 300), 'quote' => $str($d['quote'] ?? '', 300),
        'nsfw' => ($d['nsfw'] ?? '') === '1' ? '1' : '',
        // Kennung des Fensters: wer denselben Entwurf lädt, sendet unter derselben Kennung (nie doppelt)
        'einmal' => preg_match('/^[0-9a-f]{32}$/D', gsw_str($d['einmal'] ?? '')) ? $d['einmal'] : ''];
}
function gsw_draft_rows(int $uid): array { return atpc_q('SELECT id, data, updated FROM atpc_draft WHERE user_id = ? ORDER BY updated DESC, id DESC', [$uid])->fetchAll(PDO::FETCH_ASSOC); }
function gsw_drafts(array $u, string $act, array $in): array {
    $uid = (int)$u['id'];
    $id = (int)($in['id'] ?? 0);
    if ($act === 'draft_delete') { atpc_q('DELETE FROM atpc_draft WHERE id = ? AND user_id = ?', [$id, $uid]); return ['ok' => true]; }
    if ($act === 'draft_save') {
        $d = gsw_draft_clean(gsw_arr(json_decode(gsw_str($in['data'] ?? ''), true)));
        // gibt es zur Kennung einen Sende-Stand, bleibt der Entwurf auch ohne Text: nur über ihn kommt man an den Stand mit Bild zurück
        $empty = !array_filter($d['parts'], fn($p) => trim($p['text']) !== '' || $p['card'] !== '' || $p['media']) && in_array(gsw_stand($uid, $d['einmal']), ['', GSW_ALT_STAND], true);
        if ($empty) { if ($id) atpc_q('DELETE FROM atpc_draft WHERE id = ? AND user_id = ?', [$id, $uid]); return ['ok' => true, 'id' => 0]; }
        if (strlen((string)json_encode($d)) > GSW_PLAN_MAX) throw new AtpcError('Der Entwurf ist zu umfangreich.');
        $enc = crypto_encrypt('atproto_draft', $d);
        if ($id && atpc_row('SELECT id FROM atpc_draft WHERE id = ? AND user_id = ?', [$id, $uid])) { atpc_q('UPDATE atpc_draft SET data = ?, updated = ? WHERE id = ? AND user_id = ?', [$enc, atpc_now(), $id, $uid]); return ['ok' => true, 'id' => $id]; }
        if ((int)atpc_row('SELECT COUNT(*) AS n FROM atpc_draft WHERE user_id = ?', [$uid])['n'] >= GSW_DRAFTS) throw new AtpcError('Höchstens ' . GSW_DRAFTS . ' Entwürfe – bitte alte löschen.');
        atpc_q('INSERT INTO atpc_draft (user_id, data, updated) VALUES (?, ?, ?)', [$uid, $enc, atpc_now()]);
        return ['ok' => true, 'id' => (int)site_db()->lastInsertId()];
    }
    $open = gsw_adult_open($u);   // bei geschlossenem 18+-Tor wird von 18+-Entwürfen nichts gezeigt
    if ($act === 'draft_load') {
        $r = atpc_row('SELECT data FROM atpc_draft WHERE id = ? AND user_id = ?', [$id, $uid]);
        $d = $r ? atpc_decrypt('atproto_draft', (string)$r['data']) : null;
        if (!is_array($d)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
        if (!$open && gsw_draft_adult($d)) throw new AtpcError('Für 18+-Entwürfe muss dein 18+-Tor offen sein.', 'blocked');
        $st = gsw_stand($uid, (string)($d['einmal'] ?? ''));
        if ($st === GSW_ALT_STAND) {
            $d['einmal'] = '';
            return ['ok' => true, 'id' => $id, 'data' => $d, 'stand' => false, 'hinweis' => 'Sende-Stand abgelaufen – bitte prüfe, was von diesem Entwurf schon online ist.'];
        }
        return ['ok' => true, 'id' => $id, 'data' => $d, 'stand' => $st !== ''];
    }
    $html = '';
    foreach (gsw_draft_rows($uid) as $r) {
        $d = atpc_decrypt('atproto_draft', (string)$r['data']);
        if (!is_array($d)) continue;
        $hide = !$open && gsw_draft_adult($d);
        $html .= '<article class="gsw-row"><div>' . ($hide ? '<p>18+-Entwurf</p>' : '<p data-no-i18n>' . e(mb_substr((string)($d['parts'][0]['text'] ?? ''), 0, 120)) . '</p>') . '<div class="gsw-when">' . e(date('d.m.Y H:i', (int)$r['updated'])) . '</div>'
            . ($hide ? '' : '<button type="button" class="gsw-act gsw-draft-open" data-id="' . (int)$r['id'] . '">' . gn_ui('bearbeiten') . ' <span>Weiterschreiben</span></button>')
            . '<button type="button" class="gsw-act gsw-draft-del" data-id="' . (int)$r['id'] . '">' . gn_ui('loeschen') . ' <span>Löschen</span></button></div></article>';
    }
    return ['ok' => true, 'title' => 'Entwürfe', 'head' => '<h2>Entwürfe</h2><p class="gsw-note">Verschlüsselt auf unserem Server. Bilder von deinem Gerät werden nicht mitgespeichert.</p>', 'items' => $html !== '' ? $html : gsw_note('Noch keine Entwürfe.'), 'next' => null];
}
function gsw_draft_adult(array $d): bool {
    return array_intersect(explode(',', (string)($d['labels'] ?? '')), GSW_ADULT) || !empty($d['nsfw']) || gsw_adult_words(implode(' ', array_column($d['parts'] ?? [], 'text')));
}
/** Datenexport: eigene Entwürfe; mit 18+-Kennzeichnung nur Zeitpunkt (18+-Trennung, der Text bleibt in GhostSky) */
function gsw_draft_export(int $uid): array {
    $o = [];
    foreach (gsw_draft_rows($uid) as $r) {
        $d = atpc_decrypt('atproto_draft', (string)$r['data']);
        if (!is_array($d)) continue;
        $o[] = ['geaendert' => date('c', (int)$r['updated'])] + (gsw_draft_adult($d) ? ['hinweis' => '18+ – Text nur in GhostSky'] : ['texte' => array_column($d['parts'], 'text')]);
    }
    return $o;
}

/** Schreib-Aktionen (Aufrufer hat gsw_may, Anmeldung und CSRF geprüft). Unbekannte Namen → null. */
function gsw_write_api(array $u, string $act, array $in, array $files = []): ?array {
    if (!in_array($act, GSP_ACTS, true) && !in_array($act, GSL_ACTS, true) && !in_array($act, ['like', 'repost', 'bookmark', 'follow', 'mute', 'delete', 'publish', 'video', 'videostatus', 'card', 'medien', 'vorschlag', 'drafts', 'draft_save', 'draft_load', 'draft_delete', 'seen', 'notify_prefs', 'bell', 'push_prefs'], true)) return null;
    // beim Senden sagt JEDE Fehlerantwort, ob ein Sende-Stand mit Inhalt da ist (dann bleibt der Text fest)
    $r = gsw_write_run($u, $act, $in, $files);
    if ($act === 'publish' && empty($r['ok']) && !isset($r['resume'])) {
        try { $st = gsw_stand((int)$u['id'], gsw_str($in['einmal'] ?? '')); $r['resume'] = $st !== '' && $st !== GSW_ALT_STAND; }
        catch (Throwable $e) {}   // unbekannt: Feld weglassen, der Browser ändert dann nichts
    }
    return $r;
}
function gsw_write_run(array $u, string $act, array $in, array $files): array {
    try {
        if ($act === 'drafts' || str_starts_with($act, 'draft_')) return gsw_drafts($u, $act, $in);
        $acc = gsw_account((int)$u['id']);
        if (!$acc) return ['ok' => false, 'error' => 'Noch kein Konto verbunden.'];
        // die Seite nennt das Konto, das sie anzeigt: nie unter einem inzwischen gewechselten senden
        if ($act !== 'vorschlag' && (int)($in['konto'] ?? 0) !== $acc) return ['ok' => false, 'error' => 'Konto wurde gewechselt – bitte Seite neu laden.', 'why' => 'konto'];
        $ctx = gsw_ctx($u, $acc);
        require_once __DIR__ . '/ghostsky_notify.php';
        // „gesehen“ und GhostPush-Wahl gehen auch mit „Nur lesen“: dann wird nur auf unserem Server gemerkt
        if (!in_array($act, ['vorschlag', 'seen', 'push_prefs'], true)) gsw_need_write($ctx);
        $ordActs = array_merge(GSP_ACTS, GSL_ACTS);
        if (in_array($act, $ordActs, true) && !$ctx['ord']) return ['ok' => false, 'why' => 'ord', 'error' => 'Dafür fehlt die Berechtigung „Profil und Ordnung“ dieser Verbindung.', 'allow' => gsp_allow_form($ctx)];
        $r = match ($act) {
            'muteactor' => gsp_mute_actor($ctx, $in), 'blockactor' => gsp_block_actor($ctx, $in), 'hidepost' => gsp_hide_post($ctx, $in), 'report' => gsp_report($ctx, $in),
            'hidden_trim' => gsp_hidden_trim($ctx, $in), 'word_save' => gsp_word_save($ctx, $in), 'word_delete' => gsp_word_delete($ctx, $in), 'profile_save' => gsp_profile_save($ctx, $in, $files), 'pinpost' => gsp_pin_post($ctx, $in),
            'feed_pin', 'feed_move', 'feed_remove', 'feed_add' => gsp_feed_change($ctx, $act, $in),
            'list_save' => gsl_list_save($ctx, $in, $files), 'list_delete' => gsl_list_delete($ctx, $in), 'member' => gsl_member($ctx, $in),
            'list_mute' => gsl_list_mute($ctx, $in), 'list_block' => gsl_list_block($ctx, $in), 'pack_save' => gsl_pack_save($ctx, $in), 'pack_delete' => gsl_pack_delete($ctx, $in),
            'followplan' => gsl_followplan($ctx, $in), 'followall' => gsl_followall($ctx, $in),
            'labeler_set' => gsla_labeler_set($ctx, $in), 'label_set' => gsla_label_set($ctx, $in), 'live_set' => gsv_set($ctx, $in), 'live_end' => gsv_end_live($ctx),
            'seen' => gsn_seen($ctx, $in),
            'notify_prefs' => gsn_prefs_save($ctx, $in),
            'bell' => gsn_bell($ctx, $in),
            'push_prefs' => gsn_push_save($ctx, $in),
            'like', 'repost', 'bookmark', 'follow', 'mute' => gsw_react($ctx, $act, $in),
            'delete' => gsw_delete($ctx, $in),
            'publish' => gsw_publish($ctx, $in, $files),
            'video' => gsw_video_upload($ctx, (string)(gsw_files($files, 'video', 1, GSW_VIDEO_MAX)[0] ?? '')),
            'videostatus' => ['ok' => true] + array_diff_key(gsw_video_state($ctx, gsw_str($in['video'] ?? '')), ['blob' => 0]),
            'card' => (function () use ($ctx, $in) { gsw_limit($ctx); $c = gsw_card(trim(gsw_str($in['url'] ?? ''))); gsw_guard_content($ctx, [$c['title'], $c['description'], $c['uri']], [], []); return ['ok' => true, 'title' => $c['title'], 'description' => $c['description']]; })(),
            'medien' => gsw_media_info($ctx, $in),
            'vorschlag' => gsw_suggest($ctx, $in),
        };
        // nur Senden, Löschen und Einstellungen ins Protokoll (Reaktionen wären bis zu 30 Zeilen je Minute)
        if (!empty($r['ok']) && in_array($act, array_merge(['delete', 'publish', 'notify_prefs', 'push_prefs'], array_diff($ordActs, ['followplan'])), true)) gsw_log($u, 'info');
        return $r;
    } catch (AtpcError $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'why' => $e->why];
    } catch (AtpError $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('ghostsky: ' . $act . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
        return ['ok' => false, 'error' => 'Interner Fehler – bitte später erneut versuchen.'];
    }
}
