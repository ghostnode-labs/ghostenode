# GhostCommunity – Plan: Community-System der App komplett auf die Webseite

Stand: 18.12.2026 · Status: **nur Plan, nichts gebaut** · Auftrag der Besitzerin vom 18.12.2026.
Markierung **„unsicher“** = nicht geprüft / muss vor dem Bau nachgesehen werden.

**Namen:** „GhostCommunity“ ist nur ein Arbeitsname – im Code eine einzige Konstante (`GC_NAME`, ein Ort), UI-Texte holen ihn von dort.
Das Nexus-Profil heißt künftig **GhostProfile** (gleiche Konstanten-Regel). Sprache = **GhostVoice** (Mumble, existiert). **18+ ist nicht Teil
dieses Plans** (eigener Plan): GhostCommunity zeigt nie 18+-Reiter, -Kanäle oder -Inhalte; vorhandene 18+-Schalter im Code bleiben unangetastet.

## 1. Bestand und Lücken

Quellen: App `apps/vrc-nexus` (Seitenleiste `renderer/page.html`, Menü „Community“), Webseite `nexus.php` + `inc/modules/*`, `server/module/*`.

| App-Punkt | Was die App kann | Webseite heute | Lücke |
|---|---|---|---|
| **Mein Profil** (GhostProfile) | Steckbrief, Profil bearbeiten (`nexus-profedit.js`) | `nw_profile`/`nw_profile_save` in `nexus.php`, `me.php`/`u.php` | gering: nur Umbenennung + Abgleich der Felder prüfen |
| **Folge ich / Gemerkt** | Feed-Filter `following`/`saved` | `nw_follow(s)`, `nw_save`, Reiter vorhanden | keine |
| **Freundesliste** | VRChat-Freunde, Orte (nur mit VRChat-Anmeldung) | Reiter `friends` (nexus.php) | prüfen, ob Funktionsumfang gleich (**unsicher**) |
| **Freundes-Log** | Verlauf von Freunde-Ereignissen (lokal, SQLite der App) | **fehlt** (kein `friendlog` in `nexus.php`) | Daten liegen nur lokal → Sync-Entscheidung (Abschn. 3.3) |
| **Gemeinsames Netzwerk** | Graph gemeinsamer Freunde (`nexus-net.js`, `backend/netgraph.js`) | **fehlt** | Berechnung aus VRChat-Daten; Web: serverseitig oder im Browser (**unsicher**, Datenschutz: nur eigene Daten) |
| **Blockiert & stumm** | lokale Blockliste + Chat-Blocks (`nexuschat.php` `blocks`/`block`) | Reiter `moderation` | Chat-Blocks (Server-Tabelle) im Web anzeigen/ändern |
| **Gruppen** | VRChat-Gruppen, Mod-Zentrale | Reiter `groups` | prüfen (**unsicher**) |
| **Clubs** | Clubs, Beiträge, Tickets, Bans, Partner, Aufgaben, Punkte, Bühne | `nexusclubs.php` + `clubs*.php`, Web: `nw_club_*` in `nexusweb.php`, Reiter `clubs` | gering – gleiche Logik (`cl_action`); Club-Chat-Link, Bühne ↔ Voice (neu, s. 2) |
| **Event-Kalender** | Club-Events, RSVP | `calendar.php`/`events.php`, Reiter `clubs`/`cal` | gering |
| **Gemeinsam** (`nexus-together.js`) | gemeinsame Aktivitäten/Sessions | **fehlt** | Inhalt der Funktion zuerst lesen (**unsicher**) |
| **Chat** (1:1, E2E) | X3DH + Double Ratchet, Signal-Variante (nur Desktop), Bilder, Sprachnachrichten, Anrufe über coturn | `nexuschat.php` (Briefkasten) fertig, **Web-Client fehlt** (kein `nexuschat` in `nexus.php`) | **größte Lücke:** E2E im Browser (Schlüssel im Browser, mehrere Geräte, Geräte-Sicherheitsnummern) |
| **Chaträume** | Server/Kategorien/Kanäle/Rollen/Rechte (`rooms.php`, 902 Zeilen), 🔒 E2E-Kanäle, Mod, Audit | Backend vollständig (`nexuscomm.php` Aktionen `rooms`, `srv_*`, `room_*`), `nw_*`-Brücke **ohne** Räume | Web-UI + `nw_room_*`-Aktionen in `nexusweb.php`; 🔒-Kanäle brauchen Browser-Krypto (`roomcrypt.js` portieren) |
| **Sprachräume** | Mumble-Client in Node (`mumble.js`, `mumble-udp.js`, `voice2.js`), Token via `api.php?r=voice/token`, Panik, PTT | Server komplett (`voice.php`, Ice-Authenticator `server/mumble-auth/`, Admin-Tab `voice_tab.php`, `ghostnode-root.sh` Teil `voice`), **kein Browser-Client** | Abschn. 2 |
| **Foto-Alben** | E2E-Alben (`albums.php`, `nexusalbum.php`; Schlüsselverteilung in der App über die Chat-Sitzungen) | Backend fertig, **kein Web-Client** | hängt an E2E-Chat im Browser (Schlüsselverteilung); Etappe nach Chat |
| **Direkt-Zugriff (Strg+D)** | ID/Link aus Zwischenablage erkennen und öffnen | **fehlt** | klein: Web-Befehlspalette, gleiche Erkennungsregeln |
| Feed, Entdecken, Pulse, Steckbriefe | vorhanden | vorhanden (`nw_feed`, `nw_pulse`, `nw_sb_*`) | keine |

