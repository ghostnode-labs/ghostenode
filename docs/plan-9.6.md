# 9.6 – Instagram-Anbindung (Stand 2026-11-30)

## Was gebaut wurde

**Privates Repo `ghostnode-labs/instagramm-bridge`** (AGPL-3.0-only, eigener Code, nur Meta-Doku studiert – im Kopf von `src/graph.php` genannt):
- Offizielle **Instagram Graph API**, Version an einer Stelle festgelegt: `IG_GRAPH_VERSION = 'v27.0'`.
  Ablauf: `POST /{ig-user-id}/media` (image_url + caption) → Status `FINISHED` abwarten → `POST /{ig-user-id}/media_publish`;
  Karussell (2–10 Bilder) über Kind-Container (`is_carousel_item`) + `media_type=CAROUSEL`/`children`; Grenze über `content_publishing_limit`.
- **Auto-Post** neuer Releases (VRC Nexus, D2 Nexus, Discord-Bot) aus dem Release-Zwischenspeicher der Webseite (`inc/modules/releases.php`):
  Abschnitt „### New in X“, gekürzt, ohne Links/Markdown und nie 🔞-Zeilen; Bild = eigenes JPEG (Einstellung) oder erzeugte Karte.
  Beim Einschalten gilt die aktuelle Version als bekannt (keine Flut), danach jede neue Version genau einmal (`ikey` UNIQUE).
- **„Auf Instagram posten“** im Admin (📸 Instagram → Beitrag erstellen): öffentliche VRChat-Poster (1–10 = Karussell) und öffentliche Club-Events
  (wie `events.php` für Gäste, nie 18+-Clubs), mit Vorschau und Texteditor; „In die Warteschlange“ oder „Sofort posten“.
- **Kommentare** der letzten Beiträge im Admin: lesen, antworten, aus-/einblenden. **DMs: später (braucht App-Prüfung bei Meta).**
- Warteschlange `ig_queue` + Protokoll `ig_log` (eigene Tabellen, beim ersten Gebrauch idempotent angelegt – SQLite und MySQL),
  eigene Tagesgrenze (Standard 20) + Instagram-Grenze, Wiederholung mit Wartezeit (2, 4, 8 … min, höchstens 6 h, 6 Versuche),
  nie doppelt (gemerkter Container wird vor einem neuen Versuch geprüft).
- **Harte Regeln:** nie 18+ (Kennzeichen, `nsfw.php`/`daten18.php`/`regeln18.php`, 18+-Clubs, 🔞/NSFW-Texte – geprüft beim Einreihen UND vor dem Senden);
  Not-Aus der Webseite (`discord_nsfw_off`, „🛑 18+ überall aus“), Wartungsmodus und die eigene Pause halten jedes Posten und Antworten an;
  jeder Beitrag braucht das Recht `instagram.manage` (auch noch beim Senden) oder den Auto-Post-Schalter; alles steht im Protokoll der Webseite.
- Token-Erneuerung: `bin/refresh-token.php` (täglich per Cron als root).

**Webseite (dieses Repo):**
- `inc/modules/ext.php` – Lader für optionale Module (`ext/<id>/module.php`, Ordner per `GN_EXT_DIR`); fehlt das Modul, läuft alles unverändert.
- `inc/admin/ext_tab.php` – Admin-Bereich „📸 Instagram“; ohne Modul Karte „Modul nicht installiert“ mit Anleitung.
- Recht `instagram.manage` (`inc/core/site.php`), Aufgabe „🧩 Zusatzmodule“ alle 5 min (`inc/core/tasks.php`), `ext/` in `.gitignore`,
  `.htaccess` und Apache gesperrt.
- Root-Script: `ghostnode instagram [status|schluessel|update|zugang|aus]`; `ghostnode update` aktualisiert das Modul, wenn eingerichtet.
- Datenbank: das Modul legt eigene Tabellen beim ersten Gebrauch an (`CREATE … IF NOT EXISTS`, nur hinzufügen) – die feste Migrationsliste
  der Webseite (`DB_MODULES`) bleibt unverändert.

## Was die Besitzerin bei Meta tun muss

1. **Instagram-Konto** auf *Business* oder *Creator* umstellen und mit der **Facebook-Seite** von GhostNode verbinden
   (Instagram → Einstellungen → Kontotyp; Meta Business Suite → Einstellungen → Instagram-Konten).
2. **Meta-App anlegen:** developers.facebook.com → Meine Apps → App erstellen → Anwendungsfall „Mit Instagram interagieren“ /
   Typ *Business*. Produkt **Instagram** (Graph API) hinzufügen.
