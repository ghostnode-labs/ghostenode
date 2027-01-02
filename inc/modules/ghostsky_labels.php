<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 4b: Label-Dienste (Labeler) abonnieren und je Label „ausblenden / warnen / aus“. Eigene Umsetzung; Felder
 * nach den Lexicons app.bsky.labeler.*, app.bsky.actor.defs#labelersPref/#contentLabelPref (nur nachgelesen).
 *
 *  - Geschrieben wird NUR über gsp_prefs_update() (putPreferences ersetzt alles – Fremdes bleibt Zeichen für Zeichen).
 *  - Die 18+-Einstellungen von Bluesky (adultContentPref, Labels für Erwachsene) werden nie geändert.
 *  - Die Einstellungen hier machen nur STRENGER: „aus“ schaltet nur die Warnung bzw. das Ausblenden durch diesen Labeler ab, nie unsere
 *    Filter, das 18+-Tor oder den Schutz Minderjähriger.
 *  - Ein Label, das sein Dienst als „nur Erwachsene“ führt, zählt überall wie ein festes 18+-Label (gsla_labels → „porn“): bei
 *    geschlossenem Tor weg, bei offenem läuft zusätzlich der strengere Schutzfilter. Fehlen die Angaben eines Dienstes (Abruf geht nicht,
 *    kein „Profil und Ordnung“, Label nicht beschrieben), gelten seine Labels ebenso – nie umgekehrt. Dafür merken wir uns die zuletzt
 *    bekannten Angaben je Dienst und die zuletzt bekannte Wahl je Konto.
 *  - Der Moderationsdienst von Bluesky ist immer dabei und nicht abwählbar.
 */

const GSLA_BSKY = 'did:plc:ar7c4by46qjdydhdevvrndac';
const GSLA_LABELERS = 'app.bsky.actor.defs#labelersPref';
const GSLA_LABELPREF = 'app.bsky.actor.defs#contentLabelPref';
const GSLA_VIS = ['hide' => 'Ausblenden', 'warn' => 'Warnen', 'ignore' => 'Aus'];
const GSLA_MAX_LABELS = 50;   // je Labeler angezeigt
const GSLA_NOT_MINE = 'Diesen Label-Dienst hast du nicht abonniert.';

// ---------------------------------------------------------------- Lesen
/** Label-Werte, deren Bedeutung feststeht (auch ohne Angaben des Moderationsdienstes von Bluesky) */
const GSLA_GLOBAL = ['spam', 'impersonation', 'bot', 'scam', 'misleading', 'misinformation', 'rumor', 'illegal', 'security', 'unsafe-link', 'doxxing', 'dmca-violation', 'inauthentic', 'needs-review'];
const GSLA_CHOICES_MAX = 300;   // gemerkte Wahl je Konto

