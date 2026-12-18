# Ghost18 – Plan: 🔞-System der App als eigenständige Funktion der Webseite (Stand 2026-12-18)

> **Nur Plan, nichts gebaut.** Interne Datei: Details zum 18+-Bereich stehen hier, damit gebaut werden kann. Öffentliche Texte
> (README, changelog.php, Roadmap, Hilfe außerhalb des Tors) schreiben weiterhin nur „🔞 ***“; Details später in `CHANGELOG-NSFW.md`.
> Wo etwas nicht sicher ist, steht **unsicher**.

## 0. Namen (Entscheidung der Besitzerin, 2026-12-18)

| Wofür | Name | Konstante (Vorschlag) |
|---|---|---|
| **Systemname**: Pfade, Dateien, Rechte, Root-Befehle, Konstanten, Tabellen, Links/Menüs **außerhalb** des Tors, Suche, Startseite, Open-Graph, Social, README | **Ghost18** | `G18_SYS = 'Ghost18'` |
| **Anzeigename innerhalb** des 18+-Bereichs der Webseite (erst nach bestandenem Tor im HTML) | **GhostSex** | `G18_DISPLAY = 'GhostSex'` |
| Nexus-Profil (Community-Profil, `me.php`/`u.php`, Nexus Web) | **GhostProfile** | `GP_NAME = 'GhostProfile'` |
| 18+-Teil des Profils | **Ghost18Profil** | `G18P_NAME = 'Ghost18Profil'` |

- Alle Konstanten in **einer** Datei (`inc/modules/ghost18.php`). `G18_DISPLAY` darf **nur** aus Code kommen, der nach `g18_gate()` läuft.
  Außerhalb des Tors (Menüs, Suche, Startseite, OG/Social, README) nie „GhostSex“ – dort „Ghost18“ bzw. „🔞 ***“. Ein Test sucht „GhostSex“ in allen
  Ausgaben ohne Tor (Startseite, Menü, `search.php`, Feeds, OG-Tags, Fehlerseiten, `api.php`, README) → muss 0 Treffer haben.
- Dateinamen neutral und stabil: `g18.php` (Einstieg + Unterseiten `?s=…`), `g18api.php` (JSON-Aktionen). Der Pfad bleibt, auch wenn der Anzeigename sich ändert.
- Recht: `ghost18.use` (zusätzlich zu Verified 18+, nie allein ausreichend). Root-Befehl (falls nötig): `ghostnode ghost18 …`.
- Umbenennung GhostProfile/Ghost18Profil: nur UI-Texte (DE/EN/FR/JA) in Webseite **und** App (Repo vrc_nexus, `renderer/i18n/*.tsv`); interne Namen
  (`comm_profiles`, `nsfw_facts`, `nexus-profile18.js`) bleiben. Außerhalb des Tors erscheint „Ghost18Profil“ nie mit Inhalt.
- Nicht Teil dieses Plans: Furry- und LGBTQIA+-Funktionen gehören laut Besitzerin in die **Community-Funktionen** (SFW, GhostProfile/`furhub.php`) – eigener Plan.

## 1. Bestand

### 1.1 App (VRC Nexus, `apps/vrc-nexus`) – Seitenleiste 🔞 und was dahinter steckt

| Bereich (App) | Kann (kurz) | Code |
|---|---|---|
| **Übersicht** | Status, Panik, Privat-Modus, SFW/NSFW-Avatarpaare, Grenzen-Karte, 18+-Instanz, Einwilligungs-Karte | `nexus-nsfw.js`, `backend/nsfw.js` |
| **Spielzeug** | Intiface/Buttplug v3 (eigene Umsetzung der Spec, WebSocket `127.0.0.1:12345`), Gerätekarten, ALLES STOPPEN, Höchststärke, Quellen aus dem Avatar (SPS/OGB/TPS) über OSC, Stroker, Vorlagen | `nexus-toys2.js`, `nexus-toylinks.js`, `backend/toys.js`, `toysrc.js` |
| **Lust & PCS** | PCS-Anbindung, Lust-Meter, Höhepunkt/Edging, Puls, Stimme, Consent-Ampel, Aftercare | `nexus-nsfw2.js` |
| **Labor** | Zeitleisten-Muster `t:…`, Muster-Mixer `m:…`, Puls-Deckel, Sanft an/aus, Gruppen, private Statistik (nur senken) | `nexus-nsfw7.js`, `backend/toylab.js` |
| **Editoren** | Toy-Editor (Punkte, Generatoren, Beat-Sync), Lust-Editor (Kurve, Stufen) | `nexus-nsfw8.js` |
| **Kreativ** | Test-Modus mit virtuellem Spielzeug, Avatar-Check (OSC/OSCQuery), Kompatibilitäts-Test/-Liste, Menü-Vorlagen, Muster-/Szenen-Packs, Melden/Sperren, Profile je Partner, Aufnahme → Muster, Creator-Hinweise | `nexus-kreativ.js`, `backend/nsfwkreativ.js` |
| **Extras** | Funscript-Player, Spiele, Aufnahme/Wiedergabe, Profile je Avatar, Welt-Brücke (VRChat-Log), Musik als Quelle | `nexus-nsfw3.js`, `backend/toyplay.js` |
| **Spielereien** | Muster-Knöpfe, Tempo/Stärke/Dauer, Würfel/Roulette/Edging-Spiel | `nexus-nsfw.js` (`funHtml`), `nexus-nsfw2.js` |
| **Fernsteuerung** | Nexus ↔ Nexus über VRChat-ID, Freigabeliste, Partner-Schlüssel + signierte Befehle (9.4), Heimnetz-Pairing; Weg über `toyrelay.php` bzw. `nexus-live` | `backend/toyremote.js` |
| **Sammlung** | eigene 18+-Welten/Avatare (lokal, verschlüsselt), Tags/Notiz/Bewertung, Auswahl im 18+-Profil zeigen | `nexus-nsfwcol.js`, `backend/nsfwcol.js` |
| **Fantasien** | Fantasie-Baukasten (Titel, Ort, Stimmung, 2–4 Rollen, Grenzen, Safeword), als Karte teilen | `nexus-nsfw4.js`, `backend/nsfwsafe.js` |
| **Paar-Profil** | zwei freigegebene Konten, beide bestätigen jede Änderung (Server: `adult_couples`) | `nexus-adult.js` ↔ `inc/modules/adult.php` |
| **Vorlagen** | Bibliothek Fantasien/Szenen, Bewertung, Lizenz, Melden (Server: `adult_templates` …) | `nexus-adult.js` ↔ `adult.php`, `adult99.php` |
| **18+-Zentrale** | gemeinsame Grenzen (max. Stärke, Fernsteuer-Grenze, an/aus je Funktion, Panik-Aktionen), Einwilligung je Funktion, Abgleich nur E2E (`x:nsfw_hub`, „anderes Gerät darf nur sicherer machen“), Sicherheits-Prüfung, Export `.gn18`/Löschen | `nexus-nsfw94.js`, `backend/nsfwhub.js` |
| **Grenzen & Sicherheit** | Grenzen-Profil (Ja/Vielleicht/Nein + Notiz, verschlüsselt lokal), Safeword überall gleich, Privat-Modus 2.0, lokales Protokoll, Geräte-Profile | `nexus-nsfw4.js`, `nsfwsafe.js` |
| **Sicherheit** | Sicherheits-Check, eigene Sperrliste, gemeinsame Sperrliste mit Vertrauenspersonen (E2E) | `nexus-nsfw6.js` |
| (auch: **Vertrauen & Fürsorge**) | Vertrauensliste mit Stufen, Check-in-Timer, Aftercare, Event-Ampel, Gruppen-Safeword (E2E über Nexus-Chat) | `nexus-nsfw5.js`, `backend/nsfwcare.js` |
| (auch: Steckbrief 18+) | Rolle, Verhalten, Kontakte, Safer-Sex, Gastgeber, Kinks „erhalten/geben“ | `nexus-profile18.js` ↔ `comm_profiles.nsfw_facts` |
| (auch: Handy, Stream Deck 🔞, Uhr) | Fernbedienung, zweites SD-Plugin, Uhr-Panik | `sdadult.js`, `watch.js` |

