# GhostNode auf dem eigenen Root-Server

`ghostnode-root.sh` richtet einen Server (Debian 12, Ubuntu 22.04 oder 24.04) für GhostNode und VRC Nexus ein, hält ihn aktuell und prüft ihn.
Er verträgt sich mit **Pterodactyl** (Panel + Wings) auf demselben Server.

## Rollen

| Rolle | Was hier läuft | Was woanders bleibt |
|---|---|---|
| `alles` (Standard) | alles von GitHub: Webseite (`ghostenode`, Apache + PHP-FPM), MariaDB, Discord-Bot (`node_discord`), HypeRate-Weiterleitung (`vrc_nexus`), TURN, Mumble, Poster-FTPS, Mail, Aufgabenplaner, Firewall, Backup | – |
| `dienste` | nur Bot, HypeRate, TURN, Mumble, Firewall, Backup | Webseite, MySQL, FTP, Mail bleiben z. B. auf Plesk |

Die Rolle fragt das Script beim `install` ab. Sie steht danach in `/etc/ghostnode/setup.conf`.

## Bausteine

| Teil | Was läuft | Adresse |
|---|---|---|
| `hr` | HypeRate-Weiterleitung (Node.js, ohne Pakete) | `https://hr.<domain>` |
| `bot` | GhostNode-Discord-Bot mit Web-Dashboard | `https://discord.<domain>` |
| `turn` | TURN/STUN (coturn) für Anrufe im Nexus-Chat. Die Zugangsdaten erzeugt die Webseite je Konto. | `turn.<domain>:3478 / 5349` |
| `voice` | Mumble-Sprachserver + Voice-Authenticator (Anmeldung nur mit GhostNode-Konto, siehe „Sprachräume“) | `voice.<domain>:64738` |
| `tls` | Let's-Encrypt-Zertifikat für alle Namen mit automatischer Verlängerung (gilt auch für coturn, Mumble und FTPS) | – |
| `fw` | Firewall (ufw), fail2ban, automatische Sicherheitsupdates | – |
| `web`, `db`, `ftp`, `mail`, `cron` | nur Rolle `alles`: Webseite, MariaDB, Poster-FTPS, Mailversand, Aufgabenplaner alle 5 min | `https://<domain>` |

Das Server-Backup läuft täglich um 03:17 und wird 14 Tage aufbewahrt (`/var/backups/ghostnode`).

## Vorher: DNS

Lege A-Einträge auf die IP des Servers an: `hr.<domain>`, `discord.<domain>`, `turn.<domain>`, `voice.<domain>`.
Bei Rolle `alles` kommen `<domain>` und `www.<domain>` dazu.
Bei Rolle `dienste` zeigen `<domain>`/`www` weiter auf Plesk.
Stehen die Einträge noch nicht, läuft trotzdem alles. Die Zertifikate holst du später mit `… certs`.

## Einrichten

```bash
# als root auf dem Server – holt Git, das Repo (oder aktualisiert es) und startet die Einrichtung
curl -fsSL https://raw.githubusercontent.com/ghostnode-labs/ghostenode/main/server/install.sh | bash
```
Derselbe Befehl später noch einmal führt ein Update aus.

Das Script fragt nach Rolle, Domain, E-Mail für Let's Encrypt, Adressen und Schlüsseln.
**Alle Schlüssel sind optional.** Lässt du einen leer, bleibt die Funktion aus, bis du sie mit `… secrets` nachträgst.

| Schlüssel | Wofür | Woher |
|---|---|---|
| HypeRate-API-Key | Puls über HypeRate | HypeRate-Entwicklerzugang |
| Discord-Bot-Token, Application-ID | Bot | Discord-Entwicklerportal → Bot |
| OAuth2-Client-Secret (Bot) | Anmeldung am Bot-Dashboard; als Redirect `https://discord.<domain>/callback` eintragen | Discord-Portal → OAuth2 |
| Discord-Client-ID/-Secret (Webseite, nur `alles`) | „Mit Discord anmelden“; geht auch später im Admin | Discord-Portal (eigene App) |
| SMTP-Server, Benutzer, Passwort (nur `alles`) | E-Mails, z. B. bei Status-Störungen | dein Mail-Anbieter |

Bei Rolle `alles` öffnest du danach `https://<domain>/admin.php` und legst das **Besitzer-Konto** an.

## Reverse Proxy

