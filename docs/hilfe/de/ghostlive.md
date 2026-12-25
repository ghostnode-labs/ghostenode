---
title: GhostLive – der eigene Livestream
summary: Zuschauen ohne Konto, in VRChat ansehen und selbst senden.
---

## Was ist das?

GhostLive ist der Livestream von GhostNode. Es gibt **einen Kanal**: Es sendet immer nur eine Person. Alles ist jugendfrei, und es wird nichts aufgezeichnet.

## Zuschauen

Öffne **GhostLive** im Menü. Ein Konto brauchst du nicht. Läuft gerade nichts, steht das auf der Seite; sie meldet sich von selbst, sobald eine Sendung beginnt.

## In VRChat ansehen

1. Kopiere auf der Seite die Adresse unter **In VRChat ansehen**.
2. Schalte in VRChat **Allow Untrusted URLs** ein (Einstellungen → Komfort und Sicherheit).
3. Füge die Adresse in einen Video-Player der Welt ein. Für Live-Bilder braucht der Player meist AVPro.

In öffentlichen Instanzen muss die Welt die Adresse zusätzlich erlauben.

## Selbst senden

Senden dürfen nur Konten, denen das Team das Recht **GhostLive: senden** gegeben hat. Dein Konto braucht die Zwei-Faktor-Anmeldung, und du musst dich mit dem zweiten Faktor angemeldet haben.

1. Wähle unter **Sendedauer** 2, 4, 8 oder 12 Stunden (vorausgewählt sind 2), bestätige die Regeln und wähle **Sendefenster öffnen**.
2. Warte, bis das Fenster offen ist. Das dauert höchstens eine Minute.
3. Trage in OBS unter **Stream** den Dienst **Benutzerdefiniert** ein, dazu die angezeigte Server-Adresse.
4. Wähle **Stream-Schlüssel anzeigen** und kopiere ihn in OBS. Er wird nur einmal gezeigt. Ein neuer Schlüssel ersetzt den alten.
5. Stelle in OBS ein: H.264, 1280×720, 30 Bilder je Sekunde, 2500–4500 kbit/s konstant (CBR), Keyframe-Intervall 2 Sekunden, Ton AAC 128 kbit/s. Ohne Ton startet die Sendung nicht.
6. Beende die Sendung auf der Seite mit **Sendung beenden**.

Die Seite zeigt, wie lange dein Fenster noch offen ist. Kommt **60 Minuten lang kein Bild** an, schließt es sich von selbst, damit kein Stream-Schlüssel unnötig gültig bleibt. Kurze Abbrüche schaden nicht.

## Regeln

- Nur Jugendfreies. Keine 18+-Inhalte, auch nicht angedeutet.
- Nur Musik, die du selbst gemacht hast oder die ausdrücklich für Streams freigegeben ist.
- Menschen im Bild oder Ton müssen damit einverstanden sein.
- Zeige keine fremden Daten, Passwörter oder deinen Stream-Schlüssel.

## Melden und Not-Stopp

Während einer Sendung kann jede Person den Knopf **Melden** benutzen, auch ohne Konto. Die Moderation kann eine Sendung jederzeit beenden. Wird ein Konto gesperrt oder gelöscht, verliert es das Recht oder beendet es alle Sitzungen, schließt sich sein Sendefenster innerhalb einer Minute.
