# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-ftp: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-ftp (FTPS-Eingang für Poster (vsftpd))
setup_ftp() {
    step "FTPS-Eingang für Poster"
    need_port 21 vsftpd
    apt-get install -y -qq vsftpd libpam-pwdfile >/dev/null
    local inbox="$WEB_DIR/data/uploads/posters/inbox"
    install -d -o "$APP_USER" -g "$APP_USER" -m 0755 "$WEB_DIR/data/uploads" "$WEB_DIR/data/uploads/posters" "$inbox"
    install -d -m 0755 /etc/vsftpd
    # virtueller Benutzer → arbeitet als ghostnode, sieht nur den Poster-Eingang
    printf '%s:%s\n' "$FTP_USER" "$(printf '%s\n' "$FTP_PASS" | openssl passwd -6 -stdin)" > /etc/vsftpd/ftpd.passwd; chmod 600 /etc/vsftpd/ftpd.passwd
    printf 'auth required pam_pwdfile.so pwdfile=/etc/vsftpd/ftpd.passwd\naccount required pam_permit.so\n' > /etc/pam.d/vsftpd.ghostnode
    local cert=/etc/ssl/certs/ssl-cert-snakeoil.pem key=/etc/ssl/private/ssl-cert-snakeoil.key
    [ -s /etc/coturn/certs/fullchain.pem ] && { cert=/etc/ghostnode/tls/fullchain.pem; key=/etc/ghostnode/tls/privkey.pem; }
    [ -s "$cert" ] || { apt-get install -y -qq ssl-cert >/dev/null; make-ssl-cert generate-default-snakeoil --force-overwrite >/dev/null 2>&1 || true; }
    cat > /etc/vsftpd.conf <<EOF
# erzeugt von ghostnode-root.sh – nur der Poster-Eingang, nur verschlüsselt (FTPS)
listen=YES
listen_ipv6=NO
anonymous_enable=NO
local_enable=YES
write_enable=YES
local_umask=022
guest_enable=YES
guest_username=$APP_USER
virtual_use_local_privs=YES
local_root=$inbox
chroot_local_user=YES
allow_writeable_chroot=YES
pam_service_name=vsftpd.ghostnode
hide_ids=YES
dirmessage_enable=NO
xferlog_enable=YES
pasv_enable=YES
pasv_min_port=$FTP_PASV_MIN
pasv_max_port=$FTP_PASV_MAX
ssl_enable=YES
allow_anon_ssl=NO
force_local_data_ssl=YES
force_local_logins_ssl=YES
ssl_tlsv1=NO
ssl_sslv2=NO
ssl_sslv3=NO
require_ssl_reuse=NO
ssl_ciphers=HIGH
rsa_cert_file=$cert
rsa_private_key_file=$key
max_clients=20
max_per_ip=4
EOF
    svc enable vsftpd; svc restart vsftpd
    ok "FTPS: Benutzer „$FTP_USER“ (Passwort in $CRED), Ordner = Poster-Eingang (je Slot ein Unterordner)"
}
# <<< gn-ftp
