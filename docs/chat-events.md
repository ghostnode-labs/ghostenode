# Nexus-Chat – Ereignis-Format (Chat-Paket 1)

Gemeinsame Vorgabe für alle Nexus-Chat-Clients (VRC Nexus Desktop/Android und künftige Clients) und für den Briefkasten der
Webseite (`nexuschat.php`, `inc/modules/chatevents.php`). Stand: 2026-12-13, Format-Version **2** (Version 1 = alles, was
VRC Nexus bis 9.9.6 schon schickt).

> Ideen: Telegram Desktop (telegramdesktop/tdesktop, GPL-3.0), nur Konzept – kein Code übernommen. Eigene Umsetzung für GhostNode.

## 1. Schichten

| Schicht | Was | Wer sieht es |
|---|---|---|
| Transport | `nexuschat.php?a=send` / `fetch` / `ack` – Briefkasten je **Gerät** | Webseite: Absender-ID, Absender-Gerät, Empfänger-ID, Empfänger-Gerät, Zeit, Größe, Transport-Schalter `eph`/`mention` |
| Verschlüsselung | 1:1: `nexus-v1` (X3DH + Double Ratchet, `backend/e2ee.js`) oder `signal-v1` (libsignal, PQXDH). Gruppe: Sender-Schlüssel je Mitglied, jede Nachricht mit Ed25519 signiert (`backend/chat.js` `gSign`/`gVerify`), Sender-Schlüssel gehen nur über 1:1-E2E | nur die Geräte der Teilnehmer |
| Nutzlast | ein JSON-Objekt = **Ereignis** (dieses Dokument) | nur die Geräte der Teilnehmer |

Die Webseite entschlüsselt nie etwas und kennt keine Gruppen, keine Ereignis-Arten und keine Inhalte. Antworten, Weiterleiten,
Reaktionen, Bearbeiten, Löschen und Lesebestätigungen sind **ganz normale verschlüsselte Nachrichten** im Briefkasten.

**Echtheit („signiert“).** Jedes Ereignis ist durch die Verschlüsselung an den Absender gebunden: 1:1 über die AEAD-Schlüssel der
Sitzung (nur das Gerät mit dem Identitätsschlüssel des Absenders kann sie erzeugen), in Gruppen zusätzlich über die Ed25519-Signatur
des Sender-Schlüssels. Ein Empfänger darf ein Ereignis nur dem Absender zuordnen, aus dessen Sitzung/Signatur es kommt – nie einem
Feld in der Nutzlast (`from` in der Nutzlast gibt es deshalb nicht).

## 2. Gemeinsame Felder

```json
{ "t": "msg", "v": 2, "id": "9f2c4a1b0e3d5c7a", "at": 1765630000000, "conv": "usr_…", "sync": 1 }
```

| Feld | Typ | Pflicht | Bedeutung |
|---|---|---|---|
| `t` | String | ja | Art des Ereignisses (Tabelle unten) |
| `v` | Zahl | nein | Format-Version; fehlt = 1. Neue Arten/Felder dieses Pakets setzen `v: 2` |
| `id` | 16 Hex-Zeichen | ja | zufällig je Ereignis (8 Byte); Nachrichten werden über `id` referenziert |
| `at` | Zahl (ms) | ja | Zeit beim Absender; Empfänger begrenzen auf „jetzt“ |
| `conv` | String | ja | Unterhaltung aus Sicht des Absenders: VRChat-ID des Gegenübers (klein) oder `g:<16 Hex>` |
| `sync` | 1 | nein | Kopie an die **eigenen** anderen Geräte (Abgleich); nur dann gilt `conv` beim Empfänger |

Regeln für Empfänger:

1. Unbekanntes `t` → **still ignorieren** (nichts anzeigen, nichts speichern). Ausnahme: hat das Ereignis ein Feld `fb` (Text, ≤ 140
   Zeichen), zeigt der Client einmal „⚠ Nicht unterstützte Nachricht – bitte VRC Nexus aktualisieren“ (der Text aus `fb` wird **nicht**
   als Nachricht gezeigt). Clients ab Format 2 setzen `fb` nur bei Arten, die man sehen sollte (z. B. künftige Umfragen) – nie bei Steuer-Ereignissen.
