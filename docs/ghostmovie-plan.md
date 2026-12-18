# GhostMovie – Bestandsanalyse und Implementierungsplan (P0)

**Stand:** 18. Dezember 2026 · **Zweig:** `work/ghostmovie` (von `main`) · **Status:** nur Plan, nichts gebaut, nichts gepusht
**Grundlage:** `docs/ghostmovie-konzept.md` (Abschnitt 14 Schritt P0, Abschnitt 16) und der Code dieses Repositories.
Kennzeichnung: **„unsicher“** = nicht belegt/nicht geprüft, vor dem Bauen klären. Aufwandszahlen sind grobe Schätzungen in Personentagen (PT) für eine Entwicklerin/einen Entwickler mit Claude Code, inklusive eigener Tests auf SQLite und MySQL/MariaDB.

---

## 0. Kurzfassung

- GhostMovie wird als **eigenes Datenbank-Modul `movie`** (Tabellen-Präfix `mv_`, SQLite-Datei `movie_<zufall>.sqlite`) nach dem Vorbild von **GhostGames (Game Hub)** gebaut: eine Seite `ghostmovie.php`, Logik in `inc/modules/ghostmovie*.php`, Abruf-Werkzeug `tools/movie-sync.php` (nur CLI), Root-Skript-Modul `server/module/73-movie.sh` (`ghostnode movie …`), Admin-Karte, Tests mit Attrappen.
- Der TMDB-Schlüssel (**API Read Access Token**, Bearer) liegt nur in `/etc/ghostnode/tmdb.env` (0640 root:Web-Benutzer), wird von `ghostnode movie zugang` unsichtbar eingelesen und nur vom PHP-Server gelesen. Besucher kontaktieren TMDB nie (auch Bilder laufen über einen eigenen Bild-Cache/-Proxy – Vorschlag, Freigabe offen).
- **Harte Grenzen aus den TMDB-Bedingungen** (Stand 2026-12-18, siehe Abschnitt 4): nur nichtkommerziell, **kein Zwischenspeichern länger als 6 Monate**, Logo + Disclaimer Pflicht, keine KI-/ML-Nutzung der Daten, **keine pornografischen/obszönen Inhalte**. Letzteres ist mit dem geplanten 18+-Bereich **nicht ohne Klärung vereinbar** – 18+ bleibt gesperrt (Abschnitt 5).
- „GhostID“ gibt es im Code nicht als eigenen Begriff: gemeint ist das **vorhandene Webseiten-Konto** (`current_user()`, Rechte über `can()`/`roles.php`, Verified 18+ über `botsso_verified18`). Keine zweite Anmeldung.
- **Etappen:** P1a Fundament (2–3 PT) → P1b Suche/Details/Bilder/Anime/Streaming (3–4 PT) → P1c Release-Kalender (2–3 PT) → P1d Konto: Bibliothek/Fortschritt/ICS (2–3 PT) → P1e Admin/Datenschutz/Doku/Härtung (2–3 PT) = **P1 ≈ 11–16 PT**. P2 (Zusatzquellen, Benachrichtigungen, Community) ≈ 10–14 PT. 18+ (P3, Opus) erst nach rechtlicher Freigabe, ≈ 4–6 PT.

---

## 1. Bestandsanalyse – was sich wiederverwenden lässt

### 1.1 Vorbild GhostGames (Game Hub)

| Baustein | Fundstelle | Wiederverwendung für GhostMovie |
|---|---|---|
| Seitenaufbau, Router per `?q`, `?g`, `?cover`, `?map` | `gamehub.php` (566 Z.) | gleiches Muster: eine öffentliche Seite, Nebenaufrufe (Bild, Export) vor dem HTML mit eigenen Sicherheits-Headern (CSP `sandbox`, `nosniff`, `Cross-Origin-Resource-Policy: same-origin`) |
| Datenbank-Modul | `inc/core/database.php` `DB_MODULES` + `DB_MODULE_FILES`; Migration `gh_migrate()` mit `PRAGMA user_version` (bei MySQL → Tabelle `schema_versions`); alles `CREATE TABLE IF NOT EXISTS`, nur hinzufügend | `movie` als neues Modul eintragen (`'movie' => ['file'=>'movie','prefix'=>'mv_','migrate'=>'mv_migrate','fk'=>false,…]`). Die `Db`-Klasse übersetzt SQLite→MySQL (AUTOINCREMENT, `INSERT OR IGNORE`, `ON CONFLICT … excluded`, TEXT-Schlüssel → `VARCHAR`, Indexlängen). **Eigene Regel:** Schlüsselspalten kurz halten (`VARCHAR(n)` oder INTEGER), weil MySQL-Schlüssel begrenzt sind |
| Datenquelle serverseitig, nie im Browser | `gamehub_data.php`: `gh_sparql()` mit 4 Versuchen, Wartezeit wächst, `Retry-After` wird beachtet, `$GLOBALS['__gh_nosleep']` für Tests | Muster für den TMDB-Adapter (`mv_tmdb_get`, Backoff mit Jitter, `__mv_nosleep`) |
| HTTP-Client mit SSRF-Schutz | `inc/core/netguard.php`: `net_fetch()` (feste IP, Größen-/Zeitgrenzen, Weiterleitungen neu geprüft, Option `host_ok`), `net_fetch_multi()` (parallel), Test-Attrappe `$GLOBALS['__net_http']` | direkt nutzen; Host fest auf `api.themoviedb.org` bzw. `image.tmdb.org` (`host_ok`), `redirects => 0` |
| Zwischenspeicher | nur Datei-Cache für GamerPower (`DATA_DIR/cache/gamehub_giveaways.json`, 1 h) und Titelbild-Dateien (`gamehub_cover.php`: Server holt Bild einmal, liefert selbst aus, Schalter je Quelle, Platzhalter-SVG aus Farbe + Initialen `gh_cover_svg`) | Bild-Proxy und Platzhalter übernehmen (eigene Umsetzung); **für JSON eine eigene Cache-Tabelle** (TTL, Stale, Bereinigung) – so etwas gibt es noch nicht |
| Merkliste | Tabelle `watch (uid, game)`, `gh_watch_toggle`, `gh_watch_overview` | Muster für Watchlist (aber mit Status/Fortschritt) |
| Datenexport/-löschung | `gh_export_user()` / `gh_delete_user()`; Einhängepunkte in `inc/modules/me.php` (Z. 513, 542) und zweimal in `admin.php` (Z. 666, 730) | `mv_export_user` / `mv_delete_user` an denselben Stellen einhängen |
| Admin-Karte | `inc/admin/gamehub_tab.php` (`GH_ADMIN_TABS`, `GH_ADMIN_ACTIONS`, Rechteprüfung je Aktion, `audit()`), in `admin.php` Z. 25/257/346/2316 und `inc/admin/nav.php` (Gruppe „community“) eingebunden | gleiches Muster `inc/admin/movie_tab.php` |
| Import-Werkzeug/Cron | `tools/gamehub-import.php` (nur CLI), `server/module/67-gamehub.sh` (`ghostnode gamehub status|import|news|an|aus`, `/etc/cron.d/ghostnode-gamehub`, `ghostnode-run`, läuft als Web-Benutzer via `runuser`, Anforderung aus der Zentrale per Setting `gh_import_req`, alle 5 min `pending`) | 1:1 als Muster für `73-movie.sh` und `tools/movie-sync.php` |
| Tests | `tools/tests/gamehub_test.php` (Wegwerf-`DATA_DIR`, Attrappen, startet Mini-PHP-Server), `gamehub_root_test.sh`, Fixtures `tools/tests/fixtures/gamehub/`, MySQL-Lauf über `tools/ci/my.php`; Eintrag in `tools/tests/README.md` und `server_root_test.sh` | gleiche Struktur |
| Registrierung | `inc/core/pages.php` (`PAGE_DEFAULTS`), `sitenav.php` (Gruppe „Apps & Spiele“, `SITENAV_SHORT`), `support.php` (`SUPPORT_PAGES`), `search.php` (Block Spiele), `landing.php` (Karte), `roles.php`/`site.php` (Recht `gamehub.moderate`), `datenschutz.php` (Datenfluss-Zeile), `docs/third-party.md` (Quelle/Lizenz/Stand), `assets/i18n/site.tsv` (Abschnitt „🎮 Game Hub“), `assets/css/gamehub.css`, `theme-warm.css` | je ein Eintrag für GhostMovie |
| Hinweis | Game Hub kennt **bewusst kein 18+-Tor** (Kommentar im Modul). GhostMovie braucht eines → Abschnitt 5 | – |

**Vorsicht Namenskollision:** `gm_*` ist `inc/modules/gnmedia.php` (Formular-/CSRF-Helfer `gm_guard_post`, `gm_csrf`, `gm_rate`, `gm_flash`, `gm_redirect`, `gm_ip_hash`, `gm_can`, `gm_img_*`); die nutzen wir **mit**, eigene Funktionen heißen `mv_*` (im Code geprüft: bisher ungenutzt).

### 1.2 Kalender
- `calendar.php` + `inc/modules/calendar.php` (eigenes DB-Modul `calendar`, Präfix `cal_`, Termine mit `start_at 'YYYY-MM-DD HH:MM'` in Ortszeit, `all_day`-Flag, Serien, Kategorien) und `calendar_ics.php` (`ics_escape`, `ics_fold`, `ics_vevent`, ICS-Export/Import, Abo-Feeds, `cal_feed_token`).
- **Wiederverwenden:** nur die ICS-Hilfsfunktionen (`ics_escape`, `ics_fold`) und die Idee der Token-URLs. **Nicht** in die Webseiten-Kalender-Tabellen schreiben (Release-Daten sind fremde, ablaufende TMDB-Daten; der Kalender kennt keinen Ablauf). Die Feed-Tokens des Kalenders liegen im Klartext in den Einstellungen und gelten global – für GhostMovie brauchen wir **je Konto widerrufbare Tokens, nur als Hash gespeichert** (Abschnitt 2.4).
- Das Monatsraster/Listen-Layout in `calendar.php`/`calendar.css` dient als Vorlage für die Darstellung, wird aber nicht geteilt (anderes Datenmodell).
- Option für P2: eine zusätzliche Ebene „Releases meiner Watchlist“ in `cal_items()` (Parameter `$layers`), rein lesend.

