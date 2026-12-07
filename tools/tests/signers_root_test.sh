#!/usr/bin/env bash
# shellcheck disable=SC2034
# SPDX-License-Identifier: AGPL-3.0-only
# Tests: Einrichtung der Update-Signaturschlüssel – ein Ordner statt Datei (oder eine Datei ohne gültigen Eintrag) darf nicht als
# „eingerichtet“ gelten und muss in „ghostnode check“ als Fehler erscheinen. Nur Mocks. Aufruf: bash tools/tests/signers_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
for f in signing_file_ok signing_configured signing_problems; do eval "$(root_func $f)"; done
declare -F signing_file_ok signing_configured signing_problems >/dev/null; t $(( $? == 0 )) "Funktionen gefunden"
UPDATE_SIGNERS=$T/update-signers; UPDATE_GPG_KEYS=$T/update-keys.asc
K='ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGUe0gk6/ngQq62pc73xbivYTzxwaoK6HTL+4jh4JdeA test'

signing_configured; t $(( $? != 0 )) "nichts eingerichtet → nicht eingerichtet"
[ -z "$(signing_problems)" ]; t $(( $? == 0 )) "nichts eingerichtet → kein Fehler (nur Hinweis in check)"

mkdir "$UPDATE_SIGNERS"
signing_configured; t $(( $? != 0 )) "Ordner statt Datei → NICHT eingerichtet (früher fälschlich ja)"
signing_problems | grep -q 'ist ein Ordner statt einer Datei'; t $(( $? == 0 )) "Ordner → Fehlermeldung mit Lösung"
rmdir "$UPDATE_SIGNERS"

: > "$UPDATE_SIGNERS"
signing_configured; t $(( $? != 0 )) "leere Datei → nicht eingerichtet"
echo "# nur Kommentar" > "$UPDATE_SIGNERS"
signing_configured; t $(( $? == 0 )) "Datei mit Inhalt → eingerichtet"
signing_problems | grep -q 'keinen gültigen Eintrag'; t $(( $? == 0 )) "Datei ohne Schlüssel-Zeile → Fehler"

echo "besitzerin namespaces=\"git\" $K" > "$UPDATE_SIGNERS"
signing_configured && [ -z "$(signing_problems)" ]; t $(( $? == 0 )) "gültiger Eintrag mit namespaces=\"git\" → eingerichtet, kein Fehler"
echo "besitzerin $K" > "$UPDATE_SIGNERS"
[ -z "$(signing_problems)" ]; t $(( $? == 0 )) "gültiger Eintrag ohne namespaces → kein Fehler"

rm -f "$UPDATE_SIGNERS"; mkdir "$UPDATE_GPG_KEYS"
signing_problems | grep -q "update-keys.asc ist ein Ordner"; t $(( $? == 0 )) "GPG-Schlüssel als Ordner → Fehler"
rmdir "$UPDATE_GPG_KEYS"

grep -q 'signing_problems' "$HERE/../../server/module/28-check.sh"; t $(( $? == 0 )) "ghostnode check meldet Einrichtungsfehler"

echo "signers_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
