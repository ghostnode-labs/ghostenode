<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Attrappe für Listen, Starterpakete, Sperrlisten und Label-Dienste (folgt dem Zustand der Attrappe). Inhalte in $GLOBALS['DB'] (im
 * selben Prozess) bzw. im Zustand unter „db“ (eingebauter Server). Nur ausgedachte Inhalte.
 */
require_once __DIR__ . '/atpc_daten.php';
$GLOBALS['__af_data'] = function (string $nsid, array $q) {
    $st = af_state(); $D = ($GLOBALS['DB'] ?? $st['db'] ?? []) + ['people' => [], 'lists' => [], 'items' => [], 'services' => [], 'starter' => [], 'extra' => []];
    $rec = function (string $coll) use ($st) { $o = []; foreach ($st['records'] ?? [] as $k => $v) if (str_starts_with($k, $coll . '/')) $o[substr($k, strlen($coll) + 1)] = $v; return $o; };
    $me = af_actor(AF_DID, AF_HANDLE, 'Alice Beispiel');
    $all = [$me, af_actor(AF_DID2, AF_HANDLE2, 'Bert')];
    foreach (array_merge($D['people'], $D['extra']) as $p) $all[] = $p;
    $by = []; foreach ($all as $a) { $by[$a['did']] = $a; $by[$a['handle']] = $a; }
    foreach ($rec('app.bsky.graph.follow') as $k => $f) if (isset($by[$f['subject']]) && empty($D['lag'])) { $by[$f['subject']]['viewer']['following'] = 'at://' . AF_DID . '/app.bsky.graph.follow/' . $k; }
    $items = function (string $list) use ($rec, $by, $D) {
        if (isset($D['items'][$list])) return array_map(fn($a, $i) => ['uri' => 'at://x.y/app.bsky.graph.listitem/f' . $i, 'subject' => $by[$a['did']] ?? $a], $D['items'][$list], array_keys($D['items'][$list]));
        $o = []; foreach ($rec('app.bsky.graph.listitem') as $k => $v) if ($v['list'] === $list) $o[] = ['uri' => 'at://' . AF_DID . '/app.bsky.graph.listitem/' . $k, 'subject' => $by[$v['subject']] ?? af_actor($v['subject'], 'x.beispiel.de', 'X')];
        return $o;
    };
    $view = function (string $uri) use ($rec, $me, $items, $D, $st) {
        $p = gsw_parts($uri);
        if (isset($D['lists'][$uri])) $l = $D['lists'][$uri];
        else { $r = $p && $p[0] === AF_DID ? ($rec('app.bsky.graph.list')[$p[2]] ?? null) : null; if (!$r) return null; $l = ['uri' => $uri, 'cid' => 'x', 'creator' => $me, 'name' => $r['name'], 'description' => $r['description'] ?? '', 'purpose' => $r['purpose'], 'labels' => []]; }
        $v = [];
        if (!empty($st['mutedlists'][$uri])) $v['muted'] = true;
        foreach ($rec('app.bsky.graph.listblock') as $k => $b) if ($b['subject'] === $uri) $v['blocked'] = 'at://' . AF_DID . '/app.bsky.graph.listblock/' . $k;
        return ['viewer' => $v, 'listItemCount' => count($items($uri))] + $l;
    };
    $own = function () use ($rec, $view) { $o = []; foreach ($rec('app.bsky.graph.list') as $k => $r) $o[] = $view('at://' . AF_DID . '/app.bsky.graph.list/' . $k); return $o; };
    $pack = function (string $uri) use ($rec, $me, $view, $D, $items) {
        if (isset($D['starter'][$uri])) return $D['starter'][$uri];
        $p = gsw_parts($uri); $r = $p && $p[0] === AF_DID ? ($rec('app.bsky.graph.starterpack')[$p[2]] ?? null) : null;
        return $r ? ['uri' => $uri, 'cid' => 'x', 'record' => $r, 'creator' => $me, 'list' => $view($r['list']) ?? ['uri' => $r['list']], 'listItemCount' => count($items($r['list'])), 'labels' => []] : null;
    };
    switch ($nsid) {
        case 'app.bsky.graph.getList':
            $l = $view((string)$q['list']); if (!$l) return null;
            $all = $items($q['list']); $from = (int)($q['cursor'] ?? 0); $n = (int)($q['limit'] ?? 50);
            return ['list' => $l, 'items' => array_slice($all, $from, $n)] + (count($all) > $from + $n ? ['cursor' => (string)($from + $n)] : []);
        case 'app.bsky.graph.getLists': return ['lists' => ($q['actor'] ?? '') === AF_DID ? $own() : []];
        case 'app.bsky.graph.getListsWithMembership':
            $o = [];
            foreach ($own() as $l) { if ($l['purpose'] === 'app.bsky.graph.defs#referencelist') continue; $e = ['list' => $l]; foreach ($items($l['uri']) as $i) if ($i['subject']['did'] === $q['actor']) $e['listItem'] = ['uri' => $i['uri'], 'subject' => $i['subject']]; $o[] = $e; }
            return ['listsWithMembership' => $o];
        case 'app.bsky.graph.getListMutes': $o = []; foreach (array_keys($st['mutedlists'] ?? []) as $u) if ($v = $view($u)) $o[] = $v; return ['lists' => $o];
        case 'app.bsky.graph.getListBlocks': $o = []; foreach ($rec('app.bsky.graph.listblock') as $b) if ($v = $view($b['subject'])) $o[] = $v; return ['lists' => $o];
        case 'app.bsky.graph.getStarterPack': $s = $pack((string)$q['starterPack']); return $s ? ['starterPack' => $s] : null;
        case 'app.bsky.graph.getActorStarterPacks': $o = []; foreach ($rec('app.bsky.graph.starterpack') as $k => $r) $o[] = $pack('at://' . AF_DID . '/app.bsky.graph.starterpack/' . $k); return ['starterPacks' => $o];
        case 'app.bsky.actor.getProfile': $a = $by[$q['actor'] ?? ''] ?? null; return $a ? array_merge($a, $D['profile'][$a['did']] ?? []) : null;
        case 'app.bsky.labeler.getServices': $o = []; foreach ((array)($q['dids'] ?? []) as $d) if (isset($D['services'][$d])) $o[] = $D['services'][$d]; return ['views' => $o];
    }
    return null;
};
// parse_str kennt wiederholte Namen nicht: dids für getServices selbst lesen
$base = $GLOBALS['__af_data'];
$GLOBALS['__af_data'] = function (string $nsid, array $q) use ($base) {
    if ($nsid === 'app.bsky.labeler.getServices') { $url = (string)end($GLOBALS['FAKE_CALLS']); preg_match_all('/[?&]dids=([^&]+)/', $url, $m); $q['dids'] = array_map('rawurldecode', $m[1]); }
    return $base($nsid, $q);
};
