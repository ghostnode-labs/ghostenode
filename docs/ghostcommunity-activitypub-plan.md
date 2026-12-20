# GhostCommunity × ActivityPub – Plan (Spezifikation + Etappen)

Stand: 19.12.2026 · Status: **nur Plan, nichts gebaut** · Auftrag der Besitzerin vom 19.12.2026.
Markierung **„unsicher“** = nicht geprüft / muss vor dem Bau nachgesehen werden.
Bezug: `docs/ghostcommunity-plan.md` (GhostCommunity allgemein), `inc/modules/activitypub.php` + `ap.php` (heutige Föderation 9.2),
`server/module/37-mastodon.sh` (GhostSocials).

**18+-Teil: separates, nicht öffentliches Dokument.** Dieses Dokument beschreibt nur den jugendfreien Teil; jede Stelle, an der es
Abweichungen gibt, nennt nur den Einhängepunkt (eine Prüfstelle), keine Inhalte.

**Clean-Room:** Aufbau und Bedienidee orientieren sich an Mastodon, umgesetzt wird nur aus Spezifikationen und Dokumentation. Kein
Mastodon-Code, kein CSS, keine Assets, keine Symbole. Studierte Quellen (im Code als Kommentar zu nennen):
- W3C ActivityPub (Recommendation 2018), W3C ActivityStreams 2.0 Core + Vocabulary
- RFC 7033 WebFinger, NodeInfo 2.1, HTTP Signatures draft-cavage-http-signatures-12, RFC 9421 (HTTP Message Signatures), RFC 3230 Digest
- docs.joinmastodon.org: `spec/activitypub`, `spec/security`, `spec/webfinger`, `spec/microformats`, `spec/bearcaps` (nur gelesen)
- FEP-1b12 (Group federation), FEP-8fcf (Followers collection synchronization) – Fediverse Enhancement Proposals, codeberg.org/fediverse/fep

---

## 1. Ausgangslage

### 1.1 Was es schon gibt (Version 9.2, „nur ausgehend“)
- `ap.php` (Router) + `inc/modules/activitypub.php` (1 094 Zeilen) + `tools/tests/activitypub_test.php` (483 Zeilen, Mocks):
  WebFinger, NodeInfo 2.1, Actor (`/ap/u/<slug>`), Outbox, Followers/Following, geteilte Inbox (`/ap/inbox`), Note (`/ap/p/<id>`),
  Medien (`/ap/m/<id>`, nur SFW).
- Opt-in je Person (`ap_on`, öffentliches Profil `me_public()`), global erst nach Freigabe (`ap_enabled`, Standard aus).
- Eine Prüfstelle für Beiträge: `ap_post_reason()` (sichtbar, `rating = 'sfw'`, Hauptbeitrag, `comm_posts.ap = 1`, jedes Bild SFW + ok,
  Autor freigegeben, nicht gesperrt/stumm).
- RSA-Schlüssel je Person, privat verschlüsselt mit Server-Schlüssel (`data/keys/activitypub.key`, secretbox).
- HTTP-Signaturen (draft-cavage-12) eingehend prüfen / ausgehend signieren, Digest, Date-Abweichung ≤ 12 h, Wiederholungsschutz (`ap_seen`).
- SSRF-Schutz `ap_http()` (https, Port 443, nur öffentliche IPs, IP festgenagelt, 10 s, 1 MB, ≤ 2 Weiterleitungen); verallgemeinert in
  `inc/core/netguard.php`.
- Warteschlange `ap_queue`, Aufgabe `activitypub` jede Minute (`inc/core/tasks.php`), Wartezeiten 1 min … 24 h, Aufgabe nach 3 Tagen.
- Eingehend: Follow/Undo/Accept-Logik, Like/Announce/Antwort **nur gezählt** (`ap_reactions`, Hash statt Actor), Flag → `comm_reports`,
  Block, Delete(Actor). **Fremde Inhalte werden nie gespeichert oder angezeigt.**
- Sperren `ap_blocks` (Actor/Host, je Person oder global), Rate-Limits `ap_rate`.
- Nie: 18+, `nsfw_bio`, Verified-18+-Angaben, LGBTQIA+-Felder (`GQ_FEDERATE = false`), VRChat-IDs (außer freigegebener Link).
- Unabhängig davon: GhostNode-Föderation 8.1 (`federation.php`, Ed25519, Partner-Server, öffentliche Clubs/Profile).

### 1.2 Was fehlt für „eine Art Mastodon“
Eigene Beiträge mit Sichtbarkeit und Inhaltswarnung, Antworten/Boosts/Favoriten als echte Objekte, **Folgen nach außen**, **Speichern
und Anzeigen fremder Beiträge**, Timelines (Start / Lokal / Föderiert), Profile fremder Konten, Benachrichtigungen, Moderation
eingehender Inhalte, Clubs als Gruppen, Events, Medien fremder Server.

### 1.3 Zusammenspiel mit GhostSocials (eigenes Mastodon, `social.<domain>`)

| Weg | Beschreibung | Für | Gegen |
|---|---|---|---|
| **A – GhostCommunity wird selbst ein AP-Server** (Ausbau von `activitypub.php`) | Konten `@name@<hauptdomain>` wie heute; GhostSocials bleibt eigenständig | ein Konto = GhostID; Clubs/Events/Profile/Moderation/Panik/Tore in einem PHP-Rechtesystem; bestehende Follower bleiben; eigene Regeln für Sichtbarkeit und Altersschutz exakt umsetzbar; läuft auf SQLite und MySQL | großer Eigenbau; Kompatibilität muss selbst getestet werden; keine Mastodon-Apps (außer spätere Client-API) |
| B – GhostCommunity als Oberfläche über GhostSocials (Mastodon-Client-API, OAuth je Person) | Beiträge entstehen in Mastodon; GhostCommunity zeigt nur an | ausgereifte Föderation sofort | zwei Rechtesysteme; Tore, Panik und Sonderregeln nur mit Fork von Mastodon (Ruby) durchsetzbar; Clubs/Events nicht integriert; Identität auf `social.<domain>` statt der bestehenden; Mastodon braucht viel RAM (PostgreSQL, Valkey, Sidekiq) und ist optional installiert |
| C – GhostSocials abschalten, nur A | – | keine Doppelung | wer Mastodon-Apps nutzt, verliert sie; Umzug nötig |

