# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-tempo: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).
# Befehl „ghostnode tempo check|an|aus|status|reset“ (Speedboost). Baut auf gn-tune (07-tune.sh) auf: PHP-FPM pm.* und MariaDB-Puffer
# stellt weiterhin tune_server ein – hier nur das, was dort NICHT liegt (OPcache, BBR, Brotli, Mastodon-Größen, zram, Messprotokolle).
# Eigene Umsetzung; gelesen wurden nur die Handbücher: PHP-Handbuch „OPcache Configuration“, php-fpm.conf (slowlog), Linux-Kernel
# Documentation/networking/ip-sysctl, systemd zram-generator.conf(5), nginx-Module ngx_http_gzip/ngx_brotli (Ausgangsbeschreibung), Mastodon-Handbuch
# „Scaling up your server“ (WEB_CONCURRENCY, MAX_THREADS, SIDEKIQ_CONCURRENCY, DB_POOL).

# >>> gn-tempo (Block wird von tools/tests/tempo_root_test.sh herausgelöst und mit Mocks geprüft; nutzt tune_* aus gn-tune und mstdn_* aus gn-mastodon)
# Einstellungen: /etc/ghostnode/tempo.conf – nur KEY=on|off bzw. Zahlen, nie als Script ausgeführt (zusätzlich Prüfung mit conf_source_ok).
#   TEMPO=off (alles aus) · TEMPO_OPCACHE TEMPO_BBR TEMPO_BROTLI TEMPO_MASTODON TEMPO_ZRAM TEMPO_SLOWLOG = on|off (Standard: off, bis „ghostnode tempo an“)
#   TEMPO_JIT=on (OPcache-JIT, Standard aus) · TEMPO_OPCACHE_VALIDATE=on (Dateien weiter auf Änderung prüfen, 60 s – statt Reset beim Deploy)
#   TEMPO_OPCACHE_MB=… · TEMPO_ZRAM_MB=…
TEMPO_CONF=${TEMPO_CONF:-${CONF_DIR:-/etc/ghostnode}/tempo.conf}
TEMPO_STATE_DIR=${TEMPO_STATE_DIR:-/var/lib/ghostnode/tempo}
TEMPO_NAMES=(opcache bbr brotli mastodon zram slowlog)   # Punkt 1 … 6
TEMPO_KEYS=(TEMPO TEMPO_OPCACHE TEMPO_BBR TEMPO_BROTLI TEMPO_MASTODON TEMPO_ZRAM TEMPO_SLOWLOG TEMPO_JIT TEMPO_OPCACHE_VALIDATE TEMPO_OPCACHE_MB TEMPO_ZRAM_MB)
TEMPO_BROTLI_CONF=${TEMPO_BROTLI_CONF:-/etc/nginx/conf.d/90-ghostnode-tempo-brotli.conf}   # nginx_site (gn-web) schreibt „Accept-Encoding "" “ nur, wenn diese Datei existiert
TEMPO_SYSCTL=${TEMPO_SYSCTL:-/etc/sysctl.d/90-ghostnode-tempo.conf}
TEMPO_SYSCTL_ZRAM=${TEMPO_SYSCTL_ZRAM:-/etc/sysctl.d/90-ghostnode-tempo-zram.conf}
TEMPO_ZRAM_CONF=${TEMPO_ZRAM_CONF:-/etc/systemd/zram-generator.conf}
TEMPO_LOGROTATE=${TEMPO_LOGROTATE:-/etc/logrotate.d/ghostnode-tempo}
TEMPO_PHP_SLOWLOG=${TEMPO_PHP_SLOWLOG:-/var/log/ghostnode-php-slow.log}
TEMPO_DB_SLOWLOG=${TEMPO_DB_SLOWLOG:-/var/log/mysql/ghostnode-slow.slowlog}   # nie *.log: das MariaDB-Paket rotiert /var/log/mysql/*.log selbst, ein zweiter Eintrag ist für logrotate ein Fehler
TEMPO_DB_SLOWLOG_ALT=${TEMPO_DB_SLOWLOG_ALT:-/var/log/mysql/ghostnode-slow.log}   # Name bis 24.12.2026
TEMPO_MARK="# erzeugt von ghostnode tempo"
tempo_load() {   # tempo.conf lesen → TP_<SCHLÜSSEL>; unsichere Datei (nicht root-eigen / schreibbar) → ignoriert, alles bleibt aus
    local line k v
    for k in "${TEMPO_KEYS[@]}"; do printf -v "TP_$k" '%s' ''; done
    [ -r "$TEMPO_CONF" ] || return 0
    ( conf_source_ok "$TEMPO_CONF" ) >&2 || { echo "  Hinweis: $TEMPO_CONF wird wegen unsicherer Rechte ignoriert – alle Speedboost-Punkte bleiben aus." >&2; return 0; }
    while IFS= read -r line || [ -n "$line" ]; do
        line=${line%%#*}
        [[ "$line" =~ ^[[:space:]]*([A-Z_]+)[[:space:]]*=[[:space:]]*[\"\']?([A-Za-z0-9]*)[\"\']?[[:space:]]*$ ]] || continue
        k=${BASH_REMATCH[1]}; v=${BASH_REMATCH[2]}
        case " ${TEMPO_KEYS[*]} " in *" $k "*) ;; *) continue ;; esac
        case "$k" in
            TEMPO_OPCACHE_MB|TEMPO_ZRAM_MB) [[ "$v" =~ ^[0-9]{1,6}$ ]] || continue; v=$((10#$v)) ;;
            *) case "${v,,}" in on|an|1|ja|yes) v=on ;; off|aus|0|nein|no) v=off ;; *) continue ;; esac ;;
        esac
        printf -v "TP_$k" '%s' "$v"
    done < "$TEMPO_CONF"
    return 0
}
tempo_on() {   # tempo_on NAME → 0 wenn der Punkt an ist (und TEMPO nicht ganz aus)
    local k="TP_TEMPO_${1^^}"
    [ "${TP_TEMPO:-on}" != off ] && [ "${!k:-off}" = on ]
}
tempo_item() {   # tempo_item WORT → Name des Punktes (Nummer 1–6, Name oder Kurzname), sonst leer
    case "${1,,}" in
        1|opcache|php) echo opcache ;; 2|bbr|tcp) echo bbr ;; 3|brotli) echo brotli ;; 4|mastodon|mstdn) echo mastodon ;;
        5|zram|swap) echo zram ;; 6|slowlog|slow|messen) echo slowlog ;; *) echo "" ;;
    esac
}
tempo_conf_set() {   # tempo_conf_set SCHLÜSSEL on|off – Zeile setzen (Rest der Datei bleibt), Datei root:root 0644
    local k=$1 v=$2 tmp
    install -d -m 0750 "$(dirname "$TEMPO_CONF")" 2>/dev/null || true
    if [ ! -f "$TEMPO_CONF" ]; then
        printf '%s\n' "# GhostNode – Speedboost (ghostnode tempo). Nur KEY=on|off bzw. Zahlen; wird nie als Script ausgeführt." \
            "# Punkte: TEMPO_OPCACHE TEMPO_BBR TEMPO_BROTLI TEMPO_MASTODON TEMPO_ZRAM TEMPO_SLOWLOG   Weiteres: TEMPO=off, TEMPO_JIT=on, TEMPO_OPCACHE_VALIDATE=on, TEMPO_OPCACHE_MB=…, TEMPO_ZRAM_MB=…" > "$TEMPO_CONF"
    fi
    tmp=$(mktemp "$TEMPO_CONF.XXXXXX")
    GN_K=$k GN_V=$v awk 'BEGIN{k=ENVIRON["GN_K"]; v=ENVIRON["GN_V"]} $0 ~ "^[[:space:]]*" k "[[:space:]]*=" { if (!d) print k "=" v; d=1; next } {print} END{ if (!d) print k "=" v }' "$TEMPO_CONF" > "$tmp"
    chmod 644 "$tmp"; chown root:root "$tmp" 2>/dev/null || true; mv -f "$tmp" "$TEMPO_CONF"
}
tempo_state_get() { [ -s "$TEMPO_STATE_DIR/$1" ] && cat "$TEMPO_STATE_DIR/$1" || true; }
tempo_state_put() { install -d -m 0750 "$TEMPO_STATE_DIR" 2>/dev/null || true; printf '%s\n' "$2" > "$TEMPO_STATE_DIR/$1"; }
tempo_state_del() { rm -f "$TEMPO_STATE_DIR/$1"; }
tempo_virt() { if [ -n "${TEMPO_VIRT+x}" ]; then echo "$TEMPO_VIRT"; else systemd-detect-virt -c 2>/dev/null || true; fi; }   # leer/none = kein Container
tempo_in_container() { local v; v=$(tempo_virt); [ -n "$v" ] && [ "$v" != none ]; }
tempo_pv() { echo "${TEMPO_PV:-$(php_ver)}"; }
tempo_pool() { echo "${TEMPO_POOL:-${TUNE_POOL:-/etc/php/$(tempo_pv)/fpm/pool.d/ghostnode.conf}}"; }
tempo_fpm_ini() { echo "${TEMPO_FPM_INI:-/etc/php/$(tempo_pv)/fpm/conf.d/90-ghostnode-tempo.ini}"; }
tempo_pkg_candidate() { local c; c=$(apt-cache policy "$1" 2>/dev/null | awk '/Candidate:/ {print $2; exit}'); [ -n "$c" ] && [ "$c" != "(none)" ]; }
tempo_swap_kb() { awk 'NR>1 && $1 !~ /zram/ {s+=$3} END{printf "%d", s+0}' "${TEMPO_PROC_SWAPS:-/proc/swaps}" 2>/dev/null || echo 0; }   # Platten-Swap (ohne zram)
tempo_zram_active() { grep -q zram "${TEMPO_PROC_SWAPS:-/proc/swaps}" 2>/dev/null; }
tempo_unput() {   # tempo_unput DATEI PRÜFBEFEHL… → 0 entfernt+gültig, 2 war nicht da, 1 ungültig (Datei ist zurück)
    local f=$1 bak; shift
    [ -e "$f" ] || return 2
    bak=$(mktemp); cp -a "$f" "$bak"; rm -f "$f"
    if "$@" >/dev/null 2>&1; then rm -f "$bak"; return 0; fi
    mv -f "$bak" "$f"; return 1
}
tempo_put() {   # tempo_put DATEI INHALTSDATEI|"" PRÜFBEFEHL… → 0 geändert+gültig, 2 unverändert, 1 ungültig (alter Stand ist zurück); leerer Inhalt = Datei entfernen
    local f=$1 new=$2; shift 2
    if [ -z "$new" ]; then tempo_unput "$f" "$@"; return; fi
    tune_swap "$f" "$new" "$@"
}

