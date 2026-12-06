#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für server/ghostnode-ns2.sh (Zweitserver für ns2 vorbereiten) – nur Platzhalter: apt-get/ufw/systemctl/sshd/git/ip
# sind Attrappen im PATH, alle Systempfade liegen unter GN_TEST_ROOT. Adressen aus den Dokumentationsbereichen.
# Aufruf: bash tools/tests/ns2_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); NS2="$HERE/../../server/ghostnode-ns2.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
bash -n "$NS2"; t $(( $? == 0 )) "bash -n ghostnode-ns2.sh"

KEY='ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPlatzhalterSchluesselFuerTestsNurBeispiel0123 ghostnode-ns1@test'
OWN='ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIEigenerSchluesselDerBesitzerinNurBeispiel4567 besitzerin@pc'
setup() {   # frisches Test-System
    rm -rf "$T/r" "$T/bin" "$T/repo"; mkdir -p "$T/r/etc/ssh" "$T/r/root/.ssh" "$T/bin" "$T/repo/server" "$T/repo/.git"
    printf 'ID=ubuntu\nID_LIKE=debian\nPRETTY_NAME="Ubuntu 24.04 LTS"\n' > "$T/r/etc/os-release"
    printf 'Include /etc/ssh/sshd_config.d/*.conf\nPasswordAuthentication yes\n' > "$T/r/etc/ssh/sshd_config"
    : > "$T/log"
    for c in apt-get ufw systemctl git; do printf '#!/bin/sh\necho "%s $*" >> "%s/log"\nexit 0\n' "$c" "$T" > "$T/bin/$c"; done
    printf '#!/bin/sh\ncase "$1" in -t) exit ${SSHD_T_RC:-0} ;; -T) echo "port 22" ;; esac\n' > "$T/bin/sshd"
    printf '#!/bin/sh\ncase "$*" in *"-4 route"*) echo "1.1.1.1 via 172.31.1.1 dev eth0 src 198.51.100.7 uid 0" ;; *"-6 addr"*) echo "    inet6 2001:db8:7::1/64 scope global" ;; esac\n' > "$T/bin/ip"
    printf '#!/bin/sh\necho "#!/bin/sh" > "%s/bin/ghostnode"; chmod 755 "%s/bin/ghostnode"; echo "cli" >> "%s/log"\n' "$T" "$T" "$T" > "$T/repo/server/ghostnode-root.sh"
    chmod 755 "$T/bin/"*
}
run() { PATH="$T/bin:$PATH" GN_TEST_ROOT="$T/r" GN_DIR="$T/repo" bash "$NS2" "$@" > "$T/out" 2>&1; }

setup
run --primaer=203.0.113.10; t $(( $? != 0 )) "ohne Schlüssel: Abbruch"
grep -q -- '--schluessel fehlt' "$T/out"; t $(( $? == 0 )) "ohne Schlüssel: klare Meldung"
[ ! -s "$T/log" ]; t $(( $? == 0 )) "ohne Schlüssel: nichts installiert"
run --primaer=999.1.1.1 --schluessel="$KEY"; t $(( $? != 0 )) "ungültige Hauptserver-IP: Abbruch"
run --primaer=203.0.113.10 --schluessel="ssh-ed25519 kurz"; t $(( $? != 0 )) "kaputter Schlüssel: Abbruch"
run --primaer=203.0.113.10 --schluessel="$KEY\" ; rm -rf /"; t $(( $? != 0 )) "Schlüssel mit Sonderzeichen: Abbruch (keine Einschleusung in authorized_keys)"
run --primaer=198.51.100.7 --schluessel="$KEY"; t $(( $? != 0 )) "auf dem Hauptserver selbst: Abbruch"
printf 'ID=fedora\nPRETTY_NAME="Fedora"\n' > "$T/r/etc/os-release"
run --primaer=203.0.113.10 --schluessel="$KEY"; t $(( $? != 0 )) "fremdes System: Abbruch"

