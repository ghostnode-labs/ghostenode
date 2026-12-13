#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für den Zusatzspeicher in server/ghostnode-root.sh (Block „gn-speicher“, Befehl „ghostnode speicher“) – nur mit Mocks:
# rclone, systemctl, mountpoint, findmnt, chattr, umount, ssh-keyscan, df sind Platzhalter; die „Storage Box“ ist ein Wegwerf-Ordner.
# Kein Netz, keine echten Konten, kein echtes Einhängen. Aufruf: bash tools/tests/speicher_root_test.sh < /dev/null
#   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'chattr -R -i "$T" 2>/dev/null; rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qF -- "$2" "$1" && t 1 "$3" || t 0 "$3 (fehlt: „$2“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Mocks (PATH zuerst)
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/bin" "$T/box" "$T/run" "$T/var"
export MOCK_LOG=$T/mock.log MOCK_MOUNTS=$T/mounts MOCK_ACTIVE=$T/active MOCK_BOX=$T/box MOCK_T=$T; : > "$MOCK_LOG"; : > "$MOCK_MOUNTS"; : > "$MOCK_ACTIVE"
export SP_UNIT_DIR=$T/units SP_MNT=$T/mnt SP_BMNT=$T/bmnt SP_RUN_UNIT_DIR=$T/run-units; mkdir -p "$SP_UNIT_DIR"
cat > "$T/bin/mockmap" <<'MOCK'
#!/bin/bash
# eingehängter lokaler Pfad → Ordner auf der „Box“ (wie FUSE + Bind): Dienst-Datei mit ExecStart …  PFAD  oder ExecStartPost … PFAD
case "$1" in /proc/self/cwd/*) set -- "$(pwd -P)/${1#/proc/self/cwd/}" ;; /*) ;; *) set -- "$PWD/${1#./}" ;; esac   # über den Arbeitsordner (festgehaltener Elternordner) → wie der Kernel
grep -qxF "$1" "$MOCK_MOUNTS" || { echo "$1"; exit 0; }
f=$(grep -lE "^ExecStart=.* $1 |^ExecStartPost=.* $1\$" "$SP_UNIT_DIR"/*.service 2>/dev/null | head -n 1)
[ -n "$f" ] || { echo "$1"; exit 0; }
s=$(grep -h '^ExecStart=' "$f" | awk '{print $3}'); echo "$MOCK_BOX/${s#gn-speicher:}"
MOCK
cat > "$T/bin/rclone" <<'MOCK'
#!/bin/bash
args=(); dry=0; oneway=0; maxdel=; while [ $# -gt 0 ]; do case "$1" in --config) shift 2 ;; --dry-run) dry=1; args+=("$1"); shift ;; --one-way) oneway=1; args+=("$1"); shift ;; --max-delete) maxdel=$2; args+=("$1" "$2"); shift 2 ;; *) args+=("$1"); shift ;; esac; done
echo "rclone ${args[*]}" >> "$MOCK_LOG"
p() { case "$1" in gn-speicher:*) echo "$MOCK_BOX/${1#gn-speicher:}" ;; *) mockmap "$1" ;; esac; }
cmpdirs() {   # Unterschiede wie „sync --dry-run“ melden
  diff -rq "$1" "$2" 2>/dev/null | sed -E 's/^Files (.*) and .* differ$/\1/; s/^Only in (.*): (.*)$/\1\/\2/' | while read -r x; do echo "NOTICE: ${x##*/}: Skipped copy as --dry-run is set"; done
}
case "${args[0]}" in
  version) echo "rclone v1.76.0" ;;
  mkdir) mkdir -p "$(p "${args[1]}")" ;;
  copyto) d=$(p "${args[2]}"); mkdir -p "$(dirname "$d")"; cp "$(p "${args[1]}")" "$d" ;;
  cat) cat "$(p "${args[1]}")" ;;
  deletefile) rm -f "$(p "${args[1]}")" ;;
  about) [ -n "${MOCK_ABOUT:-}" ] && echo "$MOCK_ABOUT" || exit 1 ;;
  lsf) d=$(p "${args[-1]}"); [ -d "$d" ] || exit 0
       age=; for i in "${!args[@]}"; do [ "${args[$i]}" = --max-age ] && age=${args[$((i + 1))]%s}; done
       if [ -n "$age" ]; then find "$d" -type f -newermt "@$(( $(date +%s) - age ))" -printf '%P\n'; else ls -A "$d"; fi ;;
  mount) d=${args[2]}; [ "${MOCK_PROBE_FAIL:-}" = 1 ] && { echo "2026/12/08 10:00:00 mount helper error: fusermount3: mount failed: Permission denied" >&2; exit 1; }
         echo "$d" >> "$MOCK_MOUNTS" ;;
  sync) s=$(p "${args[1]}"); d=$(p "${args[2]}")
        if [ "$dry" = 1 ]; then [ "${MOCK_DRY_DIFF:-}" = 1 ] && echo "NOTICE: x.png: Skipped update modification time as --dry-run is set" >&2; cmpdirs "$s" "$d" >&2; exit 0; fi
        n=$(( $(cat "$MOCK_T/syncs" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$MOCK_T/syncs"
        if [ "${MOCK_FAIL_COPY:-}" = 1 ] || [ "${MOCK_FAIL_SYNC_AT:-0}" = "$n" ]; then mkdir -p "$d"; f=$(find "$s" -type f | head -n 1); [ -n "$f" ] && cp "$f" "$d/"; echo "ERROR : sftp: connection lost key_pass=GEHEIM12345678" >&2; exit 1; fi
        echo "2026/12/08 10:00:00 NOTICE:    1.500 KiB / 3.000 KiB, 50%, 2.000 MiB/s, ETA 1m2s" >&2
        if [ -n "$maxdel" ] && [ -d "$d" ]; then
          del=$( (cd "$d" && find . -type f) | while read -r f; do [ -e "$s/$f" ] || echo x; done | wc -l)
          [ "$del" -gt "$maxdel" ] && { echo "ERROR : Attempt to delete $del files with --max-delete $maxdel" >&2; exit 1; }
        fi
        mkdir -p "$d"; find "$d" -mindepth 1 -delete; cp -a "$s/." "$d/"
        echo "2026/12/08 10:00:10 NOTICE:    3.000 KiB / 3.000 KiB, 100%, 2.000 MiB/s, ETA 0s" >&2
        [ -x "$MOCK_T/hook" ] && { "$MOCK_T/hook"; rm -f "$MOCK_T/hook"; }
        [ -x "$MOCK_T/hook$n" ] && { "$MOCK_T/hook$n"; rm -f "$MOCK_T/hook$n"; }   # nach dem n-ten Abgleich (Zähler $MOCK_T/syncs)
        exit 0 ;;
  check) s=$(p "${args[1]}"); d=$(p "${args[2]}")
        [ "${MOCK_FAIL_CHECK:-}" = 1 ] && { echo "ERROR : 1 differences found" >&2; exit 1; }
        [ "${MOCK_NOHASH:-}" = 1 ] && echo "NOTICE: Local file system at $s: No common hash found - not using a hash for checks" >&2
        (cd "$s" && find . -type f) | while read -r f; do [ -f "$d/$f" ] && [ "$(stat -c %s "$s/$f")" = "$(stat -c %s "$d/$f")" ] || exit 1; done || exit 1
        [ "$oneway" = 1 ] || (cd "$d" && find . -type f) | while read -r f; do [ -f "$s/$f" ] || exit 1; done ;;
  purge) rm -rf "$(p "${args[1]}")" ;;
  size) d=$(p "${args[1]}"); [ -d "$d" ] || exit 1
        c=$(find "$d" \( -type f -o -type l \) | wc -l); b=$(find "$d" -type f -printf '%s\n' | awk '{s+=$1} END{print s+0}')
        [ "${MOCK_SIZE_OFF:-}" = 1 ] && [ "$d" = "${MOCK_SIZE_PATH:-}" ] && c=$((c + ${MOCK_SIZE_ADD:-1}))
        [ -n "${MOCK_SIZE_REMOTE_ADD:-}" ] && [[ "${args[1]}" == gn-speicher:* ]] && c=$((c + MOCK_SIZE_REMOTE_ADD))
        echo "{\"count\":$c,\"bytes\":$b}" ;;
  moveto) s=$(p "${args[1]}"); d=$(p "${args[2]}"); mkdir -p "$(dirname "$d")"; mv "$s" "$d" ;;
  *) echo "unbekannt ${args[0]}" >&2; exit 2 ;;
esac
MOCK
cat > "$T/bin/systemctl" <<'MOCK'
#!/bin/bash
echo "systemctl $*" >> "$MOCK_LOG"
mnts() { grep -h '^ExecStart=' "$1" 2>/dev/null | awk '{print $4}'; grep -h '^ExecStartPost=' "$1" 2>/dev/null | awk '{print $NF}'; }
[ "${1:-}" = is-active ] && { [ "${2:-}" = --quiet ] && n=$3 || n=$2; grep -qxF "$n" "$MOCK_ACTIVE"; exit; }
if [ "${1:-}" = is-enabled ]; then n=${*: -1}; grep -qxF "${n%.service}" "$MOCK_T/enabled" 2>/dev/null; exit; fi
if [ "${1:-}" = show ]; then n=${*: -1}; n=${n%.service}; cat "$MOCK_T/ts.$n" 2>/dev/null || echo 0; exit 0; fi
tick() { local c; c=$(( $(cat "$MOCK_T/tick" 2>/dev/null || echo 100) + 1 )); echo "$c" > "$MOCK_T/tick"; echo "$c"; }
act=$1; shift; [ "${1:-}" = --now ] && shift
for u in "$@"; do
  n=${u%.service}; f="$SP_UNIT_DIR/$n.service"
  case "$act" in
    enable|start|restart)
      [ -f "$SP_RUN_UNIT_DIR/$n.service.d/zz-ghostnode-speicher-umzug.conf" ] && { echo "systemctl: $n gesperrt (Bedingung)" >> "$MOCK_LOG"; continue; }
      [ "${MOCK_KILL_ON:-}" = "$n" ] && [ -f "$MOCK_T/mainpid" ] && kill -TERM "$(cat "$MOCK_T/mainpid")"
      [ "${MOCK_HOOK_ON:-}" = "$n" ] && [ -x "$MOCK_T/unithook" ] && "$MOCK_T/unithook"
      if [ -f "$f" ]; then
        [ "${MOCK_MOUNT_FAIL:-}" = "$n" ] && exit 1
        for m in $(mnts "$f"); do grep -qxF "$m" "$MOCK_MOUNTS" || echo "$m" >> "$MOCK_MOUNTS"; tick > "$MOCK_T/mid.$(echo "$m" | md5sum | cut -c1-12)"; done
        if [ "$n" = ghostnode-speicher ]; then src=$(grep -h '^ExecStart=' "$f" | awk '{print $3}'); cp "$MOCK_BOX/${src#gn-speicher:}/.ghostnode-speicher-id" "$(mnts "$f" | head -n 1)/" 2>/dev/null; fi
      fi
      grep -qxF "$n" "$MOCK_ACTIVE" || echo "$n" >> "$MOCK_ACTIVE"; tick > "$MOCK_T/ts.$n" ;;
    stop|disable)
      [ -f "$f" ] && for m in $(mnts "$f"); do grep -vxF "$m" "$MOCK_MOUNTS" > "$MOCK_MOUNTS.n"; mv "$MOCK_MOUNTS.n" "$MOCK_MOUNTS"; done
      grep -vxF "$n" "$MOCK_ACTIVE" > "$MOCK_ACTIVE.n"; mv "$MOCK_ACTIVE.n" "$MOCK_ACTIVE" ;;
  esac
