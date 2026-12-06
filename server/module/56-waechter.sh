# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-waechter: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-waechter (externer Wächter auf einem zweiten Server: prüft den Hauptserver von außen und meldet Ausfälle – Tests: tools/tests/waechter_root_test.sh)
# Eigene Umsetzung. Gelesen (nur Schnittstellen, kein fremder Code): ntfy-Dokumentation docs.ntfy.sh/publish/ (POST an die Topic-Adresse,
# Kopfzeilen X-Title/X-Priority/X-Tags, Zugriffstoken als „Authorization: Bearer …“; ntfy selbst: Apache-2.0/GPL-2.0, ntfy.sh oder selbst
# betrieben) und Discord-Doku „Execute Webhook“ (embeds, allowed_mentions).
#   Zweck   Fällt der Hauptserver ganz aus, kann er nichts mehr melden. Der Wächter läuft auf einem ZWEITEN Server (z. B. dem kleinen
#           ns2-Server) und prüft von außen: Webseite, Status-Seite (deckt Bot/Mumble/Live ab, solange die Seite selbst läuft), beide
#           Nameserver (SOA direkt, ohne Rekursion, Serial-Vergleich), Mail (SMTP-Begrüßung, IMAPS) und die HypeRate-Weiterleitung.
#   Regeln  ausgefallen erst nach 2 Fehlschlägen hintereinander (≈ 2 min, kein Flattern); eine Meldung beim Ausfall, Erinnerung alle
#           60 min, eine Meldung bei Rückkehr mit Dauer. Warnungen (Zertifikat < 14 Tage, Status-Seite meldet Störung, Serial > 30 min
#           verschieden) ebenfalls erst nach 2 Läufen, Erinnerung einmal am Tag. Schlägt mehr als die Hälfte gleichzeitig fehl UND sind die
#           neutralen Anker (1.1.1.1, 9.9.9.9 – nur Verbindungsaufbau) nicht erreichbar, liegt es am eigenen Netz: nichts melden, Zustände
#           nicht ändern, nur lokal protokollieren. Nicht zugestellte Meldungen werden bis 2 h lang im nächsten Lauf nachgeschickt.
#   Geheim  Discord-Webhook, ntfy-Adresse (der Topic-Name wirkt wie ein Passwort) und ntfy-Token nur in /etc/ghostnode/waechter.env (0600),
#           Eingabe nur unsichtbar (stdin); an curl nur über eine 0600-Datei (--config), Nachricht über stdin – nie in argv/ps, Protokoll,
#           waechter.conf oder auf dem Bildschirm. Meldungen enthalten nie Geheimnisse.
#   Dienst  ghostnode-waechter.timer (jede Minute) → ghostnode-waechter.service (oneshot, gehärtet; schreibt nur /var/lib/ghostnode-waechter).
#           Zustand je Prüfung als kleine Datei (tmp + mv), Lauf ≤ 50 s (je Prüfung ≤ 10 s, parallel mit Obergrenze).
WA_CONF=${WA_CONF:-$CONF_DIR/waechter.conf}
WA_ENV=${WA_ENV:-$CONF_DIR/waechter.env}
WA_STATE=${WA_STATE:-/var/lib/ghostnode-waechter}
WA_UNIT_DIR=${WA_UNIT_DIR:-/etc/systemd/system}
WA_CMD=${WA_CMD:-/usr/local/bin/ghostnode}
WA_UNIT=ghostnode-waechter
WA_ANKER=${WA_ANKER:-1.1.1.1:443 9.9.9.9:443}   # neutrale Anker: nur Verbindungsaufbau (kein Inhalt, keine Daten)
WA_HETZNER_NS=213.239.242.238                     # ns1.first-ns.de (Hetzner-Sekundär-Nameserver)
WA_TZ=${WA_TZ:-Europe/Berlin}
WA_PARALLEL=${WA_PARALLEL:-8}                     # höchstens so viele Prüfungen gleichzeitig
WA_REMIND=3600 WA_WARN_REMIND=86400 WA_CERT_DAYS=14 WA_SERIAL_GRACE=1800 WA_CERT_EVERY=21600 WA_QUEUE_MAX=7200
WA_TYPEN="https antwort status tcp smtp tls dns"
WA_ZIEL=; WA_IP=; WA_AN=1; WA_CHECKS=()           # WA_CHECKS: "NAME TYP ZIEL"
WA_DISCORD_URL=; WA_NTFY_URL=; WA_NTFY_TOKEN=
WA_RE_DOMAIN='^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$'
WA_RE_IP4='^((25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])$'
WA_RE_HOSTPORT='^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*:[0-9]{1,5}$'
WA_RE_URL='^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/?=&%:+,-]*)?$'
WA_RE_DISCORD='^https://(discord\.com|discordapp\.com)/api/webhooks/[0-9]+/[A-Za-z0-9_-]+$'
WA_RE_NTFY='^https://[a-z0-9.-]+/[A-Za-z0-9_-]{6,64}$'
WA_RE_TOKEN='^[A-Za-z0-9_.-]{8,200}$'

