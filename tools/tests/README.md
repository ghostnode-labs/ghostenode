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

## Gameserver-Panel (Pelican): OIDC-Anmeldung, Widget „🎮 Gameserver“, Admin-Karte

Nur Testdaten und ein Mock-Panel (eingebauter PHP-Server mit mehreren Workern) – kein echtes Panel, keine echten Konten:

```bash
php tools/tests/pelican_test.php                # SQLite
php my.php tools/tests/pelican_test.php         # gleiche Tests gegen ein lokales Test-MySQL
```

Geprüft: Recht `panel.access`, Migration (oauth_codes.oidc, oauth_apps.req_perm), Panel-App idempotent (+ `--rotate`), id_token (RS256, JWKS, nonce, sub, email),
nur Konten mit Recht, normale OAuth-Apps unverändert, API-Schlüssel verschlüsselt je Konto, Client-API nur mit eigenem Schlüssel, Start/Stopp nur per POST +
gleiche Herkunft + Anmeldung + Recht, Admin-Karte.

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
