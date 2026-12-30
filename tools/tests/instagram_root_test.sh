#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die optionale Instagram-Brücke in server/ghostnode-root.sh (Block „gn-instagram“) – nur mit Mocks:
# ssh-keygen und ssh sind Platzhalter (ssh führt git-upload-pack auf einem Wegwerf-Repo aus), kein Netz, kein GitHub, keine echten Schlüssel.
# Aufruf: bash tools/tests/instagram_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Blöcke herauslösen (gn-sec94 für gn_git_update, save_kv), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/none; UPDATE_GNUPG=$T/gpg-check
eval "$(root_func save_kv)"
eval "$(root_block sec94)"
UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/none; UPDATE_GNUPG=$T/gpg-check
IG_REPO=git@github.com:$T/up; IG_SRC=$T/opt/src/instagramm-bridge; IG_CRON_FILE=$T/cron.d/ghostnode-instagram; mkdir -p "$T/cron.d"
eval "$(root_block instagram)"
declare -F ig_key ig_fetch ig_install_web ig_update ig_off ig_status ig_zugang ig_known_hosts_write ig_ssh_cmd cmd_instagram >/dev/null; t $(( $? == 0 )) "gn-instagram-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
chown() { echo "chown $*" >> "$LOG"; }
install_quiet() { return 1; }
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR"
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
# keine Git-Einstellungen der Umgebung (z. B. url.…insteadOf, das git@github.com auf https umbiegt)
for v in $(env | sed -n 's/^\(GIT_CONFIG_\(COUNT\|KEY_[0-9]*\|VALUE_[0-9]*\|PARAMETERS\)\)=.*/\1/p'); do unset "$v"; done
G() { git -c user.name=t -c user.email=test@example.invalid -c commit.gpgsign=false "$@"; }

# ---- Platzhalter: ssh-keygen (legt Testschlüssel an) und ssh (protokolliert, führt den Git-Befehl lokal aus)
mkdir -p "$T/bin"
cat > "$T/bin/ssh-keygen" <<'MOCK'
#!/bin/bash
echo "ssh-keygen $*" >> "$MOCK_LOG"
f=; l=0; while [ $# -gt 0 ]; do case "$1" in -f) f=$2; shift 2 ;; -l) l=1; shift ;; -lf) l=1; shift 2 ;; *) shift ;; esac; done
if [ "$l" = 1 ]; then echo "256 SHA256:testfingerprint comment (ED25519)"; exit 0; fi
[ -n "$f" ] || exit 1
printf -- '-----BEGIN OPENSSH PRIVATE KEY-----\nPRIVATE-TEST-KEY-MATERIAL-DO-NOT-PRINT\n-----END OPENSSH PRIVATE KEY-----\n' > "$f"
echo "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITESTPUBLICKEYxxxxxxxxxxxxxxxxxxxxxxxxxxxx ghostnode-deploy-instagramm-bridge@test" > "$f.pub"
MOCK
cat > "$T/bin/ssh" <<'MOCK'
#!/bin/bash
echo "ssh $*" >> "$MOCK_LOG"
for a in "$@"; do case "$a" in StrictHostKeyChecking=no|StrictHostKeyChecking=accept-new) exit 255 ;; esac; done
eval "exec ${!#}"
MOCK
chmod +x "$T/bin/"*; export PATH="$T/bin:$PATH" MOCK_LOG=$T/mock.log; : > "$MOCK_LOG"

