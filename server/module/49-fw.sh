# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-fw: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-fw (9.8: Firewall im Admin-Bereich + Pelican-Ports automatisch – Tests lösen diesen Block heraus: tools/tests/fw_root_test.sh)
# Eigene Umsetzung (gelesen zur Orientierung: ufw(8) „show added“/„delete“, iptables-extensions(8) conntrack --ctorigdstport + comment,
# Docker-Doku „Packet filtering and firewalls“ zur Kette DOCKER-USER). Regeln stehen in $FW_RULES (0644 root), eine je Zeile:
#   PROTO(tcp|udp|both) PORT|VON-BIS QUELLE(any|Netz) HERKUNFT(manual|pelican:<id>) KOMMENTAR
# Angewendet auf ZWEI Ebenen, jeweils Soll ↔ Ist (fehlende dazu, eigene nicht mehr gewollte weg, fremde Regeln nie anfassen):
#   ufw     „ufw allow …“ mit Kommentar „gn-fw:<schlüssel> …“ – nur Regeln mit dieser Markierung werden je entfernt
#   Docker  eigene Kette GN-FW (iptables + ip6tables), aus DOCKER-USER vor dem DROP angesprungen (ghostnode-docker-fw): Spielserver-
#           Ports (Pelican/Wings) laufen per DNAT an ufw vorbei, deshalb dort zusätzlich ACCEPT über --ctorigdstport
# Geschützte Ports (SSH, 80, 443, Mail, TURN, FTPS, Wings, eigener Mumble) lassen sich hierüber weder öffnen noch schließen.
FW_RULES=${FW_RULES:-/etc/ghostnode/firewall.rules}
FW_CONF=${FW_CONF:-/etc/ghostnode/firewall.conf}
FW_STATE=${FW_STATE:-/var/lib/ghostnode/firewall.json}
FW_HASH=${FW_HASH:-/var/lib/ghostnode/firewall-pelican.hash}
FW_LOCK=${FW_LOCK:-/run/ghostnode-fw.lock}
FW_DOCKER_RESTORE=${FW_DOCKER_RESTORE:-/usr/local/sbin/ghostnode-fw-docker}
FW_DOCKER_FW=${FW_DOCKER_FW:-/usr/local/sbin/ghostnode-docker-fw}
FW_CHAIN=GN-FW
FW_MAX_RANGE=1000      # höchstens so viele Ports je Bereich
FW_MAX_RULES=500       # höchstens so viele Regeln in der Datei (Rest wird ignoriert)
FW_MAX_SPECS=6         # höchstens so viele Ports/Bereiche in einem Auftrag (z. B. Satisfactory: 3)

fw_port_norm() {   # fw_port_norm PORT|VON-BIS → „P“ bzw. „A-B“ (1–65535, A<B, höchstens FW_MAX_RANGE Ports); sonst Rückgabe 1
    local a b
    if [[ "$1" =~ ^([1-9][0-9]{0,4})$ ]]; then
        a=${BASH_REMATCH[1]}; (( a <= 65535 )) || return 1; echo "$a"; return 0
    fi
    [[ "$1" =~ ^([1-9][0-9]{0,4})[-:]([1-9][0-9]{0,4})$ ]] || return 1
    a=${BASH_REMATCH[1]}; b=${BASH_REMATCH[2]}
    (( b <= 65535 && a < b && b - a + 1 <= FW_MAX_RANGE )) || return 1
    echo "$a-$b"
}
fw_proto_norm() {   # tcp|udp|beide → tcp|udp|both
    case "$1" in tcp|TCP) echo tcp ;; udp|UDP) echo udp ;; beide|both|BEIDE|tcp+udp) echo both ;; *) return 1 ;; esac
}
fw_src_norm() {   # fw_src_norm QUELLE → „any“ oder geprüftes Netz (IPv4/IPv6; einzelne Adresse ohne /32 bzw. /128); sonst Rückgabe 1
    case "$1" in ''|-|any|alle) echo any; return 0 ;; esac
    [[ "$1" =~ ^[0-9A-Fa-f.:]{2,39}(/[0-9]{1,3})?$ ]] || return 1
    python3 -I -c 'import ipaddress, sys