App-Grundsätze, die mitwandern: Freigabe = Verified 18+ (serverseitig) **und** bewusster NSFW-Schalter, auch für die Besitzerin; Einwilligung je
Funktion vor erster Nutzung; Panik/Stopp/Safeword/Ampel-Rot immer ohne Einwilligung; alles kann nur **senken**; private Daten bleiben lokal/E2E.

### 1.2 Webseite (dieses Repo) – was es schon gibt

| Baustein | Wo | Wiederverwendbar für Ghost18 |
|---|---|---|
| **Verified 18+** | `nx_verified18()` (VRChat-Bestätigung `age_src=web` oder manuelle Freigabe der Besitzerin `age_src=manual`, ≤ 90 Tage), `nx_nsfw_allowed()` (Panik, NSFW-Schalter, Ein-Klick-Privat, Bann), `botsso_verified18($u)` = **die eine** Prüfung je Webseiten-Konto | **ja – Kern des Tors** |
| Darkroom-Tor | `dr_deny_reason()` (Login, Vorschau, gesperrt/abgelaufen/gebannt, Wartung, Panik, Recht, Verified 18+), `dr_issue_reason()` (+ Sicherheitsstufe der Anmeldung + 2FA) | **ja – Vorbild für `g18_gate()`** |
| Not-Aus | `nx_panic_on()` (`discord_nsfw_off`) – 18+ überall aus | ja |
| Ein-Klick-Privat, Export `GN18`, Löschen | `inc/modules/adult94.php`, `daten18.php` | ja – um Ghost18-Tabellen erweitern |
| Regeln 18+ | `regeln18.php` | ja – verlinken |
| Medien NSFW | `medien.php` + `medien_nsfw.php`, `medien_gate()` | nur verlinken |
| GhostStrip/Darkroom | `darkroom.php`, `strip.php`, `stripapi.php` | nur verlinken |
| GhostStrip Chat | `chat18.php` (Matrix-Räume) | nur verlinken |
| Grok-Textfelder | `inc/modules/nsfwstart.php` (`NSFW_START_KEYS`, Platzhalter, `nsfw_start_parse/_save/_prompt/_editor_html`) | **ja – verallgemeinern** |
| 18+-Steckbrief | `comm_profiles.nsfw_facts` über `nc_nsfw_facts()` (Rolle, Verhalten, Kinks `[empfangen, geben]` mit −1…2), Kompatibilität in `nexuscomm.php` (nur Verbundene) | **ja – Grundlage Ghost18Profil + Kinks** |
| Paar-Profile, Vorlagen, 18+-Clubs, Einlass | `adult.php`, `adult99.php` (`adult_*`-Tabellen, `clubs.adult`) | ja – im Web schon da (Nexus Web „18+ / ERP“, `assets/js/nexus-web.js`) |
| Fernsteuerung | `toyrelay.php` + `toybox.php` (Briefkasten, 90 s, Absender vom Server), `nexusplus.php` `nxp_toy_*` (Partner-Links mit Ablauf, Obergrenze, erlaubte Muster, Consent, Not-Stopp, Protokoll), `nexus-live` (WebSocket, prüft über `toyrelay.php?a=who`) | **ja – Web als Steuernde ist schon gebaut** |
| 🔞 Stream Deck | `sdadult.php` | nur verlinken |
| Seitenleiste | `assets/css/hubside.css` (`hs-shell`, `hs-sgroup`, `hs-shead`) – genutzt von `furhub.php`, `d2nexus.php` | **ja** |
| Raster | `masonry.css/.js`, `hig.css` | ja |
| CSP | `inc/core/websec.php`: `connect-src 'self' https: wss:` | für Intiface lokal anpassen (nur Ghost18-Seiten), s. 2.1 |

