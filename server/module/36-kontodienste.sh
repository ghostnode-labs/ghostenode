# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-kontodienste: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-kontodienste (Kontolöschung in den Diensten, Art. 17 DSGVO – Tests: tools/tests/kontodienste_root_test.sh)
# Löscht jemand sein Konto, legt die Webseite (inc/modules/konto_dienste.php) je Dienst einen dauerhaften Auftrag an; hier werden sie abgeholt:
#   php tools/konto-dienste.php export → {id, dienst, sub = Konto-Nummer (OIDC-„sub“), adresse = nur für Webmail}, erst wenn das Konto dort weg ist
#   php tools/konto-dienste.php ack < {"done":[…],"wait":{…},"failed":{…},"manual":{…}} – Wiederholung mit Abstand macht die Webseite
# Läuft jede Minute über den Agent („auto“, wie gn-bann) und mit „ghostnode konto-dienste sync“. Bestandsaufnahme: docs/konto-loeschen-dienste.md.
# Regeln: Zuordnung NUR über die Nummer (sub/uid) – nie über Name oder Mail; Admin-, System- und Notfall-Konten nie; uneindeutig → „manual“ (Zentrale).
#   Dienst nicht eingerichtet = erledigt. Werte gehen nur geprüft und nur als Umgebung/stdin an die Dienste, nie in Programmtext.
# Rückgabe der Funktionen kdl_do_*: 0 erledigt/kein Konto · 1 Fehler (wiederholen) · 2 läuft noch (wieder nachsehen) · 3 von Hand; Text auf stdout.
# Zwischenstand ($KDL_STATE): Pixelfed und Mastodon lösen die Verknüpfung am ANFANG ihrer Löschung – ohne gemerkte interne Nummer sähe ein
# abgebrochener Lauf danach wie „kein Konto“ aus. GhostChat zieht Nachrichten im Hintergrund zurück (Vorgangs-Nummer).
# Gelesen, nichts übernommen (feste Versionen des Scripts): Pixelfed UserDelete/SettingsController/DeleteAccountPipeline, Mastodon tootctl accounts
# delete + DeleteAccountService, Synapse docs/admin_api/user_admin_api.md, Nextcloud occ user:delete, Pelican ServerDeletionService/User, Roundcube bin/deluser.sh.
KDL_STATE=$CONF_DIR/konto-dienste.json              # 0600 root: {"dienst:sub": {"id": interne Nummer/Vorgang, "t": Zeit}}, "da": eingerichtete Dienste
KDL_LOG=/var/log/ghostnode-konto-dienste.log
KDL_LOCK=/run/ghostnode-konto-dienste.lock
KDL_MAX=20                                          # Aufträge je Lauf
KDL_SEK=240                                         # nach so vielen Sekunden keinen neuen Auftrag mehr beginnen
KDL_ZEIT=${KDL_ZEIT:-600}                           # Zeitgrenze je Auftrag (Sekunden); danach „läuft noch“ und später wieder
KDL_BREMSE_F=$CONF_DIR/konto-dienste-bremse.json    # 0600 root: {"k": {Konto-Nummer: Zeit der ersten Ausführung}, "uhr": [Start-Kennung, Uhrzeit, Laufzeit]} – für die Webseite weder les- noch schreibbar
KDL_AN_F=$CONF_DIR/konto-dienste.an                 # 0600 root: Freigabe, nur per Konsole. Ohne sie löscht dieser Block nie, egal was die Webseite antwortet. Nie im Backup (ghostnode-backup.sh)
KDL_PULS_F=$CONF_DIR/konto-dienste-puls.json        # 0600 root: zuletzt in die Datenbank geschriebenes Lebenszeichen (erkennt eine zurückgespielte Datenbank); nie im Backup
KDL_INFO=/var/lib/ghostnode/konto-dienste.json      # 0640 root:<Web-Benutzer>: Stand der Freigabe für die Zentrale (nur Anzeige)
KDL_PROBE_S=86400                                   # Probelauf („an --nur=…“): so lange gilt er
KDL_BK_LOCK=/run/ghostnode-backup.lock              # Sperre von ghostnode-backup
KDL_BREMSE_N=10                                     # höchstens so viele verschiedene Konten in 24 Stunden
KDL_ALLE="mailcow nextcloud matrix mastodon pixelfed strip docs pelican postfach vpn"
kdl_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$KDL_LOG" 2>/dev/null || true; }
kdl_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/konto-dienste.php" "$@"); }
kdl_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/konto-dienste.php" ]; }
# Python-Helfer: jobs N → Zeilen „id<TAB>dienst<TAB>sub<TAB>adresse|-“ (Exit 1 = ungültig) · ack DATEI → JSON · get/set/del SCHLÜSSEL [WERT] (Zustand)
KDL_PY='import sys, json, re, time, os
D = {"mailcow", "nextcloud", "matrix", "mastodon", "pixelfed", "strip", "docs", "pelican", "postfach", "vpn"}
ADR = re.compile(r"[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?@(?=.{4,200}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}")
BAD = re.compile(r"[^0-9A-Za-zÄÖÜäöüß .,:()#/„“–_-]"); KEY = re.compile(r"[a-z]{2,12}:[1-9][0-9]{0,11}")
c = sys.argv[1]
def state(f):
    try: d = json.load(open(f, encoding="utf-8")); return d if isinstance(d, dict) else {}
    except Exception: return {}
PAUSE = 3 * 3600   # so lange darf der letzte Lauf höchstens her sein
TOL = 300   # so viele Sekunden darf die Uhr abweichen
def zaehler(f):
    if not os.path.lexists(f): return {}, None
    if os.path.islink(f): raise ValueError("Bremse ist eine Verknüpfung")
    d = json.load(open(f, encoding="utf-8")); z = d.get("k") if isinstance(d, dict) else None; u = d.get("uhr") if isinstance(d, dict) else None
    if not isinstance(z, dict) or not all(re.fullmatch(r"[1-9][0-9]{0,11}", k) and type(v) is int for k, v in z.items()): raise ValueError("Bremse unlesbar")
    if u is not None and not (isinstance(u, list) and len(u) == 3 and isinstance(u[0], str) and type(u[1]) is int and type(u[2]) is int): raise ValueError("Bremse unlesbar")
    return z, u
