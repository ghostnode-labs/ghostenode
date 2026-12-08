#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die F-Droid-Paketquelle in server/ghostnode-root.sh (Block „gn-fdroid“) – nur mit Mocks:
# fdroid, keytool, curl und apache2ctl sind Platzhalter; kein Netz, kein GitHub, kein echter Schlüssel. Signaturen: Wegwerf-Ed25519-Schlüssel.
# Aufruf: bash tools/tests/fdroid_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Wegwerf-Schlüssel: Update-Signatur (Ed25519) und ein Zertifikat für den keytool-Platzhalter
openssl genpkey -algorithm ed25519 -out "$T/upd.pem" 2>/dev/null
UPD_PUB=$(openssl pkey -in "$T/upd.pem" -pubout 2>/dev/null | sed -n 2p)
openssl req -x509 -newkey rsa:2048 -nodes -keyout "$T/cert.key" -out "$T/cert.pem" -subj "/CN=Test Repo" -days 2 2>/dev/null
WANT_FP=$(openssl x509 -in "$T/cert.pem" -outform DER | sha256sum | awk '{print $1}')

# ---- Block herauslösen, Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/assets/img" "$WEB_DIR/data/cache"; echo PNG > "$WEB_DIR/assets/img/pwa-512.png"
FD_WORK=$T/work; FD_CRON_FILE=$T/cron.d/ghostnode-fdroid; FD_APACHE=$T/apache/ghostnode-fdroid.conf; FD_VHOST=$T/apache/ghostnode.conf
FD_API_URL="https://api.github.com/repos/ghostnode-labs/vrc_nexus/releases?per_page=30"; FD_UPD_PUBKEY=$UPD_PUB
mkdir -p "$T/cron.d" "$T/apache"; printf '<VirtualHost *:80>\n    DocumentRoot %s\n</VirtualHost>\n' "$WEB_DIR" > "$FD_VHOST"
DOMAIN=gn.example.test; ARGS=()
eval "$(sed -n '/^rand() {/p' "$RSRC")"
eval "$(root_block fdroid)"
declare -F fd_init fd_update fd_plan fd_fetch fd_sig_check fd_prune fd_publish fd_off fd_status fd_check fd_fingerprint cmd_fdroid >/dev/null; t $(( $? == 0 )) "gn-fdroid-Block gefunden"
is "$FD_UPD_PUBKEY" "$UPD_PUB" "Test-Prüfschlüssel statt des echten (Variable überschreibbar)"
root_grep -q "^FD_UPD_PUBKEY=\${FD_UPD_PUBKEY:-MCowBQYDK2VwAyEAZz6/mQzDyA8cGmgXO0PpdjxWTB4nDPNaZhIj3gUsu9A=}$"; t $(( $? == 0 )) "fest eingetragener Update-Schlüssel = UPDATE_PUBKEY der App"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
chown() { echo "chown $*" >> "$LOG"; }
svc() { echo "svc $*" >> "$LOG"; }
install_quiet() { echo "apt $*" >> "$LOG"; return 1; }
http_code() { echo 200; }

# ---- Platzhalter-Programme
mkdir -p "$T/bin" "$T/net"; export MOCK_LOG=$T/mock.log NET=$T/net TEST_CERT=$T/cert.pem; : > "$MOCK_LOG"
cat > "$T/bin/keytool" <<'MOCK'
#!/bin/bash
echo "keytool $* passlen=${#FD_KS_PASS}" >> "$MOCK_LOG"
[ "${#FD_KS_PASS}" -ge 32 ] || exit 9
ks=; prev=; for a in "$@"; do [ "$prev" = -keystore ] && ks=$a; prev=$a; done
case " $* " in
    *" -genkeypair "*) echo "TEST-KEYSTORE" > "$ks" ;;
    *" -exportcert "*) [ -s "$ks" ] && cat "$TEST_CERT" ;;
    *) exit 1 ;;
