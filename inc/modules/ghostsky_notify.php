<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 3: Mitteilungen (gruppiert, gelesen, Bluesky-Einstellungen, Glocke je Person) und GhostPush. Eigene Umsetzung;
 * Felder nach den Lexicons app.bsky.notification.* (nur nachgelesen). Gruppiert wird selbst aus listNotifications
 * (getGroupedNotifications wird nicht vorausgesetzt).
 *
 *  - Anzeige durch dieselben Filter wie die Zeitleiste (ghostsky_web.php): Beiträge aus Mitteilungen werden frisch geholt (getPosts) und
 *    mit gsw_post() dargestellt; Weggelassenes wird nur neutral gezählt.
 *  - „Gelesen“: updateSeen nur mit Zeitpunkt der neuesten ANGEZEIGTEN Mitteilung, nur mit Schreib- und Mitteilungs-Recht; sonst bzw.
 *    zusätzlich merkt sich der Server den Stand je Verbindung (atpc_notify.seen_at).
 *  - GhostPush: je Verbindung, Standard aus. Der Hintergrund-Lauf braucht nur das Leserecht (listNotifications), Token-Erneuerung nur über
 *    den Kern (Sperre je Konto). Gespeichert werden nur Wahl, Zeitpunkte und kurze Prüfsummen – nie Namen oder Texte. Gemeldet werden nur
 *    Art und Anzahl; ohne offene Sitzung gilt das 18+-Tor immer als zu.
 */
require_once __DIR__ . '/ghostsky_write.php';
require_once __DIR__ . '/ghostpush.php';

const GSN_MENTIONS = ['mention', 'reply', 'quote'];
/** Arten mit eigenem Beitrag (er wird angezeigt); bei den übrigen steht der betroffene eigene Beitrag darunter */
const GSN_POSTS = ['mention', 'reply', 'quote', 'subscribed-post'];
/** zusammengefasst je Beitrag (follow: alle zusammen) */
const GSN_GROUP = ['like', 'repost', 'like-via-repost', 'repost-via-repost', 'follow'];
/** Art => [Zeichen, Satz für eine Person, Satz für mehrere] */
const GSN_TEXT = [
    'like' => ['herz', 'gefällt dein Beitrag', 'gefällt dein Beitrag'], 'repost' => ['neu-laden', 'hat deinen Beitrag geteilt', 'haben deinen Beitrag geteilt'],
    'follow' => ['person', 'folgt dir', 'folgen dir'], 'mention' => ['chat', 'hat dich erwähnt', 'haben dich erwähnt'], 'reply' => ['chat', 'hat dir geantwortet', 'haben dir geantwortet'],
    'quote' => ['bearbeiten', 'hat dich zitiert', 'haben dich zitiert'], 'subscribed-post' => ['glocke', 'hat etwas Neues gepostet', 'haben etwas Neues gepostet'],
    'starterpack-joined' => ['person', 'ist über dein Starterpaket beigetreten', 'sind über dein Starterpaket beigetreten'],
    'verified' => ['ok', 'hat dich verifiziert', 'haben dich verifiziert'], 'unverified' => ['info', 'hat die Verifizierung zurückgenommen', 'haben die Verifizierung zurückgenommen'],
    'like-via-repost' => ['herz', 'gefällt ein von dir geteilter Beitrag', 'gefällt ein von dir geteilter Beitrag'],
    'repost-via-repost' => ['neu-laden', 'hat einen von dir geteilten Beitrag geteilt', 'haben einen von dir geteilten Beitrag geteilt'],
    'contact-match' => ['person', 'ist auch hier', 'sind auch hier'],
];
/** Bluesky-Einstellungen: Schlüssel => [Name, mit „von wem“] */
const GSN_PREFS = ['reply' => ['Antworten', true], 'mention' => ['Erwähnungen', true], 'quote' => ['Zitate', true], 'like' => ['Gefällt mir', true], 'repost' => ['Geteilt', true],
    'follow' => ['Neue Follower', true], 'likeViaRepost' => ['Gefällt mir auf Geteiltes', true], 'repostViaRepost' => ['Geteiltes weitergeteilt', true],
    'subscribedPost' => ['Abonnierte Beiträge', false], 'starterpackJoined' => ['Beitritt über Starterpaket', false], 'verified' => ['Verifiziert', false], 'unverified' => ['Verifizierung zurückgenommen', false]];
/** GhostPush-Arten: Zählart (GPUSH_SKY_ARTEN) => [Name, Vorgabe an] */
const GSN_PUSH_ARTS = ['r' => ['Antworten', true], 'm' => ['Erwähnungen', true], 'q' => ['Zitate', true], 'a' => ['Abonnierte Beiträge', true],
    'l' => ['Gefällt mir', false], 'p' => ['Geteilt', false], 'f' => ['Neue Follower', false]];