nginx steht immer vorne auf 80/443 und übernimmt HTTPS. Dahinter laufen nur intern (127.0.0.1):

| Name | Dienst |
|---|---|
| `<domain>`, `www.<domain>` | Apache + PHP-FPM auf `127.0.0.1:18080` |
| `hr.<domain>` | HypeRate-Weiterleitung, Dienst `ghostnode-hr` auf `127.0.0.1:18091` |
| `discord.<domain>` | Discord-Bot mit Dashboard, Dienst `ghostnode-bot` auf `127.0.0.1:18092` |

Pterodactyl-Eggs werden nicht mehr genutzt. Läuft auf dem Server trotzdem ein Pterodactyl-Panel, bleibt es unangetastet.

Die Anmeldung am Bot-Dashboard läuft über die Webseite (`botdash.php`). Den gemeinsamen Schlüssel trägt das Script automatisch auf beiden Seiten ein.

## Rolle „dienste“: Anrufe für die Plesk-Webseite

Liegt die Webseite auf Plesk, schreibt das Script den TURN-Zugang nach `/etc/ghostnode/turn-fuer-plesk.json` (nur root).
Lade diese Datei in Plesk mit dem Dateimanager als `data/keys/turn.json` in die Webseite hoch und setze die Rechte auf 600. Danach laufen die Anrufe im Nexus-Chat über diesen Server.

## Notfall-Zugang zur Webseite (SSH)

Für den Fall, dass die Anmeldung auf der Webseite nicht mehr geht: Wer root auf dem Server ist, kommt so wieder hinein. Jede Änderung landet im Protokoll.

```bash
bash /root/ghostenode/server/ghostnode-root.sh login liste              # Konten, Rollen, Sperren, Zwei-Faktor
bash /root/ghostenode/server/ghostnode-root.sh login entsperren         # „Zu viele Fehlversuche“ aufheben
bash /root/ghostenode/server/ghostnode-root.sh login passwort BENUTZER   # Einmal-Passwort, beim Login neu setzen
bash /root/ghostenode/server/ghostnode-root.sh login 2fa-aus BENUTZER   # Zwei-Faktor aus (Handy verloren)
bash /root/ghostenode/server/ghostnode-root.sh login aktivieren BENUTZER
```

## Server-Dashboard im Admin-Panel

Unter Admin → **🖥 Server** (Recht „System“) siehst du:
- CPU, RAM und Festplatte (jedes Dateisystem einzeln: System, Webseite, Datenbank, Backups …) – ab 80 % Belegung erscheint oben eine Warnung, ab 95 % rot
- alle Dienste mit Knopf zum Neustarten
- geplante Aufgaben, Backups, Zertifikat, Versionen, offene Paket-Updates und das Protokoll

Mit den Knöpfen startest du Backup, Update von GitHub, Prüfung, Zertifikate und den Wächter.

Dafür schreibt ein Root-Agent (`/usr/local/sbin/ghostnode-agent`, jede Minute) den Status nach `/var/lib/ghostnode/status.json`. Er führt nur fest erlaubte Aufträge aus, die die Webseite in `/var/lib/ghostnode/requests/` ablegt. Die Webseite selbst bekommt keine Root-Rechte. Jeder Auftrag erscheint im Protokoll.

## Sprachräume (Voice 2.0): Mumble mit GhostNode-Konto

Mumble-Kanäle sind die Sprachräume von VRC Nexus. Anmelden kann sich nur, wer ein GhostNode-Konto hat – über VRC Nexus mit einem
kurzlebigen Einmal-Token der Webseite. Gäste gibt es nicht. Plan: `docs/VOICE2-PLAN.md` im App-Repo (`vrc_nexus`).

**Was das Script einrichtet** (`install`, jedes `update`, nach `certs`):

