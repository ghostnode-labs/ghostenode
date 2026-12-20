# GhostChat in der Zentrale

Der Reiter „💬 GhostChat“ (Zentrale → System → 🧩 Dienste → GhostChat-Verwaltung, `inc/admin/ghostchat_tab.php`,
`inc/modules/ghostchat.php`) verwaltet Synapse serverseitig – ohne fremde Oberfläche.
Das bisherige Synapse Admin unter `chat.<domain>/admin/` bleibt vorerst erreichbar.

## Wer darf was

Regel „A“ der Besitzerin (gleich wie Tor und Abgleich, `mxa_synapse_reason`):

- nur RootAdmins (RootAdmin-Liste des Servers) und die Besitzerin,
- die selbst durchs 🔞-Tor kämen (Verified 18+, nicht gesperrt/gebannt) und 2FA haben,
- Anmeldung mit zweitem Faktor (nie aus einer Anmeldung ohne zweiten Faktor),
- nie während „Ansicht als Rolle“, Not-Aus sperrt alles.

**Ansehen** geht damit sofort. **Ändern** braucht zusätzlich eine frische Bestätigung
(Passwort + 2FA bzw. Passkey, 5 Minuten – Formular direkt im Reiter). Jede Änderung:
Formular-Schutz (CSRF), Bestätigungsdialog, Audit-Log; bei Fehlern wird nichts geändert.

🔞-Räume (Ausschluss-Liste des Servers ∪ `chat18_rooms` ∪ Zustand
`dev.ghostnode-labs.adult` nur vom System-Konto) werden nie angezeigt und sind nie
Ziel – auch nicht für die Besitzerin. Ist die Liste nicht lesbar oder ein Raum nicht
prüfbar, bleibt er verborgen. „🔞 GhostStrip Chat“ ist nur ein Platzhalter.

## Zugang zu Synapse

Die Webseite bekommt **nie** das Token des System-Kontos `gnsystem`. Stattdessen stellt
das Root-Script im Abgleich (alle 5 Minuten, `mx_adm_tokens` in
`server/module/71-matrix.sh`) für jede Person, die der Abgleich zum Synapse-Admin
macht, einen **persönlichen, kurzlebigen Zugang für ihr eigenes Matrix-Konto** aus
(Synapse „Als Benutzer anmelden“, höchstens 1 Stunde gültig, nach 30 Minuten erneuert,
der alte wird abgemeldet).

- Datei: `/etc/ghostnode/matrix-admin.env.<GhostID>.token`, 0640 root:<Web-Benutzer>,
  nur vom Root-Script geschrieben (ohne Verweise zu folgen).
- Nie in Befehlszeilen, Protokollen, Datenbank, Audit-Log oder HTML.
- Wer kein Synapse-Admin mehr ist, bei „ghostnode matrix admin aus“ oder fremden
  Dateien: Zugang abgemeldet, Datei gelöscht. Fällt der Abgleich aus, läuft der Zugang
  von selbst ab (fail closed).
- Die Webseite prüft bei jedem Aufbau: Datei gehört root, für Andere nicht lesbar,
  Token gehört zum eigenen Matrix-Konto (whoami + OIDC-Kennung = GhostID) und das
  Konto ist Synapse-Admin.

Voraussetzung: `ghostnode matrix admin an` (Einstellung `matrix-admin.env`). Stand:
`ghostnode matrix admin status` zeigt die Zahl der Zugänge.

## Betrieb

- Server-Mitteilungen setzen die Synapse-Konfiguration `server_notices` voraus.
- Neue Räume und Kategorien sind privat. Ein Eintrag im Raumverzeichnis
  ändert die Beitrittsregeln nicht.
- „Erledigt“ entfernt die Meldung über die Synapse-API. Die Meldung wird
  nicht in einer zweiten Datenbank archiviert.
- Das Löschen eines Raums startet einen asynchronen Auftrag. Eine Annahme
  des Auftrags ist noch keine Bestätigung der abgeschlossenen Löschung.
- Der Space-Baum lädt jeweils eine Ebene. Leere Seiten können nach dem Filtern auftreten.
- Tests: `tools/tests/chatadmin_test.php` (Synapse-Attrappe, Wegwerf-Datenbank) und
  `tools/tests/matrix_root_test.sh` (Ausstellen/Erneuern/Entziehen der Zugänge).