const GSN_PUSH_REASON = ['reply' => 'r', 'mention' => 'm', 'quote' => 'q', 'subscribed-post' => 'a', 'like' => 'l', 'like-via-repost' => 'l', 'repost' => 'p', 'repost-via-repost' => 'p', 'follow' => 'f'];
const GSN_PUSH_EVERY = 300;        // je Verbindung höchstens so oft
const GSN_PUSH_BUDGET = 20;        // Sekunden je Lauf; danach wird nichts Neues mehr angefangen
const GSN_PUSH_BACKOFF = 21600;    // längste Pause nach Fehlern
const GSN_PUSH_MEMORY = 300;       // gemerkte Prüfsummen
const GSN_PUSH_PAGE = 50;
const GSN_SKEW = 60;               // Sekunden, die eine Uhr vorgehen darf; was weiter in der Zukunft liegt, gilt als einmal gesehen

// ---------------------------------------------------------------- Merker
function gsn_row(int $uid, int $acc): array {
    return atpc_row('SELECT * FROM atpc_notify WHERE session_id = ? AND user_id = ?', [$acc, $uid])
        ?? ['session_id' => $acc, 'user_id' => $uid, 'push' => 0, 'arts' => '', 'since' => 0, 'next_at' => 0, 'fails' => 0, 'done' => '[]', 'seen_at' => ''];
}
function gsn_ensure(int $uid, int $acc): void {
    atpc_q("INSERT OR IGNORE INTO atpc_notify (session_id, user_id, done) VALUES (?, ?, '[]')", [$acc, $uid]);
}
/** ISO-Zeitpunkt → Sekunden mit Bruchteil, 0 = unlesbar */
function gsn_ts(string $iso): float {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/D', $iso, $m)) return 0.0;
    $t = strtotime(str_replace($m[1] ?? '', '', $iso));
    return $t ? $t + (float)('0' . ($m[1] ?? '')) : 0.0;
}
function gsn_future(array $n): bool { return gsn_ts(gsw_str($n['indexedAt'] ?? '')) > atpc_now() + GSN_SKEW; }
/** Sekunden mit Bruchteil → ISO-Zeitpunkt in Millisekunden */
function gsn_iso(int $ms): string { return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000); }
/** Ein Zukunfts-Zeitstempel (kaputt oder gefälscht) zählt nach dem ersten Ansehen als gelesen und schiebt nie den eigenen Stand vor */
function gsn_unread(array $n, float $local): bool {
    return empty($n['isRead']) && ($local <= 0 || (!gsn_future($n) && gsn_ts(gsw_str($n['indexedAt'] ?? '')) > $local));
}
/** Person und der in der Mitteilung mitgelieferte Datensatz samt Anhang-Texten dürfen gezeigt bzw. gezählt werden */
function gsn_visible(array $n, array $ctx): bool {
    $a = gsw_arr($n['author'] ?? null);
    $rec = gsw_arr($n['record'] ?? null);
    $p = ['uri' => $n['uri'] ?? '', 'author' => $a, 'record' => $rec, 'labels' => $n['labels'] ?? null, 'embed' => $rec['embed'] ?? null];
    // stumme Wörter und ausgeblendete Beiträge nur dort, wo die Mitteilung selbst ein Beitrag ist
    return $a && gsw_actor_verdict($a, $ctx) === 'ok' && gsw_post_verdict($p, $ctx) === 'ok'
        && !(in_array($n['reason'] ?? '', GSN_POSTS, true) && gsp_muted($p, $ctx));
}
/** eine Seite, auf die angefragte Zahl gekürzt (auch wenn der Server mehr schickt) */
function gsn_cut(array $j, int $limit): array { return array_values(array_filter(array_slice(gsw_arr($j['notifications'] ?? null), 0, $limit), 'is_array')); }
/** → [Mitteilungen, Fortsetzungs-Marke] */
function gsn_list(array $ctx, string $cursor, bool $mentions): array {
    $j = gsw_get($ctx, 'app.bsky.notification.listNotifications', ['limit' => GSW_PAGE, 'cursor' => $cursor] + ($mentions ? ['reasons' => GSN_MENTIONS] : []));
    return [gsn_cut($j, GSW_PAGE), gsw_str($j['cursor'] ?? '')];
}

