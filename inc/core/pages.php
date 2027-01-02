<?php
/**
 * Seitenregister für den Index: vorhandene PHP-Seiten + selbst erstellte Seiten aus Vorlagen,
 * mit Kategorien, Sortierung, Beschreibung, Icon und Zugriffsstufe.
 */
require_once __DIR__ . '/auth.php';

/** Vorlagen für neue Seiten: Schlüssel => [Icon, Name, Beschreibung] (Logik in inc/tpl/<schlüssel>.php) */
const PAGE_TEMPLATES = [
    'links'     => ['🔗', 'Link-Hub', 'Linksammlung mit Kategorien, Suche, Icons und Link-Check.'],
    'notes'     => ['📝', 'Notizen', 'Beliebig viele Notizen als Karten – Farben, Tags, Anheften, Suche.'],
    'checklist' => ['✅', 'Checkliste', 'Abhakbare Gruppen mit Fortschritt – z. B. Packliste.'],
    'kanban'    => ['🗂️', 'Kanban-Board', 'Spalten & Karten per Drag & Drop – Aufgaben, Projekte.'],
    'table'     => ['📊', 'Tabelle', 'Eigene Spalten (Zahl, €, Datum, ✓, ★), Summen, CSV-Export.'],
    'journal'   => ['📔', 'Tagebuch / Blog', 'Datierte Einträge mit Stimmung, Tags und Archiv.'],
    'gallery'   => ['🖼️', 'Galerie', 'Bilder hochladen oder verlinken, mit Großansicht.'],
    'counter'   => ['🔢', 'Zähler & Tracker', 'Zähler mit + / −, Ziel, Fortschritt und Verlauf.'],
    'embed'     => ['📺', 'Einbettungen', 'YouTube, Twitch, Spotify, Karten oder Webseiten einbetten.'],
    'external'  => ['🌐', 'Externer Link', 'Kachel im Index, die direkt zu einer anderen Webseite führt.'],
];

const PAGE_ACCESS = ['public' => 'Öffentlich', 'users' => 'Nur angemeldet (Gäste sehen sie mit Schloss)', 'members' => 'Nur angemeldet – für Gäste unsichtbar', 'roles' => 'Nur bestimmte Rollen'];

/** Seiten, die in einer anderen aufgegangen sind: Datei => neues Ziel. Die Datei bleibt (Hub-Daten, alte Links per 301), steht aber in keinem Menü/Index mehr. */
const PAGE_MERGED = ['furry.php' => 'furhub.php#community', '3hueter-Zentrale.php' => 'd2nexus.php#tools'];