# ---- GitHubs Host-Schlüssel: fest, Fingerabdrücke wie veröffentlicht
ig_known_hosts_write; rc=$?
fp() { awk '{print $3}' | base64 -d | openssl dgst -sha256 -binary | base64 | tr -d '='; }
is "$rc/$(wc -l < "$IG_KNOWN_HOSTS" | tr -d ' ')/$(stat -c %a "$IG_KNOWN_HOSTS")/$(stat -c %a "$IG_DEPLOY_DIR")" "0/3/644/700" "known_hosts: drei Schlüssel, Datei 0644, Ordner 0700"
is "$(grep ' ssh-ed25519 ' "$IG_KNOWN_HOSTS" | fp)" "+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU" "known_hosts: Ed25519-Fingerabdruck = GitHub-Doku"
is "$(grep ' ecdsa-sha2-nistp256 ' "$IG_KNOWN_HOSTS" | fp)" "p2QAMXNIC1TJYWeIOttrVc98/R1BUFWu3/LiyKgUfQM" "known_hosts: ECDSA-Fingerabdruck = GitHub-Doku"
is "$(grep ' ssh-rsa ' "$IG_KNOWN_HOSTS" | fp)" "uNiVztksCsDhcc0u9e8BujQXVUpKZIDTMczCvj3tD2s" "known_hosts: RSA-Fingerabdruck = GitHub-Doku"
! grep -qvE '^github\.com ' "$IG_KNOWN_HOSTS"; t $(( $? == 0 )) "known_hosts: nur github.com"
( IG_GITHUB_HOSTKEYS=("github.com ssh-ed25519 TODO"); ig_known_hosts_write ); t $(( $? != 0 )) "Platzhalter statt Host-Schlüssel → Abruf verweigert"
C=$(ig_ssh_cmd)
[[ "$C" == *"-o StrictHostKeyChecking=yes"* && "$C" == *"-o IdentitiesOnly=yes"* && "$C" == *"-o UserKnownHostsFile=$IG_KNOWN_HOSTS"* && "$C" == *"-o BatchMode=yes"* && "$C" == *"-i $IG_DEPLOY_KEY"* && "$C" == *"GlobalKnownHostsFile=/dev/null"* ]]
t $(( $? == 0 )) "GIT_SSH_COMMAND: nur der Deploy-Key, StrictHostKeyChecking=yes, feste known_hosts, nie nachfragen"
! grep -nE 'StrictHostKeyChecking=(no|accept-new)' "$RSRC" | grep -q 'IG_\|ig_'; t $(( $? == 0 )) "Nirgends StrictHostKeyChecking=no/accept-new für das Modul"

# ---- Deploy-Key: 0600, nur der öffentliche Schlüssel wird gezeigt
KO=$(ig_key 2>&1)
is "$(stat -c %a "$IG_DEPLOY_KEY")" "600" "Deploy-Key 0600"
[[ "$IG_DEPLOY_KEY" == "$CONF_DIR/deploy/instagramm-bridge" ]]; t $(( $? == 0 )) "Deploy-Key liegt unter /etc/ghostnode/deploy/instagramm-bridge"
grep -q "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITESTPUBLICKEY" <<<"$KO" && grep -q "Deploy keys" <<<"$KO" && grep -q "read-only\|nur Lesen" <<<"$KO"; t $(( $? == 0 )) "Ausgabe: öffentlicher Schlüssel + Hinweis „Deploy keys → Add (nur Lesen)“"
! grep -q "PRIVATE" <<<"$KO" && ! grep -q "PRIVATE-TEST-KEY-MATERIAL" "$OUT"; t $(( $? == 0 )) "Ausgabe: nie der private Schlüssel"
grep -q -- "^ssh-keygen -q -t ed25519 -N  -C ghostnode-deploy-instagramm-bridge@" "$MOCK_LOG"; t $(( $? == 0 )) "ssh-keygen: ed25519 ohne Passphrase (für Cron), eindeutiger Kommentar"
ig_key >/dev/null 2>&1; is "$(grep -c '^ssh-keygen -q' "$MOCK_LOG")" "1" "Zweites „schluessel“ legt keinen neuen Schlüssel an"

# ---- Upstream-Repo (Wegwerf) mit Modul
G init -q -b main "$T/up"
( cd "$T/up" && mkdir -p src tests bin && printf "<?php\nconst IG_MODULE_VERSION = '1.0.0';\n" > module.php && echo x > src/a.php && echo t > tests/x_test.php && echo b > bin/refresh-token.php && echo r > README.md && echo c > CLAUDE.md && G add . && G commit -q -m eins )

