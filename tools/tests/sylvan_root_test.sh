#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-sylvan“ (Sylvan Club: WoltLab-Forum auf der alten Projekt-Domain) in server/ghostnode-root.sh –
# nur Mocks: kein MariaDB, kein certbot, kein echtes Forum. nginx prüft die erzeugte Konfiguration, wenn es installiert ist.
# Aufruf: bash tools/tests/sylvan_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Block
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
OUT=$T/out.log; LOG=$T/act.log; : > "$OUT"; : > "$LOG"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }; step() { echo "STEP $*" >> "$OUT"; }
WANT="web cron"; want() { [[ " $WANT " == *" $1 "* ]]; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
mail_domain_ok() { [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ]; }
rand() { printf 'Abc123%026d' 7; }
php_ver() { echo 8.3; }
install_quiet() { echo "apt $*" >> "$LOG"; }
is_active() { return 0; }
svc() { echo "svc $*" >> "$LOG"; }
useradd() { echo "useradd $*" >> "$LOG"; }
id() { case "${1:-}" in -u|-g) echo 990 ;; *) command id "$@" ;; esac; }
chown() { echo "chown $*" >> "$LOG"; }
install() { local a=() m mode=''; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    for m in "${a[@]}"; do mkdir -p "$m"; [ -z "$mode" ] || chmod "$mode" "$m"; done; }   # Rechte wirklich setzen, sonst fällt ein zu enger Ordner nicht auf
runuser() { shift 3; "$@"; }
mysql() { echo "mysql $*" >> "$LOG"; case " $* " in *" -e "*) ;; *) cat >> "$T/mysql.in" ;; esac; case " $* " in *information_schema*) echo 42 ;; esac; return 0; }
public_ip() { echo 203.0.113.7; }
DNS_OK=" sylvan.example www.sylvan.example "; dns_ok() { [[ "$DNS_OK" == *" $1 "* ]]; }
certbot() { echo "certbot $*" >> "$LOG"; return 0; }
APT_HAS=" php8.4-fpm "; apt-cache() { local pk=${2:-}; if [[ "$APT_HAS" == *" $pk "* ]]; then echo "  Candidate: 1.0"; else echo "  Candidate: (none)"; fi; }
sleep() { :; }
docker() { echo "docker $*" >> "$LOG"
    case " $* " in
        *" compose version "*) return 0 ;;
        *" image inspect "*) [ -e "$T/image-built" ] ;;
        *" build "*) [ -e "$T/docker-aus" ] && return 1; : > "$T/image-built"; return 0 ;;
        *" up -d "*) python3 -c 'import socket,sys; s=socket.socket(socket.AF_UNIX); s.bind(sys.argv[1])' "$SYL_RUN_DIR/php.sock"; return 0 ;;
        *" down"*) rm -f "$SYL_RUN_DIR/php.sock"; return 0 ;;
        *" run "*) echo 8.4.28 ;;
        *) return 0 ;;
    esac; }
ARGS=(); DOMAIN=gn.example; LE_EMAIL=admin@gn.example; NO_TLS=0; FRONT=nginx; BACKEND_PORT=18080; HR_HOST=hr.gn.example; HR_UPSTREAM=127.0.0.1:18091
SYL_DIR=$T/www; SYL_STATE=$T/state; SYL_NGINX_DIR=$T/nginx; SYL_LE_LIVE=$T/le; SYL_SOCK=$T/sylvan.sock
mkdir -p /tmp/gnsyl 2>/dev/null || true
eval "$(sed -n '/^# >>> gn-zugang/,/^# <<< gn-zugang/p; /^# >>> gn-sylvan/,/^# <<< gn-sylvan/p' "$RSRC")"
declare -F syl_install syl_import syl_nginx_text syl_status cmd_sylvan >/dev/null; t $(( $? == 0 )) "gn-sylvan-Block gefunden"
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
nginx() { echo "nginx $*" >> "$LOG"; return 0; }