/** Standardwerte der mitgelieferten Seiten: Datei => [Titel, Icon, Beschreibung, Kategorie, Zugriff] */
const PAGE_DEFAULTS = [
    '1linkseite.php'       => ['Linksammlung', '🔗', 'Tools, News & Ressourcen für Linux, Code, Gaming und mehr', 'Link-Hubs', 'public'],
    '2VRchat.php'          => ['VRChat Creator Hub', '🥽', 'Assets, Prefabs, Shader & Tutorials für VRChat-Creator', 'Link-Hubs', 'public'],
    '3hueter-Zentrale.php' => ['Hüter-Zentrale', '🛡️', 'Destiny 2: Builds, Datenbanken, God-Rolls & Guides', 'Link-Hubs', 'public'],
    'furry.php'            => ['Furry Hub – Cons & Links', '🐾', 'Cons, Stammtische, Shops & Kunst aus der Community (jetzt im Furry Hub, Bereich Community)', 'Link-Hubs', 'public'],
    'furhub.php'           => ['Furry Hub', '🦊', 'Fursona, Tamagotchi, Minispiele, Quiz, Karten-Editor sowie Cons, Stammtische, Shops & Links der Furry-Community', 'Community', 'public'],
    'calendar.php'         => ['Kalender', '📅', 'Termine, Kalender-Abos, Feiertage & Erinnerungen', 'Planung', 'public'],
    'countdown.php'        => ['Countdowns', '⏳', 'Countdowns bis Cons, Urlaub & Geburtstagen', 'Planung', 'public'],
    'feed.php'             => ['Live-Feed', '📡', 'RSS-Reader: Neuigkeiten aus Tech, Gaming & Furry-Fandom – eigene Quellen, gemerkt & gelesen', 'Planung', 'public'],
    'budget.php'           => ['Budget', '💶', 'Monatsbudget mit Diagrammen, Limits, Sparzielen, Abos & Bank-Sync', 'Finanzen', 'users'],
    'planer.php'           => ['GhostPlaner', '🎪', 'Cons, Reisen, Events und Alltag planen: Kosten, Aufgaben, Zeitplan, Packliste', 'Finanzen', 'users'],
    'pcbau.php'            => ['GhostBuild', '🖥', 'PC und Arbeitsplatz zusammenstellen – mit Prüfung, ob alles zusammenpasst', 'Planung', 'public'],
    'd2nexus.php'          => ['D2 Nexus', '💠', 'Destiny 2: Wochen-Reset, Xûr, Bungie-News, die D2-Nexus-App (Inventar, Loadouts, Optimierer) sowie Builds, Guides, Creator & Tools der Hüter-Zentrale', 'Community', 'public'],
    'community.php'        => ['GhostCommunity', '🫂', 'Profil, Freunde, Gruppen, Clubs, Events sowie die Communities Furry und LGBTQIA+ an einem Ort – mit Direkt-Zugriff (Strg+D)', 'Community', 'public'],
    'nexus.php'            => ['VRC Nexus', '🥽', 'VRChat-Zentrale: Freunde, Verlauf, Statistik, Welten, Avatare & Gruppen – Direkt-Zugriff per Zwischenablage', 'Community', 'users'],
    'discord.php'          => ['Discord', '💬', 'Discord-Server mit dem GhostNode-Bot verwalten: Nachrichten, Mitglieder & Moderation, Rollen, Kanäle, Events mit Kalender, Begrüßung, Level, AutoMod – Anmeldung mit deiner GhostID', 'Community', 'users'],
    'poster.php'           => ['VRChat-Poster', '🖼️', 'Feste Bild-Adressen für VRChat-Welten: Bild tauschen per Upload, Bildlink oder FTP – Rotation, Zeitplan, Rechte', 'Community', 'public'],
    'market.php'           => ['Marktplatz', '🧩', 'Plugins, Widgets, Themes, Automationen und OSC-Szenen für VRC Nexus, D2 Nexus und das Dashboard – finden, bewerten, einreichen', 'Community', 'public'],
    'assets.php'           => ['Asset-Sammlung', '📦', 'Assets für VRChat-Creator mit klarer Lizenz-Angabe – Link zum Download oder Shop', 'Community', 'public'],
    'creator.php'          => ['Creator', '🎨', 'Creator-Seiten mit Portfolio, Auftragsstatus, Warteliste und Shop-Links (ohne Provision)', 'Community', 'public'],
    'creatorboard.php'     => ['Auftrags-Board', '📋', 'Auftrags-Board für Avatare, Welten und Kunst – Anfragen einstellen, Creator bieten an', 'Community', 'users'],
    'contests.php'         => ['Wettbewerbe & Game-Jams', '🏆', 'Mitmachen, einreichen und abstimmen – mit Kategorien, geheimer Abstimmung und Ergebnissen', 'Community', 'public'],
    'showcase.php'         => ['Showcase', '✨', 'Wöchentliche Highlights: Gewinner, Welten, Avatare, Tutorials und Projekte aus der Community – mit Archiv', 'Community', 'public'],
    'gamehub.php'          => ['GhostGames', '🎮', 'Spiele-Datenbank mit Neuerscheinungen, News, Gratis-Spielen sowie Cheats und Codes für Einzelspieler – Spieldaten von Wikidata (CC0)', 'Community', 'public'],
    'ghostmovie.php'       => ['GhostMovie', '🎬', 'Filme, Serien und Anime entdecken, Release-Kalender und Streaming-Finder – Daten von TMDB, ohne Werbung und Tracking', 'Community', 'public'],
    'tutorials.php'        => ['Tutorials', '📘', 'Schritt-für-Schritt-Anleitungen mit Bildern und Videos – geprüft von der Redaktion', 'Community', 'public'],
    'medien.php'           => ['Medien', '🖼️', 'Bilder und GIFs aus offenen Bilder-Quellen durchsuchen – Favoriten und gespeicherte Suchen für Mitglieder', 'Community', 'public'],
    'linkcheck.php'        => ['Link-Check', '🩺', 'Prüft alle Links der Hubs auf Erreichbarkeit', 'System', 'public'],
    'backup.php'           => ['Backup', '💾', 'Alle Daten als ZIP herunterladen', 'System', 'users'],
    'api.php'              => ['API & Entwickler', '🔌', 'Web-API und Client-API (WebSocket) mit Dokumentation und eigenen Schlüsseln', 'Community', 'public'],
    'changelog.php'        => ['Changelog', '📜', 'Alle Versionen von VRC Nexus mit Neuerungen und Downloads', 'Community', 'public'],
    'doku.php'             => ['Dokumentation', '📘', 'Anleitung zu VRC Nexus und D2 Nexus: Installation, erste Schritte, Funktionen, Einstellungen und Hilfe', 'Community', 'public'],
    'Roadmap.php'          => ['Roadmap', '🗺️', 'Was als Nächstes kommt: VRC Nexus 5.x, Webseite 2.0 & mehr', 'Community', 'public'],
    'admin.php'            => ['Zentrale', '🏠', 'Dein Konto, Sicherheit und Postfach – dazu Verwaltung je nach Recht', 'System', 'public'],
    'upload.php'           => ['GhostDrop', '📤', 'Bilder hochladen und teilen: Direktlink, BBCode, HTML und Markdown – nur mit Link sichtbar, mit Ablaufdatum', 'Community', 'users'],
    'uebersetzer.php'      => ['GhostTranslate', '🌍', 'Texte übersetzen – nur was du abschickst, ohne Verlauf', 'Community', 'users'],
    'live.php'             => ['GhostLive', '📺', 'Der Livestream von GhostNode – zuschauen ohne Konto', 'Community', 'public'],
    'ghostsearch.php'      => ['GhostSearch', '🔎', 'Suchfeld mit freier Wahl der Suchmaschine – der Begriff wird nur kurz geprüft, nicht gespeichert', 'Community', 'public'],
    'links.php'            => ['GhostLinks', '🔗', 'Kurzlinks mit eigenem QR-Code-Generator – der Generator läuft im Browser, auch ohne Konto', 'Community', 'public'],
    'labels.php'           => ['GhostLabels', '🏷', 'Freiwillige Abzeichen für dein Bluesky-Konto – selbst wählen und jederzeit abwählen', 'Community', 'public'],
    'avatarbasen.php'      => ['Avatar-Basen', '🧩', 'Avatar-Basen für VRChat finden (Furry und mehr) und eigene Favoriten von Jinxxy, Gumroad und Booth sammeln – mit Preis, Notiz und Listen', 'Community', 'public'],
    'collab.php'           => ['Kollab-Suche', '🤝', 'Leute für Projekte finden: Modelling, Rigging, Scripting, Welten-Bau, Kunst, Musik & Tests', 'Community', 'public'],
    'archiv.php'           => ['Archiv', '🗄', 'Alle Versionen und Ankündigungen von VRC Nexus, D2 Nexus, Discord-Bot und Webseite – mit Filter, Suche und Dauerlinks', 'Community', 'public'],
    'antrag.php'           => ['Anträge & Tickets', '📨', 'Anliegen an das Team als Ticket, dazu der Stand deiner Anträge für Speicher und Gameserver', 'Community', 'users'],
    'feedback.php'         => ['Rückmelde-Center', '💡', 'Ideen und Fehler melden, Ideen unterstützen und den Stand verfolgen', 'Community', 'public'],
    'hilfe.php'            => ['Hilfe-Wiki', '📚', 'Hilfe-Artikel zu VRC Nexus in Deutsch, Englisch, Französisch und Japanisch – mit Suche, Kategorien und Verlinkungen', 'Community', 'public'],
    'spaces.php'           => ['Community-Räume', '🏘', 'Verwaltete Räume für Gruppen und Clubs: Mitglieder, Termine, Regeln, Anfragen, Pinnwand und Moderation', 'Community', 'public'],
    'postfach.php'         => ['Postfach', '📬', 'Mails von Diensten wie dem Gameserver-Panel und Mastodon an deine interne Adresse – lesen, als gelesen markieren, löschen', 'System', 'users'],
    'moderation.php'       => ['Moderations-Hinweise', '🛡', 'Was die Moderation zu deinen Inhalten entschieden hat – mit Grund, Stand und Einspruch', 'Community', 'users'],
    'newsletter.php'       => ['Creator-Newsletter', '📰', 'Neuigkeiten für Creator per E-Mail – nur mit Bestätigung, Abmelden mit einem Klick', 'Community', 'public'],
    'design.php'           => ['Design-System', '🎨', 'Gemeinsame Farben, Schrift und Bausteine von Webseite und VRC Nexus – lebende Übersicht', 'System', 'public'],
    'socialbot.php'        => ['Social-Bot', '📣', 'Beiträge für Instagram, Mastodon und Telegram planen: Warteschlange, Kalender, Tagesplan, Ziele, Automatik, Statistik und Protokoll', 'System', 'users'],
    'datenschutz.php'      => ['Datenschutz', '🛡', 'Datenschutzerklärung für die Webseite und die Apps (VRC Nexus, D2 Nexus, Discord-Bot)', 'System', 'public'],
    'impressum.php'        => ['Impressum', '⚖', 'Anbieterkennzeichnung (§ 5 DDG, § 18 MStV) für die Webseite, die internen Dienste und die Auftritte auf anderen Plattformen', 'System', 'public'],
    'ghostbot.php'         => ['GhostBot', '🤖', 'GhostBot auf Discord, GhostChat (Matrix) und Telegram: was er kann, wie du ihn einlädst und wo er arbeitet', 'Community', 'public'],
    'transparenz.php'       => ['Transparenz', '🔎', 'Dienste, Open Source und US-Anbieter', 'System', 'public'],
    'lizenzen.php'          => ['Quellen & Lizenzen', '📜', 'Was wir von anderen übernehmen: Code, Bibliotheken, Daten und Programme mit Herkunft und Lizenz', 'System', 'public'],
    'infrastruktur.php'    => ['Infrastruktur', '🏗', 'Wo GhostNode läuft: eigene Server in Deutschland, Speicher bei Hetzner, US-Dienste nur freiwillig', 'System', 'public'],
];

