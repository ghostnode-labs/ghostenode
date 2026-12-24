#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2319,SC2086   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für „ghostnode tempo“ (Block „gn-tempo“ in server/module/58-tempo.sh) – nur mit Mocks: nginx, php-fpm, apt, sysctl, systemctl, docker, mysql,
# curl, vmstat sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, nie /etc, nie echte Dienste.
# Aufruf: bash tools/tests/tempo_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }
cnt() { grep -cE -- "$2" "$1" || true; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Blöcke herauslösen
eval "$(root_block tune)"
eval "$(root_block tempo)"
eval "$(root_func conf_source_ok)"
for f in mstdn_installed mstdn_load mstdn_env_get mstdn_env_line mstdn_env_put mstdn_env_add; do eval "$(root_func $f)"; done
eval "$(root_func gn_lock_readonly)"
for f in nginx_ver nginx_h2_mode nginx_h2_listen nginx_h2_on nginx_h2_migrate nginx_upgrade_migrate nginx_con_migrate nginx_data_migrate; do eval "$(root_func $f)"; done
declare -F tempo_calc tempo_opcache_calc tempo_switch tempo_check tempo_server >/dev/null 2>&1 || true
declare -F tempo_opcache_calc tempo_switch tempo_check tempo_server tempo_deploy_reset >/dev/null; t $(( $? == 0 )) "gn-tempo-Block gefunden"

# ---- Umgebung
FS=$T/fs; mkdir -p "$FS" "$T/bin"
CONF_DIR=$FS/etc; mkdir -p "$CONF_DIR"; chmod 755 "$CONF_DIR"
TEMPO_CONF=$CONF_DIR/tempo.conf; TEMPO_STATE_DIR=$FS/state
TEMPO_POOL=$FS/php/pool.d/ghostnode.conf; TEMPO_FPM_INI=$FS/php/conf.d/90-ghostnode-tempo.ini; mkdir -p "$FS/php/pool.d" "$FS/php/conf.d"
TEMPO_PV=8.3; TEMPO_PHP_FILES=3000; TEMPO_PHP_SLOWLOG=$FS/log/php-slow.log; TEMPO_DB_SLOWLOG=$FS/log/mysql/slow.log TEMPO_DB_SLOWLOG_ALT=$FS/log/mysql/slow.log.alt; mkdir -p "$FS/log"
TEMPO_BROTLI_CONF=$FS/nginx/conf.d/90-brotli.conf; TEMPO_NGINX_MAIN=$FS/nginx/nginx.conf; TEMPO_NGINX_SITES=$FS/nginx/sites-available; TEMPO_MODULES_ENABLED=$FS/nginx/modules-enabled
mkdir -p "$FS/nginx/conf.d" "$TEMPO_NGINX_SITES" "$TEMPO_MODULES_ENABLED"
TEMPO_SYSCTL=$FS/sysctl.d/90-tempo.conf; TEMPO_SYSCTL_ZRAM=$FS/sysctl.d/90-tempo-zram.conf; mkdir -p "$FS/sysctl.d" "$FS/modload"; TEMPO_MODLOAD_DIR=$FS/modload
TEMPO_ZRAM_CONF=$FS/zram-generator.conf; TEMPO_LOGROTATE=$FS/logrotate.d/ghostnode-tempo; mkdir -p "$FS/logrotate.d"
TEMPO_CC_FILE=$FS/cc; TEMPO_PROC_SWAPS=$FS/swaps; TEMPO_PROC_MODULES=$FS/modules; : > "$TEMPO_PROC_MODULES"
TEMPO_VIRT=none; TUNE_POOL=$TEMPO_POOL; TUNE_FPM_BIN=$T/bin/phpfpm; TUNE_DB_CNF=$FS/mysql/90-ghostnode.cnf; mkdir -p "$FS/mysql"
TEMPO_DB_CNF=$FS/mysql/91-ghostnode-tempo.cnf; TEMPO_RUN_DIR=$FS; TEMPO_DF_PATH=$FS
MSTDN_CONF=$CONF_DIR/mastodon.conf; MSTDN_ENV=$CONF_DIR/mastodon.env; MSTDN_PROJECT=ghostnode-mastodon
HAS_SYSTEMD=1; WANT="web db"; DB_ENGINE=mariadb; DOMAIN=example.org; WEB_DIR=$FS/web; mkdir -p "$WEB_DIR"
printf '#!/bin/sh\nif [ -f "%s/fpm_fail" ]; then echo "ERROR: bad pool" >&2; exit 1; fi\nexit 0\n' "$T" > "$T/bin/phpfpm"; chmod +x "$T/bin/phpfpm"
printf 'MemTotal: %d kB\nMemAvailable: 1000000 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n' $((8192 * 1024)) > "$T/meminfo"; TUNE_MEMINFO=$T/meminfo; TUNE_NPROC=4
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
want() { [[ " $WANT " == *" $1 "* ]]; }
php_ver() { echo 8.3; }
svc() { echo "svc $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; case "$*" in *brotli-static*) : > "$TEMPO_MODULES_ENABLED/50-mod-http-brotli-static.conf" ;; esac; case "$*" in *brotli*) : > "$TEMPO_MODULES_ENABLED/50-mod-http-brotli-filter.conf" ;; esac; return 0; }
NGINX_BREW=1   # 1 = Pakete verfügbar
apt-cache() { case "$*" in *brotli*) [ "$NGINX_BREW" = 1 ] && printf '%s\n' "x:" "  Candidate: 1.0-1" || printf '%s\n' "x:" "  Candidate: (none)" ;; *zram*) [ "${ZRAM_PKG:-1}" = 1 ] && printf '%s\n' "x:" "  Candidate: 1.2" || printf '%s\n' "x:" "  Candidate: (none)" ;; esac; }
APT_SIM=''
apt-get() { echo "apt-get $*" >> "$LOG"; case "$1" in -s) printf '%s\n' "$APT_SIM" ;; esac; return 0; }
dpkg() { return 1; }
nginx() { case "$1" in -t) echo "nginx -t" >> "$LOG"; [ -f "$T/nginx_fail" ] && { echo "nginx: [emerg] unknown directive" >&2; return 1; }; return 0 ;; -V) echo "nginx version: nginx/1.24.0" >&2 ;; -v) [ -n "${NGINX_VER:-}" ] && echo "nginx version: nginx/$NGINX_VER" >&2 ;; esac; }
sysctl() { case "$1" in -n) case "$2" in net.ipv4.tcp_congestion_control) echo "${SYS_CC:-cubic}" ;; net.core.default_qdisc) echo "${SYS_QD:-fq_codel}" ;; vm.swappiness) echo "${SYS_SW:-60}" ;; *) echo 0 ;; esac ;;
    -p) echo "sysctl -p $2" >> "$LOG"; if grep -q 'bbr' "$2" 2>/dev/null; then SYS_CC=bbr; fi; if grep -q 'swappiness' "$2" 2>/dev/null; then SYS_SW=100; fi ;; -w) echo "sysctl -w $2" >> "$LOG" ;; esac; return 0; }
modprobe() { return 1; }
tune_has_db() { [ "${HASDB:-1}" = 1 ]; }
tune_db_validate() { [ ! -f "$T/db_fail" ]; }
SQLOUT=''; tune_db_sql() { echo "SQL $1" >> "$LOG"; case "$1" in *buffer_pool_read_requests*) echo "Innodb_buffer_pool_read_requests 1000000" ;; *buffer_pool_reads*) echo "Innodb_buffer_pool_reads 50000" ;; *Slow_queries*) echo "Slow_queries 12" ;; *"@@max_connections"*) echo 151 ;; *Max_used_connections*) echo "Max_used_connections 140" ;; esac; return 0; }
mstdn_dc() { echo "mstdn_dc $*" >> "$LOG"; }
docker() { echo "ghostnode-mastodon-web-1  812MiB / 8GiB  CPU 3%"; }
vmstat() { printf '%s\n' "procs -----------memory---------- ---swap-- -----io---- -system-- ------cpu-----" " r  b   swpd   free   buff  cache   si   so    bi    bo   in   cs us sy id wa st" " 1  0      0 100000  1000 100000    0    0     0     0  100  100  5  2 80 13  0" " 1  0      0 100000  1000 100000    0    0     0     0  100  100  5  2 70 23  0"; }
CURL_OUT=$'HTTP/1.1 200 OK\ncontent-encoding: gzip\n'
curl() { printf '%s' "$CURL_OUT"; }
df() { printf '%s\n' 'Filesystem 1024-blocks Used Available Capacity Mounted' "x 100 ${DF_USE:-40} 60 ${DF_USE:-40}% /"; }
snap() { find "$FS" -type f -print0 | sort -z | xargs -0 cksum 2>/dev/null | cksum; }
RUNPOOL() { :; }

