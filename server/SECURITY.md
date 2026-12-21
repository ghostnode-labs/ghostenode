# Sicherheit auf dem Root-Server (ab Webseite 9.4)

Alle Schritte als root auf dem Server. Vorher immer: `ghostnode backup`.

## 1. Server-Code für Admin-Aufträge (Pflicht für „🖥 Server“)

Alles, was den Server verändert (Update, Neustart, Dienste, SSH-Schlüssel, Passwort-Login, Firewall-Sperren, System-Updates), braucht im Admin-Bereich:

1. dein Passwort + 2FA-Code der Webseite (gilt 5 Minuten) und
2. je Auftrag einen **Server-Code**. Den prüft der Server selbst mit einem Schlüssel, den nur root lesen kann (`/etc/ghostnode/agent-otp.key`).

Einrichten (einmal, im Terminal):

```bash
ghostnode agent-2fa          # QR-Code bzw. Schlüssel → neuer Eintrag „GhostNode Server“ in der Authenticator-App
ghostnode agent-2fa status
ghostnode agent-2fa reset    # neuer Schlüssel (z. B. Handy verloren)
```

Ohne diesen Schritt lehnt der Server solche Aufträge ab. Backup, Prüfung, Wächter und Protokolle gehen ohne Code. Jeder Auftrag steht in `/var/log/ghostnode-agent.log` (nur root).

## 2. Nur signierte Updates (Auto-Update)

Das tägliche Auto-Update (04:41) läuft nur, wenn Signaturschlüssel eingerichtet sind. Es übernimmt dann nur Versionen, deren Commit (oder ein Tag darauf) mit einem erlaubten Schlüssel signiert ist, und immer nur per Fast-Forward. Unsignierte Commits obendrauf werden übersprungen, bis wieder ein signierter Commit kommt. Ohne Schlüssel gibt es kein Auto-Update; `ghostnode update` von Hand geht weiter wie bisher (mit Hinweis).

**SSH-Signatur (empfohlen):**

1. Auf deinem eigenen Rechner (nicht auf dem Server) signieren:
   `git config --global gpg.format ssh` · `git config --global user.signingkey ~/.ssh/id_ed25519.pub` · `git config --global commit.gpgsign true`
2. Auf dem Server die erlaubten Schlüssel eintragen (Format von `ssh-keygen` „allowed signers“):
   ```bash
   echo 'besitzerin namespaces="git" ssh-ed25519 AAAA…' > /etc/ghostnode/update-signers
   chmod 644 /etc/ghostnode/update-signers
   ```
3. Freigeben: nach den Commits der Helfer einen signierten Commit oder Tag auf `main` setzen, z. B. `git commit --allow-empty -S -m "Freigabe"` oder `git tag -s freigabe-2026-12-01 -m Freigabe` und pushen. Die Signatur deckt den ganzen Stand dieses Commits ab.

**GPG statt SSH:** öffentlichen Schlüssel als `/etc/ghostnode/update-keys.asc` ablegen (wird in einen eigenen Schlüsselbund `/etc/ghostnode/gnupg` übernommen).

Wichtig: den Schlüssel von GitHub für Web-Commits (Merge über die GitHub-Seite) **nicht** eintragen, sonst könnte jedes übernommene GitHub-Konto „gültig signierte“ Versionen erzeugen.
Bewusst ohne Prüfung (nur im Terminal): `ghostnode update --unsigned`.
Gilt für Webseite, Installer, Discord-Bot und vrc_nexus (HypeRate/Live).

