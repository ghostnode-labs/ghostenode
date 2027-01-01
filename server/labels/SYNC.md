# GhostLabels – Schnittstelle Webseite ↔ Signier-Dienst (Fassung `v: 1`)

Der Dienst (`ghostnode-labels`) holt alle 10 s den **Soll-Stand** von der Webseite. Die Webseite speichert nur Wünsche und
Einwilligungen und kennt den Signierschlüssel nie. Dieses Format ist verbindlich; Änderungen nur gemeinsam mit beiden Seiten.

Test-Vektor: `test/sync-vector.json` (Geheimnis dort ist nur für Tests).

## Umgebung der Webseite

`ghostnode labels install` trägt in den PHP-FPM-Pool und `web.env` ein. Fehlt `GN_LABELS_SYNC_SECRET`, antwortet die Seite mit 404.

| Variable | Inhalt |
|---|---|
| `GN_LABELS_SYNC_SECRET` | 64 Hex-Zeichen; HMAC-Schlüssel sind die **32 Byte** daraus (`hex2bin`) |
| `GN_LABELS_HOST` | Adresse und Handle des Labelers, z. B. `labels.kurz.example` |
| `GN_LABELS_DID` | DID des Labeler-Kontos |

## Anfrage

`GET https://<domain>/labelsync.php` bzw. `GET https://<domain>/labelsync.php?nach=<weiter>` (Folgeseiten). Keine Weiterleitungen.

| Kopfzeile | Inhalt |
|---|---|
| `X-GN-Labels-Zeit` | Unixzeit in Sekunden |
| `X-GN-Labels-Nonce` | 32 Hex-Zeichen, je Anfrage neu |
| `X-GN-Labels-Signatur` | `hex(HMAC-SHA256(schlüssel, TEXT))` |

`TEXT` sind sechs Zeilen, mit `\n` verbunden (kein abschließendes `\n`):

```
GNLS1-REQ
GET
/labelsync.php
<Query-Zeichenkette ohne „?“, unverändert; leer bei der ersten Seite>
<Zeit>
<Nonce>
```

Die Webseite prüft in dieser Reihenfolge und antwortet bei jedem Fehler nur mit Status und leerem Körper:

1. Geheimnis eingerichtet, sonst 404. Nur `GET`, sonst 405.
2. Zeit höchstens **300 s** von der Serverzeit entfernt, Nonce 32 Hex-Zeichen, Signatur mit `hash_equals`, sonst 403.
   Pfad im `TEXT` ist fest `/labelsync.php`, die Query ist `$_SERVER['QUERY_STRING']`.
3. Nonce noch nicht benutzt (mindestens 600 s merken, erst **nach** gültiger Signatur speichern), sonst 403.
4. Keine Sitzung, keine Cookies, `Cache-Control: no-store`.

## Antwort (200)

`Content-Type: application/json`, dazu die Kopfzeile `X-GN-Labels-Signatur` = `hex(HMAC-SHA256(schlüssel, TEXT))` mit

```
GNLS1-RES
<Nonce der Anfrage>
<hex(SHA-256(Antwortkörper, byte-genau wie gesendet))>
```

Ohne gültige Antwort-Signatur verwirft der Dienst alles.

```json
{"ok":true,"v":1,"stand":1767225600,"fassung":1767139200,"vollstaendig":true,
 "abzeichen":[{"val":"code-fuchs","art":"selbst","zustand":"aktiv","angelegt":1767139200,
   "name_de":"Code-Fuchs","name_en":"Code fox","text_de":"Selbst gewählt, nicht geprüft.","text_en":"Self-selected, not verified."}],
 "liste":[{"did":"did:plc:bbbbbbbbbbbbbbbbbbbbbbbb","val":"furry","soll":"an","seit":1767225000123},
          {"did":"did:plc:bbbbbbbbbbbbbbbbbbbbbbbb","val":"code-fuchs","soll":"aus","seit":1767225000456}]}
```

