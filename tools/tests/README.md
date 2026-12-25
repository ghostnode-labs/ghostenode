# Tests für die Nexus-Schnittstellen (nexusacct.php, nexuscomm.php)

Nur mit Testdaten – kein echtes VRChat-Konto. Ablauf (Node 22 + PHP 8 mit sodium und pdo_sqlite):

```bash
# 1. VRChat-Mock aus dem App-Repo (ghostnode-labs/vrc_nexus): apps/vrc-nexus/tests/ui/mock-vrchat.js
node mock-vrchat.js 8792 &
# 2. Testkopie der Webseite einrichten (Dienst-Konto zeigt auf den Mock) – NIE auf dem echten Server ausführen
php tools/tests/nexus_test_setup.php
# 3. Test-Schlüssel erzeugen und Server mit zusätzlichem Test-Schlüssel starten
node tools/tests/nexus_test_keys.js > /tmp/nexus-keys.json
NEXUS_WARN_TEST_PUBKEY=$(node -e "console.log(require('/tmp/nexus-keys.json').pub)") php -S 127.0.0.1:8902 &
# 4. Test (erwartet keys.json im angegebenen Ordner)
cp /tmp/nexus-keys.json /tmp/keys.json && node tools/tests/nexus_community_test.js /tmp
```

## VRChat-Poster (poster.php, p.php)

Nur in einer **Testkopie** der Webseite ausführen (legt Testrollen/-benutzer an und schreibt `assets/poster-test-t3.png`). Braucht PHP 8 mit GD, pdo_sqlite und cURL sowie Node 22 mit Playwright.

```bash
php tools/tests/poster_test_setup.php
PHP_CLI_SERVER_WORKERS=4 PS_ALLOW_LOCAL=1 PS_FTP_NOW=1 php -S 127.0.0.1:8910 &
node tools/tests/poster_test.js        # optional: SHOT_DIR=/ordner für Screenshots
```

`PS_ALLOW_LOCAL=1` erlaubt Bildlinks auf 127.0.0.1 (nur Test), `PS_FTP_NOW=1` übernimmt FTP-Dateien ohne 20-s-Wartezeit. Geprüft werden u. a. Rechte (Gast, ohne Recht, Ansehen, Hochladen, Bearbeiten, Verwalten, Freigaben je Slot und je Bild), Upload mit Duplikat-Erkennung, Poster-URL inkl. Zielgröße, URL-Änderung, Bildlink, FTP-Eingang, Token-Schnittstelle, Rotation/Zeitplan und Schutz gegen fremde Herkunft.

### Poster 2.0 (9.3: Zeitplan-Kalender, Statistik, Gruppen-Freigaben)

Reine PHP-Tests mit Testdaten (Wegwerf-Datenordner, Test-Clubs/-Konten, kein echtes VRChat); starten kurz einen eingebauten PHP-Server für `poster.php` und `p.php`:

```bash
php tools/tests/poster2_test.php                # SQLite
php my.php tools/tests/poster2_test.php         # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden Migration 2 (`hits.vrc`, `hits_idx`, `slot_group_acl`), Zähler ohne IP/Benutzer-Agent (ein Upsert je Zähler, VRChat am Programm-Kennzeichen erkannt, `?i=N` getrennt),
Statistik (30 Tage lückenlos, nur Slots mit „Bearbeiten“), Gruppen-Freigaben (Rolle, Nexus-Club über das VRChat-Konto, nie 18+-Clubs, nie „Verwalten“, Admin-Schalter, fremde Herkunft),
Upload über eine Gruppe bleibt inaktiv bis zur Freischaltung, Zeitplan-Konflikte je Modus, Einplanen (Rechte je Bild, Ende nach Anfang), Aufräumen alter `?i=N`-Zähler (> 90 Tage) und dass `p.php` unverändert ausliefert.

## Webseite 9.0 (Dashboard, neue Widgets, Prozessanzeige, Releases)

Reine PHP-Tests mit Mocks (Mock-`/proc`, Mock-GitHub), legen einen Wegwerf-Datenordner an – kein Netz, keine echten Konten:

```bash
php tools/tests/site9_test.php                  # SQLite
php my.php tools/tests/site9_test.php           # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

## Nexus-Privat-Chat (nexuschat.php, Protokoll-Aushandlung nexus-v1 / signal-v1)

Reine PHP-Tests mit Testschlüsseln (keine echten Konten); starten kurz einen eingebauten PHP-Server auf einem freien Port:

```bash
php tools/tests/nexuschat_test.php              # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/nexuschat_test.php       # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden Migration 21 (neue Spalten/Tabellen), alte Clients (ohne `protos`) unverändert, Bindung der libsignal-Identität an `ik_sig`,
Einmal-EC- und Einmal-Kyber-Schlüssel (verbraucht, danach Kyber-Last-Resort), Zähler zum Nachlegen, Rückfall bei fehlerhaftem signal-v1-Teil und Entfernen.

## Nexus-Lizenzen / Tags (nexuslic.php, 8.4: automatische Zustellung über `a=mine`)

Reine PHP-Tests mit einem Wegwerf-Ed25519-Testschlüssel (keine echten Konten, nie der Besitzer-Schlüssel); starten kurz einen eingebauten PHP-Server auf einem freien Port:

```bash
php tools/tests/nexuslic_test.php               # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/nexuslic_test.php        # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden Migration 2 (Spalte `token` in `lic_keys`), dass beim Abgleich nur echt unterschriebene, passende Schlüssel ohne Moderator-Rolle gespeichert werden,
dass `mine` nur Schlüssel der eigenen VRChat-ID liefert (fremde ID bekommt nichts, auch nicht bei falsch abgelegten Einträgen), 401 bei ungültigem/unbekanntem/gesperrtem Konto-Token,
Entziehen, `sync` nur für die Besitzerin, Profil-Tags ohne Besitzer-Abzeichen aus Schlüsseln und das Rate-Limit.

## Zweites Stream-Deck-Plugin (nexusdeck.php, inc/modules/sdadult.php)

Reine PHP-Tests mit Testkonten (kein echtes VRChat-Konto); starten kurz einen eingebauten PHP-Server, die Anmeldung läuft über einen Haken im Wegwerf-Router:

```bash
php tools/tests/sdadult_test.php                # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/sdadult_test.php         # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden: Paket aus der Quelle (ZipArchive, eigener ZIP-Schreiber, vorgebautes Paket) ist ein gültiges `.streamDeckPlugin` (ein `*.sdPlugin`-Ordner, Manifest, Bilder in beiden Größen, Neo-Layout),
Sperre der Quelle per `.htaccess`, kein Link auf öffentlichen Seiten, 403 ohne Anmeldung / ohne Nexus-Web-Recht / ohne VRChat / ohne Verified 18+ / mit NSFW aus, 200 + gültiges Paket mit Freigabe,
Zähler ohne Benutzer/IP und das Rate-Limit (429). Die Quelle kommt aus dem App-Repo: `node apps/vrc-nexus/streamdeck-adult/tools/sync-web.js <Pfad zu dieser Arbeitskopie>`.

## VIP-Listen (vip.php, kofi.php, Admin → VIP-Listen, inc/modules/vip.php)

Reine PHP-Tests mit Mocks (kein echtes Ko-fi, kein echtes GitHub – der Gist-Aufruf läuft über `$GLOBALS['__vip_http']`); starten kurz einen eingebauten PHP-Server auf einem freien Port:

```bash
php tools/tests/vip_test.php                    # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/vip_test.php             # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden Migration 1 (Tabellen `vip_lists`, `vip_entries`, `vip_kofi_seen`), Textformat `GRUPPE|Name` und `fmt=names`, Gruppenfilter, Ablauf und „erst prüfen“,
keine Notizen in der Ausgabe, Cache-Header/ETag/304, 404/405, Rate-Limit (429), Ko-fi-Webhook (ohne Token 503, falsches Token 401, richtiges Token 200, Duplikat per message_id,
Name aus `vrc: …`, Abo verlängert, private Unterstützung wartet, keine E-Mail/Betrag/Nachricht/Transaktions-ID gespeichert, Token nur verschlüsselt bzw. aus `GN_KOFI_TOKEN`)
und der Gist-Spiegel (anlegen per POST, ändern per PATCH, gelöschte Listen entfernen, Hash = kein unnötiger Aufruf, Drosselung, Aufgabe `vipgist`, falsches Token).
9.3 (VIP-Tafel 2.0): Migration 3 (`vip_styles`, `vip_lists.board_bg`), Farbprüfung, Kontrast ≥ 4,5:1 zum Tafel-Hintergrund (ablehnen oder „anpassen“), automatische Schriftfarbe, Animationen nur aus der Liste,
Kommentarzeilen `#@board` / `#@style` nur mit gesetzten Abzeichen (Einträge und `fmt=names` unverändert), `fmt=json` und „weniger Bewegung“ in der Vorschau.