**Zweiter Weg ohne PC (⬆️ Update-Freigabe per Passkey):** Für Webseite (mit Installer) und den Mastodon-Fork kann die Besitzerin einen bestimmten Commit auf der eigenen, statischen Seite `https://freigabe.<DOMAIN>` mit einem eigenen Update-Passkey (rpId `freigabe.<DOMAIN>`, nie die Anmelde-Passkeys) freigeben. Der Root-Agent legt das Angebot (Commit-Liste aus seinem eigenen git) selbst auf die Seite, prüft die WebAuthn-Antwort selbst (Herkunft, Challenge, rpId, UP + UV, Zähler, Signatur), sperrt sich bei Not-Aus selbst und installiert dann genau diesen Commit – nur auf dem festen Zweig, nur vorwärts, einmalig. Update-Passkeys entstehen nur mit `ghostnode freigabe passkey neu` (Fingerabdruck im Terminal mit der Seite vergleichen). Grenze: wer bei GitHub auf den Zweig schreiben kann, kann Commits ablegen – die Seite zeigt deren Betreffzeilen. Details: `server/ROOTSERVER.md` → „Update-Freigabe per Passkey“. Signierte Tags vom PC funktionieren unverändert weiter.
**Dritter Weg: Mastodon ohne Zutun (Besitzerin 2026-12-20: „automatisch heißt ohne dass ich was machen muss“, „es kann ja eigentlich keiner ändern bei uns“):** Für den Mastodon-Fork gibt es **keinen Signaturschlüssel bei GitHub** (verboten) und keine Passkey-Pflicht mehr. (1) **Neue Stände des eigenen Forks** (`ghostnode-labs/mastodon`, nur Zweig `ghostnode`, nur Fast-Forward – Force-Push wird nie übernommen, nur gemeldet) werden beim nächsten nächtlichen Lauf (03:30) ohne Signatur übernommen, mit jedem neuen Commit (Titel, Autor) im Protokoll. **Ehrliche Grenze:** wer auf GitHub Schreibrecht auf den Fork hat, kann damit Code auf den Server bringen – bewusst so entschieden (GitHub-Konto der Besitzerin mit Passkey); Schutz bleiben: nur dieser Zweig, nur vorwärts, Backup + Bau + Migrationen + Prüfung + automatische Rücknahme, der Schalter „Automatische Updates“ in der Zentrale (aus = nichts wird geholt) und das Protokoll. Signierte Tags und die Passkey-Freigabe bleiben zusätzliche Wege; `MSTDN_GN_TAGMODE=tag` verlangt wieder gültig signierte Release-Tags. (2) **Upstream-Updates**: der Server setzt sie selbst aus der Basis (laufender Stand) und einem stabilen Tag `vX.Y.Z` von `https://github.com/mastodon/mastodon` zusammen (Tag-Commit aufgelöst und protokolliert, verschobene Tags abgelehnt, nur Nachfolger der laufenden Upstream-Version, nie Hauptversion; Patch nächste Nacht, Minor Nacht auf Freitag). Merge in eigenem Arbeitsordner mit git ohne Benutzer-/Systemkonfiguration und ohne Hooks; Konflikt oder unklarer Zustand bricht ab, die alte Version läuft weiter („Konflikt – Lead muss nachziehen“). **Grenze:** wer auf `github.com/mastodon/mastodon` schreiben kann, kann auf diesem Weg Code liefern (wie bei den offiziellen Abbildern). Die Upstream-Adresse ist fest im Skript (nicht über die Umgebung änderbar, keine Weiterleitungen); `GN_ALLOW_UNSIGNED=1` gilt nur als Vorsatz des einen Fork-Abrufs (Webseite, Module und Bot bleiben bei ihrer Signaturpflicht); Commit-Titel landen nur bereinigt im Protokoll. Details: `server/ROOTSERVER.md` → Mastodon-Fork.
Wichtig: Der Passkey-Weg ist nur dann stärker als ein Server ohne ihn, wenn auch **Freigabe-Geräte** eingetragen sind (`ghostnode freigabe geraet add`). Sonst kann eine übernommene Webseite über RootAdmin-Aufträge (DNS ändern, Zugänge, Ports) andere Wege gehen, ohne dass ein Gerät bestätigen muss. Die Bot-Release-ZIP hat keine Signatur und wird mit eingerichteten Schlüsseln nicht mehr benutzt.

## 3. Verschlüsselte Backups

