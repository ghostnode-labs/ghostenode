# „Reise“ – Übergabeformat von GhostPlaner – Bahn

Erzeugt von `inc/modules/bahn.php` (`bahn_reise()`), heruntergeladen auf `bahn.php` über „Reise als Datei“.
JSON, UTF-8. `format` ist immer `ghostnode.reise`, `version` zurzeit `1`. Neue Felder können ohne neue Fassung dazukommen
(Leser ignorieren Unbekanntes); Umbenennen, Entfernen oder geänderte Bedeutung heben die Fassung an.

Zeiten: ISO 8601 mit Versatz, in der Zone des jeweiligen Halts (`halt.zone`). `ist` ist `null`, wenn es keine Echtzeitdaten gibt.
Texte aus der Quelle (Namen, Hinweise) sind Fremddaten: bei der Anzeige escapen; Adressen sind nur `https`.
Preise gibt es nicht.

## Kopf

| Feld | Bedeutung |
|---|---|
| `format`, `version` | `ghostnode.reise`, `1` |
| `erzeugt` | Stand der Daten |
| `quelle` | `name`, `url` (kann beim eigenen Server leer sein), `hinweis` (Quellen-/Lizenzhinweis, Nennung Pflicht), `karte`, `karte_url` |
| `von`, `nach` | Halt |
| `abfahrt`, `ankunft` | `{soll, ist}` der ganzen Reise |
| `dauer_min`, `umstiege` | Zahlen |
| `echtzeit` | `voll`, `teilweise`, `keine` |
| `ausfall` | mindestens eine Fahrt fällt aus |
| `abschnitte` | Liste in Reihenfolge: `art` = `fahrt` oder `fussweg` |

Halt: `{name, id, lat, lon, zone}` (`id` ist die Kennung der Quelle, nicht dauerhaft stabil).
Punkt (`ab`/`an`): `{halt, soll, ist, gleis_soll, gleis_ist, ausfall}` (Gleis `""` = unbekannt).

## Abschnitt `fussweg`

`dauer_min`, `meter`, `ab`, `an`.

## Abschnitt `fahrt`

`linie`, `zugnummer`, `modus` (Kennung der Quelle), `verkehrsmittel` (deutsch), `betreiber`, `richtung`, `fahrt_id`
(zum Neu-Laden), `ab`, `an`, `dauer_min`, `echtzeit`, `ausfall`, `fahrrad` (`true`/`false`/`null`),
`rollstuhl` (`ja`, `teilweise`, `nein`, `unbekannt`), `durchgehend` (Weiterfahrt ohne Umsteigen), `anbieter_url` (kann leer sein),
`hinweise` (`{titel, text, url}`), `zwischenhalte`: `{halt, an_soll, an_ist, ab_soll, ab_ist, gleis_soll, gleis_ist, ausfall}`.

Ab der zweiten Fahrt (außer `durchgehend`) zusätzlich `umstieg`:
`{halt, zeit_soll_min, zeit_ist_min (oder null), fussweg_min, status}` mit `status` = `ok`, `knapp` (unter 4 Minuten Puffer
nach dem Fußweg) oder `verpasst`.