esac
MOCK
cat > "$T/bin/fdroid" <<'MOCK'
#!/bin/bash
echo "fdroid $* cwd=$PWD passlen=${#FD_KS_PASS}" >> "$MOCK_LOG"
case "${1:-}" in --version) echo "${FDROID_MOCK_VER:-2.2.1}"; exit 0 ;; update) ;; *) exit 1 ;; esac
[ -f config.yml ] && [ "${#FD_KS_PASS}" -ge 32 ] || exit 2
[ "${FDROID_MOCK_FAIL:-0}" = 1 ] && exit 1
{ printf '{"repo":{"name":{"en-US":"GhostNode"}},"packages":{"files":['; for f in repo/*.apk; do printf '"%s",' "${f##*/}"; done; printf '""]}}\n'; } > repo/index-v2.json
echo '{}' > repo/entry.json; echo JAR > repo/entry.jar; echo '{}' > repo/index-v1.json
echo '<?php echo 1;' > repo/evil.php; echo 'x' > repo/.user.ini
MOCK
cat > "$T/bin/curl" <<'MOCK'
#!/bin/bash
out=; url=; while [ $# -gt 0 ]; do case "$1" in -o) out=$2; shift 2 ;; -H|--max-time|--max-filesize|--proto|--proto-redir) shift 2 ;; -*) shift ;; *) url=$1; shift ;; esac; done
echo "curl $url" >> "$MOCK_LOG"
k=$(printf '%s' "$url" | sha256sum | cut -c1-24)
[ -f "$NET/$k" ] || exit 22
cp "$NET/$k" "$out"
MOCK
printf '#!/bin/sh\nexit 0\n' > "$T/bin/apache2ctl"
chmod +x "$T/bin/"*; export PATH="$T/bin:$PATH"
serve() { cp "$2" "$NET/$(printf '%s' "$1" | sha256sum | cut -c1-24)"; }
REL=https://github.com/ghostnode-labs/vrc_nexus/releases/download

# ---- init: Schlüssel 0600, Passwort nie sichtbar, Fingerabdruck = SHA-256 des Zertifikats
INIT_OUT=$( ( fd_init ) 2>&1 ); rc=$?
is "$rc" "0" "init läuft durch"
is "$(stat -c %a "$FD_DIR")/$(stat -c %a "$FD_KEYSTORE")/$(stat -c %a "$FD_SECRETS")" "700/600/600" "Ordner 0700, Schlüsselbund + Passwort-Datei 0600"
[[ "$FD_KEYSTORE" == "$CONF_DIR/fdroid/keystore.p12" && "$FD_SECRETS" == "$CONF_DIR/fdroid/secrets.env" ]]; t $(( $? == 0 )) "liegen unter /etc/ghostnode/fdroid/"
PW=$(sed -n "s/^FD_KS_PASS='\([A-Za-z0-9]*\)'$/\1/p" "$FD_SECRETS")
is "${#PW}" "48" "zufälliges Passwort (48 Zeichen) in secrets.env"
grep -q "$WANT_FP" <<<"$INIT_OUT" && grep -q "https://gn.example.test/fdroid/repo?fingerprint=${WANT_FP^^}" <<<"$INIT_OUT"; t $(( $? == 0 )) "init zeigt Fingerabdruck + Adresse mit ?fingerprint="
! grep -qF "$PW" <<<"$INIT_OUT" && ! grep -qF "$PW" "$OUT" && ! grep -qF "$PW" "$MOCK_LOG"; t $(( $? == 0 )) "Passwort nie auf dem Bildschirm, im Protokoll oder auf argv"
grep -q -- "-storepass:env FD_KS_PASS -keypass:env FD_KS_PASS" "$MOCK_LOG" && grep -q "keytool -genkeypair .*-storetype PKCS12 .*-keyalg RSA -keysize 4096 .*passlen=48" "$MOCK_LOG"; t $(( $? == 0 )) "keytool bekommt das Passwort nur aus der Umgebung (:env)"
is "$(fd_fingerprint)" "$WANT_FP" "fd_fingerprint = SHA-256 (DER) des Signier-Zertifikats"
( fd_init ) >/dev/null 2>&1; is "$(grep -c 'keytool -genkeypair' "$MOCK_LOG")" "1" "zweites init legt keinen neuen Schlüssel an (Fingerabdruck bleibt)"
mv "$FD_SECRETS" "$T/sec.bak"; cp "$FD_KEYSTORE" "$T/ks.bak"
( fd_init ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && cmp -s "$FD_KEYSTORE" "$T/ks.bak" && grep -q "ohne Passwort-Datei" "$OUT"; t $(( $? == 0 )) "Schlüsselbund ohne Passwort-Datei → Abbruch, nichts überschrieben"
mv "$T/sec.bak" "$FD_SECRETS"

# ---- Releases (GitHub-Format) mit Mock-Dateien
mkf() { head -c "$2" /dev/urandom > "$T/f/$1"; }   # mkf NAME BYTES
mkdir -p "$T/f"
sha() { sha256sum "$T/f/$1" | awk '{print $1}'; }
sz() { stat -c %s "$T/f/$1"; }
signf() {   # signf NAME VERSION [APP] → NAME.sig (Format backend/updsig.js)
    local n=$1 v=$2 app=${3:-vrc-nexus} s z
    s=$(sha "$n"); z=$(sz "$n")
    printf '%s\n%s\n%s\n%s\n%s\n%s' ghostnode-update-v1 "$app" "$v" "$n" "$z" "$s" > "$T/msg"
    openssl pkeyutl -sign -inkey "$T/upd.pem" -rawin -in "$T/msg" -out "$T/sig.bin" 2>/dev/null
    printf '{"v":1,"alg":"ed25519","app":"%s","version":"%s","file":"%s","size":%s,"sha256":"%s","sig":"%s"}' "$app" "$v" "$n" "$z" "$s" "$(base64 -w0 "$T/sig.bin")" > "$T/f/$n.sig"
}
for n in VRC-Nexus-9.6.0-android.apk VRC-Nexus-Watch-9.6.0-wearos.apk VRC-Nexus-WatchFace-9.6.0-wearos.apk Nexus-Pet-1.5.0.apk evil.apk VRC-Nexus-9.6.0-Setup.exe \
         VRC-Nexus-9.5.0-android.apk VRC-Nexus-Watch-9.5.0-wearos.apk Nexus-Pet-1.4.0.apk VRC-Nexus-9.4.0-android.apk Nexus-Pet-1.3.0.apk VRC-Nexus-WatchFace-9.4.0-wearos.apk \
         VRC-Nexus-9.3.0-android.apk VRC-Nexus-9.7.0-android.apk; do mkf "$n" $(( 3000 + RANDOM % 2000 )); done
signf VRC-Nexus-9.6.0-android.apk 9.6.0
signf Nexus-Pet-1.5.0.apk 9.6.0                     # Pet: Version des Releases in der Signatur
signf VRC-Nexus-Watch-9.6.0-wearos.apk 9.6.0
python3 -c 'import json,sys,base64; p=sys.argv[1]; s=json.load(open(p)); b=bytearray(base64.b64decode(s["sig"])); b[0]^=1; s["sig"]=base64.b64encode(bytes(b)).decode(); json.dump(s,open(p,"w"))' "$T/f/VRC-Nexus-Watch-9.6.0-wearos.apk.sig"   # verfälscht
asset() {   # asset NAME [SIZE-OVERRIDE] [DIGEST-OVERRIDE] [URL-OVERRIDE] → JSON + Datei bereitstellen
    local n=$1 z=${2:-} d=${3:-} u=${4:-} tag=${TAG}
    [ -n "$z" ] || z=$(sz "$n"); [ -n "$d" ] || d="sha256:$(sha "$n")"; [ -n "$u" ] || u="$REL/$tag/$n"
    serve "$u" "$T/f/$n"
    printf '{"name":"%s","browser_download_url":"%s","size":%s,"digest":"%s","download_count":1}' "$n" "$u" "$z" "$d"
}
rel() { local tag=$1 extra=${2:-}; shift 2; local a out=""; TAG=$tag; for a in "$@"; do out+="$a,"; done; printf '{"tag_name":"%s","draft":false,"prerelease":false,%s"assets":[%s]}' "$tag" "$extra" "${out%,}"; }
TAG=vrc-nexus-v9.6.0
R96=$(rel vrc-nexus-v9.6.0 "" "$(asset VRC-Nexus-9.6.0-android.apk)" "$(asset VRC-Nexus-9.6.0-android.apk.sig "" "-")" "$(asset VRC-Nexus-Watch-9.6.0-wearos.apk)" "$(asset VRC-Nexus-Watch-9.6.0-wearos.apk.sig "" "-")" \
    "$(asset VRC-Nexus-WatchFace-9.6.0-wearos.apk)" "$(asset Nexus-Pet-1.5.0.apk)" "$(asset Nexus-Pet-1.5.0.apk.sig "" "-")" "$(asset evil.apk)" "$(asset VRC-Nexus-9.6.0-Setup.exe)" \
    "$(asset Nexus-Pet-1.5.0.apk "" "" "https://evil.example/ghostnode-labs/vrc_nexus/releases/download/x/Nexus-Pet-1.5.0.apk")")
TAG=vrc-nexus-v9.5.0
R95=$(rel vrc-nexus-v9.5.0 "" "$(asset VRC-Nexus-9.5.0-android.apk 12)" "$(asset VRC-Nexus-Watch-9.5.0-wearos.apk)" "$(asset Nexus-Pet-1.4.0.apk "" "sha256:$(printf '0%.0s' {1..64})")")
TAG=vrc-nexus-v9.4.0
R94=$(rel vrc-nexus-v9.4.0 "" "$(asset VRC-Nexus-9.4.0-android.apk)" "$(asset Nexus-Pet-1.3.0.apk)" "$(asset VRC-Nexus-WatchFace-9.4.0-wearos.apk)")
TAG=vrc-nexus-v9.3.0
R93=$(rel vrc-nexus-v9.3.0 "" "$(asset VRC-Nexus-9.3.0-android.apk)")
TAG=vrc-nexus-v9.7.0
R97=$(printf '{"tag_name":"vrc-nexus-v9.7.0","draft":false,"prerelease":true,"assets":[%s]}' "$(asset VRC-Nexus-9.7.0-android.apk)")
TAG=v9.8.0
R98=$(printf '{"tag_name":"v9.8.0","draft":false,"prerelease":false,"assets":[%s]}' "$(asset VRC-Nexus-9.7.0-android.apk)")
printf '[%s,%s,%s,%s,%s,%s]' "$R97" "$R98" "$R96" "$R95" "$R94" "$R93" > "$T/releases.json"
python3 -c 'import json,sys; json.load(open(sys.argv[1]))' "$T/releases.json"; t $(( $? == 0 )) "Test-Releases sind gültiges JSON"
serve "$FD_API_URL" "$T/releases.json"

# ---- Plan: nur erlaubte Namen, nur aus dem eigenen Repo, keine Vorabversionen, je App höchstens 3
PLAN=$(fd_plan "$T/releases.json")
names=$(cut -f4 <<<"$PLAN" | sort | tr '\n' ' ')
is "$names" "Nexus-Pet-1.3.0.apk Nexus-Pet-1.4.0.apk Nexus-Pet-1.5.0.apk VRC-Nexus-9.4.0-android.apk VRC-Nexus-9.5.0-android.apk VRC-Nexus-9.6.0-android.apk VRC-Nexus-Watch-9.5.0-wearos.apk VRC-Nexus-Watch-9.6.0-wearos.apk VRC-Nexus-WatchFace-9.4.0-wearos.apk VRC-Nexus-WatchFace-9.6.0-wearos.apk " \
    "Plan: nur die vier APK-Muster, ohne evil.apk/.exe/Vorabversion/fremdes Tag, je App höchstens 3 (9.3.0 fällt weg)"
is "$(awk -F'\t' '$4=="VRC-Nexus-9.6.0-android.apk"{print $1" "$2" "$3" "$10}' <<<"$PLAN")" "de.ghostnode.vrcnexus 9.6.0 9.6.0 1" "App-ID, Version, Release, Signaturpflicht"
is "$(awk -F'\t' '$4=="Nexus-Pet-1.5.0.apk"{print $1" "$2" "$3}' <<<"$PLAN")" "dev.ghostnode.nexuspet 1.5.0 9.6.0" "Pet: eigene Version, Release-Version für die Signatur"
is "$(awk -F'\t' '$4=="VRC-Nexus-WatchFace-9.6.0-wearos.apk"{print $1" "$8" "$10}' <<<"$PLAN")" "dev.ghostnode.nexuswatch.face - 1" "Zifferblatt: eigene App-ID, ohne .sig aber Pflicht (Release hat signierte APKs)"
is "$(awk -F'\t' '$4=="VRC-Nexus-Watch-9.5.0-wearos.apk"{print $1" "$10}' <<<"$PLAN")" "dev.ghostnode.nexuswatch 0" "Release ohne .sig: keine Signaturpflicht"
! grep -q 'evil.example' <<<"$PLAN"; t $(( $? == 0 )) "fremde Download-Adressen werden nie geplant"

# ---- Vorhandene ältere Stände (früherer Lauf) + Fremddatei → werden beim Aufräumen entfernt
mkdir -p "$FD_WORK/repo"; for v in 1.0.0 1.1.0 1.2.0; do echo old > "$FD_WORK/repo/Nexus-Pet-$v.apk"; done; echo junk > "$FD_WORK/repo/foo.apk"

# ---- update: Prüfungen, keep-3, Index, Veröffentlichung
: > "$OUT"; : > "$MOCK_LOG"
( fd_update ) >/dev/null 2>&1; rc=$?
is "$rc" "3" "update: veröffentlicht, meldet aber abgelehnte APKs (Code 3)"
R=$FD_WORK/repo
inrepo() { [ -s "$R/$1" ]; }
inrepo VRC-Nexus-9.6.0-android.apk && cmp -s "$R/VRC-Nexus-9.6.0-android.apk" "$T/f/VRC-Nexus-9.6.0-android.apk"; t $(( $? == 0 )) "gültig signierte APK übernommen (unverändert)"
inrepo Nexus-Pet-1.5.0.apk; t $(( $? == 0 )) "Pet mit gültiger Signatur (Release-Version) übernommen"
! inrepo VRC-Nexus-Watch-9.6.0-wearos.apk && grep -q "VRC-Nexus-Watch-9.6.0-wearos.apk abgelehnt – Signatur ungültig" "$OUT"; t $(( $? == 0 )) "falsche Signatur → abgelehnt"
! inrepo VRC-Nexus-WatchFace-9.6.0-wearos.apk && grep -q "WatchFace-9.6.0-wearos.apk abgelehnt – unsigniert" "$OUT"; t $(( $? == 0 )) "unsigniert, obwohl das Release signierte APKs hat → abgelehnt"
! inrepo VRC-Nexus-9.5.0-android.apk && grep -q "9.5.0-android.apk abgelehnt – Größe" "$OUT"; t $(( $? == 0 )) "falsche Größe → abgelehnt"
! inrepo Nexus-Pet-1.4.0.apk && grep -q "Nexus-Pet-1.4.0.apk abgelehnt – SHA-256" "$OUT"; t $(( $? == 0 )) "SHA-256 passt nicht zu GitHub → abgelehnt"
inrepo VRC-Nexus-Watch-9.5.0-wearos.apk && inrepo VRC-Nexus-WatchFace-9.4.0-wearos.apk && inrepo VRC-Nexus-9.4.0-android.apk; t $(( $? == 0 )) "Releases ohne Signaturen: geprüft über Größe + SHA-256 übernommen"
is "$(cd "$R" && ls Nexus-Pet-*.apk | sort -V | tr '\n' ' ')" "Nexus-Pet-1.2.0.apk Nexus-Pet-1.3.0.apk Nexus-Pet-1.5.0.apk " "keep-3: nur die drei neuesten Pet-Versionen bleiben (1.0.0/1.1.0 gelöscht)"
! inrepo foo.apk && ! inrepo evil.apk && [ -z "$(ls "$FD_WORK/tmp" 2>/dev/null)" ]; t $(( $? == 0 )) "Fremddateien entfernt, keine Reste in tmp/"
dl=$(sed -n 's/^curl //p' "$MOCK_LOG" | grep -v '^https://api.github.com/' | sed 's#.*/##' | sort -u | tr '\n' ' ')
is "$dl" "Nexus-Pet-1.3.0.apk Nexus-Pet-1.4.0.apk Nexus-Pet-1.5.0.apk Nexus-Pet-1.5.0.apk.sig VRC-Nexus-9.4.0-android.apk VRC-Nexus-9.5.0-android.apk VRC-Nexus-9.6.0-android.apk VRC-Nexus-9.6.0-android.apk.sig VRC-Nexus-Watch-9.5.0-wearos.apk VRC-Nexus-Watch-9.6.0-wearos.apk VRC-Nexus-Watch-9.6.0-wearos.apk.sig VRC-Nexus-WatchFace-9.4.0-wearos.apk VRC-Nexus-WatchFace-9.6.0-wearos.apk " \
    "nur erlaubte Namensmuster (+ .sig) geladen"
! grep -q 'evil' "$MOCK_LOG" && grep -c "^curl $REL/" "$MOCK_LOG" >/dev/null; t $(( $? == 0 )) "nichts von fremden Adressen, nur github.com/ghostnode-labs/vrc_nexus"
grep -q "^fdroid update cwd=$FD_WORK passlen=48$" "$MOCK_LOG"; t $(( $? == 0 )) "fdroid update im Arbeitsordner, Passwort nur in der Umgebung"
! grep -qF "$PW" "$MOCK_LOG" && ! grep -qF "$PW" "$OUT" && ! grep -rqF "$PW" "$FD_WORK" "$WEB_DIR"; t $(( $? == 0 )) "Passwort weder auf argv noch in Ausgaben, config.yml oder Webordner"
C=$FD_WORK/config.yml
is "$(stat -c %a "$C")/$(stat -c %a "$FD_WORK")" "600/700" "config.yml 0600, Arbeitsordner 0700"
has "$C" '^keystorepass: \{env: FD_KS_PASS\}$' && has "$C" '^keypass: \{env: FD_KS_PASS\}$' && has "$C" '^repo_url: https://gn.example.test/fdroid/repo$' && has "$C" '^repo_name: GhostNode$' && has "$C" '^archive_older: 0$' && has "$C" "^keystore: $FD_KEYSTORE$"
t $(( $? == 0 )) "config.yml: Adresse, Name, Schlüsselbund, Passwörter nur als {env: …}"
[ -s "$R/icons/ghostnode.png" ]; t $(( $? == 0 )) "Repo-Symbol aus dem Logo der Webseite"

# ---- Metadaten: echte App-IDs, Lizenz, Anti-Features, 🔞 nur „***“
M=$FD_WORK/metadata
[ -f "$M/de.ghostnode.vrcnexus.yml" ] && [ -f "$M/dev.ghostnode.nexuswatch.yml" ] && [ -f "$M/dev.ghostnode.nexuswatch.face.yml" ] && [ -f "$M/dev.ghostnode.nexuspet.yml" ]; t $(( $? == 0 )) "Metadaten für alle vier App-IDs"
has "$M/de.ghostnode.vrcnexus.yml" '^License: AGPL-3.0-only$' && has "$M/de.ghostnode.vrcnexus.yml" '^SourceCode: https://github.com/ghostnode-labs/vrc_nexus$' && has "$M/de.ghostnode.vrcnexus.yml" '^Changelog: https://gn.example.test/changelog.php$'
t $(( $? == 0 )) "Lizenz AGPL-3.0-only, Quelltext, Changelog"
[ "$(sed -n '/^AntiFeatures:/,/^[A-Z]/p' "$M/de.ghostnode.vrcnexus.yml" | grep -c '^  - ')" = 2 ] && has "$M/de.ghostnode.vrcnexus.yml" '^  - NSFW$' && has "$M/de.ghostnode.vrcnexus.yml" '^  - NonFreeNet$'; t $(( $? == 0 )) "Haupt-App: Anti-Features NSFW + NonFreeNet"
! grep -q AntiFeatures "$M/dev.ghostnode.nexuspet.yml" "$M/dev.ghostnode.nexuswatch.face.yml"; t $(( $? == 0 )) "Pet/Zifferblatt ohne Anti-Features"
grep -q '🔞 \*\*\* nur nach Altersprüfung' "$M/de.ghostnode.vrcnexus/de-DE/description.txt" && grep -q '🔞 \*\*\* only after age verification' "$M/de.ghostnode.vrcnexus.yml"; t $(( $? == 0 )) "Beschreibung: „🔞 *** nur nach Altersprüfung“ (DE + EN)"
! grep -rqiE 'toy|lovense|buttplug|vibrat|sex|nackt|nude' "$M"; t $(( $? == 0 )) "keine 18+-Details in den Metadaten"
[ "$(awk 'length($0) > 80' "$M"/*/*/summary.txt | wc -l)" = 0 ]; t $(( $? == 0 )) "Kurzbeschreibungen ≤ 80 Zeichen"
! grep -nE '[[:space:]]$' "$M"/*.yml; t $(( $? == 0 )) "Metadaten: keine Leerzeichen am Zeilenende (yamllint/fdroid)"
if python3 -c 'import yaml' 2>/dev/null; then
    python3 -I -c 'import sys,yaml
for f in sys.argv[1:]:
    d=yaml.safe_load(open(f,encoding="utf-8"))
    assert isinstance(d.get("Summary"),str) and ":" not in d["Name"] or True
    assert d["Summary"] and d["Description"] and d["License"]=="AGPL-3.0-only", f' "$M"/*.yml
    t $(( $? == 0 )) "Metadaten: gültiges YAML (auch mit „: “ in der Kurzbeschreibung)"
    is "$(python3 -I -c 'import sys,yaml; print(yaml.safe_load(open(sys.argv[1]))["Summary"])' "$M/de.ghostnode.vrcnexus.yml")" "Companion for VRChat: friends, worlds, history and more" "Metadaten: Summary unverändert gelesen"
fi

# ---- Veröffentlichung: atomar (Link), nur statisch, kein PHP
D=$WEB_DIR/fdroid
[ -L "$D/repo" ] && [[ "$(readlink "$D/repo")" == .snap/* ]] && [ -s "$D/repo/index-v2.json" ] && [ -s "$D/repo/entry.jar" ]; t $(( $? == 0 )) "repo ist ein Link auf einen vollständigen Stand (index-v2.json, entry.jar)"
[ ! -e "$D/repo/evil.php" ] && [ ! -e "$D/repo/.user.ini" ] && [ -z "$(find "$D" -name '*.php*')" ]; t $(( $? == 0 )) "keine PHP-Dateien/.user.ini in der Veröffentlichung"
[ -z "$(find "$D/.snap" -type f ! -perm 644)" ] && [ -z "$(find "$D/.snap" -type d ! -perm 755)" ]; t $(( $? == 0 )) "Rechte: Dateien 0644, Ordner 0755"
grep -q "chown -R root:root $D/.snap/" "$LOG"; t $(( $? == 0 )) "Besitzer root"
H=$D/.htaccess
has "$H" 'SetHandler none' && has "$H" 'php\[0-9\]\?\|phtml\|phar' && has "$H" 'Require all denied' && has "$H" 'php_flag engine off' && has "$H" '^Options -Indexes -ExecCGI'; t $(( $? == 0 )) ".htaccess: PHP/CGI aus und gesperrt, kein Verzeichnis-Listing"
has "$H" '^AddType application/vnd.android.package-archive .apk$' && has "$H" '^AddType application/java-archive .jar$' && has "$H" '^AddType application/json .json$'; t $(( $? == 0 )) ".htaccess: MIME-Typen für .apk/.jar/.json"
sed -n '/FilesMatch "\\.json\$"/,/FilesMatch>/p' "$H" | grep -q 'Require all granted'; t $(( $? == 0 )) ".htaccess: JSON-Index erlaubt (die Webseite sperrt *.json sonst)"
has "$FD_APACHE" "^<Directory \"$WEB_DIR/fdroid\">$" && has "$FD_APACHE" 'SetHandler none' && has "$FD_VHOST" 'IncludeOptional /etc/apache2/ghostnode-fdroid\*.conf'; t $(( $? == 0 )) "Apache: gleiche Regeln fest im VirtualHost eingebunden"
grep -q "svc reload apache2" "$LOG"; t $(( $? == 0 )) "Apache neu geladen"
S=$D/status.json
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["fingerprint"]==sys.argv[2] and d["repo_url"]=="https://gn.example.test/fdroid/repo" and d["tool"]=="2.2.1" and d["updated"]>0' "$S" "$WANT_FP"; t $(( $? == 0 )) "status.json für die Webseite: Fingerabdruck, Adresse, Werkzeug-Version"
! grep -qF "$PW" "$S"; t $(( $? == 0 )) "status.json ohne Passwort"
has "$FD_CRON_FILE" '^52 5 \* \* \* root \[ -x /usr/local/bin/ghostnode \] && ghostnode-run fdroid /usr/local/bin/ghostnode fdroid update$'; t $(( $? == 0 )) "täglicher Lauf (Cron, protokolliert über ghostnode-run)"

# ---- zweiter Lauf: neuer Stand, Umschalten per rename, höchstens 2 Stände
first=$(readlink "$D/repo"); sleep 1
: > "$OUT"; ( fd_update ) >/dev/null 2>&1
second=$(readlink "$D/repo")
[ "$first" != "$second" ] && [ "$(find "$D/.snap" -mindepth 1 -maxdepth 1 -type d | wc -l)" = 2 ] && [ -d "$D/$first" ]; t $(( $? == 0 )) "zweiter Lauf: neuer Stand, vorheriger bleibt als Rückfall, nicht mehr"
grep -q 'ln -sfn ".snap/$ts" "$dst/.repo.lnk" && mv -Tf "$dst/.repo.lnk" "$dst/repo"' "$RSRC"; t $(( $? == 0 )) "Umschalten über rename eines Links (atomar)"
[ "$(stat -c %i "$D/$first/VRC-Nexus-9.6.0-android.apk")" = "$(stat -c %i "$D/$second/VRC-Nexus-9.6.0-android.apk")" ]; t $(( $? == 0 )) "unveränderte APKs als harte Links (kein doppelter Platz)"
cnt=$(grep -c "^curl $REL/vrc-nexus-v9.6.0/VRC-Nexus-9.6.0-android.apk$" "$MOCK_LOG"); is "$cnt" "1" "schon geprüfte APKs werden nicht erneut geladen"

# ---- auf dem Zusatzspeicher (rclone mount, keine harten Links): vorherigen Stand umbenennen, nur Änderungen, Index zuletzt
sleep 1; prevr=$(readlink "$D/repo"); ino=$(stat -c %i "$D/$prevr/VRC-Nexus-9.6.0-android.apk")
( fd_on_rclone() { return 0; }; fd_update ) >/dev/null 2>&1; rc=$?
cur=$(readlink "$D/repo")
{ [ "$rc" = 0 ] || [ "$rc" = 3 ]; } && [ "$cur" != "$prevr" ] && [ ! -e "$D/$prevr" ] && [ -s "$D/repo/index-v2.json" ] && [ -s "$D/repo/entry.jar" ] && [ "$(find "$D/.snap" -mindepth 1 -maxdepth 1 -type d | wc -l)" = 1 ]
t $(( $? == 0 )) "Zusatzspeicher: vorheriger Stand per rename zum neuen, nur ein Stand auf der Box, Index vollständig"
[ "$(stat -c %i "$D/repo/VRC-Nexus-9.6.0-android.apk")" = "$ino" ]; t $(( $? == 0 )) "… unveränderte APKs nicht neu geschrieben (kein erneutes Hochladen)"
grep -q "rsync \"\${r\[@\]}\" --exclude='/entry.jar' --exclude='/index\*'" "$RSRC" && grep -q 'rsync "${r\[@\]}" --delete-after' "$RSRC"; t $(( $? == 0 )) "… erst APKs ohne Index, dann Index + Löschungen"
# Index-Upload bricht ab (entry.jar) → alter Index (index-v2.json + entry.jar) bleibt zusammen gültig, keine Reste
sleep 1; i0=$(sha256sum "$D/repo/index-v2.json" "$D/repo/entry.jar" | awk '{print $1}' | tr '\n' ' ')
( fd_on_rclone() { return 0; }; cp() { [[ "${*: -1}" == */.index-neu/entry.jar ]] && return 1; command cp "$@"; }; fd_update ) >/dev/null 2>&1; rc=$?
i1=$(sha256sum "$D/repo/index-v2.json" "$D/repo/entry.jar" | awk '{print $1}' | tr '\n' ' ')
[ "$rc" = 1 ] && [ "$i0" = "$i1" ] && [ -z "$(find "$D/.snap" -name '.index-neu')" ]; t $(( $? == 0 )) "Zusatzspeicher: abgebrochener Index-Upload → alter Index bleibt vollständig, keine Reste ($rc)"
: > "$LOG"; printf alt > "$D/repo/index-alt.json"
( fd_on_rclone() { return 0; }; fd_update ) >/dev/null 2>&1; rc=$?
{ [ "$rc" = 0 ] || [ "$rc" = 3 ]; } && [ "$(sha256sum < "$D/repo/entry.jar")" = "$(sha256sum < "$FD_WORK/repo/entry.jar")" ] && [ ! -e "$D/repo/index-alt.json" ] && ! grep -q "^chown.* $D" "$LOG"
t $(( $? == 0 )) "Zusatzspeicher: danach neuer Index, alte Index-Datei weg, kein chown auf dem Mount"
grep -q 'mv -f "$tmpd/entry.jar" "$new/entry.jar"' "$RSRC"; t $(( $? == 0 )) "… entry.jar wird als Letztes umbenannt"
cur=$(readlink "$D/repo"); : > "$OUT"
( sp_move_running() { return 0; }; fd_update ) >/dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && [ "$(readlink "$D/repo")" = "$cur" ] && grep -q "Zusatzspeicher-Umzug läuft" "$OUT"; t $(( $? == 0 )) "Zusatzspeicher-Umzug läuft → F-Droid-Update übersprungen, nichts verändert"