done
exit 0
MOCK
cat > "$T/bin/mount" <<'MOCK'
#!/bin/bash
echo "mount $*" >> "$MOCK_LOG"
[ "${1:-}" = --no-canonicalize ] && shift
[ "${1:-}" = --bind ] || exit 2
case "$3" in /proc/self/cwd/*) set -- "$1" "$2" "$(pwd -P)/${3#/proc/self/cwd/}" ;; esac   # Probe im festgehaltenen Elternordner → wie der Kernel
[ "${MOCK_BIND_FAIL:-}" = 1 ] && { echo "mount: $3: permission denied." >&2; exit 32; }
grep -qxF "$2" "$MOCK_MOUNTS" || { echo "mount: $2: not mounted" >&2; exit 32; }
echo "$3" >> "$MOCK_MOUNTS"
MOCK
printf '#!/bin/bash\n[ "$1" = -q ] && shift; [ "$1" = -- ] && shift; case "$1" in /proc/self/cwd/*) set -- "$(pwd -P)/${1#/proc/self/cwd/}" ;; esac; grep -qxF "$1" "$MOCK_MOUNTS"\n' > "$T/bin/mountpoint"
cat > "$T/bin/findmnt" <<'MOCK'
#!/bin/bash
a=("$@"); case "${a[-1]}" in /proc/self/cwd/*) a[-1]="$(pwd -P)/${a[-1]#/proc/self/cwd/}"; set -- "${a[@]}" ;; esac   # festgehaltener Elternordner
case " $* " in
  *" -o ID "*) m=${*: -1}; grep -qxF "$m" "$MOCK_MOUNTS" && cat "$MOCK_T/mid.$(echo "$m" | md5sum | cut -c1-12)" 2>/dev/null ;;
  *" -o TARGET"*) cat "$MOCK_MOUNTS"; [ -n "${MOCK_SUBMOUNT:-}" ] && echo "$MOCK_SUBMOUNT" ;;
  *) grep -qxF "${@: -1}" "$MOCK_MOUNTS" && echo fuse.rclone ;;
esac
exit 0
MOCK
printf '#!/bin/bash\nexit 0\n' > "$T/bin/fusermount3"
printf '#!/bin/bash\na=("$@"); [ "${a[-1]}" = . ] && a[-1]=$(pwd -P); echo "chattr ${a[*]}" >> "$MOCK_LOG"; [ -z "${MOCK_CHATTR_FAIL:-}" ]\n' > "$T/bin/chattr"   # „.“ (sp_on) → wirklicher Ordner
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

eval "$(root_func save_kv)"
eval "$(root_block speicher)"
declare -F sp_setup sp_test sp_on sp_off sp_b_on sp_b_off sp_bereich sp_watch sp_check sp_status cmd_speicher sp_conflict >/dev/null; t $(( $? == 0 )) "gn-speicher-Block gefunden"
OUT=$T/out.log; : > "$OUT"
# rclone mit lokalen Ordnern läuft in Wirklichkeit in einem eigenen Mount-Namensraum (sp_pinexec, Binds mit nosymfollow) – hier unten echt geprüft;
# für die Abläufe mit dem rclone-Platzhalter reicht der Aufruf selbst. Aushängen ohne Verfolgen (sp_umnt_nf, python3) → umount-Platzhalter
eval "$(declare -f sp_pinexec | sed '1s/^sp_pinexec/sp_pinexec_echt/')"; sp_pinexec() { shift; "$@"; }
eval "$(declare -f sp_umnt_nf | sed '1s/^sp_umnt_nf/sp_umnt_nf_echt/')"; sp_umnt_nf() { umount -l "$1/$2"; }
sp_toplist() { local d; d=$(mockmap "$1"); ( cd -- "$d" 2>/dev/null && find . -mindepth 1 -maxdepth 2 -printf '%P\n' | LC_ALL=C sort ) || true; }   # FUSE nachgebildet: über einen „eingehängten“ Pfad sieht man die Box
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
SP_DIR=$CONF_DIR/speicher; SP_CONF=$SP_DIR/speicher.conf; SP_RCONF=$SP_DIR/rclone.conf; SP_KEY=$SP_DIR/id_ed25519; SP_KH=$SP_DIR/known_hosts; SP_B_D=$SP_DIR/bereiche
SP_CACHE_D=$T/cache; SP_STATUS=$T/var/speicher.json; SP_JOB=$T/var/speicher.job; SP_LOCK=$T/run/speicher.lock; SP_BIN=$T/bin/rclone; SP_HOOK=$CONF_DIR/backup.d/speicher.sh
SP_CLOUD_D=$CONF_DIR/cloud.d; SP_CLOUD_RCONF=$CONF_DIR/rclone.conf
SP_P_FDROID=$T/web/fdroid; SP_P_MASTODON=$T/mstdn/system; SP_P_PELICAN=$T/pelican/backups
SP_STATS=1s; SP_PRE_REPEAT=300; SP_JOURNAL=$T/var/speicher.journal; SP_SD_DIR=$T/kein-systemd; SP_LOCAL_RESERVE=0
YES=0
run() { ARGS=("$@"); ( cmd_speicher ) >> "$OUT" 2>&1 < /dev/null; }
dbg() { tail -n "${1:-5}" "$OUT"; }

# ---- Hilfe, Tab-Vervollständigung, Befehl, Parser, Wächter, Prüfung
grep -q '  speicher \[status|einrichten' "$RSRC"; t $(( $? == 0 )) "Hilfe: „ghostnode speicher“"
root_grep -q 'compgen -W "status einrichten test an aus bereich import wiederherstellen entfernen hilfe"'; t $(( $? == 0 )) "Tab-Vervollständigung: Unterbefehle"
grep -q "compgen -W \"alle $(sp_names | tr '\n' ' ' | sed 's/ $//')\"" "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung: alle Bereiche der Tabelle + alle"
root_grep -q 'secrets bungie speicher socialapi'; t $(( $? == 0 )) "Tab-Vervollständigung: Befehl speicher"
grep -q 'speicher|zusatzspeicher) \[ -f "$CONF" \] || die .*cmd_speicher ;;' "$RSRC"; t $(( $? == 0 )) "Befehl: ghostnode speicher"
grep -q 'case "$CMD" in speicher|zusatzspeicher) continue ;; esac' "$RSRC"; t $(( $? == 0 )) "Options-Parser lässt Unterbefehle durch"
grep -q '/usr/local/bin/ghostnode speicher waechter || rc=1' "$RSRC"; t $(( $? == 0 )) "Wächter ruft „speicher waechter“ auf"
root_grep -q '^    sp_check   #'; t $(( $? == 0 )) "ghostnode check prüft den Zusatzspeicher"
grep -q 'sp_refresh ) || warn' "$RSRC"; t $(( $? == 0 )) "ghostnode update frischt die Dienst-Dateien auf"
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
grep -q "^ExecStart=$SP_BIN mount gn-speicher:ghostnode-speicher/bereiche/fdroid $SP_BMNT/fdroid .*--allow-other --default-permissions --uid 0 --gid 33 --umask 0027$" <<<"$B"; t $(( $? == 0 )) "Bereich-Dienst: FUSE unter $SP_BMNT (AppArmor: fusermount3 nur unter /mnt …), Besitzer/Rechte, --default-permissions"
! grep -qE "^ExecStart=.* /var/www/ghostnode/fdroid( |$)" <<<"$B"; t $(( $? == 0 )) "Bereich-Dienst: FUSE nie direkt auf dem Original-Pfad"
grep -q "^ExecStartPost=/bin/mount --bind $SP_BMNT/fdroid /var/www/ghostnode/fdroid$" <<<"$B"; t $(( $? == 0 )) "Bereich-Dienst: Bind auf den Original-Pfad erst nach READY (ExecStartPost)"
grep -q "^ExecStop=-/bin/umount -l /var/www/ghostnode/fdroid$" <<<"$B" && [ "$(grep -n '^ExecStopPost=' <<<"$B" | cut -d: -f2- | tr '\n' '|')" = "ExecStopPost=-/bin/umount -l /var/www/ghostnode/fdroid|ExecStopPost=-/bin/umount -l $SP_BMNT/fdroid|" ]; t $(( $? == 0 )) "Bereich-Dienst: erst Bind lösen, dann FUSE (auch nach Absturz)"
grep -q "^ExecStartPre=/usr/bin/install -d -m 0700 $SP_BMNT $SP_BMNT/fdroid$" <<<"$B"; t $(( $? == 0 )) "Bereich-Dienst: FUSE-Ordner nur root (0700)"
( sp_path_ok "$SP_BMNT/x" ) 2>/dev/null; t $(( $? != 0 )) "Pfad abgelehnt: FUSE-Ordner der Bereiche"
grep -q "^Before=ghostnode-mastodon.service$" <<<"$(SP_B_PATH=/x/y/system; sp_b_unit_text mastodon-medien)" && ! grep -q '^Before=' <<<"$B"; t $(( $? == 0 )) "M2: Bereich-Dienst vor seinen Diensten (Before=), F-Droid ohne"
grep -q '^Type=notify$' <<<"$B" && grep -q "^After=network-online.target ghostnode-speicher.service$" <<<"$B" && grep -q '^ExecStopPost=-/bin/umount -l /var/www/ghostnode/fdroid$' <<<"$B"; t $(( $? == 0 )) "Bereich-Dienst: notify, Reihenfolge, Aufräumen"
SP_CACHE_MODE=full; SP_CACHE_MAX=25G; grep -q -- '--vfs-cache-mode full .*--vfs-cache-max-size 25G' <<<"$(sp_b_unit_text fdroid)"; t $(( $? == 0 )) "Cache full: mit Obergrenze"
sp_load
is "$(MSTDN_PROJECT=gnm MSTDN_COMPOSE_DIR=/opt/m; sp_dropin_text mastodon-medien | tr '\n' ' ')" "# erzeugt von ghostnode-root.sh (Block gn-speicher) [Unit] Requires=ghostnode-speicher-mastodon-medien.service After=ghostnode-speicher-mastodon-medien.service [Service] ExecStartPre=-/usr/bin/docker compose -p gnm -f /opt/m/docker-compose.yml down " "M2: Drop-in: Mastodon nur mit dem Bereich (Requires/After), vor jedem Start „down“ (Container nach Stromausfall vor dem Mount)"
is "$(sp_dropin_text pelican-backups | tr '\n' ' ')" "# erzeugt von ghostnode-root.sh (Block gn-speicher) [Unit] Requires=ghostnode-speicher-pelican-backups.service After=ghostnode-speicher-pelican-backups.service " "Drop-in: Wings nur mit dem Bereich, ohne docker down"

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
grep -q "^rclone sync $SP_P_FDROID gn-speicher:ghostnode-speicher/bereiche/fdroid --links --create-empty-src-dirs " "$MOCK_LOG" && grep -q "^rclone check $SP_P_FDROID gn-speicher:ghostnode-speicher/bereiche/fdroid --one-way --links --checkers 4 --min-age " "$MOCK_LOG"; t $(( $? == 0 )) "rclone sync (Vorab) + Prüfsummen der unveränderten Dateien (--min-age)"
grep -q "^rclone check $SP_P_FDROID gn-speicher:ghostnode-speicher/bereiche/fdroid --links --checkers 4 --max-age " "$MOCK_LOG"; t $(( $? == 0 )) "… nach dem Anhalten nur noch geänderte Dateien (--max-age)"
grep -q "^rclone mount gn-speicher:ghostnode-speicher $SP_BMNT/.probe-fdroid --read-only .*--daemon" "$MOCK_LOG" && grep -q "^mount --no-canonicalize --bind $SP_BMNT/.probe-fdroid $T/web/.ghostnode-speicher-probe-fdroid$" "$MOCK_LOG" && grep -q "^chattr +i $T/web/.ghostnode-speicher-probe-fdroid$" "$MOCK_LOG"; t $(( $? == 0 )) "Probe vor dem Kopieren: FUSE (nur lesen) + Bind auf leeren, unveränderlichen Ordner neben dem Ziel"
[ ! -e "$T/web/.ghostnode-speicher-probe-fdroid" ] && [ ! -e "$SP_BMNT/.probe-fdroid" ] && ! grep -q "probe" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… Probe aufgeräumt"
[ "$(grep -n "^rclone mount" "$MOCK_LOG" | head -n 1 | cut -d: -f1)" -lt "$(grep -n "^rclone sync" "$MOCK_LOG" | head -n 1 | cut -d: -f1)" ]; t $(( $? == 0 )) "… Probe vor der ersten Kopie"
grep -qxF "$SP_BMNT/fdroid" "$MOCK_MOUNTS"; t $(( $? == 0 )) "FUSE unter $SP_BMNT/fdroid + Bind am Original-Pfad"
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
# Wächter hängt nicht dazwischen, solange ein Auftrag die Sperre hält
sed -i "\|^$SP_MNT\$|d" "$MOCK_MOUNTS"; : > "$MOCK_LOG"
exec 7>"$SP_LOCK"; flock -n 7
: > "$OUT"; ( sp_watch ) >> "$OUT" 2>&1; rc=$?
t $(( rc == 0 )) "Wächter während eines Auftrags: kein Fehler"
grep -q 'Wächter wartet' "$OUT" && ! grep -q '^systemctl restart' "$MOCK_LOG"; t $(( $? == 0 )) "… hängt nichts neu ein"
exec 7>&-
( sp_watch ) >> "$OUT" 2>&1; grep -qxF "$SP_MNT" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… danach wieder normal"
sp_job läuft "Vorab-Kopie fdroid" vorab; sed -i "s/^time=.*/time=$(( $(date +%s) - 400 ))/" "$SP_JOB"
exec 7>"$SP_LOCK"; flock -n 7; ( sp_watch ) >/dev/null 2>&1; exec 7>&-
grep -qx 'state=läuft' "$SP_JOB"; t $(( $? == 0 )) "Wächter: laufender Auftrag (Sperre gehalten) bleibt „läuft“, auch ohne neuen Stand"
( sp_watch ) >/dev/null 2>&1; grep -qx 'state=Fehler' "$SP_JOB" && grep -q 'abgebrochen (Vorab-Kopie fdroid)' "$SP_JOB"; t $(( $? == 0 )) "Wächter: „läuft“ ohne Sperre → Fehler „abgebrochen“ (Zentrale nicht dauerhaft gesperrt)"

