#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2317,SC2016   # Variablen/Attrappen werden von eval-geladenen Funktionen gelesen bzw. aufgerufen
# Tests für 🖥 GhostDesktop (Block „gn-desktop“, Modul 76) – nur Attrappen in einem Wegwerf-Ordner: kein echtes apt/systemctl/ufw/useradd/xrdp, nichts unter /etc.
#  1. Syntax, shellcheck, Block gefunden, Einbindung (Modul, Hilfe, Vervollständigung, install/update, check)
#  2. install verweigert ohne GhostVPN (nichts geändert); mit VPN: Drop-in + Maske VOR apt, Pakete (--no-install-recommends), xrdp.ini
#     port=tcp://WireGuard-Adresse (kein address=, kein vnc-any), TLS, sesman.ini (AllowRootLogin=false, nur Gruppe gn-desktop, Zeitgrenzen),
#     Drop-in (wg-quick@gn0, IPAddressDeny/Allow), fail2ban, SSH-Sperre (DenyUsers), Benutzer gesperrt, kein sudo ohne --sudo, Zustand 0640,
#     ~/.xsession als gn-desktop geschrieben (Symlink-Angriff), Neustart nur bei Änderung
#  3. Firewall: 3389 nur aus dem GhostVPN-Netz, nie ohne Quelle; Lauschprüfung (nur WireGuard-Adresse)
#  4. Kennwort: nur Terminal bzw. --stdin, nie in argv/Ausgabe/Protokoll, zu kurz/verschieden → nichts geändert
#  5. Lockdown: aktiv → xrdp aus + Regel weg (über ld_json_write); nach „aus“ nur zurück, wenn der Desktop an war
#  6. aus / an / entfernen (nur selbst installierte Pakete, Probelauf ohne Mitnahme, sudo entzogen, Home bleibt, --mit-home), update installiert nichts neu
# Aufruf: bash tools/tests/desktop_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/76-desktop.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 76)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 76"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 76 $(head -c 300 "$T/sc")"; fi

OUT=$T/out.log; : > "$OUT"; ARGV=$T/argv.log; : > "$ARGV"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; return 1; }
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"; APP_USER=ghostnode; ARGS=(); HAS_SYSTEMD=1; YES=0; FAILS=0
VPN_NET4_P=10.77.0; VPN_IF=gn0
DSK_XRDP_INI=$T/etc/xrdp/xrdp.ini; DSK_SESMAN_INI=$T/etc/xrdp/sesman.ini; DSK_UNIT_DIR=$T/systemd; DSK_HOME_BASE=$T/home
DSK_F2B_JAIL=$T/f2b/jail.d/zz-ghostnode-desktop.conf; DSK_F2B_FILTER=$T/f2b/filter.d/ghostnode-xrdp.conf; DSK_LD_JSON=$T/var/lockdown.json
DSK_SSHD=$T/ssh/sshd_config.d/02-ghostnode-desktop.conf
DSK_MEMINFO=$T/meminfo; echo "MemTotal:        4000000 kB" > "$DSK_MEMINFO"
mkdir -p "$T/etc/xrdp" "$DSK_UNIT_DIR" "$T/f2b/jail.d" "$T/f2b/filter.d" "$T/var" "$T/home"
eval "$(root_block desktop)"
declare -F cmd_desktop dsk_install dsk_auto dsk_aus dsk_an dsk_entfernen dsk_passwort dsk_status dsk_check dsk_lockdown_sync >/dev/null; t $(( $? == 0 )) "gn-desktop-Block gefunden"
[ "$DSK_CONF" = "$CONF_DIR/desktop.conf" ]; t $(( $? == 0 )) "Zustand in /etc/ghostnode/desktop.conf"
# Lockdown-Block für die Einbindung (ld_json_write ruft dsk_lockdown_sync)
LD_JSON=$T/var/lockdown.json
eval "$(root_block lockdown)"
declare -F ld_json_write >/dev/null; t $(( $? == 0 )) "gn-lockdown-Block gefunden"
LD_NOW=1766000000; ld_now() { echo "$LD_NOW"; }

