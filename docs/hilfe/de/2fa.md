---
title: 2FA einrichten – deine GhostID schützen
summary: Richte eine Authenticator-App oder einen Passkey ein und sichere deine Wiederherstellungscodes.
---

## Was ist das?

Mit der Zwei-Faktor-Anmeldung (2FA) schützt ein zweiter Nachweis dein Konto. Hier verwendest du dafür einen wechselnden sechsstelligen Code aus einer Authenticator-App.

## So meldest du dich an (mit deiner GhostID)

Melde dich mit deiner GhostID bei GhostNode an. Öffne oben rechts die **Zentrale** und dort den Reiter **Mein Konto**. Suche den Abschnitt **Zwei-Faktor-Anmeldung**. Halte dein Handy mit einer Authenticator-App bereit.

## Den zweiten Faktor aktivieren

1. Wähle **Zwei-Faktor einrichten**.
2. Füge in deiner Authenticator-App ein Konto hinzu. Scanne den angezeigten QR-Code oder gib den Einrichtungsschlüssel von Hand ein.
3. Trage den aktuellen sechsstelligen Code auf der Webseite ein und wähle **Bestätigen & einschalten**.
4. Sichere die einmal angezeigten Wiederherstellungscodes getrennt von deinem Handy, etwa auf Papier an einem sicheren Ort (kopieren oder herunterladen), und bestätige mit **Ich habe die Codes gesichert**.

## Wiederherstellungscodes (Notfall-Codes)

Die Codes gelten für dein Konto – egal, ob du eine Authenticator-App, einen Passkey oder einen Sicherheitsschlüssel nutzt. Richtest du als ersten zweiten Faktor einen Passkey ein, werden sie dir direkt danach einmal angezeigt. Hast du schon einen Passkey, aber noch keine Codes, erstellst du sie unter **Mein Konto → Anmeldung** mit **Notfall-Codes erstellen**.

Beim Anmelden gibst du zuerst dein Passwort ein und dann einen Code. Ein Code ersetzt genau einen fehlenden zweiten Faktor, nie das Passwort, und gilt nur einmal. Du wirst benachrichtigt, wenn einer benutzt wurde (Postfach und, falls hinterlegt, E-Mail).

Gilt für dein Konto die Stufe **Nur Passkey/Schlüssel**, öffnet ein Notfall-Code die Zentrale nicht und erlaubt keine Änderung an deinen Faktoren. Ist der Passkey verloren, setzt ein Admin die Zwei-Faktor-Anmeldung zurück. Die Besitzerin nutzt auf dem Server `ghostnode login 2fa-hebel-zuruecksetzen`, meldet sich neu an und richtet einen Passkey ein.

Nach mehreren falschen Codes musst du kurz warten; die Wartezeit wächst. Die Anmeldung mit Passkey bleibt dabei möglich. Passiert das an deinem Konto oft, bekommst du höchstens einmal am Tag einen Hinweis: Dann kennt jemand dein Passwort, bitte ändere es. Meldest du dich mit eigenem Passkey samt PIN oder Fingerabdruck an, ist die Zentrale ohne zweite Bestätigung offen. Hat dein Konto kein Passwort, setze eines, bevor du dich auf Passkeys verlässt.

Faktoren, Codes, E-Mail und Passwort änderst du nur aus einer Anmeldung mit zweitem Faktor und bestätigst mit Passwort, Code oder Passkey. Hat dein Konto kein Passwort und noch keinen zweiten Faktor, muss die Anmeldung mit Discord oder Telegram frisch sein (höchstens 10 Minuten). Ohne zweiten Faktor verknüpfst du Discord oder Telegram ebenfalls nur innerhalb von 10 Minuten nach der Anmeldung.

## Hilfe & Datenschutz

Wird der Code abgelehnt, prüfe die automatische Uhrzeit auf dem Handy und versuche den nächsten Code. Bei Verlust des Handys oder Schlüssels hilft ein Wiederherstellungscode. Neue Codes erzeugst du unter **Mein Konto** mit **Neue Codes**; alle alten werden dabei ungültig. Ab zwei übrigen Codes erinnert dich die Seite daran. Statt der App kannst du dort auch einen Passkey oder Sicherheitsschlüssel nutzen. Teile weder QR-Code noch Schlüssel oder Codes mit anderen.

## Schutz vor Übernahme: 24 Stunden und „Das war ich nicht“

**Neue Faktoren reifen 24 Stunden.** Eine neu eingerichtete Authenticator-App, ein neuer Passkey oder Sicherheitsschlüssel, neue Wiederherstellungscodes oder ein erstes Passwort gelten sofort zum Anmelden. Um andere Faktoren zu entfernen, neue Codes zu erzeugen, E-Mail oder Passwort zu ändern oder Verknüpfungen zu trennen, zählen sie erst nach 24 Stunden. Deine bisherigen Faktoren und dein Passwort gelten dafür sofort. Hast du sonst nichts anderes (Ersteinrichtung), zählt auch der neue Faktor. Eine vorhandene App wird nie überschrieben: erst ausschalten, dann neu einrichten.

**Jede Änderung wird gemeldet** – an deine bisherige E-Mail-Adresse und in dein Postfach, mit Zeit, Art und grobem Gerät. Unter **Mein Konto → Anmeldung → Letzte Änderungen** siehst du die offenen Änderungen.

Gemeldet werden auch ein geänderter Benutzername oder Ablaufzeitpunkt und neue dauerhafte Zugänge (Admin-App, Claude-Konnektor, API-Schlüssel, App-Passwort für Mail-Programme).

**Warst du das nicht?** Öffne den Link in der E-Mail-Meldung und bestätige mit dem Knopf. Er stellt den Stand vor der ersten offenen Änderung wieder her (E-Mail, App, Passkeys, Codes, Passwort, Verknüpfungen) und meldet alle Geräte ab. Er gilt 72 Stunden und nur einmal, gibt aber nie Zugang: Danach meldest du dich mit deinem bisherigen Passwort und Faktor an und änderst dein Passwort. Der Link kommt nur per E-Mail an eine Adresse außerhalb von GhostNode, nie ins Postfach der Webseite. Ohne E-Mail hilft ein Admin oder auf dem Server `ghostnode login wiederherstellen BENUTZER`.

**E-Mail-Wechsel:** Die alte Adresse bleibt 72 Stunden für Passwort-Links gültig. An die neue gehen Links erst nach 24 Stunden, außer du hast den Wechsel mit Passwort oder einem bisherigen Faktor bestätigt.