# ================================================================ Rechnung
calc() { tempo_opcache_calc "$1" "$2"; echo "$TEMPO_OC_MB/$TEMPO_OC_STR/$TEMPO_OC_FILES"; }
is "$(calc 1024 3000)"   "128/16/20000"   "OPcache 1 GB RAM: 128 MB, 16 MB Strings, mind. 20000 Dateien"
is "$(calc 3000 3000)"   "192/16/20000"   "OPcache 3 GB"
is "$(calc 6000 3000)"   "256/32/20000"   "OPcache 6 GB"
is "$(calc 12000 30000)" "384/32/60000"   "OPcache 12 GB, 30000 Dateien → 60000 (doppelt, auf Tausend)"
is "$(calc 64000 3000)"  "512/32/20000"   "OPcache 64 GB: höchstens 512 MB"
is "$(calc 8192 900000)" "384/32/1000000" "OPcache: Dateizahl höchstens 1000000"
( TP_TEMPO_OPCACHE_MB=640; is "$(calc 8192 1)" "640/32/20000" "OPcache: TEMPO_OPCACHE_MB übersteuert" )
mc() { tempo_mstdn_calc "$1" "$2"; echo "$TEMPO_M_WEB/$TEMPO_M_THR/$TEMPO_M_SK/$TEMPO_M_POOL"; }
is "$(mc 2048 2)"   "1/5/5/5"    "Mastodon 2 GB/2 Kerne: 1 Prozess, 5 Threads, Sidekiq 5"
is "$(mc 8192 4)"   "2/8/15/15"  "Mastodon 8 GB/4 Kerne: 2 Prozesse, 8 Threads, Sidekiq 15, DB_POOL ≥ Threads"
is "$(mc 65536 32)" "3/8/20/20"  "Mastodon 64 GB/32 Kerne: höchstens 3 Prozesse, Sidekiq 20, DB_POOL 20"
mc2=$(mc 4096 1); is "$mc2" "1/5/5/5" "Mastodon 1 Kern: Sidekiq höchstens 5 je Kern"
for r in "1024 1" "4096 2" "8192 8" "16384 16" "65536 64"; do set -- $r; tempo_mstdn_calc "$1" "$2"; [ "$TEMPO_M_POOL" -ge "$TEMPO_M_THR" ] && [ $(( TEMPO_M_WEB * TEMPO_M_THR + TEMPO_M_SK + 10 )) -le 90 ]; t $(( $? == 0 )) "Mastodon $1 MB/$2 Kerne: DB_POOL ≥ Threads, unter 90 Verbindungen"; done

# ================================================================ Einstellungen
printf '%s\n' 'TEMPO_OPCACHE=on' 'TEMPO_BBR=nope' 'TEMPO_JIT=an' 'TEMPO_OPCACHE_MB=300' 'EVIL=$(touch '"$T"'/evil)' 'TEMPO_ZRAM=on; touch '"$T"'/evil2' 'FREMD=on' > "$TEMPO_CONF"; chmod 644 "$TEMPO_CONF"
tempo_load; is "$TP_TEMPO_BBR/$TP_TEMPO_ZRAM" "/" "tempo.conf: ungültige Werte (BBR=nope, ZRAM=on; touch …) werden ignoriert"
is "$TP_TEMPO_OPCACHE/$TP_TEMPO_JIT/$TP_TEMPO_OPCACHE_MB" "on/on/300" "tempo.conf: Werte gelesen"
[ ! -e "$T/evil" ] && [ ! -e "$T/evil2" ]; t $(( $? == 0 )) "tempo.conf wird nie als Script ausgeführt"
chmod 666 "$TEMPO_CONF"; tempo_load 2>/dev/null; is "${TP_TEMPO_OPCACHE:-}" "" "tempo.conf von jedem beschreibbar → ignoriert, alles bleibt aus"
rm -f "$TEMPO_CONF"; tempo_load; tempo_on opcache; t $(( $? != 0 )) "ohne Datei sind alle Punkte aus"
is "$(tempo_item 3)/$(tempo_item MASTODON)/$(tempo_item slow)/$(tempo_item x)" "brotli/mastodon/slowlog/" "Punkt-Namen und Nummern"
CMD=tempo; ARGS=(check); gn_lock_readonly; t $(( $? == 0 )) "tempo check braucht keine globale Sperre"
ARGS=(an); gn_lock_readonly; t $(( $? != 0 )) "tempo an sperrt (verändert das System)"

# ================================================================ Punkt 1: OPcache (+ 6: Slowlog im Pool)
POOL0='[ghostnode]
user = ghostnode
pm = dynamic
pm.max_children = 24
php_admin_value[memory_limit] = 384M
env[PATH] = /usr/local/bin:/usr/bin:/bin'
printf '%s\n' "$POOL0" > "$TEMPO_POOL"
: > "$OUT"; : > "$LOG"
( tempo_switch an opcache ) >/dev/null 2>&1
has "$TEMPO_CONF" '^TEMPO_OPCACHE=on$'; t $(( $? == 0 )) "an opcache: tempo.conf gesetzt"
has "$TEMPO_FPM_INI" '^opcache\.enable=1$' && has "$TEMPO_FPM_INI" '^opcache\.memory_consumption=384$' && has "$TEMPO_FPM_INI" '^opcache\.interned_strings_buffer=32$' && has "$TEMPO_FPM_INI" '^opcache\.max_accelerated_files=20000$'; t $(( $? == 0 )) "OPcache-Datei: 8 GB → 384 MB, 32 MB Strings, 20000 Dateien"
has "$TEMPO_FPM_INI" 'jit_buffer_size=0' && ! has "$TEMPO_FPM_INI" 'opcache\.jit=tracing'; t $(( $? == 0 )) "JIT standardmäßig aus"
has "$TEMPO_POOL" 'php_admin_value\[opcache\.validate_timestamps\] = 0' && has "$TEMPO_POOL" 'php_admin_value\[opcache\.revalidate_freq\] = 0'; t $(( $? == 0 )) "schnelle Stufe: Dateien nie prüfen (nur im Pool ghostnode)"
! has "$TEMPO_FPM_INI" 'validate_timestamps'; t $(( $? == 0 )) "validate_timestamps nicht global (andere Pools, z. B. Panel, bleiben unberührt)"
has "$TEMPO_POOL" '^pm\.max_children = 24$' && has "$TEMPO_POOL" '^env\[PATH\]'; t $(( $? == 0 )) "übrige Pool-Zeilen bleiben"
has "$LOG" '^svc reload php8.3-fpm$'; t $(( $? == 0 )) "PHP-FPM neu geladen"
[ -f "$TEMPO_STATE_DIR/opcache.stamp" ]; t $(( $? == 0 )) "Reset-Marke gesetzt"
# Idempotenz
S1=$(snap); : > "$LOG"; ( tempo_switch an opcache ) >/dev/null 2>&1
is "$(cnt "$LOG" '^svc reload')" "0" "zweites „an“: PHP-FPM wird nicht neu geladen"
is "$(cnt "$TEMPO_POOL" 'ghostnode-tempo \(ghostnode')" "1" "Pool-Block steht genau einmal"
[ "$(snap)" = "$S1" ] || [ "$(find "$FS/php" -name '*.bak-ghostnode-*' | wc -l)" -gt 0 ]; t $(( $? == 0 )) "zweites „an“ ändert nichts (außer evtl. Sicherungen)"
# JIT + sichere Stufe
printf '%s\n' 'TEMPO_OPCACHE=on' 'TEMPO_JIT=on' 'TEMPO_OPCACHE_VALIDATE=on' > "$TEMPO_CONF"; : > "$LOG"
tempo_load; tempo_fpm_apply >/dev/null 2>&1
has "$TEMPO_FPM_INI" '^opcache\.jit=tracing$' && has "$TEMPO_FPM_INI" '^opcache\.jit_buffer_size=64M$'; t $(( $? == 0 )) "TEMPO_JIT=on: tracing, 64M"
has "$TEMPO_POOL" 'opcache\.validate_timestamps\] = 1' && has "$TEMPO_POOL" 'opcache\.revalidate_freq\] = 60'; t $(( $? == 0 )) "TEMPO_OPCACHE_VALIDATE=on: Prüfung alle 60 s"
: > "$LOG"; touch -d '2 hours ago' "$TEMPO_STATE_DIR/opcache.stamp"; : > "$WEB_DIR/neu.php"; tempo_deploy_reset >/dev/null 2>&1
is "$(cnt "$LOG" '^svc reload')" "0" "sichere Stufe: kein Reset beim Deploy nötig"
# Rollback bei php-fpm -t
printf '%s\n' 'TEMPO_OPCACHE=on' > "$TEMPO_CONF"; tempo_load; tempo_fpm_apply >/dev/null 2>&1
B=$(cat "$TEMPO_FPM_INI" "$TEMPO_POOL" | cksum); printf '%s\n' 'TEMPO_OPCACHE=on' 'TEMPO_SLOWLOG=on' 'TEMPO_OPCACHE_MB=777' > "$TEMPO_CONF"; tempo_load
: > "$LOG"; : > "$OUT"; touch "$T/fpm_fail"; tempo_fpm_apply >/dev/null 2>&1
is "$(cat "$TEMPO_FPM_INI" "$TEMPO_POOL" | cksum)" "$B" "php-fpm -t schlägt fehl: ini und Pool wie vorher"
has "$OUT" 'WARN.*ungültig'; t $(( $? == 0 )) "Fehlschlag wird gemeldet"
is "$(cnt "$LOG" '^svc reload')" "0" "bei ungültiger Konfiguration kein Neuladen"
rm -f "$T/fpm_fail"
# Reload scheitert → alter Stand zurück
B=$(cat "$TEMPO_FPM_INI" "$TEMPO_POOL" | cksum); svc() { echo "svc $*" >> "$LOG"; case "$*" in "reload php8.3-fpm"|"restart php8.3-fpm") [ -f "$T/reload_fail" ] && [ "$1 $2" = "reload php8.3-fpm" ] && return 1 ;; esac; return 0; }
touch "$T/reload_fail"; : > "$OUT"; tempo_fpm_apply >/dev/null 2>&1; rm -f "$T/reload_fail"
has "$OUT" 'WARN.*nicht neu laden' || has "$OUT" 'OK PHP-FPM neu geladen'; t $(( $? == 0 )) "Reload-Fehler wird behandelt (Fallback restart oder Rückbau)"
svc() { echo "svc $*" >> "$LOG"; }
# aus: alles zurück
printf '%s\n' 'TEMPO_OPCACHE=off' 'TEMPO_SLOWLOG=off' > "$TEMPO_CONF"; tempo_load; tempo_fpm_apply >/dev/null 2>&1
[ ! -e "$TEMPO_FPM_INI" ]; t $(( $? == 0 )) "aus: OPcache-Datei entfernt"
! has "$TEMPO_POOL" 'ghostnode-tempo|opcache|slowlog'; t $(( $? == 0 )) "aus: Pool-Block entfernt"
is "$(cat "$TEMPO_POOL")" "$POOL0" "aus: Pool ist wieder Zeichen für Zeichen wie am Anfang"

