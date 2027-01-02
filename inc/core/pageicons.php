<?php
// SPDX-License-Identifier: AGPL-3.0-only
require_once __DIR__ . '/uiicons.php';

/**
 * Seitenbilder (Besitzerin 2026-12-22): jede Seite und jeder Dienst hat ein eigenes Bild statt eines Emojis.
 * Dateien: assets/img/pages/<name>.svg (Generator tools/build-page-icons.php). Hier nur die Zuordnung Schlüssel → Bild.
 * Module dürfen Bilder für eigene Schlüssel selbst anmelden (gn_img_register) – diese Tabelle ist nur für allgemeine Seiten.
 */

/** Schlüssel → Bildname. Schlüssel: Dateiseite, Dienstname, „@dienst“, tab:/zs:/kp:/me:/mv:/gc:/gcg:/grp:/adg:/tpl:/rz: */
const GN_PAGE_IMAGES = [
    // Seiten
    'index.php' => 'startseite', '1linkseite.php' => 'linksammlung', '2VRchat.php' => 'vrhub', '3hueter-Zentrale.php' => 'hueter', 'community.php' => 'g-community', 'furry.php' => 'furry', 'furry.php#community' => 'furry',
    'furhub.php' => 'fuchs', 'furhub.php#community' => 'furry', 'calendar.php' => 'kalender', 'countdown.php' => 'countdown', 'feed.php' => 'feed', 'budget.php' => 'budget', 'planer.php' => 'conplan',
    'd2nexus.php' => 'd2nexus', 'd2nexus.php#tools' => 'hueter', 'nexus.php' => 'nexus', 'discord.php' => 'discord', 'botdash.php' => 'discord', 'poster.php' => 'poster', 'market.php' => 'marktplatz',
    'assets.php' => 'assets', 'creator.php' => 'creator', 'creatorboard.php' => 'auftraege', 'contests.php' => 'wettbewerbe', 'showcase.php' => 'showcase', 'gamehub.php' => 'ghostgames', 'pcbau.php' => 'ghostbuild',
    'ghostmovie.php' => 'ghostmovie', 'tutorials.php' => 'tutorials', 'medien.php' => 'medien', 'linkcheck.php' => 'linkcheck', 'backup.php' => 'backup', 'api.php' => 'api',
    'changelog.php' => 'changelog', 'doku.php' => 'doku', 'Roadmap.php' => 'roadmap', 'admin.php' => 'zentrale', 'upload.php' => 'ghostdrop', 'links.php' => 'ghostlinks', 'labels.php' => 'ghostlabels', 'uebersetzer.php' => 'ghosttranslate', 'ghostsky.php' => 'ghostsky', 'live.php' => 'ghostlive', 'ghostsearch.php' => 'suche', 'avatarbasen.php' => 'avatarbasen',
    'collab.php' => 'kollab', 'archiv.php' => 'archiv', 'antrag.php' => 'antrag', 'feedback.php' => 'feedback', 'hilfe.php' => 'hilfe', 'spaces.php' => 'raeume', 'postfach.php' => 'postfach',
    'moderation.php' => 'moderation', 'newsletter.php' => 'newsletter', 'design.php' => 'design', 'socialbot.php' => 'socialbot', 'datenschutz.php' => 'datenschutz', 'impressum.php' => 'impressum',
    'ghostbot.php' => 'ghostbot', 'transparenz.php' => 'transparenz', 'lizenzen.php' => 'lizenzen', 'infrastruktur.php' => 'infrastruktur', 'downloads.php' => 'downloads', 'events.php' => 'events',
    'event.php' => 'events', 'search.php' => 'suche', 'status.php' => 'status', 'regeln.php' => 'regeln', 'me.php' => 'meinbereich', 'u.php' => 'profilkarte', 'wiki.php' => 'steckbriefe',
    'dashboard.php' => 'dashboard', 'vip.php' => 'vip', 'fed.php' => 'foederation', 'uebersetzen.php' => 'uebersetzen', 'themes.php' => 'themes', 'dev.php' => 'entwickler', 'fdroid.php' => 'fdroid',
    'oauth.php' => 'ghostid', 'mcpconn.php' => 'konnektor', 'offline.php' => 'offline', 'bann.php' => 'stopp', 'passwort-neu.php' => 'passwort', 'konto-zurueck.php' => 'passwort',
    'ghostext.php' => 'ghostext', 'nexuswarn.php' => 'warn', 'nexusacct.php' => 'nx-konten',
    // Vorlagen für eigene Seiten
    'tpl:links' => 'v-links', 'tpl:notes' => 'v-notizen', 'tpl:checklist' => 'v-checkliste', 'tpl:kanban' => 'v-kanban', 'tpl:table' => 'v-tabelle', 'tpl:journal' => 'v-tagebuch',
    'tpl:gallery' => 'v-galerie', 'tpl:counter' => 'v-zaehler', 'tpl:embed' => 'v-einbettung', 'tpl:external' => 'v-extern',
    // Dienste (GhostCommunity/GhostSocials: Wolfskopf, brand.php)
    '@chat' => 'ghostchat', 'GhostChat' => 'ghostchat', '@panel' => 'ghostservers', 'GhostServers' => 'ghostservers', '@docs' => 'ghostpad', 'GhostPad' => 'ghostpad', '@gdocs' => 'ghostcloud', 'GhostDocs' => 'ghostcloud',
    '@pixel' => 'ghostpictures', 'GhostPictures' => 'ghostpictures', 'GhostCloud' => 'ghostcloud', 'GhostMail' => 'ghostmail', 'GhostDrop' => 'ghostdrop', 'GhostLinks' => 'ghostlinks', 'GhostLabels' => 'ghostlabels', 'GhostTranslate' => 'ghosttranslate', 'GhostLive' => 'ghostlive', 'GhostSearch' => 'suche', 'GhostSky' => 'ghostsky', 'GhostGames' => 'ghostgames', 'GhostBuild' => 'ghostbuild',
    'GhostMovie' => 'ghostmovie', 'GhostBot' => 'ghostbot', 'GhostVoice' => 'ghostvoice', 'GhostVPN' => 'ghostvpn', 'GhostProfile' => 'profilkarte', 'GhostID' => 'ghostid',
    'GhostExtensions' => 'ghostext', 'GhostMedia' => 'ghostmedia', 'VRC Nexus' => 'nexus', 'D2 Nexus' => 'd2nexus', 'Alle Downloads' => 'downloads', 'Sozial' => 'ghostmedia',
    // Gruppen im Menü „Mehr“
    'grp:community' => 'g-community', 'grp:creator' => 'g-creator', 'grp:apps' => 'g-apps', 'grp:news' => 'g-neues', 'grp:help' => 'g-hilfe', 'grp:tools' => 'g-werkzeuge', 'grp:private' => 'g-privat', 'grp:other' => 'g-weitere',
    // GhostCommunity: Gruppen und Ansichten
    'gcg:ich' => 'gc-ich', 'gcg:freunde' => 'freunde', 'gcg:gruppen' => 'clubs', 'gcg:communities' => 'gc-regenbogen', 'gcg:austausch' => 'gc-austausch',
    'gc:profile' => 'gc-profil', 'gc:following' => 'gc-folge', 'gc:saved' => 'gc-gemerkt', 'gc:friends' => 'gc-liste', 'gc:friendlog' => 'gc-verlauf', 'gc:network' => 'gc-netz', 'gc:blocked' => 'gc-blockiert',
    'gc:clubs' => 'gc-clubs', 'gc:together' => 'gc-gemeinsam', 'gc:calendar' => 'gc-termine', 'gc:furry' => 'furry', 'gc:lgbtq' => 'gc-regenbogen', 'gc:rooms' => 'gc-chatraeume', 'gc:chat' => 'gc-chat',
    'gc:voice' => 'gc-kopfhoerer', 'gc:albums' => 'gc-alben', 'gc:modq' => 'moderation',
    // Zentrale: Gruppen (Überschriften dürfen wiederverwenden) und Reiter
    'adg:account' => 'konto', 'adg:start' => 'uebersicht', 'adg:people' => 'freunde', 'adg:content' => 'seiten', 'adg:community' => 'g-community', 'adg:nexus' => 'nexus', 'adg:server' => 'server',
    'adg:system' => 'sicherheit', 'adg:more' => 'plus', 'adg:verwaltung' => 'einstellungen',
    'tab:overview' => 'uebersicht', 'tab:users' => 'benutzer', 'tab:roles' => 'rollen', 'tab:rootadmin' => 'rootadmin', 'tab:invites' => 'einladungen', 'tab:sessions' => 'sitzungen', 'tab:security' => 'sicherheit',
    'tab:pages' => 'seiten', 'tab:audit' => 'spuren', 'tab:database' => 'datenbank', 'tab:system' => 'system', 'tab:legal' => 'rechtstexte', 'tab:regeln' => 'regeln', 'tab:server' => 'server', 'tab:dienste' => 'dienste',
    'tab:backup' => 'backup', 'tab:speicher' => 'speicher', 'tab:vpn' => 'ghostvpn', 'tab:dns' => 'dns', 'tab:debug' => 'debug', 'tab:pma' => 'db-werkzeug',
    'tab:nx_accounts' => 'nx-konten', 'tab:nx_warn' => 'warn', 'tab:nx_comm' => 'nx-gemeinschaft', 'tab:nx_cadm' => 'nx-welten', 'tab:nx_chat' => 'nx-chat', 'tab:nx_lic' => 'lizenzschluessel',
    'tab:voicemod' => 'sprach-mod', 'tab:vrcgruppe' => 'vrc-gruppe', 'tab:vrcg_mod' => 'gruppen-mod', 'tab:idcheck' => 'reisepass', 'tab:tickets' => 'antrag', 'tab:posters' => 'poster', 'tab:vip' => 'vip', 'tab:voice' => 'ghostvoice',
    'tab:market' => 'marktplatz', 'tab:creator' => 'creator', 'tab:community' => 'wettbewerbe', 'tab:gamehub' => 'ghostgames', 'tab:movie' => 'ghostmovie', 'tab:newsletter' => 'newsletter', 'tab:collab' => 'kollab',
    'tab:feedback' => 'feedback', 'tab:archive' => 'archiv', 'tab:stats' => 'statistik', 'tab:help' => 'hilfe', 'tab:automod' => 'automod', 'tab:spaces' => 'raeume', 'tab:avatars' => 'profilbilder',
    'tab:uploads' => 'ghostdrop', 'tab:ghostlinks' => 'ghostlinks', 'tab:ghostlabels' => 'ghostlabels', 'tab:ghostsky' => 'ghostsky', 'tab:ghosttranslate' => 'ghosttranslate', 'tab:bahn' => 'roadmap', 'tab:ghostlive' => 'ghostlive', 'tab:ghostsearch' => 'suche', 'tab:antraege' => 'eingang', 'tab:mailreg' => 'ghostmail', 'tab:disposable' => 'wegwerf', 'tab:status_notes' => 'status', 'tab:instagram' => 'socialbot', 'tab:bans' => 'bann',
    'tab:events' => 'ereignisse', 'tab:adminaudit' => 'audit', 'tab:logsend' => 'senden', 'tab:ghostbot' => 'ghostbot', 'tab:admindev' => 'admingeraete', 'tab:mcp' => 'konnektor', 'tab:account' => 'konto', 'tab:ghostchat' => 'ghostchat',
    // Unterseiten „Dienste“
    'zs:uebersicht' => 'dienste', 'zs:pelican' => 'ghostservers', 'zs:mastodon' => 'GhostSocials', 'zs:pixelfed' => 'ghostpictures', 'zs:matrix' => 'chatserver', 'zs:nextcloud' => 'ghostcloud',
    'zs:docs' => 'ghostpad', 'zs:mail' => 'ghostmail', 'zs:fdroid' => 'fdroid',
    // Unterseiten „Mein Konto“ / „System & Wartung“
    'kp:anmeldung' => 'anmeldung', 'kp:profil' => 'profilkarte', 'kp:verknuepfungen' => 'verknuepfungen', 'kp:geraete' => 'geraete', 'kp:wartung' => 'wartung', 'kp:einstellungen' => 'regler', 'kp:domains' => 'domains', 'kp:foederation' => 'foederation',
    // Mein Bereich (me.php)
    'me:notes' => 'glocke-pers', 'me:avatar' => 'profilbild', 'me:age' => 'ausweis', 'me:look' => 'darstellung', 'me:profile' => 'oeffentlich', 'me:blocks' => 'baukasten', 'me:fedi' => 'fediverse', 'me:hooks' => 'haken',
    'me:lic' => 'lizenzschluessel', 'me:gameserver' => 'ghostservers', 'me:ghostmail' => 'ghostmail', 'me:speicher' => 'speicher', 'me:kofi' => 'unterstuetzen', 'me:docs' => 'ghostpad', 'me:push' => 'ghostpush', 'me:privacy' => 'datenschutz',
    // GhostMovie
    'mv:start' => 'm-start', 'mv:filme' => 'm-filme', 'mv:serien' => 'm-serien', 'mv:anime' => 'm-anime', 'mv:kalender' => 'm-kalender', 'mv:bibliothek' => 'm-bibliothek', 'mv:quellen' => 'm-quellen', 'mv:suche' => 'suche', 'mv:detail' => 'ghostmovie',
    // Regeln (jugendfreie Abschnitte)
    'rz:allgemein' => 'regeln', 'rz:webseite' => 'startseite', 'rz:mastodon' => 'GhostSocials', 'rz:pixelfed' => 'ghostpictures', 'rz:matrix' => 'ghostchat', 'rz:discord' => 'ghostbot',
];

