<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 4b: Listen, Sperrlisten und Starterpakete. Eigene Umsetzung; Felder und Grenzen nach den Lexicons
 * app.bsky.graph.* und com.atproto.repo.* (nur nachgelesen).
 *
 *  - Zwei Arten deutlich getrennt: Listen (curatelist, als Feed) und Sperrlisten (modlist). Beides samt Mitgliedern ist öffentlich.
 *  - Ändern nur auf Klick, mit „Profil und Ordnung“ (Aufrufer: gsw_write_api); bestehende Datensätze lesen-ändern-schreiben mit swapRecord.
 *  - Nie Erfolg ohne Änderung. Löschen und „Allen folgen“ in Portionen, fortsetzbar; unklare Antworten werden benannt und vor dem
 *    nächsten Mal nachgesehen.
 *  - Alles durch dieselben Filter wie die Zeitleiste (18+, Schutz Minderjähriger, ausgeblendet).
 */

/** Aktionen dieser Etappe, die „Profil und Ordnung“ brauchen */
const GSL_ACTS = ['list_save', 'list_delete', 'member', 'list_mute', 'list_block', 'pack_save', 'pack_delete', 'followplan', 'followall', 'labeler_set', 'label_set', 'live_set', 'live_end'];
const GSL_NAME_B = 64;             // app.bsky.graph.list: name maxLength (Byte)
const GSL_DESC_G = 300;
const GSL_DESC_B = 3000;
const GSL_PACK_NAME_G = 50;
const GSL_PACK_MAX = 150;          // Personen je Starterpaket (Grenze der Bluesky-App)
const GSL_AVATAR_BYTES = 950000;   // Lexicon: höchstens 1000000
const GSL_DEL_BATCH = 100;         // Einträge je applyWrites
const GSL_DEL_MAX = 800;           // Einträge je Klick
const GSL_DEL_PAGES = 60;          // Seiten (je 100) je Klick durchsuchen
const GSL_LOCK_BUSY = 'Gerade wird schon gefolgt – bitte kurz warten.';
const GSL_SECONDS = 15;            // Gesamtzeit je Aufruf
const GSL_FOLLOW_MAX = 50;         // „Allen folgen“: je Klick
const GSL_FOLLOW_PAGES = 5;        // Mitglieder-Seiten (je 100)
const GSL_SAVED_MAX = 10;          // gespeicherte fremde Listen mit Namen

// ---------------------------------------------------------------- Bausteine
function gsl_can(array $ctx): bool { return $ctx['write'] && $ctx['ord'] && !gsw_write_blocked(); }
/** Ohne „Profil und Ordnung“: Knopf zum Erlauben; sonst null */
function gsl_gate(array $ctx, string $title): ?array {
    return $ctx['ord'] ? null : ['ok' => true, 'title' => $title, 'head' => '<h2>' . $title . '</h2>', 'items' => gsp_allow_form($ctx), 'next' => null];
}
function gsl_btn(string $ord, string $icon, string $text, string $attrs, string $class = 'btn btn-sm'): string {
    return '<button type="button" class="' . $class . '" data-ord="' . $ord . '"' . $attrs . '>' . gn_ui($icon) . ' <span>' . $text . '</span></button>';
}
function gsl_ref(array $in, string $coll): string { return gsw_uri_from($in, $coll); }
function gsl_mine(array $ctx, string $uri): void {
    if ((gsw_parts($uri)[0] ?? '') !== $ctx['me']) throw new AtpcError('Das geht nur bei eigenen Listen und Starterpaketen.');
}
function gsl_is_mod(array $list): bool { return ($list['purpose'] ?? '') === 'app.bsky.graph.defs#modlist'; }
/** Liste frisch bzw. aus dem Zwischenspeicher holen */
function gsl_list(array $ctx, string $uri, bool $fresh = false): array {
    $p = ['list' => $uri, 'limit' => 1];
    $l = gsw_arr(($fresh ? gsw_get_fresh($ctx, 'app.bsky.graph.getList', $p) : gsw_get($ctx, 'app.bsky.graph.getList', $p))['list'] ?? null);
    if (($l['uri'] ?? '') !== $uri) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    return $l;
}
function gsl_pack(array $ctx, string $uri, bool $fresh = false): array {
    $p = ['starterPack' => $uri];
    $s = gsw_arr(($fresh ? gsw_get_fresh($ctx, 'app.bsky.graph.getStarterPack', $p) : gsw_get($ctx, 'app.bsky.graph.getStarterPack', $p))['starterPack'] ?? null);
    if (($s['uri'] ?? '') !== $uri) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    return $s;
}
function gsl_pack_ok(array $s, array $ctx): bool {
    $c = gsw_arr($s['creator'] ?? null); $r = gsw_arr($s['record'] ?? null);
    return !gsw_viewer_hidden($c) && gsw_verdict(gsla_labels($ctx, gsw_str($c['did'] ?? ''), gsw_arr($s['labels'] ?? null), gsw_arr($c['labels'] ?? null)),
        [gsw_str($r['name'] ?? ''), gsw_str($r['description'] ?? ''), gsw_str($c['displayName'] ?? '')], [gsw_str($c['handle'] ?? '')], [], $ctx) === 'ok'
        && gsla_rule($ctx, gsw_str($c['did'] ?? ''), gsw_arr($s['labels'] ?? null), gsw_arr($c['labels'] ?? null)) !== 'hide';
}
/** eigener Datensatz als [Felder, cid]; wirft, wenn es ihn nicht gibt */
function gsl_record(array $ctx, string $uri): array {
    [, $coll, $rkey] = gsw_parts($uri);
    $cur = atpc_record_raw((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], $ctx['me'], $coll, $rkey);
    if ($cur === null) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    return [gsp_map($cur['value']), $cur['cid']];
}
/** Adresse einer Liste bzw. eines Starterpakets (at://… oder https://bsky.app/…) → at-Adresse */
function gsl_address(array $ctx, string $in, string $kind): string {
    $in = trim($in);
    $coll = $kind === 'pack' ? 'app.bsky.graph.starterpack' : 'app.bsky.graph.list';
    if (str_starts_with($in, 'at://')) { $p = gsw_parts($in); if ($p && $p[1] === $coll) return $in; }
    else {
        $re = $kind === 'pack' ? '#^https://bsky\.app/(?:starter-pack|start)/([A-Za-z0-9:.%-]{3,253})/([A-Za-z0-9._~:-]{1,512})/?$#D'
            : '#^https://bsky\.app/profile/([A-Za-z0-9:.%-]{3,253})/lists/([A-Za-z0-9._~:-]{1,512})/?$#D';
        if (preg_match($re, $in, $m)) {
            $did = $m[1];
            if (!atp_valid_did($did)) $did = atp_valid_handle($did) ? gsw_str(gsw_get($ctx, 'app.bsky.actor.getProfile', ['actor' => $did])['did'] ?? '') : '';
            if (atp_valid_did($did)) return gsw_uri_from(['did' => $did, 'rkey' => $m[2]], $coll);
        }
    }
    throw new AtpcError($kind === 'pack' ? 'Bitte die Adresse eines Starterpakets angeben (https://bsky.app/starter-pack/…).' : 'Bitte die Adresse einer Liste angeben (https://bsky.app/profile/…/lists/…).');
}
/** „Öffnen per Adresse“ (Lesen) */
function gsl_open(array $ctx, array $in): array {
    $kind = ($in['kind'] ?? '') === 'pack' ? 'pack' : 'list';
    $p = gsw_parts(gsl_address($ctx, gsw_str($in['adresse'] ?? ''), $kind));
    return ['ok' => true, 'go' => ['act' => $kind, 'did' => $p[0], 'rkey' => $p[2]]];
}
function gsl_open_form(string $kind, string $label, string $hint): string {
    return '<form class="gsw-search" data-open-form><input type="hidden" name="kind" value="' . $kind . '"><label class="gsw-f gsw-q"><span>' . $label . '</span>'
        . '<input type="text" inputmode="url" name="adresse" required maxlength="700" placeholder="' . $hint . '" autocomplete="off"></label>'
        . '<button type="submit" class="btn">' . gn_ui('suchen') . ' <span>Öffnen</span></button><p class="gsw-note" role="status"></p></form>';
}
/** Zeile einer Liste in den Übersichten (mit Art und Anzahl); '' = weggelassen und gezählt */
function gsl_row(array $x, array &$ctx, string $extra = ''): string {
    $row = gsw_list_row($x, $ctx);
    if ($row === '') return '';
    $info = '<p class="gsw-note"><span>' . (gsl_is_mod($x) ? 'Sperrliste' : 'Liste') . '</span> · <span>Mitglieder:</span> <b>' . (int)($x['listItemCount'] ?? 0) . '</b></p>';
    return substr($row, 0, -strlen('</div></article>')) . $info . $extra . '</div></article>';
}
/** Formular Name/Beschreibung(/Bild); $hidden: Felder, die mitgehen */
function gsl_form(string $act, array $hidden, string $name, string $desc, bool $image, bool $hasImage, string $submit): string {
    $h = '';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . $k . '" value="' . e($v) . '">';
    $max = $act === 'pack_save' ? GSL_PACK_NAME_G : GSL_NAME_B;
    return '<form class="gsw-edit" data-ordform="' . $act . '" novalidate>' . $h
        . '<label class="gsw-f"><span>Name</span><input type="text" name="name" required maxlength="' . $max . '" autocomplete="off" value="' . e($name) . '"></label>'
        . '<label class="gsw-f"><span>Beschreibung</span><textarea name="description" rows="3" data-max="' . GSL_DESC_G . '">' . "\n" . e($desc) . '</textarea><small class="gsw-cnt" aria-live="polite"></small></label>'
        . (!$image ? '' : '<label class="gsw-f"><span>Neues Bild</span><input type="file" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif"></label>'
            . ($hasImage ? '<label class="gsw-check"><input type="checkbox" name="rm_avatar" value="1"> <span>Bild entfernen</span></label>' : ''))
        . '<p class="gsw-note" role="status"></p><div class="gsw-send"><button type="submit" class="btn btn-gold">' . $submit . '</button></div></form>';
}
function gsl_new(string $label, string $form): string { return '<details class="gsw-new-item"><summary class="btn btn-sm">' . gn_ui('plus') . ' <span>' . $label . '</span></summary>' . $form . '</details>'; }