# ---- Domain-Prüfung
syl_domain_ok sylvan.example && ! syl_domain_ok gn.example && ! syl_domain_ok forum.gn.example && ! syl_domain_ok 'a b' && ! syl_domain_ok ''
t $(( $? == 0 )) "Domain: GhostNode-Domain (und Unterdomains) und ungültige Namen abgelehnt"

# ---- install ohne Zertifikat (DNS stimmt) → Pool, DB, nginx nur HTTP, certbot mit den passenden Namen
ARGS=(install --domain=Sylvan.Example)
( syl_install ) > "$T/screen.txt" 2>&1; is "$?" "0" "install läuft durch $(grep DIE "$OUT")"
has "$SYL_CONF" "^SYL_DOMAIN='sylvan\.example'\$" && has "$SYL_CONF" "^SYL_PHPV='8\.3'\$" && ! has "$SYL_CONF" 'PASS'; t $(( $? == 0 )) "Einstellungen: Domain (klein), PHP-Version, kein Passwort"
is "$(stat -c %a "$SYL_SECRETS")" "600" "Datenbank-Zugang nur root (0600)"
has "$SYL_SECRETS" "^SYL_DB_PASS='[A-Za-z0-9]{24,}'\$"; t $(( $? == 0 )) "Passwort nur Buchstaben/Ziffern (sed-/PHP-sicher)"
has "$LOG" '^apt php8\.3-fpm php8\.3-mysql php8\.3-mbstring php8\.3-xml php8\.3-intl php8\.3-curl php8\.3-zip php8\.3-gd php8\.3-gmp$'; t $(( $? == 0 )) "PHP-Erweiterungen für WoltLab"
P=/etc/php/8.3/fpm/pool.d/sylvan.conf
syl_pool_text > "$T/pool"; has "$T/pool" '^\[sylvan\]$' && has "$T/pool" '^user = sylvan$' && has "$T/pool" "^php_admin_value\[open_basedir\] = $SYL_DIR:$SYL_STATE/tmp:$SYL_STATE/sessions:" && has "$T/pool" 'display_errors\] = off' && has "$T/pool" 'cookie_secure\] = 1'
t $(( $? == 0 )) "Pool: eigener Benutzer, open_basedir nur Forum + Zustand, keine Fehlerausgabe, sichere Cookies"
grep -q "CREATE DATABASE IF NOT EXISTS \`sylvan_wcf\` CHARACTER SET utf8mb4" "$T/mysql.in" && grep -q "GRANT ALL PRIVILEGES ON \`sylvan_wcf\`.\* TO 'sylvan'@'localhost'" "$T/mysql.in" && ! grep -q "'%'" "$T/mysql.in"
t $(( $? == 0 )) "Datenbank: utf8mb4, Rechte nur auf die eigene Datenbank, nur localhost"
has "$LOG" "^certbot certonly --webroot .* --cert-name sylvan\.example -d sylvan\.example -d www\.sylvan\.example\$"; t $(( $? == 0 )) "Zertifikat nur für Namen, deren DNS stimmt"
has "$OUT" 'WARN privat\.sylvan\.example zeigt \(noch\) nicht' && has "$OUT" 'WARN hr\.sylvan\.example zeigt'; t $(( $? == 0 )) "Hinweis für Rückfall-Adressen ohne DNS"
NG=$SYL_NGINX_DIR/sites-available/$SYL_SITE
[ -L "$SYL_NGINX_DIR/sites-enabled/$SYL_SITE" ] && has "$NG" 'return 503' && ! has "$NG" 'listen 443' && ! has "$NG" 'fastcgi_pass'; t $(( $? == 0 )) "ohne Zertifikat: nur ACME + 503, kein PHP über http"
B=$CONF_DIR/backup.d/sylvan.sh
has "$B" 'mysqldump --single-transaction .* sylvan_wcf \| gzip' && has "$B" "tar -czf .*sylvan-forum\.tar\.gz\" -C $SYL_DIR --exclude=\./tmp --exclude=\./cache"; t $(( $? == 0 )) "Backup: Datenbank + Dateien (ohne Zwischenspeicher)"
grep -q 'ghostnode sylvan import' "$T/screen.txt" && grep -q 'install.php' "$T/screen.txt"; t $(( $? == 0 )) "leerer Ordner: Hinweis auf Installer oder Übernahme"

