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
eval "$(sed -n '/^SKY_[A-Z0-9_]*=/p' "$GN_MOD_DIR/90-sky.sh" | grep -E '^SKY_(VERSION|DIGEST|IMAGE_REPO|PORT|USER|UNIT=|PROJECT|NAME|UPLOAD_MB|RESERVIERT)')"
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
        *" up "*) if [ -n "${BAD_IMAGE:-}" ] && grep -qF "$BAD_IMAGE" "$SKY_DIR/docker-compose.yml"; then echo down > "$T/health"; echo kaputt > "$SKY_DATA/account.sqlite"; else echo up > "$T/health"; fi ;;
        *" down"*) echo down > "$T/health" ;;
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
        https://*) code=${EXT_CODE:-403} ;;
        */_health) [ "$(cat "$T/health" 2>/dev/null)" = up ] && resp='{"version":"0.4.0"}' ;;
        */com.atproto.server.createInviteCode) resp='{"code":"sky-example-org-abcde-fghij"}' ;;
        */com.atproto.server.createAccount)
            case "$body" in
                *'"handle":"team.'*) code=400; resp='{"error":"HandleNotAvailable","message":"Reserved handle"}' ;;
                *'"handle":"voll.'*) code=400; resp='{"error":"HandleNotAvailable","message":"Handle already taken"}' ;;
                *) resp="{\"handle\":\"x\",\"did\":\"${NEXT_DID:-$DID1}\",\"accessJwt\":\"GEHEIMJWT\"}" ;;
            esac ;;
        */com.atproto.admin.updateAccountHandle) code=${HANDLE_CODE:-200}; [ "$code" = 200 ] || resp='{"error":"InvalidRequest"}' ;;
        */com.atproto.admin.*) code=${ADMIN_CODE:-200} ;;
    esac
    if [ -n "$o" ] && [ "$o" != /dev/null ]; then printf '%s' "$resp" > "$o"; elif [ -z "$o" ]; then printf '%s' "$resp"; fi
    [ -z "$w" ] || printf '%s' "$code"
}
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
[ "$(grep -c 'proxy_set_header X-Forwarded-For \$remote_addr;' "$N")" = 2 ] && ! has "$N" 'proxy_add_x_forwarded_for'; t $(( $? == 0 )) "nginx: Absender-IP nur aus der Verbindung"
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

# ---- 8. liste / passwort / sperren / löschen
echo "name.example.net $DID2 ok" >> "$CONF_DIR/sky.konten"   # z. B. später umgezogenes Konto mit fremdem Handle
run sky konto liste; has "$T/stdout" 'alice\.sky\.example\.org +ok' && has "$T/stdout" 'name\.example\.net +ok' && ! has "$T/stdout" 'name\.example\.net\.sky'; t $(( $? == 0 )) "Liste mit eigenem und fremdem Handle"
[[ " $(sky_konto_names | tr '\n' ' ') " != *example.net* ]]; t $(( $? == 0 )) "fremder Handle: kein Zertifikat/nginx-Block"
: > "$BODIES"; : > "$SKY_TTY"; : > "$LOG"; run sky konto passwort alice; t $(( $? == 0 )) "passwort"
PW2=$(sed -n 's/^  Passwort: //p' "$SKY_TTY"); [ -n "$PW2" ] && has "$BODIES" "updateAccountPassword \{\"did\":\"$DID1\",\"password\":\"$PW2\"\}" && ! grep -qF "$PW2" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "… neu, nur am Terminal"
: > "$BODIES"; run sky konto sperren alice; t $(( $? == 0 )) "sperren"
has "$BODIES" "\"did\":\"$DID1\"\},\"takedown\":\{\"applied\":true" && grep -qxF "alice $DID1 gesperrt" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… takedown gesetzt"
: > "$BODIES"; run sky konto entsperren alice; has "$BODIES" '"applied":false\}' && grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "entsperren"
: > "$BODIES"; run sky konto sperren name.example.net; t $(( $? == 0 )) "Konto mit fremdem Handle sperren"
ADMIN_CODE=500 run sky konto sperren alice; t $(( $? != 0 )) "Fehler des Dienstes: Abbruch"; grep -qxF "alice $DID1 ok" "$CONF_DIR/sky.konten"; t $(( $? == 0 )) "… Liste unverändert"
run sky konto sperren nobody; t $(( $? != 0 )) "unbekanntes Konto"
: > "$BODIES"; run sky konto loeschen bob; t $(( $? != 0 )) "löschen ohne Bestätigung abgelehnt"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… keine Anfrage"
run sky konto loeschen bob --ja; t $(( $? == 0 )) "löschen"
grep -q '^bob did.* geloescht$' "$CONF_DIR/sky.konten" && ! has "$N" 'bob.sky' && [ ! -e "$SKY_LE_LIVE/bob.sky.example.org" ]; t $(( $? == 0 )) "… Block und Zertifikat weg"
run sky konto anlegen bob; t $(( $? != 0 )) "gelöschter Name wird nicht neu vergeben"

