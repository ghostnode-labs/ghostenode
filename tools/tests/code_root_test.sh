#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für GhostCode (Block „gn-code“, server/module/82-code.sh) – nur mit Attrappen: forgejo/systemctl/runuser/curl/certbot/nginx/df sind
# Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc, nie echte Konten.   bash tools/tests/code_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
hasf() { grep -qF -- "$2" "$1"; }
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

GN_MOD_DIR=$HERE/../../server/module
M=$GN_MOD_DIR/82-code.sh
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
GHC_DIR=$T/opt/code; GHC_CONF_DIR=$T/x/gn-code; GHC_DATA=$T/var/ghostnode-code; GHC_UNIT_DIR=$T/systemd; GHC_NGINX_DIR=$T/nginx
GHC_LE_LIVE=$T/le; GHC_ACME=$T/acme; GHC_TMP=$T/tmp; GHC_FREE_DIR=$T; GHC_TTY=$T/tty; GHC_RESOLV=$T/resolv.conf
mkdir -p "$T/opt" "$GHC_UNIT_DIR" "$T/x" "$T/var" "$T/tmp" "$T/rel/v15.0.14"
printf 'nameserver 192.168.1.1\nnameserver 185.12.64.1\nnameserver x;rm\n' > "$GHC_RESOLV"
DOMAIN=example.org; HAS_SYSTEMD=1; FRONT=nginx; NO_TLS=0; LE_EMAIL=x@example.invalid; ARGS=(); FAILS=0
eval "$(root_func save_kv)"
eval "$(root_func ver_gpg)"
eval "$(sed -n '/^GHC_[A-Z0-9_]*=[^$]/p' "$M" | sed 's/[[:space:]]*#.*$//')"
eval "$(sed -n '/^GHC_[A-Z0-9_]*=\${/p' "$M" | sed 's/[[:space:]]*#.*$//')"
GHC_ENV=$CONF_DIR/code.env; GHC_HOOK=$CONF_DIR/backup.d/code.sh
eval "$(root_block code)"
declare -F cmd_code ghc_install ghc_nginx_conf ghc_remove ghc_mirror_add >/dev/null; t $(( $? == 0 )) "gn-code-Block gefunden"

# ---- Festlegungen
[[ "$GHC_VERSION" =~ ^15\.0\.[0-9]+$ ]]; t $(( $? == 0 )) "Version aus der LTS-Linie 15.0.x"
[[ "$GHC_SHA256_AMD64" =~ ^[0-9a-f]{64}$ && "$GHC_SHA256_ARM64" =~ ^[0-9a-f]{64}$ && "$GHC_SHA256_AMD64" != "$GHC_SHA256_ARM64" ]]; t $(( $? == 0 )) "zwei SHA-256 fest eingetragen"
[ "$GHC_GPG_FPR" = EB114F5E6C0DC2BCDD183550A4B61A2DC5923710 ]; t $(( $? == 0 )) "Fingerabdruck wie forgejo.org/download"
[ "$GHC_PORT" = 18150 ] && [ "$(grep -rhE '^[A-Z_]*PORT[A-Z_]*=18150\b' "$GN_MOD_DIR" | wc -l)" = 1 ]; t $(( $? == 0 )) "Port 18150, sonst nirgends vergeben"
for r in $GHC_REPOS; do [[ " vrc_nexus ghostenode node_discord D2_Nexus ghostsozials mastodon pixelfed " == *" $r "* ]] || t 0 "fremdes Repo in der Spiegel-Liste: $r"; done
[ "$(wc -w <<<"$GHC_REPOS")" = 7 ]; t $(( $? == 0 )) "genau die sieben öffentlichen Repos"

# ---- Attrappen
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; FAILS=$((FAILS + 1)); }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
svc() { echo "svc $*" >> "$LOG"; }
is_active() { true; }
need_port() { echo "need_port $*" >> "$LOG"; }
svc_user() { echo "svc_user $*" >> "$LOG"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; }
nginx_h2_listen() { :; }; nginx_h2_on() { echo "    http2 on;"; }
DNS=1; dns_ok() { [ "$DNS" = 1 ]; }
certbot() { echo "certbot $*" >> "$LOG"; mkdir -p "$GHC_LE_LIVE/code.example.org"; echo c > "$GHC_LE_LIVE/code.example.org/fullchain.pem"; echo k > "$GHC_LE_LIVE/code.example.org/privkey.pem"; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
FREE_KB=99999999
df() { echo "Filesystem 1024-blocks Used Available Capacity Mounted"; echo "/dev/vda 100000000 1 $FREE_KB 1% /"; }
dpkg() { if [ "$1" = --print-architecture ]; then echo amd64; else command dpkg "$@"; fi; }
runuser() { echo "runuser $2 ${*:4}" >> "$LOG"; shift 3; "$@"; }
env() { [ "$1" = -i ] && shift; while [[ "${1:-}" == *=* ]]; do shift; done; "$@"; }
GPG=1; ver_gpg() { echo "ver_gpg $3 $4" >> "$LOG"; [ "$GPG" = 1 ]; }

# forgejo-Attrappe (wird „heruntergeladen“): Admins in $T/admins, Schlüssel fest, Passwort/Token nur auf stdout
PW=Einmal-Passwort-XyZ123456789; TOK=$(printf 'a%.0s' {1..40})
cat > "$T/rel/v15.0.14/forgejo-15.0.14-linux-amd64" <<EOS
#!/bin/sh
echo "forgejo \$*" >> "$LOG"
case "\$*" in
    "generate secret SECRET_KEY") echo SK-\$(date +%N)aaaaaaaaaaaaaaaaaaaa ;;
    "generate secret INTERNAL_TOKEN") echo IT-\$(date +%N)aaaaaaaaaaaaaaaaaaaa ;;
    "generate secret JWT_SECRET") echo JW-\$(date +%N)aaaaaaaaaaaaaaaaaaaa ;;
    *"admin user list --admin"*) echo "ID Username Email IsActive"; [ -f "$T/admins" ] && awk '{print NR, \$1, "x", "true"}' "$T/admins" ;;
    *"admin user create"*) n=\$(echo "\$*" | sed 's/.*--username \([^ ]*\).*/\1/'); [ -f "$T/create-bad" ] && { echo "generated random password is '$PW'"; exit 1; }
        echo "\$n" >> "$T/admins"; echo "generated random password is '$PW'"; echo "New user '\$n' has been successfully created!" ;;
    *"generate-access-token"*) echo $TOK ;;