/** Kartenüberschriften: altes Emoji (ohne Varianten-Zeichen) → Bild aus dem Satz. Was hier fehlt, bleibt (Stufe 2). */
const GN_EMOJI_IMAGES = [
    '🔐' => 'sicherheit', '🔒' => 'sicherheit', '🔑' => 'passwort', '🎮' => 'ghostservers', '⚙' => 'einstellungen', '🌐' => 'domains', '🧩' => 'marktplatz', '🛡' => 'moderation', '✎' => 'ghostpad', '📜' => 'changelog',
    '👥' => 'freunde', '👤' => 'profilkarte', '🗄' => 'speicher', '🤖' => 'ghostbot', '📝' => 'ghostpad', '📥' => 'eingang', '🔌' => 'konnektor', '👁' => 'transparenz', '🪪' => 'ausweis', '🚫' => 'bann', '🎨' => 'creator',
    '⛔' => 'stopp', '🛑' => 'stopp', '❌' => 'loeschen', '🔗' => 'linksammlung', '🐙' => 'linksammlung', '📅' => 'kalender', '🗂' => 'seiten', '📱' => 'admingeraete', '⚑' => 'flagge', '🚩' => 'flagge', '⏳' => 'countdown', '⏰' => 'countdown', '⏱' => 'countdown', '🕒' => 'countdown', '🕘' => 'countdown',
    '💾' => 'backup', '↺' => 'backup', '🛰' => 'foederation', '📨' => 'antrag', '💖' => 'unterstuetzen', '📦' => 'assets', '📋' => 'auftraege', '🔎' => 'suche', '🔍' => 'suche', 'ℹ' => 'm-quellen', '⚠' => 'warn',
    '📚' => 'hilfe', '✉' => 'ghostmail', '📧' => 'ghostmail', '🧱' => 'baukasten', '🐞' => 'debug', '🧾' => 'audit', '📄' => 'seite', '🖼' => 'medien', '➕' => 'plus', '💬' => 'ghostchat', '✨' => 'showcase', '✈' => 'senden',
    '👑' => 'rootadmin', '📰' => 'newsletter', '🔏' => 'lizenzen', '🗑' => 'loeschen', '✖' => 'loeschen', '☁' => 'ghostcloud', '🗺' => 'roadmap', '📈' => 'statistik', '⬇' => 'downloads', '⇣' => 'downloads', '⬆' => 'ghostdrop', '📤' => 'ghostdrop',
    '✍' => 'ghostpad', '✅' => 'v-checkliste', '✓' => 'v-checkliste', '✔' => 'v-checkliste', '🧹' => 'besen', '⭐' => 'gc-folge', '🛒' => 'korb', '📌' => 'pin', '📢' => 'socialbot', '📣' => 'socialbot', '⌚' => 'uhr', '🖥' => 'sitzungen', '💻' => 'geraete',
    '🔔' => 'glocke-pers', '🪝' => 'haken', '⇄' => 'kollab', '🔀' => 'kollab', '🏷' => 'etikett', '🏅' => 'vip', '⚖' => 'impressum', '🟢' => 'status', '🩺' => 'status', '💡' => 'feedback', '🙈' => 'datenschutz', '🌸' => 'm-anime',
    '🎥' => 'm-filme', '🎭' => 'rollen', '🧠' => 'konnektor', '🏘' => 'raeume', '🏆' => 'wettbewerbe', '📘' => 'tutorials', '🛠' => 'wartung', '📸' => 'ghostpictures', '🎙' => 'ghostvoice', '🔇' => 'sprach-mod', '🕸' => 'gc-netz', '🔄' => 'update', '🔁' => 'update',
    '❓' => 'g-hilfe', '🧭' => 'dashboard', '🧪' => 'labor', '🐾' => 'furry', '🐘' => 'fediverse', '💶' => 'budget', '📡' => 'feed', '🗓' => 'kalender', '🎬' => 'ghostmovie', '📺' => 'ghostlive', '📊' => 'statistik', '🏠' => 'zentrale', '🎪' => 'conplan', '🎟' => 'einladungen',
];

