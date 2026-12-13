# Anleitung: Alles Neue vom 04.12.2026 (ab 13 Uhr)

Diese Anleitung fasst alles zusammen, was heute ab 13 Uhr gebaut wurde: was es ist, wo du es findest und was du auf dem Server tun musst.
Reihenfolge: erst **Teil A** (Server-Update) einmal durchgehen, dann die einzelnen Themen nach Lust und Zeit.

---

## Teil A – Server aktualisieren (einmal, ca. 15 Minuten)

Alles im Terminal auf dem Server (als root):

```bash
ghostnode backup                 # Pflicht vorher – heute kommen zwei Datenbank-Migrationen (10 und 11)
ghostnode update --unsigned      # holt Webseite, Root-Script, Bot und Dienste; --unsigned geht nur von Hand im Terminal
ghostnode check                  # Gesamtprüfung – Warnungen bitte an Claude schicken
```

Warum `--unsigned`? Dein Server übernimmt sonst nur signierte Stände. Die heutigen Commits sind nicht signiert.
(Geplant für 9.7: signierte Stände automatisch über GitHub, dann reicht wieder `ghostnode update`.)

Danach die neuen Dienste einrichten:

```bash
ghostnode socialapi install      # GhostSocial API / Webcache (nur intern auf 127.0.0.1:18094)
ghostnode socialapi zugang       # Schlüssel eintragen (unsichtbare Eingabe) – Details in Teil F
ghostnode bot                    # Bot neu starten, damit er die GhostSocial-API-Schlüssel lädt
```

Kurz prüfen:

```bash
ghostnode avatare status         # Profilbilder → Mastodon / Panel
ghostnode bann status            # Bann-Abgleich
ghostnode cloud ziele            # Backup-Ziele (deine bisherige Einrichtung heißt jetzt Ziel „1“)
ghostnode mastodon sperrliste status
ghostnode socialapi status
```

---

## Teil B – Profilbilder überall

**Was:** Ein Profilbild pro GhostNode-Konto. Es gilt überall: Webseite, Menü, Zentrale, Postfach, Nexus Web, Mastodon,
Gameserver-Panel und „Mit GhostNode anmelden“. **GhostNode ist die einzige Quelle.** In Mastodon oder im Panel geänderte
Bilder werden beim nächsten Abgleich (spätestens nach 10 Minuten) wieder ersetzt.

**Wo:**
- Eigenes Bild: Webseite → **Mein Bereich → Profilbild**. Möglich sind Upload mit Zuschneiden, Fursona, Discord-Bild,
  VRChat-Bild oder Geistling (Standard). Höchstens 5 Wechsel in 24 Stunden.
- Moderation: Zentrale → **🖼 Profilbilder** (Recht `avatars.moderate`, Admins haben es automatisch). Gemeldete Bilder
  prüfen und mit Grund entfernen.

**Server:** nichts extra, läuft mit dem Update. Prüfen mit `ghostnode avatare status`.

---

## Teil C – Mail: Mailcow (größerer Umstieg, in Ruhe machen)

**Was:** Mailcow ersetzt das selbst gebaute Mailsystem. Es bringt eine Admin-Oberfläche, Kalender und Kontakte (SOGo)
und einen Virenscanner mit. Das Admin-Postfach (contact@, admin@, mail@, postmaster@, abuse@) liegt in Mailcow, Zugriff
bekommt, wer das Recht `mail.admin` hat. System-Mails gehen über no-reply@.

**Der Umstieg läuft in Stufen und lässt sich jederzeit rückgängig machen:**

