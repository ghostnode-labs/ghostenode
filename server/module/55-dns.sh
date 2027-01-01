# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-dns: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-dns (eigene Nameserver: ns1 = dieser Server (primär), ns2 = zweiter Server (sekundär) – Tests: tools/tests/dns_root_test.sh)
# Knot DNS (CZ.NIC, GPL-3.0-or-later, eigenes Programm aus den Paketquellen: knot, knot-dnsutils, knot-dnssecutils) – nur autoritativ,
# keine Rekursion, Antwort-Bremse mod-rrl. Eigene Umsetzung; gelesen zur Orientierung: Knot-DNS-Handbuch (knot.conf(5): server/remote/
# acl/template/policy/mod-rrl, knotc(8), keymgr(8), kzonecheck(1)), RFC 1035 (Zonendatei), RFC 8945 (TSIG), RFC 1996 (NOTIFY).
#   Rollen: „primaer“ (ghostnode dns install, auf dem GhostNode-Server) – Zonen kommen aus $DNS_DIR/zonen/<domain>.rr (eine Zeile je
#           Eintrag: NAME<TAB>TTL<TAB>TYP<TAB>WERT) und werden zu $KNOT_ZDIR/<domain>.zone geschrieben (SOA/NS setzt das Script).
#           „sekundaer“ (ghostnode dns sekundaer einrichten, z. B. bei MCHost24) – holt die Zonen per AXFR/IXFR mit TSIG.
#   Der TSIG-Schlüssel steht nur in $DNS_KEY (0640 root:knot, /etc/knot – Knot liest ihn beim Neuladen ohne root-Rechte); er wird nie
#   angezeigt, nie protokolliert und geht nie über argv (Kopplung: Datei 0600 oder ssh über stdin).
# Nichts hier ändert etwas beim Registrar: „ghostnode dns pruefen D“ zeigt nur die nötigen Schritte.
DNS_DIR=${DNS_DIR:-$CONF_DIR/dns}
DNS_CONF=${DNS_CONF:-$DNS_DIR/dns.conf}
DNS_ZLIST=${DNS_ZLIST:-$DNS_DIR/zonen.list}
DNS_SECLIST=${DNS_SECLIST:-$DNS_DIR/dnssec.list}
DNS_RR_DIR=${DNS_RR_DIR:-$DNS_DIR/zonen}
DNS_BAK=${DNS_BAK:-$DNS_DIR/sicherung}
DNS_PREV=${DNS_PREV:-$DNS_DIR/vorschau}
DNS_STATE=${DNS_STATE:-/var/lib/ghostnode/dns}       # Stand für die Zentrale (ohne Geheimnisse), Gruppe der Webseite darf lesen
DNS_UPLOAD_DIR=${DNS_UPLOAD_DIR:-/var/lib/ghostnode/requests}   # hochgeladene Zonendateien aus der Zentrale (dnsimport-<id>.zone)
DNS_PAIR_FILE=${DNS_PAIR_FILE:-/root/ghostnode-dns-kopplung.txt}
DNS_KEY=${DNS_KEY:-/etc/knot/ghostnode-tsig.conf}
DNS_KEYNAME=gn-xfr
# externe Sekundär-Nameserver (z. B. die Nameserver des Hosters, ghostnode dns sekundaer extern …): eigene Liste, eigener TSIG-Schlüssel
# (nie derselbe wie für das eigene ns2), Weitergabe an den Anbieter nur über eine Datei 0600 (nie auf dem Bildschirm)
DNS_EXTLIST=${DNS_EXTLIST:-$DNS_DIR/extern.list}
DNS_EXT_KEY=${DNS_EXT_KEY:-/etc/knot/ghostnode-tsig-extern.conf}
DNS_EXT_KEYNAME=gn-extern
DNS_EXT_EXPORT=${DNS_EXT_EXPORT:-/root/ghostnode-dns-extern-tsig.txt}
DNS_EXT_MAX=6
KNOT_CONF=${KNOT_CONF:-/etc/knot/knot.conf}
KNOT_DB=${KNOT_DB:-/var/lib/knot}
KNOT_ZDIR=${KNOT_ZDIR:-/var/lib/knot/zones}
KNOT_RUN=${KNOT_RUN:-/run/knot}
KNOT_PORT=${KNOT_PORT:-53}
KNOT_USER=${KNOT_USER:-knot}
DNS_TTL=3600
DNS_TYPES="A AAAA CNAME MX TXT SRV CAA NS"
DNS_CONF_VARS=(DNS_ROLE DNS_NS1 DNS_NS2 DNS_IP4 DNS_IP6 DNS_PEER_IP DNS_PEER_IP6 DNS_PEER_SSH DNS_HOSTMASTER DNS_INSTALLED)

dns_installed() { [ -f "$DNS_CONF" ] && grep -qE "^DNS_ROLE='(primaer|sekundaer)'$" "$DNS_CONF"; }
dns_load() {
    DNS_ROLE=""; DNS_NS1=""; DNS_NS2=""; DNS_IP4=""; DNS_IP6=""; DNS_PEER_IP=""; DNS_PEER_IP6=""; DNS_PEER_SSH=""; DNS_HOSTMASTER=""; DNS_INSTALLED=""
    # shellcheck disable=SC1090   # eigene Datei (save_kv, 0640 root)
    if [ -f "$DNS_CONF" ] && conf_source_ok "$DNS_CONF"; then . "$DNS_CONF"; fi
    return 0
}
dns_save() {
    install -d -m 0750 "$DNS_DIR" "$DNS_RR_DIR" "$DNS_BAK" "$DNS_PREV"
    save_kv "$DNS_CONF" "${DNS_CONF_VARS[@]}"; chmod 640 "$DNS_CONF"
}
dns_say() { [ "${DNS_QUIET:-0}" = 1 ] || echo "$@"; }

# ---- Prüfungen (alles, was in Zonendatei, knot.conf oder argv landet, geht hier durch)
dns_domain_ok() { [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ]; }
dns_label_re='[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?'
dns_host_ok() { [[ "${1:-}" =~ ^${dns_label_re}(\.${dns_label_re})*\.?$ ]] && [ "${#1}" -le 253 ]; }   # Name (relativ oder mit Punkt am Ende)
dns_ip4_ok() {
    [[ "${1:-}" =~ ^(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})$ ]] || return 1
    local i; for i in 1 2 3 4; do [ "${BASH_REMATCH[$i]}" -le 255 ] || return 1; done
}
dns_ip6_ok() {
    [[ "${1:-}" =~ ^[0-9a-fA-F:]{2,39}$ ]] && [[ "$1" == *:* ]] || return 1
    if command -v python3 >/dev/null 2>&1; then python3 -I -c 'import ipaddress,sys; ipaddress.IPv6Address(sys.argv[1])' "$1" 2>/dev/null; return; fi
    return 0
}
dns_name_norm() {   # dns_name_norm NAME DOMAIN → relativer Name („@“, „www“, „*.x“, „_dmarc“) oder Rückgabe 1
    local n d=$2; n=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z')
    case "$n" in ''|'@'|"$d"|"$d.") echo '@'; return 0 ;; esac
    [[ "$n" == *".$d." ]] && n=${n%".$d."}
    [[ "$n" == *".$d" ]] && n=${n%".$d"}
    [[ "$n" == *. ]] && return 1                       # fremder voller Name
    [ "$n" = '*' ] && { echo '*'; return 0; }
    [[ "$n" == '*.'* ]] && { dns_host_ok "${n#\*.}" && [[ "$n" != *. ]] && { echo "$n"; return 0; }; return 1; }
    dns_host_ok "$n" || return 1
    echo "$n"
}
dns_target_norm() {   # Ziel von CNAME/MX/SRV/NS → „@“, relativer Name oder voller Name mit Punkt; sonst 1
    local t d=$2; t=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z')
    case "$t" in '@'|"$d.") echo '@'; return 0 ;; esac
    [[ "$t" == *".$d." ]] && { t=${t%".$d."}; }
    dns_host_ok "$t" || return 1
    echo "$t"
}
DNS_TXT_RE='[] !#-[^-{}~]+'   # druckbares ASCII ohne " \ |
dns_txt_ok() { [ -n "${1:-}" ] && [ "${#1}" -le 2048 ] && [[ "$1" != -* ]] && LC_ALL=C grep -qxE -- "$DNS_TXT_RE" <<<"$1"; }
dns_rr_norm() {   # dns_rr_norm DOMAIN TYP WERT → einheitlicher Wert oder Rückgabe 1 (Grund in DNS_WHY)
    local d=$1 t=$2 v=$3 a b c e x
    DNS_WHY=""
    case "$v" in *$'\n'*|*$'\r'*|*$'\t'*) DNS_WHY="Zeilenumbruch/Tabulator im Wert"; return 1 ;; esac
    v=$(printf '%s' "$v" | sed -E 's/^ +//; s/ +$//')
    [ -n "$v" ] || { DNS_WHY="leerer Wert"; return 1; }
    [[ "$v" == -* ]] && { DNS_WHY="Wert darf nicht mit „-“ beginnen"; return 1; }
    case "$t" in
        A) dns_ip4_ok "$v" || { DNS_WHY="keine IPv4-Adresse"; return 1; }; echo "$v" ;;
        AAAA) dns_ip6_ok "$v" || { DNS_WHY="keine IPv6-Adresse"; return 1; }; printf '%s\n' "$v" | tr 'A-F' 'a-f' ;;
        CNAME|NS) a=$(dns_target_norm "$v" "$d") || { DNS_WHY="ungültiges Ziel (Name, voller Name mit Punkt am Ende)"; return 1; }; echo "$a" ;;
        MX) read -r a b e <<<"$v"
            [ -z "${e:-}" ] && [[ "$a" =~ ^(0|[1-9][0-9]{0,4})$ ]] && [ "$a" -le 65535 ] || { DNS_WHY="MX: PRIORITÄT ZIEL (z. B. 10 mail.example.org.)"; return 1; }
            b=$(dns_target_norm "${b:-}" "$d") || { DNS_WHY="MX: ungültiges Ziel"; return 1; }; echo "$a $b" ;;
        SRV) read -r a b c e <<<"$v"; local f; f=$(cut -d' ' -f5- <<<"$v" | sed 's/ //g')
            for x in "$a" "$b" "$c"; do [[ "$x" =~ ^(0|[1-9][0-9]{0,4})$ ]] && [ "$x" -le 65535 ] || { DNS_WHY="SRV: PRIORITÄT GEWICHT PORT ZIEL"; return 1; }; done
            [ -z "$f" ] || { DNS_WHY="SRV: zu viele Angaben"; return 1; }
            e=$(dns_target_norm "${e:-}" "$d") || { DNS_WHY="SRV: ungültiges Ziel"; return 1; }; echo "$a $b $c $e" ;;
        TXT) v=$(printf '%s' "$v" | sed -E 's/^"(.*)"$/\1/; s/" +"//g')   # „"a" "b"“ (Stücke) → ein Wert
             dns_txt_ok "$v" || { DNS_WHY="TXT: nur druckbare Zeichen ohne \" \\ | (höchstens 2048)"; return 1; }; echo "$v" ;;
        CAA) read -r a b c <<<"$v"; c=${c#\"}; c=${c%\"}
             [[ "$a" =~ ^(0|128)$ ]] && [[ "$b" =~ ^(issue|issuewild|iodef)$ ]] && [[ "$c" =~ ^[A-Za-z0-9.:/\;=_@+-]{1,200}$ ]] || { DNS_WHY="CAA: 0 issue|issuewild|iodef WERT (z. B. 0 issue letsencrypt.org)"; return 1; }
             echo "$a $b $c" ;;
        *) DNS_WHY="Typ nicht erlaubt (erlaubt: $DNS_TYPES)"; return 1 ;;
    esac
}
dns_ttl_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{1,5}$ ]] && [ "$1" -ge 60 ] && [ "$1" -le 604800 ]; }
dns_rr_line_ok() {   # dns_rr_line_ok DOMAIN NAME TTL TYP WERT → 0, wenn die Zeile so in die .rr-Datei darf
    local d=$1 n=$2 ttl=$3 t=$4 v=$5 nn vv
    nn=$(dns_name_norm "$n" "$d") && [ "$nn" = "$n" ] || return 1
    dns_ttl_ok "$ttl" || return 1
    vv=$(dns_rr_norm "$d" "$t" "$v") && [ "$vv" = "$v" ] || return 1
    [ "$t" = NS ] && [ "$n" = '@' ] && return 1
    return 0
}

# ---- Externe Sekundär-Nameserver (z. B. ns1/ns2 des Hosters): holen die Zonen per AXFR/IXFR von ns1 (Zonenübertragung RFC 5936/1995,
# NOTIFY RFC 1996). extern.list (0640 root): je Zeile NAME<TAB>NS-IPS<TAB>TRANSFER-IPS<TAB>tsig|ohne (IPs durch Komma, 1–4). Gelesen wird
# nur, was die Prüfung besteht; geschrieben nur über dns_ext_add/dns_ext_del (vorher geprüft).
dns_ip6_cheap() { [[ "${1:-}" =~ ^[0-9a-f:]{2,39}$ ]] && [[ "$1" == *:* ]] && [[ ! "$1" =~ ^[0:]+$ ]]; }
dns_iplist_ok() {   # schnelle Prüfung beim Lesen (Schreiben: dns_iplist_norm)
    local ip n=0
    [[ "${1:-}" =~ ^[0-9a-f.:,]{2,400}$ ]] || return 1
    for ip in ${1//,/ }; do
        n=$((n + 1)); { dns_ip4_ok "$ip" && [ "$ip" != 0.0.0.0 ]; } || dns_ip6_cheap "$ip" || return 1
    done
    [ "$n" -ge 1 ] && [ "$n" -le 4 ] && [[ "$1" != *,,* ]] && [[ "$1" != ,* ]] && [[ "$1" != *, ]]
}
dns_iplist_norm() {   # „IP,IP“ (v4/v6) → geprüft, v6 einheitlich klein/kurz, ohne Doppelte, 1–4 Adressen; sonst Rückgabe 1
    local s=${1:-} ip out="" n=0 arr
    [[ "$s" =~ ^[0-9A-Fa-f.:,]{2,400}$ ]] && [[ "$s" != *,,* ]] && [[ "$s" != ,* ]] && [[ "$s" != *, ]] || return 1
    IFS=',' read -r -a arr <<<"$s"
    for ip in "${arr[@]}"; do
        ip=$(printf '%s' "$ip" | tr 'A-F' 'a-f')
        if dns_ip4_ok "$ip"; then [ "$ip" != 0.0.0.0 ] || return 1
        elif dns_ip6_ok "$ip"; then
            if command -v python3 >/dev/null 2>&1; then ip=$(python3 -I -c 'import ipaddress,sys; a=ipaddress.IPv6Address(sys.argv[1]); print("" if a.is_unspecified else a.compressed)' "$ip" 2>/dev/null) || return 1; fi
            dns_ip6_cheap "$ip" || return 1
        else return 1; fi
        case ",$out," in *",$ip,"*) continue ;; esac
        out=${out:+$out,}$ip; n=$((n + 1))
    done
    [ "$n" -ge 1 ] && [ "$n" -le 4 ] || return 1
    echo "$out"
}
dns_ext_lines() {   # geprüfte Einträge → „NAME<TAB>NS-IPS<TAB>TRANSFER-IPS<TAB>tsig|ohne“
    [ -f "$DNS_EXTLIST" ] || return 0
    local n i x m r
    while IFS=$'\t' read -r n i x m r; do
        [ -z "$r" ] && dns_domain_ok "$n" && dns_iplist_ok "$i" && dns_iplist_ok "$x" || continue
        case "$m" in tsig|ohne) printf '%s\t%s\t%s\t%s\n' "$n" "$i" "$x" "$m" ;; esac
    done < "$DNS_EXTLIST" | awk -F'\t' '!s[$1]++' | head -n "$DNS_EXT_MAX"
}
dns_ext_any() { dns_ext_lines | grep . >/dev/null; }
dns_own_ns2() { [ -n "${DNS_NS2:-}" ] && { [ -n "${DNS_PEER_IP:-}" ] || ! dns_ext_any; }; }   # eigenes ns2: gekoppelt – oder (wie bisher) solange es keine externen gibt
dns_ns_set() {   # NS-Namen jeder Zone: eigenes ns1, eigenes ns2 (siehe dns_own_ns2), externe Nameserver
    { echo "$DNS_NS1"; dns_own_ns2 && echo "$DNS_NS2"; dns_ext_lines | cut -f1; } | awk 'NF && !s[$0]++'
}
dns_ext_key_ok() { [ -f "$DNS_EXT_KEY" ] && grep -qE "^    secret: [A-Za-z0-9+/]{40,88}={0,2}$" "$DNS_EXT_KEY" && grep -qx "  - id: $DNS_EXT_KEYNAME" "$DNS_EXT_KEY"; }
dns_ext_key_gen() {   # eigener TSIG-Schlüssel (hmac-sha256) für externe Sekundär-Nameserver – nur in die Datei, nie auf den Bildschirm
    dns_ext_key_ok && return 0
    local tmp; install -d -m 0750 "$(dirname "$DNS_EXT_KEY")" 2>/dev/null || true
    tmp=$(mktemp "$(dirname "$DNS_EXT_KEY")/.tsig.XXXXXX"); chmod 600 "$tmp"
    { printf '# erzeugt von ghostnode-root.sh – TSIG für die Zonenübertragung an externe Sekundär-Nameserver (nur root/knot; Weitergabe: %s)\nkey:\n  - id: %s\n    algorithm: hmac-sha256\n    secret: ' "$DNS_EXT_EXPORT" "$DNS_EXT_KEYNAME"; openssl rand -base64 32; } > "$tmp"
    sed -i 's/[[:space:]]*$//' "$tmp"
    chmod 640 "$tmp"; chgrp "$KNOT_USER" "$tmp" 2>/dev/null || true; mv "$tmp" "$DNS_EXT_KEY"
    dns_ext_key_ok || { DNS_WHY="TSIG-Schlüssel für externe Nameserver ließ sich nicht erzeugen"; return 1; }
}
dns_ext_secret() { sed -n 's/^    secret: \([A-Za-z0-9+/=]\{40,90\}\)$/\1/p' "$DNS_EXT_KEY" | head -1; }   # nur für die Datei 0600, nie ausgeben
dns_ext_export() {   # Schlüssel + Angaben für den Anbieter → $DNS_EXT_EXPORT (0600 root) – nie auf den Bildschirm, nie über argv
    dns_ext_key_ok || return 1
    local tmp; tmp=$(mktemp "$(dirname "$DNS_EXT_EXPORT")/.gn-dns-extern.XXXXXX") || return 1; chmod 600 "$tmp"
    {
        printf '# GhostNode – TSIG-Schlüssel für die Zonenübertragung an externe Sekundär-Nameserver (GEHEIM)\n'
        printf '# Nur auf einem sicheren Weg an den Anbieter geben (z. B. Datei im Kundenkonto/Ticket – nicht per offener E-Mail), danach löschen: rm %s\n\n' "$DNS_EXT_EXPORT"
        printf 'Primärer Nameserver (Master): %s  IPv4 %s%s\n' "$DNS_NS1" "$DNS_IP4" "${DNS_IP6:+  IPv6 $DNS_IP6}"
        printf 'Schlüsselname: %s\nAlgorithmus: hmac-sha256\nGeheimnis (Base64): %s\nZonen: %s\n\n' "$DNS_EXT_KEYNAME" "$(dns_ext_secret)" "$(dns_zones | paste -sd' ' -)"
        printf '# dieselben Angaben im BIND-Format:\nkey "%s" {\n    algorithm hmac-sha256;\n    secret "%s";\n};\n' "$DNS_EXT_KEYNAME" "$(dns_ext_secret)"
    } > "$tmp"
    mv "$tmp" "$DNS_EXT_EXPORT"
}

