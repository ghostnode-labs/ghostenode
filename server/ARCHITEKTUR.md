# Architektur des Root-Skripts (`ghostnode`)

Stand: Dezember 2026. Dieses Dokument beschreibt den Aufbau von
`server/ghostnode-root.sh` (Einstieg), `server/lib/` (Kern) und `server/module/`.
Was noch nicht umgesetzt ist, steht mit „geplant“. Zeilennummern in den
Abschnitten 4 und 5 stammen aus dem früheren Einzelskript.

## 1. Ziel

- Die zentrale CLI `ghostnode` bleibt erhalten. Einstieg bleibt
  `server/ghostnode-root.sh`.
- Der frühere Monolith (rund 17.200 Zeilen, Blöcke `# >>> gn-NAME` …
  `# <<< gn-NAME`) ist in Dateien aufgeteilt, die per `source` geladen werden.
- Ziel-Layout:

| Pfad | Inhalt | Stand |
|---|---|---|
| `server/ghostnode-root.sh` | Einstieg: Shebang/`set`, Lader (`gn_quelle_ok`, `gn_lib_ok`, `gn_modul_ok`), Hilfe-Text + Befehl `ghostnode` (Vervollständigung), Argumente, Root-/Systemprüfung, Dispatch | vorhanden (~720 Zeilen) |
| `server/lib/10-konstanten.sh` | Pfade, Repositorys, feste Ports (nur Zuweisungen) | vorhanden |
| `server/lib/20-ausgabe.sh` | Farben, `step`/`ok`/`warn`/`fail`/`die`, ERR-Trap `gn_err_trap` (S5), Zustand `zs_*` (S6) | vorhanden |
| `server/lib/30-sperre.sh` | `want` (welche Teile laufen) und globale Sperre `gn_lock*` (S1) | vorhanden |
| `server/lib/40-konfig.sh` | `rand`, `conf_source_ok` (S2), `load_conf`, `gn_secrets_unexport` (S3), `ask`, `save_kv`, `SECRET_VARS`/`CONF_VARS`, `ask_config`/`ask_secrets`, Voice-Schlüssel | vorhanden |
| `server/lib/50-dienste.sh` | `svc`, `is_active`, `nosd_*`, `php_ver`, `public_ip`, `dns_ok`, `git_as` | vorhanden |
| `server/lib/60-signatur.sh` | Signaturpflicht für Updates (`GN_ALLOW_UNSIGNED`, `ssh_key_only_session`) – braucht `signing_configured` aus Modul `02-sec94` | vorhanden |
| `server/lib/70-umgebung.sh` | `detect_env`, `apply_role`, Ports, Pakete, Node.js mit festem Fingerabdruck (S4), Lizenz-Schlüssel der Webseite | vorhanden |
| `server/module/NN-name.sh` | die `gn-`-Blöcke, je ein Modul, 1:1 übernommen (55 Module) | vorhanden |
| `server/libexec/` | Programme, die nach `/usr/local/sbin` installiert werden (`ghostnode-agent`, `-backup`, `-cron`, `-watchdog`, `-docker-fw`, `-run`) | vorhanden |
| `server/module.index` | Befehl → benötigte Module (Laden bei Bedarf) | bewusst nicht umgesetzt, siehe Abschnitt 9 |

Die Nummern zeigen die Ladereihenfolge innerhalb von `lib/` bzw. `module/`. Der Kern wurde 1:1 aus dem Einstieg
verschoben; jede `lib/`-Datei wird an genau der Stelle geladen, an der ihr Code vorher im Einstieg stand (Reihenfolge des
Ladezeit-Codes unverändert, Beweis: `tools/root-fingerprint.sh`). Einzige Ausnahme im Kern: die Zeile `LAVALINK_PORT=…`
steht jetzt am Ende von `module/10-bot.sh` – an derselben Stelle der Ladereihenfolge (direkt nach Modul 10).

## 2. Ladereihenfolge

Tatsächliche Reihenfolge (Einstieg `server/ghostnode-root.sh`, vollständige Liste: `server/ARCHITEKTUR-ladecode.txt`):