# ---- --php=8.4: feste PHP-Version (z. B. wenn WoltLab die neueste noch nicht unterstützt), --php=auto zurück
: > "$LOG"; ARGS=(install --php=8.4); ( syl_install ) >/dev/null 2>&1
has "$LOG" '^apt php8\.4-fpm php8\.4-mysql' && has "$SYL_CONF" "^SYL_PHPV='8\.4'\$" && has "$SYL_CONF" "^SYL_PHP_FIX='8\.4'\$"; t $(( $? == 0 )) "--php=8.4: Pool mit PHP 8.4, Wahl bleibt gespeichert"
: > "$LOG"; ARGS=(install); ( syl_install ) >/dev/null 2>&1; has "$LOG" '^apt php8\.4-fpm'; t $(( $? == 0 )) "Update ohne Angabe behält 8.4"
: > "$LOG"; ARGS=(install --php=auto); ( syl_install ) >/dev/null 2>&1; has "$LOG" '^apt php8\.3-fpm' && has "$SYL_CONF" "^SYL_PHP_FIX=''\$"; t $(( $? == 0 )) "--php=auto: wieder die PHP-Version des Systems"
: > "$OUT"; ARGS=(install --php=7); ( syl_install ) >/dev/null 2>&1; has "$OUT" 'DIE --php=8.x'; t $(( $? == 0 )) "ungültige PHP-Angabe abgelehnt"
ARGS=()
# ---- PHP-Version, die das System nicht hat → Container (offizielles Abbild fest per Prüfsumme, ohne Rechte, als sylvan)
APT_HAS=""; : > "$LOG"; : > "$OUT"; ARGS=(install --php=8.4); ( syl_install ) > "$T/screen3.txt" 2>&1; is "$?" "0" "Container-PHP: install läuft durch $(grep DIE "$OUT")"
syl_load
is "$SYL_PHP_MODE/$SYL_PHPV/$(syl_sock)" "docker/8.4/$SYL_RUN_DIR/php.sock" "Container-PHP: Modus, Version, Socket gespeichert"
has "$SYL_PHP_DIR/Dockerfile" '^FROM php:8\.4-fpm-bookworm@sha256:[0-9a-f]{64}$' && has "$SYL_PHP_DIR/Dockerfile" 'docker-php-ext-install .*pdo_mysql mysqli intl gmp zip gd exif opcache'; t $(( $? == 0 )) "Dockerfile: Basis fest per Prüfsumme, WoltLab-Erweiterungen"
C=$SYL_PHP_DIR/compose.yml
has "$C" 'cap_drop: \[ALL\]' && has "$C" 'no-new-privileges:true' && has "$C" "user: \"[0-9]+:[0-9]+\"" && has "$C" "- $SYL_DIR:$SYL_DIR\$" && has "$C" '- /run/mysqld:/run/mysqld$' && ! has "$C" 'ports:' && ! has "$C" '/etc/ghostnode'
t $(( $? == 0 )) "compose: als sylvan, ohne Rechte, kein Port nach außen, nur Forum/Zwischenordner/MariaDB-Socket"
has "$SYL_PHP_DIR/fpm.d/sylvan.conf" "^listen = $SYL_RUN_DIR/php.sock\$" && ! has "$SYL_PHP_DIR/fpm.d/sylvan.conf" '^user =' && has "$SYL_PHP_DIR/fpm.d/00-global.conf" '^include = /usr/local/etc/php-fpm.d/sylvan.conf$'
t $(( $? == 0 )) "Pool im Container: eigener Socket, kein Benutzerwechsel, nur unser Pool (kein Port 9000)"
has "$LOG" '^docker build -q -t ghostnode/sylvan-php:8\.4-[0-9a-f]{12} ' && has "$LOG" 'compose -p ghostnode-sylvan-php .* up -d'; t $(( $? == 0 )) "Abbild gebaut (Name mit Prüfsumme des Dockerfiles), Container gestartet"
syl_nginx_text 1 > "$T/ng3" 2>/dev/null || true; syl_tls && { has "$T/ng3" "fastcgi_pass unix:$SYL_RUN_DIR/php.sock;"; t $(( $? == 0 )) "nginx spricht den Container-Socket an"; }
: > "$LOG"; ARGS=(install); ( syl_install ) >/dev/null 2>&1; ! has "$LOG" '^docker build' && has "$LOG" 'up -d'; t $(( $? == 0 )) "Update: kein Neubau ohne Änderung, Container bleibt"
# Docker antwortet nicht (z. B. nach einem Ausfall): der Schritt bricht ab, der Container muss seine Einstellungen danach trotzdem lesen können
: > "$T/docker-aus"; rm -f "$T/image-built"; : > "$OUT"; ARGS=(install); ( syl_install ) >/dev/null 2>&1; has "$OUT" 'DIE PHP-Abbild ließ sich nicht bauen'; t $(( $? == 0 )) "Docker aus: klare Meldung"
is "$(stat -c %a "$SYL_PHP_DIR" "$SYL_PHP_DIR/fpm.d" | xargs)" "755 755" "Docker aus: Ordner der Container-Einstellungen bleiben lesbar"
rm -f "$T/docker-aus"
: > "$LOG"; ARGS=(install --php=auto); ( syl_install ) >/dev/null 2>&1; syl_load
has "$LOG" 'compose -p ghostnode-sylvan-php .* down' && [ "$SYL_PHP_MODE" = host ] && [ ! -f "$C" ] && has "$LOG" '^apt php8\.3-fpm'; t $(( $? == 0 )) "--php=auto: Container gestoppt, zurück zum System-PHP"
: > "$OUT"; ARGS=(install --php=8.2); ( syl_install ) >/dev/null 2>&1; has "$OUT" 'DIE PHP 8\.2 gibt es weder vom System noch als Container'; t $(( $? == 0 )) "Version ohne Vorlage: klare Meldung"
APT_HAS=" php8.4-fpm "; ARGS=()
# ---- mit Zertifikat (alle Namen): Forum, www → Domain, privat → Webseite, hr → HypeRate
mkcert() { mkdir -p "$SYL_LE_LIVE/sylvan.example"; local san; san=$(printf 'DNS:%s,' "$@"); san=${san%,}
    command openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=$1" -addext "subjectAltName=$san" \
        -keyout "$SYL_LE_LIVE/sylvan.example/privkey.pem" -out "$SYL_LE_LIVE/sylvan.example/fullchain.pem" >/dev/null 2>&1; }
mkcert sylvan.example www.sylvan.example privat.sylvan.example hr.sylvan.example
mkdir -p "$SYL_DIR/forum" "$SYL_DIR/gallery" "$SYL_DIR/images" "$SYL_DIR/bad name"; : > "$SYL_DIR/index.php"; : > "$SYL_DIR/forum/index.php"; : > "$SYL_DIR/gallery/index.php"; : > "$SYL_DIR/images/index.php"; : > "$SYL_DIR/bad name/index.php"
is "$(syl_apps | paste -sd, -)" "forum,gallery" "Anwendungen erkannt (ohne Bild-/Systemordner, nur einfache Namen)"
syl_load; syl_nginx_text 1 > "$NG"
has "$NG" 'listen 443 ssl;' && has "$NG" "root $SYL_DIR;" && has "$NG" "fastcgi_pass unix:$SYL_SOCK;" && has "$NG" 'Strict-Transport-Security "max-age=31536000" always'; t $(( $? == 0 )) "HTTPS: Forum über eigenen Socket, HSTS (ohne includeSubDomains)"
has "$NG" 'server_name www\.sylvan\.example;' && has "$NG" 'return 301 https://sylvan\.example\$request_uri;'; t $(( $? == 0 )) "www → Domain"
has "$NG" 'server_name privat\.sylvan\.example;' && has "$NG" 'proxy_pass http://127\.0\.0\.1:18080;' && has "$NG" 'proxy_set_header Host gn\.example;'; t $(( $? == 0 )) "privat. → Webseite dieses Servers (Rückfall der Apps)"
has "$NG" 'server_name hr\.sylvan\.example;' && has "$NG" 'proxy_pass http://127\.0\.0\.1:18091;' && has "$NG" 'proxy_set_header Host hr\.gn\.example;' && has "$NG" 'proxy_buffering off;'; t $(( $? == 0 )) "hr. → HypeRate-Weiterleitung (SSE ungepuffert)"
has "$NG" 'location /forum/ \{ try_files \$uri \$uri/ @wcf_forum; \}' && has "$NG" 'rewrite \^/forum/\(\.\*\)\$ /forum/index\.php\?\$1 last;' && has "$NG" 'rewrite \^/\(\.\*\)\$ /index\.php\?\$1 last;'; t $(( $? == 0 )) "schöne Adressen je Anwendung + Hauptordner"
has "$NG" '\(\?:lib\|log\|templates\|language\|attachments\|media_files\|_data/private\)/ \{ deny all; \}' && has "$NG" '\(\?:tmp\|cache\|_data\|images.*\\\.php\$ \{ deny all; \}' && has "$NG" 'location ~ \\\.php\$ \{ return 404; \}'
t $(( $? == 0 )) "intern gesperrt: Klassen/Vorlagen/Protokolle/private Anhänge; kein PHP in Upload-/Bildordnern; sonstiges PHP 404"
# Reihenfolge: Sperren vor der PHP-Regel (nginx nimmt die erste passende Regex)
l1=$(grep -n '_data/private)/ { deny all; }' "$NG" | cut -d: -f1); l2=$(grep -n 'images|icon|style.*php\$ { deny all; }' "$NG" | cut -d: -f1); l3=$(grep -n 'fastcgi_pass' "$NG" | head -1 | cut -d: -f1)
[ -n "$l1" ] && [ -n "$l2" ] && [ -n "$l3" ] && [ "$l1" -lt "$l3" ] && [ "$l2" -lt "$l3" ]; t $(( $? == 0 )) "Sperren stehen vor der PHP-Regel"
# echtes nginx (falls vorhanden): Syntax des erzeugten Blocks
if command -v /usr/sbin/nginx >/dev/null 2>&1 || command -v nginx >/dev/null 2>&1; then
    NGX=$(command -v /usr/sbin/nginx || true); [ -n "$NGX" ] || NGX=$(type -P nginx)
    mkdir -p "$T/ngx/logs"; cp /etc/nginx/fastcgi_params "$T/ngx/" 2>/dev/null || : > "$T/ngx/fastcgi_params"; sed "s#/var/log/nginx/#$T/ngx/logs/#g" "$NG" > "$T/ngx/site.conf"
    printf 'pid %s/ngx/nginx.pid;\nerror_log %s/ngx/logs/e.log;\nevents {}\nhttp {\n  access_log off;\n  include %s/ngx/site.conf;\n}\n' "$T" "$T" "$T" > "$T/ngx/nginx.conf"
    "$NGX" -t -q -p "$T/ngx" -c "$T/ngx/nginx.conf" > "$T/ngx/t.txt" 2>&1 || grep -q 'Permission denied\|could not open error log' "$T/ngx/t.txt"
    t $(( $? == 0 )) "nginx -t: erzeugter Block ist gültig $(head -c 300 "$T/ngx/t.txt")"
fi
# ohne privat/hr im Zertifikat: keine Blöcke dafür (sonst falsches Zertifikat)
mkcert sylvan.example www.sylvan.example
syl_nginx_text 1 > "$T/ng2"; ! has "$T/ng2" 'privat\.sylvan' || ! has "$T/ng2" 'server_name privat\.sylvan\.example;'
t $(( $? == 0 )) "Rückfall-Adressen nur, wenn das Zertifikat sie enthält"
SYL_ALIAS=0; is "$(syl_names)" "sylvan.example www.sylvan.example" "--ohne-rueckfall: nur Domain + www"; SYL_ALIAS=1

# ---- Import: Archiv mit Unterordner (httpdocs/), Dump mit USE/CREATE DATABASE → bereinigt, Zugang umgestellt
rm -rf "$SYL_DIR"; mkdir -p "$SYL_DIR" "$T/alt/httpdocs/forum" "$T/alt/httpdocs/cache"
printf '<?php\n$dbHost = '"'"'db.alt-hoster.example'"'"';\n$dbPort = 3306;\n$dbUser = '"'"'web123'"'"';\n$dbPassword = '"'"'alt$geheim'"'"';\n$dbName = '"'"'web123_wcf'"'"';\nif (!defined('"'"'WCF_N'"'"')) define('"'"'WCF_N'"'"', 1);\n' > "$T/alt/httpdocs/config.inc.php"
: > "$T/alt/httpdocs/index.php"; : > "$T/alt/httpdocs/forum/index.php"; ln -s /etc/passwd "$T/alt/httpdocs/forum/pw.txt"; echo '<?php // alt' > "$T/alt/httpdocs/cache/cache.x.php"
tar -czf "$T/forum.tar.gz" -C "$T/alt" httpdocs
printf 'CREATE DATABASE web123_wcf;\nUSE web123_wcf;\nCREATE TABLE wcf1_user (userID int);\nINSERT INTO wcf1_user VALUES (1);\n' | gzip > "$T/forum.sql.gz"
: > "$T/mysql.in"; : > "$OUT"
ARGS=(import --dateien="$T/forum.tar.gz" --datenbank="$T/forum.sql.gz")
( syl_import ) > "$T/screen2.txt" 2>&1; is "$?" "0" "Import läuft durch $(grep DIE "$OUT")"
[ -f "$SYL_DIR/index.php" ] && [ -f "$SYL_DIR/forum/index.php" ] && [ ! -e "$SYL_DIR/httpdocs" ]; t $(( $? == 0 )) "Dateien aus httpdocs/ direkt in den Forum-Ordner"
[ ! -L "$SYL_DIR/forum/pw.txt" ] && [ ! -e "$SYL_DIR/forum/pw.txt" ]; t $(( $? == 0 )) "Verweise (Symlinks) aus dem Archiv werden nicht übernommen"
! grep -qi '^USE \|CREATE DATABASE' "$T/mysql.in" && grep -q 'CREATE TABLE wcf1_user' "$T/mysql.in"; t $(( $? == 0 )) "Dump ohne USE/CREATE DATABASE (landet sicher in sylvan_wcf)"
PW=$(sed -n "s/^SYL_DB_PASS='\(.*\)'\$/\1/p" "$SYL_SECRETS")
has "$SYL_DIR/config.inc.php" "^\\\$dbHost = 'localhost';\$" && has "$SYL_DIR/config.inc.php" "^\\\$dbUser = 'sylvan';\$" && has "$SYL_DIR/config.inc.php" "^\\\$dbName = 'sylvan_wcf';\$" \
  && grep -qxF "\$dbPassword = '$PW';" "$SYL_DIR/config.inc.php" && ! grep -q 'alt\$geheim\|db.alt-hoster' "$SYL_DIR/config.inc.php" && has "$SYL_DIR/config.inc.php" "define\('WCF_N'"
t $(( $? == 0 )) "config.inc.php: Zugang auf diesen Server umgestellt, Rest bleibt"
is "$(stat -c %a "$SYL_DIR/config.inc.php")" "600" "config.inc.php nur für den Forum-Benutzer"
[ ! -e "$SYL_DIR/cache/cache.x.php" ]; t $(( $? == 0 )) "Zwischenspeicher vom alten Server gelöscht"
! grep -qF "$PW" "$T/screen2.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "Passwort nie auf dem Bildschirm oder in Befehlszeilen"
# nicht leer ohne --ueberschreiben → abgelehnt
: > "$OUT"; ARGS=(import --dateien="$T/forum.tar.gz"); ( syl_import ) >/dev/null 2>&1
has "$OUT" 'DIE .*nicht leer – mit --ueberschreiben'; t $(( $? == 0 )) "Import überschreibt nur mit --ueberschreiben"
# Archiv ohne Forum → abgelehnt, nichts gelöscht
mkdir -p "$T/leer/x"; echo hi > "$T/leer/x/readme.txt"; tar -czf "$T/leer.tar.gz" -C "$T/leer" x
: > "$OUT"; ARGS=(import --dateien="$T/leer.tar.gz" --ueberschreiben); ( syl_import ) >/dev/null 2>&1
has "$OUT" 'DIE Im Archiv kein WoltLab-Forum' && [ -f "$SYL_DIR/index.php" ]; t $(( $? == 0 )) "Archiv ohne Forum: abgelehnt, vorhandenes bleibt"

# ---- Rechte: als root mit 0700/0600 hochgeladen → für nginx/PHP lesbar, Zugangsdatei bleibt 0600
mkdir -p "$SYL_DIR/upload"; echo x > "$SYL_DIR/install.php"; chmod 700 "$SYL_DIR/upload"; chmod 600 "$SYL_DIR/install.php"
syl_perms
is "$(stat -c %a "$SYL_DIR/upload")/$(stat -c %a "$SYL_DIR/install.php")/$(stat -c %a "$SYL_DIR/config.inc.php")" "755/644/600" "Rechte: Ordner 755, Dateien 644, config.inc.php bleibt 600"
# ---- zugang nur im Terminal; remove behält Daten
: > "$OUT"; ( syl_zugang ) > "$T/z.txt" 2>&1 < /dev/null
has "$OUT" 'DIE Notzugang gesperrt: nur'; t $(( $? == 0 )) "zugang: ohne Terminal kein Passwort"
: > "$OUT"; ( syl_remove ) >/dev/null 2>&1
[ ! -e "$NG" ] && [ ! -e "$B" ] && [ -f "$SYL_DIR/index.php" ] && [ -f "$SYL_SECRETS" ] && ! syl_installed && ! grep -q 'DROP' "$T/mysql.in"; t $(( $? == 0 )) "remove: Block/Backup-Hook weg, Dateien + Datenbank + Zugang bleiben"

# ---- Hauptskript: Befehl, Parser, Update, Vervollständigung
grep -q '^    sylvan|sylvanclub|woltlab|forum) cmd_sylvan ;;' "$RSRC" && grep -q 'case "$CMD" in sylvan|sylvanclub|woltlab|forum|zugang|zugaenge|notzugang) continue ;; esac' "$RSRC" \
  && grep -q 'if syl_installed; then ( syl_install ) || warn' "$RSRC" && root_grep -q 'fdroid sylvan zugang install cli'
t $(( $? == 0 )) "Hauptskript: Befehl, Unterbefehle im Parser, Update nur wenn eingerichtet, Vervollständigung"
grep -q 'domain|domains|domaene|domäne) mcow_domain_cmd' "$RSRC" && root_grep -q 'umschalten domain theme zurueck'; t $(( $? == 0 )) "Mailcow: Unterbefehl „domain“ + Vervollständigung"

echo; [ "$FAILN" = 0 ] && echo "sylvan_root_test: $PASS ok, 0 Fehler" || { echo "sylvan_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
