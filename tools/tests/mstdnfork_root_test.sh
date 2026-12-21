#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# Tests für die Mastodon-Quelle „GhostNode-Fork“ (Block „gn-mastodon“: quelle/bauen, signierte Quelle, Versionsprüfung, Bau, Umschalten
# mit Rücknahme, eigenes CSS nur im Original-Modus, update baut nur bei neuem signiertem Commit) – nur mit Mocks:
# docker/nice/ionice sind Platzhalter-Programme, Docker Compose/curl/df/Backup Platzhalter-Funktionen; Git läuft echt gegen ein
# Wegwerf-Repo (kein Netz, kein GitHub, kein echtes Docker). Aufruf: bash tools/tests/mstdnfork_root_test.sh
# (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Blöcke herauslösen (gn-sec94: gn_git_update; gn-mastodon), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(root_func conf_source_ok)"; eval "$(root_func save_kv)"; eval "$(root_func rand)"
eval "$(root_block sec94)"
UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/none; UPDATE_GNUPG=$T/gpg-check
eval "$(sed -n '/^MSTDN_PG_IMAGE=/p; /^MSTDN_KV_IMAGE=/p' "$RSRC")"
MSTDN_GN_REPO=$T/up; MSTDN_GN_SRC=$T/opt/mastodon-src; MSTDN_GN_BUILD_DIR=$T/opt/mastodon-bau; MSTDN_BUILD_LOG=$T/log/bau.log
MSTDN_HEALTH_TRIES=2; MSTDN_HEALTH_SLEEP=0
eval "$(root_block mastodon)"
declare -F mstdn_quelle_cmd mstdn_bauen_cmd mstdn_gn_fetch mstdn_gn_build mstdn_switch mstdn_gn_refresh mstdn_to_original mstdn_gn_src_version >/dev/null
t $(( $? == 0 )) "Funktionen für Quelle/Bau/Umschalten im gn-mastodon-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
svc() { echo "SVC $*" >> "$LOG"; }
sleep() { :; }
DOMAIN=example.org; APP_USER=ghostnode; HAS_SYSTEMD=0; YES=0; NO_TLS=1; c_b=; c_0=; WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
MSTDN_COMPOSE_DIR=$T/opt/mastodon; MSTDN_DATA=$T/var/lib/ghostnode-mastodon; MSTDN_STATE=$T/var/lib/ghostnode/mastodon.json; MSTDN_LOG=$T/log/mastodon.log
MSTDN_CONF=$CONF_DIR/mastodon.conf; MSTDN_ENV=$CONF_DIR/mastodon.env; MSTDN_DB_ENV=$CONF_DIR/mastodon-db.env; MSTDN_BACKUP_BIN=$T/sbin/ghostnode-backup
MSTDN_THEMES_DIR=$HERE/../../server/themes; MSTDN_THEME_CSS=$MSTDN_THEMES_DIR/mastodon-ghostnode.css; MSTDN_MEMINFO=$T/meminfo; MSTDN_DOCKER_ROOT=$T/docker-root
mkdir -p "$T/sbin" "$T/log" "$MSTDN_COMPOSE_DIR" "$(dirname "$MSTDN_STATE")" "$MSTDN_DOCKER_ROOT"
printf '#!/bin/sh\nexit 0\n' > "$MSTDN_BACKUP_BIN"; chmod +x "$MSTDN_BACKUP_BIN"
# Mastodon v5.0.0 aus den offiziellen (festen) Abbildern – wie auf dem Server der Besitzerin (versions.env)
A64=$(printf 'a%.0s' {1..64}); B64=$(printf 'b%.0s' {1..64})
MSTDN_VERSION=v5.0.0; MSTDN_IMAGE=ghcr.io/mastodon/mastodon:v5.0.0@sha256:$A64; MSTDN_STREAMING_IMAGE=ghcr.io/mastodon/mastodon-streaming:v5.0.0@sha256:$B64

# ---- Platzhalter: docker (Abbilder als Dateien), nice/ionice (protokollieren, dann ausführen)
mkdir -p "$T/bin" "$T/images"
cat > "$T/bin/docker" <<'MOCK'
#!/bin/bash
echo "docker $*" >> "$MOCK_LOG"
key() { printf '%s' "$1" | tr '/:@' '___'; }
case "$1 $2" in
  "image inspect")
    if [ "$3" = -f ]; then f="$MOCK_IMG/$(key "$5")"; [ -f "$f" ] && cat "$f" && exit 0; exit 1; fi
    [ -f "$MOCK_IMG/$(key "$3")" ] ;;
  "image rm") shift 2; for i in "$@"; do rm -f "$MOCK_IMG/$(key "$i")"; done ;;
  "pull -q"|"pull "*) img=${!#}; printf 'sha256:%s\n' "$(printf '%s' "$img" | sha256sum | cut -c1-64)" > "$MOCK_IMG/$(key "$img")" ;;
  "info -f") echo "$MOCK_DOCKER_ROOT" ;;
  build\ *)
    [ -e "$MOCK_FAIL_BUILD" ] && { echo "ERROR: failed to solve: process did not complete successfully" ; exit 1; }
    tag=''; prev=''; for a in "$@"; do [ "$prev" = -t ] && tag=$a; prev=$a; done
    [ -n "$tag" ] || exit 2
    n=$(cat "$MOCK_IMG/.n" 2>/dev/null || echo 0); n=$((n + 1)); echo "$n" > "$MOCK_IMG/.n"
    printf 'sha256:%s\n' "$(printf '%s-%s' "$tag" "$n" | sha256sum | cut -c1-64)" > "$MOCK_IMG/$(key "$tag")"
    echo "#1 DONE" ;;
  *) exit 0 ;;