| Feld | Bedeutung |
|---|---|
| `ok` | immer `true`; alles andere wird ignoriert |
| `v` | `1` |
| `stand` | Unixzeit der Antwort (nur zur Anzeige) |
| `fassung` | Fassungsnummer der **Definitionen**: Unixzeit der letzten Änderung einer Definition, `0` wenn es weder eigene noch geänderte Abzeichen gibt, **nie kleiner als früher**. Auf allen Seiten eines Abrufs gleich |
| `vollstaendig` | `true` = letzte Seite. `false` = es folgt eine Seite, dann ist `weiter` Pflicht |
| `weiter` | nur bei `vollstaendig:false`: `^[A-Za-z0-9_-]{1,400}$` (z. B. base64url des letzten Paars), muss sich je Seite ändern |
| `abzeichen` | **nur erste Seite, dort Pflicht** (auch leer `[]`): alle eigenen Abzeichen, auch stillgelegte, dazu die **geänderten** Grundwerte (unveränderte fehlen) |
| `liste` | höchstens **500** Zeilen je Seite; jedes Paar (`did`, `val`) höchstens einmal im ganzen Abruf |

Grenzen: höchstens 256 KiB je Seite, 200 Seiten, 10 s je Anfrage. Seiten nach einem festen Schlüssel blättern (`did`, `val`),
nicht nach Position.

### Zeilen

- `did`: `did:plc:` + 24 Zeichen `a–z2–7` oder `did:web:…`.
- `soll:"an"`: das Abzeichen soll bestehen. Nur mit Einwilligung; Einladungen ohne Zustimmung gehören **nicht** in die Liste.
- `soll:"aus"`: das Abzeichen soll weg. **Nur für Paare, die mindestens einmal als `an` ausgeliefert wurden**; diese Zeile bleibt dann für
  immer in der Liste (auch nach „alles löschen“). So holt der Dienst verlorene Negationen nach einem Backup-Rückspiel nach. Nie
  ausgelieferte, abgewählte Paare löscht die Webseite ganz – sonst würde schnelles An/Aus die DID veröffentlichen (der Dienst
  veröffentlicht für jede `aus`-Zeile eine Negation, auch wenn er das Label selbst nicht kennt).
  Die Webseite vermerkt „ausgeliefert“ **vor** dem Lesen der Antwort; im Zweifel (abgebrochener Abruf) zählt eine Zeile als ausgeliefert.
- `seit` (**Pflicht**): ganze Zahl > 0, Unixzeit in Millisekunden der letzten Änderung des Paars durch die Webseite. Je Paar streng
  steigend, auch wenn die Uhr zurückspringt (`max(jetzt, bisher + 1)`).
- Eine **fehlende** Zeile bedeutet nie „entfernen“.

### Definitionen eigener Abzeichen

| Feld | Regel |
|---|---|
| `val` | `^[a-z][a-z-]{1,30}[a-z]$` – **keine Ziffern** (die Bluesky-App zeigt eigene Labels nur, wenn sie zu `^[a-z-]+$` passen). Nie neu vergeben. Grundwerte gelten, wie sie sind (`dj`) |
| `art` | `selbst` oder `vergabe`; nach dem ersten Speichern unveränderlich |
| `zustand` | `aktiv` oder `stillgelegt` (keine neuen Vergaben; Entzug nur über `soll:"aus"`) |
| `angelegt` | Unixzeit des ersten Speicherns, unveränderlich (daran erkennt der Dienst ein wiederverwendetes Kürzel) |
| `name_de`, `name_en` | 1–64 Zeichen |
| `text_de`, `text_en` | 1–300 Zeichen |

Darstellung (`severity inform`, `blurs none`, `defaultSetting warn`, `adultOnly false`) steht fest im Dienst und wird nie übernommen.
Höchstens **40** eigene Abzeichen (stillgelegte zählen mit, weil ein Kürzel dauerhaft belegt bleibt).

Grundwerte (Kürzel und `art` fest; Namen, Texte und `zustand` darf die Webseite über einen Eintrag in `abzeichen` ändern, dort immer
`angelegt: 1` und die feste `art`; sie zählen nicht zu den 40; ein fehlender Eintrag ändert nichts): `furry`, `fursuiter`, `dj`, `vrchat-creator`, `artist`, `convention` (Art `selbst`),
`flauschbande`, `ghostnode-team` (Art `vergabe`).

