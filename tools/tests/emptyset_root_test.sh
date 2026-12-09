#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# Regression (2026-12-09): Listen-Funktionen dürfen bei fehlendem Ordner nie mit Fehlercode enden – unter set -e/pipefail und der
# Fehlerfalle brach sonst „ghostnode check“ (upk_keys | wc -l) bzw. das Anmeldebild (motd_noise_files in <( )) mit „Abbruch“ ab.
REPO=$(cd "$(dirname "$0")/../.." && pwd)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
fn() { sed -n "/^$2() {/,/^}/p;/^$2() { .*}/p" "$REPO/server/module/$1" | head -n 40; }
out=$(bash -c "set -eo pipefail; UPK_DIR=$T/fehlt; $(fn 15-freigabe.sh upk_keys | head -n1)
n=\$(upk_keys | wc -l); echo ok:\$n" 2>&1)
[ "$out" = "ok:0" ]; t $(( $? == 0 )) "upk_keys ohne Ordner: Erfolg, 0 Einträge (bekommen: $out)"
out=$(bash -c "set -eo pipefail; FG_DIR=$T/fehlt; $(fn 15-freigabe.sh fg_keys | head -n1)
n=\$(fg_keys | wc -l); echo ok:\$n" 2>&1)
[ "$out" = "ok:0" ]; t $(( $? == 0 )) "fg_keys ohne Ordner: Erfolg, 0 Einträge (bekommen: $out)"
mkdir -p "$T/motd"; printf '#!/bin/sh\n' > "$T/motd/99-fremd"; chmod 755 "$T/motd/99-fremd"
out=$(bash -c "set -eEo pipefail; trap 'echo ABBRUCH' ERR; MOTD_DIR=$T/motd; MOTD_FILE=$T/motd/05-ghostnode; MOTD_NOISE=(10-help-text); $(fn 60-motd.sh motd_noise_files); motd_noise_files; echo ok" 2>&1)
[ "$out" = "ok" ]; t $(( $? == 0 )) "motd_noise_files ohne Treffer: kein Fehlercode, keine Fehlerfalle (bekommen: $out)"
# Nextcloud: fehlende version.php bzw. info.xml darf unter pipefail nicht abbrechen (61-nextcloud.sh, 2026-12-09)
grep -q "| head -1) || kept=\"\"" "$REPO/server/module/61-nextcloud.sh"; t $(( $? == 0 )) "Nextcloud: kept-Abfrage abgesichert"
grep -q "| head -1) || d=\"\"" "$REPO/server/module/61-nextcloud.sh"; t $(( $? == 0 )) "Nextcloud: info.xml-Abfrage abgesichert"
out=$(bash -c "set -eo pipefail; kept=\$(sed -n 's/x/y/p' $T/fehlt/version.php 2>/dev/null | head -1) || kept=''; echo ok:\$kept" 2>&1)
[ "$out" = "ok:" ]; t $(( $? == 0 )) "Muster: sed auf fehlende Datei mit || bricht nicht ab (bekommen: $out)"
# gn_path_traverse: macht nur Durchgang auf, keine Schreibrechte
mkdir -p "$T/a/b/c"; chmod 0750 "$T/a" "$T/a/b"; chmod 0770 "$T/a/b"
eval "$(sed -n '/^gn_path_traverse() {/,/^}/p' "$REPO/server/module/02-sec94.sh")"
gn_path_traverse "$T/a/b/c"
[ "$(stat -c %a "$T/a")" = 751 ] && [ "$(stat -c %a "$T/a/b")" = 751 ]; t $(( $? == 0 )) "gn_path_traverse: o+x gesetzt, Gruppe/Andere nicht schreibbar ($(stat -c %a "$T/a") $(stat -c %a "$T/a/b"))"
grep -q "pel_composer\n*" "$REPO/server/module/30-pelican.sh" && grep -q "^    pel_bin_access$" "$REPO/server/module/30-pelican.sh"; t $(( $? == 0 )) "Pelican: Zugriff auf Composer wird vor dem Panel-Update geprüft"
echo "emptyset_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
