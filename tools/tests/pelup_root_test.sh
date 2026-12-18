#!/usr/bin/env bash
# shellcheck disable=SC2034
# SPDX-License-Identifier: AGPL-3.0-only
# Tests: Panel hängt im Laravel-Wartungsmodus (artisan down ohne up) – Selbstheilung bei „ghostnode pelican update“ und
# Anzeige/Befehl „ghostnode pelican wartung“. Nur Mocks (kein Panel). Aufruf: bash tools/tests/pelup_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
OUT=$T/out.log
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
eval "$(root_func pel_is_down)"; eval "$(root_func pel_up_if_stuck)"
declare -F pel_is_down pel_up_if_stuck >/dev/null; t $(( $? == 0 )) "Funktionen gefunden"
PEL_DIR=$T/p; mkdir -p "$PEL_DIR/storage/framework" "$PEL_DIR/vendor"; : > "$PEL_DIR/vendor/autoload.php"
UP_OK=1
pel_artisan() { echo "artisan $*" >> "$T/act.log"; [ "$1" = up ] && [ "$UP_OK" = 1 ] && rm -f "$PEL_DIR/storage/framework/down"; return 0; }

# nicht im Wartungsmodus: nichts tun
: > "$OUT"; : > "$T/act.log"; PEL_PANEL_INSTALLED=1.0; PEL_PANEL_VERSION=1.0
pel_up_if_stuck; t $(( $(wc -c < "$T/act.log") == 0 )) "ohne Wartungsmodus: kein artisan-Aufruf"
# hängt nach fertigem Update: wieder einschalten
: > "$PEL_DIR/storage/framework/down"; : > "$OUT"; : > "$T/act.log"
pel_up_if_stuck; grep -q '^artisan up' "$T/act.log"; t $(( $? == 0 )) "hängender Wartungsmodus: artisan up"
[ ! -f "$PEL_DIR/storage/framework/down" ]; t $(( $? == 0 )) "danach nicht mehr im Wartungsmodus"
grep -q '^OK Panel war im Wartungsmodus' "$OUT"; t $(( $? == 0 )) "Meldung: wieder eingeschaltet"
# Update nicht fertig (andere Version): NICHT einschalten
: > "$PEL_DIR/storage/framework/down"; : > "$OUT"; : > "$T/act.log"; PEL_PANEL_INSTALLED=0.9
pel_up_if_stuck; t $(( $(wc -c < "$T/act.log") == 0 )) "Update nicht fertig: Panel bleibt aus (kein halbes Update online)"
grep -q '^WARN Panel steht im Wartungsmodus, Update aber nicht fertig' "$OUT"; t $(( $? == 0 )) "Warnung bei unfertigem Update"
# up scheitert: Warnung
PEL_PANEL_INSTALLED=1.0; UP_OK=0; : > "$OUT"
pel_up_if_stuck; grep -q '^WARN Panel bleibt im Wartungsmodus' "$OUT"; t $(( $? == 0 )) "up scheitert: Warnung mit Protokoll-Hinweis"
# ohne vendor/: nicht einschalten
UP_OK=1; rm -f "$PEL_DIR/vendor/autoload.php"; : > "$OUT"; : > "$T/act.log"
pel_up_if_stuck; t $(( $(wc -c < "$T/act.log") == 0 )) "ohne vendor/autoload.php: nicht einschalten"

