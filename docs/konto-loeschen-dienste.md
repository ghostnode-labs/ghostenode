# Konto löschen: angeschlossene Dienste

Stand: 25.12.2026. Was passiert in den Diensten, wenn jemand sein GhostNode-Konto löscht (Art. 17 DSGVO)?
Webseite: `inc/modules/konto_loeschen.php`, `inc/modules/konto_dienste.php`. Server: `server/module/36-kontodienste.sh`
(Block `gn-kontodienste`). Gelesen wurde der Quelltext der fest eingetragenen Versionen; kein Code übernommen.

## Ablauf

1. Die Webseite sperrt das Konto und legt im Schritt „dienste“ je Dienst **einen dauerhaften Auftrag** an (Tabelle
   `konto_dienste`: Konto-Nummer, Dienst, beim Postfach die Adresse). Danach löscht sie ihre eigenen Daten – ohne auf einen Dienst zu warten.
2. **Zwei Freigaben, beide nötig:** der Schalter in der Zentrale → Benutzer → „Dienste mitlöschen“ (nur Besitzerin/RootAdmin) und die Freigabe auf dem
   Server (`ghostnode konto-dienste an`, nur auf der Konsole). Vorgabe **aus**.
   **Es zählt der Schalter in dem Moment, in dem das Konto gelöscht wird,** nicht ein späterer: Bei „aus“ stehen die Aufträge auf `entscheiden` und
   laufen nie von selbst, auch nicht nach Einschalten und `ALLE FREIGEBEN`. Zentrale → Benutzer → „Zu entscheiden“: Konten anhaken, „Ausgewählte zur
   Löschung vormerken“ (Rückfrage mit Anzahl, Protokoll); die Bedenkzeit beginnt dann neu. Bei „an“ gelöschte Konten stehen in `konto_dienste_frei`.
   Fehlt dieser Vermerk nach einer Rückspielung, gilt „zu entscheiden“.
   Eingeschaltet laufen sie frühestens nach der Bedenkzeit (0–72 Stunden, Vorgabe 24). In dieser Zeit lässt sich die Löschung in den Diensten
   zurücknehmen; das Konto auf der Webseite bleibt gelöscht. Danach steht es unter „Frühere Löschungen“ und wird nie von selbst gelöscht.
   „Anhalten“ und „Fortsetzen“ gehen je Konto jederzeit. Ein Dienst, der gerade löscht, führt das noch zu Ende.
3. Der Server-Agent ruft jede Minute `ghostnode konto-dienste auto` auf. Das Skript holt fällige Aufträge (`tools/konto-dienste.php export`),
   fragt vor **jedem** Auftrag noch einmal nach (`darf ID`), löscht und meldet das Ergebnis sofort zurück (`ack`).
   GhostMail löscht die Webseite selbst über ihre lokale Mailcow-Schnittstelle, aber nur auf Zuruf des Skripts (`mail ID`).
   - Eigene Sperre: Updates warten nie auf eine Löschung. Ein Dienst, der gerade aktualisiert wird, wird ausgelassen.
     Läuft das tägliche Backup (`/run/ghostnode-backup.lock`), fällt der ganze Lauf aus.
   - Zeitgrenze 10 Minuten je Auftrag, danach „läuft noch“ und später weiter.
   - **Bremse:** höchstens 10 verschiedene Konten in 24 Stunden. Darüber hält das Skript an und meldet es in der Zentrale. Der Zähler
     `/etc/ghostnode/konto-dienste-bremse.json` gehört root (0600). Ist er unlesbar, wird nichts gelöscht.
   - **Uhr:** Stehen im Zähler Zeiten aus der Zukunft oder ist die Uhr seit dem letzten Lauf um mehr als 5 Minuten gesprungen, hält das Skript an.
     Zeit richtigstellen (`timedatectl`), dann `ghostnode konto-dienste an`. Grenze: Geht die Uhr erst nach einem Neustart vor, fällt das nicht auf.
   - **Freigabe auf dem Server:** `/etc/ghostnode/konto-dienste.an` (root, 0600, an diesen Server gebunden, nie im Backup). Ohne sie löscht das Skript
     nie, egal was die Webseite antwortet. Eine zurückgespielte Datenbank nimmt sie weg (`server/ROOTSERVER.md`, „Rückspiel-Test und Lösch-Protokoll“),
     ebenso eine Pause von mehr als 3 Stunden seit dem letzten Lauf. Die Datei hat eine Zeile für den Umfang und eine feste Schlusszeile: gekürzt oder
     verändert ist sie ungültig. Für alle Konten verlangt `an` die Eingabe `ALLE FREIGEBEN`, für einen Probelauf `FREIGEBEN`.
     Grenze: Entsteht eine Sicherung und wird sie zurückgespielt, ohne dass dazwischen ein Lauf war (etwa eine Minute), ist der Zufallswert gleich und die
     Rückspielung fällt nicht auf; nur die Wiederherstellung im Admin-Bereich und die Root-Befehle melden auch das.
   - **Probelauf:** `ghostnode konto-dienste an --nur=123,456` gilt 24 Stunden und nur für diese (höchstens 5) Konten, danach endet die Freigabe von
     selbst. Alle anderen Aufträge bleiben liegen und verbrauchen keine Frist. Vorher nennt der Befehl Konten, die unbekannt sind, auf der Webseite noch
     bestehen, angehalten sind oder erst entschieden werden müssen. Schalter, Bedenkzeit und Bremse gelten weiter.
