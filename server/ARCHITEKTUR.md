# Architektur des Root-Skripts (`ghostnode`)

Stand: Dezember 2026. Dieses Dokument beschreibt den heutigen Aufbau von
`server/ghostnode-root.sh` und den geplanten modularen Aufbau. Was noch nicht
umgesetzt ist, steht mit „geplant“. Zeilennummern beziehen sich auf den Stand
dieses Commits und können sich ändern.

## 1. Ziel

- Die zentrale CLI `ghostnode` bleibt erhalten. Einstieg bleibt
  `server/ghostnode-root.sh`.
- Der heutige Monolith (rund 17.200 Zeilen, 31 Blöcke `# >>> gn-NAME` …
  `# <<< gn-NAME`) wird in Dateien aufgeteilt, die per `source` geladen werden.
- Ziel-Layout:

| Pfad | Inhalt | Stand |
|---|---|---|
| `server/ghostnode-root.sh` | Einstieg: Ladereihenfolge, Argumente, Dispatch | heute vorhanden, wird schlanker |
| `server/lib/00-env.sh` | Pfade, Konstanten, Farben (keine Nebenwirkungen) | geplant |
| `server/lib/10-log.sh` | `ok`, `warn`, `die`, `step` | geplant |
| `server/lib/20-conf.sh` | `load_conf` (Konfiguration als Daten lesen, siehe S2/S3) | geplant |
| `server/lib/30-system.sh` | Systemerkennung, Pakete, Benutzer | geplant |
| `server/lib/40-sicherheit.sh` | heutiger Block `gn-sec94` (Signaturprüfung, Update-Schlüssel) | 1:1 vorhanden als Block, Datei geplant |
| `server/lib/50-netz.sh` | Netzwerk- und Firewall-Hilfen | geplant |
| `server/lib/60-sperre.sh` | globale Sperre (S1) | geplant |
| `server/module/<name>.sh` | die heutigen `gn-`-Blöcke, je ein Modul, 1:1 übernommen | geplant |
| `server/libexec/` | Programme, die heute per Heredoc in `/usr/local/sbin` erzeugt werden (`ghostnode-agent`, `-backup`, `-cron`, `-watchdog`, `-docker-fw`, `-run`) | geplant |
| `server/module/module.index` | Liste der Module mit Reihenfolge und Abhängigkeiten | geplant |

Die Nummern 00 bis 60 zeigen die Ladereihenfolge innerhalb von `lib/`.

## 2. Ladereihenfolge

1. `lib/` ohne Nebenwirkungen: nur Funktionen und Konstanten.
2. Argumente und Hilfe auswerten (`--help`, Befehlsliste). Heute: `case "$CMD"`
   für Hilfe, Zeile 433.
3. Befehle, die vor der Konfiguration laufen. Heute gilt das für `waechter`
   und `watchdog` (Zeile 17064, vor `load_conf` in Zeile 17065). Die Zeile
   zum Befehl `dns` steht dagegen nach `load_conf` (Zeile 17232), obwohl der
   Kommentar dort sagt, „sekundaer …“ laufe auch ohne GhostNode-Installation.
   Das ist zu prüfen (unsicher, ob der Kommentar stimmt).
4. `load_conf` (Zeile 497) und Root-Prüfung (Zeile 487). Die Root-Prüfung steht
   heute schon vor dem Laden der Konfiguration.
5. Globale Sperre (geplant, S1).
6. Module laden (`module/*.sh` in der Reihenfolge aus `module.index`).
7. Befehl ausführen.

## 3. Modul-Vertrag

- Kopfzeile mit Zweck, Befehlen, Abhängigkeiten und SPDX-Kennung
  (`AGPL-3.0-only`).
- Beim Laden nur Funktionsdefinitionen und Konstanten. Keine Befehle, keine
  Zuweisungen mit Nebenwirkung, keine Dateien schreiben. Das prüft
  `tools/load-time-code.sh` (siehe Abschnitt 6).
- Eigene Tests unter `tools/tests/<modul>_root_test.sh` mit Mocks.
- Die Marker `# >>> gn-NAME` und `# <<< gn-NAME` bleiben in der Datei. Die
  bestehenden Tests lösen Blöcke anhand dieser Marker heraus. Beim Umbau
  dürfen sie nicht verloren gehen.

## 4. Sicherheitsregeln

- Module und Programme werden nur aus dem signierten Git-Checkout geladen.
  Besitzer ist `root`. Gruppe und Andere haben kein Schreibrecht.
- Signierte Updates (Block `gn-sec94`, Zeilen 666 bis 763) bleiben
  unverändert. Die Prüfung nutzt `UPDATE_SIGNERS` (Zeile 669) und
  `signing_configured` (Zeile 678). Ohne Signaturschlüssel ist nur ein
  bewusst gesetztes `GN_ALLOW_UNSIGNED=1` erlaubt (Zeile 765).
- Geheimnisse liegen zentral in `/etc/ghostnode` (`secrets.env` mit 0600),
  nicht in den Modulen.

## 5. Offene Sicherheitspunkte