function gsla_items(array $ctx): array { return gsw_arr(gsw_get($ctx, 'app.bsky.actor.getPreferences')['preferences'] ?? null); }
/** abonnierte Label-Dienste (ohne den von Bluesky), höchstens so viele, wie der Kopf fasst */
function gsla_subscribed(array $prefs): array {
    $o = [];
    foreach ($prefs as $p) if (is_array($p) && ($p['$type'] ?? '') === GSLA_LABELERS) {
        $o = [];   // der letzte Abschnitt zählt
        foreach (gsw_arr($p['labelers'] ?? null) as $l) { $d = gsw_str(gsw_arr($l)['did'] ?? ''); if (atp_valid_did($d) && $d !== GSLA_BSKY) $o[$d] = $d; }
    }
    return array_slice(array_values($o), 0, ATPC_MAX_LABELERS - 1);
}
/** eigene Wahl je „DID|Label“ */
function gsla_choices(array $prefs): array {
    $o = [];
    foreach ($prefs as $p) if (is_array($p) && ($p['$type'] ?? '') === GSLA_LABELPREF && gsw_str($p['labelerDid'] ?? '') !== '')
        $o[$p['labelerDid'] . '|' . strtolower(gsw_str($p['label'] ?? ''))] = gsw_str($p['visibility'] ?? '');
    return $o;
}
/** Angaben der Label-Dienste (ausführlich), je DID */
function gsla_services(array $ctx, array $dids): array {
    $o = [];
    if ($dids) foreach (gsw_arr(gsw_get($ctx, 'app.bsky.labeler.getServices', ['dids' => array_values($dids), 'detailed' => 'true'])['views'] ?? null) as $v) {
        $did = gsw_str(gsw_arr(gsw_arr($v)['creator'] ?? null)['did'] ?? '');
        if (atp_valid_did($did)) $o[$did] = $v;
    }
    return $o;
}
/** Definitionen eines Dienstes: Label → [adult, Standard, Name, Beschreibung]. Systemlabels (!…) nie. */
function gsla_defs(array $service): array {
    $o = [];
    foreach (gsw_arr(gsw_arr($service['policies'] ?? null)['labelValueDefinitions'] ?? null) as $d) {
        $d = gsw_arr($d);
        $id = strtolower(gsw_str($d['identifier'] ?? ''));
        if ($id === '' || str_starts_with($id, '!')) continue;
        $loc = [];
        foreach (gsw_arr($d['locales'] ?? null) as $l) $loc[strtolower(substr(gsw_str(gsw_arr($l)['lang'] ?? ''), 0, 2))] = $l;
        $l = gsw_arr($loc['de'] ?? $loc['en'] ?? reset($loc) ?: []);
        $def = gsw_str($d['defaultSetting'] ?? '');
        $o[$id] = ['adult' => !empty($d['adultOnly']) || in_array($id, GSW_ADULT, true), 'default' => isset(GSLA_VIS[$def]) ? $def : 'warn',
            'name' => gsw_str($l['name'] ?? '') ?: $id, 'text' => gsw_str($l['description'] ?? '')];
    }
    return $o;
}
// ---------------------------------------------------------------- Stand für die Anzeige (je Anfrage einmal)
function gsla_mem(string $key): ?array { $j = json_decode((string)setting($key, ''), true); return is_array($j) ? $j : null; }
function gsla_keep(string $key, array $v): void { $j = (string)json_encode($v); if (setting($key, '') !== $j) set_setting($key, $j); }
function gsla_key(array $ctx): string { return $ctx['uid'] . '_' . $ctx['acc']; }
/** Angaben eines Dienstes in kurzer Form → [known, adult, vis] oder null = unbrauchbar */
function gsla_record(array $service): ?array {
    if (!is_array($service['policies']['labelValues'] ?? null)) return null;
    $o = ['known' => [], 'adult' => [], 'vis' => []];
    foreach (gsla_defs($service) as $val => $d) {
        $o['known'][] = (string)$val;
        if ($d['adult']) $o['adult'][] = (string)$val;
        // Vorgabe des Dienstes; die festen 18+-Werte regelt allein unser Tor
        if ($d['default'] !== 'ignore' && !in_array($val, GSW_ADULT, true)) $o['vis'][$val] = $d['default'];
    }
    return $o;
}
/**
 * accept: Kopf atproto-accept-labelers; subs: abonnierte Dienste; rules: „DID|Label“ → hide|warn (Wahl bzw. Vorgabe); defs: DID → Angaben
 * oder null = unbekannt; note: Hinweis, wenn etwas fehlt
 */