1. `set -Eeuo pipefail`, `umask`, Lader (`GN_MOD_DIR`, `GN_LIB_DIR`, `gn_quelle_ok`).
2. `lib/10-konstanten`, `lib/20-ausgabe` (ab hier ERR-Trap), `module/01-socialapi-quellen`.
3. Hilfe (`show_help`, `install_cli`) und Ausstieg bei `help`; Argumente (`--warten=`, Optionen).
4. `lib/30-sperre` (Funktionen, Sperre noch nicht geholt); Root- und Systemprüfung (bleibt im Einstieg).
5. `lib/40-konfig`, `lib/50-dienste`, `module/02-sec94`, `lib/60-signatur`, `lib/70-umgebung`.
6. `module/03` … `module/56` (alle Module, feste Reihenfolge = Dateiname).
7. Abschnitt „Befehle“: `gn_lock` (S1), Wächter- und Windows-App-Befehle (vor `load_conf`), `load_conf`, `detect_env`,
   `apply_role`, Dispatch `case "$CMD"`.

Der Befehl `dns` steht nach `load_conf`, obwohl der Kommentar dort sagt, „sekundaer …“ laufe auch ohne
GhostNode-Installation (unverändert offen, unsicher, ob der Kommentar stimmt).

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

- Kern (`lib/`), Module und Programme werden nur aus dem signierten Git-Checkout geladen.
  Besitzer ist `root`. Gruppe und Andere haben kein Schreibrecht.
- Lader `gn_quelle_ok ORDNER DATEI` (gemeinsam für `gn_lib_ok` und `gn_modul_ok`): Datei fehlt → Abbruch. Als root:
  Link, fremder Besitzer, für Andere oder eine fremde Gruppe beschreibbar (Datei oder Ordner) → Rechte korrigieren und
  diesen Lauf abbrechen; nur für die Gruppe root beschreibbar → korrigieren, einmal je Ordner warnen, weiter. Jeder Ordner
  wird einmal je Lauf geprüft. Besitzer/Gruppe/Rechte holt der Lader mit einem `stat` je Ordner (früher 3–4 Prozesse je
  Datei); was dabei als „nur root schreibt“ gilt, kann bis zum Laden niemand außer root ändern. Übergeordnete Ordner
  (`server/`, Checkout) prüft der Lader wie bisher nicht.
- Installation und Updates bringen `lib/` genauso mit wie `module/`: `server/install.sh` und `server/ghostnode-ns2.sh`
  klonen das ganze Repository, `ghostnode update` (Modul `11-selfupdate`, Signaturprüfung `02-sec94`) holt den ganzen
  Checkout per Fast-Forward, `/usr/local/bin/ghostnode` ist eine Verknüpfung auf den Checkout (`readlink -f` →
  `GN_MOD_DIR`/`GN_LIB_DIR`), `tools/selfhost-pack.sh` packt `server/` vollständig ein. Nirgends werden einzelne
  Dateien des Root-Skripts kopiert.
- Signierte Updates (Block `gn-sec94`, Zeilen 666 bis 763) bleiben
  unverändert. Die Prüfung nutzt `UPDATE_SIGNERS` (Zeile 669) und
  `signing_configured` (Zeile 678). Ohne Signaturschlüssel ist nur ein
  bewusst gesetztes `GN_ALLOW_UNSIGNED=1` erlaubt (Zeile 765).
- Geheimnisse liegen zentral in `/etc/ghostnode` (`secrets.env` mit 0600),
  nicht in den Modulen.

## 5. Sicherheitspunkte (Befund aus dem Review – inzwischen umgesetzt, Stand darunter)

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
S2 `conf_source_ok` (nur Dateien, die nur root ändern kann – Datei, Ordner, Verknüpfungsziel); die Programme in `server/libexec/`
haben je eine eigene Prüfung mit derselben Regel (Tests: `tools/tests/libexec_trust_root_test.sh`): Backup überspringt unsichere
Hooks/`old-db.cnf`/Empfänger/`backup.conf` laut und endet mit Code 4 („gespeichert, aber unvollständig“ – Updates mit Vorab-Backup
brechen dann ab), Wächter läuft mit Vorgaben weiter (rc=1), Cron startet `cron.php` ohne sichere `web.env` nicht, der Agent lehnt
Aufträge bei unsicherer Superuser-Liste, OTP-Schlüssel, Freigabe-Ordner, Seal-Schlüssel oder unsicherem Root-Script ab · S3 Geheimnisse nicht exportiert (`gn_secrets_unexport`) ·
S4 `NODESOURCE_FPR` + `nodesource_key_ok` · S5 `gn_err_trap` (Datei:Zeile + Funktion) · S6 `zs_*` unter `/var/lib/ghostnode/zustand/`
(Vermerk je Schritt; `check`/`bericht` melden einen abgebrochenen Lauf; kein Fortsetzen, der nächste Lauf beginnt von vorn).

