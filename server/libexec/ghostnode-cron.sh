#!/bin/sh
# Aufgabenplaner der Webseite (Feeds, Kalender, Status, Webhooks, Föderation, Backups der Seite …)
# S2: web.env (Geheimnisse der Webseite) wird hier als Web-Benutzer geladen (Cron: runuser -u APP_USER). Gleiche Regel wie conf_source_ok
# in ghostnode-root.sh: Datei, Ordner, Link-Ziel und dessen Ordner gehören root oder diesem Benutzer, weder Gruppe noch Andere dürfen
# schreiben (Einrichtung: root:APP_USER 0640 in root:APP_USER 0750). Sonst könnte ein anderer Benutzer (Spielserver, Mail …) über web.env
# Befehle als Web-Benutzer ausführen. Unsicher → nicht laden und abbrechen (Rückgabe 1, Meldung im Cron-Protokoll): cron.php ohne seine
# Einstellungen liefe still mit falschen Werten weiter.
gn_vertraut() {   # gn_vertraut DATEI → 0 = darf geladen werden (POSIX sh)
    r=$(readlink -f -- "$1" 2>/dev/null) || r=
    if [ -z "$r" ] || [ ! -f "$r" ]; then echo "✖ Einstellungsdatei ist keine normale Datei: $1 – nicht geladen, Aufgaben der Webseite pausieren." >&2; return 1; fi
    for x in "$1" "$(dirname -- "$1")" "$r" "$(dirname -- "$r")"; do
        o=$(stat -L -c '%u' -- "$x" 2>/dev/null) && m=$(stat -L -c '%a' -- "$x" 2>/dev/null) || { echo "✖ Einstellungsdatei nicht prüfbar: $x – nicht geladen, Aufgaben der Webseite pausieren." >&2; return 1; }
        case $m in *[!0-7]*|'') echo "✖ Einstellungsdatei nicht prüfbar: $x – nicht geladen, Aufgaben der Webseite pausieren." >&2; return 1 ;; esac
        if { [ "$o" != 0 ] && [ "$o" != "$(id -u)" ]; } || [ $(( 0$m & 022 )) != 0 ]; then
            echo "✖ Unsichere Einstellungsdatei: $1 ($x gehört uid $o, Rechte $m) – nicht geladen, Aufgaben der Webseite pausieren. Nur root darf sie ändern: chown root \"$x\"; chmod go-w \"$x\"" >&2
            return 1
        fi
    done
    return 0
}
if [ -r "@CONF_DIR@/web.env" ]; then gn_vertraut "@CONF_DIR@/web.env" || exit 1; set -a; . "@CONF_DIR@/web.env"; set +a; fi
exec /usr/bin/php @WEB_DIR@/cron.php
