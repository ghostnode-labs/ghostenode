#!/bin/bash
# Sandbox (nur innerhalb „unshare -m“): echtes Dovecot + Postfix in einem privaten Mount-Namensraum – entweder aus entpackten Paketen über dem
# laufenden System (Dovecot 2.3) oder in einem eigenen Wurzelbaum (GN_SBX_ROOTFS, z. B. Ubuntu 26.04 mit Dovecot 2.4).
# Prüft die vom Root-Script erzeugten Konfigurationen und den ganzen Ablauf mit Test-Konten (SQLite im tmpfs) – nichts davon berührt das System.
set -u
S=${GN_SBX_DIR:?Arbeitsordner fehlt – über mailprog_sandbox.sh starten}
SBX=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
W=${GN_SBX_REPO:?Repo fehlt – über mailprog_sandbox.sh starten}
STAGE=${1:-all}
mount --make-rprivate / 2>/dev/null || true
if [ -n "${GN_SBX_ROOTFS:-}" ] && [ -z "${GN_SBX_INROOT:-}" ]; then
    # Wurzelbaum einer anderen Distribution (z. B. Ubuntu 26.04 mit Dovecot 2.4): schreibbare Schicht im tmpfs darüber, dann dort hinein wechseln.
    # Der Wurzelbaum selbst bleibt unverändert; Repo, Arbeitsordner und diese Skripte werden hineingebunden.
    mount -t tmpfs tmpfs /mnt || { echo "kein tmpfs"; exit 2; }
    mkdir -p /mnt/up /mnt/wk /mnt/root
    mount -t overlay overlay -o "lowerdir=$GN_SBX_ROOTFS,upperdir=/mnt/up,workdir=/mnt/wk" /mnt/root || { echo "overlay über den Wurzelbaum fehlgeschlagen"; exit 2; }
    mkdir -p /mnt/root/sbx/repo /mnt/root/sbx/work /mnt/root/sbx/scripts
    mount -t proc proc /mnt/root/proc; mount --bind /dev /mnt/root/dev
    mount --bind "$W" /mnt/root/sbx/repo; mount --bind "$S" /mnt/root/sbx/work; mount --bind "$SBX" /mnt/root/sbx/scripts
    exec chroot /mnt/root env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin LANG=C.UTF-8 HOME=/root \
        GN_SBX_INROOT=1 GN_SBX_DIR=/sbx/work GN_SBX_REPO=/sbx/repo GN_SBX_STAGE="${GN_SBX_STAGE:-mail}" bash /sbx/scripts/run.sh "$@"
fi
ip link set lo up 2>/dev/null || { echo "kein lo"; exit 2; }
mount -t tmpfs tmpfs /srv || { echo "kein tmpfs"; exit 2; }
mkdir -p /srv/web /srv/data /srv/log
if [ -z "${GN_SBX_INROOT:-}" ]; then   # entpackte Pakete über das laufende System legen (nur in diesem Namensraum)
    mkdir -p /srv/o/usr-up /srv/o/usr-wk /srv/o/etc-up /srv/o/etc-wk /srv/o/var-up /srv/o/var-wk
    mount -t overlay overlay -o "lowerdir=$S/mroot/usr:/usr,upperdir=/srv/o/usr-up,workdir=/srv/o/usr-wk" /usr || { echo "overlay /usr fehlgeschlagen"; exit 2; }
    mount -t overlay overlay -o "lowerdir=$S/mroot/etc:/etc,upperdir=/srv/o/etc-up,workdir=/srv/o/etc-wk" /etc || { echo "overlay /etc fehlgeschlagen"; exit 2; }
    mount -t overlay overlay -o "lowerdir=$S/mroot/var:/var,upperdir=/srv/o/var-up,workdir=/srv/o/var-wk" /var || { echo "overlay /var fehlgeschlagen"; exit 2; }
