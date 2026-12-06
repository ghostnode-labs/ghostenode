#!/bin/bash
# Server-Backup: (Webseite: Datenbank, data/, uploads/), Bot-Daten, Mumble, Einstellungen – 14 Tage aufbewahrt
# Pterodactyl-Server (Eggs) sichert das Panel selbst (Server → Backups).
set -euo pipefail
umask 077
# S2: Dateien, die dieses Programm als root lädt (backup.d-Hooks) oder als Einstellung nimmt (old-db.cnf, age-Empfänger, backup.conf), nur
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
D=/var/backups/ghostnode; T=$(date +%Y-%m-%d_%H%M); W=$(mktemp -d)
mkdir -p "$D"
if [ "@WANT_WEB@" = 1 ]; then
    if [ "@DB_ENGINE@" = mariadb ]; then mysqldump --single-transaction --routines "@DB_NAME@" | gzip > "$W/datenbank.sql.gz"; fi
    # alte MySQL (z. B. Plesk) als zweites Backup-Ziel: Tabellen dort werden mit dem heutigen Stand überschrieben
    # neue Sortierregeln (MariaDB 11: utf8mb4_uca1400_*, MySQL 8: utf8mb4_0900_*) kennt die alte MySQL nicht → utf8mb4_unicode_ci
    if [ "@OLD_DB_MIRROR@" = 1 ] && [ -r @CONF_DIR@/old-db.cnf ] && gn_vertraut "@CONF_DIR@/old-db.cnf" "Zugang alte MySQL – Spiegel übersprungen"; then
        gunzip -c "$W/datenbank.sql.gz" | sed -e '/^\/\*M!999999/d' -e 's/utf8mb4_uca1400_[a-z_]*/utf8mb4_unicode_ci/g' -e 's/utf8mb4_0900_[a-z_]*/utf8mb4_unicode_ci/g' | mysql --defaults-extra-file=@CONF_DIR@/old-db.cnf --connect-timeout=20 "@OLD_DB_NAME@"             && echo "Spiegel in alte MySQL (@OLD_DB_HOST@): ok" || { echo "Spiegel in alte MySQL (@OLD_DB_HOST@) fehlgeschlagen" >&2; SPIEGEL_FEHLER=3; }
    fi
    tar -czf "$W/webseite-data.tar.gz" -C "@WEB_DIR@" data $( [ -d "@WEB_DIR@/uploads" ] && echo uploads )
fi
[ -d /var/lib/mumble-server ] && tar -czf "$W/mumble.tar.gz" -C /var/lib mumble-server
[ -d /opt/ghostnode/discord-bot/data ] && tar -czf "$W/bot-data.tar.gz" -C /opt/ghostnode/discord-bot data
# optionale Rollen (z. B. Gameserver-Panel) hängen sich über @CONF_DIR@/backup.d/*.sh ein
for h in @CONF_DIR@/backup.d/*.sh; do [ -r "$h" ] && gn_vertraut "$h" "Backup-Hook – übersprungen" && . "$h"; done
tar -czf "$W/einstellungen.tar.gz" -C / etc/ghostnode
# 9.4: verschlüsselt an die öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ (privater Schlüssel liegt nur offline bei der Besitzerin)
if [ -s "@BACKUP_RECIPIENTS@" ] && gn_vertraut "@BACKUP_RECIPIENTS@" "age-Empfänger – fremde Schlüssel könnten mitlesen, Backup bleibt lokal unverschlüsselt" && command -v age >/dev/null; then
    tar -cf - -C "$W" . | age -R "@BACKUP_RECIPIENTS@" -o "$D/ghostnode-$T.tar.age.tmp" && mv -f "$D/ghostnode-$T.tar.age.tmp" "$D/ghostnode-$T.tar.age"
else
    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ eintragen (server/SECURITY.md)." >&2
    tar -cf "$D/ghostnode-$T.tar" -C "$W" .
fi
chmod 600 "$D"/ghostnode-* 2>/dev/null || true
rm -rf "$W"
# Aufbewahrung aus @BACKUP_CONF@ („ghostnode backup einstellen“, 3–365 Tage, sonst 14) – BACKUP_KEEP_DAYS
K=; if [ ! -e "@BACKUP_CONF@" ] || gn_vertraut "@BACKUP_CONF@" "Aufbewahrung – Vorgabe 14 Tage"; then K=$(sed -n "s/^BACKUP_KEEP_DAYS='\([0-9]*\)'$/\1/p" "@BACKUP_CONF@" 2>/dev/null | head -n 1 || true); fi
[[ "$K" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$K" -ge 3 ] && [ "$K" -le 365 ] || K=14
find "$D" \( -name 'ghostnode-*.tar' -o -name 'ghostnode-*.tar.age' \) -mtime +$K -delete
# alte Klartext-Backups (vor der Verschlüsselung) laufen nach 14 Tagen ab – sofort löschen von Hand: find /var/backups/ghostnode -name 'ghostnode-*.tar' -delete
# 3 = Backup gespeichert, nur der Spiegel in die alte MySQL fehlte (Aufrufer dürfen weitermachen)
# 4 = Backup gespeichert, aber unvollständig: eine unsichere Datei wurde ausgelassen (S2) – Aufrufer vor Änderungen brechen ab, Cloud-Kopie läuft
if [ -n "$GN_UNSICHER" ]; then echo "WARNUNG: Backup gespeichert, aber unvollständig – unsichere Datei(en) ausgelassen: $GN_UNSICHER" >&2; SPIEGEL_FEHLER=4; fi
@CLOUD_BACKUP_HOOK@