| Teil | Wie |
|---|---|
| mumble-server | Ice nur an `127.0.0.1:6502` (`ice=`, `icesecretwrite`/`icesecretread` = zufälliges Geheimnis), D-Bus aus. Port 6502 wird **nie** in der Firewall geöffnet. Werte werden über die Umgebung geschrieben, nie über die Kommandozeile (nicht in `ps` sichtbar). mumble-server 1.5 (Debian 13, Ubuntu 24.04) liest `/etc/mumble/mumble-server.ini`, ältere `/etc/mumble-server.ini` – das Script erkennt beides. Neustart nur, wenn sich die ini wirklich ändert. |
| Serverpasswort | zweite Sperre: zufällig und niemandem bekannt (`MUMBLE_LOCK_PASS` in `secrets.env`). Vom Authenticator angenommene Konten fragt murmur nicht danach. Fällt der Authenticator aus, kommt so niemand herein (außer SuperUser). Eigenes Passwort: beim `install` angeben (`MUMBLE_PASS`). Abschalten (nicht empfohlen): `MUMBLE_LOCK_PASS='aus'` in `secrets.env`, dann `ghostnode update`. |
| Schlüssel | `GN_VOICE_AUTH_SECRET` (Token-HMAC) und `GN_VOICE_SYNC_SECRET` (Abgleich) – zwei verschiedene Zufallswerte – und `MUMBLE_ICE_SECRET` in `/etc/ghostnode/secrets.env` (nur root). Die Webseite bekommt `GN_VOICE_HOST`, `GN_VOICE_AUTH_SECRET`, `GN_VOICE_SYNC_SECRET` über den PHP-FPM-Pool und `web.env`. Webseite auf Plesk: `/etc/ghostnode/voice-fuer-plesk.json` als `data/keys/voice.json` hochladen und den Sprach-Host im Admin eintragen. |
| Dienst `ghostnode-mumble-auth` | Python 3 + ZeroC Ice (Pakete `python3-zeroc-ice`, `zeroc-ice-slice`), Code root-eigen und schreibgeschützt in `/opt/ghostnode-mumble-auth` (Quelle `server/mumble-auth/`, Lizenz **GPL-2.0-or-later**). Läuft als eigener Benutzer `mumble-auth`, `ProtectSystem=strict`, `NoNewPrivileges`, ohne Capabilities, `Restart=on-failure`. Schlüssel nur in `/etc/ghostnode/mumble-auth.env` (0600 root, systemd liest sie beim Start). Zustand (nur Kanal-IDs und Zeitstempel, keine Tokens) in `/var/lib/ghostnode-mumble-auth/`. |

Fehlt `python3-zeroc-ice` in der Paketquelle, warnt das Script deutlich. Mumble bleibt dann gesperrt (nur SuperUser), bis das Paket da ist und `ghostnode update` läuft.

**Wie die Anmeldung läuft:**
1. VRC Nexus holt mit dem GhostNode-Konto `api.php?r=voice/token` → Token `gnv1.<payload>.<mac>` (120 s gültig, an `voice.<domain>` gebunden).
2. murmur fragt den Authenticator (`authenticate`). Der prüft das Token **offline**: HMAC-SHA256 in konstanter Zeit, Ablauf, Host, Format.
3. Einmal-Nutzung: Die jti wird lokal gemerkt und bei der Webseite eingelöst (`voice/sync` `op=consume`). Ist die Webseite nicht erreichbar → **abgelehnt** (fail closed).
4. Angenommen: Mumble-ID = 1 000 000 + GhostNode-ID, Anzeigename von der Webseite, Gruppen `gn_user`, `gn_admin`, `gn_mod`, `gn_role_<id>`, `gn_club_<id>[_mod]`, `gn_vrcg_…`, `gn_v18`.
5. Ohne gültiges Token (auch „Gast“ mit Serverpasswort) → abgelehnt. Ausnahme: der Name **SuperUser** – murmur prüft dann selbst das SuperUser-Passwort (Notfallzugang, geht auch ohne Webseite).

**Abgleich (alle 60 s):** Der Dienst holt `voice/sync` (signiert mit `GN_VOICE_SYNC_SECRET`, lokal über 127.0.0.1) und
- legt Kanäle an, benennt um, verschiebt, sortiert; 18+-Kanäle heißen am Server neutral `R-<id>` ohne Beschreibung; meldet neue Kanal-IDs zurück (`op=map`);
- archivierte Kanäle: nur noch `gn_admin`. Auf der Webseite gelöschte Kanäle werden am Server **nicht gelöscht**, nur gesperrt (nur `gn_admin`);
- setzt die ACL „fail closed“: Wurzel `@all` darf nichts (auch nicht registrieren), `gn_user` darf nur durchgehen; jeder Kanal: `@all` verweigert, die Gruppen der Webseite dürfen betreten/sprechen/moderieren, 18+ zusätzlich `!gn_v18` verweigert (gilt auch für Admins);
- setzt Willkommenstext, Bandbreite, max. Nutzer (Ice `setConf`);
- trennt Personen, deren Konto gesperrt ist oder deren Rechte weggefallen sind, und alle in einem 18+-Kanal ohne `gn_v18`.
Ist die Webseite nicht erreichbar, bleibt die letzte ACL stehen; neue Anmeldungen scheitern (fail closed).