// ---------------------------------------------------------------- Anzeige
/** Zahl am Menüpunkt: ungelesene der neuesten Seite, die auch angezeigt würden */
function gsn_badge(array $ctx): array {
    [$list, $cursor] = gsn_list($ctx, '', false);
    gsp_mutes($ctx);
    $local = gsn_ts((string)gsn_row($ctx['uid'], $ctx['acc'])['seen_at']);
    $new = array_filter($list, fn($n) => gsn_unread($n, $local));
    $n = count(array_filter($new, fn($x) => gsn_visible($x, $ctx)));
    return ['ok' => true, 'count' => $n, 'more' => $n > 0 && count($new) === count($list) && $cursor !== ''];
}
/** „A“, „A und B“, „A, B und 3 weitere“ */
function gsn_names(array $actors): string {
    $o = array_map('gsw_who', array_slice($actors, 0, 2));
    $rest = count($actors) - 2;
    if ($rest > 0) return implode(', ', $o) . ' <span>und</span> <b>' . $rest . '</b> <span>' . ($rest === 1 ? 'weitere Person' : 'weitere') . '</span>';
    return implode(' <span>und</span> ', $o);
}
/** frische Beiträge zu den Mitteilungen: Adresse => PostView. $partial: ein Teil ließ sich nicht holen */
function gsn_posts(array $ctx, array $uris, ?bool &$partial = null): array {
    $o = [];
    try {
        foreach (atpc_xrpc_list($ctx['uid'], $ctx['acc'], 'app.bsky.feed.getPosts', 'uris', $uris, 'posts', $ctx['accept'], $partial) as $p) if (is_array($p)) $o[gsw_str($p['uri'] ?? '')] = $p;
    } catch (AtpError $e) {   // alles ausgefallen: die Mitteilungen selbst bleiben trotzdem sichtbar
        if ($e instanceof AtpcError && $e->why === 'expired') throw $e;
        $partial = true;
    }
    return $o;
}
/** Knopf „Mitteilungen erlauben“ (gewöhnliches Formular an ghostsky.php, behält Lesen bzw. Schreiben bei) */
function gsn_allow_form(array $ctx, string $why): string {
    $who = $ctx['handle'] !== '' ? $ctx['handle'] : $ctx['me'];
    return '<div class="gsw-allow"><p class="gsw-note">' . e($why) . '</p><form method="post" action="ghostsky.php">' . csrf_field() . '<input type="hidden" name="act" value="connect">'
        . '<input type="hidden" name="handle" value="' . e($who) . '"><input type="hidden" name="mode" value="' . ($ctx['write'] ? 'schreiben' : 'lesen') . '"><input type="hidden" name="mit" value="1">'
        . '<button type="submit" class="btn btn-sm">' . gn_ui('glocke') . ' <span>Mitteilungen erlauben</span></button></form></div>';
}
function gsn_tabs(string $tab): string {
    $t = [];
    foreach (['all' => 'Alles', 'mentions' => 'Erwähnungen', 'subs' => 'Abos', 'settings' => 'Einstellungen'] as $k => $name) $t[] = [$name, 'notifications', ' data-tab="' . $k . '"', $k === $tab, false];
    return '<h2>Mitteilungen</h2>' . gsw_tabs($t, 'Mitteilungen');
}
function gsn_view(array $ctx, array $in): array {
    $tab = gsw_str($in['tab'] ?? '') ?: 'all';
    if ($tab === 'settings') return gsn_view_settings($ctx);
    if ($tab === 'subs') return gsn_view_subs($ctx, $in);
    if ($tab !== 'all' && $tab !== 'mentions') throw new AtpcError('Unbekannte Aktion.');
    $cursor = gsw_cursor($in);
    $mentions = $tab === 'mentions';
    [$all, $after] = gsn_list($ctx, $cursor, $mentions);
    $local = gsn_ts((string)gsn_row($ctx['uid'], $ctx['acc'])['seen_at']);
    $list = []; $uris = [];
    gsp_mutes($ctx);   // einmal laden, gilt für alle Einträge
    foreach ($all as $n) {
        if ($mentions && !in_array($n['reason'] ?? '', GSN_MENTIONS, true)) continue;
        if (!gsn_visible($n, $ctx)) { $ctx['hidden']++; continue; }
        $list[] = $n;
        $u = gsw_str(in_array($n['reason'] ?? '', GSN_POSTS, true) ? ($n['uri'] ?? '') : ($n['reasonSubject'] ?? ''));
        if ((gsw_parts($u)[1] ?? '') === 'app.bsky.feed.post') $uris[$u] = true;
    }
    $posts = gsn_posts($ctx, array_keys($uris), $partial);

    $groups = [];
    foreach ($list as $i => $n) {
        $reason = gsw_str($n['reason'] ?? '');
        $key = in_array($reason, GSN_GROUP, true) ? $reason . '|' . ($reason === 'follow' ? '' : gsw_str($n['reasonSubject'] ?? '')) . '|' . (int)gsn_unread($n, $local) : '#' . $i;
        $groups[$key][] = $n;
    }

    $items = ''; $newest = ''; $mark = false;
    $write = $ctx['write'] && $ctx['mit'] && !gsw_write_blocked();
    foreach ($groups as $group) {
        $n = $group[0];
        $reason = gsw_str($n['reason'] ?? '');
        [$icon, $one, $many] = GSN_TEXT[$reason] ?? ['glocke', 'Mitteilung', 'Mitteilung'];
        $actors = [];
        foreach ($group as $x) $actors[gsw_str(gsw_arr($x['author'] ?? null)['did'] ?? '')] ??= gsw_arr($x['author']);
        $actors = array_values($actors);
        $new = gsn_unread($n, $local);
        $body = '';
        if (in_array($reason, GSN_POSTS, true)) {
            if (($p = $posts[gsw_str($n['uri'] ?? '')] ?? null) !== null && ($body = gsw_post($p, $ctx)) === '') continue;   // gsw_post zählt selbst
        } elseif (($s = $posts[gsw_str($n['reasonSubject'] ?? '')] ?? null) !== null && gsw_post_verdict($s, $ctx) === 'ok') {
            $text = mb_substr(gsw_str(gsw_arr($s['record'] ?? null)['text'] ?? ''), 0, 200);
            $body = gsw_warn_wrap(($text !== '' ? '<p class="gsw-mit-text" data-no-i18n>' . e($text) . '</p>' : '') . gsw_go('thread', gsw_ref(gsw_str($s['uri'] ?? '')), 'Öffnen', 'btn btn-sm'), gsw_post_labels($s));
        }
        $when = gsw_str($n['indexedAt'] ?? '');
        if (gsn_ts($when) > gsn_ts($newest)) $newest = $when;
        // mit Schreibrecht zählt der Stand beim Server (auch was vorher nur hier gemerkt war)
        foreach ($group as $x) $mark = $mark || ($write ? empty($x['isRead']) && ($local <= 0 || !gsn_future($x)) : gsn_unread($x, $local));
        $avatars = '';
        foreach (array_slice($actors, 0, 5) as $a) $avatars .= gsw_avatar($a, $ctx, 32);
        $items .= '<article class="gsw-row gsw-mit' . ($new ? ' gsw-neu' : '') . '"><span class="gsw-mit-icon" aria-hidden="true">' . gn_ui($icon) . '</span><div>'
            . '<div class="gsw-avs">' . $avatars . '</div><p class="gsw-mit-wer">' . gsn_names($actors) . ' <span>' . e(count($actors) > 1 ? $many : $one) . '</span>'
            . ($new ? ' <span class="gsw-tag gsw-neu-tag">Neu</span>' : '') . '</p><div class="gsw-when">' . gsw_time($when) . '</div>' . $body . '</div></article>';
    }

    if ($partial) $items .= gsw_note('Einige Beiträge sind gerade nicht abrufbar.');
    $head = '';
    if ($cursor === '') {
        $head = gsn_tabs($tab);
        if (!$ctx['mit']) $head .= gsn_allow_form($ctx, 'Was du gesehen hast, merkt sich derzeit nur GhostNode. Für „gelesen“ bei Bluesky, Einstellungen und Abos braucht die Verbindung die Mitteilungs-Rechte.');
        elseif (!$ctx['write']) $head .= gsw_note('Nur lesen: Was du gesehen hast, merkt sich nur GhostNode.');
    }
    $r = gsw_result('Mitteilungen', $head, $items, $ctx, ['act' => 'notifications', 'tab' => $tab], $after, 'Keine Mitteilungen.');
    // nur „Alle“, erste Seite: sonst gälte Ungesehenes als gesehen. Der Browser meldet es, nachdem er die Liste gezeigt hat
    if ($tab === 'all' && $cursor === '' && $mark && $newest !== '') $r['seen'] = gsn_ts($newest) > atpc_now() ? gsn_iso(atpc_now() * 1000) : $newest;
    return $r;
}
/** „gesehen bis“ – $in['at']: Zeitpunkt der neuesten angezeigten Mitteilung */
function gsn_seen(array $ctx, array $in): array {
    $at = gsw_str($in['at'] ?? '');
    $ts = gsn_ts($at);
    if ($ts <= 0) throw new AtpcError('Unbekannte Aktion.');
    // Zukunft wird auf „jetzt“ gekappt, sonst gälte Neues bis dahin als gesehen
    if ($capped = $ts > atpc_now()) { $at = gsn_iso(atpc_now() * 1000); $ts = (float)atpc_now(); }
    // Bluesky liest als „gesehen“ nur, was ECHT vor dem Zeitpunkt liegt: eine Millisekunde mehr
    $send = $capped ? $at : gsn_iso((int)floor($ts * 1000 + 0.001) + 1);
    $remote = false; $error = '';
    if ($ctx['write'] && $ctx['mit'] && !gsw_write_blocked()) {
        try {
            atpc_write($ctx['uid'], $ctx['acc'], 'app.bsky.notification.updateSeen', ['seenAt' => $send]);
            atpc_cache_drop($ctx['acc'], ['listNotifications']);
            $remote = true;
        } catch (AtpError $e) { $error = $e->getMessage(); }   // der eigene Stand bleibt trotzdem
    }
    gsn_ensure($ctx['uid'], $ctx['acc']);
    if ($ts > gsn_ts((string)gsn_row($ctx['uid'], $ctx['acc'])['seen_at'])) atpc_q('UPDATE atpc_notify SET seen_at = ? WHERE session_id = ? AND user_id = ?', [mb_substr($at, 0, 40), $ctx['acc'], $ctx['uid']]);
    return ['ok' => true, 'remote' => $remote] + ($error !== '' ? ['error' => $error] : []);
}

