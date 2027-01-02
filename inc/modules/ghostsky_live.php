<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 4b: Live-Status (app.bsky.actor.status). Eigene Umsetzung; Felder nach dem Lexicon (nur nachgelesen).
 *
 *  - Nur auf Klick; keine Kopplung an den Streamstart. 30 Minuten bis 4 Stunden, verlängern, beenden.
 *  - Nie ein nicht öffentlicher Stream, Stream-Schlüssel oder eine verdeckte Adresse: von der eigenen Seite (und ihren Unter-Domains) ist
 *    ausschließlich live.php erlaubt.
 *  - Laut Ankündigung von Bluesky (Januar 2026) zeigt die App das Kennzeichen nur bei bestimmten Zielen (zum Start Twitch) – andere
 *    Adressen werden gespeichert, erscheinen dort aber evtl. nicht.
 *  - Fremde Live-Angaben laufen durch dieselben Filter; abgelaufene oder gesperrte werden nicht gezeigt.
 */

const GSV_LIVE = 'app.bsky.actor.status#live';
const GSV_COLL = 'app.bsky.actor.status';
const GSV_MINUTES = [30 => '30 Minuten', 60 => '1 Stunde', 120 => '2 Stunden', 180 => '3 Stunden', 240 => '4 Stunden'];

