# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Kern 50-dienste: Dienste und kleine Hilfen: svc, is_active, nosd_*, php_ver, public_ip, dns_ok, git_as.
# Geladen von server/ghostnode-root.sh an fester Stelle (gn_lib_ok, gleiche Prüfung wie Module); Inhalt 1:1 aus dem Einstieg.

# ---------------------------------------------------------------- Hilfen
svc() {   # svc start|restart|enable|reload NAME
    local act=$1 name=$2 vor=''
    # nginx behält bei einem Fehler beim Neuladen still die alte Konfiguration (Rückgabe trotzdem 0): Stand des Protokolls merken
    # shellcheck disable=SC2034   # NGINX_RELOAD_OK lesen GhostLive und Lockdown
    [ "$1 $2" != "reload nginx" ] || { NGINX_RELOAD_OK=1; vor=$(stat -c %s "${NGINX_ERRLOG:-/var/log/nginx/error.log}" 2>/dev/null || true); }
    if [ "$HAS_SYSTEMD" = 1 ]; then
        case "$act" in
            enable) systemctl enable --now "$name" >/dev/null 2>&1 || systemctl restart "$name" ;;
            *) systemctl "$act" "$name" ;;
        esac
    else
        case "$act" in enable) act=restart ;; esac
        if [ -x "/etc/init.d/$name" ]; then service "$name" "$act" >/dev/null 2>&1 200>&- || service "$name" start >/dev/null 2>&1 200>&- || true   # Dienste erben die globale Sperre nicht
        elif declare -F "nosd_$act" >/dev/null; then "nosd_$act" "$name"; fi
    fi || return $?
    [ -z "$vor" ] || nginx_reload_pruefen "$vor"
}
nginx_reload_pruefen() {   # nginx_reload_pruefen BYTES-VORHER – nur warnen (NGINX_RELOAD_OK=0), nie von selbst neu starten
    local neu f=${NGINX_ERRLOG:-/var/log/nginx/error.log} ab
    sleep 1
    ab=$(($1 + 1))
    # inzwischen rotiert (Datei kleiner als vorher oder weg): Rest der alten und die ganze neue lesen
    neu=$({ if [ "$(stat -c %s "$f" 2>/dev/null || echo 0)" -lt "$1" ]; then tail -c "+$ab" "$f.1"; ab=1; fi; tail -c "+$ab" "$f"; } 2>/dev/null | grep -F '[emerg]' | tail -n 1 | cut -c1-240 || true)
    [ -n "$neu" ] || return 0
    NGINX_RELOAD_OK=0
    warn "nginx hat die neue Konfiguration NICHT übernommen – es läuft die alte weiter (auch für die Webseite): $neu"
    warn "Bitte prüfen und bewusst neu starten: systemctl restart nginx"
}
is_active() {
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl is-active --quiet "$1"; return; fi
    case "$1" in
        ghostnode-hr|ghostnode-bot) [ -f "/run/$1.pid" ] && kill -0 "$(cat "/run/$1.pid")" 2>/dev/null ;;
        *) service "$1" status >/dev/null 2>&1 ;;
    esac
}
# ohne systemd: eigene Node-Dienste direkt starten (nur Testbetrieb)
nosd_restart() {
    local name=$1 dir env
    case "$name" in
        ghostnode-hr)  dir=/opt/ghostnode/hyperate-relay; env=$CONF_DIR/hr.env; file=app.js ;;
        ghostnode-bot) dir=/opt/ghostnode/discord-bot;    env=$CONF_DIR/bot.env; file=bot.js ;;
        ghostnode-live) dir=/opt/ghostnode/live;          env=$CONF_DIR/live.env; file=live.js ;;
        *) return 0 ;;
    esac
    [ -f "/run/$name.pid" ] && kill "$(cat "/run/$name.pid")" 2>/dev/null || true
    conf_source_ok "$env" || return 0; ( set -a; . "$env"; set +a; cd "$dir" && exec runuser -u "$APP_USER" -- node "$file" ) >>"/var/log/$name.log" 2>&1 200>&- &   # 200>&-: Dienst erbt die globale Sperre nicht
    echo $! > "/run/$name.pid"
}
nosd_start() { nosd_restart "$1"; }
php_ver() { php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'; }
public_ip() { ip -4 route get 1.1.1.1 2>/dev/null | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -1; }
dns_ok() {   # zeigt der Name auf diesen Server?
    local name=$1 ip; ip=$(getent ahostsv4 "$name" 2>/dev/null | awk 'NR==1{print $1}')
    [ -n "$ip" ] || return 1
    ip -4 addr | grep "inet $ip/" >/dev/null && return 0
    # hinter NAT: öffentliche IP vergleichen (nur wenn erreichbar)
    local pub; pub=$(curl -fsS --max-time 5 https://api.ipify.org 2>/dev/null || true)
    [ -n "$pub" ] && [ "$pub" = "$ip" ]
}
git_as() { runuser -u "$APP_USER" -- git "$@"; }