// ---------------------------------------------------------------- Übersicht „Listen“ (Reiter: Listen, Sperrlisten, Starterpakete)
function gsl_view_lists(array $ctx, array $in): array {
    $tab = gsw_str($in['tab'] ?? '') ?: 'lists';
    $tabs = ['lists' => 'Listen', 'mod' => 'Sperrlisten', 'packs' => 'Starterpakete'];
    if (!isset($tabs[$tab])) throw new AtpcError('Unbekannte Aktion.');
    $cursor = gsw_cursor($in);
    $t = [];
    foreach ($tabs as $k => $name) $t[] = [$name, 'lists', ' data-tab="' . $k . '"', $k === $tab, false];
    $nav = gsw_tabs($t, 'Listen');
    if ($tab === 'packs') return gsl_view_packs($ctx, $nav, $cursor);
    $mod = $tab === 'mod';
    $j = gsw_get($ctx, 'app.bsky.graph.getLists', ['actor' => $ctx['me'], 'limit' => GSW_PAGE, 'cursor' => $cursor]);
    $items = ''; $own = '';
    foreach (gsw_arr($j['lists'] ?? null) as $x) {
        $x = gsw_arr($x);
        if (($x['purpose'] ?? '') === 'app.bsky.graph.defs#referencelist' || gsl_is_mod($x) !== $mod) continue;
        $own .= gsl_row($x, $ctx);
    }
    $head = '';
    if ($cursor === '') {
        $head = '<h2>Deine Listen</h2>' . $nav . gsw_note($mod ? 'Sperrlisten dienen zum gemeinsamen Stummschalten oder Blockieren. Liste und Mitglieder sind bei Bluesky öffentlich.' : 'Listen sind ein eigener Feed. Liste und Mitglieder sind bei Bluesky öffentlich.');
        if ($ctx['write'] && !$ctx['ord']) $head .= gsp_allow_form($ctx);
        elseif (gsl_can($ctx)) $head .= gsl_new($mod ? 'Neue Sperrliste' : 'Neue Liste', gsl_form('list_save', ['purpose' => $mod ? 'mod' : 'curate'], '', '', true, false, 'Anlegen'));
        if ($mod) $head .= gsl_open_form('list', 'Sperrliste öffnen (Adresse)', 'https://bsky.app/profile/…/lists/…');
        if ($own !== '') $items .= '<h3>' . ($mod ? 'Eigene Sperrlisten' : 'Eigene Listen') . '</h3>';
    }
    $items .= $own;
    if ($cursor === '') $items .= $mod ? gsl_subscribed($ctx) : gsl_saved($ctx);
    return gsw_result('Listen', $head, $items, $ctx, ['act' => 'lists', 'tab' => $tab], gsw_str($j['cursor'] ?? ''), $mod ? 'Noch keine Sperrlisten.' : 'Du hast noch keine Listen.');
}
/** fremde Listen unter den gespeicherten Feeds */
function gsl_saved(array &$ctx): string {
    $o = ''; $n = 0;
    try {
        foreach (gsp_saved_feeds($ctx) as $i) {
            $uri = gsw_str($i['value'] ?? '');
            if (($i['type'] ?? '') !== 'list' || !($p = gsw_parts($uri)) || $p[0] === $ctx['me'] || ++$n > GSL_SAVED_MAX) continue;
            try { $o .= gsl_row(gsl_list($ctx, $uri), $ctx); }
            catch (AtpcError $e) { if ($e->why !== 'gone') throw $e; $ctx['hidden']++; }
        }
    } catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; return gsw_note('Gespeicherte Listen sind gerade nicht abrufbar.'); }
    return $o === '' ? '' : '<h3>Gespeicherte Listen</h3>' . $o;
}
/** abonnierte Sperrlisten (stumm bzw. blockiert) */
function gsl_subscribed(array &$ctx): string {
    if (!$ctx['ord']) return '';
    $all = [];
    $more = false;
    foreach (['app.bsky.graph.getListBlocks', 'app.bsky.graph.getListMutes'] as $nsid) {
        $j = gsw_get($ctx, $nsid, ['limit' => 50]);
        $more = $more || gsw_str($j['cursor'] ?? '') !== '';
        foreach (gsw_arr($j['lists'] ?? null) as $x) if (gsw_parts(gsw_str(gsw_arr($x)['uri'] ?? ''))) $all[$x['uri']] = $x;
    }
    $o = '';
    foreach ($all as $uri => $x) {
        $buttons = gsl_can($ctx) ? '<div class="gsw-tools">' . gsl_sub_buttons($x, $ctx, false) . '</div>' : '';
        $c = $ctx;
        // ausgeblendet: ohne Name, aber aufheben muss man es können
        $row = gsw_thing_ok($x, $c) ? gsl_row($x, $ctx, $buttons) : '<article class="gsw-row"><div><p class="gsw-note">Ausgeblendete Sperrliste</p>' . $buttons . '</div></article>';
        $o .= $row;
    }
    if ($more) $o .= gsw_note('Es werden nur die ersten 50 je Art gezeigt.');
    return $o === '' ? '' : '<h3>Abonnierte Sperrlisten</h3>' . $o;
}
/** Knöpfe Stummschalten/Blockieren bzw. Aufheben; $all: auch die zum Einschalten */
function gsl_sub_buttons(array $list, array $ctx, bool $all): string {
    $v = gsw_arr($list['viewer'] ?? null);
    $ref = gsw_ref(gsw_str($list['uri'] ?? ''));
    $n = (int)($list['listItemCount'] ?? 0);
    $o = '';
    if (!empty($v['muted'])) $o .= gsl_btn('list_mute', 'ton', 'Stummschaltung aufheben', $ref . ' data-on=""');
    elseif ($all) $o .= gsl_btn('list_mute', 'stumm', 'Liste stummschalten', $ref . ' data-on="1" data-ask="Alle Mitglieder dieser Liste stummschalten?" data-n="' . $n . '"');
    $block = gsl_block_rkey($v, $ctx);
    if ($block !== '') $o .= gsl_btn('list_block', 'offen', 'Blockierung aufheben', $ref . ' data-on="" data-rec="' . e($block) . '"');
    elseif ($all) $o .= gsl_btn('list_block', 'verboten', 'Liste blockieren', $ref . ' data-on="1" data-ask="Alle Mitglieder dieser Liste blockieren? Blockieren ist bei Bluesky öffentlich sichtbar." data-n="' . $n . '"');
    return $o;
}
function gsl_block_rkey(array $viewer, array $ctx): string {
    $p = gsw_parts(gsw_str($viewer['blocked'] ?? ''));
    return $p && $p[0] === $ctx['me'] && $p[1] === 'app.bsky.graph.listblock' ? $p[2] : '';
}