esac
MOCK
printf '#!/bin/bash\necho "nice $*" >> "$MOCK_LOG"; shift 2; exec "$@"\n' > "$T/bin/nice"
printf '#!/bin/bash\necho "ionice $*" >> "$MOCK_LOG"; shift 2; exec "$@"\n' > "$T/bin/ionice"
chmod +x "$T/bin/"*
export PATH="$T/bin:$PATH" MOCK_LOG=$T/mock.log MOCK_IMG=$T/images MOCK_FAIL_BUILD=$T/build_fail MOCK_DOCKER_ROOT=$MSTDN_DOCKER_ROOT; : > "$MOCK_LOG"
for i in "$MSTDN_IMAGE" "$MSTDN_STREAMING_IMAGE"; do docker pull -q "$i"; done; : > "$MOCK_LOG"
# Docker Compose, curl (Health), df, Backup – Funktionen
DC_LOG=$T/dc.log; : > "$DC_LOG"
mstdn_dc() {
    echo "DC $*" >> "$DC_LOG"
    case "$*" in
        "ps --status running --services") printf 'db\nredis\nweb\nstreaming\nsidekiq\n' ;;
        *"exec -T db psql"*to_regclass*) echo t ;;
        *GNTOR=*) cat "$T/tor_reply" 2>/dev/null ;;
        *GNPING=*) echo "GNPING=${PING_RESULT:-ok}" ;;
        *GNLINK=*) if [[ "$*" == *GN_STEP=check* ]]; then echo "GNLINK=mail:gleich"; else cat "$T/link_reply" 2>/dev/null; fi ;;
        *"pg_database WHERE datname"*) [ -e "$T/alt_db" ] && echo 1 ;;   # R8: Rest einer früheren Rückspielung (…_gnalt)
        *pg_dump*) echo "PGDUMP-DATA" ;;
        *pg_restore*) cat >/dev/null; return "${RESTORE_RC:-0}" ;;
        *"db:migrate"*) [ -e "$T/migrate_fail" ] && return 1; [ -e "$T/post_fail" ] && [[ "$*" != *SKIP_POST_DEPLOYMENT* ]] && return 1 ;;
        *GN_SECTION=*) echo "GNSTRIP=${STRIP_RESULT:-same}" ;;
        *GN_MODE=*) echo "GNCSS=same" ;;
    esac
    return 0
}
curl() {   # Health: mit HEALTH_BAD=1 ist der GhostNode-Build „krank“ (die offiziellen Abbilder gesund)
    echo "CURL $*" >> "$DC_LOG"
    if [ "${HEALTH_BAD:-0}" = 1 ] && grep -q 'image: ghostnode/' "$MSTDN_COMPOSE_DIR/docker-compose.yml"; then echo "Bad Gateway"; return 0; fi
    if [ -n "${HEALTH_BAD_TAG:-}" ] && grep -q "gn-${HEALTH_BAD_TAG:0:12}" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; then echo "Bad Gateway"; return 0; fi
    if [[ "$*" == */actor* ]]; then [ -e "$T/actor_bad" ] && echo '{}' || echo '{"id":"x","inbox":"x/inbox","publicKey":{"id":"k"}}'; return 0; fi
    echo OK
}
DISK_FREE_MB=40000
DISK_BUILD_MB=   # frei im Bau-Ordner ($T/opt/…), wenn gesetzt (sonst DISK_FREE_MB)
df() { local f=$DISK_FREE_MB; case "$*" in *"$T/opt"*) [ -z "${DISK_BUILD_MB:-}" ] || f=$DISK_BUILD_MB ;; esac; printf 'Filesystem 1048576-blocks Used Available Capacity Mounted on\n/dev/x 100000 1 %s 1%% /\n' "$f"; }
run_backup() { echo "BACKUP $1" >> "$DC_LOG"; GN_BACKUP_OUT="Fehler beim Sichern"; return "${BACKUP_RC:-0}"; }
mem() { printf 'MemTotal:       8000000 kB\nMemAvailable:   %s kB\nSwapTotal:      2097152 kB\nSwapFree:       %s kB\n' "$1" "$2" > "$MSTDN_MEMINFO"; }
mem 3000000 2097152   # ≈ 2,9 GB RAM + 2 GB Swap frei
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
for v in $(env | sed -n 's/^\(GIT_CONFIG_\(COUNT\|KEY_[0-9]*\|VALUE_[0-9]*\|PARAMETERS\)\)=.*/\1/p'); do unset "$v"; done
G() { git -c user.name=t -c user.email=test@example.invalid -c commit.gpgsign=false "$@"; }
verrb() {   # verrb MAJOR MINOR PATCH [PRERELEASE] → lib/mastodon/version.rb wie im Fork
    printf "# frozen_string_literal: true\n\nmodule Mastodon\n  module Version\n    module_function\n\n    def major\n      %s\n    end\n\n    def minor\n      %s\n    end\n\n    def patch\n      %s\n    end\n\n    def default_prerelease\n      '%s'\n    end\n  end\nend\n" "$1" "$2" "$3" "${4:-}"
}
G init -q -b ghostnode "$T/up"
( cd "$T/up" && mkdir -p lib/mastodon streaming && verrb 5 0 0 > lib/mastodon/version.rb && echo 'FROM scratch' > Dockerfile && echo 'FROM scratch' > streaming/Dockerfile \
  && echo '# GhostNode' > GHOSTNODE.md && G add . && G commit -q -m "v5.0.0 + GhostNode" )
SHA1=$(git -C "$T/up" rev-parse HEAD)

# ---- Grundzustand: installiert aus den offiziellen Abbildern; Quelle fehlt in alter mastodon.conf → „original“
MSTDN_HOST=social.example.org; MSTDN_INSTALLED=v5.0.0; MSTDN_DB_READY=1; MSTDN_REG=zu; MSTDN_THEME=1; mstdn_save
sed -i '/^MSTDN_SOURCE=/d; /^MSTDN_GN_/d' "$MSTDN_CONF"
unset MSTDN_SOURCE; mstdn_load
is "$MSTDN_SOURCE" "original" "alte mastodon.conf ohne MSTDN_SOURCE → original (bestehende Installationen unverändert)"
( MSTDN_SOURCE=quatsch; printf "MSTDN_SOURCE='quatsch'\n" >> "$MSTDN_CONF"; mstdn_load; [ "$MSTDN_SOURCE" = original ] ); t $(( $? == 0 )) "unbekannter Wert für MSTDN_SOURCE → original"
mstdn_save
is "$(mstdn_img web)|$(mstdn_img streaming)" "$MSTDN_IMAGE|$MSTDN_STREAMING_IMAGE" "original: Compose nutzt die festen Abbilder (Tag + Digest)"
mstdn_files; Y0=$(cat "$MSTDN_COMPOSE_DIR/docker-compose.yml")
is "$(grep '^    image: ' <<<"$Y0" | grep -cE '@sha256:[0-9a-f]{64}$')" "5" "original: alle fünf Abbilder mit Digest"
! grep -q 'pull_policy\|ghostnode/' <<<"$Y0"; t $(( $? == 0 )) "original: kein pull_policy, keine lokalen Abbilder"
grep -q 'MSTDN_SOURCE MSTDN_GN_SHA MSTDN_GN_VERSION MSTDN_GN_WEB_ID MSTDN_GN_STREAM_ID' <<<"${MSTDN_CONF_VARS[*]}"; t $(( $? == 0 )) "Quelle + Build-Stand werden in mastodon.conf gespeichert"

# ---- Verteilung: „quelle“/„bauen“ (+ source/build) ohne Schatten auf bestehende Unterbefehle (früher: „rollen“ verdeckte den Abgleich)
BODY=$(root_func cmd_mastodon)
dups=$(grep -oE '^        [a-zäöü|-]+\)' <<<"$BODY" | tr -d ' )' | tr '|' '\n' | sort | uniq -d)
is "$dups" "" "cmd_mastodon: jedes Unterbefehls-Wort nur einmal (kein Schatten)"
disp() { ( mstdn_quelle_cmd() { echo "QUELLE ${1:-}"; }; mstdn_bauen_cmd() { echo BAUEN; }; mstdn_roles_sync() { echo "ROLLENABGLEICH $1"; }
           mstdn_rollen() { echo FARBEN; }; mstdn_installed() { return 0; }; mstdn_load() { :; }; mstdn_status() { echo STATUS; }
           ARGS=("$@"); cmd_mastodon ) 2>/dev/null; }
