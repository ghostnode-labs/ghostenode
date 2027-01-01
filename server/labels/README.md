# GhostLabels – Signier-Dienst

Eigener Bluesky-Labeler (AT-Protokoll) für freiwillige, rein informative Abzeichen. Node ≥ 22, **keine npm-Pakete**, AGPL-3.0-only.
Einrichtung nur über `ghostnode labels …` (siehe `server/ROOTSERVER.md`). Schnittstelle zur Webseite: `SYNC.md`.

## Was er tut

- Hört nur auf `127.0.0.1:18200`; nginx reicht genau drei Wege weiter: `subscribeLabels` (WebSocket, nur Senden), `queryLabels`,
  `_health`. Es gibt keinen schreibenden Endpunkt.
- Holt alle 10 s den Soll-Stand von der Webseite und signiert nur die Unterschiede (secp256k1, low-S, DRISL-CBOR).
- Speicher: `labels.jsonl` (nur anhängend, fsync), `definitionen.json` (eigene Abzeichen), `ruecknahmen.json` (je Paar das höchste „seit“ eines Widerrufs, siehe `SYNC.md`; fehlt sie oder ist sie beschädigt, entsteht sie aus `labels.jsonl` neu),
  `abgleich.json` (letzter Abgleich).
- Geheimnisse nur über systemd `LoadCredential=` (`key` = Signierschlüssel, `env` = Sync-Geheimnis).

## Umgebung

| Variable | Bedeutung |
|---|---|
| `LABELS_DID` | DID des Labeler-Kontos (Pflicht) |
| `LABELS_SYNC_URL` | `https://<domain>/labelsync.php` (Pflicht) |
| `LABELS_DATA` | Datenordner, Vorgabe `/var/lib/ghostnode-labels` |
| `LABELS_PORT` | Vorgabe 18200 |
| `LABELS_RECORD_URL` | `getRecord` des eigenen PDS, Vorgabe `http://127.0.0.1:18180/…` |

## Tests

`npm test` (nur Attrappen, Beispiel-DIDs). `test/vectors.json` wurde einmalig mit `@atproto/crypto` 0.5.9 und `@atproto/common`
0.8.17 erzeugt (keine Laufzeit-Abhängigkeit). Zum Vergleich gelesen: skyware-js/labeler (MPL-2.0), bluesky-social/atproto
(MIT/Apache-2.0); kein Code übernommen.