// ---------------------------------------------------------------- einzelne Liste
function gsl_view_list(array $ctx, array $in): array {
    $uri = gsl_ref($in, 'app.bsky.graph.list');
    $cursor = gsw_cursor($in);
    $first = gsw_get($ctx, 'app.bsky.graph.getList', ['list' => $uri, 'limit' => 1]);
    $info = gsw_arr($first['list'] ?? null);
    $mod = gsl_is_mod($info);
    $own = gsw_parts($uri)[0] === $ctx['me'];
    $tab = $mod || ($in['tab'] ?? '') === 'people' ? 'people' : 'posts';
    $ref = gsw_ref($uri);
    $can = gsl_can($ctx);
    $c = $ctx;
    if (!gsw_thing_ok($info, $c)) {
        // ohne Name und Inhalt; aufräumen bzw. abbestellen bleibt möglich
        $tools = $can ? ($own ? gsl_btn('list_delete', 'loeschen', 'Liste löschen', $ref . ' data-ask="Diese Liste samt ihren Einträgen löschen?"') : '') . ($mod ? gsl_sub_buttons($info, $ctx, false) : '') : '';
        return gsw_result('Liste', gsw_note('Diese Liste ist ausgeblendet.') . ($tools === '' ? '' : '<div class="gsw-tools">' . $tools . '</div>'), '', $ctx, null, '', '');
    }
    $items = ''; $next = '';
    if ($tab === 'people') {
        $j = gsw_get($ctx, 'app.bsky.graph.getList', ['list' => $uri, 'limit' => GSW_PAGE, 'cursor' => $cursor]);
        $items = gsl_members($ctx, gsw_arr($j['items'] ?? null), $own && $can ? $uri : '', false, $own || $mod);
        $next = gsw_str($j['cursor'] ?? '');
    } else {
        $j = gsw_get($ctx, 'app.bsky.feed.getListFeed', ['list' => $uri, 'limit' => GSW_PAGE, 'cursor' => $cursor]);
        $items = gsw_feed_items(gsw_arr($j['feed'] ?? null), $ctx);
        $next = gsw_str($j['cursor'] ?? '');
    }
    $head = '';
    if ($cursor === '') {
        $av = gsw_cdn($info['avatar'] ?? '');
        $creator = gsw_arr($info['creator'] ?? null);
        $head = ($av !== '' ? '<img class="gsw-av" src="' . e($av) . '" width="44" height="44" alt="" referrerpolicy="no-referrer">' : '')
            . '<h2 data-no-i18n>' . e(gsw_str($info['name'] ?? '')) . '</h2><p class="gsw-note"><span>' . ($mod ? 'Sperrliste' : 'Liste') . '</span> · <span>Mitglieder:</span> <b>' . (int)($info['listItemCount'] ?? 0) . '</b> · <span>öffentlich bei Bluesky</span></p>'
            . ($creator && !$own && gsw_actor_verdict($creator, $ctx) === 'ok' ? '<p class="gsw-note"><span>Von</span> ' . gsw_who($creator) . '</p>' : '')
            . (gsw_str($info['description'] ?? '') !== '' ? '<p data-no-i18n>' . e($info['description']) . '</p>' : '');
        $tools = '';
        if ($can) {
            if ($mod) $tools .= gsl_sub_buttons($info, $ctx, true);
            if ($own) $tools .= gsw_go('listedit', $ref, gn_ui('bearbeiten') . ' <span>Bearbeiten</span>', 'btn btn-sm') . gsl_btn('list_delete', 'loeschen', 'Liste löschen', $ref . ' data-ask="Diese Liste samt ihren Einträgen löschen?"');
        } elseif ($ctx['write'] && !$ctx['ord']) $head .= gsp_allow_form($ctx);
        if ($tools !== '') $head .= '<div class="gsw-tools gsw-actor">' . $tools . '</div>';
        if (!$mod && $can) $head .= gsp_feed_button($uri, $ctx, 'list');
        if (!$mod) $head .= gsw_tabs([['Beiträge', 'list', $ref . ' data-tab="posts"', $tab === 'posts', false], ['Mitglieder', 'list', $ref . ' data-tab="people"', $tab === 'people', false]], 'Liste');
        if ($own && $can && $tab === 'people') $head .= gsl_add_form($uri);
    }
    return gsw_result('Liste', $head, $items, $ctx, ['act' => 'list', 'did' => $in['did'], 'rkey' => $in['rkey'], 'tab' => $tab], $next, 'Hier ist noch nichts.');
}
function gsl_add_form(string $uri): string {
    $p = gsw_parts($uri);
    return '<form class="gsw-search" data-ordform="member"><input type="hidden" name="did" value="' . e($p[0]) . '"><input type="hidden" name="rkey" value="' . e($p[2]) . '"><input type="hidden" name="on" value="1">'
        . '<label class="gsw-f gsw-q"><span>Person hinzufügen (Handle)</span><input type="text" name="actor" required maxlength="253" placeholder="name.bsky.social" autocomplete="off" autocapitalize="off" spellcheck="false"></label>'
        . '<button type="submit" class="btn">' . gn_ui('plus') . ' <span>Hinzufügen</span></button><p class="gsw-note" role="status"></p></form>';
}
/**
 * Mitglieder; $own: Adresse der eigenen Liste → mit „Entfernen“. $plain: eigene Stumm-/Block-Angaben zählen nicht (eigene Listen und
 * Sperrlisten – sonst wäre eine abonnierte Sperrliste leer); 18+ und Schutzfilter gelten immer
 */
function gsl_members(array &$ctx, array $entries, string $own, bool $follow = false, bool $plain = false): string {
    $o = '';
    $p = gsw_parts($own);
    foreach ($entries as $i) {
        $i = gsw_arr($i);
        $a = gsw_arr($i['subject'] ?? null);
        $did = gsw_str($a['did'] ?? '');
        $v = gsw_arr($a['viewer'] ?? null);
        if ($plain || $own !== '') unset($a['viewer']);
        $row = gsw_actor_row($a, $ctx);
        if ($row === '' || !atp_valid_did($did)) continue;
        $tools = '';
        if ($follow && $ctx['write'] && $did !== $ctx['me']) {
            $f = gsw_parts(gsw_str($v['following'] ?? ''));
            $tools .= '<button type="button" class="btn btn-sm gsw-do gsw-follow" data-do="follow" data-actor="' . e($did) . '" data-rec="' . e($f[2] ?? '') . '" aria-pressed="' . ($f ? 'true' : 'false') . '"><span class="gsw-f-off">Folgen</span><span class="gsw-f-on">Entfolgen</span></button>';
        }
        $item = gsw_parts(gsw_str($i['uri'] ?? ''));
        if ($own !== '' && $item && $item[0] === $ctx['me'] && $item[1] === 'app.bsky.graph.listitem')
            $tools .= gsl_btn('member', 'kreuz', 'Entfernen', ' data-did="' . e($p[0]) . '" data-rkey="' . e($p[2]) . '" data-actor="' . e($did) . '" data-on="" data-rec="' . e($item[2]) . '"');
        $o .= substr($row, 0, -strlen('</div></article>')) . ($tools === '' ? '' : '<div class="gsw-tools">' . $tools . '</div>') . '</div></article>';
    }
    return $o;
}
function gsl_view_edit(array $ctx, array $in): array {
    gsw_need_write($ctx);
    if ($g = gsl_gate($ctx, 'Liste bearbeiten')) return $g;
    $uri = gsl_ref($in, 'app.bsky.graph.list');
    gsl_mine($ctx, $uri);
    $view = gsl_list($ctx, $uri, true);
    [$map, $cid] = gsl_record($ctx, $uri);
    $name = gsw_str(gsp_get_field($map, 'name')); $desc = gsw_str(gsp_get_field($map, 'description'));
    $c = $ctx;
    if (!gsw_thing_ok($view, $c) || gsw_verdict([], [$name, $desc], [], [], $ctx) !== 'ok') return gsw_result('Liste bearbeiten', gsw_note('Diese Liste ist ausgeblendet.'), '', $ctx, null, '', '');
    $p = gsw_parts($uri);
    $items = gsl_form('list_save', ['did' => $p[0], 'rkey' => $p[2], 'cid' => $cid], $name, $desc, true, isset($map['avatar']), 'Speichern')
        . '<p>' . gsw_go('list', gsw_ref($uri), '<span>Abbrechen</span>', 'btn btn-sm') . '</p>';
    return ['ok' => true, 'title' => 'Liste bearbeiten', 'head' => '<h2>Liste bearbeiten</h2>', 'items' => $items, 'next' => null];
}