/** Rechte, ohne die eine Dateiseite für angemeldete Benutzer ausgeblendet wird */
const PAGE_REQUIRED_PERMISSION = ['budget.php' => 'budget.access', 'planer.php' => 'planer.use', 'backup.php' => 'backup.download', 'nexus.php' => 'vrcx.access', 'socialbot.php' => 'instagram.manage'];
/** 9.8: Seiten eines optionalen Zusatzmoduls (inc/modules/ext.php) – im Menü nur, wenn das Modul auf dem Server liegt */
const PAGE_REQUIRES_EXT = ['socialbot.php' => 'instagram'];

/**
 * Private Seiten der Besitzerin (owner, 2026-12-01: „Con und Budget sind meine eigenen Seiten“): erscheinen in Menü, „Mehr“, Index und Suche
 * nur für die Besitzerin (erstes Administrator-Konto, page_is_site_owner()). Der Zugriff auf die Seite selbst bleibt beim Recht (PAGE_REQUIRED_PERMISSION).
 */
const PAGE_OWNER_ONLY = ['budget.php'];

/** Ist die angemeldete Person die Besitzerin der Webseite? = das erste/älteste Administrator-Konto (auth_account(), wie bei der Ersteinrichtung angelegt) */
function page_is_site_owner(?array $u = null): bool {
    $u = $u ?? current_user();
    if (!$u) return false;
    try { $o = auth_account(); } catch (Throwable $e) { return false; }
    return $o !== null && (int)$o['id'] === (int)$u['id'];
}