**Empfehlung: A**, GhostSocials bleibt vorerst als **optionales, getrenntes** Angebot („volles Mastodon mit Apps“).
Doppelung begrenzen:
- Kein automatisches Zweitkonto: GhostCommunity legt nie Mastodon-Konten an und umgekehrt (GhostSocials-SSO bleibt wie es ist).
- Beide Seiten können sich gegenseitig verlinken (`alsoKnownAs` + Profil-Link „auch auf GhostSocials“) – nur auf Wunsch der Person.
- Umzug in beide Richtungen über `Move` (Follower ziehen mit), E7.
- GhostSocials und GhostCommunity föderieren miteinander wie zwei beliebige Server (keine Sonderbrücke, keine geteilte Datenbank).
- Wiedervorlage nach E4: Nutzung beider zählen, dann entscheidet die Besitzerin über C.
Grund gegen eine Brücke (B): die Sonderregeln (Opt-in, Sichtbarkeit, Panik, Tore, Sperrlisten) müssten an zwei Stellen gelten – das
widerspricht „eine Prüfstelle“ und ist im Fehlerfall nicht nachweisbar.

---

## 2. Grundregeln (gelten für alle Etappen)

1. **Opt-in bleibt.** Lokal posten kann jede Person mit `community.use`; **föderiert** wird nur mit `ap_on` (und global `ap_enabled`).
   Ohne Opt-in: Beiträge bleiben lokal, auch bei Sichtbarkeit „öffentlich“; folgen nach außen ist dann ebenfalls aus.
2. **Eine Prüfstelle ausgehend:** `ap_post_reason()` wird erweitert (Sichtbarkeit, Antworten), bleibt aber die einzige Stelle, die
   entscheidet, ob ein lokales Objekt das Haus verlässt. Jede Zustellung, jede Outbox-Seite, jede Objekt-Abfrage ruft sie.
3. **Eine Prüfstelle eingehend:** neue Funktion `ap_accept_reason(array $obj, string $actor, string $host): string` ('' = annehmen).
   Nur sie entscheidet über Speichern/Anzeigen fremder Inhalte; Standard **verwerfen**.
4. **Jugendfrei im allgemeinen Bereich:** fremde Objekte mit `sensitive = true` **und** Anhängen, oder mit Hashtags/Hinweisen auf
   Erwachseneninhalte, werden im allgemeinen Bereich **verworfen** (nicht nur verdeckt). Reine Text-Inhaltswarnungen (Spoiler, Politik,
   Gesundheit …) werden angenommen und eingeklappt angezeigt. Abweichungen nur über den Einhängepunkt des separaten Dokuments.
5. **Nie föderiert:** LGBTQIA+-Felder, `nsfw_bio`, Verified-18+-Status, E-Mail, VRChat-IDs (außer freigegebener Link), Club-Mitgliederlisten,
   Inhalte nur für Club-Mitglieder, Chat/Räume/Alben (E2E), Sprachräume.
6. **Panik / Wartung / Not-Aus:** Wartung stoppt Zustellung und Inbox-Verarbeitung (Inbox antwortet 503 + `Retry-After`).
7. **Fail closed:** jede Ausnahme in einer Prüfstelle = nicht ausliefern / nicht annehmen, Fehler ins Protokoll.

---

## 3. Datenmodell (additiv, SQLite + MySQL/MariaDB)

Regeln: nur ergänzen, nie löschen/umbenennen; über die vorhandenen Einrichtungen (`ap_schema()` mit `AP_SCHEMA = '2'`, `vrc_db()`-Migration
für `comm_posts`); jede Änderung in `tools/tests` auf beiden Datenbanken. **MySQL-Hinweis:** Schlüsselspalten werden von der DB-Schicht zu
`VARCHAR(n)` (`inc/core/database.php`); fremde URIs können länger als 300 Zeichen sein → eindeutige Schlüssel immer über
`uri_h = sha256(uri)` (CHAR 64), die URI selbst als TEXT.
**Getrennte Datenbanken:** `comm_posts` liegt in der Datenbank „vrchat“ (`vrc_db()`), `ap_*` in der Site-Datenbank → keine Joins
zwischen beiden; Timelines werden in PHP aus zwei Abfragen gemischt (Abschnitt 8).

### 3.1 Lokale Beiträge – Spalten an `comm_posts` (DB „vrchat“)
| Spalte | Typ | Bedeutung |
|---|---|---|
| `visibility` | TEXT `'public'` | `public` · `followers` · `direct` (optional später `unlisted`, Entscheidung 4) |
| `summary` | TEXT `''` | Inhaltswarnung (CW), ≤ 200 Zeichen |
| `lang` | TEXT `''` | Sprache (BCP 47), Standard aus Profil |
| `reply_uri` | TEXT `''` | Antwort auf fremdes Objekt (lokale Antworten nutzen weiter `parent`) |
| `boost_of` | TEXT `''` | Boost: URI des geboosteten Objekts (lokal oder fremd), dann `text` leer |
| `conv` | TEXT `''` | Gesprächs-Kennung (Thread) |
| `ap` | INTEGER (vorhanden) | 1 = föderieren erlaubt (bleibt Pflicht neben `visibility`) |

Medien: `comm_media` + Spalten `alt TEXT ''` (Alt-Text), `focus TEXT ''` (Fokuspunkt „x,y“), `blurhash TEXT ''` (eigene Berechnung, optional).

### 3.2 Neue Tabellen (Site-Datenbank, Präfix `ap_`)
- `ap_objects` – fremde Objekte (Zwischenspeicher, nicht Eigentum):
  `id` PK auto, `uri_h` UNIQUE, `uri`, `actor_h`, `type` (Note/Question/Article/Event/Page), `reply_h`, `conv`, `text` (bereinigter
  Klartext, ≤ 5 000), `summary`, `sensitive`, `lang`, `visibility`, `media` (JSON: URL, Typ, Alt, Größe), `tags` (JSON),
  `published`, `updated`, `fetched`, `state` (`ok|hidden|deleted`), `reason`, `last_used` (für Aufbewahrung).
  Indizes: `(actor_h, published)`, `(state, published)`, `(reply_h)`.
- `ap_actors` (vorhanden) + Spalten `uri_h`, `type`, `summary`, `avatar`, `header`, `fields` (JSON), `followers_n`, `following_n`,
  `posts_n`, `locked`, `bot`, `moved_to`, `host`. Alte Zeilen bleiben gültig.
- `ap_hosts` – je fremder Server: `host` PK, `software`, `version` (NodeInfo), `fail`, `dead_since`, `policy`
  (`none|silence|suspend|reject_media`), `note`, `by_user`, `at`. Ersetzt langfristig `ap_blocks kind='host'` (beide werden gelesen).
- `ap_follows` – **lokale Person folgt fremdem Actor**: `user_id`, `actor_h`, `actor`, `state` (`pending|accepted|rejected`),
  `follow_id`, `created`; PK `(user_id, actor_h)`. (Gegenrichtung = vorhandenes `ap_followers`.)
