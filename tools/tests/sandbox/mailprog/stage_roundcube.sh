#!/bin/bash
# Echte Prüfung (ohne Server): rcw_fetch mit echtem curl + gpg gegen die GitHub-Veröffentlichung, erzeugte Roundcube-Konfiguration im
# echten Roundcube laden, nginx-Blöcke mit dem echten nginx auf Syntax prüfen. Alles in einem Wegwerf-Ordner.
set -u
mount --make-rprivate / 2>/dev/null || true
mount -t tmpfs tmpfs /srv && mkdir -p /srv/eu /srv/ew && mount -t overlay overlay -o lowerdir=/etc,upperdir=/srv/eu,workdir=/srv/ew /etc || { echo 'kein privates /etc'; exit 2; }
W=${GN_SBX_REPO:?Repo fehlt – über mailprog_sandbox.sh starten}
S=${GN_SBX_DIR:?Arbeitsordner fehlt – über mailprog_sandbox.sh starten}
T=$S/rcreal; rm -rf "$T"; mkdir -p "$T"
SCRIPT=$W/server/ghostnode-root.sh
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
eval "$(sed -n '/^save_kv() {/,/^}/p' "$SCRIPT")"
eval "$(sed -n '/^RC_VERSION=/,/^RC_KEY_URL2=/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-postfach/,/^# <<< gn-postfach/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-mail /,/^# <<< gn-mail$/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-mailprog/,/^# <<< gn-mailprog/p' "$SCRIPT")"
ok() { echo "  ✔ $*"; }; warn() { echo "  ⚠ $*"; }; fail() { echo "  ✖ $*"; }
chown() { :; }
DOMAIN=example.org; APP_USER=ghostnode; WEB_DIR=$W; BACKEND_PORT=18080
MAIL_CONF=$CONF_DIR/mail.conf; MP_CONF=$CONF_DIR/mailprog.conf; PF_CONF=$CONF_DIR/postfach.conf
MAIL_ON=1; MAIL_DOMAIN=example.org; MAIL_RELAY=0; MAIL_RBL=0; MAIL_VIRUS=0; MAIL_IPV6=0; mail_save; mp_load; MP_ON=1; mp_save
MAIL_CERT_DIR=$T/cert; mkdir -p "$MAIL_CERT_DIR"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=mail.example.org" -addext "subjectAltName=DNS:mail.example.org,DNS:autoconfig.example.org" -keyout "$MAIL_CERT_DIR/privkey.pem" -out "$MAIL_CERT_DIR/fullchain.pem" >/dev/null 2>&1
RCW_DIR=$S/roundcube; rm -rf "$RCW_DIR"; RCW_STATE=$T/state; RCW_LOG=$T/log; RCW_ENV=$CONF_DIR/roundcube.env; MP_RUN_DIR=$T/run; RCW_ENV_RUN=$MP_RUN_DIR/roundcube.env; RCW_SOCK=$T/fpm.sock
mkdir -p "$RCW_STATE/db" "$RCW_STATE/temp" "$RCW_LOG"
echo "== 1) echter Download + SHA-256 + Signatur (Roundcube $RC_VERSION)"
# mktemp des Scripts nutzt /var/tmp – hier in den Wegwerf-Ordner umlenken
mktemp() { if [ "${1:-}" = -d ] && [[ "${2:-}" == /var/tmp/* ]]; then command mktemp -d "$T/dl.XXXXXX"; else command mktemp "$@"; fi; }
rcw_fetch "$RCW_DIR"; echo "  rc=$?"
[ -f "$RCW_DIR/public_html/index.php" ] && [ ! -e "$RCW_DIR/installer" ] && [ ! -e "$RCW_DIR/public_html/installer.php" ] && echo "  entpackt: ja (ohne Einrichtungs-Assistent), Besitz/Rechte: $(stat -c %a "$RCW_DIR/program") / $(stat -c %a "$RCW_DIR/index.php")"
echo "== 2) falscher Fingerabdruck → muss abbrechen"
( RC_GPG_FPR=0000000000000000000000000000000000000000; rcw_fetch "$T/falsch" ); echo "  rc=$? (erwartet 1), Ordner da: $([ -e "$T/falsch" ] && echo ja || echo nein)"
echo "== 3) Konfiguration + Look im echten Roundcube laden"
rcw_env_write "$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)" gnc_aaaaaaaaaaaaaaaaaaaaaaaa "gns_$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
rcw_config "$RCW_DIR"; RCW_LOOK_SRC=$W/server/themes/roundcube-ghostnode; rcw_look "$RCW_DIR"; echo "  config rc=$? · $(php -l "$RCW_DIR/config/config.inc.php")"
cat > "$T/probe.php" <<'EOF'
<?php
define('INSTALL_PATH', $argv[1] . '/');
require INSTALL_PATH . 'program/include/iniset.php';
$rc = rcmail::get_instance(0, 'test');
$c = $rc->config;
echo '  skin=', $c->get('skin'), ' plugins=', implode(',', (array)$c->get('plugins')), "\n";
echo '  imap=', $c->get('imap_host'), ' smtp=', $c->get('smtp_host'), ' sieve=', $c->get('managesieve_host'), "\n";
echo '  des_key-Länge=', strlen((string)$c->get('des_key')), ' oauth_provider=', $c->get('oauth_provider'), ' claim=', $c->get('oauth_password_claim'), ' client=', $c->get('oauth_client_id'), ' secret-Länge=', strlen((string)$c->get('oauth_client_secret')), "\n";
$db = $rc->get_dbh(); $db->db_connect('w');
echo '  DB verbunden: ', ($db->is_connected() ? 'ja' : 'NEIN: ' . $db->is_error()), ' · Tabellen: ', count($db->list_tables()), "\n";
$rc->plugins->load_plugins((array)$c->get('plugins'), []);
echo '  geladene Plugins: ', implode(',', $rc->plugins->loaded_plugins()), "\n";
$o = rcmail_oauth::get_instance();
echo '  OAuth eingeschaltet: ', var_export($o->is_enabled(), true), ' · Weiterleitung: ', $o->get_redirect_uri(), "\n";
EOF
( cd "$RCW_DIR" && HTTP_HOST=mail.example.org HTTPS=on php "$T/probe.php" "$RCW_DIR" 2>&1 | grep -v '^$' | cut -c1-300 | head -20 )
ls -la "$RCW_STATE/db" 2>/dev/null | tail -2
echo "== 4) nginx-Blöcke mit dem echten nginx prüfen"
MP_AUTO_SITE=$T/ngx/sites/ghostnode-mailauto.conf; mkdir -p "$T/ngx/sites" "$T/ngx/logs" "$T/ngx/tmp"
rcw_nginx_text 1 | sed "s#/var/log/nginx/#$T/ngx/logs/#g" > "$T/ngx/sites/webmail.conf"
nginx() { return 0; }; svc() { :; }
mkdir -p /etc/nginx/sites-enabled; mp_auto_site 1
cp /etc/nginx/fastcgi_params "$T/ngx/"
cat > "$T/ngx/nginx.conf" <<EOF
pid $T/ngx/nginx.pid; error_log $T/ngx/logs/error.log;
events {}
http {
    client_body_temp_path $T/ngx/tmp; proxy_temp_path $T/ngx/tmp; fastcgi_temp_path $T/ngx/tmp; uwsgi_temp_path $T/ngx/tmp; scgi_temp_path $T/ngx/tmp;
    access_log off;
    include $T/ngx/sites/*.conf;
}
EOF
command nginx -t -c "$T/ngx/nginx.conf" 2>&1 | sed 's/^/  /'
grep -c 'server_name' "$T/ngx/sites/"*.conf | sed 's/^/  /'
echo "== fertig"