# ---------------------------------------------------------------- Rechnung (rein, mit Mock-Werten testbar)
tempo_opcache_calc() {   # tempo_opcache_calc RAM_MB DATEIZAHL → TEMPO_OC_MB TEMPO_OC_STR TEMPO_OC_FILES (128–512 MB, 16–32 MB Strings, ≥ 20000 Dateien)
    local mem=$1 n=${2:-0} mb str files
    if   [ "$mem" -lt 2048 ]; then mb=128; str=16
    elif [ "$mem" -lt 4096 ]; then mb=192; str=16
    elif [ "$mem" -lt 8192 ]; then mb=256; str=32
    elif [ "$mem" -lt 16384 ]; then mb=384; str=32
    else mb=512; str=32; fi
    [ -n "${TP_TEMPO_OPCACHE_MB:-}" ] && [ "$TP_TEMPO_OPCACHE_MB" -ge 64 ] && mb=$TP_TEMPO_OPCACHE_MB
    files=$(( (n * 2 + 999) / 1000 * 1000 )); [ "$files" -lt 20000 ] && files=20000; [ "$files" -gt 1000000 ] && files=1000000   # OPcache-Obergrenze
    TEMPO_OC_MB=$mb TEMPO_OC_STR=$str TEMPO_OC_FILES=$files
}
tempo_php_files() { [ -n "${TEMPO_PHP_FILES:-}" ] && { echo "$TEMPO_PHP_FILES"; return; }; [ -d "${WEB_DIR:-/nonexistent}" ] || { echo 0; return; }
    find "$WEB_DIR" \( -path "$WEB_DIR/data" -o -path "$WEB_DIR/uploads" -o -path "$WEB_DIR/.git" \) -prune -o -type f -name '*.php' -print 2>/dev/null | wc -l; }
tempo_mstdn_calc() {   # tempo_mstdn_calc RAM_MB KERNE → TEMPO_M_WEB (Puma-Prozesse) TEMPO_M_THR TEMPO_M_SK (Sidekiq-Threads) TEMPO_M_POOL (DB_POOL ≥ Threads)
    local mem=$1 cores=$2 web thr sk cap
    [ "$cores" -ge 1 ] || cores=1
    web=$(( cores / 2 )); [ "$web" -lt 1 ] && web=1; [ "$web" -gt 3 ] && web=3
    cap=$(( mem / 1536 )); [ "$cap" -lt 1 ] && cap=1; [ "$web" -gt "$cap" ] && web=$cap
    thr=5; { [ "$mem" -ge 8192 ] && [ "$cores" -ge 4 ]; } && thr=8
    if [ "$mem" -lt 4096 ]; then sk=5; elif [ "$mem" -lt 8192 ]; then sk=10; elif [ "$mem" -lt 16384 ]; then sk=15; else sk=20; fi
    [ "$sk" -gt $(( cores * 5 )) ] && sk=$(( cores * 5 )); [ "$sk" -lt 5 ] && sk=5
    while [ $(( web * thr + sk + 10 )) -gt 90 ] && [ "$sk" -gt 5 ]; do sk=$(( sk - 5 )); done   # PostgreSQL-Standard max_connections = 100 (10 für Streaming/Wartung)
    TEMPO_M_WEB=$web TEMPO_M_THR=$thr TEMPO_M_SK=$sk TEMPO_M_POOL=$(( thr > sk ? thr : sk ))
}