| Nr | Befund (geprüft im Skript) | Plan (geplant) |
|---|---|---|
| S1 | Es gibt keine globale Sperre über einen ganzen Lauf. Vorhanden sind nur einzelne Modul-Sperren mit `flock` (z. B. Zeilen 5242, 7422, 13647, 16688). Zwei gleichzeitige `ghostnode`-Läufe können sich deshalb in die Quere kommen. | `60-sperre.sh`: `flock` auf `/run/ghostnode-root.lock` für alle schreibenden Befehle. Lesebefehle ohne Sperre. |
| S2 | `load_conf` führt `setup.conf` und `secrets.env` als Bash aus (Zeilen 499 und 500: `. "$CONF"`, `. "$SECRETS"`). Eine Datei mit fremdem Inhalt wird damit als root ausgeführt. | Nur `KEY=VALUE`-Zeilen mit erlaubten Namen einlesen (Parser ohne `eval`), keine Befehlsauswertung. |
| S3 | `secrets.env` wird mit `set -a` gelesen (Zeile 500). Alle Variablen werden dadurch exportiert und an Kindprozesse weitergegeben. | Nur die benötigten Variablen exportieren, und nur an den Befehl, der sie braucht. |
| S4 | Der NodeSource-Schlüssel wird per `curl … \| gpg --dearmor` (Zeile 835) ohne festen Fingerabdruck-Vergleich eingebaut. | Vor dem Einbau den Fingerabdruck mit `gpg --show-keys` prüfen. Der Wert wird im Kopf des Skripts festgelegt, wie bei den anderen Schlüsseln (Zeilen 110 bis 112, 863, 880). |
| S5 | Der ERR-Trap gibt `$BASH_COMMAND` aus (Zeile 152). Dadurch können Geheimnisse in Befehlszeilen (z. B. Passwörter in Argumenten) im Log oder auf dem Bildschirm landen. | Trap gibt nur Zeile und Funktionsname aus, keinen Befehlstext. |
| S6 | Bei abgebrochener Installation gibt es keinen Zustandsvermerk. In der Suche nach einer Zustandsdatei für die Installation wurde keiner gefunden. | Zustandsdatei `/var/lib/ghostnode/install.state` mit dem letzten erfolgreichen Schritt. `ghostnode install` setzt dort fort. |

**Stand (Dezember 2026, umgesetzt im Einstieg, Tests: `tools/tests/kern_root_test.sh`):**
S1 `gn_lock` (flock auf `/run/ghostnode.lock`, fd 200, Lesebefehle per Liste in `gn_lock_readonly` frei, Hintergrund-Läufe still
übersprungen, sonst bis `--warten=SEK`/`GN_LOCK_WAIT` warten, dann Code 75; Selbst-Update per `exec` erbt die Sperre) ·
S2 `conf_source_ok` (nur Dateien, die nur root ändern kann – Datei, Ordner, Verknüpfungsziel; offen: die erzeugten Programme
aus `gn-cron` lesen `setup.conf` und `backup.d/*.sh` weiter direkt) · S3 Geheimnisse nicht exportiert (`gn_secrets_unexport`) ·
S4 `NODESOURCE_FPR` + `nodesource_key_ok` · S5 `gn_err_trap` (Datei:Zeile + Funktion) · S6 `zs_*` unter `/var/lib/ghostnode/zustand/`
(Vermerk je Schritt; `check`/`bericht` melden einen abgebrochenen Lauf; kein Fortsetzen, der nächste Lauf beginnt von vorn).

## 6. Tests

- `bash -n` auf allen Dateien (Syntax).
- ShellCheck mit `.shellcheckrc` im Repo-Stamm. Dort ist nur `SC1111`
  abgeschaltet, weil die deutschen Anführungszeichen in Meldungen beabsichtigt
  sind.
- Ladezeit-Prüfung: `tools/load-time-code.sh` listet alle Zeilen, die beim
  Laden ausgeführt werden. Ergebnis: `server/ARCHITEKTUR-ladecode.txt`.
- Fingerabdruck: `tools/root-fingerprint.sh` (geplant, noch nicht vorhanden).
  Er bildet eine Prüfsumme über alle Dateien des Skripts, damit unbemerkte
  Änderungen auffallen.
- Golden-Tests: Ausgabe einzelner Befehle gegen gespeicherte Referenzen (geplant).
- Root-Tests: `tools/tests/server_root_test.sh` (vorhanden; laut Projektregel
  mit `< /dev/null` ausführen).
- PHP-Tests auf SQLite und MySQL/MariaDB (Website-Regel).
- Container-Tests (geplant).

## 7. Entscheidungsprotokoll

**ADR-1: Module = vorhandene Blöcke.**
Die `gn-`-Blöcke sind schon getrennt, haben Tests und Marker. Den Umbau macht
man deshalb 1:1 entlang dieser Grenzen. Neue Schnitte würden die Tests und
die Marker brechen.

**ADR-2: kein `commands/`-Ordner.**
Befehle bleiben in ihren Modulen. Ein eigener Ordner für jeden Befehl bringt
viele kleine Dateien und keine Vorteile, weil der Dispatch in
`ghostnode-root.sh` ohnehin zentral bleibt.

**ADR-3: Laden zur Laufzeit aus dem Checkout statt Bündeln.**
Module werden beim Start aus dem signierten Git-Checkout geladen, nicht in
eine einzige Datei gebündelt. So bleibt die Signaturprüfung wirksam, und
Fehler lassen sich einem Modul zuordnen. Der Nachteil ist, dass
`ghostnode update` den Checkout vollständig und signiert holen muss.

**ADR-4: Fingerabdruck-Test.**
Nach dem Umbau soll eine Prüfsumme über alle Skriptdateien zeigen, ob
der Inhalt von einer bekannten Version abweicht. Diese Prüfung ist einfach
und deckt auch Änderungen ab, die Tests nicht erfassen.

## 8. Hinweise zur Ladecode-Liste

- `server/ARCHITEKTUR-ladecode.txt` enthält 590 Zeilen mit Ladezeit-Code.
  Die meisten stehen im Block `KERN`, also außerhalb der Blöcke.
- Die Liste wird mit `tools/load-time-code.sh server/ghostnode-root.sh`
  erzeugt. Die Erkennung ist einfach gehalten (siehe Kopf des Skripts).
  Mehrzeilige Strings werden übersprungen und nur gezählt.