**Andere Mumble-Programme:** Nur Konten mit `gn_admin` (Besitzerin/Admins) dürfen sich mit dem normalen Mumble-Client verbinden; alle anderen werden getrennt („Bitte mit VRC Nexus verbinden“). Erkannt wird das an der Programmkennung (`release` beginnt mit „VRC Nexus“). Die Kennung ist fälschbar – das schützt vor Versehen, **nicht vor Angriffen**. Die eigentliche Grenze bleiben Token und ACL. Im Admin → Sprachräume lässt sich das auch ganz verbieten (`foreign_clients = none`).

**Prüfen:** `ghostnode check` zeigt „Voice-Authenticator läuft“, „an mumble-server angemeldet“, „Abgleich mit der Webseite läuft“, „Ice nur auf 127.0.0.1“ und „Ice mit Geheimnis“. Protokoll: `journalctl -u ghostnode-mumble-auth -f` (enthält nie Tokens oder Schlüssel).

## Feinabstimmung (PHP-FPM und MariaDB)

`ghostnode install` und jedes `ghostnode update` stellen PHP-FPM (Pool `ghostnode`) und MariaDB nach Kernen und RAM ein. Geändert wird nur, wenn sich ein Wert ändert; vorher wird geprüft (`php-fpmX.Y -t`, `mariadbd --help --verbose` bzw. `mysqld --validate-config`). Ist die neue Einstellung ungültig, bleibt der alte Stand. Sicherungen liegen daneben als `*.bak-ghostnode-<Zeit>` (die letzten 3).

- frei = RAM − System (5 %, mind. 1 GB) − andere Dienste (20 %, höchstens 3 GB) − Spielserver (50 %, nur mit Pterodactyl-/Pelican-Wings)
- MariaDB `innodb_buffer_pool_size` = min(RAM/4, frei·2/5, 16 GB), Datei `/etc/mysql/mariadb.conf.d/90-ghostnode.cnf`; wird ohne Neustart übernommen (`SET GLOBAL`), ebenso `max_connections` = PHP-Worker + 64 (mind. 151)
- PHP `pm.max_children` = (frei − Puffer)/2 ÷ Worker-Größe (gemessen, sonst 64 MB), höchstens 6 je Kern (max. 200); Reserve Kerne/2 … Kerne·2
- Beispiel 16 Kerne / 62 GB: 96 Worker (Start 20, Reserve 8–32), Puffer 15 GB, max_connections 160 (mit Wings: Puffer 9 GB)

Eigene Werte oder abschalten in `/etc/ghostnode/tune.conf` (wird beim ersten Lauf mit Beispielen angelegt): `TUNE=off`, `TUNE_PHP=off`, `TUNE_DB=off`, `PHP_MAX_CHILDREN=48`, `DB_BUFFER_POOL_MB=8192`, `TUNE_RESERVE_MB=4096` …

## Alte MySQL übernehmen und als Backup nutzen

Beim `install` fragt das Script nach einer alten MySQL (z. B. Plesk), also nach Adresse, Port, Datenbank, Benutzer und Passwort. Dann:
1. Es sichert die alte Datenbank als `/var/backups/ghostnode/alte-mysql-….sql.gz`.
2. Es spielt sie einmalig in die neue MariaDB ein, mit Sicherung vorher und automatischem Rückweg bei Fehlern.
3. Auf Wunsch wird die alte MySQL danach zum Backup-Ziel: Jede Nacht um 03:17 wird die neue Datenbank dorthin gespiegelt.

Später geht das mit: `… olddb` (erneut versuchen), `… olddb --force` (neu holen), `… olddb --neu` (Zugang ändern).

In Plesk muss beim Datenbank-Benutzer der Fernzugriff erlaubt sein, entweder von der IP des neuen Servers oder von „beliebig“.

## Befehl „ghostnode“

Nach `install` oder `update` gibt es den Befehl `ghostnode` (Link auf dieses Script, mit Tab-Vervollständigung). Einmalig von Hand anlegen: `bash /root/ghostenode/server/ghostnode-root.sh cli`. Übersicht: `ghostnode help`.