def put(f, d):
    fd = os.open(f + ".tmp", os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w", encoding="utf-8") as h: json.dump(d, h, sort_keys=True)
    os.chmod(f + ".tmp", 0o600); os.replace(f + ".tmp", f)
try:
    if c == "jobs":
        d = json.load(sys.stdin)
        if not isinstance(d, dict) or d.get("v") != 1 or not isinstance(d.get("jobs"), list): raise ValueError("Liste")
        if d.get("an") is not True: sys.exit(0)   # Schalter der Zentrale: nur ein echtes true zählt
        for j in d["jobs"][:int(sys.argv[2])]:
            if not isinstance(j, dict) or type(j.get("id")) is not int or j["id"] <= 0 or j.get("dienst") not in D: raise ValueError("Eintrag")
            if not isinstance(j.get("sub"), str) or not re.fullmatch(r"[1-9][0-9]{0,11}", j["sub"]): raise ValueError("Eintrag")
            a = j.get("adresse", "")
            if not isinstance(a, str) or (a != "" and not ADR.fullmatch(a)): raise ValueError("Eintrag")
            print("%d\t%s\t%s\t%s" % (j["id"], j["dienst"], j["sub"], a or "-"))
    elif c == "ack":
        out = {"done": [], "wait": {}, "failed": {}, "manual": {}}
        for l in open(sys.argv[2], encoding="utf-8", errors="replace"):
            p = l.rstrip("\n").split("\t", 2)
            if len(p) != 3 or not p[0].isdigit(): continue
            t = BAD.sub("", p[2])[:200].strip()
            if p[1] == "0": out["done"].append(int(p[0]))
            else: out[{"2": "wait", "3": "manual"}.get(p[1], "failed")][p[0]] = t
        print(json.dumps(out, separators=(",", ":")))
    elif c == "bremse":   # bremse DATEI SUB HÖCHSTENS JETZT → Exit 0 = darf (und ist gezählt), 3 = Grenze erreicht, 4 = Einträge aus der Zukunft, 1 = nicht lesbar (dann nichts tun)
        f, sub, mx, now = sys.argv[2], sys.argv[3], int(sys.argv[4]), int(sys.argv[5])
        if not re.fullmatch(r"[1-9][0-9]{0,11}", sub): raise ValueError("Nummer")
        z, u = zaehler(f)
        if any(v > now + TOL for v in z.values()): sys.exit(4)
        z = {k: v for k, v in z.items() if v > now - 86400}
        if sub not in z:
            if len(z) >= mx: sys.exit(3)
            z[sub] = now; put(f, {"k": z, "uhr": u})
    elif c in ("uhr", "uhrneu"):   # uhr DATEI JETZT START LAUFZEIT → Exit 0 = Uhr glaubhaft (gemerkt), 4 = gesprungen, 5 = letzter Lauf länger als 3 Stunden her, 1 = nicht lesbar · uhrneu: aktuelle Uhr gilt
        f, now, boot, up = sys.argv[2], int(sys.argv[3]), sys.argv[4], int(sys.argv[5]); z, u = zaehler(f)
        if c == "uhrneu": z = {k: min(v, now) for k, v in z.items()}
        else:
            if any(v > now + TOL for v in z.values()): sys.exit(4)
            if u and u[1] > now + TOL: sys.exit(4)
            if u and u[0] == boot and abs((now - u[1]) - (up - u[2])) > TOL: sys.exit(4)   # gleicher Serverstart: Uhr und Laufzeit müssen gleich weit gelaufen sein
            if u and now - u[1] > PAUSE: sys.exit(5)   # letzter Lauf zu lange her: Ausfall oder zurückgespieltes Abbild des ganzen Servers
        put(f, {"k": z, "uhr": [boot, now, up]})
    elif c == "puls":   # puls DATEI pruefen WERT → Exit 0 = dieselbe Datenbank, 3 = andere · puls DATEI merken NEU [ALT]
        f = sys.argv[2]
        if sys.argv[3] == "merken": put(f, [x for x in sys.argv[4:] if re.fullmatch(r"[0-9a-f]{32}", x)])
        else:
            d = json.load(open(f, encoding="utf-8")) if os.path.isfile(f) and not os.path.islink(f) else []
            if not isinstance(d, list) or sys.argv[4] not in d: sys.exit(3)
    elif c == "zahl":   # zahl DATEI JETZT → gezählte Konten der letzten 24 Stunden
        print(sum(1 for v in zaehler(sys.argv[2])[0].values() if v > int(sys.argv[3]) - 86400))
    elif c in ("get", "set", "del"):
        f, k = sys.argv[2], sys.argv[3]
        if k != "da" and not KEY.fullmatch(k): raise ValueError("Schlüssel")
        s = state(f)
        if c == "get":
            v = s.get(k); print(v.get("id", "") if isinstance(v, dict) else (v if isinstance(v, str) else ""))
        elif c == "set": s[k] = sys.argv[4] if k == "da" else {"id": sys.argv[4], "t": int(time.time())}; put(f, s)
        elif k in s: del s[k]; put(f, s)
    else: sys.exit(2)
except Exception as e:
    print("konto-dienste: " + str(e)[:200], file=sys.stderr); sys.exit(1)'
kdl_bremse() { kdl_py bremse "$KDL_BREMSE_F" "$1" "$KDL_BREMSE_N" "$(date +%s)" 2>>"$KDL_LOG"; }
kdl_uhr_jetzt() { local b u; b=$(tr -dc 'a-f0-9-' < /proc/sys/kernel/random/boot_id 2>/dev/null) || b=''; read -r u _ < /proc/uptime 2>/dev/null || u=0; printf '%s %s %s\n' "$(date +%s)" "${b:--}" "${u%%.*}"; }   # Uhrzeit, Kennung des Serverstarts, Sekunden seit dem Start
kdl_uhr() { local n b u; read -r n b u <<<"$(kdl_uhr_jetzt)"; kdl_py "$1" "$KDL_BREMSE_F" "$n" "$b" "$u" 2>>"$KDL_LOG"; }
# ---------------------------------------------------------------- Freigabe auf dem Server (nur Konsole) und Erkennen einer zurückgespielten Datenbank
kdl_maschine() { local m; m=$(tr -dc 'a-f0-9' < /etc/machine-id 2>/dev/null) || m=''; printf '%s' "${m:-unbekannt}" | sha256sum | cut -c1-16; }
kdl_an_text() {   # kdl_an_text SERVER SEIT [NUR BIS] – genauer Inhalt der Freigabe-Datei; Umfang und Schlusszeile sind Pflicht, damit jede Kürzung auffällt
    printf 'server=%s\nseit=%s\n' "$1" "$2"
    if [ -n "${3:-}${4:-}" ]; then printf 'umfang=probelauf\nnur=%s\nbis=%s\n' "${3:-}" "${4:-}"; else printf 'umfang=alle\n'; fi
    printf 'ende=konto-dienste\n'
}
kdl_frei() {   # 0 = Freigabe gilt ($KDL_NUR = Konten des Probelaufs, leer = alle) · 1 = keine · 2 = Datei da, aber ungültig (Verknüpfung, Besitzer, Rechte, anderer Server, Inhalt nicht genau wie von „an“ geschrieben) → zählt wie keine · 3 = Probelauf abgelaufen
    local c z n='' b='' j; KDL_NUR=''; KDL_BIS=0
    [ -e "$KDL_AN_F" ] || [ -L "$KDL_AN_F" ] || return 1
    [ -f "$KDL_AN_F" ] && [ ! -L "$KDL_AN_F" ] && [ -O "$KDL_AN_F" ] && [ "$(stat -c %a -- "$KDL_AN_F" 2>/dev/null)" = 600 ] || return 2
    c=$(cat -- "$KDL_AN_F" 2>/dev/null; echo x) || return 2; c=${c%x}   # „x“: auch ein fehlender letzter Zeilenumbruch zählt
    z=$(sed -n 's/^seit=//p' <<<"$c"); [[ "$z" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9:]{8}$ ]] || return 2
    if grep -qx 'umfang=probelauf' <<<"$c"; then
        n=$(sed -n 's/^nur=//p' <<<"$c"); b=$(sed -n 's/^bis=//p' <<<"$c"); j=$(date +%s)
        kdl_nur_ok "$n" && [[ "$b" =~ ^[0-9]{9,11}$ ]] && [ "$b" -le $((j + KDL_PROBE_S + 300)) ] || return 2
    fi
    [ "$c" = "$(kdl_an_text "$(kdl_maschine)" "$z" "$n" "$b")"$'\n' ] || return 2   # Zeile für Zeile genau so, sonst nichts – nie im Zweifel „alle“
    [ -z "$n" ] || [ "$b" -gt "$j" ] || return 3
    KDL_NUR=$n; KDL_BIS=${b:-0}
}
kdl_nur_ok() { [[ "$1" =~ ^[1-9][0-9]{0,11}(,[1-9][0-9]{0,11}){0,4}$ ]]; }
kdl_info() {   # kdl_info true|false [GRUND] – Stand für die Zentrale, nur bei Änderung geschrieben
    local s; s="\"an\":$1,\"grund\":\"${2:-}\",\"nur\":[$([ "$1" = true ] && printf '%s' "${KDL_NUR:-}")],\"bis\":$([ "$1" = true ] && echo "${KDL_BIS:-0}" || echo 0),"
    if grep -qsF "$s" "$KDL_INFO"; then return 0; fi
    { printf '{"v":1,%s"ts":%s}\n' "$s" "$(date +%s)" > "$KDL_INFO.tmp" && chmod 640 "$KDL_INFO.tmp"; } 2>/dev/null || return 0
    chown "root:${APP_USER:-root}" "$KDL_INFO.tmp" 2>/dev/null || true; mv -f "$KDL_INFO.tmp" "$KDL_INFO" 2>/dev/null || true
}
kdl_weg() {   # kdl_weg rueckspielung|konsole|pause|probelauf – Freigabe wegnehmen und melden; das Lebenszeichen bleibt, damit „an“ eine andere Datenbank noch erkennt
    rm -f -- "$KDL_AN_F"; kdl_info false "$1"
    case "$1" in rueckspielung|pause) kdl_py puls "$KDL_PULS_F" merken 2>>"$KDL_LOG" || true ;; esac   # leeres Lebenszeichen passt zu keiner Datenbank: das nächste „an“ warnt, egal was dazwischen kommt
    kdl_log "Freigabe weggenommen ($1)"
    if kdl_web_ok; then kdl_web_tool freigabe aus "$1" >/dev/null 2>&1 </dev/null 5<&- 7>&- || true; fi
}
kdl_rueckspielung() {   # aufgerufen vor/nach jeder Rückspielung einer Datenbank (migrate, olddb, backup nachloeschen) und bei erkannter fremder Datenbank
    want web || return 0
    if [ ! -e "$KDL_AN_F" ] && [ ! -L "$KDL_AN_F" ]; then   # keine Freigabe da: trotzdem vermerken
        kdl_info false rueckspielung; kdl_py puls "$KDL_PULS_F" merken 2>>"$KDL_LOG" || true; kdl_log "Datenbank zurückgespielt – vermerkt (keine Freigabe erteilt)"; return 0
    fi
    kdl_weg rueckspielung
    warn "Kontolöschung in den Diensten: Die Datenbank wurde zurückgespielt – die Freigabe auf diesem Server ist weggenommen, es wird nichts gelöscht. Erst die offenen Aufträge prüfen (Webseite → Admin → Benutzer), dann: ghostnode konto-dienste an"
}
kdl_puls() {   # 0 = dieselbe Datenbank wie beim letzten Lauf, neues Lebenszeichen gesetzt ($KDL_PULS) · 1 = Webseite nicht erreichbar · 3 = andere Datenbank
    local w n; KDL_PULS=''
    w=$(kdl_web_tool puls 2>/dev/null </dev/null 7>&-) || return 1
    kdl_py puls "$KDL_PULS_F" pruefen "$w" 2>>"$KDL_LOG" || return 3
    n=$(python3 -I -c 'import secrets; print(secrets.token_hex(16))') || return 1
    kdl_py puls "$KDL_PULS_F" merken "$n" "$w" || return 1   # beide gelten, bis das neue sicher in der Datenbank steht
    [ "$(kdl_web_tool puls "$n" 2>/dev/null </dev/null 7>&-)" = "$n" ] || return 1
    kdl_py puls "$KDL_PULS_F" merken "$n" || return 1
    KDL_PULS=$n
}
kdl_backup_laeuft() { [ -e "$KDL_BK_LOCK" ] || return 1; ! ( exec 206<"$KDL_BK_LOCK" && flock -n 206 ) 2>/dev/null; }   # nur nachsehen: die Sperre endet mit der Unter-Shell
kdl_konsole() { [ -t 0 ]; }
kdl_db_fremd() {   # 0 = in der Datenbank steht ein anderes Lebenszeichen, als dieser Server zuletzt geschrieben hat
    local w; w=$(kdl_web_tool puls 2>/dev/null </dev/null) || return 1   # nicht erreichbar: bricht später ab
    [ -n "$w" ] || [ -e "$KDL_PULS_F" ] || return 1   # allererste Freigabe
    ! kdl_py puls "$KDL_PULS_F" pruefen "$w" 2>/dev/null
}
kdl_an() {   # ghostnode konto-dienste an [--nur=NUMMER[,NUMMER…]] – Freigabe erteilen; --nur = Probelauf für höchstens 5 Konten, 24 Stunden
    local a n nur='' l u st tx ab ende gut=0 wort='ALLE FREIGEBEN'
    case "${1:-}" in
        '') ;;
        --nur=*) nur=${1#--nur=}; kdl_nur_ok "$nur" || die "Probelauf: 1 bis 5 Konto-Nummern, mit Komma getrennt – z. B. ghostnode konto-dienste an --nur=123,456" ;;
        *) die "Aufruf: ghostnode konto-dienste an [--nur=NUMMER[,NUMMER…]]" ;;
    esac
    [ -z "${2:-}" ] || die "Aufruf: ghostnode konto-dienste an [--nur=NUMMER[,NUMMER…]] – Nummern ohne Leerzeichen"
    kdl_konsole || die "Die Freigabe geht nur im Terminal auf dem Server (Bestätigung)."
    kdl_web_ok || die "Auf diesem Server läuft keine Webseite – nichts freigegeben."
    echo "Danach löscht dieser Server Konten, die auf der Webseite gelöscht wurden, auch in GhostCloud, GhostMail, GhostChat und den übrigen Diensten – endgültig."
    echo "Voraussetzung: auf der Webseite ist „Dienste mitlöschen“ an und die Bedenkzeit vorbei; höchstens $KDL_BREMSE_N Konten in 24 Stunden."
    echo "Uhrzeit dieses Servers: $(date '+%d.%m.%Y %H:%M') – stimmt sie?"
    kdl_cmd status
    if grep -qsE '"grund":"(rueckspielung|pause)"' "$KDL_INFO" || kdl_db_fremd; then
        warn "Achtung: Die Datenbank der Webseite ist eine andere als beim letzten Lauf (zum Beispiel zurückgespielt), oder der Server war lange aus. Rücknahmen und „Anhalten“ aus der Zwischenzeit können fehlen. Erst die offenen Aufträge prüfen: Webseite → Admin → Benutzer."
    fi
    if [ -n "$nur" ]; then
        wort=FREIGEBEN; ende=$(( $(date +%s) + KDL_PROBE_S ))
        l=$(kdl_web_tool nur "$nur" 2>/dev/null </dev/null) || die "Webseite nicht erreichbar – nichts freigegeben."
        echo "Probelauf, 24 Stunden, nur für diese Konten (alle anderen Aufträge bleiben liegen):"
        while IFS=$'\t' read -r u st tx ab; do
            [[ "$u" =~ ^[1-9][0-9]{0,11}$ ]] || continue
            if [ "$st" = ok ]; then gut=1; echo "  Konto $u: $(tr -d '\000-\037' <<<"$tx")$([[ "$ab" =~ ^[0-9]{1,11}$ ]] && [ "$ab" -gt "$(date +%s)" ] && date -d "@$ab" '+, Bedenkzeit bis %d.%m.%Y %H:%M')"; else warn "Konto $u: $(tr -d '\000-\037' <<<"$tx")"; fi
            if [ "$st" = ok ] && [[ "$ab" =~ ^[0-9]{1,11}$ ]] && [ "$ab" -gt "$ende" ]; then
                warn "Konto $u: Die Bedenkzeit endet erst nach dem Probelauf (Ende $(date -d "@$ende" '+%d.%m.%Y %H:%M')) – so lange wird nichts gelöscht. Sinnvoll ist der Probelauf ab $(date -d "@$ab" '+%d.%m.%Y %H:%M')."
            fi
        done <<<"$l"
        [ "$gut" = 1 ] || die "Für keines dieser Konten gibt es etwas zu tun – nichts freigegeben."
    else
        n=$(kdl_web_tool status 2>/dev/null </dev/null | python3 -I -c 'import json,sys; j=json.load(sys.stdin); d=[j["faellig"], j["entscheiden"]]; print(*d) if all(type(x) is int and x >= 0 for x in d) else 1/0' 2>/dev/null) || die "Zahl der fälligen Aufträge nicht lesbar – nichts freigegeben."
        gut=${n#* }; n=${n%% *}
        warn "Das gilt für ALLE Konten, $n $([ "$n" = 1 ] && echo Auftrag || echo Aufträge) fällig. Für einzelne Konten: ghostnode konto-dienste an --nur=NUMMER"
        [ "$gut" = 0 ] || warn "$gut $([ "$gut" = 1 ] && echo 'Konto wartet auf deine Entscheidung und wird' || echo 'Konten warten auf deine Entscheidung und werden') nicht gelöscht (gelöscht, als der Schalter aus war): Webseite → Admin → Benutzer."
        if kdl_frei && [ -n "$KDL_NUR" ]; then warn "Gerade läuft ein Probelauf nur für Konto ${KDL_NUR//,/, } (bis $(date -d "@$KDL_BIS" '+%d.%m.%Y %H:%M')). Er wird durch die Freigabe für ALLE ersetzt."; fi
    fi
    read -r -p "Tippe $wort: " a; [ "$a" = "$wort" ] || die "Abgebrochen – nichts geändert."
    exec 7>"$KDL_LOCK"; flock -w 20 7 || die "Gerade läuft eine Löschung – gleich noch einmal."
    kdl_uhr uhrneu || die "Zähler $KDL_BREMSE_F ist nicht lesbar – nichts freigegeben."
    n=$(python3 -I -c 'import secrets; print(secrets.token_hex(16))') || die "Kein Zufallswert – nichts freigegeben."
    [ "$(kdl_web_tool puls "$n" 2>/dev/null </dev/null 7>&-)" = "$n" ] || die "Webseite nicht erreichbar – nichts freigegeben."
    kdl_py puls "$KDL_PULS_F" merken "$n" || die "$KDL_PULS_F nicht schreibbar – nichts freigegeben."
    rm -f -- "$KDL_AN_F" "$KDL_AN_F.tmp"; ( umask 077; kdl_an_text "$(kdl_maschine)" "$(date '+%F %T')" ${nur:+"$nur" "$(( $(date +%s) + KDL_PROBE_S ))"} > "$KDL_AN_F.tmp" ) && chmod 600 "$KDL_AN_F.tmp" && mv -f "$KDL_AN_F.tmp" "$KDL_AN_F" || die "$KDL_AN_F nicht schreibbar – nichts freigegeben."
    kdl_frei || die "Freigabe ließ sich nicht prüfen – es wird nichts gelöscht."
    kdl_info true; kdl_log "Freigabe erteilt${nur:+ (Probelauf für Konto $nur)}"; kdl_web_tool freigabe an ${nur:+probelauf} >/dev/null 2>&1 </dev/null 7>&- || true
    exec 7>&-
    if [ -n "$nur" ]; then ok "Probelauf für Konto ${nur//,/, } bis $(date -d "@$KDL_BIS" '+%d.%m.%Y %H:%M'). Vorher beenden: ghostnode konto-dienste aus"; return 0; fi
    ok "Freigegeben für ALLE Konten. Zurücknehmen: ghostnode konto-dienste aus"
}
kdl_py() { python3 -I -c "$KDL_PY" "$@"; }
kdl_get() { kdl_py get "$KDL_STATE" "$1" 2>/dev/null || true; }
kdl_set() { kdl_py set "$KDL_STATE" "$1" "$2"; }
kdl_del() { kdl_py del "$KDL_STATE" "$1" 2>/dev/null || true; }
kdl_res() { sed -n 's/^GNKDL=\([a-z]*:[0-9A-Za-z_-]*\)[[:space:]]*$/\1/p' | tail -n 1; }   # Antwort „WORT:WERT“ aus der Ausgabe eines Dienstes

