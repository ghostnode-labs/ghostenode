---
title: GhostPush – Warnungen aufs Handy
summary: Wichtige Warnungen von GhostNode auf dein Android-Handy schicken lassen.
---

## Was ist das?

GhostPush schickt dir Warnungen von GhostNode direkt aufs Handy. Du brauchst dafür die App **ntfy** auf deinem Handy.

Im Moment gibt es GhostPush nur für die Besitzerin und für RootAdmins. Andere Konten sehen den Bereich nicht.

Eine Meldung ist kurz und neutral formuliert. Sie enthält keine Inhalte, keine Namen und keine Geheimnisse. Ein Beispiel: „Das Server-Backup ist fehlgeschlagen oder braucht Aufmerksamkeit.“

## Welche Warnungen es gibt

Du wählst unter **Was gemeldet wird** diese Gruppen:

- **Backup**
- **Updates**
- **Dienste**
- **Speicherplatz**
- **Anmeldung und Angriffe**

Mit **Ruhezeit von** und **bis** legst du eine Zeit fest, in der nichts gemeldet wird. Dringende Warnungen kommen aber auch dann, zum Beispiel bei einem Ausfall oder einem fehlgeschlagenen Backup. Alles andere wartet bis nach der Ruhezeit.

Unter **Heute** siehst du, wie viele Meldungen zugestellt wurden, aufgegeben oder gebremst wurden.

## Einrichten mit der App ntfy

1. Installiere auf deinem Android-Handy die offizielle App **ntfy**. Am besten holst du sie aus **F-Droid**.
2. Öffne in GhostNode **Mein Bereich** und wähle den Reiter **GhostPush**.
3. Trage unter **Name des Geräts** einen Namen ein, zum Beispiel „Handy“.
4. Wähle **Gerät hinzufügen**. Die Zugangsdaten erscheinen einmal:
   - **Server**
   - **Thema**
   - **Benutzername**
   - **Passwort**
5. Öffne in der App ntfy die Option **Anderen Server verwenden**. Trage den **Server** ein. Danach trägst du das **Thema**, den **Benutzernamen** und das **Passwort** ein und abonnierst das Thema.
6. Erlaube in den Android-Einstellungen eine Akku-Ausnahme für ntfy. So kommen Meldungen sofort an.

Den QR-Code auf der Seite kannst du mit der App scannen. Er enthält nur Server und Thema, nicht das Passwort.

Die Zugangsdaten werden nur einmal gezeigt. Notiere sie nicht irgendwo, wo andere sie sehen können. Wenn du sie verloren hast, entferne das Gerät und lege es neu an.

Änderungen an GhostPush gehen nur mit einer Anmeldung mit Zwei-Faktor. Die Knöpfe sind sonst ausgegraut. Die Zwei-Faktor-Anmeldung findest du unter **Mein Konto**.

## Gerät hinzufügen und entfernen

**Gerät hinzufügen:** siehe oben. Du kannst mehrere Geräte anlegen.

**Gerät entfernen:** Unter **Meine Geräte** wählst du bei dem Gerät **Entfernen** und bestätigst. Der Zugang ist sofort weg. Das Handy bekommt dann keine Meldungen mehr.

**Testmeldung senden:** Unter **Meine Geräte** schickt **Testmeldung senden** eine Probe aufs Handy. Das ist die beste Prüfung, ob alles klappt.

## Was tun, wenn nichts ankommt

Prüfe der Reihe nach:

1. Hast du das Thema in ntfy wirklich abonniert? Der Server muss **Anderen Server verwenden** sein, nicht der Standard-Server der App.
2. Sind Server, Thema, Benutzername und Passwort genau so eingegeben wie auf der Seite?
3. Hast du die Akku-Ausnahme für ntfy erlaubt? Manche Handys halten Apps sonst im Hintergrund an.
4. Ist gerade die Ruhezeit? Dann kommen nur dringende Warnungen.
5. Ist die Kategorie der Meldung unter **Was gemeldet wird** angehakt?
6. Sendest du **Testmeldung senden**? Meldet GhostPush „liegt in der Warteschlange“, antwortet der Dienst gerade nicht. Warte kurz und versuche es später noch einmal. Testmeldungen gehen nicht öfter als etwa alle 10 Sekunden.
7. Hilft nichts, entferne das Gerät und lege es neu an. Dann bekommst du neue Zugangsdaten.

Unter **Meine Geräte** steht bei jedem Gerät, wann zuletzt etwas zugestellt wurde. Steht dort „noch nichts zugestellt“, ist bisher nichts bei diesem Gerät angekommen.