// ---------------------------------------------------------------- „Zu Liste hinzufügen“
/** Person (DID oder Handle) frisch holen; eigene Stumm-/Block-Angaben zählen dabei nicht (Sperrlisten!) */
function gsl_person(array $ctx, array $in): array {
    $p = gsw_get_fresh($ctx, 'app.bsky.actor.getProfile', ['actor' => gsw_actor_in(['actor' => ltrim(trim(gsw_str($in['actor'] ?? '')), '@')])]);
    if (!atp_valid_did(gsw_str($p['did'] ?? '')) || $p['did'] === $ctx['me']) throw new AtpcError('Unbekannte Aktion.');
    return $p;
}
/** eigene Listen mit Mitgliedschaft der Person → [[Liste, Eintrag-rkey oder '']]; $more = nicht alle geholt */
function gsl_memberships(array $ctx, string $did, ?bool &$more = null): array {
    $o = []; $cursor = '';
    for ($i = 0; $i < 3; $i++) {
        $j = gsw_get_fresh($ctx, 'app.bsky.graph.getListsWithMembership', ['actor' => $did, 'limit' => 100, 'cursor' => $cursor]);
        foreach (gsw_arr($j['listsWithMembership'] ?? null) as $m) {
            $l = gsw_arr(gsw_arr($m)['list'] ?? null);
            $item = gsw_parts(gsw_str(gsw_arr($m['listItem'] ?? null)['uri'] ?? ''));
            if (gsw_parts(gsw_str($l['uri'] ?? '')) && ($l['purpose'] ?? '') !== 'app.bsky.graph.defs#referencelist') $o[] = [$l, $item && $item[0] === $ctx['me'] ? $item[2] : ''];
        }
        if (($cursor = gsw_str($j['cursor'] ?? '')) === '') break;
    }
    $more = $cursor !== '';
    return $o;
}
function gsl_lists_for(array $ctx, array $in): array {
    gsw_need_write($ctx);
    if (!$ctx['ord']) return ['ok' => true, 'items' => gsp_allow_form($ctx)];
    $a = gsl_person($ctx, $in);
    $o = ''; $hidden = 0;
    foreach (gsl_memberships($ctx, $a['did'], $more) as [$l, $rec]) {
        $c = $ctx;
        if (!gsw_thing_ok($l, $c)) { $hidden++; continue; }
        $p = gsw_parts($l['uri']);
        $o .= '<label class="gsw-check"><input type="checkbox" data-member data-did="' . e($p[0]) . '" data-rkey="' . e($p[2]) . '" data-actor="' . e($a['did']) . '" data-rec="' . e($rec) . '"'
            . (gsl_is_mod($l) ? ' data-mod' : '') . ($rec !== '' ? ' checked' : '') . '> <span data-no-i18n>' . e(gsw_str($l['name'] ?? '')) . '</span> <small class="gsw-tag">' . (gsl_is_mod($l) ? 'Sperrliste' : 'Liste') . '</small></label>';
    }
    if ($o === '') $o = gsw_note('Du hast noch keine Listen.');
    return ['ok' => true, 'items' => gsw_note('Listen und ihre Mitglieder sind bei Bluesky öffentlich.') . $o . ($hidden ? '<p class="gsw-note"><b>' . $hidden . '</b> <span>ausgeblendet</span></p>' : '') . ($more ? gsw_note('Es werden nicht alle Listen gezeigt.') : '')];
}
/** Person in eine eigene Liste aufnehmen (on) bzw. herausnehmen */
function gsl_member(array $ctx, array $in): array {
    $list = gsl_ref($in, 'app.bsky.graph.list');
    gsl_mine($ctx, $list);
    $on = ($in['on'] ?? '') === '1';
    gsw_limit($ctx);
    $pds = (string)atpc_load($ctx['uid'], $ctx['acc'])['pds'];
    if ($on) {
        $a = gsl_person($ctx, $in);
        $plain = $a; unset($plain['viewer']);
        if (gsw_actor_verdict($plain, $ctx) !== 'ok') throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
        $view = gsl_list($ctx, $list, true);
        if (($view['purpose'] ?? '') === 'app.bsky.graph.defs#referencelist' && (int)($view['listItemCount'] ?? 0) >= GSL_PACK_MAX) throw new AtpcError('Ein Starterpaket fasst höchstens ' . GSL_PACK_MAX . ' Personen.');
        foreach (gsl_memberships($ctx, $a['did']) as [$l, $rec]) if ($l['uri'] === $list && $rec !== '') throw new AtpcError('Diese Person ist schon in der Liste.');
        // Starterpakete tauchen in der Mitgliedschafts-Abfrage nicht auf: ihre Liste ansehen (höchstens 150, also zwei Seiten)
        $cursor = '';
        for ($i = 0; $i < 2; $i++) {
            $j = gsw_get_fresh($ctx, 'app.bsky.graph.getList', ['list' => $list, 'limit' => 100, 'cursor' => $cursor]);
            foreach (gsw_arr($j['items'] ?? null) as $e) if ((gsw_arr(gsw_arr($e)['subject'] ?? null)['did'] ?? '') === $a['did']) throw new AtpcError('Diese Person ist schon in der Liste.');
            if (($cursor = gsw_str($j['cursor'] ?? '')) === '') break;
        }
        $rkey = atpc_tid();
        gsw_put($ctx, 'app.bsky.graph.listitem', $rkey, ['$type' => 'app.bsky.graph.listitem', 'subject' => $a['did'], 'list' => $list, 'createdAt' => gsw_now_iso()], false);
        atpc_cache_drop($ctx['acc']);
        return ['ok' => true, 'rec' => $rkey, 'message' => 'Zur Liste hinzugefügt.'];
    }
    $did = gsw_str($in['actor'] ?? ''); $rec = gsw_str($in['rec'] ?? '');
    if (!atp_valid_did($did)) throw new AtpcError('Unbekannte Aktion.');
    // Löschen eines nicht vorhandenen Datensatzes meldet der Server auch als Erfolg: darum vorher nachsehen, ob er genau dazu gehört
    $cur = atpc_rkey_ok($rec) ? atpc_record_raw($pds, $ctx['me'], 'app.bsky.graph.listitem', $rec) : null;
    $v = $cur === null ? [] : (array)json_decode($cur['value'], true);
    if (($v['list'] ?? '') !== $list || ($v['subject'] ?? '') !== $did) {
        $rec = '';
        foreach (gsl_memberships($ctx, $did) as [$l, $r]) if ($l['uri'] === $list) $rec = $r;
        if ($rec === '' || atpc_record_raw($pds, $ctx['me'], 'app.bsky.graph.listitem', $rec) === null) throw new AtpcError('Diese Person ist nicht in der Liste.');
    }
    atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.graph.listitem', 'rkey' => $rec]);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true, 'rec' => '', 'message' => 'Aus der Liste entfernt.'];
}