esac
exit 0
EOS
: > "$T/rel/v15.0.14/forgejo-15.0.14-linux-amd64.asc"; : > "$T/rel/key"
GHC_SHA256_AMD64=$(sha256sum "$T/rel/v15.0.14/forgejo-15.0.14-linux-amd64" | awk '{print $1}')
GHC_BASE_URL=file://$T/rel; GHC_KEY_URL=file://$T/rel/key; GHC_KEY_URL2=file://$T/rel/key; GHC_WAIT=1
HEALTH=1; APICODE=200; declare -A RCODE=(); MIG=201; MIG_EMPTY=false
curl() {   # Downloads echt (file://), alles andere Attrappe
    local a url='' o='' m=GET cfg='' data='' w=0 prev=''
    for a in "$@"; do
        case "$prev" in -o) o=$a ;; -X) m=$a ;; --config) cfg=$a ;; --data-binary) [ "$a" = @- ] && data=$(cat) ;; --data) m=POST ;; -w) w=1 ;; esac
        case "$a" in file://*|http://*|https://*) url=$a ;; esac
        prev=$a
    done
    [[ "$url" == file://* ]] && { command curl "$@"; return; }
    echo "curl $m ${url#http://127.0.0.1:18150} ${data}" >> "$LOG"
    [ -n "$cfg" ] && grep -qF "$TOK" "$cfg" && echo "cfg-token $(stat -c %a "$cfg")" >> "$LOG"
    case "$url" in
        */api/healthz) if [ "$HEALTH" = 1 ]; then printf '{\n  "status": "pass",\n'; else printf '{\n  "status": "fail",\n'; fi; return 0 ;;
    esac
    local path=${url#http://127.0.0.1:18150} code body='{}'
    case "$m $path" in
        "GET /api/v1/user") code=$APICODE ;;
        "GET /api/v1/orgs/ghostnode-labs") code=$([ -f "$T/org" ] && echo 200 || echo 404) ;;
        "POST /api/v1/orgs") touch "$T/org"; code=201 ;;
        "POST /api/v1/repos/migrate") local n; n=$(sed 's/.*"repo_name":"\([^"]*\)".*/\1/' <<<"$data"); code=$MIG
            body="{\"mirror\":true,\"empty\":$MIG_EMPTY}"; [ "$MIG" = 201 ] || body='{}'; printf '{"mirror":true,"empty":%s,"mirror_updated":"%s"}' "$MIG_EMPTY" "$(date -u +%FT%TZ)" > "$T/repo-$n" ;;
        "GET /api/v1/repos/ghostnode-labs/"*) local n=${path##*/}; if [ -f "$T/repo-$n" ]; then code=200; body=$(cat "$T/repo-$n"); else code=404; fi ;;
        "DELETE /api/v1/repos/ghostnode-labs/"*) rm -f "$T/repo-${path##*/}"; code=204 ;;
        "POST /api/v1/repos/ghostnode-labs/"*"/mirror-sync") code=200 ;;
        *) code=404 ;;
    esac
    [ -n "$o" ] && [ "$o" != /dev/null ] && printf '%s' "$body" > "$o"
    [ "$w" = 1 ] && printf '%s' "$code"
    return 0
}

