<?php
/**
 * Webseite 2.0 – einheitliches Menü für alle Seiten (Desktop + Handy) mit Suche.
 * Wird zentral über die Ausgabe eingehängt (direkt nach <body>), damit keine Seite einzeln angepasst werden muss.
 * Ausgenommen: Schnittstellen/Bilder/Downloads, die Landing-Page (eigenes Menü) und Seiten mit data-no-sitenav.
 */

require_once __DIR__ . '/support.php';
require_once __DIR__ . '/brand.php';

const SITENAV_SKIP = ['labelsync.php', 'labels-client.json.php', 'atproto-client.json.php', 'atproto-cb.php', 'index.php', 'p.php', 'cron.php', 'session.php', 'toyrelay.php', 'client.php', 'backup.php',
    'nexusacct.php', 'nexuschat.php', 'gchatapi.php', 'gchat.php', 'gchat-einlass.php', 'gchat-gate.php', 'nexuscomm.php', 'nexuswarn.php', 'nexuspulse.php', 'nexuslic.php', 'auth-discord.php', 'auth-telegram.php', 'vip.php', 'kofi.php', 'botapi.php', 'media.php', 'adminapi.php',
    'l.php', 'mailstart.php', 'avatar.php', 'avatar-mail.php', 'mailauth.php', 'mailconfig.php', 'matrixwk.php', 'ghostext.php'];
// Leiste (owner, 2026-12-01): nur das Wichtigste – alles andere steht gruppiert unter „Mehr ▾“.
// [Ziel, Symbol, Name, nötiges Recht]; Ziel „@social“/„@panel“ = eigener Dienst (Adresse aus der OIDC-App, siehe sitenav_service_urls()).
// 💬 GhostChat (Matrix): gut sichtbar direkt nach dem Dashboard – nur mit Recht chat.access und eingerichtetem Dienst (ghostnode matrix install).
const SITENAV_MAIN_USER = [
    ['dashboard.php', '🧭', 'Dashboard', null], ['@chat', '💬', 'GhostChat', 'chat.access'], ['nexus.php', '🥽', 'VRC Nexus', 'vrcx.access'], ['@social', '🐘', 'GhostSocials', 'social.access'],
    ['@panel', '🎮', 'GhostServers', 'panel.access'], ['downloads.php', '⬇', 'Downloads', null], ['events.php', '🗓️', 'Events', null],
];
const SITENAV_MAIN_GUEST = [['downloads.php', '⬇', 'Downloads', null], ['market.php', '🧩', 'Marktplatz', null], ['events.php', '🗓️', 'Events', null], ['changelog.php', '📜', 'Changelog', null]];
/** Kompatibel: alle Ziele, die je in der Leiste stehen können */
const SITENAV_MAIN = [...SITENAV_MAIN_USER, ...SITENAV_MAIN_GUEST];

// Reihenfolge, in der Menüpunkte bei Platzmangel aus der Leiste in „Mehr ▾“ wandern (höher = früher; gemessen per Skript, siehe fit());
// angemeldet bleibt das Dashboard, als Gast „Downloads“ immer sichtbar
const SITENAV_HIDE = ['events.php' => 5, 'downloads.php' => 4, '@panel' => 3, '@social' => 2, 'nexus.php' => 1];   // 💬 GhostChat (wie das Dashboard) wandert nie
const SITENAV_HIDE_GUEST = ['changelog.php' => 4, 'events.php' => 3, 'market.php' => 2];

/**
 * Gruppen in „Mehr ▾“ (auch im Burger-Menü): Schlüssel => [Symbol, Überschrift, kurze Beschreibung, Seiten in dieser Reihenfolge].
 * Seiten, die hier fehlen (eigene Seiten aus der Seitenverwaltung, neue Dateien), landen unter „Weitere Seiten“.
 * Sichtbar ist nur, was die Person öffnen darf (page_visible_in_index bzw. das Recht am Eintrag der Leiste).
 */
const SITENAV_GROUPS = [
    'community' => ['🫂', 'Community', 'Mitmachen, Leute finden, zusammen feiern', ['community.php', '@chat', '@social', '@pixel', 'events.php', 'live.php', 'wiki.php', 'contests.php', 'showcase.php', 'collab.php', 'avatarbasen.php', 'spaces.php', 'discord.php', 'ghostbot.php', 'socialbot.php', 'medien.php', 'furhub.php', 'labels.php']],
    'creator'   => ['🎨', 'Creator', 'Für alle, die Avatare, Welten und Kunst bauen', ['poster.php', 'market.php', 'tutorials.php', 'assets.php', 'creator.php', 'creatorboard.php', '2VRchat.php', 'newsletter.php']],
    'apps'      => ['🧩', 'Apps & Spiele', 'Unsere Apps und Spiele-Begleiter', ['dashboard.php', '@docs', '@gdocs', 'nexus.php', 'downloads.php', 'd2nexus.php', 'gamehub.php', 'pcbau.php', 'ghostmovie.php', '@panel', 'fdroid.php', 'api.php']],
    'news'      => ['📰', 'Neuigkeiten & Planung', 'Was neu ist, was kommt und wann', ['changelog.php', 'Roadmap.php', 'archiv.php', 'feed.php', 'calendar.php', 'countdown.php', 'planer.php']],
    'help'      => ['💡', 'Hilfe & Infos', 'Anleitungen, Rückmeldungen, Regeln', ['doku.php', 'hilfe.php', 'feedback.php', 'antrag.php', 'moderation.php', 'design.php', 'infrastruktur.php', 'transparenz.php', 'lizenzen.php', 'datenschutz.php', 'impressum.php']],
    'tools'     => ['🧰', 'Werkzeuge', 'Links und Helfer', ['ghostsearch.php', 'upload.php', 'links.php', 'uebersetzer.php', '1linkseite.php', 'linkcheck.php', 'backup.php']],
];
/** Nur für die Besitzerin (erstes Administrator-Konto, page_is_site_owner()): eigene Gruppe für PAGE_OWNER_ONLY */
const SITENAV_GROUP_PRIVATE = ['🔒', 'Privat', 'Nur für dich sichtbar'];
const SITENAV_GROUP_OTHER = ['📁', 'Weitere Seiten', 'Eigene Seiten und alles Übrige'];
/** Nie in „Mehr ▾“: eigene Bereiche oben rechts (Zentrale, Postfach) und Schnittstellen */
const SITENAV_NOT_IN_MORE = ['index.php', 'admin.php', 'postfach.php', 'pma.php', 'ap.php'];
/** Kurze Beschreibung je Kachel (sonst die gekürzte Beschreibung aus der Seitenverwaltung) */
const SITENAV_SHORT = [
    'dashboard.php' => 'Deine Startseite mit Widgets', 'nexus.php' => 'VRChat-Freunde, Welten, Avatare', '@social' => 'Kurze Beiträge im Fediverse (Mastodon)', '@panel' => 'Gameserver verwalten', '@docs' => 'Verschlüsselte Texte und Tabellen', '@gdocs' => 'Office-Dateien aus GhostCloud bearbeiten', '@pixel' => 'Fotos teilen (Pixelfed)', '@chat' => 'Gruppenchats, verschlüsselt',
    'downloads.php' => 'Alle Apps und Tools', 'events.php' => 'Termine und Treffen', 'wiki.php' => 'Wer ist wer in der Community', 'contests.php' => 'Mitmachen, einreichen, abstimmen',
    'showcase.php' => 'Highlights der Woche', 'collab.php' => 'Leute für Projekte finden', 'avatarbasen.php' => 'Avatar-Basen und Favoriten', 'spaces.php' => 'Räume für Gruppen und Clubs', 'discord.php' => 'Discord-Server verwalten', 'ghostbot.php' => 'Discord, Matrix, Telegram', 'socialbot.php' => 'Beiträge für Instagram, Mastodon, Telegram',
    'furhub.php' => 'Fursona, Spiele, Cons, Stammtische, Shops', 'medien.php' => 'Bilder und GIFs durchsuchen', 'poster.php' => 'Bilder für VRChat-Welten', 'market.php' => 'Plugins, Themes, Widgets',
    'tutorials.php' => 'Anleitungen Schritt für Schritt', 'assets.php' => 'Assets mit klarer Lizenz', 'creator.php' => 'Portfolios und Aufträge', 'creatorboard.php' => 'Aufträge anfragen und anbieten',
    '2VRchat.php' => 'Assets, Shader, Prefabs', 'newsletter.php' => 'News für Creator per Mail', 'd2nexus.php' => 'Destiny 2: Reset, Xûr, App, Builds, Guides', 'gamehub.php' => 'Spiele, Termine, Gratis-Spiele, Cheats', 'pcbau.php' => 'PC-Setup zusammenstellen und prüfen', 'ghostmovie.php' => 'Filme, Serien, Anime, Kalender',
    'fdroid.php' => 'Android-Apps per F-Droid', 'api.php' => 'Web-API und Schlüssel', 'changelog.php' => 'Alle Versionen von VRC Nexus', 'Roadmap.php' => 'Was als Nächstes kommt',
    'archiv.php' => 'Alle Versionen und Ankündigungen', 'feed.php' => 'Neuigkeiten aus dem Netz', 'calendar.php' => 'Termine und Kalender-Abos', 'countdown.php' => 'Countdowns bis zum Ereignis',
    'doku.php' => 'Anleitung zu den Apps', 'hilfe.php' => 'Anleitungen und Hilfe-Artikel mit Suche', 'feedback.php' => 'Ideen und Fehler melden', 'antrag.php' => 'Tickets und Anträge an das Team', 'moderation.php' => 'Entscheidungen zu deinen Inhalten',
    'design.php' => 'Farben, Schrift, Bausteine', 'datenschutz.php' => 'Datenschutzerklärung', 'impressum.php' => 'Anbieter, Kontakt, Geltungsbereich', 'infrastruktur.php' => 'Wo wir laufen: Server und Speicher', 'upload.php' => 'Bilder hochladen und teilen', 'links.php' => 'Kurzlinks und QR-Codes', 'uebersetzer.php' => 'Texte übersetzen', 'live.php' => 'Der Livestream', 'ghostsearch.php' => 'Suchen mit der Maschine deiner Wahl', '1linkseite.php' => 'Tools, News und Ressourcen', 'linkcheck.php' => 'Links der Hubs prüfen', 'labels.php' => 'Abzeichen für Bluesky',
    'transparenz.php' => 'Dienste, Open Source und US-Anbieter', 'lizenzen.php' => 'Übernommenes mit Herkunft und Lizenz', 'community.php' => 'Profil, Freunde, Gruppen, Clubs, Events',
    'backup.php' => 'Daten als ZIP sichern', 'budget.php' => 'Monatsbudget und Sparziele', 'planer.php' => 'Cons, Reisen und Vorhaben planen',
];

