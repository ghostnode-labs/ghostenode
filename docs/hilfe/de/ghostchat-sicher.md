---
title: GhostChat sicher nutzen – Verschlüsselung, Geräte, Schlüssel-Backup
summary: So erkennst du verschlüsselte Räume, prüfst deine Geräte und verlierst nie deine alten Nachrichten.
---

## Was ist das?

GhostChat basiert auf **Matrix**, demselben offenen Verfahren, das auch Behörden und Armeen in Europa nutzen (zum Beispiel die Bundeswehr mit dem BwMessenger). Der Server von GhostChat läuft bei GhostNode in der EU, nicht bei einem US-Konzern. Die Föderation ist aus: Deine Daten verlassen den GhostNode-Server nicht.

Private Chats und geschlossene Räume sind **Ende-zu-Ende-verschlüsselt**. Das heißt: Nur die Geräte der Teilnehmenden können die Nachrichten lesen – auch GhostNode selbst nicht.

## Woran erkenne ich, ob ein Raum verschlüsselt ist?

1. Öffne den Raum.
2. Achte auf das **Schloss-Symbol** am Raumnamen oder im Eingabefeld.
3. In den **Raum-Einstellungen → Sicherheit & Datenschutz** steht, ob **Verschlüsselung** an ist.

Öffentliche Räume (zum Beispiel Ankündigungen) sind oft **nicht** verschlüsselt, damit alle mitlesen können. Schreibe dort nichts Persönliches.

**Wichtig:** Eine einmal eingeschaltete Verschlüsselung lässt sich nicht wieder ausschalten – das ist so gewollt.

## Schritt 1: Schlüssel-Backup einrichten (sehr wichtig)

Die Schlüssel für deine verschlüsselten Nachrichten liegen nur auf deinen Geräten. Ohne Backup sind alte Nachrichten weg, wenn du dich abmeldest oder ein Gerät verlierst.

1. Öffne **Einstellungen → Sicherheit & Datenschutz**.
2. Wähle **Sichere Sicherung** bzw. **Schlüsselsicherung einrichten**.
3. Lass dir einen **Wiederherstellungsschlüssel** erzeugen (oder lege eine Sicherheitsphrase fest).
4. **Bewahre den Schlüssel sicher auf** – am besten in einem Passwort-Manager oder ausgedruckt an einem sicheren Ort, nicht als Foto im Handy.

## Schritt 2: Neue Geräte verifizieren

Jedes neue Gerät (Handy, zweiter PC, Browser) bekommt eigene Schlüssel. Bestätige es mit einem Gerät, das schon angemeldet ist:

1. Melde dich auf dem neuen Gerät mit **Mit GhostID anmelden** an.
2. Wähle **Mit einem anderen Gerät bestätigen**.
3. Auf dem alten Gerät erscheint eine Anfrage: **QR-Code scannen** oder die **Emojis vergleichen**.
4. Stimmen die Emojis auf beiden Geräten überein, wähle **Sie stimmen überein**.

Kein altes Gerät zur Hand? Dann nimm den **Wiederherstellungsschlüssel** aus Schritt 1.

## Schritt 3: Wichtige Kontakte verifizieren

So stellst du sicher, dass wirklich die richtige Person am anderen Ende ist und sich niemand dazwischengeschaltet hat:

1. Öffne das Profil der Person (Klick auf den Namen).
2. Wähle **Verifizieren**.
3. Vergleicht die Emojis – am besten im Sprachchat (GhostVoice) oder persönlich.

Verifizierte Kontakte bekommen ein grünes Schild. Ein **rotes Schild** heißt: Ein unbekanntes Gerät ist dazugekommen. Frag nach, bevor du weiter Persönliches schreibst.

## Schritt 4: Deine Sitzungen im Blick behalten

1. Öffne **Einstellungen → Sitzungen** (oder **Geräte**).
2. Prüfe die Liste: Kennst du jedes Gerät?
3. Unbekannte oder alte Geräte **abmelden**.

## Was GhostChat schützt – und was nicht

**Geschützt (bei verschlüsselten Räumen):** Inhalt der Nachrichten, Bilder, Dateien, Sprachnachrichten.

**Für den Server sichtbar (Metadaten):** wer in welchem Raum ist, wann geschrieben wird, Raumnamen, Profilnamen und Profilbilder. Diese Daten bleiben bei GhostNode und werden nicht weitergegeben.

Für sehr vertrauliche Einzelgespräche, bei denen auch die Metadaten so knapp wie möglich bleiben sollen, sind Signal oder Threema noch sparsamer. Für die Community ist GhostChat eine sehr gute und datensparsame Wahl.

## Hilfe & Datenschutz

- Verdächtige Nachrichten oder Personen: im Raum **melden** oder die Raumleitung ansprechen.
- Nie Passwörter, 2FA-Codes oder deinen Wiederherstellungsschlüssel im Chat teilen – auch nicht an „Admins“. Das GhostNode-Team fragt nie danach.
- Allgemeine Tipps für dein Konto: siehe **Sicher bei GhostNode**.
