#!/usr/bin/env bash
# Sandbox-Probe für die Mail-Programme und den Webmailer (optional, NICHT Teil von server_root_test.sh – braucht root, Netz und einige Minuten).
# Startet ein ECHTES Dovecot und Postfix und ein ECHTES Roundcube (Archiv mit Prüfsumme + Signatur über rcw_fetch des Root-Scripts) in einem
# privaten Namensraum (eigene Mounts, eigene Prozessnummern, eigenes Netz ohne Verbindung nach außen; endet die Stufe, enden alle ihre Prozesse)
# und spielt den ganzen Ablauf mit den vom Root-Script erzeugten Dateien durch – mit Test-Konten in einer Wegwerf-SQLite, selbst signiertem
# Zertifikat, nie mit echten Konten. Am System wird nichts installiert oder verändert (nur der Arbeitsordner).
#   bash tools/tests/sandbox/mailprog_sandbox.sh [--release=26.04] [ARBEITSORDNER]
#     ohne --release: Pakete der laufenden Distribution, entpackt über dem laufenden System (Ubuntu 24.04 / Debian 12: Dovecot 2.3)
#     --release=26.04: eigener Wurzelbaum dieser Ubuntu-Version (ubuntu-base von cdimage.ubuntu.com, SHA-256 geprüft, Pakete per apt
#                      hinein installiert – Dovecot 2.4, Postfix 3.10, PHP 8.5, nginx 1.28), alle Stufen laufen darin (chroot)
#     Umgebung: GN_SBX_ROOTFS=ORDNER (fertigen Wurzelbaum benutzen) · GN_SBX_MIRROR=URL (Paketquelle, Vorgabe http://archive.ubuntu.com/ubuntu) ·
#               GN_SBX_CA=DATEI (CA-Bündel für apt, wenn HTTPS über einen prüfenden Proxy läuft; HTTPS_PROXY wird übernommen)
# Abweichungen von einem echten Server (nur hier): Postfix ohne chroot und ohne rspamd-Milter, http zwischen Roundcube und Webseite (php -S),
# der Zustimmungs-Schritt der Webseite wird über oa_check_request() + oa_issue_code() nachgestellt.
# Stufen: roundcube (echter Download, SHA-256, Signatur, Konfiguration im echten Roundcube, nginx -t – auf dem laufenden System) ·
#         mail (IMAP/POP3/SMTP/LMTP/Sieve/Policy, fail2ban-Filter) · vacation (Abwesenheitsnotiz) · webmail (Roundcube ↔ OIDC ↔ Dovecot, nginx -t).
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
export GN_SBX_REPO; GN_SBX_REPO=$(cd "$HERE/../../.." && pwd)
[ "$(id -u)" = 0 ] || { echo "✖ braucht root (unshare, mount)"; exit 2; }
for c in unshare apt-get dpkg php curl gpg openssl ip; do command -v "$c" >/dev/null || { echo "✖ $c fehlt"; exit 2; }; done
REL=""; case "${1:-}" in --release=*) REL=${1#*=}; shift ;; esac
[[ -z "$REL" || "$REL" =~ ^[0-9]{2}\.[0-9]{2}$ ]] || { echo "✖ --release=JJ.MM (z. B. 26.04)"; exit 2; }
export GN_SBX_DIR=${1:-$(mktemp -d /tmp/gn-mailprog-sbx.XXXXXX)}
mkdir -p "$GN_SBX_DIR/debs" "$GN_SBX_DIR/mroot" "$GN_SBX_DIR/out"
PKGS="dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve dovecot-managesieved postfix"

rootfs_build() {   # rootfs_build ORDNER – ubuntu-base laden (SHA-256 aus SHA256SUMS), Pakete hinein installieren (Dienste starten nie: policy-rc.d)
    local rd=$1 base="https://cdimage.ubuntu.com/ubuntu-base/releases/$REL/release" f sum code arch mirror
    arch=$(dpkg --print-architecture); mirror=${GN_SBX_MIRROR:-http://archive.ubuntu.com/ubuntu}
    echo "▶ Wurzelbaum Ubuntu $REL bauen ($rd)"
    curl -fsSL -m 60 -o "$GN_SBX_DIR/SHA256SUMS" "$base/SHA256SUMS" || { echo "✖ $base/SHA256SUMS nicht abrufbar"; return 1; }
    f=$(awk '{print $2}' "$GN_SBX_DIR/SHA256SUMS" | tr -d '*' | grep -E "^ubuntu-base-[0-9.]+-base-$arch\.tar\.gz$" | sort -V | tail -1)
    [ -n "$f" ] || { echo "✖ kein ubuntu-base-Archiv für $arch in SHA256SUMS"; return 1; }
    sum=$(awk -v f="$f" '{n=$2; sub(/^\*/, "", n)} n == f {print $1}' "$GN_SBX_DIR/SHA256SUMS")
    curl -fsSL -m 600 -o "$GN_SBX_DIR/$f" "$base/$f" || { echo "✖ Download $f fehlgeschlagen"; return 1; }
    [ "$(sha256sum "$GN_SBX_DIR/$f" | awk '{print $1}')" = "$sum" ] || { echo "✖ Prüfsumme von $f passt nicht – abgebrochen"; return 1; }
    rm -rf "$rd"; mkdir -p "$rd"; tar -xzf "$GN_SBX_DIR/$f" -C "$rd" || return 1
    cp /etc/resolv.conf "$rd/etc/resolv.conf"
    printf '#!/bin/sh\nexit 101\n' > "$rd/usr/sbin/policy-rc.d"; chmod 755 "$rd/usr/sbin/policy-rc.d"
    code=$(. "$rd/etc/os-release"; echo "$VERSION_CODENAME")
    rm -f "$rd"/etc/apt/sources.list.d/*
    printf 'Types: deb\nURIs: %s/\nSuites: %s %s-updates %s-security\nComponents: main universe\nSigned-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg\n' "${mirror%/}" "$code" "$code" "$code" > "$rd/etc/apt/sources.list.d/ubuntu.sources"
    { echo 'APT::Install-Recommends "false";'; echo 'Acquire::Retries "2";'
      if [ -n "${HTTPS_PROXY:-}" ]; then echo "Acquire::https::Proxy \"$HTTPS_PROXY\";"; fi
      if [ -n "${GN_SBX_CA:-}" ] && [ -f "$GN_SBX_CA" ]; then cp "$GN_SBX_CA" "$rd/etc/gn-sbx-ca.crt"; echo 'Acquire::https::CaInfo "/etc/gn-sbx-ca.crt";'; fi
    } > "$rd/etc/apt/apt.conf.d/99gn-sbx"
    # shellcheck disable=SC2086
    timeout 900 unshare -m sh -c "mount -t proc proc '$rd/proc'; mount --bind /dev '$rd/dev'; chroot '$rd' env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin DEBIAN_FRONTEND=noninteractive sh -c 'apt-get update -qq && apt-get install -y -qq $PKGS dovecot-auth-lua php-cli php-sqlite3 php-mbstring php-xml php-curl php-intl php-zip php-gd nginx fail2ban curl openssl iproute2 ca-certificates procps util-linux'" > "$GN_SBX_DIR/out/rootfs.log" 2>&1 \
        || { echo "✖ Pakete im Wurzelbaum nicht installiert – siehe $GN_SBX_DIR/out/rootfs.log"; return 1; }
    [ -x "$rd/usr/sbin/dovecot" ] && [ -x "$rd/usr/sbin/postfix" ]
}
if [ -n "$REL" ] && [ -z "${GN_SBX_ROOTFS:-}" ]; then
    GN_SBX_ROOTFS=$GN_SBX_DIR/rootfs-$REL
    if [ ! -x "$GN_SBX_ROOTFS/usr/sbin/dovecot" ]; then rootfs_build "$GN_SBX_ROOTFS" || exit 2; fi
fi
if [ -n "${GN_SBX_ROOTFS:-}" ]; then
    export GN_SBX_ROOTFS
    [ -x "$GN_SBX_ROOTFS/usr/sbin/dovecot" ] || { echo "✖ $GN_SBX_ROOTFS ist kein Wurzelbaum mit Dovecot"; exit 2; }
elif [ ! -x "$GN_SBX_DIR/mroot/usr/sbin/dovecot" ] || [ ! -x "$GN_SBX_DIR/mroot/usr/sbin/postfix" ]; then
    echo "▶ Pakete laden und entpacken (nicht installieren)"
    # shellcheck disable=SC2086
    ( cd "$GN_SBX_DIR/debs" && apt-get download $PKGS >/dev/null 2>&1 ) || { echo "✖ apt-get download fehlgeschlagen"; exit 2; }
    for d in "$GN_SBX_DIR"/debs/*.deb; do dpkg -x "$d" "$GN_SBX_DIR/mroot"; done
fi
rc=0
run() {   # run STUFE unshare-Optionen… Script
    local st=$1; shift
    echo "▶ Stufe $st"
    GN_SBX_STAGE=$st timeout -k 15 300 unshare --kill-child "$@" > "$GN_SBX_DIR/out/$st.log" 2>&1 || true
    grep -E -e '^== Umgebung' -e '^  (ok|FAIL) ' -e '^== Ergebnis' -e '^  ✔ ' -e '^  ✖ ' -e 'test is successful|test failed|DB verbunden|geladene Plugins' "$GN_SBX_DIR/out/$st.log" | sed 's/^/    /'
    if grep -qE '^  FAIL |test failed|^  ✖ .*abgebrochen' "$GN_SBX_DIR/out/$st.log" && [ "$st" != roundcube ]; then rc=1; fi
    if [ "$st" != roundcube ] && ! grep -q '^== Ergebnis: [0-9]* ok, 0 Fehler' "$GN_SBX_DIR/out/$st.log" && [ "$st" != vacation ]; then rc=1; fi
}
run roundcube -m -p -f --mount-proc bash "$HERE/mailprog/stage_roundcube.sh"
grep -q 'rc=0$' "$GN_SBX_DIR/out/roundcube.log" && grep -q 'rc=1 (erwartet 1), Ordner da: nein' "$GN_SBX_DIR/out/roundcube.log" && grep -q 'test is successful' "$GN_SBX_DIR/out/roundcube.log" && grep -q 'DB verbunden: ja' "$GN_SBX_DIR/out/roundcube.log" || { echo "    ✖ Stufe roundcube: siehe $GN_SBX_DIR/out/roundcube.log"; rc=1; }
run mail -m -n -p -f --mount-proc bash "$HERE/mailprog/run.sh" all
run vacation -m -n -p -f --mount-proc bash "$HERE/mailprog/run.sh" all
grep -q 'vacation action: sent vacation response' "$GN_SBX_DIR/out/vacation.log" && grep -q '^From: <anna@example.org>' "$GN_SBX_DIR/out/vacation.log" || { echo "    ✖ Stufe vacation: keine Antwort mit der Hauptadresse – siehe $GN_SBX_DIR/out/vacation.log"; rc=1; }
run webmail -m -n -p -f --mount-proc bash "$HERE/mailprog/run.sh" all
echo; [ "$rc" = 0 ] && echo "✔ Sandbox: alles bestanden (Protokolle: $GN_SBX_DIR/out)" || echo "✖ Sandbox: Fehler – Protokolle: $GN_SBX_DIR/out"
exit "$rc"