/**
 * Adressen der eigenen Dienste (🐘 Sozial = Mastodon, 🎮 Panel = Pelican) aus ihrer OIDC-App (Einstellungen „mastodon_oidc_client“ /
 * „pelican_oidc_client“, siehe OIDC_SERVICE_APPS in inc/modules/oidc.php; gleiche Abfrage wie oa_app_by_client()): Startseite der App
 * oder Host ihrer einzigen https-Weiterleitung. Nur lesend (legt keine Tabellen an – läuft im Ausgabe-Handler), streng geprüft,
 * einmal je Aufruf; wirft nie. → ['social' => 'https://host/' | '', 'panel' => …]
 */
function sitenav_service_urls(bool $reset = false): array {
    static $cache = null;
    if ($reset) $cache = null;
    if ($cache !== null) return $cache;
    $cache = ['social' => '', 'panel' => '', 'docs' => '', 'pixel' => '', 'cloud' => '', 'darkroom' => '', 'chat' => '', 'gdocs' => ''];
    if (!function_exists('setting') || !function_exists('site_db')) return $cache;
    foreach (['social' => 'mastodon_oidc_client', 'panel' => 'pelican_oidc_client', 'docs' => 'docs_oidc_client', 'pixel' => 'pixelfed_oidc_client', 'cloud' => 'nextcloud_oidc_client', 'darkroom' => 'darkroom_oidc_client', 'chat' => 'matrix_oidc_client'] as $k => $key) {
        try {
            $cid = setting($key, '');
            if (!preg_match('/^gnc_[0-9a-f]{24}$/', $cid)) continue;
            $st = site_db()->prepare('SELECT homepage, redirects FROM oauth_apps WHERE client_id = ?');
            $st->execute([$cid]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            $st->closeCursor();
            if (!$a) continue;
            $url = trim((string)$a['homepage']);
            if (!preg_match('#^https://[a-z0-9.-]+/?$#', $url)) {
                $red = json_decode((string)$a['redirects'], true);
                $url = is_array($red) && count($red) === 1 && is_string($red[0]) && preg_match('#^https://([a-z0-9.-]+)(?:/|$)#', $red[0], $m) ? 'https://' . $m[1] . '/' : '';
            }
            // streng: nur https://<host>/ mit Kleinbuchstaben, Ziffern, Punkt, Bindestrich; kein Punkt am Rand, keine leeren Teile
            if (preg_match('#^https://([a-z0-9.-]+)/?$#', $url, $m) && preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $m[1])) $cache[$k] = 'https://' . $m[1] . '/';
        } catch (Throwable $e) { /* Datenbank oder Tabelle fehlt → kein Eintrag */ }
    }
    // GhostDocs (Collabora): keine eigene OIDC-App – „Office ist an“ meldet der Server (tools/nextcloud-oidc.php office), nur zusammen mit GhostCloud.
    // Einstieg: nach dem Umzug von GhostPad die frühere Adresse docs.<domain> (leitet in die GhostCloud weiter), sonst direkt die GhostCloud-Dateien.
    try {
        if ($cache['cloud'] !== '' && preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}/$#', (string)setting('ghostdocs_url', ''))) {
            $alt = (string)setting('docs_alt_host', '');
            $cache['gdocs'] = preg_match('/^docs\.([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $alt) ? 'https://' . $alt . '/' : $cache['cloud'] . 'apps/files/';
        }
    } catch (Throwable $e) { /* keine Einstellungen */ }
    return $cache;
}

/** Ziel eines Eintrags der Leiste für $u: '' = ausblenden (kein Recht oder Dienst nicht eingerichtet) */
function sitenav_target(string $href, ?string $perm, ?array $u): string {
    if ($perm !== null && !($u && in_array($perm, (array)($u['permissions'] ?? []), true))) return '';
    if ($href === '@social' || $href === '@panel' || $href === '@docs' || $href === '@gdocs' || $href === '@pixel' || $href === '@chat') return sitenav_service_urls()[substr($href, 1)];
    return $href;
}

/**
 * Leiste + „Mehr ▾“ als Daten (ohne HTML) – für sitenav_html() und die Tests. $u = angemeldete Person (current_user()) oder null.
 * → ['main' => [[key, href, icon, title, hide]], 'groups' => [Schlüssel => [Symbol, Überschrift, Beschreibung, Kacheln]], 'search' => […]]
 */
