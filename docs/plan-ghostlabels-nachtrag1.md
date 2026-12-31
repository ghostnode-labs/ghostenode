# Nachtrag 1 zum Plan GhostLabels (Besitzerin 31.12.2026): eigene Abzeichen
Ersetzt die Festlegung „feste Liste im Code“.
- Die 8 Startwerte bleiben als Grundbestand im Code. Eigene Abzeichen legt NUR die Besitzerin in der Zentrale an (L4; Tabelle lbl_ schon in L3).
- Felder: Kürzel, Name de+en, Beschreibung de+en, Art `selbst` (Mitglied wählt) | `vergabe` (Besitzerin vergibt, immer mit Einwilligung), Zustand aktiv | stillgelegt.
- Kürzel: ^[a-z][a-z0-9-]{1,30}[a-z0-9]$; reservierte/globale Bluesky-Werte (porn, sexual, nudity, graphic-media, gore, spam, impersonation, bot … und alles mit !) gesperrt; keine 18+-Abzeichen (Sperrwortliste + Hinweis).
- Kürzel und Art sind nach dem ersten Speichern unveränderlich und werden nie neu vergeben. Name/Beschreibung änderbar, wobei eine geänderte Bedeutung ein neues Abzeichen verlangt (Hinweis im Formular).
- Stilllegen = keine neuen Vergaben, Definition bleibt; bestehende Abzeichen nur entfernen, wenn ausdrücklich gewählt (dann über Sollstand „aus“).
- severity inform, blurs none, defaultSetting warn, adultOnly false: fest im Code des Dienstes, nie aus dem Abgleich übernommen.
- Höchstens 40 eigene Abzeichen; Tagesdeckel 25 für jedes `vergabe`-Abzeichen (ghostnode-team 5).
- Abgleich: Definitionen im selben signierten Abgleich, mit Fassungsnummer. Dienst prüft alle Regeln selbst, kennt frühere Kürzel dauerhaft und lehnt geänderte Art/Wiederverwendung ab. Fehlende Definition = nichts tun.
- Der Dienst hat kein Kontopasswort. Der app.bsky.labeler.service-Datensatz wird von der Server-Seite (L2) aktualisiert, sobald sich die Fassung ändert: `ghostnode labels werte` und selbsttätig, falls ohne dauerhaft gespeichertes Kontopasswort sauber möglich; sonst Hinweis in Zentrale + status, dass der Befehl fehlt.
- Reihenfolge: Erst Definition veröffentlichen, dann Abzeichen dieses Werts signieren.