3. **Berechtigungen** (Standard-Zugriff reicht, solange nur das eigene Konto benutzt wird – keine App-Prüfung nötig):
   - mit **Facebook Login** (Standard in der Zugangsdatei, `graph.facebook.com`): `instagram_basic`, `instagram_content_publish`,
     `instagram_manage_comments`, `pages_show_list`, `pages_read_engagement` (bei Business-Manager-Rolle zusätzlich `ads_management`, `ads_read`);
   - oder mit **Instagram Login** (`graph.instagram.com`): `instagram_business_basic`, `instagram_business_content_publish`,
     `instagram_business_manage_comments`.
   - DMs (`instagram_business_manage_messages` / `instagram_manage_messages`) **nicht** anfragen – kommt später mit eigener App-Prüfung.
4. **Langlebiges Token holen:**
   - Facebook Login: im *Graph API Explorer* die App wählen, Rechte aus Punkt 3 erteilen → kurzlebiges User-Token →
     über `oauth/access_token?grant_type=fb_exchange_token` (oder den *Access Token Debugger* → „Extend“) in ein langlebiges tauschen →
     `GET /me/accounts` liefert das **Seiten-Token** (läuft nicht ab) → `GET /{page-id}?fields=instagram_business_account` liefert die **Konto-ID**.
   - Instagram Login: im App-Dashboard (Instagram → API-Einrichtung) das Konto hinzufügen und das Token erzeugen (60 Tage, wird automatisch erneuert);
     die Konto-ID steht dort ebenfalls.
5. **Auf dem Server eintragen** (nie in Chat, Git oder die Webseite):
   ```
   ghostnode instagram schluessel     # öffentlichen Schlüssel bei GitHub → instagramm-bridge → Settings → Deploy keys → Add (nur Lesen)
   ghostnode instagram update         # ohne Signaturschlüssel einmalig von Hand: ghostnode instagram update --unsigned
   ghostnode instagram zugang         # Anmeldung (graph.facebook.com), Konto-ID, Art (page), App-ID, App-Geheimnis, Token – unsichtbar
   ghostnode instagram status
   ```
   Gespeichert wird nur in `/etc/ghostnode/instagram.env` (0640 root:ghostnode). Der Admin zeigt nur „Token gültig bis …“.
6. Im Admin **📸 Instagram → Einstellungen**: öffentliche Adresse der Webseite (`https://ghostnode-labs.dev`), Tagesgrenze,
   Auto-Post je Projekt; die Rolle, die posten darf, bekommt das Recht „Instagram (optionales Modul) …“ (`instagram.manage`).

## Offen / später
- Direktnachrichten (braucht App-Prüfung + Webhooks bei Meta).
- Webhooks für neue Kommentare statt Abfrage beim Öffnen der Seite.
- Videos/Reels (heute nur Bilder als JPEG).

## Geplant für 9.6 (Start Freitag, 2026-12-04)

- **Nexus Pulse – Subreddits frei wählbar** (Besitzerin, 2026-12-01): Liste in der Zentrale statt der festen `NP_SUBS` (Name prüfen
  `^[A-Za-z0-9_]{2,21}$`, Kennzeichen „18+“ je Subreddit → nur mit Nexus-Konto + Verified 18+ wie heute r/VRchatERP), App-Schnittstelle
  `nexuspulse.php?a=subs` liefert die Liste; Nexus Web, Widget und Web-API nutzen dieselbe Liste. Ohne Reddit-Schlüssel weiter über Open RSS
  (`OPENRSS_TOKEN`), mit Schlüssel über die offizielle API.
- **Reddit → Discord:** öffentlicher RSS-Ausgang der Webseite für jugendfreie Subreddits (z. B. `nexuspulse.php?rss=vrchat`, aus dem
  10-Minuten-Zwischenspeicher, nie 18+). Der Bot kann RSS-Auto-Posts schon (Dashboard → Auto-Posts → RSS) – nur Adresse eintragen,
  optional eine Vorlage „Reddit über GhostNode“ im Bot-Dashboard.
- Mit Tests (Mocks, SQLite + MySQL).

## Pelican: Nutzer-Grenzen automatisch aus den Webseiten-Rollen (Besitzerin, 2026-12-01)
- Plugin „User Creatable Servers“ (Tabelle der Nutzer-Grenzen) per Agent-Abgleich aus den GhostNode-Rollen füllen (vorher Datenmodell + Lizenz des Plugins prüfen).
- Grenzen je Person (Summe über alle eigenen Server; Server: 16 Kerne, 64 GB RAM – ca. 20 GB bleiben für Webseite, Datenbank, Mastodon, Mail, Voice):
  | Rolle | Server | CPU | RAM | Festplatte |
  |---|---|---|---|---|
  | RootAdmin/Besitzerin, „GhostNode Admin“ | unbegrenzt | unbegrenzt | unbegrenzt | unbegrenzt |
  | Redakteure | 5 | 600 % (6 Kerne) | 16 GB | 120 GB |
  | Supporter | 2 | 300 % (3 Kerne) | 8 GB | 50 GB |
  | Mitglied (mit panel.access) | 1 | 200 % (2 Kerne) | 4 GB | 20 GB |
  Bei mehreren Rollen gilt die höchste Stufe. Festplatten-Werte an den freien Platz des Servers anpassen (ghostnode check zeigt ihn).
