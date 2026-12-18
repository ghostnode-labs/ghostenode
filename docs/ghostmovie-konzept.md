# GhostMovie – Gesamtkonzept und Entwicklungsspezifikation

**Projekt:** GhostNode Labs  
**Stand:** 18. Dezember 2026  
**Status:** Planung / API-Prototyp  
**Zielgruppe:** Entwicklung mit Claude Code und Codex

## 1. Projektziel

GhostMovie ist ein öffentliches, kostenloses Film-, Serien- und Anime-Portal innerhalb von GhostNode Labs. Es vereint Metadaten, Streaming-Suche, persönliche Watchlists, Empfehlungen und einen Release-Kalender. Es ist kein Streaminghoster und stellt keine urheberrechtlich geschützten Filme zum Download bereit.

- Privates, nichtkommerzielles Hobbyprojekt; freiwillige Spenden ohne Gegenleistung.
- Keine Werbung, kostenpflichtigen Funktionen oder Abonnements vorgesehen.
- Eigene Infrastruktur in der EU; externe Datenquellen bleiben externe Dienste.
- GhostID als zentrale Anmeldung und Altersfreigabe.
- SylvanClub ist ein unabhängiges Projekt und kein Bestandteil von GhostMovie.

## 2. Entwicklungsregeln

Vor Änderungen bestehendes Repository, CLAUDE.md, Architektur, Datenbankschema, Authentifizierung und Designsystem vollständig prüfen. Bestehende Funktionen wiederverwenden. PHP ohne zusätzliches Framework, SQLite und MySQL/MariaDB unterstützen, sofern dies dem bestehenden GhostNode-Core entspricht. Bestehendes Designsystem (hig.css, Raster und Kontrastvorgaben) übernehmen. Keine Zugangsdaten committen. Keine ungeprüften Änderungen an main oder Releases. Externe Schnittstellen ausschließlich lesend für Metadaten verwenden; lokale Benutzerfunktionen dürfen selbstverständlich schreiben.

## 3. Hauptbereiche

| Bereich | Inhalt |
|---|---|
| Startseite | Trends, Neuerscheinungen, Empfehlungen, kommende Releases |
| Anime | Anime-Filme, Serien, Staffeln, Episoden, Specials, OVAs |
| Filme | Kino, digitale Veröffentlichungen, Streaming |
| Serien | Serien, Staffeln, Episoden und Specials |
| Release-Kalender | Tages-, Wochen-, Monats- und Jahresansicht |
| Streaming-Suche | Anbieter, Länder und Verfügbarkeitsarten |
| Meine Bibliothek | Watchlist, Favoriten, Verlauf und Fortschritt |
| Community | Bewertungen, Rezensionen und optional geteilte Listen |
| 18+ | Separater, optionaler und zugriffsgeschützter Metadatenbereich |
| Administration | API-Status, Cache, Moderation, Synchronisierung |

Anime ist eine eigene Hauptkategorie der Oberfläche, kein natives TMDB-Medienformat. Anime-Filme und Anime-Serien intern weiterhin als movie bzw. tv speichern. Genre Animation (16) und Originalsprache Japanisch sind lediglich Klassifizierungssignale, keine zuverlässige Definition. Manuelle Korrekturen und optionale Anime-Datenquellen vorsehen. Keine doppelten Einträge in der Gesamtansicht.

## 4. Datenquellen und Lizenzierung

| Quelle | Aufgabe | Priorität |
|---|---|---|
| TMDB | Primäre Film-, Serien- und Anime-Metadaten, Bilder, Personen, Releases, Watch Providers | MVP |
| TVmaze | Ergänzende Episodentermine und Serienkalender | Später |
| AniList | Anime-Klassifizierung und Ausstrahlungstermine | Später |
| Jikan | Optionale Anime-Saison- und Kalenderdaten (inoffizielle MAL-Schnittstelle) | Später |
| Wikidata | Optionale zusätzliche Identifikatoren | Später |