- `ap_inq` – Eingangs-Warteschlange: `id`, `host`, `actor`, `body` (≤ 256 KB), `verified`, `at`, `tries`, `next_at`.
- `ap_notif` – Benachrichtigungen: `id`, `user_id`, `kind` (`follow|follow_request|mention|reply|boost|fav|poll|update|report_done`),
  `actor_h`, `obj_h` / `post_id`, `at`, `seen`. Index `(user_id, id)`.
- `ap_interact` – Boost/Favorit/Lesezeichen **lokaler Personen auf fremde Objekte**: `user_id`, `obj_h`, `kind`, `act_id`, `at`; PK `(user_id, obj_h, kind)`.
- `ap_reports_out` – gesendete Meldungen: `id`, `report_id` (→ `comm_reports`), `host`, `act_id`, `at`, `state`.
- `ap_media_cache` – Medien-Proxy: `url_h` PK, `url`, `path`, `mime`, `bytes`, `w`, `h`, `fetched`, `last_used`, `state`.
- `ap_groups` – Club ↔ Group-Actor: `club_id` PK, `slug`, `key_id` (Schlüssel wie Personen, Besitzer-ID negativ/Kennzeichen), `on`.
- `ap_tombstones` – gelöschte lokale Objekte: `uri_h` PK, `uri`, `type`, `deleted` (410 + `Tombstone` statt 404).

Lokale Interaktionen (lokal ↔ lokal) bleiben in `comm_reactions`/`comm_follows`; Boost lokal = Zeile in `comm_posts` mit `boost_of`.

---

## 4. Objekte und Aktivitäten

### 4.1 Actor
`Person` (vorhanden) + Felder: `preferredUsername`, `name`, `summary` (HTML aus eigener Bereinigung), `icon`, `image`, `attachment`
(PropertyValue, nur freigegebene Felder), `manuallyApprovesFollowers` (`ap_approve`), `discoverable`/`indexable` (`toot:`),
`featured` (angeheftete Beiträge, E2), `alsoKnownAs`, `movedTo` (E7), `endpoints.sharedInbox`, `publicKey`.
**Instanz-Actor** `Application` unter `/ap/actor` (neu, E0): signiert Abrufe (für Server mit „authorized fetch“), sendet Meldungen
(`Flag`) anonym im Namen des Servers. **Group-Actor** je föderiertem Club (E5).

### 4.2 Sichtbarkeit (nach `docs.joinmastodon.org/spec/activitypub`, Adressierung)
| GhostCommunity | `to` | `cc` | Outbox / Objekt-Abruf | Boostbar |
|---|---|---|---|---|
| öffentlich | `as:Public` | Follower-Collection + Erwähnte | ja | ja |
| nur Folgende | Follower-Collection | Erwähnte | **nein** (nur signierte Abrufe von Hosts mit akzeptierten Followern, sonst 404) | nein |
| erwähnt (direkt) | Erwähnte | – | **nein** (nur signierte Abrufe der Erwähnten) | nein |

Followers-only wird **nur an Inboxen akzeptierter Follower** zugestellt (Shared Inbox nur, wenn auf dem Host ein akzeptierter Follower
existiert); Follower-Liste dieser Beiträge = Stand beim Senden. Leck-Tests: nie in Outbox, Lokal-/Föderiert-Timeline, Suche, Feeds,
OG-Daten, `api.php`, Widgets.

### 4.3 Note (ausgehend)
`id`, `type: Note`, `attributedTo`, `to`/`cc`, `content` (eigenes HTML: `<p>`, `<br>`, Links, Erwähnungen als `h-card`-Span,
Hashtags als Link – Mikroformate nach `spec/microformats`), `summary` (CW), `sensitive` (true, wenn CW gesetzt oder ein Bild als
sensibel markiert – im allgemeinen Bereich gibt es keine sensiblen Bilder, also nur bei CW), `inReplyTo`, `conversation` (`ostatus:`
nur falls nötig, **unsicher**), `published`, `updated`, `url`, `contentMap` (Sprache), `tag` (`Mention`, `Hashtag`), `attachment`
(`Document`/`Image`, `mediaType`, `url`, `name` = Alt-Text, `blurhash`, `focalPoint`, `width`/`height`).
Kontext: `["https://www.w3.org/ns/activitystreams", "https://w3id.org/security/v1", {…toot:/as:-Erweiterungen…}]`.

### 4.4 Benötigte Mastodon-Erweiterungen (nur aus Doku abgeleitet)
| Begriff | Namensraum | Wofür | Etappe |
|---|---|---|---|
| `sensitive` | `as:sensitive` | Inhaltswarnung/Bild verdecken | E2 |
| `Hashtag` | `as:Hashtag` | Hashtags im `tag`-Feld | E2 |
| `manuallyApprovesFollowers` | `as:` | Folge-Anfragen bestätigen | vorhanden |
| `discoverable`, `indexable` | `toot:` | Auffindbarkeit / Suche (aus `ap_discoverable`) | E2 |
| `featured`, `featuredTags` | `toot:` | angeheftete Beiträge | E2 |
| `blurhash`, `focalPoint` | `toot:` | Vorschau/Bildausschnitt | E2 (optional) |
| `Emoji` | `toot:` | eigene Emojis anderer Server anzeigen (als Bild über den Proxy) | E3 (optional) |
| `votersCount` / `Question` | `toot:` / `as:` | Umfragen anzeigen (lesen), abstimmen später | E3 lesen |
| `alsoKnownAs`, `movedTo` | `as:` | Umzug | E7 |
| `PropertyValue` | `schema:` | Profilfelder | E2 |
| `quoteUri` / Zitate | – | **nicht** unterstützt (zeigen als Link) | – |

### 4.5 Aktivitäten
| Aktivität | Raus (wir senden) | Rein (wir verarbeiten) |
|---|---|---|
| Create | eigene Note/Antwort/Event | fremde Note/Question/Article/Page/Event → `ap_accept_reason()` → `ap_objects` |
| Update | Note bearbeitet, Profil geändert, Schlüsselwechsel | Objekt neu **beim Absender holen** (nie dem mitgeschickten Inhalt trauen; vorhandenes Muster) |
| Delete | Note gelöscht (Tombstone), Konto gelöscht/abgemeldet (Delete Actor – vorhanden) | Objekt → `state = deleted`, Inhalt sofort leeren; Actor → alles von ihm löschen |
| Follow | Person folgt fremdem Actor | vorhanden (Annahme/Bestätigung) |
| Accept / Reject | auf Follow (vorhanden) | `ap_follows.state` setzen |
| Undo | Follow/Like/Announce zurück | vorhanden + `ap_interact` |
| Announce | Boost (nur öffentliche Objekte) | Boost fremder Actor: Objekt holen, als Boost in Start-Timeline der Folgenden |
| Like | Favorit | Zähler + Benachrichtigung (Actor wird gespeichert, nicht mehr nur Hash – Entscheidung 5 wegen Datenschutz) |
| Block | Person blockiert fremden Actor (Mastodon sendet Block; wir auch, abschaltbar) | vorhanden (Follower entfernen) + Inhalte dieses Actors für die Person ausblenden |
| Flag | Meldung an fremden Server (über Instanz-Actor, ohne Namen der meldenden Person) | vorhanden → `comm_reports` (erweitert um fremde Objekte) |
| Move | Umzug (E7) | Folgen umziehen nur nach Prüfung `alsoKnownAs` beidseitig |
| Join/Leave | Event-Teilnahme (E6, **unsicher**) | Teilnahme an lokalem Event |
| Add/Remove | `featured` | ignorieren |

