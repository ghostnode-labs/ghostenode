# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-turn: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-turn (TURN/STUN für Anrufe: coturn)
setup_turn() {
    step "TURN/STUN für Anrufe ($TURN_HOST)"
    need_port 3478 turnserver; need_port 5349 turnserver
    apt-get install -y -qq coturn >/dev/null
    install -d -m 0750 -o root -g turnserver /etc/coturn/certs 2>/dev/null || install -d -m 0750 /etc/coturn/certs
    local tls=""; [ -s /etc/coturn/certs/fullchain.pem ] && tls=1
    cat > /etc/turnserver.conf <<EOF
# erzeugt von ghostnode-root.sh – Zugangsdaten werden von der Webseite je Konto für 6 h erzeugt (HMAC, use-auth-secret)
listening-port=3478
$( [ -n "$tls" ] && printf 'tls-listening-port=5349\ncert=/etc/coturn/certs/fullchain.pem\npkey=/etc/coturn/certs/privkey.pem\nno-tlsv1\nno-tlsv1_1\n' )
fingerprint
no-rfc5780
use-auth-secret
static-auth-secret=$TURN_SECRET
realm=$DOMAIN
server-name=$TURN_HOST
min-port=$TURN_MIN
max-port=$TURN_MAX
total-quota=200
user-quota=12
stale-nonce=600
no-cli
no-multicast-peers
no-loopback-peers
# kein TCP-Relais (RFC 6062): WebRTC braucht es nie; ohne es kann niemand über TURN TCP-Dienste erreichen – auch nicht die
# eigene öffentliche Adresse (die darf nicht gesperrt werden, sonst gehen Relais-zu-Relais-Anrufe über diesen Server nicht)
no-tcp-relay
# keine Weiterleitung in private/besondere Netze (Schutz vor Missbrauch als Brücke ins Server-Netz, SSRF; Cloud-Metadaten 169.254.169.254)
denied-peer-ip=0.0.0.0-0.255.255.255
denied-peer-ip=10.0.0.0-10.255.255.255
denied-peer-ip=100.64.0.0-100.127.255.255
denied-peer-ip=127.0.0.0-127.255.255.255
denied-peer-ip=169.254.0.0-169.254.255.255
denied-peer-ip=172.16.0.0-172.31.255.255
denied-peer-ip=192.0.0.0-192.0.0.255
denied-peer-ip=192.168.0.0-192.168.255.255
denied-peer-ip=198.18.0.0-198.19.255.255
denied-peer-ip=240.0.0.0-255.255.255.255
denied-peer-ip=::
denied-peer-ip=::1
denied-peer-ip=::ffff:0.0.0.0-::ffff:255.255.255.255
denied-peer-ip=64:ff9b::-64:ff9b::ffff:ffff
denied-peer-ip=fc00::-fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff
denied-peer-ip=fe80::-febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff
simple-log
EOF
    chmod 640 /etc/turnserver.conf; chgrp turnserver /etc/turnserver.conf 2>/dev/null || true
    [ -f /etc/default/coturn ] && sed -i 's/^#\?TURNSERVER_ENABLED=.*/TURNSERVER_ENABLED=1/' /etc/default/coturn
    # Webseite: TURN-Adressen + Geheimnis (data/keys/turn.json, nur für PHP lesbar)
    local urls="\"stun:$TURN_HOST:3478\",\"turn:$TURN_HOST:3478?transport=udp\",\"turn:$TURN_HOST:3478?transport=tcp\""
    [ -n "$tls" ] && urls="$urls,\"turns:$TURN_HOST:5349?transport=tcp\""
    if want web; then
        printf '{"urls":[%s],"secret":"%s"}\n' "$urls" "$TURN_SECRET" > "$WEB_DIR/data/keys/turn.json"
        chown "$APP_USER:$APP_USER" "$WEB_DIR/data/keys/turn.json"; chmod 600 "$WEB_DIR/data/keys/turn.json"
    else
        # Webseite liegt auf Plesk: Datei zum Hochladen nach data/keys/turn.json der Plesk-Seite
        printf '{"urls":[%s],"secret":"%s"}\n' "$urls" "$TURN_SECRET" > "$CONF_DIR/turn-fuer-plesk.json"; chmod 600 "$CONF_DIR/turn-fuer-plesk.json"
    fi
    svc enable coturn; svc restart coturn
    ok "coturn: 3478 (UDP/TCP)$([ -n "$tls" ] && echo ', 5349 (TLS)'), Relais-Ports $TURN_MIN–$TURN_MAX"
    if want web; then ok "Webseite kennt den Server (data/keys/turn.json)"
    else warn "Plesk: $CONF_DIR/turn-fuer-plesk.json als data/keys/turn.json in die Webseite hochladen (Dateimanager, Rechte 600) – dann gehen Anrufe über diesen Server."; fi
    [ -n "$tls" ] || warn "TURN ohne TLS – nach „$0 certs“ wird 5349 (TLS) automatisch ergänzt."
}
# <<< gn-turn