```bash
# 1. DNS: A-Eintrag mail.<domain> auf den Server – KEIN AAAA-Eintrag (sonst Gefahr eines offenen Relays über IPv6)
ghostnode mailcow install        # braucht ≥ 6 GB RAM; läuft danach nur PARALLEL, die alten Mails laufen weiter
#    Passwort der Mailcow-Verwaltung: /etc/ghostnode/mailcow-admin.txt (nur root) – dort sofort Zwei-Faktor einrichten
#    Ansehen vor dem Umschalten: ssh -L 18097:127.0.0.1:18097 root@SERVER, dann im Browser http://127.0.0.1:18097
# 2. Webseite → Zentrale → Rollen: mail.webmail / mail.send vergeben, mail.admin fürs Admin-Postfach
ghostnode mailcow sync           # Postfächer, Aliase, Admin-Postfach (läuft danach alle 5 Minuten selbst)
ghostnode mailcow import         # alte Mails übernehmen (wiederholbar, die Quelle bleibt)
ghostnode mailcow status
# 3. Umschalten – erst wenn alles grün ist:
ghostnode backup && ghostnode mailcow umschalten   # fragt zur Sicherheit nach dem Wort „UMSCHALTEN“
# 4. Testmail von außen rein und raus schicken, dann:
ghostnode mailcow status; ghostnode mail check
# Zurück jederzeit:
ghostnode mailcow zurueck
```

**Gut zu wissen:**
- Nach dem Umschalten gelten die alten App-Passwörter für Mail-Programme nicht mehr. Neue erstellst du in der Mailcow-Oberfläche.
- Konten ohne Mail-Recht bekommen ein Postfach „nur Empfang“, damit Mails von Panel und Mastodon nicht verloren gehen.
- Die Namen admin, contact, mail, postmaster, abuse, no-reply, dmarc und weitere sind für Benutzernamen gesperrt.
- Ungetestet am echten Server: Docker, Mailcow, IMAP und SMTP liefen nur gegen Nachbildungen. Deshalb gibt es die Stufen und `zurueck`.

---

## Teil D – VRC Nexus 9.6.0 (veröffentlicht)

**Neu:**
- **Eine signierte Prüfliste** `VRC-Nexus-9.6.0-signaturen.json` statt einzelner `.sig`-Dateien. Die alten `.sig` gibt es
  noch für 9.6 und 9.7, ab 9.8 nur noch die Liste.
- **Handy-App** ist jetzt ein echter Release-Build mit deinem festen Schlüssel.
- **Linke Leiste:** Die Knöpfe unten links überdecken keine Menüeinträge mehr.
- **Webseite:** Der Marktplatz zeigt „🔏 Prüfliste“ und „signiert ✓“, der F-Droid-Import prüft die Liste.

**Du:** Handy-App einmal installieren. Lässt sie sich nicht über die alte installieren (die alte war ein Debug-Build), die
alte einmal deinstallieren und neu installieren.

---

## Teil E – Webseite: Statusseite, Wegwerf-Mails, Backups

### Statusseite (`status.php`)
Zeigt alle eingerichteten öffentlichen Dienste mit 90-Tage-Verlauf. Öffentlich erscheinen nur kurze Standardtexte,
nie Rechnernamen oder Ports. Für Programme gibt es die Daten als JSON über `status.php?format=json`.
**Hinweise zu Störungen oder Wartungen:** Zentrale → System → **Status-Hinweise** (Recht `status.manage`; jede Rolle mit „System“ hat es automatisch).

### Wegwerf-Mailadressen
Gut 10.500 Wegwerf-Domains sind bei Registrierung und beim Ändern der Mail-Adresse gesperrt.
Zentrale → Benutzer → **Wegwerf-Mails**: eigene Sperren und Ausnahmen, Adresse testen. In der Benutzerliste markiert 🚫 betroffene Konten, gesperrt wird dabei niemand.

### Backups auf mehrere Ziele
Google Drive, Hetzner S3 und Storage Box können gleichzeitig laufen. Fällt ein Ziel aus, laufen die anderen weiter.

```bash
ghostnode cloud ziele                 # Übersicht (alte Einrichtung = Ziel „1“)
ghostnode cloud einrichten hetzner    # neues Ziel, z. B. S3 (Anbieter „Hetzner“, sonst „Other“), Object-Lock-Tage eintragen
ghostnode cloud test hetzner
ghostnode cloud jetzt                 # alle Ziele sofort sichern
```

