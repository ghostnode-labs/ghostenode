# GhostSky als Web-App – Plan (Besitzerin 2027-01-02)

Ziel: eigene Seite `ghostsky.php` mit allem, was die offizielle Bluesky-API für Nutzer bietet – bedient wie VRC Nexus, im Browser.
Zuerst nur für die Besitzerin; Freigabe für andere entscheidet sie später. Grundlage: offizielle Schnittstellen (Lexicons `app.bsky.*`, `chat.bsky.*`,
`com.atproto.*`, Stand `@atproto/api` 0.35.1, MIT – nur zum Nachlesen, eigener Code).

## Feste Entscheidungen
- Anmeldung nur über das offizielle OAuth von Bluesky (Weiterleitung, PKCE, DPoP; Grundlage `inc/modules/atproto_oauth.php`). Nie ein Passwort oder App-Passwort bei uns.
- Token verschlüsselt auf dem Server, nie im Browser, nie im Protokoll; „Verbindung trennen“ widerruft sie. Nur nötige Berechtigungen, Direktnachrichten extra zuschaltbar.
- Jede Schreibaktion nur auf Klick; keine Automatik (kein Auto-Folgen/-Liken). Ratenbegrenzung von Bluesky wird eingehalten.
- 18+-markierte Inhalte nur hinter dem vollen 18+-Tor, sonst serverseitig weggelassen. Minderjährigenschutz-Filter immer.
- Bluesky ist von der US-/CLOUD-Act-Regel ausgenommen (CLAUDE.md, Besitzerin 2026-12-29): keine Warnung, keine Bestätigung; der sachliche Abschnitt auf der Datenschutzseite bleibt.
- 4er-Raster, eigenes Seitenbild, keine Emojis als Zeichen, de/en/fr/ja.

## Etappen (je Sonnet-Bau, Opus-Prüfung, volle Tests)
1. Verbinden + Lesen: OAuth mit Erneuerung, Seite, Startseite (Folge ich, eigene Feeds), Beitrag mit Antworten, Profile, Suche (Beiträge, Personen), Lesezeichen, Trends.
2. Schreiben: Beitrag, Antwort, Zitat, Thread, Bilder + Alt-Text, Video, Linkkarte, Entwürfe, Löschen, Antwort-/Zitat-Regeln; Gefällt mir, Teilen, Lesezeichen, Folgen.
3. Mitteilungen + GhostPush: Liste, gruppiert, gelesen, Einstellungen, Glocke je Person.
4. Profil + Ordnung: Profil/Bild/Status bearbeiten, Listen, Starterpakete, Feeds anheften, Stummschalten, Blockieren, Sperrlisten, stumme Wörter, Labeler, Melden.
5. Direktnachrichten: Chats, Anfragen, Gruppen, Reaktionen (eigene Berechtigung; nicht Ende-zu-Ende-verschlüsselt, deutlicher Hinweis).
6. Extras wie in VRC Nexus: Spalten-Ansicht, Beiträge planen, Statistik/Verlauf (wer folgt neu/nicht mehr), eigene Feeds.

## Unser eigenes System wird mit besser (Besitzerin 2027-01-02)
- **Eigener GhostSky-Server:** die Seite arbeitet mit jedem AT-Konto, also gleich gut mit Konten auf unserem Server wie mit denen bei Bluesky (Etappe 1). Später Konten für Mitglieder per GhostID auf Antrag.
- **Gemeinsamer Kern:** ein Modul für Anmeldung, Token, Abrufe und Bremse; Social-Bot, GhostLabels und Sicherung stellen nach und nach darauf um statt je eigener Abrufe (ab Etappe 2, nur ohne Verhaltensänderung).
- **GhostPush:** Mitteilungen von Bluesky (Etappe 3). **GhostLabels:** Abzeichen in Profilen und Beiträgen sichtbar (Etappe 1), selbst vergeben/abwählen (Etappe 4).
- **GhostTranslate:** „Übersetzen“ an jedem Beitrag über unseren eigenen Dienst (Etappe 1). **GhostMedia:** Bilder aus der Auswahl direkt in einen Beitrag übernehmen, SFW/18+ getrennt (Etappe 2).
- **GhostCommunity/GhostSocials:** was sich bewährt, dort nachziehen, soweit es dort noch fehlt: Entwürfe, geplante Beiträge, Antwort-Regeln, Starterpakete, gruppierte Mitteilungen, Spalten-Ansicht (Etappe 6, vorher Abgleich, was es schon gibt).
- **GhostLive:** Live-Status und Beitrag beim Streamstart (Etappe 4, zusammen mit den GhostLive-Extras).

## Nicht dabei
Telefonbuch-Abgleich (`app.bsky.contact.*`), Moderations-Schnittstellen nur für Bluesky-Mitarbeitende, Altersprüfung von Bluesky (bleibt bei Bluesky), unfertige `unspecced`-Aufrufe außer Trends.
