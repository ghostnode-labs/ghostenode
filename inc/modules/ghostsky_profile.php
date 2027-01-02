<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 4a: Profil bearbeiten und Beitrag anheften, Stummschalten und Blockieren, Melden, dazu die „Mehr“-Menüs.
 * Eigene Umsetzung; Felder und Grenzen nach den Lexicons app.bsky.actor.profile, app.bsky.graph.*, com.atproto.moderation.* (nur
 * nachgelesen).
 *
 *  - Profil: Datensatz app.bsky.actor.profile/self lesen, nur die geänderten Felder ersetzen (alle anderen bleiben Zeichen für Zeichen),
 *    mit swapRecord schreiben. Inzwischen geändert → nichts überschreiben, neu laden.
 *  - Alles nur auf Klick, mit Schreib-Zustimmung und „Profil und Ordnung“ (Aufrufer: gsw_write_api).
 *  - Meldungen gehen an den Moderationsdienst von Bluesky; gegen doppeltes Senden bleibt nur eine Prüfsumme (atpc_pub).
 */

/** Aktionsnamen dieser Etappe (alle schreiben und brauchen „Profil und Ordnung“) */
const GSP_ACTS = ['muteactor', 'blockactor', 'hidepost', 'report', 'word_save', 'word_delete', 'feed_pin', 'feed_move', 'feed_remove', 'feed_add', 'profile_save', 'pinpost', 'hidden_trim'];
/** Feld im Formular => [Feld im Datensatz, Grapheme, Byte, Name] */
const GSP_FIELDS = ['name' => ['displayName', 64, 640, 'Anzeigename'], 'description' => ['description', 256, 2560, 'Beschreibung'],
    'pronouns' => ['pronouns', 20, 200, 'Pronomen'], 'website' => ['website', 2000, 2000, 'Webseite']];
const GSP_IMG_BYTES = 950000;   // Lexicon: höchstens 1000000
const GSP_REPORT_G = 2000;
const GSP_REPORT_B = 20000;
const GSP_REASONS = [
    'spam' => ['com.atproto.moderation.defs#reasonSpam', 'Spam'],
    'regeln' => ['com.atproto.moderation.defs#reasonViolation', 'Verstoß gegen Regeln oder Gesetze'],
    'irre' => ['com.atproto.moderation.defs#reasonMisleading', 'Irreführung oder falsche Identität'],
    'sexuell' => ['com.atproto.moderation.defs#reasonSexual', 'Sexueller Inhalt ohne Kennzeichnung'],
    'grob' => ['com.atproto.moderation.defs#reasonRude', 'Belästigung oder Beleidigung'],
    'kinder' => ['tools.ozone.report.defs#reasonChildSafetyOther', 'Gefährdung von Minderjährigen'],
    'sonst' => ['com.atproto.moderation.defs#reasonOther', 'Etwas anderes'],
];

/** Knopf „Profil und Ordnung erlauben“ (gewöhnliches Formular an ghostsky.php, behält Lesen bzw. Schreiben bei) */
function gsp_allow_form(array $ctx): string {
    $who = $ctx['handle'] !== '' ? $ctx['handle'] : $ctx['me'];
    return '<div class="gsw-allow"><p class="gsw-note">Für Profil, Stummschalten, Blockieren, stumme Wörter, Feeds, Listen, Sperrlisten, Starterpakete, Label-Dienste, Live-Status und Melden braucht die Verbindung zusätzliche Rechte. Bluesky fragt dich danach; alles wird nur auf deinen Klick benutzt.</p>'
        . '<form method="post" action="ghostsky.php">' . csrf_field() . '<input type="hidden" name="act" value="connect">'
        . '<input type="hidden" name="handle" value="' . e($who) . '"><input type="hidden" name="mode" value="' . ($ctx['write'] ? 'schreiben' : 'lesen') . '"><input type="hidden" name="ord" value="1">'
        . '<button type="submit" class="btn btn-sm">' . gn_ui('schild') . ' <span>Profil und Ordnung erlauben</span></button></form></div>';
}