### 1.3 Anmeldung, Rechte, 18+
- `inc/core/auth.php`: `current_user()`, `auth_require_setup()`, `can($perm)`, `require_permission()`; `inc/core/roles.php` + `site.php` (`PERMISSIONS`-Tabelle, `ROLE_PERM_TITLES`; Besitzerin-only-Rechte in `ROLE_OWNER_GRANT_PERMS`, Rolle „Verified 18+“ gibt nie NSFW-Rechte: `ROLE_NSFW_PERMS`).
- **Neue Rechte** (in `PERMISSIONS` + `ROLE_PERM_TITLES`, Gruppe „Community“): `movie.manage` (Admin-Karte, Cache, Klassifizierung, Sync), `movie.moderate` (P2: Rezensionen). Kein Recht für die normale Nutzung (Konto genügt).
- **18+-Tor:** die eine 18+-Prüfung der Webseite ist `botsso_verified18($u)` (`inc/modules/botsso.php`, prüft Nexus-Konto, nicht gebannt, `nx_nsfw_allowed`: NSFW-Schalter, Ein-Klick-Privat, **Not-Aus** `nx_panic_on()` = Setting `discord_nsfw_off`). `dr_deny_reason($u, $sync)` in `inc/modules/darkroom.php` kombiniert sie mit Wartung, Bann, Ablauf, Vorschau („Ansicht als Rolle“) und – bei Sperre „hart“ – dem Recht `darkroom.access`; sie ist **darkroom-spezifisch**. GhostMovie bekommt später eine **eigene Funktion `mv_adult_deny_reason()` nach demselben Muster** (fail closed, Gründe als Schlüssel), die `botsso_verified18` wiederverwendet, aber **nicht** das Darkroom-Recht (Abschnitt 5).
- Verified 18+ manuell vergibt nur die Besitzerin (CLAUDE.md) – GhostMovie ändert daran nichts und gibt keinerlei Altersfreigabe selbst.
- „Ansicht als Rolle“ (`$u['preview']`) zählt nie als freigegeben (Muster `dr_deny_reason` → `'vorschau'`).

### 1.4 Community-Hub, Profile, Suche
- `me.php`/`u.php` + `inc/modules/me.php` (Datenschutz-Center: Export/Löschung mit Einhängepunkten je Modul), `hub.php`/`community.php`-Module, `gm_report()` + `gm_reports_open()` (Meldungen, gemeinsame Tabelle `gm_reports`) und Moderations-Warteschlangen. → Rezensionen/Listen (P2) hängen sich an `gm_report` und die Profile an, statt eigene Meldewege zu bauen. Öffentliche Watchlist-Karte im Profil nur auf ausdrückliche Freigabe (P2).
- `search.php`: globale Suche – Block „🎬 Filme & Serien“ (lokale `media`-Treffer, nie ein TMDB-Abruf pro globaler Suchanfrage).

### 1.5 i18n, Design
- UI-Texte Deutsch; `assets/i18n/site.tsv` → `php tools/i18n-build.php` (Menü/Seitentitel/Hilfe); Seiteninhalte wie beim Game Hub direkt im PHP (deutsch). Neue Schlüssel in einem Abschnitt „🎬 GhostMovie“ der TSV, keine Doppelten (Build prüft).
- `assets/css/hig.css` (global), `masonry.css` + `assets/js/masonry.js` (4-Spalten-Raster, Karten `sz-s|m|l|xl`), eigene `assets/css/ghostmovie.css` (Poster-Karten, Kalenderraster, Badges), Warm-Theme: nach CSS-Änderung `php tools/build-theme-warm.php`; Kontrast ≥ 4.5:1 in beiden Themes (`tools/tests/contrast_sweep.js`, `a11y_test.php` laufen lassen). Layout-Regel: Inhaltsseite zentriert mit Seitenrändern (Rahmen max. 1600 px).
- Poster haben **feste Seitenverhältnisse** (2:3) und `loading="lazy"` + `alt`; Platzhalter statt Lücke; keine generierten Cover.

### 1.6 Migrationen/Datenbank
- Module legen Tabellen **beim ersten `db_get('<modul>')`** an (Migrationsfunktion in `DB_MODULES`), additiv, versioniert über `PRAGMA user_version`. Es gibt keine zentrale, nummerierte Migrationsliste für Module (die Webseiten-DB `site` hat `site_migrate`). → `mv_migrate()` in `inc/modules/ghostmovie.php`, Version 1; spätere Versionen nur `ALTER TABLE … ADD COLUMN` mit `db_columns()`-Prüfung (wie `gh_migrate_v3`).
- `tools/db.php` (check/optimize/export-sqlite/transfer) und `tools/tests/dbexport_test.php` iterieren **dynamisch** über `DB_MODULES` → das neue Modul wird automatisch gesichert und exportiert (Test zählt `count(DB_MODULES)`, braucht keine Anpassung; laufen lassen).
- Backup: `ghostnode-backup` sichert die DB (MariaDB-Dump bzw. `data/`) – GhostMovie-Daten sind dabei, `/etc/ghostnode/tmdb.env` ebenfalls (liegt in `/etc/ghostnode`, wie alle anderen Zugangsdaten).

### 1.7 Secrets, Root-Skript
- Muster **Datei in `/etc/ghostnode/<dienst>.env`** mit strenger Leseprüfung im PHP: `dr_conf()` in `darkroom.php` (nur reguläre Datei, kein Symlink, Rechte `& 0007` → ungültig, Format `NAME='wert'`, fail closed) – Vorbild für `mv_conf()`. Ähnlich Instagram (`/etc/ghostnode/instagram.env`, `47-instagram.sh`).
- Muster **unsichtbare Eingabe**: `read -rs` (z. B. `72-matrixbruecke.sh`, `56-waechter.sh` `wa_ask_secret`: nur stdin, nie argv), `ghostnode bungie` (verdeckt, `54-uikatalog.sh` `geheim=True`), Notzugang `45-zugang.sh` (zeigt Zugänge nur im Terminal/SSH-Schlüssel-Sitzung).
- Neues Root-Modul: `server/module/73-movie.sh` (Nummer frei; Block `# >>> gn-movie … # <<< gn-movie`), Einbindung in `server/ghostnode-root.sh` an drei Stellen wie `gamehub`: Ladezeile (`gn_modul_ok 73-movie.sh && . …`, vgl. Z. 719), Befehlsverteilung (vgl. Z. 952, nur wenn Rolle `web`), Hilfetext + Bash-Completion + Befehlsliste (vgl. Z. 326, 368, 513–515, 590) und `ghostnode update` (`mv_auto`, vgl. Z. 800); außerdem `server/module/54-uikatalog.sh` (UI-Katalog), `tools/tests/golden/help.txt` + `completion.txt` (Golden-Dateien neu erzeugen), `server/ARCHITEKTUR-ladecode.txt` (Ladecode-Übersicht) und `server/ROOTSERVER.md`.

### 1.8 Datenschutzseite
- `datenschutz.php`: Tabelle „Datenflüsse“ als PHP-Array mit je 5 Spalten `[Funktion, Daten, Empfänger/Ort, freiwillig?, Speicherdauer & Schutz]` (Game-Hub-Zeile Z. 44 als Muster), zusätzlich englischer Block (Z. ~303) und Quellenliste. Eigene Abschnitte in der Zentrale (Reiter Rechtstexte, `legal.php`). Formulierungsvorschlag für GhostMovie: Abschnitt 4.5.

### 1.9 Bewusst nicht vorhanden / Lücken
- **Kein Zwischenspeicher für JSON mit TTL/Stale** → neu (Tabelle `cache`).
- **Kein TMDB-/Film-Code** irgendwo im Repo (Suche nach „tmdb“: kein Treffer).
- **Keine Pro-Konto-Feed-Tokens** → neu.
- **Kein Konzept „Region/Sprache je Konto“** → `user_prefs` neu.
- Roadmap/Changelog: Einträge zu GhostMovie erst mit dem Release (`Roadmap.php`/`changelog.php`), bis dahin lokal bzw. im Zweig `backup/ghostmovie`.

---

## 2. Konkreter Plan

### 2.1 Dateien

**Neu**
| Datei | Inhalt |
|---|---|
| `ghostmovie.php` | Öffentliche Seite + Router: `?v=start|anime|filme|serien|kalender|streaming|bibliothek|suche|titel`; `?t=film|serie&id=N` Detail; `?img=<größe>/<datei>` Bild-Proxy; `?ics=<token>` privater Feed; POST-Aktionen (Watchlist, Fortschritt, Einstellungen) mit `gm_guard_post()`/CSRF |
| `inc/modules/ghostmovie.php` | Konstanten (`MV_UA`, Limits), `mv_db()`, `mv_migrate()`, Klassifizierung, Filter/Suche lokal, Bibliothek (Watchlist/Fortschritt/Prefs), Export/Löschung, Rate-Limits, `mv_pause_reason()` |
| `inc/modules/ghostmovie_tmdb.php` | Konfiguration (`mv_conf`), Endpunkt-Erlaubnisliste, `mv_tmdb_get()`, Cache-Schicht, Backoff/Stale, DTO-Normalisierer, Bild-URL-Auflösung |
| `inc/modules/ghostmovie_cal.php` | `release_events` schreiben/lesen, Datumslogik, Dubletten, Verschiebungen, ICS-Erzeugung |
| `inc/modules/ghostmovie_view.php` | HTML-Bausteine (Karte, Detail-Tabs, Streaming-Block, Kalenderraster, Attribution) – alles per `e()` escaped |
| `inc/modules/ghostmovie_img.php` | Bild-Proxy/Cache auf Platte, Platzhalter-SVG, Bereinigung |
| `inc/admin/movie_tab.php` | Admin-Karte „🎬 GhostMovie“ |
| `tools/movie-sync.php` | CLI: `status|check|trending|calendar|providers|details|purge|pending|request` (nur `PHP_SAPI === 'cli'`) |
| `server/module/73-movie.sh` | `ghostnode movie [status|zugang|test|sync|aufraeumen|an|aus]`, Cron `/etc/cron.d/ghostnode-movie`, Logrotate |
| `assets/css/ghostmovie.css`, `assets/js/ghostmovie.js` | Darstellung; JS ohne Inline-Skripte (CSP) |
| `tools/tests/movie_test.php`, `movie_root_test.sh`, `tools/tests/fixtures/movie/*.json` | Tests (Abschnitt 2.9) |
| `docs/ghostmovie-plan.md` | dieses Dokument |

