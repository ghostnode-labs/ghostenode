# GhostGames: Cheats-JSON (`ghostnode-cheats-v1`)

Austausch-Format für Cheats & Codes (nur Einzelspieler/Offline, nur Text). Import und Export gibt es für Moderation (Recht `gamehub.moderate`)
ausschließlich auf der Seite „GhostGames“ (Karte „Cheats importieren/exportieren“) – bewusst nicht per Kommandozeile, damit jeder Import einer angemeldeten Person zugeordnet und protokolliert ist.
Beispiel: `docs/examples/gamehub-cheats-example.json`.

```json
{"format":"ghostnode-cheats-v1","source":"eigene Sammlung",
 "cheats":[{"game":{"qid":"Q123"},"platform":"PC","kind":"code","title":"Unverwundbar","text":"god","version":"1.2"}]}
```

| Feld | Regel |
|---|---|
| `format` | genau `ghostnode-cheats-v1` |
| `source` | Pflicht, Freitext (≤ 100 Zeichen), wird im Protokoll und in der Liste der Importe gespeichert |
| `cheats` | Liste, höchstens 5000 Einträge; Datei höchstens 2 MB; JSON höchstens 6 Ebenen tief |
| `game` | genau eines: `{"qid":"Q123"}` · `{"steam":12345}` · `{"title":"…","year":2004}`. Vorrang: QID > Steam-ID > Titel(+Jahr). Nicht gefunden oder nicht eindeutig → Zeile übersprungen und im Bericht genannt (nie geraten) |
| `kind` | `code`, `konsole` oder `tipp` |
| `platform`, `version` | optional, ≤ 40 Zeichen |
| `title` / `text` | wie beim Einreichen: 3–100 / 3–2000 Zeichen, keine Links/Adressen, keine verbotenen Begriffe; als Text gespeichert und beim Anzeigen escaped |

Regeln wie beim Einreichen; Spiele, die laut Wikidata nur Mehrspieler sind, werden abgelehnt. Dubletten (gleiches Spiel + Plattform + normalisierter Text, auch innerhalb der Datei) werden übersprungen.
Ablauf: erst **Prüfen** (Trockenlauf: neu / doppelt / abgelehnt mit Grund je Zeile), dann **Importieren**. Neue Einträge landen in der Warteschlange (`pending`);
„direkt freigeben“ muss ausdrücklich angehakt werden (`--freigeben`). Autor ist die importierende Person; jeder Import hat eine Nummer und lässt sich in der Liste der Importe komplett rückgängig machen.
Jeder Import steht im Protokoll (wer, Quelle, Anzahl). Der Export (`gamehub.php?export=cheats` bzw. `&g=Q123`) liefert die freigegebenen Cheats im selben Format.
