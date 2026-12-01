#!/usr/bin/env bash
# Sandbox-Probe für die Mail-Programme und den Webmailer (optional, NICHT Teil von server_root_test.sh – braucht root, Netz und einige Minuten).
# Startet ein ECHTES Dovecot 2.3 und Postfix aus entpackten Distributions-Paketen und ein ECHTES Roundcube (Archiv mit Prüfsumme + Signatur
# über rcw_fetch des Root-Scripts) in einem privaten Namensraum (eigene Mounts, eigene Prozessnummern, eigenes Netz ohne Verbindung nach außen;
# endet die Stufe, enden alle ihre Prozesse) und spielt den
# ganzen Ablauf mit den vom Root-Script erzeugten Dateien durch – mit Test-Konten in einer Wegwerf-SQLite, selbst signiertem Zertifikat,
# nie mit echten Konten. Am System wird nichts installiert oder verändert (nur der Arbeitsordner).
#   bash tools/tests/sandbox/mailprog_sandbox.sh [ARBEITSORDNER]
# Abweichungen von einem echten Server (nur hier): Postfix ohne chroot und ohne rspamd-Milter, http zwischen Roundcube und Webseite (php -S),
# der Zustimmungs-Schritt der Webseite wird über oa_check_request() + oa_issue_code() nachgestellt.
# Stufen: roundcube (echter Download, SHA-256, Signatur, Konfiguration im echten Roundcube, nginx -t) · mail (IMAP/POP3/SMTP/LMTP/Sieve/Policy) ·
#         vacation (Abwesenheitsnotiz) · webmail (Roundcube ↔ OIDC der Webseite ↔ Dovecot).
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
export GN_SBX_REPO; GN_SBX_REPO=$(cd "$HERE/../../.." && pwd)
[ "$(id -u)" = 0 ] || { echo "✖ braucht root (unshare, mount)"; exit 2; }
for c in unshare apt-get dpkg php curl gpg openssl ip; do command -v "$c" >/dev/null || { echo "✖ $c fehlt"; exit 2; }; done
export GN_SBX_DIR=${1:-$(mktemp -d /tmp/gn-mailprog-sbx.XXXXXX)}
mkdir -p "$GN_SBX_DIR/debs" "$GN_SBX_DIR/mroot" "$GN_SBX_DIR/out"
if [ ! -x "$GN_SBX_DIR/mroot/usr/sbin/dovecot" ] || [ ! -x "$GN_SBX_DIR/mroot/usr/sbin/postfix" ]; then
    echo "▶ Pakete laden und entpacken (nicht installieren)"
    ( cd "$GN_SBX_DIR/debs" && apt-get download dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve dovecot-managesieved postfix >/dev/null 2>&1 ) || { echo "✖ apt-get download fehlgeschlagen"; exit 2; }
    for d in "$GN_SBX_DIR"/debs/*.deb; do dpkg -x "$d" "$GN_SBX_DIR/mroot"; done
fi
rc=0
run() {   # run STUFE unshare-Optionen… Script
    local st=$1; shift
    echo "▶ Stufe $st"
    GN_SBX_STAGE=$st timeout -k 15 240 unshare --kill-child "$@" > "$GN_SBX_DIR/out/$st.log" 2>&1 || true
    grep -E -e '^  (ok|FAIL) ' -e '^== Ergebnis' -e '^  ✔ ' -e '^  ✖ ' -e 'test is successful|test failed|DB verbunden|geladene Plugins' "$GN_SBX_DIR/out/$st.log" | sed 's/^/    /'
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
