# GhostSocial API – Konzept

Stand: 2026-12-04 · Zweig `work/socialapi-konzept` · Code: `server/socialapi/` · Betrieb: `ghostnode socialapi …` (siehe `server/ROOTSERVER.md`)

Ein zentraler Dienst, der fremde Plattformen (Reddit, Bluesky, Mastodon, YouTube, X, später weitere) über **eine** interne
Schnittstelle mit Zwischenspeicher anbietet. Nexus (App + Nexus Web/Pulse), die Webseite und der Discord-Bot binden dann nur noch
diesen einen Dienst an – nicht mehr jede Plattform einzeln.

**Rechtsregel der Besitzerin (2026-12-04, wörtlich):** „Du darfst alles einbauen solange es nicht rechtlich illegal ist wenn was
grauzone ist nur für mich“. Daraus folgt für jede Quelle genau eine von drei Einstufungen:

| Einstufung | Bedeutung | Technik |
|---|---|---|
| **offiziell (für alle)** | dokumentierter, erlaubter Zugang | Standardweg, kein besonderes Recht |
| **Grauzone (nur Besitzerin)** | nicht strafbar, aber gegen Nutzungsbedingungen oder ungeklärt | aus; eigener Schalter je Anbieter; nur Schlüssel mit Recht `grauzone` (nur RootAdmin-Sitzungen der Webseite); nie für normale Konten, Öffentlichkeit, Bot-Server oder Apps |
| **nicht** | rechtswidrig oder technisch nicht sauber möglich | wird nicht gebaut |

Das ist dasselbe Muster wie bei Iwara (`nsfw_provider_on()` in `inc/modules/nsfw.php`: aus, bis es eine Erlaubnis gibt; bis dahin nur
RootAdmin). Dieses Dokument ist keine Rechtsberatung; wo etwas nicht geprüft werden konnte, steht **unklar**.

---

## 1. Ist-Stand bei GhostNode

| Bereich | Wo | Wie es heute läuft |
|---|---|---|
| **Nexus Pulse** (App + Nexus Web + Widget + Web-API) | `nexuspulse.php`, `inc/modules/nexuspulse.php`, Aufrufer: `inc/modules/nexusweb.php`, `inc/modules/webapi.php`, `widgets/nexus/widget.php` | Reddit über die offizielle API (`REDDIT_CLIENT_ID`/`REDDIT_CLIENT_SECRET`, App-Token in der Einstellung `np_reddit_tok`). Ohne Schlüssel über **Open RSS** (`openrss.org/feed/www.reddit.com/r/<sub>`, `OPENRSS_TOKEN`) – nur „neu“, keine Kommentare. 10 Minuten Datei-Zwischenspeicher (`data/cache/pulse_*.json`). Subreddit-Liste in der Einstellung `np_subs` (höchstens 12, je Eintrag `adult`/`enabled`). 18+-Subreddits nur mit Nexus-Konto, Verified 18+ und NSFW an (`nx_nsfw_allowed`). Öffentlicher RSS-Ausgang `nexuspulse.php?rss=<schluessel>` nur für Nicht-18+. Dazu VRChat-News von Steam. |
| **Bot: RSS-Auto-Posts** | `node_discord/website.js` (`rssParse`, `runAutoposts`), `netsafe.js` | Jede Person mit Recht trägt eine Feed-Adresse ein; eigener RSS/Atom-Leser, Abruf über `safeFetch` (keine internen Adressen). Reddit kommt heute nur über den öffentlichen Pulse-RSS-Ausgang der Webseite in den Bot. Kein `/reddit`, kein X. |
| **Bot: Bilder und 🔞** | `website.js` (`/bild`, 🔞 ***), `adult.js` | Bilder holt nicht der Bot, sondern die Webseite (`siteCall('img_random')` → `inc/modules/botapi.php` → `inc/modules/nsfw.php`). Alles 18+ läuft durch das eine Tor in `adult.js` (Not-Aus der Webseite, Server-Schalter, altersbeschränkter Kanal, Verified 18+). |
| **Webseite: Bild-Quellen** | `inc/modules/nsfw.php` | Anbieterliste (e621/e926, Danbooru, Gelbooru, Rule34, Yande.re, Konachan, waifu.im, waifu.pics, Iwara). Iwara ist das Vorbild für „Grauzone – nur Besitzerin“. |
| **Webseite: Bild-Quelle „Reddit“ (9.7)** | `inc/modules/nsfwreddit.php`, `nsfw.php` | `GET /v1/reddit/bulk/<subreddit>/<sort>?limit=100[&nsfw=1]` je Subreddit aus der eigenen Liste (Einstellung `nsfw_reddit_<uid>`), Seiten werden auf der Webseite geschnitten, kein Zwischenspeicher auf der Webseite; Freigabe wie unten (9.8); Not-Aus ⇒ nichts; nie Bot/Discord. Tests: `tools/tests/nsfw_reddit_test.php` |
| **Webseite: Quellen „RedGIFs“ und „X“ (9.8)** | `inc/modules/nsfwsocial.php`, `nsfwredgifs.php`, `nsfwx.php`, `nsfw.php` | 🔞 *** – Freigabe je Quelle aus `GET /v1/providers` (`access`), Besitzerin mit ihrem Schlüssel, alle anderen nur bei `alle` mit dem normalen Schlüssel; Medien nur von genau erlaubten Rechnern direkt vom Anbieter, CSP `media-src` nur für diese. Tests: `tools/tests/nsfw_redgifs_test.php`, `nsfw_x_test.php`, `nsfw_social_page_test.php` |
| **Mastodon** | Rolle `social` (`# >>> gn-mastodon` im Root-Script) | Eigener Server `social.<domain>` (Container, nur `127.0.0.1:18095/18096`, außen nginx). Die Webseite spricht zusätzlich selbst ActivityPub (`ap.php`, `fed.php`). |
| **Dienste auf dem Root-Server** | `server/ghostnode-root.sh` | Node-Dienste (Bot, `nexus-live`, `hyperate-relay`) laufen als systemd-Units aus `write_unit` (eigener Systembenutzer je Dienst, Code root-eigen, `ProtectSystem=strict`), nur auf `127.0.0.1` (Ports 18091–18098), nginx ist der einzige Weg nach außen. Geheimnisse in `/etc/ghostnode/*.env` (0600/0640), nie im Git. Node.js 22 (NodeSource). Optionale Rollen als herauslösbare Blöcke `# >>> gn-…` mit eigener Mock-Testdatei. |
| **Webseite ↔ Bot** | `node_discord/siteapi.js`, `botapi.php`, `inc/modules/botlink.php` | Beide Richtungen signiert: HMAC-SHA256 über den rohen JSON-Text, Schlüssel aus `BOT_SSO_SECRET` abgeleitet (`botapi-v1` / `siteapi-v1`), Zeitstempel ± 120 s, Einmal-Nummer. Der 18+-Not-Aus ist die Einstellung `discord_nsfw_off` (`botlink_nsfw_set`). |

**Schwachstellen heute:** Reddit hängt an einem Zugang, den es nicht gibt (App-Anmeldung der Besitzerin scheiterte mit „Max clients have
been reached“) und an Open RSS, dessen Bedingungen das Weitergeben verbieten (siehe 3.1). Jede Stelle (Pulse, Bot, Bild-Quellen) hat
eigenen Abruf, eigenen Zwischenspeicher und eigene Fehlerbehandlung. X, Bluesky, YouTube und Pixiv gibt es gar nicht.

---

## 2. Lawliet als Vorlage für die Idee

Quelle: `github.com/Aninoss/lawliet-bot`, Stand `bd86137` (2026-12-03), gelesen am 2026-12-04. **Lizenz: GPL-3.0** (`LICENSE`).
Es wurde nichts übernommen – nur gelesen, um die Idee zu verstehen. GPL-3.0-Code dürfte ohnehin nicht in unsere AGPL-3.0-only-Dienste
kopiert werden, ohne dessen Bedingungen zu erfüllen; die eigene Umsetzung unten hat andere Wege, andere Namen und ein anderes Modell.

**Belegt (mit Datei):**

| Tatsache | Datei |
|---|---|
| Der Bot spricht einen externen Dienst „WEBCACHE“ über `http://<host>:<port>/api/<pfad>` an und schickt den Wert von `WEBCACHE_AUTH` unverändert im Kopf `Authorization`. | `src/main/java/core/restclient/RestClient.java` |
| Umgebungsvariablen: `WEBCACHE_HOST` (durch Komma getrennte Liste), `WEBCACHE_HOST_LOCAL`, `WEBCACHE_PORT`, `WEBCACHE_AUTH`. Ohne sie startet der Bot nicht. | `RestClient.java`, `AGENTS.md` |
| Mehrere Webcache-Rechner: der Zielrechner wird je Anfrage über Consistent Hashing aus einem Schlüssel gewählt (z. B. Subreddit-Eingabe) – gleiche Anfrage landet auf demselben Rechner. | `src/main/java/core/restclient/DistributedRestClients.java` |
| Reddit: `GET reddit/single/{guildId}/{nsfwAllowed}/{subreddit}/{orderBy}` liefert ein JSON-Objekt (ein Beitrag) oder etwas anderes (= nichts); `GET reddit/bulk/{subreddit}/{orderBy}` liefert ein JSON-Feld; HTTP 5xx gilt als Fehler. Sortierung fehlt → `hot`. | `src/main/java/modules/reddit/RedditDownloader.java` |
| Autovervollständigung: `GET reddit_autocomplete/{query}` → Feld aus `{name, subscribers, nsfw}`. | `RedditAutoComplete.java`, `SubredditAutoComplete.java` |
| Beitragsmodell des Bots: `id, title, author, redditUrl, contentUrl, subreddit, mediaUrls[], thumbnail, description, flair, score, comments, nsfw, instant`. | `src/main/java/modules/reddit/RedditPost.java` |
| RedGifs-Links löst der Bot selbst auf (HTML-Seite über `cached_proxy`, `og:video`). | `RedditDownloader.java`, `core/internet/HttpCache.java` |
| Weitere Webcache-Pfade: `cached_proxy` (GET/POST), `random`, `pixiv_single`, `pixiv_bulk`, `pixiv_autocomplete/…`, `booru_v2`, `booru_autocomplete/…`, `twitch/{name}`. | `HttpCache.java`, `RandomPicker.java`, `modules/pixiv/*`, `modules/porn/*`, `modules/twitch/TwitchDownloader.java` |