```
ghostnode update    ghostnode bot    ghostnode check    ghostnode bericht    ghostnode login liste
```

## Eigene Skripte

Eigene Skripte in `server/scripts/` (im Git) legen, dann `ghostnode scriptload` – sie werden geprüft, nach `/opt/ghostnode/scripts/` kopiert und sind als `gn-NAME` aufrufbar; Zeitpläne und Einmal-Ausführung über Steuerzeilen. Details: `server/scripts/README.md`. `ghostnode update` spielt sie ebenfalls ein.

## Später

```bash
bash /root/ghostenode/server/ghostnode-root.sh update    # aktualisieren, Dienste neu starten, alles prüfen
bash /root/ghostenode/server/ghostnode-root.sh check     # Dienste, Seiten, Ports, Zertifikat, Firewall prüfen
bash /root/ghostenode/server/ghostnode-root.sh certs     # Zertifikate holen/erweitern (nach DNS-Umstellung)
bash /root/ghostenode/server/ghostnode-root.sh secrets   # Schlüssel ändern und übernehmen
bash /root/ghostenode/server/ghostnode-root.sh backup    # Backup jetzt (→ /var/backups/ghostnode)
```

Optionen: `--yes` (keine Rückfragen), `--no-tls`, `--only=hr,bot`, `--skip=voice,turn`.

## Wo liegt was

| Pfad | Inhalt |
|---|---|
| `/etc/ghostnode/` | `setup.conf` (Einstellungen), `secrets.env` (Schlüssel, nur root), `bot.env`, `hr.env`, `web.env`, `mumble-auth.env` (Voice-Authenticator, nur root), `turn-fuer-plesk.json`, `voice-fuer-plesk.json` |
| `/opt/ghostnode-mumble-auth`, `/var/lib/ghostnode-mumble-auth` | Voice-Authenticator (Code, schreibgeschützt) und sein Zustand |
| `/opt/ghostnode/hyperate-relay`, `/opt/ghostnode/discord-bot` | Weiterleitung und Bot |
| `/var/www/ghostnode` | nur Rolle `alles`: Webseite (Git-Checkout); `data/` = Datenbank-Zugang, Schlüssel, Uploads, nie öffentlich |
| `/etc/ghostnode/zugaenge.txt` | erzeugte Zugänge (Datenbank, Poster-FTPS, Mumble-SuperUser), nur root (0600); `/root/ghostnode-zugaenge.txt` ist nur noch ein Verweis darauf. Passwörter erscheinen nie auf dem Bildschirm oder in Cron-/Update-Protokollen – dort steht nur dieser Pfad |
| `/etc/ghostnode/tune.conf` | eigene Werte für die Feinabstimmung (PHP-FPM, MariaDB) |
| `/var/backups/ghostnode` | tägliche Backups (Datenbank, `data/`, Bot-Daten, Mumble, Einstellungen) |

Logs: `journalctl -u ghostnode-bot -f`, `journalctl -u ghostnode-hr -f`, `journalctl -u ghostnode-mumble-auth -f`, `/var/log/nginx/`, `/var/log/apache2/ghostnode-error.log`.

## Umzug von Plesk auf den Root-Server (alles)

Auf dem neuen Server laufen danach Webseite, MySQL/MariaDB, HypeRate, Bot, TURN und Mumble. nginx steht als Reverse Proxy vorne und übernimmt HTTPS.

**1. In Plesk zwei Dateien holen**
- Datenbank: Websites & Domains → Datenbanken → deine Datenbank → **Exportieren** (Dump, ergibt eine `.zip`)
- Dateien: Dateien → `httpdocs` → `data` und `uploads` anhaken → **Zu Archiv hinzufügen** (zip) → herunterladen

Beide Dateien per SFTP/WinSCP nach `/root/` auf den neuen Server laden.

**2. Auf dem neuen Server (als root)**
```bash
curl -fsSL https://raw.githubusercontent.com/ghostnode-labs/ghostenode/main/server/install.sh | bash -s -- migrate --db=/root/DATENBANK.zip --files=/root/DATEIEN.zip
```
Das Script richtet die Webseite ein (Rolle `alles`), sichert den bisherigen Stand und spielt die Datenbank ein. Dabei werden `DEFINER`-Angaben von Plesk entfernt und das Tabellen-Präfix wird übernommen. Danach übernimmt es `data/` mit den Schlüsseln, JSON-Daten und Bildern sowie `uploads/`. Schlägt der Import fehl, wird der vorherige Stand automatisch zurückgespielt.

