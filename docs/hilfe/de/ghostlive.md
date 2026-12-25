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

1. Wähle unter **Sendedauer** 2, 4, 8 oder 12 Stunden (vorausgewählt sind 2) und die **Bildqualität**, bestätige die Regeln und wähle **Sendefenster öffnen**.
2. Warte, bis das Fenster offen ist. Das dauert höchstens eine Minute.
3. Trage in OBS unter **Stream** den Dienst **Benutzerdefiniert** ein, dazu die angezeigte Server-Adresse.
4. Wähle **Stream-Schlüssel anzeigen** und kopiere ihn in OBS. Er wird nur einmal gezeigt. Ein neuer Schlüssel ersetzt den alten.
5. Stelle OBS passend zur Bildqualität ein (Tabelle unten). Ohne Ton startet die Sendung nicht.
6. Beende die Sendung auf der Seite mit **Sendung beenden**.

Die Seite zeigt, wie lange dein Fenster noch offen ist. Kommt **60 Minuten lang kein Bild** an, schließt es sich von selbst, damit kein Stream-Schlüssel unnötig gültig bleibt. Kurze Abbrüche schaden nicht.

## Bildqualität

Du wählst sie beim Öffnen des Fensters. Wechseln kannst du nur, indem du ein neues Fenster öffnest.

| Bildqualität | Was Zuschauende bekommen | Auflösung in OBS | Video-Bitrate in OBS | Upload des Servers bei 80 Zuschauenden |
|---|---|---|---|---|
| Wie in OBS (Vorgabe) | genau das, was OBS sendet | höchstens 1920×1080, 30 oder 60 Bilder | 4000–6000 kbit/s | rund 500 Mbit/s, bei 8000 kbit/s bis 660 Mbit/s |
| Leistung | 720p30, dazu 480p | 1280×720, 30 Bilder | 3500–6000 kbit/s | rund 210 Mbit/s |
| Ausgeglichen | 1080p30, dazu 480p | 1920×1080, 30 Bilder | 6000 kbit/s | rund 370 Mbit/s |
| Qualität | 1080p60, dazu 480p | 1920×1080, 60 Bilder | 7000–7500 kbit/s | rund 500 Mbit/s |

**Die Leitung des Servers muss das hergeben: bei 80 Zuschauenden bis 660 Mbit/s.** Wer die kleine Stufe 480p nutzt, braucht nur rund 1,2 Mbit/s. Bei **Wie in OBS** kannst du sie mit einem Häkchen dazunehmen.

In OBS immer gleich:

- Encoder **H.264** (kein HEVC oder AV1), Farbformat NV12 (8 Bit, 4:2:0)
- Bitratenregelung **CBR**, **Keyframe-Intervall 2 Sekunden** (nicht „0 / automatisch“, sonst steigt die Verzögerung stark)
- Ton **AAC**, 128 bis 160 kbit/s
- Über 8000 kbit/s Video wird die Verbindung getrennt.

Der Server rechnet nie bewusst hoch: Sendest du kleiner als die gewählte Stufe, wird es nicht schärfer. Die Seite zeigt dir Hinweise, wenn etwas nicht passt, und ungefähr, wie viele zuschauen. Die Zahl ist nur eine Schätzung: Mehrere Personen hinter einem Anschluss mit demselben Programm zählen einmal, und sie hinkt einige Sekunden nach. GhostLive ist für 80 Zuschauende ausgelegt (so viele passen in eine VRChat-Instanz); eine harte Grenze gibt es nicht.

## Regeln

- Nur Jugendfreies. Keine 18+-Inhalte, auch nicht angedeutet.
- Nur Musik, die du selbst gemacht hast oder die ausdrücklich für Streams freigegeben ist.
- Menschen im Bild oder Ton müssen damit einverstanden sein.
- Zeige keine fremden Daten, Passwörter oder deinen Stream-Schlüssel.

## Melden und Not-Stopp

Während einer Sendung kann jede Person den Knopf **Melden** benutzen, auch ohne Konto. Die Moderation kann eine Sendung jederzeit beenden. Wird ein Konto gesperrt oder gelöscht, verliert es das Recht oder beendet es alle Sitzungen, schließt sich sein Sendefenster innerhalb einer Minute.