# ---- Attrappen
write_inis() {
    cat > "$DSK_XRDP_INI" <<'INI'
[Globals]
; xrdp.ini file version number
ini_version=1
#port=3389
port=3389
#address=0.0.0.0
use_vsock=false
security_layer=negotiate
crypt_level=none
certificate=
key_file=
ssl_protocols=TLSv1.2, TLSv1.3, TLSv1.1

[Channels]
rdpdr=true
cliprdr=true

[Xorg]
name=Xorg
lib=libxup.so
port=-1

; Generic VNC Proxy
[vnc-any]
name=vnc-any
lib=libvnc.so
ip=ask
port=ask5900

[neutrinordp-any]
name=neutrinordp-any
ip=ask
port=ask3389
INI
    cat > "$DSK_SESMAN_INI" <<'INI'
[Globals]
ListenAddress=0.0.0.0
ListenPort=3350

[Security]
AllowRootLogin=true
MaxLoginRetry=4
TerminalServerUsers=tsusers

[Sessions]
X11DisplayOffset=10
KillDisconnected=false
IdleTimeLimit=0
DisconnectedTimeLimit=0
INI
}
VPN_ON=1; vpn_installed() { [ "$VPN_ON" = 1 ]; }
PKGS=" "; USERS=""; GROUPS_SUDO=0
# Zustand der Attrappen in Dateien (dsk_lockdown_sync und chpasswd laufen in Unterprozessen)
PWF=$T/pwstate; SYSF=$T/sysactive; echo NP > "$PWF"; echo no > "$SYSF"
PWSTATE_GET() { cat "$PWF"; }
EXTRA_PURG=""   # Probelauf: apt würde zusätzlich entfernen
apt-get() { echo "apt-get $*" >> "$ARGV"
    local x
    case "$1" in
        -s) shift 2; for x in "$@" $EXTRA_PURG; do echo "Purg $x [1.0]"; done ;;
        install) [[ "$PKGS" == *" xrdp "* ]] || write_inis; for x in "$@"; do case "$x" in -*) ;; *) [[ "$PKGS" == *" $x "* ]] || PKGS="$PKGS$x " ;; esac; done ;;
        purge) for x in "$@"; do PKGS=${PKGS/ $x / }; done ;;
    esac; }
dpkg() { echo "dpkg $*" >> "$ARGV"; [[ "$PKGS" == *" xrdp "* ]]; }
dpkg-query() { [[ "$PKGS" == *" ${*: -1} "* ]] && printf 'install ok installed'; return 0; }
runuser() { echo "runuser $*" >> "$ARGV"; [ "$1" = -u ] && [ "$2" = gn-desktop ] && [ "$3" = -- ] || return 9; shift 3; "$@"; }
SSHD_T_RC=0
sshd() { echo "sshd $*" >> "$ARGV"; case "$1" in -t) return "$SSHD_T_RC" ;; -T) [ -f "$DSK_SSHD" ] && grep -q '^DenyUsers gn-desktop$' "$DSK_SSHD" && echo "denyusers gn-desktop" ;; esac; return 0; }
systemctl() { echo "systemctl $*" >> "$ARGV"
    case "$1" in start|restart) [[ " $* " == *" xrdp "* ]] && echo yes > "$SYSF" ;; stop) [[ " $* " == *" xrdp "* ]] && echo no > "$SYSF" ;; esac; return 0; }
svc() { echo "svc $*" >> "$ARGV"; return 0; }
is_active() { [ "$1" = xrdp ] && [ "$(cat "$SYSF")" = yes ]; }
id() { echo "id $*" >> "$ARGV"; [ -n "$USERS" ]; }
useradd() { echo "useradd $*" >> "$ARGV"; USERS=gn-desktop; mkdir -p "$DSK_HOME_BASE/gn-desktop"; echo NP > "$PWF"; }
userdel() { echo "userdel $*" >> "$ARGV"; USERS=""; rm -rf "$DSK_HOME_BASE/gn-desktop"; }
usermod() { echo "usermod $*" >> "$ARGV"; GROUPS_SUDO=1; }
gpasswd() { echo "gpasswd $*" >> "$ARGV"; GROUPS_SUDO=0; }
passwd() { echo "passwd $*" >> "$ARGV"; case "$1" in -S) echo "gn-desktop $(cat "$PWF") 2026-12-20 0 99999 7 -1" ;; -l) [ "$(cat "$PWF")" = P ] || echo L > "$PWF" ;; esac; }
CHPASS_IN=$T/chpasswd.in; : > "$CHPASS_IN"
chpasswd() { echo "chpasswd $*" >> "$ARGV"; cat >> "$CHPASS_IN"; echo P > "$PWF"; }
chown() { :; }
UFW_DB=$T/ufw.db; : > "$UFW_DB"
ufw() { echo "ufw $*" >> "$ARGV"
    case "$1" in
        show) sed 's/^/ufw /' "$UFW_DB" ;;
        allow) shift; local c=''; [ "${*: -2:1}" = comment ] && c=" comment '${*: -1}'"; echo "allow ${*:1:$(( $# - 2 ))}$c" >> "$UFW_DB" ;;
        delete) shift; grep -vF -- "$* comment" "$UFW_DB" > "$UFW_DB.n"; mv "$UFW_DB.n" "$UFW_DB" ;;
    esac; }
SS_OUT="LISTEN 0 128 10.77.0.1:3389 0.0.0.0:*"
ss() { echo "ss $*" >> "$ARGV"; printf '%s\n' "$SS_OUT" | sed 's/^LISTEN [0-9]* [0-9]* //;s/^/LISTEN 0 128 /'; }
install() { command install "$@" 2>/dev/null || { local a=() x skip=0; for x in "$@"; do if [ $skip = 1 ]; then skip=0; continue; fi; case "$x" in -o|-g) skip=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }; }
mkdir -p "$T/etc/xrdp"

