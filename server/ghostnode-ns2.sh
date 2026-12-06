#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode Labs – Zweitserver für den eigenen Nameserver ns2 vorbereiten (z. B. kleiner Hetzner-Cloud-Server).
#
# Läuft auf dem NEUEN, leeren Server (Debian 12+/Ubuntu 22.04+) als root. Den fertigen Aufruf gibt der Hauptserver aus:
#   ghostnode dns sekundaer vorbereiten <IPv4-des-Zweitservers> [--ip6=<IPv6>]
# Von Hand:
#   bash ghostnode-ns2.sh --primaer=<IPv4 des Hauptservers> --schluessel='ssh-ed25519 AAAA… root@hauptserver' [--waechter=<Domain>]
#
# Was es tut (alles idempotent – mehrfach ausführen schadet nicht):
#   1. System aktualisieren, automatische Sicherheits-Updates an
#   2. SSH-Schlüssel des Hauptservers eintragen – nur von dessen IP aus nutzbar (from="…")
#   3. SSH härten (nur Schlüssel, keine Passwörter) – nur, wenn schon ein eigener Schlüssel eingetragen ist (sonst Hinweis, kein Aussperren)
#   4. Firewall (ufw): nur SSH und DNS (53 UDP/TCP) offen
#   5. Den Befehl „ghostnode“ einrichten (Git-Checkout unter /opt/ghostnode-setup) – Knot DNS und die Kopplung macht danach der Hauptserver
# Danach auf dem Hauptserver: ghostnode dns sekundaer verbinden root@<IPv4-des-Zweitservers>
# Optional --waechter=<Domain>: am Ende steht zusätzlich der Befehl für den externen Wächter (prüft den Hauptserver von hier aus und meldet
#   Ausfälle über Discord/ntfy): ghostnode waechter einrichten --ziel=<Domain> --ip=<Hauptserver>. Er wird NICHT automatisch ausgeführt,
#   weil die Meldewege (Webhook, ntfy) nur unsichtbar im Terminal eingegeben werden.
# Eigenes Script für GhostNode; keine fremden Vorlagen.
set -Eeuo pipefail
umask 022

REPO=${GN_REPO:-https://github.com/ghostnode-labs/ghostenode.git}
DIR=${GN_DIR:-/opt/ghostnode-setup}
export DEBIAN_FRONTEND=noninteractive
R=${GN_TEST_ROOT:-}   # nur für Tests: alle Systempfade unter einem Testordner

ok()   { printf '  \033[32m✔\033[0m %s\n' "$*"; }
warn() { printf '  \033[33m⚠\033[0m %s\n' "$*" >&2; }
die()  { printf '  \033[31m✖\033[0m %s\n' "$*" >&2; exit 1; }
step() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
trap 'die "Abbruch in Zeile $LINENO – nichts Weiteres geändert. Ausgabe oben prüfen und erneut starten."' ERR

ip4_ok() { [[ "${1:-}" =~ ^((25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])$ ]]; }
key_ok() { [[ "${1:-}" =~ ^(ssh-ed25519|ecdsa-sha2-nistp(256|384|521)|ssh-rsa)\ [A-Za-z0-9+/]{40,}={0,3}(\ [A-Za-z0-9@._:-]{1,80})?$ ]]; }

PRIMARY="" KEY="" FW=1 HARDEN=1 UPGRADE=1 WAECHTER=""
for a in "$@"; do
    case "$a" in
        --primaer=*|--primary=*) PRIMARY=${a#*=} ;;
        --schluessel=*|--key=*) KEY=${a#*=} ;;
        --ohne-firewall) FW=0 ;;
        --ohne-ssh-haertung) HARDEN=0 ;;
        --ohne-upgrade) UPGRADE=0 ;;
        --waechter=*) WAECHTER=${a#*=}; WAECHTER=${WAECHTER,,} ;;
        -h|--hilfe|--help) sed -n '2,23p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) die "Unbekannte Option: $a (--hilfe zeigt alle)" ;;
    esac