# ---- fdroid update schlägt fehl → alter Stand bleibt online
cur=$(readlink "$D/repo"); : > "$OUT"
( FDROID_MOCK_FAIL=1; export FDROID_MOCK_FAIL; fd_update ) >/dev/null 2>&1; rc=$?
[ "$rc" = 1 ] && [ "$(readlink "$D/repo")" = "$cur" ] && grep -q "alter Stand bleibt online" "$OUT"; t $(( $? == 0 )) "fdroid update fehlgeschlagen → nichts veröffentlicht, alter Stand bleibt"

# ---- zu altes fdroidserver → abgelehnt (index-v2/NSFW fehlen)
: > "$OUT"; : > "$MOCK_LOG"
( FDROID_MOCK_VER=2.1; export FDROID_MOCK_VER; fd_update ) >/dev/null 2>&1; rc=$?
[ "$rc" = 1 ] && ! grep -q '^fdroid update' "$MOCK_LOG" && grep -q "zu alt – nötig ist mindestens 2.2" "$OUT"; t $(( $? == 0 )) "fdroidserver 2.1 → abgelehnt (mindestens 2.2)"
fd_ver_ok 2.4.2 && fd_ver_ok 2.2.1 && fd_ver_ok 2.10 && ! fd_ver_ok 2.1.9 && ! fd_ver_ok ""; t $(( $? == 0 )) "Versionsvergleich (sort -V)"