- Werte je Rolle in der Zentrale einstellbar; von Hand als „manuell“ markierte Einträge bleiben.
- Wird `panel.access` entzogen (oder Person gebannt): alle Server der Person im Panel **suspendieren** (nicht löschen), beim Zurückgeben wieder freigeben; Protokoll.

## Admin-Postfach und Systemadressen (Besitzerin, 2026-12-01)
- **Eingang** `contact@`, `admin@`, `mail@` (dazu Pflicht-Adressen `postmaster@` und `abuse@`, DMARC-Berichte) → gemeinsames **Admin-Postfach** im Postfach der Webseite (eigener Ordner/Umschalter „🛡️ Admin-Postfach“), sichtbar nur mit neuem Recht `mail.admin`; Antworten gehen mit der Adresse raus, an die geschrieben wurde; wer was gelesen/beantwortet hat, steht dabei.
- **Ausgang** aller System-Mails (Webseite, Panel, Mastodon, Bestätigungen, Passwort-Links, Benachrichtigungen) über `no-reply@<domain>`; Mails an no-reply werden mit kurzer Antwort „Bitte an contact@… schreiben“ abgelehnt bzw. ins Admin-Postfach umgeleitet (Einstellung).
- Diese Namen sind für Benutzernamen gesperrt (kein Konto „admin“ bekommt admin@).
- Tests auf SQLite + MySQL, Root-Script-Tests (Empfängerkarte).

## Mail-Programme (Thunderbird, Outlook, Handy) – IMAP/POP3/SMTP (Besitzerin, 2026-12-01)
- Heute: Mails liegen nur in der Webseiten-Datenbank (Postfach im Browser); es gibt keinen IMAP/POP3-Server und kein SMTP-Senden mit Anmeldung.
- Plan: Dovecot (IMAP 993, POP3 995, nur TLS) + Postfix-Submission (587 STARTTLS / 465 TLS) mit Anmeldung über **App-Passwörter** aus der Webseite (nie das Webseiten-Passwort, 2FA bleibt gültig); Speicherung als Maildir, die Webseite liest/schreibt dasselbe Maildir (oder Dovecot-Anbindung) – Entwurf vor dem Bau prüfen (Migration vorhandener Mails, Speichergrenzen, Filter/Sieve, Spam-Ordner).
- Anzeige im Postfach: Karte „📱 Mail-Programm einrichten“ mit Server, Ports, Verschlüsselung, Benutzername, Knopf „App-Passwort erstellen“, Autoconfig/Autodiscover (Thunderbird `autoconfig.<domain>`, Outlook `autodiscover`, Apple .mobileconfig) und QR-Code fürs Handy.
- Firewall: 993, 995, 587, 465 als System-Ports.
- **Webmailer** (Besitzerin, 2026-12-01): Roundcube (GPL-3.0-or-later, eigenständiges Programm – Lizenz und Version festhalten, Prüfsumme/Signatur wie bei phpMyAdmin) unter `https://mail.<domain>/`, Anmeldung über „Mit GhostNode anmelden“ (OIDC → Dovecot per XOAUTH2/OAUTHBEARER, kein Passwort nötig), GhostNode-Look als eigenes Skin-CSS (Warm-Theme optional), Recht `mail.webmail`. Das Postfach der Webseite bleibt als schnelle Übersicht und liest dieselben Mails (IMAP), Admin-Postfach als geteilter Ordner. Eigener Befehl `ghostnode mail webmail [status|an|aus|update]`, Backup über den vorhandenen Hook.

## Mailcow statt eigenem Mail-Stack (Besitzerin, 2026-12-04: „ja“)
- **Ziel:** mailcow-dockerized (GPL-3.0, feste Version + Commit-SHA) als eigene Rolle `ghostnode mailcow install|status|update|umschalten|zurueck|sync|remove`,
  gebaut wie Mastodon (Docker, Backup-Hook `/etc/ghostnode/backup.d/`, Geheimnisse nur in `/etc/ghostnode/mailcow.env`).
- Mailcow-eigenes nginx nur auf 127.0.0.1, davor unser nginx (`mail.<domain>`, Zertifikate von uns, `SKIP_LETS_ENCRYPT`), Ports 25/465/587/993/995/4190
  gehören nach dem Umschalten Mailcow; Firewall-System-Ports bleiben.