4. Ergebnis je Auftrag: **erledigt** (Zeile weg) · **läuft noch** (in 2 Minuten wieder) · **Fehler** (Wiederholung nach 2 Minuten bis
   6 Stunden, nach 14 Tagen „von Hand prüfen“; „läuft noch“ zählt nach 3 Tagen als Fehler – beides ab der ersten Ausführung, nicht ab dem Anlegen) · **von Hand prüfen** (Zentrale → Benutzer, „Erneut versuchen“ / „Von Hand erledigt“).

5. **Liegen bleiben fällt auf:** Ein Auftrag, der 14 Tage nach Ende der Bedenkzeit noch nie ausgeführt wurde, zählt unter „Offene Aufgaben“ und steht mit
   seinem Alter in der Karte, auch bei ausgeschaltetem Schalter. Zugesagt ist die Löschung spätestens innerhalb eines Monats.
6. **Was Mitglieder lesen:** Löschseite und Datenschutzseite sagen „spätestens innerhalb eines Monats“ nur, wenn Schalter und Server-Freigabe für alle
   gelten (`kdl_automatisch()`). Bei „aus“ steht dort die frühere Aussage (GhostSocials nach 30
   Tagen, die übrigen Dienste stillgelegt), und dass das Team entscheidet. Bei „an“ ohne volle Freigabe: gesperrt, gelöscht nach der Freigabe.

## Regeln

- **Zuordnung nur über die feste Kennung** (OIDC-`sub` = Konto-Nummer) bzw. die eigene Zuordnung Konto → Postfach.
  Gleicher Name oder gleiche Mail zählt nie. Nicht eindeutig → nichts löschen, zur Prüfung.
- **Admin-, System- und Notfall-Konten** löscht das Skript nie. War die Person RootAdmin, entzieht der Rechte-Abgleich dem Dienst-Konto
  die Admin-Rolle innerhalb von etwa 10 Minuten; danach hilft „Erneut versuchen“.
- Ein Auftrag geht erst hinaus, wenn das Konto auf der Webseite **weg** ist. Gibt es unter der Nummer (wieder) ein Konto: nichts löschen, prüfen.
- Dienst nicht eingerichtet = erledigt. Dienst nicht erreichbar oder Antwort unlesbar = Fehler, nie „erledigt“.

## GhostSocials: 30 Tage oder Auftrag

Die Webseite meldet GhostSocials jede Kontolöschung, unabhängig von den Aufträgen. Was sie meldet, hängt am Schalter in der Zentrale:

| Schalter | Meldung | Folge in GhostSocials |
|---|---|---|
| **aus** | gelöscht | sofort gesperrt, **nach 30 Tagen löscht GhostSocials selbst**. Anhalten und Zurücknehmen wirken darauf nicht. |
| **an** | nicht aktiv | nur gesperrt, ohne Frist. Gelöscht wird allein über den Auftrag, mit Bedenkzeit, Anhalten, Rücknahme und Bremse. |

- Im Fork ist dafür nichts zu ändern (gelesen: `account_state_worker.rb`, `purge_guard.rb`): „nicht aktiv“ sperrt wie ein Bann und ist von der
  30-Tage-Löschung ausgenommen.
- **Vor dem Einschalten Gemeldetes läuft weiter:** GhostSocials nimmt „gelöscht“ nie zurück. Die Zentrale zeigt je Konto, um welchen Tag GhostSocials
  es selbst löscht. Aufhalten geht nur dort (Moderation → Konten → Sperre aufheben). Meldungen aus der Zeit vor Migration 43 kennt die Tabelle nicht.
  Fragt GhostSocials bei eingeschaltetem Schalter nach so einem Konto, bleibt es dort gesperrt und kommt zur Entscheidung unter „Frühere Löschungen“.
