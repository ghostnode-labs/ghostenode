<?php
/**
 * Zentrale Datenbank der Webseite (SQLite oder MySQL, siehe database.php): Benutzer, Rollen & Rechte, Seiten & Kategorien,
 * Protokoll, Login-Sperren und Einstellungen.
 *
 * SQLite: data/db/site_<zufall>.sqlite – Ordner per .htaccess gesperrt, Dateiname nicht erratbar.
 * Passwörter werden ausschließlich als Hash (password_hash / bcrypt) gespeichert.
 */
require_once __DIR__ . '/common.php';

const SITE_SCHEMA_VERSION = 52;   // 17: Regel-Zentrale, 18: 🛡 GhostVPN, 19: GhostID-Zugang (community.use), 20: 🔞 Ghost18 (E0), 21: öffentliche GhostID-Kennung, 22: 🔞 Ghost18-Tresor (E2), 23: 🔞 Ghost18 Profil/Teilen (E3), 24: 🔞 Ghost18-Fernsteuerung (E5), 25: Regel-Übersetzungen, 26: Anmeldung mit Telegram, 27: 🔞 *** Telegram-Freischaltung, 28: Team-Postfächer, 29: Konto-Schutz (Reifezeit, „Das war ich nicht“), 30: Medien-Ablage, 31: einzelne Rechte je Konto, 32: 🔞 Medien-Quelle aus dem eigenen Speicher, 33: GhostPush, 34: GhostLinks, 35: GhostPush für Mitglieder, 36: GhostTranslate, 37: Medien-Ablage mit Unterordner, 38: Video-Downloader, 39: GhostMedia YouTube-Abos/Sperrliste, 41: GhostPlaner Bahn (40 liegt in einem anderen Zweig), 42: GhostPlaner-Pläne je Konto, 43: Kontolöschung in den Diensten, Sperrfrist für Namen, 44: GhostMedia-Webhooks, 45: GhostBuild-Setups, 46: zweite Mail-Adresse je Konto, 47: GhostLabels, 48: Seiten-Zugriff „members“ speicherbar, 49: GhostTranslate-Wortliste, 50: AT-Protokoll-Verbindungen, 51: AT-Protokoll-Entwürfe und Sende-Stände, 52: GhostSky-Mitteilungen (Merker, GhostPush)

/** Alle Rechte, die Rollen haben können: key => [Beschreibung, Gruppe] */
const PERMISSIONS = [
    'admin.access'           => ['Admin-Zentrale öffnen', 'Verwaltung'],
    'users.view'             => ['Benutzerliste & Login-Verlauf ansehen (ohne Ändern)', 'Verwaltung'],
    'users.manage'           => ['Benutzer anlegen, bearbeiten, sperren & löschen', 'Verwaltung'],
    'roles.manage'           => ['Rollen & Rechte bearbeiten, „Ansicht als Rolle“', 'Verwaltung'],
    'invites.manage'         => ['Einladungscodes für die Selbst-Registrierung erstellen', 'Verwaltung'],
    'pages.manage'           => ['Seiten anlegen, Index sortieren & Kategorien verwalten', 'Verwaltung'],
    'system.manage'          => ['System, Wartungsmodus & Einstellungen', 'Verwaltung'],
    'panel.access'           => ['GhostServers (Pelican): mit der GhostID anmelden + Widget „Gameserver“', 'Verwaltung'],
    'gameserver.approve'     => ['Gameserver- und Speicher-Anträge entscheiden: genehmigen, ablehnen, Genehmigung zurückziehen, Warteliste, Höchstzahl – protokolliert; Standard nur die Admin-Systemrolle (die Besitzerin darf es immer)', 'Verwaltung'],
    'social.access'          => ['GhostSocials (social.<domain>): mit der GhostID anmelden (legt beim ersten Mal ein Konto an) – die Webseite prüft das Recht bei jeder Anmeldung und über die Server-Schnittstelle sozapi.php', 'Verwaltung'],
    'federation.moderate'    => ['GhostSocials: Föderation moderieren (fremde Server sperren/begrenzen, Meldungen) – wirkt nur mit eingerichteter 2FA', 'Verwaltung'],
    'social.moderate'        => ['GhostSocials: Moderator-Rolle in Mastodon (Meldungen, Sperren, Konten prüfen) – gleicht der Root-Agent für verknüpfte Konten ab', 'Verwaltung'],
    'docs.access'            => ['GhostPad (CryptPad, cdocs.<domain>): mit der GhostID anmelden + Widget „Dokumente“ – Inhalte Ende-zu-Ende-verschlüsselt, GhostNode kann sie nicht lesen', 'Community'],
    'cloud.access'           => ['GhostCloud (Nextcloud, cloud.<domain>): mit der GhostID anmelden – Dateien, Kalender, Kontakte (legt beim ersten Mal ein Nextcloud-Konto an – Kennung = Konto-Nummer, angezeigt der GhostNode-Name –, nie mit Admin-Rechten; ohne Recht wird es deaktiviert). Ist Office an, gehört GhostDocs dazu (docs.<domain>, Server verarbeitet die Dokumente lesbar)', 'Community'],
    'pixelfed.access'        => ['GhostPictures (Pixelfed, pixel.<domain>): mit der GhostID anmelden (legt beim ersten Mal ein Pixelfed-Konto an – Kennung = Konto-Nummer) – jugendfrei, nie mit Admin-Rechten; ohne Recht wird das Konto dort deaktiviert', 'Community'],
    'chat.access'            => ['GhostChat (Matrix-Chat, chat.<domain>): mit der GhostID anmelden (legt beim ersten Mal ein Chat-Konto @name:<domain> an – Kennung = Konto-Nummer) – Gruppenchats und Direktnachrichten, Ende-zu-Ende-verschlüsselt, jugendfrei, nie mit Admin-Rechten; ohne Recht wird das Konto dort gesperrt', 'Community'],
    'chat.create'            => ['GhostChat: Räume und Spaces erstellen (Direktnachrichten gehen auch ohne) – kommt nie automatisch, auch nicht über Admin-Rollen oder RootAdmin; nur die Besitzerin hat es immer und schaltet es je Rolle an. Ohne Recht lehnt der Chat-Server das Anlegen ab', 'Community'],
    'audit.view'             => ['Protokoll ansehen', 'Verwaltung'],
    'audit.export'           => ['Protokoll als CSV exportieren', 'Verwaltung'],
    'announce.manage'        => ['Ankündigungs-Banner für alle setzen', 'Verwaltung'],
    'backup.download'        => ['Backup herunterladen', 'Verwaltung'],
    'database.manage'        => ['Datenbank: MySQL einrichten, Daten umziehen, prüfen & SQL-Sicherung', 'Verwaltung'],
    'database.admin'         => ['Datenbank direkt bearbeiten: phpMyAdmin öffnen (volle Rechte auf die Datenbank der Webseite, protokolliert)', 'Verwaltung'],
    'security.manage'        => ['Sicherheit: Passwort-Richtlinie, IP-Sperren, 2FA zurücksetzen', 'Sicherheit'],
    'zentrale.vpn_pflicht'   => ['GhostVPN-Pflicht für die Zentrale: Mitglieder dieser Rolle mit Rechten der Zentrale öffnen sie nur über ihr eigenes GhostVPN-Gerät (eine Pflicht, kein Recht – wirkt nur, wenn das Häkchen an der Rolle selbst steht; setzt, wer Rollen verwalten darf; protokolliert)', 'Sicherheit'],
    'sessions.manage'        => ['Sitzungen & Geräte aller Benutzer sehen und beenden', 'Sicherheit'],
    'settings.nsfw'          => ['NSFW-Schalter für Besucher bedienen', 'Inhalte'],
    'nsfw.view'              => ['NSFW-Inhalte immer sehen', 'Inhalte'],
    'links.edit'             => ['Links & Kategorien in Link-Hubs bearbeiten', 'Inhalte'],
    'pages.edit'             => ['Inhalte eigener Seiten bearbeiten (Notizen, Checklisten)', 'Inhalte'],
    'feed.edit'              => ['Feed-Quellen verwalten', 'Inhalte'],
    'linkcheck.run'          => ['Link-Check starten', 'Inhalte'],
    'widgets.manage'         => ['Startseiten-Widgets hinzufügen, anordnen & einstellen', 'Inhalte'],
    'ghostlinks.create'      => ['GhostLinks: eigene Kurzlinks anlegen und verwalten (links.php) – kommt nie von selbst über Systemrollen; Besitzerin/RootAdmin vergeben es einzeln oder je Rolle', 'Community'],
    'labels.manage'          => ['GhostLabels moderieren (Zentrale): Pause, Konten für neue Abzeichen sperren, Abzeichen entziehen, Protokoll – nur mit Zwei-Faktor-Anmeldung, protokolliert', 'Community'],
    'labels.flausch'         => ['GhostLabels: das Abzeichen „Flauschbande“ vergeben und entziehen (mit Zustimmung der Person) – nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle', 'Community'],
    'ghosttranslate.use'     => ['GhostTranslate (uebersetzer.php): Texte übersetzen – nur, was man selbst abschickt; gemeinsames Zeichenkontingent mit Tagesgrenze', 'Community'],
    'ghosttranslate.manage'  => ['GhostTranslate verwalten (Zentrale): ein- und ausschalten, Monats- und Tagesgrenze, Zwischenspeicher, Verbrauch – nie der Schlüssel, protokolliert', 'Community'],
    'planer.use'             => ['GhostPlaner nutzen: eigene Pläne, Kosten, Aufgaben und Bahn-Suche', 'Community'],
    'grauzone.gruppe'        => ['Voraussetzung für alle Grauzonen-Werkzeuge. Allein schaltet sie nichts frei.', 'Community'],
    'search.use'             => ['GhostSearch: eigene Suche (search.<domain>) – nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle und nie von selbst für RootAdmins', 'Community'],
    'media.dl_twitch'        => ['Video-Downloader: Twitch-VODs und Clips herunterladen – nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle und nie von selbst für RootAdmins', 'Community'],
    'media.dl_youtube'       => ['Video-Downloader: YouTube-Videos herunterladen (nur frei lizenzierte oder von Kanälen mit Erlaubnis) – nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle und nie von selbst für RootAdmins', 'Community'],
    'media.webhook'          => ['GhostMedia: Bilder an eigene Discord-Webhooks senden – nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle und nie von selbst für RootAdmins', 'Community'],
    'medien.ghostsky18'      => ['GhostMedia: Bluesky in der Galerie ansehen (nur ansehen) – wirkt nur zusammen mit dem vollen 18+-Tor; nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle und nie von selbst für RootAdmins', 'Community'],
    'downloads.admin'        => ['Admin-Werkzeuge im Marktplatz herunterladen – nur Besitzerin und RootAdmin von selbst, sonst als Einzelfreigabe je Konto, nie über eine Rolle', 'Community'],
    'downloads.extra'        => ['Weitere Werkzeuge im Marktplatz herunterladen – nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle und nie von selbst für RootAdmins', 'Community'],
    'ghostlinks.manage'      => ['GhostLinks moderieren (Zentrale): Meldungen, Links und Konten sperren, Ziele freigeben, Sperrliste – nur mit Zwei-Faktor-Anmeldung, protokolliert', 'Community'],
    'live.stream'            => ['GhostLive (live.php): selbst live senden – Sendefenster öffnen und Stream-Schlüssel holen (nur mit Zwei-Faktor-Anmeldung). Nur einzeln je Konto, nie über Rollen; nur Besitzerin/RootAdmin vergeben es', 'Community'],
    'live.moderate'          => ['GhostLive moderieren (Zentrale): laufende Sendung beenden und Not-Stopp – nur mit Zwei-Faktor-Anmeldung, protokolliert', 'Community'],
    'media.browse'           => ['Medien (medien.php): Favoriten, gespeicherte Suchen und eigene Listen – stöbern geht auch ohne Anmeldung', 'Inhalte'],
    'nsfw.browse'            => ['NSFW-Galerie (e621, Rule34, Danbooru …) öffnen – nur für Volljährige', 'Inhalte'],
    'darkroom.access'        => ['18+ GhostStrip (Darkroom, darkroom.<domain>, zweite Pixelfed-Instanz): durchs Tor + „Mit GhostID anmelden“ – nur zusammen mit Verified 18+ (das Recht allein reicht nie), vergibt nur die Besitzerin; Not-Aus sperrt sofort; bei Sperre „weich“ (schaltet nur die Besitzerin) nicht nötig – Verified 18+ + Zwei-Faktor bleiben Pflicht', 'Inhalte'],
    'medien.storagebox'      => ['Storagebox-Galerie: die eigene Ablage der Besitzerin in der 18+-Galerie ansehen (nur lesen) – wirkt nur zusätzlich zum vollen 18+-Tor (Verified 18+, NSFW an, kein Not-Aus, kein Ein-Klick-Privat); vergibt und entzieht nur RootAdmin', 'Inhalte'],
    'medien.telegram'        => ['Telegram-Medien: ausgewählte Kanäle des eigenen Kontos der Besitzerin in GhostMedia ansehen (nur lesen) – nur als Einzelfreigabe der Besitzerin je Konto, nie über eine Rolle und nie von selbst für RootAdmins', 'Community'],
    'adult.moderate'         => ['18+-Moderator: 18+-Räume (GhostStrip Chat) moderieren und Voraussetzung für alle 18+-Verwaltungsaktionen der Zentrale – wirkt nur mit eigenem gültigem Verified 18+ (automatisch oder manuell durch die Besitzerin) und ohne Not-Aus; vergibt und entzieht nur RootAdmin (Besitzerin 2026-12-19). Aktionen der Besitzerin (manuelle Verified-18+/18++-Vergabe, 18+-Regeln, Not-Aus aufheben) bleiben ihr vorbehalten', 'Inhalte'],
    'chat18.moderate'        => ['GhostStrip Chat (18+-Räume in GhostChat) moderieren: hinauswerfen, bannen, Nachrichten löschen – wirkt nur, wenn das Konto selbst durchs Darkroom-Tor kommt (Verified 18+, Zwei-Faktor) und den Räumen zugestimmt hat; nie einladen (das macht nur das System-Konto), vergibt nur die Besitzerin', 'Inhalte'],
    'countdown.edit'         => ['Countdowns bearbeiten', 'Kalender'],
    'calendar.edit'          => ['Kalender-Termine anlegen & bearbeiten', 'Kalender'],
    'calendar.private'       => ['Private Kalender-Termine sehen', 'Kalender'],
    'calendar.subscriptions' => ['Kalender-Abos & Handy-Abo-Links verwalten', 'Kalender'],
    'budget.access'          => ['Budget & Bank-Sync', 'Finanzen'],
    'con.access'             => ['Con-Rechner', 'Finanzen'],
    'vrcx.access'            => ['VRC Nexus: eigenes VRChat-Konto verbinden (Freunde, Welten, Avatare, Gruppen)', 'Community'],
    'push.use'               => ['GhostPush: eigene Benachrichtigungen auf den eigenen Geräten (Browser oder ntfy-App, höchstens 5) – nur neutrale Texte, nie 18+', 'Community'],
    'community.use'          => ['GhostCommunity mit der GhostID nutzen: GhostProfile, Folgen, Gemerkt, Blockieren, Clubs & Events – ohne VRChat, nie 18+', 'Community'],
    'vrcgroup.moderate'      => ['VRChat-Gruppe (GhostNode-Gruppenkonto): Beitrittsanfragen annehmen/ablehnen, Mitglieder entfernen, Listen und Gruppen-Protokoll ansehen – jede Aktion bestätigt und protokolliert; An-/Abmelden und Kriterien nur die Besitzerin', 'Community'],
    'vrcgroup.ban'           => ['VRChat-Gruppe (GhostNode-Gruppenkonto): Personen in der Gruppe bannen und entbannen (bestätigt, protokolliert)', 'Community'],
    'discord.manage'         => ['Discord: Einstellungen des früheren Website-Bots in den GhostNode-Bot übernehmen, aus VRC Nexus teilen, 18+-Not-Aus für den Bot', 'Community'],
    'furhub.moderate'        => ['Furry Hub: Pfotenabdrücke & Community-Sonas moderieren', 'Community'],
    'posters.view'           => ['VRChat-Poster: Slots & Bilder für Angemeldete ansehen', 'Poster'],
    'posters.upload'         => ['VRChat-Poster: eigene Slots anlegen & Bilder hochladen (Browser, Bildlink, FTP)', 'Poster'],
    'posters.edit'           => ['VRChat-Poster: Slots einstellen, aktives Bild & Poster-URL ändern, Bilder bearbeiten/löschen, Freigaben vergeben', 'Poster'],
    'posters.manage'         => ['VRChat-Poster: alle Slots aller Benutzer verwalten + Admin-Einstellungen', 'Poster'],
    'roadmap.edit'           => ['Roadmap: Status der Punkte ändern (Geplant / In Arbeit / Erledigt)', 'Inhalte'],
    'vip.manage'             => ['VIP-Listen für VRChat-Welten: Listen & Einträge, Ko-fi-Webhook, Gist-Spiegel', 'Poster'],
    'market.submit'          => ['Plugin-Marktplatz: eigene VRC-Nexus-Plugins einreichen und aktualisieren', 'Marktplatz'],
    'market.sell'            => ['Im Marktplatz verkaufen: Verkaufs-Angebote in der Asset-Sammlung eintragen – vergeben automatisch über das VRChat-Abzeichen „Verkäufer in der Creator-Economy“ (verbundenes Konto) oder vom Team; nicht Teil von VIP', 'Marktplatz'],
    'market.manage'          => ['Marktplatz: Plugins, Themes, Automationen, Szenen und Assets prüfen, freigeben, ablehnen, löschen; Meldungen bearbeiten', 'Marktplatz'],
    'nexus.age'              => ['Nexus: „Verified 18+“ entziehen (vergeben nur die Person selbst auf ihrem Profil – Ausnahme: die Besitzerin manuell mit Passwort + 2FA; protokolliert)', 'Community'],
    'nexus.community'        => ['Nexus-Community verwalten: Beiträge, Profile, Weltbeschreibungen, Statistik', 'Community'],
    'licenses.manage'        => ['Nexus-Lizenzen & Tags: Schlüssel ausstellen, verlängern, sperren, Tags ändern, Protokoll & CSV-Export', 'Community'],
    'voice.admin'            => ['Sprachräume (Voice 2.0) verwalten: Kanäle, Sichtbarkeit, Standardwerte, Server-Einstellungen, Tokens – und in der App alle Kanäle sehen (18+ nur mit eigener Freigabe)', 'Community'],
    'avatarbases.moderate'   => ['Avatar-Basen: Vorschläge für die Community-Datenbank prüfen, freigeben, ablehnen, ausblenden, bearbeiten, Meldungen und JSON-Import/-Export – protokolliert', 'Community'],
    'collab.moderate'        => ['Kollab-Suche moderieren: gemeldete Gesuche prüfen, ausblenden, freigeben & löschen', 'Community'],
    'newsletter.manage'      => ['Creator-Newsletter: Ausgaben schreiben, Vorschau, Testmail, Versand starten/anhalten, Versand-Protokoll & Einstellungen', 'Inhalte'],
    'voice.moderate'         => ['Sprachräume moderieren: in allen Kanälen stumm schalten, verschieben, hinauswerfen', 'Community'],
    'creator.page'           => ['Creator: eigene Creator-Seite (Portfolio, Aufträge, Warteliste, Shop-Links, Statistik) und Angebote im Auftrags-Board', 'Creator'],
    'creator.moderate'       => ['Creator: Meldungen bearbeiten, Creator-Seiten, Bilder, Aufträge und Angebote ausblenden, Konten sperren, Einstellungen', 'Creator'],
    'creator.verify'         => ['Creator: Verifizierungs-Anträge prüfen (freigeben, ablehnen) und Abzeichen entziehen – jede Entscheidung wird protokolliert', 'Creator'],
    'contests.create'        => ['Wettbewerbe & Game-Jams: eigene anlegen, bearbeiten und deren Einreichungen/Stimmen moderieren', 'Community'],
    'contests.manage'        => ['Wettbewerbe & Game-Jams: alle verwalten, disqualifizieren, Stimmen ungültig machen, Meldungen & Einstellungen', 'Community'],
    'showcase.edit'          => ['Showcase: wöchentliche Highlights auswählen, ordnen und bearbeiten', 'Community'],
    'tutorials.write'        => ['Tutorials schreiben und zur Prüfung einreichen', 'Community'],
    'archive.manage'         => ['Archiv: Webseiten-Versionshinweise und Ankündigungen schreiben, bearbeiten, ausblenden und löschen', 'Inhalte'],
    'feedback.manage'        => ['Rückmelde-Center: Ideen und Fehlermeldungen prüfen, Status setzen, antworten, Duplikate zusammenführen, ausblenden und löschen', 'Community'],
    'stats.view'             => ['Statistik-Center: zusammengefasste Zahlen (Nutzer, Downloads, Marktplatz, Rückmeldungen, API) ansehen und als CSV exportieren – ohne Einzelpersonen, ohne IP-Adressen', 'Verwaltung'],
    'help.edit'              => ['Hilfe-Wiki: Artikel in allen Sprachen schreiben, Versionen vergleichen und wiederherstellen, Hilfe aus der App importieren', 'Inhalte'],
    'tutorials.review'       => ['Tutorials prüfen, veröffentlichen, ablehnen und zurückziehen + Kategorien', 'Community'],
    'spaces.manage'          => ['Community-Räume (Dienst für fremde Gruppen/Clubs): Dienst einschalten, Grenzen, Räume sperren/entsperren, Missbrauchs-Meldungen – ohne Zugriff auf Mitglieder und Inhalte der Räume', 'Community'],
    'automod.review'         => ['Automatische Moderation der Webseite: markierte Inhalte (Rückmeldungen, Profiltexte) prüfen – freigeben, ablehnen, Einsprüche entscheiden', 'Community'],
    'upload.moderate'        => ['GhostDrop moderieren: gemeldete Dateien prüfen, sperren (451), freigeben, löschen (410) und Konten vom Hochladen ausschließen – protokolliert', 'Community'],
    'avatars.moderate'       => ['Profilbilder moderieren: gemeldete Bilder prüfen und entfernen (zurück auf den Geistling, Grund Pflicht, protokolliert)', 'Community'],
    'automod.manage'         => ['Automatische Moderation der Webseite: Regeln einstellen (Wortliste, Links, Spam, Raten-Ausreißer, Meldeschwelle)', 'Community'],
    'mail.send'              => ['Mailserver: aus dem Postfach E-Mails nach außen schreiben und beantworten (Absender nur die eigene Adresse, höchstens 10 Empfänger je Mail und 50 am Tag, protokolliert)', 'Community'],
    'mail.webmail'           => ['Webmail: Postfach unter mail.<domain> mit „Mit GhostID anmelden“ öffnen – mit Mailcow: SOGo mit Kalender und Kontakten, sonst Roundcube (ohne eigenes Passwort; Senden braucht zusätzlich mail.send)', 'Community'],
    'mail.admin'             => ['Admin-Postfach: gemeinsames Postfach für contact@, admin@, mail@, postmaster@ und abuse@ lesen und beantworten (Mailcow-Freigabe), die Mailcow-Verwaltung öffnen, Team-Postfächer lesen und GhostMail-Postfach-Anträge der Mitglieder entscheiden (genehmigen, ablehnen, sperren – protokolliert)', 'Community'],
    'admin.mail.read'        => ['Team-Postfächer lesen (contact@, info@, support@, webmaster@, admin@, postmaster@, abuse@, hostmaster@, security@) – im Postfach der Webseite umschaltbar, gemeinsamer Stand (gelesen, Stern, Spam, Papierkorb) für alle mit dem Recht; nur mit Zwei-Faktor-Anmeldung, Löschen/Spam/Papierkorb leeren protokolliert', 'Verwaltung'],
    'admin.mail.write'       => ['Team-Postfächer: schreiben und antworten als contact@ … (Absender „GhostNode Team“, zählt zur eigenen Tagesgrenze von 50 Empfängern; enthält das Lesen) – nur mit Zwei-Faktor-Anmeldung, jede gesendete Mail protokolliert', 'Verwaltung'],
    'bans.manage'            => ['Banne & Sperren: Personen dauerhaft bannen oder zeitlich sperren (Webseite, Discord, VRChat/Nexus, Mastodon, verknüpfte Zweitkonten), ändern, aufheben, Einsprüche – Besitzerin geschützt, Admins nur durch Admins, protokolliert', 'Sicherheit'],
    'status.manage'          => ['Status-Seite: Hinweise zu Störungen und Wartungen schreiben, ändern, erledigen (erbt jede Rolle mit „System“; protokolliert)', 'Verwaltung'],
    'server.actions'         => ['Claude-Konnektor „Server-Aktionen“: Server über Claude lesen (Prüfung, Dienste, Protokolle) und Änderungen anfragen – wirkt NUR für die Besitzerin, jede Änderung erst nach ihrer Freigabe in der Admin-App, protokolliert', 'Verwaltung'],
    'mail.mcp'               => ['Claude-Konnektor „GhostMail“: das EIGENE mailcow-Postfach über Claude lesen, durchsuchen und Antwort-Entwürfe anlegen (nie senden, nie fremde oder geteilte Postfächer) – braucht ein eigenes Postfach, Zustimmung nur mit 2FA, protokolliert', 'Community'],
    'gamehub.moderate'       => ['GhostGames: Cheats & Codes der Community prüfen (freigeben, ablehnen, gemeldete Beiträge) – nur Einzelspieler/Offline-Texte, protokolliert', 'Community'],
    'movie.manage'           => ['GhostMovie: Datenquelle (TMDB) prüfen, Zwischenspeicher leeren und bereinigen, Schalter der Film-/Serien-Seite – nie 18+, protokolliert', 'Community'],
    'rules.manage'           => ['Regel-Zentrale: allgemeine Regeln und Ergänzungen je Dienst (Webseite, GhostSocials, GhostPictures, GhostChat, GhostBot) bearbeiten, Versionen zurückholen und an die Dienste verteilen – nur jugendfreie Regeln; 18+-Regeln bearbeitet nur die Besitzerin (Passwort + 2FA), protokolliert', 'Inhalte'],
    'instagram.manage'       => ['Instagram (optionales Modul): Beiträge aus Postern, Events und Releases erstellen und senden, Auto-Post, Pause, Kommentare lesen/beantworten/ausblenden – nie 18+, protokolliert', 'Inhalte'],
    'ghost18.use'            => ['Ghost18 (g18.php): den 18+-Bereich der Webseite öffnen – nur zusammen mit Verified 18+, Zwei-Faktor bzw. eigenem GhostVPN-Gerät und eigenem Opt-in (das Recht allein reicht nie), vergibt nur die Besitzerin; Not-Aus sperrt sofort (außer die Besitzerin); nie Gäste, Dienst- oder Bot-Konten', 'Inhalte'],
    'ghost18.vault_dauerauf'     => ['Ghost18-Tresor „dauerhaft offen (dieses Gerät)“ wählen dürfen statt 2 Stunden – wirkt nur hinter dem Ghost18-Tor (ghost18.use, Verified 18+, Zwei-Faktor, Opt-in), wird bei jedem Aufruf geprüft (Entziehen sperrt den gespeicherten Schlüssel im Browser); Not-Aus, Ein-Klick-Privat, Abmelden und „Jetzt sperren“ sperren trotzdem; vergibt nur die Besitzerin', 'Inhalte'],
    'debug.panel'            => ['Debug-Leiste unten auf jeder Seite: Renderzeit, DB-Abfragen, aktive Rollen, Anzahl Rechte – nur für dich, nie Werte/Geheimnisse; vergibt nur RootAdmin', 'Debug'],
    'debug.perm_explain'     => ['„Warum erlaubt/verboten?“ im Rollen-Editor: welche Rolle/Regel/welches Tor entschied – nur RootAdmin vergibt', 'Debug'],
    'debug.preview_any'      => ['„Ansicht als Rolle“ für jede Rolle nutzen, ohne Rollen zu verwalten – nur RootAdmin vergibt', 'Debug'],
    'debug.log_view'         => ['PHP-Fehlerprotokoll (letzte 200 Zeilen) nur lesen – Geheimnisse und E-Mail-Adressen maskiert, nie 18+ – nur RootAdmin vergibt', 'Debug'],
    'debug.mail_preview'     => ['Systemmails (Registrierung, Passwort, Team) mit Dummy-Daten ansehen – wird nie gesendet – nur RootAdmin vergibt', 'Debug'],
    'debug.cache_clear'      => ['Eigene Zwischenspeicher der Webseite leeren (mit Bestätigung, protokolliert) – nur RootAdmin vergibt', 'Debug'],
    'debug.flags'            => ['Wirksame Schalter und Modi ansehen (Wartung, Not-Aus, Registrierung samt Gast-Automatik) – nur lesen – nur RootAdmin vergibt', 'Debug']
];