fi
mount -t tmpfs tmpfs /run
echo "== Umgebung: $(. /etc/os-release; echo "$PRETTY_NAME") · Dovecot $(dovecot --version 2>/dev/null) · Postfix $(postconf -d -h mail_version 2>/dev/null) · PHP $(php -r 'echo PHP_VERSION;') · $(nginx -v 2>&1)"
mkdir -p /run/php
# Benutzer
add() { grep -q "^$1:" /etc/passwd || { echo "$1:x:$2:$2::$3:/usr/sbin/nologin" >> /etc/passwd; echo "$1:x:$2:" >> /etc/group; }; }
add dovecot 901 /usr/lib/dovecot; add dovenull 902 /nonexistent; add vmail 5000 /var/vmail; add postfix 903 /var/spool/postfix; add ghostnode 904 /srv/web
grep -q '^postdrop:' /etc/group || echo "postdrop:x:905:" >> /etc/group
# Webseite (Kopie im tmpfs, für alle lesbar) + Test-Daten-Ordner über auto_prepend
( cd "$W" && tar -cf - --exclude=.git --exclude=./data . ) | tar -xf - -C /srv/web
chown -R root:root /srv/web; chmod -R a+rX /srv/web
mkdir -p /srv/web/data; chown ghostnode:ghostnode /srv/web/data; chmod 700 /srv/web/data
PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
# Zertifikat (selbst signiert) für mail.example.org
mkdir -p /etc/letsencrypt/live/ghostnode
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=mail.example.org" -addext "subjectAltName=DNS:mail.example.org,DNS:example.org" \
    -keyout /etc/letsencrypt/live/ghostnode/privkey.pem -out /etc/letsencrypt/live/ghostnode/fullchain.pem >/dev/null 2>&1
cp /etc/letsencrypt/live/ghostnode/fullchain.pem /srv/ca.pem

# ---- Root-Script-Blöcke laden (wie die Tests), Kommandos echt – außer Diensteverwaltung/Paketen/Firewall
SCRIPT=$W/server/ghostnode-root.sh
CONF_DIR=/etc/ghostnode; mkdir -p "$CONF_DIR"; chown root:ghostnode "$CONF_DIR"; chmod 750 "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(sed -n '/^save_kv() {/,/^}/p' "$SCRIPT")"
eval "$(sed -n '/^RC_VERSION=/,/^RC_KEY_URL2=/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-postfach/,/^# <<< gn-postfach/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-mail /,/^# <<< gn-mail$/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-mailprog/,/^# <<< gn-mailprog/p' "$SCRIPT")"
step() { echo "▶ $*"; }; ok() { echo "  ✔ $*"; }; warn() { echo "  ⚠ $*"; }; fail() { echo "  ✖ $*"; }; die() { echo "✖ $*"; exit 1; }
svc() { echo "  (svc $*)"; }; is_active() { return 0; }; systemctl() { :; }
ufw() { echo "  (ufw $*)"; }; apt-get() { :; }; dpkg() { return 0; }; docker() { return 1; }; nginx() { return 0; }
port_owner() { echo ""; }; public_ip() { echo 203.0.113.7; }; mstdn_installed() { return 1; }; want() { [ "$1" = web ]; }; php_ver() { echo "$PHPV"; }
mail_sync() { mail_load; { echo "# test"; runuser -u ghostnode -- php /srv/web/tools/inbox-deliver.php --export-addresses; } > "$MAIL_RCPT_MAP"; }
mail_init() { return 0; }; mail_rspamd_files() { :; }; mail_state_write() { :; }; mail_check() { return 0; }
DOMAIN=example.org; APP_USER=ghostnode; WEB_DIR=/srv/web; HAS_SYSTEMD=0; YES=1; BACKEND_PORT=18080; TZ_NAME=Europe/Berlin
MAIL_DKIM_DIR=/srv/dkim; MAIL_RSPAMD_DIR=/srv/rspamd; mkdir -p /srv/dkim /srv/rspamd/local.d; echo k > /srv/dkim/example.org.gn2026.key; : > /srv/rspamd/local.d/dkim_signing.conf
MAIL_CRON=/srv/cron-mail; MAIL_F2B=/srv/nof2b/x.conf; MP_F2B=/srv/nof2b/y.conf; MAIL_STATE=/srv/mail.json

# ---- Test-Konten in der Webseite (SQLite in /srv/data)
cat > /srv/setup.php <<'EOF'
<?php
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'example.org'; $_SERVER['HTTPS'] = 'on';
require '/srv/web/inc/core/pages.php'; require '/srv/web/inc/modules/mailprog.php';
$db = site_db();
$role = function (array $p) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['R' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($p as $x) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $x]); return $id; };
$a = auth_create('anna', 'Webseiten-Passwort-1!', $role(['mail.send', 'mail.webmail']), 'Anna');
$b = auth_create('bert', 'Webseiten-Passwort-1!', $role([]), 'Bert');
$c = auth_create('chef', 'Webseiten-Passwort-1!', 1, 'Chefin');
$db->prepare('UPDATE users SET created_at = ?')->execute([date('Y-m-d H:i:s', time() - 30 * 86400)]);
set_setting('inbox_domain', 'post.example.org'); set_setting('mail_domain', 'example.org'); set_setting('mailprog_on', '1'); set_setting('site_url', 'https://example.org');
[, $pa] = mp_pw_create(user_load($a), 'Sandbox A'); [, $pb] = mp_pw_create(user_load($b), 'Sandbox B');
$wp = mp_webmail_pw(user_load($a));
file_put_contents('/srv/pw.env', "UA=$a\nUB=$b\nPA=$pa\nPB=$pb\nWP=$wp\n");
EOF
echo "@chef" > /etc/ghostnode/superusers; chown root:ghostnode /etc/ghostnode/superusers; chmod 640 /etc/ghostnode/superusers
runuser -u ghostnode -- php /srv/setup.php || { echo "Setup der Test-Konten fehlgeschlagen"; exit 2; }
. /srv/pw.env
echo "Test-Konten: anna=u$UA bert=u$UB"