# ---------------------------------------------------------------- GhostCloud (Nextcloud): Benutzer-Kennung = sub (user_oidc, --unique-uid=0 --mapping-uid=sub)
kdl_nc_info() {   # kdl_nc_info SUB → „da“ | „admin“ | „fremd“ | „keins“ | „fehler“
    local out rc=0
    out=$(nc_occ user:info --output=json -- "$1" </dev/null 2>&1) || rc=$?
    if [ "$rc" != 0 ] && grep -qi 'user not found' <<<"$out"; then echo keins; return 0; fi
    [ "$rc" = 0 ] || { echo fehler; return 0; }
    printf '%s\n' "$out" | sed -n '/^{/,$p' | GN_SUB=$1 GN_ADM=$NC_ADMIN_NAME python3 -I -c 'import json,os,sys
try: d=json.load(sys.stdin); u=d["user_id"]; g=d["groups"]; b=d["backend"]
except Exception: print("fehler"); sys.exit(0)
s=os.environ["GN_SUB"]
if not isinstance(u,str) or not isinstance(g,list): print("fehler")
elif u!=s or u==os.environ["GN_ADM"] or b!="user_oidc": print("fremd")
elif any(isinstance(x,str) and x.lower()=="admin" for x in g): print("admin")
else: print("da")'
}
kdl_do_nextcloud() {
    nc_installed || return 0
    nc_load
    nc_dc ps --status running --services </dev/null 2>/dev/null | grep -x app >/dev/null || { echo "GhostCloud läuft gerade nicht"; return 1; }
    local w; w=$(kdl_nc_ordner) || { echo "$w"; return 1; }   # Speicher nicht da: gar nicht erst löschen, sonst blieben die Dateien ohne Konto liegen
    case "$(kdl_nc_info "$1")" in
        keins) kdl_nc_rest "$1"; return $? ;;
        admin) echo "Konto ist in der GhostCloud Admin – nicht gelöscht"; return 3 ;;
        fremd) echo "Konto mit dieser Kennung gehört in der GhostCloud nicht zur GhostID-Anmeldung – nicht gelöscht"; return 3 ;;
        da) ;;
        *) echo "GhostCloud antwortet nicht richtig"; return 1 ;;
    esac
    # löscht Konto, Dateien, Papierkorb, Versionen, Kalender, Kontakte und Freigaben der Person
    nc_run_log nc_occ user:delete -- "$1" </dev/null || { echo "GhostCloud: Löschen fehlgeschlagen"; return 1; }
    [ "$(kdl_nc_info "$1")" = keins ] || { echo "GhostCloud: Konto nach dem Löschen noch da"; return 1; }
    kdl_nc_rest "$1"
}
kdl_nc_rest() {   # Nextcloud entfernt das Konto zuerst und die Dateien danach: solange der Ordner noch da ist, ist die Löschung nicht fertig (auch nach einer Zeitgrenze)
    local o r
    o=$(kdl_nc_ordner) || { echo "$o"; return 1; }
    r=$(timeout 60 find "$o" -mindepth 1 -maxdepth 1 -name "$1" -print 2>/dev/null) || { echo "GhostCloud: Datenordner nicht lesbar"; return 1; }   # Lesefehler ist nie „weg“
    [ -z "$r" ] || { echo "GhostCloud: Dateien werden noch entfernt"; return 2; }
    if nc_hb_on && [ "${NC_HB_ALT:-0}" = 1 ]; then   # nach dem Umzug auf die Storage Box liegt lokal noch die alte Kopie
        r=$(find "$NC_DATA/data" -mindepth 1 -maxdepth 1 -name "$1" -print 2>/dev/null) || { echo "GhostCloud: alte lokale Kopie nicht lesbar"; return 1; }
        [ -z "$r" ] || { echo "GhostCloud: gelöscht, aber in der alten lokalen Kopie liegen noch Dateien (ghostnode nextcloud hauptspeicher alte-kopie-loeschen), danach erneut versuchen"; return 3; }
    fi
}
kdl_nc_ordner() {   # Ordner, der im Container /srv/ncdata ist – nur wenn er wirklich da ist (Storage Box eingehängt, Prüfdateien dieser Nextcloud); sonst Grund + Rückgabe 1
    local i f
    if nc_hb_on; then
        nc_hb_mounted || { echo "GhostCloud: Storage Box ist nicht eingehängt"; return 1; }
        timeout 20 test -f "$NC_HB_MNT/$NC_HB_MARK" && timeout 20 test -f "$NC_HB_MNT/ncdata/$NC_HB_MARK" && nc_dd_marker "$NC_HB_MNT/ncdata" || { echo "GhostCloud: auf der Storage Box fehlen die Prüfdateien"; return 1; }
        i=$(nc_occ config:system:get instanceid </dev/null 2>/dev/null | head -n 1) || i=''
        [[ "$i" =~ ^[a-z0-9]{6,40}$ ]] || { echo "GhostCloud: Kennung (instanceid) nicht lesbar"; return 1; }
        for f in "$NC_HB_MNT/$NC_HB_MARK" "$NC_HB_MNT/ncdata/$NC_HB_MARK"; do
            timeout 20 grep -qx "instanceid=$i" "$f" 2>/dev/null || { echo "GhostCloud: die Storage Box gehört zu einer anderen Nextcloud"; return 1; }
        done
        printf '%s' "$NC_HB_MNT/ncdata"; return 0
    fi
    [ -n "${NC_DATA:-}" ] && nc_dd_marker "$NC_DATA/data" || { echo "GhostCloud: Datenordner nicht gefunden"; return 1; }
    printf '%s' "$NC_DATA/data"
}
# ---------------------------------------------------------------- GhostMail: die Webseite löscht über ihre lokale Mailcow-API – hier nur Anstoß, damit Bremse und Zeitgrenze auch dafür gelten
kdl_do_mailcow() { local o r=0; o=$(kdl_web_tool mail "$3" 2>/dev/null) || r=$?; printf '%s\n' "$o" | tail -n 1; case "$r" in 0|3) return "$r" ;; *) return 1 ;; esac; }