## Lizenz-Verwaltung auf der Webseite (Admin → 🔑 Lizenzen & Tags, inc/admin/lic_tab.php)

Reine PHP-Tests mit einem festen **Test**-Server-Schlüssel (nie der echte aus `/etc/ghostnode/nexus-lic.key`), keine echten Konten; starten kurz einen eingebauten PHP-Server:

```bash
php tools/tests/nexuslic_admin_test.php         # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/nexuslic_admin_test.php  # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden Migration 3, ohne Server-Schlüssel kein Ausstellen (Hinweis, Sperren geht weiter), Ausstellen/Verlängern/Tags ändern (je Schlüssel und je Person),
Kreuztest der Unterschrift mit der App (gleicher Test-Schlüssel und gleiche Tag-Liste in `apps/vrc-nexus/tests/backend.test.js`), nie „mod“ und nie das Besitzer-Konto
über den Server-Schlüssel, Abgleich der Besitzer-App überschreibt Web-Schlüssel nicht, CSV ohne Formel-Einschleusung, Tag-Farben mit Kontrast ≥ 4,5:1,
Rechte (ohne `licenses.manage` 403) und Schutz gegen fremde Herkunft (Origin/Referer).

## phpMyAdmin über die Anmeldung der Webseite (pma.php, Admin → 🗄 Datenbank (phpMyAdmin), inc/modules/pma.php)

Reine PHP-Tests mit Mocks: Einstellungsdatei (`GN_PMA_CONF`), Sitzungsordner und ein Platzhalter-„phpMyAdmin“ liegen in einem Wegwerf-Ordner – keine echte phpMyAdmin-Installation, nie `/etc/ghostnode`:

```bash
php tools/tests/pma_test.php                    # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/pma_test.php             # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden das Recht `database.admin` (nur Administratoren von selbst), 403 ohne Recht, Zwei-Faktor immer Pflicht (auch bei ausgeschalteter Richtlinie; Karte mit Hinweis und gesperrtem „Öffnen“), „Ansicht als Rolle“, Herkunft (fremd oder fehlend) und Formular-Schlüssel,
die Sitzung für phpMyAdmin mit den Werten aus der Einstellungsdatei (Passwort nie in HTML oder Kopfzeilen, Cookie HttpOnly + SameSite=Strict), Protokoll-Einträge mit Benutzer und IP,
Abmelden in phpMyAdmin und auf der Webseite (Sitzung weg) sowie die Erklär-Karte bei SQLite bzw. ohne Installation.

## GhostServers (Pelican): OIDC-Anmeldung, Widget „🎮 Gameserver“, Admin-Karte

Nur Testdaten und ein Mock-Panel (eingebauter PHP-Server mit mehreren Workern) – kein echtes Panel, keine echten Konten:

```bash
php tools/tests/pelican_test.php                # SQLite
php my.php tools/tests/pelican_test.php         # gleiche Tests gegen ein lokales Test-MySQL
```

Geprüft: Recht `panel.access`, Migration (oauth_codes.oidc, oauth_apps.req_perm), Panel-App idempotent (+ `--rotate`), id_token (RS256, JWKS, nonce, sub, email),
nur Konten mit Recht, normale OAuth-Apps unverändert, API-Schlüssel verschlüsselt je Konto, Client-API nur mit eigenem Schlüssel, Start/Stopp nur per POST +
gleiche Herkunft + Anmeldung + Recht, Admin-Karte.

## Gameserver-Panel: Plugin „GhostNode Subuser Picker“ (Unterbenutzer aus vorhandenen Konten)

Nur Platzhalter – kein Panel, keine Datenbank, keine echten Konten:

```bash
php tools/tests/pelsubusers_test.php            # Such-/Abfrage-Logik (≥ 2 Zeichen, ≤ 20 Treffer, ohne Besitzer/Unterbenutzer, nie E-Mail) + Quelltext-Prüfungen
bash tools/tests/pelsub_root_test.sh            # Root-Script-Block „gn-pelsub“ (läuft auch in server_root_test.sh mit)
```

## Gameserver-Panel: Grenzen je Rolle + Sperren bei entzogenem Recht (Plugin „User Creatable Servers“)

Nur Testdaten und Mocks – kein Panel, keine Webseite im Root-Test, keine echten Konten:

```bash
php tools/tests/pellimits_test.php              # SQLite: Einstellung prüfen/speichern, Stufen, Soll-Stand, Protokoll, Admin-Karte
php my.php tools/tests/pellimits_test.php       # gleiche Tests gegen ein lokales Test-MySQL/MariaDB
bash tools/tests/pellimits_root_test.sh         # Root-Script-Block „gn-pellimits“ (läuft auch in server_root_test.sh mit)
```

Geprüft: Vorgaben (Redakteure 5/600 %/16 GB/120 GB, Supporter 2/300 %/8 GB/50 GB, Mitglied 1/200 %/4 GB/20 GB, Admin/RootAdmin unbegrenzt), strenge Prüfung
(keine negativen/Komma-Werte, kein HTML/SQL in Rollen-Namen), höchste Stufe gewinnt, deaktivierte/abgelaufene Konten und Konten ohne Panel-Recht fehlen im
Soll-Stand, Hash-Sperre (Panel nur bei Änderung), „manuell“ wird nie angefasst, nur von uns gesperrte Server werden freigegeben, Panel-Root-Admins nie gesperrt,
Sicherheitsstopp bei leerer Liste, Panel-PHP gegen Platzhalter-Klassen (nur SuspensionService + Tabelle user_resource_limits, kein rohes SQL).

## Mastodon (optional): OIDC-App, Recht `social.access`, Admin-Karte, Root-Script-Rolle

Nur Testdaten und Mocks – kein Docker, kein Netz, kein echtes Mastodon:

```bash
php tools/tests/mastodon_test.php               # SQLite
php my.php tools/tests/mastodon_test.php        # gleiche Tests gegen ein lokales Test-MySQL
bash tools/tests/mastodon_root_test.sh          # Block „gn-mastodon“ aus ghostnode-root.sh (läuft auch in server_root_test.sh mit)
python3 -I tools/tests/theme_contrast.py mastodon server/themes/mastodon-ghostnode.css   # GhostNode-Look: alle Text/Hintergrund-Paare ≥ 4.5:1
python3 -I tools/tests/theme_contrast.py pelican server/themes/pelican-ghostnode-theme/src/GhostNodeThemePlugin.php
```

Geprüft: Recht `social.access`, Mastodon-App getrennt von der Panel-App (idempotent, `--rotate`, remove widerruft nur sie), Anmeldung nur mit Recht +
Zwei-Faktor (HTTP-Basic wie Mastodon), Admin-Karte nur Anzeige und maskiert; im Root-Script: Abbilder mit Tag + Digest (TODO → Installation verweigert),
Compose nur an 127.0.0.1, Datenbank-Container ohne die übrigen Geheimnisse, nginx (WebSocket-Streaming, kein Klartext-HTTP), `mastodon.env` 0600 +
idempotent + nichts auf dem Bildschirm, Registrierung nur zu/antrag/offen, Besitzer-Passwort nur in der Datei, `remove` behält Daten ohne `--daten-loeschen`.

## SQLite-Kopie im Server-Backup (`php tools/db.php export-sqlite`, ersetzt den Spiegel in die alte MySQL)

```bash
php tools/tests/dbexport_test.php               # SQLite-Quelle (VACUUM INTO)
php my.php tools/tests/dbexport_test.php        # MySQL/MariaDB-Quelle (fester Stand je Modul, Zeilen kopieren)
bash tools/tests/backupsqlite_root_test.sh      # ghostnode-backup mit Attrappen (runuser/php): Ablage im Archiv, Rückgabe 3, Hinweis OLD_DB_MIRROR
```

