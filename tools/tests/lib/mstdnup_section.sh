# shellcheck shell=bash disable=SC2034,SC2317,SC2154
# Auto-Update aus Upstream (Besitzerin 2026-12-20: „automatisch heißt ohne dass ich was machen muss“): wird von mstdnfork_root_test.sh nach dem R8-Teil
# eingebunden und nutzt dessen Umgebung (Attrappen für Docker/curl/Backup, Wegwerf-Repos). Kein Netz: Upstream und Fork sind lokale Git-Repos.
# Geprüft: Patch nachts, Minor nur Freitag (oder mit „### Security“), Major nie, -rc ignoriert, kein Nachfolger/verschobener Tag abgelehnt, Konflikt →
# Abbruch + Meldung, Health-Fehler → Rücknahme, ohne update-signers läuft der Upstream-Weg, neuer Fork-Code kommt nie ohne Freigabe, Fork-Freigabe neben dem
# lokalen Merge, Abschluss: Ablauf-Reihenfolge, Arbeitsordner weg, Zustand/Status.
echo "-- Auto-Update aus Upstream"
mstdn_state() { :; }
mstdn_web_log() { printf '%s %s\n' "$1" "$2" >> "$T/weblog"; }
UPM=$T/upm; UPF=$T/upf; : > "$T/weblog"
U() { G -C "$UPM" "$@"; }
FK() { G -C "$UPF" "$@"; }
upcommit() {   # upcommit MAJOR MINOR PATCH MSG → neuer Commit im Wegwerf-Upstream (version.rb), sonst Änderungen vorher gemacht
    ( cd "$UPM" && verrb "$1" "$2" "$3" > lib/mastodon/version.rb && G add -A && G commit -q -m "$4" )
}
changelog() {   # changelog VERSION SECURITY(0|1) → CHANGELOG.md dieser Version (Mastodon-Format)
    printf '# Changelog\n\nAll notable changes to this project will be documented in this file.\n\n## [%s] - 2026-02-01\n\n%s### Fixed\n\n- x\n' "$1" "$([ "$2" = 1 ] && printf '### Security\n\n- Fix y\n\n')" > "$UPM/CHANGELOG.md"
}
rm -rf "$UPM" "$UPF"
G init -q -b main "$UPM"
( cd "$UPM" && mkdir -p lib/mastodon streaming && echo 'FROM scratch' > Dockerfile && echo 'FROM scratch' > streaming/Dockerfile && printf 'line1\nline2\nline3\nline4\nline5\nline6\nline7\n' > app.txt )
changelog 5.0.0 0; upcommit 5 0 0 "Mastodon 5.0.0"; U tag -a v5.0.0 -m "v5.0.0"
C500=$(U rev-parse HEAD)
G clone -q -b main "$UPM" "$UPF"; FK checkout -q -b ghostnode
( cd "$UPF" && echo '# GhostNode' > GHOSTNODE.md && sed -i 's/^line7$/line7-fork/' app.txt && G commit -qam "GhostNode: eigene Änderung" )
FB=$(FK rev-parse HEAD)   # vom Besitzer freigegebener Fork-Stand = Basis
# Server-Umgebung: eigener Fork-Ordner, eigener Upstream, eigener Arbeitsordner
MSTDN_GN_REPO=$UPF; MSTDN_GN_SRC=$T/opt/up-src; MSTDN_UP_REPO=$UPM; MSTDN_UP_TMP=$T/upvar; MSTDN_UP_SEEN=$T/upvar/seen; mkdir -p "$MSTDN_UP_TMP"
GN_ALLOW_UNSIGNED=1; MSTDN_GN_TAGMODE=auto; MSTDN_AUTOUP=1; MSTDN_AUTOUP_HOLD=''; MSTDN_AUTOUP_HOLD_UP=''; MSTDN_UP_MAJOR_NOTE=''
mstdn_switch_vars original "" "" "" "" ""; MSTDN_INSTALLED=v5.0.0; mstdn_save; : > "$MSTDN_ENV"; chmod 600 "$MSTDN_ENV"; mstdn_files
GN_ALLOW_UNSIGNED=0; UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/none   # keine Signaturschlüssel, kein --unsigned: die erste Umschaltung (wer den Befehl als root aufruft, gibt frei) geht trotzdem
mstdn_to_ghostnode > "$T/up_start.out" 2>&1; mstdn_load
is "$MSTDN_SOURCE|$MSTDN_GN_SHA|$MSTDN_GN_BASE|$MSTDN_INSTALLED" "ghostnode|$FB||v5.0.0" "Grundstand: freigegebener Fork-Stand läuft (ohne lokalen Merge)"
GN_ALLOW_UNSIGNED=0; UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/none   # ab hier: KEINE Signaturschlüssel eingerichtet
runup() { : > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"; : > "$T/weblog"; mstdn_autoup_run "${1:-auto}" >/dev/null 2>&1; UPRC=$?; mstdn_load; }
nobuild() { ! has "$DC_LOG" 'BACKUP|pg_dump|db:migrate|^DC up' && ! has "$MOCK_LOG" '^docker build |^nice'; }
workdirs() { ls -d "$MSTDN_UP_TMP"/mastodon-merge.* 2>/dev/null | wc -l; }

# ---- nichts Neues, ohne Schlüssel: neuer Zustand statt „ohne_signatur“
runup
is "$UPRC|$(mstdn_autoup_get tick)" "0|aktuell" "ohne update-signers: nichts Neues → Zustand aktuell (kein Sonderzustand ohne Schlüssel mehr nötig)"
nobuild; t $(( $? == 0 )) "… kein Backup, kein Bau"
is "$(workdirs)" "0" "… Arbeitsordner wieder gelöscht"

# ---- Patch (gleiches X.Y, höheres Z) = Sicherheits-Update: in der nächsten Nacht, auch ohne update-signers
( cd "$UPM" && sed -i 's/^line1$/line1-up/' app.txt ); changelog 5.0.1 1; upcommit 5 0 1 "Mastodon 5.0.1"; U tag -a v5.0.1 -m "v5.0.1"
C501=$(U rev-parse HEAD)
MSTDN_AUTOUP_DAY=$OTHER   # kein Freitag
CONF_BEFORE=$(cat "$MSTDN_COMPOSE_DIR/docker-compose.yml")
runup
L1=$MSTDN_GN_SHA
is "$UPRC|$(mstdn_autoup_get result)|$(mstdn_autoup_get kind)" "0|ok|security" "Patch 5.0.1 (kein Freitag, keine Schlüssel): ausgerollt als Sicherheits-Update"
is "$(git -C "$MSTDN_GN_SRC" rev-parse "$L1^1")|$(git -C "$MSTDN_GN_SRC" rev-parse "$L1^2")|$(git -C "$MSTDN_GN_SRC" rev-list --parents -n1 "$L1" | wc -w)" "$FB|$C501|3" "… laufender Commit = lokaler Merge: Eltern = Basis + aufgelöster Tag-Commit (peeled, nicht das Tag-Objekt)"
is "$MSTDN_GN_BASE|$MSTDN_GN_UP|$MSTDN_INSTALLED|$MSTDN_GN_VERSION" "$FB|v5.0.1|v5.0.1|v5.0.1" "… Basis, Upstream-Tag, Version gemerkt"
is "$(git -C "$MSTDN_GN_SRC" rev-parse refs/gn/lokal)|$(git -C "$MSTDN_GN_SRC" rev-parse HEAD)" "$L1|$FB" "… Merge-Commit als Ref refs/gn/lokal festgehalten; HEAD/Zweig der Quelle unberührt"
git -C "$MSTDN_GN_SRC" show "$L1:app.txt" | grep -qx 'line1-up' && git -C "$MSTDN_GN_SRC" show "$L1:app.txt" | grep -qx 'line7-fork'; t $(( $? == 0 )) "… Inhalt = Fork-Änderung + Upstream-Änderung"
grep -q "^v5.0.1 $C501\$" "$MSTDN_UP_SEEN"; t $(( $? == 0 )) "… Tag + Commit im Merkbuch festgehalten"
has "$T/weblog" "autoup Upstream-Update v5.0.1 \(security\) ausgewählt: Tag-Commit $C501"; t $(( $? == 0 )) "… Tag-Commit im Protokoll der Webseite genannt"
has "$T/weblog" 'autoup Automatisches Update \(security\): .*Upstream Mastodon v5.0.1.*Prüfung bestanden'; t $(( $? == 0 )) "… Meldung „ok“ an die Webseite"
b=$(grep -n '^BACKUP' "$DC_LOG" | head -1 | cut -d: -f1); d=$(grep -n 'pg_dump' "$DC_LOG" | head -1 | cut -d: -f1); m=$(grep -n 'db:migrate' "$DC_LOG" | head -1 | cut -d: -f1); h=$(grep -n 'actor' "$DC_LOG" | head -1 | cut -d: -f1)
[ -n "$b" ] && [ -n "$d" ] && [ -n "$m" ] && [ -n "$h" ] && [ "$b" -lt "$d" ] && [ "$d" -lt "$m" ] && [ "$m" -lt "$h" ]; t $(( $? == 0 )) "… dieselbe Kette wie R8: Backup → Datenbank-Sicherung → Migrationen → tiefe Prüfung"
is "$(mstdn_env_get SOURCE_TAG)|$(mstdn_env_get GHOSTSOZIAL_UPSTREAM)" "$FB|v5.0.1" "… Quell-Link zeigt den freigegebenen Fork-Stand (der Merge liegt nur lokal), Anzeige-Version v5.0.1"
is "$(mstdn_env_get GHOSTSOZIAL_UPSTREAM_TAG)|$(mstdn_env_get MASTODON_VERSION_METADATA)" "v5.0.1|ghostnode.fork-${FB:0:12}.upstream-v5.0.1" "… AGPL §13: Quell-Angabe nennt beide Teile (Fork-Commit + Upstream-Tag; Version im Fuß „+ghostnode.fork-….upstream-v5.0.1“)"
is "$(workdirs)" "0" "… Arbeitsordner wieder gelöscht"
[ ! -e "$MSTDN_GN_BUILD_DIR" ]; t $(( $? == 0 )) "… Bau-Ordner aufgeräumt"
grep -q "image: ghostnode/mastodon:v5.0.1-gn-${L1:0:12}" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; t $(( $? == 0 )) "… Compose auf dem neuen Build"
runup
is "$(mstdn_autoup_get tick)" "aktuell" "nächste Nacht: nichts Neues (laufender Stand = Tag 5.0.1 enthalten)"
nobuild; t $(( $? == 0 )) "… kein Bau"

# ---- Neuer Fork-Stand (Zweig ghostnode) wird automatisch übernommen: ohne Signatur, ohne Passkey, ohne Wartezeit – nur Fast-Forward
eval "$(declare -f curl | sed '1s/^curl /curl_up_base /')"
curl() { if [ -n "${BAD_UNLESS:-}" ] && ! grep -q "gn-${BAD_UNLESS:0:12}" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; then echo "Bad Gateway"; return 0; fi; curl_up_base "$@"; }
BAD_UNLESS=''
fkcommit() { ( cd "$UPF" && echo "$1" >> fork.txt && G add . && G commit -q -m "$2" ); FK rev-parse HEAD; }
# Schalter aus (Zentrale / autoupdate aus): nichts wird geholt, nichts übernommen
FP=$(fkcommit pause $'Fork: Pause-Test')
MSTDN_AUTOUP=0; mstdn_save; runup
is "$(mstdn_autoup_get tick)" "pausiert" "Schalter „Automatische Updates“ aus: pausiert"
! git -C "$MSTDN_GN_SRC" cat-file -e "$FP^{commit}" 2>/dev/null && nobuild && [ "$MSTDN_GN_SHA" = "$L1" ]; t $(( $? == 0 )) "… neuer Fork-Commit wird nicht einmal geholt, nichts gebaut"
MSTDN_AUTOUP=1; mstdn_save
# Force-Push: umgeschriebener Verlauf wird nie übernommen, nur Meldung (einmal)
FK branch -f vorher >/dev/null 2>&1
FK reset -q --hard "$C500"; ( cd "$UPF" && echo anders > umgeschrieben.txt && G add . && G commit -q -m "umgeschriebener Verlauf" ); FW=$(FK rev-parse HEAD)
runup
is "$(mstdn_autoup_get tick)" "verlauf_umgeschrieben" "Force-Push auf den Fork: Zustand verlauf_umgeschrieben"
has "$T/weblog" 'wurde umgeschrieben' && nobuild && [ "$MSTDN_GN_SHA" = "$L1" ] && [ "$(git -C "$MSTDN_GN_SRC" rev-parse HEAD)" = "$FB" ]; t $(( $? == 0 )) "… Meldung, nichts gebaut, HEAD der Quelle und laufender Stand unverändert"
runup; has "$T/weblog" 'umgeschrieben'; t $(( $? != 0 )) "… dieselbe Meldung nur einmal"
# zurück auf den ursprünglichen Verlauf + neue Commits: Fast-Forward wird übernommen (Fork hat noch Mastodon 5.0.0, laufend ist 5.0.1 → laufender Upstream-Tag wird auf den neuen Fork-Stand gelegt)
FK reset -q --hard "$FP"
FX=$(fkcommit zwei $'Fork: zweiter Commit\tmit Tab')
runup
LF1=$MSTDN_GN_SHA
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_BASE|$MSTDN_GN_UP|$MSTDN_INSTALLED" "0|ok|$FX|v5.0.1|v5.0.1" "neuer Fork-Stand ohne Signatur/Passkey/Wartezeit: sofort im nächsten Lauf übernommen (+ laufender Upstream-Tag v5.0.1 darauf gelegt)"
is "$(git -C "$MSTDN_GN_SRC" rev-parse "$LF1^1")|$(git -C "$MSTDN_GN_SRC" rev-parse "$LF1^2")" "$FX|$C501" "… lokaler Merge: Eltern = neuer Fork-Stand + Upstream-Tag-Commit"
has "$T/weblog" 'Neuer Fork-Stand ' && has "$T/weblog" 'autoup Commit: [0-9a-f]+ Fork: Pause-Test \(' && has "$T/weblog" 'autoup Commit: [0-9a-f]+ Fork: zweiter Commitmit Tab \('; t $(( $? == 0 )) "… Protokoll: alle neuen Commits mit Titel + Autor, Steuerzeichen (Tab) entfernt"
b=$(grep -n '^BACKUP' "$DC_LOG" | head -1 | cut -d: -f1); d=$(grep -n 'pg_dump' "$DC_LOG" | head -1 | cut -d: -f1); m=$(grep -n 'db:migrate' "$DC_LOG" | head -1 | cut -d: -f1)
[ -n "$b" ] && [ "$b" -lt "$d" ] && [ "$d" -lt "$m" ]; t $(( $? == 0 )) "… dieselbe Kette: Backup → Datenbank-Sicherung → Migrationen"
L1=$LF1; FB=$FX   # ab hier ist dieser Stand die Basis
# Bau schlägt fehl → nichts umgeschaltet, alter Stand läuft, Fork-Stand angehalten
FY=$(fkcommit drei $'Fork: dritter Commit')
touch "$T/build_fail"; runup; rm -f "$T/build_fail"
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_SHA|$MSTDN_AUTOUP_HOLD" "1|abgebrochen|$L1|${FY:0:12}" "Bau des neuen Fork-Stands scheitert: abgebrochen, alter Stand läuft, Stand angehalten"
! has "$DC_LOG" 'db:migrate|^DC up' ; t $(( $? == 0 )) "… keine Migration, kein Neustart"
runup; is "$(mstdn_autoup_get tick)" "angehalten" "… nächste Nacht: angehalten"
# Health-Check scheitert → Rücknahme auf den alten Stand
( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1; mstdn_load
BAD_UNLESS=$L1; runup; BAD_UNLESS=''
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_SHA|$MSTDN_GN_BASE" "1|zurueckgerollt|$L1|$FB" "Health-Check des neuen Fork-Stands scheitert: zurückgenommen, alter Stand läuft"
! has "$DC_LOG" 'pg_restore'; t $(( $? == 0 )) "… Datenbank nicht zurückgespielt (alter Stand antwortet)"
( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1; mstdn_load
runup
L1=$MSTDN_GN_SHA; FB=$FY
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_BASE" "0|ok|$FY" "nach freigeben: dritter Fork-Commit übernommen"

# ---- -rc/-beta werden ignoriert
( cd "$UPM" && G checkout -q -b rc "$C501" && upcommit 5 0 2 "rc" && U tag -a v5.0.2-rc.1 -m rc && U tag -a v5.1.0-beta.1 -m b && G checkout -q main ) 2>/dev/null
runup; nobuild && [ "$MSTDN_GN_SHA" = "$L1" ]; t $(( $? == 0 )) "-rc/-beta-Tags werden ignoriert"

# ---- kein Nachfolger / unabhängige Historie / verschobener Tag werden abgelehnt (auch am Freitag)
( cd "$UPM" && G checkout -q -b seite v5.0.0 2>/dev/null && upcommit 5 0 2 "5.0.2 auf der Seite (ohne 5.0.1)" && U tag -a v5.0.2 -m v5.0.2 \
  && G checkout -q --orphan orphan && G rm -rfq . && mkdir -p lib/mastodon && verrb 5 9 0 > lib/mastodon/version.rb && G add . && G commit -q -m "fremde Historie" && U tag -a v5.9.0 -m v5.9.0 && G checkout -q main -f )
MSTDN_AUTOUP_DAY=$TODAY
runup
nobuild && [ "$MSTDN_GN_SHA" = "$L1" ]; t $(( $? == 0 )) "Patch ohne die laufende Version als Vorfahr und Minor ohne gemeinsame Historie: nichts ausgerollt (auch am Freitag)"
has "$T/weblog" 'abgelehnt: kein Nachfolger der laufenden Upstream-Version v5.0.1' && has "$T/weblog" 'Upstream-Tag v5.0.2 abgelehnt' && has "$T/weblog" 'Upstream-Tag v5.9.0 abgelehnt'; t $(( $? == 0 )) "… beide Ablehnungen im Protokoll der Webseite"
n1=$(wc -l < "$T/weblog"); runup; has "$T/weblog" 'abgelehnt'; t $(( $? != 0 )) "… jede Ablehnung nur einmal gemeldet (Merkbuch)"
# verschobener Tag: gleicher Name, anderer Commit
( cd "$UPM" && G checkout -q -b neu "$C501" && upcommit 5 0 2 "5.0.2 neu" && U tag -f -a v5.0.2 -m v5.0.2 >/dev/null && G checkout -q main -f ) 2>/dev/null
runup; has "$T/weblog" 'verschobener Tag'; t $(( $? == 0 )) "Tag zeigt später auf einen anderen Commit: abgelehnt (verschobener Tag)"
nobuild; t $(( $? == 0 )) "… nichts gebaut"

# ---- Major nie automatisch: nur eine Meldung (einmal)
( cd "$UPM" && G checkout -q -b m6 "$C501" && upcommit 6 0 0 "Mastodon 6.0.0" && U tag -a v6.0.0 -m v6.0.0 && G checkout -q main -f ) 2>/dev/null
runup
is "$(mstdn_autoup_get tick)" "neue_hauptversion" "neue Hauptversion v6.0.0: Zustand neue_hauptversion"
has "$T/weblog" 'Neue Hauptversion von Mastodon: v6.0.0' && nobuild && [ "$MSTDN_GN_SHA" = "$L1" ]; t $(( $? == 0 )) "… nur eine Meldung, nichts gebaut, nichts ausgerollt"
runup; has "$T/weblog" 'Hauptversion'; t $(( $? != 0 )) "… die Meldung kommt nicht jede Nacht wieder"
runup jetzt; nobuild && [ "$MSTDN_GN_SHA" = "$L1" ]; t $(( $? == 0 )) "… auch „jetzt“ rollt keine Hauptversion aus"

# ---- Konflikt: abbrechen, alte Version läuft weiter, Meldung „Konflikt – Lead muss nachziehen“
( cd "$UPM" && G checkout -q -b p503 "$C501" && sed -i 's/^line7$/line7-up/' app.txt && changelog 5.0.3 0 && upcommit 5 0 3 "5.0.3 ändert dieselbe Zeile wie der Fork" && U tag -a v5.0.3 -m v5.0.3 && G checkout -q main -f ) 2>/dev/null
MSTDN_AUTOUP_DAY=$OTHER
cp "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.l1"
runup
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_SHA" "1|konflikt|$L1" "Konflikt beim Zusammenführen: Ergebnis konflikt, laufender Stand unverändert"
has "$T/weblog" 'autoup Konflikt – Lead muss nachziehen: Upstream Mastodon v5.0.3' && has "$T/weblog" 'app.txt'; t $(( $? == 0 )) "… Meldung im Protokoll der Webseite (mit Dateiname)"
nobuild && cmp -s "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$T/compose.l1"; t $(( $? == 0 )) "… kein Backup, kein Bau, kein Neustart, Compose unverändert"
is "$MSTDN_AUTOUP_HOLD_UP" "v5.0.3@${L1:0:12}" "… Release angehalten (nicht jede Nacht neu versucht)"
[ -z "$(git -C "$MSTDN_GN_SRC" for-each-ref refs/gn/neu)" ] && [ "$(workdirs)" = 0 ]; t $(( $? == 0 )) "… Kandidaten-Ref und Arbeitsordner aufgeräumt"
runup; is "$(mstdn_autoup_get tick)" "angehalten" "nächste Nacht: angehalten"
nobuild; t $(( $? == 0 )) "… kein Eingriff"
runup probelauf; has "$OUT" 'Probelauf: Upstream v5.0.3 lässt sich nicht mit dem laufenden Stand zusammenführen'; t $(( $? == 0 )) "Probelauf meldet den Konflikt, ändert nichts"
nobuild; t $(( $? == 0 )) "… ohne Eingriff"

# ---- Health-Check scheitert: Rücknahme, Stand + Merge-Ref unverändert
( cd "$UPM" && G checkout -q -b p504 "$C501" && sed -i 's/^line4$/line4-up/' app.txt && changelog 5.0.4 0 && upcommit 5 0 4 "Mastodon 5.0.4" && U tag -a v5.0.4 -m v5.0.4 && G checkout -q main -f ) 2>/dev/null
C504=$(U rev-parse v5.0.4^{commit})
BAD_UNLESS=$L1
runup probelauf; has "$OUT" 'Probelauf: würde Upstream v5.0.4 \(security'; t $(( $? == 0 )) "Probelauf: Zusammenführen ok, würde v5.0.4 ausrollen (nichts geändert)"
nobuild; t $(( $? == 0 )) "… ohne Eingriff"
runup
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_SHA|$MSTDN_INSTALLED" "1|zurueckgerollt|$L1|v5.0.1" "neuer Stand krank: zurückgenommen, alter Stand läuft, installiert v5.0.1"
! has "$DC_LOG" 'pg_restore'; t $(( $? == 0 )) "… Datenbank nicht zurückgespielt (alter Stand antwortet)"
is "$(git -C "$MSTDN_GN_SRC" rev-parse refs/gn/lokal)|$MSTDN_GN_UP|$MSTDN_AUTOUP_HOLD_UP" "$L1|v5.0.1|v5.0.4@${L1:0:12}" "… Merge-Ref/Upstream-Tag unverändert, v5.0.4 angehalten"
grep -q "image: ghostnode/mastodon:v5.0.1-gn-${L1:0:12}" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; t $(( $? == 0 )) "… Compose wieder auf dem alten Build"
BAD_UNLESS=''
( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1; mstdn_load
! grep -q ' X$' "$MSTDN_UP_SEEN" && grep -q "^v5.0.1 $C501\$" "$MSTDN_UP_SEEN" && [ -z "$MSTDN_AUTOUP_HOLD_UP" ]; t $(( $? == 0 )) "freigeben: Haltemarke weg, abgelehnte Tags werden neu geprüft (angenommene Einträge bleiben)"
runup
L2=$MSTDN_GN_SHA
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_BASE|$MSTDN_GN_UP|$MSTDN_INSTALLED" "0|ok|$FB|v5.0.4|v5.0.4" "nach freigeben: Patch 5.0.4 ausgerollt, Basis bleibt der freigegebene Fork-Stand"
is "$(git -C "$MSTDN_GN_SRC" rev-parse "$L2^1")|$(git -C "$MSTDN_GN_SRC" rev-parse "$L2^2")" "$L1|$C504" "… Merge auf den vorherigen lokalen Merge (Stand von heute ist Basis für morgen)"
git -C "$MSTDN_GN_SRC" show "$L2:app.txt" | grep -qx 'line1-up' && git -C "$MSTDN_GN_SRC" show "$L2:app.txt" | grep -qx 'line4-up' && git -C "$MSTDN_GN_SRC" show "$L2:app.txt" | grep -qx 'line7-fork'; t $(( $? == 0 )) "… Inhalt: Fork + 5.0.1 + 5.0.4"
! docker image inspect "ghostnode/mastodon:v5.0.1-gn-${L1:0:12}" >/dev/null 2>&1; t $(( $? == 0 )) "… vorheriger Build entfernt (Platz)"

# ---- Minor nur in der Nacht auf Freitag (außer „### Security“ im CHANGELOG des Tags)
( cd "$UPM" && G checkout -q -b m510 "$C504" && echo neu > neu.txt && changelog 5.1.0 0 && upcommit 5 1 0 "Mastodon 5.1.0" && U tag -a v5.1.0 -m v5.1.0 && G checkout -q main -f ) 2>/dev/null
C510=$(U rev-parse v5.1.0^{commit})
MSTDN_AUTOUP_DAY=$OTHER
runup; is "$(mstdn_autoup_get tick)" "wartet" "Minor 5.1.0 an einem anderen Tag als Freitag: wartet"
nobuild && [ "$MSTDN_GN_SHA" = "$L2" ]; t $(( $? == 0 )) "… kein Backup, kein Bau"
runup probelauf; has "$OUT" 'Probelauf: würde Upstream v5.1.0 \(normal'; t $(( $? == 0 )) "Probelauf nennt die Minor-Version (Wochentag egal)"
MSTDN_AUTOUP_DAY=$TODAY
runup
L3=$MSTDN_GN_SHA
is "$UPRC|$(mstdn_autoup_get result)|$(mstdn_autoup_get kind)|$MSTDN_INSTALLED|$MSTDN_GN_UP" "0|ok|normal|v5.1.0|v5.1.0" "Nacht auf Freitag: Minor 5.1.0 ausgerollt (normal)"
is "$(git -C "$MSTDN_GN_SRC" rev-parse "$L3^1")|$(git -C "$MSTDN_GN_SRC" rev-parse "$L3^2")|$MSTDN_GN_BASE" "$L2|$C510|$FB" "… Merge auf den laufenden Stand, Basis bleibt der Fork-Stand"
# Sicherheitshinweis im CHANGELOG zieht einen Minor vor
( cd "$UPM" && G checkout -q -b m520 "$C510" && changelog 5.2.0 1 && upcommit 5 2 0 "Mastodon 5.2.0" && U tag -a v5.2.0 -m v5.2.0 && G checkout -q main -f ) 2>/dev/null
MSTDN_AUTOUP_DAY=$OTHER
runup
L4=$MSTDN_GN_SHA
is "$UPRC|$(mstdn_autoup_get result)|$(mstdn_autoup_get kind)|$MSTDN_INSTALLED" "0|ok|security|v5.2.0" "Minor 5.2.0 mit „### Security“ im CHANGELOG: schon in der nächsten Nacht (Sicherheit)"

# ---- Zustand für die Zentrale (echtes mstdn_state)
sso_state_get() { echo '{}'; }
eval "$(root_func mstdn_state)"; mstdn_state
python3 -I - "$MSTDN_STATE" "${FB:0:12}" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
sys.exit(0 if d["source_base"] == sys.argv[2] and d["upstream_merged"] == "v5.2.0" and d["version"] == "v5.2.0" and d["autoup_last"] == "ok" else 1)
PY
t $(( $? == 0 )) "Status-JSON: Basis-Commit, zuletzt zusammengeführter Upstream-Tag, Version"
mstdn_state() { :; }
grep -q 'GhostNode-Fork' <<<"$(mstdn_src_name)" && grep -q 'Mastodon v5.2.0 (lokal zusammengeführt' <<<"$(mstdn_src_name)"; t $(( $? == 0 )) "Quellenname nennt Basis + Upstream-Tag (lokal zusammengeführt)"
mstdn_check_r8 > /dev/null 2>&1; : > "$OUT"; mstdn_check_r8 >/dev/null 2>&1; has "$OUT" "Quell-Link \(AGPL §13\): $MSTDN_SRC_SLUG @ $FB"; t $(( $? == 0 )) "check: Quell-Link passt zum laufenden Stand (Fork-Basis + Upstream-Tag)"

has "$OUT" "^OK Quell-Angabe \(AGPL §13\) nennt beide Teile: Fork ${FB:0:12} \+ Upstream-Tag v5.2.0"; t $(( $? == 0 )) "check: Quell-Angabe mit Fork-Commit und Upstream-Tag"

# ---- unter set -Eeuo pipefail (wie im Root-Skript): Status-/Prüf-Funktionen mit lokalem Merge brechen nicht ab
( set -Eeuo pipefail; trap 'exit 3' ERR; mstdn_load; mstdn_src_name >/dev/null; mstdn_gn_target >/dev/null; mstdn_gn_env || true; mstdn_check_r8 >/dev/null
  mstdn_autoup_summary >/dev/null; ! mstdn_up_local_missing; eval "$(root_func mstdn_state)"; sso_state_get() { echo '{}'; }; mstdn_state; echo FERTIG ) > "$T/sete.out" 2>&1
is "$?|$(tail -n1 "$T/sete.out")" "0|FERTIG" "set -Eeuo pipefail: load/src_name/target/env/check/summary/state mit lokalem Merge ohne Abbruch"

# ---- nächtliches „update --auto“: holt den Fork nicht (Schalter/Zeitplan entscheiden), rollt nichts aus
FN=$(fkcommit nacht $'Fork: nachts nicht geholt')
( AUTO_RUN=1; mstdn_gn_refresh ) >/dev/null 2>&1; mstdn_load
! git -C "$MSTDN_GN_SRC" cat-file -e "$FN^{commit}" 2>/dev/null && [ "$MSTDN_GN_SHA" = "$L4" ]; t $(( $? == 0 )) "update --auto: neuer Fork-Commit wird nicht einmal geholt, laufender Stand bleibt"
FK reset -q --hard "$FB"

# ---- Neuaufbau des Servers: lokaler Merge steckt nicht im Backup (Quelle, Abbilder, Merkbuch weg; mastodon.conf aus dem Backup)
rm -rf "$MSTDN_GN_SRC" "$MSTDN_UP_SEEN"
docker image rm "$(mstdn_gn_tag web v5.2.0 "$L4")" "$(mstdn_gn_tag streaming v5.2.0 "$L4")" >/dev/null 2>&1
: > "$OUT"; : > "$DC_LOG"; : > "$MOCK_LOG"; : > "$T/weblog"
( AUTO_RUN=0; mstdn_gn_refresh ) >/dev/null 2>&1; mstdn_load
R1=$MSTDN_GN_SHA
[ "$R1" != "$L4" ] && is "$(git -C "$MSTDN_GN_SRC" rev-parse "$R1^1")|$(git -C "$MSTDN_GN_SRC" rev-parse "$R1^2")|$MSTDN_GN_BASE|$MSTDN_GN_UP|$MSTDN_GN_VERSION|$MSTDN_INSTALLED" "$FB|$(U rev-parse v5.2.0^{commit})|$FB|v5.2.0|v5.2.0|v5.2.0" "Neuaufbau: ghostnode update setzt Fork-Basis + Upstream-Tag v5.2.0 neu zusammen (gleiche Version)"
is "$(git -C "$MSTDN_GN_SRC" rev-parse refs/gn/lokal)" "$R1" "… neuer Merge als refs/gn/lokal festgehalten"
mstdn_gn_pins_ok && ! has "$DC_LOG" 'db:migrate|pg_restore'; t $(( $? == 0 )) "… neu gebaut, keine Migration, nichts zurückgespielt"
grep -q "^v5.2.0 $(U rev-parse v5.2.0^{commit})\$" "$MSTDN_UP_SEEN" && has "$T/weblog" 'neu zusammengesetzt'; t $(( $? == 0 )) "… Tag im Merkbuch, Meldung im Protokoll der Webseite"
mstdn_files
# Merge-Commit aufgeräumt (git gc), Abbilder laufen noch: neu zusammensetzen mit Umschalten (Backup, Prüfung, Rücknahme)
git -C "$MSTDN_GN_SRC" update-ref -d refs/gn/lokal; git -C "$MSTDN_GN_SRC" update-ref -d refs/gn/neu 2>/dev/null; git -C "$MSTDN_GN_SRC" reflog expire --expire=now --all; git -C "$MSTDN_GN_SRC" gc -q --prune=now 2>/dev/null
! git -C "$MSTDN_GN_SRC" cat-file -e "$R1^{commit}" 2>/dev/null; t $(( $? == 0 )) "(Aufbau) Merge-Commit ist aus der Quelle verschwunden"
( AUTO_RUN=1; mstdn_gn_refresh ) >/dev/null 2>&1; mstdn_load
[ "$MSTDN_GN_SHA" = "$R1" ]; t $(( $? == 0 )) "… nachts (update --auto) bei laufenden Abbildern nur ein Hinweis"
command sleep 1   # neue Sekunde: sonst kann der neu zusammengesetzte Merge-Commit bit-gleich mit R1 sein (gleicher SHA)
: > "$DC_LOG"; ( AUTO_RUN=0; mstdn_gn_refresh ) >/dev/null 2>&1; mstdn_load
R2=$MSTDN_GN_SHA
[ "$R2" != "$R1" ] && [ "$(git -C "$MSTDN_GN_SRC" rev-parse refs/gn/lokal)" = "$R2" ] && has "$DC_LOG" '^BACKUP' && grep -q "gn-${R2:0:12}" "$MSTDN_COMPOSE_DIR/docker-compose.yml"; t $(( $? == 0 )) "… von Hand: neu zusammengesetzt und umgeschaltet (Backup, Compose auf dem neuen Build)"
L4=$R2

# ---- Fork-Freigabe neben dem lokalen Merge (kein Rückschritt, kein Seitenschritt)
GN_ALLOW_UNSIGNED=1   # Freigabe wie „--unsigned von Hand“/Passkey (die Signaturprüfung selbst liegt in gn_git_update, getestet im R8-Teil)
mktagfk() { ( cd "$UPF" && G tag -a "$1" -m "GhostSocials ${1#ghostsozial-v} (Upstream Mastodon $2)

UPSTREAM: $2
SECURITY: $3" "${4:-HEAD}" ); }
mktagfk ghostsozial-v0.9.0 v5.0.0 no "$FB"
mstdn_gn_fetch >/dev/null 2>&1; mstdn_gn_pick_tag; is "$?|$MSTDN_PICK_TAG|$MSTDN_PICK_SHA" "0|ghostsozial-v0.9.0|$L4" "Tag auf der Basis des lokalen Merges: gilt als aktuell (kein Rückschritt, keine Warnung „passt nicht“)"
mstdn_gn_target; is "$?|$MSTDN_TARGET_SHA" "0|$L4" "… Ziel = laufender Stand"
( cd "$UPF" && echo f2 > f2.txt && G add . && G commit -q -m "Fork: neue Funktion (noch mit altem Mastodon 5.0.0)" ); mktagfk ghostsozial-v1.0.0 v5.0.0 yes
F2=$(FK rev-parse HEAD)
MSTDN_AUTOUP_DAY=$TODAY
runup
L5=$MSTDN_GN_SHA
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_BASE|$MSTDN_GN_UP|$MSTDN_INSTALLED|$(mstdn_autoup_get kind)" "0|ok|$F2|v5.2.0|v5.2.0|security" "neuer Fork-Stand (Tag mit SECURITY: yes) mit älterem Mastodon 5.0.0 neben dem lokalen Merge: Fork + laufender Upstream-Tag v5.2.0 zusammengelegt, ausgerollt (Sicherheit)"
is "$(git -C "$MSTDN_GN_SRC" rev-parse "$L5^1")|$(git -C "$MSTDN_GN_SRC" rev-parse "$L5^2")" "$F2|$(U rev-parse v5.2.0^{commit})" "… Eltern = neuer Fork-Stand + Upstream-Tag-Commit (kein Rückschritt von Mastodon)"
( cd "$UPF" && G fetch -q "$UPM" 'refs/tags/v5.2.0:refs/tags/v5.2.0' && G merge -q --no-edit v5.2.0 ) >/dev/null 2>&1; mktagfk ghostsozial-v1.1.0 v5.2.0 no
F3=$(FK rev-parse HEAD)
runup
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_SHA|$MSTDN_GN_BASE|$MSTDN_GN_UP|$MSTDN_GN_TAG" "0|ok|$F3|||ghostsozial-v1.1.0" "Besitzerin gibt Fork mit Mastodon 5.2.0 frei: wird neben dem lokalen Merge ausgerollt (Basis/Upstream-Merke gelöscht)"
is "$(mstdn_env_get SOURCE_TAG)|$(mstdn_env_get GHOSTSOZIAL_VERSION)" "ghostsozial-v1.1.0|1.1.0" "… Quell-Link + Version wieder der Fork-Release"
runup; is "$(mstdn_autoup_get tick)" "neue_hauptversion" "danach: nichts Neues außer der gemeldeten Hauptversion (Upstream-Basis 5.2.0 liegt im Fork)"
nobuild; t $(( $? == 0 )) "… kein Backup, kein Bau"
GN_ALLOW_UNSIGNED=0
is "$(workdirs)" "0" "kein Arbeitsordner übrig"
is "$(mstdn_env_get GHOSTSOZIAL_UPSTREAM_TAG)|$(mstdn_env_get MASTODON_VERSION_METADATA)" "|" "ohne lokalen Merge: keine Upstream-Angabe, Versionszusatz wieder die Vorgabe des Forks"

# ---- Migrationen nach dem Neustart scheitern (kritisch): der laufende Merge-Commit bleibt referenziert (kein Aufräumen durch git gc)
( cd "$UPM" && G checkout -q -b p521 v5.2.0 && sed -i 's/^line5$/line5-up/' app.txt && changelog 5.2.1 0 && upcommit 5 2 1 "Mastodon 5.2.1" && U tag -a v5.2.1 -m v5.2.1 && G checkout -q main -f ) 2>/dev/null
touch "$T/post_fail"; MSTDN_AUTOUP_DAY=$OTHER; runup; rm -f "$T/post_fail"
is "$(mstdn_autoup_get result)|$MSTDN_GN_UP|$MSTDN_INSTALLED" "kritisch|v5.2.1|v5.2.1" "Upstream 5.2.1, Migration nach dem Neustart gescheitert: kritisch, neuer Stand bleibt aktiv"
is "$(git -C "$MSTDN_GN_SRC" rev-parse refs/gn/lokal)" "$MSTDN_GN_SHA" "… laufender Merge-Commit als refs/gn/lokal festgehalten"

# ---- Platz + Aufräumen (Vorfall 21.12.2026): zu wenig Platz → vor dem Zusammenführen abgebrochen (nichts verändert, Arbeitsordner weg); danach Aufräumen
( cd "$UPM" && G checkout -q -b p522 v5.2.1 && sed -i 's/^line3$/line3-up/' app.txt && changelog 5.2.2 0 && upcommit 5 2 2 "Mastodon 5.2.2" && U tag -a v5.2.2 -m v5.2.2 && G checkout -q main -f ) 2>/dev/null
rm -f "$T/post_fail"; MSTDN_AUTOUP_DAY=$OTHER; SHA_VOR=$MSTDN_GN_SHA
DISK_FREE_MB=9000; runup; DISK_FREE_MB=40000
is "$UPRC|$MSTDN_GN_SHA|$(workdirs)" "1|$SHA_VOR|0" "Upstream 5.2.2, Docker-Ordner zu voll: nichts verändert (gleicher Commit), kein Arbeitsordner übrig"
nobuild; t $(( $? == 0 )) "… kein Backup, kein Bau, kein Neustart"
! has "$MOCK_LOG" 'prune .*-a'; t $(( $? == 0 )) "… nachts nur der sichere Aufräum-Lauf (nie prune -a)"
has "$MOCK_LOG" '^docker builder prune -f --filter until=168h$' && has "$MOCK_LOG" '^docker image prune -f$'; t $(( $? == 0 )) "… das nächtliche Aufräumen läuft trotzdem (Reste fehlgeschlagener Bauten)"
DISK_BUILD_MB=1000; runup; DISK_BUILD_MB=
is "$MSTDN_GN_SHA|$(workdirs)" "$SHA_VOR|0" "Bau-Ordner zu voll: ebenfalls nichts verändert"
nobuild; t $(( $? == 0 )) "… kein Backup, kein Bau"
runup
is "$UPRC|$(mstdn_autoup_get result)|$MSTDN_GN_UP" "0|ok|v5.2.2" "danach mit genug Platz: Update läuft durch"
has "$MOCK_LOG" '^docker builder prune -f --filter until=168h$'; t $(( $? == 0 )) "… und räumt danach auf"
# Strg+C/TERM mitten im Lauf: Arbeitsordner und Sperre weg
mkdir -p "$MSTDN_UP_TMP/mastodon-merge.stale"; echo x > "$MSTDN_UP_TMP/mastodon-merge.stale/f"; : > "$OUT"
mstdn_autoup_run auto >/dev/null 2>&1; is "$(workdirs)" "0" "Rest eines abgebrochenen Laufs (mastodon-merge.*) wird beim nächsten Lauf entfernt"
grep -q "trap 'mstdn_autoup_sig 143' TERM" <<<"$(root_func mstdn_autoup_run)" && grep -q 'mstdn_up_cleanup; mstdn_autoup_unlock' <<<"$(root_func mstdn_autoup_sig)"; t $(( $? == 0 )) "mstdn_autoup_run: trap TERM/INT/HUP räumt Arbeitsordner + Sperre auf"
# ohne eigene Sperre (anderer Lauf aktiv): weder dessen Arbeitsordner löschen noch aufräumen
mkdir -p "$MSTDN_UP_TMP/mastodon-merge.fremd"; : > "$MOCK_LOG"
( exec 7>"$MSTDN_AUTOUP_LOCK"; flock 7; command sleep 5 ) & LH=$!; for i in 1 2 3 4 5 6 7 8 9 10; do mstdn_autoup_busy && break; command sleep 0.2; done
mstdn_autoup_run auto >/dev/null 2>&1; wait "$LH" 2>/dev/null
[ -d "$MSTDN_UP_TMP/mastodon-merge.fremd" ] && ! has "$MOCK_LOG" 'prune'; t $(( $? == 0 )) "belegte Sperre (anderer Lauf): Arbeitsordner des anderen bleibt, kein Aufräumen"
rm -rf "$MSTDN_UP_TMP/mastodon-merge.fremd"

# ---- Verdrahtung und Texte
BODY=$(root_func mstdn_autoup_run_inner)
! grep -q 'ohne_signatur' <<<"$BODY"; t $(( $? == 0 )) "kein Zustand ohne_signatur mehr (Upstream-Weg läuft ohne Schlüssel)"
# GN_ALLOW_UNSIGNED=1 genau einmal, als Vorsatz NUR für gn_git_update in mstdn_gn_fetch (gilt nur für diesen Aufruf; danach wieder der alte Wert)
is "$(grep -v '^[[:space:]]*#' <(root_block mastodon) | grep -c 'GN_ALLOW_UNSIGNED=1')|$(root_func mstdn_gn_fetch | grep -c 'GN_ALLOW_UNSIGNED=1 GN_GIT_PIN=${MSTDN_GN_PIN:-} GN_GIT_BRANCH=$MSTDN_GN_BRANCH gn_git_update ')" "1|1" "ohne Signatur nur der eigene Fork: genau ein GN_ALLOW_UNSIGNED=1, als Vorsatz von gn_git_update in mstdn_gn_fetch"
( GN_ALLOW_UNSIGNED=0; gn_git_update() { echo "in:$GN_ALLOW_UNSIGNED env:$(printenv GN_ALLOW_UNSIGNED)"; }; git_v() { :; }; chown() { :; }; mstdn_gn_fetch; echo "nach:$GN_ALLOW_UNSIGNED env:$(printenv GN_ALLOW_UNSIGNED)" ) > "$T/leak.out" 2>/dev/null
is "$(grep -o 'in:[0-9]' "$T/leak.out")|$(grep -o 'nach:[0-9] env:[0-9]*' "$T/leak.out")" "in:1|nach:0 env:" "… sickert nicht durch: nach dem Abruf wieder 0, nicht in der Umgebung"
grep -q '^MSTDN_UP_REPO=https://github.com/mastodon/mastodon.git ' "$RSRC" && grep -q 'http.followRedirects=false fetch' <<<"$(root_func mstdn_up_prepare)"; t $(( $? == 0 )) "Upstream-Quelle fest https://github.com/mastodon/mastodon (nicht über die Umgebung änderbar, keine Weiterleitung)"
! grep -q 'api.github.com\|curl' <<<"$(root_func mstdn_up_pick)$(root_func mstdn_up_prepare)$(root_func mstdn_up_merge)"; t $(( $? == 0 )) "Upstream-Weg nutzt nur git (kein weiterer Dienst, nichts von GitHub-APIs)"
grep -q 'GIT_CONFIG_NOSYSTEM=1' <<<"$(root_func mstdn_up_git)" && grep -q 'core.hooksPath=/dev/null' <<<"$(root_func mstdn_up_git)" && grep -q 'protocol.ext.allow=never' <<<"$(root_func mstdn_up_git)"; t $(( $? == 0 )) "git ohne Benutzer-/Systemkonfiguration und ohne Hooks, nie ext/git-Protokoll"
curl() { curl_up_base "$@"; }