# ---- Zonendatei
dns_zone_file() { echo "$KNOT_ZDIR/$1.zone"; }
dns_rr_file() { echo "$DNS_RR_DIR/$1.rr"; }
dns_zones() { [ -f "$DNS_ZLIST" ] && grep -E '^[a-z0-9.-]+$' "$DNS_ZLIST" | while read -r z; do dns_domain_ok "$z" && echo "$z"; done; return 0; }
dns_has_zone() { dns_zones | grep -xF -- "$1" >/dev/null; }
dns_dnssec_on() { [ -f "$DNS_SECLIST" ] && grep -qxF -- "$1" "$DNS_SECLIST"; }
dns_zone_serial() { [ -f "$1" ] && awk '$4=="SOA" && $7 ~ /^[0-9]+$/ {print $7; exit}' "$1"; return 0; }
dns_serial_next() {   # JJJJMMTTnn; nie kleiner als der alte Wert + 1
    local cur=${1:-0} base; base="$(date +%Y%m%d)01"
    [[ "$cur" =~ ^[0-9]{1,10}$ ]] || cur=0
    if [ "$cur" -ge "$base" ]; then echo $((cur + 1)); else echo "$base"; fi
}
dns_fqdn() { case "$1" in *.) echo "$1" ;; *) echo "$1." ;; esac; }
dns_rel_of() {   # voller Name → relativ zu DOMAIN, wenn er darunter liegt (sonst leer)
    local h=${1%.} d=$2
    if [ "$h" = "$d" ]; then echo '@'; elif [[ "$h" == *".$d" ]]; then echo "${h%".$d"}"; fi
}
dns_txt_chunks() { printf '%s' "$1" | LC_ALL=C fold -b -w 255 | sed 's/.*/"&"/' | paste -sd ' ' -; }
dns_render() {   # dns_render DOMAIN RR-DATEI SERIAL → Zonendatei auf stdout (SOA, NS ns1/ns2, Glue für eigene Namen, Einträge)
    local d=$1 rr=$2 serial=$3 hm n ttl t v rel
    hm=${DNS_HOSTMASTER:-hostmaster.$d}; hm=${hm/@/.}
    printf '; erzeugt von ghostnode-root.sh – nicht von Hand ändern (ghostnode dns eintrag …)\n$ORIGIN %s.\n$TTL %s\n' "$d" "$DNS_TTL"
    printf '@\t%s\tIN\tSOA\t%s %s %s 3600 900 1209600 300\n' "$DNS_TTL" "$(dns_fqdn "$DNS_NS1")" "$(dns_fqdn "$hm")" "$serial"
    local ns ips; while read -r ns; do printf '@\t%s\tIN\tNS\t%s\n' "$DNS_TTL" "$(dns_fqdn "$ns")"; done < <(dns_ns_set)
    # Glue: liegen ns1/ns2 in dieser Zone, braucht sie deren Adressen (sonst lässt kzonecheck die Zone nicht durch)
    rel=$(dns_rel_of "$DNS_NS1" "$d"); if [ -n "$rel" ] && ! awk -F'\t' -v n="$rel" '$1==n && ($3=="A"||$3=="AAAA"){f=1} END{exit !f}' "$rr" 2>/dev/null; then
        [ -n "$DNS_IP4" ] && printf '%s\t%s\tIN\tA\t%s\n' "$rel" "$DNS_TTL" "$DNS_IP4"; [ -n "$DNS_IP6" ] && printf '%s\t%s\tIN\tAAAA\t%s\n' "$rel" "$DNS_TTL" "$DNS_IP6"; fi
    rel=""; dns_own_ns2 && rel=$(dns_rel_of "$DNS_NS2" "$d"); if [ -n "$rel" ] && ! awk -F'\t' -v n="$rel" '$1==n && ($3=="A"||$3=="AAAA"){f=1} END{exit !f}' "$rr" 2>/dev/null; then
        [ -n "$DNS_PEER_IP" ] && printf '%s\t%s\tIN\tA\t%s\n' "$rel" "$DNS_TTL" "$DNS_PEER_IP"; [ -n "$DNS_PEER_IP6" ] && printf '%s\t%s\tIN\tAAAA\t%s\n' "$rel" "$DNS_TTL" "$DNS_PEER_IP6"; fi
    # externe Nameserver, deren Name in dieser Zone liegt (z. B. ns3.<domain> → Adressen des Anbieters): Glue aus --ip
    while IFS=$'\t' read -r ns ips _; do
        rel=$(dns_rel_of "$ns" "$d"); [ -n "$rel" ] || continue
        awk -F'\t' -v n="$rel" '$1==n && ($3=="A"||$3=="AAAA"){f=1} END{exit !f}' "$rr" 2>/dev/null && continue
        for ns in ${ips//,/ }; do if [[ "$ns" == *:* ]]; then printf '%s\t%s\tIN\tAAAA\t%s\n' "$rel" "$DNS_TTL" "$ns"; else printf '%s\t%s\tIN\tA\t%s\n' "$rel" "$DNS_TTL" "$ns"; fi; done
    done < <(dns_ext_lines)
    [ -f "$rr" ] || return 0
    while IFS=$'\t' read -r n ttl t v; do
        [ -n "$n" ] || continue
        dns_rr_line_ok "$d" "$n" "$ttl" "$t" "$v" || continue   # nie ungeprüft in die Zonendatei
        case "$t" in
            TXT) v=$(dns_txt_chunks "$v") ;;
            CAA) v="${v% *} \"${v##* }\"" ;;
        esac
        printf '%s\t%s\tIN\t%s\t%s\n' "$n" "$ttl" "$t" "$v"
    done < "$rr"
}
dns_zcheck() { kzonecheck -o "$1" "$2"; }
dns_knotc() { knotc -c "$KNOT_CONF" "$@"; }
dns_knot_running() { is_active knot 2>/dev/null; }
dns_bak_prune() {   # dns_bak_prune MUSTER – nur die letzten 30 Sicherungen behalten
    ls -1t "$DNS_BAK"/$1 2>/dev/null | tail -n +31 | while read -r f; do rm -f "$f"; done; return 0
}
dns_commit() {   # dns_commit DOMAIN NEUE-RR-DATEI → prüfen (kzonecheck), alte Fassung sichern, aktivieren, Knot neu laden; sonst nichts ändern
    local d=$1 newrr=$2 z tmp cur ser out ts
    z=$(dns_zone_file "$d"); ts=$(date +%Y%m%d-%H%M%S)
    install -d -m 0750 "$DNS_RR_DIR" "$DNS_BAK"
    [ -d "$KNOT_ZDIR" ] || install -d -m 0750 -g "$KNOT_USER" "$KNOT_ZDIR" 2>/dev/null || install -d -m 0750 "$KNOT_ZDIR"
    cur=$(dns_zone_serial "$z"); ser=$(dns_serial_next "${cur:-0}")
    tmp=$(mktemp "$DNS_DIR/.zone.XXXXXX")
    dns_render "$d" "$newrr" "$ser" > "$tmp"
    if ! out=$(dns_zcheck "$d" "$tmp" 2>&1); then
        rm -f "$tmp"
        printf '%s\n' "$out" | head -8 | cut -c1-200 | sed 's/^/    /' >&2
        DNS_WHY="Zonenprüfung (kzonecheck) für $d fehlgeschlagen – nichts geändert, die bisherige Zone bleibt aktiv"
        return 1
    fi
    [ -f "$z" ] && cp -p "$z" "$DNS_BAK/$d.zone.$ts"
    [ -f "$(dns_rr_file "$d")" ] && cp -p "$(dns_rr_file "$d")" "$DNS_BAK/$d.rr.$ts"
    dns_bak_prune "$d.zone.*"; dns_bak_prune "$d.rr.*"
    if [ "$newrr" != "$(dns_rr_file "$d")" ]; then cp "$newrr" "$(dns_rr_file "$d").tmp"; mv "$(dns_rr_file "$d").tmp" "$(dns_rr_file "$d")"; fi
    chmod 640 "$(dns_rr_file "$d")"
    chmod 640 "$tmp"; chgrp "$KNOT_USER" "$tmp" 2>/dev/null || true
    mv "$tmp" "$z"
    if dns_knot_running; then
        dns_knotc zone-reload "$d" >/dev/null 2>&1 || dns_knotc reload >/dev/null 2>&1 || warn "Knot hat $d nicht neu geladen – Details: knotc zone-status $d"
    fi
    DNS_SERIAL=$ser
    return 0
}

# ---- knot.conf
dns_listen() {   # Adressen für „listen“ – nur die öffentlichen Adressen (127.0.0.53 von systemd-resolved bleibt frei)
    if [ -n "${KNOT_LISTEN:-}" ]; then echo "$KNOT_LISTEN"; return; fi
    local l=""
    [ -n "$DNS_IP4" ] && l="$DNS_IP4@$KNOT_PORT"
    [ -n "$DNS_IP6" ] && l="${l:+$l, }$DNS_IP6@$KNOT_PORT"
    echo "${l:-0.0.0.0@$KNOT_PORT}"
}
dns_knot_ext() {   # (Primär) externe Sekundär-Nameserver → Variablen für knot.conf: EXT_REM/EXT_ACL (Abschnitte), EXT_NOTIFY/EXT_ACLS (IDs), EXT_KEY
    # Je Adresse ein eigener „remote“ (Knot probiert die Adressen eines remote nur der Reihe nach – NOTIFY soll an alle gehen).
    # Übertragung (AXFR/IXFR) nur von den Transfer-Adressen, mit TSIG „gn-extern“, wenn so eingetragen; sonst nur nach IP.
    local n ips xfr m i=0 j ip key kl
    EXT_REM=""; EXT_ACL=""; EXT_NOTIFY=""; EXT_ACLS=""; EXT_KEY=0
    while IFS=$'\t' read -r n ips xfr m; do
        key=""; kl=""
        if [ "$m" = tsig ]; then dns_ext_key_ok || continue; key=$DNS_EXT_KEYNAME; kl="    key: $key"$'\n'; EXT_KEY=1; fi   # ohne Schlüsseldatei nie ungeschützt freigeben
        i=$((i + 1)); j=0
        for ip in $(printf '%s,%s' "$ips" "$xfr" | tr ',' '\n' | awk 'NF && !s[$0]++'); do
            j=$((j + 1))
            EXT_REM+=$(printf '  - id: gn-ext%s-%s   # %s (extern)\n    address: %s@53\n%s' "$i" "$j" "$n" "$ip" "$kl")$'\n'
            EXT_NOTIFY+=", gn-ext$i-$j"
        done
        EXT_ACL+=$(printf '  - id: gn-xfr-ext%s   # %s (extern, %s)\n    address: [ %s ]\n%s    action: transfer' "$i" "$n" "$([ -n "$key" ] && echo TSIG || echo 'nur IP')" "${xfr//,/, }" "$kl")$'\n'
        EXT_ACLS+=", gn-xfr-ext$i"
    done < <(dns_ext_lines)
    return 0
}
dns_knot_text() {   # knot.conf für die eigene Rolle
    local z peer="" notify="" acls=""
    [ -n "$DNS_PEER_IP" ] && peer=1
    EXT_REM=""; EXT_ACL=""; EXT_KEY=0
    if [ "$DNS_ROLE" = primaer ]; then
        dns_knot_ext
        [ -n "$peer" ] && { notify="gn-sekundaer"; acls="gn-xfr-sekundaer"; }
        notify="$notify$EXT_NOTIFY"; notify=${notify#, }; acls="$acls$EXT_ACLS"; acls=${acls#, }
    fi
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode dns …) – nicht von Hand ändern; Original: $KNOT_CONF.orig-ghostnode
server:
    rundir: "$KNOT_RUN"
    user: $KNOT_USER:$KNOT_USER
    listen: [ $(dns_listen) ]
    identity: ""
    version: ""

log:
  - target: syslog
    any: info

database:
    storage: "$KNOT_DB"

include: "$DNS_KEY"
$([ "$EXT_KEY" = 1 ] && printf 'include: "%s"\n' "$DNS_EXT_KEY")
mod-rrl:
  - id: gn-rrl
    rate-limit: 200
    slip: 2

EOF
    if [ "$DNS_ROLE" = primaer ]; then
        if [ -n "$peer" ] || [ -n "$EXT_REM" ]; then
            printf 'remote:\n'
            [ -n "$peer" ] && printf '  - id: gn-sekundaer\n    address: [ %s ]\n    key: %s\n' "$DNS_PEER_IP@53${DNS_PEER_IP6:+, $DNS_PEER_IP6@53}" "$DNS_KEYNAME"
            printf '%s\nacl:\n' "$EXT_REM"
            [ -n "$peer" ] && printf '  - id: gn-xfr-sekundaer\n    address: [ %s ]\n    key: %s\n    action: transfer\n' "$DNS_PEER_IP${DNS_PEER_IP6:+, $DNS_PEER_IP6}" "$DNS_KEYNAME"
            printf '%s\n' "$EXT_ACL"
        fi
        cat <<EOF
policy:
  - id: gn-auto
    algorithm: ecdsap256sha256
    ksk-lifetime: 0
    zsk-lifetime: 30d
    nsec3: on

template:
  - id: default
    storage: "$KNOT_ZDIR"
    file: "%s.zone"
    global-module: mod-rrl/gn-rrl
    semantic-checks: on
    zonefile-sync: -1
    zonefile-load: whole
    journal-content: changes
EOF
        [ -n "$notify" ] && printf '    notify: [ %s ]\n    acl: [ %s ]\n' "$notify" "$acls"
        cat <<EOF
  - id: gn-signiert
    storage: "$KNOT_ZDIR"
    file: "%s.zone"
    semantic-checks: on
    zonefile-sync: -1
    zonefile-load: difference-no-serial
    journal-content: all
    serial-policy: dateserial
    dnssec-signing: on
    dnssec-policy: gn-auto
EOF
        [ -n "$notify" ] && printf '    notify: [ %s ]\n    acl: [ %s ]\n' "$notify" "$acls"
    else
        printf 'remote:\n  - id: gn-primaer\n    address: [ %s ]\n    key: %s\n\n' "$DNS_PEER_IP@53${DNS_PEER_IP6:+, $DNS_PEER_IP6@53}" "$DNS_KEYNAME"
        printf 'acl:\n  - id: gn-notify-primaer\n    address: [ %s ]\n    key: %s\n    action: notify\n\n' "$DNS_PEER_IP${DNS_PEER_IP6:+, $DNS_PEER_IP6}" "$DNS_KEYNAME"
        cat <<EOF
template:
  - id: default
    storage: "$KNOT_ZDIR"
    file: "%s.zone"
    global-module: mod-rrl/gn-rrl
    master: gn-primaer
    acl: gn-notify-primaer
EOF
    fi
    printf '\nzone:\n'
    local n=0
    while read -r z; do
        [ -n "$z" ] || continue; n=$((n + 1))
        printf '  - domain: %s\n' "$z"
        [ "$DNS_ROLE" = primaer ] && dns_dnssec_on "$z" && printf '    template: gn-signiert\n'
    done < <(dns_zones)
    return 0
}
dns_write_conf() {   # knot.conf schreiben, vorher prüfen (knotc conf-check), Original einmal sichern, neu laden
    local tmp out
    install -d -m 0750 -g "$KNOT_USER" "$(dirname "$KNOT_CONF")" 2>/dev/null || true
    [ -f "$KNOT_CONF" ] && [ ! -f "$KNOT_CONF.orig-ghostnode" ] && ! grep -q 'erzeugt von ghostnode-root.sh' "$KNOT_CONF" && cp -p "$KNOT_CONF" "$KNOT_CONF.orig-ghostnode"
    tmp=$(mktemp "$(dirname "$KNOT_CONF")/.knot.conf.XXXXXX")
    dns_knot_text > "$tmp"
    if ! dns_zones | grep . >/dev/null; then sed -i '/^zone:$/d' "$tmp"; fi
    chmod 640 "$tmp"; chgrp "$KNOT_USER" "$tmp" 2>/dev/null || true
    if ! out=$(knotc -c "$tmp" conf-check 2>&1); then rm -f "$tmp"; printf '%s\n' "$out" | head -5 | sed 's/^/    /' >&2; DNS_WHY="knot.conf ungültig – nicht übernommen"; return 1; fi
    if [ -f "$KNOT_CONF" ] && cmp -s "$tmp" "$KNOT_CONF"; then rm -f "$tmp"; DNS_CONF_CHANGED=0; return 0; fi
    local oldl newl; oldl=$(grep -m1 -E '^    (listen|user|rundir):' "$KNOT_CONF" 2>/dev/null; grep -E '^    (listen|user):' "$KNOT_CONF" 2>/dev/null); newl=$(grep -m1 -E '^    (listen|user|rundir):' "$tmp"; grep -E '^    (listen|user):' "$tmp")
    [ -f "$KNOT_CONF" ] && cp -p "$KNOT_CONF" "$DNS_BAK/knot.conf.$(date +%Y%m%d-%H%M%S)" 2>/dev/null || true
    mv "$tmp" "$KNOT_CONF"; DNS_CONF_CHANGED=1
    if dns_knot_running; then   # Adressen/Benutzer gelten erst nach einem Neustart, alles andere lädt Knot im laufenden Betrieb
        if [ "$oldl" != "$newl" ]; then svc restart knot || true; else dns_knotc reload >/dev/null 2>&1 || svc restart knot || true; fi
    fi
    return 0
}
dns_key_ok() { [ -f "$DNS_KEY" ] && grep -qE "^    secret: [A-Za-z0-9+/]{40,88}={0,2}$" "$DNS_KEY" && grep -qx "  - id: $DNS_KEYNAME" "$DNS_KEY"; }
dns_key_gen() {   # TSIG-Schlüssel (hmac-sha256) – nur in die Datei, nie auf den Bildschirm
    dns_key_ok && return 0
    local tmp; tmp=$(mktemp "$(dirname "$DNS_KEY")/.tsig.XXXXXX")
    chmod 600 "$tmp"
    if command -v keymgr >/dev/null 2>&1 && keymgr -t "$DNS_KEYNAME" hmac-sha256 2>/dev/null | sed -n '/^key:/,$p' > "$tmp" && grep -q 'secret: ' "$tmp"; then :
    else { printf 'key:\n  - id: %s\n    algorithm: hmac-sha256\n    secret: ' "$DNS_KEYNAME"; openssl rand -base64 32; } > "$tmp"; fi
    sed -i 's/[[:space:]]*$//' "$tmp"
    printf '# erzeugt von ghostnode-root.sh – TSIG für die Zonenübertragung ns1 ↔ ns2 (nur root/knot, nie weitergeben)\n' | cat - "$tmp" > "$tmp.2"; mv "$tmp.2" "$tmp"
    chmod 640 "$tmp"; chgrp "$KNOT_USER" "$tmp" 2>/dev/null || true; mv "$tmp" "$DNS_KEY"
    dns_key_ok || { DNS_WHY="TSIG-Schlüssel ließ sich nicht erzeugen"; return 1; }
}
dns_key_secret() { sed -n 's/^    secret: \([A-Za-z0-9+/=]\{40,90\}\)$/\1/p' "$DNS_KEY" | head -1; }   # nur für Datei/stdin, nie ausgeben
dns_key_write() {   # dns_key_write GEHEIMNIS (über stdin!) → $DNS_KEY
    local s tmp; IFS= read -r s || true
    [[ "$s" =~ ^[A-Za-z0-9+/]{40,88}={0,2}$ ]] || { DNS_WHY="Schlüssel in der Kopplungsdatei ungültig"; return 1; }
    install -d -m 0750 "$(dirname "$DNS_KEY")" 2>/dev/null || true
    tmp=$(mktemp "$(dirname "$DNS_KEY")/.tsig.XXXXXX"); chmod 600 "$tmp"
    printf '# erzeugt von ghostnode-root.sh – TSIG für die Zonenübertragung ns1 ↔ ns2 (nur root/knot, nie weitergeben)\nkey:\n  - id: %s\n    algorithm: hmac-sha256\n    secret: %s\n' "$DNS_KEYNAME" "$s" > "$tmp"
    s=""
    chmod 640 "$tmp"; chgrp "$KNOT_USER" "$tmp" 2>/dev/null || true; mv "$tmp" "$DNS_KEY"
}