// ---------------------------------------------------------------- Menüs
function gsp_menu(string $items): string {
    return '<details class="gsw-menu"><summary class="gsw-count" aria-label="Mehr" title="Mehr">' . gn_ui('mehr') . '</summary><div class="gsw-menu-box">' . $items . '</div></details>';
}
function gsp_item(string $ord, string $icon, string $text, string $attrs): string {
    return '<button type="button" class="gsw-item" data-ord="' . $ord . '"' . $attrs . '>' . gn_ui($icon) . ' <span>' . $text . '</span></button>';
}
/** Stummschalten, Blockieren, Melden für eine Person (ProfileView*) */
function gsp_actor_items(array $a, array $ctx, bool $report = true): string {
    $did = gsw_str($a['did'] ?? '');
    if (!$ctx['write'] || $did === $ctx['me'] || !atp_valid_did($did)) return '';
    $v = gsw_arr($a['viewer'] ?? null);
    $who = ' data-actor="' . e($did) . '"';
    // Handle nur, wenn das Konto selbst gezeigt werden darf (18+, Schutzfilter, gesperrt) – eigene Stumm-/Block-Angaben zählen dabei nicht
    $plain = $a; unset($plain['viewer']);
    $name = gsw_actor_verdict($plain, $ctx) === 'ok' ? ' data-who="@' . e(gsw_str($a['handle'] ?? '')) . '"' : '';
    // über eine Liste: kein Knopf, der nichts ändern könnte
    $mute = is_array($v['mutedByList'] ?? null) ? gsp_via_list('Über eine Liste stummgeschaltet', $v['mutedByList'], $ctx)
        : (!empty($v['muted']) ? gsp_item('muteactor', 'ton', 'Stummschaltung aufheben', $who . ' data-on=""') : gsp_item('muteactor', 'stumm', 'Stummschalten', $who . ' data-on="1"'));
    $rec = gsp_block_rkey($v, $ctx);
    $list = gsp_block_list($v);
    if ($rec !== '') $block = gsp_item('blockactor', 'offen', 'Blockierung aufheben', $who . ' data-on="" data-rec="' . e($rec) . '"') . ($list === null ? '' : gsp_via_list('Zusätzlich über eine Liste blockiert', $list, $ctx));
    else $block = $list !== null ? gsp_via_list('Über eine Liste blockiert', $list, $ctx) : gsp_item('blockactor', 'verboten', 'Blockieren', $who . ' data-on="1"' . $name);
    return gsp_item('lists_for', 'liste', 'Zu Liste hinzufügen', $who . $name) . $mute . $block . ($report ? gsp_item('report', 'flagge', 'Konto melden', $who . $name) : '');
}
/** rkey des EIGENEN Block-Datensatzes; viewer.blocking kann auch auf eine Liste zeigen */
function gsp_block_rkey(array $viewer, array $ctx): string {
    $p = gsw_parts(gsw_str($viewer['blocking'] ?? ''));
    return $p && $p[0] === $ctx['me'] && $p[1] === 'app.bsky.graph.block' ? $p[2] : '';
}
/** Blockiert über eine Liste? → deren Angaben (ggf. leer), sonst null */
function gsp_block_list(array $viewer): ?array {
    if (is_array($viewer['blockingByList'] ?? null)) return $viewer['blockingByList'];
    return (gsw_parts(gsw_str($viewer['blocking'] ?? ''))[1] ?? '') === 'app.bsky.graph.list' ? [] : null;
}
/** Hinweis „über eine Liste“, mit Name nur, wenn er durch die Filter kommt */
function gsp_via_list(string $text, array $list, array $ctx): string {
    $name = gsw_str($list['name'] ?? '');
    if ($name !== '' && gsw_verdict(gsla_labels($ctx, gsw_str(gsw_arr($list['creator'] ?? null)['did'] ?? ''), gsw_arr($list['labels'] ?? null)), [$name], [], [], $ctx) !== 'ok') $name = '';
    return '<p class="gsw-note gsw-vialist"><span>' . $text . '</span>' . ($name === '' ? '' : ': <b data-no-i18n>' . e($name) . '</b>') . '</p>';
}
function gsp_actor_menu(array $a, array $ctx): string { $i = gsp_actor_items($a, $ctx); return $i === '' ? '' : gsp_menu($i); }
/** in Hinweisen (blockiert, ausgeblendet): die Knöpfe ohne Menü */
function gsp_actor_actions(array $a, array $ctx): string { $i = gsp_actor_items($a, $ctx); return $i === '' ? '' : '<div class="gsw-tools gsw-actor">' . $i . '</div>'; }
/** angehefteter eigener Beitrag (Adresse), je Anfrage einmal geholt */
function gsp_own_pinned(array &$ctx): string {
    if (!isset($ctx['pinned'])) {
        try { $ctx['pinned'] = gsw_str(gsw_arr(gsw_get($ctx, 'app.bsky.actor.getProfile', ['actor' => $ctx['me']])['pinnedPost'] ?? null)['uri'] ?? ''); }
        catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; $ctx['pinned'] = ''; }
    }
    return $ctx['pinned'];
}
/** „Mehr“ an einem Beitrag; nur mit Schreibrecht aufrufen */
function gsp_post_menu(array $p, array &$ctx, string $ref): string {
    $uri = gsw_str($p['uri'] ?? '');
    $a = gsw_arr($p['author'] ?? null);
    $muted = !empty(gsw_arr($p['viewer'] ?? null)['threadMuted']);
    $thread = '<button type="button" class="gsw-do gsw-item" data-do="mute"' . $ref . ' data-rec="" aria-pressed="' . ($muted ? 'true' : 'false') . '">' . gn_ui('glocke-aus') . ' <span>Gespräch stummschalten</span></button>';
    if ((gsw_parts($uri)[0] ?? '') === $ctx['me']) {
        $pinned = gsp_own_pinned($ctx) === $uri;
        return gsp_menu(gsp_item('pinpost', 'anheften', $pinned ? 'Vom Profil lösen' : 'Am Profil anheften', $ref . ' data-on="' . ($pinned ? '' : '1') . '"') . $thread
            . '<button type="button" class="gsw-del gsw-item"' . $ref . '>' . gn_ui('loeschen') . ' <span>Beitrag löschen</span></button>');
    }
    $who = ' data-who="@' . e(gsw_str($a['handle'] ?? '')) . '"';
    // „Melden“ gilt hier dem Beitrag; das Konto meldet man über sein Profil
    return gsp_menu($thread . gsp_item('hidepost', 'auge-zu', 'Beitrag ausblenden', $ref . ' data-on="1"') . gsp_actor_items($a, $ctx, false) . gsp_item('report', 'flagge', 'Beitrag melden', $ref . $who));
}
/** Fenster „Melden“, „Zu Liste hinzufügen“ und „Rechte erlauben“ (zwischen den Seitenleisten) */
function gsp_dialogs_html(array $ctx): string {
    $opts = '';
    foreach (GSP_REASONS as $k => [, $name]) $opts .= '<option value="' . $k . '">' . $name . '</option>';
    return '<div class="gsw-dlg" id="gswReport" hidden role="dialog" aria-modal="true" aria-labelledby="gswRT"><form class="gsw-box" id="gswReportForm" data-konto="' . (int)$ctx['acc'] . '">'
        . '<h2 id="gswRT">Melden</h2><p class="gsw-note"><span>Betrifft</span> <b data-no-i18n id="gswRWho"></b></p>'
        . '<p class="gsw-note">Die Meldung geht an die Bluesky-Moderation (moderation.bsky.app), nicht an GhostNode. Sie enthält den gemeldeten Beitrag bzw. das Konto, deinen Grund, deinen Text und dein Konto als Absender.</p>'
        . '<label class="gsw-f"><span>Grund</span><select name="reason">' . $opts . '</select></label>'
        . '<label class="gsw-f"><span>Erklärung (freiwillig)</span><textarea name="text" rows="4" maxlength="' . GSP_REPORT_G . '"></textarea></label>'
        . '<p class="gsw-note" id="gswRMsg" role="status" aria-live="polite"></p>'
        . '<div class="gsw-send"><button type="submit" class="btn btn-gold">Meldung senden</button><button type="button" class="btn gsw-dlgclose">Abbrechen</button></div></form></div>'
        . '<div class="gsw-dlg" id="gswLists" hidden role="dialog" aria-modal="true" aria-labelledby="gswLT"><div class="gsw-box"><h2 id="gswLT">Zu Liste hinzufügen</h2>'
        . '<p class="gsw-note"><b data-no-i18n id="gswLWho"></b></p><div id="gswLBody" class="gsw-members"></div><p class="gsw-note" id="gswLMsg" role="status" aria-live="polite"></p>'
        . '<div class="gsw-send"><button type="button" class="btn gsw-dlgclose">Schließen</button></div></div></div>'
        . '<div class="gsw-dlg" id="gswAllow" hidden role="dialog" aria-modal="true" aria-labelledby="gswAT"><div class="gsw-box"><h2 id="gswAT">Rechte erlauben</h2><div id="gswABody"></div>'
        . '<div class="gsw-send"><button type="button" class="btn gsw-dlgclose">Abbrechen</button></div></div></div>';
}