n = ipaddress.ip_network(sys.argv[1], strict=False)
if n.prefixlen == 0: sys.exit(1)
print(n.network_address if n.prefixlen == n.max_prefixlen else n)' "$1" 2>/dev/null
}
fw_origin_ok() { [ "$1" = manual ] || [[ "$1" =~ ^pelican:([0-9]{1,10}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$ ]]; }
fw_comment_clean() {   # nur [A-Za-z0-9 äöüÄÖÜß._:()-], Leerraum zusammengefasst, höchstens 60 Bytes (abgeschnittene Umlaute fallen weg)
    local keep='s/(ä|ö|ü|Ä|Ö|Ü|ß|[A-Za-z0-9 ._:()-])|./\1/g'
    printf '%s' "$1" | LC_ALL=C tr '\n\r\t' '   ' | LC_ALL=C sed -E "$keep; s/  +/ /g; s/^ //" | LC_ALL=C head -c 60 | LC_ALL=C sed -E "$keep; s/ +\$//"
}
fw_bounds() { case "$1" in *-*) echo "${1%-*} ${1#*-}" ;; *) echo "$1 $1" ;; esac; }
fw_protected() {   # → „PORT|VON-BIS BESCHREIBUNG“ je Zeile (alle Protokolle) – Ports, die das Script selbst öffnet
    if [ -z "${FW_PROT_CACHE:-}" ]; then
        local ssh="" w
        if command -v sshd >/dev/null 2>&1; then ssh=$( { sshd -T 2>/dev/null || true; } | awk '$1=="port"{print $2; exit}'); fi
        [[ "$ssh" =~ ^[1-9][0-9]{0,4}$ ]] || ssh=22
        FW_PROT_CACHE="$ssh SSH"$'\n'"80 HTTP"$'\n'"443 HTTPS (Webseite, Panel)"$'\n'"25 Mail (SMTP)"$'\n'"3478 TURN"$'\n'"5349 TURN-TLS"
        FW_PROT_CACHE+=$'\n'"${TURN_MIN:-49160}-${TURN_MAX:-49400} TURN-Relais"$'\n'"21 FTPS"$'\n'"${FTP_PASV_MIN:-40000}-${FTP_PASV_MAX:-40050} FTPS passiv"
        # Mumble nur, wenn der eigene mumble-server läuft (sonst darf z. B. ein Mumble-Gameserver 64738 bekommen)
        if [ -e "${FW_MUMBLE_UNIT:-/lib/systemd/system/mumble-server.service}" ] || [ -e /etc/init.d/mumble-server ]; then FW_PROT_CACHE+=$'\n'"64738 Mumble"; fi
        # 9.6: Mail-Programme (IMAP/POP3/SMTP mit Anmeldung) – System-Ports, solange „ghostnode mail programme“ an ist
        local mpc=${MP_CONF:-${CONF_DIR:-/etc/ghostnode}/mailprog.conf} mlc=${MAIL_CONF:-${CONF_DIR:-/etc/ghostnode}/mail.conf}
        if [ -f "$mpc" ] && grep -qx "MP_ON='1'" "$mpc" && [ -f "$mlc" ] && grep -qx "MAIL_ON='1'" "$mlc"; then
            FW_PROT_CACHE+=$'\n'"993 IMAP (Mail-Programme)"$'\n'"995 POP3 (Mail-Programme)"$'\n'"587 SMTP mit Anmeldung (Mail-Programme)"$'\n'"465 SMTP mit Anmeldung, TLS (Mail-Programme)"
        fi
        # 9.6: Mailcow hält die Mail-Ports (ghostnode mailcow umschalten) – System-Ports, über „ghostnode firewall“ weder zu öffnen noch zu schließen
        if grep -qx "MCOW_STAGE='live'" "${MCOW_CONF:-${CONF_DIR:-/etc/ghostnode}/mailcow.conf}" 2>/dev/null; then
            FW_PROT_CACHE+=$'\n'"465 Mail (Mailcow)"$'\n'"587 Mail (Mailcow)"$'\n'"993 Mail (Mailcow)"$'\n'"995 Mail (Mailcow)"$'\n'"4190 Mail-Filter (Mailcow)"
        fi
        # eigene Nameserver (ghostnode dns, Block „gn-dns“): Port 53 gehört Knot
        if grep -qE "^DNS_ROLE='(primaer|sekundaer)'$" "${DNS_CONF:-${CONF_DIR:-/etc/ghostnode}/dns/dns.conf}" 2>/dev/null; then FW_PROT_CACHE+=$'\n'"53 DNS (Knot)"; fi
        for w in "${PEL_WINGS_API:-}" "${WINGS_API:-}"; do [[ "$w" =~ ^[1-9][0-9]{0,4}$ ]] && FW_PROT_CACHE+=$'\n'"$w Wings-API"; done
        for w in "${PEL_WINGS_SFTP:-}" "${WINGS_SFTP:-}"; do [[ "$w" =~ ^[1-9][0-9]{0,4}$ ]] && FW_PROT_CACHE+=$'\n'"$w Wings-SFTP"; done
    fi
    printf '%s\n' "$FW_PROT_CACHE" | awk '!s[$1]++'
}
fw_conflict() {   # fw_conflict PORT|VON-BIS → geschützter Port, der sich überschneidet („22 (SSH)“, Rückgabe 0), sonst Rückgabe 1
    local a b c d p l
    read -r a b <<<"$(fw_bounds "$1")"
    while read -r p l; do
        [ -n "$p" ] || continue
        read -r c d <<<"$(fw_bounds "$p")"
        if (( a <= d && c <= b )); then echo "$p ($l)"; return 0; fi
    done < <(fw_protected)
    return 1
}
fw_rules_read() {   # gültige Zeilen aus $FW_RULES, normalisiert („PROTO PORT QUELLE HERKUNFT [KOMMENTAR]“); ungültige → Warnung
    [ -f "$FW_RULES" ] || return 0
    local proto port src origin comment n=0
    while read -r proto port src origin comment || [ -n "$proto" ]; do
        case "$proto" in ''|'#'*) continue ;; esac
        if ! proto=$(fw_proto_norm "$proto") || ! port=$(fw_port_norm "$port") || ! src=$(fw_src_norm "$src") || ! fw_origin_ok "$origin"; then
            warn "Firewall: ungültige Zeile in $FW_RULES übersprungen" >&2; continue
        fi
        n=$((n + 1))
        if [ "$n" -gt "$FW_MAX_RULES" ]; then warn "Firewall: mehr als $FW_MAX_RULES Regeln – Rest ignoriert" >&2; break; fi
        comment=$(fw_comment_clean "$comment")
        echo "$proto $port $src $origin${comment:+ $comment}"
    done < "$FW_RULES"
}
fw_rules_write() {   # stdin (Regelzeilen) → $FW_RULES atomar (0644 root)
    local tmp="$FW_RULES.tmp.$$"
    mkdir -p "$(dirname "$FW_RULES")"
    { echo "# erzeugt von ghostnode-root.sh (ghostnode firewall) – PROTO(tcp|udp|both) PORT|VON-BIS QUELLE(any|Netz) HERKUNFT(manual|pelican:ID) KOMMENTAR"
      awk 'NF' ; } > "$tmp"
    chmod 0644 "$tmp"; chown root:root "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$FW_RULES"
}
fw_entries() {   # Regelzeilen (stdin) → je Protokoll „SCHLÜSSEL PROTO PORT QUELLE KOMMENTAR“ (doppelte und geschützte fallen weg)
    local proto port src origin comment p c
    while read -r proto port src origin comment; do
        [ -n "$proto" ] || continue
        if c=$(fw_conflict "$port"); then warn "Firewall: $port überschneidet den geschützten Port $c – nicht angewendet" >&2; continue; fi
        for p in tcp udp; do
            if [ "$proto" = both ] || [ "$proto" = "$p" ]; then echo "$p,$port,$src $p $port $src ${comment:-$origin}"; fi
        done
    done | awk '!s[$1]++'
}
fw_key_ok() {   # fw_key_ok SCHLÜSSEL → Teile in FW_K (proto port src), nur wenn gültig und schon normalisiert
    local p port src
    IFS=, read -r p port src <<<"$1"
    [[ "$p" =~ ^(tcp|udp)$ ]] && port=$(fw_port_norm "$port") && src=$(fw_src_norm "$src") || return 1
    [ "$1" = "$p,$port,$src" ] || return 1
    FW_K=("$p" "$port" "$src")
}
fw_ufw_spec() {   # fw_ufw_spec PROTO PORT QUELLE → Regel für ufw (ohne „allow“)
    local port=${2/-/:}
    if [ "$3" = any ]; then echo "$port/$1"; else echo "from $3 to any port $port proto $1"; fi
}
fw_ufw_current() {   # → „SCHLÜSSEL<TAB>REGEL“ je allow-Regel aus „ufw show added“ (SCHLÜSSEL leer = fremde Regel)
    local l
    ufw show added 2>/dev/null | sed -n 's/^ufw allow //p' | while IFS= read -r l; do
        printf '%s\t%s\n' "$(printf '%s' "$l" | sed -n "s/.* comment 'gn-fw:\([a-z]*,[0-9-]*,[0-9A-Za-z.:\/]*\)[ '].*/\1/p")" "${l%% comment \'*}"
    done
}
fw_apply_ufw() {   # fw_apply_ufw EINTRÄGE-DATEI – nur Regeln mit Markierung „gn-fw:“ werden entfernt
    FW_UFW=0
    command -v ufw >/dev/null 2>&1 || return 0
    FW_UFW=1
    local cur own foreign key spec p port src cmt rc=0 a
    cur=$(fw_ufw_current)
    own=$(printf '%s\n' "$cur" | awk -F'\t' '$1 != ""{print $1}')
    foreign=$(printf '%s\n' "$cur" | awk -F'\t' '$1 == "" && $2 != ""{print $2}')
    while IFS= read -r key; do
        [ -n "$key" ] || continue
        awk -v k="$key" '$1 == k{f=1} END{exit !f}' "$1" && continue
        if ! fw_key_ok "$key"; then warn "Firewall: unbekannte ufw-Regel gn-fw:$key nicht angefasst"; continue; fi
        if fw_conflict "${FW_K[1]}" >/dev/null; then warn "Firewall: gn-fw:$key liegt auf einem geschützten Port – bleibt"; continue; fi
        read -ra a <<<"$(fw_ufw_spec "${FW_K[@]}")"
        if ufw delete allow "${a[@]}" >/dev/null 2>&1; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: ufw-Regel ${a[*]} ließ sich nicht entfernen"; rc=1; fi
    done <<<"$own"
    while read -r key p port src cmt; do
        [ -n "$key" ] || continue
        grep -qxF -- "$key" <<<"$own" && continue
        spec=$(fw_ufw_spec "$p" "$port" "$src")
        if grep -qxF -- "$spec" <<<"$foreign"; then FW_NOTES+=("ufw: $spec ist schon ohne gn-fw-Markierung freigegeben – bleibt so"); continue; fi
        read -ra a <<<"$spec"
        if ufw allow "${a[@]}" comment "gn-fw:$key $cmt" >/dev/null 2>&1; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: ufw allow $spec fehlgeschlagen"; rc=1; fi
    done < "$1"
    return $rc
}
fw_docker_families() {   # iptables/ip6tables mit vorhandener Kette DOCKER-USER (Docker läuft)
    local f
    for f in iptables ip6tables; do
        if command -v "$f" >/dev/null 2>&1 && "$f" -n -L DOCKER-USER >/dev/null 2>&1; then echo "$f"; fi
    done
    return 0
}
fw_fam_match() {   # fw_fam_match iptables|ip6tables QUELLE → passt die Quelle zur Adressfamilie?
    [ "$2" = any ] && return 0
    case "$1" in iptables) [[ "$2" != *:* ]] ;; *) [[ "$2" == *:* ]] ;; esac
}
fw_docker_rule() {   # fw_docker_rule PROTO PORT QUELLE SCHLÜSSEL KOMMENTAR → Argumente in FW_A (ohne „-A KETTE“)
    FW_A=()
    [ "$3" = any ] || FW_A+=(-s "$3")
    FW_A+=(-p "$1" -m conntrack --ctorigdstport "${2/-/:}" -m comment --comment "gn-fw:$4 $5" -j ACCEPT)
}
fw_docker_current() {   # fw_docker_current FAMILIE → „NUMMER SCHLÜSSEL“ je eigener Regel in GN-FW (Nummer wie bei „-D KETTE NUMMER“)
    "$1" -S "$FW_CHAIN" 2>/dev/null | awk '/^-A /{n++; if (match($0, /gn-fw:[a-z]+,[0-9-]+,[0-9A-Za-z.:\/]+/)) print n, substr($0, RSTART + 6, RLENGTH - 6)}'
}
fw_docker_jump() {   # Sprung DOCKER-USER → GN-FW: steht im erzeugten Script ghostnode-docker-fw; ältere Scripts werden neu erzeugt
    if [ -f "$FW_DOCKER_FW" ] && grep -q -- "-j $FW_CHAIN" "$FW_DOCKER_FW"; then
        iptables -S DOCKER-USER 2>/dev/null | grep -- "-j $FW_CHAIN" >/dev/null && return 0
        "$FW_DOCKER_FW" >/dev/null 2>&1 && return 0
        return 1
    fi
    if [ -f "$FW_DOCKER_FW" ] && declare -F setup_docker_fw >/dev/null; then setup_docker_fw >/dev/null 2>&1 && return 0; fi
    return 1
}
fw_apply_docker() {   # fw_apply_docker EINTRÄGE-DATEI – nur die eigene Kette GN-FW wird verändert
    local fams f n key p port src cmt rc=0 cur seen dels
    fams=$(fw_docker_families)
    FW_DOCKER=0; FW_JUMP=0
    [ -n "$fams" ] || return 0
    FW_DOCKER=1
    for f in $fams; do
        "$f" -N "$FW_CHAIN" >/dev/null 2>&1 || true
        cur=$(fw_docker_current "$f"); seen=" "; dels=""
        while read -r n key; do
            [ -n "$key" ] || continue
            if [[ "$seen" == *" $key "* ]] || ! awk -v k="$key" '$1 == k{f=1} END{exit !f}' "$1" || ! fw_fam_match "$f" "${key##*,}"; then dels+="$n "; else seen+="$key "; fi
        done <<<"$cur"
        # shellcheck disable=SC2086   # Nummern, absichtlich getrennt
        for n in $(printf '%s\n' $dels | sort -rn); do   # von hinten löschen, damit die Nummern stimmen
            if "$f" -D "$FW_CHAIN" "$n"; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: $f -D $FW_CHAIN $n fehlgeschlagen"; rc=1; fi
        done
        while read -r key p port src cmt; do
            [ -n "$key" ] || continue
            fw_fam_match "$f" "$src" || continue
            [[ "$seen" == *" $key "* ]] && continue
            fw_docker_rule "$p" "$port" "$src" "$key" "$cmt"
            if "$f" -A "$FW_CHAIN" "${FW_A[@]}"; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: $f -A $FW_CHAIN ($key) fehlgeschlagen"; rc=1; fi
        done < "$1"
    done
    if fw_docker_jump; then FW_JUMP=1; else warn "Firewall: Sprung DOCKER-USER → $FW_CHAIN fehlt – einrichten mit: ghostnode update --only=fw"; fi
    return $rc
}
fw_docker_restore_write() {   # fw_docker_restore_write EINTRÄGE-DATEI → $FW_DOCKER_RESTORE (stellt GN-FW nach einem Neustart wieder her)
    local f key p port src cmt tmp="$FW_DOCKER_RESTORE.tmp.$$"
    {
        echo "#!/bin/sh"
        echo "# erzeugt von ghostnode-root.sh (ghostnode firewall) – Kette $FW_CHAIN aus $FW_RULES; aufgerufen von ghostnode-docker-fw"
        for f in iptables ip6tables; do
            echo "if command -v $f >/dev/null 2>&1 && $f -n -L DOCKER-USER >/dev/null 2>&1; then"
            echo "    $f -N $FW_CHAIN 2>/dev/null || true"
            echo "    $f -F $FW_CHAIN"
            while read -r key p port src cmt; do
                [ -n "$key" ] && fw_fam_match "$f" "$src" || continue
                fw_docker_rule "$p" "$port" "$src" "$key" "$cmt"
                printf '    %s -A %s' "$f" "$FW_CHAIN"; printf " '%s'" "${FW_A[@]}"; echo
            done < "$1"
            echo "fi"
        done
    } > "$tmp"
    chmod 0700 "$tmp"; mv -f "$tmp" "$FW_DOCKER_RESTORE"
}
fw_conf_get() {   # FW_PELICAN aus $FW_CONF (wird nicht ausgeführt – nur 0/1)
    FW_PELICAN=""
    if [ -f "$FW_CONF" ]; then FW_PELICAN=$(sed -n "s/^FW_PELICAN='\([01]\)'\$/\1/p" "$FW_CONF" | tail -n 1); fi
    return 0
}
fw_pel_installed() { declare -F pel_installed >/dev/null && pel_installed; }
fw_pelican_on() {   # Automatik an? Standard: an, sobald Pelican eingerichtet ist
    fw_pel_installed || return 1
    fw_conf_get; [ "$FW_PELICAN" != 0 ]
}
fw_pelican_allocs() {   # nur lesend: Zuweisungen mit Server → „SERVER-ID PORT NAME“ (geprüft); Rückgabe 1 = Abfrage fehlgeschlagen
    local db pfx q out id port name
    db=$(pel_env_get DB_DATABASE | tr -d "\"' "); pfx=$(pel_env_get DB_PREFIX | tr -d "\"' ")
    [[ "$pfx" =~ ^[A-Za-z0-9_]{0,20}$ ]] || return 1
    q="SELECT a.server_id, a.port, s.name FROM ${pfx}allocations a JOIN ${pfx}servers s ON s.id = a.server_id WHERE a.server_id IS NOT NULL ORDER BY a.server_id, a.port"
    if [ "${PEL_DB:-mariadb}" = sqlite ]; then
        out=$(sqlite3 -readonly -batch -noheader -separator "$(printf '\t')" "$PEL_DIR/database/database.sqlite" "$q" 2>/dev/null) || return 1
    else
        db=${db:-$PEL_DB_NAME}
        [[ "$db" =~ ^[A-Za-z0-9_]{1,64}$ ]] || return 1
        out=$(mysql --protocol=socket -uroot -N -B -D "$db" -e "$q" 2>/dev/null) || return 1
    fi
    while IFS=$'\t' read -r id port name; do
        [[ "$id" =~ ^[1-9][0-9]{0,9}$ ]] && [[ "$port" =~ ^[1-9][0-9]{0,4}$ ]] && (( port <= 65535 )) || continue
        name=$(fw_comment_clean "$name"); name=${name:0:40}
        echo "$id $port ${name:-Server $id}"
    done <<<"$out"
}
fw_pelican_sync() {   # fw_pelican_sync [force] → 0 Regeldatei neu geschrieben, 2 unverändert (Hash), 1 Fehler (Regeln bleiben, wie sie sind)
    local on=0 allocs="" hash old="" id port name
    FW_PEL_HASH_NEW=""
    if fw_pelican_on; then
        on=1
        allocs=$(fw_pelican_allocs) || { warn "Firewall: Pelican-Datenbank nicht lesbar – Pelican-Ports bleiben unverändert"; return 1; }
    fi
    hash=$(printf '%s\n%s\n' "$on" "$allocs" | sha256sum | cut -c1-64)
    if [ -f "$FW_HASH" ]; then old=$(head -c 64 "$FW_HASH"); fi
    FW_PEL_HASH_NEW=$hash
    if [ "${1:-}" != force ] && [ "$hash" = "$old" ]; then return 2; fi
    {
        fw_rules_read | awk '$4 == "manual"'
        if [ "$on" = 1 ]; then
            while read -r id port name; do [ -n "$id" ] && echo "both $port any pelican:$id Pelican: $name"; done <<<"$allocs" | head -n "$FW_MAX_RULES"
        fi
    } | fw_rules_write
    return 0
}
fw_hash_save() { [ -n "${FW_PEL_HASH_NEW:-}" ] || return 0; mkdir -p "$(dirname "$FW_HASH")"; printf '%s\n' "$FW_PEL_HASH_NEW" > "$FW_HASH"; }
fw_json_list() {   # fw_json_list rules|protected → JSON-Liste (alle Werte vorher geprüft – nur erlaubte Zeichen, keine Anführungszeichen)
    local proto port src origin comment label
    if [ "$1" = rules ]; then
        fw_rules_read 2>/dev/null | while read -r proto port src origin comment; do
            printf '{"proto":"%s","port":"%s","src":"%s","origin":"%s","comment":"%s"}\n' "$proto" "$port" "$src" "$origin" "$comment"
        done | paste -sd, -
    else
        fw_protected | while read -r port label; do printf '{"port":"%s","label":"%s"}\n' "$port" "$label"; done | paste -sd, -
    fi
}
fw_state_write() {   # Stand für den Agent (Admin → Server → 🧱 Firewall) – keine Geheimnisse
    local b=false d=false j=false pi=false u=null n notes=""
    fw_pelican_on && b=true; fw_pel_installed && pi=true
    [ "${FW_DOCKER:-0}" = 1 ] && d=true; [ "${FW_JUMP:-0}" = 1 ] && j=true
    [ "${FW_UFW:-}" = 1 ] && u=true; [ "${FW_UFW:-}" = 0 ] && u=false
    for n in "${FW_NOTES[@]}"; do n=$(printf '%s' "$n" | LC_ALL=C tr -cd 'A-Za-z0-9 ._:()/,-' | head -c 200); notes+="${notes:+,}\"$n\""; done
    mkdir -p "$(dirname "$FW_STATE")"
    printf '{"rules":[%s],"protected":[%s],"pelican_auto":%s,"pelican":%s,"ufw":%s,"docker":%s,"jump":%s,"ok":%s,"changes":%s,"notes":[%s],"last_sync":%s}\n' \
        "$(fw_json_list rules)" "$(fw_json_list protected)" "$b" "$pi" "$u" "$d" "$j" "$([ "${FW_LAST_RC:-0}" = 0 ] && echo true || echo false)" \
        "${FW_CHANGES:-0}" "$notes" "$(date +%s)" > "$FW_STATE.tmp"
    chown root:"${APP_USER:-root}" "$FW_STATE.tmp" 2>/dev/null || true; chmod 640 "$FW_STATE.tmp"; mv -f "$FW_STATE.tmp" "$FW_STATE"
}
fw_apply() {   # Soll (Regeldatei) → ufw + Docker-Kette, Stand schreiben; Rückgabe 1 bei Fehlern
    local ent rc=0
    FW_CHANGES=0; FW_NOTES=()
    fw_protected >/dev/null   # einmal ermitteln (sshd -T), dann aus dem Zwischenspeicher
    ent=$(mktemp)
    fw_rules_read | fw_entries > "$ent"
    fw_apply_ufw "$ent" || rc=1
    fw_apply_docker "$ent" || rc=1
    if command -v iptables >/dev/null 2>&1; then fw_docker_restore_write "$ent" || rc=1; fi
    rm -f "$ent"
    FW_LAST_RC=$rc; fw_state_write
    return $rc
}
fw_lock() {   # fw_lock [warten] – ein Lauf zur Zeit (Agent, Webseite, Terminal)
    exec 9>"$FW_LOCK"
    if [ "${1:-}" = warten ]; then flock -w 120 9; else flock -n 9; fi
}
fw_sync() {   # alles abgleichen (update, „firewall sync“): Pelican neu lesen (ohne Hash-Abkürzung), dann anwenden
    local rc=0
    fw_lock warten || { warn "Firewall: ein anderer Lauf hängt (Sperre $FW_LOCK)"; return 1; }
    fw_pelican_sync force || rc=$?
    if [ "$rc" = 1 ]; then FW_PEL_HASH_NEW=""; fi
    if fw_apply; then fw_hash_save; return 0; fi
    return 1
}
fw_tick() {   # vom Agent jede Minute (im Hintergrund): nur anwenden, wenn sich die Pelican-Zuweisungen geändert haben
    local rc=0
    fw_lock || return 0
    fw_pelican_on || [ -f "$FW_HASH" ] || return 0
    fw_pelican_sync || rc=$?
    case $rc in
        0) if fw_apply; then fw_hash_save; fi ;;
        2) if [ -n "$(fw_docker_families)" ] && ! iptables -n -L "$FW_CHAIN" >/dev/null 2>&1; then fw_apply || true; fi ;;
        *) return 1 ;;
    esac
    return 0
}
fw_parse_specs() {   # fw_parse_specs LISTE [PROTO] → „PROTO PORT“ je Zeile; LISTE = „25565“ oder „7777/udp,15000/udp“
    local s port proto parts n=0
    IFS=', ' read -ra parts <<<"$1"
    for s in "${parts[@]}"; do
        [ -n "$s" ] || continue
        n=$((n + 1)); [ "$n" -le "$FW_MAX_SPECS" ] || { echo "höchstens $FW_MAX_SPECS Ports/Bereiche auf einmal" >&2; return 1; }
        if [[ "$s" == */* ]]; then proto=${s#*/}; s=${s%%/*}; else proto=${2:-}; fi
        port=$(fw_port_norm "$s") || { echo "ungültiger Port/Bereich: ${s:0:20} (1–65535, VON<BIS, höchstens $FW_MAX_RANGE Ports)" >&2; return 1; }
        proto=$(fw_proto_norm "$proto") || { echo "Protokoll fehlt oder ungültig (tcp|udp|beide)" >&2; return 1; }
        echo "$proto $port"
    done
    [ "$n" -gt 0 ] || { echo "kein Port angegeben" >&2; return 1; }
}
fw_open() {   # fw_open LISTE PROTO QUELLE KOMMENTAR → neue manuelle Regel(n); geschützte Ports und ungültige Angaben werden abgelehnt
    local specs src cmt proto port c new="" have
    specs=$(fw_parse_specs "$1" "$2") || return 1
    src=$(fw_src_norm "$3") || { echo "ungültige Quelle: ${3:0:45} (IPv4/IPv6-Adresse oder Netz, z. B. 203.0.113.0/24)" >&2; return 1; }
    cmt=$(fw_comment_clean "$4")
    while read -r proto port; do
        if c=$(fw_conflict "$port"); then echo "abgelehnt: $port überschneidet den geschützten Port $c" >&2; return 1; fi
    done <<<"$specs"
    have=$(fw_rules_read)
    while read -r proto port; do
        if awk -v p="$proto" -v o="$port" -v s="$src" '$2 == o && $3 == s && $4 == "manual" && ($1 == p || $1 == "both"){f=1} END{exit !f}' <<<"$have"; then
            echo "  schon freigegeben: $port/$proto"; continue
        fi
        new+="$proto $port $src manual${cmt:+ $cmt}"$'\n'
        echo "  + $port/$proto$([ "$src" = any ] || echo " von $src")${cmt:+ ($cmt)}"
    done <<<"$specs"
    [ -n "$new" ] || return 0
    printf '%s\n%s' "$have" "$new" | fw_rules_write
}
fw_close() {   # fw_close PORT PROTO [QUELLE] → manuelle Regeln entfernen (both − tcp → udp bleibt); Pelican-Regeln nur über die Automatik
    local port proto src="" c have out
    port=$(fw_port_norm "$1") || { echo "ungültiger Port/Bereich: ${1:0:20}" >&2; return 1; }
    proto=$(fw_proto_norm "$2") || { echo "Protokoll fehlt oder ungültig (tcp|udp|beide)" >&2; return 1; }
    if [ -n "${3:-}" ]; then src=$(fw_src_norm "$3") || { echo "ungültige Quelle" >&2; return 1; }; fi
    if c=$(fw_conflict "$port"); then echo "abgelehnt: $port ist geschützt ($c) und wird hier nie geschlossen" >&2; return 1; fi
    have=$(fw_rules_read)
    out=$(awk -v o="$port" -v p="$proto" -v s="$src" '
        NF && $2 == o && $4 == "manual" && (s == "" || $3 == s) {
            if (p == "both" || $1 == p) { n++; next }
            if ($1 == "both") { $1 = (p == "tcp" ? "udp" : "tcp"); n++ }
        }
        NF { print } END { print "#N " n + 0 }' <<<"$have")
    if [ "$(tail -n 1 <<<"$out")" = "#N 0" ]; then
        if awk -v o="$port" '$2 == o && $4 ~ /^pelican:/{f=1} END{exit !f}' <<<"$have"; then echo "Port $port wird automatisch von Pelican verwaltet (ausschalten: ghostnode firewall pelican aus)" >&2
        else echo "keine passende manuelle Regel für $port/$proto" >&2; fi
        return 1
    fi
    sed '$d' <<<"$out" | fw_rules_write
    echo "  − $port/$proto$([ -z "$src" ] || [ "$src" = any ] || echo " von $src")"
}
fw_status() {
    local proto port src origin comment u="nicht installiert" d="keine Kette DOCKER-USER (kein Docker)"
    if command -v ufw >/dev/null 2>&1; then u=$(ufw status 2>/dev/null | sed -n '1{s/^Status: //;p}' || true); fi   # alles lesen: „head“ schlösse die Leitung und ufw bräche ab und zu ab
    if [ -n "$(fw_docker_families)" ]; then
        d="DOCKER-USER → $FW_CHAIN $(grep -q -- "-j $FW_CHAIN" <<<"$(iptables -S DOCKER-USER 2>/dev/null)" && echo aktiv || echo 'fehlt (ghostnode update --only=fw)')"
    fi
    echo "${c_b:-}🧱 Firewall${c_0:-}   ufw: ${u:-?} · Docker: $d"
    echo "  Pelican-Automatik: $(if fw_pelican_on; then echo an; elif fw_pel_installed; then echo aus; else echo '– (Pelican nicht eingerichtet)'; fi)"
    echo "  Freigegeben ($FW_RULES):"
    fw_rules_read | while read -r proto port src origin comment; do
        printf '    %-11s %-5s %-20s %-16s %s\n' "$port" "$proto" "$([ "$src" = any ] && echo alle || echo "$src")" "$origin" "$comment"
    done
    echo "  Geschützt (nie über diesen Befehl): $(fw_protected | awk '{print $1}' | paste -sd' ' -)"
}
cmd_firewall() {   # ghostnode firewall [status|auf …|zu …|sync|tick|pelican [an|aus]]
    local sub=${ARGS[0]:-status} a src="" cmt="" have_src=0 pos=() rc=0 list proto port rest=()
    for a in "${ARGS[@]:1}"; do
        case "$a" in
            --von=*) src=${a#--von=}; have_src=1 ;;
            --kommentar=*) cmt=${a#--kommentar=} ;;
            --yes|-y|--leise) ;;
            *) pos+=("$a") ;;
        esac
    done
    [ "$(id -u)" = 0 ] || die "Nur als root."
    if fw_pel_installed; then pel_load; fi
    fw_protected >/dev/null
    # 🚨 Lockdown (Modul 75): eigene mangle-Kette vor ufw/Docker – Freigaben werden gespeichert, wirken aber erst nach „lockdown aus“
    if declare -F ld_active >/dev/null && ld_active; then
        case "$sub" in auf|open|allow|status|'') warn "Lockdown ist an: Freigaben wirken erst nach dem Aufheben (ghostnode lockdown aus); bis dahin lässt die Lockdown-Firewall eingehend nur SSH, GhostVPN und die 503-Seite durch." ;; esac
    fi
    case "$sub" in
        status|'') fw_status ;;
        auf|open|allow)
            [ "${#pos[@]}" -ge 1 ] || die "Aufruf: ghostnode firewall auf <port[-port]> <tcp|udp|beide> [kommentar] [--von=CIDR]"
            list=${pos[0]}; proto=""
            if [[ "$list" == */* ]]; then rest=("${pos[@]:1}"); else proto=${pos[1]:-}; rest=("${pos[@]:2}"); fi
            [ -n "$cmt" ] || cmt="${rest[*]}"
            fw_lock warten || die "Firewall: ein anderer Lauf hängt (Sperre $FW_LOCK)."
            fw_open "$list" "$proto" "$src" "$cmt" || die "Firewall: nichts geändert."
            fw_apply || rc=1
            if [ "$rc" = 0 ]; then ok "Firewall angewendet (ufw + Docker-Kette)"; else echo "  ✖ Firewall: nicht alles ließ sich anwenden (siehe oben)"; exit 1; fi ;;
        zu|close|deny)
            port=${pos[0]:-}; proto=${pos[1]:-}
            if [[ "$port" == */* ]]; then proto=${port#*/}; port=${port%%/*}; fi
            [ -n "$port" ] && [ -n "$proto" ] || die "Aufruf: ghostnode firewall zu <port[-port]> <tcp|udp|beide> [--von=CIDR]"
            if [ "$have_src" = 1 ] && [ -z "$src" ]; then src=-; fi   # --von= (leer/-) = nur Regeln ohne Quelle; ohne --von = alle Quellen
            fw_lock warten || die "Firewall: ein anderer Lauf hängt (Sperre $FW_LOCK)."
            fw_close "$port" "$proto" "$src" || die "Firewall: nichts geändert."
            fw_apply || rc=1
            if [ "$rc" = 0 ]; then ok "Firewall angewendet (ufw + Docker-Kette)"; else echo "  ✖ Firewall: nicht alles ließ sich anwenden (siehe oben)"; exit 1; fi ;;
        sync|abgleich) fw_sync || exit 1; ok "Firewall abgeglichen (${FW_CHANGES:-0} Änderungen)" ;;
        tick) fw_tick || exit 1 ;;
        pelican)
            case "${pos[0]:-}" in
                '') echo "Pelican-Ports automatisch freigeben: $(fw_pelican_on && echo an || echo aus)  (ändern: ghostnode firewall pelican an|aus)" ;;
                an|aus)
                    fw_pel_installed || [ "${pos[0]}" = aus ] || die "Pelican ist nicht eingerichtet (ghostnode pelican install)."
                    mkdir -p "$(dirname "$FW_CONF")"
                    printf "# erzeugt von ghostnode-root.sh (ghostnode firewall pelican an|aus)\nFW_PELICAN='%s'\n" "$([ "${pos[0]}" = an ] && echo 1 || echo 0)" > "$FW_CONF.tmp"
                    chmod 0644 "$FW_CONF.tmp"; mv -f "$FW_CONF.tmp" "$FW_CONF"
                    fw_sync || exit 1
                    ok "Pelican-Ports automatisch freigeben: ${pos[0]}" ;;
                *) die "Aufruf: ghostnode firewall pelican [an|aus]" ;;
            esac ;;
        *) die "Aufruf: ghostnode firewall [status|auf <port[-port]> <tcp|udp|beide> [kommentar] [--von=CIDR]|zu <port[-port]> <tcp|udp|beide>|sync|pelican [an|aus]]" ;;
    esac
}
# <<< gn-fw