```bash
# auf deinem eigenen Rechner (nicht auf dem Server):
age-keygen -o ghostnode-backup.key          # privater Schlüssel: offline aufbewahren (Passwort-Manager, USB-Stick)
age-keygen -y ghostnode-backup.key          # zeigt den öffentlichen Schlüssel (age1…)
# auf dem Server:
echo 'age1…' > /etc/ghostnode/backup-recipients.txt
ghostnode backup                             # → /var/backups/ghostnode/ghostnode-<datum>.tar.age
```

Wiederherstellen (auf deinem Rechner): `age -d -i ghostnode-backup.key ghostnode-<datum>.tar.age > ghostnode-<datum>.tar`.
Ältere, unverschlüsselte Backups laufen nach 14 Tagen ab. Sofort löschen: `find /var/backups/ghostnode -name 'ghostnode-*.tar' -delete`.
Empfehlung: die `.tar.age`-Dateien zusätzlich auf einen zweiten Ort kopieren (ein Backup auf demselben Server fällt mit ihm aus).

## 4. Eigene Dienst-Benutzer

Bot (`gn-bot`), Live-Dienst (`gn-live`), HypeRate (`gn-hr`) und Lavalink (`gn-lava`) laufen ab dem nächsten `ghostnode update` unter eigenen Benutzern. Fremde Prozesse sind für sie unsichtbar (`ProtectProc=invisible`). Der Code gehört root und ist nur lesbar. Schreiben dürfen sie nur in ihre Datenordner (z. B. `/opt/ghostnode/discord-bot/data`). PHP-FPM läuft weiter als `ghostnode`, darf aber nur `data/` und `uploads/` der Webseite ändern.

## 5. Docker-Ports (Spielserver)

Docker veröffentlicht Container-Ports an ufw vorbei. Ab 9.4 lässt die Kette `DOCKER-USER` von außen nur die Ports aus `/etc/ghostnode/docker-ports.conf` durch. Beim ersten Lauf wird die Datei aus den gerade veröffentlichten Ports angelegt. Für neue Spielserver den Port eintragen (z. B. `25565`, `27015:27030/udp`) und dann `ghostnode update --only=fw` ausführen.

## 6. Sonstiges

- HSTS gilt mit Subdomains. Hat eine Subdomain kein HTTPS, dann in `/etc/ghostnode/setup.conf` `HSTS_SUBDOMAINS='0'` setzen und `ghostnode update` ausführen.
- Lavalink wird nur mit passender SHA-256-Prüfsumme ersetzt (Angabe von GitHub). Für eine feste Version `LAVALINK_VERSION` und `LAVALINK_SHA256` in `setup.conf` eintragen.
- FTP für Poster geht nur verschlüsselt (FTPS erzwungen). Wer FTP nicht braucht: `ghostnode update --skip=ftp` und den Port in ufw schließen.

## Server-Aufträge aus dem Admin-Bereich (ab 9.5.3)

- **RootAdmin:** Nur Webseiten-Benutzer, die root auf dem Server freischaltet, dürfen Server-Aufträge geben (Backup, Updates, Neustarts, SSH, Firewall …). Alle anderen Admins sehen die Server-Seite nur an.
  `ghostnode rootadmin @name` (freischalten), `ghostnode rootadmin -d @name` (entziehen), `ghostnode rootadmin list`.
  Die Liste liegt in `/etc/ghostnode/superusers` (nur root darf schreiben); der Server prüft sie selbst bei jedem Auftrag. In der Benutzerliste steht bei diesen Konten „RootAdmin“. Nicht zu verwechseln mit der Webseiten-Rolle „SuperAdmin“ (geschützte Rolle direkt unter der Besitzerin): SuperAdmin-Rolle ≠ RootAdmin. Der frühere Name von RootAdmin war „Superuser“; `ghostnode superuser …` bleibt als Alias.
- **Zusätzliche Bestätigung (optional, Standard aus):** Passwort + 2FA auf der Webseite (Einstellung `server_stepup = 1`) und/oder Server-Code je Auftrag (`ghostnode agent-2fa neu`, ausschalten mit `ghostnode agent-2fa aus`).