// ---------------------------------------------------------------- Einstellungen
function gsn_view_settings(array $ctx): array {
    $head = gsn_tabs('settings');
    $items = '<section class="gsw-set" aria-labelledby="gsnPushH"><h3 id="gsnPushH">GhostPush</h3>' . gsn_push_html($ctx) . '</section>'
        . '<section class="gsw-set" aria-labelledby="gsnBskyH"><h3 id="gsnBskyH">Bluesky-Einstellungen</h3>';
    if (!$ctx['mit']) $items .= gsn_allow_form($ctx, 'Zum Lesen und Ändern der Einstellungen bei Bluesky braucht die Verbindung die Mitteilungs-Rechte.');
    else {
        $p = gsw_arr(gsw_get($ctx, 'app.bsky.notification.getPreferences')['preferences'] ?? null);
        $can = $ctx['write'] && !gsw_write_blocked();
        $off = $can ? '' : ' disabled';
        $box = fn(string $k, string $f, bool $on, string $label) => '<label class="gsw-check"><input type="checkbox" data-k="' . $k . '" data-f="' . $f . '" data-orig="' . ($on ? '1' : '0') . '"' . ($on ? ' checked' : '') . $off . '> <span>' . $label . '</span></label>';
        $rows = '';
        foreach (GSN_PREFS as $k => [$name, $from]) {
            if (!is_array($x = $p[$k] ?? null)) continue;
            $inc = gsw_str($x['include'] ?? '') === 'follows' ? 'follows' : 'all';
            $rows .= '<fieldset class="gsw-pref"><legend>' . $name . '</legend>' . $box($k, 'list', !empty($x['list']), 'In der Liste') . $box($k, 'push', !empty($x['push']), 'Push in der Bluesky-App')
                . (!$from ? '' : '<label class="gsw-f"><span>Von</span><select data-k="' . $k . '" data-f="include" data-orig="' . $inc . '"' . $off . '><option value="all"' . ($inc === 'all' ? ' selected' : '') . '>Allen</option>'
                    . '<option value="follows"' . ($inc === 'follows' ? ' selected' : '') . '>Nur wem ich folge</option></select></label>') . '</fieldset>';
        }
        $items .= ($can ? '' : gsw_note('Nur lesen – zum Ändern „Schreiben erlauben“.'))
            . '<form class="gsw-nprefs" data-nprefs><div class="gsw-prefs">' . $rows . '</div>' . ($can ? '<button type="submit" class="btn btn-gold">Speichern</button>' : '') . '<p class="gsw-note" role="status"></p></form>';
    }
    return ['ok' => true, 'title' => 'Mitteilungen', 'head' => $head, 'items' => $items . '</section>', 'next' => null];
}
/** nur die vom Menschen geänderten Felder; je Art wird der frische Stand genommen und nur das Geänderte ersetzt */
function gsn_prefs_save(array $ctx, array $in): array {
    gsw_need_write($ctx);
    $changes = json_decode(gsw_str($in['changes'] ?? ''), true);
    if (!is_array($changes) || !$changes) return ['ok' => true, 'saved' => 0];
    foreach ($changes as $k => $c) {
        if (!isset(GSN_PREFS[$k]) || !is_array($c) || !$c || array_diff(array_keys($c), GSN_PREFS[$k][1] ? ['list', 'push', 'include'] : ['list', 'push'])) throw new AtpcError('Unbekannte Aktion.');
        foreach ($c as $f => $v) if ($f === 'include' ? !in_array($v, ['all', 'follows'], true) : !is_bool($v)) throw new AtpcError('Unbekannte Aktion.');
    }
    if (!$ctx['mit']) throw new AtpcError('Dafür fehlt die Mitteilungs-Berechtigung dieser Verbindung.', 'right');
    gsw_limit($ctx);
    $cur = gsw_arr(gsw_get_fresh($ctx, 'app.bsky.notification.getPreferences', [])['preferences'] ?? null);
    $body = [];
    foreach ($changes as $k => $c) {
        if (!is_array($cur[$k] ?? null)) throw new AtpcError('Die Einstellungen ließen sich nicht lesen – bitte neu laden.');
        $x = $c + $cur[$k];
        unset($x['$type']);
        $body[$k] = $x;
    }
    atpc_write($ctx['uid'], $ctx['acc'], 'app.bsky.notification.putPreferencesV2', $body);
    atpc_cache_drop($ctx['acc'], ['getPreferences', 'listNotifications']);
    return ['ok' => true, 'saved' => count($body)];
}