**Lücken im Web:** Grenzen, Fantasien, Sammlung, Protokoll, Vertrauens-/Sperrliste existieren nur in der App (lokal/E2E). Kein Spielzeug-**Treiber** im
Browser (Web schickt nur Befehle an eine App). Keine gemeinsame Seite – 18+ ist über `nexus.php` (Reiter ERP), `medien.php`, `daten18.php`,
`regeln18.php`, `chat18.php`, `strip.php` verteilt.

**Befund:** `nc_nsfw_facts()` nimmt **beliebige** Kink-Schlüssel an (`/^[a-z0-9_]{2,32}$/`, bis 200) – es gibt keine feste Liste. Ausschlüsse (3.5)
lassen sich so nicht per Code erzwingen → mit E3 auf eine Positivliste umstellen (alte Schlüssel ohne Listeneintrag ausblenden, nicht löschen).

## 2. Je Bereich: im Web machbar?

Legende: ✅ machbar · 🟡 mit Einschränkung · 📱 bleibt App-only (Web zeigt nur Hinweis/Status).

### 2.1 Spielzeug im Browser – drei Wege

1. **Intiface-Brücke (empfohlen als erster Weg)**: Browser verbindet sich mit Intiface Central auf dem eigenen Rechner (`ws://127.0.0.1:12345`),
   eigene JS-Umsetzung des Buttplug-v3-Nachrichtenformats (wie `backend/toys.js`: RequestServerInfo, StartScanning, ScalarCmd, LinearCmd,
   RotateCmd, StopDeviceCmd, StopAllDevices, Sensor/Battery). Alle Geräte, die Intiface kennt; kein Bluetooth im Browser nötig.
   - CSP nur auf Ghost18-Seiten um `ws://127.0.0.1:12345 ws://localhost:12345` erweitern (eigener Port: **unsicher**, wie weit erlauben).
   - **unsicher:** Chrome „Local Network Access“ (Abfrage für Zugriffe öffentlicher Seiten auf localhost) und das Verhalten von Firefox/Safari bei
     `ws://` auf Loopback aus einer `https://`-Seite – vor dem Bau in allen Browsern ausprobieren.
2. **Web Bluetooth direkt**: nur Chromium (Chrome/Edge/Opera Desktop, Chrome Android); **nicht** Firefox, **nicht** Safari/iOS. Jedes Hersteller-Protokoll
   müsste selbst umgesetzt werden (großer Aufwand). Die Geräteliste von buttplug (`buttplug-device-config`) ist laut Projekt BSD-3-Clause
   (kompatibel mit AGPL-3.0) – **unsicher**, Lizenz der aktuellen Datei vor Nutzung prüfen; vrc_nexus-Regel „Buttplug-Spec eigene Umsetzung“ gilt.
   → **später/optional**, mit 2–3 verbreiteten Protokollen anfangen.
3. **Über die App** (schon da): Web schickt Befehle über `toybox`/`nexus-live` an die eigene App bzw. die eines Partners (`nxp_toy_*`).

Pflicht im Browser-Treiber: ALLES STOPPEN immer sichtbar (auch ohne Einwilligung), Höchststärke clientseitig **und** aus der Zentrale,
Totmann: Tab versteckt/geschlossen, Verbindung zur Seite weg, Tor fällt, Panik → `StopAllDevices` (`visibilitychange`, `pagehide`, Herzschlag ≤ 5 s).

### 2.2 Bereiche

| Bereich | Web | Wie |
|---|---|---|
| Übersicht | ✅ | Status (Tor, Panik, Privat, Einwilligungen), Links zu Medien/GhostStrip/Chat/Regeln/Daten, Grok-Texte |
| Spielzeug | 🟡 | Intiface-Brücke (2.1); Quellen aus dem Avatar (SPS/OGB/TPS via OSC) 📱 |
| Lust & PCS | 📱/🟡 | PCS/Lust-Meter brauchen VRChat-OSC → App. Web: Lust-Editor (Kurve) und Ampel-Anzeige; Puls aus `nxp`-Puls (**unsicher**, Verzögerung) |
| Labor | ✅ | reine Rechenlogik (`toylab.js`, `toysrc.js`) neu in Browser-JS (eigener Code, gleiche Formate `t:`/`m:`), Statistik nur im Tresor |
| Editoren | ✅ | Toy-Editor/Lust-Editor als Canvas/SVG; Beat-Sync mit lokaler Datei über Web Audio (nichts hochladen) |
| Kreativ | 🟡 | ✅ Test-Modus (virtuelles Spielzeug), Packs Export/Import mit Prüfung, Kompatibilitäts-Liste, Menü-Vorlagen, Creator-Hinweise; 📱 Avatar-Check/Kompatibilitäts-Test (OSC) |
| Extras | 🟡 | ✅ Funscript-Player (lokale Datei), Spiele, Aufnahme → Muster; 📱 Welt-Brücke, Profile je Avatar; Musik-Quelle nur aus Tab-Audio (**unsicher**) |
| Spielereien | ✅ | Muster-Knöpfe, Würfel/Roulette/Edging |
| Fernsteuerung | ✅/🟡 | Steuern: vorhandenes `nxp_toy_*` übernehmen. Empfangen im Browser: neuer `nexus-live`-Bereich `scope:"toyweb"` mit Webseiten-Sitzung statt App-Token (**neu**). Signierte Partner-Befehle (9.4) per WebCrypto – ob das App-Format unverändert passt: **unsicher** |
| Sammlung | ✅ | Liste im Tresor (E2E); Beitreten/Tragen nur als Link |
| Fantasien | ✅ | Baukasten im Tresor (E2E); „teilen“ = bewusst als Vorlage veröffentlichen (dann server-lesbar, Moderation) |
| Paar-Profil | ✅ | vorhanden (`adult.php`), in Ghost18 einhängen; zeigt harte Grenzen beider (3.5) |
| Vorlagen | ✅ | vorhanden (`adult.php`, `adult99.php`), einhängen; „als Fantasie übernehmen“ → Tresor |
| 18+-Zentrale | ✅ | Web-Gegenstück zu `nsfwhub.js`: gemeinsame Grenzen über denselben E2E-Abgleich (`x:nsfw_hub`) – Web = weiteres Gerät, darf nur sicherer machen; Einwilligung je Gerät; Export/Löschen/Privat aus `adult94.php` |
| Grenzen & Sicherheit | ✅ | Grenzen-Profil im Tresor, verbunden mit Kinks (harte Grenzen = Stufe „nein“, 3.5); Safeword: Knopf + Tastenkürzel. **Keine** Spracheingabe über Web Speech API (Chrome schickt Audio an Google → CLOUD-Act-Regel) |
| Sicherheit | ✅ | Sicherheits-Check (Tor, Panik-Empfänger, CSP, Cache), Sperrliste im Tresor; gemeinsame Sperrliste E2E (**unsicher**: braucht E2E-Chat-Schlüssel im Browser) |
| Vertrauen & Fürsorge | 🟡 | Vertrauensliste/Aftercare im Tresor ✅; Check-in-Timer mit Alarm an Vertrauenspersonen braucht Server-Zeitgeber ohne Klartext (**unsicher**, eigener Entwurf) |