// ---------------------------------------------------------------- Stummschalten und Blockieren
function gsp_target_actor(array $ctx, array $in): string {
    $did = gsw_str($in['actor'] ?? '');
    if (!atp_valid_did($did) || $did === $ctx['me']) throw new AtpcError('Unbekannte Aktion.');
    return $did;
}
function gsp_mute_actor(array $ctx, array $in): array {
    $did = gsp_target_actor($ctx, $in);
    $on = ($in['on'] ?? '') === '1';
    gsw_limit($ctx);
    // nie Erfolg melden, wenn sich nichts ändert (nicht abrufbare Konten: ausführen wie verlangt)
    $v = gsp_viewer_now($ctx, $did);
    if ($v !== null) {
        $byList = is_array($v['mutedByList'] ?? null);
        if (!$on && $byList) throw new AtpcError('Dieses Konto ist über eine Liste stummgeschaltet – das lässt sich nur an der Liste ändern.');
        if (!$on && empty($v['muted'])) throw new AtpcError('Dieses Konto ist nicht stummgeschaltet.');
        if ($on && !empty($v['muted']) && !$byList) throw new AtpcError('Dieses Konto ist schon stummgeschaltet.');
    }
    atpc_write($ctx['uid'], $ctx['acc'], $on ? 'app.bsky.graph.muteActor' : 'app.bsky.graph.unmuteActor', ['actor' => $did]);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true];
}
/** frische Angaben zum Verhältnis; null = Konto nicht abrufbar (z. B. deaktiviert) */
function gsp_viewer_now(array $ctx, string $did): ?array {
    try { return gsw_arr(gsw_get_fresh($ctx, 'app.bsky.actor.getProfile', ['actor' => $did])['viewer'] ?? null); }
    catch (AtpcError $e) { if ($e->why !== 'gone') throw $e; return null; }
}
function gsp_block_actor(array $ctx, array $in): array {
    $did = gsp_target_actor($ctx, $in);
    $on = ($in['on'] ?? '') === '1';
    if ($on && ($in['ok'] ?? '') !== '1') throw new AtpcError('Bitte das Blockieren bestätigen.');
    $rec = gsw_str($in['rec'] ?? '');
    gsw_limit($ctx);
    if ($on) {
        if (gsp_block_rkey((array)gsp_viewer_now($ctx, $did), $ctx) !== '') throw new AtpcError('Dieses Konto ist schon blockiert.');
        atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.createRecord', ['collection' => 'app.bsky.graph.block', 'rkey' => atpc_tid(),
            'record' => ['$type' => 'app.bsky.graph.block', 'subject' => $did, 'createdAt' => gsw_now_iso()]]);
    } else {
        // Löschen eines nicht vorhandenen Datensatzes meldet der Server auch als Erfolg: darum vorher nachsehen
        $pds = (string)atpc_load($ctx['uid'], $ctx['acc'])['pds'];
        if (!atpc_rkey_ok($rec) || gsw_record_seen($pds, $ctx['me'], 'app.bsky.graph.block', $rec) === '') {
            $v = (array)gsp_viewer_now($ctx, $did);
            $rec = gsp_block_rkey($v, $ctx);
            if ($rec === '') throw new AtpcError(gsp_block_list($v) !== null ? 'Dieses Konto ist über eine Liste blockiert – das lässt sich nur an der Liste ändern.' : 'Dieses Konto ist nicht blockiert.');
        }
        // löschen kann nur den eigenen Datensatz dieser Sammlung treffen (repo setzt der Kern)
        atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => 'app.bsky.graph.block', 'rkey' => $rec]);
    }
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true];
}
/** Übersichten „Stummgeschaltet“, „Blockiert“ und die Reiter zu Wörtern und Ausgeblendetem */
function gsp_view_order(array $ctx, array $in): array {
    $tab = gsw_str($in['tab'] ?? '') ?: 'muted';
    $tabs = ['muted' => 'Stummgeschaltet', 'blocked' => 'Blockiert', 'words' => 'Stumme Wörter', 'hidden' => 'Ausgeblendet', 'labels' => 'Labeler'];
    if (!isset($tabs[$tab])) throw new AtpcError('Unbekannte Aktion.');
    $cursor = gsw_cursor($in);
    $t = [];
    foreach ($tabs as $k => $name) $t[] = [$name, 'order', ' data-tab="' . $k . '"', $k === $tab, false];
    $head = $cursor === '' ? '<h2>Stumm & blockiert</h2>' . gsw_tabs($t, 'Stumm & blockiert') : '';
    if ($tab === 'labels') return gsla_view($ctx, '<h2>Stumm & blockiert</h2>' . gsw_tabs($t, 'Stumm & blockiert'));
    if ($tab === 'words') return gsp_view_words($ctx, '<h2>Stumm & blockiert</h2>' . gsw_tabs($t, 'Stumm & blockiert'), $in);
    if ($tab === 'hidden') return gsp_view_hidden($ctx, '<h2>Stumm & blockiert</h2>' . gsw_tabs($t, 'Stumm & blockiert'), $in);
    if (!$ctx['ord']) return ['ok' => true, 'title' => 'Stumm & blockiert', 'head' => $head, 'items' => gsp_allow_form($ctx), 'next' => null];
    $blocked = $tab === 'blocked';
    $head .= $cursor !== '' ? '' : gsw_note($blocked ? 'Blockieren ist bei Bluesky öffentlich sichtbar.' : 'Stummschalten sieht niemand außer dir.');
    $j = gsw_get($ctx, $blocked ? 'app.bsky.graph.getBlocks' : 'app.bsky.graph.getMutes', ['limit' => GSW_PAGE, 'cursor' => $cursor]);
    $can = $ctx['write'] && !gsw_write_blocked();
    $items = '';
    foreach (gsw_arr($j[$blocked ? 'blocks' : 'mutes'] ?? null) as $a) {
        $a = gsw_arr($a);
        $did = gsw_str($a['did'] ?? '');
        $v = gsw_arr($a['viewer'] ?? null);
        $rec = gsp_block_rkey($v, $ctx);
        // ohne die eigenen Stumm-/Block-Angaben: sonst wäre hier alles weg; 18+ und Schutzfilter gelten weiter
        $plain = $a; unset($plain['viewer']);
        $row = gsw_actor_row($plain, $ctx);
        if ($row === '' || !atp_valid_did($did)) continue;
        $button = fn(string $ord, string $icon, string $text, string $extra) => !$can ? '' : '<button type="button" class="btn btn-sm" data-ord="' . $ord . '" data-actor="' . e($did) . '" data-on=""' . $extra . '>' . gn_ui($icon) . ' <span>' . $text . '</span></button>';
        if ($blocked) {
            $list = gsp_block_list($v);
            $extra = $rec === '' && $list !== null ? gsp_via_list('Über eine Liste blockiert', $list, $ctx) : $button('blockactor', 'offen', 'Blockierung aufheben', ' data-rec="' . e($rec) . '"');
        } else $extra = is_array($v['mutedByList'] ?? null) ? gsp_via_list('Über eine Liste stummgeschaltet', $v['mutedByList'], $ctx) : $button('muteactor', 'ton', 'Stummschaltung aufheben', '');
        $row = substr($row, 0, -strlen('</div></article>')) . $extra . '</div></article>';
        $items .= $row;
    }
    return gsw_result('Stumm & blockiert', $head, $items, $ctx, ['act' => 'order', 'tab' => $tab], gsw_str($j['cursor'] ?? ''), $blocked ? 'Du hast niemanden blockiert.' : 'Du hast niemanden stummgeschaltet.');
}