- **Storage Box:** Typ SFTP auf Port 23. Den Schlüssel vorher mit `ssh-copy-id -p 23 -s u123456@u123456.your-storagebox.de` hinterlegen.
- **Google Drive:** Bei der Warnung „Standard-client_id“ legst du einen eigenen OAuth-Client an (Desktop-App, Bereich `drive.file`, App veröffentlichen).
- **S3 mit Object Lock:** Gesperrte Backups werden beim Aufräumen nie gelöscht.
- In der Zentrale zeigt die Backup-Karte eine Tabelle je Ziel.

---

## Teil F – GhostSocial API / Webcache (Reddit, Bluesky, Mastodon, YouTube)

**Was:** Ein eigener Dienst auf deinem Server, der fremde Plattformen abfragt und zwischenspeichert, nach dem Vorbild
des Lawliet-Webcache, aber in eigenem Code. Webseite (Nexus Pulse) und Bot fragen nur noch ihn.

**Reddit-Quellen**, in dieser Reihenfolge (fällt eine aus, nimmt der Webcache automatisch die nächste):

| Quelle | für wen | Kosten | Standard |
|---|---|---|---|
| offizielle Reddit-API | alle | kostenlos | nur mit eigener Reddit-App (Neuanmeldung zurzeit gesperrt) |
| Arctic Shift | **nur du** (Grauzone) | kostenlos | an |
| reddit-app (Redlib-Verfahren) | **nur du** (Grauzone) | kostenlos | aus |
| RedditAPIs (wie Lawliet) | **nur du** (Grauzone) | ca. 0,0015 $ pro Abruf, Tageslimit 500 | an, sobald Schlüssel da |
| Reddits direkte Feeds | **nur du** (Grauzone) | kostenlos | aus |

Grauzonen-Ergebnisse bekommt nie die Öffentlichkeit, nie die Apps und nie die normalen Discord-Server.

**Einrichten:**

```bash
ghostnode socialapi zugang       # nacheinander: Reddit-Client (falls vorhanden), REDDITAPIS_KEY, YouTube-Schlüssel, X-Token,
                                 # Reddit-App-Kennung/User-Agent/Header (für reddit-app) und am Ende DEINE DISCORD-ID
ghostnode socialapi arcticshift status
ghostnode socialapi reddit-app an      # nur wenn du die App-Kennung eingetragen hast
ghostnode socialapi redditapis status
ghostnode socialapi reddit vrchat neu  # Testabruf im Terminal (auch: hot / top)
```

- RedditAPIs: Konto über https://docs.redditapis.com anlegen, mindestens 10 $ aufladen (0,50 $ Startguthaben gibt es kostenlos).
- Schlüssel nie im Chat posten, nur über `zugang` eingeben.
- `ghostnode webcache …` funktioniert genauso wie `ghostnode socialapi …`.

**Private Reddit-Ansicht:** Webseite → Nexus Web → **Pulse → „Reddit (privat)“**. Nur du siehst sie, als RootAdmin angemeldet.
Es gibt Suche mit Vorschlägen, Sortierung, „🎲 Zufälliger Beitrag“ und Vorschau. 🔞 nur mit Verified 18+, offenem 18+-Bereich und ohne Panik.

**Geändert:** Der öffentliche Reddit-RSS-Ausgang (`nexuspulse.php?rss=…`) ist **aus**, weil Open RSS die Weitergabe verbietet.
Er geht automatisch wieder an, sobald ein offizieller Reddit-Zugang eingetragen ist.

**Hintergrund:** Reddit hat RSS abgeschaltet und beendet die öffentliche API im März 2027 (laut Nachrichtenseiten).

---

## Teil G – Mastodon

- **Rollen aus der Webseite:** Recht `social.moderate` → Moderator, Webseiten-Admins → Admin, du → Owner.
  Die Zuordnung stellst du in der Zentrale ein (Server-Bereich → Karte „Rollen, Alter, Sperrliste“, nur RootAdmins).
