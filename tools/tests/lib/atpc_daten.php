<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Ausgedachte Inhalte der Attrappe (Form wie app.bsky.*) – nichts davon ist echt. */
const AF_CDN = 'https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:cccccccccccccccccccccccc/';
function af_actor(string $did, string $handle, string $name, array $x = []): array {
    return $x + ['did' => $did, 'handle' => $handle, 'displayName' => $name, 'avatar' => AF_CDN . 'av-' . substr($handle, 0, 4) . '@jpeg', 'labels' => [], 'viewer' => []];
}
function af_post(string $rkey, array $author, string $text, array $x = []): array {
    $rec = ['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => '2027-01-01T12:00:00Z'] + ($x['record'] ?? []);
    unset($x['record']);
    return $x + ['uri' => 'at://' . $author['did'] . '/app.bsky.feed.post/' . $rkey, 'cid' => 'bafy' . $rkey, 'author' => $author, 'record' => $rec, 'replyCount' => 2, 'repostCount' => 1, 'likeCount' => 7, 'quoteCount' => 0, 'viewer' => [], 'labels' => [], 'indexedAt' => '2027-01-01T12:00:00Z'];
}
function af_label(string $val, string $src = 'did:plc:ar7c4by46qjdydhdevvrndac'): array { return ['src' => $src, 'uri' => 'at://x', 'val' => $val, 'cts' => '2027-01-01T00:00:00Z']; }
function af_facet(string $text, string $part, array $feature): array {
    $a = strpos($text, $part);
    return ['index' => ['byteStart' => $a, 'byteEnd' => $a + strlen($part)], 'features' => [$feature]];
}
function af_posts(): array {
    $alice = af_actor(AF_DID, AF_HANDLE, 'Alice Beispiel');
    $bert = af_actor(AF_DID2, AF_HANDLE2, 'Bert <Fuchs>');
    $t = 'Grüße 🦊 aus München – siehe https://beispiel.de/a?x=1&y=2 @bert.beispiel.de #flauschig <script>alert(1)</script>';
    $p1 = af_post('p1', $alice, $t, ['record' => ['facets' => [
        af_facet($t, 'https://beispiel.de/a?x=1&y=2', ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://beispiel.de/a?x=1&y=2']),
        af_facet($t, '@bert.beispiel.de', ['$type' => 'app.bsky.richtext.facet#mention', 'did' => AF_DID2]),
        af_facet($t, '#flauschig', ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'flauschig']),
        ['index' => ['byteStart' => 3, 'byteEnd' => 5], 'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'javascript:alert(1)']]],
    ]], 'embed' => ['$type' => 'app.bsky.embed.images#view', 'images' => [
        ['thumb' => AF_CDN . 'bild1@jpeg', 'fullsize' => AF_CDN . 'gross1@jpeg', 'alt' => 'Ein Fuchs auf einer Wiese"><img src=x onerror=alert(1)>'],
        ['thumb' => 'https://boese.beispiel.de/x.jpg', 'fullsize' => 'javascript:alert(1)', 'alt' => 'fremder Rechner']]]]);
    $p2 = af_post('p2', $bert, 'Ein Video und eine Karte', ['embed' => ['$type' => 'app.bsky.embed.video#view', 'playlist' => 'https://video.bsky.app/watch/did/x/playlist.m3u8', 'thumbnail' => 'https://video.bsky.app/watch/did/x/thumbnail.jpg', 'alt' => 'Video']]);
    $p3 = af_post('p3', $alice, 'Mit Zitat und Link', ['embed' => ['$type' => 'app.bsky.embed.recordWithMedia#view',
        'media' => ['$type' => 'app.bsky.embed.external#view', 'external' => ['uri' => 'javascript:alert(2)', 'title' => 'böse Karte', 'description' => 'x']],
        'record' => ['$type' => 'app.bsky.embed.record#view', 'record' => ['$type' => 'app.bsky.embed.record#viewRecord', 'uri' => 'at://' . AF_DID2 . '/app.bsky.feed.post/q1', 'author' => $bert, 'value' => ['text' => 'Zitierter Text'], 'labels' => [], 'embeds' => []]]]]);
    $adult = af_post('a1', $bert, 'ERWACHSEN-TEXT nackt', ['labels' => [af_label('porn')]]);
    $self = af_post('a2', $bert, 'SELBST-TEXT', ['record' => ['labels' => ['$type' => 'com.atproto.label.defs#selfLabels', 'values' => [['val' => 'nudity']]]]]);
    $minor = af_post('m1', $bert, 'SCHUTZ-TEXT loli', ['labels' => [af_label('sexual')]]);
    $takedown = af_post('t1', $bert, 'WEG-TEXT', ['labels' => [af_label('!takedown')]]);
    $hide = af_post('h1', $bert, 'VERSTECKT-TEXT', ['labels' => [af_label('!hide')]]);
    $muted = af_post('s1', af_actor(AF_DID2, AF_HANDLE2, 'Stumm', ['viewer' => ['muted' => true]]), 'STUMM-TEXT');
    $blocked = af_post('b1', af_actor(AF_DID2, AF_HANDLE2, 'Block', ['viewer' => ['blockedBy' => true]]), 'BLOCK-TEXT');
    $badge = af_post('k1', af_actor(AF_DID, AF_HANDLE, 'Alice Beispiel', ['labels' => [af_label('furry', 'did:plc:dddddddddddddddddddddddd'), af_label('furry', 'did:plc:eeeeeeeeeeeeeeeeeeeeeeee')]]), 'Mit Abzeichen', ['labels' => [af_label('!no-unauthenticated')]]);
    return compact('p1', 'p2', 'p3', 'adult', 'self', 'minor', 'takedown', 'hide', 'muted', 'blocked', 'badge');
}
/** die Antwort aus den Mitteilungen */
function af_antwort(): array { return af_post('r1', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'Antwort 🦊'); }
/** Mitteilungs-Einstellungen in der Form von app.bsky.notification.defs#preferences */
function af_prefs(): array {
    $f = fn(string $inc, bool $list, bool $push) => ['include' => $inc, 'list' => $list, 'push' => $push];
    $p = ['chat' => ['include' => 'all', 'push' => true]];
    foreach (['follow', 'like', 'likeViaRepost', 'mention', 'quote', 'reply', 'repost', 'repostViaRepost'] as $k) $p[$k] = $f('all', true, true);
    foreach (['starterpackJoined', 'subscribedPost', 'unverified', 'verified'] as $k) $p[$k] = ['list' => true, 'push' => false];
    return $p;
}
/** Video-Dienst: Grenzen, Hochladen (nur mit Dienst-Token des eigenen Servers), Stand */
function af_video(string $method, string $url, array $headers, string $body): array {
    $path = (string)parse_url($url, PHP_URL_PATH);
    $st = af_state();
    if ($path === '/xrpc/app.bsky.video.getUploadLimits') return str_starts_with(af_head($headers, 'Authorization'), 'Bearer DIENST-') ? af_json(['canUpload' => !af_cfg('video_voll')]) : af_json(['error' => 'AuthRequired'], 401);
    if ($method === 'POST' && $path === '/xrpc/app.bsky.video.uploadVideo') {
        $st['video'] = base64_encode($body); af_state($st);
        return af_json(['jobStatus' => ['jobId' => 'job1', 'did' => AF_DID, 'state' => 'JOB_STATE_CREATED']]);
    }
    if ($path === '/xrpc/app.bsky.video.getJobStatus') {
        $st['polls'] = (int)($st['polls'] ?? 0) + 1; af_state($st);
        return $st['polls'] < 3 ? af_json(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_ENCODING', 'progress' => 40]])
            : af_json(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_COMPLETED', 'blob' => ['$type' => 'blob', 'ref' => ['$link' => 'bafvideo'], 'mimeType' => 'video/mp4', 'size' => 10]]]);
    }
    return ['code' => 404, 'headers' => [], 'body' => ''];
}
function af_data(string $nsid, array $q, string $url): ?array {
    $P = af_posts();
    $feed = array_map(fn($p) => ['post' => $p], array_values($P));
    $feed[1]['reason'] = ['$type' => 'app.bsky.feed.defs#reasonRepost', 'by' => af_actor(AF_DID, AF_HANDLE, 'Alice Beispiel'), 'indexedAt' => '2027-01-01T13:00:00Z'];
    $gen = ['uri' => 'at://' . AF_DID2 . '/app.bsky.feed.generator/fuchs', 'displayName' => 'Fuchs-Feed', 'description' => 'Nur Füchse', 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'labels' => []];
    $list = ['uri' => 'at://' . AF_DID . '/app.bsky.graph.list/freunde', 'name' => 'Freunde', 'description' => 'Liste', 'creator' => af_actor(AF_DID, AF_HANDLE, 'Alice'), 'labels' => []];
    $me = af_actor(AF_DID, AF_HANDLE, 'Alice Beispiel', ['description' => "Füchsin 🦊\nZweite Zeile", 'followersCount' => 12, 'followsCount' => 3, 'postsCount' => 44, 'banner' => AF_CDN . 'banner@jpeg']);
    // Verstellungen für einzelne Prüfungen
    if (af_cfg('schutz')) {
        $bert = af_actor(AF_DID2, AF_HANDLE2, 'Bert');
        $sp = fn(string $name, array $labels) => ['$type' => 'app.bsky.graph.defs#starterPackViewBasic', 'uri' => 'at://' . AF_DID2 . '/app.bsky.graph.starterpack/s', 'record' => ['name' => $name], 'creator' => $bert, 'labels' => $labels];
        $quote = fn(array $r) => ['embed' => ['$type' => 'app.bsky.embed.record#view', 'record' => $r]];
        if ($nsid === 'app.bsky.feed.getTimeline') return ['feed' => array_map(fn($p) => ['post' => $p], [
            af_post('u1', $bert, 'OHNE-LABEL #loli #nsfw', ['embed' => ['$type' => 'app.bsky.embed.images#view', 'images' => [['thumb' => AF_CDN . 'u1@jpeg', 'fullsize' => AF_CDN . 'u1@jpeg', 'alt' => '']]]]),
            af_post('u2', $bert, 'HARMLOS my kid is 7 and loves foxes'),
            af_post('u3', $bert, 'Paket A', $quote($sp('loli pack', []))),
            af_post('u4', $bert, 'Paket B', $quote($sp('PAKET-ERWACHSEN', [af_label('porn')]))),
            af_post('u5', $bert, 'Paket C', $quote($sp('Fuchs-Paket', []))),
            af_post('u6', $bert, 'ZAHLEN', ['repostCount' => [1], 'quoteCount' => 'x', 'likeCount' => null]),
            af_post('u7', $bert, 'UNLESBAR', ['labels' => [af_label('porn') + ['exp' => 'kaputt']]]),
            af_post('u8', $bert, 'EINGEKLAPPT', ['labels' => [af_label('self-harm')]]),
            af_post('u9', $bert, 'NSFW-WERT', ['labels' => [af_label('nsfw')]]),
        ])];
        if ($nsid === 'app.bsky.unspecced.getTrendingTopics') return ['topics' => [['topic' => 'loli nsfw', 'displayName' => 'loli nsfw'], ['topic' => 'Füchse', 'displayName' => 'Füchse']], 'suggested' => []];
    }
    if ($x = af_cfg('posts')) {
        if ($nsid === 'app.bsky.feed.getPosts') return ['posts' => [$x]];
    }
    switch ($nsid) {
        case 'app.bsky.graph.getMutes': return ['mutes' => af_cfg('mutes') ?? []] + (($q['cursor'] ?? '') === '' && af_cfg('mehr') ? ['cursor' => 'm2'] : []);
        case 'app.bsky.graph.getBlocks': return ['blocks' => af_cfg('blocks') ?? []];
        case 'app.bsky.feed.getTimeline':
            return ['feed' => ($q['cursor'] ?? '') === 'seite2' ? [['post' => af_post('z1', af_actor(AF_DID, AF_HANDLE, 'Alice'), 'Zweite Seite')]] : $feed, 'cursor' => ($q['cursor'] ?? '') === '' ? 'seite2' : ''];
        case 'app.bsky.feed.getFeed': case 'app.bsky.feed.getListFeed': case 'app.bsky.feed.getAuthorFeed': case 'app.bsky.feed.getActorLikes':
            return ['feed' => array_slice($feed, 0, 2)];
        case 'app.bsky.actor.getPreferences':
            return ['preferences' => [['$type' => 'app.bsky.actor.defs#savedFeedsPrefV2', 'items' => [
                ['id' => '1', 'type' => 'timeline', 'value' => 'following', 'pinned' => true], ['id' => '2', 'type' => 'feed', 'value' => $gen['uri'], 'pinned' => true],
                ['id' => '3', 'type' => 'list', 'value' => $list['uri'], 'pinned' => true], ['id' => '4', 'type' => 'feed', 'value' => 'at://x/y', 'pinned' => true]]]]];
        case 'app.bsky.feed.getFeedGenerators': return ['feeds' => [$gen]];
        case 'app.bsky.graph.getList': return ['list' => $list, 'items' => [['uri' => 'at://x', 'subject' => af_actor(AF_DID2, AF_HANDLE2, 'Bert', ['description' => 'Fuchs'])]]];
        case 'app.bsky.graph.getLists': return ['lists' => [$list]];
        case 'app.bsky.feed.getActorFeeds': return ['feeds' => [$gen]];
        case 'app.bsky.unspecced.getPopularFeedGenerators': return ['feeds' => [$gen]];
        case 'app.bsky.actor.getProfile':
            $a = (string)($q['actor'] ?? '');
            if ($a === AF_DID || $a === AF_HANDLE) return (af_cfg('me') ?? []) + $me;
            // wie der Server: Stumm- und Block-Angaben folgen dem, was geschrieben wurde
            $viewer = ['following' => 'at://x'];
            if (!empty(af_state()['muted'][AF_DID2])) $viewer['muted'] = true;
            foreach (af_state()['records'] ?? [] as $k => $r) if (str_starts_with($k, 'app.bsky.graph.block/') && ($r['subject'] ?? '') === AF_DID2) $viewer['blocking'] = 'at://' . AF_DID . '/' . $k;
            return (af_cfg('bert') ?? []) + af_actor(AF_DID2, AF_HANDLE2, 'Bert', ['viewer' => (af_cfg('viewer') ?? []) + $viewer, 'followersCount' => 1]);
        case 'app.bsky.actor.searchActors': return ['actors' => [af_actor(AF_DID2, AF_HANDLE2, 'Bert'), af_actor('did:plc:ffffffffffffffffffffffff', 'nackt.beispiel.de', 'ERWACHSEN-KONTO', ['labels' => [af_label('porn')]])]];
        case 'app.bsky.feed.searchPosts': return ['posts' => [$P['p1'], $P['adult']]];
        case 'app.bsky.feed.getPosts':
            preg_match_all('/[?&]uris=([^&]*)/', $url, $m);
            $want = array_map('rawurldecode', $m[1]);
            if (in_array(af_cfg('fail_uri'), $want, true)) return null;   // genau dieses Stück fällt aus
            $found = array_values(array_filter(array_merge(array_values($P), [af_antwort()], af_cfg('extra') ?? []), fn($p) => in_array($p['uri'], $want, true)));
            return ['posts' => $found ?: (af_cfg('notes') === null ? [$P['p1']] : [])];
        case 'app.bsky.feed.getPostThread':
            return str_ends_with((string)($q['uri'] ?? ''), '/gibtsnicht') ? null : ['thread' => ['$type' => 'app.bsky.feed.defs#threadViewPost', 'post' => $P['p1'],
                'parent' => ['$type' => 'app.bsky.feed.defs#notFoundPost', 'uri' => 'at://x', 'notFound' => true],
                'replies' => [['post' => $P['p2'], 'replies' => [['post' => $P['p3']]]], ['$type' => 'app.bsky.feed.defs#blockedPost', 'blocked' => true, 'uri' => 'at://y'], ['post' => $P['adult']]]]];
        case 'app.bsky.bookmark.getBookmarks': return ['bookmarks' => [['item' => $P['p1']], ['item' => ['$type' => 'app.bsky.feed.defs#notFoundPost', 'notFound' => true, 'uri' => 'at://x']]]];
        case 'app.bsky.notification.getPreferences': return ['preferences' => af_prefs()];
        case 'app.bsky.notification.listActivitySubscriptions':
            return ['subscriptions' => [af_actor(AF_DID2, AF_HANDLE2, 'Bert', ['viewer' => ['activitySubscription' => ['post' => true, 'reply' => true]]])]];
        case 'app.bsky.notification.listNotifications':
            if (($notes = af_cfg('notes')) !== null) {
                preg_match_all('/[?&]reasons=([^&]*)/', $url, $m);
                if ($m[1]) $notes = array_values(array_filter($notes, fn($n) => in_array($n['reason'], $m[1], true)));
                // wie die App-Ansicht: gelesen ist nur, was ECHT vor „gesehen bis“ liegt
                if ($seen = af_state()['seenAt'] ?? '') foreach ($notes as &$x) if (is_string($x['indexedAt'] ?? null) && new DateTimeImmutable($seen) > new DateTimeImmutable($x['indexedAt'])) $x['isRead'] = true;
                unset($x);
                return ['notifications' => $notes] + (af_cfg('notes_mehr') ? ['cursor' => 'weiter'] : []);
            }
            return ['notifications' => [
                ['uri' => 'at://' . AF_DID2 . '/app.bsky.feed.like/l1', 'author' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'reason' => 'like', 'reasonSubject' => $P['p1']['uri'], 'record' => [], 'isRead' => false, 'indexedAt' => '2027-01-01T14:00:00Z'],
                ['uri' => af_antwort()['uri'], 'author' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'reason' => 'reply', 'record' => ['text' => 'Antwort 🦊'], 'isRead' => true, 'indexedAt' => '2027-01-01T15:00:00Z']]];
        case 'app.bsky.unspecced.getTrendingTopics': return ['topics' => [['topic' => 'Füchse', 'displayName' => 'Füchse', 'link' => '/search?q=x']], 'suggested' => []];
    }
    return null;
}