// ---------------------------------------------------------------- Anlegen, Bearbeiten, Löschen
/** Name und Beschreibung prüfen (Grenzen, Schutz) */
function gsl_texts(array $ctx, array $in, int $nameG, int $nameB): array {
    $name = trim(gsw_str($in['name'] ?? ''));
    $desc = trim(str_replace("\r\n", "\n", gsw_str($in['description'] ?? '')));
    if (!mb_check_encoding($name . $desc, 'UTF-8')) throw new AtpcError('Der Text ist unlesbar.');
    if ($name === '' || preg_match('/[\r\n]/', $name)) throw new AtpcError('Bitte einen Namen angeben.');
    if (strlen($name) > $nameB || gsw_graphemes($name) > $nameG) throw new AtpcError('Name: zu lang.');
    if (strlen($desc) > GSL_DESC_B || gsw_graphemes($desc) > GSL_DESC_G) throw new AtpcError('Beschreibung: zu lang.');
    gsw_guard_content($ctx, [$name, $desc], [], []);
    return [$name, $desc];
}
const GSL_STALE = 'Inzwischen anderswo geändert – nichts überschrieben. Bitte neu öffnen.';
/** vorhandenen Datensatz ändern: nur die genannten Felder, alles andere bleibt; $cid = Stand des Formulars */
function gsl_update(array $ctx, string $uri, string $cid, array $fields, ?string $blob = null, bool $rmImage = false): bool {
    [$map, $now] = gsl_record($ctx, $uri);
    if ($cid !== $now) throw new AtpcError(GSL_STALE, 'swap');
    $before = gsp_obj($map);
    foreach ($fields as $f => $v) {
        $old = gsp_get_field($map, $f);
        if (str_replace("\r\n", "\n", gsw_str($old)) === $v) continue;
        // geänderte Beschreibung: alte Markierungen passen nicht mehr zum Text
        if ($f === 'description') unset($map['descriptionFacets']);
        gsp_set($map, $f, $v === '' ? null : $v);
    }
    if ($blob !== null) gsp_set($map, 'avatar', gsw_blob($ctx, $blob, 'image/jpeg'));
    elseif ($rmImage) unset($map['avatar']);
    if (gsp_obj($map) === $before) return false;
    [, $coll, $rkey] = gsw_parts($uri);
    try { atpc_put_record($ctx['uid'], $ctx['acc'], $coll, $rkey, gsp_obj($map), $cid); }
    catch (AtpcError $e) { if ($e->why === 'swap') throw new AtpcError(GSL_STALE, 'swap'); throw $e; }
    finally { atpc_cache_drop($ctx['acc']); }
    return true;
}
function gsl_list_save(array $ctx, array $in, array $files): array {
    [$name, $desc] = gsl_texts($ctx, $in, GSL_NAME_B, GSL_NAME_B);
    $file = gsw_files($files, 'avatar', 1, 12582912);
    gsw_limit($ctx);
    $image = $file ? gsw_image_prepare(reset($file), GSL_AVATAR_BYTES, 1000)[0] : null;
    if (gsw_str($in['rkey'] ?? '') !== '') {
        $uri = gsl_ref($in, 'app.bsky.graph.list');
        gsl_mine($ctx, $uri);
        $done = gsl_update($ctx, $uri, gsw_str($in['cid'] ?? ''), ['name' => $name, 'description' => $desc], $image, ($in['rm_avatar'] ?? '') === '1');
        $p = gsw_parts($uri);
        return ['ok' => true, 'message' => $done ? 'Gespeichert.' : 'Nichts geändert.', 'go' => ['act' => 'list', 'did' => $p[0], 'rkey' => $p[2]]];
    }
    $purpose = ['curate' => 'app.bsky.graph.defs#curatelist', 'mod' => 'app.bsky.graph.defs#modlist'][$in['purpose'] ?? ''] ?? null;
    if ($purpose === null) throw new AtpcError('Unbekannte Aktion.');
    $rec = ['$type' => 'app.bsky.graph.list', 'purpose' => $purpose, 'name' => $name, 'createdAt' => gsw_now_iso()] + ($desc !== '' ? ['description' => $desc] : []);
    if ($image !== null) $rec['avatar'] = gsw_blob($ctx, $image, 'image/jpeg');
    $rkey = atpc_tid();
    gsw_put($ctx, 'app.bsky.graph.list', $rkey, $rec, false);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true, 'message' => 'Liste angelegt.', 'go' => ['act' => 'list', 'did' => $ctx['me'], 'rkey' => $rkey]];
}
/** Stand eines Lösch-Durchlaufs (nur bei uns – der Browser kann ihn nicht vorgeben) */
function gsl_state_key(array $ctx, string $prefix, string $what): string { return $prefix . substr(hash('sha256', $ctx['me'] . "\n" . $what), 0, 38); }
function gsl_state_load(array $ctx, string $key): array {
    $row = atpc_row('SELECT data FROM atpc_pub WHERE user_id = ? AND einmal = ?', [$ctx['uid'], $key]);
    $m = $row ? atpc_decrypt('atproto_draft', (string)$row['data']) : null;
    return is_array($m) ? $m : [];
}
function gsl_state_save(array $ctx, string $key, array $m): void {
    atpc_q('INSERT OR IGNORE INTO atpc_pub (user_id, einmal, session_id, data, updated) VALUES (?, ?, ?, ?, ?)', [$ctx['uid'], $key, $ctx['acc'], '', atpc_now()]);
    atpc_q('UPDATE atpc_pub SET data = ?, updated = ? WHERE user_id = ? AND einmal = ?', [crypto_encrypt('atproto_draft', $m), atpc_now(), $ctx['uid'], $key]);
}
/** rkeys der Einträge dieser Liste auf einer Seite */
function gsl_page_hits(array $ctx, array $records, string $list): array {
    $o = [];
    foreach ($records as $r) {
        $p = gsw_parts(gsw_str(gsw_arr($r)['uri'] ?? ''));
        if ($p && $p[0] === $ctx['me'] && (gsw_arr($r['value'] ?? null)['list'] ?? '') === $list) $o[] = $p[2];
    }
    return $o;
}
/**
 * Einträge einer eigenen Liste in Portionen löschen (listRecords am eigenen Server ist der verlässliche Bestand). „Fertig“ erst nach einem
 * vollständigen Durchlauf ab Anfang ohne Treffer; ging er über mehrere Klicks, wird zusätzlich das seither Hinzugekommene (vorn)
 * nachgesehen. → [fertig, entfernt, Hinweis bei unklarer Antwort]
 */
