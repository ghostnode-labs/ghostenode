<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 4b: Label-Dienste (Labeler) abonnieren und je Label „ausblenden / warnen / aus“. Eigene Umsetzung; Felder
 * nach den Lexicons app.bsky.labeler.*, app.bsky.actor.defs#labelersPref/#contentLabelPref (nur nachgelesen).
 *
 *  - Geschrieben wird NUR über gsp_prefs_update() (putPreferences ersetzt alles – Fremdes bleibt Zeichen für Zeichen).
 *  - Die 18+-Einstellungen von Bluesky (adultContentPref, Labels für Erwachsene) werden nie geändert.
 *  - Die Einstellungen hier machen nur STRENGER: „aus“ schaltet nur die Warnung bzw. das Ausblenden durch diesen Labeler ab, nie unsere
 *    Filter, das 18+-Tor oder den Schutz Minderjähriger. Ein Label, das sein Dienst als „nur Erwachsene“ führt, bleibt hinter unserem Tor.
 *  - Der Moderationsdienst von Bluesky ist immer dabei und nicht abwählbar.
 */

const GSA_BSKY = 'did:plc:ar7c4by46qjdydhdevvrndac';
const GSA_LABELERS = 'app.bsky.actor.defs#labelersPref';
const GSA_LABELPREF = 'app.bsky.actor.defs#contentLabelPref';
const GSA_VIS = ['hide' => 'Ausblenden', 'warn' => 'Warnen', 'ignore' => 'Aus'];
const GSA_MAX_LABELS = 50;   // je Labeler angezeigt
const GSA_NOT_MINE = 'Diesen Label-Dienst hast du nicht abonniert.';

// ---------------------------------------------------------------- Lesen
function gsa_items(array $ctx): array { return gsw_arr(gsw_get($ctx, 'app.bsky.actor.getPreferences')['preferences'] ?? null); }
/** abonnierte Label-Dienste (ohne den von Bluesky), höchstens so viele, wie der Kopf fasst */
function gsa_subscribed(array $prefs): array {
    $o = [];
    foreach ($prefs as $p) if (is_array($p) && ($p['$type'] ?? '') === GSA_LABELERS) {
        $o = [];   // der letzte Abschnitt zählt
        foreach (gsw_arr($p['labelers'] ?? null) as $l) { $d = gsw_str(gsw_arr($l)['did'] ?? ''); if (atp_valid_did($d) && $d !== GSA_BSKY) $o[$d] = $d; }
    }
    return array_slice(array_values($o), 0, ATPC_MAX_LABELERS - 1);
}
/** eigene Wahl je „DID|Label“ */
function gsa_choices(array $prefs): array {
    $o = [];
    foreach ($prefs as $p) if (is_array($p) && ($p['$type'] ?? '') === GSA_LABELPREF && gsw_str($p['labelerDid'] ?? '') !== '')
        $o[$p['labelerDid'] . '|' . strtolower(gsw_str($p['label'] ?? ''))] = gsw_str($p['visibility'] ?? '');
    return $o;
}
/** Angaben der Label-Dienste (ausführlich), je DID */
function gsa_services(array $ctx, array $dids): array {
    $o = [];
    if ($dids) foreach (gsw_arr(gsw_get($ctx, 'app.bsky.labeler.getServices', ['dids' => array_values($dids), 'detailed' => 'true'])['views'] ?? null) as $v) {
        $did = gsw_str(gsw_arr(gsw_arr($v)['creator'] ?? null)['did'] ?? '');
        if (atp_valid_did($did)) $o[$did] = $v;
    }
    return $o;
}
/** Definitionen eines Dienstes: Label → [adult, Standard, Name, Beschreibung]. Systemlabels (!…) nie. */
function gsa_defs(array $service): array {
    $o = [];
    foreach (gsw_arr(gsw_arr($service['policies'] ?? null)['labelValueDefinitions'] ?? null) as $d) {
        $d = gsw_arr($d);
        $id = strtolower(gsw_str($d['identifier'] ?? ''));
        if ($id === '' || str_starts_with($id, '!')) continue;
        $loc = [];
        foreach (gsw_arr($d['locales'] ?? null) as $l) $loc[strtolower(substr(gsw_str(gsw_arr($l)['lang'] ?? ''), 0, 2))] = $l;
        $l = gsw_arr($loc['de'] ?? $loc['en'] ?? reset($loc) ?: []);
        $def = gsw_str($d['defaultSetting'] ?? '');
        $o[$id] = ['adult' => !empty($d['adultOnly']) || in_array($id, GSW_ADULT, true), 'default' => isset(GSA_VIS[$def]) ? $def : 'warn',
            'name' => gsw_str($l['name'] ?? '') ?: $id, 'text' => gsw_str($l['description'] ?? '')];
    }
    return $o;
}
/**
 * Für die Anzeige: Kopf „atproto-accept-labelers“ und Regeln („DID|Label“ → hide|warn|adult) aus den abonnierten Diensten. Geht etwas
 * nicht, bleibt es bei unseren eigenen Filtern (die nie davon abhängen).
 */