# ---- 2. install: ohne GhostVPN verweigert
write_inis; cp "$DSK_XRDP_INI" "$T/xrdp.orig"; cp "$DSK_SESMAN_INI" "$T/sesman.orig"
VPN_ON=0; ARGS=(install xfce); ( ARGS=(install xfce); cmd_desktop ) > /dev/null 2>&1; rc=$?
[ "$rc" != 0 ]; t $(( $? == 0 )) "install ohne GhostVPN: verweigert (Rückgabe ≠ 0)"
grep -q "DIE.*ghostnode vpn install" "$OUT"; t $(( $? == 0 )) "install ohne GhostVPN: Hinweis auf „ghostnode vpn install“"
[ ! -e "$DSK_CONF" ] && ! grep -q '^apt-get' "$ARGV" && [ -z "$USERS" ]; t $(( $? == 0 )) "install ohne GhostVPN: kein Paket, kein Benutzer, kein Zustand"
cmp -s "$DSK_XRDP_INI" "$T/xrdp.orig"; t $(( $? == 0 )) "install ohne GhostVPN: xrdp.ini unverändert"

# ---- install xfce (Vorgabe, ohne --sudo)
VPN_ON=1; : > "$ARGV"; : > "$OUT"
ARGS=(install); cmd_desktop > "$T/inst.out" 2>&1; rc=$?
[ "$rc" = 0 ]; t $(( $? == 0 )) "install (Vorgabe xfce): Rückgabe 0 – $(head -c 300 "$T/inst.out")"
grep -q '^apt-get install -y -qq --no-install-recommends xfce4 ' "$ARGV"; t $(( $? == 0 )) "XFCE: Pakete ohne „Empfohlene“ (--no-install-recommends)"
grep -q 'xrdp xorgxrdp' "$ARGV"; t $(( $? == 0 )) "xrdp + xorgxrdp installiert"
! grep -q 'kde-plasma-desktop' "$ARGV"; t $(( $? == 0 )) "XFCE-Install zieht kein KDE"
grep -q 'set-default multi-user.target' "$ARGV"; t $(( $? == 0 )) "kein Anmeldemanager beim Start (multi-user.target)"
grep -qx 'port=tcp://10.77.0.1:3389' "$DSK_XRDP_INI"; t $(( $? == 0 )) "xrdp.ini: port=tcp://10.77.0.1:3389 (xrdp kennt kein address=)"
! grep -q '^address=' "$DSK_XRDP_INI" && ! grep -qx 'port=3389' "$DSK_XRDP_INI"; t $(( $? == 0 )) "xrdp.ini: kein address=, keine reine Portnummer (hieße 0.0.0.0)"
dsk_port_conf_ok; t $(( $? == 0 )) "Prüfung: port-Zeile in [Globals] nennt nur die WireGuard-Adresse"
grep -qx 'use_vsock=false' "$DSK_XRDP_INI"; t $(( $? == 0 )) "xrdp.ini: use_vsock=false"
! grep -q '^\[vnc-any\]' "$DSK_XRDP_INI" && ! grep -q '^\[neutrinordp-any\]' "$DSK_XRDP_INI" && ! grep -q 'ask5900' "$DSK_XRDP_INI" && grep -q '^\[Xorg\]' "$DSK_XRDP_INI" && grep -qx 'port=-1' "$DSK_XRDP_INI"; t $(( $? == 0 )) "xrdp.ini: Proxy-Sitzungen (vnc-any, neutrinordp-any) entfernt, Xorg bleibt"
mi=$(grep -n '^systemctl mask xrdp xrdp-sesman' "$ARGV" | head -n 1 | cut -d: -f1); ai=$(grep -n '^apt-get install' "$ARGV" | head -n 1 | cut -d: -f1)
[ -n "$mi" ] && [ -n "$ai" ] && [ "$mi" -lt "$ai" ]; t $(( $? == 0 )) "xrdp VOR apt maskiert (Paket startet sonst mit 0.0.0.0:3389)"
grep -q '^systemctl unmask xrdp xrdp-sesman' "$ARGV"; t $(( $? == 0 )) "nach den Einstellungen: Maske aufgehoben"
grep -qx 'IPAddressDeny=any' "$DSK_UNIT_DIR/xrdp.service.d/ghostnode-desktop.conf" && grep -qx 'IPAddressAllow=localhost 10.77.0.0/24' "$DSK_UNIT_DIR/xrdp.service.d/ghostnode-desktop.conf"; t $(( $? == 0 )) "Drop-in: IPAddressDeny=any, nur localhost + GhostVPN-Netz"
grep -q '^security_layer=tls$' "$DSK_XRDP_INI" && grep -q '^crypt_level=high$' "$DSK_XRDP_INI"; t $(( $? == 0 )) "xrdp.ini: security_layer=tls, crypt_level=high"
grep -q '^ssl_protocols=TLSv1.2, TLSv1.3$' "$DSK_XRDP_INI" && ! grep -q 'TLSv1.1' "$DSK_XRDP_INI"; t $(( $? == 0 )) "xrdp.ini: nur TLS 1.2/1.3"
[ "$(grep -c '^port=tcp://' "$DSK_XRDP_INI")" = 1 ] && grep -q '^rdpdr=false$' "$DSK_XRDP_INI" && grep -q '^cliprdr=true$' "$DSK_XRDP_INI"; t $(( $? == 0 )) "xrdp.ini: Port einmal, Laufwerksumleitung aus, Zwischenablage bleibt"
grep -q '^AllowRootLogin=false$' "$DSK_SESMAN_INI" && ! grep -q '^AllowRootLogin=true' "$DSK_SESMAN_INI"; t $(( $? == 0 )) "sesman.ini: AllowRootLogin=false"
grep -q '^TerminalServerUsers=gn-desktop$' "$DSK_SESMAN_INI" && grep -q '^AlwaysGroupCheck=true$' "$DSK_SESMAN_INI"; t $(( $? == 0 )) "sesman.ini: nur Gruppe gn-desktop"
grep -q '^ListenAddress=127.0.0.1$' "$DSK_SESMAN_INI"; t $(( $? == 0 )) "sesman.ini: lauscht nur lokal (127.0.0.1)"
grep -q '^KillDisconnected=true$' "$DSK_SESMAN_INI" && grep -q '^DisconnectedTimeLimit=7200$' "$DSK_SESMAN_INI" && grep -q '^IdleTimeLimit=1800$' "$DSK_SESMAN_INI"; t $(( $? == 0 )) "sesman.ini: Leerlauf 30 min, getrennte Sitzung 2 h"
[ -f "$DSK_XRDP_INI.gn-orig" ] && cmp -s "$DSK_XRDP_INI.gn-orig" "$T/xrdp.orig"; t $(( $? == 0 )) "Urstand xrdp.ini als .gn-orig gesichert"
cp "$DSK_XRDP_INI" "$T/xrdp.1"; cp "$DSK_SESMAN_INI" "$T/sesman.1"
cp "$ARGV" "$ARGV.inst"; : > "$ARGV"; ARGS=(install); cmd_desktop > /dev/null 2>&1; cmp -s "$DSK_XRDP_INI" "$T/xrdp.1" && cmp -s "$DSK_SESMAN_INI" "$T/sesman.1"; t $(( $? == 0 )) "zweiter Lauf: Einstellungsdateien identisch (idempotent)"
! grep -q '^systemctl restart' "$ARGV"; t $(( $? == 0 )) "zweiter Lauf ohne Änderung: kein Neustart (laufende Sitzungen bleiben)"
: > "$ARGV"; dsk_auto > /dev/null 2>&1; ! grep -q '^systemctl restart' "$ARGV" && is_active xrdp; t $(( $? == 0 )) "update ohne Änderung: kein Neustart"
sed -i 's/^crypt_level=high$/crypt_level=low/' "$DSK_XRDP_INI"; : > "$ARGV"; dsk_auto > /dev/null 2>&1
grep -q '^systemctl restart xrdp-sesman xrdp' "$ARGV" && grep -qx 'crypt_level=high' "$DSK_XRDP_INI"; t $(( $? == 0 )) "update nach Hand-/Paketänderung: Einstellung zurück + Neustart"
sed -i 's|^port=tcp://10.77.0.1:3389$|port=3389|' "$DSK_XRDP_INI"; dsk_port_conf_ok; [ $? != 0 ]; t $(( $? == 0 )) "Prüfung: port=3389 (Paket-Vorgabe) → Fehler"
: > "$OUT"; dsk_check; grep -q '^FAIL GhostDesktop: xrdp.ini' "$OUT"; t $(( $? == 0 )) "check: Paket-Vorgabe in xrdp.ini → Fehler"
dsk_auto > /dev/null 2>&1; dsk_port_conf_ok; t $(( $? == 0 )) "update stellt port=tcp://10.77.0.1:3389 wieder her"
printf '[Globals]\nport=3389\naddress=10.77.0.1\n' > "$T/old.ini"; DSK_CHANGED=0; dsk_ini_set "$T/old.ini" Globals port tcp://10.77.0.1:3389; dsk_ini_del "$T/old.ini" Globals address
[ "$(cat "$T/old.ini")" = $'[Globals]\nport=tcp://10.77.0.1:3389' ] && [ "$DSK_CHANGED" = 1 ]; t $(( $? == 0 )) "alte Fassung (address=): Zeile entfernt, Port korrigiert"
[ "$(sed -n "s/^DESKTOP='\(.*\)'/\1/p" "$DSK_CONF")" = xfce ] && grep -q "^AN='1'" "$DSK_CONF" && grep -q "^SUDO='0'" "$DSK_CONF" && [ "$(stat -c %a "$DSK_CONF")" = 640 ]; t $(( $? == 0 )) "Zustand: xfce, an, sudo 0, Rechte 0640"
grep -q '^useradd -m -s /bin/bash -U gn-desktop' "$ARGV.inst"; t $(( $? == 0 )) "Benutzer gn-desktop angelegt"
! grep -q '^usermod -aG sudo' "$ARGV.inst" && [ "$GROUPS_SUDO" = 0 ]; t $(( $? == 0 )) "ohne --sudo: kein sudo"
[ "$(PWSTATE_GET)" = L ] && grep -q '^passwd -l gn-desktop' "$ARGV.inst"; t $(( $? == 0 )) "ohne Kennwort: Konto gesperrt (passwd -l)"
grep -qx 'exec startxfce4' "$DSK_HOME_BASE/gn-desktop/.xsession"; t $(( $? == 0 )) "~/.xsession startet XFCE"
grep -q 'After=wg-quick@gn0.service' "$DSK_UNIT_DIR/xrdp.service.d/ghostnode-desktop.conf" && grep -q 'Requires=wg-quick@gn0.service' "$DSK_UNIT_DIR/xrdp.service.d/ghostnode-desktop.conf"; t $(( $? == 0 )) "xrdp.service: Drop-in verlangt GhostVPN (wg-quick@gn0)"
grep -q '^enabled = true' "$DSK_F2B_JAIL" && grep -q 'port = 3389' "$DSK_F2B_JAIL" && grep -q 'AUTHFAIL' "$DSK_F2B_FILTER"; t $(( $? == 0 )) "fail2ban: Jail ghostnode-xrdp + Filter"
grep -qx 'DenyUsers gn-desktop' "$DSK_SSHD" && [ "$(stat -c %a "$DSK_SSHD")" = 644 ]; t $(( $? == 0 )) "SSH für gn-desktop gesperrt (sshd-Drop-in DenyUsers)"
grep -q '^runuser -u gn-desktop -- sh -c' "$ARGV.inst"; t $(( $? == 0 )) "~/.xsession schreibt gn-desktop selbst (runuser), nicht root"
is_active xrdp; t $(( $? == 0 )) "xrdp läuft"
! grep -qi 'passw.*=' "$CONF_DIR/desktop.conf"; t $(( $? == 0 )) "Zustandsdatei ohne Kennwort"

