#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2016   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Nextcloud-Rolle in server/ghostnode-root.sh (Block „gn-nextcloud“, server/module/61-nextcloud.sh) – nur mit Mocks:
# docker/compose/occ, mysql/mysqldump, php/runuser, systemctl, nginx, certbot und curl sind Platzhalter; alle Pfade liegen in einem
# Wegwerf-Ordner – kein Netz, kein /etc, keine echte Datenbank, kein Docker.
# Aufruf: bash tools/tests/nextcloud_root_test.sh   (läuft auch in tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
eval "$(root_func conf_source_ok)"; eval "$(root_func rand)"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (gesamt)"
bash -n "$HERE/../../server/module/61-nextcloud.sh"; t $(( $? == 0 )) "bash -n 61-nextcloud.sh"

# ---- Block herauslösen (+ feste Werte, save_kv, run_backup), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
NC_DIR=$T/opt/ghostnode/nextcloud; NC_DATA=$T/var/lib/ghostnode-nextcloud; NC_STATE=$T/var/lib/ghostnode/nextcloud.json; NC_LOG=$T/nextcloud.log
NC_UNIT_DIR=$T/systemd; NC_NGINX_DIR=$T/nginx; NC_LE_LIVE=$T/le; NC_BACKUP_BIN=$T/sbin/ghostnode-backup; NC_DB_SOCK=$T/run/mysqld/mysqld.sock; NC_DBPROXY_DIR=$T/run/ghostnode-ncdb
NC_WAIT=5; NC_WAIT_UP=6; NC_OFFICE_WAIT=2; ST=$T/st
mkdir -p "$NC_UNIT_DIR" "$T/sbin" "$T/bin" "$T/web/tools" "$(dirname "$NC_STATE")" "$(dirname "$NC_DB_SOCK")" "$ST"
mkdir -p "$NC_DBPROXY_DIR"; for so in "$NC_DB_SOCK" "$NC_DBPROXY_DIR/mysqld.sock"; do python3 -I -c 'import socket,sys; s=socket.socket(socket.AF_UNIX); s.bind(sys.argv[1])' "$so"; done
eval "$(sed -n '/^NC_VERSION=/p; /^NC_IMAGE=/p; /^NC_KV_IMAGE=/p; /^NC_OIDC_APP_VERSION=/p; /^NC_OIDC_APP_URL=/p; /^NC_OIDC_APP_SHA256=/p; /^NC_OFFICE_IMAGE=/p; /^NC_OFFICE_APP_VERSION=/p; /^NC_OFFICE_APP_URL=/p; /^NC_OFFICE_APP_SHA256=/p; /^save_kv() {/,/^}/p; /^run_backup() {/,/^}/p' "$RSRC")"
eval "$(root_block nextcloud)"
declare -F nc_install nc_upgrade nc_rollback nc_snapshot nc_compose_yml nc_nginx_conf nc_unit_text nc_cron_timer_text nc_backup_hook_text nc_sso nc_sso_cmd nc_speicher_cmd nc_remove nc_status cmd_nextcloud >/dev/null
t $(( $? == 0 )) "gn-nextcloud-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"; ARGV=$T/argv.log; : > "$ARGV"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
chown() { echo "chown $*" >> "$LOG"; }
install() { local a=() s=''; for x in "$@"; do if [ -n "$s" ]; then s=''; continue; fi; case "$x" in -o|-g) s=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }
svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }; apt-get() { echo "apt-get $*" >> "$LOG"; }; need_port() { echo "need_port $*" >> "$LOG"; }; pel_docker() { echo "pel_docker" >> "$LOG"; }
ACTIVE=0; is_active() { [ "$ACTIVE" = 1 ]; }
systemctl() { echo "systemctl $*" >> "$LOG"; }; journalctl() { :; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
nginx_h2_listen() { printf ' http2'; }; nginx_h2_on() { :; }
certbot() { echo "certbot $*" >> "$LOG"; return 1; }
DNSOK=0; dns_ok() { [ "$DNSOK" = 1 ]; }; public_ip() { echo 203.0.113.7; }
dpkg() { echo amd64; }
sleep() { :; }; setup_cron() { echo "setup_cron" >> "$LOG"; }
WANT="web db cron"; want() { [[ " $WANT " == *" $1 "* ]]; }
DOMAIN=example.org; APP_USER=ghostnode; HAS_SYSTEMD=1; YES=0; NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx; c_b=; c_0=; ARGS=()
WEB_DIR=$T/web; : > "$WEB_DIR/tools/nextcloud-oidc.php"
SECRET=gns_$(printf 'c3%.0s' {1..24}); CID=gnc_$(printf 'd4%.0s' {1..12})
printf '#!/bin/sh\necho "BACKUP" >> "%s"\nexit "${STUB_BK_RC:-0}"\n' "$LOG" > "$NC_BACKUP_BIN"; chmod 755 "$NC_BACKUP_BIN"

# ---- Platzhalter-Programme über PATH (Umgebungsvariablen wie OC_PASS sehen nur echte Prozesse)
cat > "$T/bin/docker" <<'EOF'
#!/bin/bash
# Platzhalter für docker/compose: Zustand in $ST, config.php als JSON (nccfg.py). Befehle im Container, die nicht occ sind (tar, cat, sed, sh -c …),
# laufen hier lokal mit umgeschriebenen Pfaden (/var/www → $NC_DATA, /srv/ncdata → $NC_DATA/data) – so prüft der Test echte Dateien.
echo "docker $*" >> "$ARGV"
trap '' PIPE   # „… ps | grep -qx app“ mit pipefail: grep endet nach dem ersten Treffer – ein SIGPIPE hier ließ den Test selten scheitern
S=$ST
rd() { cat "$S/$1" 2>/dev/null || echo "$2"; }
case "${1:-}" in
    image) exit "${STUB_IMG_RC:-0}" ;;
    pull) exit "${STUB_PULL_RC:-0}" ;;
    --version) echo "Docker version 27.0.0"; exit 0 ;;
    compose) shift ;;
    *) exit 0 ;;
esac
[ "${1:-}" = version ] && exit 0
f=''; while [ "${1:-}" = -p ] || [ "${1:-}" = -f ]; do [ "$1" = -f ] && f=$2; shift 2; done
sub=${1:-}; shift
case "$sub" in
    pull) exit "${STUB_PULL_RC:-0}" ;;
    up) img=$(sed -n '/^  app:/,/^  redis:/s/^    image: //p' "$f"); v=$(sed -E 's/.*nextcloud:([0-9.]+)-apache@.*/\1/' <<<"$img")
        echo "$img" > "$S/image"; grep -q "127.0.0.1:18120:80" "$f" && echo 1 > "$S/port" || echo 0 > "$S/port"
        if [ "$(rd installed 0)" = 1 ] && [ "$(rd version x)" != "$v" ]; then
            [ "${STUB_UPGRADE_FAIL:-0}" = 1 ] && { echo 0 > "$S/running"; exit 0; }   # Einstieg bricht beim Upgrade ab → Container aus
            echo "$v" > "$S/version"; echo "$v" >> "$S/upgrades"
        fi
        [ "$(rd installed 0)" = 1 ] || echo "$v" > "$S/version"
        echo 1 > "$S/running"; exit 0 ;;
    stop|down) echo 0 > "$S/running"; exit 0 ;;
    ps) [ "$(rd running 0)" = 1 ] && { printf 'app\nredis\n'; grep -q '^  office:' "$f" && echo office; }; exit 0 ;;
    logs) echo "app | db password=Geheim12345 token gns_abcdefabcdef"; exit 0 ;;
    run|exec) ;;
    *) exit 0 ;;
esac
[ "$sub" = exec ] && [ "$(rd running 0)" != 1 ] && exit 1
ep=''; vols=(); while [ $# -gt 0 ]; do case "$1" in -T|--rm|--no-deps) shift ;; -u|-w|-e) shift 2 ;; -v) vols+=("$2"); shift 2 ;; --entrypoint) ep=$2; shift 2 ;; app|redis) shift; break ;; *) shift ;; esac; done
cmd=("$@"); [ -n "$ep" ] && cmd=("$ep" "${cmd[@]}")
all="${cmd[*]}"
case "$all" in
    *config:import*) n=$(find "$S" -name 'import.*' | wc -l); cat > "$S/import.$n.json"; python3 -I "$NCCFG" import "$S/import.$n.json" || exit 1; exit "${STUB_IMPORT_RC:-0}" ;;
    *files_external:import*) cat > "$S/fe.json"; echo "importiert: $(cat "$S/fe.json")"; [ "${STUB_FE_OK:-1}" = 1 ] && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); print(json.dumps([{"mount_id": 9, "mount_point": d[0]["mount_point"], "storage": "SFTP"}]))' "$S/fe.json" > "$S/fe.list"; exit 0 ;;
    *cron.php*) exit 0 ;;
    *ATTR_INIT_COMMAND*) echo 1002; exit 0 ;;
    *hosting/discovery*) [ "${STUB_OFFICE_REACH:-1}" = 1 ] && printf '<?xml version="1.0"?><wopi-discovery></wopi-discovery>'; exit 0 ;;
    *file_get_contents*) [ "${STUB_HAIRPIN:-1}" = 1 ] && printf '{"issuer":"https://example.org","authorization_endpoint":"https://example.org/oauth/authorize"}'; exit 0 ;;
esac
if [ "${cmd[0]}" = php ]; then
    if [[ "$all" == *console.php* ]]; then   # nc_occ_secret: Befehlszeile als JSON auf stdin
        mapfile -t occ < <(python3 -I -c 'import json,sys; print("\n".join(json.load(sys.stdin)["a"]))')
        printf '%s\n' "${occ[@]}" > "$S/stdin_occ.$(date +%s%N)"
    else occ=(); seen=0; for a in "${cmd[@]}"; do [ "$seen" = 1 ] && occ+=("$a"); [ "$a" = occ ] && seen=1; done; fi
    c=${occ[0]:-}; rest=("${occ[@]:1}")
    case "$c" in
        status) [ "$(rd installed 0)" = 1 ] && mm=$(python3 -I "$NCCFG" config:system:get maintenance 2>/dev/null) || mm=false; v=$(rd version 0)
            printf '{"installed":%s,"version":"%s.1","versionstring":"%s","maintenance":%s,"needsDbUpgrade":false}\n' "$([ "$(rd installed 0)" = 1 ] && echo true || echo false)" "$v" "$v" "${mm:-false}" ;;
        maintenance:install) echo 1 > "$S/installed"; echo 42 > "$S/db_tables"; { [ "$sub" = run ] && grep -q '^    network_mode: none$' "$f" && echo offline || echo online; } > "$S/install_net"
            for a in "${rest[@]}"; do case "$a" in --database-pass=*) echo "${a#*=}" > "$S/inst_dbpass" ;; --admin-pass=*) echo "${a#*=}" > "$S/inst_admpass" ;; esac; done
            python3 -I "$NCCFG" init "$(cat "$S/inst_dbpass" 2>/dev/null)"; exit "${STUB_INSTALL_RC:-0}" ;;
        maintenance:mode) case "${rest[*]}" in *--on*) python3 -I "$NCCFG" config:system:set maintenance --type=boolean --value=true ;; *--off*) python3 -I "$NCCFG" config:system:set maintenance --type=boolean --value=false ;;
                          *) [ "$(python3 -I "$NCCFG" config:system:get maintenance 2>/dev/null)" = true ] && echo "Maintenance mode is currently enabled" || echo "Maintenance mode is currently disabled" ;; esac ;;
        config:system:set|config:system:get|config:system:delete) python3 -I "$NCCFG" "$c" "${rest[@]}"; exit $? ;;
        user_oidc:provider) if [ "${#rest[@]}" -gt 0 ]; then echo "${rest[0]}" > "$S/provider"; printf '%s\n' "${rest[@]}" > "$S/provider.args"; echo "Provider gespeichert: ${rest[*]}"; else cat "$S/provider" 2>/dev/null; fi ;;
        user:list) if [[ " ${rest[*]} " == *" --info "* ]]; then cat "$S/users.json" 2>/dev/null || echo '{}'
                   else printf '{"notfall-admin":"notfall-admin"%s}\n' "$([ "${STUB_EXTRA_USER:-0}" = 1 ] && echo ',"boese":"boese"')"; fi ;;
        group:list) printf '{"admin":["notfall-admin"%s]}\n' "$([ "${STUB_EXTRA_ADMIN:-0}" = 1 ] && echo ',"boese"')" ;;
        user:disable|user:enable) echo "$c ${rest[0]}" >> "$S/useracts"
            python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d[sys.argv[2]]["enabled"]=(sys.argv[3]=="user:enable"); json.dump(d,open(f,"w"))' "$S/users.json" "${rest[0]}" "$c" ;;
        user:auth-tokens:delete) echo "tokens ${rest[*]}" >> "$S/useracts" ;;
        files_external:list) cat "$S/fe.list" 2>/dev/null || echo '[]' ;;
        user:info) if [ "${rest[0]:-}" = --output=json ]; then   # Nextcloud findet Kennungen ohne Groß-/Kleinschreibung; Konten: Kennung Gruppen…
                       u=${rest[-1]}; l=$(awk -v u="${u,,}" 'tolower($1) == u' "$S/nc_konten" 2>/dev/null | head -1)
                       [ -n "$l" ] || { echo "user not found"; exit 1; }
                       [ -n "${STUB_UINFO_RAW:-}" ] && { printf '%s' "$STUB_UINFO_RAW"; exit 0; }
                       read -r id gr <<<"$l"; python3 -I -c 'import json,sys; print(json.dumps({"user_id": sys.argv[1], "display_name": "x", "groups": [g for g in sys.argv[2].split(",") if g]}))' "$id" "${gr:-}"
                   else [ -f "$S/occ_out" ] && cat "$S/occ_out"; exit "${STUB_OCC_RC:-0}"; fi ;;
        *) [ -n "${STUB_OCC_SLEEP:-}" ] && sleep "$STUB_OCC_SLEEP"; [ -f "$S/occ_out" ] && cat "$S/occ_out"; exit "${STUB_OCC_RC:-0}" ;;   # Werkzeuge: vorgegebene Ausgabe/Rückgabe
    esac
    exit 0
fi
# alles andere: lokal mit umgeschriebenen Pfaden (so wie www-data es im Container täte)
ncd=$(sed -n 's#^        source: \(.*/ncdata\)$#\1#p' "$f" 2>/dev/null | head -n 1); ncd=${ncd:-$NC_DATA/data}   # Hauptspeicher Storage Box: /srv/ncdata = Box
out=(); for a in "${cmd[@]}"; do
    for v in "${vols[@]}"; do vs=${v%%:*}; vd=${v#*:}; vd=${vd%%:*}; [[ "$a" == "$vd"* ]] && a=$vs${a#"$vd"}; done   # docker run -v QUELLE:ZIEL
    a=${a//\/var\/www\/html/$NC_DATA/html}; a=${a//\/srv\/ncdata/$ncd}; a=${a//\/var\/www/$NC_DATA}; out+=("$a"); done
echo "lokal ${out[0]}" >> "$S/lokal"
[ "${out[0]}" = sh ] && out[0]=bash
exec "${out[@]}"
EOF
# config.php des Platzhalters: JSON in $NC_DATA/html/config/config.php (so prüft die Rücknahme dieselbe Datei wie in echt)
NCCFG=$T/nccfg.py
cat > "$NCCFG" <<'EOF'
import json, os, sys
f = os.environ["NCCFG_FILE"]
def load():
    try: return json.load(open(f))
    except Exception: return None
def save(d): os.makedirs(os.path.dirname(f), exist_ok=True); json.dump(d, open(f, "w"))
op = sys.argv[1]; a = sys.argv[2:]
if op == "init":
    save({"instanceid": "ocabc123", "passwordsalt": "salzsalz", "secret": "geheimgeheim", "datadirectory": "/srv/ncdata", "dbname": "nextcloud",
          "dbtype": os.environ.get("STUB_DBTYPE", "mysql"), "dbuser": "nextcloud", "dbpassword": a[0] if a else "", "trusted_domains": {"0": "localhost"}}); sys.exit(0)
d = load()
if d is None: sys.exit(1)
if op == "import":
    new = json.load(open(a[0]))["system"]
    if os.environ.get("STUB_IMPORT_REPLACE") == "1": d = new
    else: d.update(new)
    save(d); sys.exit(0)
keys = [x for x in a if not x.startswith("--")]
opts = dict(x[2:].split("=", 1) if "=" in x else (x[2:], "") for x in a if x.startswith("--"))
if op == "config:system:set":
    v = opts.get("value", ""); t = opts.get("type", "string")
    v = (v == "true") if t == "boolean" else int(v) if t == "integer" else v
    c = d
    for k in keys[:-1]: c = c.setdefault(k, {})
    c[keys[-1]] = v; save(d); sys.exit(0)
c = d
for k in keys[:-1]: c = c.get(k, {}) if isinstance(c, dict) else {}
if op == "config:system:delete":
    if isinstance(c, dict): c.pop(keys[-1], None)
    save(d); sys.exit(0)
if op == "config:system:get":
    if not isinstance(c, dict) or keys[-1] not in c: sys.exit(1)
    v = c[keys[-1]]
    if isinstance(v, dict): print("\n".join(str(x) for x in v.values()))
    elif isinstance(v, bool): print("true" if v else "false")
    else: print(v)
EOF
NCCFG_FILE=$NC_DATA/html/config/config.php
cat > "$T/bin/mysql" <<'EOF'
#!/bin/sh
echo "mysql $*" >> "$ARGV"
case "$*" in *information_schema*) cat "$ST/db_tables" 2>/dev/null || echo 0; exit 0 ;; esac
if [ -t 0 ]; then :; else cat >> "$ST/sql.log"; fi
grep -q 'DROP DATABASE' "$ST/sql.log" 2>/dev/null && [ "$(tail -c 300 "$ST/sql.log" | grep -c 'DROP DATABASE')" -gt 0 ] && tail -n 1 "$ST/sql.log" | grep -q 'DROP DATABASE' && echo 0 > "$ST/db_tables"
exit "${STUB_MYSQL_RC:-0}"
EOF
cat > "$T/bin/mysqldump" <<'EOF'
#!/bin/sh
echo "mysqldump $*" >> "$ARGV"
echo "-- dump $(cat "$ST/version" 2>/dev/null)"
EOF
cat > "$T/bin/php" <<EOF
#!/bin/sh
echo "php \$*" >> "$ARGV"
case " \$* " in
    *" ensure "*) case " \$* " in *" --rotate "*) s="$SECRET" ;; *) s="" ;; esac; printf '{"client_id":"%s","secret":"%s","created":true}\n' "$CID" "\$s" ;;
    *" remove "*) echo '{"removed":true}' ;;
    *" liste"*) [ -f "$ST/web_fail" ] && exit 1; cat "$ST/web_subs.json" 2>/dev/null || echo '{"v":1,"ok":true,"subs":[]}' ;;
esac
EOF
cat > "$T/bin/runuser" <<'EOF'
#!/bin/sh
echo "runuser $*" >> "$ARGV"
[ "$1" = -u ] && shift 2; [ "$1" = -- ] && shift
exec "$@"
EOF
cat > "$T/bin/curl" <<'EOF'
#!/bin/bash
echo "curl $*" >> "$ARGV"
o=''; prev=''; for a in "$@"; do [ "$prev" = -o ] && o=$a; prev=$a; done
case "$*" in
    *user_oidc-v*) [ -n "$o" ] && cp "$FAKE_TGZ" "$o"; exit "${STUB_CURL_RC:-0}" ;;
    *richdocuments-v*) [ -n "$o" ] && cp "$FAKE_RD_TGZ" "$o"; exit "${STUB_CURL_RC:-0}" ;;
    *hosting/discovery*) printf '%s' "${STUB_OFFICE_CODE:-200}" ;;
    *status.php*) v=$(cat "$ST/version" 2>/dev/null); printf '{"installed":true,"maintenance":false,"needsDbUpgrade":false,"versionstring":"%s"}' "$v" ;;
    *caldav*) printf '301' ;;
esac
exit 0
EOF
chmod 755 "$T/bin/"*; PATH="$T/bin:$PATH"; export NC_DATA STUB_EXTRA_USER STUB_EXTRA_ADMIN STUB_DBTYPE ARGV ST NCCFG NCCFG_FILE STUB_FE_OK STUB_HAIRPIN STUB_IMPORT_REPLACE STUB_IMG_RC STUB_PULL_RC STUB_UPGRADE_FAIL STUB_INSTALL_RC STUB_IMPORT_RC STUB_MYSQL_RC STUB_BK_RC STUB_CURL_RC FAKE_TGZ FAKE_RD_TGZ STUB_OFFICE_REACH STUB_OFFICE_CODE
# gefälschtes user_oidc-Archiv (ein Ordner user_oidc/, Version 8.13.0)
mkdir -p "$T/tgz/user_oidc/appinfo"; printf '<info>\n\t<id>user_oidc</id>\n\t<version>%s</version>\n</info>\n' "$NC_OIDC_APP_VERSION" > "$T/tgz/user_oidc/appinfo/info.xml"
FAKE_TGZ=$T/user_oidc.tgz; tar -czf "$FAKE_TGZ" -C "$T/tgz" user_oidc

