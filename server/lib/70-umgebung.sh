# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Kern 70-umgebung: Umgebung erkennen (Pterodactyl/nginx), Rollen, Ports, Pakete, Node.js (S4), Lizenz-Schlüssel der Webseite.
# Geladen von server/ghostnode-root.sh an fester Stelle (gn_lib_ok, gleiche Prüfung wie Module); Inhalt 1:1 aus dem Einstieg.

# ---------------------------------------------------------------- Umgebung erkennen (Pterodactyl, nginx, MySQL)
FRONT=apache; PTERO=0; WINGS_API=""; WINGS_SFTP=""
detect_env() {
    { [ -d /var/www/pterodactyl ] || [ -f /etc/pterodactyl/config.yml ] || [ -x /usr/local/bin/wings ]; } && PTERO=1
    if [ -f /etc/pterodactyl/config.yml ]; then
        WINGS_API=$(awk '/^api:/{a=1;next} a&&/^[^ ]/{a=0} a&&/^  port:/{print $2; exit}' /etc/pterodactyl/config.yml)
        WINGS_SFTP=$(awk '/bind_port:/{print $2; exit}' /etc/pterodactyl/config.yml)
    fi
    [ "$PTERO" = 1 ] && { WINGS_API=${WINGS_API:-8080}; WINGS_SFTP=${WINGS_SFTP:-2022}; }
    # nginx belegt schon 80/443 (z. B. Pterodactyl-Panel) – oder wir haben schon im nginx-Modus eingerichtet → nginx bleibt vorne
    if ss -ltnpH 2>/dev/null | awk '$4 ~ /:(80|443)$/' | grep '"nginx"' >/dev/null || [ -f /etc/nginx/sites-available/ghostnode.conf ]; then FRONT=nginx; fi
    return 0
}
# Rolle „dienste“: Webseite bleibt auf Plesk → Teile der Webseite auslassen, nginx vorne
apply_role() {
    ROLE=${ROLE:-alles}; RUN_MODE=${RUN_MODE:-systemd}; VOICE_HOST=${VOICE_HOST:-voice.${DOMAIN:-example.org}}
    if [ "$ROLE" = dienste ]; then SKIP="${SKIP:+$SKIP,}web,db,ftp,mail"; fi
    FRONT=nginx   # immer nginx als Reverse Proxy vorne (80/443, TLS) – Webseite (Apache intern), Bot, HypeRate dahinter
    return 0
}
port_owner() { { ss -ltnupH "sport = :$1" 2>/dev/null | grep -o 'users:(("[^"]*"' | head -1 | cut -d'"' -f2; } || true; }
need_port() {   # need_port PORT ERLAUBTE_PROZESSE... → abbrechen, wenn ein fremdes Programm den Port belegt
    local p=$1 who; shift; who=$(port_owner "$p")
    [ -z "$who" ] && return 0
    for a in "$@"; do [ "$who" = "$a" ] && return 0; done
    die "Port $p ist schon von „$who“ belegt (Spielserver? anderes Programm?). Bitte freigeben oder den Teil mit --skip=… auslassen."
}
# Pakete installieren, ohne dass sich der Dienst sofort startet (Apache neben nginx würde sonst um Port 80 kämpfen)
install_quiet() {
    local made=0
    [ -e /usr/sbin/policy-rc.d ] || { printf '#!/bin/sh\nexit 101\n' > /usr/sbin/policy-rc.d; chmod 755 /usr/sbin/policy-rc.d; made=1; }
    apt-get install -y -qq "$@" >/dev/null; local rc=$?
    [ "$made" = 1 ] && rm -f /usr/sbin/policy-rc.d
    return $rc
}

# ---------------------------------------------------------------- Teile
base_packages() {
    step "System & Pakete"
    local i=0
    while { command -v fuser >/dev/null && fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock >/dev/null 2>&1; } || pgrep -x 'apt|apt-get|dpkg|unattended-upgr' >/dev/null; do
        [ $i = 0 ] && echo "  … warte auf laufende System-Updates"; i=$((i+1)); [ $i -gt 120 ] && die "Paketverwaltung blockiert."; sleep 5
    done
    find /var/lib/dpkg/updates -type f -size 0 -delete 2>/dev/null || true
    [ -z "$(ls -A /var/lib/dpkg/updates 2>/dev/null)$(dpkg --audit 2>/dev/null)" ] || { dpkg --configure -a && apt-get -f install -y -qq >/dev/null; } || die "Paketverwaltung defekt – „dpkg --configure -a“ von Hand ausführen."
    timedatectl set-timezone "$TZ_NAME" 2>/dev/null || ln -sf "/usr/share/zoneinfo/$TZ_NAME" /etc/localtime
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl gnupg git unzip zip acl openssl cron logrotate fonts-dejavu-core >/dev/null
    id "$APP_USER" >/dev/null 2>&1 || useradd --system --create-home --home-dir /home/$APP_USER --shell /bin/bash "$APP_USER"
    ok "Grundpakete, Benutzer „$APP_USER“, Zeitzone $TZ_NAME"
}