function gsl_delete_items(array $ctx, string $list): array {
    $pds = (string)atpc_load($ctx['uid'], $ctx['acc'])['pds'];
    $key = gsl_state_key($ctx, 'vd', $list);
    $st = gsl_state_load($ctx, $key) + ['c' => '', 'clean' => true, 'top' => ''];
    $resumed = $st['c'] !== '';
    $removed = 0; $until = microtime(true) + GSL_SECONDS;
    for ($page = 0; $page < GSL_DEL_PAGES && $removed < GSL_DEL_MAX && microtime(true) < $until; $page++) {
        $j = atpc_list_records($pds, $ctx['me'], 'app.bsky.graph.listitem', $st['c']);
        if ($st['c'] === '') $st['top'] = (string)(gsw_parts(gsw_str(gsw_arr($j['records'][0] ?? null)['uri'] ?? ''))[2] ?? '');
        $hits = gsl_page_hits($ctx, $j['records'], $list);
        if ($hits) $st['clean'] = false;
        foreach (array_chunk($hits, GSL_DEL_BATCH) as $batch) {
            $writes = array_map(fn($rkey) => ['$type' => 'com.atproto.repo.applyWrites#delete', 'collection' => 'app.bsky.graph.listitem', 'rkey' => $rkey], $batch);
            try { atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.applyWrites', ['writes' => $writes]); }
            catch (AtpError $e) {
                if ($e instanceof AtpcError && ($e->why === 'expired' || $e->why === 'right')) throw $e;
                gsl_state_save($ctx, $key, ['clean' => false] + $st);
                return [false, $removed, $e instanceof AtpcError && $e->why === 'unknown' ? 'Keine Antwort – ein Teil kann schon entfernt sein.' : $e->getMessage()];
            }
            $removed += count($batch);
        }
        $st['c'] = $j['cursor'];
        if ($st['c'] !== '') continue;
        if ($st['clean']) {
            $head = $resumed ? gsl_added_since($ctx, $pds, $list, $st['top'], $until) : false;
            if ($head === false) { atpc_q('DELETE FROM atpc_pub WHERE user_id = ? AND einmal = ?', [$ctx['uid'], $key]); return [true, $removed, '']; }
        }
        // noch nicht bestätigt: neuer Durchlauf ab Anfang
        $st = ['c' => '', 'clean' => true, 'top' => '']; $resumed = false;
    }
    gsl_state_save($ctx, $key, $st);
    return [false, $removed, ''];
}
/** liegt vorn (neuer als $top) noch bzw. wieder ein Eintrag dieser Liste? Nicht zu klären → ja */
function gsl_added_since(array $ctx, string $pds, string $list, string $top, float $until): bool {
    $cursor = '';
    for ($i = 0; $i < GSL_DEL_PAGES && microtime(true) < $until; $i++) {
        $j = atpc_list_records($pds, $ctx['me'], 'app.bsky.graph.listitem', $cursor);
        $new = array_filter($j['records'], fn($r) => strcmp((string)(gsw_parts(gsw_str(gsw_arr($r)['uri'] ?? ''))[2] ?? ''), $top) > 0);
        if (gsl_page_hits($ctx, $new, $list)) return true;
        if (($cursor = $j['cursor']) === '' || count($new) < count($j['records'])) return false;
    }
    return true;
}
/** Antwort, solange noch Einträge übrig sind */
function gsl_delete_rest(int $removed, int $total, string $hint): array {
    return ['ok' => true, 'done' => false, 'removed' => $removed, 'left' => max(0, $total - $removed), 'hint' => $hint,
        'message' => ($hint !== '' ? $hint . ' ' : '') . $removed . ' Einträge entfernt, noch etwa ' . max(0, $total - $removed) . ' übrig – bitte noch einmal auf „Löschen“ klicken.'];
}
function gsl_list_delete(array $ctx, array $in): array {
    $uri = gsl_ref($in, 'app.bsky.graph.list');
    gsl_mine($ctx, $uri);
    if (($in['ok'] ?? '') !== '1') throw new AtpcError('Bitte das Löschen bestätigen.');
    gsw_limit($ctx);
    [$map] = gsl_record($ctx, $uri);
    $total = 0;
    try { $total = (int)(gsl_list($ctx, $uri, true)['listItemCount'] ?? 0); } catch (AtpcError $e) { if ($e->why !== 'gone') throw $e; }
    [$done, $removed, $hint] = gsl_delete_items($ctx, $uri);
    atpc_cache_drop($ctx['acc']);
    if (!$done) return gsl_delete_rest($removed, $total, $hint);
    // angeheftet? aus den Feeds nehmen (nur wenn es geht – die Liste wird so oder so gelöscht)
    try { foreach (gsp_saved_feeds($ctx) as $i) if (($i['value'] ?? '') === $uri && is_string($i['id'] ?? null)) gsp_feed_change($ctx, 'feed_remove', ['id' => $i['id']]); }
    catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; }
    atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.graph.list', 'rkey' => gsw_parts($uri)[2]]);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true, 'done' => true, 'message' => 'Liste gelöscht.', 'go' => ['act' => 'lists', 'tab' => gsp_get_field($map, 'purpose') === 'app.bsky.graph.defs#modlist' ? 'mod' : 'lists']];
}

// ---------------------------------------------------------------- Sperrlisten abonnieren
function gsl_mod_list(array $ctx, string $uri): array {
    $l = gsl_list($ctx, $uri, true);
    if (!gsl_is_mod($l)) throw new AtpcError('Das ist keine Sperrliste.');
    return $l;
}
function gsl_list_mute(array $ctx, array $in): array {
    $uri = gsl_ref($in, 'app.bsky.graph.list');
    $on = ($in['on'] ?? '') === '1';
    if ($on && ($in['ok'] ?? '') !== '1') throw new AtpcError('Bitte das Stummschalten bestätigen.');
    gsw_limit($ctx);
    // Aufheben geht auch, wenn die Liste selbst nicht mehr abrufbar ist
    try { $l = gsl_mod_list($ctx, $uri); } catch (AtpcError $e) { if ($on || $e->why !== 'gone') throw $e; $l = null; }
    if ($l !== null) {
        $muted = !empty(gsw_arr($l['viewer'] ?? null)['muted']);
        if ($on === $muted) throw new AtpcError($on ? 'Diese Liste ist schon stummgeschaltet.' : 'Diese Liste ist nicht stummgeschaltet.');
    }
    atpc_write($ctx['uid'], $ctx['acc'], $on ? 'app.bsky.graph.muteActorList' : 'app.bsky.graph.unmuteActorList', ['list' => $uri]);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true, 'message' => $on ? 'Liste stummgeschaltet.' : 'Stummschaltung aufgehoben.'];
}
function gsl_list_block(array $ctx, array $in): array {
    $uri = gsl_ref($in, 'app.bsky.graph.list');
    $on = ($in['on'] ?? '') === '1';
    if ($on && ($in['ok'] ?? '') !== '1') throw new AtpcError('Bitte das Blockieren bestätigen.');
    gsw_limit($ctx);
    if ($on) {
        if (gsl_block_rkey(gsw_arr(gsl_mod_list($ctx, $uri)['viewer'] ?? null), $ctx) !== '') throw new AtpcError('Diese Liste ist schon blockiert.');
        gsw_put($ctx, 'app.bsky.graph.listblock', atpc_tid(), ['$type' => 'app.bsky.graph.listblock', 'subject' => $uri, 'createdAt' => gsw_now_iso()], false);
        atpc_cache_drop($ctx['acc']);
        return ['ok' => true, 'message' => 'Liste blockiert.'];
    }
    $pds = (string)atpc_load($ctx['uid'], $ctx['acc'])['pds'];
    $rec = gsw_str($in['rec'] ?? '');
    $cur = atpc_rkey_ok($rec) ? atpc_record_raw($pds, $ctx['me'], 'app.bsky.graph.listblock', $rec) : null;
    if ($cur === null || (json_decode($cur['value'], true)['subject'] ?? '') !== $uri) {
        $rec = gsl_block_rkey(gsw_arr(gsl_list($ctx, $uri, true)['viewer'] ?? null), $ctx);
        if ($rec === '' || atpc_record_raw($pds, $ctx['me'], 'app.bsky.graph.listblock', $rec) === null) throw new AtpcError('Diese Liste ist nicht blockiert.');
    }
    atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.graph.listblock', 'rkey' => $rec]);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true, 'message' => 'Blockierung aufgehoben.'];
}

