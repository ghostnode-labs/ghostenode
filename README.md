# GHOST NODE – persönliches Dashboard

## Die Bedeutung von GhostNode

Ghost steht für Privatsphäre, digitale Selbstbestimmung und Unabhängigkeit von großen Technologiekonzernen. Node steht für Vernetzung, dezentrale Infrastruktur und eigenständige digitale Knotenpunkte. Labs steht für Entwicklung, Forschung, Open Source und Innovation.

**Namen:** Das Benutzerkonto heißt **GhostID** (feste Kontonummer, in „Mein Bereich“ zu sehen). Die Dienste heißen **GhostChat** (Matrix), **GhostSocials** (Mastodon), **GhostPictures** (Pixelfed), **GhostStrip** (18+-Darkroom), **GhostServers** (Gameserver-Panel Pelican), **GhostCloud** (Nextcloud), **GhostPad** (CryptPad, Ende-zu-Ende-verschlüsselt), **GhostDocs** (Collabora, Office für GhostCloud), **GhostMail** (Mailserver mailcow), **GhostDrop** (Datei-Upload), **GhostGames** (Game Hub), **GhostVoice** (Mumble), **GhostBot** (Discord-/Telegram-/Matrix-Bot).

PHP-Dashboard ohne Framework. Datenbank wahlweise **SQLite** (ohne Einrichtung) oder **MySQL/MariaDB** – alle privaten Daten liegen im gesperrten Ordner `data/`.

| Datei | Inhalt |
|---|---|
| `index.php` | Startseite: listet alle Seiten automatisch, Websuche + lokale Suche über **alle** Hub-Links |
| `1linkseite.php`, `2VRchat.php` | Link-Hubs mit Live-Suche (die Hüter-Zentrale steckt seit der Fusion in `d2nexus.php`, `3hueter-Zentrale.php` leitet per 301 dorthin) |
| `budget.php` | Monatsbudget mit Fixkosten-/Abo-Vorlagen, CSV-Import (z. B. Revolut) und Archiv |
| `planer.php` | GhostPlaner: Cons, Reisen, Events, Alltag – Ausgaben, Abrechnung, Zeitplan, Aufgaben, Packliste, Kalender-Abo |
| `feed.php` | RSS/Atom-Feed-Sammler mit Cache (15 Min.) und Countdown |
| `countdown.php` | Beliebig viele Countdowns (auch jährlich wiederkehrend), Haupt-Countdown für Feed & Startseite, Kalender-Export (.ics) |
| `ghostsearch.php` | GhostSearch: Suchfeld mit freier Wahl der Suchmaschine (der Begriff geht zur Prüfung kurz an unseren Server, wird nicht gespeichert); eigene Suche (SearXNG, `ghostnode search`) nur für die Besitzerin bzw. Einzelfreigaben |
| `uebersetzer.php` | GhostTranslate: Texte übersetzen (eigener LibreTranslate-Server oder DeepL, nur was man abschickt, ohne Verlauf; Grenzen in der Zentrale; Server-Umgebung `GN_LIBRETRANSLATE_URL`, `GN_DEEPL_KEY`) |
| `bahn.php` | GhostPlaner – Bahn: Verbindungen, Abfahrtstafel, ICS (Quelle Transitous – nur nicht kommerziell – oder eigener MOTIS-Server, nur vom Server abgefragt; Recht `planer.use`; ausgeliefert aus, Schalter und Quelle in der Zentrale, Server-Umgebung `GN_BAHN_URL`, `GN_BAHN_HINWEIS`, `GN_BAHN_HINWEIS_URL`; Format der Übergabe in `docs/reise-format.md`) |
| `linkcheck.php` | Prüft alle Hub-Links auf Erreichbarkeit (in kleinen Paketen mit Live-Fortschritt, damit kein Hoster-Zeitlimit greift); kaputte Links bekommen in den Hubs einen ⚠-Hinweis |
| `backup.php` | Lädt alle persönlichen Daten (Budget, Con, Countdowns, Archive, Datenbanken, hochgeladene Bilder) als ZIP herunter |
| `nexus.php` | **VRC Nexus**: VRChat-Freunde, Verlauf, Statistik, Welten & Instanzen, Avatare, Moderation, Gruppen, Direkt-Zugriff – Login mit 2FA (`vrcx.php` leitet weiter) |
| `discord.php` | **Discord-Zentrale**: Server über den eigenen Bot – Slash-Befehle, Rollen-Knöpfe, Umfragen, Begrüßung, Auto-Posts, Nachrichten & Embeds, Mitglieder, Rollen, Kanäle, Emojis, AutoMod, Events, geplante Nachrichten |
| `furhub.php` | **Furry Hub**: Tamagotchi mit Shop & eigenen Bildern, Fursona-Baukasten (gezeichnet oder eigene Bilder mit 6 Emotionen), Karten-Editor, Minispiele, Community, Con-Bingo, Quiz, Soundboard, OwO-Übersetzer, Glossar, Pfotenabdrücke, Erfolge |
| `nsfw.php` | **NSFW-Galerie** (18+): Bilder-APIs e621/e926, Danbooru, Gelbooru, Rule34, Yande.re, Konachan, waifu.im, waifu.pics – Suche, Favoriten, Posten in NSFW-Kanäle |
| `poster.php`, `p.php` | **VRChat-Poster**: feste Bild-Adressen für Welten (`p.php/<adresse>.png`) – beliebig viele Slots, Bild tauschen per Drag & Drop/Einfügen, Bildlink (auch „live“), FTP-Eingangsordner oder Schnittstelle mit Token (ShareX/curl); Rotation, Zeitplan, Zielgröße/Format, Verlauf, Abrufzähler, QR-Code; Rechte über Rollen (`posters.view/upload/edit/manage`) plus Freigaben je Slot und je Bild, Gäste nur ansehen; Admin-Bereich „VRChat-Poster“ |
| `page.php` | Eigene Seiten aus Vorlagen (Logik in `inc/tpl/*.php`) |
| `client.php` | Schnittstelle für den **Nexus-Desktop-Client** (Geräte-Token, JSON) |
| `cron.php` | Aufgabenplaner von außen anstoßen (Kommandozeile oder `cron.php?key=…`) |
| `preview.php`, `widgets.php` | Live-Vorschau der Formatierung, Widget-Schnittstelle |

## Ordnerstruktur

```
/                    Seiten (index.php, budget.php, nexus.php …) – die Adressen bleiben stabil
├── inc/
│   ├── core/        Grundlagen: common (Pfade, JSON), database (SQLite/MySQL), site (Benutzer, Rechte, Einstellungen),
│   │                auth, security (2FA, Sitzungen, IP-Regeln), crypto, format, pages, templates, widgets, tasks, backup
│   ├── modules/     Fach-Module: budget, calendar(+_ics), con, countdown, discord(+_bot), feed, furhub, hub, linkcheck,
│   │                nsfw, openbanking, vrchat(+_favs), nexus_client
│   └── tpl/         Vorlagen für eigene Seiten
├── assets/css/      Stylesheets          assets/js/   Skripte
├── widgets/         Startseiten-Widgets (Plug & Play, je ein Ordner)
├── clients/
│   └── nexus-desktop/  Windows-Client für VRC Nexus (Python, OSC & Logs) – siehe eigenes README
├── tools/           Kommandozeilen-Werkzeuge (db.php) – per .htaccess gesperrt
├── uploads/         öffentliche Bilder der Galerie-Vorlage
└── data/            ALLES Private – per .htaccess gesperrt, nicht im Repository
    ├── config.php   Datenbank-Zugang (MySQL), sonst SQLite
    ├── db/          SQLite-Datenbanken (zufällige Dateinamen)
    ├── json/        Budget, Fixkosten, Con, Countdowns, Link-Hubs, Feed-Quellen (im MySQL-Modus in der Datenbank)
    ├── archive/     Archive (Budget-Monate, Cons, Hub-Sicherungen) (im MySQL-Modus in der Datenbank)
    ├── cache/       Zwischenspeicher (Feed, Link-Check, Sperren) – entsteht neu
    ├── keys/        Schlüssel für verschlüsselte Geheimnisse (VRChat-Cookie, Discord-Token, 2FA, Bank)
    ├── uploads/     private Bilder (Furry Hub)
    └── backups/     automatische Backups
```

**Seiten-Thema „Warm“ (optional):** Umschalter „GhostNode / Warm“ im Menü (und auf der Startseite). Standard bleibt der dunkle GhostNode-Look; nur eine ausdrückliche Wahl schaltet um
(`localStorage` `gnSiteTheme`, angemeldet zusätzlich im Konto unter „Mein Bereich → Darstellung“, ohne Schemaänderung). Das helle Thema steckt in `assets/css/theme-warm.css`, **erzeugt** von
`php tools/build-theme-warm.php` aus den Farben der Seiten (+ Handteile in `tools/theme-warm/head.css` und `tail.css`) – nach Änderungen an Farben neu bauen. Schrift nur als Schriftliste (Poppins/Arial, Lora/Georgia), keine Webschriften.

Beim ersten Aufruf nach dem Update werden Dateien der alten Struktur (z. B. `budget_data.json` im Hauptordner,
`archive/`, `data/*.sqlite`, `data/furhub_img/`) **automatisch** an den neuen Platz verschoben.

## Datenbank: SQLite oder MySQL / MariaDB

- **Standard: SQLite** – nichts einzurichten, jede Funktion hat eine eigene Datei in `data/db/`.
- **MySQL/MariaDB** (ab MySQL 5.7.7 / MariaDB 10.2, PHP-Erweiterung `pdo_mysql`): **Admin → 🗄️ Datenbank**
  1. Zugang eintragen (Server, Port oder Socket, Datenbank, Benutzer, Passwort, optional Tabellen-Präfix) → **Verbindung testen** → **Speichern**.
  2. **🚚 Nach MySQL umziehen**: kopiert *alle* SQLite-Datenbanken **und** die JSON-Daten (Budget, Con, Countdowns,
     Link-Hubs, Archive) in die MySQL-Datenbank und schaltet um. Die SQLite-Dateien bleiben als Sicherung liegen.
  3. Zurück geht genauso (**🚚 Zurück zu SQLite**), MySQL bleibt dabei unverändert.
- Alle Tabellen liegen in **einer** Datenbank, je Bereich mit Präfix: Benutzer & Seiten ohne, `cal_` Kalender, `feed_` Feed,
  `nx_` VRC Nexus, `fh_` Furry Hub, dazu `documents` (JSON-Daten) und `schema_versions`.
- Werkzeuge: **🩺 Prüfen** (Integrität), **🗜️ Optimieren**, **💾 SQL-Sicherung** (Download). Das normale Backup enthält im MySQL-Modus einen SQL-Dump.
- Bewusst **keine** Datenbank: Zwischenspeicher (entsteht neu), Schlüssel in `data/keys` (getrennt von der Datenbank – ein
  Datenbank-Leck allein verrät so keine Geheimnisse) und Bilder.