/** Bild zur Laufzeit anmelden: Module mit eigenen Bereichen tun das selbst */
function gn_img_register(string $key, string $name): void { $GLOBALS['gn_img_extra'][$key] = $name; }

/** Bildname zum Schlüssel oder null */
function gn_img_key(string $key): ?string { return $GLOBALS['gn_img_extra'][$key] ?? GN_PAGE_IMAGES[$key] ?? null; }

/** Adresse eines Bildes (mit Änderungszeit, wie andere Assets) */
function gn_img_url(string $name): string {
    $f = 'assets/img/pages/' . $name . '.svg';
    return $f . '?v=' . (int)@filemtime(dirname(__DIR__, 2) . '/' . $f);
}

/** <img> eines Seitenbildes. $alt leer = Schmuck neben dem Namen (aria-hidden). Name „GhostSocials“ = Wolfskopf. */
function gn_img(string $name, int $px = 20, string $alt = '', string $class = '', bool $lazy = true): string {
    if ($name === 'GhostSocials') return gn_wolf_img($px, $alt, $class);
    $h = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<img class="gn-pi' . ($class !== '' ? ' ' . $h($class) : '') . '" src="' . $h(gn_img_url($name)) . '" width="' . $px . '" height="' . $px . '"' . ' loading="' . ($lazy ? 'lazy' : 'eager') . '"' . ' decoding="async"'
        . ' alt="' . $h($alt) . '"' . ($alt === '' ? ' aria-hidden="true"' : '') . ' style="width:' . $px . 'px;height:' . $px . 'px">';
}