- **Sicherer Umstieg in Stufen:** (1) Installation parallel mit Mail-Ports nur auf 127.0.0.1, (2) Domains, Postfächer, Aliase, DKIM-Schlüssel und alte Mails
  (Maildir `/var/vmail` + Webseiten-Postfach) übernehmen, (3) `ghostnode mailcow umschalten` stoppt unser Postfix/Dovecot und gibt Mailcow die Ports,
  (4) `ghostnode mailcow zurueck` stellt den alten Stand wieder her. Vorher immer `ghostnode backup`. Altes System bleibt bis zur Bestätigung installiert.
- **Konten:** Postfächer automatisch aus den Webseiten-Konten (Mailcow-API, Agent-Abgleich; Recht `mail.webmail`/`mail.send` → Postfach aktiv,
  Bann oder Rechte-Entzug → Postfach gesperrt, nie gelöscht), Anmeldung „Mit GhostNode“ (Mailcow-OIDC-Identity-Provider), App-Passwörter über Mailcow,
  Profilbild aus GhostNode, reservierte Namen (admin, contact, mail, postmaster, abuse, no-reply, hostmaster, webmaster, root, security) für Benutzernamen gesperrt.
- **Admin-Postfach in Mailcow:** gemeinsames Postfach für `contact@`, `admin@`, `mail@`, `postmaster@`, `abuse@` (+ DMARC-Berichte), Zugriff für alle mit
  Recht `mail.admin` (Mailcow-Freigabe/ACL, beim Abgleich gesetzt). Ausgang aller System-Mails (Webseite, Panel, Mastodon) über `no-reply@` per Submission;
  Mails an no-reply bekommen eine kurze automatische Antwort „Bitte an contact@… schreiben“.
- **Webseite:** Postfach der Webseite liest/schreibt über IMAP/SMTP von Mailcow (Dovecot-Master-Benutzer aus `/etc/ghostnode`), Zentrale-Karte „✉️ Mail“
  mit Status, Link zur Mailcow-Admin-Oberfläche (nur Recht `mail.admin`) und SOGo (Kalender/Kontakte), Anleitung für Mail-Programme (CalDAV/CardDAV dazu).
- Roundcube/eigener Dovecot werden nach erfolgreichem Umstieg abgeschaltet (Code bleibt bis 9.7 für `zurueck`).
- Tests: Root-Script-Suite `mailcow` (Mocks für docker/curl/API), PHP-Tests SQLite + MySQL.
- **Stand (2026-12-04, gebaut – Einrichten und Umschalten auf dem Server stehen aus):**
  - Root-Script, Block „gn-mailcow“: `ghostnode mailcow status|install|update|sync|import|umschalten|zurueck|logs|remove`, feste Version
    **2026-11b** + Commit `4721f2e7…` (fail closed), `ghostnode update` hält es aktuell, `ghostnode check` prüft es. Stufen wie oben;
    `umschalten` verlangt ein Backup ≤ 6 h, Zertifikat und erreichbare API und rollt bei belegten Ports oder Startfehler sofort zurück.
    Solange Mailcow die Ports hält, ruht der eigene Stack (kein Update/Befehl startet ihn wieder). Mail-Ports nur über IPv4
    (Schutz vor offenem Relay über IPv6), API nur lokal, Start-Passwort der Verwaltung wird sofort ersetzt.
  - Webseite: `inc/modules/mailcow.php` (Abgleich über die Mailcow-API als Aufgabe alle 5 min, IMAP/SMTP-Übersicht über den
    Dovecot-Master-Benutzer, Dienst-App „mailcow“ für OIDC mit `email` = Postfach-Adresse und `picture` falls vorhanden),
    `tools/mailcow.php`, Karte „✉️ Mail“ (`inc/admin/mailcow_card.php`, Zentrale → Mein Konto), Recht `mail.admin`, reservierte
    Benutzernamen (`USERNAME_RESERVED`, `inc/core/auth.php`), Migration 9 (`mailcow_box`, `mailcow_imap`).
  - **Entscheidungen (bitte bestätigen):** (1) Aktive Konten **ohne** `mail.webmail`/`mail.send` bekommen ein Postfach „nur Empfang,
    Anmeldung gesperrt“, damit Mails von Panel und Mastodon weiter ankommen (heute hat jedes Konto das Postfach der Webseite);
    streng nach Rechten: Einstellung `mailcow_scope` = `rechte`. (2) Das Postfach der Webseite bleibt eine **Übersicht mit Abgleich**
    (holt per IMAP, spiegelt gelesen/Papierkorb zurück) statt eines vollständigen IMAP-Clients – eigene Ordner und Filter der Webseite
    gelten nur dort. (3) Admin-Postfach als Mailcow-Postfach-Gruppe (IMAP-Freigabe + Senden als), Hauptadresse `contact@`.
    (4) Mail nur über IPv4 – kein AAAA für `mail.<domain>`.
  - **Offen:** Probelauf auf dem echten Server (Docker/Mailcow/doveadm wurden nur mit Attrappen getestet), „wer hat was gelesen/
    beantwortet“ im Admin-Postfach (in Mailcow nur über gemeinsame IMAP-Kennzeichen), Server-Karte im Admin → Server, Profilbild-Modul
    (der Claim `picture` nutzt bis dahin das Bild aus dem Furry Hub), Roundcube/Dovecot-Code entfernen (9.7, nach Bestätigung).
    Einzelheiten und Schritte: `server/ROOTSERVER.md` → „Mailcow“.