# ---- Pakete, Dienst, Firewall, Backup
dns_packages() {
    command -v knotd >/dev/null 2>&1 && command -v kdig >/dev/null 2>&1 && command -v kzonecheck >/dev/null 2>&1 && return 0
    install_quiet knot knot-dnsutils knot-dnssecutils || die "Knot DNS ließ sich nicht installieren (apt-get install knot knot-dnsutils knot-dnssecutils)."
    ok "Knot DNS installiert ($(knotd --version 2>/dev/null | head -1 || echo knotd))"
}
dns_port_busy() {   # fremdes Programm auf PORT 53 der eigenen Adresse oder auf allen Adressen? → Name
    ss -ltnupH 2>/dev/null | awk -v p=":$KNOT_PORT" -v a="$DNS_IP4" -v b="$DNS_IP6" '
        { split($0, f, " "); l=f[5]; if (substr(l, length(l)-length(p)+1) != p) next
          h=substr(l, 1, length(l)-length(p)); gsub(/[][]/, "", h); sub(/%.*/, "", h)
          if (h=="0.0.0.0" || h=="*" || h=="::" || h==a || h==b) { if ($0 !~ /"knotd"/) { match($0, /users:\(\("[^"]*"/); if (RSTART) print substr($0, RSTART+9, RLENGTH-9) } } }' | head -1
}
dns_firewall() {   # 53/udp + 53/tcp
    if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep '^Status: active' >/dev/null; then
        ufw allow 53 comment 'DNS (Knot)' >/dev/null 2>&1 && ok "Firewall: 53/udp + 53/tcp offen (DNS)" || warn "ufw-Regel für Port 53 nicht gesetzt – von Hand: ufw allow 53"
    else
        dns_say "  Firewall: ufw ist nicht aktiv – Port 53 (UDP und TCP) muss offen sein (auch in der Firewall des Anbieters, falls es eine gibt)."
    fi
}
dns_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Zonen, Schlüssel (KASP, TSIG ns2 + extern), knot.conf, eigene Stände (inkl. extern.list)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): eigene Nameserver (Knot DNS)
if [ -f $DNS_CONF ]; then
    { install -d -m 0700 -o $KNOT_USER -g $KNOT_USER "\$W/dns-knot" && knotc -c $KNOT_CONF -b zone-backup +backupdir "\$W/dns-knot" >/dev/null 2>&1; } || rm -rf "\$W/dns-knot"
    tar -czf "\$W/dns.tar.gz" --ignore-failed-read -C / $(printf '%s ' "${KNOT_CONF#/}" "${DNS_KEY#/}" "${DNS_EXT_KEY#/}" "${KNOT_ZDIR#/}" "${KNOT_DB#/}/keys" "${DNS_DIR#/}") 2>/dev/null \\
        || { echo "DNS-Backup fehlgeschlagen" >&2; DNS_BACKUP_FEHLER=1; }
fi
EOF
}
dns_backup_hook() {
    [ -d "$CONF_DIR/backup.d" ] || [ -f /usr/local/sbin/ghostnode-backup ] || return 0   # Zweitserver ohne GhostNode-Backup
    install -d -m 0750 "$CONF_DIR/backup.d"
    dns_backup_hook_text > "$CONF_DIR/backup.d/dns.sh"; chmod 640 "$CONF_DIR/backup.d/dns.sh"
}
dns_dirs() {
    install -d -m 0750 "$DNS_DIR" "$DNS_RR_DIR" "$DNS_BAK" "$DNS_PREV"
    install -d -m 0750 "$KNOT_DB" 2>/dev/null || true
    if [ "$DNS_ROLE" = sekundaer ]; then install -d -m 0750 -o "$KNOT_USER" -g "$KNOT_USER" "$KNOT_ZDIR"
    else install -d -m 0750 -o root -g "$KNOT_USER" "$KNOT_ZDIR"; fi
}
dns_start() {
    svc enable knot || true
    is_active knot || svc restart knot || true
    if is_active knot; then ok "Knot DNS läuft ($(dns_listen))"; else warn "Knot DNS läuft nicht – Details: journalctl -u knot -n 30"; return 1; fi
}

# ---- Primär: einrichten, Zonen, Einträge
dns_ip6_public() { ip -6 route get 2001:4860:4860::8888 2>/dev/null | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -1; }
dns_opt() { local a k=$1; for a in "${ARGS[@]}"; do case "$a" in "$k="*) printf '%s' "${a#*=}"; return 0 ;; esac; done; return 1; }
dns_flag() { local a; for a in "${ARGS[@]}"; do [ "$a" = "$1" ] && return 0; done; return 1; }
dns_install() {   # ghostnode dns install [--ns1=ns1.<domain>] [--ns2=ns2.<domain>] [--sekundaer-ip=IP] [--sekundaer-ip6=IP]
    step "Eigene Nameserver: ns1 (primär) auf diesem Server"
    dns_load
    [ -z "$DNS_ROLE" ] || [ "$DNS_ROLE" = primaer ] || die "Dieser Server ist schon Sekundär-Nameserver (ns2) – beides auf einem Server geht nicht."
    local v base=${DOMAIN:-}
    v=$(dns_opt --ns1) && DNS_NS1=$v; v=$(dns_opt --ns2) && DNS_NS2=$v
    [ -n "$DNS_NS1" ] || { [ -n "$base" ] && DNS_NS1=ns1.$base; }
    [ -n "$DNS_NS2" ] || { [ -n "$base" ] && DNS_NS2=ns2.$base; }
    DNS_NS1=$(printf '%s' "${DNS_NS1%.}" | tr 'A-Z' 'a-z'); DNS_NS2=$(printf '%s' "${DNS_NS2%.}" | tr 'A-Z' 'a-z')
    dns_domain_ok "$DNS_NS1" && dns_domain_ok "$DNS_NS2" && [ "$DNS_NS1" != "$DNS_NS2" ] || die "Namen der Nameserver fehlen/ungültig – Aufruf: ghostnode dns install --ns1=ns1.example.org --ns2=ns2.example.org"
    if v=$(dns_opt --sekundaer-ip); then dns_ip4_ok "$v" || die "--sekundaer-ip: keine IPv4-Adresse"; DNS_PEER_IP=$v; fi
    if v=$(dns_opt --sekundaer-ip6); then dns_ip6_ok "$v" || die "--sekundaer-ip6: keine IPv6-Adresse"; DNS_PEER_IP6=$v; fi
    if v=$(dns_opt --hostmaster); then [[ "$v" =~ ^[a-z0-9._-]+@[a-z0-9.-]+$ ]] || die "--hostmaster: E-Mail-Adresse"; DNS_HOSTMASTER=$v; fi
    [ -n "$DNS_IP4" ] || DNS_IP4=$(public_ip)
    [ -n "$DNS_IP6" ] || DNS_IP6=$(dns_ip6_public || true)
    dns_ip4_ok "$DNS_IP4" || die "Öffentliche IPv4-Adresse dieses Servers nicht gefunden."
    [ -z "$DNS_IP6" ] || dns_ip6_ok "$DNS_IP6" || DNS_IP6=""
    DNS_ROLE=primaer; DNS_INSTALLED=${DNS_INSTALLED:-$(date +%Y-%m-%d)}
    dns_packages
    local who; who=$(dns_port_busy || true)
    [ -z "$who" ] || die "Port 53 ist schon von „$who“ belegt (z. B. bind9/dnsmasq) – bitte zuerst abschalten."
    dns_dirs; dns_save
    dns_key_gen || die "$DNS_WHY"
    dns_write_conf || die "$DNS_WHY"
    dns_start || true
    dns_firewall
    dns_backup_hook
    dns_export >/dev/null 2>&1 || true
    ok "ns1 = $DNS_NS1 ($DNS_IP4${DNS_IP6:+, $DNS_IP6}) · ns2 = $DNS_NS2 (${DNS_PEER_IP:-Sekundär noch nicht gekoppelt})"
    echo "  Weiter: ghostnode dns domain add DOMAIN  ·  bestehende Einträge übernehmen: ghostnode dns uebernehmen DOMAIN"
    [ -n "$DNS_PEER_IP" ] || echo "  Zweiten Server koppeln: ghostnode dns sekundaer verbinden root@HOST   (oder: ghostnode dns sekundaer kopplung)"
}
dns_update() {   # bei „ghostnode update“: Konfiguration aktuell halten (idempotent)
    dns_load
    dns_packages
    dns_dirs
    dns_key_ok || { [ "$DNS_ROLE" = primaer ] && dns_key_gen; } || { warn "DNS: TSIG-Schlüssel fehlt ($DNS_KEY)"; return 1; }
    if [ "$DNS_ROLE" = primaer ] && dns_ext_lines | awk -F'\t' '$4=="tsig"{f=1} END{exit !f}' && ! dns_ext_key_ok; then
        warn "DNS: TSIG-Schlüssel für externe Nameserver fehlt ($DNS_EXT_KEY) – Übertragung an sie ist gesperrt. Neu: ghostnode dns sekundaer extern add NAME --ip=… --tsig (neuer Schlüssel für den Anbieter)"
    fi
    dns_write_conf || { warn "DNS: $DNS_WHY"; return 1; }
    is_active knot || dns_start || true
    dns_backup_hook
    [ "$DNS_ROLE" = primaer ] && { dns_export >/dev/null 2>&1 || true; }
    return 0
}
dns_need_primary() { dns_load; [ "$DNS_ROLE" = primaer ] || die "Nur auf dem Primär-Server (ghostnode dns install)."; }
dns_server_names() {   # dns_server_names DOMAIN → relative Namen der Dienste dieses Servers in DOMAIN (je Zeile)
    local d=$1 h r
    # Namen der optionalen Dienste aus deren Einstellungen (nur lesen)
    { declare -F pel_installed >/dev/null && pel_installed && pel_load; } >/dev/null 2>&1 || true
    { declare -F mstdn_installed >/dev/null && mstdn_installed && mstdn_load; } >/dev/null 2>&1 || true
    { declare -F mcow_installed >/dev/null && mcow_installed && mcow_load; } >/dev/null 2>&1 || true
    { declare -F syl_installed >/dev/null && syl_installed && syl_load; } >/dev/null 2>&1 || true
    { declare -F mcp_installed >/dev/null && mcp_installed && [ -n "${DOMAIN:-}" ] && MCP_HOST=${MCP_HOST:-mcp.$DOMAIN}; } >/dev/null 2>&1 || true
    { declare -F docs_installed >/dev/null && docs_installed && docs_load; } >/dev/null 2>&1 || true
    { declare -F ghc_installed >/dev/null && ghc_installed && CODE_HOST=$(ghc_env_val CODE_URL) && CODE_HOST=${CODE_HOST#https://}; } >/dev/null 2>&1 || true
    { declare -F glive_installed >/dev/null && glive_installed && GLIVE_HOST=$(glive_env_val GLIVE_URL) && GLIVE_HOST=${GLIVE_HOST#https://}; } >/dev/null 2>&1 || true
    for h in "${HR_HOST:-}" "${BOT_HOST:-}" "${TURN_HOST:-}" "${VOICE_HOST:-}" "${PEL_HOST:-}" "${MSTDN_HOST:-}" "${MCOW_HOST:-}" "${MCP_HOST:-}" "${SA_HOST:-}" "${DOCS_HOST:-}" "${DOCS_SANDBOX:-}" "${DOCS_ALT_HOST:-}" "${DOCS_ALT_SANDBOX:-}" "${CODE_HOST:-}" "${GLIVE_HOST:-}"; do
        [ -n "$h" ] || continue; r=$(dns_rel_of "$h" "$d"); [ -n "$r" ] && [ "$r" != '@' ] && echo "$r"
    done
    if [ "$d" = "${SYL_DOMAIN:-}" ] && [ "${SYL_ALIAS:-1}" = 1 ]; then echo privat; echo hr; fi
    return 0
}
dns_mail_records() {   # dns_mail_records DOMAIN → „NAME<TAB>TTL<TAB>TYP<TAB>WERT“ aus Mailcow (nur, wenn die Domain dort angelegt ist)
    local d=$1 out sel=dkim txt="" k v
    declare -F mcow_installed >/dev/null && mcow_installed || return 0
    declare -F mcow_site_ok >/dev/null && mcow_site_ok || return 0
    declare -F mcow_load >/dev/null && mcow_load
    out=$(mcow_site domain list 2>/dev/null) || return 0
    awk '{print $1}' <<<"$out" | grep -xF -- "$d" >/dev/null || return 0
    out=$(mcow_site domain add "$d" 2>/dev/null) || out=""   # idempotent: liefert Selektor + öffentlichen DKIM-Schlüssel
    while IFS='=' read -r k v; do case "$k" in selector) [[ "$v" =~ ^[A-Za-z0-9_-]{1,40}$ ]] && sel=$v ;; dkim_txt) txt=$v ;; esac; done <<<"$out"
    mcow_dns_records "$d" "$sel" "$txt"
}
dns_local_dkim() {   # dns_local_dkim DOMAIN → „SELEKTOR<TAB>WERT“ – Schlüssel vom Server (Mailcow vor eigenem rspamd), nie aus dem DNS
    local d=$1
    dns_mail_records "$d" | awk -F'\t' '$3=="TXT" && $1 ~ /\._domainkey$/ {sub(/\._domainkey$/, "", $1); print $1 "\t" $4}'
    if declare -F mail_load >/dev/null && declare -F mail_dkim_pub >/dev/null; then
        ( mail_load >/dev/null 2>&1; [ "${MAIL_DOMAIN:-}" = "$d" ] && [ -s "${MAIL_DKIM_KEY:-/nonexistent}" ] && printf '%s\tv=DKIM1; k=rsa; p=%s\n' "$MAIL_DKIM_SELECTOR" "$(mail_dkim_pub)" ) 2>/dev/null || true
    fi
    return 0
}
dns_template() {   # dns_template DOMAIN ghostnode|leer → Einträge
    local d=$1 v=$2 n
    [ "$v" = leer ] && return 0
    printf '@\t%s\tA\t%s\n' "$DNS_TTL" "$DNS_IP4"; [ -n "$DNS_IP6" ] && printf '@\t%s\tAAAA\t%s\n' "$DNS_TTL" "$DNS_IP6"
    printf 'www\t%s\tCNAME\t@\n' "$DNS_TTL"
    while read -r n; do
        [ -n "$n" ] || continue
        printf '%s\t%s\tA\t%s\n' "$n" "$DNS_TTL" "$DNS_IP4"; [ -n "$DNS_IP6" ] && printf '%s\t%s\tAAAA\t%s\n' "$n" "$DNS_TTL" "$DNS_IP6"
    done < <(dns_server_names "$d" | sort -u)
    printf '@\t%s\tCAA\t0 issue letsencrypt.org\n' "$DNS_TTL"
    dns_mail_records "$d"
    return 0
}
dns_rr_dedupe() {   # stdin → stdout: gültige, eindeutige Zeilen (erster gewinnt), Namen mit CNAME bekommen keine weiteren Einträge
    local d=$1 n ttl t v nn vv
    while IFS=$'\t' read -r n ttl t v; do
        [ -n "$n" ] || continue
        nn=$(dns_name_norm "$n" "$d") || continue
        vv=$(dns_rr_norm "$d" "$t" "$v") || continue
        dns_ttl_ok "$ttl" || ttl=$DNS_TTL
        [ "$t" = NS ] && [ "$nn" = '@' ] && continue
        printf '%s\t%s\t%s\t%s\n' "$nn" "$ttl" "$t" "$vv"
    done | awk -F'\t' '!seen[$1 "\t" $3 "\t" $4]++' | awk -F'\t' '{ if ($3=="CNAME") c[$1]=1; l[NR]=$0; n[NR]=$1; t[NR]=$3 } END { for (i=1;i<=NR;i++) if (!(c[n[i]] && t[i]!="CNAME")) print l[i] }'
}
dns_zone_add() {   # dns_zone_add DOMAIN [ghostnode|leer] [RR-DATEI statt Vorlage]
    local d=$1 v=${2:-ghostnode} src=${3:-} tmp
    dns_domain_ok "$d" || die "Ungültige Domain „$d“."
    case "$v" in ghostnode|leer) ;; *) die "--vorlage=ghostnode oder --vorlage=leer" ;; esac
    dns_has_zone "$d" && die "Zone $d gibt es schon (Einträge: ghostnode dns eintrag liste $d)."
    tmp=$(mktemp "$DNS_DIR/.rr.XXXXXX")
    if [ -n "$src" ]; then dns_rr_dedupe "$d" < "$src" > "$tmp"; else dns_template "$d" "$v" | dns_rr_dedupe "$d" > "$tmp"; fi
    dns_commit "$d" "$tmp" || { rm -f "$tmp"; die "$DNS_WHY"; }
    rm -f "$tmp"
    printf '%s\n' "$d" >> "$DNS_ZLIST"; sort -u -o "$DNS_ZLIST" "$DNS_ZLIST"; chmod 640 "$DNS_ZLIST"
    dns_write_conf || { sed -i "/^$(printf '%s' "$d" | sed 's/\./\\./g')\$/d" "$DNS_ZLIST"; die "$DNS_WHY"; }
    dns_knot_running && { dns_knotc zone-reload "$d" >/dev/null 2>&1 || true; }
    ok "Zone $d angelegt (Serial $DNS_SERIAL, $(wc -l < "$(dns_rr_file "$d")" | tr -d ' ') Einträge)"
    dns_push_zones || true
    dns_export >/dev/null 2>&1 || true
}
dns_zone_remove() {   # Zone aus Knot nehmen – Zonendatei + Einträge bleiben als Kopie mit Zeitstempel
    local d=$1 ts
    dns_has_zone "$d" || die "Zone $d gibt es hier nicht."
    ts=$(date +%Y%m%d-%H%M%S)
    [ -f "$(dns_zone_file "$d")" ] && cp -p "$(dns_zone_file "$d")" "$DNS_BAK/$d.zone.entfernt-$ts"
    [ -f "$(dns_rr_file "$d")" ] && mv "$(dns_rr_file "$d")" "$DNS_BAK/$d.rr.entfernt-$ts"
    sed -i "/^$(printf '%s' "$d" | sed 's/\./\\./g')\$/d" "$DNS_ZLIST"
    [ -f "$DNS_SECLIST" ] && sed -i "/^$(printf '%s' "$d" | sed 's/\./\\./g')\$/d" "$DNS_SECLIST"
    dns_write_conf || die "$DNS_WHY"
    [ -f "$DNS_BAK/$d.zone.entfernt-$ts" ] && rm -f "$(dns_zone_file "$d")"
    ok "Zone $d entfernt – Kopie: $DNS_BAK/$d.zone.entfernt-$ts (Einträge: $d.rr.entfernt-$ts)"
    dns_push_zones || true
    dns_export >/dev/null 2>&1 || true
}
dns_rr_list() {
    local d=$1 rr; rr=$(dns_rr_file "$d")
    dns_has_zone "$d" || die "Zone $d gibt es hier nicht (Liste: ghostnode dns zone liste)."
    echo "  Zone $d – Serial $(dns_zone_serial "$(dns_zone_file "$d")")$(dns_dnssec_on "$d" && echo ', DNSSEC an')"
    printf '    %-28s %-6s %-6s %s\n' NAME TTL TYP WERT
    dns_ns_set | while read -r ns; do printf '    %-28s %-6s %-6s %s\n' '@' "$DNS_TTL" NS "$(dns_fqdn "$ns") (automatisch)"; done
    [ -f "$rr" ] && while IFS=$'\t' read -r n ttl t v; do printf '    %-28s %-6s %-6s %s\n' "$n" "$ttl" "$t" "$(printf '%s' "$v" | cut -c1-90)"; done < "$rr"
    return 0
}
dns_rr_change() {   # dns_rr_change add|del|aendern DOMAIN NAME TYP [WERT] [NEUWERT] (TTL aus --ttl=)
    local op=$1 d=$2 n=$3 t=$4 v=${5:-} nv=${6:-} ttl rr tmp nn vv nvv cnt
    t=$(printf '%s' "$t" | tr 'a-z' 'A-Z')
    dns_has_zone "$d" || die "Zone $d gibt es hier nicht."
    nn=$(dns_name_norm "$n" "$d") || die "Ungültiger Name „$n“ (z. B. @, www, _dmarc, *.test)."
    case " $DNS_TYPES " in *" $t "*) ;; *) die "Typ $t nicht erlaubt (erlaubt: $DNS_TYPES)." ;; esac
    [ "$t" = NS ] && [ "$nn" = '@' ] && die "NS am Hauptnamen setzt GhostNode selbst (ns1/ns2)."
    ttl=$(dns_opt --ttl || echo "$DNS_TTL"); dns_ttl_ok "$ttl" || die "--ttl: 60 bis 604800 Sekunden"
    rr=$(dns_rr_file "$d"); tmp=$(mktemp "$DNS_DIR/.rr.XXXXXX"); [ -f "$rr" ] && cp "$rr" "$tmp"
    case "$op" in
        add)
            vv=$(dns_rr_norm "$d" "$t" "$v") || { rm -f "$tmp"; die "Ungültiger Wert: $DNS_WHY"; }
            if awk -F'\t' -v n="$nn" -v t="$t" -v v="$vv" '$1==n && $3==t && $4==v {f=1} END{exit !f}' "$tmp"; then rm -f "$tmp"; ok "Eintrag gibt es schon."; return 0; fi
            printf '%s\t%s\t%s\t%s\n' "$nn" "$ttl" "$t" "$vv" >> "$tmp" ;;
        del)
            if [ -n "$v" ]; then vv=$(dns_rr_norm "$d" "$t" "$v") || { rm -f "$tmp"; die "Ungültiger Wert: $DNS_WHY"; }; else vv=""; fi
            cnt=$(awk -F'\t' -v n="$nn" -v t="$t" -v v="$vv" '$1==n && $3==t && (v=="" || $4==v)' "$tmp" | wc -l | tr -d ' ')
            [ "$cnt" -gt 0 ] || { rm -f "$tmp"; die "Kein passender Eintrag ($nn $t${vv:+ $vv})."; }
            awk -F'\t' -v n="$nn" -v t="$t" -v v="$vv" '!($1==n && $3==t && (v=="" || $4==v))' "$tmp" > "$tmp.n"; mv "$tmp.n" "$tmp" ;;
        aendern)
            vv=$(dns_rr_norm "$d" "$t" "$v") || { rm -f "$tmp"; die "Ungültiger alter Wert: $DNS_WHY"; }
            nvv=$(dns_rr_norm "$d" "$t" "$nv") || { rm -f "$tmp"; die "Ungültiger neuer Wert: $DNS_WHY"; }
            awk -F'\t' -v n="$nn" -v t="$t" -v v="$vv" '$1==n && $3==t && $4==v {f=1} END{exit !f}' "$tmp" || { rm -f "$tmp"; die "Alter Eintrag nicht gefunden ($nn $t $vv)."; }
            awk -F'\t' -v OFS='\t' -v n="$nn" -v t="$t" -v v="$vv" -v nv="$nvv" -v ttl="$ttl" '$1==n && $3==t && $4==v {$2=ttl; $4=nv} {print}' "$tmp" > "$tmp.n"; mv "$tmp.n" "$tmp" ;;
        *) rm -f "$tmp"; die "intern: $op" ;;
    esac
    dns_commit "$d" "$tmp" || { rm -f "$tmp"; die "$DNS_WHY"; }
    rm -f "$tmp"
    case "$op" in add) ok "Eintrag $nn $t ${vv} hinzugefügt (Serial $DNS_SERIAL)" ;; del) ok "$cnt Eintrag/Einträge $nn $t entfernt (Serial $DNS_SERIAL)" ;; *) ok "Eintrag $nn $t geändert (Serial $DNS_SERIAL)" ;; esac
    dns_export >/dev/null 2>&1 || true
}

