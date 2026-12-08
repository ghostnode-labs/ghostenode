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
NC_UNIT_DIR=$T/systemd; NC_NGINX_DIR=$T/nginx; NC_LE_LIVE=$T/le; NC_BACKUP_BIN=$T/sbin/ghostnode-backup; NC_DB_SOCK=$T/run/mysqld/mysqld.sock
NC_WAIT=5; NC_WAIT_UP=6; ST=$T/st
mkdir -p "$NC_UNIT_DIR" "$T/sbin" "$T/bin" "$T/web/tools" "$(dirname "$NC_STATE")" "$(dirname "$NC_DB_SOCK")" "$ST"
python3 -I -c 'import socket,sys; s=socket.socket(socket.AF_UNIX); s.bind(sys.argv[1])' "$NC_DB_SOCK"
eval "$(sed -n '/^NC_VERSION=/p; /^NC_IMAGE=/p; /^NC_KV_IMAGE=/p; /^NC_OIDC_APP_VERSION=/p; /^NC_OIDC_APP_URL=/p; /^NC_OIDC_APP_SHA256=/p; /^save_kv() {/,/^}/p; /^run_backup() {/,/^}/p' "$RSRC")"
eval "$(root_block nextcloud)"
declare -F nc_install nc_upgrade nc_rollback nc_snapshot nc_compose_yml nc_nginx_conf nc_unit_text nc_cron_timer_text nc_backup_hook_text nc_sso nc_sso_cmd nc_speicher_cmd nc_remove nc_status cmd_nextcloud >/dev/null
t $(( $? == 0 )) "gn-nextcloud-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"; ARGV=$T/argv.log; : > "$ARGV"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
chown() { echo "chown $*" >> "$LOG"; }
install() { local a=() s=''; for x in "$@"; do if [ -n "$s" ]; then s=''; continue; fi; case "$x" in -o|-g) s=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }
svc() { echo "svc $*" >> "$LOG"; }; need_port() { echo "need_port $*" >> "$LOG"; }; pel_docker() { echo "pel_docker" >> "$LOG"; }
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
echo "docker $*" >> "$ARGV"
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
for a in "$@"; do case "$a" in OC_PASS) echo "OC_PASS=${OC_PASS:-}" >> "$S/env" ;; GN_NC_OIDC) echo "GN_NC_OIDC=${GN_NC_OIDC:-}" >> "$S/env" ;; esac; done
case "$sub" in
    pull) exit "${STUB_PULL_RC:-0}" ;;
    up) img=$(sed -n '/^  app:/,/^  redis:/s/^    image: //p' "$f"); v=$(sed -E 's/.*nextcloud:([0-9.]+)-apache@.*/\1/' <<<"$img")
        echo "$img" > "$S/image"
        if [ "$(rd installed 0)" = 1 ] && [ "$(rd version x)" != "$v" ]; then
            [ "${STUB_UPGRADE_FAIL:-0}" = 1 ] && { echo 0 > "$S/running"; exit 0; }   # Einstieg bricht beim Upgrade ab → Container aus
            echo "$v" > "$S/version"; echo "$v" >> "$S/upgrades"
        fi
        [ "$(rd installed 0)" = 1 ] || echo "$v" > "$S/version"
        echo 1 > "$S/running"; exit 0 ;;
    stop|down) echo 0 > "$S/running"; exit 0 ;;
    ps) [ "$(rd running 0)" = 1 ] && printf 'app\nredis\n'; exit 0 ;;
    logs) echo "app | db password=Geheim12345 token gns_abcdefabcdef"; exit 0 ;;
    run|exec)
        [ "$sub" = exec ] && [ "$(rd running 0)" != 1 ] && exit 1
        case "$*" in
            *config:import*) n=$(find "$S" -name 'import.*' | wc -l); cat > "$S/import.$n.json"; python3 -I "$NCCFG" import "$S/import.$n.json" || exit 1; exit "${STUB_IMPORT_RC:-0}" ;;
            *files_external:import*) cat > "$S/fe.json"; [ "${STUB_FE_OK:-1}" = 1 ] && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); print(json.dumps([{"mount_id": 9, "mount_point": d[0]["mount_point"], "storage": "SFTP"}]))' "$S/fe.json" > "$S/fe.list"; exit 0 ;;
            *cron.php*) exit 0 ;;
            *ATTR_INIT_COMMAND*) echo 1002; exit 0 ;;
            *file_get_contents*) [ "${STUB_HAIRPIN:-1}" = 1 ] && printf '{"issuer":"https://example.org","authorization_endpoint":"https://example.org/oauth/authorize"}'; exit 0 ;;
        esac
        cmd=''; prev=''; rest=(); for a in "$@"; do if [ -n "$cmd" ]; then rest+=("$a"); elif [ "$prev" = occ ]; then cmd=$a; fi; prev=$a; done
        case "$cmd" in
            config:system:set|config:system:get|config:system:delete) python3 -I "$NCCFG" "$cmd" "${rest[@]}"; exit $? ;;
            user_oidc:provider) if [ "${#rest[@]}" -gt 0 ]; then echo "${rest[0]}" > "$S/provider"; else cat "$S/provider" 2>/dev/null; fi ;;
            user:list) cat "$S/users.json" 2>/dev/null || echo '{}' ;;
            user:disable|user:enable) echo "$cmd ${rest[0]}" >> "$S/useracts"
                python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d[sys.argv[2]]["enabled"]=(sys.argv[3]=="user:enable"); json.dump(d,open(f,"w"))' "$S/users.json" "${rest[0]}" "$cmd" ;;
            user:auth-tokens:delete) echo "tokens ${rest[*]}" >> "$S/useracts" ;;
            status) v=$(rd version 0); printf '{"installed":%s,"version":"%s.1","versionstring":"%s","maintenance":%s,"needsDbUpgrade":false}\n' \
                        "$([ "$(rd installed 0)" = 1 ] && echo true || echo false)" "$v" "$v" "$([ "$(rd mm 0)" = 1 ] && echo true || echo false)" ;;
            maintenance:install) echo 1 > "$S/installed"; python3 -I "$NCCFG" init; exit "${STUB_INSTALL_RC:-0}" ;;
            maintenance:mode) case "$*" in *--on*) echo 1 > "$S/mm" ;; *--off*) echo 0 > "$S/mm" ;; esac ;;
            files_external:list) cat "$S/fe.list" 2>/dev/null || echo '[]' ;;
        esac
        exit 0 ;;