function sitenav_model(?array $u): array {
    require_once __DIR__ . '/pages.php';
    $main = []; $hideMap = $u ? SITENAV_HIDE : SITENAV_HIDE_GUEST;
    $hidden = $u ? [] : page_guest_hidden_hrefs();   // fest eingebaute Einträge folgen der Seitenverwaltung („members“ = für Gäste unsichtbar)
    foreach ($u ? SITENAV_MAIN_USER : SITENAV_MAIN_GUEST as [$href, $icon, $title, $perm]) {
        $t = sitenav_target($href, $perm, $u);
        if ($t !== '' && !page_href_hidden($href, $hidden)) $main[] = ['key' => $href, 'href' => $t, 'icon' => $icon, 'title' => $title, 'hide' => $hideMap[$href] ?? 0];
    }
    // Kandidaten für „Mehr ▾“: Seitenverwaltung (nur sichtbare; Rechte, Rollen und „nur Besitzerin“ prüft page_visible_in_index) + Steckbriefe (nicht in der Verwaltung)
    $cand = []; $known = [];
    try {
        foreach (site_db()->query('SELECT * FROM pages ORDER BY sort, title')->fetchAll() as $p) {
            $known[page_href($p)] = true;
            if (!page_visible_in_index($p, false)) continue;
            if (!$u && $p['kind'] === 'file' && isset(PAGE_REQUIRED_PERMISSION[$p['slug']])) continue;   // Gäste: nur Seiten mit 🔒, die jedes Mitglied öffnen darf (nicht 18+, Backup …)
            $href = page_href($p);
            if (in_array($href, SITENAV_NOT_IN_MORE, true) || isset($cand[$href])) continue;
            $cand[$href] = ['href' => $href, 'icon' => (string)(($p['icon'] ?? '') !== '' ? $p['icon'] : '📄'), 'title' => (string)$p['title'], 'desc' => (string)($p['description'] ?? ''),
                'lock' => !$u && ($p['access'] ?? '') !== 'public', 'private' => $p['kind'] === 'file' && in_array($p['slug'], PAGE_OWNER_ONLY, true), 'img' => $p['kind'] === 'file' ? null : gn_page_img_name($p)];
        }
    } catch (Throwable $e) { /* Seitenverwaltung nicht verfügbar */ }
    // noch nicht im Register (z. B. frische Installation vor dem ersten Index-Aufruf): öffentliche Standardseiten der Gruppen trotzdem zeigen;
    // ausgeblendete/geschützte Seiten aus der Verwaltung bleiben ausgeblendet
    foreach (SITENAV_GROUPS as [, , , $keys]) foreach ($keys as $k) {
        if (isset($known[$k]) || isset($cand[$k]) || !isset(PAGE_DEFAULTS[$k]) || PAGE_DEFAULTS[$k][4] !== 'public' || !is_file(APP_ROOT . '/' . $k)) continue;
        if ($k === 'live.php') { require_once __DIR__ . '/../modules/ghostlive.php'; if (!glive_installed()) continue; }   // 📺 nur mit eingerichtetem Dienst
        if ($k === 'labels.php') { require_once __DIR__ . '/../modules/ghostlabels.php'; if (!lbl_conf()) continue; }   // GhostLabels: nur eingerichtet
        $cand[$k] = ['href' => $k, 'icon' => PAGE_DEFAULTS[$k][1], 'title' => PAGE_DEFAULTS[$k][0], 'desc' => PAGE_DEFAULTS[$k][2], 'lock' => false, 'private' => false];
    }
    // 📝 GhostPad (CryptPad): nur mit Recht docs.access und eingerichtetem Dienst (Adresse aus der OIDC-App, sitenav_service_urls())
    if ($u && ($t = sitenav_target('@docs', 'docs.access', $u)) !== '') $cand['@docs'] = ['href' => $t, 'icon' => '📝', 'title' => 'GhostPad', 'desc' => 'Ende-zu-Ende-verschlüsselte Texte, Tabellen und Whiteboards (CryptPad)', 'lock' => false, 'private' => false];
    // GhostDocs (Collabora für GhostCloud): nur mit Recht cloud.access und wenn Office an ist
    if ($u && ($t = sitenav_target('@gdocs', 'cloud.access', $u)) !== '') $cand['@gdocs'] = ['href' => $t, 'icon' => '📝', 'title' => 'GhostDocs', 'desc' => 'Office-Dateien aus GhostCloud im Browser bearbeiten – der Server verarbeitet sie lesbar (Collabora)', 'lock' => false, 'private' => false];
    // 📸 Bilder (Pixelfed): nur mit Recht pixelfed.access und eingerichtetem Dienst (Adresse aus der OIDC-App „pixelfed“)
    if ($u && ($t = sitenav_target('@pixel', 'pixelfed.access', $u)) !== '') $cand['@pixel'] = ['href' => $t, 'icon' => '📸', 'title' => 'GhostPictures', 'desc' => 'Fotos teilen – jugendfrei, mit der GhostID (Pixelfed)', 'lock' => false, 'private' => false];
    // 🔞 Darkroom: nur, wenn das Tor diese Person jetzt einlassen würde (inc/modules/darkroom.php dr_link_url, auch Sperre hart/weich) – sonst nicht im HTML
    if ($u && (in_array('darkroom.access', (array)($u['permissions'] ?? []), true) || setting('darkroom_sperre', 'hart') === 'weich')) {
        require_once __DIR__ . '/../modules/darkroom.php';
        if (($t = dr_link_url($u)) !== '') $cand['@darkroom'] = ['href' => $t, 'icon' => '🔞', 'title' => 'GhostStrip', 'desc' => 'Geschützter Bereich nur für verifizierte Erwachsene', 'lock' => false, 'private' => false];
    }
    $cand += ['wiki.php' =>['href' => 'wiki.php', 'icon' => '📚', 'title' => 'Steckbriefe', 'desc' => '', 'lock' => false, 'private' => false]];
    // Einträge der Leiste stehen in „Mehr“ nur als Doppel (sichtbar, wenn sie bei Platzmangel aus der Leiste wandern)
    $dups = [];
    foreach ($main as $m) { unset($cand[$m['key']]); if ($m['hide']) $dups[$m['key']] = ['href' => $m['href'], 'icon' => $m['icon'], 'title' => $m['title'], 'desc' => '', 'lock' => false, 'private' => false, 'dup' => $m['hide']]; }
    $groups = []; $placed = [];
    foreach (SITENAV_GROUPS as $g => [, , , $keys]) foreach ($keys as $k) {
        if (isset($dups[$k])) { $groups[$g][] = $dups[$k] + ['key' => $k]; $placed[$k] = true; }
        elseif (isset($cand[$k]) && !$cand[$k]['private']) { $groups[$g][] = $cand[$k] + ['key' => $k, 'dup' => 0]; $placed[$k] = true; }
    }
    foreach ($dups as $k => $d) if (!isset($placed[$k])) $groups['other'][] = $d + ['key' => $k];
    foreach ($cand as $k => $c) if (!isset($placed[$k])) $groups[$c['private'] ? 'private' : 'other'][] = $c + ['key' => $k, 'dup' => 0];
    $out = [];
    foreach (['private' => SITENAV_GROUP_PRIVATE] + SITENAV_GROUPS + ['other' => SITENAV_GROUP_OTHER] as $g => $meta) {
        if (empty($groups[$g])) continue;
        $out[$g] = [$meta[0], $meta[1], $meta[2], array_map(fn($i) => $i + ['short' => SITENAV_SHORT[$i['key']] ?? ($i['desc'] !== '' ? mb_strimwidth($i['desc'], 0, 48, '…') : '')], $groups[$g])];
    }
    $search = [];
    foreach ($main as $m) $search[] = ['h' => $m['href'], 'i' => $m['icon'], 't' => $m['title'], 'd' => SITENAV_SHORT[$m['key']] ?? ''] + sitenav_search_img($m);
    foreach ($out as [, , , $items]) foreach ($items as $i) if (!$i['dup']) $search[] = ['h' => $i['href'], 'i' => $i['icon'], 't' => $i['title'], 'd' => $i['desc'] !== '' ? $i['desc'] : $i['short']] + sitenav_search_img($i);
    if ($u) $search[] = ['h' => 'admin.php', 'i' => '🏠', 't' => 'Zentrale', 'd' => 'Dein Konto, Sicherheit und Verwaltung', 'm' => gn_img_url('zentrale')];
    return ['main' => $main, 'groups' => $out, 'search' => $search];
}