**Geändert (nur Einträge, keine Umbauten)**
`inc/core/database.php` (Modul `movie`), `inc/core/pages.php`, `inc/core/sitenav.php`, `inc/core/support.php`, `inc/core/site.php` + `inc/core/roles.php` (Rechte), `admin.php` (Tab, Aktionen, 2× Nutzer-Löschung), `inc/admin/nav.php`, `inc/modules/me.php` (Export/Löschung), `search.php`, `inc/modules/landing.php`, `datenschutz.php`, `docs/third-party.md`, `assets/i18n/site.tsv`, `server/ghostnode-root.sh` + `server/module/54-uikatalog.sh` + Golden-Dateien + `server/ARCHITEKTUR-ladecode.txt` + `server/ROOTSERVER.md`, `tools/tests/README.md`, `tools/tests/server_root_test.sh`, `CLAUDE.md` (Namenseintrag „GhostMovie = Film-/Serien-/Anime-Portal“ in der Namensliste, Besitzerin bestätigt).

### 2.2 URL/Routing
`ghostmovie.php` (passt zu `gamehub.php`, `furhub.php`; `movie.php` wäre zu allgemein). Sprechende, aber einfache Parameter, kein Rewrite nötig:
- `ghostmovie.php` Start · `?v=anime|filme|serien` · `?v=kalender&ansicht=heute|woche|monat|jahr|liste&m=2026-12&typ=alle|anime|film|serie&genre=…&land=…&anbieter=…&rtyp=…&nur=watchlist`
- `?v=streaming&anbieter=8&region=DE` · `?v=bibliothek` · `?q=suchtext&typ=…`
- `?t=film&id=353486` / `?t=serie&id=82684` – **Medienart steht immer in der URL** (`film`→`movie`, `serie`→`tv`); fehlt sie oder passt sie nicht, 404. Nie nur eine ID.
- Alte/kurze Adressen später per 301 (`/movie` nicht vorgesehen).
- Nginx/Apache: keine Änderung (normale `.php`-Seite).

### 2.3 Tabellen (portabel SQLite/MySQL; Präfix `mv_` nur bei MySQL)

Schlüssel: Zeiten als Unix-Sekunden (INTEGER), ganztägige Termine als Text `YYYY-MM-DD`. Alle Tabellen `CREATE TABLE IF NOT EXISTS`, Indizes `CREATE INDEX IF NOT EXISTS`. Bewusste Abweichung vom Konzept-Entwurf (§11): **keine lokalen Tabellen für Staffeln/Episoden/Übersetzungen/Firmen** in P1 – diese Daten kommen aus dem JSON-Cache (weniger gespeicherte TMDB-Inhalte, einfacher Ablauf nach 6 Monaten).

1. **`media`** – schlanker Index für Listen, Suche, Kalender, Klassifizierung
   `id INTEGER PRIMARY KEY AUTOINCREMENT, mtype VARCHAR(5) NOT NULL ('movie'|'tv'), tmdb_id INTEGER NOT NULL, title TEXT, title_orig TEXT, norm TEXT (normalisiert wie `gh_norm`), year INTEGER, poster VARCHAR(64), backdrop VARCHAR(64), popularity REAL, vote REAL, votes INTEGER, lang_orig VARCHAR(8), genres TEXT (Komma-IDs), countries TEXT (Komma-ISO), tmdb_adult INTEGER DEFAULT 0, cls VARCHAR(12) DEFAULT '' ('anime'|''), cls_src VARCHAR(8) DEFAULT 'auto' ('auto'|'manual'), status VARCHAR(24), first_date VARCHAR(10), fetched INTEGER, seen INTEGER`
   `UNIQUE (mtype, tmdb_id)`; Indizes `(cls, first_date)`, `(mtype, first_date)`, `(norm)` (Präfix 191 bei MySQL automatisch), `(fetched)`, `(popularity)`.
2. **`class_override`** – manuelle Korrekturen der Anime-Einstufung (eigene Daten, kein Ablauf): `mtype, tmdb_id, cls, by_uid, created`, `PRIMARY KEY (mtype, tmdb_id)`.
3. **`cache`** – Antwort-Cache der API (nur **verschlankte DTO-JSONs**, nicht die Rohantwort)
   `k VARCHAR(64) PRIMARY KEY` (sha256 aus Pfad + sortierten Parametern + Sprache + Region + Scope), `kind VARCHAR(24)`, `scope VARCHAR(5) DEFAULT 'sfw'`, `body TEXT` (→ MEDIUMTEXT), `fetched INTEGER, expires INTEGER, hits INTEGER DEFAULT 0, size INTEGER`; Indizes `(expires)`, `(kind, fetched)`.
   Suchbegriffe stehen im Schlüssel nur als Hash, **nicht** im Klartext; `kind='search'` wird nach 24 h gelöscht (keine Suchhistorie).
4. **`release_events`**
   `id INTEGER PRIMARY KEY AUTOINCREMENT, mtype VARCHAR(5), tmdb_id INTEGER, season INTEGER DEFAULT 0, episode INTEGER DEFAULT 0, rtype VARCHAR(16)` (`premiere|limited|theatrical|digital|physical|tv|series_start|season_start|episode`)`, region VARCHAR(2) DEFAULT ''` (`''` = Herkunfts-/Erstausstrahlung ohne Region)`, rdate VARCHAR(10)` (lokales Datum wie von der Quelle)`, at_utc INTEGER NULL, all_day INTEGER DEFAULT 1, tz VARCHAR(40) DEFAULT '', status VARCHAR(12) DEFAULT 'announced'` (`announced|confirmed|moved|unknown`)`, prev_date VARCHAR(10) DEFAULT '', changed INTEGER DEFAULT 0, source VARCHAR(12) DEFAULT 'tmdb', note VARCHAR(40) DEFAULT '' (z. B. Altersfreigabe), fetched INTEGER`
   `UNIQUE (mtype, tmdb_id, season, episode, rtype, region)` (je Typ/Region wird das **früheste** Datum gespeichert, weitere werden ignoriert); Indizes `(rdate, region)`, `(mtype, tmdb_id)`, `(rtype, rdate)`.
5. **`providers`** – Anbieterliste: `provider_id INTEGER, region VARCHAR(2), name TEXT, logo VARCHAR(64), priority INTEGER, fetched INTEGER`, `PRIMARY KEY (provider_id, region)`.
6. **`availability`** – nur für Titel auf einer Watchlist oder zuletzt angesehen: `mtype, tmdb_id, region VARCHAR(2), ptype VARCHAR(10)` (`flatrate|free|ads|rent|buy`)`, provider_id INTEGER, priority INTEGER, first_seen INTEGER, fetched INTEGER`, `PRIMARY KEY (mtype, tmdb_id, region, ptype, provider_id)`; Index `(provider_id, region, ptype)`. `first_seen` bleibt beim Auffrischen erhalten → „erstmals beobachtet am …“ (kein erfundener Starttermin).
7. **`sync_jobs`**: `id INTEGER PRIMARY KEY AUTOINCREMENT, kind VARCHAR(16), status VARCHAR(10), started, finished, n_req, n_items, n_429, note TEXT`; Index `(kind, started)`. **`api_stats`**: `hour INTEGER PRIMARY KEY` (Stunden-Zähler), `req, ok, err, r429, cache_hits`.
8. **`watchlist`**: `uid INTEGER, mtype VARCHAR(5), tmdb_id INTEGER, status VARCHAR(10) DEFAULT 'planned'` (`planned|watching|done|paused|dropped`)`, favorite INTEGER DEFAULT 0, rating INTEGER NULL (1–10, privat), added INTEGER, updated INTEGER`, `PRIMARY KEY (uid, mtype, tmdb_id)`; Indizes `(uid, status)`, `(mtype, tmdb_id)`. **Keine Titel/Poster-Kopie** – Anzeige holt aus `media`/Cache; fehlt ein Eintrag bei TMDB → „nicht mehr verfügbar“.
9. **`progress`**: `uid, tmdb_id (nur tv), season INTEGER, episode INTEGER, seen INTEGER`, `PRIMARY KEY (uid, tmdb_id, season, episode)`; Obergrenze je Konto (z. B. 20 000 Zeilen).
10. **`user_prefs`**: `uid INTEGER PRIMARY KEY, lang VARCHAR(8) DEFAULT 'de-DE', region VARCHAR(2) DEFAULT 'DE', providers TEXT DEFAULT '' (Komma-IDs), updated INTEGER`. **Kein `adult_optin` in P1** (Spalte kommt additiv erst mit P3).
11. **`feed_tokens`**: `id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER, kind VARCHAR(4)` (`ics|rss`)`, hash VARCHAR(64) UNIQUE` (SHA-256 des Tokens; Token wird nur **einmal** angezeigt)`, label VARCHAR(40), created, last_used, revoked INTEGER DEFAULT 0`; Index `(uid)`.
12. P2 (nicht in P1 anlegen): `lists`/`list_items`, `reviews`, `notify_subs`, `media_external` (TVmaze/AniList/Jikan-IDs), `moderation_reports` (stattdessen `gm_report`).