**Nicht bekannt (der Webcache-Server liegt nicht im Repo – nichts davon wird hier erfunden):**
wie er Reddit, Pixiv oder Booru-Seiten tatsächlich abruft (offizielle API, Konto, Scraping), welche Zugangsdaten er nutzt, wie und wie
lange er zwischenspeichert, wozu `guildId` in `reddit/single` dient (vermutlich „schon gezeigt“ je Server – **unklar**), wie er mit
gelöschten Beiträgen umgeht, seine Grenzen und seine Lizenz.

**Was wir als Idee mitnehmen:** ein Dienst vor allen Plattformen, einheitliches Beitragsmodell, Autovervollständigung als eigener
Endpunkt, 18+-Kennzeichen im Modell. **Was wir anders machen:** versionierte Pfade nach Anbieter und Art (`/v1/<anbieter>/<art>/…`),
Schlüssel je Aufrufer mit Rechten statt eines gemeinsamen Geheimnisses, 18+ als Recht des Schlüssels statt als Pfadteil, kein
allgemeiner „cached_proxy“ (wäre ein offenes Tor für Abrufe beliebiger Adressen), ein Rechner mit geteiltem Zwischenspeicher statt
Consistent Hashing.

---

## 3. Plattformen

Geprüft am 2026-12-04. „Quelle“ nennt, was an dem Tag tatsächlich abgerufen werden konnte; alles andere ist als *aus Vorwissen* oder
**unklar** markiert und muss vor dem Einschalten von der Besitzerin gegengelesen werden.

### 3.1 Reddit

| Punkt | Stand |
|---|---|
| Zugang | **Data API** mit OAuth2 (`oauth.reddit.com`). Für reines Lesen reicht ein App-Token (`client_credentials`). |
| Anmeldung | Neue Apps brauchen laut „Responsible Builder Policy“ einen genehmigten Antrag; die Selbstbedienung ist eingeschränkt. Die Besitzerin bekam bei der App-Anlage „Max clients have been reached“. Offizielle Seiten (`support.reddithelp.com/hc/en-us/articles/16160319875092`, `redditinc.com/policies/data-api-terms`) waren von hier nicht abrufbar (403/gesperrt) – Wortlaut **unklar**, Angaben aus Sekundärquellen. |
| Grenzen | 100 Anfragen/Minute je OAuth-Client (Mittel über 10 Minuten) – Sekundärquellen, *aus Vorwissen* bestätigt. Aussagekräftiger `User-Agent` Pflicht. |
| Kosten | kostenlos für nicht kommerzielle Nutzung in diesem Rahmen; kommerziell nur mit Vertrag. |
| Zwischenspeichern | Gelöschte/entfernte Inhalte müssen auch bei uns verschwinden (*aus Vorwissen*, Data API Terms; genaue Frist **unklar**, eine Sekundärquelle nennt 48 Stunden als Empfehlung). Umsetzung: kurze Laufzeiten (≤ 10 Minuten), Einzelabruf liefert `410`, Eintrag wird gelöscht. |
| 18+ | Feld `over_18` je Beitrag und Subreddit. Reddit hat 2023 angekündigt, sexuell explizite Inhalte über die Data API einzuschränken (*aus Vorwissen*); ob ein App-Token 18+-Subreddits heute liefert, ist **unklar** → auf dem Server ausprobieren. |
| **Einstufung** | **offiziell (für alle)** – sobald es Zugangsdaten gibt. |

**Open RSS als Ersatz** (`openrss.org/terms`, abgerufen 2026-12-04): „You agree not to use any of our services for commercial
purposes.“ und nicht erlaubt ist „Redistributing our feeds on applications, chatrooms, platforms, or websites“; gedacht für
„using the service exclusively for your own individual purposes“. Genau das (Weitergabe an App, Webseite, Discord) macht ein
gemeinsamer Zwischenspeicher. → **Grauzone (nur Besitzerin)**, bis Open RSS die Nutzung schriftlich erlaubt (Kontaktseite
`openrss.org/contact`; ob der per E-Mail vergebene Token schon eine Erlaubnis für diesen Zweck ist, ist **unklar**).
Schalter `SOCIALAPI_REDDIT_OPENRSS`: `aus` · `besitzerin` (Vorgabe). **Einen Modus „alle“ gibt es nicht** (Entscheidung der Besitzerin, 2026-12-04: Grauzone bleibt privat).
**Hinweis:** der heutige Pulse-Weg über Open RSS (seit 9.6, auch der öffentliche RSS-Ausgang) fällt unter dieselbe Klausel. Er wurde
hier nicht verändert – das ist eine Entscheidung der Besitzerin (Abschnitt 7).

**Anonymes `reddit.com/…/.json` vom Server:** Reddit sperrt das häufig für Server-Adressen (403/404, siehe Kopf von
`nexuspulse.php`). Der Anbieter `reddit-direkt` (Abschnitt „Webcache für Reddit“) ruft es trotzdem einzeln, höflich und nur für die
Besitzerin ab (Grauzone: Verstoß gegen die API-Bedingungen, aber keine Umgehung einer Sperre). **Wird er gesperrt, pausiert er** –
Umgehen (Proxys, wechselnde Kennungen/Adressen) wäre das Unterlaufen einer technischen Sperre → **nicht**, und ist nicht eingebaut.

### 3.2 X (früher Twitter)