Nur kostenlose, dokumentierte und für den konkreten Einsatzzweck zulässige Schnittstellen integrieren. Keine HTML-Scraper oder Umgehung von Zugangsbeschränkungen. Kostenlose APIs sind nicht automatisch frei lizenziert. TMDB bietet nichtkommerzielle API-Nutzung unter Bedingungen; öffentliche Spendenfinanzierung und zulässige Cache-/Bildnutzung vor Produktivstart prüfen und bei Unklarheit schriftlich bestätigen lassen. AniList-Nutzungsbedingungen insbesondere hinsichtlich konkurrierender Dienste, Datenspeicherung und Massendownloads prüfen. TVmaze-Lizenz und Attribution berücksichtigen. Keine unzulässige Übernahme von Datenbeständen.

Offizielle Dokumentation:

- https://developer.themoviedb.org/reference/intro/getting-started
- https://developer.themoviedb.org/docs/faq
- https://www.themoviedb.org/api-terms-of-use
- https://www.tvmaze.com/api
- https://docs.anilist.co/
- https://docs.api.jikan.moe/

TMDB-Logo und vorgeschriebene Attribution gemäß aktuellen Branding-Regeln anzeigen, einschließlich des vorgeschriebenen Disclaimers (Wortlaut vor Veröffentlichung prüfen). JustWatch als Quelle der Watch-Provider-Daten kennzeichnen. Externe Bilder und Trailer nur gemäß den jeweiligen Bedingungen einbinden.

## 5. TMDB-Integration

Basis: `https://api.themoviedb.org/3`. Authentifizierung serverseitig über konfigurierten API Read Access Token (Bearer) oder API-Key. Niemals Schlüssel im HTML, JavaScript, öffentlichen Logs oder Repository veröffentlichen. Bereits im Chat verwendete Testschlüssel vor Produktivbetrieb rotieren.

### 5.1 Endpunkte (Implementierung gegen aktuelle Referenz prüfen)

| Funktion | GET-Pfad |
|---|---|
| Suche | `/search/multi`, `/search/movie`, `/search/tv`, `/search/person` |
| Entdecken | `/discover/movie`, `/discover/tv` |
| Trends | `/trending/all/day`, `/trending/all/week` |
| Filme | `/movie/{id}` |
| Serien | `/tv/{id}` |
| Staffeln | `/tv/{id}/season/{season}` |
| Episoden | `/tv/{id}/season/{season}/episode/{episode}` |
| Personen | `/person/{id}`, `/person/{id}/combined_credits`, `/person/{id}/images` |
| Unternehmen | `/company/{id}`, `/company/{id}/images` |
| Filmstarts | `/movie/upcoming`, `/movie/now_playing`, `/movie/{id}/release_dates` |
| Serienstarts | `/tv/on_the_air`, `/tv/airing_today` |
| Altersfreigaben | `/movie/{id}/release_dates`, `/tv/{id}/content_ratings` |
| Streaming | `/movie/{id}/watch/providers`, `/tv/{id}/watch/providers` |
| Anbieterlisten | `/watch/providers/movie`, `/watch/providers/tv`, `/watch/providers/regions` |
| Konfiguration | `/configuration`, `/genre/movie/list`, `/genre/tv/list` |

Für Film-/Seriendetails zusätzlich dokumentierte Subressourcen wie `credits`, `images`, `videos`, `recommendations`, `similar`, `external_ids`, `keywords`, `translations`, `alternative_titles`, `reviews` (soweit für den Typ unterstützt). Serien zusätzlich `aggregate_credits`, `episode_groups`, `content_ratings`. `append_to_response` nur mit gültigen Subressourcen und innerhalb der API-Grenzen nutzen. Kein `latest` als ID-Subressource. Staffeln und Episoden separat und bedarfsgerecht laden.

### 5.2 Testfälle aus bisheriger Planung