is "$(disp quelle)|$(disp quelle ghostnode)|$(disp source original)|$(disp bauen)|$(disp build)" "QUELLE status|QUELLE ghostnode|QUELLE original|BAUEN|BAUEN" "quelle/source/bauen/build → neue Befehle"
is "$(disp rollen)|$(disp roles)|$(disp farben)|$(disp status)" "ROLLENABGLEICH full|ROLLENABGLEICH full|FARBEN|STATUS" "rollen = Abgleich, farben = Rollen-Farben, status – unverändert (Regression)"
( disp quelle quatsch ) >/dev/null 2>&1; ( ARGS=(quelle quatsch); mstdn_installed() { return 0; }; cmd_mastodon ) >/dev/null 2>&1; t $(( $? != 0 )) "quelle mit unbekanntem Wert → Aufruf-Hinweis, Abbruch"

# ---- ohne Signatur und ohne --unsigned: der eigene Fork wird trotzdem geholt (Besitzerin 2026-12-20: „es kann ja eigentlich keiner ändern bei uns“) – aber nur Zweig + Fast-Forward
cp "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.original"
GN_ALLOW_UNSIGNED=0; : > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
mstdn_gn_fetch >/dev/null 2>&1; rc=$?
is "$rc|$(git -C "$MSTDN_GN_SRC" rev-parse HEAD)" "0|$SHA1" "ohne Signaturschlüssel/--unsigned: Fork-Stand wird geholt (offen, Zweig ghostnode)"
! has "$MOCK_LOG" '^docker build ' && ! has "$DC_LOG" 'BACKUP|^DC up'; t $(( $? == 0 )) "… das Holen allein baut/startet nichts"
mstdn_load; is "$MSTDN_SOURCE" "original" "… Quelle bleibt original (umgeschaltet wird nur auf Befehl bzw. im Auto-Update)"
grep -q 'GN_GIT_BRANCH=$MSTDN_GN_BRANCH gn_git_update "$MSTDN_GN_SRC"' "$RSRC" && [ "$(root_block mastodon | grep -c 'GN_ALLOW_UNSIGNED=1 GN_GIT_PIN')" = 1 ]; t $(( $? == 0 )) "Quelle nur über gn_git_update (Zweig ghostnode, Fast-Forward); das offene Holen steht genau an einer Stelle (mstdn_gn_fetch)"
is "$MSTDN_GN_BRANCH|${MSTDN_GN_REPO#"$T/"}" "ghostnode|up" "Zweig ghostnode"
grep -q '^MSTDN_GN_REPO=${MSTDN_GN_REPO:-https://github.com/ghostnode-labs/mastodon.git}$' "$RSRC"; t $(( $? == 0 )) "Quelle: öffentliches Repo ghostnode-labs/mastodon über https"

# ---- signiert: nur bis zum neuesten gültig signierten Commit (wie Webseite/Module)
if command -v gpg >/dev/null; then
    export GNUPGHOME=$T/gpg-sign; mkdir -m 700 "$GNUPGHOME"
    gpg --batch --quiet --passphrase '' --quick-gen-key "Test Signer <test@example.invalid>" ed25519 sign never 2>/dev/null
    FPR=$(gpg --batch --with-colons --list-secret-keys | awk -F: '/^fpr/{print $10; exit}'); gpg --batch --armor --export "$FPR" > "$T/keys.asc"
    rm -rf "$T/upsig"; G clone -q -b ghostnode "$T/up" "$T/upsig"
    ( cd "$T/upsig" && echo s > s.txt && G add . && G commit -q -m "signiert" -S"$FPR" && echo u > u.txt && G add . && G commit -q -m "unsigniert" )
    unset GNUPGHOME
    ( MSTDN_GN_REPO=$T/upsig; MSTDN_GN_SRC=$T/opt/src-sig; UPDATE_GPG_KEYS=$T/keys.asc; GN_ALLOW_UNSIGNED=0; gpg_keys_import; mstdn_gn_fetch >/dev/null 2>&1
      git -C "$MSTDN_GN_SRC" log -1 --format=%s ) > "$T/sig.out" 2>/dev/null
    is "$(cat "$T/sig.out")" "unsigniert" "auch mit Signaturschlüsseln wird der neueste Commit des Zweigs übernommen (Signatur nicht mehr nötig, nur Fast-Forward)"
fi
GN_ALLOW_UNSIGNED=1   # ab hier wie „ghostnode update --unsigned“ (die Signaturprüfung selbst liegt in gn_git_update)