Aufbewahrung: `media`, `release_events`, `availability`, `providers`, `cache` = TMDB-Inhalt → **Löschlauf nach höchstens 150 Tagen seit `fetched`** (Reserve gegen die 6-Monats-Grenze); Watchlist/Fortschritt/Prefs/Tokens = Nutzerdaten, nur auf Löschung des Kontos bzw. durch die Person.

### 2.4 TMDB-Adapter (`ghostmovie_tmdb.php`) – nur lesend

- **Basis** `https://api.themoviedb.org/3`, Header `Authorization: Bearer <Read Access Token>`, `Accept: application/json`; User-Agent `GhostNodeMovie/1.0 (https://ghostnode-labs.dev)` (ohne E-Mail; die Bedingungen verbieten „cloaking“ der Identität → ehrlicher UA, aber keine private Adresse).
- **Nur GET** (kein POST/DELETE – schreibende TMDB-Endpunkte (Bewertungen, Listen, Sitzungen) sind verboten; die Funktion hat kein Methoden-Argument).
- **Erlaubnisliste statt freier Pfade:** `mv_tmdb_get(string $route, array $ids, array $params)`; `$route` ist ein Schlüssel aus einer festen Tabelle (z. B. `'movie.detail' => '/movie/{id}'`), `{id}`/`{season}` nur als `int` > 0, Parameter nur aus je Route erlaubter Namenliste mit Typ-/Wertprüfung (`language` `^[a-z]{2}-[A-Z]{2}$`, `region` `^[A-Z]{2}$`, `page` 1–500, `append_to_response` aus fester Liste, Datumsformat). Damit ist SSRF/Pfad-Einschleusung ausgeschlossen; Host-Prüfung zusätzlich über `host_ok` in `net_fetch`.
- **P1-Routen:** `configuration`, `genre.movie`, `genre.tv`, `search.multi|movie|tv`, `discover.movie|tv`, `trending.all.day|week`, `movie.detail`, `tv.detail`, `tv.season`, `movie.upcoming`, `movie.now_playing`, `tv.on_the_air`, `tv.airing_today`, `watch.providers.movie|tv|regions`. P2: `person.*`, `company.*`, `tv.episode`, `collection`.
- **Medien-IDs nie vermischen:** alle Funktionen verlangen `$mtype ∈ {movie, tv}`; Cache-Schlüssel, Tabellen und URLs tragen sie; Testfall `353486` (movie) ≠ `82684` (tv).
- **Antworten verschlanken (DTO):** `mv_dto_movie()`, `mv_dto_tv()`, `mv_dto_season()`, `mv_dto_providers()` bilden feste Arrays, fehlende Felder `null` („keine Angabe“, nie erraten – keine Synchronsprecher-Ableitung), Bildpfade nur wenn `^/[A-Za-z0-9_-]{8,48}\.(jpg|png)$` passt (SVG-Logos in P1 nicht verwendet), Cast/Crew/Bilder/Videos/Empfehlungen auf Obergrenzen (z. B. 30 Personen, 12 Bilder, 6 Videos, 20 Empfehlungen), Text als reiner Text (HTML wird beim Ausgeben escaped, nie `raw`).
- **`append_to_response`:** Film `credits,images,videos,release_dates,watch/providers,recommendations,external_ids,keywords`; Serie `aggregate_credits,images,videos,content_ratings,watch/providers,recommendations,external_ids,keywords`; Staffeln/Episoden separat und bei Bedarf. Die Obergrenze angehängter Antworten je Anfrage ist **unsicher** (die Referenz nennt 20 – vor dem Bauen gegen die aktuelle Referenz prüfen).
- **Sprache:** `language=de-DE`, `include_image_language=de,en,null`. Ist `overview` leer, **eine** zusätzliche Anfrage `en-US` (gecacht) und Kennzeichnung „Beschreibung nur auf Englisch“.
- **`include_adult=false`** wird **immer** gesetzt (Funktion hängt es an alle Such-/Discover-Routen selbst an; ein Test prüft jede erzeugte URL). Zusätzlich lokaler Filter (Abschnitt 5).
- **Zeitüberschreitung/Größe:** Timeout 10 s (Verbindung 5 s), Antwort höchstens 4 MB, keine Weiterleitungen.
- **Cache-Schicht `mv_cached($kind, $route, $ids, $params, $ttl)`**
  1. Treffer und frisch → zurück (`hits++`).
  2. sonst Sperrdatei je Schlüssel (`flock` in `DATA_DIR/cache/movie/lock-<k>`) → gleiche Anfragen werden **zusammengefasst** (zweiter Prozess wartet kurz, liest dann den frischen Treffer).
  3. Abruf; bei Erfolg DTO speichern.
  4. bei 429/5xx/Timeout/ungültigem JSON: **veraltete Daten bis `stale_max` liefern und sichtbar kennzeichnen** („Stand …, TMDB gerade nicht erreichbar“), sonst saubere Fehlerseite/leere Ergebnisse (Hauptfunktionen brechen nie wegen eines Teilfehlers).
  5. **429:** `Retry-After` lesen (Standard 30 s), Setting `movie_backoff_until` setzen (Webanfragen holen dann nichts Neues, nur Cache); in CLI-Läufen Wartezeit mit Jitter (30 s, 60 s, 120 s … max. 15 min, höchstens 4 Versuche); im Web **nie schlafen**.
  6. Eigene Drossel: höchstens ~10 Anfragen/s insgesamt, ≤ 4 parallel (`net_fetch_multi`). TMDB nennt keine feste Quote („in the 40 requests per second range“, kann sich ändern, Stand 2026-12-18) – wir bleiben weit darunter.
- **TTL-Vorschläge** (alle ≤ 6 Monate; Stale-Reserve in Klammern):
  | Art | TTL | Stale bis |
  |---|---|---|
  | `configuration` | 7 Tage | 30 Tage |
  | Genre-Listen | 30 Tage | 90 Tage |
  | Anbieter-Listen (je Region), Regionen | 7 Tage | 30 Tage |
  | Suche (`search.*`) | 1 Stunde (im Klartext nie gespeichert, 24 h Löschung) | 0 (kein Stale) |
  | Trends | 3 Stunden | 2 Tage |
  | Discover/Upcoming/on_the_air (Kalender-Quellen) | 6 Stunden | 3 Tage |
  | Film-/Seriendetails (inkl. Streaming-Anhang) | 12 Stunden (laufende Serie) / 24 Stunden (sonst) | 14 Tage |
  | Staffeln | 12 Stunden (laufend) / 7 Tage (abgeschlossen) | 30 Tage |
  | Personen (P2) | 7 Tage | 30 Tage |
  | harte Obergrenze für alles | – | **150 Tage** (Löschlauf) |
- **Konfiguration lesen:** `mv_conf()` nach dem Muster von `dr_conf()`: Datei `/etc/ghostnode/tmdb.env` (Test: Umgebungsvariable `GN_TMDB_CONF`, nur von root/Test gesetzt), regulär, kein Symlink, `fileperms & 0007 == 0` sonst `null` (fail closed), Zeilenformat `TMDB_READ_TOKEN='…'`, Token-Format `^[A-Za-z0-9._-]{40,2000}$`. Ohne Konfiguration zeigt die Seite „Datenquelle nicht eingerichtet“ (nur Cache/leer) – keine Fehlermeldung mit Pfadangaben.
- **Der Token** erscheint nie in HTML/JS, Logs (`error_log` bekommt nur Statuscodes), Audit, `argv`, Fehlertexten; `net_fetch` gibt Kopfzeilen nie zurück. Test: Suche nach dem Test-Token in allen Ausgaben, Protokollen und der DB.

### 2.5 Anime-Klassifizierung
Anime ist **Oberflächen-Kategorie**, intern bleibt `mtype` = `movie`/`tv` (Konzept §3).
1. Manuelle Korrektur (`class_override`) gewinnt immer.
2. Automatisch `cls='anime'` wenn Genre „Animation“ (TMDB-Genre-ID 16) **und** Originalsprache `ja`.
3. Hinweis-Signale (zählen nur zusätzlich, nie allein): Herkunftsland JP (Serie: `origin_country`, Film: `production_countries`), Schlagwort „anime“ (TMDB-Keyword-ID **unsicher** – beim Bauen über `/search/keyword` ermitteln und als Konstante festhalten).
4. Nicht Anime: Zeichentrick ohne `ja`, japanische Realverfilmung (kein Genre 16).
5. Anzeige: Reiter **Anime** zeigt nur `cls='anime'`; **Filme** = `movie` ohne Anime, **Serien** = `tv` ohne Anime; **Alle** zeigt jeden Titel genau einmal mit Badge. (Exklusiv-Regel = Vorschlag, siehe Frage 3.)
6. Edge-Fixtures: 82684 (tv, ja, Animation) → Anime; 353486 (movie, en, Abenteuer) → Film; „Animation + en“ → Film/Serie; „ja, Genre Drama“ → Serie.
7. Isekai/Subgenres: **kein TMDB-Genre**, nur über Keywords (P2, unsicher); AniList-Tags später (P2).

### 2.6 Streaming-Finder
- Quelle: `watch/providers` (im Detail-Anhang) – Region aus Konto-Einstellung, sonst `DE`; Regionsliste aus `watch/providers/regions` (7 Tage Cache).
- Anzeige gruppiert **Abo (flatrate) · Gratis (free) · Mit Werbung (ads) · Leihen (rent) · Kaufen (buy)**, je Anbieter Logo (über Bild-Proxy), Name, in TMDB-Reihenfolge (`display_priority`); **keine Preise, keine Direktlinks, keine Verfügbarkeitszeiträume**. Der TMDB-Link (`link`) führt auf die TMDB/JustWatch-Seite und ist als „externer Link (TMDB/JustWatch)“ beschriftet (Klick-Ziel nur `https://www.themoviedb.org/…`, per Allowlist geprüft).
- Fuß: „Stand: <fetched>“, „Streaming-Daten: JustWatch (über TMDB)“ mit sichtbarer Nennung, „Verfügbarkeit ist regional und zeitabhängig, keine Wiedergabegarantie“.
- Anbieter-Seite `?v=streaming&anbieter=ID`: `discover/movie|tv` mit `with_watch_providers`, `watch_region`, `with_watch_monetization_types=flatrate` – „Was läuft bei Anbieter X?“. Persönliche Abos (`user_prefs.providers`) filtern Listen und Kalender („nur meine Anbieter“).
- „Erstmals beobachtet“: Vergleich der gespeicherten `availability` mit der neuen Antwort → Badge „neu bei <Anbieter> seit <Datum> (beobachtet)“, **nie** als Startdatum ausgegeben.
- JustWatch-Kennzeichnung: TMDB verlangt nach meinem Kenntnisstand die Nennung von JustWatch als Quelle der Anbieterdaten – **unsicher** (Seite der Referenz nur teilweise lesbar; vor Release prüfen und Wortlaut/Logo übernehmen).