# ---- 🎮 Spiel-Adresse ohne Port (SRV-Helfer): „mc.D“ statt „host:25565“ – ein SRV-Eintrag (RFC 2782) + optional ein CNAME auf den Namen
# Nur Dienste, deren Programm SRV wirklich selbst auflöst (eigene Umsetzung; gelesen zur Orientierung, nicht live geprüft):
#   Minecraft Java  _minecraft._tcp – Minecraft Wiki „Tutorials/Setting up a server“ (SRV-Auflösung, solange kein Port angegeben ist)
#   TeamSpeak 3     _ts3._udp       – TeamSpeak-Wissensdatenbank „DNS SRV records“ (der Client fragt _ts3._udp.<Name>)
#   Mumble          _mumble._tcp    – Mumble-Wiki „Murmur / SRV records“ (Client fragt _mumble._tcp.<Name>)
# NICHT: Minecraft Bedrock und die meisten Steam-Spiele (Valheim, Rust, ARK, CS2 …) – dort bleibt der Port nötig.
dns_spiel_dienst() { case "${1:-}" in minecraft) echo _minecraft._tcp ;; ts3) echo _ts3._udp ;; mumble) echo _mumble._tcp ;; *) return 1 ;; esac; }
dns_spiel_label() { case "${1:-}" in _minecraft._tcp) echo Minecraft ;; _ts3._udp) echo TeamSpeak\ 3 ;; _mumble._tcp) echo Mumble ;; *) echo "$1" ;; esac; }
dns_spiel_zone() {   # dns_spiel_zone VOLLER-NAME → längste eigene Zone, unter der der Name liegt (sonst Rückgabe 1)
    local n=$1 z best=""
    while read -r z; do [ -n "$z" ] || continue; if [ "$n" = "$z" ] || [[ "$n" == *".$z" ]]; then [ "${#z}" -gt "${#best}" ] && best=$z; fi; done < <(dns_zones)
    [ -n "$best" ] && echo "$best"
}
dns_spiel_full() {   # dns_spiel_full DOMAIN ZIEL → voller Name ohne Punkt („@“ = Domain, relativ = darunter, sonst wie angegeben)
    case "$2" in '@') echo "$1" ;; *.) echo "${2%.}" ;; *) echo "$2.$1" ;; esac
}
dns_spiel_target() {   # dns_spiel_target DOMAIN ZIEL → Ziel für den SRV-Wert (relativ oder voller Name mit Punkt), sonst Rückgabe 1 (Grund auf stdout)
    local d=$1 t; t=$(printf '%s' "${2:-}" | tr 'A-Z' 'a-z')
    case "$t" in *.|'@') ;; "$d") t="$d." ;; *".$d") t="$t." ;; *.*) echo "Ziel „$2“: Namen außerhalb der Zone mit Punkt am Ende angeben (z. B. host.anbieter.example.)"; return 1 ;; esac
    t=$(dns_target_norm "$t" "$d") || { echo "Ungültiges Ziel „$2“"; return 1; }
    echo "$t"
}
dns_spiel_add() {   # dns_spiel_add NAME DIENST ZIEL PORT [--prio=N] [--gewicht=N] [--ttl=N] [--ohne-cname] – ein Zonen-Commit (SRV + ggf. CNAME)
    local fq dienst=${2:-} ziel=${3:-} port=${4:-} d nn svc own tgt prio gew ttl rr tmp x have cn=0 note="" tfull
    fq=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z'); fq=${fq%.}
    dns_need_primary
    dns_domain_ok "$fq" || die "Aufruf: ghostnode dns spiel NAME DIENST ZIEL PORT [--ohne-cname]   (NAME voll, z. B. mc.beispiel.org)"
    svc=$(dns_spiel_dienst "$dienst") || die "Unbekannter Dienst „$dienst“ (erlaubt: minecraft, ts3, mumble). Minecraft Bedrock und die meisten Steam-Spiele (Valheim, Rust, ARK, CS2 …) kennen kein SRV – dort bleibt der Port nötig."
    d=$(dns_spiel_zone "$fq") || die "Für $fq gibt es hier keine Zone (ghostnode dns zone liste)."
    nn=$(dns_name_norm "$fq" "$d") || die "Ungültiger Name „$fq“."
    case "$nn" in _*|*'*'*) die "Ungültiger Name „$nn“ (kein „_“ am Anfang, kein Platzhalter)." ;; esac
    { [[ "$port" =~ ^[1-9][0-9]{0,4}$ ]] && [ "$port" -le 65535 ]; } || die "Port: 1 bis 65535."
    prio=$(dns_opt --prio || echo 0); gew=$(dns_opt --gewicht || echo 5); ttl=$(dns_opt --ttl || echo "$DNS_TTL")
    for x in "$prio" "$gew"; do { [[ "$x" =~ ^(0|[1-9][0-9]{0,4})$ ]] && [ "$x" -le 65535 ]; } || die "Priorität/Gewicht: 0 bis 65535."; done
    dns_ttl_ok "$ttl" || die "--ttl: 60 bis 604800 Sekunden"
    tgt=$(dns_spiel_target "$d" "$ziel") || die "$tgt"
    if [ "$nn" = '@' ]; then own=$svc; else own=$svc.$nn; fi
    rr=$(dns_rr_file "$d"); tmp=$(mktemp "$DNS_DIR/.rr.XXXXXX"); [ -f "$rr" ] && cp "$rr" "$tmp"
    x=$(dns_rr_norm "$d" SRV "$prio $gew $port $tgt") || { rm -f "$tmp"; die "Ungültiger Wert: $DNS_WHY"; }
    # Konflikte nie still überschreiben: gleicher Eintrag = nichts zu tun, anderer SRV/CNAME am Namen = Abbruch mit Hinweis
    if awk -F'\t' -v n="$own" -v v="$x" '$1==n && $3=="SRV" && $4==v {f=1} END{exit !f}' "$tmp"; then rm -f "$tmp"; ok "Spiel-Adresse $fq gibt es schon."; return 0; fi
    have=$(awk -F'\t' -v n="$own" '$1==n && $3=="SRV" {print $4; exit}' "$tmp")
    [ -z "$have" ] || { rm -f "$tmp"; die "Konflikt: $own hat schon einen SRV-Eintrag ($have) – erst löschen: ghostnode dns eintrag del $d $own SRV"; }
    if awk -F'\t' -v n="$own" '$1==n && $3=="CNAME" {f=1} END{exit !f}' "$tmp"; then rm -f "$tmp"; die "Konflikt: $own ist ein CNAME – daneben darf es keinen SRV-Eintrag geben."; fi
    case "$tgt" in
        *.|'@') ;;
        *) if awk -F'\t' -v n="$tgt" '$1==n && $3=="CNAME" {f=1} END{exit !f}' "$tmp"; then rm -f "$tmp"; die "Ziel $tgt ist ein CNAME – das SRV-Ziel muss ein Name mit A/AAAA sein (RFC 2782)."; fi
           awk -F'\t' -v n="$tgt" '$1==n && ($3=="A" || $3=="AAAA") {f=1} END{exit !f}' "$tmp" || note="Hinweis: Ziel $tgt hat in der Zone keinen A/AAAA-Eintrag." ;;
    esac
    printf '%s\t%s\tSRV\t%s\n' "$own" "$ttl" "$x" >> "$tmp"
    # CNAME auf den Namen selbst (für Clients ohne SRV), nur wenn dort noch nichts steht, das daneben nicht erlaubt ist
    if [ "$nn" != '@' ] && ! dns_flag --ohne-cname && [ "$tgt" != "$nn" ]; then
        if awk -F'\t' -v n="$nn" '$1==n {f=1} END{exit !f}' "$tmp"; then note="${note:+$note }Der Name $nn hat schon Einträge – kein CNAME angelegt (nichts überschrieben)."
        else printf '%s\t%s\tCNAME\t%s\n' "$nn" "$ttl" "$tgt" >> "$tmp"; cn=1; fi
    fi
    dns_commit "$d" "$tmp" || { rm -f "$tmp"; die "$DNS_WHY"; }
    rm -f "$tmp"
    tfull=$(dns_spiel_full "$d" "$tgt")
    ok "Spiel-Adresse $fq → $tfull:$port ($(dns_spiel_label "$svc"))$([ "$cn" = 1 ] && echo ", CNAME $nn → $tgt") angelegt (Serial $DNS_SERIAL)"
    [ -z "$note" ] || warn "$note"
    dns_export >/dev/null 2>&1 || true
}
dns_spiel_ziel_file() { echo "$DNS_DIR/spiel-ziel"; }
dns_spiel_free() {   # dns_spiel_free ZONE SRV-NAME BASIS → erster freier Name: BASIS, BASIS2, BASIS3 … (frei = kein SRV dort und der Name selbst ohne Einträge)
    local d=$1 svc=$2 b=$3 rr i=1 n; rr=$(dns_rr_file "$d")
    while :; do
        if [ "$i" = 1 ]; then n=$b; else n=$b$i; fi
        if ! { [ -f "$rr" ] && awk -F'\t' -v a="$n" -v s="$svc.$n" '$1==a || $1==s {f=1} END{exit !f}' "$rr"; }; then echo "$n"; return 0; fi
        i=$((i + 1)); [ "$i" -le 99 ] || return 1
    done
}
dns_spiel_auto() {   # dns_spiel_auto DIENST PORT [--zone=D] [--name=N] [--ziel=Z] – nur Spiel + Port nötig, der Rest sind Vorgaben
    local dienst=${1:-} port=${2:-} svc d z n ziel c base rr zl
    dns_need_primary
    svc=$(dns_spiel_dienst "$dienst") || die "Unbekannter Dienst „$dienst“ (erlaubt: minecraft, ts3, mumble). Minecraft Bedrock und die meisten Steam-Spiele (Valheim, Rust, ARK, CS2 …) kennen kein SRV – dort bleibt der Port nötig."
    d=$(dns_opt --zone || true)
    if [ -z "$d" ]; then
        zl=$(dns_zones | head -2); [ "$(printf '%s\n' "$zl" | grep -c .)" = 1 ] || die "Mehrere (oder keine) Zonen – --zone=DOMAIN angeben (ghostnode dns zone liste)."
        d=$zl
    fi
    d=$(printf '%s' "$d" | tr 'A-Z' 'a-z'); dns_has_zone "$d" || die "Zone $d gibt es hier nicht."
    rr=$(dns_rr_file "$d")
    ziel=$(dns_opt --ziel || true)
    [ -n "$ziel" ] || { [ -f "$(dns_spiel_ziel_file)" ] && ziel=$(head -1 "$(dns_spiel_ziel_file)"); }
    if [ -z "$ziel" ] && [ -f "$rr" ]; then for c in node2 node play game; do awk -F'\t' -v n="$c" '$1==n && ($3=="A" || $3=="AAAA") {f=1} END{exit !f}' "$rr" && { ziel=$c; break; }; done; fi
    [ -n "$ziel" ] || die "Kein Standard-Ziel bekannt – einmal angeben: ghostnode dns spiel ziel node2   (oder --ziel=node2)."
    n=$(dns_opt --name || true)
    if [ -z "$n" ]; then
        case "$svc" in _minecraft._tcp) base=mc ;; _ts3._udp) base=ts ;; *) base=mumble ;; esac
        n=$(dns_spiel_free "$d" "$svc" "$base") || die "Kein freier Name (${base}2 … ${base}99 belegt)."
    fi
    dns_spiel_add "$n.$d" "$dienst" "$ziel" "$port"
}
dns_spiel_list() {   # alle SRV-Spiel-Adressen aller Zonen: „mc.D → ziel:port (Dienst)“
    local z rr own t v p w port tgt svc nm any=0
    while read -r z; do
        [ -n "$z" ] || continue
        rr=$(dns_rr_file "$z"); [ -f "$rr" ] || continue
        while IFS=$'\t' read -r own _ t v; do
            [ "$t" = SRV ] || continue
            case "$own" in _minecraft._tcp|_minecraft._tcp.*) svc=_minecraft._tcp ;; _ts3._udp|_ts3._udp.*) svc=_ts3._udp ;; _mumble._tcp|_mumble._tcp.*) svc=_mumble._tcp ;; *) continue ;; esac
            nm=${own#"$svc"}; nm=${nm#.}; if [ -n "$nm" ]; then nm=$nm.$z; else nm=$z; fi
            read -r p w port tgt <<<"$v"
            printf '  %s → %s:%s (%s)\n' "$nm" "$(dns_spiel_full "$z" "$tgt")" "$port" "$(dns_spiel_label "$svc")"; any=1
        done < "$rr"
    done < <(dns_zones)
    [ "$any" = 1 ] || echo "  Noch keine Spiel-Adresse (ghostnode dns spiel NAME DIENST ZIEL PORT)."
    return 0
}
dns_spiel_check() {   # dns_spiel_check NAME DIENST → SRV + Ziel (A/AAAA) auf ns1 (und ns2) wie ein Spieler-Client es auflöst
    local fq dienst=${2:-} svc d own nn ip out rc vals ttl v p w port tgt got4 got6
    fq=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z'); fq=${fq%.}
    dns_need_primary
    dns_domain_ok "$fq" || die "Aufruf: ghostnode dns spiel pruefen NAME DIENST"
    svc=$(dns_spiel_dienst "$dienst") || die "Unbekannter Dienst „$dienst“ (erlaubt: minecraft, ts3, mumble)."
    d=$(dns_spiel_zone "$fq") || die "Für $fq gibt es hier keine Zone."
    nn=$(dns_name_norm "$fq" "$d") || die "Ungültiger Name."
    if [ "$nn" = '@' ]; then own=$svc.$d.; else own=$svc.$fq.; fi
    step "Spiel-Adresse prüfen: $fq ($(dns_spiel_label "$svc"))"
    for ip in "$DNS_IP4" ${DNS_PEER_IP:+"$DNS_PEER_IP"}; do
        rc=0; out=$(dns_q "$ip" "$own" SRV) || rc=$?
        if [ "$rc" = 3 ]; then fail "$ip: $own gibt es nicht (SRV-Eintrag fehlt)"; continue; fi
        [ "$rc" = 0 ] || { fail "$ip: keine Antwort auf $own"; continue; }
        vals=$(dns_answer_vals "$own" SRV <<<"$out")
        [ -n "$vals" ] || { fail "$ip: kein SRV-Eintrag für $own"; continue; }
        while IFS=$'\t' read -r ttl v; do
            read -r p w port tgt <<<"$v"
            ok "$ip: $own → $tgt Port $port (Priorität $p, Gewicht $w)"
            got4=$(dns_q "$ip" "$tgt" A | dns_answer_vals "$tgt" A | cut -f2 | paste -sd' ' -) || got4=""
            got6=$(dns_q "$ip" "$tgt" AAAA | dns_answer_vals "$tgt" AAAA | cut -f2 | paste -sd' ' -) || got6=""
            if [ -n "$got4$got6" ]; then ok "$ip: Ziel $tgt → ${got4}${got4:+ }${got6}"
            else fail "$ip: Ziel $tgt hat keine A/AAAA-Antwort (SRV-Ziel muss auflösbar und kein CNAME sein)"; fi
        done <<<"$vals"
    done
    if [ "$nn" != '@' ]; then
        out=$(dns_q "$DNS_IP4" "$fq." A) || out=""
        if [ -n "$(dns_answer_vals "$fq." A <<<"$out")" ] || [ -n "$(dns_q "$DNS_IP4" "$fq." CNAME | dns_answer_vals "$fq." CNAME)" ]; then ok "Name $fq löst auch ohne SRV auf (für Clients ohne SRV-Unterstützung)"
        else warn "Name $fq selbst löst nicht auf (nur mit SRV-Unterstützung nutzbar – Bedrock/Steam-Spiele brauchen A/CNAME + Port)"; fi
    fi
    echo "  Von außen prüfen (nach der Umstellung beim Registrar): dig +short SRV $own"
    return 0
}

