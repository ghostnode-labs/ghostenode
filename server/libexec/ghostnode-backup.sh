#!/bin/bash
# Server-Backup: (Webseite: Datenbank, data/, uploads/), Bot-Daten, Mumble, Einstellungen – 14 Tage aufbewahrt
# Pterodactyl-Server (Eggs) sichert das Panel selbst (Server → Backups).
set -euo pipefail
umask 077
# Rückgabecodes (Übersicht, Einzelheiten am Ende): 0 = ok · 3 = gespeichert, nur die SQLite-Kopie der Webseite fehlt · 4 = gespeichert, aber unvollständig (unsichere Datei / Hook-Fehler)
# · 5 = NICHT gestartet: zu wenig freier Platz auf dem Backup-Datenträger (mindestens max(2 × letztes Archiv, 2 GB); nichts verändert) · 75 = läuft schon (eigene Sperre, nichts getan)
# · 2 = Archiv nicht geschrieben (Platte voll?), kein neues Backup · sonst = Abbruch (z. B. tar ab 2)
# S2: Dateien, die dieses Programm als root lädt (backup.d-Hooks) oder als Einstellung nimmt (age-Empfänger, backup.conf), nur
# verwenden, wenn sie, ihr Ordner, das Link-Ziel und dessen Ordner root gehören und weder Gruppe noch Andere sie ändern können – gleiche
# Regel wie conf_source_ok in ghostnode-root.sh (dieses Programm ist eigenständig installiert und lädt den Einstieg nicht). Sonst: laut
# melden, nur diese Datei auslassen – das Backup selbst läuft weiter (Rückgabe 4 = gespeichert, aber unvollständig; nie ganz ausfallen).
GN_UNSICHER=
gn_vertraut() {   # gn_vertraut DATEI ZWECK → 0 = darf verwendet werden; sonst Warnung, Eintrag in GN_UNSICHER, Rückgabe 1
    local f=$1 me x o m r why=
    me=$(id -u); r=$(readlink -f -- "$f" 2>/dev/null) || r=
    [ -n "$r" ] || why="Ziel nicht auflösbar"
    for x in "$f" "$(dirname -- "$f")" ${r:+"$r" "$(dirname -- "$r")"}; do
        [ -z "$why" ] || break
        if ! o=$(stat -L -c '%u' -- "$x" 2>/dev/null) || ! m=$(stat -L -c '%a' -- "$x" 2>/dev/null) || [[ ! $m =~ ^[0-7]{3,4}$ ]]; then why="$x nicht prüfbar"
        elif { [ "$o" != 0 ] && [ "$o" != "$me" ]; } || (( 8#$m & 8#022 )); then why="$x gehört uid $o, Rechte $m – nur root darf ändern: chown root \"$x\"; chmod go-w \"$x\""; fi
    done
    [ -n "$why" ] || [ -f "$r" ] || why="keine normale Datei"
    [ -n "$why" ] || return 0
    echo "WARNUNG: Unsichere Datei $f ($2) – wird nicht verwendet: $why" >&2
    GN_UNSICHER="${GN_UNSICHER:+$GN_UNSICHER, }$f"
    return 1
}
# Arbeitsordner (Vorfall 21.12.2026): auf dem Backup-Datenträger statt in /tmp – /tmp ist dort ein tmpfs (RAM); abgebrochene Läufe haben es mit mehreren GB
# gefüllt, danach scheiterten mysqldump/gzip/MariaDB. W = Teile des Archivs (root, 0700) in $D/.arbeit.*; S = Übergabeordner für den Web-Benutzer
# (SQLite-Export) in ${D}-arbeit/.arbeit.* (Ordner 0711: der Web-Benutzer darf hindurch, aber nichts auflisten; $D selbst bleibt 0700).
# Der trap räumt beides bei Ende, Fehler, HUP, INT und TERM weg – ohne den Rückgabecode zu ändern; Reste älter als 1 Tag räumt der nächste Lauf.
# Gelöscht wird im trap nur, was genau nach $D/.arbeit.* bzw. $DW/.arbeit.* aussieht (nie ein leerer oder fremder Pfad).
D=/var/backups/ghostnode; T=$(date +%Y-%m-%d_%H%M); W=; S=; GN_TEILE=(); DW=${D}-arbeit
# Laufstand für die Zentrale: „laeuft“ → „archiv“ (Archiv liegt, Hochladen/Aufräumen folgt) → „fertig“ bzw. „abgebrochen“. Bleibt „laeuft“/„archiv“
# ohne lebenden Prozess stehen (hart beendet, Neustart), ist der Lauf nicht zu Ende gekommen. Gilt für jeden Aufruf (Cron, Zentrale, von Hand).
GN_LAUF=/var/lib/ghostnode/backup-lauf.status; GN_LAUF_AKTIV=0; GN_LAUF_START=0; GN_LAUF_DATEI=
gn_lauf() {   # gn_lauf STAND [CODE] – Fehler beim Schreiben ändern nie das Backup
    [ -d "${GN_LAUF%/*}" ] || mkdir -p "${GN_LAUF%/*}" 2>/dev/null || return 0
    { printf 'time=%s\nstart=%s\nstate=%s\nrc=%s\npid=%s\nfile=%s\n' "$(date +%s)" "$GN_LAUF_START" "$1" "${2:-}" "$$" "$GN_LAUF_DATEI" > "$GN_LAUF.tmp" \
        && chmod 640 "$GN_LAUF.tmp" && mv -f "$GN_LAUF.tmp" "$GN_LAUF"; } 2>/dev/null || true
}
gn_aufraeumen() {
    local rc=$?
    if [ "$GN_LAUF_AKTIV" = 1 ]; then GN_LAUF_AKTIV=0   # „gespeichert“ (0, 3, 4) gibt es nur mit Archiv – sonst wurde der Lauf abgebrochen
        if [ "$rc" -ge 128 ] || { [ -z "$GN_LAUF_DATEI" ] && case "$rc" in 0|3|4) true ;; *) false ;; esac; }; then gn_lauf abgebrochen "$rc"; else gn_lauf fertig "$rc"; fi; fi
    case "$W" in "$D"/.arbeit.?*) rm -rf -- "$W" 2>/dev/null || true ;; esac
    case "$S" in "$DW"/.arbeit.?*) rm -rf -- "$S" 2>/dev/null || true ;; esac
    local f; for f in ${GN_TEILE[@]+"${GN_TEILE[@]}"}; do   # halbes Archiv dieses Laufs (nur ghostnode-*.tmp in $D)
        case "$f" in "$D"/ghostnode-?*.tmp) rm -f -- "$f" 2>/dev/null || true ;; esac
    done
    return 0
}
trap gn_aufraeumen EXIT; trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM   # HUP: Verbindung weg bei einem Lauf von Hand
# Hochladen als eigene Sitzung (setsid) und mit „wait“: TERM/INT/HUP an das Backup beendet so auch timeout/rclone (eigene Prozessgruppen) – die Sperre wird frei
gn_stopp_sitzung() {   # gn_stopp_sitzung SITZUNG → alles darin beenden, nach 5 s hart
    local i; pkill -TERM -s "$1" 2>/dev/null || true
    for i in $(seq 1 25); do pgrep -s "$1" >/dev/null 2>&1 || return 0; sleep 0.2; done
    pkill -KILL -s "$1" 2>/dev/null || true
}
gn_hochladen() {   # gn_hochladen PROGRAMM ARGUMENTE… → dessen Rückgabe
    local p rc=0 s=
    if command -v setsid >/dev/null 2>&1; then s=setsid; fi
    $s "$@" & p=$!
    trap "gn_stopp_sitzung $p; exit 129" HUP; trap "gn_stopp_sitzung $p; exit 130" INT; trap "gn_stopp_sitzung $p; exit 143" TERM
    wait "$p" || rc=$?
    trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM
    return "$rc"
}
mkdir -p "$D"
# eigene Sperre: nie zwei Backups gleichzeitig (Rückgabe 75 = läuft schon, nichts getan)
exec 9>/run/ghostnode-backup.lock
flock -w 7200 9 || { echo "Backup läuft schon (Sperre /run/ghostnode-backup.lock) – nichts getan." >&2; exit 75; }
GN_LAUF_START=$(date +%s); GN_LAUF_AKTIV=1; gn_lauf laeuft
# Drosselung (Vorfall 25.12.2026: Server blieb während eines Backups am Tag stehen): niedrige Priorität und höchstens GN_BACKUP_MBS MB/s Schreiben
# (Vorgabe 80; 0 = ohne Grenze). Der laufende Prozess zieht dafür in einen eigenen systemd-Bereich um; MemoryHigh hält ungeschriebene Daten im RAM klein
# (sonst steht das Archiv noch minutenlang nicht auf der Platte). Klappt der Umzug nicht, läuft das Backup ohne Grenze weiter – nie ohne Backup.
gn_drossel() {   # gn_drossel MB/s → 0 = läuft im gedrosselten Bereich
    local pol i u=ghostnode-backup-$$
    [ -d /run/systemd/system ] && command -v busctl >/dev/null 2>&1 || return 1
    for pol in "OOMPolicy s continue" ""; do   # ältere systemd-Fassungen kennen OOMPolicy bei Bereichen nicht
        # shellcheck disable=SC2086   # $pol sind absichtlich mehrere Wörter
        timeout -k 5 40 busctl --timeout=30 --quiet call org.freedesktop.systemd1 /org/freedesktop/systemd1 org.freedesktop.systemd1.Manager StartTransientUnit 'ssa(sv)a(sa(sv))' \
            "$u.scope" fail $((6 + ${#pol} / 18)) PIDs au 1 $$ CollectMode s inactive-or-failed CPUWeight t 20 IOWeight t 20 MemoryHigh t 4294967296 \
            IOWriteBandwidthMax 'a(st)' 1 "$D" "$(($1 * 1000000))" $pol 0 >/dev/null 2>&1 </dev/null 9>&- || { u+=b; continue; }
        for i in 1 2 3 4 5 6 7 8 9 10; do if grep -q "/$u\.scope" "${GN_CGROUP:-/proc/$$/cgroup}" 2>/dev/null; then return 0; fi; sleep 0.2; done   # erst melden, wenn der Umzug wirklich da ist
        return 1
    done
    return 1
}
renice -n 15 -p $$ >/dev/null 2>&1 || true; ionice -c 2 -n 7 -p $$ >/dev/null 2>&1 || true
GN_MBS=${GN_BACKUP_MBS:-80}; [[ "$GN_MBS" =~ ^[0-9]{1,5}$ ]] || GN_MBS=80
if [ "$((10#$GN_MBS))" -gt 0 ] && [ "$D" = /var/backups/ghostnode ]; then
    if gn_drossel "$((10#$GN_MBS))"; then echo "Backup gedrosselt: höchstens $((10#$GN_MBS)) MB/s Schreiben"; else echo "Backup läuft ohne Schreib-Grenze (systemd-Bereich nicht möglich)"; fi
fi
find "$D" "$DW" -maxdepth 1 -type d -name '.arbeit.*' -mtime +0 -exec rm -rf -- {} + 2>/dev/null || true
find "$D" -maxdepth 1 -type f -name 'ghostnode-*.tmp' -mtime +0 -delete 2>/dev/null || true   # halbe Archive abgebrochener Läufe
# Reste der alten Fassung (mktemp -d in /tmp): nur tmp.*-Ordner älter als 1 Tag – root-eigene mit Backup-Teilen, web-eigene mit halber SQLite-Kopie (webseite/) – sonst nichts
{ find "${TMPDIR:-/tmp}" -maxdepth 1 -type d -name 'tmp.*' -uid 0 -mtime +0 2>/dev/null
  if id -u "@APP_USER@" >/dev/null 2>&1; then find "${TMPDIR:-/tmp}" -maxdepth 1 -type d -name 'tmp.*' -user "@APP_USER@" -mtime +0 2>/dev/null; fi; } | while IFS= read -r x; do
    if [ -L "$x" ]; then continue; fi
    if [ "$(stat -c %u -- "$x" 2>/dev/null)" = 0 ]; then
        if [ -e "$x/webseite-data.tar.gz" ] || [ -e "$x/datenbank.sql.gz" ] || [ -e "$x/einstellungen.tar.gz" ]; then rm -rf -- "$x"; fi
    elif [ -d "$x/webseite" ] && [ ! -L "$x/webseite" ]; then rm -rf -- "$x"; fi
done || true
# Platz prüfen: mindestens max(2 × letztes Archiv, 2 GB) frei – sonst klar abbrechen, bevor etwas angelegt wird (nicht prüfbar → weiter)
GN_BRAUCHT=2147483648
GN_LETZT=$(ls -t "$D"/ghostnode-*.tar "$D"/ghostnode-*.tar.age 2>/dev/null | head -n 1 || true)
if [ -n "$GN_LETZT" ]; then
    GN_G=$(stat -c %s -- "$GN_LETZT" 2>/dev/null || echo 0); [[ "$GN_G" =~ ^[0-9]{1,15}$ ]] || GN_G=0
    [ $((GN_G * 2)) -le "$GN_BRAUCHT" ] || GN_BRAUCHT=$((GN_G * 2))
fi
GN_UPLOADER=/usr/local/sbin/ghostnode-cloud-upload
gn_frei() {   # freie Bytes auf dem Backup-Datenträger, leer = nicht prüfbar
    local k; k=$(df -Pk "$D" 2>/dev/null | awk 'NR==2 {print $4}' || true)   # KiB als Text, gerechnet wird in bash (64 Bit)
    if [[ "$k" =~ ^[0-9]{1,15}$ ]]; then echo $((k * 1024)); fi
}
GN_FREI=$(gn_frei)
if [ -n "$GN_FREI" ] && [ "$GN_FREI" -lt "$GN_BRAUCHT" ] && [ -x "$GN_UPLOADER" ]; then
    # zu wenig Platz: unter der Sperre einmal hochladen und (bei „nur in der Cloud“) aufräumen, dann neu messen
    echo "Wenig Platz – zuerst hochladen und aufräumen ($GN_UPLOADER) …" >&2
    gn_hochladen "$GN_UPLOADER" --auto 0 || echo "WARNUNG: Cloud-Kopie vor dem Backup fehlgeschlagen." >&2
    GN_FREI=$(gn_frei)
fi
if [ -n "$GN_FREI" ] && [ "$GN_FREI" -lt "$GN_BRAUCHT" ]; then
    echo "FEHLER: Zu wenig freier Platz für das Backup auf dem Datenträger von $D: frei $((GN_FREI / 1048576)) MB, nötig mindestens $((GN_BRAUCHT / 1048576)) MB (2 × letztes Archiv, mindestens 2 GB). Nichts gesichert – Platz schaffen (ghostnode cloud jetzt, dann ghostnode backup aufraeumen; alte Backups; Docker-Cache: docker builder prune -af) und neu starten." >&2
    exit 5
fi
W=$(mktemp -d -p "$D" .arbeit.XXXXXX)
if [ "@WANT_WEB@" = 1 ]; then
    if [ "@DB_ENGINE@" = mariadb ]; then mysqldump --single-transaction --routines "@DB_NAME@" | gzip > "$W/datenbank.sql.gz"; fi
    # SQLite-Kopie der Webseiten-Datenbank (Besitzerin 2026-12-08, ersetzt den Spiegel in die alte MySQL, die es nicht mehr gibt):
    # „php tools/db.php export-sqlite“ als Web-Benutzer – liest den Zugang selbst aus data/config.php (kein Passwort auf der Kommandozeile),
    # schaltet nie um, prüft integrity_check + Zeilen je Tabelle. SQLite-Modus: VACUUM INTO (nie die lebende Datei). Landet unter
    # datenbank-sqlite/webseite im (verschlüsselten) Archiv und wird mit ihm aufbewahrt. Fehler: Backup läuft weiter, Rückgabe 3.
    # Notfall-Start der Webseite aus dieser Kopie: server/ROOTSERVER.md (Backups).
    install -d -m 0711 "$DW"; S=$(mktemp -d -p "$DW" .arbeit.XXXXXX); GN_SQ_LOG=$W/.sqlite.log; GN_SQ=1   # S: Arbeitsordner für den Web-Benutzer (W bleibt root-only)
    if ! grep -q "'export-sqlite'" "@WEB_DIR@/tools/db.php" 2>/dev/null; then echo "Webseite zu alt (tools/db.php ohne export-sqlite) – ghostnode update" > "$GN_SQ_LOG"
    elif chown "@APP_USER@" "$S" && ( cd / && runuser -u "@APP_USER@" -- php "@WEB_DIR@/tools/db.php" export-sqlite "$S/webseite" ) > "$GN_SQ_LOG" 2>&1 \
         && [ -d "$S/webseite/db" ] && [ ! -L "$S/webseite" ] && mkdir "$W/datenbank-sqlite" && mv "$S/webseite" "$W/datenbank-sqlite/webseite"; then GN_SQ=0; fi
    if [ "$GN_SQ" = 0 ]; then echo "SQLite-Kopie der Webseite: ok ($(tail -n 1 "$GN_SQ_LOG" | cut -c1-200))"
    else echo "SQLite-Kopie der Webseiten-Datenbank fehlgeschlagen: $(tail -n 3 "$GN_SQ_LOG" 2>/dev/null | tr '\n' ' ' | cut -c1-400)" >&2; SPIEGEL_FEHLER=3; fi
    rm -rf "$S" "$GN_SQ_LOG"; S=
    # Lösch-Protokoll (Konto-Nummer + Zeitpunkte) mit seiner Kopie außerhalb der Webseite abgleichen, bevor data/ gesichert wird
    if [ -x /usr/local/bin/ghostnode ]; then /usr/local/bin/ghostnode backup loeschprotokoll </dev/null 9>&- || echo "WARNUNG: Lösch-Protokoll nicht abgeglichen (ghostnode backup nachloeschen)" >&2; fi
    # data/idcheck: Ausweis-Kopien (verschlüsselt, höchstens 7 Tage) kommen nie ins Backup
    # data/albums/r, data/albums/t: vorgelegte Bilder zu Meldungen (befristet, für die Entscheidung) – nie vervielfältigen
    # data/cache: nur Zwischenspeicher (Bilder-/Feed-/Release-Cache, wird neu geholt) – nicht sichern; ändert sich laufend („file changed as we read it“)
    # data/video-dl: heruntergeladene Videos (höchstens 24 Stunden, neu ladbar) – nie ins Backup
    # data/medien-box: Zwischenspeicher der Medien-Galerie (Kopien aus der eigenen Storage Box, entstehen neu) – nicht vervielfältigen
    # data/…/beweis-*.sealed: versiegelte Originale zu Meldungen (nur root lesbar, befristet) – nie vervielfältigen; getrennt sichern (ROOTSERVER.md)
    # tar-Rückgabe 1 = eine Datei hat sich beim Lesen geändert (Archiv trotzdem vollständig lesbar) → nur Hinweis, kein Abbruch; ab 2 = echter Fehler
    GN_TAR=0; tar --warning=no-file-changed -czf "$W/webseite-data.tar.gz" --exclude=data/idcheck --exclude=data/albums/r --exclude=data/albums/t --exclude=data/cache --exclude=data/medien-box --exclude=data/video-dl --exclude='beweis-*.sealed' -C "@WEB_DIR@" data $( [ -d "@WEB_DIR@/uploads" ] && echo uploads ) 2> "$W/.tar.err" || GN_TAR=$?
    if [ "$GN_TAR" = 1 ]; then echo "Hinweis: webseite-data – Dateien haben sich beim Sichern geändert (Archiv gespeichert): $(head -n 3 "$W/.tar.err" | tr '\n' ' ' | cut -c1-300)" >&2
    elif [ "$GN_TAR" != 0 ]; then cat "$W/.tar.err" >&2; exit "$GN_TAR"; fi
    rm -f "$W/.tar.err"
fi
[ -d /var/lib/mumble-server ] && tar -czf "$W/mumble.tar.gz" -C /var/lib mumble-server
[ -d /opt/ghostnode/discord-bot/data ] && tar -czf "$W/bot-data.tar.gz" -C /opt/ghostnode/discord-bot data
# optionale Rollen (z. B. Gameserver-Panel) hängen sich über @CONF_DIR@/backup.d/*.sh ein
for h in @CONF_DIR@/backup.d/*.sh; do [ -r "$h" ] && gn_vertraut "$h" "Backup-Hook – übersprungen" && . "$h"; done
# Hooks melden einen Fehler über <NAME>_BACKUP_FEHLER (z. B. PXF_BACKUP_FEHLER=1) – dann ist das Archiv unvollständig (Rückgabe 4, s. u.)
GN_HOOKFEHLER=; for v in $(compgen -v); do case "$v" in *_BACKUP_FEHLER) if [ -n "${!v:-}" ] && [ "${!v}" != 0 ]; then GN_HOOKFEHLER="${GN_HOOKFEHLER:+$GN_HOOKFEHLER, }$v"; fi ;; esac; done
# 📥 ohne etc/ghostnode/import: Token eines Cloud-Imports (US-Dienst) gehören nicht ins Archiv (ghostnode speicher import)
# der private Schlüssel zu versiegelten Originalen bleibt draußen (sonst läge er beim Versiegelten)
tar -czf "$W/einstellungen.tar.gz" --exclude=etc/ghostnode/beweis.key --exclude=etc/ghostnode/konto-dienste.an --exclude=etc/ghostnode/konto-dienste-puls.json --exclude=etc/ghostnode/import -C / etc/ghostnode
# Rückspiel-Test höchstens einmal im Monat: genau die Teile dieses Archivs, bevor verschlüsselt wird (danach kann der Server sie nicht mehr
# öffnen). Ergebnis in ghostnode backup test status und in der Zentrale; ein Fehler ändert nichts am Backup selbst.
if [ -x /usr/local/bin/ghostnode ]; then
    # shellcheck disable=SC2046   # ohne ionice darf an der Stelle nichts stehen
    timeout -k 60 3600 nice -n 19 $(command -v ionice >/dev/null 2>&1 && echo ionice -c3) /usr/local/bin/ghostnode backup test --teile="$W" --name="ghostnode-$T.tar" --monatlich </dev/null 9>&- || echo "WARNUNG: Rückspiel-Test mit Hinweisen (ghostnode backup test status)" >&2
fi
# Unvollständig (Teil-Backup fehlgeschlagen oder unsicheren Hook ausgelassen) steht im Namen (-unvollstaendig): so erkennen es Aufräumen, Cloud-Ziel
# und Besitzerin auch später, ohne Statusdatei. Namen ohne diesen Teil (auch alle älteren) gelten als vollständig.
GN_TEIL=; if [ -n "$GN_HOOKFEHLER$GN_UNSICHER" ]; then GN_TEIL=-unvollstaendig; fi
gn_vollstaendige() {   # Namen der vollständigen Archive, nach Datum im Namen sortiert
    find "$D" -maxdepth 1 -type f -name 'ghostnode-*' -printf '%f\n' 2>/dev/null | { grep -E '^ghostnode-[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}\.tar(\.age)?$' || true; } | LC_ALL=C sort
}
# Größe des letzten vollständigen Archivs (nur root): ein plötzlich viel kleineres darf die älteren nicht verdrängen
GN_REF=/var/lib/ghostnode/backup-groesse.status; GN_REF_G=; GN_KLEIN=0
if [ -e "$GN_REF" ] && gn_vertraut "$GN_REF" "Größe des letzten Backups – nicht verwendet"; then GN_REF_G=$(sed -n 's/^size=\([0-9]\{1,15\}\)$/\1/p' "$GN_REF" | head -n 1 || true); fi
if [ -z "$GN_REF_G" ]; then GN_V=$(gn_vollstaendige | tail -n 1); [ -z "$GN_V" ] || GN_REF_G=$(stat -c %s -- "$D/$GN_V" 2>/dev/null || true); fi
# 9.4: verschlüsselt an die öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ (privater Schlüssel liegt nur offline bei der Besitzerin)
GN_TMP=$(mktemp -p "$D" "ghostnode-$T.XXXXXX.tmp"); GN_TEILE=("$GN_TMP")   # eindeutiger Name; fürs Aufräumen, falls das Schreiben abbricht
if [ -s "@BACKUP_RECIPIENTS@" ] && gn_vertraut "@BACKUP_RECIPIENTS@" "age-Empfänger – fremde Schlüssel könnten mitlesen, Backup bleibt lokal unverschlüsselt" && command -v age >/dev/null; then
    GN_ZIEL="$D/ghostnode-$T$GN_TEIL.tar.age"
    # „if !“ statt „&&“-Kette: set -e greift dort nicht – bei voller Platte darf kein „erfolgreiches“ Backup ohne Archiv entstehen
    if ! { tar -cf - -C "$W" . | age -R "@BACKUP_RECIPIENTS@" -o "$GN_TMP"; }; then echo "FEHLER: Archiv nicht verschlüsselt/geschrieben (Platte voll?) – kein neues Backup." >&2; exit 2; fi
else
    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ eintragen (server/SECURITY.md)." >&2
    GN_ZIEL="$D/ghostnode-$T$GN_TEIL.tar"
    if ! tar -cf "$GN_TMP" -C "$W" .; then echo "FEHLER: Archiv nicht geschrieben (Platte voll?) – kein neues Backup." >&2; exit 2; fi
fi
if command -v sync >/dev/null && ! sync "$GN_TMP"; then echo "FEHLER: Archiv nicht auf die Platte geschrieben (Platte voll oder defekt?) – kein neues Backup." >&2; exit 2; fi   # erst melden, wenn es wirklich liegt
mv -f "$GN_TMP" "$GN_ZIEL"
sync "$D" 2>/dev/null || true   # auch der neue Name übersteht einen Ausfall
GN_LAUF_DATEI=${GN_ZIEL##*/}; gn_lauf archiv
chmod 600 "$D"/ghostnode-* 2>/dev/null || true
GN_TEILE=()
rm -rf "$W"; W=
if [ -z "$GN_TEIL" ]; then
    GN_G=$(stat -c %s -- "$GN_ZIEL" 2>/dev/null || echo 0)
    if [[ "$GN_REF_G" =~ ^[0-9]{1,15}$ ]] && [ $((GN_G * 2)) -lt "$GN_REF_G" ]; then
        GN_KLEIN=1
        echo "WARNUNG: Das neue Archiv ($GN_G Bytes) ist weniger als halb so groß wie das letzte vollständige ($GN_REF_G Bytes) – lokal wird nichts gelöscht. Prüfen: ghostnode backup pruefen. War das gewollt: ghostnode backup einstellen --groesse=ok (löscht nichts) oder ghostnode backup aufraeumen (mit „ja“)." >&2
    elif [ -d "${GN_REF%/*}" ] || mkdir -p "${GN_REF%/*}"; then
        { printf 'size=%s\nfile=%s\n' "$GN_G" "${GN_ZIEL##*/}" > "$GN_REF.tmp" && chmod 640 "$GN_REF.tmp" && mv -f "$GN_REF.tmp" "$GN_REF"; } || echo "WARNUNG: Größe des Backups nicht gemerkt ($GN_REF)." >&2
    fi
fi
# Prüfung des neuen Archivs („backup pruefen“): die Zentrale warnt darüber (auch bei auffällig kleinem Archiv). Ändert weder Rückgabecode noch Sperre.
if [ -x /usr/local/bin/ghostnode ]; then timeout -k 30 600 /usr/local/bin/ghostnode backup pruefen </dev/null 9>&- || echo "WARNUNG: Prüfung des neuen Archivs mit Hinweisen (ghostnode backup pruefen)" >&2; fi
# Aufbewahrung aus @BACKUP_CONF@ („ghostnode backup einstellen“, 3–365 Tage, sonst 14) – BACKUP_KEEP_DAYS
K=; if [ ! -e "@BACKUP_CONF@" ] || gn_vertraut "@BACKUP_CONF@" "Aufbewahrung – Vorgabe 14 Tage"; then K=$(sed -n "s/^BACKUP_KEEP_DAYS='\([0-9]*\)'$/\1/p" "@BACKUP_CONF@" 2>/dev/null | head -n 1 || true); fi
[[ "$K" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$K" -ge 3 ] && [ "$K" -le 365 ] || K=14
# das letzte vollständige Archiv löscht die Tage-Grenze nie; bei auffällig kleinem neuen Archiv löscht sie gar nichts
GN_V=$(gn_vollstaendige | tail -n 1)
[ "$GN_KLEIN" = 1 ] || find "$D" \( -name 'ghostnode-*.tar' -o -name 'ghostnode-*.tar.age' \) ! -name "${GN_V:--}" -mtime +$K -delete
# alte Klartext-Backups (vor der Verschlüsselung) laufen nach 14 Tagen ab – sofort löschen von Hand: find /var/backups/ghostnode -name 'ghostnode-*.tar' -delete
# 3 = Backup gespeichert, nur die SQLite-Kopie der Webseiten-Datenbank fehlt (Aufrufer dürfen weitermachen)
# 4 = Backup gespeichert, aber unvollständig: eine unsichere Datei wurde ausgelassen (S2) – Aufrufer vor Änderungen brechen ab, Cloud-Kopie läuft
if [ -n "$GN_UNSICHER" ]; then echo "WARNUNG: Backup gespeichert, aber unvollständig – unsichere Datei(en) ausgelassen: $GN_UNSICHER" >&2; SPIEGEL_FEHLER=4; fi
if [ -n "$GN_HOOKFEHLER" ]; then echo "WARNUNG: Backup gespeichert, aber unvollständig – Teil-Backup fehlgeschlagen: $GN_HOOKFEHLER (Grund oben)" >&2; SPIEGEL_FEHLER=4; fi   # wie 4: Aufrufer vor Änderungen brechen ab
@CLOUD_BACKUP_HOOK@