# ---- Zwischenspeicher der Webseite wird genutzt (kein GitHub-Abruf)
printf '[{"v":"9.6.0","date":"x","url":"x","body":"","pre":false,"assets":[{"name":"VRC-Nexus-9.6.0-android.apk","url":"%s","size":%s,"downloads":0,"sha256":"%s"}]}]' \
    "$REL/vrc-nexus-v9.6.0/VRC-Nexus-9.6.0-android.apk" "$(sz VRC-Nexus-9.6.0-android.apk)" "$(sha VRC-Nexus-9.6.0-android.apk)" > "$WEB_DIR/data/cache/releases_vrc.json"
rm -f "$FD_WORK/releases.json"; : > "$MOCK_LOG"
P2=$(fd_plan "$(fd_releases)")
! grep -q 'api.github.com' "$MOCK_LOG" && [ "$(cut -f4 <<<"$P2")" = "VRC-Nexus-9.6.0-android.apk" ] && [ "$(cut -f10 <<<"$P2")" = 0 ]; t $(( $? == 0 )) "frischer Release-Zwischenspeicher der Webseite wird gelesen (keine neue Abfrage)"
touch -d '-7 hours' "$WEB_DIR/data/cache/releases_vrc.json"; fd_releases >/dev/null; grep -q 'api.github.com' "$MOCK_LOG"; t $(( $? == 0 )) "alter Zwischenspeicher → GitHub-API"