// ---------------------------------------------------------------- Starterpakete
function gsl_view_packs(array $ctx, string $nav, string $cursor): array {
    $head = $cursor !== '' ? '' : '<h2>Starterpakete</h2>' . $nav . gsw_note('Ein Starterpaket ist öffentlich: Wer es öffnet, kann den Personen darin folgen.');
    if (!$ctx['ord']) return ['ok' => true, 'title' => 'Listen', 'head' => $head, 'items' => gsp_allow_form($ctx), 'next' => null];
    if ($cursor === '') {
        if (gsl_can($ctx)) $head .= gsl_new('Neues Starterpaket', gsl_form('pack_save', [], '', '', false, false, 'Anlegen'));
        $head .= gsl_open_form('pack', 'Starterpaket öffnen (Adresse)', 'https://bsky.app/starter-pack/…');
    }
    $j = gsw_get($ctx, 'app.bsky.graph.getActorStarterPacks', ['actor' => $ctx['me'], 'limit' => GSW_PAGE, 'cursor' => $cursor]);
    $items = '';
    foreach (gsw_arr($j['starterPacks'] ?? null) as $s) {
        $s = gsw_arr($s);
        if (!gsw_parts(gsw_str($s['uri'] ?? '')) || !gsl_pack_ok($s, $ctx)) { $ctx['hidden']++; continue; }
        $r = gsw_arr($s['record'] ?? null);
        $items .= '<article class="gsw-row"><span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('liste') . '</span><div>' . gsw_go('pack', gsw_ref($s['uri']), '<b data-no-i18n>' . e(gsw_str($r['name'] ?? '')) . '</b>', 'gsw-who')
            . '<p class="gsw-note"><span>Personen:</span> <b>' . (int)($s['listItemCount'] ?? 0) . '</b></p></div></article>';
    }
    return gsw_result('Listen', $head, $items, $ctx, ['act' => 'lists', 'tab' => 'packs'], gsw_str($j['cursor'] ?? ''), 'Noch keine Starterpakete.');
}
function gsl_view_pack(array $ctx, array $in): array {
    if ($g = gsl_gate($ctx, 'Starterpaket')) return $g;
    $uri = gsl_ref($in, 'app.bsky.graph.starterpack');
    $cursor = gsw_cursor($in);
    $s = gsl_pack($ctx, $uri);
    $own = gsw_parts($uri)[0] === $ctx['me'];
    $can = gsl_can($ctx);
    $ref = gsw_ref($uri);
    $del = gsl_btn('pack_delete', 'loeschen', 'Starterpaket löschen', $ref . ' data-ask="Dieses Starterpaket löschen?"');
    if (!gsl_pack_ok($s, $ctx)) return gsw_result('Starterpaket', gsw_note('Starterpaket ausgeblendet.') . ($own && $can ? '<div class="gsw-tools">' . $del . '</div>' : ''), '', $ctx, null, '', '');
    $list = gsw_str(gsw_arr($s['list'] ?? null)['uri'] ?? '');
    $items = ''; $next = '';
    if (gsw_parts($list)) {
        $j = gsw_get($ctx, 'app.bsky.graph.getList', ['list' => $list, 'limit' => GSW_PAGE, 'cursor' => $cursor]);
        $items = gsl_members($ctx, gsw_arr($j['items'] ?? null), $own && $can ? $list : '', true);
        $next = gsw_str($j['cursor'] ?? '');
    }
    $head = '';
    if ($cursor === '') {
        $r = gsw_arr($s['record'] ?? null);
        $creator = gsw_arr($s['creator'] ?? null);
        $p = gsw_parts($uri);
        $head = '<h2 data-no-i18n>' . e(gsw_str($r['name'] ?? '')) . '</h2><p class="gsw-note"><span>Starterpaket</span> · <span>Personen:</span> <b>' . (int)(gsw_arr($s['list'] ?? null)['listItemCount'] ?? 0) . '</b></p>'
            . (!$own && gsw_actor_verdict($creator, $ctx) === 'ok' ? '<p class="gsw-note"><span>Von</span> ' . gsw_who($creator) . '</p>' : '')
            . (gsw_str($r['description'] ?? '') !== '' ? '<p data-no-i18n>' . e($r['description']) . '</p>' : '');
        $tools = $can ? gsl_btn('followplan', 'plus', 'Allen folgen …', $ref, 'btn btn-gold') : '';
        if ($own && $can) $tools .= gsw_go('packedit', $ref, gn_ui('bearbeiten') . ' <span>Bearbeiten</span>', 'btn btn-sm') . $del;
        $head .= '<div class="gsw-tools gsw-actor">' . $tools . gsw_link('https://bsky.app/starter-pack/' . rawurlencode($p[0]) . '/' . rawurlencode($p[2]), gn_ui('extern') . ' <span>Bluesky</span>', 'btn btn-sm') . '</div>';
        if ($ctx['write'] && !$can) $head .= gsw_note('Gerade ist das Schreiben gesperrt (Not-Aus oder Wartung).');
        foreach (gsw_arr($s['feeds'] ?? null) as $f) $head .= gsw_feed_row(gsw_arr($f), $ctx);
        if ($own && $can && gsw_parts($list)) $head .= gsl_add_form($list);
    }
    return gsw_result('Starterpaket', $head, $items, $ctx, ['act' => 'pack', 'did' => $in['did'], 'rkey' => $in['rkey']], $next, 'Noch niemand in diesem Starterpaket.');
}
function gsl_view_packedit(array $ctx, array $in): array {
    gsw_need_write($ctx);
    if ($g = gsl_gate($ctx, 'Starterpaket bearbeiten')) return $g;
    $uri = gsl_ref($in, 'app.bsky.graph.starterpack');
    gsl_mine($ctx, $uri);
    $view = gsl_pack($ctx, $uri, true);
    [$map, $cid] = gsl_record($ctx, $uri);
    $name = gsw_str(gsp_get_field($map, 'name')); $desc = gsw_str(gsp_get_field($map, 'description'));
    if (!gsl_pack_ok($view, $ctx) || gsw_verdict([], [$name, $desc], [], [], $ctx) !== 'ok') return gsw_result('Starterpaket bearbeiten', gsw_note('Starterpaket ausgeblendet.'), '', $ctx, null, '', '');
    $p = gsw_parts($uri);
    $items = gsl_form('pack_save', ['did' => $p[0], 'rkey' => $p[2], 'cid' => $cid], $name, $desc, false, false, 'Speichern') . '<p>' . gsw_go('pack', gsw_ref($uri), '<span>Abbrechen</span>', 'btn btn-sm') . '</p>';
    return ['ok' => true, 'title' => 'Starterpaket bearbeiten', 'head' => '<h2>Starterpaket bearbeiten</h2>', 'items' => $items, 'next' => null];
}
function gsl_pack_save(array $ctx, array $in): array {
    [$name, $desc] = gsl_texts($ctx, $in, GSL_PACK_NAME_G, 500);
    gsw_limit($ctx);
    if (gsw_str($in['rkey'] ?? '') !== '') {
        $uri = gsl_ref($in, 'app.bsky.graph.starterpack');
        gsl_mine($ctx, $uri);
        $done = gsl_update($ctx, $uri, gsw_str($in['cid'] ?? ''), ['name' => $name, 'description' => $desc]);
        $p = gsw_parts($uri);
        return ['ok' => true, 'message' => $done ? 'Gespeichert.' : 'Nichts geändert.', 'go' => ['act' => 'pack', 'did' => $p[0], 'rkey' => $p[2]]];
    }
    $listKey = atpc_tid();
    $list = 'at://' . $ctx['me'] . '/app.bsky.graph.list/' . $listKey;
    gsw_put($ctx, 'app.bsky.graph.list', $listKey, ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#referencelist', 'name' => mb_strcut($name, 0, GSL_NAME_B, 'UTF-8'), 'createdAt' => gsw_now_iso()], false);
    $rkey = atpc_tid();
    try { gsw_put($ctx, 'app.bsky.graph.starterpack', $rkey, ['$type' => 'app.bsky.graph.starterpack', 'name' => $name, 'list' => $list, 'createdAt' => gsw_now_iso()] + ($desc !== '' ? ['description' => $desc] : []), false); }
    catch (AtpcError $e) {
        // sicher nicht angelegt: die leere Liste wieder entfernen
        if ($e->why === 'denied') try { atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.graph.list', 'rkey' => $listKey]); } catch (AtpError $x) {}
        throw $e;
    } finally { atpc_cache_drop($ctx['acc']); }
    return ['ok' => true, 'message' => 'Starterpaket angelegt.', 'go' => ['act' => 'pack', 'did' => $ctx['me'], 'rkey' => $rkey]];
}
function gsl_pack_delete(array $ctx, array $in): array {
    $uri = gsl_ref($in, 'app.bsky.graph.starterpack');
    gsl_mine($ctx, $uri);
    if (($in['ok'] ?? '') !== '1') throw new AtpcError('Bitte das Löschen bestätigen.');
    gsw_limit($ctx);
    [$map] = gsl_record($ctx, $uri);
    $list = gsw_str(gsp_get_field($map, 'list'));
    $p = gsw_parts($list);
    // nur die eigene, zum Paket gehörende Liste mitlöschen – nie eine gewöhnliche Liste, auf die ein Paket zeigt
    if ($p && $p[0] === $ctx['me'] && $p[1] === 'app.bsky.graph.list') {
        $cur = atpc_record_raw((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], $ctx['me'], 'app.bsky.graph.list', $p[2]);
        if ($cur !== null && (json_decode($cur['value'], true)['purpose'] ?? '') === 'app.bsky.graph.defs#referencelist') {
            $total = 0;
            try { $total = (int)(gsl_list($ctx, $list, true)['listItemCount'] ?? 0); } catch (AtpcError $e) { if ($e->why !== 'gone') throw $e; }
            [$done, $removed, $hint] = gsl_delete_items($ctx, $list);
            atpc_cache_drop($ctx['acc']);
            if (!$done) return gsl_delete_rest($removed, $total, $hint);
            atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.graph.list', 'rkey' => $p[2]]);
        }
    }
    atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.graph.starterpack', 'rkey' => gsw_parts($uri)[2]]);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true, 'done' => true, 'message' => 'Starterpaket gelöscht.', 'go' => ['act' => 'lists', 'tab' => 'packs']];
}

// ---------------------------------------------------------------- „Allen folgen“
/**
 * Merker je KONTO (kurz, verschlüsselt; atpc_purge räumt ihn nach 2 Tagen weg): done DID → rkey der eben angelegten Folge-Einträge,
 * pending rkey → DID einer Portion mit unklarer Antwort
 */
function gsl_memo_key(array $ctx): string { return gsl_state_key($ctx, 'vf', 'folgen'); }
function gsl_memo(array $ctx): array { return gsl_state_load($ctx, gsl_memo_key($ctx)) + ['done' => [], 'pending' => []]; }
function gsl_memo_save(array $ctx, array $m): void { gsl_state_save($ctx, gsl_memo_key($ctx), $m); }
/** eine Sperre je Konto für alles, was folgt */
function gsl_follow_locked(array $ctx, callable $f): mixed {
    $lock = fopen(data_path('cache/gsw-follow-' . substr(hash('sha256', $ctx['me']), 0, 32) . '.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new AtpcError(GSL_LOCK_BUSY, 'busy');
    try { return $f(); }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}
/** unklare Portion nachsehen (applyWrites gilt ganz oder gar nicht). Nachsehen geht nicht → wirft, dann wird nichts gesendet */
function gsl_memo_settle(array $ctx): array {
    $m = gsl_memo($ctx);
    if (!$m['pending']) return $m;
    $first = (string)array_key_first($m['pending']);
    if (gsw_record_seen((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], $ctx['me'], 'app.bsky.graph.follow', $first) !== '') foreach ($m['pending'] as $rkey => $did) $m['done'][$did] = (string)$rkey;
    $m['pending'] = [];
    gsl_memo_save($ctx, $m);
    return $m;
}
/** einzelnes Folgen/Entfolgen: unter derselben Sperre; eben schon angelegt (die App-Ansicht hinkt nach) → nicht noch einmal */
function gsl_follow_one(array $ctx, string $did, bool $on, callable $toggle): array {
    return gsl_follow_locked($ctx, function () use ($ctx, $did, $on, $toggle) {
        $m = gsl_memo_settle($ctx);
        $have = (string)($m['done'][$did] ?? '');
        if ($on && $have !== '' && gsw_record_seen((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], $ctx['me'], 'app.bsky.graph.follow', $have) !== '') return ['ok' => true, 'rec' => $have];
        $r = $toggle();
        if ($on && ($r['rec'] ?? '') !== '') $m['done'][$did] = (string)$r['rec']; else unset($m['done'][$did]);
        gsl_memo_save($ctx, $m);
        return $r;
    });
}
/** nach dem Entfolgen per rkey: den Merker dazu vergessen */
function gsl_follow_forget(array $ctx, string $rkey): void {
    $m = gsl_memo($ctx);
    $left = array_filter($m['done'], fn($r) => $r !== $rkey);
    if (count($left) !== count($m['done'])) gsl_memo_save($ctx, ['done' => $left] + $m);
}
/** Prüfsumme der Auswahl: bestätigt wird genau diese */
function gsl_sum(array $batch): string { sort($batch, SORT_STRING); return substr(hash('sha256', implode("\n", $batch)), 0, 32); }
/** wem noch gefolgt werden kann → [DIDs, Liste nicht vollständig durchsucht] */
function gsl_follow_plan(array $ctx, string $uri, array $memo): array {
    $s = gsl_pack($ctx, $uri, true);
    if (!gsl_pack_ok($s, $ctx)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    $list = gsw_str(gsw_arr($s['list'] ?? null)['uri'] ?? '');
    if (!gsw_parts($list)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    $dids = []; $cursor = ''; $until = microtime(true) + GSL_SECONDS;
    for ($i = 0; $i < GSL_FOLLOW_PAGES && microtime(true) < $until; $i++) {
        $j = gsw_get_fresh($ctx, 'app.bsky.graph.getList', ['list' => $list, 'limit' => 100, 'cursor' => $cursor]);
        foreach (gsw_arr($j['items'] ?? null) as $item) {
            $a = gsw_arr(gsw_arr($item)['subject'] ?? null);
            $did = gsw_str($a['did'] ?? '');
            // schon gefolgt, blockiert, stumm, ausgeblendet (18+, Schutz): nie
            if (!atp_valid_did($did) || $did === $ctx['me'] || isset($memo['done'][$did]) || !empty(gsw_arr($a['viewer'] ?? null)['following']) || gsw_actor_verdict($a, $ctx) !== 'ok') continue;
            $dids[$did] = $did;
        }
        if (($cursor = gsw_str($j['cursor'] ?? '')) === '') break;
    }
    return [array_values($dids), $cursor !== ''];
}
function gsl_followplan(array $ctx, array $in): array {
    $uri = gsl_ref($in, 'app.bsky.graph.starterpack');
    gsw_limit($ctx);
    return gsl_follow_locked($ctx, function () use ($ctx, $uri) {
        [$dids, $partial] = gsl_follow_plan($ctx, $uri, gsl_memo_settle($ctx));
        if (!$dids) return ['ok' => false, 'error' => 'Hier ist niemand mehr, dem du folgen kannst.'];
        $batch = array_slice($dids, 0, GSL_FOLLOW_MAX);
        return ['ok' => true, 'n' => count($dids), 'batch' => count($batch), 'sum' => gsl_sum($batch), 'partial' => $partial];
    });
}
/** n und sum = die eben bestätigte Auswahl; höchstens 50 je Klick */
function gsl_followall(array $ctx, array $in): array {
    $uri = gsl_ref($in, 'app.bsky.graph.starterpack');
    $confirmed = (int)($in['n'] ?? 0);
    $sum = gsw_str($in['sum'] ?? '');
    if (($in['ok'] ?? '') !== '1' || $confirmed < 1 || $confirmed > GSL_FOLLOW_MAX) throw new AtpcError('Bitte die Anzahl bestätigen.');
    gsw_limit($ctx);
    return gsl_follow_locked($ctx, function () use ($ctx, $uri, $confirmed, $sum) {
        $memo = gsl_memo_settle($ctx);
        [$dids] = gsl_follow_plan($ctx, $uri, $memo);
        $batch = array_slice($dids, 0, GSL_FOLLOW_MAX);
        if (!$batch) return ['ok' => false, 'error' => 'Hier ist niemand mehr, dem du folgen kannst.'];
        if (count($batch) !== $confirmed || !hash_equals(gsl_sum($batch), $sum))
            return ['ok' => false, 'why' => 'count', 'n' => count($dids), 'batch' => count($batch), 'error' => 'Die Auswahl hat sich geändert – bitte noch einmal bestätigen.'];
        $writes = []; $pending = [];
        $now = gsw_now_iso();
        foreach ($batch as $did) {
            $rkey = atpc_tid();
            $pending[$rkey] = $did;
            $writes[] = ['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.graph.follow', 'rkey' => $rkey, 'value' => ['$type' => 'app.bsky.graph.follow', 'subject' => $did, 'createdAt' => $now]];
        }
        // erst merken, dann senden: bricht etwas ab, wird beim nächsten Klick nachgesehen
        gsl_memo_save($ctx, ['pending' => $pending] + $memo);
        try { atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.applyWrites', ['writes' => $writes]); }
        catch (AtpError $e) {
            if ($e instanceof AtpcError && $e->why === 'unknown') throw new AtpcError('Keine Antwort – ob gefolgt wurde, wird beim nächsten Klick zuerst nachgesehen.', 'unknown');
            gsl_memo_save($ctx, ['pending' => []] + $memo);
            throw $e;
        } finally { atpc_cache_drop($ctx['acc']); }
        foreach ($pending as $rkey => $did) $memo['done'][$did] = (string)$rkey;
        gsl_memo_save($ctx, ['pending' => []] + $memo);
        $left = count($dids) - count($batch);
        return ['ok' => true, 'followed' => count($batch), 'left' => $left,
            'message' => count($batch) . ' Personen gefolgt' . ($left > 0 ? ', noch ' . $left . ' offen – „Allen folgen“ setzt fort.' : '.')];
    });
}