# ---- Versionsprüfung: Fork muss genau der installierten Version entsprechen
: > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
( MSTDN_INSTALLED=v4.7.7; mstdn_save; mstdn_to_ghostnode ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Fork v5.0.0, installiert v4.7.7 → abgelehnt"
has "$OUT" 'Version passt nicht: GhostNode-Fork v5\.0\.0, installiert v4\.7\.7' && ! has "$MOCK_LOG" '^docker build ' && ! has "$DC_LOG" BACKUP; t $(( $? == 0 )) "… klare Meldung, kein Bau, kein Backup"
mstdn_save; mstdn_load; is "$MSTDN_SOURCE/$MSTDN_INSTALLED" "original/v5.0.0" "… nichts umgestellt"
is "$(mstdn_gn_src_version "$SHA1")" "v5.0.0" "version.rb: major/minor/patch → v5.0.0"
( cd "$T/up" && verrb 5 1 0 beta.1 > lib/mastodon/version.rb && G commit -qam pre ); PRE=$(git -C "$T/up" rev-parse HEAD)
git -C "$MSTDN_GN_SRC" fetch -q origin ghostnode 2>/dev/null
mstdn_gn_src_version "$PRE" >/dev/null; t $(( $? != 0 )) "version.rb mit Vorabversion → abgelehnt"
( cd "$T/up" && G reset -q --hard "$SHA1" )

# ---- zu wenig RAM / Platz → nichts gebaut
mem 1000000 0; : > "$OUT"; : > "$MOCK_LOG"
( mstdn_to_ghostnode ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "zu wenig RAM (+Swap) → abgelehnt"
has "$OUT" 'Zu wenig Arbeitsspeicher für den Bau: 976 MB' && ! has "$MOCK_LOG" '^docker build '; t $(( $? == 0 )) "… Meldung mit freiem Speicher, kein Bau"
mem 3000000 2097152; DISK_FREE_MB=9000; : > "$OUT"; : > "$MOCK_LOG"
( mstdn_to_ghostnode ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "zu wenig Platz → abgelehnt"
has "$OUT" "Zu wenig Platz für den Bau: 8 GB frei unter $MSTDN_DOCKER_ROOT" && ! has "$MOCK_LOG" '^docker build '; t $(( $? == 0 )) "… Meldung mit Ort (Dockers Datenordner), kein Bau"
DISK_FREE_MB=40000
# Bau-Ordner zu voll (Docker-Ordner hat Platz) → ebenfalls nichts gebaut, nichts verändert (Vorfall 21.12.2026)
DISK_BUILD_MB=1500; : > "$OUT"; : > "$MOCK_LOG"
( mstdn_to_ghostnode ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "zu wenig Platz im Bau-Ordner → abgelehnt"
has "$OUT" 'Zu wenig Platz im Bau-Ordner: 1 GB frei unter .*nichts verändert' && ! has "$MOCK_LOG" '^docker build ' && [ ! -e "$MSTDN_GN_BUILD_DIR" ]; t $(( $? == 0 )) "… Meldung mit Ort, kein Bau, Bau-Ordner nicht angelegt"
DISK_BUILD_MB=
# Docker-Ordner zu voll: Meldung nennt das Aufräumen (nur Zwischenspeicher/Abbilder ohne Namen)
DISK_FREE_MB=9000; : > "$OUT"; ( mstdn_to_ghostnode ) >/dev/null 2>&1; DISK_FREE_MB=40000
has "$OUT" 'docker builder prune -f --filter until=168h && docker image prune -f'; t $(( $? == 0 )) "… Meldung nennt den sicheren Aufräum-Befehl"

# ---- Bau schlägt fehl → nichts umgeschaltet, Protokoll genannt
touch "$T/build_fail"; : > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
( mstdn_to_ghostnode ) > "$T/stdout.log" 2>&1; rc=$?
t $(( rc != 0 )) "Bau fehlgeschlagen → Rückgabe ≠ 0"
has "$OUT" "Bau fehlgeschlagen – Mastodon läuft unverändert weiter. Protokoll: $MSTDN_BUILD_LOG" && ! has "$DC_LOG" 'BACKUP|^DC up'; t $(( $? == 0 )) "… Meldung mit Protokollpfad, kein Backup, kein Neustart"
has "$T/stdout.log" '20–30 Minuten' && has "$T/stdout.log" 'failed to solve'; t $(( $? == 0 )) "… vorher Hinweis auf 20–30 min, danach die letzten Zeilen des Bau-Protokolls"
mstdn_load; is "$MSTDN_SOURCE" "original" "… Quelle bleibt original"
cmp -s "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.original" && [ ! -e "$MSTDN_GN_BUILD_DIR" ]; t $(( $? == 0 )) "… Compose unverändert, Bau-Ordner aufgeräumt"
is "$(stat -c %a "$MSTDN_BUILD_LOG")" "600" "Bau-Protokoll 0600"
rm -f "$T/build_fail"

# ---- Bau gelingt, Backup schlägt fehl → nicht umgeschaltet (gebaut wird vorher – das berührt die laufende Instanz nicht)
BACKUP_RC=1; : > "$OUT"; : > "$DC_LOG"; : > "$MOCK_LOG"
( mstdn_to_ghostnode ) > "$T/stdout.log" 2>&1; rc=$?
t $(( rc != 0 )) "Backup fehlgeschlagen → nicht umgeschaltet"
has "$OUT" 'Backup fehlgeschlagen \(Code 1' && ! has "$DC_LOG" '^DC up'; t $(( $? == 0 )) "… kein Neustart"
mstdn_load; is "$MSTDN_SOURCE" "original" "… Quelle bleibt original"
cmp -s "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.original"; t $(( $? == 0 )) "… Compose unverändert"
WEBTAG=ghostnode/mastodon:v5.0.0-gn-${SHA1:0:12}; STTAG=ghostnode/mastodon-streaming:v5.0.0-gn-${SHA1:0:12}
has "$MOCK_LOG" "^nice -n 10 ionice -c 3 docker build -f $MSTDN_GN_BUILD_DIR/Dockerfile -t $WEBTAG --build-arg SOURCE_COMMIT=$SHA1 $MSTDN_GN_BUILD_DIR\$"; t $(( $? == 0 )) "Bau Web: nice/ionice, Dockerfile, lokaler Name, SOURCE_COMMIT"
has "$MOCK_LOG" "^nice -n 10 ionice -c 3 docker build -f $MSTDN_GN_BUILD_DIR/streaming/Dockerfile -t $STTAG $MSTDN_GN_BUILD_DIR\$"; t $(( $? == 0 )) "Bau Streaming: streaming/Dockerfile, gleicher Kontext"
has "$T/stdout.log" '20–30 Minuten'; t $(( $? == 0 )) "Ausgabe: Bau dauert 20–30 Minuten"
BACKUP_RC=0

# ---- Umschalten auf den Fork (Erfolg)
STRIP_RESULT=removed; : > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
mstdn_to_ghostnode > "$T/stdout.log" 2>&1; rc=$?
is "$rc" "0" "quelle ghostnode: umgeschaltet"
mstdn_load; is "$MSTDN_SOURCE|$MSTDN_GN_SHA|$MSTDN_GN_VERSION|$MSTDN_INSTALLED" "ghostnode|$SHA1|v5.0.0|v5.0.0" "… mastodon.conf: Quelle, Commit, Version (installiert bleibt v5.0.0)"
! has "$MOCK_LOG" '^nice .*docker build' && has "$OUT" 'schon gebaut \(Abbild-IDs geprüft\)'; t $(( $? == 0 )) "schon gebauter, geprüfter Stand wird wiederverwendet (kein zweiter Bau)"
! has "$MOCK_LOG" '^docker (pull|push|login)'; t $(( $? == 0 )) "keine Registry: kein pull/push/login für den Fork"
Y=$(cat "$MSTDN_COMPOSE_DIR/docker-compose.yml")
is "$(grep -c "^    image: $WEBTAG\$" <<<"$Y")/$(grep -c "^    image: $STTAG\$" <<<"$Y")/$(grep -c '^    pull_policy: never$' <<<"$Y")" "2/1/3" "Compose: web + sidekiq + streaming auf den lokalen Abbildern, pull_policy: never"
grep -q "^    image: $MSTDN_PG_IMAGE\$" <<<"$Y" && grep -q "^    image: $MSTDN_KV_IMAGE\$" <<<"$Y"; t $(( $? == 0 )) "Compose: PostgreSQL/Valkey unverändert fest (Tag + Digest)"
seq_ok=$(awk '/^BACKUP/{b=NR} /^DC up -d db redis/{u=NR} /SKIP_POST_DEPLOYMENT_MIGRATIONS=true web bundle exec rails db:migrate/{m1=NR} /^DC up -d --remove-orphans/{r=NR} /^DC run --rm -T web bundle exec rails db:migrate$/{m2=NR} /^CURL .*\/health/{h=NR}
   END{print (b && b<u && u<m1 && m1<r && r<m2 && m2<h) ? "ja" : "nein"}' "$DC_LOG")
is "$seq_ok" "ja" "Reihenfolge: Backup → DB → Migration (vor) → Neustart → Migration (nach) → /health"
has "$DC_LOG" "^CURL --noproxy \* -s -m 10 -H Host: social.example.org -H X-Forwarded-Proto: https http://127.0.0.1:18095/health" && has "$DC_LOG" 'http://127.0.0.1:18096/api/v1/streaming/health'; t $(( $? == 0 )) "Health: Web /health + Streaming-Health an den lokalen Ports"
mstdn_gn_pins_ok; t $(( $? == 0 )) "Pin-Prüfung (Abbild-IDs) für den Build: ok"
( MSTDN_GN_WEB_ID=sha256:$B64; mstdn_gn_pins_ok ); t $(( $? != 0 )) "Pin-Prüfung: andere Abbild-ID → abgelehnt"
( MSTDN_GN_SHA=TODO; mstdn_gn_pins_ok ); t $(( $? != 0 )) "Pin-Prüfung: ungültiger Commit → abgelehnt"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["source"]=="ghostnode" and d["source_sha"]==sys.argv[2][:12], d' "$MSTDN_STATE" "$SHA1"; t $(( $? == 0 )) "Status-JSON (Admin): source=ghostnode + kurzer Commit"
has "$DC_LOG" 'GN_SECTION=ghostnode-theme web bin/rails runner' && has "$DC_LOG" 'GN_SECTION=ghostnode-rollen web bin/rails runner' && ! has "$DC_LOG" 'GN_MODE=an'
t $(( $? == 0 )) "nach dem Umschalten: Look- und Rollen-Abschnitt aus dem eigenen CSS genommen (eingebaut), kein GN_MODE=an"
mstdn_load; is "$MSTDN_GN_ROLLEN_CSS" "1" "… entfernter Rollen-Abschnitt gemerkt (für „quelle original“)"

# ---- eigenes CSS nur im Original-Modus
: > "$DC_LOG"; mstdn_theme_apply an >/dev/null 2>&1
has "$DC_LOG" 'GN_SECTION=ghostnode-theme' && ! has "$DC_LOG" 'GN_MODE=an'; t $(( $? == 0 )) "ghostnode: theme an schreibt KEIN eigenes CSS (nur Abschnitt entfernen)"
: > "$DC_LOG"; ( MSTDN_SOURCE=original; mstdn_theme_apply an ) >/dev/null 2>&1
has "$DC_LOG" 'GN_MODE=an web bin/rails runner' && ! has "$DC_LOG" GN_SECTION; t $(( $? == 0 )) "original: theme an schreibt das eigene CSS wie bisher"
: > "$DC_LOG"; ( mstdn_rollen ) >/dev/null 2>&1
has "$DC_LOG" '-e GN_ROLLEN_CSS=0 web bin/rails runner'; t $(( $? == 0 )) "ghostnode: farben setzt Rollenfarben, aber ohne CSS-Abschnitt (GN_ROLLEN_CSS=0)"
: > "$DC_LOG"; ( MSTDN_SOURCE=original; mstdn_rollen ) >/dev/null 2>&1
has "$DC_LOG" '-e GN_ROLLEN_CSS=1 web bin/rails runner'; t $(( $? == 0 )) "original: farben schreibt den CSS-Abschnitt wie bisher (GN_ROLLEN_CSS=1)"
if command -v ruby >/dev/null; then
    RB_STUB=$T/stub.rb
    cat > "$RB_STUB" <<'RB'
require 'json'
F = ENV['GN_STATE']
class Setting
  def self.st; JSON.parse(File.read(F)); end
  def self.custom_css; st['css']; end
  def self.custom_css=(v); File.write(F, JSON.dump(st.merge('css' => v))); end
end
class UserRole; EVERYONE_ROLE_ID = -99; def self.where; self; end; def self.not(*); []; end; def self.method_missing(*); []; end; end
module Rails; class C; def delete(k); File.write(F + '.cache', k.to_s); end; end; def self.cache; C.new; end; end
eval(ENV['GN_CODE'])
RB
    rbcss() { ruby -rjson -e 'v = JSON.parse(File.read(ARGV[0]))["css"]; print(v.nil? ? "<nil>" : v)' "$T/rb.json"; }
    printf '%s' '{"css":".eigen { color: red; }\n\n/* >>> ghostnode-rollen */\n.x{}\n/* <<< ghostnode-rollen */\n\n/* >>> ghostnode-theme */\n.t{}\n/* <<< ghostnode-theme */\n"}' > "$T/rb.json"
    o=$(GN_STATE=$T/rb.json GN_CODE=$MSTDN_CSS_STRIP_RB GN_SECTION=ghostnode-rollen ruby "$RB_STUB" 2>&1)
    [ "$o" = GNSTRIP=removed ] && [[ "$(rbcss)" == ".eigen { color: red; }"*"ghostnode-theme"* ]] && [[ "$(rbcss)" != *ghostnode-rollen* ]]; t $(( $? == 0 )) "Ruby: nur der genannte Abschnitt wird entfernt, eigenes CSS des Admins bleibt"
    is "$(GN_STATE=$T/rb.json GN_CODE=$MSTDN_CSS_STRIP_RB GN_SECTION=ghostnode-rollen ruby "$RB_STUB" 2>&1)" "GNSTRIP=same" "Ruby: zweiter Lauf → unverändert"
    o=$(GN_STATE=$T/rb.json GN_CODE=$MSTDN_CSS_STRIP_RB GN_SECTION='x */ .evil' ruby "$RB_STUB" 2>&1); [[ "$o" == *GNSTRIP=bad* ]]; t $(( $? == 0 )) "Ruby: nur Abschnittsnamen ghostnode-* angenommen"
    printf '%s' '{"css":".eigen{}\n\n/* >>> ghostnode-rollen */\n.x{}\n/* <<< ghostnode-rollen */\n"}' > "$T/rb.json"
    o=$(GN_STATE=$T/rb.json GN_CODE=$(cat "$MSTDN_THEMES_DIR/mastodon-rollen.rb" | sed -n '/^A = /,$p') GN_ROLLEN_CSS=0 ruby "$RB_STUB" 2>&1)
    [[ "$o" == *"Abschnitt ghostnode-rollen entfernt"* ]] && [ "$(rbcss)" = '.eigen{}' ]; t $(( $? == 0 )) "mastodon-rollen.rb mit GN_ROLLEN_CSS=0: CSS-Abschnitt entfernt, nichts neu geschrieben"
fi

# ---- update: kein neuer signierter Commit → kein Neubau, laufendes Abbild bleibt
: > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
mstdn_gn_refresh >/dev/null 2>&1; rc=$?
is "$rc" "0" "update ohne neuen Commit: ok"
! has "$MOCK_LOG" '^docker build ' && ! has "$DC_LOG" 'BACKUP|^DC up' && has "$OUT" 'ist aktuell – kein Neubau'; t $(( $? == 0 )) "… kein Bau, kein Backup, kein Neustart"
mstdn_load; is "$MSTDN_GN_SHA" "$SHA1" "… Commit unverändert"

# ---- update: neuer signierter Commit derselben Version → bauen + umschalten, alter Build weg
( cd "$T/up" && echo "# zwei" >> GHOSTNODE.md && G commit -qam zwei ); SHA2=$(git -C "$T/up" rev-parse HEAD)
STRIP_RESULT=same; : > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
mstdn_gn_refresh >/dev/null 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_GN_SHA" "0|$SHA2" "update mit neuem Commit (gleiche Version): gebaut und umgeschaltet"
has "$MOCK_LOG" "docker build .* -t ghostnode/mastodon:v5.0.0-gn-${SHA2:0:12} " && has "$DC_LOG" BACKUP && grep -q "image: ghostnode/mastodon:v5.0.0-gn-${SHA2:0:12}" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; t $(( $? == 0 )) "… mit Backup, Compose auf dem neuen Build"
# nach erfolgreichem Umbau: nur Zwischenspeicher > 7 Tage und Abbilder OHNE Namen weg – nie „-a“, nie benannte Abbilder (laufender Stand, Rücknahme-Pins)
has "$MOCK_LOG" '^docker builder prune -f --filter until=168h$' && has "$MOCK_LOG" '^docker image prune -f$' && ! has "$MOCK_LOG" 'prune.* -a|prune -a|image rm .*ghostnode/mastodon:v5.0.0-gn-'"${SHA2:0:12}"; t $(( $? == 0 )) "… danach aufgeräumt: builder prune (älter 168h) + image prune (nur ohne Namen), kein -a, neuer Build nicht entfernt"
docker image inspect "ghostnode/mastodon:v5.0.0-gn-${SHA2:0:12}" >/dev/null 2>&1; t $(( $? == 0 )) "… neuer (laufender) Build noch vorhanden"
has "$MOCK_LOG" "^docker image rm $WEBTAG $STTAG\$" && ! docker image inspect "$WEBTAG" >/dev/null 2>&1; t $(( $? == 0 )) "… vorheriger Build entfernt (Platz)"

# ---- update: Fork bringt eine neuere Version derselben Hauptversion → Update in zwei Stufen (Backup, Migrationen, Prüfung)
( cd "$T/up" && verrb 5 0 1 > lib/mastodon/version.rb && G commit -qam v5.0.1 ); SHA501=$(git -C "$T/up" rev-parse HEAD)
cp -a "$MSTDN_CONF" "$T/conf.vorher"; cp "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.gn2"; rm -rf "$T/img.vorher"; cp -a "$MOCK_IMG" "$T/img.vorher"
gn_restore() { cp -a "$T/conf.vorher" "$MSTDN_CONF"; cp "$T/compose.gn2" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; rm -rf "$MOCK_IMG"; cp -a "$T/img.vorher" "$MOCK_IMG"; mstdn_load; }
: > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
mstdn_gn_refresh > "$T/up501.out" 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_GN_SHA|$MSTDN_INSTALLED|$MSTDN_GN_VERSION" "0|$SHA501|v5.0.1|v5.0.1" "update: Fork v5.0.0 → v5.0.1 gebaut, umgeschaltet, installiert = v5.0.1"
awk '/^BACKUP/{b=NR} /SKIP_POST_DEPLOYMENT_MIGRATIONS=true web bundle exec rails db:migrate/{p=NR} /^DC up -d --remove-orphans/{if(!u)u=NR} /^CURL .*health/{if(!h && u)h=NR} /^DC run --rm -T web bundle exec rails db:migrate$/{q=NR}
     END{exit !(b && p > b && u > p && h > u && q > h)}' "$DC_LOG"; t $(( $? == 0 )) "… Reihenfolge: Backup → Migrationen vor dem Neustart → Neustart → /health → Post-Deployment-Migrationen"
has "$T/up501.out" 'Update mit dem GhostNode-Fork: Mastodon v5.0.0 → v5.0.1'; t $(( $? == 0 )) "… Hinweis auf das Versions-Update"
gn_restore
# Stufe 1 schlägt fehl → sichere Rücknahme auf den bisherigen Build (v5.0.0)
touch "$T/migrate_fail"; : > "$OUT"; : > "$DC_LOG"
mstdn_gn_refresh >/dev/null 2>&1; rc=$?; rm -f "$T/migrate_fail"
mstdn_load; is "$rc|$MSTDN_GN_SHA|$MSTDN_INSTALLED" "1|$SHA2|v5.0.0" "Versions-Update, Stufe 1 fehlgeschlagen → zurück auf den bisherigen Build"
cmp -s "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.gn2" && has "$OUT" 'Zurückgenommen'; t $(( $? == 0 )) "… alte Compose-Datei, Meldung „Zurückgenommen“"
gn_restore
# Stufe 2 (Post-Deployment) schlägt fehl → KEINE Rücknahme (unsicher), neue Version bleibt, klare Meldung
touch "$T/post_fail"; : > "$OUT"; : > "$DC_LOG"
mstdn_gn_refresh >/dev/null 2>&1; rc=$?; rm -f "$T/post_fail"
mstdn_load; is "$rc|$MSTDN_GN_SHA|$MSTDN_INSTALLED" "1|$SHA501|v5.0.1" "Versions-Update, Post-Deployment-Migration fehlgeschlagen → neue Version bleibt aktiv"
has "$OUT" 'Rücknahme wäre hier unsicher' && ! has "$OUT" 'Zurückgenommen'; t $(( $? == 0 )) "… Meldung mit Grund + Backup-Pfad, keine Rücknahme"
gn_restore
# Fork älter als die installierte Version → abgelehnt (nie zurück)
( MSTDN_INSTALLED=v5.0.2; mstdn_save; : > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"; mstdn_gn_refresh >/dev/null 2>&1; echo "rc=$?" ) > "$T/old.out" 2>&1
grep -q '^rc=[1-9]' "$T/old.out" && has "$OUT" 'älter als die installierte Version' && ! has "$MOCK_LOG" '^docker build ' && ! has "$DC_LOG" BACKUP; t $(( $? == 0 )) "Fork älter als installiert → abgelehnt, kein Bau, kein Backup"
gn_restore
( cd "$MSTDN_GN_SRC" && git reset -q --hard "$SHA2" 2>/dev/null )   # Quelle auf den bisherigen Stand (für die folgenden Fälle)

# ---- Health schlägt fehl → Rücknahme, Instanz läuft wieder mit dem alten Build
( cd "$T/up" && verrb 5 0 0 > lib/mastodon/version.rb && G commit -qam "zurück auf 5.0.0" ); SHA3=$(git -C "$T/up" rev-parse HEAD)
HEALTH_BAD=1; : > "$OUT"; : > "$DC_LOG"
# (mit HEALTH_BAD ist jeder GhostNode-Build „krank“ – auch der alte; daher erst Rücknahme auf original prüfen: alter Stand = original)
( MSTDN_SOURCE=original; MSTDN_GN_SHA=''; MSTDN_GN_VERSION=''; MSTDN_GN_WEB_ID=''; MSTDN_GN_STREAM_ID=''; mstdn_save; cp "$T/compose.original" "$MSTDN_COMPOSE_DIR/docker-compose.yml"
  mstdn_to_ghostnode; echo "rc=$?" ) > "$T/hb.out" 2>&1
grep -q '^rc=1$' "$T/hb.out"; t $(( $? == 0 )) "Health-Fehler nach dem Umschalten → Rückgabe ≠ 0"
mstdn_load; is "$MSTDN_SOURCE|$MSTDN_GN_SHA" "original|" "… mastodon.conf zurück (original)"
cmp -s "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.original"; t $(( $? == 0 )) "… Compose-Datei zurück (offizielle Abbilder)"
awk '/^CURL .*18095\/health/ && !h {h=NR} /^DC up -d --remove-orphans/{u=NR} END{exit !(h && u > h)}' "$DC_LOG" && has "$OUT" 'Zurückgenommen – Mastodon läuft wieder mit: offizielle Abbilder' && ! has "$OUT" '^FAIL'
t $(( $? == 0 )) "… neu gestartet, /health wieder OK, Meldung „Zurückgenommen“"
ls "$MSTDN_COMPOSE_DIR"/.compose.vorher.* >/dev/null 2>&1; t $(( $? != 0 )) "… keine Reste der Sicherungskopie"
HEALTH_BAD=0
# gleiche Lage aus dem Fork heraus (Rücknahme auf den vorherigen Build): Migration schlägt fehl
mstdn_switch_vars ghostnode "$SHA2" v5.0.0 "$(docker image inspect -f '{{.Id}}' "ghostnode/mastodon:v5.0.0-gn-${SHA2:0:12}")" "$(docker image inspect -f '{{.Id}}' "ghostnode/mastodon-streaming:v5.0.0-gn-${SHA2:0:12}")"
mstdn_save; mstdn_files; cp "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.gn2"
touch "$T/migrate_fail"; : > "$OUT"; : > "$DC_LOG"
mstdn_gn_refresh >/dev/null 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_SOURCE|$MSTDN_GN_SHA" "1|ghostnode|$SHA2" "Migration schlägt fehl → zurück auf den vorherigen Build"
cmp -s "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.gn2" && has "$OUT" 'Migration \(vor dem Neustart\) fehlgeschlagen' && has "$OUT" 'Zurückgenommen'; t $(( $? == 0 )) "… alte Compose-Datei, Meldung mit Grund"
rm -f "$T/migrate_fail"
# danach klappt es (der schon gebaute Stand wird wiederverwendet – kein zweiter Bau)
: > "$OUT"; : > "$MOCK_LOG"
mstdn_gn_refresh >/dev/null 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_GN_SHA" "0|$SHA3" "nächstes update: umgeschaltet"
! has "$MOCK_LOG" '^docker build ' && has "$OUT" "ist schon gebaut"; t $(( $? == 0 )) "… geprüfter, schon gebauter Stand wiederverwendet (kein zweiter Bau)"

# ---- Abbilder verschwunden (prune) → derselbe Stand wird neu gebaut
docker image rm "ghostnode/mastodon:v5.0.0-gn-${SHA3:0:12}" >/dev/null; : > "$OUT"; : > "$MOCK_LOG"
mstdn_gn_refresh >/dev/null 2>&1; rc=$?
is "$rc" "0" "Abbilder fehlen bei gleichem Stand → neu gebaut"
has "$MOCK_LOG" '^nice .* docker build' && mstdn_gn_pins_ok; t $(( $? == 0 )) "… Abbild-IDs neu eingetragen, Prüfung ok"

# ---- „ghostnode update“ ruft mstdn_install: original → nichts vom Fork; ghostnode → Abgleich mit der Quelle
stub_install() {
    mstdn_preflight() { :; }; mstdn_docker() { :; }; mstdn_env_ensure() { return 1; }; pf_mastodon_prepare() { :; }; mstdn_env_tool_secrets() { :; }
    mstdn_nginx() { :; }; mstdn_cert() { :; }; mstdn_sso() { :; }; mstdn_unit() { echo UNIT >> "$DC_LOG"; }; mstdn_mascot_apply() { :; }; mstdn_backup_hook() { :; }
    mstdn_roles_sync() { :; }; mstdn_iftas_sync() { :; }; mstdn_check() { :; }
}
: > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
( stub_install; mstdn_gn_refresh() { echo REFRESH >> "$DC_LOG"; }; MSTDN_SOURCE=original; mstdn_save; mstdn_install ) >/dev/null 2>&1; rc=$?
is "$rc" "0" "install/update im Original-Modus läuft durch"
! has "$DC_LOG" 'REFRESH' && ! has "$MOCK_LOG" '^docker build ' && has "$DC_LOG" 'GN_MODE=an'; t $(( $? == 0 )) "… kein Abruf/Bau des Forks, eigenes CSS wie bisher"
grep -q "^    image: $MSTDN_IMAGE\$" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; t $(( $? == 0 )) "… Compose mit den festen offiziellen Abbildern"
mstdn_switch_vars ghostnode "$SHA3" v5.0.0 "$MSTDN_GN_WEB_ID" "$MSTDN_GN_STREAM_ID"; mstdn_load
sed -i "s/^MSTDN_SOURCE=.*/MSTDN_SOURCE='ghostnode'/" "$MSTDN_CONF"; mstdn_load
: > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"
( stub_install; mstdn_install ) >/dev/null 2>&1; rc=$?
is "$rc" "0" "install/update im GhostNode-Modus läuft durch"
has "$OUT" 'kein Neubau' && ! has "$MOCK_LOG" '^nice .* docker build' && ! has "$DC_LOG" 'GN_MODE=an' && has "$DC_LOG" '^DC pull -q db redis$' && ! has "$DC_LOG" '^DC pull -q$'; t $(( $? == 0 )) "… Quelle abgeglichen, kein Neubau, kein eigenes CSS, nur PostgreSQL/Valkey aus der Registry"
grep -q "^    image: ghostnode/mastodon:v5.0.0-gn-${SHA3:0:12}\$" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; t $(( $? == 0 )) "… Compose bleibt auf dem lokalen Build"
( stub_install; MSTDN_VERSION=v5.0.1; mstdn_install ) >/dev/null 2>&1
has "$OUT" 'Fest eingetragen ist Mastodon v5.0.1, der GhostNode-Build ist v5.0.0 – Mastodon bleibt auf v5.0.0'; t $(( $? == 0 )) "neuere feste Version im GhostNode-Modus → bleibt auf der Fork-Version (Hinweis)"
mstdn_load; is "$MSTDN_INSTALLED" "v5.0.0" "… installiert bleibt v5.0.0"

# ---- Status / Prüfung zeigen die Quelle
: > "$OUT"; S=$(mstdn_status 2>&1)
grep -q "Quelle:       GhostNode-Fork ${SHA3:0:12} (Mastodon v5.0.0)" <<<"$S"; t $(( $? == 0 )) "mastodon status: Quelle + kurzer Commit"
mstdn_check >/dev/null 2>&1; has "$OUT" "^OK Mastodon-Quelle: GhostNode-Fork ${SHA3:0:12}"; t $(( $? == 0 )) "check: Quelle + Abbild-IDs geprüft"
cp "$MSTDN_CONF" "$T/conf.bak"; sed -i "s/^MSTDN_GN_WEB_ID=.*/MSTDN_GN_WEB_ID='sha256:$A64'/" "$MSTDN_CONF"
: > "$OUT"; ( mstdn_check ) >/dev/null 2>&1; has "$OUT" '^FAIL Mastodon-Quelle GhostNode'; t $(( $? == 0 )) "check: veränderte lokale Abbilder → Fehler"
cp "$T/conf.bak" "$MSTDN_CONF"; mstdn_load
Q=$(mstdn_quelle_cmd status 2>&1); grep -q "Mastodon-Quelle: GhostNode-Fork" <<<"$Q" && grep -q "IDs geprüft" <<<"$Q"; t $(( $? == 0 )) "quelle status"

# ---- zurück auf original
( MSTDN_VERSION=v4.7.7; MSTDN_IMAGE=ghcr.io/mastodon/mastodon:v4.7.7@sha256:$A64; MSTDN_STREAMING_IMAGE=ghcr.io/mastodon/mastodon-streaming:v4.7.7@sha256:$B64; mstdn_to_original ) >/dev/null 2>&1
t $(( $? != 0 )) "quelle original mit älterer fester Version → abgelehnt (kein Rückschritt der Datenbank)"
mstdn_load; is "$MSTDN_SOURCE" "ghostnode" "… bleibt auf dem Fork"
MSTDN_GN_ROLLEN_CSS=1; mstdn_save; : > "$OUT"; : > "$DC_LOG"
mstdn_quelle_cmd original >/dev/null 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_SOURCE|$MSTDN_GN_SHA|$MSTDN_INSTALLED" "0|original||v5.0.0" "quelle original: zurück auf die offiziellen Abbilder"
cmp -s "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.original"; t $(( $? == 0 )) "… Compose wieder genau wie vorher"
has "$DC_LOG" BACKUP && has "$DC_LOG" 'db:migrate' && has "$DC_LOG" '18095/health'; t $(( $? == 0 )) "… gleicher Ablauf: Backup, Migrationen, /health"
has "$DC_LOG" 'GN_MODE=an web bin/rails runner' && has "$DC_LOG" '-e GN_ROLLEN_CSS=1 web bin/rails runner' && [ "$MSTDN_GN_ROLLEN_CSS" = 0 ]; t $(( $? == 0 )) "… Look und Rollen-Abzeichen wieder als eigenes CSS"
docker image inspect "ghostnode/mastodon:v5.0.0-gn-${SHA3:0:12}" >/dev/null 2>&1; t $(( $? == 0 )) "… GhostNode-Build bleibt für ein schnelles Zurück"
: > "$OUT"; mstdn_quelle_cmd original >/dev/null 2>&1; has "$OUT" 'nutzt schon die offiziellen Abbilder'; t $(( $? == 0 )) "quelle original zweimal → nichts zu tun"
# Wechsel zurück auf den Fork nutzt den gebauten Stand (kein neuer Bau)
: > "$OUT"; : > "$MOCK_LOG"; mstdn_quelle_cmd ghostnode >/dev/null 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_SOURCE|$MSTDN_GN_SHA" "0|ghostnode|$SHA3" "quelle ghostnode erneut: umgeschaltet"
! has "$MOCK_LOG" '^nice .* docker build'; t $(( $? == 0 )) "… ohne neuen Bau"
: > "$OUT"; mstdn_quelle_cmd ghostnode >/dev/null 2>&1; has "$OUT" 'läuft schon mit'; t $(( $? == 0 )) "quelle ghostnode zweimal → nichts zu tun"

# ---- bauen: nur bauen, nicht umschalten
( cd "$T/up" && echo "# vier" >> GHOSTNODE.md && G commit -qam vier ); SHA4=$(git -C "$T/up" rev-parse HEAD)
: > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"; ( mstdn_bauen_cmd ) > "$T/bau.out" 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_GN_SHA" "0|$SHA3" "bauen: gebaut, aber nicht umgeschaltet"
has "$MOCK_LOG" "docker build .*-gn-${SHA4:0:12}" && ! has "$DC_LOG" 'BACKUP|^DC up' && has "$T/bau.out" 'Einschalten: ghostnode mastodon quelle ghostnode'; t $(( $? == 0 )) "… mit Hinweis zum Einschalten, kein Neustart"

# ---- Verdrahtung: Hilfe, Vervollständigung, Windows-App-Katalog, Prüfung
grep -q '^           quelle \[status|original|ghostnode\]' "$RSRC" && grep -q '^           bauen  ' "$RSRC"; t $(( $? == 0 )) "Hilfe: mastodon quelle + bauen"
root_grep -q 'compgen -W "status install update remove logs admin register theme abzeichen farben rollen quelle bauen fetcher"' && root_grep -q 'compgen -W "status original ghostnode"'; t $(( $? == 0 )) "Tab-Vervollständigung: quelle/bauen + Werte"
grep -q "^C('mastodon-quelle', 'mastodon', .*'mastodon quelle {wert}', \[ENUM('wert', \['original', 'ghostnode'\])\], lang=True)" "$RSRC" && grep -q "^C('mastodon-quelle-status', .*'mastodon quelle status', nur_lesen=True)" "$RSRC" && grep -q "^C('mastodon-bauen', .*'mastodon bauen', lang=True)" "$RSRC"
t $(( $? == 0 )) "Windows-App-Katalog: quelle status (nur lesen), quelle original|ghostnode, bauen (lang)"
grep -q 'mstdn_gn_refresh || true' <<<"$(root_func mstdn_install)"; t $(( $? == 0 )) "update: GhostNode-Quelle wird bei jedem Mastodon-Update abgeglichen (Fehler halten nichts auf)"

# ---- Direkt-Anmeldung über GhostNode (Fork: GHOSTNODE_ONE_CLICK_SSO + ONE_CLICK_SSO_LOGIN; offizielle Abbilder unverändert)
for f in mstdn_env_get mstdn_env_line mstdn_env_put mstdn_sso_auto_on mstdn_one_click_env; do eval "$(root_func $f)"; done
: > "$MSTDN_ENV"; chmod 600 "$MSTDN_ENV"
MSTDN_SSO=1; MSTDN_SSO_AUTO=1
mstdn_one_click_env; is "$?" "0" "Direkt-Anmeldung: beim ersten Mal geändert (Neustart nötig)"
is "$(mstdn_env_get ONE_CLICK_SSO_LOGIN)/$(mstdn_env_get GHOSTNODE_ONE_CLICK_SSO)" "true/true" "Direkt-Anmeldung an: beide Schalter true"
mstdn_one_click_env; is "$?" "1" "Direkt-Anmeldung: zweimal = unverändert (kein Neustart)"
MSTDN_SSO_AUTO=0; mstdn_one_click_env
is "$(mstdn_env_get ONE_CLICK_SSO_LOGIN)/$(mstdn_env_get GHOSTNODE_ONE_CLICK_SSO)" "false/false" "sso aus: beide Schalter false"
MSTDN_SSO=0; MSTDN_SSO_AUTO=1; mstdn_one_click_env
is "$(mstdn_env_get GHOSTNODE_ONE_CLICK_SSO)" "false" "ohne eingerichtetes SSO: aus"
! grep -q '^OMNIAUTH_ONLY=' "$MSTDN_ENV"; t $(( $? == 0 )) "Direkt-Anmeldung setzt nie OMNIAUTH_ONLY (Passwort-Notzugang bleibt)"
grep -q 'mstdn_one_click_env || true' <<<"$(root_func mstdn_sso)"; t $(( $? == 0 )) "SSO-Einrichtung schreibt die Direkt-Anmeldung"
grep -q 'mstdn_one_click_env && mstdn_gn_on' <<<"$(root_func mstdn_sso_cmd)"; t $(( $? == 0 )) "sso an|aus: Schalter + Neustart im Fork-Modus"

# Upstream für den R8-Teil: lokales Wegwerf-Repo ohne Bezug zum Fork (kein Netz); der eigene Teil kommt in mstdnup_section.sh
MSTDN_UP_REPO=$T/up-none; MSTDN_UP_TMP=$T/upvar0; MSTDN_UP_SEEN=$T/upvar0/seen; mkdir -p "$MSTDN_UP_TMP"
G init -q -b main "$MSTDN_UP_REPO"; ( cd "$MSTDN_UP_REPO" && mkdir -p lib/mastodon && verrb 4 0 0 > lib/mastodon/version.rb && G add . && G commit -q -m "Mastodon 4.0.0" && G tag -a v4.0.0 -m v4.0.0 )
. "$HERE/lib/mstdnr8_section.sh"
. "$HERE/lib/mstdnup_section.sh"

echo "mstdnfork_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