- Was gemeldet wurde, steht in `konto_dienste_sozial` (Nummer, Art, Zeit) und bleibt für das Konto gültig, auch wenn der Schalter danach wechselt.
- Schalter an, aber Freigabe auf dem Server fehlt: Das Konto bleibt gesperrt, bis der Auftrag laufen darf.

## Frühere Löschungen

Vor dieser Erweiterung war zugesagt, die Dienst-Konten nur stillzulegen (GhostSocials: Löschung nach 30 Tagen). Migration 43 merkt sich den Zeitpunkt (Einstellung `kdl_seit`).
Für frühere Löschungen entsteht **nie** von selbst ein Auftrag, auch nicht durch `ghostnode backup nachloeschen`.
Sie stehen in der Zentrale → Benutzer unter „Frühere Löschungen – Dienste von Hand entscheiden“ (nur Besitzerin/RootAdmin, je Konto „Jetzt löschen“).
Erfasst wird, was im Lösch-Protokoll steht oder noch ein Postfach hat. Kommt die Datenbank aus einem Backup vor Migration 43, zählt der Zeitpunkt
der neuen Migration – dann stehen dort auch spätere Löschungen zur Entscheidung, gelöscht wird im Zweifel nichts.

## Sperrfrist für Namen

Benutzername, gültige Aliasse und Postfach-Adressen eines gelöschten Kontos sind 12 Monate gesperrt (`inc/modules/namenssperre.php`): Registrierung,
Umbenennen, Postfach-Antrag, Postfach-Anlage, Alias. Gespeichert ist nur eine HMAC-Prüfsumme mit Ablauf; die tägliche Aufgabe räumt auf.
Freigeben: Zentrale → Benutzer → „Gesperrte Namen“ (nur Besitzerin/RootAdmin, Name eintippen).
In den Diensten kann ein neues Konto den Namen in der Zeit nicht übernehmen, weil es ihn auf der Webseite nicht bekommt. GhostChat, GhostSocials und
GhostPictures geben den Namen auch danach nicht neu her. Alle Dienste ordnen Anmeldungen über die Konto-Nummer zu, nie über den Namen.

## Bestandsaufnahme

| Dienst | Verknüpfung | Löschweg | Was weg ist | Was bleibt und warum |
|---|---|---|---|---|
| **GhostCloud** (Nextcloud) | Benutzer-Kennung = `sub`, Backend `user_oidc` | `occ user:delete` | Dateien, Papierkorb, Versionen, Kalender, Kontakte, Freigaben. Fertig erst, wenn der Ordner weg ist: Storage Box `ncdata/<Nummer>`, sonst lokal; nicht eingehängt oder Box einer anderen Nextcloud = Fehler | Gruppenordner; Dateien, die andere kopiert haben; nach einem Rückweg von der Storage Box die Kopie dort (Hetzner Console) |
| **GhostMail** (Mailcow) | `mailcow_box`, `mailreg_requests` (nur Postfächer, die GhostNode angelegt oder nach Prüfung übernommen hat) | API `delete/mailbox` | Mails, Filter, App-Passwörter, Kalender/Kontakte (SOGo), Aliasse | Mailcow hebt den gelöschten Ordner 5 Tage auf (`MAILDIR_GC_TIME=7200`) |
| **Mail-Programme und Webmail** (Dovecot, Roundcube) | Ordner `/var/vmail/u<Nummer>`; Roundcube führt das Konto unter der Adresse, die die Webseite ausgegeben hat | Ordner löschen; Roundcube `bin/deluser.sh` | Mail-Kopien, Einstellungen, Adressbuch | Gehört die Adresse inzwischen einem anderen Konto, bleiben die Webmail-Einstellungen unberührt |
| **GhostChat** (Synapse) | `user_external_ids` (`oidc-ghostnode`, `sub`) | Admin-API: `user/…/redact`, `users/…/media`, `deactivate` mit `erase`, Zuordnung entfernen | Nachrichten (zurückgezogen), Medien, Name, Bild, Geräte, Schlüssel | Matrix-Adresse bleibt vergeben, damit niemand sie übernimmt; Räume der Person bleiben für die anderen; Nachrichten in Räumen, die sie schon verlassen hatte, zieht Synapse nicht zurück |
| **GhostSocials** (Mastodon) | `identities` (`openid_connect`, `sub`) | wie `tootctl accounts delete`: `DeleteAccountService` ohne E-Mail-Reserve | Beiträge, Medien, Folgen, Anmeldung, E-Mail | Benutzername leer reserviert; Beiträge mit offener Meldung bis zur Entscheidung |
| **GhostPictures** (Pixelfed) und die getrennte zweite Instanz | `user_oidc_mappings.oidc_id` = `sub` | wie Pixelfeds „Konto löschen“: `DeleteAccountPipeline` (Hintergrund); danach leert das Skript Profiltexte, Bildtexte, Inhaltswarnungen, Orte und Medien-Metadaten, die Pixelfed nur ausblendet; Medien ohne Beitrag gehen an Pixelfeds Medien-Job | Bilder, Beiträge, Nachrichten, Folgen, E-Mail | Benutzername reserviert |
| **GhostServers** (Pelican) | `users.oauth->ghostnode` = `sub` | `ServerDeletionService` je eigenem Server (nie erzwungen), dann `User::delete()` | Panel-Konto, eigene Server samt Backups und Datenbanken | **Server mit Mitnutzern:** nur gesperrt, zur Prüfung. Nach Übertragen oder Löschen im Panel: „Erneut versuchen“ |
| **GhostPad** (CryptPad) | Datei `sso_user/GhostID/…/<sub>.json` | **kein Löschbefehl auf dem Server** → Handarbeit, siehe unten | nach dem Archivieren: Anmeldung und Laufwerk | Dokumente sind Ende-zu-Ende-verschlüsselt und keiner Person zuzuordnen |
| **GhostVPN** | `KONTO_ID` je Gerät | `vpn_peer_remove` | Schlüssel und Zugang | – |