Bereits vorhanden und wiederverwendbar: Konto-Brücke VRChat↔GhostID (`nxweb_who`), Rechte `nexus.community`, `voice.admin`, `voice.moderate`, Moderations-/Sanktionstabellen (`comm_sanctions`), AutoMod, ActivityPub-Hook, coturn (`server/module/18-turn.sh`, TURN-Zugang je Konto über `nexuschat.php?a=turn`).

## 2. Sprache im Browser (GhostVoice Web)

### 2.1 Ausgangslage
Der Mumble-Server (`voice.<domain>`, 64738 TCP/UDP) hat schon: Ice-Authenticator (`ghostnode-mumble-auth`, GPL-2.0-or-later, Anmeldung nur mit Einmal-Token `gnv1.…` der Webseite, 120 s), Kanalbaum + ACL aus der Datenbank (`voice_channels`, Gruppen `gn_*`), Fremd-Client-Regel (`foreign_clients=admin`), Panik, Audit. **Jede Lösung muss diese Anmeldung und ACL mitbenutzen** – sonst entstehen zwei Rechtesysteme. Browser können weder rohes TCP noch UDP, also braucht jede Lösung einen Dienst dazwischen.

### 2.2 Optionen

**(a) mumble-web + mumble-web-proxy** (Browser ↔ WSS/WebRTC ↔ Proxy ↔ Mumble)
- mumble-web (Johni0702): Lizenz **ISC**, 177 Commits, **keine GitHub-Releases**, nicht archiviert; Autor selbst: „viele Funktionen fehlen, besonders Verwaltung“; WebRTC-Zweig nicht rückwärtskompatibel zum Hauptzweig. Quelle: https://github.com/Johni0702/mumble-web
- mumble-web-proxy: Lizenz **AGPL-3.0-or-later** (kompatibel), Rust, 41 Commits, **keine Releases**; braucht eine Mumble-Protokollerweiterung, die laut README „nicht stabilisiert“ ist und sich ändern kann; baut nur aus Quellen (libnice, OpenSSL, clang). Quelle: https://github.com/Johni0702/mumble-web-proxy
- Wartungsstand: Docker-Image des Proxys laut Suche seit > 3 Jahren nicht aktualisiert; Forks (z. B. netzbegruenung, ailox) existieren, **kein belegter aktiver Fork für 2026** → **unsicher**, Datum des letzten Commits bei beiden vor dem Bau auf der GitHub-Seite prüfen (hier war GitHub-API nicht erreichbar).
- Passt nicht zur Token-Anmeldung: Proxy reicht Benutzername/Passwort durch, kennt weder `gnv1`-Token noch unsere Gruppen; Mumble 1.5-Verhalten ungetestet (**unsicher**). Erweiterung des Proxys = fremden Rust-Code pflegen.
- Urteil: gut als **Referenz** (ISC/AGPL, Architektur lesen, Herkunft im Code nennen), **nicht** als Abhängigkeit.