## Profilbilder überall (Besitzerin, 2026-12-01)
- Ein Profilbild je GhostNode-Konto auf der Webseite (Upload, zuschneiden, 512×512 WebP/PNG, Bildprüfung + Metadaten entfernen; Alternativen: Fursona-Bild aus dem Furry Hub, VRChat-Bild, Discord-Bild, Geistling-Standardbild in Rollenfarbe). Nie 18+ (öffentlich sichtbar).
- Weitergabe per OIDC-Claim `picture` und Abgleich: Mastodon (Avatar beim SSO-Login/Abgleich setzen – **GhostNode ist die einzige Quelle**: in Mastodon/Pelican selbst geänderte Bilder werden beim nächsten Abgleich wieder durch das GhostNode-Bild ersetzt, Besitzerin 2026-12-01), Pelican (Avatar-Anbieter/Plugin statt Gravatar), Roundcube (eigenes Kontaktbild), Postfach/Nexus Web/Zentrale/Menü, Discord-Dashboard, VRC Nexus App (Community-Profil).
- Moderation: melden + entfernen durch Moderation, Wechsel-Grenze, Protokoll.
- **Stand (2026-12-04, gebaut):** Upload mit Zuschnitt in „Mein Bereich → 🖼 Profilbild“ (`inc/modules/avatar.php`, `avatar.php`), Quellen Fursona/Discord/VRChat/Geistling,
  OIDC-Claim `picture`, überall auf der Seite (Menü, Zentrale, Benutzerlisten, Postfach, Profilseiten, Nexus Web), `avatar_url` in `nexusacct.php?a=me`, `api.php?r=me`,
  presence und Nexus-Community; Moderation (Recht `avatars.moderate`, Admin → 🖼 Profilbilder); Abgleich `ghostnode avatare` (Block „gn-avatar“): Mastodon
  (UpdateAccountService) + Panel-Plugin `ghostnode-avatars`. Roundcube: bewusst nicht (kein Konto-Bild). Offen: VRC-Nexus-App liest `avatar_url` (anderes Repo), Discord-Dashboard.

## Backups: mehrere Cloud-Ziele (Besitzerin, 2026-12-01)
- `ghostnode cloud` mit mehreren Zielen gleichzeitig (z. B. Google Drive mit eigenem client_id/`drive.file` UND Hetzner Object Storage S3), je Ziel eigene Einstellungen (Ordner/Bucket, Anzahl, Bandbreite), eigener Status und eigene Warnung; ein Fehler bei einem Ziel blockiert die anderen nicht.
- Befehle: `ghostnode cloud ziele` (Liste), `cloud einrichten [name]`, `cloud test|jetzt|liste [name]`, `cloud an|aus [name]`; bestehende Einrichtung wird beim Update als Ziel „1“ übernommen (keine Neueinrichtung nötig).
- Zentrale → Server → Backups: Tabelle je Ziel (Typ, letzter Erfolg, Anzahl, Größe), Hinweis auf Object Lock bei S3.
- Hinweis in der Doku: rclone-Standard-client_id für Google Drive wird 2026 abgeschaltet → eigener Client (Desktop-App, Bereich drive.file, App veröffentlicht).
- **Stand (2026-12-04, gebaut + mit Mocks getestet – Übernahme auf dem Server steht aus):** je Ziel `/etc/ghostnode/cloud.d/<name>.conf` +
  `/var/lib/ghostnode/cloud.d/<name>.status` (mit Gesamtgröße, Object-Lock-Tagen, Art des Drive-Clients); jedes Ziel in eigener Subshell,
  Gesamtcode = höchster; `cloud.conf` wird automatisch Ziel „1“ (alte Datei bleibt als `cloud.conf.vor-9.6`); Befehle
  `ghostnode cloud ziele | status [name] | einrichten [name] | test|jetzt|liste [name] | an|aus [name] | entfernen NAME` (entfernen nur im
  Terminal, mit Bestätigung, nur umbenennen); S3 Object Lock: Aufräumen löscht nie jünger als Sperrtage + 1 oder bei unbekanntem Alter;
  Warnung bei Drive mit rclone-Standard-client_id (Wert wird nie gezeigt); Agent schickt `targets` (alte Felder bleiben), Backup-Aktion 2 h;
  Zentrale-Karte als Tabelle je Ziel mit Object-Lock-Hinweis; Doku `server/ROOTSERVER.md` → „Cloud-Kopie der Backups“ (Storage Box Port 23 +
  `ssh-copy-id -p 23 -s`, eigener Drive-Client mit `drive.file`, Lebenszyklus-Regel für Versionen, Provider „Hetzner“, sonst „Other“).
  Tests: `tools/tests/cloud_root_test.sh`, `tools/tests/cloud_card_test.php`.