# ---- Composer für Panel-Plugins: geprüftes composer.phar in $PEL_BIN UND im normalen PATH, idempotent
eval "$(root_func pel_composer)"
FAKE=$T/fake.phar; echo "composer-attrappe" > "$FAKE"; PEL_COMPOSER_SHA256=$(sha256sum "$FAKE" | cut -d' ' -f1); PEL_COMPOSER_VERSION=9.9.9
PEL_BIN=$T/pelbin; PEL_COMPOSER_GLOBAL=$T/usrlocal/bin/composer; : > "$T/fetch.log"
pel_fetch() { echo "fetch $1" >> "$T/fetch.log"; cp "$FAKE" "$3"; }
: > "$OUT"; pel_composer
[ -x "$PEL_BIN/composer" ] && [ -x "$PEL_COMPOSER_GLOBAL" ] && cmp -s "$FAKE" "$PEL_COMPOSER_GLOBAL" && [ "$(wc -l < "$T/fetch.log")" = 1 ] && grep -q 'download/9.9.9/composer.phar' "$T/fetch.log"; t $(( $? == 0 )) "Composer: beide Orte (Panel-bin + /usr/local/bin) mit EINEM geprüften Download"
: > "$T/fetch.log"; pel_composer; t $(( $(wc -c < "$T/fetch.log") == 0 )) "Composer: zweiter Lauf (ghostnode update) lädt nichts neu"
echo kaputt > "$PEL_COMPOSER_GLOBAL"; pel_composer; cmp -s "$FAKE" "$PEL_COMPOSER_GLOBAL" && [ "$(wc -l < "$T/fetch.log")" = 1 ]; t $(( $? == 0 )) "Composer: abweichende Datei im PATH wird durch den geprüften Stand ersetzt"
grep -qE '^PEL_COMPOSER_VERSION=[0-9]+\.[0-9]+\.[0-9]+ ' "$HERE/../../server/module/30-pelican.sh" && grep -qE '^PEL_COMPOSER_SHA256=[0-9a-f]{64}$' "$HERE/../../server/module/30-pelican.sh"; t $(( $? == 0 )) "Composer: Version + SHA-256 fest oben im Modul"
unset -f pel_fetch

# ---- GhostSocial API: Rechte-Reparatur des Code-Ordners (sa_code_perms) – Elternordner im Besitz eines anderen Benutzers
eval "$(root_func sa_code_perms)"
declare -F sa_code_perms >/dev/null; t $(( $? == 0 )) "sa_code_perms gefunden"
SA_DIR=$T/opt/ghostnode/socialapi; SA_USER=gn-social; mkdir -p "$SA_DIR"; : > "$SA_DIR/app.js"
OWN_DIR=$T/opt/ghostnode
stat() { case "$*" in *"%u"*"$OWN_DIR") [ -e "$T/fixed" ] && echo 0 || echo 1001 ;; *"%U:%G"*) echo "ghostnode:ghostnode" ;; *"%u"*) echo 0 ;; *) command stat "$@" ;; esac; }
chown() { echo "chown $*" >> "$T/perm.log"; [ "$2" = "$OWN_DIR" ] && : > "$T/fixed"; return 0; }
chmod() { echo "chmod $*" >> "$T/perm.log"; return 0; }
id() { return 0; }
runuser() { shift 3; [ -e "$T/fixed" ]; }
: > "$OUT"; : > "$T/perm.log"; sa_code_perms; rc=$?
grep -q "^chown root:root $OWN_DIR$" "$T/perm.log"; t $(( $? == 0 )) "fremder Elternordner wird wieder root:root"
grep -q "^WARN Sicherheit: $OWN_DIR gehörte ghostnode:ghostnode" "$OUT"; t $(( $? == 0 )) "Warnung nennt Ordner und alten Besitzer"
grep -q "^chmod go-w,o+x $OWN_DIR$" "$T/perm.log"; t $(( $? == 0 )) "Elternordner: nur durchgängig, nie beschreibbar für andere"
! grep -q "chmod .*777\|chmod .*o+w\|chmod .*a+w" "$T/perm.log"; t $(( $? == 0 )) "nie Schreibrechte für andere"
t $(( rc == 0 )) "danach kann der Dienst-Benutzer app.js lesen"
unset -f stat chown chmod id runuser

# Mastodon: „rollen“ bleibt der Abgleich mit der Webseite, Farben laufen über „farben“ (Regression 2026-12-07)
[ "$(grep -c '^        rollen|roles)' "$(root_src_file)")" = 1 ] && grep -q '^        rollen|roles) mstdn_roles_sync full' "$(root_src_file)"; t $(( $? == 0 )) "mastodon rollen = Abgleich mit der Webseite (nicht überdeckt)"
grep -q '^        farben|rollenfarben) .*mstdn_rollen' "$(root_src_file)"; t $(( $? == 0 )) "mastodon farben = Rollen-Farben"
# Befehl + Hilfe vorhanden
grep -q 'wartung|maintenance)' "$(root_src_file)"; t $(( $? == 0 )) "Befehl „pelican wartung“ vorhanden"
echo "pelup_root_test: $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