# ---- 9. Backup-Haken
H=$CONF_DIR/backup.d/sky.sh
bash -n "$H" && has "$H" 'SKY_BACKUP_FEHLER=1' && ! grep -qF -e "$APW" -e "$PLC" -e "$JWT" "$H"; t $(( $? == 0 )) "Haken: gültig, ohne Geheimnisse"
mkdir -p "$SKY_DATA/actors/ab/$DID1" "$SKY_DATA/blocks/$DID1"
python3 -I -c 'import sqlite3, sys
for p in sys.argv[1:]:
    c = sqlite3.connect(p); c.execute("pragma journal_mode=wal"); c.execute("create table if not exists u(n)"); c.execute("insert into u values (1)"); c.commit()' "$SKY_DATA/account.sqlite" "$SKY_DATA/actors/ab/$DID1/store.sqlite"
echo schluessel > "$SKY_DATA/actors/ab/$DID1/key"; echo bild > "$SKY_DATA/blocks/$DID1/cid"; ln -s /etc/hostname "$SKY_DATA/verweis"
( W=$T/bk; mkdir -p "$W"; SKY_BACKUP_FEHLER=0; . "$H"; [ "$SKY_BACKUP_FEHLER" = 0 ] ); t $(( $? == 0 )) "Haken läuft"
L=$(tar -tf "$T/bk/sky-daten.tar" | sort | tr '\n' ' ')
[ "$L" = "account.sqlite actors/ab/$DID1/key actors/ab/$DID1/store.sqlite blocks/$DID1/cid " ]; t $(( $? == 0 )) "Backup: Datenbanken, Kontoschlüssel, Blobs; keine WAL, keine Verweise ($L)"
[ -s "$T/bk/sky.env" ] && [ "$(stat -c %a "$T/bk/sky.env")" = 600 ] && [ -s "$T/bk/sky.konten" ]; t $(( $? == 0 )) "Backup: Server-Schlüssel und Kontenliste"
( W=$T/bk2; mkdir -p "$W"; SKY_BACKUP_FEHLER=0; runuser() { return 1; }; . "$H" 2>/dev/null; [ "$SKY_BACKUP_FEHLER" = 1 ] ); t $(( $? == 0 )) "Fehler wird gemeldet"
rm -f "${SKY_DATA:?}/verweis"