# ---- Import (BIND-Format, z. B. Export aus dem netcup-CCP) – Parser ohne eval, nur bekannte Typen
dns_parse_bind() {   # dns_parse_bind DOMAIN DATEI → „NAME<TAB>TTL<TAB>TYP<TAB>WERT“ (roh); Hinweise auf stderr (nur Zeilennummern)
    python3 -I - "$1" "$2" <<'PY'
import sys, re
dom, path = sys.argv[1].lower().rstrip('.') + '.', sys.argv[2]
origin, ttl, last = dom, 3600, '@'
TYPES = {'A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS', 'SOA'}
def toks(s):
    out, cur, q, i = [], '', False, 0
    while i < len(s):
        c = s[i]
        if q:
            if c == '\\' and i + 1 < len(s): cur += s[i:i+2]; i += 2; continue
            cur += c
            if c == '"': q = False
        elif c == '"': q = True; cur += c
        elif c == ';': break
        elif c in ' \t':
            if cur: out.append(cur); cur = ''
        else: cur += c
        i += 1
    if cur: out.append(cur)
    return out
raw = open(path, 'rb').read(262144).decode('utf-8', 'replace').splitlines()
lines, buf, depth, start = [], [], 0, 0
for no, l in enumerate(raw, 1):
    t = toks(l)
    if not buf: start = no; lead = l[:1] in (' ', '\t')
    for x in t:
        if x == '(' : depth += 1; continue
        if x == ')': depth -= 1; continue
        if x.startswith('(') and not x.startswith('"'): depth += 1; x = x[1:]
        if x.endswith(')') and not x.endswith('")'): depth -= 1; x = x[:-1]
        if x: buf.append(x)
    if depth <= 0 and buf is not None:
        if buf: lines.append((start, lead, buf))
        buf, depth = [], 0
def absname(n):
    n = n.lower()
    if n == '@': return origin
    return n if n.endswith('.') else n + '.' + origin
skipped = 0
for no, lead, t in lines:
    if t[0].upper() == '$ORIGIN' and len(t) > 1: origin = absname(t[1]); continue
    if t[0].upper() == '$TTL' and len(t) > 1 and t[1].isdigit(): ttl = int(t[1]); continue
    if t[0].startswith('$'): print('Zeile %d: %s nicht unterstützt – übersprungen' % (no, t[0][:10]), file=sys.stderr); continue
    i = 0
    if lead: name = last
    else: name = absname(t[0]); i = 1
    last = name; rttl = ttl
    while i < len(t) and (t[i].isdigit() or t[i].upper() in ('IN', 'CH', 'HS')):
        if t[i].isdigit(): rttl = int(t[i])
        i += 1
    if i >= len(t): continue
    typ = t[i].upper(); data = t[i+1:]
    if typ not in TYPES:
        print('Zeile %d: Typ %s nicht unterstützt – übersprungen' % (no, typ[:10]), file=sys.stderr); skipped += 1; continue
    if typ == 'SOA': continue
    if name != dom and not name.endswith('.' + dom):
        print('Zeile %d: Name liegt nicht in %s – übersprungen' % (no, dom.rstrip('.')), file=sys.stderr); continue
    rel = '@' if name == dom else name[:-len(dom) - 1]
    if typ == 'TXT':
        parts = []
        for x in data:
            if x.startswith('"') and x.endswith('"') and len(x) >= 2: parts.append(x[1:-1])
            else: parts.append(x)
        val = ''.join(parts)
        if '\\' in val: print('Zeile %d: TXT mit Escape-Zeichen – übersprungen' % no, file=sys.stderr); continue
    else:
        data = [absname(x) if (typ in ('CNAME', 'NS') and k == 0) or (typ == 'MX' and k == 1) or (typ == 'SRV' and k == 3) else x for k, x in enumerate(data)]
        val = ' '.join(data)
    print('%s\t%d\t%s\t%s' % (rel, rttl, typ, val))
PY
}
dns_rr_from_raw() {   # stdin „NAME TTL TYP WERT“ (roh, voll) → geprüfte Zeilen; NS am Hauptnamen entfällt; Fehler zählen
    local d=$1 n ttl t v nn vv bad=0
    while IFS=$'\t' read -r n ttl t v; do
        [ -n "$n" ] || continue
        [ "$t" = NS ] && [ "$n" = '@' ] && continue
        [[ "$ttl" =~ ^[0-9]+$ ]] || ttl=$DNS_TTL
        [ "$ttl" -lt 60 ] && ttl=60; [ "$ttl" -gt 604800 ] && ttl=604800
        nn=$(dns_name_norm "$n" "$d") || { echo "  übersprungen (Name): $(printf '%s' "$n" | cut -c1-60)" >&2; bad=$((bad + 1)); continue; }
        vv=$(dns_rr_norm "$d" "$t" "$v") || { echo "  übersprungen ($nn $t): $DNS_WHY" >&2; bad=$((bad + 1)); continue; }
        printf '%s\t%s\t%s\t%s\n' "$nn" "$ttl" "$t" "$vv"
    done
    return 0
}
dns_import() {   # ghostnode dns import D --datei=zone.txt | --web-datei=ID (aus der Zentrale)
    local d=$1 f id src tmp raw
    dns_domain_ok "$d" || die "Aufruf: ghostnode dns import DOMAIN --datei=/root/zone.txt"
    command -v python3 >/dev/null 2>&1 || die "python3 fehlt (für das Einlesen der Zonendatei)."
    install -d -m 0700 "$DNS_DIR/.import"
    src=$(mktemp "$DNS_DIR/.import/src.XXXXXX")
    if id=$(dns_opt --web-datei); then
        [[ "$id" =~ ^[0-9a-f]{16}$ ]] || { rm -f "$src"; die "Ungültige Datei-Kennung."; }
        f="$DNS_UPLOAD_DIR/dnsimport-$id.zone"
        [ -f "$f" ] && [ ! -L "$f" ] || { rm -f "$src"; die "Hochgeladene Datei nicht gefunden (abgelaufen?)."; }
        cp -P -- "$f" "$src" 2>/dev/null; rm -f -- "$f"
        [ -f "$src" ] && [ ! -L "$src" ] || { rm -f "$src"; die "Hochgeladene Datei ist keine normale Datei."; }
    else
        f=$(dns_opt --datei) || { rm -f "$src"; die "Aufruf: ghostnode dns import $d --datei=/root/zone.txt"; }
        [ -f "$f" ] && [ ! -L "$f" ] || { rm -f "$src"; die "Datei nicht gefunden: $f"; }
        cp -- "$f" "$src"
    fi
    [ "$(stat -c %s "$src")" -le 262144 ] || { rm -f "$src"; die "Datei zu groß (höchstens 256 KB)."; }
    tmp=$(mktemp "$DNS_DIR/.import/rr.XXXXXX")
    step "Zonendatei für $d einlesen"
    raw=$(dns_parse_bind "$d" "$src") || { rm -f "$src" "$tmp"; die "Zonendatei ließ sich nicht lesen."; }
    rm -f "$src"
    printf '%s\n' "$raw" | dns_rr_from_raw "$d" | dns_rr_dedupe "$d" > "$tmp"
    [ -s "$tmp" ] || { rm -f "$tmp"; die "Keine gültigen Einträge gefunden."; }
    ok "$(wc -l < "$tmp" | tr -d ' ') Einträge gelesen (NS/SOA ersetzt durch $(dns_ns_set | paste -sd/ -))"
    if dns_has_zone "$d"; then dns_commit "$d" "$tmp" || { rm -f "$tmp"; die "$DNS_WHY"; }; ok "Zone $d ersetzt (Serial $DNS_SERIAL, alte Fassung gesichert in $DNS_BAK)"; rm -f "$tmp"; dns_export >/dev/null 2>&1 || true
    else dns_zone_add "$d" leer "$tmp"; rm -f "$tmp"; fi
}

# ---- Übernahme der aktuell öffentlichen Einträge (z. B. netcup-DNS, kein AXFR möglich)
DNS_TAKE_NAMES="@ www mail post smtp imap pop pop3 webmail autoconfig autodiscover mx ftp sftp cdn static img media files api app dev test staging beta status shop blog forum wiki docs hilfe help support kontakt login auth sso id account discord bot hr turn voice mumble ts ts3 teamspeak panel social mastodon mcp privat cloud git code vpn live search db pma admin dashboard mc minecraft atm9 atm10 atm11 atm12 play game games server srv node ns1 ns2 dns mta-sts _mta-sts _dmarc _smtp._tls _imaps._tcp _imap._tcp _pop3s._tcp _pop3._tcp _submissions._tcp _submission._tcp _autodiscover._tcp _caldavs._tcp _carddavs._tcp _minecraft._tcp _ts3._udp"
DNS_TAKE_DKIM="default dkim mail google selector1 selector2 k1 s1 s2 key1 sig1 mxvault"
DNS_TAKE_SUBSRV="_minecraft._tcp _ts3._udp"
DNS_TAKE_TYPES="A AAAA CNAME MX TXT SRV CAA NS"
dns_kdig() { kdig "$@"; }
dns_q() {   # dns_q SERVER NAME TYP → Antwortzeilen „name ttl IN TYP daten“ (nur Antwort); Rückgabe 3 = NXDOMAIN
    local out
    out=$(dns_kdig "@$1" +norec +timeout=3 +retry=1 +noall +header +answer "$2" "$3" 2>/dev/null) || return 1
    grep -q 'status: NXDOMAIN' <<<"$out" && return 3
    grep -vE '^(;|$)' <<<"$out" || true
    return 0
}
dns_answer_vals() {   # stdin Antwortzeilen → „TTL<TAB>WERT“ für genau NAME und TYP
    awk -v n="$1" -v t="$2" 'tolower($1)==tolower(n) && $4==t { v=""; for (i=5;i<=NF;i++) v = v (i>5?" ":"") $i; print $2 "\t" v }'
}
dns_take_raw() {   # dns_take_raw DOMAIN SERVER NAME… → „NAME<TAB>TTL<TAB>TYP<TAB>WERT“ (voll) für alle Typen
    local d=$1 s=$2 n fq t out rc; shift 2
    for n in "$@"; do
        if [ "$n" = '@' ]; then fq="$d."; else fq="$n.$d."; fi
        for t in $DNS_TAKE_TYPES; do
            rc=0; out=$(dns_q "$s" "$fq" "$t") || rc=$?
            [ "$rc" = 3 ] && break          # Name gibt es nicht → übrige Typen sparen
            [ "$rc" = 0 ] || continue
            dns_answer_vals "$fq" "$t" <<<"$out" | while IFS=$'\t' read -r ttl v; do
                [ "$t" = TXT ] && v=$(printf '%s' "$v" | sed -E 's/^"//; s/"$//; s/" +"//g')
                [ "$t" = CAA ] && v=$(printf '%s' "$v" | sed -E 's/"//g')
                printf '%s\t%s\t%s\t%s\n' "$n" "$ttl" "$t" "$v"
            done
        done
    done
}
dns_current_ns() {   # öffentlich eingetragene Nameserver der Domain (ohne die eigenen)
    dns_kdig +short +timeout=3 +retry=1 "$1" NS 2>/dev/null | tr 'A-Z' 'a-z' | sed 's/\.$//' | grep -vxF -e "${DNS_NS1:-x}" -e "${DNS_NS2:-x}" | grep -E '^[a-z0-9.-]+$' | head -3 || true   # keine fremden NS = kein Fehler
}
dns_takeover() {   # ghostnode dns uebernehmen D [--namen=a,b] [--von=NS] [--aktivieren] [--aus-vorschau]
    local d=$1 src qnames="" extra loc n s wc rnd probe w tmp prev meta keep sel val known cnt=0 skipped=""
    dns_domain_ok "$d" || die "Aufruf: ghostnode dns uebernehmen DOMAIN [--namen=a,b,c] [--aktivieren]"
    install -d -m 0750 "$DNS_PREV"
    prev="$DNS_PREV/$d.tsv"; meta="$DNS_PREV/$d.meta"
    if dns_flag --aus-vorschau; then
        [ -f "$prev" ] && [ $(( $(date +%s) - $(stat -c %Y "$prev") )) -le 86400 ] || die "Keine (frische) Vorschau für $d – zuerst: ghostnode dns uebernehmen $d"
    else
        s=$(dns_opt --von || true)
        [ -n "$s" ] || s=$(dns_current_ns "$d" | head -1)
        [ -n "$s" ] && dns_domain_ok "$s" || die "Keinen fremden Nameserver für $d gefunden (schon umgestellt?) – mit --von=ns.anbieter.example angeben."
        step "Einträge von $s übernehmen (Vorschau)"
        extra=$(dns_opt --namen || true)
        qnames=$DNS_TAKE_NAMES
        for n in $(printf '%s' "$extra" | tr ',' ' '); do n=$(dns_name_norm "$n" "$d") && [ "$n" != '*' ] && qnames="$qnames $n" || warn "--namen: „$(printf '%s' "$n" | cut -c1-40)“ ungültig – übersprungen"; done
        loc=$( { dns_server_names "$d"; dns_mail_records "$d" | cut -f1; dns_local_dkim "$d" | awk -F'\t' '{print $1 "._domainkey"}'; dns_rel_of "${DNS_NS1:-}" "$d"; dns_rel_of "${DNS_NS2:-}" "$d"; } 2>/dev/null | grep -v '^@$' | sort -u)
        qnames="$qnames $loc"
        for sel in $DNS_TAKE_DKIM ${MAIL_DKIM_SELECTOR:-}; do qnames="$qnames $sel._domainkey"; done
        qnames=$(printf '%s\n' $qnames | awk '!s[$0]++' | tr '\n' ' ')
        tmp=$(mktemp "$DNS_PREV/.raw.XXXXXX")
        # Platzhalter (*) erkennen: zufälliger Name, den es nicht geben kann
        rnd="gn-probe-$(rand 10 | tr 'A-Z' 'a-z')"
        dns_take_raw "$d" "$s" "$rnd" | sed "s/^$rnd\t/*\t/" > "$tmp.wc"
        wc=0; [ -s "$tmp.wc" ] && wc=1
        dns_take_raw "$d" "$s" $qnames > "$tmp.all"
        # Unternamen mit typischen SRV-Einträgen (z. B. _minecraft._tcp.<server>) für jeden gefundenen Namen
        for n in $(awk -F'\t' '$1!="@" && $1 !~ /^_/ && ($3=="A"||$3=="AAAA"||$3=="CNAME") {print $1}' "$tmp.all" | sort -u); do
            for probe in $DNS_TAKE_SUBSRV; do
                { dns_q "$s" "$probe.$n.$d." SRV 2>/dev/null || true; } | dns_answer_vals "$probe.$n.$d." SRV | while IFS=$'\t' read -r w val; do printf '%s\t%s\tSRV\t%s\n' "$probe.$n" "$w" "$val"; done
            done
        done >> "$tmp.all"
        # Namen, die nur der Platzhalter beantwortet (gleiche Antwort wie *), nicht einzeln übernehmen – außer sie haben Unter-Einträge,
        # stehen in --namen oder in der Einrichtung dieses Servers
        known=" $(printf '%s' "$extra" | tr ',' ' ') $loc "
        : > "$tmp.keep"
        if [ "$wc" = 1 ]; then
            cut -f3,4 "$tmp.wc" | sort > "$tmp.wcset"
            for n in $(cut -f1 "$tmp.all" | sort -u); do
                [ "$n" = '@' ] && { awk -F'\t' -v n="$n" '$1==n' "$tmp.all" >> "$tmp.keep"; continue; }
                if [[ "$known" != *" $n "* ]] && ! awk -F'\t' -v n="$n" 'length($1) > length(n) && substr($1, length($1) - length(n)) == "." n {f=1} END{exit !f}' "$tmp.all" && cmp -s <(awk -F'\t' -v n="$n" '$1==n {print $3 "\t" $4}' "$tmp.all" | sort) "$tmp.wcset"; then
                    skipped="$skipped $n"; continue
                fi
                awk -F'\t' -v n="$n" '$1==n' "$tmp.all" >> "$tmp.keep"
            done
            cat "$tmp.wc" >> "$tmp.keep"
        else cp "$tmp.all" "$tmp.keep"; fi
        # NS am Hauptnamen und SOA ersetzt das Script; DKIM bevorzugt vom Server (Mailcow/rspamd) statt aus dem DNS
        dns_local_dkim "$d" | while IFS=$'\t' read -r sel val; do printf '%s._domainkey\t%s\tTXT\t%s\n' "$sel" "$DNS_TTL" "$val"; done > "$tmp.dkim"
        if [ -s "$tmp.dkim" ]; then
            awk -F'\t' 'NR==FNR {s[$1]=1; next} !($3=="TXT" && s[$1])' "$tmp.dkim" "$tmp.keep" > "$tmp.k2"; cat "$tmp.dkim" >> "$tmp.k2"; mv "$tmp.k2" "$tmp.keep"
        fi
        dns_rr_from_raw "$d" < "$tmp.keep" 2> "$tmp.err" | dns_rr_dedupe "$d" > "$prev.tmp"
                { printf 'quelle=%s\nzeit=%s\nplatzhalter=%s\nabgedeckt=%s\n' "$s" "$(date +%s)" "$wc" "$(printf '%s' "$skipped" | sed 's/^ //' | tr ' ' ',')"
          sed 's/^ *//; s/^/fehler=/' "$tmp.err" | head -20; } > "$meta.tmp"
        mv "$prev.tmp" "$prev"; mv "$meta.tmp" "$meta"; chmod 640 "$prev" "$meta"
        rm -f "$tmp" "$tmp".*
    fi
    dns_take_show "$d"
    local doit=0 a
    dns_flag --aktivieren && doit=1
    if [ "$doit" = 0 ] && [ -t 0 ] && [ -t 1 ]; then read -r -p "  Diese Einträge jetzt als Zone $d aktivieren? [j/N] " a; case "$a" in j|J|ja|y|Y) doit=1 ;; esac; fi
    if [ "$doit" != 1 ]; then echo "  Nichts aktiviert. Aktivieren: ghostnode dns uebernehmen $d --aus-vorschau --aktivieren"; dns_export >/dev/null 2>&1 || true; return 0; fi
    [ -s "$prev" ] || die "Vorschau ist leer – nichts zu aktivieren."
    if dns_has_zone "$d"; then dns_commit "$d" "$prev" || die "$DNS_WHY"; ok "Zone $d aus der Vorschau übernommen (Serial $DNS_SERIAL, alte Fassung in $DNS_BAK)"; dns_export >/dev/null 2>&1 || true
    else dns_zone_add "$d" leer "$prev"; fi
    echo "  Wirksam erst, wenn beim Registrar die Nameserver umgestellt sind – Schritte: ghostnode dns pruefen $d"
}
dns_take_show() {   # Vorschau mit Vergleich zur aktiven Zone
    local d=$1 prev="$DNS_PREV/$1.tsv" meta="$DNS_PREV/$1.meta" cur st n w t v
    cur=$(dns_rr_file "$d")
    echo "  Vorschau für $d (Quelle: $(sed -n 's/^quelle=//p' "$meta" 2>/dev/null)) – NS/SOA werden durch $(dns_ns_set | paste -sd/ -) ersetzt:"
    printf '    %-9s %-26s %-6s %-6s %s\n' STAND NAME TTL TYP WERT
    while IFS=$'\t' read -r n w t v; do
        if [ ! -f "$cur" ]; then st=neu
        elif awk -F'\t' -v n="$n" -v t="$t" -v v="$v" '$1==n && $3==t && $4==v {f=1} END{exit !f}' "$cur"; then st=gleich
        elif awk -F'\t' -v n="$n" -v t="$t" '$1==n && $3==t {f=1} END{exit !f}' "$cur"; then st=anders
        else st=neu; fi
        printf '    %-9s %-26s %-6s %-6s %s\n' "$st" "$n" "$w" "$t" "$(printf '%s' "$v" | cut -c1-70)"
    done < "$prev"
    [ -f "$cur" ] && awk -F'\t' 'NR==FNR {k[$1 "\t" $3 "\t" $4]=1; next} !(($1 "\t" $3 "\t" $4) in k) {printf "    %-9s %-26s %-6s %-6s %s\n", "entfällt", $1, $2, $3, substr($4, 1, 70)}' "$prev" "$cur"
    v=$(sed -n 's/^abgedeckt=//p' "$meta" 2>/dev/null); [ -n "$v" ] && echo "  Nur vom Platzhalter * beantwortet (nicht einzeln übernommen): $v"
    { grep '^fehler=' "$meta" 2>/dev/null || true; } | sed 's/^fehler=/  ⚠ /'
    echo "  ⚠ Nur Namen aus der Suchliste werden gefunden (kein AXFR beim Anbieter). Fehlt etwas aus dessen Verwaltung: --namen=name1,name2"
    return 0
}