**Weitere Funde aus dem Sicherheits-Review (behoben):** Lader lädt als root keine Datei, die ein anderer Benutzer ändern konnte
(Link, fremder Besitzer, o+w, fremde Gruppe mit g+w – Rechte korrigieren, Lauf abbrechen); Server-Code-Schlüssel nie auf der
Kommandozeile (`agent-2fa`); keine feste Datei in `/tmp` (`ssh_reload`); Agent übersteht verschwundene Auftragsdateien.

**Offen (Entscheidung der Besitzerin):** `update` aus der Zentrale ruft das Skript ohne `--auto` auf – ohne Schlüssel in
`update-signers` wird dann unsigniert aktualisiert. Vorschlag: Agent-Aufrufe kennzeichnen und dann „ohne Schlüssel kein Update“.

## 6. Tests

- `bash -n` auf allen Dateien (Syntax).
- ShellCheck mit `.shellcheckrc` im Repo-Stamm. Dort ist nur `SC1111`
  abgeschaltet, weil die deutschen Anführungszeichen in Meldungen beabsichtigt
  sind.
- Ladezeit-Prüfung: `tools/load-time-code.sh` listet alle Zeilen, die beim
  Laden ausgeführt werden. Ergebnis: `server/ARCHITEKTUR-ladecode.txt`.
- Fingerabdruck: `tools/root-fingerprint.sh` lädt Einstieg + `lib/` + Module ohne Befehle auszuführen und bildet
  Prüfsummen über `declare -f`/`declare -p`/`trap -p`. Laufzeit-Zustand des Laders (`GN_LADER`, `GN_LADER_UID`)
  ist ausgenommen (Dateirechte des Checkouts, Reihenfolge hängt vom Pfad ab).
- Golden-Tests: `tools/tests/golden_root_test.sh` (Hilfe, Tab-Vervollständigung, Fingerabdruck gegen
  `tools/tests/golden/`).
- Lader-Regeln für `lib/` und `module/`: `tools/tests/modul_root_test.sh`.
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

- `server/ARCHITEKTUR-ladecode.txt` enthält 818 Zeilen mit Ladezeit-Code in echter Ladereihenfolge
  (`DATEI:ZEILE`, Einstieg 311 Zeilen, davon die meisten im Dispatch; `lib/` und Module folgen an ihrer Ladestelle).
- Die Liste wird mit `bash tools/load-time-code.sh > server/ARCHITEKTUR-ladecode.txt` erzeugt; das Werkzeug folgt den
  Ladezeilen `gn_lib_ok`/`gn_modul_ok`. Die Erkennung ist einfach gehalten (siehe Kopf des Skripts).
  Mehrzeilige Strings werden übersprungen und nur gezählt. Bei `module/40-speicher.sh` und `module/47-instagram.sh`
  verliert sie den Klammerstand (verschachtelte Anführungszeichen in `$(…)`) und meldet das als WARNUNG – der Rest
  dieser beiden Dateien fehlt in der Liste (Grenze des Werkzeugs, kein Fehler im Skript).

## 9. Laden bei Bedarf (`module.index`) – bewusst nicht umgesetzt

Messung (Dezember 2026, Container mit 4 Kernen, als root, Median aus 21 Läufen):

| Lauf | vorher | nachher |
|---|---|---|
| `ghostnode help` (Kern + Modul 01) | 30 ms | 29 ms |
| alles laden bis „Befehle“ (Einstieg gekürzt wie im Fingerabdruck) | 570 ms | 106 ms |
| `ghostnode ui-katalog` (alles laden + Katalog) | 607 ms | 168 ms |

Gemessen wurde außerdem: alles laden ohne Lader-Prüfung 82 ms, nur Parsen aller Module 106 ms. Die Startzeit lag also
fast ganz im Lader (3–4 Prozesse je Datei: `id`, `stat`, `find`). Seit `gn_quelle_ok` einen `stat` je Ordner nutzt,
kostet das Laden aller Module rund 75 ms mehr als `help`. Mehr könnte Laden bei Bedarf nicht sparen.

Dem stehen Risiken gegenüber: 23 der 35 Module mit Ladezeit-Zuweisungen haben Werte, die andere Dateien nutzen;
43 von 55 Modulen rufen Funktionen anderer Module (133 Verbindungen; `check` allein 9 Module). `install`, `update`,
`check`, `bericht`, Cron, Agent und `ui-katalog` bräuchten ohnehin alles. Ein fehlender Eintrag im Index fiele erst
zur Laufzeit auf („command not found“ mitten in einem Update). Entscheidung: kein `module.index`, alle Module werden
immer geladen. Neu bewerten, wenn das Laden aller Module über ~300 ms steigt.
