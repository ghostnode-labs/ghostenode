<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Test-Hilfe für die Bluesky-Sicherung: eigene kleine CBOR-/CID-/CAR-Bauteile (Gegenstück zum Leser in inc/modules/sky_sicherung.php). */
function ch(int $major, int $v): string {
    if ($v < 24) return chr($major << 5 | $v);
    foreach ([24 => 'C', 25 => 'n', 26 => 'N', 27 => 'J'] as $info => $f) if ($info === 27 || $v < (1 << (8 << ($info - 24)))) return chr($major << 5 | $info) . pack($f, $v);
    return '';
}
function cb(mixed $v): string {
    if ($v === null) return "\xf6";
    if (is_bool($v)) return $v ? "\xf5" : "\xf4";
    if (is_int($v)) return $v >= 0 ? ch(0, $v) : ch(1, -1 - $v);
    if (is_string($v)) return ch(3, strlen($v)) . $v;
    if ($v instanceof SkysBytes) return ch(2, strlen($v->bin)) . $v->bin;
    if ($v instanceof SkysCid) return ch(6, 42) . ch(2, strlen($v->bin) + 1) . "\0" . $v->bin;
    if (array_is_list($v)) return ch(4, count($v)) . implode('', array_map('cb', $v));
    $o = ch(5, count($v));
    foreach ($v as $k => $x) $o .= cb((string)$k) . cb($x);
    return $o;
}
function cidbin(string $data, int $codec = 0x71): string { return "\x01" . chr($codec) . "\x12\x20" . hash('sha256', $data, true); }
function blobcid(string $data): string { return skys_cid_str(cidbin($data, 0x55)); }
function ref(string $data, string $mime): array { return ['$type' => 'blob', 'ref' => new SkysCid(cidbin($data, 0x55)), 'mimeType' => $mime, 'size' => strlen($data)]; }
function vi(int $v): string { $o = ''; do { $b = $v & 127; $v >>= 7; $o .= chr($v ? $b | 128 : $b); } while ($v); return $o; }
/** [„sammlung/schlüssel“ => Datensatz] → CAR; ab 3 Einträgen mit Unterbäumen (l und t) */
function mkcar(array $records, string $did, string $rev, array $opt = []): string {
    ksort($records, SORT_STRING);
    $blocks = [];
    $put = function (mixed $v) use (&$blocks): SkysCid { $d = cb($v); $c = cidbin($d); $blocks[$c] = $d; return new SkysCid($c); };
    $node = function (array $keys, ?SkysCid $l = null, array $trees = []) use ($records, $put): SkysCid {
        $e = []; $prev = '';
        foreach ($keys as $i => $k) {
            $p = 0; while ($p < min(strlen($prev), strlen($k)) && $prev[$p] === $k[$p]) $p++;
            $e[] = ['p' => $p, 'k' => new SkysBytes(substr($k, $p)), 'v' => $put($records[$k]), 't' => $trees[$i] ?? null];
            $prev = $k;
        }
        return $put(['l' => $l, 'e' => $e]);
    };
    $keys = array_map('strval', array_keys($records));
    if (count($keys) < 3) $tree = $node($keys);
    else $tree = $node([$keys[1]], $node([$keys[0]]), [$node(array_slice($keys, 2))]);
    $commit = $put(['did' => $opt['did'] ?? $did, 'version' => 3, 'data' => $tree, 'rev' => $rev, 'prev' => null, 'sig' => new SkysBytes(str_repeat("\1", 64))]);
    $head = cb(['version' => $opt['version'] ?? 1, 'roots' => [$commit]]);
    $o = vi(strlen($head)) . $head;
    foreach ($blocks as $c => $d) { if (($opt['drop'] ?? '') !== '' && str_contains($d, $opt['drop'])) continue; $o .= vi(36 + strlen($d)) . $c . $d; }
    return $o;
}
function post(string $text, array $extra = []): array { return ['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => '2027-01-01T12:00:00Z'] + $extra; }
function records(int $n, array $extra = []): array { $o = []; for ($i = 0; $i < $n; $i++) $o[sprintf('app.bsky.feed.post/3kaaaaaaaa%03d', $i)] = post("Beitrag $i"); return $o + $extra; }

