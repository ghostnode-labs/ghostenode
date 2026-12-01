# shellcheck shell=bash disable=SC2034,SC2154,SC1090,SC2016,SC2317
# wird von run.sh eingebunden – echtes Roundcube 1.7.7 meldet sich über „Mit GhostNode anmelden“ (OIDC der Webseite) an und
# verbindet sich mit dem Sitzungspasswort (oauth_password_claim) per IMAP/TLS mit dem echten Dovecot. Nur Sandbox, Test-Konten.
# Abweichungen NUR hier: http statt https zwischen Roundcube und Webseite (php -S), Zustimmungs-Schritt der Webseite wird über
# oa_check_request() + oa_issue_code() nachgestellt (Anmeldung/Rechte der Seite selbst prüfen sso_test.php / mailprog_test.php).
P=0; F=0
cat /srv/ca.pem >> /etc/ssl/certs/ca-certificates.crt   # nur Sandbox: selbst signiertes Test-Zertifikat als vertrauenswürdig (echt: Let's Encrypt)
chk() { if eval "$2"; then P=$((P+1)); echo "  ok   $1"; else F=$((F+1)); echo "  FAIL $1   [$3]"; fi; }
echo "log_path = /var/log/dovecot.log" >> /etc/dovecot/dovecot.conf; dovecot stop 2>/dev/null; sleep 1; dovecot -c /etc/dovecot/dovecot.conf; sleep 1
kill "$WEBPID" 2>/dev/null; sleep 0.7
cat > /srv/router.php <<'EOF'
<?php chdir('/srv/web'); $u = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($u === '/.well-known/openid-configuration') { $_GET['r'] = 'oidc'; $u = '/oauth.php'; }
if (preg_match('#^/oauth/(token|userinfo|jwks|authorize)$#', $u, $m)) { $_GET['r'] = $m[1]; $u = '/oauth.php'; }
foreach (['/mailauth.php', '/mailconfig.php', '/oauth.php'] as $f) if ($u === $f) { $_SERVER['SCRIPT_NAME'] = $f; require ltrim($f, '/'); exit; }
http_response_code(404);
EOF
runuser -u ghostnode -- env PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:18080 /srv/router.php > /srv/log/web.log 2>&1 &
WEBPID=$!
# Roundcube: echter Baum, Konfiguration + Look vom Root-Script
RCW_DIR=/srv/rc; RCW_STATE=/srv/rcstate; RCW_LOG=/srv/rclog; mkdir -p /srv/rc "$RCW_STATE/db" "$RCW_STATE/temp" "$RCW_LOG"
cp -a "$S/roundcube/." /srv/rc/; rm -rf /srv/rc/installer /srv/rc/public_html/installer.php
chown() { command chown "$@" 2>/dev/null || true; }
rcw_config /srv/rc; RCW_LOOK_SRC=$W/server/themes/roundcube-ghostnode; rcw_look /srv/rc
cat >> /srv/rc/config/config.inc.php <<'EOF'
// ---- nur Sandbox: Webseite läuft hier ohne TLS unter php -S
$config['oauth_config_uri'] = 'http://127.0.0.1:18080/.well-known/openid-configuration';
$config['oauth_issuer'] = 'http://127.0.0.1:18080';
$config['use_https'] = false;
$config['oauth_debug'] = true;
EOF
cat > /srv/oidcapp.php <<'EOF'
<?php $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require '/srv/web/inc/core/pages.php'; require '/srv/web/inc/modules/oidc.php';
oidc_schema(); $cid = 'gnc_' . bin2hex(random_bytes(12)); $sec = 'gns_' . bin2hex(random_bytes(24));
site_db()->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created, req_perm) VALUES (0, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([OIDC_ROUNDCUBE_NAME, $cid, hash('sha256', $sec), json_encode(['http://127.0.0.1:18090/index.php/login/oauth']), 'http://127.0.0.1:18090', time(), 'mail.webmail']);
set_setting('roundcube_oidc_client', $cid); set_setting('webmail_url', 'https://mail.example.org'); oidc_key();
echo "$cid $sec\n";
EOF
read -r CID SEC < <(runuser -u ghostnode -- php /srv/oidcapp.php)
rcw_env_write "$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)" "$CID" "$SEC"
php -d open_basedir=/srv/rc:/srv/rcstate:/srv/rclog:/etc/ghostnode-mail/roundcube.env:/etc/ssl/certs:/usr/share/zoneinfo:/tmp -d upload_tmp_dir=/srv/rcstate/temp -d session.save_path=/srv/rcstate/temp -d memory_limit=128M -S 127.0.0.1:18090 -t /srv/rc/public_html > /srv/log/rc.log 2>&1 &
RCPID=$!
sleep 1.5
cat > /srv/consent.php <<'EOF'
<?php // stellt den Schritt „angemeldet + Recht geprüft → Code“ der Webseite nach (oauth.php macht genau diese Aufrufe)
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = '127.0.0.1:18080'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
require '/srv/web/inc/core/pages.php'; require '/srv/web/inc/modules/oidc.php';
parse_str((string)parse_url($argv[1], PHP_URL_QUERY), $q);
try { $req = oa_check_request($q); } catch (Throwable $e) { echo 'ERR ' . $e->getMessage() . "\n"; exit(1); }
[$app, $scopes, $red, $state, $ch, $oidc] = $req;
$u = user_load((int)$argv[2]);
if (!oidc_first_party($app)) { echo "ERR nicht eigene App\n"; exit(1); }
if (!oidc_user_allowed($app, $u)) { echo "DENIED\n"; exit(0); }
echo oa_redirect_url($red, ['code' => oa_issue_code($app, (int)$u['id'], $scopes, $red, $ch, $oidc), 'state' => $state]), "\n";
EOF
login() {   # login KONTO-ID JAR → Ziel der letzten Weiterleitung
    local uid=$1 jar=$2 loc cb
    rm -f "$jar"
    loc=$(curl -s -m 20 -c "$jar" -b "$jar" -o /dev/null -D - 'http://127.0.0.1:18090/?_task=login&_action=oauth' | sed -n 's/^[Ll]ocation: //p' | tr -d '\r')
    printf '%s' "$loc" > /srv/loc1
    cb=$(runuser -u ghostnode -- php /srv/consent.php "$loc" "$uid"); printf '%s' "$cb" > /srv/cb
    case "$cb" in http://127.0.0.1:18090/*) ;; *) echo "$cb"; return 0 ;; esac
    curl -s -m 40 -c "$jar" -b "$jar" -o /srv/log/cb.html -D - "$cb" | sed -n 's/^[Ll]ocation: //p' | tr -d '\r' | tail -1
}
echo "== Roundcube ↔ Webseite (OIDC) ↔ Dovecot"
r=$(login "$UA" /srv/jarA); LOC1=$(cat /srv/loc1); CB=$(cat /srv/cb)
chk "Roundcube leitet zur Anmeldung der Webseite (authorize, PKCE S256, nonce, scope openid profile)" '[[ "$LOC1" == http://127.0.0.1:18080/oauth/authorize\?* && "$LOC1" == *code_challenge_method=S256* && "$LOC1" == *nonce=* && "$LOC1" == *client_id='"$CID"'* && "$LOC1" == *scope=openid+profile* ]]' "$LOC1"
chk "Rückleitung genau auf index.php/login/oauth (so ist die App registriert)" '[[ "$CB" == http://127.0.0.1:18090/index.php/login/oauth\?code=* ]]' "$CB"
chk "anna (mail.webmail): Roundcube meldet an und geht ins Postfach" '[[ "$r" == *_task=mail* ]]' "$r | $(tail -3 /srv/rclog/errors.log 2>/dev/null | cut -c1-300)"
sleep 1
chk "Dovecot: Anmeldung des Webmailers als u<ID>@mailbox… von 127.0.0.1 über TLS" 'grep -Eq "imap-login: Info: (Login|Logged in): user=<u'"$UA"'@mailbox.ghostnode.invalid>, method=PLAIN, rip=127.0.0.1, lip=127.0.0.1, .*TLS" /var/log/dovecot.log' "$(tail -3 /var/log/dovecot.log)"
b=$(curl -s -m 40 -b /srv/jarA -c /srv/jarA 'http://127.0.0.1:18090/?_task=mail&_mbox=INBOX');
chk "Postfach-Seite lädt, zeigt die eigene Adresse, GhostNode-Look ist eingebunden" '[[ "$b" == *"anna@example.org"* && "$b" == *"ghostnode_look/ghostnode.css"* && "$b" == *"ghostnode_look/ghostnode.js"* ]]' "$(echo "$b" | head -c 300)"
l=$(curl -s -m 40 -b /srv/jarA -c /srv/jarA -H 'X-Roundcube-Request: 1' 'http://127.0.0.1:18090/?_task=mail&_action=list&_mbox=INBOX&_remote=1')
chk "Nachrichtenliste über IMAP (zweite Verbindung mit demselben Sitzungspasswort)" '[[ "$l" == *"exec"* || "$l" == *"env"* ]]' "$(echo "$l" | head -c 200)"
sv=$(curl -s -m 40 -b /srv/jarA -c /srv/jarA 'http://127.0.0.1:18090/?_task=settings&_action=plugin.managesieve')
chk "Filter-Seite (managesieve-Plugin) verbindet sich mit Dovecot (kein Verbindungsfehler)" '[[ "$sv" != *"Unable to connect"* && "$sv" != *"Verbindung zum Server"*"fehlgeschlagen"* ]] && grep -Eq "managesieve-login: Info: (Login|Logged in): user=<u'"$UA"'@mailbox.ghostnode.invalid>" /var/log/dovecot.log' "$(grep managesieve /var/log/dovecot.log | tail -2)"
n=$(runuser -u ghostnode -- php -r 'require "/srv/web/inc/core/auth.php"; require "/srv/web/inc/modules/mailprog.php"; $s = site_db()->query("SELECT COUNT(*) FROM audit_log WHERE action = \"Webmail: angemeldet\""); echo $s->fetchColumn();')
chk "Webseite protokolliert die Webmail-Anmeldung" '[ "$n" -ge 2 ]' "$n"
r=$(login "$UB" /srv/jarB)
chk "bert (ohne mail.webmail): Webseite gibt keinen Code aus" '[ "$r" = DENIED ]' "$r"
chk "kein Geheimnis im Roundcube-Protokoll außerhalb des Debug-Protokolls" '! grep -rqsF -e "$SEC" /srv/rclog/errors.log /srv/log/rc.log /var/log/dovecot.log' "-"
echo "   Roundcube-Fehlerprotokoll: $(cat /srv/rclog/errors.log 2>/dev/null | wc -l) Zeilen · open_basedir-Meldungen: $(grep -c open_basedir /srv/rclog/errors.log /srv/log/rc.log 2>/dev/null | paste -sd" " -)"; grep -h open_basedir /srv/rclog/errors.log /srv/log/rc.log 2>/dev/null | sed "s/.*open_basedir restriction in effect. //" | sort | uniq -c | head -8
# nginx-Blöcke des Root-Scripts (Webmail, autoconfig/autodiscover) mit dem nginx dieser Umgebung prüfen
if command -v nginx >/dev/null 2>&1 && [ -f /etc/nginx/fastcgi_params ]; then
    mkdir -p /srv/ngx/sites /srv/ngx/logs /srv/ngx/tmp /etc/nginx/sites-enabled /var/www/letsencrypt
    ( RCW_DIR=/var/www/roundcube; rcw_nginx_text 1 ) | sed "s#/var/log/nginx/#/srv/ngx/logs/#g" > /srv/ngx/sites/webmail.conf
    MP_AUTO_SITE=/srv/ngx/sites/ghostnode-mailauto.conf; mp_auto_site 1
    cp /etc/nginx/fastcgi_params /srv/ngx/
    printf 'pid /srv/ngx/nginx.pid; error_log /srv/ngx/logs/error.log;\nevents {}\nhttp {\n    client_body_temp_path /srv/ngx/tmp; proxy_temp_path /srv/ngx/tmp; fastcgi_temp_path /srv/ngx/tmp; uwsgi_temp_path /srv/ngx/tmp; scgi_temp_path /srv/ngx/tmp;\n    access_log off;\n    include /srv/ngx/sites/*.conf;\n}\n' > /srv/ngx/nginx.conf
    r=$(command nginx -t -c /srv/ngx/nginx.conf 2>&1)
    chk "nginx -t: Blöcke für Webmail und autoconfig/autodiscover ($(command nginx -v 2>&1 | sed 's/.*: //'))" '[[ "$r" == *"test is successful"* ]] && grep -q "server_name mail.example.org" /srv/ngx/sites/webmail.conf && grep -q "autoconfig.example.org" /srv/ngx/sites/ghostnode-mailauto.conf' "$r"
fi
echo "== Ergebnis: $P ok, $F Fehler"
