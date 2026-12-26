---
title: GhostBot – Befehle im Chat nutzen
summary: Finde heraus, welche Befehle dir auf Discord, in GhostChat oder auf Telegram zur Verfügung stehen.
---

## Was ist das?

GhostBot beantwortet Befehle im Chat. Discord ist ein US-Dienst (CLOUD Act) und nur ein optionaler Weg zum Bot. Auf Discord kannst du zum Beispiel Termine nachsehen oder eine Umfrage starten, sofern der Server das erlaubt.

## So meldest du dich an (mit deiner GhostID)

In GhostChat meldest du dich mit deiner GhostID an. Auf Discord und Telegram nutzt du dein jeweiliges Konto. Wenn du einen Discord-Server verwaltest, öffnest du das Bot-Dashboard über deine GhostID.

## Den ersten Befehl senden

1. Öffne einen Kanal oder eine Gruppe, in der GhostBot eingerichtet ist.
2. Sende **/hilfe** und lies die Liste der dort verfügbaren Befehle.
3. Wähle auf Discord einen Befehl aus, ergänze die angezeigten Felder und schicke ihn ab.
4. Prüfe die Antwort im selben Kanal. Fragt der Bot nach einer Auswahl, nutze die angebotenen Schaltflächen.

## Nachrichten übersetzt vorlesen lassen (Discord)

Wenn die Verwaltung eines Discord-Servers „Vorlesen“ eingeschaltet hat, liest GhostBot deine Textnachrichten übersetzt im Sprachkanal vor.

1. Tritt einem Sprachkanal bei.
2. Sende **/ttts** und wähle das Sprachpaar, zum Beispiel **de-en** (du schreibst Deutsch, vorgelesen wird Englisch). **de-de** liest nur vor, ohne zu übersetzen.
3. Schreibe in einen der freigegebenen Textkanäle.
4. Mit **/ttts aus** hörst du auf. Verlässt oder wechselst du den Sprachkanal, ist es ebenfalls aus.

**Für jemand anderen:** Mit **/ttts de-en** und dem Feld **person** merkst du eine Person vor, die im selben Sprachkanal ist (dafür muss die Verwaltung den Text-Chat des Sprachkanals freigegeben haben). Der Bot schreibt ihr dort einen Hinweis. Sobald sie danach in diesen Chat schreibt, ist Vorlesen für sie an, und nur dieser Chat wird vorgelesen. Wer das nicht möchte, drückt „Nein“ oder nimmt **/ttts aus**; danach kann niemand diese Person 6 Stunden lang vormerken.

Einen einzelnen Text liest **/vorlesen** vor. **/ttts skip** überspringt deine laufende Ansage, **/ttts stopp** hält deine Ansagen an (wer das Recht „Mitglieder stummschalten“ hat, kann alles anhalten). **/musik stopp** bricht nur die gerade laufende Ansage ab; ganz aus geht es mit **/ttts stopp** (Moderation) bzw. für dich selbst mit **/ttts aus**.

Übersetzt und gesprochen wird auf dem GhostNode-Server, gespeichert wird davon nichts. Hörbar wird es im Sprachkanal von Discord. Vorgelesen werden höchstens 300 Zeichen je Nachricht (und höchstens etwa 40 Sekunden, lange Zahlen werden gekürzt); **/vorlesen** braucht im Textkanal das Recht „Nachrichten senden“; Links heißen „Link“, Code und verdeckte Stellen (Spoiler) entfallen. In altersbeschränkten Kanälen geht Vorlesen nicht.

## Hilfe & Datenschutz

GhostBot antwortet in GhostChat nur in unverschlüsselten Räumen und auf Telegram nur in freigegebenen Gruppen. Frag bei Problemen die Moderation. Gib in Befehlen keine Passwörter oder privaten Nachrichten ein.