function gsa_apply(array $ctx): array {
    try {
        $prefs = gsa_items($ctx);
        $subs = gsa_subscribed($prefs);
        if ($subs) $ctx['accept'] = implode(',', array_unique(array_merge(array_filter([$ctx['labeler']]), $subs)));
        $known = array_fill_keys(array_merge($subs, [GSA_BSKY]), true);
        $rules = []; $adult = [];
        // Vorgaben der Dienste (braucht „Profil und Ordnung“); fallen sie aus, gilt die eigene Wahl trotzdem
        try { $services = $ctx['ord'] && $subs ? gsa_services($ctx, $subs) : []; }
        catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; $services = []; }
        foreach ($services as $did => $s) {
            if (!isset($known[$did])) continue;
            foreach (gsa_defs($s) as $val => $d) {
                if ($d['adult']) $adult[$did . '|' . $val] = 'adult';
                elseif ($d['default'] !== 'ignore') $rules[$did . '|' . $val] = $d['default'];
            }
        }
        foreach (gsa_choices($prefs) as $key => $vis) {
            if (!isset($known[strtok($key, '|')])) continue;
            if ($vis === 'hide' || $vis === 'warn') $rules[$key] = $vis;
            elseif ($vis === 'ignore' || $vis === 'show') unset($rules[$key]);
        }
        $ctx['rules'] = $adult + $rules;   // „nur Erwachsene“ überschreibt die eigene Wahl
    } catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; }
    return $ctx;
}
/** stärkste Regel für diese Labels: 'hide' (auch 18+ bei geschlossenem Tor) · 'warn' · ''. Eigenes bleibt immer sichtbar. */
function gsa_rule(array $ctx, string $author, array ...$lists): string {
    if (empty($ctx['rules']) || $author === ($ctx['me'] ?? '')) return '';
    $out = '';
    foreach ($lists as $l) foreach ($l as $x) {
        if (!is_array($x) || !empty($x['neg'])) continue;
        if (!empty($x['exp']) && ($t = strtotime(gsw_str($x['exp']))) !== false && $t < time()) continue;
        $r = $ctx['rules'][gsw_str($x['src'] ?? '') . '|' . strtolower(gsw_str($x['val'] ?? ''))] ?? '';
        if ($r === 'hide' || ($r === 'adult' && !$ctx['adult'])) return 'hide';
        if ($r === 'warn') $out = 'warn';
    }
    return $out;
}