function gsla_state(array $ctx): array {
    $empty = ['accept' => gsw_str($ctx['labeler'] ?? ''), 'subs' => [], 'rules' => [], 'defs' => [], 'note' => ''];
    if (!isset($ctx['ord'], $ctx['uid'])) return $empty;   // Hintergrund-Läufe zeigen keine Inhalte
    $key = gsla_key($ctx);
    if (isset($GLOBALS['__gsla'][$key])) return $GLOBALS['__gsla'][$key];
    $GLOBALS['__gsla'][$key] = $empty;   // der Abruf der Einstellungen selbst braucht keinen Stand
    $note = '';
    try {
        $prefs = gsla_items($ctx);
        $subs = gsla_subscribed($prefs);
        $choices = array_slice(gsla_choices($prefs), 0, GSLA_CHOICES_MAX, true);
        if ($subs || $choices || gsla_mem('gsw_lab_' . $key) !== null) gsla_keep('gsw_lab_' . $key, ['subs' => $subs, 'choices' => $choices]);
    } catch (AtpError $e) {
        if ($e instanceof AtpcError && $e->why === 'expired') throw $e;
        $mem = gsla_mem('gsw_lab_' . $key);
        $subs = array_values(array_filter(gsw_arr($mem['subs'] ?? null), 'atp_valid_did'));
        $choices = gsw_arr($mem['choices'] ?? null);
        $note = 'Deine Label-Einstellungen sind gerade nicht abrufbar – es gilt der zuletzt bekannte Stand.';
    }
    $dids = array_merge([GSLA_BSKY], $subs);
    $views = [];
    if ($ctx['ord']) {
        try { $views = gsla_services($ctx, $dids); }
        catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; }
    }
    $defs = []; $rules = [];
    foreach ($dids as $did) {
        if ($did === ($ctx['labeler'] ?? '')) continue;   // unser eigener Dienst: nie 18+
        $mem = 'gsw_labdef_' . substr(hash('sha256', $did), 0, 32);
        $rec = isset($views[$did]) ? gsla_record($views[$did]) : null;
        if ($rec !== null) gsla_keep($mem, $rec);
        else $rec = gsla_mem($mem);
        $defs[$did] = $rec;
        if ($rec === null && $did !== GSLA_BSKY) $note = 'Angaben zu abonnierten Label-Diensten sind gerade nicht abrufbar – bei ausgeschaltetem 18+ wird alles zurückgehalten, was sie kennzeichnen.';
        foreach (gsw_arr($rec['vis'] ?? null) as $val => $vis) $rules[$did . '|' . $val] = $vis;
    }
    foreach ($choices as $k => $vis) {
        if (!in_array(strtok((string)$k, '|'), array_merge($dids, [$ctx['labeler']]), true)) continue;
        if ($vis === 'hide' || $vis === 'warn') $rules[$k] = $vis;
        elseif ($vis === 'ignore' || $vis === 'show') unset($rules[$k]);
    }
    $accept = $subs ? implode(',', array_unique(array_merge(array_filter([$ctx['labeler']]), $subs))) : $ctx['labeler'];
    return $GLOBALS['__gsla'][$key] = ['accept' => $accept, 'subs' => $subs, 'rules' => $rules, 'defs' => $defs, 'note' => $note];
}
function gsla_accept(array $ctx): string { return gsla_state($ctx)['accept']; }
/** aktive Label-Einträge */
function gsla_active(array $lists): array {
    $o = [];
    foreach ($lists as $l) foreach (gsw_arr($l) as $x) {
        if (!is_array($x) || !is_string($x['val'] ?? null) || !empty($x['neg'])) continue;
        if (!empty($x['exp']) && ($t = strtotime(gsw_str($x['exp']))) !== false && $t < time()) continue;
        $o[] = [gsw_str($x['src'] ?? ''), strtolower($x['val'])];
    }
    return $o;
}
/** muss eines dieser Labels wie 18+ behandelt werden (vom Dienst so geführt oder Bedeutung unbekannt)? */
function gsla_is_adult(array $ctx, string $author, array $lists): bool {
    $state = null;
    foreach (gsla_active($lists) as [$src, $val]) {
        if ($src === '' || str_starts_with($val, '!') || $src === ($ctx['labeler'] ?? '')) continue;
        $state ??= gsla_state($ctx);
        $bsky = $src === GSLA_BSKY;
        // nur Dienste, deren Labels wir anfragen (Selbst-Labels tragen den Autor als Quelle)
        if (!$bsky && !in_array($src, $state['subs'], true)) continue;
        $rec = $state['defs'][$src] ?? null;
        if ($rec === null && !$bsky) return true;
        if (in_array($val, gsw_arr($rec['adult'] ?? null), true)) return true;
        if (!in_array($val, gsw_arr($rec['known'] ?? null), true) && !in_array($val, GSW_ADULT, true) && !in_array($val, GSW_WARN, true) && !in_array($val, GSLA_GLOBAL, true)) return true;
    }
    return false;
}
/** die Werte für gsw_verdict(): wie gsw_labels(), dazu „porn“, wenn ein Dienst-Label wie 18+ zählt */
function gsla_labels(array $ctx, string $author, array ...$lists): array {
    $o = gsw_labels(...$lists);
    if (gsla_is_adult($ctx, $author, $lists)) $o[] = 'porn';
    return $o;
}
/** Wahl bzw. Vorgabe zu diesen Labels: 'hide' · 'warn' · ''. Eigenes bleibt immer sichtbar (18+ und Schutz regelt gsla_labels). */
function gsla_rule(array $ctx, string $author, array ...$lists): string {
    if ($author === ($ctx['me'] ?? '')) return '';
    $out = ''; $state = null;
    foreach (gsla_active($lists) as [$src, $val]) {
        if ($src === '') continue;
        $state ??= gsla_state($ctx);
        $r = $state['rules'][$src . '|' . $val] ?? '';
        if ($r === 'hide') return 'hide';
        if ($r === 'warn') $out = 'warn';
    }
    return $out;
}
/** Hinweis, wenn in dieser Anfrage Angaben gefehlt haben */
function gsla_note(array $ctx): string { return isset($ctx['uid']) ? gsw_str($GLOBALS['__gsla'][gsla_key($ctx)]['note'] ?? '') : ''; }