Unbekannte Typen: 202, verwerfen, zählen (Statistik).

---

## 5. HTTP-Signaturen und Schlüssel

- **Eingehend:** vorhandenes `ap_verify()` (draft-cavage-12, `rsa-sha256`/`hs2019`, Pflicht-Kopfzeilen `(request-target) host date digest`,
  Date ≤ 12 h, Digest SHA-256). Neu: Actor des Schlüssels muss zum `actor` der Aktivität **und** zum Host passen; bei Fehlschlag einmal
  den Schlüssel frisch holen (Schlüsselwechsel), dann ablehnen (401). RFC 9421 eingehend annehmen, sobald große Server es senden
  (**unsicher**, welche Version von Mastodon/Misskey es heute nutzt – vor E3 prüfen; Doppelstrategie „cavage zuerst, 9421 wenn
  `Signature-Input` vorhanden“).
- **Ausgehend:** vorhandenes `ap_sign()` (cavage) für POST und – neu – signierte GET über den Instanz-Actor (nötig für Server mit
  „authorized fetch“).
- **Eigener Abruf-Schutz:** Einstellung `ap_authfetch` (vorhanden) wird für **nicht öffentliche Objekte immer** erzwungen; öffentliche
  Objekte bleiben ohne Signatur abrufbar (Kompatibilität), solange `ap_authfetch` aus ist.
- **Schlüssel:** RSA 2048 je Person/Club/Instanz (vorhanden: `ap_keys`), privat mit secretbox verschlüsselt (Server-Schlüssel
  `data/keys/activitypub.key`, 0600, nie in Git, im Backup enthalten). Wechsel: neuer Schlüssel + `Update(Actor)`, alter Schlüssel noch
  7 Tage annehmbar für Zustellungen in der Warteschlange. Gesperrte/gelöschte Konten: Schlüssel bleibt für das Signieren des `Delete`.
- Wiederholungsschutz `ap_seen` (vorhanden, 7 Tage) für Aktivitäts-IDs **und** Signatur-Hash.

---

## 6. Zustellung

- Warteschlange `ap_queue` (vorhanden) + Aufgabe `activitypub` (jede Minute, `cron.php`). Erweiterungen:
  - **Shared Inbox** bevorzugen (eine Zustellung je Host, außer bei `direct`/followers-only an Hosts ohne Shared Inbox).
  - **Parallel:** `curl_multi`, höchstens 8 gleichzeitig, höchstens 2 je Host; Laufzeitbudget 45 s je Lauf.
  - **Host-Zustand** (`ap_hosts.fail`, `dead_since`): nach 7 Tagen durchgehender Fehler Host „tot“ → nur noch 1 Versuch/Tag; bei Erfolg zurück.
  - Wiederholung wie heute (1 min … 24 h, Aufgabe nach 3 Tagen); `Delete` hat **Vorrang** (eigene Spalte `prio`) und wird bis 7 Tage versucht.
  - Obergrenzen: `AP_MAX_FOLLOWERS` 5 000 je Person (vorhanden), Warteschlange gesamt ≤ 50 000 Zeilen (sonst neue Nicht-Delete-Zustellungen
    verzögern, Admin-Warnung).
- **Eingang:** `/ap/inbox` prüft synchron nur Größe, Rate-Limit je Host, Signatur (Schlüssel aus Zwischenspeicher) und Sperren; dann
  `ap_inq` + **202**. Verarbeitung im selben Cron-Lauf (vor der Zustellung) – hält die Antwortzeit klein und schützt PHP-FPM.
  Ist der Schlüssel nicht im Zwischenspeicher: in `ap_inq` mit `verified = 0`, der Cron holt den Schlüssel und prüft nach (Body + Kopfzeilen
  werden dafür gespeichert, 24 h).

---

## 7. Abruf fremder Inhalte und Medien

### 7.1 Abruf
Nur über `ap_http()`/`netguard.php` (https, Port 443, öffentliche IPs nach DNS, IP festgenagelt, 10 s, 1 MB JSON, ≤ 2 Weiterleitungen,
`Accept: application/activity+json`), signiert über den Instanz-Actor. Zusätzlich: Antwort muss `id` auf demselben Host haben wie die
abgefragte Adresse (Schutz gegen untergeschobene Objekte); Antworten-Threads höchstens 20 Ebenen / 100 Objekte je Anfrage; Abruf nur
auf Anlass (Folgen, Antwort-Kontext, Suche nach Handle/URL durch angemeldete Person), **kein** eigenes Crawlen.

### 7.2 Medien – Entscheidung: **Medien-Proxy mit Zwischenspeicher, Laden erst beim Ansehen**
| Option | Datenschutz | Sicherheit | Speicher | Urteil |
|---|---|---|---|---|
| Direkt einbinden (Hotlink) | IP + Browser jeder Person gehen an fremde Server | CSP muss fremde Hosts erlauben | 0 | nein |
| **Proxy `/ap/px/<hash>` mit Cache** | fremde Server sehen nur unseren Server | Bild wird neu kodiert (GD/Imagick, EXIF weg, Größe ≤ 2 560 px, nur JPEG/PNG/WebP/GIF-Standbild), CSP bleibt `img-src 'self'` | Obergrenze z. B. 5 GB, LRU, 14 Tage | **ja** |
| Gar nicht laden (nur Link) | bestes | bestes | 0 | Rückfall bei Speicher-/Last-Problemen (Schalter) |

Regeln: Bilder ≤ 8 MB Quelle; Video/Audio **nicht** proxyen (Etappe 1: nur Link „auf Ursprungsserver öffnen“ mit Hinweis, dass dabei
die eigene IP sichtbar wird; später optional Proxy mit Größenlimit, **unsicher** wegen Last). Avatare/Header 400 px. Proxy prüft, dass
die URL zu einem gespeicherten Objekt/Actor gehört (kein offener Proxy), Rate-Limit je Person. Hosts mit `reject_media` → nie laden.