| Punkt | Stand |
|---|---|
| Zugang offiziell | X API v2 (`api.x.com/2`), App-Bearer-Token. |
| Kosten | `docs.x.com/x-api/getting-started/pricing` (abgerufen 2026-12-04): nur noch **Bezahlen nach Verbrauch** – Guthaben vorab, kein Abo, kein Mindestumsatz; **0,005 $ je gelesenem Beitrag**, 0,001 $ für eigene Daten; Obergrenze 3 Mio. gelesene Beiträge je Abrechnungsmonat. Preis für gelesene Profile dort nicht genannt – **unklar**. |
| Zwischenspeichern | Auf X gelöschte Beiträge müssen zeitnah auch bei uns verschwinden; Anzeige mit Link zum Original (*aus Vorwissen*, Developer Agreement/Display Requirements; heute nicht abrufbar – **unklar**). Umsetzung: Laufzeit ≤ 1 Stunde, kein Dauerarchiv. |
| 18+ | Feld `possibly_sensitive`. |
| **Einstufung offiziell** | **offiziell (für alle)** – kostet Geld; deshalb mit hartem Tagesbudget (`SOCIALAPI_X_DAILY_READS`, Vorgabe 200 ≈ 1 $/Tag) und langen Laufzeiten. Freigabe `SOCIALAPI_X` (`ghostnode socialapi x an|aus|besitzerin|alle`), Vorgabe **besitzerin**, weil es Geld kostet. |
| Hashtags (9.8) | `GET /v1/x/search?type=hashtags&q=<tag tag …>&source=<sprache>&cursor=` → `tweets/search/recent` mit `(#a OR #b) has:media -is:retweet [lang:xx]`; je Hashtag `^[\p{L}\p{N}_]{1,60}$`, höchstens 10, Abfrage ≤ 512 Zeichen; `max_results` 10–25, Seiten über `next_token`; Medien aus `includes.media` (Fotos, Video-Fassungen aus `variants`: mp4 ≤ 2,5 Mbit/s + kleinere + HLS). Laufzeit 30 min, gleiche Liste (sortiert, ohne #) = ein Eintrag für alle. |
| Budget | Vor jedem Abruf wird die volle Seitengröße unter einer Sperre reserviert (gleichzeitige Anfragen überziehen nie), danach nur Geliefertes verbucht; Fehler ⇒ nichts. Mehrere Worker: fester Anteil je Worker (`SOCIALAPI_WORKER_SLOT`). Gezählt werden gelesene Beiträge; ob X mitgelieferte Profile (`expansions=author_id`) extra berechnet, ist **unklar**. |
| Inoffiziell (interne GraphQL-Schnittstelle, Gast-Token, Konto-Cookies; Nitter siehe 3.2b) | Die Nutzungsbedingungen verbieten Crawlen/Scrapen ohne schriftliche Zustimmung und enthalten eine Vertragsstrafe (15 000 $ je 1 000 000 abgerufene Beiträge in 24 Stunden) – `x.com/en/tos` war nicht abrufbar (402), Angaben aus Sekundärquellen (Knight Institute, The Register). Fast alles liegt hinter einer Anmeldung; ohne Konto geht kaum etwas, mit Konto riskiert man die Sperre des Kontos. Öffentlich sichtbare Daten abzurufen ist nach unserem Verständnis in Deutschland nicht strafbar, solange keine Zugangssicherung überwunden wird (§ 202a StGB) – das Umgehen der Anmeldeschranke oder technischer Sperren wäre genau das. → **Grauzone (nur Besitzerin)** für das, was ohne Anmeldung öffentlich ist; alles mit Umgehung **nicht**. Interne Schnittstelle, Gast-Token, Konto-Cookies: **nicht gebaut**. Nitter-RSS: seit 2026-12-07 auf ausdrücklichen Wunsch der Besitzerin für sie selbst gebaut (Abschnitt 3.2b). |
| Kostenlose offizielle Alternative | oEmbed (`publish.x.com/oembed?url=…`, dokumentiert, ohne Schlüssel): liefert zu **einer** Beitragsadresse Autor und Einbett-HTML. Reicht für „Link schön anzeigen“, nicht für Feeds. Für Phase 2 vorgemerkt. |

### 3.2a X über FxTwitter (9.8)

| Punkt | Stand |
|---|---|
| Zugang | `api.fxtwitter.com` – öffentliche JSON-API des MIT-Projekts FxEmbed (`github.com/FxEmbed/FxEmbed`, Doku `docs.fxembed.com`), ohne Anmeldung, ohne Schlüssel. Wege: `/2/profile/<name>`, `/2/profile/<name>/statuses?count=&cursor=`, `/2/profile/<name>/media`, `/2/status/<id>`; `/2/search` antwortet 503 (abgeschaltet) → keine Suche. Antwortform am 2026-12-05 einmal für ein öffentliches, jugendfreies Konto geprüft. |
| Medien | Fotos `pbs.twimg.com`, Videos/GIFs `video.twimg.com` (mp4 und HLS). |
| 18+ | Feld `possibly_sensitive`; fehlt es, gilt der Beitrag als 18+. Ob 18+-Medien überhaupt geliefert werden, ist **unklar** (nicht prüfbar). |
| **Einstufung** | **Grauzone** (Dritter, der X ohne offizielle API ausliest). Anbieter `fxtwitter`, Vorgabe `besitzerin`; `alle` nur auf ausdrücklichen Wunsch der Besitzerin. |

### 3.2b X über Nitter-RSS (Grauzone, nur Besitzerin – 2026-12-07)

**Entscheidung:** Bis 2026-12-06 stand hier „kein Nitter“ als bewusste Entscheidung (Nutzungsbedingungen von X, unzuverlässige Instanzen).
Am **2026-12-07** hat die Besitzerin Nitter **ausdrücklich als Grauzone für sich selbst** gewünscht, weil X keinen kostenlosen Lesezugang
mehr hat und die offizielle API je Beitrag kostet. Darum gibt es den Anbieter `nitter` – nur für sie, Vorgabe aus.

| Punkt | Stand |
|---|---|
| Zugang | RSS fremder Nitter-Instanzen (Liste `SOCIALAPI_NITTER_INSTANCES`, höchstens 10 Rechnernamen, immer https; `ghostnode socialapi nitter instanzen a.example,b.example`). Keine Anmeldung, keine Umgehung: nur die RSS-Wege, die eine Instanz selbst anbietet. |
| Wege (belegt aus dem Nitter-Quelltext, github.com/zedeus/nitter, gelesen 2026-12-07) | `/<name>/rss`, `/<name>/media/rss` (Reiter einzeln abschaltbar ⇒ 403, dann `/<name>/rss` nur mit Medien), `/search/rss?f=tweets&q=<text>&f-media=on&e-nativeretweets=on` (q ≤ 200 Zeichen), nächste Seite `?cursor=` aus dem Antwortkopf `Min-Id`; 404 = Konto unbekannt/gesperrt; RSS-Wege je Instanz abschaltbar (403). |
| Unsicher | wie viele Instanzen RSS noch ausliefern; Bot-Schutzseiten vor Instanzen (200 mit HTML ⇒ als Fehler gewertet); ob Cursor zwischen Instanzen gelten; Videos gibt RSS nur als Vorschaubild. Nicht live geprüft – Tests nur mit nachgebildeten Antworten. |
| Leser | eigener, strenger RSS-Leser nur für `item/title/link/guid/pubDate/description/dc:creator`: höchstens 2 MB und 100 Einträge, nur die fünf XML-Entitäten + Zahlen (keine Expansion), DTD/`<!ENTITY>`/Verarbeitungsanweisungen ⇒ abgelehnt, Zeitlimit 10 s, keine Weiterleitungen. Kein HTML wird weitergegeben: Text über `htmlToText`, Medien nur als geprüfte Adressen. |
| Medien | Nitter-Proxy-Adressen (`/pic/…`, `/pic/orig/…`, `/pic/enc/…`, `/video/[enc/]<sig>/…`) werden auf die Originale zurückgeführt; erlaubt sind nur `pbs.twimg.com` (Bilder, Vorschaubilder) und `video.twimg.com` (GIF-mp4) – alles andere wird verworfen. So greift die Host-Allowlist des Bild-Proxys der Webseite. Zitate/Karten/Artikel (nach `<hr/>`) werden nicht übernommen. |
| 18+ | RSS hat **kein** Sensibel-Kennzeichen ⇒ jeder Beitrag `nsfw: true`, `platform.nsfw_known: false`. Ohne `adult=1` liefert der Dienst nichts; die Webseite fragt Nitter nur im NSFW-Modus der Medien-Seite (Inhalt ≠ „sicher“), im SFW-Modus nie (Regel „fehlende Angabe → verwerfen“). |
| Schonung | je Instanz höchstens 1 Abruf je 2 s (`SOCIALAPI_NITTER_INTERVAL_MS`, nie schneller), fehlgeschlagene Instanz (Fehler, Zeitüberschreitung, HTTP ≠ 200, kein RSS) 10 min zurückgestellt (`SOCIALAPI_NITTER_BACKOFF_MIN`), dann die nächste; Zwischenspeicher 15 min; Status je Instanz (letzter Erfolg/Fehler, Fehlercode) in `/v1/status` – ohne Konto- oder Suchnamen. |
| Rechte | Freigabe `SOCIALAPI_NITTER` = `aus` \| `besitzerin` (kein `alle`); zusätzlich nimmt der Dienst nur den Aufrufer `owner` (Besitzerin-Schlüssel der Webseite) – nie den Bot (auch nicht `BOTOWNER`), nie andere Aufrufer, nie Föderation. Webseite: nur RootAdmin-Sitzung mit ihrem Schlüssel, Not-Aus ⇒ aus. |
| Webseite | Quelle „𝕏 X“ der Medien-Seite (`inc/modules/nsfwx.php`): Konten und Hashtags wie bisher; Reihenfolge wählt die Besitzerin (Vorgabe „Nitter zuerst“ – greift nur mit Instanzen –, sonst FxTwitter/offizielle API), fällt die erste Quelle aus, kommt die zweite. Grauzonen-Hinweis, Instanzliste und Status nur für sie. Tests: `server/socialapi/test/nitter.test.js`, `tools/tests/nsfw_x_nitter_test.php`, `tools/tests/socialapi_root_test.sh`. |
| **Einstufung** | **Grauzone (nur Besitzerin)** – inoffiziell über fremde Instanzen, berührt die X-Nutzungsbedingungen (Crawlen/Scrapen ohne Zustimmung), unzuverlässig. Keine Aussage, dass es erlaubt ist; die Verantwortung trägt die Besitzerin. |

### 3.2c Eigene Nitter-Instanz (Grauzone, nur Besitzerin – 2026-12-07)

**Anlass:** Live-Prüfung am 2026-12-07 – alle öffentlichen Nitter-Instanzen blockieren Server-RSS (410/451/403, Bot-Schutzseiten).
Die Besitzerin hat entschieden: **eine eigene Nitter-Instanz auf ihrem Server, nur für sie.** Seit 2024 braucht Nitter echte X-Konten
(Sitzungs-Cookies) – deshalb ist auch die eigene Instanz **Grauzone** (X-Nutzungsbedingungen, X kann das Konto sperren) und nur mit einem
**Zweitkonto** gedacht, nie mit dem Hauptkonto.

| Punkt | Stand |
|---|---|
| Einrichtung | `ghostnode nitter install` (Modul `server/module/57-nitter.sh`, Block „gn-nitter“): Docker Compose mit dem offiziellen Abbild `zedeus/nitter` (AGPL-3.0, fest mit Commit-Tag **und** Digest) und Valkey (BSD-3-Clause, fest mit Tag + Digest); Dienst `ghostnode-nitter`, Container als eigener Benutzer `gn-nitter`, schreibgeschützt, ohne Capabilities. `ghostnode update` hält sie aktuell (nur wenn eingerichtet). |
| Netz | Nitter **nur `127.0.0.1:18100`** (kein nginx, kein vhost, keine Firewall-Regel); Valkey nur im internen Docker-Netz, ohne Port, ohne Speichern auf Platte. |
| Konto | `ghostnode nitter konto`: Cookies `auth_token` und `ct0` des X-Zweitkontos (Browser → Entwicklerwerkzeuge → Cookies von x.com) unsichtbar eingeben, optional ein Name zur Anzeige. Nie ein Passwort, nie argv, nie Bildschirm/Protokoll. Datei `/etc/ghostnode/nitter/sessions.jsonl` (0600 `gn-nitter`, Nitter-Format: eine JSON-Zeile je Konto, `{"kind":"cookie","auth_token":…,"ct0":…,"username":…}`), höchstens 10 Konten; `konto liste` zeigt nur Namen, `konto entfernen NR\|@NAME`. Nitter liest die Datei nur beim Start ⇒ automatischer Neustart. |
| GhostSocial API | Das Root-Script setzt `SOCIALAPI_NITTER_LOCAL='127.0.0.1:18100'` (und `SOCIALAPI_NITTER='besitzerin'`). Der Dienst prüft streng: nur genau `127.0.0.1:<Port 1024–65535>`, nicht der eigene Port. Die eigene Instanz wird **zuerst** gefragt, fremde Instanzen (`SOCIALAPI_NITTER_INSTANCES`) danach als Rückfall. Zurückgestellt wird sie nach einem Fehler nur 60 s (`SOCIALAPI_NITTER_LOCAL_BACKOFF_S`). |
| SSRF-Schutz | Unverändert für alles andere: nur öffentliche https-Rechner. **Eine** enge Ausnahme in `lib/upstream.js` („loopback“): `http://127.0.0.1:<Port>/…` wörtlich, nur für die Bremse `nitter`, nur der konfigurierte Port, ohne Zugangsdaten; Weiterleitungen dorthin laufen weiter durch die normale Prüfung (also verboten). Eigener Transport ohne DNS. |
| Gründe | Kein Konto ⇒ Nitter antwortet 429 „Instance has no auth tokens“ ⇒ Fehlercode `no_sessions`. Der Dienst gibt bei „nichts bekommen“ feste Gründe mit: `error.reason` = `local_no_sessions` \| `local_rate_limited` \| `local_offline` \| `local_error` \| `public_blocked` \| `all_paused`, `error.public` = Zustand der fremden Instanzen. Nitter selbst antwortet nie mit 410 – 410/451 fremder Instanzen gelten deshalb als Sperre, nicht als „nicht gefunden“. |
| Webseite | Medien-Seite (NSFW-Modus, nur Besitzerin): bei „Nichts gefunden“ eine Zeile „Warum: …“ mit Quelle und Grund (z. B. „Nitter: eigene Instanz ohne X-Konto – auf dem Server: ghostnode nitter konto; fremde Instanzen blockieren/zurückgestellt“). Andere Konten bekommen nie Gründe (sie erreichen Nitter ohnehin nie). Statustabelle zeigt „eigene Instanz (127.0.0.1:18100)“. |
| Medien | unverändert: Proxy-Adressen der Instanz (`http://127.0.0.1:18100/pic/…`) werden auf `pbs.twimg.com`/`video.twimg.com` zurückgeführt; die lokale Adresse erscheint nie in Beiträgen. |
| Unsicher | Abbild nicht live gestartet (Tests nur mit Attrappen); ob das Abbild mit fremder UID + `read_only` ohne Schreibzugriff läuft (laut Quelltext schreibt Nitter nichts auf Platte); wie schnell X Zweitkonten über Nitter sperrt. |
| Tests | `server/socialapi/test/nitter.test.js` (Konfiguration, SSRF-Ausnahme, echter lokaler Transport, Reihenfolge, Gründe), `tools/tests/nitter_root_test.sh`, `tools/tests/nsfw_x_nitter_test.php`. |
| **Einstufung** | **Grauzone (nur Besitzerin)** – X-Konto über eine inoffizielle Oberfläche; die Verantwortung trägt die Besitzerin. |

### 3.3 Pixiv

| Punkt | Stand |
|---|---|
| Zugang | Keine öffentliche, dokumentierte API für Dritte gefunden (im Regelwerk `policies.pixiv.net/en.html` kommt „API“ im gelesenen Teil nicht vor; **unklar**, ob es Partner-Zugänge gibt). Bekannt ist nur die nicht dokumentierte Schnittstelle der Handy-App (Anmeldung mit eigenem Konto). |
| Bedingungen | `policies.pixiv.net/en.html` (Fassung 2026-06-22, Art. 14; abgerufen 2026-12-04, nur die ersten 100 000 Zeichen): verboten sind u. a. „Mechanically or repeatedly performing large numbers of actions within a short period of time“ und übermäßige Last; die Marken-Richtlinie untersagt „Use of crawlers or other programs to aggregate works“. |
| 18+ | R-18 nur mit angemeldetem Konto und passender Einstellung. Bilder (`i.pximg.net`) lassen sich nur mit passendem Referer laden – ein Weiterreichen der Bilddateien wäre ein eigener Proxy für fremde Werke (Urheberrecht!) → **nicht**. |
| **Einstufung** | **Grauzone (nur Besitzerin)** für einzelne, sparsame Abrufe mit dem eigenen Konto; Sammeln/Spiegeln von Werken **nicht**. |
| **Umsetzung (2026-12-05, Entscheidung der Besitzerin „Weg A“)** | Anbieter `pixiv` mit dem Pixiv-Login der Besitzerin (Cookie `PHPSESSID`, empfohlen ein Zweitkonto) aus `/etc/ghostnode/socialapi-pixiv.env` (0600 root, nur über `ghostnode socialapi pixiv zugang [--stdin]`). Wege: die JSON-Wege der Webseite pixiv.net (Suche nach Schlagwörtern mit `mode=all|safe|r18`, `order=date_d|popular_d|date` – „beliebt“ braucht Premium, sonst neueste; Einzelwerk + Seiten; Werke einer Person; Ranglisten; Vorschläge). Nur der Besitzerin-Schlüssel, kein „alle“; höchstens 1 Abruf je 1,5 s (Vorgabe 2 s), Zwischenspeicher 15–60 min. Bilder laufen nur als Vorschau/Anzeige über den signierten Bild-Proxy der Webseite (Referer gesetzt, nur `i.pximg.net`, ohne Cookie, keine Weiterleitungen, Größengrenze) – nichts wird dauerhaft gespeichert. Ugoira: nur erstes Bild + Link. Die Galerie zeigt dazu einen Grauzonen-Hinweis. |

### 3.4 Bluesky (AT Protocol)

| Punkt | Stand |
|---|---|
| Zugang | Öffentliche AppView `https://public.api.bsky.app` (XRPC), ohne Anmeldung für öffentliche Daten: `app.bsky.actor.getProfile`, `app.bsky.feed.getAuthorFeed`, `app.bsky.feed.getPostThread`, `app.bsky.actor.searchActors(Typeahead)`. Doku: `docs.bsky.app` (leitet auf `bsky.network/docs` um; Seite ließ sich nicht auslesen – Aussagen aus Suchergebnis-Zitaten der offiziellen Doku: „Public endpoints which don't require authentication can be made directly against the public Bluesky AppView API“). |
| Grenzen | „generous rate-limits“, keine Zahl veröffentlicht; der öffentliche Rechner ist selbst zwischengespeichert und ausdrücklich für „public web“ gedacht. Eigene Bremse: 60 Abrufe/Minute. |
| Suche | `app.bsky.feed.searchPosts` ist als öffentlich dokumentiert, mehrere Berichte nennen aber 403 ohne Anmeldung bzw. von Rechenzentrums-Adressen – **unklar**. Der Dienst meldet dann sauber `provider_refused`; Ausweg in Phase 2: App-Passwort eines eigenen Kontos (offiziell vorgesehen). |
| Kosten | keine. |
| 18+ | Labels am Beitrag/Konto (`porn`, `sexual`, `nudity`, `graphic-media`) → `nsfw`. |
| **Einstufung** | **offiziell (für alle)**. |

### 3.5 Mastodon

| Punkt | Stand |
|---|---|
| Zugang | REST-API jeder Instanz (`docs.joinmastodon.org/methods/…`). Öffentlich ohne Anmeldung: `accounts/lookup`, `accounts/:id/statuses`, `statuses/:id`, `timelines/tag/:hashtag` – Doku (abgerufen 2026-12-04): „Public. Requires app token + `read:statuses` if the instance has disabled public preview.“ |
| Grenzen | je Instanz; üblich 300 Anfragen / 5 Minuten je Adresse (*aus Vorwissen*). Eigene Bremse: 60/Minute über alle Instanzen, Sicherung je Instanz. |
| Suche | ohne Anmeldung nur Konten und Hashtags; Volltext nur mit Token und nur, wenn die Instanz es anbietet. Für unsere eigene Instanz optional `SOCIALAPI_MASTODON_TOKEN`. |
| Bedingungen | je Instanz eigene Regeln; die API ist der vorgesehene Weg. Es werden nur `public`/`unlisted` weitergegeben – auch mit Token nie Follower-only oder Direktnachrichten. |
| 18+ | `sensitive` (+ `spoiler_text`) → `nsfw`. |
| **Einstufung** | **offiziell (für alle)**. Fremde Instanz = fremde Adresse → Abruf nur über den geprüften Weg (keine internen Netze, optional feste Liste `SOCIALAPI_MASTODON_HOSTS`). |

### 3.5a Eigene Dienste: GhostSocials und GhostPictures (2026-12-13)

Namensregel der Besitzerin: System = GhostNode, Dienste = Ghost{Dienst}. Zwei eigene Dienste sind feste Quellen der GhostSocial API (Anbieter-Kennungen `ghostsocials`, `ghostpictures`; gleiche Umsetzung wie Mastodon in `lib/providers/mastodon.js`, aber **nur ein fester Rechner**, nie ein anderer):

| Dienst | Anbieter | Rechner | Zugang |
|---|---|---|---|
| **GhostSocials** (eigenes Mastodon) | `ghostsocials` | `SOCIALAPI_GHOSTSOCIALS_HOST`, sonst `SOCIALAPI_MASTODON_DEFAULT` | wie Mastodon; Token `SOCIALAPI_GHOSTSOCIALS_TOKEN` oder (gleiche Instanz) `SOCIALAPI_MASTODON_TOKEN` |
| **GhostPictures** (eigenes Pixelfed v0.15.2, jugendfrei) | `ghostpictures` | `SOCIALAPI_GHOSTPICTURES_HOST` (das Root-Script setzt ihn aus `pixelfed.conf`) | Token `SOCIALAPI_GHOSTPICTURES_TOKEN` (Recht `read`) |

- Das Root-Script (`ghostnode socialapi install|update`) setzt die Rechner aus den eingerichteten Diensten; nur lesen, nur Öffentliches (`public`/`unlisted`), SFW, zwischengespeichert wie die anderen Anbieter. Quellen: `name` (Konto), `tag:wort`, `timeline:lokal` (öffentliche Zeitleiste der eigenen Instanz).
- **Pixelfed v0.15.2** (Quelle: `routes/api.php`, `app/Http/Controllers/Api/ApiV1Controller.php`, `ApiV2Controller.php` im Tag v0.15.2, nur gelesen): `accounts/lookup` ist offen; `accounts/{id}/statuses`, `statuses/{id}`, `timelines/public`, `timelines/tag/{tag}` und `v2/search` verlangen einen Token mit Recht `read` (Middleware `auth:sanctum,api`). Ohne Token liefert GhostPictures darum nur Profile; alles andere antwortet 501 mit Hinweis.
- **GhostStrip (die 18+-Pixelfed-Instanz „Darkroom“) ist nie eine Quelle.** 18+-Inhalte dürfen ihr Tor nicht verlassen – die API wird vom Bot, den Apps und vom Claude-Anschluss genutzt. `config.js` (`deniedHost`) sperrt Rechnernamen mit dem Namensteil darkroom/ghoststrip/strip/nsfw/adult/porn/18plus sowie alles in `SOCIALAPI_DENY_HOSTS` (das Root-Script trägt dort den Darkroom-Rechner aus `darkroom.conf` ein) – für GhostSocials, GhostPictures **und** Mastodon. Test: `server/socialapi/test/providers.test.js`.
- **GhostChat** (Matrix) ist später dran: noch nicht eingerichtet, Räume sind nicht öffentlich.

### 3.6 YouTube

| Punkt | Stand |
|---|---|
| Zugang | YouTube Data API v3 mit API-Schlüssel (Google Cloud, kostenlos). Ohne Schlüssel: der öffentliche Atom-Feed je Kanal `youtube.com/feeds/videos.xml?channel_id=UC…` (die letzten 15 Videos; von YouTube selbst für Abos/Push-Benachrichtigungen vorgesehen). |
| Kontingent | `developers.google.com/youtube/v3/determine_quota_cost` (abgerufen 2026-12-04): 10 000 Einheiten/Tag; `videos.list`, `channels.list`, `playlistItems.list` je 1 Einheit; `search.list` hat ein **eigenes Kontingent von 100 Aufrufen/Tag**. Eigene Bremse: 90 Suchen/Tag, Suchergebnisse 6 Stunden gespeichert. |
| Zwischenspeichern | Developer Policies (`developers.google.com/youtube/terms/developer-policies`, abgerufen 2026-12-04), III.E.4: gespeicherte API-Daten „for no longer than 30 calendar days“, danach löschen oder erneuern; Statistiken nicht länger als 30 Tage; angezeigt werden müssen „the most updated API Data available“. Umsetzung: Laufzeit höchstens 24 Stunden, nichts überlebt 30 Tage. |
| Pflichten des Aufrufers | III.A: Link auf die YouTube-Nutzungsbedingungen zeigen und eine eigene Datenschutzerklärung haben, die die Nutzung der „YouTube API Services“ nennt. → Aufgabe für die Webseite (`datenschutz.php`), sobald YouTube-Daten angezeigt werden (Abschnitt 7). III.E.2: keine Auswertungen über YouTube als Ganzes. |
| 18+ | `contentDetails.contentRating.ytRating = ytAgeRestricted` → `nsfw`. Im Feed-Modus ohne Schlüssel nicht erkennbar (`nsfw_known: false`). |
| Shorts | `platform.short` (true/false/null): Im Kanal-Feed steht bei Shorts `<link rel="alternate" href="https://www.youtube.com/shorts/ID">`, sonst `/watch?v=ID` (geprüft 2026-12-24). Im API-Betrieb liest der Dienst den Kanal-Feed zusätzlich (ohne Kontingent, zwischengespeichert, Fehler egal); nicht im Feed bzw. Suche: Dauer ≤ 60 s → true, sonst null. |
| Sparsame Kanal-Liste | API-Betrieb, Feed ohne `cursor`, `limit` ≤ 15, Kanal als UC-Kennung: Videos aus dem Kanal-Feed, geprüfte Angabe je Video 24 h gemerkt, `videos.list` nur gebündelt für unbekannte (0 oder 1 Einheit). Kanal-Feed kaputt → bisheriger Weg. Eigene Minutenbremse `youtube-feed`; das Suchbudget zählt nur gelungene Suchen. |
| **Einstufung** | **offiziell (für alle)**. |

### 3.6a RedGIFs (9.8)

| Punkt | Stand |
|---|---|
| Zugang | Offizielle API `api.redgifs.com` mit vorläufigem Schlüssel (`GET /v2/auth/temporary`, ohne Konto). Der Schlüssel gilt nur für dieselbe Absender-Adresse und denselben User-Agent (sonst 401 „WrongSender“) – er bleibt im Dienst (24 h, Erneuerung nach 20 h und bei 401). Wege: `/v2/gifs/search` (Sortierung `trending`, `top`, `top7`, `top28`, `latest`; Art `g`/`i`; Seiten), `/v2/users/<name>/search` (`new`, `top`), `/v1/users/<name>`, `/v2/gifs/<id>`, `/v1/tags`, `/v2/search/suggest`. Gelesen zur Orientierung: Python-Bibliothek „redgifs“ von scrazzz (MIT, v2.4.0) und die API-Beschreibung von RedGIFs; eigene Umsetzung. |
| Medien | `media.redgifs.com` (CDN77). Prüfung 2026-12-05: ohne Referer 206, mit fremdem Referer 403 → die Galerie sendet keinen Referer (`<meta name="referrer" content="no-referrer">`), lädt direkt vom CDN, nie über den Server. |
| Werbung | `boosted_gifs`, `promoted_gifs` und Einträge mit `cta`/`promoted` werden verworfen. |
| Bedingungen | Die Nutzungsbedingungen (`redgifs.com/terms`) ließen sich nur als Skript-Seite abrufen, der Text war nicht lesbar – **unklar**, ob Einbetten/Direktabspielen ausdrücklich erlaubt ist. |
| **Einstufung** | **offiziell** (öffentliche API). Anbieter `redgifs`, Vorgabe `alle`; nur 🔞 ***. |

### 3.7 Übersicht

| Anbieter | Weg | Einstufung | Im MVP |
|---|---|---|---|
| Reddit | Data API (OAuth) | offiziell (für alle) | gebaut, braucht Zugangsdaten |
| Reddit | Open RSS | Grauzone (nur Besitzerin) | gebaut, Vorgabe `besitzerin` |
| Reddit | anonym `.json`/`.rss` mit Umgehung | nicht | – |
| Bluesky | öffentliche AppView | offiziell (für alle) | gebaut |
| Mastodon | REST je Instanz | offiziell (für alle) | gebaut |
| GhostSocials / GhostPictures | eigenes Mastodon / Pixelfed (fester Rechner) | eigene Dienste, jugendfrei | gebaut (2026-12-13); GhostStrip nie |
| YouTube | Data API v3 / Kanal-Feed | offiziell (für alle) | gebaut |
| X | API v2, Bezahlen nach Verbrauch | offiziell (für alle), kostet | gebaut, aus ohne Token, Tagesbudget |
| X | FxTwitter (Dritter, ohne Anmeldung) | Grauzone | gebaut (9.8), Vorgabe `besitzerin` |
| X | Nitter-RSS fremder Instanzen | Grauzone (nur Besitzerin) | gebaut (2026-12-07, Wunsch der Besitzerin), Vorgabe `aus`, kein `alle`, nur Aufrufer `owner` |
| X | andere inoffizielle Wege (Gast-Token, Konto-Cookies) | nicht | – |
| X | mit Umgehung von Sperren/Anmeldung | nicht | – |
| Pixiv | Web-JSON mit eigenem Login (Zweitkonto) | Grauzone (nur Besitzerin) | gebaut (2026-12-05), Vorgabe `aus`, kein `alle` |
| RedGIFs | offizielle API, vorläufiger Schlüssel | offiziell | gebaut (9.8), Vorgabe `alle` |
| Reddit | Arctic Shift (Archiv eines Dritten) | Grauzone | gebaut (9.7), Vorgabe `besitzerin`, `alle` möglich |
| Pixiv | Werke sammeln/spiegeln, Bild-Proxy für andere als die Besitzerin | nicht | – |

---

## 4. Architektur

### 4.1 Laufzeit und Ort

- **Node.js 22, nur eingebaute Module** (`http`, `https`, `net`, `dns`, `crypto`, `cluster`, `node:sqlite`, `fs`). Begründung: auf dem
  Server läuft Node 22 schon für Bot, `nexus-live` und `hyperate-relay`; dieselbe Unit-Schablone (`write_unit`), dieselbe Art zu
  testen (`node:test`), keine Paketverwaltung, keine Lieferkette. PHP wäre für einen dauerhaft laufenden Dienst mit Sicherungen,
  Budgets und gemeinsamem Speicher die schlechtere Wahl; eine dritte Sprache brächte nur Betriebsaufwand.
- **Ort: `server/socialapi/` im Webseiten-Repo.** Der Dienst gehört zur Server-Einrichtung (wie `server/mumble-auth/`), das Root-Script
  liegt im selben Repo und spielt ihn von dort ein – kein weiterer Abruf, dieselbe Signaturprüfung wie die Webseite. Lizenz
  AGPL-3.0-only wie die Webseite.
- **Betrieb:** Rolle `ghostnode socialapi install|status|update|zugang|remove`. Unit `ghostnode-socialapi` (Benutzer `gn-social`,
  Code `/opt/ghostnode/socialapi` root-eigen, Daten `/var/lib/ghostnode-socialapi`), **nur `127.0.0.1:18094`**. Es gibt keinen
  nginx-Block: der Dienst ist von außen nicht erreichbar. Apps sprechen nie direkt mit ihm, sondern mit der Webseite (die das Konto und
  die 18+-Freigabe prüft); Webseite und Bot laufen auf demselben Server.

### 4.2 Bausteine

```
Aufrufer (Webseite · Bot)                         server/socialapi/
   │  Authorization: Bearer <Schlüssel>
   ▼
 app.js ── HTTP, optional mehrere Worker (cluster)
   └ lib/server.js      Wege /v1/…, Schlüssel + Rechte, Prüfung der Eingaben, Bremse je Aufrufer,
   │                    18+-Filter, Not-Aus, Fehlerformat, Protokoll ohne Personendaten
   ├ lib/cache.js       Arbeitsspeicher (LRU) → SQLite (node:sqlite) | JSON-Dateien | optional Redis/Valkey
   ├ lib/upstream.js    Abruf nach außen: nur https, geprüfte Adressen (keine internen Netze, Adresse festgehalten),
   │                    Zeit- und Größenlimit, Bremse je Anbieter, Sicherung (Circuit Breaker) mit wachsender Pause
   ├ lib/model.js       einheitliche Modelle (SocialPost, SocialUser, SocialMedia, Vorschlag, Fehler)
   ├ lib/feedxml.js     kleiner RSS/Atom-Leser (Open RSS, YouTube-Feed), ohne DTD/Entitäten
   └ lib/providers/     ein Modul je Anbieter mit derselben Schnittstelle:
        reddit.js · bluesky.js · mastodon.js · youtube.js · x.js · pixiv.js (Platzhalter)
```

**Anbieter-Schnittstelle** (ein neuer Anbieter = eine Datei + ein Eintrag in `lib/providers/index.js`):

```js
{ id, label, verdict,                       // 'offiziell' | 'grauzone'
  status()  → { enabled, mode, grey, caps: { feed, post, user, search, autocomplete }, hint },
  feed(source, { sort, limit, cursor })   → { items: [SocialPost], cursor },
  post(id)                                → { item: SocialPost },
  user(id)                                → { item: SocialUser },
  search(q, { type, limit, source })      → { items: [SocialPost | SocialUser] },
  autocomplete(q)                         → { items: [Vorschlag] } }
```

### 4.3 Endpunkte (Version 1)

| Methode und Weg | Zweck | Recht |
|---|---|---|
| `GET /health` | lebt der Dienst (ohne Schlüssel, ohne Inhalt) | – |
| `GET /v1/status` | Version, Zwischenspeicher, Anbieter (an/aus, Modus, Sicherung, Budget), letzte Fehler | `read` |
| `GET /v1/providers` | Liste der Anbieter mit Einstufung und Fähigkeiten | `read` |
| `GET /v1/{anbieter}/feed/{quelle}?sort=&limit=&cursor=` | Beiträge einer Quelle (Subreddit, Konto, Kanal, `tag:<name>`) | `read` |
| `GET /v1/{anbieter}/post/{id}` | ein Beitrag | `read` |
| `GET /v1/{anbieter}/user/{id}` | ein Profil | `read` |
| `GET /v1/{anbieter}/search?q=&type=posts\|users&limit=&source=` | Suche, wo die Plattform es erlaubt | `read` |
| `GET /v1/{anbieter}/autocomplete?q=` | Vorschläge (Subreddits, Konten) | `read` |
| `POST /v1/admin/invalidate` `{provider, type?, source?}` | Zwischenspeicher gezielt leeren | `admin` |
| `POST /v1/admin/panic` `{on}` | 18+-Not-Aus setzen/aufheben | `panic` oder `admin` |

Allgemeine Parameter: `adult=1` (18+ mitliefern – nur mit Recht `adult`), `limit` 1–50 (Vorgabe 25), `sort` je Anbieter
(`new|hot|top|rising`). Quellen: Reddit `VRChat` · Bluesky `name.bsky.social` oder `did:plc:…` · Mastodon `name@instanz`, `name`
(eigene Instanz) oder `tag:vrchat@instanz` · YouTube `UC…` oder `@handle` · X `name`.
Beitrags-IDs: Reddit `abc123` · Bluesky `<did oder handle>/<rkey>` · Mastodon `<id>@<instanz>` · YouTube Video-ID · X Zahl.

**Antwort (Erfolg):**

```json
{ "ok": true, "provider": "reddit", "type": "feed", "source": "vrchat", "mode": "api",
  "items": [ { "…": "SocialPost" } ], "cursor": "t3_abc", "adult_filtered": 2,
  "cache": { "hit": true, "age": 41, "ttl": 600, "stale": false } }
```

### 4.3a Webcache für Reddit

Idee (Quelle der Idee, nicht des Codes): der Bot Lawliet fragt einen „Webcache“-Dienst nach *einem* Beitrag (`reddit/single/{guildId}/{nsfwAllowed}/{subreddit}/{sort}`),
nach der ganzen Liste (`reddit/bulk/{subreddit}/{sort}`) und nach Subreddit-Vorschlägen (`reddit_autocomplete/{query}`); der Server-Teil von Lawliet ist nicht
öffentlich, wie er Reddit abruft, wissen wir nicht und behaupten es nicht. Eigene Umsetzung (`server/socialapi/lib/webcache.js`):

| Weg | Zweck |
|---|---|
| `GET /v1/reddit/bulk/{subreddit}[/{sort}]?t=&nsfw=0\|1&limit=` | die zwischengespeicherte Liste (bis 100 Beiträge) |
| `GET /v1/reddit/single/{subreddit}[/{sort}]?channel=<id>` (oder `guild=<id>`)`&t=&nsfw=0\|1` | ein zufälliger Beitrag je `channel`/`guild`, **ohne Wiederholung**, bis die Liste durch ist (`cycle_reset: true` = von vorn); gemerkte IDs je Schlüssel, nur noch vorhandene, höchstens 150, 24 h |
| `GET /v1/reddit/autocomplete?q=` oder `/v1/reddit/autocomplete/{text}` (`nsfw=0\|1`) | Subreddit-Vorschläge |

`sort`: `hot` (Vorgabe) `new` `top` `rising` (bei RedditAPIs zusätzlich `controversial` `best`); `t` (nur `top`/`controversial`): `day` `week` (Vorgabe) `month` `year` `all` (RedditAPIs auch `hour`).
Listen 10 min im Zwischenspeicher mit **stale-while-revalidate** (veraltet ⇒ sofort ausliefern, im Hintergrund erneuern; scheitert das, bleibt der alte Stand bis 6 h), Vorschläge 1 h (offiziell 24 h), gleiche Abrufe werden zusammengelegt.

**Quelle je Anfrage (Vorrang):** 1. **offizielle Reddit-API** (`REDDIT_CLIENT_ID`/`SECRET` gesetzt) – für alle Schlüssel mit `read`; 2. **`arcticshift`** (kostenlos) – nur Schlüssel mit `grauzone`; 3. **`reddit-app`** (Vorgabe aus, kann `hot`/`top`/`rising`) – nur `grauzone`; 4. **`redditapis`** (bezahlt) – nur `grauzone`;
5. **`reddit-direkt`** (Vorgabe aus) – nur `grauzone`; 6. sonst 503 (`provider_not_configured`) bzw. 403 `grauzone_only`. **Rückfall:** bei Fehler, Pause, Limit, Budget oder nicht unterstützter Sortierung (Listen, Einzelbeitrag, Vorschläge) geht es zum nächsten Anbieter; Eingabe-/Rechtefehler brechen ab; ist keine Sortierung bei irgendeinem Anbieter möglich, kommt 400. Solange es keinen offiziellen Zugang gibt, laufen die Wege also **nur für die Besitzerin**; mit offiziellem Zugang gehen
dieselben Wege für alle. Ergebnisse der Grauzonen-Anbieter erreichen nie die öffentlichen Ausgaben der Webseite, die Apps oder normale Discord-Server – deren Schlüssel haben das Recht `grauzone` nicht.
**18+:** nur mit Recht `adult` **und** `nsfw=1` **und** ohne Not-Aus; sonst werden 18+-Beiträge herausgefiltert und nie geliefert (Beitrag oder Subreddit 18+, bei `redditapis` auch „unbekannt“).

| Anbieter | Einstufung | Schalter | Eigenschaften |
|---|---|---|---|
| `reddit-direkt` | **Grauzone** – öffentliche Listen von `www.reddit.com/r/<name>/<sort>.json` ohne Anmeldung widersprechen Reddits API-Bedingungen | `SOCIALAPI_REDDIT_DIREKT=aus` (Vorgabe) `\|besitzerin`, kein „alle“ | beschreibender `User-Agent` (`REDDIT_DIREKT_USER_AGENT`), **höchstens 1 Abruf je 2 s** für alle Aufrufer (Warteschlange), 429 mit `Retry-After` ⇒ Pause, 403-Sperrseite ⇒ Pause 5 → 60 min (wachsend); privates/„quarantined“ Subreddit löst keine Pause aus; `about.json` je Subreddit 24 h gemerkt (18+-Kennzeichen) |
| `arcticshift` | **Grauzone** – kostenloses Archiv/Live-Abbild von Reddit-Beiträgen eines Dritten (`arctic-shift.photon-reddit.com`, Projekt `github.com/ArthurHeitmann/arctic_shift`); keine Lizenz für die Daten gefunden, Nutzung nach Treu und Glauben („fair use“, Betreiber bittet um wenige Abrufe je Sekunde). Hintergrund (nur Zweitquellen, ungeprüft): Reddit schließt RSS und beendet die öffentliche Data API im März 2027 – ein Archiv-Dienst ist dann ein möglicher Ersatz | `SOCIALAPI_ARCTICSHIFT=aus\|besitzerin` (Vorgabe `besitzerin`), kein „alle“ | `GET /api/posts/search?subreddit=&sort=desc&limit=100` (**nur Datum**: `new` nativ; `hot`/`top`/`rising`/… gibt es nicht und werden nicht angenähert ⇒ Rückfall), `GET /api/subreddits/search?subreddit_prefix=&limit=10` (Vorschläge); `over_18` fehlt ⇒ wie 18+; **höchstens 1 Abruf je Sekunde** (Warteschlange), 429 ⇒ Pause nach `X-RateLimit-Reset`/`Retry-After` (Sekunden, mind. 30 s); Listen 10 min (stale-while-revalidate), Vorschläge 1 h; `User-Agent` aus `ARCTICSHIFT_USER_AGENT`; Medien aus `url`/`preview`/`gallery_data`/`media_metadata`, soweit geliefert (die Dokumentation nennt sie nicht ausdrücklich); Status zeigt Pause und letzten Fehler |
| `reddit-app` | **Grauzone, nur Besitzerin (Entscheidung der Besitzerin)** – liest Reddit wie quelloffene Frontends (Idee: Redlib, `redlib-org/redlib`, AGPL-3.0 – nur Idee, kein Code übernommen, Quellcode nicht gelesen) als **anonymer „installierter Client“ einer Reddit-Mobil-App**: Token per `POST www.reddit.com/api/v1/access_token` (`grant_type=https://oauth.reddit.com/grants/installed_client`, zufällige, dauerhaft gemerkte `device_id` in `reddit-app-device.json`, Basic-Anmeldung nur mit der Client-ID), danach `oauth.reddit.com/r/<name>/<hot\|new\|top\|rising>.json`, `…/about.json` (18+-Kennzeichen, 24 h) und `/subreddits/search.json` (Vorschläge). **Risiko: Reddit blockt solche Zugriffe aktiv – der Weg kann jederzeit aufhören zu funktionieren; nur für die Besitzerin.** | `SOCIALAPI_REDDIT_APP=aus` (Vorgabe) `\|besitzerin`, kein „alle“; `REDDIT_APP_CLIENT_ID`, `REDDIT_APP_USER_AGENT`, optional `REDDIT_APP_HEADERS` (JSON) **nur aus der Umgebung** (`ghostnode socialapi zugang`, unsichtbare Eingabe, 0600) – nichts davon im Code/Git; fehlt Client-ID oder User-Agent ⇒ „nicht eingerichtet“, der Anbieter wird übersprungen. **Harte Grenzen:** keine Anmeldung mit echtem Benutzerkonto/Passwort, kein CAPTCHA-Lösen, keine IP-Wechsel/Proxy-Pools, kein Zufallsverändern von Kennungen; Köpfe `Authorization`/`Cookie`/`Host`/… sind in `REDDIT_APP_HEADERS` verboten. **Höchstens 1 Abruf je 2 s** für alle Aufrufer (auch das Token), Token bis zum Ablauf zwischengespeichert, 429 ⇒ Pause nach `Retry-After`, 403-Sperrseite/401 ⇒ Pause 5 → 60 min (wachsend); Status zeigt Pause, Token-Ablauf und letzten Fehler, nie Client-ID, Köpfe oder Token |
| `redditapis` | **Grauzone** – Dienst eines Dritten (`api.redditapis.com`, Betreiber nicht benannt, Daten laut Angebot aus „einem Pool von Konten“), bezahlt (~0,0015 US-$ je Abruf), Nutzungsbedingungen von Reddit ungeklärt | `SOCIALAPI_REDDITAPIS=aus\|besitzerin` (Vorgabe `besitzerin`, sobald `REDDITAPIS_KEY` gesetzt ist, sonst `aus`), `SOCIALAPI_REDDITAPIS_BUDGET` (Vorgabe 500 Abrufe/Tag) | Bearer-Schlüssel nur im Kopf; **nie Reddit-Zugangsdaten**; nur lesen; Tagesbudget ⇒ 429 `budget_exhausted` und Warnung im Status (ab 80 %); 402 (Guthaben leer) ⇒ Pause nach `Retry-After` (Vorgabe 1 h); `over_18` unbekannt ⇒ wie 18+ |

Risiko `redditapis`: ein Dritter sieht unsere Abfragen (Subreddit-Namen, nie Nutzerdaten); fällt er aus oder ändert Preise/Bedingungen, bleibt der Dienst bei `besitzerin`/`aus`. Die Felder der Antwort sind nach der öffentlichen Dokumentation umgesetzt; nicht dokumentierte Felder werden nicht genutzt.
Betrieb: `ghostnode webcache arcticshift an|aus|status`, `ghostnode webcache reddit-direkt an|aus|status`, `ghostnode webcache redditapis an|aus|status` (Alias von `ghostnode socialapi …`).

### 4.4 Modelle

**SocialPost** (Beispiel der Besitzerin, ergänzt):

| Feld | Typ | Bedeutung |
|---|---|---|
| `provider` | Text | `reddit`, `bluesky`, `mastodon`, `youtube`, `x` |
| `id` | Text | eindeutig beim Anbieter (Form siehe oben) |
| `url` | Text | Adresse des Originals (immer https) – Anzeige verlinkt immer dorthin |
| `author` | Objekt | `{ id, handle, name, url, avatar }` |
| `title` | Text | Titel (Reddit, YouTube; Mastodon: Inhaltswarnung), sonst leer |
| `description` | Text | Text ohne HTML, höchstens 4000 Zeichen |
| `media` | Liste | **SocialMedia** `{ type: image\|video\|gif\|audio\|link, url, preview, width, height, alt }` – nur Adressen, der Dienst lädt und spiegelt keine Mediendateien |
| `statistics` | Objekt | `{ likes, comments, shares, views }` – `null`, wenn die Quelle es nicht liefert |
| `nsfw` | Wahrheitswert | 18+ laut Plattform (oder Vorgabe der Quelle) |
| `created_at` | Text | ISO 8601 (UTC) |
| `source` | Text | Subreddit, Konto, Kanal |
| `lang` | Text | Sprache, falls bekannt |
| `platform` | Objekt | plattformeigene Zusätze (z. B. Reddit `flair`, `score_ratio`; Mastodon `visibility`; `nsfw_known`) – Aufrufer dürfen sich nicht darauf verlassen |

**SocialUser:** `{ provider, id, handle, name, url, description, avatar, banner, statistics: { followers, following, posts }, nsfw, created_at, platform }`

**Vorschlag (Autovervollständigung):** `{ provider, kind: source|user, value, label, nsfw, followers, avatar }`

**Fehler:**

```json
{ "ok": false, "error": { "code": "adult_required", "message": "Dieser Inhalt ist 18+.", "provider": "reddit", "retry_after": 0 } }
```

| HTTP | `code` | Bedeutung |
|---|---|---|
| 400 | `bad_request` | Eingabe ungültig (Quelle, ID, `limit`, `sort`, `q`) |
| 401 | `unauthorized` | Schlüssel fehlt oder falsch |
| 403 | `forbidden` · `adult_scope` · `adult_required` · `adult_paused` · `grauzone_only` | Recht fehlt · Schlüssel ohne `adult` · Inhalt ist 18+ · Not-Aus · Grauzone – nur Besitzerin |
| 404 | `not_found` · `unknown_provider` | gibt es (nicht mehr) nicht |
| 410 | `gone` | gelöscht/entfernt/gesperrt – Aufrufer sollen es auch bei sich entfernen |
| 429 | `rate_limited` · `upstream_budget` · `budget_exhausted` | Bremse je Aufrufer · je Anbieter · Tagesbudget (X, YouTube-Suche) |
| 501 | `not_supported` · `not_implemented` | kann die Plattform/der Modus nicht · Platzhalter |
| 502 | `upstream_error` · `provider_refused` | Plattform antwortet falsch · verweigert (401/403) |
| 503 | `provider_not_configured` · `provider_paused` | Zugang fehlt/aus · Sicherung offen |
| 504 | `upstream_timeout` | Zeitlimit |

### 4.5 Aufrufer, Schlüssel, Rechte

- Je Aufrufer ein eigener Schlüssel (48 zufällige Bytes). In `/etc/ghostnode/socialapi.env` (0600, nur root) steht **nur der
  SHA-256-Wert** und die Rechte: `SOCIALAPI_CLIENT_WEB='read,adult,panic:<sha256>'`. Der Klartext liegt nur beim Aufrufer:
  `/etc/ghostnode/socialapi-web.env` (0640 `root:<Web-Benutzer>`), `/etc/ghostnode/socialapi-bot.env` (0640 `root:gn-bot`).
- Rechte: `read` (alles Lesende), `adult` (darf `adult=1` schicken), `grauzone` (Grauzonen-Wege), `panic`, `admin`.

| Aufrufer | Rechte | Wer nutzt ihn |
|---|---|---|
| `WEB` | `read,adult,panic` | Webseite für alle Konten (18+ nur nach `nx_nsfw_allowed`/Verified 18+) |
| `BOT` | `read,adult` | Discord-Bot (18+ nur durch `adult.js`) |
| `OWNER` | `read,adult,grauzone,admin` | Webseite **nur** in RootAdmin-Sitzungen (`sv_is_superuser`) – nie Bot, nie App |

- Zugangsdaten der Plattformen stehen nur in `socialapi.env` und verlassen den Dienst nie (nicht in Antworten, Protokollen, `status`).

#### Freigabe je Quelle (9.8)

Ein Befehl für jede schaltbare Quelle: `ghostnode socialapi <quelle> an|aus|besitzerin|alle|status`. Die Tabelle `SA_SOURCES` im
Root-Script (Block `gn-socialapi-quellen`) steuert Hilfe, Tab-Vervollständigung und Prüfung – eine neue Quelle ist eine Zeile.

| Quelle | Variable | Vorgabe / „an“ | „alle“ möglich |
|---|---|---|---|
| `arcticshift` | `SOCIALAPI_ARCTICSHIFT` | besitzerin | ja |
| `fxtwitter` | `SOCIALAPI_FXTWITTER` | besitzerin | ja |
| `nitter` | `SOCIALAPI_NITTER` (Instanzen: `ghostnode socialapi nitter instanzen a.b,c.d` → `SOCIALAPI_NITTER_INSTANCES`; `nitter status` zeigt je Instanz letzten Erfolg/Fehler) | aus / besitzerin | nein |
| `x` | `SOCIALAPI_X` (Token/Budget: `ghostnode socialapi zugang` → `X_BEARER_TOKEN`, `SOCIALAPI_X_DAILY_READS`) | besitzerin | ja (offiziell, kostet Geld) |
| `redgifs` | `SOCIALAPI_REDGIFS` | alle | ja |
| `pixiv` | `SOCIALAPI_PIXIV` (alt: `SOCIALAPI_GREY_PIXIV=1` ⇒ besitzerin) | aus / besitzerin | nein |
| `openrss`, `reddit-direkt`, `reddit-app`, `redditapis` | wie bisher | wie bisher | nein (Entscheidung der Besitzerin) |

- Dienst: `status().access` je Anbieter (`aus` | `besitzerin` | `alle`), sichtbar in `/v1/status` und `/v1/providers`.
  `besitzerin` ⇒ nur Schlüssel mit Recht `grauzone`; `alle` ⇒ jeder Schlüssel mit `read` (18+ wie immer nur mit `adult`, `adult=1`, ohne Not-Aus).
  Die Freigabe steht in jedem Schlüssel des Zwischenspeichers – Ergebnisse aus `besitzerin` werden nie unter `alle` ausgeliefert.
- Webseite (`inc/modules/nsfwsocial.php`): Not-Aus ⇒ aus für alle; Besitzerin (RootAdmin) ⇒ an, mit ihrem Schlüssel; alle anderen nur bei
  `alle` und nach dem 18+-Tor der Galerie, immer mit dem normalen Schlüssel. Kein Zwischenspeicher auf der Webseite; nie Bot/Discord/gespeicherte Suchen.
- Root-Extras (nur Text und Links, nie Downloads, Besitzerin-Schlüssel nur über stdin): `ghostnode socialapi redgifs suche <text>
  [--sort=] [--seite=] | creator <name> | tags | gif <id|adresse>`, `ghostnode socialapi fxtwitter konto <name> | post <id> [--nsfw]`.

### 4.6 🔞

- Der Dienst liefert 18+ **nie von sich aus**: ohne `adult=1` werden Beiträge mit `nsfw: true` aus Listen entfernt (`adult_filtered`
  zählt sie), ein einzelner 18+-Beitrag/-Profil ergibt `403 adult_required`.
- `adult=1` wird nur angenommen, wenn der Schlüssel das Recht `adult` hat **und** der Not-Aus nicht gesetzt ist.
- **Ob eine Person 18+ sehen darf, entscheidet immer das Tor des Aufrufers** (Webseite: Verified 18+ + NSFW an; Bot: `adult.js` mit
  Not-Aus, Server-Schalter, altersbeschränktem Kanal, Verified 18+). Der Dienst kennt keine Personen.
- **Not-Aus:** `botlink_nsfw_set()` der Webseite meldet den Not-Aus zusätzlich an den Dienst (`POST /v1/admin/panic`); er wird in
  `panic.json` festgehalten (überlebt Neustarts, gilt für alle Worker). `SOCIALAPI_ADULT=0` schaltet 18+ fest ab.
- Unbekannt = 18+: liefert eine Quelle kein Kennzeichen (Reddit über Open RSS), gilt alles als 18+, außer das Subreddit steht in
  `SOCIALAPI_REDDIT_SFW` (Vorgabe `vrchat`).
- Zwischengespeichert wird ungefiltert; gefiltert wird bei jeder Antwort – ein Schlüssel ohne `adult` bekommt nie einen 18+-Eintrag,
  auch wenn ihn vorher ein anderer geholt hat.
- Öffentliche Texte schreiben „🔞 ***“; Einzelheiten zu 18+-Funktionen kommen nur in die NSFW-Änderungslisten.

### 4.7 Zwischenspeicher

Stufen: Arbeitsspeicher (LRU, 2000 Einträge je Worker) → dauerhaft (SQLite-Datei mit WAL, von allen Workern geteilt; ohne
`node:sqlite` JSON-Dateien; mit `SOCIALAPI_REDIS_URL` Redis/Valkey über einen kleinen eigenen RESP-Client). Gleichzeitige gleiche
Abrufe werden zusammengelegt. Laufzeiten in Sekunden (änderbar: `SOCIALAPI_TTL_<ANBIETER>_<ART>`, höchstens 86 400):

| Anbieter | feed | post | user | search | autocomplete | Grund |
|---|---|---|---|---|---|---|
| reddit | 600 | 600 | 3600 | 900 | 86400 | wie Pulse (10 min); Gelöschtes verschwindet schnell |
| bluesky | 120 | 300 | 1800 | 300 | 3600 | öffentlicher Rechner, selbst zwischengespeichert |
| mastodon | 120 | 300 | 1800 | 300 | 3600 | Grenzen je Instanz |
| youtube | 900 | 3600 | 21600 | 21600 | – | Kontingent; Regel „≤ 30 Tage“ weit unterschritten |
| x | 1800 | 3600 | 21600 | 3600 | – | jeder Abruf kostet Geld |

- **Fehlerfall:** antwortet die Plattform nicht, wird der letzte Stand noch bis zu 6 Stunden geliefert (`cache.stale: true`).
- **Nicht gefunden/gelöscht** (404/410) wird 5 Minuten gemerkt; ein `410` löscht den Beitrag aus dem Speicher.
- **Leeren:** `POST /v1/admin/invalidate`; `ghostnode socialapi update` startet neu (Arbeitsspeicher leer, Datei bleibt).
- **Aufräumen:** stündlich werden abgelaufene Einträge gelöscht; nichts bleibt länger als 30 Stunden liegen.

### 4.8 Schutz

- Nur `127.0.0.1`; Schlüssel im Kopf `Authorization: Bearer …`, Vergleich über SHA-256 in konstanter Zeit.
- Bremse je Aufrufer (Vorgabe 300/Minute), je Anbieter (Reddit 60, Bluesky 60, Mastodon 60, YouTube 60, X 15 je Minute) und
  Tagesbudgets (X-Lesezugriffe, YouTube-Suchen).
- Sicherung je Anbieter und Zielrechner: nach 5 Fehlern in Folge 60 s Pause, danach wachsend bis 15 Minuten; `429`/`Retry-After` der
  Plattform wird befolgt.
- Eingaben: feste Muster je Anbieter (Subreddit, Handle, ID), Längen, keine freien Adressen. Einzige fremde Rechnernamen: Mastodon-
  Instanzen – nur https, nur öffentliche Adressen (A **und** AAAA geprüft, Adresse für die Verbindung festgehalten), Weiterleitungen
  einzeln geprüft, Antwort höchstens 2 MB.
- Protokoll (journald, eine JSON-Zeile je Anfrage): Zeit, Aufrufer-Name, Anbieter, Art, Status, Dauer, Treffer – **keine**
  IP-Adressen, keine Suchtexte, keine Schlüssel, keine Inhalte. Letzte 50 Fehler in `GET /v1/status`.

### 4.9 Anbindung der Webseite (im MVP)

- `inc/modules/socialapi.php`: `sa_ready()`, `sa_call()`, `sa_owner_ok()`, `sa_panic()`. Zugang nur aus
  `/etc/ghostnode/socialapi-web.env` (wird gelesen, nie ausgeführt); als Adresse ist nur der eigene Server erlaubt.
- **Nexus Pulse** (`np_social_feed()` in `inc/modules/nexuspulse.php`): ist der Dienst eingerichtet, fragt `np_feed()` zuerst ihn und
  setzt die Antwort ins bisherige Pulse-Format um (App, Nexus Web, Widget, RSS-Ausgang und Web-API merken keinen Unterschied). Jede
  andere Antwort als „200 mit Beiträgen“ – nicht eingerichtet, Grauzone nur Besitzerin, Not-Aus, Fehler – führt auf den bisherigen
  Weg zurück. Abschaltbar über die Einstellung `np_socialapi` = `0`.
- Pulse nutzt **immer den normalen Schlüssel**, nie den der Besitzerin: das Ergebnis liegt im gemeinsamen 10-Minuten-Speicher der
  Webseite, Grauzonen-Daten dürfen dort nicht hineingeraten. Grauzonen-Wege sind über `sa_call(…, ['owner' => true])` nur in
  RootAdmin-Sitzungen erreichbar; eine Oberfläche dafür gibt es noch nicht (Phase 3).
- Der 18+-Not-Aus (`botlink_nsfw_set`) wird zusätzlich an den Dienst gemeldet.

---

## 5. Umzug des Discord-Bots (Entwurf – eigene Aufgabe, hier nichts gebaut)

| Heute | Danach |
|---|---|
| RSS-Auto-Posts mit eigener Feed-Adresse (`kind: 'rss'`) | bleiben unverändert (beliebige Feeds sind nicht Sache der GhostSocial API) |
| Reddit nur über den öffentlichen Pulse-RSS-Ausgang | neue Auto-Post-Art `kind: 'social'` mit `{ provider, source, sort }` → `GET /v1/<anbieter>/feed/<quelle>`; „schon gezeigt“ weiter je Auto-Post in `seen` |
| kein `/reddit` | `/reddit subreddit:<…> sortierung:<…>` mit Autovervollständigung (`/v1/reddit/autocomplete`, Antwort in < 3 s, sonst leere Liste) |
| kein X/Bluesky/Mastodon/YouTube | `/social anbieter:<…> quelle:<…>` und Feeds in Kanäle (X nur, wenn die Besitzerin das Budget freigibt) |
| 🔞 *** über `siteCall('img_random')` | bleibt; zusätzlich 🔞 *** aus der GhostSocial API **nur** über `adult().check(gid, { channel, user })` – erst wenn das Tor „ja“ sagt, schickt der Bot `adult=1`; Not-Aus pausiert solche Auto-Posts wie bisher (`pauseAdult`) |

- Neues Modul `social.js` im Bot: kleiner Client (`SOCIALAPI_URL`, `SOCIALAPI_KEY` aus `/etc/ghostnode/socialapi-bot.env` als
  zweite `EnvironmentFile` der Unit), Zeitlimit 8 s, Fehler als deutsche Meldung. Ohne Einstellung bleibt alles wie heute (die neuen
  Befehle melden „nicht eingerichtet“) – wichtig für Pterodactyl/Plesk, wo es den Dienst nicht gibt.
- **Bestehende Server-Einstellungen bleiben gültig:** `autoposts` behält `rss`/`images`; `social` kommt nur dazu. Pulse-RSS-Adressen in
  bestehenden Auto-Posts laufen weiter; das Dashboard bietet „in Social-Feed umwandeln“ an, wandelt aber nichts von selbst um.
- Grauzonen-Wege bekommt der Bot nie (sein Schlüssel hat das Recht nicht).
- Tests: GhostSocial API als nachgebildeter `fetch`, kein echter Discord-Server; Schwerpunkt: 18+ nie ohne Tor, Not-Aus, Budget-Fehler.

---

## 6. Fahrplan

| Phase | Inhalt | Stufe | Warum (schwierigste Dimension) |
|---|---|---|---|
| 0 | Konzept, Rechtsprüfung, Architektur (dieses Dokument) | Opus | Urteil ohne äußere Prüfung (Lizenzen, Grauzonen) |
| 1 | **MVP (gebaut):** Dienst, Zwischenspeicher, Reddit/Bluesky/Mastodon/YouTube/X-offiziell, Root-Script-Rolle, Tests, Pulse wahlweise über den Dienst | Opus | Sicherheit (Schlüssel, Abrufe nach außen), systemübergreifend |
| 2a | Bot: Entwurf des 18+-Wegs über `adult.js`, Vorgabe für `social.js` mit allen Entscheidungen geschlossen; am Ende Abnahme | Opus | Fehler wären teuer und still (18+ ohne Tor) – Prüfung wird nie heruntergestuft |
| 2b | Bot: `social.js`, `/reddit` mit Autovervollständigung, Auto-Post-Art `social` nach dieser Vorgabe, mit Tests | Sonnet | klarer Auftrag, Tests fangen Fehler |
| 3a | Webseite: Admin-Karte (Status, Schalter, Budget; 4-Spalten-Raster, HIG), Social-Widget | Sonnet | messbar prüfbar (Raster- und Kontrastprüfung) |
| 3b | Rechte der Karte, Hinweis „YouTube API Services“ in `datenschutz.php` | Opus | Urteil, Rechtstext |
| 4a | Nexus-App: Pulse-Quellen über die Webseite (Bluesky, Mastodon, YouTube) | Sonnet | klarer Auftrag mit Tests |
| 4b | neue Texte de/en/fr/ja nach Glossar | Haiku | festes Muster, viel Menge |
| 5a | weitere offizielle Anbieter nach der Anbieter-Schnittstelle (X-oEmbed, Bluesky mit App-Passwort, Twitch) | Sonnet | Schnittstelle und Tests stehen |
| 5b | Grauzonen-Anbieter nur für die Besitzerin (Pixiv), Zugangsdaten, Redis-Betrieb unter Last | Opus | Urteil, Sicherheit |

Regeln dazu (Hauptregel der Besitzerin, Skill `model-routing`): die schwierigste Dimension entscheidet, nie die Größe. Aufteilung als
„Sandwich“ – starke Stufe schreibt die Vorgabe, günstige führt aus, starke nimmt ab. Meldet eine Stufe „unsicher“ oder scheitert sie,
geht es eine Stufe höher (Sonnet → Opus) und der gescheiterte Versuch wird mitgegeben. Fable nie (Regel der Besitzerin vom 2026-12-04);
nur wenn Opus klar an Grenzen stößt, und dann erst nach Rückfrage.

---

## 7. Offene Entscheidungen für die Besitzerin

1. **Reddit-Zugang.** Empfehlung: den Antrag nach Reddits „Responsible Builder Policy“ stellen (nicht kommerziell, nur lesen, kleine
   Zahl an Subreddits) – das ist der einzige Weg „für alle“. Bis dahin läuft Reddit im Dienst nur für dich.
2. **Open RSS – Weitergabe verboten, deshalb nur Schlüssel der Besitzerin im Dienst.** Die Bedingungen verbieten das Weitergeben in Apps, Chats und Webseiten. Darum ist der Open-RSS-Weg im Dienst Grauzone: Vorgabe `SOCIALAPI_REDDIT_OPENRSS=besitzerin`, erreichbar nur mit dem Besitzerin-Schlüssel (Recht `grauzone`); der normale Web-/Bot-Schlüssel bekommt dort `grauzone_only`. Empfehlung: bei Open RSS schriftlich
   anfragen (Zweck: nicht kommerzielle Community, 10-Minuten-Speicher). Einen Modus „alle“ gibt es nicht (Entscheidung der Besitzerin). **Und:**
   entscheiden, ob der heutige Pulse-Weg über Open RSS (App, Widget, öffentlicher RSS-Ausgang) bis dahin an bleibt – er ist hier
   unverändert.
3. **X.** Empfehlung: offiziellen Zugang mit kleinem Guthaben (Budget 200 Lesezugriffe/Tag ≈ 30 $/Monat Obergrenze) nur dann, wenn
   X-Feeds wirklich gebraucht werden; sonst in Phase 5 oEmbed für einzelne Links (kostenlos). Inoffizieller Zugang: nicht bauen – Ausnahme
   seit 2026-12-07: Nitter-RSS nur für dich (Abschnitt 3.2b, ausdrücklich gewünscht).
4. **YouTube.** API-Schlüssel anlegen (kostenlos)? Dann braucht die Datenschutzerklärung den Hinweis auf die „YouTube API Services“
   und einen Link auf die YouTube-Nutzungsbedingungen. Ohne Schlüssel gibt es nur Kanal-Feeds.
5. **Pixiv.** Empfehlung: vorerst nicht; falls doch, nur für dich mit eigenem Konto, nur Metadaten + Link (wie Iwara).
