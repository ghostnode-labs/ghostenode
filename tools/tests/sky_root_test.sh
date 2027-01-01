#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111,SC2329   # Variablen/Attrappen werden von eval-geladenen Funktionen benutzt; „…“ ist Absicht
# Tests für GhostSky (Block „gn-sky“) – nur mit Attrappen: docker/systemctl/runuser/curl/certbot/nginx sind Platzhalter, alle Pfade liegen
# in einem Wegwerf-Ordner; kein Netz, kein /etc, nie echte Konten. Ist ein nginx installiert, prüft Teil N die erzeugten Sperren zusätzlich
# mit einem echten, nur lokalen nginx (eigene Ports, Wegwerf-Zertifikat, Attrappen-Dienst).   bash tools/tests/sky_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); SRV_PID=''; NGX_PID=''
trap '[ -z "$SRV_PID" ] || kill "$SRV_PID" 2>/dev/null; [ -z "$NGX_PID" ] || kill "$NGX_PID" 2>/dev/null; rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR/backup.d"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
SKY_DIR=$T/opt/sky; SKY_DATA=$T/var/ghostnode-sky; SKY_UNIT_DIR=$T/systemd; SKY_NGINX_DIR=$T/nginx
SKY_LE_LIVE=$T/le; SKY_ACME=$T/acme; SKY_TTY=$T/tty; SKY_WAIT=3
mkdir -p "$SKY_UNIT_DIR" "$T/opt" "$T/var"
APP_USER=ghostnode; DOMAIN=example.org; HAS_SYSTEMD=1; FRONT=nginx; NO_TLS=0; LE_EMAIL=x@example.invalid; ARGS=(); FAILS=0
GN_MOD_DIR=$HERE/../../server/module
eval "$(root_block sky | grep -E '^SKY_(VERSION|DIGEST|IMAGE_REPO|PORT|USER|UNIT|PROJECT|NAME|UPLOAD_MB|RESERVIERT|NACHLAUF)=')"
eval "$(root_block sky)"
eval "$(root_func rand)"
declare -F cmd_sky sky_install sky_nginx_conf sky_remove sky_konto >/dev/null; t $(( $? == 0 )) "gn-sky-Block gefunden"