### 7.3 Text fremder Beiträge
Eigene Bereinigung, **kein** Durchreichen von HTML: Inhalt → Klartext (`ap_clean`-Muster) + eigenes Linkify; Erwähnungen und Hashtags
aus dem `tag`-Feld neu aufgebaut; Links nur `https?`, `rel="nofollow noopener ugc"`; Absätze/Zeilenumbrüche erhalten. Damit kein
fremdes Markup, kein Inline-Stil, keine Skripte (CSP bleibt ohne `unsafe-inline`). Kürzung 5 000 Zeichen, Steuer-/Bidi-Zeichen entfernen.

---

## 8. Timelines, Profile, Benachrichtigungen

- **Start:** eigene Beiträge + lokale Gefolgte (`comm_follows`) + fremde Gefolgte (`ap_follows` → `ap_objects`) + Boosts dieser Konten;
  ohne Antworten an Nicht-Gefolgte (wie üblich). Umsetzung **fan-out-on-read**: zwei Abfragen (vrchat-DB, Site-DB) mit Keyset-Paginierung
  (`id`/`published` < Zeiger, je 40), Mischen in PHP. Begründung: ein Server, wenige tausend Konten; keine Schreib-Verstärkung.
  Wenn eine Seite > 150 ms braucht: Materialisierung `ap_home(user_id, ref, at)` (E7, nur bei Bedarf).
- **Lokal:** öffentliche Beiträge lokaler Konten (unabhängig von `ap_on`), ohne Boosts.
- **Föderiert:** öffentliche fremde Objekte, die der Server ohnehin kennt (keine Relays in V1), ohne Hosts mit `silence`.
- **Thread-Ansicht:** Vorfahren + Antworten (lokal + bekannte fremde), fremde Antworten nur bis 7.1-Grenzen nachladen.
- **Profile fremder Konten:** aus `ap_actors` + Outbox erste Seite (nur auf Anlass, 24 h Cache), Knopf „Folgen“ / „Anfrage gesendet“.
- **Suche:** `@name@host` / Beitrags-URL (WebFinger/Abruf), Hashtags aus lokalen + gespeicherten Objekten; Volltext nur lokal und nur über
  Beiträge mit `indexable` (eigene und fremde).
- **Benachrichtigungen:** `ap_notif` + vorhandene lokale Ereignisse; Filter „Erwähnungen“, „Folgen“, „Boosts/Favoriten“; Web-Push über
  vorhandenes `inc/core/webpush.php` (abschaltbar); Zähler in der Seitenleiste.
- **Aktualisierung:** Abfrage alle 30 s nur bei sichtbarem Tab; neue Beiträge als Leiste „N neue Beiträge“ (kein Springen). Live über
  `nexus-live` später (**unsicher**, ob nötig).

---

## 9. Moderation

- **Server-Ebene** (`ap_hosts.policy`, Recht `community.admin`, Audit): `suspend` (nichts rein/raus, Follows trennen), `silence`
  (nicht in Föderiert-Timeline, Folgen nur nach Bestätigung, Erwähnungen nur von Gefolgten), `reject_media`, Notiz/Grund, öffentliche
  Liste der gesperrten Server als Option (Transparenz, Entscheidung offen). Import/Export als CSV (eigenes Format, Felder Host/Stufe/Grund).
- **Konto-Ebene:** global (`ap_blocks`, vorhanden) und je Person (blockieren, stummschalten, Boosts ausblenden).
- **Meldungen rein:** vorhanden (`Flag` → `comm_reports`), erweitert um fremde Objekte in unserem Speicher. **Meldungen raus:** aus der
  Moderations-Warteschlange „an Herkunftsserver weiterleiten“ (Häkchen, Standard aus), Absender = Instanz-Actor, Text ohne Namen.
- **AutoMod:** vorhandene Wortlisten gelten auch für eingehende Objekte (Treffer = `hidden` + Warteschlange, nicht stilles Löschen).
- **Filter je Person:** Wörter/Hashtags ausblenden (Ablauf optional).
- **Lokale Sanktionen** (`comm_sanctions`, Bann/Stumm) stoppen Föderation sofort (vorhanden über `ap_post_reason`).
- Rate-Limits: Inbox je Host 300/min, Follow-Anfragen je Host+Person 20/h (vorhanden), Flag je Host 10/h (vorhanden), Abruf auf Anlass
  je Person 60/min.

---

## 10. Datenschutz (DSGVO)

- Föderation nur mit Opt-in (Art. 6 Abs. 1 a); Hinweistext beim Einschalten: was öffentlich wird, dass gelöschte Inhalte auf fremden
  Servern nur **gebeten** werden können zu löschen.
- Löschen föderiert: Beitrag → `Delete` + Tombstone; Konto/Opt-out → `Delete(Actor)` an alle bekannten Hosts (vorhanden, `ap_actor_off`);
  Opt-out = Actor 410, WebFinger 404 (vorhanden).
- Fremde Inhalte (berechtigtes Interesse, Art. 6 Abs. 1 f): **Aufbewahrung** – Objekte ohne Interaktion/Lesezeichen nach 60 Tagen löschen
  (Entscheidung 3), Medien-Cache 14 Tage, Actor-Daten ohne Bezug 30 Tage; `Delete` fremder Server wird sofort umgesetzt.
- Auskunft/Export (`me_export`): eigene Beiträge, Follower/Gefolgte (Handles), Sperrlisten, Lesezeichen.
- Protokolle: keine IPs fremder Server dauerhaft (nur Host + Zeit im Audit), keine Inhalte im Fehlerprotokoll.
- Datenschutzerklärung ergänzen (Föderation, Medien-Proxy, Aufbewahrung) – Text durch die Besitzerin.
- Bestehende Grenzen bleiben: LGBTQIA+-Felder nie (Test bricht ab, wenn Föderations-Code sie liest), keine VRChat-IDs.

---

## 11. Clubs als Gruppen (FEP-1b12) und Events

- Föderiert werden nur Clubs mit `listed = 1`, `status = active`, Schalter „im Fediverse“ (Club-Leitung, Standard aus) und – wie
  `federation.php` – nie 18+.
- Group-Actor `/ap/g/<slug>` (`type: Group`, `manuallyApprovesFollowers` = `join_mode != 'open'`), Inbox nimmt `Follow` (= Abo, nicht
  Mitgliedschaft) und `Create` von Mitgliedern an; die Gruppe verteilt Beiträge per `Announce` an ihre Follower (FEP-1b12).
  Fremde Personen können über Follow + Erwähnung der Gruppe posten, wenn die Club-Leitung „Beiträge von außen“ erlaubt (Standard aus);
  dann Moderations-Warteschlange des Clubs.
