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
echo "emptyset_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