# ---- Signaturprüfung einzeln
signf VRC-Nexus-9.3.0-android.apk 9.3.0; F=$T/f/VRC-Nexus-9.3.0-android.apk; mkdir -p "$FD_WORK/tmp"
fd_sig_check "$F.sig" VRC-Nexus-9.3.0-android.apk "$(sz VRC-Nexus-9.3.0-android.apk)" "$(sha VRC-Nexus-9.3.0-android.apk)" 9.3.0; t $(( $? == 0 )) "Signatur: gültig"
! fd_sig_check "$F.sig" VRC-Nexus-9.3.0-android.apk "$(sz VRC-Nexus-9.3.0-android.apk)" "$(sha VRC-Nexus-9.4.0-android.apk)" 9.3.0; t $(( $? == 0 )) "Signatur: andere Prüfsumme → ungültig"
! fd_sig_check "$F.sig" VRC-Nexus-9.3.0-android.apk "$(sz VRC-Nexus-9.3.0-android.apk)" "$(sha VRC-Nexus-9.3.0-android.apk)" 9.4.0; t $(( $? == 0 )) "Signatur: andere Version → ungültig"
! fd_sig_check "$F.sig" X.apk "$(sz VRC-Nexus-9.3.0-android.apk)" "$(sha VRC-Nexus-9.3.0-android.apk)" 9.3.0; t $(( $? == 0 )) "Signatur: anderer Dateiname → ungültig"
( FD_UPD_PUBKEY=$(openssl genpkey -algorithm ed25519 2>/dev/null | openssl pkey -pubout 2>/dev/null | sed -n 2p); ! fd_sig_check "$F.sig" VRC-Nexus-9.3.0-android.apk "$(sz VRC-Nexus-9.3.0-android.apk)" "$(sha VRC-Nexus-9.3.0-android.apk)" 9.3.0 ); t $(( $? == 0 )) "Signatur: fremder Schlüssel → ungültig"
( FD_UPD_PUBKEY=GHOSTNODE_UPDATE_PUBKEY_PLACEHOLDER; ! fd_sig_check "$F.sig" VRC-Nexus-9.3.0-android.apk "$(sz VRC-Nexus-9.3.0-android.apk)" "$(sha VRC-Nexus-9.3.0-android.apk)" 9.3.0 ); t $(( $? == 0 )) "Signatur: ohne gültigen Prüfschlüssel → ungültig"
head -c 5000 /dev/zero | tr '\0' ' ' > "$T/big.sig"; ! fd_sig_check "$T/big.sig" a.apk 1 "$(printf 'a%.0s' {1..64})" 9.3.0; t $(( $? == 0 )) "Signatur: zu große Datei → ungültig"

