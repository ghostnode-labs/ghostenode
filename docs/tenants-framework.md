# Mandanten: eigene Instanz für andere Communities – Rahmen

> **Entscheidungspapier für den Owner (GhostNode Labs).** Stand: 29.11.2026, Webseite 9.4.
> Nichts davon ist umgesetzt. Mandanten (eigene Instanzen) werden erst gebaut, wenn die offenen Punkte in Abschnitt 10 entschieden sind.
> Was es schon gibt, ist der **verwaltete Raum** („Community-Räume“, `spaces.php`) – siehe Abschnitt 2.

## 1. Worum es geht

Andere Communities (VRChat-Gruppen, Clubs, Discord-Runden), die nicht von GhostNode betrieben werden, möchten Werkzeuge von GhostNode nutzen:
Mitgliederverwaltung, Termine, Regeln, Moderation – manche auch mit eigener Adresse, eigenem Aussehen und getrennten Daten.

Dafür gibt es zwei Wege:

| | **A. Verwalteter Raum (gibt es ab 9.4)** | **B. Eigene Instanz / Mandant (nicht umgesetzt)** |
|---|---|---|
| Was | Ein Bereich *innerhalb* von ghostnode-labs.dev (`spaces.php?s=<kürzel>`) | Eine eigene Installation oder ein abgetrennter Mandant mit eigener Adresse (z. B. `club.example` oder `<name>.ghostnode-labs.dev`) |
| Konten | GhostNode-Konten (ein Konto für alles) | eigene Benutzer je Instanz oder GhostNode-Login per OIDC |
| Daten | gemeinsame Datenbank, streng nach Raum getrennt (jede Abfrage mit `space_id`, Rolle im Raum serverseitig geprüft) | eigene Datenbank (bzw. eigenes Schema/Präfix), eigene Uploads, eigene Backups |
| Aussehen | GhostNode-Design, Name/Beschreibung/Regeln frei | eigenes Logo, Farben, ggf. eigene Startseite |
| Funktionen | Mitglieder, Rollen, Termine, Regeln, Anfragen, Pinnwand, Auto-Moderation, Protokoll, Einladungen, Export/Löschen | alles von A plus ggf. Wiki, Poster, VIP-Listen, Bot-Anbindung, eigene Admins |
| Aufwand für GhostNode | gering (gleiche Software, gleicher Betrieb) | hoch (Betrieb, Updates, Support, Recht je Instanz) |
| Kosten | im normalen Betrieb enthalten | eigener Server-/Speicher-Anteil, Domains, Zertifikate, Zeit |

**Empfehlung:** Zuerst A sammeln lassen (Nachfrage, Missbrauch, Support-Aufwand beobachten). B nur für wenige, bekannte Partner – und erst, wenn die Punkte unten entschieden sind.

## 2. Was der verwaltete Raum (A) schon abdeckt

Umgesetzt in `inc/modules/spaces.php`, `spaces.php`, `inc/modules/automod.php`, `moderation.php`, Admin → „🏘 Community-Räume“ und „🤖 Auto-Moderation“:

- **Opt-in:** Der Dienst ist aus, bis die Webseite ihn einschaltet (Admin, Recht `spaces.manage`). Wer einen Raum anlegt, bestätigt die Bedingungen (Version wird gespeichert).
- **Rollen nur für den Raum:** Mitglied < Moderation < Verwaltung < Besitzer:in. Jede Aktion prüft die Rolle *in genau diesem Raum*; Rechte der Webseite (auch Administrator) geben keinen Zugriff auf Mitglieder, Pinnwand, Warteschlange oder Protokoll eines Raums.
- **Funktionen:** Mitgliederliste, Beitritt offen / mit Anfrage / nur mit Einladungslink, Termine (öffentlich oder nur Mitglieder), Regel-Seite, Pinnwand mit Kommentaren, Einladungslinks (Anzahl, Ablauf), Sperren mit Grund, Moderations-Protokoll (400 Tage) + Protokoll der Webseite.
- **Automatische Moderation mit Mensch-Kontrolle:** je Raum einstellbar; die Maschine kann nur markieren, zurückhalten oder bis zur Prüfung ausblenden – nie löschen oder sperren. Entscheidung, Grund, Hinweis an die Person, Einspruch (Vier-Augen) liegen beim Team des Raums.
- **Datenhoheit:** Die Besitzer:in exportiert alles (JSON) und löscht den Raum samt allen Daten. Jede Person exportiert/löscht ihre eigenen Daten über das Datenschutz-Center. Konto gelöscht → eigene Räume gehen an die dienstälteste „Verwaltung“, sonst werden sie gelöscht.
- **Missbrauch:** Melden an GhostNode (Grund + Hinweis); GhostNode kann einen Raum mit Grund sperren – sieht dabei nur Eckdaten. Gesperrt heißt: keine Inhalte sichtbar, keine Aktionen; Export und Löschen bleiben möglich.
- **Grenzen:** Kontoalter, Räume je Konto, 1 neuer Raum je 24 Std., 20 Aktionen/Minute, 10 Beitritte/Anfragen je Tag, 30 Beiträge/Stunde und Raum, 20 aktive Einladungen je Raum, 100 geplante Termine je Raum.
- **Keine 18+-Inhalte** in Räumen (Bedingungen, Meldegrund). Altersprüfung und NSFW-Trennung der Webseite bleiben unverändert.

Nicht in A: eigene Domain, eigenes Design, eigene Admins außerhalb des Raums, VRChat-Gruppen-Moderation (bräuchte die VRChat-Sitzung der Person; die Gruppen-ID wird nur angezeigt und nicht geprüft), Bot-Anbindung je Raum.

## 3. Betrieb (für B)

Zu entscheiden:

1. **Form:**
   - *B1 – Mandant in der bestehenden Installation:* gleiche Software, Daten über ein Mandanten-Präfix getrennt (die DB-Schicht kennt Präfixe bereits für MySQL), eigene Host-Namen per Virtual Host. Ein Update für alle.
   - *B2 – eigene Installation je Community auf dem GhostNode-Server:* `ghostnode install --rolle=…` je Instanz, eigene DB, eigener Systembenutzer, eigener PHP-FPM-Pool. Bessere Trennung, mehr Aufwand.
   - *B3 – Selbst-Hosting durch die Community:* GhostNode liefert nur die Software (AGPL-3.0-only beachten: Quelltext-Pflicht bei Änderungen), betreibt nichts. Kein Datenschutz-Risiko für GhostNode, aber Support-Fragen.
2. **Updates:** B1 automatisch mit `ghostnode update`; B2 gestaffelt (erst GhostNode, dann Instanzen); Migrationen müssen je Instanz laufen und additiv bleiben.
3. **Backups:** je Instanz eigener Dump in `/var/backups/ghostnode/<instanz>/`, 14 Tage; Wiederherstellung nur für die jeweilige Instanz; Backups verschlüsselt, wenn sie den Server verlassen.
4. **Überwachung:** Status-Seite je Instanz, Speicher-/Anfrage-Grenzen (Quoten), Ratenbegrenzung je Instanz.
5. **Ende:** Kündigungsfrist, Export für die Community, Löschung aller Daten (inkl. Backups nach Ablauf der Aufbewahrung), Bestätigung der Löschung.
6. **Zugang von GhostNode:** wer bei GhostNode darf in welche Instanz (nur Betrieb, kein Lesen von Inhalten ohne Anlass), Protokollierung, 2FA Pflicht.

## 4. Verantwortung

| Bereich | Community | GhostNode |
|---|---|---|
| Inhalte, Regeln, Moderation im Raum/in der Instanz | ✔ verantwortlich | stellt Werkzeuge; handelt bei Meldungen rechtswidriger Inhalte (Sperren) |
| Mitglieder-Daten (wer ist dabei, Anfragen, Sperren) | ✔ entscheidet über Zweck und Umfang | verarbeitet technisch |
| Konten, Anmeldung, Sicherheit der Software | – | ✔ |
| Betrieb, Verfügbarkeit, Backups | – (bei B3: ✔) | ✔ (A, B1, B2) |
| Antworten auf Auskunfts-/Löschanfragen zu Raum-Daten | ✔ (Export/Löschen sind eingebaut) | unterstützt, leitet weiter |
| Missbrauch der Plattform (Spam, Phishing, Hass) | meldet, moderiert | ✔ sperrt, dokumentiert |

