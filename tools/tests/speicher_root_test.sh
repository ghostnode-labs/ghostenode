#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für den Zusatzspeicher in server/ghostnode-root.sh (Block „gn-speicher“, Befehl „ghostnode speicher“) – nur mit Mocks:
# rclone, systemctl, mountpoint, findmnt, chattr, umount, ssh-keyscan, df sind Platzhalter; die „Storage Box“ ist ein Wegwerf-Ordner.
# Kein Netz, keine echten Konten, kein echtes Einhängen. Aufruf: bash tools/tests/speicher_root_test.sh < /dev/null
#   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'chattr -R -i "$T" 2>/dev/null; rm -rf "${T:?}"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qF -- "$2" "$1" && t 1 "$3" || t 0 "$3 (fehlt: „$2“)"; }

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Mocks (PATH zuerst)
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/bin" "$T/box" "$T/run" "$T/var"
export MOCK_LOG=$T/mock.log MOCK_MOUNTS=$T/mounts MOCK_ACTIVE=$T/active MOCK_BOX=$T/box MOCK_T=$T; : > "$MOCK_LOG"; : > "$MOCK_MOUNTS"; : > "$MOCK_ACTIVE"
export SP_UNIT_DIR=$T/units SP_MNT=$T/mnt; mkdir -p "$SP_UNIT_DIR"
cat > "$T/bin/rclone" <<'MOCK'
#!/bin/bash
args=(); while [ $# -gt 0 ]; do case "$1" in --config) shift 2 ;; *) args+=("$1"); shift ;; esac; done
echo "rclone ${args[*]}" >> "$MOCK_LOG"
p() {   # Box-Pfad; ein „eingehängter“ lokaler Pfad zeigt (wie FUSE) auf seinen Ordner auf der Box
  case "$1" in gn-speicher:*) echo "$MOCK_BOX/${1#gn-speicher:}"; return ;; esac
  if grep -qxF "$1" "$MOCK_MOUNTS"; then local f s; f=$(grep -l "^ExecStart=.* $1 " "$SP_UNIT_DIR"/*.service | head -n 1); s=$(grep -h '^ExecStart=' "$f" | awk '{print $3}'); echo "$MOCK_BOX/${s#gn-speicher:}"; else echo "$1"; fi
}
case "${args[0]}" in
  version) echo "rclone v1.76.0" ;;
  mkdir) mkdir -p "$(p "${args[1]}")" ;;
  copyto) d=$(p "${args[2]}"); mkdir -p "$(dirname "$d")"; cp "$(p "${args[1]}")" "$d" ;;
  cat) cat "$(p "${args[1]}")" ;;
  deletefile) rm -f "$(p "${args[1]}")" ;;
  about) [ -n "${MOCK_ABOUT:-}" ] && echo "$MOCK_ABOUT" || exit 1 ;;
  lsf) d=$(p "${args[-1]}"); [ -d "$d" ] && ls -A "$d" ;;
  copy) s=$(p "${args[1]}"); d=$(p "${args[2]}"); mkdir -p "$d"
        if [ "${MOCK_FAIL_COPY:-}" = 1 ]; then f=$(find "$s" -type f | head -n 1); [ -n "$f" ] && cp "$f" "$d/"; echo "ERROR : sftp: connection lost key_pass=GEHEIM12345678" >&2; exit 1; fi
        cp -a "$s/." "$d/" ;;
  check) s=$(p "${args[1]}"); d=$(p "${args[2]}")
        [ "${MOCK_FAIL_CHECK:-}" = 1 ] && { echo "ERROR : 1 differences found" >&2; exit 1; }
        (cd "$s" && find . -type f) | while read -r f; do [ -f "$d/$f" ] && [ "$(stat -c %s "$s/$f")" = "$(stat -c %s "$d/$f")" ] || exit 1; done ;;
  purge) rm -rf "$(p "${args[1]}")" ;;
  size) d=$(p "${args[-1]}"); echo "{\"count\":1,\"bytes\":$(du -sb "$d" | cut -f1)}" ;;
  moveto) s=$(p "${args[1]}"); d=$(p "${args[2]}"); mkdir -p "$(dirname "$d")"; mv "$s" "$d" ;;
  *) echo "unbekannt ${args[0]}" >&2; exit 2 ;;
esac
MOCK
cat > "$T/bin/systemctl" <<'MOCK'
#!/bin/bash
echo "systemctl $*" >> "$MOCK_LOG"
mnt() { grep -h '^ExecStart=' "$1" 2>/dev/null | awk '{print $4}'; }
q=0; [ "${1:-}" = is-active ] && { [ "${2:-}" = --quiet ] && n=$3 || n=$2; grep -qxF "$n" "$MOCK_ACTIVE"; exit; }
act=$1; shift; [ "${1:-}" = --now ] && shift
for u in "$@"; do
  n=${u%.service}; f="$SP_UNIT_DIR/$n.service"
  case "$act" in
    enable|start|restart)
      if [ -f "$f" ]; then
        m=$(mnt "$f"); [ "${MOCK_MOUNT_FAIL:-}" = "$n" ] && exit 1
        grep -qxF "$m" "$MOCK_MOUNTS" || echo "$m" >> "$MOCK_MOUNTS"
        if [ "$n" = ghostnode-speicher ]; then src=$(grep -h '^ExecStart=' "$f" | awk '{print $3}'); cp "$MOCK_BOX/${src#gn-speicher:}/.ghostnode-speicher-id" "$m/" 2>/dev/null; fi
      fi
      grep -qxF "$n" "$MOCK_ACTIVE" || echo "$n" >> "$MOCK_ACTIVE" ;;
    stop|disable)
      [ -f "$f" ] && { m=$(mnt "$f"); grep -vxF "$m" "$MOCK_MOUNTS" > "$MOCK_MOUNTS.n"; mv "$MOCK_MOUNTS.n" "$MOCK_MOUNTS"; }
      grep -vxF "$n" "$MOCK_ACTIVE" > "$MOCK_ACTIVE.n"; mv "$MOCK_ACTIVE.n" "$MOCK_ACTIVE" ;;
  esac
done
exit 0
MOCK
printf '#!/bin/bash\n[ "$1" = -q ] && shift; [ "$1" = -- ] && shift; grep -qxF "$1" "$MOCK_MOUNTS"\n' > "$T/bin/mountpoint"
printf '#!/bin/bash\ngrep -qxF "${@: -1}" "$MOCK_MOUNTS" && echo fuse.rclone\n' > "$T/bin/findmnt"
printf '#!/bin/bash\nexit 0\n' > "$T/bin/fusermount3"
printf '#!/bin/bash\necho "chattr $*" >> "$MOCK_LOG"\n' > "$T/bin/chattr"
printf '#!/bin/bash\necho "umount $*" >> "$MOCK_LOG"; m=${@: -1}; grep -vxF "$m" "$MOCK_MOUNTS" > "$MOCK_MOUNTS.n"; mv "$MOCK_MOUNTS.n" "$MOCK_MOUNTS"\n' > "$T/bin/umount"
printf '#!/bin/bash\necho "ssh-keyscan $*" >> "$MOCK_LOG"; h=${@: -1}; echo "[$h]:23 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHOSTKEYHOSTKEYHOSTKEYHOSTKEYHOSTKEYHOSTKEY0"\n' > "$T/bin/ssh-keyscan"
cat > "$T/bin/ssh-keygen" <<'MOCK'
#!/bin/bash
echo "ssh-keygen $*" >> "$MOCK_LOG"
f=; while [ $# -gt 0 ]; do case "$1" in -f) f=$2; shift 2 ;; -l) shift ;; *) shift ;; esac; done
case " $* " in *" -lf "*) ;; esac
if [ -n "$f" ] && [ ! -e "$f" ]; then printf -- '-----BEGIN OPENSSH PRIVATE KEY-----\nPRIVATSCHLUESSEL-GEHEIM\n-----END OPENSSH PRIVATE KEY-----\n' > "$f"; echo "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUB ghostnode-speicher@test" > "$f.pub"
else echo "256 SHA256:abcdefFINGERPRINT [host]:23 (ED25519)"; fi
MOCK
cat > "$T/bin/df" <<'MOCK'
#!/bin/bash
t=${@: -1}
if [ "$t" = "$SP_MNT" ]; then echo "1B-blocks Used Avail"; echo "${MOCK_DF:-1099511627776 109951162777 989560464999}"; exit 0; fi
exec /bin/df "$@"
MOCK
chmod +x "$T/bin"/*
PATH="$T/bin:$PATH"; hash -r

eval "$(sed -n '/^save_kv() {/,/^}/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-speicher/,/^# <<< gn-speicher/p' "$SCRIPT")"
declare -F sp_setup sp_test sp_on sp_off sp_b_on sp_b_off sp_bereich sp_watch sp_check sp_status cmd_speicher sp_conflict >/dev/null; t $(( $? == 0 )) "gn-speicher-Block gefunden"
OUT=$T/out.log; : > "$OUT"
sp_count() {   # FUSE nachgebildet: über einen „eingehängten“ Pfad zählen die Dateien auf der Box
    local f src
    if grep -qxF "$1" "$MOCK_MOUNTS"; then f=$(grep -l "^ExecStart=.* $1 " "$SP_UNIT_DIR"/*.service | head -n 1); src=$(grep -h '^ExecStart=' "$f" | awk '{print $3}')
        find "$MOCK_BOX/${src#gn-speicher:}" \( -type f -o -type l \) | wc -l
    else find "$1" -xdev \( -type f -o -type l \) | wc -l; fi
}
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
SP_DIR=$CONF_DIR/speicher; SP_CONF=$SP_DIR/speicher.conf; SP_RCONF=$SP_DIR/rclone.conf; SP_KEY=$SP_DIR/id_ed25519; SP_KH=$SP_DIR/known_hosts; SP_B_D=$SP_DIR/bereiche
SP_CACHE_D=$T/cache; SP_STATUS=$T/var/speicher.json; SP_JOB=$T/var/speicher.job; SP_LOCK=$T/run/speicher.lock; SP_BIN=$T/bin/rclone; SP_HOOK=$CONF_DIR/backup.d/speicher.sh
SP_CLOUD_D=$CONF_DIR/cloud.d; SP_CLOUD_RCONF=$CONF_DIR/rclone.conf
SP_P_FDROID=$T/web/fdroid; SP_P_MASTODON=$T/mstdn/system; SP_P_PELICAN=$T/pelican/backups
YES=0
run() { ARGS=("$@"); ( cmd_speicher ) >> "$OUT" 2>&1 < /dev/null; }
dbg() { tail -n "${1:-5}" "$OUT"; }

# ---- Hilfe, Tab-Vervollständigung, Befehl, Parser, Wächter, Prüfung
grep -q '  speicher \[status|einrichten' "$SCRIPT"; t $(( $? == 0 )) "Hilfe: „ghostnode speicher“"
grep -q 'compgen -W "status einrichten test an aus bereich entfernen hilfe"' "$SCRIPT"; t $(( $? == 0 )) "Tab-Vervollständigung: Unterbefehle"
grep -q "compgen -W \"alle $(sp_names | tr '\n' ' ' | sed 's/ $//')\"" "$SCRIPT"; t $(( $? == 0 )) "Tab-Vervollständigung: alle Bereiche der Tabelle + alle"
grep -q 'secrets bungie speicher socialapi' "$SCRIPT"; t $(( $? == 0 )) "Tab-Vervollständigung: Befehl speicher"
grep -q 'speicher|zusatzspeicher) \[ -f "$CONF" \] || die .*cmd_speicher ;;' "$SCRIPT"; t $(( $? == 0 )) "Befehl: ghostnode speicher"
grep -q 'case "$CMD" in speicher|zusatzspeicher) continue ;; esac' "$SCRIPT"; t $(( $? == 0 )) "Options-Parser lässt Unterbefehle durch"
grep -q '/usr/local/bin/ghostnode speicher waechter || rc=1' "$SCRIPT"; t $(( $? == 0 )) "Wächter ruft „speicher waechter“ auf"
grep -q '^    sp_check   #' "$SCRIPT"; t $(( $? == 0 )) "ghostnode check prüft den Zusatzspeicher"
grep -q 'sp_refresh ) || warn' "$SCRIPT"; t $(( $? == 0 )) "ghostnode update frischt die Dienst-Dateien auf"
sp_help | grep -q 'bereich an NAME|alle'; t $(( $? == 0 )) "speicher hilfe: bereich an NAME|alle"
grep -q 'Zusatzspeicher' "$HERE/../../server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md: Abschnitt Zusatzspeicher"

# ---- nie Datenbanken, Mail, Backups, System
for p in /var/lib/mysql/x /var/backups/ghostnode /etc/ghostnode /var/vmail /root/x / /var/lib/mariadb-data "$SP_MNT/x" relativ /a/../b; do
    ( sp_path_ok "$p" ) 2>/dev/null; t $(( $? != 0 )) "Pfad abgelehnt: $p"
done
( sp_path_ok /var/www/ghostnode/fdroid ); t $(( $? == 0 )) "Pfad erlaubt: Webseite/fdroid"
is "$(sp_umask_of 755)/$(sp_umask_of 750)/$(sp_umask_of 0700)" "0022/0027/0077" "umask aus den Ordnerrechten"

# ---- Trennung von den Backups
mkdir -p "$SP_CLOUD_D"
printf "CLOUD_ENABLED='1'\nCLOUD_REMOTE='gn-box'\nCLOUD_TYPE='sftp'\nCLOUD_DIR='gn'\nCLOUD_HOST='u735194.your-storagebox.de'\nCLOUD_USER='u735194-sub1'\nCLOUD_PORT='23'\n" > "$SP_CLOUD_D/box.conf"
printf "CLOUD_ENABLED='1'\nCLOUD_REMOTE='storagebox'\nCLOUD_DIR='backups'\n" > "$SP_CLOUD_D/alt.conf"
printf '[storagebox]\ntype = sftp\nhost = u999.your-storagebox.de\nuser = u999\nport = 23\nkey_pass = GEHEIMPASSWORT123\n\n[gd]\ntype = drive\ntoken = {"access_token":"ya29.GEHEIM"}\n' > "$SP_CLOUD_RCONF"
sp_backup_targets > "$T/bt" 2>&1
is "$(sort "$T/bt" | tr '\n' ';')" "alt|u999.your-storagebox.de|u999|backups;box|u735194.your-storagebox.de|u735194-sub1|gn;" "Backup-Ziele erkannt (auch nur in rclone.conf eingetragen)"
! grep -q GEHEIM "$T/bt"; t $(( $? == 0 )) "… ohne Geheimnisse aus rclone.conf"
( sp_conflict u735194-sub1.your-storagebox.de u735194-sub1 ) 2>"$T/c1"; t $(( $? != 0 )) "abgelehnt: derselbe Sub-Account wie das Backup-Ziel"
grep -q 'eigenen Sub-Account' "$T/c1"; t $(( $? == 0 )) "… mit Hinweis auf eigenen Sub-Account"
( sp_conflict u735194.your-storagebox.de u735194 ) 2>/dev/null; t $(( $? != 0 )) "abgelehnt: Hauptkonto, wenn ein Backup-Ziel ein Sub-Account derselben Box ist"
( sp_conflict u999-sub3.your-storagebox.de u999 ) 2>/dev/null; t $(( $? != 0 )) "abgelehnt: derselbe Zugang (nur in rclone.conf des Backups)"
( sp_conflict u735194-sub2.your-storagebox.de u735194-sub2 ) >/dev/null 2>&1; t $(( $? == 0 )) "erlaubt: eigener Sub-Account sub2"
( sp_conflict u999-sub2.your-storagebox.de u999-sub2 ) > "$T/c2" 2>&1; t $(( $? == 0 )) "erlaubt: Sub-Account, Backup im Hauptkonto (Hinweis)"
grep -q 'sieht nur seinen eigenen Ordner' "$T/c2"; t $(( $? == 0 )) "… mit Hinweis"
( sp_conflict box.example.org u1 ) >/dev/null 2>&1; t $(( $? == 0 )) "erlaubt: andere Box"
ARGS=(einrichten --host=u735194.your-storagebox.de --user=u735194-sub1); ( cmd_speicher ) >> "$OUT" 2>&1 < /dev/null; t $(( $? != 0 )) "einrichten mit dem Backup-Zugang: abgebrochen"
[ ! -e "$SP_CONF" ] && [ ! -e "$SP_RCONF" ] && [ ! -e "$SP_KEY" ]; t $(( $? == 0 )) "… und nichts angelegt"

# ---- einrichten
run einrichten --host=u735194-sub2.your-storagebox.de --user=u735194-sub2; t $(( $? == 0 )) "einrichten mit eigenem Sub-Account $(dbg 4)"
is "$(stat -c %a "$SP_DIR")/$(stat -c %a "$SP_KEY")/$(stat -c %a "$SP_RCONF")/$(stat -c %a "$SP_KH")/$(stat -c %a "$SP_CONF")" "700/600/600/600/600" "Rechte: Ordner 0700, Schlüssel/Zugang/known_hosts/Einstellungen 0600"
has "$SP_RCONF" "[gn-speicher]" "eigene rclone.conf: Zugang gn-speicher"
has "$SP_RCONF" "type = sftp" "… sftp"; has "$SP_RCONF" "port = 23" "… Port 23"; has "$SP_RCONF" "key_file = $SP_KEY" "… eigener Schlüssel"; has "$SP_RCONF" "known_hosts_file = $SP_KH" "… known_hosts"
! grep -q 'gn-speicher' "$SP_CLOUD_RCONF"; t $(( $? == 0 )) "rclone.conf der Backups bleibt unberührt"
has "$SP_KH" "[u735194-sub2.your-storagebox.de]:23 ssh-ed25519" "known_hosts per ssh-keyscan"
has "$OUT" "SHA256:abcdefFINGERPRINT" "Fingerabdruck des Hosts angezeigt"
has "$OUT" "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPUB" "öffentlicher Schlüssel angezeigt"
! grep -q "PRIVATSCHLUESSEL\|GEHEIM" "$OUT"; t $(( $? == 0 )) "privater Schlüssel/Geheimnisse nie auf dem Bildschirm"
has "$SP_CONF" "SP_ON='0'" "neu eingerichtet: noch aus"
grep -qE "^SP_ID='[0-9a-f]{32}'$" "$SP_CONF"; t $(( $? == 0 )) "Kennung der Box erzeugt"
has "$SP_HOOK" "zusatzspeicher-bereiche.txt" "Backup-Hook: nur die Liste der Bereiche"
! grep -qE 'id_ed25519|rclone.conf|tar ' "$SP_HOOK"; t $(( $? == 0 )) "… keine Schlüssel, keine Inhalte"
cp "$SP_KEY" "$T/key.copy"; run einrichten; cmp -s "$SP_KEY" "$T/key.copy"; t $(( $? == 0 )) "erneut einrichten: vorhandener Schlüssel bleibt"

# ---- Dienst-Dateien
sp_load
U=$(sp_main_unit_text)
grep -q '^Type=notify$' <<<"$U" && grep -q '^Restart=on-failure$' <<<"$U" && grep -q '^After=network-online.target$' <<<"$U" && grep -q '^Wants=network-online.target$' <<<"$U"; t $(( $? == 0 )) "Haupt-Dienst: Type=notify, Restart=on-failure, nach dem Netz"
grep -q "^ExecStart=$SP_BIN mount gn-speicher:ghostnode-speicher $SP_MNT --config $SP_RCONF --vfs-cache-mode writes " <<<"$U" && grep -q -- '--umask 077$' <<<"$U"; t $(( $? == 0 )) "Haupt-Dienst: ganze Box, VFS-Cache writes, nur root"
! grep -q -- '--allow-other' <<<"$U"; t $(( $? == 0 )) "Haupt-Dienst: ohne --allow-other"
SP_B_PATH=/var/www/ghostnode/fdroid; SP_B_UID=0; SP_B_GID=33; SP_B_MODE=750; B=$(sp_b_unit_text fdroid)
grep -q "^ExecStart=$SP_BIN mount gn-speicher:ghostnode-speicher/bereiche/fdroid /var/www/ghostnode/fdroid .*--allow-other --default-permissions --uid 0 --gid 33 --umask 0027$" <<<"$B"; t $(( $? == 0 )) "Bereich-Dienst: Original-Pfad, Besitzer/Rechte, --default-permissions"
grep -q '^Type=notify$' <<<"$B" && grep -q "^After=network-online.target ghostnode-speicher.service$" <<<"$B" && grep -q '^ExecStopPost=-/bin/umount -l /var/www/ghostnode/fdroid$' <<<"$B"; t $(( $? == 0 )) "Bereich-Dienst: notify, Reihenfolge, Aufräumen"
SP_CACHE_MODE=full; SP_CACHE_MAX=25G; grep -q -- '--vfs-cache-mode full .*--vfs-cache-max-size 25G' <<<"$(sp_b_unit_text fdroid)"; t $(( $? == 0 )) "Cache full: mit Obergrenze"
sp_load
is "$(sp_dropin_text mastodon-medien | tr '\n' ' ')" "# erzeugt von ghostnode-root.sh (Block gn-speicher) [Unit] Wants=ghostnode-speicher-mastodon-medien.service After=ghostnode-speicher-mastodon-medien.service " "Drop-in: Dienst nach dem Bereich"

# ---- test + an
run an; t $(( $? != 0 )) "an vor dem Test: abgelehnt (Kennung fehlt)"
run test; t $(( $? == 0 )) "test: schreiben, lesen, löschen"
is "$(cat "$T/box/ghostnode-speicher/.ghostnode-speicher-id")" "$SP_ID" "test legt die Kennung auf der Box an"
[ -z "$(ls -A "$T/box/ghostnode-speicher" | grep -v '^.ghostnode-speicher-id$')" ]; t $(( $? == 0 )) "… Testdatei wieder weg"
mkdir -p "$T/box/fremd"; printf 'andere' > "$T/box/fremd/.ghostnode-speicher-id"
( SP_CONF2=1; sed -i "s/^SP_PFAD=.*/SP_PFAD='fremd'/" "$SP_CONF"; ARGS=(test); cmd_speicher ) >> "$OUT" 2>&1; t $(( $? != 0 )) "test: fremde Kennung im Ordner → abgelehnt"
sed -i "s/^SP_PFAD=.*/SP_PFAD='ghostnode-speicher'/" "$SP_CONF"
run bereich an fdroid --ja; t $(( $? != 0 )) "bereich an, solange die Box aus ist: abgelehnt"
run an; t $(( $? == 0 )) "an: Box eingehängt"
[ -f "$SP_UNIT_DIR/ghostnode-speicher.service" ] && grep -qxF "$SP_MNT" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… Dienst geschrieben und gestartet"
has "$SP_CONF" "SP_ON='1'" "… und an"
sp_load; sp_main_ok; t $(( $? == 0 )) "Kennung über den Mount geprüft"

# ---- Bereich an: kopieren, prüfen, umschalten
mkdir -p "$SP_P_FDROID/.snap/1/repo" "$T/web"; for i in 1 2 3; do head -c $((i * 1000)) /dev/urandom > "$SP_P_FDROID/.snap/1/repo/app$i.apk"; done
printf '{"updated":1}' > "$SP_P_FDROID/status.json"; chmod 755 "$SP_P_FDROID"
run bereich an fdroid; t $(( $? != 0 )) "bereich an ohne Terminal und ohne --ja: abgelehnt"
[ -f "$SP_P_FDROID/status.json" ] && [ ! -f "$SP_B_D/fdroid.conf" ]; t $(( $? == 0 )) "… nichts verändert"
: > "$MOCK_LOG"
run bereich an fdroid --ja; t $(( $? == 0 )) "bereich an fdroid --ja $(tail -n 3 "$OUT")"
is "$(find "$T/box/ghostnode-speicher/bereiche/fdroid" -type f | wc -l)" "4" "Dateien auf der Box"
grep -q "^rclone copy $SP_P_FDROID gn-speicher:ghostnode-speicher/bereiche/fdroid " "$MOCK_LOG" && grep -q "^rclone check $SP_P_FDROID gn-speicher:ghostnode-speicher/bereiche/fdroid --one-way" "$MOCK_LOG"; t $(( $? == 0 )) "rclone copy + rclone check (one-way)"
is "$(stat -c %a "$SP_P_FDROID")" "0" "leerer Ordner unter dem Einhängepunkt: chmod 000"
grep -q "^chattr +i $SP_P_FDROID$" "$MOCK_LOG"; t $(( $? == 0 )) "… und chattr +i (fail closed)"
[ -z "$(ls -A "$SP_P_FDROID")" ]; t $(( $? == 0 )) "lokale Daten weg (Platz frei)"
! ls -d "$SP_P_FDROID".vor-speicher-* >/dev/null 2>&1; t $(( $? == 0 )) "… lokale Kopie nach erfolgreicher Prüfung gelöscht"
[ -f "$SP_UNIT_DIR/ghostnode-speicher-fdroid.service" ] && grep -qxF "$SP_P_FDROID" "$MOCK_MOUNTS"; t $(( $? == 0 )) "Bereich-Dienst geschrieben und eingehängt"
has "$SP_B_D/fdroid.conf" "SP_B_PATH='$SP_P_FDROID'" "Zustand gespeichert"; has "$SP_B_D/fdroid.conf" "SP_B_MODE='755'" "… mit Rechten"
grep -q 'lokal frei vorher' "$OUT"; t $(( $? == 0 )) "Größen vorher/nachher angezeigt"
run bereich an fdroid --ja; t $(( $? == 0 )) "bereich an (schon ausgelagert): nichts zu tun"

# ---- Ausfall: Box weg → Schreiben in den leeren Ordner scheitert, Wächter hängt neu ein, check warnt
sed -i "\|^$SP_P_FDROID\$|d" "$MOCK_MOUNTS"
sp_b_ok fdroid; t $(( $? != 0 )) "Mount weg erkannt (nur leerer Ordner)"
: > "$OUT"; ( sp_check ) >> "$OUT" 2>&1; grep -q "WARN Zusatzspeicher-Bereich „fdroid“ ist NICHT erreichbar" "$OUT"; t $(( $? == 0 )) "check warnt: Bereich nicht erreichbar"
: > "$MOCK_LOG"; ( sp_watch ) >> "$OUT" 2>&1; rc=$?
t $(( rc != 0 )) "Wächter meldet die Reparatur"; grep -q "^systemctl restart ghostnode-speicher-fdroid.service" "$MOCK_LOG" && grep -qxF "$SP_P_FDROID" "$MOCK_MOUNTS"; t $(( $? == 0 )) "Wächter hängt den Bereich neu ein"
python3 -c 'import json,sys; j=json.load(open(sys.argv[1])); b={x["name"]:x for x in j["bereiche"]}; assert j["configured"] and j["on"] and j["mounted"] and b["fdroid"]["active"] and b["fdroid"]["mounted"] and not b["mastodon-medien"]["installed"] and j["total"]==1099511627776' "$SP_STATUS" 2>"$T/je"; t $(( $? == 0 )) "Status-JSON für die Zentrale $(head -c 200 "$T/je")"
! grep -qE 'PRIVAT|GEHEIM|BEGIN OPENSSH|key_file' "$SP_STATUS"; t $(( $? == 0 )) "Status-JSON ohne Schlüssel"
sed -i "\|^$SP_MNT\$|d" "$MOCK_MOUNTS"
mkdir -p "$SP_P_MASTODON"; printf x > "$SP_P_MASTODON/a.png"
run bereich an mastodon-medien --ja; t $(( $? != 0 )) "bereich an bei ausgehängter Box: abgelehnt"
[ -f "$SP_P_MASTODON/a.png" ]; t $(( $? == 0 )) "… nichts verändert"
( sp_watch ) >> "$OUT" 2>&1; grep -qxF "$SP_MNT" "$MOCK_MOUNTS"; t $(( $? == 0 )) "Wächter hängt die Box neu ein"

# ---- Rücknahme bei Fehlern (Kopieren, Prüfen, Einhängen) – Dienste laufen danach wieder
mkdir -p "$SP_P_MASTODON/cache"; printf y > "$SP_P_MASTODON/cache/b.png"; echo ghostnode-mastodon >> "$MOCK_ACTIVE"
: > "$MOCK_LOG"; : > "$OUT"
MOCK_FAIL_COPY=1 run bereich an mastodon-medien --ja; t $(( $? != 0 )) "Kopieren schlägt fehl → Fehler"
[ -f "$SP_P_MASTODON/a.png" ] && [ -f "$SP_P_MASTODON/cache/b.png" ] && ! grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… lokal unverändert"
[ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ]; t $(( $? == 0 )) "… Teilkopie auf der Box wieder weg, kein Zustand"
grep -q "^systemctl stop ghostnode-mastodon" "$MOCK_LOG" && grep -q "^systemctl start ghostnode-mastodon" "$MOCK_LOG" && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"; t $(( $? == 0 )) "… Dienst angehalten und wieder gestartet"
! grep -q 'GEHEIM' "$OUT"; t $(( $? == 0 )) "… Fehlermeldung von rclone ohne Geheimnisse"
MOCK_FAIL_CHECK=1 run bereich an mastodon-medien --ja; t $(( $? != 0 )) "Prüfung schlägt fehl → Fehler"
[ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ]; t $(( $? == 0 )) "… lokal unverändert, Box sauber"
MOCK_MOUNT_FAIL=ghostnode-speicher-mastodon-medien run bereich an mastodon-medien --ja; t $(( $? != 0 )) "Einhängen schlägt fehl → zurückgerollt"
[ -f "$SP_P_MASTODON/a.png" ] && [ "$(stat -c %a "$SP_P_MASTODON")" != 0 ] && ! ls -d "$SP_P_MASTODON".vor-speicher-* >/dev/null 2>&1; t $(( $? == 0 )) "… Original-Ordner wieder da"
[ ! -f "$SP_UNIT_DIR/ghostnode-speicher-mastodon-medien.service" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ]; t $(( $? == 0 )) "… Dienst-Datei, Zustand und Box-Kopie weg"
grep -qx ghostnode-mastodon "$MOCK_ACTIVE"; t $(( $? == 0 )) "… Mastodon läuft wieder"
mkdir -p "$T/box/ghostnode-speicher/bereiche/mastodon-medien"; printf r > "$T/box/ghostnode-speicher/bereiche/mastodon-medien/rest"
run bereich an mastodon-medien --ja; t $(( $? != 0 )) "Rest auf der Box: abgelehnt (nichts überschrieben)"
rm -rf "$T/box/ghostnode-speicher/bereiche/mastodon-medien"
MOCK_DF="1000 999 1" run bereich an mastodon-medien --ja; t $(( $? != 0 )) "zu wenig Platz auf der Box: abgelehnt $(dbg 4)"

# ---- aus (ganze Box) mit ausgelagerten Bereichen: nur mit --trotzdem
run aus; t $(( $? != 0 )) "speicher aus mit ausgelagerten Bereichen: abgelehnt"
grep -qxF "$SP_MNT" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… bleibt eingehängt"

# ---- alle: Tabelle, Bestätigung, der Reihe nach, Halt beim ersten Fehler
mkdir -p "$SP_P_PELICAN"; head -c 5000 /dev/urandom > "$SP_P_PELICAN/s1.tar.gz"; chmod 700 "$SP_P_PELICAN"
: > "$OUT"; run bereich an alle; t $(( $? != 0 )) "an alle ohne --ja und ohne Terminal: abgelehnt"
grep -q 'mastodon-medien' "$OUT" && grep -q 'pelican-backups' "$OUT" && grep -q 'Frei (Box)' "$OUT" && grep -q 'Dauer' "$OUT" && ! grep -q '^  fdroid ' "$OUT"; t $(( $? == 0 )) "Tabelle: nur lokale Bereiche, Größe, frei, Dauer $(dbg 8)"
: > "$OUT"; MOCK_MOUNT_FAIL=ghostnode-speicher-pelican-backups run bereich an alle --ja; t $(( $? != 0 )) "an alle: Fehler beim zweiten Bereich"
[ -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -f "$SP_B_D/pelican-backups.conf" ] && [ -f "$SP_P_PELICAN/s1.tar.gz" ]; t $(( $? == 0 )) "… erster ausgelagert, zweiter zurückgerollt"
grep -q 'Fertig: mastodon-medien' "$OUT" && grep -q 'Angehalten bei „pelican-backups“' "$OUT"; t $(( $? == 0 )) "… Bericht: fertig + angehalten bei $(dbg 6)"
grep -q '^state=Fehler' "$SP_JOB"; t $(( $? == 0 )) "… Auftrags-Stand: Fehler"
run bereich an alle --ja; t $(( $? == 0 )) "an alle: Rest erledigt"
[ -f "$SP_B_D/pelican-backups.conf" ] && has "$SP_B_D/pelican-backups.conf" "SP_B_MODE='700'" "… Pelican-Backups mit Rechten 700"
grep -q -- "--umask 0077$" "$SP_UNIT_DIR/ghostnode-speicher-pelican-backups.service"; t $(( $? == 0 )) "… Mount nur für root lesbar"
[ -f "$SP_UNIT_DIR/ghostnode-mastodon.service.d/ghostnode-speicher-mastodon-medien.conf" ]; t $(( $? == 0 )) "Drop-in für Mastodon geschrieben"

# ---- Bereich aus: zurückholen
: > "$MOCK_LOG"; chown 991:991 "$T/box/ghostnode-speicher/bereiche/mastodon-medien" 2>/dev/null
sed -i "s/^SP_B_UID=.*/SP_B_UID='991'/; s/^SP_B_GID=.*/SP_B_GID='991'/" "$SP_B_D/mastodon-medien.conf"
run bereich aus mastodon-medien --ja; t $(( $? == 0 )) "bereich aus mastodon-medien $(tail -n 2 "$OUT")"
[ -f "$SP_P_MASTODON/a.png" ] && [ -f "$SP_P_MASTODON/cache/b.png" ] && ! grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… Dateien wieder lokal, nicht mehr eingehängt"
is "$(stat -c %u:%g "$SP_P_MASTODON/a.png")" "991:991" "… Besitzer wiederhergestellt"
grep -q "^rclone copy $SP_P_MASTODON $SP_P_MASTODON.zurueck-" "$MOCK_LOG"; t $(( $? == 0 )) "… über den eingehängten Bereich gelesen (VFS-Cache mit noch nicht hochgeladenen Änderungen)"
grep -q "^chattr -i $SP_P_MASTODON$" "$MOCK_LOG"; t $(( $? == 0 )) "… Schreibschutz des leeren Ordners entfernt"
[ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -f "$SP_UNIT_DIR/ghostnode-speicher-mastodon-medien.service" ] && [ ! -e "$SP_UNIT_DIR/ghostnode-mastodon.service.d/ghostnode-speicher-mastodon-medien.conf" ]; t $(( $? == 0 )) "… Zustand, Dienst, Drop-in weg"
[ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ] && ls -d "$T/box/ghostnode-speicher/alt/mastodon-medien-"* >/dev/null 2>&1; t $(( $? == 0 )) "… Kopie auf der Box nach alt/ verschoben (nicht gelöscht)"
MOCK_FAIL_COPY=1 run bereich aus fdroid --ja; t $(( $? != 0 )) "aus: Kopieren schlägt fehl → bleibt ausgelagert"
[ -f "$SP_B_D/fdroid.conf" ] && grep -qxF "$SP_P_FDROID" "$MOCK_MOUNTS" && ! ls -d "$SP_P_FDROID".zurueck-* >/dev/null 2>&1; t $(( $? == 0 )) "… eingehängt, keine halbe lokale Kopie"
run bereich aus alle --ja; t $(( $? == 0 )) "aus alle"
[ -z "$(sp_active_names)" ] && [ -f "$SP_P_FDROID/.snap/1/repo/app3.apk" ] && [ -f "$SP_P_PELICAN/s1.tar.gz" ]; t $(( $? == 0 )) "… alle Bereiche wieder lokal"
run aus; t $(( $? == 0 )) "speicher aus (ohne ausgelagerte Bereiche)"
! grep -qxF "$SP_MNT" "$MOCK_MOUNTS" && grep -q "^SP_ON='0'" "$SP_CONF"; t $(( $? == 0 )) "… ausgehängt, Einstellungen bleiben"

# ---- Agent: Aufträge + Status
sed -n "/^    cat >> \/usr\/local\/sbin\/ghostnode-agent <<'EOF2'/,/^EOF2/p" "$SCRIPT" | sed '1d;$d' > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
printf '{"configured":true,"time":5,"on":true,"host":"u1-sub2.your-storagebox.de","user":"u1-sub2","port":23,"dir":"gn","cache":"writes","mounted":true,"total":100,"used":10,"free":90,"warn_pct":90,"bereiche":[{"name":"fdroid","label":"x","path":"/var/www/ghostnode/fdroid","installed":true,"active":true,"mounted":false,"size":5,"since":3},{"name":"../böse","label":"y"}],"job":{"time":4,"state":"ok","msg":"fertig"},"key":"GEHEIM"}' > "$T/sp.json"
cat > "$T/agent_sp.py" <<'PYT'
import sys, json, importlib.util
T = sys.argv[1]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
def sa(act, arg):
    r = a.special_action(act, arg)
    return 'NONE' if r is None else ('ERR' if r[0][0] == 'sh' else ' '.join(r[0][1:]) + ' t=%d' % r[1])
for act, arg in [('speicher_bereich', 'fdroid an'), ('speicher_bereich', 'alle aus'), ('speicher_test', ''), ('speicher_bereich', 'fdroid'), ('speicher_bereich', 'mysql an'),
                 ('speicher_bereich', 'fdroid an --trotzdem'), ('speicher_bereich', '../x an'), ('speicher_test', 'x'), ('speicher_bereich', 'fdroid vielleicht')]:
    print('SA|%s|%s|%s' % (act, arg, sa(act, arg)))
print('SU', a.su_only('speicher_bereich', 'fdroid an'), a.su_only('speicher_test', ''), 'speicher_test' in a.PLAIN)
print('RE', all(__import__('re').fullmatch(r'[a-z_]{2,20}(:[a-z0-9-]{2,40})?', x) for x in ('speicher_bereich', 'speicher_test')))
a.SPEICHER_JSON = T + '/sp.json'; print('INFO ' + json.dumps(a.speicher_info(), sort_keys=True))
a.SPEICHER_JSON = T + '/fehlt'; print('NONE', a.speicher_info())
PYT
python3 "$T/agent_sp.py" "$T" > "$T/agent_sp.log" 2>&1
sa() { grep -F "SA|$1|$2|" "$T/agent_sp.log" | cut -d'|' -f4; }
is "$(sa speicher_bereich 'fdroid an')" "/x speicher bereich an fdroid --ja --hintergrund t=300" "Agent: speicher_bereich → im Hintergrund $(head -c 300 "$T/agent_sp.log")"
is "$(sa speicher_bereich 'alle aus')" "/x speicher bereich aus alle --ja --hintergrund t=300" "Agent: alle aus"
is "$(sa speicher_test '')" "/x speicher test t=300" "Agent: speicher_test"
is "$(grep -c '|ERR$' "$T/agent_sp.log")" "6" "Agent: ungültige Bereiche/Argumente abgelehnt"
grep -q '^SU True False False$' "$T/agent_sp.log"; t $(( $? == 0 )) "Agent: Bereiche umziehen nur Superuser, Test braucht Server-Code"
grep -q '^RE True$' "$T/agent_sp.log"; t $(( $? == 0 )) "Agent: Auftragsnamen passen zur Prüfung"
I=$(sed -n 's/^INFO //p' "$T/agent_sp.log")
python3 -c 'import json,sys; j=json.loads(sys.argv[1]); assert j["on"] and j["used"]==10 and [b["name"] for b in j["bereiche"]]==["fdroid"] and j["job"]["state"]=="ok" and "key" not in j' "$I" 2>/dev/null; t $(( $? == 0 )) "Agent: speicher_info nur bekannte Felder, Namen geprüft"
grep -q '^NONE None$' "$T/agent_sp.log"; t $(( $? == 0 )) "Agent: ohne Datei kein Eintrag"
grep -q "if sp: out\['speicher'\] = sp" "$SCRIPT"; t $(( $? == 0 )) "Agent: status.json bekommt „speicher“"

# ---- entfernen
run entfernen; t $(( $? != 0 )) "entfernen ohne Terminal und ohne --ja: abgelehnt"
run entfernen --ja; t $(( $? == 0 )) "entfernen --ja"
[ ! -e "$SP_KEY" ] && [ ! -e "$SP_RCONF" ] && [ ! -e "$SP_CONF" ] && ls "$SP_CONF".entfernt-* >/dev/null 2>&1 && [ -f "$T/box/ghostnode-speicher/.ghostnode-speicher-id" ]; t $(( $? == 0 )) "… Schlüssel/Zugang weg, Einstellungen umbenannt, Daten auf der Box bleiben"
! grep -q "PRIVATSCHLUESSEL" "$OUT"; t $(( $? == 0 )) "nie der private Schlüssel in der Ausgabe"

echo "speicher_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