/** Rechte-Kategorien des Rollen-Editors (Besitzerin 2026-12-20) – Reihenfolge = Anzeige */
const PERMISSION_CATEGORIES = [
    'konto' => 'Konto & Profil',
    'community' => 'Community & Chat',
    'inhalte' => 'Inhalte & Medien',
    'dienste' => 'Dienste',
    'mail' => 'GhostMail',
    'moderation' => 'Moderation',
    'zentrale' => 'Zentrale & Verwaltung',
    'server' => 'Server & System',
    'bot' => 'Bot & API',
    'debug' => 'Debug',
    'adult' => '18+',
];
/**
 * EINE Stelle für Kategorie + Emoji jedes Rechts: key => [Kategorie, Emoji]. Neue Rechte in PERMISSIONS müssen hier stehen
 * (tools/tests/rollenroot_test.php schlägt sonst fehl). Das Emoji steht im Editor aria-hidden vor dem Namen.
 */
const PERMISSION_META = [
    'vrcx.access' => ['konto', '🔗'],
    'calendar.private' => ['konto', '🔒'],
    'budget.access' => ['konto', '💶'],
    'con.access' => ['konto', '🎟'],
    'community.use' => ['community', '🫂'],
    'push.use' => ['konto', '🔔'],
    'grauzone.gruppe' => ['dienste', '🔒'],
    'search.use' => ['dienste', '🔎'],
    'media.dl_twitch' => ['dienste', '⬇'],
    'media.dl_youtube' => ['dienste', '⬇'],
    'media.webhook' => ['dienste', '📤'],
    'medien.telegram' => ['dienste', '🖼'],
    'medien.ghostsky18' => ['adult', '🔞'],
    'downloads.admin' => ['dienste', '⬇'],
    'downloads.extra' => ['dienste', '⬇'],
    'contests.create' => ['community', '🏆'],
    'tutorials.write' => ['community', '✍'],
    'market.submit' => ['community', '📦'],
    'creator.page' => ['community', '🎨'],
    'posters.upload' => ['community', '⬆'],
    'links.edit' => ['inhalte', '🔗'],
    'pages.edit' => ['inhalte', '📄'],
    'feed.edit' => ['inhalte', '📰'],
    'linkcheck.run' => ['inhalte', '🔎'],
    'widgets.manage' => ['inhalte', '🧱'],
    'media.browse' => ['inhalte', '🖼'],
    'ghostlinks.create' => ['dienste', '🔗'],
    'ghostlinks.manage' => ['moderation', '🔗'],
    'labels.manage' => ['moderation', '🏷'],
    'labels.flausch' => ['moderation', '🏷'],
    'ghosttranslate.use' => ['dienste', '🌍'],
    'ghosttranslate.manage' => ['dienste', '🌍'],
    'planer.use' => ['dienste', '🚆'],
    'live.stream' => ['dienste', '🔴'],
    'live.moderate' => ['moderation', '🔴'],
    'roadmap.edit' => ['inhalte', '🗺'],
    'newsletter.manage' => ['inhalte', '📧'],
    'archive.manage' => ['inhalte', '🗃'],
    'help.edit' => ['inhalte', '📚'],
    'rules.manage' => ['inhalte', '📜'],
    'instagram.manage' => ['inhalte', '📷'],
    'showcase.edit' => ['inhalte', '✨'],
    'countdown.edit' => ['inhalte', '⏳'],
    'calendar.edit' => ['inhalte', '📅'],
    'calendar.subscriptions' => ['inhalte', '🔔'],
    'posters.view' => ['inhalte', '👁'],
    'posters.edit' => ['inhalte', '🖌'],
    'posters.manage' => ['inhalte', '🗂'],
    'vip.manage' => ['inhalte', '⭐'],
    'market.manage' => ['inhalte', '🛒'],
    'market.sell' => ['community', '💸'],
    'movie.manage' => ['inhalte', '🎬'],
    'panel.access' => ['dienste', '🎮'],
    'social.access' => ['dienste', '🐘'],
    'docs.access' => ['dienste', '📝'],
    'cloud.access' => ['dienste', '☁'],
    'pixelfed.access' => ['dienste', '📸'],
    'chat.access' => ['dienste', '💬'],
    'chat.create' => ['dienste', '➕'],
    'gameserver.approve' => ['dienste', '✅'],
    'spaces.manage' => ['dienste', '🏘'],
    'voice.admin' => ['dienste', '🎙'],
    'mail.send' => ['mail', '📤'],
    'mail.webmail' => ['mail', '🌐'],
    'mail.admin' => ['mail', '📬'],
    'admin.mail.read' => ['mail', '📮'],
    'admin.mail.write' => ['mail', '✏'],
    'social.moderate' => ['moderation', '🐘'],
    'federation.moderate' => ['moderation', '🛰'],
    'vrcgroup.moderate' => ['moderation', '👥'],
    'vrcgroup.ban' => ['moderation', '⛔'],
    'furhub.moderate' => ['moderation', '🐾'],
    'avatarbases.moderate' => ['moderation', '🧩'],
    'collab.moderate' => ['moderation', '🤝'],
    'voice.moderate' => ['moderation', '🔇'],
    'creator.moderate' => ['moderation', '🎨'],
    'creator.verify' => ['moderation', '☑'],
    'contests.manage' => ['moderation', '🏅'],
    'feedback.manage' => ['moderation', '💡'],
    'tutorials.review' => ['moderation', '🎓'],
    'automod.review' => ['moderation', '🤖'],
    'automod.manage' => ['moderation', '⚙'],
    'upload.moderate' => ['moderation', '📤'],
    'avatars.moderate' => ['moderation', '🖼'],
    'gamehub.moderate' => ['moderation', '🎮'],
    'bans.manage' => ['moderation', '🚫'],
    'nexus.community' => ['moderation', '🌐'],
    'admin.access' => ['zentrale', '🚪'],
    'users.view' => ['zentrale', '👥'],
    'users.manage' => ['zentrale', '🧑‍💼'],
    'roles.manage' => ['zentrale', '🎭'],
    'invites.manage' => ['zentrale', '✉'],
    'pages.manage' => ['zentrale', '📑'],
    'system.manage' => ['zentrale', '⚙'],
    'audit.view' => ['zentrale', '📋'],
    'audit.export' => ['zentrale', '📤'],
    'announce.manage' => ['zentrale', '📢'],
    'stats.view' => ['zentrale', '📊'],
    'status.manage' => ['zentrale', '🚦'],
    'licenses.manage' => ['zentrale', '🔑'],
    'security.manage' => ['zentrale', '🔐'],
    'sessions.manage' => ['zentrale', '📱'],
    'backup.download' => ['server', '💾'],
    'database.manage' => ['server', '🗄'],
    'database.admin' => ['server', '🛢'],
    'zentrale.vpn_pflicht' => ['server', '🔐'],
    'discord.manage' => ['bot', '🤖'],
    'server.actions' => ['bot', '🔌'],
    'mail.mcp' => ['bot', '📬'],
    'debug.panel' => ['debug', '🐞'],
    'debug.perm_explain' => ['debug', '🔍'],
    'debug.preview_any' => ['debug', '🎭'],
    'debug.log_view' => ['debug', '📜'],
    'debug.mail_preview' => ['debug', '✉'],
    'debug.cache_clear' => ['debug', '🧹'],
    'debug.flags' => ['debug', '🚩'],
    'settings.nsfw' => ['adult', '🔞'],
    'nsfw.view' => ['adult', '🔞'],
    'nsfw.browse' => ['adult', '🔞'],
    'darkroom.access' => ['adult', '🔞'],
    'adult.moderate' => ['adult', '🔞'],
    'medien.storagebox' => ['adult', '🔞'],
    'chat18.moderate' => ['adult', '🔞'],
    'ghost18.use' => ['adult', '🔞'],
    'ghost18.vault_dauerauf' => ['adult', '🔞'],
    'nexus.age' => ['adult', '🔞'],
];
/** [Kategorie, Emoji] eines Rechts – nie leer (Notlösung: Kategorie „zentrale“, 🔧) */
function perm_meta(string $key): array { return PERMISSION_META[$key] ?? ['zentrale', '🔧']; }