esac
exit 0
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
          "dbtype": "mysql", "dbuser": "oc_admin", "dbpassword": "wegwerf", "trusted_domains": {"0": "localhost"}}); sys.exit(0)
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
if [ -t 0 ]; then :; else cat >> "$ST/sql.log"; fi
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
    *status.php*) v=$(cat "$ST/version" 2>/dev/null); printf '{"installed":true,"maintenance":false,"needsDbUpgrade":false,"versionstring":"%s"}' "$v" ;;
    *caldav*) printf '301' ;;
esac
exit 0
EOF
chmod 755 "$T/bin/"*; PATH="$T/bin:$PATH"; export ARGV ST NCCFG NCCFG_FILE STUB_FE_OK STUB_HAIRPIN STUB_IMPORT_REPLACE STUB_IMG_RC STUB_PULL_RC STUB_UPGRADE_FAIL STUB_INSTALL_RC STUB_IMPORT_RC STUB_MYSQL_RC STUB_BK_RC STUB_CURL_RC FAKE_TGZ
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
Y=$(nc_compose_yml)
grep -qF "      - '127.0.0.1:18120:80'" <<<"$Y" && ! grep -q '0\.0\.0\.0' <<<"$Y"; t $(( $? == 0 )) "Compose: Port nur 127.0.0.1:18120"
grep -qF "    image: $NC_IMAGE" <<<"$Y" && grep -qF "    image: $NC_KV_IMAGE" <<<"$Y"; t $(( $? == 0 )) "Compose: feste Abbilder (Tag + Digest)"
grep -qF "      - $NC_DATA/html:/var/www/html" <<<"$Y" && grep -qF "      - $NC_DATA/data:/srv/ncdata" <<<"$Y" && grep -qF "      - $T/run/mysqld:/run/mysqld:ro" <<<"$Y"
t $(( $? == 0 )) "Compose: Code + Daten getrennt (Daten nie im Web-Ordner), MariaDB-Socket nur lesbar"
grep -qF "        - subnet: $NC_SUBNET" <<<"$Y" && grep -qF "          gateway: $NC_GW" <<<"$Y" && grep -q 'internal: true' <<<"$Y" && grep -qF "APACHE_DISABLE_REWRITE_IP: '1'" <<<"$Y"
t $(( $? == 0 )) "Compose: festes Netz (ein vertrauter Proxy), Valkey nur intern, Apache schreibt die IP nicht um"
grep -qF "PHP_UPLOAD_LIMIT: '16G'" <<<"$Y" && grep -qF "APACHE_BODY_LIMIT: '0'" <<<"$Y" && grep -qF "REDIS_HOST: nc-redis" <<<"$Y"; t $(( $? == 0 )) "Compose: Uploads bis 16G, Valkey als Cache"
! grep -qiE 'password|secret|gns_|MYSQL_' <<<"$Y"; t $(( $? == 0 )) "Compose: keine Geheimnisse"
grep -qF '      - "example.org:host-gateway"' <<<"$Y"; t $(( $? == 0 )) "Compose: Webseite über den Host erreichbar (extra_hosts host-gateway, kein Hairpin-NAT)"
( DOMAIN='bad domain;x'; nc_compose_yml ) | grep -q 'extra_hosts'; t $(( $? != 0 )) "Compose: ungültige Domain → kein extra_hosts"
U=$(nc_unit_text); grep -qxF "ExecStart=/usr/bin/docker compose -p ghostnode-nextcloud -f $NC_DIR/docker-compose.yml up -d --remove-orphans" <<<"$U" && grep -qxF 'Requires=docker.service' <<<"$U"
t $(( $? == 0 )) "Unit: Compose-Projekt ghostnode-nextcloud"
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
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( ARGS=(install); cmd_nextcloud ) > "$T/screen1.txt" 2>&1; rc=$?
is "$rc" "0" "install läuft durch $(grep "DIE\|^FAIL Selbst" "$OUT")"
is "$(cat "$ST/installed")/$(cat "$ST/version")" "1/34.0.6" "Nextcloud 34.0.6 über occ maintenance:install eingerichtet"
DBPW=$(sed -n "s/^NC_DB_PASS='\(.*\)'$/\1/p" "$NC_ENV"); ADPW=$(sed -n "s/^NC_ADMIN_PASS='\(.*\)'$/\1/p" "$NC_ENV")
[[ "$DBPW" =~ ^[A-Za-z0-9]{40}$ ]] && [[ "$ADPW" =~ ^[A-Za-z0-9]{32}$ ]] && [ "$(stat -c %a "$NC_ENV")" = 600 ]; t $(( $? == 0 )) "nextcloud.env 0600: zufälliges Datenbank- + Admin-Passwort"
grep -q 'CREATE DATABASE IF NOT EXISTS `nextcloud` CHARACTER SET utf8mb4' "$ST/sql.log" && grep -q "GRANT ALL PRIVILEGES ON \`nextcloud\`.\* TO 'nextcloud'@'localhost';" "$ST/sql.log"
t $(( $? == 0 )) "eigene Datenbank + eigener Benutzer (nur localhost, nur diese Datenbank)"
is "$(grep "^ALTER USER 'nextcloud'@'localhost'" "$ST/sql.log" | tail -1)" "ALTER USER 'nextcloud'@'localhost' IDENTIFIED BY '$DBPW';" "am Ende gilt das echte Datenbank-Passwort"
has "$ARGV" "occ maintenance:install -n --database mysql --database-name nextcloud --database-host localhost:/run/mysqld/mysqld.sock --database-user nextcloud .* --admin-user notfall-admin .* --data-dir /srv/ncdata$"
t $(( $? == 0 )) "Installation: MariaDB über den Socket, Notfall-Admin, Datenordner außerhalb des Web-Ordners"
! grep -qF "$DBPW" "$ARGV" && ! grep -qF "$ADPW" "$ARGV"; t $(( $? == 0 )) "echte Passwörter nie in argv (nur Wegwerf-Passwörter bei der Installation)"
grep -qx "OC_PASS=$ADPW" "$ST/env" && has "$ARGV" "exec -T -e OC_PASS -u www-data app php occ user:resetpassword --password-from-env notfall-admin$"; t $(( $? == 0 )) "Admin-Passwort über die Umgebung (OC_PASS) gesetzt"
python3 -I -c 'import json,sys,glob
d=[json.load(open(f)) for f in sorted(glob.glob(sys.argv[1]+"/import.*.json"))]
assert any(x["system"].get("dbpassword")==sys.argv[2] and x["system"].get("dbuser")=="nextcloud" for x in d)' "$ST" "$DBPW"; t $(( $? == 0 )) "Datenbank-Passwort über stdin → config:import"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["dbpassword"]==sys.argv[2] and d["instanceid"]=="ocabc123" and d["secret"]=="geheimgeheim"' "$NCCFG_FILE" "$DBPW" && [ ! -e "$NCCFG_FILE.gn-vorher" ]
t $(( $? == 0 )) "config.php: Passwort gesetzt, Grundwerte (instanceid, secret) unverändert, keine Sicherungskopie übrig"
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
for a in nextcloud_announcements updatenotification survey_client lookup_server_connector weather_status app_api; do has "$ARGV" "occ app:disable $a$"; t $(( $? == 0 )) "App mit Verbindungen nach außen aus: $a"; done
has "$ARGV" 'occ background:cron$'; t $(( $? == 0 )) "Hintergrundjobs auf Cron gestellt"
[ -f "$NC_DATA/html/custom_apps/user_oidc/appinfo/info.xml" ] && has "$ARGV" 'occ app:enable user_oidc$' && has "$ARGV" "^curl .*--proto =https .*$NC_OIDC_APP_URL$"
t $(( $? == 0 )) "user_oidc aus dem festen Release-Archiv (SHA-256 geprüft) eingespielt + eingeschaltet"
has "$ARGV" "^php $WEB_DIR/tools/nextcloud-oidc\.php ensure --url=https://cloud\.example\.org --rotate$" && has "$ARGV" "^runuser -u ghostnode -- php "; t $(( $? == 0 )) "OIDC-App über tools/nextcloud-oidc.php als Benutzer der Webseite"
grep -qx "NC_OIDC_SECRET='$SECRET'" "$NC_ENV" && grep -qx "NC_OIDC_CLIENT_ID='$CID'" "$NC_ENV"; t $(( $? == 0 )) "nextcloud.env: client_id + Geheimnis"
grep -qx "GN_NC_OIDC=$SECRET" "$ST/env" && has "$ARGV" "occ user_oidc:provider ghostnode --clientid=$CID --clientsecret-env=GN_NC_OIDC --discoveryuri=https://example.org/\.well-known/openid-configuration "
t $(( $? == 0 )) "Anbieter „ghostnode“ in user_oidc – Geheimnis nur über die Umgebung (--clientsecret-env)"
has "$ARGV" '--unique-uid=0 --mapping-uid=sub --mapping-display-name=preferred_username --mapping-email=email --mapping-avatar=picture --group-provisioning=0 --check-bearer=0 --bearer-provisioning=0'
t $(( $? == 0 )) "Kennung = OIDC-sub (feste Konto-Nummer), Anzeige = GhostNode-Name, keine Gruppen (kein Admin über die Anmeldung)"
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
[ -s "$W/nextcloud-datenbank.sql.gz" ] && tar -tzf "$W/nextcloud-einstellungen.tar.gz" | grep -q '^config/config.php$' && [ ! -e "$W/nextcloud-daten.tar.gz" ] && [ "$(cat "$ST/mm")" = 0 ]
t $(( $? == 0 )) "Backup: Datenbank + config, ohne Datenordner, Wartungsmodus danach wieder aus"