## 3. Datenmodell, Sync, Ghost18Profil, Kinks

### 3.1 Grundsatz: was darf der Server lesen?

| Daten | Server liest? | Speicher |
|---|---|---|
| Tor-Status (Verified 18+, NSFW, Privat, Panik) | ja (nötig) | vorhanden (`nexus_accounts`, Einstellungen) |
| Einwilligung je Funktion (nur Ja/Nein + Zeit) | ja (Server erzwingt) | `g18_consent` |
| Ghost18Profil-Felder / Kinks, die **bewusst** für „alle im 18+-Bereich“ freigegeben sind | ja | `nsfw_facts` / `g18_kink_pub` |
| Kinks „nur Freunde“ | nein – E2E je Freund (3.5) | `g18_share` |
| Paar-Profile, Vorlagen, Meldungen | ja (Moderation) | vorhanden (`adult_*`) |
| Partner-Links Fernsteuerung (Ablauf, Obergrenze) | ja | vorhanden (`nxp`-Tabellen) |
| **Grenzen, Fantasien, private Kinks, Sammlung, Protokoll, Statistik, Vertrauens-/Sperrliste, Muster, Geräte-Profile** | **nein – nur Chiffretext** | `g18_vault` |

### 3.2 Tabellen (additiv, SQLite + MySQL/MariaDB, in `nc_db()` = DB „vrchat“ wie `adult_*`)

- `g18_vault (owner, kind, ver, blob, updated, PK(owner, kind))` – Chiffretext je Bereich (`limits`, `fantasy`, `kinks`, `collection`, `log`, `trust`,
  `block`, `patterns`, `devprof`, `stats`); Größengrenze je Art; `ver` für Konflikt-Erkennung.
- `g18_consent (owner, feature, device, at, PK(owner, feature, device))` – Widerruf = Zeile löschen.
- `g18_profile_show (owner PK, fields, updated)` – welche Ghost18Profil-Felder sichtbar sind (Standard: keine).
- Kinks: `g18_kink_pub (owner, kink, level, role, updated, PK(owner, kink))`, `g18_share (owner, peer, kind, blob, updated, PK(owner, peer, kind))`,
  `g18_match_optin (a, b, at, PK(a, b))` – Details 3.5.
- Grok-Texte und Kink-Liste: **keine** Tabelle, Einstellungen (`g18_texts_json`, `g18_kinks_json`) wie `nsfwstart.php`.
- `owner` = VRChat-ID des Nexus-Kontos (wie alle `adult_*`), weil Verified 18+ am Nexus-Konto hängt. **unsicher:** soll Ghost18 ohne verbundenes
  VRChat-Konto gehen? Heute setzen alle 18+-Wege (auch Ausweis-Weg `alter18.php`) ein verbundenes VRChat-Konto voraus.
- Anlegen: Vorbild `ad_schema()` (idempotent beim ersten Gebrauch). **unsicher:** CLAUDE.md sagt „Schema nur über die vorhandenen Migrationen“ – `adult.php`
  legt aber selbst an. Vor dem Bau klären; Tests auf beiden DBs.
- Export/Löschen: `adult94.php` (`GN18`) und `daten18.php` um alle `g18_*` erweitern. Admin-Werkzeuge (`pma.php`, `tools/db.php export-sqlite`, Backup)
  sehen nur Chiffretext bzw. bewusst veröffentlichte Felder.

### 3.3 Tresor (clientseitige Verschlüsselung) und Sync App ↔ Web

- **Vorschlag:** gleiches Format wie `backend/settingsync.js` (scrypt N=2^17, r=8, p=1 → AES-256-GCM, Kopf als AAD), damit Web und App dieselben
  Blöcke lesen. Browser: WebCrypto (AES-GCM) + scrypt in JS – eigene Umsetzung oder geprüfte Bibliothek (z. B. `@noble/hashes`, MIT; Lizenz/Version
  prüfen, in `docs/third-party.md` eintragen). 128 MiB scrypt im Handy-Browser: **unsicher**, messen.