# ---- feste Versionen
nc_pins_ok 2>/dev/null; t $(( $? == 0 )) "Nextcloud, Valkey und user_oidc fest eingetragen (Tag + Digest, Version + SHA-256)"
grep -q '^NC_VERSION=34\.0\.6$' "$RSRC" && grep -q '^NC_IMAGE=docker\.io/library/nextcloud:34\.0\.6-apache@sha256:143c5910670b7364debbbbe99a82924d96dfe0a5fcc00c2c8639b366ffc4916c$' "$RSRC"
t $(( $? == 0 )) "gepinnt: nextcloud 34.0.6-apache mit Digest des Multi-Arch-Index"
grep -q '^NC_KV_IMAGE=docker\.io/valkey/valkey:8\.1\.12-alpine@sha256:[0-9a-f]\{64\}' "$RSRC" && grep -q '^NC_OIDC_APP_VERSION=8\.13\.0$' "$RSRC" && grep -q '^NC_OIDC_APP_SHA256=6f13fa0477144a6812d8648626c64cee91807d1d0b60ca41424543086b9e2775$' "$RSRC"
t $(( $? == 0 )) "gepinnt: Valkey 8.1.12 (BSD-3-Clause, kein Redis), user_oidc 8.13.0 + SHA-256"
( NC_IMAGE=docker.io/library/nextcloud:TODO; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Abbild ohne Digest → abgelehnt"
( NC_VERSION=35.0.3; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "NC_VERSION passt nicht zum Tag → abgelehnt"
( NC_IMAGE=${NC_IMAGE/-apache/-fpm}; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Variante fpm statt apache → abgelehnt"
( NC_OIDC_APP_SHA256=TODO; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "user_oidc ohne SHA-256 → abgelehnt"
( NC_OIDC_APP_URL=https://example.org/user_oidc.tgz; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "user_oidc von fremder Adresse → abgelehnt"
: > "$OUT"; ( NC_KV_IMAGE=TODO; nc_load; nc_preflight ) 2>/dev/null; t $(( $? != 0 )) "install (preflight) bricht bei TODO-Pin ab"
has "$OUT" '^DIE Nextcloud ist nicht fest eingetragen' && [ ! -e "$NC_CONF" ] && [ ! -e "$NC_DIR" ]; t $(( $? == 0 )) "… mit Hinweis, ohne Dateien anzulegen"
nc_host_ok cloud.example.org && ! nc_host_ok example.org && ! nc_host_ok www.example.org && ! nc_host_ok 'cloud.example.org;rm' && ! nc_host_ok 'Cloud..x'; t $(( $? == 0 )) "Adresse: nur gültige Subdomain, nie die Hauptdomain"
nc_step_ok 34.0.6 34.0.6 && nc_step_ok 34.0.6 34.0.9 && nc_step_ok 34.0.6 35.0.3; t $(( $? == 0 )) "Versionsschritt: gleich, Patch, eine Hauptversion → erlaubt"
! nc_step_ok 34.0.6 36.0.1 && [[ "$NC_STEP_WHY" == *"mehr als eine Hauptversion"* ]]; t $(( $? == 0 )) "Versionsschritt: zwei Hauptversionen → verweigert (mit Grund)"
! nc_step_ok 35.0.3 34.0.6 && [[ "$NC_STEP_WHY" == *"zurück geht nie"* ]]; t $(( $? == 0 )) "Versionsschritt: zurück → verweigert"
( MEM=$T/mem; echo 'MemTotal: 999999 kB' > "$MEM"; NC_MEMINFO=$MEM; nc_load; mv "$NC_DB_SOCK" "$NC_DB_SOCK.x"; nc_preflight ) >/dev/null 2>&1; rc=$?
[ -S "$NC_DB_SOCK.x" ] && mv "$NC_DB_SOCK.x" "$NC_DB_SOCK"; t $(( rc != 0 )) "ohne MariaDB-Socket → abgebrochen"

# ---- erzeugte Dateien
nc_load
is "$NC_HOST" "cloud.example.org" "Vorgabe: cloud.<domain>"
Y=$(NC_READY=1 nc_compose_yml); Y0=$(NC_READY=0 nc_compose_yml)
grep -qF "      - '127.0.0.1:18120:80'" <<<"$Y" && ! grep -q '0\.0\.0\.0' <<<"$Y"; t $(( $? == 0 )) "Compose: Port nur 127.0.0.1:18120"
! grep -q 'ports:\|18120' <<<"$Y0"; t $(( $? == 0 )) "Compose: vor fertiger, geprüfter Einrichtung KEIN veröffentlichter Port"
python3 -I -c 'import sys
y=sys.stdin.read(); app=y.split("  app:")[1].split("  redis:")[0]; kv=y.split("  redis:")[1].split("networks:\n  nc_front")[0]
assert "security_opt: [\x27no-new-privileges:true\x27]" in app and "cap_drop: [ALL]" in app
caps=app.split("cap_add: [")[1].split("]")[0].replace(" ","").split(",")
assert set(caps) <= {"CHOWN","DAC_OVERRIDE","FOWNER","SETUID","SETGID","NET_BIND_SERVICE","KILL","AUDIT_WRITE"} and "SYS_ADMIN" not in app and "privileged" not in y
assert "cap_drop: [ALL]" in kv and "read_only: true" in kv and "user: \x27999:999\x27" in kv and "no-new-privileges:true" in kv' <<<"$Y"
t $(( $? == 0 )) "Compose: no-new-privileges, alle Fähigkeiten weg bis auf die nötigen; Valkey ohne Fähigkeiten, nur lesbar, nicht als root"
grep -qF "    image: $NC_IMAGE" <<<"$Y" && grep -qF "    image: $NC_KV_IMAGE" <<<"$Y"; t $(( $? == 0 )) "Compose: feste Abbilder (Tag + Digest)"
grep -qF "      - $NC_DATA/html:/var/www/html" <<<"$Y" && grep -qF "      - $NC_DATA/data:/srv/ncdata" <<<"$Y" && grep -qF "      - $NC_DBPROXY_DIR:/run/mysqld:ro" <<<"$Y" && ! grep -qF "$T/run/mysqld:" <<<"$Y"
t $(( $? == 0 )) "Compose: Code + Daten getrennt, MariaDB nur über die Weiterleitung (nie der Socket der MariaDB selbst)"
grep -qF "        - subnet: $NC_SUBNET" <<<"$Y" && grep -qF "          gateway: $NC_GW" <<<"$Y" && grep -q 'internal: true' <<<"$Y" && grep -qF "APACHE_DISABLE_REWRITE_IP: '1'" <<<"$Y"
t $(( $? == 0 )) "Compose: festes Netz (ein vertrauter Proxy), Valkey nur intern, Apache schreibt die IP nicht um"
grep -qF "PHP_UPLOAD_LIMIT: '16G'" <<<"$Y" && grep -qF "APACHE_BODY_LIMIT: '0'" <<<"$Y" && grep -qF "REDIS_HOST: nc-redis" <<<"$Y"; t $(( $? == 0 )) "Compose: Uploads bis 16G, Valkey als Cache"
! grep -qiE 'password|secret|gns_|MYSQL_' <<<"$Y"; t $(( $? == 0 )) "Compose: keine Geheimnisse"
grep -qF '      - "example.org:host-gateway"' <<<"$Y"; t $(( $? == 0 )) "Compose: Webseite über den Host erreichbar (extra_hosts host-gateway, kein Hairpin-NAT)"
( DOMAIN='bad domain;x'; nc_compose_yml ) | grep -q 'extra_hosts'; t $(( $? != 0 )) "Compose: ungültige Domain → kein extra_hosts"
U=$(nc_unit_text); grep -qxF "ExecStart=/usr/bin/docker compose -p ghostnode-nextcloud -f $NC_DIR/docker-compose.yml up -d --remove-orphans" <<<"$U" && grep -qxF 'Requires=docker.service ghostnode-nextcloud-db.service' <<<"$U"
t $(( $? == 0 )) "Unit: Compose-Projekt ghostnode-nextcloud (braucht die MariaDB-Weiterleitung)"
DU=$(nc_dbproxy_unit_text)
for k in "User=gn-ncdb" "Group=gn-ncdb" "NoNewPrivileges=true" "ProtectSystem=strict" "CapabilityBoundingSet=" "RestrictAddressFamilies=AF_UNIX" "RuntimeDirectoryPreserve=yes" \
         "ExecStart=/usr/bin/socat UNIX-LISTEN:$NC_DBPROXY_DIR/mysqld.sock,fork,unlink-early,mode=0666 UNIX-CONNECT:$NC_DB_SOCK"; do grep -qxF "$k" <<<"$DU"; t $(( $? == 0 )) "DB-Weiterleitung: $k"; done
! grep -q '^User=root' <<<"$DU"; t $(( $? == 0 )) "DB-Weiterleitung nie als root (MariaDB sieht gn-ncdb, nicht UID 0)"
CS=$(nc_cron_service_text); CT=$(nc_cron_timer_text)
grep -qF 'exec -T -u www-data app php -f /var/www/html/cron.php' <<<"$CS" && grep -qxF 'OnUnitActiveSec=5min' <<<"$CT" && grep -qxF 'Unit=ghostnode-nextcloud-cron.service' <<<"$CT"
t $(( $? == 0 )) "Hintergrundjobs: cron.php im Container als www-data, Timer alle 5 Minuten (kein AJAX-Cron)"
N0=$(nc_nginx_conf 0 0); N1=$(nc_nginx_conf 1 0); N2=$(nc_nginx_conf 1 1)
! grep -q 'proxy_pass\|listen 443' <<<"$N0" && grep -q 'return 503' <<<"$N0" && grep -q 'acme-challenge' <<<"$N0"; t $(( $? == 0 )) "nginx ohne Zertifikat: nur ACME + 503"
! grep -q 'proxy_pass' <<<"$N1" && grep -q 'listen 443 ssl http2;' <<<"$N1" && grep -q 'return 503 "Nextcloud wird eingerichtet' <<<"$N1"; t $(( $? == 0 )) "nginx vor fertiger Einrichtung: 443 nur 503 (Web-Installer nie erreichbar)"
h2=$(awk '/^server \{/{n++} n==2' <<<"$N2")
grep -q "proxy_pass http://127.0.0.1:18120;" <<<"$h2" && grep -q 'proxy_set_header X-Forwarded-Proto https;' <<<"$h2" && grep -q 'proxy_set_header Host $host;' <<<"$h2"; t $(( $? == 0 )) "nginx: Weiterleitung an 127.0.0.1:18120 mit Host + X-Forwarded-Proto"
grep -q 'client_max_body_size 16G;' <<<"$h2" && grep -q 'proxy_request_buffering off;' <<<"$h2" && grep -q 'proxy_read_timeout 3600s;' <<<"$h2" && grep -q 'client_body_timeout 3600s;' <<<"$h2"; t $(( $? == 0 )) "nginx: große Uploads (16G, ohne Puffer, lange Zeitgrenzen)"
grep -q 'location = /.well-known/carddav { return 301 https://$host/remote.php/dav/; }' <<<"$h2" && grep -q 'location = /.well-known/caldav { return 301 https://$host/remote.php/dav/; }' <<<"$h2"; t $(( $? == 0 )) "nginx: CalDAV/CardDAV-Weiterleitungen"
is "$(grep -c 'Strict-Transport-Security "max-age=31536000" always' <<<"$N2")" "1" "nginx: HSTS genau einmal (≥ 180 Tage)"
! grep -qiE 'X-Frame-Options|X-Content-Type-Options|Referrer-Policy|X-Robots-Tag|Content-Security-Policy' <<<"$N2"; t $(( $? == 0 )) "nginx: keine doppelten Sicherheits-Kopfzeilen (setzt Nextcloud selbst)"
H=$(nc_backup_hook_text); printf '%s\n' "$H" > "$T/hook.sh"; bash -n "$T/hook.sh"; t $(( $? == 0 )) "Backup-Hook: bash -n"
grep -q 'maintenance:mode --on' <<<"$H" && grep -q 'maintenance:mode --off' <<<"$H" && grep -q "mysqldump --protocol=socket -uroot --single-transaction --default-character-set=utf8mb4 nextcloud" <<<"$H" \
  && grep -q 'nextcloud-einstellungen.tar.gz' <<<"$H" && grep -q 'app:list --output=json' <<<"$H" && grep -q 'NC_BACKUP_FEHLER=1' <<<"$H"
t $(( $? == 0 )) "Backup-Hook: Wartungsmodus während des Dumps, Datenbank, config/, App-Liste, Fehler gemeldet"
grep -q "NC_DATA_BACKUP='1'" <<<"$H" && grep -q 'nextcloud-daten.tar.gz' <<<"$H"; t $(( $? == 0 )) "Backup-Hook: Datenordner nur mit NC_DATA_BACKUP='1'"

# ---- erste Einrichtung (Zertifikat vorhanden, Webseite auf dem Server)
mkdir -p "$NC_LE_LIVE/cloud.example.org"; echo x > "$NC_LE_LIVE/cloud.example.org/fullchain.pem"; echo x > "$NC_LE_LIVE/cloud.example.org/privkey.pem"
NC_OIDC_APP_SHA256=$(sha256sum "$FAKE_TGZ" | cut -d' ' -f1)

# ---- B1/B2: vorher Vorhandenes wird nie übernommen oder gelöscht
Yoff=$(NC_OFFLINE=1 NC_READY=0 nc_compose_yml); appoff=$(awk '/^  app:/{f=1} /^  redis:/{f=0} f' <<<"$Yoff")
grep -qx '    network_mode: none' <<<"$appoff" && ! grep -q 'networks:\|ports:\|REDIS_HOST\|extra_hosts\|depends_on' <<<"$appoff"
t $(( $? == 0 )) "Erstinstallation: Container ohne jedes Netz (network_mode none), ohne Valkey/Port/extra_hosts"
mkdir -p "$NC_DATA/data"
# (a) jemand hat „installiert“, obwohl vorher nichts da war → nie übernehmen, nichts löschen
echo 1 > "$ST/installed"; echo 34.0.6 > "$ST/version"; : > "$OUT"; : > "$ARGV"; : > "$ST/sql.log"
( ARGS=(install); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "B1: eingerichtet ohne eigene Installation (vorher leer) → abgebrochen"
has "$OUT" '^DIE Nextcloud meldet sich als eingerichtet, obwohl vorher keine Installation da war' && ! grep -q 'DROP' "$ST/sql.log" && ! has "$ARGV" 'compose .* up -d' && ! ls "$ST"/stdin_occ.* >/dev/null 2>&1
t $(( $? == 0 )) "… nie übernommen, nichts gelöscht, kein Stapel mit Netz gestartet"
rm -f "$NC_CONF" "$ST/installed" "$ST/version"
# (b) Datenbank hat schon Tabellen (ohne config.php) → nichts installieren, nichts löschen
echo 7 > "$ST/db_tables"; : > "$OUT"; : > "$ARGV"; : > "$ST/sql.log"
( ARGS=(install); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "B2: Datenbank mit 7 Tabellen, keine config.php → abgebrochen"
has "$OUT" '^DIE Keine frühere Nextcloud-Installation erkennbar, aber die Datenbank „nextcloud“ hat schon 7 Tabelle' && ! grep -q 'DROP' "$ST/sql.log" && ! has "$ARGV" 'compose .* (up|run)'
t $(( $? == 0 )) "… nichts installiert, nichts gelöscht"
rm -f "$NC_CONF"; echo 0 > "$ST/db_tables"
# (c) Datenordner nicht leer → ebenso
echo alt > "$NC_DATA/data/fremd.txt"; : > "$OUT"; : > "$ARGV"
( ARGS=(install); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "B2: Datenordner nicht leer → abgebrochen"; [ -f "$NC_DATA/data/fremd.txt" ] && ! has "$ARGV" 'compose .* (up|run)'; t $(( $? == 0 )) "… Datei bleibt, nichts gestartet"
rm -f "$NC_CONF" "$NC_DATA/data/fremd.txt"
# (d) das Verwerfen selbst prüft nach: ohne nachweislich leeren Stand + eigene Installation wird nichts gelöscht
mkdir -p "$NC_DATA/html/x"; echo bleibt > "$NC_DATA/html/x/datei"; : > "$ST/sql.log"; : > "$OUT"
( NC_PRE_FRESH=0; NC_OWN_INSTALL=1; nc_load; nc_fresh_wipe ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Verwerfen ohne leeren Vorab-Stand → verweigert"
[ -f "$NC_DATA/html/x/datei" ] && ! grep -q 'DROP' "$ST/sql.log" && has "$OUT" '^DIE Verdächtige Installation NICHT verworfen'; t $(( $? == 0 )) "… nichts gelöscht (Dateien, Datenbank)"
( NC_PRE_FRESH=1; NC_PRE_TABLES=0; NC_PRE_CFG=0; NC_PRE_DATA=0; NC_OWN_INSTALL=0; nc_load; nc_fresh_wipe ) >/dev/null 2>&1; t $(( $? != 0 )) "Verwerfen ohne eigene Installation in diesem Lauf → verweigert"
[ -f "$NC_DATA/html/x/datei" ]; t $(( $? == 0 )) "… nichts gelöscht"
rm -rf "$NC_DATA/html/x" "$NC_CONF"

# ---- frische Installation mit unerwartetem Admin bzw. ohne MariaDB → verworfen, Port nie veröffentlicht
for case in "STUB_EXTRA_ADMIN=1" "STUB_EXTRA_USER=1" "STUB_DBTYPE=sqlite"; do
    : > "$OUT"; : > "$ST/sql.log"
    ( export "${case?}"; ARGS=(install); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
    t $(( rc != 0 )) "Erstinstallation mit $case → abgebrochen"
    has "$OUT" '^DIE Nach der Installation gibt es unerwartete Konten/Admins oder keine MariaDB – Installation verworfen' && [ "$(cat "$ST/port" 2>/dev/null || echo 0)" = 0 ] \
      && [ ! -e "$NC_DATA/html/config/config.php" ] && grep -q 'DROP DATABASE IF EXISTS `nextcloud`; CREATE DATABASE `nextcloud`' "$ST/sql.log" && grep -qx "NC_INSTALLED=''" "$NC_CONF" && ! has "$ARGV" 'ensure --url'
    t $(( $? == 0 )) "… Installation verworfen (Datenbank leer, Code/Daten weg), Port nie veröffentlicht, keine OIDC-App"
    rm -f "$NC_CONF" "$ST/installed" "$ST/version" "$ST"/stdin_occ.*; echo 0 > "$ST/running"
done

: > "$OUT"; : > "$LOG"; : > "$ARGV"
( ARGS=(install); cmd_nextcloud ) > "$T/screen1.txt" 2>&1; rc=$?
is "$(cat "$ST/install_net")" "offline" "Erstinstallation lief im Wegwerf-Container OHNE Netz"
awk '/-e NEXTCLOUD_UPDATE=1 app true/{c=NR} /run --rm --no-deps -T -u www-data -w \/var\/www\/html app php -r/{i=NR} /compose .* up -d/{if(!u)u=NR} END{exit !(c && i && u && c<i && i<u)}' "$ARGV"
t $(( $? == 0 )) "Reihenfolge: Code kopieren (ohne Netz) → installieren + prüfen (ohne Netz) → erst dann Stapel mit Netz"
is "$rc" "0" "install läuft durch $(grep "DIE\|^FAIL Selbst" "$OUT")"
is "$(cat "$ST/installed")/$(cat "$ST/version")" "1/34.0.6" "Nextcloud 34.0.6 über occ maintenance:install eingerichtet"
DBPW=$(sed -n "s/^NC_DB_PASS='\(.*\)'$/\1/p" "$NC_ENV"); ADPW=$(sed -n "s/^NC_ADMIN_PASS='\(.*\)'$/\1/p" "$NC_ENV")
[[ "$DBPW" =~ ^[A-Za-z0-9]{40}$ ]] && [[ "$ADPW" =~ ^[A-Za-z0-9]{32}$ ]] && [ "$(stat -c %a "$NC_ENV")" = 600 ]; t $(( $? == 0 )) "nextcloud.env 0600: zufälliges Datenbank- + Admin-Passwort"
grep -q 'CREATE DATABASE IF NOT EXISTS `nextcloud` CHARACTER SET utf8mb4' "$ST/sql.log" && grep -q "GRANT ALL PRIVILEGES ON \`nextcloud\`.\* TO 'nextcloud'@'localhost';" "$ST/sql.log"
t $(( $? == 0 )) "eigene Datenbank + eigener Benutzer (nur localhost, nur diese Datenbank)"
is "$(grep "^ALTER USER 'nextcloud'@'localhost'" "$ST/sql.log" | tail -1)" "ALTER USER 'nextcloud'@'localhost' IDENTIFIED BY '$DBPW';" "am Ende gilt das echte Datenbank-Passwort"
F=$(ls "$ST"/stdin_occ.* | head -1); python3 -I -c 'import sys
a=open(sys.argv[1]).read().split("\n")
assert a[0]=="maintenance:install" and "--database=mysql" in a and "--database-host=localhost:/run/mysqld/mysqld.sock" in a and "--admin-user=notfall-admin" in a and "--data-dir=/srv/ncdata" in a
assert "--database-pass=" + sys.argv[2] in a and "--admin-pass=" + sys.argv[3] in a' "$F" "$DBPW" "$ADPW"
t $(( $? == 0 )) "Installation: MariaDB über die Weiterleitung, Notfall-Admin, Datenordner außerhalb – Passwörter nur im JSON auf stdin"
! has "$ARGV" 'maintenance:install' && ! has "$ARGV" 'database-pass\|admin-pass'; t $(( $? == 0 )) "Installation: in argv (ps) steht nur der PHP-Starter, kein Befehl mit Passwort"
[ "$(cat "$ST/port")" = 1 ] && has "$OUT" '^OK Nextcloud eingerichtet .*geprüft: einziges Konto, einziger Admin' && awk '/maintenance:install|console.php/{i=NR} /compose .* up -d/{u=NR} END{exit 0}' "$ARGV"
t $(( $? == 0 )) "nach der Prüfung (einziges Konto, einziger Admin, MariaDB) wird der Port veröffentlicht"
has "$ST/useracts" '^tokens notfall-admin --last-used-before='; t $(( $? == 0 )) "nach der Installation: Sitzungen/App-Passwörter des Notfall-Admins gelöscht"
! grep -qF "$DBPW" "$ARGV" && ! grep -qF "$ADPW" "$ARGV"; t $(( $? == 0 )) "Passwörter nie in argv"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["dbpassword"]==sys.argv[2] and d["instanceid"]=="ocabc123" and d["secret"]=="geheimgeheim"' "$NCCFG_FILE" "$DBPW" && [ ! -e "$NC_DATA/rollback/config.php.vor-import" ]
t $(( $? == 0 )) "config.php: Datenbank-Passwort gesetzt, Grundwerte (instanceid, secret) da, keine Sicherungskopie übrig"
python3 -I -c 'import json,sys
s=json.load(open(sys.argv[1]))
assert s["trusted_domains"]=={"0": "cloud.example.org"} and s["overwriteprotocol"]=="https" and s["overwrite.cli.url"]=="https://cloud.example.org"
assert s["trusted_proxies"]=={"0": "172.30.120.1"} and s["auth.bruteforce.protection.enabled"] is True and s["loglevel"]==2
assert s["appstoreenabled"] is False and s["updatechecker"] is False and s["lookup_server"]=="" and s["connectivity_check_domains"]=={"0": "example.org"}
u=s["user_oidc"]; assert u["soft_auto_provision"] is False and u["auto_provision"] is True
assert s["default_phone_region"]=="DE" and s["skeletondirectory"]==""
assert s["dbdriveroptions"]=={"1002": "SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED"}' "$NCCFG_FILE"
t $(( $? == 0 )) "MariaDB: READ COMMITTED je Verbindung (dbdriveroptions) statt globaler Einstellung"
has "$ARGV" 'occ config:system:set trusted_domains 0 --value=cloud.example.org$' && ! has "$ARGV" 'config:import.*trusted'; t $(( $? == 0 )) "Einstellungen: trusted_domains, HTTPS, ein vertrauter Proxy, Brute-Force-Schutz, App-Store/Update-Prüfung/Lookup aus, keine Übernahme lokaler Konten"
for a in nextcloud_announcements updatenotification survey_client lookup_server_connector weather_status app_api user_ldap; do has "$ARGV" "occ app:disable $a$"; t $(( $? == 0 )) "App mit Verbindungen nach außen aus: $a"; done
has "$ARGV" "occ config:system:set serverid --type=integer --value=1"; t $(( $? == 0 )) "Server-ID gesetzt (ein Server)"
has "$ARGV" "occ background-job:list --output=json"; t $(( $? == 0 )) "Hintergrundjobs abgeschalteter Apps werden gesucht"
has "$ARGV" 'occ background:cron$'; t $(( $? == 0 )) "Hintergrundjobs auf Cron gestellt"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["has_internet_connection"] is False and d["user_oidc"]["enable_default_claims"] is False' "$NCCFG_FILE" \
  && has "$ARGV" 'occ config:app:set core shareapi_restrict_user_enumeration_full_match_email --value=no$'
t $(( $? == 0 )) "Standard: kein Push über US-Anbieter (has_internet_connection = false), keine Standard-Claims (E-Mail), keine Suche über volle E-Mail"
# H1: root fasst unter $NC_DATA/html und $NC_DATA/data nichts an – alles im Container als www-data
has "$ARGV" "exec -T -u www-data app sed -n .* /var/www/html/custom_apps/user_oidc/appinfo/info.xml" && has "$ARGV" "exec -T -u www-data app sh -c set -e; umask 022; c=/var/www/html/custom_apps" && [ -f "$NC_DATA/html/custom_apps/user_oidc/appinfo/info.xml" ]
t $(( $? == 0 )) "user_oidc: Version gelesen + eingespielt im Container als www-data"
! grep -E "chown .*$NC_DATA/(html|data)" "$LOG"; t $(( $? == 0 )) "kein chown von root unter html/ oder data/"
M=$HERE/../../server/module/61-nextcloud.sh
bad=$(grep -nE '^[^#]*\b(cp|mv|chown|chmod|ln|tar -x[a-z]*|install)\b[^#]*\$NC_DATA/(html|data)' "$M" | grep -vE 'install -d -m 07[57]0 -o 33 -g 33 "\$NC_DATA/(html|data)"$' || true)
[ -z "$bad" ]; t $(( $? == 0 )) "Modul: root schreibt/kopiert/verschiebt nie unter \$NC_DATA/html|data (nur Ordner anlegen im root-eigenen \$NC_DATA)${bad:+ – $bad}"
! grep -nE '^[^#]*(cfg|\$NC_DATA/html/config)[^#]*\.gn-vorher' "$M"; t $(( $? == 0 )) "Modul: keine Kopie von config.php durch root im Code-Ordner"
[ "$(stat -c %a "$NC_LOG")" = 600 ]; t $(( $? == 0 )) "Protokoll 0600"
[ -f "$NC_DATA/html/custom_apps/user_oidc/appinfo/info.xml" ] && has "$ARGV" 'occ app:enable user_oidc$' && has "$ARGV" "^curl .*--proto =https .*$NC_OIDC_APP_URL$"
t $(( $? == 0 )) "user_oidc aus dem festen Release-Archiv (SHA-256 geprüft) eingespielt + eingeschaltet"
has "$ARGV" "^php $WEB_DIR/tools/nextcloud-oidc\.php ensure --url=https://cloud\.example\.org --rotate$" && has "$ARGV" "^runuser -u ghostnode -- php "; t $(( $? == 0 )) "OIDC-App über tools/nextcloud-oidc.php als Benutzer der Webseite"
grep -qx "NC_OIDC_SECRET='$SECRET'" "$NC_ENV" && grep -qx "NC_OIDC_CLIENT_ID='$CID'" "$NC_ENV"; t $(( $? == 0 )) "nextcloud.env: client_id + Geheimnis"
python3 -I -c 'import sys
a=open(sys.argv[1]).read().split("\n")
assert a[0]=="ghostnode" and "--clientid="+sys.argv[2] in a and "--clientsecret="+sys.argv[3] in a and "--discoveryuri=https://example.org/.well-known/openid-configuration" in a
assert "--scope=openid profile" in a and not any(x.startswith("--mapping-email") for x in a)
for k in ("--unique-uid=0","--mapping-uid=sub","--mapping-display-name=preferred_username","--group-provisioning=0","--check-bearer=0","--bearer-provisioning=0"): assert k in a, k' "$ST/provider.args" "$CID" "$SECRET"
t $(( $? == 0 )) "Anbieter „ghostnode“: Kennung = OIDC-sub, Anzeige = GhostNode-Name, keine Gruppen, KEINE E-Mail; Geheimnis nur über stdin"
! grep -qF "$SECRET" "$NC_LOG"; t $(( $? == 0 )) "Ausgabe von user_oidc:provider nicht im Protokoll (könnte das Geheimnis zeigen)"
has "$ARGV" 'occ config:app:set --type=string --value=0 user_oidc allow_multiple_user_backends$'; t $(( $? == 0 )) "Standard: automatische Weiterleitung zu GhostNode (Notzugang ?direct=1)"
! grep -qF "$SECRET" "$ARGV" "$LOG" "$OUT" "$T/screen1.txt" "$NC_STATE" "$NC_CONF" "$NC_DIR/docker-compose.yml"; t $(( $? == 0 )) "OIDC-Geheimnis nie in argv, Bildschirm, Protokoll, Stand, nextcloud.conf oder Compose"
is "$(grep -cF "$ADPW" "$T/screen1.txt")" "1" "Passwort des Notfall-Admins genau einmal im Terminal"
[ "$(stat -c %a "$NC_ADMIN_FILE")" = 600 ] && grep -qx "Passwort: $ADPW" "$NC_ADMIN_FILE" && grep -q 'login?direct=1' "$NC_ADMIN_FILE"; t $(( $? == 0 )) "Notfall-Admin in nextcloud-admin.txt (0600, mit Notzugang)"
! grep -qF "$ADPW" "$OUT" "$NC_STATE" "$NC_CONF" "$NC_LOG"; t $(( $? == 0 )) "Admin-Passwort nicht im Protokoll/Stand"
F=$NC_NGINX_DIR/sites-available/ghostnode-nextcloud.conf; [ -L "$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud.conf" ] && grep -q 'proxy_pass http://127.0.0.1:18120;' "$F"; t $(( $? == 0 )) "nginx-vhost aktiv mit Weiterleitung (nach fertiger Einrichtung)"
[ -f "$NC_UNIT_DIR/ghostnode-nextcloud.service" ] && [ -f "$NC_UNIT_DIR/ghostnode-nextcloud-cron.timer" ] && has "$LOG" '^systemctl enable --now ghostnode-nextcloud-cron\.timer$' && has "$LOG" '^systemctl start ghostnode-nextcloud$'
t $(( $? == 0 )) "Dienst + Timer geschrieben und eingeschaltet"
HK=$CONF_DIR/backup.d/nextcloud.sh; [ "$(stat -c %a "$HK")" = 640 ] && bash -n "$HK"; t $(( $? == 0 )) "Backup-Hook angelegt (0640)"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["installed"] and d["url"]=="https://cloud.example.org" and d["version"]=="34.0.6" and d["sso"] is True and d["sso_auto"] is True and d["ready"] is True and d["data_backup"] is False and d["mail"]=="aus"' "$NC_STATE"
t $(( $? == 0 )) "Stand für die Zentrale (gültiges JSON, ohne Geheimnisse)"
[ "$(stat -c %a "$NC_DATA")" = 700 ] && [ "$(stat -c %a "$NC_DATA/data")" = 770 ]; t $(( $? == 0 )) "Datenordner: $NC_DATA 0700, data 0770 (www-data)"
has "$OUT" 'WARN Mailversand: keine Mailcow eingerichtet'; t $(( $? == 0 )) "ohne Mailcow: Mailversand übersprungen mit Hinweis"
grep -q 'cloud.access' "$T/screen1.txt" && grep -q 'cloud.example.org  A  203.0.113.7' "$T/screen1.txt"; t $(( $? == 0 )) "nächste Schritte: DNS-Eintrag + Recht cloud.access"
has "$OUT" '^OK https://cloud.example.org/status.php → eingerichtet'; t $(( $? == 0 )) "Prüfung über HTTPS (status.php)"

# ---- Webseiten-Backup-Hook läuft (mit Mocks): Wartung an → Dump → Wartung aus
W=$T/bk; mkdir -p "$W"
( set -euo pipefail; . "$HK" ) 2>"$T/hook.err"; rc=$?
is "$rc" "0" "Backup-Hook läuft unter set -euo pipefail $(head -c 200 "$T/hook.err")"
[ -s "$W/nextcloud-datenbank.sql.gz" ] && tar -tzf "$W/nextcloud-config.tar.gz" | grep '^config/config.php$' >/dev/null && tar -tzf "$W/nextcloud-einstellungen.tar.gz" | grep '^nextcloud.conf$' >/dev/null && [ ! -e "$W/nextcloud-daten.tar.gz" ] && [ "$(python3 -I "$NCCFG" config:system:get maintenance)" = false ]
t $(( $? == 0 )) "Backup: Datenbank + config, ohne Datenordner, Wartungsmodus danach wieder aus"

# ---- zweiter Lauf: idempotent
cp "$NC_ENV" "$T/env.1"; : > "$OUT"; : > "$LOG"; : > "$ARGV"
( ARGS=(update); cmd_nextcloud ) > "$T/screen2.txt" 2>&1; is "$?" "0" "zweiter Lauf (update, gleiche Version)"
! has "$ARGV" 'maintenance:install' && ! has "$ARGV" 'ensure .*--rotate' && cmp -s "$NC_ENV" "$T/env.1" && ! has "$LOG" '^BACKUP$'; t $(( $? == 0 )) "idempotent: keine neue Installation, kein neues Geheimnis, kein Backup ohne Versionswechsel"
! grep -qF "$ADPW" "$T/screen2.txt" && ! has "$ARGV" '^curl .*user_oidc'; t $(( $? == 0 )) "zweiter Lauf: Admin-Passwort nicht erneut gezeigt, user_oidc nicht erneut geladen"

# ---- Datenschutz: Aufbewahrung nur setzen, wenn nichts eingetragen ist
G1() { python3 -I "$NCCFG" config:system:get "$1"; }
is "$(G1 trashbin_retention_obligation)/$(G1 versions_retention_obligation)/$(G1 log_rotate_size)" "30, 60/auto, 180/10485760" "Papierkorb 30–60 T, Versionen 180 T, Protokoll 10 MB"
python3 -I "$NCCFG" config:system:set trashbin_retention_obligation --value=disabled
python3 -I "$NCCFG" config:system:delete log_rotate_size
: > "$ARGV"; ( ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1
is "$(G1 trashbin_retention_obligation)/$(G1 log_rotate_size)" "disabled/10485760" "eigener Wert bleibt, fehlender wird ergänzt"
! has "$ARGV" 'config:system:set versions_retention_obligation'; t $(( $? == 0 )) "vorhandene Werte werden nicht erneut gesetzt"
grep -qx "NC_AUFBEWAHRUNG='an'" "$NC_CONF"; t $(( $? == 0 )) "Neuinstallation: Löschfristen an (in nextcloud.conf)"
# Bestandsinstallation (kein Eintrag): update setzt NICHTS, check weist hin, erst der Befehl mit Bestätigung
retm() { mysql() { local q; q=$(cat); case "$q" in *files_trashbin*) printf '3\t1048576\n' ;; *files_versions*) printf '7\t2097152\n' ;; esac; echo "$q" >> "$T/ret.sql"; }; }
sed -i '/^NC_AUFBEWAHRUNG=/d' "$NC_CONF"
for k in trashbin_retention_obligation versions_retention_obligation log_rotate_size; do python3 -I "$NCCFG" config:system:delete "$k"; done
( ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1
! G1 trashbin_retention_obligation >/dev/null && ! G1 versions_retention_obligation >/dev/null && is "$(G1 log_rotate_size)" 10485760 "Bestand: Protokollgröße automatisch"; t $(( $? == 0 )) "Bestand: update setzt keine Löschfristen"
: > "$OUT"; ( nc_check ) >> "$OUT" 2>&1; has "$OUT" 'WARN .*ghostnode nextcloud aufbewahrung status'; t $(( $? == 0 )) "check: Hinweis mit Befehl"
( retm; ARGS=(aufbewahrung status); cmd_nextcloud ) > "$T/ret" 2>&1
has "$T/ret" '3 Einträge, 1[.,]0MB' && has "$T/ret" '7 Einträge, 2[.,]0MB' && ! G1 trashbin_retention_obligation >/dev/null; t $(( $? == 0 )) "status: nennt Anzahl und Größe, ändert nichts"
grep -q 'FROM oc_filecache' "$T/ret.sql"; t $(( $? == 0 )) "Zählung aus der Nextcloud-Datenbank"
( retm; ARGS=(aufbewahrung einrichten); cmd_nextcloud ) < /dev/null > "$T/ret" 2>&1; t $(( $? != 0 )) "einrichten ohne Terminal und ohne --ja → abgelehnt"
! G1 trashbin_retention_obligation >/dev/null && ! G1 versions_retention_obligation >/dev/null; t $(( $? == 0 )) "… nichts gesetzt"
( retm; ARGS=(aufbewahrung einrichten --ja); cmd_nextcloud ) >/dev/null 2>&1; is "$?" 0 "einrichten --ja"
is "$(G1 trashbin_retention_obligation)/$(G1 versions_retention_obligation)" "30, 60/auto, 180" "… setzt beide Fristen"
python3 -I "$NCCFG" config:system:set versions_retention_obligation --value=disabled
( ARGS=(aufbewahrung aus); cmd_nextcloud ) >/dev/null 2>&1
! G1 trashbin_retention_obligation >/dev/null && is "$(G1 versions_retention_obligation)" disabled "aus: eigener Wert bleibt"; t $(( $? == 0 )) "aus: unsere Frist entfernt"
( ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1; : > "$OUT"; ( nc_check ) >> "$OUT" 2>&1
! G1 trashbin_retention_obligation >/dev/null && ! has "$OUT" 'aufbewahrung status'; t $(( $? == 0 )) "aus bleibt: kein Setzen, kein Hinweis"
python3 -I "$NCCFG" config:system:delete versions_retention_obligation; ( ARGS=(aufbewahrung einrichten --ja); cmd_nextcloud ) >/dev/null 2>&1

# ---- Office (Collabora): gepinnt, Compose, nginx, an/aus/status, bereits installiertes richdocuments
# GhostPad läuft (noch) auf docs.<domain> → Office nimmt office.<domain>
printf "DOCS_HOST='docs.example.org'\nDOCS_SANDBOX='docs-sandbox.example.org'\n" > "$CONF_DIR/docs.conf"; chmod 600 "$CONF_DIR/docs.conf"
! grep -E '^NC_OFFICE_(IMAGE|APP_VERSION|APP_URL|APP_SHA256)=.*(TODO|latest)' "$RSRC" && grep -q '^NC_OFFICE_IMAGE=docker\.io/collabora/code:26\.04\.6\.2\.1@sha256:[0-9a-f]\{64\}$' "$RSRC" \
  && grep -q '^NC_OFFICE_APP_VERSION=11\.1\.4$' "$RSRC" && grep -q '^NC_OFFICE_APP_SHA256=[0-9a-f]\{64\}$' "$RSRC"
t $(( $? == 0 )) "Office gepinnt: collabora/code 26.04.6.2.1 mit Digest, richdocuments 11.1.4 + SHA-256, kein TODO/latest"
( NC_OFFICE_IMAGE=docker.io/collabora/code:latest; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Office-Abbild ohne Digest → abgelehnt"
( NC_OFFICE_IMAGE=docker.io/library/nextcloud:34.0.6-apache@sha256:$(printf 'a%.0s' {1..64}); nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "fremdes Office-Abbild → abgelehnt"
( NC_OFFICE_APP_SHA256=TODO; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "richdocuments ohne SHA-256 → abgelehnt"
( NC_OFFICE_APP_URL=https://example.org/richdocuments.tgz; nc_pins_ok 2>/dev/null ); t $(( $? != 0 )) "richdocuments von fremder Adresse → abgelehnt"
ncv() { ( nc_load; printf '%s' "${!1}" ); }   # Werte aus nextcloud.conf lesen, ohne die Umgebung des Tests zu verändern
Y=$(NC_READY=1 NC_OFFICE=0 nc_compose_yml); ! grep -qE 'office|18121|collabora' <<<"$Y"; t $(( $? == 0 )) "Compose ohne Office: kein Office-Container, kein Port, kein Netz"
Y=$(NC_READY=1 NC_OFFICE=1 nc_compose_yml)
python3 -I -c 'import sys,re
y=sys.stdin.read(); o=y.split("  office:")[1].split("\nnetworks:")[0]
assert "image: docker.io/collabora/code:26.04.6.2.1@sha256:" in o
assert "- \x27127.0.0.1:18121:9980\x27" in o and "0.0.0.0" not in o
assert o.count("aliasgroup")==1 and "aliasgroup1: \x27https://cloud.example.org:443\x27" in o
assert "--o:ssl.enable=false" in o and "--o:ssl.termination=true" in o and "--o:admin_console.enable=false" in o
assert "dictionaries: \x27de_DE en_US\x27" in o and "mem_limit: 3g" in o and "memswap_limit: 3g" in o and "restart: always" in o and "healthcheck:" in o
assert "cap_drop: [ALL]" in o and "cap_add: [CHOWN, FOWNER, SYS_CHROOT, MKNOD]" in o and "privileged" not in o and "SYS_ADMIN" not in o and "no-new-privileges" not in o
assert "test: [\x27CMD\x27, \x27/usr/bin/coolwsd\x27, \x27--probe\x27, \x27--use-env-vars\x27]" in o and "bash" not in o and "--o:allow_update_popup=false" in o
assert "--o:fetch_update_check=0" in o and "--o:admin_console.enable=false" in o
assert "networks: [office_net]" in o and "- subnet: 172.30.121.0/24" in y and "- \"cloud.example.org:host-gateway\"" in o
assert not re.search(r"(?i)password|secret|username", y)' <<<"$Y"
t $(( $? == 0 )) "Compose mit Office: festes Abbild, nur 127.0.0.1:18121, aliasgroup1 nur cloud.example.org, TLS im nginx, Admin-Konsole aus, RAM-Grenze, kein Passwort"
! ( NC_OFFLINE=1 NC_OFFICE=1 nc_compose_yml ) | grep -q office; t $(( $? == 0 )) "Erstinstallation ohne Netz: nie ein Office-Container"
NG=$(nc_office_nginx_conf 1); NG0=$(nc_office_nginx_conf 0)
grep -qF "server_name office.example.org;" <<<"$NG" && grep -qF 'Strict-Transport-Security' <<<"$NG" && grep -qF 'location ^~ /browser/dist/admin { return 404; }' <<<"$NG" \
  && grep -qF 'location ^~ /cool/adminws { return 404; }' <<<"$NG" && grep -qF 'location ^~ /cool/getMetrics { return 404; }' <<<"$NG" && grep -qF 'allow 172.30.120.0/24; allow 127.0.0.1; deny all;' <<<"$NG" && grep -qF 'location / { return 404; }' <<<"$NG" \
  && grep -qF 'proxy_set_header Upgrade $http_upgrade;' <<<"$NG" && grep -qF 'proxy_pass http://127.0.0.1:18121;' <<<"$NG" && ! grep -qiE 'X-Frame-Options|Content-Security' <<<"$NG"
t $(( $? == 0 )) "nginx Office: Admin-Konsole/Zahlen gesperrt, nur Office-Pfade, WebSocket, HSTS, alles andere 404, keine doppelten Frame-Kopfzeilen"
! grep -q '443' <<<"$NG0" && grep -qF 'return 503' <<<"$NG0"; t $(( $? == 0 )) "nginx Office ohne Zertifikat: nur Port 80 (503 + ACME)"
# an: ohne DNS/Zertifikat – Container, App, Einstellungen laufen, nginx nur Port 80, Hinweis auf den DNS-Eintrag
DBPW=$(sed -n "s/^NC_DB_PASS='\(.*\)'$/\1/p" "$NC_ENV")
mk_rd() { rm -rf "$T/rdtgz"; mkdir -p "$T/rdtgz/richdocuments/appinfo"; printf '<info>\n\t<id>richdocuments</id>\n\t<version>%s</version>\n</info>\n' "$1" > "$T/rdtgz/richdocuments/appinfo/info.xml"; tar -czf "$T/rd.tgz" -C "$T/rdtgz" richdocuments; }
mk_rd "$NC_OFFICE_APP_VERSION"; FAKE_RD_TGZ=$T/rd-fest.tgz; cp "$T/rd.tgz" "$FAKE_RD_TGZ"; NC_OFFICE_APP_SHA256=$(sha256sum "$FAKE_RD_TGZ" | cut -d' ' -f1)
ACT0=$ACTIVE; DNS0=$DNSOK; ACTIVE=1; DNSOK=0; : > "$OUT"; : > "$LOG"; : > "$ARGV"
ofs_get() { sed -n "s/^$1=//p" "$NC_OFFICE_STATE" 2>/dev/null | head -1; }
ofs_set() { sed -i "s/^$1=.*/$1=$2/" "$NC_OFFICE_STATE"; }
tick() { ( set -Eeu; nc_office_watch ) >> "$OUT" 2>&1; }   # ein Lauf des Wächters (unter set -e wie im echten Script)
# an ohne DNS/Zertifikat: Container, App laufen, aber Nextcloud wird NICHT umgestellt, Fehler gemeldet
( set -Eeu; ARGS=(office an); cmd_nextcloud ) > "$T/screen_o1.txt" 2>&1; rc=$?; t $(( rc != 0 )) "office an (ohne DNS/Zertifikat): meldet einen Fehler (rc=$rc), Nextcloud nicht umgestellt"
is "$(ncv NC_OFFICE)" "1" "office an: in nextcloud.conf gemerkt (bleibt bei install/update an)"
has "$ST/image" 'nextcloud'; grep -q '^  office:' "$NC_DIR/docker-compose.yml"; t $(( $? == 0 )) "office an: Compose enthält den Office-Container"
has "$ARGV" 'compose .* up -d --remove-orphans' && has "$ARGV" '^curl .*richdocuments-v11\.1\.4\.tar\.gz$' && [ -f "$NC_DATA/html/custom_apps/richdocuments/appinfo/info.xml" ] && has "$ARGV" 'occ app:enable richdocuments$'
t $(( $? == 0 )) "richdocuments 11.1.4 aus dem festen Release-Archiv (SHA-256 geprüft) eingespielt + eingeschaltet"
! has "$ARGV" 'config:app:set richdocuments wopi_url' && [ -z "$(ofs_get mode)" ]; t $(( $? == 0 )) "ohne Zertifikat: wopi_url NICHT geändert, kein Modus gemerkt"
has "$OUT" '^WARN DNS FEHLT: office\.example\.org' && has "$OUT" '^WARN Office: noch ohne Zertifikat für office\.example\.org'; t $(( $? == 0 )) "ohne DNS: Warnung mit dem nötigen A-Eintrag"
OF=$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud-office.conf; [ -L "$OF" ] && ! grep -q 'listen 443' "$OF" && has "$LOG" '^nginx -t'; t $(( $? == 0 )) "nginx-Block office.<domain> (nur Port 80) geschrieben und mit nginx -t geprüft"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["office"] is True and d["office_host"]=="office.example.org" and d["office_mode"]=="" and d["office_auto"] is True' "$NC_STATE"; t $(( $? == 0 )) "Stand für die Zentrale: office an, Modus noch leer, Automatik an (Standard)"
DBPW=$(sed -n "s/^NC_DB_PASS='\(.*\)'$/\1/p" "$NC_ENV")
! grep -qF "$DBPW" "$OF" "$NC_DIR/docker-compose.yml" "$NC_STATE" "$OUT" "$T/screen_o1.txt"; t $(( $? == 0 )) "Office: kein Geheimnis in Compose, nginx, Stand oder Ausgabe"
# mit Zertifikat, aber Container ungesund: nichts ändern, Fehler melden
mkdir -p "$NC_LE_LIVE/office.example.org"; echo x > "$NC_LE_LIVE/office.example.org/fullchain.pem"; echo x > "$NC_LE_LIVE/office.example.org/privkey.pem"
: > "$OUT"; : > "$ARGV"; export STUB_OFFICE_CODE=503
( set -Eeu; ARGS=(office an); cmd_nextcloud ) > "$T/screen_o1b.txt" 2>&1; rc=$?; t $(( rc != 0 )) "office an bei ungesundem Container: Fehler (rc=$rc)"
! has "$ARGV" 'config:app:set richdocuments wopi_url' && ! has "$ARGV" 'activate-config' && [ -z "$(ofs_get mode)" ] && has "$OUT" '^WARN Office: Collabora antwortet nicht gesund'; t $(( $? == 0 )) "… Nextcloud unverändert (kein wopi_url, kein Modus), Grund genannt"
export STUB_OFFICE_CODE=200
# an, gesund: Umstellen auf den eigenen Server
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( set -Eeu; ARGS=(office an); cmd_nextcloud ) > "$T/screen_o2.txt" 2>&1; is "$?" "0" "office an (gesund, mit Zertifikat)"
has "$ARGV" 'occ config:app:set richdocuments wopi_url --value=https://office\.example\.org$' && has "$ARGV" 'occ config:app:set richdocuments public_wopi_url --value=https://office\.example\.org$' \
  && has "$ARGV" 'occ config:app:set richdocuments wopi_allowlist --value=172\.30\.121\.0/24$' && has "$ARGV" 'occ config:app:set richdocuments disable_certificate_verification --value=no$' && has "$ARGV" 'occ richdocuments:activate-config$'
t $(( $? == 0 )) "richdocuments: wopi_url/public_wopi_url = https://office.example.org, wopi_allowlist nur Office-Netz (G1), Zertifikatsprüfung an, Verbindung geprüft"
! has "$ARGV" 'allow_local_remote_servers' && ! has "$ARGV" 'disable_certificate_verification --value=yes'; t $(( $? == 0 )) "kein allow_local_remote_servers, Zertifikatsprüfung nie aus"
is "$(ofs_get mode)" eigen "Zustand: Modus eigen"; is "$(ofs_get by)" manual "Zustand: von Hand"; is "$(ofs_get auto)" 1 "Zustand: Automatik an (Standard)"
grep -q 'listen 443' "$OF" && grep -q 'ssl_certificate .*office.example.org/fullchain.pem' "$OF"; t $(( $? == 0 )) "nginx-Block mit HTTPS (Zertifikat office.example.org)"
has "$OUT" '^OK Selbsttest: Nextcloud erreicht https://office\.example\.org/hosting/discovery' && ! has "$OUT" '^FAIL'; t $(( $? == 0 )) "Selbsttest: Collabora-Container läuft, Nextcloud erreicht Office über HTTPS (Zertifikat geprüft)"
has "$NC_LOG" '\[office\] Wechsel: eigen \(manual, manuell\)'; t $(( $? == 0 )) "Wechsel im Protokoll"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["office_mode"]=="eigen" and d["office_by"]=="manual" and d["office_warn"] is False and d["office_switched"]>0' "$NC_STATE"; t $(( $? == 0 )) "Stand für die Zentrale: Modus eigen, keine Warnung"
# update: nachziehen, nichts neu laden
: > "$OUT"; : > "$ARGV"
( ARGS=(update); cmd_nextcloud ) > "$T/screen_o2b.txt" 2>&1; is "$?" "0" "update bei eingeschaltetem Office (Modus eigen)"
has "$ARGV" 'occ richdocuments:activate-config$' && has "$ARGV" 'occ config:app:set richdocuments wopi_url' && ! has "$ARGV" '^curl .*richdocuments' && ! has "$ARGV" 'maintenance:install'
t $(( $? == 0 )) "update: Office wird nachgezogen (Einstellungen, Verbindungsprüfung), App nicht erneut geladen, nichts neu installiert"
( STUB_OFFICE_REACH=0; export STUB_OFFICE_REACH; nc_load; nc_office_selfcheck ) > "$T/o3.txt" 2>&1; t $(( $? != 0 )) "Selbsttest: Office für Nextcloud nicht erreichbar → Fehler mit Hinweis"
has "$OUT" 'FAIL Selbsttest: Nextcloud erreicht https://office\.example\.org nicht' || grep -q 'FAIL Selbsttest: Nextcloud erreicht https://office.example.org nicht' "$OUT" "$T/o3.txt"; t $(( $? == 0 )) "… Grund genannt (DNS/Firewall)"
( ARGS=(office status); cmd_nextcloud ) > "$T/o4.txt" 2>&1; grep -q 'an – https://office.example.org' "$T/o4.txt" && grep -q 'Nextcloud nutzt: eigener Collabora-Server (Collabora 26.04.6.2.1)' "$T/o4.txt" && grep -q 'richdocuments 11.1.4' "$T/o4.txt" \
  && grep -q 'Automatik: *an' "$T/o4.txt" && grep -q 'Letzter Wechsel: .* → eigen (von Hand' "$T/o4.txt" && grep -q 'Ersatz: *nicht installiert' "$T/o4.txt" && ! grep -q 'sha256:' "$T/o4.txt"
t $(( $? == 0 )) "office status: eigener Server aktiv, Container, Automatik, letzter Wechsel, Ersatz fehlt – ohne Digest-Rauschen"
( nc_status ) > "$T/o5.txt" 2>&1; grep -q 'Office: .*an – https://office.example.org' "$T/o5.txt"; t $(( $? == 0 )) "nextcloud status zeigt Office"
: > "$OUT"; ( DNSOK=0; nc_check ) >> "$OUT" 2>&1; has "$OUT" 'WARN DNS FEHLT: office\.example\.org'; t $(( $? == 0 )) "check: warnt bei fehlendem DNS für office.<domain>"
# ---- Ersatz (eingebaute CODE, App richdocumentscode)
: > "$OUT"; : > "$ARGV"
( set -Eeu; ARGS=(office ersatz); cmd_nextcloud ) > "$T/o6.txt" 2>&1; rc=$?; t $(( rc != 0 )) "office ersatz ohne installierte richdocumentscode → Fehler (rc=$rc)"
! has "$ARGV" 'config:app:set richdocuments wopi_url' && [ "$(ofs_get mode)" = eigen ] && has "$OUT" 'richdocumentscode' && has "$OUT" 'appstore an'; t $(( $? == 0 )) "… nichts umgestellt, Hinweis auf das App-Store-Fenster"
CODEI=$NC_DATA/html/custom_apps/richdocumentscode/appinfo/info.xml; mkdir -p "$(dirname "$CODEI")"; printf '<info>\n\t<id>richdocumentscode</id>\n\t<version>26.04.6.2</version>\n</info>\n' > "$CODEI"
: > "$OUT"; : > "$ARGV"
( set -Eeu; ARGS=(office ersatz); cmd_nextcloud ) > "$T/o7.txt" 2>&1; is "$?" 0 "office ersatz (richdocumentscode vorhanden)"
has "$ARGV" 'occ app:enable richdocumentscode$' && has "$ARGV" 'occ config:app:set richdocuments wopi_url --value=https://cloud\.example\.org/custom_apps/richdocumentscode/proxy\.php\?req=$' \
  && has "$ARGV" 'occ config:app:delete richdocuments public_wopi_url$' && has "$ARGV" 'occ config:app:set richdocuments wopi_allowlist --value=172\.30\.120\.0/24,127\.0\.0\.1,::1,203\.0\.113\.7$' && has "$ARGV" 'occ config:app:set richdocuments disable_certificate_verification --value=no$' && has "$ARGV" 'occ richdocuments:activate-config$'
t $(( $? == 0 )) "Ersatz: wopi_url = <cloud>/custom_apps/richdocumentscode/proxy.php?req= (wie „eingebaute CODE verwenden“), public_wopi_url weg, Erlaubnisliste nie leer (M1), Zertifikatsprüfung an"
: > "$ARGV"; ( set -Eeu; ARGS=(office an); cmd_nextcloud ) > "$T/o7b.txt" 2>&1
has "$ARGV" 'occ app:disable richdocumentscode$'; t $(( $? == 0 )) "M2: zurück auf eigen schaltet die eingebaute CODE aus ($(tail -c 300 "$T/o7b.txt"))"
: > "$OUT"; : > "$ARGV"; ( set -Eeu; ARGS=(office ersatz); cmd_nextcloud ) > "$T/o7.txt" 2>&1; is "$?" 0 "office ersatz (wieder, für die folgenden Prüfungen)"
is "$(ofs_get mode)" ersatz "Zustand: Modus ersatz"; is "$(ofs_get by)" manual "Zustand: von Hand umgeschaltet"
grep -q '^  office:' "$NC_DIR/docker-compose.yml" && [ -f "$CODEI" ] && [ -f "$OF" ] && ! has "$ARGV" 'app:disable richdocumentscode'; t $(( $? == 0 )) "Ersatz: Container, nginx-Block und App richdocumentscode bleiben"
# von Hand auf Ersatz: Automatik schaltet NICHT zurück
: > "$OUT"; ofs_set switched 1; tick; tick; tick
is "$(ofs_get mode)" ersatz "von Hand auf Ersatz: auch nach 3 gesunden Läufen kein automatischer Rückweg"
( ARGS=(office status); cmd_nextcloud ) > "$T/o8.txt" 2>&1; grep -q 'Nextcloud nutzt: Ersatz – eingebaute CODE (richdocumentscode 26.04.6.2)' "$T/o8.txt" && grep -q 'Ersatz: *bereit – richdocumentscode 26.04.6.2' "$T/o8.txt"; t $(( $? == 0 )) "office status: Ersatz aktiv"
: > "$OUT"; ( nc_check ) >> "$OUT" 2>&1; has "$OUT" 'WARN Office läuft auf dem ERSATZ .*von Hand umgeschaltet'; t $(( $? == 0 )) "check: warnt, dass Office auf dem Ersatz läuft"
# zurück: office an
: > "$ARGV"; ( set -Eeu; ARGS=(office an); cmd_nextcloud ) > "$T/o9.txt" 2>&1; is "$?" 0 "office an aus dem Ersatz"
is "$(ofs_get mode)" eigen "… zurück auf den eigenen Server"; has "$ARGV" 'occ config:app:set richdocuments wopi_url --value=https://office\.example\.org$'; t $(( $? == 0 )) "… wopi_url wieder office.example.org"
# ---- Automatischer Wechsel
tickstate() { echo "mode=$(ofs_get mode) fails=$(ofs_get fails) oks=$(ofs_get oks) by=$(ofs_get by)"; }
: > "$OUT"; : > "$ARGV"; ofs_set switched $(( $(date +%s) - 4000 )); export STUB_OFFICE_CODE=503
tick; is "$(tickstate)" "mode=eigen fails=1 oks=0 by=manual" "Wächter: 1× ungesund → noch kein Wechsel"
! has "$ARGV" 'config:app:set richdocuments wopi_url'; t $(( $? == 0 )) "… nichts umgestellt"
tick; is "$(tickstate)" "mode=ersatz fails=0 oks=0 by=auto" "Wächter: 2× hintereinander ungesund → Ersatz (automatisch), Zähler zurück"
has "$ARGV" 'config:app:set richdocuments wopi_url --value=https://cloud\.example\.org/custom_apps/richdocumentscode/proxy\.php\?req=$'; t $(( $? == 0 )) "… wopi_url = Ersatz"
has "$OUT" '^WARN Office: Collabora 2× hintereinander ungesund – Nextcloud nutzt jetzt den ERSATZ' && has "$NC_LOG" '\[office\] Wechsel: ersatz \(auto, ungesund\)'; t $(( $? == 0 )) "… Warnung + Protokoll"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["office_mode"]=="ersatz" and d["office_by"]=="auto" and d["office_warn"] is True and d["office_reason"]=="ungesund"' "$NC_STATE"; t $(( $? == 0 )) "Zustandsdatei für die Zentrale: Ersatz, automatisch, Warnung"
: > "$OUT"; ( nc_check ) >> "$OUT" 2>&1; has "$OUT" 'WARN Office läuft auf dem ERSATZ .*automatisch umgeschaltet'; t $(( $? == 0 )) "check: Warnung (automatisch umgeschaltet)"
( ARGS=(office status); cmd_nextcloud ) > "$T/o10.txt" 2>&1; grep -q 'Letzter Wechsel: .* → ersatz (automatisch, ungesund)' "$T/o10.txt" && grep -q 'auf dem ERSATZ' "$T/o10.txt"; t $(( $? == 0 )) "office status: letzter Wechsel automatisch + Warnzeile"
# zurück: erst wenn 2× gesund UND Mindestabstand
export STUB_OFFICE_CODE=200; : > "$OUT"; : > "$ARGV"
tick; is "$(tickstate)" "mode=ersatz fails=0 oks=1 by=auto" "Wächter: 1× gesund auf dem Ersatz → noch dort"
tick; is "$(tickstate)" "mode=ersatz fails=0 oks=2 by=auto" "Wächter: 2× gesund, aber Wechsel gerade erst → Flatterschutz hält (Mindestabstand 30 min)"
has "$NC_LOG" 'Rückwechsel aufgeschoben \(Flatterschutz'; t $(( $? == 0 )) "… im Protokoll vermerkt"
! has "$ARGV" 'config:app:set richdocuments wopi_url --value=https://office'; t $(( $? == 0 )) "… keine Umstellung"
ofs_set switched $(( $(date +%s) - 4000 )); : > "$OUT"; tick
is "$(tickstate)" "mode=eigen fails=0 oks=0 by=auto" "Wächter: nach dem Mindestabstand → zurück auf den eigenen Server"
has "$ARGV" 'config:app:set richdocuments wopi_url --value=https://office\.example\.org$' && has "$OUT" '^OK Office: Collabora 2× hintereinander gesund – Nextcloud nutzt wieder den eigenen Server'; t $(( $? == 0 )) "… wopi_url wieder office.example.org, gemeldet"
# Flatterschutz auch in die andere Richtung: gerade zurückgeschaltet → kein sofortiger Wechsel trotz 2× ungesund
: > "$OUT"; : > "$ARGV"; export STUB_OFFICE_CODE=503; tick; tick
is "$(tickstate)" "mode=eigen fails=2 oks=0 by=auto" "Flatterschutz: 2× ungesund kurz nach dem Rückwechsel → bleibt (Zähler laufen weiter)"
has "$NC_LOG" 'Wechsel auf den Ersatz aufgeschoben \(Flatterschutz'; t $(( $? == 0 )) "… im Protokoll vermerkt"
ofs_set switched $(( $(date +%s) - 4000 )); tick; is "$(ofs_get mode)" ersatz "nach Ablauf des Mindestabstands: Wechsel auf den Ersatz"
# Automatik aus: der Ersatz bleibt, der Wächter wechselt nicht
( set -Eeu; ARGS=(office auto aus); cmd_nextcloud ) > "$T/o11.txt" 2>&1; is "$?" 0 "office auto aus"
is "$(ofs_get auto)" 0 "Zustand: Automatik aus"; is "$(ofs_get by)" manual "… Ersatz bleibt dort (von Hand)"
export STUB_OFFICE_CODE=200; ofs_set switched 1; tick; tick; tick; is "$(tickstate)" "mode=ersatz fails=0 oks=0 by=manual" "Automatik aus: Wächter zählt und wechselt nicht"
( ARGS=(office status); cmd_nextcloud ) > "$T/o12.txt" 2>&1; grep -q 'Automatik: *aus' "$T/o12.txt"; t $(( $? == 0 )) "office status: Automatik aus"
( set -Eeu; ARGS=(office auto an); cmd_nextcloud ) > "$T/o13.txt" 2>&1; is "$(ofs_get auto)" 1 "office auto an"
( ARGS=(office auto vielleicht); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "office auto mit falschem Wort → Hinweis"
( set -Eeu; ARGS=(office an); cmd_nextcloud ) >/dev/null 2>&1; is "$(ofs_get mode)" eigen "office an: wieder auf dem eigenen Server (Ausgangslage für die nächsten Tests)"
# Kein Ersatz installiert: Warnung statt Wechsel
mv "$CODEI" "$CODEI.weg"; : > "$OUT"; : > "$ARGV"; export STUB_OFFICE_CODE=503; ofs_set switched $(( $(date +%s) - 4000 )); tick; tick; tick
is "$(ofs_get mode)" eigen "kein Ersatz installiert: Modus bleibt eigen"; has "$OUT" '^WARN Office: Collabora 2× ungesund, aber kein Ersatz installiert'; t $(( $? == 0 )) "… Warnung mit Hinweis auf das App-Store-Fenster"
mv "$CODEI.weg" "$CODEI"; export STUB_OFFICE_CODE=200; tick; tick
# Wächter über den 10-Minuten-Abgleich (nextcloud sync auto)
: > "$OUT"; ofs_set checked 0; ( ARGS=(sync auto); cmd_nextcloud ) >> "$OUT" 2>&1; [ "$(ofs_get checked)" -gt 0 ]; t $(( $? == 0 )) "sync auto ruft den Office-Wächter"
# Office aus: Wächter tut nichts
cp "$NC_OFFICE_STATE" "$T/ofs.vorher"; sed "s/^NC_OFFICE=.*/NC_OFFICE='0'/" "$NC_CONF" > "$T/nc0.conf"; chmod 600 "$T/nc0.conf"; ( NC_CONF=$T/nc0.conf; nc_office_watch ); cmp -s "$NC_OFFICE_STATE" "$T/ofs.vorher"; t $(( $? == 0 )) "Office aus → Wächter ändert nichts"
# Zustandsdatei wird streng gelesen
cp "$NC_OFFICE_STATE" "$T/ofs.gut"; printf 'mode=quatsch\nauto=7\nfails=-3\nreason=$(rm -rf /)\n' > "$NC_OFFICE_STATE"; ( nc_office_st_load; echo "[$OFS_MODE][$OFS_AUTO][$OFS_FAILS][$OFS_REASON]" ) > "$T/ofs.txt"; is "$(cat "$T/ofs.txt")" "[][1][0][]" "Zustandsdatei: ungültige Werte werden verworfen"
cp "$T/ofs.gut" "$NC_OFFICE_STATE"; ofs_set mode eigen; ofs_set by manual
# richdocuments schon da (z. B. über den App-Store)
RDI=$NC_DATA/html/custom_apps/richdocuments/appinfo/info.xml
for case in "11.2.0:neuer" "11.1.4:gleich" "11.0.1:aelter"; do
    v=${case%%:*}; k=${case##*:}; mkdir -p "$(dirname "$RDI")"; printf '<info>\n\t<id>richdocuments</id>\n\t<version>%s</version>\n</info>\n' "$v" > "$RDI"
    : > "$OUT"; : > "$ARGV"
    ( ARGS=(office an); cmd_nextcloud ) > "$T/screen_o6.txt" 2>&1; rc=$?; NC_OFFICE_APP=$(ncv NC_OFFICE_APP)
    case "$k" in
        neuer) is "$rc" 0 "richdocuments $v schon installiert (neuer): office an bricht nicht ab"
               ! has "$ARGV" '^curl .*richdocuments' && has "$OUT" "OK richdocuments $v schon installiert \(neuer als die feste Version" && is "$NC_OFFICE_APP" "$v" "Version in nextcloud.conf" && has "$ARGV" 'occ app:enable richdocuments$' && has "$ARGV" 'config:app:set richdocuments wopi_url'
               t $(( $? == 0 )) "… $v wird weiterverwendet (nicht überschrieben), nur eingeschaltet + konfiguriert" ;;
        gleich) is "$rc" 0 "richdocuments $v schon installiert (gleich): office an läuft"
               ! has "$ARGV" '^curl .*richdocuments' && has "$ARGV" 'config:app:set richdocuments wopi_url'; t $(( $? == 0 )) "… gleiche Version: nicht erneut geladen, nur konfiguriert" ;;
        aelter) is "$rc" 0 "richdocuments $v schon installiert (älter): office an läuft"
               has "$ARGV" '^curl .*richdocuments-v11\.1\.4' && has "$ARGV" 'occ upgrade$' && grep -q '<version>11.1.4<' "$RDI" && is "$NC_OFFICE_APP" 11.1.4 "Version in nextcloud.conf"
               t $(( $? == 0 )) "… ältere Version: auf die feste 11.1.4 aktualisiert (SHA-256 geprüft) + occ upgrade" ;;
    esac
done
# certs: office.<domain> nur, wenn Office an ist
: > "$LOG"; rm -rf "$NC_LE_LIVE/office.example.org"; ( certbot() { echo "certbot $*" >> "$LOG"; return 0; }; DNSOK=1; nc_office_certs ) >/dev/null 2>&1
has "$LOG" 'certbot .*--cert-name office\.example\.org -d office\.example\.org'; t $(( $? == 0 )) "certs: Zertifikat für office.<domain>, wenn Office an ist"
echo x > /dev/null; mkdir -p "$NC_LE_LIVE/office.example.org"; echo x > "$NC_LE_LIVE/office.example.org/fullchain.pem"; echo x > "$NC_LE_LIVE/office.example.org/privkey.pem"
grep -q 'nc_office_certs' <(sed -n '/^    certs)/,/^    bungie)/p' "$HERE/../../server/ghostnode-root.sh"); t $(( $? == 0 )) "ghostnode certs ruft nc_office_certs"
( NC_OFFICE=0; nc_load; sed -i "s/^NC_OFFICE=.*/NC_OFFICE='0'/" "$NC_CONF" 2>/dev/null; : > "$LOG"; certbot() { echo "certbot $*" >> "$LOG"; return 0; }; DNSOK=1; nc_office_certs ) >/dev/null 2>&1; ! has "$LOG" 'certbot'; t $(( $? == 0 )) "certs: Office aus → kein Zertifikat für office.<domain>"
sed -i "s/^NC_OFFICE=.*/NC_OFFICE='1'/" "$NC_CONF"
# aus (Ersatz vorhanden): Container + nginx-Block weg, Nextcloud bleibt auf dem Ersatz
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( set -Eeu; ARGS=(office aus); cmd_nextcloud ) > "$T/screen_o7.txt" 2>&1; is "$?" "0" "office aus (Ersatz vorhanden)"
is "$(ncv NC_OFFICE)" "0" "office aus: gemerkt (install/update ziehen Office nicht mehr nach)"
[ ! -e "$OF" ] && [ ! -e "$NC_NGINX_DIR/sites-available/ghostnode-nextcloud-office.conf" ] && ! grep -q '^  office:' "$NC_DIR/docker-compose.yml" && ! grep -q '18121' "$NC_DIR/docker-compose.yml"
t $(( $? == 0 )) "office aus: nginx-Block und Office-Container aus der Compose-Datei weg"
has "$ARGV" 'config:app:set richdocuments wopi_url --value=https://cloud\.example\.org/custom_apps/richdocumentscode/proxy\.php\?req=$' && ! has "$ARGV" 'app:disable richdocuments$' && has "$ARGV" 'docker network rm ghostnode-nextcloud_office_net' && [ -f "$RDI" ] && [ -f "$CODEI" ] && [ -d "$NC_DATA/data" ]
t $(( $? == 0 )) "office aus: Nextcloud bleibt auf dem Ersatz, richdocuments bleibt an, App-Dateien und Daten bleiben"
grep -q 'OK Office-Container aus .*Nextcloud bleibt auf dem Ersatz' "$T/screen_o7.txt" "$OUT"; t $(( $? == 0 )) "office aus: Meldung nennt den Ersatz"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["office"] is False and d["office_mode"]=="ersatz"' "$NC_STATE"; t $(( $? == 0 )) "Stand: office aus, Nextcloud auf Ersatz"
: > "$ARGV"; ( ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1; ! has "$ARGV" 'richdocuments'; t $(( $? == 0 )) "update bei ausgeschaltetem Office: nichts von Office"
( ARGS=(office status); cmd_nextcloud ) > "$T/o14.txt" 2>&1; grep -q 'aus (Standard)' "$T/o14.txt" && grep -q 'Nextcloud nutzt: Ersatz' "$T/o14.txt"; t $(( $? == 0 )) "office status: Container aus, Nextcloud auf Ersatz"
# aus ohne Ersatz: richdocuments aus
mv "$CODEI" "$CODEI.weg"; ( set -Eeu; ARGS=(office an); cmd_nextcloud ) >/dev/null 2>&1; : > "$ARGV"
( ARGS=(office aus); cmd_nextcloud ) > "$T/screen_o8.txt" 2>&1; has "$ARGV" 'occ app:disable richdocuments$'; t $(( $? == 0 )) "office aus ohne Ersatz: richdocuments ausgeschaltet"
mv "$CODEI.weg" "$CODEI"
( ARGS=(office quatsch); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "office mit falschem Wort → Aufruf-Hinweis"
( NC_CONF=$T/gibtsnicht.conf; ARGS=(office an); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "office an ohne eingerichtete Nextcloud → abgebrochen"
# nirgends ein Geheimnis
! grep -qF "$DBPW" "$NC_OFFICE_STATE" "$NC_STATE" "$T"/o*.txt "$T"/screen_o*.txt; t $(( $? == 0 )) "Office: kein Geheimnis in Zustandsdatei, Stand oder Ausgaben"

# ---- GhostDocs-Adresse: docs.<domain>, wenn GhostPad dort nicht (mehr) läuft; „office umziehen“; frühere GhostPad-Pfade im selben server-Block
: > "$WEB_DIR/tools/nextcloud-oidc.php"; : > "$NC_LE_LIVE/.keep"; NGX=$NC_NGINX_DIR/sites-available
DOCS_CONF=$CONF_DIR/docs.conf; DOCS_NGINX_DIR=$NC_NGINX_DIR; DOCS_LE_LIVE=$NC_LE_LIVE; rm -f "$DOCS_CONF"
certbot() { echo "certbot $*" >> "$LOG"; [ "${CERT_FAIL:-0}" != 1 ] || return 1; local n=''; while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && { n=$2; break; }; shift; done; mkdir -p "$NC_LE_LIVE/$n"; echo x > "$NC_LE_LIVE/$n/fullchain.pem"; echo x > "$NC_LE_LIVE/$n/privkey.pem"; }
DNSOK=1
mkdir -p "$NC_LE_LIVE/office.example.org"; echo x > "$NC_LE_LIVE/office.example.org/fullchain.pem"; echo x > "$NC_LE_LIVE/office.example.org/privkey.pem"
: > "$OUT"; : > "$ARGV"; ( set -Eeu; ARGS=(office an); cmd_nextcloud ) > "$T/u1.txt" 2>&1; is "$?" 0 "office an ohne GhostPad auf docs. $(grep -E '^(DIE|FAIL)' "$OUT" | head -2)"
is "$(ncv NC_OFFICE_HOST)" docs.example.org "… nimmt docs.<domain> (auch wenn office. gespeichert war)"
has "$ARGV" 'config:app:set richdocuments wopi_url --value=https://docs\.example\.org$' && has "$ARGV" 'nextcloud-oidc\.php office --url=https://docs\.example\.org$'; t $(( $? == 0 )) "… richdocuments + Webseite (GhostDocs-Eintrag)"
grep -q 'location = / { return 302 https://cloud.example.org/apps/files/; }' "$NGX/ghostnode-nextcloud-office.conf"; t $(( $? == 0 )) "Startseite von docs. leitet in die GhostCloud-Dateien"
( ARGS=(office an --domain=office.example.org); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "office an mit anderer Adresse bei laufendem Office → verweist auf umziehen"
: > "$ARGV"; ( set -Eeu; YES=1; ARGS=(office umziehen zurueck); cmd_nextcloud ) > "$T/u2.txt" 2>&1; is "$?" 0 "office umziehen zurueck"
is "$(ncv NC_OFFICE_HOST)" office.example.org "… wieder office.<domain>"
# GhostPad läuft auf docs. → kein Umzug dorthin
printf "DOCS_HOST='docs.example.org'\nDOCS_SANDBOX='docs-sandbox.example.org'\n" > "$DOCS_CONF"; chmod 600 "$DOCS_CONF"
: > "$OUT"; ( set -Eeu; YES=1; ARGS=(office umziehen); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "office umziehen, solange GhostPad auf docs. läuft: abgelehnt"
has "$OUT" 'docs umziehen'; t $(( $? == 0 )) "… mit dem Befehl"; is "$(ncv NC_OFFICE_HOST)" office.example.org "… nichts verändert"
# ab hier mit dem Block „gn-docs“ (GhostPad ist nach cdocs. umgezogen)
eval "$(sed -n '/^# >>> gn-docs/,/^# <<< gn-docs/p' "$RSRC")"
printf "DOCS_HOST='cdocs.example.org'\nDOCS_SANDBOX='cdocs-sandbox.example.org'\nDOCS_ALT_HOST='docs.example.org'\nDOCS_ALT_SANDBOX='docs-sandbox.example.org'\n" > "$DOCS_CONF"
( docs_load; docs_alt_nginx ) >/dev/null 2>&1; grep -q 'server_name docs.example.org;' "$NGX/ghostnode-docs-alt.conf"; t $(( $? == 0 )) "ohne Office auf docs.: die Weiterleitung hat docs."
OV=$(cat "$NGX/ghostnode-nextcloud-office.conf"); SUM=$(cat "$NC_CONF" "$NGX/ghostnode-nextcloud-office.conf" "$NGX/ghostnode-docs-alt.conf" | sha256sum)
uz() { cat "$NC_CONF" "$NGX/ghostnode-nextcloud-office.conf" "$NGX/ghostnode-docs-alt.conf" | sha256sum; }
( set -Eeu; YES=0; ARGS=(office umziehen); cmd_nextcloud ) </dev/null >/dev/null 2>&1; t $(( $? != 0 )) "office umziehen ohne --yes/Terminal: abgelehnt"; is "$(uz)" "$SUM" "… unverändert"
rm -rf "$NC_LE_LIVE/docs.example.org"; ( DNSOK=0; set -Eeu; YES=1; ARGS=(office umziehen); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "DNS fehlt: abgelehnt"; is "$(uz)" "$SUM" "… unverändert"
( CERT_FAIL=1; set -Eeu; YES=1; ARGS=(office umziehen); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "Zertifikat scheitert: abgelehnt"; is "$(uz)" "$SUM" "… unverändert"
[ ! -e "$NC_NGINX_DIR/sites-enabled/ghostnode-office-umzug.conf" ]; t $(( $? == 0 )) "… kein Rest vom Prüf-Block"
: > "$OUT"; ( set -Eeu; YES=1; nc_office_wait() { [ "$NC_OFFICE_HOST" != docs.example.org ]; }; ARGS=(office umziehen); cmd_nextcloud ) >/dev/null 2>&1; t $(( $? != 0 )) "Collabora antwortet nach dem Umschalten nicht: Abbruch"
is "$(ncv NC_OFFICE_HOST)" office.example.org "… zurück auf office."; has "$OUT" 'zurück auf office\.example\.org'; t $(( $? == 0 )) "… gemeldet"
[ "$(cat "$NGX/ghostnode-nextcloud-office.conf")" = "$OV" ] && grep -q 'server_name docs.example.org;' "$NGX/ghostnode-docs-alt.conf"; t $(( $? == 0 )) "… nginx wie vorher (Office auf office., Weiterleitung auf docs.)"
: > "$OUT"; : > "$ARGV"; ( set -Eeu; YES=1; ARGS=(office umziehen); cmd_nextcloud ) > "$T/u3.txt" 2>&1; is "$?" 0 "office umziehen auf docs. $(grep -E '^(DIE|FAIL)' "$OUT" | head -2)"
is "$(ncv NC_OFFICE_HOST)" docs.example.org "… Office auf docs."
O=$NGX/ghostnode-nextcloud-office.conf
grep -q 'location ^~ /blob/ {' "$O" && grep -qF 'return 302 https://cdocs.example.org$request_uri;' "$O" && grep -q 'location ^~ /browser {' "$O" && grep -q 'location /cool/ {' "$O"; t $(( $? == 0 )) "ein server-Block: Collabora-Pfade + GhostPad-Weiterleitungen"
! grep -q 'server_name docs.example.org;' "$NGX/ghostnode-docs-alt.conf" && grep -q 'server_name docs-sandbox.example.org;' "$NGX/ghostnode-docs-alt.conf"; t $(( $? == 0 )) "… kein zweiter Block für docs."
is "$(grep -c 'location = / ' "$O")" 1 "… genau eine Startseiten-Regel (nach GhostCloud)"
grep -q "server_name: 'docs.example.org'" "$NC_DIR/docker-compose.yml" && has "$ARGV" 'wopi_url --value=https://docs\.example\.org$'; t $(( $? == 0 )) "… Container + richdocuments auf docs."
( set -Eeu; ARGS=(office aus); cmd_nextcloud ) >/dev/null 2>&1
grep -q 'server_name docs.example.org;' "$NGX/ghostnode-docs-alt.conf" && [ ! -e "$O" ]; t $(( $? == 0 )) "office aus: docs. gehört wieder ganz der Weiterleitung"
( set -Eeu; ARGS=(office an); cmd_nextcloud ) >/dev/null 2>&1; is "$(ncv NC_OFFICE_HOST)" docs.example.org "office an nach dem Umzug: docs."
( set -Eeu; ARGS=(office aus); cmd_nextcloud ) >/dev/null 2>&1
rm -f "$DOCS_CONF" "$NGX/ghostnode-docs-alt.conf" "$NC_NGINX_DIR/sites-enabled/ghostnode-docs-alt.conf"; sed -i "s/^NC_OFFICE_HOST=.*/NC_OFFICE_HOST='office.example.org'/" "$NC_CONF"; DNSOK=0
certbot() { echo "certbot $*" >> "$LOG"; return 1; }
unset -f docs_installed docs_load docs_alt_nginx docs_old_host docs_old_locations docs_dns docs_office_at
rm -rf "$NC_LE_LIVE/office.example.org" "$RDI" "$(dirname "$CODEI")"; ACTIVE=$ACT0; DNSOK=$DNS0; unset STUB_OFFICE_CODE

# ---- config:import, das config.php ersetzen würde: Grundwerte fehlen → Datei zurück, Fehler
cp "$NCCFG_FILE" "$T/cfg.vorher"
( STUB_IMPORT_REPLACE=1; export STUB_IMPORT_REPLACE; printf '{"system": {"mail_smtppassword": "x123"}}' | nc_cfg_secret mail_smtppassword ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "config:import mit unerwarteter Wirkung → Fehler"
cmp -s "$NCCFG_FILE" "$T/cfg.vorher" && [ ! -e "$NC_DATA/rollback/config.php.vor-import" ] && [ ! -e "$NCCFG_FILE.gn-zurueck" ]; t $(( $? == 0 )) "… config.php byte-gleich zurückgesetzt"
( printf '{"system": {"mail_smtppassword": "x123"}}' | nc_cfg_secret mail_smtppassword ) >/dev/null 2>&1; t $(( $? == 0 )) "config:import, das zusammenführt → angenommen"
cp "$T/cfg.vorher" "$NCCFG_FILE"

# ---- Selbsttest schlägt laut fehl (Container erreicht die Webseite nicht)
: > "$OUT"; ( STUB_HAIRPIN=0; export STUB_HAIRPIN; ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Selbsttest: Webseite aus dem Container nicht erreichbar → update meldet Fehler"
has "$OUT" '^FAIL Selbsttest: Container erreicht https://example.org/.well-known/openid-configuration nicht' && has "$OUT" '^DIE Nextcloud-Selbsttest fehlgeschlagen'; t $(( $? == 0 )) "… mit Grund"
has "$OUT" '^OK Selbsttest: trusted_domains = cloud.example.org' && has "$OUT" '^OK Selbsttest: Anbieter „ghostnode“' && has "$OUT" '^OK Selbsttest: https://cloud.example.org/status.php über nginx'
t $(( $? == 0 )) "Selbsttest prüft trusted_domains, user_oidc-Anbieter und status.php über nginx"

# ---- Zugangs-Abgleich (Recht cloud.access → Nextcloud-Konten)
echo '{"12":{"enabled":true,"backend":"user_oidc"},"13":{"enabled":true,"backend":"user_oidc"},"14":{"enabled":true,"backend":"OIDC-andere"},"15":{"enabled":true},"99":{"enabled":false,"backend":"user_oidc"},"notfall-admin":{"enabled":true,"backend":"Database"},"alice":{"enabled":true,"backend":"Database"}}' > "$ST/users.json"
echo '{"v":1,"ok":true,"subs":["12"]}' > "$ST/web_subs.json"; : > "$ST/useracts"; : > "$OUT"
( nc_sync jetzt ) >/dev/null 2>&1; is "$?" "0" "Abgleich läuft"
is "$(sort "$ST/useracts" | tr '\n' '|')" "tokens 13 --last-used-before=$(date -d tomorrow +%F)|user:disable 13|" "ohne cloud.access: Konto 13 deaktiviert + App-Passwörter gelöscht – sonst nichts (Admin, lokale, schon gesperrte nie)"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["deaktiviert"]==["13"]' "$NC_SYNC_STATE" && [ "$(stat -c %a "$NC_SYNC_STATE")" = 600 ]; t $(( $? == 0 )) "Abgleich merkt sich, wen er deaktiviert hat (0600)"
: > "$ST/useracts"; ( nc_sync auto ) >/dev/null 2>&1; [ ! -s "$ST/useracts" ]; t $(( $? == 0 )) "zweiter Abgleich: nichts zu tun"
echo '{"v":1,"ok":true,"subs":["12","13","99"]}' > "$ST/web_subs.json"; : > "$ST/useracts"
( nc_sync auto ) >/dev/null 2>&1; is "$(cat "$ST/useracts")" "user:enable 13" "Recht wieder da → nur das vom Abgleich deaktivierte Konto wird aktiviert (99 war von Hand gesperrt und bleibt)"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["deaktiviert"]==[]' "$NC_SYNC_STATE"; t $(( $? == 0 )) "… und aus der Liste genommen"
echo '{"v":1,"ok":true,"subs":[]}' > "$ST/web_subs.json"; : > "$ST/useracts"; : > "$OUT"
( NC_SYNC_MAX=1; nc_sync auto ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "zu viele Sperren auf einmal → abgebrochen"; [ ! -s "$ST/useracts" ] && has "$OUT" 'WARN Zugangs-Abgleich: 2 Konten würden auf einmal'; t $(( $? == 0 )) "… ohne Änderung, mit Hinweis"
( NC_SYNC_MAX=1; nc_sync alle ) >/dev/null 2>&1; is "$(grep -c '^user:disable' "$ST/useracts")" "2" "„sync alle“ setzt es bewusst trotzdem um"
touch "$ST/web_fail"; : > "$ST/useracts"; ( nc_sync auto ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Webseite antwortet nicht → Fehler"; [ ! -s "$ST/useracts" ]; t $(( $? == 0 )) "… nichts verändert"; rm -f "$ST/web_fail"
echo '{"ok":false}' > "$ST/web_subs.json"; ( nc_sync auto ) >/dev/null 2>&1; t $(( $? != 0 )) "unerwartete Antwort der Webseite → nichts verändert"
[ -f "$NC_UNIT_DIR/ghostnode-nextcloud-sync.timer" ] && grep -qxF 'OnUnitActiveSec=10min' "$NC_UNIT_DIR/ghostnode-nextcloud-sync.timer" && grep -qxF 'ExecStart=/usr/local/bin/ghostnode nextcloud sync auto' "$NC_UNIT_DIR/ghostnode-nextcloud-sync.service" && has "$LOG" 'systemctl enable --now ghostnode-nextcloud-sync\.timer'
t $(( $? == 0 )) "Abgleich alle 10 Minuten (Timer, „sync auto“ überspringt bei laufender Sperre)"

# ---- Update auf die nächste Hauptversion (Erfolg)
OLD_IMG=$NC_IMAGE; echo "MARKE-34" > "$NC_DATA/html/marke"
NEW_IMG=docker.io/library/nextcloud:35.0.3-apache@sha256:8b59ac6b521409e84ae084429f1cc9e4b381aa39d836ac38f7a03e9fb913fd9f
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( NC_VERSION=35.0.3; NC_IMAGE=$NEW_IMG; ARGS=(update); cmd_nextcloud ) > "$T/screen3.txt" 2>&1; rc=$?
is "$rc" "0" "Update 34 → 35 läuft durch $(grep DIE "$OUT")"
has "$LOG" '^BACKUP$' && [ -s "$NC_DATA/rollback/db.sql.gz" ] && grep -q '^html/marke$' <<<"$(tar -tzf "$NC_DATA/rollback/html.tar.gz")"; t $(( $? == 0 )) "vorher: ghostnode-backup + Sicherungspunkt (Datenbank + Code/config)"
awk '/BACKUP/{b=NR} /occ maintenance:mode --on/{m=NR} /docker compose .* stop app/{s=NR} /docker compose .* run --rm --no-deps -T -u www-data app php occ maintenance:mode --off/{o=NR} /docker compose .* up -d/{u=NR} END{exit !(m && s && o && u && m<s && s<o && o<u)}' "$ARGV"
t $(( $? == 0 )) "Reihenfolge: Wartung an → Container stopp → Wartung aus (altes Abbild) → neues Abbild starten (Einstieg: occ upgrade)"
has "$ARGV" "^docker pull -q $NEW_IMG$" && grep -qF "    image: $NEW_IMG" "$NC_DIR/docker-compose.yml" && is "$(cat "$ST/version")" "35.0.3" "Nextcloud jetzt 35.0.3"
t $(( $? == 0 )) "neues festes Abbild geladen und eingetragen"
grep -qx "NC_INSTALLED='35.0.3'" "$NC_CONF" && grep -qx "NC_PREV_VERSION='34.0.6'" "$NC_CONF" && grep -qxF "NC_PREV_IMAGE='$OLD_IMG'" "$NC_CONF"; t $(( $? == 0 )) "nextcloud.conf: neue Version, vorige Version + Abbild gemerkt"
has "$ARGV" 'occ db:add-missing-indices$'; t $(( $? == 0 )) "nach dem Update: fehlende Indizes ergänzt"

# ---- mehr als eine Hauptversion: verweigert, nichts verändert
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( NC_VERSION=37.0.1; NC_IMAGE=docker.io/library/nextcloud:37.0.1-apache@sha256:$(printf 'e%.0s' {1..64}); ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Update 35 → 37 verweigert"
has "$OUT" 'DIE .*mehr als eine Hauptversion' && ! has "$LOG" '^BACKUP$' && ! has "$ARGV" 'docker pull' && is "$(cat "$ST/version")" "35.0.3" "läuft weiter mit 35.0.3"
t $(( $? == 0 )) "… vor jeder Änderung (kein Backup, kein Abbild, Version bleibt)"

# ---- Backup schlägt fehl → kein Update
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( STUB_BK_RC=1; export STUB_BK_RC; NC_VERSION=36.0.1; NC_IMAGE=docker.io/library/nextcloud:36.0.1-apache@sha256:$(printf 'f%.0s' {1..64}); ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Backup fehlgeschlagen → Update abgebrochen"
! has "$ARGV" 'maintenance:mode --on' && ! has "$ARGV" 'docker pull' && grep -qx "NC_INSTALLED='35.0.3'" "$NC_CONF"; t $(( $? == 0 )) "… ohne Wartungsmodus, ohne neues Abbild, Version bleibt"

# ---- Update schlägt fehl → Rücknahme (Abbild, Code/config, Datenbank)
echo "MARKE-35" > "$NC_DATA/html/marke"; : > "$ST/sql.log"
: > "$OUT"; : > "$LOG"; : > "$ARGV"
IMG36=docker.io/library/nextcloud:36.0.1-apache@sha256:$(printf 'f%.0s' {1..64})
( STUB_UPGRADE_FAIL=1; export STUB_UPGRADE_FAIL; NC_VERSION=36.0.1; NC_IMAGE=$IMG36; ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "fehlgeschlagenes Update meldet Fehler"
has "$OUT" 'WARN Nextcloud 36\.0\.1 startet nicht sauber – Rücknahme auf 35\.0\.3' && has "$OUT" 'DIE Update auf 36\.0\.1 zurückgenommen'; t $(( $? == 0 )) "… mit Rücknahme-Meldung"
grep -qF "    image: $NEW_IMG" "$NC_DIR/docker-compose.yml" && is "$(cat "$ST/version")/$(cat "$ST/running")" "35.0.3/1" "altes Abbild läuft wieder"
t $(( $? == 0 )) "Compose wieder auf dem alten Abbild"
is "$(cat "$NC_DATA/html/marke")" "MARKE-35" "Code/config vom Sicherungspunkt zurückgespielt"
grep -q '^html/marke$' <<<"$(tar -tzf "$NC_DATA/rollback/html.fehler.tar.gz")" && grep -q 'DROP DATABASE IF EXISTS `nextcloud`; CREATE DATABASE `nextcloud`' "$ST/sql.log" && grep -q '^-- dump 35.0.3' "$ST/sql.log"
t $(( $? == 0 )) "Datenbank aus dem Dump vor dem Update neu eingespielt; Fehlversuch bleibt zur Ansicht"
grep -qx "NC_INSTALLED='35.0.3'" "$NC_CONF" && grep -qxF "NC_IMAGE_RUN='$NEW_IMG'" "$NC_CONF" && is "$(python3 -I "$NCCFG" config:system:get maintenance)" "false" "Wartungsmodus nach der Rücknahme aus (der Sicherungspunkt enthält maintenance = true)"
t $(( $? == 0 )) "nextcloud.conf zeigt wieder auf 35.0.3"

# ---- Anmeldung schalten
: > "$ARGV"; ( nc_sso_cmd aus ) >/dev/null 2>&1; has "$ARGV" 'config:app:set --type=string --value=1 user_oidc allow_multiple_user_backends$' && grep -qx "NC_SSO_AUTO='0'" "$NC_CONF"; t $(( $? == 0 )) "sso aus → Knopf + lokale Konten"
: > "$ARGV"; ( nc_sso_cmd an ) >/dev/null 2>&1; has "$ARGV" 'config:app:set --type=string --value=0 user_oidc allow_multiple_user_backends$' && grep -qx "NC_SSO_AUTO='1'" "$NC_CONF"; t $(( $? == 0 )) "sso an → automatisch GhostNode"
( nc_sso_cmd vielleicht ) >/dev/null 2>&1; t $(( $? != 0 )) "sso: unbekannter Wert → Fehler"

# ---- Mail über Mailcow (umgeschaltet): Passwort nur über stdin
MCPW=MailcowNoreply$(printf 'x%.0s' {1..10})
( mcow_live() { return 0; }; mcow_env_get() { echo "$MCPW"; }; mcow_load() { MCOW_HOST=mail.example.org; MCOW_DOMAIN=example.org; }; : > "$ARGV"; rm -f "$ST"/import.*; nc_load; nc_mail; echo "$NC_MAIL" > "$T/mail.out" ) >/dev/null 2>&1
python3 -I -c 'import json,sys,glob
s=json.load(open(sorted(glob.glob(sys.argv[1]+"/import.*.json"))[-1]))["system"]
assert s["mail_smtphost"]=="mail.example.org" and s["mail_smtpport"]==587 and s["mail_smtpname"]=="no-reply@example.org" and s["mail_smtppassword"]==sys.argv[2] and s["mail_domain"]=="example.org"' "$ST" "$MCPW" \
  && is "$(cat "$T/mail.out")" "mailcow" "Mail-Stand: mailcow" && ! grep -qF "$MCPW" "$ARGV"
t $(( $? == 0 )) "Mailcow umgeschaltet → SMTP 587 als no-reply@, Passwort nur über stdin"

# ---- externer Speicher (Storage Box)
mkdir -p "$CONF_DIR/cloud.d" "$CONF_DIR/speicher"; printf "CLOUD_USER='u123456-sub1'\n" > "$CONF_DIR/cloud.d/1.conf"; printf "SP_USER='u123456-sub2'\n" > "$CONF_DIR/speicher/speicher.conf"
SPW=StorageBoxPass$(printf 'y%.0s' {1..10})
: > "$OUT"; ( ARGS=(speicher an --host=u123456.your-storagebox.de --user=u123456 --stdin); nc_speicher_cmd an ) <<<"$SPW" >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Hauptkonto der Storage Box → abgelehnt"
: > "$OUT"; ( ARGS=(speicher an --host=u123456-sub1.your-storagebox.de --user=u123456-sub1 --stdin); nc_speicher_cmd an ) <<<"$SPW" >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Backup-Zugang (sub1) → abgelehnt"; has "$OUT" 'DIE Der Zugang u123456-sub1 gehört schon zu: Backup-Kopie'; t $(( $? == 0 )) "… mit Grund"
: > "$OUT"; ( ARGS=(speicher an --host=u123456-sub2.your-storagebox.de --user=u123456-sub2 --stdin); nc_speicher_cmd an ) <<<"$SPW" >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Zusatzspeicher-Zugang (sub2) → abgelehnt"
: > "$OUT"; : > "$ARGV"; ( ARGS=(speicher an --host=u123456-sub3.your-storagebox.de --user=u123456-sub3 --stdin); nc_speicher_cmd an ) <<<"$SPW" >/dev/null 2>&1; rc=$?
is "$rc" "0" "eigener Sub-Account (sub3) → eingerichtet $(grep DIE "$OUT")"
[ "$(stat -c %a "$NC_SP_ENV")" = 600 ] && grep -qx "NCS_PASS='$SPW'" "$NC_SP_ENV" && ! grep -qF "$SPW" "$ARGV" "$OUT" "$NC_STATE" "$NC_CONF"; t $(( $? == 0 )) "Zugang nur in nextcloud-speicher.env (0600), nie in argv/Stand"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1]))[0]
assert d["storage"]=="\\OCA\\Files_External\\Lib\\Storage\\SFTP" and d["authentication_type"]=="password::password"
assert d["configuration"]["host"]=="u123456-sub3.your-storagebox.de:23" and d["configuration"]["user"]=="u123456-sub3" and d["configuration"]["password"]==sys.argv[2]
assert d["applicable_groups"]==["admin"] and d["applicable_users"]==[] and d["mount_point"]=="/Storage Box"' "$ST/fe.json" "$SPW"
t $(( $? == 0 )) "files_external: SFTP Port 23, nur Gruppe admin, über stdin importiert"
! grep -qF "$SPW" "$NC_LOG"; t $(( $? == 0 )) "Ausgabe von files_external:import nicht im Protokoll"
has "$ARGV" 'occ app:enable files_external$' && grep -qx "NC_SPEICHER='1'" "$NC_CONF"; t $(( $? == 0 )) "files_external eingeschaltet, Stand gemerkt"
echo '[{"mount_id":7,"mount_point":"/Storage Box"},{"mount_id":8,"mount_point":"/Anderes"}]' > "$ST/fe.list"
: > "$ARGV"; ( nc_speicher_cmd aus ) >/dev/null 2>&1; has "$ARGV" 'occ files_external:delete --yes 7$' && ! has "$ARGV" 'files_external:delete --yes 8' && grep -qx "NC_SPEICHER='0'" "$NC_CONF"
t $(( $? == 0 )) "speicher aus: nur unser Mount entfernt"

# ---- Hauptspeicher auf der Storage Box (SMB): Umzug, Schutz ohne Mount, Rückweg – mount/findmnt/chattr/rsync sind Attrappen bzw. lokal
HBR=/tmp/gnhbtest$$x$RANDOM; mkdir -p "$HBR"; trap 'rm -rf "${T:?}" "${HBR:?}"' EXIT
NC_HB_MNT=$HBR/mnt/gnnextcloud; NC_HB_CRED=$CONF_DIR/nextcloud-hauptspeicher.cred; NC_USAGE=$T/var/lib/ghostnode/nextcloud-nutzung.json; HBU=$(nc_hb_unit)
x=${NC_HB_MNT#/}; is "$HBU" "${x//\//-}.mount" "Mount-Unit-Name aus dem Pfad"
( NC_HB_MNT=/mnt/gn-next.cloud; nc_hb_path_ok ); t $(( $? != 0 )) "Einhängepunkt nur [a-z0-9/] (Unit-Name ohne Escaping)"
# Attrappen: eingehängt = $ST/mounted; die Box ist ein Ordner, der erst „beim Einhängen“ erscheint (vorher leer + unveränderlich)
cat > "$T/bin/mountpoint" <<'EOF'
#!/bin/sh
[ "$(cat "$ST/mounted" 2>/dev/null)" = 1 ]
EOF
cat > "$T/bin/findmnt" <<'EOF'
#!/bin/sh
[ "$(cat "$ST/mounted" 2>/dev/null)" = 1 ] && echo cifs
EOF
printf '#!/bin/sh\necho "chattr $*" >> "%s"\n' "$LOG" > "$T/bin/chattr"
printf '#!/bin/sh\nexit 0\n' > "$T/bin/mount.cifs"
printf '#!/bin/sh\n[ "${STUB_RSYNC_FAIL:-0}" = 1 ] && exit 23\nexec /usr/bin/rsync "$@"\n' > "$T/bin/rsync"
chmod 755 "$T/bin/mountpoint" "$T/bin/findmnt" "$T/bin/chattr" "$T/bin/mount.cifs" "$T/bin/rsync"; export STUB_RSYNC_FAIL
systemctl() { echo "systemctl $*" >> "$LOG"
    case "$*" in "start "*.mount) [ "${STUB_MOUNT_OK:-1}" = 1 ] && echo 1 > "$ST/mounted" ;; "disable --now "*.mount) echo 0 > "$ST/mounted" ;; esac; return 0; }
python3 -I "$NCCFG" config:system:set memcache.locking --value='\OC\Memcache\Redis'
mkdir -p "$NC_DATA/data/appdata_ocabc123/preview" "$NC_DATA/data/anna/files/Fotos"; : > "$NC_DATA/data/.ncdata"   # Nextcloud ≥ 30: .ncdata (früher .ocdata)
echo vorschau > "$NC_DATA/data/appdata_ocabc123/preview/1.png"; echo urlaub > "$NC_DATA/data/anna/files/Fotos/urlaub.jpg"; echo notiz > "$NC_DATA/data/anna/files/notiz.md"
echo 1 > "$ST/running"; python3 -I "$NCCFG" config:system:set maintenance --type=boolean --value=false
HBPW='Box-Pass,wort$x'"'"'y'$(printf 'z%.0s' {1..8})
hb() { ( ARGS=(hauptspeicher "$@"); nc_hb_cmd "$1" ) <<<"$HBPW" >/dev/null 2>&1; }
: > "$OUT"; hb storagebox --host=u123456-sub1.your-storagebox.de --user=u123456-sub1 --stdin; t $(( $? != 0 )) "Hauptspeicher: Backup-Zugang (sub1) → abgelehnt"
has "$OUT" 'DIE Der Zugang u123456-sub1 gehört schon zu: Backup-Kopie'; t $(( $? == 0 )) "… mit Grund"
: > "$OUT"; hb storagebox --host=u123456-sub3.your-storagebox.de --user=u123456-sub3 --stdin; t $(( $? != 0 )) "Hauptspeicher: Zugang des externen Speichers (sub3) → abgelehnt"
has "$OUT" 'gehört schon zu: externer Speicher in Nextcloud'; t $(( $? == 0 )) "… mit Grund (externer Speicher)"
: > "$OUT"; hb storagebox --host=u123456.your-storagebox.de --user=u123456 --stdin; t $(( $? != 0 )) "Hauptspeicher: Hauptkonto der Box → abgelehnt"
: > "$OUT"; hb storagebox --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --smb=2.1 --stdin; t $(( $? != 0 )) "Hauptspeicher: SMB 2 (ohne Verschlüsselung) → abgelehnt"
# Abbruch ohne Backup: eingehängt wird, umgezogen nicht
: > "$OUT"; : > "$ARGV"; ( export STUB_BK_RC=1; ARGS=(hauptspeicher storagebox --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --stdin); nc_hb_cmd storagebox ) <<<"$HBPW" >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Umzug ohne frisches Backup → abgebrochen"
has "$OUT" 'DIE Ohne frisches Backup kein Umzug' && grep -qx "NC_HAUPTSPEICHER='lokal'" "$NC_CONF" && ! has "$ARGV" 'entrypoint rsync' && [ ! -e "$NC_HB_MNT/$NC_HB_MARK" ] && is "$(python3 -I "$NCCFG" config:system:get maintenance)" "false" "Wartung bleibt aus"
t $(( $? == 0 )) "… nichts kopiert, keine Prüfdatei, weiter lokal"
has "$LOG" "^chattr \+i $NC_HB_MNT$" && [ "$(stat -c %a "$NC_HB_MNT")" = 0 ]; t $(( $? == 0 )) "leerer Einhängepunkt: chmod 000 + chattr +i (vor dem Einhängen)"
# Platz zu klein
: > "$OUT"; ( nc_hb_free() { echo 1000; }; ARGS=(hauptspeicher storagebox --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --stdin); nc_hb_cmd storagebox ) <<<"$HBPW" >/dev/null 2>&1
t $(( $? != 0 )) "zu wenig Platz auf der Box → abgebrochen"; has "$OUT" 'DIE Zu wenig Platz auf der Storage Box'; t $(( $? == 0 )) "… mit Grund"
# Kopierfehler → bleibt lokal, Wartung aus
: > "$OUT"; ( export STUB_RSYNC_FAIL=1; ARGS=(hauptspeicher storagebox --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --stdin); nc_hb_cmd storagebox ) <<<"$HBPW" >/dev/null 2>&1
t $(( $? != 0 )) "Kopierfehler → Umzug abgebrochen"
has "$OUT" 'DIE Kopieren auf die Storage Box fehlgeschlagen' && grep -qx "NC_HAUPTSPEICHER='lokal'" "$NC_CONF" && grep -qF -- "- $NC_DATA/data:/srv/ncdata" "$NC_DIR/docker-compose.yml" && is "$(cat "$ST/running")/$(python3 -I "$NCCFG" config:system:get maintenance)" "1/false" "läuft lokal, Wartung aus"
t $(( $? == 0 )) "… Nextcloud läuft unverändert lokal weiter"
# Umzug (auf der Box liegt noch der Rest einer früheren Teilkopie, lokal längst gelöscht)
echo alt > "$NC_HB_MNT/ncdata/alt-rest.txt"
: > "$OUT"; : > "$ARGV"; : > "$LOG"; rm -f "$NC_LOG"; : > "$NC_LOG"
( ARGS=(hauptspeicher storagebox --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --stdin); nc_hb_cmd storagebox ) <<<"$HBPW" >/dev/null 2>&1; rc=$?
is "$rc" "0" "Umzug lokal → Storage Box $(grep -E '^(DIE|WARN)' "$OUT" | head -3)"
is "$(cat "$NC_HB_MNT/ncdata/anna/files/Fotos/urlaub.jpg" 2>/dev/null)/$(cat "$NC_DATA/data/anna/files/Fotos/urlaub.jpg")" "urlaub/urlaub" "Dateien auf der Box, alte lokale Kopie bleibt"
[ -f "$NC_HB_MNT/ncdata/.ncdata" ] && [ -d "$NC_HB_MNT/ncdata/appdata_ocabc123" ] && [ ! -e "$NC_HB_MNT/ncdata/appdata_ocabc123/preview" ] && [ -f "$NC_DATA/data/appdata_ocabc123/preview/1.png" ]
t $(( $? == 0 )) "Vorschau-Cache bleibt lokal (auf der Box nur der leere Einhängeordner)"
grep -qx 'instanceid=ocabc123' "$NC_HB_MNT/$NC_HB_MARK" && [ -f "$NC_HB_MNT/ncdata/$NC_HB_MARK" ]; t $(( $? == 0 )) "Prüfdateien auf der Box (Wurzel + Datenordner)"
has "$ARGV" "run --rm --no-deps -T -u www-data -v $NC_DATA/data:/gn-lokal:ro -v $NC_HB_MNT:/gn-box --entrypoint sh app -c .* sh /gn-box $NC_HB_MARK -rt .*--delete .* /gn-lokal/ /gn-box/ncdata/$" && has "$ARGV" 'entrypoint sh app .* -n -i /gn-lokal/ /gn-box/ncdata/$'
t $(( $? == 0 )) "rsync als www-data im Wegwerf-Container (ganze Box gebunden, Prüfdatei vor rsync), --delete + Prüflauf"
[ ! -e "$NC_HB_MNT/ncdata/alt-rest.txt" ]; t $(( $? == 0 )) "Umzug mit --delete: Reste einer früheren Teilkopie auf der Box entfernt (kommen nie per files:scan zurück)"
has "$ARGV" "entrypoint sh app -c .* sh /gn-box $NC_HB_MARK ocabc123$" && ! has "$LOG" 'ncdata/'"$NC_HB_MARK"; t $(( $? == 0 )) "Prüfdatei im Box-Datenordner schreibt www-data im Container (nie root – kein Link-Angriff)"
has "$ARGV" 'occ maintenance:mode --on' && has "$ARGV" 'compose .* stop app' && has "$ARGV" 'occ maintenance:mode --off' && is "$(python3 -I "$NCCFG" config:system:get maintenance)" "false" "Wartung am Ende aus"
t $(( $? == 0 )) "Wartung an → App aus → Kopie → Start → Wartung aus"
has "$LOG" '^BACKUP$'; t $(( $? == 0 )) "Backup vor dem Umzug"
grep -qx "NC_HAUPTSPEICHER='storagebox'" "$NC_CONF" && grep -qx "NC_HB_USER='u123456-sub4'" "$NC_CONF" && grep -qx "NC_HB_APPDATA='appdata_ocabc123'" "$NC_CONF" && grep -qx "NC_HB_ALT='1'" "$NC_CONF"; t $(( $? == 0 )) "Stand gemerkt (storagebox, Sub-Account, appdata, alte Kopie)"
HBY=$(cat "$NC_DIR/docker-compose.yml")
python3 -I -c 'import sys
y=sys.stdin.read(); app=y.split("  app:")[1].split("  redis:")[0]; m=sys.argv[1]; d=sys.argv[2]
assert "        source: "+m+"/ncdata\n        target: /srv/ncdata\n        bind:\n          create_host_path: false" in app
assert "        source: "+d+"/appdata_ocabc123\n        target: /srv/ncdata/appdata_ocabc123\n        bind:\n          create_host_path: false" in app
assert "- "+d+":/srv/ncdata" not in app' "$NC_HB_MNT" "$NC_DATA/data" <<<"$HBY"
t $(( $? == 0 )) "Compose: Daten von der Box ohne create_host_path, Vorschau-Cache lokal darüber, kein lokaler Datenordner"
HBS=$(cat "$NC_UNIT_DIR/$NC_UNIT.service")
grep -qx "BindsTo=$HBU" <<<"$HBS" && grep -qx "RequiresMountsFor=$NC_HB_MNT" <<<"$HBS" && grep -q "^After=.* $HBU$" <<<"$HBS" && grep -qF "ExecStartPre=/bin/sh -c 'mountpoint -q $NC_HB_MNT && test -f $NC_HB_MNT/$NC_HB_MARK && { test -f $NC_HB_MNT/ncdata/.ncdata || test -f $NC_HB_MNT/ncdata/.ocdata; }" <<<"$HBS"
t $(( $? == 0 )) "Dienst: BindsTo + RequiresMountsFor + Prüfung vor dem Start"
HBM=$(cat "$NC_UNIT_DIR/$HBU")
grep -qx "What=//u123456-sub4.your-storagebox.de/u123456-sub4" <<<"$HBM" && grep -qx "Where=$NC_HB_MNT" <<<"$HBM" && grep -qx 'Type=cifs' <<<"$HBM" && grep -q "^Options=credentials=$NC_HB_CRED,vers=3.1.1,seal,uid=33,gid=33,.*file_mode=0770,dir_mode=0770,.*_netdev" <<<"$HBM" && ! grep -qi 'password\|pass=' <<<"$HBM"
t $(( $? == 0 )) "Mount-Unit: //HOST/SUB-ACCOUNT, SMB 3.1.1 + seal, uid/gid 33, 0770, Zugang nur über credentials-Datei"
[ "$(stat -c %a "$NC_HB_CRED")" = 600 ] && grep -qxF "password=$HBPW" "$NC_HB_CRED" && grep -qx 'username=u123456-sub4' "$NC_HB_CRED"; t $(( $? == 0 )) "Zugang in nextcloud-hauptspeicher.cred (0600), Passwort mit Sonderzeichen unverändert"
! grep -rqF "$HBPW" "$ARGV" "$OUT" "$LOG" "$NC_LOG" "$NC_CONF" "$NC_STATE" "$NC_UNIT_DIR" "$NC_DIR" "$NC_HB_MNT/$NC_HB_MARK"; t $(( $? == 0 )) "Passwort nie in argv, Ausgabe, Protokoll, Stand, Units oder Compose"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["hauptspeicher"]=="storagebox" and d["hauptspeicher_eingehaengt"] is True and d["hauptspeicher_alte_kopie"] is True and d["hauptspeicher_pfad"]==sys.argv[2]' "$NC_STATE" "$NC_HB_MNT"
t $(( $? == 0 )) "nextcloud.json: hauptspeicher storagebox, eingehängt, alte Kopie"
nc_backup_hook_text > "$T/hook.sh"; grep -q "NC_DATA_BACKUP='1'\" .* && ! grep -q \"^NC_HAUPTSPEICHER='storagebox'\"" "$T/hook.sh"; t $(( $? == 0 )) "Backup-Hook: Datenordner nie ins lokale Tar, solange er auf der Box liegt"
( nc_status ) > "$T/st.txt" 2>&1; grep -q 'Hauptspeicher Storage Box //u123456-sub4.your-storagebox.de/u123456-sub4 .*(eingehängt)' "$T/st.txt" && grep -q 'NUR durch die Snapshots der Storage Box' "$T/st.txt" && grep -q 'alte-kopie-loeschen' "$T/st.txt"
t $(( $? == 0 )) "status: Hauptspeicher, eingehängt, Snapshot-Hinweis, alte Kopie"
( ARGS=(hauptspeicher status); nc_hb_cmd status ) > "$T/hb.txt" 2>&1; grep -q 'Dateisperren: Valkey' "$T/hb.txt" && grep -q 'Snapshots' "$T/hb.txt"; t $(( $? == 0 )) "hauptspeicher status: Sperren über Valkey, Snapshot-Hinweis"
# Füllstand, Cloud-Budget, Quotas (20-TB-Box, 10 TB für GhostCloud)
is "$(nc_size_parse 10T)/$(nc_size_parse 500G)/$(nc_size_parse ganz)" "10995116277760/536870912000/" "Budget: 10T, 500G, ganz"
( nc_size_parse 10X || nc_size_parse '1T;id' || nc_size_parse 0T ) >/dev/null; t $(( $? != 0 )) "Budget: ungültige Werte abgelehnt"
TB=1099511627776
cat > "$T/ul.json" <<EOF
{"notfall-admin": {"enabled": true, "quota": "none", "storage": {"used": 5}},
 "101": {"enabled": true, "quota": "100 GB", "storage": {"used": $(( 9 * TB ))}},
 "102": {"enabled": true, "quota": "default", "storage": {"used": 100}},
 "103": {"enabled": true, "quota": "none"},
 "104": {"enabled": false, "quota": "5 TB", "storage": {"used": 999}}}
EOF
( nc_occ() { [ "$*" = "config:app:get files default_quota" ] && echo "20 GB"; }; nc_usage_write "$T/ul.json" )
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["konten"]==3 and d["belegt"]==9*1099511627776+100 and d["quota_summe"]==120*1024**3 and d["unbegrenzt"]==1, d' "$NC_USAGE" && [ "$(stat -c %a "$NC_USAGE")" = 640 ] && ! grep -q '"10[1-4]"\|notfall' "$NC_USAGE"
t $(( $? == 0 )) "Nutzung: belegt + Summe der Quotas (Standard-Quota aufgelöst, Notfall-Admin und deaktivierte zählen nicht), ohne Kennungen, 0640"
( ARGS=(hauptspeicher budget 10T); NC_HB_POS2=10T nc_hb_cmd budget ) >/dev/null 2>&1 && grep -qx "NC_HB_BUDGET='10995116277760'" "$NC_CONF"; t $(( $? == 0 )) "hauptspeicher budget 10T → gespeichert (Bytes)"
( NC_HB_POS2='10T;x' nc_hb_cmd budget ) >/dev/null 2>&1; t $(( $? != 0 )) "hauptspeicher budget mit ungültigem Wert → abgelehnt"
FL=$( nc_load; nc_hb_df() { echo "$(( 17 * TB )) $(( 20 * TB ))"; }; nc_hb_fill_lines )
grep -qx 'warn Storage Box gesamt: 17.0 TB von 20.0 TB belegt (85 %, Snapshots zählen mit)' <<<"$FL" && grep -qx 'rot GhostCloud-Budget: 9.0 TB von 10.0 TB genutzt (90 %)' <<<"$FL" && grep -q '^warn Vergebene Quotas: 120.0 GB für 10.0 TB Budget · 1 Konto/Konten ohne Grenze$' <<<"$FL"
t $(( $? == 0 )) "Füllstand: Box 85 % → Warnung, Budget 90 % → rot, Quotas gegen Budget ($FL)"
: > "$OUT"; ( nc_hb_df() { echo "$(( 19 * TB )) $(( 20 * TB ))"; }; nc_check ) >/dev/null 2>&1; has "$OUT" '^FAIL Storage Box gesamt: 19.0 TB von 20.0 TB belegt \(95 %' && has "$OUT" '^FAIL GhostCloud-Budget'; t $(( $? == 0 )) "check: ab 90 % rot (Box und Budget getrennt)"
( nc_hb_df() { echo "$(( 2 * TB )) $(( 20 * TB ))"; }; nc_load; nc_state ) >/dev/null 2>&1
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["box_belegt"]==2*1099511627776 and d["box_gesamt"]==20*1099511627776 and d["budget"]==10*1099511627776' "$NC_STATE"; t $(( $? == 0 )) "nextcloud.json: box_belegt/box_gesamt/budget in Bytes"
( nc_hb_df() { echo "$(( 2 * TB )) $(( 20 * TB ))"; }; nc_status ) > "$T/st2.txt" 2>&1; grep -q 'Füllstand:   Storage Box gesamt: 2.0 TB von 20.0 TB' "$T/st2.txt" && grep -q 'Füllstand:   ⛔ GhostCloud-Budget' "$T/st2.txt"; t $(( $? == 0 )) "status: Füllstand Box + Budget"
( ARGS=(hauptspeicher budget ganz); NC_HB_POS2=ganz nc_hb_cmd budget ) >/dev/null 2>&1 && grep -qx "NC_HB_BUDGET=''" "$NC_CONF"; t $(( $? == 0 )) "budget ganz → ganze Box"
FL=$( nc_load; nc_hb_df() { echo "$(( 17 * TB )) $(( 20 * TB ))"; }; nc_hb_fill_lines ); grep -q '^ok GhostCloud-Budget: 9.0 TB von 20.0 TB genutzt (45 %, Budget = ganze Box)$' <<<"$FL"; t $(( $? == 0 )) "ohne Budget: gemessen gegen die ganze Box"
# ---- harte Budget-Grenze (Mock-occ: Quotas als Dateien) – ab 100 % gesperrt, Freigabe unter 98 %
GB=1073741824; G=$T/grenze; mkdir -p "$G/q"; echo "20 GB" > "$G/defq"; NC_GRENZE=$T/etc/nextcloud-grenze.tsv; : > "$NC_LOG"
ORIG_OCC=$(declare -f nc_occ); [ -f "$NC_CONF" ] && cp -p "$NC_CONF" "$T/conf.grenze.bak"
nc_occ() {
    case "$1" in
        config:app:get) [ -f "$G/defq" ] && cat "$G/defq" || return 1 ;;
        config:app:set) printf '%s\n' "${4#--value=}" > "$G/defq" ;;
        config:app:delete) rm -f "$G/defq" ;;
        user:list) cat "$G/list.json" ;;
        user:setting) shift; if [ "$1" = --delete ]; then rm -f "$G/q/$3"; elif [ $# -ge 5 ]; then printf '%s\n' "$5" > "$G/q/$2"; else cat "$G/q/$2" 2>/dev/null; fi ;;
        *) return 0 ;;
    esac
}
glist() {   # glist USED_A USED_B QUOTA_A QUOTA_B → Kontenliste
    printf '{"notfall-admin": {"enabled": true, "quota": "none", "storage": {"used": 5}},\n "a1": {"enabled": true, "quota": "%s", "storage": {"used": %s}},\n "b2": {"enabled": true, "quota": "%s", "storage": {"used": %s}}}\n' "$3" "$1" "$4" "$2" > "$G/list.json"
}
grun() { nc_load; nc_usage_write "$G/list.json"; nc_hb_grenze "$G/list.json"; }
gq() { cat "$G/q/$1" 2>/dev/null || echo ABSENT; }
echo "50 GB" > "$G/q/a1"   # a1: eigene Quota, b2: Standard (nichts gespeichert)
gset() { ( nc_load; NC_HB_BUDGET=$1; NC_HB_GRENZE=$2; nc_save ) >/dev/null 2>&1; }
gset $(( 10 * GB )) ''
glist $(( 5 * GB )) $(( 4 * GB + GB * 9 / 10 )) "50 GB" "20 GB"; ( grun ) >/dev/null 2>&1
[ ! -e "$NC_GRENZE" ]; t $(( $? == 0 )) "Grenze: unter 100 % (9,9 von 10 GB) → keine Sperre"; is "$(gq a1)" "50 GB" "… Quotas unverändert"
glist $(( 6 * GB )) $(( 5 * GB )) "50 GB" "20 GB"; ( grun ) >/dev/null 2>&1
is "$(gq a1)" "6144 MB" "Grenze: ab 100 % → Quota a1 = Belegung (MB)"; is "$(gq b2)" "5120 MB" "… Quota b2 = Belegung"; is "$(gq notfall-admin)" ABSENT "… Notfall-Admin unberührt"
is "$(cat "$G/defq")" "1 MB" "… Standard-Quota (neue Konten) = 1 MB"
grep -qx $'a1\t50 GB\t6144 MB' "$NC_GRENZE" && grep -qx $'b2\t-\t5120 MB' "$NC_GRENZE" && grep -qx $'#default\t20 GB' "$NC_GRENZE" && [ "$(stat -c %a "$NC_GRENZE")" = 600 ]; t $(( $? == 0 )) "… Zustand 0600: ursprüngliche Quotas + Standardwert gemerkt"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["grenze"]=="an" and d["budget_gesperrt"] is True and isinstance(d["budget_gesperrt_seit"],int)' "$NC_STATE"; t $(( $? == 0 )) "… nextcloud.json: grenze an, budget_gesperrt"
grep -q '\[grenze\] Budget voll' "$NC_LOG"; t $(( $? == 0 )) "… Protokolleintrag"
FL=$( nc_load; nc_hb_fill_lines 2>&1 ); grep -q '^rot Harte Grenze: Uploads GESPERRT' <<<"$FL"; t $(( $? == 0 )) "… Status: rot „Uploads GESPERRT“"
# Belegung fällt nur auf 99 % → Hysterese: bleibt gesperrt, Quota wird nachgezogen
glist $(( 5 * GB - GB / 10 )) $(( 5 * GB )) "6144 MB" "5120 MB"; ( grun ) >/dev/null 2>&1
[ -e "$NC_GRENZE" ]; t $(( $? == 0 )) "Hysterese: 99 % → weiter gesperrt"; is "$(gq a1)" "5018 MB" "… Quota nachgezogen (gelöscht)"
# neues Konto während der Sperre, von Hand erhöhte Quota
printf '{"notfall-admin": {"enabled": true, "quota": "none"},\n "a1": {"enabled": true, "quota": "5018 MB", "storage": {"used": %s}},\n "b2": {"enabled": true, "quota": "99 GB", "storage": {"used": %s}},\n "c3": {"enabled": true, "quota": "1 MB", "storage": {"used": 0}}}\n' $(( 5 * GB - GB / 10 )) $(( 5 * GB )) > "$G/list.json"
( grun ) >/dev/null 2>&1
is "$(gq b2)" "5120 MB" "Sperre: von Hand erhöhte Quota wird zurückgesetzt"; grep -q $'^c3\t' "$NC_GRENZE"; t $(( $? == 0 )) "… neues Konto wird mit gesperrt"
# unter 98 % → frei
glist $(( 2 * GB )) $(( 3 * GB )) "5018 MB" "5120 MB"; ( grun ) >/dev/null 2>&1
[ ! -e "$NC_GRENZE" ]; t $(( $? == 0 )) "Freigabe unter 98 % → Zustand gelöscht"; is "$(gq a1)" "50 GB" "… a1: ursprüngliche Quota zurück"; is "$(gq b2)" ABSENT "… b2: Standard (Wert entfernt, --delete)"; is "$(cat "$G/defq")" "20 GB" "… Standard-Quota zurück"
grep -q '\[grenze\] Sperre aufgehoben' "$NC_LOG"; t $(( $? == 0 )) "… Protokolleintrag Aufhebung"
# von Hand geänderte Quota bleibt bei der Freigabe
glist $(( 6 * GB )) $(( 5 * GB )) "50 GB" "20 GB"; ( grun ) >/dev/null 2>&1; echo "7 GB" > "$G/q/b2"
glist $(( 2 * GB )) $(( 3 * GB )) "6144 MB" "7 GB"; ( grun ) >/dev/null 2>&1
is "$(gq b2)" "7 GB" "Freigabe: von Hand geänderte Quota bleibt unberührt"
# Schalter aus hebt die Sperre auf; ohne Budget keine Sperre
glist $(( 6 * GB )) $(( 5 * GB )) "50 GB" "20 GB"; ( grun ) >/dev/null 2>&1; [ -e "$NC_GRENZE" ]; t $(( $? == 0 )) "wieder gesperrt (Vorbereitung)"
( ARGS=(hauptspeicher grenze aus); NC_HB_POS2=aus nc_hb_cmd grenze; ) >/dev/null 2>&1; grep -qx "NC_HB_GRENZE='aus'" "$NC_CONF"; t $(( $? == 0 )) "grenze aus → gespeichert"
[ ! -e "$NC_GRENZE" ]; t $(( $? == 0 )) "… Sperre sofort aufgehoben"
glist $(( 6 * GB )) $(( 5 * GB )) "50 GB" "20 GB"; ( grun ) >/dev/null 2>&1; [ ! -e "$NC_GRENZE" ]; t $(( $? == 0 )) "Schalter aus: keine Sperre trotz 110 %"
( ARGS=(hauptspeicher grenze an); NC_HB_POS2=an nc_hb_cmd grenze ) >/dev/null 2>&1; grep -qx "NC_HB_GRENZE='an'" "$NC_CONF"; t $(( $? == 0 )) "grenze an → gespeichert"
( NC_HB_POS2=vielleicht nc_hb_cmd grenze ) >/dev/null 2>&1; t $(( $? != 0 )) "grenze mit ungültigem Wert → abgelehnt"
( nc_hb_grenze_free "$G/list.json" "Test" ) >/dev/null 2>&1
gset '' ''; glist $(( 60 * GB )) $(( 50 * GB )) "50 GB" "20 GB"; ( grun ) >/dev/null 2>&1; [ ! -e "$NC_GRENZE" ]; t $(( $? == 0 )) "ohne Budget keine Sperre"
eval "$ORIG_OCC"; { [ -f "$T/conf.grenze.bak" ] && cp -p "$T/conf.grenze.bak" "$NC_CONF" || rm -f "$NC_CONF"; }; NC_GRENZE=$T/etc/nextcloud-grenze.tsv

# kein Start ohne Mount
echo 0 > "$ST/mounted"; : > "$OUT"; : > "$ARGV"; ( export STUB_MOUNT_OK=0; nc_install ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "update ohne eingehängte Box → abgebrochen"
has "$OUT" 'DIE Hauptspeicher: Storage Box nicht eingehängt' && ! has "$ARGV" 'compose .* (up|run)'; t $(( $? == 0 )) "… kein Container gestartet"
echo 1 > "$ST/mounted"; mv "$NC_HB_MNT/$NC_HB_MARK" "$T/mark.x"; : > "$OUT"; : > "$ARGV"; ( nc_install ) >/dev/null 2>&1; rc=$?; mv "$T/mark.x" "$NC_HB_MNT/$NC_HB_MARK"
t $(( rc != 0 )) "eingehängt, aber ohne Prüfdatei (falsche Box) → abgebrochen"; ! has "$ARGV" 'compose .* (up|run)'; t $(( $? == 0 )) "… kein Container gestartet"
: > "$OUT"; ( nc_remove ) >/dev/null 2>&1; t $(( $? != 0 )) "remove mit Daten auf der Box → verweigert (erst lokal)"; has "$OUT" 'hauptspeicher lokal'; t $(( $? == 0 )) "… mit Hinweis"
: > "$OUT"; hb storagebox --host=u123456-sub5.your-storagebox.de --user=u123456-sub5 --stdin; t $(( $? != 0 )) "anderer Sub-Account, während die Daten auf der Box liegen → verweigert"
( ARGS=(speicher an --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --stdin); nc_speicher_cmd an ) <<<"$SPW" >/dev/null 2>&1; t $(( $? != 0 )) "externer Speicher mit dem Hauptspeicher-Zugang → abgelehnt"
( alte() { ARGS=(hauptspeicher alte-kopie-loeschen); nc_hb_cmd alte-kopie-loeschen; }; alte ) </dev/null >/dev/null 2>&1; t $(( $? != 0 )) "alte Kopie löschen ohne Terminal → verweigert"; [ -f "$NC_DATA/data/anna/files/notiz.md" ]; t $(( $? == 0 )) "… alte Kopie bleibt"
# Schutz: Box „weg“ (Prüfdatei der Wurzel fehlt) → rsync läuft nie, --delete leert nie die lokale Kopie; Umstellen verweigert; alte Kopie nur, wenn Nextcloud die Box sieht
mv "$NC_HB_MNT/$NC_HB_MARK" "$T/mark.y"; : > "$ARGV"; echo x > "$NC_HB_MNT/ncdata/anna/files/nurbox.txt"
( nc_load; nc_hb_rsync zurueck ) >/dev/null 2>&1; rc=$?; t $(( rc != 0 )) "rsync zurück ohne Prüfdatei der Box → abgebrochen"
[ -f "$NC_DATA/data/anna/files/notiz.md" ] && [ -f "$NC_DATA/data/anna/files/Fotos/urlaub.jpg" ] && [ ! -e "$NC_DATA/data/anna/files/nurbox.txt" ]; t $(( $? == 0 )) "… lokale Kopie unangetastet (rsync lief nie – kein --delete ohne geprüfte Box)"; rm -f "$NC_HB_MNT/ncdata/anna/files/nurbox.txt" "$NC_DATA/data/anna/files/nurbox.txt"
: > "$ARGV"; ( nc_load; nc_hb_switch storagebox ) >/dev/null 2>&1; t $(( $? != 0 )) "Umstellen auf die Box ohne Prüfdatei → verweigert"; ! has "$ARGV" 'compose .* up'; t $(( $? == 0 )) "… kein Start"
mv "$T/mark.y" "$NC_HB_MNT/$NC_HB_MARK"
grep -qx "NC_HAUPTSPEICHER='storagebox'" "$NC_CONF"; t $(( $? == 0 )) "… Stand bleibt storagebox"
echo 0 > "$ST/running"; : > "$OUT"; ( ARGS=(hauptspeicher alte-kopie-loeschen); nc_hb_cmd alte-kopie-loeschen ) </dev/null >/dev/null 2>&1; rc=$?; echo 1 > "$ST/running"
t $(( rc != 0 )) "alte Kopie löschen, wenn Nextcloud die Box nicht sichtbar nutzt → verweigert"; has "$OUT" 'nichts gelöscht'; t $(( $? == 0 )) "… mit Grund"
( printf "NC_HAUPTSPEICHER='storagebox'\nNC_HB_HOST='a b'\nNC_HB_USER='u1-sub1;x'\nNC_HB_SMB='2.0'\nNC_HB_APPDATA='../x'\nNC_HB_ALT='ja'\n" > "$T/hb.conf"; NC_CONF=$T/hb.conf; nc_load; echo "[$NC_HB_HOST][$NC_HB_USER][$NC_HB_SMB][$NC_HB_APPDATA][$NC_HB_ALT]" ) > "$T/hbl.txt" 2>&1
is "$(tail -n 1 "$T/hbl.txt")" "[][][3.1.1][][0]" "nc_load: ungültige Box-Werte aus der Datei verworfen"
( nc_size_parse 9999999T ) >/dev/null; t $(( $? != 0 )) "Budget: zu groß (Überlauf) abgelehnt"
# Änderung auf der Box, dann Rückweg
echo neu > "$NC_HB_MNT/ncdata/anna/files/neu.txt"; rm -f "$NC_HB_MNT/ncdata/anna/files/notiz.md"
: > "$OUT"; : > "$ARGV"; ( ARGS=(hauptspeicher lokal); nc_hb_cmd lokal ) </dev/null >/dev/null 2>&1; rc=$?
is "$rc" "0" "Rückweg Storage Box → lokal $(grep -E '^(DIE|WARN)' "$OUT" | head -3)"
is "$(cat "$NC_DATA/data/anna/files/neu.txt" 2>/dev/null)" "neu" "neue Datei von der Box zurück"
[ ! -e "$NC_DATA/data/anna/files/notiz.md" ] && [ -f "$NC_DATA/data/appdata_ocabc123/preview/1.png" ] && [ ! -e "$NC_DATA/data/$NC_HB_MARK" ]; t $(( $? == 0 )) "auf der Box gelöschte Datei auch lokal weg, Vorschau-Cache unangetastet, keine Prüfdatei lokal"
grep -qx "NC_HAUPTSPEICHER='lokal'" "$NC_CONF" && grep -qF -- "- $NC_DATA/data:/srv/ncdata" "$NC_DIR/docker-compose.yml" && ! grep -q 'BindsTo' "$NC_UNIT_DIR/$NC_UNIT.service" && has "$LOG" "systemctl disable --now $HBU"
t $(( $? == 0 )) "lokal: Compose/Dienst ohne Box, Mount abgeschaltet"
[ -f "$NC_HB_MNT/ncdata/anna/files/neu.txt" ] && has "$ARGV" "-v $NC_DATA/data:/gn-lokal -v $NC_HB_MNT:/gn-box:ro --entrypoint sh app .* --delete .* /gn-box/ncdata/ /gn-lokal/$"; t $(( $? == 0 )) "Box-Daten bleiben als Kopie; Rückweg mit --delete (Box nur lesend)"
has "$ARGV" 'BACKUP' || has "$LOG" 'BACKUP'; t $(( $? == 0 )) "Backup vor dem Rückweg"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["hauptspeicher"]=="lokal" and d["hauptspeicher_eingehaengt"] is None and d["hauptspeicher_alte_kopie"] is False' "$NC_STATE"; t $(( $? == 0 )) "nextcloud.json: hauptspeicher lokal"
grep -qx "NC_HB_USER='u123456-sub4'" "$NC_CONF" && ( ARGS=(speicher an --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --stdin); nc_speicher_cmd an ) <<<"$SPW" >/dev/null 2>&1; t $(( $? != 0 )) "Sub-Account bleibt nach dem Rückweg reserviert (Box-Kopie)"
mkdir -p "$T/boxweg"; find "$NC_HB_MNT" -mindepth 1 -maxdepth 1 -exec mv {} "$T/boxweg/" \;   # ausgehängt: Einhängepunkt leer
: > "$OUT"; : > "$LOG"; : > "$ARGV"; ( export STUB_MOUNT_OK=0; ARGS=(hauptspeicher storagebox --host=u123456-sub4.your-storagebox.de --user=u123456-sub4 --stdin); nc_hb_cmd storagebox ) <<<"$HBPW" >/dev/null 2>&1
t $(( $? != 0 )) "Box lässt sich nicht einhängen → abgebrochen"
has "$OUT" 'DIE Storage Box nicht eingehängt' && has "$LOG" "systemctl disable $HBU" && grep -qx "NC_HAUPTSPEICHER='lokal'" "$NC_CONF" && ! has "$ARGV" 'maintenance:mode --on'; t $(( $? == 0 )) "… Nextcloud unverändert lokal, Mount-Unit wieder aus"
echo 1 > "$ST/running"

# ---- großer Abgleich: Listen über Dateien, nicht über die Umgebung (E2BIG)
python3 -I -c 'import json,sys; print(json.dumps({str(i): {"enabled": True, "backend": "user_oidc"} for i in range(1000, 9000)}))' > "$ST/users.json"
python3 -I -c 'import json,sys; print(json.dumps({"v": 1, "ok": True, "subs": [str(i) for i in range(1000, 9000) if i != 4242]}))' > "$ST/web_subs.json"; : > "$ST/useracts"
( nc_sync auto ) >/dev/null 2>&1; is "$?/$(grep -c '^user:disable' "$ST/useracts")" "0/1" "8000 Konten: Abgleich klappt (Dateien statt Umgebung), genau ein Konto ohne Recht deaktiviert"
rm -f "$NC_SYNC_STATE"

# ---- Push (US-Anbieter) nur bewusst
( ARGS=(push an); nc_push_cmd an ) </dev/null >/dev/null 2>&1; t $(( $? != 0 )) "push an ohne Terminal/--ja → verweigert"
( ARGS=(push an --ja); nc_push_cmd an ) >/dev/null 2>&1 && [ "$(python3 -I "$NCCFG" config:system:get has_internet_connection)" = true ] && grep -qx "NC_PUSH='1'" "$NC_CONF"; t $(( $? == 0 )) "push an --ja → has_internet_connection = true"
( nc_push_cmd aus ) >/dev/null 2>&1 && [ "$(python3 -I "$NCCFG" config:system:get has_internet_connection)" = false ]; t $(( $? == 0 )) "push aus → wieder false"
# App-Store nur als Zeitfenster
G() { python3 -I "$NCCFG" config:system:get "$1"; }
( nc_appstore_cmd status ) 2>&1 | grep -q "App-Store: zu"; t $(( $? == 0 )) "appstore status → zu (Standard)"
( NC_STORE_MIN=2; nc_appstore_cmd an ) >/dev/null 2>&1; t $(( $? != 0 )) "appstore an --minuten=2 → verweigert (5 … 480)"
( NC_STORE_MIN='9;x'; nc_appstore_cmd an ) >/dev/null 2>&1; t $(( $? != 0 )) "appstore an mit kaputten Minuten → verweigert"
( NC_STORE_MIN=30; nc_appstore_cmd an ) >/dev/null 2>&1 && [ "$(G appstoreenabled)" = true ] && [ "$(G has_internet_connection)" = true ] && grep -q "^NC_APPSTORE_BIS='[0-9]*'" "$NC_CONF"; t $(( $? == 0 )) "appstore an → Store + Internet an, Ende gespeichert"
b=$(sed -n "s/^NC_APPSTORE_BIS='\([0-9]*\)'/\1/p" "$NC_CONF"); n=$(date +%s); [ "$b" -gt $((n + 29*60)) ] && [ "$b" -le $((n + 30*60)) ]; t $(( $? == 0 )) "appstore an --minuten=30 → Ende in 30 Minuten"
( nc_load; nc_store_expire ) >/dev/null 2>&1 && [ "$(G appstoreenabled)" = true ]; t $(( $? == 0 )) "offenes Fenster bleibt beim Abgleich offen"
sed -i "s/^NC_APPSTORE_BIS=.*/NC_APPSTORE_BIS='$(( $(date +%s) - 5 ))'/" "$NC_CONF"
( nc_load; nc_store_expire ) >/dev/null 2>&1 && [ "$(G appstoreenabled)" = false ] && [ "$(G has_internet_connection)" = false ] && grep -qx "NC_APPSTORE_BIS='0'" "$NC_CONF"; t $(( $? == 0 )) "abgelaufenes Fenster → Abgleich schließt Store + Internet"
( NC_STORE_MIN=60; nc_appstore_cmd an; nc_appstore_cmd aus ) >/dev/null 2>&1 && [ "$(G appstoreenabled)" = false ] && [ "$(G has_internet_connection)" = false ]; t $(( $? == 0 )) "appstore aus → sofort zu"
( ARGS=(push an --ja); nc_push_cmd an; NC_STORE_MIN=60; nc_appstore_cmd an; nc_appstore_cmd aus ) >/dev/null 2>&1 && [ "$(G has_internet_connection)" = true ] && [ "$(G appstoreenabled)" = false ]; t $(( $? == 0 )) "appstore aus bei Push an → Internet bleibt an"
( nc_push_cmd aus ) >/dev/null 2>&1
sed -i "s/^NC_APPSTORE_BIS=.*/NC_APPSTORE_BIS='x\$(id)'/" "$NC_CONF"; ( nc_load; nc_store_open ); t $(( $? != 0 )) "kaputter Wert in der Konfiguration → Fenster zu"
sed -i "s/^NC_APPSTORE_BIS=.*/NC_APPSTORE_BIS='0'/" "$NC_CONF"
grep -q 'DATEIEN-OHNE-BACKUP-LOESCHEN' "$M" && grep -q 'NC_DATA_BACKUP:-0}" != 1' "$M"; t $(( $? == 0 )) "remove --daten-loeschen ohne Datei-Backup: zusätzlicher Satz im Terminal nötig"

# ---- Protokolle schwärzen Geheimnisse
( nc_logs ) > "$T/logs.txt" 2>&1; ! grep -q 'Geheim12345\|gns_abcdefabcdef' "$T/logs.txt"; t $(( $? == 0 )) "logs: Passwörter/Tokens geschwärzt"

# ---- remove: Daten bleiben; --daten-loeschen nur im Terminal
: > "$OUT"; ( NC_WIPE=1; nc_remove ) </dev/null >/dev/null 2>&1; t $(( $? != 0 )) "remove --daten-loeschen ohne Terminal → verweigert"
[ -d "$NC_DATA/data" ] && [ -f "$NC_CONF" ]; t $(( $? == 0 )) "… nichts gelöscht"
: > "$OUT"; : > "$ARGV"; ( YES=1; nc_remove ) >/dev/null 2>&1; is "$?" "0" "remove --yes"
[ ! -e "$NC_DIR" ] && [ ! -e "$NC_UNIT_DIR/ghostnode-nextcloud.service" ] && [ ! -e "$NC_UNIT_DIR/ghostnode-nextcloud-cron.timer" ] && [ ! -e "$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud.conf" ] && [ ! -e "$CONF_DIR/backup.d/nextcloud.sh" ] && [ ! -e "$NC_STATE" ]
t $(( $? == 0 )) "remove: Dienst, Timer, Compose, nginx, Backup-Hook, Stand weg"
[ -d "$NC_DATA/data" ] && [ -f "$NC_ENV" ] && [ -f "$NC_CONF.entfernt" ] && ! grep -q 'DROP DATABASE' "$ST/sql.log.after" 2>/dev/null && has "$ARGV" "^php $WEB_DIR/tools/nextcloud-oidc\.php remove$"
t $(( $? == 0 )) "remove: Daten, Datenbank, Schlüssel bleiben; OIDC-App auf der Webseite entfernt"

# ---- nach remove: behaltene Daten einer anderen Version werden nie still vom Einstieg des Abbilds upgegradet
printf "<?php\n\$OC_Version = array(35,0,3,1);\n\$OC_VersionString = '35.0.3';\n" > "$NC_DATA/html/version.php"
: > "$OUT"; : > "$ARGV"; ( ARGS=(install); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Neu-Einrichtung über behaltene Daten (35.0.3) mit fester Version 34.0.6 → verweigert"
has "$OUT" 'DIE Hier liegen noch Daten von Nextcloud 35\.0\.3' && ! has "$ARGV" 'compose .* up -d' && [ ! -e "$NC_CONF" ]; t $(( $? == 0 )) "… mit Hinweis, ohne Container zu starten oder die Rolle einzutragen"
# behaltene Daten derselben Version: übernehmen nur mit Prüfung (einziger Admin, MariaDB, unser Benutzer)
printf "<?php\n\$OC_Version = array(34,0,6,1);\n\$OC_VersionString = '34.0.6';\n" > "$NC_DATA/html/version.php"
echo 1 > "$ST/installed"; echo 34.0.6 > "$ST/version"; echo 42 > "$ST/db_tables"; python3 -I "$NCCFG" config:system:set maintenance --type=boolean --value=false
: > "$OUT"; ( STUB_EXTRA_ADMIN=1; export STUB_EXTRA_ADMIN; ARGS=(install); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "behaltene Daten mit weiterem Admin → nicht übernommen"; has "$OUT" '^DIE Behaltene Daten: weitere Admins'; t $(( $? == 0 )) "… mit Hinweis auf --uebernehmen"
grep -q 'DROP' "$ST/sql.log.nach" 2>/dev/null; t $(( $? != 0 )) "… nichts gelöscht"
rm -f "$NC_CONF"; : > "$OUT"; : > "$ST/sql.log"
( ARGS=(install); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
is "$rc" "0" "behaltene Daten (34.0.6, nur Notfall-Admin) → übernommen $(grep 'DIE\|^FAIL Selbst' "$OUT")"
has "$OUT" '^OK Behaltene Nextcloud-Daten übernommen \(34\.0\.6\)' && ! grep -q DROP "$ST/sql.log" && grep -qx "NC_INSTALLED='34.0.6'" "$NC_CONF"; t $(( $? == 0 )) "… ohne Neuinstallation, ohne Löschen"

# ---- ☁️ Werkzeuge für die Zentrale (ghostnode nextcloud werkzeug NAME [WERT …]): nur feste Aufgaben, Werte streng geprüft, Ausgabe gekürzt/geschwärzt
NC_TOOL_JOB=$T/var/lib/ghostnode/nextcloud-werkzeug.json; NC_SYSTEMD_RUN=$T/nosystemd; NC_TOOL_LOCK=$T/nc-werkzeug.lock; NC_TOOL_WSEIT=$T/var/lib/ghostnode/nc-wartung-seit
NC_BK_MARK=$T/var/lib/ghostnode/nc-backup-wartung; mkdir -p "$T/var/lib/ghostnode"
printf '%s\n' 'notfall-admin admin' '42 team' '7 admin,team' 'Anna team' > "$ST/nc_konten"   # Nextcloud-Konten im Stub: Kennung Gruppen
LOGGER=$T/logger.log; : > "$LOGGER"
logger() { echo "logger $*" >> "$LOGGER"; }
SDACTIVE=1; systemctl() { echo "systemctl $*" >> "$LOG"; [ "$1" = is-active ] && return "$SDACTIVE"; return 0; }
cat > "$T/bin/systemd-run" <<'EOS'
#!/bin/sh
echo "systemd-run $*" >> "$ARGV"
exit "${STUB_SDRUN_RC:-0}"
EOS
chmod 755 "$T/bin/systemd-run"; export STUB_OCC_RC STUB_SDRUN_RC
WZ=$T/wz.out
wz() { : > "$OUT"; : > "$ARGV"; ( ARGS=(werkzeug "$@"); cmd_nextcloud ) > "$WZ" 2>&1; }
occ_called() { grep -qF -- "exec -T -u www-data app php occ $1" "$ARGV"; }
occ_count() { grep -c 'app php occ ' "$ARGV"; }
nc_load; sed -i "s/^NC_READY=.*/NC_READY='1'/" "$NC_CONF"; grep -q "^NC_READY=" "$NC_CONF" || echo "NC_READY='1'" >> "$NC_CONF"; echo 1 > "$ST/running"; rm -f "$ST/occ_out"
wz liste; is "$?" "0" "werkzeug liste"; grep -q 'benutzer_info UID' "$WZ" && grep -q 'Nie hier: Passwörter' "$WZ" && [ "$(occ_count)" = 0 ]; t $(( $? == 0 )) "… nennt die Aufgaben und was nie geht, ohne occ"
for c in "status|status" "pruefen|setupchecks" "benutzer|user:list --limit=50 --offset=0" "benutzer 3|user:list --limit=50 --offset=100" "benutzer_info 42|user:info -- 42" \
         "gruppen|group:list" "log|log:tail -- 30" "log 7|log:tail -- 7" "jobs|background-job:list --limit=40" "zweifaktor_status notfall-admin|twofactorauth:state -- notfall-admin" \
         "wartung an|maintenance:mode --on" "wartung aus|maintenance:mode --off" "reparieren|maintenance:repair" "scan 42|files:scan -- 42" "aufraeumen|files:cleanup" \
         "papierkorb 42|trashbin:cleanup -- 42" "versionen 42|versions:cleanup -- 42" "aktivieren 42|user:enable -- 42" "deaktivieren 42|user:disable -- 42" \
         "email 42 anna@mail.example.org|user:setting -- 42 settings email anna@mail.example.org" "quota 42 10GB|user:setting -- 42 files quota 10 GB" \
         "quota 42 none|user:setting -- 42 files quota none" "gruppe_rein 42 team|group:adduser -- team 42" "gruppe_raus 42 team|group:removeuser -- team 42"; do
    in=${c%%|*}; want=${c#*|}
    # shellcheck disable=SC2086
    wz $in; rc=$?; occ_called "$want"; ok1=$?
    t $(( rc == 0 && ok1 == 0 )) "werkzeug $in → occ $want rc=$rc $(tail -c 200 "$OUT") $( [ "$ok1" = 0 ] || grep 'occ' "$ARGV" | head -2 | sed 's/.* occ /occ /')"
done
wz reparieren; ! grep -q 'include-expensive' "$ARGV"; t $(( $? == 0 )) "reparieren ohne „teuer“: ohne --include-expensive"
wz db; occ_called db:add-missing-indices && occ_called db:add-missing-columns && occ_called db:add-missing-primary-keys; t $(( $? == 0 )) "db: Indizes, Spalten, Primärschlüssel"
wz mimetype; occ_called maintenance:mimetype:update-db && occ_called maintenance:mimetype:update-js; t $(( $? == 0 )) "mimetype: Datenbank + JS"
wz zweifaktor_aus 42; for p in totp backup_codes twofactor_webauthn email twofactor_nextcloud_notification; do occ_called "twofactorauth:disable -- 42 $p"; t $(( $? == 0 )) "zweifaktor_aus: Anbieter $p"; done
occ_called "twofactorauth:state -- 42"; t $(( $? == 0 )) "zweifaktor_aus: danach Stand"
: > "$LOGGER"; wz wartung an; wz status; grep -q 'logger -t ghostnode Nextcloud-Werkzeug: wartung an' "$LOGGER" && ! grep -q 'status' "$LOGGER"; t $(( $? == 0 )) "ändernde Aufgaben ins Systemprotokoll, lesende nicht"
# Injektionen + ungültige Werte: abgelehnt, ohne einen einzigen occ-Aufruf
for args in "benutzer_info|a;id" "benutzer_info|--help" "benutzer_info|-h" "benutzer_info|../../etc/passwd" "benutzer_info|a/b" "benutzer_info|Ä" "benutzer_info|ａ" "benutzer_info|\$(id)" \
            "benutzer_info|\`id\`" "benutzer_info|a b" "benutzer_info|" "benutzer_info" "status|x" "user:delete|42" "occ|user:list" "log|51" "log|0" "benutzer|0" "appstore|an|4" "appstore|zu" \
            "wartung|--on" "scan|--all" "email|42|a@b" "email|42|a@b.de;id" "email|42|-x@b.de" "quota|42|10 GB" "quota|42|10gb" "quota|42|10PB" "gruppe_rein|42|admin" "gruppe_rein|42|ADMIN" \
            "gruppe_raus|42|Admin" "gruppe_rein|42|a;b" "zweifaktor_aus|42|totp" "deaktivieren|notfall-admin" "reparieren|--include-expensive"; do
    IFS='|' read -r -a A <<<"$args"; [[ "$args" == *"|" ]] && A+=("")
    [ "$args" = "benutzer_info|a b" ] && A=(benutzer_info a b)
    wz "${A[@]}"; rc=$?
    t $(( rc != 0 && $(occ_count) == 0 )) "abgelehnt ohne occ: werkzeug ${args//|/ } $(head -c 120 "$OUT")"
done
wz benutzer_info $'a\nid'; t $(( $? != 0 && $(occ_count) == 0 )) "abgelehnt: Zeilenumbruch in der Kennung"
has "$OUT" 'Notfall-Admin .* nie über die Werkzeuge deaktiviert' 2>/dev/null || { wz deaktivieren notfall-admin; has "$OUT" 'nie über die Werkzeuge deaktiviert'; }; t $(( $? == 0 )) "Notfall-Admin nie deaktivierbar (mit Grund)"
# App-Store-Fenster: app_update nur offen
wz app_update; t $(( $? != 0 )) "app_update bei geschlossenem App-Store → abgelehnt"; ! occ_called "app:update"; t $(( $? == 0 )) "… ohne occ app:update"
wz app_updates; is "$?" "0" "app_updates bei geschlossenem App-Store → Hinweis"; grep -q 'App-Store ist zu' "$WZ" && ! occ_called app:update; t $(( $? == 0 )) "… ohne Anfrage an den App-Store"
sed -i "/^NC_APPSTORE_BIS=/d" "$NC_CONF"; echo "NC_APPSTORE_BIS='$(( $(date +%s) + 600 ))'" >> "$NC_CONF"
wz app_update; is "$?" "0" "app_update bei offenem App-Store"; occ_called "app:update --all"; t $(( $? == 0 )) "… occ app:update --all"
wz app_updates; occ_called "app:update --all --showonly"; t $(( $? == 0 )) "app_updates bei offenem App-Store: --showonly"
wz appstore aus; is "$?" "0" "appstore aus"; grep -q "^NC_APPSTORE_BIS='0'" "$NC_CONF"; t $(( $? == 0 )) "… Fenster zu"
wz appstore an 90; is "$?" "0" "appstore an 90"; b=$(sed -n "s/^NC_APPSTORE_BIS='\([0-9]*\)'/\1/p" "$NC_CONF"); n=$(date +%s); t $(( b > n + 5300 && b <= n + 5400 )) "… 90 Minuten offen"
wz appstore aus
# Ausgabe: gekürzt, ohne Farb-/Steuerzeichen, Geheimnisse geschwärzt
{ printf '\033[31mrot\033[0m und\001Steuer\n'; echo 'dbpassword: Geheim12345'; echo 'token=abcdef123456 gns_0123456789abcdef'; printf 'L%.0s' {1..500}; echo; for i in $(seq 1 100); do echo "Zeile $i"; done; } > "$ST/occ_out"
wz log 20; rm -f "$ST/occ_out"
! grep -q $'\033' "$WZ" && ! grep -q $'\001' "$WZ" && grep -q '^rot undSteuer$' "$WZ"; t $(( $? == 0 )) "Ausgabe ohne Farb- und Steuerzeichen"
! grep -q 'Geheim12345\|abcdef123456\|0123456789abcdef' "$WZ" && grep -q 'dbpassword: •••' "$WZ"; t $(( $? == 0 )) "Ausgabe: Passwörter/Tokens geschwärzt"
[ "$(wc -l < "$WZ")" -le 59 ] && grep -q '^… gekürzt: 58 von 104 Zeilen' "$WZ" && [ "$(awk '{ if (length($0) > m) m = length($0) } END { print m }' "$WZ")" -le 303 ]; t $(( $? == 0 )) "Ausgabe: höchstens 58 Zeilen à 300 Zeichen + Hinweis ($(wc -l < "$WZ") Zeilen)"
STUB_OCC_RC=3; wz aufraeumen; rc=$?; STUB_OCC_RC=0; is "$rc" "3" "Rückgabe von occ kommt durch"
# Apps + externer Speicher: kurze Liste, ohne Zugangsdaten
printf '{"enabled":{"files":"2.0","user_oidc":"8.13.0"},"disabled":{"weather_status":"1.0","survey_client":"1.0"}}' > "$ST/occ_out"; wz apps; rm -f "$ST/occ_out"
grep -q '^Aktiv (2):' "$WZ" && grep -q '^  user_oidc 8.13.0' "$WZ" && grep -q '^Aus (2):' "$WZ" && grep -q 'survey_client, weather_status' "$WZ"; t $(( $? == 0 )) "apps: aktive mit Version, abgeschaltete als Namen"
printf '[{"mount_id":9,"mount_point":"/Storage Box","storage":"\\\\OCA\\\\Files_External\\\\Lib\\\\Storage\\\\SFTP","authentication_type":"password::password","configuration":{"host":"u1-sub3.example","user":"u1-sub3","password":"SFTPGEHEIM99"},"applicable_users":[],"applicable_groups":["admin"]}]' > "$ST/fe.list"
wz extern; grep -q '^#9  /Storage Box  (SFTP, password) – Gruppe admin$' "$WZ" && ! grep -q 'SFTPGEHEIM99\|u1-sub3' "$WZ"; t $(( $? == 0 )) "extern: Nummer, Ordner, Art, für wen – nie Zugangsdaten $(head -c 200 "$WZ")"
rm -f "$ST/fe.list"
# lange Läufe: im Hintergrund (systemd-run), Stand in $NC_TOOL_JOB
mkdir -p "$NC_SYSTEMD_RUN"; rm -f "$NC_TOOL_JOB"
wz scan alle; is "$?" "0" "scan alle startet im Hintergrund"
grep -q "^systemd-run --unit=ghostnode-nc-werkzeug --collect --quiet -p RuntimeMaxSec=21600 --setenv=GN_NCT_BG=1 -- bash .* nextcloud werkzeug scan alle$" "$ARGV" && ! occ_called "files:scan"; t $(( $? == 0 )) "… systemd-run mit festem Namen, kein Scan im Auftrag selbst"
[ ! -e "$NC_TOOL_JOB" ]; t $(( $? == 0 )) "G3: Auftrag schreibt keinen Stand – „läuft“ schreibt erst der Lauf selbst (kein Rennen mit seinem „ok“)"
SDACTIVE=0; wz papierkorb alle; rc=$?; SDACTIVE=1; t $(( rc != 0 )) "zweiter Hintergrund-Lauf, solange einer läuft → abgelehnt"; ! grep -q systemd-run "$ARGV"; t $(( $? == 0 )) "… nichts gestartet"
STUB_SDRUN_RC=1; wz versionen alle; rc=$?; STUB_SDRUN_RC=0; t $(( rc != 0 )) "systemd-run schlägt fehl → Fehler"; grep -q '"state": "Fehler"' "$NC_TOOL_JOB"; t $(( $? == 0 )) "… Stand „Fehler“"
echo "Scan fertig password=Geheim987654" > "$ST/occ_out"
( GN_NCT_BG=1; export GN_NCT_BG; wz scan alle ); occ_called "files:scan --all" && ! grep -q systemd-run "$ARGV"; t $(( $? == 0 )) "Hintergrund-Lauf selbst: files:scan --all, kein neues systemd-run"
python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); assert j["state"]=="ok" and "Scan fertig" in j["out"] and "Geheim987654" not in j["out"]' "$NC_TOOL_JOB" 2>/dev/null; t $(( $? == 0 )) "… Stand „ok“ mit geschwärzter Ausgabe"
[ "$(stat -c %a "$NC_TOOL_JOB")" = 640 ] && [ -z "$(find "$(dirname "$NC_TOOL_JOB")" -name '.nc-werkzeug.*')" ]; t $(( $? == 0 )) "… Stand 0640, atomar geschrieben (keine Reste)"
STUB_OCC_RC=1; ( GN_NCT_BG=1; export GN_NCT_BG; wz reparieren teuer ); STUB_OCC_RC=0; occ_called "maintenance:repair --include-expensive"; t $(( $? == 0 )) "reparieren teuer: --include-expensive"
grep -q '"state": "Fehler"' "$NC_TOOL_JOB"; t $(( $? == 0 )) "… Fehler im Stand"
rm -f "$ST/occ_out"; rmdir "$NC_SYSTEMD_RUN"
wz versionen alle; occ_called "versions:cleanup" && ! grep -q systemd-run "$ARGV" && grep -q '"state": "ok"' "$NC_TOOL_JOB"; t $(( $? == 0 )) "ohne systemd: lange Aufgabe hier im Vordergrund, Stand ok"
wz papierkorb alle; occ_called "trashbin:cleanup --all-users"; t $(( $? == 0 )) "papierkorb alle: --all-users"
wz hintergrund; grep -q '^Hintergrund: ok' "$WZ"; t $(( $? == 0 )) "hintergrund: zeigt den letzten Stand"
# nicht bereit / läuft nicht
echo 0 > "$ST/running"; wz status; rc=$?; echo 1 > "$ST/running"; t $(( rc != 0 )) "Container läuft nicht → abgelehnt"; has "$OUT" 'Nextcloud läuft nicht'; t $(( $? == 0 )) "… mit Hinweis"
sed -i "s/^NC_READY=.*/NC_READY='0'/" "$NC_CONF"; wz status; rc=$?; sed -i "s/^NC_READY=.*/NC_READY='1'/" "$NC_CONF"; t $(( rc != 0 && $(occ_count) == 0 )) "Einrichtung nicht fertig → abgelehnt"
grep -q 'occ maintenance:mode 2>/dev/null | grep -q "currently enabled"' <<<"$(nc_backup_hook_text)"; t $(( $? == 0 )) "Backup-Hook: beendet keine Wartung, die schon vorher an war (z. B. von den Werkzeugen)"
# ---- Sicherheitsprüfung (M1–M3, G1–G5): echte Kennung, geschützte Konten, RootAdmin-Merkmal, Sperren, Abbruch, Wartungs-Marke, Freigabe-Links
# M1: NOTFALL-ADMIN – schon vor jedem occ-Aufruf abgelehnt, in jeder Schreibweise
for x in NOTFALL-ADMIN Notfall-Admin notfall-ADMIN; do wz deaktivieren "$x"; rc=$?; t $(( rc != 0 && $(occ_count) == 0 )) "NOTFALL-ADMIN: deaktivieren $x → abgelehnt ohne occ"; done
has "$OUT" 'nie über die Werkzeuge deaktiviert'; t $(( $? == 0 )) "… mit Grund"
# echte Kennung laut occ user:info (Nextcloud sucht ohne Groß-/Kleinschreibung) geht an occ – nicht die Eingabe
wz aktivieren anna; occ_called "user:enable -- Anna" && ! occ_called "user:enable -- anna"; t $(( $? == 0 )) "M1: echte Kennung (Anna statt anna) geht an occ"
wz quota ANNA 5GB; occ_called "user:setting -- Anna files quota 5 GB"; t $(( $? == 0 )) "M1: auch bei quota (ANNA → Anna)"
wz email unbekannt a@mail.example.org; rc=$?; t $(( rc != 0 )) "M1: unbekanntes Konto → abgelehnt"; ! occ_called "user:setting"; t $(( $? == 0 )) "… nichts geändert"
STUB_UINFO_RAW='{"user_id":"jemand-anders","groups":[]}'; export STUB_UINFO_RAW; wz aktivieren 42; rc=$?; unset STUB_UINFO_RAW
t $(( rc != 0 )) "M1: Nextcloud meldet ein anderes Konto → abgelehnt"; ! occ_called "user:enable"; t $(( $? == 0 )) "… nichts geändert"
STUB_UINFO_RAW='kaputt'; export STUB_UINFO_RAW; wz deaktivieren 42; rc=$?; unset STUB_UINFO_RAW; t $(( rc != 0 )) "M1: unlesbare Antwort von user:info → abgelehnt"; ! occ_called "user:disable"; t $(( $? == 0 )) "… nichts geändert"
STUB_UINFO_RAW='{"user_id":"notfall-admin","groups":["admin"]}'; export STUB_UINFO_RAW
printf '%s\n' 'notfall-admin admin' '42 team' '7 admin,team' 'Anna team' 'nfa team' > "$ST/nc_konten"
wz deaktivieren nfa; rc=$?; unset STUB_UINFO_RAW; t $(( rc != 0 )) "M1: Kennung, hinter der Nextcloud den Notfall-Admin meldet → nie deaktiviert"; ! occ_called "user:disable"; t $(( $? == 0 )) "… kein user:disable"
# M2: Konten der Nextcloud-Gruppe admin (+ Notfall-Admin) aus der Zentrale nur mit RootAdmin-Merkmal; aus dem root-Terminal immer
web() { ( GN_NCT_VON=web; export GN_NCT_VON; [ "${1:-}" = su ] && { GN_NCT_SU=1; export GN_NCT_SU; }; shift; wz "$@" ); }
for c in "aktivieren 7|user:enable" "deaktivieren 7|user:disable" "gruppe_raus 7 team|group:removeuser" "email 7 x@mail.example.org|user:setting" "quota 7 1GB|user:setting" \
         "zweifaktor_aus 7|twofactorauth:disable" "aktivieren NOTFALL-ADMIN|user:enable" "email notfall-admin x@mail.example.org|user:setting" "papierkorb 7|trashbin:cleanup" "versionen 7|versions:cleanup"; do
    in=${c%%|*}; o=${c#*|}
    # shellcheck disable=SC2086
    web - $in; rc=$?; ! occ_called "$o"; t $(( rc != 0 && $? == 0 )) "M2: Zentrale ohne RootAdmin: $in (Gruppe admin) → abgelehnt, kein $o"
done
has "$OUT" 'Gruppe admin\) – das dürfen nur RootAdmins'; t $(( $? == 0 )) "… mit Grund"
web su quota 7 1GB; occ_called "user:setting -- 7 files quota 1 GB"; t $(( $? == 0 )) "M2: Zentrale mit RootAdmin-Merkmal (vom Agent geprüft): Admin-Konto geht"
wz quota 7 1GB; occ_called "user:setting -- 7 files quota 1 GB"; t $(( $? == 0 )) "M2: root-Terminal: Admin-Konto geht"
( GN_NCT_SU=1; export GN_NCT_SU; GN_NCT_VON=web; export GN_NCT_VON; GN_NCT_SU=0 wz quota 7 1GB ); ! occ_called "user:setting"; t $(( $? == 0 )) "M2: Merkmal zählt nur als genau 1"
web - quota 42 1GB; occ_called "user:setting -- 42 files quota 1 GB"; t $(( $? == 0 )) "M2: Zentrale ohne RootAdmin: gewöhnliches Konto geht"
web - gruppe_raus 42 team; occ_called "group:removeuser -- team 42"; t $(( $? == 0 )) "M2: gruppe_raus gewöhnliches Konto geht"
for in in "gruppe_rein 42 team" "log" "log 5" "zweifaktor_aus 42" "scan alle" "papierkorb alle" "versionen alle"; do
    # shellcheck disable=SC2086
    web - $in; rc=$?; t $(( rc != 0 && $(occ_count) == 0 )) "M2/M3/G2: Zentrale ohne RootAdmin: $in → nur RootAdmins, ohne occ"
done
web su gruppe_rein 42 team; occ_called "group:adduser -- team 42"; t $(( $? == 0 )) "gruppe_rein: RootAdmin geht"
web su log 5; occ_called "log:tail -- 5"; t $(( $? == 0 )) "log: RootAdmin geht"
# M2: lost_password_link bleibt „disabled“ – eine neue E-Mail-Adresse führt nie zu einem Passwort-Reset per Mail
wz email 42 neu@mail.example.org; python3 -I "$NCCFG" config:system:get lost_password_link > "$T/lpl" 2>/dev/null
is "$(cat "$T/lpl")" "disabled" "M2: lost_password_link bleibt disabled (auch nach email)"
! grep -q 'config:system' <<<"$(declare -f nc_tool_cmd)"; t $(( $? == 0 )) "M2: Werkzeuge ändern nie config:system (Einstellungen setzt nur die Einrichtung)"
# G2: Freigabe-Links /s/<Token> und /index.php/s/<Token> geschwärzt
printf '%s\n' 'Freigabe https://cloud.example.org/s/AbCdEf123456 und /index.php/s/ZyXw98765 kurz /s/ab' > "$ST/occ_out"; web su log 5; rm -f "$ST/occ_out"
! grep -q 'AbCdEf123456\|ZyXw98765' "$WZ" && grep -q '/s/••• und /index.php/s/•••' "$WZ"; t $(( $? == 0 )) "G2: Freigabe-Links geschwärzt ($(head -c 160 "$WZ"))"
printf '%s\n' '{"url":"https:\/\/cloud.example.org\/s\/AbCdEf123456"}' > "$ST/occ_out"; web su log 5; rm -f "$ST/occ_out"
! grep -q 'AbCdEf123456' "$WZ"; t $(( $? == 0 )) "N4: Freigabe-Links in JSON-Schreibweise geschwärzt ($(head -c 160 "$WZ"))"
# G1 + Anzeige: wartung an/aus über die Werkzeuge
: > "$NC_BK_MARK"; wz wartung an; [ -s "$NC_TOOL_WSEIT" ] && [ ! -e "$NC_BK_MARK" ]; t $(( $? == 0 )) "wartung an: Zeitpunkt für „Wartung an seit …“, Backup-Marke weg (Wartung gehört den Werkzeugen)"
wz wartung aus; [ ! -e "$NC_TOOL_WSEIT" ]; t $(( $? == 0 )) "wartung aus: Zeitpunkt weg"
grep -A2 'nc_dc run --rm --no-deps -T -u www-data app php occ maintenance:mode --off' <<<"$(declare -f nc_upgrade nc_rollback_apply 2>/dev/null; sed -n '/^nc_upgrade()/,/^}/p; /maintenance:mode --off || { warn/,+1p' "$HERE/../../server/module/61-nextcloud.sh")" | grep -q 'rm -f "$NC_TOOL_WSEIT"'
t $(( $? == 0 )) "Update/Rücknahme schalten die Wartung aus → Anzeige weg"
# G1: Backup-Hook mit Marke
H=$(nc_backup_hook_text); printf '%s\n' "$H" > "$T/hook2.sh"; mkdir -p "$T/w"; hook() { ( W=$T/w; ST=$ST; export ST; . "$T/hook2.sh" ) >/dev/null 2>&1; }
mm() { python3 -I "$NCCFG" config:system:get maintenance 2>/dev/null; }
python3 -I "$NCCFG" config:system:set maintenance --type=boolean --value=false; rm -f "$NC_BK_MARK"; : > "$ARGV"
hook; is "$(mm)" "false" "G1: Backup: Wartung nur während des Dumps"; [ ! -e "$NC_BK_MARK" ] && grep -q 'maintenance:mode --on' "$ARGV" && grep -q 'maintenance:mode --off' "$ARGV"; t $(( $? == 0 )) "… Marke danach gelöscht"
python3 -I "$NCCFG" config:system:set maintenance --type=boolean --value=true; : > "$ARGV"
hook; is "$(mm)" "true" "G1: Wartung war schon an (ohne Marke, z. B. Werkzeuge) → bleibt an"; ! grep -q 'maintenance:mode --off' "$ARGV"; t $(( $? == 0 )) "… kein --off"
: > "$NC_BK_MARK"; hook; is "$(mm)" "false" "G1: Marke eines abgebrochenen Backups → dieses Backup beendet die Wartung"; [ ! -e "$NC_BK_MARK" ]; t $(( $? == 0 )) "… Marke weg"
grep -q '^    NC_BK_MARK=.*/nc-backup-wartung; NC_BK_MM=0$' "$T/hook2.sh" && grep -q ': > "$NC_BK_MARK"; if .* occ maintenance:mode --on ' "$T/hook2.sh"; t $(( $? == 0 )) "G1: Marke vor maintenance:mode --on"
# M3: lesende Werkzeuge + hintergrund/status ohne globale Sperre, ändernde mit
if ! declare -F gn_lock_readonly >/dev/null; then eval "$(sed -n '/^gn_lock_readonly() {/,/^}/p' "$HERE/../../server/lib/30-sperre.sh")"; fi
ro() { ( CMD=nextcloud; ARGS=("$@"); unset GN_NCT_BG; gn_lock_readonly ); }
bad=''; for a in "werkzeug" "werkzeug liste" "werkzeug hintergrund" "werkzeug status" "werkzeug benutzer_info 42" "werkzeug log 5" "werkzeug extern" "werkzeug appstore status" "status"; do
    # shellcheck disable=SC2086
    ro $a || bad="$bad|$a"; done
t $(( ${#bad} == 0 )) "M3: lesende Werkzeuge ohne globale Sperre$bad"
bad=''; for a in "werkzeug wartung an" "werkzeug appstore an" "werkzeug quota 42 1GB" "werkzeug scan alle" "werkzeug deaktivieren 42" "install" "update"; do
    # shellcheck disable=SC2086
    ro $a && bad="$bad|$a"; done
t $(( ${#bad} == 0 )) "M3: ändernde Werkzeuge mit globaler Sperre$bad"
( CMD=nextcloud; ARGS=(werkzeug scan alle); GN_NCT_BG=1; gn_lock_readonly ); t $(( $? == 0 )) "M3: Hintergrund-Lauf hält nie die globale Sperre (eigene: $NC_TOOL_LOCK)"
# M3: eigene Sperre der langen Läufe
mkdir -p "$NC_SYSTEMD_RUN"; rm -f "$NC_TOOL_JOB"
( exec 9>>"$NC_TOOL_LOCK"; flock 9; command sleep 3 ) & lp=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do flock -n "$NC_TOOL_LOCK" true 2>/dev/null || break; command sleep 0.1; done
wz scan alle; rc=$?; ! grep -q systemd-run "$ARGV"; t $(( rc != 0 && $? == 0 )) "M3: eigene Sperre belegt → kein zweiter Hintergrund-Lauf"
kill "$lp" 2>/dev/null; wait "$lp" 2>/dev/null
rmdir "$NC_SYSTEMD_RUN"
# M3: Abbruch (systemctl stop → SIGTERM) → Endstand statt ewig „läuft“
rm -f "$NC_TOOL_JOB"; : > "$ARGV"
( export GN_NCT_BG=1 STUB_OCC_SLEEP=1; ARGS=(werkzeug scan alle); cmd_nextcloud ) > "$WZ" 2>&1 & bp=$!
for _ in $(seq 1 40); do grep -q '"läuft"' "$NC_TOOL_JOB" 2>/dev/null && break; command sleep 0.1; done
grep -q '"läuft"' "$NC_TOOL_JOB" 2>/dev/null; t $(( $? == 0 )) "M3: der Lauf selbst schreibt „läuft“"
kill -TERM "$bp"; wait "$bp"; rc=$?
python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); assert j["state"]=="Fehler" and "abgebrochen" in j["msg"], j' "$NC_TOOL_JOB" 2>/dev/null; t $(( $? == 0 && rc == 143 )) "M3: SIGTERM → Stand „Fehler – abgebrochen“ (rc=$rc)"
# „läuft“ ohne aktive Einheit (SIGKILL, Stromausfall) → abgebrochen
python3 -I -c 'import json,sys,time; json.dump({"state":"läuft","msg":"scan alle","time":int(time.time()),"out":""}, open(sys.argv[1],"w"))' "$NC_TOOL_JOB"
SDACTIVE=1; wz hintergrund; grep -q '^Hintergrund: abgebrochen' "$WZ"; t $(( $? == 0 )) "M3: „läuft“ ohne aktive Einheit → „abgebrochen“"
SDACTIVE=0; ( systemctl() { [ "$1" = is-active ] && { echo active; return 0; }; return 0; }; wz hintergrund ); grep -q '^Hintergrund: läuft' "$WZ"; SDACTIVE=1; t $(( $? == 0 )) "… mit aktiver Einheit bleibt „läuft“"
# G5: appstore status liest (kein Systemprotokoll), appstore an/aus ändern
: > "$LOGGER"; wz appstore status; ! grep -q appstore "$LOGGER"; t $(( $? == 0 )) "G5: appstore status = lesen (nicht im Systemprotokoll)"
wz appstore aus; grep -q 'Nextcloud-Werkzeug: appstore aus' "$LOGGER"; t $(( $? == 0 )) "G5: appstore aus = ändern (im Systemprotokoll)"
# Agent: gleiche Liste, gleiche Prüfungen
root_agent_body > "$T/agent_body.py"; { echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
cat > "$T/agent_nct.py" <<'PYT'
import sys, json, importlib.util
T = sys.argv[1]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
def sa(arg):
    r = a.special_action('nc_tool', arg)
    return 'NONE' if r is None else ('ERR' if r[0][0] == 'sh' else ' '.join(r[0][1:]) + ' t=%d' % r[1])
good = ['status', 'benutzer 2', 'benutzer_info 42', 'log 50', 'wartung an', 'reparieren teuer', 'scan alle', 'scan 42', 'email 42 a.b@x.example', 'quota 42 10GB', 'quota 42 none',
        'gruppe_rein 42 team', 'zweifaktor_aus 42', 'appstore an 480', 'papierkorb alle', 'hintergrund']
bad = ['', 'status x', ' status', 'status ', 'occ user:list', 'user:delete 42', 'benutzer_info a;id', 'benutzer_info --help', 'benutzer_info ../x', 'benutzer_info Ä', 'benutzer_info ａ',
       'benutzer_info a\nid', 'benutzer_info a\x00b', 'benutzer_info $(id)', 'log 51', 'appstore an 4', 'email 42 a@b', 'email 42 a..b@x.de', 'quota 42 10 GB', 'quota 42 10gb', 'gruppe_rein 42 admin',
       'gruppe_rein 42 ADMIN', 'wartung --on', 'scan --all', 'benutzer_info  42', 'benutzer_info ' + 'a' * 65, 'zweifaktor_aus 42 totp']
for g in good: print('G|%s|%s' % (g, sa(g)))
print('BAD', sum(1 for b in bad if sa(b) != 'ERR'), len(bad))
print('SU', a.su_only('nc_tool', 'zweifaktor_aus 42'), a.su_only('nc_tool', 'papierkorb alle'), a.su_only('nc_tool', 'versionen alle'), a.su_only('nc_tool', 'papierkorb 42'), a.su_only('nc_tool', 'wartung an'), a.su_only('nc_tool', 'kaputt;x'))
print('RE', bool(__import__('re').fullmatch(r'[a-z0-9_]{2,20}(:[a-z0-9-]{2,40})?', 'nc_tool')))
print('JOB', json.dumps(a.nct_job({'state': 'ok', 'msg': 'm' * 300, 'time': 5, 'out': 'x password=Geheim12345 y'}), sort_keys=True))
print('JOB2', a.nct_job({'state': 'x;rm'}), a.nct_job('kaputt'), json.dumps(a.nct_job({'state': 'läuft', 'time': True})['time']))
print('SU2', a.su_only('nc_tool', 'log'), a.su_only('nc_tool', 'log 5'), a.su_only('nc_tool', 'gruppe_rein 42 team'), a.su_only('nc_tool', 'scan alle'), a.su_only('nc_tool', 'scan 42'), a.su_only('nc_tool', 'gruppe_raus 42 team'))
print('NFA', sa('deaktivieren notfall-admin'), sa('deaktivieren NOTFALL-ADMIN'), sa('deaktivieren Notfall-Admin'), sa('scan ALLE'), sa('papierkorb Alle'))
print('JOB3', a.nct_job({'state': 'läuft', 'msg': 'x', 'time': 1}, False)['state'], a.nct_job({'state': 'läuft', 'msg': 'x', 'time': 1}, True)['state'], a.nct_job({'state': 'läuft', 'msg': 'x', 'time': 1})['state'])
print('MASK', a.nct_mask('https://c.example/s/AbCdEf123456 /index.php/s/ZyXw98765 password=Geheim12345'))
print('MASKJOB', a.nct_job({'state': 'ok', 'out': 'link /s/AbCdEf123456'})['out'])
a.superuser_ok = lambda by: (by == 'chefin', '')
print('ENV', ' '.join(a.nct_env(['bash', '/x'], 'chefin')), '|', ' '.join(a.nct_env(['bash', '/x'], 'admin2')))
a.approvers = lambda: ('an', {'f': '/x'})
print('ENVFG', ' '.join(a.nct_env(['bash', '/x'], 'chefin')), '|', ' '.join(a.nct_env(['bash', '/x'], 'chefin', 'Gerät ok')))
print('MASKJ', a.nct_mask('{"u":"https:\\/\\/c.example\\/s\\/AbCdEf123456"}'))
import os, time as _t
a.S = T + '/agstate'; os.makedirs(a.S, exist_ok=True)
w0 = a.nct_wartung_seit(); open(a.S + '/nc-backup-wartung', 'w').close(); w1 = a.nct_wartung_seit()
open(a.S + '/nc-wartung-seit', 'w').write('1765000000\n'); w2 = a.nct_wartung_seit(); open(a.S + '/nc-wartung-seit', 'w').write('x;1'); w3 = a.nct_wartung_seit()
print('WS', w0, w1[1], abs(w1[0] - _t.time()) < 60, w2, w3[1])
print('CLAUDE', a.claude_job_allowed('nc_tool', 'status', 'x', None, '0123456789abcdef')[0] if hasattr(a, 'claude_job_allowed') else 'fehlt')
PYT
python3 "$T/agent_nct.py" "$T" > "$T/agent_nct.log" 2>&1
g() { grep -F "G|$1|" "$T/agent_nct.log" | cut -d'|' -f3; }
is "$(g 'benutzer_info 42')" "/x nextcloud werkzeug benutzer_info 42 t=120" "Agent: benutzer_info → Root-Script mit einzelnen Werten $(head -c 300 "$T/agent_nct.log")"
is "$(g 'scan alle')" "/x nextcloud werkzeug scan alle t=3600" "Agent: scan alle"
is "$(g 'email 42 a.b@x.example')" "/x nextcloud werkzeug email 42 a.b@x.example t=120" "Agent: email"
is "$(grep -c '^G|.*|ERR$' "$T/agent_nct.log")" "0" "Agent: alle gültigen Formen angenommen"
grep -q '^BAD 0 27$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: Injektionen/ungültige Werte abgelehnt ($(grep '^BAD' "$T/agent_nct.log"))"
grep -q '^SU True True True False False True$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: nur RootAdmins – 2FA aus, Papierkorb/Versionen aller Konten (unbekannt → ja)"
grep -q '^RE True$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: Auftragsname passt zur Prüfung in requests()"
J=$(sed -n 's/^JOB //p' "$T/agent_nct.log"); python3 -c 'import json,sys; j=json.loads(sys.argv[1]); assert len(j["msg"])==200 and j["time"]==5 and "Geheim12345" not in j["out"]' "$J" 2>/dev/null; t $(( $? == 0 )) "Agent: Hintergrund-Stand begrenzt + geschwärzt"
grep -q '^JOB2 None None 0$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: ungültiger Stand verworfen"
grep -q '^SU2 True True True True False False$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: nur RootAdmins auch Protokoll, gruppe_rein, scan alle – nicht scan/gruppe_raus eines Kontos"
grep -q '^NFA ERR ERR ERR ERR ERR$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: NOTFALL-ADMIN nie deaktivieren, „ALLE“ nie als Kennung ($(grep '^NFA' "$T/agent_nct.log"))"
grep -q '^JOB3 abgebrochen läuft läuft$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: „läuft“ ohne aktive Einheit → abgebrochen"
grep -q '^MASK https://c.example/s/••• /index.php/s/••• password=•••$' "$T/agent_nct.log" && grep -q '^MASKJOB link /s/•••$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: Freigabe-Links + Geheimnisse geschwärzt ($(grep '^MASK ' "$T/agent_nct.log"))"
grep -q '^ENV env -u GN_NCT_SU -u GN_NCT_BG GN_NCT_VON=web GN_NCT_SU=1 bash /x | env -u GN_NCT_SU -u GN_NCT_BG GN_NCT_VON=web bash /x$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: Herkunft immer, RootAdmin-Merkmal nur nach eigener Prüfung, geerbte Merkmale entfernt (N3)"
grep -q '^ENVFG env -u GN_NCT_SU -u GN_NCT_BG GN_NCT_VON=web bash /x | env -u GN_NCT_SU -u GN_NCT_BG GN_NCT_VON=web GN_NCT_SU=1 bash /x$' "$T/agent_nct.log"; t $(( $? == 0 )) "N1: mit Freigabe-Geräten RootAdmin-Merkmal nur nach bestätigter Freigabe ($(grep '^ENVFG' "$T/agent_nct.log"))"
grep -q '^MASKJ .*s\\/•••' "$T/agent_nct.log" && ! grep -q 'AbCdEf123456' <(grep '^MASKJ' "$T/agent_nct.log"); t $(( $? == 0 )) "N4: Freigabe-Links in JSON-Schreibweise geschwärzt ($(grep '^MASKJ' "$T/agent_nct.log"))"
grep -q '^WS (None, None) backup True (1765000000, .werkzeuge.) backup$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: Wartung an seit … (Werkzeuge vor Backup-Marke, kaputte Datei ignoriert) ($(grep '^WS' "$T/agent_nct.log"))"
grep -q "if act == 'nc_tool': cmd = nct_env(cmd, by, fgnote)" "$HERE/../../server/libexec/ghostnode-agent.py" && grep -q "if act == 'nc_tool': o = nct_mask(o)" "$HERE/../../server/libexec/ghostnode-agent.py"; t $(( $? == 0 )) "Agent: requests() reicht Merkmal durch und schwärzt Freigabe-Links"
grep -q '^CLAUDE False$' "$T/agent_nct.log"; t $(( $? == 0 )) "Agent: Claude-Konnektor darf nc_tool nie (nicht in seiner festen Liste)"
grep -q "n\['job'\] = nct_job(json.load(open(S + '/nextcloud-werkzeug.json')), active('ghostnode-nc-werkzeug'))" "$HERE/../../server/libexec/ghostnode-agent.py" \
  && grep -q "n\['wartung_seit'\], n\['wartung_von'\] = nct_wartung_seit()" "$HERE/../../server/libexec/ghostnode-agent.py"; t $(( $? == 0 )) "Agent: status.json → nextcloud.job (mit laufender Einheit) + Wartung an seit"

# ---- Einbindung in ghostnode-root.sh, Agent, Webseite
E=$HERE/../../server/ghostnode-root.sh
grep -q '^gn_modul_ok 61-nextcloud.sh && \. "\$GN_MOD_DIR/61-nextcloud.sh"   # gn-nextcloud$' "$E"; t $(( $? == 0 )) "Modul geladen"
grep -q '^    nextcloud|nc) \[ -f "\$CONF" \] || die .*cmd_nextcloud ;;' "$E"; t $(( $? == 0 )) "Befehl ghostnode nextcloud in der Verteilung"
grep -q '^        if nc_installed; then ( nc_install ) || warn ' "$E"; t $(( $? == 0 )) "ghostnode update hält Nextcloud aktuell (eigene Subshell)"
grep -q 'nc_installed; then nc_check; fi' "$HERE/../../server/module/28-check.sh"; t $(( $? == 0 )) "ghostnode check prüft Nextcloud"
out=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$E" hilfe 2>/dev/null); grep -q '  nextcloud \[status|install' <<<"$out" && grep -q 'speicher \[status|an --host=H --user=U' <<<"$out"; t $(( $? == 0 )) "Hilfe nennt nextcloud"
grep -q 'compgen -W "status install update remove logs occ werkzeug sso speicher hauptspeicher sync push office aufbewahrung"' "$E" && grep -q '= office \]; then COMPREPLY=.*an aus ersatz umziehen auto status pruefen' "$E"; t $(( $? == 0 )) "Tab-Vervollständigung für nextcloud"
AG=$HERE/../../server/libexec/ghostnode-agent.py
grep -q "if n.get('hauptspeicher') == 'storagebox' and re.fullmatch" "$AG" && grep -q "l.split()\[2\] == 'cifs' for l in open('/proc/self/mounts')" "$AG"; t $(( $? == 0 )) "Agent: Hauptspeicher eingehängt live aus /proc/self/mounts (nie ein Zugriff auf die Freigabe)"
grep -q "rc, o = sh(\['df', '-PB1', hp\], 15)" "$AG" && grep -q "u = json.load(open(S + '/nextcloud-nutzung.json'))" "$AG"; t $(( $? == 0 )) "Agent: Füllstand der Box live (df mit Zeitgrenze, nur wenn eingehängt) + Nutzung/Quotas"
grep -q "S + '/nextcloud.json'" "$AG" && grep -q "'postfix', 'rspamd', 'ghostnode-nextcloud']" "$AG" && grep -q "label=com.docker.compose.project=ghostnode-nextcloud" "$AG"; t $(( $? == 0 )) "Agent: Stand für die Zentrale + Dienst in der Liste"
grep -q "'cloud.access'" "$HERE/../../inc/core/site.php" && grep -q "'nextcloud' => \[OIDC_NEXTCLOUD_NAME, 'nextcloud_oidc_client', 'cloud.access'\]" "$HERE/../../inc/modules/oidc.php"; t $(( $? == 0 )) "Webseite: Recht cloud.access + Dienst-App „nextcloud“"
grep -q "/apps/user_oidc/code" "$HERE/../nextcloud-oidc.php"; t $(( $? == 0 )) "tools/nextcloud-oidc.php: Weiterleitung /apps/user_oidc/code"
[ "$(grep -iE 'nsfw|adult|🔞' "$HERE/../../server/module/61-nextcloud.sh" | grep -vc 'Nie 18+')" = 0 ]; t $(( $? == 0 )) "Modul ohne NSFW-/🔞-Bezug (außer dem Hinweis „Nie 18+“)"

echo
echo "nextcloud_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
