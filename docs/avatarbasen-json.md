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

## Admin-Hilfe (Moderation)

- **Recht:** `avatarbases.moderate` (Admin → Rollen). Die Besitzerin/Administratoren haben es über die Systemrolle automatisch.
- **Wo:** `avatarbasen.php?mod=1` (Knopf „🛡 Moderation“ oben auf der Seite, nur mit Recht sichtbar).
- **Warteschlange:** neue Vorschläge aus den Favoriten (Status „wird geprüft“) und Einträge mit offenen Meldungen.
  Ab 3 offenen Meldungen geht ein freigegebener Eintrag automatisch zurück in die Prüfung.
  Aktionen: Freigeben, Ablehnen, Ausblenden, Meldungen erledigt, Löschen; „Angaben bearbeiten“ für Kategorie, Plattform,
  Performance-Stufen, Features, Tags und Lizenzhinweis. Jede Aktion steht im Protokoll (Audit-Log, „Avatar-Basen: …“).
- **18+:** Produkte mit 18+-Begriffen (Text wird vorher vereinheitlicht: Vollbreite, Nullbreite-/Bidi-Zeichen, Satzzeichen, „N S F W“, CJK-Begriffe wie 18禁/成人向け/アダルト; geprüft wird die volle Beschreibung), Shop-Kennzeichen (`is_adult`/`nsfw`/`seller_nsfw`/nicht leere Jinxxy-`restrictions`, auch in escapetem JSON) oder Altersabfrage (auch Booth-Knopf „js-approve-adult“) werden nie übernommen; dasselbe gilt für Notizen, Tags und Listennamen; wird es nachträglich erkannt
  (Preis-Aktualisierung), blendet die Aufgabe den Eintrag aus („18+ erkannt (automatisch)“) – eine Freigabe ist dann gesperrt.
- **Features erweitern:** Einstellung `ab_features_extra` (eine Bezeichnung pro Zeile) ergänzt die festen Features.
- **Aufgabe „avatarbasen“** (Admin → System → Aufgaben): holt Preise gespeicherter Produkte höchstens 1× am Tag neu
  (40 je Lauf), pausiert bei Not-Aus/Wartung. Not-Aus/Wartung sperren auch neue Abrufe, Vorschläge und Importe.
- **Nie gespeichert:** Zugangsdaten zu Shops (es gibt keinen API-Zugang), Cookies, Kundendaten. Gespeichert werden nur
  Name, gekürzte Beschreibung, Preis, Shop-Name, Link und ein verkleinertes Bild.