- Schlüssel: Tresor-Passwort (Vorschlag: dasselbe wie das Abgleich-Passwort der App). Nie zum Server; im Browser nur im Speicher bzw. als nicht
  exportierbarer `CryptoKey` in IndexedDB („auf diesem Gerät merken“, Standard aus). Später optional WebAuthn-PRF – **unsicher** (Browser-Unterstützung).
- Sync-Regeln der App: je Eintrag Zeit + Gerät, jüngste Änderung gewinnt, Grabsteine 90 Tage; Grenzen: anderes Gerät darf nur **sicherer** machen,
  Lockerungen als Vorschlag. Einwilligung immer je Gerät.
- App-Blöcke liegen heute als ein Block in `client.php sync_get/sync_put`. Empfehlung: eigener Block je Bereich (`g18_vault`), die App liest/schreibt
  ihn ab einer neuen Version (App-Änderung, E6); „streng lokal“ der App bleibt respektiert. **unsicher**, ob die Besitzerin das so will.
- Passwort verloren = Daten weg (klar anzeigen). Kein Wiederherstellungs-Weg über den Server.

### 3.4 Ghost18Profil

- Basis: vorhandener 18+-Steckbrief (`nsfw_facts`) + Kinks (3.5) + bewusst veröffentlichte Sammlungs-Einträge (Klartext-Kopie, nicht der Tresor) + Paar-Profil-Link.
- Sichtbar nur für die Person selbst und Betrachter mit vollem Tor (Verified 18+, NSFW an, nicht privat, keine Panik). Nie in `u.php`/`me.php` für andere,
  nie in Suche, ActivityPub/Föderation, Feeds, Widgets, Bot-API, Web-API, `mcpconn`, GhostSocial API, Sitemaps, OG-Vorschau.

### 3.5 Kinks & Fetische im Ghost18Profil (Nachtrag der Besitzerin, 2026-12-18)

Inspiration: die Furry-App Barq (barq.app) – **nur die Idee** (Kink-Profil mit Stufen und Übereinstimmung). Kein Code, kein Design, keine Listen-Texte
übernommen; eigene Umsetzung, Herkunft als Inspiration im Kopfkommentar des Moduls nennen.

**Liste (pflegt die Besitzerin)**
- Kategorien + Einträge als JSON (`g18_kinks_json`): `{"cats":[{"id","de","en"}], "items":[{"id","cat","de","en","hint_de","hint_en"}]}` – feste `id`
  (`/^[a-z0-9_]{2,32}$/`), Texte über die Grok-Textfeld-Mechanik (✎ → JSON einfügen, Vorschau, nur Besitzerin mit Passwort+2FA, Audit) plus fertiger Grok-Auftrag DE + EN.
- **Harte Ausschlüsse per Code** (nicht nur im Auftragstext): Minderjährige/kindlich, Nicht-Einvernehmliches, Tiere, Illegales.
  - Prüfung beim Speichern der Liste **und** beim Speichern/Anzeigen eines Profils: Sperrwort-Liste im Code (`G18_KINK_DENY`, DE/EN, Wortstämme +
    Schreibvarianten/Leetspeak-Normalisierung) gegen `id`, Namen und Hinweise → abgelehnt mit Grund; Fehler beim Prüfen = ablehnen.
  - Eintrag-`id`s nur aus der gepflegten Positivliste; freie Eigeneinträge **nicht** (Vorschlag) – höchstens „Vorschlag an die Besitzerin“ (gleiche Prüfung, Warteschlange).
  - Kein Freitext-Feld am Eintrag, das öffentlich wird (Notizen nur im Tresor).
  - Fester Hinweis (Code, nicht änderbar): „Furry/Fursona ist keine Tier-Darstellung“ – Furry-Inhalte bleiben erlaubt; Tiere (echte Tiere) sind ausgeschlossen.
    Die Sperrwort-Liste darf Furry-Begriffe (Fursona, Anthro …) **nicht** treffen – Test dafür. Abgrenzung im Einzelfall: **unsicher**, Besitzerin entscheidet über die Liste.
  - Prüfung von Altdaten: vorhandene `nsfw_facts.kinks`-Schlüssel ohne Listeneintrag werden ausgeblendet (nicht gelöscht, Befund 1.2).
- Unsicher: ob die Sperrliste selbst (Begriffe) im Repo stehen darf – Vorschlag: ja, als reine Wortliste in einer 18+-Datei, nie in öffentlichen Texten.

**Eintrag im Profil**
- Stufe: `liebe` · `mag` · `neugierig` · `nein` (= **harte Grenze**). Rolle: `gebend` · `nehmend` · `beides` (ersetzt die alten Zahlen −1…2 `[empfangen, geben]`;
  Umrechnung beim Lesen, altes Format bleibt lesbar).
- Sichtbarkeit je Eintrag: `privat` (nur Tresor) · `freunde` (Freunde mit Verified 18+) · `alle18` (alle mit vollem Tor). Standard: `privat`.
  - `privat` → nur im Tresor (`g18_vault` kind `kinks`), Server sieht nichts.
  - `freunde` → **Vorschlag E2E**: je Freund verschlüsselt (`g18_share`, Schlüsselaustausch über vorhandene E2E-Chat-Schlüssel der Apps/des Browsers). **unsicher**,
    ob im Browser schon E2E-Schlüssel verfügbar sind; Rückfall: server-lesbar mit Rechteprüfung „befreundet + beide voll freigegeben“ – nur nach Entscheidung der Besitzerin.
  - `alle18` → server-lesbar (`g18_kink_pub`), Auslieferung nur nach `g18_gate()` des Betrachters.
- **Harte Grenzen** (Stufe `nein`) sind im Paar-Profil für die Partnerin/den Partner **immer** sichtbar (auch wenn der Eintrag sonst `privat` ist) – nur innerhalb
  eines bestätigten Paares (`adult_couples.status='ok'`), als E2E-Freigabe an den Partner (oder server-lesbar nur für das Paar: **unsicher**, wie oben).
  Gleichzeitig fließen sie in „Grenzen & Sicherheit“ (gleiche Quelle, keine zweite Pflege).