// ---------------------------------------------------------------- Ansicht „Labeler“
/** Karte für unseren eigenen Dienst GhostLabels; '' = nicht eingerichtet */
function gsla_ghost_card(array $ctx, array $subs): string {
    if ($ctx['labeler'] === '') return '';
    $on = in_array($ctx['labeler'], $subs, true);
    return '<article class="gsw-row gsw-ghost"><span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('schild') . '</span><div><b>GhostLabels</b> <span class="gsw-tag">' . ($on ? 'abonniert' : 'nicht abonniert') . '</span>'
        . '<p class="gsw-note">Freiwillige Abzeichen von GhostNode für Bluesky-Konten. Welche du selbst trägst, wählst du auf der Abzeichen-Seite.</p><div class="gsw-tools">'
        . (gsl_can($ctx) ? gsl_btn('labeler_set', $on ? 'kreuz' : 'plus', $on ? 'Abbestellen' : 'Abonnieren', ' data-actor="' . e($ctx['labeler']) . '" data-on="' . ($on ? '' : '1') . '"') : '')
        . '<a class="btn btn-sm" href="labels.php">' . gn_ui('bearbeiten') . ' <span>Abzeichen wählen</span></a></div></div></article>';
}
function gsla_service_row(array $ctx, string $did, ?array $s, array $choices): string {
    $bsky = $did === GSLA_BSKY;
    $can = gsl_can($ctx);
    $remove = $bsky || !$can ? '' : gsl_btn('labeler_set', 'kreuz', 'Abbestellen', ' data-actor="' . e($did) . '" data-on=""');
    $c = gsw_arr($s['creator'] ?? null);
    $plain = $c; unset($plain['viewer']);
    $visible = $s !== null && gsw_verdict(gsla_labels($ctx, gsw_str($c['did'] ?? ''), gsw_arr($s['labels'] ?? null), gsw_arr($c['labels'] ?? null)), [gsw_str($c['displayName'] ?? ''), gsw_str($c['description'] ?? '')], [gsw_str($c['handle'] ?? '')], [], $ctx) === 'ok';
    if (!$bsky && !$visible) return '<article class="gsw-row"><div><p class="gsw-note">' . ($s === null ? 'Label-Dienst nicht abrufbar.' : 'Ausgeblendeter Label-Dienst.') . '</p>' . $remove . '</div></article>';
    $head = $visible ? gsw_who($plain) : '<b>Bluesky-Moderation</b>';
    if ($bsky) $head .= ' <span class="gsw-tag">immer dabei</span>';
    $labels = ''; $n = 0; $skipped = 0;
    foreach (gsla_defs($s ?? []) as $val => $d) {
        // 18+-Labels: nur mit offenem Tor überhaupt nennen, nie ändern
        if (($d['adult'] && !$ctx['adult']) || gsw_verdict($d['adult'] ? ['porn'] : [], [$d['name'], $d['text']], [$val], [], $ctx) !== 'ok') { $skipped++; continue; }
        if (++$n > GSLA_MAX_LABELS) break;
        $name = '<b data-no-i18n>' . e($d['name']) . '</b>';
        $text = $d['text'] === '' ? '' : '<small data-no-i18n>' . e(mb_substr($d['text'], 0, 200)) . '</small>';
        if ($d['adult']) { $labels .= '<li>' . $name . ' <span class="gsw-tag">18+-Label – wird hier nicht geändert</span>' . $text . '</li>'; continue; }
        $cur = $choices[$did . '|' . $val] ?? '';
        $cur = $cur === 'show' ? 'ignore' : $cur;
        $opts = '';
        if (!isset(GSLA_VIS[$cur])) $opts = '<option value="" selected>Vorgabe des Dienstes</option>';
        foreach (GSLA_VIS as $k => $t) $opts .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . $t . '</option>';
        $labels .= '<li><label class="gsw-lab">' . $name . ($can ? '<select data-label="' . e($val) . '" data-actor="' . e($did) . '">' . $opts . '</select>'
            : '<span>' . (GSLA_VIS[$cur] ?? 'Vorgabe des Dienstes') . '</span>') . '</label>' . $text . '</li>';
    }
    return '<article class="gsw-row">' . ($visible ? gsw_avatar($c, $ctx) : '<span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('schild') . '</span>') . '<div>' . $head
        . ($labels === '' ? '<p class="gsw-note">Keine eigenen Labels zum Einstellen.</p>' : '<details class="gsw-labs"><summary>Labels einstellen</summary><ul>' . $labels . '</ul></details>')
        . ($skipped ? '<p class="gsw-note"><b>' . $skipped . '</b> <span>ausgeblendet</span></p>' : '') . $remove . '</div></article>';
}
function gsla_view(array $ctx, string $head): array {
    $head .= gsw_note('Label-Dienste kennzeichnen Konten und Beiträge. Die Einstellungen gelten für dein Konto, auch in der Bluesky-App. Unsere Filter und der Jugendschutz bleiben davon unberührt.');
    $prefs = gsla_items($ctx);
    $subs = gsla_subscribed($prefs);
    if (!$ctx['write']) $head .= gsw_note('Nur lesen – zum Ändern „Schreiben erlauben“.');
    elseif (!$ctx['ord']) $head .= gsp_allow_form($ctx);
    elseif (gsl_can($ctx)) $head .= '<form class="gsw-search" data-ordform="labeler_set"><input type="hidden" name="on" value="1"><label class="gsw-f gsw-q"><span>Label-Dienst hinzufügen (Handle)</span>'
        . '<input type="text" name="actor" required maxlength="253" placeholder="name.bsky.social" autocomplete="off" autocapitalize="off" spellcheck="false"></label><button type="submit" class="btn">' . gn_ui('plus') . ' <span>Hinzufügen</span></button><p class="gsw-note" role="status"></p></form>';
    $items = gsla_ghost_card($ctx, $subs);
    $others = array_values(array_diff($subs, [$ctx['labeler']]));
    if ($ctx['ord']) {
        try { $services = gsla_services($ctx, array_merge([GSLA_BSKY], $others)); }
        catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; $services = []; }
        gsla_state($ctx);   // Hinweis, falls Angaben fehlen
        $choices = gsla_choices($prefs);
        foreach (array_merge([GSLA_BSKY], $others) as $did) $items .= gsla_service_row($ctx, $did, $services[$did] ?? null, $choices);
    }
    return gsw_result('Stumm & blockiert', $head, $items, $ctx, null, '', '');
}

