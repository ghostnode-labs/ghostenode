---
title: GhostPush – Meldungen auf deine Geräte
summary: Im Browser oder auf dem Android-Handy erfahren, wenn bei GhostNode etwas Neues auf dich wartet.
---

## Was ist das?

GhostPush schickt dir eine kurze Meldung, zum Beispiel wenn neue Post in deinem Postfach liegt. Die Meldung sagt nur, dass es etwas Neues gibt. Absender, Betreff und Inhalt stehen nie darin.

Du findest alles unter **Mein Bereich** im Reiter **GhostPush**. Es gibt zwei Wege, und du kannst beide benutzen:

- **Dieser Browser:** ohne zusätzliche App.
- **ntfy-App (Android):** über den eigenen Meldedienst von GhostNode, ohne Google.

## Im Browser einschalten

1. Öffne GhostNode in dem Browser, der die Meldungen bekommen soll.
2. Wähle **Mein Bereich → GhostPush → Benachrichtigungen aktivieren**.
3. Erlaube die Benachrichtigungen, wenn dein Browser danach fragt.

Der Versand läuft über den Hersteller deines Browsers, also Google, Microsoft, Mozilla oder Apple. Das sind US-Anbieter. Der Inhalt ist verschlüsselt, der Anbieter sieht aber Zeitpunkt und Gerät. Wenn du das nicht möchtest, nimm die ntfy-App.

**iPhone und iPad:** Füge die Seite zuerst zum Home-Bildschirm hinzu und öffne sie von dort.

Meldungen aus VRC Nexus schaltest du dort extra ein.

## Mit der ntfy-App einrichten

1. Installiere auf deinem Android-Handy die App **ntfy**, am besten aus **F-Droid**.
2. Trage unter **Name des Geräts** einen Namen ein und wähle **Gerät hinzufügen**.
3. Die Seite zeigt dir einmal **Server**, **ntfy-Thema**, **Benutzername** und **Passwort**.
4. Abonniere in der App ein Thema, wähle dort **Anderen Server verwenden** und trage die vier Angaben ein.
5. Erlaube der App die Akku-Ausnahme, damit Meldungen sofort ankommen.

Der QR-Code enthält nur Server und Thema, nicht das Passwort. Hast du die Angaben verloren, entferne das Gerät und lege es neu an.

## Einstellen, was ankommt

Unter **Meine Benachrichtigungen** wählst du:

- worüber du eine Meldung bekommst,
- ob sie über den Browser, die ntfy-App oder beides kommt,
- eine **Ruhezeit**. In dieser Zeit warten Meldungen bis danach.

## Geräte entfernen

Unter **Meine Geräte** siehst du alle angemeldeten Geräte und kannst jedes einzeln entfernen oder abmelden. Hast du ein Handy verloren, entferne es hier. Auch wenn du dein Passwort änderst, werden alle Geräte entfernt und du richtest sie neu ein.

## Es kommt nichts an?

1. Wähle unter **Meine Geräte** den Knopf **Testmeldung senden**.
2. Prüfe, ob gerade deine Ruhezeit läuft.
3. Prüfe, ob die Meldung und der Weg unter **Meine Benachrichtigungen** angehakt sind.
4. **Browser:** Sieh in den Einstellungen deines Browsers nach, ob GhostNode Benachrichtigungen senden darf.
5. **ntfy-App:** Prüfe Server, Thema, Benutzername, Passwort und die Akku-Ausnahme.
6. Hilft das nicht, entferne das Gerät und richte es neu ein.

## Für Besitzerin und RootAdmins

Server-Warnungen kommen nur über die ntfy-App und nur auf Geräte, die mit einer Anmeldung mit Zwei-Faktor hinzugefügt wurden. Welche Warnungen kommen, stellst du unter **Server-Warnungen** ein. Dringende Warnungen kommen auch in der Ruhezeit.