2. Unbekannte Felder in bekannten Arten → ignorieren (alte Clients zeigen z. B. eine weitergeleitete Nachricht als normale Nachricht).
3. `conv` einer Kopie (`sync: 1`) darf **nie die eigene ID** sein; eine Unterhaltung „mit mir selbst“ wird nie angelegt
   (siehe Fehler „An dich selbst geht nicht.“, 2026-12-13). IDs immer klein vergleichen (ältere 10-stellige VRChat-IDs haben Großbuchstaben).
4. Ereignisse, die eine Nachricht betreffen (`ref`), wirken nur, wenn die Nachricht in **derselben** Unterhaltung liegt.
5. In Gruppen nur Ereignisse von aktuellen Mitgliedern annehmen (Mitgliederliste aus `gctl`, Verwaltung nur durch die Gruppen-Admin-Person).

## 3. Arten

### 3.1 Nachricht `msg` (Version 1, erweitert in 2)

```json
{ "t": "msg", "v": 2, "id": "…", "at": 0, "conv": "…", "text": "hi @Luna",
  "reply":   { "id": "a1b2c3d4e5f60718", "text": "Zitat (≤ 140 Zeichen)", "me": false, "from": "usr_…" },
  "fwd":     { "at": 1765620000000 },
  "mention": ["usr_…"],
  "img":   { "b": "<32 Hex>", "k": "…", "n": "…", "m": "image/png", "s": 12345 },
  "voice": { … } }
```

| Feld | Regel |
|---|---|
| `text` | ≤ 4000 Zeichen, `\r` entfernt |
| `reply` | **Antwort.** Schnappschuss des Originals: `id`, `text` (≤ 140 Zeichen), `me` (aus Sicht des Absenders), in Gruppen `from` (Mitglieds-ID des Originals). Klick auf das Zitat springt zum Original, wenn es lokal noch da ist; sonst nur das Zitat. Gelöschte Originale zeigen „🗑 gelöscht“. |
| `fwd` | **Weiterleiten (neu, v2).** Nur `at` = Zeit des Originals. Ursprüngliche Person, Gruppe und `id` werden bewusst **nicht** mitgeschickt (Datenschutz). Bilder/Sprach-Nachrichten werden beim Weiterleiten **neu verschlüsselt und neu hochgeladen** (`blob_put` mit neuer `allow`-Liste, neuer Schlüssel) – nie den alten Blob-Schlüssel weitergeben. Anzeige: „↪ weitergeleitet“. Weiterleiten aus 🔞-Bereichen gibt es nicht. |
| `mention` | **@Erwähnungen (neu, v2, nur Gruppen).** Liste der erwähnten Mitglieds-IDs (≤ 20, nur aktuelle Mitglieder, nie die eigene). Der Text enthält dazu `@Anzeigename`. Empfänger heben die Nachricht hervor, wenn die eigene ID in der Liste steht. Für die Benachrichtigung setzt der Absender beim Transport `mention: 1` an genau den Einträgen dieser Personen (Abschnitt 4). `@alle` gibt es in Paket 1 nicht. |
| `img`, `voice`, `hr` | wie Version 1 (Bild 3.4, Sprach-Nachricht 9.9, Puls) |

### 3.2 Reaktion `react` (Version 1)

```json
{ "t": "react", "id": "…", "at": 0, "conv": "…", "ref": "<id>", "emoji": "👍", "on": true }
```

* `emoji` nur aus der festen Auswahl `❤️ 😂 👍 😮 😢 🔥 🦊 🐾` (kleine Auswahl, keine freie Eingabe).
* `on: false` nimmt die eigene Reaktion zurück. Je Person höchstens eine Reaktion je Emoji.
* Anzeige: Emoji + Zähler; die eigene Reaktion hervorgehoben (Rahmen in der Akzentfarbe, nicht nur Farbe – zusätzlich `aria-pressed="true"`).
* Auf gelöschte Nachrichten keine Reaktionen.

### 3.3 Bearbeiten `edit` (Version 1)

```json
{ "t": "edit", "id": "…", "at": 0, "conv": "…", "ref": "<id>", "text": "neuer Text" }
```

