---
title: GhostLinks – Kurzlinks und QR-Codes
summary: Lange Adressen kürzen und QR-Codes gestalten. Der Generator läuft in deinem Browser.
---

## Was ist das?

GhostLinks hat zwei Teile:

- **Kurzlinks:** kurze Adressen, die auf dein Ziel weiterleiten. Du kannst das Ziel später ändern.
- **QR-Codes:** ein Generator für QR-Codes, zum Beispiel für Plakate oder Visitenkarten.

Den QR-Code-Generator kannst du ohne Anmeldung nutzen. Für Kurzlinks brauchst du ein Konto mit dem Recht **GhostLinks**.

## Kurzlink anlegen

1. Öffne **GhostLinks** über **Mehr ▾** (Gruppe Werkzeuge) und wähle den Reiter **Meine Links**.
2. Trage unter **Ziel (http oder https)** die Adresse ein, zum Beispiel `https://…`.
3. Wähle unter **Eigenes Kürzel** ein Kürzel. Lässt du das Feld leer, wird ein zufälliges Kürzel erstellt.
4. Wähle **Kurzlink anlegen**.

Einen **Titel** und unter **Mehr Optionen** eine **Notiz** kannst du auch eintragen. Beides siehst nur du.

## Ziel ändern

1. Suche den Link unter **Meine Links** und öffne **Bearbeiten**.
2. Ändere das Ziel oder andere Angaben.
3. Wähle **Speichern**.

Der Kurzlink bleibt gleich. Ein gedruckter QR-Code funktioniert also weiter.

Du kannst einen Link auch ausschalten (**Ausschalten**) und wieder einschalten (**Einschalten**). Mit **Löschen** entfernst du ihn. Gedruckte QR-Codes zu einem gelöschten Link funktionieren danach nicht mehr.

## Ablauf festlegen

Unter **Mehr Optionen** stellst du ein:

- **Läuft ab (leer = nie):** ab diesem Zeitpunkt führt der Link nicht mehr weiter.
- **Höchstzahl Aufrufe (0 = ohne):** nach so vielen Aufrufen ist Schluss.

Auch ein **Passwort** kannst du dort setzen. Gelöschte Kürzel bleiben 90 Tage gesperrt.

## Symbol der Webseite

Unter **Meine Links** und auf der **Vorschau** steht neben dem Link das Symbol der Ziel-Webseite (Favicon). Unser Server holt es kurz nach dem Anlegen oder innerhalb weniger Minuten von der Startadresse der Webseite; den Link selbst ruft er nicht auf, und dein Browser fragt die fremde Seite nicht. Bei Links mit Passwort, mit begrenzten Aufrufen und bei noch nicht freigegebenen Zielen neuer Konten steht stattdessen ein neutrales Zeichen.

## Klicks zählen

Unter jedem Link siehst du, wie oft er aufgerufen wurde. Dazu gibt es die Aufrufe der letzten 30 Tage, getrennt nach Desktop, Handy und Bot.

Mit **Aushang-Kennungen** (zum Beispiel plakat1) zählst du getrennt, welcher Aushang gescannt wird.

Gezählt wird nur je Tag und Geräteart. Es gibt keine IP-Adresse, kein Cookie und keine Browser-Kennung. Niemand kann daran eine Person erkennen.

## Vorschau mit „+“

Hinter jedem Kurzlink steht ein **+**. Wenn du es an die Adresse anhängst, zeigt GhostLinks erst das Ziel, bevor du es öffnest. So siehst du vorher, wohin der Link führt.

## Regeln und Melden

Ziele müssen mit http oder https beginnen. Interne Adressen, andere Kurzlink-Dienste und gesperrte Seiten sind nicht erlaubt. Links ganz neuer Konten zeigen zuerst ihr Ziel.

Wenn ein Link auf etwas Unzulässiges führt, kann ihn jede Person melden. Dafür brauchst du kein Konto. Auf der Seite **Vorschau** und auf der Seite **Weiter auf GhostNode** steht der Knopf **Link melden**.

## Aussehen

Im Reiter **QR-Code** gehst du so vor:

1. **Inhalt:** Wähle die Art des Codes und fülle die Felder aus. Es gibt zum Beispiel Link, Text, WLAN, Kontakt, Termin, E-Mail, Telefon, SMS, Standort, SEPA-Überweisung (GiroCode) und Krypto-Adresse.
2. **Aussehen:** Wähle eine **Vorlage** oder stelle selbst ein:
   - Vordergrund und Hintergrundfarbe
   - Punktform und Eckmuster außen und innen
   - ein **Logo in der Mitte**
   - einen **Rahmen mit Text**
3. Unter **Vorlagen** speicherst du eigene Vorlagen. Sie bleiben nur in diesem Browser.
4. Die **Vorschau** zeigt eine Ampel. Sie sagt, wie gut sich der Code lesen lässt. Wenn sie nicht grün ist, hilft **Automatisch verbessern**.

Achte auf Kontrast. Dunkler Code auf hellem Grund lesen die meisten Geräte am besten.