Geprüft: alle Module mit gleichen Zeilen je Tabelle, unbekannte Tabellen/Spalten, JSON-Dokumente, `integrity_check`, Webseite startet im
SQLite-Modus direkt aus der Kopie, nie überschreiben (Ordner, Datei, Link), Abbruch mittendrin hinterlässt nichts, schaltet nie um
(`data/config.php`/Treiber), Kommandozeile mit Rückgabecodes; im Backup: `datenbank-sqlite/webseite` im (verschlüsselten) Archiv, kein
Passwort auf der Kommandozeile, Fehler → Archiv trotzdem, Code 3 + Cloud-Kopie, kein Spiegel mehr, Meldungen der Aufrufer.

## Cloud-Kopie der Backups (optional): Root-Script-Block „gn-cloud“, Admin-Karte

Nur Mocks – rclone ist ein Platzhalter-Script, die „Cloud“ ein Wegwerf-Ordner; kein Netz, keine echten Konten:

```bash
bash tools/tests/cloud_root_test.sh             # läuft auch in server_root_test.sh mit
php tools/tests/cloud_card_test.php             # SQLite
php my.php tools/tests/cloud_card_test.php      # gleiche Tests gegen ein lokales Test-MySQL
```

Geprüft: unverschlüsseltes neuestes Backup (`.tar` oder `.tar.age` ohne age-Kopf) wird nie hochgeladen, `copyto --immutable`, Größe nachgeprüft,
Aufräumen nur `ghostnode-*.tar.age` (neueste N bleiben, andere Dateien/Unterordner unberührt), `--bwlimit`, Fehler ohne Token in Ausgabe/`cloud.status`,
letzter Erfolg bleibt bei Fehlern, Upload nur eingeschaltet und nur nach Backup-Code 0/3 (Backup-Code bleibt), eigenständiges Upload-Script, `einrichten`
nur im Terminal, `status` zeigt nur den Typ (keine Tokens), `cloud.conf` wird nie ausgeführt, feste rclone-Version (TODO/falsche Prüfsumme → nichts installiert),
`check` warnt nach 2 Tagen ohne Erfolg, Agent-JSON ohne Geheimnisse; Admin-Karte nur Anzeige, escaped, Warnung wie `check`.

## Root-Server-Script: Feinabstimmung und Geheimnisse (server/ghostnode-root.sh)

Nur Mocks (falsches `/proc/meminfo`, Kernzahl, Worker-Größen; `php-fpm -t`, MariaDB-Prüfung und SQL als Platzhalter) – fasst nie `/etc`, Dienste oder Datenbanken an:

```bash
bash tools/tests/server_root_test.sh
shellcheck -S warning tools/tests/server_root_test.sh
```

Geprüft: Formel für `pm.*`, `innodb_buffer_pool_size` und `max_connections` (u. a. 16 Kerne / 62 GB, kleine Server, Obergrenzen), Worker-Messung, `tune.conf`
(Übersteuern, Abschalten, Inhalt wird nie ausgeführt), Pool-Datei nur pm-Zeilen ersetzt, Prüfung schlägt fehl → alter Stand zurück und kein Neuladen, zweiter Lauf
ohne Änderung, MariaDB-Drop-in + Übernahme ohne Neustart, keine Ausgabe von Passwörtern auf stdout, Zugangsdatei 0600 unter `/etc/ghostnode`;
Voice 2.0: Schlüssel (Token ≠ Abgleich, idempotent), mumble-server.ini (Ice nur 127.0.0.1, Geheimnis, Serverpasswort, zweiter Lauf ohne Änderung),
Pool/web.env, `mumble-auth.env` (0600), systemd-Unit (eigener Benutzer, Sandbox, keine Geheimnisse), Code-Installation idempotent, Port 6502 nie in der Firewall.

## Voice-Authenticator für mumble-server (server/mumble-auth/, Python 3, GPL-2.0-or-later)

Nur Mocks (gefälschter Server statt Ice, gefälschte Webseite, Test-Schlüssel) – kein echtes Ice nötig:

```bash
cd server/mumble-auth && python3 -m unittest
```

Geprüft: gnv1-Token (gültig, abgelaufen, falscher Host, falscher MAC, Payload getauscht, Gast/kein Token, PHP-Goldwert aus `vo_token_make`),
Einmal-Nutzung (lokal + `consume` der Webseite, Webseite weg → abgelehnt), SuperUser-Notfallzugang, gesperrte Konten, Gruppen-Filter, eindeutige Namen,
kein Token im Protokoll, ACL (Wurzel fail-closed, Reihenfolge, `!gn_v18` zuletzt), Kanal-Abgleich aus `tests/sample_sync.json` (anlegen, Eltern zuerst,
übernehmen statt doppelt, umbenennen/verschieben/archivieren, gelöscht → gesperrt statt gelöscht, zweiter Lauf schreibt nichts), Fremd-Client-Regel,
Kick bei Sperre/Rechteverlust/18+ ohne `gn_v18`, Signatur wie `vo_sync_sign` (PHP-Goldwert), Konfiguration (Ice nur 127.0.0.1, Schlüssel verschieden).
`bash tools/tests/server_root_test.sh` führt diese Tests mit aus und prüft die Teile des Root-Scripts (ini-Einstellungen, Schlüssel, Unit, idempotent, keine Geheimnisse in der Ausgabe).

## Admin → 🖥 Server: Warnung bei RAM/Platte ab 80 % (inc/admin/server_tab.php)

```bash
php tools/tests/server_tab_test.php            # SQLite
php my.php tools/tests/server_tab_test.php     # gleiche Tests gegen ein lokales Test-MySQL
```

Geprüft: Schwelle 80 % (≥ 95 % rot) für RAM und jede Platte (Agent-Status je Dateisystem, alter Status nur „/“, ohne Agent über `/proc` und `disk_*_space`), Escaping.

## GhostNode Live: Prüfweg für Push-Verbindungen (nexusacct.php?a=live_who, 9.2)

Reine PHP-Tests mit Testkonten und einem Wegwerf-Schlüssel in `GN_LIVE_SECRET` (nie der echte aus `/etc/ghostnode`); starten kurz eingebaute PHP-Server:

```bash
php tools/tests/livewho_test.php                # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/livewho_test.php         # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft: genau die Anfrage von `apps/nexus-live/live.js` (`{"token","scope":"push"}` + `X-GhostNode-Live`) → nur `{"box"}` (64 hex, gleicher Briefkasten wie
`toyrelay.php?a=who`), kein 18+ nötig, keine VRChat-ID/Name/18+-Status in der Antwort, 403 ohne/mit falschem/zu kurzem Schlüssel, 401 bei ungültigem/unbekanntem/
gesperrtem/abgemeldetem Token, 400 ohne `scope: "push"`, `toyrelay.php?a=who` bleibt 18+-pflichtig, keine IP-Bremse mit Schlüssel, Bremse (429) bei Rateversuchen ohne.

## Öffentliche Profilseiten /u/<adresse> und Foren-Kopplung (Scope „presence“, 9.2)

Reine PHP-Tests mit Testkonten (keine echten VRChat-Konten); starten kurz einen eingebauten PHP-Server:

```bash
php tools/tests/profile92_test.php              # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/profile92_test.php       # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft: alte Profile ohne Feld-Auswahl wie bisher, jedes Feld einzeln (Mitglied seit, Text, Links, Rolle, VRChat-Name, VRChat-Link, Online-Status), VRChat-ID nur mit
Freigabe „Link“, nie Welt/Instanz, E-Mail oder 18+-Daten, noindex (Kopfzeile + Meta) außer auf Wunsch, 404 für private/gesperrte/unbekannte Adressen, `/u/<adresse>`
(Rewrite in `.htaccess`, sonst Weiterleitung über `go.php` ohne offene Weiterleitung), Föderation nur mit freigegebenem Text, Datenexport; OAuth-Code mit Scope
`presence` → Token nur als SHA-256, `GET presence` nur freigegebene Felder, Forum-Token darf nicht `read`, `POST presence/batch` (Reihenfolge, `null` für ungültige/
widerrufene/fremde Schlüssel, höchstens 100), Widerruf durch Forum oder Person, gesperrtes Konto bekommt kein Token; `site.tsv` ohne doppelte Einträge.