OUT=$T/out.log; LOG=$T/cmd.log; BODIES=$T/bodies.log; AUTH=$T/auth.log; : > "$OUT"; : > "$LOG"; : > "$BODIES"; : > "$AUTH"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; FAILS=$((FAILS + 1)); }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }; svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }
need_port() { echo "need_port $*" >> "$LOG"; }; is_active() { return 0; }; systemctl() { echo "systemctl $*" >> "$LOG"; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }; sleep() { :; }; apt-get() { echo "apt-get $*" >> "$LOG"; }
mstdn_docker() { echo "mstdn_docker" >> "$LOG"; }
# shellcheck disable=SC2053
NODNS=''
# shellcheck disable=SC2053
dns_ok() { echo "dns_ok $1" >> "$LOG"; case "$NODNS" in '') return 0 ;; all) return 1 ;; *) [[ "$1" != $NODNS ]] ;; esac; }   # NODNS ist ein Muster
dpkg() { echo amd64; }; df() { printf 'F B U Available\nx 1 1 %s\n' "${FREE_KB:-99999999}"; }
id() { case "$1" in -u) echo 997 ;; -g) echo 996 ;; esac; }
nginx() { [ "${NGINX_BAD:-0}" = 0 ]; }
certbot() {
    echo "certbot $*" >> "$LOG"; local d=''
    case "$1" in
        certonly) while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && d=$2; shift; done
            [ "${CERT_FAIL:-}" != "$d" ] || return 1
            mkdir -p "$SKY_LE_LIVE/$d"; echo x > "$SKY_LE_LIVE/$d/fullchain.pem"; echo x > "$SKY_LE_LIVE/$d/privkey.pem" ;;
        delete) while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && d=$2; shift; done; rm -rf "${SKY_LE_LIVE:?}/${d:?}" ;;
    esac
}
openssl() {   # nur „x509 … subjectAltName“ wird nachgestellt (die Zertifikate sind Attrappen), alles andere ist echt
    case "$1" in x509) local a p=''; for a in "$@"; do [[ "$a" == */fullchain.pem ]] && p=${a%/fullchain.pem}; done; echo "    DNS:${p##*/}" ;; *) command openssl "$@" ;; esac
}
docker() {
    echo "docker $*" >> "$LOG"
    case "$*" in
        pull*) [ "${PULL_FAIL:-0}" = 0 ] ;;
        *" up "*) if [ -n "${BAD_IMAGE:-}" ] && grep -qF "$BAD_IMAGE" "$SKY_DIR/docker-compose.yml"; then echo down > "$T/health"; echo kaputt > "$SKY_DATA/account.sqlite"; rm -f "$SKY_DATA"/account.sqlite-*; else echo up > "$T/health"; fi ;;
        *" down"*) echo down > "$T/health" ;;
        *" stop") [ "${STOP_FAIL:-0}" = 0 ] || return 1; echo down > "$T/health" ;;
    esac
}
runuser() { local u=$2; shift 3; echo "runuser $u $*" >> "$LOG"; "$@"; }
DID1=did:plc:aaaaaaaaaaaaaaaaaaaaaaaa; DID2=did:plc:bbbbbbbbbbbbbbbbbbbbbbbb
curl() {   # Attrappe für den lokalen PDS: Argumente ins Protokoll, Zugang und Körper getrennt
    local o='' w='' cfg='' url='' m=GET body='' a resp='' code=200
    echo "curl $*" >> "$LOG"
    while [ $# -gt 0 ]; do
        case "$1" in
            -o) o=$2; shift ;; -w) w=$2; shift ;; --config) cfg=$2; shift ;; -X) m=$2; shift ;; -m|-H|--resolve) shift ;;
            --data-binary) body=$(cat); shift ;; -*) ;; *) url=$1 ;;
        esac
        shift
    done
    [ -z "$cfg" ] || cat "$cfg" >> "$AUTH"
    [ -z "$body" ] || echo "${url##*/} $body" >> "$BODIES"
    case "$url" in
        https://*/.well-known/atproto-did) h=${url#https://}; h=${h%%/*}
            if [ -f "$T/wk/$h" ]; then resp=$(cat "$T/wk/$h")$'\n'; code=${WK_CODE:-200}; else code=404; resp=$'\n'; fi ;;
        https://*) code=${EXT_CODE:-403}; [ -z "${EXT_OPEN:-}" ] || [[ "$url" != *"$EXT_OPEN"* ]] || code=200 ;;
        */com.atproto.identity.resolveHandle\?*) if d=$(awk -v h="${url##*handle=}" '$1==h {print $2}' "$T/resolve" 2>/dev/null) && [ -n "$d" ]; then resp="{\"did\":\"$d\"}"; else code=400; resp='{"error":"HandleNotFound"}'; fi ;;
        */_health) [ "$(cat "$T/health" 2>/dev/null)" = up ] && resp='{"version":"0.4.0"}' ;;
        */com.atproto.server.createInviteCode) resp='{"code":"sky-example-org-abcde-fghij"}' ;;
        */com.atproto.server.createAccount)
            case "$body" in
                *'"handle":"spaet.'*) echo "spaet.sky.example.org ${NEXT_DID:-$DID1}" >> "$T/resolve"; code=000 ;;
                *'"handle":"weg.'*) code=000 ;;
                *'"handle":"team.'*) code=400; resp='{"error":"HandleNotAvailable","message":"Reserved handle"}' ;;
                *'"handle":"voll.'*) code=400; resp='{"error":"HandleNotAvailable","message":"Handle already taken"}' ;;
                *) resp="{\"handle\":\"x\",\"did\":\"${NEXT_DID:-$DID1}\",\"accessJwt\":\"GEHEIMJWT\"}" ;;
            esac ;;
        */com.atproto.admin.updateAccountHandle) code=${HANDLE_CODE:-200}
            cp "$SKY_NGINX_DIR/sites-available/ghostnode-sky.conf" "$T/conf.beim" 2>/dev/null
            if [ "$code" = 200 ]; then printf '%s\n' "$body" | sed -n 's/.*"did":"\([^"]*\)","handle":"\([^"]*\)".*/\1 \2/p' >> "$T/handles"; else resp='{"error":"InvalidRequest"}'; fi
            [ -z "${HANDLE_LOST:-}" ] || code=000 ;;
        */com.atproto.admin.getAccountInfo\?did=*) h=$(awk -v d="${url##*did=}" '$1==d {h=$2} END {print h}' "$T/handles" 2>/dev/null)
            # LATE: die nächsten N Abfragen nach einer Änderung zeigen noch den vorigen Handle
            if [ -s "$T/late" ] && [ "$(cat "$T/late")" -gt 0 ] && grep -q updateAccountHandle "$BODIES"; then
                echo $(( $(cat "$T/late") - 1 )) > "$T/late"; h=$(awk -v d="${url##*did=}" '$1==d {v=h; h=$2} END {print v}' "$T/handles"); fi
            if [ -n "${PDS_MAIL+x}" ]; then resp="{\"handle\":\"x.sky.example.org\",\"email\":\"$PDS_MAIL\"}"
            elif [ -n "${INFO_FAIL:-}" ] || [ -z "$h" ]; then code=000; else resp="{\"handle\":\"$h\"}"; fi ;;
        */com.atproto.server.requestPasswordReset) code=${RESET_CODE:-200} ;;
        */com.atproto.admin.*) code=${ADMIN_CODE:-200}; [ -z "${FAIL_NSID:-}" ] || [[ "$url" != *"$FAIL_NSID" ]] || code=500 ;;
    esac
    if [ -n "$o" ] && [ "$o" != /dev/null ]; then printf '%s' "$resp" > "$o"; elif [ -z "$o" ]; then printf '%s' "$resp"; fi
    [ -z "$w" ] || printf '%s' "$code"
}
TABLES="app_password account_device authorized_client authorization_request token refresh_token email_token"
mkdb() {   # account.sqlite wie beim Dienst: Tabellen mit Spalte did, je eine Zeile für zwei Konten, dazu ein Merkwert
    mkdir -p "$SKY_DATA"; rm -f "${SKY_DATA:?}/account.sqlite" "${SKY_DATA:?}"/account.sqlite-*
    python3 -I -c 'import sqlite3, sys
c = sqlite3.connect(sys.argv[1]); c.execute("create table merk(v)"); c.execute("insert into merk values (?)", (sys.argv[2],))
for t in sys.argv[5:]:
    c.execute("create table %s(did text, x text)" % t); c.executemany("insert into %s values (?, ?)" % t, [(sys.argv[3], "a"), (sys.argv[4], "b")])
c.commit()' "$SKY_DATA/account.sqlite" "${1:-alt}" "$DID1" "$DID2" $TABLES
}
sql() { python3 -I -c 'import sqlite3, sys
c = sqlite3.connect(sys.argv[1]); r = c.execute(sys.argv[2]).fetchall(); c.commit(); print(" ".join(str(x[0]) for x in r))' "$SKY_DATA/account.sqlite" "$1" 2>/dev/null; }
zahl() { local t n=''; for t in $TABLES; do n="$n$(sql "select count(*) from $t where did='$1'")"; done; echo "$n"; }
run() { : > "$OUT"; ( "$@" ) > "$T/stdout" 2>&1 < /dev/null; }
sky() { ARGS=("$@"); cmd_sky; }

# ---- 1. Pins
[[ "$SKY_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && "$SKY_DIGEST" =~ ^sha256:[0-9a-f]{64}$ && "$SKY_IMAGE_REPO" = ghcr.io/bluesky-social/pds ]]; t $(( $? == 0 )) "Abbild fest: Version + Digest"
[ "$(sky_image)" = "$SKY_IMAGE_REPO:$SKY_VERSION@$SKY_DIGEST" ]; t $(( $? == 0 )) "Abbild-Name mit Digest"
[ "$SKY_PORT" = 18180 ]; t $(( $? == 0 )) "Port 18180"
[ "$(grep -rhE '^[A-Z]+_PORT=18180\b' "$GN_MOD_DIR" | wc -l)" = 1 ]; t $(( $? == 0 )) "Port nur einmal vergeben"

# ---- 2. ohne Installation
run sky status; has "$OUT" 'nicht eingerichtet'; t $(( $? == 0 )) "status ohne Installation"
run sky update; t $(( $? != 0 )) "update richtet nichts ein"
run sky konto anlegen alice; t $(( $? != 0 )) "Konto ohne Installation abgelehnt"
[ ! -e "$CONF_DIR/sky.env" ] && ! has "$LOG" '^docker'; t $(( $? == 0 )) "… nichts angefasst"
FREE_KB=1000 run sky install; t $(( $? != 0 )) "zu wenig Platz"
PULL_FAIL=1 run sky install; t $(( $? != 0 )) "Abbild nicht ladbar: Abbruch"
[ ! -e "$SKY_DIR/docker-compose.yml" ] && [ ! -e "$CONF_DIR/sky.env" ]; t $(( $? == 0 )) "… nichts geschrieben"

# ---- 3. Installation
: > "$LOG"; export SMTP_HOST=mail.example.org SMTP_PORT=587 SMTP_USER='no-reply@example.org' SMTP_PASS='p@ss:w/rd $x' SMTP_FROM=''
run sky install; t $(( $? == 0 )) "install läuft durch ($(tail -n 2 "$OUT" | tr '\n' ' '))"
E=$CONF_DIR/sky.env; C=$SKY_DIR/docker-compose.yml; P=$CONF_DIR/sky.public
[ "$(stat -c %a "$E")" = 600 ] && has "$LOG" "chown root:root .*/\.sky\."; t $(( $? == 0 )) "sky.env 0600 root"
JWT=$(sky_env_val PDS_JWT_SECRET); APW=$(sky_env_val PDS_ADMIN_PASSWORD); PLC=$(sky_env_val PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX)
[[ "$JWT" =~ ^[0-9a-f]{64}$ && "$APW" =~ ^[0-9a-f]{48}$ && "$PLC" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "drei Schlüssel erzeugt"
! grep -qF -e "$JWT" -e "$APW" -e "$PLC" "$LOG" "$OUT" "$T/stdout" "$C" "$P" "$SKY_UNIT_DIR/ghostnode-sky.service"; t $(( $? == 0 )) "Schlüssel nie in Ausgabe, Argumenten, Compose, Unit oder Webseiten-Datei"
for l in "PDS_HOSTNAME='sky.example.org'" "PDS_INVITE_REQUIRED='true'" "PDS_CRAWLERS='https://bsky.network'" "PDS_BSKY_APP_VIEW_URL='https://api.bsky.app'" "PDS_BSKY_APP_VIEW_DID='did:web:api.bsky.app'" "PDS_DID_PLC_URL='https://plc.directory'" "PDS_BLOB_UPLOAD_LIMIT='104857600'" "LOG_LEVEL='warn'"; do
    grep -qxF "$l" "$E"; t $(( $? == 0 )) "sky.env: $l"
done
! grep -qE 'UNSAFE|PDS_DEV_MODE|DISABLE_SSRF' "$E"; t $(( $? == 0 )) "sky.env: keine unsicheren Schalter"
grep -qxF "PDS_EMAIL_SMTP_URL='smtp://no-reply%40example.org:p%40ss%3Aw%2Frd%20%24x@mail.example.org:587/?requireTLS=true'" "$E" && grep -qxF "PDS_EMAIL_FROM_ADDRESS='noreply@example.org'" "$E"; t $(( $? == 0 )) "Mail: Zugang maskiert, Absender"
! has "$LOG" 'p%40ss|p@ss'; t $(( $? == 0 )) "… Mail-Passwort nie in Argumenten"
# Mailcow umgeschaltet: GhostSky verschickt darüber (wie Nextcloud/Pixelfed) – auch ohne SMTP_* der Einrichtung; parallel laufend oder ohne Passwort nicht
sky_mail_probe() { ( . "$GN_MOD_DIR/44-mailcow.sh"; declare -F conf_source_ok >/dev/null || conf_source_ok() { return 0; }; MCOW_CONF=$T/mc.conf; MCOW_ENV=$T/mc.env; printf "MCOW_STAGE='%s'\nMCOW_HOST='mail.example.org'\nMCOW_DOMAIN='example.org'\n" "$1" > "$MCOW_CONF"; printf "MCOW_NOREPLY_PASS='%s'\n" "$2" > "$MCOW_ENV"; SMTP_HOST=${3:-}; unset MCOW_HOST MCOW_DOMAIN MCOW_STAGE; sky_mail; printf '%s|%s' "$SKY_SMTP_URL" "$SKY_SMTP_FROM" ); }
MCPW=$(printf 'A1b2%.0s' {1..12})
[ "$(sky_mail_probe live "$MCPW")" = "smtp://no-reply%40example.org:$MCPW@mail.example.org:587/?requireTLS=true|no-reply@example.org" ]; t $(( $? == 0 )) "Mail: umgeschaltete Mailcow ohne SMTP-Angaben"
[ "$(sky_mail_probe parallel "$MCPW")" = '|' ] && [ "$(sky_mail_probe live kurz)" = '|' ]; t $(( $? == 0 )) "Mail: Mailcow nur parallel oder ohne gültiges Passwort → aus"
[[ "$(sky_mail_probe parallel "$MCPW" smtp.example.net)" == smtp://*@smtp.example.net:587/* ]]; t $(( $? == 0 )) "Mail: sonst weiter SMTP der Einrichtung"
grep -qxF "    image: $(sky_image)" "$C"; t $(( $? == 0 )) "Compose: Abbild mit Digest"
[ "$(grep -cE "^ +- '?[0-9.]*:?[0-9]+:3000'?$" "$C")" = 1 ] && grep -qxF "      - '127.0.0.1:18180:3000'" "$C"; t $(( $? == 0 )) "Compose: nur 127.0.0.1"
! grep -qE 'docker\.sock|caddy|watchtower|network_mode|privileged' "$C"; t $(( $? == 0 )) "Compose: kein Socket, Caddy, Watchtower, Host-Netz"
for l in "    user: '997:996'" "    cap_drop: [ALL]" "    security_opt: ['no-new-privileges:true']" "    read_only: true" "    mem_limit: 1g" "    pids_limit: 256"; do
    grep -qxF "$l" "$C"; t $(( $? == 0 )) "Compose: $l"
done
[ "$(stat -c %a "$SKY_DATA")" = 700 ]; t $(( $? == 0 )) "Datenordner 0700"
[ "$(stat -c %a "$P")" = 640 ] && has "$LOG" "chown root:ghostnode .*/\.sky\." && grep -qxF "SKY_URL='https://sky.example.org'" "$P" && ! grep -qE 'SECRET|PASSWORD|KEY|SMTP' "$P"; t $(( $? == 0 )) "sky.public: nur Adressen"
has "$LOG" 'certbot certonly .*--cert-name sky.example.org -d sky.example.org'; t $(( $? == 0 )) "Zertifikat für sky.<domain>"
! has "$LOG" 'certbot .*\*'; t $(( $? == 0 )) "kein Wildcard-Zertifikat"

mkdb   # ab hier gibt es eine Datenbank wie nach dem ersten Start

# ---- 4. zweiter Lauf ändert nichts
snap() { find "$CONF_DIR" "$SKY_DIR" "$SKY_UNIT_DIR" "$SKY_NGINX_DIR" -type f -printf '%p %i %T@ %m\n' | grep -v '/nginx/' | sort; cat "$SKY_NGINX_DIR/sites-available/ghostnode-sky.conf"; }
snap > "$T/s1"; : > "$LOG"; command sleep 0.05; run sky install; t $(( $? == 0 )) "zweiter Lauf ok"; snap > "$T/s2"
cmp -s "$T/s1" "$T/s2"; t $(( $? == 0 )) "zweiter Lauf: keine Datei geändert, gleiche Schlüssel"
! has "$LOG" 'certbot|need_port' && ! has "$LOG" 'compose .* down'; t $(( $? == 0 )) "… kein neues Zertifikat, kein Anhalten"

# ---- 5. nginx-Konfiguration
N=$SKY_NGINX_DIR/sites-available/ghostnode-sky.conf
has "$N" 'server_name sky.example.org \*\.sky.example.org;' && has "$N" 'server_name \*\.sky.example.org;'; t $(( $? == 0 )) "nginx: eigene Blöcke, unbekannte Unteradressen 404"
has "$N" 'client_max_body_size 101m;'; t $(( $? == 0 )) "nginx: Upload-Grenze"
has "$N" 'location = /xrpc/com.atproto.sync.subscribeRepos' && has "$N" 'proxy_set_header Upgrade \$http_upgrade;'; t $(( $? == 0 )) "nginx: WebSocket"
[ "$(grep -c 'proxy_set_header Upgrade \$http_upgrade;' "$N")" = 1 ] && [ "$(grep -c 'proxy_set_header X-Forwarded-For \$remote_addr;' "$N")" = 2 ] && ! has "$N" 'proxy_add_x_forwarded_for'; t $(( $? == 0 )) "nginx: Absender-IP nur aus der Verbindung"
sky_nginx_conf an > "$T/an.conf"; rm -rf "$SKY_LE_LIVE.bak"; mv "$SKY_LE_LIVE" "$SKY_LE_LIVE.bak"
sky_nginx_conf an > "$T/notls.conf"; mv "$SKY_LE_LIVE.bak" "$SKY_LE_LIVE"
! has "$T/notls.conf" 'proxy_pass|ssl' && has "$T/notls.conf" 'return 503;'; t $(( $? == 0 )) "ohne Zertifikat nur ACME + 503"
NGINX_BAD=1 run sky update; t $(( $? != 0 )) "nginx-Fehler: Abbruch"; has "$OUT" 'zurückgenommen'; t $(( $? == 0 )) "… alter Block bleibt"
cmp -s "$N" "$T/an.conf"; t $(( $? == 0 )) "… unverändert"

# ---- 6. Kontonamen
for bad in '' ab a-very-long-name-xxxxx -abc abc- a--b 'a b' 'a.b' 'x"y' "x';rm -rf /" 'abc$(touch PWNED)' '../x' 'ümlaut' $'abc\n"admin' 'a_b'; do
    ( sky_name "$bad" 0 ) >/dev/null 2>&1; t $(( $? != 0 )) "ungültiger Name abgelehnt: $(printf '%q' "$bad")"
done
[ ! -e PWNED ]; t $(( $? == 0 )) "keine Einschleusung"
for r in admin ghostnode team support official moderator www sky; do ( sky_name "$r" 0 ) >/dev/null 2>&1; t $(( $? != 0 )) "reserviert ohne Option: $r"; done
[ "$(sky_name ghostnode 1)" = ghostnode ] && [ "$(sky_name Alice 0)" = alice ] && [ "$(sky_name alice.sky.example.org 0)" = alice ]; t $(( $? == 0 )) "gültige Namen (mit --reserviert auch reservierte)"
( sky_name 'x;id' 1 ) >/dev/null 2>&1; t $(( $? != 0 )) "--reserviert umgeht die Formprüfung nicht"
[ "$(sky_kennung Name.Example.net)" = name.example.net ]; t $(( $? == 0 )) "fremder Handle wird als Kennung angenommen"
( sky_kennung 'a..b' ) >/dev/null 2>&1; t $(( $? != 0 )) "kaputter Handle abgelehnt"

# ---- 7. Konto anlegen
: > "$LOG"; : > "$BODIES"; : > "$SKY_TTY"
run sky konto anlegen ghostnode; t $(( $? != 0 )) "ghostnode ohne --reserviert abgelehnt"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… ohne Anfrage"
NODNS='alice.*' run sky konto anlegen alice; t $(( $? != 0 )) "DNS fehlt: Abbruch"
has "$OUT" 'DIE DNS fehlt: alice.sky.example.org.*sky.example.org UND \*\.sky.example.org'; t $(( $? == 0 )) "… nennt die fehlenden A-Einträge"
[ ! -s "$BODIES" ] && ! has "$LOG" 'certbot certonly'; t $(( $? == 0 )) "… kein Zertifikat, kein Konto"
CERT_FAIL=alice.sky.example.org run sky konto anlegen alice; t $(( $? != 0 )) "Zertifikat scheitert: kein Konto"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… keine Anfrage"
run sky konto anlegen alice; t $(( $? == 0 )) "Konto anlegen ($(tail -n 2 "$OUT" | tr '\n' ' '))"
PW=$(sed -n 's/^  Passwort: //p' "$SKY_TTY")
[[ "$PW" =~ ^[A-Za-z0-9]{20}$ ]] && [ "$(grep -c 'Passwort:' "$SKY_TTY")" = 1 ]; t $(( $? == 0 )) "Anfangspasswort genau einmal am Terminal"
has "$SKY_TTY" 'sofort ändern' && has "$SKY_TTY" 'Eigener Anbieter.*sky.example.org'; t $(( $? == 0 )) "… mit Hinweis und App-Anleitung"
has "$BODIES" "createAccount \{\"handle\":\"alice.sky.example.org\",\"email\":\"alice@sky.example.org\",\"password\":\"$PW\",\"inviteCode\":\"sky-example-org-abcde-fghij\"\}"; t $(( $? == 0 )) "Anlage mit frischer Einladung, Daten über stdin"
! grep -qF -e "$PW" -e "$APW" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "Passwörter nie in Argumenten, Ausgabe oder Protokoll"
grep -qF GEHEIMJWT "$OUT" "$T/stdout"; t $(( $? != 0 )) "Antwort des Dienstes wird nie ausgegeben"
grep -qxF "user = \"admin:$APW\"" "$AUTH"; t $(( $? == 0 )) "Verwaltungs-Passwort nur über die Zugangsdatei"
grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten" && [ "$(stat -c %a "$CONF_DIR/sky.konten")" = 600 ]; t $(( $? == 0 )) "Kontenliste 0600"
has "$LOG" 'certbot certonly .*-d alice.sky.example.org' && has "$N" 'server_name alice.sky.example.org;' && has "$N" 'location = /.well-known/atproto-did'; t $(( $? == 0 )) "eigenes Zertifikat und nginx-Block"
[ "$(grep -c 'atproto-did' "$N")" = 1 ]; t $(( $? == 0 )) "… nur der Handle-Nachweis"
run sky konto anlegen alice; t $(( $? != 0 )) "Name nicht doppelt"
printf 'person@example.net\n' > "$T/mail"; : > "$BODIES"; : > "$SKY_TTY"
NEXT_DID=$DID2; : > "$OUT"; ( ARGS=(konto anlegen bob --email-stdin); cmd_sky ) < "$T/mail" > "$T/stdout" 2>&1; t $(( $? == 0 )) "eigene E-Mail über stdin"
has "$BODIES" '"email":"person@example.net"' && ! grep -qF 'person@example.net' "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "… E-Mail nie in Ausgabe, Argumenten oder Protokoll"
printf 'x"y@example.net\n' > "$T/mail"; : > "$BODIES"; : > "$OUT"; ( ARGS=(konto anlegen carl --email-stdin); cmd_sky ) < "$T/mail" > "$T/stdout" 2>&1; t $(( $? != 0 )) "Einschleusung über die E-Mail abgelehnt"
[ ! -s "$BODIES" ]; t $(( $? == 0 )) "… ohne Anfrage"
run sky konto anlegen voll; t $(( $? != 0 )) "vom Dienst abgelehnt: Fehler"; has "$OUT" 'HTTP 400 HandleNotAvailable' && ! grep -q '^voll ' "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… nicht in der Liste"
: > "$BODIES"; : > "$SKY_TTY"; NEXT_DID=did:plc:cccccccccccccccccccccccc run sky konto anlegen team --reserviert; t $(( $? == 0 )) "--reserviert: auch Namen der Dienst-Sperrliste"
has "$BODIES" 'createAccount \{"handle":"x[0-9a-f]{12}\.sky\.example\.org"' && has "$BODIES" 'updateAccountHandle \{"did":"did:plc:cccccccccccccccccccccccc","handle":"team.sky.example.org"\}'; t $(( $? == 0 )) "… Übergangsname, dann Verwaltung"
grep -q '^team did:plc:cccc.* ok$' "$CONF_DIR/sky.konten" && has "$SKY_TTY" 'team.sky.example.org'; t $(( $? == 0 )) "… als team geführt"
: > "$BODIES"; : > "$SKY_TTY"; sed -i '/^team /d' "$CONF_DIR/sky.konten"
HANDLE_CODE=400 NEXT_DID=did:plc:dddddddddddddddddddddddd run sky konto anlegen team --reserviert; t $(( $? != 0 )) "Name lässt sich nicht setzen: Fehler"
has "$BODIES" 'deleteAccount \{"did":"did:plc:dddddddddddddddddddddddd"\}' && [ ! -s "$SKY_TTY" ] && ! grep -q '^team ' "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… Übergangskonto gelöscht, kein Passwort gezeigt"
: > "$BODIES"; NEXT_DID=did:plc:eeeeeeeeeeeeeeeeeeeeeeee run sky konto anlegen ghostnode --reserviert; t $(( $? == 0 )) "Projekt-Konto ghostnode"
! has "$BODIES" 'updateAccountHandle'; t $(( $? == 0 )) "… direkt, ohne Umweg"
NEXT_DID=$DID1; SKY_TTY=$T/gibt-es-nicht/tty run sky konto anlegen dora; t $(( $? != 0 )) "ohne Terminal kein Konto"

# ---- 7b. Weg der Zentrale: ohne Terminal, Passwort nur per Mail (--per-mail, --email-auftrag=)
cp "$CONF_DIR/sky.konten" "$T/konten.vor-mail"; cp "$E" "$T/env.vor-mail"
WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools" "$T/ticket"; : > "$WEB_DIR/tools/ghostsky.php"; TK=0123456789abcdef0123456789abcdef
setsid() { [ "$1" != -w ] || shift; "$@"; }
timeout() { shift; "$@"; }
php() { [ "${1##*/}" = ghostsky.php ] && [ "$2" = mail ] && [ "$(sed -n 1p "$T/ticket/$3" 2>/dev/null)" = "$4" ] || return 1; sed -n 2p "$T/ticket/$3"; rm -f "${T:?}/ticket/${3:?}"; }   # Attrappe: einmalig
ZM=neue.person@mail.example.net
ticket() { printf '%s\n%s\n' "$1" "$ZM" > "$T/ticket/$TK"; }
leer() { : > "$LOG"; : > "$BODIES"; : > "$SKY_TTY"; : > "$OUT"; }
geheim_frei() { ! grep -qF "$ZM" "$LOG" "$OUT" "$T/stdout" "$CONF_DIR/sky.konten" && [ ! -s "$SKY_TTY" ] && ! grep -q 'Passwort:' "$OUT" "$T/stdout"; }
ticket erna; leer; NEXT_DID=did:plc:hhhhhhhhhhhhhhhhhhhhhhhh SKY_TTY=$T/gibt-es-nicht/tty run sky konto anlegen erna --per-mail --email-auftrag=$TK; t $(( $? == 0 )) "--per-mail: anlegen ohne Terminal ($(tail -n 2 "$OUT" | tr '\n' ' '))"
has "$BODIES" "createAccount \{\"handle\":\"erna.sky.example.org\",\"email\":\"$ZM\"" && has "$BODIES" "requestPasswordReset \{\"email\":\"$ZM\"\}" && [ ! -e "$T/ticket/$TK" ]; t $(( $? == 0 )) "… Adresse abgeholt, Konto angelegt, Zurücksetzen-Mail"
PWX=$(sed -n 's/.*createAccount .*"password":"\([A-Za-z0-9]*\)".*/\1/p' "$BODIES")
[[ "$PWX" =~ ^[A-Za-z0-9]{20}$ ]] && ! grep -qF "$PWX" "$LOG" "$OUT" "$T/stdout" && [ ! -e "$T/gibt-es-nicht" ] && geheim_frei; t $(( $? == 0 )) "… Passwort und E-Mail nirgends in Ausgabe, Argumenten oder Protokoll"
has "$LOG" "runuser ghostnode php .*/tools/ghostsky.php mail $TK erna" || has "$LOG" "runuser ghostnode .*mail $TK erna"; t $(( $? == 0 )) "… Abholung als Web-Benutzer"
leer; run sky konto anlegen fritz --per-mail --email-auftrag=$TK; t $(( $? != 0 )) "Abholschein schon benutzt: Abbruch"; [ ! -s "$BODIES" ] && has "$OUT" 'abgelaufen oder schon abgeholt'; t $(( $? == 0 )) "… kein Konto"
ticket fritz; leer; run sky konto anlegen gustav --per-mail --email-auftrag=$TK; t $(( $? != 0 )) "Abholschein für anderen Namen: Abbruch"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… keine Anfrage"
leer; run sky konto anlegen fritz --per-mail; t $(( $? != 0 )) "--per-mail ohne E-Mail: kein Konto"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… keine Anfrage"
ticket fritz; leer; run sky konto anlegen fritz --email-auftrag=$TK; t $(( $? != 0 )) "--email-auftrag ohne --per-mail abgelehnt"
sed -i '/^PDS_EMAIL_/d' "$E"; ticket fritz; leer; run sky konto anlegen fritz --per-mail --email-auftrag=$TK; t $(( $? != 0 )) "ohne Mailversand: Abbruch"
[ ! -s "$BODIES" ] && has "$OUT" 'Ohne Mailversand' && ! grep -q '^fritz ' "$CONF_DIR/sky.konten" && [ ! -e "$T/ticket/$TK" ] && geheim_frei; t $(( $? == 0 )) "… kein Konto, keine Anfrage, Abholschein verbraucht"
leer; PDS_MAIL=$ZM run sky konto passwort erna --per-mail; t $(( $? != 0 )) "ohne Mailversand: kein Zurücksetzen"; leer; PDS_MAIL=$ZM run sky konto abmelden erna --per-mail; t $(( $? != 0 )) "… kein Abmelden"
[ ! -s "$BODIES" ] && ! has "$LOG" 'compose .* stop'; t $(( $? == 0 )) "… nichts geändert"
cp "$T/env.vor-mail" "$E"
ticket fritz; leer; RESET_CODE=500 NEXT_DID=did:plc:iiiiiiiiiiiiiiiiiiiiiiii run sky konto anlegen fritz --per-mail --email-auftrag=$TK; t $(( $? != 0 )) "Mail geht nicht raus: Fehler"
grep -q '^fritz did:plc:iiiiiiiiiiiiiiiiiiiiiiii ok$' "$CONF_DIR/sky.konten" && has "$OUT" 'Konto ist angelegt' && geheim_frei; t $(( $? == 0 )) "… sagt, dass das Konto angelegt ist"
mkdb; leer; PDS_MAIL=$ZM run sky konto passwort alice --per-mail; t $(( $? == 0 )) "passwort --per-mail ($(tail -n 2 "$OUT" | tr '\n' ' '))"
has "$BODIES" "requestPasswordReset \{\"email\":\"$ZM\"\}" && ! has "$BODIES" 'updateAccountPassword|updateSubjectStatus' && ! has "$LOG" 'compose .* stop' && [ "$(zahl $DID1)" = 1111111 ] && geheim_frei; t $(( $? == 0 )) "… nur die Mail: nichts geändert, niemand abgemeldet"
leer; PDS_MAIL=alice@sky.example.org run sky konto passwort alice --per-mail; t $(( $? != 0 )) "Platzhalter-Adresse: keine Mail"
leer; PDS_MAIL=alice@SKY.example.org run sky konto abmelden alice --per-mail; t $(( $? != 0 )) "… auch kein Abmelden (sonst ausgesperrt)"; ! has "$BODIES" 'updateSubjectStatus|updateAccountPassword' && ! has "$LOG" 'compose .* stop'; t $(( $? == 0 )) "… nichts geändert"
leer; run sky konto abmelden alice --per-mail; t $(( $? != 0 )) "Adresse nicht lesbar: nichts geändert"; ! has "$BODIES" 'updateSubjectStatus'; t $(( $? == 0 )) "… ohne Sperre"
mkdb; leer; J1=$(sky_env_val PDS_JWT_SECRET); PDS_MAIL=$ZM SKY_TTY=$T/gibt-es-nicht/tty run sky konto abmelden alice --per-mail; t $(( $? == 0 )) "abmelden --per-mail ohne Terminal ($(tail -n 2 "$OUT" | tr '\n' ' '))"
PWX=$(sed -n 's/.*updateAccountPassword .*"password":"\([A-Za-z0-9]*\)".*/\1/p' "$BODIES")
[ "$(zahl $DID1)" = 0000000 ] && [ "$J1" != "$(sky_env_val PDS_JWT_SECRET)" ] && has "$BODIES" '"applied":false' && has "$BODIES" "requestPasswordReset \{\"email\":\"$ZM\"\}" && grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… alles beendet, neuer Schlüssel, Konto frei, Mail"
[[ "$PWX" =~ ^[A-Za-z0-9]{20}$ ]] && ! grep -qF "$PWX" "$LOG" "$OUT" "$T/stdout" && [ ! -e "$T/gibt-es-nicht" ] && geheim_frei; t $(( $? == 0 )) "… Passwort und E-Mail nirgends sichtbar"
has "$OUT" 'ALLE Konten müssen sich neu anmelden'; t $(( $? == 0 )) "… sagt, dass alle betroffen sind"
for o in --email=x@example.net --nur-passwort --ohne-abmelden; do
    leer; PDS_MAIL=$ZM run sky konto abmelden alice --per-mail $o; t $(( $? != 0 )) "--per-mail mit $o abgelehnt"
done
leer; run sky konto entsperren alice --per-mail; t $(( $? != 0 )) "--per-mail nicht beim Entsperren"
run sky konto sperren alice; leer; PDS_MAIL=$ZM run sky konto abmelden alice --per-mail; t $(( $? != 0 )) "gesperrtes Konto: --per-mail lehnt ab (kein stilles Entsperren)"
! has "$BODIES" 'updateSubjectStatus' && grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… bleibt gesperrt"
cp "$T/konten.vor-mail" "$CONF_DIR/sky.konten"
# Warnung vor Übernahme (ohne die Adresse), Ausgang der Mail, kein „HTTP 200“
WARN_M='WARN Die Mail geht an die Adresse, die jetzt beim Konto hinterlegt ist.*ghostnode sky konto abmelden alice --email=ADRESSE'
for art in passwort abmelden; do
    mkdb; leer; PDS_MAIL=$ZM run sky konto $art alice --per-mail; has "$OUT" "$WARN_M" && geheim_frei; t $(( $? == 0 )) "$art --per-mail warnt vor Übernahme, ohne die Adresse"
    mkdb; leer; RESET_CODE=500 PDS_MAIL=$ZM run sky konto $art alice --per-mail; t $(( $? != 0 )) "$art: Mail scheitert → Fehler"
    has "$OUT" 'ging nicht raus \(HTTP 500' && geheim_frei; t $(( $? == 0 )) "… mit Code"
    mkdb; leer; RESET_CODE=000 PDS_MAIL=$ZM run sky konto $art alice --per-mail; has "$OUT" 'Ausgang unklar – die Mail kann trotzdem noch kommen' && ! has "$OUT" 'ging nicht raus'; t $(( $? == 0 )) "$art: keine Antwort → Ausgang unklar"
done
leer; PDS_MAIL=alice@sky.example.org run sky konto abmelden alice --per-mail; ! has "$OUT" 'HTTP 200|unerwartete'; t $(( $? == 0 )) "kein „HTTP 200“ bei fehlender echter Adresse"
mkdb; leer; FAIL_NSID=updateAccountPassword PDS_MAIL=$ZM run sky konto abmelden alice --per-mail; t $(( $? != 0 )) "abmelden --per-mail: Passwort scheitert"
grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false|requestPasswordReset' && geheim_frei; t $(( $? == 0 )) "… bleibt gesperrt, keine Mail"
has "$OUT" 'In der Zentrale entsperren und sofort erneut „Alle Sitzungen beenden“.*--email=ADRESSE' && ! has "$OUT" 'Erneut: ghostnode sky konto abmelden'; t $(( $? == 0 )) "… nennt den Weg über die Zentrale"
cp "$T/konten.vor-mail" "$CONF_DIR/sky.konten"
ticket team; sed -i '/^team /d' "$CONF_DIR/sky.konten"; leer; NEXT_DID=did:plc:jjjjjjjjjjjjjjjjjjjjjjjj run sky konto anlegen team --reserviert --per-mail --email-auftrag=$TK; t $(( $? == 0 )) "--reserviert mit --per-mail ($(tail -n 2 "$OUT" | tr '\n' ' '))"
has "$BODIES" 'createAccount \{"handle":"x[0-9a-f]{12}\.sky\.example\.org"' && has "$BODIES" '"handle":"team.sky.example.org"' && has "$BODIES" "requestPasswordReset \{\"email\":\"$ZM\"\}" && geheim_frei; t $(( $? == 0 )) "… Übergangsname, Handle gesetzt, Mail, nichts sichtbar"
has "$T/stdout" 'Anbieter sky.example.org · Kontoname team.sky.example.org' && has "$T/stdout" 'gilt 15 Minuten' && has "$T/stdout" 'keine 18\+'; t $(( $? == 0 )) "… Angaben für die neue Person"
unset -f setsid timeout php ticket leer geheim_frei; unset WEB_DIR
cp "$T/konten.vor-mail" "$CONF_DIR/sky.konten"; mkdb; : > "$BODIES"; : > "$SKY_TTY"; echo up > "$T/health"; NEXT_DID=$DID1; JWT=$(sky_env_val PDS_JWT_SECRET)

# ---- 8. liste / passwort / sperren / löschen
echo "name.example.net $DID2 ok" >> "$CONF_DIR/sky.konten"   # z. B. später umgezogenes Konto mit fremdem Handle
run sky konto liste; has "$T/stdout" 'alice\.sky\.example\.org +ok' && has "$T/stdout" 'name\.example\.net +ok' && ! has "$T/stdout" 'name\.example\.net\.sky'; t $(( $? == 0 )) "Liste mit eigenem und fremdem Handle"
[[ " $(sky_konto_names | tr '\n' ' ') " != *example.net* ]]; t $(( $? == 0 )) "fremder Handle: kein Zertifikat/nginx-Block"
mkdb; : > "$BODIES"; : > "$SKY_TTY"; : > "$LOG"; run sky konto passwort alice; t $(( $? == 0 )) "passwort ($(tail -n 2 "$OUT" | tr '\n' ' '))"
PW2=$(sed -n 's/^  Passwort: //p' "$SKY_TTY"); [ -n "$PW2" ] && has "$BODIES" "updateAccountPassword \{\"did\":\"$DID1\",\"password\":\"$PW2\"\}" && ! grep -qF "$PW2" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "… neu, nur am Terminal"
[ "$(zahl $DID1)" = 0000000 ] && [ "$(zahl $DID2)" = 1111111 ]; t $(( $? == 0 )) "passwort meldet alles ab, nur für dieses Konto"
grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… Konto wieder frei"
has "$OUT" 'spätestens nach 1 Stunde' && ! has "$OUT" '2 Stunden' && has "$OUT" 'ALLE Konten müssen sich neu anmelden'; t $(( $? == 0 )) "… sagt, was passiert und was noch gilt"
mkdb; : > "$LOG"; : > "$SKY_TTY"; run sky konto passwort alice --nur-passwort; t $(( $? == 0 )) "--nur-passwort"
[ "$(zahl $DID1)" = 1111111 ] && ! has "$LOG" 'compose .* stop'; t $(( $? == 0 )) "… ohne Abmelden, Dienst läuft weiter"
mkdb; : > "$BODIES"; : > "$SKY_TTY"; : > "$LOG"; : > "$OUT"; run sky konto abmelden alice --email=neu@example.net; t $(( $? == 0 )) "abmelden ($(tail -n 2 "$OUT" | tr '\n' ' '))"
[ "$(zahl $DID1)" = 0000000 ] && [ "$(zahl $DID2)" = 1111111 ]; t $(( $? == 0 )) "… App-Passwörter, Geräte, Apps, Token, E-Mail-Codes weg"
has "$BODIES" "updateAccountEmail \{\"account\":\"$DID1\",\"email\":\"neu@example.net\"\}" && [ "$(grep -c 'Passwort:' "$SKY_TTY")" = 1 ]; t $(( $? == 0 )) "… neue E-Mail, Passwort genau einmal"
! grep -qF 'neu@example.net' "$OUT" "$T/stdout"; t $(( $? == 0 )) "… E-Mail nie in der Ausgabe"
ORDER=$(awk '/updateSubjectStatus/{printf "t "} /compose .* stop$/{printf "s "} /pragma_table_info/ && !q{printf "d "; q=1} /compose .* up /{printf "u "} /updateAccountPassword/{printf "p "}' "$LOG")
[ "$ORDER" = "t s d u p t " ]; t $(( $? == 0 )) "… Reihenfolge sperren, anhalten, löschen, starten, Passwort, entsperren ($ORDER)"
has "$LOG" 'runuser gn-sky python3 '; t $(( $? == 0 )) "… Datenbank nur als Dienst-Benutzer"
run sky konto abmelden alice '--email=x"y@example.net'; t $(( $? != 0 )) "Einschleusung über --email abgelehnt"
mkdb; cp "$E" "$T/env.jwt"; J1=$(sky_env_val PDS_JWT_SECRET); : > "$LOG"; run sky konto abmelden alice; J2=$(sky_env_val PDS_JWT_SECRET)
[[ "$J2" =~ ^[0-9a-f]{64}$ && "$J1" != "$J2" ]]; t $(( $? == 0 )) "abmelden erneuert den Sitzungsschlüssel"
cmp -s <(grep -v '^PDS_JWT_SECRET=' "$E") <(grep -v '^PDS_JWT_SECRET=' "$T/env.jwt") && [ "$(stat -c %a "$E")" = 600 ]; t $(( $? == 0 )) "… sonst byte-gleich (Verwaltungs-Passwort, PLC-Schlüssel), 0600"
! grep -qF -e "$J1" -e "$J2" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "… nie in Ausgabe oder Argumenten"
has "$LOG" 'compose .* up -d --force-recreate'; t $(( $? == 0 )) "… Container neu erzeugt (liest den neuen Schlüssel)"
JWT=$J2
mkdb; : > "$BODIES"; : > "$SKY_TTY"; cp "$E" "$T/env.jwt"; ( openssl() { return 1; }; ARGS=(konto abmelden alice); cmd_sky ) > "$T/stdout" 2>&1; t $(( $? != 0 )) "Schlüssel nicht erzeugbar: Abbruch"
cmp -s "$E" "$T/env.jwt" && grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false' && [ ! -s "$SKY_TTY" ] && [ "$(cat "$T/health")" = up ]; t $(( $? == 0 )) "… sky.env unverändert, Konto gesperrt, Dienst läuft"
for sig in TERM INT HUP; do
    mkdb; : > "$LOG"; : > "$BODIES"; echo up > "$T/health"
    ( sky_revoke_db() { kill -$sig $BASHPID; command sleep 0.2; }; ARGS=(konto abmelden alice); cmd_sky ) > "$T/stdout" 2>&1; t $(( $? != 0 )) "Abbruch ($sig) beim Abmelden"
    [ "$(cat "$T/health")" = up ] && grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false'; t $(( $? == 0 )) "… Dienst läuft wieder, Konto bleibt gesperrt ($sig)"
done
mkdb; sql 'drop table token' >/dev/null; : > "$BODIES"; : > "$SKY_TTY"; run sky konto abmelden alice; t $(( $? != 0 )) "Tabelle fehlt: Abbruch"
grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false|updateAccountPassword' && [ ! -s "$SKY_TTY" ]; t $(( $? == 0 )) "… Konto bleibt gesperrt, kein Passwort"
[ "$(sql "select count(*) from app_password where did='$DID1'")" = 1 ] && [ "$(cat "$T/health")" = up ]; t $(( $? == 0 )) "… nichts halb gelöscht, Dienst läuft wieder"
mkdb; : > "$BODIES"; : > "$SKY_TTY"; STOP_FAIL=1 run sky konto abmelden alice; t $(( $? != 0 )) "Anhalten scheitert: Abbruch"
grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false' && [ "$(zahl $DID1)" = 1111111 ]; t $(( $? == 0 )) "… gesperrt, Datenbank unberührt"
mkdb; : > "$BODIES"; FAIL_NSID=updateAccountPassword run sky konto abmelden alice; t $(( $? != 0 )) "Passwort scheitert: Abbruch"
grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false'; t $(( $? == 0 )) "… bleibt gesperrt"
mkdb; : > "$BODIES"; : > "$SKY_TTY"; FAIL_NSID=updateAccountEmail run sky konto abmelden alice --email=neu@example.net; t $(( $? != 0 )) "E-Mail scheitert: Abbruch"
grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false'; t $(( $? == 0 )) "… bleibt gesperrt"
mkdb; : > "$BODIES"; : > "$SKY_TTY"; run sky konto passwort alice; grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten" && ! has "$BODIES" '"applied":false'; t $(( $? == 0 )) "passwort bei gesperrtem Konto: bleibt gesperrt"
mkdb; : > "$BODIES"; run sky konto entsperren alice; t $(( $? == 0 )) "entsperren"
has "$OUT" 'konto abmelden alice --email='; t $(( $? == 0 )) "… weist bei Übernahme auf abmelden hin"
has "$BODIES" '"applied":false\}' && grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten" && [ "$(zahl $DID1)" = 0000000 ]; t $(( $? == 0 )) "… meldet dabei alles ab"
: > "$BODIES"; run sky konto sperren alice; t $(( $? == 0 )) "sperren"
has "$OUT" 'konto passwort alice' && has "$OUT" '2 Stunden' && ! has "$OUT" 'konto abmelden alice'; t $(( $? == 0 )) "… Hinweis rät zum Weg, der gesperrt lässt"
has "$BODIES" "\"did\":\"$DID1\"\},\"takedown\":\{\"applied\":true" && grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… takedown gesetzt"
mkdb; : > "$LOG"; run sky konto entsperren alice --ohne-abmelden; [ "$(zahl $DID1)" = 1111111 ] && ! has "$LOG" 'compose .* stop' && grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "--ohne-abmelden"
: > "$BODIES"; run sky konto sperren name.example.net; t $(( $? == 0 )) "Konto mit fremdem Handle sperren"
ADMIN_CODE=500 run sky konto sperren alice; t $(( $? != 0 )) "Fehler des Dienstes: Abbruch"; grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… Liste unverändert"
run sky konto sperren nobody; t $(( $? != 0 )) "unbekanntes Konto"
echo "boese did:plc:x';drop-- ok" >> "$CONF_DIR/sky.konten"; : > "$BODIES"; run sky konto abmelden boese; t $(( $? != 0 )) "kaputte Kennung in der Liste abgelehnt"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… keine Anfrage"; sed -i '/^boese /d' "$CONF_DIR/sky.konten"

# Anlegen ohne Antwort
: > "$SKY_TTY"; rm -f "${T:?}/resolve"; NEXT_DID=did:plc:ffffffffffffffffffffffff run sky konto anlegen spaet; t $(( $? == 0 )) "keine Antwort, Konto entstanden ($(tail -n 2 "$OUT" | tr '\n' ' '))"
grep -qxF "spaet did:plc:ffffffffffffffffffffffff ok" "$CONF_DIR/sky.konten" && [ "$(grep -c 'Passwort:' "$SKY_TTY")" = 1 ]; t $(( $? == 0 )) "… eingetragen, Passwort trotzdem ausgegeben"
: > "$SKY_TTY"; run sky konto anlegen weg; t $(( $? != 0 )) "keine Antwort, nichts entstanden: Fehler"; ! grep -q '^weg ' "$CONF_DIR/sky.konten" && [ ! -s "$SKY_TTY" ]; t $(( $? == 0 )) "… nicht eingetragen, kein Passwort"
echo "weg.sky.example.org did:plc:gggggggggggggggggggggggg" > "$T/resolve"; : > "$BODIES"; run sky konto anlegen weg; t $(( $? != 0 )) "Handle gibt es im Dienst schon: keine zweite Anlage"
grep -qxF "weg did:plc:gggggggggggggggggggggggg ok" "$CONF_DIR/sky.konten" && ! has "$BODIES" createAccount; t $(( $? == 0 )) "… verwaltbar gemacht"
rm -f "${T:?}/resolve"
run sky konto loeschen bob; t $(( $? != 0 )) "löschen ohne Bestätigung abgelehnt"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… keine Anfrage"
run sky konto loeschen bob --ja; t $(( $? == 0 )) "löschen"
grep -q '^bob did.* geloescht$' "$CONF_DIR/sky.konten" && ! has "$N" 'bob.sky' && [ ! -e "$SKY_LE_LIVE/bob.sky.example.org" ]; t $(( $? == 0 )) "… Block und Zertifikat weg"
run sky konto anlegen bob; t $(( $? != 0 )) "gelöschter Name wird nicht neu vergeben"

# ---- 8b. Handle ändern (konto name)
cp "$CONF_DIR/sky.konten" "$T/konten.vor"
mkdir -p "$T/txt" "$T/wk"
dig() { local n=${!#}; [ "${DIG_FAIL:-0}" = 0 ] || return 9; [ ! -f "$T/txt/$n" ] || cat "$T/txt/$n"; }
K=$CONF_DIR/sky.konten; H1=alice.sky.example.org; NH=alice.kurz.example; D3=did:plc:cccccccccccccccccccccccc
printf '%s %s\n' "$DID1" "$H1" > "$T/handles"
neu() { : > "$OUT"; : > "$BODIES"; run sky konto name "$@"; }
unveraendert() { grep -qxF "alice $DID1 ok" "$K" && ! has "$BODIES" 'updateAccountHandle'; }
neu alice "$NH" --ja; t $(( $? != 0 )) "Handle ohne Nachweis: Abbruch"
unveraendert && has "$OUT" "Typ TXT, Name: _atproto\.$NH  Wert: did=$DID1"; t $(( $? == 0 )) "… nichts geändert, nennt TXT-Name und -Wert"
echo "\"did=$DID2\"" > "$T/txt/_atproto.$NH"; neu alice "$NH" --ja; t $(( $? != 0 )) "falscher TXT: Abbruch"; unveraendert; t $(( $? == 0 )) "… nichts geändert"
echo "$DID1" > "$T/wk/$NH"; neu alice "$NH" --ja; t $(( $? != 0 )) "falscher TXT gewinnt gegen richtigen .well-known"; unveraendert; t $(( $? == 0 )) "… nichts geändert"
printf '"did=%s"\n"did=%s"\n' "$DID1" "$DID2" > "$T/txt/_atproto.$NH"; neu alice "$NH" --ja; t $(( $? != 0 )) "widersprüchliche TXT: Abbruch"; unveraendert && has "$OUT" 'widersprüchliche'; t $(( $? == 0 )) "… klar gemeldet"
rm "$T/txt/_atproto.$NH"; echo "$DID2" > "$T/wk/$NH"; neu alice "$NH" --ja; t $(( $? != 0 )) ".well-known mit anderer DID: Abbruch"; unveraendert; t $(( $? == 0 )) "… nichts geändert"
rm "$T/wk/$NH"
for bad in 'a..b' "x\";y.kurz.example" 'a b.kurz.example' 'sky.example.org' 'x.alice.sky.example.org' '-a.kurz.example' 'a.kurz.example/x' $'a.kurz.example\nb'; do
    neu alice "$bad" --ja; t $(( $? != 0 )) "Handle abgelehnt: $(printf '%q' "$bad")"; unveraendert; t $(( $? == 0 )) "… nichts geändert"
done
printf '"did=%s"\n' "$DID1" > "$T/txt/_atproto.$NH"
neu alice "$NH"; t $(( $? != 0 )) "ohne Terminal und ohne --ja: Abbruch"; unveraendert && has "$T/stdout" "@$H1 → @$NH" && has "$T/stdout" 'gehen danach nicht mehr'; t $(( $? == 0 )) "… zeigt alt und neu, ändert nichts"
HANDLE_CODE=400 neu alice "$NH" --ja; t $(( $? != 0 )) "Dienst lehnt ab: Abbruch"; grep -qxF "alice $DID1 ok" "$K" && has "$OUT" 'HTTP 400'; t $(( $? == 0 )) "… Liste unverändert"
INFO_FAIL=1 neu alice "$NH" --ja; t $(( $? != 0 )) "Dienst nennt Handle nicht: Abbruch"; unveraendert; t $(( $? == 0 )) "… nichts geändert"
# Abbruch in der Mitte: Dienst geändert, Liste nicht
( sky_konto_umtragen() { return 1; }; ARGS=(konto name alice "$NH" --ja); cmd_sky ) > "$T/stdout" 2>&1; t $(( $? != 0 )) "Liste nicht schreibbar: Fehler"
grep -qxF "alice $DID1 ok" "$K" && grep -qxF "$DID1 $NH" "$T/handles"; t $(( $? == 0 )) "… Dienst schon neu, Liste alt"
neu alice "$NH"; t $(( $? == 0 )) "erneuter Aufruf gleicht an ($(tail -n 2 "$OUT" | tr '\n' ' '))"
grep -qxF "$NH $DID1 ok" "$K" && grep -qxF "alice $DID1 alt" "$K" && ! has "$BODIES" 'updateAccountHandle'; t $(( $? == 0 )) "… Liste umgestellt, alter Name reserviert, keine zweite Änderung"
! has "$N" "server_name $H1;" && [ ! -e "$SKY_LE_LIVE/$H1" ]; t $(( $? == 0 )) "… eigener nginx-Block und Zertifikat weg"
! has "$N" "$NH" && [ ! -e "$SKY_LE_LIVE/$NH" ]; t $(( $? == 0 )) "… kein Block/Zertifikat für den fremden Handle"
neu alice "$NH"; t $(( $? == 0 )) "noch einmal: gefahrlos"; grep -qxF "$NH $DID1 ok" "$K" && ! has "$BODIES" 'updateAccountHandle'; t $(( $? == 0 )) "… unverändert"
run sky konto liste; has "$T/stdout" 'alice\.kurz\.example +ok' && ! has "$T/stdout" 'alice\.sky'; t $(( $? == 0 )) "Liste zeigt nur den neuen Handle"
: > "$BODIES"; run sky konto anlegen alice; t $(( $? != 0 )) "alter Name wird nicht an andere vergeben"; ! has "$BODIES" createAccount; t $(( $? == 0 )) "… ohne Anfrage"
: > "$BODIES"; run sky konto sperren alice; t $(( $? != 0 )) "alter Name: Befehl abgelehnt"; has "$OUT" "jetzt: $NH" && [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… nennt den neuen"
: > "$BODIES"; run sky konto sperren "$NH"; t $(( $? == 0 )) "sperren mit neuem Handle"; grep -qxF "$NH $DID1 gesperrt" "$K" && grep -qxF "alice $DID1 alt" "$K"; t $(( $? == 0 )) "… Reservierung bleibt"
run sky konto entsperren "$NH" --ohne-abmelden; t $(( $? == 0 )) "entsperren"
# anderes Konto darf weder den reservierten Namen noch den geführten Handle bekommen
echo "carla $D3 ok" >> "$K"; echo "$D3 carla.sky.example.org" >> "$T/handles"
printf '"did=%s"\n' "$D3" > "$T/txt/_atproto.$NH"
neu carla alice --ja; t $(( $? != 0 )) "reservierter Name nicht für andere"; neu carla "$NH" --ja; t $(( $? != 0 )) "geführter Handle nicht für andere"
grep -qxF "carla $D3 ok" "$K" && ! has "$BODIES" updateAccountHandle; t $(( $? == 0 )) "… nichts geändert"
sed -i '/^carla /d' "$K"
# Rückweg auf den eigenen Namen
NODNS="$H1" neu "$NH" alice --ja; t $(( $? != 0 )) "Rückweg ohne DNS: Abbruch"; grep -qxF "$NH $DID1 ok" "$K" && ! has "$BODIES" updateAccountHandle; t $(( $? == 0 )) "… nichts geändert"
CERT_FAIL=$H1 neu "$NH" alice --ja; t $(( $? != 0 )) "Rückweg ohne Zertifikat: Abbruch"; grep -qxF "$NH $DID1 ok" "$K" && ! has "$BODIES" updateAccountHandle; t $(( $? == 0 )) "… nichts geändert"
: > "$LOG"; neu "$NH" "$H1" --ja; t $(( $? == 0 )) "Rückweg ($(tail -n 2 "$OUT" | tr '\n' ' '))"
has "$BODIES" "updateAccountHandle \{\"did\":\"$DID1\",\"handle\":\"$H1\"\}" && grep -qxF "alice $DID1 ok" "$K" && grep -qxF "$NH $DID1 war" "$K" && [ "$(grep -c "$DID1" "$K")" = 2 ]; t $(( $? == 0 )) "… Liste wie am Anfang (früherer fremder Handle gemerkt)"
has "$T/stdout" "Anmeldung ab jetzt mit dem NEUEN Handle \(@$H1\)"; t $(( $? == 0 )) "… nennt die Anmeldung mit dem neuen Handle"
grep -q "server_name $H1;" "$T/conf.beim" && grep -qF 'location = /.well-known/atproto-did' "$T/conf.beim"; t $(( $? == 0 )) "Nachweis-Block stand schon VOR der Änderung beim Dienst"
has "$N" "server_name $H1;" && [ -s "$SKY_LE_LIVE/$H1/fullchain.pem" ] && has "$LOG" "certbot certonly .*-d $H1"; t $(( $? == 0 )) "… Zertifikat und nginx-Block wieder da"
neu "$NH" alice; t $(( $? == 0 )) "Rückweg noch einmal: gefahrlos (alte fremde Kennung)"
# .well-known-Weg, verlorene Antwort, DNS-Abfrage nicht möglich
rm "$T/txt/_atproto.$NH"; echo "$DID1" > "$T/wk/$NH"
HANDLE_LOST=1 neu alice "@$(echo "$NH" | tr a-z A-Z)" --ja; t $(( $? == 0 )) ".well-known genügt; verlorene Antwort wird nachgesehen"
grep -qxF "$NH $DID1 ok" "$K"; t $(( $? == 0 )) "… umgestellt"
neu "$NH" alice --ja; t $(( $? == 0 )) "zurück"
DIG_FAIL=1 neu alice "$NH" --ja; t $(( $? == 0 )) "DNS-Abfrage nicht möglich: .well-known zählt"; has "$OUT" 'ließ sich nicht abfragen'; t $(( $? == 0 )) "… mit Hinweis"
neu "$NH" alice --ja
WK_CODE=404 neu alice "$NH" --ja; rc=$?; [ $rc != 0 ] && unveraendert; t $(( $? == 0 )) ".well-known mit richtiger DID, aber HTTP 404: abgelehnt"
rm -f "$T/wk/$NH"
echo "\"did=$DID1\"" > "$T/txt/_atproto.sky.example.org"; neu alice sky.example.org --ja; rc=$?; [ $rc != 0 ] && unveraendert && has "$OUT" 'Ungültiger Handle'; t $(( $? == 0 )) "sky.<domain> als Ziel abgelehnt, auch mit Nachweis"
rm "$T/txt/_atproto.sky.example.org"
# Tippfehler bei der Kennung, gesperrtes Konto, Fehlercode
printf '"did=%s"\n' "$DID1" > "$T/txt/_atproto.$NH"; neu alice "$NH" --ja
neu alcie "$NH" --ja; t $(( $? != 0 )) "Tippfehler in der Kennung ist nie „OK“"; has "$OUT" '^OK '; t $(( $? != 0 )) "… keine OK-Meldung"
neu alice "$H1" --ja; : > "$LOG"; sed -i "s/^alice $DID1 ok$/alice $DID1 gesperrt/" "$K"; neu alice "$NH" --ja; t $(( $? != 0 )) "gesperrtes Konto abgelehnt"
has "$OUT" 'zuerst entsperren: ghostnode sky konto entsperren alice' && ! has "$LOG" 'certbot' && ! has "$BODIES" updateAccountHandle; t $(( $? == 0 )) "… mit Befehl, vor jedem Zertifikat"
sed -i "s/^alice $DID1 gesperrt$/alice $DID1 ok/" "$K"
INFO_FAIL=1 neu alice "$NH" --ja; has "$OUT" 'HTTP 000' && ! has "$T/stdout" 'unbound'; t $(( $? == 0 )) "Fehlercode wird ausgegeben"
# Dienst antwortet nicht bzw. mit 5xx: nachsehen statt „nicht geändert“
echo 3 > "$T/late"; HANDLE_LOST=1 neu alice "$NH" --ja; rc=$?; [ $rc = 0 ] && grep -qxF "$NH $DID1 ok" "$K"; t $(( $? == 0 )) "Antwort verloren, Änderung kommt erst später: trotzdem erkannt"
rm -f "$T/late"; neu "$NH" alice --ja
HANDLE_CODE=500 neu alice "$NH" --ja; rc=$?; [ $rc != 0 ] && grep -qxF "alice $DID1 ok" "$K" && has "$OUT" 'Ausgang unklar.*noch einmal ausführen' && ! has "$OUT" 'nicht geändert'; t $(( $? == 0 )) "HTTP 500: Ausgang unklar statt „nicht geändert“"
# eigener Name: bei Ablehnung Nachweis wieder weg
neu alice "$NH" --ja; HANDLE_CODE=400 neu "$NH" alice --ja; rc=$?; [ $rc != 0 ] && grep -q "server_name $H1;" "$T/conf.beim" && ! has "$N" "server_name $H1;" && [ ! -e "$SKY_LE_LIVE/$H1" ]; t $(( $? == 0 )) "abgelehnt: Nachweis-Block und neues Zertifikat zurückgenommen"
neu "$NH" alice --ja; rm -f "$T/txt/_atproto.$NH"
neu alice; t $(( $? != 0 )) "ohne neuen Handle"; neu nobody "$NH" --ja; t $(( $? != 0 )) "unbekanntes Konto"
unset -f dig; cp "$T/konten.vor" "$K"; ( sky_nginx an ) >/dev/null 2>&1

# ---- 9. Backup-Haken
JWT=$(sky_env_val PDS_JWT_SECRET)   # die Abmeldungen oben haben ihn erneuert
H=$CONF_DIR/backup.d/sky.sh
bash -n "$H" && has "$H" 'SKY_BACKUP_FEHLER=1' && ! grep -qF -e "$APW" -e "$PLC" -e "$JWT" "$H"; t $(( $? == 0 )) "Haken: gültig, ohne Geheimnisse"
mkdir -p "$SKY_DATA/actors/ab/$DID1" "$SKY_DATA/blocks/$DID1"
python3 -I -c 'import sqlite3, sys
for p in sys.argv[1:]:
    c = sqlite3.connect(p); c.execute("pragma journal_mode=wal"); c.execute("create table if not exists u(n)"); c.execute("insert into u values (1)"); c.commit()' "$SKY_DATA/account.sqlite" "$SKY_DATA/actors/ab/$DID1/store.sqlite"
echo schluessel > "$SKY_DATA/actors/ab/$DID1/key"; echo bild > "$SKY_DATA/blocks/$DID1/cid"; ln -s /etc/hostname "$SKY_DATA/verweis"
( W=$T/bk; DW=$T/dw; mkdir -p "$W"; SKY_BACKUP_FEHLER=0; . "$H"; [ "$SKY_BACKUP_FEHLER" = 0 ] ); t $(( $? == 0 )) "Haken läuft"
[ "$(tar -tf "$T/bk/sky-daten.tar" | tail -n 1)" = "blocks/$DID1/cid" ]; t $(( $? == 0 )) "Backup: Blobs zuletzt"
awk '/walk\(tar, root, "blocks"\)/{a=NR} /walk\(tar, os.path.join\(root, "blocks"\)/{b=NR} END{exit !(a && b>a)}' "$H"; t $(( $? == 0 )) "Backup: Blobs immer erst nach Datenbanken und Schlüsseln"
has "$LOG" "$SKY_DATA $T/dw/\.arbeit\." && [ -z "$(ls -A "$T/dw")" ]; t $(( $? == 0 )) "Backup: Zwischenkopien im Arbeitsordner der Sicherung (nicht /tmp), danach weg"
L=$(tar -tf "$T/bk/sky-daten.tar" | sort | tr '\n' ' ')
[ "$L" = "account.sqlite actors/ab/$DID1/key actors/ab/$DID1/store.sqlite blocks/$DID1/cid " ]; t $(( $? == 0 )) "Backup: Datenbanken, Kontoschlüssel, Blobs; keine WAL, keine Verweise ($L)"
[ -s "$T/bk/sky.env" ] && [ "$(stat -c %a "$T/bk/sky.env")" = 600 ] && [ -s "$T/bk/sky.konten" ]; t $(( $? == 0 )) "Backup: Server-Schlüssel und Kontenliste"
( W=$T/bk2; DW=$T/dw; mkdir -p "$W"; SKY_BACKUP_FEHLER=0; runuser() { return 1; }; . "$H" 2>/dev/null; [ "$SKY_BACKUP_FEHLER" = 1 ] ); t $(( $? == 0 )) "Fehler wird gemeldet"
rm -f "${SKY_DATA:?}/verweis"

# ---- 10. Update mit Rückfall
OLD=$(sky_image); mkdb alt; : > "$LOG"
NEWD=sha256:$(printf '1%.0s' {1..64})
( SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; BAD_IMAGE=$NEWD; : > "$OUT"; ARGS=(update); cmd_sky ) >/dev/null 2>&1; t $(( $? != 0 )) "neue Version startet nicht: Fehler"
grep -qxF "    image: $OLD" "$C"; t $(( $? == 0 )) "… altes Abbild wieder eingetragen"
[ "$(sql "select v from merk")" = alt ] && [ -f "$SKY_DATA/blocks/$DID1/cid" ] && [ -f "$SKY_DATA/actors/ab/$DID1/key" ]; t $(( $? == 0 )) "… Datenstand von vorher, Blobs erhalten"
has "$OUT" 'zurück auf die vorige'; t $(( $? == 0 )) "… klar gemeldet"
awk '/docker pull/{p=NR} /compose .* down/{if(!d)d=NR} /compose .* up /{if(!u)u=NR} END{exit !(p && p<d && d<u)}' "$LOG"; t $(( $? == 0 )) "Reihenfolge: laden, anhalten + sichern, starten"
ls -d "$SKY_DATA"-defekt-* >/dev/null 2>&1 && [ "$(cat "$(ls -d "$SKY_DATA"-defekt-* | head -n 1)/account.sqlite")" = kaputt ] && has "$OUT" 'defekt-'; t $(( $? == 0 )) "… ersetzter Stand aufbewahrt und genannt"
[ -f "$SKY_DATA-vorher/gelungen" ] && [ -s "$SKY_DATA-vorher/daten.tar" ]; t $(( $? == 0 )) "… Rückfall gelungen markiert"
has "$N" 'proxy_pass'; t $(( $? == 0 )) "Rückfall gelungen: nginx wieder offen"
! ls -d "$SKY_DATA"-neu-* >/dev/null 2>&1; t $(( $? == 0 )) "… kein -neu-Ordner übrig"
grep -qF "$NEWD" "$SKY_DIR/fehlversion"; t $(( $? == 0 )) "gescheiterte Version gemerkt"
: > "$LOG"; ( SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; : > "$OUT"; ARGS=(update); cmd_sky ) >/dev/null 2>&1; t $(( $? == 0 )) "nächtliches Update überspringt sie"
grep -qxF "    image: $OLD" "$C" && ! has "$LOG" "$NEWD|compose .* down" && has "$OUT" 'übersprungen.*--erneut'; t $(( $? == 0 )) "… mit Hinweis, ohne Anhalten, altes Abbild"
run sky status; has "$OUT" 'ersetzter Stand|Ersetzter Stand mit Kontodaten' && has "$OUT" 'übersprungen'; t $(( $? == 0 )) "status nennt -defekt-Ordner und übersprungene Version"

( SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; : > "$OUT"; sky_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*nicht gestartet.*--erneut'; t $(( $? == 0 )) "check meldet die übersprungene Version als Fehler"
( SKY_VERSION=0.4.9001; SKY_DIGEST=$NEWD; : > "$OUT"; sky_check ) >/dev/null 2>&1; ! has "$OUT" 'FAIL .*nicht gestartet'; t $(( $? == 0 )) "… aber nicht, wenn eine andere Version festgelegt ist"
[ -e "$SKY_DIR/fehlversion" ] && run sky update && [ ! -e "$SKY_DIR/fehlversion" ]; t $(( $? == 0 )) "festgelegte Version läuft: alte Merkung gelöscht"
printf '%s\n' "$(SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; sky_image)" > "$SKY_DIR/fehlversion"

# Rückweg scheitert (tar beim Zurückspielen): nichts löschen, nie weiterstarten
upd() { ( SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; : > "$OUT"; ARGS=(update --erneut); cmd_sky ) >"$T/stdout" 2>&1; }   # wie von Hand
mkdb wichtig
( runuser() { local u=$2; shift 3; [[ "$*" == "tar -C "*" -xf -" ]] && return 1; "$@"; }; BAD_IMAGE=$NEWD; upd ); t $(( $? != 0 )) "tar-Fehler beim Rückweg: Fehler"
[ -s "$SKY_DATA-vorher/daten.tar" ] && [ ! -f "$SKY_DATA-vorher/gelungen" ] && [ -e "$SKY_DATA/account.sqlite" ] && [ -f "$SKY_DATA/blocks/$DID1/cid" ]; t $(( $? == 0 )) "… Sicherung offen, Daten nicht gelöscht"
! ls -d "$SKY_DATA"-neu-* >/dev/null 2>&1; t $(( $? == 0 )) "… Fehler beim Entpacken: kein -neu-Ordner bleibt liegen"
( runuser() { local u=$2; shift 3; [[ "$*" == "tar -C "*" -xf -" ]] && return 1; "$@"; }; : > "$LOG"; upd ); t $(( $? != 0 )) "zweites Update bei offener Sicherung: erst zurückspielen, sonst Abbruch"
! has "$LOG" 'docker pull|compose .* up ' && [ -s "$SKY_DATA-vorher/daten.tar" ] && has "$OUT" 'NICHTS überschrieben'; t $(( $? == 0 )) "… nie weitergestartet, nichts überschrieben"
: > "$LOG"; upd; t $(( $? != 0 )) "drittes Update spielt zurück und hört auf"
[ "$(sql "select v from merk")" = wichtig ] && grep -qxF "    image: $OLD" "$C" && [ -f "$SKY_DATA-vorher/gelungen" ] && ! has "$LOG" 'docker pull'; t $(( $? == 0 )) "… Daten und Abbild von vorher"
# Abbruch mittendrin (z. B. Verbindung weg, nachdem die neue Version schon gestartet ist)
mkdb mitte
( BAD_IMAGE=$NEWD; sky_wait() { exit 130; }; upd ); t $(( $? != 0 )) "Abbruch mittendrin"
grep -qF "$NEWD" "$C" && [ -s "$SKY_DATA-vorher/daten.tar" ]; t $(( $? == 0 )) "… neue Version halb eingetragen, Sicherung da"
zu() { has "$N" 'return 503;' && ! has "$N" 'proxy_pass'; }
zu; t $(( $? == 0 )) "… von außen 503: nichts Neues kann ankommen"
run sky_nginx an; zu; t $(( $? == 0 )) "… auch ein anderer Aufruf öffnet nicht"
: > "$BODIES"; run sky konto sperren alice; t $(( $? != 0 )) "Konto-Befehle bei offenem Wechsel abgelehnt"; [ ! -s "$BODIES" ] && has "$OUT" 'Versionswechsel ist offen'; t $(( $? == 0 )) "… ohne Anfrage, mit Hinweis"
FAILS=0; run sky check; t $(( $? != 0 )) "check meldet den offenen Wechsel"; FAILS=0
: > "$LOG"; upd; t $(( $? != 0 )) "zweites Update danach: zurückspielen"
[ "$(sql "select v from merk")" = mitte ] && grep -qxF "    image: $OLD" "$C"; t $(( $? == 0 )) "… alter Stand, nichts verloren"
has "$N" 'proxy_pass'; t $(( $? == 0 )) "… danach wieder offen"
# unvollständige Sicherung (tar bricht beim Sichern ab): alte Version läuft weiter, Daten unberührt
mkdb sicher
( tar() { [[ "$*" != *-cf* ]] && { command tar "$@"; return; }; return 1; }; upd ); t $(( $? != 0 )) "tar-Fehler beim Sichern: Abbruch"
[ "$(sql "select v from merk")" = sicher ] && grep -qxF "    image: $OLD" "$C" && [ ! -e "$SKY_DATA-vorher/daten.tar" ]; t $(( $? == 0 )) "… alte Version, keine halbe Sicherung"
# Konten in der Liste, Datenbank fehlt: nicht starten
mv "$SKY_DATA/account.sqlite" "$T/db.weg"; : > "$LOG"; run sky update; t $(( $? != 0 )) "Datenbank fehlt trotz Konten: Abbruch"
! has "$LOG" 'compose .* up |docker pull' && [ ! -e "$SKY_DATA/account.sqlite" ]; t $(( $? == 0 )) "… nicht gestartet"
mv "$T/db.weg" "$SKY_DATA/account.sqlite"; mkdb alt
( SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; : > "$OUT"; ARGS=(update --erneut); cmd_sky ) >/dev/null 2>&1; t $(( $? == 0 )) "Versionswechsel gelingt (--erneut)"
grep -qF "$NEWD" "$C" && [ ! -e "$SKY_DATA-vorher" ] && [ ! -e "$SKY_DIR/fehlversion" ] && has "$N" 'proxy_pass'; t $(( $? == 0 )) "… neues Abbild, Sicherung aufgeräumt, offen"
# zurück auf den festen Stand für die folgenden Fälle
sed -i "s#^    image: .*#    image: $OLD#" "$C"
# nginx lässt sich nicht schließen: nichts anfassen
mkdb zuerst; : > "$LOG"; NGINX_BAD=1 upd; t $(( $? != 0 )) "Wartungsseite nicht möglich: Abbruch"
! has "$LOG" 'compose .* down|compose .* stop' && [ ! -e "$SKY_DATA-vorher/daten.tar" ] && grep -qxF "    image: $OLD" "$C"; t $(( $? == 0 )) "… nichts geändert"
# Blobs vorher da, jetzt weg: nicht tauschen
mkdb blob; ( sky_wait() { exit 130; }; upd ); mv "$SKY_DATA/blocks" "$T/blocks.weg"; : > "$LOG"; upd; t $(( $? != 0 )) "Blobs fehlen: Zurückspielen bricht ab"
[ -s "$SKY_DATA-vorher/daten.tar" ] && [ ! -f "$SKY_DATA-vorher/gelungen" ] && has "$OUT" 'jetzt fehlen' && ! ls -d "$SKY_DATA"-neu-* >/dev/null 2>&1; t $(( $? == 0 )) "… nichts getauscht, Sicherung offen, kein -neu-Ordner"
mv "$T/blocks.weg" "$SKY_DATA/blocks"; upd; [ "$(sql "select v from merk")" = blob ] && [ -f "$SKY_DATA-vorher/gelungen" ]; t $(( $? == 0 )) "… mit Blobs gelingt es"
# „aus“ während eines offenen Wechsels, dann „an“: zurückspielen, an und offen
mkdb spaeter; ( sky_wait() { exit 130; }; upd ); run sky aus; run sky an; [ ! -e "$SKY_DIR/aus" ] && has "$N" 'proxy_pass' && [ "$(sql "select v from merk")" = spaeter ]; t $(( $? == 0 )) "an nach offenem Wechsel: zurückgespielt, an und offen"
rm -f "${SKY_DIR:?}/fehlversion"
# alte Sicherung wird erst umbenannt, dann gelöscht
mkdir -p "$SKY_DATA-vorher"; echo x > "$SKY_DATA-vorher/daten.tar"; : > "$SKY_DATA-vorher/gelungen"
( rm() { [[ "$*" == *-vorher.alt* && -e "$SKY_DATA-vorher.alt" ]] && exit 9; command rm "$@"; }; sky_snapshot ) >/dev/null 2>&1; [ ! -e "$SKY_DATA-vorher" ] && [ -f "$SKY_DATA-vorher.alt/daten.tar" ]; t $(( $? == 0 )) "alte Sicherung erst umbenannt, dann gelöscht"
command rm -rf "${SKY_DATA:?}-vorher.alt"
[ "$(sky_env_val PDS_JWT_SECRET)" = "$JWT" ] && [ "$(sky_env_val PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX)" = "$PLC" ]; t $(( $? == 0 )) "Schlüssel bleiben beim Update"
cp "$E" "$T/env.ok"; sed -i '/PDS_PLC_ROTATION/d' "$E"; run sky update; t $(( $? != 0 )) "Schlüssel fehlt bei vorhandenen Daten: Abbruch"
! has "$E" 'PDS_PLC_ROTATION'; t $(( $? == 0 )) "… nichts neu erzeugt"; cp "$T/env.ok" "$E"

# ---- 11. Relay/AppView
run sky update --relay=https://relay1.example.net,https://bsky.network --appview=https://api.example.net --appview-did=did:web:api.example.net; t $(( $? == 0 )) "Relay und AppView einstellbar"
grep -qxF "PDS_CRAWLERS='https://relay1.example.net,https://bsky.network'" "$E" && grep -qxF "PDS_BSKY_APP_VIEW_DID='did:web:api.example.net'" "$E" && grep -qxF "SKY_APPVIEW='https://api.example.net'" "$P"; t $(( $? == 0 )) "… gespeichert, auch für die Webseite"
run sky update; grep -qF 'relay1.example.net' "$E"; t $(( $? == 0 )) "… bleiben beim nächsten Lauf"
run sky update --relay=aus; grep -qxF "PDS_CRAWLERS=''" "$E"; t $(( $? == 0 )) "--relay=aus"
run sky update; grep -qxF "PDS_CRAWLERS=''" "$E"; t $(( $? == 0 )) "… bleibt aus"
run sky update "--relay=http://x.example"; t $(( $? != 0 )) "Relay ohne https abgelehnt"
run sky update "--relay=https://x.example';id"; t $(( $? != 0 )) "Einschleusung in die Relay-Adresse abgelehnt"
run sky update --appview=https://api.example.net; t $(( $? != 0 )) "AppView einzeln abgelehnt"; has "$OUT" 'nur zusammen'; t $(( $? == 0 )) "… nur zusammen mit der DID"
run sky update --quatsch; t $(( $? != 0 )) "unbekannte Option"
cp "$E" "$T/env.vor"
for bad in 'https://a.example https://b.example' $'https://a.example\nPDS_INVITE_REQUIRED=false' $'https://a.example\thttps://b.example'; do
    run sky update "--relay=$bad"; t $(( $? != 0 )) "Leerraum/Zeilenumbruch in --relay abgelehnt: $(printf '%q' "$bad")"
done
cmp -s "$E" "$T/env.vor"; t $(( $? == 0 )) "… sky.env unverändert"
( sky_env_text() { echo "PDS_HOSTNAME='halb'"; return 1; }; ARGS=(update); cmd_sky ) >/dev/null 2>&1; t $(( $? != 0 )) "Einstellungen nur halb erzeugt: Abbruch"
cmp -s "$E" "$T/env.vor"; t $(( $? == 0 )) "… sky.env unverändert"

# ---- 12. aus / an / check
: > "$LOG"; run sky aus; t $(( $? == 0 )) "aus"
[ -f "$SKY_DIR/aus" ] && has "$LOG" 'disable --now ghostnode-sky' && has "$N" 'return 503;' && ! has "$N" 'proxy_pass'; t $(( $? == 0 )) "… Dienst aus, nur 503"
: > "$LOG"; run sky_install; t $(( $? == 0 )) "Update bei „aus“: kein Fehler"; ! has "$LOG" '^docker'; t $(( $? == 0 )) "… startet nichts"
run sky konto sperren alice; t $(( $? != 0 )) "Konto-Befehle brauchen den Dienst"
run sky an; t $(( $? == 0 )) "an"; [ ! -e "$SKY_DIR/aus" ] && has "$N" 'proxy_pass'; t $(( $? == 0 )) "… wieder da"
FAILS=0; run sky check; t $(( $? == 0 )) "check ok"; has "$OUT" 'Kontoanlage und Interna von außen gesperrt'; t $(( $? == 0 )) "… prüft die Sperre"
EXT_CODE=200 run sky check; t $(( $? != 0 )) "check meldet offene Sperre"
for offen in reserveKemKey 'oauth-provider/~api/sign-up' internal.pds createAccount; do
    FAILS=0; EXT_OPEN=$offen run sky check; t $(( $? != 0 )) "check merkt: $offen offen"
done
FAILS=0

# ---- 13. entfernen
run sky remove; t $(( $? != 0 )) "remove ohne Bestätigung"; [ -f "$C" ]; t $(( $? == 0 )) "… alles noch da"
run sky remove --ja; t $(( $? == 0 )) "remove --ja"
[ ! -e "$C" ] && [ ! -e "$N" ] && [ ! -e "$P" ] && [ ! -e "$SKY_UNIT_DIR/ghostnode-sky.service" ]; t $(( $? == 0 )) "Dienst, nginx, Webseiten-Datei weg"
[ -f "$E" ] && [ -f "$CONF_DIR/sky.konten" ] && [ -f "$SKY_DATA/account.sqlite" ] && [ -f "$H" ]; t $(( $? == 0 )) "Daten, Schlüssel, Kontenliste und Backup-Haken bleiben"
( sky_installed ); t $(( $? != 0 )) "danach nicht eingerichtet (update richtet nichts ein)"
run sky install; t $(( $? == 0 )) "erneut einrichten"
[ "$(sky_env_val PDS_JWT_SECRET)" = "$JWT" ] && has "$N" 'server_name alice.sky.example.org;'; t $(( $? == 0 )) "… alte Schlüssel und Konten"
run sky remove --ja --daten-loeschen; t $(( $? == 0 )) "remove mit --daten-loeschen"
has "$T/stdout" 'ENDGÜLTIG verloren.*PLC-Rotationsschlüssel'; t $(( $? == 0 )) "… nennt vorher den Verlust"
[ ! -e "$E" ] && [ ! -e "$SKY_DATA" ] && ! ls -d "$SKY_DATA"-* >/dev/null 2>&1 && [ ! -e "$CONF_DIR/sky.konten" ] && [ ! -e "$H" ]; t $(( $? == 0 )) "… alles weg"

# ---- R. echter Benutzerwechsel: Aufruf aus einem 0700-Ordner (nur als root)
if [ "$(command id -u)" = 0 ] && command -v runuser >/dev/null && command id nobody >/dev/null 2>&1; then
    R=$(mktemp -d); chmod 755 "$R"; mkdir -p "$R/root" "$R/data/blocks"; chmod 700 "$R/root"
    (
        unset -f runuser chown id
        SKY_USER=nobody; SKY_DATA=$R/data; SKY_VORHER=$R/vorher; SKY_DIR=$R/opt; mkdir -p "$SKY_DIR"
        chown() { local a=() x; for x in "$@"; do a+=("${x//nobody:nobody/nobody:nogroup}"); done; command chown "${a[@]}"; }
        sky_dc() { return 0; }; sky_wait() { return 0; }
        DID1=$DID1; mkdb echt; echo bild > "$SKY_DATA/blocks/b"; command chown -R nobody:nogroup "$SKY_DATA"
        echo "image: alt" > "$(sky_compose)"
        cd "$R/root" || exit 1
        sky_snapshot || exit 2
        cp "$(sky_compose)" "$SKY_VORHER/docker-compose.yml"
        echo kaputt > "$SKY_DATA/account.sqlite"
        sky_back "$SKY_VORHER/docker-compose.yml" || exit 3
        [ "$(sql 'select v from merk')" = echt ] && [ -f "$SKY_DATA/blocks/b" ] && [ "$(cat "${SKY_DEFEKT:-}/account.sqlite")" = kaputt ] || exit 4
        H=$R/hook.sh; SKY_ENV=$R/env; echo x > "$SKY_ENV"; SKY_KONTEN=$R/konten; sky_hook_text > "$H"
        W=$R/bk; DW=$R/dw; mkdir -p "$W"; SKY_BACKUP_FEHLER=0; . "$H"; [ "$SKY_BACKUP_FEHLER" = 0 ] && tar -tf "$W/sky-daten.tar" > "$R/liste" && grep -qx account.sqlite "$R/liste" || exit 5   # ohne Pipe: „grep -q“ bräche tar ab
    ) >"$T/r.log" 2>&1; rc=$?
    t $(( rc == 0 )) "Sichern, Rückweg und Backup aus 0700-Ordner (Schritt $rc: $(tail -n 3 "$T/r.log" | tr '\n' ' '))"
    rm -rf "${R:?}"
else
    echo "übersprungen: Teil R (braucht root und runuser)"
fi

# ---- 14. Einbindung
has "$RSRC" '^gn_modul_ok 90-sky\.sh && \. "\$GN_MOD_DIR/90-sky\.sh"' && has "$RSRC" '^    sky\) .*cmd_sky'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
has "$RSRC" 'if sky_installed; then \( sky_install \)'; t $(( $? == 0 )) "ghostnode update nur, wenn eingerichtet"
has "$RSRC" 'sky_check   # '; t $(( $? == 0 )) "ghostnode check prüft mit"
has "$RSRC" '\[ "\$CMD" = sky \] && continue'; t $(( $? == 0 )) "eigene Optionen werden an den Befehl durchgereicht"
has "$RSRC" 'sky\) \( sky_install \) ;;' && has "$RSRC" 'sky\) upd_fn sky_installed'; t $(( $? == 0 )) "ghostnode update sky"
CMD=sky; eval "$(root_func gn_lock_readonly)"
ARGS=(konto name a b.kurz.example); ! gn_lock_readonly; t $(( $? == 0 )) "konto name nimmt die Sperre"
ARGS=(status); gn_lock_readonly && ARGS=(check) && gn_lock_readonly && ARGS=(konto liste) && gn_lock_readonly; t $(( $? == 0 )) "status/check/liste ohne globale Sperre"
ARGS=(update); ! gn_lock_readonly && ARGS=(konto anlegen x) && ! gn_lock_readonly && ARGS=(remove) && ! gn_lock_readonly; t $(( $? == 0 )) "Änderungen mit globaler Sperre"

# ---- N. echtes nginx (nur lokal): die Sperren halten auch bei anderen Schreibweisen
NGX=$(type -P nginx || true); [ -n "$NGX" ] || NGX=$( [ -x /usr/sbin/nginx ] && echo /usr/sbin/nginx || true )
if [ -n "$NGX" ] && command -v python3 >/dev/null; then
    unset -f curl openssl
    mkdir -p "$T/ng/logs" "$SKY_LE_LIVE/sky.example.org" "$SKY_LE_LIVE/alice.sky.example.org"
    for h in sky.example.org alice.sky.example.org; do
        openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=$h" -addext "subjectAltName=DNS:$h" -keyout "$SKY_LE_LIVE/$h/privkey.pem" -out "$SKY_LE_LIVE/$h/fullchain.pem" >/dev/null 2>&1
    done
    echo "alice $DID1 ok" > "$CONF_DIR/sky.konten"
    read -r PU P80 P443 < <(python3 -I -c 'import socket
s = [socket.socket() for _ in range(3)]
for x in s: x.bind(("127.0.0.1", 0))
print(*[x.getsockname()[1] for x in s])')
    python3 -I -c 'import http.server, sys
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(s): s.send_response(299); s.send_header("X-Upg", str(s.headers.get("Upgrade"))); s.end_headers()
    do_POST = do_GET
    def log_message(s, *a): pass
http.server.ThreadingHTTPServer(("127.0.0.1", int(sys.argv[1])), H).serve_forever()' "$PU" & SRV_PID=$!
    { echo "pid $T/ng/pid; error_log $T/ng/logs/e.log; daemon off; $([ "$(command id -u)" = 0 ] && echo 'user root;') events {}"
      echo "http { access_log off; client_body_temp_path $T/ng/b; proxy_temp_path $T/ng/p; fastcgi_temp_path $T/ng/f; uwsgi_temp_path $T/ng/u; scgi_temp_path $T/ng/s; server_names_hash_bucket_size 128;"
      SKY_PORT=$PU sky_nginx_conf an | sed -e "s/listen 80;/listen 127.0.0.1:$P80;/" -e "s/listen 443 ssl;/listen 127.0.0.1:$P443 ssl;/" -e '/listen \[::\]/d' -e "s#/var/log/nginx/#$T/ng/logs/#"
      echo "}"; } > "$T/ng/nginx.conf"
    "$NGX" -p "$T/ng" -e "$T/ng/logs/e.log" -c "$T/ng/nginx.conf" -t >/dev/null 2>"$T/ng/t.err"; t $(( $? == 0 )) "nginx -t: erzeugte Konfiguration gültig ($(head -n 2 "$T/ng/t.err"))"
    "$NGX" -p "$T/ng" -e "$T/ng/logs/e.log" -c "$T/ng/nginx.conf" 2>/dev/null & NGX_PID=$!
    for _ in $(seq 1 50); do command curl -sk --noproxy '*' -o /dev/null "https://127.0.0.1:$P443/" 2>/dev/null && break; command sleep 0.1; done
    req() {   # req HOST PFAD [METHODE] → Status (299 = beim Dienst angekommen)
        command curl -sk --noproxy '*' --path-as-is --resolve "$1:$P443:127.0.0.1" -o /dev/null -m 5 -X "${3:-POST}" -w '%{http_code}' "https://$1:$P443$2"
    }
    S=sky.example.org
    for p in com.atproto.server.createAccount com.atproto.server.CreateAccount COM.ATPROTO.SERVER.createaccount/ com.atproto.server.createInviteCode com.atproto.server.createInviteCodes \
             com.atproto.server.reserveSigningKey com.atproto.server.reserveKemKey com.atproto.server.ReserveKemKey internal.pds.recountSpacesMigration INTERNAL.pds.completeSpacesMigration com.atproto.admin.getAccountInfos com.atproto.Admin.deleteAccount com.atproto.identity.updateHandle 'com.atproto.server.createAccount?x=1'; do
        [ "$(req $S "/xrpc/$p")" = 403 ]; t $(( $? == 0 )) "403: /xrpc/$p"
    done
    [ "$(req $S '/@atproto/oauth-provider/~api/sign-up')" = 403 ] && [ "$(req $S '/@atproto/oauth-provider/~api/Sign-Up')" = 403 ] && [ "$(req $S '/@atproto/oauth-provider/~api/update-handle')" = 403 ]; t $(( $? == 0 )) "403: Anlage über die Anmeldeseite"
    for p in '/xrpc/%63om.atproto.server.createAccount' '//xrpc/com.atproto.server.createAccount' '/xrpc//com.atproto.server.createAccount' '/xrpc/x/../com.atproto.server.createAccount' \
             '/xrpc/./com.atproto.server.createAccount' '/%40atproto/oauth-provider/~api/sign-up' '/xrpc%2Fcom.atproto.server.createAccount'; do
        c=$(req $S "$p"); [ "$c" = 400 ] || [ "$c" = 403 ]; t $(( $? == 0 )) "abgewiesen ($c): $p"
    done
    [ "$(req $S /xrpc/com.atproto.server.createSession)" = 299 ] && [ "$(req $S /xrpc/com.atproto.repo.createRecord)" = 299 ] && [ "$(req $S '/xrpc/com.atproto.sync.subscribeRepos?cursor=0' GET)" = 299 ] \
        && [ "$(req $S '/xrpc/app.bsky.feed.getTimeline?cursor=a%3Ab' GET)" = 299 ] && [ "$(req $S /.well-known/oauth-authorization-server GET)" = 299 ]; t $(( $? == 0 )) "normale Aufrufe erreichen den Dienst"
    [ "$(req $S /tls-check GET)" = 404 ]; t $(( $? == 0 )) "tls-check gesperrt"
    upg() { command curl -sk --noproxy '*' --http1.1 --resolve "$S:$P443:127.0.0.1" -m 5 -D - -o /dev/null -H 'Upgrade: websocket' -H 'Connection: upgrade' "https://$S:$P443$1" | tr -d '\r' | sed -n 's/^X-Upg: //Ip'; }
    [ "$(upg /xrpc/com.atproto.sync.subscribeRepos)" = websocket ]; t $(( $? == 0 )) "Upgrade beim Datenstrom"
    [ "$(upg /xrpc/com.atproto.server.describeServer)" = None ] && [ "$(upg /oauth/authorize)" = None ]; t $(( $? == 0 )) "kein Upgrade anderswo"
    [ "$(req alice.sky.example.org /.well-known/atproto-did GET)" = 299 ]; t $(( $? == 0 )) "Handle-Nachweis je Konto"
    [ "$(req alice.sky.example.org /xrpc/com.atproto.server.createAccount)" = 404 ] && [ "$(req fremd.sky.example.org /.well-known/atproto-did GET)" = 404 ]; t $(( $? == 0 )) "Konto-Adresse sonst nichts; unbekannte Unteradresse 404"
else
    echo "übersprungen: Teil N (kein nginx installiert)"
fi

# ---- Startschutz nach einem Neustart des Servers: die Prüfungen der Unit wirklich ausführen
( SKY_UID=997; SKY_GID=996; SKY_VORHER=$T/pre/vorher; SKY_KONTEN=$T/pre/konten; SKY_DATA=$T/pre/daten; mkdir -p "$SKY_VORHER" "$SKY_DATA"; sky_unit_text > "$T/pre/unit"; sky_compose_text > "$T/pre/compose" )
pre() { local z; while IFS= read -r z; do sh -c "${z#ExecStartPre=}" 2>/dev/null || return 1; done < <(grep '^ExecStartPre=' "$T/pre/unit"); }
[ "$(grep -c '^ExecStartPre=' "$T/pre/unit")" = 2 ] && pre; t $(( $? == 0 )) "Unit: startet ohne Konten und ohne offenen Wechsel"
echo x > "$T/pre/vorher/daten.tar"; ! pre; t $(( $? == 0 )) "Unit: offener Versionswechsel → kein Start"
: > "$T/pre/vorher/gelungen"; pre; t $(( $? == 0 )) "Unit: abgeschlossener Wechsel → Start"
echo "alice did:plc:abc ok" > "$T/pre/konten"; ! pre; t $(( $? == 0 )) "Unit: Konten ohne Datenbank → kein Start"
: > "$T/pre/daten/account.sqlite"; pre; t $(( $? == 0 )) "Unit: Konten mit Datenbank → Start"
grep -q '^    restart: on-failure' "$T/pre/compose" && ! grep -q 'restart: always\|unless-stopped' "$T/pre/compose"; t $(( $? == 0 )) "Docker startet den Dienst nach einem Neustart nicht an der Unit vorbei"

echo "sky_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