- Film: Jumanji: Willkommen im Dschungel, TMDB movie ID `353486`.
- Anime-Serie: Meine Wiedergeburt als Schleim in einer anderen Welt, TMDB tv ID `82684`.
- Die ID `82684` im movie-Namensraum bezeichnet ein anderes Werk; Medienart immer mitführen.
- Vorherige JSON-Tests lieferten Suchresultate und länderspezifische Watch Providers. Anbieter und Bewertungen sind Momentaufnahmen, keine fest zu codierenden Werte.

```bash
curl --get 'https://api.themoviedb.org/3/tv/82684' \
  -H "Authorization: Bearer $TMDB_READ_TOKEN" \
  --data-urlencode 'language=de-DE' \
  --data-urlencode 'append_to_response=credits,images,videos,watch/providers,recommendations'
```

### 5.3 Detailansichten

Titel, Originaltitel, Beschreibung, Poster, Backdrop, Logo, Genres, Laufzeit, Status, Veröffentlichungsdatum, Bewertung und Stimmenzahl, Altersfreigaben, Produktionsländer, Unternehmen, Sender, Cast, Crew, Rollen und Synchronsprecher soweit verfügbar, Staffeln, Episoden, Specials, Trailer, Bildergalerie, ähnliche Werke, Empfehlungen, externe IDs und Übersetzungen. Fehlende Daten sauber kennzeichnen. Keine Synchronsprecher aus Rollenangaben erraten. Bilder über die TMDB-Konfiguration und passende Größen auflösen; Fallback bei fehlenden Bildern. Sprache de-DE als Standard, optional Originalsprache und Englisch.

## 6. Streaming-Finder

Land auswählbar, Standard DE; Kategorien flatrate (Abo), rent (Leihen), buy (Kaufen), free und ads sofern geliefert. Anbieterlogo, Name, ID und Priorität anzeigen. TMDB-Watch-Link ist nicht zwingend ein direkter Link zum Anbieter. Keine Preise, exakten Verfügbarkeitszeiten oder Direktlinks erfinden. Datum der letzten Aktualisierung anzeigen. Anbieterfilter und persönliche Abonnements optional. Streaming-Verfügbarkeit ist regional und zeitabhängig; keine Wiedergabegarantie. Trailer nur über zulässige Einbettungen, optional mit Klick-zum-Laden.

## 7. Release-Kalender

Hauptfilter: Alle / Anime / Filme / Serien. Unterfilter: Genre (Fantasy, Action, Horror, Isekai soweit klassifiziert, Romance, Comedy, Science-Fiction usw.), Land, Anbieter, Release-Typ, Watchlist. Ansichten: Heute, Tag, Woche, Monat, Jahr und kommende Releases.

Release-Typen: Kino, digital, physisch/Blu-ray, TV, Serienstart, Staffelstart, Episode, Anime-Film, Special/OVA. TMDB-Film-Release-Typen korrekt abbilden (Premiere, Limited Theatrical, Theatrical, Digital, Physical, TV). Ein digitaler Release ist nicht automatisch ein Streaming-Abo-Start. Watch-Provider-Daten liefern normalerweise keinen zukünftigen Streaming-Termin. Solche Termine nur bei explizit belegter Quelle anzeigen. Erstmals beobachtete Verfügbarkeit separat als solche markieren.

Kalendereinträge enthalten Medien-ID und Typ, optional Staffel/Episode, Datum bzw. Uhrzeit, Zeitzone, Region, Release-Typ, Quelle, Anbieter falls bekannt, Aktualisierungszeit und Status (angekündigt, bestätigt, verschoben, unbekannt). Datum ohne Uhrzeit als ganztägig behandeln; keine künstliche Mitternachts-Uhrzeit. Japanischer Ausstrahlungstermin und deutscher Streaming-Start getrennt halten. Dubletten zusammenführen, unterschiedliche regionale Releases erhalten. Abweichende Quellen nachvollziehbar darstellen.