/** Bild statt eines Emojis in einer Überschrift; unbekannte Zeichen bleiben als Text */
function gn_emoji_img(string $emoji, int $px = 20, bool $lazy = true): string {
    $k = str_replace("\u{FE0F}", '', $emoji);
    return isset(GN_EMOJI_IMAGES[$k]) ? gn_img(GN_EMOJI_IMAGES[$k], $px, '', '', $lazy) : gn_sym($emoji);
}

/**
 * Bildname einer Seite aus dem Seitenregister; null = die Person hat für ihre eigene Seite bewusst ein Emoji gewählt.
 * Mitgelieferte Seiten: immer das Bild (auch wenn die Datenbank noch das alte Emoji führt).
 */
function gn_page_img_name(array $p): ?string {
    $icon = (string)($p['icon'] ?? '');
    if (($p['kind'] ?? '') === 'file') return gn_img_key((string)$p['slug']) ?? ($icon === '' || $icon === '📄' ? 'seite' : null);
    $tpl = (string)($p['template'] ?? '');
    $std = defined('PAGE_TEMPLATES') ? (PAGE_TEMPLATES[$tpl][0] ?? '') : '';
    if ($icon === '' || $icon === '📄' || $icon === $std) return gn_img_key('tpl:' . $tpl) ?? 'seite';
    return null;
}
function gn_page_icon_html(array $p, int $px = 20, bool $lazy = true): string {
    $n = gn_page_img_name($p);
    return $n !== null ? gn_img($n, $px, '', '', $lazy) : htmlspecialchars((string)$p['icon'], ENT_QUOTES, 'UTF-8');
}