# ---- Preflight: 15 GB
FREE_KB=15000000; ( ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "unter 15 GB: install bricht ab"
has "$OUT" 'DIE Zu wenig freier Platz für GhostCode: mindestens 15 GB'; t $(( $? == 0 )) "… mit verständlicher Meldung"
[ ! -e "$GHC_DIR" ] && [ ! -e "$GHC_ENV" ]; t $(( $? == 0 )) "… ohne Änderung"
FREE_KB=99999999

# ---- Download: Prüfsumme und Signatur
( GHC_SHA256_AMD64=$(printf '0%.0s' {1..64}); ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "falsche SHA-256: Abbruch"
has "$OUT" 'Prüfsumme .* stimmt NICHT' && [ ! -e "$GHC_DIR/forgejo" ]; t $(( $? == 0 )) "… nichts installiert"
: > "$OUT"; ( GPG=0; ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "falsche GPG-Signatur: Abbruch"
has "$OUT" 'GPG-Signatur .* stimmt NICHT' && [ ! -e "$GHC_DIR/forgejo" ] && [ -z "$(ls -A "$GHC_TMP")" ]; t $(( $? == 0 )) "… nichts installiert, temporärer Ordner weg"
has "$LOG" "ver_gpg $GHC_GPG_FPR --verify"; t $(( $? == 0 )) "Signatur mit festem Fingerabdruck geprüft"

# ---- Einrichten
: > "$OUT"; : > "$LOG"; : > "$T/tty"; ghc_has_tty() { true; }
( ghc_install ) > "$T/stdout" 2>&1; t $(( $? == 0 )) "install läuft durch ($(tail -n 3 "$OUT"))"
[ -x "$GHC_DIR/forgejo-15.0.14/forgejo" ] && [ "$(readlink "$GHC_DIR/forgejo")" = forgejo-15.0.14/forgejo ] && [ "$(ghc_current)" = 15.0.14 ]; t $(( $? == 0 )) "Programm je Version, Verweis"
has "$LOG" 'need_port 18150' && has "$LOG" 'svc_user gn-code'; t $(( $? == 0 )) "Port und eigener Benutzer"
I=$GHC_CONF_DIR/app.ini
for l in 'HTTP_ADDR = 127.0.0.1' 'HTTP_PORT = 18150' 'ROOT_URL = https://code.example.org/' 'DISABLE_SSH = true' 'START_SSH_SERVER = false' 'DISABLE_REGISTRATION = true' \
    'REQUIRE_SIGNIN_VIEW = false' 'DISABLE_GIT_HOOKS = true' 'DISABLE_WEBHOOKS = true' 'IMPORT_LOCAL_PATHS = false' 'ALLOWED_DOMAINS = github.com' 'ALLOW_LOCALNETWORKS = false' \
    'GLOBAL_TWO_FACTOR_REQUIREMENT = admin' 'MAX_CREATION_LIMIT = 0' 'DEFAULT_PRIVATE = private' 'DISABLE_NEW_PUSH = true' 'DB_TYPE = sqlite3' 'SQLITE_JOURNAL_MODE = WAL' \
    'ENABLE_OPENID_SIGNUP = false' 'ENABLE_AUTO_REGISTRATION = false' 'DISABLE_GRAVATAR = true' 'COOKIE_NAME = session' 'COOKIE_SECURE = true' 'INSTALL_LOCK = true'; do
    grep -qxF "$l" "$I"; t $(( $? == 0 )) "app.ini: $l"
done
for s in actions packages federation mailer cron.update_checker; do awk -v s="[$s]" '$0==s {f=1; next} /^\[/ {f=0} f && $0=="ENABLED = false" {ok=1} END {exit !ok}' "$I"; t $(( $? == 0 )) "app.ini: [$s] aus"; done
[ "$(stat -c %a "$I")" = 640 ] && has "$LOG" 'chown root:gn-code' && [ "$(stat -c %a "$GHC_CONF_DIR")" = 750 ] && [ "$(stat -c %a "$GHC_DATA")" = 700 ]; t $(( $? == 0 )) "app.ini 0640 root:gn-code, Datenordner 0700"
SK1=$(ghc_ini_val SECRET_KEY); [[ "$SK1" == SK-* ]]; t $(( $? == 0 )) "Schlüssel erzeugt"
U=$GHC_UNIT_DIR/ghostnode-code.service
for l in 'User=gn-code' 'NoNewPrivileges=true' 'ProtectSystem=strict' "ReadWritePaths=$GHC_DATA" 'CapabilityBoundingSet=' 'MemoryMax=1G' 'CPUQuota=150%' \
    'IPAddressDeny=10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 169.254.0.0/16 100.64.0.0/10 fc00::/7 fe80::/10' 'IPAddressAllow=localhost 192.168.1.1 185.12.64.1' 'RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK'; do
    grep -qxF "$l" "$U"; t $(( $? == 0 )) "Unit: $l"
done
! grep -qE '^User=root|rm -rf' "$U"; t $(( $? == 0 )) "Unit: nie als root"
E=$CONF_DIR/code.env
[ "$(stat -c %a "$E")" = 600 ] && has "$E" "^CODE_URL='https://code.example.org'$" && has "$E" "^CODE_TOKEN='$TOK'$"; t $(( $? == 0 )) "code.env 0600: Adresse und Token"
has "$LOG" 'generate-access-token --username gn-notfall --token-name gn-root-[0-9]+ --scopes write:organization,write:repository,read:user --raw'; t $(( $? == 0 )) "Token mit engen Rechten (keine Verwaltungsrechte)"
has "$LOG" 'admin user create --username gn-notfall --email gn-notfall@localhost.invalid --admin --must-change-password --random-password'; t $(( $? == 0 )) "Notfall-Admin mit Zufalls-Passwort (nie --password)"
! has "$LOG" ' --password'; t $(( $? == 0 )) "kein Passwort als Argument"
hasf "$T/tty" "$PW" && ! grep -qF "$PW" "$LOG" "$OUT" "$T/stdout" "$E" "$I"; t $(( $? == 0 )) "Einmal-Passwort nur auf dem Terminal"
! grep -qF "$TOK" "$OUT" "$T/stdout" && ! grep -F "$TOK" "$LOG" | grep -q .; t $(( $? == 0 )) "Token nie auf dem Bildschirm, in Argumenten oder Protokollen"
! grep -qF "$SK1" "$OUT" "$T/stdout" "$LOG"; t $(( $? == 0 )) "Schlüssel nie im Protokoll"
grep -E '^cfg-token' "$LOG" | grep -vq ' 600$'; t $(( $? != 0 )) "Token nur über 0600-Datei"
has "$LOG" 'certbot certonly .*-d code.example.org' && has "$LOG" '^systemctl enable ghostnode-code$'; t $(( $? == 0 )) "Zertifikat und Dienst"
! has "$LOG" 'enable --now|^svc enable' && [ "$(grep -c '^svc restart ghostnode-code' "$LOG")" = 1 ]; t $(( $? == 0 )) "genau ein Start"
grep -qxF 'OOMPolicy=continue' "$U"; t $(( $? == 0 )) "Unit: OOMPolicy=continue"
awk '$0=="[oauth2]" {f=1; next} /^\[/ {f=0} f && $0=="ENABLED = false" {ok=1} END {exit !ok}' "$I"; t $(( $? == 0 )) "app.ini: [oauth2] aus"
! grep -qE 'ufw|firewall' "$LOG" && ! grep -qE 'ufw|ssh-keygen' "$M"; t $(( $? == 0 )) "keine Firewall-Änderung in E1"

# ---- Backup-Haken
H=$GHC_HOOK; bash -n "$H" && [ "$(stat -c %a "$H")" = 640 ] && hasf "$H" 'code.db' && hasf "$H" 'CODE_BACKUP_FEHLER=1'; t $(( $? == 0 )) "Backup-Haken"
R=$GHC_DATA/work/data/forgejo-repositories
for r in ghostnode-labs/mastodon ghostnode-labs/eigen; do
    mkdir -p "$R/$r.git/objects/ab" "$R/$r.git/objects/pack" "$R/$r.git/refs/heads"; echo ref > "$R/$r.git/HEAD"; echo c > "$R/$r.git/config"
    echo o > "$R/$r.git/objects/ab/cd"; echo p > "$R/$r.git/objects/pack/x.pack"; echo h > "$R/$r.git/refs/heads/main"; echo pr > "$R/$r.git/packed-refs"
done
mkdir -p "$GHC_DATA/work/data/repo-archive" "$GHC_DATA/work/log"; echo a > "$GHC_DATA/work/data/repo-archive/x.zip"; echo l > "$GHC_DATA/work/log/x.log"
python3 -I -c 'import sqlite3, sys; c = sqlite3.connect(sys.argv[1]); c.execute("pragma journal_mode=wal"); c.execute("create table u(n)"); c.execute("insert into u values (1)")
c.execute("create table repository(id integer primary key, owner_name text, lower_name text, original_url text, is_mirror int)")
c.execute("create table mirror(repo_id int, next_update_unix int)")
c.executemany("insert into repository values (?,?,?,?,?)", [(1, "GhostNode-Labs", "mastodon", "https://github.com/ghostnode-labs/mastodon.git", 1), (2, "ghostnode-labs", "eigen", "", 0), (3, "../x", "y", "", 1)]); c.commit()' "$GHC_DATA/work/data/forgejo.db"
( W=$T/bk; mkdir -p "$W"; CODE_BACKUP_FEHLER=0; . "$H"; [ "$CODE_BACKUP_FEHLER" = 0 ] && [ -s "$W/code.db" ] && [ -s "$W/code-app.ini" ] && tar -tzf "$W/code-daten.tar.gz" > "$T/liste" ); t $(( $? == 0 )) "Backup-Haken läuft"
has "$T/liste" 'mastodon.git/HEAD' && has "$T/liste" 'mastodon.git/config' && has "$T/liste" 'mastodon.git/objects/$' && has "$T/liste" 'mastodon.git/refs/$'; t $(( $? == 0 )) "Backup: Spiegel als Gerüst (HEAD, config, leere Ordner)"
! has "$T/liste" 'mastodon.git/(objects/.|refs/.|packed-refs)'; t $(( $? == 0 )) "Backup: keine Git-Inhalte der Spiegel"
for p in objects/ab/cd objects/pack/x.pack refs/heads/main packed-refs; do grep -q "eigen.git/$p\$" "$T/liste"; t $(( $? == 0 )) "Backup: eigenes Repo vollständig ($p)"; done
! has "$T/liste" 'forgejo\.db|log/x\.log|repo-archive'; t $(( $? == 0 )) "Backup: Protokolle, Rohdatenbank, Quellarchive nicht"
[ "$(cat "$T/bk/code-spiegel.txt")" = "ghostnode-labs/mastodon https://github.com/ghostnode-labs/mastodon.git" ]; t $(( $? == 0 )) "Backup: Spiegel-Liste, unsaubere Namen ausgelassen"
: > "$LOG"; ( W=$T/bk3; mkdir -p "$W"; CODE_BACKUP_FEHLER=0; . "$H" ); has "$LOG" '^runuser gn-code python3' && has "$LOG" '^runuser gn-code tar'; t $(( $? == 0 )) "Backup liest als Dienst-Benutzer"
cp "$GHC_DATA/work/data/forgejo.db" "$T/db.voll"; python3 -I -c 'import sqlite3, sys; c = sqlite3.connect(sys.argv[1]); c.execute("drop table repository"); c.commit()' "$GHC_DATA/work/data/forgejo.db"
( W=$T/bk4; mkdir -p "$W"; CODE_BACKUP_FEHLER=0; . "$H" >/dev/null 2>&1; [ "$CODE_BACKUP_FEHLER" = 1 ] && grep -q 'mastodon.git/objects/ab/cd' <<<"$(tar -tzf "$W/code-daten.tar.gz")" ); t $(( $? == 0 )) "Spiegel-Liste nicht lesbar: Fehler gemeldet und alles gesichert"
cp "$T/db.voll" "$GHC_DATA/work/data/forgejo.db"
( W=$T/bk2; mkdir -p "$W"; CODE_BACKUP_FEHLER=0; echo kaputt > "$T/kaputt.db"; cp "$GHC_DATA/work/data/forgejo.db" "$T/db.ok"; cp "$T/kaputt.db" "$GHC_DATA/work/data/forgejo.db"; . "$H" 2>/dev/null; cp "$T/db.ok" "$GHC_DATA/work/data/forgejo.db"; [ "$CODE_BACKUP_FEHLER" = 1 ] ); t $(( $? == 0 )) "Backup-Fehler wird gemeldet"

# ---- nginx
N=$GHC_NGINX_DIR/sites-available/ghostnode-code.conf
has "$N" 'server_name code.example.org;' && has "$N" 'limit_req_zone' && has "$N" 'limit_conn_zone'; t $(( $? == 0 )) "nginx: eigener Block mit Lastschutz"
has "$N" 'info/refs\|git-upload-pack\|git-receive-pack' && ! awk '/info\/refs/ {f=1} f && /return 403/ {bad=1} f && /^    }/ {f=0} END {exit !bad}' "$N"; t $(( $? == 0 )) "nginx: git über HTTPS ohne Cookie"
for p in archive blame compare commits src/commit graph search; do grep -E 'location ~\*' "$N" | grep -qF "|$p"; [ $? = 0 ] || grep -E 'location ~\*' "$N" | grep -qF "($p"; t $(( $? == 0 )) "nginx: $p nur angemeldet"; done
[ "$(grep -c 'if (\$gncode_gast' "$N")" = 3 ] && has "$N" 'explore/\(users\|code\)\|repo/search\|user/search\|api/'; t $(( $? == 0 )) "nginx: Suche/Explore/API für Gäste gesperrt"
[ "$(grep -c 'client_max_body_size 10m;' "$N")" = 1 ] && [ "$(grep -c 'client_max_body_size 200m;' "$N")" = 1 ] && awk '/info\/refs/ {f=1} f && /client_max_body_size 200m/ {ok=1} f && /^    }/ {f=0} END {exit !ok}' "$N"; t $(( $? == 0 )) "nginx: 10m allgemein, 200m nur für git"
hasf "$N" 'location ~* "^/user/(login/?$|two_factor|' ; t $(( $? == 0 )) "nginx: Anmelde-Grenze auch für /user/login/"
has "$N" 'location = /api/healthz' && has "$N" 'Disallow: /\*/\*/archive/' && has "$N" 'return 301 https://code.example.org'; t $(( $? == 0 )) "nginx: healthz, robots.txt, Umleitung"
has "$N" 'proxy_set_header X-Forwarded-For \$remote_addr;' && ! hasf "$N" 'proxy_add_x_forwarded_for'; t $(( $? == 0 )) "nginx: Absender-IP nur aus der Verbindung"
ghc_nginx_conf code.example.org 0 > "$T/notls.conf"; ! hasf "$T/notls.conf" 'proxy_pass' && hasf "$T/notls.conf" 'return 503;' && ! hasf "$T/notls.conf" 'limit_req_zone'; t $(( $? == 0 )) "ohne Zertifikat nur 503"
REAL=$(type -P nginx)
if [ -n "$REAL" ] && command -v openssl >/dev/null; then
    mkdir -p "$T/ng/le/code.example.org" "$T/ng/logs"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=code.example.org -keyout "$T/ng/le/code.example.org/privkey.pem" -out "$T/ng/le/code.example.org/fullchain.pem" 2>/dev/null
    ( GHC_LE_LIVE=$T/ng/le; nginx_h2_on() { :; }; ghc_nginx_conf code.example.org 1 ) | sed -e 's/listen 80;/listen 127.0.0.1:1;/' -e 's/listen 443 ssl;/listen 127.0.0.1:2 ssl;/' -e '/listen \[::\]/d' -e "s#/var/log/nginx/#$T/ng/logs/#" > "$T/ng/vhost.conf"
    printf 'pid %s/ng/pid;\nevents {}\nhttp { include %s/ng/vhost.conf; }\n' "$T" "$T" > "$T/ng/nginx.conf"
    "$REAL" -p "$T/ng/" -e "$T/ng/logs/err.log" -c "$T/ng/nginx.conf" -t >"$T/ng/t.log" 2>&1; t $(( $? == 0 )) "echter nginx -t: $(tail -n 2 "$T/ng/t.log")"
fi
: > "$OUT"; cp "$N" "$T/vorher.conf"; ( NGINX_OK=0; ghc_nginx code.example.org ); t $(( $? != 0 )) "fehlerhafte nginx-Konfiguration: Fehler"
cmp -s "$N" "$T/vorher.conf" && has "$OUT" 'zurückgenommen'; t $(( $? == 0 )) "… alter Block bleibt"

# ---- wiederholbar: Schlüssel, Konto und Token bleiben
: > "$LOG"; ( ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "zweiter Lauf"
[ "$(ghc_ini_val SECRET_KEY)" = "$SK1" ]; t $(( $? == 0 )) "Schlüssel bleiben"
! has "$LOG" 'generate secret|user create|generate-access-token'; t $(( $? == 0 )) "kein neues Konto, kein neuer Token, keine neuen Schlüssel"
: > "$LOG"; ( APICODE=403; ghc_install ) >/dev/null 2>&1; ! has "$LOG" 'generate-access-token'; t $(( $? == 0 )) "Token bleibt, auch wenn Zwei-Faktor noch fehlt (403)"
: > "$LOG"; ( APICODE=401; ghc_install ) >/dev/null 2>&1; has "$LOG" 'generate-access-token'; t $(( $? == 0 )) "ungültiger Token (401) wird ersetzt"
mv "$I" "$T/ini.weg"; : > "$OUT"; ( ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "app.ini fehlt bei vorhandener Datenbank: Abbruch (keine neuen Schlüssel)"
has "$OUT" 'aus dem Backup' && [ ! -e "$I" ]; t $(( $? == 0 )) "… mit Hinweis aufs Backup"
mv "$T/ini.weg" "$I"
mv "$GHC_DATA/work/data/forgejo.db" "$T/db.weg"; mkdir -p "$GHC_DATA/vorher"; : > "$OUT"; ( ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "abgebrochener Versionswechsel: keine leere neue Datenbank"
mv "$T/db.weg" "$GHC_DATA/work/data/forgejo.db"; rm -rf "$GHC_DATA/vorher"

# ---- ohne Terminal: kein Konto, nur Hinweis (update aus dem Agenten)
( rm -f "$T/admins"; ghc_has_tty() { false; }; : > "$LOG"; : > "$OUT"; ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "ohne Terminal läuft das Update"
! has "$LOG" 'user create' && has "$OUT" 'ghostnode code admin'; t $(( $? == 0 )) "… ohne Konto, mit Hinweis"
( ghc_has_tty() { false; }; ARGS=(admin); cmd_code ) >/dev/null 2>&1; t $(( $? != 0 )) "code admin ohne Terminal: nichts"
: > "$T/tty"; ( ARGS=(admin); cmd_code ) >/dev/null 2>&1; t $(( $? == 0 )) "code admin im Terminal"
[ "$(cat "$T/admins")" = gn-notfall ] && hasf "$T/tty" "$PW"; t $(( $? == 0 )) "… legt den Notfall-Admin an"
: > "$OUT"; ( ARGS=(admin); cmd_code ) >/dev/null 2>&1; [ "$(wc -l < "$T/admins")" = 1 ] && has "$OUT" 'vorhanden'; t $(( $? == 0 )) "… nicht doppelt"
: > "$T/tty"; ( ARGS=(admin neu); cmd_code ) >/dev/null 2>&1; [ "$(tail -n 1 "$T/admins")" = gn-notfall2 ]; t $(( $? == 0 )) "admin neu: zweites Konto"
: > "$T/tty"; touch "$T/create-bad"; ( ARGS=(admin neu); cmd_code ) >/dev/null 2>&1; t $(( $? != 0 )) "Anlegen gescheitert: Fehler"
! hasf "$T/tty" "$PW"; t $(( $? == 0 )) "… kein Passwort eines nicht angelegten Kontos gezeigt"; rm -f "$T/create-bad"

# ---- Versionswechsel mit Rückweg
mkdir -p "$GHC_DIR/forgejo-15.0.13" "$GHC_DIR/forgejo-15.0.12"; cp "$GHC_DIR/forgejo-15.0.14/forgejo" "$GHC_DIR/forgejo-15.0.13/forgejo"; cp "$GHC_DIR/forgejo-15.0.14/forgejo" "$GHC_DIR/forgejo-15.0.12/forgejo"
ln -sfn forgejo-15.0.13/forgejo "$GHC_DIR/forgejo"
python3 -I -c 'import sqlite3, sys; c = sqlite3.connect(sys.argv[1]); c.execute("update u set n=7"); c.commit()' "$GHC_DATA/work/data/forgejo.db"
dbwert() { python3 -I -c 'import sqlite3, sys; print(sqlite3.connect(sys.argv[1]).execute("select n from u").fetchone()[0])' "$GHC_DATA/work/data/forgejo.db"; }
: > "$OUT"; : > "$LOG"
(   ghc_health() { [ "$(readlink "$GHC_DIR/forgejo")" = forgejo-15.0.13/forgejo ]; }
    svc() { echo "svc $*" >> "$LOG"; if [ "$1" = restart ] && [ "$(readlink "$GHC_DIR/forgejo")" = forgejo-15.0.14/forgejo ]; then python3 -I -c 'import sqlite3, sys; c = sqlite3.connect(sys.argv[1]); c.execute("update u set n=99"); c.commit()' "$GHC_DATA/work/data/forgejo.db"; fi; }
    ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "Versionswechsel gescheitert: Fehler"
[ "$(readlink "$GHC_DIR/forgejo")" = forgejo-15.0.13/forgejo ] && [ "$(dbwert)" = 7 ] && has "$OUT" 'zurück auf 15.0.13'; t $(( $? == 0 )) "… Programm UND Datenstand von vorher"
[ ! -e "$GHC_DATA/vorher" ] && [ ! -e "$GHC_CONF_DIR/app.ini.vorher" ]; t $(( $? == 0 )) "… keine Reste"
awk '/^svc stop/ && !s {s=NR} /cp -a/ && !c {c=NR} END {exit !(s && c && s<c)}' "$LOG"; t $(( $? == 0 )) "Sicherung erst nach dem Anhalten"
has "$LOG" 'manager flush-queues' && has "$LOG" "runuser gn-code cp -a $GHC_DATA/work "; t $(( $? == 0 )) "Warteschlangen geleert, Kopie als Dienst-Benutzer"
: > "$LOG"; ( ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "Versionswechsel gelungen"
[ "$(readlink "$GHC_DIR/forgejo")" = forgejo-15.0.14/forgejo ] && [ -d "$GHC_DIR/forgejo-15.0.13" ] && [ ! -e "$GHC_DIR/forgejo-15.0.12" ] && [ ! -e "$GHC_DATA/vorher" ]; t $(( $? == 0 )) "… laufende und vorige Version bleiben"
has "$LOG" 'doctor check'; t $(( $? == 0 )) "… danach doctor check"
ln -sfn forgejo-15.0.13/forgejo "$GHC_DIR/forgejo"; : > "$OUT"; ( du() { echo "999999999 x"; }; ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "kein Platz für die Sicherung: Abbruch"
[ "$(readlink "$GHC_DIR/forgejo")" = forgejo-15.0.13/forgejo ] && has "$OUT" 'läuft weiter'; t $(( $? == 0 )) "… alte Version läuft weiter"
mkdir -p "$GHC_DIR/forgejo-15.0.99"; cp "$GHC_DIR/forgejo-15.0.14/forgejo" "$GHC_DIR/forgejo-15.0.99/forgejo"; ln -sfn forgejo-15.0.99/forgejo "$GHC_DIR/forgejo"
: > "$OUT"; ( ghc_install ) >/dev/null 2>&1; [ "$(readlink "$GHC_DIR/forgejo")" = forgejo-15.0.99/forgejo ] && has "$OUT" 'keine Rückstufung'; t $(( $? == 0 )) "nie eine ältere Version auf neuere Daten"
ln -sfn forgejo-15.0.14/forgejo "$GHC_DIR/forgejo"; rm -rf "$GHC_DIR/forgejo-15.0.99"
: > "$OUT"; DNS=0; rm -rf "$GHC_LE_LIVE"; ( ghc_install ) >/dev/null 2>&1; has "$OUT" 'zeigt \(noch\) nicht'; t $(( $? == 0 )) "ohne DNS nur ein Hinweis"; DNS=1
( ARGS=(--domain=example.org); ghc_host ) >/dev/null 2>&1; t $(( $? != 0 )) "Adresse der Webseite wird abgelehnt"
( ARGS=('--domain=x y;rm'); ghc_host ) >/dev/null 2>&1; t $(( $? != 0 )) "ungültige Adresse abgelehnt"
[ "$(ARGS=(); ghc_host)" = code.example.org ] && [ "$(ARGS=(--domain=git.example.net); ghc_host)" = git.example.net ]; t $(( $? == 0 )) "Standard code.<domain>, --domain= geht vor"

# ---- unterbrochener Versionswechsel (Stromausfall): der nächste Lauf stellt einen guten Stand her
setn() { python3 -I -c 'import sqlite3, sys; c = sqlite3.connect(sys.argv[1]); c.execute("update u set n=?", (int(sys.argv[2]),)); c.commit()' "$GHC_DATA/work/data/forgejo.db" "$1"; }
W_=$GHC_CONF_DIR/wechsel
mkdir -p "$GHC_DIR/forgejo-15.0.13"; cp "$GHC_DIR/forgejo-15.0.14/forgejo" "$GHC_DIR/forgejo-15.0.13/forgejo"
abbruch() {   # Ausgangslage: alt = 15.0.13 (Daten 7), neu = 15.0.14 (Daten halb umgebaut, 99)
    rm -rf "$GHC_DATA/vorher" "$GHC_DATA/kaputt"; setn 7; cp -a "$GHC_DATA/work" "$GHC_DATA/vorher"; setn 99
    cp "$I" "$GHC_CONF_DIR/app.ini.vorher"; echo 15.0.13 > "$W_"; ln -sfn forgejo-15.0.14/forgejo "$GHC_DIR/forgejo"; : > "$OUT"; : > "$LOG"
}
sauber() { [ ! -e "$W_" ] && [ ! -e "$GHC_DATA/vorher" ] && [ ! -e "$GHC_DATA/kaputt" ]; }
alt_gesund() { [ "$(ghc_current)" = 15.0.13 ] && [ "$(dbwert)" = 7 ]; }   # nur der alte Stand mit dem alten Programm ist „gesund“
# Fall A: Abbruch nach dem Umschalten – neue Version läuft nicht
abbruch; ( ghc_health() { alt_gesund; }; GHC_VERSION=15.0.13; ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "Fall A: nächster Lauf gelingt"
alt_gesund && sauber && has "$OUT" 'zurück auf 15.0.13'; t $(( $? == 0 )) "Fall A: Programm und Datenstand von vorher, keine Reste"
# Fall A, neue Version läuft doch: Wechsel ist fertig, Daten bleiben
abbruch; ( ghc_health() { true; }; ghc_install ) >/dev/null 2>&1; [ "$(ghc_current)" = 15.0.14 ] && [ "$(dbwert)" = 99 ] && sauber; t $(( $? == 0 )) "Fall A, neue Version läuft: abgeschlossen, nichts zurückgespielt"
# Fall B: Abbruch in ghc_back – Verweis schon alt, Daten beiseite, „vorher“ noch nicht zurück
abbruch; ln -sfn forgejo-15.0.13/forgejo "$GHC_DIR/forgejo"; mv "$GHC_DATA/work" "$GHC_DATA/kaputt"
( ghc_health() { alt_gesund; }; GHC_VERSION=15.0.13; ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "Fall B: nächster Lauf gelingt"
alt_gesund && sauber; t $(( $? == 0 )) "Fall B: alter Stand zurück"
# Restlücke: „vorher“ ist schon zurück, Verweis noch neu, Dienst läuft nicht
abbruch; rm -rf "$GHC_DATA/work"; mv "$GHC_DATA/vorher" "$GHC_DATA/work"
( ghc_health() { alt_gesund; }; GHC_VERSION=15.0.13; ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "Restlücke: nächster Lauf gelingt"
alt_gesund && sauber && [ ! -e "$GHC_CONF_DIR/app.ini.vorher" ]; t $(( $? == 0 )) "Restlücke: Verweis auf die alte Version"
# echter Abbruch an jeder Stelle von ghc_back, danach erneut
for stelle in 1 2 3 4; do
    abbruch
    ( ghc_health() { false; }; n=0; ghc_as() { if [ "$1" = rm ] || [ "$1" = mv ]; then n=$((n + 1)); [ "$n" -lt "$stelle" ] || exit 9; fi; "$@"; }; ghc_back 15.0.13 ) >/dev/null 2>&1
    ( ghc_health() { alt_gesund; }; GHC_VERSION=15.0.13; ghc_install ) >/dev/null 2>&1; alt_gesund && sauber; t $(( $? == 0 )) "Abbruch in ghc_back an Stelle $stelle: nächster Lauf heilt"
done
# „vorher“ wird bei offenem Wechsel nie überschrieben
abbruch; ( ghc_snapshot ) >/dev/null 2>&1; t $(( $? != 0 )) "offener Wechsel: keine neue Sicherung"
[ "$(python3 -I -c 'import sqlite3, sys; print(sqlite3.connect(sys.argv[1]).execute("select n from u").fetchone()[0])' "$GHC_DATA/vorher/data/forgejo.db")" = 7 ]; t $(( $? == 0 )) "… guter Stand bleibt"
echo 'x;rm' > "$W_"; ( ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "beschädigter Vermerk: Abbruch"; [ -d "$GHC_DATA/vorher" ]; t $(( $? == 0 )) "… ohne Änderung"
abbruch; : > "$W_"; : > "$OUT"; ( ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "leerer Vermerk: Abbruch statt „nichts offen“"
[ -d "$GHC_DATA/vorher" ] && [ "$(dbwert)" = 99 ] && has "$OUT" 'wechsel ist leer'; t $(( $? == 0 )) "… ohne Änderung, mit Anleitung"
# wenig Platz: der Rückweg läuft trotzdem (er schafft Platz)
abbruch; ( ghc_health() { alt_gesund; }; GHC_VERSION=15.0.13; FREE_KB=1000; ghc_install ) >/dev/null 2>&1; alt_gesund && sauber; t $(( $? == 0 )) "Rückweg auch bei voller Platte"
# Vermerk oder Sicherung nicht auf die Platte zu bringen: alte Version läuft weiter
abbruch; rm -rf "$W_" "$GHC_DATA/vorher" "$GHC_CONF_DIR/app.ini.vorher"; setn 7; ln -sfn forgejo-15.0.13/forgejo "$GHC_DIR/forgejo"; cp "$I" "$T/ini.davor"; : > "$LOG"
( sync() { return 1; }; ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "Vermerk nicht gesichert: Abbruch"
alt_gesund && sauber && cmp -s "$I" "$T/ini.davor" && has "$LOG" "restart $GHC_UNIT"; t $(( $? == 0 )) "… alte Version wieder gestartet, nichts umgeschaltet"
( cp() { case "$*" in *vorher.neu*) mkdir -p "$GHC_DATA/vorher.neu"; return 1 ;; esac; command cp "$@"; }; ghc_snapshot ) >/dev/null 2>&1; t $(( $? != 0 )) "Sicherung gescheitert: Fehler"; [ ! -e "$GHC_DATA/vorher.neu" ]; t $(( $? == 0 )) "… kein Rest"
( sync() { if [ "$1" = -f ]; then [ ! -e "$W_" ]; else [ -s "$W_" ]; fi; }; ghc_vermerk 15.0.13 ) >/dev/null 2>&1; t $(( $? == 0 )) "erst die Kopie auf die Platte, dann der Vermerk"; rm -f "$W_"
mkdir "$GHC_DATA/.sicherung-alt" "$GHC_DATA/.sicherung-neu"; touch -d '2 days ago' "$GHC_DATA/.sicherung-alt"; ( ghc_recover ) >/dev/null 2>&1; [ ! -e "$GHC_DATA/.sicherung-alt" ] && [ -d "$GHC_DATA/.sicherung-neu" ]; t $(( $? == 0 )) "alter Backup-Rest weg, laufendes Backup bleibt"; rmdir "$GHC_DATA/.sicherung-neu"
# app.ini nicht schreibbar: die alte bleibt
( ghc_ini_text() { return 1; }; ghc_write_ini h 15.0.14 ) >/dev/null 2>&1; t $(( $? != 0 )) "app.ini nicht schreibbar: Abbruch"; cmp -s "$I" "$T/ini.davor" && ! ls "$GHC_CONF_DIR"/.ini.* >/dev/null 2>&1; t $(( $? == 0 )) "… alte bleibt, kein Rest"
# nach dem Rückweg die nächste Version: normaler Wechsel mit neuer Sicherung
abbruch; ( ghc_health() { alt_gesund; }; GHC_VERSION=15.0.13; ghc_install ) >/dev/null 2>&1
mkdir -p "$GHC_DIR/forgejo-15.0.15"; cp "$GHC_DIR/forgejo-15.0.14/forgejo" "$GHC_DIR/forgejo-15.0.15/forgejo"; : > "$LOG"
( GHC_VERSION=15.0.15; ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "danach nächste Version"
[ "$(ghc_current)" = 15.0.15 ] && sauber && has "$LOG" "cp -a $GHC_DATA/work "; t $(( $? == 0 )) "… mit neuer Sicherung, keine Reste"
mkdir -p "$GHC_DIR/forgejo-15.0.14"; cp "$GHC_DIR/forgejo-15.0.15/forgejo" "$GHC_DIR/forgejo-15.0.14/forgejo"; ln -sfn forgejo-15.0.14/forgejo "$GHC_DIR/forgejo"; rm -rf "$GHC_DIR/forgejo-15.0.15"

# ---- Platz: 15 GB nur bei der Ersteinrichtung
( FREE_KB=3000000; ghc_install ) >/dev/null 2>&1; t $(( $? == 0 )) "Update braucht nur 2 GB"
: > "$OUT"; ( FREE_KB=2000000; ghc_install ) >/dev/null 2>&1; t $(( $? != 0 )) "unter 2 GB: auch das Update bricht ab"
has "$OUT" 'mindestens 2 GB'; t $(( $? == 0 )) "… mit passender Zahl"

# ---- Spiegel
rm -f "$T/org" "$T"/repo-*
mir() { ( ARGS=(mirror "$@"); cmd_code ) >/dev/null 2>&1; }
: > "$LOG"; : > "$OUT"; mir add; t $(( $? == 0 )) "mirror add (alle)"
[ "$(grep -c 'curl POST /api/v1/repos/migrate' "$LOG")" = 7 ] && has "$LOG" 'curl POST /api/v1/orgs \{"username":"ghostnode-labs","visibility":"public"\}'; t $(( $? == 0 )) "Organisation + sieben Spiegel"
[ "$(grep -o 'https://github.com/ghostnode-labs/[A-Za-z0-9_]*\.git' "$LOG" | sort -u | wc -l)" = 7 ]; t $(( $? == 0 )) "Quellen nur github.com/ghostnode-labs"
has "$LOG" '"mirror":true,"mirror_interval":"8h0m0s","private":false,"lfs":false' && ! has "$LOG" 'auth_token|auth_password'; t $(( $? == 0 )) "Pull-Spiegel ohne Zugangsdaten"
! grep -qF "$TOK" "$LOG" "$OUT"; t $(( $? == 0 )) "Token nie in Argumenten oder Ausgabe"
: > "$LOG"; mir add node_discord; ! has "$LOG" 'migrate'; t $(( $? == 0 )) "schon gespiegelt: nichts neu"
: > "$LOG"; mir add d2_nexus; mir add D2_Nexus; t $(( $? == 0 )) "Schreibweise egal"
: > "$OUT"; : > "$LOG"; mir add admin-geheim; t $(( $? != 0 )) "fremder Name abgelehnt"
! has "$LOG" 'curl (POST|DELETE)'; t $(( $? == 0 )) "… ohne Aufruf"
printf '{"mirror":true,"empty":true}' > "$T/repo-mastodon"; : > "$LOG"; mir add mastodon; has "$LOG" 'curl DELETE /api/v1/repos/ghostnode-labs/mastodon' && has "$LOG" 'curl POST /api/v1/repos/migrate'; t $(( $? == 0 )) "leerer Rest eines Fehlversuchs wird ersetzt"
printf '{"mirror":false,"empty":false}' > "$T/repo-pixelfed"; : > "$LOG"; mir add pixelfed; t $(( $? != 0 )) "eigenes Repo gleichen Namens bleibt"
! has "$LOG" 'DELETE|migrate'; t $(( $? == 0 )) "… unberührt"
rm -f "$T/repo-mastodon"; : > "$LOG"; ( MIG_EMPTY=true; ARGS=(mirror add mastodon); cmd_code ) >/dev/null 2>&1; t $(( $? != 0 )) "Abruf gescheitert: Fehler"
has "$LOG" 'curl DELETE /api/v1/repos/ghostnode-labs/mastodon' && [ ! -e "$T/repo-mastodon" ]; t $(( $? == 0 )) "… kein leeres Repo bleibt"
: > "$OUT"; ( APICODE=403; ARGS=(mirror add); cmd_code ) >/dev/null 2>&1; t $(( $? != 0 )) "ohne Zwei-Faktor keine Verwaltung"
has "$OUT" 'Zwei-Faktor einrichten'; t $(( $? == 0 )) "… mit Anleitung"
: > "$LOG"; mir sync node_discord; t $(( $? == 0 )) "mirror sync"; has "$LOG" 'curl POST /api/v1/repos/ghostnode-labs/node_discord/mirror-sync'; t $(( $? == 0 )) "… angestoßen"
: > "$OUT"; : > "$LOG"; ( APICODE=403; ARGS=(mirror status); cmd_code ) >/dev/null 2>&1; t $(( $? == 0 )) "mirror status geht auch ohne Zwei-Faktor"
! has "$LOG" '^cfg-token'; t $(( $? == 0 )) "… liest ohne Token (die öffentliche Ansicht)"
has "$OUT" 'OK node_discord: letzter Abgleich' && has "$OUT" 'WARN mastodon: nicht gespiegelt'; t $(( $? == 0 )) "… Stand je Repo"
printf '{"mirror":true,"empty":false,"mirror_updated":"2020-01-01T00:00:00Z"}' > "$T/repo-node_discord"; : > "$OUT"; mir status node_discord; has "$OUT" 'älter als ein Tag'; t $(( $? == 0 )) "veralteter Spiegel wird gemeldet"
: > "$LOG"; mir remove node_discord < /dev/null; t $(( $? != 0 )) "mirror remove ohne Bestätigung: nichts"; ! has "$LOG" 'DELETE'; t $(( $? == 0 )) "… nicht gelöscht"
mir remove node_discord --ja; t $(( $? == 0 )) "mirror remove --ja"; [ ! -e "$T/repo-node_discord" ]; t $(( $? == 0 )) "… gelöscht"
mir remove admin-geheim --ja; t $(( $? != 0 )) "remove: nur Namen aus der Liste"

# ---- überfällige Abgleiche (Forgejo setzt mirror_updated auch nach Fehlschlag)
due() { python3 -I -c 'import sqlite3, sys, time; c = sqlite3.connect(sys.argv[1]); c.execute("delete from mirror"); c.execute("insert into mirror values (1, ?)", (int(time.time()) + int(sys.argv[2]),)); c.commit()' "$GHC_DATA/work/data/forgejo.db" "$1"; }
printf '{"mirror":true,"empty":false,"mirror_updated":"%s"}' "$(date -u +%FT%TZ)" > "$T/repo-mastodon"
due -7200; : > "$OUT"; : > "$LOG"; mir status mastodon; has "$OUT" 'WARN mastodon: Abgleich überfällig'; t $(( $? == 0 )) "mirror status: überfälliger Termin wird gemeldet"
has "$LOG" '^runuser gn-code python3' && has "$M" 'mode=ro'; t $(( $? == 0 )) "… nur lesend als Dienst-Benutzer"
due -600; : > "$OUT"; mir status mastodon; ! has "$OUT" 'überfällig'; t $(( $? == 0 )) "unter 1 Stunde: keine Warnung"
due 3600; : > "$OUT"; mir status mastodon; ! has "$OUT" 'überfällig'; t $(( $? == 0 )) "Termin in der Zukunft: keine Warnung"
due -7200

# ---- check
: > "$OUT"; FAILS=0
ghc_http() { case "$*" in *admin/users*) echo 401 ;; *sign_up*) echo 403 ;; *archive*) echo 403 ;; *) echo 000 ;; esac; }
mkdir -p "$GHC_LE_LIVE/code.example.org"; echo c > "$GHC_LE_LIVE/code.example.org/fullchain.pem"
ghc_check; [ "$FAILS" = 0 ] && [ "$(grep -c '^OK' "$OUT")" = 5 ]; t $(( $? == 0 )) "check: alles gut ($(cat "$OUT"))"
has "$OUT" 'WARN mastodon: Abgleich überfällig' && ! has "$OUT" 'Namensserver'; t $(( $? == 0 )) "check: überfälliger Spiegel, Namensserver passen"
printf 'nameserver 203.0.113.9\n' > "$T/resolv.neu"; : > "$OUT"; ( GHC_RESOLV=$T/resolv.neu; ghc_check ); has "$OUT" 'Namensserver haben sich geändert'; t $(( $? == 0 )) "check: geänderte Namensserver"
: > "$OUT"; FAILS=0; ghc_http() { echo 200; }; ghc_check; [ "$FAILS" = 3 ]; t $(( $? == 0 )) "check: offene Registrierung/Verwaltung/Lastschutz fallen auf"
FAILS=0

# ---- Befehlszeile
( ARGS=(--quatsch); cmd_code ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannte Option"
( ARGS=(logs --zeilen=x); cmd_code ) >/dev/null 2>&1; t $(( $? != 0 )) "--zeilen= nur Zahlen"
journalctl() { echo "journalctl $*" >> "$LOG"; }; : > "$LOG"; ( ARGS=(logs --zeilen=5); cmd_code ); has "$LOG" 'journalctl -u ghostnode-code -n 5'; t $(( $? == 0 )) "logs"

# ---- entfernen
( ARGS=(remove); cmd_code < /dev/null ) >/dev/null 2>&1; t $(( $? != 0 )) "remove ohne --ja nichts"
[ -f "$E" ] && [ -e "$GHC_DIR/forgejo" ]; t $(( $? == 0 )) "… alles noch da"
( ARGS=(remove --ja); cmd_code ) >/dev/null 2>&1; t $(( $? == 0 )) "remove --ja"
[ ! -e "$N" ] && [ ! -e "$U" ] && [ ! -e "$H" ] && [ ! -e "$GHC_DIR" ]; t $(( $? == 0 )) "Dienst, nginx, Haken, Programm weg"
[ -f "$I" ] && [ -f "$GHC_DATA/work/data/forgejo.db" ] && [ -f "$E" ]; t $(( $? == 0 )) "Daten und Schlüssel bleiben"
( ghc_installed ); t $(( $? != 0 )) "danach nicht eingerichtet (update richtet nicht wieder ein)"
( ghc_install ) >/dev/null 2>&1; [ "$(ghc_ini_val SECRET_KEY)" = "$SK1" ]; t $(( $? == 0 )) "Neu einrichten nimmt Daten und Schlüssel wieder"
( ARGS=(remove --daten-loeschen --ja); cmd_code ) >/dev/null 2>&1; t $(( $? == 0 )) "remove --daten-loeschen"
[ ! -e "$GHC_DATA" ] && [ ! -e "$GHC_CONF_DIR" ] && [ ! -e "$E" ] && [ ! -e "$GHC_DIR" ]; t $(( $? == 0 )) "alles weg"
( ARGS=(remove --ja); cmd_code ) >/dev/null 2>&1; t $(( $? != 0 )) "… danach nichts mehr zu entfernen"

# ---- Einbindung
has "$RSRC" 'if ghc_installed; then \( ghc_install \) \|\| warn'; t $(( $? == 0 )) "ghostnode update nur, wenn eingerichtet, Fehler stoppt nichts"
has "$RSRC" '^gn_modul_ok 82-code\.sh && \. "\$GN_MOD_DIR/82-code\.sh"' && has "$RSRC" '^    code\) .*cmd_code'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
has "$RSRC" 'ghc_check   # ' && has "$RSRC" '\[ "\$CMD" = code \] && continue'; t $(( $? == 0 )) "ghostnode check prüft mit, Optionen durchgereicht"
has "$RSRC" 'matrix push sky code links tempo' && has "$RSRC" 'fdroid sylvan zugang install cli help admin-geraet'; t $(( $? == 0 )) "Tab-Vervollständigung"
has "$RSRC" 'mcp privat cloud git code vpn' && has "$RSRC" '"\$\{CODE_HOST:-\}"'; t $(( $? == 0 )) "DNS kennt code.<domain>"
CMD=code; eval "$(root_func gn_lock_readonly)"
ARGS=(status); gn_lock_readonly && ARGS=(check) && gn_lock_readonly && ARGS=(logs) && gn_lock_readonly && ARGS=(mirror status) && gn_lock_readonly; t $(( $? == 0 )) "status/check/logs/mirror status ohne globale Sperre"
ARGS=(update); ! gn_lock_readonly && ARGS=(remove) && ! gn_lock_readonly && ARGS=(mirror add) && ! gn_lock_readonly && ARGS=(mirror remove x) && ! gn_lock_readonly && ARGS=(mirror sync) && ! gn_lock_readonly; t $(( $? == 0 )) "Änderungen mit globaler Sperre"
grep -q 'Forgejo' "$HERE/../../docs/third-party.md" && grep -qF "$GHC_SHA256_ARM64" "$HERE/../../docs/third-party.md" && grep -qF "forgejo-$(sed -n 's/^GHC_VERSION=//p' "$M")-linux-amd64" "$HERE/../../docs/third-party.md"; t $(( $? == 0 )) "docs/third-party.md nennt Version und Prüfsummen"

echo "code_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