/** Bild eines Suchtreffers: 'w' = Wolfskopf, 'm' = Bildadresse; ohne beides zeigt die Suche das gewählte Emoji */
function sitenav_search_img(array $i): array {
    $key = (string)$i['key'];
    if (gn_is_wolf($key)) return ['w' => 1];
    $n = $i['img'] ?? gn_img_key($key) ?? (in_array($i['icon'], ['', '📄'], true) ? 'seite' : null);
    return $n !== null ? ['m' => gn_img_url($n)] : [];
}
/** Symbol eines Menüeintrags (Leiste und Kacheln) */
function sitenav_icon(array $m, int $px): string {
    return isset($m['img']) ? gn_img($m['img'], $px) : gn_icon_html($m['icon'], $m['key'], $px);
}

function sitenav_start(): void {
    if (PHP_SAPI === 'cli' || isset($GLOBALS['__sitenav'])) return;
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'index.php') { $GLOBALS['__sitenav'] = true; ob_start(fn($b) => (function () { foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return false; return true; })() ? a11y_fix($b) : $b); return; }
    if ($script === '' || in_array($script, SITENAV_SKIP, true)) return;
    foreach (['api', 'dl', 'thumb', 'download', 'export', 'raw', 'json'] as $k) if (isset($_GET[$k])) return;
    $GLOBALS['__sitenav'] = true;
    ob_start('sitenav_inject');
}

/**
 * 8.1 Barrierefreiheit (WCAG 2.2 AA) für alle Seiten, zentral über die Ausgabe:
 * Hauptbereich (role=main) + „Zum Inhalt springen“, Feldnamen für Felder, die nur einen Platzhalter haben,
 * sichtbarer Tastatur-Fokus, weniger Bewegung bei „reduzierte Bewegung“, Mindestgröße für Antippen.
 */
function a11y_fix(string $buf): string {
    $b = stripos($buf, '<body');
    if ($b === false) return $buf;
    $head = substr($buf, 0, $b); $body = substr($buf, $b);
    // 9.4 Design-System: Tokens (CSS-Variablen --gn-*) und gemeinsame Bausteine (gn-*) auf jeder Seite, vor hig.css und vor „Warm“
    if (strpos($head, 'assets/css/tokens.css') === false && ($hp = strripos($head, '</head>')) !== false) {
        $dv = static fn(string $f) => (int)(@filemtime(APP_ROOT . '/' . $f) ?: 1);
        $head = substr($head, 0, $hp) . '<link rel="stylesheet" href="assets/css/tokens.css?v=' . $dv('assets/css/tokens.css') . '"><link rel="stylesheet" href="assets/css/components.css?v=' . $dv('assets/css/components.css') . '">' . substr($head, $hp);
    }
    // Bedien-Zeichen (inc/core/uiicons.php): Größe, Zeichen vor Meldungen und die Hilfe für Skripte – vor allen Seiten-Skripten
    if (strpos($head, 'assets/js/ui-icons.js') === false && ($hp = strripos($head, '</head>')) !== false) {
        $head = substr($head, 0, $hp) . '<link rel="stylesheet" href="assets/css/ui.css"><script src="assets/js/ui-icons.js"></script>' . substr($head, $hp);
    }
    // Optionales Thema „Warm“: Auswahl vor dem ersten Zeichnen anwenden (localStorage „gnSiteTheme“) + Styles. Standard bleibt der dunkle GhostNode-Look.
    if (strpos($head, 'theme-warm.css') === false && ($hp = strripos($head, '</head>')) !== false) {
        $tv = (int)(@filemtime(APP_ROOT . '/assets/css/theme-warm.css') ?: 1);
        $head = substr($head, 0, $hp) . '<script>try{if(localStorage.getItem("gnSiteTheme")==="warm")document.documentElement.setAttribute("data-site-theme","warm")}catch(e){}</script>'
            . '<link rel="stylesheet" href="assets/css/theme-warm.css?v=' . $tv . '">' . substr($head, $hp);
    }
    // Gemeinsame Klickflächen der öffentlichen Einstiegsseiten.
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($page, ['index.php', 'downloads.php', 'changelog.php', 'Roadmap.php', 'market.php',
        'events.php', 'calendar.php', 'wiki.php', 'hilfe.php', 'status.php', 'transparenz.php', 'lizenzen.php',
        'regeln.php', 'furhub.php', 'gamehub.php', 'search.php', 'pcbau.php'], true) && ($hp = strripos($head, '</head>')) !== false) {
        $head = substr($head, 0, $hp) . '<link rel="stylesheet" href="assets/css/public-targets.css">' . substr($head, $hp);
    }
    // Seitenbilder in Überschriften (inc/core/pageicons.php): h1 = Bild der Seite, auf Einstellungs-Seiten auch die Kartentitel
    $body = sitenav_heads($body, $page);
    // Hauptbereich
    $target = '';
    if (preg_match('/<main\b[^>]*\bid="([^"]+)"/i', $body, $m)) $target = $m[1];
    elseif (preg_match('/<main\b(?![^>]*\bid=)/i', $body)) { $body = preg_replace('/<main\b(?![^>]*\bid=)/i', '<main id="main"', $body, 1); $target = 'main'; }
    elseif (!preg_match('/role="main"/', $body) && preg_match('/<div class="((?:wrapper|[a-z0-9]+-wrap)\b[^"]*)"(?![^>]*\b(id|role)=)/', $body)) { $body = preg_replace('/<div class="((?:wrapper|[a-z0-9]+-wrap)\b[^"]*)"(?![^>]*\b(id|role)=)/', '<div class="$1" id="main" role="main"', $body, 1); $target = 'main'; }
    elseif (preg_match('/<[a-z]+\b[^>]*role="main"[^>]*\bid="([^"]+)"/i', $body, $m) || preg_match('/<[a-z]+\b[^>]*\bid="([^"]+)"[^>]*role="main"/i', $body, $m)) $target = $m[1];
    // Felder nur mit Platzhalter → aria-label (ohne id kann es kein <label for> geben)
    $body = preg_replace_callback('/<(input|textarea)\b(?![^>]*\b(aria-label|aria-labelledby|id)=)([^>]*?)\bplaceholder="([^"]+)"/i', fn($m) => '<' . $m[1] . ' aria-label="' . trim($m[4], ' ….') . '"' . $m[3] . 'placeholder="' . $m[4] . '"', $body);
    $end = strpos($body, '>');
    $skip = $target !== '' && strpos($body, 'class="gn-skip"') === false ? '<a class="gn-skip" href="#' . htmlspecialchars($target, ENT_QUOTES) . '">Zum Inhalt springen</a>' : '';
    $css = '<style id="gn-a11y">.gn-skip{position:absolute;left:8px;top:-60px;z-index:10000;background:#f3c262;color:#040609!important;padding:8px 14px;font-weight:700;text-decoration:none;border-radius:4px}.gn-skip:focus{top:8px}'
        . ':focus-visible{outline:2px solid #f3c262!important;outline-offset:2px}[id=main]:focus{outline:none}'
        . '@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important;scroll-behavior:auto!important}}'
        . '@media (pointer:coarse){button,.btn,select,input[type=checkbox],input[type=radio]{min-height:24px;min-width:24px}}</style>';
    $out = $head . substr($body, 0, $end + 1) . $skip . $css . substr($body, $end + 1);
    // eigene CSS/JS-Dateien mit Änderungszeit versehen (?v=…), damit Browser nach einem Update nie alte Styles/Skripte aus dem Cache nehmen
    $out = (string)preg_replace_callback('#\b(href|src)="(assets/[A-Za-z0-9_./-]+\.(?:css|js))"#', static function ($m) {
        $t = (int)@filemtime(APP_ROOT . '/' . $m[2]);
        return $t ? $m[1] . '="' . $m[2] . '?v=' . $t . '"' : $m[0];
    }, $out);
    // Mauerwerk-Raster + volle Breite auf allen Seiten (nach den Seiten-Styles, damit die Regeln greifen)
    if (strpos($out, 'assets/js/masonry.js') === false) {
        $v = static fn(string $f) => (int)(@filemtime(APP_ROOT . '/' . $f) ?: 1);
        $tags = '<link rel="stylesheet" href="assets/css/hig.css?v=' . $v('assets/css/hig.css') . '"><link rel="stylesheet" href="assets/css/masonry.css?v=' . $v('assets/css/masonry.css') . '"><script src="assets/js/masonry.js?v=' . $v('assets/js/masonry.js') . '" defer></script>'
            . '<script src="assets/js/site-theme.js?v=' . $v('assets/js/site-theme.js') . '" defer></script>';
        $bp = strripos($out, '</body>');
        $out = $bp === false ? $out . $tags : substr($out, 0, $bp) . $tags . substr($out, $bp);
    }
    if (function_exists('support_inject')) $out = support_inject($out, basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));   // ☕ Tip Us + Hoster-Fußzeile (inc/core/support.php)
    return $out;
}