wa_now() { if [ -n "${WA_NOW:-}" ]; then printf '%s\n' "$WA_NOW"; else date +%s; fi; }
wa_domain_ok() { [[ "${1:-}" =~ $WA_RE_DOMAIN ]]; }
wa_ip4_ok() { [[ "${1:-}" =~ $WA_RE_IP4 ]]; }
wa_ip6_ok() { [[ "${1:-}" =~ ^[0-9a-fA-F:]{2,39}$ && "$1" == *:*:* ]]; }
wa_name_ok() { [[ "${1:-}" =~ ^[a-z0-9][a-z0-9_-]{0,31}$ ]]; }
wa_url_ok() { [[ "${1:-}" =~ $WA_RE_URL ]]; }
wa_hostport_ok() { [[ "${1:-}" =~ $WA_RE_HOSTPORT ]] || return 1; local p=$((10#${1##*:})); [ "$p" -ge 1 ] && [ "$p" -le 65535 ]; }
wa_discord_ok() { [[ "${1:-}" =~ $WA_RE_DISCORD ]]; }
wa_ntfy_ok() { [[ "${1:-}" =~ $WA_RE_NTFY ]]; }
wa_token_ok() { [[ "${1:-}" =~ $WA_RE_TOKEN ]]; }
wa_target_ok() {   # wa_target_ok TYP ZIEL
    case "${1:-}" in
        https|antwort|status) wa_url_ok "${2:-}" ;;
        tcp|smtp|tls) wa_hostport_ok "${2:-}" ;;
        dns) wa_ip4_ok "${2:-}" || wa_ip6_ok "${2:-}" ;;
        *) return 1 ;;
    esac
}
wa_clean() {   # stdin → eine Zeile ohne Steuerzeichen, höchstens N Zeichen (Texte von außen, z. B. Namen aus der Status-Seite)
    local s; s=$(cat); s=${s//[[:cntrl:]]/ }; printf '%s' "${s:0:${1:-200}}"
}
wa_hhmm() {   # Uhrzeit (heute) bzw. Datum + Uhrzeit (älter als 20 h) in WA_TZ
    local t=${1:-0} now; now=$(wa_now)
    if [ $((now - t)) -gt 72000 ]; then TZ=$WA_TZ date -d "@$t" '+%d.%m. %H:%M'; else TZ=$WA_TZ date -d "@$t" '+%H:%M'; fi
}
wa_dauer() {   # Sekunden → „7 min“ / „2 h 5 min“
    local m=$(( (${1:-0} + 30) / 60 )); [ "$m" -ge 1 ] || m=1
    if [ "$m" -ge 60 ]; then printf '%s h %s min' $((m / 60)) $((m % 60)); else printf '%s min' "$m"; fi
}
wa_log() {   # lokales Protokoll (0600, wird gekürzt) – nie Geheimnisse
    [ -d "$WA_STATE" ] || return 0
    local f="$WA_STATE/waechter.log"
    printf '%s %s\n' "$(TZ=$WA_TZ date -d "@$(wa_now)" '+%F %T')" "$*" >> "$f" 2>/dev/null || return 0
    if [ "$(wc -l < "$f")" -gt 2000 ]; then local t; t=$(mktemp "$WA_STATE/.log.XXXXXX") && tail -n 1000 "$f" > "$t" && mv -f "$t" "$f"; fi
    return 0
}

# ---- Einstellungen (waechter.conf wird gelesen, nie ausgeführt) und Geheimnisse (waechter.env, 0600)
wa_defaults() {   # wa_defaults DOMAIN IP → Standard-Prüfungen
    printf '%s\n' "web https https://$1/" "status status https://$1/status.php?format=json" "dns-ns1 dns $2" "dns-hetzner dns $WA_HETZNER_NS" \
        "mail-smtp smtp mail.$1:25" "mail-imap tls mail.$1:993" "hr antwort https://hr.$1/"
}
wa_conf_load() {
    WA_ZIEL=; WA_IP=; WA_AN=1; WA_CHECKS=()
    [ -f "$WA_CONF" ] || return 1
    local k a b c rest v
    while IFS=' ' read -r k a b c rest || [ -n "$k" ]; do
        case "$k" in
            ''|'#'*) ;;
            ziel=*) v=${k#ziel=}; if wa_domain_ok "$v"; then WA_ZIEL=$v; fi ;;
            ip=*) v=${k#ip=}; if wa_ip4_ok "$v"; then WA_IP=$v; fi ;;
            an=*) [ "${k#an=}" = 0 ] && WA_AN=0 || WA_AN=1 ;;
            check) if wa_name_ok "$a" && wa_target_ok "$b" "$c" && [ -z "$rest" ]; then WA_CHECKS+=("$a $b $c")
                   else echo "  ⚠ ungültige Zeile in $WA_CONF übersprungen (check ${a:-?})" >&2; fi ;;
        esac
    done < "$WA_CONF"
    [ -n "$WA_ZIEL" ]
}
wa_conf_save() {
    local tmp l
    tmp=$(mktemp "$WA_CONF.XXXXXX")
    {
        echo "# GhostNode Wächter – geschrieben von „ghostnode waechter“. Keine Geheimnisse hier (Meldewege: $WA_ENV, 0600)."
        echo "# Zeilen: ziel=DOMAIN · ip=IPv4 des Hauptservers · an=1|0 · check NAME TYP ZIEL (Typen: $WA_TYPEN)"
        echo "ziel=$WA_ZIEL"; echo "ip=$WA_IP"; echo "an=$WA_AN"
        for l in "${WA_CHECKS[@]}"; do echo "check $l"; done
    } > "$tmp"
    chmod 640 "$tmp"; chown root:root "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$WA_CONF"
}
wa_env_load() {   # liest nur die drei bekannten Werte in gültiger Form
    WA_DISCORD_URL=; WA_NTFY_URL=; WA_NTFY_TOKEN=
    [ -f "$WA_ENV" ] || return 0
    local line k v
    while IFS= read -r line || [ -n "$line" ]; do
        k=${line%%=*}; v=${line#*=}; v=${v#\'}; v=${v%\'}
        case "$k" in
            WA_DISCORD_URL) if wa_discord_ok "$v"; then WA_DISCORD_URL=$v; fi ;;
            WA_NTFY_URL) if wa_ntfy_ok "$v"; then WA_NTFY_URL=$v; fi ;;
            WA_NTFY_TOKEN) if wa_token_ok "$v"; then WA_NTFY_TOKEN=$v; fi ;;
        esac
    done < "$WA_ENV"
    return 0
}
wa_env_save() { install -d -m 750 "$(dirname "$WA_ENV")"; save_kv "$WA_ENV" WA_DISCORD_URL WA_NTFY_URL WA_NTFY_TOKEN; chmod 600 "$WA_ENV"; chown root:root "$WA_ENV" 2>/dev/null || true; }
wa_ask_secret() {   # wa_ask_secret VAR "Frage" – unsichtbar, nur stdin (nie argv); Leerzeichen werden entfernt
    local _v=''
    read -r -s -p "  $2: " _v || _v=''
    [ -t 0 ] && echo >&2
    _v=${_v//[[:space:]]/}
    printf -v "$1" '%s' "$_v"
}
wa_has_channel() { [ -n "$WA_DISCORD_URL" ] || [ -n "$WA_NTFY_URL" ]; }

# ---- Zustand je Prüfung (kleine Dateien, atomar: tmp + mv)
wa_state_read() {   # setzt S_st S_f S_w S_since S_ff S_la S_at S_res S_msg S_serial S_cert_end S_cert_at S_neu
    S_st=ok S_f=0 S_w=0 S_since=0 S_ff=0 S_la=0 S_at=0 S_res='' S_msg='' S_serial='' S_cert_end='' S_cert_at=0 S_neu=1
    local f="$WA_STATE/check-$1.state" line k v
    [ -f "$f" ] || return 0
    S_neu=0
    while IFS= read -r line || [ -n "$line" ]; do
        k=${line%%=*}; v=${line#*=}
        case "$k" in
            st) case "$v" in ok|down|warn) S_st=$v ;; esac ;;
            res) case "$v" in ok|fail|warn) S_res=$v ;; esac ;;
            f|w|since|ff|la|at|cert_at) if [[ "$v" =~ ^[0-9]{1,12}$ ]]; then printf -v "S_$k" '%s' "$v"; fi ;;
            serial|cert_end) if [[ "$v" =~ ^[0-9]{1,12}$ ]]; then printf -v "S_$k" '%s' "$v"; fi ;;
            msg) S_msg=$v ;;
        esac
    done < "$f"
    return 0
}
wa_state_write() {   # wa_state_write NAME – schreibt S_* atomar
    local tmp
    tmp=$(mktemp "$WA_STATE/.check-$1.XXXXXX") || return 1
    printf 'st=%s\nf=%s\nw=%s\nsince=%s\nff=%s\nla=%s\nat=%s\nres=%s\nmsg=%s\nserial=%s\ncert_end=%s\ncert_at=%s\n' \
        "$S_st" "$S_f" "$S_w" "$S_since" "$S_ff" "$S_la" "$S_at" "$S_res" "$S_msg" "$S_serial" "$S_cert_end" "$S_cert_at" > "$tmp" || { rm -f "$tmp"; return 1; }
    mv -f "$tmp" "$WA_STATE/check-$1.state" || { rm -f "$tmp"; return 1; }
}
wa_kv_get() { [ -f "$WA_STATE/$1" ] || return 0; sed -n "s/^$2=\([0-9]\{1,12\}\)$/\1/p" "$WA_STATE/$1" | head -n 1; }
wa_kv_set() {   # wa_kv_set DATEI SCHLÜSSEL WERT (atomar)
    local tmp; tmp=$(mktemp "$WA_STATE/.$1.XXXXXX") || return 1
    printf '%s=%s\n' "$2" "$3" > "$tmp" && mv -f "$tmp" "$WA_STATE/$1" || { rm -f "$tmp"; return 1; }
}