### 2.7 Release-Kalender
- **Quellen (nur TMDB in P1):**
  - Filme: `discover/movie` mit `region=DE`, `primary_release_date.gte/lte` (Fenster −14 … +180 Tage), `with_release_type` in Gruppen (`2|3` Kino, `4` digital, `5` physisch, `6` TV), je Gruppe bis 10 Seiten; neue/geänderte Titel bekommen anschließend `release_dates` (Detail-Anhang, alle Regionen) → Zeilen je Region/Typ.
  - Serien: `tv/on_the_air`, `tv/airing_today`, plus `discover/tv` mit `air_date.gte/lte`; für **Serien auf Watchlists** zusätzlich `tv.season` der laufenden Staffel → Episodentermine (`next_episode_to_air`, `last_episode_to_air` nur als Hinweis).
  - Zeitplan: stündlich Trends/Upcoming, täglich 04:20 Kalenderfenster, Details der Watchlist-Titel täglich, Anbieterlisten wöchentlich, Bereinigung täglich 05:10.
- **Datum/Zeit:** TMDB liefert Filmtermine als ISO-Zeitstempel mit Mitternacht (`…T00:00:00.000Z`) und Serientermine nur als Datum – das ist **kein echter Zeitpunkt**. Regel: `all_day = 1`, `rdate` = Datumsteil, `at_utc = NULL`; **keine** künstliche 00:00-Uhrzeit anzeigen. `at_utc`/`tz` nur, wenn eine Quelle ausdrücklich eine Uhrzeit **und** Zeitzone liefert (voraussichtlich erst P2: TVmaze/AniList). Countdown: bei ganztägigen Terminen „in N Tagen“, mit Uhrzeit sekundengenau (P2).
- **Release-Typen** (TMDB `type`): 1 Premiere, 2 Kino (begrenzt), 3 Kino, 4 Digital, 5 Physisch (Disc), 6 TV → Anzeige „Premiere / Kino (begrenzt) / Kino / Digital / Disc / TV“. **Ein digitaler Release ist kein Abo-Start** – Hinweiszeile in der Legende.
- **Japan vs. Deutschland:** Serien-`first_air_date`/Episoden ohne Region → Zeile „Erstausstrahlung (Herkunftsland JP)“; deutsche Streaming-Starts erscheinen **nur**, wenn eine Quelle sie belegt (P2) oder als „erstmals beobachtet“-Marker getrennt (Abschnitt 2.6). Beide nie in einer Zeile vermischen.
- **Dubletten:** je `(mtype, tmdb_id, season, episode, rtype)` eine Zeile mit Regions-Plaketten (DE, US …); verschiedene Typen am selben Tag bleiben getrennte Zeilen; Anime erscheint einmal.
- **Status:** `announced` (Standard), `confirmed` (Film `status = Released` bzw. Serie `air_date` in der Vergangenheit), `moved` (neues Datum ≠ gespeichertes, `prev_date` bleibt sichtbar „verschoben von …“), `unknown` (Datum fehlt/`Rumored`/`Planned` ohne Termin → erscheint nur in „Ohne Termin“-Liste, nie im Raster). Abweichende Quellen (P2): je Quelle eine Zeile, Anzeige mit Quellenplakette.
- **Filter:** Haupt: Alle/Anime/Filme/Serien; Unter: Genre (TMDB-Genres), Land (`region`), Anbieter (nur wo `availability` bekannt), Release-Typ, „nur Watchlist“. **Ansichten:** Heute, Tag, Woche, Monat (Raster + Liste), Jahr (Monatsübersicht mit Zähler), „Kommende Releases“ (Liste). Serverseitig gerendert, ohne Pflicht-JavaScript; Tastaturbedienung, `aria-current`, Fokus sichtbar.
- **ICS/RSS:** `ghostmovie.php?ics=<token>` (nur eigene Watchlist-Releases, SFW, ganztägig als `VALUE=DATE`, UID stabil `mv-<mtype>-<id>-<s>-<e>-<rtype>-<region>@domain`, Zeilenumbruch/Escaping über `ics_escape`/`ics_fold`); öffentlicher Feed „Neu im Kino/Streaming“ nur SFW und ohne Personenbezug. RSS in P2. **CalDAV über GhostCloud: P2, unsicher** (hängt an der Nextcloud-Einrichtung).

### 2.8 Watchlist, Fortschritt, Bibliothek (GhostID = Webseiten-Konto)
- Gäste: Suche, Details, Kalender, Streaming (SFW). Konten: Watchlist (`planned|watching|done|paused|dropped`), Favoriten, private Bewertung, Episodenfortschritt (Serien; Haken je Episode oder „bis hierher gesehen“), Region/Sprache/Anbieter-Einstellungen, private Feed-Tokens (anlegen, einmal anzeigen, widerrufen).
- Alle Schreibaktionen: POST + `gm_guard_post()` (CSRF, Same-Origin), `gm_rate('mv-…', $uid, N)`, objektbezogen (`WHERE uid = ?` aus der Sitzung, nie aus der Anfrage), Obergrenzen (z. B. 5 000 Watchlist-Einträge).
- Listen sind in P1 **nur privat**; Teilen/öffentliche Listen/Profil-Karte in P2 (ausdrückliche Freigabe je Liste).
- Export (`mv_export_user` in `me.php`) und Löschung (`mv_delete_user` in `me.php` und 2× `admin.php`) wie beim Game Hub. Keine Suchhistorie, keine Seitenaufrufe je Konto gespeichert.
- Keine Verknüpfung mit externen Konten (Trakt, MAL, AniList-Login) ohne ausdrückliche Zustimmung → P2/optional.

### 2.9 Attribution, Disclaimer, Bilder
- **Fußzeile jeder GhostMovie-Seite + Seite „Quellen“ (`?v=quellen`):** TMDB-Logo (offizielle Datei, **kleiner/weniger auffällig als das GhostNode-Branding**, mit Link), Disclaimer (deutscher Text + englischer Originalwortlaut) und JustWatch-Nennung bei Streaming-Blöcken. Wortlaut der Quelle (FAQ, 2026-12-18): „This product uses the TMDB API but is not endorsed or certified by TMDB.“ – die Nutzungsbedingungen enden mit „… but is not endorsed, certified, or otherwise approved by TMDB.“ → **zwei leicht abweichende Fassungen, offizielle Fassung vor Release prüfen**. Vorschlag Deutsch: „Dieses Produkt nutzt die TMDB-API, wird aber von TMDB weder unterstützt noch zertifiziert.“
- Logo-Datei: von der offiziellen TMDB-Brand-Seite beziehen und in `assets/img/` ablegen; Lizenz/Quelle in `docs/third-party.md` – **Weitergabe/Einbettung der Logo-Datei: unsicher** (Frage 11).
- **Bilder:** `ghostmovie.php?img=<größe>/<datei>`: Größenliste fest (`w92,w154,w185,w342,w500,w780`, Hintergrund `w780|w1280`), Dateiname `^[A-Za-z0-9_-]{8,48}\.(jpg|png)$`, Server holt von `https://image.tmdb.org/t/p/<größe>/<datei>` (fester Host, `host_ok`), nur `image/jpeg|image/png`, ≤ 2 MB, Ablage `DATA_DIR/cache/movie/img/<größe>/<datei>` (Ordner per `.htaccess` gesperrt, Dateien nicht direkt abrufbar), Auslieferung mit CSP `sandbox`, `nosniff`, CORP `same-origin`, `Cache-Control: public, max-age=604800`; Rate-Limit je IP-Hash (`gm_ip_hash`) und Tageslimit insgesamt; Bereinigung nach 150 Tagen und bei Überschreiten einer Größenobergrenze (Einstellung, z. B. 2 GB, älteste zuerst); Fehlbild → Platzhalter-SVG (kein Fehler im Layout). **Zulässigkeit des dauerhaften Bild-Cachings bei TMDB ist nicht ausdrücklich geregelt** (Bedingungen: „kein Cache > 6 Monate“, Bild-Doku schweigt) → deshalb 150-Tage-Grenze + Frage 4/2; Schalter in der Admin-Karte `Bilder: Proxy (Standard) | direkt von TMDB (Besucher-IP geht an TMDB/CDN) | aus (nur Platzhalter)`.
- Trailer: in P1 nur **Link** „Trailer bei YouTube ansehen (US-Anbieter)“ in neuem Tab; Zwei-Klick-Einbettung (`youtube-nocookie`) frühestens P2 und nur mit Kennzeichnung (CLOUD-Act-Regel). Keine externen Skripte/Schriften.

