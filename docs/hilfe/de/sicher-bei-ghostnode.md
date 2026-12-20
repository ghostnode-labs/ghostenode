---
title: Sicher bei GhostNode – die wichtigsten Tipps für dein Konto
summary: Passwort, 2FA, Phishing, Geräte und welche Messenger wofür taugen – alles auf einen Blick.
---

## Was ist das?

GhostNode steht für Privatsphäre und digitale Selbstbestimmung: eigene Server in der EU, keine Werbung, kein Tracking, Open Source. Damit dein Konto auch auf deiner Seite gut geschützt ist, findest du hier die wichtigsten Schritte.

## 1. Ein starkes, eigenes Passwort

- Nutze für GhostNode ein Passwort, das du **nirgendwo sonst** verwendest.
- Lang schlägt kompliziert: vier, fünf zufällige Wörter sind besser als „Passwort1!“.
- Ein **Passwort-Manager** (zum Beispiel KeePassXC oder Bitwarden) merkt sich alles für dich.

## 2. Zwei-Faktor-Anmeldung (2FA) einschalten

Mit 2FA reicht ein gestohlenes Passwort allein nicht mehr. Richte sie unter **Zentrale → Mein Konto → Zwei-Faktor-Anmeldung** ein (siehe Anleitung **2FA einrichten**). Noch sicherer sind **Passkeys** oder ein **Sicherheitsschlüssel**.

Bewahre deine **Wiederherstellungscodes** sicher auf – sie sind dein Rückweg, wenn das Handy weg ist.

## 3. Phishing erkennen

- Melde dich nur auf **ghostnode-labs.dev** an. Prüfe die Adresse oben im Browser.
- Das GhostNode-Team fragt **nie** nach deinem Passwort, 2FA-Code oder Wiederherstellungsschlüssel – weder per Mail, Chat, Discord noch Telefon.
- Links in unerwarteten Nachrichten („Dein Konto wird gesperrt!“) nicht anklicken, sondern die Seite selbst aufrufen.

## 4. Geräte und Sitzungen

- Sperre deine Geräte mit PIN, Fingerabdruck oder Gesicht.
- Halte Browser, Apps und Betriebssystem aktuell.
- Melde dich auf fremden oder geteilten Geräten immer ab.
- Prüfe ab und zu deine angemeldeten Geräte (GhostID, GhostChat, Apps) und entferne Unbekanntes.

## 5. Welcher Messenger wofür?

| Messenger | Verschlüsselung | Server | Einschätzung |
|---|---|---|---|
| **GhostChat (Matrix)** | Ende-zu-Ende in privaten und geschlossenen Räumen | GhostNode, EU | sehr gut für die Community |
| **Signal** | immer Ende-zu-Ende, sehr wenig Metadaten | USA (gemeinnützig) | sehr gut für vertrauliche Einzelgespräche |
| **Threema** | immer Ende-zu-Ende, keine Telefonnummer nötig | Schweiz | sehr gut, kostet einmalig |
| **WhatsApp** | Ende-zu-Ende, aber viele Metadaten bei Meta | USA | geht, aber Meta sieht viel |
| **Telegram** | **nicht** standardmäßig, nur „geheime Chats“ | außerhalb der EU | nicht für Privates |
| **Discord** | Text **nicht** Ende-zu-Ende | USA | nur für Öffentliches |

Mehr zu GhostChat: siehe **GhostChat sicher nutzen**.

## 6. US-Dienste und der CLOUD Act

Bei Anbietern aus den USA (Google, Microsoft, Meta, Discord …) können US-Behörden nach dem **CLOUD Act** und **FISA** auf Daten zugreifen – auch wenn die Server in Europa stehen. Deshalb laufen die GhostNode-Dienste auf eigenen Servern in der EU. Wo du freiwillig einen US-Dienst verbindest, steht immer ein Hinweis dabei.

## 7. GhostVPN (für Admins)

Admins und das Team nutzen für Admin-Rechte **GhostVPN** (WireGuard). Siehe Anleitung **GhostVPN**.

:::18+
## 🔞 Sicher im 18+-Bereich

Diese Werkzeuge gelten für alles, was bei GhostNode ab 18 ist. Du findest sie unter **18+: Privatsphäre & Daten** (daten18.php) und in Ghost18.

**🕶 Ein-Klick-Privat**

- **Jetzt privat** blendet 18+ auf der Webseite sofort aus, deine Partner sehen dich als „nicht verfügbar“, und VRC Nexus auf PC, Handy und Uhr wechselt innerhalb weniger Minuten in den Privat-Modus.
- Der geöffnete Tresor wird dabei in allen Browsern gesperrt.
- Einschalten geht jederzeit mit einem Klick. Beenden musst du bewusst je Gerät – auf der Webseite mit **Privat hier beenden**.

**🔐 Tresor**

- Der Tresor wird nur in deinem Browser ver- und entschlüsselt. Der Server sieht nie Inhalt, Passwort oder Schlüssel.
- Ein Passwort öffnet alle Bereiche. Nach dem Entsperren bleibt er **2 Stunden** offen – danach ist er wieder zu. „Dauerhaft offen auf diesem Gerät“ gibt es nur mit einem eigenen Recht, das die Besitzerin vergibt.
- **Jetzt sperren** schließt ihn sofort. Abmelden, Ein-Klick-Privat, Ausschalten und der Not-Aus sperren ihn ebenfalls.
- **Passwort vergessen heißt: Daten weg.** Es gibt keinen Wiederherstellungs-Weg, auch das Team kann nicht helfen. Bewahre das Passwort in einem Passwort-Manager auf.

**🛑 Panik-Knopf und Stopp**

- Der Panik-Knopf in VRC Nexus und auf der Uhr schaltet 18+-Inhalte und -Werkzeuge sofort ab; Stopp hält Spielzeuge an. Beides geht immer.
- Beim Not-Aus des Teams ist 18+ bei GhostNode überall aus – Webseite, Apps, GhostChat-Räume und Bot.

**✋ Einwilligungen widerrufen**

- Jede Einwilligung kannst du jederzeit widerrufen. Damit werden auch die Tresor-Daten dieser Funktion gelöscht.
- Schaltest du Ghost18 ganz aus, werden alle Einwilligungen und die Tresor-Daten dieser Funktionen gelöscht.

**📦 Exportieren und 🗑 Löschen**

- **Exportieren:** alle 18+-Daten, die die Webseite zu deinem Konto hat, als Datei, verschlüsselt mit einem Passwort, das du dort wählst (mindestens 10 Zeichen, wird nicht gespeichert).
- **Löschen:** Haken setzen und **LÖSCHEN** eintippen – alle 18+-Daten werden endgültig gelöscht und NSFW wird ausgeschaltet. Dein Altersstatus bleibt; den verwaltest du unter **Mein Bereich**. Die tägliche Server-Sicherung überschreibt sich nach 14 Tagen.
- Löschen und Ein-Klick-Privat gehen auch, wenn NSFW aus oder deine Altersbestätigung abgelaufen ist.
:::

## 8. Wenn etwas passiert ist

1. **Passwort sofort ändern** (Zentrale → Mein Konto).
2. **Alle Sitzungen abmelden** und 2FA neu einrichten.
3. Das Team über die **Hilfe/Meldung** informieren – niemals Passwörter mitschicken.

## Hilfe & Datenschutz

Fragen? Wende dich über die Hilfe-Seite an das Team. Deine Daten kannst du jederzeit unter **Mein Profil → Datenschutz** exportieren oder löschen.