# ---- Entscheidung (reine Funktion, ohne Datei/Netz – getestet)
# wa_decide ZUSTAND FEHLER WARNUNGEN SEIT ERSTER_FEHLER LETZTE_MELDUNG ERGEBNIS JETZT
#   → „ZUSTAND FEHLER WARNUNGEN SEIT ERSTER_FEHLER LETZTE_MELDUNG AKTION DAUER“
#   AKTION: none | down | erinnerung | zurueck | warnung | warnung-erinnerung | warnung-weg;  DAUER in Sekunden (seit Beginn des Ausfalls)
wa_decide() {
    local st=${1:-ok} f=${2:-0} w=${3:-0} since=${4:-0} ff=${5:-0} la=${6:-0} r=${7:-fail} now=${8:-0} act=none dauer=0
    [ "$since" -gt 0 ] || since=$now
    case "$r" in
        fail)
            f=$((f + 1)); w=0
            if [ "$f" -eq 1 ] || [ "$ff" -eq 0 ]; then ff=$now; fi
            if [ "$st" != down ]; then
                if [ "$f" -ge 2 ]; then st=down; since=$ff; la=$now; act=down; dauer=$((now - ff)); fi
            elif [ $((now - la)) -ge "$WA_REMIND" ]; then la=$now; act=erinnerung; dauer=$((now - since)); fi ;;
        warn)
            f=0; ff=0; w=$((w + 1))
            if [ "$st" = down ]; then act=zurueck; dauer=$((now - since)); st=warn; since=$now; la=$now
            elif [ "$st" != warn ]; then
                if [ "$w" -ge 2 ]; then st=warn; since=$now; la=$now; act=warnung; fi
            elif [ $((now - la)) -ge "$WA_WARN_REMIND" ]; then la=$now; act=warnung-erinnerung; fi ;;
        *)
            f=0; ff=0; w=0
            if [ "$st" = down ]; then act=zurueck; dauer=$((now - since)); elif [ "$st" = warn ]; then act=warnung-weg; fi
            if [ "$st" != ok ]; then st=ok; since=$now; la=0; fi ;;
    esac
    printf '%s %s %s %s %s %s %s %s\n' "$st" "$f" "$w" "$since" "$ff" "$la" "$act" "$dauer"
}
wa_text() {   # wa_text AKTION NAME SEIT DAUER MELDUNG → eine Zeile für Discord/ntfy (nie Geheimnisse)
    case "$1" in
        down) printf '🔴 GhostNode: %s ausgefallen (seit %s) – %s' "$2" "$(wa_hhmm "$3")" "$5" ;;
        erinnerung) printf '🔴 GhostNode: %s weiterhin ausgefallen (seit %s, %s) – %s' "$2" "$(wa_hhmm "$3")" "$(wa_dauer "$4")" "$5" ;;
        zurueck) printf '🟢 GhostNode: %s wieder erreichbar nach %s' "$2" "$(wa_dauer "$4")"; [ -z "${6:-}" ] || printf ' (⚠ %s)' "$5" ;;
        warnung|warnung-erinnerung) printf '⚠ GhostNode: %s (%s)' "$5" "$2" ;;
        warnung-weg) printf '🟢 GhostNode: %s wieder ohne Warnung' "$2" ;;
    esac
}

# ---- Prüfungen (je ≤ 10 s; Werkzeuge: curl, openssl, kdig/dig, bash /dev/tcp)
wa_connect() { timeout 6 bash -c 'exec 3<>"/dev/tcp/$1/$2"' _ "$1" "$2" 2>/dev/null; }
wa_banner() {   # erste Zeile, die der Server schickt (SMTP: „220 …“), danach QUIT
    timeout 10 bash -c 'exec 3<>"/dev/tcp/$1/$2" || exit 1; IFS= read -r -t 8 l <&3 || exit 2; printf "QUIT\r\n" >&3; printf "%s\n" "$l"' _ "$1" "$2" 2>/dev/null
}
wa_tls_end() {   # wa_tls_end HOST PORT → Ablauf des Zertifikats (Epoch) nach geprüftem Handshake; sonst Rückgabe 1
    local pem end rc=0 vf=(-verify_hostname "$1")
    wa_ip4_ok "$1" && vf=(-verify_ip "$1")
    pem=$(timeout 10 openssl s_client -connect "$1:$2" -servername "$1" "${vf[@]}" -verify_return_error </dev/null 2>/dev/null) || rc=$?
    [ "$rc" = 0 ] || return 1
    end=$(printf '%s\n' "$pem" | openssl x509 -noout -enddate 2>/dev/null) || return 1
    end=${end#notAfter=}; [ -n "$end" ] || return 1
    date -d "$end" +%s 2>/dev/null
}
wa_soa() {   # wa_soa SERVER-IP → SOA-Serial der Zone WA_ZIEL, direkt gefragt, ohne Rekursion
    local out rc=0
    if command -v kdig >/dev/null 2>&1; then out=$(timeout 10 kdig +norec +time=5 +retry=0 +short "@$1" "$WA_ZIEL" SOA 2>/dev/null) || rc=$?
    elif command -v dig >/dev/null 2>&1; then out=$(timeout 10 dig +norecurse +time=5 +tries=1 +short "@$1" "$WA_ZIEL" SOA 2>/dev/null) || rc=$?
    else return 2; fi
    [ "$rc" = 0 ] || return 1
    out=$(printf '%s\n' "$out" | awk 'NF >= 7 && $3 ~ /^[0-9]+$/ {print $3; exit}')
    [ -n "$out" ] || return 1
    printf '%s\n' "$out"
}
wa_curl_msg() {
    case "$1" in
        6) echo "Name nicht auflösbar (DNS)" ;; 7) echo "keine Verbindung" ;; 28|124) echo "Zeitüberschreitung (10 s)" ;;
        35|53|54|58|59|60|66|77|80|82|83|90|91) echo "TLS-Fehler (Zertifikat/Handshake)" ;; 52) echo "leere Antwort" ;; 56) echo "Verbindung abgebrochen" ;;
        *) echo "Fehler (curl $1)" ;;
    esac
}
wa_cert_warn() {   # wa_cert_warn HOST ABLAUF JETZT → Warntext oder nichts
    [ -n "${2:-}" ] || return 0
    local d=$(( ($2 - $3) / 86400 ))
    if [ "$2" -le "$3" ]; then printf 'Zertifikat für %s ist abgelaufen' "$1"
    elif [ "$d" -lt "$WA_CERT_DAYS" ]; then printf 'Zertifikat für %s läuft in %s Tagen ab' "$1" "$d"; fi
}
wa_run_one() {   # wa_run_one NAME TYP ZIEL ALT_CERT_END ALT_CERT_AT JETZT → Zeilen res= msg= [serial=] [cert_end=] [cert_at=]
    local typ=$2 z=$3 ce=${4:-} ca=${5:-0} now=$6 res=fail msg='' warnm='' rc=0 code='' out='' host port body down
    case "$typ" in
        https|antwort|status)
            host=${z#https://}; host=${host%%/*}; port=443
            if [[ "$host" == *:* ]]; then port=${host##*:}; host=${host%:*}; fi
            body=$(mktemp "${WA_RUN:-${TMPDIR:-/tmp}}/.b.XXXXXX")
            code=$(timeout 12 curl -sS -o "$body" -w '%{http_code}' --max-time 10 --connect-timeout 5 --max-filesize 2000000 --proto '=https' \
                -A 'GhostNode-Waechter/1' "$z" 2>/dev/null) || rc=$?
            [[ "$code" =~ ^[0-9]{3}$ ]] || code=000
            if [ "$rc" != 0 ]; then msg=$(wa_curl_msg "$rc")
            elif [ "$typ" = antwort ]; then
                msg="HTTP $code"; if [ "$code" -ge 100 ] && [ "$code" -lt 500 ]; then res=ok; fi
            else
                msg="HTTP $code"; if [[ "$code" =~ ^[23] ]]; then res=ok; fi
            fi
            if [ "$res" = ok ] && [ "$typ" = status ]; then
                if ! jq -e 'type == "object"' "$body" >/dev/null 2>&1; then res=fail; msg="keine gültige JSON-Antwort (HTTP $code)"
                else
                    down=$(jq -r '[.services[]? | select(type == "object") | select(((.state // "up") | tostring) != "up")
                        | "\((.name // .id // "?") | tostring) (\(.state | tostring | ascii_downcase))"] | join(", ")' "$body" 2>/dev/null | wa_clean 300) || down=''
                    [ -z "$down" ] || warnm="laut Status-Seite: $down"
                    if jq -e '.stale == true' "$body" >/dev/null 2>&1; then warnm="${warnm:+$warnm; }Status-Seite: letzte Messung über 1 h alt"; fi
                fi
            fi
            rm -f "$body"
            if [ "$res" = ok ]; then
                if [ -z "$ce" ] || [ $((now - ca)) -ge "$WA_CERT_EVERY" ]; then
                    out=$(wa_tls_end "$host" "$port") || out=''
                    if [ -n "$out" ]; then ce=$out; ca=$now; fi
                fi
                out=$(wa_cert_warn "$host" "$ce" "$now"); [ -z "$out" ] || warnm="${warnm:+$warnm; }$out"
            fi ;;
        tcp)
            host=${z%:*}; port=${z##*:}
            if wa_connect "$host" "$port"; then res=ok; msg="Port $port offen"; else msg="keine Verbindung zu Port $port"; fi ;;
        smtp)
            host=${z%:*}; port=${z##*:}
            out=$(wa_banner "$host" "$port") || true; out=${out//$'\r'/}
            if [[ "$out" == 220* ]]; then res=ok; msg="SMTP-Begrüßung 220"
            elif [ -z "$out" ]; then msg="keine Antwort auf Port $port"
            else msg="unerwartete Antwort: $(printf '%s' "$out" | wa_clean 60)"; fi ;;
        tls)
            host=${z%:*}; port=${z##*:}
            out=$(wa_tls_end "$host" "$port") || out=''
            if [ -n "$out" ]; then res=ok; msg="TLS ok (Port $port)"; ce=$out; ca=$now
                out=$(wa_cert_warn "$host" "$ce" "$now"); [ -z "$out" ] || warnm=$out
            else msg="TLS-Handshake fehlgeschlagen (Port $port)"; fi ;;
        dns)
            out=$(wa_soa "$z") || rc=$?
            if [ "$rc" = 0 ] && [ -n "$out" ]; then res=ok; msg="Serial $out"; echo "serial=$out"
            elif [ "$rc" = 2 ]; then msg="kein kdig/dig installiert"
            else msg="keine Antwort für $WA_ZIEL (SOA)"; fi ;;
        *) msg="unbekannter Typ" ;;
    esac
    if [ "$res" = ok ] && [ -n "$warnm" ]; then res=warn; msg=$warnm; fi
    echo "res=$res"
    echo "msg=$(printf '%s' "$msg" | wa_clean 300)"
    [ -z "$ce" ] || { echo "cert_end=$ce"; echo "cert_at=$ca"; }
    return 0
}
wa_anker_ok() { local a; for a in $WA_ANKER; do if wa_connect "${a%:*}" "${a##*:}"; then return 0; fi; done; return 1; }