# ---- erste Installation: ohne Signaturprüfung nur von Hand (--unsigned)
GN_ALLOW_UNSIGNED=0; rc=0; ig_fetch || rc=$?
is "$rc" "2" "Ohne Signaturschlüssel und ohne --unsigned: nichts geholt (wie die Webseite)"
[ ! -e "$WEB_DIR/ext/instagram" ]; t $(( $? == 0 )) "… und nichts eingespielt"
: > "$MOCK_LOG"; GN_ALLOW_UNSIGNED=1; rc=0; ( ig_update ) >/dev/null 2>&1 || rc=$?
is "$rc/$(git -C "$IG_SRC" log -1 --format=%s 2>/dev/null)" "0/eins" "update --unsigned: Quelle geholt"
grep -q "^ssh -i $IG_DEPLOY_KEY -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$IG_KNOWN_HOSTS .*git@github.com" "$MOCK_LOG"; t $(( $? == 0 )) "Git holt über ssh mit Deploy-Key + StrictHostKeyChecking=yes von git@github.com"
ig_update >/dev/null 2>&1   # im selben Prozess für die Dateiprüfungen
D=$WEB_DIR/ext/instagram
[ -f "$D/module.php" ] && [ -f "$D/src/a.php" ] && [ -f "$D/bin/refresh-token.php" ] && [ ! -e "$D/tests" ] && [ ! -e "$D/.git" ] && [ ! -e "$D/CLAUDE.md" ]; t $(( $? == 0 )) "Eingespielt nach ext/instagram: nur eingecheckte Dateien, ohne Tests und .git"
[ -z "$(find "$D" -type f ! -perm 644)" ] && [ -z "$(find "$D" -type d ! -perm 755)" ]; t $(( $? == 0 )) "Rechte: Dateien 0644, Ordner 0755 (für den Web-Benutzer nur lesbar)"
grep -q "chown -R root:root $WEB_DIR/ext/.instagram.new" "$LOG"; t $(( $? == 0 )) "Besitzer root (chown -R root:root)"
is "$(cat "$WEB_DIR/ext/.htaccess")" "Require all denied" "ext/ per .htaccess gesperrt"
has "$IG_CRON_FILE" "^23 5 \* \* \* root .*ghostnode-run instagram-token php $D/bin/refresh-token.php --env=$CONF_DIR/instagram.env$"; t $(( $? == 0 )) "Cron: Token täglich als root erneuern (ohne Geheimnisse in der Zeile)"
! grep -qi "token=\|secret=" "$IG_CRON_FILE"; t $(( $? == 0 )) "Cron-Datei ohne Werte"

# ---- Update: neuer Stand wird übernommen (Fast-Forward), alter Ordner ersetzt
( cd "$T/up" && echo y > src/b.php && G add . && G commit -q -m zwei )
ig_update >/dev/null 2>&1
is "$(git -C "$IG_SRC" log -1 --format=%s)/$( [ -f "$D/src/b.php" ] && echo da)/$( [ -e "$D.old" ] && echo alt || echo sauber)" "zwei/da/sauber" "Update: neuer Stand eingespielt, kein Rest"

