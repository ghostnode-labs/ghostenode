# GhostNode auf dem eigenen Root-Server

`ghostnode-root.sh` richtet einen Server (Debian 12, Ubuntu 22.04 oder 24.04) für GhostNode und VRC Nexus ein, hält ihn aktuell und prüft ihn.
Er verträgt sich mit **Pterodactyl** (Panel + Wings) auf demselben Server.

## Rollen

| Rolle | Was hier läuft | Was woanders bleibt |
|---|---|---|
| `alles` (Standard) | alles von GitHub: Webseite (`ghostenode`, Apache + PHP-FPM), MariaDB, Discord-Bot (`node_discord`), HypeRate-Weiterleitung (`vrc_nexus`), TURN, Mumble, Poster-FTPS, Mail, Aufgabenplaner, Firewall, Backup | – |
| `dienste` | nur Bot, HypeRate, TURN, Mumble, Firewall, Backup | Webseite, MySQL, FTP, Mail bleiben z. B. auf Plesk |
| `wings` | reiner Gameserver-Knoten: nur Docker + Wings, Firewall, Zertifikat, Backup der Konfiguration – **kein** `setup.conf`, keine Webseite/Datenbank/Mail (siehe „Zweiter Knoten (nur Wings)“) | Webseite und Panel (Pelican) laufen auf dem ersten Server |

Die Rolle fragt das Script beim `install` ab. Sie steht danach in `/etc/ghostnode/setup.conf`.

## Bausteine

| Teil | Was läuft | Adresse |
|---|---|---|
| `hr` | HypeRate-Weiterleitung (Node.js, ohne Pakete) | `https://hr.<domain>` |
| `bot` | GhostNode-Discord-Bot mit Web-Dashboard | `https://discord.<domain>` |
| `turn` | TURN/STUN (coturn) für Anrufe im Nexus-Chat. Die Zugangsdaten erzeugt die Webseite je Konto. | `turn.<domain>:3478 / 5349` |
| `voice` | Mumble-Sprachserver + Voice-Authenticator (Anmeldung nur mit GhostID, siehe „Sprachräume“) | `voice.<domain>:64738` |
| `tls` | Let's-Encrypt-Zertifikat für alle Namen mit automatischer Verlängerung (gilt auch für coturn, Mumble und FTPS) | – |
| `fw` | Firewall (ufw), fail2ban, automatische Sicherheitsupdates | – |
| `web`, `db`, `ftp`, `mail`, `cron` | nur Rolle `alles`: Webseite, MariaDB, Poster-FTPS, Mailversand, Aufgabenplaner alle 5 min | `https://<domain>` |
| `wings` (Rolle) | zweiter Server nur als Gameserver-Knoten – `ghostnode install --rolle=wings` (siehe „Zweiter Knoten (nur Wings)“) | `https://node2.<domain>:8080` (Wings-API) |
| `social` (optional) | Mastodon über Docker Compose – nur mit `ghostnode mastodon install` bzw. `install --rolle=social` (siehe „Mastodon“) | `https://social.<domain>` |

Das Server-Backup läuft täglich um 03:17 und wird 14 Tage aufbewahrt (oder lokal nur das neueste, siehe „Archive nur in der Cloud“) (`/var/backups/ghostnode`; ändern: `ghostnode backup einstellen --tage=N --zeit=HH:MM` oder Zentrale → 💾 Backup). Es enthält auch eine SQLite-Kopie der Webseiten-Datenbank (siehe „SQLite-Kopie im Backup“). Optional zusätzlich verschlüsselt in eine Cloud: siehe „Cloud-Kopie der Backups“. Das Backup läuft gedrosselt (niedrige Priorität, höchstens 80 MB/s Schreiben; ausgenommen ist, was andere Container selbst schreiben, z. B. Mailcow), damit die Dienste nebenher normal antworten; einmalig anders: `GN_BACKUP_MBS=200 ghostnode backup` (0 = ohne Grenze).

**Nicht im Backup: versiegelte Originale zu Meldungen.** Der private Schlüssel `/etc/ghostnode/beweis.key` (nur root) und die versiegelten Dateien
`beweis-*.sealed` gehören bewusst nicht ins Archiv. Den Schlüssel einmal getrennt und offline sichern (z. B. zusammen mit dem age-Schlüssel);
ohne ihn lässt sich eine versiegelte Datei nicht mehr öffnen. Solange eine Behörde verständigt ist, die versiegelten Dateien und
`/var/lib/ghostnode-beweise/` bei Bedarf ebenfalls getrennt sichern. Gemeldete Inhalte, die noch nicht versiegelt sind, können bis zum Ablauf der
Backups darin stehen.

## Vorher: DNS

Lege A-Einträge auf die IP des Servers an: `hr.<domain>`, `discord.<domain>`, `turn.<domain>`, `voice.<domain>`.
Bei Rolle `alles` kommen `<domain>` und `www.<domain>` dazu.
Bei Rolle `dienste` zeigen `<domain>`/`www` weiter auf Plesk.
Stehen die Einträge noch nicht, läuft trotzdem alles. Die Zertifikate holst du später mit `… certs`.
Für den öffentlichen Mailserver (optional, `ghostnode mail an`) zeigt `ghostnode mail dns` die nötigen Einträge (MX, `mail.<domain>`, SPF, DKIM, DMARC).
Für die Mail-Programme (optional, `ghostnode mail programme an`) kommen freiwillig `autoconfig.<domain>` und `autodiscover.<domain>` dazu (automatische Einrichtung in Thunderbird/Outlook).
Für 📤 GhostDrop (Bilder teilen, siehe unten) kommt `up.<domain>` dazu – ohne den Eintrag bleibt der Upload aus.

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

## Updates: Dienste und Server getrennt (`ghostnode update …`)

Besitzerin, 2026-12-18 (#86): „nur Dienste, keine Server-Sachen“ – Dienste und Systempakete lassen sich getrennt aktualisieren.

| Befehl | Was passiert |
|---|---|
| `ghostnode update` | wie bisher: alles (Installer, Webseite, Bot, alle eingerichteten Dienste, Firewall, Prüfung) |
| `ghostnode update dienste` | jeder eingerichtete Dienst wie bei `ghostnode <dienst> update` (auch Pixelfed, GhostChat, Darkroom auf den gepinnten Stand), aber **ohne apt update/upgrade** |
| `ghostnode update <dienst>` | genau **ein** Dienst, ohne Systempakete. Es läuft dieselbe Funktion wie bei `ghostnode <dienst> update` (also auf den im Script gepinnten Stand, mit Backup, Sicherungspunkt, Prüfungen und Rücknahme des Moduls) |
| `ghostnode update server` | **nur Systempakete**: `apt update` + `apt upgrade` (unbeaufsichtigt, vorhandene Konfigurationen bleiben), Hinweis, wenn `/var/run/reboot-required` einen Neustart verlangt – keine Dienste, kein Git |

**Dienste:** `webseite`, `bot`, `lavalink` (Musik; gehört zu `bot` – beide rufen dasselbe auf), `nexus-live`, `hyperate`, `mumble`, `pma`, `mastodon`, `pixelfed`, `darkroom`, `matrix`, `nextcloud`, `cryptpad`, `mailcow`, `pelican`, `wings`, `nitter`, `socialapi`, `mcp`, `instagram`, `fdroid`, `sylvan`, `dns`, `zweitdomain`, `webmail`, `postfach`, `freigabe`, `upload`, `videocheck`, `gamehub`, `push`, `sky`, `labels`, `code`, `translate`, `tts`.
Groß/Klein ist egal, Ghost-Namen gehen auch: GhostSocials = `mastodon`, GhostPictures = `pixelfed`, GhostStrip = `darkroom`, GhostChat = `matrix`, GhostCloud = `nextcloud`, GhostPad = `cryptpad`, GhostMail = `mailcow`, GhostServers = `pelican`, GhostVoice = `mumble`, GhostX = `nitter`, GhostBot = `bot`, GhostSky = `sky`, GhostLabels = `labels`, GhostDrop = `upload`, GhostGames = `gamehub`, GhostPush = `push`, GhostCode = `code`, GhostTranslate = `translate`, GhostTTS = `tts`; dazu kurze Namen (`social`, `chat`, `cloud`, `docs`, `mail`, `panel`, `voice`, `live`, `hr` …). Tab-Vervollständigung kennt alle. Ein unbekannter Name bricht mit der Liste ab; ein **nicht eingerichteter** (oder abgeschalteter) Dienst gibt nur einen Hinweis aus und tut nichts (Rückgabe 0).

**Grenzen:** Bei `update dienste` und `update <dienst>` überspringt das Script jeden `apt-get update/upgrade/autoremove` (mit Hinweis); `apt-get install` läuft nur für Pakete, die noch **fehlen** (ein Dienst braucht sie), nie für bereits installierte. Der Installer selbst (dieses Script mit den festen Versionen) wird auch bei einem einzelnen Dienst aktuell gehalten, sonst gäbe es alte Versionsstände. Nur das nackte `ghostnode update` ändert bei `pixelfed`, `matrix` und `darkroom` wie bisher nur Einstellungen und Dienste (Pflege); `update <dienst>` und `update dienste` wechseln auch dort den Stand. Auf einem reinen Wings-Knoten gelten `update`, `update wings`, `update dienste` und `update server`. Sicherheit: die Namen sind eine feste Erlaubt-Liste (keine freie Eingabe, nie an eine Shell).

**Zentrale → 🖥 Server:** neben „Alles aktualisieren“ gibt es „⬆ Nur Dienste (ohne Systempakete)“ und – aufklappbar – je Dienst einen Knopf; „System-Updates einspielen“ entspricht `update server`. Die Aufträge (`update_dienste`, `update_dienst <name>`) gehen wie jeder ändernde Auftrag nur mit RootAdmin, Server-Code oder Geräte-Freigabe; der Agent kennt die gleiche Namensliste (`UPD_DIENSTE`), ein Test vergleicht Script, Agent und Webseite. Für den Claude-Konnektor sind sie nicht freigegeben.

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
bash /root/ghostenode/server/ghostnode-root.sh login 2fa-hebel-zuruecksetzen   # 🔐 2FA-Hebel der Besitzerin zurück (Passkey verloren)
```

**🔐 2FA-Hebel (Zentrale → Rollen & Rechte, nur die Besitzerin):** Stufe je Rolle `passkey` (Admin-Zentrale nur mit Passkey/Schlüssel mit PIN oder
Biometrie, z. B. Windows Hello) · `login` · `heikel` · `aus`, Rechte-Liste „immer 2FA“, Schalter „Anmeldung ohne 2FA“ und „nur Passkey“ für ihr
eigenes Konto. Senken nur mit Geräte-Freigabe (sobald ein Freigabe-Gerät eingetragen ist). Fester Boden (18+ manuell, Darkroom, phpMyAdmin, RootAdmin,
Admin-Geräte, Backups, Dienste, der Hebel selbst) verlangt immer frisch Passwort + 2FA (Stufe `passkey`: Passwort + Passkey). Passkey verloren:
`login 2fa-hebel-zuruecksetzen` schaltet „nur Passkey“ und „Anmeldung ohne 2FA“ der Besitzerin aus und setzt ihre Rollen von `passkey` auf `login`
(2FA bleibt Pflicht) – nur als root, protokolliert, nie über die Webseite.

## Server-Dashboard im Admin-Panel

Unter Admin → **🖥 Server** (Recht „System“) siehst du:
- CPU, RAM und Festplatte (jedes Dateisystem einzeln: System, Webseite, Datenbank, Backups …) – ab 80 % Belegung erscheint oben eine Warnung, ab 95 % rot
- alle Dienste mit Knopf zum Neustarten
- geplante Aufgaben, Backups, Zertifikat, Versionen, offene Paket-Updates und das Protokoll

Mit den Knöpfen startest du Backup, Update von GitHub, Prüfung, Zertifikate und den Wächter.

Dafür schreibt ein Root-Agent (`/usr/local/sbin/ghostnode-agent`, jede Minute) den Status nach `/var/lib/ghostnode/status.json`. Er führt nur fest erlaubte Aufträge aus, die die Webseite in `/var/lib/ghostnode/requests/` ablegt. Die Webseite selbst bekommt keine Root-Rechte. Jeder Auftrag erscheint im Protokoll.

## Freigabe-Anfragen (🔐 Admin-App bestätigt, der Server prüft selbst)

**Wozu:** Normale Admins (Recht „System“, kein RootAdmin) brauchen für Server-Aufträge den Server-Code (`ghostnode agent-2fa`). Stattdessen können sie in der Zentrale **„🔐 Freigabe anfragen“** – ein RootAdmin bestätigt auf seinem gekoppelten Handy oder seiner Uhr (GhostNode Admin, „Freigaben“). Und: Der Agent vertraut bisher dem Feld „von“ der Webseite. Eine übernommene Webseite könnte so Aufträge „als RootAdmin“ abgeben. Mit Freigabe-Geräten nimmt der Agent **RootAdmin-Aufträge** (Zugänge/SSH, RootAdmin ernennen/entfernen, Ports öffnen, Cloud-Zugänge anlegen/löschen, kürzere Backup-Aufbewahrung, DNS ändern) **nur noch mit einer Bestätigung auf einem eingetragenen Gerät** an – auch von RootAdmins. Normale Aufträge (Neustarts, Backups, Prüfung, Update …) bleiben für RootAdmin frei. Panik/18+ sind nicht betroffen.

**Vertrauenskette:**
1. Die App erzeugt ihren Schlüssel im Android Keystore (ECDSA P-256, verlässt das Gerät nie) und meldet beim Koppeln nur den öffentlichen Teil (📱 Admin-Geräte).
2. **root** trägt das Gerät auf dem Server ein: `ghostnode freigabe geraet add <fingerabdruck>`. Der Fingerabdruck (SHA-256 des öffentlichen Schlüssels, in Vierergruppen) steht in der Zentrale → 🖥 Server → 🔐 Freigaben **und in der App** (Handy: Einstellungen, Uhr: Gerät). Das Root-Script holt den öffentlichen Schlüssel von der Webseite, rechnet den SHA-256 **selbst** nach (passt er nicht: nichts eingetragen), prüft P-256, RootAdmin und Zustand „aktiv“ und fragt am Terminal nach („stimmt der Fingerabdruck mit der App überein?“). Abgelegt wird nur der öffentliche Schlüssel: `/etc/ghostnode/approvers/<fingerabdruck>.pem` (Ordner 0700, Dateien 0600, root). **Nur im Terminal** – dafür gibt es keinen Agent-Auftrag, die Webseite kann dort nie etwas eintragen.
3. Anfrage: in der Zentrale (normaler Admin: „🔐 Freigabe anfragen“; RootAdmin bei RootAdmin-Aufträgen automatisch: „Bestätige in der Admin-App“). Gültig 10 Minuten, Stand live in der Karte 🔐 Freigaben.
4. Bestätigen: die App zeigt „@admin will: <Auftrag> (<Argument>)“, Alter, ✅ Freigeben / ❌ Ablehnen (mit Geräte-Sperre/PIN). Das Gerät signiert
   `gn-approve-v1\n<Anfrage-ID>\n<Auftrags-ID>\n<Auftrag>\n<Argument>\n<Antragsteller>\n<gültig bis>`.
   Die Webseite prüft die Signatur vorab und legt den Auftrag mit Freigabe (Fingerabdruck, Signatur, gültig bis) ab.
5. **Der Agent prüft selbst:** baut den Text aus der Auftragsdatei nach (Auftrag, Argument, „von“, Auftrags-ID), sucht den Schlüssel in `/etc/ghostnode/approvers` (Rechte geprüft; Dateiname muss zum SHA-256 des Schlüssels passen) und prüft mit `openssl dgst -sha256 -verify` (Text über stdin, Signatur in einer Datei 0600 – nie auf der Kommandozeile). Jede Freigabe gilt **einmal** (`/etc/ghostnode/.freigabe-used`, 0600) und nur bis „gültig bis“ (+ 2 Minuten, weil der Agent jede Minute läuft). Ergebnis und Grund stehen in den Aufträgen, im Agent-Protokoll und im Protokoll der Webseite.

**Regeln im Agent:** normaler Admin + gültige Freigabe → ohne Server-Code; RootAdmin-Aufträge auch mit Freigabe **nie**. RootAdmin + RootAdmin-Auftrag → nur mit gültiger Freigabe, sobald mindestens ein Gerät eingetragen ist (Liste mit falschen Rechten → abgelehnt). Ohne eingetragene Geräte gilt alles wie vorher (die Zentrale zeigt dann eine Empfehlung).

```bash
ghostnode freigabe                      # Stand: Anzahl, Rechte des Ordners, Liste
ghostnode freigabe geraete              # eingetragene Geräte (Fingerabdruck + Bezeichnung)
ghostnode freigabe geraet add <fp>      # eintragen (Fingerabdruck mit der App vergleichen!), ohne Terminal nur mit --yes
ghostnode freigabe geraet entfernen <fp>   # austragen (mind. die ersten 12 Zeichen); das letzte nur mit Rückfrage/--yes
```

**Einrichten (Besitzerin):** 1. Handy/Uhr koppeln (📱 Admin-Geräte, Freigabe „approve“ ist Vorgabe – ältere Geräte ohne „approve“ neu ausstellen). 2. Fingerabdruck in der App ansehen. 3. Als root: `ghostnode freigabe geraet add <fingerabdruck>` und vergleichen. 4. Testen: als normaler Admin „🔐 Freigabe anfragen“ bei „🩺 Prüfung“, in der App freigeben, Ergebnis unter „Aufträge“; als RootAdmin z. B. einen SSH-Schlüssel entfernen → „Bestätige in der Admin-App“.

**Grenzen:** Normale Aufträge von RootAdmins prüft der Agent weiter nur über die RootAdmin-Liste (die Webseite meldet „von“). Wer root auf dem Server hat, kann die Liste ändern – das ist gewollt. Geht ein Gerät verloren: in der Zentrale sperren **und** `ghostnode freigabe geraet entfernen <fp>`.

## Update-Freigabe per Passkey (⬆️ zweiter Weg neben signierten Tags)

**Wozu:** Der Server installiert Code nur, wenn die Besitzerin ihn freigegeben hat. Erster Weg (unverändert): ein mit ihrem SSH-Schlüssel **signierter Commit oder Tag vom PC** (`update-signers`, siehe `server/SECURITY.md`). Zweiter Weg ohne PC: einen bestimmten Commit anfragen und ihn auf der eigenen Freigabe-Seite **`https://freigabe.<DOMAIN>`** mit einem eigenen **Update-Passkey** freigeben. Ein Schlüssel bei GitHub o. Ä. wird dafür bewusst nicht benutzt.

**Warum eine eigene Seite:** Eine übernommene Webseite darf keine Freigabe erschleichen können. Deshalb:
- `freigabe.<DOMAIN>` liefert nginx **nur als statische Dateien von root** aus (`/var/www/ghostnode-freigabe`, Quelle `server/freigabe-web/`; kein PHP, kein Proxy, eigene CSP mit `frame-ancestors 'none'`, kein Inline-Skript).
- Der Update-Passkey hat die rpId **`freigabe.<DOMAIN>`**. Die Hauptseite kann ihn nie benutzen (WebAuthn: die rpId muss zur Herkunft gehören) – weder Anmeldung noch Zentrale noch irgendein anderes Formular. Anmelde-Passkeys der Webseite zählen nie.
- Was freigegeben wird, legt **der Root-Agent** als Datei auf die Seite: Commit, installierter Stand, Ablauf, Challenge und **alle** neuen Commits aus dem **git des Servers** (nicht nur erste Eltern; höchstens 200 – mehr lehnt der Agent ab), je Commit Autor, Committer, Merge-Markierung und „signiert (update-signers): ja/nein“ (gleiche Prüfung wie bei signierten Updates). Steuer- und Richtungszeichen (Bidi, Nullbreite) entfernt der Agent und markiert den Commit; ein unlesbarer Datensatz lehnt das Angebot ab. Ändern die Commits Code, den root ausführt oder baut (`server/`, beim Mastodon-Fork Dockerfiles/Compose), zeigt die Seite eine Warnung mit den Dateien. Beim Mastodon-Fork läuft aber der gesamte Code in Containern mit Datenbank- und Medienzugriff – dort ist die Markierung nur eine Faustregel, alle Änderungen prüfen. Tags zählen für „signiert“ nur mit sicherem Namen (nie mit „-“ am Anfang, geprüft als `refs/tags/NAME`, höchstens 5 je Commit); ein Angebot darf höchstens 60 s Prüfzeit kosten. Die Seite zeigt genau das (nur `textContent`). Der Agent baut höchstens 2 Angebote je Minute, weitere warten.
- Die Antwort des Passkeys nimmt die Webseite nur entgegen (`freigabe-ablage.php`, speichert einmal ab); **prüfen tut nur der Agent**: Herkunft genau `https://freigabe.<DOMAIN>`, Challenge aus seinem Angebot, rpIdHash von `freigabe.<DOMAIN>`, Flags UP + UV, Zähler streng steigend (`/etc/ghostnode/.update-passkey-counts`), Signatur über `authenticatorData ‖ SHA-256(clientDataJSON)` (ES256, EdDSA, RS256 – openssl), einmalig.

**Ablauf:**
1. Zentrale → 🖥 Server → **⬆️ Update freigeben**: je Teil (Webseite mit Installer; Mastodon-Fork, wenn die Quelle „ghostnode“ ist) installierter Commit, neuester auf dem **festen Zweig** (Webseite/Installer `main`, Mastodon `ghostnode` – nie der HEAD des Remotes) und die neuen Commits. **Update anfragen** (nur die Besitzerin, Passwort + 2FA) – oder Claude über „Server-Aktionen“ (`update_freigeben`, nur Anfrage). Auftrag `update_commit <teil> <40-Hex-Commit>`, nie gekürzt, nie während Not-Aus.
2. Der Agent prüft den Commit in seinem git (nach dem Abruf vorhanden, auf dem Zweig, Nachfolger des installierten Stands) und legt das Angebot auf die Freigabe-Seite (10 Minuten). Die Karte zeigt den Link **Zur Freigabe-Seite**.
3. Auf der Freigabe-Seite: Liste prüfen, **🔑 Mit Update-Passkey freigeben** (PIN/Fingerabdruck/Gesicht).
4. Der Agent prüft die Antwort selbst, schreibt einen **Einmal-Pin** (`/var/lib/ghostnode/update-pins/<webseite|installer|mastodon>`, 0600, höchstens 1 h) und startet `ghostnode update` bzw. `ghostnode mastodon forkupdate`. `gn_git_update` nimmt den Pin genau einmal (löscht ihn sofort), holt den festen Zweig und installiert den Commit nur auf dem Zweig und nur vorwärts. Fast-Forward, Backups, Rücknahme und beim Mastodon-Fork die Versionsregel gelten wie immer. Jedes Angebot gilt einmal – auch eine falsche Antwort verbraucht es.

**Not-Aus:** Der Agent fragt den Not-Aus der Webseite selbst ab (nur lesen, als Web-Benutzer, höchstens 10 s – hängt PHP, gilt der Stand als „nicht lesbar“, der Agent läuft weiter) und nimmt nie eine Freigabe an, solange er an ist oder nicht lesbar ist. Sieht er Not-Aus, setzt er die **Update-Sperre** `/etc/ghostnode/update-sperre` – die kann die Webseite nicht löschen, nur root: `ghostnode freigabe sperre aus`.

**Einrichten (einmalig, als root):**
1. DNS: `freigabe.<DOMAIN>` (A/AAAA) auf diesen Server, dann `ghostnode update` (richtet Seite, nginx-Block und Zertifikatsnamen ein; `ghostnode check` meldet fehlendes DNS).
2. `ghostnode freigabe passkey neu` – zeigt einen Link `https://freigabe.<DOMAIN>/#r=…` (15 Minuten, einmal; Strg+C verwirft ihn). Auf dem Gerät öffnen, **Update-Passkey erstellen**; die Seite zeigt den Fingerabdruck (SHA-256 des öffentlichen Schlüssels, im Browser berechnet) mit Positionen und den Anfang der Schlüssel-ID. Der Agent prüft die Antwort (Herkunft, Nonce, rpId, UP + UV, Schlüssel, RSA-Exponent) und rechnet den Fingerabdruck selbst nach. Das Terminal zeigt die Schlüssel-ID und fragt nach 10 Zeichen an zufälligen Stellen (z. B. 17–21 und 49–53), die du von der Seite abtippst – stimmen sie nicht, wird nichts eingetragen. Ein **synchronisierter Passkey** (Flag BE: liegt bei Apple/Google/Microsoft, US-Anbieter, CLOUD Act) wird auf Seite und Terminal deutlich gemeldet und nur nach Eintippen von „synchronisiert“ angenommen; empfohlen ist ein Gerät-Passkey oder ein Sicherheitsschlüssel (YubiKey, Windows Hello). Nur im Terminal, nie mit `--yes`.

```bash
ghostnode freigabe passkey neu            # Update-Passkey auf der Freigabe-Seite anlegen (Fingerabdruck vergleichen)
ghostnode freigabe passkey                # Liste
ghostnode freigabe passkey entfernen <fp> # austragen (mind. die ersten 12 Zeichen)
ghostnode freigabe sperre [status|an|aus] # Update-Sperre (setzt der Agent bei Not-Aus selbst)
```

**Grenzen (ehrlich):** Die Freigabe-Seite zeigt die Commit-Liste aus dem git des Servers – also das, was auf dem Zweig bei GitHub liegt. Wer dort schreiben kann, kann Commits ablegen; die Seite zeigt deren Betreffzeilen, nicht den ganzen Code. Vor der Freigabe die Liste prüfen; das signierte Tag vom PC (Code lokal angesehen) bleibt der stärkere Weg. Not-Aus sieht der Agent über die Webseite: wird er innerhalb derselben Minute wieder ausgeschaltet, kann der Agent ihn verpassen (dann hilft `ghostnode freigabe sperre an`). Wer root hat, kann alles ändern – gewollt.

## GhostDrop (📤 `up.<DOMAIN>`, Bilder teilen)

**Wozu:** eigener Bild-Host wie directupload.eu. Hochladen auf der Webseite (`upload.php`, nur angemeldet), ausgeliefert **nur** von `https://up.<DOMAIN>` – einer eigenen Herkunft ohne die Cookies der Webseite (das Sitzungs-Cookie `__Host-GHOSTNODE` gilt nur für die Hauptdomain).

**Was der Server macht (Block „gn-upload“, `server/module/62-upload.sh`):**
- Ordner `/var/lib/ghostnode-upload` (außerhalb des Web-Ordners; anderer Ort: `GN_UPLOAD_DIR` für Root-Script **und** PHP gleich setzen – so kann er später auf den Zusatzspeicher): `pub/` (root; darin schreibt die Webseite nur in `f/` Dateien, `t/` Vorschaubilder, `v/` Ansichtsseiten, `b/` Sperr-Marken, `g/` Lösch-Marken, je in Unterordnern nach den ersten zwei Zeichen der ID – diese fünf gehören dem Web-Benutzer), `q/` Quarantäne gesperrter Dateien (0700, nie ausgeliefert), `pub/assets/` Stil + Fehlerseiten (root, Quelle `server/upload-web/`), `upload.conf` (root; erst wenn DNS und Zertifikat passen – ohne die Datei nimmt die Webseite nichts an).
- nginx-Block `ghostnode-upload` (Art `upload` in `nginx_site`): **nur statische Dateien** – kein PHP, kein Proxy, `autoindex off`, `disable_symlinks on`, nur GET/HEAD, feste Adress-Muster (`/<id>.<png|jpg|webp|gif>`, `/t/<id>.<webp|png>`, `/v/<id>`, `/assets/…`), alles andere 404. Content-Type aus der Endung, die die Webseite aus dem geprüften Inhalt vergibt (`types {}` nur für diese Arten, `nosniff`). Bilder `inline` + `Cross-Origin-Resource-Policy: cross-origin` (Foren dürfen einbetten), Zwischenspeicher 5 Minuten, Fehlerseiten `no-store`. CSP für Dateien `default-src 'none'; … sandbox`, für Ansichtsseiten `default-src 'none'; img-src 'self'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'`. Sperr-Marke → **451**, Lösch-Marke → **410** (eigene Fehlerseiten). **Kein Zugriffsprotokoll** (Datenschutz), nur Fehler ab „crit“.
- **Sicherheit beim Einrichten:** root fasst unter dem Upload-Ordner nie einen symbolischen Link an und nur Einträge, deren Elternordner root gehört (`chown -h`, Prüfung mit `stat`). Alte Einrichtungen (bis 2026-12-09 gehörte `pub/` dem Web-Benutzer) stellt `ghostnode update` um; findet es dabei einen Link, bricht es mit einer Warnung ab (Link prüfen und entfernen, dann erneut `ghostnode update`).
- `install`/`update` richten alles ein, `certs` nimmt `up.<DOMAIN>` ins Zertifikat, `check` warnt bei fehlendem DNS und prüft „statisch erreichbar, kein PHP“.

**Einrichten:** DNS `up.<DOMAIN>` (A/AAAA) auf den Server, dann `ghostnode update` (holt höchstens einmal am Tag das Zertifikat nach, sonst `ghostnode certs`). Danach in der Zentrale → 📤 Upload Grenzen einstellen und der Moderation das Recht **`upload.moderate`** geben.

**Was die Webseite prüft (inc/modules/upload.php):** Art an den ersten Bytes + Dekodieren (nur PNG, JPEG, WebP, GIF – PDF bewusst nicht), SVG/HTML/alles andere abgelehnt, Kantenlänge/Pixelzahl vor dem Dekodieren (Dekompressionsbomben). Bilder werden mit GD **neu kodiert** (EXIF/GPS weg, JPEG-Ausrichtung angewendet); GIFs vollständig neu erzeugt (jedes Einzelbild mit eigenem LZW-Dekoder dekodiert und neu kodiert, Einzelbilder müssen im Bild liegen; Animation bleibt). Kontingent je Rolle, Tagesgrenze, Bremse je Konto und IP, Not-Aus/Wartung/Pause sperren neue Uploads. Melden ohne Anmeldung (Honigtopf + Zeitprüfung), ab N Meldungen automatisch gesperrt (IPv6 je /64; nach einer Freigabe nur noch angemeldete Meldende mit doppelter Schwelle; höchstens M automatische Sperren je Stunde). Gesperrte Dateien löscht nur die Moderation; nach Ablauf bleiben sie 30 Tage in der Quarantäne. Upload-IP nur als HMAC, nach 30 Tagen geleert. Aufgabe „📤 GhostDrop“ löscht Abgelaufenes (danach 410, nach 90 Tagen 404).

**Grenzen (ehrlich):** Die Dateien sind nicht im täglichen Server-Backup (sie laufen ab und können groß werden). Nur mit nginx vorne.

## Firewall: Ports freigeben (🧱, Webseite 9.8)

Admin → 🖥 Server → **🧱 Firewall** oder im Terminal:

```bash
ghostnode firewall status
ghostnode firewall auf 25565 tcp Minecraft Java            # Port freigeben (tcp|udp|beide), Rest = Kommentar
ghostnode firewall auf 2456-2458 udp Valheim --von=203.0.113.0/24   # Bereich (höchstens 1000 Ports), nur von einem Netz
ghostnode firewall zu 25565 tcp                            # schließen (nur eigene, manuelle Regeln)
ghostnode firewall pelican [an|aus]                        # Ports der Pelican-Server automatisch freigeben (Standard: an)
ghostnode firewall sync                                    # alles neu abgleichen (läuft auch bei install/update)
```

- **Regeln:** `/etc/ghostnode/firewall.rules` (0644 root), eine je Zeile: `PROTO PORT QUELLE HERKUNFT KOMMENTAR` (z. B. `both 2456-2458 any manual Valheim`, `both 27015 any pelican:2 Pelican: CS2`). Kommentar nur `A–Z a–z 0–9 äöüß . _ : ( ) -`, höchstens 60 Bytes.
- **Zwei Ebenen:** ufw (`ufw allow …` mit Kommentar `gn-fw:<schlüssel> …`) **und** die eigene iptables/ip6tables-Kette `GN-FW`. Spielserver in Docker (Pelican/Wings) laufen per DNAT an ufw vorbei; `ghostnode-docker-fw` springt deshalb aus `DOCKER-USER` vor dem DROP in `GN-FW` (ACCEPT über `--ctorigdstport`). Nach einem Neustart stellt `/usr/local/sbin/ghostnode-fw-docker` die Kette wieder her (aufgerufen von `ghostnode-docker-fw`).
- **Nur eigene Regeln:** Abgleich Soll ↔ Ist – fehlende kommen dazu, eigene nicht mehr gewollte gehen weg. Regeln ohne `gn-fw:`-Markierung (SSH, HTTP, Wings, von Hand angelegte) und die übrigen Ketten werden nie verändert; es wird nie geleert oder zurückgesetzt. Gibt es dieselbe Regel schon ohne Markierung, bleibt sie, wie sie ist (Hinweis in der Karte).
- **Geschützt** (lassen sich hierüber weder öffnen noch schließen): SSH-Port (aus `sshd -T`), 80, 443, 25, TURN (3478, 5349, 49160–49400), FTPS (21, 40000–40050), Wings-API/SFTP (Pelican/Pterodactyl), 64738 nur wenn der eigene mumble-server läuft. Pelican-Zuweisungen auf diesen Ports werden nicht angewendet (Warnung).
- **Pelican-Automatik:** liest nur lesend die Panel-Datenbank (`allocations` mit `server_id`, MariaDB über den root-Socket bzw. SQLite `-readonly`) und öffnet jeden zugewiesenen Port für TCP + UDP (Herkunft `pelican:<server-id>`, Kommentar `Pelican: <name>`); Ports gelöschter Server/Zuweisungen werden wieder geschlossen. Der Agent ruft jede Minute `ghostnode firewall tick` auf – angewendet wird nur, wenn sich die Zuweisungen geändert haben (Hash in `/var/lib/ghostnode/firewall-pelican.hash`). Ist die Datenbank nicht lesbar, bleiben die Pelican-Ports, wie sie sind. Schalter: `/etc/ghostnode/firewall.conf` (`FW_PELICAN='0'|'1'`).
- **Admin-Panel:** Aufträge `fw_open`, `fw_close`, `fw_pelican` (nur RootAdmins, mit Server-Code/Passwort + 2FA wie alle verändernden Aufträge, alles im Audit-Protokoll). Die Argumente prüfen Webseite, Agent (Python, feste Muster) und Root-Script (bash) jeweils selbst; der Agent ruft das Script ohne Shell auf. Vorlagen (Minecraft, Valheim, Palworld, Satisfactory, TeamSpeak, ARK …) füllen nur das Formular.
- **Stand:** `/var/lib/ghostnode/firewall.json` (0640) → `status.json` → Karte.

## Login-IP (🔐 `ghostnode loginip`)

Eine **zusätzliche** IPv4-Adresse des Servers nur für die GhostID-Anmeldung. Die VRC-Nexus-App öffnet bei einem DNS-Ausfall ihr
Anmeldefenster über diese IP (TLS-Name/Host = Hauptdomain, Zertifikat wird geprüft); alle anderen App-Verbindungen nutzen die Haupt-IP.
Vorgabe **aus** – ohne `an` passiert nichts.

```bash
ghostnode loginip                    # status: IP, Schnittstelle, nginx-Block, ufw-Reihenfolge, Docker-Regel + Selbsttest (curl --resolve)
ghostnode loginip an 45.81.234.104 --vorbereiten   # nur Firewall (ufw + Docker) – VOR dem netplan-Schritt, dann ist die IP sofort abgeschirmt
ghostnode loginip an 45.81.234.104   # einschalten (IP wird streng geprüft), danach hält „ghostnode update“ alles aktuell
ghostnode loginip aus                # nginx-Blöcke, ufw- und Docker-Regeln entfernen – die Adresse liefert danach ALLES aus (aus netplan nehmen!)
```

- **Reihenfolge:** erst `an IP --vorbereiten` (Firewall), dann netplan, dann `an IP` (nginx + Selbsttest). Liegt die IP schon auf der
  Schnittstelle, reicht `an IP`. `an` endet mit Fehler, solange ufw aus ist (die IP wäre nicht abgeschirmt).
- **Nie die Haupt-IP:** wird die Login-IP später zur Absender-Adresse der Standard-Route, entfernt `update` nginx-Block, ufw- und
  Docker-Regeln (sonst wäre der Server gesperrt bzw. nur die Anmeldung erreichbar), warnt laut; `status` zeigt ✖.
- **Von außen prüfen:** der lokale Selbsttest läuft an ufw vorbei – `nc -vz <IP> 22` und Port 25 müssen von außen scheitern.
- **Vorher auf dem Server:** die IP muss auf einer Schnittstelle liegen (`ip -o -4 addr`). Bei MC-HOST24 im Kundenbereich prüfen, dass die
  IP dem Server zugewiesen ist, dann in `/etc/netplan/*.yaml` (vorher sichern) bei der Schnittstelle unter `addresses:` zusätzlich
  `- <IP>/32` eintragen und `netplan try`. Haupt-IP und Gateway bleiben unverändert (Absender für Mail/RDNS). Das Script ändert netplan nie.
  Abgelehnt werden: keine öffentliche IPv4 in Normalform, die Haupt-IP (Absender der Standard-Route), eine Adresse ohne Schnittstelle.
- **nginx:** `/etc/nginx/sites-available/ghostnode-loginip.conf` mit `listen <IP>:443 ssl` / `listen <IP>:80`. nginx wählt zuerst nach
  Adresse:Port – für Verbindungen an diese IP gelten nur diese Blöcke, die übrigen (`listen 443`) nicht. Je IP:Port ein `default_server`:
  andere Namen (social, cloud, panel, mail …) → TLS-Handshake abgelehnt (`ssl_reject_handshake`, ab nginx 1.19.4; älter: 444), falscher
  Host-Kopf bei passendem TLS-Namen → 444; Port 80 → nur ACME und 301 auf https. Gleiches Zertifikat wie die Hauptdomain. Weitergegeben an
  Apache (wie der Haupt-Block, mit `X-GN-Login-IP: 1`) werden nur:
  - `/.well-known/openid-configuration` (GET), `/oauth/(authorize|token|userinfo|revoke|jwks)`, `/oauth.php` (GET/POST)
  - `/admin.php` nur mit `next=oauth.php?…` (Anmeldung + weitere Faktoren für eine App; admin.php zeigt dort nie die Zentrale,
    keine Registrierung/Einladung/Einrichtung – maßgeblich ist `auth_login_ip_gate()` in `inc/core/auth.php`, nginx prüft nur grob vorab:
    keine %-kodierten Feld-Namen, `next` nur einmal; ohne Rücksprung kurze Seite „Fenster schließen“). Abbrechen beim zweiten Faktor und
    „zu viele Codes“ behalten auf der Login-IP den Rücksprung (`auth_login_ip_url()`).
  - `/webauthn.php?a=login_options|login_finish` (genau diese Anfrage, nur POST; webauthn.php prüft auf der Login-IP selbst noch einmal), `/session.php?a=check|extend`,
    `/uebersetzen.php?js=1` (Übersetzungen der Seite)
  - `/assets/(css|js|img)/…` (nur Stil-, Skript-, Bild- und Schrift-Endungen, nie `.php` im Pfad; Fehler von Apache → eigene 404)
  - alles andere: 404 (auch `..`, kodierte Punkte/Schrägstriche im Pfad), andere Methoden 403. `nginx -t` + Rückbau, idempotent.
- **ufw:** ganz oben, vor allen allgemeinen Freigaben (ufw nimmt die erste passende Regel): `allow 80/tcp` und `allow 443/tcp` an die IP,
  dann `deny` für alles andere an die IP (Kommentare `gn-loginip-…`). Damit sind SSH, Mail, Mumble, TURN, FTPS, DNS, Wings … über diese IP
  gesperrt – **SSH weiter über die Haupt-IP**. `update` prüft die Reihenfolge (`ufw status numbered`) und stellt sie ohne Lücke wieder
  her (erst vorübergehende Sperre tcp/udp an die IP ganz oben, dann alte Regeln weg, neue darüber, Sperre weg). Gelöscht wird immer über
  die Regel selbst (wie `ufw show added` sie schreibt), nie über eine Nummer.
- **Docker:** veröffentlichte Container-Ports (z. B. Mailcow 25/465/587/993/995/4190) laufen per DNAT an ufw vorbei. Deshalb steht in
  `DOCKER-USER` ganz oben `-m conntrack --ctorigdst <IP> -j DROP` (`/usr/local/sbin/ghostnode-loginip-fw`, auch von `ghostnode-docker-fw`
  nach jedem Neuaufbau der Kette aufgerufen – einmal `ghostnode update --only=fw`, damit ein älteres `ghostnode-docker-fw` das kennt).
- **Einstellung:** `/etc/ghostnode/loginip.conf` (`LIP_IP='…'`, kein Geheimnis; wird nie ausgeführt).
- Tests: `tools/tests/loginip_root_test.sh` (mit `server_root_test.sh`; echter Wegwerf-nginx mit zwei Adressen), `tools/tests/loginip_test.php`.

## GhostVPN (🛡 `ghostnode vpn`, WireGuard)

Eigenes VPN auf diesem Server (Besitzerin 2026-12-18, #89): **WireGuard** aus den Paketquellen von Debian/Ubuntu (`wireguard-tools`, Kernel-Modul), keine fremden Panels.
Wer RootAdmin- oder SuperAdmin-Rechte braucht, verbindet sein eigenes Gerät; ohne VPN ist man – sobald die Besitzerin „Pflicht“ einschaltet – nur normaler Admin.

```bash
ghostnode vpn install [--port=51820] [--dns=9.9.9.9] [--endpoint=<domain>]   # einmal: Schlüssel, gn0, ufw (UDP-Port), Abgleich-Einheiten
ghostnode vpn peer add handy-anna --konto=anna --profil=split    # je Gerät: Konto (Besitzerin/RootAdmin/SuperAdmin mit 2FA), QR-Code im Terminal
ghostnode vpn peer add pc-anna --konto=anna --profil=voll        # voll = gesamter Verkehr über den Server (NAT)
ghostnode vpn peer list | peer qr NAME | peer remove NAME        # Liste · QR noch einmal (nur Terminal) · Gerät sofort trennen
ghostnode vpn status                                             # Schnittstelle, Port, ufw, Geräte, Stand der Webseite (Modus, Wand, Notfallcode)
ghostnode vpn schutz [status|aus|hinweis|pflicht]                # Wand-Schalter (root genügt; Audit + Mail an die Besitzerin)
ghostnode vpn wand aus [--stunden=N] | wand an                   # Notweg: Wand vorübergehend aus (Standard: Notfall-Dauer, 24 h) / sofort wieder an
ghostnode vpn notfallcode                                        # Einmal-Notfallcode für „🛡 VPN-Wand ausschalten (3FA)“ – nur im Terminal sichtbar
ghostnode vpn remove --ja                                        # abschalten (Schlüssel bleiben in /etc/ghostnode/vpn als Sicherung)
```

- **Netz (fest):** Schnittstelle `gn0`, IPv4 `10.77.0.0/24` (Server `.1`, Profil „split“ `.2–.127`, „voll“ `.128–.254`), IPv6 `fd47:6e76:706e::/64`
  (Server `::1`, Gerät `::<letztes Oktett hexadezimal>`). Port UDP 51820 (einstellbar), ufw-Regel mit Kommentar `gn-vpn WireGuard`.
- **Profile:** `split` = nur das GhostNode-Netz und die öffentliche Adresse dieses Servers (Zentrale über das VPN, alles andere wie gewohnt);
  `voll` = gesamter Verkehr (Weiterleitung + NAT nur für `.128/25` bzw. `::80/121`, `/usr/local/sbin/ghostnode-vpn-fw`; split-Geräte werden nie
  weitergeleitet). Für IPv6-Weiterleitung setzt das Script `accept_ra = 2` auf der äußeren Schnittstelle (`/etc/sysctl.d/90-ghostnode-vpn.conf`).
- **Schlüssel:** je Gerät ein eigener Schlüssel + vorab geteilter Schlüssel (PSK), erzeugt mit `wg genkey`/`wg genpsk` über eine Pipe – nie in argv
  oder Protokollen. Privat nur in `/etc/wireguard/gn0.conf` (0600) und `/etc/ghostnode/vpn/` (0700/0600 root). Konfiguration/QR nur im Terminal.
- **Webseite:** `/var/lib/ghostnode/vpn.json` (root:<Web-Gruppe> 0640) **ohne** Schlüssel – Name, Konto, Adressen, Profil, letzter Handshake.
  Die Webseite erkennt das VPN nur an der Quell-Adresse (`REMOTE_ADDR`; hinter nginx setzt Apache `mod_remoteip` sie aus dem Proxy 127.0.0.1 –
  nie direkt aus X-Forwarded-For) **und** prüft, dass der Peer zu genau diesem Konto gehört und nicht entzogen ist.
- **Nachweis „über nginx“ (Härtung 2026-12-18):** Apache lauscht auf `127.0.0.1:18080` und übernimmt die Adresse aus X-Forwarded-For – ein
  Prozess auf dem Server selbst (Container, anderer Dienst, SSRF) könnte Apache direkt ansprechen und sich als `10.77.0.x` ausgeben. Darum setzt
  nginx in jedem Weg zur Webseite (Haupt-Block, Zweit-Domain, Login-IP, Sylvan-Alias – nie an Bot, HypeRate, Live-Dienst oder Panel) den Kopf
  `X-GN-Front` mit einem Geheimnis und überschreibt dabei einen vom Browser gesendeten. Eine VPN-Adresse zählt nur mit passendem Kopf
  (`hash_equals`) **und** passendem `X-Real-IP`; sonst nie (fail closed). Geheimnis: `/etc/ghostnode/front.key` (64 Hex, root:<Web-Benutzer> 0640,
  liest nur PHP), nginx-Include `/etc/ghostnode/front-nginx.conf` (0600 root, `include` im location-Block). Einmal zufällig erzeugt, nie in Git,
  Protokoll, argv oder HTML. `ghostnode update` legt beides an und zieht vorhandene Blöcke nach (idempotent, `nginx -t` + Rückbau, nur Reload).
  Fehlt es (alter Stand), zählt kein Gerät – Zentrale, `ghostnode vpn status` und `ghostnode check` sagen „ghostnode update ausführen“; die
  normale Anmeldung mit Passwort + 2FA geht weiter. Kein Unix-Socket: Apache kann nicht auf einem Unix-Socket lauschen.
- **Entzug:** in der Zentrale (🖥 Server → 🛡 GhostVPN, Passwort + echte 2FA) wirkt sofort auf der Webseite; die Datei in
  `/var/lib/ghostnode/vpn-entzug/` stößt `ghostnode-vpn-sync.path` an → `ghostnode vpn sync` trennt das Gerät (`wg set gn0 peer … remove`).
  Zusätzlich alle 2 Minuten (`ghostnode-vpn-sync.timer`). Neue Geräte gibt es nur über die Konsole – private Schlüssel nie auf der Webseite.
- **Wand (Zentrale, nur die Besitzerin):** `aus` / `Hinweis` (Standard – niemand sperrt sich aus) / `Pflicht`. „Pflicht“ und das Senken der Wand
  nur über ihr eigenes Gerät + Passwort + echte 2FA. Die Besitzerin ist nie ausgesperrt; GhostServers (Pelican, Admin-Abgleich durch root) und
  Anmeldungen bei Diensten (`oauth.php`) sind nicht betroffen.
- **VPN statt 2FA-Code (#115):** Über das eigene Gerät genügt beim Bestätigen in der Zentrale das Passwort – überall im Admin, wo sonst
  Passwort + 2FA verlangt wird (auch der feste Boden: phpMyAdmin, Backups, Cloud-Zugänge, Dienste, Admin-Geräte; manuelle Vergabe von
  Verified 18+ und 18++). Der Login selbst bleibt unverändert. Eine Stelle: `vpn_2fa_peer()`, Ausnahmen in `VPN_2FA_AUSNAHMEN`
  (`inc/modules/ghostvpn.php`) – dort zeigt das Formular immer das Code-Feld:

  | Bereich | Zentrale | Terminal (root) |
  |---|---|---|
  | Admin allgemein (Server-Aufträge, fester Boden, 18+-Vergabe …) | Passwort + eigenes Gerät **oder** Passwort + 2FA | – |
  | 2FA-Einstellungen (inkl. 2FA-Hebel, 2FA-Beweis der Anmeldung) | nur Passwort + echte 2FA | – |
  | GhostVPN senken / Geräte anderer Konten | nur Passwort + echte 2FA | `ghostnode vpn …` |
  | RootAdmin ernennen/entfernen | nur Passwort + echte 2FA | frei: `ghostnode rootadmin @name` / `-d @name` |
  | SuperAdmin vergeben/entziehen (nur Besitzerin) | nur Passwort + echte 2FA | frei: `ghostnode superadmin add @name` / `-d @name` |
  | 🔞 *** nach Not-Aus freigeben | nur Besitzerin, nur eigenes Gerät, dann ohne Abfrage | – |

  Besitzerin 2026-12-19: „RootAdmin/SuperAdmin vergeben/entziehen: 2FA bleibt Pflicht – via Terminal frei“ (Konsolenzugang = Besitz).
  „Echte 2FA“ = Code aus der Authenticator-App, Passkey oder Sicherheitsschlüssel (Wiederherstellungscodes zählen nie).
- **Notfall „🛡 VPN-Wand ausschalten (3FA)“:** wenn das VPN nicht geht – nur die Besitzerin, Passwort + Code aus der Authenticator-App +
  Einmal-Notfallcode (`ghostnode vpn notfallcode`). Höchstens 3 Fehlversuche je Stunde, dann 1 h gesperrt; jede Nutzung im Audit und per Mail;
  die Wand geht nach der Notfall-Dauer (Standard 24 h) von selbst wieder an. Später: Passkey/YubiKey Bio mit Fingerabdruck als dritter Faktor.

### Einrichten Schritt für Schritt

1. Auf dem Server: `ghostnode vpn install` (Standard-Port 51820/UDP). Beim Hoster (Firewall im Kundenbereich) UDP 51820 freigeben, falls es dort eine gibt.
2. Je Gerät: `ghostnode vpn peer add handy --konto=<dein Name> --profil=split` – der QR-Code erscheint im Terminal.
3. **Handy (Android/iOS):** App „WireGuard“ (offizielle App von WireGuard/Jason Donenfeld, F-Droid bzw. App Store) → „+“ → „QR-Code scannen“ → Tunnel einschalten.
4. **PC (Windows/macOS/Linux):** WireGuard-Programm von wireguard.com installieren; die Datei `/etc/ghostnode/vpn/clients/<name>.conf` sicher
   übertragen (z. B. `scp root@server:/etc/ghostnode/vpn/clients/pc.conf .`) → „Tunnel aus Datei importieren“ → aktivieren → Datei danach löschen.
   Linux mit `wg-quick` und Profil `split`: die öffentliche Server-Adresse steht in `AllowedIPs` – dort besser Profil `voll` oder den NetworkManager nutzen.
5. Prüfen: Zentrale → 🖥 Server → 🛡 GhostVPN zeigt „🛡 über dein Gerät …“.
6. Notfallcode anlegen und offline aufbewahren: `ghostnode vpn notfallcode`.
7. Erst dann (über das eigene Gerät) in der Zentrale „Pflicht“ einschalten.

- Tests: `tools/tests/vpn_root_test.sh` (mit `server_root_test.sh`; Attrappen für wg/ip/ufw/iptables/systemd), `tools/tests/ghostvpn_test.php` (SQLite + MySQL).

## Lockdown bei Angriff (🚨 `ghostnode lockdown`)

Wenn jemand einbricht oder ein DDoS die Dienste überlastet: mit einem Befehl alles dicht. Nur im Terminal (die Webseite ist im
Lockdown von außen nicht erreichbar – über GhostVPN schon).

```
ghostnode lockdown an [--port=N] [--ja]   # Rückfrage: „LOCKDOWN“ tippen (ohne Terminal nur mit --ja)
ghostnode lockdown bestaetigen            # in einer ZWEITEN Sitzung über den NEUEN Port – erst dann ist der alte SSH-Port zu
ghostnode lockdown status                 # an/aus, seit wann, Port, Totmann-Restzeit, ob die Regeln stehen
ghostnode lockdown aus [--ja]             # alles exakt zurück
```

- **SSH:** sshd lauscht zusätzlich auf einem neuen Port (zufällig 20000–60999 oder `--port=N`; Drop-in
  `/etc/ssh/sshd_config.d/01-ghostnode-lockdown.conf`, `sshd -t` vor dem Neuladen, bei `ssh.socket` daemon-reload + restart).
  Die laufende Sitzung bleibt bestehen.
- **Totmann:** ohne `bestaetigen` hebt ein systemd-Timer (`ghostnode-lockdown-totmann.timer`, feste Uhrzeit, `Persistent=true` –
  überlebt Sitzungsende und Neustart) den Lockdown nach **10 Minuten** automatisch auf. Bestätigen geht nur aus einer angemeldeten
  Sitzung über den neuen Port **von außen** (nicht über GhostVPN – das zeigt nicht, dass der Port öffentlich erreichbar ist). Für die
  zweite Sitzung am besten die IP-Adresse des Servers nehmen (`ssh -p PORT root@IP`), falls der Name über den eigenen DNS läuft.
- **Abbruch:** Strg+C, ein Abbruch der SSH-Sitzung oder ein Fehler mitten in `an` rollt alles zurück – nie ein halber Lockdown.
  `status` meldet übrig gebliebene Regeln als „HALB“; `aus` räumt dann alles weg (Regeln werden über ihren Kommentar gefunden).
- **Firewall:** eigene Kette `GN-LOCKDOWN` in der Tabelle `mangle` (iptables + ip6tables), ganz oben aus `PREROUTING` für die äußere
  Schnittstelle – vor ufw, Docker (`DOCKER-USER`/DNAT), `ghostnode firewall`, Login-IP und GhostVPN, die sie deshalb nie überholen können.
  Durch kommen nur: bestehende Verbindungen, neuer SSH-Port, alter SSH-Port (bis zur Bestätigung), WireGuard-UDP, Ping (begrenzt),
  IPv6-Nachbarerkennung, DHCP-Antworten, 80/443 und – nur mit eigenem Nameserver (`ghostnode dns`) – DNS 53 udp+tcp
  (je Quelladresse höchstens 20 Anfragen/s, sonst lösen Domain, 503-Seite und VPN-Name nicht mehr auf). Alles andere eingehend wird verworfen (Mail, Matrix-Föderation, Mumble, Spiele …),
  ausgehend bleibt frei (Updates, Backups). Skript `/usr/local/sbin/ghostnode-lockdown-fw up|down|check`, nach Neustart über
  `ghostnode-lockdown-fw.service`.
- **Webseite:** 80/443 von außen werden per REDIRECT auf einen eigenen nginx-Block (Ports 18503/18504) umgelenkt, der für jeden Host nur
  eine statische 503-Seite liefert (`errors/503.html` der Webseite, sonst eine eingebaute; `Retry-After`, `Cache-Control: no-store`) –
  kein PHP, keine Weiterleitung an Synapse, Mastodon, Nextcloud, Pelican … Zusätzlich wird der Wartungsmodus der Webseite eingeschaltet;
  `aus` stellt den vorherigen Stand (an/aus + Zeitfenster) genau wieder her. Über GhostVPN (gn0) ist die Zentrale normal erreichbar.
- **Für die Webseite:** `/var/lib/ghostnode/lockdown.json` (`aktiv`, `seit`, `bestaetigt`, `vpn_wand`) – daraus soll die Webseite
  im Lockdown die VPN-Wand für alle ab Admin erzwingen. Zustand selbst: `/etc/ghostnode/lockdown.state` (root, 0600).
  Protokoll: `/var/log/ghostnode-lockdown.log` und Systemprotokoll (`journalctl -t ghostnode`).
- **fail2ban:** im Lockdown deckt der sshd-Jail auch den neuen Port ab (`/etc/fail2ban/jail.d/zz-ghostnode-lockdown.conf`); die
  Freigabe des neuen Ports steht in `INPUT` hinter den fail2ban-Sprüngen. `aus` entfernt die Datei.
- **`ghostnode update`** hebt einen aktiven Lockdown nie auf: am Ende werden die Regeln erneut ganz oben gesetzt. Nimmt sshd den neuen
  Port nicht mehr (z. B. Drop-in gelöscht, `sshd_config` von Hand geändert), legt update ihn neu an; klappt das nicht, wird der alte
  SSH-Port wieder geöffnet (Schutz vor dem Aussperren) – danach erneut bestätigen. `ghostnode firewall auf …` speichert Freigaben, sie
  wirken aber erst nach `aus`.
- **Grenzen:** Gegen große volumetrische DDoS-Angriffe (Leitung voll) hilft nur der DDoS-Schutz des Hosters (Hetzner) – der Lockdown
  schützt vor Einbruch und vor Last auf den Diensten. Läuft beim Hoster eine eigene Firewall (z. B. Hetzner Cloud Firewall), dort den
  neuen SSH-Port **vor** dem Bestätigen freigeben, sonst greift der Totmann.
- Tests: `tools/tests/lockdown_root_test.sh` (mit `server_root_test.sh`; echter Wegwerf-nginx für die 503-Seite).

## GhostDesktop (🖥 `ghostnode desktop`, grafische Oberfläche per Remotedesktop)

Optional: eine Linux-Oberfläche (**XFCE**, Vorgabe, ca. 400 MB RAM – oder **KDE Plasma**, ca. 1–1,5 GB) auf dem Root-Server, bedient mit dem
Windows-Remotedesktop. **Nur über GhostVPN** – ohne `ghostnode vpn install` verweigert die Einrichtung.

```bash
ghostnode desktop install [kde|xfce] [--sudo]   # Pakete (ohne „Empfohlene“), xrdp, Benutzer gn-desktop, Firewall – Vorgabe xfce, kein sudo
ghostnode desktop passwort                      # Kennwort für gn-desktop (verdeckte Eingabe, mind. 12 Zeichen) – vorher ist das Konto gesperrt
ghostnode desktop status                        # an/aus, Kennwort, lauscht nur auf der WireGuard-Adresse?
ghostnode desktop aus | an                      # stoppen + abschalten (Pakete bleiben) bzw. wieder an
ghostnode desktop entfernen [--ja] [--mit-home] # Pakete + Einstellungen weg; Benutzer/Home bleiben, außer --mit-home
```

- **Verbinden (Windows):** GhostVPN-Gerät einschalten (`ghostnode vpn peer add …`) → *Remotedesktopverbindung* (`mstsc`) → Computer
  **10.77.0.1** (WireGuard-Adresse des Servers) → Benutzer **gn-desktop** und das gesetzte Kennwort.
- **Nie öffentlich:** xrdp ist an `10.77.0.1:3389` gebunden (`port=tcp://10.77.0.1:3389` in `/etc/xrdp/xrdp.ini` – xrdp kennt kein
  `address=`, eine reine Portnummer hieße 0.0.0.0), ufw erlaubt 3389/tcp nur auf `gn0` aus `10.77.0.0/24` (Kommentar „gn-desktop RDP“). Drop-in
  für `xrdp.service`: verlangt `wg-quick@gn0`, `IPAddressDeny=any` + `IPAddressAllow=localhost 10.77.0.0/24` (wirkt auch ohne ufw). xrdp ist
  maskiert, bevor apt das Paket einrichtet, und bei „aus“/Lockdown. Die Proxy-Sitzungsarten `vnc-any`/`neutrinordp-any` sind entfernt.
  `ghostnode check` meldet einen Fehler, wenn 3389 irgendwo sonst lauscht oder ein Paket-Update `xrdp.ini` zurückgesetzt hat.
- **Konto:** nur der Benutzer `gn-desktop` (Gruppe = einzige erlaubte in `sesman.ini`), `AllowRootLogin=false`, sudo nur mit `--sudo`.
  Per SSH gesperrt (`/etc/ssh/sshd_config.d/02-ghostnode-desktop.conf`: `DenyUsers gn-desktop`) – ohne diese Sperre setzt `passwort` kein
  Kennwort. Das Kennwort geht nie über eine Befehlszeile (Pipe an `chpasswd`).
- **Entfernen:** nur Pakete, die `install` selbst neu installiert hat, und nur, wenn `apt-get -s purge` nichts weiter mitnähme; sudo wird entzogen.
- **TLS/Sitzung:** `security_layer=tls`, `crypt_level=high`, nur TLS 1.2/1.3 (eigenes xrdp-Zertifikat); Laufwerksumleitung aus; Leerlauf
  30 min → getrennt, getrennte Sitzung nach 2 h beendet; fail2ban-Jail `ghostnode-xrdp`, wenn fail2ban eingerichtet ist.
- **Lockdown:** aktiver Lockdown stoppt xrdp und schließt den Port; nach `lockdown aus` kommt er nur zurück, wenn der Desktop vorher an war.
- **Update:** `ghostnode update` wendet die Einstellungen neu an, installiert einen entfernten oder ausgeschalteten Desktop nie neu.
- **Backup:** der Zustand (`/etc/ghostnode/desktop.conf`) liegt in der täglichen Sicherung; das Home von `gn-desktop` (`/home/gn-desktop`) nicht.
- Tests: `tools/tests/desktop_root_test.sh` (mit `server_root_test.sh`).

## Zweit-Domain (🌐 `ghostnode zweitdomain`)

Dauerhafte zweite Adresse der Webseite (z. B. `ghostnode-labs.de`), die auch dann funktioniert, wenn die Hauptdomain nicht erreichbar ist.
Beim Anbieter genügt `@ A <Server-IP>` und `* A <Server-IP>`. **Keine Umleitung** auf die Hauptdomain; `www.<domain>` → `<domain>`.

```bash
ghostnode zweitdomain                  # status: DNS, Zertifikat (gültig bis), nginx, Selbsttest (curl --resolve), Mail-DNS-Einträge als Text
ghostnode zweitdomain an beispiel.de   # einschalten – nur wenn beispiel.de UND www.beispiel.de per DNS auf diesen Server zeigen
ghostnode zweitdomain aus              # nginx-Block, PHP-Umgebung und Mastodon-Eintrag entfernen (Zertifikat bleibt liegen)
```

- **Vorgabe aus.** Der Name steht in `/etc/ghostnode/zweitdomain.conf` (kein Geheimnis). Er wird streng geprüft (gültiger Name, nicht die
  Hauptdomain, keine Unterdomain davon, ohne `www.`). Zeigt der DNS noch nicht hierher, meldet `an` „DNS zeigt noch nicht hierher“, **merkt den Namen nur vor**
  (Status „vorgemerkt“, Rückgabe 0) und richtet **nichts** ein (kein Zertifikat, nginx, Pool, Mastodon). `ghostnode update` richtet die vorgemerkte
  Zweit-Domain automatisch ein, sobald DOMAIN und www.DOMAIN hierher zeigen, und zieht sie danach idempotent nach.
- **Zertifikat:** Let's Encrypt wie für die Hauptdomain (`certbot certonly --webroot`, eigener Name `ghostnode-zweitdomain`, Namen `<domain>` und
  `www.<domain>`), Verlängerung über den certbot-Timer; ein eigener Hook lädt nginx nach.
- **nginx + Apache:** eigener nginx-Block `ghostnode-zweitdomain.conf` (`nginx -t`, bei Fehler Rückbau, Neuladen nur bei Änderung); im Haupt-VirtualHost von
  Apache steht dazu ein `ServerAlias <domain> www.<domain>` (Marker `# gn-zweitdomain`, von `setup_web` mitgeschrieben, sonst von `zweitdomain` gesetzt;
  `apache2ctl configtest` + Rückbau). HSTS ohne Unterdomains.
- **DNS-Prüfung:** öffentlich über `dig @9.9.9.9` (Quad9; `ZD_RESOLVER`), nie über `/etc/hosts`; fehlt `dig` oder ist der Resolver nicht erreichbar, gibt es
  einen Rückfall auf den Server-Resolver mit Hinweis. Als „dieser Server“ zählen die Schnittstellen-Adressen ohne die Login-IP (`ghostnode loginip`).
- **Webseite:** kennt den zusätzlichen Host nur aus der Server-Einstellung (PHP-FPM-Umgebung `GN_ALT_DOMAIN`, von `setup_web`/`zweitdomain`
  geschrieben) – nie aus dem Host-Kopf. Heute nutzt nur der Passkey-Teil sie (`webauthn_rp()`: auf der Zweit-Domain ist sie selbst die rpId, die
  eingestellte Hauptdomain hat Vorrang; Passkeys sind an die Domain gebunden, dort müssen sie neu eingerichtet werden). Alles andere (Same-Origin,
  Cookies, CSRF) ist ohnehin host-relativ. Der OAuth/OIDC-Aussteller bleibt die Hauptdomain. Die Zweit-Domain darf nicht Elternteil der Hauptdomain sein.
- **Mastodon:** wird nicht angefasst (WebFinger/ActivityPub der Zweit-Domain gehört der Webseite). Ein früher gesetzter `ALTERNATE_DOMAINS`-Eintrag wird bei
  `update`/`aus` entfernt (nur dieser Name, Neustart nur bei Änderung).
- **Wächter:** zeigt eine eingerichtete Zweit-Domain nicht mehr hierher (abgelaufen, gesperrt, umgeleitet), warnen `update` und `status` laut. Nach **3 Tagen**
  ununterbrochen falschem DNS fällt sie bei `update` automatisch auf „vorgemerkt“ zurück (nginx-Block, Apache-Alias und `GN_ALT_DOMAIN` weg; Zeitpunkt in
  `status`), damit Passkeys einer verlorenen Domain nicht weiter gelten. Kommt der DNS zurück, richtet `update` alles wieder ein.
  **Beim Registrar der Zweit-Domain Auto-Verlängerung und Registrar-Lock (Transfersperre) einschalten.**
- **Admin → Domains:** steht die Zweit-Domain dort im Modus „redirect“, warnt `status` (die Seite leitet dann auf die Hauptdomain um und hilft bei deren Ausfall nicht).
- **Mail:** wird **nicht** automatisch eingerichtet. `status` gibt MX-, SPF-, DMARC-Einträge und den DKIM-Hinweis (`ghostnode mailcow domain <domain>`) aus.
- Tests: `tools/tests/zweitdomain_root_test.sh` (Attrappen + echter `nginx -t`), PHP: `tools/tests/webauthn_test.php`.

## Sprachräume (Voice 2.0): Mumble mit GhostID

Mumble-Kanäle sind die Sprachräume von VRC Nexus. Anmelden kann sich nur, wer eine GhostID hat – über VRC Nexus mit einem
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
1. VRC Nexus holt mit der GhostID `api.php?r=voice/token` → Token `gnv1.<payload>.<mac>` (120 s gültig, an `voice.<domain>` gebunden).
2. murmur fragt den Authenticator (`authenticate`). Der prüft das Token **offline**: HMAC-SHA256 in konstanter Zeit, Ablauf, Host, Format.
3. Einmal-Nutzung: Die jti wird lokal gemerkt und bei der Webseite eingelöst (`voice/sync` `op=consume`). Ist die Webseite nicht erreichbar → **abgelehnt** (fail closed).
4. Angenommen: Mumble-ID = 1 000 000 + GhostNode-ID, Anzeigename von der Webseite, Gruppen `gn_user`, `gn_admin`, `gn_mod`, `gn_role_<id>`, `gn_club_<id>[_mod]`, `gn_vrcg_…`, `gn_v18`.
5. Ohne gültiges Token (auch „Gast“ mit Serverpasswort) → abgelehnt. Ausnahme: der Name **SuperUser** – murmur prüft dann selbst das SuperUser-Passwort (Notfallzugang, geht auch ohne Webseite).

**Abgleich (alle 60 s):** Der Dienst holt `voice/sync` (signiert mit `GN_VOICE_SYNC_SECRET`, lokal über 127.0.0.1) und
- legt Kanäle an, benennt um, verschiebt, sortiert; 18+-Kanäle heißen am Server neutral `R-<id>` ohne Beschreibung; meldet neue Kanal-IDs zurück (`op=map`);
- archivierte Kanäle: nur noch `gn_admin`. Auf der Webseite gelöschte Kanäle werden am Server **nicht gelöscht**, nur gesperrt (nur `gn_admin`);
- setzt die ACL „fail closed“: Wurzel `@all` darf nichts (auch nicht registrieren), `gn_user` darf nur durchgehen; jeder Kanal: `@all` verweigert, die Gruppen der Webseite dürfen betreten/sprechen/moderieren, 18+ zusätzlich `!gn_v18` verweigert (gilt auch für Admins). In 18+-Kanälen hat niemand „Verschieben“ – sonst ließe mumble-server die Moderation Personen ohne Freigabe hineinziehen; heraus geht es über Hinauswerfen oder die Sprach-Moderation der Zentrale;
- setzt Willkommenstext, Bandbreite, max. Nutzer (Ice `setConf`);
- trennt Personen, deren Konto gesperrt ist oder deren Rechte weggefallen sind, und alle in einem 18+-Kanal ohne `gn_v18`.
Ist die Webseite nicht erreichbar, bleibt die letzte ACL stehen; neue Anmeldungen scheitern (fail closed). Der Abruf läuft neben der Hauptschleife (Zeitgrenze 45 s): Eine langsame Webseite hält weder die Prüfung der Sitzungen noch Befehle auf und trennt niemanden.

**Andere Mumble-Programme:** Einstellung `foreign_clients` in Admin → Sprachräume: `admin` (ausgeliefert, nur Konten mit `gn_admin`), `members` (dazu alle mit `community.use`, mit einem Code aus GhostCommunity → Sprachräume) oder `none` (niemand). `members` erst einschalten, wenn die Sprach-Moderation läuft. Der Code (Gruppe `gn_ext`, 5 Minuten, einmalig) gibt **nie 18+**; ein fremdes Programm mit `gn_v18` wird getrennt, auch bei Admins. Not-Aus, Wartung und „Sprachräume aus“ trennen alle Code-Sitzungen beim nächsten Abgleich (höchstens 1 Minute), ebenso ein entzogenes Recht oder eine Sperre. Je Konto lässt mumble-server nur eine Verbindung zu (die neue trennt die alte). Die Programmkennung (`release` beginnt mit „VRC Nexus“) ist fälschbar – sie schützt nur vor Versehen; die eigentliche Grenze bleiben Token und ACL. Code-Sitzungen erkennt der Dienst an `gn_ext`, nicht an der Kennung.

**Prüfen:** `ghostnode check` zeigt „Voice-Authenticator läuft“, „an mumble-server angemeldet“, „Abgleich mit der Webseite läuft“, „Ice nur auf 127.0.0.1“ und „Ice mit Geheimnis“. Protokoll: `journalctl -u ghostnode-mumble-auth -f` (enthält nie Tokens oder Schlüssel).

### Sprachraum im Browser (🎙 GhostVoice Web, Test – `ghostnode voice web`)

Prototyp (Etappe 3, `docs/ghostcommunity-plan.md` Abschnitt 2): ein Kanal, Push-to-Talk, im Browser auf `community.php` → „🎙 Sprachraum (Test)“.
Die Brücke `server/voiceweb/` (Node.js, nur eingebaute Module) läuft als eigener Dienst **auf diesem Server** (Entscheidung der Besitzerin 2026-12-18).

    ghostnode voice web install      # Dienst, Zertifikat, nginx, Webseite – wiederholbar
    ghostnode voice web status       # Dienst, Adresse, Sprachserver
    ghostnode voice web update       # auch Teil von „ghostnode update“ (nur wenn eingerichtet)
    ghostnode voice web remove       # Dienst, Code, vhost, Schlüssel weg (Client-Zertifikat bleibt)

| Teil | Wie |
|---|---|
| DNS | A-Eintrag `voiceweb` → IP dieses Servers (oder Wildcard). Andere Adresse: `--host=NAME`. Zertifikat von Let's Encrypt erst, wenn der DNS stimmt. |
| Dienst `ghostnode-voiceweb` | Benutzer `gn-voiceweb`, nur `127.0.0.1:18105`, Code root-eigen in `/opt/ghostnode/voiceweb`, schreibbar nur `/var/lib/ghostnode-voiceweb` (Client-Zertifikat der Brücke). Gehärtet: `NoNewPrivileges`, `ProtectSystem=strict`, keine Capabilities, `SystemCallFilter=@system-service`, Node mit `--disallow-code-generation-from-strings`, `MemoryMax=512M`. |
| nginx | `wss://voiceweb.<domain>/ws` → Dienst (TLS, HSTS, 20 Verbindungsaufbauten/min je Adresse, höchstens 8 gleichzeitig). Ohne Zertifikat nur 503 – nie unverschlüsselt. Keine neuen Ports (nur 443). |
| Schlüssel | `/etc/ghostnode/voiceweb.env` (0640 root): Token-Schlüssel + Einlöse-Schlüssel (zufällig, verschieden, bleiben bei `update`). Die Webseite bekommt `GN_VOICEWEB_URL`, `GN_VOICEWEB_TOKEN_SECRET`, `GN_VOICEWEB_REDEEM_SECRET` über den PHP-FPM-Pool + `web.env`. Webseite auf Plesk: `/etc/ghostnode/voiceweb-fuer-plesk.json` als `data/keys/voiceweb.json` hochladen. |
| Mumble | Brücke verbindet je Browser-Sitzung zu `127.0.0.1:64738` (Zertifikat gegen `voice.<domain>` geprüft) mit Programmkennung „GhostVoice Web“ (vom Authenticator wie VRC Nexus zugelassen). Weil alle Web-Sitzungen von 127.0.0.1 kommen, setzt das Script `autobanSuccessfulConnections=false` in der murmur-ini (fehlgeschlagene Anmeldungen zählen weiter). |
| Apache | Mikrofon (`Permissions-Policy microphone=(self)`) **nur** für `/community.php`, überall sonst weiter gesperrt. |

**Anmeldung (kein Passwort im Browser):** community.php stellt ein Einmal-Token `gnw1` aus (60 s, an Konto, Kanal und Brücke gebunden; nur mit Sitzung, CSRF und Recht „GhostCommunity“, nie bei Bann, Not-Aus oder Wartung). Der Browser schickt es als erste WebSocket-Nachricht; die Brücke prüft Signatur/Ablauf/Empfänger und löst es signiert bei der Webseite ein (`api.php?r=voice/web/redeem`, nur erlaubte Adressen wie `voice/sync`). Die Webseite markiert es als benutzt, prüft alles erneut und gibt der Brücke ein normales Mumble-Token `gnv1` – gleiche Gruppen und ACL wie in der App, aber nie mit der 18+-Gruppe. Die Brücke betritt nur den gebundenen Kanal; wird die Sitzung woandershin verschoben, endet sie. Alle 10 s fragt die Brücke `voice/web/check` und trennt gesperrte Konten, bei Not-Aus und Wartung; ist die Webseite dreimal hintereinander nicht erreichbar, trennt sie alle Sitzungen.

**Späterer Umzug auf einen zweiten Host:** `ghostnode voice web install --mumble=voice.example.org:64738 [--mumble-name=voice.example.org]` – die Ziel-Adresse bleibt in `voiceweb.env`. Auf dem Sprachserver dann `autobanSuccessfulConnections=false` selbst setzen und die IP der Brücke im Admin → Sprachräume („Abgleich-Adressen“) eintragen.

## GhostLinks (🔗 `ghostnode links`)

Kurzlinks mit QR-Code (links.php). Ohne eigene Kurz-Domain laufen sie unter `https://<domain>/l/<kürzel>`. Mit Kurz-Domain liefert ein
eigener nginx-Block **nur** die Links (`l.php`), `gl.css` und `robots.txt`; alles andere ist 404, Unterdomains werden nicht bedient,
`/` leitet auf GhostLinks (`links.php`) weiter, feste Wörter wie `/home`, `/index.php`, `/downloads`, `/status` auf die Seite der Webseite
(Liste `GL_SEITEN` in `inc/modules/ghostlinks.php`; ein eigener Kurzlink gleichen Namens geht vor),
kein Zugriffsprotokoll, keine Cookies, HSTS ohne `includeSubDomains`.

1. **DNS:** A-Einträge `@` und `www` der Kurz-Domain → dieser Server.
2. **Befehl:** `ghostnode links einrichten --domain=DOMAIN` (wiederholbar; danach Teil von `ghostnode update`).
3. **Prüfen:** `ghostnode links status`
4. **Recht:** „GhostLinks“ vergeben (Besitzerin/RootAdmin, einzeln oder je Rolle); Moderation: Zentrale → GhostLinks.

Entfernen: `ghostnode links entfernen` (nginx-Block und eigenes Zertifikat weg; die Links bleiben und laufen wieder unter der Hauptdomain –
schon gedruckte Adressen der Kurz-Domain gehen dann nicht mehr). Der Befehl fragt nach (ohne Terminal: `--ja`).

### Team-Namen unter der Kurz-Domain (`ghostnode links name`)

`https://NAME.<Kurz-Domain>/` leitet per 302 auf ein Ziel weiter und kann zugleich Handle eines AT-Protokoll-Kontos sein
(`/.well-known/atproto-did` liefert dann nur die DID; ein eigener TXT-Eintrag ist nicht nötig). Beispiel mit der Kurz-Domain `kurz.example`:

1. **DNS:** A-Eintrag `alice` oder einmal `*` (Wildcard) → dieser Server. **Achtung:** `*` gilt nicht für einen Namen, unter dem es schon
   irgendeinen Eintrag gibt, etwa ein TXT für `alice` oder `_atproto.alice` (RFC 4592). Dann braucht `alice` einen eigenen A-Eintrag – auch
   ein neuer TXT-Eintrag macht den eigenen A-Eintrag nötig.
2. **Name setzen** (die DID zeigt `ghostnode sky konto liste`):
   `ghostnode links name setzen alice --ziel=https://bsky.app/profile/alice.kurz.example --did=did:plc:…`
3. **Handle umstellen:** `ghostnode sky konto name alice alice.kurz.example` (Rückfrage; ohne Terminal `--ja`).
4. **Prüfen:** `ghostnode links name liste`, `ghostnode check`.

`ghostnode links name entfernen alice` nimmt Weiterleitung, Nachweis und Zertifikat (nur ein selbst geholtes) wieder weg. Solange ein Konto
den Handle führt, bricht der Befehl ab (auch `--did=aus` oder eine andere DID) – vorher zurückstellen:
`ghostnode sky konto name alice.kurz.example alice`.

- Name: 1–32 Zeichen (a–z, 0–9, Bindestrich), nicht `www`, `mail`, `ns`, `ns1…`, `autodiscover`, `autoconfig`, `mta-sts`. nginx nimmt ohne
  `server_names_hash_bucket_size` nur Adressen bis 46 Zeichen; längere werden vorab abgelehnt. Ziel nur `https`, ohne Zugangsdaten und ohne
  Leerzeichen, `$ " \ ; { } < >` (notfalls %-kodiert). `setzen` ohne `--did=` behält eine vorhandene DID, `--did=aus` entfernt sie.
- Je Name ein eigenes Zertifikat (Let's Encrypt: derzeit 50 neue je Domain und Woche) und ein eigener nginx-Block ohne Zugriffsprotokoll
  und Cookies, nur GET/HEAD; unbekannte Unterdomains bleiben unbedient. Adressen anderer Dienste werden nie übernommen.
- Ohne DNS oder Zertifikat bleibt der Name gespeichert (nur 503); `ghostnode links update` bzw. `ghostnode update` holt es nach.

## Browser-Chat (💬 `ghostnode gchat`)

Der verschlüsselte Chat im Browser läuft auf einer **eigenen Adresse** (`dm.<domain>`): die Schlüssel liegen im Speicher des Browsers und sind an
diese Adresse gebunden. Sie liegt auf diesem Server und nutzt die vorhandene Webseite; nginx liefert dort nur die Dateien aus
`inc/data/gchat-files.txt`, alles andere ist 404. Kein Zugriffsprotokoll für diese Adresse.

1. **DNS:** A-Eintrag `dm` → IP dieses Servers (oder Wildcard). Andere Adresse: `--host=NAME`.
2. **Befehl:** `ghostnode gchat einrichten` (wiederholbar; auch Teil von `ghostnode update`, sobald der DNS stimmt).
3. **Prüfen:** `ghostnode gchat status`
4. **Einschalten:** Admin-Zentrale → Server → „Browser-Chat“ → „Prüfen und einschalten“. Standard ist aus; eingeschaltet wird nur, wenn der
   Selbsttest besteht (Adresse erreichbar, Zertifikat gültig, strenge Kopfzeilen, andere Seiten gesperrt). Möglich sind Fehlalarme „gehört nicht zu
   diesem Server“: hinter NAT, wenn `/etc/hosts` den eigenen Namen auf `127.0.1.1` legt, oder wenn nur `dm` einen IPv6-Eintrag (AAAA) hat.

Entfernen: `ghostnode gchat entfernen` (Schalter aus, nginx-Block und das eigene Zertifikat weg, `update` richtet nichts wieder ein; Daten bleiben).

## GhostPush (🔔 `ghostnode push`, Warnungen aufs Handy)

Eigener Meldedienst [ntfy](https://github.com/binwiederhier/ntfy) (fest eingetragene Version mit SHA-256), nur auf `127.0.0.1:18140`, davor nginx `push.<domain>` mit eigenem Zertifikat. Empfänger sind nur die Besitzerin und RootAdmins (mit Zwei-Faktor).

```bash
ghostnode push install          # Voraussetzung: DNS push.<domain> zeigt hierher (Wildcard genügt); ohne DNS nur 503 + Hinweis
ghostnode push status           # Dienst, Zertifikat, nginx, Zahl der Geräte/Meldungen (nie Kennungen)
ghostnode push check            # anonym nichts lesbar/sendbar, Verwaltung von außen gesperrt (auch Teil von „ghostnode check“)
ghostnode push test             # Testmeldung an alle Geräte
ghostnode push update           # feste Version abgleichen (macht auch „ghostnode update“, nur wenn eingerichtet); startet die neue nicht: zurück auf die alte
ghostnode push update --neu     # Verwaltungs- und Sende-Token neu ausstellen (z. B. nach einem Vorfall); Geräte bleiben
ghostnode push remove [--ja]    # Dienst, nginx, Zertifikat, Zugang, Daten und Geräte-Einträge entfernen
```

- **Gerät:** Webseite → Mein Bereich → GhostPush → „Gerät hinzufügen“ (Zwei-Faktor nötig). Angezeigt werden einmal Server, Thema, Benutzername und Passwort für die offizielle ntfy-App (Android, am besten F-Droid: ohne Google, Sofortzustellung per Vordergrunddienst; Akku-Ausnahme erlauben). Jedes Gerät hat einen eigenen Benutzer mit eigenem Zufalls-Thema, nur lesend.
- **Meldungen:** feste Arten ohne freien Text – Backup fehlgeschlagen/zu alt, Sicherheitsupdate verfügbar/Update fehlgeschlagen, Dienst ausgefallen/läuft wieder, Platte ab 85/95 %, viele Anmelde-Fehlversuche bzw. fail2ban-Sperren. Kategorien und Ruhezeit (Dringendes geht durch) je Konto.
- **Lauf:** `ghostnode-push-lauf.timer` (jede Minute) liest die Ergebnisse von Backup/Auto-Update aus `/var/lib/ghostnode/cron-*.status`, prüft Dienste, Platten und fail2ban und stellt die Warteschlange zu. Die Wege Wächter (Neustart), Status-Webhook/E-Mail und der externe Wächter bleiben unverändert – der externe Wächter ist weiter nötig (fällt der Server ganz aus, schweigt GhostPush).
- **Entzug:** Sperre, Kontolöschung, „alle Sitzungen beenden“ und Entfernen im Bereich wirken sofort (offene Verbindungen enden); Bei Rechteentzug wird sofort nichts mehr gesendet, der Zugang spätestens nach einer Minute gelöscht.
- **Dateien:** `/etc/ghostnode/ntfy.env` (0640 `root:ghostnode`: Verwaltungs- und Sende-Token), `/etc/gn-ntfy/server.yml`, `/var/lib/ghostnode-ntfy/` (Benutzer, Nachrichten 12 h). Backup: Benutzer-Datenbank und `server.yml`, keine Nachrichten. Wiederherstellen: `ghostnode push install`; Geräte dann neu hinzufügen – oder vorher `push-benutzer.db` aus dem Backup nach `/var/lib/ghostnode-ntfy/user.db` legen (Besitzer `gn-ntfy`, 0600), danach `ghostnode push update`.
- **iPhone:** die ntfy-App bräuchte den Dienst ntfy.sh (Apple) – nicht eingerichtet.


## GhostSky (🌤 `ghostnode sky`, eigener Bluesky-Server)

Offizieller Bluesky-Server ([PDS](https://github.com/bluesky-social/pds), AT-Protokoll) als Container mit fest eingetragener Version **und** sha256-Digest, nur auf `127.0.0.1:18180`, davor nginx `sky.<domain>`. Kein Caddy, kein Watchtower, kein Docker-Socket. Kontonamen sind `NAME.sky.<domain>`. Nichts wird von selbst installiert; `ghostnode update` pflegt nur eine vorhandene Installation.

**Vorher:** A-Einträge (ggf. AAAA) für `sky.<domain>` **und** `*.sky.<domain>`. Ein Wildcard-Zertifikat ist nicht nötig: je Kontoname holt `konto anlegen` ein eigenes (Grenze von Let's Encrypt: derzeit 50 neue Zertifikate je Domain und Woche).

```bash
ghostnode sky install                      # Docker, Abbild, Schlüssel, nginx, Zertifikat
ghostnode sky konto anlegen ghostnode --reserviert   # Projekt-Konto ghostnode.sky.<domain>
ghostnode sky konto anlegen NAME [--email-stdin]     # Passwort erscheint genau einmal im Terminal
ghostnode sky konto liste
ghostnode sky konto name NAME NEUER-HANDLE [--ja]    # Handle ändern (auch zurück auf NAME)
ghostnode sky konto passwort|abmelden|sperren|entsperren|loeschen NAME
ghostnode sky konto anlegen|passwort|abmelden NAME --per-mail   # ohne Terminal: Passwort nur per Mail
ghostnode sky status | check               # check prüft auch die Sperren von außen
ghostnode sky aus | an                     # aus = nur noch 503, Daten bleiben
ghostnode sky update                       # feste Version; Versionswechsel: erst Sicherung, bei Fehler zurück
ghostnode sky remove [--ja]                # Dienst und nginx weg; Daten, Schlüssel, Kontenliste bleiben
ghostnode sky remove --daten-loeschen      # zusätzlich alles endgültig löschen (zweite Bestätigung)
```

- **Konten nur vom Server aus** (Konsole oder Zentrale). Von außen antwortet nginx auf Kontoanlage, Einladungen, Verwaltung (`com.atproto.admin.*`) und Namenswechsel mit 403, auch über die Anmeldeseite; Einladungspflicht ist zusätzlich an. Folge: Nutzende können ihren Handle nicht selbst ändern (auch nicht auf eine eigene Domain). Diese Sperre gilt **nur auf unserem Server** – wer die Schlüssel einer Kennung hat, kann den Handle im Namensverzeichnis trotzdem ändern.
- **Zentrale → GhostSky** (nur RootAdmin und Besitzerin, Anmeldung mit 2FA, nie Server-Code/Admin-App): Liste, anlegen, sperren, entsperren, Handle ändern, alle Sitzungen beenden, Passwort per Mail. Löschen nur in der Konsole.
- **`--per-mail`** (der Weg der Zentrale, auch von Hand nutzbar): Es wird nie ein Passwort angezeigt. `anlegen` braucht eine echte E-Mail-Adresse (`--email-stdin`) und schickt danach die Zurücksetzen-Mail des Dienstes; `passwort` schickt nur diese Mail; `abmelden` beendet alles, setzt ein zufälliges Passwort und schickt die Mail (nur freie Konten mit echter Adresse). Ohne Mailversand wird nichts geändert. Die Zentrale legt die Adresse eines neuen Kontos befristet in den Einstellungen der Webseite ab; das Root-Script holt sie einmal ab (`--email-auftrag=TICKET`, `tools/ghostsky.php`). Nach 25 Minuten ist sie unbrauchbar und wird alle 5 Minuten gelöscht (Aufgabe „GhostPush-Zustellung“ des Aufgabenplaners; ohne ihn erst beim nächsten Öffnen von GhostSky), bei abgelehnter oder abgelaufener Geräte-Freigabe sofort. Die Mail geht immer an die **jetzt** hinterlegte Adresse: bei Verdacht auf Übernahme nur sperren, dann in der Konsole `ghostnode sky konto abmelden NAME --email=ADRESSE`.
- **Handle ändern** (`sky konto name`): Follower und Beiträge bleiben, alte Profil-Links mit dem alten Namen gehen danach nicht mehr. Ein fremder Handle (z. B. `alice.kurz.example`) wird nur gesetzt, wenn er nachweislich auf die DID zeigt: DNS-TXT `_atproto.HANDLE` = `did=…` (geht immer vor) oder `https://HANDLE/.well-known/atproto-did` (siehe „Team-Namen“ bei GhostLinks). Der frühere eigene Name bleibt für dieses Konto reserviert (Rückweg `sky konto name alice.kurz.example alice`). Gesperrte Konten zuerst entsperren. Danach meldet man sich mit dem neuen Handle an (Programme anpassen). Bricht der Wechsel mittendrin ab: denselben Befehl erneut ausführen.
- **Reservierte Namen** (`ghostnode`, `team`, `support`, `official` …) nur mit `--reserviert`. Namen, die auch der PDS sperrt, werden unter einem Übergangsnamen angelegt und dann über die Verwaltung gesetzt. Gelöschte Namen werden nie neu vergeben.
- **Relay und AppView:** Voreinstellung `https://bsky.network` und `https://api.bsky.app`; ändern mit `ghostnode sky update --relay=URL[,URL]|aus --appview=URL --appview-did=DID`. Namensverzeichnis: `plc.directory`.
- **Mail** (Passwort vergessen, Bestätigung) über die SMTP-Angaben der Einrichtung; ein Mailserver auf `localhost` ist aus dem Container nicht erreichbar. Ohne Mail läuft der Dienst trotzdem.
- **Dateien:** `/etc/ghostnode/sky.env` (0600 root: Sitzungsschlüssel/JWT, Verwaltungs-Passwort, **PLC-Rotationsschlüssel**), `sky.konten` (Kontenliste), `sky.public` (nur Adressen, für die Webseite), `/var/lib/ghostnode-sky/` (Datenbanken, Blobs, je Konto ein Signierschlüssel), `/opt/ghostnode/sky/docker-compose.yml`.
- **PLC-Rotationsschlüssel – am wichtigsten:** Mit ihm ändert der Server die Kennungen (DIDs) der hier angelegten Konten. Geht er verloren, lassen sich diese Konten nie mehr umziehen oder ändern; wer ihn kennt, kann sie übernehmen. Er wird nie neu erzeugt, solange Daten da sind. Zusätzlich zum Server-Backup an einem sicheren zweiten Ort aufbewahren.

**Backup:** `ghostnode backup` legt `sky-daten.tar` (Datenbanken über die SQLite-Backup-Schnittstelle, Blobs, Kontoschlüssel), `sky.env` und `sky.konten` ins Archiv.

**Vor dem ersten Konto:** prüfen, dass das Server-Backup **verschlüsselt** ist (age-Empfänger eingetragen, `ghostnode backup` und `ghostnode backup pruefen`), denn es enthält den PLC-Rotationsschlüssel und die Kontoschlüssel.

**Wiederherstellen** (DNS zeigt hierher). Nie über vorhandene Daten entpacken – alte Datenbank-Nebendateien (`-wal`) würden sich mit dem Backup mischen. Immer: Dienst aus, alten Ordner zur Seite, in einen leeren Ordner entpacken, Rechte, Start, prüfen, erst viel später löschen.

```bash
ghostnode sky aus                                        # nur falls installiert
mv /var/lib/ghostnode-sky /var/lib/ghostnode-sky-alt     # nur falls vorhanden – nicht löschen
mv /var/lib/ghostnode-sky-vorher /var/lib/ghostnode-sky-vorher-alt   # nur falls ein Versionswechsel offen war
install -m 0600 sky.env    /etc/ghostnode/sky.env        # aus dem Archiv
install -m 0600 sky.konten /etc/ghostnode/sky.konten
install -d -m 0700 /var/lib/ghostnode-sky                # leer
tar -xf sky-daten.tar -C /var/lib/ghostnode-sky
ghostnode sky install                                    # war er schon installiert: „ghostnode sky an“ (setzt auch die Dateirechte)
ghostnode sky check && ghostnode sky konto liste         # anmelden und Beiträge ansehen; erst danach …-alt löschen
```

Nach einer Wiederherstellung aus älterem Stand kann das Relay neue Beiträge übergehen (Folgenummer zu klein) – Vorgehen im PDS-README, „Fixing a Relay desync“.

**Versionswechsel und Rückfall.** Vor einem neuen Abbild stellt das Script nginx auf 503 und sichert Datenbanken und Kontoschlüssel nach `/var/lib/ghostnode-sky-vorher`; geöffnet wird erst, wenn die neue Version läuft. Startet sie nicht, wird die Sicherung in einen neuen Ordner entpackt, geprüft und per Umbenennen eingesetzt, und die Version wird beim nächsten Update übersprungen (neuer Versuch: `ghostnode sky update --erneut`). Blieb ein Wechsel offen (Abbruch, gescheiterter Rückweg), bleibt nginx auf 503, Konto-Befehle werden abgelehnt und der nächste `ghostnode sky update` spielt zuerst zurück – gelingt das nicht, wird nichts gestartet, überschrieben oder gelöscht.

Der ersetzte Stand bleibt als `/var/lib/ghostnode-sky-defekt-<Zeit>` liegen. **Diese Ordner enthalten Kontodaten** (E-Mail-Adressen, Passwort-Prüfsummen, Schlüssel, Beiträge): nach der Prüfung von Hand löschen; `ghostnode sky status` erinnert daran.

**Konto übernommen:**

```bash
ghostnode sky konto abmelden NAME --email=ADRESSE   # sperren, alles abmelden (App-Passwörter, Apps, Token), neues Passwort, E-Mail, entsperren
```

`konto passwort` und `konto entsperren` melden ebenfalls alles ab (überspringen mit `--nur-passwort` bzw. `--ohne-abmelden`; bei einer Übernahme reicht `entsperren` nicht – `abmelden --email=` nehmen). Beim Abmelden steht der Dienst kurz und der Sitzungsschlüssel (`PDS_JWT_SECRET`) wird erneuert, damit auch Zugangs-Token sofort ungültig sind: **alle** Konten müssen sich neu anmelden. Verwaltungs-Passwort und PLC-Schlüssel bleiben unverändert. Scheitert ein Schritt, bleibt das Konto gesperrt. An andere Dienste ausgestellte Tokens laufen spätestens nach 1 Stunde ab. Danach Handle, Profil, Beiträge und den Eintrag im Namensverzeichnis (`https://plc.directory/<DID>/log`) ansehen.


### Bluesky-Sicherung (ein Konto der Besitzerin)

Zentrale → GhostSky → „Bluesky-Sicherung“, nur für das Konto der Besitzerin (Anmeldung mit 2FA; nicht für RootAdmin). Dort Handle oder DID eintragen, Konto prüfen und bestätigen. Gesichert wird nur, was das AT-Protokoll ohne Anmeldung öffentlich liefert (`com.atproto.sync.getRepo`, `listBlobs`, `getBlob` vom Server des Kontos): **kein Passwort**, keine Direktnachrichten, keine privaten Einstellungen. GhostSky muss dafür nicht eingerichtet sein. `ghostnode update` legt Ordner, Dienste und Backup-Haken an (Modul `server/module/93-zusatz93.sh`).

- **Namen auf dem Server sind mit Absicht neutral** (`tools/zusatz93.php`, Ordner, Dienste, Haken): Prozessanzeige und Backup-Reiter der Zentrale zeigen sie auch anderen.
- **Ablage:** `/var/lib/ghostnode-zusatz93` (0700, Webseiten-Benutzer): `repo/<Zeit>.car`, `blobs/<cid>`, `stand.json`, `einstellungen.json`.
- **Weitere Konten** (höchstens 9 zusätzlich zu „Mein Konto“, je in `weitere/<Kennung>/`; bestehende Sicherungen bleiben unverändert liegen): nur öffentliche Daten, Bilder/Videos je Konto zuschaltbar (Vorgabe aus), Vorgabe 5 GB je Konto. Sie nutzen höchstens, was nach „Mein Konto“ samt Reserve (2 GB) von der Gesamtgrenze bleibt, und brauchen 5 GB mehr freien Platz. Minderjährigenschutz: gesperrte Bilder werden nicht geladen, betroffene Profile abgelehnt. **Nicht** im Server-Backup. Tageslauf: „Mein Konto“ zuerst, dann reihum, zusammen höchstens 30 Minuten (10 je weiterem Konto); die Dienste laufen mit halber CPU, niedriger E/A-Priorität und höchstens 1 GB Speicher.
- **Ablauf:** `ghostnode-zusatz93.timer` täglich zwischen 14:05 und 17:05; `ghostnode-zusatz93-auftrag.timer` für „Jetzt sichern“ und das Fortsetzen. Höchstens 5 MB/s, 30 Minuten je Lauf, 200 MB je Datei, 1 GB je CAR, Vorgabe 20 GB gesamt, 10 GB bleiben auf der Platte frei.
- **Selbstprüfung:** der neueste Stand wird täglich ganz nachgerechnet, dazu 1/30 der Bilder/Videos; Beschädigtes wird beiseitegelegt (`.defekt`, Aufbewahrung wie die Stände) und neu geholt. Ein Bild, das an 5 Tagen scheitert, zählt als beim Server defekt.
- **Prüfung:** jede CID wird nachgerechnet und die DID im Commit verglichen; die Signatur des Commits wird nicht geprüft. Ist die neue Sicherung leer oder weniger als halb so groß, werden keine älteren Stände gelöscht.
- **Aufbewahrung:** alle Stände der letzten 30 Tage, je Monat einer für 12 Monate; nicht mehr genannte Bilder/Videos nach 90 Tagen.
- **Server-Backup** (Haken `backup.d/zusatz93.sh`, Archiv-Teil `zusatz93.tar`): nur die 3 neuesten CAR-Stände (höchstens 2 GB) und die beiden JSON-Dateien, **nicht** die Bilder und Videos; die Historie entsteht durch die 14 Tagesarchive.
- **Kontrolle:** `ghostnode check` meldet, wenn die letzte gute Sicherung älter als 3 Tage ist; Protokoll: `journalctl -u ghostnode-zusatz93 -u ghostnode-zusatz93-auftrag`.
- **Nicht enthalten:** Zurückspielen bzw. Umzug des Kontos.

## GhostLabels (🏷 `ghostnode labels`, eigener Bluesky-Labeler)

Freiwillige, rein informative Abzeichen (Labels am Bluesky-Profil). Eigener kleiner Dienst (`server/labels`, Node ≥ 22, ohne npm-Pakete),
nur auf `127.0.0.1:18200`; nginx `labels.<kurz>` reicht nur `subscribeLabels` (WebSocket), `queryLabels`, `_health` und
`/.well-known/atproto-did` weiter, alles andere 404. Das Labeler-Konto liegt auf GhostSky. Sichtbar sind Abzeichen nur für Leute, die
`@labels.<kurz>` abonnieren; die Liste ist technisch trotzdem weltweit öffentlich abrufbar.

**Vorher:** GhostSky läuft **mit Mailversand** (SMTP in der Einrichtung), A-Eintrag für `labels.<kurz>` (ein `*`-Eintrag reicht nicht,
sobald es für den Namen weitere Einträge wie TXT gibt).

```bash
ghostnode update
ghostnode sky status                          # GhostSky muss laufen, mit Mailversand
ghostnode sky konto anlegen labels            # mit echter E-Mail-Adresse für den Bestätigungs-Code
# DNS: A labels.<kurz> → Server, TXT _atproto.labels.<kurz> = did=… (ghostnode sky konto liste)
ghostnode sky konto name labels labels.<kurz>
ghostnode labels install --domain=labels.<kurz>
ghostnode labels einrichten                   # zeigt die Änderung, fragt „ja“ und den Code aus der E-Mail
ghostnode labels check
ghostnode backup
```

- **Namensverzeichnis (PLC):** `einrichten` ergänzt nur `atproto_label` und `atproto_labeler`; alles Vorhandene bleibt (vor dem Senden
  geprüft). Der alte Stand liegt unter `/etc/ghostnode/labels.plc-vorher-*.json`. **Rückweg:** `ghostnode labels remove --eintrag`.
- **Kein gespeichertes Kontopasswort:** für jede Änderung setzt das Script per Verwaltung ein Zufallspasswort, meldet sich an und ab und
  setzt danach ein neues. Wer sich selbst am Labeler-Konto anmelden will: `ghostnode sky konto passwort labels.<kurz>`.
- **Abzeichen veröffentlichen:** `ghostnode labels werte`; ein Zeitschalter macht das alle 5 Minuten selbst, wenn sich etwas geändert hat.
  Vor der Veröffentlichung signiert der Dienst ein neues Abzeichen nicht.
- **Dateien:** `/etc/ghostnode/labels.key` (Signierschlüssel) und `labels.env` (Sync-Geheimnis), beide 0600 root, per systemd
  `LoadCredential` an den Dienst; `/var/lib/ghostnode-labels/` (Protokoll `labels.jsonl`, `definitionen.json`,
  `ruecknahmen.json` = Merkung der Widerrufe).
- **Schlüssel wechseln** (auch bei Verdacht auf Diebstahl): `ghostnode labels schluessel-wechsel`. Bricht er mittendrin ab, liegt der neue
  Schlüssel in `labels.key.neu` – nicht löschen, denselben Befehl noch einmal ausführen (macht mit diesem Schlüssel weiter).
- **Abschalten** (`labels aus`) entfernt kein Abzeichen: dafür muss die Webseite „aus“ melden, solange der Dienst läuft.

**Wiederherstellen:** `/etc/ghostnode` und aus dem Backup `labels-labels.jsonl` / `labels-definitionen.json` /
`labels-ruecknahmen.json` nach `/var/lib/ghostnode-labels/labels.jsonl` / `definitionen.json` / `ruecknahmen.json` (Besitzer `gn-labels`, Modus 0600), dann `ghostnode labels install`.
Nie den Schlüssel neu erzeugen, solange ein Protokoll da ist. Fehlende Negationen holt der Abgleich selbst nach.
Nach dem Rückspiel **nur der Webseiten-Datenbank** die drei Dateien des Dienstes **nicht** mit zurückspielen: Er kennt die Widerrufe seither und
verhindert, dass sie wieder erscheinen. Sind beide verloren, fehlen die Widerrufe seit dem Backup – betroffene Personen müssen neu abwählen.

## GhostCode (🗃️ `ghostnode code`, eigener Git-Dienst)

Eigener Git-Dienst auf [Forgejo](https://forgejo.org) 15 LTS (unveränderte offizielle Binärdatei, feste Version mit SHA-256 **und** GPG-Signatur), nur auf `127.0.0.1:18150`, davor nginx `code.<domain>` mit eigenem Zertifikat. Er ist zunächst nur ein **Spiegel**: die Quelle bleibt GitHub.

- **Voraussetzungen:** DNS `code.<domain>` (A/AAAA) auf diesen Server, mindestens **15 GB frei** (späteres Update: 2 GB), `ghostnode backup` vorher.
- **Einrichten (im Terminal!):** `ghostnode code install` (andere Adresse: `--domain=git.example.org`). Der Notfall-Admin `gn-notfall` bekommt ein Einmal-Passwort, das **nur in diesem Terminal** erscheint. Anmelden unter `https://code.<domain>/user/login`, Zwei-Faktor einrichten, eigenes Passwort setzen. Erst danach geht die Verwaltung.
- **Spiegeln:** `ghostnode code mirror add` (alle) oder `… mirror add NAME`; `mirror sync|status [NAME]`, `mirror remove NAME`. Nur die öffentlichen Repos vrc_nexus, ghostenode, node_discord, D2_Nexus, ghostsozials, mastodon, pixelfed; Abgleich alle 8 h. Gespiegelt werden Zweige, Tags und Commits – keine Releases, keine Issues.
- **Befehle:** `ghostnode code status|check|update|logs [--zeilen=N]|admin [neu]|remove [--daten-loeschen]`. Passwort oder Zwei-Faktor verloren: `ghostnode code admin neu` (weiteres Admin-Konto, altes im Browser löschen). `remove` lässt Daten und Schlüssel liegen.
- **Gesperrt (Stand E1):** Registrierung, SSH (kommt mit E2), Actions, Git-Hooks, Webhooks, Pakete, Push-Spiegel; Migrationen nur von github.com. Gäste sehen öffentliche Repos und klonen per HTTPS; Archive, Blame, Vergleiche, Verlauf, Suche und API gibt es nur angemeldet (Lastschutz gegen Crawler, keine Zugriffskontrolle).
- **Dateien:** `/etc/gn-code/app.ini` (0640 `root:gn-code`, enthält die Schlüssel – ohne sie ist die Datenbank nicht lesbar), `/etc/ghostnode/code.env` (0600: Adresse, Verwaltungs-Token), `/var/lib/ghostnode-code/work/` (Datenbank, Repos), `/opt/ghostnode/code/`.
- **Update:** `ghostnode update` bzw. `ghostnode update code` (nur wenn eingerichtet). Beim Versionswechsel wird der Datenstand kopiert; startet die neue Version nicht, gehen Programm und Daten gemeinsam zurück (Forgejo kann seine Datenbank nicht zurückstufen).
- **Backup:** `ghostnode-backup` sichert `code.db` (Datenbank), `code-daten.tar.gz` (Repos, ohne Protokolle; **Spiegel nur als Gerüst** ohne Git-Inhalte, eigene Repos vollständig), `code-spiegel.txt` (Liste der Spiegel mit Quelle) und `code-app.ini`. Das Archiv enthält Geheimnisse – age-Verschlüsselung eingerichtet lassen (`server/SECURITY.md`).
- **Bekannte Grenze:** Auf Debian 12 und Ubuntu 22.04 (git vor 2.40) kann die Code-Suche in der Weboberfläche wegen der Härtung des Dienstes (`MemoryDenyWriteExecute`) scheitern; Klonen, Spiegeln und Ansehen sind nicht betroffen.
- **Wiederherstellen:** `ghostnode code install` (legt Benutzer und Ordner an), dann `systemctl stop ghostnode-code`; aus dem Backup: `code-daten.tar.gz` nach `/var/lib/ghostnode-code/work/` entpacken, `code.db` als `work/data/forgejo.db` ablegen (vorhandene `forgejo.db-wal`/`-shm` löschen), `code-app.ini` als `/etc/gn-code/app.ini`; `chown -R gn-code:gn-code /var/lib/ghostnode-code`, `chown root:gn-code /etc/gn-code/app.ini && chmod 640 /etc/gn-code/app.ini`; `ghostnode code update`. Danach **`ghostnode code mirror sync`** – erst das holt die Inhalte der Spiegel neu von GitHub (bis dahin erscheinen sie leer oder mit Fehlern). Ist eine Quelle bei GitHub weg, gibt es ihren Inhalt nicht aus diesem Backup.
- **Unterbrochener Versionswechsel** (Stromausfall o. Ä.): `ghostnode code update` erkennt ihn (`/etc/gn-code/wechsel`) und schließt ihn ab oder geht auf den alten Stand zurück.

## GhostLive (🔴 `ghostnode ghostlive`, eigener Livestream)

Eigener Livestream auf [Owncast](https://owncast.online) (unveränderte offizielle Binärdatei, feste Version mit SHA-256; das Projekt liefert keine Signaturen), ein Kanal, Zuschauen ohne Konto. Von außen nur `https://live.<domain>/hls/…` und `/thumbnail.jpg` sowie RTMPS auf Port **1936** (eigener Dienst `ghostnode-ghostlive-rtmps` mit eigenem nginx – das Haupt-nginx bleibt davon unberührt). Chat, Föderation, Verzeichnis, Plugins und Aufzeichnung sind aus, der Dienst hat kein Netz nach außen. Bildqualität je Fenster wählbar (siehe unten), 2-s-Segmente.

- **Voraussetzungen:** DNS `live.<domain>` auf diesen Server, nginx vorne (kein Apache), mindestens **2 GB frei**, `ghostnode backup` vorher. Port 1936 gegebenenfalls auch in der Firewall des Anbieters öffnen. 1935 wird **nie** geöffnet.
- **Einrichten:** `ghostnode ghostlive install` (andere Adresse: `--host=stream.example.org`). Installiert bei Bedarf `ffmpeg` und `libnginx-mod-stream` (nie, wenn dabei nginx selbst hochgezogen würde – dann zuerst `ghostnode update server`).
- **Werksvorgaben:** Owncast startet frisch mit `abc123` und RTMP auf `0.0.0.0`. Der Erststart läuft deshalb in einem eigenen Netz- und Prozess-Namensraum (`unshare`), den sonst nichts erreicht. Vor jedem Dienststart prüft `vorstart`, dass die Datenbank eingerichtet ist, und löscht alle Stream-Schlüssel.
- **Senden über die Webseite** (`live.php`, Recht `live.stream`, nur einzeln je Konto, Zwei-Faktor): Dauer 2 (Vorgabe), 4, 8 oder 12 h; „Unbegrenzt“ sieht und bekommt nur das echte Konto der Besitzerin (nicht RootAdmin, nie „Ansicht als Rolle“). Die Seite legt nur einen Wunsch in `/run/ghostnode-ghostlive/web/soll` ab (Ordner 0730 `root:ghostnode`). Der Wächter prüft ihn mit `php tools/ghostlive.php pruefen <ID>` (als Benutzer der Webseite), öffnet das Fenster (Neustart des Dienstes, `offen` + `web-id`) und antwortet in `web-ergebnis`. Während das Fenster offen ist, fragt er bei jedem Lauf nach: Sperre, Löschung, „alle Sitzungen beenden“, Rechteentzug, Wartung, Lockdown und Not-Stopp schließen in höchstens einer Minute. „Unbegrenzt“ gilt nie allein aufgrund der Wunschdatei: Der Wächter übernimmt es nur, wenn die Prüfung `GLIVE-OK BESITZERIN:<Konto-ID> UNBEGRENZT` meldet (sonst höchstens 12 h), und fragt das bei jedem Lauf erneut (fällt die Bestätigung weg, ist das Fenster zu). Grenze dabei: Die Prüfung läuft als Benutzer der Webseite – wer die Webseite vollständig übernommen hat, kann auch diese Antwort fälschen. Den Stream-Schlüssel setzt die Webseite erst bei offenem Fenster; er wird nirgends gespeichert (Ausnahme: der feste Schlüssel, siehe unten). Meldet der Server-Teil noch einen alten Stand, lehnt die Seite Dauern über 6 h, „unbegrenzt“ und den festen Schlüssel mit „bitte ghostnode update“ ab. Ein Fenster aus dem Terminal hat Vorrang. Der **Not-Stopp der Zentrale** gilt für jede Sendung, auch aus dem Terminal: Der Wächter fragt ihn bei jedem offenen Fenster ab (`php tools/ghostlive.php stopp`) und startet den Dienst neu; ist er zweimal in Folge nicht prüfbar, schließt das Fenster ebenfalls, und `senden an` wird dann abgelehnt. `ghostnode ghostlive stop` schaltet den Dienst ganz aus.
- **Senden im Terminal:** `ghostnode ghostlive senden an [2|4|8|12|unbegrenzt] [obs|obs-klein|leistung|ausgeglichen|qualitaet]` (nur root, Vorgabe 2 h) zeigt einmal OBS-Adresse `rtmps://live.<domain>:1936/live` und Schlüssel. `senden aus` beendet (Dienst startet neu, Sender getrennt). Ohne Sendefenster liefert nginx 404. Ein Neustart des Dienstes oder Servers beendet jedes Fenster.
- **Fester Stream-Schlüssel** (nur für das echte Konto der Besitzerin bzw. root): Damit OBS nicht jedes Mal neu eingestellt werden muss. Er wird vom Server zufällig erzeugt (48 Zeichen) und liegt in `/var/lib/ghostnode-ghostlive-fest/schluessel` (0600 root) – bewusst **außerhalb von `/etc/ghostnode` und nicht im Backup**; nach einer Rückspielung neu erzeugen. Er wirkt nur, solange ein Fenster dieses Kontos (oder ein Fenster aus dem Terminal) offen ist; der Wächter setzt ihn dann in Owncast, jedes Fensterende und jeder Dienststart löschen ihn dort wieder. Fenster anderer Personen bekommen ihn nie. Terminal: `ghostnode ghostlive schluessel [status|neu|loeschen]` (`--ja`, wenn gerade ein Fenster damit offen ist). Webseite: Karte „Fester Stream-Schlüssel“ (nur sie, mit 2FA-Anmeldung): Sie legt einen Wunsch in `web/fest-soll` ab, der Wächter prüft ihn (`tools/ghostlive.php fest <ID>`) und legt den neuen Schlüssel einmal in `web/fest-neu` (0640 `root:ghostnode`) ab; die Seite zeigt ihn einmal und löscht die Datei, sonst räumt der Wächter nach 5 Minuten. Erneuern oder Löschen schließt ein Fenster, das ihn nutzt. Grenze: Die Webseite kennt das Verwaltungs-Passwort von Owncast – wer die Webseite vollständig übernommen hat, kann gesetzte Schlüssel während eines offenen Fensters auslesen; im Verdachtsfall erneuern.
- **Ohne Sender:** Jedes Fenster (auch unbegrenzt) schließt, wenn 60 Minuten lang niemand sendet; kurze Abbrüche schaden nicht.
- **Ausfallschutz:** `ghostnode-ghostlive-totmann.timer` (jede Minute, eigenes Skript `/usr/local/sbin/ghostnode-ghostlive-totmann`, ohne Webseite/PHP) schließt das Fenster und startet den Dienst neu, wenn der Wächter bei offenem Fenster länger als 5 Minuten kein Lebenszeichen (`/run/ghostnode-ghostlive/puls`, am Ende jedes Laufs) geschrieben hat. Gemessen mit `/proc/uptime`, Uhrsprünge ändern nichts. `ghostnode update` stellt um, ohne eine laufende Sendung zu beenden.
- **Letzte Grenze durch systemd:** Die Unit hat `RuntimeMaxSec=13h`. Nur für ein bestätigtes „unbegrenzt“ legt der root-Teil vor dem öffnenden Neustart `/run/systemd/system/ghostnode-ghostlive.service.d/unbegrenzt.conf` mit `RuntimeMaxSec=7d` an – **ein unbegrenztes Fenster endet also spätestens nach 7 Tagen**. Jedes andere Fensterende, jedes normale Fenster und `remove` entfernen die Datei. Beim Umstellen alter Installationen wird die Grenze nur weiter (vorher 6 h), eine laufende Sendung reißt dadurch nicht ab.
- **Eine Sperre** (`/run/ghostnode-ghostlive/.sperre`) für Wächter, `senden` und `schluessel`; Not-Stopp und `senden aus` warten höchstens 5 s. Ist die Owncast-Schnittstelle nicht abfragbar, zählt eine bestehende Verbindung zu 127.0.0.1:1935 als Sender.
- **Bildqualität** (beim Öffnen; feste Liste, root prüft den Wunsch): `obs` reicht Bild und Ton unverändert durch (Vorgabe), `obs-klein` dazu 480p, `leistung` 720p30 2500 + 480p, `ausgeglichen` 1080p30 4500 + 480p, `qualitaet` 1080p60 6000 + 480p; umgerechnet wird mit x264 `superfast`. Die 1080p-Stufen skalieren nicht (nie hochrechnen; mehr als 1080p aus OBS wird also auch so gesendet, die Seite weist darauf hin). Gemessen auf 4 Kernen Xeon 2,8 GHz (Rechenzeit, nicht unter Volllast auf der Zielmaschine): Durchreichen praktisch 0 Kerne, mit 480p 0,8, Leistung und Ausgeglichen rund 1,6, Qualität rund 2,1 von 3 erlaubten Kernen.
- **Offline-Bild:** `server/live-theme/ghostlive-offline.ts` (Quelle `tools/live-offline/`) liegt root-eigen unter `/opt/ghostnode/ghostlive/static/` und wird dem Dienst nur lesend als `static/` eingeblendet.
- **Lange Sendungen:** Videostücke im tmpfs (512 MB) räumt Owncast jede Minute auf, seine Protokolle rotieren; der Verbrauch wächst nicht mit der Sendedauer. `MemoryMax` 2 GB.
- **Grenzen:** nginx nimmt höchstens ca. 10 Mbit/s vom Sender an, der Wächter (alle 30 s) trennt über 8000 kbit/s (Angabe des Senders), beim Ablauf und im Lockdown. Zuschauer: die Startadresse selbst leitet per 302 auf `https://<domain>/live.php`, jeder andere Pfad außer Video und Vorschaubild ist 404; höchstens 24 gleichzeitige Abrufe je Adresse, 1200 gesamt, 3 MB/s je Abruf, wer 10 s nichts abnimmt, wird getrennt; je Sekunde und Adresse 20 Wiedergabelisten (Spitze 60) und 6 Videostücke (Spitze 40), Listen gesamt 400 – darüber 429. IPv6 zählt je /64. Der Zwischenspeicher für Videostücke liegt im Arbeitsspeicher (`/run/ghostnode-ghostlive-cache`, 128 MB). Bei `update` mit offenem Fenster wird der RTMPS-Dienst nur neu geladen; ein geänderter Dienst startet erst neu, wenn das Fenster endet oder durch ein neues ersetzt wird. Nach jedem Neuladen von nginx prüft das Root-Script das Fehlerprotokoll und warnt, wenn die neue Konfiguration nicht übernommen wurde. Ausgelegt für 80 Zuschauende, keine harte Grenze (ohne Cookies/JavaScript nicht zuverlässig zählbar).
- **Leitung:** Bei 80 Zuschauenden bis 660 Mbit/s – die Leitung des Servers muss das hergeben.
- **Upload bei 80 Zuschauenden:** Leistung rund 210, Ausgeglichen 370, Qualität 500 Mbit/s; „obs“ rund 80 × OBS-Bitrate (bei 6000 kbit/s 500, bei 8000 bis 660 Mbit/s).
- **Not-Stopp:** `ghostnode ghostlive stop` – Schlüssel weg, Sender getrennt, Dienst aus; bleibt aus (auch nach Neustart und `ghostnode update`) bis `ghostnode ghostlive start`.
- **Befehle:** `ghostnode ghostlive status|check|update|logs [--zeilen=N]|remove [--daten-loeschen]`.
- **Dateien:** `/etc/ghostnode/ghostlive.env` (0640, Verwaltungs-Passwort), `/etc/ghostnode/ghostlive-rtmps.conf` (vollständige Konfiguration des RTMPS-nginx), `/etc/letsencrypt/renewal-hooks/deploy/ghostnode-ghostlive.sh` (lädt nach der Verlängerung nur den RTMPS-Dienst neu), `/var/lib/ghostnode-ghostlive/` (Datenbank; HLS-Stücke im tmpfs), `/opt/ghostnode/ghostlive/`.
- **Port 1936 belegt:** nur RTMPS fällt aus, die Webseite läuft weiter; `ghostnode ghostlive status` und `check` nennen das Programm, das den Port hält. Port freigeben, dann `ghostnode ghostlive update`.
- **Update:** `ghostnode update` bzw. `ghostnode update ghostlive` (nur wenn eingerichtet). Eine laufende Sendung wird nicht abgerissen; ein Versionswechsel wartet. Startet die neue Version nicht, gehen Programm und Daten gemeinsam zurück.
- **Backup:** `ghostnode-backup` sichert nur die Einstellungen (`ghostlive.db` ohne Stream-Schlüssel), keine Videostücke.

## GhostTranslate (🌍 `ghostnode translate`, eigener Übersetzer)

[LibreTranslate](https://github.com/LibreTranslate/LibreTranslate) 1.11.0 hinter der Webseite `uebersetzer.php`: eigenes venv (Pakete mit SHA-256, kein Docker), Sprachmodelle von [Argos Translate](https://github.com/argosopentech/argospm-index) und Satzgrenzen-Modelle MiniSBD, jede Datei mit SHA-256. Nur auf `127.0.0.1:18170` (intern `18171`), **keine Domain, kein nginx, keine Firewall-Regel**.

```bash
ghostnode translate install [--dauerhaft|--bei-bedarf]  # de, en, fr; lädt ca. 450 MB Modelle + 500 MB Pakete
ghostnode translate status          # Dienst, Sprachen, DeepL-Schlüssel ja/nein
ghostnode translate check           # Inhalt der Übersetzung, nur 127.0.0.1, ohne Schlüssel nichts, Probetext in keinem Protokoll (auch Teil von „ghostnode check“)
ghostnode translate test            # Probesatz je Sprache hin und zurück, mit Zeit
ghostnode translate sprachen        # Liste mit Download- und Plattenbedarf
ghostnode translate sprachen add ja [--ja]        # zeigt vorher Platz und Speichergrenze
ghostnode translate sprachen entfernen fr [--ja]  # Englisch bleibt immer (Brücke)
ghostnode translate deepl           # DeepL-Schlüssel unsichtbar im Terminal eingeben (nie als Argument)
ghostnode translate deepl entfernen
ghostnode translate logs [--zeilen=N]
ghostnode translate remove [--ja]   # Dienst, Pakete, Modelle, Schlüssel; der DeepL-Schlüssel bleibt
```

- **Voraussetzungen:** Webseite auf diesem Server, systemd, Python 3.11–3.14, x86_64/aarch64, freier Platz für Pakete + Modelle **plus 5 GB Reserve**.
- **Start bei Bedarf** (Standard): systemd-Socket → `systemd-socket-proxyd` → Übersetzer; nach 15 Minuten Leerlauf endet er (0 MB). Fehlt `systemd-socket-proxyd` oder mit `--dauerhaft`, läuft er ständig.
- **Gemessen** (Cloud-Sandbox, 4 Kerne, de+en, **nicht** auf dem Zielserver): Kaltstart bis zur ersten Antwort 1–2 s (Dateien im Zwischenspeicher; nach einem Neustart länger), kurze Sätze 0,2–0,5 s, Arbeitsspeicher ca. 0,5 GB nach einer Richtung, 0,9 GB mit beiden. **5000 Zeichen dauern 22–25 s bei 2 Kernen** (unter Last mehr) – die Webseite wartet beim eigenen Server höchstens 100 s und meldet dann, den Text zu kürzen.
- **Speichergrenze** (`MemoryMax`): 768 MB + 2 × entpackte Modellgröße, mindestens 1,5 GB (de, en, fr: 1,8 GB). Belegt werden mit allen Modellen etwa 270 MB + 1,7 × Modellgröße (de, en, fr: ca. 1,1 GB).
- **Texte:** argostranslate würde den übersetzten Text auf Stufe INFO protokollieren. Der Starter schaltet die Protokollierung ab und leitet alle Ausgaben nach null; ins Journal kommen nur „bereit“ bzw. die Art eines Fehlers. Kein Core-Dump. Übersetzte Absätze bleiben bis zum Ende des Prozesses im Arbeitsspeicher (Zwischenspeicher von argostranslate).
- **Prüfung des Ergebnisses:** Einrichtung, `check` und `test` prüfen den Inhalt (en→de „Good morning“ muss „Morgen“ ergeben, sonst nicht leer und ohne Wortwiederholungen). Deshalb ohne `MemoryDenyWriteExecute` bei der Engine: oneDNN (AMD/ARM) erzeugt Code zur Laufzeit, ctranslate2 rechnet sonst ohne Fehlermeldung Unsinn.
- **Rückweg:** venv je Version, Starter und Python-Version; scheitert ein Wechsel, kommen Programm, Modelle und Units des alten Stands zurück und werden erneut geprüft. Nach einem Wechsel der System-Python-Version (major.minor) läuft das alte venv nicht mehr – die Meldung sagt das dann ehrlich.
- **Sprachen auf der Webseite:** Zielsprachen, die der Server nicht kann, sind bei „GhostNode-Server“ gesperrt (`GN_LIBRETRANSLATE_LANGS` in der `translate.env`, geschrieben von `ghostnode translate`). Portugiesisch (BR) nutzt das Modell `pt`.
- **Netz:** im Betrieb keins (`IPAddressDeny=any`, nur localhost). Die Telemetrie von `onnxruntime` (an Microsoft) ist abgeschaltet.
- **Zugang:** andere lokale Benutzer erreichen den Port, brauchen aber den API-Schlüssel (Feld `api_key` im JSON). `/etc/ghostnode/translate.env` (0640 `root:ghostnode`: `GN_LIBRETRANSLATE_URL`, `GN_LIBRETRANSLATE_KEY`, `GN_LIBRETRANSLATE_LANGS`, `GN_DEEPL_KEY`), `/etc/gn-translate/apikey` (0600). `/languages` und `/health` antworten ohne Schlüssel.
- **Update:** `ghostnode update` bzw. `ghostnode update translate` (nur wenn eingerichtet); übersetzt der neue Stand nicht, gilt wieder der alte. Eine neue LibreTranslate-Version kommt mit einem GhostNode-Update (neue Sperrliste); `ghostnode versionen` meldet sie nur.
- **Backup:** keines – Modelle und Pakete lassen sich neu laden, `translate.env` liegt in den Einstellungen.
- **Qualität:** de↔en gut brauchbar; Japanisch nur als Notbehelf. Alles ohne Englisch läuft über Englisch.

## GhostTTS (🔊 `ghostnode tts`, Sprachausgabe für den Vorlese-Übersetzer)

Der GhostBot liest mit `/ttts de-en` die Textnachrichten einer Person übersetzt im Sprachkanal vor. Dafür braucht er zwei eigene Dienste auf demselben Server: **GhostTranslate** (`ghostnode translate install`) und **GhostTTS**; die Wiedergabe läuft über den Musik-Dienst (Lavalink). Ohne Übersetzer geht nur Vorlesen ohne Übersetzung (`de-de`).

[piper-tts](https://github.com/OHF-voice/piper1-gpl) 1.9.2 (GPL-3.0-or-later) läuft unverändert als eigenes Programm in einem eigenen venv (Pakete mit SHA-256), davor der kleine eigene Starter `server/tts/start.py` (kein Flask). Stimmen von [rhasspy/piper-voices](https://huggingface.co/rhasspy/piper-voices), je Datei mit festem Commit und SHA-256, nur bei der Einrichtung geladen (Hugging Face: US-Anbieter, nur zum Herunterladen). Nur auf `127.0.0.1:18172` (intern `18173`), **keine Domain, kein nginx, keine Firewall-Regel**.

```bash
ghostnode tts install [--dauerhaft|--bei-bedarf]   # Stimmen de, en, fr (ca. 180 MB) + Pakete (ca. 200 MB)
ghostnode tts status | check | test
ghostnode tts stimmen                  # Liste: de en es fr it nl pl pt ru uk (je ca. 60 MB)
ghostnode tts stimmen add es it
ghostnode tts stimmen entfernen fr
ghostnode tts logs [--zeilen=N]
ghostnode tts remove [--ja]
```

- **Werte für den Bot:** `tts.env` und `translate.env` → das Script schreibt `LIBRETRANSLATE_URL`, `LIBRETRANSLATE_KEY`, `TTS_URL`, `TTS_KEY` in die `bot.env` (nur für eingerichtete Dienste) und startet den Bot bei Änderung neu. Schlüssel nie in Protokoll oder Befehlszeile.
- **Start bei Bedarf** (Standard): Socket → `systemd-socket-proxyd` → Dienst; nach 15 Minuten Leerlauf 0 MB.
- **Grenzen:** `MemoryMax` 1 GB, `CPUQuota` 200 %, niedrige Priorität (Webseite und GhostLive gehen vor), höchstens 600 Zeichen je Anfrage, eine Synthese zur Zeit, höchstens zwei Stimmen im Speicher. Zahlen und Sonderzeichen werden gesprochen ein Vielfaches ihrer Länge: Der Dienst rechnet deshalb in Stücken von höchstens 150 Lautschrift-Zeichen, kürzt Ziffernfolgen auf 12 Stellen (ab 5 Stellen einzeln gesprochen), endet nach 40 s Audio bzw. 15 s Rechenzeit und bricht ab, wenn der Aufrufer die Verbindung schließt.
- **Gemessen** (Cloud-Sandbox, auf 2 Kerne und 1 GB per cgroup begrenzt, **nicht** auf dem Zielserver): erster Satz einer Stimme 1–1,7 s; 300 Zeichen normaler Text 2,7 s (19 s Audio). Ungünstigste Fälle mit 600 Zeichen (Zahlenreihen, Telefonnummern, Sonderzeichen, Emoji, langer Satz, zwei Stimmen geladen): höchstens 7,7 s Rechenzeit, 40 s Audio, Spitze 540 MB (cgroup, samt Datei-Zwischenspeicher), kein Abbruch durch den Speicher.
- **Texte:** Protokollierung aus, Ausgaben nach null, kein Core-Dump, kein Netz (`IPAddressDeny=any`), Audio nur im Arbeitsspeicher; die Telemetrie von onnxruntime ist abgeschaltet.
- **Update/Backup:** `ghostnode update` bzw. `ghostnode update tts` (nur wenn eingerichtet); spricht der neue Stand nicht, gilt wieder der alte. Eine neue Piper-Version kommt mit einem GhostNode-Update (`ghostnode versionen` meldet sie). Gesichert werden nur die Einstellungen (`/etc/ghostnode`); Programm und Stimmen lädt `ghostnode tts install` neu.

## Feinabstimmung (PHP-FPM und MariaDB)

`ghostnode install` und jedes `ghostnode update` stellen PHP-FPM (Pool `ghostnode`) und MariaDB nach Kernen und RAM ein. Geändert wird nur, wenn sich ein Wert ändert; vorher wird geprüft (`php-fpmX.Y -t`, `mariadbd --help --verbose` bzw. `mysqld --validate-config`). Ist die neue Einstellung ungültig, bleibt der alte Stand. Sicherungen liegen daneben als `*.bak-ghostnode-<Zeit>` (die letzten 3).

- frei = RAM − System (5 %, mind. 1 GB) − andere Dienste (20 %, höchstens 3 GB) − Spielserver (50 %, nur mit Pterodactyl-/Pelican-Wings)
- MariaDB `innodb_buffer_pool_size` = min(RAM/4, frei·2/5, 16 GB), Datei `/etc/mysql/mariadb.conf.d/90-ghostnode.cnf`; wird ohne Neustart übernommen (`SET GLOBAL`), ebenso `max_connections` = PHP-Worker + 64 (mind. 151)
- PHP `pm.max_children` = (frei − Puffer)/2 ÷ Worker-Größe (gemessen, sonst 64 MB), höchstens 6 je Kern (max. 200); Reserve Kerne/2 … Kerne·2
- Beispiel 16 Kerne / 62 GB: 96 Worker (Start 20, Reserve 8–32), Puffer 15 GB, max_connections 160 (mit Wings: Puffer 9 GB)

Eigene Werte oder abschalten in `/etc/ghostnode/tune.conf` (wird beim ersten Lauf mit Beispielen angelegt): `TUNE=off`, `TUNE_PHP=off`, `TUNE_DB=off`, `PHP_MAX_CHILDREN=48`, `DB_BUFFER_POOL_MB=8192`, `TUNE_RESERVE_MB=4096` …

## Speedboost (⚡ `ghostnode tempo`)

Ergänzt die [Feinabstimmung](#feinabstimmung-php-fpm-und-mariadb) (PHP-FPM `pm.*`, MariaDB-Puffer – die bleibt, wie sie ist) um das, was dort nicht liegt. Alles ist **aus**, bis du es einschaltest; jeder Punkt hat Prüfung, Anwenden und Rückbau.

```bash
ghostnode tempo check           # nur messen (ändert nichts) + Liste „Das bremst bei dir“ mit den passenden Befehlen
ghostnode tempo status          # welche Punkte sind an
ghostnode tempo an              # alle sechs · einzeln: ghostnode tempo an brotli bbr   (Name oder Nummer)
ghostnode tempo aus [punkt…]    # nimmt Dateien/Einstellungen zurück
ghostnode tempo reset           # OPcache von Hand zurücksetzen (PHP-FPM neu laden), z. B. nach einer Hand-Änderung am Code
```

`ghostnode install`/`update` wenden die eingeschalteten Punkte erneut an (idempotent; ein Dienst wird nur neu geladen, wenn sich seine Datei wirklich geändert hat). Einstellungen: `/etc/ghostnode/tempo.conf` (nur `KEY=on|off`/Zahlen, wird nie als Script ausgeführt; `TEMPO=off` schaltet alles ab).

| Nr | Punkt | Schreibt | Hinweise |
|---|---|---|---|
| 1 | `opcache` | `/etc/php/<ver>/fpm/conf.d/90-ghostnode-tempo.ini` (Größe nach RAM: 128–512 MB, Strings 16–32 MB, `max_accelerated_files` = 2 × PHP-Dateien, mind. 20000) + Block `; >>> ghostnode-tempo` im Pool `ghostnode` | **Schnelle Stufe (Standard):** im Pool `validate_timestamps=0` – nur dieser Pool (Panel/Roundcube bleiben unberührt). Absicherung: `ghostnode update` lädt PHP-FPM neu, sobald eine `.php`-Datei der Webseite jünger ist als der letzte Reset (direkt nach dem Code-Update und am Ende des Updates; Marke `/var/lib/ghostnode/tempo/opcache.stamp`). Wer Dateien von Hand ändert: `ghostnode tempo reset`. **Sichere Stufe:** `TEMPO_OPCACHE_VALIDATE=on` → Prüfung alle 60 s, kein Reset nötig. JIT aus (`TEMPO_JIT=on` → tracing, 64 MB). `TEMPO_OPCACHE_MB=…` übersteuert die Größe |
| 2 | `bbr` | `/etc/sysctl.d/90-ghostnode-tempo.conf`: `default_qdisc=fq`, `tcp_congestion_control=bbr`, `tcp_fastopen=3`, `tcp_mtu_probing=1` | nur mit Kernel-Unterstützung (`tcp_bbr` in `tcp_available_congestion_control`, sonst Modul laden); in Containern/VPS ohne eigenen Kernel übersprungen; nie `ip_forward`/Bridge (Docker, Pelican, Mastodon unberührt); „aus“ stellt die alten Werte wieder her |
| 3 | `brotli` | Pakete `libnginx-mod-http-brotli-filter` (+ `-static`, wenn vorhanden), `/etc/nginx/conf.d/90-ghostnode-tempo-brotli.conf` (Stufe 5, gleiche MIME-Typen wie die vorhandene gzip-Konfiguration, gzip bleibt), in den von uns erzeugten nginx-Server-Blöcken `proxy_set_header Accept-Encoding "";` | der Zeilenzusatz ist nötig, weil sonst Apache schon gzip liefert und nginx nie Brotli sieht (`nginx_site` schreibt ihn bei bestehender Brotli-Datei selbst weiter). `nginx -t` vor jedem Reload, bei Fehler werden Datei **und** Server-Blöcke zurückgesetzt. Übersprungen, wenn das Paket fehlt oder nginx nicht aus der Ubuntu/Debian-Quelle stammt |
| 4 | `mastodon` | nur mit `ghostnode mastodon`: `WEB_CONCURRENCY`, `MAX_THREADS`, `SIDEKIQ_CONCURRENCY`, `DB_POOL` in `/etc/ghostnode/mastodon.env` (über `mstdn_env_put`) | konservativ nach RAM/Kernen (Puma ≤ 3 Prozesse, Sidekiq 5–20 (`SIDEKIQ_CONCURRENCY`), `DB_POOL` ≥ Threads, unter PostgreSQL-100-Verbindungen); von Hand gesetzte Werte bleiben; danach nur `web` + `sidekiq` neu erstellt |
| 5 | `zram` | Paket `systemd-zram-generator`, `/etc/systemd/zram-generator.conf` (`min(ram / 2, 4096)`, zstd), `/etc/sysctl.d/90-ghostnode-tempo-zram.conf` (`vm.swappiness = 100`) | nur bei < 16 GB RAM oder ohne Swap; Platten-Swap wird nie angefasst; keine Container/OpenVZ; fremde `zram-generator.conf` bleibt |
| 6 | `slowlog` | im Pool `request_slowlog_timeout = 2s` + `slowlog = /var/log/ghostnode-php-slow.log`; `/etc/mysql/mariadb.conf.d/91-ghostnode-tempo.cnf` (`slow_query_log`, `long_query_time = 1`, ohne Neustart per `SET GLOBAL`); `/etc/logrotate.d/ghostnode-tempo` (7 Tage) | MariaDB-Teil nur mit lokaler MariaDB/MySQL |

PHP-FPM-Änderungen (1 + 6) werden mit `php-fpmX.Y -t` geprüft; bei Fehler bleibt der alte Stand, bei einem Reload-Fehler kommt er zurück. Live-OPcache-Werte (Trefferquote, Neustarts) liest `check` nur über den FPM-Socket mit `cgi-fcgi` (`apt install libfcgi-bin`); ohne das zeigt es die gesetzten Werte. `check` testet außerdem HTTP/2 und Brotli live gegen die eigene Domain.

## Anmeldebild (🪧 `ghostnode motd`)

Statt Ubuntus Werbung (Hilfetext, Neuigkeiten, ESM/Pro, Landscape) zeigt jede SSH-Anmeldung ein kompaktes GhostNode-Bild (höchstens ~25 Zeilen):
Kopf (Host, Domain, installierter Webseiten-Commit mit Datum), **Warnungen zuerst** (Not-Aus/Panik, Wartungsmodus, `update-sperre`, letztes Backup
älter als 26 h oder fehlgeschlagen, Platte `/` über 85 %, Neustart nötig), **Dienste** mit ✔/✖ (nginx, apache2, php-fpm, mariadb, Bot, Live,
HypeRate, Mastodon samt Containern, Mailcow, Wings, Mumble – nur, was installiert ist), Last/RAM/Platte/Laufzeit, offene Updates (davon
Sicherheit), letztes Backup (Zeit + Größe), fail2ban und die Schnellbefehle.

```bash
ghostnode motd              # status: an/aus, welche Ubuntu-Skripte abgeschaltet sind
ghostnode motd vorschau     # so sieht die Anmeldung jetzt aus (Farben nur im Terminal)
ghostnode motd farbe aus    # Farben beim Login aus (an = Standard; NO_COLOR schaltet sie immer aus)
ghostnode motd aus          # Ubuntus Bild genau wie vorher; install/update lassen es dann aus
ghostnode motd an           # wieder einschalten
```

- **Standard an:** `ghostnode install` und `update` richten es idempotent ein – außer es wurde mit `motd aus` abgewählt (`MOTD_AUS='1'` in `/etc/ghostnode/motd.conf`).
- **Datei:** `/etc/update-motd.d/05-ghostnode` (root:root 0755, Quelle `server/libexec/ghostnode-motd.py`, Python 3 aus dem Basissystem).
- **Ubuntu:** `00-header`, `10-help-text`, `50-motd-news`, `50-landscape-sysinfo`, `*esm*`, `*ubuntu-pro*`, `80-livepatch`, `91-contract-ux-info`, `*workshop*`, `90-updates-available`
  werden **nie gelöscht**, nur ohne Ausführrecht (`chmod a-x`); die alten Rechte stehen in `/etc/ghostnode/motd.state` (0600). `/etc/default/motd-news` bekommt
  `ENABLED=0` (Kopie der Datei: `/etc/ghostnode/motd-news.orig`). `98-reboot-required` und alles andere bleiben unberührt (die Update-Zahl zeigt das GhostNode-Bild selbst). `aus`
  stellt Rechte und Datei wieder her und entfernt das GhostNode-Bild.
- **Nur lesen, nie das Netz:** das Programm liest Dateien (`/proc`, `/etc/ghostnode/setup.conf` nur den Wert `DOMAIN`, `/var/lib/ghostnode/status.json` des Agents,
  `/var/lib/update-notifier/updates-available`, Backup-Ordner) und fragt `systemctl is-active` – kein PHP, keine Datenbank, kein `git`, keine Geheimnisse.
  Zwischenspeicher älter als 15 min (status.json) bzw. 30 min (safety.json) und nicht root-eigene Dateien werden ignoriert. Gesamtzeit höchstens 5 s
  (Alarm), Ende immer mit Code 0 – die Anmeldung scheitert nie daran.
- **Not-Aus/Wartung:** stehen nur in der Webseiten-Datenbank; der Root-Agent liest sie ohnehin (eine PHP-Abfrage als Web-Benutzer, gemeinsam mit der Update-Sperre,
  `upd_web_state`) und schreibt sie höchstens alle 4 min als `/var/lib/ghostnode/safety.json` (root:Web-Gruppe 0640, nur `panik`/`wartung`). Die Warnung
  „Update-Freigabe gesperrt“ kommt von `/etc/ghostnode/update-sperre` (aufheben: `ghostnode freigabe sperre aus`).
- **Farben** (Cyan/Gold) sind Standard, auch beim Login über `pam_motd`; aus mit `NO_COLOR`, `MOTD_FARBE='0'` in `/etc/ghostnode/motd.conf` oder `ghostnode motd farbe aus`.
  `vorschau` folgt der Einstellung, entfernt die Farben aber, wenn die Ausgabe kein Terminal ist.
- Tests: `tools/tests/motd_root_test.sh` (läuft mit `server_root_test.sh`), alles in einem Wegwerf-Ordner.

## Video-Hilfe der 18+-Prüfung (🎥 `ghostnode videocheck`)

Pflicht-Video der Ausweis-Prüfung (`alter18.php`, Zentrale → 🪪 Ausweis-Prüfung; ohne diesen Dienst ist der Ausweis-Weg geschlossen): wertet 10–20 Einzelbilder einer ca. 7-Sekunden-Aufnahme
**lokal** aus – drei Kopfbewegungen nach Zufallsaufgabe und vom Server vorgegebenen Zeitfenstern („Aufgabe erfüllt“, nur Hinweis), Gesichtsabgleich mit dem Passbild (SFace), Alter aus dem
Geburtsdatum (Tesseract, MRZ mit Prüfziffern). Nur eine Hilfe: Verified 18+ vergibt weiter nur die Besitzerin.

```bash
ghostnode videocheck          # status: Modelle (SHA-256), Python-Umgebung, Tesseract, Socket
ghostnode videocheck test     # Selbsttest über den Socket als Web-Benutzer
ghostnode videocheck aus      # Dienst aus → Ausweis-Weg geschlossen (nur VRChat); install/update lassen es aus
ghostnode videocheck an       # wieder einrichten
```

- **Standard an:** `install` und `update` richten es ein (Rolle mit Webseite, systemd). Fehler brechen das Update nie ab.
- **Dienst:** Socket `/run/ghostnode-videocheck.sock` (root:Web-Gruppe 0660, `Accept=yes`, höchstens 2 gleichzeitig) → je Anfrage
  `ghostnode-videocheck@…service` als `gn-videocheck`: kein Netz (`PrivateNetwork`, `IPAddressDeny=any`, `RestrictAddressFamilies=none` ab
  systemd 249, sonst AF_UNIX), nichts beschreibbar (`ProtectSystem=strict`, `LimitFSIZE=0`), `PrivateTmp`, `NoNewPrivileges`, keine Rechte,
  `MemoryMax=1G`, 90 s, nicht „dumpable“, keine Core-Dumps; kein Zugriff auf `/etc/ghostnode`, `/run/mysqld`, `/run/php`, die Webseite.
- **Python-Version:** die Umgebung trägt einen Stempel (Paketliste + Python-Version); nach einem Distributions-Upgrade baut `update` sie neu,
  `status`/`test` melden eine Abweichung.
- **Dateien:** `/opt/ghostnode/videocheck/` (root, nur lesbar): `venv/` (numpy + opencv-python-headless, Hash je Wheel aus
  `server/videocheck/requirements.txt`), `models/` (YuNet + SFace aus opencv_zoo, Commit + SHA-256 fest), `ghostnode-videocheck.py`.
  Pakete aus apt: `python3-venv`, `tesseract-ocr`, `tesseract-ocr-deu`, `tesseract-ocr-eng`. Einmalige Downloads: PyPI und GitHub (Modelle).
- **Apache:** `Permissions-Policy` erlaubt die Kamera nur für `/alter18.php` (vorhandene Einrichtungen werden beim Update umgestellt,
  `apachectl configtest` + Rückbau). Enthält die Apache-Datei gar keine `Permissions-Policy`, ist nichts zu tun (die Webseite setzt den Kopf selbst).
- **Daten:** Bilder liegen nur verschlüsselt in `data/idcheck` (nicht im Backup) und werden mit der Ausweis-Kopie gelöscht.
  Datenschutz: `datenschutz.php#ausweis-video`, Folgenabschätzung: `docs/dsfa-videocheck.md`.
- Tests: `tools/tests/videocheck_root_test.sh` (mit `server_root_test.sh`), `tools/tests/videocheck_py_test.py`, `tools/tests/videocheck_test.php`.

## Alte MySQL einmalig übernehmen

Beim `install` fragt das Script nach einer alten MySQL (z. B. Plesk), also nach Adresse, Port, Datenbank, Benutzer und Passwort. Dann:
1. Es sichert die alte Datenbank als `/var/backups/ghostnode/alte-mysql-….sql.gz`.
2. Es spielt sie einmalig in die neue MariaDB ein, mit Sicherung vorher und automatischem Rückweg bei Fehlern.

Den früheren Spiegel (jede Nacht die neue Datenbank in die alte MySQL) gibt es nicht mehr (Besitzerin 2026-12-08: die alte MySQL ist abgeschaltet). Stattdessen enthält jedes Backup eine **SQLite-Kopie der Webseite** (siehe „SQLite-Kopie im Backup“). Eine alte Einstellung `OLD_DB_MIRROR=1` wird ignoriert; `ghostnode update` sagt das einmal.

Später geht das mit: `… olddb` (erneut versuchen), `… olddb --force` (neu holen), `… olddb --neu` (Zugang ändern).

In Plesk muss beim Datenbank-Benutzer der Fernzugriff erlaubt sein, entweder von der IP des neuen Servers oder von „beliebig“.

## Aufbewahrung der Protokolle und Daten (Datenschutz)

`ghostnode update` legt an (eigene, schon vorhandene Werte bleiben):

- `/etc/logrotate.d/ghostnode-nginx`: `/var/log/nginx/ghostnode-*.log` täglich, 14 Tage, komprimiert (logrotate ≥ 3.21).
- Mastodon (`mastodon.env`): `IP_RETENTION_PERIOD` und `SESSION_RETENTION_PERIOD` = 7776000 (90 Tage).
- Nextcloud: `log_rotate_size` 10 MB. Löschfristen (`trashbin_retention_obligation` `30, 60`, `versions_retention_obligation` `auto, 180`) von selbst nur bei
  Neuinstallation; im Bestand erst mit `ghostnode nextcloud aufbewahrung einrichten` (zeigt vorher Anzahl/Größe, fragt nach), `… aus` nimmt sie zurück.
- GhostChat: siehe „GhostChat: Löschfristen“.
- Pixelfed hat keine Einstellung für IP-Fristen; Sitzungen löscht es selbst nach 3 Monaten (`gc:sessions`).

Ohne gültigen age-Schlüssel läuft das Backup weiter, aber unverschlüsselt; `ghostnode check` und `ghostnode bericht` warnen mit den Befehlen zum Einrichten.

## SQLite-Kopie im Backup

Jedes Backup (täglich und `ghostnode backup`) enthält zusätzlich zum MariaDB-Dump (`datenbank.sql.gz`) die ganze Webseiten-Datenbank als **SQLite-Dateien** unter `datenbank-sqlite/webseite/` – im selben Archiv, also mit age verschlüsselt, genauso lange aufbewahrt (14 Tage bzw. `backup einstellen`) und in der Cloud-Kopie dabei.

- **Wie:** `ghostnode-backup` ruft als Web-Benutzer `php tools/db.php export-sqlite <neuer Ordner>` auf. Das liest den Zugang selbst aus `data/config.php` (kein Passwort auf der Kommandozeile), schaltet **nie** um, überschreibt nie einen vorhandenen Ordner und baut in einem Nachbarordner, der erst nach der Prüfung umbenannt wird. Je Modul eine Datei `db/<modul>_<zufall>.sqlite` mit dem Schema der Webseite (eigene Migrationen) und festem Stand (MariaDB: `START TRANSACTION WITH CONSISTENT SNAPSHOT` je Modul; im SQLite-Modus `VACUUM INTO` statt die lebende Datei zu kopieren), dazu die JSON-Dokumente (`json/`, `archive/`) und `LIESMICH.txt`. Geprüft: `PRAGMA integrity_check` und Zeilen je Tabelle gleich der Quelle; Tabellen/Spalten, die das Schema nicht kennt, kommen ohne Typ mit.
- **Fehler:** das Backup wird trotzdem gespeichert, Rückgabe **3** = „nur die SQLite-Kopie fehlt“ (Grund in der Ausgabe bzw. `/var/log/ghostnode-cron.log`; Zentrale: gelb). Updates und die Cloud-Kopie laufen weiter.
- **Nur die Webseite:** andere Datenbanken (Gameserver-Panel/Pelican, Mailcow, Mastodon/PostgreSQL) bleiben bei ihrem eigenen Dump – ein allgemeines Umschreiben fremder Schemata nach SQLite wäre nicht sicher (Typen, Indizes, Fremdschlüssel, eigene Migrationen der Programme).

**Notfall: Webseite aus der SQLite-Kopie starten** (z. B. wenn MariaDB nicht mehr startet und der Dump sich nicht einspielen lässt):

```bash
# auf dem eigenen Rechner entschlüsseln (siehe unten), dann den Ordner datenbank-sqlite/webseite auf den Server kopieren
cd /var/www/ghostnode
mv data/db "data/db.alt-$(date +%Y%m%d-%H%M)"              # alte SQLite-Dateien beiseite (nie löschen)
cp -a /root/webseite/db data/db                             # db/<modul>_<zufall>.sqlite
cp -a /root/webseite/json /root/webseite/archive data/ 2>/dev/null || true   # JSON-Dokumente (im SQLite-Modus Dateien)
chown -R ghostnode: data/db data/json data/archive; chmod 0600 data/db/*.sqlite
runuser -u ghostnode -- php tools/db.php use sqlite         # nur umschalten, nichts kopieren
runuser -u ghostnode -- php tools/db.php check               # alles „OK“?
```

Zurück auf MariaDB, sobald sie wieder läuft: `php tools/db.php use mysql` (Stand von vor dem Ausfall) oder mit den inzwischen geänderten Daten `php tools/db.php to-mysql` (kopiert SQLite → MariaDB und schaltet um).

## Cloud-Kopie der Backups (optional)

Das tägliche Backup bleibt zuerst auf dem Server (`/var/backups/ghostnode`). Auf Wunsch kommt eine zweite Kopie in eine oder **mehrere** Clouds (ab 9.6, z. B. Google Drive **und** Hetzner Object Storage) – damit ist es auch dann noch da, wenn der Server selbst ausfällt. Ohne `ghostnode cloud einrichten` ändert sich nichts.

```bash
ghostnode cloud ziele                # alle Ziele: an/aus, Typ, Zugang:Ordner, behalten, letzter Erfolg, Anzahl/Größe in der Cloud
ghostnode cloud einrichten [NAME]    # nur im Terminal: rclone installieren, Zugang anlegen (rclone config), Ziel NAME neu anlegen oder ändern, Test
ghostnode cloud status [NAME]        # je Ziel: an/aus, Typ (drive, s3 …), Object Lock, letzter Lauf/Erfolg – nie Tokens, Schlüssel oder client_id
ghostnode cloud test [NAME]          # kleine Testdatei hochladen, zurücklesen, löschen
ghostnode cloud jetzt [NAME]         # neuestes Backup sofort hochladen
ghostnode cloud liste [NAME]         # Backups in der Cloud (Name, Größe, Datum)
ghostnode cloud aus [NAME]           # ausschalten (Zugang bleibt); „aus --zugang-loeschen“ (ohne NAME) löscht auch rclone.conf (mit Bestätigung)
ghostnode cloud an [NAME]            # wieder einschalten
ghostnode cloud entfernen NAME [--zugang-loeschen]   # mit Bestätigung: Ziel nicht mehr beschicken (Datei wird nur umbenannt); --zugang-loeschen löscht auch seinen Zugang + SSH-Schlüssel (nur wenn kein anderes Ziel ihn nutzt)
ghostnode cloud neu NAME --typ=sftp --host=uNNNNN.your-storagebox.de --benutzer=uNNNNN [--port=23] [--dir=…] [--keep=TAGE] [--bwlimit=…]
                                     # Storage Box/SFTP ohne Browser: eigener ed25519-Schlüssel (/etc/ghostnode/cloud-keys/NAME, 0600), Host-Schlüssel gepinnt; startet aus
ghostnode cloud neu NAME --typ=s3 --endpoint=fsn1.your-objectstorage.com [--region=fsn1] [--lock=TAGE] [--dir=bucket/ordner] …
                                     # S3: Zugang verdeckt im Terminal (oder --zugang-stdin) → nur rclone.conf (Zugang gn-NAME); nach bestandenem Test an
ghostnode cloud aendern NAME [--dir=…] [--keep=TAGE] [--bwlimit=10M|-] [--lock=TAGE] [--an|--aus]   # nur diese Einstellungen, gleiche Prüfung wie „einrichten“
ghostnode backup einstellen [--tage=N] [--zeit=HH:MM]   # Aufbewahrung (3–365 Tage, /etc/ghostnode/backup.conf) und Uhrzeit des täglichen Backups (Cron-Zeile)
ghostnode backup einstellen --nur-cloud=an|aus   # lokal nur das neueste Archiv (siehe „Archive nur in der Cloud“)
ghostnode backup aufraeumen [--ja]   # ältere lokale Archive mit nachgewiesener Kopie löschen (zeigt erst Liste und Platz)
ghostnode backup pruefen             # neuestes Archiv prüfen: echte Datei, Größe, age-Kopf (Empfänger + MAC), Vergleich mit dem vorigen – nie entschlüsseln
```

Ohne `NAME` gelten `status`, `test`, `jetzt`, `liste`, `an` und `aus` für **alle** Ziele.

- **Aus der Zentrale (💾 Backup):** alles oben außer „einrichten“ für Google Drive/OneDrive/Dropbox (Browser-Anmeldung) geht auch in der Webseite – als Auftrag an den Root-Agent (RootAdmin, ggf. Server-Code). Neue Zugänge anlegen und Zugänge löschen brauchen dort immer Passwort + 2FA; „neu“ und „alle Zugänge löschen“ nimmt der Agent nur mit eingerichtetem Server-Code (`ghostnode agent-2fa`) an. Ein S3-Zugang geht dabei nie im Klartext durch die Auftragsdatei: die Webseite verschlüsselt ihn (RSA-OAEP, 4096 Bit) an den öffentlichen Schlüssel des Agents (`/etc/ghostnode/agent-seal.key`, 0600 root, wird vom Agent selbst erzeugt), gebunden an Auftrag, Ziel und Zeit; der Agent gibt ihn nur über stdin an `ghostnode cloud neu … --zugang-stdin`. Die Webseite speichert und protokolliert ihn nie.
- **Mehrere Ziele:** je Ziel eine Datei `/etc/ghostnode/cloud.d/<name>.conf` (eigener Ordner/Bucket, Aufbewahrungstage, Bandbreite, Object Lock) und ein eigenes Ergebnis `/var/lib/ghostnode/cloud.d/<name>.status` (letzter Lauf, letzter Erfolg, Anzahl und Gesamtgröße in der Cloud, Art des Google-Clients). Jedes Ziel läuft für sich – fällt eins aus, bekommen die anderen das Backup trotzdem; der Gesamtcode ist der höchste der Ziele. Namen: Buchstaben, Ziffern, `_`, `-` (höchstens 32 Zeichen).
- **Übernahme (Update auf 9.6):** eine bestehende Einrichtung (`/etc/ghostnode/cloud.conf`) wird beim ersten `ghostnode update` (oder beim ersten Aufruf von `ghostnode cloud`/dem täglichen Upload) automatisch zu Ziel **„1“** – Einstellungen und letztes Ergebnis werden übernommen, die alte Datei bleibt als `cloud.conf.vor-9.6` liegen. Keine Neueinrichtung nötig.
- **Nur verschlüsselt:** hochgeladen wird ausschließlich `ghostnode-*.tar.age` (age an die öffentlichen Schlüssel in `/etc/ghostnode/backup-recipients.txt`, siehe `server/SECURITY.md`); die Datei muss außerdem mit einem age-Kopf beginnen. Ist das neueste Backup unverschlüsselt (`.tar`), wird **nichts** hochgeladen und `status`/`check` warnen. Der private Schlüssel liegt nie auf dem Server – ein Zugriff auf die Cloud allein reicht also nicht zum Lesen.
- **Täglich:** `ghostnode-backup` (03:17) ruft nach einem erfolgreichen Backup (Code 0, oder 3 = nur die SQLite-Kopie der Webseite fehlte) `/usr/local/sbin/ghostnode-cloud-upload` auf; das lädt in jedes eingeschaltete Ziel: `rclone copyto --immutable` (eine vorhandene Datei gleichen Namens wird nie überschrieben), danach Vergleich der Größe in der Cloud. Ein Fehler der Cloud-Kopie ändert den Code des Backups nicht; er steht im Ergebnis des Ziels und im Admin-Bereich (🖥 Server → Backups, Tabelle je Ziel), `ghostnode check` warnt je Ziel, wenn der letzte Erfolg älter als 2 Tage ist. Die Aktion „Backup“ im Admin-Bereich darf dafür bis zu 2 Stunden laufen.
- **Zeitgrenze:** je Ziel darf das Hochladen 1 Stunde plus 1 Sekunde je MiB dauern (15 GB: gut 5 Stunden; bei kleinerer Bandbreiten-Grenze entsprechend länger), Abfragen und Löschen 5 Minuten. Danach wird rclone beendet, das Ziel meldet „Zeitüberschreitung“ und die anderen Ziele laufen weiter. Alle Ziele zusammen haben höchstens 3,5 Stunden (`CLOUD_TOTAL_TIMEOUT`), damit ein Backup aus der Zentrale nicht in deren 5-Stunden-Grenze läuft – bei stark begrenzter Bandbreite reicht das für sehr große Archive nicht.
- **Aufräumen (Aufbewahrung in Tagen):** `CLOUD_KEEP` (Standard 14) zählt **Tage**. In jedem Ziel bleibt je Kalendertag (Datum im Namen) das letzte **vollständige** Backup, für die neuesten `CLOUD_KEEP` Tage mit Backup; dazu immer die 3 neuesten. Für einen Tag ohne vollständiges bleibt das letzte unvollständige. So verdrängen viele Backups an einem Tag die älteren Tage nicht. Gelöscht werden nur `ghostnode-JJJJ-MM-TT_HHMM[-unvollstaendig].tar.age`; anders benannte Dateien und Unterordner fasst das Script nie an. Zwei Ziele sollten nicht denselben Ordner nutzen (`einrichten` warnt).
- **Unvollständige Backups:** schlägt ein Teil-Backup fehl (Code 4), heißt das Archiv `…-unvollstaendig.tar.age`. Weder die Tage-Grenze auf dem Server noch das Aufräumen im Ziel entfernen dafür das letzte vollständige.
- **S3 Object Lock** (`CLOUD_LOCK_DAYS`, fragt `einrichten` bei `s3`/`b2`): gelöschte oder überschriebene Backups lassen sich dann auch mit gestohlenem Zugang nicht vernichten. Das Script löscht nie ein Backup, das jünger als Sperrtage + 1 ist oder dessen Alter es nicht sicher kennt – solche bleiben über `CLOUD_KEEP` hinaus liegen. Object Lock beim **Anlegen** des Buckets einschalten (Versionierung ist dann an, Standard-Aufbewahrung z. B. „Compliance, 30 Tage“) und dieselbe Zahl als Sperrtage eintragen. Weil Löschen bei Versionierung nur eine Lösch-Markierung setzt, im Bucket eine **Lebenszyklus-Regel** anlegen, die nicht aktuelle Versionen nach Sperrtage + 1 Tagen endgültig entfernt (sonst wächst der Speicher).
- **Anbieter:** alles, was rclone kann – Google Drive (`drive`), OneDrive (`onedrive`), Dropbox (`dropbox`), S3-kompatibel (`s3`: Hetzner Object Storage, Backblaze B2, Wasabi …), `b2`, Hetzner Storage Box (`sftp`). Für S3/B2 einen Schlüssel nur für den einen Bucket anlegen.
  - **Google Drive – eigener Client (wichtig):** die Standard-client_id von rclone wird 2026 abgeschaltet; `status`, `check`, der Upload und der Admin-Bereich warnen, solange ein Drive-Ziel sie nutzt (der Wert selbst wird nie angezeigt). So geht es: Google Cloud Console → neues Projekt → „Google Drive API“ aktivieren → OAuth-Zustimmungsbildschirm „Extern“, Bereich `…/auth/drive.file`, **App veröffentlichen** (sonst laufen Tokens nach 7 Tagen ab) → Anmeldedaten → OAuth-Client-ID, Typ **Desktop-App**. In `rclone config` `client_id` und `client_secret` eintragen, `scope = drive.file` (rclone sieht nur die eigenen Dateien). Bei „Use web browser to automatically authenticate?“ `n` wählen, auf dem eigenen PC `rclone authorize "drive" "CLIENT_ID" "CLIENT_SECRET"` ausführen und den Token-Block im Server-Terminal einfügen. Ein vorhandenes Ziel umstellen: `rclone --config /etc/ghostnode/rclone.conf config` → Zugang bearbeiten, dann `ghostnode cloud einrichten NAME`.
  - **OneDrive/Dropbox:** genauso mit `rclone authorize "onedrive"` bzw. `"dropbox"`.
  - **Hetzner Object Storage (S3):** Typ `s3`, Provider **„Hetzner“** (fehlt er in der Liste der festen rclone-Version: **„Other“**), Endpoint `<region>.your-objectstorage.com` (z. B. `fsn1`), Zugangsschlüssel aus der Hetzner Console nur für diesen Bucket, Ordner `bucket/ghostnode-backups`.
  - **Hetzner Storage Box:** Typ `sftp`, Host `uNNNNN.your-storagebox.de`, **Port 23**, Benutzer `uNNNNN`, SSH-Schlüssel statt Passwort. Den öffentlichen Schlüssel von root einmal hinterlegen: `ssh-copy-id -p 23 -s uNNNNN@uNNNNN.your-storagebox.de` (`-s` = über SFTP, weil die Storage Box keine Shell hat); in rclone `key_file = /root/.ssh/id_ed25519`.
- **Dateien:** Zugang `/etc/ghostnode/rclone.conf` (0600, nur root – enthält Tokens/Schlüssel, für alle Ziele gemeinsam), Einstellungen je Ziel `/etc/ghostnode/cloud.d/<name>.conf` (0640, ohne Geheimnisse: `CLOUD_ENABLED`, `CLOUD_REMOTE` = rclone-Zugang, `CLOUD_TYPE`, `CLOUD_DIR` = `ghostnode-backups`, `CLOUD_KEEP` = 14, `CLOUD_BWLIMIT` – leer = unbegrenzt, z. B. `10M` oder `4M:20M` für hoch:runter –, `CLOUD_LOCK_DAYS` = 0). Alles liegt im Backup (`einstellungen.tar.gz`) – verschlüsselt.
- **Version:** rclone wird als feste Version aus der offiziellen GitHub-Veröffentlichung geladen und per SHA-256 geprüft (`RCLONE_VERSION`, `RCLONE_SHA256_AMD64/ARM64` oben im Script; bei falscher Prüfsumme bleibt alles, wie es war). Nicht das Debian-Paket – das ist für die Änderungen bei Google Drive zu alt. `ghostnode update` hält die feste Version, solange mindestens ein Ziel an ist.

### Archive nur in der Cloud (S3, Storage Box …)

Die Archive sind groß; 14 Tage davon füllen die Platte. Mit `ghostnode backup einstellen --nur-cloud=an` bleibt auf dem Server nur das **neueste** Archiv (für schnelles Zurückspielen, die Platzprüfung und `backup pruefen`). Voraussetzung: mindestens ein eingeschaltetes Cloud-Ziel und ein age-Schlüssel – sonst wird nichts geändert. Vorgabe ist `aus`; `--nur-cloud=aus` stellt das bisherige Verhalten wieder her (schon gelöschte lokale Archive kommen nicht zurück, sie liegen im Ziel).

**Ablauf** nach jedem Backup-Lauf, unter derselben Sperre:

1. Das neue Archiv wird hochgeladen und im Ziel die Größe verglichen (wie bisher); danach räumt das Ziel auf die neuesten `CLOUD_KEEP` auf. Nach jedem gelungenen Ziel folgt gleich Schritt 2, damit ein hängendes weiteres Ziel das Aufräumen nicht verhindert.
2. Jedes eingeschaltete Ziel wird **frisch** abgefragt (höchstens 5 Minuten). Ein älteres lokales Archiv wird nur gelöscht, wenn ein Ziel es mit **demselben Namen und genau derselben Größe** hat **und** dasselbe Ziel auch das neueste Archiv so hat.
3. Ein Ziel, das sich nicht abfragen lässt, zählt als „kein Nachweis“ (Warnung, die anderen Ziele gelten weiter). Ist das neueste Archiv nirgends nachgewiesen oder unverschlüsselt, oder war das Backup unvollständig (Code 4): **nichts** wird gelöscht, eine Warnung steht im Protokoll.

Gelöscht werden ausschließlich echte Dateien `ghostnode-JJJJ-MM-TT_HHMM.tar.age`. Andere Dateien im Ordner (`alte-mysql-*`, `vor-umzug-*`, `pelican-code-*`, unverschlüsselte `.tar`, Pixelfed-/Matrix-Backups) und Links bleiben unberührt.

- **Archive ohne Kopie** (z. B. ältere, die nie hochgeladen wurden, oder wenn das Hochladen dauerhaft scheitert) bleiben, bis die normale Tage-Grenze (`--tage`, Vorgabe 14) sie nach einem erfolgreichen Backup löscht. Das neueste Archiv bleibt immer. `ghostnode backup aufraeumen` nennt sie einzeln.
- **Die eigentliche Aufbewahrung ist jetzt `CLOUD_KEEP`** im Ziel – in **Tagen** (je Tag das letzte vollständige Backup, immer die 3 neuesten). Ändern: `ghostnode cloud aendern NAME --keep=30`; dabei Platz bzw. Kosten im Ziel beachten (etwa Tage × Archivgröße).
- **Reihenfolge und Reste:** das Ziel, das am längsten kein Archiv bekam, kommt zuerst, und die 3,5 Stunden werden unter den verbleibenden Zielen geteilt. Reste abgebrochener Uploads (`ghostnode-….tar.age[.xxxxxxxx].partial`, älter als 1 Tag) räumt das Script weg. Archive mit Datum in der Zukunft werden gemeldet, weder gezählt noch gelöscht.
- **Plötzlich viel kleiner:** ist das neue Archiv weniger als halb so groß wie das letzte vollständige, wird weder lokal (auch nicht nach der Tage-Grenze) noch im Ziel etwas gelöscht; `backup pruefen` läuft nach jedem Backup von selbst, die Zentrale und `ghostnode check` warnen. War die Verkleinerung gewollt: `ghostnode backup einstellen --groesse=ok` – bestätigt nur die Größe des neuesten vollständigen Archivs als neue Vergleichsgröße (löscht nichts, braucht kein Cloud-Ziel) und prüft neu; oder `ghostnode backup aufraeumen` mit „ja“ (bestätigt und löscht nachgewiesene ältere gleich mit).
- **Hängendes Ziel:** nach 3 Fehlschlägen in Folge kommt ein Cloud-Ziel als letztes dran (es wird weiter versucht, `check`, `cloud status` und die Zentrale nennen es); nach einem Erfolg gilt wieder die normale Reihenfolge.
- **Lauf nicht zu Ende:** `ghostnode-backup` schreibt seinen Laufstand (`/var/lib/ghostnode/backup-lauf.status`). Liegt das Archiv, ist der Lauf aber beim Hochladen abgebrochen oder hart beendet worden, zeigen Zentrale und Status-Werkzeug „nicht zu Ende gekommen“ mit Warnung.
- Von Hand: `ghostnode backup aufraeumen` zeigt Liste und Platz und löscht erst nach „ja“ (ohne Terminal nur mit `--ja`; die Frage verfällt nach 5 Minuten); nicht während eines laufenden Backups.
- **Platz knapp:** reicht der freie Platz vor einem Backup nicht, wird zuerst einmal hochgeladen und aufgeräumt; erst danach bricht das Backup ab.
- Ein älteres Archiv liegt nur noch im Ziel: vor einer Rückspielung zuerst von dort holen.

**Zurückspielen aus dem Cloud-Ziel:**

```bash
ghostnode cloud liste NAME                           # NAME: ghostnode cloud ziele
ghostnode cloud ziele                                # zeigt Zugang:Ordner
rclone --config /etc/ghostnode/rclone.conf copy "ZUGANG:ghostnode-backups/ghostnode-<datum>.tar.age" /root/
```

Ist der Server verloren, geht dasselbe vom eigenen PC (eigene rclone-Anmeldung, Weboberfläche des Anbieters oder bei einer Storage Box SFTP, Port 23). Entschlüsselt wird **nur dort**: der **private age-Schlüssel liegt offline bei der Besitzerin** und nie auf dem Server – ohne ihn ist kein Archiv zu öffnen, im Cloud-Ziel liegt nur Verschlüsseltes. Weiter wie unter „Wiederherstellen aus der Cloud“.

### Rückspiel-Test und Lösch-Protokoll

```bash
ghostnode backup test              # neuestes Archiv (nur unverschlüsselt); test /pfad/probe.tar für eine entschlüsselte Kopie
ghostnode backup test status       # letztes Ergebnis
ghostnode backup nachloeschen      # NACH JEDER Rückspielung
```

- Der Test fasst den Betrieb nie an: Teile vorhanden und lesbar, Datenbank-Dump in eine frische Wegwerf-Datenbank, SQLite-`integrity_check`, Stichprobe der Dateien, danach wird alles entfernt (auch Reste eines hart beendeten Laufs beim nächsten Test). Dienst-Archive (Mumble, Bot, mailcow …) werden nur mit `gzip -t` geprüft.
- Der Dump gilt als fremde Eingabe: der `mysql`-Client läuft als `nobody` mit `--sandbox` und ohne `LOAD DATA LOCAL`, der Wegwerf-Benutzer hat nur Rechte auf die Wegwerf-Datenbank. Kennt der Client `--sandbox` nicht (MariaDB vor 10.11.8), wird der Datenbankteil mit Warnung übersprungen. Trigger/Funktionen bei eingeschaltetem Binärprotokoll gelten als „nicht prüfbar“, nicht als Fehler.
- Verschlüsselte Archive kann der Server nicht öffnen (der private Schlüssel liegt nie dort). Darum prüft das tägliche Backup **einmal im Monat** seine Teile vor dem Verschlüsseln – nur wenn der Platz reicht, höchstens eine Stunde, mit niedrigster Priorität; nach Fehler, Abbruch oder Platzmangel am nächsten Tag erneut. Hand-Tests haben einen eigenen Stand. Ergebnis in der Zentrale (💾 Backup), bei Fehlern als Meldung. Ob sich die verschlüsselte Datei wirklich öffnen lässt, prüfst du am eigenen Rechner (`age -d`).
- **Dienste:** `backup nachloeschen` beauftragt für alle Nummern im Lösch-Protokoll auch die angeschlossenen Dienste noch einmal (`ghostnode konto-dienste status`, Bestandsaufnahme `docs/konto-loeschen-dienste.md`).
- **Freigabe der Dienste-Löschung nach einer Rückspielung:** Gelöscht wird in den Diensten nur, solange `/etc/ghostnode/konto-dienste.an` (root, 0600) gilt. Erteilen und wegnehmen geht nur auf der Konsole: `ghostnode konto-dienste an|aus|status`. Wird eine Datenbank zurückgespielt, nimmt der Server die Freigabe **von selbst weg** und meldet es (Protokoll, Ereignis-Log, Zentrale → Benutzer). Das gilt für `migrate`, `olddb`, `backup nachloeschen`, die Wiederherstellung im Admin-Bereich und das Einspielen von Hand: Bei jedem Lauf (jede Minute) schreibt er einen neuen Zufallswert in die Datenbank; steht dort beim nächsten Mal ein anderer, ist es eine andere Datenbank. Freigabe und Zufallswert sind nie im Backup, ein neu aufgesetzter Server startet also ohne Freigabe. Danach: 1. `ghostnode backup nachloeschen`, 2. in der Zentrale → Benutzer Schalter, offene Aufträge und „Frühere Löschungen“ prüfen (zurückgenommene oder angehaltene Löschungen aus der Zeit nach dem Backup kennt die alte Datenbank nicht mehr), 3. `ghostnode konto-dienste an` (warnt, wenn die Datenbank eine andere ist als beim letzten Lauf).
- **Abbild des ganzen Servers (Snapshot):** Es bringt auch die Freigabe und den Zufallswert zurück. Ist der letzte Lauf darin mehr als 3 Stunden her, nimmt der Server die Freigabe weg. Ein jüngeres Abbild erkennt er nicht. Deshalb **vor dem Zurückspielen eines Server-Abbilds** `ghostnode konto-dienste aus`; geht das nicht mehr, im Rettungssystem `/etc/ghostnode/konto-dienste.an` löschen, bevor der Server startet. Auch nach einem Ausfall von mehr als 3 Stunden muss neu freigegeben werden.
- **Lösch-Protokoll:** je Kontolöschung nur Konto-Nummer + Anlage- und Lösch-Zeitpunkt (`data/loeschprotokoll/`, Kopie in `/var/lib/ghostnode/loeschprotokoll.tsv`). Frist: längste Server-/Cloud-Aufbewahrung + Lebensdauer der eigenen Webseiten-Backups (mindestens Alter des ältesten vorhandenen ZIP) + 7 Tage, mindestens 100 Tage. Fehlt in der Liste der Webseite ein gültiger Eintrag, wird er aus der Kopie ergänzt; neue Einträge kommen immer dazu. `nachloeschen` (auch am Ende von `migrate` und täglich in der Aufgabe „cleanup“) löscht wieder aufgetauchte Konten erneut. Beim Zurückspielen von Hand `data/` **darüber** entpacken, nicht vorher leeren.
- **Grenzen:** Wurde nach dem letzten Backup gelöscht **und** der Server samt `/var/lib/ghostnode` ist verloren, kennt niemand diese Löschung mehr. Ist die Cloud-Kopie pausiert oder gestört, bleiben dort alte Archive länger liegen, als die Frist rechnet – vor einer Rückspielung aus so altem Stand die Löschungen von Hand prüfen. Dasselbe gilt für von Hand aufbewahrte Kopien. Dienst-Sicherungen (Mastodon, Matrix, mailcow …) und Bot-Daten deckt das Protokoll nicht ab.

**Wiederherstellen aus der Cloud:**

```bash
ghostnode cloud liste                                    # Namen der Backups in der Cloud
rclone --config /etc/ghostnode/rclone.conf copy "ZIEL:ghostnode-backups/ghostnode-<datum>.tar.age" /root/
# oder auf dem eigenen PC (eigene rclone-Anmeldung) bzw. direkt über die Weboberfläche des Anbieters herunterladen
```

Entschlüsseln **nur auf dem eigenen Rechner** (dort liegt der private Schlüssel, nie auf dem Server):

```bash
age -d -i ghostnode-backup.key ghostnode-<datum>.tar.age > ghostnode-<datum>.tar
tar -xf ghostnode-<datum>.tar   # datenbank.sql.gz, datenbank-sqlite/webseite/, webseite-data.tar.gz, bot-data.tar.gz, mumble.tar.gz, einstellungen.tar.gz …
```

Danach die benötigten Teile auf den (neuen) Server kopieren – z. B. mit `… migrate --db=datenbank.sql.gz --files=webseite-data.tar.gz`.

**Lizenz:**

| Teil | Version | Lizenz |
|---|---|---|
| rclone (github.com/rclone/rclone, offizielle Release-ZIP) | 1.76.0 (`RCLONE_VERSION`) | MIT – eigenständiges Programm, unverändert; das Script lädt und startet es nur |

## Zusatzspeicher: Storage Box für große Daten (optional, `ghostnode speicher`)

Große, wiederherstellbare oder reine Download-Daten („Bereiche“) können auf eine Hetzner Storage Box ausgelagert werden. Der Server hängt sie per **rclone mount** (dieselbe fest eingetragene rclone-Version wie die Cloud-Kopie, MIT-Lizenz; `fuse3` aus dem System) am ursprünglichen Pfad ein – die Dienste merken davon nichts.

| Bereich | Pfad | Dienst, der beim Umzug kurz anhält |
|---|---|---|
| `fdroid` | `<Webseite>/fdroid` (APKs der F-Droid-Paketquelle) | – |
| `mastodon-medien` | `/var/lib/ghostnode-mastodon/system` (Uploads + Medien-Zwischenspeicher) | `ghostnode-mastodon` |
| `pelican-backups` | Wings `backup_directory` (Vorgabe `/var/lib/pelican/backups`) | `pelican-wings` |

**Nie ausgelagert:** Datenbanken, Mail (Mailcow/Dovecot), `/var/backups/ghostnode` (Backups haben ihre eigene Cloud-Kopie), System- und Einstellungsordner.

```bash
ghostnode speicher einrichten --host=u735194-sub2.your-storagebox.de --user=u735194-sub2   # eigener Sub-Account, Port 23
ghostnode speicher test                 # schreiben, lesen, löschen; legt die Kennung der Box an
ghostnode speicher an                   # ganze Box unter /mnt/ghostnode-speicher (nur root)
ghostnode speicher bereich liste        # Bereiche mit Zustand und Größe
ghostnode speicher bereich an fdroid    # auslagern (fragt j/N, läuft dann im Hintergrund; --ja ohne Rückfrage, --lokal-behalten, --vordergrund, --trotzdem)
ghostnode speicher bereich an alle      # alle vorhandenen Bereiche: Tabelle (Größe, frei, Dauer), dann einer nach dem anderen
ghostnode speicher bereich aus NAME|alle  # zurück auf die lokale Platte
ghostnode speicher wiederherstellen     # nach einem harten Abbruch (Stromausfall, kill -9): Journal auswerten, Start-Sperren weg, Dienste starten
ghostnode speicher status | aus [--trotzdem] | entfernen
```

**Schritte bei Hetzner** (Hetzner Console → Storage Box):
1. **Eigenen Sub-Account** anlegen (z. B. `u735194-sub2`) – **nicht** den Sub-Account der Backups (`ghostnode cloud`) und nicht das Hauptkonto (das sieht alle Sub-Account-Ordner). Das Script lehnt beides ab, wenn ein Backup-Ziel auf derselben Box liegt: Ein Fehler oder Schadprogramm am Zusatzspeicher darf die Backups nie erreichen.
2. Beim Sub-Account **„SSH-Unterstützung“** und **„Externe Erreichbarkeit“** einschalten.
3. `ghostnode speicher einrichten …` erzeugt einen eigenen ed25519-Schlüssel (`/etc/ghostnode/speicher/`, 0700/0600, nur root), holt den Host-Schlüssel (`ssh-keyscan`, Fingerabdruck wird angezeigt – mit der Console vergleichen) und zeigt den **öffentlichen** Schlüssel. Ihn beim Sub-Account unter „SSH-Schlüssel“ eintragen (oder per SFTP in `.ssh/authorized_keys`).
4. `ghostnode speicher test`, dann `ghostnode speicher an`, dann Bereiche auslagern.

**Wie ein Bereich eingehängt wird:** `ghostnode-speicher-<bereich>.service` hängt den Bereich per rclone (FUSE) unter `/mnt/ghostnode-speicher-bereiche/<bereich>` ein (0700, nur root; Besitzer/Rechte des Original-Ordners per `--uid/--gid/--umask`, eigener VFS-Cache je Bereich) und bindet ihn danach per `mount --bind` auf den Original-Pfad (`ExecStartPost`). Grund: Ubuntus AppArmor-Profil für `fusermount3` (`/etc/apparmor.d/fusermount3`) erlaubt FUSE-Einhängepunkte nur unter `$HOME`, `/mnt`, `/media`, `/tmp` und `/run/user/<uid>` – ein FUSE-Mount direkt auf `/var/www/…` wird abgelehnt (`apparmor="DENIED" … info="failed mntpnt match"` im `dmesg`). Das Profil bleibt unverändert; der Bind macht root/systemd, nicht `fusermount3`. Der Bind lebt nur so lange wie der Dienst: stürzt rclone ab oder hält der Dienst an, wird der Bind sofort gelöst und der Original-Pfad zeigt wieder den leeren, gesperrten Ordner.

**So läuft ein Umzug (`bereich an`):**
1. Größe messen („messe Größe …“, höchstens 30 min). Klappt das nicht, nur mit `--trotzdem` weiter (ohne Platzprüfung – eine volle Box bricht dann die Vorab-Kopie ab, lokal bleibt alles). Abgelehnt werden außerdem: ein Pfad, der nicht zum Bereich passt (F-Droid nur `<Webseite>/fdroid`, Mastodon nur `…/system`, Pelican nur `…/backups`, mindestens drei Ebenen), und weitere Einhängepunkte unterhalb des Ordners.
2. **Probe:** genau das spätere Einhängen nachstellen (FUSE unter `/mnt/ghostnode-speicher-bereiche`, Bind auf einen leeren, gesperrten Probe-Ordner neben dem Ziel, nur lesen). Scheitert das, wird nichts kopiert.
3. **Vorab-Kopie mit laufenden Diensten** (`rclone sync`; dauerte sie länger als 5 min oder gab es einen Fehler, ein zweiter Durchlauf), danach Prüfsummen aller Dateien, die sich seitdem nicht geändert haben. Fehler hier → Teilkopie auf der Box weg, **Dienste liefen die ganze Zeit**.
4. **Dienste anhalten und Start sperren** (z. B. Mastodon; Laufzeit-Drop-in in `/run/systemd/system/<dienst>.service.d/` mit einer nie erfüllten Bedingung – nicht `systemctl mask --runtime`, das gegen Dienst-Dateien in `/etc/systemd/system` nicht wirkt). Solange ein Umzug läuft, starten auch `ghostnode update`, `ghostnode mastodon …`, `ghostnode pelican …` und das F-Droid-Update nichts. → **letzter Abgleich** (`rclone sync`, nur noch Änderungen; Löschungen werden gespiegelt, höchstens 1000 bzw. 5 %, bei Mastodon-Medien 20 % (die tägliche Aufräumarbeit löscht viel Zwischenspeicher) – `--max-delete`) → **Prüfung**: Anzahl + Bytes beider Seiten (`rclone size`), Prüfsummen der seit der Vorab-Kopie geänderten Dateien; liefert die Box keine Prüfsumme: Größe + Änderungszeit je Datei (`rclone sync --dry-run` darf nichts finden).
5. **Umschalten** (nur, wenn wirklich kein Dienst des Bereichs läuft; vorher steht in `/var/lib/ghostnode/speicher.journal`, was wo liegt): Original-Ordner wird zum leeren, gesperrten Einhängepunkt, Bereich einhängen, Inhalt über den Mount mit lokal vergleichen → Sperre weg, Dienste starten → lokale Kopie löschen (`--lokal-behalten`: bleibt). Wurde lokal nach dem letzten Abgleich doch noch geschrieben (z. B. ein Container mit dem alten Ordner), bleibt die lokale Kopie `<pfad>.vor-speicher-<zeit>` stehen und der Auftrag meldet „Fehler“ – vergleichen, dann von Hand löschen.

Jeder Fehler ab Schritt 4 rollt zurück: lokal bleibt alles unverändert, die Kopie auf der Box wird entfernt, die Dienste laufen wieder. Stillstand also nur für Abgleich, Prüfung und Umschalten – nicht für die ganze Kopie. **Abbruch** (Strg+C, `systemctl stop ghostnode-speicher-auftrag`, HUP) nimmt passend zur Phase zurück. Bricht ein Lauf hart ab (Stromausfall, `kill -9`), zeigen `ghostnode speicher status` und der Wächter den Hinweis aus dem Journal; **`ghostnode speicher wiederherstellen`** bringt den Bereich je nach Stand zurück (lokale Daten an ihren Platz bzw. wieder einhängen oder lokal fertig machen), entfernt die Start-Sperren und startet die Dienste. Der Wächter lässt nur diesen Bereich liegen; die Box und andere Bereiche hängt er weiter ein. Eine verwaiste Start-Sperre ohne Journal entfernt er selbst.

`bereich aus` läuft genauso und prüft zusätzlich, dass vor und nach dem letzten Abgleich und nach der Prüfung **derselbe** Mount steht (Kennung von Bind + FUSE) – sonst sähe der Abgleich den leeren Ordner und würde ihn spiegeln. Außerdem: 0 Dateien bei ausgelagerten Daten → Abbruch, Box und lokale Kopie müssen zusammenpassen, lokal bleiben mindestens 10 GiB + 10 % frei. Ablauf (Vorab-Kopie über den eingehängten Bereich in `<pfad>.zurueck-<zeit>`, anhalten, Abgleich, Prüfung von Anzahl, Bytes, Größe + Änderungszeit; Prüfsummen prüft rclone je Übertragung) und verschiebt die Kopie auf der Box nach `alt/<bereich>-<zeit>` (löschen, wenn alles läuft).

**Im Hintergrund:** Umzüge laufen von sich aus als `ghostnode-speicher-auftrag` (systemd-run) – das Terminal ist sofort frei, die Sitzung darf abbrechen. `--vordergrund` behält sie im Terminal.

**Reihenfolge beim Start:** Ein Dienst eines ausgelagerten Bereichs hängt per Drop-in am Bereich (`Requires=` + `After=`, der Bereich hat `Before=`) – ohne Mount startet er nicht; der Wächter startet eingeschaltete Dienste, sobald der Bereich wieder eingehängt ist. Mastodon macht vor jedem Start `docker compose down`: nach einem Stromausfall starten Container mit `restart: always` sonst schon vor dem Mount und sähen den leeren Ordner.

**Nach einem rclone-Neustart** (Verbindung weg, `Restart=on-failure`) startet der Bereichs-Dienst laufende abhängige Dienste neu (`try-restart`), damit Container nicht am toten Mount hängen; der Wächter startet zusätzlich jeden Dienst neu, der älter ist als der Mount seines Bereichs.

**F-Droid auf dem Zusatzspeicher:** Dort gibt es keine harten Links. Das Veröffentlichen benennt den vorherigen Stand um (auf der Box ohne Kopie), lädt nur Änderungen hoch – erst neue APKs, dann den Index unter vorläufigem Namen, der erst umbenannt wird, wenn alles da ist (`entry.jar` zuletzt), zum Schluss die Löschungen – und hält auf der Box nur einen Stand. Ein abgebrochener Lauf lässt so den alten, vollständigen Index stehen.

**Fortschritt:** Phase (Größe messen, Probe, Vorab-Kopie, Prüfen, letzter Abgleich, Umschalten), Prozent, übertragen/gesamt, Tempo und Restzeit stehen während des Umzugs in `ghostnode speicher status` und in der Zentrale (Stand alle 30 s). Der Wächter hängt nichts neu ein, solange ein Umzug läuft.

**Ursache suchen, wenn das Einhängen scheitert:** `dmesg | grep -i 'apparmor="DENIED"'`, `journalctl -u ghostnode-speicher-<bereich>`.

**Wenn die Box nicht erreichbar ist:** Der leere Ordner unter dem Einhängepunkt ist `chmod 000` + `chattr +i` – kein Dienst (auch root nicht) schreibt dann versehentlich auf die lokale Platte. Der Wächter hängt alle 5 Minuten neu ein und startet abhängige Dienste neu, `ghostnode check` warnt (auch ab 90 % belegt), die F-Droid-Seite zeigt „Zusatzspeicher nicht erreichbar“.

**Backup:** Die **Inhalte** der Bereiche sind nicht im täglichen Backup (groß, wiederherstellbar). Einstellungen und Schlüssel liegen in `/etc/ghostnode/speicher` und sind damit im (verschlüsselten) Backup; dazu eine Liste der ausgelagerten Bereiche.

**Zentrale:** 💾 Backup & Speicher → „🗄 Zusatzspeicher“ – Zustand, Platz, Bereiche; Auslagern/Zurückholen (auch „Alle Bereiche auslagern“, Bestätigung mit ALLE) nur für RootAdmin mit Passwort + 2FA, läuft im Hintergrund.

## Umzug aus OneDrive (und anderen Clouds) auf die Storage Box (`ghostnode speicher import`)

Einmaliger Umzug **weg** von einer Cloud auf die eigene Hetzner Storage Box (EU). OneDrive, Google Drive, Dropbox, Box und
iCloud Drive sind US-Anbieter – ihre Daten unterliegen dem US CLOUD Act und FISA (Section 702), auch auf Servern in der EU.
pCloud ist ein Schweizer Anbieter (je nach Region Daten in Luxemburg oder Dallas). Kopiert wird mit `rclone copy` – **nie**
`sync`, nie gelöscht, die Quelle wird nie verändert. Nur-Lese-Zugriff, wo rclone ihn anbietet: OneDrive (`Files.Read …`),
Google Drive (`drive.readonly`); Dropbox, pCloud, Box und iCloud fragen vollen Zugriff an, der Import liest trotzdem nur.

**Ziel:** ein **eigener Sub-Account nur für den Import** (Hetzner Console → Storage Box → Sub-accounts → anlegen, z. B.
`u123456-sub3`, „SSH-Unterstützung“ + „Externe Erreichbarkeit“ an). Abgelehnt werden: der Zugang eines Backup-Ziels
(`ghostnode cloud`), der Zusatzspeicher-Zugang (`ghostnode speicher`) und das Hauptkonto `uNNNNN` (sieht alle Ordner).

Schritt für Schritt (OneDrive):

1. Auf dem Server: `ghostnode speicher import einrichten onedrive` – fragt Host, Sub-Account, Passwort (verdeckt; oder
   `--schluessel` für einen eigenen SSH-Schlüssel) und zeigt die Zeilen für deinen PC.
2. Auf deinem Windows-PC in PowerShell: `winget install --id Rclone.Rclone --exact --version 1.76.0` (dieselbe fest eingetragene
   Version wie auf dem Server; ohne winget: ZIP von downloads.rclone.org und mit deren `SHA256SUMS` vergleichen), neues PowerShell-Fenster, dann den angezeigten Befehl
   `rclone authorize "onedrive" "…"` (der Zusatz fordert nur Lesezugriff an). Im Browser anmelden, die eine Zeile
   `{"access_token":…}` kopieren und im Server-Terminal einfügen (wird nicht angezeigt, nie protokolliert).
3. Laufwerk wählen (Privat/Business – der Server fragt die Liste über rclone ab). Klappt das nicht, zeigt er den Weg über
   `rclone config --config /etc/ghostnode/import/rclone.conf` (Remote `quelle` bearbeiten).
4. `ghostnode speicher import start` – läuft im Hintergrund (`ghostnode-speicher-import`, übersteht SSH-Abbrüche), niedrige
   Priorität, Bandbreite mit `--bwlimit=20M` beim Einrichten. Stand: `ghostnode speicher import status` oder Zentrale →
   💾 Backup & Speicher → „📥 Umzug aus einer Cloud“. Anhalten: `… stoppen`; erneut `start` setzt fort (kopiert nur Fehlendes).
5. `ghostnode speicher import pruefen` – `rclone check --one-way` plus Anzahl/Größe beider Seiten; „vollständig“ nur bei
   0 Unterschieden (Liste der fehlenden Dateien im Protokoll `/var/log/ghostnode-speicher-import.log`, nur root).
6. `ghostnode speicher import entfernen [--protokoll-loeschen]` – löscht Token, Box-Zugang und Reste wie `rclone.conf.*`
   mit `shred` (Dateien auf der Box bleiben; das Protokoll auf Nachfrage). `shred` wirkt auf Journaling-/Copy-on-Write-
   Dateisystemen (ext4 mit data=journal, btrfs, ZFS) und SSDs nur begrenzt – darum danach immer beim Anbieter die
   App-Freigabe für rclone widerrufen; erst damit ist das Token sicher ungültig.

Andere Anbieter genauso: `einrichten google` (`rclone authorize "drive" "…"`, Docs/Tabellen/Präsentationen als
docx/xlsx/pptx, Verknüpfungen übersprungen), `dropbox`, `pcloud` (Region `--region=eu|us`), `box`. **iCloud Drive** braucht
Apple-ID, Passwort und 2FA – das geht nur geführt in `rclone config` mit der eigenen Datei (Remote `quelle`, Typ
`iclouddrive`; vorher „Erweiterter Datenschutz“ aus, „Zugriff auf iCloud-Daten im Web“ an; Anmeldung hält etwa 30 Tage).

Der Persönliche Tresor (alle bekannten Sprachvarianten des Wurzelordners) wird bei OneDrive automatisch übersprungen (kopieren und prüfen), sonst bricht rclone mit „ObjectHandle is Invalid“ ab. Hetzner erlaubt höchstens 10 gleichzeitige Verbindungen je Box-Account: der Import und der Zusatzspeicher laufen mit `--transfers 4 --checkers 4`. Das Protokoll enthält nur reinen Text. Google: das geteilte rclone-Kontingent liefert oft „403 rate_limit_exceeded“ – später erneut versuchen, Google Takeout nutzen oder `einrichten google --client-id=ID` mit eigenem Client (Secret verdeckt abgefragt, nur in der rclone.conf, 0600; am PC `rclone authorize "drive" "ID" "SECRET"`).

**Kommt nicht mit:** OneDrive Persönlicher Tresor (vorher in einen normalen Ordner verschieben), „Für mich freigegeben“
(Shared with me), OneNote-Notizbücher (vorher exportieren), Versionsverlauf und Papierkorb; bei Google „Für mich
freigegeben“, geteilte Ablagen, Formulare/Sites; pCloud Crypto-Ordner; iCloud-Fotos (eigener Export).

**Backup:** `/etc/ghostnode/import` (rclone.conf mit Token und verschleiertem Passwort, 0700/0600) ist bewusst **nicht** im
täglichen Backup (`ghostnode-backup` schließt den Ordner aus) – Token eines US-Dienstes gehören nicht ins Archiv. Die
importierten Dateien liegen nur auf der Storage Box und sind ebenfalls nicht im täglichen Backup (Hetzner-Snapshots der
Box nutzen, wenn eine zweite Kopie gewünscht ist). Ein Zusatzspeicher-Umzug und der Import laufen nie gleichzeitig; im
Wartungsmodus der Webseite startet kein Import. Werden Not-Aus oder Wartung eingeschaltet, während ein Import läuft, zeigen
`status` und die Zentrale eine Warnung – der Import wird nicht still angehalten (`ghostnode speicher import stoppen`).

**Absicherung:** Die Trennung der Zugänge wird bei jedem `start`/`pruefen` neu geprüft – auch gegen den `[box]`-Abschnitt der
rclone.conf (falls sie von Hand geändert wurde); Hetzner-Benutzer `uNNNNN[-subN]` gelten unabhängig vom Host (IP, eigener
DNS-Name) als derselbe Zugang. Umgekehrt lehnen `ghostnode cloud` und `ghostnode speicher einrichten` den Import-Zugang ab.
Der Hintergrund-Dienst läuft gehärtet (NoNewPrivileges, PrivateTmp, PrivateDevices, ProtectSystem=strict mit Schreibrecht nur
für `/etc/ghostnode/import`, `/var/lib/ghostnode`, Protokoll und Sperrdatei, ProtectHome=read-only, UMask 0077, nur
IPv4/IPv6/Unix-Sockets) und hält nie die globale Sperre von `ghostnode` – auch nicht mit `--vordergrund`.

## Mastodon (optional)

Eigener Mastodon-Server auf **`social.<domain>`** (eigene Subdomain, weil die Hauptdomain schon das ActivityPub/WebFinger der Webseite beantwortet – `ap.php`, `/.well-known/webfinger`). Ohne den Befehl ändert sich auf dem Server nichts.

```bash
ghostnode mastodon install                 # oder: ghostnode install --rolle=social (fragt die Adresse, Vorgabe social.<domain>)
ghostnode mastodon admin @name E-MAIL      # Besitzer-Konto (Rolle Owner); Passwort nur in /etc/ghostnode/mastodon-admin.txt (0600)
ghostnode mastodon register zu|antrag|offen  # Registrierung (Standard nach der Einrichtung: zu)
ghostnode mastodon status | logs | update | remove [--daten-loeschen]
```

- **Betrieb:** offizielle, unveränderte Abbilder `ghcr.io/mastodon/mastodon` + `mastodon-streaming`, dazu PostgreSQL 17 und Valkey 8.1 als Container – alle fest mit Tag **und** sha256-Digest oben im Script (`MSTDN_*`). Steht dort kein gültiger Digest (z. B. `TODO`), verweigert das Script die Installation. Docker CE kommt aus derselben Paketquelle wie beim Gameserver-Panel (`PEL_DOCKER_MAJOR`), dazu das Compose-Plugin.
- **Netz:** Web `127.0.0.1:18095`, Streaming `127.0.0.1:18096` – nur lokal. Nach außen geht es nur über nginx (HTTPS, HSTS, WebSocket für `/api/v1/streaming`, Uploads bis 100 MB). Ohne Zertifikat liefert `http://social.<domain>` nur einen Hinweis (503), nie Mastodon selbst. Die Firewall öffnet keine zusätzlichen Ports.
- **Dateien:** Compose `/opt/ghostnode/mastodon`, Daten `/var/lib/ghostnode-mastodon` (`postgres17/`, `redis/`, `system/` = Medien), Dienst `ghostnode-mastodon.service`, Protokoll der Einrichtung `/var/log/ghostnode-mastodon.log` (0600). Täglich 05:23 räumt `tootctl media remove --days 14` und `preview_cards remove --days 30` fremde Medien auf.
- **Geheimnisse:** `/etc/ghostnode/mastodon.env` (0600, einmal erzeugt, nie überschrieben: `SECRET_KEY_BASE`, `ACTIVE_RECORD_ENCRYPTION_*` über `bin/rails db:encryption:init`, VAPID-Schlüssel über `mastodon:webpush:generate_vapid_key`, zufälliges Datenbank-Passwort) und `mastodon-db.env` (nur für den PostgreSQL-Container). Nichts davon erscheint auf dem Bildschirm, in Protokollen oder im Git. `OTP_SECRET` braucht Mastodon 4.7 bei neuen Servern nicht mehr. **Diese Schlüssel nie ändern** – sonst sind verschlüsselte Daten verloren.
- **Mail:** Ist der Mailversand des Servers eingerichtet (`SMTP_*` in `secrets.env`), übernimmt das Script den Zugang einmal nach `mastodon.env` (`SMTP_SERVER`, `SMTP_LOGIN` …). Sonst dort `SMTP_*` von Hand eintragen und `ghostnode mastodon update` ausführen – ohne Mail gibt es keine Bestätigungs-E-Mails (offene Registrierung erst danach).
- **Mit GhostID anmelden (optional):** Läuft die Webseite auf diesem Server und hat `social.<domain>` ein Zertifikat, legt das Script auf der Webseite die OIDC-App „🐘 GhostNode-Mastodon“ an (eigene client_id neben der Panel-App) und trägt `OIDC_*` in `mastodon.env` ein. Anmelden dürfen nur Konten mit dem Recht **`social.access`** (Admin → Rollen) und Zwei-Faktor auf der Webseite; beim ersten Mal legt Mastodon dabei ein Konto an (auch bei geschlossener Registrierung – das Recht ist die Schranke). Die E-Mail bestätigt Mastodon selbst. Mastodons eigene Anmeldung bleibt.
- **Rollen aus der Webseite (9.6):** `ghostnode mastodon rollen` (und jede Minute im Agent über `ghostnode mastodon auto`: Hash des Soll-Stands, spätestens alle 5 Minuten voll – neue Konten über die Anmeldung). Webseite → Mastodon-Rolle: Recht **`social.moderate`** → Moderator, Administrator-Systemrolle → Admin, Besitzerin (`page_is_site_owner`) → Owner; die Namen stehen in der Einstellung `mstdn_role_map` (Admin → Server → Mastodon-Karte, nur RootAdmins). Das Skript (`MSTDN_ROLES_RB`, `rails runner`) fasst **nur Konten mit einer GhostNode-Identität** an (`provider=openid_connect`, `uid=sub`), vergibt nur, wenn die Rolle höher ist als die vorhandene, entzieht **nur selbst Vergebenes** (zurück auf die vorherige Rolle, Zustand `/etc/ghostnode/mastodon-roles.json`, 0600), entzieht nie den letzten Owner und verlangt die Mastodon-Positionen Moderator 10 / Admin 100 / Owner 1000 (sonst Fehler, nichts vergeben). Es läuft neben dem RootAdmin-Abgleich „Admin“ (`ghostnode sso`); beide ändern nur, was sie selbst vergeben haben.
- **Altersfrage statt Verified 18+ (9.6, Besitzerin 2026-12-04):** Vor der ersten Mastodon-Anmeldung über GhostID fragt die Webseite (`oauth.php`, nur für die Mastodon-App) „Bist du mindestens 18 Jahre alt?“. Ja → je Konto gemerkt. Nein → Konto dauerhaft „unter 18 – kein Mastodon“ (Admin kann in der Karte zurücksetzen) und die Verbindung wird **nur als HMAC** (Schlüssel `crypto_key('mstdn')`, IPv6 nur die ersten 64 Bit) für `mstdn_ip_days` Tage (Vorgabe 90, in der Karte einstellbar) für die Mastodon-Anmeldung gesperrt; die Sperre trifft nur Konten, die noch nicht mit „Ja“ bestätigt wurden. Liste/Zähler/Entfernen in der Karte, alles im Audit-Log (ohne IP). Die Antwort schaltet **nirgends** Verified 18+ oder 🔞 frei. Solange „Mit GhostID anmelden“ an ist, sperrt nginx Mastodons Selbst-Registrierung (`/auth/sign_up` → Anmeldeseite, `POST /auth` und `/api/v1/accounts` → 403; Passwort-/Konto-Änderungen bestehender Konten bleiben), neue Konten kommen nur über die Webseite.
- **IFTAS-Sperrliste (9.6, Besitzerin 2026-12-04, standardmäßig an):** `ghostnode mastodon sperrliste [status|jetzt|an|aus|probelauf]`, täglich automatisch (Agent). Quelle `https://about.iftas.org/wp-content/uploads/2025/10/iftas-dni-latest.csv` (IFTAS „Do Not Interact“, Mastodon-Importformat, Quelle in der Zentrale änderbar, nur https), Abrufdatum der Dokumentation 2026-12-04. **Lizenz/Nutzungsbedingungen der Liste sind ungeklärt (offen)** – es werden nur Domain und Wirkung übernommen, nichts weiterverteilt, in der Zentrale abschaltbar. Grenzen: Datei ≤ 5 MB, ≤ 20 000 Einträge (sonst Abbruch ohne Änderung), ≤ 500 neue Sperren je Lauf, ungültige Domains/Wirkungen und die eigene Domain werden übersprungen. **Die Liste ist in Mastodon schon von Hand importiert:** Der erste Lauf legt nichts doppelt an und übernimmt vorhandene Sperren, die genau einem Eintrag entsprechen (Wirkung + Medien/Meldungen/verschleiern), als „von IFTAS verwaltet“ – nur im eigenen Zustand (`/etc/ghostnode/mastodon-iftas.json`, 0600, mit Fingerabdruck), Mastodon bleibt dabei unverändert. Danach: neue Einträge kommen dazu; ändert IFTAS eine verwaltete Sperre, folgt sie; streicht IFTAS eine Domain, wird sie nur aufgehoben, wenn sie verwaltet ist **und** unverändert (von Hand geänderte Sperren werden freigegeben, nie angefasst); mehr als 25 % (mindestens 50) Aufhebungen auf einmal werden zurückgehalten (Schutz vor leerer/zerstörter Liste). Von Hand gesetzte Sperren bleiben immer unberührt. `probelauf` zeigt den Unterschied ohne Änderung. Protokoll: `/var/log/ghostnode-mastodon-iftas.log` und Audit-Log der Webseite.
- **Hooks für den Bann-Abgleich (9.6):** `mstdn_account_suspend <oidc-sub> <grund> [loeschen_ab=YYYY-MM-DD|nie]` sperrt das verknüpfte Mastodon-Konto (`Account#suspend!`) und entfernt Mastodons eigenen Löschauftrag; die Löschung startet erst, wenn `loeschen_ab` erreicht ist (`mstdn_account_delete_due`, jede Minute im Agent; Mastodons `Admin::AccountDeletionWorker`), bei `nie`/temporären Sperren nie. `mstdn_account_unsuspend <oidc-sub>` hebt **nur** Sperren auf, die dieser Hook gesetzt hat (Zustand `/etc/ghostnode/mastodon-suspend.json`, 0600); ist die Löschung schon gestartet, gibt es keine Wiederherstellung (Rückgabe 1, Hinweis). Von Hand gesperrte Konten bleiben unberührt. Rückgabe: 0 = ok/kein Mastodon-Konto, 1 = Fehler/Mastodon nicht erreichbar, 2 = Aufruf falsch. Dieselben Hooks von außen: `ghostnode mastodon konto sperren SUB GRUND [YYYY-MM-DD|nie]` · `konto freigeben SUB` · `konto faellig`.
- **🤖 FediFetcher (optional, Besitzerin 2026-12-07):** `ghostnode mastodon fetcher [status|an [@konto …] [--neu]|aus [@konto …]]`. Holt fehlende Antworten auf Beiträge der Startseite (200), neueste Beiträge neu gefolgter/folgender Konten (je 80, je Konto 40 Beiträge, mit Antworten), Konten aus Folge-Anfragen (80) und Benachrichtigungen (letzte Stunde) in die eigene Instanz – nur über die Mastodon-API (Suche/Auflösen). Programm: [FediFetcher](https://github.com/nanos/FediFetcher) **v8.2.5**, Commit `0ffc9879b32c499fa43c34938541e16dd631bf97` (`FF_VERSION`/`FF_COMMIT` oben in `server/module/59-fedifetcher.sh`); Python-Abhängigkeiten mit SHA-256 je Datei in `server/fedifetcher/requirements-v8.2.5.txt` (`pip --require-hashes --only-binary=:all:`, Datei selbst per `FF_REQ_SHA256` festgelegt; Commit und Abhängigkeiten werden beim Bau geprüft, sonst Abbruch ohne Änderung). Code root-eigen und nur lesbar in `/opt/ghostnode/fedifetcher/<version>` (Git-Checkout + venv), Python ≥ 3.11, amd64/arm64.
  - **Konten:** nur lokale, aktive, nicht gesperrte Konten, keine Bots (fremde Domains werden abgelehnt). Ohne `@konto` das Konto der Besitzerin (über „Mit GhostID anmelden“ verknüpft, Rolle Owner im Rollen-Abgleich) – sonst muss ein Konto angegeben werden.
  - **Zugang:** eine Doorkeeper-App „GhostNode Fetcher“ (einmal, ID in `/etc/ghostnode/fedifetcher.conf`) und je Konto ein Token mit genau `read:search read:statuses read:accounts read:follows read:lists read:notifications` – kein `write:`, kein `admin:` (die Option `reply-interval-in-hours` mit `admin:read:accounts` wird nicht benutzt). Das Token steht **nur** in `/etc/ghostnode/fedifetcher/<konto>.json` (0600 root, Ordner 0700); der Dienst bekommt die Datei über systemd `LoadCredential=` – nie in argv, Umgebung, Status oder Protokoll (Ausgaben werden geschwärzt). `aus` widerruft das Token in Mastodon und löscht Timer, Datei und Zustand; ist Mastodon nicht erreichbar, bleibt der Widerruf offen (Status/Check melden ihn, `update` holt ihn nach). `an … --neu` erzeugt ein neues Token (das alte wird widerrufen).
  - **Betrieb:** Benutzer `gn-fetcher` (ohne Anmeldung/Home), `ghostnode-fedifetcher@<konto>.timer` alle 15 Minuten (zufällig bis 5 Minuten später), Unit gehärtet (`ProtectSystem=strict`, `NoNewPrivileges`, `PrivateTmp`, ohne Capabilities, nur der eigene Zustand beschreibbar). Zustand `/var/lib/ghostnode-fedifetcher/<konto>` (0700 gn-fetcher) – nicht unter `/var/lib/ghostnode`, weil der Ordner 0750 root:Web-Benutzer andere Dateien schützt. Vor jedem Lauf prüft `ghostnode-fedifetcher-darf` (als root) **Not-Aus und Wartung der Webseite** – dann wird der Lauf übersprungen (auch, wenn der Zustand der Webseite nicht lesbar ist). `ghostnode update` hält es auf der festen Version, `ghostnode check` meldet Timer, Datei-Rechte und den letzten Lauf, `ghostnode mastodon remove` widerruft alle Tokens und entfernt alles.
  - **Daneben:** der eigene Backfill des Mastodon-Forks (Admin → Entdecken) holt beim Folgen/Profilaufruf die Outbox; beide ergänzen sich, Mastodon legt einen Beitrag nie doppelt an. Der Status zeigt beides.
  - **Backup:** die Token-Dateien liegen in `/etc/ghostnode` und kommen wie `mastodon.env` (das weit mächtigere Schlüssel enthält) in `einstellungen.tar.gz` des täglichen Backups – verschlüsselt mit age, sobald Empfänger eingetragen sind. Sie werden nicht eigens ausgenommen: gleicher Schutz wie die übrigen Geheimnisse; nach einer Wiederherstellung gelten sie weiter (neu: `fetcher an @konto --neu`).
- **Updates:** `ghostnode update` hält Mastodon auf der festen Version. Bei einem Versionswechsel (neue `MSTDN_*`-Werte) läuft zuerst `ghostnode backup`, dann in der dokumentierten Reihenfolge: `SKIP_POST_DEPLOYMENT_MIGRATIONS=true rails db:migrate` → Neustart mit den neuen Abbildern → `rails db:migrate`. Vorher die Release-Hinweise lesen (Mindestversionen, besondere Schritte).
- **Backup:** `ghostnode backup` (täglich 03:17) enthält `mastodon-datenbank.dump` (`pg_dump -Fc`) und `mastodon-einstellungen.tar.gz` (`mastodon.conf`, `mastodon.env`, `mastodon-db.env`). Medien nur mit `MSTDN_MEDIA_BACKUP='1'` in `/etc/ghostnode/mastodon.conf` (`mastodon-medien.tar.gz`, kann groß werden). Fremde Medien lädt Mastodon bei Bedarf neu.
- **Private Medien (GhostSocials, R5d):** Medien 18+-markierter Beiträge liegen in `/var/lib/ghostnode-mastodon/private_media` (Modus 2750 setgid, Besitzer UID 991, Gruppe `www-data`; im Container `/mastodon/private_media`, `GHOSTSOZIALS_PRIVATE_MEDIA_ROOT`) und nie unter `system/`. nginx liefert sie nur per `X-Accel-Redirect` aus der internen Location `/gn-private/`; `/gn/m/` (signierte Kurzzeit-Adresse, Tor frisch geprüft) ist begrenzt (20/s je IP) und nie zwischengespeichert. Das Geheimnis `GHOSTSOZIALS_MEDIA_SECRET` steht nur in `mastodon.env` (einmal erzeugt, nie überschrieben). **Backup:** `mastodon-private-medien.tar.gz` (0600) ist **immer** im `ghostnode backup` (die Medien gibt es nur dort); wie ein Geheimnis behandeln. Wiederherstellen: `tar -xzf mastodon-private-medien.tar.gz -C /var/lib/ghostnode-mastodon && chown -R 991:www-data /var/lib/ghostnode-mastodon/private_media && chmod 2750 /var/lib/ghostnode-mastodon/private_media`. Täglich 05:23 gleicht `Ghostnode::PrivateMedia.sweep` Dateiort und Markierung ab (im Aufräum-Cron).
- **Entfernen:** `ghostnode mastodon remove` stoppt Container, Dienst, nginx-Block, Cron und Backup-Hook – **Daten und Schlüssel bleiben** (erneut `ghostnode mastodon install` macht weiter). `--daten-loeschen` löscht auch Daten und Schlüssel: nur im Terminal, mit zwei Bestätigungen und erst nach einem erfolgreichen Backup.

**Wiederherstellen** (z. B. auf neuem Server):
1. `ghostnode install`, dann `mastodon.conf`, `mastodon.env` und `mastodon-db.env` aus `mastodon-einstellungen.tar.gz` nach `/etc/ghostnode/` (0600) legen.
2. `ghostnode mastodon install` (gleiche Adresse – `LOCAL_DOMAIN` darf sich nie ändern). Danach `systemctl stop ghostnode-mastodon`.
3. `cd /opt/ghostnode/mastodon && docker compose up -d db`, dann
   `docker compose exec -T db pg_restore -U mastodon -d mastodon_production --clean --if-exists --no-owner < mastodon-datenbank.dump`
4. Medien (falls gesichert): `tar -xzf mastodon-medien.tar.gz -C /var/lib/ghostnode-mastodon && chown -R 991:991 /var/lib/ghostnode-mastodon/system`
5. `systemctl start ghostnode-mastodon`, dann `ghostnode mastodon update` (migriert, falls die Sicherung älter ist).

**Quelle: offizielle Abbilder oder eigener GhostNode-Fork** (`MSTDN_SOURCE` in `mastodon.conf`, Standard `original` – bestehende Installationen bleiben unverändert):

```bash
ghostnode mastodon quelle [status]     # Quelle, Commit, lokale Abbilder
ghostnode mastodon quelle ghostnode    # Fork holen (ohne Signaturpflicht, nur Zweig ghostnode + Fast-Forward), bauen, umschalten
ghostnode mastodon quelle original     # zurück auf die festen ghcr.io-Abbilder (Tag + Digest)
ghostnode mastodon kofi [NAME|aus]       # „☕ Tip Us (Ko-fi)“ im Fuß der linken Spalte (nur Fork; Vorgabe ghostnodelabs, aus = kein Link)
ghostnode mastodon bauen               # nur bauen (20–30 min), ohne umzuschalten
```

- **Fork:** `https://github.com/ghostnode-labs/mastodon`, Zweig `ghostnode` (Mastodon-Veröffentlichung + kleine GhostNode-Commits, siehe `GHOSTNODE.md` dort). Quelle in `/opt/ghostnode/mastodon-src` (root), geholt mit `gn_git_update` – **ohne Signaturpflicht** (Besitzerin 2026-12-20: „es kann ja eigentlich keiner ändern bei uns“): nur der Zweig `ghostnode`, nur Fast-Forward (ein umgeschriebener Verlauf/Force-Push wird nie übernommen, nur gemeldet). Wer `ghostnode mastodon quelle ghostnode` als root aufruft, gibt damit frei – auch ohne `update-signers`. Signierte Tags (`ghostsozial-v…`) und die Passkey-Freigabe bleiben als zusätzliche Wege (mit `MSTDN_GN_TAGMODE=tag` werden nur gültig signierte Release-Tags gebaut). **Ehrlich:** wer auf GitHub Schreibrecht auf den Fork hat, kann damit beim nächsten nächtlichen Lauf Code auf den Server bringen – das hat die Besitzerin bewusst so entschieden (GitHub-Konto mit Passkey).
- **Version:** `lib/mastodon/version.rb` des Forks muss genau `MSTDN_INSTALLED` entsprechen; sonst wird nichts gebaut (Migrationen springen nie still). Versionswechsel: `quelle original` → `ghostnode versionen update mastodon` → Fork auf dieselbe Version bringen → `quelle ghostnode`.
- **Bau:** auf dem Server (`docker build` von `Dockerfile` und `streaming/Dockerfile` aus `git archive` des signierten Commits, `SOURCE_COMMIT`), mit `nice`/`ionice`, Protokoll `/var/log/ghostnode-mastodon-bau.log`. Vorher geprüft: freier RAM + Swap ≥ ~4 GB, frei unter Dockers Datenordner ≥ ~15 GB. Lokale Namen `ghostnode/mastodon[-streaming]:<version>-gn-<sha12>`, in Compose mit `pull_policy: never` (nie aus einer Registry); statt des Digests prüft das Script die Abbild-ID. Die Basis-Abbilder (Ruby/Node) lädt der Bau aus `BASE_REGISTRY` des Dockerfiles (docker.io); ein eigener Spiegel geht über `MSTDN_BUILD_REGISTRY=host[/pfad]` in der Umgebung.
- **Umschalten** (beide Richtungen): Backup → Compose auf die neuen Abbilder → Migrationen wie beim Update → Neustart → `/health` (Web + Streaming). Jeder Fehler: alte Compose-Datei und Einstellungen zurück, Neustart, Meldung.
- **Eingebaut im Fork:** GhostNode-Look und Rollen-Abzeichen – das Script schreibt dann keinen `ghostnode-theme`- und keinen `ghostnode-rollen`-Abschnitt ins „Eigene CSS“ (vorhandene werden entfernt; `farben` setzt weiter die Rollenfarben in der Datenbank). Mit `quelle original` kommen beide Abschnitte zurück.
- **`ghostnode update`:** neuer signierter Commit derselben Version → bauen + umschalten (gleiches Sicherheitsnetz); sonst bleibt das laufende Abbild, kein Neubau.

**Betrieb des Forks (GhostSocials, Etappe R8):**

```bash
ghostnode mastodon check                     # Update-Prüfung, Quell-Link (AGPL §13), Version, Auto-Update, Backup-Teil, Dienste
ghostnode mastodon update-check [status|an|aus]   # (auch: install|update --update-check=an|aus) – Standard AUS
ghostnode mastodon autoupdate [status|jetzt|probelauf|an|aus|freigeben|wiederherstellen [DATEI] --yes]
```

- **Release-Tags:** der Fork liefert annotierte Tags `ghostsozial-v<MAJOR>.<MINOR>.<PATCH>` auf dem Zweig `ghostnode`. Tag-Nachricht (Upstream-Workflow, verbindlich): `GhostSocials 1.2.4 (Upstream Mastodon v5.0.5)`, Leerzeile, `UPSTREAM: v5.0.5`, `SECURITY: yes` – nur genau die Zeile `SECURITY: yes` (Zeilenanfang) = Sicherheitsrelease, fehlt sie oder steht `SECURITY: no` = normal. Seit 2026-12-20 wird der **Zweigstand** übernommen (`MSTDN_GN_TAGMODE=auto|head`, Standard); ein Tag auf dem Commit liefert nur Quell-Link/Versionsanzeige und die Sicherheitsmarke. `MSTDN_GN_TAGMODE=tag` = wie in R8: nur der höchste gültig signierte Release-Tag, der kein Rückschritt/Seitenschritt ist.
- **Quell-Link (AGPL §13):** `GITHUB_REPOSITORY=ghostnode-labs/mastodon`, `SOURCE_TAG` = laufender Tag (sonst der volle Commit) – wird bei jedem Umschalten **und** bei jeder Rücknahme neu geschrieben, `check` prüft sie gegen den laufenden Stand. **Version:** `GHOSTSOZIAL_VERSION` (= Tag ohne Vorsatz, ohne Tag `0.0.0-dev.<sha12>`) und `GHOSTSOZIAL_UPSTREAM` (= Mastodon-Version des Builds) in `mastodon.env` für die Anzeige „Mastodon v{Upstream} – GhostSozial v{unser}“ (Etappe R3).
- **Update-Prüfung:** `UPDATE_CHECK_URL=` (leer) steht immer in `mastodon.env` – Mastodons Prüfung läuft über `api.joinmastodon.org` auf dem US-CDN Fastly (CLOUD Act). Nur mit `--update-check=an` bzw. `update-check an` (mit US-Hinweis in `check` und in der Zentrale). Sicherheitsreleases des Forks kommen über die Auto-Updates.
- **Automatische Updates** (Fork; cron `/etc/cron.d/ghostnode-mastodon-autoupdate`, täglich 03:30 Uhrzeit des Servers, nach dem Tagesbackup 03:17 – „Nacht auf Freitag“ wird nach Europe/Berlin bestimmt) – **zwei Wege, beide ohne dass die Besitzerin etwas tun muss, beide über dieselbe Kette (Sperre → Backup → Bau → DB-Sicherung → Migrationen → Prüfung → Rücknahme)**: (1) **neue Stände des eigenen Forks** (Zweig `ghostnode`, nur Fast-Forward, ohne Signatur/Passkey, ohne Wartezeit): beim nächsten nächtlichen Lauf übernommen, an jedem Wochentag; Force-Push → nur Meldung („Fork umgeschrieben“, einmal je Stand), nichts wird übernommen; im Protokoll der Webseite (Zentrale → Protokoll, `Mastodon: Automatisches Update`) stehen die Zahl der neuen Commits und die neuesten 20 mit Titel und Autor (Steuer- und Formatzeichen wie Zeilenumbruch, ESC, Bidi-Umschalter entfernt, ungültiges UTF-8 ersetzt); angehalten wird mit dem Schalter „Automatische Updates“ in der Zentrale bzw. `autoupdate aus` (kein eigener Pause-Befehl); (2) **Mastodon-Upstream-Updates** (siehe unten), auch ohne `update-signers`. Reihenfolge: **zuerst der Fork-Stand, danach (im selben Lauf, nur wenn der erste gelang) Upstream** auf diesem neuen Stand. Enthält der neue Fork-Stand ein älteres Mastodon als das laufende (der Server hat schon Upstream eingemischt), legt der Server den laufenden Upstream-Tag (im Merkbuch, schon einmal geprüft) auf den neuen Fork-Stand – ein Rückschritt von Mastodon gibt es nie. Der nächtliche `ghostnode update --auto` (04:41) rollt **keinen** neuen Fork-Stand aus und holt den Fork auch nicht (nur wenn die Quelle ganz fehlt) – mit Schalter aus wird also nichts geholt. Ein `ghostnode update` **von Hand** übernimmt den Zweigstand weiterhin (wer es als root aufruft, gibt frei) – aber nie einen umgeschriebenen Verlauf: auch nach einem Neuabruf der Quelle muss der neue Stand den laufenden (bzw. die Basis des lokalen Merges) als Vorfahr haben; bewusst anders nur mit `quelle ghostnode`. Eine gemeinsame Sperre (`/etc/ghostnode/.mastodon-autoup.lock`) verhindert, dass Auto-Update, `install|update` (das nächtliche `update --auto` überspringt Mastodon, solange ein Auto-Update läuft), `quelle`, `tor`, `bauen`, `sozapi` und `wiederherstellen` gleichzeitig umbauen; der minütliche Abgleich (`mastodon auto`) setzt währenddessen aus. Schalter: Zentrale → Mastodon (nur RootAdmin/Besitzerin, Protokolleintrag `Mastodon: Automatische Updates`; Einstellung `mstdn_autoup_on` der Webseite ist maßgeblich, `MSTDN_AUTOUP` in `mastodon.conf` nur Zwischenspeicher falls die Webseite nicht antwortet) oder `autoupdate an|aus`.
- **Ablauf je Lauf:** 1. `ghostnode-backup` (wartet höchstens 20 min auf das laufende Tagesbackup) → 2. bauen (alte Abbilder laufen weiter; scheitert der Bau, bleibt alles, wie es war) → 3. eigener `pg_dump -Fc` nach `/var/lib/ghostnode-mastodon/rollback/vorher-*.dump` (0600, die letzten 2; vorher Platzprüfung: frei ≥ 2 × Datenbank + 1 GB) – erst nach dem Bau, damit ein Zurückspielen nicht alles verliert, was während des Baus geschrieben wurde → 4. Migrationen vor dem Neustart → Neustart → 5. Prüfung: Web `/health`, Streaming, Sidekiq-Container, Akteur `/actor` (ActivityPub, lokal) → 6. Migrationen nach dem Neustart, erneute Prüfung.
- **Upstream-Updates (Weg 2, vollautomatisch, Besitzerin 2026-12-20):** „automatisch heißt ohne dass ich was machen muss“ – **kein Signaturschlüssel bei GitHub** (verboten: sonst könnte jeder mit Schreibrecht auf GitHub Code auf den Server bringen). Stattdessen setzt der Server das Update selbst aus zwei vertrauenswürdigen Teilen zusammen:
  - **Basis** = der Stand, der gerade läuft (`MSTDN_GN_SHA`) – über Weg 1, `quelle ghostnode`, Passkey oder signierten Tag dorthin gekommen. Dieser Weg holt selbst nie Fork-Code – das macht Weg 1.
  - **Upstream** = die offizielle Mastodon-Version aus `https://github.com/mastodon/mastodon` (`MSTDN_UP_REPO`, fest im Skript – nicht über die Umgebung änderbar, HTTP-Weiterleitungen werden nicht verfolgt), **nur Tags `vX.Y.Z`** (stabil, `-rc`/`-beta` werden ignoriert, es werden nur Tags geholt – kein Zweig). Der Tag wird zum Commit aufgelöst (peeled), im Protokoll der Webseite genannt und in `/var/lib/ghostnode/mastodon-upstream-seen` (0600) gemerkt; zeigt ein bekannter Tag später auf einen anderen Commit, wird er abgelehnt („verschobener Tag“).
  - **Nachfolger-Regel:** Basis-Version = der höchste stabile Upstream-Tag, der Vorfahr des laufenden Commits ist. Ein Tag zählt nur bei höherer Version, **gleicher Hauptversion** (kein Rückschritt, kein Hauptversions-Sprung), `lib/mastodon/version.rb` nennt genau diese Version, und – bei gleichem X.Y (Patch) – die Basis-Version ist Vorfahr; bei höherem Y (Minor) gibt es gemeinsame Historie und er ist nicht schon enthalten (Mastodon pflegt Patches auf Release-Zweigen, die nicht immer zurückfließen – deshalb dort keine strenge Vorfahren-Regel). Sonst abgelehnt (einmal im Protokoll gemeldet).
  - **Einstufung:** Patch (gleiches X.Y, höheres Z) = Sicherheits-Update → **nächste Nacht**. Minor (höheres Y) → **Nacht auf Freitag** (Europe/Berlin). Major → **nie automatisch**, nur eine Meldung im Protokoll (einmal je Version). Vorzieher: steht in der `CHANGELOG.md` des Tags (Teil der Quelle, kein Dienst, keine US-Abhängigkeit) zwischen der laufenden Version und dem Tag ein Abschnitt `### Security`, läuft auch ein Minor in der nächsten Nacht; sonst gilt nur die Regel oben. Freitag: es wird gleich die höchste passende Version genommen.
  - **Zusammensetzen:** in einem eigenen Arbeitsordner (`/var/lib/ghostnode/mastodon-merge.XXXXXX`, 0700, nach jedem Lauf gelöscht – nie in `/opt/ghostnode/mastodon-src`): Basis auschecken, den Upstream-Commit mit `git merge --no-ff` einmischen (git ohne Benutzer-/Systemkonfiguration, ohne Hooks, nur https/file). Geprüft wird: Eltern des Merge-Commits = laufender Stand + aufgelöster Tag-Commit, `version.rb` des Ergebnisses = Tag-Version. **Konflikt → Abbruch**: nichts gebaut, die alte Version läuft weiter, Zustand `konflikt` + Meldung „Konflikt – Lead muss nachziehen“ (Protokoll der Webseite, Zentrale, `check`); der Tag wird angehalten (`autoupdate freigeben` hebt auf; ein neuer Fork-Stand mit anderer Basis wird wieder versucht). Danach rollt dieselbe Kette aus wie bei Weg 1 (inkl. Rücknahme und Zurückspielen der Datenbank, Platzprüfung, Schalter der Zentrale „Automatische Updates“, Standard an).
  - **Stand merken:** der neue laufende Commit ist ein **lokaler Merge-Commit des Servers**: Ref `refs/gn/lokal` in `/opt/ghostnode/mastodon-src` (erst nach Erfolg gesetzt; HEAD/Zweig der Quelle bleiben unberührt) plus `MSTDN_GN_BASE` (freigegebener Fork-Commit), `MSTDN_GN_UP` (zuletzt eingemischter Tag) in `mastodon.conf`. Er ist die Basis für das nächste Mal. **Quell-Angabe (AGPL §13, Lead 2026-12-21: beide Teile nennen):** der Quell-Link (`SOURCE_TAG`) zeigt den **freigegebenen Fork-Commit** (`MSTDN_GN_BASE`, bzw. dessen Release-Tag); zusätzlich stehen der eingemischte **Upstream-Tag** in `GHOSTSOZIAL_UPSTREAM_TAG` und beide Teile in der Versionsangabe neben dem Link im Fuß (`MASTODON_VERSION_METADATA=ghostnode.fork-<sha12>.upstream-vX.Y.Z` → „v5.2.0+ghostnode.fork-…upstream-v5.2.0“); ohne lokalen Merge fallen beide Zeilen weg (Vorgabe des Forks „+ghostnode“). `check` prüft das. Der Merge-Commit selbst liegt nur auf dem Server (ein Schlüssel zum Veröffentlichen auf GitHub ist verboten); sein Inhalt = Fork-Commit + offizieller Tag, beide öffentlich. Läuft der Merge, bleibt er immer als `refs/gn/lokal` referenziert – auch im Zustand `kritisch` (sonst könnte `git gc` ihn aufräumen).
  - **Neuaufbau des Servers:** der Merge-Commit steckt **nicht** im Backup (nur `mastodon.conf` mit Basis + Tag). Fehlt er in der Quelle (Server neu aufgesetzt, Quelle gelöscht oder aufgeräumt), setzt `ghostnode update` bzw. `ghostnode mastodon quelle ghostnode` (und der nächste Auto-Update-Lauf) **Fork-Basis + denselben Upstream-Tag** neu zusammen – gleiche Mastodon-Version, also keine Migration nach vorn oder zurück; dieselben Prüfungen (Tag aufgelöst, Merkbuch, `version.rb`, Eltern). Laufen die alten Abbilder noch, wird wie ein Update umgeschaltet (Backup, Prüfung, Rücknahme); fehlen sie, wird nur gebaut und `install|update` schreibt Compose. Der neue Merge ist ein **anderer** Commit (Zeitstempel); Zwischen-Merges früherer Upstream-Tags sind darin nicht mehr enthalten (bei Mastodon steckt ein Patch normalerweise im nächsten Tag) – Meldung im Protokoll. Der nächtliche `update --auto` setzt bei laufenden Abbildern nicht neu zusammen (nur Hinweis). Geht das Zusammensetzen nicht (Tag verschoben, Konflikt): Fork auf Mastodon ≥ installierte Version bringen → `quelle ghostnode`, oder `ghostnode versionen update mastodon` (offizielle Abbilder ≥ installierte Version) → `quelle original`.
  - **Neuer Fork-Stand daneben:** er gilt neben dem lokalen Merge als Nachfolger, wenn er die **Basis** als Vorfahr hat. Enthält er dasselbe oder ein neueres Mastodon, wird er pur ausgerollt (Basis/Upstream-Merke wieder leer); enthält er ein älteres, wird der laufende Upstream-Tag daraufgelegt (neuer lokaler Merge, Basis = neuer Fork-Stand). Geht das nicht (Konflikt, Tag nicht mehr im Merkbuch, anderes Hauptversion), bleibt der alte Stand und es kommt „Konflikt – Lead muss nachziehen“ bzw. „Fork muss Upstream nachziehen“.
  - **Ohne `update-signers`:** beide Wege laufen (der frühere Zustand `ohne_signatur` entfällt). **Vertraut wird damit:** dem eigenen Fork (GitHub-Schreibrecht auf `ghostnode-labs/mastodon`, bewusst) und dem offiziellen Mastodon-Repo (stabile Tags, Commit protokolliert, verschobene Tags abgelehnt) – wie schon bei den offiziellen Abbildern; **die Grenze:** wer auf `github.com/mastodon/mastodon` schreiben kann, kann auf diesem Weg Code liefern (Konflikt-/Versions-/Nachfolger-Prüfung, Backup, Rücknahme und Prüfung bleiben).
- **Rücknahme (bewusst vorsichtig):** (a) Bau oder Fehler *vor* Migrationen: nichts geändert bzw. alte Abbilder + alte Compose-Datei + alter Quell-Link zurück. (b) Fehler nach den Migrationen vor dem Neustart: Abbilder zurück; Mastodons Migrationen vor dem Neustart sind abwärtsverträglich, deshalb wird die Datenbank **nicht** angefasst, wenn der alte Stand wieder antwortet. (c) Antwortet der alte Stand nicht und Migrationen liefen: Datenbank aus dem `vorher-*.dump` zurückspielen – der aktuelle Stand wird vorher als `vor-restore-*.dump` gesichert (nie Daten ohne Kopie verwerfen); eingespielt wird in eine **neue** Datenbank `…_gnneu` (`pg_restore --exit-on-error`, nie `--clean` auf der laufenden), erst danach wird getauscht (umbenennen; die bisherige heißt kurz `…_gnalt` und wird nach dem Tausch gelöscht). Scheitert das Einspielen, bleibt die laufende Datenbank unberührt; liegt noch ein `…_gnalt` herum, wird nichts gemacht (von Hand prüfen). (d) Fehler bei den Migrationen *nach* dem Neustart (nur bei neuer Mastodon-Version): **keine** automatische Rücknahme (unsicher) – Zustand `kritisch`, Meldung „EINGRIFF NÖTIG“ mit Pfad der Sicherung; Zurückspielen nur von Hand (`autoupdate wiederherstellen --yes`). Nach jedem Fehler wird dasselbe Release angehalten (`MSTDN_AUTOUP_HOLD` bzw. beim Upstream-Weg `MSTDN_AUTOUP_HOLD_UP` = Tag@Basis), bis `autoupdate freigeben` (hebt auch abgelehnte Upstream-Tags auf) oder ein neueres Release bzw. ein neuer Fork-Stand kommt. Bevorzugt: Releases ohne zerstörende Migrationen (abwärtsverträglich bauen).
- **Meldung:** Protokoll der Webseite (Admin → Protokoll, `Mastodon: Automatisches Update`, Ebene security) bei jedem echten Lauf (ok/zurückgenommen/abgebrochen/konflikt/kritisch); Stand für die Zentrale in `/var/lib/ghostnode/mastodon.json` (`autoup*`, `source_tag`, `gs_version`, `update_check`).
- **Härtung (R2) in `mastodon.env`:** bei jedem `install|update` erzwungen: `AUTHORIZED_FETCH=true`, `RAILS_ENV=production`; entfernt werden `ALLOWED_PRIVATE_ADDRESSES` und alle Proxy-Zeilen (`http_proxy`, `https_proxy`, `all_proxy`). **nginx** (`social.<domain>`): `limit_req_zone` 10 Anfragen/s je IP (Spitze 50, 429) für `/inbox`, `/actor/inbox` und `/users/*/inbox`; POST dort nur mit `application/activity+json` oder `application/ld+json` (auch mit `profile="https://www.w3.org/ns/activitystreams"`/`charset`), sonst 415; `/system/` mit `Content-Security-Policy: sandbox` (+ HSTS, nosniff). `check` prüft beides.
- **Verbindung Webseite ↔ GhostSocials (sozapi):** `/etc/ghostnode/ghostsozials-web.env` (0640 root:Webseiten-Benutzer; `GN_SOZAPI_URL`, `_KID`, `_SECRET`, `_KID_PREV`, `_SECRET_PREV`) und `GHOSTSOZIALS_SITE_URL/_KID/_SECRET(/_PREV)` in `mastodon.env`. Das Geheimnis (32 Zufallsbytes, base64url, 43 Zeichen) wird einmal auf dem Server erzeugt und nie angezeigt oder überschrieben; fehlt eine Seite, wird sie aus der anderen angeglichen. `ghostnode mastodon sozapi [status|rotieren|alt-entfernen]`: `rotieren` = neue Kennung k<N+1> + neues Geheimnis, das bisherige bleibt auf beiden Seiten als `_PREV` gültig; `status` zeigt nur Kennungen.
- **Tor (`GHOSTNODE_GATE`, Standard AUS):** `ghostnode mastodon tor [status|an [@owner-konto] --yes|aus]`. Einschalten nur als ein Schritt: neue OIDC-App der Webseite (`tools/ghostsozials-oidc.php ensure --url=https://social.<domain>` → `OIDC_CLIENT_ID/_SECRET`), `OIDC_REDIRECT_URI=https://social.<domain>/auth/oidc/callback` (bisher `/auth/auth/openid_connect/callback`; mit Tor bootet Mastodon sonst nicht), `OIDC_ENABLED=true`, https-Adressen, `OMNIAUTH_ONLY=false`, `GHOSTNODE_ONE_CLICK_SSO=true`, `ONE_CLICK_SSO_LOGIN=true`, Verbindung (sozapi) gleich auf beiden Seiten mit `GN_SOZAPI_URL=https://social.<domain>` (nie `http://127.0.0.1`: force_ssl leitet um, die Webseite folgt keiner Weiterleitung), Notzugang `GHOSTNODE_EMERGENCY_USER_IDS=<Nr. des lokalen Owner-Kontos>`. Abgelehnt wird, wenn das Konto fehlt, nicht Owner ist oder mehrere Owner existieren (dann `@konto` nennen). **Lokale 2FA in Mastodon wird nicht verlangt** (Besitzerin 2026-12-20: „2FA in GhostSocials nicht gebraucht“): hat das Owner-Konto keine (`two_factor_enabled?`, nur lesend), kommt ein klarer Hinweis – der Notzugang ohne Webseite (`/auth/sign_in?lokal=1`) bleibt geschlossen, bis dort TOTP eingerichtet ist (im Fork: `Ghostnode::Gate.emergency_user?`), die Anmeldung geht dann nur über GhostID mit der 2FA der Webseite; das Tor wird trotzdem eingeschaltet. Der Hinweis nennt auch die Wege, nicht ausgesperrt zu sein: Owner-Konto mit der GhostID verknüpfen (`owner-verknuepfen`), und zurück jederzeit als root auf dem Server mit `ghostnode mastodon tor aus` (fällt die Webseite aus, kommt ohne lokale 2FA niemand per Browser hinein). Die übrigen Prüfungen (Owner-Konto, Zertifikat, Webseite, signierter Ping) bleiben. Vor dem Neustart prüft das Skript die OIDC-Konfiguration und einen **signierten Ping** (`state.get`) in einem Wegwerf-Container mit der neuen Umgebung; scheitert etwas oder antwortet Mastodon danach nicht, wird die Umgebung Byte für Byte zurückgelegt. Warnung: beendet **alle** bestehenden Sitzungen einmal. `install|update` lässt die Tor-Umgebung unberührt (`mstdn_sso` überspringt). `tor aus` stellt GATE/Notzugang zurück und legt die bisherige OIDC-App neu an (alter Rückkehr-Pfad). `ghostnode mastodon owner-verknuepfen [@konto] WEBSEITEN-NAME` verknüpft das lokale Owner-Konto mit ihrer GhostID (Identity `openid_connect`, uid = Webseiten-sub); gehört die uid schon zu einem anderen Konto → Abbruch mit Anzeige dieses Kontos, nie automatisch zusammenführen. nginx: `/sidekiq` und `/pghero` nur von 127.0.0.1/::1 und GhostVPN `10.77.0.0/24`, sonst 403 (immer, auch ohne Tor).
- **Backup:** `/etc/ghostnode/backup.d/mastodon.sh` (Teil von `ghostnode-backup`) sichert die Datenbank (`pg_dump -Fc`), `mastodon.conf`, `mastodon.env`, `mastodon-db.env` (Schlüssel) und – mit `ghostnode speicher an mastodon-medien` (`MSTDN_MEDIA_BACKUP=1`) – die Medien. Die Rollback-Dumps liegen bewusst außerhalb des Medien-Backups; Backup-Dateien enthalten Daten **und** Schlüssel zusammen und sind wie Geheimnisse zu behandeln.

**Lizenzen** (alles läuft als eigenständige Programme in unveränderten offiziellen Abbildern; das Script lädt sie nur):

| Teil | Version | Lizenz |
|---|---|---|
| Mastodon (`ghcr.io/mastodon/mastodon`, `mastodon-streaming`) | 4.7.6 | AGPL-3.0 – Quelltext: github.com/mastodon/mastodon (Tag v4.7.6). Unverändert betrieben; wer den Code ändert, muss den geänderten Quelltext den Nutzern anbieten. |
| PostgreSQL (`postgres:17.12-alpine`) | 17.12 | PostgreSQL License (BSD-artig) |
| Valkey (`valkey/valkey:8.1.12-alpine`) | 8.1.12 | BSD-3-Clause. Bewusst statt Redis: Redis ≥ 7.4 steht unter RSALv2/SSPL (8.x zusätzlich AGPLv3); Valkey ist der BSD-lizenzierte, mit Redis 7.2 kompatible Fork der Linux Foundation. |
| Docker CE + Compose-Plugin | `PEL_DOCKER_MAJOR` | Apache-2.0 |
| FediFetcher (github.com/nanos/FediFetcher, nur mit `ghostnode mastodon fetcher an`) | v8.2.5, Commit `0ffc9879b32c499fa43c34938541e16dd631bf97` | MIT – „Copyright (c) Michael Thomas (nanos@thms.uk)“ (LICENSE.md, liegt im Checkout auf dem Server bei). Unverändert betrieben, nichts ins Repository kopiert. Abhängigkeiten (PyPI, feste Hashes): certifi 2026.11.20 (MPL-2.0), charset-normalizer 3.5.3 (MIT), defusedxml 0.7.1 (PSF-2.0), idna 3.20 (BSD-3-Clause), python-dateutil 4.0.0 (BSD-3-Clause), requests 2.34.2 (Apache-2.0), six 1.17.0 (MIT), urllib3 2.8.0 (MIT), xxhash 4.1.0 (BSD-2-Clause) |

## Internes Postfach (📬, Webseite 9.6)

Jedes Konto der Webseite hat die feste Adresse `u<ID>@post.<domain>` (ID-basiert, ändert sich nie). Dienste auf diesem Server
(Gameserver-Panel, Mastodon, später weitere) schicken ihre Mails dorthin; sie erscheinen auf der Webseite unter **📬 Postfach**
(`postfach.php`, Zähler im Menü, Widget, Hinweis in „Mein Bereich → Benachrichtigungen“). Die OIDC-Anmeldung gibt diese Adresse
an Panel und Mastodon (Tor aus) weiter, wenn im Konto keine eigene E-Mail steht (früher: nicht zustellbare `…@users.ghostnode.invalid`).
GhostSocials (Tor an), GhostPictures und die zweite Pixelfed-Instanz bekommen immer nur diese Adresse (mit `email_verified`), nie die private.

| Teil | Was |
|---|---|
| Postfix (Debian-Paket `postfix`, Lizenz **EPL-2.0 / IPL-1.0**) | nimmt **nur lokal** an: `127.0.0.1` und das Gateway `10.95.25.1` des Docker-Netzes `ghostnode-mail` (Bridge `gn-mail0`, über das Mastodon sendet). `mynetworks` = Loopback + dieses Netz, kein offenes Relay, keine MX-Einträge nötig. Port 25 wird nie öffentlich geöffnet – die einzige ufw-Regel erlaubt Port 25 nur über `gn-mail0` an `10.95.25.1`. |
| Zustellung | `post.<domain>` → Pipe-Transport `gnpostfach` → `php tools/inbox-deliver.php EMPFÄNGER` als Web-Benutzer. Unbekanntes Konto → Unzustellbar (67), über 10 MB → abgelehnt (Postfix selbst nimmt im internen Betrieb höchstens 5 MB an). Anhänge werden nie gespeichert, HTML nur streng bereinigt (keine Skripte, keine fremden Bilder). 500 Mails / 50 MB je Konto, 90 Tage (Aufgabe „postfach“). |
| Nach außen | über das SMTP-Konto aus `secrets.env` (`SMTP_*`, wie msmtp), Zugang nur in `/etc/postfix/gn_sasl_passwd` (0600 root). Ohne SMTP-Konto werden Mails an fremde Domains klar abgelehnt. msmtp bleibt für PHP `mail()`; Postfix ersetzt nur das Paket `msmtp-mta`. |
| Dienste | Panel-`.env`: `MAIL_MAILER=smtp`, `127.0.0.1:25`, ohne Anmeldung, Absender `panel@<domain>`. Mastodon: `SMTP_SERVER=10.95.25.1`, Port 25, `SMTP_AUTH_METHOD=none`, `SMTP_ENABLE_STARTTLS=never`, Absender `social@<domain>`. Beides nur, solange dort noch die Vorgaben dieses Scripts stehen – eigene Werte bleiben. |
| Befehl | `ghostnode postfach [status\|test [KONTO-ID]\|an\|aus]` – `aus` stoppt Postfix und stellt Panel/Mastodon zurück (Mails auf der Webseite bleiben). Install/Update richten es mit der Webseite ein (`--skip=postfach` lässt es aus). |

Bestehende Konten in Panel/Mastodon mit `…@users.ghostnode.invalid` behalten diese Adresse: Beide gleichen die E-Mail bei späteren
Anmeldungen nicht ab (Panel sucht nur über die OIDC-Kennung, Mastodon über die Identität). Neue Konten bekommen die interne Adresse.

## Öffentlicher Mailserver (📧, Phase 2 des Postfachs, Webseite 9.7)

Mit `ghostnode mail an` wird aus dem internen Postfach ein echter Mailserver: jedes Konto bekommt zusätzlich **`<benutzername>@<domain>`**
(klein geschrieben; `u<ID>@post.<domain>` bleibt als feste Adresse). `ghostnode mail aus` stellt Phase 1 wieder her (nur lokal, Port 25 zu) –
Mails in den Postfächern bleiben, der DKIM-Schlüssel auch (DNS bleibt gültig). Standard: **aus**.

```bash
ghostnode mail dns            # DNS-Einträge zum Anlegen (MX, A, SPF, DKIM gn2026, DMARC) + PTR-Hinweis für den Server-Anbieter
ghostnode mail an             # einschalten (fragt einmal nach; aus dem Admin-Bereich: RootAdmin-Auftrag „mail_server an“)
ghostnode mail check          # DNS prüfen (auch stündlich per Cron → Admin-Karte „📧 Mailserver“)
ghostnode mail test-ausgang   # ist Port 25 nach außen offen? (nur Verbindung + Gruß + QUIT zu gmail-smtp-in.l.google.com, nichts wird gesendet)
ghostnode mail status | init | sync | relay an|aus|auto | virenscan an|aus | sperrlisten an|aus | aus
```

| Teil | Was |
|---|---|
| Adressen | Benutzername als lokaler Teil, nur `a–z 0–9 . _ -` (Umlaute/Sonderzeichen → nur `u<ID>@post.<domain>`). **Nie** einem Konto: `postmaster, abuse, hostmaster, webmaster, root, admin, noreply, no-reply, mailer-daemon, panel, social, security, info, support`. 📮 **Team-Postfächer** (Migration 28): `contact@`, `info@`, `support@`, `webmaster@`, `admin@` und `postmaster@`, `abuse@`, `hostmaster@`, `security@` (RFC 2142) landen je **einmal** in einem gemeinsamen Postfach der Webseite (Tabelle `team_mail`, keine Kopien mehr bei den RootAdmins); im Postfach umschaltbar mit Recht `admin.mail.read` (Standard `contact@`), Antworten als `contact@ …` mit `admin.mail.write` (Absender „GhostNode Team“), beides nur mit Zwei-Faktor-Anmeldung. `noreply`, `no-reply`, `mailer-daemon`, `root`, `panel`, `social`, `mail`, `dmarc` bleiben unzustellbar. Nach einer Umbenennung (Admin → Benutzer) bleibt der alte Name **90 Tage** Alias (`inbox_alias`) – mit Vorrang vor einem neuen Konto gleichen Namens (Passwort-Mails der bisherigen Person landen nie bei jemand anderem), danach Unzustellbar. `+zusatz` geht. |
| Annahme | Postfix lauscht öffentlich auf Port 25 (ufw-Regel `25/tcp` nur solange an), **postscreen** vor smtpd, `smtpd_relay_restrictions = permit_mynetworks, reject_unauth_destination` (mynetworks bleibt Loopback + Docker-Netz der Dienste – **kein offenes Relay**, keine SMTP-Anmeldung), `reject_non_fqdn_*`, `reject_unknown_sender_domain`, eigene Domains als Absender von außen gesperrt, unbekannte Empfänger schon beim RCPT abgelehnt (5.1.1). Gültige Empfänger kennt Postfix nur aus `/etc/postfix/gn_recipients` – erzeugt alle 2 Minuten von `inbox-deliver.php --export-addresses` als Web-Benutzer (Postfix bekommt nie Zugang zur Datenbank; kaputte Zeilen werden verworfen, bei Fehlern bleibt die alte Liste). 10 MB je Mail, Ratenbegrenzung (anvil), fail2ban-Jail `postfix`. TLS mit dem Let's-Encrypt-Zertifikat `ghostnode`, in das `ghostnode certs` dann `mail.<domain>` aufnimmt (gleiches Webroot-Verfahren; Postfix lädt nach jeder Verlängerung neu). |
| Spam/Viren | **rspamd** als Milter (`127.0.0.1:11332`, Steuerung nur per Unix-Socket 0600): ab 15 Punkten abgelehnt, ab 6 mit `X-Spam-Status: Yes` → Postfach-Ordner **Spam** (Spalte `inbox_mail.spam`). Ohne Redis/Valkey (rspamd läuft ohne; Greylisting, Bayes-Lernen und Ratenbegrenzung von rspamd sind dann aus). Fällt rspamd aus, hält Postfix Mails zurück (`milter_default_action = tempfail`), statt sie ungeprüft/unsigniert durchzulassen. DNS-Sperrlisten (Spamhaus in postscreen + rspamd-RBL-Modul) standardmäßig **aus** – `ghostnode mail sperrlisten an` nur, wenn die Bedingungen passen (Spamhaus: frei nur für kleine, nicht-kommerzielle Nutzung; Anfragen über öffentliche Resolver wie 8.8.8.8 werden geblockt). **ClamAV** optional (`ghostnode mail virenscan an`, braucht ~1–1,5 GB RAM). |
| Ausgang | Postfächer schreiben/antworten in **📬 Postfach** (nur Text, höchstens 10 Empfänger je Mail und 50 in 24 Stunden, Absender immer die eigene Hauptadresse `Anzeigename <name@domain>`, jede Mail im Protokoll mit Zahl + Domains der Empfänger). Die Webseite gibt die Mail an das lokale `sendmail` (Argumente als Liste, `--` vor den Empfängern, nie eine Shell); rspamd signiert mit **DKIM** (Selektor `gn2026`, RSA 2048, Schlüssel `/var/lib/rspamd/dkim/<domain>.gn2026.key`, 0600, nur `_rspamd`, wird nie ausgegeben). Versand **direkt** über Port 25 (braucht PTR `mail.<domain>` beim Server-Anbieter) oder über das SMTP-Konto (`MAIL_RELAY=1` – bei `mail an` automatisch, wenn Port 25 nach außen gesperrt ist; der Anbieter muss die Domain als Absender erlauben). Unzustellbar-Meldungen gehen an die eigene Adresse und landen damit im Postfach des Absenders (`kind = bounce`). |
| Filter (⚙ im Postfach) | je Konto eigene Ordner (≤ 30), **Papierkorb** (nach 30 Tagen geleert), Stern, **Regeln** (≤ 50, bei der Zustellung in `inbox-deliver.php` der Reihe nach; erster Treffer beendet, außer „weiter prüfen“): Von/An/Betreff/Text enthält/ist gleich/endet auf (ohne Groß/klein, keine regulären Ausdrücke → kein ReDoS), Spam-Punkte über X, Anhang entfernt → verschieben, gelesen, Stern, löschen (= Papierkorb, nie endgültig), Absender sperren; Test einer Regel gegen die letzten 20 Mails. **Sperr-/Erlaubt-Liste** (Adresse oder Domain): gesperrt → Papierkorb, erlaubt → nie im Spam-Ordner (die Ablehnung durch Postfix/rspamd bleibt). **Abwesenheitsnotiz** (Zeitraum, Text): höchstens eine Antwort je Absender in 7 Tagen und 50 am Tag, nie an Spam, Listen (`List-*`, `Precedence: bulk/list/junk`), `Auto-Submitted`, noreply/mailer-daemon/postmaster, eigene Adressen; mit `Auto-Submitted: auto-replied` (RFC 3834), braucht `mail.send`. **Automatisches Weiterleiten nach außen gibt es bewusst nicht** (Spam-Rückläufer; bräuchte SRS) – später. |
| Wer schreiben darf | neues Recht **`mail.send`** – standardmäßig nur Administratoren (haben alle Rechte); Admins geben es weiteren Rollen in der Rollenverwaltung. Zusätzlich: Konto aktiv und nicht abgelaufen, keine „Ansicht als Rolle“, und Konten unter 3 Tagen schreiben noch nicht (außer Administratoren). Panik/NSFW-Regeln sind davon unberührt. |
| Admin | Karte **📧 Mailserver** im Bereich 🖥 Server: an/aus, Postfix/rspamd, Ausgang, TLS, DKIM, Warteschlange, letzte 24 h (Postfix-Protokoll: an/raus/abgewiesen/unzustellbar; Postfächer: zugestellt/Spam/angeschrieben), DNS-Prüfung. RootAdmin: Knopf „Mailserver an/aus“ (Auftrag `mail_server` nur mit `an|aus`, protokolliert, Server-Code wie alle Aufträge). |
| Dateien | `/etc/ghostnode/mail.conf` (`MAIL_ON`, `MAIL_DOMAIN` = Standard die Domain der Webseite, `MAIL_RELAY`, `MAIL_RBL`, `MAIL_VIRUS`, `MAIL_IPV6`), `/etc/postfix/gn_recipients`, `gn_own_sender`, `/etc/rspamd/local.d/*` (vom Script), `/etc/cron.d/ghostnode-mail`, `/etc/fail2ban/jail.d/ghostnode-mail.conf`, `/var/lib/ghostnode/mail.json` (Stand für den Agent, ohne Schlüssel). |

⚠ Der **MX-Eintrag leitet alle Mails der Domain** auf diesen Server – Postfächer bei einem anderen Anbieter (z. B. die bisherige Kontaktadresse)
bekommen danach nichts mehr. Vorher umziehen oder `MAIL_DOMAIN` in `/etc/ghostnode/mail.conf` auf eine eigene (Unter-)Domain setzen.
Port 25 von außen lässt sich vom Server selbst nicht prüfen (mit einem externen SMTP-Test nachsehen). Viele Anbieter sperren ausgehend Port 25 für neue Server
– dann `MAIL_RELAY=1` oder beim Anbieter freischalten lassen; PTR setzt man im Kundenbereich des Server-Anbieters.

**Lizenzen** (Debian-Pakete der Distribution, unverändert; Version = die der Debian-Version, Sicherheitsupdates über `unattended-upgrades`):

| Teil | Lizenz |
|---|---|
| Postfix (`postfix`) | EPL-2.0 / IPL-1.0 |
| rspamd (`rspamd`) | Apache-2.0 |
| ClamAV (`clamav-daemon`, `clamav-freshclam`, nur mit Virenscan) | GPL-2.0 |
| dig (`dnsutils`/`bind9-dnsutils`, nur für `mail check`) | MPL-2.0 |

**Phase 3** (Mail-Programme per IMAP/POP3/SMTP und der Webmailer) ist gebaut – siehe den nächsten Abschnitt.

## Mail-Programme und Webmail (📱 / 🌐, Phase 3 des Postfachs, Webseite 9.6)

Thunderbird, Outlook und die Mail-App auf dem Handy lesen und schreiben über **IMAP/POP3/SMTP**; im Browser gibt es dazu den Webmailer
**Roundcube** unter `https://mail.<domain>/`. Beides ist **aus**, bis du es einschaltest – `ghostnode update` schaltet nichts von selbst an
und hält nur, was an ist.

```bash
ghostnode mail an                 # Voraussetzung: öffentlicher Mailserver (siehe oben) + Zertifikat für mail.<domain>
ghostnode mail programme an       # Dovecot + Postfix-Submission + Firewall-Ports 993/995/587/465
ghostnode mail webmail an         # Roundcube unter https://mail.<domain>/ (braucht „programme an“)
ghostnode mail dns                # zeigt zusätzlich die (freiwilligen) Einträge für die automatische Einrichtung
ghostnode certs                   # nimmt autoconfig./autodiscover.<domain> ins Zertifikat, sobald die Einträge stehen
ghostnode mail check              # Dienste, Ports, Zertifikat (keine Anmeldung mit echten Konten)
ghostnode mail programme status | aus      ghostnode mail webmail status | aus | update
```

Danach in der Webseite: **Admin → Rollen** das Recht `mail.webmail` vergeben (wer den Webmailer öffnen darf; Senden braucht wie im Postfach
zusätzlich `mail.send`). Jedes Konto findet unter **📬 Postfach → 📱 Mail-Programm** Server, Ports und den Knopf „🔑 App-Passwort erstellen“.

| Was | Wie |
|---|---|
| Angaben fürs Mail-Programm | Server `mail.<domain>` · IMAP **993** (SSL/TLS) · POP3 **995** (SSL/TLS) · SMTP **465** (SSL/TLS) oder **587** (STARTTLS) · Benutzername = volle eigene Adresse (`<name>@<domain>` oder `u<ID>@post.<domain>`) · Passwort = ein **App-Passwort** |
| App-Passwörter | 24 Zeichen (in Vierergruppen angezeigt, Bindestriche/Leerzeichen/Großschreibung egal), nur **einmal** sichtbar, in der Datenbank nur als `password_hash` (Tabelle `mail_app_pw`, Migration 8), höchstens 10 je Konto, einzeln widerrufbar, „zuletzt benutzt“ mit Dienst und IP. Das **Webseiten-Passwort wird nie angenommen** (und bleibt mit 2FA nur für die Webseite). |
| Rechte | Lesen (IMAP/POP3/Filter): jedes aktive Konto mit App-Passwort. Senden (SMTP): zusätzlich alles, was das Schreiben im Postfach verlangt (`mail.send`, Konto ≥ 3 Tage, Mailserver an). Webmail: `mail.webmail`, bei **jeder** Verbindung neu geprüft – entzogen heißt sofort draußen. |
| Anmeldung (Technik) | **Dovecot 2.3:** `passdb checkpassword` → Helfer `/usr/local/lib/ghostnode/gn-mail-auth` (läuft als Benutzer `dovecot`, bekommt Name+Passwort auf Dateinummer 3, nie als Argument). **Dovecot 2.4** (dort gibt es `checkpassword` nicht mehr): `passdb lua` (Paket `dovecot-auth-lua`) mit `/usr/local/lib/ghostnode/gn-mail-auth.lua` – dieselbe Anfrage über den eingebauten HTTP-Client von Dovecot, ohne fremdes Programm; der auth-worker läuft dafür als `dovecot` statt root. Beide fragen `http://127.0.0.1:<Apache>/mailauth.php` mit gemeinsamem Geheimnis (Datei, nie in der Konfiguration). `mailauth.php` antwortet nur dem Server selbst (über nginx kommt nie 127.0.0.1 an) und nur mit dem Geheimnis – von außen immer 404. Rechte, Bremse (in 15 Minuten 10 Fehlversuche je Adresse von derselben IP, 30 je IP bzw. je IPv6-/64 – nie über alle IPs, damit niemand ein fremdes Postfach aussperren kann), Protokoll: `inc/modules/mailprog.php`. Kein Zwischenspeicher in Dovecot → Widerruf wirkt sofort. Zusätzlich fail2ban-Jail `ghostnode-dovecot` mit **eigenem Filter** (`/etc/fail2ban/filter.d/ghostnode-dovecot.conf`): der mitgelieferte `dovecot`-Filter von fail2ban 1.1 erkennt die Zeilen von Dovecot 2.4 („Login aborted … (auth_failed)“) nicht; der eigene ist am Zeilenanfang verankert, damit eingeschleuster Text keine fremde IP sperren kann. |
| Herkunft | App-Passwörter gelten nur von außen, **nicht** von 127.0.0.1 (so lässt sich `mail.webmail` nicht über das Anmeldeformular von Roundcube umgehen); das Webmail-Sitzungspasswort gilt nur von 127.0.0.1. |
| Speicher | Dovecot aus den Paketen der Distribution, **Version 2.3** (Debian 12, Ubuntu 22.04/24.04) **und 2.4** (Debian 13, Ubuntu 26.04) – erkannt über `dovecot --version`; für 2.4 schreibt das Script die Konfiguration in der neuen Sprache (`dovecot_config_version`, `mail_driver`/`mail_path`, `ssl_server_cert_file`, benannte `passdb`/`userdb`/`quota`/`sieve_script`-Blöcke). Andere Versionen werden abgelehnt statt halb eingerichtet. Nach einem Upgrade der Distribution stellt `ghostnode update` von selbst um. Maildir unter `/var/vmail/u<ID>` (Benutzer `vmail`, 0700), 1024 MB je Postfach (`MP_QUOTA_MB` in `/etc/ghostnode/mailprog.conf`), Ordner Drafts/Sent/Junk/Trash/Archive mit Sondernutzung; Junk und Trash leeren sich nach 30 Tagen. Die eigene `dovecot.conf` ersetzt die des Pakets vollständig (kein PAM, keine System-Konten; Original: `dovecot.conf.gn-orig`). |
| Zustellung | **doppelt**: jede Mail geht wie bisher ins Postfach der Webseite (Pipe → Datenbank) **und** als Kopie per LMTP nach Dovecot – über `virtual_alias_maps` „adresse → adresse, u<ID>@mailbox.ghostnode.invalid“ (Liste aus der Webseite, alle 2 Minuten mit `ghostnode mail sync`). Die interne Domain `mailbox.ghostnode.invalid` wird von außen nie angenommen. Team-Adressen (contact@, postmaster@ …) liegen nur im Team-Postfach der Webseite, nicht in Dovecot. Spam (`X-Spam-Status: Yes` von rspamd) sortiert ein Sieve-Skript vor den eigenen Regeln in **Junk**. |
| Senden | Postfix-Dienste `587` und `465` (eigener Block in `master.cf`): nur mit TLS, nur angemeldet (SASL über Dovecot), Absender nur die eigenen Adressen (`smtpd_sender_login_maps` + `reject_sender_login_mismatch`), höchstens 10 Empfänger je Mail, **Tagesgrenze gemeinsam mit dem Postfach** (50 Empfänger in 24 h) über den Policy-Dienst `tools/mail-policy.php` (läuft als Web-Benutzer; prüft `mail.send` bei jeder Mail neu; Ausfall = 451, nie durchlassen). DKIM signiert der vorhandene rspamd-Milter. **Port 25 bleibt ohne Anmeldung** und ohne Relay – alle SASL-Einstellungen stehen nur an den beiden Submission-Diensten. Die Kopie in „Gesendet“ legt das Mail-Programm selbst per IMAP ab (wie üblich). |
| Filter | ManageSieve nur auf `127.0.0.1:4190` (für den Webmailer: Filter + Abwesenheitsnotiz). Weiterleiten nach außen ist aus (`sieve_max_redirects = 0`), Abwesenheitsnotiz höchstens einmal am Tag je Absender, Absender = die Hauptadresse des Kontos. |
| Automatische Einrichtung | `https://<domain>/.well-known/autoconfig/mail/config-v1.1.xml` (Thunderbird) und `https://<domain>/autodiscover/autodiscover.xml` (Outlook) gehen sofort; mit den DNS-Einträgen unten auch `autoconfig.<domain>` / `autodiscover.<domain>` (eigener nginx-Block, nur diese zwei Pfade). Apple: Profil-Datei aus dem Postfach (`.mobileconfig`, unsigniert – iOS zeigt „Nicht signiert“). Nirgends ein Passwort. |
| Webmail (Roundcube) | feste Version aus den GitHub-Releases (`RC_VERSION`, `RC_SHA256`, `RC_GPG_FPR` oben im Script): das „complete“-Archiv wird gegen die **feste SHA-256** und die **Signatur des Release-Schlüssels** geprüft – stimmt etwas nicht, wird nichts entpackt. Code in `/var/www/roundcube` (root, nur lesbar; `installer/` entfernt), nginx zeigt nur auf `public_html`, eigener PHP-FPM-Pool und Benutzer `roundcube` (`open_basedir`), SQLite in `/var/lib/roundcube/db` (0700), Protokoll `/var/log/roundcube`. Plugins: archive, zipdownload, markasjunk, managesieve + eigenes `ghostnode_look` (Zusatz-CSS über dem Skin Elastic, dunkel, Cyan/Gold; Quelle `server/themes/roundcube-ghostnode`). |
| Anmeldung am Webmailer | **„Mit GhostID anmelden“** (OIDC, Dienst-App „🌐 GhostNode-Webmail“, ohne Zustimmungs-Seite wie Panel/Mastodon). Roundcube nutzt seine eingebaute Einstellung `oauth_password_claim`: Die Webseite gibt **nur dieser App** im `userinfo` die Mail-Adresse (`gn_mail_address`) und ein **12-Stunden-Sitzungspasswort** (`gn_mail_pw`, nur als SHA-256 gespeichert, höchstens 5 Sitzungen je Konto) – damit meldet sich Roundcube per IMAP/SMTP (immer TLS, Zertifikat gegen `mail.<domain>` geprüft) an. Bewusst **kein Master-Passwort** (ein Generalschlüssel für alle Postfächer) und **kein XOAUTH2** (bräuchte die OAuth2-Anbindung von Dovecot samt Abfrage-Endpunkt und Zwischenspeicher). Nach 12 Stunden meldet Roundcube nahtlos neu an. |
| Firewall | 993, 995, 587, 465 werden mit „programme an“ in ufw geöffnet und sind dann **geschützte System-Ports** (Admin → 🧱 Firewall kann sie nicht überschreiben); „aus“ schließt sie wieder. 4190 wird nie geöffnet. |
| Backup | Hook `/etc/ghostnode/backup.d/mailprog.sh`: `mail-postfaecher.tar.gz` (ganz `/var/vmail`) und `webmail-datenbank.tar.gz` (`/var/lib/roundcube/db`) im täglichen `ghostnode-backup`. Wiederherstellen: `tar -xzf mail-postfaecher.tar.gz -C /var` und `tar -xzf webmail-datenbank.tar.gz -C /var/lib/roundcube`, danach `chown -R vmail:vmail /var/vmail` und `chown -R roundcube:roundcube /var/lib/roundcube`. |
| Dateien | `/etc/ghostnode/mailprog.conf` (`MP_ON`, `MP_QUOTA_MB`, `RCW_ON`, Roundcube-Version), `/etc/ghostnode/mailprog.env` (Geheimnis Helfer ↔ Webseite, 0640 root:ghostnode), `/etc/ghostnode/roundcube.env` (des_key, OIDC-Geheimnis; 0600 root), Arbeitskopien für die Dienste in `/etc/ghostnode-mail/` (`mail-auth.secret` 0640 root:dovecot, `roundcube.env` 0640 root:roundcube – diese Dienste dürfen `/etc/ghostnode` nicht betreten), `/etc/dovecot/dovecot.conf` + `gn-users`, `/etc/postfix/gn_mailprog_alias` + `gn_mailprog_senders`, `/var/lib/ghostnode/sieve/spam.sieve`. Geheimnisse erscheinen nie auf dem Bildschirm oder in einer Befehlszeile. |

**DNS für die automatische Einrichtung** (freiwillig, `ghostnode mail dns` zeigt die fertigen Zeilen): `autoconfig.<domain>` und
`autodiscover.<domain>` als A-Einträge auf den Server (danach `ghostnode certs`), dazu SRV `_imaps._tcp` → `0 1 993 mail.<domain>.`,
`_pop3s._tcp` → `10 1 995`, `_submissions._tcp` → `0 1 465`, `_submission._tcp` → `10 1 587`, `_autodiscover._tcp` → `0 1 443 autodiscover.<domain>.`

**Abschalten:** `ghostnode mail webmail aus` nimmt nur den Webmailer weg (nginx-Block, OIDC-App; Einstellungen/Adressbücher bleiben).
`ghostnode mail programme aus` schließt die Ports, stoppt Dovecot und stellt Postfix zurück – **Postfächer in `/var/vmail` bleiben liegen**,
nichts wird gelöscht. `ghostnode mail aus` schaltet die Mail-Programme mit ab.

**Bekannte Grenzen (bewusst, später):**
- Postfach der Webseite und IMAP sind **zwei Kopien**: gelesen/gelöscht/verschoben wird je Seite getrennt; im Postfach der Webseite geschriebene
  Mails stehen nur dort unter „Gesendet“. Eine gemeinsame Ablage (Webseite liest per IMAP) ist der nächste Schritt.
- Mails, die **vor** dem Einschalten ankamen, liegen nur im Postfach der Webseite (keine Übernahme ins Maildir).
- Die Abwesenheitsnotiz im Postfach der Webseite und die im Webmailer sind getrennt – nur eine von beiden einschalten.
- Beim Senden über SMTP wird der Absender im Umschlag erzwungen; die Kopfzeile „From:“ prüft Postfix nicht. Jede Mail trägt die Anmeldung im
  `Received`-Kopf (`Authenticated sender`), Missbrauch ist damit nachvollziehbar.
- Wird ein Konto gelöscht, bleibt sein Maildir liegen (kein automatisches Löschen von Nutzerdaten) – von Hand: `rm -rf /var/vmail/u<ID>`.
- Die Verbindung Helfer → Webseite kostet je Anmeldung einen kurzen PHP-Aufruf; der Webmailer öffnet je Seitenaufruf eine IMAP-Verbindung.

**Lizenzen** (eigenständige Programme, unverändert):

| Teil | Version | Lizenz |
|---|---|---|
| Dovecot (`dovecot-core`, `-imapd`, `-pop3d`, `-lmtpd`; unter 2.4 zusätzlich `dovecot-auth-lua` – bei Ubuntu aus „universe“) | Debian-/Ubuntu-Paket, 2.3.x oder 2.4.x, Sicherheitsupdates über `unattended-upgrades` | MIT und LGPL-2.1 |
| Pigeonhole (`dovecot-sieve`, `dovecot-managesieved`) | Paket der Distribution | LGPL-2.1 |
| Roundcube Webmail (roundcube/roundcubemail, „complete“-Archiv mit den mitgelieferten Bibliotheken) | **1.7.7**, SHA-256 `cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb`, Signatur des Schlüssels `F3E4C04BB3DB5D4215C45F7F5AB2BAA141C4F7D5` („Roundcube Developers“) | GPL-3.0-or-later (mit Ausnahmen für Skins und Plugins); Skin Elastic CC BY-SA 3.0 |
| Plugin `ghostnode_look` (`server/themes/roundcube-ghostnode`) | eigener Code | GPL-3.0-or-later |

Neue Roundcube-Version: `RC_VERSION` und `RC_SHA256` oben im Script ändern (Prüfsumme von roundcube.net/download bzw. der Release-Seite), Tests
laufen lassen, dann auf dem Server `ghostnode mail webmail update` – die alte Fassung bleibt als `/var/www/roundcube.alt` liegen.

## Mailcow (✉️, ersetzt den eigenen Mail-Stack in Stufen – Webseite 9.6)

`ghostnode mailcow …` richtet **mailcow-dockerized** als eigene Rolle ein und löst damit Postfix, Dovecot, rspamd und Roundcube ab
(Abschnitte „Öffentlicher Mailserver“ und „Mail-Programme und Webmail“ oben). Der Umstieg läuft in Stufen und lässt sich jederzeit
zurücknehmen; **nie wird dabei etwas gelöscht oder deinstalliert**. Nichts davon passiert ohne den Befehl – `ghostnode update` hält
Mailcow nur aktuell, wenn es eingerichtet ist, und schaltet nie von selbst um.

**Voraussetzungen:** Webseite auf diesem Server (Rolle `alles`), **RAM ≥ 6 GB** (unter 6 GB bricht die Einrichtung ab; ClamAV läuft erst
ab 8 GB mit), ≥ 20 GB frei unter `/var/lib`, amd64/arm64, DNS für `mail.<domain>` (A-Eintrag auf diesen Server). Docker kommt aus
derselben Paketquelle wie bei Panel und Mastodon.

| Stufe | Befehl | Was passiert |
|---|---|---|
| 1 | `ghostnode mailcow install` | Mailcow läuft **neben** dem bisherigen Stack: Weboberfläche/API nur `127.0.0.1:18097`, Mail-Ports nur `127.0.0.1:10025/10465/10587/10993/10995/14190`. Von außen ändert sich nichts. Start-Passwort der Verwaltung wird sofort ersetzt (`/etc/ghostnode/mailcow-admin.txt`, nur root). |
| 2 | `ghostnode mailcow sync` · `ghostnode mailcow import` | Domains, Postfächer aus den Webseiten-Konten, Aliasse, Admin-Postfach, no-reply; vorhandener DKIM-Schlüssel (Selektor `gn2026` – der DNS-Eintrag bleibt gültig); alte Mails aus `/var/vmail/u<ID>` und aus dem Postfach der Webseite. Beliebig oft wiederholbar, die Quelle wird nur gelesen. |
| 3 | `ghostnode backup` · `ghostnode mailcow umschalten` | Verlangt ein Backup, das höchstens 6 Stunden alt ist, ein gültiges Zertifikat für `mail.<domain>` und eine erreichbare API. Hält Postfix, Dovecot, rspamd und ClamAV an (Dienste abgemeldet, Cron pausiert, nginx-Blöcke von Roundcube/Autoconfig abgeschaltet) und gibt Mailcow die Ports **25, 465, 587, 993, 995, 4190**. Sind die Ports danach noch belegt oder startet Mailcow nicht, läuft sofort wieder der alte Stack. |
| 4 | `ghostnode mailcow zurueck` | Mailcow gibt die Ports zurück (läuft parallel weiter), der alte Stack startet wieder – genau die Dienste, die vorher liefen; msmtp, Panel- und Mastodon-Mail, Firewall und nginx wie vor dem Umschalten. Mails, die inzwischen nur in Mailcow angekommen sind, bleiben dort. |

Weitere Befehle: `ghostnode mailcow status` (Stufe, Version, Container, nächste Schritte), `logs`, `update`, `remove` (nur im
parallelen Betrieb; Container weg, Postfächer in den Docker-Volumes `mailcowdockerized_*`, `mailcow.conf` und Schlüssel bleiben).
Solange Mailcow die Ports hält, lehnen `ghostnode mail an|programme|webmail …` und `ghostnode postfach an|aus` mit einem Hinweis ab –
kein Update startet den alten Stack versehentlich wieder.

**Netz und Zertifikate:** Mailcows eigenes nginx lauscht nur an `127.0.0.1`. Davor steht unser nginx (`mail.<domain>`, dazu
`autoconfig.`/`autodiscover.<domain>`, wenn sie im Zertifikat stehen) mit unseren Let's-Encrypt-Zertifikaten; in Mailcow ist
`SKIP_LETS_ENCRYPT=y` gesetzt. Das Zertifikat wird nach `/opt/ghostnode/mailcow/data/assets/ssl` kopiert, ein eigener Verlängerungs-Hook
(`/etc/letsencrypt/renewal-hooks/deploy/ghostnode-mailcow.sh`) erneuert die Kopie und startet Postfix/Dovecot/nginx im Container neu.
Steht `mail.<domain>` in keinem vorhandenen Zertifikat, holt das Script ein eigenes (Webroot). Ohne Zertifikat gibt unser nginx
Mailcow nicht nach außen frei (nur ACME + 503), und `umschalten` verweigert. Den API-Schlüssel-Kopf (`X-API-Key`) reicht unser nginx
nie durch – die API ist nur vom Server selbst benutzbar.

**IPv6:** Die Mail-Ports werden nach dem Umschalten bewusst nur über IPv4 gebunden (`0.0.0.0:25` usw., `ENABLE_IPV6=false`). Mit dem
Docker-Standard sähe Postfix im Container bei IPv6-Verbindungen die Adresse des Docker-Netzes und würde ihr vertrauen – ein offenes
Relay (Mailcow-Doku „Disable IPv6“). Für `mail.<domain>` deshalb **keinen AAAA-Eintrag** anlegen (die Weboberfläche läuft über unser
nginx und wäre davon unabhängig, Mailserver fragen aber denselben Namen ab). `ghostnode check` meldet einen Fehler, falls Port 25
doch über IPv6 lauscht.

**DNS** (wie beim bisherigen Mailserver, `ghostnode mail dns` zeigt die Werte): `mail.<domain>` A, MX für `<domain>` und
`post.<domain>` auf `mail.<domain>`, SPF (`v=spf1 mx -all`), DKIM `gn2026._domainkey.<domain>` (bleibt, weil der Schlüssel übernommen
wird), DMARC (`rua=mailto:dmarc@<domain>` landet im Admin-Postfach), PTR beim Server-Anbieter. Neu und freiwillig: `autoconfig.` und
`autodiscover.<domain>` (CNAME auf `mail.<domain>`) für die automatische Einrichtung von Mail-Programmen.

**Konten:** Die Webseite gleicht alle 5 Minuten ab (Aufgabe „✉️ Mailcow-Abgleich“, `inc/modules/mailcow.php`; von Hand
`ghostnode mailcow sync`):

- Recht `mail.webmail` oder `mail.send` → Postfach **an** (Anmeldung an Mailcow/SOGo über „Mit GhostID anmelden“, Mail-Programme mit
  App-Passwörtern aus der Mailcow-Oberfläche – nie mit dem Webseiten-Passwort).
- aktives Konto ohne diese Rechte → **nur Empfang**, Anmeldung gesperrt (damit Mails von Panel und Mastodon weiter im Postfach der
  Webseite ankommen). Wer nur Konten mit Recht ein Postfach geben will: Einstellung `mailcow_scope` = `rechte`.
- Bann, abgelaufen, deaktiviert oder gelöscht → Postfach **gesperrt**, nie gelöscht. Umbenennung → das Postfach wandert mit, die alte
  Adresse bleibt Alias.
- Reservierte Namen (`admin`, `contact`, `mail`, `postmaster`, `abuse`, `no-reply`, `noreply`, `hostmaster`, `webmaster`, `root`,
  `security`) sind für neue Benutzernamen gesperrt; ein altes Konto mit so einem Namen behält ihn, bekommt aber nie diese Adresse.
- Von Hand in Mailcow angelegte Postfächer und Aliasse fasst der Abgleich nie an.

**GhostMail-Postfach beantragen (Zentrale → „✉️ GhostMail-Anträge“, Mein Bereich → „✉️ GhostMail“, `inc/modules/mailreg.php`):** Mitglieder mit
2FA wählen Namen + Domain und bekommen ein **zusätzliches** Postfach (der Abgleich oben fasst es nie an). Die Webseite ruft dafür dieselbe lokale
Mailcow-API wie der Abgleich auf (Schlüssel nur in `mailcow.env`, keine neue Root-Agent-Aktion). Anlegen: Postfach **aus** (Zufallspasswort, das niemand
kennt) → Sende-Grenze `rl-mbox` (Vorgabe 50 Mails/h) → **an**; das eigene Passwort setzt die Person danach selbst im Formular (geht nur an Mailcow, nie in
Datenbank/Protokoll). Entscheiden: Besitzerin oder Recht `mail.admin` (Vorgabe-Modus „Verwaltung prüft“, alternativ „automatisch“); Einstellungen
(Modus, Domains, Postfächer je Konto, Speicher, Sende-Grenze, Mindestalter, 2FA-Pflicht): Besitzerin oder `system.manage`. **Zweite Domain (z. B. spukpost.de):**
`ghostnode mailcow domain add spukpost.de` (zeigt den DKIM-Eintrag; MX/SPF/DKIM/DMARC trägt die Besitzerin selbst im DNS ein), dann die Domain in der
Zentrale unter „Einstellungen → Domains“ eintragen – erst dann ist sie im Antragsformular wählbar; ohne Domain in Mailcow schlägt das Anlegen sauber
fehl (Zustand „Fehler“, wiederholbar). Konto gesperrt/gebannt/abgelehnt/gelöscht → Postfach ruhend (in Mailcow aus, nie gelöscht), kommt von selbst zurück.

**Startseite mit Anmeldung für die zweite Domain (`ghostnode mailcow domain seite <domain> an|aus|status`, `mailstart.php`):** `https://<domain>/`
zeigt den Domainnamen, „Anmelden“ (Webmail `https://mail.<Hauptdomain>/SOGo/`), „Postfach anlegen“ (Hauptseite → Mein Bereich → GhostMail, Login mit
GhostID, Domain vorausgewählt), „Mail-Programm einrichten“, Impressum und Datenschutz. „Postfach anlegen“ erscheint nur, wenn die Antrags-Funktion an
und die Domain dort eingetragen ist. Keine Eingaben, keine Cookies, kein JavaScript, kein Zugriffsprotokoll.

1. Voraussetzung: Die Domain ist in Mailcow (`ghostnode mailcow domain add <domain>`), Webseite aktuell (`ghostnode update`).
2. DNS beim Anbieter: `@ A <IP dieses Servers>`, wahlweise `www A <IP dieses Servers>` (`www` leitet dann auf die Domain um). Ein `AAAA`-Eintrag darf
   nur auf diesen Server zeigen oder muss weg. MX, SPF, DKIM, DMARC, `autoconfig`, `autodiscover` bleiben unverändert.
3. `ghostnode mailcow domain seite <domain> an` – eigenes Let's-Encrypt-Zertifikat (`gn-mailseite-<domain>`), eigener nginx-Block
   `ghostnode-mailseite-<domain>.conf` (nur `/`, `/start.css`, `/bild.svg`, `/robots.txt`, ACME; sonst 404). Ohne DNS nur 503 und ein Hinweis.
4. `ghostnode mailcow domain seite <domain> status` prüft; `ghostnode update` zieht den Block nach; `… aus` entfernt nur Block, eigenes Zertifikat
   und den Eintrag in `/etc/ghostnode/mailseite.domains`.

Gibt es für die Domain schon einen nginx-Block, der nicht von diesem Befehl stammt (z. B. Zweit-Domain der Webseite), bleibt er unverändert und der
Befehl meldet die Datei.

**Persönliche Seite unter eigener Domain (`ghostnode loona domain <domain> an|aus|status`, Modul `91-loona.sh`):** `https://<domain>/` und
`/<unterseite>` zeigen `loona.php` als reine Leseansicht (Gast, keine Sitzung, keine Cookies, kein Zugriffsprotokoll, strenge CSP); alles andere ist
eine neutrale 404. Solange die Seite nicht „öffentlich“ geschaltet ist, steht dort nur „Hier ist noch nichts.“. `/loona.php` der Webseite zeigt die
Seite nur der Besitzerin (zum Ansehen und Bearbeiten); alle anderen bekommen dort dieselbe 404 wie bei einer Adresse, die es nicht gibt – ohne
Weiterleitung oder Hinweis auf die eigene Domain. „Öffentlich“ wirkt also nur unter der eigenen Domain. Die Texte der Seite ändert die Besitzerin dort über „Texte bearbeiten“ (gespeichert
werden nur Abweichungen von den Vorgaben in den `settings` `loona_texte`/`loona_texte_alt`, also im Datenbank-Backup); sie gelten sofort auch unter der eigenen Domain.

1. DNS: `@ A <IP dieses Servers>`, wahlweise `www A …` (leitet um). Die Domain darf weder Webseite, Unterdomain noch Mailserver sein und keinen
   anderen nginx-Block haben (auch keine Mail-Startseite).
2. `ghostnode loona domain <domain> an` – eigenes Zertifikat `gn-loona-<domain>`, eigener Block `ghostnode-loona-<domain>.conf`. Die Domain steht nur
   in `/etc/ghostnode/loona.domains` und `loona.public`.
3. `… status` prüft, `ghostnode update` zieht nach (auch neue Unterseiten), `… aus` entfernt Block, Zertifikat und Einträge.

Hinweis: Beide Adressen liegen auf demselben Server (gleiche IP). Aufrufe über die IP-Adresse oder fremde Namen beantwortet nginx nicht
(Standard-Blöcke `00-ghostnode-default-*.conf`: HTTPS lehnt den Handshake ab, HTTP schließt die Verbindung, ACME bleibt bedient; der Port-80-Block
entsteht nur mit Hauptzertifikat, sonst bliebe die Webseite nicht über die IP erreichbar).

**Zweite Adresse für alle (`ghostnode mailcow domain fueralle <domain> an|aus` bzw. Zentrale → „✉️ GhostMail-Anträge“ → „Zusätzliche Domains für alle
Konten“):** Jedes Konto mit Postfach bekommt zusätzlich `name@<domain>` als Alias auf dasselbe Postfach (gemeinsames Login, Speicher, Sende-Grenzen; als
Absender in SOGo und im Postfach der Webseite wählbar). Neue Konten spätestens nach dem nächsten Abgleich (Aufgabe alle 5 Minuten). Von Hand angelegte
Aliasse und Postfächer bleiben unverändert – belegte Adressen stehen in der Verwaltung als Konflikt. Die Alias-Grenze der Domain hebt der Abgleich bei
Bedarf an. `postmaster@`/`abuse@` der Domain gehen ans Admin-Postfach, sofern frei. „aus“ schaltet die eigenen Aliasse ab, löscht nichts.

**Admin-Postfach:** geteiltes Postfach `contact@<domain>` (ohne eigene Anmeldung) mit den Aliassen `admin@`, `mail@`, `postmaster@`,
`abuse@`, `hostmaster@`, `webmaster@`, `root@`, `security@`, `dmarc@`. Zugriff für alle mit dem Recht `mail.admin` über die
Mailcow-Postfach-Gruppe „GhostNode Admin-Postfach“ (IMAP-Freigabe unter „Shared“, Senden als diese Adressen) – der Abgleich setzt und
entzieht die Mitgliedschaft. System-Mails (Webseite über msmtp, Panel, Mastodon) gehen nach dem Umschalten als `no-reply@<domain>` per
Submission raus; Mails an `no-reply@`/`noreply@` bekommen eine kurze automatische Antwort mit dem Hinweis auf `contact@`.
Im Postfach der Webseite erscheint `contact@` als 📮 Team-Postfach (Recht `admin.mail.read`/`admin.mail.write`, unabhängig von `mail.admin`): die
Aufgabe holt es alle 5 Minuten per IMAP in die Übersicht, gelesen/Papierkorb wird zurückgespiegelt, Antworten gehen als `contact@`.

**Postfach der Webseite:** bleibt die schnelle Übersicht. Nach dem Umschalten holt es neue Mails per IMAP aus Mailcow (Dovecot-Master-
Benutzer, kein Passwort der Person), sendet über Mailcows Submission, legt eine Kopie in „Sent“ ab und spiegelt gelesen/ungelesen/
Papierkorb zurück. Erkannt wird das allein an `/etc/ghostnode/mailcow.env` (`MCOW_LIVE='1'`) – ohne die Datei läuft alles wie bisher.
Anhänge, Kalender und Kontakte gibt es im Webmailer (SOGo); die Karte „✉️ Mail“ in der Zentrale → Mein Konto zeigt die Wege dorthin
und die Angaben für Mail-Programme inkl. CalDAV/CardDAV (Link zur Mailcow-Verwaltung nur mit `mail.admin`).

**Geheimnisse:** nur in `/etc/ghostnode/mailcow.env` (0640 root:Web-Benutzer): API-Schlüssel, Dovecot-Master-Passwort,
no-reply-Passwort – einmal erzeugt, nie überschrieben, nie auf dem Bildschirm, nie in Befehlszeilen. Mailcows eigene Datenbank-
Passwörter stehen nur in `/opt/ghostnode/mailcow/mailcow.conf` (0600 root), das erste Admin-Passwort in
`/etc/ghostnode/mailcow-admin.txt` (0600 root – dort bitte gleich Zwei-Faktor einrichten), die Mail-Einstellungen von Panel/Mastodon
vor dem Umschalten in `/etc/ghostnode/mailcow-vorher.env` (0600 root, für `zurueck`).

**Firewall:** Die Mail-Ports bleiben System-Ports (`ghostnode firewall` kann sie weder öffnen noch schließen). Weil Docker an ufw
vorbei veröffentlicht, trägt `umschalten` sie zusätzlich in `/etc/ghostnode/docker-ports.conf` ein (Kette `DOCKER-USER`,
`ghostnode-docker-fw`); `zurueck` nimmt genau diese Einträge und nur die selbst geöffneten ufw-Regeln wieder heraus. Mailcows eigener
Schutz (Container `netfilter-mailcow`, Kette `MAILCOW`) läuft unabhängig davon.

**Backup und Wiederherstellen:** Der Hook `/etc/ghostnode/backup.d/mailcow.sh` ruft im täglichen `ghostnode-backup` Mailcows eigenes
Sicherungs-Script auf (`helper-scripts/backup_and_restore.sh backup crypt redis rspamd postfix mysql vmail`; ohne Postfächer:
`MCOW_VMAIL_BACKUP='0'` in `/etc/ghostnode/mailcow.conf`) und packt `mailcow.conf` + `mailcow.env` dazu. Wiederherstellen: Backup
entpacken, `mailcow.conf` nach `/opt/ghostnode/mailcow/`, `mailcow.env` nach `/etc/ghostnode/`, `ghostnode mailcow install`, dann
`cd /opt/ghostnode/mailcow && MAILCOW_BACKUP_LOCATION=<entpackter Ordner>/mailcow ./helper-scripts/backup_and_restore.sh restore`.

**Vor dem Umschalten ansehen** (solange unter `mail.<domain>` noch der bisherige Webmailer läuft):
`ssh -L 18097:127.0.0.1:18097 root@SERVER`, dann im Browser `http://127.0.0.1:18097`.

**Lizenz** (eigenständiges Programm, unverändert aus dem offiziellen Repository – in dieses Repository wird nichts davon kopiert):

| Teil | Version | Lizenz |
|---|---|---|
| mailcow-dockerized (github.com/mailcow/mailcow-dockerized; enthält u. a. Postfix, Dovecot, rspamd, SOGo, ClamAV, MariaDB, Redis/Valkey, nginx als Container-Abbilder mit ihren eigenen Lizenzen) | **2026-12a**, Commit `2dbcac6c142f57ee4f2e1ebb7f8fade0b1900be4` (`MCOW_VERSION` / `MCOW_COMMIT` oben im Script; die Abbilder legt `docker-compose.yml` dieses Commits fest) | GPL-3.0 |

Neue Version: Tag aus `git ls-remote --tags https://github.com/mailcow/mailcow-dockerized` (Form `JJJJ-MM[x]`), Release-Hinweise lesen
(neue Zeilen in `mailcow.conf`, Mindest-Docker), `MCOW_VERSION` + `MCOW_COMMIT` ändern, Tests laufen lassen, dann `ghostnode update`
(macht vorher ein Backup). Zeigt der Tag nicht auf den eingetragenen Commit, wird nichts installiert.

**Noch nicht am echten Server geprüft** (die Tests laufen nur mit Attrappen für Docker, Git und die Mailcow-API): erster Start der
Container, die Form der API-Antworten der festen Version, `doveadm import` (überspringt laut Dovecot-Doku schon vorhandene Mails),
Master-Anmeldung für IMAP/SMTP und Mastodon im Mailcow-Netz. Deshalb zuerst Stufe 1 und 2 in Ruhe ansehen, dann erst umschalten.

## F-Droid-Paketquelle (📦, Webseite 9.6)

Eigene Paketquelle unter `https://<domain>/fdroid/repo` für die Android-Apps aus den Releases von `ghostnode-labs/vrc_nexus`
(`VRC-Nexus-<ver>-android.apk` → `de.ghostnode.vrcnexus`, `VRC-Nexus-Watch-<ver>-wearos.apk` → `dev.ghostnode.nexuswatch`,
`VRC-Nexus-WatchFace-<ver>-wearos.apk` → `dev.ghostnode.nexuswatch.face`, `Nexus-Pet-<ver>.apk` → `dev.ghostnode.nexuspet`).
Nutzer fügen sie einmal in F-Droid hinzu (QR-Code auf `fdroid.php`), danach kommen Updates automatisch.

```bash
ghostnode fdroid init     # einmalig: Signier-Schlüssel anlegen, zeigt nur den Fingerabdruck (SHA-256 des Zertifikats)
ghostnode fdroid update   # Releases prüfen, APKs laden, Index signieren, veröffentlichen (auch täglich 05:52 und in „ghostnode update“)
ghostnode fdroid status   # Schlüssel, Fingerabdruck, Stand, Versionen je App
ghostnode fdroid aus      # aus der Webseite nehmen (Schlüssel + Arbeitsordner bleiben → gleicher Fingerabdruck beim Wiedereinschalten)
```

| Teil | Was |
|---|---|
| Signieren | nur auf dem Server, keine GitHub-Secrets: `/etc/ghostnode/fdroid/keystore.p12` (PKCS12, RSA 4096, 0600 root), Passwort zufällig in `/etc/ghostnode/fdroid/secrets.env` (0600 root). `keytool`/`fdroid` lesen es aus der Umgebung (`-storepass:env`, `{env: FD_KS_PASS}` in `config.yml`) – nie auf dem Bildschirm oder auf argv. `init` überschreibt einen vorhandenen Schlüssel nie (sonst müssten alle die Quelle neu hinzufügen). Beides liegt im täglichen Server-Backup (`/etc/ghostnode`). |
| Prüfung je APK | nur die vier Namensmuster, nur `https://github.com/ghostnode-labs/vrc_nexus/releases/download/…`, keine Vorabversionen; Größe und SHA-256 (GitHub-`digest`) müssen stimmen, eine `<Datei>.sha256` wird verglichen, eine `<Datei>.sig` (Ed25519, Format wie `backend/updsig.js` der App, fest eingetragener Schlüssel `MCowBQYDK2VwAyEAZz6/…`) muss gültig sein. Hat ein Release signierte APKs, werden unsignierte APKs dieses Releases abgelehnt. Je App bleiben die letzten 3 Versionen. |
| Quelle der Releases | der Release-Zwischenspeicher der Webseite (`data/cache/releases_vrc.json`, ≤ 6 h), sonst die GitHub-API (eigener Zwischenspeicher 1 h) – alles wird wie oben geprüft. |
| Veröffentlichen | Arbeitsordner `/var/lib/ghostnode-fdroid` (0700 root: `config.yml`, `metadata/`, `repo/`). Nach `fdroid update` wird `repo/` nach `$WEB_DIR/fdroid/.snap/<Zeit>/` kopiert (rsync, unveränderte APKs als harte Links) und der Link `fdroid/repo` per rename umgehängt – atomar; der vorige Stand bleibt als Rückfall. Schlägt `fdroid update` fehl, bleibt der alte Stand online. `fdroid/status.json` (Fingerabdruck, Stand) liest die Webseite. |
| Webserver | `fdroid/` ist root-eigen, nur statisch: `.htaccess` und `/etc/apache2/ghostnode-fdroid.conf` (im VirtualHost eingebunden) sperren PHP/CGI (`SetHandler none`, `Require all denied`, `php_flag engine off`), erlauben die JSON-Indizes und setzen die Typen für `.apk`, `.jar`, `.json`. PHP-Dateien und `.user.ini` werden nie mit veröffentlicht. |
| Metadaten | Lizenz AGPL-3.0-only, Quelltext/Issues auf GitHub, Changelog der Webseite, Beschreibungen Deutsch + Englisch. VRC Nexus trägt die Anti-Features `NSFW` (🔞 *** nur nach Altersprüfung – keine Details) und `NonFreeNet` (VRChat-API). |
| Webseite | `fdroid.php` (Adresse, QR-Code, Fingerabdruck, Schritte, Apps mit Versionen aus `index-v2.json`), Karte „F-Droid-Paketquelle“ in „⭐ Start / Hauptdownloads“, Verweis in `downloads.php`, Admin → 🖥 Server: Karte nur zur Anzeige. |

**Lizenz:**

| Teil | Version | Lizenz |
|---|---|---|
| fdroidserver (Debian/Ubuntu-Paket `fdroidserver`, gitlab.com/fdroid/fdroidserver) | aus der Distribution, mindestens 2.2 (index-v2 und Anti-Feature „NSFW“): Debian 12 2.2.1, Debian 13 2.4.2, Ubuntu 24.04 2.2.1 – ältere werden abgelehnt | AGPL-3.0-or-later – eigenständiges Programm, unverändert; das Script ruft nur `fdroid update` auf (bringt `apksigner`, `androguard`, ein JDK mit) |

## GhostGames (🎮, Webseite `gamehub.php`)

Die Seite hat eine eigene Spiele-Datenbank (rund 180 000 Einträge) aus **Wikidata (CC0)**, dazu News-Feeds (nur Überschriften/Links), Gratis-Spiele
(GamerPower) und Cheats & Codes der Community. Abgerufen wird **nur vom Server** – Besucher kontaktieren nie Wikidata, GamerPower, Steam oder die Feeds.
Der Befehl `ghostnode gamehub` richtet nur den Zeitplan ein und startet die Abrufe; die Abrufe selbst macht PHP (`tools/gamehub-import.php`) als Web-Benutzer.

```bash
ghostnode gamehub                       # status: Zahlen, letzter Import, News-Feeds, Schalter, Zeitplan
ghostnode gamehub import                # Spieldaten bei Wikidata abgleichen (beim ersten Mal ≈ 20 Minuten, danach nur Neues/Geändertes)
ghostnode gamehub import --limit=500    # Probelauf mit den ersten 500 Spielen (markiert nichts als entfernt)
ghostnode gamehub import --force        # alles neu laden
ghostnode gamehub news                  # News-Feeds und Gratis-Spiele jetzt abrufen
ghostnode gamehub aus | an              # Zeitplan entfernen / wieder einrichten („aus“ bleibt bei „ghostnode update“ aus)
```

| Teil | Was |
|---|---|
| Zeitplan | `/etc/cron.d/ghostnode-gamehub`: stündlich (Minute 17) News, sonntags 03:40 Spieldaten, alle 5 Minuten „pending“ (nur wenn in Admin → GhostGames „Import starten“ gedrückt wurde; sonst ohne Netz und ohne Ausgabe, Protokoll `/var/log/ghostnode-gamehub.log`). Läuft als Web-Benutzer (`runuser`), nie als root. `ghostnode install` und `ghostnode update` richten ihn ein und fordern beim allerersten Mal einen ersten Import an. |
| Wikidata | `https://query.wikidata.org/sparql` (POST), User-Agent `GhostNodeGameHub/1.0 (https://ghostnode-labs.dev)` (ohne E-Mail), erst die ID-Liste mit Änderungsdatum (`schema:dateModified`), dann Blöcke zu 500 (`VALUES`), 1 s Pause, Wiederholung bei 429/5xx (Retry-After). Beim zweiten Lauf werden nur neue/geänderte Spiele geladen. Verschwundene Einträge werden nur als `deleted` markiert (nie hart gelöscht; nicht bei Fehlern und nicht, wenn die Liste auffällig klein ist). |
| Datenbank | eigenes Datenbank-Modul „gamehub“: SQLite `data/db/gamehub_*.sqlite` bzw. MySQL-Tabellen `gh_games`, `gh_terms`, `gh_game_terms`, `gh_imports`, `gh_news`, `gh_news_games`, `gh_cheats`, `gh_cheat_votes`, `gh_cheat_reports`, `gh_watch` (nur hinzufügend, legt sich beim ersten Zugriff an; im Server-Backup mit der Datenbank bzw. `data/`). |
| Schalter | Admin → GhostGames: Titelbild-Schalter für Steam (Valve, US-Anbieter, CLOUD Act), GOG (CD PROJEKT, Polen – EU) und Wikimedia Commons (US-Stiftung, CLOUD Act), alle Standard **aus** – der Server holt jedes Bild einmal und liefert es selbst aus; zusätzlich laden Moderatoren (Recht „GhostGames moderieren“) Titelbilder mit Quellenangabe hoch (Reihenfolge: Upload → GOG → Steam → Commons → Platzhalter; Bilder unter `data/uploads/gamehub/covers/`, im täglichen Backup), Gratis-Spiele an/aus, News-Feeds (Name, https-Adresse, Sprache). |
| Moderation | Recht `gamehub.moderate` (Administratoren haben es): Cheats & Codes prüfen; ab 3 Meldungen geht ein freigegebener Beitrag automatisch zurück in die Warteschlange. Alles steht im Protokoll. Bei Not-Aus/Wartung sind Einreichen, Bewerten, Melden gesperrt. |
| Tests | `tools/tests/gamehub_test.php` (SQLite und MySQL, nur Attrappen – nie echtes Wikidata), `tools/tests/gamehub_root_test.sh`. |

## GhostMovie (🎬, Webseite `ghostmovie.php`)

Film-, Serien- und Anime-Portal. Die Daten kommen von **TMDB** (nur lesend, nichtkommerziell, Logo + Disclaimer Pflicht). Abgerufen wird **nur vom Server** – Besucher kontaktieren nie TMDB.
Etappe P1a bringt das Fundament: eigenes Datenbank-Modul, TMDB-Adapter mit fester Routen-Erlaubnisliste, Zwischenspeicher (Gültigkeit, veraltet-aber-gekennzeichnet, harte Grenze 150 Tage), Admin-Karte, `ghostnode movie`.
Der Befehl richtet nur den Zeitplan ein und trägt den Schlüssel ein; die Abrufe macht PHP (`tools/movie-sync.php`) als Web-Benutzer.

```bash
ghostnode movie                        # status: Schlüssel vorhanden (ja/nein, nie der Wert), Zwischenspeicher, Abrufe 24 Std., Zeitplan
ghostnode movie zugang                 # TMDB-„API Read Access Token“ eintragen (Eingabe unsichtbar, nie auf dem Bildschirm oder in der Prozessliste)
ghostnode movie zugang --stdin         # dasselbe, eine Zeile von der Standardeingabe (Tests/Automatisierung – nie als Argument)
ghostnode movie zugang entfernen       # Schlüsseldatei löschen
ghostnode movie test                   # Schlüssel prüfen (GET /authentication) – nur „gültig“ oder „ungültig (HTTP …)“
ghostnode movie aufraeumen             # Zwischenspeicher bereinigen (älter als 150 Tage, alte Suchanfragen)
ghostnode movie aus | an               # Zeitplan entfernen / wieder einrichten („aus“ bleibt bei „ghostnode update“ aus)
```

| Teil | Was |
|---|---|
| Schlüssel | `/etc/ghostnode/tmdb.env` (0640 root:Web-Benutzer, Format `TMDB_READ_TOKEN='…'`, atomar geschrieben). PHP verweigert die Nutzung bei Symlink, für Andere lesbaren oder für die Gruppe schreibbaren Rechten und falschem Format. Der Wert steht nie in Ausgaben, Protokollen, Audit oder Prozessliste. Die zum Testen im Chat gezeigten Schlüssel sind nach dem Einrichten bei TMDB zu erneuern. |
| Zeitplan | `/etc/cron.d/ghostnode-movie`: täglich 05:10 Bereinigung (Web-Benutzer, nie root). Katalog-/Kalender-Läufe folgen mit P1b/P1c. |
| Adapter | `https://api.themoviedb.org/3`, nur GET, Routen aus fester Liste, `include_adult=false` immer, Treffer mit „adult“ werden vor Speichern und Ausgabe verworfen; Pause bei 429 (Retry-After), im Web nie schlafen. |
| Datenbank | eigenes Datenbank-Modul „movie“: SQLite `data/db/movie_*.sqlite` bzw. MySQL-Tabellen `mv_cache`, `mv_api_stats`, `mv_sync_jobs`. TMDB-Inhalte werden nach spätestens 150 Tagen gelöscht (TMDB: höchstens 6 Monate). |
| 18+ | in P1 fest gesperrt (Konstante `MV_ADULT_ENABLED = false`), keine Tabellen, keine Routen, kein Schalter. |
| Tests | `tools/tests/movie_test.php` (SQLite und MySQL, nur Attrappen – nie ein echter Schlüssel), `tools/tests/movie_root_test.sh`. |

## Social-Bot: Bluesky (Teil der Instagram-Brücke, optional)

Bluesky ist ein **US-Anbieter (CLOUD Act)** und standardmäßig aus: das Ziel wirkt erst, wenn der Zugang gesetzt **und** das Ziel im Social-Bot je Beitrag bzw. Quelle gewählt ist. Anmeldung nur mit einem **App-Passwort** (`xxxx-xxxx-xxxx-xxxx`, in Bluesky anlegen) – nie mit dem Kontopasswort. Die Werte stehen in `/etc/ghostnode/instagram.env` (`BLUESKY_HANDLE`, `BLUESKY_APP_PASSWORD`, `BLUESKY_PDS`; leer = `https://bsky.social`, später der eigene Server, dann ohne US-Hinweis).

| Im Terminal | Wirkung |
|---|---|
| `ghostnode instagram bluesky` (oder `… einrichten`) | Handle, App-Passwort (unsichtbar, nie als Argument) und Dienst eintragen |
| `ghostnode instagram bluesky pruefen` | Verbindung prüfen (postet nichts; Hinweis, wenn im Profil die Bot-Kennzeichnung fehlt) |
| `ghostnode instagram bluesky entfernen` | Zugang aus der Datei löschen (App-Passwort zusätzlich in Bluesky widerrufen) |

## GhostSocial API (🌐 optional)

Ein Dienst mit Zwischenspeicher vor Reddit, Bluesky, Mastodon, YouTube und X: Webseite (Nexus Pulse) und später der Discord-Bot fragen nur noch ihn, nicht mehr jede Plattform einzeln. Konzept, Rechtsprüfung je Plattform, Endpunkte und Modelle: [`docs/social-api.md`](../docs/social-api.md). Ohne den Befehl ändert sich auf dem Server nichts.

```bash
ghostnode socialapi install     # Node.js 22, Benutzer gn-social, Code nach /opt/ghostnode/socialapi, Dienst ghostnode-socialapi
ghostnode socialapi zugang      # Zugänge der Plattformen eintragen (unsichtbar): Reddit, Open-RSS-Token, YouTube, X, Mastodon-Token
ghostnode socialapi status      # Dienst, Rechte der Dateien, Anbieter mit Einstufung und Tagesbudget
ghostnode socialapi update      # Code abgleichen, nur bei Änderung neu starten (macht auch „ghostnode update“)
ghostnode socialapi remove      # Dienst, Code, Zwischenspeicher und Schlüssel der Aufrufer entfernen – Zugänge bleiben
```

- **Netz:** nur `127.0.0.1:18094`. Es gibt **keinen** nginx-Block und keine Firewall-Regel – der Dienst ist von außen nicht erreichbar. Apps sprechen mit der Webseite (die Konto und 18+-Freigabe prüft), nie mit dem Dienst.
- **Code:** aus `server/socialapi/` dieses Repos (Node.js, nur eingebaute Module, AGPL-3.0-only), root-eigen und nur lesbar; der Dienst läuft als `gn-social` mit derselben Abschottung wie Bot und Live-Dienst (`ProtectSystem=strict`), schreiben darf er nur nach `/var/lib/ghostnode-socialapi` (Zwischenspeicher `cache.sqlite`, Not-Aus-Merker `panic.json`). Fehlerhafter neuer Code wird nicht eingespielt (`node --check`), die alte Version läuft weiter.
- **Schlüssel je Aufrufer:** `install` erzeugt drei zufällige Schlüssel. Im Dienst (`/etc/ghostnode/socialapi.env`, 0600) steht nur ihr SHA-256 mit den Rechten; der Klartext liegt nur beim Aufrufer und erscheint nie auf dem Bildschirm, in Protokollen oder Befehlszeilen:

  | Aufrufer | Datei | Rechte |
  |---|---|---|
  | Webseite | `/etc/ghostnode/socialapi-web.env` (0640 `root:<Web-Benutzer>`), `GN_SOCIALAPI_KEY` | `read,adult,panic` |
  | Webseite, nur RootAdmin-Sitzungen | dieselbe Datei, `GN_SOCIALAPI_OWNER_KEY` | `read,adult,grauzone,admin` |
  | Discord-Bot (wird erst mit dem Bot-Umbau genutzt) | `/etc/ghostnode/socialapi-bot.env` (0640 `root:gn-bot`), `SOCIALAPI_KEY` | `read,adult` |

- **Zugänge der Plattformen** stehen nur in `socialapi.env`. Bei der Einrichtung werden vorhandene Werte aus `secrets.env` übernommen (`REDDIT_CLIENT_ID`, `REDDIT_CLIENT_SECRET`, `OPENRSS_TOKEN`); eine eigene Mastodon-Instanz wird als Vorgabe eingetragen. Ohne Zugang: Bluesky und Mastodon gehen sofort, YouTube nur als Kanal-Feed, X ist aus, Reddit nur über Open RSS.
- **Grauzone – nur Besitzerin:** Reddit über Open RSS verstößt gegen deren Bedingungen (Weitergabe der Feeds) und läuft deshalb nur mit dem Besitzerin-Schlüssel (`SOCIALAPI_REDDIT_OPENRSS='besitzerin'`, Vorgabe). `aus` schaltet den Weg ab; einen Modus „alle“ gibt es nicht, ungültige Werte fallen auf `besitzerin` zurück. Mit Reddit-Zugangsdaten nutzt der Dienst die offizielle API – dann für alle.
- **Webcache für Reddit** (`/v1/reddit/single|bulk|autocomplete`, Konzept: `docs/social-api.md` „Webcache für Reddit“): `ghostnode webcache …` ist ein Alias von `ghostnode socialapi …`.
  Vorrang der Quellen: offizielle Reddit-API (für alle) → `arcticshift` (kostenlos, nur „new“) → `reddit-app` (hot/top/rising) → `redditapis` → `reddit-direkt`, mit Rückfall zum nächsten bei Fehler/Pause; die vier letzten sind **Grauzone und nur mit dem Besitzerin-Schlüssel** nutzbar (kein „alle“).
  ```bash
  ghostnode webcache arcticshift an|aus|status     # kostenloses Archiv eines Dritten (Vorgabe besitzerin; nur „new" + Vorschläge, ≤ 1 Abruf/s, Pause bei 429; status zeigt Pause/letzten Fehler)
  ghostnode webcache reddit-app an|aus|status      # anonymer Client einer Reddit-Mobil-App (Vorgabe aus; Grauzone, nur Besitzerin; Reddit blockt das aktiv, kann jederzeit enden; ≤ 1 Abruf je 2 s; braucht REDDIT_APP_CLIENT_ID + REDDIT_APP_USER_AGENT via `zugang`, optional REDDIT_APP_HEADERS als JSON; status zeigt Pause/Token-Ablauf/letzten Fehler, nie die Werte)
  ghostnode webcache reddit-direkt an|aus|status   # Reddit-Listen ohne Anmeldung (Vorgabe aus; ≤ 1 Abruf je 2 s, Pause bei 429/403)
  ghostnode webcache redditapis an|aus|status      # Dienst eines Dritten, bezahlt je Abruf (Vorgabe besitzerin, sobald REDDITAPIS_KEY gesetzt; Tagesbudget SOCIALAPI_REDDITAPIS_BUDGET, Vorgabe 500)
  ghostnode webcache zugang                        # REDDITAPIS_KEY eintragen (unsichtbar; nie Reddit-Passwörter)
  ```
- **Bluesky-Suche:** `searchPosts` läuft über einen eigenen festen Rechner (`SOCIALAPI_BLUESKY_SEARCH_HOST`, Vorgabe `api.bsky.app`); alles andere bleibt auf `SOCIALAPI_BLUESKY_HOST` (`public.api.bsky.app`).
- **Pixiv (Grauzone – nur du):** Pixiv verbietet automatisches Abrufen (Nutzungsbedingungen Art. 14) und kann das Konto sperren. Genutzt wird dein eigener Pixiv-Login – **empfohlen: ein zweites Pixiv-Konto**, in dessen Einstellungen „R-18-Werke anzeigen“ an ist (nicht dein Hauptkonto).
  ```bash
  ghostnode socialapi pixiv zugang              # Cookie PHPSESSID von www.pixiv.net eingeben (unsichtbar) → /etc/ghostnode/socialapi-pixiv.env (0600 root)
  echo "$WERT" | ghostnode socialapi pixiv zugang --stdin   # dasselbe ohne Terminal (nie als Argument)
  ghostnode socialapi pixiv besitzerin          # einschalten (nur Besitzerin-Schlüssel; „alle“ gibt es für Pixiv nicht)
  ghostnode socialapi pixiv zugang loeschen     # Login löschen (Pixiv ist dann aus)
  ```
  Höchstens 1 Abruf je 1,5 s (Vorgabe 2 s, `SOCIALAPI_PIXIV_INTERVAL_MS`), Zwischenspeicher 15–60 min. Der Login geht nur an `www.pixiv.net`, nie in Protokolle; Bilder (`i.pximg.net`) laufen ohne Login über den signierten Bild-Proxy der Webseite. Läuft der Login ab, meldet `ghostnode socialapi status` „letzter Fehler: login“ – dann `pixiv zugang` erneut.
- **X kostet:** die offizielle API rechnet je gelesenem Beitrag ab. Der Dienst bleibt ohne `X_BEARER_TOKEN` aus und hält das Tagesbudget `SOCIALAPI_X_DAILY_READS` (Vorgabe 200) hart ein. Ein inoffizieller Zugang ist nicht eingebaut.
- **🔞:** der Dienst liefert 18+ nie von sich aus – nur mit dem Recht `adult` **und** ausdrücklichem `adult=1`; ob eine Person das sehen darf, prüft immer der Aufrufer (Webseite: Verified 18+, Bot: sein 18+-Tor). Der 18+-Not-Aus der Webseite (Admin → Discord) wird zusätzlich an den Dienst gemeldet und überlebt Neustarts. `SOCIALAPI_ADULT='0'` schaltet 18+ im Dienst fest ab.
- **Nexus Pulse:** ist der Dienst eingerichtet und liefert er Reddit für alle (offizielle API), holt Pulse die Beiträge dort; sonst bleibt alles beim bisherigen Weg. Abschalten ohne den Dienst zu entfernen: Einstellung `np_socialapi` = `0`.
- **Weitere Einstellungen** in `socialapi.env` (danach `systemctl restart ghostnode-socialapi`): `SOCIALAPI_MASTODON_HOSTS` (nur diese fremden Instanzen), `SOCIALAPI_REDDIT_SFW` (Subreddits, die über Open RSS als jugendfrei gelten; alles andere gilt dort als 18+), `SOCIALAPI_YOUTUBE_SEARCH_PER_DAY`, `SOCIALAPI_WORKERS`, `SOCIALAPI_REDIS_URL` (Valkey/Redis statt SQLite), `SOCIALAPI_TTL_<ANBIETER>_<ART>`.
- **Backup:** `socialapi.env` liegt in `/etc/ghostnode` und ist im täglichen Backup. Der Zwischenspeicher wird nicht gesichert (er füllt sich neu).
- **Protokoll:** `journalctl -u ghostnode-socialapi -f` – eine JSON-Zeile je Anfrage (Aufrufer, Anbieter, Art, Status, Dauer), ohne Adressen, Suchtexte oder Schlüssel.

**Lizenzen:** der Dienst benutzt keine fremden Pakete (nur Node.js selbst, MIT). Gelesen, aber nicht übernommen: der Discord-Bot Lawliet (GPL-3.0) als Anschauung für die Idee; die Schnittstellen der Plattformen sind nach deren öffentlicher Dokumentation umgesetzt (Quellen stehen in den Dateien unter `server/socialapi/lib/providers/`).

## Eigene Nitter-Instanz (🐦 optional, Grauzone – nur für die Besitzerin)

Alle öffentlichen Nitter-Instanzen blockieren Server-RSS; deshalb kann die GhostSocial API eine **eigene** Nitter-Instanz fragen. Konzept und Einstufung: [`docs/social-api.md`](../docs/social-api.md) 3.2c.

```bash
ghostnode nitter install            # Docker (wie Panel/Mastodon), Abbilder zedeus/nitter + Valkey (Tag + Digest), Dienst ghostnode-nitter, nur 127.0.0.1:18100;
                                    # stellt die GhostSocial API auf die eigene Instanz (zuerst) und startet sie neu
ghostnode nitter konto              # X-ZWEITKONTO: Cookies auth_token + ct0 unsichtbar eingeben (Browser → Entwicklerwerkzeuge → Cookies von x.com)
ghostnode nitter konto liste        # nur Namen · konto entfernen NR|@NAME
ghostnode nitter status             # Dienst, lokale Antwort, Anzahl Konten (nie Werte), letzter Fehler (geschwärzt), Kopplung an die GhostSocial API
ghostnode nitter update             # feste Abbilder abgleichen (macht auch „ghostnode update“, nur wenn eingerichtet)
ghostnode nitter entfernen          # Dienst + Compose + hinterlegte Cookies löschen, GhostSocial API lösen
```

- **Grauzone:** Nitter liest X mit einem echten X-Konto – X kann es sperren. **Nie das Hauptkonto.** Abmelden im Browser macht die Cookies ungültig (dann neu eintragen).
- **Dateien:** `/etc/ghostnode/nitter/` (0750 `root:gn-nitter`, im Container nur lesbar): `nitter.conf` (0640, erzeugt, mit hmacKey), `sessions.jsonl` (0600 `gn-nitter`); `/etc/ghostnode/nitter.env` (0600, hmacKey bleibt bei Updates); Compose unter `/opt/ghostnode/nitter`. Alles unter `/etc/ghostnode` ist im täglichen Backup (Valkey hält nur Zwischenspeicher – kein eigener Haken).
- **Netz:** kein nginx, keine Firewall-Regel; Valkey nur im internen Docker-Netz.
- **Lizenz:** Nitter AGPL-3.0 (unverändertes Abbild, Quelltext beim Projekt github.com/zedeus/nitter), Valkey BSD-3-Clause.

## MCP-Server für den Obsidian-Vault (🧠 optional)

Ein [MCP](https://modelcontextprotocol.io)-Server unter `https://mcp.<domain>/mcp`, über den KI-Clients (Claude als Konnektor, Claude Code, Claude Desktop und andere MCP-Clients) den Obsidian-Vault suchen, lesen und vorsichtig ändern. Der Vault ist das private GitHub-Repo `ghostnode-labs/obsidian-vault` (Obsidian gleicht es über das Plugin „Obsidian Git“ ab); der Server arbeitet mit einem eigenen Git-Klon davon. Ohne den Befehl ändert sich auf dem Server nichts.

**Einrichten – genau diese Schritte:**

1. **DNS:** beim Domain-Anbieter einen **A-Eintrag `mcp`** auf die IPv4-Adresse des Servers setzen (gibt es schon eine Wildcard `*`, ist nichts zu tun). Prüfen: `getent hosts mcp.<domain>`.
2. **Installieren** (als root auf dem Server):
   ```bash
   ghostnode mcp install       # Node.js 22, Benutzer gn-mcp, Code nach /opt/ghostnode/mcpvault, Dienst ghostnode-mcp (nur 127.0.0.1:18099),
                               # Deploy-Key, Zertifikat für mcp.<domain>, nginx-Block mit HTTPS
   ```
   Zeigt DNS noch nicht auf den Server, gibt es noch kein Zertifikat und nginx antwortet nur mit 503 – nach dem DNS-Eintrag `ghostnode mcp install` einfach noch einmal ausführen.
3. **Deploy-Key bei GitHub eintragen:**
   ```bash
   ghostnode mcp deploykey     # zeigt NUR den öffentlichen Schlüssel (ssh-ed25519 …)
   ```
   GitHub → Repo `ghostnode-labs/obsidian-vault` → **Settings → Deploy keys → Add deploy key** → Titel z. B. „GhostNode MCP“, den angezeigten Schlüssel einfügen, **„Allow write access“ ankreuzen** (der Server speichert Änderungen als Commits) → *Add key*. Danach `ghostnode mcp status` – unter „Vault“ steht dann „bereit“.
4. **Token ausstellen** (ein Token je Client, damit jeder einzeln gesperrt werden kann):
   - Webseite: **Zentrale → Sicherheit & Protokolle → 🧠 MCP-Zugänge** (nur RootAdmins; Passwort + 2FA werden erneut abgefragt), oder
   - Server: `ghostnode mcp token neu claude-desktop` (mit `--nur-lesen` nur suchen/lesen).

   Das Token (`gnmcp_…`) erscheint **genau einmal**; gespeichert wird nur sein SHA-256.
5. **Im KI-Client eintragen:**
   - **Claude (Konnektor hinzufügen):** Name `ghostnode-vault`, URL `https://mcp.<domain>/mcp`, das Token ins (optionale) Feld für das Token.
   - **Claude Code:** `claude mcp add --transport http ghostnode-vault https://mcp.<domain>/mcp --header "Authorization: Bearer gnmcp_…"`
   - **Clients mit Konfigurationsdatei** (z. B. Claude Desktop `claude_desktop_config.json`), über den Adapter `mcp-remote` (npm, MIT – wird vom Client geladen, nicht vom Server):
     ```json
     {
       "mcpServers": {
         "ghostnode-vault": {
           "command": "npx",
           "args": ["-y", "mcp-remote", "https://mcp.<domain>/mcp", "--header", "Authorization:${GN_MCP_TOKEN}"],
           "env": { "GN_MCP_TOKEN": "Bearer gnmcp_…" }
         }
       }
     }
     ```
   Das Token gehört nie in einen Chat, ein Repo oder einen Screenshot. Verloren → in der Zentrale (oder `ghostnode mcp token sperren ID`) sperren und neu ausstellen.

```bash
ghostnode mcp status                       # Dienst, Adresse, Deploy-Key, Stand des Vaults, Tokens, geschützte Ordner
ghostnode mcp token neu NAME [--nur-lesen] # Token ausstellen (einmal angezeigt)
ghostnode mcp token liste                  # ID, Name, Rechte, zuletzt benutzt, Zustand (nie das Token)
ghostnode mcp token sperren ID             # sofort gesperrt, offene Verbindungen enden
ghostnode mcp update                       # Code abgleichen, nur bei Änderung neu starten (macht auch „ghostnode update“)
ghostnode mcp remove                       # Dienst, Code, nginx-Block entfernen – Klon, Tokens, Audit-Log und Deploy-Key bleiben
```

- **Werkzeuge:** `memory_search` (Volltext, Ordner-Filter, Anzahl), `memory_read` (Inhalt + `sha`), `memory_list`, `memory_history` (Git-Verlauf einer Notiz) – Recht *lesen*; `memory_create` (Pfad darf nicht existieren), `memory_update` (braucht die vorige `sha` → keine verlorenen Änderungen), `memory_append`, `memory_link` (Wikilink im Abschnitt „## Links“), `memory_move_to_trash` (nach `.trash/`, nie endgültig gelöscht) – Recht *schreiben*. Namen und Regeln aus dem Entwurf „GhostNode Shared Memory“ (Branch `backup/shared-memory` im Vault-Repo).
- **Git:** vor dem Lesen höchstens alle 30 s, vor jedem Schreiben immer `fetch` + Abgleich; jede Änderung = ein Commit (Autor „GhostNode MCP“ `mcp@<domain>`, Nachricht = Werkzeug + Pfad + Client-Name) + Push. Wird der Push abgelehnt (Obsidian hat gleichzeitig gepusht), einmal `rebase` und erneut pushen; klappt das nicht, wird der lokale Commit verworfen und der Client bekommt einen klaren Fehler („neu lesen und erneut ändern“). Nie `--force`.
- **Grenzen:** nur `.md` (Bilder png/jpg/gif/webp nur lesen), kein `..`, keine versteckten Ordner (`.obsidian`, `.git`, `.trash`), keine Symlinks, höchstens 512 KB je Notiz; geschützt (nur lesen) ist `00-Core` (`MCPVAULT_PROTECTED` in `mcp.env`, Komma-Liste, leer = nichts geschützt); je Token 20 Änderungen/min und 200/h (`MCPVAULT_WRITES_PER_MIN`, `MCPVAULT_WRITES_PER_HOUR`), 120 Anfragen/min; 20 Fehlversuche/min je Adresse; nginx: 2 MB je Anfrage, 5 Anfragen/s je Adresse (Spitze 40).
- **Netz:** der Dienst lauscht nur auf `127.0.0.1:18099`; nginx leitet ausschließlich `/mcp` und `/health` weiter (HTTPS, HSTS), ohne Zertifikat gar nichts. Die Verwaltung (`/admin/…`, Tokens) ist nur lokal erreichbar und lehnt alles ab, was über nginx kommt. Die Firewall bleibt unverändert (nur 443).
- **Geheimnisse:** `/etc/ghostnode/mcp.env` (0600 root) enthält nur den SHA-256 des Verwaltungsschlüssels; der Schlüssel selbst liegt in `/etc/ghostnode/mcp-web.env` (0640 `root:<Web-Benutzer>`) für die Zentrale und geht an `curl` nur über stdin. Deploy-Key und Tokens (nur SHA-256, `tokens.json` 0600) liegen in `/var/lib/ghostnode-mcp` (0700 `gn-mcp`), GitHubs Host-Schlüssel sind fest eingetragen.
- **Audit:** jede Änderung (auch abgelehnte) und jedes Ausstellen/Sperren landet in `/var/lib/ghostnode-mcp/audit.log` (0600; Zeit, Client, Werkzeug, Pfad, alte/neue `sha`, Commit – nie Inhalte oder Tokens) und in der Zentrale unter „Letzte Änderungen“. Ausstellen/Sperren über die Webseite steht zusätzlich im Audit-Log der Webseite.
- **Protokoll:** OAuth (die „Anmelden“-Variante von Konnektoren) ist noch nicht eingebaut – unterstützt ist der Token-Modus. Später möglich über die vorhandene GhostID-Anmeldung (`inc/modules/oidc.php`, nur RootAdmins).
- **Backup:** der Vault liegt bei GitHub (und in Obsidian); `/var/lib/ghostnode-mcp` ist nur ein Arbeitsklon. `mcp.env` liegt in `/etc/ghostnode` und ist im täglichen Backup.

**Lizenzen:** keine fremden Pakete im Dienst (nur Node.js, MIT, und das Programm `git`). MCP ist nach der offiziellen Spezifikation (modelcontextprotocol.io, Streamable HTTP, Versionen 2025-03-26 bis 2025-11-25) selbst umgesetzt; das offizielle SDK wurde nicht verwendet.

## Dokumente: CryptPad (📝 optional, `ghostnode docs`)
Ende-zu-Ende-verschlüsselte Texte, Tabellen, Präsentationen, Whiteboards, Formulare, Kanban und Code – als Ersatz für Google Docs, ohne US-Cloud.
CryptPad (AGPL-3.0-or-later, Name in der Oberfläche: **GhostPad**) läuft auf **cdocs.<domain>** mit der Sandbox **cdocs-sandbox.<domain>** (CryptPad braucht zwei Namen;
Installationen von früher bleiben auf `docs.`/`docs-sandbox.`, bis man sie ausdrücklich umzieht – siehe unten) als eigener Dienst
`ghostnode-docs` (Benutzer `gn-docs`, nur 127.0.0.1:18110–18119, gehärtete Unit); nach außen nur über nginx mit HTTPS.

```bash
ghostnode docs install                         # Version + Commit fest (oben im Script), DNS (eigener ns1) oder Hinweis, Zertifikat, nginx, SSO
ghostnode docs admin add '[name@cdocs.<domain>/…]'   # eigenen Signaturschlüssel (CryptPad → Einstellungen → Konto) als Admin eintragen
ghostnode docs quota 1024 [--upload=100]       # Speicher je Konto / größte Datei in MB (Vorgabe 500 / 50)
ghostnode docs supporter [status|sync]        # mehr Speicher für Supporter (Webseite: Rolle „Supporter“ + eingetragener CryptPad-Schlüssel), stündlich vom Agent
ghostnode docs office an                       # Tabellen, Word, Präsentationen (Euro-Office/ONLYOFFICE, Lizenz bestätigen)
ghostnode docs sso nur|offen                   # neue Konten nur über GhostID (Vorgabe) oder auch eigene CryptPad-Konten
ghostnode docs status | logs | remove          # remove: Daten + Einstellungen bleiben, Backup vorher
```

- **Supporter-Speicher:** Wer auf der Webseite die Rolle „Supporter“ hat, bekommt mehr Speicher (Webseite → Admin → Server → 📝 Dokumente, Standard 5000 MB;
  Standard für alle: `ghostnode docs quota MB`). CryptPad kennt Konten nur über den öffentlichen Signaturschlüssel – jede Person trägt ihn unter
  „Mein Bereich → Dokumente“ ein. Der Agent holt die Liste stündlich (`tools/docs-quota.php export`) und hängt sie als Regeln (`SET_QUOTA`/`RM_QUOTA`, Plan
  „supporter“, Notiz „GhostNode-Supporter“) an `decree.ndjson` an; CryptPad liest sie beim Start, darum wird der Dienst nur bei einer Änderung neu gestartet.
  **Vorrang:** Einzelregeln der Besitzerin in der CryptPad-Verwaltung (anderer Plan/andere Notiz) gewinnen immer – wir schreiben nichts gegen sie und entfernen
  sie nie. Der Eintrag `customLimits` der `config.js` wird von CryptPad 2026.10.2 nicht mehr gelesen. Bei einem Fehler der Webseite bleibt die letzte Liste.
- **Anmeldung:** „Mit GhostID anmelden“ über das offizielle SSO-Plugin (OIDC, App „docs“, Recht `docs.access`, Weiterleitung `https://cdocs.<domain>/ssoauth`,
  PKCE + nonce). Gesperrte und gebannte Konten kommen nicht hinein. Beim ersten Einrichten bekommt die Standardrolle „Mitglied“ einmalig `docs.access`.
- **Eigenes CryptPad-Passwort (Pflicht):** Ohne es würde CryptPad die Schlüssel nur aus einem Wert ableiten, den der Server speichert – wer Server und
  Anmeldung kontrolliert, könnte sie nachbilden. Mit dem Passwort bleiben die Schlüssel allein bei der Person. Vergessen = Dokumente verloren.
- **Geheimnisse:** `/etc/ghostnode/docs.env` (0600 root) und `/etc/ghostnode-docs/sso.js` (0600 gn-docs) – nie auf dem Bildschirm oder in argv.
- **Backup:** täglich `docs-daten.tar.gz` (nur verschlüsselte Daten aus `/var/lib/ghostnode-docs`) + `docs-einstellungen.tar.gz`.
- **Neue Version:** Tag aus `git ls-remote --tags https://github.com/cryptpad/cryptpad`, CHANGELOG lesen (Upgrade-Hinweise, SSO-Plugin-Version),
  `DOCS_VERSION`/`DOCS_COMMIT` (und ggf. `DOCS_SSO_*`) ändern, dann `ghostnode update` (Backup vorher, Bau als `gn-docs`, Commit geprüft).

### Umzug: GhostPad von `docs.` nach `cdocs.`

**Unterschied:** **GhostPad** (CryptPad) ist Ende-zu-Ende-verschlüsselt – der Server kann nichts lesen. **GhostDocs** (Collabora, Office für GhostCloud) verarbeitet
die Dokumente auf dem Server **lesbar**. `ghostnode update` zieht **nie** von selbst um.

**Wer läuft wo:** GhostPad auf `cdocs.` (+ `cdocs-sandbox.`), Collabora technisch auf `office.`, `docs.` ist nach dem Umzug **nur Weiterleitung** und der
sichtbare Einstieg in GhostDocs. Collabora läuft **nie** auf einem Namen, unter dem GhostPad je lief: im Browser liegen dort weiter dessen Anmeldedaten
(`Block_hash`, `User_hash` …), die eine Lücke in Collabora lesen könnte. Die Namen merkt sich `/etc/ghostnode/docs-adressen.txt`.

**Schritt für Schritt** (als root auf dem Server):

1. **Vorher an die Mitglieder:** Danach einmal neu anmelden (GhostID + CryptPad-Passwort). Wer Dokumente **ohne Konto** angelegt hat, sichert die Links
   (die Liste liegt nur im Browser unter der alten Adresse).
2. `ghostnode update` (bringt die neuen Befehle und die Webseite; an den Adressen ändert sich nichts).
3. **DNS:** `cdocs.<domain>`, `cdocs-sandbox.<domain>` und (für Collabora) `office.<domain>` auf diesen Server (A/AAAA; mit eigenem ns1 legt der Umzug die
   beiden `cdocs`-Einträge selbst an, Wildcard `*` genügt auch). `docs.` und `docs-sandbox.` **bleiben** bestehen.
4. `ghostnode backup` (der Umzug macht zusätzlich selbst eines und bricht ohne ab).
5. `ghostnode docs umziehen` – zeigt den Plan, fragt nach `UMZIEHEN`. Prüft DNS, macht das Backup, holt das Zertifikat, stellt `config.js`/`infra.js`,
   Anmeldung (SSO), nginx, State und Webseite um und prüft. Bei jedem Fehler wird alles zurückgedreht, auch wenn die SSH-Verbindung abreißt.
6. Prüfen: `ghostnode docs status`; im Browser anmelden, ein altes Dokument mit Bild öffnen.
7. **Collabora anschalten** (falls noch aus): `ghostnode nextcloud office an` (auf `office.<domain>`). Lief es schon, ist nichts zu tun.

**Rückweg:** `ghostnode docs umziehen zurueck`. `cdocs.` leitet danach zurück.

**Abgebrochen (z. B. Stromausfall)?** `ghostnode docs status` und `ghostnode check` zeigen „Umzug unterbrochen“. Jeder ändernde Befehl (auch
`ghostnode update`) dreht ihn **zuerst zurück** (nie fertigstellen) und führt sich dann aus. Der stündliche Abgleich fasst in dem Zustand nichts an.

**Was die alten Adressen weiter tun** (nur nginx, kein HTML, kein Skript, jede Antwort mit `default-src 'none'`): Seiten von CryptPad unter `docs.<domain>` →
**302** auf denselben Pfad samt Abfrage unter `cdocs.<domain>` (der Teil hinter `#` bleibt im Browser; feste Ziele, kein offener Redirect);
`docs-sandbox.` ganz auf `cdocs-sandbox.`; `/` → GhostDocs in GhostCloud (Office an) bzw. GhostPad (Office aus); **`/blob/<Kennung>` wird weiter
ausgeliefert** (nur lesen, immer als Binärdaten), weil Bilder in Dokumenten als volle Adresse im verschlüsselten Inhalt stehen – dafür erlaubt nginx an
`cdocs.` zusätzlich `https://docs.<domain>/blob/` in `connect-src`. **Das bleibt dauerhaft nötig**; den DNS-Eintrag `docs.`/`docs-sandbox.` nicht löschen.
Fehlt nach einer Rückspielung das Zertifikat der alten Namen, holt `ghostnode docs install` (und `update`) es nach; sonst warnen `status` und `check`.
Weitergeleitet wird von genau **einer** früheren Adresse.

**Was am Namen hängt (geprüft im Quelltext 2026.10.2):** Schlüssel und Konten-Blöcke entstehen aus Passwort bzw. Zufallswert, nie aus der Adresse; Admin-Schlüssel
`[name@docs.…/…]` gelten weiter (CryptPad wertet nur den Schlüsselteil aus); die gespeicherte Anmeldung liegt je Adresse im Browser (darum einmal neu anmelden).

## Nextcloud (☁️ optional, `ghostnode nextcloud`)
Dateien, Kalender und Kontakte auf **cloud.<domain>** – ohne US-Cloud, Daten auf diesem Server. Offizielles Docker-Abbild `nextcloud`
(AGPL-3.0, Variante **apache**) als Docker-Compose-Projekt `ghostnode-nextcloud` (Dienst `ghostnode-nextcloud`), fest mit Tag **und** Digest
(`NC_VERSION`/`NC_IMAGE` oben in `server/module/61-nextcloud.sh`, Stand 2026-12-08: 34.0.6 = Kanal „production“). Dazu ein Valkey-Container
(BSD-3-Clause, nur Cache, nur internes Netz) und die App **user_oidc** 8.13.0 (AGPL-3.0-or-later, Release-Archiv fest per SHA-256).

```bash
ghostnode nextcloud install [--domain=cloud.<domain>]   # Abbilder fest, Datenbank + Benutzer in der MariaDB, Zertifikat, nginx, SSO, Timer, Backup-Hook
ghostnode nextcloud sso an|aus|status                  # an (Standard) = nur GhostID, automatisch · aus = GhostID-Knopf + lokale Konten
ghostnode nextcloud speicher an --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN [--port=23]   # Storage Box als „Externer Speicher“
ghostnode nextcloud speicher aus|status
ghostnode nextcloud occ user:list                      # beliebiger occ-Befehl im laufenden Container (als www-data)
ghostnode nextcloud sync [jetzt|alle|status]           # Zugang abgleichen (sonst automatisch alle 10 Minuten)
ghostnode nextcloud push [an|aus|status]               # Push an Handy-Apps (US-Anbieter, Standard: aus)
ghostnode nextcloud office [an [--domain=office.D]|aus|ersatz|auto an|aus|status]   # GhostDocs: eigener Collabora-Server auf office.<domain> (Standard: aus), eingebaute CODE als Ersatz
ghostnode nextcloud status | logs | update | remove [--daten-loeschen]   # --daten-loeschen: nur im Terminal, zwei Bestätigungen; ohne
                                                       # NC_DATA_BACKUP='1' zusätzlich „DATEIEN-OHNE-BACKUP-LOESCHEN“ (Dateien sind nicht im Backup)
```

**Vorher:** DNS-Eintrag `cloud.<domain>  A  <Server-IP>` (oder Wildcard `*`) beim DNS-Anbieter – ohne ihn gibt es kein Zertifikat, und Nextcloud
bleibt hinter einer 503-Seite (`install` warnt deutlich und kann einfach wiederholt werden, sobald DNS stimmt).
**Danach:** Webseite → Zentrale → Rollen → Recht **`cloud.access`** an die Rollen geben, die Nextcloud nutzen dürfen (Administratoren mit der
Systemrolle haben es automatisch). Keine Rolle bekommt es von selbst.

- **Warum apache statt fpm:** der nginx auf dem Host leitet nur weiter (TLS, HSTS, große Uploads). Die von Nextcloud gepflegten Regeln
  (`.htaccess`: Sicherheits-Kopfzeilen, Rewrites, gesperrte Ordner) bleiben im Abbild und passen immer zur Version; bei fpm müsste der Host-nginx
  Nextclouds lange, versionsabhängige Vorlage nachbauen und den Code-Ordner lesen dürfen.
- **Datenbank:** eigene Datenbank `nextcloud` + Benutzer `nextcloud@localhost` in der MariaDB des Hosts. Der Container bekommt **nicht** den
  Socket der MariaDB (dort würde root im Container – ohne User-Namespaces = UID 0 des Hosts – per `unix_socket` als MariaDB-root angemeldet),
  sondern eine Weiterleitung: `ghostnode-nextcloud-db.service` (socat, Benutzer `gn-ncdb`, gehärtet) legt `/run/ghostnode-ncdb/mysqld.sock` an,
  nur dieser Ordner hängt (nur lesbar) im Container. MariaDB sieht so nur `gn-ncdb`; kein Netzwerk-Port, `bind-address` unverändert.
  Zufallspasswort nur in `/etc/ghostnode/nextcloud.env` (0600) und in Nextclouds `config.php`.
- **Container-Härtung:** `no-new-privileges`, alle Linux-Fähigkeiten weg bis auf die, die der Einstieg (rsync `--chown`, `su`) und Apache
  (Port 80, Kindprozesse) brauchen: CHOWN, DAC_OVERRIDE, FOWNER, SETUID, SETGID, NET_BIND_SERVICE, KILL, AUDIT_WRITE. Valkey läuft als UID 999,
  ohne Fähigkeiten, Dateisystem nur lesbar.
- **Grenze root ↔ Container:** www-data im Container (UID 33) ist www-data des Hosts. Darum schreibt root **nie** etwas unter
  `/var/lib/ghostnode-nextcloud/html` oder `…/data` (root würde dort gelegten Links folgen): user_oidc einspielen, `config.php` sichern/zurückspielen,
  Sicherungspunkt und Backup von `config/` laufen im Container als www-data (`docker compose exec/run -u www-data`); root prüft Archive nur in
  eigenen 0700-Ordnern (`…/rollback`, `mktemp`) und reicht Daten über stdin/stdout durch.
- **Netz:** nur `127.0.0.1:18120` → Apache im Container – und erst, wenn die Erstinstallation fertig und geprüft ist (vorher hat der Container
  gar keinen veröffentlichten Port). Nach außen nur nginx mit HTTPS (`client_max_body_size 16G`, Puffer aus, 1 h Zeitgrenzen,
  `/.well-known/carddav|caldav` → `/remote.php/dav/`, HSTS ein Jahr; X-Frame-Options & Co. setzt Nextcloud selbst – keine doppelten Kopfzeilen).
  Der Container hat ein festes Netz `172.30.120.0/24`; vertraut wird genau dem Gateway `172.30.120.1` (`trusted_proxies`), dazu
  `trusted_domains = cloud.<domain>`, `overwriteprotocol = https`. Bis die Einrichtung fertig ist, antwortet 443 nur mit 503. Der Port an
  127.0.0.1 ist für jeden Prozess auf dem Server erreichbar (wie bei Mastodon) – Nextclouds Anmeldung und Brute-Force-Schutz gelten dort
  genauso; eine Anbindung nur über einen Unix-Socket von nginx wäre möglich, ist aber (noch) nicht umgesetzt.
- **Daten:** `/var/lib/ghostnode-nextcloud/data` (lokal, nie im Web-Ordner), Code/`config.php`/`custom_apps` in `/var/lib/ghostnode-nextcloud/html`,
  Sicherungspunkt vor Updates in `/var/lib/ghostnode-nextcloud/rollback`. Alles bleibt bei `update`/`remove`.
- **Anmeldung:** „Mit GhostID anmelden“ über user_oidc (Anbieter `ghostnode`, OIDC der Webseite, App „nextcloud“, Weiterleitung
  `https://cloud.<domain>/apps/user_oidc/code`, PKCE). Nur Konten mit `cloud.access`; gesperrte/gebannte nie. **Kennung in Nextcloud = OIDC-`sub`**
  (die feste Konto-Nummer der Webseite, z. B. `42`), angezeigt wird der GhostNode-Name (`preferred_username`). **Keine E-Mail:** die Webseite
  prüft E-Mail-Adressen nicht – Nextcloud fragt nur `openid profile` an, ohne Standard-Claims (`enable_default_claims = false`), und sucht
  Konten nie über die volle E-Mail (`shareapi_restrict_user_enumeration_full_match_email = no`). Darum bekommt
  ein umbenanntes oder später neu vergebene GhostID **nie** die Dateien eines anderen. Keine Gruppen, **nie Admin über die Anmeldung**;
  `soft_auto_provision` ist aus – eine GhostID kann nie ein vorhandenes lokales Konto (z. B. den Notfall-Admin) übernehmen. Das
  OIDC-Geheimnis geht an Nextcloud nur über eine Umgebungsvariable (`--clientsecret-env`), nie in argv. Der Container erreicht die Webseite über
  `extra_hosts: <domain>:host-gateway` direkt am nginx des Hosts (kein Hairpin-NAT über die öffentliche IP).
- **Zugang entziehen (Abgleich):** `ghostnode-nextcloud-sync.timer` ruft alle 10 Minuten `ghostnode nextcloud sync auto` auf. Die Webseite liefert
  (nur lesen, als Web-Benutzer: `tools/nextcloud-oidc.php liste`) die Konto-Nummern, die sich gerade anmelden dürfen – dieselbe Prüfung wie bei
  der Anmeldung (Recht, aktiv, nicht gebannt, ggf. 2FA) plus „nicht abgelaufen“. Nextcloud-Konten aus der GhostID-Anmeldung ohne Zugang werden
  mit `occ user:disable` deaktiviert, ihre App-Passwörter (Sync-Clients) mit `occ user:auth-tokens:delete … --last-used-before=morgen` gelöscht
  (klappt das nicht, sind sie mit dem deaktivierten Konto trotzdem wirkungslos). Bekommt das Konto das Recht wieder, wird es aktiviert – aber nur
  Konten, die der Abgleich selbst deaktiviert hat (`/etc/ghostnode/nextcloud-sync.json`, 0600); eine Sperre von Hand in Nextcloud bleibt. Der
  Notfall-Admin und lokale Konten werden nie angefasst. Schutz: mehr als 25 Sperren auf einmal → nichts tun (`ghostnode nextcloud sync alle` setzt
  es bewusst um); Fehler oder unerwartete Antwort der Webseite → nichts verändert.
- **Notfall-Admin:** lokales Konto `notfall-admin`; das Passwort erscheint bei der ersten Einrichtung **einmal** im Terminal und steht in
  `/etc/ghostnode/nextcloud-admin.txt` (0600, nur root). Anmeldung ohne GhostNode: `https://cloud.<domain>/login?direct=1`. Danach in Nextcloud
  Zwei-Faktor (TOTP) einschalten. **Erstinstallation ohne Passwörter in argv:** `occ maintenance:install` bekommt seine ganze Befehlszeile als JSON
  über stdin (kleiner PHP-Starter, der Nextclouds `console.php` lädt) – in `ps` steht nur der Starter. Die Erstinstallation läuft komplett in
  Wegwerf-Containern **ohne Netz** (`network_mode: none`; MariaDB über den eingehängten Socket): Code kopieren, installieren, prüfen – erst danach
  startet der normale Stapel mit Netz. Kein Prozess (auch nicht über die Bridge-IP) erreicht vorher den Web-Installer. Vor jedem Start hält root
  fest, was schon da war (config.php, Tabellen der Datenbank, Inhalt des Datenordners – ohne Links zu folgen): installiert wird nur auf
  nachweislich leerem Stand; meldet sich Nextcloud als eingerichtet, ohne dass vorher etwas da war und ohne eigene Installation, wird nichts
  übernommen. Behaltene Daten (nach `remove`) werden nur übernommen, wenn config.php schon vorher da war und nur `notfall-admin` Admin ist
  (sonst bewusst: `ghostnode nextcloud install --uebernehmen`). Direkt nach der Installation (Port noch zu) wird geprüft:
  einziges Konto und einziges Mitglied der Gruppe `admin` ist `notfall-admin`, Datenbank ist MariaDB; seine Sitzungen/App-Passwörter werden
  gelöscht. Sonst wird die frische Installation verworfen (Datenbank leer, Code-/Datenordner gelöscht) – aber nur, wenn dieser Lauf sie selbst auf
  leerem Stand angelegt hat; sonst wird nichts gelöscht, nur gestoppt, mit Hinweis.
- **Mail:** über die Mailcow, sobald sie umgeschaltet ist (`no-reply@<domain>`, Port 587, STARTTLS; Passwort nur über stdin in `config.php`).
  Ohne (umgeschaltete) Mailcow verschickt Nextcloud keine Mails – Hinweis bei `install`; nach dem Umschalten: `ghostnode nextcloud update`.
- **Office (Collabora, optional – `ghostnode nextcloud office an`):** Texte, Tabellen und Präsentationen direkt in Nextcloud → Dateien bearbeiten.
  **Zwei Office-Server, Nextcloud nutzt immer nur EINEN** (Einstellung `wopi_url` der App richdocuments): der **eigene Collabora-Server** (Container
  `office`, Standard sobald Office an ist) und der **Ersatz** – die in Nextcloud eingebaute CODE (App `richdocumentscode`, „Built-in CODE Server“, über den
  App-Store installiert; bleibt installiert und wird **nie entfernt**). Der Ersatz läuft als AppImage im PHP-Container, ist laut Hersteller nur zum Testen
  gedacht und deshalb nur die Notlösung. Aktualisieren der Ersatz-App (und von richdocuments) geht **nur im App-Store-Fenster**: `ghostnode nextcloud appstore an`,
  dann `ghostnode nextcloud occ app:update --all` (oder in Nextcloud → Apps), danach schließt sich das Fenster selbst.
  ```
  ghostnode nextcloud office an            # Container + nginx + Zertifikat + richdocuments; Nextcloud wechselt auf den eigenen Server, aber erst wenn er gesund antwortet
  ghostnode nextcloud office ersatz        # von Hand auf die eingebaute CODE umschalten (Container bleibt; kein automatischer Rückweg)
  ghostnode nextcloud office aus           # Container + nginx-Block weg; Nextcloud bleibt auf dem Ersatz (ohne Ersatz: richdocuments aus)
  ghostnode nextcloud office auto an|aus   # automatischer Wechsel (Standard: an)
  ghostnode nextcloud office status        # wer ist aktiv, Container, Zähler, letzter Wechsel; „office pruefen“ = ein Wächterlauf sofort
  ```
  **Adresse:** `office.<domain>` (eigene mit `--domain=` beim Einschalten; wechseln mit `office aus` und `office an --domain=`). Namen, unter denen GhostPad
  je lief, werden abgelehnt (siehe „Umzug“ oben). Ihre Startseite `/` leitet in die Dateien der GhostCloud. Webseite (Leiste, Widget, Status) zeigt GhostDocs
  nur, wenn Office an ist und die Person GhostCloud nutzen darf; Einstieg ist `docs.<domain>`, sobald GhostPad umgezogen ist, sonst GhostCloud direkt.
  **Vorher:** DNS-Eintrag `office.<domain>  A  <Server-IP>` (oder Wildcard `*`) – sonst gibt es kein Zertifikat (`ghostnode nextcloud office an`
  warnt, `ghostnode check` meldet „DNS FEHLT“; nach dem Eintrag den Befehl wiederholen). Bis dahin bleibt Nextcloud unverändert (auf dem Ersatz, falls
  er schon aktiv war). `ghostnode certs` nimmt `office.<domain>` **nur** auf, wenn Office an ist (eigenes Zertifikat `--cert-name office.<domain>`).
  **Container:** Abbild `collabora/code` (Collabora Online Development Edition, MPL-2.0), fest mit Tag + Digest des Multi-Arch-Index (`NC_OFFICE_IMAGE` oben im
  Modul, mit Anleitung zum Aktualisieren; Stand 2026-12-11: `26.04.6.2.1`, `sha256:a2f5d4e8…5342b`, linux/amd64 + arm64 + ppc64le; „latest“ zeigt auf denselben Digest),
  nur `127.0.0.1:18121`, eigenes Netz `172.30.121.0/24`, RAM-Grenze 3 GB (`NC_OFFICE_MEM`, ohne Auslagern), `restart: always`, Healthcheck wie im Abbild
  (`coolwsd --probe`; das Abbild hat keine Shell). Einstellungen: `aliasgroup1=https://cloud.<domain>:443` (nur diese Nextcloud darf Dokumente öffnen), TLS macht der
  Host-nginx (`ssl.enable=false`, `ssl.termination=true`), Wörterbücher `de_DE en_US`. **Keine Admin-Konsole:** `admin_console.enable=false` (ohne Passwort, nichts zu
  verwahren) und im nginx zusätzlich `/browser/dist/admin`, `/cool/adminws`, `/cool/getMetrics` gesperrt. **Keine Rückfragen des Servers:** `welcome.enable=false`,
  `allow_update_popup=false`, `fetch_update_check=0` (kein Abruf von Versionsdaten; Quelle: `coolwsd.xml.in` Zweig `distro/collabora/co-25.04` und `wsd/COOLWSD.cpp`: geprüft wird
  nur bei > 0), `logging.level=warning`. Der Container hat `cap_drop: ALL` + `CHOWN FOWNER SYS_CHROOT MKNOD` (Datei-Fähigkeiten von `coolforkit-caps`; kein `privileged`,
  kein `SYS_ADMIN`); bewusst ohne `no-new-privileges`, weil Datei-Fähigkeiten damit wirkungslos wären. CODE speichert nichts Dauerhaftes (Dokumente liegen in Nextcloud).
  **Datenschutz-Rest:** Willkommens-, Feedback- und Update-Seiten im Editor lädt der Browser der Nutzer von `rating.collaboraonline.com`; vollständig abschalten geht in
  Collabora nur mit `home_mode.enable` (dann höchstens 20 Verbindungen/10 Dokumente, nur für private Nutzung) – deshalb aus. CODE ist die Community-Ausgabe ohne Herstellersupport.
  **nginx** `office.<domain>`: erlaubt sind nur `/browser`, `/hosting/discovery`, `/hosting/capabilities`, `/cool/…` (WebSocket mit `Upgrade`); alles andere 404; HSTS,
  keine eigenen Frame-Kopfzeilen (Collabora setzt `frame-ancestors` selbst). **Verbindung (eigener Server):** Nextcloud → Collabora über `https://office.<domain>`
  (`wopi_url` = `public_wopi_url`, `disable_certificate_verification = no`, **kein** `allow_local_remote_servers`; der Server muss seine eigene öffentliche Adresse aus dem Container
  erreichen – der Selbsttest prüft das); Collabora → Nextcloud über `extra_hosts: cloud.<domain>:host-gateway`. `wopi_allowlist` = nur das Netz des Office-Containers
  (`172.30.121.0/24`) + die öffentliche Adresse des Servers. **Verbindung (Ersatz):** dieselben Werte, die die Nextcloud-Option „Use the built-in CODE“ setzt
  (`richdocuments` `AdminSettings.vue`/`setBuiltinServer`): `wopi_url = https://cloud.<domain>/custom_apps/richdocumentscode/proxy.php?req=`, Zertifikatsprüfung an;
  `public_wopi_url` und `wopi_allowlist` entfallen (die eingebaute CODE ruft von innen zurück).
  **richdocuments** (Nextcloud Office, AGPL-3.0-or-later): Release-Archiv fest mit Version + SHA-256 (`NC_OFFICE_APP_*`, Stand 2026-12-11: 11.1.4 für Nextcloud 34), offline
  eingespielt wie user_oidc. **Schon vorhanden** (z. B. über den App-Store)? Dann bricht nichts ab: gleiche Version → nur einschalten und einstellen; neuere → wird weiterverwendet;
  ältere → auf die feste Version gebracht (`occ upgrade`). Gruppen-Beschränkungen aus den Nextcloud-Office-Einstellungen bleiben unberührt; wer Nextcloud nutzen darf (`cloud.access`),
  darf auch Office; kein 18+-Bezug.
  **Automatischer Wechsel** (`office auto`, Standard an): der vorhandene 10-Minuten-Abgleich (`nextcloud sync auto`) prüft den Container („gesund“ = läuft, `/hosting/discovery`
  lokal 200 und – mit Zertifikat – für Nextcloud über `https://office.<domain>` erreichbar). **2× hintereinander ungesund → Ersatz** + Warnung (Journal, `office status`, `ghostnode check`,
  `nextcloud.json`); **2× hintereinander gesund → zurück** – aber nur, wenn die Automatik umgeschaltet hat (ein von Hand gewählter Ersatz bleibt, bis jemand `office an` sagt). **Flatterschutz:**
  mindestens 30 Minuten (`NC_OFFICE_HOLD`) zwischen zwei Wechseln, in beide Richtungen; aufgeschobene Wechsel stehen im Protokoll. Steht Nextcloud selbst (Update/Wartung), zählt der Lauf nicht.
  Ist kein Ersatz installiert, gibt es nur eine Warnung (App `richdocumentscode` über das App-Store-Fenster holen). Alle Wechsel stehen mit Zeit im Nextcloud-Protokoll
  (`/var/log/ghostnode-nextcloud.log`, Zeilen `[office] …`), ohne Geheimnisse. Der Zustand (Modus, Zähler, letzter Wechsel) liegt in `/etc/ghostnode/nextcloud-office.state` (0640).
  Solange Office an ist, zieht `ghostnode nextcloud install|update` es nach (idempotent; ein Ersatz-Zustand bleibt dabei erhalten). Zentrale/Agent: `nextcloud.json` enthält `office`, `office_host`,
  `office_mode` (`eigen`/`ersatz`/leer), `office_auto`, `office_by`, `office_switched`, `office_reason`, `office_healthy`, `office_checked` und `office_warn` (Ersatz durch die Automatik oder ungesund);
  der Container erscheint unter `containers.office`.
- **Hintergrundjobs:** `ghostnode-nextcloud-cron.timer` startet alle 5 Minuten `cron.php` im Container (Einstellung „Cron“, kein AJAX-Cron).
- **Sicherheit:** Brute-Force-Schutz an; App-Store aus (nur die festen Apps), Update-Prüfung aus (Updates nur über die feste Version hier).
  Aus, weil sie nach außen telefonieren oder hier nichts nützen: `nextcloud_announcements`, `updatenotification`, `survey_client`, `support`,
  `firstrunwizard`, `recommendations`, `weather_status`, `app_api`, `lookup_server_connector` (würde Profildaten an lookup.nextcloud.com
  geben); `lookup_server` leer, Verbindungsprüfung nur gegen die eigene Domain. Keine Beispieldateien für neue Konten.
- **Push an Handy-Apps: aus (Standard).** Nextclouds Push-Proxy (`push-notifications.nextcloud.com`) gibt die Benachrichtigungen an Apple
  (APNs) bzw. Google (FCM) weiter – US-Anbieter (CLOUD Act/FISA; Inhalte verschlüsselt, Metadaten nicht). Nextcloud hat dafür keinen eigenen
  Schalter; `has_internet_connection = false` hält den Versand an (App-Store/Verbindungsprüfung sind ohnehin aus). Einschalten nur bewusst:
  `ghostnode nextcloud push an` (Hinweis + Bestätigung im Terminal oder `--ja`), aus: `ghostnode nextcloud push aus`. Ohne Push holen die Apps
  neue Nachrichten beim Öffnen.
- **Serverseitige Verschlüsselung: aus (bewusst).** Die Schlüssel lägen auf demselben Server wie die Daten – gegen jemanden mit Zugriff auf den
  Server schützt sie nicht, sie kostet Leistung und macht Wiederherstellungen riskanter (ohne Schlüssel sind die Dateien verloren). Schutz für den
  Datenträger ist Sache des Servers/Hosters. Für die Storage Box wäre sie sinnvoller (fremder Speicher) – dann nur für diesen Mount, mit Backup der
  Schlüssel (`config.php` + `data/files_encryption`), und erst nach einem Test.
- **Externer Speicher (Storage Box):** nur über einen **eigenen Sub-Account** (Hetzner Robot → Storage Box → Sub-Accounts, z. B. `uNNNNN-sub3`).
  **Nie** den Backup-Zugang (`ghostnode cloud`, z. B. sub1) oder den Zusatzspeicher (`ghostnode speicher`, z. B. sub2) – das Script lehnt beide
  und das Hauptkonto ab. Passwort unsichtbar im Terminal (oder `--stdin`), gespeichert nur in `/etc/ghostnode/nextcloud-speicher.env` (0600) und
  verschlüsselt in Nextcloud. Eingebunden als „Storage Box“ (SFTP, Port 23), sichtbar nur für die Gruppe `admin`; Freigabe an andere Gruppen in
  Nextcloud → Verwaltung → Externer Speicher. Inhalte dort sind **nicht** im täglichen Backup.
- **Hauptspeicher auf der Storage Box (`ghostnode nextcloud hauptspeicher …`):** der ganze Datenordner (alle Dateien der Nutzer) liegt dann
  auf einer Storage Box statt lokal – nicht nur ein „Externer Speicher“. Wieder ein **eigener Sub-Account** (nie Backup, Zusatzspeicher oder
  externer Speicher – das Script lehnt alle ab, auch das Hauptkonto). Einbindung über **SMB 3** (`//uNNNNN-subN.your-storagebox.de/uNNNNN-subN`,
  Port 445, Option `seal` = verschlüsselt, `cache=none` gegen Fehler bei Dateien ≥ 4 GB laut Hetzner-Doku) als systemd-Mount `/mnt/gnnextcloud`
  (`mnt-gnnextcloud.mount`, uid/gid 33 = www-data im Container, 0770). Zugang nur in `/etc/ghostnode/nextcloud-hauptspeicher.cred` (0600 root,
  Format von `mount.cifs`), nie in argv/Protokoll.
  1. Hetzner Console → Storage Box → Sub-Accounts: neuen Sub-Account anlegen, **SMB/Samba erlauben** (und auf der Box SMB eingeschaltet;
     „Externe Erreichbarkeit“ nur nötig, wenn der Server nicht bei Hetzner steht). **Automatische Snapshots** der Box einschalten.
  2. `ghostnode nextcloud hauptspeicher storagebox --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN` (Passwort unsichtbar oder
     `--stdin`; ältere Gegenstelle: `--smb=3.0`). Ablauf: einhängen → Prüfungen (Box leer oder von dieser Nextcloud, Platz ≥ Daten + 10 % + 1 GB)
     → `ghostnode-backup` (ohne frisches Backup Abbruch) → Wartungsmodus → App-Container aus → `rsync --delete` als www-data in einem Wegwerf-Container
     (Quelle maßgeblich; die ganze Box ist gebunden und rsync läuft nur, wenn dort die Prüfdatei liegt – nie gegen einen leeren Einhängepunkt)
     → Prüflauf (`rsync -n`, keine Abweichung) → Compose + Dienst umstellen → Start → Prüfung → Wartungsmodus aus. Klappt etwas nicht, läuft
     Nextcloud unverändert lokal weiter. Der Pfad im Container bleibt `/srv/ncdata` (kein `files:scan` nötig, `config.php` unverändert).
  3. Prüfen (Dateien da, Hochladen geht), dann die alte lokale Kopie löschen: `ghostnode nextcloud hauptspeicher alte-kopie-loeschen`
     (nur im Terminal, nie automatisch).
  - **Nie ohne Box:** leerer Einhängepunkt mit `chmod 000` + `chattr +i`, Prüfdateien `.ghostnode-hauptspeicher` auf der Box (Wurzel und
    Datenordner), Compose-Bind mit `create_host_path: false`, `ghostnode-nextcloud.service` mit `BindsTo=` + `RequiresMountsFor=` +
    `ExecStartPre`-Prüfung, und `ghostnode update` startet ohne eingehängte Box nichts. Die Prüfdatei im Datenordner (der Nextcloud gehört)
    schreibt www-data im Container, nie root. `alte-kopie-loeschen` löscht nur, wenn die laufende Nextcloud die Prüfdatei in `/srv/ncdata` sieht.
  - **Leistung:** Dateisperren laufen über Valkey (`memcache.locking`, gesetzt vom Abbild über `REDIS_HOST`), der Vorschau-/App-Cache
    (`appdata_<instanceid>`) bleibt lokal (eigener Bind über dem Box-Ordner). SMB bleibt langsamer als die lokale Platte.
  - **Backup:** Datenbank + `config/` weiter täglich lokal; die **Dateien nicht** (auch nicht mit `NC_DATA_BACKUP='1'`) – sie sind nur durch die
    Snapshots der Storage Box gesichert. `ghostnode nextcloud status`, `ghostnode check` und die Zentrale weisen darauf hin.
  - **Füllstand und Budget:** `ghostnode nextcloud status`, `ghostnode check` und die Zentrale zeigen (a) die **ganze Box** (`df` auf dem
    Einhängepunkt – bei Hetzner zählen Snapshots und andere Sub-Accounts mit) und (b) das **GhostCloud-Budget**: von Nextcloud genutzter
    Platz (Summe „used“ aller aktiven Konten aus `occ user:list --info`, alle 10 Minuten vom Abgleich, ohne Notfall-Admin) gegen
    `--budget=10T` bzw. `ghostnode nextcloud hauptspeicher budget 10T` (Standard: ganze Box; `budget ganz` setzt zurück). Warnung ab 80 %,
    rot ab 90 % – getrennt für Box und Budget. Dazu die **Summe der vergebenen Quotas** gegen das Budget (Standard-Quota aufgelöst; Konten
    ohne Grenze werden gezählt) – so ist eine Überbuchung sichtbar (z. B. 10 TB = 500 × 20 GB oder 100 × 100 GB). Sub-Accounts haben bei
    Hetzner soweit bekannt keine eigene Grenze – das Budget ist nur eine Anzeige/Warnung, keine Sperre; begrenzen tun die Quotas in Nextcloud.
  - **Harte Grenze (Besitzerin, 2026-12-19):** `ghostnode nextcloud hauptspeicher grenze an|aus` (Standard **an**, sobald ein Budget gesetzt ist; ohne
    Argument: Stand). Die Storage Box teilt sich die GhostCloud mit der privaten Netzwerk-Festplatte der Besitzerin (anderer Sub-Account) – die
    Cloud darf sie nie volllaufen lassen. Ab **100 %** des Budgets (gemessen im 10-Minuten-Lauf) nimmt Nextcloud **keine neuen Uploads** mehr an;
    Lesen, Herunterladen und Löschen gehen weiter. Weg: Nextcloud-Kontingente über `occ` (kein schreibgeschützter Datenordner – Nextcloud liefe in
    Fehler; kein Wartungsmodus – der sperrte auch Lesen/Löschen): jedes aktive Konto (außer Notfall-Admin) bekommt als Quota seine aktuelle
    Belegung (aufgerundet auf ganze MB) via `occ user:setting -- UID files quota "N MB"`, die Standard-Quota neuer Konten wird `1 MB`
    (`occ config:app:set files default_quota --value="1 MB"`). Ursprüngliche Werte (roh, nur wo gesetzt) und der alte Standardwert stehen in
    `/etc/ghostnode/nextcloud-grenze.tsv` (0600). Solange die Sperre gilt, zieht jeder Lauf die Quota nach unten, wenn jemand löscht, sperrt neue
    Konten mit und setzt von Hand erhöhte Quotas zurück. **Freigabe unter 98 %** (Hysterese): Quotas zurück (`user:setting … "<alt>"` bzw.
    `user:setting --delete -- UID files quota`, Standard-Quota zurück per `config:app:set|delete`) – nur wo die Quota noch unser Wert ist (eine
    Änderung von Hand bleibt). `grenze aus` hebt eine bestehende Sperre sofort auf. Sichtbar in `ghostnode nextcloud status` / `hauptspeicher status`
    (rot „Uploads GESPERRT“), in der Zentrale-Karte (Admin → Server) und im Protokoll `/var/log/ghostnode-nextcloud.log` (Zeilen `[grenze]`).
    Belege: Nextcloud-Administrationshandbuch (docs.nextcloud.com) – Benutzerverwaltung (Quota-Werte „500 MB“, „5 GB“), occ_users.html
    (`user:setting`, Option `--delete`), occ_apps.html (`config:app:get|set|delete`). Der Schlüssel `files quota` / `files default_quota` steht
    dort nicht als occ-Beispiel; er ist der, den Nextcloud für Kontingente nutzt (auch von `werkzeug quota` verwendet). **Nicht gegen ein echtes
    Nextcloud ausprobiert** (nur Mock-Tests) – vor dem ersten Ernstfall mit einem Testkonto und kleinem Budget prüfen. Läuft nur im
    Abgleich-Lauf (Webseite auf demselben Server).
  - **Zurück:** `ghostnode nextcloud hauptspeicher lokal` (Backup, Platzprüfung, Wartung, `rsync --delete` zurück, Mount aus). Die Daten auf der
    Box bleiben als Kopie, der Sub-Account bleibt dafür reserviert. `ghostnode nextcloud remove` verlangt vorher `lokal`.
- **Backup:** täglich `nextcloud-datenbank.sql.gz` (Wartungsmodus nur während des Dumps), `nextcloud-config.tar.gz` (`config/`, im
  Container als www-data gelesen), `nextcloud-einstellungen.tar.gz` (`nextcloud.conf`/`nextcloud.env`) und `nextcloud-apps.json`. Der **Datenordner ist nicht dabei** (zu groß) – mit `NC_DATA_BACKUP='1'` in
  `/etc/ghostnode/nextcloud.conf` kommt `nextcloud-daten.tar.gz` dazu (Platz prüfen!).
- **Update (`ghostnode update` bzw. `ghostnode nextcloud update`):** neue Version oben im Modul eintragen (Tag + Digest, höchstens **eine**
  Hauptversion weiter – sonst bricht das Script vor jeder Änderung ab). Ablauf: `ghostnode-backup` → neues Abbild laden → Wartungsmodus →
  Sicherungspunkt (Datenbank-Dump + Code/config) → Container stoppen → neues Abbild starten (der Einstieg des Abbilds führt `occ upgrade` aus) →
  Prüfung (`occ status`: Version, keine Wartung, kein offenes Upgrade). Schlägt das fehl: **Rücknahme** – altes Abbild, Code/config und Datenbank
  vom Sicherungspunkt, der Fehlversuch bleibt als `rollback/html.fehler.tar.gz`. Der Sicherungspunkt entsteht im
  Wartungsmodus – bei der Rücknahme wird er vor dem Start ausgeschaltet. Gleiche Version mit neuem Digest = nur Container ersetzen.
- **Nie als root auf dem Host entpacken:** Nextcloud-Archive (`nextcloud-config.tar.gz`, `nextcloud-daten.tar.gz`, `rollback/*.tar.gz`) nie als root in
  `/var/lib/ghostnode-nextcloud/…` entpacken – die Ordner gehören www-data (UID 33, im Container dieselbe), root würde dort gelegten Links folgen.
  Immer im Container als www-data zurückspielen (`docker compose … run --rm --no-deps -T -u www-data --entrypoint tar app -xzf - -C …`), so wie
  die Scripte es tun.
- **Wiederherstellen von Hand:** `systemctl stop ghostnode-nextcloud`; `gunzip -c nextcloud-datenbank.sql.gz | mysql nextcloud`;
  `config/` aus `nextcloud-config.tar.gz` im Container als www-data zurückspielen (`docker compose -p ghostnode-nextcloud
  -f /opt/ghostnode/nextcloud/docker-compose.yml run --rm --no-deps -T -u www-data --entrypoint tar app -xzf - -C /var/www/html < nextcloud-config.tar.gz`
  – nie als root direkt in den Ordner); `ghostnode nextcloud install`;
  danach `ghostnode nextcloud occ maintenance:data-fingerprint`.
- **Robuste Einrichtung:** Einstellungen ohne Geheimnis setzt das Script einzeln mit `occ config:system:set`. Werte mit Geheimnis
  (Datenbank-Passwort, Mail-Passwort) gehen über stdin in `occ config:import`; vorher wird `config.php` kopiert und danach geprüft, dass die
  Grundwerte (`instanceid`, `passwordsalt`, `secret`, Datenordner, Datenbank) unverändert sind und der neue Wert da ist – sonst kommt die Kopie
  zurück und die Einrichtung bricht ab. Der externe Speicher wird nach dem Import in der Mount-Liste nachgeprüft. Am Ende jedes install/update
  läuft ein **Selbsttest** (`occ status`, `trusted_domains`, Anbieter in user_oidc, OIDC-Discovery der Webseite aus dem Container,
  `https://cloud.<domain>/status.php` über nginx) – schlägt er fehl, endet der Lauf mit Fehler und nennt die Gründe.
- **MariaDB „READ COMMITTED“:** nur je Verbindung über Nextclouds `dbdriveroptions` (PDO-Option `MYSQL_ATTR_INIT_COMMAND` =
  `SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED`) – die globalen Einstellungen der MariaDB (und damit die Webseite) bleiben unberührt.
  Klappt danach keine Datenbank-Abfrage, wird die Option wieder entfernt (Hinweis).
- **Umbenennen:** GhostNode-Namen werden in Nextcloud nur angezeigt (beim nächsten Anmelden aktualisiert); die Kennung ist die Konto-Nummer –
  Umbenennen oder ein später neu vergebener Name ändern nichts an Dateien oder Freigaben.
- **Konto auf der Webseite löschen:** vorher das Nextcloud-Konto löschen (`ghostnode nextcloud occ user:delete <Konto-Nummer>`) – sonst bleibt es
  (deaktiviert durch den Abgleich) mit seinen Dateien liegen. Konto-Nummern werden normalerweise nicht neu vergeben; nach einem Zurücksetzen der
  Zähler (z. B. ältere MariaDB/MySQL nach einem Neustart, SQLite-Tabellen ohne AUTOINCREMENT, Import in eine neue Datenbank) könnte eine
  gelöschte Nummer aber wieder auftauchen – das neue Konto bekäme dann die alten Dateien.

### Nextcloud-Werkzeuge in der Zentrale (`ghostnode nextcloud werkzeug`)
Zentrale → 🖥 Server → **☁️ Nextcloud → Werkzeuge**: die wichtigen occ-Aufgaben als feste Aktionen – **nie ein freies occ-Feld**. Die Webseite
legt den Auftrag `nc_tool` mit `NAME [WERT …]` ab, der Root-Agent prüft Name und Werte gegen seine eigene Liste (Block `gn-nctool-agent`) und ruft
`ghostnode nextcloud werkzeug NAME WERT…` auf; das Root-Script prüft ein drittes Mal und gibt die Werte einzeln (hinter `--`) an occ – keine Shell.
Ausgabe höchstens 58 Zeilen à 300 Zeichen, ohne Farb-/Steuerzeichen, Passwörter/Tokens und Freigabe-Links (`/s/<Token>`) geschwärzt. Im Terminal:
`ghostnode nextcloud werkzeug liste`. Die Art gilt je Form (z. B. `appstore status` = Ansehen).

| Art | Aufgaben (occ) | Rechte |
|---|---|---|
| Ansehen | `status`, `pruefen` (setupchecks), `apps` (app:list), `app_updates` (nur bei offenem App-Store), `benutzer [SEITE]`, `benutzer_info UID`, `gruppen`, `log [1–50]` (log:tail, **nur RootAdmins**), `jobs` (background-job:list), `extern` (ohne Zugangsdaten), `zweifaktor_status UID`, `hintergrund`, `appstore status` | `system.manage` + RootAdmin oder Server-Code; ohne globale Sperre |
| Ändern | `wartung an\|aus`, `db` (add-missing-indices/-columns/-primary-keys), `reparieren [teuer]`, `scan UID\|alle`, `aufraeumen` (files:cleanup), `app_update` (nur im App-Store-Fenster), `appstore an [MIN]\|aus`, `mimetype`, `aktivieren\|deaktivieren UID`, `email UID ADR`, `quota UID 10GB\|none\|default`, `gruppe_rein\|gruppe_raus UID GRUPPE` | zusätzlich **immer Passwort + 2FA** (5 Minuten), nie aus der Admin-App, nicht bei Not-Aus (die Wartung der Webseite sperrt nicht), Audit „security“; **`scan alle` und `gruppe_rein` nur RootAdmins** |
| Gefahr | `papierkorb UID\|alle`, `versionen UID\|alle`, `zweifaktor_aus UID` | zusätzlich eingetippte Kennung bzw. `ALLE`; **„alle“ und 2FA aus nur RootAdmins** |

- **Prüfungen:** Kennung `[A-Za-z0-9_][A-Za-z0-9_.@-]{0,63}` (kein `-` am Anfang, keine Pfade/Leerzeichen/Unicode), Gruppe ebenso und nie `admin`,
  E-Mail mit fester Form, Quota nur Zahl + MB/GB/TB, `none` oder `default`, Zahlen mit Grenzen; `ALLE`/`Alle` nie als Kennung.
- **Geschützte Konten:** vor jeder Konto-Aufgabe holt das Root-Script die echte Kennung mit `occ user:info --output=json` (Nextcloud findet Kennungen
  ohne Groß-/Kleinschreibung) und gibt nur diese an occ. Der Notfall-Admin wird in keiner Schreibweise deaktiviert. Konten der Nextcloud-Gruppe
  `admin` (echte Gruppenliste) und der Notfall-Admin: `aktivieren/deaktivieren/email/quota/gruppe_raus/zweifaktor_aus/papierkorb/versionen` aus der
  Zentrale nur RootAdmins – der Agent setzt dafür `GN_NCT_SU=1` nur nach eigener Prüfung der RootAdmin-Liste (`GN_NCT_VON=web` immer); im root-Terminal
  immer erlaubt. Die Webseite schützt zusätzlich die Konten der Besitzerin, der RootAdmin und der Systemrolle (Kennung = Konto-Nummer).
  `lost_password_link` bleibt `disabled` – eine neue E-Mail-Adresse öffnet nie einen Passwort-Reset per Mail.
- **Bekannte Grenze:** Passwort + 2FA (Step-up) und die eingetippte Bestätigung prüft nur die Webseite; der Agent prüft RootAdmin-Liste,
  Server-Code/Freigabe und die Werkzeug-Liste, das Root-Script Werte und geschützte Konten.
- **Lange Läufe** (`scan alle`, `reparieren teuer`, `papierkorb/versionen alle`) laufen im Hintergrund (`systemd-run`, Einheit
  `ghostnode-nc-werkzeug`, höchstens 6 h) mit eigener Sperre (`/run/ghostnode-nc-werkzeug.lock`) statt der globalen; Stand in
  `/var/lib/ghostnode/nextcloud-werkzeug.json` → Karte „Ergebnis“. „läuft“ schreibt erst der Lauf selbst; bei Abbruch (`systemctl stop`, Zeitlimit)
  steht „Fehler – abgebrochen“, ein „läuft“ ohne aktive Einheit (z. B. SIGKILL) zeigt die Zentrale als „abgebrochen“. Lesende Werkzeuge,
  `hintergrund` und `status` nehmen die globale Sperre nicht.
- **Absichtlich nicht dabei:** Passwörter (`user:resetpassword`, `user:add` – Konten kommen über „Mit GhostID anmelden“, Notzugang
  `/login?direct=1`), `user:delete`, Apps installieren/abschalten, `config:*`, `encryption:*`, `upgrade`/`db:convert-type` (macht `ghostnode update`
  mit Sicherungspunkt), Gruppen anlegen/löschen, Gruppe `admin`. Dafür bleibt `ghostnode nextcloud occ …` im Terminal.
- **Wartungsmodus und Backup:** das Backup legt vor `maintenance:mode --on` die Marke `/var/lib/ghostnode/nc-backup-wartung` an und löscht sie nach
  `--off`. Ist Nextcloud schon in Wartung ohne Marke (z. B. über die Werkzeuge), lässt das Backup sie an; liegt die Marke noch (abgebrochenes Backup),
  beendet das nächste Backup die Wartung. `wartung an|aus` über die Werkzeuge löscht die Marke und merkt sich den Zeitpunkt
  (`nc-wartung-seit`) – die Zentrale zeigt „Wartung an seit …“ (Werkzeuge oder Backup).

## Pixelfed – Bilder (📸 optional, `ghostnode pixelfed`)

```bash
ghostnode pixelfed install [--domain=pixel.<domain>] [--bild-mb=15] [--video-mb=50] [--foederation=an|aus]
ghostnode pixelfed update      # festen Stand (PXF_VERSION + PXF_COMMIT oben in server/module/66-pixelfed.sh) einspielen
ghostnode pixelfed backup      # nur Pixelfed: geprüft (gzip -t, tar -t), mit den age-Empfängern verschlüsselt → /var/backups/ghostnode/pixelfed-*.tar.age
ghostnode pixelfed status | logs | remove [--daten-loeschen]
```

**Vorher:** DNS-Eintrag `pixel.<domain>  A/AAAA  <Server-IP>` (oder Wildcard `*`), dann `ghostnode backup` und `ghostnode update`.
**Voraussetzung für die Anmeldung:** Pixelfed bekommt als E-Mail immer die Postfach-Adresse `u<ID>@<Postfach-Domain>` (Einstellung
`inbox_domain`, sonst `post.<domain>`), nie die private Adresse. Pixelfed prüft die Adresse per DNS – die Postfach-Domain braucht einen
**MX- oder A/AAAA-Eintrag** (sonst legt Pixelfed kein Konto an). **Danach:** Webseite → Zentrale → Rollen → Recht **`pixelfed.access`**
an die Rollen geben, die Pixelfed nutzen dürfen – keine Rolle bekommt es von selbst.

- **Stand:** fest auf Tag **und** Commit (v0.15.2 = `b19607f…`); der Tag wird gegen den Commit geprüft. `ghostnode update` wechselt den
  Stand **nie** (meldet nur, dass einer wartet).
- **Update:** Backup (Code 0/3, sonst Abbruch) → Wartung → Sicherungspunkt (Commit, `.env`, Datenbank-Dump in `/var/lib/ghostnode-pixelfed/rollback`,
  0700 root, Klartext nur während des Updates) → neuer Commit → `composer install --no-dev -o` → `migrate --force`. Fehler: alter Commit +
  `.env`; die Datenbank wird nur zurückgespielt, wenn die Migration gelaufen ist. Scheitert die Rücknahme selbst, **bleibt Pixelfed in
  Wartung** (Horizon aus, Marke `rollback-fehlgeschlagen`, auch `ghostnode update` und das Ende des Not-Aus heben das nicht auf) – der
  Sicherungspunkt bleibt liegen; behoben mit dem nächsten erfolgreichen `ghostnode pixelfed update`.
- **Betrieb:** Benutzer `pixelfed`, Code `/var/www/pixelfed`, eigener PHP-FPM-Pool (open_basedir: Code + eigenes tmp; `exec`, `shell_exec`,
  `system`, `passthru`, `popen` u. a. gesperrt, `proc_open` bleibt für ffmpeg/jpegoptim), eigene Datenbank, eigener Valkey (nur Unix-Socket),
  Horizon, Cron `schedule:run`. Root schreibt nie selbst in den Code-Ordner; jeder Aufruf als `pixelfed`/Web-Benutzer läuft in eigener Sitzung
  (`setsid`) und ohne die globale Sperre (`200>&-`).
- **Anmeldung:** nur „Mit GhostID anmelden“. Registrierung, App-Registrierung, Mastodon-Anmeldung und Passwort-Zurücksetzen per Mail
  (`/password/…`) sind aus. Notfall-Konto: `/etc/ghostnode/pixelfed-admin.txt` (0600).
- **Zugangs-Abgleich (alle 10 min, auch ohne eingeschaltete Anmeldung):** gesperrte, gebannte und abgelaufene GhostIDs werden in
  Pixelfed **sofort** gesperrt; Konten ohne Recht höchstens 25 je Lauf (mehr → nichts davon, Warnung + Admin-Karte). Gesperrt heißt
  `suspended` (Pixelfed blockiert damit die Passwort-Anmeldung; „disabled“ würde Pixelfed bei jeder Anmeldung aufheben), Sitzungen, OAuth-Tokens
  und `remember_token` werden neu gesetzt – Pixelfed v0.15.2 prüft den Status nicht je Anfrage.
- **Föderation:** Standard **aus**. Nur bewusst mit `--foederation=an` – dann gilt die IFTAS-„Do Not Interact“-Liste (gleiche Quelle und
  Prüfung wie das Mastodon-Modul, täglich) als Domain-Sperren in Pixelfed; nur selbst gesetzte Sperren werden wieder aufgehoben.
- **Jugendschutz / Not-Aus:** Regeln „keine 18+-Inhalte“, sensible Medien in öffentlichen Zeitleisten aus. Not-Aus der Webseite → innerhalb
  einer Minute (`ghostnode-pixelfed-wache.timer`, eigene Sperre `/run/ghostnode-pixelfed.lock`, nie die globale) als root: nginx-Block nur 503,
  PHP-FPM-Pool aus (ist er der einzige dieser PHP-Version: php-fpm gestoppt), Horizon aus, zusätzlich `artisan down`. Danach alles zurück.
- **Backups:** täglich über den Hook im verschlüsselten Server-Backup. Meldet ein Hook einen Fehler (`<NAME>_BACKUP_FEHLER`), gibt
  `ghostnode-backup` jetzt **Code 4** (Archiv unvollständig – Updates brechen ab). `remove --daten-loeschen` löscht nur nach einem eigenen,
  geprüften Pixelfed-Backup. Handbackups werden nach `BACKUP_KEEP_DAYS` gelöscht.

**Rauchtest nach der Installation (und nach jedem `ghostnode pixelfed update`):** mit einem Testkonto über „Mit GhostID anmelden“ ein Bild,
ein kurzes Video (mp4) und ein Profilbild hochladen, einen Beitrag ansehen, als Notfall-Admin die Admin-Seiten (`/i/admin/dashboard`,
Einstellungen, Instanzen) öffnen; danach `ghostnode pixelfed logs` bzw. `storage/logs/laravel-*.log` auf Warnungen zu **open_basedir** oder
**„… has been disabled for security reasons“** prüfen. Treten solche Warnungen auf, die Funktion (bzw. den Pfad) nicht von Hand im Pool
eintragen (wird beim nächsten Lauf überschrieben), sondern im Script `pxf_pool_text` anpassen – bei Bedarf als Einstellung in
`/etc/ghostnode/pixelfed.conf` (z. B. eigener Schlüssel für die gesperrten Funktionen) nachrüsten und dann `ghostnode pixelfed install`.

## GhostChat – Matrix-Chat (💬 optional, `ghostnode matrix`)

```bash
ghostnode matrix install [--domain=matrix.<domain>] [--web=chat.<domain>] [--foederation=an|aus] [--erlaubt=a.org,b.org] [--upload-mb=50]
ghostnode matrix update        # festen Stand (MX_IMAGE + MX_ELEMENT_* oben in server/module/71-matrix.sh) einspielen – Backup vorher
ghostnode matrix backup        # nur GhostChat: geprüft, mit den age-Empfängern verschlüsselt → /var/backups/ghostnode/matrix-*.tar.age
ghostnode matrix sync | status | logs | remove [--daten-loeschen]
ghostnode matrix anrufe [status|an|aus]   # 📞 Anrufe 1:1 über den eigenen TURN-Server (Standard an, sobald coturn hier läuft)
ghostnode matrix admin an | aus | status   # 🛠 GhostChat-Admin (Synapse Admin auf chat.<domain>/admin/) – Standard aus
```

**Vorher:** DNS-Einträge `matrix.<domain>` und `chat.<domain>` (A/AAAA auf den Server, oder Wildcard `*`), dann `ghostnode backup` und
`ghostnode update` (die Webseite muss `tools/matrix-oidc.php` kennen). **Danach:** Zentrale → Rollen → Recht **`chat.access`** an die
Rollen geben, die chatten dürfen – keine Rolle bekommt es von selbst. Die Webseite zeigt „💬 Chat“ (Leiste, Mein Bereich, Startseite) erst,
wenn der Dienst eingerichtet ist.

- **Homeserver:** Synapse (offizielles Abbild, Tag + Digest) + PostgreSQL (eigener Container, eigene Datenbank `synapse`, nur internes Netz),
  Docker Compose `ghostnode-matrix`, Port nur `127.0.0.1:18130`. Konten heißen **`@name:<domain>`** (server_name = Hauptdomain, fest für immer);
  `/.well-known/matrix/client` (und bei Föderation `/server`) liefert die Webseite selbst (`matrixwk.php`) – kein Eingriff in den nginx-Block der Hauptdomain.
- **Web-Client:** Element Web auf `chat.<domain>` (fester Release, SHA-256), Marke „GhostChat“, eigener Server fest eingestellt; keine
  Integrationen, Analyse, Karten, Jitsi/Element Call von element.io; Jitsi zeigt auf den eigenen Web-Client (kein meet.element.io).
- **📞 Anrufe (1:1, Sprache + Video):** klassische Matrix-Anrufe (WebRTC, Ende-zu-Ende verschlüsselt per DTLS-SRTP) **nur** über den eigenen
  TURN-Server (coturn, Teil „turn“, `turn.<domain>`). Synapse gibt je Konto Zugangsdaten aus, die nach **1 h** ablaufen (`turn_uris` +
  `turn_shared_secret_path`; das Geheimnis kommt aus `/etc/turnserver.conf` → `/var/lib/ghostnode-matrix/synapse/turn.secret`, 0600 –
  nie in argv/Protokoll). Element: `webRtcAllowPeerToPeer=false` → Medien laufen immer über das Relais, die Gegenseite sieht keine IP-Adresse;
  `/.well-known/matrix/client` schaltet den Rückfall auf `turn.matrix.org` ab (`io.element.voip.disable_fallback_ice`). **Ohne coturn bleiben
  Anrufe aus** (kein Anruf-Knopf, kein fremder STUN/TURN) – `ghostnode matrix install` sagt das; dann DNS `turn` setzen, `ghostnode update`,
  `ghostnode matrix install`. Gilt gleich in 🔞-Räumen (nichts verlässt den Server). Räume mit mehr als 2 Personen: kein Anruf-Knopf
  (Widgets aus). **Gruppenanrufe** (Element Call + LiveKit + lk-jwt-service) kommen erst mit Synapse ≥ 1.167 – `--gruppen=an` wird abgelehnt.
  coturn (Teil „turn“) ist kein offenes Relais: nur zeitlich begrenzte Zugangsdaten (`use-auth-secret`), kein TCP-Relais, keine Ziele in
  privaten/besonderen Netzen (10/8, 172.16/12, 192.168/16, 127/8, 169.254/16, 100.64/10, 0/8, ::1, fc00::/7, fe80::/10, IPv4-in-IPv6 …).
  Grenzen: Wer in Element „Peer-to-Peer erlauben“ selbst einschaltet, gibt der Gegenseite seine eigene IP-Adresse. Bei Sperre/Bann gelten schon
  ausgegebene TURN-Zugangsdaten bis zu 1 h weiter (Synapse gibt danach keine neuen aus). Element X (neue Mobil-App) ruft nur über Element Call
  an – dafür gibt es hier noch keinen eigenen Dienst (s. Gruppenanrufe); die klassische Element-App nutzt `turn_uris` wie Element Web.
- **Anmeldung:** nur „Mit GhostID anmelden“ (OIDC, Recht `chat.access`, Kennung = Konto-Nummer). Eigene Registrierung, Passwörter und
  Gäste sind aus. Admin-Schnittstelle `/_synapse/admin` ist von außen gesperrt; ein lokaler System-Admin `gnsystem` (Token nur in
  `/etc/ghostnode/matrix.env`) gleicht ab.
- **Zugangs-Abgleich (alle 5 min):** gesperrte, gebannte, abgelaufene Konten sofort gesperrt (`locked` – alle Sitzungen wirkungslos);
  ohne Recht höchstens 25 je Lauf (mehr → nichts davon, Warnung); mit Recht wieder frei (nur, was der Abgleich selbst gesperrt hat).
  RootAdmins der Webseite werden Synapse-Admin (nur über die OIDC-Zuordnung) – aber nur, wer selbst durchs 🔞-Tor käme (Verified 18+, nicht
  gesperrt/gebannt, bei Sperre „hart“ Recht darkroom.access, Zwei-Faktor eingerichtet; Besitzerin 2026-12-13, „A“), denn ein Synapse-Admin könnte
  sich per Admin-API in die 🔞-Räume setzen. Fällt das weg, entzieht der nächste Abgleich den Admin; entzogen wird nur, was der Abgleich vergeben hat.
- **Föderation:** Standard **aus** (`federation_domain_whitelist: []`, kein Federation-Listener, nginx 404). Mit `--foederation=an` über
  Port **443** (Delegation per `/.well-known/matrix/server`) – Port 8448 bleibt zu; mit `--erlaubt=…` nur diese Server. Schlüssel nie über matrix.org.
- **Jugendschutz / Not-Aus:** keine 18+-Räume; öffentliche Raumliste nur durch Admins. Not-Aus der Webseite → innerhalb einer Minute nginx 503
  für matrix. und chat. (`ghostnode-matrix-wache.timer`, eigene Sperre); beim Übergang in den Not-Aus startet die Wache coturn einmal neu →
  laufende Anrufe enden sofort (ohne Synapse kein ICE-Neustart, kein neuer Anruf); Nexus-Chat-Anrufe verbinden sich danach ggf. neu.
- **Firewall:** nichts Neues – nur 80/443 (Anrufe nutzen die TURN-Ports 3478, 5349/tcp und das Relais 49160–49400/udp, die der Teil „turn“ öffnet).
- **Backups:** Hook `backup.d/matrix.sh` im täglichen, verschlüsselten Server-Backup: `pg_dump`, `/var/lib/ghostnode-matrix/synapse`
  (Signaturschlüssel, homeserver.yaml, eigene Medien) und die Einstellungen. Ohne Signaturschlüssel ist der Server für andere ein neuer.
- **Update:** Synapse migriert die Datenbank beim Start; ein Zurück auf eine ältere Version geht nur mit dem Backup von vorher.
- **🛠 GhostChat-Admin (optional, Standard aus):** `ghostnode matrix admin an` legt Synapse Admin (fester Release + SHA-256,
  Apache-2.0) unter `https://chat.<domain>/admin/` ab. Vor `/admin/` und `/admin-api/` steht ein Tor (nginx `auth_request` →
  `tools/chatadmin-tor.php` im PHP-Pool der Webseite): nur RootAdmins (Superuser-Liste) und die Besitzerin, nur nach frischer
  Bestätigung (Passwort + 2FA bzw. Passkey, 5 Minuten), nie aus einer Anmeldung ohne zweiten Faktor; Sitzung höchstens 1 h, Not-Aus → 503.
  Die Oberfläche spricht nur mit `/admin-api/` – einer festen Liste erlaubter Admin-Aufrufe (PHP-Filter, dann `127.0.0.1:18130`);
  `/_synapse/admin` bleibt überall 404. Anmeldung dort mit „Mit GhostID anmelden“ und dem eigenen Matrix-Konto (Synapse-Admin nur
  über den Abgleich); das Konto muss zur GhostID-Anmeldung gehören. Admin-Rechte, neue Konten und das System-Konto `gnsystem` sind
  dort tabu. 🔞-Räume werden aus allen Listen gefiltert und als Ziel abgelehnt (nur die Besitzerin mit eigenem Darkroom-Zugang sieht
  sie); fehlt die Ausschluss-Liste, sind Raum-Funktionen gesperrt. Jeder Aufruf steht im Audit-Log (🔞-Raum-IDs maskiert).
  Link „🛠 GhostChat-Admin“ auf der GhostChat-Karte (Zentrale → Server). `ghostnode update` hält den Stand; `aus` entfernt alles.

### GhostChat: Verschlüsselung neuer Räume, Integrations-Manager (GhostExtensions)

```
ghostnode matrix update --verschluesselung=alle|privat   # bleibt gespeichert (matrix.conf, MX_E2E); Standard privat
ghostnode matrix erweiterungen ghostextensions|scalar|aus|status [--ja]   # Integrations-Manager, Standard ghostextensions
```

- **privat** (Standard): private Räume und Direktnachrichten Ende-zu-Ende-verschlüsselt (`encryption_enabled_by_default_for_room_type: invite`).
  **alle**: jeder NEUE Raum (`all`) – Brücken gehen dann nur in Räumen, die bewusst unverschlüsselt angelegt werden. Bestehende Räume bleiben,
  wie sie sind; in einem Raum lässt sich Verschlüsselung nie wieder abschalten.
- **GhostExtensions** (Standard, eigener Dienst – Plan: `docs/ghostextensions-plan.md`): Element bekommt `integrations_ui_url =
  https://<domain>/ghostext.php` und `integrations_rest_url = https://<domain>/_matrix/integrations/v1`; die Webseite meldet den Dienst zusätzlich
  in `/.well-known/matrix/client` (`m.integrations`). Anmeldung mit dem OpenID-Token von Element, geprüft **nur lokal** über
  `http://127.0.0.1:18130/_matrix/federation/v1/openid/userinfo` – dafür hat der Synapse-Listener ohne Föderation die Ressource `openid`
  (`names: [client, openid]`); nach außen bleibt `/_matrix/federation/*` ohne Föderation 404. Etappe 1: Widgets „GhostPad-Dokument“ und
  „GhostCloud-Ordner/Datei“ (nur eigene Dienste). Widgets setzt Element mit dem Zugang der Person – Synapse prüft die Raum-Rechte. Keine
  Erweiterungen in 🔞-Räumen; Not-Aus/Wartung der Webseite pausieren den Dienst. Die Einstellungen der Webseite (an/aus, Servername, lokale
  Adresse) schreibt `ghostnode matrix install|update` bzw. der Befehl selbst über `tools/matrix-oidc.php erweiterungen`.
- **scalar** („Scalar“ von Element/New Vector Ltd., UK; `scalar.vector.im` liegt bei Amazon Web Services in Frankfurt – US-Konzern, also
  CLOUD Act/FISA): nur mit Bestätigung (`EXTERN`) oder `--ja`; beim Öffnen gehen Konto-ID, Raum-ID und ein Scalar-Token dorthin, Widgets laden
  fremde Seiten. Not-Aus schaltet Scalar ab (GhostExtensions übernimmt). 🔞-Räume bekommen nie Widgets: dort darf nur das System-Konto Zustände
  setzen, und der 🔞-Abgleich löscht jede Minute alle Widget-Zustände. Element sperrt den Manager selbst aber nicht je Raum.
- **aus**: kein Manager, keine Widgets. Alter Befehl `ghostnode matrix integrationen an|aus` bleibt (an = scalar). Bestehende Server mit
  „integrationen an“ behalten Scalar; alle anderen bekommen beim nächsten Update GhostExtensions.
- **Widget-Regel im Synapse-Modul** `gn_raumrechte` (homeserver.yaml `widgets:`): bei GhostExtensions nimmt Synapse Widget-Zustände
  (`im.vector.modular.widgets`, `m.widget`) nur mit der Adresse `https://<domain>/ghostext.php?v=w&…` an, bei **aus** gar keine, bei **scalar**
  ohne Prüfung. Entfernen geht immer; gnsystem/Brücken und Server-Admins sind ausgenommen. So kann niemand per `/addwidget` fremde Seiten
  einbetten. Mit Widgets zeigt Element Moderatorinnen in Räumen mit mehr als 2 Personen einen Gruppenanruf-Knopf (Jitsi) – per config.json
  lässt er sich nicht ausblenden, ohne 1:1-Anrufe (`UIFeature.voip`) oder Widgets abzuschalten; Synapse lehnt das Jitsi-Widget mit einem
  deutschen Hinweis ab, es wird nie ein fremder Dienst benutzt. Umschalten startet Synapse neu, wenn sich die Regel ändert.

### GhostChat: GhostBot darf Räume anlegen (`ghostnode bot raeume`)

```
ghostnode bot raeume an|aus|status
```

- **an** (GhostChat läuft, Bot eingerichtet): Die Kennung des Bot-Kontos kommt aus `whoami` mit dem Token des Bots (`GN_BOT_MATRIX_TOKEN` in
  `ghostnode secrets`, `GN_BOT_MATRIX_HS` = `https://matrix.<domain>`; das Token steht nie in argv, Ausgabe oder Protokoll). Nur ein eigenes,
  lokales, aktives Konto **ohne** Server-Admin – nicht `gnsystem`, kein Brücken-Konto (für Admins prüft Synapse das Anlegen nicht).
- Das Konto bekommt im Modul `gn_raumrechte` die Gruppe `bots` (nicht „immer“): private, nicht föderierte Räume und Spaces mit
  `join_rules: invite` anlegen und dorthin einladen. `preset: public_chat` nur mit `visibility: private` und `join_rules: invite` in
  `initial_state` (sonst verschlüsselt der Server den Raum); Synapse erzeugt dann die öffentliche Vorgabe gar nicht erst. Jede andere Form wird
  abgelehnt. Kein Alias durch den Bot, kein Raumverzeichnis, keine Widgets, keine `additional_creators` (Menschen können einen
  Alias auf die Raum-ID legen – beitreten geht trotzdem nur mit Einladung); der Bot ändert nirgends `join_rules`, Verlauf oder
  Gastzugang in Richtung offen. Bot-Räume bleiben auch für Menschen geschlossen (ausgenommen `gnsystem`/Brücken/Server-Admins).
- **aus**: nur das Recht geht (anlegen; einladen wieder höchstens bis 2 Personen). Die Räume bleiben, Menschen mit Machtstufe nutzen sie weiter,
  sie bleiben geschlossen (`bots_frueher`).
- Gespeichert in `matrix.conf` (`MX_BOTR`, `MX_BOTR_ALT`); `ghostnode update` pflegt es und nimmt das Recht zurück, wenn das Token zu einem
  anderen Konto gehört, das Konto Admin ist oder der Bot keinen Zugang mehr hinterlegt hat (nie automatisch auf ein neues Konto). Lässt sich das Token nicht
  prüfen (z. B. abgelaufen oder Konto deaktiviert – dann kann es ohnehin nichts mehr), bleibt das Recht mit Warnung stehen. Synapse wird nur bei
  Änderung neu gestartet, beim Entziehen immer; kommt es nicht hoch, gilt wieder der alte Stand.
- Nicht zusammen mit `--verschluesselung=alle` (GhostBot verlässt verschlüsselte Räume) oder `MATRIX_ALLOWED_ROOMS` beim Bot (dann legt er nichts an).

### GhostChat: Standard-Space für alle Konten

```
ghostnode matrix standard [status|einrichten [--name=TEXT]|raum-dazu '!RAUM-ID'|raum-weg '!RAUM-ID'|aus]
```

- `einrichten` legt (einmalig, wiederholbar) den Space „GhostNode“ an (Name änderbar, ohne 18+-Hinweis; das Systemkonto ist Admin, Beitritt nur für
  Konten dieses Servers, nicht föderiert, nicht im Raumverzeichnis), trägt ihn in `homeserver.yaml` als `auto_join_rooms` ein
  (`autocreate_auto_join_rooms: false`) und holt **einmalig alle Bestandskonten** per Admin-Schnittstelle hinein (gedrosselt, Fehler je Konto
  gezählt, nie Abbruch; Brücken-Geister `discord_*`/`telegram_*`, Brücken-Bots, Systemkonto, gesperrte Konten bleiben draußen). Synapse wird nur
  neu gestartet, wenn sich `homeserver.yaml` ändert. Zustand (`MX_STD_ID`, `MX_STD_AUTO`) steht in `matrix.conf`; `ghostnode update` behält ihn.
- `raum-dazu` / `raum-weg`: Kind-Räume des Space (`m.space.child`). Erlaubt sind nur Konsolenräume aus `ghostnode matrix raum liste`; 🔞-Räume,
  Räume der Ausschlussliste und Spaces darin nie. Der Space selbst steht nie in der Ausschlussliste (sonst verweigert `einrichten`).
- `aus` leert `auto_join_rooms`; der Space und seine Mitglieder bleiben. `status` zeigt Space-ID, Name, Mitglieder, Kind-Räume, automatischen Beitritt.
- Not-Aus der Webseite: solange er an ist, legt `einrichten`/`raum-dazu` nichts an.

### GhostChat: Löschfristen (`ghostnode matrix aufbewahrung`)

| Was | Standard | Befehl |
|---|---|---|
| IP-Adressen und „zuletzt gesehen“ | 7 Tage | `ghostnode matrix aufbewahrung ips TAGE` (1–365) |
| Kopien von Medien fremder Server (ohne Abruf) | 90 Tage | `… fremdmedien TAGE\|aus` |
| Eigene Medien der Mitglieder (ohne Abruf, auch Profilbilder) | **aus** | `… medien TAGE\|aus` (7–3650) |
| Nachrichten aller Räume, auch Direktnachrichten | **aus** | `… nachrichten TAGE\|aus` (7–3650) |

`medien` und `nachrichten` müssen bestätigt werden (`LOESCHEN` oder `--ja`). Was dann gelöscht wird, ist **endgültig** weg, auch Vorhandenes.
Zustandsereignisse und die letzte Nachricht eines Raums bleiben (so arbeitet Synapse). Die Werte stehen in `matrix.conf` und bleiben bei `update`.

## GhostChat-Brücken – Discord und Telegram (🔗 optional, `ghostnode matrix bruecke`)

```
ghostnode matrix bruecke discord an            # Brücke einschalten (Dienst bruecke-discord, eigene Datenbank, Appservice)
ghostnode matrix bruecke discord zugang        # Bot-Token verdeckt eingeben (nie als Argument, nie über die Webseite)
ghostnode matrix bruecke discord verbinden '!RAUM-ID' KANAL-ID
ghostnode matrix bruecke discord trennen '!RAUM-ID'
ghostnode matrix bruecke telegram an|zugang|verbinden '!RAUM-ID' -100…|trennen …|aus
ghostnode matrix bruecke pruefen '!RAUM-ID'    # darf dieser Raum verbunden werden?
ghostnode matrix bruecke status | discord logs
```

- **Nur Relay:** mautrix-discord v0.7.7 und mautrix-telegram v0.2611.0 (offizielle Abbilder von dock.mau.dev, Tag + Digest). Bridge-Rechte: nur das
  System-Konto `gnsystem` ist Admin, alle Konten dieses Servers nur „relay“ – niemand meldet sich mit eigenem Discord-/Telegram-Konto oder Telefonnummer an.
  Matrix → Discord über einen Webhook je Kanal (Name vorn), Matrix → Telegram über den Bot.
- **Discord:** eigene Bot-Anwendung (nicht der GhostNode-Bot: der hätte sonst alle Server, DMs und sein Token läge in einer zweiten Datenbank),
  „Message Content Intent“ an, Rechte: Kanäle ansehen, Nachrichten lesen/senden, Webhooks verwalten, Dateien anhängen.
- **Telegram:** `api_id` + `api_hash` von https://my.telegram.org/apps (einmal mit einem Telegram-Konto der Besitzerin – nur für die App-Kennung, die Brücke
  läuft danach als Bot) und ein EIGENER Bot von @BotFather (nicht der des Social-Bots: die Brücke meldet den Bot bei der Bot-API ab). Den Bot in die
  Gruppe aufnehmen und dort einmal etwas schreiben, dann verbinden (Chat-ID `-100…`).
- **Je Raum, nie 🔞:** nur ausdrücklich verbundene, unverschlüsselte Räume dieses Servers; nie Räume der Ausschluss-Liste
  (`/var/lib/ghostnode/matrix-ausschluss.json`), mit `dev.ghostnode-labs.adult` oder im 🔞-Space; Prüfung beim Verbinden (auch auf der Webseite,
  `mx_bridge_allowed`) und jede Minute (Timer `ghostnode-matrix-bruecke`) – Verstoß → sofort getrennt (Brücken-Bot und Geister verlassen den Raum über den
  Appservice). Ausschluss-Liste nicht lesbar → Brücken angehalten. Verschlüsselte Räume nie (die Brücke müsste mitlesen).
- Beim Verbinden kommt das System-Konto in den Raum (`make_room_admin`), lädt den Brücken-Bot ein (Moderation 50) und schreibt einen Hinweis in den Raum
  (keine Ende-zu-Ende-Verschlüsselung, externer Anbieter; Discord: USA/CLOUD Act). Beim Trennen geht es wieder.
- **Not-Aus** der Webseite → Brücken gestoppt und aus dem Compose genommen. **Backup:** `backup.d/matrix-bruecken.sh` (pg_dump je Brücken-Datenbank).
  Gesperrte/gebannte Konten sind in Synapse „locked“ und können nichts senden – also wird von ihnen nichts weitergeleitet.
- Zentrale → Server → Karte „🔗 GhostChat-Brücken“: Stand für Admins; an/aus, verbinden, trennen nur RootAdmins/Besitzerin mit Passwort + 2FA.

## Darkroom – zweite Pixelfed-Instanz nur 18+ (🔞 optional, `ghostnode darkroom`)

```bash
ghostnode darkroom install [--domain=darkroom.<domain>] [--bild-mb=15] [--video-mb=50] [--registrierung=aus|pruefung|offen] [--sperre=hart|weich]
ghostnode darkroom update [--sperre=hart|weich] | backup | status | logs | remove [--daten-loeschen]
ghostnode darkroom sperre [hart|weich]                       # Sperre anzeigen bzw. umschalten (ohne Update)
```

**Vorher:** DNS-Eintrag `darkroom.<domain>  A/AAAA  <Server-IP>`, `ghostnode backup`, `ghostnode update` (Webseite mit `darkroom-gate.php`),
öffentlichen age-Schlüssel in `/etc/ghostnode/backup-recipients.txt` (ohne ihn sichert der Darkroom nichts – nie im Klartext).
**Danach:** nur die Besitzerin gibt einer Rolle das Recht **`darkroom.access`** (Zentrale → Rollen). Das Recht allein reicht nie:
zusätzlich immer **Verified 18+** mit eingeschaltetem NSFW-Schalter, Zwei-Faktor, kein Ein-Klick-Privat, kein Bann, kein Not-Aus.

**Sperre (`--sperre=hart|weich`, Standard hart):** gespeichert als Webseiten-Einstellung `darkroom_sperre` (die Webseite entscheidet am Tor).
- **hart** – wie bisher: Recht `darkroom.access` + Verified 18+ (eigener NSFW-Schalter) + Zwei-Faktor + aktiv, nicht gebannt, kein Not-Aus/Wartung.
- **weich** – **kein** Recht nötig, alles andere bleibt Pflicht. **Verified 18+ fällt nie weg**, auch nicht im weichen Modus.
- Gilt gleich für das Tor (Einlass + Neu-Prüfung alle 2 min), „Mit GhostID anmelden“ (App „darkroom“), den Darkroom-Link auf der Webseite
  und den Abgleich (Darkroom-Admin nur RootAdmins + Verified 18+; bei hart zusätzlich das Recht). Umschalten wirkt bei der nächsten Prüfung:
  hart → weich beendet keine Sitzung, weich → hart beendet Sitzungen ohne Recht bei der nächsten Anfrage.
- Umschalten auch in der Zentrale (Server → „🔞 Darkroom – Sperre“) – **nur die Besitzerin**, mit Passwort + 2FA, im Audit-Log. Auf **weich**
  (Schutz sinkt) zusätzlich nur mit **Geräte-Freigabe** auf ihrem eingetragenen Gerät (Admin-App, wie die manuelle 18+-Vergabe); ohne
  Freigabe-Gerät geht weich nur im Terminal. Auf **hart** sofort (offene weich-Anfragen verfallen). `remove` setzt die Sperre auf hart zurück.
- Registrierung „offen“ schaltet nur Pixelfeds ConfigCache (`config_cache` hat in v0.15.2 Vorrang vor der .env); `OPEN_REGISTRATION` in der
  .env des Darkrooms bleibt immer `false`.

**Eigene Registrierung (`--registrierung=aus|pruefung|offen`, Standard aus; pruefung/offen brauchen Mailversand über Mailcow oder Postfach):**
- `pruefung` – Antrag, die Moderation prüft. `offen` – jede Person, die durchs Tor kommt, kann ein eigenes Konto anlegen.
- `offen` gibt es nur bei **Sperre weich**: bei hart wirkt `offen` automatisch als `pruefung` (mit Hinweis; der gespeicherte Wunsch bleibt).
  Wechsel weich → hart mit gespeichertem `offen` → wirksam `pruefung` (die Wache übernimmt das binnen 1 min).
- Das Tor bleibt vor `/register` usw. unverändert – die Registrierung sieht nur, wer durchs Tor kommt. Bann oder Entzug von Verified 18+ auf der
  Webseite sperrt den Zugang über das Tor, nicht das Pixelfed-Konto selbst (das sperrt zusätzlich der Abgleich alle 10 min).

- **Tor vor allem:** nginx prüft **jede** Anfrage (Seiten, API, OAuth, `storage/`-Medien, Profilbilder, RSS, `.well-known`) per
  `auth_request` gegen `tools/darkroom-tor.php` im PHP-Pool der Webseite. Ohne Tor-Sitzung → `https://<domain>/darkroom-gate.php`
  (angemeldet + Sicherheitsstufe der Anmeldung + Zwei-Faktor + Verified 18+ + kein Not-Aus/Wartung, bei Sperre hart + Recht) → Einmal-Ticket (≤ 60 s, nur einmal, HMAC)
  → eigenes Cookie `__Host-gn-darkroom` (HttpOnly, Secure, SameSite=Lax). Tor-Sitzung: 15 min Leerlauf, höchstens 12 h; Not-Aus/Wartung bei
  jeder Anfrage, Recht/Verified 18+/Bann/Abmelden spätestens alle 2 min. Schlüssel nur in `/etc/ghostnode/darkroom-tor.env` (0640 root:Web-Benutzer).
- **Gleicher fester Pixelfed-Stand** wie `ghostnode pixelfed` (dieselben Funktionen, eigene Namen): Benutzer `darkroom`, Code
  `/var/www/darkroom`, Pool `[darkroom]`, Datenbank `darkroom`, eigener Valkey, Dienste `ghostnode-darkroom-*`. pixel.<domain> bleibt unberührt.
- **Immer aus:** Föderation (auch `--foederation` wird abgelehnt), öffentliche Zeitleisten/Hashtags/Einbettungen, Mail-Versand (außer für die eigene Registrierung);
  `X-Robots-Tag: noindex` auf jeder Antwort. Anmeldung in Pixelfed: „Mit GhostID anmelden“ (App „darkroom“, gleiche Tor-Prüfung).
- **Not-Aus:** Tor sofort zu (alle Tor-Sitzungen gelöscht); die Wache setzt binnen 1 min zusätzlich Wartung + nginx 503 + Pool aus.
- **Regeln:** feste Schutzsätze (nur Volljährige, nur mit Einverständnis) + Text der Besitzerin aus `/etc/ghostnode/darkroom-regeln.json`
  (JSON-Liste, root-eigen; bis dahin ein sichtbarer Platzhalter).

## Dienste in der Zentrale (🧩 Mastodon, Pixelfed, Darkroom – Block `gn-dienste`)
Zentrale → 🖥️ System → **🧩 Dienste** – nur für RootAdmin und die Besitzerin (nie normale Admins, nie Admin-App), jede Aufgabe mit frischem
Passwort + 2FA. Die Webseite legt den Auftrag `dienst` mit `DIENST BEFEHL [WERT …]` ab, der Root-Agent prüft ihn gegen seine eigene Liste
(Block `gn-dienste-agent`) und ruft `ghostnode mastodon|pixelfed|darkroom …` auf; das Root-Script prüft ein drittes Mal und gibt die Werte einzeln an
tootctl, `bin/rails runner` (nur `-e GN_*=`) bzw. PHP (nur Umgebung) – nie eine Shell, nie Passwörter.

| Im Terminal | Wirkung |
|---|---|
| `ghostnode mastodon\|pixelfed\|darkroom zahlen` | Konten, Anträge, gesperrte Konten, Warteschlange (Sidekiq bzw. Horizon-Queues) |
| `… benutzer suche TEXT` · `… benutzer antraege` | höchstens 20 Treffer · offene Anträge (ohne E-Mail-Adressen) |
| `… benutzer rolle NAME admin\|moderator\|keine` | Moderator nur Mastodon; Owner und das Pixelfed-Notfall-Konto nie; Rollen des Webseiten-Abgleichs (RootAdmin → Admin, Rollen Moderator/Admin/Owner) werden nicht entzogen (Hinweis) |
| `… benutzer sperren\|entsperren\|bestaetigen\|freigeben NAME` | Konten mit Rolle werden nicht gesperrt; vom Bann-/Zugangs-Abgleich gesperrte Konten nie entsperrt |
| `ghostnode mastodon\|pixelfed domain liste\|sperren D\|freigeben D` | eigene Domains nie, IFTAS-Domains nie freigeben; im Darkroom gar nicht |
| `… pflege cache` · `… pflege medien [TAGE]` | Mastodon: `tootctl cache clear` / `tootctl media remove --days 7–90`; Pixelfed: `config:cache`, Instanz-Akteur + `/i/actor` (Föderation an) / `media:gc` |
| `ghostnode mastodon admin-abgleich` · `ghostnode pixelfed\|darkroom sync` | Rollen- und RootAdmin-Admin-Abgleich mit der Webseite |
| `ghostnode pixelfed\|darkroom einstellen …` | `--registrierung=`, `--foederation=` (nur Pixelfed), `--bild-mb=`, `--video-mb=`, `--bio=1–2000`, `--name=1–100`, `--bildtext=1–5000`, `--album=1–20`, `--import=an\|aus` (Instagram) – gespeichert in der Konfiguration, `update` behält sie |
| `ghostnode mastodon einstellen --registrierung=aus\|pruefung\|offen` | Zeichengrenzen sind in Mastodon fest eingebaut (eigener Fork) |

Nur RootAdmins (auch mit Server-Code nie andere): Rollen, entsperren, E-Mail bestätigen, Anträge freigeben, Domains freigeben, Registrierung
prüfen/offen, Föderation an, Instagram-Import an; mit eingetragenen Freigabe-Geräten zusätzlich Bestätigung auf dem Gerät. 🔞 Darkroom: Admin nur für
ein Konto, das über GhostID verknüpft ist und laut Webseite gerade durchs Tor darf (`tools/darkroom-oidc.php liste`, Verified 18+) – ohne lesbare
Liste keine Rolle; die handelnde Person muss selbst durchs Tor dürfen (Webseite), Registrierung nur die Besitzerin, Sperre hart/weich nur in der Karte
„🔞 Darkroom – Sperre“; bei Not-Aus nur lesen, sperren, Zwischenspeicher. Bei Not-Aus der Webseite nimmt die Zentrale keine Schutz senkenden Aufgaben an.
Darkroom-Kontonamen erscheinen nie im Audit-/Freigabe-Protokoll (`[Konto]`), und Darkroom-Aufgaben in der Freigabe-Liste/Admin-App sieht und bestätigt nur,
wer selbst gerade durchs Tor dürfte. Eigene Domains (Haupt-, Zweit-Domain, Dienst-Host) werden nie gesperrt.

**👑 Besitzerin > RootAdmin:** Der Root-Agent kennt nur, was root festlegt. Darum einmal als root: `ghostnode rootadmin besitzerin NAME`
(Webseiten-Benutzername der Besitzerin, `/etc/ghostnode/besitzerin`, 0644 root, genau ein Name; anzeigen: `ghostnode rootadmin besitzerin`, entfernen:
`… besitzerin --entfernen`). Danach gilt sie für den Agent wie ein RootAdmin (auch ohne RootAdmin-Liste; Freigabe-Geräte gelten genauso), für die Webseite
nur, wenn das Konto mit diesem Namen wirklich die Besitzerin ist. Die Zentrale kann diese Datei nie schreiben. Dienste-Aufträge nimmt der Agent nur von
RootAdmins/der eingetragenen Besitzerin an – nie mit Server-Code oder der Freigabe eines normalen Admins.

**👑 SuperAdmin im Terminal:** `ghostnode superadmin [list|add @name|-d @name]` (Alias `superadmins`) vergibt bzw. entzieht die Rolle
„SuperAdmin“ der Webseite ohne 2FA (in der Zentrale: nur die Besitzerin, immer Passwort + echte 2FA, GhostVPN zählt dort nicht). Läuft als
Web-Benutzer über `tools/superadmin.php` (nur CLI, `tools/` per `.htaccess` gesperrt) mit der vorhandenen Rollen-Logik im Namen der Besitzerin:
die Besitzerin bekommt die Rolle nie (sie steht darüber), „mindestens ein aktiver Administrator“ bleibt, Audit „Rolle vergeben/entzogen … · über
Terminal (root)“ plus Syslog (`logger -t ghostnode`). Namen wie bei `ghostnode rootadmin` (nie mit `-` oder `.` am Anfang).

## GhostNode-Look für Mastodon und Gameserver-Panel

Beide bekommen bei `install`/`update` automatisch das Aussehen der Webseite (Werte aus `assets/css/tokens.css`): dunkler Hintergrund, Cyan als Hauptfarbe, Gold als Zweitfarbe, Rot für Gefahr/Löschen, Muted-Text `#8696ab`, System-Schriften, sichtbarer Fokus, Rücksicht auf „weniger Bewegung/Transparenz“. Alle Text/Hintergrund-Paare haben ≥ 4.5:1 (geprüft in `tools/tests/theme_contrast.py`). Nichts wird von fremden Servern geladen.

```bash
ghostnode mastodon theme [an|aus]   # Zustand MSTDN_THEME in /etc/ghostnode/mastodon.conf (Standard: an)
ghostnode mastodon maskottchen [fuchs|geist|aus]   # eigenes Maskottchen (server/themes/mastodon-maskottchen*.png); bei update nur, wenn noch keins gesetzt ist
ghostnode pelican theme [an|aus]    # Zustand PEL_THEME in /etc/ghostnode/pelican.conf (Standard: an)
```

- **Mastodon:** `server/themes/mastodon-ghostnode.css` setzt nur Mastodons CSS-Variablen (Farben, Radien, Schriften, kleinste Schrift 12px) für Dunkel, Hell und „mehr Kontrast“. Das Script schreibt es als markierten Abschnitt (`/* >>> ghostnode-theme */ … /* <<< ghostnode-theme */`) in die Einstellung „Eigenes CSS“ (Admin → Server-Einstellungen → Darstellung) – über `bin/rails runner` im Container, das CSS über stdin. Eigenes CSS außerhalb des Abschnitts bleibt; `aus` entfernt nur den Abschnitt. Ein Server-weites „dunkel als Standard“ gibt es in Mastodon 4.7 nicht (Farbschema stellt jedes Konto selbst ein); Hell bekommt deshalb die helle GhostNode-Variante.
- **Gameserver-Panel:** eigenes Theme-Plugin `server/themes/pelican-ghostnode-theme` → `/var/www/pelican/plugins/ghostnode-theme` (Farbpaletten für Filament, Schriften, Fokus; Vorgabe dunkel). Es fasst die Datenbank nie an und braucht keinen Build. Das Script aktiviert es über die `plugin.json` (`meta.status`) statt `p:plugin:install` (das würde für Themes `yarn build` verlangen) und setzt `FILAMENT_DEFAULT_THEME=ghostnode-theme` in der Panel-`.env` – nur, wenn dort kein anderes Thema gewählt ist. Jede Person kann im Benutzermenü ein anderes Thema oder Hell/Dunkel wählen. Startet das Panel mit dem Plugin nicht, nimmt das Script es sofort wieder heraus (Warnung, Panel läuft im eigenen Aussehen).
- **Ausschalten:** `ghostnode mastodon theme aus` bzw. `ghostnode pelican theme aus` – bleibt bei späteren Updates aus.

## Gameserver-Panel: Grenzen je Rolle und Sperren ohne Panel-Recht (Webseite 9.6)

Mit dem Panel-Plugin **„User Creatable Servers“** (Boy132, offizielle Sammlung github.com/pelican-dev/plugins) legen Personen ihre Server selbst an – innerhalb einer Grenze je Person (Summe über ihre Server). Die Grenzen kommen automatisch aus den Rollen der Webseite:

| Rolle auf der Webseite | Server | CPU | RAM | Platte |
|---|---|---|---|---|
| RootAdmin (`/etc/ghostnode/superusers`) oder Rolle „GhostNode Admin“ | unbegrenzt | unbegrenzt | unbegrenzt | unbegrenzt |
| „Redakteure“ / „Redakteur“ | 5 | 600 % | 16 GB | 120 GB |
| „Supporter“ | 2 | 300 % | 8 GB | 50 GB |
| „Mitglied“ und alle anderen mit `panel.access` | 1 | 200 % | 4 GB | 20 GB |

```bash
ghostnode pelican grenzen [status]   # letzter Abgleich, gesperrte Server, Fehler, letzte Protokoll-Zeilen
ghostnode pelican grenzen sync       # jetzt voll abgleichen (läuft auch bei „ghostnode update“ und jede Minute über den Agent)
```

- **Einstellen:** Webseite → Admin → 🖥 Server → „🎮 Panel-Grenzen je Rolle“ (nur RootAdmins; Einstellung `pel_limits`, geprüft, Protokoll-Eintrag). Rollen-Namen je Stufe sind frei wählbar, bei mehreren passenden Stufen gilt die höchste, 0 = unbegrenzt. Panel-Konten, die dort als **„manuell“** markiert sind, fasst der Abgleich nie an (weder Grenzen noch Sperren).
- **Verknüpfung:** wie beim RootAdmin-Abgleich über „Mit GhostID anmelden“ – Panel-Spalte `users.oauth` → `ghostnode` = Konto-Nummer der Webseite (OIDC-„sub“). Konten ohne diese Verknüpfung (z. B. das lokale `admin`) bleiben unberührt.
- **Grenzen:** Tabelle `user_resource_limits` des Plugins (`cpu` %, `memory`/`disk` MiB, `server_limit`; 0/leer = unbegrenzt). Die Server-Anzahl prüft das Plugin selbst beim Anlegen; hat jemand schon mehr Server als erlaubt (z. B. nach einer Herabstufung), wird **nichts gelöscht** – nur gemeldet (Karte, Protokoll). Ist das Plugin nicht installiert, laufen nur die Sperren.
- **Sperren:** Verliert eine Person `panel.access` (oder wird ihr Konto deaktiviert/läuft ab), sperrt der Abgleich alle ihre Server über Pelicans eigenen `SuspensionService` (setzt den Status und meldet ihn an Wings). Bekommt sie das Recht zurück, werden **nur die Server freigegeben, die der Abgleich selbst gesperrt hat** (Liste in `/etc/ghostnode/pellimits-state.json`, 0600). Panel-Root-Admins werden nie gesperrt (Hinweis in der Karte). Meldet die Webseite niemanden mit Panel-Recht, sperrt der Abgleich niemanden (Sicherheitsstopp).
- **Ablauf:** Der Agent startet jede Minute `ghostnode pelican grenzen auto`; das holt den Soll-Stand von der Webseite (`tools/pel-limits.php export`, RootAdmin-Liste über stdin) und startet das Panel nur, wenn sich der Soll-Stand geändert hat (Hash) oder der letzte volle Abgleich älter als 15 Minuten ist. Der Soll-Stand geht als JSON über stdin ins Panel, nie in den Code oder auf die Kommandozeile.
- **Protokolle:** Root `/var/log/ghostnode-pellimits.log`; Änderungen (gesperrt, freigegeben, Grenzen übernommen, neu zu viele Server) zusätzlich im Protokoll der Webseite (von `ghostnode-root`). Anzeige für die Karte: `/var/lib/ghostnode/pellimits.json` (0640 root:Web-Benutzer).
- **Lizenz des Plugins:** „User Creatable Servers“ steht unter **GPL-3.0** (Datei `LICENSE` im Plugin-Ordner). Wir liefern es nicht mit und haben keinen Code daraus übernommen – das Script liest und schreibt nur die Tabelle des Plugins im laufenden Panel. Installiert wird es im Panel selbst (Admin → Plugins); es ist ein getrenntes Programm unter seiner eigenen Lizenz.

## Gameserver-Panel: Unterbenutzer aus vorhandenen Konten wählen (Plugin „GhostNode Subuser Picker“)

Eigenes Panel-Plugin `server/pelican-plugins/ghostnode-subusers` → `/var/www/pelican/plugins/ghostnode-subusers`. Auf der Seite **Server → Benutzer** gibt es neben Pelicans „Benutzer einladen“ (per E-Mail) den Knopf **„Vorhandenes Konto hinzufügen“**: durchsuchbare Auswahl nach Benutzername, darunter dieselben Rechte-Häkchen wie in Pelicans eigenem Dialog.

```bash
ghostnode pelican subuser-picker [an|aus]   # Zustand PEL_SUBPICK in /etc/ghostnode/pelican.conf (Standard: an)
```

- **Wer:** nur, wer auf genau diesem Server Unterbenutzer anlegen darf – Pelicans eigene Prüfung `user.create` (Besitzer, Unterbenutzer mit dem Recht, Root-Admin); beim Absenden wird erneut geprüft.
- **Suche:** ab 2 Zeichen, entprellt, höchstens 20 Treffer, nur im Benutzernamen; ohne Besitzer und ohne Konten, die schon Unterbenutzer sind (gesperrte Konten fehlen, falls das Panel so eine Spalte hat – Pelican v1.0.0-rc.4 hat keine). **E-Mail-Adressen werden nie angezeigt oder an den Browser geschickt**; ein Benutzername, der wie eine E-Mail-Adresse aussieht, wird gekürzt (`max@…`). Nur Eloquent, kein rohes SQL; Beschriftungen escaped Filament.
- **Anlegen:** über Pelicans eigenen `SubuserCreationService` (Prüfungen, Rechte-Filter, Ereignis `SubUserAdded` → Wings) und dasselbe Aktivitäts-Ereignis `server:subuser.create` wie Pelicans Dialog. Hinweis: Pelicans eigene Benutzer-Tabelle und das Aktivitätsprotokoll zeigen die E-Mail-Adresse eines Unterbenutzers weiterhin (Panel-Verhalten, nicht von diesem Plugin).
- **Einspielen:** bei `ghostnode pelican install|update` (und damit bei `ghostnode update`) wie der GhostNode-Look ohne `p:plugin:install` – keine Composer-Pakete, keine Migration, keine Datenbank-Tabelle; aktiviert über `meta.status` in der `plugin.json` (vorhandene Meta-Werte wie `load_order` bleiben). `plugins/` bleibt bei Panel-Updates erhalten. Startet das Panel mit dem Plugin nicht, nimmt das Script es sofort wieder heraus (Warnung; Pelicans eigener Dialog bleibt). Lädt das Panel den ServiceProvider nicht, meldet das Script das ebenfalls.
- **Erweiterungspunkt:** `ListSubusers::registerCustomHeaderActions()` (Trait `CanCustomizeHeaderActions` von Pelican v1.0.0-rc.4); fehlt er in einer anderen Panel-Fassung, tut das Plugin nichts.
- **Sprachen:** Deutsch und Englisch (`lang/de`, `lang/en`, Namensraum `ghostnode-subusers::`).
- **Tests:** `php tools/tests/pelsubusers_test.php` (Such-/Abfrage-Logik gegen einen Platzhalter-Builder), `bash tools/tests/pelsub_root_test.sh` (Block „gn-pelsub“, läuft in `server_root_test.sh` mit).

## Profilbilder: GhostNode ist die einzige Quelle (Webseite 9.6)

Jedes Konto hat auf der Webseite **ein** Profilbild (Mein Bereich → 🖼 Profilbild: eigenes Bild mit Zuschnitt, Fursona aus dem Furry Hub, Discord-, VRChat-Bild oder der „Geistling“ in der Rollenfarbe). Gespeichert neu kodiert unter `data/uploads/avatars/` (512/128/64 px, WebP + PNG, ohne Metadaten), ausgeliefert nur über `avatar.php` mit signiertem Link (Version im Link, ein Jahr zwischenspeicherbar). OIDC gibt es als Claim `picture` weiter (Scope `profile`).

```bash
ghostnode avatare [status|sync]   # sonst automatisch: bei ghostnode update und jede Minute über den Agent (nur bei Änderung)
```

- **Mastodon:** für Konten mit GhostID-Anmeldung (Identity `openid_connect`, uid = Konto-Nummer) setzt der Abgleich das Bild über Mastodons eigenen `UpdateAccountService` (+ Update an die Follower). Bild über stdin in den Container, nie über die Befehlszeile. **Ein in Mastodon selbst hochgeladenes Bild wird beim nächsten vollen Abgleich (spätestens nach 10 Minuten) wieder durch das GhostNode-Bild ersetzt** (Fingerabdruck Dateiname|Zeit in `/etc/ghostnode/avatar-sync.json`, 0600). Höchstens 40 Bilder je Lauf, der Rest im nächsten.
- **Gameserver-Panel:** eigenes Plugin `server/pelican-plugins/ghostnode-avatars` (Avatar-Anbieter „GhostNode“ über Pelicans `AvatarService`, gelesen in v1.0.0-rc.4: `app/Extensions/Avatar/`). Das Script setzt in der Panel-`.env` `FILAMENT_AVATAR_PROVIDER=ghostnode` und `FILAMENT_UPLOADABLE_AVATARS=false` (im Panel hochgeladene Bilder gelten nicht; eine Umstellung in den Panel-Einstellungen wird beim nächsten Abgleich zurückgesetzt). Die signierten Bild-Adressen stehen in `storage/app/ghostnode-avatars.json` (nur bei Änderung neu geschrieben) – das Panel fragt die Webseite nie selbst. Nicht verknüpfte Panel-Konten behalten Pelicans Standard (Initialen). Eingespielt wie die anderen eigenen Plugins (ohne `p:plugin:install`, Rücknahme, wenn das Panel nicht startet).
- **Roundcube:** nicht abgeglichen – Roundcube hat kein Konto-Bild (nur Kontaktfotos im Adressbuch).
- **Moderation:** Bilder sind öffentlich, nie 18+. Melden auf der Profilseite, Entfernen in Admin → 🖼 Profilbilder (Recht `avatars.moderate`), höchstens 5 Wechsel in 24 Stunden, alles im Protokoll.
- **Tests:** `php tools/tests/avatar_test.php` (SQLite + MySQL), `bash tools/tests/avatar_root_test.sh` (läuft in `server_root_test.sh` mit).

## Zweiter Knoten (nur Wings) (🎮 `ghostnode install --rolle=wings`)

Ein zweiter Server nur für Spielserver: **Docker + Wings** (Pelican Wings v1.0.0, dieselbe Version und SHA-256 wie auf Node 1 – die Pins stehen nur in `server/module/30-pelican.sh`), ufw mit Docker-Kette, Let's-Encrypt-Zertifikat für den eigenen Namen, tägliches Backup der Konfiguration.
Das Panel (Pelican 1.0.0) bleibt auf Node 1 (`panel.<domain>`). Der Knoten hat **keine** Webseite, Datenbank, Mail, Hilfsdienste (nginx, PHP, Bot …) und **kein** `/etc/ghostnode/setup.conf`: die Datei `/etc/ghostnode/wings.conf` macht ihn zum Wings-Knoten. Läuft auf **Debian 12 und Ubuntu 22.04/24.04**.

```bash
ghostnode install --rolle=wings --fqdn=node2.<domain> [--panel=https://panel.<domain>] [--ports=25565-25600,27015-27030] [--email=ADRESSE]
ghostnode wings status | update | config [--datei=PFAD] | tls [--email=…] | firewall [--ports=…] | backup | check | start | stop | restart | logs | remove
```

### Schritt für Schritt

1. **DNS:** A-Eintrag (und AAAA, falls IPv6) `node2.<domain>` → öffentliche IP des Knotens (kein Proxy/CDN davor). Ohne passenden Eintrag richtet das Script alles ein, holt aber kein Zertifikat – später `ghostnode wings tls`.
2. **Einrichten** (als root auf Node 2; ein Tipp pro Zeile, die Fragen kommen am Terminal):
   ```bash
   curl -fsSL https://raw.githubusercontent.com/ghostnode-labs/ghostenode/main/server/install.sh | bash -s -- install --rolle=wings --fqdn=node2.<domain> --email=<adresse>
   ```
   `--panel=` entfällt, wenn das Panel unter `https://panel.<domain>` (gleiche Domain wie der Knoten, ohne `node2.`) läuft. Dieselbe Zeile ohne Argumente später führt ein **Update** aus (nie ein neues `install`).
   Das Script prüft zuerst alle Eingaben (nichts wird verändert, solange etwas nicht stimmt) und richtet dann der Reihe nach ein: Grundpakete + Sicherheitsupdates + Zeit-Sync → Docker + Wings → Firewall → Zertifikat → Backup.
3. **Knoten im Panel anlegen** (Panel auf Node 1 → Admin → Knoten → Neu):

   | Feld | Wert |
   |---|---|
   | FQDN | `node2.<domain>` (muss genau so lauten – die Konfiguration verweist auf `/etc/letsencrypt/live/node2.<domain>/`) |
   | Kommuniziert über SSL | **an** (HTTPS) · Hinter Proxy: aus |
   | Daemon-Port / SFTP-Port | 8080 / 2022 |
   | Speicher (RAM) | **45056 MiB**, Überbuchung **0 %** |
   | Platte | **81920 MiB**, Überbuchung **0 %** |
   | CPU | **1100 %** (11 von 12 Kernen), Überbuchung **0 %** |
   | Upload-Größe | 100 MiB (Standard) |

   (48 GB RAM − 45056 MiB lassen ~4 GiB für System + Docker; von den 100 GB bleiben ~15–20 GB für System, Docker-Abbilder und die lokalen Spielserver-Backups.)
4. **Zuweisungen** (Panel → Knoten → Zuweisungen): die IP des Knotens mit den Spiel-Ports anlegen (Standard: 25565–25600 und 27015–27030; die Firewall erlaubt genau diese Bereiche, tcp + udp).
5. **Konfiguration einfügen:** Panel → Knoten → **Konfiguration** → Text kopieren, auf Node 2:
   ```bash
   ghostnode wings config            # einfügen, Enter, Strg+D – die Eingabe ist unsichtbar
   ghostnode wings config < config.yml          # oder von stdin
   ghostnode wings config --datei=/root/config.yml   # oder aus einer Datei (danach löschen: shred -u /root/config.yml)
   ```
   Der Inhalt geht **nie** über die Befehlszeile. Geprüft werden: gültiges Block-YAML, `uuid`, `token_id`, `token`, **`remote` = die erwartete Panel-URL** (`ghostnode wings status` zeigt sie), `api.ssl.enabled: true`, Zertifikatspfade des Knotens, Ports. Erst dann wird `/etc/pelican/config.yml` geschrieben (0600 root, die alte als `config.yml.alt-<Zeit>` gesichert) und Wings (neu) gestartet. Bei einem Fehler bleibt alles, wie es war; Meldungen nennen nur Feldnamen/Zeilennummern, nie den Token.
   Der **Auto-Deploy-Befehl** des Panels (`wings configure --token …`) wird bewusst nicht durchgereicht: der Token stünde in der Argumentliste (sichtbar in `ps` und der Shell-Chronik).
6. **Prüfen:** `ghostnode check` (auf Node 2) und im Panel muss der Knoten grün („Herzschlag“) sein; dann Server auf dem Knoten anlegen.

### Was das Script tut (und nie tut)

| Bereich | Verhalten |
|---|---|
| Grundsystem | Pakete: `ca-certificates curl gnupg iptables iproute2 ufw unattended-upgrades python3 cron logrotate openssl age`; **nur Sicherheitsupdates** (`/etc/apt/apt.conf.d/52ghostnode-wings-upgrades`: `#clear` für Allowed-Origins **und** Origins-Pattern der Distribution, dann nur `-security`-Muster als `Origins-Pattern` – Allowed-Origins-Einträge ohne „:“ würden unattended-upgrade abbrechen lassen; kein automatischer Neustart; Docker kommt aus eigener Quelle und wird so nie automatisch aktualisiert); Zeit-Sync: `systemd-timesyncd`, aber **nur**, wenn kein chrony/ntp/ntpsec da ist; Swap nur **geprüft** (Warnung mit Befehl, nichts wird angelegt) |
| SSH | **nur prüfen und warnen** (Passwort-Anmeldung, root-Anmeldung per Passwort); `sshd` wird nie geändert, nie neu gestartet. Sicher umstellen: `ghostnode sshkey add …`, dann `ghostnode sshkey lock` |
| Docker | Docker CE aus dem offiziellen Repo (`download.docker.com`, Debian: `bookworm`, Ubuntu: Codename), Schlüssel nur mit festem Fingerabdruck, Hauptversion 29 festgenagelt; `default-address-pools` 172.24.0.0/14 (je /24, eigene Konstante `WNG_DOCKER_POOL`); ist Docker schon da, wird nichts neu gestartet und kein Container angefasst (der Bereich gilt ab dem nächsten Docker-Neustart); eine eigene Einstellung in `daemon.json` bleibt |
| Wings | `/usr/local/bin/pelican-wings` + Dienst `pelican-wings` (Start erst mit Konfiguration **und** Zertifikat – sonst Absturzschleife), Ordner `/etc/pelican`, `/var/lib/pelican`; falsche SHA-256 → Abbruch, nichts eingebaut |
| Firewall | eingehend **nur**: SSH (alle erkannten Ports: `sshd -T`, lauschende sshd, `ssh.socket`, **und der Port der laufenden Sitzung**), Wings-API 8080 und SFTP 2022 (für alle Quellen offen – auch Browser sprechen direkt mit dem Knoten), Spiel-Ports (`--ports=`, Standard `25565-25600,27015-27030`, tcp + udp als manuelle Regeln in `/etc/ghostnode/firewall.rules` → ufw **und** Docker-Kette `GN-FW`, wie `ghostnode firewall`). Port 80 nur während der Zertifikat-Ausstellung/-Verlängerung. **Reihenfolge:** erst alle SSH-Regeln, dann Prüfung, dass sie wirklich in ufw stehen (sonst Abbruch ohne Änderung), dann „eingehend sperren“ + Einschalten. Vorhandene Regeln bleiben; ufw wird nie zurückgesetzt; `DOCKER-USER` wird wie auf Node 1 (`ghostnode-docker-fw`) aufgebaut |
| Zertifikat | `certbot certonly --standalone` für genau `node2.<domain>` (Name = FQDN, wie Wings es erwartet); Verlängerung über `certbot.timer`; Hooks in `/etc/letsencrypt/renewal-hooks/{pre,post,deploy}/ghostnode-wings.sh`: pre öffnet Port 80 (nur die eigene ufw-Regel, Merker `/var/lib/ghostnode/wings-acme.opened`), post schließt ihn, deploy startet Wings neu (Spielserver laufen weiter) |
| Backup | täglich 03:17 (`ghostnode backup einstellen --tage=N --zeit=HH:MM`), 14 Tage, `/var/backups/ghostnode`: `/etc/ghostnode` und `/etc/pelican` (mit dem Wings-Token), **verschlüsselt** mit dem Backup-Schlüssel der Besitzerin (age). Die **Spielserver-Daten** (`/var/lib/pelican/volumes`) und die **Spielserver-Backups** gehören nicht dazu |
| Spielserver-Backups | macht Wings lokal nach `/var/lib/pelican/backups` (Panel → Server → Backups; pro Server eine Grenze setzen, sonst läuft die 100-GB-Platte voll – `ghostnode check` warnt ab < 10 % bzw. < 10 GiB frei, Fehler ab < 2 GiB) |

### Befehle auf dem Wings-Knoten

`install --rolle=wings`, `update`, `check`, `wings …`, `backup [einstellen|pruefen]`, `firewall …` (weitere Spiele: `ghostnode firewall auf 7777 udp Palworld` – bleibt; die Standard-Ports ändert nur `wings firewall --ports=…`, `firewall zu` gilt bis zum nächsten `update`), `sshkey …`, `crons`, `dns …` (Sekundär), `cli`, `help`. Alles andere (Webseite, Panel, Mail, Mastodon, `speicher` …) lehnt das Script mit Hinweis ab – damit nie versehentlich ein zweites „alles“ eingerichtet wird (`ghostnode install` ohne `--rolle=wings` bricht ab, `install.sh` ohne Argumente macht auf einem Wings-Knoten ein `update`). Die Rolle lehnt der Server mit `setup.conf` (Node 1), mit Panel oder mit Pterodactyl ab.

- `ghostnode update` (Node 2): Script aktualisieren (wie sonst: signiert bzw. von Hand), vor einem Wings-Versionswechsel ein Backup, dann Wings/Docker-Bereich/Firewall/Hooks/Backup auf den festen Stand, danach `check`. **Reihenfolge bei neuer Pelican-Version:** zuerst Node 1 (Panel + Wings), dann Node 2.
- `ghostnode wings stop|start|restart`: nur der Wings-Dienst. **Spielserver-Container laufen weiter**, aber das Panel erreicht sie dann nicht (kein Konsole/SFTP/Dateien). Für Wartung die Spielserver vorher im Panel stoppen.
- `ghostnode wings remove [--yes]`: Wings-Dienst, -Programm, Hooks und die Spiel-Port-Regeln weg (mit Backup vorher); `/etc/pelican`, `/var/lib/pelican` (Spielserver!), Docker, Zertifikat und die ufw-Regeln für SSH/Wings bleiben.
- `ghostnode check` prüft: Wings läuft + API lauscht, Panel erreichbar, Zertifikat (Warnung < 14 Tage, Fehler abgelaufen), Verlängerungs-Hooks, ufw aktiv + „eingehend gesperrt“ + jeder SSH-Port + Wings-Ports, Port 80 nicht dauerhaft offen, Docker läuft + Adressbereich gesetzt + `DOCKER-USER → GN-FW`, freier Platz, Swap, SSH-Einstellungen, Zeit-Sync, Sicherheitsupdates, „Neustart nötig“, Backup.

### DNS-Sekundär (ns2) auf dem Wings-Knoten

Der Knoten kann zusätzlich der Sekundär-Nameserver ns2 sein (`ghostnode dns sekundaer einrichten --datei=KOPPLUNG`, Knot – siehe „Eigene Nameserver“ → „Auf dem zweiten Server (ns2)“; `ghostnode dns …` ist auf dem Wings-Knoten erlaubt). Die Wings-Rolle arbeitet damit zusammen:
- **Firewall:** die 53/udp+53/tcp-Freigabe von `dns sekundaer` bleibt immer (die Wings-Firewall entfernt nur eigene `gn-fw:`-Regeln) und wird bei jedem `wings firewall`/`update` vor dem Einschalten mitgesetzt, wenn Knot eingerichtet ist; `--ports=` darf 53 nicht überlappen.
- **update/check:** `ghostnode update` pflegt einen eingerichteten DNS-Sekundär mit (`dns_update`: knot.conf, Backup-Hook); `ghostnode check` meldet „Knot läuft“ und „53 in ufw offen“ (sonst Fehler).
- **Rolle:** `update` richtet auf einem Wings-Knoten nie die Webseite, Datenbank oder ein Panel nach – die gespeicherte Rolle (`wings.conf`, kein `setup.conf`) bleibt.

### Not-Aus / Wartung

Auf Node 1 gibt es **keine** Wache, die Wings anhält (die Not-Aus-Wachen betreffen Pixelfed/FediFetcher/GhostSocial API; das Panel hat nur `ghostnode pelican wartung` für sich selbst). Der Not-Aus der Webseite betrifft 18+-Inhalte, nicht die Spielserver – Node 2 braucht deshalb keine eigene Wache (und hat auch keine Webseite, die ihn auslösen könnte). Wartung: Spielserver im Panel stoppen, dann `ghostnode wings stop`.

### Zusatzspeicher (Storage Box) – **unsicher, nicht freigeschaltet**

Der Bereich `pelican-backups` des Zusatzspeichers (`ghostnode speicher`) gilt für Node 1 (Wings-Backups von dort). Auf Node 2 ist `ghostnode speicher` bewusst **nicht** freigeschaltet: Das Modul setzt `setup.conf`, den Wächter (`ghostnode-watchdog` hängt abgefallene Mounts neu ein) und den Server-Agent voraus, die es auf dem Wings-Knoten nicht gibt – ein stiller Ausfall des Mounts ließe Wings in den leeren Ordner schreiben. Spielserver-Backups bleiben deshalb lokal (siehe oben). Wer sie auslagern will: im Panel pro Knoten ein S3-Backup-Ziel (Pelican) nutzen – die Hetzner Storage Box spricht kein S3 – oder die Freischaltung als eigene Aufgabe prüfen lassen.

### Tests

`bash tools/tests/wings_root_test.sh` (läuft mit `server_root_test.sh`): Eingaben (FQDN, Panel-URL, Ports), SSH-Ports, YAML-Prüfung (falsche Panel-URL, kaputte YAML, Token nie in der Ausgabe), Konfiguration schreiben/ablehnen, Hooks, Firewall-Reihenfolge samt Aussperr-Schutz, **ganzer Ablauf auf Debian 12 und Ubuntu** in einem Mount-Namespace mit Attrappen (kein echtes apt/systemd/ufw/certbot/Netz), falsche SHA-256 → nichts eingebaut, falscher Docker-Schlüssel → Abbruch.
Nicht getestet (nur auf einem echten Server prüfbar): echtes Let's Encrypt, echtes `ufw`/Docker-`iptables`-Verhalten, Wings gegen ein echtes Panel, Debian 12 mit echtem `apt`.

## Medien „In meinen Speicher“ (Storage Box)

Auf der Seite **Medien** (nur im Konto der Besitzerin) legt „In meinen Speicher“ ausgewählte Bilder, GIFs und Videos direkt in einen Ordner der
Hetzner Storage Box. Die Seite reiht nur ein; der Timer `ghostnode-medien-ablage` holt die Dateien jede Minute als Webseiten-Benutzer und legt
sie per SFTP (Port 23) ab. Dateien heißen `<Quelle>_<Beitrags-ID>.<Endung>`, liegen direkt im Basisordner, werden nie überschrieben. Fremde
Dateien im Ordner fasst der Server nicht an (nur eigene Reste `.gnma-*.teil`).

**Einrichten (einmalig):**

1. Hetzner Console → deine Storage Box → **Sub-accounts** → neuen Sub-Account anlegen (nicht den von Backup, Zusatzspeicher oder GhostCloud).
2. **Basisordner:** genau der Download-Ordner, z. B. `Bilder/Download`. Zeigt dein Laufwerk `S:` nicht auf die Wurzel der Box, sondern auf einen
   Unterordner, gehört dieser Teil davor (z. B. `daten/Bilder/Download`).
3. Zugriffsarten: **SSH-Unterstützung** und **Externe Erreichbarkeit** einschalten; „Nur lesen“ aus. Samba/WebDAV sind dafür nicht nötig.
4. Passwort für den Sub-Account setzen.
5. Webseite → **Medien → Einstellungen** (SFW oder NSFW) → Karte „Mein Speicher (Storage Box)“: Rechnername `uNNNNN-subN.your-storagebox.de`,
   Benutzer `uNNNNN-subN`, Passwort → **Speichern** → **Verbindung testen**. Beim ersten Mal den angezeigten Fingerabdruck bestätigen
   (er muss dem von Hetzner veröffentlichten entsprechen, sonst bricht die Seite ab).

Stand auf dem Server: `ghostnode medien-ablage status` (schreibt dabei auch die Liste vergebener Sub-Accounts neu – nach einem neuen Backup-Ziel
einmal aufrufen, sonst beim nächsten `ghostnode update`). Umgekehrt lehnen `ghostnode cloud`, `speicher`, `speicher import` und `nextcloud` den
hier eingetragenen Sub-Account ab. Das Passwort liegt verschlüsselt in der Datenbank (Schlüssel
`data/keys/.medien_ablage_key_*.php`, mit im Backup). Ändert sich der Hostschlüssel der Box, stoppt die Ablage, bis er neu bestätigt wurde.

## Medien: Galerie aus der eigenen Storage Box (nur lesen)

In der 18+-Galerie (Seite **Medien**) kann die Quelle „Storagebox“ die Bilder, GIFs und Videos eines Ordners der Storage Box anzeigen. Sichtbar nur
mit dem Recht „Storagebox-Galerie“ (vergibt nur RootAdmin; die Besitzerin hat es) und zusätzlich nur hinter dem vollen 18+-Tor. **Wer das Recht hat,
sieht alles unter dem Basisordner – nichts Privates hineinlegen.**

**Einrichten (einmalig):**

1. Hetzner Console → Storage Box → **Sub-accounts** → **neuen** Sub-Account anlegen (nicht den von „In meinen Speicher“, Backup, Zusatzspeicher
   oder GhostCloud).
2. **Basisordner:** der Ordner, der angezeigt werden soll.
3. **SSH-Unterstützung**, **Externe Erreichbarkeit** und unbedingt **Nur lesen** einschalten; Passwort setzen.
4. Webseite → **Medien** (NSFW) → **Einstellungen** → Karte „Storagebox-Galerie (nur lesen)“: speichern, **Verbindung testen**. Der Test versucht zu
   schreiben; geht das, wird nichts aktiviert.

Der Timer `ghostnode-medien-box` liest alle 15 Minuten (oder nach „Jetzt neu einlesen“) rekursiv ein (nur Bild/GIF/Video, ohne Verknüpfungen,
höchstens 10 Ebenen und 200 000 Dateien) und erzeugt Vorschauen. Was auf der Box gelöscht wurde, verschwindet beim nächsten vollständigen Einlesen. Zwischenspeicher: `data/medien-box/` (nicht öffentlich, nicht im Backup,
Obergrenze in der Karte, Vorgabe 2 GB). Stand: `ghostnode medien-box status`. Das Passwort liegt verschlüsselt in der Datenbank (`data/keys/.medien_box_key_*.php`).

## Medien: Telegram-Kanäle des eigenen Kontos (nur lesen, `ghostnode medien-telegram`)

Optional. Zeigt in GhostMedia Bilder und Videos aus **ausgewählten** Kanälen und Gruppen eines eigenen Telegram-Benutzerkontos (kein Bot).
Grauzone: das Werkzeug ist nur für die Besitzerin; andere brauchen das Einzelrecht „Telegram-Medien“, das nur sie vergibt (Zentrale →
Benutzer → Einzelne Rechte, mit 2FA). Für alle anderen gibt es weder Menüpunkt noch Hinweis.

**Vorher wissen**
- Telegram kann Konten sperren oder einschränken, die über eigene Programme benutzt werden – besonders neue Konten, VoIP-Nummern und viele
  Abrufe. Empfehlung: eine **zweite Nummer** mit eigenem Konto nur dafür, nicht das Hauptkonto.
- Am Konto die **Zwei-Schritte-Bestätigung** (Telegram-Passwort) einschalten. Die gespeicherte Sitzung ist so viel wert wie ein angemeldetes
  Gerät: wer den Server als root übernimmt, hat das Konto. Jederzeit beendbar: Telegram → Einstellungen → Geräte.
- `api_id` und `api_hash` gibt es auf <https://my.telegram.org> → „API development tools“ (mit derselben Nummer anmelden). Die API-Bedingungen
  von Telegram gelten.

**Einrichten**
```bash
sudo ghostnode medien-telegram install    # Benutzer gn-tgmedien, eigenes venv, Telethon fest mit SHA-256, Unix-Socket
sudo ghostnode medien-telegram login      # fragt api_id, api_hash, Nummer, Code und Telegram-Passwort verdeckt am Terminal ab
sudo ghostnode medien-telegram kanaele    # Kanäle/Gruppen auflisten und je Eintrag aus | sfw | 18 wählen (neue sind immer aus)
sudo ghostnode medien-telegram status     # an | aus | abmelden [--lokal] | remove
```
`ghostnode check` prüft, ob der Anschluss läuft und die Sitzung gilt (Stand des Dienstes, ohne Abfrage bei Telegram).
Danach erscheint die Quelle in **Medien**, nach Ansicht getrennt: „sfw“-Kanäle nur in der SFW-Ansicht, „18“-Kanäle nur in der NSFW-Ansicht
hinter dem vollen 18+-Tor. Der Minderjährigenschutz-Filter (Kanalname, Beschriftung, Hashtags, Dateiname) gilt immer, auch für die Besitzerin.
Nach `kanaele` ist kein Neustart nötig.

**Was der Dienst darf**
- Nur lesen: feste Positivliste der Telegram-Aufrufe. Senden, Beitreten, Verlassen, Reagieren, „als gelesen markieren“ werden nie gesendet.
- Einzel-Chats, geheime Chats und „Gespeicherte Nachrichten“ sind nicht wählbar. Geschützte Inhalte („Speichern verboten“), Einmal-Ansicht,
  Bezahl-Inhalte und Sticker werden nicht angezeigt.
- Höchstens eine Abfrage gleichzeitig, feste Obergrenzen je Minute, Wartezeiten von Telegram werden eingehalten; ohne Aufruf kein Abruf
  (nach 5 Minuten Ruhe wird die Verbindung getrennt).
- Antwortet Telegram nicht (12 s), sagt der Dienst 30 s lang sofort ab; die Kanalliste und bereits Geladenes kommen weiter. Die Webseite
  lässt nur wenige Abrufe gleichzeitig zu (6 Vorschauen, 3 Dateien), damit die Galerie nie alle PHP-Prozesse bindet.
- Keine Kopie auf der Platte (Vorschaubilder höchstens 10 Minuten im Arbeitsspeicher), Antworten `Cache-Control: private, no-store`.
- Eigener Benutzer, `ProtectSystem=strict`, kein Zugriff auf Webseite, Einstellungen, Datenbank und Sicherungen. Die Webseite erreicht ihn
  nur über `/run/ghostnode-tgmedien/api.sock` (Gruppe des Webseiten-Benutzers).

**Was ein Angreifer über den Socket könnte:** Wer Code als Benutzer der Webseite ausführt (oder in dessen Gruppe ist), kann den Dienst direkt
ansprechen – ohne die Rechte- und 18+-Prüfung der Webseite und ohne deren Minderjährigenschutz-Filter. Er kann damit die **ausgewählten** Kanäle
lesen (Liste, Beiträge, Dateien, auch die mit „18“), mehr nicht: kein Senden, Beitreten oder „als gelesen“, keine anderen Chats, keine Kontodaten,
nicht an Sitzung oder `api_hash`. Die Obergrenzen je Minute gelten auch für ihn. Darum nur auswählen, was bei einem Einbruch in die Webseite
mitgelesen werden dürfte; bei Verdacht `ghostnode medien-telegram aus` und die Sitzung in Telegram → Geräte beenden.

**Zugang und Sicherung:** `api_hash` und Sitzung liegen nur unter `/var/lib/ghostnode-tgmedien` (0600, Benutzer `gn-tgmedien`), mit
`systemd-creds` zusätzlich verschlüsselt. Sie sind **nicht im Backup** – nach einem Umzug oder einer Wiederherstellung neu anmelden
(`install`, `login`, `kanaele`). Läuft die Sitzung ab, meldet die Galerie das nur den Berechtigten; dann `abmelden --lokal` und neu `login`.

**Grenzen:** Sehr beliebte Dateien, die Telegram über sein CDN ausliefert, lassen sich nicht abspielen. Videos ohne Vorschaubild zeigen einen
Platzhalter.

## GhostSearch – eigene Suche (🔎 optional, `ghostnode search`)

SearXNG (fester Commit, `server/module/85-search.sh`) unter `search.<domain>`, nur 127.0.0.1:18190, kein Docker (venv mit festen Prüfsummen).

```
ghostnode search install        # Voraussetzung: Webseite auf diesem Server, Python ≥ 3.11, ~1 GB frei, DNS search.<domain>
ghostnode search status|check   # check: Tor, Netz-Sperre und je Quelle der letzte Zustand (ohne Suchbegriffe)
ghostnode search logs           # nur Start/Stopp – Anfragen und Fehlertexte werden nie protokolliert
ghostnode search remove
```

- **Zugang:** nur die Besitzerin und Konten mit Einzelfreigabe „GhostSearch“ (`search.use`); Grenzen und Ein/Aus: Zentrale → 🔎 GhostSearch (nur Besitzerin). Die öffentliche Seite `ghostsearch.php` (freie Wahl der Suchmaschine) braucht diesen Dienst nicht.
- **Feste Suchsperre zum Schutz von Kindern** (für alle, auch Besitzerin/RootAdmin, kein Schalter): jede Anfrage und jeder Treffer wird geprüft (`server/searxng/sperre.py`, öffentliche Seite: `inc/modules/searchblock.php`). Hilfe-, Melde- und Gesundheitsfragen bleiben nur frei, wenn jedes Wort der Anfrage aus festen Listen stammt (oder die ganze Anfrage gelistet ist); Treffer bekannter Hilfe-Rechner bleiben sichtbar. Begriffe kommen aus den Sperrlisten der Galerie; nach Änderungen dort `php tools/gs-sperrliste.php`, dann `ghostnode search update`. Nichts wird protokolliert oder gezählt.
- **Sicherer Modus** ist fest „streng“; Quellen ohne Filter bekommt nur die Besitzerin. Filter der Quellen sind nicht lückenlos.
- **Quellen:** `server/searxng/katalog.py` (Auswahl und Einordnung). Eine Quelle, die sperrt, pausiert von selbst; keine Umgehung (keine Proxys, keine CAPTCHA-Löser). Mojeek und Startpage sind in SearXNG stillgelegt (CAPTCHA) und nicht dabei.
- **Grauzone:** die Quellen werden direkt abgefragt (Entscheidung der Besitzerin). Die Server-Adresse kann bei einzelnen Quellen gesperrt werden.
- **Netz-Sperre:** eigene nft-Tabelle `ghostnode_search` (der Dienst erreicht weder diesen Server noch private Netze, nur DNS). Sie hängt an `nftables.service`; der Wächter `ghostnode-search-wacht` lädt sie nach `nft flush ruleset` neu oder stoppt den Dienst.
- **Quellcode-Angebot (AGPL):** `https://search.<domain>/_gn/quellcode` listet alle eigenen Zusätze. **CSP** erlaubt nur eigene Skripte und Bilder (Karten-Kacheln und Video-Rahmen lädt der Browser nicht).
- **Rückweg:** startet ein neuer Stand nicht, kommen Hülle, Unit und Einstellungen des vorigen zurück – die Suchsperre wird nie zurückgedreht.
- **Neue Version:** Anleitung im Kopf des Moduls.

## Versionen aktualisieren (🔄)

Mastodon, Mailcow, Pelican (Panel + Wings), Composer, phpMyAdmin, Roundcube, rclone, ntfy (GhostPush), Bluesky-PDS (GhostSky; Abbild mit Digest), Forgejo (GhostCode, nur die LTS-Linie 15.0.x) und Owncast (GhostLive) sind im Script **fest eingetragen** (Version + Prüfdaten). Neue Versionen gibt es ohne Handarbeit im Script:

```bash
ghostnode versionen                    # installiert · festgelegt · neueste stabile Version · Sicherheitshinweis je Werkzeug
ghostnode versionen update mastodon    # ein Werkzeug (zeigt Unterschied + Release-Hinweise, fragt nach „ja“)
ghostnode versionen update alle --ja   # alle hier eingerichteten Werkzeuge ohne Rückfrage – Hauptversionen nie
```

| Was | Wie |
| --- | --- |
| Neueste Version | nur **stabile** Veröffentlichungen (rc/beta/alpha werden übersprungen; Ausnahme: ist schon eine Vorabversion festgelegt wie bei Pelican `v1.0.0-rc.4`, gilt deren Kanal – eine stabile 1.0.0 wird dann ebenfalls angeboten). Quellen: GitHub-Tags (`git ls-remote`), phpmyadmin.net `version.json`, getcomposer.org `versions`. |
| Sicherheitsupdate | „ja“, wenn die Release-Hinweise (GitHub) einer Version zwischen festgelegter und neuester `GHSA-…`, `CVE-…` oder „security“ nennen; sonst „nein“ bzw. „unbekannt“ (phpMyAdmin, oder Quelle nicht erreichbar). |
| Prüfdaten | Mastodon: Digest des Multi-Arch-Index von ghcr.io (Header **und** selbst nachgerechnet) · Mailcow: voller Commit des Tags · Pelican/Composer: offizielle Prüfsummendatei (Panel-Archiv und Composer werden dagegen nachgerechnet) · phpMyAdmin, Roundcube: SHA-256 + GPG-Signatur des Archivs mit dem festen Fingerabdruck · rclone: `SHA256SUMS` nur mit gültiger Signatur von `FBF737EC…FF3B54FA`, gelesen wird nur der signierte Teil. Ohne bestätigte Prüfdaten wird nichts übernommen. |
| Bestätigung | nur im Terminal (nie aus dem Admin-Bereich, per Cron oder mit umgeleiteter Eingabe); „ja“ eintippen oder `--ja`. **Hauptversionen** (z. B. Mastodon 5.0.0) zusätzlich mit dem Wort „hauptversion“ und nur einzeln – vorher die Upgrade-Hinweise lesen. |
| Ablauf | Backup (`ghostnode backup`) → neue Festlegung nach `/etc/ghostnode/versions.env` (0600 root) → Update-Weg des Werkzeugs (`mastodon update`, `mailcow update`, `pelican update`, `pma update`, `mail webmail update`, `push update`, rclone) → Kontrolle, dass die neue Version installiert ist. Bei einem Fehler gilt wieder die alte Datei (das Backup von eben liegt in `/var/backups/ghostnode`). Ist das Werkzeug hier nicht eingerichtet, wird nur die Festlegung geschrieben. |
| `versions.env` | wird beim Start **nur gelesen, nie ausgeführt**: nur bekannte Variablen in gültiger Form (Tag, 64-stelliger SHA-256, `sha256:`-Digest, 40-stelliger Commit), nur wenn **neuer** als der Wert im Script und im selben Kanal – sonst gelten die Werte im Script (auch bei `ghostnode update`). Eine ungültige Zeile, falsche Rechte oder ein Link → ganze Datei ignoriert. Löschen = zurück zu den Werten im Script. |
| `ghostnode check` | warnt bei neueren Versionen eingerichteter Werkzeuge (Zwischenspeicher höchstens 6 h alt; offline nur „nicht geprüft“, kein Fehler). |
| Admin → 🖥 Server | Der Agent ruft einmal am Tag nur `ghostnode versionen pruefen --leise` auf (installiert nie etwas). Die Karte „🔄 Updates“ zeigt die verfügbaren Updates mit dem passenden Befehl; Sicherheitsupdates eingerichteter Werkzeuge stehen einmal je Version im Ereignis-Log (System, Warnung). |

PostgreSQL und Valkey (Mastodon), die Pelican-Plugins und Lavalink bleiben wie bisher von Hand fest eingetragen.

## Eigene Nameserver (🌐 ns1 + ns2, Knot DNS)
Primärer Nameserver **ns1** auf diesem Server, sekundärer **ns2** auf einem zweiten Server (z. B. bei MCHost24) – oder statt ns2 die Nameserver des
Hosters als externe Sekundär-Nameserver (siehe unten). Beide sind öffentlich und nur
autoritativ (keine Rekursion, Antwort-Bremse `mod-rrl`). Software: Knot DNS aus den Paketquellen (`knot`, `knot-dnsutils`, `knot-dnssecutils`, GPL-3.0).
GhostNode ändert beim Registrar **nie** etwas – `ghostnode dns pruefen DOMAIN` zeigt die Schritte.

**🎮 Spiel-Adresse ohne Port:** `ghostnode dns spiel minecraft 25565` legt `mc.<domain>` an (SRV `_minecraft._tcp.mc` → Ziel:Port, dazu ein CNAME `mc` → Ziel, wenn der Name frei ist) –
Spieler tippen nur `mc.<domain>`. Dienste: `minecraft`, `ts3`, `mumble` (nur Programme, die SRV selbst auflösen; Minecraft Bedrock und die meisten Steam-Spiele wie Valheim,
Rust, ARK, CS2 nicht). Vorgaben: Name `mc`/`ts`/`mumble` (belegt → `mc2` …), Ziel = `ghostnode dns spiel ziel node2` (sonst erster A/AAAA-Name `node2`/`node`/`play`/`game`);
Änderungen mit `--name=`, `--ziel=`, `--zone=`, `--ohne-cname`, `--prio=`, `--gewicht=`. `ghostnode dns spiel liste` zeigt sie, `ghostnode dns spiel pruefen NAME DIENST` fragt ns1/ns2.
Vorhandene Einträge werden nie überschrieben (Konflikt → Abbruch). Dasselbe in der Zentrale: Bereich DNS → Karte „🎮 Spiel-Adresse ohne Port“.

**Auf dem GhostNode-Server (ns1):**
```
ghostnode dns install --sekundaer-ip=IP-DES-ZWEITEN-SERVERS      # Namen: --ns1=ns1.<domain> --ns2=ns2.<domain> (Standard)
ghostnode dns sekundaer verbinden root@ZWEITER-SERVER            # über den vorhandenen SSH-Schlüssel; Schlüssel geht nur über stdin
#   oder von Hand: ghostnode dns sekundaer kopplung → Datei (0600) per scp kopieren → dort: ghostnode dns sekundaer einrichten --datei=…
ghostnode dns uebernehmen example.org [--namen=a,b]              # aktuelle öffentliche Einträge abfragen → Vorschau
ghostnode dns uebernehmen example.org --aus-vorschau --aktivieren
ghostnode dns eintrag liste|add|del|aendern …                    # Typen A AAAA CNAME MX TXT SRV CAA NS
ghostnode dns import example.org --datei=zone.txt                # BIND-Export (NS/SOA werden ersetzt)
ghostnode dns dnssec an|aus|status example.org
ghostnode dns pruefen example.org
```
**Auf dem zweiten Server (ns2)** genügt das Script selbst (keine GhostNode-Installation): `git clone https://github.com/ghostnode-labs/ghostenode.git /opt/ghostnode-setup && bash /opt/ghostnode-setup/server/ghostnode-root.sh cli`,
dann koppeln (siehe oben). Neue/entfernte Zonen meldet ns1 automatisch, wenn mit `verbinden` gekoppelt wurde.

- Dateien: Einträge `/etc/ghostnode/dns/zonen/<domain>.rr` (Quelle), Zonen `/var/lib/knot/zones/<domain>.zone` (erzeugt, SOA-Serial `JJJJMMTTnn`),
  `knot.conf` erzeugt (Original einmal als `knot.conf.orig-ghostnode`), vorige Fassungen in `/etc/ghostnode/dns/sicherung/`.
- Jede Änderung: Prüfung (Name/Typ/Wert), `kzonecheck` vor dem Aktivieren, Serial +1; schlägt die Prüfung fehl, bleibt die alte Zone aktiv.
- TSIG-Schlüssel (`hmac-sha256`) nur in `/etc/knot/ghostnode-tsig.conf` (0640 root:knot – Knot liest ihn beim Neuladen ohne root-Rechte). Übertragung
  (AXFR/IXFR) nur an die IP von ns2 mit Schlüssel, NOTIFY nur vom Primär mit Schlüssel.
- Firewall: 53/udp + 53/tcp (ufw; beim Anbieter des zweiten Servers ggf. zusätzlich freigeben). Backup: `backup.d/dns.sh` (Zonen, DNSSEC-Schlüssel, knot.conf).
- Zentrale → System → 🧩 Dienste → 🌐 DNS: dasselbe über Aufträge an den Server-Agent (RootAdmin, Recht „System“); der Schlüssel erscheint dort nie.
- Übernahme (netcup & Co. erlauben kein AXFR): gefunden wird nur, was in der Suchliste steht (übliche Namen, Namen aus der Server-Einrichtung,
  Platzhalter `*` über einen Zufallsnamen, `_minecraft._tcp.<name>` unter gefundenen Namen). Vorschau mit der Verwaltung des Anbieters vergleichen,
  fehlende Namen mit `--namen=` ergänzen.

### Externe Sekundär-Nameserver (z. B. die Nameserver des Hosters)
Ohne zweiten eigenen Server können fremde Nameserver die Rolle von ns2 übernehmen, z. B. die des Hosters MC-HOST24
(`ns1.mc-host24.de` 45.95.54.2, `ns2.mc-host24.de` 185.244.164.12). Sie holen jede Zone per Zonenübertragung (AXFR/IXFR über **TCP 53**) von ns1;
ns1 schickt bei jeder Änderung ein NOTIFY. Die Firewall braucht nichts Neues (53/udp+tcp ist schon offen).
```
ghostnode dns sekundaer extern add ns1.mc-host24.de --ip=45.95.54.2 [--transfer-ip=IP[,IP]] --tsig        # oder --ohne-tsig
ghostnode dns sekundaer extern add ns2.mc-host24.de --ip=185.244.164.12 [--transfer-ip=IP[,IP]] --tsig
ghostnode dns sekundaer extern liste
ghostnode dns sekundaer extern entfernen ns2.mc-host24.de
ghostnode dns pruefen example.org          # fragt jede Adresse der externen Nameserver direkt nach der SOA-Serial
```
- `--ip` = Adressen des Nameservers (1–4, IPv4/IPv6; NOTIFY geht an jede). `--transfer-ip` = Adressen, von denen der Anbieter die Zone **abholt**
  (oft andere als die NS-Adressen – beim Support erfragen); ohne Angabe gelten die `--ip`-Adressen. Nur diese Adressen dürfen AXFR/IXFR.
- `--tsig` (Standard): eigener Schlüssel `gn-extern` (hmac-sha256, `/etc/knot/ghostnode-tsig-extern.conf`, 0640 root:knot – **nicht** der Schlüssel
  des eigenen ns2). Für den Anbieter liegt er mit Master-Adresse und BIND-Form in `/root/ghostnode-dns-extern-tsig.txt` (0600, nur root, nie auf dem
  Bildschirm/in der Zentrale). Sicher weitergeben (Datei im Kundenkonto/Ticket, nicht per offener E-Mail), danach `rm` – `extern liste` erinnert daran.
- `--ohne-tsig`: nur nach IP (mit deutlicher Warnung) – nur, wenn der Anbieter kein TSIG kann. Dann kann jeder, der diese Adresse nutzt, die Zonen abrufen.
- NS-Satz jeder Zone: eigenes ns1, eigenes ns2 (nur wenn gekoppelt – solange keine externen eingetragen sind, wie bisher immer), dann die externen.
  `domain add`, `uebernehmen`, `import` nutzen ihn; beim Eintragen/Entfernen werden alle Zonen vorher mit `kzonecheck` geprüft und dann mit Serial +1
  neu geschrieben (alte Fassungen in `/etc/ghostnode/dns/sicherung/`, auch `extern.list`). Glue nur für Namen in eigenen Domains (nie für `mc-host24.de`).
- `pruefen`/`status`/Zentrale melden je externem Nameserver: Serial gleich ✔, **nicht synchron** (andere Serial), **lehnt ab** (REFUSED/NOTAUTH –
  Zone dort noch nicht eingerichtet oder Übertragung scheitert) oder **keine Antwort**.
- Zentrale → 🌐 DNS → „🛰 Externe Sekundär-Nameserver“: eintragen/entfernen (Aufträge `dns_ext_add`/`dns_ext_del`, nur RootAdmins, ggf. Geräte-Freigabe).
- Liste `/etc/ghostnode/dns/extern.list` und Schlüssel sind im Backup (`backup.d/dns.sh`).

**Reihenfolge mit dem Hoster:** 1) Support-Anfrage (Vorlage unten). 2) Mit den Angaben aus der Antwort `extern add` für ns1 und ns2 (mit `--transfer-ip`,
falls genannt; `--tsig` nur, wenn der Anbieter TSIG kann). 3) Schlüsseldatei sicher an den Support, Domains dort als Sekundär eintragen lassen.
4) `ghostnode dns pruefen DOMAIN` bis alle externen „gleich“ zeigen. 5) Beim Registrar Nameserver = `ns1.<eigene Domain>` + `ns1.mc-host24.de` +
`ns2.mc-host24.de`; Glue (Host-Objekt) nur für `ns1.<eigene Domain>` → IP von ns1. 6) 24–48 h warten, erneut `pruefen`.

**Vorlage für die Support-Anfrage (deutsch):**
```
Betreff: Sekundäre DNS-Zonen (Slave) auf ns1/ns2.mc-host24.de per AXFR/IXFR

Hallo,

ich betreibe einen eigenen primären Nameserver (Knot DNS) und möchte eure Nameserver ns1.mc-host24.de und
ns2.mc-host24.de als sekundäre Nameserver (Slave) für meine Domains nutzen.

- Primärer Nameserver (Master): ns1.<meine-domain>, IPv4 <IP von ns1>[, IPv6 <IPv6 von ns1>]
- Zonenübertragung per AXFR/IXFR (TCP 53), bei Änderungen schickt mein Server ein NOTIFY an eure Nameserver.
- Domains: <domain1>, <domain2>, …

Meine Fragen:
1. Bietet ihr sekundäre Zonen per AXFR/IXFR mit NOTIFY an?
2. Von welchen IP-Adressen holen eure Server die Zonen ab (Transfer-Quell-Adressen, IPv4/IPv6)? Nur diese gebe ich frei.
3. Unterstützt ihr TSIG (hmac-sha256)? Dann schicke ich den Schlüssel über einen sicheren Weg (z. B. als Datei im Kundenkonto).
4. Wie trage ich neue Domains ein – über das Kundenkonto/Panel, per Ticket oder automatisch per NOTIFY?
5. Gibt es Einschränkungen (Anzahl der Domains, DNSSEC-signierte Zonen, Mindest-TTL/Refresh)?

Vielen Dank!
```

**Reihenfolge der Umstellung:** 1) In der bisherigen Zone von `<domain>` die A-Einträge `ns1` → IP von ns1 und `ns2` → IP von ns2 anlegen.
2) Beim Registrar Glue/Host-Objekte `ns1.<domain>`/`ns2.<domain>` mit diesen IPs anlegen. 3) Test-Domain übernehmen, NS umstellen, 24–48 h warten,
`pruefen`. 4) Weitere Domains (z. B. die Forum-Domain). 5) Die eigene Hauptdomain zuletzt. DNSSEC erst nach der Umstellung einschalten, dann DS beim
Registrar eintragen; steht beim alten Anbieter ein DS, ihn **vor** der Umstellung löschen.

## Externer Wächter (🛰 auf einem zweiten Server)
Fällt der Hauptserver ganz aus, kann er selbst nichts mehr melden. Der Wächter läuft deshalb auf einem **zweiten** Server (z. B. dem kleinen
Hetzner-Cloud-Server für ns2) und prüft den Hauptserver jede Minute **von außen**. Er braucht keine GhostNode-Installation, nur den Befehl `ghostnode`
(den richtet `server/ghostnode-ns2.sh` ein; mit `--waechter=DOMAIN` nennt es am Ende den passenden Befehl).
```
ghostnode waechter einrichten --ziel=ghostnode-labs.dev --ip=IPv4-DES-HAUPTSERVERS   # fragt Discord-Webhook und ntfy UNSICHTBAR ab
ghostnode waechter test                     # Testmeldung an jeden Meldeweg
ghostnode waechter status                   # Tabelle: Prüfung, Zustand, seit, letzte Meldung; Meldewege ja/nein
ghostnode waechter pruefen                  # alle Prüfungen jetzt (der Zeitplan ruft dasselbe mit --leise auf)
ghostnode waechter check liste | check add NAME TYP ZIEL | check entfernen NAME
ghostnode waechter kanal discord|ntfy       # Meldeweg (neu) eintragen      kanal entfernen discord|ntfy
ghostnode waechter an | aus | entfernen [--ja]
```
- **Standard-Prüfungen** aus `--ziel=D`: `web` https://D/ · `status` https://D/status.php?format=json (gültige JSON; meldet die Seite einen Dienst
  ≠ „up“, gibt es ⚠ „laut Status-Seite: …“ – so sind Bot, Mumble und Live abgedeckt, solange die Webseite läuft) · `dns-ns1` (SOA direkt an der
  Hauptserver-IP, ohne Rekursion) · `dns-hetzner` (213.239.242.238 = ns1.first-ns.de) · `mail-smtp` mail.D:25 (Begrüßung 220) · `mail-imap` TLS
  mail.D:993 · `hr` https://hr.D/ (jede HTTP-Antwort < 500 zählt). Jede kann mit `check entfernen` weg; `einrichten --standard` setzt sie neu
  (eigene Prüfungen bleiben).
- **Typen** für `check add`: `https` (2xx/3xx), `antwort` (jede Antwort < 500), `status`, `tcp` (host:port), `smtp` (host:port, 220), `tls`
  (host:port, geprüfter Handshake), `dns` (IP des Nameservers). Bei https/tls warnt der Wächter, wenn das Zertifikat in < 14 Tagen abläuft.
- **Regeln:** ausgefallen erst nach **2 Fehlschlägen hintereinander** (≈ 2 min) → eine Meldung „🔴 GhostNode: web ausgefallen (seit 12:04) –
  HTTP 502“, Erinnerung alle 60 min, bei Rückkehr „🟢 GhostNode: web wieder erreichbar nach 7 min“. Warnungen (⚠ Zertifikat, Status-Seite,
  DNS-Serial > 30 min verschieden) ebenfalls nach 2 Läufen, Erinnerung einmal am Tag. Schlägt **mehr als die Hälfte** gleichzeitig fehl und sind
  auch 1.1.1.1 und 9.9.9.9 nicht erreichbar (nur Verbindungsaufbau), ist das **eigene Netz** gestört: keine Meldung, Zustände bleiben, nur
  lokales Protokoll. Nicht zugestellte Meldungen schickt der nächste Lauf nach (bis 2 h alt, gekennzeichnet).
- **Meldewege:** Discord-Webhook (Einbettung, `allowed_mentions` leer – nie @everyone) und/oder **ntfy** (Push aufs Handy mit der freien
  ntfy-App; ntfy.sh oder selbst betrieben – Topic-Adresse `https://server/<langer-zufälliger-name>`, der Name wirkt wie ein Passwort; optional
  Zugriffstoken). Priorität hoch beim Ausfall, normal bei Rückkehr.
- **Geheimnisse** nur in `/etc/ghostnode/waechter.env` (0600, root), Eingabe nur unsichtbar; curl bekommt sie über eine 0600-Datei (`--config`),
  nie als Argument (unsichtbar für `ps`), nie in `waechter.conf` (0640, nur Ziel/IP/Prüfungen), Protokoll oder Meldungen.
- **Dienst:** `ghostnode-waechter.timer` (jede Minute) → `ghostnode-waechter.service` (oneshot, ≤ 55 s; je Prüfung ≤ 10 s, parallel mit
  Obergrenze; `NoNewPrivileges`, `ProtectSystem=strict`, `ProtectHome`, `PrivateTmp`, schreibbar nur `/var/lib/ghostnode-waechter` – 0700, eine
  kleine Datei je Prüfung, atomar geschrieben, Protokoll `waechter.log`). Werkzeuge per apt nur wenn sie fehlen: curl, jq, openssl, knot-dnsutils.
- **Hetzner Cloud:** neue Projekte dürfen ausgehend oft nicht auf Port 25. Zeigt `mail-smtp` dauerhaft ✖: Freischaltung beim Hetzner-Support
  beantragen oder `check entfernen mail-smtp` + `check add mail-submission smtp mail.D:587`.
- **Aktualisieren** auf dem Zweitserver: `git -C /opt/ghostnode-setup pull --ff-only` (danach wirkt der neue Stand beim nächsten Lauf;
  `einrichten` erneut schreibt nur Dienst/Timer neu, Prüfungen und Meldewege bleiben).
- `entfernen` stoppt Zeitplan und Dienst, löscht Meldewege und Zustand und behält eine Kopie der Einstellungen (`waechter.conf.bak-<Zeit>`, 0600).

## Befehl „ghostnode“

Nach `install` oder `update` gibt es den Befehl `ghostnode` (Link auf dieses Script, mit Tab-Vervollständigung). Einmalig von Hand anlegen: `bash /root/ghostenode/server/ghostnode-root.sh cli`. Übersicht: `ghostnode help`.

```
ghostnode update    ghostnode bot    ghostnode check    ghostnode bericht    ghostnode login liste
```

### Discord-Bot: Heim-Server (`ghostnode bot heimserver`)

Die Telegram- und GhostChat-Verwaltung schaltet der Bot nur in **einem** Discord-Server und nur für die **Besitzerin** frei.

| Befehl | Wirkung |
|---|---|
| `ghostnode bot heimserver <Server-ID> [--besitzerin=<Discord-ID>]` | speichern, `bot.env` schreiben (`HOME_GUILD_ID`, `OWNER_ID`), Bot neu starten und prüfen |
| `ghostnode bot heimserver status` | beide IDs und ob der Bot läuft |
| `ghostnode bot heimserver aus` | beide Werte löschen, Bot neu starten |

IDs findest du in Discord: Einstellungen → Erweitert → **Entwicklermodus**, dann Rechtsklick auf den Server („Server-ID kopieren“) bzw. auf den
eigenen Namen („Benutzer-ID kopieren“). Ohne Besitzerin-ID wird nichts freigeschaltet. Steht in der GhostSocial API schon eine Besitzerin
(`socialapi-bot.env`), gilt diese; eine abweichende Angabe wird abgelehnt. Die Werte liegen in `secrets.env` und überstehen `ghostnode update`.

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
| `/etc/ghostnode/cloud.d/<name>.conf`, `/etc/ghostnode/rclone.conf`, `/var/lib/ghostnode/cloud.d/<name>.status` | nur mit Cloud-Kopie: Ziele (ohne Geheimnisse), Zugang (0600, nur root), letztes Ergebnis je Ziel (bis 9.5: `cloud.conf`/`cloud.status`, bleibt als `cloud.conf.vor-9.6`) |
| `/var/lib/ghostnode-upload/` | 📤 GhostDrop: `pub/` (Dateien, Vorschau, Ansichtsseiten, Marken – liefert nginx unter `up.<domain>` aus), `q/` Quarantäne (0700), `upload.conf` (root) |
| `/etc/ghostnode/fdroid/`, `/var/lib/ghostnode-fdroid/`, `$WEB_DIR/fdroid/` | nur mit F-Droid-Paketquelle: Signier-Schlüssel + Passwort (0600, nur root), Arbeitsordner (0700), veröffentlichte Quelle (statisch, root-eigen) |
| `/opt/ghostnode/socialapi`, `/var/lib/ghostnode-socialapi`, `/etc/ghostnode/socialapi*.env` | nur mit GhostSocial API: Code (root-eigen), Zwischenspeicher + Not-Aus-Merker (0700 `gn-social`), Zugänge der Plattformen (0600) und Schlüssel der Aufrufer (0640) |
| `/opt/ghostnode/mcpvault`, `/var/lib/ghostnode-mcp`, `/etc/ghostnode/mcp*.env` | nur mit MCP-Server: Code (root-eigen), Vault-Klon + Tokens (SHA-256) + Audit-Log + Deploy-Key (0700 `gn-mcp`), Einstellungen (0600) und Verwaltungsschlüssel der Zentrale (0640) |
| `/opt/ghostnode/mastodon`, `/var/lib/ghostnode-mastodon`, `/etc/ghostnode/mastodon*.env` | nur mit Mastodon: Compose-Datei, Daten (Datenbank, Valkey, Medien) und Schlüssel (0600) |
| `/opt/ghostnode/nextcloud`, `/var/lib/ghostnode-nextcloud`, `/etc/ghostnode/nextcloud*`, `/run/ghostnode-ncdb` | nur mit Nextcloud: Compose-Datei, Code/config (`html/`, gehört www-data), Daten (`data/`), Sicherungspunkt (`rollback/`, 0700 root), MariaDB-Weiterleitung, Einstellungen (0640), Schlüssel + Notfall-Admin + Storage-Box-Zugang (0600) |
| `/etc/postfix/main.cf`, `/etc/postfix/gn_*`, `/etc/ghostnode/postfach.conf` | internes Postfach: Postfix (nur lokal, erzeugt vom Script), Transport, SMTP-Zugang für außen (0600) |
| `/etc/ghostnode/mail.conf`, `/etc/rspamd/local.d/`, `/var/lib/rspamd/dkim/`, `/etc/cron.d/ghostnode-mail` | nur mit Mailserver (`ghostnode mail an`): Einstellungen, rspamd, DKIM-Schlüssel (0600, nur `_rspamd`), Empfänger-Liste alle 2 min |
| `/etc/ghostnode/mailprog.conf`, `/etc/ghostnode/mailprog.env`, `/etc/ghostnode/roundcube.env`, `/etc/ghostnode-mail/`, `/etc/dovecot/`, `/var/vmail`, `/var/www/roundcube`, `/var/lib/roundcube` | nur mit Mail-Programmen/Webmail (`ghostnode mail programme an`, `… webmail an`): Einstellungen, Geheimnisse (0600/0640), Dovecot, Postfächer (Maildir, 0700 vmail), Roundcube (Code root, Daten 0700 roundcube) |

Logs: `journalctl -u ghostnode-bot -f`, `journalctl -u ghostnode-hr -f`, `journalctl -u ghostnode-mumble-auth -f`, `journalctl -u ghostnode-socialapi -f`, `journalctl -u ghostnode-mcp -f`, `/var/log/nginx/`, `/var/log/apache2/ghostnode-error.log`.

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

- **Mail-Programme und Webmail (01.12.2026)** auf Ubuntu 24.04 in einem abgeschotteten Namensraum (eigene Mounts + eigenes Netz, entpackte Pakete
  **Dovecot 2.3.21** und **Postfix 3.8.6**, Test-Konten in einer Wegwerf-SQLite, selbst signiertes Zertifikat, keine echten Konten) – mit den vom
  Script erzeugten Dateien (`dovecot.conf`, `main.cf`, `master.cf`, Helfer, Karten), unverändert bis auf: Postfix ohne chroot und ohne rspamd-Milter
  (wiederholbar: `bash tools/tests/sandbox/mailprog_sandbox.sh` – braucht root, installiert nichts). **Dasselbe am 01.12.2026 in einem
  Wurzelbaum von Ubuntu 26.04.1** (`… mailprog_sandbox.sh --release=26.04`: ubuntu-base + Pakete per apt, alles darin im chroot):
  **Dovecot 2.4.2**, **Postfix 3.10.6**, **PHP 8.5.4**, **nginx 1.28.3**, fail2ban 1.1.0 – alle Stufen bestanden; zusätzlich dort: der eigene
  fail2ban-Filter gegen die echten Protokollzeilen, `rspamadm configtest` (rspamd 3.8.1) mit den Dateien des Scripts, die PHP-Tests
  mailprog/mail/inbox/mailfilter/sso/site9 unter PHP 8.5:
  - `doveconf -n` und `postfix check` ohne Fehler; IMAP 993 / POP3 995 mit App-Passwort, 143 gibt es nicht, System-Konto und Webseiten-Passwort abgelehnt
  - App-Passwort von 127.0.0.1 abgelehnt, Webmail-Sitzungspasswort von außen abgelehnt, ManageSieve nur lokal
  - 587 (Anmeldung erst nach STARTTLS) und 465: eigener Absender ja, fremder Absender/fremde Domain nein, ohne `mail.send` keine SMTP-Anmeldung,
    höchstens 10 Empfänger, Tagesgrenze über den Policy-Dienst (5.7.1), Port 25 bietet keine Anmeldung an
  - Zustellung doppelt (Postfach der Webseite über die Pipe **und** Maildir über LMTP), Sammeladresse an die RootAdmin, Spam-Kopf → Ordner Junk
  - Abwesenheitsnotiz über Sieve: Antwort mit der Hauptadresse als Absender (nicht dem internen Namen); Widerruf eines App-Passworts wirkt sofort
  - **Roundcube 1.7.7** (echtes Archiv: Download, SHA-256 und Signatur mit echtem `curl`/`gpg` geprüft; falscher Fingerabdruck → Abbruch): Anmeldung über
    OIDC der Webseite (PKCE, id_token, `userinfo` mit Adresse + Sitzungspasswort) → IMAP/TLS mit Zertifikatsprüfung zu Dovecot → Postfach-Seite mit
    GhostNode-Look, Filter-Seite (ManageSieve), unter dem `open_basedir` des Pools ohne Meldungen; SQLite legt sich selbst an (18 Tabellen)
  - die nginx-Blöcke (Webmail, autoconfig/autodiscover) mit dem echten `nginx -t`

Nicht getestet:

- das Holen echter Let's-Encrypt-Zertifikate (braucht öffentliche DNS-Einträge)
- Mail-Programme/Webmail auf einem echten Server: systemd-Dienste und Paket-Installation, Postfix im chroot, DKIM-Signatur des rspamd-Milters an
  587/465, ufw und fail2ban als Dienst (der Filter selbst ist mit `fail2ban-regex` geprüft), AppArmor, der PHP-FPM-Pool `roundcube` hinter nginx (`index.php/login/oauth`), Senden aus Roundcube, echte
  Mail-Programme (Thunderbird, Outlook, iOS) samt Autoconfig/Autodiscover/Apple-Profil, das Aussehen des GhostNode-Looks im Browser,
  Debian 12 und Ubuntu 22.04 (Dovecot 2.3.19/2.3.16), Debian 13 (Dovecot 2.4.1 – geprüft ist 2.4.2 aus Ubuntu 26.04)
- der Voice-Authenticator unter systemd (Sandbox-Optionen) und mit Debian 12 (mumble-server 1.3, Modul `Murmur`)
- echter Mailversand

## Geschützte Downloads im Marktplatz (`ghostnode admindl`)

Der Server holt die neuesten stabilen Ausgaben aus dem privaten Repo `ghostnode-labs/admintools` (Admin-App für Windows, Android und Uhr,
Xeneon-Edge-Widgets, Unity-Welt-Panel). Im Marktplatz sieht sie nur, wer das Einzelrecht `downloads.admin` hat – Besitzerin und RootAdmin
immer. Alle anderen finden keinen Hinweis; die Datei-Adresse antwortet wie bei einer unbekannten Kennung. Voraussetzung ist immer eine
Anmeldung mit 2FA.

### GitHub-Schlüssel anlegen (einmalig)

1. Auf GitHub rechts oben auf das Profilbild → **Settings** → ganz unten **Developer settings** → **Personal access tokens** → **Fine-grained tokens** → **Generate new token**.
2. **Token name:** z. B. `ghostnode-server-downloads`. **Resource owner:** `ghostnode-labs`. **Expiration:** ein Datum wählen (z. B. ein Jahr) und in den Kalender eintragen.
3. **Repository access:** **Only select repositories** → nur `ghostnode-labs/admintools`.
4. **Permissions → Repository permissions → Contents: Read-only.** Sonst nichts („Metadata: Read-only“ setzt GitHub selbst).
5. **Generate token** und den Wert (beginnt mit `github_pat_`) kopieren. Falls die Organisation Freigaben verlangt: unter Organisation → Settings → Personal access tokens bestätigen.
6. Auf dem Server (als root): `ghostnode update`, dann `ghostnode admindl schluessel` und den Schlüssel einfügen (Eingabe unsichtbar). Klassische Schlüssel (`ghp_…`) werden abgelehnt.
7. Prüfen: `ghostnode admindl status`.

Nie den Schlüssel in Chats, Git oder die Webseite schreiben. Er liegt nur in `/etc/ghostnode/admindl.token` (0600, root).

### Befehle und Ablage

| Befehl | Wirkung |
|---|---|
| `ghostnode admindl` / `status` | Schlüssel vorhanden, letzter Abruf, Meldung, geladene Reihen |
| `ghostnode admindl schluessel` | Schlüssel eintragen bzw. ersetzen (`--stdin` für eine Zeile von der Standardeingabe) |
| `ghostnode admindl schluessel entfernen` | Schlüssel löschen; geladene Dateien bleiben |
| `ghostnode admindl holen` | sofort abrufen (sonst alle 4 Stunden und bei `ghostnode update`; der Zeitplan entsteht erst mit dem Schlüssel) |
| `ghostnode admindl check` | alle Dateien gegen ihre SHA-256 prüfen |
| `ghostnode admindl remove` | Zeitplan, Programm, Schlüssel und Dateien entfernen |

Der Zeitplan läuft mit eigenem Protokoll `/var/log/ghostnode-admindl.log` (nur root); `install`, `update` und `check` schreiben dazu nur im Terminal etwas.
Ablage: `/var/lib/ghostnode/admindl` (außerhalb des Webroots, root schreibt, Web-Benutzer liest). Grenzen: 600 MB je Datei, 2 GB zusammen,
1 GB freier Platz bleibt. Jede Datei wird gegen die Prüfsumme von GitHub und, falls vorhanden, `SHA256SUMS.txt` geprüft; stimmt etwas nicht,
bleibt der alte Stand. Läuft der Schlüssel ab, meldet `status`/`check` das und die vorhandenen Dateien bleiben.

Weitere Reihen lassen sich serverseitig ergänzen (nur root).