# ---------------------------------------------------------------- GhostSocials (Mastodon): Identity(provider openid_connect, uid = sub) → User → Account
# Wie „tootctl accounts delete“: DeleteAccountService mit reserve_email: false (Benutzer samt E-Mail, Anmeldungen und Verknüpfung weg; der Name bleibt leer reserviert).
KDL_MSTDN_RB='sub = ENV["GN_SUB"].to_s; id = ENV["GN_ID"].to_s; step = ENV["GN_STEP"].to_s
out = ->(w, v = 0) { puts "GNKDL=#{w}:#{v}"; exit 0 }
out.call("fehler") unless sub.match?(/\A[1-9]\d{0,11}\z/)
ids = Identity.where(provider: "openid_connect", uid: sub).to_a
out.call("unklar") if ids.size > 1
u = ids.first&.user
a = u&.account
if a.nil?
  out.call("keins") unless id.match?(/\A[1-9]\d{0,19}\z/)
  a = Account.find_by(id: id)
  out.call("keins") if a.nil?
  out.call("unklar") unless a.local? && a.user.nil?
end
out.call("unklar") unless a.local?
out.call("admin", a.id) if a.id == Account::INSTANCE_ACTOR_ID || (a.username.present? && a.username.casecmp?(Setting.site_contact_username.to_s.delete_prefix("@")))
if u
  r = u.role
  out.call("admin", a.id) if r && !r.everyone? && r.can?(:administrator, :manage_settings, :manage_roles, :manage_users, :manage_federation, :manage_rules)
end
out.call("da", a.id) if step == "suche"
out.call("unklar") unless a.id.to_s == id
DeleteAccountService.new.call(a, reserve_email: false)
a = Account.find_by(id: id)
out.call("fertig", id) if a.nil? || (User.find_by(account_id: a.id).nil? && Identity.where(provider: "openid_connect", uid: sub).none?)
out.call("fehler", id)'
kdl_mstdn_run() { local o; o=$(mstdn_rails_in -e "GN_STEP=$1" -e "GN_SUB=$2" -e "GN_ID=${3:-}" web bin/rails runner "$KDL_MSTDN_RB" </dev/null 2>>"$MSTDN_LOG") || true; printf '%s\n' "$o" | kdl_res; }
kdl_do_mastodon() {
    mstdn_installed || return 0
    mstdn_load
    if declare -F mstdn_autoup_busy >/dev/null && mstdn_autoup_busy; then echo "GhostSocials wird gerade aktualisiert"; return 2; fi
    local id r; id=$(kdl_get "mastodon:$1"); [[ "$id" =~ ^[0-9]{1,20}$ ]] || id=''
    r=$(kdl_mstdn_run suche "$1" "$id")
    case "$r" in
        keins:*) kdl_del "mastodon:$1"; return 0 ;;
        admin:*) echo "Konto hat in GhostSocials Verwaltungsrechte – nicht gelöscht"; return 3 ;;
        unklar:*) echo "GhostSocials: Zuordnung nicht eindeutig – nicht gelöscht"; return 3 ;;
        da:*) id=${r#da:}; [[ "$id" =~ ^[1-9][0-9]{0,19}$ ]] || { echo "GhostSocials antwortet nicht richtig"; return 1; } ;;
        *) echo "GhostSocials antwortet nicht"; return 1 ;;
    esac
    kdl_set "mastodon:$1" "$id" || { echo "Zwischenstand nicht speicherbar"; return 1; }   # erst merken, dann löschen: der Dienst löst die Verknüpfung zuerst
    r=$(kdl_mstdn_run loeschen "$1" "$id")
    [ "$r" = "fertig:$id" ] || { echo "GhostSocials: Löschen nicht abgeschlossen"; return 1; }
    kdl_del "mastodon:$1"
    return 0
}