Gesperrte Kürzel (zusätzlich zu allem mit `!`): `porn sexual nudity graphic-media sexual-figurative gore corpse
self-harm nsfl spam impersonation bot scam misleading misinformation rumor intolerant harassment threat rude illegal security violence
extremist csam dmca-violation doxxing unsafe-link unauthenticated hide warn takedown suspend verified trusted-verifier moderator admin
official`.

Keine 18+-Abzeichen – geprüft werden Kürzel, Namen und Texte (Wörter an Nicht-Buchstaben getrennt):
ganze Wörter `sex sexy nude nudes nudity nackt kink kinky adult adults xxx murr cum`, Wortanfänge `porn nsfw fetis fetish erot bdsm
hentai yiff sexual sexuell murrsuit onlyfans`, außerdem `18+`. Das Formular (L4) soll dieselbe Liste anwenden.

## Was der Dienst damit macht

- Er wendet erst an, wenn **alle** Seiten bis `vollstaendig:true` fehlerfrei gelesen sind. Bei HTTP ≠ 200, falscher Signatur,
  kaputtem JSON, fehlendem Feld, ungültiger Zeile (DID/`soll`/`seit`), doppeltem Paar, wechselnder `fassung` oder Zeitüberschreitung
  ändert sich **nichts**; neuer Versuch mit wachsendem Abstand (20 s … 5 min).
- Zeilen mit unbekanntem `val` (keine Definition) werden übergangen.
- Eine abgelehnte oder fehlende Definition lässt den bisherigen Stand stehen. Eine kleinere `fassung` als die bekannte
  übernimmt keine Definitionen.
- Ein Abzeichen wird erst signiert, wenn sein Wert im veröffentlichten Datensatz `app.bsky.labeler.service` steht
  (Negationen gehen immer).
- **Zurückgespielte Webseiten-Datenbank:** Der Dienst merkt sich je Paar dauerhaft (`ruecknahmen.json`, vor dem Signieren geschrieben)
  das höchste `seit` einer `aus`-Zeile (beim Entzug mindestens das `seit` des weggefallenen `an`). Ein `an` wird nur signiert, wenn sein
  `seit` **größer** ist; sonst wird es abgelehnt (ein noch aktives Label wird negiert) und nur als Zahl `stale` in Status und Protokoll
  gezählt. Ein `aus` entzieht immer, auch mit älterem `seit`. Verglichen werden nur `seit`-Werte untereinander, nie mit der Signierzeit.
  Wählt die Person danach neu, ist das neue `seit` größer und das Abzeichen kommt normal.
  Jede signierte Negation trägt ihr `seit` auch im Label-Protokoll. Fehlt `ruecknahmen.json` oder ist sie beschädigt, baut der Dienst sie
  daraus neu auf (Rest: `ruecknahmen.json.defekt`). Lässt sie sich nicht speichern, führt er nur Entzüge aus, bis es wieder geht.
- **Fehlende Zeilen nach einem Rückspiel:** Die Webseite fragt nach der Anmeldung einer Person, vor „alles entfernen“, Sperre, „ganz
  zurückziehen“ und einmal täglich für alle Konten das öffentliche `queryLabels` des eigenen Labelers ab. Noch gültige Labels ohne Zeile
  trägt sie als `an` mit neuem `seit` nach (sichtbar und abwählbar), vorhandene Zeilen gelten dann als ausgeliefert.
- **Bekannte Grenzen:** (1) Werden Webseite **und** Dienst auf denselben alten Stand zurückgespielt, sind Widerrufe seit diesem Stand bei
  beiden vergessen. (2) Steht der Dienst, während jemand nach einem Rückspiel ein noch nicht nachgetragenes Abzeichen abwählt, erscheint es
  nach dem nächsten Nachtragen wieder als „Angezeigt“ und muss noch einmal abgewählt werden.
- Signiert werden nur Unterschiede, Entzüge zuerst, höchstens 4 je Sekunde; neue Vergaben je Tag (UTC): `vergabe`-Abzeichen 25,
  `ghostnode-team` 5.
- Das Label hängt am Profil: `at://<did>/app.bsky.actor.profile/self`.
