<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien im NSFW-Modus (früher nsfw.php, Besitzerin 2026-12-07): Aktionen und Seite der 18+-Galerie – unverändert übernommen.
 * Aufgerufen NUR von medien.php, nachdem medien_gate() den Modus „nsfw“ ergeben hat (nsfw.browse + Verified 18+ + Panik aus +
 * Altersbestätigung + gespeicherter Modus). Jede Anfrage prüft medien.php neu – hier wird nichts gelockert.
 */
require_once __DIR__ . '/medien.php';
require_once __DIR__ . '/botsso.php';
require_once __DIR__ . '/nexusacct.php';
require_once __DIR__ . '/nsfwstart.php';
require_once __DIR__ . '/fastatus.php';
require_once __DIR__ . '/nsfwsocial.php';
require_once __DIR__ . '/strip.php';   // 🔞 GhostStrip als Quelle – nur mit vollem Tor (strip_viewer_reason)

/** Aktion im NSFW-Modus → Antwort (Array). Wirft NsfwError mit Meldung. */
function medien_nsfw_api(array $G, string $act, array $in): array {
    if ($G['mode'] !== 'nsfw') throw new NsfwError('Unbekannte Aktion.');   // doppelt gesichert
    $uid = (int)$G['uid'];
    $out = ['ok' => true];
    // Besitzerin ohne Inhaltsfilter (nsfw_owner_unfiltered): nur für diese Anfrage, nie beim Posten nach Discord; Minderjährigenschutz bleibt immer
    $GLOBALS['__nsfw_owner_free'] = !empty($G['free']) && $act !== 'discord_post';
    if ($act !== 'settings_save') session_write_close();
    if (str_starts_with($act, 'sfav_')) return msf_api($uid, 'nsfw', $act, $in);   // favorisierte Suchen/Begriffe (eigener Speicher)
        switch ($act) {
            case 'search':
                $filter = nsfw_filter_note(!empty($G['owner']));   // läuft der Jugendschutz-Filter in diesem Prozess richtig?
                if (nsfw_filter_selftest() === 'offen') throw new NsfwError($filter);   // lässt Eindeutiges durch → nichts zeigen
                if ((string)($in['provider'] ?? '') === STRIP_GALLERY_ID) {   // 🔞 GhostStrip: Tor bei JEDER Anfrage neu; ohne Tor wie jede unbekannte Quelle (verrät nichts)
                    $r = strip_gallery_search(current_user(), (string)($in['q'] ?? ''), mb_substr((string)($in['cursor'] ?? ''), 0, 64), (int)($in['limit'] ?? 40));
                    if ($r === null) throw new NsfwError('Unbekannte Bilder-Quelle.');
                    $out = ['posts' => $r['posts'], 'more' => $r['more'], 'hidden' => $r['hidden'], 'notes' => [], 'cursor' => $r['cursor'], 'why' => []];
                    break;
                }
                if ((string)($in['provider'] ?? '') === 'eigen') {   // eigene Dateien: Recht + Tor bei jeder Anfrage; sonst wie unbekannte Quelle
                    require_once __DIR__ . '/medien_box.php';
                    $r = mbx_search_api(current_user(), $G, $in);
                    if ($r === null) throw new NsfwError('Unbekannte Bilder-Quelle.');
                    $out = $r;
                    break;
                }
                if ((string)($in['provider'] ?? '') === 'tg') {   // Kanal-Medien: Einzelrecht + Tor bei jeder Anfrage; sonst wie unbekannte Quelle
                    require_once __DIR__ . '/medien_tg.php';
                    $r = mtg_search_api(current_user(), $G, $in);
                    if ($r === null) throw new NsfwError('Unbekannte Bilder-Quelle.');
                    $out = $r;
                    break;
                }
                $r = nsfw_search((string)($in['provider'] ?? 'e621'), (string)($in['q'] ?? ''), (string)($in['rating'] ?? 'nsfw'), (string)($in['order'] ?? 'new'), (int)($in['page'] ?? 1), (int)($in['limit'] ?? 40),
                    mb_substr((string)($in['cursor'] ?? ''), 0, 4000), (string)($in['kind'] ?? ''));
                $favs = array_flip(array_column(nsfw_favs($uid), 'key'));
                $out = ['posts' => array_map(function ($p) use ($favs) { return nsfw_view($p) + ['fav' => isset($favs[$p['key']])]; }, $r['posts']), 'more' => $r['more'], 'hidden' => $r['hidden'], 'notes' => $r['notes'] ?? [], 'cursor' => $r['cursor'] ?? '',
                        'why' => nsfw_social_owner() ? array_values(array_map('strval', (array)($r['why'] ?? []))) : []];   // nur Besitzerin (Grauzonen-Gründe)
                break;
            case 'diag':
                // Fehlersuche: API, Bild über den Server, Bild direkt (prüft der Browser)
                $p = (string)($in['provider'] ?? 'e621');
                $res = ['provider' => $p, 'api' => '', 'count' => 0, 'server' => '', 'url' => '', 'proxy' => ''];
                try {
                    $t = microtime(true);
                    $r = nsfw_search($p, '', NSFW_PROVIDERS[$p][5] ? 'safe' : 'nsfw', 'new', 1, 5);
                    $res['count'] = count($r['posts']);
                    $res['api'] = 'ok (' . $res['count'] . ' Treffer, ' . round((microtime(true) - $t) * 1000) . ' ms)';
                    if ($r['posts']) {
                        $u = $r['posts'][0]['preview'];
                        $res['url'] = $u;
                        $res['proxy'] = nsfw_proxy_url($u);
                        $t = microtime(true);
                        [$data, $mime, $code, $err] = nsfw_fetch_image($u, 5 * 1024 * 1024);
                        $res['server'] = $err !== '' ? '✗ ' . $err : 'ok – ' . $mime . ', ' . round(strlen($data) / 1024) . ' KB, ' . round((microtime(true) - $t) * 1000) . ' ms';
                        $res['host'] = parse_url($u, PHP_URL_HOST);
                    }
                } catch (Throwable $e) { $res['api'] = '✗ ' . $e->getMessage(); }
                $out = $res;
                break;
            case 'reddit_save':   // 9.7: Subreddits + Sperrwörter (nur Besitzerin; CSRF + Recht: guard_post oben)
                require_once __DIR__ . '/nsfwreddit.php';
                $out = ['msg' => 'Reddit-Einstellungen gespeichert.', 'reddit' => nsfw_reddit_cfg_save($uid, (string)($in['subs'] ?? ''), (string)($in['block'] ?? ''))];
                break;
            case 'x_save':   // 9.8: X-Konten, Hashtags, Sprache + Sperrwörter (je Konto; CSRF + Recht: guard_post oben; nur wenn die Quelle an ist)
                require_once __DIR__ . '/nsfwx.php';
                $out = ['msg' => 'X-Einstellungen gespeichert.', 'x' => nsfw_x_cfg_save($uid, (string)($in['accounts'] ?? ''), (string)($in['block'] ?? ''),
                    isset($in['tags']) ? (string)$in['tags'] : null, isset($in['lang']) ? (string)$in['lang'] : null, isset($in['first']) ? (string)$in['first'] : null)];
                break;
            case 'bsky_save':   // GhostSky 18+: eigene Liste + Sperrwörter (ohne Recht wie unbekannte Aktion)
                if (!nsfw_provider_on('bluesky')) throw new NsfwError('Unbekannte Aktion.');
                nsfw_bsky_cfg_save($uid, (string)($in['list'] ?? ''), (string)($in['block'] ?? ''));
                $out = ['msg' => 'Liste gespeichert.'] + nsfw_bsky_view($uid);
                break;
            case 'redgifs_play':   // 9.8: RedGIFs-Medien (auch für RedGIFs-Links in Reddit-Beiträgen) – der Browser lädt direkt von RedGIFs
                if (!nsfw_provider_on('redgifs')) throw new NsfwError('RedGIFs ist für dich gerade nicht freigegeben – „Auf RedGIFs öffnen“ geht immer.');
                $out = nsfw_redgifs_play((string)($in['id'] ?? ''));
                break;
            case 'pixiv_pages':   // Pixiv (nur Besitzerin): alle Seiten eines Werks, Bilder über den Bild-Proxy
                if (!nsfw_provider_on('pixiv')) throw new NsfwError('Unbekannte Bilder-Quelle.');
                $out = nsfw_pixiv_pages((string)($in['id'] ?? ''));
                break;
            case 'start_texts_check':   // Startansicht: Texte prüfen (Vorschau, nichts gespeichert) – nur Besitzerin
            case 'start_texts_save':
                require_once __DIR__ . '/nsfwsocial.php';
                if (!nsfw_social_owner()) throw new NsfwError('Nur die Besitzerin darf die Texte der Startansicht ändern.');
                $r = nsfw_start_parse((string)($in['json'] ?? ''));
                if ($act === 'start_texts_check') { $out = ['preview' => $r['texts'], 'errors' => $r['errors']]; break; }
                if ($r['errors']) throw new NsfwError('Nicht gespeichert: ' . implode(' · ', array_slice($r['errors'], 0, 5)));
                $out = ['msg' => 'Texte gespeichert.', 'texts' => nsfw_start_export(nsfw_start_save($r['texts']))];
                break;
            case 'redgifs_tags':   // 9.8: beliebte Schlagwörter für die Auswahl
                $out = ['tags' => nsfw_provider_on('redgifs') ? nsfw_redgifs_tags() : []];
                break;
            case 'iwara_play':   // 9.6: Abspiel-Adressen (Browser lädt das Video direkt von Iwara)
                $out = nsfw_iwara_sources((string)($in['id'] ?? ''), true);
                break;
            case 'gate':   // „noch offen?“ vor jedem automatischen Weiterblättern – bis hierher kommt nur, wer das volle Tor hat
                $out = [];
                break;
            case 'autocomplete':
                $out = ['tags' => nsfw_autocomplete((string)($in['provider'] ?? 'e621'), (string)($in['term'] ?? ''))];
                break;
            case 'fav_toggle':
                $p = nsfw_post_from_input((string)($in['post'] ?? ''));
                $l = nsfw_favs($uid);
                $had = false;
                foreach ($l as $i => $f) if ($f['key'] === $p['key']) { unset($l[$i]); $had = true; }
                require_once __DIR__ . '/medien_ablage.php';
                if (ma_allowed(current_user()) && ($dlt = ma_fav_tokens((string)($in['post'] ?? ''), $uid))) $p['dlt'] = $dlt;   // Download-Beleg für die Besitzerin mitmerken
                if (!$had) array_unshift($l, ['mode' => 'nsfw', 'sig' => ''] + $p + ['added' => time()]);   // Medien: Eintrag aus dem NSFW-Modus
                nsfw_favs_save($uid, $l);
                $out = ['fav' => !$had, 'msg' => $had ? 'Aus den Favoriten entfernt.' : 'Zu den Favoriten.'];
                break;
            case 'favs':
                require_once __DIR__ . '/nsfwpixiv.php';
                $out = ['posts' => array_map(function ($p) { return nsfw_view($p) + ['fav' => true]; }, array_values(array_filter(nsfw_favs($uid), function ($p) {
                    if (($p['provider'] ?? '') === 'pixiv' && nsfw_pixiv_blocked([(string)($p['title'] ?? '')], array_map('strval', array_merge((array)($p['tags'] ?? []), (array)($p['artists'] ?? []))))) return false;   // früher Gespeichertes gegen die heutige Liste
                    if (!empty($p['unrated']) && !medien_unrated_ok(current_user())) return false;   // SFW-Favorit mit unbekannter Altersfreigabe: nur die Besitzerin
                    return nsfw_allowed($p, 'all') && (!in_array($p['provider'] ?? '', NSFW_SOCIAL_SOURCES, true) || nsfw_provider_on($p['provider']));   // 9.8: GhostSocial-API-Quellen nur, wenn für diese Person an
                })))];
                break;
            case 'saved':
                $out = ['items' => nsfw_saved($uid)];
                break;
            case 'saved_add':
                if (in_array($in['provider'] ?? '', [STRIP_GALLERY_ID, 'eigen'], true)) throw new NsfwError('Unbekannte Bilder-Quelle.');   // nie gespeicherte Suche (Automatik/Bot)
                if (in_array($in['provider'] ?? '', NSFW_SOCIAL_SOURCES, true) && !nsfw_provider_on((string)$in['provider'])) $in['provider'] = '';   // nicht freigeschaltet: wie ein unbekannter Name
                if (($in['provider'] ?? '') === 'bluesky') throw new NsfwError('Diese Quelle lässt sich nicht als gespeicherte Suche ablegen.');
                if (($in['provider'] ?? '') === 'reddit') throw new NsfwError('Reddit-Subreddits stehen in Einstellungen → Reddit (nicht als gespeicherte Suche).');   // 9.7: nie in Automatik/Bot
                if (in_array($in['provider'] ?? '', NSFW_SOCIAL_SOURCES, true)) throw new NsfwError('RedGIFs, X und Pixiv lassen sich nicht als gespeicherte Suche (Automatik/Bot) ablegen.');   // 9.8
                $l = nsfw_saved($uid);
                $q = implode(' ', nsfw_parse_tags((string)($in['q'] ?? '')));
                $item = ['id' => bin2hex(random_bytes(5)), 'name' => msf_name((string)($in['name'] ?? ''), $q, (string)($in['q'] ?? '')), 'provider' => isset(NSFW_PROVIDERS[$in['provider'] ?? '']) ? $in['provider'] : 'e621',
                         'q' => $q, 'rating' => isset(NSFW_RATINGS[$in['rating'] ?? '']) ? $in['rating'] : 'nsfw', 'order' => in_array($in['order'] ?? '', ['new', 'score', 'favs', 'random'], true) ? $in['order'] : 'new', 'mode' => 'nsfw'];
                array_unshift($l, $item);
                nsfw_saved_save($uid, $l);
                $out = ['msg' => 'Suche gespeichert.', 'items' => $l];
                break;
            case 'saved_delete':
                $l = array_values(array_filter(nsfw_saved($uid), function ($s) use ($in) { return $s['id'] !== ($in['id'] ?? ''); }));
                nsfw_saved_save($uid, $l);
                $out = ['items' => $l];
                break;
            case 'owner_filter':   // Besitzerin: Inhaltsfilter ihrer Ansicht an/aus (Minderjährigenschutz bleibt immer aktiv)
                if (empty($G['owner'])) throw new NsfwError('Unbekannte Aktion.');
                $on = ($in['filter'] ?? '') === 'an';
                medien_owner_filter_set($uid, $on);
                audit('Medien: Filter der Besitzerin ' . ($on ? 'an' : 'aus'), 'Minderjährigenschutz bleibt immer aktiv');
                $out = ['msg' => $on ? 'Filter an.' : 'Filter aus – der Minderjährigenschutz bleibt immer aktiv.', 'filter' => $on];
                break;
            case 'settings_save':   // gilt für ALLE (Blacklist, Proxy, Standard-Quelle, API-Schlüssel) – nur Besitzerin/RootAdmin (Prüfung 2026-12-20)
                if (empty($G['cfg_admin'])) throw new NsfwError('Diese Einstellungen gelten für alle – ändern dürfen sie nur die Besitzerin und RootAdmin.');
                $c = nsfw_cfg();
                $c['blacklist'] = array_slice(array_values(array_unique(array_filter(array_map('nsfw_norm_tag', preg_split('/[\s,]+/u', (string)($in['blacklist'] ?? '')) ?: []), 'strlen'))), 0, 200);
                $c['proxy'] = !empty($in['proxy']);
                $c['default'] = isset(NSFW_PROVIDERS[$in['default'] ?? '']) && !in_array($in['default'] ?? '', NSFW_SOCIAL_SOURCES, true) ? $in['default'] : 'e621';   // gilt für alle – nie eine GhostSocial-API-Quelle
                nsfw_cfg_save($c);
                foreach (['e621', 'danbooru', 'gelbooru', 'rule34'] as $p) {
                    if (!isset($in['user_' . $p])) continue;
                    if (!empty($in['clear_' . $p])) { nsfw_key_set($p, '', null); continue; }
                    nsfw_key_set($p, trim((string)$in['user_' . $p]), trim((string)($in['key_' . $p] ?? '')) ?: null);
                }
                audit('NSFW-Galerie: Einstellungen gespeichert');
                $out = ['msg' => 'Gespeichert.'];
                break;
            case 'discord_channels':   // 10.x: Kanäle des Webseiten-Servers über den GhostNode-Bot (kein eigener Website-Bot mehr)
                require_once __DIR__ . '/botlink.php';
                if (!can('discord.manage')) throw new NsfwError('Dafür brauchst du das Recht „Discord verwalten“.');
                try { $out = ['channels' => array_values(array_map(function ($c) { return ['id' => (string)$c['id'], 'name' => (string)$c['name'], 'nsfw' => !empty($c['nsfw'])]; }, (array)(botlink_call('channels', [])['channels'] ?? [])))]; }
                catch (BotLinkError $e) { throw new NsfwError($e->getMessage()); }
                break;
            case 'discord_post':
                require_once __DIR__ . '/botlink.php';
                if (!can('discord.manage')) throw new NsfwError('Dafür brauchst du das Recht „Discord verwalten“.');
                $p = nsfw_post_from_input((string)($in['post'] ?? ''));
                if (in_array($p['provider'], NSFW_SOCIAL_SOURCES, true)) throw new NsfwError('Beiträge aus Reddit, RedGIFs, X und Pixiv (GhostSocial API) gehen nicht nach Discord.');   // 9.7/9.8
                $adult = $p['rating'] !== 's';
                // 18+ in Discord: nur mit Verified 18+ (Webseite) – der Bot prüft zusätzlich Not-Aus, Server-Schalter und altersbeschränkten Kanal
                if ($adult && !botsso_nsfw18(current_user())) throw new NsfwError('NSFW-Bilder in Discord posten geht nur mit Verified 18+ (VRChat-Altersverifizierung, NSFW-Schalter in Nexus).');
                try { $r = botlink_send(nsfw_discord_payload($p, mb_substr(trim((string)($in['note'] ?? '')), 0, 500)), $adult, discord_valid_id((string)($in['channel'] ?? ''))); }
                catch (BotLinkError $e) { throw new NsfwError($e->getMessage()); }
                audit('NSFW-Galerie: Bild in Discord gepostet', '#' . ($r['channel'] ?? '') . ' – ' . $p['key']);
                $out = ['msg' => 'In #' . ($r['channel'] ?? '') . ' gepostet.'];
                break;
            default:
                throw new NsfwError('Unbekannte Aktion.');
        }
    if (($filter ?? '') !== '') $out['notes'] = array_merge([$filter], (array)($out['notes'] ?? []));
    return $out;
}