# ================================================================ Punkt 6: Slowlog
printf '%s\n' 'TEMPO_SLOWLOG=on' > "$TEMPO_CONF"; tempo_load; : > "$LOG"; : > "$OUT"
tempo_apply slowlog >/dev/null 2>&1
has "$TEMPO_POOL" '^request_slowlog_timeout = 2s$' && has "$TEMPO_POOL" "^slowlog = $TEMPO_PHP_SLOWLOG\$"; t $(( $? == 0 )) "Slowlog: PHP-FPM ab 2 s im Pool"
! has "$TEMPO_POOL" 'validate_timestamps'; t $(( $? == 0 )) "nur Slowlog: keine OPcache-Zeilen im Pool"
has "$TEMPO_DB_CNF" '^slow_query_log = 1$' && has "$TEMPO_DB_CNF" '^long_query_time = 1$' && has "$TEMPO_DB_CNF" '^\[mysqld\]$'; t $(( $? == 0 )) "Slowlog: MariaDB ab 1 s (conf.d-Datei)"
has "$LOG" 'SQL SET GLOBAL slow_query_log = 1'; t $(( $? == 0 )) "Slowlog: MariaDB ohne Neustart eingeschaltet"
has "$TEMPO_LOGROTATE" 'rotate 7' && [ "$(cnt "$TEMPO_LOGROTATE" 'rotate 7')" = 2 ]; t $(( $? == 0 )) "logrotate: PHP und MariaDB, je 7 Tage"
# MariaDB-Datei ungültig → zurück
printf '%s\n' 'TEMPO_SLOWLOG=off' > "$TEMPO_CONF"; tempo_load; tempo_apply slowlog >/dev/null 2>&1
[ ! -e "$TEMPO_DB_CNF" ] && [ ! -e "$TEMPO_LOGROTATE" ] && ! has "$TEMPO_POOL" slowlog; t $(( $? == 0 )) "Slowlog aus: Pool-Zeilen, MariaDB-Datei und logrotate weg"
has "$LOG" 'SQL SET GLOBAL slow_query_log = 0'; t $(( $? == 0 )) "Slowlog aus: MariaDB schaltet es zur Laufzeit ab"
printf '%s\n' 'TEMPO_SLOWLOG=on' > "$TEMPO_CONF"; tempo_load; touch "$T/db_fail"; rm -f "$TEMPO_DB_CNF"; : > "$OUT"; tempo_slowlog_apply >/dev/null 2>&1; rm -f "$T/db_fail"
[ ! -e "$TEMPO_DB_CNF" ]; t $(( $? == 0 )) "MariaDB-Prüfung schlägt fehl: Datei wird zurückgenommen"
HASDB=0; rm -f "$TEMPO_DB_CNF"; tempo_slowlog_apply >/dev/null 2>&1; [ ! -e "$TEMPO_DB_CNF" ] && ! grep -q "$TEMPO_DB_SLOWLOG" "$TEMPO_LOGROTATE"; t $(( $? == 0 )) "ohne lokale MariaDB: kein DB-Slowlog, keine DB-Rotation"; HASDB=1
printf '%s\n' 'TEMPO_SLOWLOG=off' > "$TEMPO_CONF"; tempo_load; tempo_apply slowlog >/dev/null 2>&1

# ================================================================ Deploy-Reset (schnelle Stufe)
printf '%s\n' 'TEMPO_OPCACHE=on' > "$TEMPO_CONF"; tempo_load; tempo_fpm_apply >/dev/null 2>&1
: > "$LOG"; tempo_deploy_reset >/dev/null 2>&1; is "$(cnt "$LOG" '^svc reload')" "0" "Deploy ohne neue PHP-Dateien: kein Reset"
touch -d '2 hours ago' "$TEMPO_STATE_DIR/opcache.stamp"; touch "$WEB_DIR/index.php"; : > "$LOG"; tempo_deploy_reset >/dev/null 2>&1
is "$(cnt "$LOG" '^svc reload php8.3-fpm$')" "1" "neue PHP-Datei nach der Marke: PHP-FPM wird neu geladen"
: > "$LOG"; tempo_deploy_reset >/dev/null 2>&1; is "$(cnt "$LOG" '^svc reload')" "0" "danach wieder ruhig"
mkdir -p "$WEB_DIR/data" "$WEB_DIR/uploads"; touch -d '2 hours ago' "$TEMPO_STATE_DIR/opcache.stamp"; : > "$WEB_DIR/data/x.php"; : > "$WEB_DIR/uploads/y.php"; touch -d '3 hours ago' "$WEB_DIR/index.php" "$WEB_DIR/neu.php"
: > "$LOG"; tempo_deploy_reset >/dev/null 2>&1; is "$(cnt "$LOG" '^svc reload')" "0" "data/ und uploads/ lösen keinen Reset aus"
grep -q 'tempo_deploy_reset' "$RSRC" && root_src | grep -n 'tempo_deploy_reset' | head -3 | grep -q . ; t $(( $? == 0 )) "update ruft tempo_deploy_reset auf"
[ "$(root_src | grep -c 'tempo_deploy_reset')" -ge 3 ]; t $(( $? == 0 )) "tempo_deploy_reset: nach dem Code-Update, in tempo_server und im Befehl (≥ 3 Stellen)"
printf '%s\n' 'TEMPO_OPCACHE=off' > "$TEMPO_CONF"; tempo_load; tempo_fpm_apply >/dev/null 2>&1

