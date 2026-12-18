# GhostGames: Karten-JSON (`gn-gamemap-v1`)

Austausch-Format für die Marker einer interaktiven Spielkarte (Bildkarte, Koordinaten in Bildpunkten, Ursprung oben links). Export (`gamehub.php?mapexport=<Karten-ID>`) darf jeder,
Import nur die Moderation (Recht `gamehub.moderate`) auf der Kartenseite („Moderation dieser Karte“ → „Marker importieren / exportieren“). Es werden nur Marker und Kategorien ausgetauscht – nie das Kartenbild.

```json
{"format":"gn-gamemap-v1","quelle":"eigene Sammlung","karte":{"name":"Nordland","breite":2048,"hoehe":1536},
 "kategorien":[{"name":"Truhe","farbe":"#e8a33d","symbol":"📦"}],
 "marker":[{"kategorie":"Truhe","titel":"Versteckte Truhe","beschreibung":"Hinter dem Wasserfall.","x":812,"y":440,"spoiler":false}]}
```

| Feld | Regel |
|---|---|
| `format` | genau `gn-gamemap-v1`; unbekannte Felder im Kopf lehnen die Datei ab |
| `quelle` | optional, Text ≤ 100 Zeichen ohne Steuerzeichen (Standard „JSON-Import“); steht im Protokoll und in der Liste der Importe |
| `karte` | optional: `breite` und `hoehe` (ganze Zahlen, zusammen). Weichen sie von den Maßen der Zielkarte ab, wird die ganze Datei abgelehnt (die Koordinaten würden verrutschen). `name` ist nur Information |
| `kategorien` | Liste, höchstens 40; `name` 1–40 Zeichen (je Datei eindeutig, ohne Links), `farbe` `#rrggbb` (Standard: Palette), `symbol` ein Emoji/Zeichen, höchstens 2 (Standard 📍). Eine gleichnamige Kategorie der Karte wird verwendet, sonst angelegt (insgesamt höchstens 40 je Karte) |
| `marker` | Pflichtliste, höchstens 3000 Einträge; Datei höchstens 2 MB; JSON höchstens 6 Ebenen tief |
| `kategorie` | Pflicht, Name einer Kategorie der Karte oder aus `kategorien` |
| `titel` / `beschreibung` | 2–100 / 0–1000 Zeichen, Klartext, keine Links/Adressen; beim Anzeigen escaped |
| `x`, `y` | Pflicht, Zahl (Text nicht erlaubt) von 0 bis Bildbreite bzw. -höhe; Brüche werden auf ganze Bildpunkte gerundet |
| `spoiler` | optional, `true`/`false` (auch 1/0) |

Jede Zeile wird einzeln geprüft: `new`, `dup` (gleicher normalisierter Titel + gleiche Position, auch innerhalb der Datei) oder `rejected` mit Grund (unbekanntes Feld, falscher Typ, Koordinate außerhalb, Limit je Karte 3000).
Ablauf wie bei den Cheats: **Prüfen** (Trockenlauf, nichts wird geschrieben), dann **Importieren**. Neue Marker landen in der Warteschlange; „Direkt freigeben“ muss ausdrücklich gewählt werden.
Jeder Import hat eine Nummer und lässt sich rückgängig machen (Marker samt Häkchen weg; angelegte Kategorien bleiben und sind löschbar). Autor ist die importierende Person; alles steht im Protokoll.
Der Export enthält nur freigegebene Marker. Karten und Marker sind Community-Inhalte; das Bild liegt nie im Repository, Pflicht beim Hochladen sind Quelle/Lizenz und die Bestätigung „Ich darf dieses Bild verwenden“.