- **Stand (2026-12-01, gebaut – Einschalten auf dem Server steht aus):** `ghostnode mail programme an` (Dovecot 2.3 und 2.4 – Ubuntu 26.04 –, Maildir `/var/vmail/u<ID>`, Zustellung
  als **Kopie** per LMTP zusätzlich zum Postfach der Webseite, App-Passwörter über `mailauth.php`, Submission 587/465 mit Absender-Bindung und gemeinsamer
  Tagesgrenze, Karte „📱 Mail-Programm einrichten“, Autoconfig/Autodiscover/.mobileconfig, Ports als System-Ports) und `ghostnode mail webmail an`
  (Roundcube 1.7.7 mit Prüfsumme + Signatur, „Mit GhostNode anmelden“ über ein 12-h-Sitzungspasswort statt XOAUTH2, Recht `mail.webmail`).
  Offen: gemeinsame Ablage (Webseite liest dasselbe Maildir per IMAP), Übernahme alter Mails ins Maildir, Admin-Postfach als geteilter Ordner,
  QR-Code fürs Handy. Einzelheiten: `server/ROOTSERVER.md` → „Mail-Programme und Webmail“.

## Entscheidungen Mastodon & Bann (Besitzerin, 2026-12-04)
- **Gebannte/gesperrte Personen in Mastodon:** Mastodon-Daten werden **30 Tage nach Bann bzw. Sperre** gelöscht (Mastodons eigener Ablauf über `Account#suspend!`, Löschauftrag bleibt bestehen). Wird der Bann vorher aufgehoben, wird das Konto entsperrt und nichts geht verloren; danach ist eine Wiederherstellung in Mastodon nicht mehr möglich (die Webseiten-Daten bleiben). In der Bann-Maske steht dazu ein Hinweis. **In der Zentrale einstellbar** (Besitzerin, 2026-12-04): Frist in Tagen (Vorgabe 30, 0 = nie automatisch löschen); umgesetzt über einen eigenen Löschzeitpunkt im Bann-Abgleich (Mastodons fester Löschauftrag wird beim Sperren entfernt, die Löschung startet der Abgleich nach Ablauf der eingestellten Frist), Änderungen im Protokoll.
- **Altersfrage statt Verified 18+ für Mastodon:** Ja/Nein vor dem ersten Login; Nein → Konto dauerhaft ohne Mastodon, IP (nur HMAC) 90 Tage gesperrt, Dauer einstellbar.
- **IFTAS-Sperrliste:** Import wird gebaut und ist **direkt an** (Besitzerin, 2026-12-04); Quelle, Abrufdatum und der offene Lizenzhinweis werden dokumentiert; Ein/Aus und Quelle in der Zentrale, von Hand gesetzte Sperren bleiben unberührt. **Die IFTAS-Liste ist in Mastodon bereits von Hand importiert** (Besitzerin, 2026-12-04): Der automatische Import legt nichts doppelt an; beim ersten Lauf werden vorhandene Sperren, die genau einem Eintrag der aktuellen IFTAS-Liste entsprechen, als „von IFTAS verwaltet“ übernommen (nur im eigenen Zustand vermerkt, Mastodon bleibt unverändert). Danach kommen neue IFTAS-Einträge dazu; Domains, die IFTAS streicht, werden nur aufgehoben, wenn sie von IFTAS verwaltet sind. Alle anderen Sperren gelten als von Hand gesetzt und bleiben.
- **Temporäre Sperren** (Besitzerin, 2026-12-04): Neben dem dauerhaften Bann gibt es zeitlich begrenzte Sperren mit festen Dauern
  (1 Stunde, 24 Stunden, 3 Tage, 7 Tage, 30 Tage) oder eigenem Enddatum; sie laufen automatisch ab (Aufgabe + Prüfung beim Login), die Person
  sieht Grund und Ende, verlängern/verkürzen/sofort aufheben in der Zentrale, alles im Protokoll. Gilt für dieselben Dienste wie der Bann.
  Die Null-Toleranz-Gründe sind immer dauerhaft; Bann-Umgehung macht eine temporäre Sperre dauerhaft.
  **Mastodon-Löschfrist gilt nur für dauerhafte Banne** – bei temporären Sperren wird das Mastodon-Konto nur gesperrt und nach Ablauf
  wieder freigegeben, es wird nie etwas gelöscht (sonst gingen bei langen Sperren Daten verloren). Wird eine Sperre dauerhaft, beginnt die Frist ab dann.