**(b) Eigener WebRTC-SFU (LiveKit / mediasoup / Janus) mit Brücke zu Mumble**
- LiveKit-Server: **Apache-2.0** (kompatibel), aktiv, Rechte über JWT, Moderations-API, UDP/TCP/TURN, Egress/Ingress/SIP als getrennte Projekte. Quelle: https://github.com/livekit/livekit (Version/Datum **unsicher**, nicht abrufbar). mediasoup: ISC (Bibliothek, kein fertiger Server). Janus: GPL-3.0 (als getrennter Prozess okay, mehr Eigenbau).
- Problem: Mumble und SFU sind zwei getrennte Räume. Eine Brücke müsste je Kanal Teilnehmer beider Seiten mischen oder weiterleiten (Opus-Streams, Umrechnung Mumble-Sprecherliste ↔ SFU-Tracks, Rechte doppelt abbilden, Flüstern/Zielgruppen gibt es im SFU nicht). Viel Eigenbau, zusätzliche Latenz, und die App müsste für „dieselben Kanäle“ trotzdem Mumble sprechen.
- Stärke: Video/Bildschirmfreigabe, große Räume, gute Browser-Qualität (Jitter-Buffer, FEC, Echo-Unterdrückung durch WebRTC-Stack).
- Urteil: **zu aufwendig für das Ziel „gleiche Kanäle“**. Später optional für Video/Bühne (Stage) als eigenes Zusatzprodukt.

**(c) Matrix-Anrufe (Element Call / LiveKit)**
- Element Call: **AGPL-3.0 oder kostenpflichtige Element-Lizenz** (Doppellizenz, New Vector Ltd), braucht MatrixRTC-Transport = LiveKit-Server + Matrix-Homeserver. Quelle: https://github.com/element-hq/element-call
- Passt zu GhostChat (Matrix), aber **nicht** zu Mumble-Kanälen/ACL: andere Räume, andere Rechte, App-Nutzer säßen nicht im selben Kanal. Gut für Anrufe innerhalb GhostChat – **nicht** Teil von GhostCommunity.
- Urteil: getrennt halten, kein Ersatz.

**(d) Eigene Brücke „ghostvoice-bridge“ auf Basis der vorhandenen eigenen Mumble-Umsetzung (Empfehlung)**
Die App hat bereits eine eigene, getestete Mumble-Protokoll-Umsetzung in Node (`backend/mumble.js` Steuerkanal/Protobuf, `backend/mumble-udp.js` Sprachpakete, Altformat + Protobuf-UDP ab 1.5, OCB2). Daraus entsteht ein kleiner Dienst:
- Browser ↔ **WSS** (Steuerung + Opus-Frames, JSON/Binär) ↔ Brücke ↔ je Browser-Sitzung **ein MumbleClient** (TLS 64738, Sprache über **UDPTunnel**, also TCP – kein UDP nötig) ↔ murmur.
- Opus wird **nicht umkodiert** (Durchleitung): Browser kodiert mit WebCodecs `AudioEncoder` (Opus) bzw. Fallback libopus-WASM (BSD-3, Lizenz prüfen und eintragen), Brücke packt in Mumble-Pakete; umgekehrt dekodiert der Browser je Sprecher (`AudioDecoder` → GainNode je Person → Lautstärke je Person).
- Anmeldung: Browser holt Einmal-Token über die Webseite (Sitzungs-Cookie statt GhostID-Bearer, gleiche `vo_issue()`-Logik, gleiche ACL/Gruppen/Panik) und übergibt es der Brücke; **keine neue Rechtetabelle**. Brücke meldet sich bei murmur mit Release-Kennung „GhostVoice Web“ → in `foreign_clients`-Regel als erlaubter Client aufnehmen.
- Browser-Sicherheit: Wss nur von Webseiten-Herkunft (Origin-Prüfung), Token einmalig, Rate-Limit, Mikro nur nach Nutzeraktion (getUserMedia), Panik trennt die Brücke serverseitig.
- Nachteil: TCP-Tunnel hat Warteschlangen-Verzögerung bei Paketverlust (kein UDP). Für Sprache in normalen Netzen akzeptabel; **Stufe 2** (optional, **unsicher** ob nötig): WebRTC-DataChannel unreliable/unordered zwischen Browser und Brücke (Node: `node-datachannel`, MPL-2.0 – Lizenz, Pflege, Windows/Linux-Builds prüfen) – Opus-Frames weiter ohne Umkodierung.
- Browser-Unterstützung WebCodecs-Audio (Chrome/Edge sicher, Firefox/Safari **unsicher**) → deshalb WASM-Fallback einplanen.
- Eigenbau-Anteil klein, weil Protokollkern schon besteht und getestet ist. Lizenz: eigener Code, AGPL-3.0-only; Authenticator bleibt GPL-2.0-or-later (getrennter Prozess).

