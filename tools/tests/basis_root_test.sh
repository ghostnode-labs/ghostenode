#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2317,SC2329   # Variablen/Funktionen werden von den eval-geladenen Blöcken benutzt
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Basis-Blöcke „gn-web“, „gn-db“, „gn-unit“, „gn-tls“ in server/ghostnode-root.sh – nur Platzhalter: kein echtes
# apt/systemctl/nginx/certbot/mysql; alle festen Pfade (/etc/nginx, /etc/systemd, /etc/letsencrypt, /var/www, /var/log)
# werden beim Laden auf ein Temp-Verzeichnis umgebogen. Geprüft wird nur Verhalten, das es heute gibt.
# Aufruf: bash tools/tests/basis_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
r() { [ "$1" = 0 ] && t 1 "$2" || t 0 "$2"; }
has() { grep -qE -- "$2" "$1"; }
hasnt() { ! grep -qE -- "$2" "$1"; }
mode() { stat -c %a "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
for b in web db unit tls; do
    n=$(grep -c "^# >>> gn-$b " "$RSRC"); m=$(grep -c "^# <<< gn-$b\$" "$RSRC")
    is "$n$m" "11" "Block gn-$b: genau ein Anfang und ein Ende"
done

# ---- Umgebung: feste Pfade → $T
mkdir -p "$T/etc/nginx/sites-available" "$T/etc/nginx/sites-enabled" "$T/etc/nginx/conf.d" "$T/etc/systemd/system" "$T/etc/letsencrypt/live/ghostnode" "$T/var/www" "$T/var/log/nginx" "$T/etc/ghostnode" "$T/web/data"
LOG=$T/act.log; : > "$LOG"
ok() { :; }; warn() { echo "WARN $*" >> "$LOG"; }; step() { :; }; die() { echo "DIE $*" >> "$LOG"; exit 1; }
HAS_SYSTEMD=1; APP_USER=$(id -un); DOMAIN=example.test; LIVE_PORT=8787; WEB_DIR=$T/web; CONF_DIR=$T/etc/ghostnode; FRONT=nginx
is_active() { return 1; }; svc() { echo "svc $*" >> "$LOG"; }
apt-get() { echo "apt $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
nginx() { echo "nginx $*" >> "$LOG"; return "${NGINX_RC:-0}"; }
chown() { echo "chown $*" >> "$LOG"; }
chgrp() { echo "chgrp $*" >> "$LOG"; }
install() { local a=() mode=''; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    local m; for m in "${a[@]}"; do mkdir -p "$m"; [ -n "$mode" ] && chmod "$mode" "$m"; done; return 0; }
FIX() { sed -e "s#/etc/nginx#$T/etc/nginx#g" -e "s#/etc/systemd#$T/etc/systemd#g" -e "s#/etc/letsencrypt#$T/etc/letsencrypt#g" \
            -e "s#/var/www#$T/var/www#g" -e "s#/var/log/nginx#$T/var/log/nginx#g"; }
blk() { sed -n "/^# >>> gn-$1/,/^# <<< gn-$1/p" "$RSRC" | FIX; }
eval "$(blk web)"; eval "$(blk db)"; eval "$(blk unit)"; eval "$(blk tls)"
# proxy_vhost steht im Block gn-web
declare -F proxy_vhost >/dev/null; t $(( $? == 0 )) "proxy_vhost liegt im Block gn-web"
declare -F write_db_cfg >/dev/null; t $(( $? == 0 )) "write_db_cfg liegt im Block gn-db"

# ---- nginx_site: Webseite (ohne Zertifikat → Block auf HTTP; Live-Weiterleitung, Fehlerseiten, Proxy)
nginx() { echo "nginx $*" >> "$LOG"; return 0; }
nginx_site ghostnode "example.test www.example.test" 8080 web
F=$T/etc/nginx/sites-available/ghostnode.conf
has "$F" '^server \{'; r $? "nginx_site: server-Block"
has "$F" 'server_name example.test www.example.test;'; r $? "nginx_site: server_name"
has "$F" 'location /\.well-known/acme-challenge/'; r $? "nginx_site: ACME-Pfad"
has "$F" 'proxy_pass http://127\.0\.0\.1:8080;'; r $? "nginx_site: Proxy auf 127.0.0.1:Port"
has "$F" 'location /live/'; r $? "nginx_site(web): /live/ → Live-Dienst"
has "$F" 'proxy_pass http://127\.0\.0\.1:8787;'; r $? "nginx_site(web): Live-Port"
has "$F" 'error_page 502 /__gn_err/502\.html;'; r $? "nginx_site(web): Fehlerseiten"
has "$F" 'location \^~ /data/ \{ return 404; \}'; r $? "nginx_site(web): data/ wird nie ausgeliefert (404)"
has "$F" 'client_max_body_size 70m;'; r $? "nginx_site: Upload-Grenze"
has "$F" 'proxy_set_header X-Forwarded-Proto \$scheme;'; r $? "nginx_site: X-Forwarded-Proto"
hasnt "$F" 'ssl_certificate'; r $? "nginx_site ohne Zertifikat: kein HTTPS-Block"
[ -L "$T/etc/nginx/sites-enabled/ghostnode.conf" ]; r $? "nginx_site: in sites-enabled verlinkt"
has "$CONF_DIR/nginx-sites" '^ghostnode\|example\.test www\.example\.test\|8080\|web$'; r $? "nginx_site: Block gemerkt (nginx-sites)"
has "$T/etc/nginx/sites-available/00-ghostnode-default-tls.conf" 'ssl_reject_handshake on;'; r $? "nginx_site: HTTPS-Standard lehnt unbekannte Namen ab"
# zweiter Aufruf ersetzt den Eintrag statt ihn zu verdoppeln
nginx_site ghostnode "example.test" 8081 web
is "$(grep -c '^ghostnode|' "$CONF_DIR/nginx-sites")" 1 "nginx_site: Eintrag nicht doppelt"
# SSE
nginx_site hr "hr.example.test" 3000 sse
has "$T/etc/nginx/sites-available/hr.conf" 'proxy_buffering off;'; r $? "nginx_site(sse): nicht puffern"
has "$T/etc/nginx/sites-available/hr.conf" 'proxy_read_timeout 3600s;'; r $? "nginx_site(sse): lange offen"
hasnt "$T/etc/nginx/sites-available/hr.conf" 'location /live/'; r $? "nginx_site(sse): kein /live/"
# redirect
nginx_site old "old.example.test" 1 redirect
has "$T/etc/nginx/sites-available/old.conf" 'return 302 https://example\.test\$request_uri;'; r $? "nginx_site(redirect): 302 auf Hauptdomain"
# mit Zertifikat: HTTP → HTTPS-Umleitung + HSTS + TLS-Protokolle
echo x > "$T/etc/letsencrypt/live/ghostnode/fullchain.pem"; echo x > "$T/etc/letsencrypt/live/ghostnode/privkey.pem"
nginx_site ghostnode "example.test" 8080 web
F=$T/etc/nginx/sites-available/ghostnode.conf
has "$F" 'return 301 https://\$host\$request_uri;'; r $? "nginx_site mit Zertifikat: HTTP leitet um"
has "$F" 'listen 443 ssl;'; r $? "nginx_site mit Zertifikat: HTTPS-Block"
has "$F" 'ssl_protocols TLSv1\.2 TLSv1\.3;'; r $? "nginx_site: nur TLS 1.2/1.3"
has "$F" 'Strict-Transport-Security "max-age=31536000; includeSubDomains" always'; r $? "nginx_site: HSTS mit Subdomains"
HSTS_SUBDOMAINS=0 nginx_site ghostnode "example.test" 8080 web
has "$F" 'Strict-Transport-Security "max-age=31536000" always'; r $? "nginx_site: HSTS_SUBDOMAINS=0 ohne Subdomains"
# fehlerhafte Konfiguration wird zurückgenommen
nginx() { echo "nginx $*" >> "$LOG"; return 1; }
( nginx_site kaputt "k.example.test" 9 plain ) >/dev/null 2>&1; RC=$?
t $(( RC != 0 )) "nginx_site: fehlerhafte Konfiguration bricht ab"
[ ! -e "$T/etc/nginx/sites-available/kaputt.conf" ] && [ ! -e "$T/etc/nginx/sites-enabled/kaputt.conf" ]; r $? "nginx_site: fehlerhafter Block zurückgenommen"
nginx() { echo "nginx $*" >> "$LOG"; return 0; }
# nginx_refresh schreibt gemerkte Blöcke neu
rm -f "$T/etc/nginx/sites-available/hr.conf"; nginx_refresh
[ ! -e "$T/etc/nginx/sites-available/hr.conf" ]; r $? "nginx_refresh: fehlende Datei wird nicht erfunden (nur vorhandene Blöcke)"
echo "# alt" > "$T/etc/nginx/sites-available/hr.conf"; nginx_refresh
has "$T/etc/nginx/sites-available/hr.conf" 'proxy_buffering off;'; r $? "nginx_refresh: vorhandener Block neu geschrieben"

# ---- proxy_vhost: nginx → nginx_site; Apache → Proxy-Datei
FRONT=nginx; proxy_vhost bot2 "bot2.example.test" 4000
has "$T/etc/nginx/sites-available/bot2.conf" 'proxy_pass http://127\.0\.0\.1:4000;'; r $? "proxy_vhost(nginx): Block über nginx_site"
FRONT=apache; mkdir -p "$T/etc/apache2/sites-available"
sed -e "s#/etc/apache2#$T/etc/apache2#g" <<< "$(declare -f proxy_vhost)" > "$T/pv.sh"; . "$T/pv.sh"
a2ensite() { echo "a2ensite $*" >> "$LOG"; }; apache2ctl() { return 0; }
proxy_vhost web2 "web2.example.test" 4001 sse
A=$T/etc/apache2/sites-available/web2.conf
has "$A" 'ServerName web2\.example\.test'; r $? "proxy_vhost(apache): ServerName"
has "$A" 'ProxyPass / http://127\.0\.0\.1:4001/ flushpackets=on keepalive=On'; r $? "proxy_vhost(apache,sse): flushpackets"
has "$A" 'RequestHeader set X-Real-IP "%\{REMOTE_ADDR\}s"'; r $? "proxy_vhost(apache): Absender-IP fest gesetzt"
proxy_vhost web3 "web3.example.test" 4002
has "$T/etc/apache2/sites-available/web3.conf" 'ProxyTimeout 60'; r $? "proxy_vhost(apache): Standard-Timeout 60"
hasnt "$T/etc/apache2/sites-available/web3.conf" 'flushpackets'; r $? "proxy_vhost(apache): ohne sse kein flushpackets"
FRONT=nginx

# ---- write_unit: Härtung + Rechte
write_unit ghostnode-demo "Demo" /opt/demo /opt/demo/index.js /etc/ghostnode/demo.env demoUser /opt/demo/data
U=$T/etc/systemd/system/ghostnode-demo.service
for k in 'User=demoUser' 'Group=demoUser' 'WorkingDirectory=/opt/demo' 'EnvironmentFile=/etc/ghostnode/demo.env' 'ExecStart=/usr/bin/node /opt/demo/index.js' \
         'NoNewPrivileges=true' 'ProtectSystem=strict' 'ProtectHome=true' 'PrivateTmp=true' 'PrivateDevices=true' 'ProtectProc=invisible' \
         'RestrictSUIDSGID=true' 'LockPersonality=true' 'ProtectKernelModules=true' 'RestrictNamespaces=true' 'UMask=0077' 'Restart=always' \
         'RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK' 'CapabilityBoundingSet=$' 'ReadWritePaths=/opt/demo/data' 'WantedBy=multi-user.target'; do
    has "$U" "^${k}"; r $? "write_unit: $k"
done
hasnt "$U" 'EnvironmentFile=-'; r $? "write_unit: ohne 8. Argument keine optionale Zusatz-Env"
hasnt "$U" 'PASS|SECRET|TOKEN'; r $? "write_unit: keine Geheimnisse in der Unit"
grep -q 'daemon-reload' "$LOG"; r $? "write_unit: systemctl daemon-reload"
write_unit ghostnode-two "Zwei" /opt/two /opt/two/a.js /etc/ghostnode/two.env
has "$T/etc/systemd/system/ghostnode-two.service" "^User=$APP_USER\$"; r $? "write_unit: Standard-Benutzer = APP_USER"
hasnt "$T/etc/systemd/system/ghostnode-two.service" '^ReadWritePaths='; r $? "write_unit: ohne Ordner keine ReadWritePaths"
write_unit ghostnode-three "Drei" /opt/t /opt/t/a.js /etc/ghostnode/t.env u /opt/t/d /etc/ghostnode/extra.env
has "$T/etc/systemd/system/ghostnode-three.service" '^EnvironmentFile=-/etc/ghostnode/extra\.env'; r $? "write_unit: optionale zweite Env-Datei mit „-“"
HAS_SYSTEMD=0; write_unit ghostnode-none "x" /a /a/b /e; [ ! -e "$T/etc/systemd/system/ghostnode-none.service" ]; r $? "write_unit: ohne systemd nichts schreiben"; HAS_SYSTEMD=1

# ---- Datenbank: data/config.php (0600, mysql-Treiber, Sperrzeile), alte MySQL (0600)
DB_NAME=gndb; DB_USER=gnuser; DB_PASS='p"ss$w0rd'
write_db_cfg gn_
C=$WEB_DIR/data/config.php
is "$(mode "$C")" 600 "write_db_cfg: config.php 0600"
head -1 "$C" | grep -q '^<?php http_response_code(404); exit; ?>$'; r $? "write_db_cfg: erste Zeile sperrt direkten Abruf"
tail -n +2 "$C" | php -r '$j=json_decode(file_get_contents("php://stdin"),true); exit(($j["driver"]??"")==="mysql" && $j["name"]==="gndb" && $j["user"]==="gnuser" && $j["pass"]==="p\"ss\$w0rd" && $j["prefix"]==="gn_" && $j["socket"]==="/run/mysqld/mysqld.sock" ? 0 : 1);'
r $? "write_db_cfg: JSON mit Treiber/Name/Benutzer/Passwort/Präfix/Socket"
grep -q "chown $APP_USER:$APP_USER $C" "$LOG"; r $? "write_db_cfg: Besitzer = APP_USER"
OLD_DB_HOST=old.example.test; OLD_DB_PORT=3307; OLD_DB_USER=olduser; OLD_DB_PASS='a"b'
( umask 022; old_db_cnf )
is "$(mode "$CONF_DIR/old-db.cnf")" 600 "old_db_cnf: 0600"
has "$CONF_DIR/old-db.cnf" '^host=old\.example\.test$'; r $? "old_db_cnf: Host"
has "$CONF_DIR/old-db.cnf" '^port=3307$'; r $? "old_db_cnf: Port"
has "$CONF_DIR/old-db.cnf" '^password="a\\"b"$'; r $? "old_db_cnf: Passwort mit maskiertem Anführungszeichen"
# setup_olddb ohne OLD_DB_HOST/MariaDB: nichts tun
OLD_DB_HOST=; DB_ENGINE=mariadb; setup_olddb; r $? "setup_olddb: ohne alte MySQL kein Eingriff"
# sqlite_users zählt Benutzer in SQLite-Dateien
mkdir -p "$WEB_DIR/data"
if php -r 'exit(extension_loaded("pdo_sqlite")?0:1);'; then
    php -r '$p=new PDO("sqlite:".$argv[1]);$p->exec("CREATE TABLE users(id INTEGER)");$p->exec("INSERT INTO users VALUES(1),(2)");' "$WEB_DIR/data/site.sqlite"
    is "$(sqlite_users)" 2 "sqlite_users: zählt Benutzer"
else is 1 1 "sqlite_users: pdo_sqlite fehlt (übersprungen)"; fi

# ---- TLS: Verlängerungs-Hook
tls_deploy_hook
H=$T/etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh
[ -x "$H" ]; r $? "tls_deploy_hook: Hook ausführbar"
is "$(mode "$H")" 755 "tls_deploy_hook: Modus 755"
head -1 "$H" | grep -q '^#!/bin/sh$'; r $? "tls_deploy_hook: /bin/sh"
sh -n "$H"; r $? "tls_deploy_hook: Syntax gültig"
has "$H" 'install -m 0640 "\$L/fullchain.pem" "\$L/privkey.pem" /etc/coturn/certs/'; r $? "hook: Kopie für coturn 0640"
has "$H" 'install -m 0640 "\$L/fullchain.pem" "\$L/privkey.pem" /etc/ghostnode/tls/'; r $? "hook: Kopie nach /etc/ghostnode/tls 0640"
has "$H" 'install -d -m 0750 /etc/ghostnode/tls /etc/coturn/certs'; r $? "hook: Ordner 0750"
has "$H" 'for s in coturn vsftpd mumble-server'; r $? "hook: coturn, vsftpd, Mumble neu starten"
has "$H" 'for s in apache2 nginx;'; r $? "hook: Webserver neu laden"
has "$H" 'try-reload-or-restart postfix'; r $? "hook: Postfix"
has "$H" 'try-reload-or-restart dovecot'; r $? "hook: Dovecot"
hasnt "$H" 'PASS|SECRET|TOKEN'; r $? "hook: keine Geheimnisse"
# setup_tls: Abbruchpfade ohne Zertifikatsabruf
NO_TLS=1; LE_EMAIL=""; setup_tls; : > "$LOG"; setup_tls
! grep -q certbot "$LOG"; r $? "setup_tls --no-tls: certbot wird nicht angefasst"
NO_TLS=0; LE_EMAIL=""; setup_tls; ! grep -q 'certbot' "$LOG"; r $? "setup_tls ohne E-Mail: certbot wird nicht installiert"
want() { [ "$1" = web ]; }
NO_TLS=0; LE_EMAIL=a@example.test; rm -f "$T/etc/nginx/sites-available/ghostnode.conf" "$H"; : > "$LOG"; setup_tls; RC=$?
is "$RC" 0 "setup_tls nginx ohne Webseiten-Block: kehrt ohne Fehler zurück"
grep -q 'WARN Die Webseite ist in nginx noch nicht eingerichtet' "$LOG"; r $? "setup_tls nginx ohne Webseiten-Block: Hinweis statt Zertifikat"
[ ! -e "$H" ]; r $? "setup_tls nginx ohne Webseiten-Block: Hook nicht ausgeführt"

echo "basis_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
