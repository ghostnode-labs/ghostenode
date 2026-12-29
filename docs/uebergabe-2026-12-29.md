# Übergabe 29.12.2026 (abends, „Speichern“)
Nur Sicherungszweig – nicht nach main übernehmen.

## Live
- Webseite main `edcc0ba0`: GhostBuild (pcbau.php), alle CI-Läufe grün.
- Bot main `1a096a2`, v2.25.2. Beides braucht noch `ghostnode update` durch die Besitzerin.

## Fertig, noch nicht veröffentlicht
- **Bot 2.26.0** (Etappe 4: Kanäle/Rollen, Tickets, Vorlagen, Emotes): Repo node_discord, Zweig `backup/plattformen-e4`. 426/426 Tests, zweimal von Opus geprüft; die letzten zwei Pflichtpunkte (faire Gesamtgrenze, ruhige Wiederholung) vom Lead eingebaut, Gegenprobe rot/grün. Offen: package.json auf 2.26.0, Push auf main – erst zusammen mit `ghostnode bot raeume`.

## Angefangen, UNGEPRÜFT
1. **work/bot-raeume** (`ghostnode bot raeume an|aus|status`, Synapse-Gruppe „bots“): Modul, Befehl, Doku und Vervollständigung committet, danach ein WIP-Commit. Offen: Schlussbericht fehlte, Tests und Golden laufen lassen, mit den echten createRoom-Anfragen des Bots prüfen, Beleg „kein Zeitfenster mit offenem Raum“, Opus-Prüfung (high), volle Tests.
2. **work/spukpost**: Startseite je Mail-Domain (`ghostnode mailcow domain seite <domain> an|aus|status`) in zwei Commits; danach WIP: zweite Adresse für jedes Konto. Offen: fertig bauen, Tests SQLite + MySQL, Opus-Prüfung (high, private Post), volle Tests.

### Vorgabe „jedes Konto bekommt immer zwei Adressen“ (Besitzerin 29.12.)
name@Hauptdomain und name@zweite Domain (bei ihr spukpost.de), neue und bestehende Konten.
- EIN Postfach, die zweite Adresse ist ein Alias über mcow_sync (Kennzeichen MCOW_MARK).
- Einstellung „Zusätzliche Domains für alle Konten“ (leer = aus, nur in Mailcow vorhandene, nichts fest verdrahtet), dazu wenn möglich `ghostnode mailcow domain fueralle <domain> an|aus`.
- Von Hand angelegte Aliasse/Postfächer nie ändern (dort bestehen zwei). Belegt → überspringen und als Konflikt zeigen.
- Reservierte Namen, alte Benutzernamen, Umbenennung, Sperre, Löschung wie auf der Hauptdomain; mailreg lehnt name@zweite-Domain fremder Konten ab; postmaster@/abuse@ ans Admin-Postfach.
- Beide Adressen als Absender wählbar, serverseitig nur eigene; Sende-Grenze gemeinsam. Beleg, dass Mailcow Senden als Alias erlaubt.
- Alias-Grenze der Domain (400) anheben, Fehler sichtbar. Aus = eigene Aliasse abschalten, nicht löschen.
- Startseite: „Konto erstellen“ statt „Postfach anlegen“, Hinweis auf beide Adressen. Datenschutz, Auskunft, Löschung ergänzen.
- Die Startseite hat nie ein Passwortfeld; fremde nginx-Blöcke nie überschreiben. Frage offen: Läuft unter der Domain schon etwas, das bleiben soll?

## Reihenfolge bei „Weiter“
1. bot-raeume fertig prüfen → Datenschutztext der Webseite für Etappe 4 ergänzen (Einladungslinks, Themen, Ticket-Zuordnung 30/60 Tage, Sperrliste, Vorlagen) → volle Tests → main; dann Bot 2.26.0 auf main. Danach der Besitzerin die Rechte-Tabelle geben.
2. spukpost fertig bauen, prüfen, testen, main; dann DNS-A-Eintrag und Befehle nennen.
3. Kleine Punkte: Bot A7 (Entzug nach einer fehlgeschlagenen Webseiten-Abfrage, Entscheidung der Besitzerin), GhostPad 500, GhostVPN-Selbstbedienung, Panel-Konten, GhostPlaner-Rest.

