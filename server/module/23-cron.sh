# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-cron: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-cron (Aufgaben & Backups: ghostnode-cron/-backup/-run/-watchdog/-agent erzeugen, Cron-Datei, Backup-Schlüssel der Besitzerin, run_backup – enthält den eingebetteten Python-Block gn-superuser-agent)
# 9.4: Backup-Schlüssel der Besitzerin eintragen (nur anhängen, nie bestehende Einträge löschen; Datei root-only)
ensure_backup_recipient() {
    local k=$OWNER_BACKUP_RECIPIENT
    [[ $k =~ ^age1[0-9a-z]{58}$ ]] || return 0
    mkdir -p "$(dirname "$BACKUP_RECIPIENTS")"
    if ! grep -qxF "$k" "$BACKUP_RECIPIENTS" 2>/dev/null; then
        printf '%s\n' "$k" >> "$BACKUP_RECIPIENTS" && ok "Backup-Schlüssel der Besitzerin eingetragen ($BACKUP_RECIPIENTS) – Backups ab jetzt verschlüsselt"
    fi
    chmod 600 "$BACKUP_RECIPIENTS" 2>/dev/null || true
}
# Programme für /usr/local/sbin liegen als echte Dateien in server/libexec/ (ShellCheck/Python-Werkzeuge prüfen sie). gn_libexec_install
# schreibt sie byte-genau wie früher die Heredocs: nur die ausdrücklich übergebenen Platzhalter @NAME@ werden ersetzt (reiner Text, nie
# eine Shell-Auswertung – Werte mit Leerzeichen, /, &, $, \ bleiben wörtlich). Quelle nur aus dem eigenen Checkout, nie für Gruppe/Andere beschreibbar.
gn_libexec_install() {   # gn_libexec_install DATEI ZIEL MODUS [NAME=WERT …]
    local f=${GN_MOD_DIR%/module}/libexec/$1 dst=$2 mode=$3 tpl pair tmp
    shift 3
    [ -f "$f" ] || die "Programm fehlt: $f – Checkout unvollständig"
    if [ -n "$(find "$f" -maxdepth 0 -perm /022 2>/dev/null)" ]; then
        chmod go-w "$f" 2>/dev/null || true
        [ -z "$(find "$f" -maxdepth 0 -perm /022 2>/dev/null)" ] || die "$f ist für Gruppe/Andere beschreibbar – nur root darf schreiben"
    fi
    tpl=$(cat "$f"; printf x); tpl=${tpl%x}   # Zeilenenden am Schluss bleiben erhalten
    for pair in "$@"; do tpl=${tpl//"@${pair%%=*}@"/"${pair#*=}"}; done
    tmp=$(mktemp "$dst.XXXXXX") || die "Konnte $dst nicht schreiben"
    printf '%s' "$tpl" > "$tmp"
    install -m "$mode" -o root -g root "$tmp" "$dst"; rm -f "$tmp"
}
setup_cron() {
    step "Aufgaben & Backups"
    if want web; then gn_libexec_install ghostnode-cron.sh /usr/local/sbin/ghostnode-cron 0755 CONF_DIR="$CONF_DIR" WEB_DIR="$WEB_DIR"; fi   # Platzhalter: CONF_DIR WEB_DIR
    command -v age >/dev/null || install_quiet age || warn "Paket „age“ fehlt – Backups bleiben unverschlüsselt."   # 9.4: Backup-Verschlüsselung
    ensure_backup_recipient
    # Platzhalter: CONF_DIR WEB_DIR DB_ENGINE DB_NAME APP_USER BACKUP_RECIPIENTS BACKUP_CONF WANT_WEB (1 oder leer) CLOUD_BACKUP_HOOK (mehrzeilig)
    gn_libexec_install ghostnode-backup.sh /usr/local/sbin/ghostnode-backup 0700 CONF_DIR="$CONF_DIR" WEB_DIR="$WEB_DIR" DB_ENGINE="$DB_ENGINE" DB_NAME="$DB_NAME" \
        APP_USER="$APP_USER" BACKUP_RECIPIENTS="$BACKUP_RECIPIENTS" BACKUP_CONF="$BACKUP_CONF" \
        WANT_WEB="$(want web && echo 1)" CLOUD_BACKUP_HOOK="$(cloud_backup_hook)"
    old_mirror_notice
    # optionale Cloud-Kopie: Upload-Script immer aktuell halten (tut nichts, solange „ghostnode cloud einrichten“ nicht lief)
    cloud_install_uploader || warn "Cloud-Kopie: Upload-Script ließ sich nicht schreiben ($CLOUD_UPLOADER)."
    cloud_migrate || warn "Cloud-Kopie: alte Einrichtung ließ sich nicht als Ziel „1“ übernehmen – ghostnode cloud ziele"
    if [ -n "$(cloud_enabled_names)" ]; then ( cloud_rclone_install ) || warn "Cloud-Kopie: rclone $RCLONE_VERSION ließ sich nicht installieren – Uploads bleiben aus, bis es klappt."; fi
    # Cron-Dienst: jeder Lauf wird protokolliert (/var/log/ghostnode-cron.log, letzter Stand in /var/lib/ghostnode/cron-*.status)
    gn_libexec_install ghostnode-run.sh /usr/local/sbin/ghostnode-run 0755
    # Wächter: alle 5 min – startet Dienste neu, die zweimal hintereinander nicht antworten (liest setup.conf beim Lauf)
    gn_libexec_install ghostnode-watchdog.sh /usr/local/sbin/ghostnode-watchdog 0700
    # Server-Agent (root, jede Minute): Status für das Admin-Panel (🖥 Server) + erlaubte Aufträge aus der Webseite ausführen
    install -d -m 0750 -o root -g "$APP_USER" /var/lib/ghostnode/results
    install -d -m 1770 -o root -g "$APP_USER" /var/lib/ghostnode/requests
    install -d -m 1770 -o root -g "$APP_USER" /var/lib/ghostnode/upd-antworten   # ⬆️ Ablage der Freigabe-Seite (freigabe-ablage.php schreibt, der Agent prüft selbst)
    chgrp "$APP_USER" /var/lib/ghostnode; chmod 0750 /var/lib/ghostnode
    # Platzhalter: ROOT_SCRIPT (Pfad dieses Scripts) APP_USER – der Python-Block gn-superuser-agent steht in server/libexec/ghostnode-agent.py
    gn_libexec_install ghostnode-agent.py /usr/local/sbin/ghostnode-agent 0700 ROOT_SCRIPT="$(readlink -f "$0")" APP_USER="$APP_USER"
    {
        echo "# erzeugt von ghostnode-root.sh – Übersicht: $(readlink -f "$0") crons"; echo "SHELL=/bin/sh"; echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
        if want web; then echo "*/5 * * * * root ghostnode-run aufgaben runuser -u $APP_USER -- /usr/local/sbin/ghostnode-cron"; fi
        echo "*/5 * * * * root ghostnode-run waechter /usr/local/sbin/ghostnode-watchdog"
        echo "* * * * * root /usr/local/sbin/ghostnode-agent >/dev/null 2>&1"
        echo "$(bk_cron_spec) root ghostnode-run backup /usr/local/sbin/ghostnode-backup"   # Uhrzeit: ghostnode backup einstellen --zeit=HH:MM
        # 9.4: Auto-Update nur mit eingerichteter Signaturprüfung (sonst nur „ghostnode update“ von Hand)
        if [ "${AUTO_UPDATE:-1}" = 1 ] && signing_configured; then echo "41 4 * * * root ghostnode-run update bash $(readlink -f "$0") update --yes --auto"; fi
    } > /etc/cron.d/ghostnode
    printf '/var/log/ghostnode-cron.log {\n    weekly\n    rotate 8\n    compress\n    missingok\n    notifempty\n}\n' > /etc/logrotate.d/ghostnode-cron
    # Protokoll der Kontolöschung in den Diensten (nur Nummern und Ergebnis): 14 Tage
    printf '/var/log/ghostnode-konto-dienste.log {\n    daily\n    rotate 14\n    maxage 14\n    compress\n    missingok\n    notifempty\n    create 0600 root root\n}\n' > /etc/logrotate.d/ghostnode-konto-dienste
    chmod 644 /etc/cron.d/ghostnode
    svc enable cron
    # Webseite auf „echten Cron“ stellen (nur möglich, wenn die Datenbank schon erreichbar ist)
    if ! want web; then ok "Webseiten-Aufgaben laufen auf Plesk (dort: Geplante Aufgaben → php cron.php alle 5 min)"
    elif runuser -u "$APP_USER" -- php -r 'chdir($argv[1]); $_SERVER["REMOTE_ADDR"]="127.0.0.1"; require "inc/core/pages.php"; set_setting("tasks_mode","cron"); echo "ok";' "$WEB_DIR" 2>/dev/null | grep ok >/dev/null; then
        ok "Aufgaben alle 5 min per Cron, Webseite steht auf „echter Cron“"
    else
        warn "Aufgabenplaner der Seite noch nicht umgestellt – nach dem ersten Login: Admin → System → Aufgaben → Modus „Cron“."
    fi
    ok "Backup täglich $(bk_conf_load; echo "$BACKUP_TIME") nach /var/backups/ghostnode ($(bk_conf_load; if [ "$BACKUP_LOCAL_NEWEST" = 1 ]; then echo "lokal nur das neueste"; else echo "$BACKUP_KEEP_DAYS Tage"; fi))$(_cl=$(cloud_enabled_names 2>/dev/null | tr '\n' ' '); [ -n "$_cl" ] && echo " + Cloud-Kopie (Ziele: ${_cl% })")"
    ok "Wächter alle 5 min (Neustart nach 2 Fehlschlägen)$([ "${AUTO_UPDATE:-1}" = 1 ] && signing_configured && echo ", Auto-Update (nur signierte Versionen) täglich 04:41")"
    signing_configured || warn "Auto-Update ist aus, bis Signaturschlüssel eingerichtet sind ($UPDATE_SIGNERS) – Anleitung: server/SECURITY.md. Bis dahin: ghostnode update von Hand."
    [ -s "$BACKUP_RECIPIENTS" ] || warn "Backups sind noch unverschlüsselt – öffentlichen age-Schlüssel in $BACKUP_RECIPIENTS eintragen (Anleitung: server/SECURITY.md)."
    ok "Übersicht: $0 crons · Protokoll: /var/log/ghostnode-cron.log"
}
# Besitzerin 2026-12-08: die alte MySQL gibt es nicht mehr – statt des Spiegels enthält jedes Backup eine SQLite-Kopie der Webseite.
# Alte Einstellung OLD_DB_MIRROR=1 wird ignoriert; einmal Bescheid geben (Merker), danach still.
OLD_MIRROR_NOTE=/var/lib/ghostnode/old-db-spiegel-aus
old_mirror_notice() {
    [ "${OLD_DB_MIRROR:-0}" = 1 ] && [ ! -e "$OLD_MIRROR_NOTE" ] || return 0
    warn "Spiegel in die alte MySQL ist aus: die alte MySQL gibt es nicht mehr – stattdessen SQLite-Kopie im Backup (datenbank-sqlite/webseite, verschlüsselt im Archiv). Die Einstellung OLD_DB_MIRROR wird ignoriert."
    mkdir -p "$(dirname "$OLD_MIRROR_NOTE")" && date '+%d.%m.%Y %H:%M' > "$OLD_MIRROR_NOTE" || true
}
run_backup() {   # run_backup → Rückgabe von ghostnode-backup (0 ok, 3 nur die SQLite-Kopie fehlt, 4 unsichere Datei ausgelassen – Aufrufer brechen ab); letzte Zeilen (Geheimnisse maskiert) in GN_BACKUP_OUT
    local out rc=0 puls=
    if [ -t 1 ]; then   # im Terminal sagen, dass es arbeitet: das volle Backup läuft je nach Datenmenge lange ohne Ausgabe
        echo "  Backup läuft – das kann je nach Datenmenge Minuten bis über eine Stunde dauern. Bitte nicht abbrechen."
        if [ -e /run/ghostnode-backup.lock ] && ! flock -n /run/ghostnode-backup.lock true 2>/dev/null; then echo "  Gerade läuft schon ein anderes Backup – dieses startet, sobald es fertig ist (höchstens 2 Stunden warten)."; fi
        ( n=0; while sleep "${GN_BACKUP_PULS:-60}" && kill -0 $$ 2>/dev/null; do n=$((n + 1)); echo "  … Backup läuft noch (seit $n Min.)"; done ) &
        puls=$!
    fi
    out=$("${1:-/usr/local/sbin/ghostnode-backup}" 2>&1) || rc=$?
    if [ -n "$puls" ]; then { kill "$puls" && wait "$puls"; } 2>/dev/null || true; fi
    GN_BACKUP_OUT=$(printf '%s\n' "$out" | tail -n 5 | sed -E "s/(pass(wor[dt])?|passwd|secret|token|api[-_]?key)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig")
    return $rc
}
# <<< gn-cron