# ---- Meldewege (Geheimnis nur in einer 0600-Datei für curl --config, Nachricht über stdin)
wa_curl_cfg() { mktemp "$WA_STATE/.curl.XXXXXX"; }   # mktemp legt 0600 an
wa_send() {   # wa_send STUFE TEXT – STUFE rot|gelb|gruen|test; Rückgabe 0, wenn mindestens ein Kanal angenommen hat
    local lvl=$1 text=${2:0:3500} color prio tags cfg code sent=0
    case "$lvl" in rot) color=15158332 prio=4 tags=rotating_light ;; gelb) color=15965202 prio=3 tags=warning ;;
                   gruen) color=3066993 prio=3 tags=white_check_mark ;; *) color=3447003 prio=3 tags=test_tube ;; esac
    install -d -m 700 "$WA_STATE"
    if [ -n "$WA_DISCORD_URL" ]; then
        cfg=$(wa_curl_cfg) || return 1
        printf 'url = "%s"\n' "$WA_DISCORD_URL" > "$cfg"
        code=$(printf '%s' "$text" | jq -Rsc --argjson c "$color" '{username: "GhostNode Wächter", allowed_mentions: {parse: []}, embeds: [{description: ., color: $c}]}' \
            | timeout 15 curl -sS -o /dev/null -w '%{http_code}' --max-time 10 --config "$cfg" -H 'Content-Type: application/json' --data-binary @- 2>/dev/null) || true
        rm -f "$cfg"
        if [[ "${code:-}" =~ ^2 ]]; then sent=$((sent + 1)); WA_SENT_DISCORD=ok; else WA_SENT_DISCORD="HTTP ${code:-000}"; wa_log "Discord: Meldung nicht angenommen (HTTP ${code:-000})"; fi
    fi
    if [ -n "$WA_NTFY_URL" ]; then
        cfg=$(wa_curl_cfg) || return 1
        { printf 'url = "%s"\n' "$WA_NTFY_URL"; [ -z "$WA_NTFY_TOKEN" ] || printf 'header = "Authorization: Bearer %s"\n' "$WA_NTFY_TOKEN"; } > "$cfg"
        code=$(printf '%s' "$text" | timeout 15 curl -sS -o /dev/null -w '%{http_code}' --max-time 10 --config "$cfg" \
            -H 'X-Title: GhostNode Waechter' -H "X-Priority: $prio" -H "X-Tags: $tags" -H 'Content-Type: text/plain; charset=utf-8' --data-binary @- 2>/dev/null) || true
        rm -f "$cfg"
        if [[ "${code:-}" =~ ^2 ]]; then sent=$((sent + 1)); WA_SENT_NTFY=ok; else WA_SENT_NTFY="HTTP ${code:-000}"; wa_log "ntfy: Meldung nicht angenommen (HTTP ${code:-000})"; fi
    fi
    [ "$sent" -gt 0 ]
}
wa_level() {   # schlimmste Stufe der Zeilen (stdin)
    local l lvl=gruen
    while IFS= read -r l; do case "$l" in *'🔴'*) lvl=rot ;; *'⚠'*) [ "$lvl" = rot ] || lvl=gelb ;; esac; done
    printf '%s\n' "$lvl"
}
wa_deliver() {   # wa_deliver JETZT [ZEILE…] – neue Meldungen + nicht zugestellte (≤ 2 h) gemeinsam schicken; scheitert alles → merken
    local now=$1 q="$WA_STATE/offen" lines=() l t txt tmp; shift
    if [ -f "$q" ]; then
        while IFS=$'\t' read -r t l; do
            [[ "$t" =~ ^[0-9]+$ ]] || continue
            [ $((now - t)) -le "$WA_QUEUE_MAX" ] && lines+=("$t"$'\t'"$l")
        done < "$q"
    fi
    for l in "$@"; do lines+=("$now"$'\t'"$l"); done
    [ "${#lines[@]}" -gt 0 ] || { rm -f "$q"; return 0; }
    if ! wa_has_channel; then wa_log "kein Meldeweg eingerichtet – nur hier protokolliert"; rm -f "$q"; return 0; fi
    txt=$(for l in "${lines[@]}"; do t=${l%%$'\t'*}; l=${l#*$'\t'}; if [ "$t" != "$now" ]; then printf '%s (gemeldet verspätet, Stand %s)\n' "$l" "$(wa_hhmm "$t")"; else printf '%s\n' "$l"; fi; done)
    if wa_send "$(printf '%s\n' "$txt" | wa_level)" "$txt"; then rm -f "$q"; return 0; fi
    tmp=$(mktemp "$WA_STATE/.offen.XXXXXX") || return 1
    l=$(( ${#lines[@]} > 30 ? ${#lines[@]} - 30 : 0 ))   # höchstens die letzten 30 Zeilen
    printf '%s\n' "${lines[@]:l}" > "$tmp" && mv -f "$tmp" "$q"
    wa_log "Meldung nicht zugestellt – wird im nächsten Lauf erneut versucht"
    return 1
}

# ---- Ein Lauf (Timer: --leise)
wa_pruefen() {
    local leise=0 a l n typ z now total fails=0 max=0 min='' i=0 out act dauer st f w since ff la sym line
    for a in "$@"; do case "$a" in --leise|-q) leise=1 ;; *) die "Unbekannte Option: $a" ;; esac; done
    wa_conf_load || die "Wächter nicht eingerichtet – zuerst: ghostnode waechter einrichten --ziel=DOMAIN [--ip=IPv4]"
    if [ "$WA_AN" != 1 ] && [ "$leise" = 1 ]; then return 0; fi
    install -d -m 700 "$WA_STATE"
    exec 8>"$WA_STATE/.lock"
    if ! flock -n 8; then echo "  Ein Lauf ist schon aktiv – übersprungen."; return 0; fi
    wa_env_load
    now=$(wa_now); total=${#WA_CHECKS[@]}
    WA_RUN=$(mktemp -d "$WA_STATE/.lauf.XXXXXX")
    for l in "${WA_CHECKS[@]}"; do
        read -r n typ z <<<"$l"
        wa_state_read "$n"
        ( wa_run_one "$n" "$typ" "$z" "$S_cert_end" "$S_cert_at" "$now" > "$WA_RUN/$n.res" 2>/dev/null ) &
        i=$((i + 1))
        if [ "$i" -ge "$WA_PARALLEL" ]; then wait -n || true; i=$((i - 1)); fi
    done
    wait || true
    local -A R=() M=() SER=() CE=() CA=()
    for l in "${WA_CHECKS[@]}"; do
        read -r n typ z <<<"$l"
        R[$n]=fail; M[$n]="keine Antwort (Zeitlimit)"
        [ -f "$WA_RUN/$n.res" ] || continue
        while IFS= read -r line; do
            case "$line" in
                res=*) case "${line#res=}" in ok|fail|warn) R[$n]=${line#res=} ;; esac ;;
                msg=*) M[$n]=${line#msg=} ;;
                serial=*) SER[$n]=${line#serial=} ;;
                cert_end=*) CE[$n]=${line#cert_end=} ;;
                cert_at=*) CA[$n]=${line#cert_at=} ;;
            esac
        done < "$WA_RUN/$n.res"
    done
    rm -rf "$WA_RUN"
    # Serial-Vergleich der DNS-Prüfungen: > 30 min verschieden → ⚠ für die älteren
    for l in "${WA_CHECKS[@]}"; do
        read -r n typ z <<<"$l"
        [ "$typ" = dns ] && [ "${R[$n]}" = ok ] && [ -n "${SER[$n]:-}" ] || continue
        [ "${SER[$n]}" -gt "$max" ] && max=${SER[$n]}
        if [ -z "$min" ] || [ "${SER[$n]}" -lt "$min" ]; then min=${SER[$n]}; fi
    done
    if [ -n "$min" ] && [ "$min" != "$max" ]; then
        local ds; ds=$(wa_kv_get _dns diff_since)
        if [ -z "$ds" ]; then ds=$now; wa_kv_set _dns diff_since "$now" || true; fi
        if [ $((now - ds)) -gt "$WA_SERIAL_GRACE" ]; then
            for l in "${WA_CHECKS[@]}"; do
                read -r n typ z <<<"$l"
                if [ "$typ" = dns ] && [ "${R[$n]}" = ok ] && [ -n "${SER[$n]:-}" ] && [ "${SER[$n]}" -lt "$max" ]; then
                    R[$n]=warn; M[$n]="Serial ${SER[$n]} statt $max (seit $(wa_dauer $((now - ds))) verschieden)"
                fi
            done
        fi
    else
        rm -f "$WA_STATE/_dns"
    fi
    # eigenes Netz gestört? (mehr als die Hälfte fehlgeschlagen UND kein Anker erreichbar) → nichts melden, Zustände bleiben
    for n in "${!R[@]}"; do [ "${R[$n]}" = fail ] && fails=$((fails + 1)); done
    if [ "$total" -gt 0 ] && [ $((fails * 2)) -gt "$total" ] && ! wa_anker_ok; then
        [ -n "$(wa_kv_get _netz since)" ] || wa_kv_set _netz since "$now" || true
        wa_log "eigenes Netz gestört: $fails von $total Prüfungen fehlgeschlagen, Anker ($WA_ANKER) nicht erreichbar – keine Meldung"
        echo "  ⚠ Eigenes Netz des Wächters gestört ($fails von $total fehlgeschlagen, Anker nicht erreichbar) – keine Meldung, Zustände unverändert."
        return 0
    fi
    if [ -f "$WA_STATE/_netz" ]; then wa_log "eigenes Netz wieder in Ordnung"; rm -f "$WA_STATE/_netz"; fi
    local alerts=()
    [ "$leise" = 1 ] || printf '  %-14s %s\n' "Prüfung" "Ergebnis"
    for l in "${WA_CHECKS[@]}"; do
        read -r n typ z <<<"$l"
        wa_state_read "$n"
        out=$(wa_decide "$S_st" "$S_f" "$S_w" "$S_since" "$S_ff" "$S_la" "${R[$n]}" "$now")
        read -r st f w since ff la act dauer <<<"$out"
        S_st=$st S_f=$f S_w=$w S_since=$since S_ff=$ff S_la=$la S_at=$now S_res=${R[$n]} S_msg=${M[$n]}
        [ -z "${SER[$n]:-}" ] || S_serial=${SER[$n]}
        if [ -n "${CE[$n]:-}" ]; then S_cert_end=${CE[$n]}; S_cert_at=${CA[$n]:-$now}; fi
        wa_state_write "$n" || wa_log "Zustand für $n nicht geschrieben"
        if [ "$act" != none ]; then
            line=$(wa_text "$act" "$n" "$since" "$dauer" "${M[$n]}" "$([ "${R[$n]}" = warn ] && echo w)")
            alerts+=("$line"); wa_log "$line"
            [ "$leise" = 0 ] || echo "$line"
        fi
        if [ "$leise" = 0 ]; then
            case "${R[$n]}" in ok) sym=✔ ;; warn) sym=⚠ ;; *) sym=✖ ;; esac
            printf '  %-14s %s %s%s\n' "$n" "$sym" "${M[$n]}" "$([ "${R[$n]}" = fail ] && [ "$st" != down ] && echo " (1. Fehlschlag – Meldung erst beim 2.)")"
        fi
    done
    if [ "${#alerts[@]}" -gt 0 ] || [ -f "$WA_STATE/offen" ]; then
        if wa_deliver "$now" "${alerts[@]}"; then
            [ "$leise" = 1 ] || [ "${#alerts[@]}" = 0 ] || echo "  → Meldung verschickt: ${#alerts[@]} Zeile(n)$(wa_has_channel || echo ' (kein Meldeweg – nur protokolliert)')"
        else echo "  ⚠ Meldung konnte nicht zugestellt werden – nächster Versuch im nächsten Lauf."; fi
    fi
    if [ "$leise" = 0 ] && [ "$fails" -gt 0 ]; then return 1; fi
    return 0
}

