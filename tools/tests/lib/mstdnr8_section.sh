# shellcheck shell=bash disable=SC2034,SC2317,SC2154
# Etappe R8 (Betrieb): wird von mstdnfork_root_test.sh eingebunden und nutzt dessen Umgebung (Wegwerf-Fork $T/up, Attrappen für Docker/curl/Backup).
# Geprüft: Update-Prüfung aus (UPDATE_CHECK_URL=), Quell-Link/Version, Release-Tags (Auswahl, Sicherheitsmarke, Signatur), automatische Updates
# (Zeitplan, Pause, Backup + DB-Sicherung, Prüfung, Rücknahme, DB-Rückspielen nur nach Migrationen, Haltemarke), check, Backup-Teil, cron.
echo "-- R8"
for f in mstdn_env_get mstdn_env_line mstdn_env_put mstdn_env_add; do eval "$(root_func $f)"; done
mstdn_load
# ---- Umgebung: Update-Prüfung aus, Quell-Link, Version
: > "$MSTDN_ENV"; chmod 600 "$MSTDN_ENV"
MSTDN_SOURCE=ghostnode; MSTDN_GN_SHA=$SHA3; MSTDN_GN_VERSION=v5.0.0; MSTDN_GN_TAG=ghostsozial-v1.2.3; MSTDN_UPDATE_CHECK=0
mstdn_gn_env; is "$?" "0" "Umgebung: erster Lauf ändert"
grep -qx 'UPDATE_CHECK_URL=' "$MSTDN_ENV"; t $(( $? == 0 )) "UPDATE_CHECK_URL steht leer in mastodon.env (= Prüfung aus)"
is "$(mstdn_env_get SOURCE_TAG)|$(mstdn_env_get GITHUB_REPOSITORY)|$(mstdn_env_get GHOSTSOZIAL_VERSION)|$(mstdn_env_get GHOSTSOZIAL_UPSTREAM)" "ghostsozial-v1.2.3|ghostnode-labs/mastodon|1.2.3|v5.0.0" "SOURCE_TAG = Tag, Repo ghostnode-labs/mastodon, GHOSTSOZIAL_VERSION aus dem Tag"
mstdn_gn_env; is "$?" "1" "Umgebung: zweiter Lauf unverändert"
MSTDN_GN_TAG=''; mstdn_gn_env
is "$(mstdn_env_get SOURCE_TAG)|$(mstdn_env_get GHOSTSOZIAL_VERSION)" "$SHA3|0.0.0-dev.${SHA3:0:12}" "ohne Tag: SOURCE_TAG = voller Commit, Entwicklungs-Version"
MSTDN_UPDATE_CHECK=1; mstdn_gn_env
is "$(mstdn_env_get UPDATE_CHECK_URL)" "https://api.joinmastodon.org/update-check" "--update-check=an: URL gesetzt"
MSTDN_UPDATE_CHECK=0; mstdn_gn_env; grep -qx 'UPDATE_CHECK_URL=' "$MSTDN_ENV"; t $(( $? == 0 )) "… und wieder aus: leer"
MSTDN_SOURCE=original; mstdn_gn_env
! grep -qE '^(SOURCE_TAG|GITHUB_REPOSITORY|GHOSTSOZIAL_VERSION|GHOSTSOZIAL_UPSTREAM)=' "$MSTDN_ENV" && grep -qx 'UPDATE_CHECK_URL=' "$MSTDN_ENV"; t $(( $? == 0 )) "Quelle original: kein eigener Quell-Link, Update-Prüfung bleibt aus"
mstdn_update_check_label | grep -q 'CLOUD Act'; t $(( $? == 0 )) "Beschriftung nennt den Grund (US-CDN, CLOUD Act)"
ARGS=(--update-check=an); MSTDN_UPDATE_CHECK=0; mstdn_flags_parse; is "$MSTDN_UPDATE_CHECK" "1" "--update-check=an wird gelesen"
ARGS=(--update-check=aus); mstdn_flags_parse; is "$MSTDN_UPDATE_CHECK" "0" "--update-check=aus wird gelesen"
ARGS=(--update-check=vielleicht); ( mstdn_flags_parse ) >/dev/null 2>&1; t $(( $? != 0 )) "--update-check=… ungültig → Fehler"
ARGS=()
mstdn_load
for f in "update-check" "autoupdate"; do grep -q "$f" <<<"$(root_func cmd_mastodon)"; t $(( $? == 0 )) "cmd_mastodon kennt $f"; done
grep -q -- '--update-check=\*' "$RSRC"; t $(( $? == 0 )) "Befehlszeile: --update-check=… bei install/update erlaubt"