// ---------------------------------------------------------------- Ansicht „Labeler“
/** Karte für unseren eigenen Dienst GhostLabels; '' = nicht eingerichtet */
function gsa_ghost_card(array $ctx, array $subs): string {
    if ($ctx['labeler'] === '') return '';
    $on = in_array($ctx['labeler'], $subs, true);
    return '<article class="gsw-row gsw-ghost"><span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('schild') . '</span><div><b>GhostLabels</b> <span class="gsw-tag">' . ($on ? 'abonniert' : 'nicht abonniert') . '</span>'
        . '<p class="gsw-note">Freiwillige Abzeichen von GhostNode für Bluesky-Konten. Welche du selbst trägst, wählst du auf der Abzeichen-Seite.</p><div class="gsw-tools">'
        . (gsl_can($ctx) ? gsl_btn('labeler_set', $on ? 'kreuz' : 'plus', $on ? 'Abbestellen' : 'Abonnieren', ' data-actor="' . e($ctx['labeler']) . '" data-on="' . ($on ? '' : '1') . '"') : '')
        . '<a class="btn btn-sm" href="labels.php">' . gn_ui('bearbeiten') . ' <span>Abzeichen wählen</span></a></div></div></article>';
}
function gsa_service_row(array $ctx, string $did, ?array $s, array $choices): string {
    $bsky = $did === GSA_BSKY;
    $can = gsl_can($ctx);
    $remove = $bsky || !$can ? '' : gsl_btn('labeler_set', 'kreuz', 'Abbestellen', ' data-actor="' . e($did) . '" data-on=""');
    $c = gsw_arr($s['creator'] ?? null);
    $plain = $c; unset($plain['viewer']);
    $visible = $s !== null && gsw_verdict(gsw_labels(gsw_arr($s['labels'] ?? null), gsw_arr($c['labels'] ?? null)), [gsw_str($c['displayName'] ?? ''), gsw_str($c['description'] ?? '')], [gsw_str($c['handle'] ?? '')], [], $ctx) === 'ok';
    if (!$bsky && !$visible) return '<article class="gsw-row"><div><p class="gsw-note">' . ($s === null ? 'Label-Dienst nicht abrufbar.' : 'Ausgeblendeter Label-Dienst.') . '</p>' . $remove . '</div></article>';
    $head = $visible ? gsw_who($plain) : '<b>Bluesky-Moderation</b>';
    if ($bsky) $head .= ' <span class="gsw-tag">immer dabei</span>';
    $labels = ''; $n = 0; $adult = false;
    foreach (gsa_defs($s ?? []) as $val => $d) {
        // 18+-Labels: nur mit offenem Tor überhaupt nennen, nie ändern
        if ($d['adult'] && !$ctx['adult']) continue;
        if (gsw_verdict($d['adult'] ? ['porn'] : [], [$d['name'], $d['text']], [$val], [], $ctx) !== 'ok') continue;
        if (++$n > GSA_MAX_LABELS) break;
        $name = '<b data-no-i18n>' . e($d['name']) . '</b>';
        $text = $d['text'] === '' ? '' : '<small data-no-i18n>' . e(mb_substr($d['text'], 0, 200)) . '</small>';
        if ($d['adult']) { $labels .= '<li>' . $name . ' <span class="gsw-tag">18+-Label – wird hier nicht geändert</span>' . $text . '</li>'; continue; }
        $cur = $choices[$did . '|' . $val] ?? '';
        $cur = $cur === 'show' ? 'ignore' : $cur;
        $opts = '';
        if (!isset(GSA_VIS[$cur])) $opts = '<option value="" selected>Vorgabe des Dienstes</option>';
        foreach (GSA_VIS as $k => $t) $opts .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . $t . '</option>';
        $labels .= '<li><label class="gsw-lab">' . $name . ($can ? '<select data-label="' . e($val) . '" data-actor="' . e($did) . '">' . $opts . '</select>'
            : '<span>' . (GSA_VIS[$cur] ?? 'Vorgabe des Dienstes') . '</span>') . '</label>' . $text . '</li>';
    }
    return '<article class="gsw-row">' . ($visible ? gsw_avatar($c, $ctx) : '<span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('schild') . '</span>') . '<div>' . $head
        . ($labels === '' ? '<p class="gsw-note">Keine eigenen Labels zum Einstellen.</p>' : '<details class="gsw-labs"><summary>Labels einstellen</summary><ul>' . $labels . '</ul></details>')
        . $remove . '</div></article>';
}
function gsa_view(array $ctx, string $head): array {
    $head .= gsw_note('Label-Dienste kennzeichnen Konten und Beiträge. Die Einstellungen gelten für dein Konto, auch in der Bluesky-App. Unsere Filter und der Jugendschutz bleiben davon unberührt.');
    $prefs = gsa_items($ctx);
    $subs = gsa_subscribed($prefs);
    if (!$ctx['write']) $head .= gsw_note('Nur lesen – zum Ändern „Schreiben erlauben“.');
    elseif (!$ctx['ord']) $head .= gsp_allow_form($ctx);
    elseif (gsl_can($ctx)) $head .= '<form class="gsw-search" data-ordform="labeler_set"><input type="hidden" name="on" value="1"><label class="gsw-f gsw-q"><span>Label-Dienst hinzufügen (Handle)</span>'
        . '<input type="text" name="actor" required maxlength="253" placeholder="name.bsky.social" autocomplete="off" autocapitalize="off" spellcheck="false"></label><button type="submit" class="btn">' . gn_ui('plus') . ' <span>Hinzufügen</span></button><p class="gsw-note" role="status"></p></form>';
    $items = gsa_ghost_card($ctx, $subs);
    $others = array_values(array_diff($subs, [$ctx['labeler']]));
    if ($ctx['ord']) {
        $services = gsa_services($ctx, array_merge([GSA_BSKY], $others));
        $choices = gsa_choices($prefs);
        foreach (array_merge([GSA_BSKY], $others) as $did) $items .= gsa_service_row($ctx, $did, $services[$did] ?? null, $choices);
    }
    return gsw_result('Stumm & blockiert', $head, $items, $ctx, null, '', '');
}

// ---------------------------------------------------------------- Ändern
/** abonnieren (on) bzw. abbestellen; actor = DID oder Handle */
function gsa_labeler_set(array $ctx, array $in): array {
    $actor = ltrim(trim(gsw_str($in['actor'] ?? '')), '@');
    if (preg_match('#^https://bsky\.app/profile/([A-Za-z0-9:.%-]{3,253})/?$#D', $actor, $m)) $actor = $m[1];
    $actor = gsw_actor_in(['actor' => $actor]);
    $on = ($in['on'] ?? '') === '1';
    gsw_limit($ctx);
    $did = atp_valid_did($actor) ? $actor : gsw_str(gsw_get_fresh($ctx, 'app.bsky.actor.getProfile', ['actor' => $actor])['did'] ?? '');
    if (!atp_valid_did($did)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    if ($did === GSA_BSKY) throw new AtpcError('Der Moderationsdienst von Bluesky ist immer dabei und lässt sich nicht ändern.');
    if ($on && $did !== $ctx['labeler']) {
        $s = gsa_services($ctx, [$did])[$did] ?? null;
        if ($s === null) throw new AtpcError('Dieses Konto ist kein Label-Dienst.');
        $c = gsw_arr($s['creator'] ?? null);
        if (gsw_verdict(gsw_labels(gsw_arr($s['labels'] ?? null), gsw_arr($c['labels'] ?? null)), [gsw_str($c['displayName'] ?? ''), gsw_str($c['description'] ?? '')], [gsw_str($c['handle'] ?? '')], [], $ctx) !== 'ok')
            throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    }
    $done = gsp_prefs_update($ctx, GSA_LABELERS, function (?string $entry) use ($did, $on) {
        if ($entry === null && !$on) return null;
        $map = $entry === null ? ['$type' => [gsp_enc('$type'), gsp_enc(GSA_LABELERS)], 'labelers' => [gsp_enc('labelers'), '[]']] : gsp_map($entry);
        $items = isset($map['labelers']) ? gsp_items($map['labelers'][1]) : null;
        if ($items === null) throw new AtpcError(GSP_NO_READ, 'prefs');
        $left = array_values(array_filter($items, fn($r) => (json_decode($r, true)['did'] ?? '') !== $did));
        if ($on) {
            if (count($left) !== count($items)) return null;
            if (count($items) >= ATPC_MAX_LABELERS - 1) throw new AtpcError('Zu viele Label-Dienste – bitte zuerst einen abbestellen.');
            $left[] = gsp_enc(['did' => $did]);
        } elseif (count($left) === count($items)) return null;
        $map['labelers'][1] = gsp_list($left);
        return gsp_obj($map);
    });
    if (!$done) throw new AtpcError($on ? 'Diesen Label-Dienst hast du schon abonniert.' : GSA_NOT_MINE);
    return ['ok' => true, 'message' => $on ? 'Label-Dienst abonniert.' : 'Label-Dienst abbestellt.'];
}
function gsa_label_set(array $ctx, array $in): array {
    $did = gsw_str($in['actor'] ?? ''); $val = gsw_str($in['val'] ?? ''); $vis = gsw_str($in['vis'] ?? '');
    if (!atp_valid_did($did) || !isset(GSA_VIS[$vis]) || !preg_match('/^[a-z0-9!:._-]{1,100}$/iD', $val)) throw new AtpcError('Unbekannte Aktion.');
    $val = strtolower($val);
    gsw_limit($ctx);
    if ($did !== GSA_BSKY && !in_array($did, gsa_subscribed(gsa_items($ctx)), true)) throw new AtpcError(GSA_NOT_MINE);
    $def = gsa_defs(gsa_services($ctx, [$did])[$did] ?? [])[$val] ?? null;
    if ($def === null || $def['adult']) throw new AtpcError('Dieses Label lässt sich hier nicht einstellen.');
    $match = function (string $raw) use ($did, $val): bool { $e = (array)json_decode($raw, true); return ($e['labelerDid'] ?? '') === $did && strtolower(gsw_str($e['label'] ?? '')) === $val; };
    $done = gsp_prefs_update($ctx, GSA_LABELPREF, function (?string $entry) use ($did, $val, $vis) {
        $map = $entry === null ? ['$type' => [gsp_enc('$type'), gsp_enc(GSA_LABELPREF)]] : gsp_map($entry);
        if (gsp_get_field($map, 'visibility') === $vis) return null;
        if ($entry === null) { gsp_set($map, 'labelerDid', $did); gsp_set($map, 'label', $val); }
        gsp_set($map, 'visibility', $vis);
        return gsp_obj($map);
    }, $match);
    if (!$done) throw new AtpcError('Nichts geändert.');
    return ['ok' => true, 'message' => 'Gespeichert.'];
}