# ---- DNSSEC
dns_ds() { keymgr -c "$KNOT_CONF" "$1" ds 2>/dev/null | grep -E "^$1\.? +(IN +)?DS +[0-9]+ 13 2 [0-9a-fA-F]+$" || true; }
dns_dnssec() {   # ghostnode dns dnssec an|aus|status D
    local op=$1 d=$2 a
    dns_has_zone "$d" || die "Zone $d gibt es hier nicht."
    case "$op" in
        status)
            if dns_dnssec_on "$d"; then echo "  DNSSEC für $d: an (ECDSAP256SHA256, ZSK-Wechsel automatisch alle 30 Tage, KSK fest)"
                echo "  DS-Eintrag für den Registrar (einer genügt – SHA-256, Typ 2):"; dns_ds "$d" | sed 's/^/    /'
                echo "  Nach dem Eintragen beim Registrar (und sichtbar im DNS): knotc zone-ksk-submitted $d"
            else echo "  DNSSEC für $d: aus  (einschalten: ghostnode dns dnssec an $d)"; fi ;;
        an)
            dns_dnssec_on "$d" && { ok "DNSSEC für $d ist schon an."; dns_dnssec status "$d"; return 0; }
            printf '%s\n' "$d" >> "$DNS_SECLIST"; sort -u -o "$DNS_SECLIST" "$DNS_SECLIST"; chmod 640 "$DNS_SECLIST"
            dns_write_conf || { sed -i "/^$(printf '%s' "$d" | sed 's/\./\\./g')\$/d" "$DNS_SECLIST"; die "$DNS_WHY"; }
            dns_knot_running && { dns_knotc zone-reload "$d" >/dev/null 2>&1 || true; sleep 2; }
            ok "DNSSEC für $d eingeschaltet – Knot signiert automatisch"
            dns_dnssec status "$d"
            echo "  Reihenfolge: erst wenn die Nameserver beim Registrar umgestellt sind, den DS-Eintrag dort eintragen." ;;
        aus)
            dns_dnssec_on "$d" || { ok "DNSSEC für $d ist schon aus."; return 0; }
            if ! dns_flag --ja; then
                warn "Erst den DS-Eintrag beim Registrar löschen und 48 Stunden warten – sonst ist $d für prüfende Resolver nicht mehr erreichbar."
                [ -t 0 ] || die "Bestätigen mit: ghostnode dns dnssec aus $d --ja"
                read -r -p "  DS beim Registrar entfernt und 48 h gewartet? [j/N] " a; case "$a" in j|J|ja) ;; *) die "Abgebrochen." ;; esac
            fi
            sed -i "/^$(printf '%s' "$d" | sed 's/\./\\./g')\$/d" "$DNS_SECLIST"
            dns_write_conf || die "$DNS_WHY"
            if dns_knot_running; then dns_knotc -f zone-purge "$d" +journal >/dev/null 2>&1 || true; dns_knotc zone-reload "$d" >/dev/null 2>&1 || true; fi
            ok "DNSSEC für $d ausgeschaltet (Schlüssel bleiben im Backup; Zone neu ohne Signaturen geladen)" ;;
        *) die "Aufruf: ghostnode dns dnssec an|aus|status DOMAIN" ;;
    esac
    dns_export >/dev/null 2>&1 || true
}