# ---- Rücknahme bei Fehlern (Kopieren, Prüfen, Einhängen) – Dienste laufen danach wieder
mkdir -p "$SP_P_MASTODON/cache"; printf y > "$SP_P_MASTODON/cache/b.png"; echo ghostnode-mastodon >> "$MOCK_ACTIVE"
: > "$MOCK_LOG"; : > "$OUT"
MOCK_FAIL_COPY=1 run bereich an mastodon-medien --ja; t $(( $? != 0 )) "Kopieren schlägt fehl → Fehler"
[ -f "$SP_P_MASTODON/a.png" ] && [ -f "$SP_P_MASTODON/cache/b.png" ] && ! grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… lokal unverändert"
[ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ]; t $(( $? == 0 )) "… Teilkopie auf der Box wieder weg, kein Zustand"
! grep -q "^systemctl stop ghostnode-mastodon" "$MOCK_LOG" && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"; t $(( $? == 0 )) "… Vorab-Kopie scheitert: Mastodon wurde nie angehalten"
is "$(grep -c "^rclone sync $SP_P_MASTODON " "$MOCK_LOG")" "2" "… Vorab-Kopie nach einem Fehler einmal wiederholt"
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
grep -q "messe Größe von $SP_P_MASTODON" "$OUT"; t $(( $? == 0 )) "Größenmessung wird angezeigt („messe Größe …“)"
# letzter Abgleich (Dienste angehalten) scheitert → zurück, Dienst läuft wieder
: > "$MOCK_LOG"; rm -f "$T/syncs"
MOCK_FAIL_SYNC_AT=2 run bereich an mastodon-medien --ja; t $(( $? != 0 )) "letzter Abgleich scheitert → Fehler"
[ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && ! grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… lokal unverändert, Box sauber, nichts eingehängt"
grep -q "^systemctl stop ghostnode-mastodon" "$MOCK_LOG" && grep -q "^systemctl start ghostnode-mastodon" "$MOCK_LOG" && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"; t $(( $? == 0 )) "… Dienst angehalten und wieder gestartet"
# Prüfung nach dem Abgleich weicht ab (Anzahl) → zurück
MOCK_SIZE_OFF=1 MOCK_SIZE_PATH=$T/box/ghostnode-speicher/bereiche/mastodon-medien run bereich an mastodon-medien --ja; t $(( $? != 0 )) "Anzahl auf der Box weicht ab → Fehler"
grep -q "weicht ab" "$OUT" && [ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"; t $(( $? == 0 )) "… zurückgerollt, Mastodon läuft"
# ohne gemeinsame Prüfsumme: Größe + Änderungszeit je Datei (sync --dry-run); Abweichung → zurück
: > "$MOCK_LOG"
MOCK_NOHASH=1 MOCK_DRY_DIFF=1 run bereich an mastodon-medien --ja; t $(( $? != 0 )) "ohne Prüfsumme, Änderungszeit weicht ab → Fehler"
grep -q "^rclone sync $SP_P_MASTODON gn-speicher:ghostnode-speicher/bereiche/mastodon-medien --dry-run" "$MOCK_LOG" && grep -q "Größe/Änderungszeit" "$OUT" && [ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ]; t $(( $? == 0 )) "… per sync --dry-run erkannt, zurückgerollt"
# Probe scheitert (AppArmor/fusermount3 wie auf dem echten Server, oder Bind) → nichts kopiert, Dienst nie angehalten
for v in MOCK_PROBE_FAIL MOCK_BIND_FAIL; do
    : > "$MOCK_LOG"; : > "$OUT"
    export "$v=1"; run bereich an mastodon-medien --ja; rc=$?; unset "$v"
    t $(( rc != 0 )) "Probe scheitert ($v) → Fehler"
    ! grep -q "^rclone sync" "$MOCK_LOG" && ! grep -q "^systemctl stop ghostnode-mastodon" "$MOCK_LOG" && [ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ]; t $(( $? == 0 )) "… nichts kopiert, Dienst lief weiter ($v)"
    [ ! -e "$T/mstdn/.ghostnode-speicher-probe-mastodon-medien" ] && [ ! -e "$SP_BMNT/.probe-mastodon-medien" ] && ! grep -q probe "$MOCK_MOUNTS"; t $(( $? == 0 )) "… Probe aufgeräumt ($v)"
    grep -q 'apparmor' "$OUT" && grep -q '^state=Fehler' "$SP_JOB"; t $(( $? == 0 )) "… Hinweis auf dmesg/AppArmor, Auftrag Fehler ($v)"
done

# ---- aus (ganze Box) mit ausgelagerten Bereichen: nur mit --trotzdem
run aus; t $(( $? != 0 )) "speicher aus mit ausgelagerten Bereichen: abgelehnt"
grep -qxF "$SP_MNT" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… bleibt eingehängt"

# ---- alle: Tabelle, Bestätigung, der Reihe nach, Halt beim ersten Fehler
mkdir -p "$SP_P_PELICAN"; head -c 5000 /dev/urandom > "$SP_P_PELICAN/s1.tar.gz"; chmod 700 "$SP_P_PELICAN"
: > "$OUT"; run bereich an alle; t $(( $? != 0 )) "an alle ohne --ja und ohne Terminal: abgelehnt"
grep -q 'mastodon-medien' "$OUT" && grep -q 'pelican-backups' "$OUT" && grep -q 'Frei (Box)' "$OUT" && grep -q 'Dauer' "$OUT" && ! grep -q '^  fdroid ' "$OUT"; t $(( $? == 0 )) "Tabelle: nur lokale Bereiche, Größe, frei, Dauer $(dbg 8)"
printf '#!/bin/bash\nprintf neu > "%s/neu.png"; rm -f "%s/cache/b.png"\n' "$SP_P_MASTODON" "$SP_P_MASTODON" > "$T/hook"; chmod +x "$T/hook"   # Mastodon schreibt/löscht während der Vorab-Kopie
printf y > "$SP_P_MASTODON/cache/b.png"; : > "$MOCK_LOG"
: > "$OUT"; MOCK_MOUNT_FAIL=ghostnode-speicher-pelican-backups run bereich an alle --ja; t $(( $? != 0 )) "an alle: Fehler beim zweiten Bereich"
l() { grep -n "$1" "$MOCK_LOG" | sed -n "${2:-1}p" | cut -d: -f1; }
L1=$(l "^rclone sync $SP_P_MASTODON " 1); LS=$(l "^systemctl stop ghostnode-mastodon"); L2=$(l "^rclone sync $SP_P_MASTODON " 2); LZ=$(l "^rclone size $SP_P_MASTODON --json --links"); LE=$(l "^systemctl enable --now ghostnode-speicher-mastodon-medien"); LG=$(l "^systemctl start ghostnode-mastodon")
[ -n "$L1" ] && [ -n "$LS" ] && [ -n "$L2" ] && [ -n "$LZ" ] && [ -n "$LE" ] && [ -n "$LG" ] && [ "$L1" -lt "$LS" ] && [ "$LS" -lt "$L2" ] && [ "$L2" -lt "$LZ" ] && [ "$LZ" -lt "$LE" ] && [ "$LE" -lt "$LG" ]
t $(( $? == 0 )) "Reihenfolge: Vorab-Kopie (Dienst läuft) → anhalten → letzter Abgleich → Prüfung → einhängen → starten ($L1/$LS/$L2/$LZ/$LE/$LG)"
is "$(grep -c "^systemctl stop ghostnode-mastodon" "$MOCK_LOG")/$(grep -c "^rclone sync $SP_P_MASTODON " "$MOCK_LOG")" "1/2" "… Dienst genau einmal angehalten, kein zweiter Vorab-Durchlauf bei kurzem ersten"
[ -f "$T/box/ghostnode-speicher/bereiche/mastodon-medien/neu.png" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien/cache/b.png" ]; t $(( $? == 0 )) "letzter Abgleich übernimmt neue Dateien und spiegelt Löschungen"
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
printf y > "$T/box/ghostnode-speicher/bereiche/mastodon-medien/cache/b.png"
run bereich aus mastodon-medien --ja; t $(( $? == 0 )) "bereich aus mastodon-medien $(tail -n 2 "$OUT")"
L1=$(l "^rclone sync $SP_P_MASTODON $SP_P_MASTODON.zurueck-" 1); LS=$(l "^systemctl stop ghostnode-mastodon"); L2=$(l "^rclone sync $SP_P_MASTODON $SP_P_MASTODON.zurueck-" 2); LD=$(l "^systemctl disable --now ghostnode-speicher-mastodon-medien"); LG=$(l "^systemctl start ghostnode-mastodon")
[ -n "$L1" ] && [ -n "$LS" ] && [ -n "$L2" ] && [ -n "$LD" ] && [ -n "$LG" ] && [ "$L1" -lt "$LS" ] && [ "$LS" -lt "$L2" ] && [ "$L2" -lt "$LD" ] && [ "$LD" -lt "$LG" ]
t $(( $? == 0 )) "aus: Vorab-Kopie (Dienst läuft) → anhalten → letzter Abgleich → umschalten → starten"
grep -q "^rclone sync $SP_P_MASTODON $SP_P_MASTODON.zurueck-.* --dry-run" "$MOCK_LOG"; t $(( $? == 0 )) "aus: Größe + Änderungszeit je Datei geprüft"
[ ! -e "$SP_BMNT/mastodon-medien" ]; t $(( $? == 0 )) "aus: FUSE-Ordner des Bereichs entfernt"
[ -f "$SP_P_MASTODON/a.png" ] && [ -f "$SP_P_MASTODON/cache/b.png" ] && ! grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS"; t $(( $? == 0 )) "… Dateien wieder lokal, nicht mehr eingehängt"
is "$(stat -c %u:%g "$SP_P_MASTODON/a.png")" "991:991" "… Besitzer wiederhergestellt"
grep -q "^rclone sync $SP_P_MASTODON $SP_P_MASTODON.zurueck-" "$MOCK_LOG"; t $(( $? == 0 )) "… über den eingehängten Bereich gelesen (VFS-Cache mit noch nicht hochgeladenen Änderungen)"
grep -q "^chattr -i $SP_P_MASTODON$" "$MOCK_LOG"; t $(( $? == 0 )) "… Schreibschutz des leeren Ordners entfernt"
[ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -f "$SP_UNIT_DIR/ghostnode-speicher-mastodon-medien.service" ] && [ ! -e "$SP_UNIT_DIR/ghostnode-mastodon.service.d/ghostnode-speicher-mastodon-medien.conf" ]; t $(( $? == 0 )) "… Zustand, Dienst, Drop-in weg"
[ ! -e "$T/box/ghostnode-speicher/bereiche/mastodon-medien" ] && ls -d "$T/box/ghostnode-speicher/alt/mastodon-medien-"* >/dev/null 2>&1; t $(( $? == 0 )) "… Kopie auf der Box nach alt/ verschoben (nicht gelöscht)"
MOCK_FAIL_COPY=1 run bereich aus fdroid --ja; t $(( $? != 0 )) "aus: Kopieren schlägt fehl → bleibt ausgelagert"
[ -f "$SP_B_D/fdroid.conf" ] && grep -qxF "$SP_P_FDROID" "$MOCK_MOUNTS" && ! ls -d "$SP_P_FDROID".zurueck-* >/dev/null 2>&1; t $(( $? == 0 )) "… eingehängt, keine halbe lokale Kopie"
run bereich aus alle --ja; t $(( $? == 0 )) "aus alle"
[ -z "$(sp_active_names)" ] && [ -f "$SP_P_FDROID/.snap/1/repo/app3.apk" ] && [ -f "$SP_P_PELICAN/s1.tar.gz" ]; t $(( $? == 0 )) "… alle Bereiche wieder lokal"
# ==== Prüfung (Review): Start-Sperre, Schutz vor fremden Starts, Abbruch, Hintergrund, Wächter, Pfade
BOXM=$T/box/ghostnode-speicher/bereiche/mastodon-medien
ruf() { ( echo "$BASHPID" > "$T/mainpid"; ARGS=("$@"); cmd_speicher ) >> "$OUT" 2>&1 < /dev/null; }
grep -qx ghostnode-mastodon "$MOCK_ACTIVE" || echo ghostnode-mastodon >> "$MOCK_ACTIVE"
printf x > "$SP_P_MASTODON/a.png"
# H1: Start während des Stillstands (z. B. nächtliches „update --auto“ → mstdn_install) wird gesperrt; Umzug klappt
rm -f "$T/syncs"; : > "$MOCK_LOG"; : > "$OUT"
printf '#!/bin/bash\nls "%s"/*/zz-ghostnode-speicher-umzug.conf > "%s/sperre.seen" 2>/dev/null\nsystemctl start ghostnode-mastodon\n' "$SP_RUN_UNIT_DIR" "$T" > "$T/hook2"; chmod +x "$T/hook2"
ruf bereich an mastodon-medien --ja; t $(( $? == 0 )) "Umzug mit fremdem Start-Versuch im Stillstand $(dbg 3)"
grep -q "ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" "$T/sperre.seen" 2>/dev/null && grep -q "systemctl: ghostnode-mastodon gesperrt" "$MOCK_LOG"; t $(( $? == 0 )) "H1: Start-Sperre (Laufzeit-Drop-in) während des Stillstands, fremder Start bleibt wirkungslos"
grep -q '^ConditionPathExists=/ghostnode-speicher-umzug-laeuft-nie-vorhanden$' <<<"$(sp_block_text)"; t $(( $? == 0 )) "… Sperre = Bedingung, die nie erfüllt ist"
[ ! -e "$SP_RUN_UNIT_DIR/ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE" && [ -f "$SP_B_D/mastodon-medien.conf" ]; t $(( $? == 0 )) "… danach Sperre weg, Mastodon läuft, Bereich ausgelagert"
run bereich aus mastodon-medien --ja; t $(( $? == 0 )) "zurück für die nächsten Prüfungen $(dbg 2)"
# H1: läuft trotz Sperre etwas (Dienst ohne systemd o. ä.) → nicht umschalten
rm -f "$T/syncs"; : > "$OUT"
printf '#!/bin/bash\necho ghostnode-mastodon >> "%s"\n' "$MOCK_ACTIVE" > "$T/hook2"; chmod +x "$T/hook2"
ruf bereich an mastodon-medien --ja; t $(( $? != 0 )) "H1: Dienst läuft trotz Sperre → Fehler"
grep -q 'Trotz Sperre läuft: ghostnode-mastodon' "$OUT" && [ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$BOXM" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -e "$SP_RUN_UNIT_DIR/ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" ]
t $(( $? == 0 )) "… nicht umgeschaltet, lokal unverändert, Box sauber, Sperre weg"
# H1: nach dem letzten Abgleich lokal geschrieben → lokale Kopie bleibt (nie löschen, was auf der Box fehlt)
rm -f "$T/syncs"; : > "$OUT"
printf '#!/bin/bash\nsleep 1; for d in "%s".vor-speicher-*; do printf spaet > "$d/spaet.png"; done\n' "$SP_P_MASTODON" > "$T/unithook"; chmod +x "$T/unithook"   # Container mit dem alten Ordner schreibt weiter
MOCK_HOOK_ON=ghostnode-speicher-mastodon-medien ruf bereich an mastodon-medien --ja; rc=$?; rm -f "$T/unithook"
ALT=$(ls -d "$SP_P_MASTODON".vor-speicher-* 2>/dev/null | head -n 1)
t $(( rc != 0 )) "H1: nach dem Abgleich lokal geschrieben → Fehler gemeldet"
[ -n "$ALT" ] && [ -f "$ALT/spaet.png" ] && grep -q 'lokale Kopie bleibt' "$SP_JOB" && grep -q 'nach dem letzten Abgleich wurde lokal geschrieben' "$OUT"; t $(( $? == 0 )) "… lokale Kopie mit der neuen Datei bleibt ($ALT)"
run bereich aus mastodon-medien --ja; rm -rf "$ALT"; rm -f "$SP_P_MASTODON/spaet.png"
# andere Module starten nichts, solange ein Umzug läuft
exec 7>"$SP_LOCK"; flock -n 7
sp_move_running; t $(( $? == 0 )) "sp_move_running: Umzug läuft (Sperre gehalten)"
: > "$OUT"; ( sp_refresh ) >> "$OUT" 2>&1; grep -q 'Auftrag läuft – Dienst-Dateien' "$OUT"; t $(( $? == 0 )) "L3: sp_refresh (ghostnode update) wartet während eines Umzugs"
exec 7>&-
sp_move_running; t $(( $? != 0 )) "… ohne Sperre: kein Umzug"
for f in 'mstdn_install() {' 'pel_install() {'; do
    grep -q 'sp_move_running' <(awk -v f="$f" 'index($0, f) == 1 {on = 1; n = 0} on {print; if (++n > 4) exit}' "$RSRC"); t $(( $? == 0 )) "H1: $f startet nichts während eines Umzugs"
done
root_grep -q 'Zusatzspeicher-Umzug läuft – „ghostnode mastodon $sub“' && root_grep -q 'Zusatzspeicher-Umzug läuft – „ghostnode pelican $sub“' && root_grep -q 'F-Droid: Zusatzspeicher-Umzug läuft – Update übersprungen'
t $(( $? == 0 )) "H1/M3: ghostnode mastodon/pelican (ändernd) und F-Droid-Update während eines Umzugs gesperrt"
# H2: „bereich aus“ – rclone stirbt nach der Vorab-Kopie (Bind weg, leerer Ordner) → nie den leeren Ordner spiegeln
run bereich an mastodon-medien --ja; t $(( $? == 0 )) "wieder ausgelagert für H2 $(dbg 2)"
for fall in getrennt neu leer-maxdel leer-null fehlt; do
    rm -f "$T/syncs"; : > "$OUT"
    case "$fall" in
        getrennt) printf '#!/bin/bash\ngrep -vxF "%s" "%s" | grep -vxF "%s" > "%s.n"; mv "%s.n" "%s"\n' "$SP_P_MASTODON" "$MOCK_MOUNTS" "$SP_BMNT/mastodon-medien" "$MOCK_MOUNTS" "$MOCK_MOUNTS" "$MOCK_MOUNTS" > "$T/hook1" ;;
        neu) printf '#!/bin/bash\necho 99999 > "%s/mid.%s"\n' "$T" "$(echo "$SP_P_MASTODON" | md5sum | cut -c1-12)" > "$T/hook1" ;;
        leer-*) printf '#!/bin/bash\nfind "%s" -type f -delete\n' "$BOXM" > "$T/hook1" ;;
        fehlt) : ;;
    esac
    [ -f "$T/hook1" ] && chmod +x "$T/hook1"
    case "$fall" in
        leer-maxdel) SP_MAXDEL_MIN=1 run bereich aus mastodon-medien --ja ;;
        leer-null) SP_MAXDEL_MIN=100000 run bereich aus mastodon-medien --ja ;;
        fehlt) MOCK_SIZE_REMOTE_ADD=500 run bereich aus mastodon-medien --ja ;;
        *) run bereich aus mastodon-medien --ja ;;
    esac
    rc=$?; rm -f "$T/hook1"
    t $(( rc != 0 )) "H2 ($fall): zurückholen abgebrochen"
    [ -f "$SP_B_D/mastodon-medien.conf" ] && ! ls -d "$SP_P_MASTODON".zurueck-* >/dev/null 2>&1 && grep -qx ghostnode-mastodon "$MOCK_ACTIVE" && [ ! -e "$SP_RUN_UNIT_DIR/ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" ]
    t $(( $? == 0 )) "… bleibt ausgelagert, keine halbe Kopie, Mastodon läuft ($fall) $(dbg 3 | tr '\n' ' ' | cut -c1-200)"
    case "$fall" in
        getrennt|neu) grep -q 'nicht mehr derselbe Mount' "$OUT"; t $(( $? == 0 )) "… Mount-Wechsel erkannt ($fall)"
                      sed -i "\|^$SP_P_MASTODON\$|d; \|^$SP_BMNT/mastodon-medien\$|d" "$MOCK_MOUNTS"; systemctl restart ghostnode-speicher-mastodon-medien ;;
        leer-maxdel) grep -q 'max-delete' "$OUT"; t $(( $? == 0 )) "… letzter Abgleich bricht an --max-delete ab" ;;
        leer-null) grep -q 'zeigt 0 Dateien' "$OUT"; t $(( $? == 0 )) "… 0 Dateien bei ausgelagerten Daten erkannt" ;;
        fehlt) grep -q 'passen nicht zusammen' "$OUT"; t $(( $? == 0 )) "… Box hat deutlich mehr als die lokale Kopie $(dbg 4 | tr '\n' ' ' | cut -c1-300)" ;;
    esac
    [ "${fall#leer}" != "$fall" ] && { printf x > "$BOXM/a.png"; mkdir -p "$BOXM/cache"; printf y > "$BOXM/cache/b.png"; }