### 2.3 Vergleich (Kurz)

| Kriterium | (a) mumble-web | (b) SFU+Brücke | (c) Element Call | **(d) eigene Brücke** |
|---|---|---|---|---|
| Gleiche Kanäle wie App | ja | nur mit Mischer | nein | **ja** |
| Mit `gnv1`-Token + ACL | nein (Umbau) | Eigenbau doppelt | nein | **ja, ohne Umbau** |
| Mumble-Funktionen | Teil, Verwaltung fehlt | Teil | keine | **alle, die die Brücke durchreicht** |
| Lizenz zu AGPL-3.0-only | ISC / AGPL ok | Apache-2.0 ok | AGPL-Zweig ok | eigen, ok |
| Wartung | unklar (**unsicher**) | aktiv | aktiv | **eigene** |
| Aufwand | klein, aber Fremdcode pflegen | groß | mittel (anderes Ziel) | **mittel** |

### 2.4 Mumble-Funktionen im Web (Ziel)
Kanäle ansehen/betreten (nur laut ACL sichtbare), Push-to-Talk (Taste, Sprachaktivierung), Mute/Deafen (selbst), Moderation (`voice.moderate`: stumm, verschieben, werfen – serverseitig über ACL/Ice, kein Client-Recht), **Lautstärke je Person** (Browser), Textnachricht an Kanal/Person, **Flüstern** (Mumble-Ziele/„Shout“ durch die Brücke), Kanalverknüpfung (Link), Aufnahme-Hinweis (Mumble `recording`-Flag an alle sichtbar machen; eigene Aufnahme im Web nur lokal mit sichtbarem Hinweis), Kanalbeschreibung, Berechtigungs-Anzeige. **Positional Audio**: nur sinnvoll für Spiel-Anbindung (App/VRChat) – im Web **nicht** (kein Spiel); später evtl. für „Bühne“ (**unsicher**, nur auf Wunsch). Kanaladmin bleibt im bestehenden Admin-Tab (`voice_tab.php`), nicht im Client.