# ---- 3. Firewall
[ "$(grep -c 'port 3389' "$UFW_DB")" = 1 ]; t $(( $? == 0 )) "ufw: genau eine 3389-Regel"
grep -qF "allow in on gn0 from 10.77.0.0/24 to 10.77.0.1 port 3389 proto tcp comment 'gn-desktop RDP'" "$UFW_DB"; t $(( $? == 0 )) "ufw: 3389/tcp nur auf gn0 aus dem GhostVPN-Netz an 10.77.0.1"
! grep -E 'allow 3389|allow 3389/tcp|from any|from 0\.0\.0\.0' "$UFW_DB" | grep -q .; t $(( $? == 0 )) "ufw: keine öffentliche 3389-Regel"
dsk_listen_ok; t $(( $? == 0 )) "Lauschprüfung: nur 10.77.0.1:3389 → ok"
SS_OUT=$'LISTEN 0 128 10.77.0.1:3389 0.0.0.0:*\nLISTEN 0 128 0.0.0.0:3389 0.0.0.0:*'; dsk_listen_ok; [ $? != 0 ]; t $(( $? == 0 )) "Lauschprüfung: 0.0.0.0:3389 → Fehler"
SS_OUT="LISTEN 0 128 10.77.0.1:3389 0.0.0.0:*"
: > "$OUT"; FAILS=0; dsk_check; grep -q '^OK GhostDesktop: an' "$OUT" && [ "$FAILS" = 0 ]; t $(( $? == 0 )) "check: an (XFCE), nur WireGuard – $(cat "$OUT")"
SS_OUT="LISTEN 0 128 0.0.0.0:3389 0.0.0.0:*"; : > "$OUT"; dsk_check; grep -q '^FAIL GhostDesktop: Port 3389' "$OUT"; t $(( $? == 0 )) "check: Lauschen außerhalb des VPN → Fehler"
SS_OUT="LISTEN 0 128 10.77.0.1:3389 0.0.0.0:*"
ARGS=(status); cmd_desktop > "$T/st.out" 2>&1; grep -q 'GhostDesktop: an (XFCE' "$T/st.out" && grep -q 'gesperrt' "$T/st.out" && grep -q 'nur auf 10.77.0.1' "$T/st.out"; t $(( $? == 0 )) "status: an, XFCE, Konto gesperrt, nur WireGuard-Adresse"