/** Seiten, die nie im Register auftauchen (Hilfsdateien) */
const PAGE_IGNORE = ['labelsync.php', 'labels-client.json.php',   // GhostLabels: Schnittstellen
    'ghostsky.php', 'atproto-cb.php', 'atproto-client.json.php',   // nur mit Zugang (gsw_may) bzw. Schnittstellen – nie im Register, Menü oder in der Suche
    'index.php', 'events.php', 'event.php', 'nexusclubs.php', 'twitchext.php', 'nexuswiki.php', 'wiki.php', 'dashboard.php', 'p.php', 'page.php', 'preview.php', 'vrcx.php', 'widgets.php', 'client.php', 'cron.php',
    // Schnittstellen (keine Seiten): App-APIs, Anmeldung, Sitzungs-Wächter
    'auth-discord.php', 'auth-telegram.php', 'webauthn.php', 'd2auth.php', 'd2chat.php', 'nexuspulse.php', 'nexuslic.php', 'nexusacct.php', 'nexuschat.php', 'gchatapi.php', 'gchat.php', 'gchat-einlass.php', 'gchat-gate.php', 'nexuscomm.php', 'nexuswarn.php', 'toyrelay.php', 'bann.php', 'passwort-neu.php', 'konto-zurueck.php', 'session.php', 'nexusdeck.php', 'search-gate.php', 'vip.php', 'kofi.php', 'media.php',
    // 6.6: eigene Bereiche (im Menü fest bzw. persönlich)
    'me.php', 'u.php', 'search.php', 'downloads.php', 'offline.php',
    // interne Seiten (Anmeldung für Fremd-Apps, Entwickler, Themes, Übersetzen, Föderation, 404, Status) – direkt erreichbar, aber nicht im Menü
    'oauth.php', 'mcpconn.php', 'dev.php', 'themes.php', 'uebersetzen.php', 'fed.php', 'go.php', 'status.php', 'errors.php',
    // GhostPlaner – Bahn: noch nicht im Menü (kommt mit dem Planer)
    'bahn.php',
    // 9.x: Discord-Zentrale + Bot-Dashboard sind ein Menüpunkt „Discord“ (discord.php); botdash.php bleibt als Anmelde-Schritt, botapi.php ist die Bot-Schnittstelle
    'botdash.php', 'botapi.php',
    // 9.4: 🔞 18+-Zentrale (Daten & Ein-Klick-Privat, Regeln) – nie im öffentlichen Menü, erreichbar aus App, Nexus Web und Bot
    'daten18.php', 'regeln18.php', 'alter18.php', 'auszeit18.php', 'darkroom-gate.php', 'strip.php', 'stripapi.php', 'chat18.php', 'g18.php', 'g18api.php', 'g18live.php',   // alter18.php: 18+ per Ausweis-Kopie (Prüfung durch Besitzerin oder RootAdmin), verlinkt aus Mein Bereich → Verified 18+   // darkroom-gate.php: Einlass in den 🔞 Darkroom (darkroom.<domain>, inc/modules/darkroom.php)
    // Besitzerin 2026-12-07: die frühere 18+-Galerie ist jetzt „Medien“ (medien.php, Schalter SFW/NSFW) – nsfw.php leitet nur noch weiter
    'nsfw.php',
    // alte Adresse des Con-Rechners (leitet auf planer.php um)
    'conplan.php',
    // Aufruf der Kurzlinks (GhostLinks)
    'l.php',
    // Startseite einer zweiten Mail-Domain (nur über deren nginx-Block)
    'mailstart.php',
    // Persönliche Seite der Besitzerin: nie im Register, Menü oder in der Suche (auch wenn öffentlich geschaltet)
    'loona.php',
    // Schnittstellen ohne eigene Seite (Besitzerin 2026-12-07: „einsortieren“): Admin-App, Profilbilder, Mail-Anmeldung/-Einrichtung
    'adminapi.php', 'avatar.php', 'avatar-mail.php', 'mailauth.php', 'mailconfig.php', 'matrixwk.php', 'ghostext.php',
    // 🛠 GhostChat-Admin: Einlass zu Synapse Admin auf chat.<domain> (nur RootAdmins, inc/modules/chatadmin.php)
    'chatadmin-gate.php',
    // weitere Schnittstellen ohne eigene Seite (Gast-Test 2026-12-30: „Freigabe Ablage“ stand im Menü)
    'freigabe-ablage.php', 'nexusalbum.php', 'sozapi.php', 'sperre.php'];