- **Altersfrage statt Verified 18+:** Vor dem ersten Mastodon-Login kommt „Bist du mindestens 18?“.
  „Nein“ sperrt das Konto dauerhaft für Mastodon und die IP 90 Tage. Gespeichert wird nur ein Fingerabdruck der IP.
  Die IP-Sperre trifft nur noch unbestätigte Konten, damit Erwachsene am selben Anschluss nicht mitgesperrt werden.
  Eigene Registrierung direkt bei Mastodon ist gesperrt. Wer vor dem Update schon angemeldet war, wird beim nächsten Login gefragt.
- **IFTAS-Sperrliste:** an, täglicher Abgleich. Dein Import von Hand wurde übernommen, Sperren von Hand bleiben immer.
  Prüfen mit `ghostnode mastodon sperrliste probelauf` und `… status`.
- **Datenschutzseite:** Mastodon ist jetzt beschrieben.
- **Einmal testen:** ein Testkonto bannen und wieder entbannen. Die Mastodon-Teile sind nur gegen Nachbildungen getestet.

---

## Teil H – Bann, Sperren auf Zeit, Logs

**Bann (Zentrale → Benutzer & Rechte → 🚫 Banne, Recht `bans.manage`):**
- Ein Bann gilt **für die Person**, über alle Dienste: Webseite, „Mit GhostNode anmelden“, Nexus, Voice, Mailcow, Panel, Mastodon, Discord.
- **Arten:** dauerhaft oder auf Zeit (1 Stunde, 24 Stunden, 3 Tage, 7 Tage, 30 Tage oder eigenes Ende), endet automatisch.
- **Null Toleranz, immer dauerhaft:** Diskriminierung, Extremismus (in jeder Form), Sexualisierung von Minderjährigen, Betrug/Scam.
- Wird ein Zweitkonto verknüpft (Umgehung), wird der Bann automatisch dauerhaft.
- **Mastodon-Löschfrist:** nur bei dauerhaftem Bann, Vorgabe 30 Tage, in der Bann-Maske einstellbar (0 = nie).
- **Entbannen** stellt alles wieder her, Beweise bleiben.
- **Gebannte Person:** sieht auf `bann.php` Grund und Ende und kann einmal Einspruch einlegen.
- **Hängende Aufträge** (z. B. ein Mastodon-Konto, das du schon von Hand gesperrt hast) stehen als „manuell nötig“ mit dem Knopf „Erneut versuchen“.

**Logs (Zentrale → System & Sicherheit):**
- **📋 Ereignis-Log:** System, Dienste, Sicherheit, mit Filtern.
- **🧾 Audit-Log:** Wer hat was in der Verwaltung getan. Einträge lassen sich nicht ändern, jede Änderung würde auffallen.
- **📣 Logs → Discord:** je Log und Bereich einen Kanal, eine Mindest-Stufe und „sofort“ oder „gesammelt“ einstellen.
  🔞-Einträge gehen nur als „🔞 ***“ und nur in Kanäle ab 18.

---

## Teil I – Discord-Bot 2.11.0 (veröffentlicht)

**Neu:**
- **`/reddit`** mit Subreddit-Vorschlägen und dem Knopf „Noch einer“. Grauzonen-Quellen nur für dich, in DMs oder auf Servern,
  die du im Dashboard unter „Besitzer-Quellen“ freigibst. 🔞 nur über das 18+-Tor des Bots.
- **Auto-Posts:** neue Quellen Reddit, Bluesky, Mastodon und YouTube (Dashboard → Auto-Posts). RSS und Bilder bleiben wie bisher.
- **GhostNode-Banne:** gelten auf dem Server der Webseite. Andere Server nur, wenn dort im Dashboard → Webseiten-Reiter
  **„🔨 GhostNode-Banne übernehmen“** an ist (der Bot braucht dort „Mitglieder bannen“). Es werden nur GhostNode-Banne aufgehoben, nie eigene.