- Mitgliederlisten, Fragen, Tickets, Galerie, Inhalte `members_only` nie.
- **Events raus:** öffentliche `club_events` (`members_only = 0`) als `Event` (`name`, `content`, `startTime`, `endTime`, `location`
  als `Place` mit Name, `attributedTo` Gruppe), plus Update/Delete bei Änderung/Absage. Darstellung in Mastodon als konvertiertes Objekt
  mit Link (**unsicher**, Liste der konvertierten Typen in `spec/activitypub` vor E6 prüfen).
- **Events rein:** `Event`-Objekte von gefolgten Gruppen/Konten (z. B. Mobilizon, Gancio – **unsicher**, nur nach Spezifikation testen)
  erscheinen als eigene Ebene „Föderiert“ im Kalender, nur lesend. Teilnahme über `Join`/`Leave` nur, wenn die Gegenstelle es dokumentiert.

---

## 12. Performance (ein Server)

- PHP-FPM bleibt; keine neuen Daemons. Last-Ziele: Inbox p95 < 50 ms (nur Prüfen + Einreihen), Timeline-Seite p95 < 150 ms bei
  50 000 gespeicherten Objekten, Cron-Lauf ≤ 45 s.
- Indizes wie in Abschnitt 3; Zähler denormalisiert (`ap_actors.*_n`, Reaktionszähler am Objekt).
- Zwischenspeicher: Actor/Schlüssel 24 h (vorhanden), NodeInfo 7 Tage, WebFinger 24 h.
- Schutz vor Lawinen: Inbox-Rate je Host, globales Eingangsbudget je Minute (Überschuss → 429 + `Retry-After`), Größen 256 KB.
- Speicher: Medien-Cache-Grenze (Admin-Einstellung), Anzeige in Admin → Föderation; `ghostnode check` meldet Warteschlangenlänge.
- SQLite: Schreibzugriffe im Cron gebündelt in Transaktionen; WAL-Modus (**unsicher**, ob schon aktiv – prüfen).

---

## 13. Oberfläche (4-Spalten-Raster, HIG)

Seite `community.php` (Seitenleiste wie heute, `hubside.css`), neue Gruppe „Fediverse“ bzw. Einträge unter „Austausch“:
**Start · Lokal · Föderiert · Benachrichtigungen · Lesezeichen · Suche · Profil**. Fenster/Pop-ups immer zwischen den Seitenleisten.

| Ansicht | Karten (`sz-…`) |
|---|---|
| Start/Lokal/Föderiert | Verfassen **S** · Timeline **M** · Benachrichtigungen/Trends **S** (4 Spalten); schmal: Timeline voll, Verfassen als Knopf |
| Erweitert (mehrere Spalten) | je Timeline eine Karte **S**, frei anordnen (gespeichert je Person) |
| Profil (eigen/fremd) | Kopf **XL** · Beiträge **L** · Infos/Felder/Gefolgt-von **S** |
| Thread | Beitrag + Antworten **L** · Kontext/Teilnehmende **S** |
| Admin → Föderation | Status **S** · Warteschlange **S** · Server-Sperren **M** · Meldungen **XL** |

Verfassen: Text (Zeichenzähler 500, einstellbar), CW-Feld, Sichtbarkeit (Auswahl mit Text, nicht nur Symbol), Sprache, Bilder (≤ 4,
Alt-Text-Erinnerung vor dem Senden), Hinweis „wird föderiert“/„bleibt lokal“. Eine Hauptaktion je Ansicht („Senden“).
Beitrag: Name, Handle, Zeit (`<time>`), CW als Knopf „Mehr anzeigen“ (`aria-expanded`), Bilder mit Alt-Text, Aktionen Antworten ·
Boosten · Favorit · Lesezeichen · Mehr (Melden/Blockieren/Stumm/Link kopieren), Herkunft „von <host>“ sichtbar.
Design: GhostNode-Look (dunkel, Cyan/Gold, Theme „Warm“ optional), eigene Symbole/Emoji, keine Mastodon-Farben/-Formen/-Maskottchen.

**Barrierefreiheit:** Timeline als `role="feed"` mit `aria-setsize`/`aria-posinset`, jeder Beitrag `article` mit Überschrift; Tastatur
(j/k nächster/vorheriger, n verfassen, r antworten, b boosten, f Favorit – abschaltbar, angezeigt unter „?“); sichtbarer Fokus; Text ≥ 12 px,
Kontrast ≥ 4,5:1 in allen Themes; Trefferflächen ≥ 28 px / 44 px Touch; Reduce Motion (keine animierten Bilder ohne Klick), Reduce
Transparency; Zustände nie nur per Farbe; Alt-Text fehlt → sichtbarer Hinweis „ohne Bildbeschreibung“; Sprache je Beitrag als `lang`.
UI-Texte deutsch in `assets/i18n/site.tsv` (de/en/fr/ja), dann `php tools/i18n-build.php`.

---

## 14. Rechte

Vorhanden: `community.use` (posten/lesen), `community.admin` (Schalter, Sperren), `nexus.community` (Moderation). Neu nur:
`federation.moderate` (Server-Sperren, Meldungen weiterleiten) – oder in `community.admin` aufgehen lassen (Entscheidung, Vorschlag:
eigenes Recht, damit Moderation ohne System-Schalter möglich ist). RootAdmin: alles (Hauptregel), Audit bleibt.

---

## 15. Tests (nur Mocks)

- Netz: Test-Haken `$GLOBALS['__net_http']`/`__net_resolve` (vorhanden) – fremde Server als Fixtures, **selbst geschrieben nach Spezifikation**
  (kein Kopieren fremder Testdaten); Profile „mastodon-ähnlich“, „misskey-ähnlich“, „lemmy-Gruppe“, „mobilizon-Event“.
- Signaturen: Rundlauf signieren/prüfen, falscher Host, falscher Actor, alter Date, falscher Digest, Schlüsselwechsel, Wiederholung.
- SSRF: private/IPv6-in-IPv4/Weiterleitung/DNS-Rebinding (vorhanden ausbauen), Medien-Proxy kein offener Proxy.
- Sichtbarkeit: followers-only/direct nie in Outbox, Lokal/Föderiert, Suche, Feeds, OG, `api.php`; Zustellung nur an berechtigte Inboxen.
- Eingang: `ap_accept_reason()` Matrix (sensibel + Medien → verworfen, CW-Text → angenommen eingeklappt, gesperrter Host, stummer Host).
- Bereinigung: Skripte, Stil, `javascript:`-Links, Bidi, überlange Texte.
- Löschen: Delete rein/raus, Tombstone 410, Konto-Löschung, Aufbewahrung.
- Datenschutz: LGBTQIA+-Felder und VRChat-IDs nie im Ausgang (vorhandene Tests erweitern).
- Einhängepunkt-Test für das separate Dokument (nur: die Prüfstellen sind die einzigen Wege – Code-Suche im Test).
- Beide Datenbanken: volle PHP-Suite auf SQLite **und** MySQL/MariaDB (Lead), `server_root_test.sh`.
- Kompatibilität mit echten Servern nur durch den Lead mit Testkonten auf **eigenen** Instanzen (GhostSocials als Gegenstelle).

