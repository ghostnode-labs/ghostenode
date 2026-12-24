#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319,SC2016,SC2030,SC2031   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# Tests für „Mailcow statt eigenem Mail-Stack“ in server/ghostnode-root.sh (Block „gn-mailcow“ + Einhängepunkte in gn-postfach/gn-mail/
# gn-mailprog/gn-fw) – nur mit Mocks: kein Docker, kein Git, kein Netz (git/docker/curl/certbot/nginx/ufw/systemctl sind Attrappen, die
# Mailcow-API ist ein kleiner Nachbau), alle Pfade in einem Wegwerf-Ordner. Geprüft: feste Version (Tag + Commit, fail closed), Stufen
# (parallel nur 127.0.0.1 → umschalten → zurueck), mailcow.conf/mailcow.env (Rechte, nie überschrieben), Zertifikat + Hook, nginx
# (kein API-Schlüssel von außen), Start-Passwort ersetzt, OIDC/DKIM nur über Pipes, Geheimnisse nie auf dem Bildschirm oder in
# Befehlszeilen, frisches Backup als Bedingung, alter Stack nur angehalten (nichts gelöscht), Firewall (System-Ports, Docker-Kette),
# System-Mails über no-reply@, Übernahme alter Mails (nur lesen), Entfernen ohne Datenverlust, Update mit Backup.
# Aufruf: bash tools/tests/mailcow_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; if [ -n "${GN_TEST_DEBUG:-}" ]; then tail -n 6 "$OUT" 2>/dev/null | cut -c1-300 | sed "s/^/     out: /"; tail -n 4 "$LOG" 2>/dev/null | cut -c1-300 | sed "s/^/     log: /"; fi; fi; }   # GN_TEST_DEBUG=1 zeigt bei Fehlern die letzten Zeilen
has() { grep -qE -- "$2" "$1"; }
hasf() { grep -qF -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Blöcke
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(sed -n '/^rand() {/p' "$RSRC")"
eval "$(root_func save_kv)"
eval "$(sed -n '/^MCOW_VERSION=/,/^MCOW_COMMIT=/p' "$RSRC")"
eval "$(root_block postfach)"
eval "$(sed -n '/^# >>> gn-mail /,/^# <<< gn-mail$/p' "$RSRC")"
eval "$(root_block mailprog)"
eval "$(root_block mailcow)"
eval "$(root_block fw)"
declare -F mcow_install mcow_switch mcow_back mcow_import mcow_sync mcow_remove mcow_check mcow_status cmd_mailcow mcow_conf_apply mcow_env_write mcow_nginx_text mcow_fetch mcow_api >/dev/null; t $(( $? == 0 )) "gn-mailcow-Block gefunden"
[[ "$MCOW_VERSION" =~ ^20[0-9]{2}-[0-9]{2}[a-z]?$ ]] && [[ "$MCOW_COMMIT" =~ ^[0-9a-f]{40}$ ]] && [ "$MCOW_REPO" = https://github.com/mailcow/mailcow-dockerized ]; t $(( $? == 0 )) "Mailcow: fester Tag + voller Commit, Quelle = offizielles Repository"
mcow_pins_ok; t $(( $? == 0 )) "mcow_pins_ok mit den eingetragenen Werten"
( MCOW_COMMIT=TODO; mcow_pins_ok ); t $(( $? != 0 )) "ohne Commit (TODO) keine Installation"
( MCOW_VERSION=nightly; mcow_pins_ok ); t $(( $? != 0 )) "nightly/Branch-Namen sind kein gültiger Tag"
( MCOW_REPO=https://example.org/fork; mcow_pins_ok ); t $(( $? != 0 )) "fremde Quelle wird abgelehnt"

OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
svc() { echo "svc $*" >> "$LOG"; case "$1" in stop) rm -f "$T/active-$2" ;; start) touch "$T/active-$2" ;; esac; }
is_active() { [ -f "$T/active-$1" ]; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
ufw() { echo "ufw $*" >> "$LOG"; if [ "$1" = status ]; then cat "$T/ufw-status" 2>/dev/null; fi; return 0; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
nginx() { echo "nginx $*" >> "$LOG"; [ ! -f "$T/nginx-bad" ]; }
nginx_site() { echo "nginx_site $*" >> "$LOG"; }
ss() { local p; p=$(printf '%s' "$*" | sed -n 's/.*sport = :\([0-9]*\).*/\1/p'); [ -f "$T/busy-$p" ] && echo "LISTEN 0 4096 0.0.0.0:$p 0.0.0.0:*"; return 0; }
sleep() { :; }
apt-get() { echo "apt-get $*" >> "$LOG"; }
dpkg() { [ "$1" = --print-architecture ] && echo amd64; }
certbot() { echo "certbot $*" >> "$LOG"; return 1; }
dns_ok() { [ -f "$T/dns-$1" ]; }
chown() { echo "chown $*" >> "$LOG"; }
install() { local a=() x skip=0; for x in "$@"; do if [ "$skip" = 1 ]; then skip=0; continue; fi; case "$x" in -o|-g) skip=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }   # ohne Besitzer (kein root im Test)
openssl() { case "$*" in *"-noout -text"*) local f; f=$(printf '%s\n' "$@" | grep -A1 -x -- -in | tail -1); sed 's/^/                DNS:/' "$f.names" 2>/dev/null | paste -sd, - ;; "req "*) local k o; k=$(printf '%s\n' "$@" | grep -A1 -x -- -keyout | tail -1); o=$(printf '%s\n' "$@" | grep -A1 -x -- -out | tail -1); echo SELBST > "$k"; echo SELBST > "$o" ;; *) return 1 ;; esac; }
run_backup() { echo "run_backup" >> "$LOG"; GN_BACKUP_OUT="mock"; [ ! -f "$T/backup-bad" ]; }
mstdn_docker() { echo "mstdn_docker" >> "$LOG"; }
setup_docker_fw() { echo "setup_docker_fw" >> "$LOG"; }
mstdn_installed() { return 1; }; pel_installed() { return 1; }
want() { case "$1" in web|mail) [ ! -f "$T/no-web" ] ;; *) return 1 ;; esac; }
mail_dkim_pub() { echo "MIIBIjANPUBKEY"; }
GIT_URL=$MCOW_REPO; GIT_TAG_COMMIT=$MCOW_COMMIT
git() {
    echo "git $*" >> "$LOG"
    case "$*" in
        "clone "*) local d="${*: -1}"; [ -f "$T/git-bad" ] && return 1; mkdir -p "$d/.git" "$d/data/assets/ssl-example" "$d/helper-scripts"; echo DH > "$d/data/assets/ssl-example/dhparams.pem" ;;
        *"config --get remote.origin.url"*) echo "$GIT_URL" ;;
        *"rev-parse refs/tags/"*) echo "$GIT_TAG_COMMIT" ;;
        *"rev-parse HEAD"*) cat "$T/git-head" 2>/dev/null ;;
        *"checkout "*) echo "${*: -1}" > "$T/git-head"; : > "$MCOW_DIR/docker-compose.yml"; printf '#!/bin/sh\nexit 0\n' > "$MCOW_DIR/helper-scripts/backup_and_restore.sh"; chmod +x "$MCOW_DIR/helper-scripts/backup_and_restore.sh" ;;
        *fetch*) ;;
    esac
}
docker() {
    echo "docker $* [in $(basename "$PWD")]" >> "$LOG"
    case "$*" in
        "compose ps --status running --services") cat "$T/running" 2>/dev/null ;;
        "compose up "*|"compose pull "*) [ ! -f "$T/docker-bad" ] ;;
        "compose exec -T dovecot-mailcow doveadm import "*) [ ! -f "$T/doveadm-bad" ] ;;
        *) return 0 ;;
    esac
}
BODY_N=0
curl() {   # Nachbau der Mailcow-API: Kopfzeilen kommen aus der Datei hinter „-H @“, der Rumpf über stdin
    local a hdr="" url="${*: -1}" post=0 prev="" path body=""
    for a in "$@"; do
        if [ "$prev" = -H ] && [ "${a:0:1}" = @ ]; then hdr=${a:1}; fi
        [ "$a" = POST ] && post=1
        prev=$a
    done
    echo "curl $*" >> "$LOG"
    [ -n "$hdr" ] && { stat -c '%a' "$hdr" >> "$T/hdr-modes"; cat "$hdr" >> "$T/hdr-log"; }
    path=${url#*/api/v1/}
    if [ "$post" = 1 ]; then BODY_N=$(( $(cat "$T/body-n" 2>/dev/null || echo 0) + 1 )); echo "$BODY_N" > "$T/body-n"; cat > "$T/body-$BODY_N.$(printf '%s' "$path" | tr '/' '_')"; fi
    echo "$path" >> "$T/api-paths"
    if [ -f "$T/api-down" ]; then printf '\n502'; return 0; fi
    grep -q "^X-API-Key: $(sed -n "s/^MCOW_API_KEY='\(.*\)'$/\1/p" "$MCOW_ENV")\$" "${hdr:-/dev/null}" || { printf '{"type":"error","msg":"auth"}\n401'; return 0; }
    case "$path" in
        get/status/version) printf '{"version":"%s"}\n200' "$MCOW_VERSION" ;;
        get/dkim/*) cat "$T/dkim-have" 2>/dev/null || printf '{}'; printf '\n200' ;;
        get/*) printf '{}\n200' ;;
        *) if [ -f "$T/api-bad-$(printf '%s' "$path" | tr '/' '_')" ]; then printf '[{"type":"danger","msg":["nein"]}]\n200'; else printf '[{"type":"success","msg":["ok"]}]\n200'; fi ;;
    esac
}
OIDC_SECRET=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
runuser() {   # Webseite als Attrappe (tools/mailcow.php, tools/mailprog.php, tools/inbox-deliver.php)
    echo "runuser $*" >> "$LOG"
    case "$*" in
        *"mailcow.php oidc ensure"*) [ -f "$T/oidc-bad" ] && return 1
            case "$*" in *--rotate*) echo '{"client_id":"gnc_aaaaaaaaaaaaaaaaaaaaaaaa","secret":"gns_'"$OIDC_SECRET"'","created":true,"issuer":"https://example.org","authorize_url":"https://example.org/oauth/authorize","token_url":"https://example.org/oauth/token","userinfo_url":"https://example.org/oauth/userinfo","redirect_url":"https://mail.example.org"}' ;;
                *) echo '{"client_id":"gnc_aaaaaaaaaaaaaaaaaaaaaaaa","secret":"","created":false,"issuer":"https://example.org"}' ;; esac ;;
        *"mailcow.php sync"*) [ -f "$T/sync-bad" ] && { echo "✖ Fehler"; return 1; }; echo "2 angelegt, 0 geändert, 0 umbenannt, 0 gesperrt, 3 Aliasse" ;;
        *"mailcow.php boxes"*) cat "$T/boxes" 2>/dev/null ;;
        *"mailcow.php maildir"*) mkdir -p "$MCOW_IMPORT_DIR/anna@example.org/Maildir/cur" "$MCOW_IMPORT_DIR/bert@example.org/Maildir/cur"; echo m > "$MCOW_IMPORT_DIR/anna@example.org/Maildir/cur/1.gn1.ghostnode:2,S"; echo m > "$MCOW_IMPORT_DIR/bert@example.org/Maildir/cur/2.gn2.ghostnode:2," ;;
        *"mailcow.php status"*) echo "eingerichtet=ja" ;;
        *"mailcow.php oidc remove"*) echo '{"removed":true}' ;;
        *) return 0 ;;
    esac
}
DOMAIN=example.org; APP_USER=ghostnode; WEB_DIR=$T/web; HAS_SYSTEMD=1; YES=1; c_b=; c_0=; TZ_NAME=Europe/Berlin; NO_TLS=0; LE_EMAIL=""; ARGS=()
mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/mailcow.php"; : > "$WEB_DIR/tools/mailprog.php"; : > "$WEB_DIR/tools/inbox-deliver.php"
PF_CONF=$CONF_DIR/postfach.conf; MAIL_CONF=$CONF_DIR/mail.conf; MP_CONF=$CONF_DIR/mailprog.conf
MAIL_DKIM_DIR=$T/dkim; mkdir -p "$MAIL_DKIM_DIR"; DKIM_BODY="PRIVATERDKIMSCHLUESSEL$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')"
printf -- '-----BEGIN PRIVATE KEY-----\n%s\n-----END PRIVATE KEY-----\n' "$DKIM_BODY" > "$MAIL_DKIM_DIR/example.org.gn2026.key"
MAIL_CRON=$T/cron.d/ghostnode-mail; mkdir -p "$T/cron.d"
printf "MAIL_ON='1'\nMAIL_DOMAIN='example.org'\n" > "$MAIL_CONF"; printf "PF_ON='1'\nPF_DOMAIN='post.example.org'\n" > "$PF_CONF"
MCOW_DIR=$T/opt/mailcow; MCOW_CONF=$CONF_DIR/mailcow.conf; MCOW_ENV=$CONF_DIR/mailcow.env; MCOW_PREV=$CONF_DIR/mailcow-vorher.env; MCOW_ADMIN_FILE=$CONF_DIR/mailcow-admin.txt
MCOW_LOG=$T/mailcow.log; MCOW_UNIT_DIR=$T/systemd; MCOW_NGINX_DIR=$T/nginx; MCOW_IMPORT_DIR=$T/import; MCOW_VMAIL_OLD=$T/vmail; MCOW_BACKUP_DIR=$T/backups
MCOW_BACKUP_BIN=$T/ghostnode-backup; MCOW_MSMTPRC=$T/msmtprc; MCOW_CERT_HOOK=$T/le-hooks/ghostnode-mailcow.sh; MCOW_LE_DIR=$T/le; MCOW_STATE=$T/state/mailcow.json
MCOW_RUN_DIR=$T/run; MCOW_MEMINFO=$T/meminfo; MCOW_WAIT=2; DOCKER_PORTS_CONF=$CONF_DIR/docker-ports.conf; RCW_SITE=$MCOW_NGINX_DIR/sites-available/ghostnode-webmail.conf; MP_AUTO_SITE=$MCOW_NGINX_DIR/sites-available/ghostnode-mailauto.conf
mkdir -p "$MCOW_UNIT_DIR" "$MCOW_NGINX_DIR/sites-available" "$MCOW_NGINX_DIR/sites-enabled" "$MCOW_RUN_DIR" "$T/state" "$MCOW_BACKUP_DIR" "$T/opt" "$MCOW_LE_DIR/ghostnode"
printf '#!/bin/sh\nexit 0\n' > "$MCOW_BACKUP_BIN"; chmod +x "$MCOW_BACKUP_BIN"
printf 'MemTotal:       65011712 kB\n' > "$MCOW_MEMINFO"
printf '# Spielserver\n25565\n' > "$DOCKER_PORTS_CONF"
printf 'unbound-mailcow\nmysql-mailcow\nredis-mailcow\nrspamd-mailcow\nphp-fpm-mailcow\nsogo-mailcow\ndovecot-mailcow\npostfix-mailcow\nnginx-mailcow\n' > "$T/running"
echo FULLCHAIN > "$MCOW_LE_DIR/ghostnode/fullchain.pem"; echo PRIVKEY > "$MCOW_LE_DIR/ghostnode/privkey.pem"
printf 'example.org\nmail.example.org\nautoconfig.example.org\nautodiscover.example.org\n' > "$MCOW_LE_DIR/ghostnode/fullchain.pem.names"
envv() { sed -n "s/^$1='\(.*\)'$/\1/p" "$MCOW_ENV"; }
confv() { sed -n "s/^$1=//p" "$MCOW_DIR/mailcow.conf"; }
run() { ( "$@" ) >> "$OUT" 2>&1; }
secrets_clean() {   # kein Geheimnis auf dem Bildschirm, im Befehls-Protokoll oder im eigenen Protokoll
    local s f
    for s in "$(envv MCOW_API_KEY)" "$(envv MCOW_MASTER_PASS)" "$(envv MCOW_NOREPLY_PASS)" "$OIDC_SECRET" "$DKIM_BODY" "$(confv DBPASS)" "$(sed -n 's/^Passwort: //p' "$MCOW_ADMIN_FILE" 2>/dev/null)"; do
        [ -n "$s" ] || continue
        for f in "$OUT" "$LOG" "$MCOW_LOG" "$MCOW_STATE" "$MCOW_CONF"; do [ -f "$f" ] && grep -qF -- "$s" "$f" && { echo "   Geheimnis in $(basename "$f")"; return 1; }; done
    done
    return 0
}

# ---- Vorprüfung
printf 'MemTotal:       4011712 kB\n' > "$MCOW_MEMINFO"
run mcow_install; t $(( $? != 0 )) "RAM < 6 GB → Abbruch"
has "$OUT" 'DIE .*6 GB' && [ ! -e "$MCOW_DIR" ] && [ ! -f "$MCOW_CONF" ] && ! grep -q '^git clone' "$LOG"; t $(( $? == 0 )) "… mit Begründung, nichts geholt, nichts angelegt"
printf 'MemTotal:       65011712 kB\n' > "$MCOW_MEMINFO"
touch "$T/no-web"; run mcow_install; t $(( $? != 0 )) "ohne Webseite auf dem Server kein Mailcow"; rm -f "$T/no-web"
touch "$T/busy-18097"; run mcow_install; t $(( $? != 0 )) "belegter Port 18097 → Abbruch vor der Installation"; rm -f "$T/busy-18097"
[ ! -f "$MCOW_CONF" ]; t $(( $? == 0 )) "abgebrochene Vorprüfung hinterlässt keine Rolle"

# ---- Quelle: falscher Commit → nichts starten
GIT_TAG_COMMIT=0000000000000000000000000000000000000000
: > "$OUT"; run mcow_install; t $(( $? != 0 )) "Tag zeigt auf anderen Commit → Abbruch (fail closed)"
has "$OUT" 'DIE .*statt auf den eingetragenen Commit' && grep -q "^git clone --quiet --no-checkout $MCOW_REPO $MCOW_DIR" "$LOG" && ! grep -q 'docker compose up' "$LOG" && [ ! -f "$MCOW_DIR/mailcow.conf" ] && [ ! -f "$MCOW_ENV" ]; t $(( $? == 0 )) "… kein Container gestartet, keine Geheimnisse erzeugt"
GIT_TAG_COMMIT=$MCOW_COMMIT
GIT_URL=https://example.org/fork.git; : > "$OUT"; run mcow_install; t $(( $? != 0 )) "Checkout mit fremder Quelle wird abgelehnt"; GIT_URL=$MCOW_REPO
rm -f "$MCOW_CONF"

# ---- Installation (parallel)
touch "$T/active-postfix" "$T/active-dovecot" "$T/active-rspamd"
: > "$RCW_SITE"; ln -s "$RCW_SITE" "$MCOW_NGINX_DIR/sites-enabled/ghostnode-webmail.conf"   # Roundcube läuft unter mail.<domain>
: > "$MP_AUTO_SITE"; ln -s "$MP_AUTO_SITE" "$MCOW_NGINX_DIR/sites-enabled/ghostnode-mailauto.conf"
echo "*/2 * * * * root ghostnode mail sync" > "$MAIL_CRON"
: > "$OUT"; : > "$LOG"
run mcow_install; t $(( $? == 0 )) "mcow_install (frisch) läuft durch"
[ "$(cat "$T/git-head")" = "$MCOW_COMMIT" ] && grep -q "checkout --quiet --detach $MCOW_COMMIT" "$LOG" && has "$OUT" "OK Mailcow $MCOW_VERSION \(Commit ${MCOW_COMMIT:0:12}, geprüft\)"; t $(( $? == 0 )) "Quelle: offizielles Repository, genau der eingetragene Commit ausgecheckt"
[ "$(stat -c '%a' "$MCOW_ENV")" = 640 ] && grep -q "chown root:ghostnode $MCOW_ENV" "$LOG"; t $(( $? == 0 )) "mailcow.env: 0640 root:Web-Benutzer"
[[ "$(envv MCOW_API_KEY)" =~ ^[A-Za-z0-9-]{24,128}$ ]] && [[ "$(envv MCOW_MASTER_USER)" =~ ^[a-z0-9]{6,40}$ ]] && [[ "$(envv MCOW_MASTER_PASS)" =~ ^[A-Za-z0-9]{24,128}$ ]] && [[ "$(envv MCOW_NOREPLY_PASS)" =~ ^[A-Za-z0-9]{24,128}$ ]]; t $(( $? == 0 )) "mailcow.env: API-Schlüssel, Master-Benutzer/-Passwort, no-reply-Passwort (Form wie die Webseite sie erwartet)"
[ "$(envv MCOW_LIVE)" = 0 ] && [ "$(envv MCOW_IMAP)" = 127.0.0.1:10993 ] && [ "$(envv MCOW_SMTP)" = 127.0.0.1:10587 ] && [ "$(envv MCOW_API_URL)" = http://127.0.0.1:18097 ] && [ "$(envv MCOW_HOST)" = mail.example.org ]; t $(( $? == 0 )) "mailcow.env: Schalter aus (MCOW_LIVE=0), Ports der parallelen Stufe"
[ "$(stat -c '%a' "$MCOW_DIR/mailcow.conf")" = 600 ] && [ "$(readlink "$MCOW_DIR/.env")" = mailcow.conf ]; t $(( $? == 0 )) "mailcow.conf 0600, .env → mailcow.conf"
[ "$(confv HTTP_BIND)" = 127.0.0.1 ] && [ "$(confv HTTP_PORT)" = 18097 ] && [ "$(confv HTTPS_BIND)" = 127.0.0.1 ] && [ "$(confv SKIP_LETS_ENCRYPT)" = y ] && [ "$(confv HTTP_REDIRECT)" = n ] && [ "$(confv MAILCOW_HOSTNAME)" = mail.example.org ]; t $(( $? == 0 )) "mailcow.conf: Weboberfläche nur 127.0.0.1, kein eigenes Let's Encrypt"
[ "$(confv SMTP_PORT)" = 127.0.0.1:10025 ] && [ "$(confv SMTPS_PORT)" = 127.0.0.1:10465 ] && [ "$(confv SUBMISSION_PORT)" = 127.0.0.1:10587 ] && [ "$(confv IMAPS_PORT)" = 127.0.0.1:10993 ] && [ "$(confv POPS_PORT)" = 127.0.0.1:10995 ] && [ "$(confv SIEVE_PORT)" = 127.0.0.1:14190 ] && [ "$(confv IMAP_PORT)" = 127.0.0.1:10143 ]; t $(( $? == 0 )) "parallel: alle Mail-Ports nur an 127.0.0.1 (Ausweich-Ports)"
! grep -E '^(SMTP|SMTPS|SUBMISSION|IMAP|IMAPS|POP|POPS|SIEVE)_PORT=' "$MCOW_DIR/mailcow.conf" | grep -qvE '=127\.0\.0\.1:'; t $(( $? == 0 )) "parallel: kein Mail-Port öffentlich"
[ "$(confv ENABLE_IPV6)" = false ] && [ "$(confv API_KEY)" = "$(envv MCOW_API_KEY)" ] && [ "$(confv API_ALLOW_FROM)" = 172.22.1.1,127.0.0.1 ] && [ "$(confv DOVECOT_MASTER_USER)" = "$(envv MCOW_MASTER_USER)" ] && [ "$(confv DOVECOT_MASTER_PASS)" = "$(envv MCOW_MASTER_PASS)" ]; t $(( $? == 0 )) "mailcow.conf: IPv6 aus, API nur vom Docker-Gateway, Dovecot-Master aus mailcow.env"
[[ "$(confv DBPASS)" =~ ^[A-Za-z0-9]{32}$ ]] && [ "$(confv DBPASS)" != "$(confv DBROOT)" ] && [ "$(confv SKIP_CLAMD)" = n ]; t $(( $? == 0 )) "eigene Zufallspasswörter für Mailcows Datenbank; ClamAV an (≥ 8 GB RAM)"
[ "$(cat "$MCOW_DIR/data/assets/ssl/cert.pem")" = FULLCHAIN ] && [ "$(cat "$MCOW_DIR/data/assets/ssl/key.pem")" = PRIVKEY ] && [ "$(stat -c '%a' "$MCOW_DIR/data/assets/ssl/key.pem")" = 600 ] && [ -s "$MCOW_DIR/data/assets/ssl/dhparams.pem" ]; t $(( $? == 0 )) "unser Zertifikat (enthält mail.<domain>) als Kopie in data/assets/ssl"
sh -n "$MCOW_CERT_HOOK" && [ -x "$MCOW_CERT_HOOK" ] && hasf "$MCOW_CERT_HOOK" 'docker compose restart postfix-mailcow dovecot-mailcow nginx-mailcow' && hasf "$MCOW_CERT_HOOK" 'DNS:mail.example.org'; t $(( $? == 0 )) "Verlängerungs-Hook: Kopie erneuern + betroffene Container neu starten"
! grep -q '^certbot' "$LOG"; t $(( $? == 0 )) "kein eigenes Zertifikat geholt, wenn mail.<domain> schon im gemeinsamen steht"
grep -q '^docker compose up -d --remove-orphans \[in mailcow\]' "$LOG" && grep -q '^docker compose pull -q' "$LOG" && [ -f "$MCOW_UNIT_DIR/ghostnode-mailcow.service" ] && hasf "$MCOW_UNIT_DIR/ghostnode-mailcow.service" "WorkingDirectory=$MCOW_DIR" && grep -q 'systemctl enable ghostnode-mailcow' "$LOG"; t $(( $? == 0 )) "Container über Docker Compose im Mailcow-Ordner, systemd-Dienst für den Neustart"
! grep -E '^docker compose' "$LOG" | grep -qE 'down|-v( |$)|rm '; t $(( $? == 0 )) "Installation stoppt/löscht nichts"
[ "$(stat -c '%a' "$MCOW_ADMIN_FILE")" = 600 ] && grep -q '^Passwort: [A-Za-z0-9-]\{30,\}$' "$MCOW_ADMIN_FILE" && ls "$T"/body-*.edit_admin >/dev/null 2>&1 && grep -qF "$(sed -n 's/^Passwort: //p' "$MCOW_ADMIN_FILE")" "$T"/body-*.edit_admin; t $(( $? == 0 )) "Start-Passwort (admin/moohoo) sofort ersetzt – neues nur in der 0600-Datei"
has "$OUT" "OK Start-Passwort .* $MCOW_ADMIN_FILE"; t $(( $? == 0 )) "… auf dem Bildschirm nur der Pfad"
[ "$(sort -u "$T/hdr-modes")" = 600 ] && grep -q "^X-API-Key: $(envv MCOW_API_KEY)\$" "$T/hdr-log" && grep -q '^Host: mail.example.org$' "$T/hdr-log" && ! ls "$MCOW_RUN_DIR"/gn-mailcow.* >/dev/null 2>&1; t $(( $? == 0 )) "API: Schlüssel nur in einer 0600-Datei (curl -H @datei), danach gelöscht"
grep '^curl ' "$LOG" | grep -q 'http://127.0.0.1:18097/api/v1/' && ! grep '^curl ' "$LOG" | grep -qvE 'http://127\.0\.0\.1:18097/'; t $(( $? == 0 )) "API-Aufrufe nur an 127.0.0.1"
f=$MCOW_NGINX_DIR/sites-available/ghostnode-mailcow.conf
hasf "$f" 'proxy_pass http://127.0.0.1:18097;' && hasf "$f" 'proxy_set_header X-API-Key "";' && hasf "$f" 'proxy_set_header X-Forwarded-For $remote_addr;' && hasf "$f" "ssl_certificate $MCOW_LE_DIR/ghostnode/fullchain.pem;" && hasf "$f" 'server_name mail.example.org autoconfig.example.org autodiscover.example.org;'; t $(( $? == 0 )) "nginx-Block: nur Weiterleitung an 127.0.0.1, API-Schlüssel von außen nie durchgereicht, echte Besucher-Adresse (nicht anhängbar)"
[ ! -e "$MCOW_NGINX_DIR/sites-enabled/ghostnode-mailcow.conf" ] && [ -L "$MCOW_NGINX_DIR/sites-enabled/ghostnode-webmail.conf" ] && has "$OUT" 'OK nginx: Block für mail.example.org vorbereitet'; t $(( $? == 0 )) "parallel: mail.<domain> bleibt beim bisherigen Webmailer (Block nur vorbereitet)"
grep -q 'mailcow.php oidc ensure --url=https://mail.example.org --base=https://example.org --rotate' "$LOG" && b=$(ls "$T"/body-*.edit_identity-provider) && grep -qF "gns_$OIDC_SECRET" "$b" && grep -qF '"authsource": "generic-oidc"' "$b" && grep -qF '"userinfo_url": "https://example.org/oauth/userinfo"' "$b" && grep -qF '"login_provisioning": false' "$b" && grep -q 'mailcow.php oidc an' "$LOG"; t $(( $? == 0 )) "Anmeldung mit GhostID: OIDC-App → Mailcow (generic-oidc), Geheimnis nur im Rumpf über stdin"
grep -q "^MCOW_OIDC_BASE='https://example.org'$" "$MCOW_CONF"; t $(( $? == 0 )) "Adresse der Webseite für die Anmeldung gemerkt (ändert sie sich, wird der Anbieter neu eingetragen)"
grep -q "MCOW_OIDC='1'" "$MCOW_CONF"; t $(( $? == 0 )) "OIDC als eingerichtet vermerkt"
grep -q 'mailcow.php sync' "$LOG" && has "$OUT" 'OK Abgleich Webseite → Mailcow'; t $(( $? == 0 )) "Abgleich der Postfächer über die Webseite (tools/mailcow.php sync)"
b=$(ls "$T"/body-*.add_dkim_import 2>/dev/null) && grep -qF "$DKIM_BODY" "$b" && grep -qF '"dkim_selector": "gn2026"' "$b" && grep -qF '"domain": "example.org"' "$b" && has "$OUT" 'OK DKIM-Schlüssel übernommen \(Selektor gn2026\)'; t $(( $? == 0 )) "vorhandener DKIM-Schlüssel importiert (Selektor bleibt → DNS bleibt gültig)"
bash -n "$CONF_DIR/backup.d/mailcow.sh" && hasf "$CONF_DIR/backup.d/mailcow.sh" 'helper-scripts/backup_and_restore.sh backup $WAS' && hasf "$CONF_DIR/backup.d/mailcow.sh" 'WAS="$WAS vmail"' && hasf "$CONF_DIR/backup.d/mailcow.sh" 'MAILCOW_BACKUP_FEHLER=1'; t $(( $? == 0 )) "Backup-Hook in backup.d: Mailcows eigenes Sicherungs-Script (+ Postfächer), Fehler wird gemeldet"
grep -q "MCOW_STAGE='parallel'" "$MCOW_CONF" && grep -q "MCOW_INSTALLED='$MCOW_VERSION'" "$MCOW_CONF" && ! mcow_live && ! pf_mcow_live; t $(( $? == 0 )) "Stufe „parallel“ – der bisherige Stack bleibt zuständig"
is_active postfix && is_active dovecot && [ -f "$MAIL_CRON" ] && ! grep -qE '^svc stop|systemctl disable (postfix|dovecot|rspamd)' "$LOG" && ! grep -q '^ufw allow' "$LOG" && ! grep -q 'gn-mailcow' "$DOCKER_PORTS_CONF"; t $(( $? == 0 )) "Installation fasst den bisherigen Stack und die Firewall nicht an"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["stage"]=="parallel" and d["installed"] is True and d["oidc"] is True and set(d)=={"installed","url","domain","version","stage","oidc","imported","switched","updated"}' "$MCOW_STATE"; t $(( $? == 0 )) "Stand-Datei für die Zentrale (ohne Geheimnisse)"
secrets_clean; t $(( $? == 0 )) "kein Geheimnis auf dem Bildschirm, in Befehlszeilen oder Protokollen (API-Schlüssel, Master-/no-reply-/Admin-Passwort, OIDC-Geheimnis, DKIM-Schlüssel, DB-Passwort)"
has "$OUT" 'OK Mailcow läuft parallel' && has "$OUT" 'OK Mailcow-API antwortet'; t $(( $? == 0 )) "Prüfung nach der Installation"

# ---- zweiter Lauf: nichts wird neu erzeugt
e1=$(cksum < "$MCOW_ENV"); c1=$(cksum < "$MCOW_DIR/mailcow.conf"); a1=$(cksum < "$MCOW_ADMIN_FILE"); n1=$(cat "$T/body-n")
: > "$OUT"; : > "$LOG"; echo '{"dkim_selector":"gn2026","pubkey":"MIIBIjANPUBKEY"}' > "$T/dkim-have"
run mcow_install; t $(( $? == 0 )) "mcow_install (zweiter Lauf) läuft durch"
[ "$e1" = "$(cksum < "$MCOW_ENV")" ] && [ "$c1" = "$(cksum < "$MCOW_DIR/mailcow.conf")" ] && [ "$a1" = "$(cksum < "$MCOW_ADMIN_FILE")" ]; t $(( $? == 0 )) "Geheimnisse, mailcow.conf und Admin-Zugang bleiben unverändert"
! grep -q '^git clone' "$LOG" && ! grep -q '^docker compose pull' "$LOG" && ! grep -q 'run_backup' "$LOG" && [ "$n1" = "$(cat "$T/body-n")" ] && ! grep -q -- '--rotate' "$LOG"; t $(( $? == 0 )) "gleiche Version: kein erneutes Holen, kein Schreibaufruf an die API, kein neues OIDC-Geheimnis"
has "$OUT" 'OK DKIM: Mailcow signiert mit dem vorhandenen Schlüssel' && has "$OUT" 'OK Anmeldung mit GhostID: unverändert'; t $(( $? == 0 )) "DKIM und OIDC als unverändert erkannt"

# ---- Versionswechsel: Backup vorher, bei Fehler nichts verändern
sed -i "s/^MCOW_INSTALLED=.*/MCOW_INSTALLED='2026-01'/" "$MCOW_CONF"; touch "$T/backup-bad"; : > "$OUT"; : > "$LOG"
run mcow_install; t $(( $? != 0 )) "Update: Backup schlägt fehl → Abbruch"
grep -q 'run_backup' "$LOG" && ! grep -q '^docker compose' "$LOG" && ! grep -q '^git ' "$LOG" && has "$OUT" 'DIE Backup fehlgeschlagen'; t $(( $? == 0 )) "… vor jeder Änderung (kein fetch, kein pull, kein up)"
rm -f "$T/backup-bad"; : > "$OUT"; : > "$LOG"
run mcow_install; t $(( $? == 0 )) "Update mit Backup läuft durch"
grep -q 'run_backup' "$LOG" && grep -q '^docker compose pull -q' "$LOG" && grep -q "MCOW_INSTALLED='$MCOW_VERSION'" "$MCOW_CONF" && grep -q "MCOW_STAGE='parallel'" "$MCOW_CONF"; t $(( $? == 0 )) "Update: Backup, neue Abbilder, Stufe bleibt (nie von selbst umschalten)"

# ---- API-Fehler: Start-Passwort nicht ersetzt → nicht nach außen freigeben
( MCOW_ADMIN_FILE=$T/kein-admin.txt; touch "$T/api-bad-edit_admin"; : > "$OUT"; sed -i "s/^MCOW_INSTALLED=.*/MCOW_INSTALLED=''/" "$MCOW_CONF"; ( mcow_install ) >> "$OUT" 2>&1 ); t $(( $? != 0 )) "Start-Passwort nicht ersetzbar → Installation bricht ab"
has "$OUT" 'WARN Start-Passwort .* NICHT ersetzt' && [ ! -f "$T/kein-admin.txt" ] && ! grep -q "MCOW_INSTALLED='$MCOW_VERSION'" "$MCOW_CONF"; t $(( $? == 0 )) "… klare Warnung, Rolle gilt nicht als fertig"
rm -f "$T/api-bad-edit_admin"; : > "$OUT"; run mcow_install; t $(( $? == 0 )) "danach läuft die Installation wieder durch"
touch "$T/api-down"; : > "$OUT"; ( mcow_load; mcow_api_wait ); t $(( $? != 0 )) "API antwortet nicht → mcow_api_wait gibt auf"; rm -f "$T/api-down"
( mcow_load; mcow_api GET 'get/../x' ) >/dev/null 2>&1; t $(( $? != 0 )) "mcow_api: nur get/add/edit-Pfade"
( mcow_load; mcow_api POST delete/mailbox </dev/null ) >/dev/null 2>&1; t $(( $? != 0 )) "mcow_api: kein delete"

# ---- Status
st=$(mcow_status 2>&1)
grep -q 'Stufe: *parallel' <<<"$st" && grep -q "fest: $MCOW_VERSION" <<<"$st" && grep -q 'postfix-mailcow *läuft' <<<"$st" && grep -q 'Nächste Schritte' <<<"$st" && ! grep -qF "$(envv MCOW_API_KEY)" <<<"$st"; t $(( $? == 0 )) "status: Stufe, Version, Container, nächste Schritte – ohne Geheimnisse"

# ---- Übernahme alter Mails
printf '5 anna@example.org 1\n6 bert@example.org 2\n7 gesperrt@example.org 0\nx boese;rm@example.org 1\n8 $(touch /tmp/x)@example.org 1\n' > "$T/boxes"
mkdir -p "$MCOW_VMAIL_OLD/u5/Maildir/cur" "$MCOW_VMAIL_OLD/u5/Maildir/new"; echo alt > "$MCOW_VMAIL_OLD/u5/Maildir/cur/1.M1.host:2,S"; touch -d '2026-11-20 12:00:00 UTC' "$MCOW_VMAIL_OLD/u5/Maildir/cur/1.M1.host:2,S"
vm1=$(find "$MCOW_VMAIL_OLD" -type f | sort | xargs cksum)
: > "$OUT"; : > "$LOG"
run mcow_import; t $(( $? == 0 )) "mcow_import läuft durch"
ov=$MCOW_DIR/docker-compose.override.yml
hasf "$ov" "$MCOW_IMPORT_DIR:/ghostnode-import/web:ro" && hasf "$ov" "$MCOW_VMAIL_OLD:/ghostnode-import/vmail:ro" && grep -q '^docker compose up -d dovecot-mailcow' "$LOG"; t $(( $? == 0 )) "alte Maildirs + Zwischenablage nur lesbar im Dovecot-Container (override)"
grep -qF 'docker compose exec -T dovecot-mailcow doveadm import -s -u anna@example.org maildir:/ghostnode-import/vmail/u5/Maildir  all' "$LOG"; t $(( $? == 0 )) "altes Maildir /var/vmail/u<ID> → doveadm import"
grep -qF 'doveadm import -s -u anna@example.org maildir:/ghostnode-import/web/anna@example.org/Maildir  BEFORE 20-Nov-2026' "$LOG"; t $(( $? == 0 )) "Mails der Webseite: nur was älter ist als das alte Maildir (keine Doppelten)"
grep -qF 'doveadm import -s -u bert@example.org maildir:/ghostnode-import/web/bert@example.org/Maildir  all' "$LOG" && ! grep -q 'doveadm import.*vmail/u6' "$LOG"; t $(( $? == 0 )) "ohne altes Maildir: alle Mails aus der Webseite"
! grep -q 'gesperrt@' "$LOG" && ! grep -q 'boese' "$LOG" && ! grep -q 'touch /tmp/x' "$LOG" && [ "$(grep -c 'doveadm import' "$LOG")" = 3 ]; t $(( $? == 0 )) "gesperrte Postfächer und ungültige Zeilen werden übersprungen (keine Einschleusung)"
[ "$vm1" = "$(find "$MCOW_VMAIL_OLD" -type f | sort | xargs cksum)" ] && ! grep -qE '(^| )rm ' "$LOG"; t $(( $? == 0 )) "Quelle bleibt unverändert"
grep -q "MCOW_IMPORTED='[1-9][0-9]*'" "$MCOW_CONF"; t $(( $? == 0 )) "Zeitpunkt der Übernahme vermerkt"
touch "$T/doveadm-bad"; : > "$OUT"; run mcow_import; t $(( $? != 0 )) "doveadm-Fehler → Rückgabe ≠ 0"; has "$OUT" 'WARN Alte Mails: .* mit Fehlern'; t $(( $? == 0 )) "… mit Hinweis"; rm -f "$T/doveadm-bad"
echo "# von Hand" > "$ov"; : > "$OUT"; run mcow_import; t $(( $? != 0 )) "fremde docker-compose.override.yml wird nicht überschrieben"; [ "$(cat "$ov")" = "# von Hand" ]; t $(( $? == 0 )) "… bleibt wie sie ist"; rm -f "$ov"

# ---- Umschalten: Bedingungen
: > "$OUT"; : > "$LOG"
run mcow_switch; t $(( $? != 0 )) "umschalten ohne frisches Backup → Abbruch"
has "$OUT" 'DIE Vor dem Umschalten bitte ein frisches Backup' && is_active postfix && grep -q "MCOW_STAGE='parallel'" "$MCOW_CONF" && [ "$(confv SMTP_PORT)" = 127.0.0.1:10025 ] && ! grep -q '^svc stop' "$LOG"; t $(( $? == 0 )) "… nichts verändert"
echo backup > "$MCOW_BACKUP_DIR/ghostnode-alt.tar.age"; touch -d '2 days ago' "$MCOW_BACKUP_DIR/ghostnode-alt.tar.age"
: > "$OUT"; run mcow_switch; t $(( $? != 0 )) "zwei Tage altes Backup genügt nicht"
echo backup > "$MCOW_BACKUP_DIR/ghostnode-neu.tar.age"
mv "$MCOW_LE_DIR/ghostnode/fullchain.pem.names" "$T/names.weg"; : > "$OUT"
run mcow_switch; t $(( $? != 0 )) "umschalten ohne gültiges Zertifikat für mail.<domain> → Abbruch"; mv "$T/names.weg" "$MCOW_LE_DIR/ghostnode/fullchain.pem.names"
touch "$T/api-down"; : > "$OUT"; run mcow_switch; t $(( $? != 0 )) "umschalten ohne erreichbare API → Abbruch"; rm -f "$T/api-down"
touch "$T/sync-bad"; : > "$OUT"; : > "$LOG"; run mcow_switch; t $(( $? != 0 )) "Abgleich fehlgeschlagen → nicht umschalten"; rm -f "$T/sync-bad"
is_active postfix && ! grep -q '^svc stop' "$LOG" && grep -q "MCOW_STAGE='parallel'" "$MCOW_CONF"; t $(( $? == 0 )) "… alter Stack läuft weiter"
( YES=0; mcow_switch ) >> "$OUT" 2>&1 </dev/null; t $(( $? != 0 )) "ohne Terminal und ohne --yes keine Umschaltung"

# ---- Umschalten: Ports noch belegt → zurückrollen
touch "$T/busy-25"; : > "$OUT"; : > "$LOG"
run mcow_switch; t $(( $? != 0 )) "Port 25 nach dem Anhalten noch belegt → Abbruch"
is_active postfix && is_active dovecot && [ -f "$MAIL_CRON" ] && grep -q "MCOW_STAGE='parallel'" "$MCOW_CONF" && [ "$(confv SMTP_PORT)" = 127.0.0.1:10025 ] && [ "$(envv MCOW_LIVE)" = 0 ] && has "$OUT" 'DIE Port\(s\) 25 sind noch belegt'; t $(( $? == 0 )) "… alter Stack wieder gestartet, Mailcow bleibt parallel"
rm -f "$T/busy-25"
touch "$T/docker-bad"; : > "$OUT"; run mcow_switch; t $(( $? != 0 )) "Mailcow lässt sich nicht an die Ports binden → Abbruch"
is_active postfix && grep -q "MCOW_STAGE='parallel'" "$MCOW_CONF" && [ "$(confv SMTP_PORT)" = 127.0.0.1:10025 ] && [ "$(envv MCOW_LIVE)" = 0 ]; t $(( $? == 0 )) "… zurückgerollt"
rm -f "$T/docker-bad"

# ---- Umschalten
printf 'Status: active\n\nTo                         Action      From\n--                         ------      ----\n25/tcp                     ALLOW       Anywhere                   # Mailserver (SMTP)\n993/tcp                    ALLOW       Anywhere\n' > "$T/ufw-status"
echo "# alt: SMTP-Anbieter" > "$MCOW_MSMTPRC"
: > "$OUT"; : > "$LOG"
run mcow_switch; t $(( $? == 0 )) "mcow_switch läuft durch"
! is_active postfix && ! is_active dovecot && ! is_active rspamd && grep -q 'systemctl disable postfix' "$LOG" && grep -q 'systemctl disable dovecot' "$LOG" && grep -q "MCOW_WAS_ACTIVE='postfix dovecot rspamd'" "$MCOW_CONF"; t $(( $? == 0 )) "bisheriger Stack angehalten + abgemeldet (was lief, ist gemerkt)"
! grep -qE 'apt-get (remove|purge)|rm -rf' "$LOG" && [ -f "$MCOW_VMAIL_OLD/u5/Maildir/cur/1.M1.host:2,S" ] && [ -f "$RCW_SITE" ] && [ -f "$MP_AUTO_SITE" ] && [ -f "$MAIL_CONF" ]; t $(( $? == 0 )) "nichts deinstalliert, nichts gelöscht (Maildirs, Einstellungen, nginx-Dateien bleiben)"
[ ! -f "$MAIL_CRON" ] && [ -f "$MAIL_CRON.pause" ]; t $(( $? == 0 )) "Cron des alten Stacks pausiert (Datei bleibt)"
[ "$(confv SMTP_PORT)" = 0.0.0.0:25 ] && [ "$(confv SMTPS_PORT)" = 0.0.0.0:465 ] && [ "$(confv SUBMISSION_PORT)" = 0.0.0.0:587 ] && [ "$(confv IMAPS_PORT)" = 0.0.0.0:993 ] && [ "$(confv POPS_PORT)" = 0.0.0.0:995 ] && [ "$(confv SIEVE_PORT)" = 0.0.0.0:4190 ]; t $(( $? == 0 )) "Mailcow bekommt 25/465/587/993/995/4190"
[ "$(confv IMAP_PORT)" = 127.0.0.1:10143 ] && [ "$(confv POP_PORT)" = 127.0.0.1:10110 ] && [ "$(confv ENABLE_IPV6)" = false ] && ! grep -E '^(SMTP|SMTPS|SUBMISSION|IMAP|IMAPS|POP|POPS|SIEVE)_PORT=' "$MCOW_DIR/mailcow.conf" | grep -qE '=(\[|::|[0-9]+$)'; t $(( $? == 0 )) "unverschlüsselte Ports bleiben lokal; nur IPv4-Bindungen (kein offenes Relay über IPv6)"
[ "$(confv HTTP_BIND)" = 127.0.0.1 ] && [ "$(confv SKIP_LETS_ENCRYPT)" = y ]; t $(( $? == 0 )) "Weboberfläche bleibt hinter unserem nginx"
grep -q '^docker compose up -d --remove-orphans' "$LOG" && grep -q "MCOW_STAGE='live'" "$MCOW_CONF" && grep -q "MCOW_SWITCHED='[1-9][0-9]*'" "$MCOW_CONF" && mcow_live && pf_mcow_live; t $(( $? == 0 )) "Stufe „live“ (Container mit den neuen Bindungen neu erstellt)"
[ "$(envv MCOW_LIVE)" = 1 ] && [ "$(envv MCOW_IMAP)" = 127.0.0.1:993 ] && [ "$(envv MCOW_SMTP)" = 127.0.0.1:587 ] && [ "$e1" != "$(cksum < "$MCOW_ENV")" ] && [ "$(stat -c '%a' "$MCOW_ENV")" = 640 ]; t $(( $? == 0 )) "mailcow.env: Schalter an – die Webseite liest/schreibt jetzt über Mailcow"
k1=$(envv MCOW_API_KEY); [ "$(confv API_KEY)" = "$k1" ] && [ "$(confv DOVECOT_MASTER_PASS)" = "$(envv MCOW_MASTER_PASS)" ]; t $(( $? == 0 )) "Geheimnisse beim Umschalten unverändert"
for p in 25 465 587 993 995 4190; do grep -qx "$p/tcp # gn-mailcow" "$DOCKER_PORTS_CONF" || { false; break; }; done; t $(( $? == 0 )) "Docker-Kette: Mail-Ports in docker-ports.conf"
grep -qx 25565 "$DOCKER_PORTS_CONF" && grep -q '^setup_docker_fw' "$LOG"; t $(( $? == 0 )) "… fremde Einträge bleiben, Kette DOCKER-USER neu geschrieben"
grep -q '^ufw allow 465/tcp comment Mailcow' "$LOG" && grep -q '^ufw allow 4190/tcp' "$LOG" && ! grep -q '^ufw allow 25/tcp' "$LOG" && ! grep -q '^ufw allow 993/tcp' "$LOG" && grep -q "MCOW_UFW_ADDED='465 587 995 4190'" "$MCOW_CONF"; t $(( $? == 0 )) "ufw: nur fehlende Ports geöffnet (gemerkt), vorhandene Regeln unberührt"
FW_PROT_CACHE=""; fwp=$(fw_protected)
grep -q '^993 ' <<<"$fwp" && grep -q '^4190 ' <<<"$fwp" && grep -q '^587 ' <<<"$fwp" && fw_conflict 465 >/dev/null; t $(( $? == 0 )) "Firewall: Mail-Ports sind System-Ports (ghostnode firewall kann sie nicht öffnen/schließen)"
[ -L "$MCOW_NGINX_DIR/sites-enabled/ghostnode-mailcow.conf" ] && [ ! -e "$MCOW_NGINX_DIR/sites-enabled/ghostnode-webmail.conf" ] && [ ! -e "$MCOW_NGINX_DIR/sites-enabled/ghostnode-mailauto.conf" ] && grep -q "MCOW_WAS_SITES='ghostnode-webmail.conf ghostnode-mailauto.conf'" "$MCOW_CONF"; t $(( $? == 0 )) "nginx: mail./autoconfig./autodiscover. gehören jetzt Mailcow (alte Blöcke nur abgeschaltet)"
[ "$(stat -c '%a' "$MCOW_MSMTPRC")" = 640 ] && hasf "$MCOW_MSMTPRC" 'host mail.example.org' && hasf "$MCOW_MSMTPRC" 'user no-reply@example.org' && hasf "$MCOW_MSMTPRC" 'from no-reply@example.org' && hasf "$MCOW_MSMTPRC" "password \"$(envv MCOW_NOREPLY_PASS)\"" && hasf "$MCOW_MSMTPRC" 'tls_starttls on' && [ "$(cat "$MCOW_MSMTPRC.vor-mailcow")" = "# alt: SMTP-Anbieter" ]; t $(( $? == 0 )) "System-Mails der Webseite über no-reply@ per Submission (alte msmtprc aufgehoben)"
grep -q 'mailprog.php set --programme=0 --webmail=' "$LOG"; t $(( $? == 0 )) "Webseite: alte Karte „Mail-Programm“ (App-Passwörter der Webseite) und Roundcube-Link aus"
grep -q 'mailcow.php sync' "$LOG" && grep -q 'doveadm import' "$LOG"; t $(( $? == 0 )) "vor dem Umschalten: letzter Abgleich + Übernahme der seither angekommenen Mails"
secrets_clean; t $(( $? == 0 )) "Umschalten: kein Geheimnis auf dem Bildschirm oder in Befehlszeilen"
: > "$OUT"; run mcow_switch; t $(( $? == 0 )) "zweites umschalten: nichts zu tun"; has "$OUT" 'OK Mailcow hat die Mail-Ports schon'; t $(( $? == 0 )) "… mit Hinweis"

# ---- solange Mailcow die Ports hält, ruht der eigene Stack (kein Befehl startet ihn wieder)
port_owner() { echo ""; }
: > "$OUT"; : > "$LOG"; ( setup_postbox ) >> "$OUT" 2>&1; t $(( $? == 0 )) "setup_postbox (aus „ghostnode update“) kehrt sofort zurück"
has "$OUT" 'OK Mailcow hält die Mail-Ports' && ! grep -qE 'postfix|apt-get' "$LOG"; t $(( $? == 0 )) "… ohne Postfix anzufassen"
( ARGS=(an); cmd_mail ) >> "$OUT" 2>&1; t $(( $? != 0 )) "ghostnode mail an → abgelehnt (erst zurueck)"
( ARGS=(programme an); cmd_mail ) >> "$OUT" 2>&1; t $(( $? != 0 )) "ghostnode mail programme an → abgelehnt"
( ARGS=(sync); cmd_mail ) >> "$OUT" 2>&1; t $(( $? == 0 )) "ghostnode mail sync (alter Cron) → still, ohne Fehler"
( ARGS=(an); cmd_postfach ) >> "$OUT" 2>&1; t $(( $? != 0 )) "ghostnode postfach an → abgelehnt"
: > "$LOG"; ( rcw_install() { echo "rcw_install" >> "$LOG"; }; printf "MP_ON='1'\nRCW_ON='1'\n" > "$MP_CONF"; mp_update ); ! grep -q rcw_install "$LOG"; t $(( $? == 0 )) "mp_update: Roundcube wird nicht wieder eingerichtet"
pf_mstdn_vars
[ "$MSTDN_MAIL_NETS" = ", mailcow_mail" ] && grep -q 'name: mailcowdockerized_mailcow-network' <<<"$MSTDN_MAIL_NETDEF" && grep -q 'external: true' <<<"$MSTDN_MAIL_NETDEF" && grep -qx '      - "mail.example.org:172.22.1.253"' <<<"$MSTDN_MAIL_HOSTS"; t $(( $? == 0 )) "Mastodon: web + sidekiq im Mailcow-Netz, mail.<domain> → Postfix dort (TLS-Name passt)"
: > "$OUT"; run mcow_check
has "$OUT" 'FAIL Mail-Port 25 ist nicht offen'; t $(( $? == 0 )) "check (live): fehlender Mail-Port ist ein Fehler"
for p in 25 465 587 993 995 4190; do touch "$T/busy-$p"; done; : > "$OUT"; run mcow_check
! grep -q '^FAIL' "$OUT" && has "$OUT" 'OK Mailcow-API antwortet'; t $(( $? == 0 )) "check (live): alles da → kein Fehler"
touch "$T/active-postfix"; : > "$OUT"; run mcow_check; has "$OUT" 'WARN postfix \(alter Stack\) läuft trotz Mailcow'; t $(( $? == 0 )) "check: laufender alter Postfix neben Mailcow wird gemeldet"; rm -f "$T/active-postfix"
sed -i '/^nginx-mailcow$/d' "$T/running"; : > "$OUT"; run mcow_check; has "$OUT" 'FAIL Mailcow-Container „nginx-mailcow“ läuft nicht'; t $(( $? == 0 )) "check: fehlender Container ist ein Fehler"; echo nginx-mailcow >> "$T/running"
: > "$OUT"; : > "$LOG"; run mcow_install; t $(( $? == 0 )) "ghostnode update im Betrieb (live) läuft durch"
[ "$(confv SMTP_PORT)" = 0.0.0.0:25 ] && [ "$(envv MCOW_LIVE)" = 1 ] && grep -q "MCOW_STAGE='live'" "$MCOW_CONF" && ! grep -qE '^svc start (postfix|dovecot)' "$LOG"; t $(( $? == 0 )) "… bleibt umgeschaltet"
: > "$OUT"; run mcow_remove; t $(( $? != 0 )) "remove verweigert, solange Mailcow die Ports hält"; has "$OUT" 'DIE .*zuerst: ghostnode mailcow zurueck'; t $(( $? == 0 )) "… mit Hinweis"

# ---- Zurück
for p in 25 465 587 993 995 4190; do rm -f "$T/busy-$p"; done
: > "$OUT"; : > "$LOG"
run mcow_back; t $(( $? == 0 )) "mcow_back läuft durch"
[ "$(confv SMTP_PORT)" = 127.0.0.1:10025 ] && [ "$(confv IMAPS_PORT)" = 127.0.0.1:10993 ] && grep -q "MCOW_STAGE='parallel'" "$MCOW_CONF" && ! pf_mcow_live && [ "$(envv MCOW_LIVE)" = 0 ] && [ "$(envv MCOW_IMAP)" = 127.0.0.1:10993 ]; t $(( $? == 0 )) "Mailcow wieder nur an 127.0.0.1, Schalter für die Webseite aus"
is_active postfix && is_active dovecot && is_active rspamd && grep -q 'systemctl enable postfix' "$LOG" && [ -f "$MAIL_CRON" ] && [ ! -f "$MAIL_CRON.pause" ]; t $(( $? == 0 )) "bisheriger Stack läuft wieder (genau die Dienste von vorher), Cron zurück"
[ -L "$MCOW_NGINX_DIR/sites-enabled/ghostnode-webmail.conf" ] && [ -L "$MCOW_NGINX_DIR/sites-enabled/ghostnode-mailauto.conf" ] && [ ! -e "$MCOW_NGINX_DIR/sites-enabled/ghostnode-mailcow.conf" ]; t $(( $? == 0 )) "nginx: Webmailer + Autoconfig wie vorher, Mailcow-Block wieder nur vorbereitet"
! grep -q 'gn-mailcow' "$DOCKER_PORTS_CONF" && grep -qx 25565 "$DOCKER_PORTS_CONF" && grep -q '^ufw delete allow 465/tcp' "$LOG" && grep -q '^ufw delete allow 4190/tcp' "$LOG" && ! grep -q '^ufw delete allow 25/tcp' "$LOG" && ! grep -q '^ufw delete allow 993/tcp' "$LOG"; t $(( $? == 0 )) "Firewall: nur die von Mailcow geöffneten Ports wieder zu, Regeln des alten Stacks bleiben"
[ "$(cat "$MCOW_MSMTPRC")" = "# alt: SMTP-Anbieter" ] && [ ! -f "$MCOW_MSMTPRC.vor-mailcow" ]; t $(( $? == 0 )) "msmtprc wie vor dem Umschalten"
grep -q 'mailprog.php set --programme=1 --webmail=https://mail.example.org' "$LOG"; t $(( $? == 0 )) "Webseite: Karte „Mail-Programm“ und Webmail-Link wieder an"
grep -q "MCOW_WAS_ACTIVE=''" "$MCOW_CONF" && [ "$k1" = "$(envv MCOW_API_KEY)" ] && ! grep -qE '^docker compose down' "$LOG"; t $(( $? == 0 )) "Mailcow läuft parallel weiter (nichts gestoppt, Geheimnisse gleich)"
FW_PROT_CACHE=""; ! fw_protected | grep -q '^4190 '; t $(( $? == 0 )) "Firewall: 4190 kein System-Port mehr"
( setup_postbox_probe() { pf_mcow_live; }; ! setup_postbox_probe ); t $(( $? == 0 )) "eigener Stack ist wieder freigegeben"
: > "$OUT"; run mcow_back; t $(( $? == 0 )) "zweites zurueck: nichts zu tun"
secrets_clean; t $(( $? == 0 )) "Zurück: kein Geheimnis auf dem Bildschirm oder in Befehlszeilen"

# ---- Panel/Mastodon: Einstellungen merken und wiederherstellen (Passwort nur in der 0600-Datei)
( GN_V='alt geheim=1' mcow_prev_put PEL_MAIL_PASSWORD; GN_V='neu' mcow_prev_put PEL_MAIL_PASSWORD; GN_V='' mcow_prev_put PEL_MAIL_USERNAME )
[ "$(mcow_prev_get PEL_MAIL_PASSWORD)" = 'alt geheim=1' ] && [ "$(stat -c '%a' "$MCOW_PREV")" = 600 ] && mcow_prev_get PEL_MAIL_USERNAME >/dev/null && [ -z "$(mcow_prev_get PEL_MAIL_USERNAME)" ] && ! mcow_prev_get PEL_GIBTSNICHT >/dev/null; t $(( $? == 0 )) "vorherige Mail-Einstellungen: erster Stand bleibt, leere Werte werden unterschieden von fehlenden"

# ---- Entfernen (nur parallel): Daten bleiben
: > "$OUT"; : > "$LOG"
run mcow_remove; t $(( $? == 0 )) "mcow_remove läuft durch"
grep -q '^docker compose down --remove-orphans' "$LOG" && ! grep -E '^docker ' "$LOG" | grep -qE ' -v( |$)|volume rm|--volumes'; t $(( $? == 0 )) "Container weg – nie die Volumes (Postfächer, Datenbank)"
[ -f "$MCOW_DIR/mailcow.conf" ] && [ -f "$MCOW_ENV.entfernt" ] && [ "$(stat -c '%a' "$MCOW_ENV.entfernt")" = 600 ] && [ ! -f "$MCOW_ENV" ] && [ -f "$MCOW_CONF.entfernt" ] && [ ! -f "$MCOW_CONF" ] && [ -f "$MCOW_ADMIN_FILE" ]; t $(( $? == 0 )) "mailcow.conf + Schlüssel bleiben; ohne mailcow.env erkennt die Webseite kein Mailcow mehr"
[ ! -e "$MCOW_NGINX_DIR/sites-available/ghostnode-mailcow.conf" ] && [ ! -f "$MCOW_CERT_HOOK" ] && [ ! -f "$CONF_DIR/backup.d/mailcow.sh" ] && [ ! -f "$MCOW_UNIT_DIR/ghostnode-mailcow.service" ] && grep -q 'mailcow.php oidc remove' "$LOG" && grep -q 'run_backup' "$LOG"; t $(( $? == 0 )) "nginx-Block, Hook, Dienst, OIDC-App entfernt – Backup vorher"
! mcow_installed && is_active postfix; t $(( $? == 0 )) "Rolle entfernt, bisheriger Stack unberührt"

# ---- ohne vorhandenes Zertifikat: vorläufiges, deutliche Warnung, kein OIDC, kein Umschalten
rm -rf "$MCOW_DIR" "$T/git-head" "$MCOW_ADMIN_FILE"; mv "$MCOW_LE_DIR/ghostnode/fullchain.pem.names" "$T/names.weg"; mv "$MCOW_ENV.entfernt" "$MCOW_ENV"
rm -f "$MCOW_NGINX_DIR/sites-enabled/ghostnode-webmail.conf"
: > "$OUT"; : > "$LOG"
run mcow_install; t $(( $? == 0 )) "Installation ohne Zertifikat für mail.<domain> läuft durch"
[ "$(cat "$MCOW_DIR/data/assets/ssl/cert.pem")" = SELBST ] && has "$OUT" 'WARN Noch kein gültiges Zertifikat' && has "$OUT" 'WARN Anmeldung mit GhostID wartet auf das Zertifikat' && ! grep -q 'oidc ensure' "$LOG"; t $(( $? == 0 )) "vorläufiges Zertifikat nur zum Starten, Anmeldung mit GhostID wartet"
f=$MCOW_NGINX_DIR/sites-available/ghostnode-mailcow.conf
[ -L "$MCOW_NGINX_DIR/sites-enabled/ghostnode-mailcow.conf" ] && ! grep -q 'listen 443' "$f" && hasf "$f" 'return 503' && ! hasf "$f" 'proxy_pass'; t $(( $? == 0 )) "ohne Zertifikat: nginx gibt Mailcow nicht unverschlüsselt nach außen frei (nur ACME + 503)"
[ "$k1" = "$(envv MCOW_API_KEY)" ]; t $(( $? == 0 )) "erneutes Einrichten nach „remove“ nutzt die alten Schlüssel weiter"
mv "$T/names.weg" "$MCOW_LE_DIR/ghostnode/fullchain.pem.names"

# ---- nginx-Fehler wird zurückgenommen
touch "$T/nginx-bad"; : > "$OUT"; ( mcow_load; mcow_nginx ) >> "$OUT" 2>&1; t $(( $? != 0 )) "nginx -t schlägt fehl → Rückgabe ≠ 0"
has "$OUT" 'WARN nginx-Konfiguration .* zurückgenommen' && ! hasf "$MCOW_NGINX_DIR/sites-available/ghostnode-mailcow.conf" 'listen 443'; t $(( $? == 0 )) "… vorherige Datei wiederhergestellt"; rm -f "$T/nginx-bad"

# ---- Texte: Backup-Hook, Einheit, Compose-Zusatz
( MCOW_VMAIL_BACKUP=0; mcow_load; mcow_backup_hook_text ) > "$T/hook.sh"; bash -n "$T/hook.sh" && ! grep -q '^MCOW_' "$T/hook.sh" && ! grep -qF "$k1" "$T/hook.sh"; t $(( $? == 0 )) "Backup-Hook: gültige Shell, ohne Geheimnisse"
# Backup-Hook unter den Bedingungen von ghostnode-backup (set -euo pipefail, umask 077): Mailcows Script läuft mit umask 022, Meldungen im Protokoll
mkdir -p "$MCOW_DIR/helper-scripts"; touch "$MCOW_CONF" "$CONF_DIR/$(basename "$MCOW_ENV")" "$MCOW_DIR/mailcow.conf"
printf '#!/bin/bash\nu=$(umask); echo "umask=$u ziel=$MAILCOW_BACKUP_LOCATION"; [ "$u" = 0022 ] || { echo "Permission denied"; exit 1; }\nexit 0\n' > "$MCOW_DIR/helper-scripts/backup_and_restore.sh"; chmod +x "$MCOW_DIR/helper-scripts/backup_and_restore.sh"
( MCOW_VMAIL_BACKUP=0; mcow_load; mcow_backup_hook_text ) > "$T/hook2.sh"; : > "$MCOW_LOG"; HW=$(mktemp -d)
# docker-Attrappe im PATH (der Hook läuft als eigene Shell): „docker ps“ meldet die Container als laufend, außer sie stehen in $T/mc-down; „docker rm“ wird mitgeschrieben
HSTUB=$T/hstub; mkdir -p "$HSTUB"; : > "$T/mc-docker.calls"
cat > "$HSTUB/docker" <<EOS
#!/bin/bash
echo "docker \$*" >> "$T/mc-docker.calls"
if [ "\$1" = ps ]; then for a in "\$@"; do case "\$a" in "name=^mailcow-backup\$") [ -e "$T/mc-leftover" ] && echo "id-rest" ;; name=*) n=\${a#name=}; grep -qx "\$n" "$T/mc-down" 2>/dev/null || echo "id-\$n" ;; esac; done; fi
exit 0
EOS
chmod +x "$HSTUB/docker"; : > "$T/mc-down"
# timeout-Wrapper: schreibt die Aufrufe mit, führt dann das echte timeout aus (Zeitgrenze und Wartezeit prüfbar)
printf '#!/bin/bash\necho "timeout $*" >> "%s/mc-timeout.calls"\nexec %s "$@"\n' "$T" "$(command -v timeout)" > "$HSTUB/timeout"; chmod +x "$HSTUB/timeout"; : > "$T/mc-timeout.calls"
r=$(PATH="$HSTUB:$PATH" bash -c 'set -euo pipefail; umask 077; W=$1; MAILCOW_BACKUP_FEHLER=0; . "$2"; echo "F=$MAILCOW_BACKUP_FEHLER M=$(stat -c %a "$W/mailcow") W=$(stat -c %a "$W")"' _ "$HW" "$T/hook2.sh" 2>&1)
[[ "$r" == *"F=0 M=755 W=700"* ]] && hasf "$MCOW_LOG" 'Rückgabe 0' && hasf "$MCOW_LOG" 'umask=0022' && [ -f "$HW/mailcow-einstellungen.tar.gz" ] && [ ! -e "$HW/.mailcow.log" ]; t $(( $? == 0 )) "Backup-Hook unter umask 077: Mailcow mit umask 022, Arbeitsordner bleibt 0700, Protokoll + Einstellungen da ($r)"
printf '#!/bin/bash\necho "Fehler: Container fehlt"; exit 3\n' > "$MCOW_DIR/helper-scripts/backup_and_restore.sh"; : > "$MCOW_LOG"; rm -rf "$HW"; HW=$(mktemp -d)
r=$(PATH="$HSTUB:$PATH" bash -c 'set -euo pipefail; umask 077; W=$1; MAILCOW_BACKUP_FEHLER=0; . "$2"; echo "F=$MAILCOW_BACKUP_FEHLER"' _ "$HW" "$T/hook2.sh" 2>&1)
[[ "$r" == *"F=1"* ]] && [[ "$r" == *"Protokoll:"* ]] && hasf "$MCOW_LOG" 'Rückgabe 3' && hasf "$MCOW_LOG" 'Container fehlt' && [ ! -f "$HW/mailcow-einstellungen.tar.gz" ]; t $(( $? == 0 )) "Backup-Hook: Fehler von Mailcow → gemeldet, Grund im Protokoll, Backup läuft weiter"
rm -rf "$HW"
# Backup-Hook (Vorfall 21.12.2026): Mailcow läuft nicht → Hook startet Mailcows Script gar nicht (es würde hängen), meldet klar + ..._BACKUP_FEHLER=1
printf '#!/bin/bash\ntouch "%s/mc-script-lief"\nexit 0\n' "$T" > "$MCOW_DIR/helper-scripts/backup_and_restore.sh"; rm -f "$T/mc-script-lief"; echo dovecot-mailcow > "$T/mc-down"
: > "$MCOW_LOG"; HW=$(mktemp -d)
r=$(PATH="$HSTUB:$PATH" bash -c 'set -euo pipefail; umask 077; W=$1; MAILCOW_BACKUP_FEHLER=0; . "$2"; echo "F=$MAILCOW_BACKUP_FEHLER"' _ "$HW" "$T/hook2.sh" 2>&1)
[[ "$r" == *"F=1"* ]] && [[ "$r" == *"Mailcow-Backup übersprungen: Container laufen nicht (dovecot-mailcow)"* ]] && [ ! -e "$T/mc-script-lief" ] && [ ! -f "$HW/mailcow-einstellungen.tar.gz" ] && hasf "$MCOW_LOG" 'übersprungen'; t $(( $? == 0 )) "Backup-Hook: Mailcow-Container laufen nicht → übersprungen mit klarer Meldung, ..._BACKUP_FEHLER=1, Mailcows Script nicht gestartet ($r)"
: > "$T/mc-down"; rm -rf "$HW"; HW=$(mktemp -d)
r=$(PATH="$HSTUB:$PATH" bash -c 'set -euo pipefail; umask 077; W=$1; MAILCOW_BACKUP_FEHLER=0; . "$2"; echo "F=$MAILCOW_BACKUP_FEHLER"' _ "$HW" "$T/hook2.sh" 2>&1)
[[ "$r" == *"F=0"* ]] && [ -e "$T/mc-script-lief" ]; t $(( $? == 0 )) "Backup-Hook: Container laufen → Script läuft, kein Fehler ($r)"
# Hängt Mailcows Script (Kind-Prozess wie der „docker run“-Client, ignoriert TERM), greift die Zeitgrenze: eigene Prozessgruppe beendet, Container entfernt, Fehler gemeldet
printf '#!/bin/bash\ntrap "" TERM\nsleep 62 &\nwhile :; do sleep 1; done\n' > "$MCOW_DIR/helper-scripts/backup_and_restore.sh"; : > "$T/mc-docker.calls"; : > "$T/mc-timeout.calls"; : > "$MCOW_LOG"; rm -rf "$HW"; HW=$(mktemp -d)
sed 's/timeout -k 30 /timeout -k 2 /' "$T/hook2.sh" > "$T/hook3.sh"
t0=$SECONDS; r=$(MCOW_BACKUP_TIMEOUT=2 PATH="$HSTUB:$PATH" bash -c 'set -euo pipefail; umask 077; W=$1; MAILCOW_BACKUP_FEHLER=0; . "$2"; echo "F=$MAILCOW_BACKUP_FEHLER"' _ "$HW" "$T/hook3.sh" 2>&1); dt=$((SECONDS - t0))
[[ "$r" == *"F=1"* ]] && [ "$dt" -lt 20 ] && grep -qx 'docker rm -f mailcow-backup' "$T/mc-docker.calls" && grep -q '^timeout 60 docker rm -f mailcow-backup' "$T/mc-timeout.calls" && grep -qE 'Rückgabe (124|137)' "$MCOW_LOG" && [ ! -f "$HW/mailcow-einstellungen.tar.gz" ]; t $(( $? == 0 )) "Backup-Hook: hängendes Script (ignoriert TERM) → nach MCOW_BACKUP_TIMEOUT beendet (${dt}s), docker rm -f mailcow-backup, Fehler gemeldet ($r)"
! pgrep -f 'sleep 62' >/dev/null 2>&1; t $(( $? == 0 )) "Backup-Hook: nach der Zeitgrenze läuft kein Kind-Prozess des Scripts mehr (Prozessgruppe beendet)"
grep -q '^timeout 30 docker ps ' "$T/mc-timeout.calls"; t $(( $? == 0 )) "Backup-Hook: docker ps läuft unter timeout 30"
# Rest-Container „mailcow-backup“ vorhanden → nichts starten, nichts entfernen
printf '#!/bin/bash\ntouch "%s/mc-script-lief"\nexit 0\n' "$T" > "$MCOW_DIR/helper-scripts/backup_and_restore.sh"; rm -f "$T/mc-script-lief"; touch "$T/mc-leftover"; : > "$T/mc-docker.calls"; rm -rf "$HW"; HW=$(mktemp -d)
r=$(PATH="$HSTUB:$PATH" bash -c 'set -euo pipefail; umask 077; W=$1; MAILCOW_BACKUP_FEHLER=0; . "$2"; echo "F=$MAILCOW_BACKUP_FEHLER"' _ "$HW" "$T/hook2.sh" 2>&1)
[[ "$r" == *"F=1"* ]] && [[ "$r" == *"existiert schon"* ]] && [ ! -e "$T/mc-script-lief" ] && ! grep -q '^docker rm' "$T/mc-docker.calls"; t $(( $? == 0 )) "Backup-Hook: vorhandener Container mailcow-backup → übersprungen, nicht entfernt ($r)"
rm -f "$T/mc-leftover"
# Zeitgrenze: Umgebung vor mailcow.conf, sonst 1800 (ohne) bzw. 14400 (mit Postfächern)
cp "$MCOW_CONF" "$T/mcconf.bak"
tmo() { : > "$T/mc-timeout.calls"; rm -rf "$HW"; HW=$(mktemp -d); env "$@" PATH="$HSTUB:$PATH" bash -c 'set -euo pipefail; umask 077; W=$1; MAILCOW_BACKUP_FEHLER=0; . "$2"' _ "$HW" "$T/hook2.sh" >/dev/null 2>&1; sed -n 's/^timeout -k 30 \([0-9]*\) .*backup_and_restore.*/\1/p' "$T/mc-timeout.calls" | head -n 1; }
printf "MCOW_VMAIL_BACKUP='0'\n" > "$MCOW_CONF"; is_t1=$(tmo A=1)
printf "MCOW_VMAIL_BACKUP='1'\n" > "$MCOW_CONF"; is_t2=$(tmo A=1)
printf "MCOW_VMAIL_BACKUP='1'\nMCOW_BACKUP_TIMEOUT='7200'\n" > "$MCOW_CONF"; is_t3=$(tmo A=1)
is_t4=$(tmo MCOW_BACKUP_TIMEOUT=900)
printf "MCOW_VMAIL_BACKUP='0'\nMCOW_BACKUP_TIMEOUT='abc'\n" > "$MCOW_CONF"; is_t5=$(tmo A=1)
[ "$is_t1|$is_t2|$is_t3|$is_t4|$is_t5" = "1800|14400|7200|900|1800" ]; t $(( $? == 0 )) "Backup-Hook: Zeitgrenze ohne Postfächer 1800, mit 14400, aus mailcow.conf 7200, Umgebung gewinnt (900), ungültig → Vorgabe ($is_t1|$is_t2|$is_t3|$is_t4|$is_t5)"
cp "$T/mcconf.bak" "$MCOW_CONF"
rm -rf "$HW"
grep -q '^ExecStart=/usr/bin/docker compose up -d --remove-orphans$' <<<"$( mcow_load; mcow_unit_text )"; t $(( $? == 0 )) "systemd-Einheit startet Docker Compose"
# Ausgabe erst ganz lesen: „… | grep -q“ mit pipefail wackelt (SIGPIPE → 141)
grep -qx 'SMTP_PORT 0.0.0.0:25' <<<"$( mcow_load; mcow_port_lines live )" && ! grep -qE ' (\[|:::|[0-9]+$)' <<<"$( mcow_load; mcow_port_lines live; mcow_port_lines parallel )"; t $(( $? == 0 )) "Port-Bindungen immer mit IPv4-Adresse (nie „alle Adressen“ inkl. IPv6)"

# ---- Verdrahtung im Script + Doku
grep -q '^    mailcow) cmd_mailcow ;;' "$RSRC" && grep -q 'if mcow_installed; then ( mcow_install )' "$RSRC" && grep -q 'if mcow_installed; then mcow_check; fi' "$RSRC"; t $(( $? == 0 )) "Befehl „mailcow“, „ghostnode update“ hält Mailcow aktuell, „ghostnode check“ prüft es"
grep -q '^  mailcow \[status|install|update|sync|import|umschalten|zurueck|logs|remove\]' "$RSRC" && root_grep -q 'backup cloud mailcow secrets'; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
grep -q "MCOW_STAGE='live'" <(sed -n '/^def svc_wanted/,/^MAIL_COUNTS/p' "$RSRC"); t $(( $? == 0 )) "Agent: Postfix/rspamd gelten mit Mailcow als absichtlich aus"
RS="$HERE/../../server/ROOTSERVER.md"
grep -q '^## Mailcow' "$RS" && grep -q 'ghostnode mailcow umschalten' "$RS" && grep -q 'ghostnode mailcow zurueck' "$RS" && grep -q '6 GB' "$RS" && grep -q 'GPL-3.0' "$RS" && grep -qF "$MCOW_VERSION" "$RS"; t $(( $? == 0 )) "ROOTSERVER.md: Abschnitt Mailcow (Stufen, Rückweg, RAM, Lizenz, Version)"

# 9.6: exportiertes SMTP_PORT (aus secrets.env) darf Mailcows .env nicht überschreiben (Port 25 doppelt belegt)
( export SMTP_PORT=25; docker() { echo "SMTPENV=${SMTP_PORT:-leer}" >> "$LOG"; }; mcow_dc up -d ) 2>/dev/null
grep -q '^SMTPENV=leer$' "$LOG"; t $(( $? == 0 )) "docker compose sieht kein SMTP_PORT aus unserer Umgebung"
# ---- GhostNode-Look für SOGo + Mailcow-Oberfläche (server/mailcow-theme/, Funktionen mcow_theme_*)
MCOW_THEME_SRC=$HERE/../../server/mailcow-theme
js=$MCOW_DIR/data/conf/sogo/custom-theme.js; ui=$MCOW_DIR/data/web/css/themes/ghostnode; bak=$js.vor-ghostnode
mkdir -p "$MCOW_DIR/data/conf/sogo"; printf '/* EXAMPLE - Vorgabe von Mailcow */\n' > "$js"; rm -f "$bak" "$T/api-paths"
n_ui() { grep -c '^edit/ui_theme$' "$T/api-paths" 2>/dev/null || true; }
touch "$T/api-bad-edit_ui_theme"; : > "$OUT"; : > "$LOG"; run mcow_install; t $(( $? == 0 )) "Look: Installation läuft durch, auch wenn die Theme-Wahl in der API scheitert"
grep -q 'ghostnode-mailcow-theme' "$js" && [ "$(cat "$bak")" = "/* EXAMPLE - Vorgabe von Mailcow */" ] && [ -s "$ui/theme.css" ] && cmp -s "$ui/theme.css" "$ui/dark.css" && [ -s "$ui/theme.json" ]; t $(( $? == 0 )) "Look: SOGo-Datei geschrieben, vorhandene Datei einmal gesichert, Theme-Ordner (theme.css + dark.css + theme.json) da"
grep -q 'restart sogo-mailcow' "$LOG" && has "$OUT" 'WARN Theme der Mailcow-Oberfläche nicht gewählt' && [ "$(sed -n "s/^MCOW_THEME_UI=//p" "$MCOW_CONF")" = "'0'" ]; t $(( $? == 0 )) "Look: SOGo nach Änderung neu gestartet; gescheiterte Wahl → Warnung, Stand „nicht gewählt“"
rm -f "$T/api-bad-edit_ui_theme"; : > "$LOG"; sum1=$(cksum < "$js"); run mcow_install
! grep -q 'restart sogo-mailcow' "$LOG" && [ "$(n_ui)" -ge 2 ] && grep -q '"ui_theme":"ghostnode"' "$T"/body-*edit_ui_theme && [ "$(sed -n "s/^MCOW_THEME_UI=//p" "$MCOW_CONF")" = "'1'" ]; t $(( $? == 0 )) "Look: Wahl beim nächsten Lauf nachgeholt (ohne SOGo-Neustart, Datei unverändert)"
: > "$LOG"; n0=$(n_ui); run mcow_install
! grep -q 'restart sogo-mailcow' "$LOG" && [ "$(n_ui)" = "$n0" ] && [ "$sum1" = "$(cksum < "$js")" ]; t $(( $? == 0 )) "Look: wiederholtes Einrichten ist still (kein Neustart, keine API-Wahl, Datei gleich)"
cp -r "$MCOW_THEME_SRC" "$T/themesrc"; echo "/* neu */" >> "$T/themesrc/custom-theme.js"; : > "$LOG"; ( MCOW_THEME_SRC=$T/themesrc; run mcow_install )
grep -q 'restart sogo-mailcow' "$LOG" && grep -q '/\* neu \*/' "$js"; t $(( $? == 0 )) "Look: geänderter Inhalt → neu geschrieben und SOGo neu gestartet"
( MCOW_THEME_SRC=$T/themesrc; run mcow_install ); : > "$LOG"; ( MCOW_THEME_SRC=$MCOW_THEME_SRC; run mcow_install ); : > "$LOG"
ARGS=(theme aus); : > "$OUT"; run cmd_mailcow; t $(( $? == 0 )) "Look: „mailcow theme aus“ läuft durch"
[ "$(cat "$js")" = "/* EXAMPLE - Vorgabe von Mailcow */" ] && [ ! -e "$bak" ] && [ ! -d "$ui" ] && grep -q 'restart sogo-mailcow' "$LOG" && grep -q '"ui_theme":""' "$T"/body-*edit_ui_theme && [ "$(sed -n "s/^MCOW_THEME=//p" "$MCOW_CONF")" = "'aus'" ] && [ "$(sed -n "s/^MCOW_THEME_UI=//p" "$MCOW_CONF")" = "'0'" ]; t $(( $? == 0 )) "Look aus: ursprüngliche SOGo-Datei zurück, Sicherung weg, Theme-Ordner weg, SOGo neu gestartet, Oberfläche auf Vorgabe"
: > "$LOG"; run mcow_install
[ "$(cat "$js")" = "/* EXAMPLE - Vorgabe von Mailcow */" ] && [ ! -d "$ui" ] && ! grep -q 'restart sogo-mailcow' "$LOG"; t $(( $? == 0 )) "Look aus bleibt bei install/update aus (nichts wird wieder eingeschaltet)"
ARGS=(theme aus); : > "$LOG"; run cmd_mailcow; ! grep -q 'restart sogo-mailcow' "$LOG"; t $(( $? == 0 )) "Look aus: zweimal ausschalten ist still"
ARGS=(theme an); run cmd_mailcow
grep -q 'ghostnode-mailcow-theme' "$js" && [ -s "$ui/theme.css" ] && [ "$(sed -n "s/^MCOW_THEME_UI=//p" "$MCOW_CONF")" = "'1'" ]; t $(( $? == 0 )) "Look an: wieder da (SOGo-Datei, Theme-Ordner, Oberfläche gewählt)"
rm -f "$bak"; ARGS=(theme aus); run cmd_mailcow
[ -s "$js" ] && ! grep -q 'ghostnode-mailcow-theme' "$js" && grep -q 'SOGo-Vorgabe' "$js"; t $(( $? == 0 )) "Look aus ohne Sicherung: Mailcow-Vorgabe als leere Datei (Datei bleibt, sonst legt der Compose-Mount einen Ordner an)"
ARGS=(theme kaputt); : > "$OUT"; run cmd_mailcow; t $(( $? != 0 )) "Look: unbekannter Unterbefehl → Abbruch mit Aufruf-Hinweis"
grep -q '^        theme|look) mcow_theme_cmd' "$RSRC" && grep -q 'ghostnode mailcow theme \[an|aus|status\]' "$RSRC" && root_grep -q 'docs.mailcow.email → SOGo'; t $(( $? == 0 )) "Look: Befehl verdrahtet, Quelle (Mailcow-Doku) im Block genannt"
[ ! -e "$MCOW_DIR/docker-compose.yml.gn-tmp" ] && ! ls "$MCOW_DIR"/data/conf/sogo/*.gn-tmp >/dev/null 2>&1; t $(( $? == 0 )) "Look: keine Temp-Reste"
# ---- Profilbilder im Webmail (nginx-Ersatz der Gravatar-Adresse, /gn-avatar/ → Webseite, SOGoGravatarEnabled in sogo.conf)
f=$MCOW_NGINX_DIR/sites-available/ghostnode-mailcow.conf
hasf "$f" "sub_filter 'https://www.gravatar.com/avatar/' 'https://\$host/gn-avatar/';" && hasf "$f" 'sub_filter_types application/javascript text/javascript application/x-javascript;' && hasf "$f" 'proxy_set_header Accept-Encoding ""'; t $(( $? == 0 )) "Avatare: nginx ersetzt die Gravatar-Adresse im SOGo-JavaScript (unkomprimiert, Browser fragt nie gravatar.com)"
hasf "$f" 'location ~ "^/gn-avatar/([0-9a-f]{32})$" {' && hasf "$f" 'proxy_pass https://127.0.0.1/avatar-mail.php?h=$1&s=$arg_s&d=$arg_d;' && hasf "$f" 'proxy_ssl_name example.org;' && hasf "$f" 'proxy_set_header Cookie "";' && hasf "$f" 'location /gn-avatar/ { return 404; }'; t $(( $? == 0 )) "Avatare: nur 32 Hex-Zeichen werden an die Webseite gereicht (feste Datei, kein Cookie, sonst 404)"
hasf "$f" 'limit_req_zone $binary_remote_addr zone=gn_mailavatar:2m rate=30r/s;' && hasf "$f" 'limit_req zone=gn_mailavatar burst=80 nodelay;'; t $(( $? == 0 )) "Avatare: Begrenzung je Besucher"
a=$(grep -n 'gn-avatar' "$f" | head -1 | cut -d: -f1); b=$(grep -n '^    location / {$' "$f" | tail -1 | cut -d: -f1); [ "$a" -lt "$b" ]; t $(( $? == 0 )) "Avatare: /gn-avatar/ steht vor dem allgemeinen location /"
( MCOW_AVATAR=aus; MCOW_HOST=mail.example.org; MCOW_HTTP_PORT=18097; mcow_nginx_text "$MCOW_LE_DIR/ghostnode" "mail.example.org" ) > "$T/ng-aus.conf"
! grep -q 'gn-avatar\|gravatar\|gn_mailavatar' "$T/ng-aus.conf" && grep -q 'sub_filter_types text/html;' "$T/ng-aus.conf"; t $(( $? == 0 )) "Avatare aus: nginx-Block ohne Ersatz und ohne Weiterleitung"
sg=$MCOW_DIR/data/conf/sogo/sogo.conf
printf '{\n    SOGoLanguage = English;\n    SOGoMailAuxiliaryUserAccountsEnabled = YES;\n    // SOGoCreateIdentitiesDisabled = NO;\n}\n' > "$sg"; chmod 640 "$sg"; : > "$LOG"; MCOW_THEME_CHANGED=0
( mcow_avatar_files an; echo "changed=$MCOW_THEME_CHANGED" ) >> "$T/av.out" 2>&1
grep -q '^    SOGoGravatarEnabled = YES;$' "$sg" && [ "$(grep -c SOGoGravatarEnabled "$sg")" = 1 ] && grep -q 'ghostnode-mailcow-avatar' "$sg" && [ "$(stat -c %a "$sg")" = 640 ] && grep -q 'changed=1' "$T/av.out"; t $(( $? == 0 )) "Avatare an: SOGoGravatarEnabled = YES einmal in sogo.conf (Rechte gleich), Neustart-Merker gesetzt"
cks=$(cksum < "$sg"); : > "$T/av.out"; ( mcow_avatar_files an; echo "changed=$MCOW_THEME_CHANGED" ) >> "$T/av.out" 2>&1
[ "$cks" = "$(cksum < "$sg")" ] && grep -q 'changed=0' "$T/av.out"; t $(( $? == 0 )) "Avatare an: zweiter Lauf ändert nichts (idempotent, kein Neustart)"
( mcow_avatar_files aus ) >> "$OUT" 2>&1
! grep -q 'Gravatar\|ghostnode-mailcow-avatar' "$sg" && grep -q 'SOGoMailAuxiliaryUserAccountsEnabled = YES;' "$sg" && grep -q 'CreateIdentitiesDisabled' "$sg"; t $(( $? == 0 )) "Avatare aus: sogo.conf wieder wie bei Mailcow (nur unsere zwei Zeilen entfernt)"
printf '{\n    SOGoGravatarEnabled = NO;\n    SOGoMailAuxiliaryUserAccountsEnabled = YES;\n}\n' > "$sg"; cks=$(cksum < "$sg"); ( mcow_avatar_files an ) >> "$OUT" 2>&1
[ "$cks" = "$(cksum < "$sg")" ]; t $(( $? == 0 )) "Avatare: eigene Einstellung in sogo.conf wird respektiert (nicht überschrieben)"
printf '{\n    SOGoLanguage = English;\n}\n' > "$sg"; cks=$(cksum < "$sg"); : > "$OUT"; ( mcow_avatar_files an ) >> "$OUT" 2>&1
[ "$?" != 0 ] && [ "$cks" = "$(cksum < "$sg")" ] && has "$OUT" 'WARN SOGo-Profilbilder: Ankerzeile'; t $(( $? == 0 )) "Avatare: Ankerzeile fehlt (neue Mailcow-Version) → Warnung, Datei unverändert"
[ ! -e "$sg.gn-tmp" ]; t $(( $? == 0 )) "Avatare: keine Temp-Reste"
grep -q '^        avatar|avatare|profilbilder) mcow_avatar_cmd' "$RSRC" && grep -q 'ghostnode mailcow avatar \[an|aus|status\]' "$RSRC" && root_grep -q 'checkout --quiet -- data/conf/sogo/sogo.conf' && root_grep -q 'Alinto/sogo'; t $(( $? == 0 )) "Avatare: Befehl verdrahtet, sogo.conf vor dem Tag-Wechsel zurückgesetzt, SOGo-Quelle genannt"
ARGS=(avatar kaputt); : > "$OUT"; run cmd_mailcow; t $(( $? != 0 )) "Avatare: unbekannter Unterbefehl → Abbruch"
# Kontrast (Text ≥ 4,5:1) – Werte kommen aus den Dateien selbst
python3 -I - "$HERE/../../server/mailcow-theme" <<'PY'
import re, sys, os
d = sys.argv[1]
def lum(h):
    c = [int(h[i:i+2], 16) / 255 for i in (0, 2, 4)]
    c = [x / 12.92 if x <= 0.03928 else ((x + 0.055) / 1.055) ** 2.4 for x in c]
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]
def cr(a, b):
    la, lb = lum(a), lum(b)
    if la < lb: la, lb = lb, la
    return (la + 0.05) / (lb + 0.05)
def blend(fg, bg, a):
    f = [int(fg[i:i+2], 16) for i in (0, 2, 4)]; b = [int(bg[i:i+2], 16) for i in (0, 2, 4)]
    return ''.join('%02x' % round(f[i] * a + b[i] * (1 - a)) for i in range(3))
bad = []
def need(name, fg, bg, lim=4.5):
    v = cr(fg, bg)
    if v < lim: bad.append('%s %.2f<%.1f (%s auf %s)' % (name, v, lim, fg, bg))
js = open(os.path.join(d, 'custom-theme.js'), encoding='utf-8').read()
pal = {}
for m in re.finditer(r"definePalette\('([a-z-]+)', \{(.*?)\n    \}\);", js, re.S):
    pal[m.group(1)] = dict(re.findall(r"'(A?\d+)': '([0-9a-fA-F]{6})'", m.group(2)))
for n in ('gn-ghost', 'gn-cyan', 'gn-gold', 'gn-red'):
    if len(pal.get(n, {})) != 14: bad.append('Palette %s unvollständig' % n)
if not bad:
    # Hintergründe, auf denen SOGo Text zeichnet (Hue-Zuordnung steht in der Datei: 800 / 500 / 300 / 900)
    for h in ('800', '500', '300', '900'):
        bg = pal['gn-ghost'][h]
        need('Grundtext 50 auf bg' + h, pal['gn-ghost']['50'], bg)
        need('Zweittext 200 auf bg' + h, pal['gn-ghost']['200'], bg)
        need('Text .87 auf bg' + h, blend('ffffff', bg, .87), bg)
        need('Zweittext .7 auf bg' + h, blend('ffffff', bg, .70), bg)
        for n in ('gn-cyan', 'gn-gold', 'gn-red'):
            need(n + ' als Textfarbe auf bg' + h, pal[n]['500'], bg)
    for n in ('gn-cyan', 'gn-gold', 'gn-red'):   # dunkler Text auf der Akzentfläche (contrastDefaultColor: dark = schwarz .87)
        for h in ('500', '300', 'A200'):
            need('dunkler Text auf %s %s' % (n, h), blend('000000', pal[n][h], .87), pal[n][h])
    for h in ('900', '800'):   # Kopfleisten (primary hue-2/hue-3, contrastLightColors): heller Text
        need('heller Text auf gn-cyan ' + h, blend('ffffff', pal['gn-cyan'][h], .87), pal['gn-cyan'][h])
css = open(os.path.join(d, 'theme.css'), encoding='utf-8').read()
v = dict(re.findall(r'--gn-([a-z0-9]+):\s*#([0-9a-fA-F]{6})', css))
for k in ('bg', 'panel', 'panel2', 'text', 'strong', 'muted', 'cyan', 'gold', 'red', 'green'):
    if k not in v: bad.append('--gn-%s fehlt' % k)
if not bad:
    for b in ('bg', 'panel', 'panel2'):
        for k in ('text', 'strong', 'muted', 'cyan', 'gold', 'red', 'green'): need('--gn-%s auf %s' % (k, b), v[k], v[b])
    for k in ('cyan', 'gold', 'red'): need('Knopftext (bg) auf ' + k, v['bg'], v[k])
    need('Tabellenzeile hover', v['strong'], '17233a')
if bad:
    print('\n'.join(bad)); sys.exit(1)
PY
t $(( $? == 0 )) "Look: Kontrast aller verwendeten Text/Grund-Paare (SOGo-Paletten + Mailcow-CSS) ≥ 4,5:1"
# /opt/ghostnode teilen sich alle Dienste (eigene Benutzer) – kein Modul darf ihn für andere sperren
! grep -rnE 'install -d -m 0?[0-7][0-5]0 .*"\$\(dirname "\$[A-Z]+_(COMPOSE_)?(DIR|BASE)"\)"|install -d -m 0?[0-7][0-5]0 .*/opt/ghostnode( |$)' "$HERE/../../server/module" "$HERE/../../server/lib"; t $(( $? == 0 )) "gemeinsamer Ordner /opt/ghostnode bleibt für alle Dienste betretbar"
echo "mailcow_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