## Fediverse / ActivityPub (ap.php, inc/modules/activitypub.php, 9.2)

Reine PHP-Tests mit Testkonten, Wegwerf-RSA-Testschlüsseln und nachgebildeten fremden Servern (`$GLOBALS['__ap_http']` für Antworten, `$GLOBALS['__ap_resolve']` für DNS – der SSRF-Schutz läuft dabei echt); nie echte Fediverse-Server. Starten kurz einen eingebauten PHP-Server:

```bash
php tools/tests/activitypub_test.php            # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/activitypub_test.php     # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft: Tabellen `ap_*` + Spalte `comm_posts.ap`, Schlüssel (privater Teil nur mit secretbox verschlüsselt, `data/keys/activitypub.key` 0600), WebFinger/Actor/Outbox/Note/NodeInfo nur für freigegebene Profile
(404 für private/gesperrte/unbekannte, 410 nach dem Ausschalten), Actor-Felder nur wie auf der Profilseite freigegeben (escapt, nur https-Links, VRChat-Link nur mit beiden Freigaben),
`ap_publishable_post()` (NSFW, NSFW-/ungeprüfte Bilder, Antworten, ausgeblendet, nicht geteilt, gesperrt), VRChat-IDs in Beitragstexten entfernt, HTTP-Signaturen (gültig, hs2019, falscher Digest,
Datum ±12 h, keyId-Host ≠ Actor-Host, Owner ≠ Actor, fehlende Kopfzeilen, falscher Host/Pfad, Wiederholung derselben Aktivitäts-ID, Schlüsselwechsel), Follow mit/ohne Bestätigung, Undo, Block,
Domain-/Actor-Sperre, Obergrenze 5000, Like/Antwort nur gezählt, Flag → Moderations-Warteschlange, Update(Person) frisch geholt, Zustellung (Signatur prüfbar, Digest, geteilte Inbox einmal,
Backoff 1 min/5 min, Aufgeben nach 3 Tagen, 410 → Follower weg), Create/Delete bei neuen/umgestuften/ausgeblendeten Beiträgen, Ausschalten/privat/Community-Sperre/deaktiviert/gelöscht →
Delete(Actor) an alle Follower und danach keine Zustellung mehr (Schlüssel zuletzt gelöscht), SSRF (http, Port, private/Loopback/Link-Local/CGNAT/IPv6-ULA, DNS auf private IP,
Weiterleitung auf private IP, > 2 Weiterleitungen, > 1 MB), Authorized fetch, global aus → 404, Ratenbegrenzung (429), Seiten „Mein Bereich → Fediverse“ und Admin-Karte, und dass in keiner Antwort und
keiner Zustellung 18+-Inhalte, `nsfw_bio` oder VRChat-IDs ohne Freigabe auftauchen.
## Voice 2.0: Sprachräume (inc/modules/voice.php, api.php?r=voice/*, Admin → 🎙 Sprachräume)

Reine PHP-Tests mit Testkonten, Test-Clubs, gemockten VRChat-Gruppen (`$GLOBALS['__vo_vrc_groups']`) und zufälligen **Test**-Schlüsseln je Lauf – kein Mumble-Server, kein echtes VRChat; starten kurz einen eingebauten PHP-Server für `api.php`:

```bash
php tools/tests/voice_test.php                  # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/voice_test.php           # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden Migration 1 (`voice_settings`, `voice_channels`, `voice_tokens`, `voice_audit`, `voice_vrcgroups`), Rechte `voice.admin`/`voice.moderate`, Gruppen je Konto
(Rolle, Clubs über die VRChat-ID, VRChat-Gruppen, `gn_v18` nur mit Verified 18+ **und** NSFW-Freigabe, gesperrte Konten ohne 18+/Clubs), automatische Kanäle je Club / VRChat-Gruppe / Rolle
(je eigener Schalter, Archivieren statt Löschen, 18+-Club → 18+-Kanal), Sichtbarkeit (nur eigene Kanäle, Traverse, 18+ auch für Admins nur mit Freigabe, Admin-Sichten),
Token-Format `gnv1` (HMAC, 120 s, an den Host gebunden, Manipulation abgelehnt, einmalig über `consume`, nur SHA-256 der jti gespeichert, nie im Protokoll), Rate-Limit je Konto (429),
nur das gno_-Token der VRC-Nexus-App (kein gnk_, keine fremde OAuth-App, Gäste 401), Abgleich mit eigener Signatur (Zeitfenster, Adresse, eigener Schlüssel), Aufräum-Aufgabe und die Admin-Karte.

## Marktplatz 2.0 und Asset-Sammlung (market.php, assets.php, client.php?a=scene_submit, Admin → 🧩 Marktplatz)

Reine PHP-Tests mit Wegwerf-Ed25519-Schlüsseln und Testkonten (keine echten Konten); starten kurz einen eingebauten PHP-Server auf einem freien Port:

```bash
php tools/tests/market2_test.php                # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/market2_test.php         # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden die Szenen-Prüfung wie in der App (inkl. echter, von VRC Nexus 9.3 erzeugter Texte), Signatur und Schlüssel-Bindung je Konto,
Ablehnung von 18+-Szenen, Automationen (nur bekannte Schlüssel, kein `webhook`, kein Code), Bewertungen, Meldungen mit automatischer Sperre,
Assets mit Pflicht-Lizenz und neu kodiertem Vorschaubild, die signierten Kataloge (`api=scenes`, `api=packages`) und dass die bisherigen
App-Schnittstellen (`market.php?api=index`, `?dl=`, `themes.php?api=index|got`) unverändert antworten.

## Wettbewerbe, Showcase, Tutorials (9.3: contests.php, showcase.php, tutorials.php, media.php, Admin → 🏆 Community-Inhalte)

Reine PHP-Tests mit Testkonten und erzeugten Testbildern (GD) in einem Wegwerf-Ordner; starten kurz einen eingebauten PHP-Server auf einem freien Port:

## Kollab-Suche, Creator-Newsletter, Club-Moderations-Dashboard, Profil-Anordnung (9.3)

Reine PHP-Tests mit Testkonten; Mails gehen nur an einen Mock (`$GLOBALS['__news_mail']`), nie an echte Adressen. Starten kurz einen eingebauten PHP-Server:

```bash
php tools/tests/collab93_test.php               # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/collab93_test.php        # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden u. a. Migration (11 Tabellen), Rechte, Bild-Uploads (nur PNG/JPG/WebP, neu kodiert, verkleinert, Ordner gesperrt), Mini-Formatierung ohne HTML,
https-/VRChat-Links, Videos nur YouTube (nocookie)/Vimeo als Klick-Platzhalter, Zeitplan und Phasen, Mindest-Kontoalter, keine Stimme für eigene Einreichungen,
Stimmen geheim bis zum Ende (auch für die Moderation), alles-oder-nichts beim Abstimm-Formular, gesperrter Zeitplan nach Beginn der Abstimmung,
Gleichstand (1, 1, 3), Disqualifizieren/Stimmen ungültig, Showcase-Wochen/Archiv/Vorschläge, Tutorial-Prüfung, „hat geholfen“, Suche, Admin-Einstellungen,
Meldungen nach Recht, CSRF/Herkunft und das Wörterbuch.

## Fehlerseiten (9.3: inc/core/errors.php, errors.php, errors/*.html)

```bash
php tools/tests/errors_test.php                 # startet kurz einen eingebauten Server auf einer Testkopie (SQLite, Wegwerf-Ordner)
php tools/build-static-errors.php               # statische Rückfallseiten errors/{413,500,502,503,504}.html neu erzeugen (Test prüft, dass sie aktuell sind)
```

Geprüft: alle 13 Codes (Statuscode, noindex, no-store, Retry-After bei 429/503, Allow bei 405), keine Interna (Pfade, SQL, Stack-Traces) – auch bei unbehandelter Ausnahme,
Fehler-ID `GN-XXXXXXXX` (zufällig) steht mit Einzelheiten im PHP-Fehlerprotokoll, JSON für Schnittstellen, Maskierung von Pfad/Wartungstext/Rechte-Hinweis,
Wartungsmeldung des Admins bleibt erhalten, genau eine hervorgehobene Aktion, keine externen Ressourcen, Wörterbuch, `.htaccess`/nginx-Verweise.
## Creator (9.3: creator.php, creatorboard.php, Admin → 🎨 Creator)