- **Webseiten-Logs** erscheinen als Embeds in den in der Zentrale eingestellten Kanälen.
- **Alles Bisherige bleibt drin.**

**Server:** `ghostnode socialapi zugang` hat die Bot-Schlüssel und deine Discord-ID eingetragen, danach `ghostnode bot`.

---

## Teil J – GhostNode Admin-App 0.1.0 (Handy + Uhr)

**Achtung, noch nicht installieren!** Die Version 0.1.0 ist mit einem Ersatz-Schlüssel signiert, weil das Secret im Repo fehlt.

1. GitHub → Repo **instagramm-bridge** → Settings → Secrets and variables → Actions:
   `ANDROID_KEYSTORE_B64` anlegen (gleicher Wert wie in **vrc_nexus**). Falls dort gesetzt, auch `ANDROID_KEYSTORE_PASSWORD`,
   `ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD`.
2. Claude Bescheid sagen. Der Build wird neu gestartet und das Zertifikat geprüft (muss mit `14b6f326…` beginnen, wie VRC Nexus).
3. Danach Gerät koppeln:
   - **Zentrale → System & Sicherheit → 📱 Admin-Geräte → Gerät hinzufügen.** Nur RootAdmins, Passwort und 2FA werden erneut abgefragt.
     Es erscheinen ein Einmal-Code und ein QR-Code, 10 Minuten gültig.
   - oder auf dem Server: `ghostnode admin-geraet neu` (auch `liste` und `sperren`).
   - In der App den QR-Code scannen oder den Code eintippen.

**Was die App kann:**
- Handy: Übersicht (Dienste, Last, Backups, Meldungen), Logs, Banne, **roter Panik-Schalter immer oben**.
- Uhr: Auslastung, Dienste, letzte Logs, Panik.
- Gefährliche Aktionen nur mit Geräte-PIN oder Fingerabdruck. Nach 5 Fehlversuchen löscht die App ihren Schlüssel.
- Uhren dürfen gefährliche Aktionen nur, wenn du das beim Ausstellen ankreuzt.
- Wer gebannt wird oder das Admin-Recht verliert, dessen Geräte sind sofort gesperrt.

---

## Teil K – Regeln für die Helfer (gilt ab heute)

- **Sonnet** ist Standard fürs Bauen und Prüfen, **Opus** nur, wenn Sonnet nicht weiterkommt, und immer für Sicherheit
  (Verschlüsselung, Schlüssel, Anmeldung, Rechte, 18+, Bann, Backups). **Haiku** für Doku, Recherche und Übersetzung.
- **Fable** nie (nur nach Rückfrage, wenn Opus an seine Grenze kommt).
- Gleichzeitig höchstens **2 Opus, 3 Sonnet, 4 Haiku**.
- **Grauzone ≠ illegal:** Grauzone wird gebaut, aber nur für dich. Illegales gar nicht.
- **Codex** arbeitet nur als Ersatz, wenn Claudes Kontingent leer ist, und nur in Bot und D2 Nexus (Regeln in `AGENTS.md`).

---

## Kurz-Checkliste

- [ ] `ghostnode backup` → `ghostnode update --unsigned` → `ghostnode check`
- [ ] `ghostnode socialapi install` → `ghostnode socialapi zugang` (Discord-ID!) → `ghostnode bot`
- [ ] Profilbild in „Mein Bereich“ setzen, `ghostnode avatare status`
- [ ] Backup-Ziele: `ghostnode cloud ziele`, zweites Ziel einrichten
- [ ] Mastodon: `sperrliste probelauf`, ein Testkonto bannen und entbannen
- [ ] Zentrale: Logs → Discord-Kanäle einstellen
- [ ] VRC Nexus 9.6.0 auf dem Handy installieren
- [ ] Secret `ANDROID_KEYSTORE_B64` in instagramm-bridge eintragen, Claude Bescheid sagen
- [ ] Mailcow in Ruhe nach Teil C