// ---------------------------------------------------------------- Ändern
/** abonnieren (on) bzw. abbestellen; actor = DID oder Handle */
function gsla_labeler_set(array $ctx, array $in): array {
    $actor = ltrim(trim(gsw_str($in['actor'] ?? '')), '@');
    if (preg_match('#^https://bsky\.app/profile/([A-Za-z0-9:.%-]{3,253})/?$#D', $actor, $m)) $actor = $m[1];
    $actor = gsw_actor_in(['actor' => $actor]);
    $on = ($in['on'] ?? '') === '1';
    gsw_limit($ctx);
    $did = atp_valid_did($actor) ? $actor : gsw_str(gsw_get_fresh($ctx, 'app.bsky.actor.getProfile', ['actor' => $actor])['did'] ?? '');
    if (!atp_valid_did($did)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    if ($did === GSLA_BSKY) throw new AtpcError('Der Moderationsdienst von Bluesky ist immer dabei und lässt sich nicht ändern.');
    if ($on && $did !== $ctx['labeler']) {
        $s = gsla_services($ctx, [$did])[$did] ?? null;
        if ($s === null) throw new AtpcError('Dieses Konto ist kein Label-Dienst.');
        $c = gsw_arr($s['creator'] ?? null);
        if (gsw_verdict(gsla_labels($ctx, $did, gsw_arr($s['labels'] ?? null), gsw_arr($c['labels'] ?? null)), [gsw_str($c['displayName'] ?? ''), gsw_str($c['description'] ?? '')], [gsw_str($c['handle'] ?? '')], [], $ctx) !== 'ok')
            throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    }
    $done = gsp_prefs_update($ctx, GSLA_LABELERS, function (?string $entry) use ($did, $on) {
        if ($entry === null && !$on) return null;
        $map = $entry === null ? ['$type' => [gsp_enc('$type'), gsp_enc(GSLA_LABELERS)], 'labelers' => [gsp_enc('labelers'), '[]']] : gsp_map($entry);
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
    if (!$done) throw new AtpcError($on ? 'Diesen Label-Dienst hast du schon abonniert.' : GSLA_NOT_MINE);
    return ['ok' => true, 'message' => $on ? 'Label-Dienst abonniert.' : 'Label-Dienst abbestellt.'];
}
function gsla_label_set(array $ctx, array $in): array {
    $did = gsw_str($in['actor'] ?? ''); $val = gsw_str($in['val'] ?? ''); $vis = gsw_str($in['vis'] ?? '');
    if (!atp_valid_did($did) || !isset(GSLA_VIS[$vis]) || !preg_match('/^[a-z0-9!:._-]{1,100}$/iD', $val)) throw new AtpcError('Unbekannte Aktion.');
    $val = strtolower($val);
    gsw_limit($ctx);
    if ($did !== GSLA_BSKY && !in_array($did, gsla_subscribed(gsla_items($ctx)), true)) throw new AtpcError(GSLA_NOT_MINE);
    $def = gsla_defs(gsla_services($ctx, [$did])[$did] ?? [])[$val] ?? null;
    if ($def === null || $def['adult']) throw new AtpcError('Dieses Label lässt sich hier nicht einstellen.');
    $match = function (string $raw) use ($did, $val): bool { $e = (array)json_decode($raw, true); return ($e['labelerDid'] ?? '') === $did && strtolower(gsw_str($e['label'] ?? '')) === $val; };
    $done = gsp_prefs_update($ctx, GSLA_LABELPREF, function (?string $entry) use ($did, $val, $vis) {
        $map = $entry === null ? ['$type' => [gsp_enc('$type'), gsp_enc(GSLA_LABELPREF)]] : gsp_map($entry);
        if (gsp_get_field($map, 'visibility') === $vis) return null;
        if ($entry === null) { gsp_set($map, 'labelerDid', $did); gsp_set($map, 'label', $val); }
        gsp_set($map, 'visibility', $vis);
        return gsp_obj($map);
    }, $match);
    if (!$done) throw new AtpcError('Nichts geändert.');
    return ['ok' => true, 'message' => 'Gespeichert.'];
}
