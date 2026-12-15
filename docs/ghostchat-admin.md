# GhostChat in der Zentrale

Der Reiter unter „Server & Dienste“ benutzt das bestehende GhostChat-Tor
(`mxa_issue_reason`, einschließlich frischer Bestätigung). Bei abgelaufener
Bestätigung ist nur der Weg zurück zur Bestätigung sichtbar. Das bisherige
Synapse Admin bleibt unverändert erreichbar.

## Serverseitiger Zugang

Die Zentrale liest die bestehende Konfiguration aus `mxa_conf_file()`.
Die bisherige Tor-Sitzung enthält nur einen Token-Hash. Dieser lässt sich
nicht für HTTP-Aufrufe verwenden. Für den neuen Reiter ist deshalb je
berechtigter Person eine **separate, serverseitig bereitgestellte Datei**
neben der Konfiguration erforderlich. Der Dateiname entsteht aus dem
Konfigurationspfad, einem Punkt, der numerischen GhostID und `.token`.
Beim Standardpfad also `/etc/ghostnode/matrix-admin.env.<GhostID>.token`.

- Inhalt ist ausschließlich das persönliche Synapse-Zugriffstoken des
  verknüpften lokalen Matrix-Admins. Keine gemeinsamen Zugänge, kein
  Systemkonto. Die Anwendung stellt keine Tokens aus.
- Über die Geheimnisverwaltung des Servers bereitstellen. Gleicher Eigentümer
  wie die Konfiguration, geschützter Ordner, reguläre Datei, Modus 0640
  mit Lesezugriff für den PHP-Pool. Niemals ins Webverzeichnis, Git,
  Befehlsargumente, Protokolle oder Formulare übernehmen.
- Bei Entzug des Zugangs die Datei entfernen und die zugehörige Sitzung in
  Synapse widerrufen. Nur die Datei zu entfernen widerruft das Token nicht.
- Ohne diese Datei, bei ungültiger Zuordnung oder fehlenden Rechten bleiben
  die Daten und Aktionen gesperrt. Die Prüfung umfasst Matrix-Whoami, lokale
  Serverkennung, OIDC-Kennung und Synapse-Adminstatus.

Die zusätzlichen Routen für Hierarchie, Raumverwaltung und Medieninformationen
sind nur aus PHP nutzbar. Die vorhandene Freigabeliste des Browser-Proxys
bleibt unverändert. Die Zentrale zeigt auch der Besitzerin nur Räume mit
erfolgreicher Ausschluss- und Zustandsprüfung. Der Space-Baum lädt jeweils
eine Ebene. Leere Seiten können nach dem Filtern auftreten.

## Betrieb

- Server-Mitteilungen setzen die Synapse-Konfiguration `server_notices` voraus.
- Neue Räume und Kategorien sind privat. Ein Eintrag im Raumverzeichnis
  ändert die Beitrittsregeln nicht.
- „Erledigt“ entfernt die Meldung über die Synapse-API. Die Meldung wird
  nicht in einer zweiten Datenbank archiviert.
- Das Löschen eines Raums startet einen asynchronen Auftrag. Eine Annahme
  des Auftrags ist noch keine Bestätigung der abgeschlossenen Löschung.
- Lokale Tests laufen in `tools/tests/chatadmin_test.php` mit einer
  Synapse-Attrappe und einer Wegwerf-Datenbank.