# ---- 4. Kennwort
: > "$ARGV"; : > "$CHPASS_IN"
ARGS=(passwort); cmd_desktop > "$T/pw.out" 2>&1 < /dev/null; [ $? != 0 ] && [ ! -s "$CHPASS_IN" ]; t $(( $? == 0 )) "passwort ohne Terminal und ohne --stdin: verweigert, nichts gesetzt"
ARGS=(passwort --stdin); cmd_desktop > "$T/pw.out" 2>&1 <<< "kurz"; [ $? != 0 ] && [ ! -s "$CHPASS_IN" ]; t $(( $? == 0 )) "passwort zu kurz: nichts gesetzt"
SECRET='Geheim-Kennwort-4711!x'
ARGS=(passwort --stdin); cmd_desktop > "$T/pw.out" 2>&1 <<< "$SECRET"; rc=$?
[ "$rc" = 0 ] && [ "$(cat "$CHPASS_IN")" = "gn-desktop:$SECRET" ]; t $(( $? == 0 )) "passwort --stdin: chpasswd bekommt „benutzer:kennwort“ über die Pipe"
! grep -qF -- "$SECRET" "$ARGV" "$T/pw.out" "$OUT"; t $(( $? == 0 )) "Kennwort nie in argv, Ausgabe oder Protokoll"
grep -q '^chpasswd *$' "$ARGV"; t $(( $? == 0 )) "chpasswd ohne Argumente aufgerufen"
[ "$(PWSTATE_GET)" = P ]; t $(( $? == 0 )) "Konto danach mit Kennwort"
# ohne SSH-Sperre kein Kennwort
rm -f "$DSK_SSHD"; SSHD_T_RC=1; : > "$CHPASS_IN"
ARGS=(passwort --stdin); cmd_desktop > "$T/pw.out" 2>&1 <<< "$SECRET"; [ $? != 0 ] && [ ! -s "$CHPASS_IN" ] && [ ! -e "$DSK_SSHD" ]; t $(( $? == 0 )) "passwort: sshd nimmt DenyUsers nicht an → verweigert, Drop-in zurückgenommen"
SSHD_T_RC=0; ARGS=(passwort --stdin); cmd_desktop > "$T/pw.out" 2>&1 <<< "$SECRET"; [ $? = 0 ] && grep -qx 'DenyUsers gn-desktop' "$DSK_SSHD"; t $(( $? == 0 )) "passwort: SSH-Sperre wird vorher gesetzt"
# Symlink-Angriff: ~/.xsession → fremde Datei; install darf sie nicht überschreiben
echo "geheim" > "$T/opfer"; rm -f "$DSK_HOME_BASE/gn-desktop/.xsession"; ln -s "$T/opfer" "$DSK_HOME_BASE/gn-desktop/.xsession"
ARGS=(install); cmd_desktop > /dev/null 2>&1
[ "$(cat "$T/opfer")" = geheim ] && [ ! -L "$DSK_HOME_BASE/gn-desktop/.xsession" ] && grep -qx 'exec startxfce4' "$DSK_HOME_BASE/gn-desktop/.xsession"; t $(( $? == 0 )) "~/.xsession als Symlink: Ziel bleibt unberührt, Datei neu geschrieben"
# ein erneuter install sperrt ein Konto mit Kennwort nicht wieder
: > "$ARGV"; ARGS=(install); cmd_desktop > /dev/null 2>&1; ! grep -q '^passwd -l' "$ARGV" && [ "$(PWSTATE_GET)" = P ]; t $(( $? == 0 )) "erneuter install: Konto mit Kennwort bleibt offen"