- Kommandozeile: `php tools/db.php status | config --host=… --name=… --user=… --pass=… | test | to-mysql | to-sqlite | dump datei.sql | export-sqlite NEUER-ORDNER | check | optimize` (`export-sqlite`: SQLite-Kopie für das Server-Backup, schaltet nie um)
- Technik: Die Module schreiben SQLite-SQL; `inc/core/database.php` übersetzt es für MySQL automatisch
  (Upserts, Datumsfunktionen, `PRAGMA user_version`, Tabellen-/Spaltentypen, Fremdschlüssel, reservierte Namen).

## Aufgabenplaner & automatische Backups (Admin → System)

| Aufgabe | Standard |
|---|---|
| 📡 Feeds abrufen | alle 30 min |
| 📅 Kalender-Abos abgleichen | stündlich |
| 🧹 Aufräumen (alte Sitzungen, Login-Sperren, OSC-Befehle, Zähler, Protokoll älter als *n* Tage) | täglich |
| 💾 Automatisches Backup nach `data/backups` (Datenbank + JSON, die neuesten *n* bleiben) | aus |
| 🔗 Link-Check | aus (wöchentlich) |

Auslöser: **beim Seitenaufruf** (ohne Einrichtung, höchstens einmal pro Minute nach dem Ausliefern),
**echter Cron** (`*/5 * * * * php /pfad/cron.php` oder `https://…/cron.php?key=…`, Schlüssel in der Admin-Zentrale) oder **aus**.
Jede Aufgabe lässt sich mit ▶ sofort starten; automatische Backups können heruntergeladen oder gelöscht werden.

## Installation

Alle Dateien und Ordner (inkl. `inc/`, `assets/`, `widgets/` und `.htaccess`) auf einen Webserver mit PHP ≥ 7.4 kopieren
(Erweiterung `pdo_sqlite` **oder** `pdo_mysql`, siehe „Datenbank“).
Für Feed und Link-Check wird die PHP-Erweiterung cURL benötigt (bei fast allen Hostern aktiv). Ohne cURL weicht der Link-Check auf `allow_url_fopen` aus. Meldet er „kein einziger Link erreichbar“, blockiert der Hoster vermutlich ausgehende Verbindungen.
Der Webserver braucht Schreibrechte im Ordner `data/` (wird beim ersten Aufruf angelegt).

Der Ordner `data/` ist per `.gitignore` vom Repository ausgeschlossen; alles darin wird beim ersten Aufruf automatisch erzeugt.

## Benutzer, Rollen & Rechte

Beim **allerersten Aufruf** legt man das erste Konto an – es wird Administrator. Wer von einer Vorversion
aktualisiert, wird automatisch übernommen (gleicher Benutzername, gleiches Passwort, Protokoll und NSFW-Einstellung).

Alles liegt in der Datenbank (SQLite `data/db/site_<zufall>.sqlite` oder MySQL); Passwörter nur als bcrypt-Hash.

- **Benutzer** (Admin-Zentrale → Benutzer): anlegen, Rolle zuweisen, deaktivieren, Passwort neu setzen
  (mit Generator), **Ablaufdatum**, **Passwortwechsel beim nächsten Login erzwingen**, Sitzungen beenden, löschen.
  Suche & Filter (Rolle, online, ohne 2FA, abgelaufen …), **Sammelaktionen** für mehrere Benutzer (aktivieren,
  deaktivieren, abmelden, Rolle ändern, Ablaufdatum, Passwortwechsel, löschen) und eine **Detailansicht** je Benutzer
  (Geräte & Sitzungen, Login-Adressen, Verlauf). Der letzte aktive Administrator kann nicht entmachtet werden.
- **Rollen & Rechte**: Administrator (immer alles), Redakteur, Mitglied – eigene Rollen beliebig anlegen, **kopieren**,
  alle Rollen in einer **Rechte-Matrix** bearbeiten und mit **👁 Ansicht als Rolle** die Webseite genau so sehen wie diese Rolle.
  29 Einzelrechte in 6 Gruppen, u. a. `users.view` (nur ansehen), `users.manage`, `roles.manage`, `invites.manage`,
  `sessions.manage`, `security.manage`, `audit.view`, `audit.export`, `announce.manage`, `widgets.manage`,
  `pages.manage`, `system.manage`, `vrcx.access`, `discord.manage`, `nsfw.browse`, `budget.access`, `calendar.edit` …
  Bestehende Rollen bekommen die neuen, feineren Rechte automatisch passend zu ihren bisherigen.
- **Schutz vor Rechte-Ausweitung**: Wer kein Administrator ist, kann nur Rechte vergeben, die er selbst hat,
  niemanden zum Administrator machen (auch nicht per Einladung) und keine Administratoren bearbeiten.
- **Einladungen** (🎟️): Link mit Code erzeugen (Rolle, wie oft nutzbar, Gültigkeit) – Eingeladene legen ihr Konto
  unter `admin.php?invite=CODE` selbst an. Auf der Anmeldeseite gibt es dafür „Konto erstellen“.
- **Zwei-Faktor-Anmeldung** (Mein Konto → 🔐): QR-Code mit jeder Authenticator-App scannen (Aegis, 2FAS, Google/Microsoft
  Authenticator, Bitwarden …), dazu 8 einmalige **Wiederherstellungscodes**. Der Schlüssel liegt verschlüsselt in der Datenbank.
  Admins mit dem Recht `security.manage` können 2FA eines Benutzers zurücksetzen.
- **Sitzungen & Geräte** (🖥️): jede Anmeldung einzeln sichtbar (Browser, System, IP, zuletzt aktiv) und einzeln beendbar –
  für alle Benutzer im Reiter „Sitzungen“, für sich selbst unter „Mein Konto → Meine Geräte“.
- **Sicherheit** (🔐): Passwort-Richtlinie (Mindestlänge, Zeichenarten, Höchstalter in Tagen, verbreitete Passwörter
  ablehnen, 2FA-Pflicht für Administratoren), **IP-Sperrliste** (einzelne Adressen oder Bereiche wie `203.0.113.0/24`,
  befristet oder dauerhaft – die eigene Adresse lässt sich nicht aussperren), Fehlversuche der letzten 7 Tage mit
  „sperren“-Knopf, Login-Sperren einzeln aufheben, 2FA-Status aller Benutzer.
- Rollenwechsel, Deaktivierung und Passwortänderung melden den Benutzer überall ab.
- Nach 5 falschen Passwörtern bzw. 2FA-Codes wird die IP für 10 Minuten gesperrt (in „Sicherheit“/„System“ aufhebbar).
- Jeder Benutzer hat unter „Mein Konto“ Profil, Passwort, 2FA, Geräte, seine Rechte (gruppiert) und seine letzten Aktivitäten.

**Passwort vergessen?** Ein anderer Administrator setzt es unter „Benutzer“ neu. Gibt es keinen:
per FTP die Datei `data/db/site_….sqlite` umbenennen → beim nächsten Aufruf erscheint die Einrichtung
(Seiten-Einstellungen, Benutzer und Protokoll beginnen dann neu; alle anderen Daten bleiben).

## Startseite: Kategorien, Sortierung & eigene Seiten

- Seiten erscheinen nach **Kategorien** mit Icon, Titel, **Beschreibung** und optionalen Live-Infos.
- **✎ Bearbeiten** (Recht `pages.manage`, Taste `E`): Kacheln per Drag & Drop sortieren und zwischen
  Kategorien verschieben, Kategorien anlegen/umbenennen/verschieben/löschen, jede Seite bearbeiten
  (Titel, Beschreibung, Icon, Kategorie, Zugriff, verstecken).
- **＋ Neue Seite** aus 10 Vorlagen (eigene Seiten liegen unter `page.php?p=<name>`):
  - **Link-Hub** – wie die mitgelieferten Hubs
  - **Notizen** – beliebig viele Notizen als Karten: ✎ bearbeiten, 📌 anheften, ⧉ kopieren, 🗑 löschen,
    Farben, Tags (Filter-Chips), Suche, Sortierung. Alte Einzel-Notizseiten werden automatisch zur ersten Notiz.
  - **Checkliste** – Gruppen mit Fortschritt, Punkte bearbeiten, Gruppen verschieben
  - **Kanban-Board** – Spalten & Karten (Drag & Drop oder ◀ ▶), Fälligkeitsdatum, Labels, Farben
  - **Tabelle** – eigene Spalten (Text, Zahl, Betrag €, Datum, Haken, Link, Bewertung ★), Sortieren per Klick,
    Summen/Durchschnitt, CSV-Export für Excel
  - **Tagebuch / Blog** – datierte Einträge mit Stimmung, Tags und Monatsarchiv
  - **Galerie** – Bilder hochladen (JPG/PNG/GIF/WebP, landen in `uploads/`) oder verlinken, Großansicht mit Pfeiltasten/Wischen
  - **Zähler & Tracker** – + / − ohne Neuladen, Ziel mit Fortschritt, „heute“-Wert, Verlauf
  - **Einbettungen** – YouTube, Twitch, Vimeo, Spotify, SoundCloud werden erkannt, sonst beliebige Webseite
  - **Externer Link** – Kachel, die direkt woandershin führt
- **Zugriff pro Seite**: 🌍 öffentlich · 🔑 nur angemeldet · 🛡️ nur bestimmte Rollen.
  Gäste sehen geschützte Seiten mit Schloss und werden zur Anmeldung geleitet.

## Widgets auf der Startseite (Plug & Play)

Über den Kacheln liegt ein **Widget-Bereich**. Mitgeliefert werden 10 Widgets: 🕒 Uhr & Datum (mit zweiter Zeitzone, KW),
🌦️ Wetter (Open-Meteo, ohne Schlüssel), ⏳ Countdowns (live), 📅 Mini-Kalender, ✅ Aufgaben, 📝 Schnellnotiz (Markdown/BBCode),
💶 Budget (Recht `budget.access`), 🥽 VRChat-Freunde online (Recht `vrcx.access`), 📡 Neuigkeiten aus dem Feed und ⚡ Schnellzugriff.

- **Anordnen** im ✎ Bearbeiten-Modus der Startseite: „＋ Widget“, per Drag & Drop sortieren, ⇔ Größe (klein/mittel/breit/ganze Zeile),
  ⚙ Einstellungen (pro Widget eigene, plus eigener Titel), ✕ entfernen. Dasselbe Widget kann mehrfach vorkommen (z. B. zwei Uhren).