/** Ende eines Live-Datensatzes (Unix) oder 0 = unbekannt bzw. nicht live */
function gsv_end(array $record): int {
    $t = strtotime(gsw_str($record['createdAt'] ?? ''));
    $min = $record['durationMinutes'] ?? null;
    return ($record['status'] ?? '') === GSV_LIVE && $t && is_int($min) && $min > 0 ? $t + min($min, 240) * 60 : 0;
}
/** Live-Angabe eines Profils (StatusView) → ['uri', 'title', 'end'] oder null (abgelaufen, gesperrt, gefiltert) */
function gsv_of(array $actor, array $ctx): ?array {
    $s = gsw_arr($actor['status'] ?? null);
    if (($s['status'] ?? '') !== GSV_LIVE || !empty($s['isDisabled']) || ($s['isActive'] ?? true) === false) return null;
    $end = strtotime(gsw_str($s['expiresAt'] ?? '')) ?: gsv_end(gsw_arr($s['record'] ?? null));
    if ($end <= atpc_now()) return null;
    $x = gsw_arr(gsw_arr($s['embed'] ?? null)['external'] ?? null) ?: gsw_arr(gsw_arr(gsw_arr($s['record'] ?? null)['embed'] ?? null)['external'] ?? null);
    $uri = gsw_str($x['uri'] ?? '');
    if (!gsw_url_ok($uri)) return null;
    $labels = array_merge(gsw_arr($s['labels'] ?? null), gsw_arr($x['labels'] ?? null));
    if (gsw_verdict(gsla_labels($ctx, gsw_str($actor['did'] ?? ''), $labels, gsw_arr($actor['labels'] ?? null)), [gsw_str($x['title'] ?? ''), gsw_str($x['description'] ?? ''), $uri], [], [], $ctx) !== 'ok') return null;
    if (gsla_rule($ctx, gsw_str($actor['did'] ?? ''), $labels, gsw_arr($actor['labels'] ?? null)) === 'hide') return null;
    return ['uri' => $uri, 'title' => gsw_str($x['title'] ?? ''), 'end' => $end];
}
/** kleines Kennzeichen am Namen (Verweis zum Stream); die Person selbst hat der Aufrufer schon geprüft */
function gsv_tag(array $actor, array $ctx): string {
    $l = gsv_of($actor, $ctx);
    return $l ? gsw_link($l['uri'], 'Live', 'gsw-live') : '';
}
/** Karte im Profilkopf */
function gsv_card(array $actor, array $ctx): string {
    $l = gsv_of($actor, $ctx);
    if (!$l) return '';
    return '<p class="gsw-livecard"><span class="gsw-live">Live</span> ' . gsw_link($l['uri'], '<b data-no-i18n>' . e($l['title'] !== '' ? $l['title'] : $l['uri']) . '</b>')
        . ' <span class="gsw-handle" data-no-i18n>' . e((string)parse_url($l['uri'], PHP_URL_HOST)) . '</span></p>';
}
/** Vorgabe: der eigene, gerade offene und öffentliche Stream auf GhostLive → [Adresse, Titel] oder ['', ''] */
function gsv_default(array $ctx): array {
    try {
        require_once __DIR__ . '/ghostlive.php';
        require_once __DIR__ . '/../core/pages.php';
        if (!glive_installed() || glive_server_off() || glive_web_stop() || atpc_site() === '') return ['', ''];
        $s = glive_state();
        if (glive_phase($s) !== 'offen' || $s['uid'] !== $ctx['uid']) return ['', ''];
        $p = page_get('live.php');
        // Seite ausgeblendet oder nicht für alle: nichts vorschlagen
        if ($p !== null && (!empty($p['hidden']) || ($p['access'] ?? 'public') !== 'public' || (!page_always_public($p) && page_cat_closed((int)($p['category_id'] ?? 0))))) return ['', ''];
        return [atpc_site() . '/live.php', $s['titel']];
    } catch (Throwable $e) { error_log('ghostsky (live): ' . get_class($e)); return ['', '']; }
}
/** alle eigenen Domains (auch zusätzliche aus der Zentrale), ohne „www.“ */
function gsv_own_hosts(): array {
    require_once __DIR__ . '/domains.php';
    $c = dom_cfg();
    $all = [(string)parse_url(atpc_site(), PHP_URL_HOST), $c['main']];
    foreach ($c['domains'] as $k => $d) $all[] = is_array($d) ? (string)($d['host'] ?? '') : (is_string($k) ? $k : (string)$d);
    $o = [];
    foreach ($all as $h) if (($h = preg_replace('/^www\./', '', rtrim(strtolower(trim($h)), '.'))) !== '') $o[$h] = $h;
    return array_values($o);
}
/** so lange dekodieren, bis sich nichts mehr ändert */
function gsv_decoded(string $s): string {
    for ($i = 0; $i < 6 && ($d = rawurldecode($s)) !== $s; $i++) $s = $d;
    return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
/**
 * Adresse und Titel prüfen: https, öffentlicher Rechnername (keine IP in irgendeiner Schreibweise, keine internen Endungen), von den
 * eigenen Domains nur die öffentliche live.php, nichts, das nach Schlüssel oder Zugangsdaten aussieht – auch verschlüsselt geschrieben.
 */
function gsv_url(string $url, string $title): string {
    $url = trim($url);
    if (!gsw_url_ok($url) || !str_starts_with(strtolower($url), 'https://')) throw new AtpcError('Bitte eine vollständige Adresse mit https angeben.');
    $no = 'Diese Adresse wird nicht veröffentlicht: Von dieser Seite ist nur die öffentliche Live-Seite erlaubt, und nichts mit Schlüssel oder Zugangsdaten.';
    $host = rtrim(strtolower((string)(parse_url($url)['host'] ?? '')), '.');
    if (!preg_match('/^(?:[a-z0-9-]+\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]+)$/D', $host)
        || preg_match('/(?:^|\.)(?:local|localhost|internal|intranet|lan|home|corp|arpa|box|onion|test|invalid)$/D', $host)) throw new AtpcError($no);
    // alles, was veröffentlicht wird, vollständig dekodiert; erlaubt ist nur genau die öffentliche Live-Seite
    $public = atpc_site() . '/live.php';
    $text = gsv_decoded(($url === $public ? '' : $url) . "\n" . str_replace($public, '', $title));
    foreach (gsv_own_hosts() as $own) if (preg_match('/(?<![a-z0-9-])' . preg_quote($own, '/') . '(?![a-z0-9-]|\.[a-z0-9])/i', $text)) throw new AtpcError($no);
    if (preg_match('/(?:^|[?&#;\/\s])[^=&#\/\s?]*(?:key|token|secret|pass|auth|sig)[^=&#\/\s?]*=/i', $text) || preg_match('/live_[0-9a-z]{2,}_[0-9a-z]{8,}/i', $text)) throw new AtpcError($no);
    return $url;
}
/** eigener Datensatz → [Felder, cid] oder null */
function gsv_record(array $ctx): ?array {
    $cur = atpc_record_raw((string)atpc_load($ctx['uid'], $ctx['acc'])['pds'], $ctx['me'], GSV_COLL, 'self');
    return $cur === null ? null : [gsp_map($cur['value']), $cur['cid']];
}
function gsv_view(array $ctx): array {
    gsw_need_write($ctx);
    if ($g = gsl_gate($ctx, 'Live-Status')) return $g;
    $cur = gsv_record($ctx);
    $rec = $cur === null ? [] : (array)json_decode(gsp_obj($cur[0]), true);
    $end = gsv_end($rec);
    $active = $end > atpc_now();
    $x = gsw_arr(gsw_arr($rec['embed'] ?? null)['external'] ?? null);
    [$url, $title] = [gsw_str($x['uri'] ?? ''), gsw_str($x['title'] ?? '')];
    if (!$active) { [$du, $dt] = gsv_default($ctx); if ($du !== '') [$url, $title] = [$du, $dt]; }
    // auch die eigenen gespeicherten Werte laufen durch die Filter
    if (gsw_verdict([], [$url, $title], [], [], $ctx) !== 'ok') [$url, $title] = ['', ''];
    $opts = '';
    foreach (GSV_MINUTES as $m => $t) $opts .= '<option value="' . $m . '"' . ($m === 60 ? ' selected' : '') . '>' . $t . '</option>';
    $head = '<h2>Live-Status</h2>' . ($active ? '<p class="gsw-note"><span class="gsw-live">Live</span> <span>bis</span> ' . gsw_time(gmdate('c', $end)) . '</p>' : ($cur !== null ? gsw_note('Der letzte Live-Status ist abgelaufen.') : gsw_note('Du bist gerade nicht als live markiert.')))
        . gsw_note('Das Kennzeichen ist öffentlich. Die Bluesky-App zeigt es nur bei bestimmten Zielen (zum Start Twitch) – andere Adressen, auch GhostLive, erscheinen dort vielleicht nicht.');
    $items = '<form class="gsw-edit" data-ordform="live_set" novalidate><input type="hidden" name="cid" value="' . e($cur[1] ?? '') . '">'
        . '<label class="gsw-f"><span>Adresse des Streams</span><input type="url" name="url" required maxlength="2000" placeholder="https://" autocomplete="off" value="' . e($url) . '"></label>'
        . '<label class="gsw-f"><span>Titel</span><input type="text" name="title" maxlength="140" autocomplete="off" value="' . e($title) . '"></label>'
        . '<label class="gsw-f"><span>Dauer ab jetzt</span><select name="minutes">' . $opts . '</select></label>'
        . '<p class="gsw-note" role="status"></p><div class="gsw-send"><button type="submit" class="btn btn-gold">' . ($active ? 'Ändern und ab jetzt verlängern' : 'Live setzen') . '</button>'
        . ($cur !== null ? gsl_btn('live_end', 'kreuz', $active ? 'Live beenden' : 'Status entfernen', '') : '') . gsw_go('me', '', '<span>Zum Profil</span>', 'btn') . '</div></form>';
    return ['ok' => true, 'title' => 'Live-Status', 'head' => $head, 'items' => $items, 'next' => null];
}
function gsv_set(array $ctx, array $in): array {
    $title = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub(gsw_str($in['title'] ?? ''), 'UTF-8')));
    if (gsw_graphemes($title) > 140) throw new AtpcError('Titel: zu lang.');
    $title = $title !== '' ? $title : 'Live';
    $url = gsv_url(gsw_str($in['url'] ?? ''), $title);
    $minutes = (int)($in['minutes'] ?? 0);
    if (!isset(GSV_MINUTES[$minutes])) throw new AtpcError('Bitte eine Dauer wählen.');
    gsw_guard_content($ctx, [$title, $url], [], []);
    gsw_limit($ctx);
    $cur = gsv_record($ctx);
    if (($cur[1] ?? '') !== gsw_str($in['cid'] ?? '')) throw new AtpcError('Inzwischen anderswo geändert – nichts überschrieben. Bitte neu öffnen.', 'swap');
    $map = $cur[0] ?? [];
    $embed = gsw_arr(gsp_get_field($map, 'embed'));
    $old = gsw_arr($embed['external'] ?? null);
    // Bild und Unbekanntes bleiben nur, solange die Adresse dieselbe ist
    if (($old['uri'] ?? '') !== $url) $old = [];
    gsp_set($map, '$type', GSV_COLL);
    gsp_set($map, 'status', GSV_LIVE);
    gsp_set($map, 'embed', ['$type' => 'app.bsky.embed.external', 'external' => ['uri' => $url, 'title' => $title, 'description' => gsw_str($old['description'] ?? '')] + $old] + $embed);
    gsp_set($map, 'durationMinutes', $minutes);
    gsp_set($map, 'createdAt', gsw_now_iso());
    try { atpc_put_record($ctx['uid'], $ctx['acc'], GSV_COLL, 'self', gsp_obj($map), $cur[1] ?? null); }
    catch (AtpcError $e) { if ($e->why === 'swap') throw new AtpcError('Inzwischen anderswo geändert – nichts überschrieben. Bitte neu öffnen.', 'swap'); throw $e; }
    finally { atpc_cache_drop($ctx['acc']); }
    return ['ok' => true, 'message' => 'Du bist jetzt als live markiert.', 'go' => ['act' => 'live']];
}
function gsv_end_live(array $ctx): array {
    gsw_limit($ctx);
    if (gsv_record($ctx) === null) throw new AtpcError('Du bist gerade nicht als live markiert.');
    atpc_write($ctx['uid'], $ctx['acc'], 'com.atproto.repo.deleteRecord', ['collection' => GSV_COLL, 'rkey' => 'self']);
    atpc_cache_drop($ctx['acc']);
    return ['ok' => true, 'message' => 'Live-Status beendet.', 'go' => ['act' => 'live']];
}