# ---------------------------------------------------------------- Punkt 1 + 6: PHP-FPM (OPcache, Slowlog)
tempo_opcache_ini_render() {   # → stdout: Inhalt von 90-ghostnode-tempo.ini (nur wenn OPcache an)
    local pv=${1:-$(tempo_pv)}
    tempo_opcache_calc "$(tune_mem_mb)" "$(tempo_php_files)"
    echo "$TEMPO_MARK (ghostnode tempo an opcache) – eigene Werte in ${TEMPO_CONF}, nicht hier (wird überschrieben)"
    echo "; Grundlage: $(tune_mem_mb) MB RAM, $(tempo_php_files) PHP-Dateien der Webseite"
    echo "opcache.enable=1"
    echo "opcache.memory_consumption=$TEMPO_OC_MB"
    echo "opcache.interned_strings_buffer=$TEMPO_OC_STR"
    echo "opcache.max_accelerated_files=$TEMPO_OC_FILES"
    echo "opcache.save_comments=1"
    if [ "${pv%%.*}" -ge 8 ] 2>/dev/null; then
        if [ "${TP_TEMPO_JIT:-off}" = on ]; then echo "opcache.jit=tracing"; echo "opcache.jit_buffer_size=64M"
        else echo "opcache.jit_buffer_size=0"; fi   # die Seite ist I/O-gebunden: JIT bringt wenig, kostet Speicher
    fi
}
tempo_pool_block() {   # → stdout: Zeilen für den Pool „ghostnode“ (leer, wenn weder OPcache noch Slowlog an sind)
    local out=""
    if tempo_on opcache; then
        if [ "${TP_TEMPO_OPCACHE_VALIDATE:-off}" = on ]; then   # sichere Stufe: Dateien alle 60 s prüfen, kein Reset beim Deploy nötig
            out+=$'php_admin_value[opcache.validate_timestamps] = 1\nphp_admin_value[opcache.revalidate_freq] = 60\n'
        else   # schnelle Stufe: nie prüfen – Deploy (ghostnode update) lädt PHP-FPM danach neu (tempo_deploy_reset)
            out+=$'php_admin_value[opcache.validate_timestamps] = 0\nphp_admin_value[opcache.revalidate_freq] = 0\n'
        fi
    fi
    if tempo_on slowlog; then out+="request_slowlog_timeout = 2s"$'\n'"slowlog = $TEMPO_PHP_SLOWLOG"$'\n'; fi
    [ -n "$out" ] || return 0
    printf '%s\n' "; >>> ghostnode-tempo (ghostnode tempo – nicht von Hand ändern)" "${out%$'\n'}" "; <<< ghostnode-tempo"
}
tempo_pool_render() {   # tempo_pool_render POOL – Pool-Datei ohne alten Tempo-Block, mit neuem (alles andere bleibt Zeichen für Zeichen)
    local blk; blk=$(tempo_pool_block)
    awk '/^; >>> ghostnode-tempo/ {s=1; next} /^; <<< ghostnode-tempo/ {s=0; next} !s {print}' "$1"
    [ -z "$blk" ] || printf '%s\n' "$blk"
}
tempo_opcache_avail() {   # tempo_opcache_avail PHP-VERSION – 0 = OPcache nutzbar: eigenes Paket (mods-available/opcache.ini) oder ab PHP 8.5 fest eingebaut (kein Paket php8.5-opcache mehr)
    [ -n "${TEMPO_FPM_INI:-}" ] && return 0
    [ -f "/etc/php/$1/mods-available/opcache.ini" ] && return 0
    [[ "$1" =~ ^[0-9]+\.[0-9]+$ ]] && [ "$(printf '%s\n' 8.5 "$1" | sort -V | head -n1)" = 8.5 ]
}
tempo_fpm_apply() {   # OPcache-Datei + Pool-Block schreiben, mit php-fpmX.Y -t prüfen, nur bei Änderung neu laden; bei Fehler alter Stand zurück
    local pv ini pool new rc_i=0 rc_p=0 hold_i hold_p had_i=0
    want web || { ok "PHP-FPM: übersprungen (keine Webseite auf diesem Server)"; return 0; }
    command -v php >/dev/null 2>&1 || { ok "PHP-FPM: übersprungen (kein PHP)"; return 0; }
    pv=$(tempo_pv); ini=$(tempo_fpm_ini); pool=$(tempo_pool)
    [ -f "$pool" ] || { ok "PHP-FPM: Pool $pool fehlt – übersprungen (zuerst: $0 install)"; return 0; }
    hold_i=$(mktemp); hold_p=$(mktemp); cp -a "$pool" "$hold_p"; [ -f "$ini" ] && { had_i=1; cp -a "$ini" "$hold_i"; }
    if tempo_on opcache; then
        if ! tempo_opcache_avail "$pv"; then ok "OPcache: übersprungen (PHP-Erweiterung opcache fehlt: apt install php$pv-opcache)"; else
            new=$(mktemp); tempo_opcache_ini_render "$pv" > "$new"; tempo_put "$ini" "$new" tune_fpm_test "$pv" || rc_i=$?
        fi
    else tempo_put "$ini" "" tune_fpm_test "$pv" || rc_i=$?; fi
    new=$(mktemp); tempo_pool_render "$pool" > "$new"; tempo_put "$pool" "$new" tune_fpm_test "$pv" || rc_p=$?
    case $rc_i in 1) warn "PHP-FPM: OPcache-Einstellung ungültig (php-fpm$pv -t) – alter Stand bleibt${TUNE_LAST_ERR:+: $(printf '%s' "$TUNE_LAST_ERR" | tail -1 | cut -c1-160)}." ;; esac
    case $rc_p in 1) warn "PHP-FPM: Pool-Zeilen (OPcache-Prüfung/Slowlog) ungültig (php-fpm$pv -t) – alter Stand bleibt." ;; esac
    if [ "$rc_i" = 0 ] || [ "$rc_p" = 0 ]; then
        if svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm" 2>/dev/null; then
            ok "PHP-FPM neu geladen: OPcache $(tempo_on opcache && [ -n "${TEMPO_OC_MB:-}" ] && echo "an ($TEMPO_OC_MB MB, ${TEMPO_OC_FILES:-?} Dateien, Prüfung $([ "${TP_TEMPO_OPCACHE_VALIDATE:-off}" = on ] && echo 'alle 60 s' || echo 'aus – Reset bei jedem Deploy'))" || echo aus), Slowlog $(tempo_on slowlog && echo an || echo aus)"
            tempo_stamp_touch
        else
            [ "$had_i" = 1 ] && cat "$hold_i" > "$ini" || rm -f "$ini"; cat "$hold_p" > "$pool"; svc restart "php$pv-fpm" 2>/dev/null || true
            warn "PHP-FPM ließ sich mit den neuen Werten nicht neu laden – alter Stand ist zurück."
        fi
    elif [ "$rc_i" != 1 ] && [ "$rc_p" != 1 ]; then ok "PHP-FPM: unverändert (OPcache $(tempo_on opcache && echo an || echo aus), Slowlog $(tempo_on slowlog && echo an || echo aus))"; fi
    rm -f "$hold_i" "$hold_p"
}
tempo_code_dirs() { echo "${TEMPO_CODE_DIRS:-${WEB_DIR:-}}"; }
tempo_stamp_touch() { install -d -m 0750 "$TEMPO_STATE_DIR" 2>/dev/null || true; : > "$TEMPO_STATE_DIR/opcache.stamp"; }
tempo_deploy_reset() {   # nach jedem Schritt, der PHP-Dateien der Webseite ändern kann: PHP-FPM neu laden, wenn eine .php-Datei jünger als der letzte Reset ist
    # Nur mit OPcache „schnelle Stufe“ (validate_timestamps=0) nötig. Aufrufer: ghostnode update (nach dem Code-Update und am Ende), „ghostnode tempo reset“.
    local d stamp=$TEMPO_STATE_DIR/opcache.stamp new hit=""
    tempo_on opcache && [ "${TP_TEMPO_OPCACHE_VALIDATE:-off}" != on ] || return 0
    want web || return 0
    if [ ! -f "$stamp" ]; then hit="(erster Lauf)"
    else
        for d in $(tempo_code_dirs); do
            [ -d "$d" ] || continue
            hit=$(find "$d" \( -path "$d/data" -o -path "$d/uploads" -o -path "$d/.git" \) -prune -o -type f -name '*.php' -newer "$stamp" -print -quit 2>/dev/null)
            [ -n "$hit" ] && break
        done
    fi
    [ -n "$hit" ] || return 0
    new=$(mktemp "$TEMPO_STATE_DIR/opcache.stamp.XXXXXX" 2>/dev/null) || { install -d -m 0750 "$TEMPO_STATE_DIR"; new=$(mktemp "$TEMPO_STATE_DIR/opcache.stamp.XXXXXX"); }
    if svc reload "php$(tempo_pv)-fpm" 2>/dev/null || svc restart "php$(tempo_pv)-fpm" 2>/dev/null; then
        mv -f "$new" "$stamp"; ok "OPcache zurückgesetzt (PHP-FPM neu geladen): neue PHP-Dateien der Webseite"
    else rm -f "$new"; warn "OPcache-Reset fehlgeschlagen: PHP-FPM ließ sich nicht neu laden – bitte: systemctl restart php$(tempo_pv)-fpm"; return 1; fi
}
tempo_db_cnf() { echo "${TEMPO_DB_CNF:-$(dirname "$(tune_db_cnf)")/91-ghostnode-tempo.cnf}"; }
tempo_logrotate_render() {
    echo "$TEMPO_MARK (ghostnode tempo an slowlog) – 7 Tage"
    echo "$TEMPO_PHP_SLOWLOG {"; echo "    daily"; echo "    rotate 7"; echo "    compress"; echo "    delaycompress"; echo "    missingok"; echo "    notifempty"; echo "    copytruncate"; echo "}"
    if tune_has_db; then
        echo "$TEMPO_DB_SLOWLOG {"; echo "    daily"; echo "    rotate 7"; echo "    compress"; echo "    delaycompress"; echo "    missingok"; echo "    notifempty"; echo "    copytruncate"; echo "}"
    fi
}
tempo_slowlog_apply() {   # Slowlog-Teile außerhalb von PHP-FPM: MariaDB-Drop-in + logrotate (der PHP-Teil steht im Pool-Block, tempo_fpm_apply)
    local f new rc=0
    if tempo_on slowlog; then
        install -d -m 0755 "$(dirname "$TEMPO_PHP_SLOWLOG")" 2>/dev/null || true
        if tune_has_db; then
            f=$(tempo_db_cnf)
            if [ -d "$(dirname "$f")" ]; then
                install -d -o mysql -g adm -m 0750 "$(dirname "$TEMPO_DB_SLOWLOG")" 2>/dev/null || install -d -m 0750 "$(dirname "$TEMPO_DB_SLOWLOG")" 2>/dev/null || true
                new=$(mktemp); { echo "$TEMPO_MARK (ghostnode tempo an slowlog)"; echo "[mysqld]"; echo "slow_query_log = 1"; echo "slow_query_log_file = $TEMPO_DB_SLOWLOG"; echo "long_query_time = 1"; } > "$new"
                tempo_put "$f" "$new" tune_db_validate || rc=$?
                case $rc in
                    1) warn "MariaDB: Slow-Log-Einstellung ungültig – $f bleibt beim alten Stand." ;;
                    *) if tune_db_sql "SET GLOBAL slow_query_log_file = '$TEMPO_DB_SLOWLOG'" >/dev/null; then rm -f "${TEMPO_DB_SLOWLOG_ALT:?}" "${TEMPO_DB_SLOWLOG_ALT:?}".[0-9]*; fi   # alte Datei enthält Abfragen
                       tune_db_sql "SET GLOBAL long_query_time = 1" >/dev/null || true; tune_db_sql "SET GLOBAL slow_query_log = 1" >/dev/null || true
                       ok "MariaDB: Slow-Log an (ab 1 s) → $TEMPO_DB_SLOWLOG$([ "$rc" = 2 ] && echo ' (unverändert)')" ;;
                esac
            fi
        else ok "MariaDB: Slow-Log übersprungen (keine lokale MariaDB/MySQL)"; fi
        new=$(mktemp); tempo_logrotate_render > "$new"
        rc=0; install -d -m 0755 "$(dirname "$TEMPO_LOGROTATE")" 2>/dev/null || true
        if [ -f "$TEMPO_LOGROTATE" ] && cmp -s "$TEMPO_LOGROTATE" "$new"; then rm -f "$new"; else install -m 0644 "$new" "$TEMPO_LOGROTATE"; rm -f "$new"; ok "logrotate: Slow-Logs 7 Tage ($TEMPO_LOGROTATE)"; fi
    else
        f=$(tempo_db_cnf)
        if [ -e "$f" ]; then
            tempo_unput "$f" tune_db_validate || true
            tune_db_sql "SET GLOBAL slow_query_log = 0" >/dev/null || true; ok "MariaDB: Slow-Log aus ($f entfernt)"
        fi
        [ -e "$TEMPO_LOGROTATE" ] && { rm -f "$TEMPO_LOGROTATE"; ok "logrotate: Slow-Log-Regel entfernt"; }
    fi
    return 0
}