/**
 * Überschriften einer fertigen HTML-Ausgabe (nur für die in sitenav.php genannten Seiten): ein führendes Emoji in Überschriften
 * und Kartentiteln wird zum Bild aus der festen Liste; die erste h1 bekommt das Bild der Seite. $h1 = Bildname ('' = h1 nicht anfassen).
 * Ein Durchlauf, der Tags samt Attributen ganz überspringt: ersetzt wird nur das Zeichen direkt nach dem öffnenden Tag, nie in Attributen,
 * Kommentaren, Skripten (auch JSON), Stilen, Textfeldern oder Vorlagen. Eingesetzt wird nur festes HTML aus gn_img(), nie Text der Seite.
 * Texte von Leuten: data-no-i18n oder class="user-content" am Überschriften-Tag → bleibt, wie es ist.
 * Kein gültiges UTF-8 oder ein Fehler der Suche → Ausgabe unverändert.
 */
function gn_heads(string $html, string $h1 = '', bool $cards = true): string {
    static $re = null;
    if ($re === null) {
        $at = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';
        $emoji = '[\x{1F000}-\x{1FAFF}\x{2190}-\x{21FF}\x{2300}-\x{23FF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2139}]\x{FE0F}?';
        $re = '~<!--.*?-->(*SKIP)(*FAIL)|<(script|style|textarea|template)\b' . $at . '>.*?</\1\s*>(*SKIP)(*FAIL)'
            . '|(?<tag><(?<t>h[123]|summary)\b(?<a>' . $at . ')>\s*)(?<span><span\b' . $at . '>\s*)?(?:(?<e>' . $emoji . ')\s*(?=(?<d>Discord)?)|(?<img><(?:img|picture)\b)?)'
            . '|(?<ptag><div class="panel-title"' . $at . '>\s*<span\b' . $at . '>\s*(?://\s*)?)(?<pe>' . $emoji . ')\s*(?=(?<pd>Discord)?)'
            . '|<[a-z/!]' . $at . '>(*SKIP)(*FAIL)~isu';
    }
    $done = $h1 === '';
    $img = static function (string $e, bool $discord): string {
        $name = GN_EMOJI_IMAGES[str_replace("\u{FE0F}", '', $e)] ?? '';
        return $name === '' ? '' : gn_img($discord ? 'discord' : $name, 22) . ' ';
    };
    $out = preg_replace_callback($re, static function (array $m) use (&$done, $h1, $cards, $img): string {
        $all = $m[0];
        if (($m['ptag'] ?? '') !== '') {
            $i = $cards ? $img($m['pe'], ($m['pd'] ?? '') !== '') : '';
            return $i === '' ? $all : $m['ptag'] . $i;
        }
        $own = preg_match('/\bdata-no-i18n\b|\bclass=["\'][^"\']*\buser-content\b/i', $m['a']) === 1;
        $span = $m['span'] ?? ''; $e = $m['e'] ?? '';
        if (strcasecmp($m['t'], 'h1') === 0) {
            if ($done) return $all;
            $done = true;
            if ($own || ($m['img'] ?? '') !== '') return $all;
            $i = gn_img($h1, 32, '', 'gn-pi-h1', false) . ' ';
            return $e !== '' ? $m['tag'] . $span . $i : $m['tag'] . $i . $span;
        }
        if (!$cards || $own || $e === '') return $all;
        $i = $img($e, ($m['d'] ?? '') !== '');
        return $i === '' ? $all : $m['tag'] . $span . $i;
    }, $html);
    return $out ?? $html;
}