# ---------------------------------------------------------------- GhostPictures + zweite Instanz (Pixelfed): user_oidc_mappings.oidc_id = sub
# Ablauf wie Pixelfeds eigene Löschung (SettingsController::removeAccountPermanentSubmit): Status „delete“, Zugänge weg, DeleteAccountPipeline (Horizon).
# Danach leert der Abschluss, was Pixelfed nur weich löscht (Name/Text im Profil, Bildtexte); der Benutzername bleibt reserviert.
KDL_PXF_PHP='$DB = Illuminate\Support\Facades\DB::class; $U = App\Models\User::class; $M = App\Models\UserOidcMapping::class; $P = App\Models\Profile::class;
$step = (string)getenv("GN_STEP"); $sub = (string)getenv("GN_SUB"); $id = (int)getenv("GN_ID"); $keep = (string)getenv("GN_KEEP");
$out = function (string $w, int $v = 0): void { echo PHP_EOL, "GNKDL=", $w, ":", $v, PHP_EOL; exit(0); };
if (!preg_match("/^[1-9][0-9]{0,11}$/", $sub)) $out("fehler");
$ms = $M::where("oidc_id", $sub)->get(); if (count($ms) > 1) $out("unklar");
if (count($ms) === 1) {
    $u = $U::withTrashed()->find($ms[0]->user_id); if (!$u) { $ms[0]->delete(); $out("keins"); }
    if ($id > 0 && (int)$u->id !== $id) $out("unklar");
    if ($M::where("user_id", $u->id)->count() !== 1) $out("unklar");
} else {
    if ($id <= 0) $out("keins");
    $u = $U::withTrashed()->find($id); if (!$u) $out("keins");
    if ($M::where("user_id", $id)->exists() || !in_array($u->status, ["delete", "deleted"], true)) $out("unklar");
}
$uid = (int)$u->id;
if ($u->is_admin || ($keep !== "" && $u->username === $keep)) $out("admin", $uid);
if (!$u->profile_id) $out("ohneprofil", $uid);
$pid = (int)$u->profile_id; $p = $P::withTrashed()->find($pid);
if (!$p || (int)$p->user_id !== $uid || $p->domain !== null) $out("unklar");
if ($u->status === "deleted" && $p->trashed()) {
    if ($DB::table("statuses")->where("profile_id", $pid)->whereNull("deleted_at")->exists()) $out("laeuft", $uid);
    // Medien ohne Beitrag (Entwürfe, abgelöst) löscht die Pipeline nicht selbst: Pixelfeds eigener Medien-Job, Zeilen ohne Datei nur leeren und weich löschen
    $offen = [];
    foreach ([["profile_id", $pid], ["user_id", $uid]] as [$k, $v]) foreach (App\Models\Media::where($k, $v)->whereNull("deleted_at")->limit(500)->get() as $m) {
        if (isset($offen[$m->id]) || ((int)$m->user_id !== $uid && (int)$m->profile_id !== $pid)) continue;
        if ($m->media_path) { if ($m->status_id !== null) { $m->status_id = null; $m->save(); } App\Jobs\MediaPipeline\MediaDeletePipeline::dispatch($m); $offen[$m->id] = true; }
        else $m->delete();
    }
    if ($offen) $out("laeuft", $uid);
    $leer = function (string $t, string $k, int $v, array $sp) use ($DB): void {   // nur Spalten, die es in dieser Version gibt
        $da = Illuminate\Support\Facades\Schema::getColumnListing($t); $w = array_fill_keys(array_values(array_intersect($sp, $da)), null);
        if ($w && in_array($k, $da, true)) { $q = $DB::table($t)->where($k, $v); if ($t !== "profiles") $q = $q->whereNotNull("deleted_at"); $q->update($w); }
    };
    $leer("profiles", "id", $pid, ["name", "bio", "website"]);
    $leer("statuses", "profile_id", $pid, ["caption", "rendered", "cw_summary", "entities", "place_id"]);
    foreach ([["profile_id", $pid], ["user_id", $uid]] as [$k, $v]) $leer("media", $k, $v, ["caption", "metadata"]);
    $out("fertig", $uid);
}
if (in_array($u->status, ["delete", "deleted"], true) && $step !== "erneut") $out("laeuft", $uid);
if ($step === "suche") $out("da", $uid);
if ($uid !== $id) $out("unklar");
if ($u->status !== "deleted") {
    $u->email = (string)$uid; $u->password = ""; $u->status = "delete"; $u->remember_token = null; $u->delete_after = now()->addMonth(); $u->save();
    $p->status = "delete"; $p->delete_after = now()->addMonth(); $p->save();
}
$DB::table("sessions")->where("user_id", $uid)->delete();
$t = $DB::table("oauth_access_tokens")->where("user_id", $uid)->pluck("id")->all();
$DB::table("oauth_refresh_tokens")->whereIn("access_token_id", $t)->delete(); $DB::table("oauth_access_tokens")->where("user_id", $uid)->delete();
App\Services\AccountService::del($pid);
App\Jobs\DeletePipeline\DeleteAccountPipeline::dispatch($u)->onQueue("low");
$out("laeuft", $uid);'
kdl_pxf_run() { local o; o=$(pxf_php_boot "$KDL_PXF_PHP" GN_STEP="$1" GN_SUB="$2" GN_ID="${3:-0}" GN_KEEP="$PXF_ADMIN_NAME" 2>>"$PXF_LOG") || true; printf '%s\n' "$o" | kdl_res; }
kdl_pxf() {   # kdl_pxf DIENST SUB (im Kontext der Instanz: dr_run setzt ihn für die zweite)
    pxf_installed || return 0
    pxf_load
    [ -f "$PXF_DIR/artisan" ] || { echo "Dienst ist nicht vollständig eingerichtet"; return 1; }
    local k=$1:$2 id r alt; alt=$(kdl_get "$k"); id=${alt%%-*}; [[ "$id" =~ ^[1-9][0-9]{0,19}$ ]] || { id=0; alt=''; }
    r=$(kdl_pxf_run suche "$2" "$id")
    case "$r" in
        keins:*|fertig:*) kdl_del "$k"; return 0 ;;
        admin:*) echo "Konto ist in diesem Dienst Admin – nicht gelöscht"; return 3 ;;
        unklar:*) echo "Zuordnung nicht eindeutig – nicht gelöscht"; return 3 ;;
        ohneprofil:*) echo "Konto ohne Profil – der Dienst kann es nicht selbst löschen"; return 3 ;;
        laeuft:*)   # Pixelfed arbeitet im Hintergrund; bleibt es eine Stunde stehen, den Vorgang neu anstoßen
            id=${r#laeuft:}; local t=${alt#*-}; [[ "$t" =~ ^[0-9]{9,11}$ ]] || t=0
            if [ $(( $(date +%s) - t )) -gt 3600 ]; then
                kdl_set "$k" "$id-$(date +%s)" || true
                [ "$t" = 0 ] || kdl_pxf_run erneut "$2" "$id" >/dev/null
            fi
            echo "Löschung läuft im Hintergrund"; return 2 ;;
        da:*) id=${r#da:}; [[ "$id" =~ ^[1-9][0-9]{0,19}$ ]] || { echo "Dienst antwortet nicht richtig"; return 1; } ;;
        *) echo "Dienst antwortet nicht"; return 1 ;;
    esac
    kdl_set "$k" "$id-$(date +%s)" || { echo "Zwischenstand nicht speicherbar"; return 1; }
    r=$(kdl_pxf_run loeschen "$2" "$id")
    [ "$r" = "laeuft:$id" ] || { echo "Löschung ließ sich nicht starten"; return 1; }
    echo "Löschung läuft im Hintergrund"; return 2
}
kdl_do_pixelfed() { kdl_pxf pixelfed "$1"; }
kdl_do_strip() { declare -F dr_run >/dev/null || return 0; dr_run kdl_pxf strip "$1"; }

# ---------------------------------------------------------------- GhostChat (Synapse): user_external_ids(oidc-ghostnode, sub) → Matrix-Konto; nur Admin-API auf 127.0.0.1
# 1. eigene Nachrichten in allen Räumen zurückziehen (Hintergrund-Vorgang), 2. hochgeladene Medien löschen, 3. deaktivieren mit erase (Name, Bild,
# Geräte, Schlüssel, Kontodaten weg), 4. Zuordnung zur Konto-Nummer entfernen. Die Matrix-Adresse bleibt vergeben (nie an jemand anderen).
KDL_MX_PY='
import os, re, time
tok, idp, keep, sn, sub, red = inp["token"], inp["idp"], inp["keep"], inp["sn"], inp["sub"], inp["redact"]
def out(w, v=""): print("GNKDL=%s:%s" % (w, v)); sys.exit(0)
def need(st, ok=(200,)):
    if st not in ok: out("fehler", "%d" % st)