### 2.10 Admin-Karte (`movie_tab.php`, Reiter „🎬 GhostMovie“ in „Community & Moderation“)
- **API-Status:** Token vorhanden (ja/nein, nie anzeigen), letzte Prüfung (Aktion „Verbindung testen“ → `GET /authentication`), Anfragen/Fehler/429 der letzten 24 h aus `api_stats`, aktueller Backoff, letzter Sync je Art (`sync_jobs`).
- **Cache:** Einträge/Größe je Art, ältester Eintrag (Warnung ab 120 Tagen), Bild-Cache-Größe, Aktionen „Art leeren“, „Bereinigung jetzt“.
- **Sync:** „Kalender jetzt aktualisieren“ (setzt `movie_sync_req`, der 5-Minuten-Lauf startet; wie `gh_import`).
- **Klassifizierung:** Suche nach Titel/ID, Anzeige auto/manuell, Korrektur setzen/aufheben (protokolliert `audit()`).
- **Schalter:** `movie_enabled`, Bilder-Modus, Streaming an/aus, Region-Standard, Trailer-Link an/aus. **18+: Anzeige „gesperrt (feste Sperre)“, kein Schalter** in P1.
- Rechte: `movie.manage` (Anzeigen/Ändern), jede Aktion prüft ihr Recht selbst (wie `admin_gh_post`), „Ansicht als Rolle“ darf nichts ändern.

### 2.11 Tests (nur Attrappen/Fixtures, keine echten Schlüssel)
`tools/tests/movie_test.php` (SQLite; MySQL über `tools/ci/my.php` mit `GN_TEST_MYSQL_*`), Wegwerf-`DATA_DIR`, `$GLOBALS['__net_http']` ersetzt TMDB, `__mv_nosleep`. Fixtures **synthetisch**, nach dem dokumentierten Schema selbst geschrieben (keine Kopien echter TMDB-Antworten; IDs 353486/82684 als Testfälle): `tools/tests/fixtures/movie/*.json`.
- Registrierung: Modul `movie`, Seiten-/Menü-/Support-/Rechte-Einträge, Tabellen + Indizes auf beiden Datenbanken, Migration idempotent, `db_check`.
- Adapter: Allowlist/Parameterprüfung (Einschleusen von `../`, `//host`, `?api_key=`, negativer/riesiger ID, falsche Medienart), `include_adult=false` an **jeder** Such-/Discover-URL, nur GET, UA ohne `@`, Token nur im Header, Fehlerpfade: 429 mit `Retry-After`, 429 ohne Header, 500, Timeout, ungültiges JSON, leere Ergebnisse, riesige Antwort, Weiterleitung (wird nicht gefolgt).
- Cache: frisch/stale/abgelaufen, Zusammenfassen gleicher Anfragen (Sperre), Stale mit Kennzeichnung, Obergrenze 150 Tage (Zeitreise per Parameter `$now`), Suchtexte nicht im Klartext, Bereinigung.
- ID-Trennung: `movie:82684` ≠ `tv:82684`, URL ohne/mit falscher Art → 404, Detail-Fixtures für 353486 und 82684.
- Klassifizierung (Tabelle aus 2.5 inkl. Override), Streaming-Gruppierung DE/US, keine Preise/Direktlinks, „erstmals beobachtet“.
- Kalender: ganztägig ohne Uhrzeit, Zeitzonen-Grenzfall (23:30 UTC-Eingabe aus einer Zukunftsquelle → Berlin), Verschiebung (`moved` + `prev_date`), Dubletten (mehrere Regionen), Typ-Mapping 1–6, Monatsgrenzen/Schaltjahr, Filter, ICS-Ausgabe (CRLF, Faltung, Escaping, UID stabil, `VALUE=DATE`).
- Konto: Watchlist/Fortschritt/Prefs nur eigene Daten (fremde UID → 403/leer), CSRF-Pflicht, Rate-Limit, Obergrenzen, Export enthält nur eigene Daten, Löschung entfernt alles inkl. Tokens, Token nur als Hash gespeichert, widerrufener Token → 404.
- Sicherheit: XSS in Titel/Beschreibung (Fixture mit `<script>`/`"onload=`), Bild-Proxy (Pfad-/Größen-/Typ-Prüfung, Übergröße, Nicht-Bild, Fremdhost), Header (CSP/nosniff/CORP), Geheimnis nie in Ausgaben/Logs/DB, Seite ohne Token („nicht eingerichtet“) fällt nicht um, `movie_enabled=0`/Wartung.
- 18+ (Sperre): Gäste/Konten ohne Freigabe sehen keine `adult`-Titel in Suche, Discover, Direkt-ID (404), Empfehlungen, Feed, Bild-Proxy, Cache (Filter auf **Ausgabe und Speichern**), auch wenn die Attrappe sie liefert.
- A11y/Kontrast: `a11y_test.php`, `contrast_sweep.js` für `ghostmovie.php` in beiden Themes; Seiten bei 360 px prüfen.
- Root-Test `tools/tests/movie_root_test.sh`: `zugang` per Terminal-Attrappe/`--stdin` (Datei 0640, Besitzer root:Web-Gruppe, Inhalt, **Token nicht in Ausgabe/`ps`/Protokoll**, ungültiges Format abgelehnt), `status`, Cron-Datei, `an|aus`, `update` richtet Zeitplan ein, aber nicht ohne Token „Zugang fehlt“-Warnung; läuft auch aus `server_root_test.sh`.
- **Live-Test getrennt und optional** (`GN_LIVE_TMDB=1`, nur der Lead, Token aus der Umgebung, nie im Repo): `GET /authentication`, `GET /movie/353486`, `GET /tv/82684` – Antwort auf Form prüfen, nichts speichern.
- Vor jedem Merge laufen **alle** PHP-Tests auf SQLite **und** MySQL/MariaDB, `bash tools/tests/server_root_test.sh < /dev/null`, `cd server/socialapi && npm test` (Vorgabe in CLAUDE.md; Helfer ersetzen das nicht).

### 2.12 Etappen und Aufwand (grob, unsicher)

| Etappe | Inhalt | Aufwand |
|---|---|---|
| **P1a Fundament** | DB-Modul + Migration, `mv_conf`, Adapter + Allowlist, Cache + Backoff, `ghostnode movie zugang/status/test`, Cron-Rahmen, Basis-Tests (Adapter/Cache/Secrets) | 2–3 PT |
| **P1b Katalog** | Seite + Start/Suche/Filme/Serien/Anime-Listen, Detail (Tabs Übersicht/Cast/Staffeln/Streaming/Bilder/Empfehlungen), Bild-Proxy, Klassifizierung, Streaming-Finder, Attribution, i18n, CSS | 3–4 PT |
| **P1c Kalender** | Sync-Jobs, `release_events`, Datumslogik, Verschiebung/Dubletten, Ansichten + Filter, ICS (öffentlich) | 2–3 PT |
| **P1d Konto** | Watchlist, Fortschritt, Prefs, Bibliothek, private ICS-Tokens, Export/Löschung, Profil-/Menü-Einträge | 2–3 PT |
| **P1e Betrieb** | Admin-Karte, Datenschutz-Zeilen, `third-party.md`, Roadmap/Changelog-Entwurf (nicht veröffentlichen), Golden-Dateien, A11y/Kontrast, Härtung, MySQL-Läufe | 2–3 PT |
| P1 gesamt | | **≈ 11–16 PT** |
| **P2** | TVmaze/AniList/Jikan-Adapter (je 1–2 PT, **erst nach Lizenzprüfung**), Benachrichtigungen (GhostChat/GhostBot, Opt-in, 2 PT), RSS/CalDAV (2 PT), Rezensionen/Listen/Profil + Moderation (3–4 PT), Personen-/Firmenseiten (1–2 PT), eigene Empfehlungen (siehe Hinweis ML in 4.2), Trailer-Zwei-Klick (0,5 PT) | ≈ 10–14 PT |
| **P3 (18+)** | siehe Abschnitt 5, **Opus**, erst nach rechtlicher Freigabe | ≈ 4–6 PT |

Modellzuteilung (CLAUDE.md): Sonnet baut P1a–P1e und prüft; **Opus** nur bei Festfahren und **immer** für 18+/Rechte/Token-Handhabung (P1a-Schlüsselteil `mv_conf`/`zugang` und gesamte P3) – Bau und Prüfung; Haiku für Dokumentation/Übersetzungs-TSV. Der Lead testet selbst und ist der Einzige, der pusht; Roadmap-/Changelog-Einträge erst zum Release, bis dahin Zweig `backup/ghostmovie`.

---

## 3. TMDB-Schlüssel auf den Server

Vorschlag `ghostnode movie zugang` (Block `gn-movie` in `server/module/73-movie.sh`):
1. Nur als root; Eingabe **unsichtbar** (`read -rs`, nur stdin, nie `argv`/Umgebung/Protokoll); Variante `--stdin` für Tests/Automatisierung (ebenfalls nie `argv`).
2. Format prüfen (`^[A-Za-z0-9._-]{40,2000}$`, JWT-artig); falsches Format → abbrechen, nichts schreiben.
3. Atomar schreiben nach `/etc/ghostnode/tmdb.env` (`umask 077`, Temp-Datei, `chmod 0640`, `chown root:<Web-Gruppe>`, `mv -f`): `TMDB_READ_TOKEN='…'` (Format wie `save_kv`). **Eine** Datei, **ein** Wert (Read Access Token); kein API-Key im URL-Parameter (würde in Zugriffsprotokollen/Proxys landen).
4. Prüfen **ohne** den Wert auszugeben: `tools/movie-sync.php check` liest die Datei als Web-Benutzer und ruft `GET /3/authentication` auf → nur „gültig“/„ungültig (HTTP …)“.
5. Gleicher Befehl ersetzt/rotiert einen vorhandenen Token (die im Chat verwendeten Testschlüssel sind **nach dem Einrichten bei TMDB zu widerrufen/zu erneuern**, Konzept §5). `ghostnode movie zugang entfernen` löscht die Datei.
6. PHP-Seite: `mv_conf()` verweigert die Nutzung bei lockeren Rechten, Symlink oder falschem Format (Abschnitt 2.4); Token wird nur im Speicher des Requests gehalten.
7. Backup: `/etc/ghostnode` ist Teil der täglichen Sicherung (bekannt, wie bei allen Zugängen). `ghostnode zugang` (Notzugang, `45-zugang.sh`) bekommt **keinen** Eintrag (der Token ist nachbestellbar, nicht zeigen).
8. Cron als Web-Benutzer (`runuser`), nie als root (Datenordner gehört dem Web-Benutzer – wie `gamehub`).