done

[ "$(id -u)" = 0 ] || die "Bitte als root ausführen."
. $R/etc/os-release 2>/dev/null || die "$R/etc/os-release fehlt – unbekanntes System."
[[ " ${ID:-} ${ID_LIKE:-} " == *" debian "* || "${ID:-}" == ubuntu ]] || die "Nur Debian/Ubuntu werden unterstützt (gefunden: ${PRETTY_NAME:-?})."
ip4_ok "$PRIMARY" || die "Aufruf: bash ghostnode-ns2.sh --primaer=<IPv4 des Hauptservers> --schluessel='ssh-ed25519 …'  (den fertigen Aufruf zeigt auf dem Hauptserver: ghostnode dns sekundaer vorbereiten <IP>)"
if [ -n "$WAECHTER" ] && ! [[ "$WAECHTER" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then die "--waechter braucht eine Domain (z. B. --waechter=example.org)."; fi
key_ok "$KEY" || die "--schluessel fehlt oder ist kein öffentlicher SSH-Schlüssel (erwartet: ssh-ed25519 AAAA… [Kommentar])."

MY4=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<NF;i++) if($i=="src"){print $(i+1); exit}}' || true)
MY6=$(ip -6 addr show scope global 2>/dev/null | awk '/inet6/ && !/temporary|deprecated|mngtmpaddr/ {sub(/\/.*/, "", $2); print $2; exit}' || true)
[ "$MY4" != "$PRIMARY" ] || die "Das ist der Hauptserver selbst ($PRIMARY) – das Script gehört auf den ZWEITEN Server."

printf '\033[1mGhostNode – Zweitserver für ns2 vorbereiten\033[0m  (%s, %s%s)\n' "${PRETTY_NAME:-Linux}" "${MY4:-IPv4 ?}" "${MY6:+, $MY6}"

# ---- 1. System ----
step "System aktualisieren"
apt-get update -qq
[ "$UPGRADE" = 0 ] || apt-get -y -qq -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold full-upgrade >/dev/null
apt-get -y -qq install git ca-certificates curl ufw unattended-upgrades openssh-server iproute2 >/dev/null
install -d -m 755 "$R/etc/apt/apt.conf.d"; cat > "$R/etc/apt/apt.conf.d/20auto-upgrades" <<'EOF'
// erzeugt von ghostnode-ns2.sh – Sicherheits-Updates täglich automatisch
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF
ok "Pakete aktuell, automatische Sicherheits-Updates an"
[ -f "$R/var/run/reboot-required" ] && warn "Ein Neustart ist empfohlen (neuer Kernel) – nach dem Einrichten: reboot"

# ---- 2. Schlüssel des Hauptservers ----
step "SSH-Schlüssel des Hauptservers ($PRIMARY)"
install -d -m 700 "$R/root/.ssh"
AK=$R/root/.ssh/authorized_keys; touch "$AK"; chmod 600 "$AK"
body=$(printf '%s' "$KEY" | awk '{print $2}')
if grep -qF "$body" "$AK"; then
    tmp=$(mktemp "$R/root/.ssh/.ak.XXXXXX"); grep -vF "$body" "$AK" > "$tmp" || true; cat "$tmp" > "$AK"; rm -f "$tmp"   # alte Zeile ersetzen (z. B. neue IP)
fi
printf 'from="%s",no-agent-forwarding,no-port-forwarding,no-X11-forwarding %s\n' "$PRIMARY" "$KEY" >> "$AK"
ok "eingetragen – nutzbar nur von $PRIMARY aus (keine Weiterleitungen)"

# ---- 3. SSH härten ----
step "SSH absichern"
own=$(grep -vF "$body" "$AK" | grep -cE '^[^#]*(ssh-ed25519|ecdsa-sha2|ssh-rsa) ' || true)
if [ "$HARDEN" = 0 ]; then
    warn "übersprungen (--ohne-ssh-haertung)"