function site_db_file(): string { return db_sqlite_file('site'); }

/** Datenbank für Benutzer, Rollen, Seiten, Protokoll & Einstellungen (SQLite oder MySQL, siehe database.php) */
function site_db(): PDO { return db_get('site'); }

/**
 * Migration 48: die CHECK-Regel von pages.access um 'members' erweitern (PAGE_ACCESS kannte den Wert, die Tabelle nicht). Wiederholbar.
 * SQLite kann eine Regel nicht ändern: Tabelle mit derselben Definition neu anlegen, alles kopieren, umbenennen – innerhalb der
 * Migrations-Transaktion, ein Abbruch lässt die alte Tabelle unverändert. MySQL/MariaDB: ein einziges ALTER TABLE.
 */
function site_pages_access_members(PDO $db): void {
    $werte = "'public', 'users', 'members', 'roles'";
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') { site_pages_access_members_mysql($db, $werte); return; }
    $sql = (string)$db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'pages'")->fetchColumn();
    if (!preg_match('/CHECK\s*\(\s*access\s+IN\s*\(([^)]*)\)/i', $sql, $m) || str_contains($m[1], "'members'")) return;
    $neu = str_replace($m[0], str_replace($m[1], $werte, $m[0]), $sql);
    $neu = preg_replace('/^\s*CREATE\s+TABLE\s+(["`\[]?)pages(["`\]]?)/i', 'CREATE TABLE pages_neu', $neu, 1, $n);
    if ($n !== 1) throw new RuntimeException('Migration 48: Definition der Tabelle pages nicht erkannt.');
    $extra = $db->query("SELECT sql FROM sqlite_master WHERE tbl_name = 'pages' AND type IN ('index', 'trigger') AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $seq = $db->query("SELECT seq FROM sqlite_sequence WHERE name = 'pages'")->fetchColumn();
    $db->exec('DROP TABLE IF EXISTS pages_neu');
    $db->exec($neu);
    $db->exec('INSERT INTO pages_neu SELECT * FROM pages');
    $db->exec('DROP TABLE pages');
    $db->exec('ALTER TABLE pages_neu RENAME TO pages');
    foreach ($extra as $x) $db->exec($x);
    if ($seq !== false) {   // Nummern gelöschter Seiten nie neu vergeben
        $db->exec("DELETE FROM sqlite_sequence WHERE name = 'pages'");
        $db->exec("INSERT INTO sqlite_sequence (name, seq) VALUES ('pages', " . (int)$seq . ")");
    }
}
function site_pages_access_members_mysql(Db $db, string $werte): void {
    $t = $db->prefix . 'pages';
    $maria = stripos((string)$db->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
    $st = $db->rawPrepare("SELECT tc.CONSTRAINT_NAME AS n, cc.CHECK_CLAUSE AS c FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc
        ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME" . ($maria ? ' AND cc.TABLE_NAME = tc.TABLE_NAME' : '') . "
        WHERE tc.TABLE_SCHEMA = DATABASE() AND tc.TABLE_NAME = ? AND tc.CONSTRAINT_TYPE = 'CHECK'");
    $st->execute([$t]);
    $alt = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) => preg_match('/\baccess\b/i', (string)$r['c']) && str_contains((string)$r['c'], 'roles')));
    if (!$alt || array_filter($alt, fn($r) => str_contains((string)$r['c'], 'members'))) return;
    $teile = [];
    if ($maria) {   // MariaDB: die Regel an der Spalte fällt mit der neuen Definition weg; eine Tabellen-Regel wird gesondert entfernt
        $st = $db->rawPrepare("SELECT COLUMN_TYPE AS t, COLLATION_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'access'");
        $st->execute([$t]);
        $col = $st->fetch(PDO::FETCH_ASSOC);
        if (!$col || !preg_match('/^[a-z0-9() ]+$/i', (string)$col['t']) || !preg_match('/^\w+$/', (string)$col['c'])) throw new RuntimeException('Migration 48: Spalte pages.access nicht erkannt.');
        $teile[] = "MODIFY `access` {$col['t']} COLLATE {$col['c']} NOT NULL DEFAULT 'public' CHECK (`access` IN ($werte))";
        foreach ($alt as $r) if ($r['n'] !== 'access') $teile[] = 'DROP CONSTRAINT `' . str_replace('`', '``', (string)$r['n']) . '`';
    } else {
        foreach ($alt as $r) $teile[] = 'DROP CHECK `' . str_replace('`', '``', (string)$r['n']) . '`';
        $teile[] = "ADD CONSTRAINT `{$t}_access_chk` CHECK (`access` IN ($werte))";
    }
    $db->rawExec("ALTER TABLE `$t` " . implode(', ', $teile));
}