---

## 4. Rechtliches und Lizenz (Stand 2026-12-18)

Gelesen am 2026-12-18 (Seiten per Abruf zusammengefasst, **Zitate unten stammen aus dieser Zusammenfassung; vor dem Start die Originaltexte selbst lesen**):
`https://www.themoviedb.org/api-terms-of-use`, `https://developer.themoviedb.org/docs/faq`, `https://developer.themoviedb.org/docs/rate-limiting`, `https://developer.themoviedb.org/docs/image-basics`, `https://developer.themoviedb.org/reference/watch-providers-movie-list` (letzte ~30 % der Seite nicht gelesen).

### 4.1 Was TMDB vorgibt
| Thema | Fundstelle/Zitat (gekürzt) | Folge für GhostMovie |
|---|---|---|
| Nichtkommerziell | Terms: „The license … does not permit any commercial use of TMDB, the TMDB APIs, or TMDB Content.“ Gewerblich u. a. „charging for an app“, KI-Training; TMDB entscheidet, was gewerblich ist. FAQ: „free to use for non-commercial purposes as long as you attribute TMDB“; kommerziell = **primärer Zweck Einnahmen**; Lizenzanfragen an den Vertrieb | Hobbyprojekt ohne Werbung/Abo/Paywall passt; **jede Einnahme-Kopplung vermeiden** |
| Spenden | In den Terms **nicht erwähnt** (Zusammenfassung) | Freiwillige Spenden ohne Gegenleistung sind **vermutlich** unkritisch (Zweck ≠ Einnahmen), aber **nicht belegt → schriftlich bei TMDB bestätigen lassen** (Konzept §4/§17). Keine Vorteile für Spender in GhostMovie; Ko-fi „Supporter“ ist nur ein Dank-Abzeichen |
| Zwischenspeicher | Terms: Verbot „Cache, for longer than 6 months, any information obtained through or from TMDB or the TMDB APIs.“ Bei Beendigung „promptly delete or otherwise purge all TMDB Content, including any cached content.“ | harte Obergrenze 150 Tage für alles; Löschroutine + Admin-Aktion „alles TMDB-Inhalte löschen“ (für den Fall der Beendigung) |
| Bilder | Terms ohne eigene Bildregel; Verbot, TMDB „as an image hosting service for banner advertisements, graphics“ zu nutzen; Doku: Basis `https://image.tmdb.org/t/p/`, Größen aus `/configuration`, SSL empfohlen; **zu Caching/Download/Proxy schweigt die Doku** | Proxy/Cache ist **nicht ausdrücklich erlaubt oder verboten (unsicher)** → 150-Tage-Grenze, Schalter „direkt/aus“, Frage an TMDB (4.6) |
| Logo/Attribution | Terms: Nutzung mit TMDB-Logo kennzeichnen, **weniger auffällig als das eigene Branding**, Disclaimer „not endorsed, certified, or otherwise approved by TMDB“. FAQ: Logo aus den freigegebenen Logos, Nennung in einem „About“/„Credits“-Bereich, Hinweis „prominent“ | Fußzeile + Seite „Quellen“ (2.9); Wortlaut unterscheidet sich zwischen Terms und FAQ → **offizielle Fassung klären** |
| Rate-Limit | Doku: altes Limit (40/10 s) seit Dezember 2019 abgeschaltet, Obergrenze „somewhere in the 40 requests per second range“, ändert sich; bei HTTP 429 zurückziehen. Terms: Verbot, „uses an excessive amount of bandwidth“ | eigene Drossel ~10 Anfragen/s, 429-Backoff, Cache |
| Identität | Terms: Verbot „Attempt to cloak or conceal Your identity“ | ehrlicher User-Agent, Konto beim Antrag korrekt angeben |
| Abgeleitete Werke | Terms: keine „derivative works“ der APIs/Inhalte | Fremddaten nicht umdeuten; eigene Zusatzdaten (Anime-Einstufung, Notizen) strikt getrennt speichern; **Reichweite des Begriffs unsicher** (z. B. Zusammenführen, Klassifizieren) |
| KI/ML | Terms: Verbot „Training or validating a machine learning or artificial intelligence system“ | TMDB-Inhalte **nie** in Trainings-/Bewertungsdaten oder an Sprachmodelle zur „Verbesserung“ geben; „eigene Empfehlungen“ (P2) nur als einfache Regeln (Genre-Überschneidung), **kein ML**; die TMDB-eigenen Empfehlungen anzeigen ist ok |
| Verbotene Inhalte | Terms: Anwendungen, die „pornographic … or otherwise offensive content“ fördern oder **primär dafür genutzt** werden, sind ausgeschlossen; FAQ: Bilder/Daten nicht mit obszönen/pornografischen Inhalten verwenden | **Konflikt mit dem 18+-Bereich** → Abschnitt 5 |
| Datenschutz | Terms: keine Datenschutzrechte Dritter verletzen, Haftung beim Nutzer | Datenschutzzeile (4.5), keine Nutzerdaten an TMDB |
| JustWatch | In den gelesenen Seiten **nicht gefunden** (Seite teilweise unlesbar). Aus meiner Kenntnis der TMDB-Doku: Nennung von JustWatch als Quelle der Anbieterdaten ist Pflicht – **unsicher** | JustWatch immer sichtbar nennen (2.6), Wortlaut prüfen |
| Änderungen | TMDB kann die Terms jederzeit per Hinweis ändern | Datum der letzten Prüfung in der Admin-Karte, halbjährlich neu lesen |
| Recht | Kalifornien/Santa Clara County (Terms) | zur Kenntnis; keine Maßnahme |

### 4.2 Unsichere/offene Punkte (nicht annehmen)
1. Spendenfinanzierung und „nichtkommerziell“ (Ko-fi vorhanden) → schriftlich klären.
2. Ist ein **eigener Bild-Cache/-Proxy** zulässig (Datenschutz-Vorteil für Besucher) oder müssen Bilder direkt von `image.tmdb.org` geladen werden? Wie lange dürfen Bilddateien liegen?
3. Gilt die 6-Monats-Grenze auch für **abgeleitete Felder** (Titelindex `media`)? Wir behandeln es so.
4. Genauer Disclaimer-Text und Logo-Pflichten (Größe, Farbvariante, Link) und ob die Logo-Datei lokal gehostet werden darf.
5. JustWatch-Attribution (Wortlaut, Logo).
6. Obere Grenze `append_to_response` und aktuelle Rate-Limit-Zahlen (Doku kann sich ändern).
7. TMDB-**„adult“** und 18+-Nutzung (Abschnitt 5).
8. Standort/Anbieter von TMDB (US-Unternehmen? CDN?) für die CLOUD-Act-Kennzeichnung – **unsicher**, wir kennzeichnen vorsorglich „externer Dienst, Anbieter-Sitz USA möglich“ (Konzept: „externe Datenquellen bleiben externe Dienste“; CLAUDE.md: US-Cloud nur optional/gekennzeichnet – hier **nicht abwählbar** nötig, weil serverseitig ohne Personenbezug; Begründung in der Datenschutzzeile).
9. Anwendbarkeit der **API-Bedingungen auf Lizenz AGPL**: Fremddaten sind nicht Teil des Quellcodes → keine Kollision (Daten liegen nie im Repo).

### 4.3 Lizenz-/Dokumentationspflichten im Repo
`docs/third-party.md`: Zeilen für „TMDB-Metadaten (API, nichtkommerziell, Cache ≤ 6 Monate; Logo/Disclaimer)“, „JustWatch-Anbieterdaten über TMDB“, „TMDB-Bilder (Proxy/Cache)“, „TMDB-Logo-Datei“. Kommentar im Code bei jedem Adapter: „Studiert: TMDB API Reference/Terms (Stand 2026-12-18); eigene Umsetzung.“ Keine Datei aus fremden Projekten (z. B. keine Community-TMDB-PHP-Bibliothek) übernehmen – eigener schlanker Client auf `net_fetch`.

### 4.4 Entwurf einer Anfrage an TMDB (Besitzerin sendet; Wortlaut zur Freigabe)
„GhostNode Labs betreibt GhostMovie, ein privates, werbefreies, nichtkommerzielles Film-/Serien-/Anime-Portal (Selbsthosting in der EU). Wir nutzen ausschließlich lesend die TMDB-API, zeigen Logo und Disclaimer, speichern Daten höchstens 6 Monate. Der Betrieb wird durch freiwillige Spenden ohne Gegenleistung mitfinanziert. Bitte bestätigen Sie schriftlich: (1) dass dies unter die nichtkommerzielle Nutzung fällt, (2) ob Bilder von image.tmdb.org auf unserem Server für höchstens 6 Monate zwischengespeichert und von dort ausgeliefert werden dürfen, (3) die gewünschte Fassung von Logo und Disclaimer, (4) die gewünschte Nennung von JustWatch, (5) ob ein nur für altersgeprüfte Erwachsene (Verified 18+) zugänglicher, standardmäßig ausgeschalteter Bereich Titel mit dem Feld `adult` anzeigen darf – GhostMovie ist kein primär dafür genutztes Angebot.“ (Englische Fassung beim Absenden.)