- **Weitere 10 Widgets** liegen bereit und können über „＋ Widget“ hinzugefügt werden (sind nicht automatisch auf der Startseite):
  💬 Zitat des Tages, 🎲 Zufall (Würfel W4–W100, Münze, Zahl, eigene Auswahlliste), 🍅 Fokus-Timer (Pomodoro mit Ton, Benachrichtigung, Tageszähler),
  🖥️ Systemstatus (Recht `system.manage`), 📰 RSS-Quelle (eine Quelle/Kategorie aus dem Reader mit Bildern), 📊 Zeit-Fortschritt (Tag/Arbeitstag,
  Woche, Monat, Jahr, eigene Zeitspanne), 💱 Währungsrechner (EZB-Kurse), 🎪 Nächste Con (Recht `con.access`), 🤖 Discord-Server (Recht `discord.manage`)
  und 🖼️ Bilderrahmen (Diashow aus eigenen Bild-Adressen und `uploads/`).
- Besucher sehen nur Widgets, für die sie das Recht haben; jeder kann Widgets für sich **einklappen** oder den ganzen Bereich ausblenden.
- **Eigene Widgets:** Jedes Widget ist ein Ordner unter `widgets/` (`widget.php` + optional `widget.css`/`widget.js`). `widgets/_vorlage`
  kopieren, umbenennen, anpassen – es erscheint automatisch unter „＋ Widget“. Alle Möglichkeiten (Einstellungen, gespeicherter Zustand,
  Aktionen per Klick/Formular, automatisches Neuladen, Caching von Web-Abfragen) sind in der Vorlage kommentiert, siehe auch `widgets/README.md`.
  Ein Fehler in einem Widget wird nur in diesem Widget angezeigt.
- Außerdem auf der Startseite: **★ Favoriten** (Stern an jeder Kachel) und **🕘 zuletzt besucht** als Schnellleiste (pro Browser).

## Gender-Modus

Über den Knopf **⚧** neben deinem Namen oben rechts (oder in VRC Nexus → Konto) lassen sich die Texte des Dashboards gendern:
Sternchen (Freund\*innen), Doppelpunkt (Freund:innen), Unterstrich (Freund_innen), Mediopunkt (Freund·innen) oder Binnen-I
(FreundInnen). Die Einstellung gilt pro Browser; eigene Inhalte wie Notizen oder Bios bleiben unverändert.

## Formatierung (überall gleich)

Notizen, Karten, Tagebuch, Tabellen-Texte, Checklisten-Punkte, Beschreibungen im Index und in den Link-Hubs,
Kalender-Notizen und Countdown-Notizen verstehen **gleichzeitig**:

- **Markdown**: `**fett**`, `*kursiv*`, `~~durch~~`, `==markiert==`, `# Überschrift`, `- Liste`, `1. Liste`, `- [ ] Aufgabe`,
  `> Zitat`, Tabellen mit `|`, `` `Code` ``, ```` ``` ````-Blöcke, `[Text](https://…)`, `![Bild](https://…)`, `||Spoiler||`, `:heart:`
- **BBCode**: `[b] [i] [u] [s]`, `[color=red]`, `[size=5]`, `[url=…]`, `[img]`, `[quote=Name]`, `[spoiler=Titel]`,
  `[list][*]…[/list]`, `[center]`, `[code]`, `[youtube]…[/youtube]`, `[table][tr][td]`
- **HTML** (gefiltert): `<b> <i> <u> <mark> <span style="…"> <a> <img> <table> <details> <kbd> <sup>` …

Alles wird serverseitig bereinigt: `<script>`, `on…`-Attribute, `javascript:`-Links, gefährliches CSS und
fremde iframes werden entfernt, offene Tags automatisch geschlossen. Jedes Textfeld bekommt eine **Werkzeugleiste**
(Fett, Farbe, Liste, Link, Tabelle …), eine **👁 Live-Vorschau** und eine **?**-Kurzhilfe; `Strg+B/I/U/K` funktionieren.

## Live-Feed / RSS-Reader (`feed.php`)

Ein vollwertiger Feed-Reader mit drei Spalten (Quellen · Artikel · Lesebereich), am Handy mit ausklappbarer Seitenleiste.

- **Quellen nach Kategorien** mit Favicon bzw. eigenem Icon, Ungelesen-Zählern, Fehleranzeige (⚠) und einklappbaren Kategorien;
  Ansichten **Alle · Ungelesen · Heute · ⭐ Gemerkt**.
- **Quelle hinzufügen** (Recht `feed.edit`): einfach die Adresse einer Webseite eingeben – der Feed wird automatisch gefunden (auch mehrere zur Auswahl).
  Abkürzungen: YouTube-Kanäle/-Playlists, Subreddits, Bluesky- und Mastodon-Profile, GitHub-Projekte (Releases). RSS 2.0, RSS 1.0, Atom und JSON Feed.
- **Quellen verwalten**: bearbeiten (Name, Icon, Adresse, Kategorie), pausieren, einzeln neu laden, entfernen, Kategorien umbenennen,
  Status je Quelle (letzter Abruf, Fehler), **OPML-Import/-Export** (z. B. von Feedly, Inoreader, Thunderbird).
- **Lesen**: Artikel mit Bild, Autor, Lesezeit und bereinigtem Inhalt (Skripte, Tracking und gefährliche Links werden entfernt), Schriftgröße,
  Link kopieren, Original öffnen. **Gelesen/Gemerkt pro Benutzer**, „alle als gelesen“, nur Ungelesene, Suche, Sortierung.
- **Vier Ansichten**: Liste, Kacheln, Magazin, Kompakt. **Tastenkürzel**: J/K, O, S, M, R, V, U, Shift+A, /, G, Esc, ? (Übersicht).
- Aktualisiert sich selbst (höchstens alle 15 Min., mit ETag/If-Modified-Since); per Cron pünktlich über `feed.php?cron=…` (Adresse unter „⚙ Quellen“).
  Artikel älter als 90 Tage werden aufgeräumt, gemerkte bleiben. Daten in `data/db/feed_….sqlite` bzw. MySQL `feed_*`; bisherige Quellen werden übernommen.

## VRC Nexus (`nexus.php`)

Die VRChat-Zentrale des Dashboards (früher „VRCX“ – umbenannt, weil VRCX ein eigenständiges Projekt ist; `vrcx.php` leitet weiter). Recht: `vrcx.access` (Administratoren haben es automatisch,
anderen Rollen in der Admin-Zentrale geben). Jeder Dashboard-Benutzer verbindet **sein eigenes** VRChat-Konto.

- **Anmeldung** mit VRChat-Benutzername/E-Mail + Passwort, danach **2FA**: Authenticator-App, E-Mail-Code oder Wiederherstellungscode.
  Das Passwort wird **nicht gespeichert** – nur das VRChat-Sitzungs-Cookie, AES-256-GCM-verschlüsselt (`data/db/vrcx_….sqlite` bzw. MySQL `nx_*`,
  Schlüssel in `data/keys/.vrc_key_….php`). Nach einem Backup-Wiederherstellen muss man sich deshalb neu anmelden.
- **Freunde**: Im Spiel / Website & App / Offline mit Welt, Instanz-Typ, Region und „seit“-Zeit; Filter nach Plattform,
  Vertrauensstufe, VRChat-Favoritengruppen, „nur mit Notiz“; Sortierung nach Status, Name, Welt, Vertrauen, neueste Freunde;
  Kompaktansicht; „Zusammen unterwegs“; ▶ direkt beitreten; CSV-Export. Oben: wo du selbst gerade bist und mit wem.
- **Profil-Dialog**: Bio, Links, Gruppen, Online-Zeit (7/30 Tage), Sitzungen, zuletzt gesehen (+ Welt), Freund seit;
  ▶ Beitreten, Selbst-Einladung, Einladung anfragen, **zu mir einladen**, Instanz-Info, eigene Notiz (optional auch als
  VRChat-Notiz), ⭐ Favorit, stummschalten, Avatar ausblenden, blockieren, Freundschaft beenden/anfragen.
- **Verlauf**: online/offline, Ortswechsel, Status, Avatar, Name, Bio, Vertrauensstufe, Freunde +/−, **deine eigenen Orte** –
  nach Tagen gruppiert, mit Filter, Suche und CSV-Export.
- **Statistik**: Freunde online (7-Tage-Kurve), meiste Spielzeit, beliebteste Welten deiner Freunde, deine meistbesuchten
  Welten, Aktivitäts-Heatmap (Wochentag × Uhrzeit), Vertrauensstufen, Plattformen, Kennzahlen.
- **Welten**: Favoriten, zuletzt besucht, gerade beliebt, eigene Welten, „wo Freunde sind“, Suche; Welt-Dialog mit Infos,
  offenen Instanzen, Freunden dort, Favorisieren und **neue Instanz erstellen** (Friends+, Friends, Invite(+), Public, Gruppe)
  inkl. automatischer Selbst-Einladung. Instanz-Info mit Belegung und PC/Quest-Verteilung.
- **Avatare**: eigene und favorisierte Avatare, Filter, **Avatar wechseln** mit einem Klick.
- **Gruppen**: Info/Regeln, **Beiträge** (lesen, veröffentlichen, löschen), Mitglieder (filtern, Rollen vergeben/entziehen,
  entfernen, bannen), Beitrittsanfragen, Freunde einladen, Banns, Instanzen, Gruppen-Protokoll, repräsentieren,
  beitreten/verlassen, Gruppensuche – je nach deinen Rechten in der Gruppe.
- **Anfragen** (Freundschaftsanfragen annehmen, Einladungswünsche direkt beantworten), **Moderation** (Blockierte,
  Stummgeschaltete usw. ansehen und aufheben), **Suche** nach Benutzern, Welten und Gruppen.
- **Konto**: Status + Status-Vorlagen, Profil (Bio, Pronomen, Links), **Browser-Benachrichtigungen** (wenn Favoriten /
  VRChat-Favoriten / alle ins Spiel kommen, optional offline & Ortswechsel, mit Ton), Aktualisierungs-Intervall, Exporte.
- **📋 Direkt-Zugriff**: Eine VRChat-ID oder ein Link in der Zwischenablage? Einfach auf der Seite **Strg+V** drücken (oder
  „📋 Direkt-Zugriff“). Erkannt werden `usr_…`, `wrld_…`, `avtr_…`, `grp_…`, Gruppen-Kürzel (`FURRY.1234`, `vrc.group/…`),
  Instanzen (`wrld_…:12345~…`), vrchat.com-Links (Profil, Welt, Avatar, Gruppe, Einladungslink) und `vrchat://launch`.
  Optional prüft die Seite beim Zurückkehren die Zwischenablage und bietet erkannte IDs an.
- **⌘ Befehlspalette** (`Strg+K`): IDs/Links einfügen, Freunde finden, zuletzt Angesehenes, Status setzen, Reiter wechseln,
  Benutzer/Welten/Gruppen suchen, Welt-Roulette, Party-Einladung.
- **Avatar-Dialog** (aus ID, Link oder Liste): Infos, Plattformen, Performance, anziehen, favorisieren.
- **Eigene Listen** für Freunde (z. B. „Stammtisch“, „EF-Gruppe“) als Filter-Chips, **🔔 Beobachten** (Benachrichtigung, sobald
  jemand online kommt – auch wenn Benachrichtigungen sonst aus sind).
- **👥 Party-Einladung**: mehrere Freunde auf einmal in die eigene Instanz einladen.
- **Instanzen**: 🔖 merken, 🔗 Einladungslink kopieren, 📣 direkt in Discord teilen (mit der Discord-Zentrale),
  „Meine letzten Instanzen“ mit Wieder-Beitreten, 🎲 Welt-Roulette.
- **💤 Lange nicht online**: Freunde, die über 30 Tage nicht da waren (in der Statistik).
- **Avatare**: Favoriten nach VRChat-Favoritengruppen gruppiert (mit deren Namen), in andere Gruppe verschieben; sortieren nach
  Gruppe, zuletzt aktualisiert, neueste, Name, Autor, Plattform (PC + Quest zuerst) oder VRChat-Reihenfolge; Plattform-Filter.
- **Gruppen**: Gruppen, in denen du Moderationsrechte hast, stehen **ganz oben** (🛡️), danach alle weiteren.
- **Gruppen-Moderation im Profil**: Im Profil-Dialog siehst du für jede Gruppe, die du moderierst, ob die Person Mitglied ist
  (seit wann, Rollen) und kannst je nach Recht einladen, Rollen vergeben/entziehen, entfernen, bannen oder entbannen.
  Gemeinsame Gruppen werden markiert (🤝).
- **📅 Kalender**: Events deiner VRChat-Gruppen (und solche, für die du dich interessierst) für die nächsten Monate – mit Filter
  nach Gruppe/Kategorie, ⭐ „Interessiert“, neuen Events anlegen und löschen (mit dem Gruppenrecht „Kalender verwalten“).
  **Synchronisiert mit dem Dashboard-Kalender** (privates Abo „🥽 VRChat-Events“, aktualisiert sich automatisch) und als
  **Abo-Link** (`nexus.php?ics=…`) für Handy, Outlook oder Google-Kalender.
- **🖼️ Galerie** wie im VRChat-Menü: Fotos, Icons, Emojis, Sticker (mit Anzahl/Limit), Prints und Inventar – ansehen, hochladen
  (Emojis mit Animation; VRChat verlangt dafür meist VRC+), löschen, Icon als Profilbild setzen. Bilder laufen über den Server,
  weil VRChat sie nur angemeldet ausliefert.
- **📰 Info-Push**: Hilfe-Artikel, Quick-Menü-Banner und Ladebildschirme von VRChat mit Artikelansicht.
- **Pronomen** der Freunde werden in der Liste angezeigt.
- **⭐ Favoriten** wie in VRCX – für Freunde, Welten und Avatare: links die **VRChat-Favoritengruppen** mit Zähler/Limit (z. B. 27/150) und
  Sichtbarkeit (⋯ umbenennen, privat/Freunde/öffentlich), darunter **lokale Favoritengruppen** (unbegrenzt, nur im Dashboard, „＋ Neue Gruppe“)
  und der **lokale Verlauf** angesehener Welten/Avatare. Rechts ein Raster (Spaltenzahl einstellbar) mit ⋯-Menü je Eintrag (öffnen, ID kopieren,
  in andere VRChat- oder lokale Gruppe verschieben, entfernen) und **Bearbeiten-Modus** für Mehrfachauswahl.
- In jedem **Welt-, Avatar- und Profil-Dialog**: „♥ VRChat-Favorit“ (Gruppe wählen/wechseln/entfernen) und „📌 Lokal“ (in eine oder mehrere lokale Gruppen merken).
- **Gruppen** wahlweise als **Raster** (mit Banner, Spaltenzahl einstellbar) oder als Liste; gestapelte, einklappbare Abschnitte (👑 eigene, 🛡️ moderierte, 👥 weitere) mit Filter und Sortierung; Details öffnen sich im **Popup**
  – mit ⧉ Link kopieren, 📣 in Discord teilen und ⬇ Mitgliederliste als CSV.
- Tastenkürzel: `Strg+K` Palette, `Strg+V` ID öffnen, `/` Suche, `R` aktualisieren, `1`–`0` Reiter, `Esc` schließen.
- Moderationsaktionen (Kick, Bann, Blockieren, Freundschaft beenden …) landen im Protokoll der Admin-Zentrale.

Die VRChat-API ist **inoffiziell**. VRC Nexus fragt bewusst sparsam ab (Freunde höchstens alle 45 s, offline Freunde und
Favoriten alle 15 min, Weltnamen werden gespeichert) und führt nichts automatisch aus. Verlauf und Statistik entstehen nur,
solange die Seite offen ist. VRChat bittet darum, dass sich Programme per User-Agent mit einer Kontaktmöglichkeit ausweisen –
das lässt sich in VRC Nexus → Konto einstellen (Recht `system.manage`). Voraussetzung: cURL und ausgehende Verbindungen zu `api.vrchat.cloud`.

### Nexus: 🌐 Spielzeug-Fernsteuerung (`toyrelay.php`)

Briefkasten für die VRC-Nexus-App: Zwei Apps steuern sich gegenseitig die Spielzeuge über die VRChat-User-ID – im selben WLAN direkt,
sonst automatisch über diese Seite (fest in der App eingebaut, nichts einzutragen). Die Seite vermittelt nur; geprüft wird in der App
(Freigabeliste + Freischalt-Schlüssel des Absenders). Gespeichert wird nur kurz (90 s) unter `data/toyrelay/`, statt der User-ID steht dort ein Hash,
lesen darf nur die App, die den Briefkasten angelegt hat. Bremse: 300 Anfragen pro IP und Minute. **Einfach `toyrelay.php` mit hochladen.**

### Nexus: Zeitleiste, Begegnungen & Online-Heatmap

- **📊 Zeitleiste** (Statistik): Für heute, gestern und vorgestern zeigt sie als Balken über 24 Stunden, welcher Freund wann online war; eine rote Linie markiert „jetzt“.
- **🤝 Zuletzt zusammen mit**: Freunde, mit denen du in **derselben Instanz** warst (30 Tage).
  - Pro Freund: wann zuletzt, in welcher Welt, gemeinsame Zeit und Anzahl der Instanzen.
  - Berechnet aus deinen eigenen Orten und denen deiner Freunde.
- **🎂 Freundschafts-Jahrestage** in den nächsten 30 Tagen und **🆕 neueste Freunde**.
- **Profil-Dialog**:
  - „🤝 Mit dir zusammen“ (Zeit, Instanzen, zuletzt wo)
  - **🕑 Online-Heatmap** der Person (Minuten je Wochentag und Stunde, 30 Tage) mit „⭐ beste Zeit“
  - „👯 oft gleichzeitig online mit …“
- **🎲 Zufalls-Avatar** (Avatare): würfelt aus der gefilterten Liste und zieht den Avatar nach Rückfrage an.

### Nexus: 🌐 Übersetzen & Verbindung zur App

- **Übersetzen mit DeepL oder Google** (Konto → „Übersetzen“, Schlüssel je Benutzer AES-verschlüsselt): Chatbox-Nachrichten übersetzt senden,
  Text markieren → 🌐 bzw. Alt+T. Hat das Dashboard keinen Schlüssel, übersetzt die verbundene Windows-App.
- **Chatbox**: `/n` = neue Zeile, lange Nachrichten aufteilen, Tipp-Anzeige, Emojis, zeitversetzt senden, Chatbox leeren.
- **client.php** kann jetzt zusätzlich `notes` (Memo-Abgleich), `send` (Befehle an den PC, z. B. vom Handy) und `remote` (Live-Status für die Fernbedienung).
  Die Windows-App ist damit ein vollwertiger Client des Dashboards (wie der Python-Client), die Android-App eine Fernbedienung.

### VRC Nexus als eigenständige Windows-App (eigenes Repository `xxloonaxx/dashbord`)

Der komplette Nexus auch **ohne Server**: Electron-App mit eingebautem Backend (JavaScript-Portierung der PHP-Module,
SQLite lokal, Sitzungs-Cookie per Windows-DPAPI verschlüsselt). Gleiche Oberfläche, alle Reiter, dazu Spiel-Log & OSC direkt eingebaut,
Infobereich, Start mit Windows, Benachrichtigung beim Beobachten. EXE (portabel + Installer) baut GitHub Actions
(„VRC Nexus App (Windows)“). Die Server-Version bleibt unverändert.
Die Apps (Windows, Android, Stream Deck) liegen seit dem Umzug im Repository **xxloonaxx/dashbord**, diese Webseite hier in **xxloonaxx/ghostenode**.

### Nexus: 🔔 Benachrichtigungen, 🛒 Shop & 🌍 VRChat weltweit

- **🔔 Benachrichtigungen** (ersetzt „Anfragen“): alte API **und** die neuen V2-Benachrichtigungen – Freundschafts- und
  Einladungsanfragen, Einladungen, Gruppen-Ankündigungen, Beitrittsanfragen, Gruppen-Events, Boops, Abzeichen, Geschenke …
  Tabelle mit Zeit, Art, Von, Gruppe, Bild und Nachricht; Aktionen direkt in der Zeile: annehmen, ablehnen, blockieren,
  abbestellen, zurück-boopen, einladen, als gelesen markieren, löschen. Jede Benachrichtigung landet zusätzlich im
  **eigenen Verlauf** (bleibt auch, wenn VRChat sie löscht) – „Offen bei VRChat“ / „Ganzer Verlauf“, Filter nach Art und Suche.
- **🔎 Avatar-Suche** (Reiter Avatare): durchsucht öffentliche Avatare über VRCX-kompatible Avatar-Datenbanken – Standard
  `https://api.avtrdb.com/v3/avatar/search/vrcx`. Suche nach Name/Stichwort, Autor-ID (`usr_…`) oder Avatar-ID; Treffer mit
  Plattformen und Leistungsstufe (PC/Quest/iOS), direkt **anziehen**, **⭐ favorisieren** oder **👤 mehr vom Autor**. Weitere Provider
  trägt ein Admin über ⚙ ein (nur https, keine internen Adressen).
- **🛒 Shop**: VRChat-Credits, VRC+-Abo (Laufzeit), aktive Lizenzen, eigene Käufe (Preis, Verkäufer, Geschenke, Ablauf),
  eigene Angebote – und **Shop ansehen** eines Creators (Profil-Link/`usr_…`) oder Stores (`esto_…`) mit Preisen, VRC+-Preis
  und Verkaufszahlen. Gekauft wird bewusst nur im VRChat-Marktplatz.
- **🌍 VRChat**: Spieler gerade online (mit Vergleich zu gestern), Kurve über 24 Std./7/30 Tage/1 Jahr, Spitze, Tiefstwert,
  Durchschnitt, Rekord, **⌀ je Wochentag & Uhrzeit**, Anteil deiner Freund*innen im Spiel und **🔥 gerade beliebte Welten**.
  Die Spielerzahl misst der Aufgabenplaner („🌍 VRChat-Spielerzahl“, alle 15 min, öffentlich ohne Anmeldung).

### Nexus: 🖥️ Desktop-Client (Windows) mit Spiel-Log & OSC

Der Windows-Client (`clients/nexus-desktop`, Download direkt im Reiter **🖥️ Client**) liest die **VRChat-Logdateien** und
spricht **OSC** mit VRChat. Er braucht kein VRChat-Passwort – nur ein **Geräte-Token** (im Reiter erzeugt, nur einmal
sichtbar, als SHA-256 gespeichert, jederzeit entfernbar). Der Reiter funktioniert auch ohne verbundenes VRChat-Web-Konto.

- **📡 Live**: aktuelle Welt (Instanz-Typ, seit wann, „beitreten“), Spieler in der Instanz, eigener Avatar, Avatar-Parameter (Klick → Parameter-Formular).
- **🎛️ OSC-Fernbedienung** (auch vom Handy): Chatbox-Text (144 Zeichen, mit/ohne Ton), Tipp-Anzeige, Avatar-Parameter
  (An/Aus, Ganzzahl 0–255, Regler −1…1), Eingaben (Springen, Mikro, Drehen, Schnellmenü), **⭐ Schnellknöpfe** zum Speichern.
  Befehle verfallen nach 2 Minuten, Status je Befehl (wartet / abgeholt / ausgeführt / fehlgeschlagen).
- **📜 Spiel-Log**: Welten, wer kam/ging (auch Nicht-Freunde), Avatarwechsel, Videos, Screenshots, Einladungen, Start/Ende –
  Filter nach Art, Text, Tag und Spieler; CSV-Export; „Log leeren“.
- **🧑‍🤝‍🧑 Getroffen**: alle Leute aus dem Log mit Anzahl Begegnungen, gemeinsamer Zeit, Welten, zuletzt – Freunde markiert.
- **🌐 Besuche**: Weltbesuche mit Dauer und Begegnungen. **Kennzahlen** für heute (Welten, Begegnungen, Spielzeit, Screenshots).
- Im Client selbst: Status mit Spielerliste, Live-Log, Chatbox, **Chatbox-Rotator** (`{zeit} {welt} {spieler} {avatar} {dauer}`),
  Parameter-Liste mit Doppelklick-Umschalten, Offline-Warteschlange, Autostart mit Windows.
- Startseiten-Widget **🖥️ VRChat live**: Welt, Spieler, Chatbox-Feld und Schnellknöpfe.
- EXE: `build.bat` (PyInstaller) oder GitHub Actions („Nexus Desktop-Client“ → Artefakt); ohne EXE `start.bat` mit Python 3.9+.

## Discord (`discord.php`) – ein Einstieg

Seit Bot 2.7 gibt es **einen** Menüpunkt „Discord“. Die Server-Verwaltung der früheren Discord-Zentrale ist ins **Discord-Dashboard des
GhostNode-Bots** (Repo `ghostnode-labs/node_discord`) umgezogen: `discord.php` schickt angemeldete Benutzer über `botdash.php`
(signiertes Ticket, Schlüssel `GN_BOT_SSO_SECRET` = `BOT_SSO_SECRET` im Bot) dorthin.

Im Bot-Dashboard: Übersicht, **Nachrichten** (Embed-Baukasten, Umfragen, Persona per Webhook, Vorlagen, Countdown, bearbeiten/löschen/anpinnen/
reagieren, Threads, Aufräumen), **Geplant** (einmalig/täglich/wöchentlich/monatlich – der Bot sendet selbst, kein Cron nötig), **Mitglieder**
(Suche, Rollen, Spitzname, Timeout, Kick, Bann), **Kanäle & Rollen** (anlegen/bearbeiten/löschen, Einladungen, Threads, Webhooks),
**Events & Kalender**, **Emojis & Sticker**, **Moderation** (Banns, Audit-Log), **AutoMod** (Bot + Discord-Regeln) und alle Bot-Funktionen.
Rechte: sichtbar sind Server, auf denen man „Server verwalten“ hat; jede Aktion prüft zusätzlich das passende Discord-Recht
(Kanal-Überschreibungen und Rollen-Reihenfolge wie im Discord-Client).

Auf der Webseite bleibt (Recht `discord.manage`):
- **Ein Bot (10.x):** Der frühere eigene Website-Bot ist in den GhostNode-Bot (node_discord ≥ 2.8) zusammengelegt – Slash-Befehle, Knöpfe,
  Rollen-Knöpfe, Begrüßung, Auto-Posts und Standard-Kanal laufen dort über das Gateway. Die Webseite hält **keinen Bot-Token** mehr.
  `discord.php?view=website` zeigt die Zusammenlegung: einmalige (wiederholbare) Übernahme der alten Einstellungen in den Bot mit Sicherung
  in `discord_websitebot_backup`, eine Checkliste (Interactions Endpoint URL im Developer-Portal leeren, alten Token löschen/zurücksetzen,
  GhostNode-Bot einladen, alten Cron entfernen) und den **18+-Not-Aus** für den Bot (`discord_nsfw_off`; abschalten darf jede Person mit
  `discord.manage`, wieder erlauben nur mit Verified 18+ und NSFW-Recht). `discord.php?interactions` antwortet harmlos (PONG bzw.
  „Dieser Bot wurde zusammengelegt“), `discord.php?cron=…` tut nichts mehr.
- **`inc/modules/botlink.php`** – Gegenrichtung Webseite → Bot (`POST <Bot>/siteapi`, Schlüssel HMAC(SSO-Schlüssel, `siteapi-v1`),
  Zeitstempel, Einmal-Nummer): „In Discord teilen“ aus VRC Nexus, Posten aus der Galerie (18+ nur mit Verified 18+, der Bot prüft
  zusätzlich Kanal und Server-Schalter), Discord-Widget. Ist der Bot nicht erreichbar, gibt es eine deutsche Meldung.
- **`botapi.php`** – Schnittstelle für den Bot (HMAC mit aus dem SSO-Schlüssel abgeleitetem Schlüssel, Zeitstempel, Einmal-Nummer):
  Kalender lesen und Discord-Events eintragen (Recht „Kalender bearbeiten“ bzw. „private Termine“ des verknüpften Kontos), Countdowns,
  Übernahme der geplanten Nachrichten der alten Zentrale. Übernommene Nachrichten werden hier nicht mehr gesendet und bleiben als Sicherung in
  der Einstellung `discord_scheduled_moved`; noch nicht übernommene sendet der Cron weiter.

### Befehle, Rollen-Knöpfe & Automatik → im GhostNode-Bot

Alles, was früher der Website-Bot über `discord.php?interactions` und den Cron gemacht hat, macht seit 10.x der GhostNode-Bot über das
Gateway (Befehle, „🔁 Noch eins“, Tag-Vorschläge, Rollen-Knöpfe, Begrüßung/Abschied/Auto-Rolle, Auto-Posts aus Bilder-Quellen und RSS,
eigene Slash-Befehle, Ausprobieren, letzte Benutzungen). Die Daten für `/countdown`, `/termine`, `/online`, `/wo` und die Bilder-Quellen
(mit Filtern, Sperrliste und API-Schlüsseln der Galerie) holt der Bot signiert über `botapi.php`. Für 18+ gilt im Bot ein Tor:
Not-Aus der Webseite, Server-Schalter (Standard aus), altersbeschränkter Kanal und Verified 18+ des verknüpften Kontos; einstellen
dürfen nur Konten mit Verified 18+ und NSFW-Recht (Ticket-Recht `nsfw18`, live nachgeprüft).

## Furry Hub (`furhub.php`)

Spielwiese für die Community.

- **🌍 Übersicht für Besucher:** Wer nicht angemeldet ist, landet auf einer allgemeinen Übersicht.
  - Inhalt: Avatar-Mosaik der Community (zum Boopen), Kennzahlen, Sona des Tages, Boop-Bestenliste, neue Fursonas, Karten und Pfotenabdrücke.
  - Ein Wegweiser zeigt alle Bereiche. Tamagotchi, Fursona, Avatar und Karten sind **nur mit Anmeldung** nutzbar.
  - Offen für alle: Minispiele, Spielzeug, Bingo, Quiz, Sounds, OwO, Glossar und Community.
- **👤 Für jeden Benutzer getrennt:**
  - Jedes Konto hat eigene Daten: Erfolge, Bingo-Karte, Rekorde, Pixel-Sticker, Timer, Einstellungen, Entwürfe und Tamagotchi.
  - Die Daten liegen zusätzlich auf dem Server und folgen dem Konto auf jedes Gerät.
  - Auch mehrere Personen im selben Browser sehen nur ihre eigenen Sachen.
  - Ältere, gemeinsame Browser-Daten werden einmalig dem ersten angemeldeten Konto zugeordnet.
- **🖼️ Avatar als Profilbild:** Der gezeichnete Avatar wird beim Speichern als Profilbild hinterlegt (`furhub.php?avatar=ID`, ausgeliefert als Bild mit strenger CSP).
  - Er erscheint in der Begrüßung, in Bestenliste, Übersicht und Pfotenabdrücken.
  - Außerdem **auf der ganzen Seite**: Startseiten-Leiste, Login-Ecke und Benutzerlisten der Admin-Zentrale.

Die Bereiche im Einzelnen:

- **🥚 Tamagotchi** (früher Boop + Begleiter): Ein eigenes Haustier in einem Tamagotchi-Gehäuse.
  - Es schlüpft aus einem **Ei** (Boops wärmen es) und wächst über Baby, Kind und Teenie zu Erwachsen.
  - Die Werte Satt, Spaß, Energie, Sauber, Gesundheit und Zuneigung sinken auch, während du weg bist.
  - Es macht **Häufchen** 💩, kann **krank** werden (Medizin hilft), schläft bei Licht aus und zeigt seine Stimmung über **6 Emotionen**.
  - Interaktionen: Boop, Kraulen, Umarmen und Awoo (alles zählt in die gemeinsamen Zähler und die Bestenliste), Füttern mit Futter-Menü, Spielen, Waschen, Aufräumen.
  - **Münzen 🪙** gibt es für Stufen, jeden 25. Boop, den täglichen Besuch und die Minispiele.
  - **Shop**: Essen, Medizin, Schaumbad, dauerhafte Extras (Ball, Kuscheltier, Kuschelbett) und **Accessoires** (Schleife, Krone, Sonnenbrille …).
  - **Anpassbar**: Name, Persönlichkeit (verspielt, verfressen, verschlafen, kuschelig, frech – beeinflusst die Werte), Lieblingsessen und Stimme.
  - Aussehen standardmäßig **dein gezeichneter Avatar** (mit allen 6 Emotionen je nach Laune); alternativ deine Fursona-Bilder, ein Zufallstier oder **eigene Bilder für 6 Emotionen**; dazu Hintergrund und Gehäusefarbe.
  - Wer angemeldet ist, bekommt den Stand auf dem Server gespeichert (geräteübergreifend). Die Hardware-Knöpfe A/B/C funktionieren auch.
  - **💾 Spielstände**: bis zu 6 Haustiere gleichzeitig.
    - Wechseln, duplizieren und als Datei exportieren oder importieren (einzeln oder alle).
    - Alle Haustiere leben weiter, auch wenn sie gerade nicht aktiv sind.
  - **Modi**: 🌸 Entspannt (½ Tempo), 🙂 Normal, 🔥 Schwer (1,5×) und **💀 Hardcore**.
    - Hardcore: doppeltes Tempo, Echtzeit, kein Urlaub, keine Cheats, 1,5× Münzen.
    - Bei zu langer Vernachlässigung geht das Haustier über die Regenbogenbrücke 🌈 und bleibt als Erinnerung im Spielstand.
    - In allen anderen Modi stirbt niemand.
  - **⚙️ Einstellungen** je Spielstand:
    - Zeit: Echtzeit oder „pausiert, solange die Seite zu ist“.
    - Wachstum: normal (7 Tage) oder schnell (~1 Tag).
    - 🏖️ Urlaubsmodus, Häufchen an/aus, Krankheiten an/aus, 🌙 Auto-Schlaf (23–7 Uhr).
    - Töne, Sprechblasen (das Haustier meldet sich, wenn es etwas braucht) und 🔔 Browser-Benachrichtigungen.
  - **🃏 Cheats** (nicht im Hardcore-Modus): Codes im Einstellungs-Reiter, z. B. `MOREFLUFF`, `BELLYFULL`, `HATCHNOW`, `TIMEWARP`, `FASHION`, `SPARKLE`, `RAINBOW`, `DISCO`, `BIGFLUFF`, `IMMORTAL` … (Liste dort als Spoiler). Benutzte Cheats markieren den Spielstand mit 🃏.
  - **Tastenkürzel**: Leertaste Boop, F Füttern, P Spielen, W Waschen, C Aufräumen, M Medizin, K Kraulen, H Umarmen, L Licht.
  - Ein roter Punkt am Reiter zeigt, wenn das Haustier etwas braucht. Auf der Startseite gibt es eine Status-Karte.
- **🎨 Fursona**: deine eigene Sona mit **deinen eigenen Bildern**.
  - Name, Art, **Geschlecht**, Pronomen (Vorschlag passend zum Geschlecht), Persönlichkeit, Bio und Ref-Link.
  - **⭐ Hauptbild / Ref-Sheet** (bis 1600 px).
  - **6 Emotionsbilder**: Normal, Fröhlich, Traurig, Wütend, Überrascht, Müde – oder eins für alle.
  - **Galerie mit bis zu 12 Bildern**: Art (Ref-Sheet, Ganzkörper, Headshot, Artwork …), Beschreibung bzw. Credits, Reihenfolge, als Hauptbild setzen; Upload mehrerer Bilder oder per Drag & Drop.
  - Bildbetrachter mit Pfeiltasten.
  - Umschalter „So wird deine Sona gezeigt“: 🖼️ Meine Bilder oder 🧑‍🎨 Mein Avatar.
  - Deine Bilder erscheinen in Community, Karten, Tamagotchi und Minispielen.
- **🧑‍🎨 Avatar**: der gezeichnete Baukasten, jetzt dein **Profilbild**.
  - Zu sehen in der Community-Ecke und bei Pfotenabdrücken; er springt überall ein, wo kein eigenes Bild da ist.
  - 20 Tierarten (u. a. 🌌 **Novabeast** mit langen, zurückgelegten Ohren und leuchtenden Neon-Linien), 10 Farben, Ohren, Schnauze, Zeichnung, Extras und Accessoires.
  - **Geschlecht**: Weiblich (Wimpern, schmalere Schultern), Männlich (kräftige Brauen, breite Schultern), Nicht-binär (dezente Wimpern) oder keine Angabe.
  - **Frisuren**: Pony, lange Haare, Stachelig, Dutt, Locken, Irokese – mit eigener Haarfarbe.
  - **Pride-Anstecker**: Regenbogen, Trans, Nicht-binär, Bi, Pan, Lesbisch, Ace, Gay.
  - 6 Emotionen, PNG/SVG-Download.
- **🃏 Karten-Editor**: **Sammelkarte** (Flausch-Punkte, 2 Fähigkeiten, Werte), **Con-Badge** oder **Steckbrief**.
  - 9 Farbthemen, Seltenheit, ✨ Holo-Glanz (folgt der Maus) und Typ-Symbol.
  - Bild aus der Fursona (mit Emotion) oder hochgeladen. Verschieben mit der Maus, zoomen mit dem Mausrad.
  - Würfel für Fähigkeiten und Werte, **PNG-Export in 900×1260**.
  - Bis zu 40 Karten speichern und optional **in der Community teilen**.
- **🕹️ Minispiele** (mit Münzen und Rekorden):
  - Leckerli fangen: Fang Futter, meide Zwiebeln & Schoki; dein Tamagotchi ist der Fänger.
  - Nasen-Boopen (Whack-a-Mole mit den Community-Sonas).
  - Pfoten-Memory.
  - Tierlaute raten.
  - Glücksrad mit eigenen Einträgen.
- **🎉 Spielzeug**:
  - 🔮 Fluff-Orakel (Ja/Nein-Fragen)
  - ✨ Horoskop des Tages je Tierart, mit Glücks-Snack und Glückszahl
  - 🥠 Glückskeks
  - 🫧 Plopp-Folie mit Zähler
  - 🎨 **Pixel-Sticker** 16×16: Farbpalette, Stift, Radierer, Füllen, Pipette, 🪞 Spiegel-Modus, Pfoten-Vorlage, PNG-Export in 512 px
  - ⏱️ **Fursuit-Pausen-Timer**: erinnert an Pausen, mit Ton, Vibration und Benachrichtigung, dazu ein Wasser-Zähler
  - 💞 Ship-Namen-Generator mit „Fluff-Kompatibilität“
- **🐾 Community**: gespeicherte Sonas (Suche, Likes, Ref-Link, direkt boopen) und geteilte Karten (mit PNG-Download).
- Außerdem:
  - Con-Bingo
  - Tier-Quiz
  - Soundboard (12 Tierlaute aus dem Browser)
  - OwO-Übersetzer
  - Glossar
  - Pfotenabdrücke (Gästebuch)
  - Tierfakt und Zeichen-Idee des Tages
  - **39 Erfolge**
  - Easter Eggs
  - 🐾-Spur am Mauszeiger
- Widget **„Boop!“** für die Startseite (unter „＋ Widget“).
- Moderation mit dem Recht `furhub.moderate`: Pfotenabdrücke, Sonas und geteilte Karten entfernen.

**Bilder-Upload**: PNG, JPG, WebP oder GIF bis 2,5 MB.
- Der Browser verkleinert die Bilder vor dem Hochladen.
- Der Server prüft, ob es wirklich ein Bild ist, und kodiert es (wenn GD vorhanden ist) neu. Dabei werden Metadaten entfernt. Animierte GIFs bleiben unverändert.
- Ausgeliefert werden die Bilder über `furhub.php?img=…`, mit `nosniff` und strenger CSP.
- Nicht mehr benutzte Bilder werden nach einem Tag automatisch gelöscht. Pro Konto sind max. 120 Bilder erlaubt.
- Ohne Anmeldung bleiben Bilder als verkleinerte Kopie nur im Browser.

Daten: `data/db/furhub_<zufall>.sqlite` bzw. MySQL-Tabellen `fh_*` (Zähler, Sonas, Likes, Tamagotchi, Karten, Pfotenabdrücke) und `data/uploads/furhub/` (Bilder, im Backup enthalten).

## NSFW-Galerie (`nsfw.php`, 18+)

Recht `nsfw.browse` (Administratoren automatisch). Beim ersten Öffnen fragt die Seite einmal nach dem Alter (18+); die Bestätigung
wird pro Benutzer im Protokoll vermerkt. Suchmaschinen werden per `noindex` ausgesperrt.

- **Quellen**: e621 (Furry), e926 (jugendfrei), Danbooru, Gelbooru, Rule34, Yande.re, Konachan, waifu.im und waifu.pics (Kategorien).
  Gelbooru und Rule34 verlangen inzwischen einen kostenlosen API-Schlüssel, bei e621 und Danbooru ist er optional –
  unter ⚙ Einstellungen eintragen (verschlüsselt gespeichert).
- **Suche** mit Tag-Vorschlägen (e621/e926/Danbooru), Inhalt (sicher, fragwürdig, explizit, NSFW, alles), Sortierung (neu, Bewertung,
  Favoriten, zufällig), Endlos-Scrollen. Vorschaubilder auf Wunsch **unscharf** bis zum Drüberfahren.
- **Lightbox**: groß ansehen (auch Videos/GIFs), ← → blättern, Künstler und Tags anklicken (⇧-Klick = ausschließen),
  ⭐ Favorit (Taste `F`), Original, Quelle, 📨 **in einen NSFW-Kanal posten** (mit Kommentar).
- **Diashow** (Taste `S`, Tempo per Rechtsklick; Videos laufen bis zum Ende) in der Suche und für Favoriten.
- **Favoriten** (filterbar, ⬇ Export als Linkliste oder JSON) und **gespeicherte Suchen** – die auch als Auto-Post in der Discord-Zentrale nutzbar sind.
- **Blacklist**: eigene gesperrte Tags. Zusätzlich ist eine **feste Sperrliste** eingebaut, die sich nicht abschalten lässt:
  Darstellungen Minderjähriger (`young`, `cub`, `loli`, `shota`, `child` …) werden nie gesucht, angezeigt oder gepostet –
  auch nicht über `/nsfw` oder Auto-Posts.
- **Privatsphäre**: Bilder optional über den eigenen Server laden (signierter Proxy, nur bekannte Bilder-Hosts).
  **Panik-Taste** `⇧ + P` springt sofort zur Startseite.

## GhostPlaner (`planer.php`, früher Con-Rechner)

Für alle angemeldeten Mitglieder (Recht `planer.use`, Standard an; keine Vorteile für Supporter). Jedes Konto sieht nur Eigenes,
auch die Verwaltung bekommt fremde Pläne in keiner Ansicht; „Ansicht als Rolle“ zeigt keine echten Daten. Planarten **Con, Reise,
Event, Alltag/Projekt** mit gemeinsamem Kern (Kosten, Personen, Zeitplan, Packliste, Aufgaben, Notizen) und je Art passenden
Reitern und Vorlagen. Start-Ansicht mit Suche, Archiv und Duplizieren. Alle Beträge werden in ganzen Cent gerechnet.
`conplan.php` leitet auf die neue Adresse um.

- **Aufgaben** je Plan: fällig, zuständig (freier Name), Wiederholung (täglich bis jährlich).
- **Zeitplan** mit Adresse, Buchungsnummer und Link je Punkt; **Reiter Bahn**: aus der Bahn-Suche (`bahn.php`, „In einen Plan
  übernehmen“) kommen Fahrten als Reiseabschnitte (signierte Übergabe, Format `ghostnode.reise`); bei ausgeschalteter Suche
  verschwindet der Reiter, die Daten bleiben.
- **Kalender-Abo** je Konto (ICS): geheime, widerrufbare Adresse, gespeichert wird nur die Prüfsumme, Standard aus, Grenze je Minute.
- **Schnellstart „Was kostet mich die Con?“**: Con aus der Liste oder frei, Daten, Personen, Zimmer, Anreise (Bahn, Flug, Auto), Ticket,
  Essen, Dealers-Den-Limit, Puffer → Gesamtsumme, je Person, je Tag; mit einem Klick als geplante Ausgaben übernehmen; Werte früherer Cons als Vorschlag.
- **Übersicht** mit einer Hauptaussage (vor der Con „Du brauchst noch …“ mit Monatsrate, während der Con „Heute noch …“, danach „Gekostet“),
  vier Kennzahlen, „Als Nächstes“ (Fälligkeiten, Stornofristen, Packliste, Ausgleich), Plan gegen Wirklichkeit je Kategorie, Prognose mit Puffer.
- **Ausgaben** (*geplant / gebucht-offen / bezahlt*): Anzahlungen und Teilzahlungen, kostenlos stornierbar bis, Pfand/Kaution (zählt getrennt),
  Aufteilung gleich / Anteile / feste Beträge / Prozent, je Nacht oder Tag, Bearbeiten in der Liste, Rückgängig nach dem Löschen.
- **Fremdwährung**: Vorgabe-Kurs je Währung und Plan, je Ausgabe der Kurs am Zahltag; bezahlte Ausgaben ändern sich nicht mehr.
  Fehlt ein Kurs, wird die Ausgabe nicht gerechnet und deutlich gemeldet. Kurse von Hand, auf Wunsch als EZB-Vorschlag (frankfurter.app).
- **Ausgleich**: „wer schuldet wem“ nur aus wirklich Bezahltem, getrennt davon die Vorschau nach allen offenen Zahlungen; erledigte
  (auch teilweise) Zahlungen mit Verlauf; Text zum Verschicken.
- **Vor Ort (Handy)**: Schnellerfassung mit Kategorie-Knöpfen, Tagesbudget (Unverbrauchtes verteilt sich auf die Resttage), Leiste unten.
- **Rechner** und „Was wäre wenn“, **Zeitplan** (Überschneidungen, Jetzt/Als Nächstes, `.ics`), **Packliste** (Vorlagen, eigene Vorlagen,
  Menge, Hin- und Rückreise getrennt), **Wunschliste**, **Notizen**, **Vergleich** (je Nacht, je Tag, je Kategorie).
- **Als Vorlage +1 Jahr** (29.02. → 28.02.), Countdown, Kalender, ein verlinkter Posten im Budget (nur mit Budget-Recht).
- **Export/Import**: JSON (mit Prüfung und Vorschau, überschreibt nie), CSV (gegen Formel-Einschleusung), ICS, Druckansicht.
- **Speicher**: Tabellen `planer_accounts`, `planer_plans`, `planer_feeds` (SQLite und MariaDB), damit spätere gemeinsame Pläne nur
  eine Mitgliedertabelle brauchen; Speichern unter Sperre in einer Transaktion, Obergrenzen je Konto und je Minute. Ältere
  Dateien (`data/json/conplan_u<Konto>.json`, bei der Besitzerin auch `con_data.json` und `archive/con_*.json`) werden beim ersten
  Speichern übernommen und bleiben liegen (dazu `.v1-backup`/`.v2-backup`). Löschen des Kontos und die Datenauskunft erfassen alles.
- Aufbau: `inc/modules/conplan.php` + `inc/modules/conplan/` (Speichern, Rechnen, Zugang, Aktionen, Export/Import, Ansichten).

## GhostDrop (`upload.php`, `https://up.<domain>`)

Own image host (like directupload.eu). Signed-in members upload on the main site – drag & drop, paste from the clipboard, file picker, several files at once – and get a short link `https://up.<domain>/<id>.<ext>`, a viewer page `https://up.<domain>/v/<id>`, a thumbnail and ready-made codes (direct link, BBCode `[img]…[/img]` and thumbnail-with-link, HTML, Markdown). Files are **unlisted** (link only), expire after 1, 7 or 30 days or never, and can be deleted under “Meine Uploads” or with a one-time delete link.

- **Separate origin:** files are served only from `up.<domain>` by nginx as static files (no PHP, no proxy, no directory listing, GET/HEAD only), without the site's cookies. Content-Type comes from the stored type, never sniffed (`nosniff`); images `inline` with `Cross-Origin-Resource-Policy: cross-origin` so forums can embed them; strict CSP; short cache (5 min) so blocks take effect quickly. Viewer pages are static HTML generated by the site. Set up by `ghostnode update` once the `up` DNS record exists (see `server/ROOTSERVER.md`).
- **Safe files:** PNG, JPEG, WebP, GIF only (animated GIFs keep their animation; no PDF). Detected by magic bytes and decoding; images are **re-encoded** with GD (EXIF/GPS and other metadata removed, JPEG orientation applied). GIFs are fully regenerated: every frame is decoded with an own LZW decoder (exactly width × height indices, frames must lie inside the logical screen) and re-encoded with an own LZW encoder, so no uploader-chosen bytes remain except palettes, pixel indices and timing. SVG, HTML and everything else are rejected; pixel limits and a limited number of parallel decodes stop decompression bombs.
- **Limits:** size per file, quota per role (supporters get more), uploads per day, rate limits per account and IP (IPv6 per /64), checked under a per-account lock; minimum free disk space and a global size cap. Emergency stop (Not-Aus), maintenance and a pause switch block new uploads; existing files stay online.
- **Abuse / DSA:** every viewer page has “Melden” (no login, honeypot + time check, rate-limited) and contact/privacy links. The moderation queue (Admin → 📤 Upload, permission `upload.moderate`) can block (served as **451**), release, delete (**410**) and stop accounts from uploading; a file is blocked automatically after N reports (default 3); after a moderator released it, only signed-in reporters count (double threshold), and automatic blocks are capped per hour. Blocked files can only be deleted by moderators and stay quarantined 30 days after expiry. Everything is audit-logged without plain IPs; the uploader's account id and IP (as an HMAC with a server secret, kept 30 days) are stored for abuse handling only. Delete links carry their key in the URL fragment (`#t=…`), so it never reaches a server log.
- **SFW only:** 18+ content is never allowed (terms on the upload page).
- **Storage:** `/var/lib/ghostnode-upload` outside the web root (`GN_UPLOAD_DIR`; the folder and `pub/` belong to root, only `pub/f|t|v|b|g` and the quarantine to the web user), random 12-character base62 ids in sharded folders; not part of the daily server backup; the task “📤 GhostDrop” deletes expired files. The folder can later move to the add-on storage by changing that one path.
- Tests: `php tools/tests/upload_test.php` (SQLite) and `php my.php tools/tests/upload_test.php` (MySQL/MariaDB), server side `bash tools/tests/upload_root_test.sh` (runs the real nginx block in a throw-away nginx when available).

## Admin-Zentrale

Übersicht (Kennzahlen inkl. „gerade online“ und 2FA-Quote, Aktivitäts-Diagramm 14 Tage, letzte Ereignisse, Team,
**📢 Ankündigungs-Banner** für alle / nur Angemeldete / nur Besucher mit Stil, Ablaufzeit und „wegklickbar“),
Benutzer, Rollen & Rechte (Matrix), Einladungen, Sitzungen, Sicherheit, Seiten, Protokoll (Suche, Stufe, **Benutzer,
Zeitraum**, CSV-Export des gefilterten Ergebnisses, IP direkt sperren), System (Seitentitel, **Wartungsmodus – auch
geplant mit Start/Ende**, Systemstatus, Speicherbelegung, **⏱️ Aufgabenplaner**, **💾 automatische Backups**, Werkzeuge inkl. Feeds neu laden und Datenbank optimieren),
**🗄️ Datenbank** (SQLite ⇄ MySQL, Prüfen, SQL-Sicherung), Mein Konto.
Wer nur das Recht `widgets.manage` hat, bekommt auf der Startseite den Knopf „🧩 Widgets“ zum Anordnen. **Befehlspalette** mit `Strg+K`. Auf dem Handy wird die Seitenleiste zur Reiterleiste.

**HTTPS** beim Hoster aktivieren, sonst werden Passwörter unverschlüsselt übertragen (die Admin-Zentrale warnt dann).

### 👥 VRChat group account (Zentrale → Nexus & Apps → VRChat-Gruppe)

A **second VRChat account** that only holds a moderator/admin role in the owner's own VRChat group ("GhostNode Labs"). Group ownership stays
with the owner's main account – the site refuses the main account (linked VRChat ID) and refuses an account that owns the group.

- **Sign-in:** owner only, after a fresh password + 2FA confirmation (5 minutes). Username/password + VRChat 2FA are typed in by hand; the
  password is sent to VRChat once and **never stored** – only the session cookie, encrypted (AES-256-GCM, key `vrcgruppe` in `data/keys`).
  Admins can see the status but never sign in/out or change criteria; nothing is reachable through the admin app, the API or the bot.
- **Join requests:** fetched at most every 10 min and checked against GhostNode data (linked and active GhostID, not on the ban
  list, not on the Nexus warn list, optional minimum VRChat trust rank and account age). Only clear matches are accepted automatically (separate
  switch, off by default); nothing is ever rejected automatically – everything else waits for a manual decision.
- **Moderation:** accept/reject requests, remove members, ban/unban, view the VRChat group log – every action is confirmed and written to the
  audit log with the acting person. Permissions `vrcgroup.moderate` and `vrcgroup.ban` (ban/unban).
- **Events:** public, safe-for-work calendar and club events that the owner explicitly releases ("In VRChat-Gruppe posten", off by default)
  are mirrored to the VRChat group calendar (idempotent mapping table `vrcg_events`). Only the text approved by the owner is sent – later text
  edits need a new approval, while time changes and cancellations sync automatically; deletions also run during the panic switch.
- **Announcements:** optional group posts for new VRC Nexus / Discord bot releases and site news – opt-in per source, at most 3 per 24 hours,
  existing entries are only remembered on the first run.
- **Safety:** everything pauses during the panic switch, maintenance and when the session has expired (the owner is told in the Zentrale, in the
  event log → Discord, optionally by push). Strict API budget per hour, minimum intervals per feature, back-off on HTTP 429. The VRChat API is
  unofficial – low frequency, second account only; VRChat may restrict that second account, the main account and the group ownership are unaffected.
- Background job `vrcgruppe` (cron.php, every 5 minutes, with lock). Setup steps: `docs/vrcgruppe.md`. Tests (mocked VRChat only):
  `php tools/tests/vrcgruppe_test.php` (SQLite) and `php my.php tools/tests/vrcgruppe_test.php` (MySQL/MariaDB).

## Kalender (`calendar.php`)

- Ansichten **Monat** (mit Kalenderwochen), **Woche** (Zeitleiste mit Jetzt-Linie, überlappende Termine nebeneinander),
  **Agenda** (45 Tage) und **Jahr** (12 Mini-Monate mit Punkten) sowie **Suche**
- Termine: ganztägig oder mit Uhrzeit, mehrtägig, Ort (mit Kartenlink), Link, Notizen, farbige Kategorien,
  Wiederholung (täglich/wöchentlich/monatlich/jährlich, „alle N …“, bis Datum), einzelne Termine einer Serie löschbar
- Privat-Markierung: private Termine sehen nur angemeldete Admins (Besucher sehen nur öffentliche)
- Gesetzliche **Feiertage** (bundesweit + wählbares Bundesland), **Countdowns** als eigene Ebene – nur lesend:
  der Kalender zeigt die Countdowns an, verändert sie aber nie
- Drag & Drop (Monatsansicht), Klick in einen Tag/eine Uhrzeit legt dort einen Termin an, Duplizieren
- Import/Export als `.ics` (Google, Apple, Outlook, Thunderbird), Ebenen-/Kategorie-Filter, Tastenkürzel, Druckansicht
- **Kalender-Abos per URL** (iCal/.ics/webcal, z. B. WoltLab-Forenkalender, Google, Outlook, Nextcloud): eigene Farbe,
  automatische Aktualisierung (15 Min. bis 1 Woche, mit ETag), neue/geänderte/gelöschte/abgesagte Termine werden
  übernommen, verschobene Einzeltermine von Serien ebenso; Abo-Termine sind schreibgeschützt (können aber als eigener
  Termin kopiert werden). Abo-Links enthalten oft persönliche Zugangsschlüssel – Abos sind daher standardmäßig privat.
- **Wiederholungen wie im Profi-Kalender**: wöchentlich an mehreren Tagen, monatlich am n-ten/letzten Wochentag
  („jeden 2. Samstag“), Ende nach Datum oder nach Anzahl
- **Schnell-Eingabe** (Taste `Q`): „Morgen 19 Uhr Stammtisch @Stuttgart #Con“, „jeden 2. Samstag 15 Uhr Walk“, „24.12. Heiligabend“
- **Erinnerungen** (5 Min. bis 1 Woche vorher) als Hinweis + Browser-Benachrichtigung auf Startseite und Kalender,
  „Nächste 24 Std.“-Leiste auf der Startseite
- **Kalender aufs Handy**: geheimer Abo-Link (nur öffentliche oder alle Termine) für Google/Apple/Outlook, jederzeit erneuerbar
- **Jahrestage/Alter** bei jährlichen Terminen („Luna (30)“), **Überschneidungs-Warnung**, einzelne Termine als `.ics`
- Datenbank: `data/db/calendar_<zufall>.sqlite` (Ordner per `.htaccess` gesperrt, Dateiname nicht erratbar) bzw. MySQL `cal_*`,
  wird beim ersten Aufruf automatisch angelegt und ist im Backup enthalten.

## Budget (`budget.php`)

- **📊 Übersicht**: Kennzahlen mit Vergleich zum Vormonat (Einnahmen, Ausgaben, Netto mit Sparquote, offen, **pro Tag übrig**),
  gestapelte Ausgaben-Quote (Fixkosten / Abos / Sonstige / übrig), **Donut-Diagramm nach Kategorie** (Klick filtert die Liste),
  Kategorie-Limits, „Demnächst fällig“ (inkl. Kündigungsfristen) und Sparziele auf einen Blick.
- **Buchungen**: Schnell-Eingabe mit Datum und Kategorie-Vorschlägen (Taste `N`), Suche (Taste `/`), Filter nach Kategorie und Status,
  Sortierung, einklappbare Bereiche, Icons je Kategorie, Herkunft (📄 CSV / 🏦 Bank / ↻ Vorlage), ✓ abhaken, „alle bezahlt“,
  duplizieren, bearbeiten (auch Datum), ⚙ **Regel für ähnliche Buchungen** direkt aus einer Buchung.
- **🪄 Kategorien neu erkennen**: ordnet importierte Buchungen mit der verbesserten Erkennung (Supermärkte, Tankstellen, Streaming,
  Gaming, Lieferdienste, Mobilität, Online-Shopping, Software …) und deinen Regeln neu ein.
- **👁 Privat-Modus** (Taste `P`): verwischt alle Beträge – z. B. beim Bildschirm teilen.
- **📈 Statistik**: Balkendiagramm Einnahmen/Ausgaben/Netto pro Monat (Archiv + laufender Monat), Durchschnitte, bester Monat,
  Kategorien der letzten 6 Monate als Tabelle, „Wo geht das Geld hin?“ (Top-Händler), alle Monate mit Sparquote.
- **🎯 Planung**: **Limits pro Kategorie** (mit Ampel), **Ziel-Sparquote**, **Sparziele** (Fortschrittsring, Einzahlen/Entnehmen mit
  Verlauf, optional als Ausgabe „Sparen“ buchen, nötige Rate pro Monat bis zum Termin) und **Regeln** („Text enthält … → Kategorie,
  Bereich, umbenennen oder beim Import ignorieren“) – gelten für CSV-Import und Bank-Sync.
- **🔁 Fix & Abos**: Rhythmus **monatlich, vierteljährlich, halbjährlich oder jährlich** (wird nur in den fälligen Monaten eingeplant),
  **Fälligkeitstag** (bis dahin „offen“), **Kündbar bis**-Datum mit Warnung, Kosten pro Monat/Jahr und Anteil am Einkommen sowie
  **💡 erkannte wiederkehrende Zahlungen** als Abo-Vorschlag.
- Einstellungen liegen in `budget_settings.json` (vom Backup erfasst, nicht im Repository).

## Bank-Sync (Revolut über Open Banking)

Im Budget unter **🏦 Bank-Sync**. Revolut gibt seine Open-Banking-Schnittstelle nur an lizenzierte Zahlungsdienstleister
heraus, für Privatkonten gibt es keine eigene Revolut-API. Die Anbindung läuft daher über **Enable Banking**, einen
lizenzierten Kontoinformationsdienst, der für die private Nutzung mit den eigenen Konten kostenlos ist (nur Lesezugriff).

1. Auf enablebanking.com anmelden, unter *API applications* eine **Production**-App anlegen.
2. Als Redirect-URL die Adresse eintragen, die der Bank-Sync-Reiter anzeigt (`https://…/budget.php`).
3. Die heruntergeladene `.pem`-Datei und die Application-ID im Bank-Sync hinterlegen.
4. In Enable Banking „Activate by linking accounts“ mit dem eigenen Revolut-Konto ausführen.
5. Im Bank-Sync Land + „Revolut“ wählen und verbinden – Freigabe in der Revolut-App bestätigen.

Danach werden die gebuchten Umsätze des Budget-Monats übernommen: ohne Duplikate (auch gegen CSV-Importe),
ohne interne Umbuchungen (Pockets, Tresore, Währungstausch), Fixkosten/Abos werden mit den Vorlagen abgeglichen.
Automatischer Abgleich beim Öffnen des Budgets höchstens alle 6 Std. Die Freigabe muss laut PSD2 spätestens nach
180 Tagen erneuert werden. Zugangsdaten liegen geschützt in `.openbanking.php`.

## Links & Kategorien im Browser bearbeiten

Jeder Link-Hub hat (mit Recht `links.edit`) oben die Knöpfe **＋ Link hinzufügen** und **＋ Kategorie** (Tastenkürzel: `n` = neuer Link).
Beim Überfahren einer Karte bzw. Kategorie erscheinen außerdem ✎ (bearbeiten), ✕ (löschen) und ▲▼ (Kategorie verschieben).

Die Links im `$categories`-Array der Hub-Datei sind nur der **Startbestand**. Sobald im Browser etwas geändert wird,
speichert der Hub seinen kompletten Stand in `links_<hubname>.json` – diese Datei hat danach Vorrang.
Beim Hochladen einer neuen Version der Webseite bleiben die eigenen Änderungen dadurch erhalten.
Um einen Hub auf den Startbestand zurückzusetzen, einfach die passende `links_….json` löschen.

Im Feed gibt es entsprechend **＋ Feed-Quelle** (wird beim Speichern auf einen gültigen RSS-/Atom-Feed geprüft)
und unter „Feed-Quellen verwalten" ein ✕ zum Entfernen. Gespeichert wird in `feed_sources.json`.

## Neuen Link-Hub anlegen

Eine bestehende Hub-Datei kopieren (z. B. `furry.php` → `4neuer-hub.php`) und das `$categories`-Array anpassen.
Die Zeile `if (defined('LINKS_ONLY')) return $categories;` muss erhalten bleiben – dann erscheint der Hub
automatisch auf der Startseite und alle seine Links sind über die Startseiten-Suche auffindbar.
Die Zahl am Dateianfang bestimmt die Reihenfolge auf der Startseite.

## Hinweis zur Sicherheit

Auf **nginx**-Servern wirkt die `.htaccess` nicht – dann wäre der Ordner `data/` direkt abrufbar.
In dem Fall in der nginx-Konfiguration `location /data/ { deny all; }` und `location /tools/ { deny all; }` ergänzen.

## Lizenz

Copyright © GhostNode Labs. Der Code der Webseite steht unter der **GNU Affero General Public License v3.0 (nur diese Version)** – SPDX `AGPL-3.0-only`, Volltext in [`LICENSE`](LICENSE), genau wie die App VRC Nexus.

- Wer eine geänderte Fassung öffentlich betreibt (auch nur als Webseite/Dienst), muss den Nutzerinnen und Nutzern den geänderten Quelltext anbieten (§ 13 AGPL).
- Fremde Teile behalten ihre eigene Lizenz und stehen im jeweiligen Dateikopf bzw. in `server/ROOTSERVER.md` (z. B. der Mumble-Authenticator unter `server/gnauth` mit GPL-2.0-or-later, Mastodon/Pelican/rclone/Postfix als getrennte Programme; Pelican-Plugins wie „User Creatable Servers“ (GPL-3.0) installiert man im Panel selbst – siehe `server/ROOTSERVER.md`).
- Inhalte (Texte, Bilder, Uploads der Nutzerinnen und Nutzer) und die Marke „GhostNode“ fallen nicht unter diese Lizenz.
