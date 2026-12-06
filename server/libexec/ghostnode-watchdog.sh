#!/bin/bash
# erzeugt von ghostnode-root.sh – prüft nginx, Webseite, Datenbank, Bot, HypeRate, TURN; Neustart nach 2 Fehlschlägen in Folge
S=/var/lib/ghostnode; mkdir -p "$S"; rc=0
[ -r /etc/ghostnode/setup.conf ] && . /etc/ghostnode/setup.conf
unit() { [ -f "/etc/systemd/system/$1.service" ] || [ -x "/etc/init.d/$1" ] || [ -f "/run/$1.pid" ]; }
restart() {
    for x in "$@"; do
        if [ -d /run/systemd/system ]; then systemctl restart "$x"
        elif [ -x "/etc/init.d/$x" ]; then service "$x" restart >/dev/null 2>&1
        else echo "  (ohne systemd: $x bitte von Hand starten)"; fi   # nur Testumgebung
    done
}
code() { local c; c=$(curl -s -o /dev/null -m 10 -w '%{http_code}' "$@" 2>/dev/null) || true; echo "${c:-000}"; }
probe() {   # probe NAME 1|0 DIENSTE…
    local n=$1 ok=$2 c; shift 2
    if [ "$ok" = 1 ]; then rm -f "$S/wd-$n"; return; fi
    c=$(( $(cat "$S/wd-$n" 2>/dev/null || echo 0) + 1 )); echo "$c" > "$S/wd-$n"
    if [ "$c" -ge 2 ]; then echo "$n antwortet nicht – Neustart: $*"; restart "$@"; rm -f "$S/wd-$n"; rc=1; else echo "$n antwortet nicht (1. Mal)"; fi
}
yes_if() { "$@" >/dev/null 2>&1 && echo 1 || echo 0; }
probe nginx "$(yes_if pgrep -x nginx)" nginx
if [ "${ROLE:-}" = alles ]; then
    c=$(code -H "Host: ${DOMAIN:-localhost}" http://127.0.0.1:18080/)
    fpm=$(ls /etc/init.d 2>/dev/null | grep -m1 '^php.*-fpm$' || systemctl list-unit-files 'php*-fpm.service' 2>/dev/null | grep -om1 '^php[0-9.]*-fpm')
    probe webseite "$([[ "$c" =~ ^[234] ]] && echo 1 || echo 0)" ${fpm:-} apache2
    [ "${DB_ENGINE:-}" = mariadb ] && probe datenbank "$(yes_if mysqladmin ping)" mariadb
fi
if [ "${RUN_MODE:-systemd}" = systemd ]; then
    unit ghostnode-hr  && probe hyperate "$([ "$(code http://127.0.0.1:18091/health)" != 000 ] && echo 1 || echo 0)" ghostnode-hr
    unit ghostnode-bot && probe bot "$([ "$(code http://127.0.0.1:18092/health)" != 000 ] && echo 1 || echo 0)" ghostnode-bot
    unit ghostnode-live && probe live "$([ "$(code http://127.0.0.1:18093/live/health)" = 200 ] && echo 1 || echo 0)" ghostnode-live
fi
command -v turnserver >/dev/null && probe turn "$(yes_if pgrep -x turnserver)" coturn
# 🗄 Zusatzspeicher (ghostnode speicher): Box + Bereiche eingehängt? sonst neu einhängen und abhängige Dienste neu starten
if [ -f /etc/ghostnode/speicher/speicher.conf ] && [ -x /usr/local/bin/ghostnode ]; then /usr/local/bin/ghostnode speicher waechter || rc=1; fi
exit $rc