# ---- Release-Tags im Wegwerf-Fork
GN_ALLOW_UNSIGNED=1; MSTDN_GN_TAGMODE=auto; MSTDN_SOURCE=ghostnode; MSTDN_GN_SHA=$SHA3; MSTDN_GN_TAG=''; mstdn_save
G -C "$T/up" reset -q --hard "$SHA4" 2>/dev/null
mktag() {   # mktag TAG sec|no → neuer Commit + annotierter Tag; SHA in $TSHA
    ( cd "$T/up" && echo "$1" >> GHOSTNODE.md && G commit -qam "rel $1" && G tag -a "$1" -m "GhostSocials ${1#ghostsozial-v} (Upstream Mastodon v5.0.0)

UPSTREAM: v5.0.0
SECURITY: $2" )
    TSHA=$(git -C "$T/up" rev-parse HEAD)
}
mktag ghostsozial-v1.0.0 no; S10=$TSHA
mktag ghostsozial-v1.0.1 yes; S101=$TSHA
mktag ghostsozial-v1.9.0 no; S19=$TSHA
mktag ghostsozial-v1.10.0 no; S110=$TSHA
G -C "$T/up" tag ghostsozial-v1.2 "$S10" 2>/dev/null; G -C "$T/up" tag ghostsozial-v9.9.9-rc1 "$S10" 2>/dev/null   # ungültige Namen
# Tag außerhalb des Zweigs
( cd "$T/up" && G checkout -q -b seitlich "$S10" && echo x > side.txt && G add . && G commit -qm seite && G tag -a ghostsozial-v7.0.0 -m "x" && G checkout -q ghostnode )
: > "$OUT"; mstdn_gn_fetch >/dev/null 2>&1
mstdn_gn_pick_tag; is "$?|$MSTDN_PICK_TAG|$MSTDN_PICK_SHA" "0|ghostsozial-v1.10.0|$S110" "Auswahl: höchste Version (1.10.0 > 1.9.0), nicht 1.2, nicht -rc, nicht von einem Seitenzweig"
is "$MSTDN_PICK_SEC" "1" "Sicherheitsmarke 'SECURITY: yes' in 1.0.1 zwischen laufendem Stand und Ziel → Sicherheitsrelease"
mstdn_tag_security ghostsozial-v1.0.1 "$S101"; t $(( $? == 0 )) "SECURITY: yes → 0"
mstdn_tag_security ghostsozial-v1.9.0 "$S19"; t $(( $? != 0 )) "SECURITY: no → normal"
is "$(mstdn_tag_upstream ghostsozial-v1.9.0)" "v5.0.0" "UPSTREAM-Zeile aus der Tag-Nachricht"
is "$(mstdn_tag_at "$S19")" "ghostsozial-v1.9.0" "Tag auf einem Commit gefunden"
MSTDN_GN_SHA=$S110; mstdn_gn_pick_tag; is "$?|$MSTDN_PICK_SEC|$MSTDN_PICK_SHA" "0|0|$S110" "laufender Stand = höchster Tag → aktuell"
MSTDN_GN_SHA=$S19; mstdn_gn_pick_tag; is "$MSTDN_PICK_SEC" "0" "nur normale Releases dazwischen → kein Sicherheitsrelease"
GN_ALLOW_UNSIGNED=0; UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/none; MSTDN_GN_SHA=$SHA3
mstdn_gn_pick_tag >/dev/null 2>&1; is "$?" "1" "ohne Signaturschlüssel: kein Tag gilt (nichts ungeprüft)"
GN_ALLOW_UNSIGNED=1
MSTDN_GN_SHA=$SHA3; mstdn_gn_target; is "$?|$MSTDN_TARGET_TAG" "0|ghostsozial-v1.10.0" "Ziel mit Tags = höchster Tag (nicht der lose Zweigstand)"
MSTDN_GN_TAGMODE=head; mstdn_gn_target; is "$MSTDN_TARGET_SHA" "$(git -C "$MSTDN_GN_SRC" rev-parse HEAD)" "MSTDN_GN_TAGMODE=head: Zweigstand wie früher"
MSTDN_GN_TAGMODE=auto

# ---- Automatisches Update
mstdn_state() { :; }   # Zustandsdatei der Zentrale ist hier nicht Gegenstand (eigener Test unten mit dem echten mstdn_state)
pgrep() { return 1; }
MSTDN_AUTOUP_STATE=$T/etc/mastodon-autoupdate.json; MSTDN_ROLLBACK_DIR=$T/rollback; MSTDN_ROLES_STATE=$T/etc/r.json
MSTDN_AUTOUP_CRON=$T/etc/cron-autoup
WANT="web"; MSTDN_AUTOUP=1; MSTDN_AUTOUP_HOLD=''
TODAY=$(TZ=Europe/Berlin date +%u); OTHER=$(( TODAY % 7 + 1 ))
reset_logs() { : > "$OUT"; : > "$MOCK_LOG"; : > "$DC_LOG"; }
# Grundstand: Fork-Build SHA3 läuft
MSTDN_SOURCE=original; mstdn_load; ( mstdn_to_original ) >/dev/null 2>&1; : > "$MSTDN_ENV"
( mstdn_quelle_cmd ghostnode ) >/dev/null 2>&1
mstdn_load; is "$MSTDN_SOURCE|$MSTDN_GN_SHA|$MSTDN_GN_TAG" "ghostnode|$S110|ghostsozial-v1.10.0" "quelle ghostnode (mit Tags) baut genau den höchsten Release-Tag und merkt ihn"
is "$(mstdn_env_get SOURCE_TAG)|$(mstdn_env_get GHOSTSOZIAL_VERSION)" "ghostsozial-v1.10.0|1.10.0" "… Quell-Link + Version stehen in der Umgebung"
grep -q 'GhostSozial 1.10.0' <<<"$(mstdn_src_name)"; t $(( $? == 0 )) "… Quellenname nennt die GhostSozial-Version"
[ -f "$MSTDN_AUTOUP_CRON" ] && grep -q '^30 3 \* \* \* root .*mastodon autoupdate auto' "$MSTDN_AUTOUP_CRON"; t $(( $? == 0 )) "Zeitplan: täglich 03:30 (cron)"

MSTDN_AUTOUP_DAY=$TODAY
reset_logs; mstdn_autoup_run auto >/dev/null 2>&1
is "$(mstdn_autoup_get tick)" "aktuell" "nichts Neues: aktuell, kein Backup, kein Bau"
! has "$DC_LOG" 'BACKUP|pg_dump' && ! has "$MOCK_LOG" 'docker build '; t $(( $? == 0 )) "… ohne Eingriff"

mktag ghostsozial-v1.10.1 no; N1=$TSHA
MSTDN_AUTOUP_DAY=$OTHER
MSTDN_AUTOUP=0; mstdn_save; reset_logs; mstdn_autoup_run auto >/dev/null 2>&1
is "$(mstdn_autoup_get tick)" "pausiert" "Schalter aus (Zentrale): pausiert"
! has "$DC_LOG" 'BACKUP' && ! has "$MOCK_LOG" 'docker build '; t $(( $? == 0 )) "… nichts ausgerollt"
MSTDN_AUTOUP=1; mstdn_save
reset_logs; mstdn_autoup_run probelauf >/dev/null 2>&1; has "$OUT" 'Probelauf: würde Fork-Stand ghostsozial-v1.10.1'; t $(( $? == 0 )) "Probelauf nennt das Release"
! has "$DC_LOG" 'BACKUP' && ! has "$MOCK_LOG" 'docker build '; t $(( $? == 0 )) "… ändert nichts"

# Neuer Fork-Stand (Tag) wird beim nächsten Lauf übernommen – an jedem Wochentag, ohne Signatur und ohne Verzögerung (Besitzerin 2026-12-20); Freitag gilt nur für Upstream-Minor – Reihenfolge: Backup → DB-Sicherung → Bau → Migrationen → tiefe Prüfung
reset_logs; mstdn_autoup_run auto >/dev/null 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_GN_SHA|$MSTDN_GN_TAG|$(mstdn_autoup_get result)|$(mstdn_autoup_get kind)" "0|$N1|ghostsozial-v1.10.1|ok|normal" "neuer Fork-Stand: im nächsten Lauf ausgerollt, auch an einem anderen Tag als Freitag (Zustand ok)"
b=$(grep -n '^BACKUP' "$DC_LOG" | head -1 | cut -d: -f1); d=$(grep -n 'pg_dump' "$DC_LOG" | head -1 | cut -d: -f1); m=$(grep -n 'db:migrate' "$DC_LOG" | head -1 | cut -d: -f1)
[ -n "$b" ] && [ -n "$d" ] && [ -n "$m" ] && [ "$b" -lt "$d" ] && [ "$d" -lt "$m" ]; t $(( $? == 0 )) "Reihenfolge: Backup → Datenbank-Sicherung → Migrationen"
[ "$(grep -c '^BACKUP' "$DC_LOG")" = 1 ]; t $(( $? == 0 )) "… genau ein Backup (kein zweites beim Umschalten)"
has "$DC_LOG" 'CURL .*actor'; t $(( $? == 0 )) "tiefe Prüfung: Akteur /actor lokal abgerufen"
has "$DC_LOG" 'ps --status running --services'; t $(( $? == 0 )) "tiefe Prüfung: Sidekiq-Container geprüft"
is "$(ls "$T/rollback"/vorher-*.dump | wc -l)|$(stat -c %a "$T/rollback")|$(stat -c %a "$(ls "$T/rollback"/vorher-*.dump | head -1)")" "1|700|600" "Datenbank-Sicherung vor dem Update: 0700-Ordner, 0600-Datei"
is "$(mstdn_env_get SOURCE_TAG)" "ghostsozial-v1.10.1" "Quell-Link zeigt den neuen Stand"

# Sicherheitsrelease: sofort (jeder Tag), auch außerhalb des Freitags
mktag ghostsozial-v1.10.2 yes; N2=$TSHA
MSTDN_AUTOUP_DAY=$OTHER; reset_logs; mstdn_autoup_run auto >/dev/null 2>&1
mstdn_load; is "$MSTDN_GN_SHA|$(mstdn_autoup_get kind)|$(mstdn_autoup_get result)" "$N2|security|ok" "Sicherheitsrelease: in der nächsten Nacht, nicht erst Freitag"
is "$(ls "$T/rollback"/vorher-*.dump | wc -l)" "2" "Datenbank-Sicherungen: die letzten zwei"

# Fehler: neuer Stand krank, alter gesund → Rücknahme der Abbilder, KEIN Zurückspielen der Datenbank, Haltemarke
mktag ghostsozial-v1.10.3 yes; N3=$TSHA
HEALTH_BAD_TAG=$N3; reset_logs; mstdn_autoup_run auto >/dev/null 2>&1; rc=$?
mstdn_load; is "$rc|$MSTDN_GN_SHA|$(mstdn_autoup_get result)" "1|$N2|zurueckgerollt" "neuer Stand krank: zurückgenommen auf den alten Stand (Zustand zurueckgerollt)"
! has "$DC_LOG" 'pg_restore'; t $(( $? == 0 )) "… Datenbank NICHT zurückgespielt (alter Code läuft auf dem Schema)"
is "$MSTDN_AUTOUP_HOLD" "ghostsozial-v1.10.3" "… Release angehalten (nicht jede Nacht neu versucht)"
reset_logs; mstdn_autoup_run auto >/dev/null 2>&1
is "$(mstdn_autoup_get tick)" "angehalten" "nächste Nacht: angehalten, kein Backup, kein Bau"
! has "$DC_LOG" 'BACKUP' && ! has "$MOCK_LOG" 'docker build '; t $(( $? == 0 )) "… ohne Eingriff"
( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1; mstdn_load; is "${MSTDN_AUTOUP_HOLD:-}" "" "freigeben hebt die Haltemarke auf"
HEALTH_BAD_TAG=

# Beides krank + Migrationen liefen → Datenbank aus der Sicherung vor dem Update, Stand davor gesichert
mktag ghostsozial-v1.10.4 yes; N4=$TSHA
HEALTH_BAD=1; reset_logs; mstdn_autoup_run auto >/dev/null 2>&1; rc=$?
has "$DC_LOG" 'pg_restore'; t $(( $? == 0 )) "alter Stand antwortet nicht + Migrationen liefen → Datenbank zurückgespielt"
ls "$T/rollback"/vor-restore-*.dump >/dev/null 2>&1; t $(( $? == 0 )) "… der aktuelle Stand wurde vorher gesichert (nie Daten ohne Kopie verwerfen)"
is "$rc|$(mstdn_autoup_get result)" "1|kritisch" "… bleibt alles krank: Zustand kritisch (Eingriff nötig)"
DBN=$MSTDN_DB_NAME
has "$DC_LOG" "CREATE DATABASE ${DBN}_gnneu" && has "$DC_LOG" "pg_restore .*-d ${DBN}_gnneu .*--exit-on-error" \
  && has "$DC_LOG" "ALTER DATABASE $DBN RENAME TO ${DBN}_gnalt" && has "$DC_LOG" "ALTER DATABASE ${DBN}_gnneu RENAME TO $DBN"; t $(( $? == 0 )) "… in eine NEUE Datenbank eingespielt und erst danach getauscht"
! has "$DC_LOG" 'pg_restore.*--clean'; t $(( $? == 0 )) "… nie „pg_restore --clean“ auf der laufenden Datenbank"
HEALTH_BAD=0; mstdn_load; ( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1

# Backup scheitert → nichts verändert
BACKUP_RC=1; reset_logs; mstdn_autoup_run auto >/dev/null 2>&1
mstdn_load; is "$(mstdn_autoup_get result)|$MSTDN_GN_SHA" "abgebrochen|$N2" "Backup fehlgeschlagen: abgebrochen, Stand unverändert"
! has "$MOCK_LOG" 'docker build ' && ! has "$DC_LOG" 'pg_dump'; t $(( $? == 0 )) "… kein Bau, keine Datenbank-Sicherung"
BACKUP_RC=0; ( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1

# Datenbank-Sicherung scheitert (leer) → abgebrochen
# (pg_dump liefert nichts) – Ersatz der Attrappe nur für diesen Lauf
mstdn_dc_orig=$(declare -f mstdn_dc)
mstdn_dc() { case "$*" in *pg_dump*) return 0 ;; esac; echo "DC $*" >> "$DC_LOG"; return 0; }
SHA_BEFORE=$MSTDN_GN_SHA
reset_logs; mstdn_autoup_run auto >/dev/null 2>&1; is "$(mstdn_autoup_get result)" "abgebrochen" "leere Datenbank-Sicherung: abgebrochen"
mstdn_load; ! has "$DC_LOG" 'db:migrate|up -d' && [ "$MSTDN_GN_SHA" = "$SHA_BEFORE" ]; t $(( $? == 0 )) "… nichts umgeschaltet, keine Migration"
eval "$mstdn_dc_orig"; ( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1

# gleiche Version, Migration „nach dem Neustart“ scheitert: normale Rücknahme (alter Code läuft auf dem Schema), keine Datenbank-Rückspielung
mktag ghostsozial-v1.10.5 yes; N5=$TSHA
touch "$T/post_fail"; reset_logs; mstdn_autoup_run auto >/dev/null 2>&1
mstdn_load; is "$(mstdn_autoup_get result)|$MSTDN_GN_SHA" "zurueckgerollt|$N2" "gleiche Version, Migration gescheitert: zurückgenommen"
! has "$DC_LOG" 'pg_restore'; t $(( $? == 0 )) "… ohne Datenbank-Rückspielung"
( mstdn_autoup_cmd freigeben ) >/dev/null 2>&1

# neue Mastodon-Version: Stufe 2 (nach dem Neustart) scheitert → keine Rücknahme der Abbilder, Eingriff nötig, nichts automatisch zurückgespielt
( cd "$T/up" && verrb 5 0 1 > lib/mastodon/version.rb && G commit -qam "5.0.1" ); mktag ghostsozial-v1.11.0 no; N6=$TSHA
mstdn_load; MSTDN_AUTOUP_DAY=$TODAY; reset_logs; mstdn_autoup_run auto >/dev/null 2>&1; rm -f "$T/post_fail"
mstdn_load; is "$(mstdn_autoup_get result)|$MSTDN_GN_SHA" "kritisch|$N6" "Mastodon 5.0.0 → 5.0.1, Migration nach dem Neustart gescheitert: neue Version bleibt, kritisch"
! has "$DC_LOG" 'pg_restore'; t $(( $? == 0 )) "… nichts automatisch zurückgespielt (Rücknahme wäre unsicher)"
has "$OUT" 'Sicherung vor dem Update:'; t $(( $? == 0 )) "… Meldung nennt die Datenbank-Sicherung"
( mstdn_autoup_cmd wiederherstellen ) >/dev/null 2>&1; t $(( $? != 0 )) "wiederherstellen ohne --yes → abgelehnt"
YES=1; reset_logs; ( mstdn_autoup_cmd wiederherstellen ) >/dev/null 2>&1; rc=$?; YES=0
t $(( rc == 0 )) "wiederherstellen --yes: spielt zurück"; has "$DC_LOG" 'pg_restore'; t $(( $? == 0 )) "… über pg_restore"
( mstdn_autoup_cmd wiederherstellen /etc/passwd ) >/dev/null 2>&1; t $(( $? != 0 )) "wiederherstellen: fremde Datei abgelehnt"
YES=1; RESTORE_RC=1; reset_logs; ( mstdn_autoup_cmd wiederherstellen ) >/dev/null 2>&1; rc=$?; RESTORE_RC=0
t $(( rc != 0 )) "pg_restore scheitert → Fehler gemeldet"
! has "$DC_LOG" 'RENAME TO' && ! has "$DC_LOG" 'stop web streaming sidekiq' && has "$DC_LOG" "DROP DATABASE IF EXISTS ${DBN}_gnneu"; t $(( $? == 0 )) "… laufende Datenbank unberührt (kein Tausch, kein Stopp), halbe neue Datenbank wieder weg"
touch "$T/alt_db"; reset_logs; ( mstdn_autoup_cmd wiederherstellen ) >/dev/null 2>&1; rc=$?; rm -f "$T/alt_db"; YES=0
t $(( rc != 0 )) "Rest „…_gnalt“ einer früheren Rückspielung → nichts zurückgespielt"; ! has "$DC_LOG" 'pg_restore|DROP DATABASE'; t $(( $? == 0 )) "… nichts gelöscht, nichts eingespielt"
MSTDN_AUTOUP_HOLD=''; mstdn_save

# AUTO_RUN (nächtliches „update --auto“): rollt nie einen neuen Stand aus
mktag ghostsozial-v1.11.1 yes; N7=$TSHA
mstdn_load; AUTO_RUN=1; reset_logs; mstdn_gn_refresh >/dev/null 2>&1; AUTO_RUN=0; mstdn_load
is "$MSTDN_GN_SHA" "$N6" "update --auto: neuer Release-Tag wird NICHT ausgerollt (eigener Zeitplan)"
! has "$MOCK_LOG" 'docker build '; t $(( $? == 0 )) "… kein Bau"

# Sperre: nie zwei Umbauten gleichzeitig (Auto-Update ↔ install/update/„update --auto“, minütlicher Abgleich setzt aus)
mstdn_load; MSTDN_AUTOUP_HOLD=''; mstdn_save
( exec 9>"$MSTDN_AUTOUP_LOCK"; flock 9; command sleep 5 ) & LPID=$!; for i in 1 2 3 4 5 6 7 8 9 10; do mstdn_autoup_busy && break; command sleep 0.2; done
mstdn_autoup_busy; t $(( $? == 0 )) "Sperre belegt wird erkannt"
reset_logs; mstdn_autoup_run jetzt >/dev/null 2>&1
! has "$DC_LOG" 'BACKUP|pg_dump' && ! has "$MOCK_LOG" 'docker build '; t $(( $? == 0 )) "Auto-Update bei belegter Sperre: nichts gemacht"
eval "$(root_func mstdn_auto)"; mstdn_roles_sync() { echo ROLES >> "$DC_LOG"; }; mstdn_account_delete_due() { :; }; mstdn_iftas_sync() { :; }
reset_logs; mstdn_auto; ! has "$DC_LOG" ROLES; t $(( $? == 0 )) "minütlicher Abgleich setzt während eines Updates aus"
kill "$LPID" 2>/dev/null; wait "$LPID" 2>/dev/null
reset_logs; mstdn_auto; has "$DC_LOG" ROLES; t $(( $? == 0 )) "… und läuft danach wieder"
eval "$(root_func mstdn_roles_sync)"; eval "$(root_func mstdn_account_delete_due)"; eval "$(root_func mstdn_iftas_sync)"
grep -q 'mstdn_autoup_lock -n' <<<"$(root_func mstdn_install)" && grep -q 'AUTO_RUN:-0}" = 1 ]; then warn "Mastodon: automatisches Update läuft' <<<"$(root_func mstdn_install)"; t $(( $? == 0 )) "install/update nimmt die Sperre („update --auto“ überspringt Mastodon, solange ein Auto-Update läuft)"
grep -q 'exec 204>' <<<"$(root_func mstdn_autoup_lock)" && ! grep -q 'exec 204>' <<<"$(root_func mstdn_roles_sync)$(root_func mstdn_iftas_sync)"; t $(( $? == 0 )) "Sperre auf eigenem Dateideskriptor (kein anderer Abgleich überschreibt ihn)"

# check
mstdn_load; MSTDN_UPDATE_CHECK=0; mstdn_gn_env >/dev/null 2>&1; mkdir -p "$CONF_DIR/backup.d"; mstdn_backup_hook_text > "$CONF_DIR/backup.d/mastodon.sh"
MSTDN_PRIVATE_GROUP=$(id -gn); mstdn_private_dir; mstdn_env_add GHOSTSOZIALS_MEDIA_SECRET "$(mstdn_hex 32)" || true   # R5d: „check“ prüft Ordner (2750) + Geheimnis
MSTDN_WEB_ENV=$T/etc/ghostsozials-web.env; DOMAIN=example.org; mstdn_hardening_env; mstdn_sozapi_ensure
mstdn_autoup_note ok a b normal x; reset_logs; mstdn_check_r8
! has "$OUT" '^FAIL' ; t $(( $? == 0 )) "check: grün bei passendem Zustand"
has "$OUT" '^OK Update-Prüfung aus' && has "$OUT" '^OK Quell-Link .*ghostnode-labs/mastodon @ ghostsozial-v1\.11\.0' && has "$OUT" '^OK Version: Mastodon v5\.0\.1 – GhostSozial 1\.11\.0'; t $(( $? == 0 )) "check meldet Update-Prüfung, Quell-Tag, Version"
has "$OUT" '^OK Backup-Teil Mastodon: Datenbank \(pg_dump\) \+ mastodon\.env/mastodon-db\.env/mastodon\.conf'; t $(( $? == 0 )) "check meldet den Backup-Teil"
has "$OUT" 'Automatische Updates'; t $(( $? == 0 )) "check meldet den Stand der automatischen Updates"
sed -i 's/^UPDATE_CHECK_URL=$/UPDATE_CHECK_URL=https:\/\/api.joinmastodon.org\/update-check/' "$MSTDN_ENV"; reset_logs; mstdn_check_r8
has "$OUT" '^FAIL Update-Prüfung nicht ausgeschaltet'; t $(( $? == 0 )) "check: abweichende Umgebung (Prüfung an, Schalter aus) → Fehler"
mstdn_gn_env >/dev/null 2>&1
sed -i 's/^SOURCE_TAG=.*/SOURCE_TAG=ghostsozial-v0.0.1/' "$MSTDN_ENV"; reset_logs; mstdn_check_r8
has "$OUT" '^FAIL Quell-Link passt nicht'; t $(( $? == 0 )) "check: falscher Quell-Link → Fehler"
mstdn_gn_env >/dev/null 2>&1
mstdn_autoup_note kritisch a b normal "x"; reset_logs; mstdn_check_r8; has "$OUT" '^FAIL Automatisches Update: EINGRIFF NÖTIG'; t $(( $? == 0 )) "check: kritischer Lauf → Fehler"
MSTDN_AUTOUP=0; mstdn_autoup_note ok a b normal "x"; reset_logs; mstdn_check_r8; has "$OUT" '^WARN Automatische Updates sind AUS'; t $(( $? == 0 )) "check: Auto-Updates aus → Warnung"
MSTDN_AUTOUP=1

# Backup-Teil: Datenbank, Schlüssel (Einstellungen), Medien auf Wunsch
H=$(mstdn_backup_hook_text)
grep -q 'pg_dump -U .* -Fc' <<<"$H" && grep -q 'mastodon.conf mastodon.env mastodon-db.env' <<<"$H" && grep -q 'mastodon-medien.tar.gz' <<<"$H" && grep -q 'MSTDN_MEDIA_BACKUP' <<<"$H"; t $(( $? == 0 )) "Backup-Teil: pg_dump + Einstellungen/Schlüssel + Medien (wenn eingeschaltet)"
! grep -q 'rollback' <<<"$H"; t $(( $? == 0 )) "Backup-Teil: Rollback-Ordner nicht im Medien-Backup"

# Zeitplan nur mit Fork
MSTDN_SOURCE=original; mstdn_autoup_cron; [ ! -e "$MSTDN_AUTOUP_CRON" ]; t $(( $? == 0 )) "Zeitplan entfällt bei Quelle original"
MSTDN_SOURCE=ghostnode; mstdn_autoup_cron; grep -q 'CRON\|^30 3' "$MSTDN_AUTOUP_CRON"; t $(( $? == 0 )) "Zeitplan mit Fork da"

# Zustand für die Zentrale (echtes mstdn_state): gültiges JSON mit den neuen Kurzwerten
eval "$(root_func mstdn_state)"; mstdn_load; MSTDN_GN_TAG=ghostsozial-v1.11.0; MSTDN_SOURCE=ghostnode; MSTDN_UPDATE_CHECK=0
mstdn_autoup_note ok a b normal x; mstdn_state
python3 -I - "$MSTDN_STATE" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
ok = d["source_tag"] == "ghostsozial-v1.11.0" and d["gs_version"] == "1.11.0" and d["update_check"] is False and d["autoup_last"] == "ok" and isinstance(d["autoup_last_at"], int) and d["source"] == "ghostnode"
sys.exit(0 if ok else 1)
PY
t $(( $? == 0 )) "Zustand (mastodon.json): Quell-Tag, Version, Update-Prüfung, letzter Auto-Update-Lauf"

# ---- Härtung der Umgebung (R2)
: > "$MSTDN_ENV"; printf '%s\n' "ALLOWED_PRIVATE_ADDRESSES=10.0.0.0/8" "http_proxy=http://x:3128" "HTTPS_PROXY=http://x:3128" "RAILS_ENV=development" "AUTHORIZED_FETCH=false" "DB_PASS=geheim123456" >> "$MSTDN_ENV"
mstdn_hardening_env; is "$?" "0" "Härtung: ändert eine unsichere Umgebung"
is "$(mstdn_env_get AUTHORIZED_FETCH)|$(mstdn_env_get RAILS_ENV)" "true|production" "AUTHORIZED_FETCH=true, RAILS_ENV=production"
! grep -qiE '^(ALLOWED_PRIVATE_ADDRESSES|http_proxy|https_proxy|all_proxy)=' "$MSTDN_ENV"; t $(( $? == 0 )) "ALLOWED_PRIVATE_ADDRESSES und Proxy-Zeilen entfernt"
is "$(mstdn_env_get DB_PASS)" "geheim123456" "andere Werte (Geheimnisse) unberührt"
mstdn_hardening_env; is "$?" "1" "Härtung: zweiter Lauf unverändert"

# ---- Verbindung Webseite ↔ GhostSocials (Geheimnis nur auf dem Server, nie angezeigt)
MSTDN_WEB_ENV=$T/etc/ghostsozials-web.env; rm -f "$MSTDN_WEB_ENV"; MSTDN_HOST=social.example.org; DOMAIN=example.org; APP_USER=root
OUT_SZ=$(mstdn_sozapi_ensure 2>&1); rc=0; mstdn_sozapi_ensure >/dev/null 2>&1 || rc=$?
KID=$(mstdn_webenv_get GN_SOZAPI_KID); SEC=$(mstdn_webenv_get GN_SOZAPI_SECRET)
is "$KID" "k1" "Verbindung: Kennung k1"
[[ "$SEC" =~ ^[A-Za-z0-9_-]{43}$ ]]; t $(( $? == 0 )) "Geheimnis: 32 Zufallsbytes als base64url (43 Zeichen [A-Za-z0-9_-])"
is "$(stat -c %a "$MSTDN_WEB_ENV")" "640" "ghostsozials-web.env: 0640 (root:Webseiten-Benutzer)"
is "$(mstdn_webenv_get GN_SOZAPI_URL)" "https://social.example.org" "GN_SOZAPI_URL = https://<social-Host>"
is "$(mstdn_env_get GHOSTSOZIALS_SITE_URL)|$(mstdn_env_get GHOSTSOZIALS_SITE_KID)|$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET)" "https://example.org|k1|$SEC" "Mastodon-Umgebung: GHOSTSOZIALS_SITE_URL/_KID/_SECRET gleich"
is "$rc" "1" "zweiter Lauf: unverändert (Geheimnis nie überschrieben)"
[ "$(mstdn_webenv_get GN_SOZAPI_SECRET)" = "$SEC" ]; t $(( $? == 0 )) "… Geheimnis gleich geblieben"
! grep -q "$SEC" <<<"$OUT_SZ"$'\n'"$(mstdn_sozapi_status 2>&1)"; t $(( $? == 0 )) "Geheimnis steht in keiner Ausgabe"
# Mastodon-Seite verloren → aus der Webseiten-Datei angeglichen
sed -i '/^GHOSTSOZIALS_SITE_/d' "$MSTDN_ENV"; mstdn_sozapi_ensure; is "$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET)" "$SEC" "fehlende Mastodon-Werte werden aus der Webseiten-Datei angeglichen"
# Webseiten-Datei verloren → aus der Mastodon-Umgebung zurück (kein neues Geheimnis)
rm -f "$MSTDN_WEB_ENV"; mstdn_sozapi_ensure; is "$(mstdn_webenv_get GN_SOZAPI_SECRET)" "$SEC" "fehlende Webseiten-Datei wird aus der Mastodon-Umgebung wiederhergestellt"
# ungültiges Geheimnis (zu kurz) → neu erzeugt
printf "GN_SOZAPI_URL='x'\nGN_SOZAPI_KID='k1'\nGN_SOZAPI_SECRET='kurz'\n" > "$MSTDN_WEB_ENV"; sed -i '/^GHOSTSOZIALS_SITE_/d' "$MSTDN_ENV"; mstdn_sozapi_ensure
[[ "$(mstdn_webenv_get GN_SOZAPI_SECRET)" =~ ^[A-Za-z0-9_-]{43}$ ]] && [ "$(mstdn_webenv_get GN_SOZAPI_SECRET)" != kurz ]; t $(( $? == 0 )) "zu kurzes Geheimnis wird nicht übernommen"
SEC=$(mstdn_webenv_get GN_SOZAPI_SECRET)
# Rotation
: > "$DC_LOG"; ( mstdn_sozapi_cmd rotieren ) > "$T/rot.out" 2>&1
NSEC=$(mstdn_webenv_get GN_SOZAPI_SECRET)
is "$(mstdn_webenv_get GN_SOZAPI_KID)|$(mstdn_webenv_get GN_SOZAPI_KID_PREV)|$(mstdn_webenv_get GN_SOZAPI_SECRET_PREV)" "k2|k1|$SEC" "Rotation: neue Kennung k2, bisherige als _PREV"
[ "$NSEC" != "$SEC" ] && [[ "$NSEC" =~ ^[A-Za-z0-9_-]{43}$ ]]; t $(( $? == 0 )) "… neues Geheimnis (43 Zeichen)"
is "$(mstdn_env_get GHOSTSOZIALS_SITE_KID)|$(mstdn_env_get GHOSTSOZIALS_SITE_KID_PREV)|$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET_PREV)|$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET)" "k2|k1|$SEC|$NSEC" "… Mastodon-Umgebung genauso (_PREV bleibt gültig)"
! grep -q -e "$SEC" -e "$NSEC" "$T/rot.out"; t $(( $? == 0 )) "… Ausgabe ohne Geheimnisse"
has "$DC_LOG" 'up -d --force-recreate web sidekiq'; t $(( $? == 0 )) "… Web + Sidekiq neu gestartet"
mstdn_sozapi_status >/dev/null; t $(( $? == 0 )) "status: beide Seiten stimmen überein"
mstdn_sozapi_ensure; is "$?" "1" "nach Rotation: ensure ändert nichts (hält _PREV)"
( mstdn_sozapi_cmd rotieren ) >/dev/null 2>&1; is "$(mstdn_webenv_get GN_SOZAPI_KID)|$(mstdn_webenv_get GN_SOZAPI_KID_PREV)" "k3|k2" "zweite Rotation: k3, _PREV = k2"
( mstdn_sozapi_cmd alt-entfernen ) >/dev/null 2>&1
is "$(mstdn_webenv_get GN_SOZAPI_KID_PREV)|$(mstdn_env_get GHOSTSOZIALS_SITE_KID_PREV)" "|" "alt-entfernen: _PREV auf beiden Seiten weg"
grep -q 'GHOSTSOZIALS_SITE_URL' <<<"$(root_func mstdn_install)" || grep -q 'mstdn_sozapi_ensure' <<<"$(root_func mstdn_install)"; t $(( $? == 0 )) "install/update richtet die Verbindung ein"

# ---- nginx (R2): Eingang begrenzt + nur ActivityPub, /system/ mit CSP sandbox
eval "$(root_func mstdn_nginx_proxy)"; eval "$(root_func nginx_h2_listen 2>/dev/null)"; eval "$(root_func nginx_h2_on 2>/dev/null)"
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
MSTDN_SSO=0; NG=$(mstdn_nginx_conf 1)
grep -q 'limit_req_zone \$binary_remote_addr zone=gn_mstdn_inbox:10m rate=10r/s;' <<<"$NG"; t $(( $? == 0 )) "nginx: Zone 10 Anfragen/s je IP"
grep -q 'location ~ \^/(inbox|actor/inbox|users/\[^/\]+/inbox)\$ {' <<<"$NG" && grep -q 'limit_req zone=gn_mstdn_inbox burst=50 nodelay;' <<<"$NG" && grep -q 'limit_req_status 429;' <<<"$NG"; t $(( $? == 0 )) "nginx: /inbox, /actor/inbox und /users/*/inbox mit Spitze 50"
grep -q 'if (\$gn_mstdn_inbox_bad) { return 415; }' <<<"$NG"; t $(( $? == 0 )) "nginx: falscher Inhaltstyp → 415"
grep -q 'location \^~ /system/ {' <<<"$NG" && grep -q 'add_header Content-Security-Policy "sandbox" always;' <<<"$NG" && grep -q 'add_header Strict-Transport-Security' <<<"$NG"; t $(( $? == 0 )) "nginx: /system/ mit CSP sandbox + vorhandene Kopfzeilen"
# Inhaltstyp-Karte tatsächlich auswerten (nginx-Regeln in Python nachgebildet: erste passende Zeile gilt)
python3 -I - "$(mstdn_nginx_inbox_defs)" <<'PY'
import re, sys
rules = []
for l in sys.argv[1].splitlines():
    m = re.match(r'\s*"(~\*?)(.*)" (\d);$', l)
    if m: rules.append((m.group(1), m.group(2), int(m.group(3))))
def bad(method, ct):
    v = f"{method}:{ct}"
    for kind, rx, val in rules:
        if re.search(rx, v, re.I if kind == "~*" else 0): return val
    return 0
cases = [("POST", "application/activity+json", 0), ("POST", "application/activity+json; charset=utf-8", 0),
         ("POST", 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"', 0),
         ("POST", "application/ld+json", 0), ("POST", 'application/ld+json; charset=utf-8; profile="https://www.w3.org/ns/activitystreams"', 0),
         ("POST", "APPLICATION/ACTIVITY+JSON", 0), ("POST", "application/activity+jsonx", 1), ("POST", "application/json", 1), ("POST", "text/html", 1), ("POST", "", 1),
         ("POST", "application/x-www-form-urlencoded", 1), ("GET", "", 0), ("GET", "text/html", 0)]
sys.exit(0 if all(bad(m, c) == w for m, c, w in cases) else 1)
PY
t $(( $? == 0 )) "Inhaltstyp-Prüfung: activity+json und ld+json (auch mit profile/charset) erlaubt, alles andere bei POST 415, GET unberührt"

# ---- Tor (GHOSTNODE_GATE): nur gemeinsam mit allem anderen, Standard aus
eval "$(root_func mstdn_sso)"; eval "$(root_func mstdn_sso_link)"; eval "$(root_func mstdn_sso_cmd)"; mstdn_load
CID=gnc_0123456789abcdef01234567; CID2=gnc_aaaaaaaaaaaaaaaaaaaaaaaa
WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools" "$T/le/$MSTDN_HOST"; : > "$WEB_DIR/tools/ghostsozials-oidc.php"; : > "$WEB_DIR/tools/mastodon-oidc.php"; echo cert > "$T/le/$MSTDN_HOST/fullchain.pem"
MSTDN_LE=$T/le; MSTDN_SOURCE=ghostnode; MSTDN_WEB_ENV=$T/etc/ghostsozials-web.env; DOMAIN=example.org; APP_USER=root; YES=1; BACKUP_RC=0; MSTDN_SSO=0; mstdn_save
printf '{"client_id":"%s","secret":"gns_geheimes_tor_secret","created":true}\n' "$CID" > "$T/oidc_reply"
printf '{"client_id":"%s","secret":"gns_altes_secret","created":true}\n' "$CID2" > "$T/oidc_old_reply"
runuser() { echo "RUNUSER $*" >> "$DC_LOG"; case "$*" in *ghostsozials-oidc.php*) cat "$T/oidc_reply" ;; *mastodon-oidc.php*) cat "$T/oidc_old_reply" ;; esac; }
sso_web_ok() { return 0; }; sso_web_tool() { echo '{"sub":"7","email":"a@example.org"}'; }; sso_json() { python3 -I -c 'import sys,json; print(json.dumps(json.loads(sys.argv[1]).get(sys.argv[2], "")))' "$1" "$2"; }
mstdn_admin_sync() { :; }
good_owner() { printf 'GNTOR={"n":1,"id":42,"name":"chefin","owner":true,"tfa":true}\n' > "$T/tor_reply"; }
: > "$MSTDN_ENV"; chmod 600 "$MSTDN_ENV"; printf '%s\n' "OIDC_REDIRECT_URI=https://social.example.org/auth/auth/openid_connect/callback" "OIDC_CLIENT_ID=$CID2" "OIDC_CLIENT_SECRET=gns_altes_secret" "DB_PASS=geheim123456" >> "$MSTDN_ENV"
rm -f "$MSTDN_WEB_ENV"; mstdn_sozapi_ensure
is "$(mstdn_gate_on && echo an || echo aus)" "aus" "Tor: nach install/update aus (Standard)"
tor_try() { cp -a "$MSTDN_ENV" "$T/env.before"; : > "$OUT"; : > "$DC_LOG"; ( mstdn_tor_on "$@" ) >/dev/null 2>&1; TORRC=$?; }
printf 'GNTOR={"n":0}\n' > "$T/tor_reply"; tor_try; t $(( TORRC != 0 )) "Tor an: kein Owner-Konto → abgelehnt"
cmp -s "$T/env.before" "$MSTDN_ENV" && ! has "$DC_LOG" 'force-recreate|BACKUP'; t $(( $? == 0 )) "… nichts geändert, kein Neustart, kein Backup"
printf 'GNTOR={"n":1,"id":42,"name":"chefin","owner":false,"tfa":true}\n' > "$T/tor_reply"; tor_try; t $(( TORRC != 0 )) "Tor an: Konto ist nicht Owner → abgelehnt"
has "$OUT" 'nicht die Rolle Owner'; t $(( $? == 0 )) "… Grund genannt"
# Besitzerin 2026-12-20: „2FA in GhostSocials nicht gebraucht“ → ohne lokale 2FA wird das Tor trotzdem eingeschaltet, mit klarem Hinweis (Notzugang bleibt zu)
printf 'GNTOR={"n":1,"id":42,"name":"chefin","owner":true,"tfa":false}\n' > "$T/tor_reply"
cp -a "$MSTDN_ENV" "$T/env.t1"; cp -a "$MSTDN_CONF" "$T/conf.t1"; cp -a "$MSTDN_WEB_ENV" "$T/web.t1"
YES=1; tor_try; t $(( TORRC == 0 )) "Tor an: Owner ohne lokale 2FA → geht (kein Abbruch mehr)"
has "$OUT" 'hat keine lokale Zwei-Faktor-Anmeldung' && has "$OUT" 'Notzugang ohne Webseite' && has "$OUT" 'bleibt deshalb geschlossen, bis dort TOTP eingerichtet ist' && has "$OUT" 'nur über GhostID – mit der 2FA der Webseite' && has "$OUT" 'Das Tor wird trotzdem eingeschaltet'; t $(( $? == 0 )) "… klarer Hinweis: Notzugang zu, bis lokale 2FA da ist; Anmeldung nur über GhostID mit der 2FA der Webseite"
is "$(mstdn_env_get GHOSTNODE_GATE)|$(mstdn_env_get GHOSTNODE_EMERGENCY_USER_IDS)" "true|42" "… Tor an, Notzugangs-Konto eingetragen (im Fork ohne lokale 2FA nicht nutzbar: Ghostnode::Gate.emergency_user?)"
has "$OUT" 'Notzugang @chefin \(geschlossen, bis lokale 2FA eingerichtet ist\)'; t $(( $? == 0 )) "… Abschlussmeldung nennt den geschlossenen Notzugang"
cp -a "$T/env.t1" "$MSTDN_ENV"; cp -a "$T/conf.t1" "$MSTDN_CONF"; cp -a "$T/web.t1" "$MSTDN_WEB_ENV"; mstdn_load; YES=0   # Zustand für die weiteren Fälle zurücklegen
printf 'GNTOR={"n":2}\n' > "$T/tor_reply"; tor_try; t $(( TORRC != 0 )) "Tor an: mehrere Owner-Konten → Konto muss genannt werden"
printf 'GNTOR={"n":1,"id":0,"name":"x","owner":true,"tfa":true}\n' > "$T/tor_reply"; tor_try; t $(( TORRC != 0 )) "Tor an: unplausible Konto-Nummer → abgelehnt"
good_owner; YES=0; tor_try; t $(( TORRC != 0 )) "Tor an: ohne --yes → abgelehnt (Sitzungen enden einmal)"
has "$OUT" 'ALLE bestehenden Mastodon-Sitzungen'; t $(( $? == 0 )) "… Warnung: alle Sitzungen enden einmal"
cmp -s "$T/env.before" "$MSTDN_ENV"; t $(( $? == 0 )) "… Umgebung unverändert"; YES=1
rm -f "$MSTDN_LE/$MSTDN_HOST/fullchain.pem"; tor_try; t $(( TORRC != 0 )) "Tor an: ohne HTTPS-Zertifikat → abgelehnt"; echo cert > "$MSTDN_LE/$MSTDN_HOST/fullchain.pem"
mv "$WEB_DIR/tools/ghostsozials-oidc.php" "$T/x.php"; tor_try; t $(( TORRC != 0 )) "Tor an: Webseite ohne ghostsozials-oidc.php → abgelehnt"; mv "$T/x.php" "$WEB_DIR/tools/ghostsozials-oidc.php"
# Ping scheitert → abgelehnt, Umgebung zurückgelegt, kein Neustart
PING_RESULT=fail:Untrusted; tor_try; t $(( TORRC != 0 )) "Tor an: signierter Ping scheitert → abgelehnt"
cmp -s "$T/env.before" "$MSTDN_ENV"; t $(( $? == 0 )) "… Umgebung Byte für Byte zurückgelegt"
! has "$DC_LOG" 'force-recreate web streaming sidekiq'; t $(( $? == 0 )) "… kein Neustart"
PING_RESULT=ok
# Erfolg: alles in einem Schritt
good_owner; tor_try; t $(( TORRC == 0 )) "Tor an: Erfolg"
is "$(mstdn_env_get GHOSTNODE_GATE)|$(mstdn_env_get GHOSTNODE_EMERGENCY_USER_IDS)" "true|42" "GHOSTNODE_GATE=true + Notzugang = Konto-Nr. 42"
is "$(mstdn_env_get OIDC_REDIRECT_URI)" "https://social.example.org/auth/oidc/callback" "OIDC_REDIRECT_URI = /auth/oidc/callback"
is "$(mstdn_env_get OIDC_CLIENT_ID)|$(mstdn_env_get OIDC_CLIENT_SECRET)" "$CID|gns_geheimes_tor_secret" "neue OIDC-App der Webseite eingetragen"
has "$DC_LOG" 'ghostsozials-oidc.php ensure --url=https://social.example.org --rotate'; t $(( $? == 0 )) "… über tools/ghostsozials-oidc.php ensure --url=https://social.<domain> (neues Geheimnis)"
is "$(mstdn_env_get OIDC_ENABLED)|$(mstdn_env_get OMNIAUTH_ONLY)|$(mstdn_env_get GHOSTNODE_ONE_CLICK_SSO)|$(mstdn_env_get ONE_CLICK_SSO_LOGIN)" "true|false|true|true" "OIDC an, OMNIAUTH_ONLY=false, Direkt-Anmeldung an"
is "$(mstdn_env_get OIDC_ISSUER)|$(mstdn_env_get OIDC_AUTH_ENDPOINT)" "https://example.org|https://example.org/oauth/authorize" "OIDC-Adressen https"
is "$(mstdn_webenv_get GN_SOZAPI_URL)|$(mstdn_env_get GHOSTSOZIALS_SITE_URL)" "https://social.example.org|https://example.org" "Verbindung: Webseite → https://social.<domain> (nie http://127.0.0.1), Mastodon → https://<domain>"
mstdn_sozapi_status >/dev/null; t $(( $? == 0 )) "Verbindung: Kennung/Geheimnis gleich auf beiden Seiten"
has "$DC_LOG" '^BACKUP' && has "$DC_LOG" 'force-recreate web streaming sidekiq'; t $(( $? == 0 )) "Backup vorher, Neustart der drei Dienste"
! grep -q 'gns_geheimes_tor_secret' "$OUT"; t $(( $? == 0 )) "Geheimnis nie in der Ausgabe"
is "$(mstdn_gate_on && echo an || echo aus)" "an" "Tor: an"
MSTDN_PRIVATE_GROUP=$(id -gn); mstdn_private_dir; mstdn_env_add GHOSTSOZIALS_MEDIA_SECRET "$(mstdn_hex 32)" || true
mstdn_hardening_env; MSTDN_UPDATE_CHECK=0; mstdn_gn_env; mkdir -p "$CONF_DIR/backup.d"
reset_logs; mstdn_check_r8; has "$OUT" '^OK Tor: signierter Ping' && ! has "$OUT" '^FAIL'; t $(( $? == 0 )) "check bei Tor an: OIDC-Konfiguration + signierter Ping grün"
sed -i 's#^OIDC_REDIRECT_URI=.*#OIDC_REDIRECT_URI=https://social.example.org/auth/auth/openid_connect/callback#' "$MSTDN_ENV"
reset_logs; mstdn_check_r8; has "$OUT" '^FAIL Tor: OIDC_REDIRECT_URI ist nicht'; t $(( $? == 0 )) "check: falsche Rückkehr-Adresse bei Tor an → Fehler"
sed -i 's#^OIDC_REDIRECT_URI=.*#OIDC_REDIRECT_URI=https://social.example.org/auth/oidc/callback#' "$MSTDN_ENV"
PING_RESULT=fail:Unreachable; reset_logs; mstdn_check_r8; has "$OUT" '^FAIL Tor: signierter Ping'; t $(( $? == 0 )) "check: Ping scheitert → Fehler"; PING_RESULT=ok
# Update/Install darf die Tor-Umgebung nie zurückstellen
cp -a "$MSTDN_ENV" "$T/env.tor"; mstdn_sso >/dev/null 2>&1; cmp -s "$T/env.tor" "$MSTDN_ENV"; t $(( $? == 0 )) "install/update (mstdn_sso) lässt die Tor-Umgebung unverändert"
# Gesundheit nach dem Einschalten schlägt fehl → Rücknahme
tor_off_quiet() { ( mstdn_tor_off ) >/dev/null 2>&1; }
tor_off_quiet; is "$(mstdn_gate_on && echo an || echo aus)|$(mstdn_env_get GHOSTNODE_EMERGENCY_USER_IDS)" "aus|" "Tor aus: GATE und Notzugang weg"
is "$(mstdn_env_get OIDC_REDIRECT_URI)|$(mstdn_env_get OIDC_CLIENT_ID)" "https://social.example.org/auth/auth/openid_connect/callback|$CID2" "Tor aus: bisherige OIDC-App + alter Rückkehr-Pfad wieder da"
good_owner; HEALTH_BAD_TAG=''; cp -a "$MSTDN_ENV" "$T/env.before"
MSTDN_SSO=0; mstdn_save; cp -a "$MSTDN_CONF" "$T/conf.before"
mstdn_health() { [ -e "$T/health_off" ] && return 1; return 0; }
touch "$T/health_off"; : > "$DC_LOG"; ( mstdn_tor_on ) >/dev/null 2>&1; TORRC=$?; rm -f "$T/health_off"
t $(( TORRC != 0 )) "Tor an: antwortet Mastodon danach nicht → Fehler"
is "$(mstdn_gate_on && echo an || echo aus)" "aus" "… Umgebung zurückgelegt (Tor aus)"
cmp -s "$T/env.before" "$MSTDN_ENV"; t $(( $? == 0 )) "… Umgebung Byte für Byte wie vorher"
cmp -s "$T/conf.before" "$MSTDN_CONF"; t $(( $? == 0 )) "… mastodon.conf unverändert (MSTDN_SSO erst nach Erfolg gespeichert)"
eval "$(root_func mstdn_health)"

# ---- Owner-Konto mit der GhostID verknüpfen (nie zusammenführen)
MSTDN_SSO=1; mstdn_save; good_owner
printf 'GNLINK=ok\n' > "$T/link_reply"; : > "$OUT"; ( mstdn_owner_link_cmd Ghostchefin ) >/dev/null 2>&1; rc=$?
t $(( rc == 0 )) "owner-verknuepfen: einziges Owner-Konto wird gefunden und verknüpft"; has "$OUT" '@chefin ist mit der GhostID'; t $(( $? == 0 )) "… Meldung mit Konto und GhostID"
printf 'GNLINK=taken:fremd\n' > "$T/link_reply"; : > "$OUT"; ( mstdn_owner_link_cmd @chefin Ghostchefin ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "owner-verknuepfen: GhostID gehört schon zu einem anderen Konto → abgelehnt"
has "$OUT" '@fremd' && has "$OUT" 'nie automatisch zusammengeführt'; t $(( $? == 0 )) "… zeigt das andere Konto, kein Zusammenführen"
printf 'GNTOR={"n":2}\n' > "$T/tor_reply"; : > "$OUT"; ( mstdn_owner_link_cmd Ghostchefin ) >/dev/null 2>&1; t $(( $? != 0 )) "owner-verknuepfen: mehrere Owner → Konto muss genannt werden"
good_owner

# ---- nginx: /sidekiq und /pghero nur localhost + GhostVPN
NG=$(mstdn_nginx_conf 1)
for p in sidekiq pghero; do grep -A5 "location \^~ /$p {" <<<"$NG" | grep -q 'allow 10.77.0.0/24;' && grep -A6 "location \^~ /$p {" <<<"$NG" | grep -q 'deny all;'; t $(( $? == 0 )) "nginx: /$p nur 127.0.0.1 + 10.77.0.0/24, sonst 403"; done
grep -A3 'location \^~ /sidekiq {' <<<"$NG" | grep -q 'allow 127.0.0.1;'; t $(( $? == 0 )) "nginx: localhost erlaubt"
# Befehle verdrahtet
grep -q 'tor|gate) mstdn_tor_cmd' "$RSRC" && grep -q 'owner-verknuepfen|owner-link) mstdn_owner_link_cmd' "$RSRC"; t $(( $? == 0 )) "cmd_mastodon: tor + owner-verknuepfen"