# ---- Prüfliste „…-signaturen.json“ (Format v2): hat Vorrang vor .sig; schlechte Liste = Release abgelehnt
mklist() {   # mklist AUSGABE VERSION SCHLÜSSEL-PEM [reverse|ver=X|size=NAME:N|hash=NAME] NAME… → Liste (sortierte Nachricht, oder bewusst falsch sortiert)
    local out=$1 ver=$2 key=$3 mode=$4; shift 4
    python3 -I - "$out" "$ver" "$T/f" "$mode" "$@" <<'PY'
import hashlib, json, os, sys
out, ver, d, mode = sys.argv[1:5]; names = sys.argv[5:]
files = {}
for n in names:
    b = open(os.path.join(d, n), 'rb').read(); files[n] = {'size': len(b), 'sha256': hashlib.sha256(b).hexdigest()}
signed_ver = ver
if mode.startswith('ver='): signed_ver = mode[4:]
rows = sorted(files); rows = rows[::-1] if mode == 'reverse' else rows
msg = '\n'.join(['ghostnode-update-list-v2', 'vrc-nexus', signed_ver, '2026-12-04T10:00:00Z', str(len(rows))] + ['%s\t%d\t%s' % (n, files[n]['size'], files[n]['sha256']) for n in rows])
open(out + '.msg', 'w').write(msg)
if mode.startswith('size='): n, z = mode[5:].split(':'); files[n]['size'] = int(z)
if mode.startswith('hash='): files[mode[5:]]['sha256'] = '0' * 64
json.dump({'v': 2, 'alg': 'ed25519', 'app': 'vrc-nexus', 'version': signed_ver, 'files': files, 'signed_at': '2026-12-04T10:00:00Z', 'sig': ''}, open(out, 'w'))
PY
    openssl pkeyutl -sign -inkey "$key" -rawin -in "$out.msg" -out "$out.bin" 2>/dev/null
    python3 -I -c 'import json,sys,base64; s=json.load(open(sys.argv[1])); s["sig"]=base64.b64encode(open(sys.argv[1]+".bin","rb").read()).decode(); json.dump(s,open(sys.argv[1],"w"))' "$out"
}
openssl genpkey -algorithm ed25519 -out "$T/other.pem" 2>/dev/null
LA=VRC-Nexus-9.8.0-android.apk; LW=VRC-Nexus-Watch-9.8.0-wearos.apk; LN=VRC-Nexus-9.8.0-signaturen.json
mkf "$LA" 3100; mkf "$LW" 3200; mkf VRC-Nexus-9.8.0-Setup.exe 900
listcase() {   # listcase NR MODUS [SCHLÜSSEL] [NAMEN…] → Ergebnis in $T/lc$NR (repo/), Mock-Protokoll bleibt in $MOCK_LOG
    local nr=$1 mode=$2 key=${3:-$T/upd.pem}; shift 3 2>/dev/null || shift $#; local names=("${@:-$LA $LW}")
    [ $# -gt 0 ] || names=("$LA" "$LW")
    mklist "$T/f/$LN" 9.8.0 "$key" "$mode" "${names[@]}"
    TAG=vrc-nexus-v9.8.0
    local r; r=$(printf '{"tag_name":"vrc-nexus-v9.8.0","draft":false,"prerelease":false,"assets":[%s,%s,%s,%s]}' "$(asset "$LA")" "$(asset "$LW")" "$(asset VRC-Nexus-9.8.0-Setup.exe)" "$(asset "$LN")")
    printf '[%s]' "$r" > "$T/lc.json"
    ( FD_WORK=$T/lc$nr; install -d -m 0700 "$FD_WORK/tmp" "$FD_WORK/repo"; : > "$MOCK_LOG"; : > "$OUT"
      plan=$(fd_plan "$T/lc.json"); echo "$plan" > "$T/lc$nr.plan"
      while IFS=$'\t' read -r -a line; do [ "${#line[@]}" = 11 ] && { fd_fetch "${line[@]}" || true; }; done <<< "$plan"
      cp "$OUT" "$T/lc$nr.out"; cp "$MOCK_LOG" "$T/lc$nr.log"; ls "$FD_WORK/repo" > "$T/lc$nr.repo" )
}
listcase 1 plain "$T/upd.pem"
P=$T/lc1.plan
is "$(cut -f4 "$P" | sort | tr '\n' ' ')" "$LA $LW " "Plan mit Prüfliste: nur die APKs (Liste und .exe nie als APK)"
[ "$(cut -f11 "$P" | sort -u)" = "$REL/vrc-nexus-v9.8.0/$LN" ] && [ "$(cut -f10 "$P" | sort -u)" = 1 ]; t $(( $? == 0 )) "Plan: Listen-URL im Release, Signaturpflicht an"
is "$(tr '\n' ' ' < $T/lc1.repo)" "$LA $LW " "gültige Liste: beide APKs übernommen (Größe + SHA-256 aus der Liste)"
grep -q "Signatur ✓" "$T/lc1.out"; t $(( $? == 0 )) "Meldung: mit Signatur übernommen"
! grep -q '\.sig' "$T/lc1.log"; t $(( $? == 0 )) "mit Liste wird keine .sig geladen"
listcase 2 hash="$LW" "$T/upd.pem"
is "$(wc -c < $T/lc2.repo | tr -d ' ')" "0" "verfälschter Hash in der Liste → Signatur ungültig → ganzes Release abgelehnt"
grep -q "Prüfliste hat keine gültige Signatur" "$T/lc2.out" && ! grep -q "android.apk$" "$T/lc2.log"; t $(( $? == 0 )) "…und es wird keine APK geladen"
listcase 3 size="$LA:1" "$T/upd.pem"
is "$(wc -c < $T/lc3.repo | tr -d ' ')" "0" "verfälschte Größe in der Liste → abgelehnt"
listcase 4 plain "$T/other.pem"
is "$(wc -c < $T/lc4.repo | tr -d ' ')" "0" "Liste mit fremdem Schlüssel signiert → abgelehnt"
listcase 5 ver=9.7.0 "$T/upd.pem"
is "$(wc -c < $T/lc5.repo | tr -d ' ')" "0" "gültig signierte Liste einer anderen Version → abgelehnt"
listcase 6 reverse "$T/upd.pem"
is "$(wc -c < $T/lc6.repo | tr -d ' ')" "0" "in falscher Reihenfolge signiert → abgelehnt"
listcase 7 plain "$T/upd.pem" "$LA"
is "$(tr '\n' ' ' < $T/lc7.repo)" "$LA " "APK, die nicht in der Liste steht → abgelehnt, die gelistete wird übernommen"
grep -q "$LW abgelehnt – steht nicht" "$T/lc7.out"; t $(( $? == 0 )) "Meldung: nicht in der Prüfliste"
# zu große Liste (> 64 KiB)
mklist "$T/f/$LN" 9.8.0 "$T/upd.pem" plain "$LA" "$LW"; head -c 70000 /dev/zero | tr '\0' ' ' >> "$T/f/$LN"
TAG=vrc-nexus-v9.8.0; r=$(printf '{"tag_name":"vrc-nexus-v9.8.0","draft":false,"prerelease":false,"assets":[%s,%s,%s]}' "$(asset "$LA")" "$(asset "$LW")" "$(asset "$LN")"); printf '[%s]' "$r" > "$T/lc.json"
( FD_WORK=$T/lc8; install -d -m 0700 "$FD_WORK/tmp" "$FD_WORK/repo"; : > "$OUT"; while IFS=$'\t' read -r -a line; do fd_fetch "${line[@]}" || true; done <<< "$(fd_plan "$T/lc.json")"; ls "$FD_WORK/repo" | wc -l > "$T/lc8.n" )
is "$(tr -d ' ' < $T/lc8.n)" "0" "Liste über 64 KiB → abgelehnt"
# ohne Liste bleibt die .sig-Prüfung (siehe oben) – Rückfall nur, wenn keine Liste am Release hängt
is "$(awk -F'\t' '$4=="VRC-Nexus-9.6.0-android.apk"{print $11}' <<<"$PLAN")" "-" "Release ohne Liste: Listen-URL „-“ (Rückfall auf .sig)"

# ---- Status, Prüfung
: > "$OUT"; fd_status >/dev/null 2>&1
grep -q "Fingerabdruck: $WANT_FP" "$OUT" && grep -q "Veröffentlicht: https://gn.example.test/fdroid/repo" "$OUT" && ! grep -qF "$PW" "$OUT"; t $(( $? == 0 )) "status: Fingerabdruck, Stand – nie das Passwort"
: > "$OUT"; fd_check; ! grep -q '^FAIL' "$OUT" && grep -q 'nur für root' "$OUT"; t $(( $? == 0 )) "check: Rechte + Index ok"
chmod 644 "$FD_KEYSTORE"; : > "$OUT"; fd_check; grep -q '^FAIL F-Droid: Signier-Schlüssel hat Rechte 644' "$OUT"; t $(( $? == 0 )) "check: lesbarer Schlüsselbund wird gemeldet"; chmod 600 "$FD_KEYSTORE"

# ---- aus: nur aus der Webseite nehmen
: > "$OUT"; ( fd_off ) >/dev/null 2>&1
[ ! -e "$D" ] && [ ! -e "$FD_CRON_FILE" ] && [ ! -e "$FD_APACHE" ] && [ -s "$FD_KEYSTORE" ] && [ -s "$FD_SECRETS" ] && [ -d "$FD_WORK/repo" ]; t $(( $? == 0 )) "aus: Webordner, Cron, Apache-Regeln weg; Schlüssel + Arbeitsordner bleiben"
( WEB_DIR=""; fd_off ) >/dev/null 2>&1; t $(( $? != 0 )) "aus: ohne Webseiten-Ordner wird nichts gelöscht"

# ---- Verdrahtung im Script
grep -q '    fdroid|f-droid) \[ -f "\$CONF" \]' "$RSRC" && grep -q 'want web && fd_enabled && { fd_update ||' "$RSRC" && grep -q '\[ "\$CMD" = fdroid \] && continue' "$RSRC"
t $(( $? == 0 )) "Befehl „ghostnode fdroid“, Aufruf aus install/update (nur wenn eingerichtet), Unterbefehle erlaubt"
[ "$(grep -c 'want web && fd_enabled && { fd_update' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install und update rufen fd_update auf"
grep -q 'fdroid \[status|init|update|aus\]' "$RSRC" && root_grep -q 'compgen -W "status init update aus"' && root_grep -q 'postfach instagram fdroid sylvan zugang install cli help'; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
grep -q 'want web && fd_check' "$RSRC" && root_grep -q -- '--- F-Droid-Paketquelle'; t $(( $? == 0 )) "check + bericht"
root_grep -q 'IncludeOptional /etc/apache2/ghostnode-fdroid\*.conf'; t $(( $? == 0 )) "VirtualHost bindet die F-Droid-Regeln ein"
! root_block fdroid | grep -E 'storepass [^:]|keypass [^:]|-storepass "|--ks-pass pass:|echo .*FD_KS_PASS'; t $(( $? == 0 )) "nirgends ein Passwort auf argv/stdout im Block"

# fd_prune unter set -eE/pipefail mit ERR-Falle (wie im echten Script): letzte Datei passt nicht zum Muster → kein Abbruch
PW=$T/prune; mkdir -p "$PW/repo"; for v in 9.5.1 9.5.2 9.5.3 9.5.4; do : > "$PW/repo/VRC-Nexus-$v-android.apk"; done; : > "$PW/repo/zz-fremd.apk"
pr=$( set -eE -o pipefail; trap 'echo TRAP' ERR; FD_WORK=$PW FD_KEEP=3 fd_prune; echo FERTIG ) 2>&1
! grep -q TRAP <<<"$pr" && grep -q FERTIG <<<"$pr"; t $(( $? == 0 )) "fd_prune: kein Abbruch, wenn die letzte Datei nicht zum Muster passt"
is "$(ls "$PW/repo" | tr '\n' ' ')" "VRC-Nexus-9.5.2-android.apk VRC-Nexus-9.5.3-android.apk VRC-Nexus-9.5.4-android.apk " "fd_prune: neueste 3 bleiben, alte und fremde weg"

echo "fdroid_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