# ---- Signierte Versionen (wie gn_git_update der Webseite) – Wegwerf-GPG-Schlüssel
if command -v gpg >/dev/null; then
    export GNUPGHOME=$T/gpg-sign; mkdir -m 700 "$GNUPGHOME"
    gpg --batch --quiet --passphrase '' --quick-gen-key "Test Signer <test@example.invalid>" ed25519 sign never 2>/dev/null
    FPR=$(gpg --batch --with-colons --list-secret-keys | awk -F: '/^fpr/{print $10; exit}'); gpg --batch --armor --export "$FPR" > "$T/keys.asc"
    ( cd "$T/up" && echo s > src/c.php && G add . && G commit -q -m "drei signiert" -S"$FPR" && echo u > src/d.php && G add . && G commit -q -m "vier unsigniert" )
    unset GNUPGHOME
    UPDATE_GPG_KEYS=$T/keys.asc; GN_ALLOW_UNSIGNED=0; gpg_keys_import
    ig_update >/dev/null 2>&1
    is "$(git -C "$IG_SRC" log -1 --format=%s)/$( [ -f "$D/src/c.php" ] && echo c)/$( [ -f "$D/src/d.php" ] && echo d || echo -)" "drei signiert/c/-" "Mit Signaturschlüsseln: nur bis zum neuesten signierten Commit"
    # erste Installation (leeres Repo) mit Signaturprüfung: neuester signierter Stand
    rm -rf "$IG_SRC" "$D"
    rc=0; ig_fetch || rc=$?
    is "$rc/$(git -C "$IG_SRC" log -1 --format=%s)" "0/drei signiert" "Erste Installation mit Signaturprüfung: neuester signierter Commit (unsignierte obendrauf ausgelassen)"
    UPDATE_GPG_KEYS=$T/none; GN_ALLOW_UNSIGNED=1
fi

# ---- Status zeigt nie das Token
printf "IG_API_HOST='graph.facebook.com'\nIG_USER_ID='17841400000000001'\nIG_TOKEN='EAAGtestTOKENnichtzeigen123456'\nIG_TOKEN_KIND='user'\nIG_TOKEN_EXPIRES='1900000000'\nIG_TOKEN_UPDATED='1'\nIG_APP_ID='1'\nIG_APP_SECRET='appgeheimnis123'\n" > "$IG_ENV_FILE"; chmod 640 "$IG_ENV_FILE"
: > "$OUT"; ig_update >/dev/null 2>&1; ig_status >/dev/null 2>&1
grep -q "gültig bis 2030-03-17" "$OUT" && ! grep -q "EAAGtestTOKEN\|appgeheimnis" "$OUT"; t $(( $? == 0 )) "Status: „Token gültig bis …“, nie Token oder App-Geheimnis"
grep -q "Mastodon: Token fehlt" "$OUT" && grep -q "Telegram: Token fehlt" "$OUT"; t $(( $? == 0 )) "Status ohne Mastodon-/Telegram-Zugang: „Token fehlt“"
printf "MASTODON_BOT_TOKEN='mdGeheimNICHTzeigen0123456789abc'\nPIXELFED_BOT_TOKEN='pfGeheimNICHTzeigen0123456789abc'\nTELEGRAM_BOT_TOKEN='123456789:AAtgGeheimNICHTzeigen_0123456789abcd'\nTELEGRAM_CHAT_ID='@ghostnode_news'\n" >> "$IG_ENV_FILE"
: > "$OUT"; ig_status >/dev/null 2>&1
grep -q "OK Mastodon: Token gesetzt" "$OUT" && grep -q "OK Telegram: Token gesetzt" "$OUT" && grep -q "OK Telegram: Ziel gesetzt" "$OUT" && grep -q "OK GhostPictures (Pixelfed): Token gesetzt" "$OUT" && ! grep -q "GeheimNICHTzeigen\|ghostnode_news" "$OUT"
t $(( $? == 0 )) "Status: „Mastodon: Token gesetzt“ / Telegram gesetzt – nie die Werte"
is "${IG_ENV_VARS[*]}" "IG_API_HOST IG_USER_ID IG_TOKEN IG_TOKEN_KIND IG_TOKEN_EXPIRES IG_TOKEN_UPDATED IG_APP_ID IG_APP_SECRET MASTODON_BOT_TOKEN TELEGRAM_BOT_TOKEN TELEGRAM_CHAT_ID PIXELFED_BOT_TOKEN BLUESKY_HANDLE BLUESKY_APP_PASSWORD BLUESKY_PDS" "Zugangsdatei: auch MASTODON_BOT_TOKEN, TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID, PIXELFED_BOT_TOKEN (save_kv schreibt alle)"
root_grep -q 'if \[ "\$v" = IG_APP_SECRET \] || \[ "\$v" = IG_TOKEN \] || \[ "\$v" = MASTODON_BOT_TOKEN \] || \[ "\$v" = PIXELFED_BOT_TOKEN \] || \[ "\$v" = TELEGRAM_BOT_TOKEN \]; then read -r -s -p'
t $(( $? == 0 )) "„zugang“: Mastodon- und Telegram-Token unsichtbar (read -s), nie als Argument"
( ig_zugang </dev/null ) >/dev/null 2>&1; t $(( $? != 0 )) "„zugang“ nur im Terminal (Eingabe unsichtbar)"
root_grep -q 'read -r -s -p "  $lbl ($st, unsichtbar): " nv' && grep -q 'save_kv "$IG_ENV_FILE" "${IG_ENV_VARS\[@\]}"; chown root:"$APP_USER" "$IG_ENV_FILE" 2>/dev/null || true; chmod 640 "$IG_ENV_FILE"' "$RSRC"
t $(( $? == 0 )) "„zugang“: Geheimnisse unsichtbar, Datei 0640 root:Web-Benutzer"