# ohne eigenen Schlüssel: kein Aussperren
setup
run --primaer=203.0.113.10 --schluessel="$KEY"; RC=$?
t $(( RC == 0 )) "Lauf ohne eigenen Schlüssel klappt"
grep -qx "from=\"203.0.113.10\",no-agent-forwarding,no-port-forwarding,no-X11-forwarding $KEY" "$T/r/root/.ssh/authorized_keys"; t $(( $? == 0 )) "Hauptserver-Schlüssel nur von seiner IP, ohne Weiterleitungen"
[ "$(stat -c %a "$T/r/root/.ssh/authorized_keys")" = 600 ]; t $(( $? == 0 )) "authorized_keys 600"
[ ! -f "$T/r/etc/ssh/sshd_config.d/10-ghostnode.conf" ]; t $(( $? == 0 )) "ohne eigenen Schlüssel: Passwort-Anmeldung bleibt (kein Aussperren)"
grep -q 'Passwort-Anmeldung bleibt AN' "$T/out"; t $(( $? == 0 )) "Hinweis zum eigenen Schlüssel"
n_ssh=$(grep -n 'ufw allow 22/tcp' "$T/log" | cut -d: -f1); n_en=$(grep -n 'ufw --force enable' "$T/log" | cut -d: -f1)
[ -n "$n_ssh" ] && [ -n "$n_en" ] && [ "$n_ssh" -lt "$n_en" ]; t $(( $? == 0 )) "Firewall: SSH wird vor dem Einschalten erlaubt"
grep -q 'ufw allow 53 ' "$T/log"; t $(( $? == 0 )) "Firewall: DNS 53 offen"
grep -q 'ufw default deny incoming' "$T/log"; t $(( $? == 0 )) "Firewall: sonst alles zu"
grep -q 'Unattended-Upgrade "1"' "$T/r/etc/apt/apt.conf.d/20auto-upgrades"; t $(( $? == 0 )) "automatische Sicherheits-Updates an"
grep -q '^cli$' "$T/log" && grep -q 'git .*pull' "$T/log"; t $(( $? == 0 )) "ghostnode-Befehl eingerichtet (vorhandener Checkout aktualisiert)"
grep -q 'ghostnode dns sekundaer verbinden root@198.51.100.7 --ip6=2001:db8:7::1' "$T/out"; t $(( $? == 0 )) "nennt den nächsten Befehl für den Hauptserver"

# zweiter Lauf mit eigenem Schlüssel: Härtung, Schlüsselzeile nicht doppelt, neue Hauptserver-IP ersetzt die alte
echo "$OWN" >> "$T/r/root/.ssh/authorized_keys"
run --primaer=203.0.113.11 --schluessel="$KEY"; RC=$?
t $(( RC == 0 )) "zweiter Lauf klappt (idempotent)"
[ "$(grep -cF 'AAAAIPlatzhalter' "$T/r/root/.ssh/authorized_keys")" = 1 ]; t $(( $? == 0 )) "Hauptserver-Schlüssel nur einmal"
grep -q 'from="203.0.113.11"' "$T/r/root/.ssh/authorized_keys" && ! grep -q 'from="203.0.113.10"' "$T/r/root/.ssh/authorized_keys"; t $(( $? == 0 )) "neue Hauptserver-IP ersetzt die alte"
grep -qxF "$OWN" "$T/r/root/.ssh/authorized_keys"; t $(( $? == 0 )) "eigener Schlüssel bleibt unverändert"
grep -qx 'PasswordAuthentication no' "$T/r/etc/ssh/sshd_config.d/10-ghostnode.conf" && grep -qx 'PermitRootLogin prohibit-password' "$T/r/etc/ssh/sshd_config.d/10-ghostnode.conf"; t $(( $? == 0 )) "mit eigenem Schlüssel: nur noch Schlüssel-Anmeldung"
# sshd-Prüfung schlägt fehl → Härtung zurück
rm -f "$T/r/etc/ssh/sshd_config.d/10-ghostnode.conf"
SSHD_T_RC=1 run --primaer=203.0.113.11 --schluessel="$KEY"
[ ! -f "$T/r/etc/ssh/sshd_config.d/10-ghostnode.conf" ] && grep -q 'Härtung zurückgenommen' "$T/out"; t $(( $? == 0 )) "sshd -t schlägt fehl → Härtung zurückgenommen"
# Optionen
setup
run --primaer=203.0.113.10 --schluessel="$KEY" --ohne-firewall --ohne-upgrade
! grep -q '^ufw' "$T/log" && ! grep -q 'full-upgrade' "$T/log"; t $(( $? == 0 )) "--ohne-firewall/--ohne-upgrade wirken"

# --waechter=DOMAIN: nennt nur den Befehl für den externen Wächter, führt ihn nicht aus
setup
run --primaer=203.0.113.10 --schluessel="$KEY" --waechter=Example.ORG; RC=$?
t $(( RC == 0 )) "--waechter: Lauf klappt"
grep -q 'ghostnode waechter einrichten --ziel=example.org --ip=203.0.113.10' "$T/out"; t $(( $? == 0 )) "--waechter: nennt den Befehl mit Ziel und Hauptserver-IP"
! grep -q 'waechter' "$T/log"; t $(( $? == 0 )) "--waechter: wird nicht automatisch ausgeführt"
run --primaer=203.0.113.10 --schluessel="$KEY"
! grep -q 'waechter einrichten' "$T/out"; t $(( $? == 0 )) "ohne --waechter: kein Wächter-Hinweis"
setup
run --primaer=203.0.113.10 --schluessel="$KEY" '--waechter=bad;rm -rf /'; t $(( $? != 0 )) "--waechter mit ungültiger Domain: Abbruch"
[ ! -s "$T/log" ]; t $(( $? == 0 )) "--waechter ungültig: nichts installiert"

echo; [ "$FAILN" = 0 ] && echo "ns2_root_test: $PASS ok, 0 Fehler" || { echo "ns2_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