# ================================================================ Punkt 2: BBR
printf '%s\n' 'TEMPO_BBR=on' > "$TEMPO_CONF"; tempo_load
echo "reno cubic" > "$TEMPO_CC_FILE"; : > "$OUT"; : > "$LOG"; tempo_bbr_apply >/dev/null 2>&1
[ ! -e "$TEMPO_SYSCTL" ]; t $(( $? == 0 )) "BBR nicht im Kernel: keine Datei"
has "$OUT" 'OK BBR: übersprungen'; t $(( $? == 0 )) "BBR nicht im Kernel: klare Meldung"
echo "reno cubic bbr" > "$TEMPO_CC_FILE"; TEMPO_VIRT=lxc; : > "$OUT"; tempo_bbr_apply >/dev/null 2>&1
[ ! -e "$TEMPO_SYSCTL" ] && has "$OUT" 'Container'; t $(( $? == 0 )) "Container ohne eigenen Kernel: übersprungen"
TEMPO_VIRT=none; : > "$OUT"; : > "$LOG"; tempo_bbr_apply >/dev/null 2>&1
has "$TEMPO_SYSCTL" '^net\.core\.default_qdisc = fq$' && has "$TEMPO_SYSCTL" '^net\.ipv4\.tcp_congestion_control = bbr$' && has "$TEMPO_SYSCTL" '^net\.ipv4\.tcp_fastopen = 3$' && has "$TEMPO_SYSCTL" '^net\.ipv4\.tcp_mtu_probing = 1$'; t $(( $? == 0 )) "BBR: fq + bbr + Fast Open 3 + MTU-Probing 1"
! has "$TEMPO_SYSCTL" 'forward|bridge|iptables|rp_filter|conntrack'; t $(( $? == 0 )) "BBR-Datei fasst weder ip_forward noch Bridge-Einstellungen an (Docker/Pelican/Mastodon)"
[ "$(grep -cv '^#' "$TEMPO_SYSCTL")" = 4 ]; t $(( $? == 0 )) "genau vier Einstellungen"
has "$LOG" "^sysctl -p $TEMPO_SYSCTL\$"; t $(( $? == 0 )) "BBR sofort geladen"
has "$OUT" 'OK BBR \+ fq'; t $(( $? == 0 )) "BBR meldet Erfolg"
S1=$(snap); tempo_bbr_apply >/dev/null 2>&1; is "$(snap)" "$S1" "BBR zweimal: unverändert"
printf '%s\n' 'TEMPO_BBR=off' > "$TEMPO_CONF"; tempo_load; : > "$LOG"; tempo_bbr_apply >/dev/null 2>&1
[ ! -e "$TEMPO_SYSCTL" ] && [ ! -e "$TEMPO_STATE_DIR/bbr.prev" ]; t $(( $? == 0 )) "BBR aus: Datei weg"
has "$LOG" 'sysctl -w net.ipv4.tcp_congestion_control=cubic' && has "$LOG" 'sysctl -w net.core.default_qdisc=fq_codel'; t $(( $? == 0 )) "BBR aus: alte Werte (cubic, fq_codel) zurückgesetzt"

