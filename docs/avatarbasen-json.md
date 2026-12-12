# 🧩 Avatar-Basen & ⭐ Favoriten – JSON-Formate

Zwei Formate, beide UTF-8-JSON. Beim Import gilt dieselbe Prüfung wie bei der Eingabe auf der Seite
(nur https, Shop-Domains, 18+-Begriffe → nicht übernommen, Texte gekürzt, unbekannte Werte verworfen).
Jeder Import zeigt zuerst eine Vorschau (Trockenlauf) und lässt sich danach rückgängig machen.

## `ghostnode-favorites-v1` – eigene Favoritenlisten (jedes Konto, ⭐ Meine Favoriten → ⇅ JSON)

```json
{
  "format": "ghostnode-favorites-v1",
  "exported": "2026-12-12T10:00:00+01:00",
  "lists": [
    {
      "name": "Wunschliste",
      "items": [
        {
          "url": "https://jinxxy.com/creator/produkt",
          "name": "Nur zur Info – beim Import werden die Daten neu von der Shop-Seite geholt",
          "note": "eigene Notiz",
          "categories": ["furry"],
          "platform": "beide",
          "features": ["physbones", "facetracking"],
          "tags": ["fuchs", "toggles"],
          "state": "wish",
          "rating": 4
        }
      ]
    }
  ]
}
```

- `url`: Produkt-Link von jinxxy.com, gumroad.com (`…/l/name`) oder booth.pm (`…/items/123`). Andere Adressen werden übersprungen.
- `categories`: `furry`, `kemono`, `mensch`, `roboter`, `fantasy`, `sonstiges`.
- `platform`: `pc`, `quest`, `beide`, `unbekannt`. `state`: `wish` (Wunschliste) oder `bought` (gekauft). `rating`: 0–5.
- `features`: `physbones`, `facetracking`, `eyetracking`, `toggles`, `customizer`, `questversion`, `contacts`, `digits`, `gogoloco`
  (+ von der Moderation ergänzte Werte).
- Listen werden über den Namen zugeordnet (gleicher Name = bestehende Liste); Einträge, die dort schon stehen, werden übersprungen.
- Höchstens 50 Einträge je Import (jeder Eintrag ruft die öffentliche Shop-Seite ab), höchstens 10 Importe pro Stunde.

## `ghostnode-avatarbases-v1` – Community-Datenbank (nur Recht `avatarbases.moderate`)

```json
{
  "format": "ghostnode-avatarbases-v1",
  "exported": "2026-12-12T10:00:00+01:00",
  "bases": [
    {
      "name": "Beispiel-Fuchs",
      "creator": "Beispiel-Creator",
      "store": "jinxxy",
      "url": "https://jinxxy.com/creator/fuchs",
      "price_cents": 3500,
      "currency": "USD",
      "description": "Kurze Beschreibung (Klartext, max. 1000 Zeichen)",
      "categories": ["furry"],
      "platform": "beide",
      "perf_pc": "good",
      "perf_quest": "medium",
      "features": ["physbones", "gogoloco"],
      "tags": ["fuchs"],
      "license_note": "nur persönlich, kein Reupload"
    }
  ]
}
```

- `url` muss https sein; Links von Jinxxy/Gumroad/Booth werden normalisiert, andere https-Adressen werden als Shop „Andere“ übernommen (ohne Abruf).
- `price_cents`: Preis in Hundertsteln (auch bei JPY: 500 Yen = 50000), `null` = unbekannt, `0` = kostenlos.
- `perf_pc`/`perf_quest`: `excellent`, `good`, `medium`, `poor`, `verypoor` oder leer.
- Dubletten (gleiche normalisierte URL, in der Datei oder schon in der Datenbank) werden übersprungen.
- Importierte Einträge sind sofort freigegeben; „Rückgängig“ entfernt alle Einträge dieses Imports (Produktdaten nur, wenn sie
  sonst niemand in seinen Favoriten hat). Export: alle freigegebenen Einträge (höchstens 500).