# NodeSource-Paketschlüssel (S4): fester Fingerabdruck des Hauptschlüssels „NSolid <nsolid-gpg@nodesource.com>“ (rsa2048, 2016-05-23).
# Stand 2026-12-06: berechnet aus https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key (gpg --show-keys), gleich bei keys.openpgp.org,
# und dieser Schlüssel signiert https://deb.nodesource.com/node_22.x/dists/nodistro/InRelease. NodeSource veröffentlicht den Fingerabdruck
# nicht ausdrücklich in seiner Anleitung (github.com/nodesource/distributions) – bei einem Schlüsselwechsel dort nachsehen und hier eintragen.
NODESOURCE_FPR=6F71F525282841EEDAF851B42F59B5F99B1BE0B4
NODESOURCE_KEY_URL=https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key
NODESOURCE_KEYRING=${NODESOURCE_KEYRING:-/etc/apt/keyrings/nodesource.gpg}
NODESOURCE_LIST=${NODESOURCE_LIST:-/etc/apt/sources.list.d/nodesource.list}
nodesource_key_ok() {   # nodesource_key_ok DATEI – genau ein Hauptschlüssel, und sein Fingerabdruck ist NODESOURCE_FPR (Datei wird nur gelesen)
    local g fprs n
    g=$(mktemp -d) || return 1
    fprs=$(GNUPGHOME=$g gpg --batch --no-tty --show-keys --with-colons "$1" 2>/dev/null \
        | awk -F: '/^pub:/ {w=1; next} /^sub:/ {w=0} /^fpr:/ && w {print toupper($10); w=0}') || true
    rm -rf "$g"
    n=$(printf '%s' "$fprs" | grep -c . || true)
    [ "$n" = 1 ] && [ "$fprs" = "$NODESOURCE_FPR" ]
}
install_node() {
    local v tmp; v=$(node -v 2>/dev/null | sed 's/^v//; s/\..*//' || true)
    if [ -n "$v" ] && [ "$v" -ge 22 ]; then ok "Node.js $(node -v) vorhanden"; return; fi
    step "Node.js 22 (NodeSource)"
    # erst laden und prüfen (Fingerabdruck), dann einbauen – bei Abweichung wird nichts geschrieben
    tmp=$(mktemp -d)
    if ! curl -fsSL -m 60 "$NODESOURCE_KEY_URL" -o "$tmp/key.asc"; then rm -rf "$tmp"; die "NodeSource-Schlüssel ließ sich nicht laden ($NODESOURCE_KEY_URL)."; fi
    if ! nodesource_key_ok "$tmp/key.asc"; then
        rm -rf "$tmp"; die "NodeSource-Schlüssel hat nicht den erwarteten Fingerabdruck $NODESOURCE_FPR – nichts eingebaut. Schlüsselwechsel? Siehe github.com/nodesource/distributions."
    fi
    gpg --batch --dearmor --yes -o "$tmp/nodesource.gpg" < "$tmp/key.asc" || { rm -rf "$tmp"; die "NodeSource-Schlüssel ließ sich nicht umwandeln."; }
    install -d -m 0755 "$(dirname "$NODESOURCE_KEYRING")"
    install -m 0644 "$tmp/nodesource.gpg" "$NODESOURCE_KEYRING"; rm -rf "$tmp"
    echo "deb [signed-by=$NODESOURCE_KEYRING] https://deb.nodesource.com/node_22.x nodistro main" > "$NODESOURCE_LIST"
    apt-get update -qq && apt-get install -y -qq nodejs >/dev/null
    ok "Node.js $(node -v)"
}

# 9.0: eigener Ed25519-Schlüssel der Webseite für Nexus-Lizenzen (Admin → 🔑 Lizenzen & Tags) – einmal erzeugen, danach nie überschreiben.
# Nur root und der Webseiten-Dienst dürfen ihn lesen; nie im Git, nie in der Datenbank (gesichert nur mit /etc/ghostnode im Server-Backup).
LIC_KEY=$CONF_DIR/nexus-lic.key
setup_lic_key() {
    local pub
    command -v php >/dev/null || { warn "Kein PHP – Lizenz-Schlüssel der Webseite später mit „$0 update“."; return 0; }
    if [ ! -s "$LIC_KEY" ]; then
        ( umask 077; php -r 'if (!function_exists("sodium_crypto_sign_seed_keypair")) exit(1); echo base64_encode(random_bytes(32)), "\n";' > "$LIC_KEY.tmp" ) \
            && [ -s "$LIC_KEY.tmp" ] && mv "$LIC_KEY.tmp" "$LIC_KEY" || { rm -f "$LIC_KEY.tmp"; warn "Lizenz-Schlüssel der Webseite konnte nicht erzeugt werden (PHP-Erweiterung sodium?)."; return 0; }
        ok "Lizenz-Schlüssel der Webseite erzeugt ($LIC_KEY)"
    fi
    chown root:"$APP_USER" "$LIC_KEY"; chmod 640 "$LIC_KEY"
    pub=$(php -r '$s = base64_decode(trim((string)file_get_contents($argv[1])), true); if (!is_string($s) || strlen($s) !== 32) exit(1); echo base64_encode(hex2bin("302a300506032b6570032100") . sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($s)));' "$LIC_KEY" 2>/dev/null) \
        || { warn "Lizenz-Schlüssel $LIC_KEY ist beschädigt – Datei prüfen (nicht einfach löschen: ausgestellte Schlüssel hängen daran)."; return 0; }
    ok "Lizenz-Schlüssel der Webseite bereit – öffentlicher Teil: $pub (in der App der Besitzerin unter 👑 Admin → 🔑 „Server-Schlüssel bestätigen“)"
}