# ---- 10. Update mit Rückfall
OLD=$(sky_image); cp "$C" "$T/compose.alt"; echo alt > "$SKY_DATA/account.sqlite"; rm -f "$SKY_DATA"/account.sqlite-*; : > "$LOG"
NEWD=sha256:$(printf '1%.0s' {1..64})
( SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; BAD_IMAGE=$NEWD; : > "$OUT"; ARGS=(update); cmd_sky ) >/dev/null 2>&1; t $(( $? != 0 )) "neue Version startet nicht: Fehler"
grep -qxF "    image: $OLD" "$C"; t $(( $? == 0 )) "… altes Abbild wieder eingetragen"
[ "$(cat "$SKY_DATA/account.sqlite")" = alt ] && [ -f "$SKY_DATA/blocks/$DID1/cid" ] && [ -f "$SKY_DATA/actors/ab/$DID1/key" ]; t $(( $? == 0 )) "… Datenstand von vorher, Blobs erhalten"
has "$OUT" 'zurück auf die vorige'; t $(( $? == 0 )) "… klar gemeldet"
awk '/docker pull/{p=NR} /compose .* down/{if(!d)d=NR} /compose .* up /{if(!u)u=NR} END{exit !(p && p<d && d<u)}' "$LOG"; t $(( $? == 0 )) "Reihenfolge: laden, anhalten + sichern, starten"
( SKY_VERSION=0.4.9000; SKY_DIGEST=$NEWD; : > "$OUT"; ARGS=(update); cmd_sky ) >/dev/null 2>&1; t $(( $? == 0 )) "Versionswechsel gelingt"
grep -qF "$NEWD" "$C" && [ ! -e "$SKY_DATA-vorher" ]; t $(( $? == 0 )) "… neues Abbild, Sicherung aufgeräumt"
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

# ---- 12. aus / an / check
: > "$LOG"; run sky aus; t $(( $? == 0 )) "aus"
[ -f "$SKY_DIR/aus" ] && has "$LOG" 'disable --now ghostnode-sky' && has "$N" 'return 503;' && ! has "$N" 'proxy_pass'; t $(( $? == 0 )) "… Dienst aus, nur 503"
: > "$LOG"; run sky_install; t $(( $? == 0 )) "Update bei „aus“: kein Fehler"; ! has "$LOG" '^docker'; t $(( $? == 0 )) "… startet nichts"
run sky konto sperren alice; t $(( $? != 0 )) "Konto-Befehle brauchen den Dienst"
run sky an; t $(( $? == 0 )) "an"; [ ! -e "$SKY_DIR/aus" ] && has "$N" 'proxy_pass'; t $(( $? == 0 )) "… wieder da"
FAILS=0; run sky check; t $(( $? == 0 )) "check ok"; has "$OUT" 'Kontoanlage von außen gesperrt'; t $(( $? == 0 )) "… prüft die Sperre"
EXT_CODE=200 run sky check; t $(( $? != 0 )) "check meldet offene Sperre"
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
[ ! -e "$E" ] && [ ! -e "$SKY_DATA" ] && [ ! -e "$CONF_DIR/sky.konten" ] && [ ! -e "$H" ]; t $(( $? == 0 )) "… alles weg"

# ---- 14. Einbindung
has "$RSRC" '^gn_modul_ok 90-sky\.sh && \. "\$GN_MOD_DIR/90-sky\.sh"' && has "$RSRC" '^    sky\) .*cmd_sky'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
has "$RSRC" 'if sky_installed; then \( sky_install \)'; t $(( $? == 0 )) "ghostnode update nur, wenn eingerichtet"
has "$RSRC" 'sky_check   # '; t $(( $? == 0 )) "ghostnode check prüft mit"
has "$RSRC" '\[ "\$CMD" = sky \] && continue'; t $(( $? == 0 )) "eigene Optionen werden an den Befehl durchgereicht"
has "$RSRC" 'sky\) \( sky_install \) ;;' && has "$RSRC" 'sky\) upd_fn sky_installed'; t $(( $? == 0 )) "ghostnode update sky"
CMD=sky; eval "$(root_func gn_lock_readonly)"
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
    def do_GET(s): s.send_response(299); s.end_headers()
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
             com.atproto.server.reserveSigningKey com.atproto.admin.getAccountInfos com.atproto.Admin.deleteAccount com.atproto.identity.updateHandle 'com.atproto.server.createAccount?x=1'; do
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
    [ "$(req alice.sky.example.org /.well-known/atproto-did GET)" = 299 ]; t $(( $? == 0 )) "Handle-Nachweis je Konto"
    [ "$(req alice.sky.example.org /xrpc/com.atproto.server.createAccount)" = 404 ] && [ "$(req fremd.sky.example.org /.well-known/atproto-did GET)" = 404 ]; t $(( $? == 0 )) "Konto-Adresse sonst nichts; unbekannte Unteradresse 404"
else
    echo "übersprungen: Teil N (kein nginx installiert)"
fi

echo "sky_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