Reine PHP-Tests mit Testkonten und Testbildern aus GD (kein echtes VRChat, keine echten Shops); legen einen Wegwerf-Datenordner an und starten kurz einen eingebauten PHP-Server auf einem freien Port:

```bash
php tools/tests/creator_test.php                 # SQLite
php my.php tools/tests/creator_test.php          # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
```

Geprüft werden u. a. Rechte (creator.page, Nexus-Tag, „alle“), Upload (Neu-Kodierung, kein SVG, Größen- und Tagesgrenzen), Sortierung und Kategorien, Shop-Links (nur https, keine internen Adressen, Weiterleitung nur auf gespeicherte Ziele), Warteliste mit Platz und Sperre nach Entfernen, Statistik (keine IP-Spalten, Bots/eigene Aufrufe zählen nicht, einmal je Tag), Board (Rate-Limits, Angebote nur für Fragende, Meldungen, Entfernen durch die Moderation), CSRF/Herkunft, Datenexport und Konto-Löschung.
Geprüft: Kollab-Gesuche (Pflichtfelder, Rollen, Filter, Ablauf nach 60 Tagen, Verlängern, Bremsen je Minute/Tag, höchstens 5 offene), Kontaktanfragen (Kontakt erst
nach dem Annehmen, beidseitig), Melden + automatisches Ausblenden ab 3 Meldungen, Wortfilter, Moderation nur mit `collab.moderate`; Newsletter mit doppeltem Opt-in
(Link öffnen bestätigt nicht, POST bestätigt, fremde Herkunft 403, Honigtopf), Abmelde-Token (HMAC) + RFC-8058-One-Click, Versand in Teilen mit Obergrenze je Lauf/Stunde,
Versand-Protokoll, Rechte `newsletter.manage`, Vorschau im abgeschotteten iframe, Export/Löschen; Club-Dashboard mit Rangprüfung (Moderation ≠ Moderation, Besitzer:in
unantastbar, Aufheben nur von höher), Protokoll je Club; Profil-Karten (Reihenfolge per ↑/↓, Größen S–XL, zeigen/verbergen, Standard, keine Lücke rechts).

## 9.4 Sicherheit (Nexus-Konto mit Nachweis, 18+ nur über das Profil, peer, Relay-Absender, CSRF, Header, SSRF, Login-Bremse, Server-Aufträge)

Reine PHP-Tests mit Testkonten und Mocks (VRChat über `$GLOBALS['__nx_vrc_mock']`, DNS/HTTP über `$GLOBALS['__net_resolve']` / `$GLOBALS['__net_http']`), kein Netz; startet kurz einen eingebauten PHP-Server. Anfragen mit Sitzung brauchen das CSRF-Token (`tools/tests/_csrf.php` berechnet es aus der Cookie-Datei):

```bash
php tools/tests/sec94_test.php                  # SQLite in einem Wegwerf-Ordner
php my.php tools/tests/sec94_test.php           # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
bash tools/tests/server_root_test.sh            # u. a. signierte Updates (Wegwerf-GPG-Schlüssel), Docker-Firewall, age-Backup, Server-Code des Agents
```

## Webseite 9.4 (Archiv, Rückmelde-Center, API-Spielwiese)

Reine PHP-Tests mit Testdaten (Wegwerf-Datenordner, GitHub-Antworten aus gefüllten Zwischenspeicher-Dateien – kein Netz, keine echten Konten); starten kurz einen eingebauten PHP-Server:

```bash
php tools/tests/web94_test.php                  # SQLite
php my.php tools/tests/web94_test.php           # gegen ein lokales Test-MariaDB (my.php setzt vorher $GLOBALS['__db_cfg'] = [driver=>mysql, host, port, name, user, pass, prefix] und lädt den Test)
DEBUG=1 php tools/tests/web94_test.php          # bei Fehlern zusätzlich die HTTP-Antwort ausgeben; KEEP_TMP=1 behält den Wegwerf-Ordner
```

Geprüft werden: Archiv (Quellen, Filter, Suche, Dauerlinks, 🔞-Schutz, eigene Einträge, Rechte), Rückmelde-Center (Rechte, Sichtbarkeit von Ideen/Fehlern, Wortfilter, Ratenbegrenzung, eine Stimme je Konto, Duplikate zusammenführen,
Screenshot-Prüfung inkl. SVG/PHP-Tarnung, Aufgabe, Export/Löschen im Datenschutz-Center, CSRF/Herkunft) und API-Katalog (jeder Eintrag hat einen echten Endpunkt, keine internen Endpunkte, curl-Erzeugung, Spielwiese-Daten).


## Design-System und Widget-Layout (9.4: tokens.css, components.css, design.php, layout_export/layout_import)

Reine PHP-Tests mit Testdaten (Wegwerf-Datenordner, kein Netz); starten kurz einen eingebauten PHP-Server:

```bash
php tools/tests/design94_test.php               # SQLite
php my.php tools/tests/design94_test.php        # gleiche Tests gegen ein lokales Test-MySQL
php tools/build-tokens.php --check              # tokens.css aktuell, components.css unverändert, Kontrast ≥ 4,5:1
BASE=http://127.0.0.1:8931 PAGES=design.php,index.php node tools/tests/contrast_sweep.js   # Browser: Schrift ≥ 12 px, Kontrast, kein Quer-Scroll (Testkopie, Playwright)
```

Geprüft werden: tokens.css aus `assets/design/tokens.json` aktuell, Prüfsumme von components.css (gleiche Datei im App-Repo), Kontrast aller Paare in
GhostNode/Hell/Warm, Einbindung vor hig.css, HUD-Variablen mit Rückfallwerten, die Beispiel-Dateien in `fixtures/widget-layout/` (identisch im App-Repo),
Export ohne Inhalte, Import (Anmeldung + CSRF, strenge Prüfung, frische Widgets), Rundweg „ausgeblendet“ und design.php öffentlich im 4er-Raster.
## Webseite 9.4 (Community-Räume, Auto-Moderation mit Mensch-Kontrolle)

Reine PHP-Tests mit Testkonten (Wegwerf-Datenordner); starten kurz einen eingebauten PHP-Server:

```bash
php tools/tests/spaces94_test.php               # SQLite
php my.php tools/tests/spaces94_test.php        # gegen ein lokales Test-MariaDB (wie oben)
DEBUG=1 php tools/tests/spaces94_test.php       # bei Fehlern zusätzlich die HTTP-Antwort bzw. die Fehlermeldung ausgeben
```

Geprüft werden: Opt-in (Dienst aus, Bedingungen, Kontoalter, Grenzen), Rollen nur je Raum (Rangfolge, Besitzer:in unantastbar, Rechte der Webseite zählen im Raum nicht),
keine Querzugriffe zwischen Räumen (Mitglieder, Pinnwand, Termine, Warteschlange, Entscheidungen über die URL eines anderen Raums), Einladungslinks, Sperren,
Regeln der Auto-Moderation (Wortliste, Links, Kurz-/Einladungslinks, neue Konten, Spam-Merkmale, Raten, Meldeschwelle) – nur markieren/zurückhalten/ausblenden, nie löschen –,
Prüfen mit Grund, Hinweis an die Person, Einspruch mit Vier-Augen-Prinzip, Rückmeldungen und Profiltexte (Bereich Webseite), Export/Löschen durch die Besitzer:in,
Konto-Löschung, Plattform-Sperre (spaces.manage), Admin-Tabs, CSRF.

## 📬 Internes Postfach (9.6: inbox.php, postfach.php, tools/inbox-deliver.php, Root-Script-Block „gn-postfach“)

Reine Tests mit Testdaten (Wegwerf-Datenordner, Test-Konten, kein Postfix, keine echten Mails):

```bash
php tools/tests/inbox_test.php                  # SQLite
php my.php tools/tests/inbox_test.php           # gleiche Tests gegen ein lokales Test-MySQL
bash tools/tests/postfach_root_test.sh          # Postfix-Konfiguration mit Mocks (läuft auch in server_root_test.sh)
```