Personalisierung: Watchlist-Kalender, Countdown bei bekanntem Zeitpunkt, Erinnerungen, GhostChat/GhostBot-Benachrichtigungen (Opt-in), ICS-Export, RSS, optional CalDAV über GhostCloud. Private Kalenderfeeds mit widerrufbaren Tokens; 18+-Inhalte nicht in öffentliche Feeds oder Standardbenachrichtigungen aufnehmen.

## 8. GhostID und persönliche Funktionen

GhostID als einzige zentrale Identität; keine zweite Passwortdatenbank. Gäste dürfen SFW-Metadaten durchsuchen. Angemeldete Nutzer können Watchlist, Favoriten, Status (geplant, aktuell, abgeschlossen, pausiert, abgebrochen), optional Episodenfortschritt, private Bewertungen, Rezensionen, eigene Listen und Anbieterpräferenzen speichern. Listen standardmäßig privat; Teilen nur ausdrücklich. Community-Funktionen und Profile des zentralen GhostNode Community Hub wiederverwenden statt duplizieren. GhostChat-Integration optional. Datenexport und Löschung vorsehen. Keine externen Konten ohne Zustimmung verknüpfen.

## 9. 18+-Bereich / NSFW

Zentrale 18+-Funktion von GhostID wiederverwenden. Keine separate Altersverifikation in GhostMovie erfinden. Serverseitig prüfen, ob GhostID eine für den jeweiligen Inhalt ausreichende Altersfreigabe liefert. Zusätzlich dienstbezogenes Opt-in; standardmäßig deaktiviert. Gäste, Minderjährige, unbekannter Status und entzogene Freigaben erhalten ausschließlich zulässige SFW-Ergebnisse. Bei fehlender oder fehlerhafter Prüfung Zugriff verweigern.

`include_adult=false` bei unterstützten Such-/Discover-Endpunkten im SFW-Modus verwenden. Zusätzlich Ergebnisse, direkte Detailaufrufe, Empfehlungen, Bilder, Suchvorschläge, Feeds, Cache und Exporte serverseitig filtern. `adult` ist keine verlässliche Altersfreigabe; regionale Freigaben, Inhaltsklassifizierung und Moderation ergänzen. Unbekannte oder nicht ausreichend klassifizierte Inhalte bei Bedarf zurückhalten. SFW- und Adult-Cache trennen; keine expliziten Vorschaubilder im öffentlichen HTML, Metadaten oder Benachrichtigungen. Private Adult-Watchlists und keine öffentliche Indexierung. Freigabeentzug muss auch laufende Sitzungen und private Feed-Tokens berücksichtigen.

Rechtlicher Freigabepunkt: Eine Selbstbestätigung reicht in Deutschland nicht für pornografische Angebote. Anforderungen insbesondere des JMStV, Datenschutz und TMDB-Bedingungen prüfen. Bis zur nachgewiesenen Eignung von GhostID und rechtlicher Prüfung explizite Inhalte deaktiviert lassen. Keine rechtswidrigen Inhalte oder Verweise darauf bereitstellen. GhostMovie hostet keine Pornovideos. Altersfreigaben und sensible Nutzungsdaten minimieren; besondere Kategorien personenbezogener Daten nach DSGVO gesondert bewerten.

## 10. Architektur

```text
Browser / optional Nexus / autorisierte Clients
                 |
          GhostMovie Web + API
                 |
      GhostID / Policy / Moderation
                 |
       Service Layer + Repository
                 |
          SQLite / MySQL
                 |
       Cache + Scheduler + Queue
                 |
     Provider Adapter (read-only)
       TMDB | TVmaze | AniList | Jikan
```