**Übereinstimmung (Match)**
- Nur mit **beidseitigem Opt-in** (`g18_match_optin` in beide Richtungen; Widerruf sofort, löscht Zwischenergebnisse).
- Berechnung bevorzugt **im Browser/der App** aus den Einträgen, die der jeweils andere sehen darf; Ergebnis nicht auf dem Server gespeichert.
  Server rechnet höchstens über `alle18`-Einträge (die er ohnehin sieht). Harte Grenzen der einen Seite gegen „liebe/mag“ der anderen → deutlicher Hinweis.
- Nie Rangliste, nie „passende Leute finden“-Suche über alle (**unsicher**, ob gewünscht – Vorschlag: nein, nur zwischen zwei sich bekannten Profilen).

**Stufe 18++ (Kink-Rolle)**
- Im Repo **nicht vorhanden** (keine Fundstelle) – Einordnung als Vorschlag: zusätzliche Rolle `ghost18.kink` (oder Merker am Nexus-Konto) für Kategorien,
  die die Besitzerin als „18++“ markiert (`"tier":"18pp"` je Kategorie). Ohne die Rolle werden diese Kategorien weder angezeigt noch gespeichert.
- Vergabe **nur durch die Besitzerin**, auf Antrag (Formular im 18+-Bereich, Begründung, Ablauf wie manuelle 18+-Freigabe: Passwort+2FA, Notiz, Ablauf
  ≤ 90 Tage verlängerbar, Panik gilt, Audit; nie Admins/Bot/API). Setzt volles Tor voraus; fällt Verified 18+ weg, fällt 18++ mit weg.
- **unsicher:** was genau 18++ umfasst und ob es eine Rolle im Rechtesystem (`inc/core/site.php`) oder ein Feld am Nexus-Konto sein soll.

**Schutz:** wie Fantasien (Tresor, E2E), nie in Suche/Feeds/Exporten außerhalb des Tors; Export nur verschlüsselt über `daten18.php`; Panik/Privat
blenden alles aus; keine Kinks in Push-Texten, Bot, Discord, OG-Vorschau.

## 4. Pflicht-Schutz

### 4.1 Ein Tor: `g18_gate(?array $u): string` ('' = ok, sonst Grund)

Reihenfolge (fail closed, jede Anfrage neu, auch jede `g18api.php`-Aktion):
1. angemeldet, keine Vorschau-Sitzung, aktiv, nicht abgelaufen, nicht gebannt (`dr_banned`), keine Wartung;
2. `nx_panic_on()` → zu – gilt für **alle**, auch die Besitzerin; nur das **Aufheben** der Panik darf sie (wie heute mit `$ignorePanic`).
   (Brief sagte „Not-Aus außer Besitzerin“ – so gelesen; **unsicher**, falls gemeint war, dass die Besitzerin während Panik hinein darf: das würde die Regel „Panik gilt“ lockern und ist nicht vorgesehen.)
3. Recht `ghost18.use` – nie allein ausreichend;
4. `botsso_verified18($u)` (VRChat-Bestätigung oder manuelle Freigabe der Besitzerin mit Passwort+2FA, Nachweis, ≤ 90 Tage – nie Admins/Bot/API);
5. Ein-Klick-Privat aus (steckt in `nx_nsfw_allowed`);
6. Altersbestätigung je Konto + bewusster Opt-in „Ghost18 einschalten“ (Standard aus);
7. Einwilligung je Funktion (`g18_consent`) vor erster Nutzung; **Ausnahme:** Panik, Stopp, Safeword, Ampel-Rot, Status gehen immer;
8. Vorschlag: 2FA dieser Anmeldung wie `dr_issue_reason()` (**offene Frage**);
9. für 18++-Kategorien zusätzlich die Kink-Rolle (3.5).

Ohne Tor: neutrale Karte „🔞 ***“ (wie `regeln18.php`), kein 18+-Inhalt, kein „GhostSex“, keine Anzahlen.

### 4.2 Weitere Pflichten
- **Stop/Safeword:** Stopp-Knopf auf jeder Unterseite, Tastenkürzel, Safeword-Feld; Stopp-Pfad funktioniert auch, wenn das Tor während der Sitzung
  zufällt (Stopp schaltet nur ab). Ampel Rot sperrt bis bewusst Grün.
- **Grenzen:** jede Stärke = min(Regler, Gerät, Zentrale, Partner-Link, Puls-Deckel). Server prüft bei Fernsteuerung zusätzlich die Obergrenze des Links.
- **Panik = alles aus:** Seite bekommt Panik per `nexus-live`-Ereignis bzw. Abfrage ≤ 30 s → `StopAllDevices`, Tresor-Schlüssel aus dem Speicher,
  entschlüsselte Ansichten leeren, neutrale Seite. Panik-Knopf der Seite = Ein-Klick-Privat + Stopp (wie App).
- **Owner-Lock:** Besitzerin-Funktionen (Texte/Kink-Liste bearbeiten, manuelle Freigabe, 18++) nur Besitzerin + Passwort+2FA; Admins sehen keine
  Tresor-Inhalte, können aber jederzeit Panik/Abschalten auslösen.
- **Getrennte Speicher/Caches:** eigene Tabellen `g18_*`; Antworten `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`,
  Meta-Robots; Service-Worker (`sw.js`, `nexus-sw.js`) cachen `g18*` nie, Push-Texte neutral; kein `localStorage` für Inhalte (nur verschlüsselt in IndexedDB,
  Namensraum `g18`, Löschen bei Panik/Abmelden); eigene strenge CSP ohne Inline-Skripte.