function site_migrate(PDO $db): void {
    $version = (int)$db->query('PRAGMA user_version')->fetchColumn();
    if ($version >= SITE_SCHEMA_VERSION) return;
    $db->beginTransaction();
    if ($version < 1) {
        $db->exec("
            CREATE TABLE roles (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL UNIQUE,
                description TEXT NOT NULL DEFAULT '',
                color       TEXT NOT NULL DEFAULT '#38d5e6',
                is_system   INTEGER NOT NULL DEFAULT 0          -- Administrator: nicht löschbar, hat alle Rechte
            );
            CREATE TABLE role_permissions (
                role_id    INTEGER NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                permission TEXT NOT NULL,
                PRIMARY KEY (role_id, permission)
            );
            CREATE TABLE users (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                username        TEXT NOT NULL UNIQUE COLLATE NOCASE,
                display_name    TEXT NOT NULL DEFAULT '',
                password_hash   TEXT NOT NULL,
                role_id         INTEGER NOT NULL REFERENCES roles(id),
                active          INTEGER NOT NULL DEFAULT 1,
                session_version INTEGER NOT NULL DEFAULT 1,
                created_at      TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                password_changed TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                last_login      TEXT,
                last_ip         TEXT NOT NULL DEFAULT '',
                note            TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE page_categories (
                id    INTEGER PRIMARY KEY AUTOINCREMENT,
                name  TEXT NOT NULL,
                icon  TEXT NOT NULL DEFAULT '',
                sort  INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE pages (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                slug          TEXT NOT NULL UNIQUE,              -- Dateiseite: 'budget.php', eigene Seite: 'meine-notizen'
                kind          TEXT NOT NULL CHECK (kind IN ('file', 'custom')),
                template      TEXT NOT NULL DEFAULT '',          -- eigene Seiten: links | notes | checklist | external
                title         TEXT NOT NULL,
                description   TEXT NOT NULL DEFAULT '',
                icon          TEXT NOT NULL DEFAULT '',
                category_id   INTEGER REFERENCES page_categories(id) ON DELETE SET NULL,
                sort          INTEGER NOT NULL DEFAULT 0,
                access        TEXT NOT NULL DEFAULT 'public' CHECK (access IN ('public', 'users', 'roles')),
                allowed_roles TEXT NOT NULL DEFAULT '',          -- Rollen-IDs, kommagetrennt (bei access = roles)
                hidden        INTEGER NOT NULL DEFAULT 0,        -- nicht im Index anzeigen
                show_live     INTEGER NOT NULL DEFAULT 1,        -- Live-Infos (z. B. nächster Termin) im Index
                content       TEXT NOT NULL DEFAULT '{}',        -- Inhalt eigener Seiten (JSON)
                url           TEXT NOT NULL DEFAULT '',          -- Vorlage „Externer Link“
                created_at    TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                updated_at    TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                created_by    INTEGER REFERENCES users(id) ON DELETE SET NULL
            );
            CREATE TABLE audit_log (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                ts       TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                user_id  INTEGER REFERENCES users(id) ON DELETE SET NULL,
                username TEXT NOT NULL DEFAULT '',
                action   TEXT NOT NULL,
                detail   TEXT NOT NULL DEFAULT '',
                level    TEXT NOT NULL DEFAULT 'info',          -- info | warn | security
                ip       TEXT NOT NULL DEFAULT '',
                agent    TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX idx_audit_ts ON audit_log(ts);
            CREATE TABLE login_attempts (
                ip    TEXT PRIMARY KEY,
                count INTEGER NOT NULL DEFAULT 0,
                last  INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE settings (
                key   TEXT PRIMARY KEY,
                value TEXT NOT NULL
            );
        ");
        // Standard-Rollen
        $db->exec("INSERT INTO roles (name, description, color, is_system) VALUES
            ('Administrator', 'Darf alles – inklusive Benutzer und Rechte.', '#f3c262', 1),
            ('Redakteur', 'Pflegt Inhalte: Links, Kalender, Countdowns, Feeds, eigene Seiten.', '#38d5e6', 0),
            ('Mitglied', 'Sieht geschützte Seiten und private Termine, darf nichts ändern.', '#50fa7b', 0)");
        $grant = $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)');
        foreach (['links.edit', 'pages.edit', 'feed.edit', 'linkcheck.run', 'countdown.edit', 'calendar.edit', 'calendar.private', 'nsfw.view'] as $p) $grant->execute([2, $p]);
        foreach (['calendar.private'] as $p) $grant->execute([3, $p]);
    }
    if ($version < 2) {
        // Sicherheit: Passwortwechsel erzwingen, Ablaufdatum, Zwei-Faktor, Sitzungen je Gerät, Einladungen
        $db->exec("
            ALTER TABLE users ADD COLUMN must_change_pw INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN expires_at TEXT;
            ALTER TABLE users ADD COLUMN totp_secret TEXT NOT NULL DEFAULT '';
            ALTER TABLE users ADD COLUMN totp_recovery TEXT NOT NULL DEFAULT '[]';
            ALTER TABLE users ADD COLUMN invited_by TEXT NOT NULL DEFAULT '';
            CREATE TABLE user_sessions (
                id        TEXT PRIMARY KEY,
                user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                ip        TEXT NOT NULL DEFAULT '',
                agent     TEXT NOT NULL DEFAULT '',
                remember  INTEGER NOT NULL DEFAULT 0,
                created   TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                last_seen TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE INDEX idx_sessions_user ON user_sessions(user_id);
            CREATE TABLE invites (
                code       TEXT PRIMARY KEY,
                role_id    INTEGER NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                max_uses   INTEGER NOT NULL DEFAULT 1,
                uses       INTEGER NOT NULL DEFAULT 0,
                expires_at TEXT,
                note       TEXT NOT NULL DEFAULT '',
                created_by TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
        ");
        // Neue, feinere Rechte an Rollen geben, die das bisher über ein gröberes Recht durften
        $map = ['users.manage' => ['users.view', 'roles.manage', 'invites.manage', 'sessions.manage', 'security.manage'],
                'pages.manage' => ['widgets.manage'], 'audit.view' => ['audit.export'], 'system.manage' => ['announce.manage']];
        $ins = $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)');
        foreach ($map as $old => $new) {
            $st = $db->prepare('SELECT role_id FROM role_permissions WHERE permission = ?');
            $st->execute([$old]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) foreach ($new as $p) $ins->execute([$rid, $p]);
        }
    }
    if ($version < 3) {
        // 9.0: persönliche Einstellungen je Konto (Tabelle user_kv – „user_prefs“ gehört „Mein Bereich“) (Dashboard-Anordnung, ausgeblendete Widgets, private Widget-Inhalte)
        $db->exec("
            CREATE TABLE IF NOT EXISTS user_kv (
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                pkey    TEXT NOT NULL,
                value   TEXT NOT NULL,
                updated TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                PRIMARY KEY (user_id, pkey)
            );
        ");
    }
    if ($version < 4) {
        // 9.6: internes Postfach (inc/modules/inbox.php) – Mails lokaler Dienste (Gameserver-Panel, Mastodon …) an u<ID>@post.<domain>
        $db->exec("
            CREATE TABLE IF NOT EXISTS inbox_mail (
                id                  INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id             INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                from_addr           TEXT NOT NULL DEFAULT '',
                from_name           TEXT NOT NULL DEFAULT '',
                subject             TEXT NOT NULL DEFAULT '',
                body_text           TEXT NOT NULL DEFAULT '',
                body_html_sanitized TEXT NOT NULL DEFAULT '',
                received            INTEGER NOT NULL DEFAULT 0,
                read_at             INTEGER,
                deleted_at          INTEGER,
                size                INTEGER NOT NULL DEFAULT 0,
                message_id          TEXT NOT NULL DEFAULT '',
                attachments         INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_inbox_user ON inbox_mail(user_id, received);
        ");
    }
    if ($version < 5) {
        // 9.7: Passkeys & Sicherheitsschlüssel (WebAuthn, inc/core/webauthn.php) + Sicherheitsstufe je Konto (users.sec_level: '' | 2fa | 3fa | 4fa) – cred_hash = SHA-256 der Schlüssel-ID (feste Länge, eindeutig auch unter MySQL)
        $db->exec("
            CREATE TABLE IF NOT EXISTS webauthn_credentials (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                cred_hash       TEXT NOT NULL UNIQUE,
                cred_id         TEXT NOT NULL,
                public_key      TEXT NOT NULL,
                alg             INTEGER NOT NULL,
                sign_count      INTEGER NOT NULL DEFAULT 0,
                transports      TEXT NOT NULL DEFAULT '',
                aaguid          TEXT NOT NULL DEFAULT '',
                name            TEXT NOT NULL DEFAULT '',
                backup_eligible INTEGER NOT NULL DEFAULT 0,
                backup_state    INTEGER NOT NULL DEFAULT 0,
                uv_init         INTEGER NOT NULL DEFAULT 0,
                flagged         INTEGER NOT NULL DEFAULT 0,
                cls             TEXT NOT NULL DEFAULT 'passkey',   -- passkey | key (Sicherheitsschlüssel), bei der Registrierung bestimmt
                cls_amb         INTEGER NOT NULL DEFAULT 0,        -- 1 = unklar → darf zu „key“ korrigiert werden
                created         TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                last_used       TEXT
            );
            CREATE INDEX IF NOT EXISTS idx_webauthn_user ON webauthn_credentials(user_id);
            ALTER TABLE users ADD COLUMN sec_level TEXT NOT NULL DEFAULT '';
        ");
    }
    if ($version < 6) {
        // 9.7: öffentlicher Mailserver (Phase 2, inc/modules/inbox.php) – Spam-Markierung + Empfangsadresse je Mail, alte Adressen nach
        // einer Umbenennung (90 Tage), gesendete Mails (Tagesgrenze zählt auch gelöschte: Zeile bleibt, Inhalt wird geleert)
        $db->exec("
            ALTER TABLE inbox_mail ADD COLUMN spam INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE inbox_mail ADD COLUMN rcpt TEXT NOT NULL DEFAULT '';
            ALTER TABLE inbox_mail ADD COLUMN kind TEXT NOT NULL DEFAULT '';
            CREATE TABLE IF NOT EXISTS inbox_alias (
                local      TEXT PRIMARY KEY,
                user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                created    INTEGER NOT NULL DEFAULT 0,
                expires    INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_inbox_alias_user ON inbox_alias(user_id);
            CREATE TABLE IF NOT EXISTS inbox_sent (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                from_addr   TEXT NOT NULL DEFAULT '',
                to_addrs    TEXT NOT NULL DEFAULT '',
                subject     TEXT NOT NULL DEFAULT '',
                body_text   TEXT NOT NULL DEFAULT '',
                sent_at     INTEGER NOT NULL DEFAULT 0,
                message_id  TEXT NOT NULL DEFAULT '',
                rcpt_count  INTEGER NOT NULL DEFAULT 0,
                status      TEXT NOT NULL DEFAULT 'sent',
                reply_to    INTEGER,
                deleted_at  INTEGER
            );
            CREATE INDEX IF NOT EXISTS idx_inbox_sent_user ON inbox_sent(user_id, sent_at);
        ");
    }
    if ($version < 7) {
        // 9.7: Mail-Filter im Postfach (inc/modules/inbox_filter.php) – eigene Ordner, Papierkorb (nie endgültig durch Regeln), Stern,
        // Spam-Punkte von rspamd (×10), Regeln, Absender sperren/erlauben, Abwesenheitsnotiz (+ Protokoll: höchstens eine Antwort je Absender in 7 Tagen)
        $db->exec("
            ALTER TABLE inbox_mail ADD COLUMN folder_id INTEGER;
            ALTER TABLE inbox_mail ADD COLUMN starred INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE inbox_mail ADD COLUMN trashed_at INTEGER;
            ALTER TABLE inbox_mail ADD COLUMN score INTEGER NOT NULL DEFAULT 0;
            CREATE TABLE IF NOT EXISTS inbox_folder (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                name     TEXT NOT NULL DEFAULT '',
                sort     INTEGER NOT NULL DEFAULT 0,
                created  INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_inbox_folder_user ON inbox_folder(user_id);
            CREATE TABLE IF NOT EXISTS inbox_rule (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                sort     INTEGER NOT NULL DEFAULT 0,
                field    TEXT NOT NULL DEFAULT 'from',
                op       TEXT NOT NULL DEFAULT 'contains',
                value    TEXT NOT NULL DEFAULT '',
                action   TEXT NOT NULL DEFAULT 'read',
                arg      INTEGER NOT NULL DEFAULT 0,
                stop     INTEGER NOT NULL DEFAULT 1,
                enabled  INTEGER NOT NULL DEFAULT 1,
                hits     INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_inbox_rule_user ON inbox_rule(user_id, sort);
            CREATE TABLE IF NOT EXISTS inbox_sender (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                pattern  TEXT NOT NULL DEFAULT '',
                kind     TEXT NOT NULL DEFAULT 'block',
                created  INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_inbox_sender_user ON inbox_sender(user_id);
            CREATE TABLE IF NOT EXISTS inbox_vacation (
                user_id   INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                enabled   INTEGER NOT NULL DEFAULT 0,
                subject   TEXT NOT NULL DEFAULT '',
                body      TEXT NOT NULL DEFAULT '',
                date_from TEXT NOT NULL DEFAULT '',
                date_to   TEXT NOT NULL DEFAULT '',
                updated   INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS inbox_vacation_log (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                sender   TEXT NOT NULL DEFAULT '',
                sent_at  INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_inbox_vac_user ON inbox_vacation_log(user_id, sent_at);
        ");
    }
    if ($version < 8) {
        // 9.6: Mail-Programme (inc/modules/mailprog.php) – App-Passwörter für IMAP/POP3/SMTP (nur als Hash, nie das Webseiten-Passwort),
        // kurzlebige Webmail-Sitzungspasswörter (kind = 'webmail'), Zähler für die Tagesgrenze beim Senden über SMTP, Fehlversuche (Bremse)
        $db->exec("
            CREATE TABLE IF NOT EXISTS mail_app_pw (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                kind         TEXT NOT NULL DEFAULT 'app',
                name         TEXT NOT NULL DEFAULT '',
                selector     TEXT NOT NULL DEFAULT '',
                pw_hash      TEXT NOT NULL DEFAULT '',
                created      INTEGER NOT NULL DEFAULT 0,
                expires      INTEGER,
                last_used    INTEGER,
                last_ip      TEXT NOT NULL DEFAULT '',
                last_service TEXT NOT NULL DEFAULT '',
                revoked_at   INTEGER
            );
            CREATE INDEX IF NOT EXISTS idx_mail_app_pw_user ON mail_app_pw(user_id, kind);
            CREATE INDEX IF NOT EXISTS idx_mail_app_pw_sel ON mail_app_pw(selector);
            CREATE TABLE IF NOT EXISTS mail_submit_log (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                sent_at    INTEGER NOT NULL DEFAULT 0,
                rcpt_count INTEGER NOT NULL DEFAULT 1
            );
            CREATE INDEX IF NOT EXISTS idx_mail_submit_user ON mail_submit_log(user_id, sent_at);
            CREATE TABLE IF NOT EXISTS mail_auth_fail (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                k       TEXT NOT NULL DEFAULT '',
                t       INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_mail_auth_fail ON mail_auth_fail(k, t);
        ");
    }
    if ($version < 9) {
        // 9.6: Mailcow (inc/modules/mailcow.php) – bestätigte Postfächer je Konto (Adresse + Stand: 1 = an, 2 = nur Empfang, 0 = gesperrt;
        // Zeilen bleiben auch nach dem Löschen eines Kontos, damit das Postfach gesperrt statt vergessen wird) und der Lesestand der
        // Übersicht im Postfach der Webseite (IMAP: UIDVALIDITY + letzte UID je Konto)
        $db->exec("
            CREATE TABLE IF NOT EXISTS mailcow_box (
                user_id  INTEGER PRIMARY KEY,
                address  TEXT NOT NULL DEFAULT '',
                state    INTEGER NOT NULL DEFAULT 0,
                created  INTEGER NOT NULL DEFAULT 0,
                updated  INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS mailcow_imap (
                user_id     INTEGER PRIMARY KEY,
                uidvalidity INTEGER NOT NULL DEFAULT 0,
                last_uid    INTEGER NOT NULL DEFAULT 0,
                checked     INTEGER NOT NULL DEFAULT 0,
                fails       INTEGER NOT NULL DEFAULT 0,
                err         TEXT NOT NULL DEFAULT ''
            );
        ");
    }
    if ($version < 10) {
        // 9.6: GhostNode-Bann (inc/modules/bans.php) – Bann je Person mit verknüpften Konten (Webseite, Discord, VRChat/Nexus, Zweitkonten),
        // dauerhaft oder zeitlich begrenzt; Bann-Protokoll (bleibt auch nach dem Aufheben – Beweise), Aufträge für Discord/Mastodon mit Wiederholung.
        // Dazu die erweiterten Protokolle (inc/core/logs.php): einheitliches Ereignis-Log, eigenes Audit-Log (nur anhängen, Prüfsummen-Kette)
        // und die Warteschlange für Discord. Das alte audit_log bleibt unverändert (alte Einträge gehen nicht verloren).
        $db->exec("
            CREATE TABLE IF NOT EXISTS bans (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id       INTEGER,
                label         TEXT NOT NULL DEFAULT '',
                category      TEXT NOT NULL DEFAULT 'other',
                reason        TEXT NOT NULL DEFAULT '',
                note          TEXT NOT NULL DEFAULT '',
                kind          TEXT NOT NULL DEFAULT 'perm',
                start_at      INTEGER NOT NULL DEFAULT 0,
                end_at        INTEGER NOT NULL DEFAULT 0,
                perm_since    INTEGER NOT NULL DEFAULT 0,
                state         TEXT NOT NULL DEFAULT 'active',
                created_by    INTEGER,
                created_name  TEXT NOT NULL DEFAULT '',
                created       INTEGER NOT NULL DEFAULT 0,
                updated       INTEGER NOT NULL DEFAULT 0,
                lifted_at     INTEGER NOT NULL DEFAULT 0,
                lifted_name   TEXT NOT NULL DEFAULT '',
                lift_reason   TEXT NOT NULL DEFAULT '',
                appeal        TEXT NOT NULL DEFAULT '',
                appeal_at     INTEGER NOT NULL DEFAULT 0,
                appeal_state  TEXT NOT NULL DEFAULT '',
                appeal_answer TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_bans_user ON bans(user_id, state);
            CREATE INDEX IF NOT EXISTS idx_bans_state ON bans(state, kind, end_at);
            CREATE TABLE IF NOT EXISTS ban_links (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                ban_id    INTEGER NOT NULL,
                kind      TEXT NOT NULL DEFAULT '',
                value     TEXT NOT NULL DEFAULT '',
                prev      TEXT NOT NULL DEFAULT '',
                created   INTEGER NOT NULL DEFAULT 0,
                UNIQUE (ban_id, kind, value)
            );
            CREATE INDEX IF NOT EXISTS idx_ban_links_val ON ban_links(kind, value);
            CREATE TABLE IF NOT EXISTS ban_log (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                ban_id    INTEGER NOT NULL,
                ts        INTEGER NOT NULL DEFAULT 0,
                actor_id  INTEGER,
                actor     TEXT NOT NULL DEFAULT '',
                action    TEXT NOT NULL DEFAULT '',
                detail    TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_ban_log_ban ON ban_log(ban_id, ts);
            CREATE TABLE IF NOT EXISTS ban_jobs (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                ban_id    INTEGER NOT NULL,
                target    TEXT NOT NULL DEFAULT '',
                action    TEXT NOT NULL DEFAULT '',
                ref       TEXT NOT NULL DEFAULT '',
                payload   TEXT NOT NULL DEFAULT '',
                due       INTEGER NOT NULL DEFAULT 0,
                tries     INTEGER NOT NULL DEFAULT 0,
                next_try  INTEGER NOT NULL DEFAULT 0,
                done      INTEGER NOT NULL DEFAULT 0,
                err       TEXT NOT NULL DEFAULT '',
                created   INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_ban_jobs_open ON ban_jobs(target, done, due);
            CREATE TABLE IF NOT EXISTS event_log (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                ts        INTEGER NOT NULL DEFAULT 0,
                area      TEXT NOT NULL DEFAULT 'system',
                action    TEXT NOT NULL DEFAULT '',
                actor_id  INTEGER,
                actor     TEXT NOT NULL DEFAULT '',
                target    TEXT NOT NULL DEFAULT '',
                result    TEXT NOT NULL DEFAULT 'ok',
                level     TEXT NOT NULL DEFAULT 'info',
                detail    TEXT NOT NULL DEFAULT '',
                nsfw      INTEGER NOT NULL DEFAULT 0,
                ip_part   TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_event_log_ts ON event_log(ts);
            CREATE INDEX IF NOT EXISTS idx_event_log_area ON event_log(area, ts);
            CREATE TABLE IF NOT EXISTS admin_audit (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                ts        INTEGER NOT NULL DEFAULT 0,
                area      TEXT NOT NULL DEFAULT 'system',
                action    TEXT NOT NULL DEFAULT '',
                actor_id  INTEGER,
                actor     TEXT NOT NULL DEFAULT '',
                target    TEXT NOT NULL DEFAULT '',
                result    TEXT NOT NULL DEFAULT 'ok',
                level     TEXT NOT NULL DEFAULT 'info',
                detail    TEXT NOT NULL DEFAULT '',
                nsfw      INTEGER NOT NULL DEFAULT 0,
                prev_hash TEXT NOT NULL DEFAULT '',
                row_hash  TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_admin_audit_ts ON admin_audit(ts);
            CREATE UNIQUE INDEX IF NOT EXISTS idx_admin_audit_chain ON admin_audit(prev_hash);
            CREATE TABLE IF NOT EXISTS log_outbox (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                stream    TEXT NOT NULL DEFAULT 'event',
                entry_id  INTEGER NOT NULL DEFAULT 0,
                area      TEXT NOT NULL DEFAULT '',
                channel   TEXT NOT NULL DEFAULT '',
                nsfw      INTEGER NOT NULL DEFAULT 0,
                digest    INTEGER NOT NULL DEFAULT 0,
                created   INTEGER NOT NULL DEFAULT 0,
                due       INTEGER NOT NULL DEFAULT 0,
                tries     INTEGER NOT NULL DEFAULT 0,
                next_try  INTEGER NOT NULL DEFAULT 0,
                sent      INTEGER NOT NULL DEFAULT 0,
                err       TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_log_outbox_open ON log_outbox(sent, due);
        ");
    }
    if ($version < 11) {
        // GhostNode Admin-App (Handy + Uhr, inc/modules/admindev.php, adminapi.php): Geräteschlüssel (nur der öffentliche Teil, ECDSA P-256),
        // Einmal-Codes zum Anmelden (nur als SHA-256, 10 Minuten, einmal verwendbar), verbrauchte Zufallswerte gegen Wiederholung
        // und Zähler gegen Missbrauch. Rein additiv – nichts Bestehendes wird geändert.
        $db->exec("
            CREATE TABLE IF NOT EXISTS admin_devices (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                pub_id        TEXT NOT NULL DEFAULT '',
                user_id       INTEGER NOT NULL,
                name          TEXT NOT NULL DEFAULT '',
                kind          TEXT NOT NULL DEFAULT 'phone',
                scopes        TEXT NOT NULL DEFAULT '',
                pubkey        TEXT NOT NULL DEFAULT '',
                key_fp        TEXT NOT NULL DEFAULT '',
                created       INTEGER NOT NULL DEFAULT 0,
                created_by    INTEGER,
                created_name  TEXT NOT NULL DEFAULT '',
                paired        INTEGER NOT NULL DEFAULT 0,
                expires       INTEGER NOT NULL DEFAULT 0,
                last_used     INTEGER NOT NULL DEFAULT 0,
                last_ip       TEXT NOT NULL DEFAULT '',
                revoked       INTEGER NOT NULL DEFAULT 0,
                revoked_by    TEXT NOT NULL DEFAULT '',
                revoke_reason TEXT NOT NULL DEFAULT ''
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_admin_devices_pub ON admin_devices(pub_id);
            CREATE INDEX IF NOT EXISTS idx_admin_devices_user ON admin_devices(user_id, revoked);
            CREATE TABLE IF NOT EXISTS admin_pair_codes (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                code_hash TEXT NOT NULL,
                device_id INTEGER NOT NULL,
                created   INTEGER NOT NULL DEFAULT 0,
                expires   INTEGER NOT NULL DEFAULT 0,
                used      INTEGER NOT NULL DEFAULT 0
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_admin_pair_hash ON admin_pair_codes(code_hash);
            CREATE TABLE IF NOT EXISTS admin_nonces (
                device_id INTEGER NOT NULL,
                nonce     TEXT NOT NULL,
                ts        INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (device_id, nonce)
            );
            CREATE INDEX IF NOT EXISTS idx_admin_nonces_ts ON admin_nonces(ts);
            CREATE TABLE IF NOT EXISTS admin_api_rate (
                k   TEXT PRIMARY KEY,
                win INTEGER NOT NULL DEFAULT 0,
                n   INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 12) {
        // Rollen wie bei Discord (Besitzerin, 2026-12-05; inc/core/roles.php): mehrere Rollen je Konto (user_roles), Rangfolge (position,
        // höher = mächtiger), Anzeige (icon, hoist = getrennt anzeigen, mentionable), Art (normal | trenner | farbe | verwaltet), feste
        // Kennung (slug: superadmin, verwaltete Rollen …). Rein additiv – users.role_id bleibt (= höchste Rolle, für ältere Stellen).
        $db->exec("
            ALTER TABLE roles ADD COLUMN position INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE roles ADD COLUMN icon TEXT NOT NULL DEFAULT '';
            ALTER TABLE roles ADD COLUMN hoist INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE roles ADD COLUMN mentionable INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE roles ADD COLUMN kind TEXT NOT NULL DEFAULT 'normal';
            ALTER TABLE roles ADD COLUMN slug TEXT NOT NULL DEFAULT '';
            CREATE TABLE IF NOT EXISTS user_roles (
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                role_id  INTEGER NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                added_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                added_by INTEGER,
                PRIMARY KEY (user_id, role_id)
            );
            CREATE INDEX IF NOT EXISTS idx_user_roles_role ON user_roles(role_id);
        ");
    }
    if ($version < 14) {
        // „🔑 Neues Passwort senden“ (Besitzerin, 2026-12-13; inc/modules/pwlink.php, passwort-neu.php): Einmal-Links zum Zurücksetzen –
        // nur der SHA-256 des Tokens, gebunden an Konto + session_version, 24 h, einmal nutzbar. Dazu „E-Mail bestätigt“ am Konto
        // (nur bestätigte Adressen bekommen einen Link). Rein additiv – nichts Bestehendes wird geändert.
        $db->exec("
            CREATE TABLE IF NOT EXISTS pw_links (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id         INTEGER NOT NULL,
                token_hash      TEXT NOT NULL,
                session_version INTEGER NOT NULL DEFAULT 0,
                created         INTEGER NOT NULL DEFAULT 0,
                expires         INTEGER NOT NULL DEFAULT 0,
                used_at         INTEGER NOT NULL DEFAULT 0,
                revoked         INTEGER NOT NULL DEFAULT 0,
                created_by      INTEGER,
                channels        TEXT NOT NULL DEFAULT ''
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_pw_links_hash ON pw_links(token_hash);
            CREATE INDEX IF NOT EXISTS idx_pw_links_user ON pw_links(user_id, created);
            ALTER TABLE users ADD COLUMN email_verified INTEGER NOT NULL DEFAULT 0;
        ");
    }
    if ($version < 16) {
        // 🔞 18++ (Besitzerin, 2026-12-18; inc/modules/adultpp.php): Vergabe NUR durch die Besitzerin (Passwort + 2FA, Nachweis-Notiz, Ablauf),
        // gekoppelt an Verified 18+. Dazu Team-Tickets (antrag.php: Allgemein und 18++-Anträge; Speicher/Gameserver bleiben in gsa_requests)
        // und die manuelle Verified-18+-Freigabe der Besitzerin am Webseiten-Konto ohne Nexus/VRChat (age_manual_acc, inc/modules/age18acc.php).
        // Rein additiv – nichts Bestehendes wird geändert.
        $db->exec("
            CREATE TABLE IF NOT EXISTS adult_pp (
                user_id     INTEGER PRIMARY KEY,
                status      TEXT NOT NULL DEFAULT 'aktiv',
                valid_until INTEGER NOT NULL DEFAULT 0,
                granted_at  INTEGER NOT NULL DEFAULT 0,
                granted_by  TEXT NOT NULL DEFAULT '',
                note        TEXT NOT NULL DEFAULT '',
                ticket_id   INTEGER NOT NULL DEFAULT 0,
                ended_at    INTEGER NOT NULL DEFAULT 0,
                ended_by    TEXT NOT NULL DEFAULT '',
                ended_why   TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE IF NOT EXISTS team_tickets (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id    INTEGER NOT NULL,
                cat        TEXT NOT NULL DEFAULT 'allgemein',
                status     TEXT NOT NULL DEFAULT 'offen',
                subject    TEXT NOT NULL DEFAULT '',
                body       TEXT NOT NULL DEFAULT '',
                rules_ok   INTEGER NOT NULL DEFAULT 0,
                created    INTEGER NOT NULL DEFAULT 0,
                updated    INTEGER NOT NULL DEFAULT 0,
                decided_by INTEGER NOT NULL DEFAULT 0,
                decided_at INTEGER NOT NULL DEFAULT 0,
                answer     TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_team_tickets_user ON team_tickets(user_id, created);
            CREATE INDEX IF NOT EXISTS idx_team_tickets_cat ON team_tickets(cat, created);
            CREATE TABLE IF NOT EXISTS age_manual_acc (
                user_id     INTEGER PRIMARY KEY,
                status      TEXT NOT NULL DEFAULT 'aktiv',
                valid_until INTEGER NOT NULL DEFAULT 0,
                granted_at  INTEGER NOT NULL DEFAULT 0,
                granted_by  TEXT NOT NULL DEFAULT '',
                note        TEXT NOT NULL DEFAULT '',
                nsfw_on     INTEGER NOT NULL DEFAULT 0,
                ended_at    INTEGER NOT NULL DEFAULT 0,
                ended_by    TEXT NOT NULL DEFAULT ''
            );
        ");
    }
    if ($version < 17) {
        // 📜 Regel-Zentrale (#107, Besitzerin 2026-12-18; inc/modules/regeln.php): Regeln je Dienst und Bereich (sfw | 18 | 18pp) als Versionen –
        // jede Änderung = neue Fassung (status aktiv, die vorige wird „alt“), Einträge je Fassung, Stand der Verteilung je Ziel. Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS rules_sets (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                dienst     TEXT NOT NULL,
                bereich    TEXT NOT NULL DEFAULT 'sfw',
                version    INTEGER NOT NULL DEFAULT 1,
                status     TEXT NOT NULL DEFAULT 'aktiv',
                intro      TEXT NOT NULL DEFAULT '',
                notiz      TEXT NOT NULL DEFAULT '',
                user_id    INTEGER,
                user_name  TEXT NOT NULL DEFAULT '',
                created    INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_rules_sets_key ON rules_sets(dienst, bereich, version);
            CREATE TABLE IF NOT EXISTS rules_items (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                set_id     INTEGER NOT NULL,
                pos        INTEGER NOT NULL DEFAULT 0,
                schluessel TEXT NOT NULL DEFAULT '',
                icon       TEXT NOT NULL DEFAULT '',
                titel      TEXT NOT NULL DEFAULT '',
                inhalt     TEXT NOT NULL DEFAULT '',
                hinweis    TEXT NOT NULL DEFAULT '',
                sprache    TEXT NOT NULL DEFAULT 'de'
            );
            CREATE INDEX IF NOT EXISTS idx_rules_items_set ON rules_items(set_id, pos);
            CREATE TABLE IF NOT EXISTS rules_dist (
                ziel       TEXT PRIMARY KEY,
                hash       TEXT NOT NULL DEFAULT '',
                status     TEXT NOT NULL DEFAULT '',
                meldung    TEXT NOT NULL DEFAULT '',
                updated    INTEGER NOT NULL DEFAULT 0
            );
        ");
        // 🔞 Kennzeichen „Dienst-/Bot-Konto“ (Sicherheitsprüfung 2026-12-18, inc/modules/age18acc.php acc18_set_service): solche Konten bekommen
        // nie Verified 18+ und kein 18++ – serverseitig statt nur über den Namen. Setzt nur die Besitzerin. Rein additiv (Vorgabe 0).
        $db->exec('ALTER TABLE users ADD COLUMN service_account INTEGER NOT NULL DEFAULT 0;');
    }
    if ($version < 18) {
        // 🛡 GhostVPN (#89, Besitzerin 2026-12-18; inc/modules/ghostvpn.php): entzogene Geräte (wirken auf der Webseite sofort, der Root-Abgleich
        // trennt sie am Server), gehashte Einmal-Notfallcodes von der Konsole und Versuche des Notfall-Logins (Rate-Limit 3/h). Die Peer-Liste
        // selbst schreibt nur root (/var/lib/ghostnode/vpn.json). Rein additiv – nichts Bestehendes wird geändert.
        $db->exec("
            CREATE TABLE IF NOT EXISTS vpn_entzug (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                pub      TEXT NOT NULL,
                name     TEXT NOT NULL DEFAULT '',
                konto_id INTEGER NOT NULL DEFAULT 0,
                by_uid   INTEGER NOT NULL DEFAULT 0,
                ts       INTEGER NOT NULL DEFAULT 0
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_vpn_entzug_pub ON vpn_entzug(pub);
            CREATE TABLE IF NOT EXISTS vpn_notfall (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                hash    TEXT NOT NULL,
                created INTEGER NOT NULL DEFAULT 0,
                used_at INTEGER NOT NULL DEFAULT 0,
                by_text TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_vpn_notfall_hash ON vpn_notfall(hash);
            CREATE TABLE IF NOT EXISTS vpn_versuche (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL DEFAULT 0,
                ip      TEXT NOT NULL DEFAULT '',
                ts      INTEGER NOT NULL DEFAULT 0,
                ok      INTEGER NOT NULL DEFAULT 0,
                why     TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_vpn_versuche_ts ON vpn_versuche(ts);
        ");
    }
    if ($version < 20) {
        // 🔞 Ghost18 E0 (Plan: privates Repo admintools: docs/ghost18/; inc/modules/ghost18.php): bewusster Opt-in je Konto (mit Volljährigkeits-Bestätigung) und Einwilligung
        // je Funktion und Gerät (Widerruf = Zeile löschen). Schlüssel = Webseiten-Konto, weil Verified 18+ auch ohne Nexus am Konto hängen kann.
        // Nur Ja/Nein + Zeit, keine Inhalte. Rein additiv – nichts Bestehendes wird geändert. (Nummer 19 ist für work/ghostid-zugang reserviert.)
        $db->exec("
            CREATE TABLE IF NOT EXISTS g18_optin (
                user_id  INTEGER PRIMARY KEY,
                adult_ok INTEGER NOT NULL DEFAULT 0,
                on_at    INTEGER NOT NULL DEFAULT 0,
                updated  INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS g18_consent (
                user_id  INTEGER NOT NULL,
                feature  TEXT NOT NULL,
                device   TEXT NOT NULL DEFAULT 'web',
                at       INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, feature, device)
            );
        ");
    }
    if ($version < 21) {
        // Öffentliche GhostID-Kennung (inc/modules/nexusacct.php: gid_pub_of): zufällig „gn_“ + 12 Zeichen Base32 je Konto, lazy erzeugt – rein additiv,
        // gespeicherte gn_<Konto-Nummer>-Daten bleiben unverändert (nur Ausgabe/Eingabe wird abgebildet).
        $db->exec("
            CREATE TABLE IF NOT EXISTS gid_public (
                user_id INTEGER PRIMARY KEY,
                pub     TEXT NOT NULL UNIQUE,
                created INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 22) {
        // 🔞 Ghost18 E2 Tresor (inc/modules/ghost18vault.php): je Konto und Bereich EIN Block Chiffretext (im Browser verschlüsselt, Format wie der
        // Einstellungs-Abgleich der App) + Version für die Konflikt-Erkennung. Der Server sieht nie Klartext. Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS g18_vault (
                user_id  INTEGER NOT NULL,
                kind     TEXT NOT NULL,
                ver      INTEGER NOT NULL DEFAULT 0,
                data     TEXT NOT NULL,
                updated  INTEGER NOT NULL DEFAULT 0,
                device   TEXT NOT NULL DEFAULT '',
                PRIMARY KEY (user_id, kind)
            );
        ");
    }
    if ($version < 23) {
        // 🔞 Ghost18 E3 (inc/modules/ghost18share.php): öffentlicher Schlüssel je Konto (Teilen Ende-zu-Ende, der private Schlüssel liegt verschlüsselt
        // im eigenen Tresor), verschlüsselte Freigaben je Empfänger (nur Chiffretext), Abgleich-Kopie (nur bewusst dafür freigegebene Einträge),
        // beidseitiges Opt-in für den Abgleich, Feld-Freigabe des Profils. Schlüssel = Webseiten-Konto wie Migration 20/22. Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS g18_keys (
                user_id  INTEGER PRIMARY KEY,
                pub      TEXT NOT NULL,
                fp       TEXT NOT NULL,
                updated  INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS g18_share (
                owner    INTEGER NOT NULL,
                peer     INTEGER NOT NULL,
                kind     TEXT NOT NULL,
                data     TEXT NOT NULL,
                updated  INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (owner, peer, kind)
            );
            CREATE INDEX IF NOT EXISTS idx_g18_share_peer ON g18_share(peer);
            CREATE TABLE IF NOT EXISTS g18_kink_match (
                user_id  INTEGER NOT NULL,
                kink     TEXT NOT NULL,
                level    TEXT NOT NULL,
                role     TEXT NOT NULL,
                updated  INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, kink)
            );
            CREATE TABLE IF NOT EXISTS g18_match_optin (
                a        INTEGER NOT NULL,
                b        INTEGER NOT NULL,
                at       INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (a, b)
            );
            CREATE INDEX IF NOT EXISTS idx_g18_match_b ON g18_match_optin(b);
            CREATE TABLE IF NOT EXISTS g18_profile_show (
                user_id  INTEGER PRIMARY KEY,
                fields   TEXT NOT NULL,
                updated  INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 24) {
        // 🔞 Ghost18 E5 Fernsteuerung im Browser (inc/modules/ghost18remote.php): Freigaben „wer darf mich steuern“ (Empfänger = owner, Steuernde = partner,
        // Webseiten-Konten) mit Grund (bestätigtes Paar / Vertrauensliste), eigener Obergrenze, Ablauf und dem öffentlichen ECDSA-Schlüssel der Steuernden
        // (nur öffentlich – der private bleibt im Browser). Kurzlebige Anmeldungen für den Live-Dienst (nur Hash, an Konto + Sitzung gebunden).
        // Keine Befehle, keine Inhalte. Nummer 23 gehört E3 (eigener Zweig) – beide Blöcke sind idempotent. Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS g18_remote_grant (
                id       TEXT PRIMARY KEY,
                owner    INTEGER NOT NULL,
                partner  INTEGER NOT NULL,
                basis    TEXT NOT NULL DEFAULT '',
                cap      INTEGER NOT NULL DEFAULT 0,
                status   TEXT NOT NULL DEFAULT 'offen',
                created  INTEGER NOT NULL DEFAULT 0,
                expires  INTEGER NOT NULL DEFAULT 0,
                accepted INTEGER NOT NULL DEFAULT 0,
                pub      TEXT NOT NULL DEFAULT '',
                kid      TEXT NOT NULL DEFAULT '',
                ended    INTEGER NOT NULL DEFAULT 0,
                ended_by INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_g18_rg_owner ON g18_remote_grant(owner);
            CREATE INDEX IF NOT EXISTS idx_g18_rg_partner ON g18_remote_grant(partner);
            CREATE TABLE IF NOT EXISTS g18_remote_tok (
                hash     TEXT PRIMARY KEY,
                user_id  INTEGER NOT NULL,
                sid      TEXT NOT NULL DEFAULT '',
                created  INTEGER NOT NULL DEFAULT 0,
                expires  INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_g18_rt_user ON g18_remote_tok(user_id);
        ");
    }
    if ($version < 25) {
        // 📜 Regel-Zentrale – Übersetzungen (inc/modules/regeln.php „Übersetzungen“): je Regel (Dienst + Bereich + stabile Kennung ref) und Sprache
        // (en | fr | ja) eine Zeile; quelle = Prüfsumme des deutschen Textes beim Übersetzen (weicht sie ab → „veraltet“). Deutsch bleibt die Quelle
        // in rules_items. Unabhängig von den Fassungen, damit unveränderte Regeln ihre Übersetzung behalten. Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS rules_tr (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                dienst     TEXT NOT NULL,
                bereich    TEXT NOT NULL,
                ref        TEXT NOT NULL,
                sprache    TEXT NOT NULL,
                titel      TEXT NOT NULL DEFAULT '',
                inhalt     TEXT NOT NULL DEFAULT '',
                hinweis    TEXT NOT NULL DEFAULT '',
                quelle     TEXT NOT NULL DEFAULT '',
                user_id    INTEGER,
                user_name  TEXT NOT NULL DEFAULT '',
                updated    INTEGER NOT NULL DEFAULT 0,
                UNIQUE (dienst, bereich, ref, sprache)
            );
        ");
    }
    if ($version < 26) {
        // Anmeldung mit Telegram (inc/modules/tglogin.php): Verknüpfung Telegram-ID ↔ GhostID, eindeutig in beide Richtungen
        // (tg_id = Primärschlüssel, user_id eindeutig). Gespeichert nur ID, Benutzername, Anzeigename – nie das Profilbild.
        // tg_replay: Prüfsumme bereits benutzter Anmelde-Datensätze (1 Tag, gegen Wiederverwendung). Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS tg_links (
                tg_id     TEXT PRIMARY KEY,
                user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                username  TEXT NOT NULL DEFAULT '',
                name      TEXT NOT NULL DEFAULT '',
                linked    INTEGER NOT NULL DEFAULT 0
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_tg_links_user ON tg_links(user_id);
            CREATE TABLE IF NOT EXISTS tg_replay (
                h     TEXT PRIMARY KEY,
                seen  INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_tg_replay_seen ON tg_replay(seen);
        ");
    }
    if ($version < 27) {
        // 🔞 *** (CHANGELOG-NSFW.md) GhostBot auf Telegram – Freischaltung je Person für X Stunden (inc/modules/telegram18.php). Eine Zeile je
        // Konto; ended > 0 = vorzeitig beendet. Mitgliedschaften speichert nur der Bot. Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS t18_unlock (
                user_id      INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                valid_until  INTEGER NOT NULL DEFAULT 0,
                hours        INTEGER NOT NULL DEFAULT 0,
                created      INTEGER NOT NULL DEFAULT 0,
                ended        INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 28) {
        // 📮 Team-Postfächer (inc/modules/inbox.php „Team-Postfächer“): Mails an contact@, info@, support@, webmaster@, admin@ und die RFC-2142-Adressen
        // landen EINMAL in einem gemeinsamen Postfach (box = lokaler Teil) statt als Kopie bei jeder RootAdmin. Spalten wie inbox_mail (ohne Konto),
        // gelesen/Stern/Spam/Papierkorb gelten für alle mit Recht admin.mail.read. inbox_sent.team_box: aus einem Team-Postfach gesendet ('' = eigenes).
        // Rein additiv; Mails, die schon bei RootAdmins liegen, bleiben dort.
        $db->exec("
            CREATE TABLE IF NOT EXISTS team_mail (
                id                  INTEGER PRIMARY KEY AUTOINCREMENT,
                box                 TEXT NOT NULL,
                from_addr           TEXT NOT NULL DEFAULT '',
                from_name           TEXT NOT NULL DEFAULT '',
                subject             TEXT NOT NULL DEFAULT '',
                body_text           TEXT NOT NULL DEFAULT '',
                body_html_sanitized TEXT NOT NULL DEFAULT '',
                received            INTEGER NOT NULL DEFAULT 0,
                read_at             INTEGER,
                deleted_at          INTEGER,
                size                INTEGER NOT NULL DEFAULT 0,
                message_id          TEXT NOT NULL DEFAULT '',
                attachments         INTEGER NOT NULL DEFAULT 0,
                spam                INTEGER NOT NULL DEFAULT 0,
                rcpt                TEXT NOT NULL DEFAULT '',
                kind                TEXT NOT NULL DEFAULT '',
                folder_id           INTEGER,
                starred             INTEGER NOT NULL DEFAULT 0,
                trashed_at          INTEGER,
                score               INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_team_mail_box ON team_mail(box, received);
            ALTER TABLE inbox_sent ADD COLUMN team_box TEXT NOT NULL DEFAULT '';
        ");
    }
    if ($version < 29) {
        // Konto-Schutz (inc/modules/kontoschutz.php, Besitzerin 2026-12-23): Reifezeit neuer Faktoren (0 = Bestand = reif), alte E-Mail-Adresse,
        // offene Änderungen mit verschlüsseltem Vorher-Stand, im Postfach gesperrte Meldungen. Rein additiv.
        $db->exec("
            ALTER TABLE users ADD COLUMN totp_ripe INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN rec_ripe INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN pw_ripe INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN email_old TEXT NOT NULL DEFAULT '';
            ALTER TABLE users ADD COLUMN email_old_verified INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN email_old_until INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN email_hold_until INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE webauthn_credentials ADD COLUMN ripe_at INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE inbox_mail ADD COLUMN locked_until INTEGER NOT NULL DEFAULT 0;
            CREATE TABLE IF NOT EXISTS acc_cases (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                created  INTEGER NOT NULL DEFAULT 0,
                expires  INTEGER NOT NULL DEFAULT 0,
                state    TEXT NOT NULL DEFAULT 'open',
                snapshot TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_acc_cases_user ON acc_cases(user_id);
            CREATE TABLE IF NOT EXISTS acc_changes (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                case_id       INTEGER NOT NULL DEFAULT 0,
                user_id       INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                kind          TEXT NOT NULL DEFAULT '',
                created       INTEGER NOT NULL DEFAULT 0,
                device        TEXT NOT NULL DEFAULT '',
                token_hash    TEXT NOT NULL DEFAULT '',
                token_expires INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_acc_changes_user ON acc_changes(user_id);
        ");
    }
    if ($version < 30) {   // Medien-Ablage (Besitzerin 2026-12-23): Warteschlange „in meinen Speicher“ – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS medien_ablage (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                modus    TEXT NOT NULL DEFAULT 'sfw',
                quelle   TEXT NOT NULL DEFAULT '',
                post_id  TEXT NOT NULL DEFAULT '',
                url      TEXT NOT NULL DEFAULT '',
                name     TEXT NOT NULL DEFAULT '',
                beleg    TEXT NOT NULL DEFAULT '',
                status   TEXT NOT NULL DEFAULT 'neu',
                fehler   TEXT NOT NULL DEFAULT '',
                versuche INTEGER NOT NULL DEFAULT 0,
                bytes    INTEGER NOT NULL DEFAULT 0,
                created  INTEGER NOT NULL DEFAULT 0,
                done     INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_medien_ablage_user ON medien_ablage(user_id);
        ");
    }
    if ($version < 31) {
        // Einzelne Rechte je Konto (inc/core/userperms.php): nur Geben, expires NULL = unbefristet. Rein additiv.
        $db->exec("
            CREATE TABLE IF NOT EXISTS user_permissions (
                user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                permission TEXT NOT NULL,
                granted_by INTEGER,
                note       TEXT NOT NULL DEFAULT '',
                created    INTEGER NOT NULL DEFAULT 0,
                expires    INTEGER,
                PRIMARY KEY (user_id, permission)
            );
            CREATE INDEX IF NOT EXISTS idx_user_permissions_perm ON user_permissions(permission);
        ");
    }
    if ($version < 32) {   // Medien-Quelle „Storagebox“ (Besitzerin 2026-12-23): Index der eigenen Dateien (nur lesen) und dauerhaft Ausgeblendetes – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS medien_box (
                id     TEXT PRIMARY KEY,
                path   TEXT NOT NULL,
                phash  TEXT NOT NULL UNIQUE,
                folder TEXT NOT NULL DEFAULT '',
                name   TEXT NOT NULL DEFAULT '',
                search TEXT NOT NULL,
                size   INTEGER NOT NULL DEFAULT 0,
                mtime  INTEGER NOT NULL DEFAULT 0,
                kind   TEXT NOT NULL DEFAULT '',
                hidden INTEGER NOT NULL DEFAULT 0,
                seen   INTEGER NOT NULL DEFAULT 0,
                rnd    INTEGER NOT NULL DEFAULT 0,
                chk    INTEGER NOT NULL DEFAULT 0,
                thumb  INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_medien_box_new ON medien_box(hidden, mtime);
            CREATE TABLE IF NOT EXISTS medien_box_hidden (
                hkey   TEXT PRIMARY KEY,
                ref    TEXT NOT NULL DEFAULT '',
                name   TEXT NOT NULL DEFAULT '',
                reason TEXT NOT NULL DEFAULT '',
                by_id  INTEGER NOT NULL DEFAULT 0,
                at     INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 33) {   // GhostPush (inc/modules/ghostpush.php): Geräte je Konto (Thema verschlüsselt, kein Passwort), Warteschlange, Drossel, Tageszähler – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS gp_devices (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                name      TEXT NOT NULL DEFAULT '',
                ntfy_user TEXT NOT NULL UNIQUE,
                topic     TEXT NOT NULL,
                created   INTEGER NOT NULL DEFAULT 0,
                last_ok   INTEGER NOT NULL DEFAULT 0,
                state     TEXT NOT NULL DEFAULT 'neu'
            );
            CREATE INDEX IF NOT EXISTS idx_gp_devices_user ON gp_devices(user_id);
            CREATE TABLE IF NOT EXISTS gp_queue (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                device_id  INTEGER NOT NULL REFERENCES gp_devices(id) ON DELETE CASCADE,
                art        TEXT NOT NULL,
                ref        TEXT NOT NULL DEFAULT '',
                created    INTEGER NOT NULL DEFAULT 0,
                not_before INTEGER NOT NULL DEFAULT 0,
                claimed    INTEGER NOT NULL DEFAULT 0,
                tries      INTEGER NOT NULL DEFAULT 0,
                state      TEXT NOT NULL DEFAULT 'neu'
            );
            CREATE INDEX IF NOT EXISTS idx_gp_queue_due ON gp_queue(state, not_before);
            CREATE INDEX IF NOT EXISTS idx_gp_queue_device ON gp_queue(device_id);
            CREATE TABLE IF NOT EXISTS gp_throttle (
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                k       TEXT NOT NULL,
                last    INTEGER NOT NULL DEFAULT 0,
                n       INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, k)
            );
            CREATE TABLE IF NOT EXISTS gp_daily (
                day        TEXT PRIMARY KEY,
                gesendet   INTEGER NOT NULL DEFAULT 0,
                fehler     INTEGER NOT NULL DEFAULT 0,
                gedrosselt INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 34) {   // 🔗 GhostLinks (inc/modules/ghostlinks.php) – rein additiv. Zähler ohne jede Angabe zur Person.
        $db->exec("
            CREATE TABLE IF NOT EXISTS gl_links (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                code         TEXT NOT NULL UNIQUE,
                user_id      INTEGER NOT NULL,   -- ohne Fremdschlüssel: verwaiste Zeilen halten das Kürzel weiter belegt (kein Kapern gedruckter Codes)
                target       TEXT NOT NULL,
                title        TEXT NOT NULL DEFAULT '',
                note         TEXT NOT NULL DEFAULT '',
                created      INTEGER NOT NULL DEFAULT 0,
                updated      INTEGER NOT NULL DEFAULT 0,
                expires      INTEGER NOT NULL DEFAULT 0,
                max_hits     INTEGER NOT NULL DEFAULT 0,
                hits         INTEGER NOT NULL DEFAULT 0,
                pass_hash    TEXT NOT NULL DEFAULT '',
                active       INTEGER NOT NULL DEFAULT 1,
                adult        INTEGER NOT NULL DEFAULT 0,
                blocked      INTEGER NOT NULL DEFAULT 0,
                block_reason TEXT NOT NULL DEFAULT '',
                approved     INTEGER NOT NULL DEFAULT 0,
                marks        TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_gl_links_user ON gl_links(user_id);
            CREATE TABLE IF NOT EXISTS gl_days (
                link_id INTEGER NOT NULL,
                day     TEXT NOT NULL,
                kind    TEXT NOT NULL,
                n       INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (link_id, day, kind)
            );
            CREATE TABLE IF NOT EXISTS gl_marks (
                link_id INTEGER NOT NULL,
                mark    TEXT NOT NULL,
                n       INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (link_id, mark)
            );
            CREATE TABLE IF NOT EXISTS gl_held (
                code  TEXT PRIMARY KEY,
                bis   INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS gl_quota (
                user_id INTEGER NOT NULL,
                day     TEXT NOT NULL,
                n       INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, day)
            );
            CREATE TABLE IF NOT EXISTS gl_reports (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                link_id    INTEGER NOT NULL,
                code       TEXT NOT NULL,
                reason     TEXT NOT NULL DEFAULT '',
                note       TEXT NOT NULL DEFAULT '',
                created    INTEGER NOT NULL DEFAULT 0,
                status     TEXT NOT NULL DEFAULT 'open',
                handled_by INTEGER NOT NULL DEFAULT 0,
                handled_at INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_gl_reports_link ON gl_reports(link_id);
        ");
    }
    if ($version < 35) {   // GhostPush für Mitglieder (inc/modules/ghostpush.php): Browser-Warteschlange, Kennzeichen „bekommt Server-Warnungen“ – rein additiv
        // vorhandene Geräte stammen alle aus E1 (Besitzerin/RootAdmin mit Zwei-Faktor) → Standard 1; neue Geräte setzen den Wert immer selbst
        if (!in_array('warn', db_columns($db, 'gp_devices'), true)) $db->exec('ALTER TABLE gp_devices ADD COLUMN warn INTEGER NOT NULL DEFAULT 1');
        // Browser-Abos bekommen den Zweck: vorhandene stammen aus VRC Nexus und bekamen schon den Postfach-Hinweis → beide Kennzeichen, niemand verliert etwas
        $db->exec('CREATE TABLE IF NOT EXISTS push_subs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, endpoint TEXT NOT NULL UNIQUE, p256dh TEXT NOT NULL, auth TEXT NOT NULL,
                   ua TEXT NOT NULL DEFAULT \'\', created INTEGER NOT NULL, last_ok INTEGER NOT NULL DEFAULT 0, fails INTEGER NOT NULL DEFAULT 0)');
        // je Spalte einzeln und mit Standard 1: MariaDB schreibt jedes ALTER sofort fest, ein abgebrochener Aufstieg lässt sich so wiederholen (webpush_save setzt beide selbst)
        foreach (['nexus', 'gp'] as $c) if (!in_array($c, db_columns($db, 'push_subs'), true)) $db->exec('ALTER TABLE push_subs ADD COLUMN ' . $c . ' INTEGER NOT NULL DEFAULT 1');
        $db->exec("
            CREATE TABLE IF NOT EXISTS gp_web (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                sub_id     INTEGER NOT NULL,
                art        TEXT NOT NULL,
                created    INTEGER NOT NULL DEFAULT 0,
                not_before INTEGER NOT NULL DEFAULT 0,
                claimed    INTEGER NOT NULL DEFAULT 0,
                tries      INTEGER NOT NULL DEFAULT 0,
                state      TEXT NOT NULL DEFAULT 'neu'
            );
            CREATE INDEX IF NOT EXISTS idx_gp_web_due ON gp_web(state, not_before);
            CREATE INDEX IF NOT EXISTS idx_gp_web_user ON gp_web(user_id);
        ");
    }
    if ($version < 36) {   // 🌍 GhostTranslate (inc/modules/ghosttranslate.php) – rein additiv: Zeichenzähler und verschlüsselter Zwischenspeicher, nie Texte im Klartext
        $db->exec("
            CREATE TABLE IF NOT EXISTS gt_usage (
                scope  TEXT NOT NULL,
                period TEXT NOT NULL,
                chars  INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (scope, period)
            );
            CREATE TABLE IF NOT EXISTS gt_cache (
                h       TEXT PRIMARY KEY,
                data    TEXT NOT NULL,
                expires INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_gt_cache_expires ON gt_cache(expires);
        ");
    }
    if ($version < 37 && !in_array('ordner', db_columns($db, 'medien_ablage'), true)) $db->exec("ALTER TABLE medien_ablage ADD COLUMN ordner TEXT NOT NULL DEFAULT ''");   // Unterordner im eigenen Speicher ('' = Hauptordner) – rein additiv
    if ($version < 38) {   // Video-Downloader (inc/modules/video_dl.php): eigene Warteschlange – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS video_dl (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                quelle   TEXT NOT NULL DEFAULT '',
                art      TEXT NOT NULL DEFAULT 'video',
                vid      TEXT NOT NULL DEFAULT '',
                qual     TEXT NOT NULL DEFAULT 'best',
                ziel     TEXT NOT NULL DEFAULT 'geraet',
                ordner   TEXT NOT NULL DEFAULT '',
                status   TEXT NOT NULL DEFAULT 'neu',
                fehler   TEXT NOT NULL DEFAULT '',
                versuche INTEGER NOT NULL DEFAULT 0,
                gebremst INTEGER NOT NULL DEFAULT 0,
                hinten   INTEGER NOT NULL DEFAULT 0,
                datei    TEXT NOT NULL DEFAULT '',
                name     TEXT NOT NULL DEFAULT '',
                bytes    INTEGER NOT NULL DEFAULT 0,
                created  INTEGER NOT NULL DEFAULT 0,
                done     INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_video_dl_user ON video_dl(user_id);
        ");
    }
    if ($version < 39) {   // GhostMedia YouTube (inc/modules/medien_yt.php): Abos und Sperrliste je Konto, gemeinsamer Kanal-Zwischenspeicher – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS yt_subs (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                channel_id TEXT NOT NULL,
                name       TEXT NOT NULL DEFAULT '',
                created    INTEGER NOT NULL DEFAULT 0,
                UNIQUE (user_id, channel_id)
            );
            CREATE TABLE IF NOT EXISTS yt_blocks (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                kind    TEXT NOT NULL,
                value   TEXT NOT NULL,
                label   TEXT NOT NULL DEFAULT '',
                created INTEGER NOT NULL DEFAULT 0,
                UNIQUE (user_id, kind, value)
            );
            CREATE TABLE IF NOT EXISTS yt_channels (
                channel_id TEXT PRIMARY KEY,
                name       TEXT NOT NULL DEFAULT '',
                items      TEXT NOT NULL DEFAULT '',
                fetched_at INTEGER NOT NULL DEFAULT 0,
                fail_at    INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 41) {   // GhostPlaner – Bahn (inc/modules/bahn.php): kurzlebiger Zwischenspeicher ohne Personenbezug und Zähler ohne Strecken – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS bahn_cache (h VARCHAR(64) NOT NULL PRIMARY KEY, data TEXT NOT NULL, expires INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS idx_bahn_cache_exp ON bahn_cache(expires);
            CREATE TABLE IF NOT EXISTS bahn_rate (scope VARCHAR(40) NOT NULL, period VARCHAR(20) NOT NULL, n INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (scope, period));
        ");
    }
    if ($version < 42) {   // GhostPlaner (inc/modules/conplan/store.php): Pläne je Konto, Kalender-Abo nur als Prüfsumme – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS planer_accounts (
                user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                data    TEXT NOT NULL,
                minute  INTEGER NOT NULL DEFAULT 0,
                hits    INTEGER NOT NULL DEFAULT 0,
                updated INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS planer_plans (
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                id      VARCHAR(40) NOT NULL,
                pos     INTEGER NOT NULL DEFAULT 0,
                art     VARCHAR(12) NOT NULL DEFAULT 'con',
                data    TEXT NOT NULL,
                updated INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, id)
            );
            CREATE TABLE IF NOT EXISTS planer_feeds (
                user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                hash    VARCHAR(64) NOT NULL UNIQUE,
                created INTEGER NOT NULL DEFAULT 0,
                minute  INTEGER NOT NULL DEFAULT 0,
                hits    INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 43) {   // Kontolöschung in den angeschlossenen Diensten (inc/modules/konto_dienste.php): dauerhafte Aufträge je Dienst – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS konto_dienste (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                uid      INTEGER NOT NULL,
                dienst   TEXT NOT NULL,
                kennung  TEXT NOT NULL DEFAULT '',
                stand    TEXT NOT NULL DEFAULT 'offen',
                grund    TEXT NOT NULL DEFAULT '',
                versuche INTEGER NOT NULL DEFAULT 0,
                next_try INTEGER NOT NULL DEFAULT 0,
                err      TEXT NOT NULL DEFAULT '',
                created  INTEGER NOT NULL DEFAULT 0,
                ab       INTEGER NOT NULL DEFAULT 0,
                halt     INTEGER NOT NULL DEFAULT 0,
                erst     INTEGER NOT NULL DEFAULT 0,
                lief     INTEGER NOT NULL DEFAULT 0,
                UNIQUE (uid, dienst, kennung)
            );
            CREATE TABLE IF NOT EXISTS konto_dienste_frei (
                uid  INTEGER PRIMARY KEY,
                ts   INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS konto_dienste_sozial (
                uid  INTEGER PRIMARY KEY,
                art  TEXT NOT NULL DEFAULT 'sperre',
                ts   INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_konto_dienste_offen ON konto_dienste(stand, next_try);
            CREATE TABLE IF NOT EXISTS namens_sperre (
                h    TEXT PRIMARY KEY,
                art  TEXT NOT NULL DEFAULT '',
                bis  INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_namens_sperre_bis ON namens_sperre(bis);
        ");
        // ab jetzt werden die Dienste automatisch mitgelöscht; für frühere Löschungen war nur Stilllegen zugesagt (konto_dienste.php kdl_seit)
        $db->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES ('kdl_seit', ?)")->execute([(string)time()]);
    }
    if ($version < 44) {   // GhostMedia-Webhooks (inc/modules/medien_webhook.php): Liste, Warteschlange, Verlauf – rein additiv, unabhängig von 43
        $db->exec("
            CREATE TABLE IF NOT EXISTS mwh_hooks (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                name       TEXT NOT NULL DEFAULT '',
                adresse    TEXT NOT NULL,
                ende       TEXT NOT NULL DEFAULT '',
                bereich    TEXT NOT NULL DEFAULT 'sfw',
                aktiv      INTEGER NOT NULL DEFAULT 1,
                absender   TEXT NOT NULL DEFAULT '',
                channel_id TEXT NOT NULL DEFAULT '',
                guild_id   TEXT NOT NULL DEFAULT '',
                pos        INTEGER NOT NULL DEFAULT 0,
                used       INTEGER NOT NULL DEFAULT 0,
                fehler     TEXT NOT NULL DEFAULT '',
                alter_ok   INTEGER NOT NULL DEFAULT 0,
                wid        TEXT NOT NULL DEFAULT '',
                ziel       TEXT NOT NULL DEFAULT '',
                created    INTEGER NOT NULL DEFAULT 0,
                updated    INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_mwh_hooks_user ON mwh_hooks(user_id);
            CREATE TABLE IF NOT EXISTS mwh_jobs (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                nsfw      INTEGER NOT NULL DEFAULT 1,
                nachricht TEXT NOT NULL,
                quelle    INTEGER NOT NULL DEFAULT 1,
                spoiler   INTEGER NOT NULL DEFAULT 0,
                hinweis   TEXT NOT NULL DEFAULT '',
                einmal    TEXT NOT NULL DEFAULT '',
                bestaetig TEXT NOT NULL DEFAULT '',
                status    TEXT NOT NULL DEFAULT 'offen',
                created   INTEGER NOT NULL DEFAULT 0,
                done      INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_mwh_jobs_user ON mwh_jobs(user_id);
            CREATE TABLE IF NOT EXISTS mwh_items (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id   INTEGER NOT NULL,
                user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                hook_id  INTEGER NOT NULL,
                nsfw     INTEGER NOT NULL DEFAULT 1,
                bereich  TEXT NOT NULL DEFAULT 'sfw',
                ziel     TEXT NOT NULL DEFAULT '',
                anlauf   INTEGER NOT NULL DEFAULT 0,
                zuletzt  INTEGER NOT NULL DEFAULT 0,
                frei     INTEGER NOT NULL DEFAULT 0,
                daten    TEXT NOT NULL,
                status   TEXT NOT NULL DEFAULT 'neu',
                fehler   TEXT NOT NULL DEFAULT '',
                versuche INTEGER NOT NULL DEFAULT 0,
                ab       INTEGER NOT NULL DEFAULT 0,
                created  INTEGER NOT NULL DEFAULT 0,
                done     INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_mwh_items_job ON mwh_items(job_id);
            CREATE INDEX IF NOT EXISTS idx_mwh_items_offen ON mwh_items(status, ab);
            CREATE INDEX IF NOT EXISTS idx_mwh_items_user ON mwh_items(user_id);
            CREATE TABLE IF NOT EXISTS mwh_log (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                hook_id   INTEGER NOT NULL DEFAULT 0,
                hook_name TEXT NOT NULL DEFAULT '',
                nsfw      INTEGER NOT NULL DEFAULT 1,
                bilder    INTEGER NOT NULL DEFAULT 0,
                ok        INTEGER NOT NULL DEFAULT 1,
                hinweis   TEXT NOT NULL DEFAULT '',
                at        INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_mwh_log_user ON mwh_log(user_id);
            CREATE TABLE IF NOT EXISTS mwh_audit (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL DEFAULT 0,
                wer     TEXT NOT NULL DEFAULT '',
                was     TEXT NOT NULL DEFAULT '',
                detail  TEXT NOT NULL,
                nsfw    INTEGER NOT NULL DEFAULT 1,
                at      INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_mwh_audit_at ON mwh_audit(at);
            CREATE TABLE IF NOT EXISTS mwh_rate (
                k      VARCHAR(40) NOT NULL PRIMARY KEY,
                takte  TEXT NOT NULL,
                sperre INTEGER NOT NULL DEFAULT 0,
                at     INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 45) {   // GhostBuild (inc/modules/pcbau.php): Setups je Konto, Teilen-Adresse nur als Prüfsumme – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS pcbau_setups (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                name    VARCHAR(100) NOT NULL DEFAULT '',
                data    TEXT NOT NULL,
                share   VARCHAR(64) UNIQUE,
                created INTEGER NOT NULL DEFAULT 0,
                updated INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_pcbau_setups_user ON pcbau_setups(user_id);
            CREATE TABLE IF NOT EXISTS pcbau_bremse (
                user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                minute  INTEGER NOT NULL DEFAULT 0,
                hits    INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 46) {   // Zweite Adresse je Konto auf zusätzlichen Domains (inc/modules/mailcow.php): vom Abgleich bestätigte Aliasse – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS mailcow_zweit (
                address TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL,
                senden  INTEGER NOT NULL DEFAULT 0,
                updated INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_mailcow_zweit_user ON mailcow_zweit(user_id);
        ");
    }
    if ($version < 47) {   // GhostLabels (inc/modules/ghostlabels.php): Wünsche und Einwilligungen, eigene Abzeichen, Anmelde-Zwischenstand – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS lbl_person (
                did        VARCHAR(190) NOT NULL PRIMARY KEY,
                user_id    INTEGER,
                age_ok     INTEGER NOT NULL DEFAULT 0,
                first_seen INTEGER NOT NULL DEFAULT 0,
                updated    INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_lbl_person_user ON lbl_person(user_id);
            CREATE TABLE IF NOT EXISTS lbl_badge (
                did             VARCHAR(190) NOT NULL,
                val             VARCHAR(64) NOT NULL,
                state           VARCHAR(10) NOT NULL DEFAULT 'off',
                sent_at         BIGINT NOT NULL DEFAULT 0,
                seit            BIGINT NOT NULL DEFAULT 0,
                source          VARCHAR(10) NOT NULL DEFAULT '',
                granted_by      INTEGER,
                consent_version VARCHAR(20) NOT NULL DEFAULT '',
                consented_at    INTEGER NOT NULL DEFAULT 0,
                changed_at      INTEGER NOT NULL DEFAULT 0,
                invite_expires  INTEGER,
                PRIMARY KEY (did, val)
            );
            CREATE TABLE IF NOT EXISTS lbl_badge_def (
                val      VARCHAR(64) NOT NULL PRIMARY KEY,
                art      VARCHAR(10) NOT NULL,
                zustand  VARCHAR(20) NOT NULL DEFAULT 'aktiv',
                angelegt INTEGER NOT NULL,
                name_de  TEXT NOT NULL,
                name_en  TEXT NOT NULL,
                text_de  TEXT NOT NULL,
                text_en  TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS lbl_block (
                did     VARCHAR(190) NOT NULL PRIMARY KEY,
                reason  TEXT NOT NULL,
                by_user INTEGER NOT NULL DEFAULT 0,
                at      INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS lbl_log (
                id     INTEGER PRIMARY KEY AUTOINCREMENT,
                at     INTEGER NOT NULL DEFAULT 0,
                actor  VARCHAR(30) NOT NULL DEFAULT '',
                did    VARCHAR(190) NOT NULL DEFAULT '',
                val    VARCHAR(64) NOT NULL DEFAULT '',
                action VARCHAR(30) NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_lbl_log_did ON lbl_log(did);
            CREATE TABLE IF NOT EXISTS lbl_state (
                state   VARCHAR(64) NOT NULL PRIMARY KEY,
                sess    VARCHAR(64) NOT NULL,
                did     VARCHAR(190) NOT NULL,
                data    TEXT NOT NULL,
                expires INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS lbl_nonce (
                nonce VARCHAR(32) NOT NULL PRIMARY KEY,
                at    INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS lbl_rate (
                k   VARCHAR(200) NOT NULL PRIMARY KEY,
                n   INTEGER NOT NULL DEFAULT 0,
                bis INTEGER NOT NULL DEFAULT 0
            );
        ");
    }
    if ($version < 48) site_pages_access_members($db);   // Zugriff „members“ (für Gäste unsichtbar) in der CHECK-Regel von pages.access
    if ($version < 49) {   // 🌍 GhostTranslate: Wortliste (user_id 0 = gemeinsam) – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS gt_words (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL DEFAULT 0,
                term    TEXT NOT NULL,
                term_key VARCHAR(64) NOT NULL DEFAULT '',
                trans   TEXT NOT NULL DEFAULT '{}',
                nocase  INTEGER NOT NULL DEFAULT 1
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_gt_words_term ON gt_words(user_id, term_key);
        ");
        require_once __DIR__ . '/../modules/ghosttranslate_woerter.php';
        gt_words_seed($db, __DIR__ . '/../data/ghosttranslate-woerter.tsv');
    }
    if ($version < 50) {   // AT-Protokoll-Verbindungen (inc/modules/atproto_client.php): Token und DPoP-Schlüssel nur verschlüsselt, Anmelde-Zwischenstand – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS atpc_session (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id     INTEGER NOT NULL,
                did         VARCHAR(190) NOT NULL,
                handle      VARCHAR(253) NOT NULL DEFAULT '',
                pds         VARCHAR(255) NOT NULL,
                data        TEXT NOT NULL,
                state       VARCHAR(12) NOT NULL DEFAULT 'ok',
                nonce       VARCHAR(500) NOT NULL DEFAULT '',
                pause_until INTEGER NOT NULL DEFAULT 0,
                lock_until  INTEGER NOT NULL DEFAULT 0,
                lock_token  VARCHAR(32) NOT NULL DEFAULT '',
                created     INTEGER NOT NULL DEFAULT 0,
                updated     INTEGER NOT NULL DEFAULT 0,
                UNIQUE (user_id, did)
            );
            CREATE TABLE IF NOT EXISTS atpc_flow (
                state   VARCHAR(64) NOT NULL PRIMARY KEY,
                user_id INTEGER NOT NULL,
                sess    VARCHAR(64) NOT NULL,
                data    TEXT NOT NULL,
                expires INTEGER NOT NULL
            );
        ");
    }
    if ($version < 51) {   // AT-Protokoll: Entwürfe (verschlüsselt) und Sende-Stände gegen doppeltes Absenden – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS atpc_draft (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                data    TEXT NOT NULL,
                updated INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS atpc_pub (
                user_id    INTEGER NOT NULL,
                einmal     VARCHAR(40) NOT NULL,
                session_id INTEGER NOT NULL DEFAULT 0,
                data       TEXT NOT NULL,
                lock_until INTEGER NOT NULL DEFAULT 0,
                updated    INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, einmal)
            );
        ");
    }
    if ($version < 52) {   // GhostSky-Mitteilungen (inc/modules/ghostsky_notify.php): Merker und GhostPush-Wahl je Verbindung, Anzahl in der Browser-Warteschlange – rein additiv
        $db->exec("
            CREATE TABLE IF NOT EXISTS atpc_notify (
                session_id INTEGER NOT NULL PRIMARY KEY,
                user_id    INTEGER NOT NULL,
                push       INTEGER NOT NULL DEFAULT 0,
                arts       VARCHAR(120) NOT NULL DEFAULT '',
                since      INTEGER NOT NULL DEFAULT 0,
                next_at    INTEGER NOT NULL DEFAULT 0,
                fails      INTEGER NOT NULL DEFAULT 0,
                done       TEXT NOT NULL,
                seen_at    VARCHAR(40) NOT NULL DEFAULT ''
            );
        ");
        if (!in_array('ref', db_columns($db, 'gp_web'), true)) $db->exec("ALTER TABLE gp_web ADD COLUMN ref VARCHAR(32) NOT NULL DEFAULT ''");
    }
    $db->exec('PRAGMA user_version = ' . SITE_SCHEMA_VERSION);
    $db->commit();
    if ($version < 12) site_roles_seed($db);
    if ($version < 13) site_media_seed($db);
    if ($version < 15) site_guest_seed($db);
    if ($version < 19) site_community_seed($db);
    if ($version < 35) site_push_seed($db);
    if ($version < 36) site_translate_seed($db);
    if ($version < 41) site_planer_seed($db);

    site_import_legacy($db);
}

/**
 * Migration 13 (Daten, Besitzerin 2026-12-07 „Medien“): das neue Recht media.browse bekommen die Standardrolle („Mitglied“ bzw. die
 * Registrierungs-Rolle) und jede Rolle, die schon die 18+-Galerie öffnen durfte (nsfw.browse) – niemand verliert Favoriten/Suchen.
 * Rein additiv und idempotent (INSERT OR IGNORE); Systemrollen haben ohnehin alle Rechte. Nimmt eine Admin das Recht später weg, bleibt es weg.
 */
function site_media_seed(PDO $db): void {
    $one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
    $ids = [];
    $def = (int)$one("SELECT value FROM settings WHERE key = 'reg_role'");
    if (!$def || !$one("SELECT id FROM roles WHERE id = ? AND is_system = 0 AND kind = 'normal'", [$def])) $def = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 AND kind = 'normal' ORDER BY id LIMIT 1");
    if ($def) $ids[] = $def;
    $st = $db->prepare('SELECT role_id FROM role_permissions WHERE permission = ?'); $st->execute(['nsfw.browse']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $ids[] = (int)$rid;
    $ins = $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)');
    foreach (array_unique($ids) as $rid) $ins->execute([$rid, 'media.browse']);
}

/**
 * Migration 36 (Daten): „ghosttranslate.use“ ist für Mitglieder an – die Registrierungs-/Mitgliedsrolle bekommt es, ebenso jede normale Rolle
 * mit „community.use“. Nie die Gast-Rolle, nie Trenner/Farben/verwaltete Rollen. Rein additiv und idempotent; später entzogen bleibt entzogen.
 */
function site_translate_seed(PDO $db): void {
    $one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
    $ids = [];
    $def = (int)$one("SELECT value FROM settings WHERE key = 'reg_role'");
    if (!$def || !$one("SELECT id FROM roles WHERE id = ? AND is_system = 0 AND kind = 'normal'", [$def])) $def = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 AND kind = 'normal' ORDER BY id LIMIT 1");
    if ($def) $ids[] = $def;
    $st = $db->prepare("SELECT p.role_id FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE p.permission = ? AND r.kind = 'normal'"); $st->execute(['community.use']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $ids[] = (int)$rid;
    $ins = $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)');
    foreach (array_unique($ids) as $rid) $ins->execute([$rid, 'ghosttranslate.use']);
}

/**
 * Migration 41 (Daten): „planer.use“ (GhostPlaner – Bahn) ist für Mitglieder an – Muster wie „ghosttranslate.use“: Registrierungs-/
 * Mitgliedsrolle und jede normale Rolle mit „community.use“. Rein additiv und idempotent; später entzogen bleibt entzogen.
 */
function site_planer_seed(PDO $db): void {
    $one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
    $ids = [];
    $def = (int)$one("SELECT value FROM settings WHERE key = 'reg_role'");
    if (!$def || !$one("SELECT id FROM roles WHERE id = ? AND is_system = 0 AND kind = 'normal'", [$def])) $def = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 AND kind = 'normal' ORDER BY id LIMIT 1");
    if ($def) $ids[] = $def;
    $st = $db->prepare("SELECT p.role_id FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE p.permission = ? AND r.kind = 'normal'"); $st->execute(['community.use']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $ids[] = (int)$rid;
    $ins = $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)');
    foreach (array_unique($ids) as $rid) $ins->execute([$rid, 'planer.use']);
}

/**
 * Migration 19 (Daten, Besitzerin 2026-12-18 „GhostID = Nexus-Konto“, docs/ghostid-zugang.md): neues Recht „community.use“ (GhostCommunity
 * mit der GhostID, ohne VRChat) – Standard an für Mitglieder: die Registrierungs-/Mitgliedsrolle bekommt es, ebenso jede Rolle, die schon
 * „vrcx.access“ hat (die nutzt die Community heute über VRC Nexus Web). Nie die Gast-Rolle (Art „gast“), nie Trenner/Farben/verwaltete Rollen.
 * Rein additiv und idempotent (INSERT OR IGNORE) – bestehende Rechte bleiben unverändert.
 */
function site_community_seed(PDO $db): void {
    $one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
    $ids = [];
    $def = (int)$one("SELECT value FROM settings WHERE key = 'reg_role'");
    if (!$def || !$one("SELECT id FROM roles WHERE id = ? AND is_system = 0 AND kind = 'normal'", [$def])) $def = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 AND kind = 'normal' ORDER BY id LIMIT 1");
    if ($def) $ids[] = $def;
    $st = $db->prepare("SELECT p.role_id FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE p.permission = ? AND r.kind = 'normal'"); $st->execute(['vrcx.access']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $ids[] = (int)$rid;
    $ins = $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)');
    foreach (array_unique($ids) as $rid) $ins->execute([$rid, 'community.use']);
}

/**
 * Migration 35 (Daten): Recht „push.use“ (GhostPush für Mitglieder) – Standard an für die Registrierungs-/Mitgliedsrolle und jede normale
 * Rolle, die schon Rechte hat (nie Gast, Trenner, Farbe, verwaltete oder reine Zier-Rollen; Systemrollen haben ohnehin alles). Rein additiv,
 * läuft nur beim Aufstieg auf 35; wird es später entzogen, bleibt es weg.
 */
function site_push_seed(PDO $db): void {
    $ins = $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)');
    $st = $db->prepare("SELECT id FROM roles r WHERE kind = 'normal' AND is_system = 0 AND (EXISTS (SELECT 1 FROM role_permissions p WHERE p.role_id = r.id)
                        OR id = ? OR name = 'Mitglied')");
    $st->execute([(int)($db->query("SELECT value FROM settings WHERE key = 'reg_role'")->fetchColumn() ?: 0)]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $ins->execute([(int)$rid, 'push.use']);
}

/**
 * Migration 15 (Daten, Besitzerin 2026-12-13/14 „Gast“): Rolle „Gast“ für Besucher OHNE Konto (inc/core/roles.php, ROLE_GUEST_SLUG) – ganz
 * unten (Position 0), Art „gast“, ohne Rechte, ohne Mitglieder. Rein additiv und idempotent: gibt es die Kennung schon, passiert nichts; heißt
 * schon eine eigene Rolle „Gast“, bekommt die neue den Namen „Gast (ohne Konto)“. Bestehende Rechte bleiben unverändert (auch für chat.create:
 * das neue Recht bekommt niemand automatisch).
 */
function site_guest_seed(PDO $db): void {
    $one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
    if ($one('SELECT id FROM roles WHERE slug = ?', ['gast'])) return;
    $name = $one('SELECT id FROM roles WHERE name = ?', ['Gast']) ? 'Gast (ohne Konto)' : 'Gast';
    $db->prepare('INSERT INTO roles (name, description, color, is_system, icon, kind, slug, hoist, position) VALUES (?, ?, ?, 0, ?, ?, ?, 0, 0)')
       ->execute([$name, 'Besucher ohne Konto (nicht angemeldet) – nur ansehen, nie schreiben, nie 18+. Nicht vergebbar.', '#8696ab', '👤', 'gast', 'gast']);
}

/**
 * GhostNode-Rollen, die die Migration 12 anlegt (Besitzerin, 2026-12-05: „Rollen halt anpassen an GhostNode“) – Reihenfolge = Rang von oben
 * nach unten. slug => [Name, Symbol, Farbe, Beschreibung, Art, Systemrolle, getrennt anzeigen, Rechte]. Rein additiv: angelegt wird nur, was
 * es weder unter der Kennung noch unter dem Namen schon gibt; bestehende eigene Rollen bleiben unverändert. '@admin', '@redakteur' und
 * '@mitglied' stehen für die drei bisherigen Standardrollen (werden nur eingeordnet bzw. – solange unverändert – auf GhostNode angepasst).
 */
const SITE_ROLE_SEEDS = [
    'superadmin'    => ['SuperAdmin', '👑', '#f3c262', 'Alle Rechte der Webseite, verwaltet alle Rollen darunter (auch Admin). Vergibt nur die Besitzerin – mit Passwort + 2FA.', 'normal', 1, 0, []],
    '@admin'        => ['Admin', '🛡', '#8ee8f1', 'Darf alles – inklusive Benutzer und Rollen unterhalb von Admin.', 'normal', 1, 1, []],
    'sep_team'      => ['TEAM', '', '#8696ab', 'Trenner', 'trenner', 0, 0, []],
    'moderator'     => ['Moderator', '🔨', '#7fd4a8', 'Community-Moderation: Warnliste, Meldungen, Chat/Clubs, Sprachräume, Profilbilder, Auto-Moderation – keine Benutzer-/Rollenverwaltung, kein System.', 'normal', 0, 1,
        ['admin.access', 'users.view', 'nexus.community', 'furhub.moderate', 'collab.moderate', 'voice.moderate', 'automod.review', 'avatars.moderate', 'feedback.manage', 'creator.moderate']],
    'support'       => ['Support', '🧰', '#7fb2ff', 'Hilft Mitgliedern: sieht Benutzerliste, Protokoll und Statistik – ohne ändernde Rechte.', 'normal', 0, 1,
        ['users.view', 'audit.view', 'stats.view']],
    '@redakteur'    => ['Redakteur', '✍', '#38d5e6', 'Pflegt Inhalte: Links, Kalender, Countdowns, Feeds, eigene Seiten.', 'normal', 0, 0,
        ['links.edit', 'pages.edit', 'feed.edit', 'linkcheck.run', 'countdown.edit', 'calendar.edit', 'calendar.private', 'nsfw.view']],
    'gameserver'    => ['Gameserver-Team', '🎮', '#a3d977', 'GhostServers (Pelican) mit der GhostID + Widget „Gameserver“.', 'normal', 0, 0, ['panel.access']],
    'sep_community' => ['COMMUNITY', '', '#8696ab', 'Trenner', 'trenner', 0, 0, []],
    'creator'       => ['Creator', '🎨', '#b9a2fb', 'Wird automatisch vergeben: freigeschaltete Creator-Seite oder Nexus-Tag „creator“.', 'verwaltet', 0, 1, []],
    'supporter'     => ['Supporter', '💎', '#f9a8c9', 'Wird automatisch vergeben: Nexus-Lizenz mit dem Tag „Supporter“ (Ko-fi/Patreon). Nur ein Dank-Abzeichen – freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung.', 'verwaltet', 0, 1, []],
    'vrchat'        => ['VRChat verknüpft', '🔗', '#38d5e6', 'Wird automatisch vergeben: VRChat-Konto mit dem Konto verbunden (Nexus).', 'verwaltet', 0, 0, []],
    'verified18'    => ['Verified 18+', '🔞', '#ff8a8a', 'Wird automatisch vergeben: Nexus-Altersverifizierung (Verified 18+). Gibt selbst nie Zugang zum 18+-Bereich.', 'verwaltet', 0, 0, []],
    '@mitglied'     => ['Mitglied', '👤', '#50fa7b', 'Sieht geschützte Seiten und private Termine, darf nichts ändern.', 'normal', 0, 0, ['calendar.private']],
    'sep_farben'    => ['FARBEN', '', '#8696ab', 'Trenner', 'trenner', 0, 0, []],
    'farbe_cyan'    => ['Cyan', '', '#38d5e6', 'Farbrolle (nur Anzeige)', 'farbe', 0, 0, []],
    'farbe_gold'    => ['Gold', '', '#f3c262', 'Farbrolle (nur Anzeige)', 'farbe', 0, 0, []],
    'farbe_violett' => ['Violett', '', '#b9a2fb', 'Farbrolle (nur Anzeige)', 'farbe', 0, 0, []],
    'farbe_mint'    => ['Mint', '', '#7fd4a8', 'Farbrolle (nur Anzeige)', 'farbe', 0, 0, []],
    'farbe_rose'    => ['Rose', '', '#f9a8c9', 'Farbrolle (nur Anzeige)', 'farbe', 0, 0, []],
    'farbe_amber'   => ['Amber', '', '#f5b36b', 'Farbrolle (nur Anzeige)', 'farbe', 0, 0, []],
    'farbe_saphir'  => ['Saphir', '', '#8fb8ff', 'Farbrolle (nur Anzeige)', 'farbe', 0, 0, []],
];
/** unveränderte Beschreibungen der drei alten Standardrollen (Migration 1) – nur dann passt Migration 12 Name/Symbol/Farbe an */
const SITE_ROLE_OLD_DEFAULTS = [
    '@admin'     => ['Administrator', 'Darf alles – inklusive Benutzer und Rechte.'],
    '@redakteur' => ['Redakteur', 'Pflegt Inhalte: Links, Kalender, Countdowns, Feeds, eigene Seiten.'],
    '@mitglied'  => ['Mitglied', 'Sieht geschützte Seiten und private Termine, darf nichts ändern.'],
];

/**
 * Migration 12 (Daten): GhostNode-Rollen anlegen (additiv), Rangfolge setzen und jede bisherige Rolle (users.role_id) nach user_roles
 * übernehmen. Darf beliebig oft laufen (idempotent): legt nichts doppelt an und ändert eine schon gesetzte Rangfolge nicht.
 */
function site_roles_seed(PDO $db): void {
    $one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
    $ids = [];   // Kennung => Rollen-ID (nur für die Rangfolge)
    // alte Standardrollen finden: Administrator = Rolle 1 (Systemrolle), die anderen am Namen
    $ids['@admin'] = (int)$one('SELECT id FROM roles WHERE id = 1 AND is_system = 1') ?: null;
    $def = (int)$one("SELECT value FROM settings WHERE key = 'reg_role'");
    if (!$def || !$one('SELECT id FROM roles WHERE id = ? AND is_system = 0', [$def])) $def = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 ORDER BY id LIMIT 1");
    $ids['@mitglied'] = $def ?: null;
    $ids['@redakteur'] = (int)$one("SELECT id FROM roles WHERE name = 'Redakteur' AND is_system = 0 ORDER BY id LIMIT 1") ?: null;
    foreach (SITE_ROLE_SEEDS as $slug => [$name, $icon, $color, $desc, $kind, $sys, $hoist, $perms]) {
        if ($slug[0] === '@') {
            $rid = $ids[$slug];
            if (!$rid && $slug === '@redakteur' && !$one('SELECT id FROM roles WHERE name = ?', [$name])) {   // fehlt ganz → neu anlegen
                $db->prepare('INSERT INTO roles (name, description, color, icon, hoist) VALUES (?, ?, ?, ?, ?)')->execute([$name, $desc, $color, $icon, $hoist]);
                $ids[$slug] = $rid = (int)$db->lastInsertId();
                foreach ($perms as $pm) $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $pm]);
                continue;
            }
            if (!$rid) continue;
            [$oldName, $oldDesc] = SITE_ROLE_OLD_DEFAULTS[$slug];
            $r = $db->prepare('SELECT name, description, icon FROM roles WHERE id = ?'); $r->execute([$rid]); $r = $r->fetch(PDO::FETCH_ASSOC);
            if ($r && (string)$r['description'] === $oldDesc && (string)$r['icon'] === '') {   // noch unverändert → GhostNode-Anpassung
                $nn = $r['name'] === $oldName && !$one('SELECT id FROM roles WHERE name = ? AND id <> ?', [$name, $rid]) ? $name : (string)$r['name'];
                $db->prepare('UPDATE roles SET name = ?, description = ?, icon = ?, hoist = ?' . ($slug === '@admin' ? ', color = ?' : '') . ' WHERE id = ?')
                   ->execute(array_merge([$nn, $desc, $icon, $hoist], $slug === '@admin' ? [$color] : [], [$rid]));
            }
            continue;
        }
        if ($rid = (int)$one('SELECT id FROM roles WHERE slug = ?', [$slug])) { $ids[$slug] = $rid; continue; }
        if ($one('SELECT id FROM roles WHERE name = ?', [$name])) continue;   // gleichnamige eigene Rolle: bleibt, wird nicht ersetzt
        $db->prepare('INSERT INTO roles (name, description, color, is_system, icon, kind, slug, hoist) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$name, $desc, $color, $sys, $icon, $kind, $slug, $hoist]);
        $ids[$slug] = $rid = (int)$db->lastInsertId();
        foreach ($perms as $pm) if (isset(PERMISSIONS[$pm])) $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $pm]);
    }
    // Rangfolge nur, solange noch keine gesetzt ist: Reihenfolge der Liste; weitere Systemrollen direkt unter Admin, eigene Rollen
    // (nach Zahl der Rechte) direkt unter dem Gameserver-Team.
    if ((int)$one('SELECT COUNT(*) FROM roles WHERE position > 0') === 0) {
        $cnt = []; foreach ($db->query('SELECT role_id, COUNT(*) AS n FROM role_permissions GROUP BY role_id')->fetchAll(PDO::FETCH_ASSOC) as $r) $cnt[(int)$r['role_id']] = (int)$r['n'];
        $seeded = array_flip(array_filter(array_map('intval', $ids)));
        $other = $db->query('SELECT id, is_system FROM roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $sysx = []; $custom = [];
        foreach ($other as $r) { if (isset($seeded[(int)$r['id']])) continue; if ((int)$r['is_system']) $sysx[] = (int)$r['id']; else $custom[] = (int)$r['id']; }
        usort($custom, fn($a, $b) => [$cnt[$b] ?? 0, $a] <=> [$cnt[$a] ?? 0, $b]);
        $order = [];   // oben → unten
        foreach (array_keys(SITE_ROLE_SEEDS) as $slug) {
            if (!empty($ids[$slug])) $order[] = (int)$ids[$slug];
            if ($slug === '@admin') foreach ($sysx as $x) $order[] = $x;
            if ($slug === 'gameserver') foreach ($custom as $x) $order[] = $x;
        }
        $order = array_values(array_unique($order));
        foreach ($other as $r) if (!in_array((int)$r['id'], $order, true)) $order[] = (int)$r['id'];
        $up = $db->prepare('UPDATE roles SET position = ? WHERE id = ?');
        $n = count($order);
        foreach ($order as $i => $rid) $up->execute([$n - $i, $rid]);
    }
    $db->exec('INSERT OR IGNORE INTO user_roles (user_id, role_id, added_at) SELECT id, role_id, created_at FROM users');
}

/**
 * Übernahme aus der Vorversion: das einzelne Admin-Konto (.admin_auth.php, inkl. Passwort-Hash),
 * die NSFW-Einstellung und das Zugriffsprotokoll.
 */
function site_import_legacy(PDO $db): void {
    if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) return;
    $root = APP_ROOT;
    $read = function (string $file) {
        if (!is_file($file)) return null;
        $raw = (string)file_get_contents($file);
        $data = json_decode(substr($raw, (int)strpos($raw, "\n") + 1), true);
        return is_array($data) ? $data : null;
    };
    $acc = $read($root . '/.admin_auth.php');
    if ($acc && !empty($acc['username']) && !empty($acc['password_hash'])) {
        $db->prepare("INSERT INTO users (username, display_name, password_hash, role_id, created_at) VALUES (?, ?, ?, 1, ?)")
           ->execute([$acc['username'], $acc['username'], $acc['password_hash'], date('Y-m-d H:i:s', (int)($acc['created'] ?? time()))]);
        $log = $read($root . '/.admin_log.php');
        $ins = $db->prepare('INSERT INTO audit_log (ts, username, action, ip, agent, level) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (array_reverse($log['entries'] ?? []) as $l) {
            $ins->execute([date('Y-m-d H:i:s', (int)$l['t']), $l['user'] ?? '', $l['event'] ?? '', $l['ip'] ?? '', $l['agent'] ?? '',
                           stripos($l['event'] ?? '', 'fehl') !== false ? 'security' : 'info']);
        }
        $db->prepare('INSERT INTO audit_log (username, action, detail) VALUES (?, ?, ?)')->execute([$acc['username'], 'Konto übernommen', 'Aus der Vorversion als Administrator übernommen']);
    }
    $settings = $read($root . '/.site_settings.php');
    if ($settings && isset($settings['show_nsfw'])) {
        $db->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('show_nsfw', ?)")->execute([$settings['show_nsfw'] ? '1' : '0']);
    }
}

// ---------- Einstellungen ----------

/** Gemeinsamer Zwischenspeicher der Einstellungen (Referenz auf eine statische Variable) */
function &setting_cache(): array {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (site_db()->query('SELECT key, value FROM settings') as $r) $cache[$r['key']] = $r['value'];
    }
    return $cache;
}

function setting(string $key, string $default = ''): string {
    $cache = &setting_cache();
    return $cache[$key] ?? $default;
}

function set_setting(string $key, string $value): void {
    site_db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    $cache = &setting_cache();
    $cache[$key] = $value;
}

// ---------- Persönliche Einstellungen (je Konto) ----------

/** Wert einer persönlichen Einstellung (z. B. „dash“ = Dashboard-Anordnung, „ws:<widget>“ = privater Widget-Inhalt) */
function user_pref(int $uid, string $key, string $default = ''): string {
    if ($uid <= 0) return $default;
    $st = site_db()->prepare('SELECT value FROM user_kv WHERE user_id = ? AND pkey = ?');
    $st->execute([$uid, mb_substr($key, 0, 120)]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function user_pref_set(int $uid, string $key, string $value): void {
    if ($uid <= 0) throw new RuntimeException('Bitte anmelden.');
    if (strlen($value) > 600000) throw new RuntimeException('Zu viele Daten (max. 600 KB).');
    site_db()->prepare("INSERT INTO user_kv (user_id, pkey, value, updated) VALUES (?, ?, ?, datetime('now','localtime'))
                        ON CONFLICT(user_id, pkey) DO UPDATE SET value = excluded.value, updated = excluded.updated")
             ->execute([$uid, mb_substr($key, 0, 120), $value]);
}

function user_pref_delete(int $uid, string $key): void {
    site_db()->prepare('DELETE FROM user_kv WHERE user_id = ? AND pkey = ?')->execute([$uid, $key]);
}

/** Alle persönlichen Einstellungen eines Kontos (für den Datenexport) */
function user_kv_all(int $uid): array {
    $st = site_db()->prepare('SELECT pkey, value, updated FROM user_kv WHERE user_id = ? ORDER BY pkey');
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll() as $r) { $j = json_decode((string)$r['value'], true); $out[$r['pkey']] = $j ?? $r['value']; }
    return $out;
}

// 8.2.1: Domain-Schutz nachholen, falls common.php ihn während des Ladens dieser Datei zurückgestellt hat
if (!empty($GLOBALS['__dom_guard_pending'])) {
    unset($GLOBALS['__dom_guard_pending']);
    try { require_once APP_ROOT . '/inc/modules/domains.php'; dom_guard(); } catch (Throwable $e) { /* nie blockieren */ }
}