# ---- 5. Lockdown (über ld_json_write des Lockdown-Blocks)
: > "$ARGV"
ld_set AKTIV=1 SEIT=1766000000 BESTAETIGT=0; ld_json_write
grep -Eq '"aktiv":true' "$DSK_LD_JSON"; t $(( $? == 0 )) "lockdown.json: aktiv"
! is_active xrdp; t $(( $? == 0 )) "Lockdown: xrdp gestoppt"
! grep -q 'port 3389' "$UFW_DB"; t $(( $? == 0 )) "Lockdown: ufw-Regel für 3389 weg"
grep -q '^systemctl disable xrdp' "$ARGV" && grep -q '^systemctl mask xrdp xrdp-sesman' "$ARGV"; t $(( $? == 0 )) "Lockdown: xrdp deaktiviert + maskiert (kein Start beim Neustart oder Paket-Update)"
grep -q "^AN='1'" "$DSK_CONF"; t $(( $? == 0 )) "Lockdown: Zustand „an“ bleibt gemerkt"
: > "$ARGV"; ARGS=(an); cmd_desktop >/dev/null 2>&1; [ $? != 0 ] && ! is_active xrdp; t $(( $? == 0 )) "„desktop an“ im Lockdown: verweigert"
ARGS=(install); cmd_desktop >/dev/null 2>&1; ! is_active xrdp && ! grep -q 'port 3389' "$UFW_DB"; t $(( $? == 0 )) "install im Lockdown: xrdp bleibt aus, Port zu"
dsk_auto >/dev/null 2>&1; ! is_active xrdp && ! grep -q 'port 3389' "$UFW_DB"; t $(( $? == 0 )) "update (dsk_auto) im Lockdown: bleibt aus"
ld_set AKTIV=0; ld_json_write
grep -Eq '"aktiv":false' "$DSK_LD_JSON" && is_active xrdp && grep -q 'from 10.77.0.0/24 to 10.77.0.1 port 3389' "$UFW_DB"; t $(( $? == 0 )) "Lockdown aus: Desktop war an → xrdp + Regel zurück"
# Lockdown-Zustand gilt auch, wenn lockdown.json fehlt
ld_set AKTIV=1; rm -f "$DSK_LD_JSON"; dsk_run_apply; ! is_active xrdp; t $(( $? == 0 )) "Lockdown-Zustand ohne lockdown.json: Desktop bleibt aus"
ld_set AKTIV=0; ld_json_write; is_active xrdp; t $(( $? == 0 )) "danach Lockdown aus: wieder an"
# war der Desktop vorher aus, bleibt er nach dem Lockdown aus
ARGS=(aus); cmd_desktop > /dev/null 2>&1
ld_set AKTIV=1; ld_json_write; ld_set AKTIV=0; ld_json_write
! is_active xrdp && ! grep -q 'port 3389' "$UFW_DB"; t $(( $? == 0 )) "Lockdown aus: Desktop war aus → bleibt aus"