// ---------------------------------------------------------------- Profil
function gsp_profile_record(array $ctx): ?array {
    return atpc_record_raw((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], $ctx['me'], 'app.bsky.actor.profile', 'self');
}
/** neuer Datensatz bzw. der vorhandene als [Felder, Stand (null = noch keiner)] */
function gsp_profile_map(?array $cur): array {
    if ($cur !== null) return [gsp_map($cur['value']), $cur['cid']];
    $m = [];
    gsp_set($m, '$type', 'app.bsky.actor.profile');
    gsp_set($m, 'createdAt', gsw_now_iso());
    return [$m, null];
}
function gsp_profile_write(array $ctx, array $map, ?string $swap): void {
    try { atpc_put_profile($ctx['uid'], $ctx['acc'], gsp_obj($map), $swap); }
    finally { atpc_cache_drop($ctx['acc']); }
}
function gsp_view_edit(array $ctx): array {
    gsw_need_write($ctx);
    if (!$ctx['ord']) return ['ok' => true, 'title' => 'Profil bearbeiten', 'head' => '<h2>Profil bearbeiten</h2>', 'items' => gsp_allow_form($ctx), 'next' => null];
    $p = atpc_xrpc($ctx['uid'], $ctx['acc'], 'app.bsky.actor.getProfile', ['actor' => $ctx['me']], gsla_accept($ctx), true);
    $plain = $p; unset($plain['viewer']);
    // dieselben Filter wie beim Ansehen des Profils – auch für die eigenen Bilder
    if (gsw_actor_verdict($plain, $ctx) !== 'ok') return gsw_result('Profil bearbeiten', gsw_note('Dieses Profil ist ausgeblendet.'), '', $ctx, null, '', '');
    $cur = gsp_profile_record($ctx);
    [$map] = gsp_profile_map($cur);
    $val = fn(string $f) => gsw_str(gsp_get_field($map, $f));
    // auch jeder Wert aus dem Datensatz, der gleich im Formular steht (die Ansicht kennt z. B. Pronomen und Webseite nicht immer)
    if (!gsp_values_ok($map, $ctx)) return gsw_result('Profil bearbeiten', gsw_note('Dieses Profil ist ausgeblendet.'), '', $ctx, null, '', '');
    $field = function (string $k) use ($val): string {
        [$f, $max, , $name] = GSP_FIELDS[$k];
        $attr = ' name="' . $k . '" data-max="' . $max . '" autocomplete="off"';
        return '<label class="gsw-f"><span>' . $name . '</span>' . ($k === 'description' ? '<textarea rows="5"' . $attr . '>' . "\n" . e($val($f)) . '</textarea>'
            : '<input type="' . ($k === 'website' ? 'url' : 'text') . '"' . $attr . ' value="' . e($val($f)) . '">')
            . ($k === 'website' ? '' : '<small class="gsw-cnt" aria-live="polite"></small>') . '</label>';
    };
    $image = function (string $k, string $name, string $remove) use ($p, $map): string {
        $src = gsw_cdn($p[$k] ?? '');
        return '<fieldset class="gsw-pref gsw-editimg"><legend>' . $name . '</legend>' . ($src !== '' ? '<img class="' . ($k === 'avatar' ? 'gsw-av' : 'gsw-banner') . '" src="' . e($src) . '" alt="" referrerpolicy="no-referrer">' : '')
            . '<label class="gsw-f"><span>Neues Bild</span><input type="file" name="' . $k . '" accept="image/jpeg,image/png,image/webp,image/gif"></label>'
            . (isset($map[$k]) ? '<label class="gsw-check"><input type="checkbox" name="rm_' . $k . '" value="1"> <span>' . $remove . '</span></label>' : '') . '</fieldset>';
    };
    $items = '<form class="gsw-edit" data-ordform="profile_save" novalidate><input type="hidden" name="cid" value="' . e($cur['cid'] ?? '') . '">'
        . $field('name') . $field('description') . $field('pronouns') . $field('website')
        . $image('avatar', 'Profilbild', 'Profilbild entfernen') . $image('banner', 'Titelbild', 'Titelbild entfernen')
        . '<p class="gsw-note">Bilder werden vor dem Senden neu kodiert (ohne Aufnahme- und Ortsangaben). Dein Profil ist öffentlich.</p>'
        . '<p class="gsw-note" role="status"></p><div class="gsw-send"><button type="submit" class="btn btn-gold">Speichern</button>'
        . gsw_go('me', '', '<span>Abbrechen</span>', 'btn') . '</div></form>';
    return ['ok' => true, 'title' => 'Profil bearbeiten', 'head' => '<h2>Profil bearbeiten</h2>', 'items' => $items, 'next' => null];
}
/** dürfen die Texte des Datensatzes angezeigt werden? */
function gsp_values_ok(array $map, array $ctx): bool {
    return gsw_verdict([], array_map(fn($f) => gsw_str(gsp_get_field($map, $f[0])), array_values(GSP_FIELDS)), [], [], $ctx) === 'ok';
}
/** Konflikt: nichts überschreiben; der Browser behält die Eingaben und stellt den aktuellen Stand daneben */
function gsp_profile_stale(array $ctx): array {
    $r = ['ok' => false, 'why' => 'swap', 'error' => 'Dein Profil wurde inzwischen anderswo geändert – nichts überschrieben. Deine Eingaben sind noch da, daneben steht der aktuelle Stand.'];
    $cur = gsp_profile_record($ctx);
    [$map] = gsp_profile_map($cur);
    if (gsp_values_ok($map, $ctx)) $r += ['cid' => (string)($cur['cid'] ?? ''), 'current' => array_map(fn($f) => gsw_str(gsp_get_field($map, $f[0])), GSP_FIELDS)];
    return $r;
}
function gsp_profile_save(array $ctx, array $in, array $files): array {
    gsw_limit($ctx);
    $cur = gsp_profile_record($ctx);
    if (($cur['cid'] ?? '') !== gsw_str($in['cid'] ?? '')) return gsp_profile_stale($ctx);
    [$map, $swap] = gsp_profile_map($cur);
    $changed = []; $texts = [];
    foreach (GSP_FIELDS as $k => [$f, $maxG, $maxB, $name]) {
        if (!isset($in[$k]) || !is_string($in[$k])) continue;   // nicht mitgeschickt: unverändert
        $new = str_replace("\r\n", "\n", $in[$k]);
        if (!mb_check_encoding($new, 'UTF-8')) throw new AtpcError('Der Text ist unlesbar.');
        if ($new === str_replace("\r\n", "\n", gsw_str(gsp_get_field($map, $f)))) continue;   // unverändert: kein Zeichen anfassen
        $new = trim($new);
        if (gsw_graphemes($new) > $maxG || strlen($new) > $maxB) throw new AtpcError($name . ': zu lang.');
        if ($k === 'website' && $new !== '' && !gsw_url_ok($new)) throw new AtpcError('Bitte eine vollständige Adresse mit http(s) angeben.');
        gsp_set($map, $f, $new === '' ? null : $new);
        $changed[] = $f; if ($new !== '') $texts[] = $new;
    }
    $upload = [];
    foreach (['avatar' => 1000, 'banner' => 2000] as $k => $side) {
        $file = gsw_files($files, $k, 1, 12582912);
        if ($file) $upload[$k] = gsw_image_prepare(reset($file), GSP_IMG_BYTES, $side)[0];
        elseif (($in['rm_' . $k] ?? '') === '1' && isset($map[$k])) { unset($map[$k]); $changed[] = $k; }
    }
    if (!$changed && !$upload) return ['ok' => true, 'message' => 'Nichts geändert.'];
    gsw_guard_content($ctx, $texts, [], []);
    // erst hochladen, wenn alles geprüft ist
    foreach ($upload as $k => $bytes) gsp_set($map, $k, gsw_blob($ctx, $bytes, 'image/jpeg'));
    try { gsp_profile_write($ctx, $map, $swap); }
    catch (AtpcError $e) { if ($e->why === 'swap') return gsp_profile_stale($ctx); throw $e; }
    return ['ok' => true, 'message' => 'Profil gespeichert.'];
}
/** eigenen Beitrag am Profil anheften bzw. lösen */
function gsp_pin_post(array $ctx, array $in): array {
    $uri = gsw_uri_from($in, 'app.bsky.feed.post');
    if (gsw_parts($uri)[0] !== $ctx['me']) throw new AtpcError('Nur eigene Beiträge lassen sich anheften.');
    $on = ($in['on'] ?? '') === '1';
    gsw_limit($ctx);
    $post = $on ? gsw_target_post($ctx, $uri) : null;
    [$map, $swap] = gsp_profile_map(gsp_profile_record($ctx));
    if ($on) gsp_set($map, 'pinnedPost', gsw_strong($post));
    elseif ((gsp_get_field($map, 'pinnedPost')['uri'] ?? '') === $uri) unset($map['pinnedPost']);
    else throw new AtpcError('Dieser Beitrag ist nicht angeheftet.');
    try { gsp_profile_write($ctx, $map, $swap); }
    catch (AtpcError $e) { if ($e->why === 'swap') throw new AtpcError('Dein Profil wurde gerade anderswo geändert – bitte noch einmal versuchen.', 'swap'); throw $e; }
    return ['ok' => true];
}