- **Stand (2026-12-04, gebaut – Bot-Aktion `ban` und Mastodon-Hooks stehen aus):** Migration 10 (`bans`, `ban_links`, `ban_log`, `ban_jobs`),
  Recht `bans.manage`, Modul `inc/modules/bans.php`, Zentrale „🚫 Banne“ unter „Benutzer & Rechte“ (`inc/admin/bans_tab.php`), Seite `bann.php`
  (Grund, Ende, Einspruch einmal in 30 Tagen – nach Anmeldung mit richtigem Passwort). Bann je Person mit verknüpften Konten (Webseite, Zweitkonten,
  Discord-ID automatisch vom Konto, VRChat-/Nexus-ID); dauerhaft oder zeitlich (1 h, 24 h, 3 d, 7 d, 30 d, eigenes Ende); vier Null-Toleranz-Gründe
  der Besitzerin (Diskriminierung, Extremismus in jeder Form, Sexualisierung von Minderjährigen, Betrug/Scam) immer dauerhaft; Zweitkonto verknüpfen =
  Umgehung → dauerhaft. Wirkung: `active = 0` + Sitzungen beendet, OAuth/OIDC-Tokens widerrufen, eigene API-Schlüssel/App-Tokens blockiert (nicht
  gelöscht), offene Voice-Tokens zu, OIDC verweigert gebannte Konten (`oidc_user_allowed`), Nexus `banned` + Geräte weg, Discord-Auftrag `ban` an den Bot
  (Warteschlange mit Wiederholung, Aufgabe „bans“ jede Minute), Mastodon-Aufträge `suspend` (mit Löschdatum) / `unsuspend` für das Root-Script (Block „gn-bann“,
  `ghostnode bann status|sync`, Agent jede Minute, `tools/bans.php export|ack`; Hooks `mstdn_account_suspend SUB GRUND YYYY-MM-DD|nie`,
  `mstdn_account_unsuspend SUB` aus dem Mastodon-Block, nur mit `declare -F`; gelöscht wird dort von `mstdn_account_delete_due`). Löschfrist in der
  Zentrale (Vorgabe 30, 0 = nie), nur für dauerhafte Banne, ab „dauerhaft seit“; ändert sich die Frist oder wird eine Sperre dauerhaft, geht `suspend`
  mit dem neuen Datum erneut raus (der Hook aktualisiert dann nur das Datum). Aufheben stellt alles wieder her außer Beweisen; Ablauf über Aufgabe + Prüfung beim Login.
  Geschützt: Besitzerin, man selbst, Admins nur durch Admins; gebannte Konten lassen sich nicht über „👥 Benutzer“ wieder aktivieren.
  Tests: `tools/tests/bans_test.php` (SQLite + MySQL), `tools/tests/bann_root_test.sh`.

**Stand Mastodon (Umsetzung, 2026-12-04, Branch `work/mastodon96`):** gebaut – Rollen-Abgleich (`social.moderate`, `mstdn_role_map`, Agent jede Minute, nur verknüpfte Konten, nie letzter Owner), Altersfrage mit HMAC-IP-Sperre (`inc/modules/mstdn.php`, Hook in `oauth.php`, Karte im Server-Bereich, Audit-Log), nginx sperrt Selbst-Registrierung, IFTAS-Import (`ghostnode mastodon sperrliste`, an, Übernahme des Handimports, Probelauf), Hooks `mstdn_account_suspend|unsuspend` (+ Löschfrist `mstdn_account_delete_due`), Datenschutz-Zeile, ROOTSERVER.md. Tests: `tools/tests/mstdn_test.php` (SQLite + MySQL), `tools/tests/mastodon_root_test.sh`. Offen: IFTAS-Lizenz; echte Mastodon-Läufe (Ruby nur gegen Nachbauten getestet: `DomainBlockWorker`, `UnblockDomainService`, `Account#suspend!`, `Admin::AccountDeletionWorker` am echten v4.7.6 prüfen); Bann-Sync (anderer Agent) ruft die Hooks.

## Logs erweitert + an Discord senden (Besitzerin, 2026-12-04)
- **Mehr Protokolle:** Bann/Sperren (setzen, ändern, ablaufen, aufheben, Umgehung), Mastodon (Rollen-Abgleich, Altersfrage, IP-Sperren, IFTAS-Import),
  Mail/Mailcow (Postfach gesperrt/freigegeben, Admin-Postfach-Zugriff), Panel (Server suspendiert/freigegeben, Grenzen), Firewall (Ports auf/zu),
  Backups (Erfolg/Fehler je Ziel), Anmeldungen (fehlgeschlagen, 2FA, neue Geräte), Profilbilder (gemeldet/entfernt), GhostSocial API (Fehler, Grauzonen-Zugriffe).
  Einheitliches Format: Zeit, Bereich, Aktion, wer, Ziel, Ergebnis; nie Passwörter, Schlüssel, Mail-Inhalte oder volle IPs.