Runde Ecken und Punkte können Probleme machen. Ältere Scanner-Apps lesen sie nicht immer. Für Druck sind eckige Ecken am sichersten. Das sagt auch die Ampel.

## Export

Unter **Ausgabe** wählst du das **Dateiformat**: PNG, SVG (Vektor), PDF (Vektor), JPG oder WebP. Die **Breite in Pixeln** liegt zwischen 256 und 4096. Für Plakate nimmst du am besten SVG oder PDF, weil sie beim Vergrößern scharf bleiben.

Danach kannst du den Code **Herunterladen**, **In die Zwischenablage** kopieren, **Teilen** oder **Drucken**.

Nichts davon wird an GhostNode gesendet. WLAN-Passwörter, Überweisungsdaten und Kontakte kommen nie in den Verlauf.

## Stapel

Im Reiter **Stapel** machst du viele Codes auf einmal. Du fügst bis zu **500 Zeilen** ein, eine Zeile je Code: `Inhalt;Dateiname`. Du kannst auch eine CSV-Datei einlesen.

Du bekommst eine ZIP-Datei oder einen Druckbogen mit Schnittmarken.

## Scanner

Der Reiter **Scanner** liest QR-Codes und Strichcodes: QR, EAN-13 und EAN-8, UPC-A und UPC-E, Code 128, Code 39, ITF, Data Matrix, Aztec und PDF417. Er läuft in jedem aktuellen Browser. Die Bilder bleiben auf deinem Gerät.

So kannst du einen Code lesen:

- **Kamera starten:** Erlaube die Kamera, wenn der Browser fragt. Hast du mehrere Kameras, wählst du unter **Kamera** eine aus. Am Handy wird zuerst die Rückkamera genommen. Kann die Kamera leuchten, gibt es den Knopf **Licht**. Die Kamera geht aus, sobald ein Code gelesen ist, mit **Kamera stoppen** oder wenn du den Reiter verlässt.
- **Bild:** Wähle eine Bilddatei, ziehe sie in den Reiter oder füge ein Bildschirmfoto mit **Strg+V** ein.
- **Eintippen oder Handscanner:** Tippe die Nummer ein oder lies sie mit einem USB-Handscanner in das Feld. Bestätige mit **Enter**.

Das **Ergebnis** öffnet nichts von selbst. Bei einem Link siehst du zuerst die ganze Adresse und den Zielnamen, mit **Öffnen** gehst du hin, mit **Als Kurzlink anlegen** übernimmst du ihn (wenn du Kurzlinks anlegen darfst). WLAN- und Kontakt-Codes werden aufgeschlüsselt angezeigt. Mit **Kopieren** nimmst du den Inhalt mit.

### Artikel nachschlagen

Bei einer Artikelnummer prüft der Scanner zuerst die Prüfziffer. Mit **Artikel nachschlagen** fragt unser Server die Angaben ab; dabei geht nur die Nummer hinaus, nicht deine IP-Adresse. Mit **Immer nachschlagen (merken)** passiert das ohne Klick.

- **Bücher (ISBN):** Titel, Autor, Verlag und Jahr von der Deutschen Nationalbibliothek.
- **Lebensmittel und andere Waren (EAN, UPC):** Name, Marke, Menge, Kategorie, bei Lebensmitteln Zutaten, Allergene, Nutri-Score und Nährwerte von Open Food Facts und den Schwester-Datenbanken (Open Database License).

Die Angaben stammen von Freiwilligen. Prüfe sie auf der Packung, besonders die Allergene. Ist nichts eingetragen, bekommst du Links, um selbst zu suchen oder den Artikel einzutragen.

Unter **Zuletzt gelesen** stehen deine letzten 30 Codes, nur in diesem Browser. Du kannst den Verlauf abschalten oder löschen. WLAN-Zugänge, Kontakte und Codes mit Geheimnissen werden nie gemerkt.

### Wenn die Kamera nicht geht

- **Nicht erlaubt:** Erlaube die Kamera über das Schloss-Symbol in der Adresszeile.
- **Belegt:** Schließe andere Programme, die die Kamera nutzen.
- **Keine Kamera:** Nutze ein Bild oder tippe die Nummer ein.

## Verlauf

Der Reiter **Verlauf** speichert deine letzten Codes, höchstens 30 Einträge. Er bleibt nur in diesem Browser. Mit **Verlauf löschen** entfernst du alles.

## Tipp: Vor dem Druck testen

Teste jeden gedruckten Code mit dem Handy, bevor du viele aufhängst. Die Kamera-App deines Handys sollte den Code sofort erkennen. Mach den Test auch auf Abstand, wenn der Code aus einiger Entfernung gescannt werden soll.

:::18+
## Links mit Altersprüfung

Du kannst beim Anlegen „Nur für Verified 18+“ setzen. Ein Aufruf zeigt dann nur eine neutrale Seite; weiter geht es erst auf der GhostNode-Webseite nach der Altersprüfung. Ziele auf eigene 18+-Seiten werden automatisch so behandelt. In Vorschau und bei Bots steht kein Ziel und kein Titel.
:::