# ================================================================ Punkt 3: Brotli
mkdir -p "$FS/nginx"; printf '%s\n' 'http {' '    gzip on;' '    gzip_types text/plain application/json;' '}' > "$TEMPO_NGINX_MAIN"
VH1="# erzeugt von ghostnode-root.sh – HTTP → HTTPS für: example.org
server {
    listen 443 ssl;
    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Connection \"\";
        proxy_read_timeout 120s;
    }
}"
VH2="# erzeugt von ghostnode-root.sh – SSE
server {
    location / {
        proxy_pass http://127.0.0.1:9;
        proxy_set_header Connection \"\";
        gzip off;
    }
}"
printf '%s\n' "$VH1" > "$TEMPO_NGINX_SITES/ghostnode.conf"; printf '%s\n' "$VH2" > "$TEMPO_NGINX_SITES/sse.conf"; printf 'server { }\n' > "$TEMPO_NGINX_SITES/fremd.conf"
cp -a "$TEMPO_NGINX_SITES" "$T/sites.orig"
printf '%s\n' 'TEMPO_BROTLI=on' > "$TEMPO_CONF"; tempo_load
NGINX_BREW=0; : > "$OUT"; : > "$LOG"; tempo_brotli_apply >/dev/null 2>&1
[ ! -e "$TEMPO_BROTLI_CONF" ] && has "$OUT" 'OK Brotli: übersprungen.*gibt es in diesen Paketquellen nicht'; t $(( $? == 0 )) "Brotli-Paket fehlt: übersprungen mit klarer Meldung, nichts geschrieben"
! has "$LOG" 'install_quiet'; t $(( $? == 0 )) "Brotli-Paket fehlt: nichts installiert"
NGINX_BREW=1; APT_SIM="Inst nginx [1.24.0] (1.26.0 Ubuntu)"; : > "$OUT"; tempo_brotli_apply >/dev/null 2>&1
[ ! -e "$TEMPO_BROTLI_CONF" ] && has "$OUT" 'nginx ersetzen'; t $(( $? == 0 )) "Pakete würden nginx ersetzen (nginx.org): übersprungen"
APT_SIM="Inst libnginx-mod-http-brotli-filter"; rm -f "$TEMPO_MODULES_ENABLED"/*; : > "$OUT"; : > "$LOG"; tempo_brotli_apply >/dev/null 2>&1
has "$LOG" '^install_quiet libnginx-mod-http-brotli-filter libnginx-mod-http-brotli-static$'; t $(( $? == 0 )) "Brotli: Pakete filter + static installiert"
has "$TEMPO_BROTLI_CONF" '^brotli on;$' && has "$TEMPO_BROTLI_CONF" '^brotli_comp_level 5;$' && has "$TEMPO_BROTLI_CONF" '^brotli_static on;$'; t $(( $? == 0 )) "Brotli-Datei: on, Stufe 5, static on"
has "$TEMPO_BROTLI_CONF" '^brotli_types text/plain application/json;$' && has "$TEMPO_BROTLI_CONF" '^gzip_types text/plain application/json;$'; t $(( $? == 0 )) "gleiche MIME-Typen wie die vorhandene gzip-Konfiguration"
! has "$TEMPO_BROTLI_CONF" '^gzip on;$' && has "$TEMPO_BROTLI_CONF" '^gzip_vary on;$'; t $(( $? == 0 )) "gzip bleibt; schon gesetzte Direktiven (gzip on) werden nicht doppelt geschrieben"
has "$TEMPO_NGINX_SITES/ghostnode.conf" 'proxy_set_header Accept-Encoding "";'; t $(( $? == 0 )) "Server-Block: nginx komprimiert selbst (Accept-Encoding leer an Apache)"
cmp -s "$TEMPO_NGINX_SITES/sse.conf" "$T/sites.orig/sse.conf" && cmp -s "$TEMPO_NGINX_SITES/fremd.conf" "$T/sites.orig/fremd.conf"; t $(( $? == 0 )) "SSE-Blöcke und fremde Dateien bleiben unberührt"
has "$LOG" '^svc reload nginx$' && has "$LOG" '^nginx -t$'; t $(( $? == 0 )) "nginx -t, dann Reload"
: > "$LOG"; S1=$(snap); tempo_brotli_apply >/dev/null 2>&1; is "$(snap)" "$S1" "Brotli zweimal: unverändert"; is "$(cnt "$LOG" '^svc reload')" "0" "Brotli zweimal: kein Reload"
is "$(cnt "$TEMPO_NGINX_SITES/ghostnode.conf" 'Accept-Encoding')" "1" "Accept-Encoding steht nur einmal"
# nginx -t schlägt fehl → alles zurück
printf '%s\n' 'TEMPO_BROTLI=off' > "$TEMPO_CONF"; tempo_load; tempo_brotli_apply >/dev/null 2>&1
[ ! -e "$TEMPO_BROTLI_CONF" ] && ! has "$TEMPO_NGINX_SITES/ghostnode.conf" 'Accept-Encoding'; t $(( $? == 0 )) "Brotli aus: Datei und Zeile weg"
cmp -s "$TEMPO_NGINX_SITES/ghostnode.conf" "$T/sites.orig/ghostnode.conf"; t $(( $? == 0 )) "Brotli aus: Server-Block wie vorher"
printf '%s\n' 'TEMPO_BROTLI=on' > "$TEMPO_CONF"; tempo_load; touch "$T/nginx_fail"; : > "$LOG"; : > "$OUT"; tempo_brotli_apply >/dev/null 2>&1; rm -f "$T/nginx_fail"
[ ! -e "$TEMPO_BROTLI_CONF" ] && cmp -s "$TEMPO_NGINX_SITES/ghostnode.conf" "$T/sites.orig/ghostnode.conf"; t $(( $? == 0 )) "nginx -t schlägt fehl: Datei und Server-Block zurückgenommen"
has "$OUT" 'WARN Brotli: nginx -t schlug fehl' && ! has "$LOG" '^svc reload'; t $(( $? == 0 )) "nginx -t schlägt fehl: Warnung, kein Reload"
# Rückgang bei „aus“ + fehlerhaftem nginx -t: alte Dateien kommen wieder
tempo_brotli_apply >/dev/null 2>&1; printf '%s\n' 'TEMPO_BROTLI=off' > "$TEMPO_CONF"; tempo_load; touch "$T/nginx_fail"; tempo_brotli_apply >/dev/null 2>&1; rm -f "$T/nginx_fail"
is "$(cnt "$TEMPO_BROTLI_CONF" '^brotli on;$')" "1" "aus mit fehlerhaftem nginx -t: Brotli-Datei bleibt (alter Stand)"
tempo_brotli_apply >/dev/null 2>&1; rm -f "$TEMPO_BROTLI_CONF"
grep -q 'TEMPO_BROTLI_CONF:-/etc/nginx/conf.d/90-ghostnode-tempo-brotli.conf' "$HERE/../../server/module/04-web.sh"; t $(( $? == 0 )) "nginx_site schreibt Accept-Encoding bei bestehender Brotli-Datei (bleibt nach certs/install erhalten)"
command() { if [ "$1 $2" = "-v nginx" ]; then return 1; fi; builtin command "$@"; }; : > "$OUT"; printf '%s\n' 'TEMPO_BROTLI=on' > "$TEMPO_CONF"; tempo_load; tempo_brotli_apply >/dev/null 2>&1; unset -f command
has "$OUT" 'kein nginx'; t $(( $? == 0 )) "ohne nginx (Apache vorne): übersprungen"

# ================================================================ HTTP/2 in den nginx-Server-Blöcken (04-web.sh)
NGINX_VER=1.28.0; is "$(nginx_h2_mode)" "new" "nginx 1.28.0: neue Syntax (http2 on;)"
NGINX_VER=1.25.1; is "$(nginx_h2_mode)" "new" "nginx 1.25.1: neue Syntax"
NGINX_VER=1.25.0; is "$(nginx_h2_mode)" "old" "nginx 1.25.0: alte Syntax (listen … http2)"
NGINX_VER=1.24.0; is "$(nginx_h2_mode)" "old" "nginx 1.24.0: alte Syntax"
NGINX_VER=2.0.1; is "$(nginx_h2_mode)" "new" "nginx 2.x: neue Syntax"
NGINX_VER=; is "$(nginx_h2_mode)" "unknown" "Version nicht lesbar: unverändert"; is "$(nginx_h2_listen)$(nginx_h2_on)" "" "unbekannte Version: keine Zusatzzeilen"
NGINX_VER=1.28.0; is "$(nginx_h2_listen)" "" "neu: kein Suffix an der listen-Zeile"; is "$(nginx_h2_on)" "    http2 on;" "neu: eigene Zeile http2 on;"
NGINX_VER=1.24.0; is "$(nginx_h2_listen)" " http2" "alt: Suffix  http2 an der listen-Zeile"; is "$(nginx_h2_on)" "" "alt: keine eigene Zeile"
SITES=$FS/h2sites; mkdir -p "$SITES"; NGINX_SITES_DIR=$SITES
printf '%s\n' '# erzeugt von ghostnode-root.sh – x' 'server {' '    listen 80;' '}' 'server {' '    listen 443 ssl;' '    listen [::]:443 ssl;' '    server_name a.example;' '}' > "$SITES/a.conf"
printf '%s\n' '# erzeugt von ghostnode-root.sh – default' 'server {' '    listen 443 ssl default_server;' '    ssl_reject_handshake on;' '}' > "$SITES/00-default.conf"
printf '%s\n' 'server {' '    listen 443 ssl;' '}' > "$SITES/fremd.conf"
cp -a "$SITES" "$T/h2.orig"; NGINX_VER=1.28.0; : > "$LOG"; : > "$OUT"; nginx_h2_migrate >/dev/null 2>&1
is "$(cnt "$SITES/a.conf" '^    http2 on;$')" "1" "migrate (neu): http2 on; einmal je Server-Block, nach den listen-Zeilen"
awk '/listen \[::\]:443 ssl;/ {getline n; print n}' "$SITES/a.conf" | grep -q 'http2 on;'; t $(( $? == 0 )) "migrate (neu): direkt hinter der letzten listen-Zeile"
cmp -s "$SITES/00-default.conf" "$T/h2.orig/00-default.conf" && cmp -s "$SITES/fremd.conf" "$T/h2.orig/fremd.conf"; t $(( $? == 0 )) "migrate: Standard-Block (reject) und fremde Dateien bleiben"
has "$LOG" '^nginx -t$' && has "$LOG" '^svc reload nginx$'; t $(( $? == 0 )) "migrate: nginx -t, dann Reload"
: > "$LOG"; S1=$(snap); nginx_h2_migrate >/dev/null 2>&1; is "$(snap)" "$S1" "migrate zweimal: unverändert"; is "$(cnt "$LOG" '^svc reload')" "0" "migrate zweimal: kein Reload"
rm -rf "$SITES"; cp -a "$T/h2.orig" "$SITES"; touch "$T/nginx_fail"; : > "$LOG"; : > "$OUT"; nginx_h2_migrate >/dev/null 2>&1; rm -f "$T/nginx_fail"
cmp -s "$SITES/a.conf" "$T/h2.orig/a.conf"; t $(( $? == 0 )) "migrate: nginx -t schlägt fehl → Server-Block wie vorher"
has "$OUT" 'WARN nginx: HTTP/2 nicht eingeschaltet' && ! has "$LOG" '^svc reload'; t $(( $? == 0 )) "migrate: Fehler gemeldet, kein Reload"
NGINX_VER=1.24.0; nginx_h2_migrate >/dev/null 2>&1
is "$(cnt "$SITES/a.conf" 'listen (\[::\]:)?443 ssl http2;')" "2" "migrate (alt): listen … ssl http2; in beiden Zeilen"
grep -q 'default_server;' "$SITES/00-default.conf" && ! grep -q http2 "$SITES/00-default.conf"; t $(( $? == 0 )) "migrate (alt): Standard-Block bleibt"
NGINX_VER=
# alle Generatoren benutzen die Helfer (keine festen „listen 443 ssl;“ mehr außer dem Standard-Block)
! grep -n 'echo "    listen 443 ssl;"' "$HERE"/../../server/module/*.sh | grep -q .; t $(( $? == 0 )) "alle Server-Block-Generatoren schreiben die listen-Zeile über nginx_h2_listen"
[ "$(grep -l 'nginx_h2_on' "$HERE"/../../server/module/*.sh | wc -l)" -ge 8 ]; t $(( $? == 0 )) "alle Generatoren hängen nginx_h2_on an (8 Module inkl. Definition)"
root_grep -q 'nginx_h2_migrate ||'; t $(( $? == 0 )) "update zieht vorhandene Blöcke nach (nginx_h2_migrate)"
# HTTP/2-Hotfix: Apache kündigt „Upgrade: h2,h2c“ an – nginx muss das ausblenden, sonst kommen HTTP/2-Antworten leer an
printf '%s\n' '# erzeugt von ghostnode-root.sh – w' 'server {' '    location / {' '        proxy_pass http://127.0.0.1:18080;' '        proxy_set_header Connection "";' '    }' '    location /live {' '        proxy_set_header Connection "upgrade";' '    }' '}' > "$SITES/w.conf"
printf '%s\n' 'server {' '    proxy_set_header Connection "";' '}' > "$SITES/fremd2.conf"
cp -a "$SITES" "$T/up.orig"; : > "$LOG"; : > "$OUT"; nginx_upgrade_migrate >/dev/null 2>&1
is "$(cnt "$SITES/w.conf" '^        proxy_hide_header Upgrade;$')" "1" "Upgrade-Hotfix: proxy_hide_header Upgrade; einmal hinter Connection \"\""
awk '/proxy_set_header Connection "";/ {getline n; print n}' "$SITES/w.conf" | grep -q 'proxy_hide_header Upgrade;'; t $(( $? == 0 )) "Upgrade-Hotfix: direkt hinter Connection \"\" (gleiche Einrückung)"
cmp -s "$SITES/fremd2.conf" "$T/up.orig/fremd2.conf"; t $(( $? == 0 )) "Upgrade-Hotfix: fremde Dateien bleiben"
! grep -A1 'Connection "upgrade"' "$SITES/w.conf" | grep -q hide; t $(( $? == 0 )) "Upgrade-Hotfix: WebSocket-Block (Connection upgrade) bleibt"
has "$LOG" '^nginx -t$' && has "$LOG" '^svc reload nginx$'; t $(( $? == 0 )) "Upgrade-Hotfix: nginx -t, dann Reload"
: > "$LOG"; S1=$(snap); nginx_upgrade_migrate >/dev/null 2>&1; is "$(snap)" "$S1" "Upgrade-Hotfix zweimal: unverändert"; is "$(cnt "$LOG" '^svc reload')" "0" "Upgrade-Hotfix zweimal: kein Reload"
rm -rf "$SITES"; cp -a "$T/up.orig" "$SITES"; touch "$T/nginx_fail"; : > "$LOG"; : > "$OUT"; nginx_upgrade_migrate >/dev/null 2>&1; rm -f "$T/nginx_fail"
cmp -s "$SITES/w.conf" "$T/up.orig/w.conf" && has "$OUT" 'WARN nginx: Upgrade-Kopfzeile nicht ausgeblendet' && ! has "$LOG" '^svc reload'; t $(( $? == 0 )) "Upgrade-Hotfix: nginx -t schlägt fehl → alter Stand, Warnung, kein Reload"
rm -f "$SITES/w.conf" "$SITES/fremd2.conf"
root_grep -q 'nginx_upgrade_migrate ||'; t $(( $? == 0 )) "update zieht den Upgrade-Hotfix nach"
grep -q 'echo "        proxy_hide_header Upgrade;"' "$HERE"/../../server/module/04-web.sh; t $(( $? == 0 )) "neue Server-Blöcke blenden Upgrade aus"
grep -q '^Protocols http/1.1$' "$HERE"/../../server/module/04-web.sh; t $(( $? == 0 )) "Apache hinter nginx: nur HTTP/1.1 (keine h2c-Ankündigung)"
# con.php → conplan.php (Windows-Dateiname): Weiterleitung in neuen und vorhandenen Web-Blöcken
printf '%s\n' '# erzeugt von ghostnode-root.sh – w' 'server {' '    location /live/ {' '        proxy_pass http://127.0.0.1:1;' '    }' '    location / {' '        proxy_pass http://127.0.0.1:18080;' '    }' '}' > "$SITES/w.conf"
printf '%s\n' 'server {' '    location /live/ {' '    }' '}' > "$SITES/fremd3.conf"
cp -a "$SITES" "$T/con.orig"; : > "$LOG"; : > "$OUT"; nginx_con_migrate >/dev/null 2>&1
is "$(cnt "$SITES/w.conf" '^    location = /con.php \{ return 301 /conplan.php\$is_args\$args; \}$')" "1" "con-Weiterleitung: einmal vor dem /live/-Block"
cmp -s "$SITES/fremd3.conf" "$T/con.orig/fremd3.conf"; t $(( $? == 0 )) "con-Weiterleitung: fremde Dateien bleiben"
has "$LOG" '^nginx -t$' && has "$LOG" '^svc reload nginx$'; t $(( $? == 0 )) "con-Weiterleitung: nginx -t, dann Reload"
: > "$LOG"; S1=$(snap); nginx_con_migrate >/dev/null 2>&1; is "$(snap)" "$S1" "con-Weiterleitung zweimal: unverändert"; is "$(cnt "$LOG" '^svc reload')" "0" "con-Weiterleitung zweimal: kein Reload"
rm -rf "$SITES"; cp -a "$T/con.orig" "$SITES"; touch "$T/nginx_fail"; : > "$LOG"; : > "$OUT"; nginx_con_migrate >/dev/null 2>&1; rm -f "$T/nginx_fail"
cmp -s "$SITES/w.conf" "$T/con.orig/w.conf" && has "$OUT" 'WARN nginx: Weiterleitung /con.php nicht eingerichtet' && ! has "$LOG" '^svc reload'; t $(( $? == 0 )) "con-Weiterleitung: nginx -t schlägt fehl → alter Stand, Warnung, kein Reload"
rm -f "$SITES/w.conf" "$SITES/fremd3.conf"
root_grep -q 'nginx_con_migrate ||'; t $(( $? == 0 )) "update zieht die con-Weiterleitung nach"
grep -q 'location = /con.php { return 301 /conplan.php' "$HERE"/../../server/module/04-web.sh; t $(( $? == 0 )) "neue Web-Blöcke leiten /con.php auf /conplan.php"
# data/ nie ausliefern (Ausweis-Prüfung, Verteidigung in der Tiefe): neue und vorhandene Web-Blöcke
printf '%s\n' '# erzeugt von ghostnode-root.sh – w' 'server {' '    location /live/ {' '        proxy_pass http://127.0.0.1:1;' '    }' '    location / {' '        proxy_pass http://127.0.0.1:18080;' '    }' '}' > "$SITES/w.conf"
printf '%s\n' 'server {' '    location /live/ {' '    }' '}' > "$SITES/fremd4.conf"
cp -a "$SITES" "$T/data.orig"; : > "$LOG"; : > "$OUT"; nginx_data_migrate >/dev/null 2>&1
is "$(cnt "$SITES/w.conf" '^    location \^~ /data/ \{ return 404; \}$')" "1" "data-Sperre: einmal vor dem /live/-Block"
cmp -s "$SITES/fremd4.conf" "$T/data.orig/fremd4.conf"; t $(( $? == 0 )) "data-Sperre: fremde Dateien bleiben"
has "$LOG" '^nginx -t$' && has "$LOG" '^svc reload nginx$'; t $(( $? == 0 )) "data-Sperre: nginx -t, dann Reload"
: > "$LOG"; S1=$(snap); nginx_data_migrate >/dev/null 2>&1; is "$(snap)" "$S1" "data-Sperre zweimal: unverändert"; is "$(cnt "$LOG" '^svc reload')" "0" "data-Sperre zweimal: kein Reload"
rm -rf "$SITES"; cp -a "$T/data.orig" "$SITES"; touch "$T/nginx_fail"; : > "$LOG"; : > "$OUT"; nginx_data_migrate >/dev/null 2>&1; rm -f "$T/nginx_fail"
cmp -s "$SITES/w.conf" "$T/data.orig/w.conf" && has "$OUT" 'WARN nginx: Sperre für /data/ nicht eingerichtet' && ! has "$LOG" '^svc reload'; t $(( $? == 0 )) "data-Sperre: nginx -t schlägt fehl → alter Stand, Warnung, kein Reload"
rm -f "$SITES/w.conf" "$SITES/fremd4.conf"
root_grep -q 'nginx_data_migrate ||'; t $(( $? == 0 )) "update zieht die data-Sperre nach"
grep -q 'RewriteRule ^con\\.php\$ conplan.php \[R=301' "$HERE"/../../.htaccess; t $(( $? == 0 )) ".htaccess leitet con.php auf conplan.php"

# ================================================================ Punkt 4: Mastodon
printf '%s\n' 'TEMPO_MASTODON=on' > "$TEMPO_CONF"; tempo_load; : > "$OUT"; : > "$LOG"
tempo_mstdn_apply >/dev/null 2>&1; has "$OUT" 'OK Mastodon: übersprungen \(nicht eingerichtet'; t $(( $? == 0 )) "Mastodon nicht installiert: übersprungen"
! has "$LOG" 'mstdn_dc'; t $(( $? == 0 )) "Mastodon nicht installiert: nichts angefasst"
printf 'MSTDN_HOST=social.example.org\n' > "$MSTDN_CONF"; chmod 640 "$MSTDN_CONF"; printf 'LOCAL_DOMAIN=social.example.org\nMAX_THREADS=7\nSECRET_KEY_BASE=abc\n' > "$MSTDN_ENV"; chmod 600 "$MSTDN_ENV"
: > "$OUT"; : > "$LOG"; tempo_mstdn_apply >/dev/null 2>&1
is "$(mstdn_env_get WEB_CONCURRENCY)/$(mstdn_env_get SIDEKIQ_CONCURRENCY)/$(mstdn_env_get DB_POOL)" "2/15/15" "Mastodon (8 GB/4 Kerne): WEB_CONCURRENCY 2, SIDEKIQ_CONCURRENCY 15, DB_POOL 15 in mastodon.env"
is "$(mstdn_env_get MAX_THREADS)" "7" "von Hand gesetzter Wert (MAX_THREADS=7) bleibt"
is "$(mstdn_env_get SECRET_KEY_BASE)" "abc" "Geheimnisse in mastodon.env bleiben"
has "$LOG" '^mstdn_dc up -d --force-recreate web sidekiq$'; t $(( $? == 0 )) "nur web und sidekiq werden neu erstellt"
: > "$LOG"; S1=$(snap); tempo_mstdn_apply >/dev/null 2>&1; is "$(snap)" "$S1" "Mastodon zweimal: unverändert"; ! has "$LOG" 'mstdn_dc'; t $(( $? == 0 )) "Mastodon zweimal: keine Container neu erstellt"
printf '%s\n' 'TEMPO_MASTODON=off' > "$TEMPO_CONF"; tempo_load; : > "$LOG"; tempo_mstdn_apply >/dev/null 2>&1
is "$(mstdn_env_get WEB_CONCURRENCY)$(mstdn_env_get SIDEKIQ_CONCURRENCY)$(mstdn_env_get DB_POOL)" "" "Mastodon aus: nur die selbst gesetzten Werte entfernt"
is "$(mstdn_env_get MAX_THREADS)" "7" "Mastodon aus: Handwert bleibt"
has "$LOG" '^mstdn_dc up -d --force-recreate web sidekiq$'; t $(( $? == 0 )) "Mastodon aus: Container neu erstellt"

# frühere Version schrieb SIDEKIQ_THREADS (falscher Name) → wird entfernt, richtiger Name gesetzt
printf '%s\n' 'TEMPO_MASTODON=on' > "$TEMPO_CONF"; tempo_load; printf 'LOCAL_DOMAIN=social.example.org\nSIDEKIQ_THREADS=15\nWEB_CONCURRENCY=2\n' > "$MSTDN_ENV"; tempo_state_put mastodon.keys "WEB_CONCURRENCY MAX_THREADS SIDEKIQ_THREADS DB_POOL"
: > "$LOG"; tempo_mstdn_apply >/dev/null 2>&1
is "$(mstdn_env_get SIDEKIQ_THREADS)|$(mstdn_env_get SIDEKIQ_CONCURRENCY)" "|15" "alte SIDEKIQ_THREADS-Zeile entfernt, SIDEKIQ_CONCURRENCY gesetzt"
printf '%s\n' 'TEMPO_MASTODON=off' > "$TEMPO_CONF"; tempo_load; tempo_mstdn_apply >/dev/null 2>&1; is "$(mstdn_env_get SIDEKIQ_CONCURRENCY)" "" "aus: SIDEKIQ_CONCURRENCY entfernt"
printf 'LOCAL_DOMAIN=x\nSIDEKIQ_THREADS=15\n' > "$MSTDN_ENV"; tempo_state_put mastodon.keys "SIDEKIQ_THREADS"; tempo_mstdn_apply >/dev/null 2>&1; is "$(mstdn_env_get SIDEKIQ_THREADS)" "" "aus: auch eine alte SIDEKIQ_THREADS-Zeile verschwindet"

# ================================================================ Punkt 5: zram
printf '%s\n' 'TEMPO_ZRAM=on' > "$TEMPO_CONF"; tempo_load
printf 'MemTotal: %d kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\nMemAvailable: 100000 kB\n' $((32000 * 1024)) > "$T/meminfo"
printf 'Filename Type Size Used Priority\n/swapfile file 2097148 0 -2\n' > "$TEMPO_PROC_SWAPS"; : > "$OUT"; : > "$LOG"; tempo_zram_apply >/dev/null 2>&1
[ ! -e "$TEMPO_ZRAM_CONF" ] && has "$OUT" 'übersprungen \(32000 MB RAM und Swap vorhanden'; t $(( $? == 0 )) "genug RAM + Platten-Swap: kein zram"
printf 'MemTotal: %d kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\nMemAvailable: 100000 kB\n' $((4000 * 1024)) > "$T/meminfo"; TEMPO_VIRT=openvz; : > "$OUT"; tempo_zram_apply >/dev/null 2>&1
[ ! -e "$TEMPO_ZRAM_CONF" ] && has "$OUT" 'Container/OpenVZ'; t $(( $? == 0 )) "OpenVZ/Container: kein zram"
TEMPO_VIRT=none; ZRAM_PKG=0; : > "$OUT"; tempo_zram_apply >/dev/null 2>&1; [ ! -e "$TEMPO_ZRAM_CONF" ] && has "$OUT" 'systemd-zram-generator gibt es in diesen Paketquellen nicht'; t $(( $? == 0 )) "Paket fehlt: übersprungen"; ZRAM_PKG=1
printf '[zram0]\nzram-size = 99\n' > "$TEMPO_ZRAM_CONF"; : > "$OUT"; tempo_zram_apply >/dev/null 2>&1; is "$(cat "$TEMPO_ZRAM_CONF" | tail -1)" "zram-size = 99" "fremde zram-generator.conf bleibt unberührt"; rm -f "$TEMPO_ZRAM_CONF"
: > "$OUT"; : > "$LOG"; tempo_zram_apply >/dev/null 2>&1
has "$LOG" '^install_quiet systemd-zram-generator$'; t $(( $? == 0 )) "zram: Paket systemd-zram-generator installiert"
has "$TEMPO_ZRAM_CONF" '^zram-size = min\(ram / 2, 4096\)$' && has "$TEMPO_ZRAM_CONF" '^compression-algorithm = zstd$'; t $(( $? == 0 )) "zram: min(RAM/2, 4096), zstd"
has "$TEMPO_SYSCTL_ZRAM" '^vm\.swappiness = 100$'; t $(( $? == 0 )) "zram: swappiness 100 (nur mit zram)"
has "$LOG" 'systemctl start systemd-zram-setup@zram0.service'; t $(( $? == 0 )) "zram: Dienst gestartet"
! has "$LOG" 'swapoff|swapon|mkswap'; t $(( $? == 0 )) "zram: Platten-Swap wird nie angefasst"
printf '%s\n' 'TEMPO_ZRAM=off' > "$TEMPO_CONF"; tempo_load; : > "$LOG"; tempo_zram_apply >/dev/null 2>&1
[ ! -e "$TEMPO_ZRAM_CONF" ] && [ ! -e "$TEMPO_SYSCTL_ZRAM" ]; t $(( $? == 0 )) "zram aus: Dateien weg"
has "$LOG" 'sysctl -w vm.swappiness=60' && has "$LOG" 'systemctl stop systemd-zram-setup@zram0.service'; t $(( $? == 0 )) "zram aus: Dienst gestoppt, swappiness 60 zurück"
rm -f "$TEMPO_PROC_SWAPS"; printf '%s\n' 'TEMPO_ZRAM=on' > "$TEMPO_CONF"; tempo_load; printf 'MemTotal: %d kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\nMemAvailable: 1 kB\n' $((32000 * 1024)) > "$T/meminfo"; : > "$LOG"; tempo_zram_apply >/dev/null 2>&1
[ -e "$TEMPO_ZRAM_CONF" ]; t $(( $? == 0 )) "viel RAM, aber gar kein Swap: zram wird eingerichtet"
printf '%s\n' 'TEMPO_ZRAM=off' > "$TEMPO_CONF"; tempo_load; tempo_zram_apply >/dev/null 2>&1

# ================================================================ tempo_server (install/update)
printf 'MemTotal: %d kB\nMemAvailable: 1000000 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n' $((8192 * 1024)) > "$T/meminfo"
rm -f "$TEMPO_CONF"; printf '%s\n' "$POOL0" > "$TEMPO_POOL"; rm -f "$TEMPO_FPM_INI"; rm -rf "$TEMPO_STATE_DIR"; : > "$OUT"; : > "$LOG"; S1=$(snap)
tempo_server >/dev/null 2>&1; is "$(snap)" "$S1" "update ohne eingeschaltete Punkte: nichts geändert"; [ ! -s "$OUT" ]; t $(( $? == 0 )) "update ohne eingeschaltete Punkte: still"
! has "$LOG" 'svc'; t $(( $? == 0 )) "update ohne eingeschaltete Punkte: kein Dienst angefasst"
printf '%s\n' 'TEMPO=off' 'TEMPO_OPCACHE=on' > "$TEMPO_CONF"; : > "$OUT"; tempo_server >/dev/null 2>&1; has "$OUT" 'OK abgeschaltet \(TEMPO=off' && [ ! -e "$TEMPO_FPM_INI" ]; t $(( $? == 0 )) "TEMPO=off: alles aus, nichts geschrieben"
printf '%s\n' 'TEMPO_OPCACHE=on' 'TEMPO_SLOWLOG=on' 'TEMPO_BBR=on' 'TEMPO_ZRAM=on' > "$TEMPO_CONF"; echo "reno cubic bbr" > "$TEMPO_CC_FILE"; HAS_SYSTEMD=0; : > "$LOG"; : > "$OUT"
tempo_server >/dev/null 2>&1; HAS_SYSTEMD=1
[ -e "$TEMPO_FPM_INI" ] && [ -e "$TEMPO_SYSCTL" ] && has "$TEMPO_POOL" slowlog; t $(( $? == 0 )) "update wendet eingeschaltete Punkte an (opcache, slowlog, bbr)"
has "$OUT" 'zram: übersprungen \(kein systemd'; t $(( $? == 0 )) "zram ohne systemd: übersprungen"
is "$(cnt "$LOG" '^svc reload php8.3-fpm$')" "1" "opcache + slowlog: PHP-FPM nur einmal neu geladen"
: > "$LOG"; S1=$(snap); HAS_SYSTEMD=0; tempo_server >/dev/null 2>&1; HAS_SYSTEMD=1; is "$(snap)" "$S1" "update zweimal: nichts ändert sich"; is "$(cnt "$LOG" '^svc reload')" "0" "update zweimal: kein Neuladen"
# von Hand auf off gestellt → beim nächsten update zurückgenommen
printf '%s\n' 'TEMPO_BBR=off' > "$TEMPO_CONF"; HAS_SYSTEMD=0; tempo_server >/dev/null 2>&1; HAS_SYSTEMD=1
[ ! -e "$TEMPO_SYSCTL" ] && [ ! -e "$TEMPO_FPM_INI" ] && ! has "$TEMPO_POOL" 'slowlog|opcache'; t $(( $? == 0 )) "Punkte, die in tempo.conf auf off stehen, werden beim update zurückgenommen"
is "$(cat "$TEMPO_POOL")" "$POOL0" "Pool danach wieder wie am Anfang"

# ================================================================ check (nur lesen)
rm -f "$TEMPO_CONF"; echo "reno cubic bbr" > "$TEMPO_CC_FILE"; SYS_CC=cubic
printf 'Filename Type Size Used Priority\n' > "$TEMPO_PROC_SWAPS"
printf 'MemTotal: %d kB\nMemAvailable: 300000 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n' $((8192 * 1024)) > "$T/meminfo"
FPMLOG=$FS/php8.3-fpm.log; TEMPO_FPM_LOG=$FPMLOG; printf '%s\n' '[07-Dec-2026 10:00:00] WARNING: [pool ghostnode] server reached pm.max_children setting (24), consider raising it' > "$FPMLOG"
printf '%s\n' '[07-Dec-2026 10:01:00]  [pool ghostnode] pid 1' 'script_filename = /var/www/x/slow.php' > "$TEMPO_PHP_SLOWLOG"
S1=$(snap); tempo_check > "$T/check.txt" 2>&1; is "$(snap)" "$S1" "check ändert keine Datei"
has "$T/check.txt" 'Das bremst bei dir'; t $(( $? == 0 )) "check: Liste „Das bremst bei dir“"
has "$T/check.txt" 'ghostnode tempo an opcache' && has "$T/check.txt" 'ghostnode tempo an bbr' && has "$T/check.txt" 'ghostnode tempo an brotli' && has "$T/check.txt" 'ghostnode tempo an zram'; t $(( $? == 0 )) "check: nennt die passenden Befehle (opcache, bbr, brotli, zram)"
has "$T/check.txt" "max_children erreicht" && has "$T/check.txt" "slow.php"; t $(( $? == 0 )) "check: max_children-Meldungen und Slowlog ausgewertet"
has "$T/check.txt" 'Trefferquote nur 95 %|Trefferquote 95' && has "$T/check.txt" '12 langsame Abfragen' && has "$T/check.txt" 'Verbindungen: höchstens 140 von 151'; t $(( $? == 0 )) "check: Datenbank (Puffer 95 %, 12 langsame Abfragen, Verbindungen)"
has "$T/check.txt" 'I/O-Wartezeit der CPU 23 %'; t $(( $? == 0 )) "check: I/O-Wait aus vmstat (letzte Messung)"
has "$T/check.txt" 'kein Swap und kein zram' && has "$T/check.txt" 'TCP: cubic'; t $(( $? == 0 )) "check: RAM/Swap/zram und TCP"
has "$T/check.txt" 'kein HTTP/2' && has "$T/check.txt" 'nur gzip'; t $(( $? == 0 )) "check: HTTP/2 und Brotli live geprüft"
printf 'LOCAL_DOMAIN=x\n' > "$MSTDN_ENV"; tempo_check > "$T/check2.txt" 2>&1; has "$T/check2.txt" 'ghostnode-mastodon-web-1' && has "$T/check2.txt" 'ghostnode tempo an mastodon'; t $(( $? == 0 )) "check: Mastodon-Container-Speicher + Hinweis"
# OPcache live über cgi-fcgi-Attrappe
python3 -c 'import socket,sys;s=socket.socket(socket.AF_UNIX);s.bind(sys.argv[1])' "$FS/fpm.sock" 2>/dev/null; TEMPO_SOCK=$FS/fpm.sock
cgi-fcgi() { printf 'Content-type: text/plain\r\n\r\non=1\nused=1000\nfree=%d\nwasted=0.1\nhits=900\nmisses=100\nkeys=100\nmaxkeys=200\nrestarts=2\noom=1\n' $((2 * 1048576)); }
tempo_check > "$T/check3.txt" 2>&1; has "$T/check3.txt" 'Treffer nur 90 %' && has "$T/check3.txt" 'OPcache-Speicher ist knapp' && has "$T/check3.txt" 'Neustarts: 2'; t $(( $? == 0 )) "check: OPcache live (Treffer 90 %, Speicher knapp, Neustarts)"
unset -f cgi-fcgi
# alles gut → keine Hinweise
printf 'MemTotal: %d kB\nMemAvailable: 6000000 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n' $((8192 * 1024)) > "$T/meminfo"
printf 'Filename Type Size Used Priority\n/dev/zram0 partition 4000000 0 100\n' > "$TEMPO_PROC_SWAPS"; SYS_CC=bbr; : > "$FPMLOG"; : > "$TEMPO_PHP_SLOWLOG"; rm -f "$MSTDN_CONF"
vmstat() { printf '%s\n' "x" " r  b   swpd   free   buff  cache   si   so    bi    bo   in   cs us sy id wa st" " 1  0      0 1 1 1    0    0     0     0  100  100  5  2 80 1  0" " 1  0      0 1 1 1    0    0     0     0  100  100  5  2 80 1  0"; }
tune_db_sql() { case "$1" in *buffer_pool_read_requests*) echo "x 1000000" ;; *buffer_pool_reads*) echo "x 100" ;; *Slow_queries*) echo "x 0" ;; *"@@max_connections"*) echo 151 ;; *Max_used_connections*) echo "x 20" ;; esac; }
CURL_OUT=$'HTTP/2 200\ncontent-encoding: br\n'
echo "opcache.enable=1" > "$TEMPO_FPM_INI"; tempo_check > "$T/check4.txt" 2>&1
has "$T/check4.txt" 'Nichts Auffälliges' || { sed -n '/bremst/,$p' "$T/check4.txt" | head -8; false; }; t $(( $? == 0 )) "check: gesunder Server → „Nichts Auffälliges gefunden“"
# status
tempo_status > "$T/st.txt" 2>&1; is "$(grep -cE '^  [1-6] ' "$T/st.txt")" "6" "status: sechs Punkte aufgelistet"
# Befehle
( ARGS=(); cmd_tempo ) >/dev/null 2>&1; t $(( $? == 0 )) "tempo ohne Unterbefehl = status"
( ARGS=(an gibtsnicht); cmd_tempo ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Punkt wird abgelehnt"
( ARGS=(wirr); cmd_tempo ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl wird abgelehnt"
rm -f "$TEMPO_CONF"; printf '%s\n' "$POOL0" > "$TEMPO_POOL"
( ARGS=(an); cmd_tempo ) >/dev/null 2>&1; k=0; for n in OPCACHE BBR BROTLI MASTODON ZRAM SLOWLOG; do has "$TEMPO_CONF" "^TEMPO_$n=on\$" && k=$((k + 1)); done; is "$k" "6" "„an“ ohne Punkt schaltet alle sechs ein"
( ARGS=(aus brotli 2); cmd_tempo ) >/dev/null 2>&1; has "$TEMPO_CONF" '^TEMPO_BROTLI=off$' && has "$TEMPO_CONF" '^TEMPO_BBR=off$' && has "$TEMPO_CONF" '^TEMPO_OPCACHE=on$'; t $(( $? == 0 )) "„aus brotli 2“ schaltet nur diese beiden aus (Name und Nummer)"

# PHP 8.5: OPcache ist fest eingebaut (kein Paket php8.5-opcache) – darf nicht als „fehlt“ gelten
( unset TEMPO_FPM_INI; tempo_opcache_avail 8.5 ); t $(( $? == 0 )) "OPcache ab PHP 8.5 eingebaut → nutzbar ohne Paket"
( unset TEMPO_FPM_INI; tempo_opcache_avail 9.1 ); t $(( $? == 0 )) "OPcache auch in späteren Versionen eingebaut"
( unset TEMPO_FPM_INI; tempo_opcache_avail 7.9 ); t $(( $? != 0 )) "PHP < 8.5 ohne opcache.ini → fehlt (Hinweis aufs Paket)"
( unset TEMPO_FPM_INI; tempo_opcache_avail '8.5;x' ); t $(( $? != 0 )) "ungültige Versionsangabe → nicht nutzbar"
echo "tempo_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