Provider-Adapter mit einheitlichen DTOs, Pagination, Timeouts, Fehlerbehandlung und konfigurierbaren Limits. Serverseitige Abrufe, bedarfsgerechte Aktualisierung und Cache nur soweit Nutzungsbedingungen dies erlauben. Keine Vollspiegelung als Standard. HTTP 429 und Retry-After respektieren, Backoff mit Jitter, parallele Abrufe begrenzen, identische Anfragen zusammenfassen. Stale-Daten nur zulässig und gekennzeichnet anzeigen. Fehler eines optionalen Providers dürfen die Hauptfunktion nicht blockieren. AniList nutzt GraphQL POST für lesende Queries; Read-only bedeutet keine Mutationen, nicht zwingend HTTP GET.

## 11. Datenmodell (Vorschlag, bestehendes Schema prüfen)

| Tabelle | Zweck |
|---|---|
| media | Interne ID, Typ, TMDB-ID, Klassifizierung, Metadatenreferenz |
| media_external_ids | Provider und externe IDs |
| media_translations | Lokalisierte Daten, soweit Speicherung zulässig |
| seasons / episodes | Staffel- und Episodenreferenzen |
| release_events | Regionale Releases mit Quellen und Status |
| watch_providers | Anbieterreferenzen |
| availability | Medien-, Länder-, Anbieter- und Angebotsart-Zuordnung |
| provider_cache | Zulässige Cache-Daten, TTL, Scope, Sprache und Region |
| user_watchlist / user_progress | GhostID-bezogene private Listen und Fortschritt |
| user_preferences | Sprache, Region, Anbieter und Adult-Opt-in |
| user_reviews | Bewertungen und Rezensionen |
| notification_subscriptions | Erinnerungen und Opt-ins |
| moderation_reports / audit_log | Meldungen und administrative Aktionen |
| sync_jobs | Abrufstatus, Fehler, nächster Versuch |

Eindeutiger Schlüssel für externe Medien: `(provider, media_type, external_id)`. Keine Gleichsetzung von Film- und Serien-IDs. UTC für bekannte Zeitpunkte, separate Datumsfelder für ganztägige Termine. Fremdschlüssel, Indizes, parametrisierte SQL-Abfragen, portable Migrationen und Transaktionen. Keine sensiblen Inhalte in Audit-Logs. Lösch- und Aufbewahrungskonzept definieren.

## 12. Sicherheit und Administration

- Serverseitige Authentifizierung und objektbezogene Autorisierung; CSRF-Schutz bei Schreibaktionen, XSS-Schutz, SQL-Parameterbindung, CSP und sichere Cookies.
- Externe Hosts und Bildpfade validieren; SSRF verhindern, keine beliebigen URLs abrufen. API-Schlüssel ausschließlich in geschützter Konfiguration.
- Rate-Limits für eigene öffentliche Endpunkte, Suchanfragen und Schreibfunktionen.
- Admin-Dashboard für Providerstatus, Quoten/429, Cache, Jobs, Fehler, Klassifizierungs-Korrekturen und Meldungen. Rollen nach Least Privilege, administrative Änderungen protokollieren.
- Rezensionen moderieren, Meldungen und Blocklisten aus dem Community Hub nutzen. Keine unnötige Speicherung sensibler Suchhistorie.
- Backups, Wiederherstellung und Migrationen für beide Datenbanktypen testen.

## 13. Oberfläche

GhostNode-Design: dunkel, Cyan/Gold, responsiv, bestehende Komponenten und Designregeln. Navigation: Start | Anime | Filme | Serien | Release-Kalender | Streaming | Meine Bibliothek. Suchleiste mit Medienartfilter, Karten mit Poster, Titel, Jahr, Bewertung und Verfügbarkeit. Detailseite mit Backdrop, Tabs für Übersicht, Cast, Staffeln, Streaming, Bilder und Empfehlungen. Kalender mit Listen- und Rasteransicht. Tastaturbedienung, Fokuszustände, Kontrast, Alternativtexte und reduzierte Bewegung beachten. Keine generativ erzeugten Filmcover. Adult-Modus visuell klar getrennt, ohne Inhalte vor Freigabe zu laden.

## 14. Umsetzungsreihenfolge (Vorschlag)