# ---------------------------------------------------------------- Punkt 2: TCP BBR + fq
tempo_bbr_available() {   # → 0 wenn der Kernel BBR kann (ggf. Modul tcp_bbr laden)
    local f=${TEMPO_CC_FILE:-/proc/sys/net/ipv4/tcp_available_congestion_control}
    grep -qw bbr "$f" 2>/dev/null && return 0
    command -v modprobe >/dev/null 2>&1 && modprobe tcp_bbr >/dev/null 2>&1 && grep -qw bbr "$f" 2>/dev/null
}
tempo_sysctl_render() {   # nur diese vier Werte – nie ip_forward oder Bridge-Einstellungen (Docker, Pelican, Mastodon)
    echo "$TEMPO_MARK (ghostnode tempo an bbr)"
    echo "net.core.default_qdisc = fq"; echo "net.ipv4.tcp_congestion_control = bbr"; echo "net.ipv4.tcp_fastopen = 3"; echo "net.ipv4.tcp_mtu_probing = 1"
}
tempo_bbr_apply() {
    local new rc=0 prev
    if tempo_on bbr; then
        if tempo_in_container; then ok "BBR: übersprungen (Container/VPS ohne eigenen Kernel: $(tempo_virt))"; return 0; fi
        if ! tempo_bbr_available; then ok "BBR: übersprungen (Kernel bietet tcp_bbr nicht an – siehe /proc/sys/net/ipv4/tcp_available_congestion_control)"; return 0; fi
        if [ -z "$(tempo_state_get bbr.prev)" ]; then   # alte Werte merken, damit „aus“ sie zurückgeben kann
            prev="cc=$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || echo cubic) qdisc=$(sysctl -n net.core.default_qdisc 2>/dev/null || echo fq_codel) fastopen=$(sysctl -n net.ipv4.tcp_fastopen 2>/dev/null || echo 1) mtu=$(sysctl -n net.ipv4.tcp_mtu_probing 2>/dev/null || echo 0)"
            tempo_state_put bbr.prev "$prev"
        fi
        new=$(mktemp); tempo_sysctl_render > "$new"
        install -d -m 0755 "$(dirname "$TEMPO_SYSCTL")" 2>/dev/null || true
        if [ -f "$TEMPO_SYSCTL" ] && cmp -s "$TEMPO_SYSCTL" "$new"; then rm -f "$new"; rc=2; else install -m 0644 "$new" "$TEMPO_SYSCTL"; rm -f "$new"; fi
        [ -d "${TEMPO_MODLOAD_DIR:-/etc/modules-load.d}" ] && ! grep -q '^tcp_bbr ' "${TEMPO_PROC_MODULES:-/proc/modules}" 2>/dev/null && printf 'tcp_bbr\n' > "${TEMPO_MODLOAD_DIR:-/etc/modules-load.d}/ghostnode-tempo.conf" 2>/dev/null || true
        sysctl -p "$TEMPO_SYSCTL" >/dev/null 2>&1 || true
        if [ "$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null)" = bbr ]; then ok "BBR + fq$([ "$rc" = 2 ] && echo ' (unverändert)') – $TEMPO_SYSCTL (Fast Open 3, MTU-Probing 1)"
        else warn "BBR: Datei steht ($TEMPO_SYSCTL), aber der Kernel meldet „$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null)“ – eine spätere Datei in /etc/sysctl.d überschreibt sie?"; fi
    else
        [ -e "$TEMPO_SYSCTL" ] || { return 0; }
        rm -f "$TEMPO_SYSCTL" "${TEMPO_MODLOAD_DIR:-/etc/modules-load.d}/ghostnode-tempo.conf"
        prev=$(tempo_state_get bbr.prev)
        if [ -n "$prev" ]; then
            local kv; for kv in $prev; do case "${kv%%=*}" in
                cc) sysctl -w "net.ipv4.tcp_congestion_control=${kv#*=}" >/dev/null 2>&1 || true ;; qdisc) sysctl -w "net.core.default_qdisc=${kv#*=}" >/dev/null 2>&1 || true ;;
                fastopen) sysctl -w "net.ipv4.tcp_fastopen=${kv#*=}" >/dev/null 2>&1 || true ;; mtu) sysctl -w "net.ipv4.tcp_mtu_probing=${kv#*=}" >/dev/null 2>&1 || true ;; esac; done
        fi
        tempo_state_del bbr.prev; ok "BBR: aus – Datei entfernt, alte Werte wieder gesetzt"
    fi
}