# ---- Bluesky: nur App-Passwort, unsichtbar, andere Zugänge bleiben
ig_bs_handle_ok name.bsky.social && ig_bs_handle_ok did:plc:ewvi7nxzyoun6zhxrhs64oiz && ! ig_bs_handle_ok "name" && ! ig_bs_handle_ok "a b.social" && ! ig_bs_handle_ok "x.social';id"; t $(( $? == 0 )) "Bluesky: Handle/DID geprüft"
ig_bs_handle_ok did:web:sky.example.org && ! ig_bs_handle_ok 'did:web:a/b' && ! ig_bs_handle_ok did:key:z6Mk; t $(( $? == 0 )) "Bluesky: did:web wie im Modul"
declare -f ig_bs_einrichten | grep -q 'ig_bs_modul_ok || die' && declare -f ig_bs_einrichten | grep -q 'ig_bs_reset'; t $(( $? == 0 )) "Bluesky: einrichten nur mit passendem Modul, danach Sitzung zurücksetzen"
( WEB_DIR=$T/leer; ig_bs_modul_ok ); t $(( $? != 0 )) "Bluesky: ohne Modul nicht einrichtbar"
mkdir -p "$T/alt/ext/instagram/src" "$T/neu/ext/instagram/src" "$T/neu/ext/instagram/bin"; echo "const IG_CONF_KEYS = ['IG_TOKEN'];" > "$T/alt/ext/instagram/src/config.php"
echo "'BLUESKY_APP_PASSWORD'" > "$T/neu/ext/instagram/src/config.php"; : > "$T/neu/ext/instagram/bin/bluesky-check.php"
( WEB_DIR=$T/alt; ig_bs_modul_ok ); a=$?; ( WEB_DIR=$T/neu; ig_bs_modul_ok ); [ "$a" != 0 ] && [ $? = 0 ]; t $(( $? == 0 )) "Bluesky: älteres Modul wird erkannt"
ig_bs_password_ok abcd-efgh-ijkl-mn23 && ! ig_bs_password_ok 'MeinKontoPasswort1!' && ! ig_bs_password_ok abcd-efgh-ijkl && ! ig_bs_password_ok ABCD-efgh-ijkl-mn23; t $(( $? == 0 )) "Bluesky: nur App-Passwort-Form, Kontopasswort abgelehnt"
ig_bs_pds_ok https://bsky.social && ig_bs_pds_ok https://sky.example.org:443/ && for b in http://bsky.social https://127.0.0.1 https://localhost https://pds.local https://darkroom.example.org https://a.example.org:8080 https://a.example.org/x "https://a.example.org';id"; do ! ig_bs_pds_ok "$b" || exit 1; done; t $(( $? == 0 )) "Bluesky: Dienst nur https/443, keine IP, kein interner Name, keine 18+-Instanz"
( ig_bluesky einrichten </dev/null ) >/dev/null 2>&1; t $(( $? != 0 )) "Bluesky: einrichten nur im Terminal"
declare -f ig_bs_einrichten | grep -q 'read -r -s -p'; t $(( $? == 0 )) "Bluesky: App-Passwort unsichtbar (read -s)"
conf_source_ok() { return 0; }; APP_USER=$(id -un)
printf "IG_API_HOST='graph.facebook.com'\nMASTODON_BOT_TOKEN='mdBleibt0123456789abcdefgh'\nBLUESKY_HANDLE='name.bsky.social'\nBLUESKY_APP_PASSWORD='abcd-efgh-ijkl-mn23'\nBLUESKY_PDS=''\n" > "$IG_ENV_FILE"
: > "$OUT"; ig_status >/dev/null 2>&1; grep -q "OK Bluesky: Zugang gesetzt" "$OUT" && ! grep -q "abcd-efgh" "$OUT"; t $(( $? == 0 )) "Bluesky: Status ohne Passwort"
: > "$OUT"; ig_bs_pruefen >/dev/null 2>&1; rc=$?; [ "$rc" != 0 ] && grep -q "Handle: name.bsky.social" "$OUT" && ! grep -q "abcd-efgh" "$OUT"; t $(( $? == 0 )) "Bluesky: prüfen ohne eingespieltes Modul → Hinweis, nie das Passwort"
: > "$OUT"; : > "$T/runuser.log"; ( WEB_DIR=$T/neu; runuser() { echo "$*" >> "$T/runuser.log"; }; ig_bs_entfernen ) >/dev/null 2>&1
grep -q -- "-- php $T/neu/ext/instagram/bin/bluesky-check.php --web=$T/neu --reset" "$T/runuser.log"; t $(( $? == 0 )) "Bluesky: entfernen setzt die Sitzung im Modul zurück"
grep -q "^BLUESKY_APP_PASSWORD=''$" "$IG_ENV_FILE" && grep -q "^BLUESKY_HANDLE=''$" "$IG_ENV_FILE" && grep -q "^MASTODON_BOT_TOKEN='mdBleibt0123456789abcdefgh'$" "$IG_ENV_FILE" && [ "$(stat -c %a "$IG_ENV_FILE")" = 640 ]; t $(( $? == 0 )) "Bluesky: entfernen leert nur Bluesky, andere Zugänge bleiben, 0640"