elif [ "${own:-0}" -lt 1 ]; then
    warn "Kein eigener SSH-Schlüssel für root eingetragen – Passwort-Anmeldung bleibt AN, damit du dich nicht aussperrst. Eigenen Schlüssel eintragen und das Script erneut starten."
else
    install -d -m 755 "$R/etc/ssh/sshd_config.d"
    grep -qE '^\s*Include\s+/etc/ssh/sshd_config\.d/' "$R/etc/ssh/sshd_config" || warn "sshd_config bindet sshd_config.d nicht ein – Härtung wirkt dort nicht."
    cat > "$R/etc/ssh/sshd_config.d/10-ghostnode.conf" <<'EOF'
# erzeugt von ghostnode-ns2.sh – Anmeldung nur mit Schlüssel
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
EOF
    if sshd -t 2>/dev/null; then
        systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || true
        ok "Anmeldung nur noch mit SSH-Schlüssel ($own eigene(r) Schlüssel vorhanden)"
    else
        rm -f "$R/etc/ssh/sshd_config.d/10-ghostnode.conf"; warn "sshd-Prüfung fehlgeschlagen – Härtung zurückgenommen, SSH unverändert."
    fi
fi

# ---- 4. Firewall ----
step "Firewall"
if [ "$FW" = 0 ]; then
    warn "übersprungen (--ohne-firewall) – Port 53 UDP/TCP muss offen sein"
else
    SSHP=$(sshd -T 2>/dev/null | awk '$1=="port"{print $2; exit}'); SSHP=${SSHP:-22}
    ufw allow "$SSHP/tcp" comment 'SSH' >/dev/null      # zuerst SSH erlauben – nie aussperren
    ufw allow 53 comment 'DNS (Knot)' >/dev/null
    ufw default deny incoming >/dev/null; ufw default allow outgoing >/dev/null
    ufw --force enable >/dev/null
    ok "ufw aktiv: nur SSH ($SSHP/tcp) und DNS (53 UDP/TCP) offen"
    echo "    Nutzt du zusätzlich die Cloud-Firewall des Anbieters: dort ebenfalls $SSHP/tcp und 53 UDP+TCP erlauben."
fi

# ---- 5. Befehl „ghostnode“ ----
step "Befehl „ghostnode“ einrichten"
if [ -d "$DIR/.git" ]; then git -C "$DIR" pull -q --ff-only || warn "git pull in $DIR fehlgeschlagen – vorhandener Stand bleibt"
else git clone -q --depth 1 "$REPO" "$DIR"; fi
bash "$DIR/server/ghostnode-root.sh" cli >/dev/null
command -v ghostnode >/dev/null || die "Befehl „ghostnode“ wurde nicht angelegt."
ok "ghostnode → $DIR/server/ghostnode-root.sh (Stand $(git -C "$DIR" log -1 --format=%h 2>/dev/null || echo ?))"

trap - ERR
printf '\n\033[1m✔ Zweitserver vorbereitet.\033[0m Jetzt auf dem HAUPTSERVER (%s):\n' "$PRIMARY"
printf '    ghostnode dns sekundaer verbinden root@%s%s\n' "${MY4:-<IPv4-dieses-Servers>}" "${MY6:+ --ip6=$MY6}"
echo "  Das installiert hier Knot DNS, überträgt den Schlüssel und holt alle Zonen. Danach beim Registrar Glue für ns2 → ${MY4:-diese IP} setzen."
if [ -n "$WAECHTER" ]; then
    printf '\n\033[1m🛰 Externer Wächter\033[0m – HIER auf diesem Server ausführen (fragt Discord-Webhook/ntfy unsichtbar ab):\n'
    printf '    ghostnode waechter einrichten --ziel=%s --ip=%s\n' "$WAECHTER" "$PRIMARY"
    echo "  Danach: ghostnode waechter test (Testmeldung) · ghostnode waechter status"
fi