---

## 16. Etappen

Aufwand in Arbeitstagen inkl. Tests (grobe Schätzung, **unsicher** ±30 %). Routing nach CLAUDE.md: Sonnet Standard; **Opus** für
Signaturen, Inbox, SSRF, Medien-Proxy, Rechte, Sperren, Löschen (bauen **und** prüfen); Haiku für Texte/Übersetzung/Hilfe.

| Etappe | Inhalt | Aufwand | Abnahmekriterium |
|---|---|---|---|
| **E0** Grundlagen | `AP_SCHEMA 2` (Tabellen Abschn. 3, leer), Instanz-Actor, `ap_hosts`, Text-Bereinigung, Fixture-Satz, `ap_accept_reason()` als Gerüst (verwirft alles) | 3 | Suite grün auf SQLite + MySQL; bestehende 9.2-Tests unverändert grün; Instanz-Actor per WebFinger/Abruf gültig |
| **E1** Lokale Beiträge | Sichtbarkeit, CW, Sprache, Antworten, Boosts, Favoriten, Lesezeichen, Alt-Text; Timelines Start (lokal)/Lokal; Profil; Benachrichtigungen lokal; UI im Raster | 7–9 | Person ohne Föderation kann alles lokal; Leck-Test „followers/direct nie öffentlich“ grün; Barrierefreiheits-Check (Tastatur, Kontrast) bestanden |
| **E2** Ausgehend vollständig | Note mit to/cc je Sichtbarkeit, Erwähnungen, Hashtags, Antworten, Update/Delete/Tombstone, Announce/Like auf lokale Objekte, `featured`, Profilfelder, Erweiterungen Abschn. 4.4 | 5–6 | GhostSocials-Testkonto sieht: öffentlich, nur Folgende (nur als Follower), Direkt (nur erwähnt), CW eingeklappt, Bearbeitung, Löschung |
| **E3** Folgen + Eingang | Folgen nach außen (WebFinger-Suche), Accept/Reject, `ap_inq`, `ap_objects`, Start-/Föderiert-Timeline, Threads, fremde Profile, Antworten/Erwähnungen/Boosts/Favoriten rein, Benachrichtigungen, Medien-Proxy, Web-Push | 10–13 | Testkonto auf GhostSocials ↔ GhostCommunity: folgen beidseitig, Unterhaltung über 3 Ebenen, Boost/Favorit sichtbar, Medien nur über Proxy (CSP unverändert), sensible Medien im allgemeinen Bereich verworfen |
| **E4** Moderation | Server-Sperren (suspend/silence/reject_media), Konto-Sperren je Person/global, Meldungen rein (fremde Objekte) und raus (Flag), AutoMod/Filter, Admin-Ansicht Föderation, Rate-Limits | 5–6 | gesperrter Host: 0 Zustellungen, 0 gespeicherte Objekte, Follows getrennt; Meldung landet als Flag beim Gegenserver (Mock) ohne Namen der meldenden Person; alles im Audit |
| **E5** Clubs als Gruppen | Group-Actor, Abo, Announce-Verteilung (FEP-1b12), Beiträge von außen (optional), Club-Moderation | 5–7 | Gruppen-Beitrag erscheint bei fremdem Abonnenten (Mock + GhostSocials); nicht gelistete/Mitglieder-Inhalte nie im Ausgang (Test) |
| **E6** Events | Event raus (inkl. Update/Absage), Event rein von gefolgten Gruppen in Kalender-Ebene, Join/Leave nur bei dokumentierter Gegenstelle | 3–5 | Absage kommt beim Mock-Abonnenten als Update/Delete an; fremde Events nur lesend sichtbar |
| **E7** Abschluss | Aufbewahrung/Bereinigung, Export, Umzug (Move/alsoKnownAs), Lasttest (50 000 Objekte, 5 000 Follower), optional `ap_home`, Hilfe/Datenschutz-Texte, i18n, README/Changelog | 4–6 | Lastziele Abschn. 12 erreicht; Löschung eines Kontos erzeugt Delete an alle Hosts und leert lokale Daten; Hilfe vollständig |
| (separat) | Teil nach dem nicht öffentlichen Dokument | – | – |

**Gesamt jugendfreier Teil: ca. 42–55 Tage.** Parallel möglich: E1-UI (Sonnet) neben E0/E2-Protokoll (Opus); E5/E6 nach E3.
Optional später (nicht geplant): Mastodon-Client-API-Teilmenge (Apps wie Tusky/Ivory), Relays, Umfragen erstellen, Zitate.

---

## 17. Risiken

1. **Kompatibilität:** jede Software deutet ActivityPub anders (Adressierung, Signaturen, Gruppen). Gegenmittel: Fixtures je Software,
   Tests mit GhostSocials, „unbekannt = verwerfen“, Kompatibilitätsliste in der Hilfe.
2. **Nicht gekennzeichnete Inhalte von außen:** fremde Server kennzeichnen Erwachseneninhalte nicht immer. Gegenmittel: Server-Sperren
   (`reject_media`/`suspend`), Meldungen, AutoMod, Medien erst nach Klick bei unbekannten Hosts (Option); Restrisiko bleibt.
3. **Last/Missbrauch:** Inbox-Fluten, Spam-Konten, sehr große Threads. Gegenmittel: Einreihen statt sofort verarbeiten, Budgets, Rate-Limits,
   Host-Zustand.
4. **Datenschutz:** einmal föderierte Inhalte sind nicht sicher löschbar (nur Bitte per Delete). Klarer Hinweis beim Opt-in.
5. **Doppelung mit GhostSocials:** zwei Identitäten verwirren. Gegenmittel: Empfehlung 1.3, Wiedervorlage nach E4.
6. **Aufwand:** größtes Einzelprojekt der Webseite neben GhostVoice Web; Etappen sind einzeln nutzbar (E1 ohne Föderation, E2 nur ausgehend).
7. **Rechtliches** (Impressum/Moderationspflichten nach DSA für Hosting-Dienste, Meldewege): **unsicher**, vor E3 klären.

---

## 18. Entscheidungen der Besitzerin