Geprüft werden Migration 4 (`inbox_mail`), Adresse `u<ID>@post.<domain>` (auch als OIDC-Ersatz), eigener MIME-Parser (plain, multipart, QP, base64,
RFC 2047/2231, Zeichensätze), HTML-Bereinigung (Skripte, Styles, `on*`, fremde Bilder, `javascript:`), Zustellung (0 / 65 / 67 / 75, auch als eigener Prozess),
Obergrenzen 500 Mails / 50 MB, 90 Tage, Zugriff nur auf eigene Mails (Funktionen und HTTP mit CSRF), sowie im Root-Script: Postfix nur auf Loopback + Docker-Gateway,
`mynetworks` nur Loopback + Docker-Netz, Port 25 nie öffentlich in ufw, SASL-Datei 0600, Panel/Mastodon nur bei Vorgabewerten umgestellt.

### 📧 Öffentlicher Mailserver (9.7, Phase 2: inbox.php, postfach.php, inc/admin/mail_card.php, Root-Script-Block „gn-mail“)

```bash
php tools/tests/mail_test.php                   # SQLite
php my.php tools/tests/mail_test.php            # gleiche Tests gegen ein lokales Test-MySQL
bash tools/tests/mail_root_test.sh              # Postfix/rspamd/Agent mit Mocks (läuft auch in server_root_test.sh)
```

Geprüft werden Migration 6 (`inbox_mail.spam/rcpt/kind`, `inbox_alias`, `inbox_sent`), Adressen `<name>@<domain>` (Benutzername, Alias 90 Tage nach Umbenennung
mit Vorrang vor einem neuen Konto gleichen Namens, reservierte/ungeeignete Namen, RFC-2142-Adressen an die RootAdmin), Empfänger-Liste für Postfix, Spam-Markierung
von rspamd + Ordner, Bounces ins Postfach des Absenders, Schreiben/Antworten (eigener Absender, ≤ 10 Empfänger, ≤ 50 am Tag, Recht `mail.send`, neue/gesperrte/
abgelaufene Konten, Header-Injection in Betreff/Name/Empfängern, sendmail-Attrappe ohne Shell), Admin-Karte; im Root-Script: kein offenes Relay
(`reject_unauth_destination` vor jedem `permit` für fremde Absender), postscreen, TLS-Pfade, ufw Port 25 nur mit „mail an“, DKIM-Schlüssel 0600 (nie ausgegeben),
rspamd als Milter, Relay-Umschaltung, „mail aus“ = Phase 1, DNS-Hilfe/-Prüfung (dig-Attrappe), Agent-Auftrag `mail_server an|aus`.

Mail-Filter (Ordner, Papierkorb, Regeln, Absender-Listen, Abwesenheitsnotiz – `inc/modules/inbox_filter.php`, `postfach.php?ordner=filter`):

```bash
php tools/tests/mailfilter_test.php             # SQLite
php my.php tools/tests/mailfilter_test.php      # MySQL
```

Geprüft: Migration 7, Ordner (Grenze 30, feste Namen, fremde Ordner), Regeln (Felder/Vergleiche ohne Regex, Grenze 50, Reihenfolge, erster Treffer/weiter,
ausgeschaltet, alle Aktionen inkl. Papierkorb statt Löschen und Absender sperren, Test gegen die letzten 20 Mails, kein ReDoS), Sperr-/Erlaubt-Liste,
Papierkorb (leeren, 30 Tage), Abwesenheitsnotiz (7 Tage je Absender, 50 am Tag, alle Unterdrückungs-Fälle, Header-Injection), HTTP mit CSRF.

## 📸 Zusatzmodule / Instagram-Brücke (9.6: inc/modules/ext.php, inc/admin/ext_tab.php, Root-Script-Block „gn-instagram“)

Nur Mocks: Platzhalter-Module in einem Wegwerf-Ordner, gefälschtes `ssh`/`ssh-keygen`, Wegwerf-Git-Repos – kein GitHub, keine Meta-API.

```bash
php tools/tests/ext_test.php                  # Lader: Modul fehlt / vorhanden / kaputt / falsche API, Admin-Karte, Verdrahtung (SQLite)
php my.php tools/tests/ext_test.php           # dasselbe gegen ein lokales Test-MySQL
bash tools/tests/instagram_root_test.sh       # Deploy-Key 0600, nur öffentlicher Schlüssel, GitHub-Host-Schlüssel fest, StrictHostKeyChecking=yes,
                                              # signierte Updates wie die Webseite, Einspielen nach ext/instagram, aus (läuft auch in server_root_test.sh mit)
```

Die Tests des Moduls selbst liegen im privaten Repo `ghostnode-labs/instagramm-bridge` (`php tests/bridge_test.php --web=/pfad/zur/webseite`, `php tests/token_test.php`).

### 📱 Mail-Programme und Webmail (9.6, Phase 3: inc/modules/mailprog.php, mailauth.php, mailconfig.php, Root-Script-Block „gn-mailprog“)

```bash
php tools/tests/mailprog_test.php               # SQLite
php my.php tools/tests/mailprog_test.php        # gleiche Tests gegen ein lokales Test-MySQL
bash tools/tests/mailprog_root_test.sh          # Dovecot/Postfix/Roundcube mit Mocks (läuft auch in server_root_test.sh)
```

Zusätzlich (von Hand, nicht Teil der normalen Läufe): `bash tools/tests/sandbox/mailprog_sandbox.sh` startet ein **echtes** Dovecot, Postfix und
Roundcube aus entpackten Paketen bzw. dem geprüften Archiv in einem privaten Namensraum (eigene Mounts, Prozesse, Netz) und spielt Anmeldung, Senden,
Zustellung, Spam-Ordner, Abwesenheitsnotiz und die Webmail-Anmeldung über OIDC mit Test-Konten durch – braucht root und Netz für die Downloads,
installiert und verändert nichts am System, keine echten Konten. Ohne Option: Pakete der laufenden Distribution (Ubuntu 24.04: Dovecot 2.3);
`--release=26.04` baut einen eigenen Wurzelbaum von Ubuntu 26.04 (Dovecot 2.4, Postfix 3.10, PHP 8.5, nginx 1.28) und lässt alle Stufen darin laufen.

Geprüft werden Migration 8 (`mail_app_pw`, `mail_submit_log`, `mail_auth_fail`), App-Passwörter (nur als Hash, einmal sichtbar, widerrufen, höchstens 10),
Anmeldung der Mail-Programme (nie das Webseiten-Passwort, Rechte je Dienst, Herkunft: App-Passwort nur von außen / Sitzungspasswort nur vom Webmailer,
Bremse je Adresse+IP und je IP ohne Aussperren, Protokoll), der Helfer-Endpunkt (nur 127.0.0.1 + Geheimnis, sonst 404), das Webmail-Sitzungspasswort nur
für die Dienst-App „roundcube“ (`userinfo`), die gemeinsame Tagesgrenze über die Postfix-Policy, die Listen für das Root-Script, Autoconfig/Autodiscover/
Apple-Profil (gültiges XML, Escaping, keine Passwörter) und die Karte im Postfach; im Root-Script: Dovecot nur TLS, kein PAM/keine System-Konten, IMAP/POP3
nur 993/995, Filter nur lokal, Submission nur angemeldet + TLS + eigene Absender + Policy vor dem `permit`, Port 25 weiter ohne Anmeldung, Listen (ungültige
Zeilen verworfen), Helfer gegen eine Attrappe der Webseite (Rückgaben 0/1/111, nichts über Argumente), Geheimnisse nie auf dem Bildschirm/in Befehlszeilen,
ufw + geschützte Ports, an/aus/idempotent, Dovecot 2.4 (eigene Konfigurations-Sprache, `passdb lua` statt checkpassword, Umstieg 2.3 → 2.4 und zurück,
unbekannte Version abgelehnt), eigener fail2ban-Filter (2.3 + 2.4, keine eingeschleusten Treffer), Roundcube: feste Version, Prüfsumme + Signatur (falsch/fremd/fehlend → Abbruch),
Konfiguration ohne Geheimnisse, nginx-Block, OIDC-App, Backup-Hook, Doku = Script (Version, Prüfsumme, Fingerabdruck).

## Mailcow statt eigenem Mail-Stack (9.6: inc/modules/mailcow.php, tools/mailcow.php, Karte „✉️ Mail“, Root-Script-Block „gn-mailcow“)