### 4.5 Vorschlag für die Datenschutzerklärung (neue Zeile in `datenschutz.php`, Spalten wie bei „🎮 Game Hub“; Selfhost first)
- **Funktion:** „🎬 GhostMovie (Filme, Serien, Anime)“
- **Daten:** „nur mit Konto: deine Watchlist (Titel-Nummern mit Status, Favorit, private Bewertung), Fortschritt je Episode, Region/Sprache/Anbieter-Einstellungen, private Kalender-Links (nur ein Prüfwert gespeichert); ohne Konto: keine Speicherung. Suchbegriffe werden **nicht** gespeichert (nur ein Kurzzeit-Zwischenspeicher ohne Klartext, höchstens 24 Std.). Film-/Serien-Daten, Bilder und Streaming-Hinweise (Quelle JustWatch) stammen von TMDB und werden **nur von unserem Server** abgerufen – **deine IP-Adresse und deine Kontodaten gehen nie an TMDB**; Bilder liefert unser Server aus.“
- **Empfänger/Ort:** „Datenbank der Webseite (Server in Deutschland); abgerufen werden öffentliche Katalogdaten bei TMDB (themoviedb.org, externer Dienst, Sitz ggf. außerhalb der EU) – ohne Personenbezug; Trailer-Links führen zu YouTube (US-Anbieter, Cloud-Gesetze: US CLOUD Act) erst nach deinem Klick.“
- **Freiwillig:** „Konto-Funktionen freiwillig; Katalog technisch ohne personenbezogene Speicherung.“
- **Speicherdauer:** „Watchlist/Fortschritt bis zum Löschen durch dich oder mit dem Konto; zwischengespeicherte TMDB-Daten und Bilder höchstens 6 Monate (bei uns nach 150 Tagen gelöscht); Export und Löschung im Datenschutz-Center.“
- Ergänzend: Quellenzeile + Disclaimer auf der Seite „Quellen“, englischer Block in `datenschutz.php`, `legal.php`-Abschnitt nicht nötig. **Rechtliche Prüfung durch die Besitzerin/Fachperson vorbehalten.**

---

## 5. 18+ – nur Konzept, bleibt gesperrt (Bau später durch Opus)

> **Entscheidung der Besitzerin (2026-12-18): GhostMovie bekommt einen 18+-Bereich (P3).** Reihenfolge bleibt: erst P1 (SFW) fertig und live, dann P3 durch Opus (Bau + Prüfung). Feste Bedingungen:
> - Zugang nur mit **Verified 18+** (`botsso_verified18`, oder manuelle Freigabe der Besitzerin), Opt-in, Not-Aus gilt (außer für die Besitzerin), Recht `movie.adult` vergibt nur die Besitzerin.
> - **TMDB-`adult`-Titel (Nachtrag 2026-12-18):** Die TMDB-API-Bedingungen (Stand 20.10.2023, §1 C „Restrictions“) schließen Anwendungen aus, die pornografische Inhalte fördern oder primär dafür genutzt werden. GhostMovie ist ein allgemeines Film-/Serien-/Anime-Portal; 18+ ist ein Nebenbereich (Entscheidung der Besitzerin: „Porno ist kein Hauptding bei uns“). Deshalb dürfen `adult`-Titel **nur im 18+-Bereich** erscheinen – über einen eigenen Schalter, den nur die Besitzerin umlegt (Standard aus), getrennter Cache, nie im SFW-Teil, nie in Suche/Empfehlungen/Feeds/Open-Graph, keine Werbung dafür auf öffentlichen Seiten. Die Anfrage §4.4 (Punkt 5) geht trotzdem raus, damit die Auslegung schriftlich bestätigt ist.
> - Pornografische Inhalte in Deutschland: Prüfung nach JMStV (geschlossene Benutzergruppe, KJM-anerkannte Altersprüfung) durch die Besitzerin/Fachperson vor Freischaltung.
> - Texte im 18+-Bereich: Besitzerin mit Grok (Platzhalter, JSON-Editor, Grok-Prompt DE+EN).

**Ist-Zustand P1:** Konstante `MV_ADULT_ENABLED = false` (nicht per Einstellung umschaltbar), keine Tabellen, keine Spalten, keine Routen, kein Menüpunkt, kein Hinweis im HTML. Admin-Karte zeigt nur „gesperrt“.

**Rechtlich-technischer Blocker (TMDB):** Die API-Bedingungen schließen Anwendungen aus, die pornografische/obszöne Inhalte fördern oder primär dafür genutzt werden. TMDB kennzeichnet mit dem Feld `adult` im Kern pornografische Titel; **„FSK 18“-Mainstream (z. B. Horror/Drama mit Altersfreigabe 18) ist nicht dasselbe** und ist vermutlich unproblematisch. Empfehlung: **TMDB-`adult`-Titel werden nie angezeigt** (auch nicht hinter dem Tor), bis TMDB schriftlich etwas anderes sagt. Ein späterer „18+-Bereich“ besteht dann aus Mainstream-Titeln mit hoher Altersfreigabe (Quelle: `release_dates`/`content_ratings` für DE: FSK 16/18) bzw. einer **anderen** Datenquelle (Frage 6). Das Konzept (§9) verlangt zusätzlich eine rechtliche Prüfung (JMStV; Selbstbestätigung reicht in Deutschland nicht für pornografische Angebote).

**Prüfungen, wenn gebaut wird** (alle serverseitig, fail closed, bei **jeder** Anfrage neu, nie in der Sitzung zwischengespeichert):
1. `mv_adult_deny_reason($u)` nach dem Muster von `dr_deny_reason`: angemeldet, nicht „Ansicht als Rolle“, aktiv, nicht abgelaufen/gebannt, keine Wartung, **kein Not-Aus** (`nx_panic_on()`), **Verified 18+ über `botsso_verified18($u)`** (die eine 18+-Prüfung; keine eigene Altersprüfung in GhostMovie), Zwei-Faktor wie beim Darkroom (`dr_2fa_reason`-Muster, Entscheidung offen).
2. **Opt-in je Dienst** (Standard aus): eigene Spalte/Tabelle erst in P3; Abschalten wirkt sofort.
3. Zusätzliche **harte Sperre** wie beim Darkroom: neues Recht `movie.adult`, das **nur die Besitzerin** vergeben darf (`ROLE_OWNER_GRANT_PERMS`, `ROLE_NSFW_PERMS` ergänzen), bis Rechtsprüfung abgeschlossen.
4. **Getrennte Speicher:** eigene Tabellen/Cache-Scopes (`adult_cache`, `adult_media`, `adult_watchlist`), eigener Bild-Cache-Ordner und eigener Auslieferungsweg mit Torprüfung; nie im öffentlichen `cache`/`media`. Kein gemeinsamer Index, keine Suche über beide Bereiche, keine Treffer in `search.php`, in Empfehlungen, Trends, ICS/RSS, Benachrichtigungen, Exporten, Sitemaps, Metadaten/Open-Graph; `noindex`, `Cache-Control: private, no-store`.
5. **Entzug der Freigabe** wirkt auf laufende Sitzungen (Neuprüfung je Anfrage), private Feed-Tokens (adult-Anteil entfällt, Token-Prüfung ruft das Tor) und Bild-URLs (nicht erratbar + Toraufruf).
6. SFW-Modus filtert **zusätzlich zu `include_adult=false`** lokal (`tmdb_adult=1` → nie speichern, nie ausliefern; DTO verwirft sie) und prüft Direkt-ID-Aufrufe (404, nicht 403, damit keine Existenz verraten wird).
7. Texte für 18+-Bereiche schreibt die Besitzerin mit Grok (CLAUDE.md): feste Textschlüssel mit Platzhaltern, Besitzerin-only-Editor „✎ Texte bearbeiten → JSON einfügen“, fertiger Grok-Prompt DE+EN, Schutzsatz per Code. Wird Teil von P3.
8. Tests: Matrix Gast / ohne Verified / Verified ohne Opt-in / mit Opt-in / Not-Aus / Entzug / Vorschau / Bann – je Pfad (Suche, Discover, Direkt-ID, Empfehlung, Feed, Bild-Proxy, Cache, Export).

---

## 6. Offene Fragen an die Besitzerin (kurz)

1. **Name/URL:** `ghostmovie.php` und „🎬 GhostMovie“ als Dienstname (Eintrag in die Namensliste der `CLAUDE.md`) – einverstanden?
2. **TMDB-Konto/Antrag:** Wer beantragt den API-Zugang (Name/Beschreibung des Projekts)? Soll ich die Anfrage aus 4.4 (DE+EN) als Mail-Text fertig machen, auch zu Spenden/Bild-Cache?
3. **Anime-Anzeige:** Anime nur im Reiter „Anime“ (exklusiv, Vorschlag) oder zusätzlich auch unter Filme/Serien?
4. **Bilder:** Eigener Bild-Cache/-Proxy (Besucher-IP bleibt bei uns, Vorschlag) oder direkt von TMDB laden? Bis TMDB antwortet: Proxy mit 150-Tage-Grenze – ok?
5. **FSK-18-Mainstream** (nicht TMDB-„adult“) für Gäste sichtbar oder erst ab Anmeldung/Verified? (Vorschlag: sichtbar mit Altersfreigabe-Plakette; TMDB-„adult“ nie.)
6. **18+-Bereich:** Soll er nur FSK-18-Mainstream hinter dem Tor sein, oder gar keine TMDB-Daten für 18+ (TMDB-Bedingungen)? Rechtsprüfung (JMStV) – wer?
7. **GhostID:** Ist damit das normale Webseiten-Konto gemeint (so geplant) – oder soll ein eigenes GhostID-Konzept (z. B. OIDC-Broker) davor?
8. **Trailer:** nur Link zu YouTube (Vorschlag) oder später Zwei-Klick-Einbettung?
9. **Standardregion/-sprache** für Gäste: `DE` / `de-DE` mit englischem Rückfall – ok?
10. **Spenden-Hinweis** in GhostMovie (Ko-fi-Link ohne Vorteile) – ja/nein, bis TMDB bestätigt hat?
11. **TMDB-Logo:** Besitzerin lädt die freigegebene Logo-Datei von der TMDB-Brand-Seite herunter (ich darf sie nicht aus dem Netz einfach übernehmen) – oder nur verlinktes Logo?
12. **Umfang P1:** Rezensionen/öffentliche Listen/Profil-Karte erst P2 – ok? Benachrichtigungen (GhostChat/GhostBot) ebenfalls P2?
13. **Zusatzquellen (P2):** Reihenfolge AniList → TVmaze → Jikan; AniList-Bedingungen (Konkurrenz, Speicherung) zuerst prüfen lassen – ok?
14. **Rolle der Verwaltung:** Reicht ein neues Recht `movie.manage` (für Admins) oder soll nur die Besitzerin Cache/Klassifizierung ändern dürfen?
