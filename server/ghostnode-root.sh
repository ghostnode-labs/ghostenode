#!/usr/bin/env bash
# =====================================================================================================
#  GhostNode Root-Server – Einrichtung, Updates und Prüfung (Debian 12 / Ubuntu 22.04 / 24.04)
#
#  Rollen: „alles“ (Standard) – Webseite (GitHub ghostenode), MariaDB, Discord-Bot (node_discord), HypeRate-Weiterleitung
#          (vrc_nexus), TURN, Mumble, FTPS, Mail, Cron, Backup.   „dienste“ – Webseite bleibt woanders (z. B. Plesk).
#  nginx ist immer der Reverse Proxy vorne (80/443, TLS); Webseite (Apache intern), Bot und HypeRate-Weiterleitung laufen
#  dahinter als eigene Dienste. Umzug von Plesk: „migrate“ (MySQL-Export + data/ + uploads/).
#
#  Bausteine:
#    web   Webseite (Apache + PHP-FPM, eigener Benutzer „ghostnode“, Git-Checkout → Updates per git pull)
#    db    MariaDB (oder SQLite), Datenbank + Benutzer mit Zufallspasswort
#    tls   Let's-Encrypt-Zertifikate für alle Namen, automatische Verlängerung
#    hr    HypeRate-Weiterleitung (Node.js, hr.<domain>)
#    bot   GhostNode-Discord-Bot mit Web-Dashboard (Node.js, discord.<domain>)
#    turn  TURN/STUN-Server (coturn) für Sprach-/Videoanrufe im Nexus-Chat (turn.<domain>)
#    ftp   FTPS-Eingang für VRChat-Poster (nur der Poster-Eingangsordner, kein Zugriff auf die Seite)
#    mail  Mailversand über einen SMTP-Anbieter (Status-Meldungen per E-Mail)
#    voice Mumble-Sprachserver (voice.<domain>, ohne Pterodactyl als Dienst, mit Pterodactyl über dessen Egg)
#    cron  Aufgabenplaner der Webseite alle 5 Minuten (nur Rolle „alles“) + tägliches Server-Backup
#    fw    Firewall (ufw), fail2ban, automatische Sicherheitsupdates
#    panel Gameserver-Panel Pelican + Wings (optional: ghostnode pelican install / install --rolle=panel, panel.<domain>)
#    social Mastodon (optional: ghostnode mastodon install / install --rolle=social, social.<domain>, Docker Compose)
#    docs  Dokumente: CryptPad (optional: ghostnode docs install, cdocs.<domain> + cdocs-sandbox.<domain>, „Mit GhostNode anmelden“)
#    cloud Nextcloud (optional: ghostnode nextcloud install, cloud.<domain>, Docker Compose, „Mit GhostNode anmelden“ mit Recht cloud.access)
#    pixel Pixelfed (optional: ghostnode pixelfed install, pixel.<domain>, fester Commit, eigener PHP-Pool, „Mit GhostNode anmelden“ mit Recht pixelfed.access)
#    darkroom zweite Pixelfed-Instanz nur 18+ (optional: ghostnode darkroom install, darkroom.<domain>, Tor vor jeder Anfrage, Verified 18+, Sperre hart = + Recht darkroom.access)
#    mailcow Mailcow (optional: ghostnode mailcow install → import → umschalten; ersetzt Postfix/Dovecot/rspamd/Roundcube, mail.<domain>)
#    wings Zweiter Knoten „nur Wings“ (ghostnode install --rolle=wings --fqdn=node2.<domain>): Docker + Wings, ufw, Zertifikat, Backup – ohne Webseite/Datenbank/Mail
#
#  Aufruf (als root):   ghostnode <befehl>   (Befehl wird bei install/update angelegt; sonst einmal: bash ghostnode-root.sh cli)
#    bash ghostnode-root.sh install            alles einrichten (fragt nach Domain, E-Mail und Schlüsseln)
#    bash ghostnode-root.sh update             Webseite, Weiterleitung und Bot aktualisieren, Dienste neu starten
#    bash ghostnode-root.sh bot                nur den Discord-Bot aktualisieren (Git oder neueste Release-ZIP), neu starten und prüfen
#    bash ghostnode-root.sh certs              Zertifikate (erneut) holen – z. B. wenn DNS beim install noch nicht stand
#    bash ghostnode-root.sh secrets            Schlüssel (Discord, HypeRate, SMTP …) ändern und übernehmen
#    bash ghostnode-root.sh bungie             nur die Bungie-Werte für D2 Nexus (Anmeldung + Chat) eintragen
#    bash ghostnode-root.sh check              alles prüfen (Dienste, Seiten, PHP-Erweiterungen, Zertifikate)
#    bash ghostnode-root.sh backup             Server-Backup jetzt (Datenbank, data/, Bot-Daten, Einstellungen)
#    bash ghostnode-root.sh versionen [update WERKZEUG|alle]   neueste stabile Versionen der fest eingetragenen Werkzeuge, geprüft aktualisieren
#    bash ghostnode-root.sh login …            Notfall-Zugang zur Webseite: liste | entsperren | passwort BENUTZER | 2fa-aus BENUTZER | wiederherstellen BENUTZER | aktivieren BENUTZER
#    bash ghostnode-root.sh bericht            Zustand zum Weitergeben (Versionen, Dienste, Datenbank, letzte Fehler) – ohne Passwörter
#    bash ghostnode-root.sh usedb              Webseite auf die MariaDB umschalten (zeigt vorher die Konten dort)
#    bash ghostnode-root.sh pma [status|update|rollback|remove]   phpMyAdmin (nur mit MariaDB/MySQL, Anmeldung über die Webseite)
#    bash ghostnode-root.sh olddb              alte MySQL (z. B. Plesk) übernehmen bzw. erneut holen (--force), Zugang ändern (--neu)
#    bash ghostnode-root.sh waechter …         externer Wächter auf einem Zweitserver (prüft diesen Server von außen, meldet über Discord/ntfy)
#    bash ghostnode-root.sh crons              geplante Aufgaben (Webseite, Wächter, Backup, Auto-Update) mit letztem Ergebnis
#    bash ghostnode-root.sh migrate …          Umzug von Plesk: MySQL-Datenbank + data/ + uploads/ (richtet die Webseite hier ein)
#        --db=/root/plesk-dump.zip            Datenbank-Export aus Plesk (.sql, .sql.gz oder .zip)
#        --from=HOST --src-db=NAME --src-user=BENUTZER [--src-port=3306]   … oder direkt von der Plesk-MySQL (Passwort wird gefragt)
#        --files=/root/httpdocs.zip           Zip/Tar des Plesk-Webordners (oder nur data/ + uploads/)
#        nur --files (+ --from=PLESK-IP): Datenbank-Zugang wird aus data/config.php im Archiv gelesen und direkt geholt
#  Optionen:
#    --yes            keine Rückfragen (Werte aus /etc/ghostnode/setup.conf bzw. Umgebung)
#    --no-tls         keine Zertifikate holen (Test / DNS noch nicht umgestellt)
#    --only=a,b       nur diese Teile (web,db,tls,hr,bot,turn,voice,ftp,mail,cron,fw,postfach) – „ghostnode mail an“ (9.7) gehört zu postfach
#    --skip=a,b       diese Teile auslassen (music = Musik-Dienst Lavalink für den Bot)
#
#  Neben Pterodactyl (Panel + Wings) oder einem anderen nginx: wird automatisch erkannt. Dann bleibt nginx vorne auf 80/443
#  (Panel unverändert), Apache läuft nur intern auf 127.0.0.1:18080, die Firewall wird nie zurückgesetzt, Wings-Ports bleiben
#  offen, PHP bleibt auf der Version des Panels, eine vorhandene MySQL wird mitbenutzt statt ersetzt.
#
#  Geheimnisse (Bot-Token, Client-Secrets, HypeRate-Key, SMTP-Passwort) werden nur auf dem Server abgefragt und
#  in /etc/ghostnode/secrets.env (chmod 600) gespeichert – nie im Repository. Erzeugte Zugangsdaten (Datenbank,
#  FTP, Mumble-SuperUser) stehen in /etc/ghostnode/zugaenge.txt (chmod 600, root) – auf dem Bildschirm und in Cron-/Update-
#  Protokollen erscheint immer nur der Pfad, nie ein Passwort.
# =====================================================================================================
set -Eeuo pipefail
SCRIPT_VERSION=1
umask 022
# Kern (server/lib/NN-THEMA.sh) und Module (server/module/NN-NAME.sh) werden an genau der Stelle geladen, an der der Code früher im
# Einzelskript stand. Beide nur aus dem eigenen (signierten) Checkout und mit derselben Prüfung (gn_quelle_ok): nur für Gruppe root
# beschreibbar → root korrigiert und lädt; Link, fremder Besitzer oder für Andere/fremde Gruppe beschreibbar (Datei oder Ordner) → root
# korrigiert die Rechte und bricht den Lauf ab (Inhalt erst prüfen).
GN_MOD_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)/module"
GN_LIB_DIR=${GN_MOD_DIR%/module}/lib
GN_LADER_UID=$(id -u)        # einmal je Lauf statt je Datei
declare -gA GN_LADER=()   # Zustand des Laders: „stat:PFAD“ → „Besitzer Gruppe Rechte“, „ok:ORDNER“ (Ordner als root geprüft), „warn:ORDNER“ (Hinweis gezeigt)
gn_quelle_ok() {   # gn_quelle_ok ORDNER DATEI ART ARTEN – Datei vorhanden? (fehlt → Abbruch) · für Gruppe/Andere beschreibbar → als root korrigieren
    local d=$1 f="$1/$2" art=$3 arten=$4 x u g m s
    [ -f "$f" ] || { echo "✖ $art fehlt: $f – Checkout unvollständig (git -C \"${d%/server/*}\" status)" >&2; exit 1; }
    # Besitzer/Gruppe/Rechte des Ordners und aller *.sh darin mit EINEM stat je Ordner (früher 3–4 Prozesse je Datei, ~0,5 s je Lauf).
    # Unbedenklich: was hier als „nur root schreibt“ gilt, kann bis zum Laden niemand außer root ändern.
    if [ -z "${GN_LADER[stat:$d]:-}" ]; then
        while read -r u g m x; do GN_LADER[stat:$x]="$u $g $m"; done < <(stat -L -c '%u %g %a %n' -- "$d" "$d"/*.sh 2>/dev/null || :)
        GN_LADER[stat:$d]=${GN_LADER[stat:$d]:-?}
    fi
    # Sicherheit: als root nie eine Datei laden, die jemand anderes als root (oder die Gruppe root) geändert haben könnte – Link, fremder
    # Besitzer, für Andere bzw. eine fremde Gruppe beschreibbar (Datei oder Ordner). Dann Rechte korrigieren, aber DIESEN Lauf
    # abbrechen: der Inhalt kann schon verändert sein (erst „git status“/„git diff“ prüfen, dann erneut).
    if [ "$GN_LADER_UID" = 0 ]; then
        [ -L "$f" ] && { echo "✖ $art ist ein Link: $f – wird nicht geladen (Checkout prüfen)" >&2; exit 1; }
        for x in "$d" "$f"; do
            [ "$x" = "$d" ] && [ -n "${GN_LADER[ok:$d]:-}" ] && continue
            s=${GN_LADER[stat:$x]:-?}; [ "$s" != "?" ] || s=$(stat -L -c '%u %g %a' -- "$x" 2>/dev/null || :)
            u=${s%% *}; s=${s#* }; g=${s%% *}; m=${s#* }
            [[ $u =~ ^[0-9]+$ && $g =~ ^[0-9]+$ && $m =~ ^[0-7]{3,4}$ ]] || { echo "✖ $art nicht prüfbar: $x" >&2; exit 1; }
            if [ "$u" != 0 ] || (( 8#$m & 8#002 )) || { [ "$g" != 0 ] && (( 8#$m & 8#020 )); }; then
                chown root:root "$x" 2>/dev/null; chmod go-w "$x" 2>/dev/null
                echo "✖ $x durfte jemand außer root ändern (Besitzer $u, Gruppe $g, Rechte $m) – Rechte jetzt korrigiert, dieser Lauf bricht ab." >&2
                echo "  Inhalt prüfen (git -C \"${d%/server/*}\" status / diff), dann erneut aufrufen." >&2
                exit 1
            fi
        done
        GN_LADER[ok:$d]=1
    fi
    s=${GN_LADER[stat:$f]:-?}; [ "$s" != "?" ] || s=$(stat -L -c '%u %g %a' -- "$f" 2>/dev/null || :)
    m=${s##* }; [[ $m =~ ^[0-7]{3,4}$ ]] && (( 8#$m & 8#022 )) || return 0
    # für Gruppe/Andere beschreibbar (z. B. Checkout per Archiv mit umask 002): als root sofort auf „nur root schreibt“ setzen, sonst nur warnen
    if [ "$GN_LADER_UID" = 0 ] && chown root:root "$f" 2>/dev/null && chmod go-w "$f" 2>/dev/null; then
        [ -n "${GN_LADER[warn:$d]:-}" ] || echo "⚠ $arten waren für Gruppe/Andere beschreibbar – Rechte korrigiert (nur root schreibt). Checkout prüfen: git -C \"${d%/server/*}\" status" >&2
    else [ -n "${GN_LADER[warn:$d]:-}" ] || echo "⚠ $arten sind für Gruppe/Andere beschreibbar (als root: chmod -R go-w \"$d\")" >&2; fi
    GN_LADER[warn:$d]=1
}
gn_lib_ok() { gn_quelle_ok "$GN_LIB_DIR" "$1" Kerndatei Kerndateien; }   # gn_lib_ok DATEI – Kern aus server/lib/
gn_modul_ok() { gn_quelle_ok "$GN_MOD_DIR" "$1" Modul Module; }        # gn_modul_ok DATEI – Modul aus server/module/

gn_lib_ok 10-konstanten.sh && . "$GN_LIB_DIR/10-konstanten.sh"   # Kern: konstanten

gn_lib_ok 20-ausgabe.sh && . "$GN_LIB_DIR/20-ausgabe.sh"   # Kern: ausgabe

gn_modul_ok 01-socialapi-quellen.sh && . "$GN_MOD_DIR/01-socialapi-quellen.sh"   # gn-socialapi-quellen

# ---------------------------------------------------------------- Hilfe + Befehl „ghostnode“
show_help() {
    local b='' d='' z=''; [ -t 1 ] && { b=$'\e[1;36m'; d=$'\e[2m'; z=$'\e[0m'; }
    cat <<EOF
${b}ghostnode${z} – GhostNode Root-Server verwalten (als root)

${b}Aufruf:${z} ghostnode <befehl> [optionen]      ${d}(oder: bash $(readlink -f "$0") <befehl>)${z}

${b}Täglich${z}
  update            alles aktualisieren: Webseite, Bot, Musik (Lavalink, yt-dlp, ffmpeg), Firewall/fail2ban, Befehl – dann prüfen
                    (nur Fast-Forward; mit Schlüsseln in /etc/ghostnode/update-signers nur signierte Versionen, siehe server/SECURITY.md;
                     --unsigned = von Hand bewusst ohne Prüfung)
  update dienste    alle Dienste wie „<dienst> update“ (auch Pixelfed/GhostChat/Darkroom auf den gepinnten Stand), ohne apt update/upgrade
  update <dienst>   nur EINEN Dienst aktualisieren, ohne Systempakete – z. B. webseite, bot, nexus-live, hyperate, mumble, mastodon, pixelfed,
                    darkroom, matrix, nextcloud, cryptpad, mailcow, pelican, wings, nitter, socialapi, mcp, instagram, fdroid, sylvan, dns,
                    zweitdomain, webmail, postfach, pma … (auch Ghost-Namen: GhostSocials, GhostChat, GhostCloud, GhostPad, GhostMail,
                    GhostServers, GhostPictures, GhostStrip, GhostVoice, GhostX; Groß/Klein egal; nicht eingerichtet → nur ein Hinweis)
  update server     nur Systempakete (apt update + upgrade, unbeaufsichtigt; meldet, ob ein Neustart nötig ist) – keine Dienste
  bot               nur den Discord-Bot aktualisieren (Git oder neueste Release-ZIP), neu starten, prüfen
  bot heimserver <Server-ID> [--besitzerin=<Discord-ID>] | status | aus
                    Telegram-/GhostChat-Verwaltung im Bot: nur in diesem Discord-Server und nur für die Besitzerin
  bot raeume an|aus|status
                    GhostBot darf im eigenen GhostChat private Räume und Spaces anlegen und dorthin einladen (Tickets, Vorlagen);
                    nur per Einladung – nie öffentlich, kein Alias, kein Raumverzeichnis. aus: nur das Recht weg, die Räume bleiben
  check             alles prüfen (Dienste, Seiten, PHP-Erweiterungen, Zertifikate)
  bericht           Zustand zum Weitergeben (Versionen, Dienste, letzte Fehler) – ohne Passwörter
  crons             geplante Aufgaben mit letztem Ergebnis
  backup            Server-Backup jetzt
  versionen [liste|pruefen|update WERKZEUG|alle [--ja]]   🔄 neueste stabile Versionen der fest eingetragenen Werkzeuge (Mastodon,
                    Mailcow, Pelican, Composer, phpMyAdmin, Roundcube, rclone) mit Sicherheitshinweis; „update“ holt Version + Prüfdaten
                    (Digest/Commit/SHA-256/Signatur) aus der offiziellen Quelle, fragt nach „ja“, macht ein Backup und schreibt
                    /etc/ghostnode/versions.env (Hauptversionen nur einzeln mit „hauptversion“)
  cloud [ziele|status|einrichten|test|jetzt|liste|an|aus|entfernen] [NAME]   Kopie der verschlüsselten Backups in eine oder
                    mehrere Clouds (Google Drive, OneDrive, Dropbox, S3/B2, Hetzner Storage Box …) über rclone – optional; ohne NAME
                    alle Ziele; aus --zugang-loeschen löscht auch den Zugang
  cloud neu NAME --typ=sftp --host=H --benutzer=U [--port=23] | --typ=s3 --endpoint=E [--region=R] [--lock=TAGE]  [--dir=…] [--keep=TAGE]
                    [--bwlimit=10M]   Ziel ohne Browser-Anmeldung anlegen (Storage Box: eigener SSH-Schlüssel; S3: Zugang verdeckt
                    oder --zugang-stdin) · cloud aendern NAME [--dir=…] [--keep=TAGE] [--bwlimit=…|-] [--lock=N] [--an|--aus]
                    · cloud entfernen NAME [--zugang-loeschen]   (alles auch in der Zentrale → 💾 Backup)
  backup [einstellen [--tage=N] [--zeit=HH:MM]|pruefen]   Aufbewahrung (3–365 Tage) und Uhrzeit des täglichen Backups;
                    neuestes Archiv prüfen (age-Kopf/Größe, nie entschlüsseln)
  backup einstellen --groesse=ok   nach bewusstem Verkleinern: Größe des neuesten vollständigen Archivs als neue Vergleichsgröße
                    bestätigen (löscht nichts, braucht kein Cloud-Ziel) und neu prüfen – die Warnung verschwindet
  backup einstellen --nur-cloud=an|aus   Archive nur im Cloud-Ziel (S3, Storage Box …): lokal bleibt das neueste, ältere gehen, sobald ihre
                    Kopie im Ziel nachgewiesen ist · backup aufraeumen [--ja]: dasselbe von Hand (zeigt erst Liste und Platz)
  backup test [DATEI|status]   Rückspiel-Test ohne Eingriff in den Betrieb: Teile, Datenbank-Dump in eine Wegwerf-Datenbank, SQLite,
                    Stichprobe (auch monatlich beim Backup) · backup nachloeschen: nach jeder Rückspielung gelöschte Konten erneut löschen
  speicher [status|einrichten --host=H --user=U [--port=23]|test|an|aus|bereich liste|bereich an|aus NAME|alle [--ja] [--vordergrund]|wiederherstellen|entfernen]
                    🗄 Zusatzspeicher: Storage Box (eigener Sub-Account, nie der Backup-Zugang) per rclone mount; Bereiche
                    (F-Droid-Downloads, Mastodon-Medien, Spielserver-Backups) auslagern – kopieren, prüfen, umschalten; nie Datenbanken,
                    Mail oder Backups; Inhalte nicht im täglichen Backup (auch in der Zentrale → 💾 Backup & Speicher)
  speicher import [status|einrichten onedrive|google|dropbox|pcloud|box|icloud|start|pruefen|stoppen|entfernen]
                    📥 einmaliger Umzug aus einer (US-)Cloud auf die Storage Box: eigener Sub-Account, rclone copy (nie löschen),
                    Hintergrund, Prüfung „vollständig“; Zugang nicht im täglichen Backup (server/ROOTSERVER.md → Umzug aus OneDrive)

${b}Einstellungen${z}
  secrets           Schlüssel (Discord, HypeRate, SMTP …) ändern und übernehmen
  bungie            Bungie-Werte für D2 Nexus eintragen
  certs             Zertifikate (erneut) holen
  scriptload        eigene Skripte aus server/scripts (Git) auf den Server spielen → Befehle gn-NAME
  scripts           installierte eigene Skripte anzeigen      script NAME [arg]  eines ausführen
  musik-login [neu|aus]   YouTube-Anmeldung für die Bot-Musik („This video requires login“)
  sshkey [status|add|list|remove N|lock|unlock]   SSH-Schlüssel für root; „lock“ schaltet die Passwort-Anmeldung sicher ab
  agent-2fa [status|neu|reset|aus]  Server-Code (Authenticator) für normale Admins – nur damit dürfen sie Server-Aufträge geben;
                    RootAdmins brauchen keinen (Zugänge, RootAdmin, Ports öffnen bleiben RootAdmins vorbehalten)
  rootadmin [@name|add @name|-d @name [--force]|list]  festlegen, welche Webseiten-Benutzer Server-Aufträge geben dürfen
                    (RootAdmins werden über die GhostID-Anmeldung auch Admin im Panel und in Mastodon; den letzten RootAdmin
                    entfernt nur „-d @name --force“; in der Zentrale → 🖥 Server → 👑 RootAdmin können RootAdmins das auch – mit Passwort + 2FA + Server-Code)
                    (Alias: ghostnode superuser … – der alte Name funktioniert weiter)
           besitzerin [NAME|--entfernen]   👑 Besitzerin der Webseite eintragen (nur im Terminal): darf alles, was RootAdmins dürfen
  superadmin [list|add @name|-d @name]   👑 Rolle „SuperAdmin“ der Webseite vergeben/entziehen – im Terminal ohne 2FA
                    (in der Zentrale immer Passwort + echte 2FA, GhostVPN ersetzt sie dort nicht; die Besitzerin braucht die Rolle nicht)
  admin-geraet [neu [@konto] [handy|uhr] [--tage=N] [--rechte=…]|liste [@konto]|sperren gnd_…]
                    📱 Admin-App (Handy/Uhr): Einmal-Code + QR zum Anmelden eines Geräts, Geräte anzeigen, sofort sperren
  freigabe [status|geraete|geraet add <fingerabdruck>|geraet entfernen <fingerabdruck>] [--yes]
                    🔐 Freigabe-Geräte (nur root, nur im Terminal): RootAdmin bestätigen Aufträge in der Admin-App, der Agent prüft die
                    Signatur selbst. Normale Admins können dann „Freigabe anfragen“ statt Server-Code; RootAdmin-Aufträge (Zugänge,
                    RootAdmin, Ports öffnen, DNS) brauchen ab dem ersten Gerät auch für RootAdmin eine Bestätigung auf dem Gerät
  freigabe passkey [liste|neu|entfernen <fingerabdruck>] | freigabe sperre [status|an|aus]
                    ⬆️ Update-Freigabe per Passkey (zweiter Weg neben signierten Tags vom PC): eigener Update-Passkey nur für
                    https://freigabe.<domain> (statische Seite, nie die Anmelde-Passkeys); der Agent prüft selbst, nur neuere Commits
                    des festen Zweigs; bei Not-Aus sperrt er sich selbst, „sperre aus“ hebt das nur als root auf
  firewall [status|auf <port[-port]> <tcp|udp|beide> [kommentar] [--von=CIDR]|zu <port[-port]> <tcp|udp|beide>|sync|pelican [an|aus]]
                    🧱 Ports freigeben/schließen (ufw + Docker-Kette für Spielserver); SSH, 80, 443 und eigene Dienst-Ports sind geschützt;
                    pelican an|aus = Ports der Pelican-Server automatisch freigeben (Standard: an, jede Minute abgeglichen)
  sso [status|admin-sync]   GhostID-Anmeldung der Dienste · RootAdmin → Admin jetzt abgleichen (sonst alle 10 min)
  avatare [status|sync]     Profilbilder der Webseite → Mastodon + Gameserver-Panel (GhostNode ist die einzige Quelle; sonst automatisch)
  bann [status|sync]        GhostNode-Bann → Mastodon: sperren/entsperren, Löschung nach der Frist (sonst automatisch jede Minute)
  konto-dienste [status|an [--nur=NR,NR]|aus|sync|pad NUMMER]   gelöschte Konten auch in GhostCloud, GhostChat, GhostSocials, … löschen (sonst automatisch jede
                            Minute); an|aus: Freigabe auf diesem Server (ohne sie wird nie gelöscht; eine Rückspielung der Datenbank nimmt sie weg);
                            an --nur=…: Probelauf, 24 Stunden nur für diese (höchstens 5) Konten;
                            pad: Block-Schlüssel eines GhostPad-Kontos zum Archivieren von Hand
  pma [status|update [--force]|rollback|remove]   phpMyAdmin (nur MariaDB/MySQL): feste, geprüfte Version; öffnen nur im Admin → 🗄 Datenbank
  pelican [status|install|update|remove|logs]     Gameserver-Panel (Pelican + Wings) auf panel.<domain> – optional
           theme [an|aus]                          GhostNode-Look im Panel (Standard: an)
           wartung [an|aus|status]                 Wartungsmodus des Panels (503 für Besucher); „aus“ hilft nach einem abgebrochenen Update
           subuser-picker [an|aus]                 Unterbenutzer aus vorhandenen Panel-Konten wählen (Suche ohne E-Mail; Standard: an)
           sso [an|aus|status]                     Anmeldung nur über GhostID (automatisch, Standard: an) – Notzugang /login?lokal=1
           grenzen [status|sync]                   Grenzen je Rolle (Server, CPU, RAM, Platte) ins Panel; Server ohne Panel-Recht sperren
  wings [status|update|config|tls|firewall|backup|check|start|stop|restart|logs|remove]
                    🎮 Zweiter Knoten „nur Wings“ (Gameserver ohne Webseite; das Panel läuft auf dem ersten Server): Konfiguration aus dem Panel
                    (config: von stdin oder --datei=PFAD, geprüft, Token nie sichtbar), Zertifikat (tls), Firewall (firewall --ports=…), Backup
  mastodon [status|install|update|remove|logs]    Mastodon auf social.<domain> – optional (Docker Compose)
           admin @name E-MAIL | register offen|antrag|zu    Besitzer-Konto anlegen · Registrierung (Standard: zu)
           theme [an|aus]                          GhostNode-Look (eigenes CSS; Standard: an)
           maskottchen [fuchs|geist|aus]           eigenes Maskottchen (Standard: Geisterfuchs, nur wenn noch keins da ist)
           quelle [status|original|ghostnode]      offizielle Abbilder oder eigener GhostNode-Fork (signiert, auf dem Server gebaut; Backup, Rücknahme)
           bauen                                   GhostNode-Fork nur bauen (20–30 min), ohne umzuschalten (aus dem neuesten gültig signierten Release-Tag ghostsozial-vX.Y.Z)
           check                                   Update-Prüfung, Quell-Link (AGPL §13), Auto-Update, Backup-Teil, Dienste prüfen
           tor [status|an [@owner-konto] --yes|aus]  Tor des Forks (GHOSTNODE_GATE): Anmeldung nur mit GhostID, Rechte/Sperren/Panik von der Webseite – nur zusammen mit neuer OIDC-App,
                                                   Verbindung und Notzugang (lokales Owner-Konto mit 2FA); Prüfung + signierter Ping vorher, beendet alle Sitzungen einmal; Standard AUS
           owner-verknuepfen [@konto] WEBSEITEN-NAME   lokales Owner-Konto mit ihrer GhostID verknüpfen (nie automatisch zusammenführen)
           sozapi [status|rotieren|alt-entfernen]  Verbindung Webseite ↔ GhostSocials: Geheimnis nur auf dem Server (ghostsozials-web.env + mastodon.env), nie angezeigt; rotieren behält das alte als _PREV
           update-check [status|an|aus]            Update-Prüfung bei api.joinmastodon.org – Standard AUS (läuft über das US-CDN Fastly, CLOUD Act); auch: install|update --update-check=an|aus
           autoupdate [status|jetzt|probelauf|an|aus|freigeben|wiederherstellen --yes]   automatische Updates des Forks: täglich 03:30 (cron), Sicherheit in der nächsten Nacht,
                                                   normal nur in der Nacht auf Freitag; je Lauf Backup + DB-Sicherung, Prüfung, Rücknahme, Meldung (Schalter: Zentrale)
           abzeichen | farben                      Abzeichen-Emojis (:gn_admin: …) einspielen · Rollen-Farben (Admin rot, Moderator grün …; „rollen“ = Abgleich mit der Webseite)
           sso [an|aus|status] | sso verknuepfen @konto WEBSEITEN-NAME   Anmeldung automatisch über GhostNode (Notzugang
                                                   /auth/sign_in?lokal=1) · eigenes Konto mit der GhostID verknüpfen
           remove --daten-loeschen                 auch Daten + Schlüssel löschen (Backup vorher, zwei Bestätigungen)
           zahlen | benutzer suche TEXT|antraege|rolle NAME admin|moderator|keine|sperren|entsperren|bestaetigen|freigeben NAME
                                                   🧩 Konten verwalten (wie Zentrale → Dienste; nie Owner, nie Rollen des Webseiten-Abgleichs)
           domain liste|sperren D|freigeben D | pflege cache|medien TAGE | admin-abgleich | einstellen --registrierung=aus|pruefung|offen
           regeln                                  📜 Regeln aus der Regel-Zentrale übernehmen (auch: pixelfed regeln · darkroom regeln (nur 18+) ·
                                                   matrix regeln sfw|18 = Regel-Raum bzw. 🔞-Räume); Text kommt nie über die Befehlszeile
           fetcher [status|an [@konto …] [--neu]|aus [@konto …]]   🤖 FediFetcher: holt fehlende Antworten/Beiträge (nur lesen, alle 15 min;
                                                   Vorgabe Konto der Besitzerin; Not-Aus/Wartung der Webseite → übersprungen)
  docs [status|install [--domain=cdocs.D] [--sandbox=cdocs-sandbox.D]|umziehen|update|remove|einstellungen|supporter|theme|logs]   📝 Dokumente: CryptPad (Ende-zu-Ende-
                    verschlüsselte Texte, Tabellen, Whiteboards, Formulare, Kanban, Code) mit „Mit GhostID anmelden“ (Recht docs.access) – optional
       umziehen [zurueck] [--domain=cdocs.D] [--sandbox=…]   bestehende Einrichtung (docs.) auf neue Namen: Plan, DNS, Backup, Zertifikat,
                                            Umschalten, Rückweg; alte Adressen leiten weiter. Nie von selbst bei „update“
       admin add|entfernen '[name@cdocs.D/…]' | admin liste    CryptPad-Admins (öffentlicher Signaturschlüssel aus CryptPad → Einstellungen)
       quota [MB] [--upload=MB] · office an|aus · sso nur|offen   Speicher je Konto · Tabellen/Word/Präsentationen · nur GhostIDs
       supporter [status|sync]              mehr Speicher für Supporter (Webseiten-Rolle + eingetragener CryptPad-Schlüssel), stündlich vom Agent
                                            abgeglichen; Regeln der Besitzerin in der CryptPad-Verwaltung gehen immer vor
       theme an|aus|status                  GhostNode-Look in CryptPad (Farben dunkel + hell, Zeichen, Favicon, Startseitentexte; Standard an)
  medien-ablage [status]   🖼 Medien „In meinen Speicher“ (Minuten-Timer); Zugang zur Storage Box: Webseite → Medien → Einstellungen
  medien-box [status]      🖼 Medien-Galerie aus der Storage Box (nur lesen); Zugang: Webseite → Medien → Einstellungen
  medien-telegram [install|login|kanaele|an|aus|status|abmelden|remove]   GhostMedia: ausgewählte Telegram-Kanäle des eigenen
                                            Kontos, nur lesen (optional; login fragt alles verdeckt am Terminal ab)
  video-dl [status]        ⬇ Video-Downloader in GhostMedia (Minuten-Timer, yt-dlp); Freigaben: Zentrale → Benutzer → Einzelne Rechte
  admindl [status|schluessel [entfernen]|holen|check|remove]   ⬇ Geschützte Downloads im Marktplatz aus dem privaten Werkzeug-Repo (GitHub-Schlüssel, Abruf)
  nextcloud [status|install [--domain=cloud.D]|update|remove [--daten-loeschen]|logs|occ BEFEHL …]   ☁️ Nextcloud auf cloud.<domain> – optional
                    (Docker Compose, offizielles Abbild fest per Tag + Digest, eigene Datenbank in der MariaDB, Daten lokal in /var/lib/ghostnode-nextcloud;
                    update = Backup → Wartung → Sicherungspunkt → neue Version → Prüfung, sonst Rücknahme; nie mehr als eine Hauptversion)
       sso [an|aus|status]                  Anmeldung nur über GhostID (automatisch, Standard: an; Recht cloud.access) – Notzugang /login?direct=1
       speicher [status|an --host=H --user=U [--port=23]|aus]   Storage Box als „Externer Speicher“ (SFTP) – nur mit EIGENEM Sub-Account,
                                            nie dem Backup- oder Zusatzspeicher-Zugang; Inhalte nicht im täglichen Backup
       hauptspeicher [status|storagebox --host=H --user=U [--smb=3.1.1|3.0] [--budget=10T] [--stdin]|budget 10T|ganz|grenze an|aus|lokal|alte-kopie-loeschen]
                                            Datenordner auf eine Storage Box (SMB verschlüsselt, EIGENER Sub-Account) umziehen bzw. zurück;
                                            Backup + Wartung + Prüflauf, ohne eingehängte Box startet Nextcloud nie; Dateien dann nur per Box-Snapshots;
                                            Füllstand Box + GhostCloud-Budget + Summe der Quotas (Warnung ab 80 %, rot ab 90 %)
       sync [jetzt|alle|status]             Zugang abgleichen (sonst alle 10 min): ohne Recht cloud.access → Konto deaktiviert + App-Passwörter weg,
                                            mit Recht wieder aktiv; „alle“ hebt die Grenze von 25 Sperren je Lauf auf
       push [an|aus|status]                 Push an Handy-Apps (Push-Proxy → Apple/Google, US-Anbieter) – Standard: aus
       aufbewahrung [status|einrichten|aus] [--ja]   🧹 Löschfristen: Papierkorb 30–60 Tage, Dateiversionen 180 Tage. Neuinstallation: an;
                                            Bestand nie von selbst – status zeigt Anzahl/Größe dessen, was wegfiele, einrichten fragt nach
       werkzeug [liste|NAME [WERT …]]       feste occ-Aufgaben wie in der Zentrale (Server → ☁️ Nextcloud → Werkzeuge): lesen, Wartung,
                                            Benutzer – Werte streng geprüft, nie Passwörter, nie Gruppe admin; lange Läufe im Hintergrund
       office [an [--domain=office.D]|aus|ersatz|auto an|aus|status]   GhostDocs: eigener Collabora-Server (CODE) auf office.<domain> (nie auf einer
                                            Adresse, unter der GhostPad je lief) + App richdocuments, fest per
                                            Tag/Digest bzw. SHA-256 – braucht den DNS-Eintrag der Adresse; „ersatz“ = eingebaute CODE (bleibt installiert);
                                            Automatik (Standard an): 2× ungesund → Ersatz, 2× gesund → zurück (Mindestabstand 30 min) · Office selbst: Standard aus
  pixelfed [status|install|update [--domain=pixel.D] [--bild-mb=15] [--video-mb=50] [--foederation=an|aus] [--registrierung=aus|pruefung|offen]|css [zeigen|datei PFAD|entfernen]|passwort NAME|backup|remove [--daten-loeschen]|logs]
                    📸 Pixelfed (Bilder) auf pixel.<domain> – optional: fester Tag + Commit, eigener PHP-FPM-Pool + Benutzer, eigene Datenbank,
                    eigener Valkey (nur Socket), Horizon; Anmeldung nur „Mit GhostNode“ (Recht pixelfed.access), jugendfrei; eigene Registrierung Standard aus,
                    empfohlen „pruefung“ (Antrag, die Moderation prüft; braucht Mailversand über Mailcow oder Postfach); passwort NAME = lokales Passwort setzen;;
                    Föderation Standard aus; Not-Aus → nginx 503 + Pool aus; update = Backup → Sicherungspunkt → neuer Stand, sonst Rücknahme (nie durch „ghostnode update“)
       einstellen [--registrierung=…] [--foederation=an|aus] [--bild-mb=…] [--video-mb=…] [--bio=1…2000] [--name=1…100] [--bildtext=1…5000] [--album=1…20] [--import=an|aus]
                                            🧩 Einstellungen ohne Stand-Wechsel (bleiben bei update) · zahlen · benutzer suche|antraege|rolle NAME admin|keine|
                                            sperren|entsperren|bestaetigen|freigeben NAME · domain liste|sperren D|freigeben D · pflege cache|medien
  matrix [status|install|update [--domain=matrix.D] [--web=chat.D] [--foederation=an|aus] [--erlaubt=a.org,b.org] [--upload-mb=50] [--verschluesselung=alle|privat] [--verzeichnis=alle|admins|aus]|sync|backup|remove [--daten-loeschen]|logs]
                    💬 GhostChat (Matrix) – optional: Synapse (offizielles Abbild, Tag + Digest) + PostgreSQL in Docker, Element Web (SHA-256) auf chat.<domain>,
                    Homeserver matrix.<domain>, Konten @name:<domain> (.well-known über die Webseite); Anmeldung nur „Mit GhostNode“ (Recht chat.access),
                    Passwörter/Registrierung aus, Abgleich alle 5 min (ohne Recht/gebannt → gesperrt, RootAdmin mit 18+/2FA → Admin); Föderation Standard aus
                    (an = über 443, optional nur erlaubte Domains); Not-Aus → nginx 503; update = Backup → neuer fester Stand (nie durch „ghostnode update“)
                    --verschluesselung: privat (Standard) = private Räume/Direktnachrichten Ende-zu-Ende, alle = JEDER neue Raum (bleibt gespeichert;
                    Brücken dann nur in bewusst unverschlüsselt angelegten Räumen; bestehende Räume bleiben; abschalten geht in einem Raum nie)
                    --verzeichnis: alle (Standard) = Konten dieses Servers dürfen Räume im Raumverzeichnis veröffentlichen, admins = nur GhostNode-Admins
                    + Systembenutzer, aus = niemand (Synapse nimmt Server-Admins nicht aus); 🔞-Räume nie im Verzeichnis (bleibt gespeichert)
       strip [status|sync|einrichten|raum NAME]   🔞 GhostStrip Chat (***) – einrichten = Space + erster Raum, raum = weiterer Raum; Abgleich jede Minute; Details: CHANGELOG-NSFW.md
       anrufe [status|an|aus]   📞 Anrufe 1:1 (Sprache/Video) nur über den eigenen TURN-Server (coturn, Teil „turn“) – ohne ihn bleiben sie aus;
                                nie Jitsi/Element Call/fremder STUN; Medien nur über das Relais (keine IP an die Gegenseite); Gruppenanrufe: noch nicht
  matrix aufbewahrung [status|ips TAGE|fremdmedien TAGE|aus|medien TAGE|aus|nachrichten TAGE|aus] [--ja]
                    🧹 Löschfristen: IP-Adressen (Standard 7 Tage) und Kopien von Medien fremder Server (90 Tage). Eigene Medien und Nachrichten bleiben;
                    „medien“/„nachrichten“ (7–3650 Tage) nur ausdrücklich (LOESCHEN bzw. --ja) – dann ENDGÜLTIG gelöscht, auch Vorhandenes
  matrix raum liste|neu NAME [--thema=TEXT] [--oeffentlich] [--einladen=@NAME:SERVER]|archiv '!RAUM-ID'
                    GhostChat-Konsolenräume ohne 18+-Hinweise, privat als Standard. --oeffentlich erlaubt den Beitritt und veröffentlicht im Verzeichnis.
                    --einladen lädt eine Person ein und macht sie zur Raum-Admin (sonst ist ein privater Raum leer).
                    archiv entfernt den Verzeichniseintrag und sperrt den Raum auf Synapse. Der Verlauf bleibt erhalten.
  matrix standard [status|einrichten [--name=TEXT]|raum-dazu '!RAUM-ID'|raum-weg '!RAUM-ID'|aus]
                    🏠 Standard-Space „GhostNode“, dem alle Konten automatisch beitreten (Synapse auto_join_rooms; Bestandskonten einmalig geholt,
                    gedrosselt; Brücken-/Bot-Konten nie). raum-dazu/-weg: nur Konsolenräume (matrix raum liste), nie 18+. aus: Beitritt aus, Space bleibt.
  matrix erweiterungen ghostextensions|scalar|aus|status [--ja]
                    🧩 Integrations-Manager: Standard GhostExtensions (eigener Dienst auf der Hauptdomain, ghostext.php – keine Daten an Dritte,
                    nichts in 🔞-Räumen); scalar = „Scalar“ von Element (externer Dienst: New Vector Ltd./UK, Hosting AWS → CLOUD Act) nur mit
                    Bestätigung (EXTERN) oder --ja, Not-Aus schaltet Scalar ab; aus = keine Widgets. Alter Name: integrationen an|aus
  matrix ank [status|lauf|liste]
                    📣 Ankündigungen der Webseite (Releases, Events, Poster, Status) in einen GhostChat-Raum – Timer jede Minute, nie 🔞, Not-Aus stoppt
  matrix bruecke [status|pruefen !RAUM|discord|telegram an|aus|zugang|abmelden|verbinden !RAUM KANAL-ID|trennen !RAUM|logs]
                    🔗 GhostChat ↔ Discord/Telegram (mautrix, offizielle Abbilder mit Tag + Digest): nur Relay-Bot (zugang = Bot-Token verdeckt,
                    nie persönliche Konten), nur ausdrücklich verbundene, unverschlüsselte Räume – nie 🔞 (Prüfung beim Verbinden + jede Minute,
                    Verstoß → sofort getrennt); Hinweis im Raum (externer Anbieter, Discord: USA/CLOUD Act); Not-Aus → Brücken angehalten
       admin [status|an|aus]   🛠 GhostChat-Admin: Synapse Admin (fester Release, SHA-256) auf chat.<domain>/admin/ – Standard aus; nur RootAdmins + Besitzerin
                    mit frischer Bestätigung (Passwort + 2FA/Passkey), Tor per nginx auth_request, Admin-Schnittstelle nur gefiltert (🔞-Räume nie), Audit
  darkroom [status|install|update [--domain=darkroom.D] [--bild-mb=15] [--video-mb=50] [--registrierung=aus|pruefung|offen] [--sperre=hart|weich]|sperre [hart|weich]|strip [status|export]|passwort NAME|backup|remove [--daten-loeschen]|logs]
                    🔞 Darkroom: zweite Pixelfed-Instanz (gleicher fester Stand) auf darkroom.<domain> – jede Anfrage erst durchs Tor der Webseite
                    (nginx auth_request: angemeldet + Verified 18+ + Zwei-Faktor + kein Not-Aus; Sperre hart (Standard) zusätzlich Recht darkroom.access,
                    weich ohne das Recht); Föderation immer aus; Registrierung Standard aus, „pruefung“ = Antrag hinter dem Tor, „offen“ nur bei Sperre
                    weich (sonst wirkt sie als „pruefung“), Mail nur dafür;
                    noindex; Not-Aus → Tor sofort zu + Wartung; Backup nur verschlüsselt; braucht die Webseite auf diesem Server
       einstellen (wie pixelfed, ohne --foederation) · zahlen · benutzer … (Admin nur für verknüpfte Konten, die gerade durchs Tor dürfen) · pflege cache|medien
  postfach [status|test [ID]|an|aus]              📬 internes Postfach: Postfix nur lokal, Mails der Dienste an u<ID>@post.<domain> → Webseite
  mail [status|an|aus|init|dns|check|test-ausgang]  📧 öffentlicher Mailserver: <name>@<domain>, Port 25, rspamd (Spam + DKIM gn2026)
       relay an|aus|auto · virenscan an|aus · sperrlisten an|aus   Versand über das SMTP-Konto · ClamAV · Spamhaus (Bedingungen prüfen)
       programme [status|an|aus]            📱 Mail-Programme: IMAP 993, POP3 995, SMTP 587/465 auf mail.<domain> (Dovecot) – Anmeldung
                                            mit App-Passwörtern aus dem Postfach der Webseite, nie mit dem Webseiten-Passwort
       webmail [status|an|aus|update]       🌐 Webmailer Roundcube unter https://mail.<domain>/ – Anmeldung über „Mit GhostID anmelden“
  mailcow [status|install|update|sync|import|umschalten|zurueck|logs|remove]
                    ✉️ Mailcow statt eigenem Mail-Stack, in Stufen: install = läuft parallel (nur 127.0.0.1), sync = Postfächer aus den
                    Webseiten-Konten, import = alte Mails übernehmen, umschalten = Mailcow bekommt 25/465/587/993/995/4190 (braucht ein
                    frisches „ghostnode backup“), zurueck = alter Stack wieder aktiv. Nie wird etwas gelöscht. RAM ≥ 6 GB.
  mailcow domain [list|add DOMAIN|seite DOMAIN an|aus|status|fueralle DOMAIN an|aus]
                    seite = ✉️ Startseite https://DOMAIN/ für eine zweite Mail-Domain (Webmail, Konto/Postfach anlegen; eigenes Zertifikat,
                    sonst 404; MX/SPF/DKIM und Mailcow bleiben unberührt) · fueralle = jedes Konto hat dort zusätzlich name@DOMAIN
  loona domain <domain> an|aus|status
                    persönliche Seite zusätzlich unter einer eigenen Domain (nur Lesen, eigenes Zertifikat, sonst 404, kein Zugriffsprotokoll);
                    die Domain muss eine eigene sein (nicht Webseite, Unterdomain oder Mailserver); „ghostnode update“ pflegt sie weiter
  instagram [status|schluessel|update|zugang|bluesky|aus]  📸 optionale Instagram-Brücke (privates Repo): Deploy-Key (nur Lesen), holen/einspielen
                    nach ext/instagram (signierte Versionen wie die Webseite), Zugang eintragen; aus = nur aus der Webseite nehmen
                    „bluesky [einrichten|pruefen|entfernen]“ – Bluesky-Zugang (US-Anbieter): Handle + App-Passwort (unsichtbar), Dienst
  socialapi [status|install|update|restart|zugang|remove|reddit <subreddit> [neu|hot|top] [--nsfw]|<quelle> an|aus|besitzerin|alle|status]  🌐 GhostSocial API: ein Dienst mit Zwischenspeicher vor Reddit, Bluesky, Mastodon, YouTube, X, RedGIFs
                    (nur 127.0.0.1:18094, Schlüssel je Aufrufer; Grauzonen-Wege nur für die Besitzerin) – docs/social-api.md
                    „reddit <subreddit> [neu|hot|top] [--nsfw]“ zeigt die ersten 10 Beiträge (Titel, Autorin, Punkte, Link); --nsfw nur mit Absicht
                    Quellen (an = Vorgabe; besitzerin = nur du; alle = jedes Konto mit 18+-Freigabe der Webseite):
$(sa_sources_help)
                    „redgifs suche <text> [--sort=trending|top|top7|top28|latest] [--seite=N] | creator <name> | tags | gif <id|adresse>“ (🔞, kompakte Liste)
                    „fxtwitter konto <name> [--nsfw] | post <id|adresse> [--nsfw]“
                    „pixiv zugang [--stdin] | pixiv zugang loeschen“ – dein Pixiv-Login (Cookie PHPSESSID, unsichtbar; Zweitkonto mit R-18 empfohlen;
                    Grauzone: Pixiv verbietet automatisches Abrufen und kann das Konto sperren) – danach „pixiv besitzerin“
                    „nitter instanzen a.example,b.example | instanzen loeschen | status“ – X über Nitter-RSS fremder Instanzen (Grauzone, nur du,
                    unzuverlässig; Instanzen wechseln) – danach „nitter besitzerin“; eigene Instanz: „ghostnode nitter install“
  webcache [...]    🗂️ Alias von „socialapi“: Webcache für Reddit (/v1/reddit/single|bulk|autocomplete) – z. B. „ghostnode webcache redditapis an“
  nitter [status|install|update|konto [liste|entfernen NR]|entfernen]   🐦 eigene Nitter-Instanz NUR für dich (Grauzone): nur 127.0.0.1:18100,
                    Docker (feste Abbilder), X-ZWEITKONTO über unsichtbare Eingabe (Cookies auth_token + ct0, nie das Hauptkonto) – die GhostSocial API
                    fragt sie vor fremden Instanzen
  tempo [status|check|an [punkt…]|aus [punkt…]|reset]   ⚡ Speedboost: 1 opcache · 2 bbr (TCP BBR+fq) · 3 brotli (nginx) · 4 mastodon (Puma/Sidekiq-Größen) · 5 zram · 6 slowlog (PHP ab 2 s,
                    MariaDB ab 1 s). „check“ misst nur (OPcache-Treffer, max_children, DB-Puffer, Swap, I/O, BBR, Brotli/HTTP2) und nennt „Das bremst bei dir“;
                    „an“/„aus“ schalten Punkte (ohne Angabe alle 6), Einstellungen /etc/ghostnode/tempo.conf, „ghostnode update“ wendet an Punkte erneut an
  mcp [status|install|update|token neu NAME [--nur-lesen]|token liste|token sperren ID|deploykey|remove]  🧠 MCP-Server für den Obsidian-Vault:
                    https://mcp.<domain>/mcp für KI-Clients (Token je Client, nur RootAdmins stellen aus), Vault als Git-Klon (Deploy-Key mit Schreibrecht)
  links [status|einrichten|update|entfernen]  🔗 GhostLinks: eigene Kurz-Domain (--domain=NAME) – nginx liefert dort nur die Kurzlinks;
                    „links name liste|setzen NAME --ziel=URL [--did=DID]|entfernen NAME“: NAME.<Kurz-Domain> leitet weiter und dient als Handle
  gchat [status|einrichten|update|entfernen]  💬 Browser-Chat auf eigener Adresse (dm.<domain>, --host=NAME): nginx liefert dort nur die Chat-Dateien
                    (sonst 404, kein Zugriffsprotokoll); ohne DNS-Eintrag nur ein Hinweis; Schalter getrennt in der Zentrale (Server, Standard aus)
  sky [status|install|update|check|an|aus|konto …|remove]  🌤 GhostSky: eigener Bluesky-Server (PDS, festes Abbild mit Digest) nur auf
                    127.0.0.1:18180, nginx https://sky.<domain>; Konten nur hier: „sky konto anlegen|liste|passwort|abmelden|sperren|entsperren|loeschen NAME“
                    und „sky konto name NAME NEUER-HANDLE“ (Handle ändern, mit Nachweis);
                    (NAME.sky.<domain>, DNS: sky und *.sky; eigene Projekt-Namen mit --reserviert); --relay=URL|aus, --appview=URL --appview-did=DID;
                    „remove“ behält die Daten (außer --daten-loeschen); nicht startende Version: „update --erneut“
  labels [status|install --domain=labels.NAME|einrichten|check|werte|an|aus|schluessel-wechsel|remove]  🏷 GhostLabels: eigener
                    Bluesky-Labeler für freiwillige Abzeichen (Konto auf GhostSky), nur 127.0.0.1:18200, nginx https://labels.NAME mit
                    den Lese-Wegen; „werte“ veröffentlicht neue Abzeichen (auch selbsttätig), „remove --eintrag“ nimmt den Eintrag
                    aus dem Namensverzeichnis, „--daten-loeschen“ auch Protokoll und Schlüssel
  push [status|install|update [--neu]|check|test|remove [--ja]]  🔔 GhostPush: eigener Meldedienst (ntfy, fest geprüfte Version) nur auf 127.0.0.1:18140,
                    nginx https://push.<domain> (--host=NAME), Warnungen an die Besitzerin/RootAdmins aufs Handy; Geräte: Mein Bereich → GhostPush
  code [status|install|check|update|admin [neu]|logs|remove [--daten-loeschen]]  🗃️ GhostCode: eigener Git-Dienst (Forgejo 15 LTS,
                    fest geprüfte Version) nur auf 127.0.0.1:18150, nginx https://code.<domain> (--domain=NAME), Registrierung aus,
                    Gäste lesen öffentliche Repos; „admin“ zeigt den Notfall-Zugang einmalig im Terminal; braucht 15 GB frei
  code mirror add|sync|status|remove [NAME]  🗃️ Pull-Spiegel der öffentlichen Repos von github.com/ghostnode-labs
  ghostlive [status|install|check|update|logs|remove [--daten-loeschen]]  🔴 GhostLive: eigener Livestream (Owncast, fest geprüfte
                    Version) nur auf 127.0.0.1:18160, nginx https://live.<domain> (--host=NAME) liefert nur HLS + Vorschaubild, RTMPS auf
                    Port 1936; Chat, Föderation, Verzeichnis, Aufzeichnung aus; braucht 2 GB frei; bei 80 Zuschauenden bis 660 Mbit/s Upload
  ghostlive senden [an [2|4|8|12|unbegrenzt] [obs|obs-klein|leistung|ausgeglichen|qualitaet]|aus]
                    🔴 Sendefenster (Vorgabe 2 h, „obs“ = unverändert durchreichen): Einmal-Schlüssel nur im Terminal; ohne Fenster
                    ist kein Video abrufbar, ohne Sender schließt es nach 60 min, „unbegrenzt“ spätestens nach 7 Tagen
  ghostlive schluessel [status|neu|loeschen]  🔴 fester Stream-Schlüssel (nur root/Besitzerin), wirkt nur bei offenem Fenster
  ghostlive stop|start  🔴 Not-Stopp: Schlüssel weg, Sender getrennt, Dienst aus (bleibt aus, auch nach Neustart/Update) bzw. wieder an
  search [status|install|check|update|logs|remove [--ja]]  🔍 GhostSearch: eigene Suche (SearXNG, fester Commit) nur auf 127.0.0.1:18190,
                    https://search.<domain> (--host=NAME) hinter dem Tor der Webseite – nur Besitzerin bzw. Einzelfreigabe, keine Protokolle
  translate [status|install|update|check|test|logs|remove [--ja]]  🌍 GhostTranslate: eigener Übersetzer (LibreTranslate, feste Pakete und
                    Modelle mit SHA-256) nur auf 127.0.0.1:18170, Start bei Bedarf (--dauerhaft), keine Domain, Texte in keinem Protokoll
  translate sprachen [liste|add XX…|entfernen XX…]  🌍 Sprachen (Standard de, en, fr) – zeigt vorher Platz und Arbeitsspeicher
  translate deepl [entfernen]  🌍 eigenen DeepL-Schlüssel für GhostTranslate unsichtbar im Terminal hinterlegen oder löschen
  tts [status|install|update|check|test|logs|remove [--ja]]  🔊 GhostTTS: eigener Sprach-Dienst (piper-tts) nur auf 127.0.0.1:18172 für den
                    Vorlese-Übersetzer des GhostBot (/ttts), Start bei Bedarf (--dauerhaft), keine Domain, Texte in keinem Protokoll
  tts stimmen [liste|add XX…|entfernen XX…]  🔊 Stimmen (Standard de, en, fr)
  voice web [status|install|update|remove]  🎙 Sprachraum im Browser (GhostVoice Web, Test): Brücke ghostnode-voiceweb nur 127.0.0.1:18105,
                    wss://voiceweb.<domain>/ws über nginx, je Browser eine Mumble-Verbindung mit Einmal-Token der Webseite (kein Passwort im Browser);
                    --host=NAME (Standard voiceweb.<domain>) · --mumble=HOST:PORT (Sprachserver später auf einem zweiten Host) · --mumble-name=NAME
  dns [status|install|zone liste|domain add D|domain remove D|eintrag …|import D|uebernehmen D|dnssec an|aus|status D|sekundaer …|pruefen D|remove]
                    🌐 eigene Nameserver mit Knot DNS: ns1 = dieser Server (primär), ns2 = zweiter Server (sekundär, TSIG) und/oder externe
                    Sekundär-Nameserver des Hosters („sekundaer extern add NAME --ip=…“, AXFR/IXFR + NOTIFY); Einträge geprüft,
                    Serial automatisch, DNSSEC optional; „pruefen“ zeigt die Schritte beim Registrar (dort ändert GhostNode nie etwas) – ghostnode dns hilfe
  zweitdomain [status|an DOMAIN|aus]  🌐 dauerhafte Zweit-Domain (z. B. ghostnode-labs.de): die Webseite zusätzlich unter https://DOMAIN (www → DOMAIN, KEINE Umleitung
                    auf die Hauptdomain), eigenes Let's-Encrypt-Zertifikat, Apache-ServerAlias; greift erst, wenn DOMAIN + www.DOMAIN per DNS auf diesen
                    Server zeigen (sonst „vorgemerkt“, nichts eingerichtet; „update“ holt es nach; fällt der DNS später weg: Warnung, nach 3 Tagen zurück auf „vorgemerkt“); „status“ zeigt DNS, Zertifikat, nginx, Selbsttest und die Mail-DNS-Einträge
  waechter [status|einrichten --ziel=DOMAIN [--ip=IPv4]|pruefen|test|check liste|add NAME TYP ZIEL|entfernen NAME|kanal discord|ntfy|an|aus|entfernen]
                    🛰 externer Wächter auf einem ZWEITEN Server (z. B. ns2): prüft Webseite, Status-Seite, Nameserver, Mail und HypeRate jede
                    Minute von außen, meldet Ausfälle (nach 2 Fehlschlägen, Erinnerung stündlich, Rückkehr mit Dauer) über Discord-Webhook
                    und/oder ntfy – Zugänge nur unsichtbar eingegeben (/etc/ghostnode/waechter.env, 0600) – ghostnode waechter hilfe
  motd [status|an|aus|vorschau|farbe an|aus]  🪧 GhostNode-Anmeldebild bei SSH statt Ubuntu-Werbung (Dienste, Warnungen, Backup, Schnellbefehle – nur lesen, kein Netz);
                    „aus“ stellt Ubuntus Bild genau wieder her; install/update schalten es ein, außer es wurde mit „aus“ abgewählt
  videocheck [status|test|an|aus]  🎥 Video-Hilfe der 18+-Prüfung per Ausweis: wertet Einzelbilder LOKAL aus („Aufgabe erfüllt“ als Hinweis,
                    Gesichtsabgleich, Alter aus dem Geburtsdatum) – gehärteter Dienst ohne Netz; nur eine Hilfe, Verified 18+ vergibt die Besitzerin
  loginip [status|an IP [--vorbereiten]|aus]  🔐 eigene Login-IP nur für die GhostID-Anmeldung (VRC-Nexus-Anmeldefenster bei DNS-Ausfall):
                    nginx reicht dort nur die Anmelde-Pfade der Hauptdomain durch, ufw + Docker sperren alles außer 80/443 (auch SSH – SSH über
                    die Haupt-IP); Vorgabe aus, „aus“ entfernt alles; --vorbereiten = nur Firewall, bevor die IP per netplan auf die Schnittstelle
                    kommt; nie die Haupt-IP (wird sie es später, entfernt update alle Regeln und warnt)
  lockdown [status|an [--port=N] [--ja]|aus [--ja]|bestaetigen]  🚨 bei Angriff/DDoS: SSH zusätzlich auf neuem Port (zufällig 20000–60999), Firewall
                    lässt nur SSH, GhostVPN (WireGuard) und 80/443 → statische 503-Seite für jeden Host durch (Webseite zusätzlich im Wartungsmodus);
                    alles andere eingehend zu, ausgehend frei. Totmann: in einer ZWEITEN Sitzung über den neuen Port „bestaetigen“, sonst nach
                    10 min automatisch aus; erst dann ist der alte Port zu. „aus“ stellt alles exakt wieder her; „update“ hebt nie auf
  vpn [status|install [--port=N] [--dns=IP] [--endpoint=NAME]|peer add NAME --konto=BENUTZER --profil=split|voll|peer list|peer remove NAME|
       peer qr NAME|sync|remove --ja|wand aus [--stunden=N]|wand an|notfallcode|schutz [status|aus|hinweis|pflicht]]
                    🛡 GhostVPN: WireGuard (Debian/Ubuntu-Paket) auf gn0, 10.77.0.0/24 + fd47:6e76:706e::/64, UDP 51820 (ufw); je Gerät ein Peer, gebunden
                    an ein Konto (Besitzerin, RootAdmin, SuperAdmin mit 2FA); split = nur GhostNode, voll = gesamter Verkehr (NAT); QR/Konfiguration nur
                    im Terminal; Entzug in der Zentrale wirkt sofort. Wand „Pflicht“: RootAdmin/SuperAdmin nur über das eigene Gerät (Besitzerin nie
                    ausgesperrt, GhostServers unberührt). wand/notfallcode/schutz: root genügt (Audit + Mail an die Besitzerin)
  desktop [status|install [kde|xfce] [--sudo]|an|aus|entfernen [--ja] [--mit-home]|passwort [--stdin]]
                    🖥 GhostDesktop: grafische Oberfläche (XFCE, Vorgabe, ≈ 400 MB RAM; oder KDE Plasma, ≈ 1–1,5 GB) per Remotedesktop (xrdp) auf dem
                    Server – NUR über GhostVPN (RDP lauscht auf 10.77.0.1:3389, ufw nur aus 10.77.0.0/24; ohne „vpn install“ verweigert). Benutzer
                    gn-desktop (root gesperrt, sudo nur mit --sudo), Kennwort nur mit „passwort“ (verdeckt), TLS, Leerlauf 30 min, getrennte Sitzung
                    2 h, fail2ban-Jail. Im Lockdown aus (danach nur zurück, wenn er an war). „aus“ stoppt (Pakete bleiben), „entfernen“ löscht
                    Pakete/Einstellungen (Home bleibt, außer --mit-home). Windows: Remotedesktop → 10.77.0.1 → gn-desktop, siehe server/ROOTSERVER.md
  fdroid [status|init|update|aus]  📦 eigene F-Droid-Paketquelle https://<domain>/fdroid/repo: init = Signier-Schlüssel (nur root) +
                    Fingerabdruck, update = Android-APKs der Releases prüfen (Größe, SHA-256, Prüfliste bzw. .sig) und signiert veröffentlichen (täglich)
  gamehub [status|import [--limit=N] [--force]|news|an|aus]  🎮 Game Hub: Spiele-Datenbank aus Wikidata (CC0), News-Feeds, Gratis-Spiele (nur der Server ruft ab, nie die
                    Besucher): import = Spieldaten abgleichen (beim ersten Mal ≈ 20 Minuten, danach nur Neues; --limit=N Probelauf, --force alles neu), news = Feeds jetzt abrufen;
                    Zeitplan (stündlich News, wöchentlich Import) richten install/update ein – „aus“ entfernt ihn dauerhaft
  movie [status|zugang [--stdin]|zugang entfernen|test|aufraeumen|an|aus]  🎬 GhostMovie (Filme, Serien, Anime; Daten von TMDB, nur der Server ruft ab, nie die Besucher):
                    zugang = TMDB-Schlüssel (API Read Access Token) unsichtbar eintragen (/etc/ghostnode/tmdb.env, 0640 root:Web-Benutzer, nie auf dem Bildschirm), test = Schlüssel prüfen,
                    aufraeumen = Zwischenspeicher bereinigen (höchstens 150 Tage), Zeitplan richten install/update ein – „aus“ entfernt ihn dauerhaft

  logs [DIENST] [--zeilen=N]   📜 letzte Zeilen eines von ghostnode verwalteten Dienstes (journalctl, Geheimnisse geschwärzt)
  ui-status | ui-katalog   🪟 für die Windows-App „GhostNode Admin“: Zustand bzw. Befehlskatalog als JSON (nur lesen)

${b}Notfall & Umzug${z}
  login liste | entsperren | passwort BENUTZER | 2fa-aus BENUTZER | wiederherstellen BENUTZER | aktivieren BENUTZER
  usedb             Webseite auf die MariaDB umschalten
  olddb [--force|--neu]   alte MySQL (z. B. Plesk) übernehmen
  migrate --db=… --files=… | --from=HOST --src-db=NAME --src-user=BENUTZER

${b}Einrichtung${z}
  install           alles einrichten (fragt nach Domain, E-Mail und Schlüsseln)
  install --rolle=panel   zusätzlich das GhostServers (Pelican) einrichten
  install --rolle=social  zusätzlich Mastodon (social.<domain>) einrichten
  install --rolle=wings --fqdn=node2.<domain> [--panel=https://panel.<domain>] [--ports=25565-25600,27015-27030] [--email=ADRESSE]
                    ganzer Server nur als Gameserver-Knoten (Docker + Wings, ohne Webseite/Datenbank/Mail) – siehe server/ROOTSERVER.md
  cli               den Befehl „ghostnode“ (und Tab-Vervollständigung) neu anlegen
  help              diese Hilfe

${b}Optionen${z}
  --yes / -y        nicht nachfragen          --no-tls     ohne Zertifikate
  --only=teil,…     nur diese Teile           --skip=teil,…  diese Teile auslassen
  --warten=SEK      läuft schon ein anderer verändernder ghostnode-Lauf: so lange warten (Standard 600, 0 = sofort; danach Code 75)
  ${d}Teile: web db tls hr bot music turn ftp mail voice cron fw${z}

${b}Beispiele${z}
  ghostnode update            ghostnode bot            ghostnode check
  ghostnode update webseite   ghostnode update dienste ghostnode update server
  ghostnode update --skip=bot ghostnode login liste    ghostnode bericht
EOF
}
install_cli() {   # /usr/local/bin/ghostnode → dieses Script (bleibt nach Updates gültig, weil es auf den Git-Checkout zeigt)
    local self; self=$(readlink -f "$0")
    ln -sfn "$self" /usr/local/bin/ghostnode
    if [ -d /etc/bash_completion.d ]; then
        cat > /etc/bash_completion.d/ghostnode <<'EOF'
# erzeugt von ghostnode-root.sh
_ghostnode() {
    local cur=${COMP_WORDS[COMP_CWORD]} prev=${COMP_WORDS[1]:-}
    if [ "$COMP_CWORD" -eq 1 ]; then
        COMPREPLY=($(compgen -W "gchat update versionen nitter bot ghostlive translate matrix push sky code links tempo tts search check bann konto-dienste bericht labels loona crons waechter backup cloud mailcow secrets bungie speicher socialapi webcache mcp certs freigabe scriptload scripts script docs medien-ablage medien-box medien-telegram video-dl admindl nextcloud movie darkroom pixelfed gamehub logs ui-status ui-katalog musik-login motd videocheck sshkey voice loginip vpn zweitdomain lockdown desktop wings agent-2fa rootadmin superuser superadmin avatare firewall pma pelican mastodon login dns usedb olddb migrate mail postfach instagram fdroid sylvan zugang install cli help admin-geraet" -- "$cur"))
    elif [ "$prev" = mailcow ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update sync import umschalten domain theme zurueck logs remove" -- "$cur"))
    elif [ "$prev" = mailcow ] && [ "${COMP_WORDS[2]:-}" = domain ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "list add seite fueralle" -- "$cur"))
    elif [ "$prev" = mailcow ] && [ "${COMP_WORDS[2]:-}" = domain ] && { [ "${COMP_WORDS[3]:-}" = seite ] || [ "${COMP_WORDS[3]:-}" = fueralle ]; } && [ "$COMP_CWORD" -eq 5 ]; then
        COMPREPLY=($(compgen -W "an aus status" -- "$cur"))
    elif [ "$prev" = loona ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "domain" -- "$cur"))
    elif [ "$prev" = loona ] && [ "${COMP_WORDS[2]:-}" = domain ] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "an aus status" -- "$cur"))
    elif [ "$prev" = zweitdomain ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = dns ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install zone domain eintrag import uebernehmen dnssec sekundaer pruefen remove hilfe" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = dns ] && [ "$COMP_CWORD" -eq 3 ]; then
        case "$prev" in
            zone|domain) COMPREPLY=($(compgen -W "liste add remove" -- "$cur")) ;;
            eintrag) COMPREPLY=($(compgen -W "liste add del aendern" -- "$cur")) ;;
            dnssec) COMPREPLY=($(compgen -W "an aus status" -- "$cur")) ;;
            sekundaer) COMPREPLY=($(compgen -W "vorbereiten kopplung verbinden einrichten zonen-sync extern" -- "$cur")) ;;
        esac
    elif [ "${COMP_WORDS[1]:-}" = dns ] && [ "${COMP_WORDS[2]:-}" = sekundaer ] && [ "$prev" = extern ] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "add entfernen liste" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = dns ] && [ "${COMP_WORDS[3]:-}" = extern ] && [ "${COMP_WORDS[4]:-}" = add ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--ip= --transfer-ip= --tsig --ohne-tsig" -- "$cur"))
    elif [ "$prev" = motd ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status an aus vorschau farbe" -- "$cur"))
    elif [ "$prev" = videocheck ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status test an aus" -- "$cur"))
    elif [ "$prev" = waechter ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status einrichten pruefen test check kanal an aus entfernen hilfe" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [ "$COMP_CWORD" -eq 3 ]; then
        case "$prev" in check) COMPREPLY=($(compgen -W "liste add entfernen" -- "$cur")) ;; kanal) COMPREPLY=($(compgen -W "discord ntfy entfernen" -- "$cur")) ;;
                        einrichten) COMPREPLY=($(compgen -W "--ziel= --ip= --standard" -- "$cur")) ;; pruefen) COMPREPLY=($(compgen -W "--leise" -- "$cur")) ;; esac
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [ "${COMP_WORDS[2]:-}" = check ] && [ "${COMP_WORDS[3]:-}" = add ] && [ "$COMP_CWORD" -eq 5 ]; then
        COMPREPLY=($(compgen -W "https antwort status tcp smtp tls dns" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [ "${COMP_WORDS[2]:-}" = kanal ] && [ "$prev" = entfernen ]; then
        COMPREPLY=($(compgen -W "discord ntfy" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--ziel= --ip= --standard --leise --ja" -- "$cur"))
    elif [ "$prev" = tempo ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status check an aus reset" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = tempo ] && [ "$COMP_CWORD" -eq 3 ] && { [ "${COMP_WORDS[2]:-}" = an ] || [ "${COMP_WORDS[2]:-}" = aus ]; }; then
        COMPREPLY=($(compgen -W "opcache bbr brotli mastodon zram slowlog" -- "$cur"))
    elif [ "$prev" = nitter ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update konto entfernen" -- "$cur"))
    elif [ "$prev" = nitter ] && [ "${COMP_WORDS[2]:-}" = konto ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste entfernen" -- "$cur"))
    elif [ "$prev" = sylvan ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update import zugang remove" -- "$cur"))
    elif [ "$prev" = musik-login ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "neu aus" -- "$cur"))
    elif [ "$prev" = pelican ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update remove logs theme sso grenzen subuser-picker wartung" -- "$cur"))
    elif [ "$prev" = wings ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status update config tls firewall backup check start stop restart logs remove" -- "$cur"))
    elif [ "$prev" = theme ] || [ "$prev" = subuser-picker ] && [ "${COMP_WORDS[1]:-}" = pelican ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
    elif [ "$prev" = wartung ] && [ "${COMP_WORDS[1]:-}" = pelican ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus status" -- "$cur"))
    elif [ "$prev" = docs ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update umziehen remove logs admin quota supporter einstellungen office sso theme" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = docs ] && [ "$COMP_CWORD" -eq 3 ]; then
        case "$prev" in admin) COMPREPLY=($(compgen -W "add entfernen liste" -- "$cur")) ;; office) COMPREPLY=($(compgen -W "an aus status" -- "$cur")) ;; sso) COMPREPLY=($(compgen -W "nur offen status" -- "$cur")) ;; supporter) COMPREPLY=($(compgen -W "status sync" -- "$cur")) ;; umziehen) COMPREPLY=($(compgen -W "zurueck" -- "$cur")) ;; esac
    elif { [ "$prev" = medien-ablage ] || [ "$prev" = medien-box ] || [ "$prev" = video-dl ]; } && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status" -- "$cur"))
    elif [ "$prev" = medien-telegram ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install login kanaele an aus abmelden remove" -- "$cur"))
    elif [ "$prev" = nextcloud ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update remove logs occ werkzeug sso speicher hauptspeicher sync push office aufbewahrung" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = nextcloud ] && [ "$COMP_CWORD" -eq 3 ] && [[ "${COMP_WORDS[2]:-}" =~ ^(sso|speicher|hauptspeicher|sync|push|office|aufbewahrung)$ ]]; then
        if [ "${COMP_WORDS[2]}" = aufbewahrung ]; then COMPREPLY=($(compgen -W "status einrichten aus" -- "$cur")); elif [ "${COMP_WORDS[2]}" = sync ]; then COMPREPLY=($(compgen -W "jetzt alle status" -- "$cur")); elif [ "${COMP_WORDS[2]}" = hauptspeicher ]; then COMPREPLY=($(compgen -W "status storagebox budget grenze lokal alte-kopie-loeschen" -- "$cur")); elif [ "${COMP_WORDS[2]}" = office ]; then COMPREPLY=($(compgen -W "an aus ersatz auto status pruefen" -- "$cur")); else COMPREPLY=($(compgen -W "an aus status" -- "$cur")); fi
    elif [ "$prev" = pixelfed ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update passwort backup remove logs" -- "$cur"))
    elif [ "$prev" = matrix ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update sync raum standard strip anrufe bruecke erweiterungen aufbewahrung admin backup remove logs" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "${COMP_WORDS[2]:-}" = raum ]; then
        if [ "$COMP_CWORD" -eq 3 ]; then COMPREPLY=($(compgen -W "liste neu archiv" -- "$cur"))
        elif [ "${COMP_WORDS[3]:-}" = neu ] && [ "$COMP_CWORD" -ge 5 ]; then COMPREPLY=($(compgen -W "--thema= --oeffentlich --einladen=" -- "$cur"))
        else COMPREPLY=($(compgen -W "--warten=" -- "$cur")); fi
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "${COMP_WORDS[2]:-}" = standard ]; then
        if [ "$COMP_CWORD" -eq 3 ]; then COMPREPLY=($(compgen -W "status einrichten raum-dazu raum-weg aus" -- "$cur"))
        elif [ "${COMP_WORDS[3]:-}" = einrichten ]; then COMPREPLY=($(compgen -W "--name=" -- "$cur")); fi
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 3 ] && [ "${COMP_WORDS[2]:-}" = regeln ]; then
        COMPREPLY=($(compgen -W "sfw 18" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 3 ] && { [ "${COMP_WORDS[2]:-}" = erweiterungen ] || [ "${COMP_WORDS[2]:-}" = integrationen ]; }; then
        COMPREPLY=($(compgen -W "status ghostextensions scalar aus" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 3 ] && [ "${COMP_WORDS[2]:-}" = aufbewahrung ]; then
        COMPREPLY=($(compgen -W "status ips fremdmedien medien nachrichten" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 3 ] && [ "${COMP_WORDS[2]:-}" = strip ]; then
        COMPREPLY=($(compgen -W "status sync einrichten raum" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 3 ] && [ "${COMP_WORDS[2]:-}" = bruecke ]; then
        COMPREPLY=($(compgen -W "status pruefen discord telegram" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 4 ] && [ "${COMP_WORDS[2]:-}" = bruecke ] && { [ "${COMP_WORDS[3]:-}" = discord ] || [ "${COMP_WORDS[3]:-}" = telegram ]; }; then
        COMPREPLY=($(compgen -W "an aus zugang abmelden verbinden trennen logs" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 3 ] && [ "${COMP_WORDS[2]:-}" = anrufe ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = matrix ] && [ "$COMP_CWORD" -eq 3 ] && [ "${COMP_WORDS[2]:-}" = admin ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = gchat ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status einrichten update entfernen" -- "$cur"))
    elif [ "$prev" = push ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update check test remove" -- "$cur"))
    elif [ "$prev" = sky ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update check an aus konto remove" -- "$cur"))
    elif [ "$prev" = sky ] && [ "${COMP_WORDS[2]:-}" = konto ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "anlegen liste name passwort abmelden sperren entsperren loeschen" -- "$cur"))
    elif [ "$prev" = labels ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install einrichten check werte an aus schluessel-wechsel remove" -- "$cur"))
    elif [ "$prev" = search ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install check update logs remove" -- "$cur"))
    elif [ "$prev" = code ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install check update admin logs mirror remove" -- "$cur"))
    elif [ "$prev" = ghostlive ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install check update start stop senden schluessel logs remove" -- "$cur"))
    elif [ "$prev" = ghostlive ] && [ "${COMP_WORDS[2]:-}" = schluessel ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status neu loeschen" -- "$cur"))
    elif [ "$prev" = ghostlive ] && [ "${COMP_WORDS[2]:-}" = senden ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = ghostlive ] && [ "${COMP_WORDS[2]:-}" = senden ] && [ "${COMP_WORDS[3]:-}" = an ] && [ "$COMP_CWORD" -eq 4 ]; then
        compopt -o nosort 2>/dev/null   # feste Reihenfolge, nicht alphabetisch
        COMPREPLY=($(compgen -W "2 4 8 12 unbegrenzt" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = ghostlive ] && [ "${COMP_WORDS[2]:-}" = senden ] && [ "${COMP_WORDS[3]:-}" = an ] && [ "$COMP_CWORD" -eq 5 ]; then
        compopt -o nosort 2>/dev/null
        COMPREPLY=($(compgen -W "obs obs-klein leistung ausgeglichen qualitaet" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = code ] && [ "${COMP_WORDS[2]:-}" = mirror ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "add sync status remove" -- "$cur"))
    elif [ "$prev" = translate ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update check test sprachen deepl logs remove" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = translate ] && [ "$prev" = sprachen ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste add entfernen" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = translate ] && [ "$prev" = deepl ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "entfernen" -- "$cur"))
    elif [ "$prev" = tts ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update check test stimmen logs remove" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = tts ] && [ "$prev" = stimmen ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste add entfernen" -- "$cur"))
    elif [ "$prev" = links ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status einrichten update entfernen name" -- "$cur"))
    elif [ "$prev" = links ] && [ "${COMP_WORDS[2]:-}" = name ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste setzen entfernen" -- "$cur"))
    elif [ "$prev" = darkroom ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update sperre passwort backup remove logs" -- "$cur"))
    elif [ "$prev" = mastodon ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update remove logs admin register theme abzeichen farben rollen quelle bauen fetcher" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = mastodon ] && [ "$prev" = fetcher ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = mastodon ] && [ "${COMP_WORDS[2]:-}" = register ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "zu antrag offen" -- "$cur"))
    elif [ "$prev" = mastodon ] && [ "${COMP_WORDS[2]:-}" = quelle ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status original ghostnode" -- "$cur"))
    elif [ "$prev" = theme ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
    elif [ "$prev" = firewall ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status auf zu sync pelican" -- "$cur"))
    elif [ "$prev" = firewall ] && [ "${COMP_WORDS[2]:-}" = pelican ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
    elif [ "$prev" = firewall ] && [[ "${COMP_WORDS[2]:-}" =~ ^(auf|zu)$ ]] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "tcp udp beide" -- "$cur"))
    elif [ "$prev" = admin-geraet ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "neu liste sperren" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = admin-geraet ] && [ "${COMP_WORDS[2]:-}" = neu ] && [ "$COMP_CWORD" -ge 4 ]; then
        COMPREPLY=($(compgen -W "handy uhr --name= --tage= --rechte= --uhr-gefaehrlich" -- "$cur"))
    elif [ "$prev" = sshkey ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status add list remove lock unlock" -- "$cur"))
    elif [ "$prev" = speicher ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status einrichten test an aus bereich import wiederherstellen entfernen hilfe" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [ "$prev" = import ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status einrichten start pruefen stoppen entfernen hilfe" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [ "${COMP_WORDS[2]:-}" = import ] && [ "$prev" = einrichten ] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "onedrive google dropbox pcloud box icloud" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [ "${COMP_WORDS[2]:-}" = import ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--host= --user= --port= --ziel= --bwlimit= --region= --passwort --schluessel --ja --vordergrund --protokoll-loeschen" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [ "$prev" = bereich ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste an aus" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [ "${COMP_WORDS[2]:-}" = bereich ] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "alle fdroid mastodon-medien pelican-backups" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--host= --user= --port= --pfad= --cache= --cache-max= --ja --lokal-behalten --hintergrund --trotzdem --uebernehmen" -- "$cur"))
    elif [ "$prev" = backup ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "einstellen pruefen aufraeumen test nachloeschen" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = backup ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--tage= --zeit= --nur-cloud=an --nur-cloud=aus --groesse=ok --ja" -- "$cur"))
    elif [ "$prev" = cloud ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "ziele status einrichten neu aendern test jetzt liste an aus entfernen" -- "$cur"))
    elif [ "$prev" = postfach ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status test an aus" -- "$cur"))
    elif [ "$prev" = mail ] && [ "${COMP_WORDS[2]:-}" = programme ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = mail ] && [ "${COMP_WORDS[2]:-}" = webmail ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status an aus update" -- "$cur"))
    elif [ "$prev" = mail ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status an aus init dns check test-ausgang relay virenscan sperrlisten programme webmail" -- "$cur"))
    elif [ "$prev" = instagram ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status schluessel update zugang bluesky aus" -- "$cur"))
    elif [ "$prev" = instagram ] && [ "${COMP_WORDS[2]:-}" = bluesky ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "einrichten pruefen entfernen" -- "$cur"))
    elif { [ "$prev" = socialapi ] || [ "$prev" = webcache ]; } && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update restart zugang remove reddit @SA_QUELLEN@" -- "$cur"))
    elif [ "$COMP_CWORD" -eq 4 ] && [ "${COMP_WORDS[2]}" = reddit ] && { [ "${COMP_WORDS[1]}" = socialapi ] || [ "${COMP_WORDS[1]}" = webcache ]; }; then
        COMPREPLY=($(compgen -W "neu hot top --nsfw" -- "$cur"))
    elif [ "$COMP_CWORD" -eq 3 ] && { [ "${COMP_WORDS[1]}" = socialapi ] || [ "${COMP_WORDS[1]}" = webcache ]; } && [[ " @SA_QUELLEN@ " == *" ${COMP_WORDS[2]} "* ]]; then
        case "${COMP_WORDS[2]}" in redgifs) COMPREPLY=($(compgen -W "an aus besitzerin alle status suche creator tags gif" -- "$cur")) ;;
                        fxtwitter) COMPREPLY=($(compgen -W "an aus besitzerin alle status konto post" -- "$cur")) ;;
                        pixiv) COMPREPLY=($(compgen -W "an aus besitzerin status zugang" -- "$cur")) ;;
                        nitter) COMPREPLY=($(compgen -W "an aus besitzerin status instanzen" -- "$cur")) ;;
                        *) COMPREPLY=($(compgen -W "an aus besitzerin alle status" -- "$cur")) ;; esac
    elif [ "$prev" = mcp ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update token deploykey remove" -- "$cur"))
    elif [ "$prev" = mcp ] && [ "${COMP_WORDS[2]:-}" = token ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "neu liste sperren" -- "$cur"))
    elif [ "$prev" = voice ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "web" -- "$cur"))
    elif [ "$prev" = voice ] && [ "${COMP_WORDS[2]:-}" = web ] && [ "$COMP_CWORD" -eq 3 ]; then   # prev = COMP_WORDS[1]
        COMPREPLY=($(compgen -W "status install update remove --host= --mumble= --mumble-name=" -- "$cur"))
    elif [ "$prev" = loginip ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = lockdown ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status an aus bestaetigen" -- "$cur"))
    elif [ "$prev" = desktop ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install an aus entfernen passwort" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = desktop ] && [ "${COMP_WORDS[2]:-}" = install ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "xfce kde --sudo" -- "$cur"))
    elif [ "$prev" = vpn ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install peer sync remove wand notfallcode schutz" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = vpn ] && [ "$COMP_CWORD" -eq 3 ]; then
        case "${COMP_WORDS[2]:-}" in peer) COMPREPLY=($(compgen -W "add list remove qr" -- "$cur")) ;; wand) COMPREPLY=($(compgen -W "aus an" -- "$cur")) ;;
                        schutz) COMPREPLY=($(compgen -W "status aus hinweis pflicht" -- "$cur")) ;; esac
    elif [ "$prev" = fdroid ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status init update aus" -- "$cur"))
    elif [ "$prev" = gamehub ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status import news an aus" -- "$cur"))
    elif [ "$prev" = movie ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status zugang test aufraeumen an aus" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = movie ] && [ "${COMP_WORDS[2]:-}" = zugang ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "--stdin entfernen" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = gamehub ] && [ "${COMP_WORDS[2]:-}" = import ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--limit= --force" -- "$cur"))
    elif [ "$prev" = versionen ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "liste pruefen update" -- "$cur"))
    elif [ "$prev" = update ] && [ "${COMP_WORDS[1]:-}" = versionen ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "alle mastodon mailcow pelican-panel pelican-wings composer phpmyadmin roundcube rclone ntfy" -- "$cur"))
    elif [ "$prev" = freigabe ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status geraete geraet passkey sperre" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = freigabe ] && [ "$prev" = geraet ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste add entfernen" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = freigabe ] && [ "$prev" = passkey ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste neu entfernen" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = freigabe ] && [ "$prev" = sperre ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = pma ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status update rollback remove" -- "$cur"))
    elif [ "$prev" = update ] && [ "$COMP_CWORD" -eq 2 ] && [[ "$cur" != -* ]]; then
        COMPREPLY=($(compgen -W "@UPD_DIENSTE@" -- "$cur"))
    elif [ "$prev" = superadmin ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "list add -d" -- "$cur"))
    elif [ "$prev" = bot ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "heimserver raeume" -- "$cur"))
    elif [ "$prev" = bot ] && [ "${COMP_WORDS[2]:-}" = heimserver ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status aus" -- "$cur"))
    elif [ "$prev" = bot ] && [ "${COMP_WORDS[2]:-}" = heimserver ] && [[ "${COMP_WORDS[3]:-}" =~ ^[0-9]+$ ]] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "--besitzerin=" -- "$cur"))
    elif [ "$prev" = bot ] && [ "${COMP_WORDS[2]:-}" = raeume ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = login ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "liste entsperren passwort 2fa-aus wiederherstellen aktivieren" -- "$cur"))
    else
        COMPREPLY=($(compgen -W "--yes --no-tls --only= --skip= --warten= --rolle=panel --rolle=social --rolle=wings --update-check=an --update-check=aus --fqdn= --panel= --ports= --email= --datei= --daten-loeschen --zugang-loeschen --von= --kommentar= --force --neu --unsigned --db= --files= --from= --src-db= --src-user= --src-port=" -- "$cur"))
    fi
}
complete -o nospace -F _ghostnode ghostnode
EOF
        sed -i "s/@UPD_DIENSTE@/$(upd_namen)/g" /etc/bash_completion.d/ghostnode   # Block „gn-update“: Formen + Dienstnamen
        sed -i "s/@SA_QUELLEN@/$(sa_source_ids | sed 's/ *$//')/g" /etc/bash_completion.d/ghostnode   # Quellen der GhostSocial API aus der Tabelle SA_SOURCES
    fi
}

# ---------------------------------------------------------------- Optionen
CMD=${1:-help}; [ $# -gt 0 ] && shift
case "$CMD" in -h|--help|help|hilfe|'?') show_help; exit 0 ;; esac
_gn_a=(); for _a in "$@"; do case "$_a" in --warten=*) GN_LOCK_WAIT=${_a#--warten=} ;; *) _gn_a+=("$_a") ;; esac; done   # S1: Wartezeit der globalen Sperre (gilt für jeden Befehl)
set -- ${_gn_a[@]+"${_gn_a[@]}"}; unset _gn_a _a
ARGS=("$@")
AUTO_RUN=0; GN_ALLOW_UNSIGNED=${GN_ALLOW_UNSIGNED:-0}; YES=0; NO_TLS=0; ONLY=""; SKIP=""; ROLLE_OPT=""; _rolle_next=0; MIG_DB=""; MIG_FILES=""; MIG_FROM=""; MIG_SRC_DB=""; MIG_SRC_USER=""; MIG_SRC_PORT=3306
for a in "$@"; do
    case "$a" in
        --yes|-y) YES=1 ;;
        --no-tls) NO_TLS=1 ;;
        --only=*) ONLY=${a#--only=} ;;
        --skip=*) SKIP=${a#--skip=} ;;
        --db=*) MIG_DB=${a#--db=} ;;
        --files=*) MIG_FILES=${a#--files=} ;;
        --from=*) MIG_FROM=${a#--from=} ;;
        --src-db=*) MIG_SRC_DB=${a#--src-db=} ;;
        --src-user=*) MIG_SRC_USER=${a#--src-user=} ;;
        --src-port=*) MIG_SRC_PORT=${a#--src-port=} ;;
        --force|--neu) ;;   # für olddb
        --auto) AUTO_RUN=1 ;;   # 9.4: vom Cron (Auto-Update) – nur mit eingerichteter Signaturprüfung
        --unsigned) [ -t 0 ] || die "--unsigned nur im Terminal (von Hand)."; GN_ALLOW_UNSIGNED=1 ;;   # 9.4: bewusst ohne Signaturprüfung aktualisieren
        --rolle=*) ROLLE_OPT=${a#--rolle=} ;;   # install --rolle=panel|social → zusätzlich GhostServers (Pelican) bzw. Mastodon
        --rolle) _rolle_next=1 ;;
        -h|--help) show_help; exit 0 ;;
        *) if [ "$_rolle_next" = 1 ]; then ROLLE_OPT=$a; _rolle_next=0; continue; fi
           case "$a" in --update-check=*) case "$CMD" in install|update) continue ;; esac ;; esac   # R8: Mastodon-Update-Prüfung an|aus (US-CDN, CLOUD Act)
           case "$a" in --fqdn=*|--panel=*|--ports=*|--email=*|--datei=*) case "$CMD" in install|update) continue ;; esac ;; esac   # 🎮 Wings-Knoten (Block „gn-wings“, Werte liest wng_opts); sonst wie jede Option: Befehle mit eigener Liste unten (dns --datei=, nextcloud occ …)
           if [ "$CMD" = update ]; then case "$a" in -*) die "Unbekannte Option: $a (Hilfe: --help)" ;; *) continue ;; esac; fi   # update <dienst>|dienste|server (Block „gn-update“ prüft den Namen)
           [ "$CMD" = bot ] && [ "${ARGS[0]:-}" = heimserver ] && continue   # <Server-ID>|status|aus --besitzerin= (Block „gn-bot“)
           [ "$CMD" = bot ] && [ "${ARGS[0]:-}" = raeume ] && continue      # an|aus|status (Block „gn-matrix“)
           [ "$CMD" = pelican ] && continue
           case "$CMD" in wings|wing|knoten) continue ;; esac   # 🎮 status|update|config|tls|firewall|backup|check|start|stop|restart|logs|remove (Block „gn-wings“)
           [ "$CMD" = sso ] && continue        # status|admin-sync
           [ "$CMD" = cloud ] && continue      # Unterbefehl, --zugang-loeschen, neu/aendern-Optionen
           case "$CMD" in speicher|zusatzspeicher) continue ;; esac   # status|einrichten --host= --user=|test|an|aus|bereich an|aus NAME|alle --ja …
           [ "$CMD" = backup ] && continue     # einstellen --tage= --zeit= | pruefen
           [ "$CMD" = mastodon ] && continue   # Unterbefehl, @name, E-Mail, --daten-loeschen, --host=
           [ "$CMD" = postfach ] && continue   # status|test ID|an|aus
           [ "$CMD" = mailcow ] && continue    # status|install|update|sync|import|umschalten|domain list|add D|zurueck|logs|remove
           [ "$CMD" = loona ] && continue      # domain <name> an|aus|status (Block „gn-loona“)
           case "$CMD" in sylvan|sylvanclub|woltlab|forum|zugang|zugaenge|notzugang) continue ;; esac   # status|install|import|zugang|remove, --domain=, --dateien=, --datenbank=
           case "$CMD" in dns|nameserver) continue ;; esac
           case "$CMD" in docs|dokumente|cryptpad) continue ;; esac
           case "$CMD" in pixelfed|pixel) continue ;; esac   # status|install --domain= --bild-mb= --video-mb= --foederation= --registrierung=|update|passwort NAME|backup|remove --daten-loeschen|wache auto|sync auto
           case "$CMD" in matrix|chat|ghostchat) continue ;; esac   # 💬 status|install --domain= --web= --foederation= --erlaubt= --upload-mb= --verzeichnis=|update|sync|backup|remove --daten-loeschen|wache auto|sync auto
           [ "$CMD" = darkroom ] && continue   # status|install --domain= --bild-mb= --video-mb= --registrierung= --sperre=|update|sperre hart|weich|passwort NAME|backup|remove --daten-loeschen|wache auto|sync auto
           case "$CMD" in nextcloud|nc) continue ;; esac   # status|install --domain=|update|remove --daten-loeschen|occ … (Optionen gehen an occ)|sso an|aus|speicher an --host= --user= --port= --stdin   # status|install --domain= --sandbox=|admin add KEY|quota MB --upload=|supporter status|sync|office an --lizenz-ok|sso nur|offen
           case "$CMD" in waechter|watchdog) continue ;; esac   # einrichten --ziel= --ip= --standard|pruefen --leise|check add NAME TYP ZIEL|entfernen --ja …   # status|install|domain add D|eintrag add D NAME TYP WERT|… --ns1= --ttl= --datei= --namen= --aktivieren
           [ "$CMD" = mail ] && continue       # 9.7: an|aus|dns|check [--leise]|relay an|aus|auto …
           [ "$CMD" = instagram ] && continue   # status|schluessel|update|zugang|bluesky [einrichten|pruefen|entfernen]|aus
           [ "$CMD" = fdroid ] && continue   # status|init|update|aus
           case "$CMD" in gamehub|spiele) continue ;; esac   # status|import [--limit=N] [--force]|news|an|aus
           case "$CMD" in movie|film) continue ;; esac   # status|zugang [--stdin]|zugang entfernen|test|aufraeumen|an|aus
           case "$CMD" in videocheck|video-hilfe) continue ;; esac   # status|test|an|aus
           case "$CMD" in loginip|login-ip) continue ;; esac   # status|an IP|aus
           [ "$CMD" = lockdown ] && continue   # 🚨 an|aus|status|bestaetigen --port=N --ja
           case "$CMD" in desktop|ghostdesktop) continue ;; esac   # 🖥 install [kde|xfce] --sudo|an|aus|entfernen --ja --mit-home|passwort --stdin
           case "$CMD" in vpn|ghostvpn) continue ;; esac   # 🛡 install --port= --dns= --endpoint=|peer add NAME --konto= --profil=|remove --ja|wand aus --stunden=
           case "$CMD" in versionen|versions) continue ;; esac   # liste|pruefen [--leise]|update WERKZEUG|alle [--ja]
           [ "$CMD" = socialapi ] && continue   # status|install|update|zugang|remove|reddit-direkt …|redditapis …
           [ "$CMD" = webcache ] && continue    # Alias von socialapi
           [ "$CMD" = tempo ] && continue       # status|check|an [punkt…]|aus [punkt…]|reset
           [ "$CMD" = nitter ] && continue      # status|install|update|konto [liste|entfernen NR] --stdin|entfernen
           [ "$CMD" = mcp ] && continue         # status|install|update|token neu NAME --nur-lesen|token liste|token sperren ID|deploykey|remove
           case "$CMD" in links|ghostlinks) continue ;; esac      # 🔗 status|einrichten|update|entfernen --domain=, name … --ziel= --did= (Block „gn-links“)
           [ "$CMD" = gchat ] && continue      # 💬 status|einrichten|update|entfernen --host= (Block „gn-gchat“)
           [ "$CMD" = search ] && continue     # 🔍 status|install|check|update|logs|remove --ja --host= (Block „gn-search“)
           [ "$CMD" = code ] && continue       # 🗃️ status|install|check|update|admin [neu]|logs|mirror …|remove --daten-loeschen --ja --domain= (Block „gn-code“)
           [ "$CMD" = ghostlive ] && continue   # 🔴 status|install|check|update|start|stop|senden [an [2|4|8|12|unbegrenzt]|aus]|schluessel [status|neu|loeschen]|logs|remove --daten-loeschen --ja --host= (Block „gn-ghostlive“)
           [ "$CMD" = tts ] && continue        # 🔊 status|install|update|check|test|stimmen …|logs|remove --ja --dauerhaft (Block „gn-tts“)
           [ "$CMD" = translate ] && continue  # 🌍 status|install|update|check|test|sprachen …|deepl [entfernen]|logs|remove --ja --dauerhaft (Block „gn-translate“)
           [ "$CMD" = push ] && continue       # 🔔 status|install|update|check|test|remove --ja --host= (Block „gn-push“)
           [ "$CMD" = sky ] && continue        # 🌤 status|install|update|check|an|aus|konto …|remove --ja --daten-loeschen --reserviert --erneut --email-stdin --email= --nur-passwort --ohne-abmelden --relay= --appview= (Block „gn-sky“)
           [ "$CMD" = labels ] && continue     # 🏷 status|install --domain=|einrichten|check|werte|an|aus|schluessel-wechsel|remove --eintrag --daten-loeschen --ja (Block „gn-labels“)
           case "$CMD" in medien-ablage|medien-box|video-dl) continue ;; esac   # 🖼 status (Blöcke „gn-medienablage“, „gn-medienbox“)
           [ "$CMD" = medien-telegram ] && continue   # install|login|kanaele|an|aus|status|abmelden|remove --ja --lokal (Block „gn-tgmedien“)
           [ "$CMD" = admindl ] && continue     # status|schluessel [--stdin|entfernen]|holen|check|remove (Block „gn-admindl“)
           case "$CMD" in motd|anmeldebild|zweitdomain|zweit-domain|altdomain|panel|social|mailbox|mailserver|fw|f-droid|insta|ssh|ssh-key|phpmyadmin|agent2fa) continue ;; esac   # Unterbefehle prüft der jeweilige Block
           case "$CMD" in voice|ghostvoice) continue ;; esac   # 🎙 web status|install|update|remove --host= --mumble= --mumble-name= (Block „gn-voiceweb“)
           case "$CMD" in avatare|avatar|profilbilder|bann|banne|konto-dienste|social-api|admin-geraete|admin-device) continue ;; esac   # 9.6: Unterbefehle status|sync …
           [ "$CMD" = admin-geraet ] && continue   # neu|liste|sperren @konto handy|uhr --name= --tage= --rechte= --uhr-gefaehrlich
           case "$CMD" in freigabe|freigaben) continue ;; esac
           case "$CMD" in ui-katalog|ui-status|logs|protokolle) continue ;; esac   # logs DIENST --zeilen=N (Block „gn-uikatalog“)   # status|geraete|geraet add|entfernen <fingerabdruck>
           [ "$CMD" = firewall ] && continue   # 9.8: auf|zu PORT PROTO [kommentar] --von=CIDR --kommentar=… | sync | tick | pelican an|aus
           [ "$CMD" = login ] || [ "$CMD" = musik-login ] || [ "$CMD" = script ] || [ "$CMD" = sshkey ] || [ "$CMD" = pma ] || [ "$CMD" = agent-2fa ] || [ "$CMD" = rootadmin ] || [ "$CMD" = superuser ] || [ "$CMD" = superusers ] || [ "$CMD" = superadmin ] || [ "$CMD" = superadmins ] || die "Unbekannte Option: $a (Hilfe: --help)" ;;   # login: Unterbefehl + Benutzername
    esac
done
gn_lib_ok 30-sperre.sh && . "$GN_LIB_DIR/30-sperre.sh"   # Kern: sperre

[ "$(id -u)" = 0 ] || die "Bitte als root ausführen (sudo bash $0 $CMD)."
. /etc/os-release 2>/dev/null || die "Unbekanntes System."
case "${ID:-}" in debian|ubuntu) ;; *) die "Nur Debian/Ubuntu werden unterstützt (gefunden: ${PRETTY_NAME:-?})." ;; esac
export DEBIAN_FRONTEND=noninteractive

# Läuft systemd? (In Containern ohne systemd werden Dienste mit „service“ bzw. direkt gestartet – nur zum Testen.)
if [ -d /run/systemd/system ]; then HAS_SYSTEMD=1; else HAS_SYSTEMD=0; fi

gn_lib_ok 40-konfig.sh && . "$GN_LIB_DIR/40-konfig.sh"   # Kern: konfig

gn_lib_ok 50-dienste.sh && . "$GN_LIB_DIR/50-dienste.sh"   # Kern: dienste

gn_modul_ok 02-sec94.sh && . "$GN_MOD_DIR/02-sec94.sh"   # gn-sec94
gn_lib_ok 60-signatur.sh && . "$GN_LIB_DIR/60-signatur.sh"   # Kern: signatur

gn_lib_ok 70-umgebung.sh && . "$GN_LIB_DIR/70-umgebung.sh"   # Kern: umgebung

gn_modul_ok 03-pma.sh && . "$GN_MOD_DIR/03-pma.sh"   # gn-pma

gn_modul_ok 04-web.sh && . "$GN_MOD_DIR/04-web.sh"   # gn-web

gn_modul_ok 05-bericht.sh && . "$GN_MOD_DIR/05-bericht.sh"   # gn-bericht

gn_modul_ok 06-db.sh && . "$GN_MOD_DIR/06-db.sh"   # gn-db

# ---------------------------------------------------------------- Feinabstimmung: PHP-FPM + MariaDB nach Kernen und RAM
gn_modul_ok 07-tune.sh && . "$GN_MOD_DIR/07-tune.sh"   # gn-tune

gn_modul_ok 08-live.sh && . "$GN_MOD_DIR/08-live.sh"   # gn-live

gn_modul_ok 09-hr.sh && . "$GN_MOD_DIR/09-hr.sh"   # gn-hr

gn_modul_ok 10-bot.sh && . "$GN_MOD_DIR/10-bot.sh"   # gn-bot (setzt am Ende auch LAVALINK_PORT)
gn_modul_ok 11-selfupdate.sh && . "$GN_MOD_DIR/11-selfupdate.sh"   # gn-selfupdate
gn_modul_ok 12-ssh.sh && . "$GN_MOD_DIR/12-ssh.sh"   # gn-ssh
gn_modul_ok 13-superuser.sh && . "$GN_MOD_DIR/13-superuser.sh"   # gn-superuser
gn_modul_ok 14-admindev.sh && . "$GN_MOD_DIR/14-admindev.sh"   # gn-admindev
gn_modul_ok 15-freigabe.sh && . "$GN_MOD_DIR/15-freigabe.sh"   # gn-freigabe
gn_modul_ok 16-musik.sh && . "$GN_MOD_DIR/16-musik.sh"   # gn-musik

gn_modul_ok 17-unit.sh && . "$GN_MOD_DIR/17-unit.sh"   # gn-unit

gn_modul_ok 18-turn.sh && . "$GN_MOD_DIR/18-turn.sh"   # gn-turn

gn_modul_ok 19-voice.sh && . "$GN_MOD_DIR/19-voice.sh"   # gn-voice
gn_modul_ok 20-mumble.sh && . "$GN_MOD_DIR/20-mumble.sh"   # gn-mumble

gn_modul_ok 21-ftp.sh && . "$GN_MOD_DIR/21-ftp.sh"   # gn-ftp

gn_modul_ok 22-msmtp.sh && . "$GN_MOD_DIR/22-msmtp.sh"   # gn-msmtp

gn_modul_ok 23-cron.sh && . "$GN_MOD_DIR/23-cron.sh"   # gn-cron
gn_modul_ok 24-scripts.sh && . "$GN_MOD_DIR/24-scripts.sh"   # gn-scripts

gn_modul_ok 25-firewall.sh && . "$GN_MOD_DIR/25-firewall.sh"   # gn-firewall

gn_modul_ok 26-tls.sh && . "$GN_MOD_DIR/26-tls.sh"   # gn-tls

gn_modul_ok 27-cred.sh && . "$GN_MOD_DIR/27-cred.sh"   # gn-cred

gn_modul_ok 28-check.sh && . "$GN_MOD_DIR/28-check.sh"   # gn-check

gn_modul_ok 29-migrate.sh && . "$GN_MOD_DIR/29-migrate.sh"   # gn-migrate

gn_modul_ok 30-pelican.sh && . "$GN_MOD_DIR/30-pelican.sh"   # gn-pelican

gn_modul_ok 31-sso.sh && . "$GN_MOD_DIR/31-sso.sh"   # gn-sso

gn_modul_ok 32-pellimits.sh && . "$GN_MOD_DIR/32-pellimits.sh"   # gn-pellimits

gn_modul_ok 33-pelsub.sh && . "$GN_MOD_DIR/33-pelsub.sh"   # gn-pelsub

gn_modul_ok 34-avatar.sh && . "$GN_MOD_DIR/34-avatar.sh"   # gn-avatar

gn_modul_ok 35-bann.sh && . "$GN_MOD_DIR/35-bann.sh"   # gn-bann
gn_modul_ok 36-kontodienste.sh && . "$GN_MOD_DIR/36-kontodienste.sh"   # gn-kontodienste

gn_modul_ok 37-mastodon.sh && . "$GN_MOD_DIR/37-mastodon.sh"   # gn-mastodon

gn_modul_ok 38-backupcfg.sh && . "$GN_MOD_DIR/38-backupcfg.sh"   # gn-backupcfg

gn_modul_ok 39-cloud.sh && . "$GN_MOD_DIR/39-cloud.sh"   # gn-cloud
gn_modul_ok 40-speicher.sh && . "$GN_MOD_DIR/40-speicher.sh"   # gn-speicher
gn_modul_ok 41-postfach.sh && . "$GN_MOD_DIR/41-postfach.sh"   # gn-postfach
gn_modul_ok 42-mail.sh && . "$GN_MOD_DIR/42-mail.sh"   # gn-mail
gn_modul_ok 43-mailprog.sh && . "$GN_MOD_DIR/43-mailprog.sh"   # gn-mailprog
gn_modul_ok 44-mailcow.sh && . "$GN_MOD_DIR/44-mailcow.sh"   # gn-mailcow
gn_modul_ok 45-zugang.sh && . "$GN_MOD_DIR/45-zugang.sh"   # gn-zugang
gn_modul_ok 46-sylvan.sh && . "$GN_MOD_DIR/46-sylvan.sh"   # gn-sylvan
gn_modul_ok 47-instagram.sh && . "$GN_MOD_DIR/47-instagram.sh"   # gn-instagram
gn_modul_ok 48-fdroid.sh && . "$GN_MOD_DIR/48-fdroid.sh"   # gn-fdroid
gn_modul_ok 49-fw.sh && . "$GN_MOD_DIR/49-fw.sh"   # gn-fw
gn_modul_ok 50-socialapi.sh && . "$GN_MOD_DIR/50-socialapi.sh"   # gn-socialapi
gn_modul_ok 51-mcp.sh && . "$GN_MOD_DIR/51-mcp.sh"   # gn-mcp
gn_modul_ok 52-docs.sh && . "$GN_MOD_DIR/52-docs.sh"   # gn-docs

gn_modul_ok 53-versionen.sh && . "$GN_MOD_DIR/53-versionen.sh"   # gn-versionen
gn_modul_ok 54-uikatalog.sh && . "$GN_MOD_DIR/54-uikatalog.sh"   # gn-uikatalog
gn_modul_ok 55-dns.sh && . "$GN_MOD_DIR/55-dns.sh"   # gn-dns
gn_modul_ok 56-waechter.sh && . "$GN_MOD_DIR/56-waechter.sh"   # gn-waechter
gn_modul_ok 57-nitter.sh && . "$GN_MOD_DIR/57-nitter.sh"   # gn-nitter
gn_modul_ok 58-tempo.sh && . "$GN_MOD_DIR/58-tempo.sh"   # gn-tempo
gn_modul_ok 59-fedifetcher.sh && . "$GN_MOD_DIR/59-fedifetcher.sh"   # gn-fedifetcher
gn_modul_ok 60-motd.sh && . "$GN_MOD_DIR/60-motd.sh"   # gn-motd
gn_modul_ok 61-nextcloud.sh && . "$GN_MOD_DIR/61-nextcloud.sh"   # gn-nextcloud
gn_modul_ok 62-speicherimport.sh && . "$GN_MOD_DIR/62-speicherimport.sh"   # gn-speicherimport
gn_modul_ok 62-upload.sh && . "$GN_MOD_DIR/62-upload.sh"   # gn-upload
gn_modul_ok 63-videocheck.sh && . "$GN_MOD_DIR/63-videocheck.sh"   # gn-videocheck
gn_modul_ok 64-loginip.sh && . "$GN_MOD_DIR/64-loginip.sh"   # gn-loginip
gn_modul_ok 65-zweitdomain.sh && . "$GN_MOD_DIR/65-zweitdomain.sh"   # gn-zweitdomain
gn_modul_ok 66-pixelfed.sh && . "$GN_MOD_DIR/66-pixelfed.sh"   # gn-pixelfed
gn_modul_ok 67-gamehub.sh && . "$GN_MOD_DIR/67-gamehub.sh"   # gn-gamehub
gn_modul_ok 68-darkroom.sh && . "$GN_MOD_DIR/68-darkroom.sh"   # gn-darkroom
gn_modul_ok 69-wings.sh && . "$GN_MOD_DIR/69-wings.sh"   # gn-wings
gn_modul_ok 70-dienste.sh && . "$GN_MOD_DIR/70-dienste.sh"   # gn-dienste (🧩 Zentrale → Dienste: Konten, Rollen, Domains, Pflege für Mastodon/Pixelfed/Darkroom)
gn_modul_ok 71-matrix.sh && . "$GN_MOD_DIR/71-matrix.sh"   # gn-matrix (💬 GhostChat: Synapse + Element Web)
gn_modul_ok 72-matrixbruecke.sh && . "$GN_MOD_DIR/72-matrixbruecke.sh"   # gn-matrixbruecke (🔗 GhostChat ↔ Discord/Telegram, nur Relay, je Raum)
gn_modul_ok 72-matrixank.sh && . "$GN_MOD_DIR/72-matrixank.sh"   # gn-matrixank (📣 GhostChat-Ankündigungen der Webseite, nur normale Räume, nie 🔞)
gn_modul_ok 73-movie.sh && . "$GN_MOD_DIR/73-movie.sh"   # gn-movie (🎬 GhostMovie: TMDB-Zugang, Zustand, Pflege des Zwischenspeichers)
gn_modul_ok 73-update.sh && . "$GN_MOD_DIR/73-update.sh"   # gn-update (ghostnode update <dienst> | dienste | server)
gn_modul_ok 73-regeln.sh && . "$GN_MOD_DIR/73-regeln.sh"   # gn-regeln (📜 Regel-Zentrale → GhostSocials, GhostPictures, GhostStrip, GhostChat)
gn_modul_ok 73-vpn.sh && . "$GN_MOD_DIR/73-vpn.sh"   # gn-vpn (🛡 GhostVPN: WireGuard, Peers je Konto, Wand für RootAdmin/SuperAdmin)
gn_modul_ok 74-voiceweb.sh && . "$GN_MOD_DIR/74-voiceweb.sh"   # gn-voiceweb (🎙 Sprachraum im Browser: GhostVoice Web, Brücke zu mumble-server)
gn_modul_ok 75-lockdown.sh && . "$GN_MOD_DIR/75-lockdown.sh"   # gn-lockdown (🚨 Lockdown: SSH neuer Port, Firewall zu, Web 503, Totmann)
gn_modul_ok 76-desktop.sh && . "$GN_MOD_DIR/76-desktop.sh"   # gn-desktop (🖥 GhostDesktop: XFCE/KDE per Remotedesktop, nur über GhostVPN)
gn_modul_ok 77-gchat.sh && . "$GN_MOD_DIR/77-gchat.sh"   # gn-gchat (💬 Browser-Chat: eigene Adresse dm.<domain>, nur die Chat-Dateien)
gn_modul_ok 78-medien-ablage.sh && . "$GN_MOD_DIR/78-medien-ablage.sh"   # gn-medienablage
gn_modul_ok 79-medien-box.sh && . "$GN_MOD_DIR/79-medien-box.sh"   # gn-medienbox
gn_modul_ok 79-medien-telegram.sh && . "$GN_MOD_DIR/79-medien-telegram.sh"   # gn-tgmedien
gn_modul_ok 80-push.sh && . "$GN_MOD_DIR/80-push.sh"   # gn-push (🔔 GhostPush: ntfy unter push.<domain>)
gn_modul_ok 81-links.sh && . "$GN_MOD_DIR/81-links.sh"   # gn-links (🔗 GhostLinks: eigene Kurz-Domain, nur l.php)
gn_modul_ok 82-code.sh && . "$GN_MOD_DIR/82-code.sh"   # gn-code (🗃️ GhostCode: eigener Git-Dienst, Forgejo, unter code.<domain>)
gn_modul_ok 83-live.sh && . "$GN_MOD_DIR/83-live.sh"   # gn-ghostlive (🔴 GhostLive: Livestream, Owncast unter live.<domain>)
gn_modul_ok 84-translate.sh && . "$GN_MOD_DIR/84-translate.sh"   # gn-translate (🌍 GhostTranslate: LibreTranslate nur 127.0.0.1)
gn_modul_ok 85-search.sh && . "$GN_MOD_DIR/85-search.sh"   # gn-search (🔍 GhostSearch: eigene Suche, SearXNG, unter search.<domain>)
gn_modul_ok 86-video-dl.sh && . "$GN_MOD_DIR/86-video-dl.sh"   # gn-videodl (⬇ Video-Downloader in GhostMedia: Timer, yt-dlp)
gn_modul_ok 87-admindl.sh && . "$GN_MOD_DIR/87-admindl.sh"   # gn-admindl (⬇ geschützte Downloads aus dem privaten Werkzeug-Repo)
gn_modul_ok 87-tts.sh && . "$GN_MOD_DIR/87-tts.sh"   # gn-tts (🔊 GhostTTS: piper-tts nur 127.0.0.1, für den Vorlese-Übersetzer des Bots)
gn_modul_ok 89-mailseite.sh && . "$GN_MOD_DIR/89-mailseite.sh"   # gn-mailseite (✉️ Startseite einer zweiten Mail-Domain: ghostnode mailcow domain seite)
gn_modul_ok 90-sky.sh && . "$GN_MOD_DIR/90-sky.sh"   # gn-sky (🌤 GhostSky: eigener Bluesky-Server unter sky.<domain>)
gn_modul_ok 91-loona.sh && . "$GN_MOD_DIR/91-loona.sh"   # gn-loona (persönliche Seite unter eigener Domain: ghostnode loona domain)
gn_modul_ok 92-labels.sh && . "$GN_MOD_DIR/92-labels.sh"   # gn-labels (🏷 GhostLabels: eigener Bluesky-Labeler)
gn_modul_ok 93-sky-sicherung.sh && . "$GN_MOD_DIR/93-sky-sicherung.sh"   # gn-skysicherung

# ---------------------------------------------------------------- Befehle
gn_lock   # S1: globale Sperre für alle verändernden Befehle (Lesebefehle: keine), siehe gn_lock_readonly
# externer Wächter (Block „gn-waechter“): läuft auf dem Zweitserver ohne GhostNode-Installation und im gehärteten Dienst (/etc nur lesbar) –
# deshalb vor load_conf (das /etc/ghostnode anlegt) und ohne Rollen/Umgebungserkennung
case "$CMD" in waechter|watchdog) rc=0; cmd_waechter || rc=$?; exit "$rc" ;; esac
# Windows-App (Block „gn-uikatalog“): Katalog, Zustand, Protokolle – nur lesen, auch auf dem Zweitserver ohne Installation
case "$CMD" in ui-katalog|ui-status|logs|protokolle) rc=0; cmd_ui || rc=$?; exit "$rc" ;; esac
load_conf
detect_env
if [ -f "$CONF" ]; then apply_role; fi
ver_overrides_load   # eigene Festlegungen aus /etc/ghostnode/versions.env (nur geprüfte, neuere Werte bekannter Variablen – nie ausgeführt)
if wng_only; then wng_route; fi   # 🎮 reiner Wings-Knoten (wings.conf, aber kein setup.conf; Block „gn-wings“): eigene Befehle, übrige werden abgelehnt
case "$CMD" in
    install)
        if [ "$ROLLE_OPT" = wings ]; then wng_install; exit $?; fi   # 🎮 ganzer Server nur als Gameserver-Knoten (Block „gn-wings“) – nie die Webseite
        case "$ROLLE_OPT" in ''|panel|social) ;; *) die "Unbekannte Rolle: $ROLLE_OPT (möglich: --rolle=panel, --rolle=social, --rolle=wings)" ;; esac
        if [ "$ROLLE_OPT" = panel ] && [ -f "$CONF" ]; then pel_install || exit 1; exit 0; fi   # schon eingerichtet → nur das Panel dazu
        if [ "$ROLLE_OPT" = social ] && [ -f "$CONF" ]; then mstdn_install || exit 1; exit 0; fi   # schon eingerichtet → nur Mastodon dazu
        zs_start install   # S6: Zustand je Schritt (bleibt bei Abbruch stehen)
        ask_config; ask_secrets
        base_packages
        if { want hr || want bot; } && [ "$RUN_MODE" = systemd ]; then install_node; fi
        want mail && setup_mail
        want web  && setup_web
        want db   && setup_db
        { want web || want db; } && { tune_server || warn "Feinabstimmung übersprungen – erneut mit: $0 update"; }
        tempo_server || warn "Speedboost übersprungen – Details: $0 tempo status"   # ⚡ nur die Punkte, die mit „ghostnode tempo an“ eingeschaltet wurden
        want web  && setup_olddb
        want web  && setup_pma   # phpMyAdmin nur mit MariaDB/MySQL (sonst Hinweis)
        want web  && { upk_web_setup || warn "Freigabe-Seite nicht eingerichtet – erneut: $0 update"; }   # ⬆️ https://freigabe.<domain> (statisch, Update-Freigabe per Passkey)
        want web  && { upl_web_setup || warn "GhostDrop nicht eingerichtet – erneut: $0 update"; }   # 📤 https://up.<domain> (statisch, Bilder der Webseite)
        want web  && [ "$RUN_MODE" = systemd ] && setup_live
        want hr   && setup_hr
        want bot  && setup_bot
        want turn && setup_turn
        want voice && setup_voice
        want ftp  && setup_ftp
        want cron && setup_cron
        want tls  && setup_tls
        want web && [ "$RUN_MODE" = systemd ] && { gch_auto || true; }   # 💬 Browser-Chat (dm.<domain>): nur, wenn der DNS passt; sonst ein Hinweis – bricht nie ab
        want web && [ "$RUN_MODE" = systemd ] && { lnk_auto || true; }   # 🔗 GhostLinks: nur wenn eingerichtet
        want web && { lb_web_sync || true; }   # 🏷 GhostLabels: Werte der Webseite erhalten (Pool wurde neu geschrieben)
        want web && [ "$RUN_MODE" = systemd ] && { ms_auto || true; }   # ✉️ Mail-Startseiten nachziehen (nur eingeschaltete)
        want web && [ "$RUN_MODE" = systemd ] && { lo_auto || true; }   # eigene Domain der persönlichen Seite nachziehen (nur eingeschaltet)
        want fw   && setup_firewall
        weblog_rotation || true   # nginx-Protokolle mit IP-Adressen: 14 Tage (Block „gn-weblogs“)
        { want web && want postfach; } && { setup_postbox || warn "Postfach nicht eingerichtet – erneut: $0 postfach an"; }   # 9.6: internes Postfach (Postfix, nur lokal)
        want web && fd_enabled && { fd_update || warn "F-Droid-Paketquelle nicht aktualisiert – erneut: $0 fdroid update"; }   # 9.6: nur wenn eingerichtet
        want web && [ "$RUN_MODE" = systemd ] && vchk_auto   # 🎥 Video-Hilfe der 18+-Prüfung (lokal, ohne Netz; Fehler brechen nie ab)
        write_credentials
        motd_auto   # 🪧 GhostNode-Anmeldebild (Standard an, außer mit „ghostnode motd aus“ abgewählt)
        install_cli
        if [ "$ROLLE_OPT" = panel ] || pel_installed; then ( pel_install ) || warn "Gameserver-Panel nicht fertig eingerichtet – erneut: $0 pelican install"; fi
        if [ "$ROLLE_OPT" = social ] || mstdn_installed; then ( mstdn_install ) || warn "Mastodon nicht fertig eingerichtet – erneut: $0 mastodon install"; fi
        want fw && { ( if pel_installed; then pel_load; fi; fw_sync ) || warn "Firewall: eigene Regeln nicht vollständig angewendet – Details: $0 firewall status"; }   # 9.8: firewall.rules + Pelican-Ports
        want web && [ "$RUN_MODE" = systemd ] && { mv_auto || true; }   # 🎬 GhostMovie: Zeitplan (täglich bereinigen); ohne Zugang nur ein Hinweis – bricht nie ab
        want web && [ "$RUN_MODE" = systemd ] && { gh_auto || true; }   # 🎮 Game Hub: Zeitplan (News stündlich, Spieldaten wöchentlich), erster Import wird angefordert – bricht nie ab
        want web && lip_auto   # 🔐 Login-IP (nur wenn mit „ghostnode loginip an IP“ eingeschaltet): nginx-Blöcke, ufw ganz oben, Docker – nach der Firewall
        vpn_auto   # 🛡 GhostVPN (nur wenn mit „ghostnode vpn install“ eingerichtet): ufw-Regel, Skripte, Einheiten, Stand für die Webseite
        dsk_auto   # 🖥 GhostDesktop (nur wenn mit „ghostnode desktop install“ eingerichtet): xrdp-Einstellungen, ufw nur GhostVPN – nach GhostVPN
        ma_auto    # 🖼 Medien-Ablage: Minuten-Timer (ohne eingetragenen Zugang tut er nichts)
        skys_auto   # Bluesky-Sicherung der Besitzerin: Ordner, Timer, Backup-Haken (ohne eingetragenes Konto tut sie nichts)
        mbx_auto   # 🖼 Medien-Galerie aus der Storage Box: Timer
        vdl_auto   # ⬇ Video-Downloader: yt-dlp + Minuten-Timer
        adl_auto   # ⬇ geschützte Downloads: Zeitplan + Abruf (ohne Schlüssel passiert nichts)
        ld_auto   # 🚨 aktiver Lockdown: nie still aufheben – Regeln wieder ganz oben, nichts öffnen (nach allen Firewall-Schritten)
        zs_ok
        check_all || true
        summary ;;
    update)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        if [ "$AUTO_RUN" = 1 ] && ! signing_configured; then die "Automatisches Update ist aus: keine Signaturschlüssel eingerichtet ($UPDATE_SIGNERS). Von Hand: ghostnode update"; fi
        upd_ziel_lesen   # Block „gn-update“: update | update dienste | update server | update <dienst>
        case "$UPD_ZIEL" in
            server) upd_server; exit $? ;;   # nur Systempakete
            dienste) GN_UPD_KEIN_APT=1; UPD_STAND=update ;;   # alle Dienste, kein apt update/upgrade; Pixelfed/GhostChat/Darkroom auf den gepinnten Stand (wie „<dienst> update“)
            '') ;;
            *) upd_dienst "$UPD_ZIEL"; exit $? ;;
        esac
        [ -n "${GN_UNSIGNED_WHY:-}" ] && [ -z "${GN_SELF_UPDATED:-}" ] && warn "$GN_UNSIGNED_WHY"
        zs_start update   # S6: Zustand je Schritt (bleibt bei Abbruch stehen; nach dem Selbst-Update gleiche Datei)
        self_update update
        cred_migrate   # Zugänge von /root/ghostnode-zugaenge.txt nach $CRED (nur root, 0600)
        voice_secrets_ensure   # Voice 2.0: fehlende Schlüssel erzeugen (vorhandene bleiben)
        want web && upd_run_webseite   # Block „gn-update“: Code holen, Rechte, OPcache, Lizenz-Schlüssel, Voice-Werte
        want web && setup_pma       # phpMyAdmin: feste Version, geprüft; nur mit MariaDB/MySQL
        want web && { upk_web_setup || warn "Freigabe-Seite nicht eingerichtet – Details: $0 freigabe"; }   # ⬆️ https://freigabe.<domain> (statisch, Update-Freigabe per Passkey)
        want web && { upl_web_setup || warn "GhostDrop nicht eingerichtet – Details: $0 check"; }   # 📤 https://up.<domain> (statisch, Bilder der Webseite)
        want web && ig_configured && { ig_update || warn "Instagram-Modul: nicht aktualisiert – Details: $0 instagram status"; }   # 9.6: nur wenn eingerichtet (Deploy-Key + Quelle)
        want web && fd_enabled && { fd_update || warn "F-Droid-Paketquelle: nicht (vollständig) aktualisiert – Details: $0 fdroid status"; }   # 9.6: nur wenn eingerichtet (ghostnode fdroid init)
        want web && [ "$RUN_MODE" = systemd ] && vchk_auto   # 🎥 Video-Hilfe der 18+-Prüfung: feste Pakete/Modelle, gehärteter Dienst (abgewählt mit „videocheck aus“ → bleibt aus)
        want web && [ "$RUN_MODE" = systemd ] && { gh_auto || true; }   # 🎮 Game Hub: Zeitplan erneuern (abgewählt mit „gamehub aus“ → bleibt aus); erster Import wird angefordert
        want web && [ "$RUN_MODE" = systemd ] && { mv_auto || true; }   # 🎬 GhostMovie: Zeitplan erneuern (abgewählt mit „movie aus“ → bleibt aus); ohne Zugang nur ein Hinweis – bricht nie ab
        sa_installed && { sa_update || warn "GhostSocial API: nicht aktualisiert – Details: $0 socialapi status"; }   # nur wenn eingerichtet (ghostnode socialapi install)
        mcp_installed && { mcp_update || warn "MCP-Server: nicht aktualisiert – Details: $0 mcp status"; }   # nur wenn eingerichtet (ghostnode mcp install)
        { want web || want db; } && { tune_server || warn "Feinabstimmung übersprungen (PHP-FPM/Datenbank unverändert)."; }   # PHP-FPM + MariaDB nach Kernen/RAM
        want web && { nginx_h2_migrate || warn "nginx: HTTP/2 nicht nachgezogen (Server-Blöcke unverändert)."; }   # ⚡ HTTP/2 in vorhandenen Blöcken (idempotent, nginx -t + Rückbau)
        want web && { nginx_upgrade_migrate || warn "nginx: Upgrade-Kopfzeile nicht nachgezogen (Server-Blöcke unverändert)."; }   # HTTP/2: „Upgrade: h2c“ von Apache ausblenden (sonst leere Antworten)
        want web && { nginx_con_migrate || warn "nginx: Weiterleitung /con.php nicht nachgezogen (Server-Blöcke unverändert)."; }   # alte Adresse con.php → conplan.php (Windows-Dateiname)
        want web && { nginx_data_migrate || warn "nginx: Sperre für /data/ nicht nachgezogen (Server-Blöcke unverändert)."; }   # data/ nie ausliefern (Verteidigung in der Tiefe)
        tempo_server || warn "Speedboost nicht (vollständig) angewendet – Details: $0 tempo status"   # ⚡ eingeschaltete Punkte erneut anwenden (idempotent); setzt auch den OPcache zurück, wenn neue PHP-Dateien da sind
        want web && { dpkg -s fonts-dejavu-core >/dev/null 2>&1 || apt-get install -y -qq fonts-dejavu-core >/dev/null 2>&1 || true; }   # Schrift für Poster-Platzhalter
        want web && [ "$RUN_MODE" = systemd ] && setup_live
        want hr  && setup_hr
        want bot && setup_bot
        want voice && voice_update   # Voice 2.0: Ice-Einstellungen + Authenticator (mumble-server nur bei Änderung neu starten)
        want voice && vw_installed && { vw_update || warn "Sprachraum im Browser: nicht aktualisiert – Details: $0 voice web status"; }   # 🎙 nur wenn eingerichtet (ghostnode voice web install)
        want web && [ "$RUN_MODE" = systemd ] && { gch_auto || true; }   # 💬 Browser-Chat: nginx-Block und Dateiliste nachziehen (ohne DNS nur ein Hinweis) – bricht nie ab
        want web && [ "$RUN_MODE" = systemd ] && { lnk_auto || true; }   # 🔗 GhostLinks: Kurz-Domain nachziehen (nur wenn eingerichtet) – bricht nie ab
        want web && { lb_web_sync || true; }   # 🏷 GhostLabels: Werte der Webseite erhalten
        want web && [ "$RUN_MODE" = systemd ] && { ms_auto || true; }   # ✉️ Mail-Startseiten nachziehen (nur eingeschaltete)
        want web && [ "$RUN_MODE" = systemd ] && { lo_auto || true; }   # eigene Domain der persönlichen Seite nachziehen (nur eingeschaltet)
        want cron && setup_cron   # Wächter/Backup/Auto-Update mit dem neuesten Stand
        [ -f "$SP_CONF" ] && { ( sp_refresh ) || warn "Zusatzspeicher: Dienst-Dateien nicht aktualisiert – Details: $0 speicher status"; }   # 🗄 nur wenn eingerichtet
        want fw   && setup_firewall   # nur hinzufügen, nie zurücksetzen; fail2ban mit passender Protokollquelle
        weblog_rotation || true   # nginx-Protokolle mit IP-Adressen: 14 Tage (Block „gn-weblogs“)
        scripts_sync || true          # eigene Skripte aus server/scripts
        { want web && want postfach; } && { setup_postbox || warn "Postfach: nicht eingerichtet – Details: $0 postfach status"; }   # 9.6: internes Postfach (vor Panel/Mastodon)
        { want web && want postfach && declare -F mp_update >/dev/null; } && { mp_update || true; }   # 9.6: Mail-Programme/Webmail – nur, wenn eingeschaltet (feste Roundcube-Version)
        if pel_installed; then ( pel_install ) || warn "Gameserver-Panel: Update übersprungen/fehlgeschlagen – Details: $0 pelican install"; fi   # nur wenn eingerichtet: feste Versionen, Backup vor Updates (eigene Subshell: Fehler stoppen das übrige Update nicht)
        if mstdn_installed; then ( mstdn_install ) || warn "Mastodon: Update übersprungen/fehlgeschlagen – Details: $0 mastodon install"; fi   # nur wenn eingerichtet: feste Abbilder, Backup vor Versionswechsel
        if docs_installed; then ( docs_install ) || warn "GhostPad (CryptPad): Update übersprungen/fehlgeschlagen – Details: $0 docs status"; fi   # nur wenn eingerichtet: feste Version + Commit, Backup vor Versionswechsel
        if nc_installed; then ( nc_install ) || warn "Nextcloud: Update übersprungen/fehlgeschlagen – Details: $0 nextcloud status"; fi
        if pxf_installed; then ( pxf_install "${UPD_STAND:-pflege}" ) || warn "Pixelfed: Update/Pflege fehlgeschlagen – Details: $0 pixelfed status"; fi   # 📸 nur Einstellungen/Dienste – den Pixelfed-Stand wechselt nur „ghostnode pixelfed update“   # nur wenn eingerichtet: feste Abbilder, Backup + Sicherungspunkt + Rücknahme
        if mx_installed; then ( mx_install "${UPD_STAND:-pflege}" ) || warn "GhostChat: Update/Pflege fehlgeschlagen – Details: $0 matrix status"; fi   # 💬 nur Einstellungen/Dienste – den Stand wechselt nur „ghostnode matrix update“
        if dr_installed; then dr_run pxf_install "${UPD_STAND:-pflege}" || warn "Darkroom: Update/Pflege fehlgeschlagen – Details: $0 darkroom status"; fi   # 🔞 nur Einstellungen/Dienste/Tor – Stand wechselt nur „ghostnode darkroom update“
        if push_installed; then ( push_install ) || warn "GhostPush: Update übersprungen/fehlgeschlagen – Details: $0 push status"; fi   # 🔔 nur wenn eingerichtet: feste, geprüfte Version
        if sky_installed; then ( sky_install ) || warn "GhostSky: Update übersprungen/fehlgeschlagen – Details: $0 sky status"; fi   # 🌤 nur wenn eingerichtet: festes Abbild (Version + Digest), Sicherung vor dem Versionswechsel
        if lb_installed; then ( lb_update ) || warn "GhostLabels: Update übersprungen/fehlgeschlagen – Details: $0 labels status"; fi   # 🏷 nur wenn eingerichtet (nach GhostSky und der Webseite)
        if ghc_installed; then ( ghc_install ) || warn "GhostCode: Update übersprungen/fehlgeschlagen – Details: $0 code status"; fi   # 🗃️ nur wenn eingerichtet: feste, geprüfte Version; ein Fehler stoppt das Gesamtupdate nie
        if glive_installed; then ( glive_install ) || warn "GhostLive: Update übersprungen/fehlgeschlagen – Details: $0 ghostlive status"; fi   # 🔴 nur wenn eingerichtet; Not-Stopp bleibt, ein Fehler stoppt das Gesamtupdate nie
        if search_installed; then ( search_install ) || warn "GhostSearch: Update übersprungen/fehlgeschlagen – Details: $0 search status"; fi   # 🔍 nur wenn eingerichtet: fester Commit, Rückweg auf die vorige Version
        if gtr_installed; then ( gtr_install ) || warn "GhostTranslate: Update übersprungen/fehlgeschlagen – Details: $0 translate status"; fi   # 🌍 nur wenn eingerichtet: feste, geprüfte Version; ein Fehler stoppt das Gesamtupdate nie
        if mtg_installed; then ( mtg_install ) || warn "Telegram-Medien: Update übersprungen/fehlgeschlagen – Details: $0 medien-telegram status"; fi   # nur wenn eingerichtet: feste, geprüfte Version
        if gtts_installed; then ( gtts_install ) || warn "GhostTTS: Update übersprungen/fehlgeschlagen – Details: $0 tts status"; fi   # 🔊 nur wenn eingerichtet: feste, geprüfte Version
        if nit_installed; then ( nit_install ) || warn "Eigene Nitter-Instanz: Update übersprungen/fehlgeschlagen – Details: $0 nitter status"; fi   # nur wenn eingerichtet: feste Abbilder (Tag + Digest)
        if mcow_installed; then ( mcow_install ) || warn "Mailcow: Update übersprungen/fehlgeschlagen – Details: $0 mailcow install"; fi
        ( zug_dbr_cleanup ) || true   # Datenbank-Root auf Zeit: abgelaufen → weg (zusätzlich zum Timer)
        if dns_installed; then ( dns_update ) || warn "DNS (Knot): Einstellungen nicht aktualisiert – Details: $0 dns status"; fi   # eigene Nameserver: knot.conf, Backup-Hook (idempotent)
        if zd_enabled; then ( zd_update ) || warn "Zweit-Domain: nicht aktualisiert – Details: $0 zweitdomain status"; fi   # nur wenn eingeschaltet (ghostnode zweitdomain an DOMAIN): nur bei passendem DNS; nginx, Zertifikat, Mastodon, PHP-Umgebung
        if syl_installed; then ( syl_install ) || warn "Sylvan Club: Update übersprungen/fehlgeschlagen – Details: $0 sylvan status"; fi   # nur wenn eingerichtet: Pool, nginx (neue Anwendungen), Zertifikat   # nur wenn eingerichtet: fester Tag + Commit, Backup vor Versionswechsel, Stufe bleibt
        want fw && { ( if pel_installed; then pel_load; fi; fw_sync ) || warn "Firewall: eigene Regeln nicht vollständig angewendet – Details: $0 firewall status"; }   # 9.8: firewall.rules + Pelican-Ports (ufw + Docker-Kette)
        want web && lip_auto   # 🔐 Login-IP (nur wenn eingeschaltet): nginx-Blöcke neu, ufw-Regeln wieder ganz oben, Docker-Regel – nach der Firewall
        vpn_auto   # 🛡 GhostVPN (nur wenn eingerichtet): ufw-Regel, Skripte, Einheiten, Stand für die Webseite – nach der Firewall
        dsk_auto   # 🖥 GhostDesktop (nur wenn eingerichtet): xrdp-Einstellungen neu anwenden, nie neu installieren – nach GhostVPN
        ma_auto    # 🖼 Medien-Ablage: Timer + Liste vergebener Sub-Accounts nachziehen
        skys_auto   # Bluesky-Sicherung der Besitzerin: Ordner, Timer, Backup-Haken (ohne eingetragenes Konto tut sie nichts)
        mbx_auto   # 🖼 Medien-Galerie aus der Storage Box: Timer nachziehen
        vdl_auto   # ⬇ Video-Downloader: yt-dlp + Timer nachziehen
        adl_auto   # ⬇ geschützte Downloads: Zeitplan + Abruf (ohne Schlüssel passiert nichts)
        ld_auto   # 🚨 aktiver Lockdown: nie still aufheben – Regeln wieder ganz oben, nichts öffnen (nach allen Firewall-Schritten)
        motd_auto   # 🪧 Anmeldebild aktuell halten (idempotent; abgewählt → bleibt aus)
        install_cli
        zs_ok
        check_all ;;
    bot)   # nur der Discord-Bot: Code holen (Git oder Release-ZIP), Einstellungen schreiben, neu starten, prüfen
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        if [ "${ARGS[0]:-}" = heimserver ]; then   # nur Einstellung + Neustart, kein Selbst-Update/Code-Abruf
            want bot || die "Der Bot ist auf diesem Server abgeschaltet (--skip=bot / Rolle)."
            cmd_bot_heim; [ "${FAILS:-0}" -eq 0 ] || exit 1
        elif [ "${ARGS[0]:-}" = raeume ]; then   # Recht des Bot-Kontos in GhostChat (Block „gn-matrix“)
            want bot || die "Der Bot ist auf diesem Server abgeschaltet (--skip=bot / Rolle)."
            declare -F cmd_bot_raeume >/dev/null || die "Modul 71-matrix.sh fehlt (ghostnode update)."
            cmd_bot_raeume; [ "${FAILS:-0}" -eq 0 ] || exit 1
        else
            self_update bot
            want bot || die "Der Bot ist auf diesem Server abgeschaltet (--skip=bot / Rolle)."
            setup_bot
            [ "${FAILS:-0}" -eq 0 ] && ok "Fertig. Dashboard: https://$BOT_HOST" || exit 1
        fi ;;
    certs)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        [ -n "${LE_EMAIL:-}" ] || { YES=0; ask LE_EMAIL "E-Mail für Let's Encrypt" ""; save_kv "$CONF" "${CONF_VARS[@]}"; }
        NO_TLS=0; setup_tls
        if declare -F nc_office_certs >/dev/null; then nc_office_certs || true; fi   # ☁️ Nextcloud Office: office.<domain> nur, wenn „nextcloud office an“ gilt (eigenes Zertifikat, Block gn-nextcloud)
        check_all || true ;;
    bungie)
        # nur die drei Bungie-Werte für D2 Nexus (Anmeldung, Chat, Webseite) – Eingabe unsichtbar
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
        echo "Bungie-App für D2 Nexus (bungie.net/en/Application) – Enter = Wert behalten"
        for v in GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET; do
            case $v in GN_BUNGIE_KEY) lbl="API-Key";; GN_BUNGIE_CLIENT_ID) lbl="OAuth client_id";; *) lbl="OAuth client_secret (nur bei „Confidential“, sonst Enter)";; esac
            [ -n "${!v:-}" ] && st="gesetzt" || st="leer"
            if [ "$v" = GN_BUNGIE_CLIENT_ID ]; then read -r -p "  $lbl ($st): " nv; else read -r -s -p "  $lbl ($st, unsichtbar): " nv; echo; fi
            nv=$(printf '%s' "$nv" | tr -d '[:space:]')
            [ -n "$nv" ] && printf -v "$v" '%s' "$nv"
        done
        [[ "${GN_BUNGIE_KEY:-}" =~ ^[A-Fa-f0-9]{32}$ ]] || warn "Der API-Key hat normalerweise 32 Zeichen (0-9, a-f) – bitte prüfen."
        [[ "${GN_BUNGIE_CLIENT_ID:-}" =~ ^[0-9]+$ ]] || warn "Die client_id ist eine Zahl – bitte prüfen."
        if [ -z "${GN_BUNGIE_CLIENT_SECRET:-}" ]; then warn "Kein client_secret: geht mit einer Bungie-App vom Typ „Public“ – dann aber stündlich neu anmelden. Besser: Typ „Confidential“, dann erscheint das Secret."
        elif [ "${#GN_BUNGIE_CLIENT_SECRET}" -lt 16 ]; then warn "Das client_secret ist zu kurz – bitte prüfen."; fi
        save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
        want web && setup_web
        c=$(curl --noproxy '*' -sk --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code}' -X POST -H 'X-D2-Client: 0' -d '{}' "https://$DOMAIN/d2auth.php" || true)
        case "${c:-000}" in 403) ok "D2-Nexus-Anmeldung ist eingerichtet – in der App jetzt „Mit Bungie anmelden“.";; 503) warn "Es fehlt noch ein Wert – $0 bungie erneut ausführen.";; *) warn "Prüfung ergab HTTP ${c:-000} – Webseite erreichbar?";; esac ;;
    secrets)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        for v in HYPERATE_API_KEY DISCORD_TOKEN DISCORD_APP_ID DISCORD_GUILD_ID RELEASE_CHANNEL_ID DISCORD_CLIENT_SECRET GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET STATUS_WEBHOOK GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET GN_KOFI_TOKEN GN_GIST_TOKEN SMTP_HOST SMTP_PORT SMTP_USER SMTP_PASS SMTP_FROM GN_BOT_MATRIX_HS GN_BOT_MATRIX_TOKEN GN_BOT_MATRIX_ROOMS GN_BOT_TELEGRAM_TOKEN GN_BOT_TELEGRAM_CHATS GN_BOT_TELEGRAM_CHATS18 GN_TELEGRAM_LOGIN_TOKEN GN_TELEGRAM_LOGIN_BOT; do
            [ -n "${!v:-}" ] && echo "  $v: gesetzt (Enter = behalten, - = löschen)" || echo "  $v: leer"
            if [ -t 0 ]; then read -r -s -p "  neuer Wert für $v: " nv; echo; [ "$nv" = "-" ] && printf -v "$v" '%s' "" || { [ -n "$nv" ] && printf -v "$v" '%s' "$nv"; }; fi
        done
        save_kv "$SECRETS" "${SECRET_VARS[@]}"
        want mail && setup_mail; want web && setup_web; want hr && setup_hr; want bot && setup_bot
        { want web && want postfach && pf_enabled; } && { setup_postbox || true; }   # 9.6: neues SMTP-Konto auch für das Postfach (Mails nach außen)
        check_all || true ;;
    check)  [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; zs_hinweis; check_all || exit 1 ;;
    migrate) cmd_migrate ;;
    crons) cmd_crons ;;
    bericht|report) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; zs_hinweis; cmd_bericht ;;
    usedb) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_usedb ;;
    login)   # Notfall-Zugang zur Webseite über SSH (Sperre aufheben, Passwort, Zwei-Faktor)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."
        [ -f "$WEB_DIR/tools/login.php" ] || { gn_git_update "$WEB_DIR" || true; }
        [ -f "$WEB_DIR/tools/login.php" ] || die "tools/login.php fehlt – zuerst: $0 update"
        runuser -u "$APP_USER" -- php "$WEB_DIR/tools/login.php" "${ARGS[@]}" || exit $? ;;
    olddb)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        if [ -z "${OLD_DB_HOST:-}" ] || [[ " ${ARGS[*]} " == *" --neu "* ]]; then
            YES=0; OLD_DB_HOST=""; ask OLD_DB_HOST "Adresse der alten MySQL" ""; ask OLD_DB_PORT "Port" "3306"; ask OLD_DB_NAME "Datenbank" ""; ask OLD_DB_USER "Benutzer" ""
            OLD_DB_PASS=""; ask OLD_DB_PASS "Passwort" "" s
            save_kv "$CONF" "${CONF_VARS[@]}"; save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
        fi
        [[ " ${ARGS[*]} " == *" --force "* ]] && rm -f /var/lib/ghostnode/old-db-imported
        setup_olddb; want cron && setup_cron ;;
    backup) case "${ARGS[0]:-}" in
                einstellen|settings) [ -f "$CONF" ] || wng_installed || die "Noch nicht eingerichtet – zuerst: $0 install"; bk_settings; exit 0 ;;
                pruefen|prüfen|verify) bkv=0; bk_verify || bkv=$?; exit "$bkv" ;;
                aufraeumen|aufräumen) [ -f "$CONF" ] || wng_installed || die "Noch nicht eingerichtet – zuerst: $0 install"; cloud_local_manual; exit 0 ;;
                test) bkv=0; if [ "${ARGS[1]:-}" = status ]; then bk_rt_status || bkv=$?; else [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; bk_test || bkv=$?; fi; exit "$bkv" ;;
                nachloeschen|nachlöschen) bkv=0; bk_nachloeschen || bkv=$?; exit "$bkv" ;;
                loeschprotokoll) bkv=0; bk_lp_abgleich || bkv=$?; exit "$bkv" ;;   # nur Abgleich (tägliches Backup)
                ''|--yes|-y) ;; *) die "Aufruf: ghostnode backup [einstellen [--tage=N] [--zeit=HH:MM] [--nur-cloud=an|aus] [--groesse=ok]|pruefen|aufraeumen [--ja]|test [DATEI]|nachloeschen]" ;;
            esac
            [ -x /usr/local/sbin/ghostnode-backup ] || die "Backup nicht eingerichtet."; brc=0; /usr/local/sbin/ghostnode-backup || brc=$?
            case $brc in 0) ok "Backup: $(ls -t /var/backups/ghostnode/ghostnode-* | head -1)" ;;
                3) warn "Backup gespeichert ($(ls -t /var/backups/ghostnode/ghostnode-* | head -1)) – nur die SQLite-Kopie der Webseiten-Datenbank fehlt (Grund oben)." ;;
                4) die "Backup gespeichert ($(ls -t /var/backups/ghostnode/ghostnode-* | head -1)), aber unvollständig – unsichere Datei ausgelassen oder Teil-Backup (backup.d) fehlgeschlagen (Grund oben). Rechte korrigieren, dann erneut: ghostnode backup" ;;
                *) die "Backup fehlgeschlagen (Code $brc) – Grund steht oben." ;; esac ;;
    scriptload) self_update scriptload; scripts_sync ;;
    scripts) cmd_scripts ;;
    script) n=${ARGS[0]:-}; [ -n "$n" ] || die "Aufruf: ghostnode script NAME [Argumente]"; [ -x "$SCRIPTS_DST/$n" ] || n=$(cd "$SCRIPTS_DST" 2>/dev/null && ls | grep -m1 "^${n}\\." || true)
        [ -n "$n" ] && [ -x "$SCRIPTS_DST/$n" ] || die "Skript nicht gefunden: ${ARGS[0]} (Liste: ghostnode scripts)"; exec "$SCRIPTS_DST/$n" "${ARGS[@]:1}" ;;
    sshkey|ssh-key|ssh) cmd_sshkey ;;
    agent-2fa|agent2fa) cmd_agent_2fa ;;
    rootadmin|superuser|superusers) cmd_superuser ;;   # rootadmin = Hauptname, superuser = Alias (alter Name)
    superadmin|superadmins) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_superadmin ;;   # 👑 Rolle SuperAdmin (Block „gn-superuser“), ohne 2FA
    admin-geraet|admin-geraete|admin-device) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_admin_geraet ;;   # Admin-App: Geräte (Block „gn-admindev“)
    freigabe|freigaben) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_freigabe ;;   # 🔐 Freigabe-Geräte (Block „gn-freigabe“), nur Terminal
    sso) sso_cmd ;;
    avatare|avatar|profilbilder) avs_cmd "${ARGS[0]:-status}" ;;   # 9.6: Profilbilder → Mastodon/Panel (Block „gn-avatar“)
    bann|banne) bann_cmd "${ARGS[0]:-status}" ;;   # 9.6: GhostNode-Bann → Mastodon (Block „gn-bann“)
    konto-dienste) kdl_cmd "${ARGS[0]:-status}" "${ARGS[@]:1}" ;;   # Kontolöschung in den Diensten (Block „gn-kontodienste“)
    pma|phpmyadmin) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_pma; [ "${FAILS:-0}" -eq 0 ] || exit 1 ;;
    pelican|panel) cmd_pelican ;;
    wings|wing|knoten) cmd_wings ;;   # 🎮 zweiter Knoten „nur Wings“ (Block „gn-wings“)
    mastodon|social) cmd_mastodon ;;
    docs|dokumente|cryptpad) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_docs ;;   # 📝 Dokumente: CryptPad (Block „gn-docs“)
    nextcloud|nc) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_nextcloud ;;   # ☁️ Nextcloud (Block „gn-nextcloud“)
    pixelfed|pixel) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_pixelfed ;;   # 📸 Pixelfed (Block „gn-pixelfed“)
    darkroom) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_darkroom ;;   # 🔞 Darkroom: zweite Pixelfed-Instanz hinter dem Tor (Block „gn-darkroom“)
    matrix|chat|ghostchat) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_matrix ;;   # 💬 GhostChat: Matrix (Block „gn-matrix“)
    cloud) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_cloud ;;
    medien-ablage) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_medien_ablage ;;   # 🖼 Medien „In meinen Speicher“ (Block „gn-medienablage“)
    medien-box) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_medien_box ;;   # 🖼 Medien-Galerie aus der Storage Box (Block „gn-medienbox“)
    medien-telegram) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_medien_telegram ;;   # Telegram-Medien, nur lesen (Block „gn-tgmedien“)
    video-dl) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_video_dl ;;   # ⬇ Video-Downloader (Block „gn-videodl“)
    admindl) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_admindl ;;   # ⬇ geschützte Downloads (Block „gn-admindl“)
    speicher|zusatzspeicher) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_speicher ;;   # 🗄 Zusatzspeicher (Block „gn-speicher“)
    versionen|versions) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_versionen ;;   # Block „gn-versionen“
    postfach|mailbox) cmd_postfach ;;
    mailcow) cmd_mailcow ;;
    loona) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite ist auf diesem Server abgewählt (--skip=web / Rolle)."; cmd_loona ;;   # Block „gn-loona“
    sylvan|sylvanclub|woltlab|forum) cmd_sylvan ;;
    zugang|zugaenge|notzugang) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_zugang ;;   # Notzugang (Block „gn-zugang“): nur SSH-Schlüssel-Sitzung   # Sylvan Club: WoltLab-Forum auf der alten Projekt-Domain (Block „gn-sylvan“)
    mail|mailserver) cmd_mail ;;
    dns|nameserver) cmd_dns ;;   # eigene Nameserver ns1/ns2 (Block „gn-dns“) – „sekundaer …“ läuft auch ohne GhostNode-Installation
    zweitdomain|zweit-domain|altdomain) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_zweitdomain; [ "${FAILS:-0}" -eq 0 ] || exit 1 ;;   # 🌐 dauerhafte Zweit-Domain (Block „gn-zweitdomain“)
    firewall|fw) cmd_firewall ;;
    fdroid|f-droid) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_fdroid ;;
    socialapi|social-api|webcache) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_socialapi ;;
    tempo) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_tempo ;;   # ⚡ Speedboost (Block „gn-tempo“)
    nitter) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_nitter ;;   # 🐦 eigene Nitter-Instanz (Block „gn-nitter“), Grauzone, nur Besitzerin
    mcp) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_mcp ;;
    links|ghostlinks) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite ist auf diesem Server abgewählt (--skip=web / Rolle)."; cmd_links ;;   # 🔗 GhostLinks (Block „gn-links“)
    gchat) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite ist auf diesem Server abgewählt (--skip=web / Rolle)."; cmd_gchat ;;   # 💬 Browser-Chat (Block „gn-gchat“)
    push) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_push ;;   # 🔔 GhostPush (Block „gn-push“)
    sky) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_sky ;;   # 🌤 GhostSky (Block „gn-sky“)
    labels) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_labels ;;   # 🏷 GhostLabels (Block „gn-labels“)
    search) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_search ;;   # 🔍 GhostSearch (Block „gn-search“)
    code) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_code ;;   # 🗃️ GhostCode (Block „gn-code“)
    ghostlive) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_ghostlive ;;   # 🔴 GhostLive (Block „gn-ghostlive“)
    translate) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_translate ;;   # 🌍 GhostTranslate (Block „gn-translate“)
    tts) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_tts ;;   # 🔊 GhostTTS (Block „gn-tts“)
    voice|ghostvoice) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want voice || die "Voice ist auf diesem Server abgewählt (--skip=voice / Rolle)."; cmd_voice ;;   # 🎙 Sprachraum im Browser (Block „gn-voiceweb“)   # MCP-Server für den Obsidian-Vault (Block „gn-mcp“)
    instagram|insta) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_instagram ;;
    musik-login) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_musik_login ;;
    motd|anmeldebild) cmd_motd ;;   # 🪧 GhostNode-Anmeldebild statt Ubuntu-Werbung (Block „gn-motd“)
    loginip|login-ip) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_loginip ;;   # 🔐 Login-IP (Block „gn-loginip“)
    lockdown) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_lockdown ;;   # 🚨 Lockdown (Block „gn-lockdown“)
    desktop|ghostdesktop) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_desktop ;;   # 🖥 GhostDesktop (Block „gn-desktop“)
    vpn|ghostvpn) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_vpn ;;   # 🛡 GhostVPN (Block „gn-vpn“)
    gamehub|spiele) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_gamehub ;;   # 🎮 Game Hub (Block „gn-gamehub“)
    movie|film) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_movie ;;   # 🎬 GhostMovie (Block „gn-movie“)
    videocheck|video-hilfe) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_videocheck ;;   # 🎥 Video-Hilfe (Block „gn-videocheck“)
    cli) install_cli; ok "Befehl angelegt: ghostnode → $(readlink -f "$0")"; echo "  Tab-Vervollständigung gilt ab der nächsten Anmeldung (oder sofort: source /etc/bash_completion.d/ghostnode)." ;;
    *) die "Unbekannter Befehl: $CMD – Hilfe: ghostnode help" ;;
esac