Nur Attrappen: die Mailcow-API, IMAP und SMTP sind kleine Nachbauten im Speicher; Docker, die Quellverwaltung, curl, nginx und ufw sind
Shell-Attrappen – kein Netz, keine echten Konten, kein echter Mailserver:

```bash
php tools/tests/mailcow_test.php                # SQLite
php my.php tools/tests/mailcow_test.php         # gleiche Tests gegen ein lokales Test-MySQL ($GLOBALS['__db_cfg'] in my.php setzen)
bash tools/tests/mailcow_root_test.sh           # läuft auch am Ende von tools/tests/server_root_test.sh mit (GN_TEST_DEBUG=1 zeigt bei Fehlern die letzten Zeilen)
```

Geprüft werden Migration 9 (`mailcow_box`, `mailcow_imap`), das Recht `mail.admin`, reservierte Benutzernamen, der Schalter aus `mailcow.env`
(nur bekannte Namen, API nur 127.0.0.1), der Soll-Stand aus den Konten (Recht → an, ohne Recht → nur Empfang, Bann/gelöscht → gesperrt, nie löschen),
der Abgleich (idempotent, Umbenennung, eigene Aliasse nur mit Kennzeichen, Admin-Postfach + Gruppe, no-reply mit automatischer Antwort, Fehler halten
nichts auf, keine Geheimnisse in Meldungen), die Übersicht per IMAP (Master-Anmeldung, doppelte, zu große, neue UIDVALIDITY, zurückspiegeln), Senden per
SMTP (STARTTLS vor der Anmeldung, Punkt-Verdopplung, keine Einschleusung), OIDC (`email` = Postfach nur für die App „mailcow“), der Maildir-Export und
die Karte; im Root-Script: fester Tag + Commit (falscher Commit/fremde Quelle → Abbruch), Stufen parallel → umschalten → zurueck (Bedingungen: frisches
Backup, Zertifikat, API; Rückrollen bei belegten Ports/Startfehler), `mailcow.conf`/`mailcow.env` (Rechte, nie überschrieben), nur IPv4-Bindungen,
Zertifikat + Hook, nginx (kein API-Schlüssel von außen, ohne Zertifikat keine Freigabe), Start-Passwort ersetzt, Geheimnisse nie auf dem Bildschirm/in
Befehlszeilen, alter Stack nur angehalten und durch keinen anderen Befehl wieder gestartet, Firewall (System-Ports, Docker-Kette), System-Mails über
no-reply@, Übernahme alter Mails (nur lesen), Entfernen ohne Datenverlust.

## GhostSocial API (`server/socialapi/`, Rolle `ghostnode socialapi`, Nexus Pulse)

Nur Attrappen: die Plattformen sind nachgebildete Antworten, Redis ist ein kleiner Nachbau auf `127.0.0.1`, `systemctl`/`curl` sind
Shell-Attrappen – kein Netz, keine echten Konten, kein echter Dienst:

```bash
(cd server/socialapi && npm test)               # node:test: Modelle, Zwischenspeicher, Abrufe nach außen, Schlüssel/Rechte, 18+, Grauzone, alle Anbieter
bash tools/tests/socialapi_root_test.sh         # Block „gn-socialapi“; läuft auch am Ende von tools/tests/server_root_test.sh mit
php tools/tests/pulse_social_test.php           # SQLite
php my.php tools/tests/pulse_social_test.php    # gleiche Tests gegen ein lokales Test-MySQL
```

Geprüft werden u. a.: ohne Schlüssel kein Abruf; 18+ nur mit Recht `adult` und `adult=1`, Not-Aus (überlebt Neustart, unlesbar ⇒ aus);
Grauzonen-Wege nur mit Recht `grauzone` (auch nicht aus dem Zwischenspeicher der Besitzerin); nur öffentliche https-Adressen, Weiterleitungen
einzeln geprüft, Zugangsdaten nie an fremde Rechner; nichts Geheimes in Antworten/Status/Protokoll; Tagesbudgets (X, YouTube-Suche);
Root-Script: nur 127.0.0.1, im Dienst nur SHA-256 der Schlüssel, Schlüssel nie auf Bildschirm/argv, Rechte der Dateien, fehlerhafter Code wird
nicht eingespielt; Pulse: gleiches Format wie bisher, Rückfall auf den bisherigen Weg, nie der Besitzerin-Schlüssel im gemeinsamen Speicher.

## MCP-Server für den Obsidian-Vault (`server/mcpvault/`, Rolle `ghostnode mcp`, Zentrale → 🧠 MCP-Zugänge)

Nur lokal: GitHub ist ein bare-Repo im Wegwerf-Ordner, der Dienst läuft auf `127.0.0.1`, nginx/certbot/systemctl sind Attrappen,
die Zentrale spricht mit einem Platzhalter-Dienst – kein Netz, keine echten Konten:

```bash
(cd server/mcpvault && npm test)                # node:test: initialize/Versionen/Sitzungen, alle Werkzeuge, Pfad-Regeln, sha-Konflikt, Rebase/Konflikt beim Push, Rechte, Sperren, Bremsen
bash tools/tests/mcp_root_test.sh               # Block „gn-mcp“; läuft auch am Ende von tools/tests/server_root_test.sh mit
php tools/tests/mcp_tab_test.php                # SQLite
php my.php tools/tests/mcp_tab_test.php         # gleiche Tests gegen ein lokales Test-MySQL
```

## 👥 VRChat-Gruppenkonto (inc/modules/vrcgruppe.php)

Reine PHP-Tests mit einer VRChat-Attrappe (`$GLOBALS['__vg_transport']`) – nie echte Konten; starten kurz einen eingebauten PHP-Server für die Zentrale:

```bash
php tools/tests/vrcgruppe_test.php              # SQLite
php my.php tools/tests/vrcgruppe_test.php       # gleiche Tests gegen ein lokales Test-MySQL/MariaDB
```

Geprüft werden u. a.: Passwort nie gespeichert (alle Tabellen, alle Dateien per grep, Sitzung), Cookie verschlüsselt, nur Besitzerin + Step-up,
Admins nur lesen, nie über die Admin-App, Hauptkonto/Gruppenbesitzer abgelehnt, Kriterien (nur eindeutige Treffer annehmen, nie ablehnen),
18+ nur bei ausdrücklicher 18+-Gruppe, Pause bei Not-Aus/Wartung, Event-Abgleich idempotent inkl. Ändern/Absagen, Ankündigungen (Grenze, nie 18+),
Rückzug bei 429, Budget, abgelaufene Sitzung (Pause + einmalige Meldung), Moderation mit Rechten/Schutz/Audit-Log.

## 🔐 Login-IP (server/module/64-loginip.sh, auth_login_ip_gate in inc/core/auth.php)

```bash
bash tools/tests/loginip_root_test.sh < /dev/null    # IP-Prüfung, echter Wegwerf-nginx (127.0.0.1 = Haupt-IP, 127.0.0.2 = Login-IP), ufw-/iptables-Attrappen, an/aus/update
bash tools/tests/zweitdomain_root_test.sh < /dev/null    # Zweit-Domain: Namensprüfung, DNS zeigt nicht hierher → nichts geändert, nginx-Block ohne Umleitung auf die Hauptdomain, Zertifikat, GN_ALT_DOMAIN, Mastodon, Rückbau, status/Selbsttest, echter nginx -t
php tools/tests/loginip_test.php                    # SQLite: admin.php zeigt auf der Login-IP nur die App-Anmeldung
php tools/ci/my.php tools/tests/loginip_test.php    # Test-MySQL/MariaDB (GN_TEST_MYSQL_*)
```

## 🛡 GhostVPN (server/module/73-vpn.sh, inc/modules/ghostvpn.php, inc/admin/ghostvpn_card.php, tools/vpn.php)

```bash
bash tools/tests/desktop_root_test.sh < /dev/null   # 🖥 GhostDesktop: Attrappen für apt/systemctl/ufw/useradd: ohne GhostVPN verweigert, xrdp.ini an WireGuard-Adresse, root gesperrt, ufw nur GhostVPN-Netz, Lockdown, aus/entfernen, Kennwort nie in argv
bash tools/tests/vpn_root_test.sh < /dev/null       # Attrappen für wg/wg-quick/ip/ufw/iptables/systemd: install, peer add/remove, sync (Entzug), Schlüssel nie in argv, Konsole, Einbindung
php tools/tests/ghostvpn_test.php                    # SQLite: VPN-Erkennung, Peer↔Konto, Kopf-Spoofing, Wand aus/Hinweis/Pflicht, Step-up + Ausnahmen, 18+/18++, Notfall 3FA
php tools/ci/my.php tools/tests/ghostvpn_test.php    # Test-MySQL/MariaDB (GN_TEST_MYSQL_*)
```

