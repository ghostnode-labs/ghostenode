#!/bin/bash
# Server-Backup: (Webseite: Datenbank, data/, uploads/), Bot-Daten, Mumble, Einstellungen – 14 Tage aufbewahrt
# Pterodactyl-Server (Eggs) sichert das Panel selbst (Server → Backups).
set -euo pipefail
umask 077
D=/var/backups/ghostnode; T=$(date +%Y-%m-%d_%H%M); W=$(mktemp -d)
mkdir -p "$D"
if [ "@WANT_WEB@" = 1 ]; then
    if [ "@DB_ENGINE@" = mariadb ]; then mysqldump --single-transaction --routines "@DB_NAME@" | gzip > "$W/datenbank.sql.gz"; fi
    # alte MySQL (z. B. Plesk) als zweites Backup-Ziel: Tabellen dort werden mit dem heutigen Stand überschrieben
    # neue Sortierregeln (MariaDB 11: utf8mb4_uca1400_*, MySQL 8: utf8mb4_0900_*) kennt die alte MySQL nicht → utf8mb4_unicode_ci
    if [ "@OLD_DB_MIRROR@" = 1 ] && [ -r @CONF_DIR@/old-db.cnf ]; then
        gunzip -c "$W/datenbank.sql.gz" | sed -e '/^\/\*M!999999/d' -e 's/utf8mb4_uca1400_[a-z_]*/utf8mb4_unicode_ci/g' -e 's/utf8mb4_0900_[a-z_]*/utf8mb4_unicode_ci/g' | mysql --defaults-extra-file=@CONF_DIR@/old-db.cnf --connect-timeout=20 "@OLD_DB_NAME@"             && echo "Spiegel in alte MySQL (@OLD_DB_HOST@): ok" || { echo "Spiegel in alte MySQL (@OLD_DB_HOST@) fehlgeschlagen" >&2; SPIEGEL_FEHLER=3; }
    fi
    tar -czf "$W/webseite-data.tar.gz" -C "@WEB_DIR@" data $( [ -d "@WEB_DIR@/uploads" ] && echo uploads )
fi
[ -d /var/lib/mumble-server ] && tar -czf "$W/mumble.tar.gz" -C /var/lib mumble-server
[ -d /opt/ghostnode/discord-bot/data ] && tar -czf "$W/bot-data.tar.gz" -C /opt/ghostnode/discord-bot data
# optionale Rollen (z. B. Gameserver-Panel) hängen sich über @CONF_DIR@/backup.d/*.sh ein
for h in @CONF_DIR@/backup.d/*.sh; do [ -r "$h" ] && . "$h"; done
tar -czf "$W/einstellungen.tar.gz" -C / etc/ghostnode
# 9.4: verschlüsselt an die öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ (privater Schlüssel liegt nur offline bei der Besitzerin)
if [ -s "@BACKUP_RECIPIENTS@" ] && command -v age >/dev/null; then
    tar -cf - -C "$W" . | age -R "@BACKUP_RECIPIENTS@" -o "$D/ghostnode-$T.tar.age.tmp" && mv -f "$D/ghostnode-$T.tar.age.tmp" "$D/ghostnode-$T.tar.age"
else
    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ eintragen (server/SECURITY.md)." >&2
    tar -cf "$D/ghostnode-$T.tar" -C "$W" .
fi
chmod 600 "$D"/ghostnode-* 2>/dev/null || true
rm -rf "$W"
# Aufbewahrung aus @BACKUP_CONF@ („ghostnode backup einstellen“, 3–365 Tage, sonst 14) – BACKUP_KEEP_DAYS
K=$(sed -n "s/^BACKUP_KEEP_DAYS='\([0-9]*\)'$/\1/p" "@BACKUP_CONF@" 2>/dev/null | head -n 1 || true)
[[ "$K" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$K" -ge 3 ] && [ "$K" -le 365 ] || K=14
find "$D" \( -name 'ghostnode-*.tar' -o -name 'ghostnode-*.tar.age' \) -mtime +$K -delete
# alte Klartext-Backups (vor der Verschlüsselung) laufen nach 14 Tagen ab – sofort löschen von Hand: find /var/backups/ghostnode -name 'ghostnode-*.tar' -delete
# 3 = Backup gespeichert, nur der Spiegel in die alte MySQL fehlte (Aufrufer dürfen weitermachen)
@CLOUD_BACKUP_HOOK@