# ---------------------------------------------------------------- Punkt 3: Brotli (nginx)
tempo_gzip_types() {   # die gzip_types der bestehenden nginx-Konfiguration (aktive Zeile), sonst die übliche Liste
    local f=${TEMPO_NGINX_MAIN:-/etc/nginx/nginx.conf} t
    t=$(sed -n 's/^[[:space:]]*gzip_types[[:space:]]\+\([^;]*\);.*/\1/p' "$f" 2>/dev/null | tr '\n' ' ' | sed 's/[[:space:]]*$//')
    [ -n "$t" ] || t="text/plain text/css text/xml text/javascript application/json application/javascript application/xml application/xml+rss application/atom+xml application/manifest+json application/ld+json image/svg+xml font/ttf font/otf application/vnd.ms-fontobject"
    echo "$t"
}
tempo_brotli_render() {   # tempo_brotli_render STATIC(0|1)
    local f=${TEMPO_NGINX_MAIN:-/etc/nginx/nginx.conf} types d
    types=$(tempo_gzip_types)
    echo "$TEMPO_MARK (ghostnode tempo an brotli) – gzip bleibt, Brotli kommt dazu"
    echo "brotli on;"; echo "brotli_comp_level 5;"; [ "${1:-0}" = 1 ] && echo "brotli_static on;"; echo "brotli_types $types;"
    # gzip-Zeilen nur, wenn nginx.conf sie nicht schon setzt (sonst „directive is duplicate“); gzip_types darf mehrfach stehen
    for d in "gzip on" "gzip_vary on" "gzip_proxied any" "gzip_comp_level 5" "gzip_min_length 256"; do
        grep -qE "^[[:space:]]*${d%% *}[[:space:]]" "$f" 2>/dev/null || echo "$d;"
    done
    echo "gzip_types $types;"
}
tempo_vhosts() { local f; for f in "${TEMPO_NGINX_SITES:-/etc/nginx/sites-available}"/*.conf; do [ -f "$f" ] && grep -q 'erzeugt von ghostnode-root.sh' "$f" 2>/dev/null && echo "$f"; done; }
tempo_vhost_ae() {   # tempo_vhost_ae on|off – in unseren Server-Blöcken (außer SSE) „Accept-Encoding "" “ setzen/entfernen, damit nginx selbst komprimiert (sonst liefert Apache schon gzip → nie Brotli)
    local f
    for f in $(tempo_vhosts); do
        if [ "$1" = on ]; then
            grep -q 'gzip off;' "$f" && continue; grep -q 'proxy_set_header Accept-Encoding' "$f" && continue
            sed -i 's/^\([[:space:]]*\)proxy_set_header Connection "";$/&\n\1proxy_set_header Accept-Encoding "";/' "$f"
        else sed -i '/^[[:space:]]*proxy_set_header Accept-Encoding "";$/d' "$f"; fi
    done
}
tempo_brotli_apply() {
    local new rc=0 static=0 pk sim conf=$TEMPO_BROTLI_CONF snap f
    snap=$(mktemp -d)
    if tempo_on brotli; then
        command -v nginx >/dev/null 2>&1 || { ok "Brotli: übersprungen (kein nginx – Apache steht direkt vorne)"; rm -rf "$snap"; return 0; }
        if ! nginx -V 2>&1 | grep -i brotli >/dev/null && ! ls "${TEMPO_MODULES_ENABLED:-/etc/nginx/modules-enabled}"/*brotli* >/dev/null 2>&1; then
            if ! tempo_pkg_candidate libnginx-mod-http-brotli-filter; then ok "Brotli: übersprungen (Paket libnginx-mod-http-brotli-filter gibt es in diesen Paketquellen nicht)"; rm -rf "$snap"; return 0; fi
            pk=libnginx-mod-http-brotli-filter; tempo_pkg_candidate libnginx-mod-http-brotli-static && pk="$pk libnginx-mod-http-brotli-static"
            # shellcheck disable=SC2086
            sim=$(apt-get -s install -y $pk 2>/dev/null || true)
            if grep -qE '^(Inst|Remv) (nginx|nginx-core|nginx-full|nginx-light|nginx-extras|nginx-common)( |$)' <<<"$sim"; then
                ok "Brotli: übersprungen (die Pakete würden das vorhandene nginx ersetzen – nginx stammt wohl nicht aus der Ubuntu/Debian-Quelle)"; rm -rf "$snap"; return 0; fi
            # shellcheck disable=SC2086
            install_quiet $pk || { warn "Brotli: Pakete ließen sich nicht installieren ($pk)."; rm -rf "$snap"; return 0; }
        fi
        ls "${TEMPO_MODULES_ENABLED:-/etc/nginx/modules-enabled}"/*brotli-static* >/dev/null 2>&1 && static=1
        nginx -V 2>&1 | grep -i 'brotli_static\|http_brotli_static' >/dev/null && static=1
        [ -f "$conf" ] && cp -a "$conf" "$snap/conf"; for f in $(tempo_vhosts); do cp -a "$f" "$snap/$(basename "$f")"; done
        new=$(mktemp); tempo_brotli_render "$static" > "$new"
        if [ -f "$conf" ] && cmp -s "$conf" "$new"; then rc=2; rm -f "$new"; else install -d -m 0755 "$(dirname "$conf")" 2>/dev/null || true; install -m 0644 "$new" "$conf"; rm -f "$new"; fi
        tempo_vhost_ae on
    else
        [ -e "$conf" ] || { rm -rf "$snap"; return 0; }
        cp -a "$conf" "$snap/conf"; for f in $(tempo_vhosts); do cp -a "$f" "$snap/$(basename "$f")"; done
        rm -f "$conf"; tempo_vhost_ae off
    fi
    # prüfen; bei Fehler beide Teile zurücknehmen und nginx unberührt lassen
    local why
    if why=$(nginx -t 2>&1); then
        if tempo_changed "$snap" "$conf"; then
            svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || warn "nginx ließ sich nicht neu laden – bitte prüfen: nginx -t"
            tempo_on brotli && ok "Brotli an (Stufe 5, gzip bleibt; $conf, nginx neu geladen)" || ok "Brotli aus (Datei entfernt, nginx neu geladen)"
        else ok "Brotli: unverändert"; fi
    else
        if [ -f "$snap/conf" ]; then cp -a "$snap/conf" "$conf"; else rm -f "$conf"; fi
        for f in $(tempo_vhosts); do [ -f "$snap/$(basename "$f")" ] && cp -a "$snap/$(basename "$f")" "$f"; done
        warn "Brotli: nginx -t schlug fehl – alter Stand ist zurück, nginx unverändert. Grund: $(printf '%s' "$why" | tail -2 | tr '\n' ' ' | cut -c1-200)"
    fi
    rm -rf "$snap"
}
tempo_changed() {   # tempo_changed SNAPSHOT-ORDNER KONFIG → 0, wenn sich Konfig oder ein Server-Block gegenüber dem Snapshot geändert hat
    local snap=$1 conf=$2 f
    if [ -f "$conf" ]; then [ -f "$snap/conf" ] && cmp -s "$conf" "$snap/conf" || return 0; else [ -f "$snap/conf" ] && return 0; fi
    for f in $(tempo_vhosts); do [ -f "$snap/$(basename "$f")" ] && cmp -s "$f" "$snap/$(basename "$f")" || return 0; done
    return 1
}

# ---------------------------------------------------------------- Punkt 4: Mastodon-Größen
tempo_mstdn_apply() {
    local k v cur managed changed=0 vals
    if ! mstdn_installed; then ok "Mastodon: übersprungen (nicht eingerichtet – ghostnode mastodon install)"; return 0; fi
    mstdn_load
    managed=" $(tempo_state_get mastodon.keys) "
    if [[ "$managed" == *" SIDEKIQ_THREADS "* ]]; then   # frühere Version schrieb den falschen Namen (Mastodon liest SIDEKIQ_CONCURRENCY) → Zeile entfernen
        mstdn_env_put SIDEKIQ_THREADS "" && changed=1; managed=${managed/ SIDEKIQ_THREADS / }
    fi
    if tempo_on mastodon; then
        tempo_mstdn_calc "$(tune_mem_mb)" "$(tune_cores)"
        vals="WEB_CONCURRENCY=$TEMPO_M_WEB MAX_THREADS=$TEMPO_M_THR SIDEKIQ_CONCURRENCY=$TEMPO_M_SK DB_POOL=$TEMPO_M_POOL"
        for v in $vals; do
            k=${v%%=*}; cur=$(mstdn_env_get "$k")
            if [ -n "$cur" ] && [[ "$managed" != *" $k "* ]]; then ok "Mastodon: $k=$cur ist von Hand gesetzt – bleibt (Vorschlag: ${v#*=})"; continue; fi
            if mstdn_env_put "$k" "${v#*=}"; then changed=1; fi
            [[ "$managed" == *" $k "* ]] || managed="$managed$k "
        done
        managed=${managed# }; tempo_state_put mastodon.keys "${managed% }"
        if [ "$changed" = 1 ]; then
            if mstdn_dc up -d --force-recreate web sidekiq >/dev/null 2>&1; then ok "Mastodon: Web $TEMPO_M_WEB Prozesse × $TEMPO_M_THR Threads, Sidekiq $TEMPO_M_SK Threads, DB_POOL $TEMPO_M_POOL – Container web + sidekiq neu erstellt"
            else warn "Mastodon: Werte stehen in $MSTDN_ENV, Container web/sidekiq ließen sich nicht neu erstellen – ghostnode mastodon update"; fi
        else ok "Mastodon: unverändert (Web $TEMPO_M_WEB × $TEMPO_M_THR, Sidekiq $TEMPO_M_SK, DB_POOL $TEMPO_M_POOL)"; fi
    else
        [ -n "$(tempo_state_get mastodon.keys)" ] || return 0
        for k in $(tempo_state_get mastodon.keys); do mstdn_env_put "$k" "" && changed=1; done
        tempo_state_del mastodon.keys
        if [ "$changed" = 1 ]; then mstdn_dc up -d --force-recreate web sidekiq >/dev/null 2>&1 || warn "Mastodon: Container neu erstellen: ghostnode mastodon update"; ok "Mastodon: eigene Größen entfernt (Standardwerte von Mastodon)"; fi
    fi
}

# ---------------------------------------------------------------- Punkt 5: zram
tempo_zram_render() {
    local sz="min(ram / 2, 4096)"; [ -n "${TP_TEMPO_ZRAM_MB:-}" ] && [ "$TP_TEMPO_ZRAM_MB" -ge 128 ] && sz=$TP_TEMPO_ZRAM_MB
    echo "$TEMPO_MARK (ghostnode tempo an zram)"; echo "[zram0]"; echo "zram-size = $sz"; echo "compression-algorithm = zstd"
}
tempo_zram_apply() {
    local mem new rc=0 prev
    if tempo_on zram; then
        if tempo_in_container; then ok "zram: übersprungen (Container/OpenVZ: $(tempo_virt))"; return 0; fi
        [ "$HAS_SYSTEMD" = 1 ] || { ok "zram: übersprungen (kein systemd)"; return 0; }
        mem=$(tune_mem_mb)
        if [ "$mem" -ge 16384 ] && [ "$(tempo_swap_kb)" -gt 0 ]; then ok "zram: übersprungen ($mem MB RAM und Swap vorhanden – nicht nötig)"; return 0; fi
        if [ -f "$TEMPO_ZRAM_CONF" ] && ! grep -q "$TEMPO_MARK" "$TEMPO_ZRAM_CONF"; then ok "zram: übersprungen ($TEMPO_ZRAM_CONF ist von Hand angelegt – bleibt)"; return 0; fi
        if tempo_zram_active && [ ! -f "$TEMPO_ZRAM_CONF" ]; then ok "zram: übersprungen (es gibt schon zram-Swap, nicht von uns)"; return 0; fi
        if ! dpkg -s systemd-zram-generator >/dev/null 2>&1; then
            tempo_pkg_candidate systemd-zram-generator || { ok "zram: übersprungen (Paket systemd-zram-generator gibt es in diesen Paketquellen nicht)"; return 0; }
            install_quiet systemd-zram-generator || { warn "zram: Paket systemd-zram-generator ließ sich nicht installieren."; return 0; }
        fi
        new=$(mktemp); tempo_zram_render > "$new"
        if [ -f "$TEMPO_ZRAM_CONF" ] && cmp -s "$TEMPO_ZRAM_CONF" "$new"; then rc=2; rm -f "$new"; else install -d -m 0755 "$(dirname "$TEMPO_ZRAM_CONF")" 2>/dev/null || true; install -m 0644 "$new" "$TEMPO_ZRAM_CONF"; rm -f "$new"; fi
        [ -n "$(tempo_state_get zram.prev)" ] || tempo_state_put zram.prev "$(sysctl -n vm.swappiness 2>/dev/null || echo 60)"
        install -d -m 0755 "$(dirname "$TEMPO_SYSCTL_ZRAM")" 2>/dev/null || true
        printf '%s\n' "$TEMPO_MARK (ghostnode tempo an zram) – empfohlener Wert für zram-Swap" "vm.swappiness = 100" > "$TEMPO_SYSCTL_ZRAM"; chmod 644 "$TEMPO_SYSCTL_ZRAM"
        if [ "$rc" != 2 ] || ! tempo_zram_active; then systemctl daemon-reload >/dev/null 2>&1 || true; systemctl start systemd-zram-setup@zram0.service >/dev/null 2>&1 || warn "zram: Dienst systemd-zram-setup@zram0 startete nicht (journalctl -u systemd-zram-setup@zram0)"; fi
        sysctl -p "$TEMPO_SYSCTL_ZRAM" >/dev/null 2>&1 || true
        ok "zram-Swap an$([ "$rc" = 2 ] && echo ' (unverändert)'): $(sed -n 's/^zram-size = //p' "$TEMPO_ZRAM_CONF"), zstd, swappiness 100 – Platten-Swap bleibt unberührt"
    else
        [ -e "$TEMPO_ZRAM_CONF" ] && grep -q "$TEMPO_MARK" "$TEMPO_ZRAM_CONF" || { [ -e "$TEMPO_SYSCTL_ZRAM" ] || return 0; }
        if [ -e "$TEMPO_ZRAM_CONF" ] && grep -q "$TEMPO_MARK" "$TEMPO_ZRAM_CONF"; then
            systemctl stop systemd-zram-setup@zram0.service >/dev/null 2>&1 || true; rm -f "$TEMPO_ZRAM_CONF"; systemctl daemon-reload >/dev/null 2>&1 || true
        fi
        rm -f "$TEMPO_SYSCTL_ZRAM"; prev=$(tempo_state_get zram.prev); [ -n "$prev" ] && sysctl -w "vm.swappiness=$prev" >/dev/null 2>&1 || true
        tempo_state_del zram.prev; ok "zram: aus – Konfiguration entfernt, swappiness zurückgesetzt (Paket systemd-zram-generator bleibt installiert)"
    fi
}

# ---------------------------------------------------------------- Befehle
tempo_apply() {   # tempo_apply PUNKT… – angegebene Punkte nach dem aktuellen Stand der Einstellungen anwenden (an → einrichten, aus → zurücknehmen)
    local n fpm=0 slow=0
    for n in "$@"; do
        case "$n" in
            opcache|slowlog) [ "$fpm" = 1 ] || { tempo_fpm_apply || true; fpm=1; }; [ "$n" = slowlog ] && [ "$slow" = 0 ] && { tempo_slowlog_apply || true; slow=1; } ;;
            bbr) tempo_bbr_apply || true ;;
            brotli) tempo_brotli_apply || true ;;
            mastodon) tempo_mstdn_apply || true ;;
            zram) tempo_zram_apply || true ;;
        esac
    done
}
tempo_server() {   # von install und update: alle eingeschalteten Punkte (wieder) anwenden – nur bei Änderung wird ein Dienst neu geladen
    local n any=0 todo=()
    tempo_load
    if [ "${TP_TEMPO:-on}" = off ]; then step "Speedboost"; ok "abgeschaltet (TEMPO=off in $TEMPO_CONF) – nichts geändert"; return 0; fi
    for n in "${TEMPO_NAMES[@]}"; do tempo_on "$n" && { any=1; todo+=("$n"); }; done
    # ausgeschaltete Punkte, deren Dateien noch da sind (z. B. von Hand in tempo.conf auf off gestellt), werden hier zurückgenommen
    [ -e "$(tempo_fpm_ini)" ] && ! tempo_on opcache && todo+=(opcache)
    [ -e "$TEMPO_BROTLI_CONF" ] && ! tempo_on brotli && todo+=(brotli)
    [ -e "$TEMPO_SYSCTL" ] && ! tempo_on bbr && todo+=(bbr)
    [ -e "$TEMPO_SYSCTL_ZRAM" ] && ! tempo_on zram && todo+=(zram)
    [ -n "$(tempo_state_get mastodon.keys)" ] && ! tempo_on mastodon && todo+=(mastodon)
    [ -e "$TEMPO_LOGROTATE" ] && ! tempo_on slowlog && todo+=(slowlog)
    if [ "$any" = 0 ] && [ "${#todo[@]}" = 0 ]; then return 0; fi   # nichts an, nichts zurückzunehmen: still (Befehl „ghostnode tempo check“ zeigt, was bremst)
    step "Speedboost (ghostnode tempo)"
    tempo_apply "${todo[@]}"
    tempo_deploy_reset || true
    ok "Einstellungen: $TEMPO_CONF – Messung: ghostnode tempo check"
}
tempo_status() {
    local i n k state
    tempo_load
    echo "Speedboost (ghostnode tempo) – Einstellungen: $TEMPO_CONF$([ "${TP_TEMPO:-on}" = off ] && echo '  (TEMPO=off: alles aus)')"
    i=0
    for n in "${TEMPO_NAMES[@]}"; do
        i=$((i + 1)); k="TP_TEMPO_${n^^}"; state=aus; [ "${!k:-off}" = on ] && state=AN
        case "$n" in
            opcache) printf '  %d  %-9s %-4s OPcache%s – %s\n' "$i" "$n" "$state" "$([ "${TP_TEMPO_JIT:-off}" = on ] && echo ' + JIT')" "$([ -e "$(tempo_fpm_ini)" ] && echo "Datei da ($(tempo_fpm_ini)), Prüfung $([ "${TP_TEMPO_OPCACHE_VALIDATE:-off}" = on ] && echo 'alle 60 s' || echo 'aus, Reset beim Deploy')" || echo 'noch nicht angewendet')" ;;
            bbr) printf '  %d  %-9s %-4s TCP BBR + fq – Kernel jetzt: %s\n' "$i" "$n" "$state" "$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || echo '?')" ;;
            brotli) printf '  %d  %-9s %-4s Brotli in nginx – %s\n' "$i" "$n" "$state" "$([ -e "$TEMPO_BROTLI_CONF" ] && echo 'Datei da' || echo 'noch nicht angewendet')" ;;
            mastodon) printf '  %d  %-9s %-4s Mastodon-Größen – %s\n' "$i" "$n" "$state" "$(mstdn_installed && { [ -n "$(tempo_state_get mastodon.keys)" ] && echo 'gesetzt' || echo 'noch nicht angewendet'; } || echo 'Mastodon nicht eingerichtet')" ;;
            zram) printf '  %d  %-9s %-4s zram-Swap – %s\n' "$i" "$n" "$state" "$([ -e "$TEMPO_ZRAM_CONF" ] && grep -q "$TEMPO_MARK" "$TEMPO_ZRAM_CONF" 2>/dev/null && echo 'eingerichtet' || echo 'nicht eingerichtet')" ;;
            slowlog) printf '  %d  %-9s %-4s Slow-Logs (PHP-FPM ab 2 s, MariaDB ab 1 s, 7 Tage) – %s\n' "$i" "$n" "$state" "$([ -e "$TEMPO_LOGROTATE" ] && echo 'eingerichtet' || echo 'noch nicht angewendet')" ;;
        esac
    done
    echo "  Alles an: ghostnode tempo an · einzelne: ghostnode tempo an brotli bbr · aus: ghostnode tempo aus [punkt…] · messen: ghostnode tempo check"
}
tempo_switch() {   # tempo_switch an|aus PUNKT…
    local mode=$1 w n list=() want_v=on
    shift; [ "$mode" = aus ] && want_v=off
    if [ "$#" = 0 ]; then list=("${TEMPO_NAMES[@]}")
    else for w in "$@"; do n=$(tempo_item "$w"); [ -n "$n" ] || die "Unbekannter Punkt „$w“ – möglich: 1 opcache, 2 bbr, 3 brotli, 4 mastodon, 5 zram, 6 slowlog"; list+=("$n"); done; fi
    for n in "${list[@]}"; do tempo_conf_set "TEMPO_${n^^}" "$want_v"; done
    tempo_load
    step "Speedboost: ${list[*]} $mode"
    tempo_apply "${list[@]}"
    tempo_deploy_reset || true
    if [ "$mode" = an ]; then echo "  Prüfen: ghostnode tempo check"; fi
}

# --- check (nur lesen)
TEMPO_TIPS=()
tempo_tip() { TEMPO_TIPS+=("$*"); }
tempo_say() {   # tempo_say ok|warn|info TEXT
    case "$1" in ok) echo "  ${c_ok:-}✔${c_0:-} $2" ;; warn) echo "  ${c_warn:-}⚠${c_0:-} $2" ;; *) echo "    $2" ;; esac
}
tempo_opcache_live() {   # JSON-Zeilen „schluessel=wert“ über den FPM-Socket (cgi-fcgi), ohne etwas zu veröffentlichen; Rückgabe 1 = nicht möglich
    command -v cgi-fcgi >/dev/null 2>&1 || return 1
    local sock=${TEMPO_SOCK:-/run/php/ghostnode.sock} d out
    [ -S "$sock" ] || return 1
    d=$(mktemp -d "${TEMPO_RUN_DIR:-/run}/ghostnode-tempo.XXXXXX" 2>/dev/null) || return 1; chmod 755 "$d"
    cat > "$d/s.php" <<'PHP'
<?php header('Content-Type: text/plain');
$s = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
if (!$s) { echo "on=0\n"; exit; }
$m = $s['memory_usage']; $t = $s['opcache_statistics'];
echo 'on=', (int)$s['opcache_enabled'], "\nused=", $m['used_memory'], "\nfree=", $m['free_memory'], "\nwasted=", round($m['current_wasted_percentage'], 1),
     "\nhits=", $t['hits'], "\nmisses=", $t['misses'], "\nkeys=", $t['num_cached_keys'], "\nmaxkeys=", $t['max_cached_keys'],
     "\nrestarts=", $t['oom_restarts'] + $t['hash_restarts'] + $t['manual_restarts'], "\noom=", $t['oom_restarts'], "\n";
PHP
    chmod 644 "$d/s.php"
    out=$(SCRIPT_FILENAME="$d/s.php" SCRIPT_NAME=/s.php REQUEST_METHOD=GET cgi-fcgi -bind -connect "$sock" 2>/dev/null | sed '1,/^\r\?$/d' || true)
    rm -rf "$d"
    [[ "$out" == *on=* ]] || return 1
    printf '%s\n' "$out"
}
tempo_kv() { sed -n "s/^$2=//p" <<<"$1" | head -1 | tr -d '\r'; }   # tempo_kv TEXT SCHLÜSSEL
tempo_check_php() {
    local pv live ini h m hits miss total pct fl free keys maxk rs oom log n top
    want web || return 0
    echo "${c_b:-}PHP / OPcache${c_0:-}"
    pv=$(tempo_pv); ini=$(tempo_fpm_ini)
    if live=$(tempo_opcache_live); then
        if [ "$(tempo_kv "$live" on)" != 1 ]; then tempo_say warn "OPcache ist im Pool NICHT aktiv"; tempo_tip "OPcache ist aus → ghostnode tempo an opcache (deutlich schnellere PHP-Seiten)"
        else
            hits=$(tempo_kv "$live" hits); miss=$(tempo_kv "$live" misses); total=$(( hits + miss )); pct=100; [ "$total" -gt 0 ] && pct=$(( hits * 100 / total ))
            free=$(tempo_kv "$live" free); fl=$(( free / 1048576 )); keys=$(tempo_kv "$live" keys); maxk=$(tempo_kv "$live" maxkeys); rs=$(tempo_kv "$live" restarts); oom=$(tempo_kv "$live" oom)
            if [ "$pct" -ge 95 ]; then tempo_say ok "Treffer: $pct % ($hits Treffer, $miss Fehlgriffe)"; else tempo_say warn "Treffer nur $pct % ($miss Fehlgriffe)"; tempo_tip "OPcache-Trefferquote $pct % → ghostnode tempo an opcache (oder TEMPO_OPCACHE_MB erhöhen) und danach ghostnode tempo check"; fi
            tempo_say info "Speicher frei: $fl MB · Dateien im Cache: $keys von $maxk · Neustarts: $rs (davon wegen Speicher: $oom)"
            if [ "${oom:-0}" -gt 0 ] || [ "$fl" -lt 8 ]; then tempo_say warn "OPcache-Speicher ist knapp"; tempo_tip "OPcache-Speicher knapp → in $TEMPO_CONF: TEMPO_OPCACHE_MB=$(( ${TEMPO_OC_MB:-256} * 2 )), dann ghostnode update"; fi
            if [ "${maxk:-0}" -gt 0 ] && [ $(( keys * 100 / maxk )) -ge 90 ]; then tempo_tip "OPcache-Schlüssel zu $(( keys * 100 / maxk )) % belegt → ghostnode tempo an opcache (max_accelerated_files wird nach der Dateizahl berechnet)"; fi
        fi
    else
        h=$(grep -s '^opcache.enable=' "$ini" | head -1); m=$(grep -s '^opcache.memory_consumption=' "$ini" | head -1)
        if [ -e "$ini" ]; then tempo_say ok "eigene OPcache-Werte da ($ini: ${m:-?}, ${h:-?})"; else tempo_say warn "keine eigenen OPcache-Werte (Standard: 128 MB, 10000 Dateien)"; tempo_tip "OPcache ist nicht eingestellt → ghostnode tempo an opcache"; fi
        tempo_say info "Live-Werte (Trefferquote, Neustarts) gehen ohne Veröffentlichung nur mit „cgi-fcgi“: apt install libfcgi-bin"
    fi
    log=${TEMPO_FPM_LOG:-/var/log/php$pv-fpm.log}   # wie die anderen TEMPO_*-Pfade: gesetzter Pfad (Test) geht vor, sonst das Log des Servers
    if [ -r "$log" ]; then
        n=$(grep -c 'reached pm.max_children' "$log" 2>/dev/null || true)
        if [ "${n:-0}" -gt 0 ]; then tempo_say warn "PHP-FPM hat $n× „pm.max_children erreicht“ gemeldet ($log, letztes: $(grep 'reached pm.max_children' "$log" | tail -1 | cut -c1-24))"; tempo_tip "PHP-FPM-Worker reichen zeitweise nicht → ghostnode update (rechnet pm.max_children neu) oder PHP_MAX_CHILDREN in /etc/ghostnode/tune.conf"
        else tempo_say ok "pm.max_children nie erreicht"; fi
    fi
    if [ -r "$TEMPO_PHP_SLOWLOG" ]; then
        n=$(grep -c '^\[[^]]*\] \+\[pool ' "$TEMPO_PHP_SLOWLOG" 2>/dev/null || true)
        if [ "${n:-0}" -gt 0 ]; then
            top=$(awk -F' = ' '/^script_filename = /{c[$2]++} END{for (f in c) printf "%d× %s\n", c[f], f}' "$TEMPO_PHP_SLOWLOG" | sort -rn | head -3 | tr '\n' ';')
            tempo_say warn "$n langsame PHP-Anfragen (> 2 s) im Slow-Log – meist: $top"; tempo_tip "Langsame PHP-Seiten: less $TEMPO_PHP_SLOWLOG (oberste Zeile je Eintrag = die Stelle, an der es hing)"
        else tempo_say ok "keine PHP-Anfragen über 2 s im Slow-Log"; fi
    else tempo_say info "kein PHP-Slow-Log → ghostnode tempo an slowlog (misst Anfragen über 2 s)"; fi
}
tempo_check_db() {
    local reads req pct slow maxc used
    tune_has_db || return 0
    echo "${c_b:-}Datenbank (MariaDB)${c_0:-}"
    reads=$(tune_db_sql "SHOW GLOBAL STATUS LIKE 'Innodb_buffer_pool_reads'" | awk '{print $2}'); req=$(tune_db_sql "SHOW GLOBAL STATUS LIKE 'Innodb_buffer_pool_read_requests'" | awk '{print $2}')
    if [[ "$reads" =~ ^[0-9]+$ ]] && [[ "$req" =~ ^[0-9]+$ ]] && [ "$req" -gt 0 ]; then
        pct=$(( 100 - reads * 100 / req ))
        if [ "$pct" -ge 99 ]; then tempo_say ok "InnoDB-Puffer-Trefferquote $pct %"; else tempo_say warn "InnoDB-Puffer-Trefferquote nur $pct % (Puffer zu klein oder frisch gestartet)"; tempo_tip "Datenbank-Puffer zu klein → DB_BUFFER_POOL_MB in /etc/ghostnode/tune.conf erhöhen, dann ghostnode update"; fi
    else tempo_say info "InnoDB-Statistik noch leer"; fi
    slow=$(tune_db_sql "SHOW GLOBAL STATUS LIKE 'Slow_queries'" | awk '{print $2}')
    if [[ "$slow" =~ ^[0-9]+$ ]]; then
        if [ "$slow" -gt 0 ]; then tempo_say warn "$slow langsame Abfragen seit dem Start (> long_query_time)"; tempo_tip "Langsame Abfragen: mysqldumpslow -s t $TEMPO_DB_SLOWLOG | head (ghostnode tempo an slowlog, falls noch aus)"; else tempo_say ok "keine langsamen Abfragen seit dem Start"; fi
    fi
    maxc=$(tune_db_sql "SELECT @@max_connections"); used=$(tune_db_sql "SHOW GLOBAL STATUS LIKE 'Max_used_connections'" | awk '{print $2}')
    if [[ "$maxc" =~ ^[0-9]+$ ]] && [[ "$used" =~ ^[0-9]+$ ]]; then
        if [ $(( used * 100 / maxc )) -ge 80 ]; then tempo_say warn "Verbindungen: höchstens $used von $maxc gleichzeitig belegt"; tempo_tip "Datenbank-Verbindungen fast voll → DB_MAX_CONNECTIONS in /etc/ghostnode/tune.conf, dann ghostnode update"; else tempo_say ok "Verbindungen: höchstens $used von $maxc belegt"; fi
    fi
}
tempo_check_system() {
    local ma st sf mem swp zr line io si so up dp
    echo "${c_b:-}Arbeitsspeicher, Platte, Netz${c_0:-}"
    mem=$(tune_mem_mb); ma=$(awk '/^MemAvailable:/{printf "%d", $2/1024}' "${TUNE_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    swp=$(tempo_swap_kb); zr=0; tempo_zram_active && zr=1
    tempo_say info "RAM $mem MB, davon verfügbar ${ma:-?} MB · Platten-Swap $(( swp / 1024 )) MB · zram $([ "$zr" = 1 ] && echo an || echo aus)"
    if [ "${mem:-0}" -gt 0 ] && [ "${ma:-0}" -gt 0 ] && [ $(( ma * 100 / mem )) -lt 10 ]; then tempo_say warn "weniger als 10 % RAM verfügbar"; tempo_tip "RAM knapp → ghostnode tempo check zeigt die größten Verbraucher (Mastodon-Container unten); zram: ghostnode tempo an zram"; fi
    if [ "$swp" -eq 0 ] && [ "$zr" = 0 ] && [ "${mem:-0}" -lt 16384 ]; then tempo_say warn "kein Swap und kein zram bei $mem MB RAM"; tempo_tip "Kein Swap/zram → ghostnode tempo an zram (komprimierter Swap im RAM, Platte bleibt unberührt)"; fi
    st=$(awk '/^SwapTotal:/{print $2}' "${TUNE_MEMINFO:-/proc/meminfo}" 2>/dev/null || true); sf=$(awk '/^SwapFree:/{print $2}' "${TUNE_MEMINFO:-/proc/meminfo}" 2>/dev/null || true)
    if [[ "${st:-}" =~ ^[0-9]+$ ]] && [ "$st" -gt 0 ] && [[ "${sf:-}" =~ ^[0-9]+$ ]] && [ $(( (st - sf) * 100 / st )) -ge 50 ]; then tempo_say warn "Swap zu $(( (st - sf) * 100 / st )) % belegt"; tempo_tip "Swap stark belegt → zu wenig RAM für die laufenden Dienste: Mastodon/Gameserver prüfen (docker stats), ggf. TUNE_RESERVE_MB"; fi
    dp=$(df -P "${TEMPO_DF_PATH:-/}" 2>/dev/null | awk 'NR==2{gsub("%","",$5); print $5}')
    if [[ "${dp:-}" =~ ^[0-9]+$ ]]; then if [ "$dp" -ge 85 ]; then tempo_say warn "Platte / zu $dp % voll"; tempo_tip "Platte fast voll → ghostnode backup prüfen (Aufbewahrung), docker system df, journalctl --vacuum-size=200M"; else tempo_say ok "Platte / zu $dp % belegt"; fi; fi
    if command -v vmstat >/dev/null 2>&1; then
        line=$(vmstat 1 2 2>/dev/null | awk 'NR==2{for(i=1;i<=NF;i++) h[$i]=i} NR==4{print $h["wa"], $h["si"], $h["so"]}')
        read -r io si so <<<"$line"
        if [[ "${io:-}" =~ ^[0-9]+$ ]]; then
            if [ "$io" -ge 20 ]; then tempo_say warn "I/O-Wartezeit der CPU $io % (Platte bremst)"; tempo_tip "Platte bremst (I/O-Wait $io %) → iostat -x 2 (apt install sysstat), Datenbank-Puffer prüfen, Backups nicht tagsüber"; else tempo_say ok "I/O-Wartezeit $io %"; fi
            [[ "${si:-0}" =~ ^[0-9]+$ ]] && [[ "${so:-0}" =~ ^[0-9]+$ ]] && [ $(( si + so )) -gt 100 ] && { tempo_say warn "Swap wird aktiv ein-/ausgelagert (si $si, so $so)"; }
        fi
    fi
    up=$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || true)
    if [ "$up" = bbr ]; then tempo_say ok "TCP: BBR ($(sysctl -n net.core.default_qdisc 2>/dev/null))"
    else tempo_say warn "TCP: ${up:-?} (nicht BBR)"; tempo_bbr_available && tempo_tip "TCP-Überlastregelung ist ${up:-cubic} → ghostnode tempo an bbr (schnellere Downloads bei Paketverlust)"; fi
}
tempo_check_web() {
    local hdr st enc proto
    echo "${c_b:-}Webserver${c_0:-}"
    if ! command -v nginx >/dev/null 2>&1; then tempo_say info "kein nginx (Apache steht direkt vorne) – Brotli per nginx entfällt"; return 0; fi
    if [ -n "${DOMAIN:-}" ] && command -v curl >/dev/null 2>&1; then
        hdr=$(curl -sk --max-time 6 --http2 -o /dev/null -D - -H 'Accept-Encoding: br, gzip' --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/" 2>/dev/null | tr -d '\r' || true)
        proto=$(awk 'NR==1{print $1}' <<<"$hdr"); st=$(awk 'NR==1{print $2}' <<<"$hdr"); enc=$(awk 'tolower($1)=="content-encoding:"{print tolower($2)}' <<<"$hdr")
        if [ -z "$proto" ]; then tempo_say info "Live-Test von https://$DOMAIN/ nicht möglich (kein Zertifikat/Antwort)"
        else
            case "$proto" in HTTP/2*) tempo_say ok "HTTP/2 aktiv" ;; *) tempo_say warn "nur $proto (kein HTTP/2)"; tempo_tip "HTTP/2 fehlt in den nginx-Server-Blöcken → ghostnode update (schreibt „http2 on;“ in unsere Blöcke, mit nginx -t und Rückbau)" ;; esac
            case "$enc" in br) tempo_say ok "Antwort mit Brotli komprimiert" ;; gzip) tempo_say warn "nur gzip (kein Brotli)"; tempo_tip "Brotli fehlt → ghostnode tempo an brotli" ;; *) [ "${st:-}" = 200 ] && { tempo_say warn "Startseite unkomprimiert"; tempo_tip "Keine Komprimierung der Startseite → ghostnode tempo an brotli (aktiviert auch gzip für Proxy-Antworten)"; } ;; esac
        fi
    else tempo_say info "kein Live-Test (DOMAIN oder curl fehlt)"; fi
}
tempo_check_mstdn() {
    local p
    mstdn_installed || return 0
    mstdn_load
    echo "${c_b:-}Mastodon${c_0:-}"
    if command -v docker >/dev/null 2>&1; then
        p=$(docker stats --no-stream --format '{{.Name}}  {{.MemUsage}}  CPU {{.CPUPerc}}' 2>/dev/null | grep -i "${MSTDN_PROJECT:-mastodon}" || true)
        if [ -n "$p" ]; then while IFS= read -r p; do tempo_say info "$p"; done <<<"$p"; else tempo_say info "keine laufenden Mastodon-Container gefunden"; fi
    fi
    if [ -z "$(mstdn_env_get WEB_CONCURRENCY)" ]; then tempo_tip "Mastodon läuft mit den Standard-Größen → ghostnode tempo an mastodon (Puma/Sidekiq nach RAM und Kernen)"; else tempo_say ok "Größen gesetzt: Web $(mstdn_env_get WEB_CONCURRENCY) × $(mstdn_env_get MAX_THREADS), Sidekiq $(mstdn_env_get SIDEKIQ_CONCURRENCY), DB_POOL $(mstdn_env_get DB_POOL)"; fi
}
tempo_check() {   # nur lesen – ändert nichts
    TEMPO_TIPS=()
    tempo_load
    echo "${c_b:-}Speedboost – Messung${c_0:-} ($(tune_cores) Kerne, $(tune_mem_mb) MB RAM)"
    tempo_check_php; tempo_check_db; tempo_check_system; tempo_check_web; tempo_check_mstdn
    echo
    echo "${c_b:-}Das bremst bei dir${c_0:-}"
    if [ "${#TEMPO_TIPS[@]}" = 0 ]; then echo "  Nichts Auffälliges gefunden."
    else local t; for t in "${TEMPO_TIPS[@]}"; do echo "  • $t"; done
        echo "  Alles auf einmal: ghostnode tempo an   (rückgängig: ghostnode tempo aus)"; fi
}
cmd_tempo() {   # ghostnode tempo [check|an|aus|status|reset] [punkt…]
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status|liste) tempo_status ;;
        check|pruefen|prüfen|messen) tempo_check ;;
        an|on|ein) tempo_switch an "${pos[@]:1}" ;;
        aus|off) tempo_switch aus "${pos[@]:1}" ;;
        reset) tempo_load; tempo_on opcache || die "OPcache-Punkt ist aus (ghostnode tempo an opcache)."; svc reload "php$(tempo_pv)-fpm" 2>/dev/null || svc restart "php$(tempo_pv)-fpm"; tempo_stamp_touch; ok "OPcache zurückgesetzt (PHP-FPM neu geladen)" ;;
        *) die "Aufruf: ghostnode tempo [status|check|an [punkt…]|aus [punkt…]|reset]   Punkte: 1 opcache, 2 bbr, 3 brotli, 4 mastodon, 5 zram, 6 slowlog" ;;
    esac
}
# <<< gn-tempo
