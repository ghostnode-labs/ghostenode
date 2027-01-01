# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-tune: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-tune (Block wird von tools/tests/server_tune_test.sh herausgelöst und mit Mocks geprüft – keine Abhängigkeit nach außen)
# Rechnung (alles in MB, ganzzahlig):
#   frei   = RAM − System (5 %, mind. 1024) − andere Dienste (20 %, höchstens 3072: Bot, Live, HypeRate, Lavalink, Mumble, nginx, Apache)
#            − Spielserver (50 %, nur wenn Pterodactyl-/Pelican-Wings da ist; TUNE_GAMES_PCT) − TUNE_RESERVE_MB; mindestens RAM/8
#   InnoDB = min(RAM/4, frei·2/5, 16384), auf 128 MB abgerundet (ab 2 GB auf 1024 MB), mindestens 128 – nur mit lokaler MariaDB/MySQL
#   PHP    = (frei − InnoDB)/2 ÷ Worker-Größe (Durchschnitt der laufenden ghostnode-Worker, auf 16 MB aufgerundet, sonst 64 MB),
#            höchstens 6 je Kern (max. 200), mindestens 4; Reserven: min = Kerne/2 (≥ 2), max = Kerne·2, Start = Mitte
#   max_connections = PHP-Worker + 64 (mind. 151 = MariaDB-Standard), damit Panel, Bot und Cron neben vollem PHP Platz haben
# Eigene Werte/abschalten: /etc/ghostnode/tune.conf (TUNE=off, TUNE_PHP=off, TUNE_DB=off, PHP_MAX_CHILDREN=…, DB_BUFFER_POOL_MB=… usw.)
TUNE_CONF=${TUNE_CONF:-${CONF_DIR:-/etc/ghostnode}/tune.conf}
TUNE_KEYS=(TUNE TUNE_PHP TUNE_DB PHP_MAX_CHILDREN PHP_START_SERVERS PHP_MIN_SPARE PHP_MAX_SPARE PHP_MAX_REQUESTS PHP_WORKER_MB DB_BUFFER_POOL_MB DB_MAX_CONNECTIONS TUNE_RESERVE_MB TUNE_GAMES_PCT)
tune_load() {   # tune.conf lesen – nur bekannte Schlüssel, nur on/off bzw. Zahlen; die Datei wird nie als Script ausgeführt
    local line k v
    for k in "${TUNE_KEYS[@]}"; do printf -v "T_$k" '%s' ''; done
    [ -r "$TUNE_CONF" ] || return 0
    while IFS= read -r line || [ -n "$line" ]; do
        line=${line%%#*}
        [[ "$line" =~ ^[[:space:]]*([A-Z_]+)[[:space:]]*=[[:space:]]*[\"\']?([A-Za-z0-9]*)[\"\']?[[:space:]]*$ ]] || continue
        k=${BASH_REMATCH[1]}; v=${BASH_REMATCH[2]}
        case " ${TUNE_KEYS[*]} " in *" $k "*) ;; *) continue ;; esac
        case "$k" in
            TUNE|TUNE_PHP|TUNE_DB) case "${v,,}" in on|an|1|ja|yes) v=on ;; off|aus|0|nein|no) v=off ;; *) continue ;; esac ;;
            *) [[ "$v" =~ ^[0-9]{1,7}$ ]] || continue; v=$((10#$v)) ;;
        esac
        printf -v "T_$k" '%s' "$v"
    done < "$TUNE_CONF"
    return 0
}
tune_mem_mb() { awk '/^MemTotal:/{printf "%d", $2/1024; f=1; exit} END{if(!f) print 0}' "${TUNE_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0; }
tune_cores() { local n=${TUNE_NPROC:-}; [ -n "$n" ] || n=$(nproc 2>/dev/null || echo 1); [[ "$n" =~ ^[0-9]+$ ]] && [ "$n" -ge 1 ] || n=1; echo "$n"; }
tune_worker_rss_kb() { ps -eo rss=,args= 2>/dev/null | awk '/php-fpm: pool ghostnode *$/ {print $1}' || true; }   # RSS je Worker (KB)
tune_worker() {   # → TUNE_WORKER_MB + TUNE_WORKER_SRC
    local n=0 sum=0 r avg
    if [ -n "${T_PHP_WORKER_MB:-}" ] && [ "$T_PHP_WORKER_MB" -ge 8 ]; then TUNE_WORKER_MB=$T_PHP_WORKER_MB; TUNE_WORKER_SRC="fest ($TUNE_CONF)"; return 0; fi
    while read -r r; do [[ "$r" =~ ^[0-9]+$ ]] && { n=$((n + 1)); sum=$((sum + r)); }; done < <(tune_worker_rss_kb)
    if [ "$n" -lt 3 ]; then TUNE_WORKER_MB=64; TUNE_WORKER_SRC="angenommen"; return 0; fi
    avg=$(( (sum / n + 1023) / 1024 )); avg=$(( (avg + 15) / 16 * 16 )); [ "$avg" -lt 32 ] && avg=32
    TUNE_WORKER_MB=$avg; TUNE_WORKER_SRC="gemessen, $n Worker"
}
tune_calc() {   # tune_calc RAM_MB KERNE WORKER_MB LOKALE_DB(0|1) SPIELSERVER(0|1) → TUNE_PM_* und TUNE_DB_*
    local mem=$1 cores=$2 wmb=$3 has_db=$4 games=$5
    [ "$cores" -ge 1 ] || cores=1; [ "$wmb" -ge 8 ] || wmb=64
    local os=$(( mem * 5 / 100 )) svc=$(( mem * 20 / 100 )) gpct=0
    [ "$os" -lt 1024 ] && os=1024; [ "$svc" -gt 3072 ] && svc=3072
    [ "$games" = 1 ] && gpct=50; [ -n "${T_TUNE_GAMES_PCT:-}" ] && gpct=$T_TUNE_GAMES_PCT; [ "$gpct" -gt 90 ] && gpct=90
    local avail=$(( mem - os - svc - mem * gpct / 100 - ${T_TUNE_RESERVE_MB:-0} ))
    [ "$avail" -lt $(( mem / 8 )) ] && avail=$(( mem / 8 ))
    local db=0 c
    if [ "$has_db" = 1 ]; then
        db=$(( mem / 4 )); c=$(( avail * 2 / 5 )); [ "$db" -gt "$c" ] && db=$c; [ "$db" -gt 16384 ] && db=16384
        if [ "$db" -ge 2048 ]; then db=$(( db / 1024 * 1024 )); else db=$(( db / 128 * 128 )); fi
        [ "$db" -lt 128 ] && db=128
        [ -n "${T_DB_BUFFER_POOL_MB:-}" ] && [ "$T_DB_BUFFER_POOL_MB" -ge 32 ] && db=$T_DB_BUFFER_POOL_MB
    fi
    local budget=$(( (avail - db) / 2 )); [ "$budget" -lt 0 ] && budget=0
    local ch=$(( budget / wmb )) cap=$(( cores * 6 ))
    [ "$cap" -gt 200 ] && cap=200; [ "$ch" -gt "$cap" ] && ch=$cap; [ "$ch" -lt 4 ] && ch=4
    [ -n "${T_PHP_MAX_CHILDREN:-}" ] && ch=$T_PHP_MAX_CHILDREN; [ "$ch" -lt 1 ] && ch=1
    local mins=$(( cores / 2 )) maxs=$(( cores * 2 ))
    [ "$mins" -lt 2 ] && mins=2; [ "$maxs" -lt $(( mins + 2 )) ] && maxs=$(( mins + 2 ))
    [ -n "${T_PHP_MIN_SPARE:-}" ] && mins=$T_PHP_MIN_SPARE; [ -n "${T_PHP_MAX_SPARE:-}" ] && maxs=$T_PHP_MAX_SPARE
    [ "$maxs" -gt "$ch" ] && maxs=$ch; [ "$mins" -gt "$maxs" ] && mins=$maxs; [ "$mins" -lt 1 ] && mins=1; [ "$maxs" -lt "$mins" ] && maxs=$mins
    local start=$(( mins + (maxs - mins) / 2 ))
    [ -n "${T_PHP_START_SERVERS:-}" ] && start=$T_PHP_START_SERVERS
    [ "$start" -lt "$mins" ] && start=$mins; [ "$start" -gt "$maxs" ] && start=$maxs
    local req=${T_PHP_MAX_REQUESTS:-1000}; [ "$req" -ge 0 ] || req=1000
    local conn=0
    if [ "$has_db" = 1 ]; then conn=$(( ch + 64 )); [ "$conn" -lt 151 ] && conn=151; [ -n "${T_DB_MAX_CONNECTIONS:-}" ] && [ "$T_DB_MAX_CONNECTIONS" -ge 10 ] && conn=$T_DB_MAX_CONNECTIONS; fi
    TUNE_AVAIL_MB=$avail TUNE_PM_MAX=$ch TUNE_PM_START=$start TUNE_PM_MIN=$mins TUNE_PM_MAXSPARE=$maxs TUNE_PM_REQ=$req TUNE_DB_POOL_MB=$db TUNE_DB_CONN=$conn
}
tune_has_db() { [ "${DB_ENGINE:-}" = mariadb ] && want db && command -v mysql >/dev/null 2>&1; }
tune_has_games() { [ "${PTERO:-0}" = 1 ] || [ -x "${PEL_WINGS_BIN:-/usr/local/bin/pelican-wings}" ]; }
tune_prepare() {   # Werte einmal je Lauf berechnen
    [ -n "${TUNE_READY:-}" ] && return 0
    tune_load; tune_worker
    TUNE_MEM_MB=$(tune_mem_mb); TUNE_CORES=$(tune_cores)
    local db=0 g=0; tune_has_db && db=1; tune_has_games && g=1
    TUNE_GAMES=$g
    tune_calc "$TUNE_MEM_MB" "$TUNE_CORES" "$TUNE_WORKER_MB" "$db" "$g"
    TUNE_READY=1
}
tune_pm_lines() {   # tune_pm_lines [POOL] – pm-Zeilen für den ghostnode-Pool (abgeschaltet: die vorhandenen Zeilen bzw. die alten Standardwerte)
    local pool=${1:-}
    tune_prepare
    if [ "${T_TUNE:-on}" = off ] || [ "${T_TUNE_PHP:-on}" = off ]; then
        if [ -n "$pool" ] && [ -f "$pool" ] && grep -qE '^pm\.max_children[[:space:]]*=' "$pool"; then
            grep -E '^pm(\.(max_children|start_servers|min_spare_servers|max_spare_servers|max_requests))?[[:space:]]*=' "$pool"; return 0
        fi
        printf '%s\n' "pm = dynamic" "pm.max_children = 24" "pm.start_servers = 4" "pm.min_spare_servers = 2" "pm.max_spare_servers = 8" "pm.max_requests = 1000"; return 0
    fi
    printf '%s\n' "pm = dynamic" "pm.max_children = $TUNE_PM_MAX" "pm.start_servers = $TUNE_PM_START" "pm.min_spare_servers = $TUNE_PM_MIN" \
        "pm.max_spare_servers = $TUNE_PM_MAXSPARE" "pm.max_requests = $TUNE_PM_REQ"
}
tune_pool_render() {   # tune_pool_render POOL – Pool-Datei mit neuen pm-Zeilen auf stdout (alles andere bleibt Zeichen für Zeichen)
    GN_PM_LINES=$(tune_pm_lines "$1") awk '
        /^pm(\.(max_children|start_servers|min_spare_servers|max_spare_servers|max_requests))?[[:space:]]*=/ { if (!d) { print ENVIRON["GN_PM_LINES"]; d = 1 }; next }
        { print } END { if (!d) print ENVIRON["GN_PM_LINES"] }' "$1"
}
tune_db_render() {
    echo "# erzeugt von ghostnode-root.sh (install/update) – eigene Werte bitte in $TUNE_CONF, nicht hier (wird überschrieben)"
    echo "# Grundlage: $TUNE_MEM_MB MB RAM, $TUNE_CORES Kerne$([ "${TUNE_GAMES:-0}" = 1 ] && echo ', Spielserver-Reserve')"
    echo "[mysqld]"
    echo "innodb_buffer_pool_size = ${TUNE_DB_POOL_MB}M"
    echo "max_connections = $TUNE_DB_CONN"
}
tune_backup() {   # tune_backup DATEI – Kopie DATEI.bak-ghostnode-ZEIT (Name endet nie auf .conf/.cnf → wird nicht mitgeladen); die letzten 3 bleiben
    local f=$1 old
    TUNE_LAST_BAK=; [ -f "$f" ] || return 0
    TUNE_LAST_BAK="$f.bak-ghostnode-$(date +%Y%m%d-%H%M%S)"; cp -a "$f" "$TUNE_LAST_BAK"
    while IFS= read -r old; do rm -f -- "$old"; done < <(ls -1t "$f".bak-ghostnode-* 2>/dev/null | tail -n +4)
}
tune_swap() {   # tune_swap DATEI NEU PRÜFBEFEHL… → 0 geändert+gültig, 2 unverändert, 1 ungültig (alter Stand ist zurück)
    local f=$1 new=$2 had=0; shift 2
    if [ -f "$f" ] && cmp -s "$f" "$new"; then rm -f "$new"; return 2; fi
    if [ -f "$f" ]; then had=1; tune_backup "$f"; cat "$new" > "$f"; else install -m 0644 "$new" "$f"; fi
    rm -f "$new"
    TUNE_LAST_ERR=$("$@" 2>&1 >/dev/null) && { TUNE_LAST_ERR=""; return 0; }
    if [ "$had" = 1 ]; then cat "$TUNE_LAST_BAK" > "$f"; rm -f "$TUNE_LAST_BAK"; else rm -f "$f"; fi   # Stand wie vorher → Kopie unnötig
    return 1
}
tune_fpm_test() { "${TUNE_FPM_BIN:-php-fpm$1}" -t; }
tune_php() {   # tune_php PHP-VERSION
    local pv=$1 pool=${TUNE_POOL:-/etc/php/$1/fpm/pool.d/ghostnode.conf} new rc=0 before
    [ -f "$pool" ] || { warn "PHP-FPM-Pool $pool fehlt – Feinabstimmung übersprungen (zuerst: $0 install)."; return 0; }
    before=$(awk -F'=' '/^pm\.max_children/{gsub(/ /,"",$2); print $2}' "$pool")
    new=$(mktemp); tune_pool_render "$pool" > "$new"
    tune_swap "$pool" "$new" tune_fpm_test "$pv" || rc=$?
    case $rc in
        2) ok "PHP-FPM: unverändert – max_children $TUNE_PM_MAX, Start $TUNE_PM_START, Reserve $TUNE_PM_MIN–$TUNE_PM_MAXSPARE, max_requests $TUNE_PM_REQ" ;;
        1) warn "PHP-FPM: neue Werte ungültig (php-fpm$pv -t) – alter Stand bleibt, nichts neu geladen." ;;
        0) if svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm" 2>/dev/null; then
               ok "PHP-FPM: max_children ${before:-?} → $TUNE_PM_MAX, Start $TUNE_PM_START, Reserve $TUNE_PM_MIN–$TUNE_PM_MAXSPARE, max_requests $TUNE_PM_REQ (Sicherung: $pool.bak-ghostnode-…)"
           else
               cat "$TUNE_LAST_BAK" > "$pool"; svc restart "php$pv-fpm" 2>/dev/null || true
               warn "PHP-FPM ließ sich mit den neuen Werten nicht neu laden – alter Stand ist zurück."
           fi ;;
    esac
}
tune_db_cnf() {
    if [ -n "${TUNE_DB_CNF:-}" ]; then echo "$TUNE_DB_CNF"
    elif [ -d /etc/mysql/mariadb.conf.d ]; then echo /etc/mysql/mariadb.conf.d/90-ghostnode.cnf
    elif [ -d /etc/mysql/mysql.conf.d ]; then echo /etc/mysql/mysql.conf.d/90-ghostnode.cnf
    else echo /etc/mysql/conf.d/90-ghostnode.cnf; fi
}
tune_db_validate() {   # Konfiguration prüfen, ohne den laufenden Server anzufassen
    local bin; bin=$(command -v mariadbd || command -v mysqld || ls /usr/sbin/mariadbd /usr/sbin/mysqld 2>/dev/null | head -1 || true)
    [ -n "$bin" ] || return 1
    if ! "$bin" --version 2>/dev/null | grep -i mariadb >/dev/null; then "$bin" --validate-config --user=mysql; return; fi   # MySQL ≥ 8.0.16
    # MariaDB: bricht bei unbekannten/falschen Einträgen ab. Als root mit --user=root: kein Benutzerwechsel nötig – auf manchen VPS
    # (Container ohne setuid/setgroups) scheitert --user=mysql sonst mit „Cannot change uid/gid (errno: 1)“, obwohl die Datei stimmt.
    local u=mysql; [ "$(id -u)" = 0 ] && u=root
    "$bin" --help --verbose --user="$u" >/dev/null
}
tune_db_sql() { mysql --protocol=socket -uroot -N -e "$1" 2>/dev/null; }
tune_db() {
    local f new rc=0 cur_pool cur_conn want_pool
    f=$(tune_db_cnf)
    [ -d "$(dirname "$f")" ] || { warn "MariaDB-Konfigurationsordner $(dirname "$f") fehlt – Datenbank-Feinabstimmung übersprungen."; return 0; }
    new=$(mktemp); tune_db_render > "$new"
    tune_swap "$f" "$new" tune_db_validate || rc=$?
    if [ "$rc" = 1 ]; then
        local why; why=$(printf '%s\n' "$TUNE_LAST_ERR" | grep -v '\[Warning\]' | grep -v '^[[:space:]]*$' | tail -3 | cut -c1-200)
        if tune_db_validate >/dev/null 2>&1; then
            warn "MariaDB: neue Einstellungen ungültig – $f bleibt beim alten Stand, Datenbank wurde nicht angefasst.${why:+ Grund: $why}"
        else
            # Prüfung scheitert auch mit dem alten Stand → ein Fehler in einer anderen Datei unter /etc/mysql, nicht in unseren Werten
            warn "MariaDB: Feinabstimmung übersprungen – die vorhandene MariaDB-Konfiguration besteht die Prüfung schon ohne GhostNode-Werte nicht (Datenbank läuft weiter wie bisher).${why:+ Meldung: $why} Prüfen: mariadbd --help --verbose --user=root >/dev/null"
        fi
        return 0
    fi
    # beide Werte sind zur Laufzeit änderbar → ohne Neustart übernehmen (InnoDB vergrößert/verkleinert den Puffer im Betrieb)
    want_pool=$(( TUNE_DB_POOL_MB * 1048576 ))
    cur_pool=$(tune_db_sql "SELECT @@innodb_buffer_pool_size" || true); cur_conn=$(tune_db_sql "SELECT @@max_connections" || true)
    if [[ "$cur_pool" =~ ^[0-9]+$ ]]; then
        if [ "$cur_pool" != "$want_pool" ] && ! tune_db_sql "SET GLOBAL innodb_buffer_pool_size = $want_pool" >/dev/null; then warn "MariaDB: Puffer wird erst beim nächsten Neustart der Datenbank aktiv"; fi
        if [ "$cur_conn" != "$TUNE_DB_CONN" ]; then tune_db_sql "SET GLOBAL max_connections = $TUNE_DB_CONN" >/dev/null || true; fi
        if [ "$rc" = 2 ] && [ "$cur_pool" = "$want_pool" ] && [ "$cur_conn" = "$TUNE_DB_CONN" ]; then ok "MariaDB: unverändert – innodb_buffer_pool_size $TUNE_DB_POOL_MB MB, max_connections $TUNE_DB_CONN"
        else ok "MariaDB: innodb_buffer_pool_size $(( cur_pool / 1048576 )) MB → $TUNE_DB_POOL_MB MB, max_connections ${cur_conn:-?} → $TUNE_DB_CONN (ohne Neustart; $f$([ "$rc" = 0 ] && echo ", Sicherung $f.bak-ghostnode-…"))"; fi
    else
        ok "MariaDB: innodb_buffer_pool_size $TUNE_DB_POOL_MB MB, max_connections $TUNE_DB_CONN in $f (gilt ab dem nächsten Start der Datenbank)"
    fi
}
tune_conf_example() {
    [ -e "$TUNE_CONF" ] && return 0
    cat > "$TUNE_CONF" <<'EOF'
# GhostNode – Feinabstimmung (ghostnode install/update). Leer = automatisch nach Kernen und RAM. Nur Zahlen bzw. on/off.
#TUNE=off                 # gar nichts anpassen (PHP-FPM und Datenbank bleiben, wie sie sind)
#TUNE_PHP=off             # nur PHP-FPM nicht anfassen
#TUNE_DB=off              # nur die Datenbank nicht anfassen
#PHP_MAX_CHILDREN=48
#PHP_START_SERVERS=12
#PHP_MIN_SPARE=6
#PHP_MAX_SPARE=24
#PHP_MAX_REQUESTS=1000
#PHP_WORKER_MB=64         # angenommene Größe eines PHP-Workers (sonst gemessen)
#DB_BUFFER_POOL_MB=8192   # innodb_buffer_pool_size in MB
#DB_MAX_CONNECTIONS=200
#TUNE_RESERVE_MB=4096     # zusätzlich freihalten (z. B. für andere Programme)
#TUNE_GAMES_PCT=50        # Anteil des RAM für Spielserver (Standard 50 mit Wings, sonst 0)
EOF
    chmod 644 "$TUNE_CONF"
}
tune_server() {   # von install und update: Werte berechnen, PHP-FPM-Pool und MariaDB-Drop-in schreiben, prüfen, nur bei Änderung neu laden
    step "Feinabstimmung (PHP-FPM, Datenbank)"
    tune_conf_example 2>/dev/null || true
    TUNE_READY=; tune_prepare
    if [ "${T_TUNE:-on}" = off ]; then ok "abgeschaltet (TUNE=off in $TUNE_CONF) – nichts geändert"; return 0; fi
    ok "Grundlage: $TUNE_CORES Kerne, $TUNE_MEM_MB MB RAM, PHP-Worker ≈ $TUNE_WORKER_MB MB ($TUNE_WORKER_SRC)$([ "$TUNE_GAMES" = 1 ] && echo ', Reserve für Spielserver') → für PHP + Datenbank $TUNE_AVAIL_MB MB"
    if want web; then
        if [ "${T_TUNE_PHP:-on}" = off ]; then ok "PHP-FPM: abgeschaltet (TUNE_PHP=off)"; else tune_php "$(php_ver)"; fi
    fi
    if tune_has_db; then
        if [ "${T_TUNE_DB:-on}" = off ]; then ok "MariaDB: abgeschaltet (TUNE_DB=off)"; else tune_db; fi
    elif want web; then ok "Datenbank: ${DB_ENGINE:-sqlite} – keine MariaDB-Einstellungen nötig"; fi
    ok "eigene Werte: $TUNE_CONF"
}
# <<< gn-tune
