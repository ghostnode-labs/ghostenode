# Nexus-Lizenzen 2.0 – Speicherung der Schlüssel (9.9)

Logik: `inc/modules/nexuslic.php`, Schnittstelle `nexuslic.php`, Konto-Seite `me.php?tab=lic`, Admin `inc/admin/lic_tab.php`.

## Signierte Schlüssel nur verschlüsselt

Ein NXK1-Schlüssel ist auf der Webseite ein Anmelde-Nachweis (`nw_auth`: Warnliste, Community). Deshalb steht er seit Migration 4
nicht mehr im Klartext in `lic_keys.token`, sondern nur

- AES-256-GCM-verschlüsselt in `token_enc` – Schlüssel „nexuslic“ in `data/keys/` (über `inc/core/crypto.php`, **nicht** in der Datenbank),
- plus `token_hash` (SHA-256), der beim Lesen geprüft wird.

Ein reiner Hash reicht nicht, weil `a=mine` den Schlüssel an die App zustellen muss.

Migration: Jede Zeile wird erst verschlüsselt; nur wenn das sicher geklappt hat (`gcm:`), wird sie umgeschrieben, sonst bleibt sie unverändert
(Übergang, nächster Versuch beim nächsten Aufruf). SQLite: danach `PRAGMA secure_delete` + `VACUUM`, damit der Klartext nicht in freien Seiten
der Datei liegen bleibt. MySQL/MariaDB: InnoDB kann alte Werte noch eine Weile in freien Seiten/Undo-Logs halten – bei Bedarf einmal
`OPTIMIZE TABLE <präfix>lic_keys` von Hand.

## Was Backups noch enthalten (nur Hinweis – das Server-Backup wurde nicht umgebaut)

- **Alte Server-Backups** (`/var/backups/ghostnode`, Standard 14 Tage, `BACKUP_KEEP_DAYS`) wurden vor der Migration erstellt und enthalten die
  Schlüssel noch **im Klartext** (Datenbank-Dump bzw. SQLite-Datei). Sie verschwinden erst mit der Aufbewahrungsfrist; wer sicher gehen will,
  löscht ältere Backups nach dem Update von Hand.
- **`data/keys/` liegt im selben Server-Backup** wie die Datenbank: `server/libexec/ghostnode-backup.sh` packt `data/` (ohne `data/idcheck`)
  in `webseite-data.tar.gz` und alles zusammen in ein Tar. Ist ein age-Empfänger eingetragen (`@BACKUP_RECIPIENTS@`), ist das ganze Tar mit
  age verschlüsselt – sonst liegen Datenbank und Schlüssel unverschlüsselt nebeneinander. Die Verschlüsselung schützt also gegen einen
  reinen Datenbank-Abzug, nicht gegen ein unverschlüsseltes Voll-Backup. Deshalb: age-Empfänger einrichten (`server/SECURITY.md`).

## Geräte, Übertragen, Erinnerung

- `lic_devices`: Geräte-ID der App nur als SHA-256 (mit Zweck), Name, Version, zuletzt gesehen. „Entfernen“ ist Verwaltung/Komfort –
  Schlüssel werden in der App offline geprüft, eine veränderte App könnte es ignorieren. Wirklich entzogen wird ein Schlüssel nur durch
  **Sperren** (Sperrliste, alle Apps ≤ 6 h, Webseite sofort).
- `lic_transfers`: höchstens eine offene Anfrage je Schlüssel (`pending_kid` UNIQUE). Annehmen läuft in einer Transaktion: Anfrage
  beanspruchen → alten Schlüssel per `UPDATE … WHERE revoked = 0` sperren → neuen ausstellen (ohne Name/Notiz der bisherigen Person,
  Notiz „übertragen“); jeder Fehler rollt alles zurück.
- `lic_remind`: Ablauf-Erinnerung je Konto, Schlüssel und Ablaufdatum einmal (Aufgabe `nexuslic`).