Festzulegen: Ansprechperson je Community (Pflicht ab B), Erreichbarkeit, Eskalation bei rechtswidrigen Inhalten (Frist, Vorgehen), was passiert, wenn die Community nicht reagiert.

## 5. Datenschutz (DSGVO)

> Keine Rechtsberatung – vor dem Start von B mit einer fachkundigen Stelle prüfen lassen.

- **Rollen:**
  - *Konten der Webseite* (Anmeldung, Profil): GhostNode ist **Verantwortlicher**.
  - *Daten eines Raums/einer Instanz* (Mitgliedschaft, Anfragen, Beiträge, Termine, Sperren, Protokoll): Die Community entscheidet über Zweck und Mittel → sie ist **Verantwortliche**, GhostNode **Auftragsverarbeiter** (Art. 28 DSGVO).
  - Bei A sind Teile verschränkt (gemeinsames Konto, gemeinsame Plattform) – ggf. **gemeinsame Verantwortlichkeit** (Art. 26) für die Plattform-Funktionen; das sollte die Datenschutzerklärung (`datenschutz.php`, `inc/modules/privacy.php`) klar beschreiben.
- **AV-Vertrag (Auftragsverarbeitungsvertrag):** Pflicht für B (B1/B2), empfehlenswert für A, sobald Communities mit vielen Mitgliedern oder Vereine/Firmen dabei sind. Inhalt: Gegenstand, Dauer, Art der Daten, technische und organisatorische Maßnahmen (TOM), Unterauftragnehmer (Hoster), Löschung/Rückgabe, Kontrollrechte, Meldung von Datenpannen (72 Std.).
- **TOM (schon vorhanden bzw. für B nötig):** HTTPS, Sicherheits-Header, CSRF-Schutz, Ratenbegrenzung, Rollen je Raum, Protokoll, verschlüsselte externe Backups, 2FA für Admins; für B zusätzlich getrennte DB/Systembenutzer und dokumentierter Zugriff von GhostNode.
- **Datensparsamkeit:** In Räumen nur Konto-Nummer, Anzeigename, Texte und Zeitpunkte. Keine E-Mail-Adressen im Raum-Export. Auto-Moderation speichert für Raten/Doppelungen nur Zeitpunkt + Prüfsumme (2 Tage), nicht den Text; Protokoll 400 Tage.
- **Betroffenenrechte:** Auskunft/Export und Löschen über das Datenschutz-Center (eigene Daten) und über den Raum-Export/-Löschen (Community). Transparenz bei Moderation: Hinweis mit Grund, Einspruch (`moderation.php`).
- **Automatisierte Entscheidungen (Art. 22):** Die Auto-Moderation trifft keine endgültige Entscheidung mit rechtlicher oder ähnlich erheblicher Wirkung – sie hält nur zur menschlichen Prüfung an. Das sollte so bleiben.
- **Plattform-Pflichten (Digital Services Act):** Melde-Weg für rechtswidrige Inhalte (vorhanden), Begründung bei Sperren (vorhanden), Einspruchsmöglichkeit (bei Inhalten vorhanden; für Raum-Sperren durch GhostNode noch festzulegen), ggf. Transparenzbericht.
- **Drittland:** Server-Standort und Hoster in der Datenschutzerklärung nennen; bei B keine Unterauftragnehmer außerhalb der EU ohne Prüfung.

## 6. Missbrauch

- Meldeweg je Raum an GhostNode (vorhanden), für B zusätzlich eine öffentliche Kontaktmöglichkeit je Instanz.
- Stufen: Hinweis an die Community → Frist → Sperre des Raums/der Instanz → Löschung (nur nach Ablauf und mit Export-Angebot; Ausnahme: offensichtlich rechtswidrige Inhalte).
- Kein Hosten von 18+-Inhalten für fremde Communities (die 18+-Bereiche bleiben an die Altersprüfung der Webseite gebunden und sind für Räume/Instanzen nicht freigeschaltet).
- Schutz vor Nachahmung: keine Räume/Instanzen, die sich als GhostNode oder als andere Community ausgeben (reservierte Kürzel, Meldegrund „gibt sich als andere Community aus“).
- Protokolle für Beweissicherung (Aufbewahrung festlegen) – ohne die Inhalte länger als nötig zu behalten.