Ohne eigenen Auftrag:

- **GhostVoice** (Mumble): keine Konten auf dem Sprachserver, Anmeldung mit Einmal-Token. Kontodaten liegen auf der Webseite.
- **GhostPush**: das Geräte-Konto löscht der Schritt „ghostpush“ der Webseite.
- **GhostGames, GhostMovie, GhostLive, GhostLinks, GhostDrop, GhostTranslate, GhostSearch**: Daten nur auf der Webseite, dort gelöscht.
- **GhostCode, Nitter, Forum**: keine Anmeldung mit der GhostID. Das Forum hat eigene Konten, dort gilt eine eigene Löschung.
- **GhostBot** (Discord): Daten hängen an der Discord-Kennung, nicht am Webseiten-Konto. Die Verknüpfung löscht die Webseite.

## GhostPad von Hand

1. `ghostnode konto-dienste pad <Konto-Nummer>` zeigt den Block-Schlüssel des Kontos.
2. CryptPad → Admin-Bereich → Benutzer: Schlüssel suchen, Konto archivieren.
3. Zentrale → Benutzer: „Erneut versuchen“. Ist die Anmelde-Datei weg, verschwindet der Auftrag.

CryptPad löscht das Archiv nach 15 Tagen. Dokumente ohne Konto verfallen nach 90 Tagen ohne Nutzung.

## Föderation und Sicherungen

- GhostSocials und GhostPictures schicken anderen Servern eine Lösch-Nachricht. Ob diese sie befolgen, liegt nicht bei uns.
- Sicherungen behalten die Daten bis zu ihrem Ablauf. Nach einer Rückspielung – auch eines einzelnen Dienstes – gilt weiter:
  `ghostnode backup nachloeschen`. Der Befehl beauftragt für alle Nummern im Lösch-Protokoll auch die Dienste noch einmal.
  Fehlt zu einer Nummer der Vermerk `konto_dienste_frei` (bei „aus“ gelöscht oder ältere Datenbank), steht sie stattdessen unter „Zu entscheiden“.
  Ist das Lösch-Protokoll nicht beschreibbar, bleibt ein wieder aufgetauchtes Konto stehen und wird als „noch offen“ gemeldet.
- `ghostnode … remove` behält die Daten eines Dienstes. Wird er wieder eingerichtet, beauftragt der Server die protokollierten Nummern von selbst noch einmal.
- **Grenze GhostMail:** Im Lösch-Protokoll stehen keine Adressen. Wird nur Mailcow aus einer Sicherung zurückgeholt, tauchen Postfächer
  gelöschter Konten wieder auf und müssen von Hand gelöscht werden (Mailcow → Postfächer ohne Konto auf der Webseite).
  Wird auch die Datenbank der Webseite zurückgeholt, läuft alles automatisch. Dasselbe gilt für Webmail-Einstellungen.
- Die Namen in Protokollen der Dienste (z. B. Webserver, Synapse) verschwinden mit deren üblicher Aufbewahrung.