// ---------------------------------------------------------------- Glocke
function gsn_bell_boxes(array $state): string {
    $box = fn(string $n, bool $on, string $l) => '<label class="gsw-check"><input type="checkbox" name="' . $n . '" value="1"' . ($on ? ' checked' : '') . '> <span>' . $l . '</span></label>';
    return $box('post', !empty($state['post']), 'Beiträge') . $box('reply', !empty($state['reply']), 'Antworten');
}
/** Glocke im Profil einer anderen Person (nur mit Schreibrecht) */
function gsn_bell_html(array $ctx, array $p): string {
    if (!$ctx['write']) return '';
    $did = gsw_str($p['did'] ?? '');
    $v = gsw_arr($p['viewer'] ?? null);
    $state = gsw_arr($v['activitySubscription'] ?? null);
    $on = !empty($state['post']) || !empty($state['reply']);
    // wer darf abonnieren, legt die Person selbst fest (ohne Angabe: ihre Follower)
    $allow = gsw_str(gsw_arr(gsw_arr($p['associated'] ?? null)['activitySubscription'] ?? null)['allowSubscriptions'] ?? '') ?: 'followers';
    $may = $allow === 'followers' ? !empty($v['following']) : ($allow === 'mutuals' && !empty($v['following']) && !empty($v['followedBy']));
    $sum = '<details class="gsw-bell"><summary class="btn btn-sm">' . gn_ui('glocke') . ' <span>' . ($on ? 'Glocke an' : 'Glocke') . '</span></summary>';
    if (!$ctx['mit']) return $sum . gsn_allow_form($ctx, 'Für Beitrags-Abos braucht die Verbindung die Mitteilungs-Rechte.') . '</details>';
    if (!$may && !$on) return $sum . gsw_note('Diese Person erlaubt dir kein Abo (meist nur Followern bzw. bei gegenseitigem Folgen).') . '</details>';
    return $sum . '<form data-bell data-actor="' . e($did) . '">' . gsn_bell_boxes($state) . '<button type="submit" class="btn btn-sm">Speichern</button><p class="gsw-note" role="status"></p></form></details>';
}
function gsn_bell(array $ctx, array $in): array {
    gsw_need_write($ctx);
    if (!$ctx['mit']) throw new AtpcError('Dafür fehlt die Mitteilungs-Berechtigung dieser Verbindung.', 'right');
    $did = gsw_str($in['actor'] ?? '');
    if (!atp_valid_did($did) || $did === $ctx['me']) throw new AtpcError('Unbekannte Aktion.');
    $reply = ($in['reply'] ?? '') === '1';
    $post = $reply || ($in['post'] ?? '') === '1';   // Antworten gibt es nur zusammen mit Beiträgen
    gsw_limit($ctx);
    // abbestellen geht immer; abonnieren nur, wen man auch sehen darf
    if ($post && gsw_actor_verdict(gsw_get_fresh($ctx, 'app.bsky.actor.getProfile', ['actor' => $did]), $ctx) !== 'ok') throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    atpc_write($ctx['uid'], $ctx['acc'], 'app.bsky.notification.putActivitySubscription', ['subject' => $did, 'activitySubscription' => ['post' => $post, 'reply' => $reply]]);
    atpc_cache_drop($ctx['acc'], ['getProfile', 'listActivitySubscriptions']);
    return ['ok' => true, 'post' => $post, 'reply' => $reply];
}
function gsn_view_subs(array $ctx, array $in): array {
    $cursor = gsw_cursor($in);
    $head = $cursor === '' ? gsn_tabs('subs') : '';
    if (!$ctx['mit']) return ['ok' => true, 'title' => 'Mitteilungen', 'head' => $head, 'items' => gsn_allow_form($ctx, 'Für die Übersicht deiner Abos braucht die Verbindung die Mitteilungs-Rechte.'), 'next' => null];
    $j = gsw_get($ctx, 'app.bsky.notification.listActivitySubscriptions', ['limit' => GSW_PAGE, 'cursor' => $cursor]);
    $items = '';
    foreach (array_slice(gsw_arr($j['subscriptions'] ?? null), 0, GSW_PAGE) as $a) {
        $a = gsw_arr($a);
        $did = gsw_str($a['did'] ?? '');
        $s = gsw_arr(gsw_arr($a['viewer'] ?? null)['activitySubscription'] ?? null);
        $row = gsw_actor_row($a, $ctx);
        if ($row === '' || !atp_valid_did($did)) continue;   // ausgeblendet (gezählt); abbestellen geht weiter bei Bluesky
        $extra = '<p class="gsw-note">' . (!empty($s['reply']) ? '<span>Beiträge und Antworten</span>' : '<span>Beiträge</span>') . '</p>'
            . ($ctx['write'] ? '<button type="button" class="btn btn-sm gsw-unsub" data-actor="' . e($did) . '">' . gn_ui('glocke-aus') . ' <span>Abbestellen</span></button>' : '');
        $items .= substr($row, 0, -strlen('</div></article>')) . $extra . '</div></article>';
    }
    return gsw_result('Mitteilungen', $head, $items, $ctx, ['act' => 'notifications', 'tab' => 'subs'], gsw_str($j['cursor'] ?? ''), 'Du hast niemanden abonniert. Die Glocke findest du im Profil einer Person.');
}

