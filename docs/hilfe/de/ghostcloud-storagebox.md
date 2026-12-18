# GhostCloud: Hauptspeicher auf der Hetzner Storage Box

Zielgruppe: Admins des GhostNode-Servers.

GhostCloud ist der Dienst für Dateien auf Basis von Nextcloud. Diese Anleitung beschreibt, wie die **Dateien** von GhostCloud auf eine Hetzner Storage Box umziehen. Die Befehle stammen aus `server/module/61-nextcloud.sh` (Funktion `nc_hb_cmd`). Platzhalter: `uNNNNN-subN` steht für deinen Sub-Account-Namen.

## 1. Was das macht

- Die **Dateien** von GhostCloud liegen dann auf der Storage Box. Die Verbindung läuft per SMB 3 (verschlüsselt).
- Der **Vorschau-Cache** (`appdata_*`) und die **Datenbank** bleiben auf dem Server.
- Die Dateien sind danach **nicht mehr im täglichen Backup**. Sichern tun sie nur die Snapshots der Storage Box.

## 2. Vorbereitung in der Hetzner Console

1. Storage Box öffnen, **SMB** für die Box einschalten.
2. Einen **eigenen Sub-Account nur für GhostCloud** anlegen (Form `uNNNNN-subN`), mit SMB-Zugriff. **Nie das Hauptkonto verwenden**: es sieht alle Sub-Accounts, auch das Backup.
3. Externe Erreichbarkeit für den Sub-Account ausschalten. *(Diese Einstellung steht nicht im Skript; bitte in der Console prüfen.)*
4. **Automatische Snapshots** einschalten, z. B. täglich, 14 behalten. Die Snapshots sind die Sicherung der Dateien.

## 3. Umzug

Auf dem Server, als root:

```bash
ghostnode update
ghostnode backup
ghostnode nextcloud hauptspeicher storagebox --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN --budget=10T
```

- Das Passwort des Sub-Accounts wird im Terminal **unsichtbar** abgefragt. Bei einem erneuten Aufruf ohne Eingabe (Enter) bleibt das gespeicherte Passwort erhalten.
- Mit `--stdin` wird das Passwort als erste Zeile über die Standardeingabe gelesen.
- Bei Verbindungsproblemen zusätzlich `--smb=3.0` angeben (Standard ist 3.1.1).
- `--budget=10T` legt fest, wie viel der Box GhostCloud nutzen darf. `ganz` bedeutet die ganze Box.
- Während des Kopierens läuft GhostCloud im **Wartungsmodus**. Die Kopie wird danach mit einem Prüflauf verglichen. Schlägt der Umzug fehl, bleibt Nextcloud lokal unverändert.

## 4. Prüfen

```bash
ghostnode nextcloud hauptspeicher status
```

Die Ausgabe zeigt Box, SMB-Version, Einhängestatus, Vorschau-Cache, Sperren über Valkey und den Füllstand. Danach einmal in GhostCloud anmelden, eine Datei hochladen und wieder öffnen.

## 5. Aufräumen

Erst wenn alles geprüft ist:

```bash
ghostnode nextcloud hauptspeicher alte-kopie-loeschen
```

Der Befehl fragt nach der Bestätigung `LÖSCHEN`. Er geht nur im Terminal. Gelöscht wird die alte lokale Kopie in `…/data`, der Vorschau-Cache bleibt. Die Dateien auf der Box bleiben.

## 6. Später

- **Budget ändern:** `ghostnode nextcloud hauptspeicher budget 12T` oder `ghostnode nextcloud hauptspeicher budget ganz`. Ohne Angabe zeigt der Befehl das aktuelle Budget.
- **Füllstand:** Warnung ab 80 %, rot ab 90 % (gemessen für die Box und für das Budget, alle 10 Minuten). Die Anzeige findest du auf der Zentrale-Karte GhostCloud. *(Die Karte selbst ist im Skript nicht geprüft.)*
- **Zurück auf lokal:**

  ```bash
  ghostnode nextcloud hauptspeicher lokal
  ```

  Die Daten werden zurückkopiert. Die Kopie auf der Box bleibt bestehen und muss in der Hetzner Console selbst gelöscht werden. Der gespeicherte Zugang wird nicht automatisch entfernt; das geht manuell mit den Dateien, die der Befehl ausgibt.

## 7. Fehlerhilfe

- **Box nicht erreichbar:** GhostCloud startet absichtlich nicht. Prüfen mit `systemctl status mnt-gnnextcloud.mount`. Der Einhängepunkt ist `/mnt/gnnextcloud`, der Systemd-Name daher `mnt-gnnextcloud.mount`.
- **„Datenordner ohne Prüfdatei“:** Ab Skript-Stand 18.12. erkennt GhostNode die Prüfdateien `.ncdata` und `.ocdata`. Lösung: `ghostnode update`.
- **Einhängen klappt nicht:** Passwort prüfen, SMB für den Sub-Account in der Hetzner Console prüfen, Port 445 muss erreichbar sein, sonst `--smb=3.0` probieren. Neu eingeben:

  ```bash
  ghostnode nextcloud hauptspeicher storagebox --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN
  ```
- **Protokolle:**

  ```bash
  ghostnode nextcloud logs
  journalctl -u mnt-gnnextcloud.mount
  ```

## 8. Wichtig

- Im Box-Ordner (`ncdata` auf der Box) **nie von Hand löschen oder verschieben**. Nextcloud verwaltet diesen Ordner.
- Die serverseitige Verschlüsselung (`files_encryption`) liegt im Datenordner und wird mit umgezogen.
- Vor dem Umzug immer `ghostnode backup` ausführen. Das Skript prüft das ebenfalls und bricht ohne frisches Backup ab.

**Unsicher (nicht im Skript belegt):** die Einstellungen in der Hetzner Console (Punkt 2, außer SMB und Sub-Account) und die Anzeige auf der Zentrale-Karte GhostCloud (Punkt 6).