/** Seiten, deren erste h1 ihr Bild bekommt (nicht: Seiten, die das selbst tun, oder deren h1 ein Inhalt ist) und Seiten, deren Kartentitel Bilder bekommen */
const SITENAV_NO_H1 = ['page.php', 'admin.php', 'community.php', 'me.php', 'planer.php', 'ghostmovie.php', 'u.php', 'event.php', 'oauth.php'];
const SITENAV_CARD_HEADS = ['admin.php', 'me.php', 'dashboard.php'];
function sitenav_heads(string $body, string $page): string {
    $h1 = in_array($page, SITENAV_NO_H1, true) ? '' : (string)gn_img_key($page);
    // Ansichten mit eigenem Kopf setzen ihr Bild selbst
    if (strpos($body, 'class="ns-body"') !== false) $h1 = '';
    $cards = in_array($page, SITENAV_CARD_HEADS, true);
    return $h1 === '' && !$cards ? $body : gn_heads($body, $h1, $cards);
}

/** Wartungsmodus: Verweise auf andere Seiten der Webseite werden zu reinem Text – nur Pflichtseiten, Anker, fremde Adressen und Dateien bleiben */
function sitenav_nur_pflicht_links(string $buf): string {
    return preg_replace_callback('#<a\b[^>]*?\shref="([^"]*)"[^>]*>(.*?)</a>#is', static function (array $m): string {
        $h = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        if ($h === '' || $h[0] === '#' || str_starts_with($h, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $h)) return $m[0];
        $pfad = (string)strtok($h, '?#');
        if (!str_ends_with($pfad, '.php') && !str_ends_with($pfad, '/') && $pfad !== '.') return $m[0];
        return in_array(basename($pfad), PAGE_ALWAYS_PUBLIC, true) ? $m[0] : '<span>' . $m[2] . '</span>';
    }, $buf) ?? $buf;
}

function sitenav_inject(string $buf): string {
    try {
        foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return $buf;
        $pos = stripos($buf, '<body');
        if ($pos !== false && !empty($GLOBALS['__gn_wartung_pflicht'])) return sitenav_nur_pflicht_links(a11y_fix($buf));   // Wartung: Pflichtseite ohne Menü
        if ($pos === false || strpos($buf, 'data-no-sitenav') !== false || strpos($buf, 'class="gn-nav"') !== false) return $buf;
        $end = strpos($buf, '>', $pos);
        if ($end === false) return $buf;
        $buf = substr($buf, 0, $end + 1) . sitenav_html() . substr($buf, $end + 1);
        if (function_exists('site_i18n_tags') && stripos($buf, 'site-i18n.js') === false && ($bp = strripos($buf, '</body>')) !== false) $buf = substr($buf, 0, $bp) . site_i18n_tags() . substr($buf, $bp);   // 8.1: Sprachwahl auf allen Seiten
        try { return a11y_fix($buf); } catch (Throwable $e) { return $buf; }
    } catch (Throwable $e) {
        error_log('sitenav: ' . $e->getMessage());
        return $buf;
    }
}

/**
 * Umschalter „Seiten-Thema“: GhostNode (dunkel, Standard) / Warm (hell). Bedienung und Speichern in assets/js/site-theme.js
 * (Browser: localStorage; angemeldet zusätzlich im Konto über me.php, Aktion „sitetheme“). Auch auf der Startseite (eigenes Menü) verwendet.
 */
function sitenav_theme_switch(bool $save): string {
    return '<div class="gn-theme" role="group" aria-label="Seiten-Thema"' . ($save ? ' data-save="1"' : '') . '>'
        . '<button type="button" data-t="ghostnode" aria-pressed="true" title="GhostNode (dunkel)"><span class="gi" aria-hidden="true">' . gn_ui('mond') . '</span><span class="gt">GhostNode</span></button>'
        . '<button type="button" data-t="warm" aria-pressed="false" title="Warm (hell)"><span class="gi" aria-hidden="true">' . gn_ui('sonne') . '</span><span class="gt">Warm</span></button></div>';
}