# ---- Konfiguration erzeugen (echte Funktionen des Root-Scripts)
MAIL_ON=1; MAIL_DOMAIN=example.org; MAIL_RELAY=0; MAIL_RBL=0; MAIL_VIRUS=0; MAIL_IPV6=0; mail_save
pf_load; PF_ON=1; pf_save
MP_ON=1; mp_load; MP_ON=1; mp_save
mp_on && echo "mp_on: ja" || { echo "mp_on: NEIN"; exit 2; }
cp /usr/share/postfix/master.cf.dist /etc/postfix/master.cf
postfix() { command postfix "$@"; }
( setup_postbox ) 2>&1 | sed 's/^/  | /'
echo "== doveconf -n"; doveconf -n > /srv/log/doveconf.txt 2>/srv/log/doveconf.err; echo "rc=$? Zeilen=$(wc -l < /srv/log/doveconf.txt)"; cat /srv/log/doveconf.err | head -5
echo "== postfix check"; command postfix check 2>&1 | head -10; echo "rc=${PIPESTATUS[0]}"
echo "== postconf -M (eigene Dienste)"; postconf -M 2>&1 | grep -E '^(587|465|gnpolicy|gnpostfach|smtp +inet|smtpd +pass|submission)'
echo "== postconf -P 587"; postconf -P '587/inet/*' 2>&1 | head -30
echo "== Karten"; head -20 /etc/postfix/gn_mailprog_alias /etc/postfix/gn_mailprog_senders /etc/dovecot/gn-users /etc/postfix/gn_transport 2>&1
ls -la /etc/ghostnode /etc/ghostnode-mail /usr/local/lib/ghostnode /var/lib/ghostnode/sieve 2>&1
cp /etc/dovecot/dovecot.conf /etc/postfix/main.cf /etc/postfix/master.cf /usr/local/lib/ghostnode/gn-mail-auth* "$S/out/" 2>/dev/null
[ "$STAGE" = conf ] && exit 0

# ---- Dienste starten: Webseite (php -S als ghostnode), Dovecot, Postfix (ohne chroot, ohne Milter – nur in dieser Sandbox)
cat > /srv/router.php <<'EOF'
<?php chdir('/srv/web'); $u = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
foreach (['/mailauth.php', '/mailconfig.php', '/oauth.php'] as $f) if ($u === $f) { $_SERVER['SCRIPT_NAME'] = $f; require ltrim($f, '/'); exit; }
http_response_code(404);
EOF
runuser -u ghostnode -- env PHP_CLI_SERVER_WORKERS=3 php -S 127.0.0.1:18080 /srv/router.php > /srv/log/web.log 2>&1 &
WEBPID=$!; RCPID=""
mkdir -p /var/vmail; chown vmail:vmail /var/vmail; chmod 700 /var/vmail
mkdir -p /var/lib/dovecot /run/dovecot
mkdir -p /var/spool/postfix/private; chown postfix:root /var/spool/postfix/private; chmod 700 /var/spool/postfix/private   # wie nach der Paket-Installation (Dovecot legt dort nur seine Sockets ab)
cleanup() { dovecot stop >/dev/null 2>&1; command postfix stop >/dev/null 2>&1; [ -n "${WEBPID:-}" ] && kill "$WEBPID" 2>/dev/null; [ -n "${RCPID:-}" ] && kill "$RCPID" 2>/dev/null; return 0; }
trap cleanup EXIT; trap 'exit 143' TERM INT
dovecot -c /etc/dovecot/dovecot.conf > /srv/log/dovecot-start.log 2>&1; sleep 1
echo "== dovecot läuft: $(pgrep -c dovecot)"; ss -ltnH | awk '{print $4}' | grep -E ':(993|995|4190|143|110)$' | sort | paste -sd' ' -
. "$SBX/stage_${GN_SBX_STAGE:-mail}.sh"
exit 0