## Bot-Rechte für 2.26.0
Telegram (Admin): Gruppeninfo ändern (Name/Bild), Nutzer einladen (Links), Themen verwalten (Themen, Tickets, Vorlagen), Admins hinzufügen (Rollen). Team-Gruppe für Tickets: Forum, nicht öffentlich.
GhostChat: Machtstufe 50 für Name/Thema/Bild/Emotes, über der Person für Rollen; Räume anlegen über `ghostnode bot raeume an`.

## Hinweise zur Testumgebung
- Lokal rot, auf main genauso: Root-Tests sylvan, updfreigabe, loginip, pixelfed, darkroom (sylvan und loginip mit main verglichen). Maßgeblich ist der CI-Lauf.
- TMPDIR kurz halten (/tmp/gnt), sonst schlägt video_dl_test fehl.
- Helfer-Grenze bis März 2027: 2 Opus, 3 Sonnet, 4 Haiku; sparsam.

## Neu (29.12., nach dem Speichern): Seite loona.php
Auftrag: https://ghostnode-labs.dev/loona.php im GhostNode-Stil. Untertitel wörtlich: „Wichtige Infos über mich, meine Interessen und Projekte sowie Regeln und Hinweise für den Umgang mit mir in VRChat und im echten Leben. 🐾✨“
- Öffentliche Seite, Anzeigename nur „Loona“; nie voller Name, private Mail-Adresse, Wohnort. Nichts 18+ und kein Hinweis darauf.
- Texte im Browser bearbeitbar, NUR von der Besitzerin (feste Bereiche: Kurz über mich, Interessen, Projekte, VRChat-Regeln, Echtes Leben, Kontakt); leere Bereiche für andere unsichtbar. Ausgaben maskiert, CSRF, viewonly-Liste ergänzen.
- Keine persönlichen Angaben erfinden: ohne ihre Angaben Entwurf nur für sie sichtbar, erst nach ihrem OK öffentlich. Projekte aus öffentlich Bekanntem (GhostNode, VRC Nexus, GhostBot, D2 Nexus).
- 4er-Raster, eigenes Seitenbild, Navigation, Übersetzung, Emojis nur im Inhalt. Nach bot-raeume/2.26.0, vor spukpost einschieben (klein).

## Neu: Browser-Erweiterung für assets.php (Besitzerin 29.12.)
Wunsch: Chrome-Erweiterung, mit der sie auf Jinxxy/Gumroad einen Artikel mit einem Klick an https://ghostnode-labs.dev/assets.php schickt. Reihenfolge: nach loona.php und Spukpost.
- Manifest V3, Chrome/Edge/Brave, wenn möglich auch Firefox. Nur minimale Rechte: activeTab + scripting, Host-Rechte höchstens für ghostnode-labs.dev; nichts im Hintergrund, kein Mitlesen anderer Seiten, keine Cookies/Zugangsdaten der Shops.
- Nur auf Klick: Titel, Link, Ersteller, Preis, Vorschaubild, Kategorie/Tags lesen; Fenster mit Vorschau zum Ändern, dann Senden. Dublette melden. Keine gekauften Dateien laden oder übertragen.
- Anmeldung: eigener Schlüssel nur für „Eintrag anlegen“, in Mein Bereich erzeugt/widerrufbar, als Prüfsumme gespeichert, Bremse, Audit. Nie Passwort oder Sitzung. Server prüft Rechte, Felder und Adressen neu (SSRF beim Bild). 18+-Artikel nur als solche markiert hinter dem Tor, nie öffentlich.
- Vorhandenen Jinxxy-/Gumroad-Import der Webseite wiederverwenden. Auslieferung als ZIP (Entwicklermodus) im Marktplatz; Chrome Web Store nur optional (US, Google-Konto).
- Sonnet baut, Opus prüft (Schlüssel, Schreibzugriff).