# ---- 6. aus / an / entfernen / update
grep -q "^AN='0'" "$DSK_CONF" && [ -n "$USERS" ] && [[ "$PKGS" == *xrdp* ]]; t $(( $? == 0 )) "aus: Zustand 0, Pakete und Benutzer bleiben"
ARGS=(an); cmd_desktop > /dev/null 2>&1; is_active xrdp && grep -q "^AN='1'" "$DSK_CONF"; t $(( $? == 0 )) "an: xrdp läuft wieder"
ARGS=(aus); cmd_desktop > /dev/null 2>&1; : > "$ARGV"; dsk_auto > /dev/null 2>&1
! is_active xrdp && ! grep -q '^apt-get' "$ARGV"; t $(( $? == 0 )) "update (dsk_auto): ausgeschalteter Desktop bleibt aus, kein apt"
VPN_ON=0; ARGS=(an); cmd_desktop > /dev/null 2>&1; [ $? != 0 ]; t $(( $? == 0 )) "an ohne GhostVPN: verweigert"
dsk_conf_write xfce 1 0; dsk_run_apply; ! is_active xrdp && ! grep -q 'port 3389' "$UFW_DB"; t $(( $? == 0 )) "GhostVPN fehlt (an gespeichert): xrdp bleibt aus, Port zu"
VPN_ON=1
# --sudo und KDE
ARGS=(install kde --sudo); : > "$ARGV"; cmd_desktop > /dev/null 2>&1
grep -q 'kde-plasma-desktop' "$ARGV" && grep -q '^usermod -aG sudo gn-desktop' "$ARGV" && grep -qx 'exec startplasma-x11' "$DSK_HOME_BASE/gn-desktop/.xsession" && grep -q "^SUDO='1'" "$DSK_CONF"; t $(( $? == 0 )) "install kde --sudo: Plasma, sudo-Gruppe, .xsession"
ARGS=(install xfce); : > "$ARGV"; cmd_desktop > /dev/null 2>&1; grep -q '^gpasswd -d gn-desktop sudo' "$ARGV" && [ "$GROUPS_SUDO" = 0 ]; t $(( $? == 0 )) "erneut ohne --sudo: sudo wieder entzogen"
ARGS=(install gnome); cmd_desktop > /dev/null 2>&1; [ $? != 0 ]; t $(( $? == 0 )) "unbekannte Oberfläche: Fehler"
# 512-MB-Server: Warnung
echo "MemTotal:         500000 kB" > "$DSK_MEMINFO"; : > "$OUT"; dsk_mem_warn xfce; grep -q '^WARN.*Arbeitsspeicher' "$OUT"; t $(( $? == 0 )) "wenig RAM: Warnung"
echo "MemTotal:        4000000 kB" > "$DSK_MEMINFO"
# entfernen: Probelauf zeigt Mitnahme anderer Pakete → nichts entfernt
ARGS=(install xfce --sudo); cmd_desktop > /dev/null 2>&1; [ "$GROUPS_SUDO" = 1 ]; t $(( $? == 0 )) "Vorbereitung: --sudo gesetzt"
EXTRA_PURG="fremdes-paket"; ARGS=(entfernen --ja); : > "$ARGV"; : > "$OUT"; cmd_desktop > /dev/null 2>&1
! grep -q '^apt-get purge' "$ARGV" && grep -q '^apt-get -s purge' "$ARGV" && grep -q 'WARN.*fremdes-paket' "$OUT" && [[ "$PKGS" == *" xrdp "* ]]; t $(( $? == 0 )) "entfernen: apt würde mehr mitnehmen → nichts entfernt, Warnung"
grep -q '^gpasswd -d gn-desktop sudo' "$ARGV" && [ "$GROUPS_SUDO" = 0 ]; t $(( $? == 0 )) "entfernen: sudo entzogen"
grep -q '^systemctl mask xrdp' "$ARGV" && ! grep -q '^systemctl unmask' "$ARGV"; t $(( $? == 0 )) "entfernen ohne Purge: xrdp bleibt maskiert"
grep -qx 'DenyUsers gn-desktop' "$DSK_SSHD"; t $(( $? == 0 )) "entfernen ohne --mit-home: SSH-Sperre bleibt (Benutzer bleibt)"
EXTRA_PURG=""
# vorher schon installierte Pakete bleiben
PKGS=" dbus-x11 thunar "; ARGS=(install); : > "$ARGV"; cmd_desktop > /dev/null 2>&1
pk=$(sed -n "s/^PAKETE='\(.*\)'$/\1/p" "$DSK_CONF"); [[ " $pk " != *" dbus-x11 "* ]] && [[ " $pk " != *" thunar "* ]] && [[ " $pk " == *" xrdp "* ]]; t $(( $? == 0 )) "Zustand PAKETE: nur selbst installierte ($pk)"
ARGS=(entfernen --ja); : > "$ARGV"; cmd_desktop > /dev/null 2>&1
grep -q '^apt-get purge' "$ARGV" && ! grep '^apt-get purge' "$ARGV" | grep -q -e dbus-x11 -e thunar && [[ "$PKGS" == *" dbus-x11 "* ]] && [[ "$PKGS" != *" xrdp "* ]]; t $(( $? == 0 )) "entfernen: vorher vorhandene Pakete (dbus-x11, thunar) bleiben"
grep -q '^systemctl unmask xrdp xrdp-sesman' "$ARGV"; t $(( $? == 0 )) "entfernen mit Purge: Maske aufgehoben (Neuinstallation sauber)"
PKGS=" "; ARGS=(install); cmd_desktop > /dev/null 2>&1
# entfernen ohne --ja und ohne Terminal: verweigert
ARGS=(entfernen); cmd_desktop > /dev/null 2>&1 < /dev/null; [ $? != 0 ] && [ -f "$DSK_CONF" ]; t $(( $? == 0 )) "entfernen ohne --ja/Terminal: verweigert"
ARGS=(entfernen --ja); : > "$ARGV"; cmd_desktop > /dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && [ ! -e "$DSK_CONF" ] && ! is_active xrdp && ! grep -q 'port 3389' "$UFW_DB" && [ ! -e "$DSK_F2B_JAIL" ] && [ ! -e "$DSK_UNIT_DIR/xrdp.service.d/ghostnode-desktop.conf" ]; t $(( $? == 0 )) "entfernen: Zustand, ufw-Regel, Jail, Drop-in weg, xrdp aus"
grep -q '^apt-get purge' "$ARGV" && ! grep -q '^userdel' "$ARGV" && [ -d "$DSK_HOME_BASE/gn-desktop" ]; t $(( $? == 0 )) "entfernen: Pakete entfernt, Benutzer und Home bleiben"
: > "$ARGV"; dsk_auto > /dev/null 2>&1; ! grep -q '^apt-get' "$ARGV" && ! is_active xrdp; t $(( $? == 0 )) "update nach entfernen: installiert nichts neu"
ARGS=(install); cmd_desktop > /dev/null 2>&1; ARGS=(entfernen --ja --mit-home); : > "$ARGV"; cmd_desktop > /dev/null 2>&1
grep -q '^userdel -r gn-desktop' "$ARGV" && [ ! -d "$DSK_HOME_BASE/gn-desktop" ] && [ ! -e "$DSK_SSHD" ]; t $(( $? == 0 )) "entfernen --mit-home: Benutzer samt Home und SSH-Sperre gelöscht"

# ---- 1b. Einbindung
grep -q 'gn_modul_ok 76-desktop.sh' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Modul 76 geladen"
[ "$(grep -c '^        dsk_auto ' "$REPO/server/ghostnode-root.sh")" = 2 ]; t $(( $? == 0 )) "dsk_auto bei install UND update"
grep -q 'dsk_lockdown_sync' "$REPO/server/module/75-lockdown.sh"; t $(( $? == 0 )) "Lockdown ruft dsk_lockdown_sync"
grep -q 'dsk_check' "$REPO/server/module/28-check.sh"; t $(( $? == 0 )) "ghostnode check zeigt den Desktop"
grep -q '^  desktop \[status|install' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Hilfe nennt desktop"
grep -q 'desktop|ghostdesktop) \[ -f "\$CONF" \]' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Befehl desktop verteilt"
grep -q 'COMPREPLY=(\$(compgen -W "status install an aus entfernen passwort"' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Vervollständigung für desktop"

echo "desktop_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
