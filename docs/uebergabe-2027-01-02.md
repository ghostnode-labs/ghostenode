# Übergabe 02.01.2027, 15:35 („Speichern“; weiter um 18:11)

## Im Hauptstand (main = 26d7775c)
- GhostSky-Web Etappe 1 (Verbinden, Lesen) und 2 (Schreiben), Bluesky-Sicherung mehrerer Konten, GhostTranslate-Mischung, Such-Favoriten, GhostSky 18+ mit Einzelrecht, Grauzonen-Gruppe.
- Auf dem Server erst nach `ghostnode update` (Besitzerin, sobald der Cloud-Upload vom Backup fertig ist). Das Nacht-Update läuft nur mit eingerichteten Signaturschlüsseln.

## In Arbeit: Etappe 3 (Mitteilungen + GhostPush) – work/ghostsky-web3 @ 3f8f2c27, Schema 52
- Gebaut. Erste Opus-Prüfung (cd9dbb23): 1 Muss, 5 Soll. Alles korrigiert (a2f72834, 3f8f2c27), Einzeltests laut Helfer grün.
- Beim Speichern abgebrochen: Nachprüfung durch Opus (Diff cd9dbb23..3f8f2c27) und volle Testreihe (76 Testläufe fertig, alle grün).
- Nächste Schritte: 1. Nachprüfung neu starten, 2. volle Testreihe SQLite + MySQL, 3. CI (11 grün), 4. main.

## Danach, eins nach dem anderen (docs/ghostsky-web-plan.md)
- Etappe 4 Profil + Ordnung, 5 Direktnachrichten, 6 Extras.
- GhostLive (#206, #209), sobald der Server einige Tage stabil ist.
- work/medien-ziele: höhere Migrationsnummer nötig, Opus-Prüfung fehlt. work/stylus-youtube: wartet auf ihr Ja.

## Termine
- Fr 08.01. 13:10 Umzug GhostSocials/GhostPictures (erst Verlustliste, Umstellung nur nach ihrem OK). 09.01. 13:10 BotW-Mehrspieler nachsehen.

## Bei der Besitzerin
- `ghostnode update`, Zentrale → Domains prüfen, ghostsky.php verbinden, Bluesky-Sicherung einrichten, Freunde in die Grauzonen-Gruppe, `ghostnode versionen update mailcow`, `ghostnode matrix update`, MC-HOST24 wegen der Abstürze fragen.