// ---------------------------------------------------------------- Melden
/** Beitrag (did + rkey) oder Person (actor) an die Bluesky-Moderation; dieselbe Meldung geht nie zweimal raus */
function gsp_report(array $ctx, array $in): array {
    if (!isset(GSP_REASONS[$in['reason'] ?? ''])) throw new AtpcError('Bitte einen Grund wählen.');
    $reason = GSP_REASONS[$in['reason']][0];
    $text = trim(str_replace("\r\n", "\n", gsw_str($in['text'] ?? '')));
    if (!mb_check_encoding($text, 'UTF-8')) throw new AtpcError('Der Text ist unlesbar.');
    if (gsw_graphemes($text) > GSP_REPORT_G || strlen($text) > GSP_REPORT_B) throw new AtpcError('Der Text ist zu lang (höchstens ' . GSP_REPORT_G . ' Zeichen).');
    if (($in['ok'] ?? '') !== '1') throw new AtpcError('Bitte die Meldung bestätigen.');
    gsw_limit($ctx);
    if (gsw_str($in['actor'] ?? '') !== '') {
        $did = gsp_target_actor($ctx, $in);
        $subject = ['$type' => 'com.atproto.admin.defs#repoRef', 'did' => $did];
        $what = $did;
    } else {
        $what = gsw_uri_from($in, 'app.bsky.feed.post');
        if (gsw_parts($what)[0] === $ctx['me']) throw new AtpcError('Unbekannte Aktion.');
        // auch ausgeblendete Beiträge müssen sich melden lassen: hier ohne Inhaltsfilter
        $p = gsw_arr(gsw_arr(gsw_get_fresh($ctx, 'app.bsky.feed.getPosts', ['uris' => [$what]])['posts'] ?? null)[0] ?? null);
        if (($p['uri'] ?? '') !== $what || gsw_str($p['cid'] ?? '') === '') throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
        $subject = ['$type' => 'com.atproto.repo.strongRef'] + gsw_strong($p);
    }
    $once = 'm' . substr(hash('sha256', implode("\n", [$ctx['me'], $what, $reason, $text])), 0, 39);
    if (atpc_q('INSERT OR IGNORE INTO atpc_pub (user_id, einmal, session_id, data, updated) VALUES (?, ?, ?, ?, ?)', [$ctx['uid'], $once, $ctx['acc'], 'meldung', atpc_now()])->rowCount() !== 1)
        return ['ok' => false, 'why' => 'doppelt', 'error' => 'Diese Meldung wurde schon gesendet – sie geht nicht noch einmal raus.'];
    try {
        atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.moderation.createReport', ['reasonType' => $reason, 'subject' => $subject] + ($text !== '' ? ['reason' => $text] : []));
    } catch (AtpError $e) {   // auch Fehler der Anmelde-Erneuerung (AtpError): dann wurde nichts gesendet
        // ohne Antwort kann sie angekommen sein: Merker bleibt
        if ($e instanceof AtpcError && $e->why === 'unknown') return ['ok' => false, 'why' => 'unknown', 'error' => 'Keine Antwort – die Meldung kann angekommen sein und wird nicht noch einmal gesendet.'];
        atpc_q('DELETE FROM atpc_pub WHERE user_id = ? AND einmal = ?', [$ctx['uid'], $once]);
        throw $e;
    }
    return ['ok' => true, 'message' => 'Meldung gesendet.'];
}