* Nur die Person, die die Nachricht geschrieben hat (1:1: Ereignis aus derselben Richtung; Gruppe: Absender = `from` des Originals).
* Ersetzt `text`, setzt das Kennzeichen „bearbeitet“ (Zeit = `at`). Kein Verlauf der alten Fassungen beim Empfänger.
* Antwort-Schnappschüsse anderer (`reply.text`) bleiben, wie sie sind.

### 3.4 Löschen `del` (Version 1, erweitert in 2) und `hide` (neu, v2)

```json
{ "t": "del",  "v": 2, "id": "…", "at": 0, "conv": "…", "ref": "<id>", "scope": "all" }
{ "t": "hide", "v": 2, "id": "…", "at": 0, "conv": "…", "ref": "<id>", "sync": 1 }
```

* **Für alle** = `del` (`scope` fehlt oder `"all"`): nur eigene Nachrichten; geht an alle Teilnehmer und die eigenen Geräte. Empfänger
  prüfen die Urheberschaft wie bei `edit` (Echtheit über die Sitzung bzw. Gruppen-Signatur, Abschnitt 1) und ersetzen die Nachricht durch
  „🗑 Nachricht gelöscht“ (Text, Bild, Sprache, Antwort, Reaktionen weg; ein Bild/Sprach-Blob wird zusätzlich mit `blob_del` beim Server gelöscht).
* **Für mich** = `hide`: geht **nur an die eigenen Geräte** (`sync: 1`), nie an die Gegenseite; entfernt die Nachricht lokal. Alte eigene
  Geräte kennen `hide` nicht und ignorieren es (Regel 1).
* Alte Clients kennen `scope` nicht – sie bekommen `del` ohnehin nur als „für alle“.

### 3.5 Lesebestätigung `read` (Version 1)

```json
{ "t": "read", "id": "…", "at": 0, "conv": "…", "upto": 1765630000000 }
```

* Nur 1:1 (in Gruppen nicht). ✓ = beim Server abgeliefert (`send` ok), ✓✓ = Gegenseite hat bis `upto` gelesen.
* Einstellung „Lesebestätigungen“ (Standard **an**, mit Datenschutz-Hinweis): aus = keine `read` senden **und** keine ✓✓ der anderen anzeigen (gegenseitig).
* Höchstens eine `read` je neuem Stand der Unterhaltung.

### 3.6 Schreibt gerade … `typing` (neu, v2 – flüchtig, nie über den Double Ratchet)

Tipp-Hinweise gehen **nicht** als normale Ratchet-Nachricht: über den Server verworfene flüchtige Nachrichten würden beim Empfänger
übersprungene Schlüssel anhäufen (`MAX_SKIP`) und eine Sitzung irgendwann unbrauchbar machen. Stattdessen:

1. **Schlüssel verteilen** – einmal je Unterhaltung und Gerätepaar, über die normale E2E-Sitzung:
   ```json
   { "t": "tkey", "v": 2, "id": "…", "at": 0, "conv": "…", "kid": "<8 Hex>", "k": "<32 Byte Base64>" }
   ```
   Neuer Schlüssel bei neuem Gerät, nach 7 Tagen oder 10 000 Paketen. Empfänger behalten höchstens zwei `kid` je Absender.
2. **Flüchtiges Paket** – Transport mit `eph: 1` (Abschnitt 4), Inhalt `body`:
   ```json
   { "p": "eph1", "kid": "<8 Hex>", "n": "<12 Byte Base64>", "c": "<Base64: AES-256-GCM Chiffretext + 16 Byte Tag>" }
   ```
   AAD = `"NexusEph-v1|" + absender_id + "|" + empfaenger_id + "|" + conv + "|" + kid` (IDs klein). Klartext:
   `{ "t": "typing", "on": true, "at": <ms> }`. Nonce zufällig je Paket.
3. **Empfänger**: verwerfen, wenn `kid` unbekannt, Tag falsch, `|jetzt − at| > 30 s` oder `at` ≤ letztem `at` dieses Absenders (Wiederholung).
   „… schreibt gerade“ höchstens 6 s nach dem letzten `on: true` zeigen; `on: false` blendet sofort aus.
4. **Absender**: höchstens alle 4 s ein Paket, solange getippt wird; `on: false` beim Senden/Leeren. Nur, wenn die Einstellung
   „Schreibt gerade … zeigen“ an ist (Standard an, abschaltbar; aus = weder senden noch anzeigen). In Gruppen an jedes Mitglied einzeln
   (`conv` = `g:…`); bei mehr als 20 Mitgliedern nicht senden.