1. GhostSocials: behalten neben GhostCommunity (Empfehlung), später abschalten (C) oder Brücke (B)?
2. Föderations-Modus jugendfrei: offen mit Sperrliste (Empfehlung) oder nur mit Freigabeliste?
3. Aufbewahrung fremder Inhalte (Vorschlag 60 Tage ohne Interaktion) und Medien-Proxy-Grenze (Vorschlag 5 GB, 14 Tage).
4. Vierte Sichtbarkeit „nicht gelistet“ (öffentlich, aber nicht in Lokal/Föderiert) zusätzlich anbieten? (Vorschlag ja, kostet wenig.)
5. Favoriten von außen: Actor speichern (Liste „wer hat favorisiert“, wie Mastodon) oder weiter nur zählen (Hash, datensparsam)?

### 18.1 Entschieden (Besitzerin, 2026-12-20)

1. **GhostSocials (Mastodon) bleibt neben GhostCommunity bestehen (Weg A, Empfehlung).** Kein Abschalten, keine Brücke; beide föderieren wie zwei normale Server; Verlinkung/Umzug nur auf Wunsch der Person (E7). GhostPictures (Pixelfed) bleibt ebenfalls.
2. **Offen mit Sperrliste** (jugendfrei).
3. **Aufbewahrung:** fremde Beiträge ohne Interaktion 60 Tage, Medien-Proxy höchstens 5 GB, je Datei 14 Tage.
4. **„Nicht gelistet“** als vierte Sichtbarkeit: ja.
5. **Favoriten von außen:** Actor wird gespeichert (Liste „wer hat favorisiert“).
6. **Eigenes Recht `federation.moderate`** (Server-Sperren, Meldungen weiterleiten) neben `community.admin`.
   Allgemeine Sperrliste: nicht öffentlich.
7. **18+-Server (neu):** Server, die 18+-Inhalte verbreiten, kommen auf eine eigene Liste „🔞 18+-Server“ (Stufe `adult`):
   - Für den allgemeinen Bereich wirken sie wie `suspend` (nichts rein, nichts raus, keine Follows) – jugendfreie Föderation bleibt sauber.
   - Die Liste selbst ist „öffentlich“, aber **nur hinter dem 18+-Tor** (`v18_allowed`, Hebel-Stufe, Panik): Verified 18+ sehen sie
     als eigene Seite; für alle anderen steht nichts davon im HTML, nicht in Suche, Feeds, OG, API, Föderation oder site-dict.js.
   - Pflege mit `federation.moderate` **und** eigenem Verified 18+ (sonst nur Hinzufügen per Host ohne Anzeige der Liste).
   - Ob Verified 18+ später Inhalte dieser Server sehen dürfen, gehört zum nicht öffentlichen 18+-Teil (separates Dokument) – nicht hier.

### 18.2 Ergänzungen der Besitzerin (2026-12-20)

**A. 18+-Kennzeichnungspflicht.** Wer Erwachsenes zeigt, muss es als 18+ markieren.
- Datenmodell (E0): Spalte `adult` (0/1, Standard 0) an `comm_posts`, `comm_media` und `comm_collections`; additiv.
- Beitragsformular (E1): deutlicher Schalter „🔞 18+-Inhalt“ – nur sichtbar für Autorinnen/Autoren, die selbst das 18+-Tor bestehen; alle anderen können nichts als 18+ posten.
- Vor dem Absenden fragt eine Heuristik (Schlüsselwörter, Hashtags, „sensibel“-Markierung von Medien) „Ist das 18+? Dann markieren – Pflicht“.
- Markierte Beiträge werden nur hinter dem 18+-Tor gerendert und im allgemeinen Bereich **nie** föderiert (Regeln 4/5, Prüfstelle `ap_post_reason()`).
- Nicht markierte Erwachseneninhalte = Regelverstoß: Meldegrund „nicht als 18+ markiert“; Moderation (mit eigenem Verified 18+) setzt die Markierung (Audit) oder entfernt; Wiederholung → vorhandener Sperr-Ablauf.
- Der Pflichtsatz kommt in E1 in die Community-Regeln (Regel-Zentrale).
- Eingehend: fremde Beiträge mit „sensibel“ und Medien werden im allgemeinen Bereich weiter verworfen (Regel 4).

**B. „Mix aus Pixelfed und Mastodon“ – etwa halb übernommen, halb eigener Code (Besitzerin 2026-12-20, endgültig).** Mastodon-artiges Microblogging (siehe oben) **plus** Pixelfed-artige Foto-Funktionen. Etwa die Hälfte darf aus Mastodon **und** Pixelfed angepasst werden, die andere Hälfte ist eigener Code.
- **Pixelfed (PHP):** direkt anpassen.
- **Mastodon (Ruby):** Logik nach PHP portieren; eine Portierung ist ein abgeleitetes Werk und hat dieselben Lizenzpflichten.
- **Vorher prüfen:** die genaue Lizenz beider Projekte (AGPL-3.0-only oder -or-later; beide gelten mit AGPL-3.0-only dieses Repos als verträglich) – **unsicher, bis geprüft**; das Ergebnis wird hier in diesem Abschnitt festgehalten (Version/Commit, Lizenz, Datum).
- **Pflichten für jeden übernommenen oder portierten Teil:** Copyright-Zeile + SPDX-Kennung direkt daneben, Herkunftskommentar (Projekt, Dateipfad, Version/Commit), Eintrag in den Drittanbieter-/Lizenz-Hinweisen des Repos, verstanden und getestet wie eigener Code (CLAUDE.md „Open-source code“).
- **Kandidaten zum Portieren** (gut getestete Logik): HTTP-Signaturen, Inbox-Prüfung, SSRF-Schutz, Medien-Proxy – dennoch immer von Opus geprüft (Sicherheit).
- **E0:** nichts davon übernommen; alles in E0 ist eigener Code nach den öffentlichen Spezifikationen.

| Funktion | Etappe |
|---|---|
| Foto-Beiträge mit bis zu 10 Bildern, Alt-Text-Abfrage (Pflichtfeld-Hinweis) | E1 |
| Profil: Foto-Raster neben der Listenansicht | E1 |
| Alben/Sammlungen (lokal; später als Collections föderiert) | E1/E2 |
| Bildorientiertes „Entdecken“-Raster | E3 |
| Einfache Filter/Zuschneiden beim Hochladen | E7 (optional) |
| Stories | später, nicht geplant |

E0-Datenmodell dafür: `comm_media` erhält `post_id`, `sort`, `w`, `h`, `alt`, `focus`, `blurhash`, `adult`; neu `comm_collections` und `comm_collection_items` (Datenbank „vrchat“, additiv, leer).

**C.** GhostSocials (Mastodon) **und** GhostPictures (Pixelfed) bleiben bestehen; es gibt keine Entscheidung, eines davon abzuschalten.

**D.** Anbindung von GhostStrip: nur hinter dem 18+-Tor, lokal (nie über die öffentliche Föderation); Ausgestaltung im nicht öffentlichen 18+-Teil.