# ---- Befehle
wa_status() {
    local l n typ z sym seit last=0
    if ! wa_conf_load; then echo "Wächter nicht eingerichtet – ghostnode waechter einrichten --ziel=DOMAIN [--ip=IPv4 des Hauptservers]"; return 0; fi
    wa_env_load
    echo "GhostNode Wächter → $WA_ZIEL (Hauptserver ${WA_IP:-?})"
    if systemctl is-active --quiet "$WA_UNIT.timer" 2>/dev/null; then echo "  Zeitplan: an (jede Minute)"; else echo "  Zeitplan: aus$([ "$WA_AN" = 0 ] && echo ' (ghostnode waechter an)')"; fi
    [ -z "$(wa_kv_get _netz since)" ] || echo "  ⚠ Eigenes Netz gestört seit $(wa_hhmm "$(wa_kv_get _netz since)") – es wird nichts gemeldet."
    [ ! -s "$WA_STATE/offen" ] || echo "  ⚠ $(wc -l < "$WA_STATE/offen") Meldung(en) warten auf Zustellung."
    printf '  %-14s %-8s %-7s %-13s %s\n' "Prüfung" "Typ" "Zustand" "seit" "letzte Meldung"
    for l in "${WA_CHECKS[@]}"; do
        read -r n typ z <<<"$l"
        wa_state_read "$n"
        if [ "$S_neu" = 1 ]; then printf '  %-14s %-8s %-7s %-13s %s\n' "$n" "$typ" "–" "–" "noch nicht geprüft"; continue; fi
        case "$S_st" in down) sym=✖ ;; warn) sym=⚠ ;; *) sym=✔ ;; esac
        [ "$S_st" = ok ] && [ "$S_res" = fail ] && sym='✔ (1✖)'
        seit=$(TZ=$WA_TZ date -d "@$S_since" '+%d.%m. %H:%M')
        printf '  %-14s %-8s %-7s %-13s %s\n' "$n" "$typ" "$sym" "$seit" "$S_msg"
        [ "$S_at" -le "$last" ] || last=$S_at
    done
    [ "$last" = 0 ] || echo "  Letzter Lauf: $(TZ=$WA_TZ date -d "@$last" '+%d.%m. %H:%M:%S')"
    echo "  Meldewege: Discord $([ -n "$WA_DISCORD_URL" ] && echo ja || echo nein) · ntfy $([ -n "$WA_NTFY_URL" ] && echo "ja$([ -n "$WA_NTFY_TOKEN" ] && echo ' (mit Token)')" || echo nein)"
    wa_has_channel || echo "  ⚠ Kein Meldeweg – ghostnode waechter kanal discord|ntfy"
    return 0
}
wa_kanal_discord() {   # wa_kanal_discord [einrichten] – Enter = unverändert lassen
    local v=''
    echo "  Discord: Server-Einstellungen → Integrationen → Webhooks → „Webhook-URL kopieren“. Eingabe unsichtbar, Enter = unverändert."
    wa_ask_secret v "Discord-Webhook-Adresse"
    if [ -z "$v" ]; then echo "  Discord unverändert ($([ -n "$WA_DISCORD_URL" ] && echo eingerichtet || echo 'nicht eingerichtet'))."; return 0; fi
    wa_discord_ok "$v" || die "Das ist keine Discord-Webhook-Adresse (erwartet https://discord.com/api/webhooks/<Zahl>/<Schlüssel>) – nichts gespeichert."
    WA_DISCORD_URL=$v; wa_env_save; ok "Discord-Webhook gespeichert ($WA_ENV, 0600)"
}
wa_kanal_ntfy() {
    local v='' t=''
    echo "  ntfy (Push aufs Handy, App „ntfy“): Topic-Adresse z. B. https://ntfy.sh/<langer-zufälliger-name> – der Name wirkt wie ein Passwort."
    echo "  Eingabe unsichtbar, Enter = unverändert."
    wa_ask_secret v "ntfy-Topic-Adresse"
    if [ -n "$v" ]; then
        wa_ntfy_ok "$v" || die "Keine gültige ntfy-Adresse (erwartet https://<server>/<topic>, Topic 6–64 Zeichen A-Z a-z 0-9 _ -) – nichts gespeichert."
        WA_NTFY_URL=$v
    fi
    [ -n "$WA_NTFY_URL" ] || { echo "  ntfy nicht eingerichtet."; return 0; }
    wa_ask_secret t "Zugriffstoken (optional, z. B. tk_… bei geschütztem Topic; Enter = keins/unverändert, - = löschen)"
    if [ "$t" = - ]; then WA_NTFY_TOKEN=
    elif [ -n "$t" ]; then wa_token_ok "$t" || die "Ungültiges Token (8–200 Zeichen A-Z a-z 0-9 _ . -) – nichts gespeichert."; WA_NTFY_TOKEN=$t; fi
    wa_env_save; ok "ntfy gespeichert ($WA_ENV, 0600)$([ -n "$WA_NTFY_TOKEN" ] && echo ', mit Token')"
}
wa_kanal() {
    wa_env_load
    case "${1:-}" in
        discord) wa_kanal_discord ;;
        ntfy) wa_kanal_ntfy ;;
        entfernen|remove|loeschen)
            case "${2:-}" in
                discord) WA_DISCORD_URL= ;; ntfy) WA_NTFY_URL=; WA_NTFY_TOKEN= ;;
                *) die "Aufruf: ghostnode waechter kanal entfernen discord|ntfy" ;;
            esac
            wa_env_save; ok "${2} entfernt" ;;
        ''|liste|status) echo "  Discord: $([ -n "$WA_DISCORD_URL" ] && echo ja || echo nein) · ntfy: $([ -n "$WA_NTFY_URL" ] && echo ja || echo nein)" ;;
        *) die "Aufruf: ghostnode waechter kanal discord|ntfy | kanal entfernen discord|ntfy" ;;
    esac
}
wa_test() {
    wa_conf_load || die "Wächter nicht eingerichtet – zuerst: ghostnode waechter einrichten --ziel=DOMAIN"
    wa_env_load
    wa_has_channel || die "Kein Meldeweg eingerichtet – ghostnode waechter kanal discord|ntfy"
    WA_SENT_DISCORD=; WA_SENT_NTFY=
    local rc=0
    wa_send test "🧪 GhostNode Wächter: Testmeldung von $(hostname 2>/dev/null | wa_clean 60) – dieser Meldeweg funktioniert (Ziel $WA_ZIEL)." || rc=1
    [ -z "$WA_DISCORD_URL" ] || { [ "$WA_SENT_DISCORD" = ok ] && ok "Discord: angenommen" || fail "Discord: nicht angenommen ($WA_SENT_DISCORD)"; }
    [ -z "$WA_NTFY_URL" ] || { [ "$WA_SENT_NTFY" = ok ] && ok "ntfy: angenommen" || fail "ntfy: nicht angenommen ($WA_SENT_NTFY)"; }
    if [ "$WA_SENT_DISCORD" != "${WA_DISCORD_URL:+ok}" ] || [ "$WA_SENT_NTFY" != "${WA_NTFY_URL:+ok}" ]; then rc=1; fi
    return "$rc"
}
wa_check_cmd() {
    wa_conf_load || die "Wächter nicht eingerichtet – zuerst: ghostnode waechter einrichten --ziel=DOMAIN"
    local l n typ z neu=()
    case "${1:-liste}" in
        add|neu|hinzufuegen)
            n=${2:-}; typ=${3:-}; z=${4:-}
            [ $# -le 4 ] || die "Zu viele Angaben – Aufruf: ghostnode waechter check add NAME TYP ZIEL"
            wa_name_ok "$n" || die "Name: 1–32 Zeichen a-z 0-9 _ - (Aufruf: ghostnode waechter check add NAME TYP ZIEL)"
            [[ " $WA_TYPEN " == *" $typ "* ]] || die "Typ „$typ“ unbekannt – möglich: $WA_TYPEN"
            wa_target_ok "$typ" "$z" || case "$typ" in
                https|antwort|status) die "Ziel für $typ: https://host[:port]/pfad" ;;
                dns) die "Ziel für dns: IP-Adresse des Nameservers (fragt die SOA von $WA_ZIEL ohne Rekursion)" ;;
                *) die "Ziel für $typ: host:port (z. B. mail.$WA_ZIEL:587)" ;;
            esac
            for l in "${WA_CHECKS[@]}"; do [ "${l%% *}" != "$n" ] || die "Prüfung „$n“ gibt es schon – erst: ghostnode waechter check entfernen $n"; done
            WA_CHECKS+=("$n $typ $z"); wa_conf_save; ok "Prüfung $n ($typ → $z) hinzugefügt – wirkt ab dem nächsten Lauf" ;;
        entfernen|remove|del|loeschen)
            n=${2:-}; wa_name_ok "$n" || die "Aufruf: ghostnode waechter check entfernen NAME"
            for l in "${WA_CHECKS[@]}"; do [ "${l%% *}" = "$n" ] || neu+=("$l"); done
            [ "${#neu[@]}" -lt "${#WA_CHECKS[@]}" ] || die "Prüfung „$n“ gibt es nicht (Liste: ghostnode waechter check liste)"
            WA_CHECKS=("${neu[@]}"); wa_conf_save; rm -f "$WA_STATE/check-$n.state"; ok "Prüfung $n entfernt" ;;
        liste|list)
            printf '  %-14s %-8s %s\n' "Name" "Typ" "Ziel"
            for l in "${WA_CHECKS[@]}"; do read -r n typ z <<<"$l"; printf '  %-14s %-8s %s\n' "$n" "$typ" "$z"; done
            echo "  Typen: https (2xx/3xx + Zertifikat) · antwort (jede HTTP-Antwort < 500) · status (status.php?format=json) · tcp · smtp (220) · tls · dns (SOA)" ;;
        *) die "Aufruf: ghostnode waechter check add NAME TYP ZIEL | check entfernen NAME | check liste" ;;
    esac
}
wa_deps() {
    local pk=()
    command -v curl >/dev/null 2>&1 || pk+=(curl)
    command -v jq >/dev/null 2>&1 || pk+=(jq)
    command -v openssl >/dev/null 2>&1 || pk+=(openssl)
    [ -f /etc/ssl/certs/ca-certificates.crt ] || pk+=(ca-certificates)
    command -v kdig >/dev/null 2>&1 || command -v dig >/dev/null 2>&1 || pk+=(knot-dnsutils)
    if [ "${#pk[@]}" = 0 ]; then ok "Werkzeuge vorhanden (curl, jq, openssl, kdig/dig)"; return 0; fi
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq >/dev/null 2>&1 || true
    if ! apt-get install -y -qq "${pk[@]}" >/dev/null 2>&1; then
        pk=("${pk[@]/knot-dnsutils/dnsutils}")
        apt-get install -y -qq "${pk[@]}" >/dev/null 2>&1 || die "Pakete nicht installierbar: ${pk[*]}"
    fi
    ok "installiert: ${pk[*]}"
}
wa_units_write() {
    local cmd=$WA_CMD
    install -d -m 755 "$WA_UNIT_DIR"
    cat > "$WA_UNIT_DIR/$WA_UNIT.service.tmp" <<EOF
# erzeugt von ghostnode-root.sh (ghostnode waechter einrichten) – externer Wächter für $WA_ZIEL
[Unit]
Description=GhostNode Wächter – prüft $WA_ZIEL von außen
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
ExecStart=$cmd waechter pruefen --leise
TimeoutStartSec=55
Nice=5
UMask=0077
NoNewPrivileges=yes
ProtectSystem=strict
ReadWritePaths=$WA_STATE
PrivateTmp=yes
ProtectHome=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
LockPersonality=yes
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
EOF
    cat > "$WA_UNIT_DIR/$WA_UNIT.timer.tmp" <<EOF
# erzeugt von ghostnode-root.sh (ghostnode waechter einrichten)
[Unit]
Description=GhostNode Wächter jede Minute

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=1s
Persistent=false
Unit=$WA_UNIT.service

[Install]
WantedBy=timers.target
EOF
    mv -f "$WA_UNIT_DIR/$WA_UNIT.service.tmp" "$WA_UNIT_DIR/$WA_UNIT.service"
    mv -f "$WA_UNIT_DIR/$WA_UNIT.timer.tmp" "$WA_UNIT_DIR/$WA_UNIT.timer"
    chmod 644 "$WA_UNIT_DIR/$WA_UNIT.service" "$WA_UNIT_DIR/$WA_UNIT.timer"
}
wa_einrichten() {
    local ziel='' ip='' standard=0 a my4 l d dn i neu=() oldziel=''
    for a in "$@"; do
        case "$a" in --ziel=*) ziel=${a#*=} ;; --ip=*) ip=${a#*=} ;; --standard) standard=1 ;; *) die "Unbekannte Option: $a (ghostnode waechter hilfe)" ;; esac
    done
    ziel=${ziel,,}
    wa_domain_ok "$ziel" || die "Aufruf: ghostnode waechter einrichten --ziel=DOMAIN [--ip=IPv4 des Hauptservers]"
    if [ -z "$ip" ]; then
        ip=$(getent ahostsv4 "ns1.$ziel" 2>/dev/null | awk 'NR == 1 {print $1}') || ip=''
        [ -n "$ip" ] || die "ns1.$ziel ist nicht auflösbar – bitte --ip=<IPv4 des Hauptservers> angeben."
        ok "ns1.$ziel → $ip"
    fi
    wa_ip4_ok "$ip" || die "--ip ist keine gültige IPv4-Adresse."
    my4=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") {print $(i + 1); exit}}') || my4=''
    [ "$my4" != "$ip" ] || die "Das ist der Hauptserver selbst ($ip) – der Wächter gehört auf einen ZWEITEN Server (er soll melden, wenn dieser hier ausfällt)."
    step "Werkzeuge"
    wa_deps
    step "Prüfungen ($WA_CONF)"
    install -d -m 750 "$CONF_DIR"
    if wa_conf_load; then oldziel=$WA_ZIEL; fi
    if [ -z "$oldziel" ] || [ "$oldziel" != "$ziel" ] || [ "$standard" = 1 ]; then
        dn=" $(wa_defaults x x | awk '{printf "%s ", $1}')"
        for l in "${WA_CHECKS[@]}"; do [[ "$dn" == *" ${l%% *} "* ]] || neu+=("$l"); done   # eigene Zusatz-Prüfungen bleiben
        WA_CHECKS=()
        while IFS= read -r d; do WA_CHECKS+=("$d"); done < <(wa_defaults "$ziel" "$ip")
        WA_CHECKS+=("${neu[@]}")
        echo "  Standard-Prüfungen für $ziel gesetzt$([ "${#neu[@]}" = 0 ] || echo " (+${#neu[@]} eigene)")"
    else
        for i in "${!WA_CHECKS[@]}"; do   # neue Hauptserver-IP → dns-ns1 nachziehen
            [ "${WA_CHECKS[$i]}" != "dns-ns1 dns $WA_IP" ] || WA_CHECKS[$i]="dns-ns1 dns $ip"
        done
        echo "  vorhandene Prüfungen bleiben (${#WA_CHECKS[@]}; Standard neu setzen: --standard)"
    fi
    WA_ZIEL=$ziel; WA_IP=$ip; WA_AN=1
    wa_conf_save
    ok "$WA_CONF (0640): ${#WA_CHECKS[@]} Prüfungen – ghostnode waechter check liste"
    step "Meldewege (Eingabe unsichtbar – nie als Argument)"
    wa_env_load
    if [ -n "$WA_DISCORD_URL" ]; then ok "Discord: eingerichtet (ändern: ghostnode waechter kanal discord)"; else wa_kanal_discord; fi
    if [ -n "$WA_NTFY_URL" ]; then ok "ntfy: eingerichtet (ändern: ghostnode waechter kanal ntfy)"; else wa_kanal_ntfy; fi
    [ -f "$WA_ENV" ] || wa_env_save
    wa_has_channel || warn "Kein Meldeweg – der Wächter prüft, meldet aber nichts. Nachholen: ghostnode waechter kanal discord|ntfy"
    step "Dienst"
    install -d -m 700 "$WA_STATE"; chmod 700 "$WA_STATE"
    wa_units_write
    systemctl daemon-reload
    systemctl enable --now "$WA_UNIT.timer" >/dev/null 2>&1 || die "Timer $WA_UNIT.timer ließ sich nicht starten – systemctl status $WA_UNIT.timer"
    ok "$WA_UNIT.timer: jede Minute (gehärtet, schreibt nur $WA_STATE)"
    echo "  Hinweis: Hetzner Cloud sperrt bei neuen Projekten ausgehend Port 25. Zeigt mail-smtp dauerhaft ✖, Freischaltung beantragen oder"
    echo "           ghostnode waechter check entfernen mail-smtp && ghostnode waechter check add mail-submission smtp mail.$ziel:587"
    echo "  Weiter: ghostnode waechter test   ·   ghostnode waechter pruefen   ·   ghostnode waechter status"
}
wa_an() {
    wa_conf_load || die "Wächter nicht eingerichtet – zuerst: ghostnode waechter einrichten --ziel=DOMAIN"
    [ -f "$WA_UNIT_DIR/$WA_UNIT.timer" ] || wa_units_write
    systemctl daemon-reload; systemctl enable --now "$WA_UNIT.timer" >/dev/null 2>&1 || die "Timer ließ sich nicht starten."
    WA_AN=1; wa_conf_save; ok "Wächter an (jede Minute)"
}
wa_aus() {
    wa_conf_load || die "Wächter nicht eingerichtet."
    systemctl disable --now "$WA_UNIT.timer" >/dev/null 2>&1 || true
    WA_AN=0; wa_conf_save; ok "Wächter aus – keine Prüfungen, keine Meldungen (wieder an: ghostnode waechter an)"
}
wa_entfernen() {
    local ja=0 a x bak
    for a in "$@"; do case "$a" in --ja|--yes|-y) ja=1 ;; *) die "Unbekannte Option: $a" ;; esac; done
    if [ ! -f "$WA_CONF" ] && [ ! -f "$WA_UNIT_DIR/$WA_UNIT.timer" ]; then echo "  Wächter ist nicht eingerichtet."; return 0; fi
    if [ "$ja" = 0 ]; then
        [ -t 0 ] || die "Ohne Terminal nur mit --ja."
        read -r -p "  Wächter entfernen (Zeitplan, Dienst, Einstellungen, Meldewege)? „ja“ eingeben: " x
        [ "$x" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    systemctl disable --now "$WA_UNIT.timer" >/dev/null 2>&1 || true
    systemctl stop "$WA_UNIT.service" >/dev/null 2>&1 || true
    rm -f "$WA_UNIT_DIR/$WA_UNIT.timer" "$WA_UNIT_DIR/$WA_UNIT.service"
    systemctl daemon-reload >/dev/null 2>&1 || true
    if [ -f "$WA_CONF" ]; then
        bak="$WA_CONF.bak-$(date +%Y%m%d-%H%M%S)"
        install -m 600 "$WA_CONF" "$bak"; rm -f "$WA_CONF"
        ok "Einstellungen gesichert: $bak (0600)"
    fi
    rm -f "$WA_ENV"; rm -rf "${WA_STATE:?}"
    ok "Wächter entfernt (Meldewege-Zugänge gelöscht, Zustand gelöscht)"
}
wa_help() {
    cat <<EOF
ghostnode waechter – externer Wächter: prüft den Hauptserver von einem ZWEITEN Server aus und meldet Ausfälle (Discord, ntfy)
  einrichten --ziel=DOMAIN [--ip=IPv4] [--standard]   Prüfungen + Meldewege (unsichtbare Eingabe) + Zeitplan (jede Minute)
  status                         Tabelle: Prüfung, Zustand, seit, letzte Meldung; Meldewege ja/nein
  pruefen [--leise]              alle Prüfungen jetzt (das macht der Zeitplan mit --leise)
  test                           Testmeldung an alle Meldewege
  check liste | check add NAME TYP ZIEL | check entfernen NAME
                                 Typen: $WA_TYPEN
  kanal discord|ntfy             Meldeweg (neu) eintragen – unsichtbar      kanal entfernen discord|ntfy
  an | aus                       Zeitplan starten / anhalten
  entfernen [--ja]               Zeitplan, Dienst, Einstellungen entfernen (Kopie der Einstellungen bleibt, 0600)
Regeln: ausgefallen nach 2 Fehlschlägen hintereinander, Erinnerung alle 60 min, Meldung bei Rückkehr mit Dauer; ist das eigene Netz
gestört (mehr als die Hälfte fehlgeschlagen, 1.1.1.1 und 9.9.9.9 nicht erreichbar), wird nichts gemeldet.
EOF
}
cmd_waechter() {   # ghostnode waechter … (läuft auch ohne GhostNode-Installation – gedacht für den Zweitserver)
    umask 077
    local sub=${ARGS[0]:-status}
    case "$sub" in
        einrichten|setup|install) wa_einrichten "${ARGS[@]:1}" ;;
        status) wa_status ;;
        pruefen|prüfen|run) wa_pruefen "${ARGS[@]:1}" ;;
        test) wa_test ;;
        check|checks|pruefung) wa_check_cmd "${ARGS[@]:1}" ;;
        kanal|kanaele|meldeweg) wa_kanal "${ARGS[@]:1}" ;;
        an|on|start) wa_an ;;
        aus|off|stop) wa_aus ;;
        entfernen|remove) wa_entfernen "${ARGS[@]:1}" ;;
        hilfe|help|-h|--help) wa_help ;;
        *) wa_help; return 1 ;;
    esac
}
# <<< gn-waechter