Der Server legt flüchtige Pakete nur für Geräte ab, die in den letzten 120 s abgeholt haben („online“), höchstens 20 s, liefert sie
einmal aus (`fetch` → `eph`) und löscht sie dann. Er sieht dabei nur „A schreibt gerade an B“ – das ist der Preis der Funktion und steht in der Datenschutzerklärung.

### 3.7 Bestehende Steuer-Ereignisse (nur zur Vollständigkeit, unverändert)

`hr` (Puls), `gctl` (Gruppen-Verwaltung), `rkey` (🔒-Kanal-Schlüssel), `call` (Sprachanruf-Signale), `toykey` (Fernsteuerungs-Schlüssel),
`akey`/`akreq` (Foto-Album-Schlüssel). Sie werden nie als Nachricht angezeigt.

## 4. Transport (`nexuschat.php`)

`send {token, device, msgs:[{to, dev, body, eph?, mention?}]}`

| Schalter | Wirkung beim Server |
|---|---|
| – | normal: `chat_inbox`, höchstens 30 Tage, bis `ack` |
| `eph: 1` | flüchtig: `chat_eph`, nur wenn das Empfänger-Gerät „online“ ist, höchstens 20 s, ≤ 4 KB, höchstens 30 Aufrufe mit `eph` je Minute und Konto (je Aufruf ≤ 50 Einträge); sonst still verworfen. Nie im 30-Tage-Briefkasten. |
| `mention: 1` | nach der normalen Ablage: Hinweis „A hat B erwähnt“ in `chat_mentions` (ohne Inhalt/Gruppe), nur wenn B diese Nachricht wirklich bekommt (echtes Gerät von B, B hat A nicht blockiert), je Paar höchstens einer in 10 min, höchstens 7 Tage gespeichert. Die Aufgabe „vrcpush“ schickt daraus „📣 Erwähnung im Nexus-Chat – <Name> hat dich in einem Gruppenchat erwähnt.“ (Push-Einstellung „@Erwähnungen“, Ruhezeit gilt). |

Ein `send`, dessen Einträge **alle** `eph: 1` tragen, braucht keine `seq` und verbraucht keine (sonst käme ein Tipp-Hinweis zwischen eine Sendung und
ihre Wiederholung). Der Browser-Chat (dm.<Domain>) nutzt 3.6 schon; die App kennt `tkey` und `eph` noch nicht und ignoriert sie.

`fetch {token, device}` → `{msgs:[…], opks, sig_opks, sig_kybers, eph:[{from, from_dev, body, at}]}` – `eph` braucht kein `ack`.

Echtzeit: nach `send` stupst die Webseite den Live-Dienst an (`POST /live/notify {box, kind}` mit `kind` = `chat`, `chat_typing`),
damit die App sofort abholt. Es geht nie Inhalt an den Live-Dienst.

Alte Clients schicken weder `eph` noch `mention` und lesen `eph` nicht – für sie ändert sich nichts. Blockierungen (9.9) gelten für alles:
Nachrichten, flüchtige Pakete und Erwähnungen von blockierten Personen werden still verworfen.

## 5. Rechte und Grenzen

* Nur Gesprächsteilnehmer: der Server stellt nur an echte Geräte der genannten Empfänger zu; Clients nehmen Gruppen-Ereignisse nur von Mitgliedern an.
* Gruppen-Admin-Regeln (unverändert): Mitglieder hinzufügen/entfernen nur die Admin-Person (`gctl`). Fremde Nachrichten löschen
  („Moderation“) gibt es in Paket 1 nicht – `del` nur für eigene Nachrichten.
* Panik/Not-Aus, Sperren (`nx_auth`: gesperrte Konten kommen nicht an den Briefkasten) und 🔞-Trennung bleiben unverändert;
  🔞-Inhalte werden nie in Vorschauen oder Benachrichtigungen gezeigt (Erwähnungs-Hinweise enthalten ohnehin keinen Inhalt).
* Ein Chat mit sich selbst wird nicht angeboten („Notizen an mich“ wäre über `sync` an die eigenen Geräte möglich, ist aber nicht Teil von Paket 1).