# ---- aus: nur aus der Webseite nehmen
: > "$OUT"; ig_off
[ ! -e "$D" ] && [ ! -e "$IG_CRON_FILE" ] && [ -f "$IG_ENV_FILE" ] && [ -s "$IG_DEPLOY_KEY" ] && [ -d "$IG_SRC/.git" ]; t $(( $? == 0 )) "aus: Modul + Cron entfernt, Zugang, Deploy-Key und Quelle bleiben"
( WEB_DIR=""; ig_off ) >/dev/null 2>&1; t $(( $? != 0 )) "aus: ohne Webseiten-Ordner wird nichts gelöscht"

# ---- Verdrahtung im Script
grep -q '    instagram|insta) \[ -f "\$CONF" \]' "$RSRC" && grep -q 'want web && ig_configured && { ig_update ||' "$RSRC" && grep -q '\[ "\$CMD" = instagram \] && continue' "$RSRC"
t $(( $? == 0 )) "Befehl „ghostnode instagram“, Aufruf aus „ghostnode update“ (nur wenn eingerichtet), Unterbefehle erlaubt"
grep -q 'instagram \[status|schluessel|update|zugang|bluesky|aus\]' "$RSRC" && root_grep -q 'compgen -W "status schluessel update zugang bluesky aus"'; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
grep -qF 'DirectoryMatch "^$WEB_DIR/(\.git|data|inc|tools|server|ext|docs)(/|$)"' "$RSRC"; t $(( $? == 0 )) "Apache: ext/ nie direkt ausliefern"

echo "instagram_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