function sitenav_html(): string {
    require_once __DIR__ . '/pages.php';
    $here = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    // im Ausgabe-Handler keine neue Sitzung starten (Header sind dann schon unterwegs)
    $u = function_exists('current_user') && session_status() === PHP_SESSION_ACTIVE ? current_user() : null;
    $model = sitenav_model($u);
    $search = $model['search'];

    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $ext = fn(string $href) => strpos($href, 'https://') === 0;   // eigene Dienste (Sozial, Panel) öffnen im selben Tab, aber ohne Referrer
    $o = '<nav class="gn-nav" aria-label="Hauptmenü"><a class="gn-brand" href="index.php"><span>◈</span> GHOST<b>NODE</b></a>'
        . '<button type="button" class="gn-burger" aria-label="Menü" aria-expanded="false">' . gn_ui('menue') . '</button><div class="gn-menu">';
    foreach ($model['main'] as $m) $o .= '<a href="' . $h($m['href']) . '"' . ($m['hide'] ? ' data-h="' . $m['hide'] . '"' : '') . ($ext($m['href']) ? ' rel="noreferrer"' : '')
        . ($here === $m['href'] ? ' class="on" aria-current="page"' : '') . '>' . sitenav_icon($m, 18) . ' ' . $h($m['title']) . '</a>';
    {
        // Kachel-Popup mit allen weiteren Seiten, gruppiert (Filter, Esc schließt); im Burger-Menü dieselben Gruppen
        $o .= '<div class="gn-more"><button type="button" aria-expanded="false" aria-haspopup="dialog">Mehr ▾</button><div class="gn-drop" role="dialog" aria-label="Weitere Seiten">'
            . '<div class="gn-drop-h"><b>◈ Alle Seiten</b><input type="search" class="gn-drop-q" placeholder="Filtern …" aria-label="Seiten filtern" autocomplete="off"><button type="button" class="gn-drop-x" aria-label="Schließen">✕</button></div>';
        foreach ($model['groups'] as $g => [$gi, $gt, $gd, $items]) {
            $o .= '<section class="gn-grp gn-grp-' . $h($g) . '" aria-labelledby="gn-grp-' . $h($g) . '"><div class="gn-grp-h"><h2 id="gn-grp-' . $h($g) . '"><span aria-hidden="true">' . gn_icon_html($gi, 'grp:' . $g, 22) . '</span> ' . $h($gt) . '</h2><span>' . $h($gd) . '</span></div><div class="gn-tiles">';
            foreach ($items as $m) {
                // Menüpunkte, die bei schmalen Fenstern aus der Leiste wandern, stehen dann hier (sonst ausgeblendet: gn-dup)
                $o .= '<a class="gn-tile' . ($m['dup'] ? ' gn-dup' : '') . ($here === $m['href'] ? ' on' : '') . '"' . ($m['dup'] ? ' data-h="' . (int)$m['dup'] . '"' : '') . ' href="' . $h($m['href']) . '"'
                    . ($ext($m['href']) ? ' rel="noreferrer"' : '') . ($m['desc'] !== '' ? ' title="' . $h($m['desc']) . '"' : '') . ' data-q="' . $h(mb_strtolower($m['title'] . ' ' . $m['short'] . ' ' . $m['desc'] . ' ' . $gt)) . '">'
                    . '<span class="gi" aria-hidden="true">' . sitenav_icon($m, 28) . '</span><span class="gt">' . $h($m['title']) . ($m['lock'] ? ' <i title="Nur nach Anmeldung">' . gn_ui('schloss') . '</i>' : '') . '</span>'
                    . ($m['short'] !== '' ? '<small>' . $h($m['short']) . '</small>' : '') . '</a>';
            }
            $o .= '</div></section>';
        }
        $o .= '<div class="gn-tiles-none" hidden>Keine Seite gefunden.</div></div></div>';
    }
    $o .= '<div class="gn-search"><input type="search" placeholder="Suchen … ( / )" aria-label="Seiten suchen" autocomplete="off"><div class="gn-res" hidden></div></div>';
    $o .= sitenav_theme_switch($u !== null);
    if ($u) { try { require_once APP_ROOT . '/inc/modules/me.php'; $o = me_style((int)$u['id']) . me_site_theme_sync((int)$u['id']) . $o; } catch (Throwable $e) { /* ohne Darstellung */ } }   // 6.6: Darstellung je Konto
    if ($u) {   // 📬 Postfach: für Mitglieder immer da, Zähler nur bei ungelesenen Mails (9.6)
        $pf = 0;
        try { require_once APP_ROOT . '/inc/modules/inbox.php'; $pf = inbox_unread((int)$u['id']); } catch (Throwable $e) { /* ohne Zähler */ }
        $o .= '<a class="gn-mail' . ($here === 'postfach.php' ? ' on' : '') . '" href="postfach.php" title="Postfach" aria-label="' . ($pf > 0 ? 'Postfach: ' . $pf . ' ungelesen' : 'Postfach') . '"' . ($here === 'postfach.php' ? ' aria-current="page"' : '') . '>' . gn_img('postfach', 20, '', '', false)
            . ($pf > 0 ? '<b>' . ($pf > 99 ? '99+' : $pf) . '</b>' : '') . '</a>';
    }
    // EIN hervorgehobenes Element rechts: angemeldet die 🏠 Zentrale (admin.php = Konto, Sicherheit, Verwaltung je nach Recht), sonst „Anmelden“
    // 9.6: mit eigenem Profilbild (inc/modules/avatar.php) statt 🏠 – fehlt das Modul, bleibt das Symbol
    $zav = gn_img('zentrale', 22, '', 'gn-av', false);
    if ($u) { try { require_once APP_ROOT . '/inc/modules/avatar.php'; $zav = user_avatar_img((int)$u['id'], 22, 'gn-av', ''); } catch (Throwable $e) { $zav = gn_img('zentrale', 22, '', 'gn-av', false); } }
    $o .= $u ? '<a class="gn-user' . ($here === 'admin.php' ? ' on' : '') . '" href="admin.php" title="Zentrale · ' . $h(function_exists('user_label') ? user_label($u) : ($u['username'] ?? '')) . ' (' . $h(function_exists('user_rank') ? user_rank($u)['label'] : ($u['role_name'] ?? '')) . ')"'
                . ($here === 'admin.php' ? ' aria-current="page"' : '') . '>' . $zav . 'Zentrale</a>'
             : '<a class="gn-user" href="admin.php?next=' . $h(urlencode($here)) . '">Anmelden</a>';
    $o .= '</div></nav><div class="gn-spacer"></div>';
    // 6.6: installierbare Web-App (PWA) – Manifest + Service Worker (nur https, nur Offline-Hinweis, nichts Persönliches im Zwischenspeicher)
    $o .= '<link rel="manifest" href="manifest.webmanifest"><meta name="theme-color" content="#040609"><script>if(location.protocol==="https:"&&"serviceWorker" in navigator)navigator.serviceWorker.register("sw.js").catch(function(){});</script>';
    $items = json_encode($search, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    // Stile VOR dem Menü: sonst zeigt der Browser das geschlossene „Mehr“-Fenster kurz an und lädt alle seine Bilder (lazy greift dann nicht)
    $css = <<<'CSS'
<style>
.gn-nav{position:fixed;top:0;left:0;right:0;z-index:60;display:flex;align-items:center;gap:14px;padding:8px 18px;background:rgba(4,6,9,.88);backdrop-filter:blur(10px);border-bottom:1px solid rgba(56,213,230,.25);font-family:inherit;box-sizing:border-box}
.gn-spacer{height:52px;flex:none;width:100%}
.gn-brand{text-decoration:none;color:#e2e8f0;font-weight:800;letter-spacing:3px;font-size:.95rem;white-space:nowrap}.gn-brand span{color:#38d5e6}.gn-brand b{color:#f3c262}
.gn-menu{display:flex;align-items:center;gap:4px;flex:1;min-width:0}
.gn-menu>a,.gn-more>button{color:#94a3b8;text-decoration:none;font-size:.78rem;letter-spacing:1px;padding:7px 10px;border:1px solid transparent;background:none;cursor:pointer;font-family:inherit;white-space:nowrap}
.gn-menu>a:hover,.gn-more>button:hover,.gn-menu>a.on{color:#38d5e6;border-color:rgba(56,213,230,.35)}
.gn-more{position:relative}
.gn-drop{display:none;position:fixed;top:62px;left:50%;transform:translateX(-50%);width:min(1180px,calc(100vw - 32px));max-height:calc(100vh - 84px);overflow:auto;background:rgba(6,9,13,.98);border:1px solid rgba(56,213,230,.35);border-radius:10px;padding:14px;z-index:61;box-shadow:0 0 0 100vmax rgba(0,0,0,.55),0 20px 60px rgba(0,0,0,.6);box-sizing:border-box}
.gn-more.open .gn-drop{display:block;animation:gnPop .14s ease-out}@keyframes gnPop{from{opacity:0;transform:translate(-50%,-6px)}to{opacity:1;transform:translate(-50%,0)}}
.gn-drop-h{display:flex;align-items:center;gap:10px;margin-bottom:12px}.gn-drop-h b{color:#38d5e6;letter-spacing:2px;font-size:.8rem;white-space:nowrap}
.gn-drop-q{flex:1;min-width:0;padding:7px 10px;font-size:.85rem;background:rgba(255,255,255,.04);border:1px solid rgba(56,213,230,.25);color:#e2e8f0;border-radius:6px}
.gn-drop-x{background:none;border:1px solid rgba(56,213,230,.25);color:#94a3b8;border-radius:6px;padding:5px 10px;cursor:pointer;font-family:inherit}.gn-drop-x:hover{color:#38d5e6;border-color:#38d5e6}
.gn-grp{margin:0 0 16px}.gn-grp[hidden]{display:none}.gn-grp-h{display:flex;flex-wrap:wrap;align-items:baseline;gap:4px 10px;margin:0 2px 8px;padding-bottom:5px;border-bottom:1px solid rgba(56,213,230,.15)}.gn-grp-h h2{margin:0;font-size:.82rem;font-weight:700;letter-spacing:1px;color:#38d5e6}.gn-grp-h>span{color:#94a3b8;font-size:.75rem}.gn-grp-private .gn-grp-h h2{color:#f3c262}
.gn-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px}
.gn-tile{display:grid;grid-template-columns:auto minmax(0,1fr);align-items:center;align-content:center;text-align:left;gap:2px 12px;padding:10px 12px;border:1px solid rgba(56,213,230,.16);border-radius:10px;background:linear-gradient(160deg,rgba(56,213,230,.06),rgba(255,255,255,.015));color:#e2e8f0;text-decoration:none;transition:transform .12s,border-color .12s,background .12s;min-height:58px;box-sizing:border-box}
.gn-tile:hover,.gn-tile:focus-visible{transform:translateY(-2px);border-color:rgba(56,213,230,.6);background:linear-gradient(160deg,rgba(56,213,230,.14),rgba(255,255,255,.03))}
.gn-tile.on{border-color:#f3c262;background:linear-gradient(160deg,rgba(243,194,98,.14),rgba(255,255,255,.02))}
.gn-nav .gn-tile{display:grid}   /* hig.css setzt .gn-nav a auf inline-flex */
.gn-tile .gi{grid-row:1 / span 2;font-size:1.5rem;line-height:1;width:1.6em;text-align:center}.gn-tile .gt{font-weight:700;font-size:.86rem}.gn-tile .gt i{font-style:normal;font-size:.75rem}
.gn-tile small{grid-column:2;color:#94a3b8;font-size:.75rem;line-height:1.3}
.gn-tiles-none{color:#94a3b8;text-align:center;padding:18px;font-size:.85rem}
.gn-web{display:flex;flex-wrap:wrap;gap:4px;align-items:center;padding:7px 10px;font-size:.75rem;color:#8b9bab;border-top:1px solid rgba(56,213,230,.15)}.gn-web a{display:inline-block!important;padding:2px 8px!important;border:1px solid rgba(56,213,230,.25);border-radius:4px}.gn-search{position:relative;margin-left:auto}.gn-search input{width:200px;padding:6px 10px;font-size:.8rem;background:rgba(255,255,255,.04);border:1px solid rgba(56,213,230,.25);color:#e2e8f0}
.gn-res{position:absolute;right:0;top:110%;width:320px;max-height:60vh;overflow:auto;background:rgba(6,9,13,.97);border:1px solid rgba(56,213,230,.35);z-index:61}
.gn-res a{display:block;padding:8px 10px;color:#e2e8f0;text-decoration:none;font-size:.85rem}.gn-res a small{display:block;color:#94a3b8;font-size:.72rem}.gn-res a.sel,.gn-res a:hover{background:rgba(56,213,230,.12)}
.gn-menu>a .gn-wolf,.gn-menu>a img.gn-pi,.gn-user img.gn-pi,.gn-res img{margin-right:5px}
.gn-user{color:#f3c262!important;border-color:rgba(243,194,98,.35)!important}.gn-user .gn-av{width:22px;height:22px;border-radius:50%;margin-right:6px;vertical-align:middle;flex:none;object-fit:cover;background:#0b121b;border:1px solid rgba(243,194,98,.45)}
.gn-mail{display:inline-flex;align-items:center;gap:4px;min-height:28px;padding:4px 8px;color:#e2e8f0;text-decoration:none;font-size:.85rem;border:1px solid rgba(56,213,230,.35);border-radius:6px;flex:none}.gn-mail b{background:#38d5e6;color:#04121a;border-radius:9px;padding:0 6px;font-size:.75rem;line-height:1.4}.gn-mail:hover,.gn-mail.on{border-color:#38d5e6}
.gn-nav .gn-burger{display:none;margin-left:auto;background:none;border:1px solid rgba(56,213,230,.35);color:#e2e8f0;font-size:1.1rem;padding:4px 10px;cursor:pointer}
.gn-tile.gn-dup{display:none}.gn-tile[hidden]{display:none!important}
/* Platzmangel (nur Breiten > 900 px): ein Skript misst, ob Menü + Suche + Thema + Sprache + Konto in die Leiste passen, und wechselt stufenweise
   (1) kompakte Bedienelemente → (2) Menüpunkte nach und nach in „Mehr ▾“ (data-h, höher = früher) → (3) noch kompakter. Nichts darf abgeschnitten werden. */
.gn-menu>a.gn-hid{display:none}.gn-nav .gn-tile.gn-dup.gn-show{display:grid}
.gn-nav.gn-c1 .gn-theme .gi{display:inline;margin:0}.gn-nav.gn-c1 .gn-theme .gt{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.gn-nav.gn-c1 .gn-theme button{padding:4px 9px;position:relative}.gn-nav.gn-c1 .gn-menu{gap:2px}.gn-nav.gn-c1 .gn-menu>a,.gn-nav.gn-c1 .gn-more>button{padding:7px 6px;letter-spacing:0}
.gn-nav.gn-c1 .gn-search input{width:134px!important}.gn-nav.gn-c2 .gn-search input{width:92px!important}.gn-nav.gn-c2 .gn-user{max-width:110px}.gn-nav.gn-c2 .gn-brand{letter-spacing:1px}
.gn-user{max-width:190px;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.auth-corner,.nav-back[href="dashboard.php"],.nav-back[href="index.php"]{display:none!important}
@media(max-width:900px){.gn-nav .gn-burger{display:inline-flex}.gn-menu{display:none;position:fixed;top:50px;left:0;right:0;flex-direction:column;align-items:stretch;background:rgba(4,6,9,.97);border-bottom:1px solid rgba(56,213,230,.25);padding:10px 16px;max-height:calc(100vh - 50px);overflow:auto}
.gn-nav.open .gn-menu{display:flex}.gn-menu>a,.gn-more>button{padding:11px 8px;text-align:left}.gn-drop{position:static;display:block;transform:none;width:auto;border:none;background:none;padding:4px 0;min-width:0;max-height:none;box-shadow:none;animation:none!important}.gn-nav .gn-more>button{display:none}.gn-drop-h{display:none}.gn-grp{margin:10px 0 6px}.gn-grp-h{margin:0 0 6px}.gn-tiles{grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}.gn-tile{min-height:44px;padding:8px 10px}.gn-tile .gi{font-size:1.4rem}.gn-tile small{display:none}
.gn-search{margin:6px 0}.gn-search input{width:100%;box-sizing:border-box}.gn-res{position:static;width:auto}}
</style>
CSS;
    return $css . $o . str_replace('__ITEMS__', (string)$items, <<<'JS'
<script>
(() => {
    const nav = document.querySelector('.gn-nav'); if (!nav) return;
    const ITEMS = __ITEMS__;
    const b = nav.querySelector('.gn-burger'), more = nav.querySelector('.gn-more'), inp = nav.querySelector('.gn-search input'), res = nav.querySelector('.gn-res');
    b.addEventListener('click', () => { const o = nav.classList.toggle('open'); b.setAttribute('aria-expanded', o); });
    let syncGroups = () => {};
    if (more) {
        const mb = more.querySelector('button'), drop = more.querySelector('.gn-drop'), fq = more.querySelector('.gn-drop-q'), tiles = [...more.querySelectorAll('.gn-tile')], none = more.querySelector('.gn-tiles-none');
        // sichtbar = passt zum Filter und ist kein ausgeblendetes Doppel der Leiste; leere Gruppen samt Überschrift ausblenden
        const shown = t => !t.hidden && (!t.classList.contains('gn-dup') || t.classList.contains('gn-show'));
        syncGroups = () => { more.querySelectorAll('.gn-grp').forEach(g => { g.hidden = ![...g.querySelectorAll('.gn-tile')].some(shown); }); none.hidden = tiles.some(shown); };
        const close = () => { more.classList.remove('open'); mb.setAttribute('aria-expanded', 'false'); };
        const filter = () => { const q = fq.value.trim().toLowerCase(); tiles.forEach(t => { t.hidden = !(!q || t.dataset.q.includes(q)); }); syncGroups(); };
        mb.addEventListener('click', e => { e.stopPropagation(); const o = more.classList.toggle('open'); mb.setAttribute('aria-expanded', o); if (o && matchMedia('(min-width:901px)').matches) { fq.value = ''; filter(); setTimeout(() => fq.focus(), 30); } });
        drop.addEventListener('click', e => e.stopPropagation());
        more.querySelector('.gn-drop-x').addEventListener('click', () => { close(); mb.focus(); });
        fq.addEventListener('input', filter);
        fq.addEventListener('keydown', e => { if (e.key === 'Enter') { const t = tiles.find(shown); if (t) location.href = t.getAttribute('href'); } });
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && more.classList.contains('open')) { close(); mb.focus(); } });
        document.addEventListener('click', close);
    }
    // Platzmangel: Menü stufenweise einkürzen (nur > 900 px; darunter übernimmt das Burger-Menü)
    const menu = nav.querySelector('.gn-menu'), hideable = [...menu.querySelectorAll(':scope > a[data-h]')].sort((x, y) => y.dataset.h - x.dataset.h), dups = [...nav.querySelectorAll('.gn-tile.gn-dup')];
    const over = () => menu.scrollWidth > menu.clientWidth + 1 || nav.scrollWidth > nav.clientWidth + 1;
    if (inp) inp.dataset.ph = inp.placeholder;
    const fit = () => {
        hideable.forEach(a => a.classList.remove('gn-hid')); dups.forEach(t => t.classList.remove('gn-show')); nav.classList.remove('gn-c1', 'gn-c2');
        if (innerWidth <= 900 || !over()) { syncGroups(); return; }
        nav.classList.add('gn-c1');
        for (const a of hideable) { if (!over()) break; a.classList.add('gn-hid'); }
        if (over()) nav.classList.add('gn-c2');
        if (inp) inp.placeholder = nav.classList.contains('gn-c2') ? 'Suchen …' : (inp.dataset.ph || inp.placeholder);
        dups.forEach(t => t.classList.toggle('gn-show', !!menu.querySelector(':scope > a.gn-hid[data-h="' + t.dataset.h + '"]')));
        syncGroups();
    };
    document.documentElement.classList.add('gn-js');
    let fitT = 0; const refit = () => { cancelAnimationFrame(fitT); fitT = requestAnimationFrame(fit); };
    addEventListener('resize', refit); addEventListener('load', refit); if (document.fonts && document.fonts.ready) document.fonts.ready.then(refit);
    new MutationObserver(refit).observe(menu, { childList: true });   // Sprachwahl u. a. kommen nachträglich ins Menü
    if ('ResizeObserver' in window) new ResizeObserver(refit).observe(nav);
    fit();
    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    let sel = 0, hits = [];
    const WEB = [['Google', 'https://www.google.com/search?q='], ['DuckDuckGo', 'https://duckduckgo.com/?q='], ['Ecosia', 'https://www.ecosia.org/search?q='], ['Bing', 'https://www.bing.com/search?q=']];
    // Dashboard: die Kacheln & Links der Seite gehören mit zur Suche (lokale Suche, früher eigenes Suchfeld)
    const local = () => [...document.querySelectorAll('.tile[data-search-text], .sub-item[data-search-text]')].map(a => ({ h: a.getAttribute('href') || '#', i: a.classList.contains('tile') ? '' : '', m: a.querySelector('.tile-icon img.gn-pi')?.getAttribute('src'), w: a.querySelector('.tile-icon img.gn-wolf') ? 1 : 0, t: (a.querySelector('.tile-title, b, span') || a).textContent.trim().slice(0, 60), d: a.classList.contains('tile') ? 'Dashboard' : 'Link', q: a.dataset.searchText || '' }));
    const draw = () => { const q = inp.value.trim().toLowerCase(); if (!q) { res.hidden = true; return; }
        const seen = new Set(); hits = [...ITEMS.filter(i => (i.t + ' ' + i.d).toLowerCase().includes(q)), ...local().filter(i => q.split(/\s+/).every(w => (i.q + ' ' + i.t).toLowerCase().includes(w)))].filter(i => !seen.has(i.h) && seen.add(i.h)).slice(0, 14); sel = 0;
        res.innerHTML = (hits.length ? hits.map((i, n) => '<a href="' + esc(i.h) + '"' + (n === sel ? ' class="sel"' : '') + '>' + (i.w ? '<img class="gn-wolf" src="assets/img/brand/wolf-64.png" width="18" height="18" alt="" style="vertical-align:middle">' : i.m ? '<img class="gn-pi" src="' + esc(i.m) + '" width="18" height="18" alt="">' : window.gnSym ? gnSym(i.i) : '') + ' ' + esc(i.t) + (i.d ? '<small>' + esc(i.d) + '</small>' : '') + '</a>').join('') : '')
            + '<a href="search.php?q=' + encodeURIComponent(inp.value.trim()) + '">Alles durchsuchen: „' + esc(inp.value.trim()) + '“<small>Changelog, Termine, Plugins, Seiten</small></a>'
            + '<div class="gn-web">Im Web: ' + WEB.map(([n, u]) => '<a href="' + u + encodeURIComponent(inp.value.trim()) + '" target="_blank" rel="noopener">' + n + '</a>').join('') + '</div>';
        res.hidden = false; };
    inp.addEventListener('input', draw);
    inp.addEventListener('keydown', e => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); if (!hits.length) return; sel = (sel + (e.key === 'ArrowDown' ? 1 : hits.length - 1)) % hits.length; res.querySelectorAll('a').forEach((a, n) => a.classList.toggle('sel', n === sel)); }
        if (e.key === 'Enter') { e.preventDefault(); if (hits[sel]) location.href = hits[sel].h; else if (inp.value.trim()) location.href = 'search.php?q=' + encodeURIComponent(inp.value.trim()); }
        if (e.key === 'Escape') { inp.value = ''; res.hidden = true; inp.blur(); }
    });
    inp.addEventListener('blur', () => setTimeout(() => { res.hidden = true; }, 150));
    document.addEventListener('keydown', e => { if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName) && !document.activeElement.isContentEditable) { e.preventDefault(); if (innerWidth <= 900) nav.classList.add('open'); inp.focus(); } });
})();
</script>
JS);
}