- **Zwei getrennte Ströme:**
  - **Audit-Log** (wer hat was in der Verwaltung getan – Rechte, Rollen, Banne, Einstellungen, Freigaben): eigene Ansicht in der Zentrale,
    unveränderlich (nur anhängen), eigener Discord-Kanal.
  - **Betriebs-/Ereignis-Log** (System, Dienste, Sicherheit, Fehler): eigene Ansicht mit Filtern, eigener Discord-Kanal (oder je Bereich ein Kanal).
- **Senden über den Bot:** signierter Aufruf Webseite → Bot (vorhandener `botlink_call`, Schlüssel `siteapi-v1`), neue Aktion `log`;
  in der Zentrale je Strom und Bereich: Kanal, Ein/Aus, Mindest-Stufe (Info/Warnung/Fehler), Sammeln (sofort oder alle N Minuten als Zusammenfassung).
  Warteschlange mit Wiederholung, wenn der Bot nicht erreichbar ist; 🔞-Ereignisse nur als „🔞 ***“ ohne Einzelheiten und nur in einen Kanal mit 18+-Freigabe.
  Bot-Seite (node_discord): Aktion `log` → Embed in den gewählten Kanal, eigene Tests; kommt mit dem Bot-Umbau.
- **Stand (2026-12-04, Webseite gebaut – Bot-Aktion `log` steht aus):** `inc/core/logs.php`: Ereignis-Log `event_log` (jeder bisherige `audit()`-Aufruf
  landet zusätzlich dort, Bereich aus dem Text abgeleitet) und Audit-Log `admin_audit` (Verwaltungs-Aktionen in `admin.php` außer „Mein Konto“ +
  `log_admin()`; nur anhängen, SHA-256-Kette, Prüfung in der Ansicht; Anhängen atomar: GET_LOCK bzw. BEGIN IMMEDIATE + UNIQUE `prev_hash` mit Wiederholung). Das alte `audit_log` bleibt unverändert (alte Einträge gehen nicht verloren).
  Nie im Log: Passwörter/Schlüssel (maskiert), Mail-Adressen gekürzt, IPs gekürzt (a.b.c.x, IPv6 /48). Zentrale: „📋 Ereignis-Log“, „🧾 Audit-Log“
  (Filter: Suche, Bereich, Stufe, Ergebnis, Person, Zeitraum) und „📣 Logs → Discord“ (je Strom und Bereich Kanal, an/aus, Mindest-Stufe, sofort oder
  alle 5/15/60/1440 min; 18+-Kanal). Warteschlange `log_outbox` (Aufgabe „logs“ jede Minute, Wiederholung bis 1 h Abstand, nach 3 Tagen aufgegeben);
  🔞-Ereignisse nur als „🔞 ***“ und nur in den 18+-Kanal. Noch nicht an jede Stelle eigene `log_event()`-Aufrufe (Mastodon-Rollen, IFTAS, Firewall,
  Backups je Ziel …) – die laufen bis dahin über ihre bestehenden `audit()`-Aufrufe ins Ereignis-Log.

## Stand: Wegwerf-Mails und Status-Seite (2026-12-04, Branch work/status96)
- **Wegwerf-Mails: fertig.** Liste `inc/data/disposable-domains.txt` (CC0, Quelle in `docs/third-party.md`), `inc/modules/disposable.php`, Haken bei Registrierung / E-Mail ändern / Discord-Anmeldung, Zentrale → Benutzer & Rechte → 🚫 Wegwerf-Mails (Recht users.manage), Hinweis-Symbol in der Benutzerliste. Test `tools/tests/disposable_test.php` (SQLite + MySQL).
- **Status-Seite: fertig.** `status.php` neu (90-Tage-Balken je Dienst mit Form + Farbe, up/langsam/gestört, Hinweise, Banner für Teilausfall, 4-Spalten-Raster), `?format=json` (alt: `?api=1`), Zentrale → System & Sicherheit → 🩺 Status-Hinweise (Recht `status.manage`, erbt von `system.manage`, protokolliert). Lavalink bleibt draußen, Mumble fest Port 64738. Test `tools/tests/status96_test.php` (SQLite + MySQL).
- Offen: Texte in Zentrale (Tab-Namen, Formulare) sind nicht im Wörterbuch; Server-Agent-Stand weiterhin nur aus `/var/lib/ghostnode/status.json`.