## 7. Kosten

Zu entscheiden: kostenlos, Spende (Ko-fi/Patreon), fester Beitrag oder nur für Partner.

Grobe Treiber für B: Speicher (Uploads, Backups), Rechenzeit (PHP-FPM-Pool je Instanz), Domains/Zertifikate (Let's Encrypt kostenlos, eigene Domains der Community), Support-Zeit (realistisch der größte Posten), rechtliche Prüfung (AV-Vertrag-Vorlage einmalig). Für A fallen kaum Zusatzkosten an.

Wenn Geld fließt: Rechnungen, Steuern, Verbraucherrecht (Widerruf), Haftung und Verfügbarkeit (SLA) – das macht B deutlich verbindlicher als A.

## 8. Technische Voraussetzungen für B

- **Mandanten-Kennung** in jeder Anfrage (Host-Name → Mandant), alle Abfragen mit Mandanten-Filter oder eigene DB je Mandant; Tests, die Querzugriffe ausschließen (wie `tools/tests/spaces94_test.php` für Räume).
- **DB-Schicht:** Präfix je Mandant (`inc/core/database.php` kennt Präfixe bereits für MySQL), SQLite: eigene Datei je Mandant; Migrationen je Mandant.
- **Konfiguration je Mandant:** eigene Einstellungen, eigene Geheimnisse in `/etc/ghostnode/<mandant>/` (nie im Git), eigene Mail-Absender.
- **Login:** GhostNode-Konto per OIDC (vorhanden für das Panel: `inc/modules/oidc.php`) oder getrennte Konten; Admin-Rechte je Mandant, nie mandantenübergreifend.
- **Uploads/Backups** getrennt; `ghostnode backup` und `ghostnode update` müssen Mandanten kennen.
- **Server-Skript:** `ghostnode tenant add|remove|list|backup` (Virtual Host, Zertifikat, DB, Systembenutzer, FPM-Pool) – mit gepinnten Versionen und gleicher Härtung wie die Hauptinstallation.
- **Design:** Theme je Mandant nur über die vorhandenen Theme-Mechanismen; Kontrast-Regeln (≥ 4,5:1) und 4-Spalten-Raster gelten weiter.
- **Lizenz:** AGPL-3.0-only – wer eine geänderte Fassung als Dienst anbietet, muss den Quelltext anbieten; bei B3 in die Bedingungen schreiben.

## 9. Vorgeschlagene Reihenfolge

1. A (Community-Räume) einschalten, Bedingungen und Datenschutzerklärung um die Räume ergänzen.
2. 3–6 Monate beobachten: Anzahl Räume, Meldungen, Support-Anfragen, Wünsche nach eigener Domain/eigenem Design.
3. AV-Vertrag-Vorlage und Bedingungen für B erstellen (lassen).
4. B1 (Mandant in der bestehenden Installation) als Pilot mit einem bekannten Partner – oder B3 (Selbst-Hosting) als Angebot ohne Betriebsverantwortung.
5. Erst danach entscheiden, ob B2 nötig ist.

## 10. Offene Entscheidungen für den Owner

- [ ] Soll B überhaupt angeboten werden? Wenn ja: B1, B2 oder B3?
- [ ] Wer darf B bekommen (nur Partner, auf Anfrage, alle)?
- [ ] Kostenmodell (kostenlos / Spende / Beitrag)?
- [ ] Wer ist bei GhostNode Ansprechperson für Datenschutz und Missbrauch?
- [ ] AV-Vertrag-Vorlage: selbst erstellen oder prüfen lassen?
- [ ] Bedingungen für Räume (A) final formulieren und in die Datenschutzerklärung übernehmen – vor dem Einschalten des Dienstes.
- [ ] Einspruch gegen Raum-Sperren durch GhostNode: Weg und Frist festlegen.
- [ ] Aufbewahrung von Protokollen nach Raum-Löschung (derzeit: nur der Eintrag „Raum gelöscht“ im Protokoll der Webseite).
