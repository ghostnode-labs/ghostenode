# Übergabe 30.12.2026 („Speichern“)
Nur Sicherungszweig – nicht nach main übernehmen.

## Live
- Webseite main `e5a9ba01` (Texteditor, öffentliche Pflichtseiten, Gastzugang GhostMedia/F-Droid/Design/Link-Check, Übersetzungen, Handy-Ansicht, GhostMedia-Auswahl + Telegram, KI-Rollen). Braucht noch `ghostnode update` durch die Besitzerin.
- Bot main `ade7f766`, v2.26.0.

## Paket „gesamt“: work/gesamt-1230 @ 5ee5f306 (noch NICHT auf main)
Enthält: gnlabs.de → GhostLinks + feste Wörter, work/scanner-voll (81db9de9), work/backup-nur-box (68fc25cd), work/team-namen (17982785).
- PHP-Suite 538: nur a11y, ghost18, ghost18_vault rot (Wörter „Ort“/„Stärke“ doppelt) → behoben in 5ee5f306, die betroffenen Tests danach wiederholt.
- Backup: Opus-Freigabe für main und zum Einschalten (vorher `ghostnode cloud liste` und `ghostnode cloud status` ansehen).
- Team-Namen: Opus-Prüfung wegen Nutzungslimit abgebrochen → fertigstellen, PFLICHT vor main.
- Offen: CI auf 5ee5f306 abwarten, dann main.

## Danach der Besitzerin geben
`ghostnode update`; Backups: `ghostnode backup einstellen --nur-cloud=an`; DNS für die Kurz-Domain: A `*` und A für den eigenen Namen → Server (vorhandenen TXT `_atproto.…` behalten); `ghostnode links name setzen bot --ziel=https://<Webseite>/ghostbot.php --did=…` und `ghostnode sky konto name …`.

## Reihenfolge danach
1. Social-Bot: Bluesky als Ziel (Freigabe 30.12.). 2. GhostMedia-Senden: GhostChat/Telegram, dann freie Adresse. 3. Backup-Nacharbeit N1/N2. 4. „members“-Fehler der Seitenverwaltung + Pflichtseiten im Wartungsmodus.

## Entscheidungen
- Umzug des persönlichen Bluesky-Kontos auf den eigenen Server: abgesagt.
- Open Food Facts: nur Lesen; Eintragen bräuchte ein Konto (nicht gewünscht/offen).

## Offen bei der Besitzerin
GhostPictures Fehler 500 (`ghostnode pixelfed status`/`logs`), Platz-Liste /root/platz.txt, warum das zweite Backup-Ziel nichts bekam, KI-Testkonto.