// ---------------------------------------------------------------- GhostPush
/** gewählte Zählarten; leer gespeichert = Vorgabe */
function gsn_arts(string $csv): array {
    if ($csv === '') return array_keys(array_filter(GSN_PUSH_ARTS, fn($a) => $a[1]));
    return array_values(array_intersect(array_keys(GSN_PUSH_ARTS), explode(',', $csv)));
}
function gsn_push_html(array $ctx): string {
    $row = gsn_row($ctx['uid'], $ctx['acc']);
    $arts = gsn_arts((string)$row['arts']);
    $box = fn(string $n, string $v, bool $on, string $l) => '<label class="gsw-check"><input type="checkbox" name="' . $n . '" value="' . $v . '"' . ($on ? ' checked' : '') . '> <span>' . $l . '</span></label>';
    $h = '<p class="gsw-note">Meldung auf dein Gerät, auch wenn diese Seite zu ist. Sie nennt nur Art und Anzahl – nie Namen oder Texte. Gilt nur für dieses Konto; Ruhezeit und Geräte stellst du in „Mein Bereich“ ein.</p>'
        . '<form class="gsw-pushf" data-pushpref>' . $box('push', '1', !empty($row['push']), 'GhostPush für dieses Konto einschalten') . '<fieldset class="gsw-pref"><legend>Diese Arten melden</legend>';
    foreach (GSN_PUSH_ARTS as $k => [$name]) $h .= $box('art', $k, in_array($k, $arts, true), $name);
    $h .= '</fieldset><button type="submit" class="btn">Speichern</button><p class="gsw-note" role="status"></p></form>';
    if (!gpush_device_count($ctx['uid'])) $h .= '<p class="gsw-note"><span>Noch kein Gerät für GhostPush.</span> <a href="me.php?tab=push">GhostPush einrichten</a></p>';
    return $h;
}
function gsn_push_save(array $ctx, array $in): array {
    $on = ($in['push'] ?? '') === '1';
    $arts = array_values(array_intersect(array_keys(GSN_PUSH_ARTS), explode(',', gsw_str($in['arts'] ?? ''))));
    if ($on && !$arts) throw new AtpcError('Wähle mindestens eine Art.');
    gsn_ensure($ctx['uid'], $ctx['acc']);
    $row = gsn_row($ctx['uid'], $ctx['acc']);
    $csv = $arts ? implode(',', $arts) : '';
    if ($on && empty($row['push']))   // frisch eingeschaltet: nichts Altes nachmelden
        atpc_q("UPDATE atpc_notify SET push = 1, arts = ?, since = ?, next_at = 0, fails = 0, done = '[]' WHERE session_id = ? AND user_id = ?", [$csv, atpc_now(), $ctx['acc'], $ctx['uid']]);
    else atpc_q('UPDATE atpc_notify SET push = ?, arts = ? WHERE session_id = ? AND user_id = ?', [$on ? 1 : 0, $csv, $ctx['acc'], $ctx['uid']]);
    if (!$on && !atpc_row('SELECT session_id FROM atpc_notify WHERE user_id = ? AND push = 1', [$ctx['uid']])) gsn_push_drop($ctx['uid']);
    return ['ok' => true, 'push' => $on];
}
/** wartende Meldungen verwerfen */
function gsn_push_drop(int $uid): void {
    atpc_q("DELETE FROM gp_web WHERE user_id = ? AND art = 'sky_neu'", [$uid]);
    atpc_q("DELETE FROM gp_queue WHERE art = 'sky_neu' AND device_id IN (SELECT id FROM gp_devices WHERE user_id = ?)", [$uid]);
}
/** Darf für dieses Konto JETZT gemeldet werden? (Zugang zu GhostSky und mindestens eine bestehende Verbindung mit eingeschaltetem GhostPush) */
function gsn_push_may(int $uid): bool {
    return !gsw_write_blocked() && gsw_may_bg($uid) && atpc_row("SELECT n.session_id FROM atpc_notify n JOIN atpc_session s ON s.id = n.session_id AND s.user_id = n.user_id WHERE n.user_id = ? AND n.push = 1 AND s.state = 'ok'", [$uid]) !== null;
}
/** neue Mitteilungen einer Liste gegen den Merker → [Zählung, neuer Merker] */
function gsn_push_count(array $list, array $row, ?array $mutes = null): array {
    $done = json_decode((string)$row['done'], true);
    $done = is_array($done) ? $done : [];
    $seen = array_flip($done);
    $arts = gsn_arts((string)$row['arts']);
    $local = gsn_ts((string)$row['seen_at']);
    // ohne Sitzung: 18+-Tor gilt als zu
    $ctx = ['adult' => false, 'block' => [], 'mutes' => $mutes ?? ['words' => [], 'hidden' => [], 'failed' => false]];
    $counts = []; $current = [];
    foreach ($list as $n) {
        if (!is_array($n) || gsn_ts(gsw_str($n['indexedAt'] ?? '')) < (int)$row['since']) continue;
        $key = substr(hash('sha256', gsw_str($n['uri'] ?? '') . '|' . gsw_str($n['reason'] ?? '')), 0, 16);
        if (isset($current[$key])) continue;
        $current[$key] = true;
        if (isset($seen[$key])) continue;
        $art = GSN_PUSH_REASON[gsw_str($n['reason'] ?? '')] ?? '';
        // eine Zeit aus der Zukunft zählt hier als neu – doppelt melden verhindert die Prüfsumme
        $unread = empty($n['isRead']) && ($local <= 0 || gsn_ts(gsw_str($n['indexedAt'] ?? '')) > $local);
        if (in_array($art, $arts, true) && $unread && gsn_visible($n, $ctx)) $counts[$art] = ($counts[$art] ?? 0) + 1;
    }
    // was noch in der Liste steht, wird nie vergessen – gekürzt werden nur ältere
    $older = array_values(array_filter($done, fn($k) => !isset($current[$k])));
    return [$counts, array_merge(array_slice($older, -max(1, GSN_PUSH_MEMORY - count($current))), array_map('strval', array_keys($current)))];
}
/** Aufgabenplaner (über cron.php): fällige Verbindungen abfragen, je Person höchstens eine Meldung → Zahl der abgefragten Verbindungen */
function gsn_push_run(float $budget = GSN_PUSH_BUDGET): int {
    $lock = fopen(data_path('cache/ghostsky-push.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 0;   // nie zwei Läufe zugleich
    $asked = 0;
    try {
        if (gsw_write_blocked()) {   // Not-Aus bzw. Wartung: nichts abrufen, Wartendes verwerfen (kommt nicht wieder, bleibt aber ungelesen; danach eine Zusammenfassung des Neuen)
            foreach (atpc_q('SELECT DISTINCT user_id FROM atpc_notify WHERE push = 1')->fetchAll(PDO::FETCH_COLUMN) as $u) gsn_push_drop((int)$u);
            return 0;
        }
        $now = atpc_now();
        $end = gpush_clock() + $budget;
        $users = [];
        foreach (atpc_q('SELECT n.*, s.state FROM atpc_notify n JOIN atpc_session s ON s.id = n.session_id AND s.user_id = n.user_id WHERE n.push = 1 AND n.next_at <= ? ORDER BY n.next_at, n.session_id', [$now])->fetchAll(PDO::FETCH_ASSOC) as $r)
            $users[(int)$r['user_id']][] = $r;
        foreach ($users as $uid => $rows) {
            $may = gsw_may_bg($uid) && gpush_member_ok($uid);
            $sum = []; $marks = [];
            foreach ($rows as $row) {
                if (gpush_clock() >= $end) break;
                $id = (int)$row['session_id'];
                // belegen, bevor abgerufen wird: ein Abbruch führt nie zu einer Schleife
                if (atpc_q('UPDATE atpc_notify SET next_at = ? WHERE session_id = ? AND next_at = ?', [$now + GSN_PUSH_EVERY, $id, $row['next_at']])->rowCount() !== 1) continue;
                if (!$may || $row['state'] !== 'ok') {   // kein Zugang bzw. neu verbinden: später nichts Liegengebliebenes nachmelden
                    atpc_q('UPDATE atpc_notify SET since = ?, next_at = ? WHERE session_id = ?', [$now, $now + 3600, $id]);
                    continue;
                }
                $asked++;
                try { $j = atpc_xrpc($uid, $id, 'app.bsky.notification.listNotifications', ['limit' => GSN_PUSH_PAGE], '', true); }
                catch (Throwable $e) {   // 429, Server weg, abgelaufen: wachsende Pause
                    $fails = min(20, (int)$row['fails'] + 1);
                    $pause = (int)(atpc_row('SELECT pause_until FROM atpc_session WHERE id = ?', [$id])['pause_until'] ?? 0);
                    atpc_q('UPDATE atpc_notify SET fails = ?, next_at = ? WHERE session_id = ?', [$fails, max($pause, $now + min(GSN_PUSH_BACKOFF, GSN_PUSH_EVERY << min(10, $fails))), $id]);
                    if (!$e instanceof AtpError) error_log('ghostsky (push): ' . get_class($e));
                    continue;
                }
                [$counts, $done] = gsn_push_count(gsn_cut($j, GSN_PUSH_PAGE), $row);
                // stumme Wörter nur holen, wenn überhaupt etwas zu melden wäre
                if ($counts) {
                    $m = ['uid' => $uid, 'acc' => $id, 'labeler' => '', 'accept' => ''];
                    // nicht abrufbar (auch abgelaufen): lieber einmal ohne stumme Wörter melden als den Lauf abbrechen
                    try { [$counts] = gsn_push_count(gsn_cut($j, GSN_PUSH_PAGE), $row, gsp_mutes($m)); }
                    catch (AtpError $e) {}
                }
                foreach ($counts as $k => $n) $sum[$k] = ($sum[$k] ?? 0) + $n;
                // Merker VOR der Meldung: lieber eine verlieren als dieselbe zweimal
                atpc_q('UPDATE atpc_notify SET done = ?, fails = 0 WHERE session_id = ? AND since = ?', [(string)json_encode($done), $id, $row['since']]);
                if ($counts) $marks[$id] = (string)$row['done'];
            }
            if (!$sum) continue;
            $throttled = false;
            gpush_send($uid, 'sky_neu', true, gpush_sky_ref($sum), $throttled);
            // gebremst (Mindestabstand, Tagesgrenze): beim nächsten Lauf noch einmal mitzählen
            if ($throttled) foreach ($marks as $id => $old) atpc_q('UPDATE atpc_notify SET done = ? WHERE session_id = ?', [$old, $id]);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $asked;
}
/** „Meine Daten“: Wahl und Gelesen-Stand einer Verbindung */
function gsn_export(int $uid, int $acc): array {
    $r = atpc_row('SELECT push, arts, seen_at FROM atpc_notify WHERE session_id = ? AND user_id = ?', [$acc, $uid]);
    if (!$r) return [];
    return ['mitteilungen' => ['ghostpush' => (bool)$r['push'], 'arten' => $r['push'] ? array_map(fn($k) => GSN_PUSH_ARTS[$k][0], gsn_arts((string)$r['arts'])) : [], 'gesehen_bis' => (string)$r['seen_at']]];
}