- **Nie ohne Tor:** nicht in `search.php`, Feeds, Widgets, Sitemaps, OG/Social-Vorschau, `api.php`, `botapi.php`, `mcpconn`, `socialapi`, Föderation,
  Discord-Posts, Instagram-Bridge; Exporte nur über `daten18.php` (verschlüsselt). Tests prüfen „keine Referenz“ wie beim GhostStrip.
- Audit nur für Sicherheitsereignisse ohne Inhalt (Opt-in, Einwilligung, Panik, Tresor-Reset, Listen-Änderung, 18++-Vergabe).

### 4.3 Testmatrix (alle auf SQLite **und** MySQL; `tools/tests/ghost18_test.php`, Mocks)

| Zustand ↓ / Fläche → | `g18.php` HTML | `g18api.php` | Stopp/Panik | Ghost18Profil/Kinks fremd | Suche/Feed/API/Sitemap | Toy-Relay/Live |
|---|---|---|---|---|---|---|
| nicht angemeldet | neutral | 403 | – | nein | nie | nein |
| angemeldet, kein Verified 18+ | neutral | 403 | Stopp ok | nein | nie | nein |
| Verified 18+, NSFW/Opt-in aus | neutral + „einschalten“ | 403 | Stopp ok | nein | nie | nein |
| manuell freigegeben (gültig) | voll | ok | ok | ja (nach Sichtbarkeit) | nie | ja |
| manuell freigegeben (abgelaufen / ohne „by“) | neutral | 403 | Stopp ok | nein | nie | nein |
| voll, ohne Einwilligung der Funktion | Einwilligungs-Karte | 403 für Funktion | ok | – | nie | Funktion nein |
| voll, Ein-Klick-Privat | neutral | 403 | ok | nein („nicht verfügbar“) | nie | nein |
| voll, Panik an (auch Besitzerin) | neutral | 403 | Stopp ok, Aufheben nur Besitzerin | nein | nie | nein |
| voll, Wartung | neutral | 403 | Stopp ok | nein | nie | nein |
| gebannt / gesperrt / abgelaufen | neutral | 403 | – | nein | nie | nein |
| voll, ohne 18++ | 18++-Kategorien fehlen | 403 für 18++ | ok | 18++-Einträge nie | nie | – |
| Tor fällt während Sitzung | nächste Anfrage neutral | 403 | Totmann stoppt | – | – | Verbindung zu |

Dazu: „GhostSex“ in keiner Ausgabe ohne Tor; keine `g18`-Referenz in Such-/Feed-/API-Code; Kopfzeilen auf allen Ghost18-Antworten; Tresor-Testvektoren
App ↔ Web; „anderes Gerät darf nur senken“; Kinks: Sperrwörter abgelehnt (Liste und Profil, auch Schreibvarianten), Furry-Begriffe **nicht** abgelehnt,
unbekannte `id`s verworfen, Sichtbarkeit je Eintrag (privat/freunde/alle18), harte Grenzen nur fürs bestätigte Paar, Match nur bei beidseitigem Opt-in und
sofort weg nach Widerruf; Browser-Treiber-Unit-Tests (Node, Mock-Intiface) für Stopp, Höchststärke, Totmann; `server_root_test.sh` falls Root-Teile dazukommen.

## 5. Texte und Layout

- **Grok-Textfelder** (CLAUDE.md, nur 18+): feste Schlüssel (`G18_TEXT_KEYS`: `intro`, `toys_hint`, `consent_<funktion>`, `fantasy_hint`, `kinks_intro`,
  `care_hint`, `footer` …), sichtbare Platzhalter `[[Platzhalter: schlüssel – …]]`, besitzerinnen-only „✎ Texte bearbeiten → JSON einfügen“ (geprüft,
  maskiert, Vorschau), fertiger Grok-Auftrag DE + EN mit harten Grenzen (keine Minderjährigen, Einwilligung, keine Tiere, nichts Illegales); fester
  Schutzsatz per Code angehängt. Dieselbe Mechanik für die Kink-Liste (3.5). Umsetzung: Funktionen aus `nsfwstart.php` verallgemeinern (Schlüsselliste als
  Parameter) statt kopieren. Alle anderen Texte (Knöpfe, Fehler, Sicherheitshinweise) normal in `assets/i18n/site.tsv`.
- **Layout:** `hubside.css` (Leiste links | Inhalt volle Breite), Inhalt im 4-Spalten-Raster `sz-s|m|l|xl`; Fenster/Pop-ups zwischen den Leisten;
  Stopp-Knopf als einzige hervorgehobene Aktion fest oben. Akzent über `--hs-a`; Rot bleibt für Gefahr/Panik/18+, auch im Theme „Warm“.
- **Seitenleiste wie die App:**
  - **GhostSex** › 🏠 Übersicht
  - **Spielzeug:** 🎮 Spielzeug · 🔥 Lust & PCS (App-Hinweis + Lust-Editor) · 🧪 Labor · 🎛 Editoren · 🧰 Kreativ · ✨ Extras · 🎲 Spielereien · 🌐 Fernsteuerung
  - **Profil & Inhalte:** 🪪 Ghost18Profil (mit Kinks) · 🗂 Sammlung · 🎭 Fantasien · 💞 Paar-Profil · 📚 Vorlagen
  - **Sicherheit & Fürsorge:** 🧭 18+-Zentrale · 🛡 Grenzen & Sicherheit · 💗 Vertrauen & Fürsorge · 🛡 Sicherheit · 📜 Regeln (`regeln18.php`) · 🔒 Daten (`daten18.php`)
  - **Mehr 18+:** Medien NSFW · GhostStrip · GhostStrip Chat (nur wenn deren eigene Tore offen sind)
  - App-only-Einträge zeigen „📱 nur in VRC Nexus“ statt leerer Seite.
