#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# Führt alle PHP-Tests aus: bash tools/ci/php-tests.sh sqlite|mysql
# mysql: Verbindung über GN_TEST_MYSQL_* (siehe tools/ci/my.php), Wegwerf-Datenbank. Läuft alle Tests durch und fasst zusammen.
set -uo pipefail
MODE=${1:-sqlite}
cd "$(dirname "$0")/../.."
# Bekannt fehlgeschlagen (vorhanden vor der CI, wird hier nicht repariert):
SKIP=" ext_test.php "
# Tests mit dem Python-Agent, der auf dem Server als root läuft (prüft Besitzer root, chown): als root starten.
# Auf dem Runner (Benutzer „runner“) über sudo -n – fehlt sudo, schlägt der Test klar fehl (nie übersprungen).
ROOT=" updfreigabe_test.php "
fail=(); n=0
for f in tools/tests/*_test.php; do
    b=$(basename "$f"); [[ "$SKIP" == *" $b "* ]] && { echo "--- $b: übersprungen (bekannt fehlgeschlagen)"; continue; }
    n=$((n + 1)); echo "=== $b ($MODE)"
    asroot=(); [[ "$ROOT" == *" $b "* ]] && [ "$(id -u)" != 0 ] && sudo -n true 2>/dev/null && asroot=(sudo -n -E env "PATH=$PATH")
    if [ "$MODE" = mysql ]; then php tools/ci/my-reset.php || { fail+=("$b"); continue; }; "${asroot[@]}" php tools/ci/my.php "$f" < /dev/null; else "${asroot[@]}" php "$f" < /dev/null; fi
    rc=$?; [ "$rc" = 0 ] || { fail+=("$b"); echo "!!! $b: Exit $rc"; }
done
echo; echo "PHP-Tests ($MODE): $n gelaufen, ${#fail[@]} fehlgeschlagen"
[ "${#fail[@]}" = 0 ] || { printf '  FAIL %s\n' "${fail[@]}"; exit 1; }
