# GhostBuild – PC-Konfigurator (`pcbau.php`)

Ein ganzes Setup zusammenstellen: PC-Teile **und** Drumherum (Monitor, Tastatur, Maus, Headset …), mit Prüfung, ob alles zusammenpasst.

## Datenquelle und Lizenz
- **BuildCores OpenDB**, https://github.com/buildcores/buildcores-open-db, fest auf Commit `ef7e601b78875a931a4ad9fa1ccce7000f3e5ecf` (2026-10-05): letzter Stand unter **ODC-By 1.0** (Namensnennung, auch kommerziell).
- **Neuere Stände NICHT übernehmen:** ab Commit `80c21e10f1` gilt CC BY-NC-SA 4.0 (nicht kommerziell). Der Generator lehnt jeden anderen Commit ab.
- Hinweis auf der Seite und in der Lizenzseite: „Enthält Daten aus BuildCores OpenDB, verfügbar unter der Open Data Commons Attribution License (ODC-By) v1.0“ mit Links; `LICENSE`-Text liegt neben den Daten.
- Nicht übernommen: Händler-Kennungen (`retailer_listings`), Bilder, Logos. Keine Live-Abfragen, kein US-Dienst: alles liegt auf unserem Server.
- Neue Teile nach dem Stichtag: eigene Einträge (`inc/data/pcteile/eigene.json`, nur Fakten vom Hersteller mit Quelle) und Teile, die Nutzer nur in ihrem Bau selbst eintragen.

## Generator `tools/build-pcteile.php --quelle=<Checkout>`
Prüft den Commit, liest `open-db/<Kategorie>/*.json`, normalisiert, schreibt je Kategorie eine kompakte JSON-Datei nach `assets/data/pcteile/` (kurze Schlüssel, sortiert, reproduzierbar) und eine Übersicht mit Anzahl, Hersteller und Dateistempel. Ziel: jede Datei gzip < 400 KB. Unsinnige Werte (Jahr 20117, 0-Maße) → unbekannt.

## Kategorien
Kern: CPU, Mainboard, RAM, Grafikkarte, Speicher (mehrere), Netzteil, Gehäuse, CPU-Kühler, Gehäuselüfter (mehrere). Dazu: Wärmeleitpaste, Soundkarte, Netzwerkkarte, Monitor (mehrere), Tastatur, Maus, Mauspad, Headset, Mikrofon, Lautsprecher, Webcam, Stuhl, Tisch, Beleuchtung, Zubehör.

## Prüfungen (reine Funktionen, eine Quelle für Browser und Server-Test)
Stufen: passt · **passt nicht** (rot) · Hinweis (gelb) · **unbekannt** (grau, „bitte beim Hersteller prüfen“). Fehlt ein Wert, nie „passt“ behaupten.
- CPU ↔ Mainboard: Sockel; Hinweis BIOS-Update, wenn die CPU neuer als das Board ist. RAM ↔ Mainboard/CPU: Typ, Zahl der Riegel, Höchstmenge; Hinweis bei Mischbestückung.
- Mainboard ↔ Gehäuse: Formfaktor. Grafikkarte ↔ Gehäuse: Länge (minus Radiator-Hinweis), Breite in Slots. Kühler ↔ CPU-Sockel, Luftkühler ↔ Gehäusehöhe, Radiator → Gehäuse unbekannt/Hinweis. Kühler im Vergleich zur TDP als Hinweis.
- Netzteil ↔ Gehäuse (Formfaktor, Länge), Leistung: CPU (PPT/TDP) + GPU + Rest, mit Reserve; Stecker (EPS, PCIe 6/8, 12VHPWR/12V-2x6).
- Speicher: M.2-Plätze (Größe, Schnittstelle), SATA-Anschlüsse, Einbauplätze. Lüfter: Größe und Zahl nur als Hinweis. Kein Bild ohne Grafikkarte/integrierte Grafik. Monitor ↔ Grafikkarte: Anschlüsse als Hinweis.

## Bedienung
- Links die Liste der Bauteile mit Status, Mitte Auswahl (Suche, Filter Hersteller/Farbe/RGB/Sockel …, „nur Passendes zeigen“ standardmäßig an, Sortierung), rechts Zusammenfassung: Verbrauch, empfohlenes Netzteil, Prüfungen, Gesamtpreis.
- **Marken-Setup:** Schalter „bevorzugt Corsair / be quiet! / ASUS …“ (aus den Daten) sortiert die Marke überall nach oben; „Setup der Marke vorschlagen“ füllt freie Plätze nur mit passenden Teilen.
- **Preise:** keine Live-Preise; eigener Preis je Teil, Summe, Budgetgrenze. Je Teil neutrale Suchlinks (öffnen erst beim Klick, `rel="noopener noreferrer"`, kein Affiliate).
- Eigenes Teil eintragen, wenn etwas fehlt (Angaben optional, fehlende = unbekannt).
- Ohne Konto: im Browser gespeichert. Mit Konto: mehrere Setups speichern, umbenennen, kopieren, vergleichen (zwei nebeneinander), löschen. Teilen nur auf Klick über Zufallslink (nur Ansicht, widerrufbar, `noindex`), Export als Text/JSON, Drucken als Einkaufsliste.
- Datenschutz: `pcbau_setups` in Auskunft und Kontolöschung; Eintrag auf `datenschutz.php`.