if not re.fullmatch(r"[1-9][0-9]{0,11}", sub): out("fehler", "0")
st, j = http(base, "GET", "/_synapse/admin/v1/auth_providers/" + q(idp) + "/users/" + q(sub), tok)
if st == 404 and j.get("errcode") == "M_NOT_FOUND": out("keins")
need(st); uid = j.get("user_id")
if not isinstance(uid, str) or not uid.startswith("@") or not uid.endswith(":" + sn): out("unklar")
U = "/_synapse/admin/v2/users/" + q(uid)
st, d = http(base, "GET", U, tok); need(st)
ext = [str(e.get("external_id")) for e in d.get("external_ids") or [] if isinstance(e, dict) and e.get("auth_provider") == idp]
if ext != [sub]: out("unklar")
if uid == keep or d.get("admin") or d.get("is_guest") or d.get("appservice_id") or d.get("user_type"): out("admin")
if not d.get("deactivated"):
    if red:
        st, r = http(base, "GET", "/_synapse/admin/v1/user/redact_status/" + q(red), tok)
        if st == 404: red = ""
        else:
            need(st)
            if r.get("status") in ("scheduled", "active"): out("wart", red)
            if r.get("status") != "complete": out("neu")
    if not red:
        st, r = http(base, "POST", "/_synapse/admin/v1/user/" + q(uid) + "/redact", tok, {"rooms": [], "reason": "Konto geloescht", "limit": 1000000})
        if st == 400: out("wart")
        need(st); red = str(r.get("redact_id", ""))
        if not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", red): out("fehler", "1")
        out("wart", red)
t0 = time.time()
while True:
    st, r = http(base, "DELETE", "/_synapse/admin/v1/users/" + q(uid) + "/media?limit=100", tok); need(st)
    if not r.get("deleted_media") or int(r.get("total", 0)) == 0: break
    if time.time() - t0 > 60: out("wart", red)
if not (d.get("deactivated") and d.get("erased")):
    st, r = http(base, "POST", "/_synapse/admin/v1/deactivate/" + q(uid), tok, {"erase": True}); need(st)
    st, d = http(base, "GET", U, tok); need(st)
    if not (d.get("deactivated") and d.get("erased")): out("fehler", "2")
st, r = http(base, "PUT", U, tok, {"external_ids": []}); need(st, (200, 201))
out("fertig")'
kdl_mx_run() {   # kdl_mx_run SUB VORGANG – Token nur über stdin
    local o py=${MX_PY%%cmd = sys.argv\[1\]*}   # http(), users(), q() aus dem Block gn-matrix; danach unser Ablauf
    o=$(KDL_T=$(mx_env_get MX_ADMIN_TOKEN) KDL_B=$(mx_base) KDL_K="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" KDL_N=$MX_SERVER_NAME KDL_S=$1 KDL_R=$2 python3 -I -c 'import json,os
e=os.environ; print(json.dumps({"base":e["KDL_B"],"token":e["KDL_T"],"idp":"oidc-'"$MX_IDP"'","keep":e["KDL_K"],"sn":e["KDL_N"],"sub":e["KDL_S"],"redact":e["KDL_R"]}))' \
        | python3 -I -c "$py"'inp = json.load(sys.stdin); base = inp["base"]'"$KDL_MX_PY" 2>>"$MX_LOG") || true
    printf '%s\n' "$o" | kdl_res
}
kdl_do_matrix() {
    mx_installed || return 0
    mx_load
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || { echo "GhostChat: kein System-Zugang"; return 1; }
    local red r; red=$(kdl_get "matrix:$1"); [[ "$red" =~ ^[A-Za-z0-9_-]{1,64}$ ]] || red=''
    r=$(kdl_mx_run "$1" "$red")
    case "$r" in
        keins:*|fertig:*) kdl_del "matrix:$1"; return 0 ;;
        wart:*) red=${r#wart:}; [ -z "$red" ] || kdl_set "matrix:$1" "$red" || true; echo "Nachrichten werden zurückgezogen"; return 2 ;;
        neu:*) kdl_del "matrix:$1"; echo "GhostChat: Zurückziehen der Nachrichten fehlgeschlagen"; return 1 ;;
        admin:*) echo "Konto ist in GhostChat Admin oder ein System-Konto – nicht gelöscht"; return 3 ;;
        unklar:*) echo "GhostChat: Zuordnung nicht eindeutig – nicht gelöscht"; return 3 ;;
        *) echo "GhostChat antwortet nicht richtig"; return 1 ;;
    esac
}

# ---------------------------------------------------------------- GhostServers (Pelican): users.oauth->ghostnode = sub
# Eigene Server ohne Mitnutzer: Pelicans ServerDeletionService (Panel + Knoten + Datenbanken + Backups, ohne „force“). Server mit Mitnutzern: nur sperren.
KDL_PEL_PHP='$sub = (string)getenv("GN_SUB");
$out = function (string $w, int $v = 0): void { echo PHP_EOL, "GNKDL=", $w, ":", $v, PHP_EOL; exit(0); };
if (!preg_match("/^[1-9][0-9]{0,11}$/", $sub)) $out("fehler");
$us = App\Models\User::query()->whereJsonContains("oauth->ghostnode", $sub)->get()->filter(fn($u) => (string)((is_array($u->oauth) ? $u->oauth : [])["ghostnode"] ?? "") === $sub)->values();
if (count($us) === 0) $out("keins"); if (count($us) > 1) $out("unklar");
$u = $us[0]; if ($u->isRootAdmin() || $u->roles()->exists()) $out("admin", (int)$u->id);
$fremd = 0; $err = 0;
foreach (App\Models\Server::query()->where("owner_id", $u->id)->get() as $s) {
    try {
        if ($s->subusers()->where("user_id", "!=", $u->id)->exists()) {
            $fremd++;
            if (!$s->isSuspended()) app(App\Services\Servers\SuspensionService::class)->handle($s, App\Enums\SuspendAction::Suspend);
        } elseif (!is_null($s->transfer)) { $err++; }
        else app(App\Services\Servers\ServerDeletionService::class)->handle($s);
    } catch (Throwable $e) { $err++; report($e); }
}
if ($err) $out("serverfehler", $err);
if ($fremd) $out("mitnutzer", $fremd);
if (App\Models\Server::query()->where("owner_id", $u->id)->exists()) $out("serverfehler", 1);
$id = $u->id; $u->delete();
$out(App\Models\User::find($id) ? "fehler" : "fertig");'
kdl_do_pelican() {
    pel_installed || return 0
    pel_load
    local r; r=$(pel_php_boot "$KDL_PEL_PHP" GN_SUB="$1" </dev/null 2>>"$KDL_LOG" | kdl_res) || true
    case "$r" in
        keins:*|fertig:*) return 0 ;;
        admin:*) echo "Konto hat im Gameserver-Panel eine Verwaltungsrolle – nicht gelöscht"; return 3 ;;
        unklar:*) echo "Gameserver-Panel: Zuordnung nicht eindeutig – nicht gelöscht"; return 3 ;;
        mitnutzer:*) echo "${r#*:} Gameserver mit Mitnutzern gesperrt – im Panel übertragen oder löschen, dann erneut versuchen"; return 3 ;;
        serverfehler:*) echo "Gameserver ließ sich nicht löschen (Knoten erreichbar)"; return 1 ;;
        *) echo "Gameserver-Panel antwortet nicht richtig"; return 1 ;;
    esac
}

# ---------------------------------------------------------------- GhostPad (CryptPad): Ende-zu-Ende – es gibt keinen Löschbefehl auf dem Server
# Der Server kennt je GhostID nur eine Anmelde-Datei (sso_user/<Anbieter>/<erste 2 Zeichen>/<sub>.json) und den Schlüssel des Anmelde-Blocks. Archivieren
# kann nur ein CryptPad-Admin im Browser (Admin-Bereich). Hier nur nachsehen: keine Datei → nie angemeldet bzw. schon archiviert = erledigt.
kdl_pad_datei() { printf '%s' "$DOCS_DATA/data/sso_user/GhostID/${1:0:2}/$1.json"; }
kdl_do_docs() {
    docs_installed || return 0
    docs_load
    [ -d "$DOCS_DATA/data" ] || { echo "GhostPad: Daten-Ordner nicht erreichbar"; return 1; }
    [ -e "$(kdl_pad_datei "$1")" ] || return 0
    echo "GhostPad: Konto im CryptPad-Adminbereich archivieren (ghostnode konto-dienste pad $1), dann erneut versuchen"; return 3
}
kdl_pad() {   # ghostnode konto-dienste pad NUMMER – Block-Schlüssel für den CryptPad-Adminbereich zeigen (nur lesen)
    [[ "${1:-}" =~ ^[1-9][0-9]{0,11}$ ]] || die "Aufruf: ghostnode konto-dienste pad KONTONUMMER"
    docs_installed || die "GhostPad ist hier nicht eingerichtet."
    docs_load
    [ -e "$(kdl_pad_datei "$1")" ] || { ok "GhostPad: kein Konto zu #$1"; return 0; }
    echo "GhostPad-Konto zu #$1 – im CryptPad-Adminbereich (https://$DOCS_HOST/admin/ → Benutzer) mit diesem Block-Schlüssel suchen und archivieren:"
    GN_D="$DOCS_DATA/data/sso_block" GN_S=$1 python3 -I -c 'import json,os
n=0
for r,_,fs in os.walk(os.environ["GN_D"]):
    for f in fs:
        if not f.endswith(".json"): continue
        try: d=json.load(open(os.path.join(r,f),encoding="utf-8"))
        except Exception: continue
        if isinstance(d,dict) and str(d.get("id"))==os.environ["GN_S"] and d.get("provider")=="GhostID": print("  "+f[:-5]); n+=1
if not n: print("  (kein Block – Anmeldung begonnen, aber nie ein CryptPad-Passwort gesetzt)")'
}