/** Umbenannte Dateien: alter Name => neuer Name (Einstellungen der Kachel bleiben erhalten) */
/** Umbenannte Seiten (alter Dateiname → neuer): das Seitenregister zieht Titel, Zugriff und Reihenfolge mit. con.php → conplan.php: „con“ ist unter Windows reserviert. */
const PAGE_RENAMES = ['vrcx.php' => 'nexus.php', 'con.php' => 'planer.php', 'conplan.php' => 'planer.php'];

function page_category_id(string $name): int {
    $db = site_db();
    $st = $db->prepare('SELECT id FROM page_categories WHERE name = ?');
    $st->execute([$name]);
    $id = $st->fetchColumn();
    if ($id) return (int)$id;
    $icons = ['Link-Hubs' => '🔗', 'Planung' => '🗓️', 'Finanzen' => '💶', 'System' => '⚙️', 'Eigene Seiten' => '✨', 'Weitere Seiten' => '📁', 'Community' => '🥽'];
    $db->prepare('INSERT INTO page_categories (name, icon, sort) VALUES (?, ?, ?)')->execute([$name, $icons[$name] ?? '📁', (int)$db->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM page_categories')->fetchColumn()]);
    return (int)$db->lastInsertId();
}

/**
 * Register mit den Dateien im Ordner abgleichen: neue Dateien eintragen, gelöschte entfernen.
 * Läuft bei jedem Index- und Admin-Aufruf (schnell, nur ein Verzeichnis-Scan).
 */
function pages_sync(): void {
    $db = site_db();
    $root = APP_ROOT;
    $files = [];
    foreach (scandir($root) as $f) {
        if ($f[0] === '.' || in_array($f, PAGE_IGNORE, true) || !is_file("$root/$f")) continue;
        if (!preg_match('/\.(php|html?)$/i', $f)) continue;
        $files[] = $f;
    }
    foreach (PAGE_RENAMES as $old => $new) {
        if (!is_file("$root/$new")) continue;
        $exists = $db->prepare('SELECT 1 FROM pages WHERE slug = ?');
        $exists->execute([$new]);
        if (!$exists->fetchColumn()) $db->prepare("UPDATE pages SET slug = ? WHERE slug = ? AND kind = 'file'")->execute([$new, $old]);
        if (isset(PAGE_DEFAULTS[$new])) {
            $db->prepare("UPDATE pages SET title = ?, description = ? WHERE slug = ? AND title IN ('VRCX', 'VRCX Lite')")->execute([PAGE_DEFAULTS[$new][0], PAGE_DEFAULTS[$new][2], $new]);
        }
    }
    // Con-Rechner → GhostPlaner: Titel und Beschreibung nur, wenn noch der alte Standard dasteht
    $db->prepare("UPDATE pages SET title = ? WHERE slug = 'planer.php' AND kind = 'file' AND title = 'Con-Rechner'")->execute([PAGE_DEFAULTS['planer.php'][0]]);
    $db->prepare("UPDATE pages SET description = ? WHERE slug = 'planer.php' AND kind = 'file' AND description = 'Budget & Planung für Conventions'")->execute([PAGE_DEFAULTS['planer.php'][2]]);
    // alte, automatisch erzeugte Titel der Roadmap (aus <title>) einmal auf den Standard bringen. „📄“ als HEX verglichen: MySQL hält sonst
    // je nach Sortierung alle Emojis für gleich und überschriebe eigene Titel
    $db->prepare("UPDATE pages SET title = ?, icon = ?, description = ?, category_id = COALESCE(?, category_id) WHERE slug = 'Roadmap.php' AND kind = 'file' AND HEX(icon) = 'F09F9384'")
       ->execute([PAGE_DEFAULTS['Roadmap.php'][0], PAGE_DEFAULTS['Roadmap.php'][1], PAGE_DEFAULTS['Roadmap.php'][2], is_file(APP_ROOT . '/Roadmap.php') ? page_category_id('Community') : null]);
    // Discord-Zentrale → „Discord“ (einmal; vom Admin selbst vergebene Titel bleiben)
    $db->prepare("UPDATE pages SET title = ?, icon = ?, description = ? WHERE slug = 'discord.php' AND kind = 'file' AND title = 'Discord-Zentrale'")
       ->execute([PAGE_DEFAULTS['discord.php'][0], PAGE_DEFAULTS['discord.php'][1], PAGE_DEFAULTS['discord.php'][2]]);
    $known = $db->query("SELECT slug FROM pages WHERE kind = 'file'")->fetchAll(PDO::FETCH_COLUMN);
    $first_run = !$known;
    $ins = $db->prepare("INSERT INTO pages (slug, kind, title, description, icon, category_id, sort, access) VALUES (?, 'file', ?, ?, ?, ?, ?, ?)");
    foreach ($files as $f) {
        if (in_array($f, $known, true)) continue;
        $name = pathinfo($f, PATHINFO_FILENAME);
        $sort = preg_match('/^(\d+)/', $name, $m) ? (int)$m[1] : 500;
        if (isset(PAGE_DEFAULTS[$f])) {
            [$title, $icon, $desc, $cat, $access] = PAGE_DEFAULTS[$f];
            $sort = (array_search($f, array_keys(PAGE_DEFAULTS), true) + 1) * 10;
        } else {
            $title = ucwords(str_replace(['_', '-'], ' ', preg_replace('/^\d+[\s_\-]*/', '', $name)));
            if (preg_match('#<title>(.*?)</title>#is', (string)file_get_contents("$root/$f"), $m)) $title = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')) ?: $title;
            [$icon, $desc, $cat, $access] = ['📄', '', 'Weitere Seiten', 'public'];
        }
        $ins->execute([$f, $title, $desc, $icon, page_category_id($cat), $sort, $access]);
    }
    // Besitzerin 2026-12-30: vier Seiten einmalig für Gäste öffnen (danach gilt wieder, was in der Seitenverwaltung steht)
    if (setting('pages_guest_open', '0') !== '1') {
        $open = $db->prepare("UPDATE pages SET access = 'public', allowed_roles = '' WHERE slug = ? AND kind = 'file'");
        foreach (PAGE_GUEST_OPEN as $f) $open->execute([$f]);
        set_setting('pages_guest_open', '1');
    }
    $gone = array_diff($known, $files);
    if ($gone) {
        $del = $db->prepare("DELETE FROM pages WHERE kind = 'file' AND slug = ?");
        foreach ($gone as $g) $del->execute([$g]);
    }
    if ($first_run) {
        // Kategorien in sinnvolle Reihenfolge bringen
        foreach (['Link-Hubs', 'Planung', 'Community', 'Finanzen', 'Eigene Seiten', 'Weitere Seiten', 'System'] as $i => $n) {
            $db->prepare('UPDATE page_categories SET sort = ? WHERE name = ?')->execute([$i, $n]);
        }
    }
}

function page_categories(): array {
    return site_db()->query('SELECT * FROM page_categories ORDER BY sort, name')->fetchAll();
}

function page_get(string $slug): ?array {
    $st = site_db()->prepare('SELECT * FROM pages WHERE slug = ?');
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

function page_get_by_id(int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM pages WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Kategorie „nur für Angemeldete“ (Spalte bei Bedarf anlegen) */
function page_cat_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('cat_members_schema', '0') === '1') return;
    try { if (!in_array('members_only', db_columns(site_db(), 'page_categories'), true)) site_db()->exec('ALTER TABLE page_categories ADD COLUMN members_only INTEGER NOT NULL DEFAULT 0'); } catch (Throwable $e) { return; }
    set_setting('cat_members_schema', '1');
}

/** Ziel-Adresse einer Seite */
function page_href(array $p): string {
    if ($p['kind'] === 'file') return PAGE_MERGED[$p['slug']] ?? $p['slug'];
    if ($p['template'] === 'external') return $p['url'];
    return 'page.php?p=' . rawurlencode($p['slug']);
}

/** Kategorie „Nur für Angemeldete“? Einmal je Aufruf geladen ($fresh = neu lesen, z. B. in Tests). */
function page_cat_closed(int $id, bool $fresh = false): bool {
    static $closed = null;
    if ($fresh || $closed === null) {
        page_cat_schema();
        try { $closed = array_fill_keys(array_map('intval', site_db()->query('SELECT id FROM page_categories WHERE members_only = 1')->fetchAll(PDO::FETCH_COLUMN)), true); }
        catch (Throwable $e) { $closed = []; }   // Spalte noch nicht da
    }
    return isset($closed[$id]);
}
/** Für Gäste durch ihre Kategorie gesperrt? (nie für bekannte Personen – auch nicht über einen API-Schlüssel ohne Sitzung – und nie für die fest offenen Seiten) */
function page_guest_closed(array $p): bool {
    if (is_logged_in() || !empty($GLOBALS['__wa_user']) || page_always_public($p)) return false;
    if (($p['kind'] ?? '') === 'file' && in_array($p['slug'] ?? '', PAGE_GUEST_OPEN, true)) return false;
    return page_cat_closed((int)($p['category_id'] ?? 0));
}
/** Aufgegangene Seite (furry.php …): Links nur zeigen, wenn sie selbst UND die Seite, in der sie steckt, offen sind */
function page_merged_open(array $p): bool {
    if (!page_is_merged($p) || !page_access_ok($p) || page_guest_closed($p)) return false;
    $t = page_get((string)strtok(PAGE_MERGED[$p['slug']], '#'));
    return $t !== null && page_access_ok($t) && !page_guest_closed($t);
}

/** Darf der aktuelle Benutzer die Seite im Index sehen? (Gäste sehen geschützte Seiten mit Schloss) */
/** Ist die Seite in eine andere aufgegangen (z. B. furry.php im Furry Hub)? Ihre Link-Daten zählen für Suche/Dashboard weiter. */
function page_is_merged(array $p): bool {
    return ($p['kind'] ?? '') === 'file' && isset(PAGE_MERGED[$p['slug'] ?? '']);
}

/** Anzeigename der Seite, in der eine aufgegangene Seite jetzt steckt (für „Link · …“ in Suche und Dashboard) */
function page_merged_label(array $p): string {
    return ['furry.php' => 'Furry Hub', '3hueter-Zentrale.php' => 'D2 Nexus'][$p['slug'] ?? ''] ?? (string)($p['title'] ?? '');
}

function page_visible_in_index(array $p, bool $edit_mode, bool $ignoreCat = false): bool {   // $ignoreCat: auch Seiten aus Mitglieder-Kategorien (Aufrufer zeigt sie mit Schloss)
    if (page_is_merged($p)) return false;   // eigener Eintrag entfällt – die Zielseite (Furry Hub, D2 Nexus) zeigt die Inhalte
    if ($edit_mode) return true;
    if ($p['hidden']) return false;
    if (($p['kind'] ?? '') === 'file' && ($p['slug'] ?? '') === 'live.php') {   // 📺 GhostLive: nur anbieten, wenn der Dienst eingerichtet ist
        require_once __DIR__ . '/../modules/ghostlive.php';
        if (!glive_installed()) return false;
    }
    if (($p['kind'] ?? '') === 'file' && ($p['slug'] ?? '') === 'labels.php') {   // GhostLabels: nur anbieten, wenn eingerichtet
        require_once __DIR__ . '/../modules/ghostlabels.php';
        if (!lbl_conf()) return false;
    }
    if (($p['kind'] ?? '') === 'file' && in_array($p['slug'] ?? '', PAGE_OWNER_ONLY, true) && !page_is_site_owner()) return false;   // private Seiten der Besitzerin
    if (($p['kind'] ?? '') === 'file' && isset(PAGE_REQUIRES_EXT[$p['slug'] ?? ''])) {   // Zusatzmodul fehlt → Seite nicht anbieten
        require_once __DIR__ . '/../modules/ext.php';
        if (!ext_present(PAGE_REQUIRES_EXT[$p['slug']])) return false;
    }
    if (!$ignoreCat && page_guest_closed($p)) return false;
    if (!is_logged_in() && !empty($GLOBALS['__wa_user']) && $p['access'] === 'members') return true;   // API-Schlüssel = bekannte Person, kein Gast
    if (!is_logged_in()) return !in_array($p['access'], ['roles', 'members'], true);   // Gäste: öffentliche + "nur angemeldet" (mit Schloss); „unsichtbar“ und Mitglieder-Kategorien gar nicht
    if (!page_access_ok($p)) return false;
    $perm = PAGE_REQUIRED_PERMISSION[$p['slug']] ?? null;
    return !$perm || can($perm);
}

/** Adressen der Seiten, die für Gäste unsichtbar sind („members“ bzw. „roles“) – für fest eingebaute Verweise (Menü, Suche, Startseite). Pflichtseiten nie. */
function page_guest_hidden_hrefs(): array {
    $out = [];
    try {
        foreach (site_db()->query("SELECT * FROM pages WHERE access IN ('members', 'roles')")->fetchAll() as $p)
            if (!page_always_public($p)) $out[page_href($p)] = true;
    } catch (Throwable $e) { /* Seitenverwaltung nicht verfügbar */ }
    return $out;
}
/** Führt $href (auch mit ?… oder #…) auf eine für Gäste unsichtbare Seite? $hidden = page_guest_hidden_hrefs() */
function page_href_hidden(string $href, array $hidden): bool {
    return isset($hidden[$href]) || isset($hidden[(string)strtok($href, '?#')]);
}

/** Aus einem Titel eine URL-taugliche Kennung machen */
function page_slugify(string $title): string {
    $s = mb_strtolower(trim($title));
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    $s = $s !== '' ? mb_substr($s, 0, 48) : 'seite';
    $base = $s;
    $i = 2;
    while (page_get($s) || is_file(APP_ROOT . '/' . $s)) $s = $base . '-' . $i++;
    return $s;
}

/** Formularfelder -> Seiten-Datensatz (für Anlegen und Bearbeiten) */
function page_fields_from_post(array $p, ?array $existing = null): array {
    $title = mb_substr(trim($p['title'] ?? ''), 0, 80);
    if ($title === '') throw new InvalidArgumentException('Bitte einen Titel eingeben.');
    $access = array_key_exists($p['access'] ?? '', PAGE_ACCESS) ? $p['access'] : 'public';
    $roles = array_map('intval', (array)($p['roles'] ?? []));
    if ($access === 'roles' && !$roles) throw new InvalidArgumentException('Bitte mindestens eine Rolle auswählen (Administratoren haben immer Zugriff).');
    $cat = (int)($p['category_id'] ?? 0);
    $f = [
        'title' => $title,
        'description' => mb_substr(trim($p['description'] ?? ''), 0, 240),
        'icon' => mb_substr(trim($p['icon'] ?? ''), 0, 4),
        'category_id' => $cat > 0 ? $cat : null,
        'access' => $access,
        'allowed_roles' => $access === 'roles' ? implode(',', array_unique($roles)) : '',
        'hidden' => !empty($p['hidden']) ? 1 : 0,
        'show_live' => !empty($p['show_live']) ? 1 : 0,
    ];
    $template = $existing['template'] ?? ($p['template'] ?? '');
    if (($existing['kind'] ?? 'custom') === 'custom' && $template === 'external') {
        $url = trim($p['url'] ?? '');
        if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
        if (safe_url($url) === '#' || !filter_var($url, FILTER_VALIDATE_URL)) throw new InvalidArgumentException('Bitte eine gültige Adresse (https://…) angeben.');
        $f['url'] = $url;
    }
    return $f;
}

function page_content(array $p): array {
    $c = json_decode($p['content'] ?: '{}', true);
    return is_array($c) ? $c : [];
}

function page_save_content(int $id, array $content): void {
    site_db()->prepare("UPDATE pages SET content = ?, updated_at = datetime('now','localtime') WHERE id = ?")
             ->execute([json_encode($content, JSON_UNESCAPED_UNICODE), $id]);
}

/** Startinhalt neuer Seiten je Vorlage */
function page_template_start(string $template): array {
    require_once __DIR__ . '/templates.php';
    return tpl_call($template, 'start') ?? [];
}

/** Inhalt einer eigenen Seite inkl. Umstellung alter Datenformate */
function page_content_normalized(array $p): array {
    require_once __DIR__ . '/templates.php';
    $c = page_content($p);
    return tpl_call($p['template'], 'normalize', $c, $p) ?? ($c ?: (tpl_call($p['template'], 'start') ?? []));
}

/** Kompatibilität: alte Aufrufe nutzen jetzt den gemeinsamen Formatierer */
function md_inline(string $s): string {
    require_once __DIR__ . '/format.php';
    return format_inline($s);
}

function markdown_to_html(string $md): string {
    require_once __DIR__ . '/format.php';
    return format_text($md);
}