Statt der Export-Datei geht auch die direkte Verbindung zur Plesk-MySQL. Dafür muss in Plesk beim Datenbank-Benutzer der Fernzugriff erlaubt sein:
```bash
bash /root/ghostenode/server/ghostnode-root.sh migrate --from=PLESK-HOST --src-db=NAME --src-user=BENUTZER --files=/root/DATEIEN.zip
```

**3. Umschalten**
1. Testen: in der `hosts`-Datei deines PCs `<Server-IP> <domain> www.<domain>` eintragen und die Seite öffnen.
2. DNS: A-Einträge für `<domain>`, `www`, `hr`, `discord`, `turn`, `voice` auf die neue IP setzen; CNAMEs auf Plesk löschen.
3. `bash /root/ghostenode/server/ghostnode-root.sh certs` holt die Zertifikate.
4. Plesk erst abschalten, wenn alles läuft. Die Sicherung vom Stand vor dem Umzug liegt unter `/var/backups/ghostnode/vor-umzug-…`.

## Getestet

Getestet auf Ubuntu 24.04 mit Testdomain, ohne Let's Encrypt:

- **Rolle `alles`, ohne Pterodactyl:**
  - alle Seiten und die gesperrten Ordner (`data/`, `inc/`, `.git/`, `tools/`, `server/`)
  - API mit Schlüssel-Kopfzeile, MariaDB, Aufgabenplaner
  - Weiterleitung und Bot über den Proxy
  - TURN-Anmeldung mit den Zugangsdaten der Webseite (private Netze gesperrt)
  - Poster-FTPS: ohne TLS abgelehnt, nur der Eingangsordner sichtbar
  - Mail-Konfiguration, TLS für TURN/FTPS, Backup, Update
- **Mit Pterodactyl (nachgestellt):**
  - Panel-nginx auf 80/443, Wings-Ports, Apache dahinter auf 127.0.0.1
- **Umzug von Plesk (`migrate`):** von Rolle `dienste` auf `alles`
  - MySQL-Export als `.zip` mit Plesk-`DEFINER` und Präfix `gn_`
  - 83 Tabellen inklusive View übernommen
  - Schlüssel, `data/` und `uploads/` übernommen
  - Webseite über nginx → 200
  - bei absichtlich kaputtem Export: Stand vorher automatisch wiederhergestellt

- **Voice-Authenticator (29.11.2026)** auf Ubuntu 24.04 mit einem Wegwerf-mumble-server **1.5.517** (nur 127.0.0.1, Test-Schlüssel, gefälschte Webseite, keine echten Konten), Client = `backend/mumble.js` aus VRC Nexus:
  - Ice-Einstellungen des Scripts auf der echten 1.5-ini; ohne Ice-Geheimnis → `InvalidSecretException`
  - Slice `MumbleServer` aus `/etc/mumble/MumbleServer.ice` (Ausweg `Meta.getSlice` ebenfalls geprüft)
  - Anmeldung mit Token → Mumble-ID 1 000 042, Name und Gruppen; dasselbe Token noch einmal → abgelehnt; Gast (auch mit dem Serverpasswort) → abgelehnt; Webseite aus → abgelehnt; SuperUser → geht (auch ohne Webseite)
  - angenommene Konten werden nicht nach dem (unbekannten) Serverpasswort gefragt
  - ACL: Club-Kanal nur für den Club, 18+-Kanal mit `gn_v18` betretbar, Admin ohne `gn_v18` abgewiesen (`!gn_v18` wirkt), Wurzel-ACL neu gesetzt → Gruppen der verbundenen Personen bleiben
  - normales Mumble: Mitglied nach < 1 s getrennt, Admin bleibt; mumble-server neu gestartet → Authenticator von selbst wieder angemeldet
  - zweiter Abgleich ohne Änderung schreibt nichts

Nicht getestet:

- das Holen echter Let's-Encrypt-Zertifikate (braucht öffentliche DNS-Einträge)
- der Voice-Authenticator unter systemd (Sandbox-Optionen) und mit Debian 12 (mumble-server 1.3, Modul `Murmur`)
- echter Mailversand