# ---------------------------------------------------------------- Mail-Programme (Maildir u<sub>) + Webmail (Roundcube: Konto heißt wie die Adresse, die die Webseite dafür ausgegeben hat)
KDL_RCW_PHP='$f = $argv[1]; $a = $argv[2]; $db = new PDO("sqlite:" . $f); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$st = $db->prepare("SELECT COUNT(*) FROM users WHERE username = ?"); $st->execute([$a]); echo "GNKDL=anzahl:", (int)$st->fetchColumn(), "\n";'
kdl_rcw_zahl() { rcw_run php -r "$KDL_RCW_PHP" -- "$RCW_STATE/db/roundcube.sqlite" "$1" </dev/null 2>/dev/null | kdl_res; }
kdl_do_postfach() {   # SUB ADRESSE|-
    local d=$MP_VMAIL_DIR/u$1 r
    if [ -d "$MP_VMAIL_DIR" ] && [ ! -L "$MP_VMAIL_DIR" ]; then
        if [ -L "$d" ]; then echo "Postfach-Ordner ist eine Verknüpfung – nicht gelöscht"; return 3; fi
        if [ -d "$d" ]; then rm -rf --one-file-system -- "$d" || { echo "Postfach-Ordner nicht gelöscht"; return 1; }; fi
    fi
    if [ "$2" != - ] && [ -s "$RCW_STATE/db/roundcube.sqlite" ] && [ -x "$RCW_DIR/bin/deluser.sh" ]; then
        r=$(kdl_rcw_zahl "$2")
        case "$r" in anzahl:0) return 0 ;; anzahl:1) ;; anzahl:*) echo "Webmail: mehrere Einträge zu dieser Adresse – nicht gelöscht"; return 3 ;; *) echo "Webmail-Daten nicht lesbar"; return 1 ;; esac
        rcw_run "$RCW_DIR/bin/deluser.sh" "$2" </dev/null >/dev/null 2>&1 || true
        [ "$(kdl_rcw_zahl "$2")" = anzahl:0 ] || { echo "Webmail-Daten nicht gelöscht"; return 1; }
    fi
    return 0
}

# ---------------------------------------------------------------- GhostVPN: Geräte mit KONTO_ID = sub (Block gn-vpn, gleiche Sperre wie der Abgleich dort)
kdl_do_vpn() {
    vpn_installed || return 0
    ( exec 9>"$VPN_LOCK"; flock -w 30 9 || { echo "GhostVPN: Abgleich läuft gerade"; exit 1; }
      for n in $(vpn_peer_names); do
          [ "$(vpn_peer_get "$n" KONTO_ID)" = "$1" ] || continue
          vpn_peer_remove "$n" Kontolöschung >/dev/null 2>&1 || true
          [ ! -e "$(vpn_peer_file "$n")" ] || { echo "GhostVPN: Gerät ließ sich nicht entfernen"; exit 1; }
      done )
}