# ---- Sekundär-Server (ns2)
dns_pair_text() {   # Kopplungsdaten (enthält den Schlüssel!) – nur in Datei 0600 oder über ssh-stdin
    printf '# GhostNode – Kopplung für den Sekundär-Nameserver (geheim! nach dem Einrichten löscht ghostnode sie selbst)\n'
    printf "DNS_PRIMARY_IP='%s'\nDNS_PRIMARY_IP6='%s'\nDNS_NS1='%s'\nDNS_NS2='%s'\nDNS_KEYNAME='%s'\nDNS_ZONES='%s'\n" \
        "$DNS_IP4" "$DNS_IP6" "$DNS_NS1" "$DNS_NS2" "$DNS_KEYNAME" "$(dns_zones | paste -sd' ' -)"
    printf "DNS_TSIG_SECRET='%s'\n" "$(dns_key_secret)"
}
dns_pair_file() {   # ghostnode dns sekundaer kopplung
    dns_need_primary
    dns_key_ok || die "Kein TSIG-Schlüssel – zuerst: ghostnode dns install"
    [ -n "$DNS_PEER_IP" ] || warn "IP des Sekundär-Servers ist noch nicht eingetragen – erst damit darf er Zonen holen: ghostnode dns install --sekundaer-ip=IP"
    ( umask 077; dns_pair_text > "$DNS_PAIR_FILE.tmp" ); chmod 600 "$DNS_PAIR_FILE.tmp"; mv "$DNS_PAIR_FILE.tmp" "$DNS_PAIR_FILE"
    ok "Kopplungsdatei: $DNS_PAIR_FILE (0600, enthält den Schlüssel – nicht weitergeben)"
    echo "  Auf den zweiten Server kopieren und dort einrichten:"
    echo "    scp $DNS_PAIR_FILE root@HOST:/root/   &&   ssh root@HOST ghostnode dns sekundaer einrichten --datei=/root/$(basename "$DNS_PAIR_FILE")"
    echo "  Danach hier löschen: rm $DNS_PAIR_FILE"
}
dns_ssh_target_ok() { [[ "${1:-}" =~ ^[a-z_][a-z0-9_-]{0,31}@([A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?|\[[0-9a-fA-F:]{2,39}\])$ ]]; }
dns_ssh() { ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new "$@"; }
dns_pair_ssh() {   # ghostnode dns sekundaer verbinden root@HOST – über den vorhandenen SSH-Schlüssel, Schlüssel nur über stdin
    local h=$1 out
    dns_need_primary
    dns_ssh_target_ok "$h" || die "Aufruf: ghostnode dns sekundaer verbinden root@HOST"
    dns_key_ok || die "Kein TSIG-Schlüssel – zuerst: ghostnode dns install"
    # IP noch nicht bekannt und Ziel ist eine IPv4-Adresse: als ns2-Adresse übernehmen (optional --ip6=), Knot-Freigabe neu schreiben
    local hip=${h#*@} v6 peer_new=0
    if [ -z "$DNS_PEER_IP" ] && dns_ip4_ok "$hip"; then
        DNS_PEER_IP=$hip; peer_new=1
        if v6=$(dns_opt --ip6); then dns_ip6_ok "$v6" || die "--ip6: keine IPv6-Adresse"; DNS_PEER_IP6=$v6; fi
        dns_save; dns_write_conf || die "$DNS_WHY"
        ok "ns2-Adresse übernommen: $DNS_PEER_IP${DNS_PEER_IP6:+, $DNS_PEER_IP6}"
    fi
    [ -n "$DNS_PEER_IP" ] || die "IP des Sekundär-Servers fehlt – Aufruf mit IP: ghostnode dns sekundaer verbinden root@IPv4 [--ip6=IPv6] (oder: ghostnode dns install --sekundaer-ip=IP)"
    dns_ssh "$h" 'command -v ghostnode' </dev/null >/dev/null 2>&1 || die "Auf $h gibt es den Befehl „ghostnode“ nicht (oder keine SSH-Anmeldung mit Schlüssel). Dort einmal: git clone https://github.com/ghostnode-labs/ghostenode.git /opt/ghostnode-setup && bash /opt/ghostnode-setup/server/ghostnode-root.sh cli"
    step "Sekundär-Server $h koppeln"
    out=$(dns_pair_text | dns_ssh "$h" 'umask 077; f=$(mktemp /root/.ghostnode-dns-kopplung.XXXXXX) && cat > "$f" && ghostnode dns sekundaer einrichten --datei="$f" --leise; rc=$?; rm -f "$f"; exit $rc' 2>&1) \
        || { printf '%s\n' "$out" | tail -8 | sed 's/^/    /'; die "Einrichten auf $h fehlgeschlagen."; }
    printf '%s\n' "$out" | tail -6 | sed 's/^/    /'
    DNS_PEER_SSH=$h; dns_save
    ok "ns2 auf $h eingerichtet – neue/entfernte Zonen werden ab jetzt automatisch dorthin gemeldet"
    if [ "$peer_new" = 1 ]; then   # ns2 jetzt im NS-Satz jeder Zone (+ Glue-Adresse) – Serial +1, NOTIFY an alle
        local z fail=""
        while read -r z; do [ -n "$z" ] || continue; dns_commit "$z" "$(dns_rr_file "$z")" || fail="$fail $z"; done < <(dns_zones)
        [ -z "$fail" ] && ok "NS-Satz jetzt: $(dns_ns_set | paste -sd' ' -)" || warn "Zonen nicht neu geschrieben:$fail – ${DNS_WHY:-siehe oben}"
    fi
    echo "  Beim Registrar: Glue ${DNS_NS2} → ${DNS_PEER_IP}${DNS_PEER_IP6:+ (+ $DNS_PEER_IP6)} anlegen und ${DNS_NS2} als weiteren Nameserver eintragen; dann: ghostnode dns pruefen DOMAIN"
}
dns_ns2_prepare() {   # ghostnode dns sekundaer vorbereiten IPv4 [--ip6=IPv6] – fertigen Aufruf für einen frischen Zweitserver ausgeben
    local ip=${1:-} v6="" k kf=${DNS_SSH_KEYFILE:-/root/.ssh/id_ed25519}
    dns_need_primary
    dns_ip4_ok "$ip" || die "Aufruf: ghostnode dns sekundaer vorbereiten IPv4-DES-ZWEITSERVERS [--ip6=IPv6]"
    [ "$ip" != "$DNS_IP4" ] || die "$ip ist dieser Server selbst – gemeint ist die IP des ZWEITEN Servers."
    if v6=$(dns_opt --ip6); then dns_ip6_ok "$v6" || die "--ip6: keine IPv6-Adresse"; fi
    if [ ! -f "$kf.pub" ]; then
        install -d -m 700 "$(dirname "$kf")"
        [ -e "$kf" ] && die "$kf liegt ohne $kf.pub vor – bitte prüfen (nichts überschrieben)."
        ssh-keygen -q -t ed25519 -N '' -C "ghostnode-ns1@$(hostname -s 2>/dev/null || echo server)" -f "$kf" || die "SSH-Schlüssel ließ sich nicht erzeugen."
        ok "SSH-Schlüssel für die Kopplung erzeugt: $kf.pub"
    fi
    k=$(awk '{print $1" "$2" "$3}' "$kf.pub" | sed 's/ *$//')
    step "Zweitserver $ip als ns2 vorbereiten"
    echo "  1. Auf dem ZWEITSERVER ($ip) als root – Konsole des Anbieters oder ssh root@$ip:"
    echo
    printf "     curl -fsSL https://raw.githubusercontent.com/ghostnode-labs/ghostenode/main/server/ghostnode-ns2.sh -o /root/ghostnode-ns2.sh && bash /root/ghostnode-ns2.sh --primaer=%s --schluessel='%s'\n" "$DNS_IP4" "$k"
    echo
    echo "  2. Danach HIER:"
    printf '     ghostnode dns sekundaer verbinden root@%s%s\n' "$ip" "${v6:+ --ip6=$v6}"
    echo "  3. Beim Registrar Glue ${DNS_NS2:-ns2} → $ip${v6:+ (+ $v6)} anlegen, ${DNS_NS2:-ns2} als Nameserver eintragen, dann: ghostnode dns pruefen DOMAIN"
    echo "  (Der Schlüssel oben ist nur der öffentliche Teil – er gilt auf dem Zweitserver nur für Anmeldungen von $DNS_IP4.)"
}
dns_push_zones() {   # nach domain add/remove: Zonenliste an den Sekundär-Server (nur, wenn mit „verbinden“ gekoppelt)
    [ "${DNS_ROLE:-}" = primaer ] && [ -n "${DNS_PEER_SSH:-}" ] || return 0
    dns_ssh_target_ok "$DNS_PEER_SSH" || return 0
    if dns_zones | dns_ssh "$DNS_PEER_SSH" 'ghostnode dns sekundaer zonen-sync --stdin --leise' >/dev/null 2>&1; then ok "Zonenliste an ns2 ($DNS_PEER_SSH) gemeldet"
    else warn "ns2 ($DNS_PEER_SSH) nicht erreicht – dort später: ghostnode dns sekundaer zonen-sync (oder hier erneut: ghostnode dns sekundaer verbinden $DNS_PEER_SSH)"; return 1; fi
}
dns_pair_get() { sed -n "s/^$1='\([^']*\)'\$/\1/p" "$2" | head -1; }   # Kopplungsdatei wird nie ausgeführt
dns_zonelist_set() {   # stdin Domains → $DNS_ZLIST (nur gültige)
    local z tmp; tmp=$(mktemp "$DNS_DIR/.zl.XXXXXX")
    while read -r z; do z=$(printf '%s' "$z" | tr 'A-Z' 'a-z'); dns_domain_ok "$z" && echo "$z"; done | sort -u > "$tmp"
    chmod 640 "$tmp"; mv "$tmp" "$DNS_ZLIST"
}
dns_secondary_setup() {   # ghostnode dns sekundaer einrichten --datei=KOPPLUNG – auf dem zweiten Server (braucht keine GhostNode-Installation)
    local f ip ip6 ns1 ns2 kn zones sec st
    f=$(dns_opt --datei) || die "Aufruf: ghostnode dns sekundaer einrichten --datei=/root/ghostnode-dns-kopplung.txt"
    [ -f "$f" ] && [ ! -L "$f" ] || die "Kopplungsdatei nicht gefunden: $f"
    st=$(stat -c '%a %U' "$f"); [ "$st" = "600 root" ] || warn "Kopplungsdatei hat die Rechte „$st“ (erwartet 600 root) – sie enthält den Schlüssel."
    dns_load
    [ "$DNS_ROLE" != primaer ] || die "Dieser Server ist der Primär-Nameserver – den Sekundär bitte auf dem ZWEITEN Server einrichten."
    ip=$(dns_pair_get DNS_PRIMARY_IP "$f"); ip6=$(dns_pair_get DNS_PRIMARY_IP6 "$f"); ns1=$(dns_pair_get DNS_NS1 "$f"); ns2=$(dns_pair_get DNS_NS2 "$f")
    kn=$(dns_pair_get DNS_KEYNAME "$f"); zones=$(dns_pair_get DNS_ZONES "$f")
    dns_ip4_ok "$ip" || die "Kopplungsdatei: IP des Primär-Servers ungültig."
    [ -z "$ip6" ] || dns_ip6_ok "$ip6" || die "Kopplungsdatei: IPv6 des Primär-Servers ungültig."
    dns_domain_ok "$ns1" && dns_domain_ok "$ns2" || die "Kopplungsdatei: Namen ns1/ns2 ungültig."
    [ "$kn" = "$DNS_KEYNAME" ] || die "Kopplungsdatei: unbekannter Schlüsselname."
    [[ "$zones" =~ ^[a-z0-9.\ -]*$ ]] || die "Kopplungsdatei: Zonenliste ungültig."
    step "Sekundär-Nameserver (ns2) einrichten – Primär: $ns1 ($ip)"
    DNS_ROLE=sekundaer; DNS_NS1=$ns1; DNS_NS2=$ns2; DNS_PEER_IP=$ip; DNS_PEER_IP6=$ip6; DNS_INSTALLED=${DNS_INSTALLED:-$(date +%Y-%m-%d)}
    [ -n "$DNS_IP4" ] || DNS_IP4=$(public_ip); [ -n "$DNS_IP6" ] || DNS_IP6=$(dns_ip6_public || true)
    dns_ip4_ok "$DNS_IP4" || die "Öffentliche IPv4-Adresse dieses Servers nicht gefunden."
    [ -z "$DNS_IP6" ] || dns_ip6_ok "$DNS_IP6" || DNS_IP6=""
    dns_packages
    local who; who=$(dns_port_busy || true)
    [ -z "$who" ] || die "Port 53 ist schon von „$who“ belegt – bitte zuerst abschalten."
    dns_dirs; dns_save
    sec=$(dns_pair_get DNS_TSIG_SECRET "$f")
    printf '%s\n' "$sec" | dns_key_write || { sec=""; die "$DNS_WHY"; }
    sec=""
    rm -f -- "$f"; ok "Kopplungsdatei gelöscht (Schlüssel steht nur noch in $DNS_KEY, 0640 root:$KNOT_USER)"
    printf '%s\n' $zones | dns_zonelist_set
    dns_write_conf || die "$DNS_WHY"
    dns_start || true
    dns_firewall
    dns_backup_hook
    ok "ns2 = $ns2 ($DNS_IP4${DNS_IP6:+, $DNS_IP6}) holt $(dns_zones | wc -l | tr -d ' ') Zone(n) von $ip (nur mit Schlüssel, NOTIFY nur vom Primär)"
    [ "$(dns_flag --leise && echo 1)" = 1 ] || echo "  Prüfen: ghostnode dns status"
}
dns_secondary_sync() {   # ghostnode dns sekundaer zonen-sync [--stdin|--datei=KOPPLUNG]
    local f
    dns_load; [ "$DNS_ROLE" = sekundaer ] || die "Nur auf dem Sekundär-Server (auf dem Primär werden Zonen mit „ghostnode dns domain add“ angelegt)."
    if dns_flag --stdin; then head -c 65536 | dns_zonelist_set
    elif f=$(dns_opt --datei); then [ -f "$f" ] || die "Datei nicht gefunden: $f"; dns_pair_get DNS_ZONES "$f" | tr ' ' '\n' | dns_zonelist_set
    else die "Aufruf: ghostnode dns sekundaer zonen-sync --stdin (vom Primär) oder --datei=KOPPLUNG"; fi
    dns_write_conf || die "$DNS_WHY"
    [ "${DNS_CONF_CHANGED:-0}" = 1 ] && ok "Zonenliste aktualisiert: $(dns_zones | paste -sd' ' -)" || ok "Zonenliste unverändert"
}

# ---- Externe Sekundär-Nameserver (ghostnode dns sekundaer extern add|entfernen|liste) – z. B. ns1/ns2.mc-host24.de
dns_ext_apply() {   # dns_ext_apply NEUE-LISTE → erst alles prüfen (jede Zone mit dem neuen NS-Satz durch kzonecheck, knot.conf), dann übernehmen:
    # Liste (alte Fassung gesichert), knot.conf (Freigabe/NOTIFY), jede Zone mit neuem NS-Satz (Serial +1, kzonecheck, Sicherung wie bei Einträgen)
    local new=$1 z chk out bad=0 ts cnt=0 failz=""
    chk=$(mktemp "$DNS_DIR/.zone.XXXXXX")
    while read -r z; do
        [ -n "$z" ] || continue
        ( DNS_EXTLIST=$new; dns_render "$z" "$(dns_rr_file "$z")" "$(dns_serial_next "$(dns_zone_serial "$(dns_zone_file "$z")")")" ) > "$chk"
        if ! out=$(dns_zcheck "$z" "$chk" 2>&1); then printf '%s\n' "$out" | head -4 | cut -c1-200 | sed 's/^/    /' >&2; bad=1; failz="$failz $z"; fi
    done < <(dns_zones)
    rm -f "$chk"
    [ "$bad" = 0 ] || { DNS_WHY="Zonenprüfung (kzonecheck) mit den neuen Nameservern fehlgeschlagen für:$failz – nichts geändert"; return 1; }
    ts=$(date +%Y%m%d-%H%M%S)
    [ -f "$DNS_EXTLIST" ] && cp -p "$DNS_EXTLIST" "$DNS_BAK/extern.list.$ts"
    dns_bak_prune "extern.list.*"
    chmod 640 "$new"; mv "$new" "$DNS_EXTLIST"
    if ! dns_write_conf; then
        if [ -f "$DNS_BAK/extern.list.$ts" ]; then cp -p "$DNS_BAK/extern.list.$ts" "$DNS_EXTLIST"; else rm -f "$DNS_EXTLIST"; fi
        return 1
    fi
    while read -r z; do
        [ -n "$z" ] || continue
        if dns_commit "$z" "$(dns_rr_file "$z")"; then cnt=$((cnt + 1)); else warn "$DNS_WHY"; failz="$failz $z"; fi
    done < <(dns_zones)
    ok "NS-Satz jetzt: $(dns_ns_set | paste -sd' ' -) – $cnt Zone(n) neu geschrieben (Serial +1, alte Fassung in $DNS_BAK)"
    [ -z "$failz" ] || { DNS_WHY="Zonen nicht aktualisiert:$failz (alte Fassung bleibt aktiv)"; return 1; }
    return 0
}
dns_ext_add() {   # ghostnode dns sekundaer extern add NAME --ip=IP[,IP…] [--transfer-ip=IP[,IP…]] [--tsig|--ohne-tsig]
    local n=${1:-} v ips xfr mode="" new old
    dns_need_primary
    n=$(printf '%s' "${n%.}" | tr 'A-Z' 'a-z')
    dns_domain_ok "$n" || die "Aufruf: ghostnode dns sekundaer extern add NAME --ip=IP[,IP] [--transfer-ip=IP[,IP]] [--tsig|--ohne-tsig]   (NAME z. B. ns1.anbieter.example)"
    [ "$n" != "$DNS_NS1" ] && [ "$n" != "$DNS_NS2" ] || die "$n ist ein eigener Nameserver (ns1/ns2) – extern sind nur fremde Nameserver."
    v=$(dns_opt --ip) || die "--ip=IP fehlt (Adresse(n) des Nameservers $n, durch Komma)."
    ips=$(dns_iplist_norm "$v") || die "--ip: 1 bis 4 IPv4-/IPv6-Adressen, durch Komma (keine Netze, kein 0.0.0.0/::)."
    if v=$(dns_opt --transfer-ip); then xfr=$(dns_iplist_norm "$v") || die "--transfer-ip: 1 bis 4 IPv4-/IPv6-Adressen, durch Komma."; else xfr=$ips; fi
    dns_flag --tsig && mode=tsig
    if dns_flag --ohne-tsig; then [ -z "$mode" ] || die "Entweder --tsig oder --ohne-tsig."; mode=ohne; fi
    old=$(dns_ext_lines | awk -F'\t' -v n="$n" '$1==n {print $4}')
    [ -n "$mode" ] || mode=${old:-tsig}
    [ -n "$old" ] || [ "$(dns_ext_lines | wc -l)" -lt "$DNS_EXT_MAX" ] || die "Höchstens $DNS_EXT_MAX externe Nameserver."
    step "Externer Sekundär-Nameserver $n ($ips) – Übertragung von $xfr, $([ "$mode" = tsig ] && echo "mit TSIG ($DNS_EXT_KEYNAME)" || echo 'NUR nach IP (ohne TSIG)')"
    if [ "$mode" = tsig ]; then dns_ext_key_gen || die "$DNS_WHY"; fi
    new=$(mktemp "$DNS_DIR/.extern.XXXXXX")
    { dns_ext_lines | awk -F'\t' -v n="$n" '$1!=n'; printf '%s\t%s\t%s\t%s\n' "$n" "$ips" "$xfr" "$mode"; } > "$new"
    dns_ext_apply "$new" || { rm -f "$new"; die "$DNS_WHY"; }
    if [ "$mode" = tsig ]; then
        dns_ext_export || die "Schlüsseldatei für den Anbieter ließ sich nicht schreiben."
        ok "Schlüssel für den Anbieter: $DNS_EXT_EXPORT (0600, nur root – enthält das Geheimnis; sicher weitergeben, danach löschen)"
    else
        warn "OHNE TSIG: Jeder, der von $xfr aus fragt (auch andere Kunden desselben Anbieters, falls sie diese Adresse teilen), kann die Zonen komplett abrufen. Nur nutzen, wenn der Anbieter kein TSIG kann."
    fi
    echo "  NOTIFY geht an: $(printf '%s,%s' "$ips" "$xfr" | tr ',' '\n' | awk 'NF && !s[$0]++' | paste -sd' ' -) · Übertragung (AXFR/IXFR, TCP 53) nur von: ${xfr//,/ }"
    echo "  Beim Anbieter jede Zone als Sekundär anlegen lassen (Master: $DNS_IP4${DNS_IP6:+ / $DNS_IP6}), dann: ghostnode dns pruefen DOMAIN"
    dns_export >/dev/null 2>&1 || true
}
dns_ext_del() {   # ghostnode dns sekundaer extern entfernen NAME
    local n=${1:-} new
    dns_need_primary
    n=$(printf '%s' "${n%.}" | tr 'A-Z' 'a-z')
    dns_domain_ok "$n" || die "Aufruf: ghostnode dns sekundaer extern entfernen NAME"
    dns_ext_lines | cut -f1 | grep -xF -- "$n" >/dev/null || die "$n ist nicht als externer Nameserver eingetragen (Liste: ghostnode dns sekundaer extern liste)."
    step "Externen Sekundär-Nameserver $n entfernen"
    new=$(mktemp "$DNS_DIR/.extern.XXXXXX")
    dns_ext_lines | awk -F'\t' -v n="$n" '$1!=n' > "$new"
    dns_ext_apply "$new" || { rm -f "$new"; die "$DNS_WHY"; }
    echo "  Beim Registrar $n aus den Nameservern der Domains entfernen und den Anbieter bitten, die Sekundär-Zonen zu löschen."
    dns_ext_lines | awk -F'\t' '$4=="tsig"{f=1} END{exit !f}' || { [ -f "$DNS_EXT_EXPORT" ] && rm -f "$DNS_EXT_EXPORT"; true; }
    dns_export >/dev/null 2>&1 || true
}
dns_ext_list() {
    dns_load
    local n ips xfr m
    echo "  Externe Sekundär-Nameserver:"
    if ! dns_ext_any; then echo "    (keine – eintragen: ghostnode dns sekundaer extern add NAME --ip=IP [--transfer-ip=IP] [--tsig|--ohne-tsig])"; else
        printf '    %-26s %-34s %-34s %s\n' NAME NS-ADRESSEN TRANSFER-VON TSIG
        while IFS=$'\t' read -r n ips xfr m; do printf '    %-26s %-34s %-34s %s\n' "$n" "${ips//,/ }" "${xfr//,/ }" "$([ "$m" = tsig ] && echo "ja ($DNS_EXT_KEYNAME)" || echo 'nein (nur IP)')"; done < <(dns_ext_lines)
    fi
    [ "$DNS_ROLE" = primaer ] && echo "  NS-Satz der Zonen: $(dns_ns_set | paste -sd' ' -)"
    [ -f "$DNS_EXT_EXPORT" ] && echo "  ⚠ Schlüsseldatei für den Anbieter liegt noch auf dem Server: $DNS_EXT_EXPORT – nach der Weitergabe löschen."
    return 0
}
dns_ext_soa() {   # dns_ext_soa IP DOMAIN → „SERIAL“ | „lehnt ab (RCODE)“ | „lehnt ab (keine Zone)“ | „keine Antwort“ (direkt gefragt, ohne Rekursion)
    local out st sr
    out=$(dns_kdig "@$1" +norec +timeout=3 +retry=1 +noall +header +answer "$2" SOA 2>/dev/null) || out=""
    st=$(sed -n 's/.*status: \([A-Z]*\).*/\1/p' <<<"$out" | head -1)
    sr=$(awk -v z="$2." 'tolower($1)==z && $4=="SOA" && $7 ~ /^[0-9]+$/ {print $7; exit}' <<<"$out")
    if [ -z "$st" ]; then echo "keine Antwort"
    elif [ "$st" = NOERROR ] && [ -n "$sr" ]; then echo "$sr"
    elif [ "$st" = NOERROR ]; then echo "lehnt ab (keine Zone)"
    else echo "lehnt ab ($st)"; fi
}

# ---- Prüfen, Status, Export
dns_soa_serial() { dns_kdig "@$1" +norec +short +timeout=3 +retry=1 "$2" SOA 2>/dev/null | awk 'NF>=7 {print $3; exit}'; }
dns_rcode() { dns_kdig "@$1" +timeout=3 +retry=1 "$2" "${3:-A}" 2>/dev/null | sed -n 's/.*status: \([A-Z]*\).*/\1/p' | head -1; }
dns_check() {   # ghostnode dns pruefen D → Ausgabe + $DNS_STATE/check-D.tsv (für die Zentrale)
    local d=$1 s1 s2 p parent pns auth glue ds want out f n en eips exfr em r xbad="" own2=0 have6=1 skip6="" reg_ok=1
    dns_need_primary
    dns_own_ns2 && own2=1
    dns_domain_ok "$d" || die "Aufruf: ghostnode dns pruefen DOMAIN"
    install -d -m 0750 "$DNS_STATE" 2>/dev/null || true
    out=$(mktemp "$DNS_DIR/.chk.XXXXXX")
    dns_r() { printf '%s\t%s\n' "$1" "$2" >> "$out"; case "$1" in ok) ok "$2" ;; warn) warn "$2" ;; bad) fail "$2" ;; *) echo "  $2" ;; esac; }
    step "DNS-Prüfung für $d"
    dns_has_zone "$d" || dns_r bad "Zone $d ist hier nicht angelegt (ghostnode dns domain add $d oder ghostnode dns uebernehmen $d)."
    s1=$(dns_soa_serial "$DNS_IP4" "$d"); s2=""; [ -n "$DNS_PEER_IP" ] && s2=$(dns_soa_serial "$DNS_PEER_IP" "$d")
    if [ -z "$s1" ]; then dns_r bad "ns1 ($DNS_IP4) antwortet nicht für $d."; else dns_r ok "ns1 ($DNS_IP4): Serial $s1"; fi
    if [ -z "$DNS_PEER_IP" ] && [ "$own2" = 0 ]; then :   # kein eigenes ns2 – die externen Nameserver übernehmen das (unten)
    elif [ -z "$DNS_PEER_IP" ]; then dns_r warn "ns2 ist noch nicht gekoppelt (ghostnode dns sekundaer verbinden root@HOST) – oder externe Nameserver eintragen (ghostnode dns sekundaer extern add)."
    elif [ -z "$s2" ]; then dns_r bad "ns2 ($DNS_PEER_IP) antwortet nicht für $d (Zone geholt? Port 53 offen?)."
    elif [ "$s1" = "$s2" ]; then dns_r ok "ns2 ($DNS_PEER_IP): Serial $s2 – gleich"
    else dns_r warn "ns2 ($DNS_PEER_IP): Serial $s2 ≠ $s1 – Übertragung läuft noch oder hängt (Protokoll: journalctl -u knot)."; fi
    # externe Sekundär-Nameserver: jede Adresse direkt fragen (SOA-Serial gleich? Zone dort eingerichtet?)
    # Hat dieser Server selbst kein IPv6, sind deren IPv6-Adressen von hier nicht erreichbar – überspringen statt „keine Antwort“
    [ -n "$DNS_IP6" ] || ip -6 route get 2001:4860:4860::8888 >/dev/null 2>&1 || have6=0
    while IFS=$'\t' read -r en eips exfr em; do
        for p in ${eips//,/ }; do
            if [ "$have6" = 0 ] && [[ "$p" == *:* ]]; then skip6="$skip6 $p"; continue; fi
            r=$(dns_ext_soa "$p" "$d")
            case "$r" in
                "keine Antwort") dns_r bad "extern $en ($p): keine Antwort für $d (Port 53 beim Anbieter? Adresse richtig?)"; xbad="$xbad $en" ;;
                lehnt*) dns_r bad "extern $en ($p): $r für $d – Zone dort noch nicht als Sekundär eingerichtet (oder Übertragung von ns1 scheitert: Transfer-IPs ${exfr//,/ }$([ "$em" = tsig ] && echo ", TSIG $DNS_EXT_KEYNAME"))"; xbad="$xbad $en" ;;
                *) if [ -n "$s1" ] && [ "$r" = "$s1" ]; then dns_r ok "extern $en ($p): Serial $r – gleich"
                   else dns_r warn "extern $en ($p): nicht synchron – Serial $r ≠ ${s1:-?} (NOTIFY/IXFR läuft noch oder scheitert: journalctl -u knot)"; fi ;;
            esac
        done
    done < <(dns_ext_lines)
    [ -z "$skip6" ] || dns_r info "IPv6 der externen Nameserver nicht geprüft – dieser Server hat selbst kein IPv6 (übersprungen:$skip6)."
    for p in "$DNS_IP4" ${DNS_PEER_IP:+"$DNS_PEER_IP"}; do
        n=$(dns_rcode "$p" "gn-rekursionstest.example.net" A)
        case "$n" in REFUSED|NOTAUTH) dns_r ok "Rekursion aus auf $p (fremde Namen: $n)" ;; '') dns_r warn "Rekursionstest auf $p: keine Antwort" ;; *) dns_r bad "$p beantwortet fremde Namen ($n) – offener Resolver!" ;; esac
    done
    # Delegation beim Eltern-Server (TLD): welche NS und welche Glue-Adressen stehen dort?
    parent=${d#*.}
    pns=$(dns_kdig +short +timeout=3 +retry=1 "$parent" NS 2>/dev/null | head -1 | sed 's/\.$//')
    want=$(dns_ns_set | sort)
    if [ -z "$pns" ]; then reg_ok=0; dns_r warn "Eltern-Zone $parent nicht erreichbar – Delegation nicht geprüft."
    else
        auth=$(dns_kdig "@$pns" +norec +timeout=3 +retry=1 +noall +authority +additional "$d" NS 2>/dev/null || true)
        n=$(awk -v z="$d." 'tolower($1)==z && $4=="NS" {print tolower($5)}' <<<"$auth" | sed 's/\.$//' | sort -u)
        if [ "$n" = "$want" ]; then dns_r ok "Delegation bei $parent: $(dns_ns_set | paste -sd, - | sed 's/,/, /g')"
        elif [ -z "$n" ]; then reg_ok=0; dns_r warn "Delegation bei $parent: keine NS gefunden"
        else reg_ok=0; dns_r warn "Delegation bei $parent zeigt noch auf: $(printf '%s' "$n" | paste -sd, -)"; fi
        for p in "$DNS_NS1:$DNS_IP4" $([ "$own2" = 1 ] && printf '%s' "$DNS_NS2:${DNS_PEER_IP:-}") $(dns_ext_lines | awk -F'\t' '{split($2, a, ","); print $1 ":" a[1]}'); do
            [[ "${p%%:*}" == *".$d" ]] || continue   # Glue nur für Namen in dieser Domain (nie für Namen des Anbieters, z. B. ns1.mc-host24.de)
            glue=$(awk -v h="${p%%:*}." 'tolower($1)==h && $4=="A" {print $5}' <<<"$auth" | head -1)
            if [ -z "$glue" ]; then reg_ok=0; dns_r warn "Glue für ${p%%:*} fehlt bei $parent (beim Registrar Nameserver/Glue anlegen: ${p#*:})"
            elif [ "$glue" = "${p#*:}" ]; then dns_r ok "Glue ${p%%:*} → $glue"
            else reg_ok=0; dns_r bad "Glue ${p%%:*} → $glue, erwartet ${p#*:}"; fi
        done
        ds=$(dns_kdig "@$pns" +norec +short +timeout=3 +retry=1 "$d" DS 2>/dev/null || true)
        if dns_dnssec_on "$d"; then
            want=$(dns_ds "$d" | awk '{print $(NF-3)}' | head -1)
            if [ -z "$ds" ]; then reg_ok=0; dns_r warn "DNSSEC an, aber noch kein DS bei $parent (ghostnode dns dnssec status $d zeigt den Eintrag)."
            elif grep -q "^$want " <<<"$ds"; then dns_r ok "DNSSEC-Kette: DS bei $parent passt (Schlüssel $want)"
            else reg_ok=0; dns_r bad "DS bei $parent passt nicht zum Schlüssel hier ($want) – Domain wird für prüfende Resolver ungültig!"; fi
        elif [ -n "$ds" ]; then reg_ok=0; dns_r bad "Bei $parent steht ein DS-Eintrag, die Zone hier ist aber unsigniert – vor dem Umstellen DS beim Registrar löschen (oder: ghostnode dns dnssec an $d)."
        else dns_r ok "DNSSEC: aus (kein DS bei $parent)"; fi
    fi
    if [ "$reg_ok" = 1 ] && [ -z "$xbad" ]; then   # Delegation, Glue (und DS) stimmen schon – keine Schritte mehr anzeigen
        dns_r ok "Beim Registrar ist alles erledigt – Delegation und Glue stimmen, nichts mehr zu tun."
    else
    echo "  Schritte beim Registrar (macht GhostNode nie selbst):"
    n=0
    for f in 1 2; do
        [ "$f" = 2 ] && [ "$own2" = 0 ] && continue
        if [ "$f" = 1 ]; then p=$DNS_NS1; glue=$DNS_IP4; ds=$DNS_IP6; else p=$DNS_NS2; glue=${DNS_PEER_IP:-?}; ds=$DNS_PEER_IP6; fi
        if [[ "$p" == *".$d" ]]; then n=$((n + 1)); dns_r step "$n. Beim Registrar von $d Nameserver/Glue (Host-Objekt) anlegen: $p → $glue${ds:+ und $ds}"
        elif [ "$(dns_kdig +short +timeout=3 +retry=1 "$p" A 2>/dev/null | head -1)" != "$glue" ]; then n=$((n + 1)); dns_r step "$n. In der Zone von ${p#*.} den A-Eintrag ${p%%.*} → $glue anlegen (dort, wo ${p#*.} gerade verwaltet wird)"; fi
    done
    while IFS=$'\t' read -r en eips exfr em; do   # externe Namen in dieser Domain brauchen Glue; Namen des Anbieters nie
        [[ "$en" == *".$d" ]] && { n=$((n + 1)); dns_r step "$n. Beim Registrar von $d Nameserver/Glue (Host-Objekt) anlegen: $en → ${eips//,/ und }"; }
    done < <(dns_ext_lines)
    if [ -n "$xbad" ]; then n=$((n + 1)); dns_r step "$n. Beim Anbieter von$(printf '%s\n' $xbad | sort -u | sed 's/^/ /' | paste -sd, -) die Zone $d als Sekundär eintragen lassen (Master $DNS_IP4${DNS_IP6:+ / $DNS_IP6}) – erst umstellen, wenn „pruefen“ dort die gleiche Serial zeigt."; fi
    n=$((n + 1)); dns_r step "$n. Nameserver der Domain auf $(dns_ns_set | paste -sd, - | sed 's/,/, /g') umstellen (alle anderen entfernen)."
    n=$((n + 1)); dns_r step "$n. 24–48 Stunden warten, dann erneut: ghostnode dns pruefen $d"
    dns_dnssec_on "$d" && { n=$((n + 1)); dns_r step "$n. Erst danach DS-Eintrag eintragen (ghostnode dns dnssec status $d)."; }
    fi
    sed -i 's/ *$//' "$out"
    install -m 0640 "$out" "$DNS_STATE/check-$d.tsv" 2>/dev/null && chgrp "${APP_USER:-ghostnode}" "$DNS_STATE/check-$d.tsv" 2>/dev/null || true
    rm -f "$out"; unset -f dns_r
    dns_export >/dev/null 2>&1 || true
}
dns_status() {
    dns_load
    if [ -z "$DNS_ROLE" ]; then echo "  Eigene Nameserver: nicht eingerichtet (Primär: ghostnode dns install · Zweitserver: ghostnode dns sekundaer einrichten --datei=…)"; return 0; fi
    local z s p en eips exfr em r
    echo "  Eigene Nameserver – Rolle: $([ "$DNS_ROLE" = primaer ] && echo 'Primär (ns1)' || echo 'Sekundär (ns2)')"
    echo "    Knot DNS:   $(if is_active knot; then echo läuft; else echo 'läuft NICHT'; fi) ($(dns_listen))"
    echo "    ns1:        $DNS_NS1 ($( [ "$DNS_ROLE" = primaer ] && echo "$DNS_IP4" || echo "$DNS_PEER_IP"))"
    echo "    ns2:        $DNS_NS2 ($( [ "$DNS_ROLE" = primaer ] && echo "${DNS_PEER_IP:-noch nicht gekoppelt}" || echo "$DNS_IP4"))"
    [ "$DNS_ROLE" = primaer ] && echo "    Kopplung:   $([ -n "$DNS_PEER_SSH" ] && echo "automatisch über $DNS_PEER_SSH" || echo 'von Hand (Kopplungsdatei)')"
    echo "    Schlüssel:  $(dns_key_ok && echo "TSIG $DNS_KEYNAME vorhanden ($DNS_KEY)" || echo 'FEHLT')"
    if [ "$DNS_ROLE" = primaer ] && dns_ext_any; then
        echo "    Extern:     $(dns_ext_lines | awk -F'\t' '{printf "%s%s (%s%s)", (NR>1?", ":""), $1, $2, ($4=="tsig"?", TSIG":", nur IP")}')"
        echo "    NS-Satz:    $(dns_ns_set | paste -sd' ' -)"
    fi
    echo "    Zonen:"
    while read -r z; do
        [ -n "$z" ] || continue
        s=$(dns_soa_serial "$DNS_IP4" "$z"); p=""
        if [ "$DNS_ROLE" = primaer ] && [ -n "$DNS_PEER_IP" ]; then p=$(dns_soa_serial "$DNS_PEER_IP" "$z")
            p=" · ns2: ${p:-keine Antwort}$([ -n "$p" ] && [ "$p" = "$s" ] && echo ' ✔')"; fi
        if [ "$DNS_ROLE" = primaer ]; then
            while IFS=$'\t' read -r en eips exfr em; do
                r=$(dns_ext_soa "${eips%%,*}" "$z")
                case "$r" in [0-9]*) if [ "$r" = "$s" ]; then r="$r ✔"; else r="$r nicht synchron"; fi ;; esac
                p="$p · $en: $r"
            done < <(dns_ext_lines)
        fi
        echo "      $z: Serial ${s:-keine Antwort}$p$(dns_dnssec_on "$z" && echo ' · DNSSEC')"
    done < <(dns_zones)
    dns_zones | grep . >/dev/null || echo "      (keine)"
    return 0
}
dns_export() {   # Stand für die Zentrale → $DNS_STATE/dns.json (0640, Gruppe der Webseite) – nie der Schlüssel
    [ "${DNS_ROLE:-}" = primaer ] || dns_load
    [ "$DNS_ROLE" = primaer ] || return 0
    command -v python3 >/dev/null 2>&1 || return 0
    install -d -m 0750 "$DNS_STATE"; chgrp "${APP_USER:-ghostnode}" "$DNS_STATE" 2>/dev/null || true
    local dyn z s p act=0 ext; dyn=$(mktemp "$DNS_DIR/.dyn.XXXXXX"); ext=$(mktemp "$DNS_DIR/.ext.XXXXXX")
    { dns_ext_lines; dns_ns_set | sed 's/^/NS\t/'; } > "$ext"
    is_active knot && act=1
    while read -r z; do
        [ -n "$z" ] || continue
        s=$(dns_zone_serial "$(dns_zone_file "$z")"); p=""
        if [ "$act" = 1 ]; then s=$(dns_soa_serial "$DNS_IP4" "$z" || true); [ -n "$s" ] || s="?"; fi
        [ -n "$DNS_PEER_IP" ] && p=$(dns_soa_serial "$DNS_PEER_IP" "$z" || true)
        printf 'Z\t%s\t%s\t%s\n' "$z" "${s:-}" "${p:-}"
        dns_ext_lines | while IFS=$'\t' read -r en eips _; do printf 'X\t%s\t%s\t%s\n' "$z" "$en" "$(dns_ext_soa "${eips%%,*}" "$z")"; done
        dns_dnssec_on "$z" && dns_ds "$z" | while read -r l; do printf 'DS\t%s\t%s\n' "$z" "$l"; done
    done < <(dns_zones) > "$dyn"
    # alte Uploads aus der Zentrale (nie importiert) nach einer Stunde weg
    find "$DNS_UPLOAD_DIR" -maxdepth 1 -name 'dnsimport-*.zone' -mmin +60 -delete 2>/dev/null || true
    DNS_X_ROLE=$DNS_ROLE DNS_X_NS1=$DNS_NS1 DNS_X_NS2=$DNS_NS2 DNS_X_IP4=$DNS_IP4 DNS_X_IP6=$DNS_IP6 DNS_X_PEER=$DNS_PEER_IP DNS_X_PEER6=$DNS_PEER_IP6 \
    DNS_X_SSH=$([ -n "$DNS_PEER_SSH" ] && echo 1 || echo 0) DNS_X_KNOT=$act DNS_X_KEY=$(dns_key_ok && echo 1 || echo 0) \
    DNS_X_EXTKEY=$(dns_ext_key_ok && echo 1 || echo 0) DNS_X_EXTFILE=$([ -f "$DNS_EXT_EXPORT" ] && echo 1 || echo 0) \
    python3 -I - "$dyn" "$DNS_RR_DIR" "$DNS_PREV" "$DNS_STATE" "$ext" <<'PY'
import json, os, re, sys, time
dyn, rrdir, prev, state, extf = sys.argv[1:6]
E = os.environ.get
DOM = re.compile(r'[a-z0-9.-]{3,200}')
out = {'time': int(time.time()), 'role': E('DNS_X_ROLE', ''), 'ns1': E('DNS_X_NS1', ''), 'ns2': E('DNS_X_NS2', ''), 'ip4': E('DNS_X_IP4', ''), 'ip6': E('DNS_X_IP6', ''),
       'peer_ip': E('DNS_X_PEER', ''), 'peer_ip6': E('DNS_X_PEER6', ''), 'peer_ssh': E('DNS_X_SSH') == '1', 'knot': E('DNS_X_KNOT') == '1', 'tsig': E('DNS_X_KEY') == '1', 'zones': [],
       'extern': [], 'ns_set': [], 'ext_tsig': E('DNS_X_EXTKEY') == '1', 'ext_keyfile': E('DNS_X_EXTFILE') == '1'}
IPL = re.compile(r'[0-9a-f.:,]{2,400}')
for l in open(extf, encoding='utf-8', errors='replace'):
    p = l.rstrip('\n').split('\t')
    if p[0] == 'NS' and len(p) == 2 and DOM.fullmatch(p[1]): out['ns_set'].append(p[1])
    elif len(p) == 4 and DOM.fullmatch(p[0]) and IPL.fullmatch(p[1]) and IPL.fullmatch(p[2]) and p[3] in ('tsig', 'ohne'):
        out['extern'].append({'name': p[0], 'ips': p[1].split(','), 'xfr': p[2].split(','), 'tsig': p[3] == 'tsig'})
zones = {}
for l in open(dyn, encoding='utf-8', errors='replace'):
    p = l.rstrip('\n').split('\t')
    if p[0] == 'Z' and len(p) == 4 and DOM.fullmatch(p[1]):
        zones[p[1]] = {'domain': p[1], 'serial': p[2][:12], 'serial_ns2': p[3][:12], 'dnssec': False, 'ds': [], 'records': [], 'check': [], 'preview': None, 'ext': {}}
    elif p[0] == 'X' and len(p) == 4 and p[1] in zones and DOM.fullmatch(p[2]) and re.fullmatch(r'[0-9]{1,10}|lehnt ab \([A-Za-z ]{1,20}\)|keine Antwort', p[3]):
        zones[p[1]]['ext'][p[2]] = p[3]
    elif p[0] == 'DS' and len(p) == 3 and p[1] in zones:
        zones[p[1]]['dnssec'] = True; zones[p[1]]['ds'].append(p[2][:200])
def rr(path, n=1000):
    o = []
    try:
        for l in open(path, encoding='utf-8', errors='replace'):
            p = l.rstrip('\n').split('\t')
            if len(p) == 4: o.append({'name': p[0][:253], 'ttl': int(p[1]) if p[1].isdigit() else 0, 'type': p[2][:6], 'value': p[3][:2048]})
            if len(o) >= n: break
    except FileNotFoundError: pass
    return o
for z in zones.values():
    z['records'] = rr(os.path.join(rrdir, z['domain'] + '.rr'))
    try: z['dnssec'] = z['dnssec'] or z['domain'] in open(os.path.join(os.path.dirname(rrdir), 'dnssec.list')).read().split()
    except FileNotFoundError: pass
names = set(zones)
try: files = os.listdir(prev)
except FileNotFoundError: files = []
previews = {}
for f in files:
    if f.endswith('.tsv') and DOM.fullmatch(f[:-4]):
        d = f[:-4]; meta = {}
        try:
            for l in open(os.path.join(prev, d + '.meta'), encoding='utf-8', errors='replace'):
                k, _, v = l.rstrip('\n').partition('=')
                if k == 'fehler': meta.setdefault('errors', []).append(v[:200])
                elif k in ('quelle', 'zeit', 'platzhalter', 'abgedeckt'): meta[k] = v[:400]
        except FileNotFoundError: pass
        previews[d] = {'domain': d, 'source': meta.get('quelle', ''), 'time': int(meta.get('zeit', '0') or 0), 'wildcard': meta.get('platzhalter') == '1',
                       'covered': [x for x in meta.get('abgedeckt', '').split(',') if x], 'errors': meta.get('errors', []), 'records': rr(os.path.join(prev, f))}
checks = {}
try: sf = os.listdir(state)
except FileNotFoundError: sf = []
for f in sf:
    m = re.fullmatch(r'check-([a-z0-9.-]{3,200})\.tsv', f)
    if not m: continue
    items = []
    for l in open(os.path.join(state, f), encoding='utf-8', errors='replace'):
        lv, _, t = l.rstrip('\n').partition('\t')
        if lv in ('ok', 'warn', 'bad', 'step', 'info'): items.append({'level': lv, 'text': t[:300]})
    checks[m.group(1)] = {'time': int(os.path.getmtime(os.path.join(state, f))), 'items': items[:40]}
for d, z in zones.items():
    z['check'] = checks.get(d); z['preview'] = previews.pop(d, None)
out['zones'] = sorted(zones.values(), key=lambda z: z['domain'])
out['previews'] = sorted(previews.values(), key=lambda p: p['domain'])   # Übernahme-Vorschau für Domains ohne Zone
out['checks'] = {d: c for d, c in checks.items() if d not in zones}
tmp = os.path.join(state, 'dns.json.tmp')
with open(tmp, 'w') as fh: json.dump(out, fh)
os.chmod(tmp, 0o640); os.replace(tmp, os.path.join(state, 'dns.json'))
PY
    chgrp "${APP_USER:-ghostnode}" "$DNS_STATE/dns.json" 2>/dev/null || true
    rm -f "$dyn" "$ext"
}
dns_remove() {   # abschalten – Zonen, Schlüssel, Einstellungen bleiben als Kopie
    dns_load
    [ -n "$DNS_ROLE" ] || { ok "Nicht eingerichtet."; return 0; }
    local ts copy; ts=$(date +%Y%m%d-%H%M%S); copy="$DNS_DIR/entfernt-$ts.tar.gz"
    step "Eigene Nameserver abschalten"
    ( umask 077; tar -czf "$copy" --ignore-failed-read -C / "${KNOT_CONF#/}" "${DNS_KEY#/}" "${DNS_EXT_KEY#/}" "${KNOT_ZDIR#/}" "${KNOT_DB#/}/keys" "${DNS_RR_DIR#/}" "${DNS_ZLIST#/}" "${DNS_EXTLIST#/}" 2>/dev/null ) || true
    chmod 600 "$copy" 2>/dev/null || true
    if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl disable --now knot >/dev/null 2>&1 || true; else service knot stop >/dev/null 2>&1 || true; fi
    rm -f "$CONF_DIR/backup.d/dns.sh"
    command -v ufw >/dev/null 2>&1 && ufw delete allow 53 >/dev/null 2>&1 || true
    mv "$DNS_CONF" "$DNS_CONF.entfernt-$ts"
    rm -f "$DNS_STATE/dns.json"
    ok "Knot gestoppt. Kopie (Zonen, Schlüssel, knot.conf): $copy · Einstellungen: $DNS_CONF.entfernt-$ts"
    echo "  ⚠ Domains, deren Nameserver noch auf $DNS_NS1/$DNS_NS2 zeigen, sind jetzt nicht mehr auflösbar – vorher beim Registrar umstellen."
}