1. P0: Repository-Analyse, API-Bedingungen, GhostID-Schnittstelle, Secrets, Datenbankmigrationen, Sicherheitsmodell.
2. P1: TMDB-Adapter, Suche, Detailseiten, Bilder, Film/TV/Anime-Klassifizierung, regionale Streaming-Anbieter.
3. P1: Release-Kalender mit TMDB, Datums-/Regionslogik, Filter und Dublettenbehandlung.
4. P1: GhostID-Anmeldung, Watchlist, Fortschritt, persönliche Kalender.
5. P1: Adult-Zugriffskontrolle und Moderation; produktive Aktivierung erst nach rechtlicher und technischer Freigabe.
6. P2: Optionale TVmaze-/AniList-/Jikan-Adapter nach Lizenzprüfung, Benachrichtigungen, ICS/RSS/CalDAV, Community-Funktionen.
7. P2: Administration, Performance-Optimierung, Barrierefreiheit, Dokumentation und Betrieb.

## 15. Abnahmetests

- Film 353486 und TV 82684 korrekt getrennt; Suche, Pagination und fehlende Bilder funktionieren.
- Deutsche und internationale Anbieter korrekt gruppiert; keine erfundenen Preise oder Release-Daten.
- Kalenderfilter, Zeitzonen, ganztägige Termine, Verschiebungen und Dubletten getestet.
- Gäste und Konten ohne Freigabe erhalten keine Adult-Daten, auch nicht per Direkt-ID, Cache, Bildproxy, Feed oder Empfehlung. Freigabeentzug getestet.
- Watchlists und Fortschritt anderer Konten nicht unbefugt abrufbar; Export/Löschung funktionieren.
- API-Ausfall, 429, ungültige Antworten, Timeouts und leere Resultate sauber behandelt.
- Secrets nicht in Browser, Repository oder Logs; XSS, CSRF, SSRF, SQL-Injection und Rechteprüfungen getestet.
- SQLite und MySQL/MariaDB: Migrationen, CRUD, Indizes und Tests grün.
- Responsive Darstellung und Tastaturbedienung prüfen; Attribution sichtbar.
- Unit-/Integrationstests mit anonymisierten Fixtures; optionale Live-Tests getrennt und ohne Schlüssel im Repository.

## 16. Übergabe an Claude Code

Zuerst Bestand analysieren und Implementierungsplan mit betroffenen Dateien, Migrationen und offenen Fragen vorlegen. In kleinen, testbaren Modulen arbeiten. Bestehende GhostID-, Community- und Designfunktionen nicht unnötig neu entwickeln. Änderungen dokumentieren, Tests ausführen und Ergebnisse berichten. Keine ungeprüften Pushes oder Releases; bestehende Projektregeln beachten. Nicht verfügbare Daten, nicht unterstützte Endpunkte und rechtliche Blocker ausdrücklich melden statt Platzhalter als fertig auszugeben.

## 17. Offene Entscheidungen und Grenzen

- Konkreter Repository-Pfad, URL/Routing und vorhandene GhostMovie-Implementierung wurden für dieses Dokument nicht geprüft.
- TMDB-Lizenzbedingungen, Spendenmodell, Bild-/Cache-Regeln und optionale Provider vor Veröffentlichung verifizieren.
- GhostID-Altersfreigabe technisch und rechtlich prüfen; Adult-Modul bis dahin gesperrt.
- Exakte Cache-TTLs, Jobintervalle, Tabellenbezeichnungen und UI-Details nach Bestandsanalyse festlegen.
- API-Endpunkte sind Implementierungskandidaten, keine vollständig live getestete Liste.
- GhostBooks, GhostMotion, Synapse Admin Center und SylvanClub sind nicht Bestandteil dieses Entwicklungsauftrags.

Dieses Dokument fasst die bisherige GhostMovie-Planung zusammen und ergänzt technische Umsetzungsvorschläge. Es ist keine Bestätigung bereits implementierter Funktionen.