- HIG: Text ≥ 12px, Kontrast ≥ 4.5:1, Ziele ≥ 28/44px, Fokus sichtbar, Regler per Tastatur, `prefers-reduced-motion` für Muster-Vorschauen.
- Nexus Web (`nexus.php`, Reiter „18+ / ERP“) verlinkt künftig auf Ghost18 statt eigener 18+-Ansicht (schrittweise, nichts doppelt pflegen).

## 6. Etappen, Aufwand, Routing

Aufwand grob in Arbeitstagen (Agent + Prüfung durch Lead) – **unsicher**, v. a. E4/E5.

| Etappe | Inhalt | Aufwand | Routing |
|---|---|---|---|
| **E0** Grundgerüst | `ghost18.php` (Konstanten `G18_SYS`/`G18_DISPLAY`), `g18_gate()`, `g18.php`-Hülle mit Seitenleiste, Kopfzeilen/CSP/noindex, SW-Ausschluss, Recht `ghost18.use`, Opt-in, Einwilligungen, Testmatrix-Grundlage | 2–3 | **Opus** (Tor, Rechte) |
| **E1** Übersicht & Zentrale | Übersicht, 18+-Zentrale (Web), Grok-Textfelder (verallgemeinert), Einbindung `daten18`/`regeln18`/Medien/Strip/Chat, Panik-/Privat-Anzeige | 2–3 | Opus |
| **E2** Tresor | Client-Krypto (scrypt + AES-GCM, Testvektoren mit App), `g18_vault`, Sync-Regeln, Export/Löschen erweitern; Grenzen & Sicherheit, Fantasien, Sicherheit (Sperrliste), Vertrauen & Fürsorge (ohne Check-in-Alarm) | 5–8 | **Opus** (Verschlüsselung) |
| **E3** Profil, Kinks & Inhalte | Ghost18Profil (Feld-Freigabe), **Kinks** (Liste + Sperrwörter per Code, Stufe/Rolle/Sichtbarkeit, harte Grenzen ↔ Paar-Profil/Grenzen, Match mit beidseitigem Opt-in, Umstellung `nsfw_facts.kinks` auf Positivliste), 18++-Antrag/Vergabe, Sammlung, Paar-Profil + Vorlagen einhängen; Umbenennung GhostProfile/Ghost18Profil (UI-Texte Web) | 6–9 | **Opus** (Sichtbarkeit, Ausschlüsse, Rollen); neutrale Umbenennungstexte Haiku nach Glossar, Prüfung Opus |
| **E4** Spielzeug im Browser | Buttplug-v3-Client in JS (eigene Umsetzung) über Intiface-Brücke, Totmann, Höchststärke; Spielereien, Labor, Editoren, Extras (Funscript, Aufnahme), Kreativ (Test-Modus, Packs, Listen) | 8–12 | **Opus** |
| **E5** Fernsteuerung | `nxp_toy_*` umziehen; Browser als Empfänger über `nexus-live` `scope:"toyweb"` (Repo vrc_nexus, `apps/nexus-live`); signierte Partner-Befehle per WebCrypto | 5–7 | **Opus** (Auth, Signaturen, zwei Repos) |
| **E6** App-Seite | App: Tresor-Blöcke lesen/schreiben, neues Kink-Format (Stufe/Rolle/Sichtbarkeit), Umbenennung GhostProfile/Ghost18Profil in `renderer/i18n/*.tsv`, Links „im Web öffnen“; `CHANGELOG-NSFW.md` beider Repos | 4–5 | Opus (18+), Übersetzungen Haiku |
| **E7** optional | Web Bluetooth (Chromium) für einzelne Protokolle; WebAuthn-PRF für den Tresor; Check-in-Timer-Alarm | je 3–6 | Opus |

Regeln: höchstens 2 Opus gleichzeitig; Agenten in eigenen Worktrees, kein Push, keine Versionssprünge; Lead führt alle Tests selbst aus (PHP-Suite
SQLite + MySQL, `server_root_test.sh`, `socialapi` `npm test`, vrc_nexus `npm test` bei E5/E6). Vor dem Bau `anthropic-skills:model-routing` laden.
Unfertiges auf `backup/ghost18-*`.

## 7. Offene Fragen (kurz)

1. 2FA dieser Anmeldung Pflicht für Ghost18 (wie Darkroom)? Empfehlung: ja.
2. Ghost18 nur mit verbundenem VRChat-Konto (heutiger Stand aller 18+-Wege) – oder eigener Weg ohne VRChat?
3. Tresor-Passwort: eigenes oder das Abgleich-Passwort der App? Empfehlung: dasselbe.
4. Schema-Weg für `g18_*`: feste Migration oder idempotent wie `adult.php`?
5. Web Bluetooth überhaupt (nur Chromium, großer Aufwand) oder nur Intiface-Brücke + App?
6. Browser als **Empfänger** der Fernsteuerung gewünscht oder nur als Steuernde?
7. Ersetzt Ghost18 den 18+-Reiter in Nexus Web (`nexus.php`) ganz?
8. Kinks „nur Freunde“ und harte Grenzen im Paar: echt E2E (mehr Aufwand, braucht Schlüssel im Browser) oder server-lesbar mit Rechteprüfung?
9. Kinks: nur Einträge aus der Liste (Empfehlung) oder auch eigene (dann mit Prüf-Warteschlange)? Match nur zwischen zwei Bekannten (Empfehlung) oder auch Suche?
10. 18++: was genau umfasst es, Rolle im Rechtesystem oder Feld am Nexus-Konto?
11. Check-in-Timer mit Alarm an Vertrauenspersonen im Web gewünscht?

> **Klarstellung Lead (2026-12-18):** „Not-Aus außer Besitzerin“ = Besitzerin-Freifahrtschein (Entscheidung der Besitzerin): Der Not-Aus sperrt alle anderen sofort; die Besitzerin selbst bleibt drin und darf ihn aufheben. Für alle anderen gilt der Not-Aus ausnahmslos (auch RootAdmins).