dns_help() {
    cat <<'EOF'
  ghostnode dns – eigene Nameserver (ns1 = dieser Server, ns2 = zweiter Server), Knot DNS
    status                                   läuft Knot? Rolle, Zonen mit Serial, ns2 gleich?
    install [--ns1=ns1.D] [--ns2=ns2.D] [--sekundaer-ip=IP] [--sekundaer-ip6=IP]   Primär (ns1) hier einrichten
    zone liste | domain add D [--vorlage=ghostnode|leer] | domain remove D          Zonen
    eintrag liste D | add D NAME TYP WERT [--ttl=N] | del D NAME TYP [WERT] | aendern D NAME TYP ALT NEU [--ttl=N]
                                             Typen: A AAAA CNAME MX TXT SRV CAA NS – geprüft, Serial +1, kzonecheck vor dem Aktivieren
    spiel DIENST PORT [--name=mc] [--ziel=node2] [--zone=D] [--ohne-cname] [--prio=N] [--gewicht=N]
                                             🎮 Spiel-Adresse ohne Port: nur Spiel + Port – Name (mc/ts/mumble, sonst mc2 …) und Ziel (gespeichert oder
                                             node2/node/play/game) sind Vorgaben; legt SRV (+ CNAME auf den Namen) an. DIENST minecraft|ts3|mumble;
                                             Bedrock/Steam-Spiele (Valheim, Rust, ARK, CS2 …) kennen kein SRV
    spiel ziel [NAME]                        Standard-Ziel für Spiele zeigen/setzen
    spiel liste | spiel pruefen NAME DIENST  vorhandene Spiel-Adressen / SRV + Ziel auf ns1 (ns2) prüfen
    import D --datei=zone.txt                BIND-Export (z. B. netcup) übernehmen; NS/SOA werden ersetzt
    uebernehmen D [--namen=a,b] [--von=NS] [--aktivieren]   aktuelle öffentliche Einträge abfragen → Vorschau → Zone
    dnssec an|aus|status D                   automatisches Signieren (ECDSA P-256), DS-Eintrag für den Registrar
    sekundaer kopplung | verbinden root@HOST       (auf ns1) Kopplungsdatei 0600 bzw. direkt über SSH koppeln
    sekundaer einrichten --datei=DATEI | zonen-sync  (auf ns2) einrichten, Datei wird danach gelöscht
    sekundaer extern add NAME --ip=IP[,IP] [--transfer-ip=IP[,IP]] [--tsig|--ohne-tsig]
                                             fremde Nameserver (z. B. des Hosters) als Sekundär: AXFR/IXFR nur von den Transfer-IPs
                                             (Standard: --ip), NOTIFY an alle; mit TSIG → Schlüssel für den Anbieter in Datei 0600
    sekundaer extern entfernen NAME | liste  austragen / anzeigen – NS-Satz aller Zonen wird angepasst (Serial +1, kzonecheck)
    pruefen D                                Serial ns1/ns2/extern, Delegation, Glue, DNSSEC, Rekursion aus – Schritte beim Registrar
    remove                                   abschalten (Zonen + Schlüssel bleiben als Kopie)
  Beim Registrar ändert GhostNode nie etwas – „pruefen“ zeigt die Schritte.
EOF
}
cmd_dns() {   # ghostnode dns …
    local pos=() a dd=0
    for a in "${ARGS[@]}"; do
        if [ "$dd" = 1 ]; then pos+=("$a"); continue; fi
        case "$a" in --) dd=1 ;; -*) ;; *) pos+=("$a") ;; esac
    done
    [ "${pos[0]:-}" = dns ] && pos=("${pos[@]:1}")
    dns_flag --leise && DNS_QUIET=1
    local sub=${pos[0]:-status} d=${pos[2]:-}
    case "$sub" in
        status) dns_status ;;
        install|update) if [ "$sub" = update ]; then dns_installed || die "Nicht eingerichtet."; dns_update; ok "DNS-Einstellungen aktuell"; else dns_install; fi ;;
        zone|zonen|domain|domains)
            case "${pos[1]:-liste}" in
                liste|list) dns_load; echo "  Zonen ($([ "$DNS_ROLE" = sekundaer ] && echo 'Sekundär' || echo 'Primär')):"; dns_zones | while read -r z; do echo "    $z$(dns_dnssec_on "$z" && echo ' (DNSSEC)')"; done ;;
                add|neu) dns_need_primary; dns_zone_add "$(printf '%s' "$d" | tr 'A-Z' 'a-z')" "$(dns_opt --vorlage || echo ghostnode)" ;;
                remove|entfernen|del) dns_need_primary; dns_zone_remove "$(printf '%s' "$d" | tr 'A-Z' 'a-z')" ;;
                *) die "Aufruf: ghostnode dns zone liste | domain add D [--vorlage=ghostnode|leer] | domain remove D" ;;
            esac ;;
        eintrag|eintraege|records|rr)
            dns_need_primary
            case "${pos[1]:-}" in
                liste|list) dns_rr_list "$(printf '%s' "$d" | tr 'A-Z' 'a-z')" ;;
                add|neu) [ "${#pos[@]}" -ge 6 ] || die "Aufruf: ghostnode dns eintrag add DOMAIN NAME TYP WERT [--ttl=3600]"
                    dns_rr_change add "${d,,}" "${pos[3]}" "${pos[4]}" "$(printf '%s ' "${pos[@]:5}" | sed 's/ $//')" ;;
                del|loeschen|löschen) [ "${#pos[@]}" -ge 5 ] || die "Aufruf: ghostnode dns eintrag del DOMAIN NAME TYP [WERT]"
                    dns_rr_change del "${d,,}" "${pos[3]}" "${pos[4]}" "$(printf '%s ' "${pos[@]:5}" | sed 's/ $//')" ;;
                aendern|ändern|edit) [ "${#pos[@]}" -eq 7 ] || die "Aufruf: ghostnode dns eintrag aendern DOMAIN NAME TYP \"ALTER WERT\" \"NEUER WERT\" [--ttl=N]"
                    dns_rr_change aendern "${d,,}" "${pos[3]}" "${pos[4]}" "${pos[5]}" "${pos[6]}" ;;
                *) die "Aufruf: ghostnode dns eintrag liste D | add D NAME TYP WERT [--ttl=N] | del D NAME TYP [WERT] | aendern D NAME TYP ALT NEU" ;;
            esac ;;
        spiel|spiele|spieladresse)
            case "${pos[1]:-}" in
                liste|list|'') dns_need_primary; dns_spiel_list ;;
                pruefen|prüfen|check) dns_spiel_check "${pos[2]:-}" "${pos[3]:-}"; [ "${FAILS:-0}" -eq 0 ] || exit 1 ;;
                ziel) dns_need_primary; if [ -z "${pos[2]:-}" ]; then cat "$(dns_spiel_ziel_file)" 2>/dev/null || echo "(kein Standard-Ziel gesetzt)"
                      else dns_host_ok "${pos[2]}" || die "Ungültiges Ziel."; printf '%s\n' "${pos[2],,}" > "$(dns_spiel_ziel_file)"; ok "Standard-Ziel für Spiele: ${pos[2],,}"; fi ;;
                *) [ "${#pos[@]}" -eq 3 ] || die "Aufruf: ghostnode dns spiel DIENST PORT [--name=mc] [--ziel=node2] [--zone=D] [--ohne-cname] [--prio=N] [--gewicht=N] | liste | pruefen NAME DIENST | ziel [NAME]   (DIENST: minecraft|ts3|mumble)"
                   dns_spiel_auto "${pos[1]}" "${pos[2]}" ;;
            esac ;;
        import) dns_need_primary; dns_import "$(printf '%s' "${pos[1]:-}" | tr 'A-Z' 'a-z')" ;;
        uebernehmen|übernehmen|takeover) dns_need_primary; dns_takeover "$(printf '%s' "${pos[1]:-}" | tr 'A-Z' 'a-z')" ;;
        dnssec) dns_need_primary; dns_dnssec "${pos[1]:-status}" "$(printf '%s' "${pos[2]:-}" | tr 'A-Z' 'a-z')" ;;
        sekundaer|sekundär|secondary)
            case "${pos[1]:-}" in
                kopplung|pairing) dns_pair_file ;;
                verbinden|connect) dns_pair_ssh "${pos[2]:-}" ;;
                vorbereiten|prepare) dns_ns2_prepare "${pos[2]:-}" ;;
                einrichten|setup) dns_secondary_setup ;;
                zonen-sync|sync) if dns_load && [ "$DNS_ROLE" = primaer ]; then dns_push_zones || exit 1; else dns_secondary_sync; fi ;;
                extern|external)
                    case "${pos[2]:-liste}" in
                        add|neu) dns_ext_add "${pos[3]:-}" ;;
                        entfernen|remove|del) dns_ext_del "${pos[3]:-}" ;;
                        liste|list) dns_ext_list ;;
                        *) die "Aufruf: ghostnode dns sekundaer extern add NAME --ip=IP[,IP] [--transfer-ip=IP[,IP]] [--tsig|--ohne-tsig] | entfernen NAME | liste" ;;
                    esac ;;
                *) die "Aufruf: ghostnode dns sekundaer vorbereiten IPv4 [--ip6=] | kopplung | verbinden root@HOST [--ip6=] | einrichten --datei=DATEI | zonen-sync | extern add|entfernen|liste" ;;
            esac ;;
        pruefen|prüfen|check) dns_check "$(printf '%s' "${pos[1]:-}" | tr 'A-Z' 'a-z')"; [ "${FAILS:-0}" -eq 0 ] || exit 1 ;;
        export) dns_export ;;
        remove|entfernen) dns_remove ;;
        hilfe|help) dns_help ;;
        *) dns_help; die "Unbekannter Unterbefehl: $sub" ;;
    esac
}
# <<< gn-dns