/** Seite im NSFW-Modus (HTML). $switch = Schalter SFW/NSFW (HTML). */
/** 🔞 Darkroom-Eintrag auf der 18+-Startseite – nur mit derselben Prüfung wie das Tor (dr_link_url), sonst '' (nichts im HTML) */
function medien_darkroom_html(?array $u): string {
    require_once __DIR__ . '/darkroom.php';
    $url = dr_link_url($u);
    if ($url === '') return '';
    return '<div class="ns-darkroom" style="margin-top:18px;display:flex;flex-wrap:wrap;align-items:center;gap:12px">'
        . '<a class="btn" href="' . htmlspecialchars($url, ENT_QUOTES) . '" rel="noopener noreferrer">18+ Darkroom öffnen</a>'
        . '<span>Eigene Bilder teilen – nur für verifizierte Erwachsene, Einlass über deine GhostID.</span></div>';
}
/** Schalter „Filter: aus (Besitzerin)“ – nur für die Besitzerin im NSFW-Modus (sonst leer). Echtes Formular, geht ohne Skript. */
function medien_owner_filter_html(array $G): string {
    if (empty($G['owner'])) return '';
    $free = !empty($G['free']);
    return '<form class="md-ownerfilter" method="post" action="medien.php" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px">'
        . csrf_field() . '<input type="hidden" name="act" value="owner_filter"><input type="hidden" name="filter" value="' . ($free ? 'an' : 'aus') . '">'
        . '<button type="submit" class="btn btn-sm" role="switch" aria-checked="' . ($free ? 'false' : 'true') . '" title="' . ($free ? 'Filter einschalten' : 'Filter ausschalten') . '">'
        . ($free ? 'Filter: aus (Besitzerin)' : 'Filter: an') . '</button>'
        . '<span class="ns-small">Der Minderjährigenschutz bleibt immer aktiv.</span></form>';
}
function medien_nsfw_page(array $G, string $switch): void {
    $uid = (int)$G['uid'];
    $GLOBALS['__nsfw_owner_free'] = !empty($G['free']);   // Besitzerin ohne Filter: Start-Favoriten ohne Galerie-Blacklist, keine Unschärfe-Vorgabe
    $cfg = nsfw_cfg();
    if (!empty($G['free'])) $cfg['blur'] = false;
    $providers = [];
    foreach (NSFW_PROVIDERS as $id => $_) {
        if (!nsfw_provider_on($id)) continue;   // 9.6: Iwara nur mit schriftlicher Erlaubnis
        $P = nsfw_provider($id);
        $k = nsfw_key($id);
        $providers[$id] = ['name' => $P['name'], 'icon' => $P['icon'], 'img' => quellbild_url($id), 'hint' => $P['hint'], 'nsfw' => $P['nsfw'], 'sfw' => $P['sfw'], 'fmt' => $P['fmt'],
                           'auto' => in_array($P['fmt'], ['e621', 'danbooru', 'waifuim', 'waifupics', 'redgifs', 'pixiv'], true), 'cats' => NSFW_CATEGORIES[$id] ?? null,
                           'needs_key' => in_array($id, ['gelbooru', 'rule34'], true) && $k['key'] === '', 'user' => !empty($G['cfg_admin']) ? $k['user'] : '', 'has_key' => $k['key'] !== ''];   // Konto-Name nur für die Verwaltung
    }
    if (isset($providers['bluesky'])) $providers['bluesky'] = array_merge($providers['bluesky'], nsfw_bsky_ui($uid));
    $gs = strip_gallery_source(current_user());   // 🔞 GhostStrip: nur mit vollem Tor – sonst steht die Quelle nirgends (Liste, JSON, Startkacheln)
    if ($gs !== null) $providers[STRIP_GALLERY_ID] = $gs + ['img' => quellbild_url(STRIP_GALLERY_ID)];
    require_once __DIR__ . '/medien_box.php';   // eigene Dateien: nur mit Recht und vollem Tor – sonst steht die Quelle nirgends
    $bs = mbx_source(current_user(), $G);
    if ($bs !== null) $providers[MBX_ID] = $bs + ['img' => quellbild_url(MBX_ID)];
    require_once __DIR__ . '/medien_tg.php';   // Kanal-Medien: nur mit Einzelrecht steht die Quelle in der Liste
    $tg = mtg_source(current_user(), $G);
    if ($tg !== null) $providers[MTG_ID] = $tg;
    $boxOwner = mbx_owner(current_user(), $G);
    if (!isset($providers[$cfg['default']]) || $cfg['default'] === STRIP_GALLERY_ID || $cfg['default'] === MBX_ID || $cfg['default'] === MTG_ID) $cfg['default'] = 'e621';
    $reddit = isset($providers['reddit']) ? nsfw_reddit_view($uid) : null;   // 9.7: Liste und Status nur, wenn die Quelle für diese Person an ist
    $xsrc = isset($providers['x']) ? nsfw_x_view($uid) : null;               // 9.8
    $redgifs = isset($providers['redgifs']) ? nsfw_redgifs_view() : null;     // 9.8
    $pixiv = isset($providers['pixiv']) ? nsfw_pixiv_view() : null;           // Grauzone, nur Besitzerin
    $bsky = isset($providers['bluesky']) ? nsfw_bsky_view($uid) : null;        // Besitzerin oder Einzelrecht
    $owner = nsfw_social_owner();
    $startFavs = array_values(array_filter(nsfw_favs($uid), fn($p) => is_array($p) && isset($p['provider'], $p['tags']) && nsfw_allowed($p, 'all') && isset($providers[$p['provider']])));
    $startSaved = nsfw_saved($uid);
    $startHtml = nsfw_start_render($providers, ['uid' => $uid, 'owner' => $owner, 'blur' => (bool)$cfg['blur'], 'reddit' => $reddit, 'x' => $xsrc, 'until' => nsfw_start_until(current_user() ?? []),
        'saved' => $startSaved, 'favs' => $startFavs, 'keys_missing' => array_values(array_map(fn($id) => $providers[$id]['name'], array_keys(array_filter($providers, fn($p) => !empty($p['needs_key'])))))]);
    $discord = can('discord.manage');
    if ($discord) { require_once __DIR__ . '/botlink.php'; $discord = botlink_ready(); }
    require_once __DIR__ . '/medien_ablage.php';
    $ma = ma_allowed(current_user());   // „In meinen Speicher“: nur für die Besitzerin steht etwas davon im HTML
    require_once __DIR__ . '/medien_webhook.php';
    $me = current_user();
    $wh = mwh_may($me);   // Webhooks: nur mit Einzelrecht steht etwas davon im HTML
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="same-origin">
    <title>Medien · NSFW</title>
    <?php echo emoji_favicon('sicherheit'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/nsfw.css">
    <link rel="stylesheet" href="assets/css/medien.css">
    <link rel="stylesheet" href="assets/css/medien-player.css">
    <link rel="stylesheet" href="assets/css/bild-auswahl.css">
    <link rel="stylesheet" href="assets/css/fastatus.css">
    <link rel="stylesheet" href="assets/css/hubside.css">
    <link rel="stylesheet" href="assets/css/medien-leisten.css">
    <link rel="stylesheet" href="assets/css/medien-suchfav.css">
</head>
<body class="ns-body mdl-page">
<?php auth_corner(); ?>
<?php
    // Rechte Leiste: Download-Teile nur für die Besitzerin ($ma)
    $tools = '<section class="mdl-box" aria-labelledby="mdlToolT"><h2 id="mdlToolT">Ansicht und Werkzeuge</h2>' . medien_owner_filter_html($G)
        . '<label class="ns-check"><input type="checkbox" id="blurToggle"> Unschärfe</label>'
        . '<button type="button" class="btn btn-sm" id="sideSlide">▶ Diashow</button>'
        . '<button type="button" class="btn btn-sm" id="saveSearch" title="Suche merken">' . gn_ui('anheften') . ' Suche merken</button></section>';
?>
<div class="wrapper mdl-wrap">
<div class="hs-shell mdl-shell">
    <?php echo medien_leiste_links($switch, 'tabs', ['start' => 'Start', 'search' => 'Suche', 'favs' => 'Favoriten', 'saved' => 'Gespeichert', 'settings' => 'Einstellungen'], $providers),
        medien_leiste_rechts($ma ? 'Download und Werkzeuge' : 'Werkzeuge', medien_auswahl_html($ma, $wh) . $tools); ?>
    <div class="mdl-main">
    <div class="nav-bar">
        <a href="dashboard.php" class="nav-back">&larr; ZUM DASHBOARD</a>
        <span class="ns-panic-hint" title="Panik-Taste">⇧ + P = sofort weg</span>
    </div>
    <header class="ns-head">
        <div>
            <div class="hud-tag">Medien // NSFW</div>
            <h1><?php echo gn_img('z3', 32); ?> NSFW-Galerie</h1>
        </div>
    </header>

    <section data-pane="start" aria-label="Start">
        <?php echo $startHtml; ?>
        <?php echo medien_darkroom_html(current_user()); ?>
        <?php require_once __DIR__ . '/strip.php'; echo medien_strip_html(current_user()); /* 🔞 GhostStrip – nur mit NSFW- UND Darkroom-Tor */ ?>
        <div class="nl-grid" style="margin-top: 18px;"><?php echo fastatus_card_html(null, 'panel'); ?></div>
        <?php if ($owner) echo nsfw_start_editor_html(); ?>
    </section>

    <section data-pane="search" hidden>
        <form id="searchForm" class="ns-search panel">
            <select name="provider" id="provider" aria-label="Quelle" data-bild-auswahl></select>
            <div class="ns-tagwrap">
                <input type="search" name="q" id="q" autocomplete="off" placeholder="Tags, z. B. fox solo -feral" aria-label="Tags">
                <div class="ns-ac" id="ac" hidden></div>
            </div>
            <select name="rating" id="rating" aria-label="Inhalt">
                <?php foreach (NSFW_RATINGS as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $k === 'nsfw' ? ' selected' : ''; ?>><?php echo e($l); ?></option><?php endforeach; ?>
            </select>
            <select name="order" id="order" aria-label="Sortierung">
                <option value="new">neueste</option><option value="score">beste Bewertung</option><option value="favs">meiste Favoriten</option><option value="random">zufällig</option>
            </select>
            <button class="btn btn-gold">Suchen</button>
        </form>
        <div class="ns-info" id="provHint"></div>
        <div class="ns-cats" id="cats" hidden></div>
        <div id="results" class="ns-grid"><div class="ns-empty">Wähle eine Quelle und suche nach Tags – oder einfach „Suchen“ für die neuesten Bilder.</div></div>
        <div class="ns-more"><button type="button" class="btn" id="moreBtn" hidden>Mehr laden</button></div>
    </section>

    <section data-pane="favs" hidden>
        <div class="ns-tools"><input type="search" id="favFilter" placeholder="Favoriten nach Tag filtern …"><select id="favProv" aria-label="Quelle der Favoriten" data-bild-auswahl><option value="">alle Quellen</option></select><span class="ns-small" id="favCount"></span><button type="button" class="btn btn-sm" id="favSlide">▶ Diashow</button><button type="button" class="btn btn-sm" id="favExport">Export</button></div>
        <div id="favBox" class="ns-grid"></div>
    </section>

    <section data-pane="saved" hidden>
        <div class="panel"><div class="panel-title">Gespeicherte Suchen</div><div id="savedBox"></div>
            <p class="ns-small">Gespeicherte Suchen kannst du in der Discord-Zentrale unter „Automatik“ auch automatisch in einen NSFW-Kanal posten lassen.</p></div>
    </section>

    <section data-pane="settings" hidden>
        <?php if ($ma) echo ma_card_html('panel'), ma_log_html('panel'); ?>
        <?php if ($wh) echo mwh_card_html('panel', true, ma_allowed($me)); ?>
        <?php if ($boxOwner) echo mbx_card_html('panel'); ?>
        <form id="settingsForm" class="ns-cols">
<?php if (empty($G['cfg_admin'])): ?>
            <div class="panel">
                <div class="panel-title">Blacklist &amp; Quellen</div>
                <p class="ns-small">Blacklist, API-Schlüssel, Bilder-Proxy und Standard-Quelle gelten für alle – sie verwalten die Besitzerin und RootAdmin.</p>
                <p class="ns-small">Immer gesperrt (fest eingebaut): <?php echo e(implode(', ', NSFW_FORCED_BLACKLIST)); ?></p>
                <button type="button" class="btn btn-sm" id="diagBtn">Bilder-Test für die Standard-Quelle</button>
                <div id="diagBox" class="ns-diag"></div>
            </div>
<?php else: ?>
            <div class="panel">
                <div class="panel-title">Konten &amp; API-Schlüssel</div>
                <p class="ns-small">Gelbooru und Rule34 verlangen inzwischen einen kostenlosen API-Schlüssel. Bei e621 und Danbooru ist er optional (mehr Tags, eigene Blacklist der Seite).
                   Schlüssel werden verschlüsselt gespeichert und nie wieder angezeigt.</p>
                <?php foreach (['e621' => ['Benutzername', 'API-Key (Konto → Manage API Access)'], 'danbooru' => ['Benutzername', 'API-Key (Profil → API Key)'],
                                'gelbooru' => ['User-ID', 'API-Key (Settings → Options)'], 'rule34' => ['User-ID', 'API-Key (Options → API Access Credentials)']] as $p => [$lu, $lk]): ?>
                    <fieldset class="ns-key">
                        <legend><?php echo quellbild($p, 22) . ' ' . e(NSFW_PROVIDERS[$p][0]); ?> <?php if ($providers[$p]['has_key']): ?><span class="ns-ok">hinterlegt</span><?php endif; ?></legend>
                        <input type="text" name="user_<?php echo $p; ?>" value="<?php echo e($providers[$p]['user']); ?>" placeholder="<?php echo e($lu); ?>" autocomplete="off">
                        <input type="password" name="key_<?php echo $p; ?>" placeholder="<?php echo $providers[$p]['has_key'] ? '•••••• (leer lassen = behalten)' : e($lk); ?>" autocomplete="off">
                        <?php if ($providers[$p]['has_key']): ?><label class="ns-check"><input type="checkbox" name="clear_<?php echo $p; ?>" value="1"> entfernen</label><?php endif; ?>
                    </fieldset>
                <?php endforeach; ?>
            </div>
            <div class="panel">
                <div class="panel-title">Blacklist</div>
                <label class="field">Eigene gesperrte Tags (Leerzeichen oder Komma getrennt)</label>
                <textarea name="blacklist" rows="5" placeholder="z. B. gore scat vore"><?php echo e(implode(' ', nsfw_user_blacklist())); ?></textarea>
                <p class="ns-small">Immer gesperrt (fest eingebaut): <?php echo e(implode(', ', NSFW_FORCED_BLACKLIST)); ?></p>
                <div class="panel-title" style="margin-top: 18px;">Privatsphäre</div>
                <label class="ns-check"><input type="checkbox" name="proxy" value="1"<?php echo $cfg['proxy'] ? ' checked' : ''; ?>> Bilder über deinen Server laden (die Bilder-Seiten sehen dann deine IP nicht; braucht mehr Server-Traffic)</label>
                <p class="ns-small">Kann dein Browser die Bilder nicht direkt laden (Werbeblocker, Jugendschutz-/DNS-Filter des Routers oder Anbieters, Hotlink-Schutz),
                   weicht die Galerie automatisch auf deinen Server aus.</p>
                <button type="button" class="btn btn-sm" id="diagBtn">Bilder-Test für die Standard-Quelle</button>
                <div id="diagBox" class="ns-diag"></div>
                <label class="field">Standard-Quelle</label>
                <select name="default" aria-label="Standard-Quelle" data-bild-auswahl><?php foreach ($providers as $id => $p): if (in_array($id, NSFW_SOCIAL_SOURCES, true) || $id === MBX_ID || $id === MTG_ID || $id === STRIP_GALLERY_ID) continue; ?><option value="<?php echo $id; ?>" data-bild="<?php echo e($p['img']); ?>"<?php echo $cfg['default'] === $id ? ' selected' : ''; ?>><?php echo e($p['name']); ?></option><?php endforeach; ?></select>
                <button class="btn btn-gold" style="margin-top: 14px;">Speichern</button>
            </div>
<?php endif; ?>
<?php if ($reddit !== null): ?>
            <div class="panel sz-xl" id="redditCard" aria-labelledby="rdTitle">
                <div class="panel-title" id="rdTitle">Reddit · deine Subreddits</div>
                <p class="ns-small">Über die GhostSocial API (ohne offizielle Reddit-API: Arctic Shift – Grauzone). <?php echo $reddit['owner'] ? 'Freigabe: „ghostnode socialapi arcticshift besitzerin|alle“ (Vorgabe: nur du).' : 'Deine Liste ist nur für dich.'; ?> Nie für den Bot, nicht nach Discord.
                   Bilder, Galerien, GIFs und Videos laden direkt von Reddit. Feste Sperrliste und deine Blacklist gelten auch hier.</p>
                <?php if (!$reddit['ready']): ?><p class="ns-diaghint"><?php echo e($reddit['hint']); ?></p><?php endif; ?>
                <div class="ns-rdadd">
                    <input type="text" id="rdName" maxlength="23" placeholder="Subreddit, z. B. VRChat" aria-label="Subreddit hinzufügen" autocomplete="off" pattern="(r/)?[A-Za-z0-9_]{2,21}">
                    <button type="button" class="btn" id="rdAdd">＋ Hinzufügen</button>
                </div>
                <div id="rdList" class="ns-rdlist" aria-live="polite"></div>
                <label class="field" for="rdBlock">Reddit-Sperrwörter und Flairs (eine Zeile oder Komma je Eintrag) – gelten für Titel, Text und Flair</label>
                <textarea id="rdBlock" rows="3" placeholder="z. B. spoiler, meta"><?php echo e(implode("\n", $reddit['block'])); ?></textarea>
                <button type="button" class="btn btn-gold" id="rdSave" style="margin-top: 12px;">Reddit speichern</button>
            </div>
<?php endif; ?>
<?php if ($pixiv !== null): ?>
            <div class="panel sz-xl" id="pixivCard" aria-labelledby="pxTitle">
                <div class="panel-title" id="pxTitle">Pixiv · nur für dich</div>
                <p class="ns-diaghint" role="note"><?php echo e($pixiv['notice']); ?></p>
                <p class="ns-small">Suche nach Schlagwörtern (mit „-wort“ ausschließen), leer = Rangliste (neueste = Tag, beste = Woche, meiste Favoriten = Monat; bei „NSFW“/„explizit“ die R-18-Rangliste),
                   „@Nummer“ = Werke einer Person, Pixiv-Adresse oder „id:Nummer“ = ein Werk. Feste Sperrliste, japanische Begriffe für Minderjährige und deine Blacklist gelten.
                   Nie für den Bot, nicht nach Discord, keine gespeicherten Suchen.</p>
                <?php if (!$pixiv['ready']): ?><p class="ns-diaghint"><?php echo e($pixiv['hint']); ?></p><?php else: ?><p class="ns-ok">Pixiv ist eingerichtet.</p><?php endif; ?>
            </div>
<?php endif; ?>
<?php if ($bsky !== null): ?>
            <div class="panel sz-xl" id="bskyCard" aria-labelledby="bsTitle">
                <div class="panel-title" id="bsTitle">GhostSky 18+<?php echo $bsky['owner'] ? ' · nur du und Freigeschaltete' : ''; ?></div>
                <p class="ns-small">Inhalte kommen von Bluesky (US-Anbieter, CLOUD Act), nur ansehen. Bilder und Videos laden direkt von Bluesky, gesucht wird ohne Anmeldung über die GhostSocial API.
                   Feste Sperrliste und deine Blacklist gelten auch hier. Keine Bild-Favoriten; Suchen lassen sich als Favorit merken. Keine gespeicherten Suchen, nie für den Bot, nicht nach Discord.</p>
                <?php if (!$bsky['ready']): ?><p class="ns-diaghint"><?php echo e($bsky['hint']); ?></p><?php endif; ?>
                <label class="field" for="bsList">Meine Hashtags und Konten (je Zeile ein Eintrag; höchstens <?php echo NSFW_BSKY_TAGS_MAX; ?> #Hashtags und <?php echo NSFW_BSKY_ACC_MAX; ?> @Konten)</label>
                <textarea id="bsList" data-list rows="6" spellcheck="false" placeholder="#furryart&#10;@name.bsky.social"><?php echo e($bsky['list']); ?></textarea>
                <label class="field" for="bsBlock">Sperrwörter für GhostSky 18+ (eine Zeile oder Komma je Eintrag) – gelten für Text, Hashtags und Konto</label>
                <textarea id="bsBlock" data-block rows="3" placeholder="z. B. werbung"><?php echo e($bsky['block']); ?></textarea>
                <button type="button" class="btn btn-gold" data-listsave="bsky_save" data-src="bluesky" style="margin-top: 12px;">Liste speichern</button>
            </div>
<?php endif; ?>
<?php if ($xsrc !== null): ?>
            <div class="panel sz-xl" id="xCard" aria-labelledby="xTitle">
                <div class="panel-title" id="xTitle">𝕏 X · deine Konten und Hashtags</div>
                <p class="ns-small">Konten über die GhostSocial API (FxTwitter – Grauzone, ohne offizielle X-API), Hashtags über die offizielle X-API (kostenpflichtig, Tagesbudget). <?php echo $xsrc['owner'] ? 'Freigabe: „ghostnode socialapi fxtwitter besitzerin|alle“ (Konten) bzw. „ghostnode socialapi x besitzerin|alle“ (Hashtags) – Vorgabe: nur du.' : 'Deine Listen sind nur für dich.'; ?> Nie für den Bot, nicht nach Discord.
                   Fotos und Videos laden direkt von X. Feste Sperrliste und deine Blacklist gelten auch hier – auch für Hashtags.</p>
                <?php if (!$xsrc['ready'] && $xsrc['acc_on']): ?><p class="ns-diaghint"><?php echo e($xsrc['hint']); ?></p><?php endif; ?>
                <?php if (!$xsrc['acc_on']): ?><p class="ns-small">X-Konten sind gerade nur für die Besitzerin freigegeben – Hashtags gehen trotzdem.</p><?php endif; ?>
                <div class="ns-rdadd">
                    <input type="text" id="xName" maxlength="40" placeholder="X-Konto, z. B. @NASA" aria-label="X-Konto hinzufügen" autocomplete="off">
                    <button type="button" class="btn" id="xAdd">＋ Hinzufügen</button>
                </div>
                <div id="xList" class="ns-rdlist" aria-live="polite"></div>
                <label class="field" for="xTag"># Hashtags (höchstens <?php echo NSFW_X_TAGS_MAX; ?>) – neueste Beiträge mit Bild/Video, ohne Reposts</label>
                <?php if (!$xsrc['tags_on']): ?><p class="ns-diaghint"><?php echo e($xsrc['tags_hint']); ?></p><?php endif; ?>
                <?php if ($xsrc['owner'] && !empty($xsrc['budget'])): ?><p class="ns-small" id="xBudget">X-API heute: <?php echo (int)$xsrc['budget']['used']; ?> von <?php echo (int)$xsrc['budget']['limit']; ?> Lesezugriffen (nur du siehst das; Budget: „ghostnode socialapi zugang“).</p><?php endif; ?>
                <div class="ns-rdadd">
                    <input type="text" id="xTag" maxlength="61" placeholder="Hashtag, z. B. #furryart" autocomplete="off">
                    <button type="button" class="btn" id="xTagAdd">＋ Hinzufügen</button>
                </div>
                <div id="xTags" class="ns-rdlist" aria-live="polite"></div>
                <label class="field" for="xLang">Sprache der Hashtag-Beiträge</label>
                <select id="xLang"><?php foreach (NSFW_X_LANGS as $k => $l): ?><option value="<?php echo e($k); ?>"<?php echo $k === $xsrc['lang'] ? ' selected' : ''; ?>><?php echo e($l); ?></option><?php endforeach; ?></select>
                <label class="field" for="xBlock">X-Sperrwörter (eine Zeile oder Komma je Eintrag) – gelten für Text und Kontoname</label>
                <textarea id="xBlock" rows="3" placeholder="z. B. werbung"><?php echo e(implode("\n", $xsrc['block'])); ?></textarea>
<?php if (!empty($xsrc['nitter'])): $nt = $xsrc['nitter']; ?>
                <div class="ns-nitter" id="xNitter" aria-labelledby="xNitterTitle">
                    <h3 class="field" id="xNitterTitle">X über Nitter (Grauzone) · nur für dich</h3>
                    <p class="ns-diaghint" role="note"><?php echo e($nt['notice']); ?></p>
                    <?php if (!$nt['ready']): ?><p class="ns-diaghint"><?php echo e($nt['setup']); ?></p><?php endif; ?>
                    <label class="field" for="xFirst">Welche Quelle zuerst? (fällt sie aus, kommt die andere)</label>
                    <select id="xFirst"><?php foreach ($nt['firsts'] as $k => $l): ?><option value="<?php echo e($k); ?>"<?php echo $k === $nt['first'] ? ' selected' : ''; ?>><?php echo e($l); ?></option><?php endforeach; ?></select>
                    <?php if ($nt['instances']): ?>
                    <div class="ns-tablewrap"><table class="ns-table" aria-label="Nitter-Instanzen und Status">
                        <thead><tr><th scope="col">Instanz</th><th scope="col">Zustand</th><th scope="col">Letzter Erfolg</th><th scope="col">Letzter Fehler</th></tr></thead>
                        <tbody><?php foreach ($nt['instances'] as $i): ?><tr><td><?php echo e(!empty($i['local']) ? 'eigene Instanz (' . $i['host'] . ')' : $i['host']); ?></td>
                            <td><?php echo e(['ok' => 'ok', 'fehler' => 'Fehler', 'zurueckgestellt' => 'zurückgestellt', 'unbekannt' => '– noch nicht gefragt'][$i['state']] ?? '–'); ?><?php echo $i['retry_after'] ? ' (noch ' . (int)ceil($i['retry_after'] / 60) . ' min)' : ''; ?></td>
                            <td><?php echo e($i['last_ok'] !== '' ? substr($i['last_ok'], 0, 16) : '–'); ?></td>
                            <td><?php echo e($i['last_fail'] !== '' ? substr($i['last_fail'], 0, 16) . ($i['error'] !== '' ? ' · ' . $i['error'] : '') : '–'); ?></td></tr><?php endforeach; ?></tbody>
                    </table></div>
                    <p class="ns-small">Eigene Instanz: „ghostnode nitter status“ · X-Konto: „ghostnode nitter konto“ · fremde Instanzen ändern: „ghostnode socialapi nitter instanzen a.example,b.example“ · Status: „ghostnode socialapi nitter status“. Zeiten in UTC.</p>
                    <?php else: ?><p class="ns-small">Noch keine Instanzen eingetragen.</p><?php endif; ?>
                </div>
<?php endif; ?>
                <button type="button" class="btn btn-gold" id="xSave" style="margin-top: 12px;">X speichern</button>
            </div>
<?php endif; ?>
        </form>
    </section>
    </div>
</div>

    <div class="ns-lb gp-dlg" id="lb" hidden role="dialog" aria-modal="true">
        <button type="button" class="ns-lbx" data-close aria-label="Schließen">&times;</button>
        <button type="button" class="ns-nav prev" data-nav="-1" aria-label="Vorheriges">‹</button>
        <button type="button" class="ns-nav next" data-nav="1" aria-label="Nächstes">›</button>
        <div class="ns-lbmedia gp-box" id="lbMedia"></div>
        <aside class="ns-lbside gp-side" id="lbSide"></aside>
    </div>
</div>
<script type="application/json" id="nsData"><?php echo json_encode(['age' => true, 'providers' => $providers, 'default' => $cfg['default'], 'blur' => (bool)$cfg['blur'], 'discord' => $discord, 'reddit' => $reddit, 'x' => $xsrc, 'redgifs' => $redgifs, 'pixiv' => $pixiv,
    'uid' => $uid, 'sfav' => msf_view($uid, 'nsfw'), 'rt' => NSFW_RATING_LABEL,
    'ratingLabels' => ['safe' => 'Nur sicher (SFW)', 'nsfw' => 'Nur NSFW', 'questionable' => 'Fragwürdig', 'explicit' => 'Explizit', 'all' => 'Alles'], 'start' => ['saved' => $startSaved, 'owner' => $owner, 'texts' => $owner ? nsfw_start_export() : null],
    'social' => array_values(array_filter(NSFW_SOCIAL_SOURCES, fn($s) => !in_array($s, NSFW_SOCIAL_OWNER_ONLY, true) || isset($providers[$s]))), 'hls' => 'assets/vendor/hls.js-1.7.4/hls.min.js'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
<?php if ($ma || $wh) echo medien_auswahl_assets(); ?>
<?php if ($ma) echo ma_assets_html($G, $uid); ?>
<?php if ($wh) echo mwh_assets_html($me, true); ?>
<?php if ($wh) { require_once __DIR__ . '/ghostsky_medien.php'; echo gsw_medien_html($me, true); } ?>
<script src="assets/js/bild-auswahl.js"></script>
<?php if ($bs !== null || $boxOwner) echo mbx_assets_html($G, current_user()); /* vor nsfw.js: fängt Ladefehler der eigenen Bilder zuerst */ ?>
<script src="assets/js/medien-player.js"></script>
<script src="assets/js/medien-art.js"></script>
<script src="assets/js/medien-suchfav.js"></script>
<script src="assets/js/nsfw.js"></script>
<script src="assets/js/medien-leisten.js"></script>
</body>
</html>
<?php
}

/** Einmalige Altersbestätigung vor dem ersten Wechsel in den NSFW-Modus (nur für Personen, die alle Tore erfüllen) – Formular ohne Skript */
function medien_age_page(string $switch): void {
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="same-origin">
    <title>Medien · NSFW</title>
    <?php echo emoji_favicon('sicherheit'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/nsfw.css">
    <link rel="stylesheet" href="assets/css/medien.css">
    <link rel="stylesheet" href="assets/css/fastatus.css">
</head>
<body class="ns-body">
<?php auth_corner(); ?>
<div class="wrapper">
    <header class="ns-head"><div><div class="hud-tag">Medien // NSFW</div><h1><?php echo gn_img('z3', 32); ?> Medien</h1></div><?php echo $switch; ?></header>
    <div class="ns-gate panel">
        <div class="ns-gate-icon">18+</div>
        <h2>Nur für Erwachsene</h2>
        <p>Diese Seite zeigt Bilder von e621, Rule34, Danbooru und anderen Bilder-Seiten – darunter <b>explizite Inhalte für Erwachsene</b>.</p>
        <form id="ageForm" method="post" action="medien.php"><input type="hidden" name="act" value="age_ok">
            <label class="ns-check"><input type="checkbox" name="confirm" value="1" required> Ich bin mindestens 18 Jahre alt und möchte solche Inhalte sehen.</label>
            <button class="btn btn-gold">Bestätigen &amp; weiter</button>
            <a class="btn" href="medien.php?modus=sfw">Zurück zu SFW</a>
        </form>
        <p class="ns-small">Darstellungen Minderjähriger (z. B. die Tags <code>young</code>, <code>cub</code>, <code>loli</code>, <code>shota</code>) sind immer gesperrt – das lässt sich nicht abschalten.</p>
    </div>
</div>
</body>
</html>
<?php
}