# ---- zweiter Lauf: idempotent
cp "$NC_ENV" "$T/env.1"; : > "$OUT"; : > "$LOG"; : > "$ARGV"
( ARGS=(update); cmd_nextcloud ) > "$T/screen2.txt" 2>&1; is "$?" "0" "zweiter Lauf (update, gleiche Version)"
! has "$ARGV" 'maintenance:install' && ! has "$ARGV" 'ensure .*--rotate' && cmp -s "$NC_ENV" "$T/env.1" && ! has "$LOG" '^BACKUP$'; t $(( $? == 0 )) "idempotent: keine neue Installation, kein neues Geheimnis, kein Backup ohne Versionswechsel"
! grep -qF "$ADPW" "$T/screen2.txt" && ! has "$ARGV" '^curl .*user_oidc'; t $(( $? == 0 )) "zweiter Lauf: Admin-Passwort nicht erneut gezeigt, user_oidc nicht erneut geladen"

# ---- config:import, das config.php ersetzen würde: Grundwerte fehlen → Datei zurück, Fehler
cp "$NCCFG_FILE" "$T/cfg.vorher"
( STUB_IMPORT_REPLACE=1; export STUB_IMPORT_REPLACE; printf '{"system": {"mail_smtppassword": "x123"}}' | nc_cfg_secret mail_smtppassword ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "config:import mit unerwarteter Wirkung → Fehler"
cmp -s "$NCCFG_FILE" "$T/cfg.vorher" && [ ! -e "$NCCFG_FILE.gn-vorher" ]; t $(( $? == 0 )) "… config.php byte-gleich zurückgesetzt"
( printf '{"system": {"mail_smtppassword": "x123"}}' | nc_cfg_secret mail_smtppassword ) >/dev/null 2>&1; t $(( $? == 0 )) "config:import, das zusammenführt → angenommen"
cp "$T/cfg.vorher" "$NCCFG_FILE"

# ---- Selbsttest schlägt laut fehl (Container erreicht die Webseite nicht)
: > "$OUT"; ( STUB_HAIRPIN=0; export STUB_HAIRPIN; ARGS=(update); cmd_nextcloud ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Selbsttest: Webseite aus dem Container nicht erreichbar → update meldet Fehler"
has "$OUT" '^FAIL Selbsttest: Container erreicht https://example.org/.well-known/openid-configuration nicht' && has "$OUT" '^DIE Nextcloud-Selbsttest fehlgeschlagen'; t $(( $? == 0 )) "… mit Grund"
has "$OUT" '^OK Selbsttest: trusted_domains = cloud.example.org' && has "$OUT" '^OK Selbsttest: Anbieter „ghostnode“' && has "$OUT" '^OK Selbsttest: https://cloud.example.org/status.php über nginx'
t $(( $? == 0 )) "Selbsttest prüft trusted_domains, user_oidc-Anbieter und status.php über nginx"

# ---- Zugangs-Abgleich (Recht cloud.access → Nextcloud-Konten)
echo '{"12":{"enabled":true,"backend":"OIDC"},"13":{"enabled":true,"backend":"OIDC"},"99":{"enabled":false,"backend":"OIDC"},"notfall-admin":{"enabled":true,"backend":"Database"},"alice":{"enabled":true,"backend":"Database"}}' > "$ST/users.json"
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
has "$LOG" '^BACKUP$' && [ -s "$NC_DATA/rollback/db.sql.gz" ] && tar -tzf "$NC_DATA/rollback/html.tar.gz" | grep -q '^html/marke$'; t $(( $? == 0 )) "vorher: ghostnode-backup + Sicherungspunkt (Datenbank + Code/config)"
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
[ -d "$NC_DATA/html.fehler" ] && grep -q 'DROP DATABASE IF EXISTS `nextcloud`; CREATE DATABASE `nextcloud`' "$ST/sql.log" && grep -q '^-- dump 35.0.3' "$ST/sql.log"
t $(( $? == 0 )) "Datenbank aus dem Dump vor dem Update neu eingespielt; Fehlversuch bleibt zur Ansicht"
grep -qx "NC_INSTALLED='35.0.3'" "$NC_CONF" && grep -qxF "NC_IMAGE_RUN='$NEW_IMG'" "$NC_CONF" && is "$(cat "$ST/mm")" "0" "Wartungsmodus nach der Rücknahme aus"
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
has "$ARGV" 'occ app:enable files_external$' && grep -qx "NC_SPEICHER='1'" "$NC_CONF"; t $(( $? == 0 )) "files_external eingeschaltet, Stand gemerkt"
echo '[{"mount_id":7,"mount_point":"/Storage Box"},{"mount_id":8,"mount_point":"/Anderes"}]' > "$ST/fe.list"
: > "$ARGV"; ( nc_speicher_cmd aus ) >/dev/null 2>&1; has "$ARGV" 'occ files_external:delete --yes 7$' && ! has "$ARGV" 'files_external:delete --yes 8' && grep -qx "NC_SPEICHER='0'" "$NC_CONF"
t $(( $? == 0 )) "speicher aus: nur unser Mount entfernt"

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

# ---- Einbindung in ghostnode-root.sh, Agent, Webseite
E=$HERE/../../server/ghostnode-root.sh
grep -q '^gn_modul_ok 61-nextcloud.sh && \. "\$GN_MOD_DIR/61-nextcloud.sh"   # gn-nextcloud$' "$E"; t $(( $? == 0 )) "Modul geladen"
grep -q '^    nextcloud|nc) \[ -f "\$CONF" \] || die .*cmd_nextcloud ;;' "$E"; t $(( $? == 0 )) "Befehl ghostnode nextcloud in der Verteilung"
grep -q '^        if nc_installed; then ( nc_install ) || warn ' "$E"; t $(( $? == 0 )) "ghostnode update hält Nextcloud aktuell (eigene Subshell)"
grep -q 'nc_installed; then nc_check; fi' "$HERE/../../server/module/28-check.sh"; t $(( $? == 0 )) "ghostnode check prüft Nextcloud"
out=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$E" hilfe 2>/dev/null); grep -q '  nextcloud \[status|install' <<<"$out" && grep -q 'speicher \[status|an --host=H --user=U' <<<"$out"; t $(( $? == 0 )) "Hilfe nennt nextcloud"
grep -q 'compgen -W "status install update remove logs occ sso speicher sync"' "$E"; t $(( $? == 0 )) "Tab-Vervollständigung für nextcloud"
AG=$HERE/../../server/libexec/ghostnode-agent.py
grep -q "S + '/nextcloud.json'" "$AG" && grep -q "'postfix', 'rspamd', 'ghostnode-nextcloud']" "$AG" && grep -q "label=com.docker.compose.project=ghostnode-nextcloud" "$AG"; t $(( $? == 0 )) "Agent: Stand für die Zentrale + Dienst in der Liste"
grep -q "'cloud.access'" "$HERE/../../inc/core/site.php" && grep -q "'nextcloud' => \[OIDC_NEXTCLOUD_NAME, 'nextcloud_oidc_client', 'cloud.access'\]" "$HERE/../../inc/modules/oidc.php"; t $(( $? == 0 )) "Webseite: Recht cloud.access + Dienst-App „nextcloud“"
grep -q "/apps/user_oidc/code" "$HERE/../nextcloud-oidc.php"; t $(( $? == 0 )) "tools/nextcloud-oidc.php: Weiterleitung /apps/user_oidc/code"
[ "$(grep -iE 'nsfw|adult|🔞' "$HERE/../../server/module/61-nextcloud.sh" | grep -vc 'Nie 18+')" = 0 ]; t $(( $? == 0 )) "Modul ohne NSFW-/🔞-Bezug (außer dem Hinweis „Nie 18+“)"

echo
echo "nextcloud_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