## 🎥 Video-Hilfe der 18+-Prüfung (inc/modules/videocheck.php, server/libexec/ghostnode-videocheck.py)

Nur Attrappen – nie echte Gesichter, Ausweise oder Konten. Der Auswerte-Dienst wird in PHP durch `$GLOBALS['__vc_transport']` ersetzt
(einmal zusätzlich über einen echten Unix-Socket mit einem kleinen Python-Attrappen-Server); die Python-Logik wird mit synthetischen Punkten geprüft.

```bash
php tools/tests/videocheck_test.php                   # SQLite
php tools/ci/my.php tools/tests/videocheck_test.php   # Test-MySQL/MariaDB (GN_TEST_MYSQL_*)
python3 -I tools/tests/videocheck_py_test.py          # MRZ-Prüfziffern, Datumslogik, Kopfhaltung/Reihenfolge, Grenzen (ohne OpenCV)
bash tools/tests/videocheck_root_test.sh < /dev/null  # Block gn-videocheck: feste Pakete/Modelle, Härtung, Einrichtung mit Attrappen
```

Geprüft werden u. a.: Aufgabe zufällig/einmalig/an Konto gebunden, Einwilligung Pflicht (Art. 9), Einzelbilder neu kodiert und verschlüsselt,
nur bekannte Ergebnis-Felder (nie ein Datum), Zentrale nur für die Besitzerin mit Step-up + Einmal-Link, Löschung mit der Kopie, Export, Dienst fehlt → Ausweis-Weg geschlossen.
Seit 2026-12-13 ist das Video Pflicht: `idcheck_test.php` prüft, dass `idc_submit` ohne Video/Einwilligung nichts annimmt (auch per HTTP), den
Seitenaufbau von `alter18.php` (Hauptaktion zuerst, zwei gleich hohe sz-m-Spalten), die Vorschau nur für die Besitzerin und die zwei Knöpfe in Mein Bereich.

## GhostMovie (ghostmovie.php, inc/modules/ghostmovie*.php, tools/movie-sync.php, Admin → GhostMovie) – Etappe P1a

Nur Attrappen – nie echtes TMDB und nie ein echter Schlüssel: der Abruf läuft über `net_fetch()` und wird im Test über `$GLOBALS['__net_http']` ersetzt
(synthetische Fixtures in `tools/tests/fixtures/movie/`, Testkonten, eingebauter PHP-Server für `ghostmovie.php` und `admin.php`; die Schlüsseldatei liegt im Wegwerf-Ordner
über `GN_TMDB_CONF`).

```bash
php tools/tests/movie_test.php                         # SQLite
php tools/ci/my.php tools/tests/movie_test.php         # Test-MySQL/MariaDB (GN_TEST_MYSQL_*)
bash tools/tests/movie_root_test.sh < /dev/null        # Block gn-movie (Befehle, Zugang, Zeitplan, install/update, check) – läuft auch in server_root_test.sh
```

Geprüft werden u. a.: Registrierung (Datenbank-Modul, Recht, Seite, Menü, Admin), Schlüsseldatei (Rechte, Symlink, Format, Ordner), Erlaubnisliste (Einschleusen über
Kennungen/Routen/Parameter, `include_adult=false` an jeder Route, Aufrufer kann es nicht setzen), Abruf (nur GET, Schlüssel nur im Kopf, 429 mit/ohne Retry-After,
500/502/503, Zeitüberschreitung, kaputtes JSON, > 4 MB, Weiterleitung), Zwischenspeicher (frisch, veraltet-aber-gekennzeichnet, harte Grenze 150 Tage, Suchtext nur als Hash,
Bereinigung), Medienart-Trennung (82684 Film ≠ Serie), 18+-Filter beim Speichern und beim Ausgeben (auch Direkt-ID), Schlüssel nie in Ausgaben/Datenbank/Protokoll,
Kommandozeile, Seite über HTTP (Seitenleiste, Platzhalter, Fußzeile, keine externen Ressourcen, kein 18+-Hinweis) und die Admin-Karte (Recht, CSRF, Audit).

## GhostGames (gamehub.php, inc/modules/gamehub*.php, tools/gamehub-import.php, Admin → GhostGames)

Nur Attrappen – nie echtes Wikidata, GamerPower, Steam oder echte Feeds: alle Abrufe laufen über `net_fetch()` und werden im Test über
`$GLOBALS['__net_http']` ersetzt (Wegwerf-Ordner, Testkonten; startet kurz einen eingebauten PHP-Server für `gamehub.php`, `admin.php`, `search.php`).
Die Fixtures liegen in `tools/tests/fixtures/gamehub/` (zwei gekürzte echte Feeds, die GamerPower-Antwort).

```bash
php tools/tests/gamehub_test.php                       # SQLite
php tools/ci/my.php tools/tests/gamehub_test.php       # Test-MySQL/MariaDB (GN_TEST_MYSQL_*)
bash tools/tests/gamehub_root_test.sh < /dev/null      # Block gn-gamehub (Befehle, Cron-Zeitplan, install/update, check) – läuft auch in server_root_test.sh
```

Geprüft werden u. a.: Import (Upsert, idempotent, nur Geändertes neu geladen, verschwundene Spiele nur markiert, Blockfehler → „partial“ ohne Löschmarkierung,
HTTP 429 mit Wiederholung, Sperre gegen Parallel-Läufe, unsichere Werte verworfen), Suche/Filter/Seiten/SQL-Einschleusung, Geschwindigkeit mit 180 000 Zeilen (SQLite),
News-Parser (XXE, Entity-Bombe, Skripte, falsche Links, Kürzung auf 300 Zeichen) und Titel-Zuordnung, GamerPower (Cache 1 h, alter Stand bei Ausfall, Filter),
Cheats (Regeln, Links, Tageslimit/Minutenbremse, Moderation mit Recht und Protokoll, Melden ab 3 → zurück in die Warteschlange, Abstimmen, Panik/Wartung),
Merkliste, die Seite über HTTP (CSRF `_csrf` + `_t`, Escaping, 4er-Raster, keine externen Bilder), die Zentrale (Rechte, Feeds, Import anfordern) und das Steam-Titelbild (nur Server-Abruf, nur mit Schalter).

## Zweiter Knoten „nur Wings“ (server/module/69-wings.sh, `ghostnode install --rolle=wings`)

Nur Attrappen (apt, systemd, ufw, docker, certbot, curl, sshd, iptables); der ganze Ablauf läuft als root in einem eigenen Mount-Namespace (`unshare -m`, tmpfs über /etc/ghostnode, /etc/pelican, /usr/local, …) – nie das echte System.

```bash
bash tools/tests/wings_root_test.sh < /dev/null   # läuft auch in server_root_test.sh; ohne root nur der Funktionsteil
```

Geprüft werden u. a.: Eingaben (FQDN, Panel-URL, Ports), YAML-Prüfung (falsche Panel-URL, kaputte YAML, Token nie in Ausgabe/Argumenten), Firewall-Reihenfolge (SSH vor dem Einschalten, Aussperr-Schutz), Hooks (Port 80 nur für ACME), DNS-Sekundär (53 bleibt, update pflegt, check prüft), Debian 12 + Ubuntu, falsche SHA-256 und falscher Docker-Schlüssel → nichts eingebaut, update installiert nie die Webseite.

## GhostMedia-Webhooks (medien_webhook_test.php)

```bash
php tools/tests/medien_webhook_test.php
php tools/ci/my.php tools/tests/medien_webhook_test.php
```

Einzelrecht, Liste, SFW/18+-Trennung, Senden mit Attrappe (nie Discord oder Netz), Bremse, Abbrechen, Not-Aus, Seite, Export, Kontolöschung.

```bash
php tools/tests/medien_webhook_pruefung_test.php   # Schutz-Filter, Ziele, Protokoll, Warteschlange, Bremsen
```