done
grep -q -- "--max-delete" "$MOCK_LOG"; t $(( $? == 0 )) "H2: letzter Abgleich mit --max-delete"
is "$(SP_MAXDEL_MIN=1000 SP_MAXDEL_PCT=5; sp_maxdel 100)/$(SP_MAXDEL_MIN=1000; sp_maxdel 1000000)" "1000/50000" "--max-delete: mindestens 1000, sonst 5 %"
# M1: Abbruch per Signal im Stillstand und beim Umschalten → Rücknahme
run bereich aus mastodon-medien --ja
rm -f "$T/syncs"; : > "$OUT"
printf '#!/bin/bash\nkill -TERM "$(cat "%s/mainpid")"\n' "$T" > "$T/hook2"; chmod +x "$T/hook2"
ruf bereich an mastodon-medien --ja --vordergrund; rc=$?
t $(( rc == 130 )) "M1: SIGTERM im letzten Abgleich → Abbruch (130) $(dbg 3 | tr '\n' ' ' | cut -c1-200)"
[ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$BOXM" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE" && [ ! -e "$SP_RUN_UNIT_DIR/ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" ] && grep -q 'Abbruch durch Signal' "$OUT"
t $(( $? == 0 )) "… lokal unverändert, Box sauber, Sperre weg, Mastodon läuft"
rm -f "$T/syncs"; : > "$OUT"
MOCK_KILL_ON=ghostnode-speicher-mastodon-medien ruf bereich an mastodon-medien --ja; rc=$?
t $(( rc == 130 )) "M1: SIGTERM beim Einhängen (nach dem Umbenennen) → Abbruch"
[ -f "$SP_P_MASTODON/a.png" ] && [ "$(stat -c %a "$SP_P_MASTODON")" != 0 ] && ! ls -d "$SP_P_MASTODON".vor-speicher-* >/dev/null 2>&1 && [ ! -e "$BOXM" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -e "$SP_JOURNAL" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"
t $(( $? == 0 )) "… Original-Ordner zurück, Journal weg, Mastodon läuft"
# M1: Journal eines unterbrochenen Umschaltens → status + Wächter zeigen den Weg zurück, Wächter hängt nichts ein
sp_journal_write mastodon-medien an "$SP_P_MASTODON" "$SP_P_MASTODON.vor-speicher-1"
: > "$OUT"; : > "$MOCK_LOG"; ( sp_watch ) >> "$OUT" 2>&1; rc=$?
t $(( rc != 0 )) "Wächter meldet unterbrochenes Umschalten"
grep -q "ghostnode speicher wiederherstellen" "$OUT" && grep -q "$SP_P_MASTODON.vor-speicher-1" "$OUT" && ! grep -q '^systemctl restart ghostnode-speicher-mastodon-medien' "$MOCK_LOG"; t $(( $? == 0 )) "… mit Weg zurück (ghostnode speicher wiederherstellen), Bereich unangetastet"
: > "$OUT"; run status; grep -q '⚠ Unterbrochen:' "$OUT"; t $(( $? == 0 )) "status zeigt das unterbrochene Umschalten"
sp_journal_clear
# Start-Sperre eines abgestürzten Laufs (kein Journal, keine Sperre) → Wächter entfernt sie und startet den Dienst
sp_svcs_block mastodon-medien an; SP_BLOCKED=; grep -vxF ghostnode-mastodon "$MOCK_ACTIVE" > "$MOCK_ACTIVE.n"; mv "$MOCK_ACTIVE.n" "$MOCK_ACTIVE"; : > "$SP_UNIT_DIR/ghostnode-mastodon.service"
: > "$OUT"; ( sp_watch ) >> "$OUT" 2>&1
[ ! -e "$SP_RUN_UNIT_DIR/ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE" && grep -q 'Start-Sperre von ghostnode-mastodon' "$OUT"; t $(( $? == 0 )) "Wächter: verwaiste Start-Sperre weg, Mastodon läuft wieder"
rm -f "$SP_UNIT_DIR/ghostnode-mastodon.service"
# M1: im Terminal laufen Umzüge im Hintergrund (systemd-run), --vordergrund bleibt hier
mkdir -p "$SP_SD_DIR"; printf '#!/bin/bash\necho "systemd-run $*" >> "$MOCK_LOG"\n' > "$T/bin/systemd-run"; chmod +x "$T/bin/systemd-run"; hash -r
: > "$MOCK_LOG"; run bereich an mastodon-medien --ja --trotzdem
grep -q "^systemd-run --unit=ghostnode-speicher-auftrag --collect --quiet -p TimeoutStopSec=900 --setenv=GN_SP_BG=1 -- bash .* speicher bereich an mastodon-medien --trotzdem --ja$" "$MOCK_LOG" && ! grep -q '^rclone sync' "$MOCK_LOG"
t $(( $? == 0 )) "M1: ohne --vordergrund → Hintergrund-Auftrag (mit --trotzdem weitergereicht, Abbruchzeit 15 min) $(grep systemd-run "$MOCK_LOG" | head -c 300)"
: > "$MOCK_LOG"; run bereich an mastodon-medien --ja --vordergrund; t $(( $? == 0 )) "--vordergrund: läuft hier"
! grep -q '^systemd-run' "$MOCK_LOG" && grep -q '^rclone sync' "$MOCK_LOG" && [ -f "$SP_B_D/mastodon-medien.conf" ]; t $(( $? == 0 )) "… ohne systemd-run"
rm -rf "$SP_SD_DIR" "$T/bin/systemd-run"; hash -r
# M2: Bereich-Dienst startet abhängige Dienste nach einem rclone-Neustart neu; Wächter startet Dienste, die älter als der Mount sind
grep -q '^ExecStartPost=-/bin/systemctl --no-block try-restart ghostnode-mastodon$' "$SP_UNIT_DIR/ghostnode-speicher-mastodon-medien.service" \
  && [ "$(grep -n '^ExecStartPost=' "$SP_UNIT_DIR/ghostnode-speicher-mastodon-medien.service" | head -n 1 | cut -d: -f2-)" = "ExecStartPost=/bin/mount --bind $SP_BMNT/mastodon-medien $SP_P_MASTODON" ]
t $(( $? == 0 )) "M2: nach dem Bind: try-restart von Mastodon (ohne zu warten)"
SP_B_PATH=/var/www/ghostnode/fdroid; SP_B_UID=0; SP_B_GID=33; SP_B_MODE=750; ! grep -q 'try-restart' <<<"$(sp_b_unit_text fdroid)"; t $(( $? == 0 )) "… F-Droid hat keinen Dienst: kein try-restart"
echo 5 > "$T/ts.ghostnode-mastodon"; echo 50 > "$T/ts.ghostnode-speicher-mastodon-medien"; : > "$MOCK_LOG"
( sp_watch ) >/dev/null 2>&1; grep -q '^systemctl restart ghostnode-mastodon$' "$MOCK_LOG"; t $(( $? == 0 )) "M2: Wächter startet Mastodon neu, wenn es älter ist als der Mount"
echo 60 > "$T/ts.ghostnode-mastodon"; : > "$MOCK_LOG"; ( sp_watch ) >/dev/null 2>&1; ! grep -q '^systemctl restart ghostnode-mastodon$' "$MOCK_LOG"; t $(( $? == 0 )) "… jünger als der Mount: kein Neustart"
run bereich aus mastodon-medien --ja --vordergrund; t $(( $? == 0 )) "zurück $(dbg 2)"
# M4: Größe nicht messbar → nur mit --trotzdem; „aus“ lässt lokal eine Reserve
: > "$OUT"; ( sp_du() { echo; }; ARGS=(bereich an mastodon-medien --ja); cmd_speicher ) >> "$OUT" 2>&1; rc=$?
t $(( rc != 0 )) "M4: Größe nicht messbar → abgelehnt"
grep -q 'nur mit --trotzdem' "$OUT" && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -e "$BOXM" ]; t $(( $? == 0 )) "… mit Hinweis auf --trotzdem, nichts verändert"
( sp_du() { echo; }; ARGS=(bereich an mastodon-medien --ja --trotzdem); cmd_speicher ) >> "$OUT" 2>&1; t $(( $? == 0 )) "… mit --trotzdem: ohne Platzprüfung ausgelagert"
: > "$OUT"; SP_LOCAL_RESERVE=1099511627776000 run bereich aus mastodon-medien --ja; t $(( $? != 0 )) "M4: aus – Reserve auf der lokalen Platte fehlt → abgelehnt"
grep -q 'Reserve' "$OUT" && [ -f "$SP_B_D/mastodon-medien.conf" ]; t $(( $? == 0 )) "… bleibt ausgelagert, Grund genannt"
run bereich aus mastodon-medien --ja
# L1: nur der erwartete Ordner je Bereich
( SP_P_FDROID=; WEB_DIR=/var/www/ghostnode; sp_b_path_ok fdroid /var/www/ghostnode/fdroid ) 2>/dev/null; t $(( $? == 0 )) "L1: fdroid = Webseite/fdroid"
( SP_P_FDROID=; WEB_DIR=/var/www/ghostnode; sp_b_path_ok fdroid /var/www/andere/fdroid ) 2>/dev/null; t $(( $? != 0 )) "L1: fdroid woanders abgelehnt"
( SP_P_MASTODON=; MSTDN_DATA=/var/lib/ghostnode-mastodon; sp_b_path_ok mastodon-medien /var/lib/ghostnode-mastodon/postgres ) 2>/dev/null; t $(( $? != 0 )) "L1: Mastodon nur …/system"
for p in /var/lib/pelican/backups /srv/wings/backups; do ( sp_b_path_ok pelican-backups "$p" ) 2>/dev/null; t $(( $? == 0 )) "L1: Pelican erlaubt: $p"; done
for p in /var/lib/docker /srv/daten /backups /a/backups /var/lib/pelican/volumes /var/lib/pelican/x/y; do ( sp_b_path_ok pelican-backups "$p" ) 2>/dev/null; t $(( $? != 0 )) "L1: Pelican abgelehnt: $p"; done
# L2: Einhängepunkte unterhalb → abgelehnt
: > "$OUT"; MOCK_SUBMOUNT=$SP_P_MASTODON/cache run bereich an mastodon-medien --ja; t $(( $? != 0 )) "L2: Einhängepunkt unterhalb → abgelehnt"
grep -q 'weitere Einhängepunkte' "$OUT" && [ ! -e "$BOXM" ]; t $(( $? == 0 )) "… nichts kopiert"
! root_grep -qE 'rm -rf -- "\$(alt|new)"'; t $(( $? == 0 )) "L2: lokale Kopien nur mit rm --one-file-system gelöscht"
# L8: das rclone --daemon der Probe erbt die Sperre (fd 9) nicht
root_grep -q -- '--daemon --daemon-wait 60s > "$out" 2>&1 < /dev/null 9>&-'; t $(( $? == 0 )) "L8: Probe-rclone ohne Sperr-Deskriptor"
# L6: Box aus → Wächter hängt keine Bereiche ein
run bereich an fdroid --ja --vordergrund; sed -i "s/^SP_ON=.*/SP_ON='0'/" "$SP_CONF"; sed -i "\|^$SP_P_FDROID\$|d" "$MOCK_MOUNTS"; : > "$MOCK_LOG"
( sp_watch ) >/dev/null 2>&1; ! grep -q '^systemctl restart' "$MOCK_LOG"; t $(( $? == 0 )) "L6: Zusatzspeicher aus → Wächter hängt nichts neu ein"
sed -i "s/^SP_ON=.*/SP_ON='1'/" "$SP_CONF"; systemctl restart ghostnode-speicher-fdroid; run bereich aus fdroid --ja; t $(( $? == 0 )) "fdroid wieder lokal $(dbg 2)"
# ==== Nachprüfung: Signal nach dem letzten mv, Journal nur für seinen Bereich, wiederherstellen, Reihenfolge, Mastodon-Grenze, Start nach Mount
is "$(sp_maxdel 1000000 mastodon-medien)/$(sp_maxdel 1000000 fdroid)/$(sp_maxdel 100 mastodon-medien)" "200000/50000/1000" "N6: --max-delete für Mastodon-Medien 20 % (sonst 5 %), mindestens 1000"
# N4: Rücknahme beim Umschalten startet die Dienste VOR dem (langen) Aufräumen der Box
: > "$MOCK_LOG"; MOCK_MOUNT_FAIL=ghostnode-speicher-mastodon-medien run bereich an mastodon-medien --ja; t $(( $? != 0 )) "Einhängen scheitert (für N4)"
LG=$(grep -n '^systemctl start ghostnode-mastodon' "$MOCK_LOG" | tail -n 1 | cut -d: -f1); LP=$(grep -n "^rclone purge gn-speicher:ghostnode-speicher/bereiche/mastodon-medien" "$MOCK_LOG" | tail -n 1 | cut -d: -f1)
[ -n "$LG" ] && [ -n "$LP" ] && [ "$LG" -lt "$LP" ]; t $(( $? == 0 )) "N4: erst Dienste starten, dann die Box aufräumen ($LG < $LP)"
# N1: Signal genau nach dem gelungenen „mv“ beim Zurückholen → fertig machen, nie den Mount über die echten Daten legen
run bereich an mastodon-medien --ja; t $(( $? == 0 )) "für N1 ausgelagert $(dbg 2)"
: > "$OUT"
( echo "$BASHPID" > "$T/mainpid"
  mv() { command mv "$@"; local r=$?; [[ "$*" == "-T $SP_P_MASTODON.zurueck-"* ]] && kill -TERM "$BASHPID"; return $r; }
  ARGS=(bereich aus mastodon-medien --ja); cmd_speicher ) >> "$OUT" 2>&1 < /dev/null; rc=$?
t $(( rc == 130 )) "N1: Signal direkt nach dem Umbenennen → Abbruch (130)"
[ -f "$SP_P_MASTODON/a.png" ] && [ "$(stat -c %a "$SP_P_MASTODON")" != 0 ] && ! grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS" && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -e "$SP_JOURNAL" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE" && [ ! -e "$SP_RUN_UNIT_DIR/ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" ]
t $(( $? == 0 )) "… Daten lokal, nicht gesperrt, nicht überhängt, Zustand weg, Journal weg, Mastodon läuft"
# N2: Journal sperrt nur seinen Bereich – Box und andere Bereiche hängt der Wächter weiter ein
run bereich an fdroid --ja; t $(( $? == 0 )) "fdroid ausgelagert (für N2)"
sp_journal_write mastodon-medien an "$SP_P_MASTODON" "$SP_P_MASTODON.vor-speicher-1"
sed -i "\\|^$SP_P_FDROID\$|d; \\|^$SP_MNT\$|d" "$MOCK_MOUNTS"; : > "$MOCK_LOG"
( sp_watch ) >/dev/null 2>&1
grep -q '^systemctl restart ghostnode-speicher.service' "$MOCK_LOG" && grep -q '^systemctl restart ghostnode-speicher-fdroid.service' "$MOCK_LOG" && ! grep -q 'mastodon-medien' "$MOCK_LOG"; t $(( $? == 0 )) "N2: Wächter hängt Box + fdroid neu ein, lässt nur mastodon-medien (Journal) liegen"
sp_journal_clear; run bereich aus fdroid --ja
# N3: ghostnode speicher wiederherstellen (Dienst-Datei von Mastodon vorhanden, wie auf dem Server)
: > "$SP_UNIT_DIR/ghostnode-mastodon.service"
#  a) Auslagern nach dem Umbenennen hart abgebrochen: Daten in .vor-speicher-*, Bereich eingehängt, Start-Sperre, Mastodon aus
run bereich an mastodon-medien --ja --lokal-behalten; t $(( $? == 0 )) "für N3a ausgelagert (lokale Kopie bleibt) $(dbg 4 | tr "\n" " ")"
ALT=$(ls -d "$SP_P_MASTODON".vor-speicher-* | head -n 1); sp_journal_write mastodon-medien an "$SP_P_MASTODON" "$ALT"
sp_svcs_block mastodon-medien an; SP_BLOCKED=; systemctl stop ghostnode-mastodon
: > "$OUT"; run wiederherstellen; t $(( $? == 0 )) "N3a: wiederherstellen $(dbg 3)"
[ -f "$SP_P_MASTODON/a.png" ] && [ ! -e "$ALT" ] && ! grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS" && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -f "$SP_UNIT_DIR/ghostnode-speicher-mastodon-medien.service" ] \
  && [ ! -e "$SP_JOURNAL" ] && [ ! -e "$SP_RUN_UNIT_DIR/ghostnode-mastodon.service.d/zz-ghostnode-speicher-umzug.conf" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE" && [ ! -e "$BOXM" ]
t $(( $? == 0 )) "… Daten zurück am Platz, Bereich/Zustand/Journal/Sperre weg, Mastodon läuft, Teilkopie auf der Box weg"
#  b) Zurückholen vor dem Umbenennen abgebrochen: Bereich ausgehängt, Kopie in .zurueck-* → wieder einhängen, Kopie weg
run bereich an mastodon-medien --ja; t $(( $? == 0 )) "für N3b ausgelagert"
NEW="$SP_P_MASTODON.zurueck-1"; mkdir -p "$NEW"; printf x > "$NEW/a.png"; sp_journal_write mastodon-medien aus "$SP_P_MASTODON" "$NEW"
systemctl stop ghostnode-mastodon; systemctl disable --now ghostnode-speicher-mastodon-medien; sp_svcs_block mastodon-medien an; SP_BLOCKED=
: > "$OUT"; run wiederherstellen; t $(( $? == 0 )) "N3b: wiederherstellen $(dbg 3)"
sp_b_ok mastodon-medien && [ -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -e "$NEW" ] && [ ! -e "$SP_JOURNAL" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"; t $(( $? == 0 )) "… wieder eingehängt, Teilkopie weg, Mastodon läuft"
#  c) Zurückholen nach dem Umbenennen abgebrochen: Daten schon lokal → fertig machen
systemctl stop ghostnode-mastodon; systemctl disable --now ghostnode-speicher-mastodon-medien; chattr -i "$SP_P_MASTODON" 2>/dev/null; rmdir "$SP_P_MASTODON"
mkdir -p "$SP_P_MASTODON"; printf x > "$SP_P_MASTODON/a.png"; sp_journal_write mastodon-medien aus "$SP_P_MASTODON" "$SP_P_MASTODON.zurueck-2"
: > "$OUT"; run wiederherstellen; t $(( $? == 0 )) "N3c: wiederherstellen $(dbg 3)"
[ -f "$SP_P_MASTODON/a.png" ] && [ ! -f "$SP_B_D/mastodon-medien.conf" ] && [ ! -f "$SP_UNIT_DIR/ghostnode-speicher-mastodon-medien.service" ] && [ ! -e "$SP_JOURNAL" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"; t $(( $? == 0 )) "… lokal fertig, Zustand weg, Mastodon läuft"
#  d) unplausibles Journal → nichts verändert
printf 'name=mastodon-medien\nrichtung=an\npfad=/etc\nkopie=/etc.vor-speicher-1\n' > "$SP_JOURNAL"
run wiederherstellen; t $(( $? != 0 )) "N3d: unplausibles Journal → abgelehnt"; [ -f "$SP_JOURNAL" ] && [ -f "$SP_P_MASTODON/a.png" ]; t $(( $? == 0 )) "… nichts verändert"; sp_journal_clear
#  e) B1: Absturz nach dem Einhängen, Mastodon schrieb danach auf die Box → nie zurückrollen/löschen, fertig auslagern, alte Kopie bleibt
run bereich an mastodon-medien --ja --lokal-behalten; t $(( $? == 0 )) "für B1 ausgelagert"
ALT=$(ls -d "$SP_P_MASTODON".vor-speicher-* | head -n 1); sp_journal_write mastodon-medien an "$SP_P_MASTODON" "$ALT"
sed -i "s/^time=.*/time=$(( $(date +%s) - 3600 ))/" "$SP_JOURNAL"; rm -f "$SP_B_D/mastodon-medien.conf" "$SP_UNIT_DIR/ghostnode-mastodon.service.d/ghostnode-speicher-mastodon-medien.conf"
printf neu > "$BOXM/upload-nach-absturz.png"
: > "$OUT"; : > "$MOCK_LOG"; run wiederherstellen; t $(( $? == 0 )) "B1: wiederherstellen $(dbg 3)"
[ -f "$BOXM/upload-nach-absturz.png" ] && [ -d "$ALT" ] && [ -f "$SP_B_D/mastodon-medien.conf" ] && sp_b_ok mastodon-medien && [ -f "$SP_UNIT_DIR/ghostnode-mastodon.service.d/ghostnode-speicher-mastodon-medien.conf" ] && ! grep -q '^rclone purge' "$MOCK_LOG" && [ ! -e "$SP_JOURNAL" ] && grep -q 'bleibt zum Vergleichen' "$OUT"
t $(( $? == 0 )) "… neue Datei bleibt auf der Box, Bereich fertig ausgelagert (Zustand neu geschrieben), alte Kopie bleibt, nichts gelöscht"
grep -q "^SP_B_SINCE='$(( $(date +%s) - 3600 ))'" "$SP_B_D/mastodon-medien.conf" 2>/dev/null || grep -q "^SP_B_SINCE=" "$SP_B_D/mastodon-medien.conf"; t $(( $? == 0 )) "… Zustand aus der lokalen Kopie und dem Journal"
rm -rf "$ALT"; rm -f "$BOXM/upload-nach-absturz.png"
#  f) B1: Zurückrollen hält laufende Dienste vorher an und löscht die Box-Kopie nie (nur alt/)
run bereich aus mastodon-medien --ja; run bereich an mastodon-medien --ja --lokal-behalten; ALT=$(ls -d "$SP_P_MASTODON".vor-speicher-* | head -n 1)
sp_journal_write mastodon-medien an "$SP_P_MASTODON" "$ALT"; sleep 1
: > "$MOCK_LOG"; run wiederherstellen; t $(( $? == 0 )) "B1: zurückrollen ohne neue Dateien"
LS=$(grep -n '^systemctl stop ghostnode-mastodon' "$MOCK_LOG" | head -n 1 | cut -d: -f1); LD=$(grep -n '^systemctl disable --now ghostnode-speicher-mastodon-medien' "$MOCK_LOG" | head -n 1 | cut -d: -f1)
[ -n "$LS" ] && [ -n "$LD" ] && [ "$LS" -lt "$LD" ] && ! grep -q '^rclone purge' "$MOCK_LOG" && grep -q '^rclone moveto gn-speicher:ghostnode-speicher/bereiche/mastodon-medien gn-speicher:ghostnode-speicher/alt/mastodon-medien-' "$MOCK_LOG" && [ -f "$SP_P_MASTODON/a.png" ] && grep -qx ghostnode-mastodon "$MOCK_ACTIVE"
t $(( $? == 0 )) "… Dienste erst anhalten, Box-Kopie nach alt/ statt löschen, Daten lokal, Mastodon läuft"
! grep -q 'purge' <(awk '/^sp_restore\(\) \{/{f=1} f{print} f&&/^}/{exit}' "$RSRC"); t $(( $? == 0 )) "B1: wiederherstellen löscht auf der Box nie (kein purge)"
#  g) N-a: Journal mit fremdem Kopie-Namen → abgelehnt
for k in "$SP_P_MASTODON.vor-speicher-../../etc" "$SP_P_MASTODON.vor-speicher-abc" "$SP_P_MASTODON.vor-speicher-"; do
    printf 'time=%s\nname=mastodon-medien\nrichtung=an\npfad=%s\nkopie=%s\n' "$(date +%s)" "$SP_P_MASTODON" "$k" > "$SP_JOURNAL"
    : > "$OUT"; run wiederherstellen; rc=$?; t $(( rc != 0 )) "N-a: Kopie „${k##*/}“ abgelehnt"; grep -q unplausibel "$OUT"; t $(( $? == 0 )) "… als unplausibel"
done
sp_journal_clear
#  h) N-b: Zurückholen-Journal, Kopie fehlt, an der Stelle nur der leere gesperrte Platzhalter → nie als „lokal fertig“ werten
run bereich an mastodon-medien --ja; systemctl disable --now ghostnode-speicher-mastodon-medien
sp_journal_write mastodon-medien aus "$SP_P_MASTODON" "$SP_P_MASTODON.zurueck-3"
: > "$OUT"; run wiederherstellen; t $(( $? != 0 )) "N-b: Platzhalter statt Daten → abgelehnt"
[ -f "$SP_B_D/mastodon-medien.conf" ] && [ -f "$SP_JOURNAL" ] && grep -q 'gesperrte Platzhalter' "$OUT"; t $(( $? == 0 )) "… Bereich bleibt ausgelagert, Journal bleibt, Hinweis"
sp_journal_clear; systemctl start ghostnode-speicher-mastodon-medien; run bereich aus mastodon-medien --ja; t $(( $? == 0 )) "zurück $(dbg 2)"
rm -f "$SP_UNIT_DIR/ghostnode-mastodon.service"
sp_help | grep -q 'wiederherstellen'; t $(( $? == 0 )) "N3: Hilfe nennt „wiederherstellen“"
# M2: Mastodon hängt per Requires am Bereich → nach einem Neu-Einhängen startet der Wächter es, wenn es eingeschaltet ist
run bereich an mastodon-medien --ja; t $(( $? == 0 )) "für M2 ausgelagert"
echo ghostnode-mastodon > "$T/enabled"; systemctl stop ghostnode-mastodon; sed -i "\\|^$SP_P_MASTODON\$|d" "$MOCK_MOUNTS"; : > "$MOCK_LOG"
( sp_watch ) >/dev/null 2>&1; grep -qx ghostnode-mastodon "$MOCK_ACTIVE" && grep -q '^systemctl start ghostnode-mastodon' "$MOCK_LOG"; t $(( $? == 0 )) "M2: nach dem Neu-Einhängen startet der Wächter das eingeschaltete Mastodon"
rm -f "$T/enabled"; systemctl stop ghostnode-mastodon; sed -i "\\|^$SP_P_MASTODON\$|d" "$MOCK_MOUNTS"; : > "$MOCK_LOG"
( sp_watch ) >/dev/null 2>&1; ! grep -q '^systemctl start ghostnode-mastodon' "$MOCK_LOG"; t $(( $? == 0 )) "… ein ausgeschaltetes Mastodon bleibt aus"
systemctl start ghostnode-mastodon; run bereich aus mastodon-medien --ja; t $(( $? == 0 )) "zurück $(dbg 2)"
# ---- 📸 Bereich pixelfed-medien (storage/app/public): Pfad, Schutz vor Verweisen, Wartung + Horizon während des Umzugs, Rücknahme
PXF_DIR=$T/pxf; PXF_HOME=$T/pxfhome; PXF_CONF=$CONF_DIR/pixelfed.conf; PXF_LOCK=$T/run/pxf.lock; SP_P_PIXELFED=$PXF_DIR/storage/app/public
mkdir -p "$SP_P_PIXELFED/m/_v2/1" "$SP_P_PIXELFED/avatars" "$PXF_DIR/storage/framework" "$PXF_HOME"; : > "$PXF_DIR/artisan"; printf "PXF_MEDIEN='box'\n" > "$PXF_CONF"
printf jpg > "$SP_P_PIXELFED/m/_v2/1/a.jpg"; printf av > "$SP_P_PIXELFED/avatars/default.jpg"; printf '*\n' > "$SP_P_PIXELFED/m/.gitignore"; chmod 755 "$SP_P_PIXELFED"
eval "$(grep -E '^pxf_(installed|is_down|held|medien_offen)\(\) ' "$RSRC")"; eval "$(root_func pxf_medien_halt)"; eval "$(root_func pxf_medien_up)"; eval "$(root_func pxf_mit_sperre)"
declare -F pxf_installed pxf_is_down pxf_held pxf_medien_offen pxf_medien_halt pxf_medien_up pxf_mit_sperre >/dev/null; t $(( $? == 0 )) "📸 Pixelfed-Funktionen für den Halt geladen"
pxf_log() { "$@"; }
pxf_artisan() { echo "artisan $*" >> "$MOCK_LOG"; case "$1" in down) [ -n "${MOCK_PXF_DOWN_FAIL:-}" ] || : > "$PXF_DIR/storage/framework/down" ;; up) rm -f "$PXF_DIR/storage/framework/down" ;; esac; return 0; }
is "$(unset SP_P_PIXELFED; PXF_DIR=/var/www/pixelfed; sp_b_path pixelfed-medien)" "/var/www/pixelfed/storage/app/public" "📸 Pfad: storage/app/public (nicht storage/framework, logs, Schlüssel)"
mkdir -p "$T/pf2/storage/app/public"; ( unset SP_P_PIXELFED; PXF_DIR=$T/pf2; sp_b_path_ok pixelfed-medien "$T/pf2/storage/app/public" ); t $(( $? == 0 )) "📸 Pfad erlaubt: \$PXF_DIR/storage/app/public"
for p in /var/www/pixelfed/storage/app /var/www/pixelfed/storage /var/www/pixelfed/storage/framework /var/www/anders/storage/app/public /var/www/pixelfed/storage/app/public/m; do
    ( unset SP_P_PIXELFED; PXF_DIR=/var/www/pixelfed; sp_b_path_ok pixelfed-medien "$p" ) 2>/dev/null; t $(( $? != 0 )) "📸 Pfad abgelehnt: $p"
done
mkdir -p "$T/pxl/echt/storage/app/public"; ln -s echt "$T/pxl/verweis"
( SP_P_PIXELFED=$T/pxl/verweis/storage/app/public; sp_b_path_ok pixelfed-medien "$SP_P_PIXELFED" ) 2>"$T/pxl.err"; t $(( $? != 0 )) "📸 Verweis (Symlink) auf dem Weg: abgelehnt (root benennt/hängt nie über einen Verweis um)"
grep -q 'führt über einen Verweis' "$T/pxl.err"; t $(( $? == 0 )) "… mit Hinweis"
( sp_b_path_ok pixelfed-medien "$SP_P_PIXELFED" ); t $(( $? == 0 )) "📸 Test-Pfad erlaubt"
PU=$(SP_B_PATH=$SP_P_PIXELFED; SP_B_UID=1000; SP_B_GID=1000; SP_B_MODE=755; sp_b_unit_text pixelfed-medien)
grep -q '^Before=ghostnode-pixelfed-horizon.service$' <<<"$PU"; t $(( $? == 0 )) "📸 Bereich-Dienst vor Horizon (Before=)"
grep -qxF "ExecStartPre=/bin/sh -c 'test \"\$\$(/usr/bin/readlink -f -- $SP_P_PIXELFED)\" = $SP_P_PIXELFED'" <<<"$PU" \
    && [ "$(grep -n '^ExecStartPre=' <<<"$PU" | head -n 1 | grep -c 'readlink')" = 1 ]; t $(( $? == 0 )) "📸 Dienst prüft vor jedem Einhängen (zuerst) auf Verweise im Pfad"
! grep -q 'readlink' <<<"$(SP_B_PATH=/var/www/ghostnode/fdroid; sp_b_unit_text fdroid)"; t $(( $? == 0 )) "… nur bei Pixelfed (F-Droid-Dienst unverändert)"
grep -q -- '--uid 1000 --gid 1000 --umask 0022$' <<<"$PU"; t $(( $? == 0 )) "📸 Rechte des Ordners (pixelfed, 755 → nginx liest)"
is "$(sp_dropin_text pixelfed-medien | tr '\n' ' ')" "# erzeugt von ghostnode-root.sh (Block gn-speicher) [Unit] Requires=ghostnode-speicher-pixelfed-medien.service After=ghostnode-speicher-pixelfed-medien.service " "📸 Drop-in: Horizon nur mit dem Bereich (Requires/After), kein docker"
! grep -q 'fpm' <<<"$(sp_b_field pixelfed-medien 3)"; t $(( $? == 0 )) "📸 der gemeinsame PHP-FPM-Dienst wird nie angehalten (nur Horizon + Wartung)"
is "$(sp_b_busy pixelfed-medien | tr '\n' ' ')" "pixelfed:ohne-wartung " "📸 Pixelfed ohne Wartung zählt als „läuft“ (nie umschalten)"
pxok() { [ -f "$SP_P_PIXELFED/m/_v2/1/a.jpg" ] && [ "$(stat -c %a "$SP_P_PIXELFED")" = 755 ] && [ ! -f "$PXF_DIR/storage/framework/down" ] && [ ! -f "$PXF_HOME/speicher-wartung" ] \
    && grep -qx ghostnode-pixelfed-horizon "$MOCK_ACTIVE" && [ ! -f "$SP_B_D/pixelfed-medien.conf" ] && [ ! -e "$T/box/ghostnode-speicher/bereiche/pixelfed-medien" ] \
    && [ ! -e "$SP_RUN_UNIT_DIR/ghostnode-pixelfed-horizon.service.d/zz-ghostnode-speicher-umzug.conf" ] && ! grep -qxF "$SP_P_PIXELFED" "$MOCK_MOUNTS"; }
echo ghostnode-pixelfed-horizon >> "$MOCK_ACTIVE"
: > "$MOCK_LOG"; MOCK_FAIL_COPY=1 run bereich an pixelfed-medien --ja; t $(( $? != 0 )) "📸 Kopieren schlägt fehl → Fehler"
pxok && ! grep -q '^artisan down' "$MOCK_LOG" && ! grep -q '^systemctl stop ghostnode-pixelfed-horizon' "$MOCK_LOG"; t $(( $? == 0 )) "… lokal unverändert, Pixelfed nie angehalten (Vorab-Kopie läuft bei offenem Pixelfed)"
for c in "MOCK_FAIL_CHECK=1|Prüfung schlägt fehl" "MOCK_FAIL_SYNC_AT=2|letzter Abgleich schlägt fehl" "MOCK_MOUNT_FAIL=ghostnode-speicher-pixelfed-medien|Einhängen schlägt fehl"; do
    : > "$MOCK_LOG"; rm -f "$T/syncs"
    ( export "${c%%|*}"; run bereich an pixelfed-medien --ja ); rc=$?
    t $(( rc != 0 )) "📸 ${c#*|} → Fehler"
    pxok && grep -q '^artisan down' "$MOCK_LOG" && grep -q '^artisan up' "$MOCK_LOG" && grep -q '^systemctl stop ghostnode-pixelfed-horizon' "$MOCK_LOG" && grep -q '^systemctl start ghostnode-pixelfed-horizon' "$MOCK_LOG"
    t $(( $? == 0 )) "… zurückgerollt: lokal unverändert, Wartung aufgehoben, Horizon läuft wieder ($(grep -E '^(artisan|systemctl (stop|start) ghostnode-pixelfed)' "$MOCK_LOG" | tr '\n' ' '))"
done
mkdir -p "$T/box/ghostnode-speicher/bereiche/pixelfed-medien"; printf r > "$T/box/ghostnode-speicher/bereiche/pixelfed-medien/rest"; : > "$MOCK_LOG"
run bereich an pixelfed-medien --ja; rc=$?; [ -f "$T/box/ghostnode-speicher/bereiche/pixelfed-medien/rest" ]; t $(( rc != 0 && $? == 0 )) "📸 Rest auf der Box: abgelehnt, nichts überschrieben"
rm -rf "$T/box/ghostnode-speicher/bereiche/pixelfed-medien"; pxok && ! grep -q '^artisan' "$MOCK_LOG"; t $(( $? == 0 )) "… Pixelfed nie angehalten"
: > "$MOCK_LOG"; MOCK_DF="1000 999 1" run bereich an pixelfed-medien --ja; rc=$?; pxok && ! grep -q '^artisan' "$MOCK_LOG"; t $(( rc != 0 && $? == 0 )) "📸 zu wenig Platz auf der Box: abgelehnt, nichts angehalten"
: > "$MOCK_LOG"; MOCK_PXF_DOWN_FAIL=1 run bereich an pixelfed-medien --ja; rc=$?
pxok && grep -q 'ließ sich nicht anhalten (Wartung)' "$OUT" && ! grep -q '^systemctl stop ghostnode-pixelfed-horizon' "$MOCK_LOG"; t $(( rc != 0 && $? == 0 )) "📸 Wartung lässt sich nicht setzen → abgebrochen, Horizon läuft, nichts umgeschaltet"
# Erfolg: während des letzten Abgleichs Wartung an, Horizon aus + gesperrt; danach alles wieder an
rm -f "$T/syncs"; : > "$MOCK_LOG"
printf '#!/bin/bash\n{ [ -f "%s" ] && echo wartung; grep -qx ghostnode-pixelfed-horizon "%s" && echo horizon; [ -f "%s" ] && echo sperre; } > "%s"\n' \
    "$PXF_DIR/storage/framework/down" "$MOCK_ACTIVE" "$SP_RUN_UNIT_DIR/ghostnode-pixelfed-horizon.service.d/zz-ghostnode-speicher-umzug.conf" "$T/pxf-abgleich" > "$T/hook2"; chmod +x "$T/hook2"
run bereich an pixelfed-medien --ja; t $(( $? == 0 )) "📸 bereich an pixelfed-medien $(dbg 3)"
is "$(tr '\n' ' ' < "$T/pxf-abgleich" 2>/dev/null)" "wartung sperre " "📸 letzter Abgleich: Pixelfed in Wartung, Horizon angehalten und gesperrt"
[ ! -f "$PXF_DIR/storage/framework/down" ] && [ ! -f "$PXF_HOME/speicher-wartung" ] && grep -qx ghostnode-pixelfed-horizon "$MOCK_ACTIVE"; t $(( $? == 0 )) "📸 danach: Wartung aufgehoben, Horizon läuft"
grep -qxF "$SP_P_PIXELFED" "$MOCK_MOUNTS" && [ "$(stat -c %a "$SP_P_PIXELFED")" = 0 ] && grep -q "^chattr +i $SP_P_PIXELFED$" "$MOCK_LOG" && [ -f "$T/box/ghostnode-speicher/bereiche/pixelfed-medien/m/_v2/1/a.jpg" ]
t $(( $? == 0 )) "📸 eingehängt, leerer Ordner darunter chmod 000 + chattr +i (Box weg → Upload scheitert, nie lokale Platte)"
has "$SP_UNIT_DIR/ghostnode-pixelfed-horizon.service.d/ghostnode-speicher-pixelfed-medien.conf" "Requires=ghostnode-speicher-pixelfed-medien.service" "📸 Drop-in für Horizon geschrieben"
! grep -qE 'fpm' "$MOCK_LOG"; t $(( $? == 0 )) "📸 PHP-FPM (gemeinsam mit der Webseite) nie angefasst"
sp_status_write; python3 -c 'import json,sys; b={x["name"]:x for x in json.load(open(sys.argv[1]))["bereiche"]}; assert b["pixelfed-medien"]["active"] and b["pixelfed-medien"]["mounted"] and b["pixelfed-medien"]["path"]==sys.argv[2]' "$SP_STATUS" "$SP_P_PIXELFED" 2>/dev/null
t $(( $? == 0 )) "📸 Status-JSON (Zentrale) enthält pixelfed-medien"
: > "$MOCK_LOG"; run bereich aus pixelfed-medien --ja; t $(( $? == 0 )) "📸 zurückholen $(dbg 2)"
[ -f "$SP_P_PIXELFED/m/_v2/1/a.jpg" ] && [ ! -f "$PXF_DIR/storage/framework/down" ] && grep -qx ghostnode-pixelfed-horizon "$MOCK_ACTIVE" && grep -q '^artisan down' "$MOCK_LOG" && grep -q '^artisan up' "$MOCK_LOG"; t $(( $? == 0 )) "… lokal, Wartung + Horizon wieder wie vorher"
# Verweis-Angriff (Benutzer pixelfed besitzt storage/ und storage/app): nach dem letzten Abgleich wird storage/app gegen einen Verweis auf einen
# fremden Ordner mit „public“ getauscht → root benennt/löscht/sperrt dort nie etwas; die echten Medien bleiben unverändert
mkdir -p "$T/fremd/public/geheim"; printf s > "$T/fremd/public/geheim/x"; rm -f "$T/syncs"; : > "$MOCK_LOG"
printf '#!/bin/bash
mv "%s" "%s.echt" && ln -s "%s" "%s"
' "$PXF_DIR/storage/app" "$PXF_DIR/storage/app" "$T/fremd" "$PXF_DIR/storage/app" > "$T/hook2"; chmod +x "$T/hook2"
printf '#!/bin/bash
ls -A "%s" > "%s"
' "$T/fremd" "$T/fremd.ls" > "$T/unithook"; chmod +x "$T/unithook"
MOCK_HOOK_ON=ghostnode-speicher-pixelfed-medien run bereich an pixelfed-medien --ja; rc=$?
is "$(cat "$T/fremd.ls" 2>/dev/null)" "public" "📸 Verweis-Angriff: im fremden Ordner nichts umbenannt (beim Einhängen nur „public“)"
[ -f "$T/fremd/public/geheim/x" ] && [ "$(ls -A "$T/fremd")" = public ] && [ "$(stat -c %a "$T/fremd/public")" != 0 ] && ! grep -q "chattr .*$T/fremd" "$MOCK_LOG"
t $(( $? == 0 )) "📸 … fremder Ordner unverändert (nicht gesperrt, nicht gelöscht)"
[ -f "$PXF_DIR/storage/app.echt/public/m/_v2/1/a.jpg" ]; t $(( $? == 0 )) "📸 … echte Medien unverändert vorhanden (rc=$rc)"
rm -f "$PXF_DIR/storage/app" "$T/unithook" "$T/fremd.ls"; chattr -i "$PXF_DIR/storage/app.echt/public" 2>/dev/null; mv "$PXF_DIR/storage/app.echt" "$PXF_DIR/storage/app"; rm -rf "$T/fremd"
if sp_b_active pixelfed-medien; then run bereich aus pixelfed-medien --ja; fi
[ -f "$SP_P_PIXELFED/m/_v2/1/a.jpg" ] && ! sp_b_active pixelfed-medien; t $(( $? == 0 )) "📸 … Ausgangslage wiederhergestellt $(dbg 2)"
grep -qF "ExecStartPost=/bin/sh -c 'cd -P -- \"\$\$1\" && test \"\$\$(pwd -P)/\$\$2\" = \"\$\$3\" && test ! -L \"./\$\$2\" && exec /bin/mount --no-canonicalize --bind \"\$\$0\" \"./\$\$2\"' $SP_BMNT/pixelfed-medien ${SP_P_PIXELFED%/*} public $SP_P_PIXELFED" <<<"$PU"
t $(( $? == 0 )) "📸 Bind im Dienst: über den festgehaltenen Elternordner (geprüft, dann relativ) – ein später gelegter Verweis lenkt ihn nie um"
grep -qx "ExecStartPost=/bin/mount --bind $SP_BMNT/fdroid /var/www/ghostnode/fdroid" <<<"$(SP_B_PATH=/var/www/ghostnode/fdroid; sp_b_unit_text fdroid)"; t $(( $? == 0 )) "… andere Bereiche wie bisher"
# harter Abbruch beim Umschalten (Journal: lokale Daten in public.vor-speicher-…): wiederherstellen holt sie über den festgehaltenen Elternordner zurück
mv "$SP_P_PIXELFED" "$SP_P_PIXELFED.vor-speicher-20261212-1"; install -d -m 000 "$SP_P_PIXELFED"
sp_journal_write pixelfed-medien an "$SP_P_PIXELFED" "$SP_P_PIXELFED.vor-speicher-20261212-1"
: > "$OUT"; run wiederherstellen; rc=$?
[ "$rc" = 0 ] && [ -f "$SP_P_PIXELFED/m/_v2/1/a.jpg" ] && [ ! -e "$SP_P_PIXELFED.vor-speicher-20261212-1" ] && [ ! -e "$SP_JOURNAL" ]; t $(( $? == 0 )) "📸 wiederherstellen nach Abbruch: Medien zurück am Platz $(dbg 3)"
ln -s "$PXF_DIR/storage" "$T/pxlink"; sp_journal_write pixelfed-medien an "$T/pxlink/app/public" "$T/pxlink/app/public.vor-speicher-1"; : > "$OUT"; run wiederherstellen; rc=$?
[ "$rc" != 0 ] && [ -f "$SP_P_PIXELFED/m/_v2/1/a.jpg" ]; t $(( $? == 0 )) "📸 wiederherstellen: Journal mit fremdem Pfad → nichts verändert"
sp_journal_clear; rm -f "$T/pxlink"
# Zweitprüfung: der Dienst-Benutzer besitzt storage/ und storage/app – er kann auch den LETZTEN Namen tauschen und mitten im Kopieren einen
# Verweis auf den Weg legen. Echte Dateien (kein Mock): neue Ordner, Rechte und Sperre folgen nie einem Verweis
mkdir -p "$T/ziel"; chmod 755 "$T/ziel"; ln -s "$T/ziel" "$T/vw"
sp_mkd "$T/vw" "$(id -u)" "$(id -g)" 2>/dev/null; rc=$?; [ "$rc" != 0 ] && [ -L "$T/vw" ] && [ "$(stat -c %a "$T/ziel")" = 755 ]; t $(( $? == 0 )) "🔒 sp_mkd: liegt dort ein Verweis → Fehler, Ziel unverändert (install -d folgte ihm und setzte Besitzer/Rechte)"
sp_in "$T/vw" chmod 000; rc=$?; [ "$rc" != 0 ] && [ "$(stat -c %a "$T/ziel")" = 755 ]; t $(( $? == 0 )) "🔒 sp_in: Verweis → nichts ausgeführt (chmod folgte ihm sonst)"
( sp_immutable "$T/vw" an pflicht ) >/dev/null 2>&1; rc=$?; [ "$rc" != 0 ] && [ "$(stat -c %a "$T/ziel")" = 755 ]; t $(( $? == 0 )) "🔒 sp_immutable: Verweis → Fehler, Ziel nicht auf 000 gesetzt"
sp_in "$T/ziel" chmod 700; [ "$(stat -c %a "$T/ziel")" = 700 ]; t $(( $? == 0 )) "🔒 sp_in: echter Ordner → wirkt"
: > "$MOCK_LOG"; ( MOCK_CHATTR_FAIL=1 sp_immutable "$T/ziel" an pflicht ) >/dev/null 2>&1; rc1=$?; ( MOCK_CHATTR_FAIL=1 sp_immutable "$T/ziel" an ) >/dev/null 2>&1; rc2=$?
[ "$rc1" != 0 ] && [ "$rc2" = 0 ]; t $(( $? == 0 )) "🔒 ohne chattr +i: Pixelfed-Bereich (pflicht) → Fehler, andere Bereiche nur Warnung ($rc1/$rc2)"
rm -rf "$T/ziel" "$T/vw"
mkdir -p "$T/pin/app/public" "$T/pinfremd/public"; : > "$T/pin/app/public/echt"; : > "$T/pinfremd/public/fremd"
( sp_pin "$T/pin/app/public" || exit 9; mv "$T/pin/app" "$T/pin/app.weg" && ln -s "$T/pinfremd" "$T/pin/app" || exit 8
  ls "$(sp_here "$T/pin/app/public")"; /bin/sh -c 'ls "$1"' sh "$(sp_here "$T/pin/app/public")" ) > "$T/pinls" 2>&1
is "$(tr '\n' ' ' < "$T/pinls")" "echt echt " "🔒 sp_here: nach dem Festhalten wirkt ein später auf den Weg gelegter Verweis nicht (Shell + fremder Prozess)"
rm -rf "$T/pin" "$T/pinfremd" "$T/pinls"
# Drittprüfung (echt, nicht gemockt – root + unshare): rclone und Aushängen folgen nie einem Verweis des Dienst-Benutzers
if [ "$(id -u)" = 0 ] && unshare -m --propagation private true 2>/dev/null; then
    RRC=$(PATH=/usr/local/bin:/usr/bin:/bin command -v rclone || true); Q=$T/dritt; mkdir -p "$Q/app" "$Q/opfer" "$Q/box/sub"; printf behalten > "$Q/opfer/wichtig"; printf medien > "$Q/box/sub/a.jpg"
    # (1) Ziel-Name mitten im Lauf getauscht (Ordner weg, Verweis auf einen fremden Ordner hin): der Bind hält den echten Ordner – sonst schrieb/löschte rclone dort als root
    ( cd -P "$Q/app" && sp_mkd "$(sp_here "$Q/app/public.zurueck-1")" && mv public.zurueck-1 x && ln -s ../opfer public.zurueck-1 \
      && PATH=/usr/sbin:/usr/bin:/sbin:/bin sp_pinexec_echt " 4" /bin/sh -c 'printf b > "$1/neu"' sh "$(sp_here "$Q/app/public.zurueck-1")" ) > "$Q/o1" 2>&1; rc=$?
    [ "$rc" = 97 ] && [ ! -e "$Q/opfer/neu" ] && [ -f "$Q/opfer/wichtig" ] && grep -q 'kein Ordner an seinem Platz' "$Q/o1"; t $(( $? == 0 )) "🛡 Pin: Ziel gegen Verweis getauscht → Abbruch, fremder Ordner unberührt (rc=$rc $(head -c 200 "$Q/o1"))"
    rm -rf "$Q/app/x" "$Q/app/public.zurueck-1"
    ( cd -P "$Q/app" && sp_mkd "$(sp_here "$Q/app/public.zurueck-2")" && PATH=/usr/sbin:/usr/bin:/sbin:/bin sp_pinexec_echt " 4" /bin/sh -c 'mv "$0/../x" . 2>/dev/null; printf b > "$1/neu"' "$Q/app" "$(sp_here "$Q/app/public.zurueck-2")" ) >/dev/null 2>&1
    [ -f "$Q/app/public.zurueck-2/neu" ] && [ ! -e "$Q/opfer/neu" ]; t $(( $? == 0 )) "🛡 Pin: echter Ordner → wirkt"
    # (2) Verweis unter dem gebundenen Ordner wird nie aufgelöst (nosymfollow): Zwischenordner gegen Verweis getauscht → kein Lesen woanders
    mkdir -p "$Q/app/public/d1"; ln -s "$Q/opfer" "$Q/app/public/d1/x"
    ( cd -P "$Q/app" && PATH=/usr/sbin:/usr/bin:/sbin:/bin sp_pinexec_echt " 4" /bin/sh -c 'cat "$1/d1/x/wichtig"' sh "$(sp_here "$Q/app/public")" ) > "$Q/o2" 2>&1; rc=$?
    [ "$rc" != 0 ] && ! grep -q behalten "$Q/o2"; t $(( $? == 0 )) "🛡 nosymfollow: Verweis im Ordner des Dienst-Benutzers wird nicht verfolgt ($(head -c 120 "$Q/o2"))"
    is "$(cd -P "$Q/app" && PATH=/usr/sbin:/usr/bin:/sbin:/bin sp_pinexec_echt " 4" /bin/sh -c 'readlink "$1/d1/x"' sh "$(sp_here "$Q/app/public")")" "$Q/opfer" "🛡 … Verweise bleiben als Verweise lesbar (rclone --links)"
    if [ -n "$RRC" ]; then
        # (3) Verweis aus der Box im lokalen Ziel, der im nächsten Durchlauf ein Ordner ist: rclone schrieb sonst durch ihn (z. B. nach /etc/cron.d)
        rm -rf "$Q/box/sub"; ln -s "$Q/opfer" "$Q/box/sub"; mkdir -p "$Q/app/public.zurueck-3"
        ( cd -P "$Q/app" && SP_BIN=$RRC SP_RCONF=/dev/null PATH=/usr/sbin:/usr/bin:/sbin:/bin; sp_pinexec() { sp_pinexec_echt "$@"; }
          sp_rc sync "$Q/box" "$(sp_here "$Q/app/public.zurueck-3")" --links -q; rm "$Q/box/sub"; mkdir "$Q/box/sub"; printf boese > "$Q/box/sub/evil"
          sp_rc sync "$Q/box" "$(sp_here "$Q/app/public.zurueck-3")" --links --retries 1 -q ) > "$Q/o3" 2>&1
        [ -L "$Q/app/public.zurueck-3/sub" ] || [ -d "$Q/app/public.zurueck-3/sub" ]; a=$?
        [ "$a" = 0 ] && [ ! -e "$Q/opfer/evil" ] && [ -f "$Q/opfer/wichtig" ]; t $(( $? == 0 )) "🛡 rclone (echt): Verweis im Ziel wird im nächsten Durchlauf nie durchschrieben – fremder Ordner unberührt (a=$a)"
        # (4) dieselbe Lage ohne Pin schreibt wirklich hindurch (Gegenprobe: der Test misst etwas)
        rm -rf "$Q/box/sub" "$Q/g"; mkdir -p "$Q/g"; ln -s "$Q/opfer" "$Q/box/sub"; "$RRC" --config /dev/null sync "$Q/box" "$Q/g" --links -q
        rm "$Q/box/sub"; mkdir "$Q/box/sub"; printf boese > "$Q/box/sub/evil2"; "$RRC" --config /dev/null sync "$Q/box" "$Q/g" --links -q 2>/dev/null
        [ -e "$Q/opfer/evil2" ]; t $(( $? == 0 )) "🛡 Gegenprobe: ohne Pin schreibt rclone durch den Verweis (deshalb sp_pinexec)"
    else echo "(rclone fehlt – echte rclone-Proben übersprungen)"; fi
    # (5) Aushängen ohne Verfolgen: ein Verweis an der Stelle des Binds (Elternordner umbenannt, Verweis auf einen anderen Mount) bleibt unberührt
    rm -rf "$Q/u"; mkdir -p "$Q/u/app/public" "$Q/u/src" "$Q/u/opfer"
    unshare -m --propagation private bash -c "PATH=/usr/sbin:/usr/bin:/sbin:/bin; $(declare -f sp_umnt_nf_echt); SP_UMNT_PY=\$1; Q=\$2
        mount -t tmpfs o \"\$Q/u/opfer\" && mount --bind \"\$Q/u/src\" \"\$Q/u/app/public\" || exit 9
        mv \"\$Q/u/app\" \"\$Q/u/app.weg\"; mkdir \"\$Q/u/app\"; ln -s ../opfer \"\$Q/u/app/public\"
        sp_umnt_nf_echt \"\$Q/u/app\" public; mountpoint -q \"\$Q/u/opfer\" && echo opfer-bleibt
        cd -P \"\$Q/u/app.weg\" && sp_umnt_nf_echt \"\$Q/u/app.weg\" public && ! mountpoint -q \"\$Q/u/app.weg/public\" && echo eigener-weg" sh "$SP_UMNT_PY" "$Q" > "$Q/o5" 2>&1
    is "$(tr '\n' ' ' < "$Q/o5")" "opfer-bleibt eigener-weg " "🛡 umount2 ohne Verfolgen: fremder Mount hinter einem Verweis bleibt, der eigene Bind geht (umount -l folgte dem Verweis)"
    rm -rf "$Q"
else echo "(nicht root oder unshare fehlt – echte Pin-/Aushänge-Proben übersprungen)"; fi
PU2=$(SP_B_PATH=$SP_P_PIXELFED; SP_B_UID=1000; SP_B_GID=1000; SP_B_MODE=755; sp_b_unit_text pixelfed-medien)
! grep -q "umount -l $SP_P_PIXELFED" <<<"$PU2" && [ "$(grep -c "^Exec\(StartPre\|Stop\|StopPost\)=-/usr/bin/python3 -I -c '.*umount2.*' ${SP_P_PIXELFED%/*} public$" <<<"$PU2")" = 3 ]
t $(( $? == 0 )) "🛡 Bereich-Dienst (Pixelfed): Bind nie per „umount -l PFAD“ lösen – umount2 ohne Verfolgen im Elternordner (Start, Stop, nach Stop)"
# ganzer Lauf: Verweis auf storage/app nach dem ersten Abgleich – alle weiteren rclone-Läufe bleiben im festgehaltenen Ordner
mkdir -p "$T/fremd/public/geheim"; printf s > "$T/fremd/public/geheim/x"; chmod 755 "$T/fremd/public"; rm -f "$T/syncs"; : > "$MOCK_LOG"
printf '#!/bin/bash\nmv "%s" "%s.weg" && ln -s "%s" "%s"\n' "$PXF_DIR/storage/app" "$PXF_DIR/storage/app" "$T/fremd" "$PXF_DIR/storage/app" > "$T/hook1"; chmod +x "$T/hook1"
printf '#!/bin/bash\nfind "%s" > "%s"\n' "$T/box" "$T/boxsnap" > "$T/hook2"; chmod +x "$T/hook2"   # Box nach dem letzten Abgleich
run bereich an pixelfed-medien --ja; rc=$?
grep -q "^rclone sync /proc/self/cwd/public gn-speicher:ghostnode-speicher/bereiche/pixelfed-medien " "$MOCK_LOG" && ! grep -qE "^rclone (sync|check|size).* \./public" "$MOCK_LOG"
t $(( $? == 0 )) "🔒 rclone bekommt /proc/self/cwd/public (nicht ./public – rclone machte es absolut, über den ganzen Weg)"
grep -q "^rclone mount gn-speicher:ghostnode-speicher $SP_BMNT/.probe-pixelfed-medien --read-only --allow-other --default-permissions --uid 0 --gid 0 --umask 0077" "$MOCK_LOG"
t $(( $? == 0 )) "🔒 Probe: ganze Box nur für root lesbar (der Probe-Bind liegt im Ordner des Dienst-Benutzers)"
! grep -q geheim "$T/boxsnap" && grep -q 'pixelfed-medien/m/_v2/1/a.jpg$' "$T/boxsnap" && [ "$(ls -A "$T/fremd")" = public ] && [ "$(stat -c %a "$T/fremd/public")" = 755 ] && [ -f "$T/fremd/public/geheim/x" ]
t $(( $? == 0 )) "🔒 Verweis mitten im Umzug: letzter Abgleich kopiert die echten Medien, nichts Fremdes; fremder Ordner unverändert"
# der Bind (sh -c im Dienst) prüft den Elternordner → scheitert hier wie im Mock: zurückgerollt, Medien lokal im echten Ordner
[ "$rc" != 0 ] && [ -f "$PXF_DIR/storage/app.weg/public/m/_v2/1/a.jpg" ] && [ "$(stat -c %a "$PXF_DIR/storage/app.weg/public")" != 0 ]; t $(( $? == 0 )) "🔒 … zurückgerollt, Medien im echten Ordner unverändert"
rm -f "$PXF_DIR/storage/app" "$T/hook1" "$T/hook2" "$T/boxsnap"; mv "$PXF_DIR/storage/app.weg" "$PXF_DIR/storage/app"; rm -rf "$T/fremd"
sp_b_active pixelfed-medien || run bereich an pixelfed-medien --ja; : > "$MOCK_LOG"; run bereich aus pixelfed-medien --ja
[ -f "$SP_P_PIXELFED/m/_v2/1/a.jpg" ] && ! sp_b_active pixelfed-medien && grep -qE "^rclone sync /proc/self/cwd/public /proc/self/cwd/public\.zurueck-" "$MOCK_LOG"
t $(( $? == 0 )) "🔒 zurückholen: Quelle und Ziel über den festgehaltenen Ordner, Medien wieder lokal $(dbg 2)"
# Absturz mitten im Umzug (Wartung gesetzt, Start-Sperre bleibt): Wächter hebt beides auf
printf '[Service]\nExecStart=/bin/true\n' > "$SP_UNIT_DIR/ghostnode-pixelfed-horizon.service"; sp_svcs_block pixelfed-medien an; pxf_medien_halt an; systemctl stop ghostnode-pixelfed-horizon; SP_BLOCKED=; SP_HELD=
( sp_watch ) >/dev/null 2>&1; [ ! -f "$PXF_DIR/storage/framework/down" ] && [ ! -f "$PXF_HOME/speicher-wartung" ] && grep -qx ghostnode-pixelfed-horizon "$MOCK_ACTIVE"; t $(( $? == 0 )) "📸 nach einem Absturz: Wächter hebt die Wartung des Umzugs auf und startet Horizon"

# ---- 🗄 Standard „Medien auf der Box“ (Mastodon + Pixelfed): neu → gleich auf die Box; bestehend → nur Hinweis; Abwahl; check warnt
MSTDN_CONF=$CONF_DIR/mastodon.conf; printf "MSTDN_MEDIEN='box'\n" > "$MSTDN_CONF"; mstdn_installed() { [ -f "$MSTDN_CONF" ]; }
grep -vx ghostnode-mastodon "$MOCK_ACTIVE" > "$MOCK_ACTIVE.n"; mv "$MOCK_ACTIVE.n" "$MOCK_ACTIVE"   # neue Einrichtung: Mastodon läuft noch nicht
: > "$OUT"; : > "$MOCK_LOG"; ( sp_app_media mastodon-medien neu ) >> "$OUT" 2>&1; t $(( $? == 0 )) "🐘 neu + Box bereit: sp_app_media läuft durch"
sp_b_active mastodon-medien && grep -qxF "$SP_P_MASTODON" "$MOCK_MOUNTS" && [ -f "$T/box/ghostnode-speicher/bereiche/mastodon-medien/a.png" ]; t $(( $? == 0 )) "🐘 neu: Medien gleich auf der Storage Box (normaler Umzug) $(dbg 3)"
grep -q "^rclone mount gn-speicher:ghostnode-speicher $SP_BMNT/.probe-mastodon-medien" "$MOCK_LOG" && grep -q '^rclone check' "$MOCK_LOG"; t $(( $? == 0 )) "🐘 … mit Probe und Prüfung"
has "$SP_UNIT_DIR/ghostnode-mastodon.service.d/ghostnode-speicher-mastodon-medien.conf" "docker compose -p" "🐘 … Drop-in (Requires + „down“ vor dem Start) für den ersten Start"
! grep -q '^systemctl start ghostnode-mastodon$' "$MOCK_LOG"; t $(( $? == 0 )) "🐘 … startet Mastodon nicht selbst (das macht die Einrichtung danach)"
sp_lock_free; t $(( $? == 0 )) "🐘 Sperre nach dem automatischen Umzug wieder frei"
: > "$OUT"; ( sp_app_media mastodon-medien neu ) >> "$OUT" 2>&1; ! grep -q WARN "$OUT"; t $(( $? == 0 )) "🐘 schon auf der Box: nichts zu tun"
run bereich aus mastodon-medien --ja; t $(( $? == 0 )) "🐘 zurück (für die nächsten Fälle) $(dbg 2)"
: > "$OUT"; ( SP_AUTO_MAX=0; sp_app_media mastodon-medien neu ) >> "$OUT" 2>&1; ! sp_b_active mastodon-medien && grep -q 'nicht automatisch umgezogen' "$OUT" && grep -q 'ghostnode speicher bereich an mastodon-medien' "$OUT"
t $(( $? == 0 )) "🐘 neu, aber schon große Medien: nicht automatisch, Hinweis mit Befehl"
: > "$OUT"; ( sp_app_media mastodon-medien pflege ) >> "$OUT" 2>&1; ! sp_b_active mastodon-medien && grep -q "WARN Mastodon: Medien liegen lokal – auf die Storage Box: ghostnode speicher bereich an mastodon-medien" "$OUT"
t $(( $? == 0 )) "🐘 bestehende Einrichtung (ghostnode update): nie still umziehen, nur Hinweis mit dem genauen Befehl"
: > "$OUT"; ( sp_check ) >> "$OUT" 2>&1; grep -q "WARN Mastodon: Medien liegen lokal" "$OUT" && grep -q "WARN Pixelfed: Medien liegen lokal – auf die Storage Box: ghostnode speicher bereich an pixelfed-medien" "$OUT"
t $(( $? == 0 )) "🗄 ghostnode check warnt: App da, Zusatzspeicher an, Bereich aus"
printf "MSTDN_MEDIEN='lokal'\n" > "$MSTDN_CONF"; printf "PXF_MEDIEN='lokal'\n" > "$PXF_CONF"
: > "$OUT"; ( sp_check; sp_app_media mastodon-medien neu ) >> "$OUT" 2>&1; ! grep -q "Medien liegen lokal" "$OUT" && grep -q 'Medien bleiben lokal (--medien=lokal)' "$OUT" && ! sp_b_active mastodon-medien
t $(( $? == 0 )) "🗄 --medien=lokal: kein Umzug, keine Warnung"
printf "MSTDN_MEDIEN='box'\n" > "$MSTDN_CONF"; printf "PXF_MEDIEN='box'\n" > "$PXF_CONF"
exec 7>"$SP_LOCK"; flock -n 7; : > "$OUT"; ( sp_app_media mastodon-medien neu ) >> "$OUT" 2>&1; exec 7>&-
! sp_b_active mastodon-medien && grep -q 'läuft schon ein Zusatzspeicher-Auftrag' "$OUT"; t $(( $? == 0 )) "🗄 anderer Auftrag läuft: lokal + Hinweis (kein Warten, kein Abbruch)"
sed -i "\\|^$SP_MNT\$|d" "$MOCK_MOUNTS"; : > "$OUT"; ( sp_app_media mastodon-medien neu ) >> "$OUT" 2>&1; rc=$?
[ "$rc" = 0 ] && ! sp_b_active mastodon-medien && grep -q 'WARN Mastodon: Medien liegen lokal – Zusatzspeicher ist nicht eingehängt' "$OUT"; t $(( $? == 0 )) "🗄 Box nicht eingehängt: Einrichtung läuft lokal weiter, klarer Hinweis"
( sp_watch ) >/dev/null 2>&1
( SP_CONF=$T/nicht-da.conf; sp_media_hint pixelfed-medien ) | grep -q 'Medien liegen lokal – Storage Box einrichten: ghostnode speicher einrichten .*dann ghostnode speicher bereich an pixelfed-medien'
t $(( $? == 0 )) "🗄 ohne Zusatzspeicher: Hinweis „Storage Box einrichten … dann bereich an“"
MOCK_PROBE_FAIL=1; export MOCK_PROBE_FAIL; : > "$OUT"; ( sp_app_media mastodon-medien neu ) >> "$OUT" 2>&1; rc=$?; unset MOCK_PROBE_FAIL
[ "$rc" = 0 ] && ! sp_b_active mastodon-medien && [ -f "$SP_P_MASTODON/a.png" ] && grep -q 'NICHT auf die Storage Box gebracht' "$OUT"; t $(( $? == 0 )) "🗄 Umzug scheitert (Probe): lokal, nichts verloren, Einrichtung läuft weiter"
# Pixelfed neu: Einrichtung hat Pixelfed schon in Wartung → Umzug lässt sie stehen (die Einrichtung hebt sie am Ende auf)
: > "$PXF_DIR/storage/framework/down"; : > "$OUT"; ( sp_app_media pixelfed-medien neu ) >> "$OUT" 2>&1
sp_b_active pixelfed-medien && [ -f "$PXF_DIR/storage/framework/down" ] && [ ! -f "$PXF_HOME/speicher-wartung" ]; t $(( $? == 0 )) "📸 neu: Medien auf der Box, Wartung der Einrichtung bleibt bis pxf_bringup $(dbg 2)"
rm -f "$PXF_DIR/storage/framework/down"; run bereich aus pixelfed-medien --ja; t $(( $? == 0 )) "📸 zurück $(dbg 2)"
# statische Reihenfolge in den Einrichtungen
root_src | awk '/^mstdn_install\(\) /{on=1} on && /^    mstdn_files$/{f=NR} on && /mstdn_media_default "\$medien_neu"/{m=NR} on && /mstdn_db; fi/{d=NR} on && /^    mstdn_unit$/{u=NR} on && /^}/{on=0} END{exit !(f && m && d && u && f < m && m < d && m < u)}'
t $(( $? == 0 )) "🐘 mstdn_install: Medien auf die Box nach den Ordnern, vor Datenbank und erstem Start (beide Quellen: original + GhostNode-Build)"
root_grep -q '\[ "$fresh" = 1 \] || mstdn_media_default pflege'; t $(( $? == 0 )) "🐘 bestehend: nur Hinweis (pflege)"
# „bereich an alle“: Grund des ersten Fehlers bleibt im Auftrags-Stand (früher überschrieben: „angehalten bei fdroid; fertig: keiner“)
sp_bereich_names an alle; first=${SP_NAMES[0]}
mkdir -p "$T/box/ghostnode-speicher/bereiche/$first"; printf r > "$T/box/ghostnode-speicher/bereiche/$first/rest"
run bereich an alle --ja; t $(( $? != 0 )) "alle an mit Fehler beim ersten Bereich ($first)"
grep -q "^msg=alle Bereiche: angehalten bei $first (Auf der Box liegt schon etwas unter " "$SP_JOB"; t $(( $? == 0 )) "Auftrags-Stand nennt den Grund des Bereichs $(grep '^msg=' "$SP_JOB")"
: > "$OUT"; run status; grep -q "Einzelheiten (auch bei Läufen im Hintergrund): journalctl -u ghostnode-speicher-auftrag" "$OUT"; t $(( $? == 0 )) "status: bei Fehler Hinweis auf das Protokoll des Auftrags"
rm -rf "$T/box/ghostnode-speicher/bereiche/$first"
# Liste bricht nie ab (echter Server 12.12.: nur die fdroid-Zeile, danach nichts): Messung zu langsam, liest stdin, Zustand beschädigt, Wings fehlt
mkdir -p "$T/slow"; printf '#!/bin/bash\ncat > /dev/null\ncase "$*" in *mstdn*) sleep 20 ;; esac\nexec /usr/bin/du "$@"\n' > "$T/slow/du"; chmod +x "$T/slow/du"
printf "SP_B_PATH='kaputt'\n" > "$SP_B_D/pelican-backups.conf"
( PATH="$T/slow:$PATH"; SP_DU_LIST=1; unset SP_P_PELICAN; SP_WINGS_CONF=$T/fehlt.yml; set -Eeuo pipefail; trap 'echo "ERR $LINENO" >&2' ERR; sp_list ) > "$T/liste" 2>"$T/liste.err" < <(printf 'x\ny\n'); rc=$?
rm -f "$SP_B_D/pelican-backups.conf"
[ "$rc" = 0 ] && [ "$(grep -cE '^  (fdroid|mastodon-medien|pelican-backups|pixelfed-medien) ' "$T/liste")" = 4 ] && grep -q '^  Nie ausgelagert:' "$T/liste"; t $(( $? == 0 )) "Liste: alle Bereiche + Schlusszeile, auch unter set -e $(tr '\n' '|' < "$T/liste" | cut -c1-400)"
grep -qE '^  mastodon-medien +lokal +\? ' "$T/liste"; t $(( $? == 0 )) "… zu langsame Messung → Größe „?“"
grep -qE '^  pelican-backups +.*/var/lib/pelican/backups' "$T/liste"; t $(( $? == 0 )) "… Wings-Konfiguration fehlt → Vorgabe-Pfad"

run aus; t $(( $? == 0 )) "speicher aus (ohne ausgelagerte Bereiche)"
! grep -qxF "$SP_MNT" "$MOCK_MOUNTS" && grep -q "^SP_ON='0'" "$SP_CONF"; t $(( $? == 0 )) "… ausgehängt, Einstellungen bleiben"

# ---- Fortschritt im Auftrags-Stand (Phase, %, Tempo, Restzeit) → speicher.json → status
SP_RLOG=$T/rlog; : > "$SP_RLOG"
printf '%s\n' "2026/12/08 10:00:00 NOTICE:   12.345 GiB / 122.000 GiB, 10%, 19.876 MiB/s, ETA 1h34m5s" "2026/12/08 10:00:01 ERROR : x.png: Failed to copy" | sp_progress_read "$SP_RLOG" vorab "Vorab-Kopie mastodon-medien"
grep -qx 'state=läuft' "$SP_JOB" && grep -qx 'phase=vorab' "$SP_JOB" && grep -qx 'pct=10' "$SP_JOB" && grep -qx 'done=12.345 GiB' "$SP_JOB" && grep -qx 'total=122.000 GiB' "$SP_JOB" && grep -qx 'speed=19.876 MiB/s' "$SP_JOB" && grep -qx 'eta=1h34m5s' "$SP_JOB"
t $(( $? == 0 )) "Fortschritt: Phase, Prozent, übertragen/gesamt, Tempo, Restzeit im Auftrags-Stand $(tr '\n' ' ' < "$SP_JOB")"
grep -q 'Failed to copy' "$SP_RLOG" && ! grep -q 'ETA' "$SP_RLOG"; t $(( $? == 0 )) "… Fehlerzeilen ins Protokoll, Fortschritt nicht"
printf '%s\n' "2026/12/08 10:00:00 NOTICE:        0 B / 0 B, -, 0 B/s, ETA -" | sp_progress_read "$SP_RLOG" vorab "x"; grep -qx 'pct=' "$SP_JOB" && grep -qx 'eta=-' "$SP_JOB"; t $(( $? == 0 )) "… Gesamtgröße noch unbekannt („-“)"
printf '%s\n' "2026/12/08 10:00:00 NOTICE:   1.5 GiB / 3 GiB, 50%, 2 MiB/s, ETA 12m" | sp_progress_read "$SP_RLOG" abgleich "letzter Abgleich"
sp_status_write
python3 -c 'import json,sys; j=json.load(open(sys.argv[1]))["job"]; assert j["state"]=="läuft" and j["phase"]=="abgleich" and j["pct"]==50 and j["speed"]=="2 MiB/s" and j["eta"]=="12m" and j["done"]=="1.5 GiB" and j["total"]=="3 GiB", j' "$SP_STATUS" 2>"$T/je"; t $(( $? == 0 )) "status.json: job mit Fortschritt $(head -c 200 "$T/je")"
: > "$OUT"; run status; grep -q 'Phase:    letzter Abgleich (Dienste angehalten) · 50 % · 1.5 GiB von 3 GiB · 2 MiB/s · noch 12m' "$OUT"; t $(( $? == 0 )) "speicher status zeigt die Phase $(grep -m1 Phase "$OUT")"
sp_job läuft 'böse"\x=y' 'vorab"' '50; rm' 'a=b'; ! grep -q '"' "$SP_JOB" && grep -qx 'pct=50;' "$SP_JOB" && [ "$(grep -c '=' "$SP_JOB")" = 9 ]; t $(( $? == 0 )) "Auftrags-Stand: keine Anführungszeichen/Gleichheitszeichen aus Werten"
# gleichzeitige Schreiber (Auftrag, Wächter, status): eigene Temp-Datei je Lauf + rename – nie „chmod: cannot access …tmp“
! grep -qF '$SP_STATUS.tmp' "$RSRC" && ! grep -qF '$SP_JOB.tmp' "$RSRC"; t $(( $? == 0 )) "keine feste Temp-Datei für speicher.json/Auftrag"
: > "$T/race.err"
for i in $(seq 1 12); do ( sp_status_write 2>>"$T/race.err" ) & ( sp_job läuft "lauf $i" vorab "$i" 2>>"$T/race.err" ) & done; wait
[ ! -s "$T/race.err" ] && python3 -c 'import json,sys; json.load(open(sys.argv[1]))' "$SP_STATUS" && [ -z "$(find "$(dirname "$SP_STATUS")" -name '.speicher.*')" ]; t $(( $? == 0 )) "12 gleichzeitige Schreiber: keine Fehler, gültiges JSON, keine Temp-Reste $(head -c 200 "$T/race.err")"
mkdir -p "$T/pq/a"; printf 1 > "$T/pq/a/f"; rm -f "$T/syncs"; : > "$MOCK_LOG"
( SP_PRE_REPEAT=-1; sp_precopy "$T/pq/a" "$T/pq/b" test ) >/dev/null 2>&1; t $(( $? == 0 )) "Vorab-Kopie: langer erster Durchlauf"
is "$(grep -c "^rclone sync $T/pq/a $T/pq/b " "$MOCK_LOG")" "2" "… zweiter Durchlauf holt Änderungen nach (kürzerer Stillstand)"
sp_job ok "Bereich test fertig"

# ---- Agent: Aufträge + Status
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
printf '{"configured":true,"time":5,"on":true,"host":"u1-sub2.your-storagebox.de","user":"u1-sub2","port":23,"dir":"gn","cache":"writes","mounted":true,"total":100,"used":10,"free":90,"warn_pct":90,"bereiche":[{"name":"fdroid","label":"x","path":"/var/www/ghostnode/fdroid","installed":true,"active":true,"mounted":false,"size":5,"since":3},{"name":"../böse","label":"y"}],"job":{"time":4,"state":"läuft","msg":"Vorab-Kopie","phase":"vorab","pct":42,"done":"1.5 GiB","total":"3 GiB","speed":"20 MiB/s","eta":"1h2m3s"},"key":"GEHEIM"}' > "$T/sp.json"
printf '{"configured":true,"bereiche":[],"job":{"state":"ok","phase":"x;rm","pct":500,"done":"<b>","speed":"9","eta":"1 h"}}' > "$T/sp2.json"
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
a.SPEICHER_JSON = T + '/sp2.json'; print('INFO2 ' + json.dumps(a.speicher_info()['job'], sort_keys=True))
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
python3 -c 'import json,sys; j=json.loads(sys.argv[1]); assert j["on"] and j["used"]==10 and [b["name"] for b in j["bereiche"]]==["fdroid"] and j["job"]["state"]=="läuft" and "key" not in j' "$I" 2>/dev/null; t $(( $? == 0 )) "Agent: speicher_info nur bekannte Felder, Namen geprüft"
python3 -c 'import json,sys; j=json.loads(sys.argv[1])["job"]; assert (j["phase"],j["pct"],j["done"],j["total"],j["speed"],j["eta"])==("vorab",42,"1.5 GiB","3 GiB","20 MiB/s","1h2m3s"), j' "$I" 2>/dev/null; t $(( $? == 0 )) "Agent: Fortschritt des Umzugs weitergereicht"
I2=$(sed -n 's/^INFO2 //p' "$T/agent_sp.log")
python3 -c 'import json,sys; j=json.loads(sys.argv[1]); assert j["phase"]=="" and j["pct"] is None and j["done"]=="" and j["speed"]=="" and j["eta"]=="", j' "$I2" 2>/dev/null; t $(( $? == 0 )) "Agent: Fortschritt geprüft (Phase/Prozent/Texte) $I2"
grep -q '^NONE None$' "$T/agent_sp.log"; t $(( $? == 0 )) "Agent: ohne Datei kein Eintrag"
root_grep -q "if sp: out\['speicher'\] = sp"; t $(( $? == 0 )) "Agent: status.json bekommt „speicher“"

# ---- entfernen
run entfernen; t $(( $? != 0 )) "entfernen ohne Terminal und ohne --ja: abgelehnt"
run entfernen --ja; t $(( $? == 0 )) "entfernen --ja"
[ ! -e "$SP_KEY" ] && [ ! -e "$SP_RCONF" ] && [ ! -e "$SP_CONF" ] && ls "$SP_CONF".entfernt-* >/dev/null 2>&1 && [ -f "$T/box/ghostnode-speicher/.ghostnode-speicher-id" ]; t $(( $? == 0 )) "… Schlüssel/Zugang weg, Einstellungen umbenannt, Daten auf der Box bleiben"
! grep -q "PRIVATSCHLUESSEL" "$OUT"; t $(( $? == 0 )) "nie der private Schlüssel in der Ausgabe"

echo "speicher_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