### 2.5 Server-Rolle im Root-Skript
Vorschlag `ghostnode voice web [install|update|status|remove]` (oder `ghostnode install --rolle=voiceweb`), neues Modul `server/module/2x-voiceweb.sh` im bestehenden Muster (`>>> gn-voiceweb`):
- Dienst `ghostnode-voiceweb` (systemd, eigener Benutzer, `NoNewPrivileges`, Node mit `--disallow-code-generation-from-strings`), horcht nur `127.0.0.1:<Port>`, nginx stellt `wss://voiceweb.<domain>/ws` bereit (TLS von Let's Encrypt, Teil `tls`; Origin-Prüfung). Unterstützt **anderen Server**: Brücke kann auf einem zweiten Host laufen (verbindet sich zu `voice.<domain>:64738` und holt Tokens-Prüfung nicht selbst – Token geht unverändert an murmur/Authenticator; Webseite prüft Sitzung). Die Besitzerin sagte, ein eigener/anderer Server sei nötig → **unsicher**, ob ein zweiter physischer Host gemeint ist oder nur eigener Dienst/Port; Plan trägt beides.
- Ports: 443/TCP (nginx, wss), zur Brücke ausgehend 64738/TCP; kein neuer UDP-Port in Stufe 1. Stufe 2 (WebRTC): UDP-Bereich (z. B. 40000–40100) + **coturn** (3478/5349, vorhanden) als ICE-Server.
- ufw (Teil `fw`), Backup-Hook `/etc/ghostnode/backup.d/` (keine eigenen Daten, nur Konfig), `ghostnode check` meldet Dienst + Erreichbarkeit, `ghostnode update` installiert/aktualisiert (Pflicht laut CLAUDE.md), Test in `tools/tests/server_root_test.sh`.
- Ressourcen: pro Sitzung eine TLS-Verbindung + Opus-Durchleitung (kaum CPU); Obergrenze `voiceweb_max` je Server (Standard 100, Admin-Einstellung).

### 2.6 Empfehlung
**(d) eigene Brücke auf der eigenen Mumble-Umsetzung**, Selfhost-first, ohne Fremd-Laufzeitabhängigkeit; mumble-web (ISC) nur als Lese-Referenz für die Browser-Audio-Pipeline (Herkunft im Kommentar nennen). Gründe: gleiche Kanäle, ein Rechtesystem (Authenticator/ACL/Panik), alle Mumble-Funktionen bleiben, Lizenz sauber (eigener Code), Protokollkern liegt schon vor. LiveKit/Element Call bleiben getrennte spätere Optionen für Video und GhostChat-Anrufe. Vor dem Bau: **Prototyp** (1 Tag): Browser → Brücke → murmur 1.5.x, Latenz und Echo messen; Fallback-Entscheidung WebRTC-Stufe 2 danach.

## 3. Datenmodell, Sync, Rechte, Moderation

### 3.1 Prinzip
Fast alles liegt serverseitig schon (Modul „vrchat“-DB: `nexus_accounts`, `comm_*`, `club_*`, `album_*`, Chat-Briefkasten). Neu zu bauen ist hauptsächlich **Web-Oberfläche + dünne Brücke** (`nw_*`-Aktionen in `nexusweb.php`, die vorhandene Funktionen aufrufen – gleiche Prüfung wie `nexuscomm.php`, NSFW weiter serverseitig bei jeder Anfrage; die Web-Aktionen für GhostCommunity bieten 18+ gar nicht an).

### 3.2 Neue Tabellen (additiv, SQLite + MySQL, idempotent per Migration, nie Daten löschen)
- `gc_settings (k, v)` – Name (`GC_NAME`), Schalter je Teil (Chat, Räume, Voice-Web, Alben, Log, Netzwerk).
- `gc_friendlog (id, vrc_id, at, kind, subject, detail)` – nur falls Freundes-Log serverseitig gespeichert wird (Entscheidung 3.3); Aufbewahrung begrenzt, Lösch-Funktion in „Mein Bereich“.
- `gc_voice_sessions (id, user_id, started, ended, channel, client)` – Abrechnung/Audit für Voice-Web (nur Metadaten, nie Audio); sonst nur `voice_audit` (vorhanden) erweitern → **bevorzugt**, dann keine neue Tabelle.
- `gc_chat_devices_web (user_id, device, created, last)` – nur wenn Web-Geräte im E2E-Chat getrennt geführt werden (Geräteliste gehört sonst `nexuschat.php`; **unsicher**, vorhandene Geräte-Tabelle zuerst lesen).
- Keine neuen Tabellen für Profile, Clubs, Räume, Alben, Blocks (vorhanden). Änderungen an GhostProfile-Namen nur in Anzeigetexten/`i18n` (`assets/i18n/site.tsv` → `php tools/i18n-build.php`).

### 3.3 Sync App ↔ Web
- Konto: gleiche GhostID/VRChat-ID (`nxweb_who`), gleiche Tabellen → Chaträume, Clubs, Profile, Blocks, Alben sind sofort beidseitig (kein Sync nötig).
- **E2E-Chat und Alben**: Web ist ein weiteres **Gerät** (eigene Schlüssel im Browser, IndexedDB, nicht exportierbar markiert); bestehende Geräte verteilen Schlüssel nach den vorhandenen Protokollen (Chat X3DH/Double Ratchet „nexus-v1“; Alben/🔒-Kanäle über Chat-Sitzungen). Das Signal-Protokoll (libsignal) bleibt Desktop → Web nutzt „nexus-v1“ (Aushandlung `protos` existiert). Browser-Krypto: WebCrypto (X25519/Ed25519 je nach Browser, sonst WASM – **unsicher**, Browserunterstützung prüfen), Port von `e2ee.js`/`roomcrypt.js` (eigener Code, Tests mit Fixtures gegen Node-Version).
- **Freundes-Log, Netzwerk**: Datenquelle ist VRChat und die lokale App-DB. Vorschlag: Web zeigt nur, was der Server aus der eigenen VRChat-Anmeldung abrufen kann (`vrc_account`), **kein Upload des App-Logs** standardmäßig; optionaler Opt-in-Abgleich (verschlüsselt wie die Cloud-Backups, Passwort nur beim Nutzer) – Entscheidung der Besitzerin, **unsicher**.
- Panik: Web-Panik-Schalter wie in der Site („Panik = NSFW aus“) trennt zusätzlich Voice-Web (Standard „Mikro stumm“, per Person wählbar wie `panic_default`).

### 3.4 Rechte (`can()`)
Vorhanden weiterverwenden: `nexus.community` (Moderation), `voice.admin`, `voice.moderate`, `docs.access`. Neu (inc/core/site.php, Gruppe „Community“): `community.use` (Nutzung GhostCommunity im Web, Standard für verifizierte Konten), `community.admin` (Schalter, Texte, Namen), `voice.web` (Voice-Web nutzen; Standard an für Konten mit GhostID) – kein neues Recht für Räume (die haben ihre eigenen Rollen `comm_roles`). Gäste ohne GhostID: nichts (wie `VO_GUESTS=false`). Konto-Bann/Stummschaltung (`comm_sanctions`, `bans.php`) gilt unverändert auch im Web und trennt laufende Voice-Sitzungen (vorhandenes `vo_tokens_revoke_open()` + Brücke trennen).

### 3.5 Moderation/Blockieren
Eine Quelle: `comm_sanctions`, Raum-Rollen/Überschreibungen, Club-Bans, Chat-Blocks (`nexuschat.php block`), Meldungen (`report`, Album-Melde-Signatur). Web-UI „Blockiert & stumm“ liest/schreibt nur diese Tabellen. Voice: Blockieren einer Person = Browser setzt Lautstärke 0 und die Brücke verwirft deren Pakete für diese Sitzung (kein serverweites Verbot). Alles audit-geloggt (`rm_audit`, `voice_audit`).

## 4. Layout und Bedienung
- Eigene Seite `community.php` (Arbeitsname) im Stil der Hub-Seiten: **linke Seitenleiste wie die App** über `assets/css/hubside.css` (Gruppen **Ich** · **Freunde** · **Gruppen & Events** · **Austausch** wie in der App, plus Kopf mit **Direkt-Zugriff** und Strg+D), rechts Inhalt. Fenster/Pop-ups immer zwischen den Seitenleisten (Sidebar bleibt sichtbar).
- Inhalt als **4-Spalten-Raster** (`masonry.css`, Karten `sz-s|m|l|xl`; 2 Spalten schmal, 1 Telefon). Chat/Räume/Voice sind XL-Karten bzw. Vollbreite zwischen den Leisten.
- Apple-HIG-Basics (`hig.css`): Text ≥ 12 px, Kontrast ≥ 4,5:1 in allen Themes (auch „Warm“, Test `build-theme-warm.php`), Trefferflächen ≥ 28 px (44 px Touch), sichtbarer Fokus, volle Tastaturbedienung (PTT-Taste einstellbar, Mute/Deafen-Kürzel), Reduce Motion/Transparency/Kontrast, Blur nur auf schwebenden Leisten, je Ansicht eine Hauptaktion. Keine Inline-Skripte (CSP), keine externe Schrift.
- Voice-Leiste: dauerhaft sichtbare, schmale Steuerleiste (Mikro, Stumm, Taub, Verlassen, Pegel), Zustand nie nur per Farbe.
- Bestehendes `nexus.php` bleibt zunächst (für 18+ und Pulse); GhostCommunity ersetzt dessen Community-Reiter schrittweise, bis nur eine Oberfläche übrig ist (Weiterleitung 301, gleiche Sitzung).

## 5. Etappen, Aufwand, Routing

Aufwand grob in Arbeitstagen (ein Entwickler mit Helfern), jeweils inkl. Tests; „unsicher“ = Schätzung ohne genaue Prüfung.

| Etappe | Inhalt | Aufwand | Modell |
|---|---|---|---|
| 0 | Bestandsprüfung `nexus.php` vs. App (Lückenliste verifizieren), Konstante `GC_NAME`, Umbenennung GhostProfile, Rechte | 1–2 | Haiku (Recherche) + Sonnet |
| 1 | Seite `community.php` mit Seitenleiste/Raster; Ich + Freunde + Clubs/Kalender/Gemeinsam aus vorhandenen `nw_*`; Direkt-Zugriff; Blockiert & stumm | 5–7 | Sonnet |
| 2 | Chaträume im Web (`nw_room_*`, UI für Server/Kanäle/Rollen/Mod, ohne 🔒) | 6–8 | Sonnet (Rechte-Teile: Opus-Review) |
| 3 | **Voice-Web-Prototyp** (Brücke + Browser, 1 Kanal, PTT) | 3–4 | Opus (Protokoll/Sicherheit) |
| 4 | Voice-Web komplett: Kanalbaum, Mute/Deafen, Lautstärke, Flüstern, Mod, Panik, Admin-Schalter, Root-Rolle `ghostnode voice web`, Tests (Mock-Mumble) | 8–12 | Opus bauen + prüfen (Auth/Tokens/Rechte), Sonnet für UI |
| 5 | E2E-Chat im Browser (Geräte, Schlüssel, Sicherheitsnummern, Bilder, Sprachnachrichten, Anrufe über coturn) | 10–15 | Opus (Verschlüsselung) |
| 6 | 🔒-Kanäle + Foto-Alben im Web (Schlüsselverteilung) | 6–10 | Opus |
| 7 | Freundes-Log, Gemeinsames Netzwerk (nach Entscheidung 3.3) | 3–5 | Sonnet |
| 8 | Abschluss: i18n (de/en/fr/ja im Web `site.tsv`), Hilfe/Doku, README/Changelog, Umstellung/301, Last-/Browser-Test | 3–4 | Haiku (Texte/Übersetzung), Sonnet |

Gesamt grob **45–70 Tage**, Etappen 1, 2 und 3 können parallel laufen (getrennte Worktrees, höchstens 2 Opus / 3 Sonnet / 4 Haiku gleichzeitig). Routing nach CLAUDE.md: Sonnet Standard, Opus immer bei Verschlüsselung, Anmeldung/Tokens, Rechte, Bans, Backups (bauen **und** prüfen); Haiku Dokumentation/Übersetzung; Lead startet nur selbst alle Tests (volle PHP-Suite SQLite **und** MySQL, `server_root_test.sh`, `socialapi npm test`, App-Tests der Brücke) und pusht. Vor jeder Routing-Entscheidung Skill `anthropic-skills:model-routing` laden.

Tests: Mock-Mumble-Server für die Brücke (kein echtes Konto), Token-/ACL-Tests wie `tools/tests/voice_test.php`, Krypto-Fixtures gemeinsam mit der App, Browser-Smoke per Headless (sofern verfügbar, **unsicher**), Live-Check gegen den echten Server nur durch den Lead.

## 6. Offene Fragen (kurz)
1. Eigener Server = zweiter physischer Host oder nur eigener Dienst/Port/Subdomain? (**unsicher**; Plan trägt beides.)
2. Endgültiger Name statt „GhostCommunity“ (Konstante, jederzeit änderbar).
3. Freundes-Log/Netzwerk im Web: nur live aus VRChat oder optional App-Daten (verschlüsselt) hochladen?
4. E2E-Chat im Browser: Schlüssel nur im Browser-Speicher (geht bei Cache-Löschung verloren) oder mit verschlüsselter Sicherung (Passwort der Person)?
5. Voice-Web: TCP-Tunnel für Stufe 1 ausreichend, oder gleich WebRTC? (Prototyp entscheidet.)
6. Safari/Firefox-Mindestversionen für WebCodecs-Opus (**unsicher**) – oder WASM-Opus als einziger Pfad?
7. Soll `nexus.php` am Ende nur noch auf GhostCommunity weiterleiten (außer 18+, Pulse)?
8. 18+-Anbindung später: eigener Plan; GhostCommunity bietet dafür nur einen leeren, abgeschalteten Einhängepunkt (Vorschlag: keiner).

## Nachtrag Besitzerin (2026-12-18): Furry und LGBTQIA+ in GhostCommunity

Die Community-Funktionen bekommen eigene Bereiche (jugendfrei, 18+ bleibt in Ghost18):
- **Furry:** Furry Hub (`furhub.php`: Fursona, Spiele, Fluffogotchi, Community-Links) wird Teil von GhostCommunity –
  Fursona im GhostProfile (Art, Farben, Ref-Sheet-Bild über GhostDrop), Fursona-Suche, Furry-Clubs/-Events,
  Con-Kalender, Furry-Sprachräume. Inspiration Barq (barq.app) nur als Idee, eigene Umsetzung.
- **LGBTQIA+:** freiwillige Profilfelder (Pronomen, Identität – frei wählbar, nie Pflicht, Sichtbarkeit je Feld:
  privat / Freunde / alle), Safe-Space-Clubs und -Räume, Pride-Events im Kalender, Hilfe-/Beratungslinks (DE/EU).
- **Schutz:** sensible Angaben (Art. 9 DSGVO) nur mit ausdrücklicher Einwilligung, nie in Suche/Exporten für Fremde,
  Löschung jederzeit; Melden/Blockieren mit Vorrang für Hass gegen Furry/queere Menschen; Moderation per AutoMod-Liste.
- Seitenleiste: neue Gruppe „Communities“ (🐾 Furry, 🏳️‍🌈 LGBTQIA+) unter „Gruppen & Events“.

> **Entscheidung Besitzerin (2026-12-18):** Der Web-Sprachdienst (`ghostvoice-bridge`, Dienst `ghostnode-voiceweb`) läuft auf dem **jetzigen Server** als eigener Dienst mit eigener Subdomain/WSS-Pfad – kein zweiter Host. Das Root-Skript soll einen späteren Umzug auf einen zweiten Host trotzdem erlauben (Ziel-Adresse als Einstellung).

## Extra-Etappe „Föderation“ (Besitzerin 2026-12-18 – geplant für 19.12.2026)

GhostCommunity selbst als Teil des Fediverse (ActivityPub), aufbauend auf inc/modules/activitypub.php (Version 1: nur ausgehend, Opt-in, global `ap_enabled`). Voraussetzung: Zugang über GhostID statt VRChat (#113).
1. Empfangen: Antworten/Likes/Boosts von außen unter Community-Beiträgen (gefiltert, moderierbar, nie 18+).
2. Folgen nach außen: mit der GhostID `@jemand@server` folgen, Beiträge in „Folge ich“.
3. Clubs als Fediverse-Gruppen (FEP-1b12, Idee wie Lemmy/Friendica – eigene Umsetzung).
4. Events föderiert (ActivityStreams `Event`, Idee wie Mobilizon/Gancio – eigene Umsetzung).
5. Moderation: Server-Sperrlisten, Meldungen von außen, Medien-Zwischenspeicher mit Aufräumen.
6. Handle-Konflikt klären: `@name@ghostnode-labs.dev` darf nicht zugleich GhostSocials (Mastodon) gehören.
Nie föderiert: 18+/18++, LGBTQIA+-Angaben (außer ausdrücklich öffentlich), E2E-Chat/Alben, Blockierlisten, Gemerkt.
Bau + Prüfung: Opus (fremde Inhalte, Signaturen = sicherheitskritisch).