# ---------------------------------------------------------------- Ablauf
kdl_eingerichtet() {   # Dienste, die es hier gerade gibt (für „nach dem Wieder-Einrichten noch einmal“)
    local d l=''
    for d in $KDL_ALLE; do case "$d" in
        nextcloud) nc_installed || continue ;; matrix) mx_installed || continue ;; mastodon) mstdn_installed || continue ;; pixelfed) pxf_installed || continue ;;
        strip) { declare -F dr_run >/dev/null && dr_run pxf_installed; } || continue ;; docs) docs_installed || continue ;; pelican) pel_installed || continue ;;
        postfach) [ -d "$MP_VMAIL_DIR" ] || [ -d "$RCW_STATE/db" ] || continue ;; vpn) vpn_installed || continue ;; esac; l+="$d "; done
    printf '%s' "${l% }"
}
kdl_neu_da() {   # „remove“ behält die Daten eines Dienstes: ist er wieder da, bekommen inzwischen gelöschte Konten dort noch einmal einen Auftrag
    local jetzt alt d
    jetzt=$(kdl_eingerichtet); alt=$(kdl_get da)
    [ "$jetzt" = "$alt" ] && [ -s "$KDL_STATE" ] && return 0
    if [ -s "$KDL_STATE" ]; then for d in $jetzt; do [[ " $alt " == *" $d "* ]] || kdl_web_tool nachlegen "$d" >/dev/null 2>&1 || return 0; done; fi   # Webseite nicht erreichbar: nächster Lauf
    kdl_set da "$jetzt" || true
}
kdl_pxf_aus() { declare -F pxf_is_down >/dev/null && pxf_installed && { pxf_load; pxf_is_down; }; }   # Wartungsmodus (Update läuft)
kdl_gesperrt() {   # kdl_gesperrt DIENST → 0 = wird gerade aktualisiert/umgebaut (dann diesen Lauf auslassen)
    local c t cmd
    case "$1" in
        mastodon) if declare -F mstdn_autoup_busy >/dev/null && mstdn_autoup_busy; then return 0; fi ;;
        pixelfed) if ( kdl_pxf_aus ) >/dev/null 2>&1; then return 0; fi ;;
        strip) if declare -F dr_run >/dev/null && ( dr_run kdl_pxf_aus ) >/dev/null 2>&1; then return 0; fi ;;
    esac
    [ -e "$GN_LOCK_FILE" ] || return 1
    if ( exec 206<"$GN_LOCK_FILE" && flock -sn 206 ) 2>/dev/null; then return 1; fi   # niemand hält die globale Sperre
    read -r _ c t < "$GN_LOCK_FILE" 2>/dev/null || true
    [ -n "$c" ] || return 0   # gesperrt, aber (noch) ohne Angabe: lieber warten
    case " $t " in *" auto "*) return 1 ;; esac
    cmd=$c
    case "$cmd" in update|upgrade|install|migrate|versionen|versions|speicher|zusatzspeicher|lockdown) return 0 ;; esac
    case "$1:$cmd" in mastodon:mastodon|mastodon:social|pixelfed:pixelfed|pixelfed:pixel|strip:darkroom|matrix:matrix|matrix:chat|matrix:ghostchat|nextcloud:nextcloud|nextcloud:nc|docs:docs|docs:dokumente|docs:cryptpad|\
        pelican:pelican|pelican:panel|pelican:wings|mailcow:mailcow|postfach:mail|postfach:mailserver|postfach:postfach|vpn:vpn|vpn:ghostvpn) return 0 ;; esac
    return 1
}
kdl_mit_grenze() {   # kdl_mit_grenze SEKUNDEN DATEI BEFEHL … → Code des Befehls, 124 = Zeitgrenze (eigene Prozessgruppe, danach beendet)
    local s=$1 f=$2 p r=0 i=0; shift 2
    set -m; ( set +m; "$@" ) > "$f" </dev/null 2>>"$KDL_LOG" 5<&- 7>&- & p=$!; set +m
    while kill -0 "$p" 2>/dev/null; do
        if [ "$i" -ge $((s * 5)) ]; then
            kill -TERM -- "-$p" 2>/dev/null || true; sleep 1; kill -KILL -- "-$p" 2>/dev/null || true
            wait "$p" 2>/dev/null || true; return 124
        fi
        sleep 0.2; i=$((i + 1))
    done
    wait "$p" 2>/dev/null || r=$?
    return "$r"
}
kdl_auftrag() {   # eigene Unter-Shell: „die“/exit eines Blocks beendet nie den Lauf; Meldungen der Blöcke (ok/warn) gehen ins Protokoll, nur echo nach stdout
    ok() { kdl_log "$*"; }; warn() { kdl_log "$*"; }; die() { kdl_log "$*"; exit 1; }
    "kdl_do_$1" "$2" "$3" "$4"
}
kdl_sync() {   # kdl_sync auto|full → 0 ok, 1 Fehler
    local rc=0
    kdl_web_ok || return 0
    exec 7>"$KDL_LOCK" 2>/dev/null || exec 7>"$CONF_DIR/.konto-dienste.lock"
    if flock -n 7; then kdl_lauf "${1:-full}" || rc=$?; elif [ "${1:-full}" != auto ]; then ok "Läuft schon."; fi
    exec 7>&-
    return "$rc"
}
kdl_halt() {   # kdl_halt GRUND – Bremse: eine Zeile je Lauf, Zentrale, Konsole
    local t; case "$1" in voll) t="schon $KDL_BREMSE_N Konten in 24 Stunden" ;; uhr) t="die Uhr des Servers ist gesprungen – Zeit prüfen (timedatectl), dann neu freigeben: ghostnode konto-dienste an" ;; *) t="$KDL_BREMSE_F nicht lesbar" ;; esac
    kdl_log "Bremse: $t – angehalten"
    kdl_web_tool bremse "$1" >/dev/null 2>&1 </dev/null 5<&- 7>&- || true
    warn "Konto-Dienste angehalten: $t – bitte prüfen."
}
kdl_lauf() {
    local mode=$1 d raw id dienst sub adr out rc=0 r n=0 t0 voll=0
    kdl_neu_da 7>&-
    r=0; kdl_frei || r=$?
    if [ "$r" != 0 ]; then
        if [ "$r" = 3 ]; then kdl_weg probelauf; elif [ "$r" = 2 ]; then kdl_log "$KDL_AN_F ist ungültig – nichts getan"; kdl_info false ungueltig; elif ! grep -qs '"an":false' "$KDL_INFO" || grep -qs '"ungueltig"' "$KDL_INFO"; then kdl_info false; fi
        [ "$mode" = auto ] || ok "Konto-Dienste: Freigabe auf diesem Server fehlt – nichts gelöscht. Erteilen: ghostnode konto-dienste an"
        return 0
    fi
    kdl_info true
    # Reihenfolge: 1. Lebenszeichen prüfen und erneuern, 2. Uhr fortschreiben, 3. erst dann aussteigen (Backup, Webseite weg) – sonst gälte nach einem Halt der
    # alte Wert weiter und eine Rückspielung aus dieser Zeit bliebe unbemerkt bzw. ein langes Backup sähe wie ein Ausfall aus.
    local p=0; kdl_puls || p=$?
    [ "$p" != 3 ] || { kdl_rueckspielung; return 1; }
    r=0; kdl_uhr uhr || r=$?
    case "$r" in 0) ;; 4) kdl_halt uhr; return 1 ;;
        5) kdl_weg pause; warn "Kontolöschung in den Diensten: Der letzte Lauf ist mehr als 3 Stunden her (Ausfall oder altes Abbild) – die Freigabe ist weggenommen, es wird nichts gelöscht. Erst die offenen Aufträge prüfen (Webseite → Admin → Benutzer), dann: ghostnode konto-dienste an"; return 1 ;;
        *) kdl_halt unlesbar; return 1 ;; esac
    if kdl_backup_laeuft; then kdl_log "Backup läuft – Lauf ausgelassen"; [ "$mode" = auto ] || ok "Konto-Dienste: Das Backup läuft gerade – ausgelassen."; return 0; fi
    case "$p" in 0) ;; *) kdl_log "Webseite nicht erreichbar"; [ "$mode" = auto ] || warn "Konto-Dienste: Webseite nicht erreichbar – übersprungen."; return 1 ;; esac
    d=$(mktemp -d) || return 1
    chmod 700 "$d"
    if ! raw=$(kdl_web_tool export ${KDL_NUR:+"$KDL_NUR"} 2>/dev/null 7>&-); then rm -rf "$d"; kdl_log "Webseite nicht erreichbar"; [ "$mode" = auto ] || warn "Konto-Dienste: Webseite nicht erreichbar – übersprungen."; return 1; fi
    if ! printf '%s' "$raw" | kdl_py jobs "$KDL_MAX" > "$d/jobs.tsv" 2>/dev/null; then rm -rf "$d"; kdl_log "Liste ungültig"; warn "Konto-Dienste: unerwartete Antwort der Webseite – nichts geändert."; return 1; fi
    t0=$(date +%s)
    while IFS=$'\t' read -r id dienst sub adr <&5; do
        [[ "$id" =~ ^[0-9]+$ && "$sub" =~ ^[1-9][0-9]{0,11}$ && " $KDL_ALLE " == *" $dienst "* ]] || continue
        [ $(( $(date +%s) - t0 )) -lt "$KDL_SEK" ] || break
        kdl_frei || { kdl_log "Freigabe fehlt – Lauf beendet"; break; }
        if [ -n "$KDL_NUR" ] && [[ ",$KDL_NUR," != *",$sub,"* ]]; then kdl_log "$dienst #$sub: gehört nicht zum Probelauf – nichts getan"; continue; fi   # auch wenn die Webseite mehr liefert
        if kdl_backup_laeuft; then kdl_log "Backup läuft – Lauf beendet"; break; fi
        if kdl_gesperrt "$dienst"; then kdl_log "$dienst wird gerade aktualisiert – ausgelassen"; continue; fi
        # Schalter, Bedenkzeit, „Anhalten“ und dieselbe Datenbank unmittelbar vorher noch einmal fragen: nur ein genaues „frei“ zählt
        [ "$(kdl_web_tool darf "$id" "$KDL_PULS" 2>/dev/null </dev/null 5<&- 7>&-)" = frei ] || { kdl_log "$dienst #$sub: nicht (mehr) freigegeben – nichts getan"; continue; }
        r=0; kdl_bremse "$sub" || r=$?
        if [ "$r" != 0 ]; then
            if [ "$r" = 3 ]; then [ "$voll" = 1 ] || kdl_halt voll; voll=1; continue; fi   # nur einmal je Lauf melden; Konten, die schon gezählt sind, dürfen fertig werden
            kdl_halt "$([ "$r" = 4 ] && echo uhr || echo unlesbar)"
            rc=1; break
        fi
        n=$((n + 1)); r=0
        kdl_mit_grenze "$KDL_ZEIT" "$d/aus" kdl_auftrag "$dienst" "$sub" "$adr" "$id" || r=$?
        out=$(tail -n 1 "$d/aus" 2>/dev/null | tr -d '\000-\037') || out=''
        case "$r" in 0|1|2|3) ;; 124) r=2; out="Zeitgrenze erreicht – wird fortgesetzt" ;; *) r=1 ;; esac
        printf '%s\t%s\t%s\n' "$id" "$r" "$out" >> "$d/res.tsv"
        # sofort melden: bricht der Lauf danach ab, ist nichts doppelt offen
        kdl_py ack "$d/res.tsv" > "$d/ack.json" 2>/dev/null && kdl_web_tool ack < "$d/ack.json" >/dev/null 2>&1 7>&- && : > "$d/res.tsv" || { kdl_log "Rückmeldung an die Webseite fehlgeschlagen"; rc=1; }
        [ "$r" = 1 ] && rc=1
        kdl_log "$dienst #$sub: $(case "$r" in 0) echo erledigt ;; 2) echo läuft ;; 3) echo 'von Hand' ;; *) echo Fehler ;; esac)${out:+ – $out}"
    done 5< "$d/jobs.tsv"
    rm -rf "$d"
    [ "$mode" = auto ] || ok "Konto-Dienste: $n Auftrag/Aufträge bearbeitet (Protokoll: $KDL_LOG)"
    return $rc
}
kdl_cmd() {   # ghostnode konto-dienste [status|an [--nur=…]|aus|sync|auto|pad NUMMER]
    case "${1:-status}" in
        status)
            local s='{}' r n
            if kdl_web_ok; then s=$(kdl_web_tool status 2>/dev/null) || s='{}'; fi
            echo "Kontolöschung in den Diensten: $(python3 -I -c 'import sys,json; d=json.loads(sys.argv[1] or "{}"); print("%s · %s offen · %s von Hand zu prüfen · %s Konten zu entscheiden" % ("eingeschaltet" if d.get("an") is True else "AUSGESCHALTET (nichts wird gelöscht)", d.get("offen","?"), d.get("pruefen","?"), d.get("entscheiden","?")))' "$s" 2>/dev/null || echo 'Webseite nicht erreichbar')"
            r=0; kdl_frei || r=$?
            echo "  Freigabe auf diesem Server: $(case "$r" in 0) if [ -n "$KDL_NUR" ]; then echo "Probelauf für Konto ${KDL_NUR//,/, } bis $(date -d "@$KDL_BIS" '+%d.%m.%Y %H:%M') – nur diese (beenden: ghostnode konto-dienste aus)"; else echo 'ERTEILT (wegnehmen: ghostnode konto-dienste aus)'; fi ;; 3) echo 'FEHLT – der Probelauf ist nach 24 Stunden beendet; es wird nichts gelöscht' ;; 2) echo "UNGÜLTIG – $KDL_AN_F: Besitzer, Rechte oder anderer Server; es wird nichts gelöscht" ;; *) echo 'FEHLT – es wird nichts gelöscht (erteilen: ghostnode konto-dienste an)' ;; esac)"
            if [ "$r" != 0 ] && grep -qs '"rueckspielung"' "$KDL_INFO"; then echo "  Eine Datenbank wurde zurückgespielt – seitdem gilt keine Freigabe mehr."; fi
            if [ "$r" != 0 ] && grep -qs '"grund":"pause"' "$KDL_INFO"; then echo "  Die Freigabe wurde automatisch weggenommen, weil der letzte Lauf mehr als 3 Stunden her war."; fi
            if n=$(kdl_py zahl "$KDL_BREMSE_F" "$(date +%s)" 2>/dev/null); then echo "  Bremse: $n von $KDL_BREMSE_N Konten in den letzten 24 Stunden"; else echo "  Bremse: Zähler nicht lesbar – es wird nichts gelöscht"; fi
            echo "  Anzeigen und erneut versuchen: Webseite → Admin → Benutzer · Protokoll: $KDL_LOG" ;;
        an|freigeben) kdl_an "${@:2}" ;;
        aus) kdl_weg konsole; ok "Freigabe weggenommen – es wird nichts mehr gelöscht. Was ein Dienst gerade löscht, führt er noch zu Ende." ;;
        sync|abgleich) kdl_sync full || exit 1 ;;
        auto) kdl_sync auto || true ;;
        pad) kdl_pad "${2:-}" ;;
        *) die "Aufruf: ghostnode konto-dienste [status|an [--nur=NUMMER,…]|aus|sync|pad KONTONUMMER]" ;;
    esac
}
# <<< gn-kontodienste
