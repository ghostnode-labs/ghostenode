# GhostMovie – Entwurf für Roadmap und Changelog (NICHT veröffentlicht)

Stand: 2026-12-18, Etappe P1e. Dieser Text wird **erst zum Release** nach `Roadmap.php` bzw. in die Release-Notizen übernommen (bis dahin Zweig `backup/ghostmovie`).
Voraussetzungen vor dem Release: TMDB-Antwort zu Bild-Cache/Logo/Disclaimer (Plan §4.4), offizielle Fassung des Disclaimers, TMDB-Logo-Datei (`assets/img/`, Lizenzzeile in `docs/third-party.md`), Schlüssel auf dem Server (`ghostnode movie zugang`), `ghostnode movie an`.

## Roadmap-Einträge (Spalte „Fertig“, Schlüssel => Status)

```php
'GhostMovie: Filme, Serien und Anime entdecken, suchen und merken (Daten von TMDB, ohne Werbung und Tracking)' => 'done',
'GhostMovie: Release-Kalender für Kino, Streaming und neue Folgen, öffentlicher Kalender-Feed (.ics)' => 'done',
'GhostMovie: Merkliste, Folgen-Fortschritt und privater Kalender-Link für dein GhostProfile' => 'done',
'GhostMovie: Streaming-Finder nach Region (Quelle JustWatch über TMDB) und Anime-Erkennung' => 'done',
```

Offen / später (Spalte „Planung“): Zusatzquellen und Uhrzeiten (TVmaze/AniList), Benachrichtigungen, geteilte Listen, CalDAV über GhostCloud, 18+-Bereich (nur nach rechtlicher Freigabe, Bau und Prüfung durch Opus).

## Changelog (deutsch, für die Release-Notizen)

### Neu: 🎬 GhostMovie
- **Entdecken:** Filme, Serien und Anime mit Trends, Suche, Genre-Filter und Detailseiten (Besetzung, Staffeln und Folgen, Bilder, Empfehlungen). Anime wird über Genre „Animation“ und Originalsprache Japanisch erkannt; die Moderation kann Einzelfälle von Hand zuordnen.
- **Release-Kalender:** Monatsraster und Liste mit Kino-, Digital-, Disc- und TV-Terminen sowie neuen Folgen; Filter nach Art, Termin-Typ und Land. Termine sind ganztägig (keine erfundenen Uhrzeiten); verschobene Termine zeigen „verschoben von …“. Öffentlicher Feed zum Abonnieren: `ghostmovie.php?feed=ics`.
- **Bibliothek (mit GhostID):** Status (geplant, ich sehe, gesehen, pausiert, abgebrochen), Favorit, private Bewertung, Fortschritt je Folge, Region/Sprache/Anbieter, privater Kalender-Link (nur ein Prüfwert gespeichert, jederzeit widerrufbar). Export und Löschung im Datenschutz-Center.
- **Streaming-Finder:** Anbieter je Region (Abo, Leihen, Kaufen, Werbung) – Quelle JustWatch über TMDB; ein Digital-Termin ist kein Abo-Start.
- **Datenschutz:** Alle Abrufe macht nur unser Server; deine IP-Adresse und deine Kontodaten gehen nie an TMDB. Bilder liefert unser Server aus. Keine Suchhistorie. Trailer sind nur ein Link (YouTube, US-Anbieter) – erst nach deinem Klick.
- **Betrieb (Admin):** eigene Karte „🎬 GhostMovie“ (Zwischenspeicher, Bilder-Modus, Bild-Speicher, Kalender-Läufe, Anime-Einstufung, „Alle TMDB-Inhalte löschen“); Root-Befehl `ghostnode movie` (Zugang, Status, Zeitplan).
- 18+ ist fest gesperrt: keine Route, kein Schalter, keine Anzeige.

### Neu (Englisch, for the release notes)
- 🎬 **GhostMovie** – discover films, series and anime (data from TMDB, no ads, no tracking), release calendar with a public `.ics` feed, a private library with progress and a private calendar link, streaming finder by region (JustWatch via TMDB). Only our server talks to TMDB; your IP address and account data never go there. This product uses the TMDB API but is not endorsed or certified by TMDB.

## Hinweise für die Veröffentlichung
- Wortlaut des Disclaimers: zwei leicht abweichende offizielle Fassungen (FAQ / Nutzungsbedingungen) – vor Release prüfen (Plan §2.9).
- Datenschutzzeile (DE + EN) steht bereits in `datenschutz.php`; rechtliche Prüfung durch die Besitzerin/Fachperson vorbehalten.
- Nach dem Merge nach `main`: `php tools/build-theme-warm.php` (falls CSS geändert), `php tools/i18n-build.php`, Golden-Dateien prüfen.
