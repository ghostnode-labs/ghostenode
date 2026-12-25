# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-ghostlive: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-ghostlive (🔴 GhostLive: eigener Livestream auf Owncast unter live.<domain> – Tests: tools/tests/ghostlive_root_test.sh)
# Eigene Umsetzung. Gelesen, nichts übernommen: owncast.online/docs und der Quelltext von Owncast 0.3.0 (main.go, services/rtmp,
# persistence/configrepository, webserver/router), nginx-Doku (ngx_stream_core/ssl/proxy/limit_conn, ngx_http_proxy_module),
# systemd.resource-control(5), unshare(1). Owncast selbst (MIT, github.com/owncast/owncast) läuft als unveränderte offizielle Binärdatei.
# Namen mit „ghostlive“/„glive_“: „gn-live“, „ghostnode-live“ und live.env gehören nexus-live (Modul 08).
#   Dienst   ghostnode-ghostlive.service, eigener Benutzer, Web 127.0.0.1:$GLIVE_PORT, RTMP 127.0.0.1:1935, Netz nach außen aus
#            (IPAddressDeny). Chat, Föderation, Verzeichnis, Plugins, S3, Aufzeichnung aus. HLS-Stücke im tmpfs.
#   Werks-   Owncast startet frisch mit Passwort/Schlüssel „abc123“ und RTMP auf 0.0.0.0. Deshalb läuft der Erststart NUR in einem
#   vorgaben eigenen Netz- und Prozess-Namensraum (unshare): dort gibt es nur ein eigenes Loopback, kein anderer Prozess des Servers
#            erreicht ihn. Reihenfolge: Passwort, Schlüssel, Einstellungen, RTMP-Bindung ZULETZT. Vor jedem Dienststart prüft
#            „vorstart“ die Datenbank (RTMP nur 127.0.0.1 = von uns eingerichtet) und löscht alle Stream-Schlüssel; sonst kein Start.
#   Senden   nur im Sendefenster („ghostnode ghostlive senden an [2|4|8|12|unbegrenzt]“ nur root im Terminal): Einmal-Schlüssel nur auf dem
#            Terminal, höchstens $GLIVE_MAX_H h oder ausdrücklich unbegrenzt. Ohne Fenster: kein bekannter Schlüssel, nginx liefert 404
#            (Merkdatei $GLIVE_RUN/offen: Endzeit oder „unbegrenzt“). Jedes Fenster ohne Sender schließt nach 60 min ($GLIVE_RUN/sender).
#            Über die Webseite gilt „unbegrenzt“ nur, wenn tools/ghostlive.php bei jedem Lauf „GLIVE-OK BESITZERIN:<ID> UNBEGRENZT“ meldet (echtes Konto
#            der Besitzerin); ein Wunsch allein ergibt höchstens $GLIVE_MAX_H h.
#            Über die Webseite (live.php): sie legt nur einen Wunsch in $GLIVE_RUN/web/soll ab; der Wächter prüft ihn über
#            tools/ghostlive.php (als Benutzer der Webseite) und öffnet/schließt selbst. Bei jedem Lauf wird erneut gefragt.
#            Ein Schlüsselwechsel trennt einen laufenden Sender NICHT und „disconnect“ greift erst, wenn Owncast „online“ meldet –
#            deshalb schließt jedes Fensterende durch Neustart des Dienstes (trennt sicher, löscht die Schlüssel).
#   nginx    live.<domain>: nur GET /hls/….m3u8|ts und /thumbnail.jpg, sonst 404, kein Zugriffsprotokoll, Grenzen je Adresse/gesamt.
#   RTMPS    EIGENE Unit ghostnode-ghostlive-rtmps mit eigenem nginx (eigene Konfiguration, eigene PID, nur stream) auf $GLIVE_RTMPS_PORT →
#            127.0.0.1:1935. Nichts davon steht im Haupt-nginx: belegter Port, fehlendes Zertifikat oder Modul treffen die Webseite nie.
#   Fest     ein fester Schlüssel nur für das echte Konto der Besitzerin ($GLIVE_FEST, 0600 root, außerhalb von /etc/ghostnode und damit
#            nicht im Backup). Er wird nur bei offenem Fenster dieses Kontos (oder „senden an“ durch root) in Owncast gesetzt; Fensterende und
#            vorstart löschen ihn dort wie jeden Schlüssel. Erzeugen/Erneuern/Löschen: „ghostlive schluessel“ oder ein Wunsch der Webseite
#            ($GLIVE_RUN/web/fest-soll); einmalige Übergabe zurück in $GLIVE_RUN/web/fest-neu (0640 root:Web, von der Webseite gelöscht,
#            sonst nach $GLIVE_FEST_ABHOLEN s vom Wächter).
#   Wächter  ghostnode-ghostlive-wache.timer (alle 30 s) → $GLIVE_HELPER: Fensterende, Bitrate, Not-Stopp, Lockdown.
#            „Unbegrenzt“ und fester Schlüssel nur für die Besitzerin – ihre Vorgabe vom 25.12.2026, bewusste Ausnahme von der RootAdmin-Regel.
#   Qualität je Fenster aus fester Liste ($GLIVE_MODI): „obs“ reicht Bild und Ton unverändert durch (mit „obs-klein“ zusätzlich 480p),
#            „leistung“/„ausgeglichen“/„qualitaet“ rechnen um (x264 superfast) und liefern dazu 480p. 1080p-Stufen skalieren bewusst
#            nicht (nie hochrechnen). Segmente 2 s (Latenzstufe 1). Auslegung: 80 Zuschauende bei 8 Mbit/s; keine harte Zuschauergrenze.
#   Offline  Eigener Clip statt Owncasts Standard (server/live-theme/ghostlive-offline.ts, Quelle tools/live-offline/): install/update
#            legen ihn root-eigen nach $GLIVE_DIR/static/offline-v2.ts; die Unit blendet den Ordner nur lesend als „static“ in den
#            Datenordner ein (Owncast 0.3.0 liest static/offline-v2.ts relativ zum WorkingDirectory, static/static.go). So schreibt root
#            nie in den Ordner des Dienstes, und der Dienst kann den Clip nicht ändern. Fehlt die Datei, nimmt Owncast seinen eigenen.
#   Grenze   Letzte Sicherung durch systemd: RuntimeMaxSec=13h fest in der Unit. Nur für ein bestätigt unbegrenztes Fenster liegt vor dem
#            öffnenden Neustart ein Drop-in unter $GLIVE_DROPIN_DIR (RuntimeMaxSec=7d); jedes andere Fensterende/-öffnen und „remove“
#            entfernen ihn. Wächter, „senden“ und „schluessel“ teilen sich die Sperre $GLIVE_RUN/.sperre (Not-Stopp wartet nie).
#   Ausfall  ghostnode-ghostlive-totmann.timer (jede Minute) → $GLIVE_TOTMANN, eigenes kleines Skript ohne Webseite/PHP/Wächter-Skript: Ist bei
#            offenem Fenster das Lebenszeichen des Wächters ($GLIVE_RUN/puls, geschrieben am ENDE jedes Laufs) älter als $GLIVE_TOT_MAX s,
#            wird das Fenster geschlossen und der Dienst neu gestartet. Zeiten aus /proc/uptime (Uhrsprünge ohne Wirkung; nach einem
#            Neustart ist $GLIVE_RUN leer, also kein Fenster). Er greift viel früher als die Grenze der Unit.
#   Not-Stopp „ghostnode ghostlive stop“: Schlüssel weg, Sender getrennt, Dienst aus; bleibt aus (auch nach Neustart/Update) bis „start“.
#   Befehl   ghostnode ghostlive [status|install|check|update|start|stop|senden [an [2|4|8|12|unbegrenzt] [Modus]|aus]|schluessel [status|neu|loeschen]|logs|remove [--daten-loeschen] [--ja]]
# Neue Version: https://github.com/owncast/owncast/releases (keine Signaturen/Prüfsummendatei): „ghostnode versionen update owncast“
# oder beide Zip-Dateien selbst laden und SHA-256 rechnen. Stand 0.3.0 (2026-09-03).
GLIVE_VERSION=0.3.0
GLIVE_SHA256_AMD64=8753c12ce58b7d1120c815e49d19f8fd3cc1a53dc8e0abb581e212694ca670d8
GLIVE_SHA256_ARM64=81dddbe81122fb998a071035f50aa3f6cbfc0a39d72a7a37ecb80118846b4256
GLIVE_BASE_URL=${GLIVE_BASE_URL:-https://github.com/owncast/owncast/releases/download}
GLIVE_PORT=18160                                  # nur 127.0.0.1 (18150 = GhostCode)
GLIVE_RTMP_PORT=1935                              # nur 127.0.0.1
GLIVE_RTMPS_PORT=1936                             # von außen, nginx stream mit TLS
GLIVE_USER=${GLIVE_USER:-gn-ghostlive}
GLIVE_UNIT=ghostnode-ghostlive
GLIVE_NAME=ghostnode-ghostlive
GLIVE_RTMPS_UNIT=ghostnode-ghostlive-rtmps
GLIVE_RTMPS_CONF=${GLIVE_RTMPS_CONF:-$CONF_DIR/ghostlive-rtmps.conf}
GLIVE_RTMPS_RUN=${GLIVE_RTMPS_RUN:-/run/ghostnode-ghostlive-rtmps}
GLIVE_NGINX_BIN=${GLIVE_NGINX_BIN:-/usr/sbin/nginx}
GLIVE_LE_HOOK=${GLIVE_LE_HOOK:-/etc/letsencrypt/renewal-hooks/deploy/ghostnode-ghostlive.sh}
GLIVE_DIR=${GLIVE_DIR:-/opt/ghostnode/ghostlive}
GLIVE_DATA=${GLIVE_DATA:-/var/lib/ghostnode-ghostlive}
GLIVE_ENV=${GLIVE_ENV:-$CONF_DIR/ghostlive.env}
GLIVE_AUS=${GLIVE_AUS:-$CONF_DIR/ghostlive.aus}
GLIVE_WECHSEL=${GLIVE_WECHSEL:-$CONF_DIR/ghostlive.wechsel}
GLIVE_LOCKDOWN=${GLIVE_LOCKDOWN:-$CONF_DIR/lockdown.state}
GLIVE_RUN=${GLIVE_RUN:-/run/ghostnode-ghostlive}   # für nginx lesbar, nach Neustart leer
GLIVE_UNIT_DIR=${GLIVE_UNIT_DIR:-/etc/systemd/system}
GLIVE_DROPIN_DIR=${GLIVE_DROPIN_DIR:-/run/systemd/system/$GLIVE_UNIT.service.d}   # flüchtig: nach einem Neustart des Servers weg
GLIVE_NGINX_DIR=${GLIVE_NGINX_DIR:-/etc/nginx}
GLIVE_LE_LIVE=${GLIVE_LE_LIVE:-/etc/letsencrypt/live}
GLIVE_ACME=${GLIVE_ACME:-/var/www/letsencrypt}
GLIVE_CACHE=${GLIVE_CACHE:-/run/ghostnode-ghostlive-cache}   # tmpfs: Videostücke nie auf die Platte (nginx legt den Ordner selbst an)
GLIVE_CACHE_ALT=${GLIVE_CACHE_ALT:-/var/cache/ghostnode-ghostlive}   # früherer Ort auf der Platte
GLIVE_HELPER=${GLIVE_HELPER:-/usr/local/sbin/ghostnode-ghostlive-wache}
GLIVE_HOOK=${GLIVE_HOOK:-$CONF_DIR/backup.d/ghostlive.sh}
GLIVE_TTY=${GLIVE_TTY:-/dev/tty}
GLIVE_WAIT=${GLIVE_WAIT:-60}
GLIVE_AUS_WARTEN=${GLIVE_AUS_WARTEN:-100}           # Sekunden: so lange wartet „senden aus“ auf einen laufenden Wächter
GLIVE_MAX_H=12                                    # Sendefenster mit Endzeit höchstens so lange
GLIVE_DEFAULT_H=2                                 # „senden an“ ohne Angabe (wie auf der Webseite)
GLIVE_LEER_MAX=3600                               # Sekunden ohne Sender, dann schließt jedes Fenster
# shellcheck disable=SC2034   # wird in glive_totmann_text über den Namen gelesen
GLIVE_TOT_MAX=300                                 # Sekunden ohne Lebenszeichen des Wächters, dann greift der Ausfallschutz
GLIVE_FEST=${GLIVE_FEST:-/var/lib/ghostnode-ghostlive-fest/schluessel}   # „Konto-ID Zeit Schlüssel“, nur root; 0 = im Terminal erzeugt
GLIVE_FEST_ABHOLEN=300                            # Sekunden, so lange liegt ein neuer Schlüssel zum einmaligen Anzeigen bereit
GLIVE_FEST_PAUSE=60                               # Sekunden zwischen zwei Erneuerungen über die Webseite
GLIVE_TOTMANN=${GLIVE_TOTMANN:-/usr/local/sbin/ghostnode-ghostlive-totmann}
GLIVE_UPTIME=${GLIVE_UPTIME:-/proc/uptime}        # monotone Zeit (Tests: Attrappe)
GLIVE_MAX_KBIT=8000                               # gemeldete Video-Bitrate des Senders
GLIVE_UPLOAD_RATE=1250k                           # harte Grenze in nginx (≈ 10 Mbit/s), unabhängig von den Angaben des Senders
GLIVE_HLS_TMPFS=512M                              # auch bei 8 Mbit/s und falschem Keyframe-Abstand (8-s-Stücke)
GLIVE_MODI="obs obs-klein leistung ausgeglichen qualitaet"
GLIVE_LATENZ=1                                    # Owncast-Latenzstufe: 2-s-Segmente
GLIVE_CLIP=${GLIVE_CLIP:-${GN_MOD_DIR:-}/../live-theme/ghostlive-offline.ts}
GLIVE_MIN_FREE_KB=2097152                         # 2 GB

# ---- kleine Helfer (auch im Wächter und im Erststart, siehe glive_helper_text/glive_ns_text)
glive_env_val() { [ -f "$GLIVE_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$GLIVE_ENV" | tail -n 1; }   # nur lesen, nie ausführen
glive_api() {   # glive_api METHODE PFAD [-] → HTTP-Code auf stdout, Antwort in ${GLIVE_BODY:-/dev/null}; „-“ = JSON von stdin. Passwort nie in argv
    local pw cfg code data=()
    pw=${GLIVE_PW:-$(glive_env_val GLIVE_ADMIN_PASSWORD)}
    cfg=$(mktemp) || return 1; chmod 600 "$cfg"
    printf 'user = "admin:%s"\n' "$pw" > "$cfg"
    [ "${3:-}" = - ] && data=(-H 'Content-Type: application/json' --data-binary @-)
    code=$(curl --noproxy '*' -s -o "${GLIVE_BODY:-/dev/null}" -m 10 -w '%{http_code}' --config "$cfg" -X "$1" "${data[@]}" "http://127.0.0.1:$GLIVE_PORT$2" 2>/dev/null) || code=000
    rm -f "${cfg:?}"; printf '%s' "$code"
}
glive_key_set() {   # glive_key_set SCHLÜSSEL (nur [A-Za-z0-9]) – genau dieser Schlüssel gilt
    [[ "$1" =~ ^[A-Za-z0-9]{32,}$ ]] || return 1
    [ "$(printf '{"value":[{"key":"%s","comment":"gn"}]}' "$1" | glive_api POST /api/admin/config/streamkeys -)" = 200 ]
}
glive_online() {   # 0 = gerade wird gesendet, 1 = nicht, 2 = nicht abfragbar; GLIVE_KBIT = gemeldete Video-Bitrate
    local GLIVE_BODY out
    GLIVE_KBIT=0; GLIVE_BODY=$(mktemp) || return 2
    [ "$(glive_api GET /api/admin/status)" = 200 ] || { rm -f "${GLIVE_BODY:?}"; return 2; }
    out=$(python3 -I -c 'import json, sys
d = json.load(open(sys.argv[1]))
s = ((d.get("broadcaster") or {}).get("streamDetails") or {})
print(1 if d.get("online") else 0, int(s.get("videoBitrate") or 0))' "$GLIVE_BODY" 2>/dev/null) || { rm -f "${GLIVE_BODY:?}"; return 2; }
    rm -f "${GLIVE_BODY:?}"
    GLIVE_KBIT=${out#* }; [ "${out%% *}" = 1 ]
}
glive_off() { [ -e "$GLIVE_AUS" ]; }
glive_uptime() { local a=''; read -r a _ 2>/dev/null < "$GLIVE_UPTIME" || true; a=${a%%.*}; [[ "$a" =~ ^(0|[1-9][0-9]{0,9})$ ]] && printf '%s' "$a"; return 0; }
glive_stempel() {   # glive_stempel NAME – monotone Zeit nach $GLIVE_RUN/NAME (nur root, atomar)
    install -d -m 0755 "$GLIVE_RUN" && glive_uptime > "$GLIVE_RUN/$1.neu" && mv -f "$GLIVE_RUN/$1.neu" "$GLIVE_RUN/$1"
}
glive_zahl() { local t; t=$(cat "$GLIVE_RUN/$1" 2>/dev/null) || return 0; [[ "$t" =~ ^(0|[1-9][0-9]{0,11})$ ]] && printf '%s' "$t"; return 0; }   # führende 0 = ungültig (Oktal)
glive_until() { local t; t=$(cat "$GLIVE_RUN/offen" 2>/dev/null) || return 0; [[ "$t" =~ ^(0|[1-9][0-9]{0,11}|unbegrenzt)$ ]] && printf '%s' "$t"; return 0; }
glive_window_open() {   # offen und nicht abgelaufen: Uhrzeit UND monotone Frist (eine zurückgestellte Uhr verlängert nichts)
    local t f u; t=$(glive_until); [ -n "$t" ] || return 1
    [ "$t" != unbegrenzt ] || return 0
    [ "$(date +%s)" -lt "$t" ] || return 1
    f=$(glive_zahl frist); u=$(glive_uptime)
    [ -z "$f" ] || [ -z "$u" ] || [ "$u" -lt "$f" ]
}
glive_oeffnen() {   # glive_oeffnen ENDZEIT|unbegrenzt – Stempel zuerst, die Merkdatei „offen“ zuletzt
    local u rest
    install -d -m 0755 "$GLIVE_RUN"
    glive_stempel sender
    rm -f "${GLIVE_RUN:?}/frist" "${GLIVE_RUN:?}/neustart-offen"; u=$(glive_uptime)
    if [ "$1" != unbegrenzt ] && [ -n "$u" ]; then rest=$(($1 - $(date +%s))); printf '%s\n' "$((u + rest))" > "$GLIVE_RUN/frist"; fi
    printf '%s\n' "$1" > "$GLIVE_RUN/offen.neu"; chmod 644 "$GLIVE_RUN/offen.neu"; mv -f "$GLIVE_RUN/offen.neu" "$GLIVE_RUN/offen"
}
glive_lockdown() { [ -f "$GLIVE_LOCKDOWN" ] && grep -qx "AKTIV='1'" "$GLIVE_LOCKDOWN"; }
glive_log() { command -v logger >/dev/null 2>&1 && logger -t ghostnode "GhostLive: $*" 2>/dev/null; return 0; }
glive_sperren() {   # glive_sperren SEKUNDEN – eine gemeinsame Sperre für Wächter, „senden“, „schluessel“ und Not-Stopp (bis Prozessende)
    [ "${GLIVE_GESPERRT:-0}" != 1 ] || return 0
    install -d -m 0755 "$GLIVE_RUN" || return 1
    ( umask 077; : >> "$GLIVE_RUN/.sperre" ) 2>/dev/null || return 1
    exec {GLIVE_SPERRE}>>"$GLIVE_RUN/.sperre" || return 1
    flock -w "$1" "$GLIVE_SPERRE" || return 1
    GLIVE_GESPERRT=1
}
glive_ohne_sperre() {   # Befehl ohne den Sperr-Deskriptor starten: fremde Benutzer (Webseite, Dienst) sollen die Sperre nie halten
    ( [ -z "${GLIVE_SPERRE:-}" ] || exec {GLIVE_SPERRE}>&-; "$@" )
}
glive_zu_merke() {   # „jetzt schließen“ festhalten, bevor die Sperre frei ist – ein gerade öffnender Lauf sieht das und gibt auf
    install -d -m 0755 "$GLIVE_RUN" && printf '%s-%s-%s%s\n' "$(glive_uptime)" "$$" "$RANDOM" "$RANDOM" > "$GLIVE_RUN/zu-wunsch.neu" && mv -f "$GLIVE_RUN/zu-wunsch.neu" "$GLIVE_RUN/zu-wunsch"
}
glive_zu_stand() { cat "$GLIVE_RUN/zu-wunsch" 2>/dev/null; return 0; }
glive_laufzeit() {   # glive_laufzeit [unbegrenzt|…] – die 7 Tage nur für ein bestätigt unbegrenztes Fenster, wirkt mit dem folgenden Neustart
    local f="$GLIVE_DROPIN_DIR/unbegrenzt.conf"
    if [ "${1:-}" = unbegrenzt ]; then
        install -d -m 0755 "$GLIVE_DROPIN_DIR" && printf '# erzeugt von ghostnode-root.sh – unbegrenztes Sendefenster\n[Service]\nRuntimeMaxSec=7d\n' > "$f" && chmod 644 "$f" \
            || glive_log "Laufzeitgrenze für „unbegrenzt“ nicht gesetzt – es gelten 13 h"
    else
        [ -e "$f" ] || return 0
        rm -f "${f:?}"
    fi
    systemctl daemon-reload >/dev/null 2>&1 || true
}
glive_zu() {   # glive_zu [unbegrenzt] – Fenster schließen: erst 404, dann Dienst NEU STARTEN – trennt sicher, vorstart löscht alle Schlüssel
    # nicht über die Schnittstelle: Owncast meldet „online“ erst Sekunden nach dem Verbinden und lehnt „disconnect“ so lange ab
    rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/web-fehler" "${GLIVE_RUN:?}/stopp-fehler" "${GLIVE_RUN:?}/frist" "${GLIVE_RUN:?}/sender" "${GLIVE_RUN:?}/fest-aktiv" "${GLIVE_RUN:?}/api-fehler" "${GLIVE_RUN:?}/modus"
    # Zustand VOR der neuen Grenze merken: läuft der Dienst schon länger als 13 h, beendet ihn systemd beim Neuladen sofort –
    # dann trotzdem neu starten
    local lief=0; systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null && lief=1
    glive_laufzeit "${1:-}"
    if [ "$lief" = 1 ]; then
        if ! systemctl restart "$GLIVE_UNIT" >/dev/null 2>&1; then
            glive_log "Neustart beim Schließen fehlgeschlagen – Dienst wird angehalten"
            systemctl stop "$GLIVE_UNIT" >/dev/null 2>&1 || { : > "$GLIVE_RUN/neustart-offen"; return 1; }   # der Ausfallschutz versucht es weiter
        fi
    fi
    rm -f "${GLIVE_RUN:?}/neustart-offen"
    glive_rtmps_nachholen   # hier ist kein Sender mehr verbunden – auch wenn gleich ein neues Fenster folgt
}
glive_rtmps_nachholen() {   # beim Update verschobener Neustart des RTMPS-Eingangs
    [ -e "$GLIVE_RUN/rtmps-neustart" ] && ! glive_off || return 0
    rm -f "${GLIVE_RUN:?}/rtmps-neustart"
    systemctl restart "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || glive_log "RTMPS-Neustart nach dem Fensterende fehlgeschlagen"
}
glive_vorstart() {   # ExecStartPre (root): Fenster zu, Datenbank prüfen (nur von uns eingerichtet), alle Stream-Schlüssel löschen
    install -d -m 0755 "$GLIVE_RUN"; rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/fest-aktiv"
    glive_off && return 1
    glive_web_dir
    glive_db_leeren pruefen
}
glive_db_leeren() {   # [pruefen] – Stream-Schlüssel samt WAL und freien Seiten, Owncasts DB-Kopien und Vorschaubilder löschen.
    # „pruefen“ (vor dem Start): nur eine von uns eingerichtete Datenbank wird angefasst, sonst Fehler (kein Start)
    glive_ohne_sperre runuser -u "$GLIVE_USER" -- python3 -I -c 'import os, sqlite3, sys
p, start = sys.argv[1], sys.argv[2] == "pruefen"
if not os.path.isfile(p):
    if start: sys.exit("GhostLive: keine Datenbank - ghostnode ghostlive install")
    sys.exit(0)
c = sqlite3.connect("file:" + p + "?mode=rw", uri=True, timeout=20)
c.execute("PRAGMA secure_delete=ON")
def val(k):
    r = c.execute("SELECT value FROM datastore WHERE key = ?", (k,)).fetchone()
    return bytes(r[0]) if r and r[0] is not None else b""
if start and (not val("rtmp_bind_address").endswith(b"\x09127.0.0.1") or not val("admin_password_key")):
    sys.exit("GhostLive: Datenbank nicht eingerichtet (Werksvorgaben) - kein Start; ghostnode ghostlive install")
b = os.path.join(os.path.dirname(p), "backup")   # Owncasts eigene Datenbank-Kopien (enthalten alte Schlüssel)
if os.path.isdir(b) and not os.path.islink(b):
    for n in os.listdir(b):
        f = os.path.join(b, n)
        if os.path.isfile(f) or os.path.islink(f): os.remove(f)
for d in (os.path.dirname(p), os.path.join(os.path.dirname(p), "tmp")):   # Vorschaubilder einer früheren Sendung (z. B. nach Stromausfall)
    for n in ("thumbnail.jpg", "preview.gif"):
        try: os.remove(os.path.join(d, n))
        except OSError: pass
c.execute("DELETE FROM datastore WHERE key = ?", ("stream_keys",))
c.commit()
c.execute("PRAGMA wal_checkpoint(TRUNCATE)")' "$GLIVE_DATA/data/owncast.db" "${1:-leeren}" </dev/null
}
# ---- fester Schlüssel (nur echtes Konto der Besitzerin bzw. root): nie in argv, Protokoll oder Datenbank der Webseite
glive_fest_lesen() {   # setzt GFEST_UID GFEST_AT GFEST_KEY (beim Aufrufer „local“ deklarieren)
    GFEST_UID=''; GFEST_AT=''; GFEST_KEY=''
    [ -f "$GLIVE_FEST" ] && [ ! -L "$GLIVE_FEST" ] || return 1
    read -r GFEST_UID GFEST_AT GFEST_KEY _ 2>/dev/null < "$GLIVE_FEST" || true
    [[ "$GFEST_UID" =~ ^(0|[1-9][0-9]{0,9})$ && "$GFEST_AT" =~ ^[1-9][0-9]{0,11}$ && "$GFEST_KEY" =~ ^[A-Za-z0-9]{32,}$ ]]
}
glive_fest_stand() {   # für die Webseite: nur „eingerichtet seit“, nie der Schlüssel
    local GFEST_UID GFEST_AT GFEST_KEY
    install -d -m 0755 "$GLIVE_RUN"
    if glive_fest_lesen; then printf '%s\n' "$GFEST_AT" > "$GLIVE_RUN/fest-stand.neu" && chmod 644 "$GLIVE_RUN/fest-stand.neu" && mv -f "$GLIVE_RUN/fest-stand.neu" "$GLIVE_RUN/fest-stand"
    else rm -f "${GLIVE_RUN:?}/fest-stand"; fi
}
glive_fest_neu() {   # glive_fest_neu KONTO-ID (0 = Terminal) – zufällig vom Server, 48 Zeichen
    local k
    k=$(rand 48); [[ "$k" =~ ^[A-Za-z0-9]{48}$ ]] || return 1
    install -d -m 0700 "$(dirname "$GLIVE_FEST")" || return 1
    ( umask 077; printf '%s %s %s\n' "$1" "$(date +%s)" "$k" > "$GLIVE_FEST.neu" ) && chmod 600 "$GLIVE_FEST.neu" && mv -f "$GLIVE_FEST.neu" "$GLIVE_FEST" || return 1
    glive_fest_stand
}
glive_fest_weg() { rm -f "${GLIVE_FEST:?}" "${GLIVE_RUN:?}/web/fest-neu"; glive_fest_stand; }
glive_fest_setzen() {   # glive_fest_setzen KONTO-ID|root – in Owncast setzen, nur im Fenster dieses Kontos
    local GFEST_UID GFEST_AT GFEST_KEY
    glive_fest_lesen || return 1
    [ "$1" = root ] || [ "$GFEST_UID" = 0 ] || [ "$GFEST_UID" = "$1" ] || return 1
    glive_key_set "$GFEST_KEY" || return 1
    ( umask 077; printf '%s' "$GFEST_KEY" | sha256sum > "$GLIVE_RUN/fest-aktiv" )   # welcher Schlüssel im Fenster gilt
}
glive_fest_passt() {   # gilt im Fenster noch genau der gespeicherte Schlüssel? (Datei weg oder erneuert → nein)
    local GFEST_UID GFEST_AT GFEST_KEY
    glive_fest_lesen && [ "$(printf '%s' "$GFEST_KEY" | sha256sum)" = "$(cat "$GLIVE_RUN/fest-aktiv" 2>/dev/null)" ]
}
glive_fest_trennen() {   # der alte Schlüssel darf sofort nichts mehr: ein Fenster, das ihn nutzt, endet (ein Wechsel allein trennt nicht)
    local id
    [ -e "$GLIVE_RUN/fest-aktiv" ] || return 0
    id=$(cat "$GLIVE_RUN/web-id" 2>/dev/null) || id=''
    [ -z "$id" ] || glive_web_note "$id" zu
    glive_log "Fester Schlüssel geändert – Sendefenster geschlossen"
    glive_zu
}
glive_fest_note() {   # glive_fest_note WUNSCH-ID neu|weg|abgelehnt|fehler|speicher|zuschnell
    printf '%s %s\n' "$1" "$2" > "$GLIVE_RUN/fest-ergebnis.neu" && chmod 644 "$GLIVE_RUN/fest-ergebnis.neu" && mv -f "$GLIVE_RUN/fest-ergebnis.neu" "$GLIVE_RUN/fest-ergebnis"
}
glive_fest_uebergabe() {   # glive_fest_uebergabe WUNSCH-ID – nur root und die Webseite lesen; Verknüpfungen im Ordner der Webseite werden ersetzt, nie verfolgt
    local GFEST_UID GFEST_AT GFEST_KEY tmp
    glive_fest_lesen || return 1
    tmp=$(mktemp "$GLIVE_RUN/.fest.XXXXXX") || return 1
    printf '%s %s\n' "$1" "$GFEST_KEY" > "$tmp" && { chgrp "${GLIVE_APP:-${APP_USER:-ghostnode}}" "$tmp" 2>/dev/null || true; } && chmod 640 "$tmp" \
        && mv -fT "$tmp" "$GLIVE_RUN/web/fest-neu" && return 0
    rm -f "${tmp:?}"; return 1
}
glive_fest_lauf() {   # im Wächter: Stand melden, liegen gebliebene Übergabe löschen, Wunsch „neu <id>“ / „weg <id>“ bearbeiten
    local f line='' was id rc=0 last up
    rm -f "${GLIVE_RUN:?}"/.fest.?????? "${GLIVE_FEST:?}.neu" 2>/dev/null   # Reste eines abgebrochenen Laufs
    glive_fest_stand
    f="$GLIVE_RUN/web/fest-neu"
    if [ -e "$f" ] || [ -L "$f" ]; then
        last=$(glive_zahl fest-stempel); up=$(glive_uptime)
        if glive_off || glive_lockdown || [ -z "$last" ] || [ -z "$up" ] || [ $((up - last)) -ge "$GLIVE_FEST_ABHOLEN" ]; then rm -rf "${f:?}"; fi
    fi
    f="$GLIVE_RUN/web/fest-soll"
    [ -e "$f" ] || [ -L "$f" ] || return 0
    if [ -f "$f" ] && [ ! -L "$f" ]; then line=$(timeout 2 head -c 80 -- "$f" 2>/dev/null); fi
    rm -rf "${f:?}"
    [[ "$line" =~ ^(neu|weg)\ ([0-9a-f]{16})$ ]] || return 0
    was=${BASH_REMATCH[1]}; id=${BASH_REMATCH[2]}
    glive_web_tool fest "$id" || rc=$?
    if [ "$rc" != 0 ] || [ -z "$GLIVE_OWNER" ]; then
        if [ "$rc" = 3 ] || [ "$rc" = 0 ]; then glive_fest_note "$id" abgelehnt; else glive_fest_note "$id" fehler; fi
        return 0
    fi
    if [ "$was" = weg ]; then
        glive_fest_weg; glive_fest_trennen; glive_fest_note "$id" weg; glive_log "Fester Schlüssel gelöscht"; return 0
    fi
    last=$(glive_zahl fest-stempel); up=$(glive_uptime)
    if [ -n "$last" ] && [ -n "$up" ] && [ $((up - last)) -lt "$GLIVE_FEST_PAUSE" ]; then glive_fest_note "$id" zuschnell; return 0; fi
    glive_fest_trennen
    glive_web_dir
    if glive_fest_neu "$GLIVE_OWNER" && glive_stempel fest-stempel && glive_fest_uebergabe "$id"; then glive_fest_note "$id" neu; glive_log "Fester Schlüssel erzeugt"
    else glive_fest_note "$id" speicher; glive_log "Fester Schlüssel ließ sich nicht speichern"; fi
}
# ---- Wunsch der Webseite (live.php): sie bittet nur, root entscheidet
glive_web_dir() {   # Ablage der Webseite: schreiben und betreten, nicht auflisten
    install -d -m 0755 "$GLIVE_RUN"
    install -d -m 0730 "$GLIVE_RUN/web"
    chgrp "${GLIVE_APP:-${APP_USER:-ghostnode}}" "$GLIVE_RUN/web" 2>/dev/null || true
    printf '3\n' > "$GLIVE_RUN/modul" && chmod 644 "$GLIVE_RUN/modul"   # Stand des Server-Teils: die Webseite erkennt daran einen alten
}
glive_web_note() {   # glive_web_note ID offen|zu|abgelehnt|fehler|leer → Antwort für die Webseite
    printf '%s %s\n' "$1" "$2" > "$GLIVE_RUN/web-ergebnis.neu" && chmod 644 "$GLIVE_RUN/web-ergebnis.neu" && mv -f "$GLIVE_RUN/web-ergebnis.neu" "$GLIVE_RUN/web-ergebnis"
}
glive_web_tool() {   # Frage an die Webseite (als deren Benutzer): 0 ja/frei, 3 nein/Not-Stopp, alles andere = Fehler
    # GLIVE_OWNER = Konto-ID, wenn es das echte Konto der Besitzerin ist (sonst leer); GLIVE_UB=1: das Fenster darf unbegrenzt sein
    local out rc=0
    GLIVE_UB=0; GLIVE_OWNER=''
    out=$(glive_ohne_sperre timeout 10 runuser -u "${GLIVE_APP:-${APP_USER:-ghostnode}}" -- php -d display_errors=0 "${GLIVE_TOOL:-${WEB_DIR:-}/tools/ghostlive.php}" "$@" </dev/null 2>/dev/null) || rc=$?
    if [ "$rc" = 0 ]; then   # Ja nur mit dem festen Wort (leere/abgeschnittene Datei → Fehler)
        if [ "$out" = GLIVE-OK ]; then :
        elif [ "$1" != stopp ] && [[ "$out" =~ ^GLIVE-OK\ BESITZERIN:([1-9][0-9]{0,9})(\ UNBEGRENZT)?$ ]]; then
            GLIVE_OWNER=${BASH_REMATCH[1]}; [ -z "${BASH_REMATCH[2]}" ] || GLIVE_UB=1
        else rc=1; fi
    fi
    return "$rc"
}
glive_web_check() { glive_web_tool pruefen "$1" merkmale; }   # glive_web_check ID (Recht, Sperre, Sitzungen, Not-Stopp prüft die Webseite)
glive_web_stopp() { glive_web_tool stopp; }          # Not-Stopp der Zentrale: 0 = frei, 3 = gedrückt
glive_wunsch_ueberholt() {   # glive_wunsch_ueberholt ID STAND – 0 = inzwischen geschlossen worden
    glive_off || [ "$(glive_zu_stand)" != "$2" ] || [ "$(cat "$GLIVE_RUN/web-id" 2>/dev/null)" != "$1" ]
}
glive_web_wunsch() {   # „auf <id> <bis>|unbegrenzt [Modus]“ / „zu <id> 0“ – Datei der Webseite, Inhalt nie vertrauenswürdig
    local f="$GLIVE_RUN/web/soll" line='' was id bis now max zu0 modus
    zu0=$(glive_zu_stand)   # Stand VOR dem Lesen des Wunsches: jedes spätere „senden aus“ zählt, nichts wird gelöscht
    [ -e "$f" ] || [ -L "$f" ] || return 0
    if [ -f "$f" ] && [ ! -L "$f" ]; then line=$(timeout 2 head -c 80 -- "$f" 2>/dev/null); fi
    rm -f "${f:?}"
    [[ "$line" =~ ^(auf|zu)\ ([0-9a-f]{16})\ (0|[1-9][0-9]{0,11}|unbegrenzt)(\ (obs|obs-klein|leistung|ausgeglichen|qualitaet))?$ ]] || return 0
    was=${BASH_REMATCH[1]}; id=${BASH_REMATCH[2]}; bis=${BASH_REMATCH[3]}; modus=${BASH_REMATCH[5]:-obs}   # ohne Angabe: ältere Webseite
    if [ "$was" = zu ]; then
        if [ "$(cat "$GLIVE_RUN/web-id" 2>/dev/null)" = "$id" ]; then glive_log "Sendefenster über die Webseite geschlossen"; glive_zu; fi
        glive_web_note "$id" zu; return 0
    fi
    now=$(date +%s); max=$((now + GLIVE_MAX_H * 3600))
    if [ "$bis" != unbegrenzt ]; then [ "$bis" -le "$max" ] || bis=$max; fi
    # ein Fenster aus dem Terminal (ohne web-id) hat Vorrang und wird nie von der Webseite abgelöst
    if { [ "$bis" != unbegrenzt ] && [ "$bis" -le "$now" ]; } || glive_lockdown || ! systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null \
        || { [ -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/web-id" ]; } || ! glive_web_check "$id"; then
        glive_web_note "$id" abgelehnt; return 0
    fi
    # „unbegrenzt“ kommt nie allein aus der Wunschdatei: ohne Bestätigung der Prüfung höchstens $GLIVE_MAX_H h
    if [ "$bis" = unbegrenzt ] && [ "${GLIVE_UB:-0}" != 1 ]; then glive_log "Unbegrenzt nicht bestätigt – höchstens $GLIVE_MAX_H h"; bis=$max; fi
    # immer mit frischem Dienst beginnen (alte Schlüssel weg); nur „unbegrenzt“ bekommt die 7 Tage
    glive_zu "$bis" || { glive_web_note "$id" fehler; return 0; }
    glive_wait && glive_modus_setzen "$modus" || { glive_web_note "$id" fehler; return 0; }
    printf '%s\n' "$id" > "$GLIVE_RUN/web-id"; chmod 644 "$GLIVE_RUN/web-id"
    # im Fenster der Besitzerin gilt ihr fester Schlüssel von selbst (scheitert das, bleibt der Einmal-Schlüssel)
    [ -z "${GLIVE_OWNER:-}" ] || glive_fest_setzen "$GLIVE_OWNER" || true
    # Start und Schlüssel können Sekunden dauern: kam inzwischen „senden aus“ oder der Not-Stopp, bleibt es zu
    if glive_wunsch_ueberholt "$id" "$zu0"; then glive_zu || true; glive_web_note "$id" zu; return 0; fi
    glive_oeffnen "$bis"
    if glive_wunsch_ueberholt "$id" "$zu0"; then glive_zu || true; glive_web_note "$id" zu; return 0; fi
    glive_web_note "$id" offen
    glive_log "Sendefenster über die Webseite geöffnet"
}
glive_rtmp_verbunden() {   # 0 = an 127.0.0.1:$GLIVE_RTMP_PORT hängt eine Verbindung (oder nicht feststellbar)
    local z
    z=$(ss -tnH state established "( sport = :$GLIVE_RTMP_PORT )" 2>/dev/null) || return 0
    [ -n "$z" ]
}
glive_wache() {   # alle 30 s (Timer); das Lebenszeichen erst am Ende: nur ein vollständiger Lauf zählt (Ausfallschutz)
    local rc=0
    glive_sperren 90 || return 0   # ein langer „senden“-Lauf: nächstes Mal; hängt er, greift der Ausfallschutz
    glive_wache_lauf || rc=$?
    glive_stempel puls
    return "$rc"
}
glive_wache_lauf() {
    local t rc=0 id sender up
    glive_fest_lauf   # zuerst: Löschen geht auch nach Not-Stopp
    # beim Update verschobener Neustart des RTMPS-Eingangs: erst ohne offenes Fenster
    [ -e "$GLIVE_RUN/offen" ] || glive_rtmps_nachholen
    if glive_off; then
        rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/web/soll" "${GLIVE_RUN:?}/fest-aktiv"
        systemctl is-active --quiet "$GLIVE_RTMPS_UNIT" 2>/dev/null && systemctl stop "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1
        systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null && systemctl stop "$GLIVE_UNIT" >/dev/null 2>&1
        return 0
    fi
    systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null || { rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/fest-aktiv"; glive_web_wunsch; return 0; }
    glive_web_dir
    # der feste Schlüssel wurde gelöscht oder erneuert, das Fenster nutzt noch den alten
    if [ -e "$GLIVE_RUN/fest-aktiv" ] && ! glive_fest_passt; then glive_fest_trennen; return 0; fi
    glive_web_wunsch
    t=$(glive_until)
    if [ -e "$GLIVE_RUN/offen" ]; then
        if ! glive_window_open; then glive_log "Sendefenster abgelaufen"; glive_zu; return 0; fi
        if glive_lockdown; then glive_log "Lockdown – Sendefenster geschlossen"; glive_zu; return 0; fi
        # Not-Stopp der Zentrale gilt für JEDES Fenster, auch aus dem Terminal. Neustart statt „disconnect“: das lehnt Owncast kurz nach
        # dem Verbinden noch ab. Ein Fehler zählt erst beim zweiten Mal (dann zu)
        rc=0; glive_web_stopp || rc=$?
        if [ "$rc" = 0 ]; then rm -f "${GLIVE_RUN:?}/stopp-fehler"
        elif [ "$rc" = 3 ] || [ -e "$GLIVE_RUN/stopp-fehler" ]; then glive_log "Not-Stopp der Zentrale (Prüfung $rc) – Sendefenster geschlossen"; glive_zu; return 0
        else : > "$GLIVE_RUN/stopp-fehler"; fi
        rc=0
        if [ -e "$GLIVE_RUN/web-id" ]; then   # Fenster der Webseite: ist es noch erlaubt? Ein Fehler zählt erst beim zweiten Mal
            id=$(cat "$GLIVE_RUN/web-id" 2>/dev/null); rc=0; glive_web_check "$id" || rc=$?
            if [ "$rc" = 0 ] && [ "$t" = unbegrenzt ] && [ "${GLIVE_UB:-0}" != 1 ]; then
                glive_log "Unbegrenzt nicht mehr bestätigt – Sendefenster geschlossen"; glive_zu; return 0
            elif [ "$rc" = 0 ] && [ -e "$GLIVE_RUN/fest-aktiv" ] && [ -z "${GLIVE_OWNER:-}" ]; then
                glive_log "Fenster mit festem Schlüssel gehört nicht (mehr) der Besitzerin – geschlossen"; glive_zu; return 0
            elif [ "$rc" = 0 ]; then rm -f "${GLIVE_RUN:?}/web-fehler"
            elif [ "$rc" = 3 ] || [ -e "$GLIVE_RUN/web-fehler" ]; then glive_log "Sendefenster der Webseite nicht mehr erlaubt (Prüfung $rc) – geschlossen"; glive_zu; return 0
            else : > "$GLIVE_RUN/web-fehler"; fi
            rc=0
        fi
        glive_online || rc=$?
        # die Bitrate zählt auch, solange Owncast noch nicht „online“ meldet
        if [ "$rc" != 2 ] && [[ "$GLIVE_KBIT" =~ ^[0-9]+$ ]] && [ "$GLIVE_KBIT" -gt "$GLIVE_MAX_KBIT" ]; then glive_log "Sender über $GLIVE_MAX_KBIT kbit/s ($GLIVE_KBIT) – getrennt"; glive_zu; return 0; fi
        if [ "$rc" = 0 ]; then glive_stempel sender; rm -f "${GLIVE_RUN:?}/api-fehler"; return 0; fi
        # „nicht abfragbar“ ist nicht „kein Sender“: eine bestehende Verbindung zum Eingang zählt
        if [ "$rc" = 2 ] && glive_rtmp_verbunden; then
            glive_stempel sender
            [ -e "$GLIVE_RUN/api-fehler" ] || { glive_log "Schnittstelle nicht abfragbar, aber ein Sender ist verbunden – Fenster bleibt"; : > "$GLIVE_RUN/api-fehler"; }
            return 0
        fi
        # niemand sendet (oder nicht abfragbar): nach GLIVE_LEER_MAX zu, damit kein Schlüssel tagelang gilt
        sender=$(glive_zahl sender); up=$(glive_uptime)
        if [ -z "$sender" ] || [ -z "$up" ]; then glive_stempel sender; return 0; fi
        if [ $((up - sender)) -ge "$GLIVE_LEER_MAX" ]; then
            glive_log "Kein Sender seit $((GLIVE_LEER_MAX / 60)) min – Sendefenster geschlossen"
            id=$(cat "$GLIVE_RUN/web-id" 2>/dev/null) || id=''
            [ -z "$id" ] || glive_web_note "$id" leer
            glive_zu
        fi
        return 0
    fi
    # Merkmale eines Fensters ohne „offen“ (abgebrochener Lauf): sauber schließen
    if [ -e "$GLIVE_RUN/fest-aktiv" ] || [ -e "$GLIVE_RUN/web-id" ]; then glive_log "Rest eines Sendefensters – geschlossen"; glive_zu; return 0; fi
    glive_online || rc=$?
    [ "$rc" = 0 ] && { glive_log "Sendung ohne offenes Sendefenster – getrennt"; glive_zu; }
    return 0
}
GLIVE_FUNKTIONEN="glive_env_val rand glive_api glive_key_set glive_online glive_off glive_uptime glive_stempel glive_zahl glive_until glive_window_open glive_oeffnen glive_lockdown glive_log glive_zu glive_rtmps_nachholen glive_vorstart glive_wache glive_wache_lauf glive_health glive_wait glive_web_dir glive_web_note glive_web_tool glive_web_check glive_web_stopp glive_web_wunsch glive_fest_lesen glive_fest_stand glive_fest_neu glive_fest_weg glive_fest_setzen glive_fest_trennen glive_fest_note glive_fest_uebergabe glive_fest_lauf glive_db_leeren glive_sperren glive_laufzeit glive_fest_passt glive_rtmp_verbunden glive_ohne_sperre glive_zu_merke glive_zu_stand glive_wunsch_ueberholt glive_put glive_modus_json glive_modus_setzen"
glive_vars_text() {   # feste Werte für die erzeugten Skripte (sicher gequotet)
    local v GLIVE_APP=${APP_USER:-ghostnode} GLIVE_TOOL=${GLIVE_TOOL:-${WEB_DIR:-/var/www/ghostnode}/tools/ghostlive.php}
    for v in GLIVE_APP GLIVE_TOOL GLIVE_LATENZ GLIVE_DROPIN_DIR GLIVE_RTMP_PORT GLIVE_MAX_H GLIVE_LEER_MAX GLIVE_FEST GLIVE_FEST_ABHOLEN GLIVE_FEST_PAUSE GLIVE_UPTIME GLIVE_WAIT GLIVE_ENV GLIVE_AUS GLIVE_LOCKDOWN GLIVE_RUN GLIVE_DATA GLIVE_DIR GLIVE_PORT GLIVE_USER GLIVE_UNIT GLIVE_RTMPS_UNIT GLIVE_MAX_KBIT; do printf '%s=%q\n' "$v" "${!v}"; done
}
glive_helper_text() {
    echo '#!/bin/bash'
    echo '# SPDX-License-Identifier: AGPL-3.0-only'
    echo "# erzeugt von ghostnode-root.sh (Block gn-ghostlive) – Aufruf: $(basename "$GLIVE_HELPER") vorstart|wache"
    echo 'set -u; umask 077'
    glive_vars_text
    # shellcheck disable=SC2086   # feste Liste von Funktionsnamen
    declare -f $GLIVE_FUNKTIONEN
    cat <<'EOF'
case "${1:-}" in
    vorstart) glive_vorstart ;;
    wache) glive_wache ;;
    *) echo "Aufruf: $0 vorstart|wache" >&2; exit 2 ;;
esac
EOF
}

# ---- Ausfallschutz: eigenes Skript, braucht weder Webseite/PHP noch das Wächter-Skript
glive_totmann_text() {
    echo '#!/bin/bash'
    echo '# SPDX-License-Identifier: AGPL-3.0-only'
    echo '# erzeugt von ghostnode-root.sh (Block gn-ghostlive) – Ausfallschutz: ohne Lebenszeichen des Wächters kein offenes Sendefenster'
    echo 'set -u; umask 077'
    local v
    for v in GLIVE_RUN GLIVE_UNIT GLIVE_UPTIME GLIVE_TOT_MAX; do printf '%s=%q\n' "$v" "${!v}"; done
    cat <<'EOF'
neustart() {   # trennt sicher; scheitert beides, bleibt die Merkdatei und der nächste Lauf versucht es wieder
    if systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null; then
        systemctl restart "$GLIVE_UNIT" >/dev/null 2>&1 || systemctl stop "$GLIVE_UNIT" >/dev/null 2>&1 || return 1
    fi
    rm -f "${GLIVE_RUN:?}/neustart-offen"
}
if [ ! -e "$GLIVE_RUN/offen" ]; then [ ! -e "$GLIVE_RUN/neustart-offen" ] || neustart; exit 0; fi
up=''; read -r up _ 2>/dev/null < "$GLIVE_UPTIME" || true; up=${up%%.*}
neu=0   # jüngster Stempel: letzter vollständiger Lauf des Wächters oder Öffnen des Fensters
for f in puls sender; do
    v=$(cat "$GLIVE_RUN/$f" 2>/dev/null) || v=''
    [[ "$v" =~ ^[1-9][0-9]{0,9}$ ]] && [ "$v" -gt "$neu" ] && neu=$v
done
if [[ "$up" =~ ^(0|[1-9][0-9]{0,9})$ ]] && [ "$neu" -gt 0 ] && [ "$neu" -le "$up" ] && [ $((up - neu)) -le "$GLIVE_TOT_MAX" ]; then exit 0; fi
: > "$GLIVE_RUN/neustart-offen"
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/frist" "${GLIVE_RUN:?}/sender" "${GLIVE_RUN:?}/fest-aktiv" "${GLIVE_RUN:?}/web/fest-neu"   # zuerst: nginx liefert 404
logger -t ghostnode "GhostLive: kein Lebenszeichen des Wächters – Sendefenster geschlossen" 2>/dev/null || true
neustart
EOF
}

# ---- Installation
glive_installed() { [ -f "$GLIVE_ENV" ] && [ -x "$GLIVE_DIR/owncast" ]; }
glive_current() { local l; l=$(readlink "$GLIVE_DIR/owncast" 2>/dev/null) || return 0; l=${l#owncast-}; printf '%s' "${l%/owncast}"; }
glive_arch() { case "$(dpkg --print-architecture 2>/dev/null)" in amd64) echo amd64 ;; arm64) echo arm64 ;; *) return 1 ;; esac; }
glive_host() {   # --host= > gespeichert > live.<domain>; nie die Adresse der Webseite selbst
    local h='' a
    for a in "${ARGS[@]}"; do [[ "$a" == --host=* ]] && h=${a#--host=}; done
    [ -n "$h" ] || h=$(glive_env_val GLIVE_URL); h=${h#https://}
    [ -n "$h" ] || h="live.${DOMAIN:-}"
    h=$(printf '%s' "$h" | tr 'A-Z' 'a-z')
    [[ "$h" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "Ungültige Adresse für GhostLive: $h"
    [ "$h" != "${DOMAIN:-}" ] && [ "$h" != "www.${DOMAIN:-}" ] || die "GhostLive braucht eine EIGENE Adresse, nicht die der Webseite."
    printf '%s' "$h"
}
glive_as() { glive_ohne_sperre runuser -u "$GLIVE_USER" -- "$@" </dev/null; }   # Dateien im Ordner des Dienstes nie als root anfassen (Verknüpfungen)
glive_health() { [ "$(curl --noproxy '*' -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$GLIVE_PORT/api/status" 2>/dev/null)" = 200 ]; }
glive_wait() { local i=0; while [ "$i" -lt "$GLIVE_WAIT" ] && ! glive_health; do sleep 1; i=$((i + 1)); done; glive_health; }
glive_download() {   # glive_download VERSION – feste Version laden, SHA-256 prüfen, dann erst entpacken (nur die eine Datei)
    local v=$1 arch want tmp file dst=$GLIVE_DIR/owncast-$1
    [ -x "$dst/owncast" ] && return 0
    [ "$v" = "$GLIVE_VERSION" ] || die "Owncast $v fehlt unter $dst und ist nicht die festgelegte Version – nichts geändert."
    arch=$(glive_arch) || die "GhostLive gibt es nur für amd64/arm64."
    want=$GLIVE_SHA256_AMD64; file=owncast-$v-linux-64bit.zip
    [ "$arch" = arm64 ] && { want=$GLIVE_SHA256_ARM64; file=owncast-$v-linux-arm64.zip; }
    tmp=$(mktemp -d) || die "Kein temporärer Ordner."
    curl -fsSL -m 600 -o "$tmp/$file" "$GLIVE_BASE_URL/v$v/$file" || { rm -rf "${tmp:?}"; die "Owncast $v ließ sich nicht laden – nichts geändert."; }
    printf '%s  %s\n' "$want" "$tmp/$file" | sha256sum -c --quiet - >/dev/null 2>&1 || { rm -rf "${tmp:?}"; die "Prüfsumme von $file stimmt NICHT – nichts installiert."; }
    python3 -I -c 'import sys, zipfile
with zipfile.ZipFile(sys.argv[1]) as z, open(sys.argv[2], "wb") as out: out.write(z.read("owncast"))' "$tmp/$file" "$tmp/owncast" \
        || { rm -rf "${tmp:?}"; die "Archiv $file hat nicht den erwarteten Inhalt – nichts installiert."; }
    install -d -m 0755 "$GLIVE_DIR" "$dst"
    install -m 0755 "$tmp/owncast" "$dst/owncast"   # root-eigen: der Dienst kann sein Programm nicht ändern
    rm -rf "${tmp:?}"
    ok "Owncast $v geladen (SHA-256 geprüft)"
}
glive_link() { ln -sfn "owncast-$1/owncast" "$GLIVE_DIR/owncast.neu" && mv -Tf "$GLIVE_DIR/owncast.neu" "$GLIVE_DIR/owncast"; }
glive_offline_clip() {   # eigener Offline-Clip: root-eigen, atomar; der Ordner ist beim Dienst nur lesend eingeblendet
    install -d -m 0755 "$GLIVE_DIR/static" || return 1
    if [ -f "$GLIVE_CLIP" ] && install -m 0644 "$GLIVE_CLIP" "$GLIVE_DIR/static/offline-v2.ts.neu" \
        && mv -f "$GLIVE_DIR/static/offline-v2.ts.neu" "$GLIVE_DIR/static/offline-v2.ts"; then return 0; fi
    warn "GhostLive: eigener Offline-Clip nicht kopiert ($GLIVE_CLIP) – Owncast zeigt seinen Standard."
}
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
glive_env_write() {   # glive_env_write HOST PASSWORT – 0640 root:<Web-Benutzer>
    local GLIVE_URL="https://$1" GLIVE_LOCAL="http://127.0.0.1:$GLIVE_PORT" GLIVE_ADMIN_PASSWORD=$2
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$GLIVE_ENV" GLIVE_URL GLIVE_LOCAL GLIVE_ADMIN_PASSWORD )
    chown "root:${APP_USER:-root}" "$GLIVE_ENV" "$CONF_DIR" 2>/dev/null || true
    chmod 640 "$GLIVE_ENV"; chmod 750 "$CONF_DIR"
}
glive_put() {   # glive_put PFAD-unter-config JSON-Wert
    [ "$(printf '{"value":%s}' "$2" | glive_api POST "/api/admin/config/$1" -)" = 200 ] || { echo "GhostLive: Einstellung $1 abgelehnt" >&2; return 1; }
}
glive_settings() {   # ein Kanal, Qualität „obs“, alles Zusätzliche aus (wiederholbar)
    glive_put name '"GhostLive"' && glive_put serversummary '"Livestream auf GhostNode"' && glive_put pagecontent '""' \
        && glive_put welcomemessage '""' && glive_put socialhandles '[]' && glive_put tags '[]' \
        && glive_put chat/disable true && glive_put directoryenabled false && glive_put federation/enable false \
        && glive_put nsfw false && glive_put disablesearchindexing true && glive_put hideviewercount true \
        && glive_put notifications/browser '{"enabled":false}' && glive_put notifications/discord '{"enabled":false}' \
        && { glive_window_open || glive_modus_setzen obs; }   # ein offenes Fenster behält seine Qualität
}
glive_modus_json() {   # glive_modus_json MODUS → Owncast-Stufen; unbekannt = Fehler
    local p='{"name":"obs","videoPassthrough":true,"audioPassthrough":true,"videoBitrate":6000,"audioBitrate":160,"framerate":60,"cpuUsageLevel":1}'
    local k='{"name":"480p","videoBitrate":1100,"audioBitrate":96,"scaledHeight":480,"framerate":30,"cpuUsageLevel":1}'
    case "$1" in
        obs) printf '[%s]' "$p" ;;
        obs-klein) printf '[%s,%s]' "$p" "$k" ;;
        leistung) printf '[{"name":"720p30","videoBitrate":2500,"audioBitrate":128,"scaledHeight":720,"framerate":30,"cpuUsageLevel":1},%s]' "$k" ;;
        ausgeglichen) printf '[{"name":"1080p30","videoBitrate":4500,"audioBitrate":128,"framerate":30,"cpuUsageLevel":1},%s]' "$k" ;;
        qualitaet) printf '[{"name":"1080p60","videoBitrate":6000,"audioBitrate":160,"framerate":60,"cpuUsageLevel":1},%s]' "$k" ;;
        *) return 1 ;;
    esac
}
glive_modus_setzen() {   # gilt ab der nächsten Verbindung des Senders
    local j; j=$(glive_modus_json "$1") || return 1
    glive_put video/streamlatencylevel "$GLIVE_LATENZ" && glive_put video/streamoutputvariants "$j" || return 1
    [ ! -d "$GLIVE_RUN" ] || { printf '%s\n' "$1" > "$GLIVE_RUN/modus" && chmod 644 "$GLIVE_RUN/modus"; }
}
glive_ns_main() {   # läuft NUR im eigenen Netz-/Prozess-Namensraum (glive_first_setup); Rückgabe 3 = gespeichertes Passwort passt nicht
    local i=0 pid new rc=0
    ip link set lo up || return 1
    cd "$GLIVE_DATA" || return 1
    runuser -u "$GLIVE_USER" -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$GLIVE_DATA" "$GLIVE_DIR/owncast" -webserverip=127.0.0.1 -webserverport="$GLIVE_PORT" </dev/null >"$GLIVE_NSLOG" 2>&1 &
    pid=$!
    while [ "$i" -lt "$GLIVE_WAIT" ] && [ "$(glive_api GET /api/status)" != 200 ] && kill -0 "$pid" 2>/dev/null; do sleep 1; i=$((i + 1)); done
    [ "$(glive_api GET /api/status)" = 200 ] || { kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null; return 1; }   # gar nicht gestartet: Datenbank nicht verdächtigen
    new=$(glive_env_val GLIVE_ADMIN_PASSWORD)
    if [ "$(glive_api GET /api/admin/status)" != 200 ]; then
        if [ "$(GLIVE_PW=abc123 glive_api GET /api/admin/status)" != 200 ]; then rc=3
        else [ "$(printf '{"value":"%s"}' "$new" | GLIVE_PW=abc123 glive_api POST /api/admin/config/adminpass -)" = 200 ] || rc=1; fi
    fi
    # RTMP-Bindung zuletzt: erst damit gilt die Datenbank als eingerichtet (vorstart)
    [ "$rc" != 0 ] || { glive_key_set "$(rand 48)" && glive_settings && glive_put rtmpserverbindaddress '"127.0.0.1"'; } || rc=1
    kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null
    return "$rc"
}
glive_ns_text() {   # glive_ns_text LOGDATEI → Skript für den eigenen Namensraum (ohne Geheimnisse)
    echo 'set -u; umask 077'
    glive_vars_text
    printf '%s=%q\n' GLIVE_WAIT "$GLIVE_WAIT" GLIVE_NSLOG "$1"
    # shellcheck disable=SC2086
    declare -f $GLIVE_FUNKTIONEN glive_settings glive_ns_main
    echo 'glive_ns_main'
}
glive_seeded() {   # 0 = Datenbank ist von uns eingerichtet (RTMP nur 127.0.0.1)
    glive_as python3 -I -c 'import os, sqlite3, sys
p = sys.argv[1]
if not os.path.isfile(p): sys.exit(1)
c = sqlite3.connect("file:" + p + "?mode=ro", uri=True)
r = c.execute("SELECT value FROM datastore WHERE key = ?", ("rtmp_bind_address",)).fetchone()
sys.exit(0 if r and bytes(r[0]).endswith(b"\x09127.0.0.1") else 1)' "$GLIVE_DATA/data/owncast.db" 2>/dev/null
}
glive_db_aside() {
    local n; n=$(date +%Y%m%d-%H%M%S)
    # shellcheck disable=SC2016   # läuft als Dienst-Benutzer, Werte als Argumente
    glive_as sh -c 'cd "$1/data" || exit 0; for f in owncast.db owncast.db-wal owncast.db-shm; do [ ! -e "$f" ] || mv -f "$f" "$f.alt-$2"; done' sh "$GLIVE_DATA" "$n"
}
glive_first_setup() {   # Erststart ohne Netz: nichts auf diesem Server erreicht die Werksvorgaben
    local log rc=0 n
    command -v unshare >/dev/null && command -v ip >/dev/null || die "unshare/ip fehlen (Pakete util-linux, iproute2) – GhostLive nicht eingerichtet."
    log=$(mktemp) || die "Kein temporärer Ordner."
    for n in 1 2; do
        rc=0; unshare --net --pid --fork --mount-proc --kill-child bash -c "$(glive_ns_text "$log")" </dev/null || rc=$?
        [ "$rc" = 3 ] && [ "$n" = 1 ] || break
        warn "GhostLive: vorhandene Datenbank passt nicht zum gespeicherten Zugang – beiseitegelegt, Einstellungen neu."
        glive_db_aside
    done
    if [ "$rc" != 0 ] || ! glive_seeded; then
        tail -n 5 "$log" 2>/dev/null | cut -c1-200 | sed 's/^/    /'; rm -f "${log:?}"
        die "GhostLive: Einrichtung ohne Netz fehlgeschlagen (Code $rc) – Dienst bleibt aus."
    fi
    rm -f "${log:?}"
    ok "Erststart ohne Netz: eigenes Passwort, RTMP nur 127.0.0.1, Chat/Föderation/Verzeichnis aus"
}
glive_unit_text() {
    local uid gid
    uid=$(id -u "$GLIVE_USER" 2>/dev/null) || uid=$GLIVE_USER
    gid=$(id -g "$GLIVE_USER" 2>/dev/null) || gid=$GLIVE_USER
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostLive (Owncast), Web nur 127.0.0.1:$GLIVE_PORT, RTMP nur 127.0.0.1:$GLIVE_RTMP_PORT
[Unit]
Description=GhostLive (eigener Livestream, Owncast)
After=network.target
ConditionPathExists=!$GLIVE_AUS
StartLimitIntervalSec=60
StartLimitBurst=20

[Service]
User=$GLIVE_USER
Group=$GLIVE_USER
Environment=HOME=$GLIVE_DATA
WorkingDirectory=$GLIVE_DATA
ExecStartPre=+$GLIVE_HELPER vorstart
ExecStart=$GLIVE_DIR/owncast -webserverip=127.0.0.1 -webserverport=$GLIVE_PORT
# nach dem Ende bleibt kein Bild der Sendung liegen (data/tmp ist bewusst kein tmpfs)
ExecStopPost=-/bin/rm -f $GLIVE_DATA/data/tmp/thumbnail.jpg $GLIVE_DATA/data/tmp/preview.gif $GLIVE_DATA/data/thumbnail.jpg $GLIVE_DATA/data/preview.gif
Restart=always
RestartSec=10
TimeoutStopSec=15
# letzte Grenze: 13 h (längstes Fenster 12 h). Nur ein unbegrenztes Fenster hebt sie per Drop-in unter /run auf 7 Tage.
RuntimeMaxSec=13h
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$GLIVE_DATA
BindReadOnlyPaths=-$GLIVE_DIR/static:$GLIVE_DATA/static
TemporaryFileSystem=$GLIVE_DATA/data/hls:size=$GLIVE_HLS_TMPFS,mode=0700,uid=$uid,gid=$gid
PrivateTmp=true
PrivateDevices=true
ProtectProc=invisible
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictSUIDSGID=true
RestrictNamespaces=true
RestrictRealtime=true
LockPersonality=true
RemoveIPC=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
IPAddressDeny=any
IPAddressAllow=localhost
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
MemoryMax=2G
CPUQuota=300%
CPUWeight=50
Nice=5
TasksMax=256
LimitNOFILE=8192

[Install]
WantedBy=multi-user.target
EOF
}
glive_timer_units() {
    cat > "$GLIVE_UNIT_DIR/$GLIVE_UNIT-wache.service" <<EOF
# erzeugt von ghostnode-root.sh – GhostLive-Wächter (Sendefenster, Bitrate, Not-Stopp)
[Unit]
Description=GhostLive-Wächter

[Service]
Type=oneshot
ExecStart=$GLIVE_HELPER wache
TimeoutStartSec=120
EOF
    cat > "$GLIVE_UNIT_DIR/$GLIVE_UNIT-wache.timer" <<EOF
# erzeugt von ghostnode-root.sh – alle 30 s
[Unit]
Description=GhostLive-Wächter (alle 30 s)

[Timer]
OnBootSec=1min
OnUnitInactiveSec=30s
AccuracySec=5s
Unit=$GLIVE_UNIT-wache.service

[Install]
WantedBy=timers.target
EOF
    cat > "$GLIVE_UNIT_DIR/$GLIVE_UNIT-totmann.service" <<EOF
# erzeugt von ghostnode-root.sh – GhostLive-Ausfallschutz (greift, wenn der Wächter ausfällt)
[Unit]
Description=GhostLive-Ausfallschutz

[Service]
Type=oneshot
ExecStart=$GLIVE_TOTMANN
TimeoutStartSec=60
EOF
    cat > "$GLIVE_UNIT_DIR/$GLIVE_UNIT-totmann.timer" <<EOF
# erzeugt von ghostnode-root.sh – jede Minute (systemd-Zeitgeber sind monoton)
[Unit]
Description=GhostLive-Ausfallschutz (jede Minute)

[Timer]
OnBootSec=2min
OnUnitInactiveSec=60s
AccuracySec=5s
Unit=$GLIVE_UNIT-totmann.service

[Install]
WantedBy=timers.target
EOF
}

# ---- Versionswechsel mit Rückweg (Programm + Datenstand gemeinsam, wie GhostCode)
glive_offen() { cat "$GLIVE_WECHSEL" 2>/dev/null || true; }
glive_snapshot() {
    systemctl stop "$GLIVE_UNIT" 2>/dev/null || return 1
    glive_as rm -rf "${GLIVE_DATA:?}/vorher" "${GLIVE_DATA:?}/vorher.neu"
    glive_as cp -a "$GLIVE_DATA/data" "$GLIVE_DATA/vorher.neu" && glive_as mv "$GLIVE_DATA/vorher.neu" "$GLIVE_DATA/vorher"
}
glive_back() {   # glive_back ALTE-VERSION
    [ -n "$1" ] && [ -x "$GLIVE_DIR/owncast-$1/owncast" ] && glive_as test -d "$GLIVE_DATA/vorher" || return 1
    systemctl stop "$GLIVE_UNIT" 2>/dev/null || return 1
    glive_link "$1" || return 1
    glive_as rm -rf "${GLIVE_DATA:?}/kaputt"
    if glive_as test -d "$GLIVE_DATA/data"; then glive_as mv "$GLIVE_DATA/data" "$GLIVE_DATA/kaputt" || return 1; fi
    glive_as mv "$GLIVE_DATA/vorher" "$GLIVE_DATA/data" || return 1
    rm -f "${GLIVE_WECHSEL:?}"
    glive_as rm -rf "${GLIVE_DATA:?}/kaputt"
    glive_off && return 0
    systemctl restart "$GLIVE_UNIT" || true
    glive_wait
}
glive_recover() {   # unterbrochener Versionswechsel: läuft die neue Version, ist er fertig – sonst zurück
    local old cur
    old=$(glive_offen); cur=$(glive_current)
    [ -n "$old" ] || { glive_as rm -rf "${GLIVE_DATA:?}/kaputt"; return 0; }
    [[ "$old" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$ ]] || die "GhostLive: $GLIVE_WECHSEL ist beschädigt – nichts geändert."
    if [ "$cur" != "$old" ] && ! glive_off && glive_health; then
        rm -f "${GLIVE_WECHSEL:?}"; glive_as rm -rf "${GLIVE_DATA:?}/vorher" "${GLIVE_DATA:?}/kaputt"
        ok "GhostLive: der unterbrochene Versionswechsel ist abgeschlossen ($cur läuft)"
    elif glive_as test -d "$GLIVE_DATA/vorher"; then
        warn "GhostLive: ein Versionswechsel wurde unterbrochen – zurück auf $old."
        glive_back "$old" || die "GhostLive: Rückweg auf $old gescheitert – Sicherung: $GLIVE_DATA/vorher (journalctl -u $GLIVE_UNIT)"
    else
        [ -x "$GLIVE_DIR/owncast-$old/owncast" ] || die "GhostLive: Programm $old fehlt – nichts geändert."
        glive_link "$old" || die "GhostLive: Rückweg auf $old gescheitert."
        rm -f "${GLIVE_WECHSEL:?}"; glive_as rm -rf "${GLIVE_DATA:?}/kaputt"
    fi
}
glive_prune() {   # nur die laufende und die vorige Version behalten
    local d keep
    keep=" owncast-$(glive_current) owncast-$1 "
    for d in "$GLIVE_DIR"/owncast-[0-9]*; do
        [ -d "$d" ] && [ ! -L "$d" ] && [[ "$keep" != *" ${d##*/} "* ]] && rm -rf "${d:?}"
    done
    return 0
}

# ---- nginx: HLS öffentlich, RTMPS über stream
glive_nginx_proxy() {
    echo "        if (!-f $GLIVE_RUN/offen) { return 404; }"   # ohne Sendefenster nichts
    echo "        limit_except GET { deny all; }"
    echo "        proxy_pass http://127.0.0.1:$GLIVE_PORT\$uri;"   # nur der bereinigte Pfad, keine Anfrage-Parameter
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_hide_header Set-Cookie;"
    echo "        proxy_hide_header Access-Control-Allow-Origin;"
    # Wiedergabelisten nie zwischenspeichern: sie sind ohnehin „no-cache“, und die Sperre ließe gleichzeitige Abrufe in
    # 0,5-s-Schritten warten (gemessen mit 80 Abspielern: 99 % unter 1,5 s mit, unter 0,1 s ohne)
    [ "${1:-}" != liste ] || return 0
    echo "        proxy_cache gnglive_mem;"
    echo "        proxy_cache_key \$uri;"
    echo "        proxy_cache_lock on;"
}
glive_nginx_stueck() { echo "        limit_req zone=gnglive_stueck burst=40 nodelay;"; }
glive_nginx_netz() {   # Schlüssel der Grenzen: IPv4 je Adresse, IPv6 je /64 (nginx schreibt Adressen mit „::“ verkürzt)
    local h='[0-9a-fA-F]{1,4}'
    cat <<EOF
map \$remote_addr \$gnglive_netz {
    default \$remote_addr;
    "~^::ffff:(?<gn4>[0-9.]+)\$" \$gn4;
    "~^(?<gn64>$h:$h:$h:$h):" \$gn64;
    "~^(?<gna>$h:$h:$h)::" \$gna:0;
    "~^(?<gnb>$h:$h)::(?<gnc>$h):$h:$h:$h:$h\$" \$gnb:0:\$gnc;
    "~^(?<gnd>$h:$h)::" \$gnd:0:0;
    "~^(?<gne>$h)::(?<gnf>$h:$h):$h:$h:$h:$h\$" \$gne:0:\$gnf;
    "~^(?<gng>$h)::(?<gnh>$h):$h:$h:$h:$h\$" \$gng:0:0:\$gnh;
    "~^(?<gni>$h)::" \$gni:0:0:0;
    "~^::" 0:0:0:0;
}
EOF
}
glive_nginx_conf() {   # glive_nginx_conf HOST TLS(0|1) → vhost; ohne Zertifikat nur ACME + 503
    local host=$1 v6='' cert="$GLIVE_LE_LIVE/$1" hsts
    [ -s /proc/net/if_inet6 ] && v6=1
    hsts="max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')"
    echo "# erzeugt von ghostnode-root.sh – 🔴 GhostLive für $host (nicht von Hand ändern, „ghostnode ghostlive update“ schreibt neu)"
    if [ "$2" = 1 ]; then
        # Zonen im Haupt-nginx: Schlüssel, Pfad oder Größe geändert = neuer Name – sonst übernimmt nginx beim Neuladen
        # still GAR NICHTS mehr, auch nicht für die Webseite
        glive_nginx_netz
        echo "limit_conn_zone \$gnglive_netz zone=gnglive_netzip:2m;"
        echo "limit_conn_zone \$server_name zone=gnglive_all:1m;"
        # Abrufe je Sekunde: je Adresse(nbereich) Listen und Stücke getrennt, dazu eine Gesamtgrenze für Listen (sie erreichen Owncast)
        echo "limit_req_zone \$gnglive_netz zone=gnglive_liste:2m rate=20r/s;"
        echo "limit_req_zone \$gnglive_netz zone=gnglive_stueck:2m rate=6r/s;"
        echo "limit_req_zone \$server_name zone=gnglive_listen:1m rate=400r/s;"
        echo "proxy_cache_path $GLIVE_CACHE levels=1:2 keys_zone=gnglive_mem:2m max_size=128m inactive=1m use_temp_path=off;"
    fi
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    location /.well-known/acme-challenge/ { root $GLIVE_ACME; }"
    if [ "$2" = 1 ]; then glive_nginx_start; echo "    location / { return 404; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$2" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"$hsts\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy no-referrer always;"
    echo "    add_header Access-Control-Allow-Origin \"*\" always;"   # Player auf der Webseite (andere Adresse); Video ist ohnehin öffentlich, ohne Cookies
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$GLIVE_NAME.error.log crit;"
    echo "    client_max_body_size 1k;"
    echo "    limit_conn gnglive_netzip 24;"  # HTTP/2 zählt jede laufende Anfrage; 10 Personen hinter einer Adresse (die Menge begrenzt limit_req)
    echo "    limit_conn gnglive_all 1200;"   # weit über 80 Zuschauenden: einzelne blockierende Adressen sperren niemanden aus
    echo "    send_timeout 10s;"             # wer nichts abnimmt, gibt seine Verbindung wieder frei
    echo "    limit_conn_status 429;"
    echo "    limit_req_status 429;"
    echo "    limit_rate 3m;"                 # je Abruf: ein 2-s-Stück bei 8 Mbit/s in unter 1 s
    echo "    location ~ \"^/hls/([0-9]/)?[A-Za-z0-9_-]{1,80}\\.ts\$\" {"; glive_nginx_stueck; glive_nginx_proxy; echo "    }"
    echo "    location ~ \"^/hls/([0-9]/)?[A-Za-z0-9_-]{1,80}\\.m3u8\$\" {"
    echo "        limit_req zone=gnglive_liste burst=60 nodelay;"
    echo "        limit_req zone=gnglive_listen burst=200 nodelay;"
    glive_nginx_proxy liste; echo "    }"
    echo "    location = /thumbnail.jpg {"; glive_nginx_stueck; glive_nginx_proxy; echo "    }"
    glive_nginx_start
    echo "    location / { return 404; }"
    echo "}"
}
glive_nginx_start() {   # nur genau die Startadresse: zur Seite mit dem Player (Ziel aus der Server-Einstellung, nie aus dem Host-Kopf, ohne Parameter)
    [[ ! "${DOMAIN:-}" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]] || echo "    location = / { return 302 https://$DOMAIN/live.php; }"
}
glive_verbindungen() {   # so viele Verbindungen nimmt der Haupt-nginx zusammen an (nur lesen); nichts erkannt → keine Ausgabe
    local c=${GLIVE_NGINX_CONF:-/etc/nginx/nginx.conf} n v
    [ -r "$c" ] || return 0
    n=$(sed -nE 's/^[[:space:]]*worker_processes[[:space:]]+([0-9]+|auto);.*/\1/p' "$c" | tail -n 1); v=$(sed -nE 's/^[[:space:]]*worker_connections[[:space:]]+([0-9]+);.*/\1/p' "$c" | tail -n 1)
    [ "$n" != auto ] || n=$(nproc 2>/dev/null || echo 1)
    echo $((${n:-1} * ${v:-512}))
}
glive_nginx_reload() { svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null; }
glive_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen → 0 ok
    local host=$1 f="$GLIVE_NGINX_DIR/sites-available/$GLIVE_NAME.conf" l="$GLIVE_NGINX_DIR/sites-enabled/$GLIVE_NAME.conf" bak='' tls=0 why
    command -v nginx >/dev/null || { warn "GhostLive: nginx fehlt – zuerst: ghostnode install"; return 1; }
    [ -s "$GLIVE_LE_LIVE/$host/fullchain.pem" ] && [ -s "$GLIVE_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$GLIVE_NGINX_DIR/sites-available" "$GLIVE_NGINX_DIR/sites-enabled" "$GLIVE_ACME" "$GLIVE_CACHE" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    glive_nginx_conf "$host" "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "${l:?}" "${f:?}"; fi
        warn "GhostLive: nginx-Konfiguration fehlerhaft – zurückgenommen: $why"; return 1
    fi
    [ -z "$bak" ] || rm -f "${bak:?}"
    glive_nginx_reload || { warn "GhostLive: nginx ließ sich nicht neu laden."; return 1; }
    [ "$tls" = 1 ] && ok "nginx: https://$host/ → nur HLS und Vorschaubild, nur bei offenem Sendefenster" || warn "nginx: $host noch ohne Zertifikat – nur 503 (DNS prüfen, dann: ghostnode ghostlive update)"
}
glive_old_stream_file() { printf '%s' "$GLIVE_NGINX_DIR/modules-enabled/zz-$GLIVE_NAME-stream.conf"; }   # früherer Stand: Block im Haupt-nginx
glive_old_stream_cleanup() {   # alte Datei weg und Haupt-nginx neu laden bzw. wieder starten
    local f; f=$(glive_old_stream_file)
    [ -e "$f" ] || return 0
    rm -f "${f:?}"
    if nginx -t >/dev/null 2>&1; then glive_nginx_reload || warn "GhostLive: nginx ließ sich nicht neu laden – nginx -t"; fi
    ok "alten RTMPS-Block aus dem Haupt-nginx entfernt"
}
glive_rtmps_on() { [ -f "$GLIVE_UNIT_DIR/$GLIVE_RTMPS_UNIT.service" ] && [ -f "$GLIVE_RTMPS_CONF" ]; }
glive_rtmps_holder() {   # wer lauscht wirklich auf dem RTMPS-Port: „eigen“ | „frei“ | Name des fremden Programms
    local lines pid other
    lines=$(ss -ltnpH "( sport = :$GLIVE_RTMPS_PORT )" 2>/dev/null || true)
    [ -n "$lines" ] || { printf 'frei'; return 0; }
    pid=$(systemctl show -p MainPID --value "$GLIVE_RTMPS_UNIT" 2>/dev/null || true)
    if [[ "$pid" =~ ^[1-9][0-9]*$ ]]; then other=$(grep -v "pid=$pid," <<<"$lines" || true); else other=$lines; fi
    [ -n "$other" ] || { printf 'eigen'; return 0; }
    other=$(sed -n 's/.*users:(("\([^"]*\)".*/\1/p' <<<"$other" | head -n 1 || true)
    printf '%s' "${other:-unbekannt}"
}
glive_modules_dir() { local d; d=$(nginx -V 2>&1 | grep -o -- '--modules-path=[^ ]*' | head -n 1 || true); d=${d#--modules-path=}; printf '%s' "${GLIVE_MODULES_DIR:-${d:-/usr/lib/nginx/modules}}"; }
glive_rtmps_conf() {   # glive_rtmps_conf HOST → vollständige, eigene nginx-Konfiguration (nur stream)
    local cert="$GLIVE_LE_LIVE/$1" v6=''
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – 🔴 GhostLive RTMPS für $1: eigener nginx-Prozess ($GLIVE_RTMPS_UNIT), nicht Teil des Haupt-nginx"
    if nginx -V 2>&1 | grep -- '--with-stream=dynamic' >/dev/null; then echo "load_module $(glive_modules_dir)/ngx_stream_module.so;"; fi
    echo "user www-data;"
    echo "worker_processes 1;"
    echo "pid $GLIVE_RTMPS_RUN/nginx.pid;"
    echo "error_log stderr crit;"
    echo "events { worker_connections 512; }"
    echo "stream {"
    echo "    limit_conn_zone \$binary_remote_addr zone=gnglive_rtmps:1m;"
    echo "    server {"
    echo "        listen $GLIVE_RTMPS_PORT ssl;"; [ -n "$v6" ] && echo "        listen [::]:$GLIVE_RTMPS_PORT ssl;"
    echo "        ssl_certificate $cert/fullchain.pem;"; echo "        ssl_certificate_key $cert/privkey.pem;"
    echo "        ssl_protocols TLSv1.2 TLSv1.3;"
    echo "        limit_conn gnglive_rtmps 3;"
    echo "        proxy_upload_rate $GLIVE_UPLOAD_RATE;"
    echo "        proxy_connect_timeout 5s;"
    echo "        proxy_timeout 30s;"
    echo "        proxy_pass 127.0.0.1:$GLIVE_RTMP_PORT;"
    echo "    }"
    echo "}"
}
glive_rtmps_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostLive RTMPS (eigener nginx nur für Port $GLIVE_RTMPS_PORT)
[Unit]
Description=GhostLive RTMPS-Eingang (eigener nginx)
After=network-online.target
Wants=network-online.target
ConditionPathExists=!$GLIVE_AUS
StartLimitIntervalSec=300
StartLimitBurst=5

[Service]
Type=simple
RuntimeDirectory=$GLIVE_RTMPS_UNIT
ExecStartPre=$GLIVE_NGINX_BIN -t -q -c $GLIVE_RTMPS_CONF
ExecStart=$GLIVE_NGINX_BIN -c $GLIVE_RTMPS_CONF -g "daemon off;"
ExecReload=/bin/kill -HUP \$MAINPID
Restart=on-failure
RestartSec=10
TimeoutStopSec=10
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictSUIDSGID=true
RestrictNamespaces=true
RestrictRealtime=true
LockPersonality=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=CAP_SETUID CAP_SETGID CAP_KILL
MemoryMax=128M
TasksMax=16
LimitNOFILE=1024

[Install]
WantedBy=multi-user.target
EOF
}
glive_le_hook_text() {   # glive_le_hook_text HOST – nach der Verlängerung nur die eigene Unit neu laden
    printf '#!/bin/sh\n# erzeugt von ghostnode-root.sh – GhostLive RTMPS nach Verlängerung des Zertifikats neu laden\n[ "$RENEWED_LINEAGE" = "%s" ] || exit 0\n(systemctl try-reload-or-restart %s.service || true) >/dev/null 2>&1\nexit 0\n' "$GLIVE_LE_LIVE/$1" "$GLIVE_RTMPS_UNIT"
}
glive_stream_module() {   # Paket libnginx-mod-stream nur, wenn nginx das Modul getrennt lädt – nie nginx dabei hochziehen/ersetzen
    local v sim
    v=$(nginx -V 2>&1)
    grep -- '--with-stream_ssl_module' <<<"$v" >/dev/null || { warn "GhostLive: dieses nginx kann kein RTMPS (stream_ssl fehlt)."; return 1; }
    grep -- '--with-stream=dynamic' <<<"$v" >/dev/null || return 0
    [ -f "$(glive_modules_dir)/ngx_stream_module.so" ] && return 0
    sim=$(apt-get install -s libnginx-mod-stream 2>/dev/null) || { warn "GhostLive: Paket libnginx-mod-stream nicht verfügbar."; return 1; }
    if grep -qE '^(Remv |Inst [^ ]+ \[)' <<<"$sim"; then
        warn "GhostLive: libnginx-mod-stream würde nginx selbst verändern – zuerst „ghostnode update server“, dann „ghostnode ghostlive update“."; return 1
    fi
    install_quiet libnginx-mod-stream || { warn "GhostLive: libnginx-mod-stream ließ sich nicht installieren."; return 1; }
    [ -f "$(glive_modules_dir)/ngx_stream_module.so" ] || { warn "GhostLive: stream-Modul nicht gefunden."; return 1; }
}
glive_ufw() {   # glive_ufw an|aus – nur 1936; 1935 wird nie geöffnet
    command -v ufw >/dev/null 2>&1 || return 0
    if [ "$1" = an ]; then ufw allow "$GLIVE_RTMPS_PORT/tcp" comment 'GhostLive RTMPS' >/dev/null 2>&1 || warn "ufw: Port $GLIVE_RTMPS_PORT nicht freigegeben – ufw allow $GLIVE_RTMPS_PORT/tcp"
    else ufw delete allow "$GLIVE_RTMPS_PORT/tcp" >/dev/null 2>&1 || true; fi
}
glive_rtmps_remove() {   # Unit, Konfiguration, Hook und Firewall-Regel weg – nur, wenn GhostLive sie angelegt hat
    [ -e "$GLIVE_UNIT_DIR/$GLIVE_RTMPS_UNIT.service" ] || [ -e "$GLIVE_RTMPS_CONF" ] || return 0
    systemctl disable --now "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
    glive_ufw aus
    rm -f "${GLIVE_UNIT_DIR:?}/${GLIVE_RTMPS_UNIT:?}.service" "${GLIVE_RTMPS_CONF:?}" "${GLIVE_LE_HOOK:?}"
    systemctl daemon-reload 2>/dev/null || true
}
glive_rtmps_wait() { local i; for i in 1 2 3 4 5; do [ "$(glive_rtmps_holder)" = eigen ] && return 0; [ "$i" = 5 ] || sleep 1; done; return 1; }
glive_rtmps_apply() {   # glive_rtmps_apply HOST → 0 ok; fasst das Haupt-nginx nie an
    local host=$1 who tmp unit changed=0 neu_unit=0 why
    if [ ! -s "$GLIVE_LE_LIVE/$host/fullchain.pem" ] || [ ! -s "$GLIVE_LE_LIVE/$host/privkey.pem" ]; then
        glive_rtmps_remove; warn "GhostLive: RTMPS erst mit Zertifikat – ghostnode ghostlive update"; return 1
    fi
    who=$(glive_rtmps_holder)
    if [ "$who" != eigen ] && [ "$who" != frei ]; then
        glive_rtmps_remove; warn "GhostLive: Port $GLIVE_RTMPS_PORT ist von „$who“ belegt – RTMPS nicht eingerichtet (Webseite unberührt)."; return 1
    fi
    glive_stream_module || return 1
    install -d -m 0755 "$GLIVE_RTMPS_RUN"
    tmp=$(mktemp "$GLIVE_RTMPS_CONF.XXXXXX") || { warn "GhostLive: RTMPS-Konfiguration nicht schreibbar."; return 1; }
    glive_rtmps_conf "$host" > "$tmp"; chmod 644 "$tmp"
    if ! nginx -t -q -c "$tmp" >/dev/null 2>&1; then
        why=$(nginx -t -c "$tmp" 2>&1 | tail -2 | tr '\n' ' ' | cut -c1-200 || true)
        rm -f "${tmp:?}"; warn "GhostLive: RTMPS-Konfiguration fehlerhaft – nichts geändert: $why"; return 1
    fi
    unit=$(glive_rtmps_unit_text)
    cmp -s "$tmp" "$GLIVE_RTMPS_CONF" || changed=1
    [ "$unit" = "$(cat "$GLIVE_UNIT_DIR/$GLIVE_RTMPS_UNIT.service" 2>/dev/null || true)" ] || { changed=1; neu_unit=1; }
    mv -f "$tmp" "$GLIVE_RTMPS_CONF"
    printf '%s\n' "$unit" > "$GLIVE_UNIT_DIR/$GLIVE_RTMPS_UNIT.service"; chmod 644 "$GLIVE_UNIT_DIR/$GLIVE_RTMPS_UNIT.service"
    install -d -m 0755 "$(dirname "$GLIVE_LE_HOOK")"
    glive_le_hook_text "$host" > "$GLIVE_LE_HOOK"; chmod 755 "$GLIVE_LE_HOOK"
    systemctl daemon-reload
    if glive_off; then systemctl disable --now "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true; return 0; fi
    systemctl enable "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || warn "GhostLive: Autostart RTMPS nicht eingeschaltet – systemctl enable $GLIVE_RTMPS_UNIT"
    # Eine laufende Sendung nie abreißen: bei offenem Fenster und lauschender Unit nur neu laden (die alte Verbindung läuft weiter);
    # hat sich die Unit selbst geändert, holt der Wächter den Neustart nach dem Fensterende nach
    if [ "$who" = eigen ] && glive_window_open; then
        if [ "$neu_unit" = 1 ]; then
            install -d -m 0755 "$GLIVE_RUN"; : > "$GLIVE_RUN/rtmps-neustart"
            warn "GhostLive: Sendefenster offen – der geänderte RTMPS-Dienst wird nach dem Ende des Fensters neu gestartet."
        elif [ "$changed" = 1 ]; then
            systemctl reload "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || warn "GhostLive: RTMPS ließ sich nicht neu laden – die neue Konfiguration gilt ab dem nächsten Neustart."
        fi
    elif [ "$changed" = 1 ] || [ "$who" != eigen ]; then
        systemctl reset-failed "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
        systemctl restart "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
        rm -f "${GLIVE_RUN:?}/rtmps-neustart"
    fi
    if ! glive_rtmps_wait; then
        who=$(glive_rtmps_holder)
        glive_rtmps_remove; warn "GhostLive: RTMPS-Dienst lauscht nicht auf $GLIVE_RTMPS_PORT (Port: $who) – zurückgenommen (journalctl -u $GLIVE_RTMPS_UNIT)."; return 1
    fi
    glive_ufw an
    ok "RTMPS auf Port $GLIVE_RTMPS_PORT (eigener Dienst $GLIVE_RTMPS_UNIT) → Owncast (nur 127.0.0.1)"
}
glive_cert() {
    local host=$1 out
    [ -s "$GLIVE_LE_LIVE/$host/fullchain.pem" ] && [ -s "$GLIVE_LE_LIVE/$host/privkey.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode ghostlive update"; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host."; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    out=$(certbot certonly --webroot -w "$GLIVE_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode ghostlive update"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
glive_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): nur Datenbank mit Einstellungen, keine Videostücke
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup: GhostLive (Einstellungen ohne Stream-Schlüssel; ghostlive.env liegt in den Einstellungen)
if [ -f $GLIVE_DATA/data/owncast.db ]; then
    runuser -u $GLIVE_USER -- python3 -I -c 'import shutil, sqlite3, sys, tempfile
with tempfile.TemporaryDirectory(prefix=".sicherung-", dir=sys.argv[2]) as t:
    s = sqlite3.connect("file:" + sys.argv[1] + "?mode=ro", uri=True); d = sqlite3.connect(t + "/db"); s.backup(d); s.close()
    d.execute("PRAGMA journal_mode=DELETE"); d.execute("PRAGMA secure_delete=ON")
    d.execute("DELETE FROM datastore WHERE key = ?", ("stream_keys",)); d.commit(); d.execute("VACUUM"); d.close()
    with open(t + "/db", "rb") as f: shutil.copyfileobj(f, sys.stdout.buffer)' $GLIVE_DATA/data/owncast.db $GLIVE_DATA > "\$W/ghostlive.db" && [ -s "\$W/ghostlive.db" ] && chmod 600 "\$W/ghostlive.db" \\
        || { echo "GhostLive-Backup fehlgeschlagen" >&2; GHOSTLIVE_BACKUP_FEHLER=1; }
fi
EOF
}
glive_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    [ "${FRONT:-nginx}" = nginx ] || die "GhostLive braucht nginx vorne (mit Apache vorne kein RTMPS)."
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostLive braucht systemd."
    glive_arch >/dev/null || die "GhostLive gibt es nur für amd64/arm64."
    local free; free=$(df -Pk "${GLIVE_FREE_DIR:-/var/lib}" 2>/dev/null | awk 'NR==2 {print $4}')
    [[ "$free" =~ ^[0-9]+$ ]] && [ "$free" -ge "$GLIVE_MIN_FREE_KB" ] \
        || die "Zu wenig freier Platz für GhostLive: mindestens $((GLIVE_MIN_FREE_KB / 1048576)) GB nötig – nichts geändert."
}
glive_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar
    local host pw cur target switch='' unit_alt='' keep=0 neu=0
    host=$(glive_host) || return 1
    step "🔴 GhostLive – $host"
    glive_preflight
    glive_old_stream_cleanup
    if ! glive_installed; then need_port "$GLIVE_PORT" owncast; need_port "$GLIVE_RTMP_PORT" owncast; fi   # 1936 prüft der RTMPS-Schritt selbst
    command -v ffmpeg >/dev/null || install_quiet ffmpeg || die "ffmpeg fehlt und ließ sich nicht installieren – nichts geändert."
    svc_user "$GLIVE_USER"
    glive_recover
    cur=$(glive_current); target=$GLIVE_VERSION
    if [ -n "$cur" ] && [ "$cur" != "$target" ] && dpkg --compare-versions "$cur" gt "$target"; then
        warn "GhostLive: installiert ist $cur, festgelegt $target – keine Rückstufung."; target=$cur
    fi
    if glive_off && [ -n "$cur" ] && [ "$cur" != "$target" ]; then   # ohne laufenden Dienst ließe sich die neue Version nicht prüfen
        warn "GhostLive: per Not-Stopp aus – kein Versionswechsel (bleibt $cur). Nach „ghostnode ghostlive start“: ghostnode ghostlive update"; target=$cur
    fi
    # laufende Sendung nie durch ein Update abreißen
    if glive_window_open && systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null; then
        keep=1
        if [ -n "$cur" ] && [ "$cur" != "$target" ]; then warn "GhostLive: Sendefenster offen – Versionswechsel auf $target beim nächsten Lauf (oder: ghostnode ghostlive senden aus)."; target=$cur; fi
    fi
    glive_download "$target"
    install -d -m 0700 "$GLIVE_DATA" "$GLIVE_DATA/data" "$GLIVE_DATA/data/hls"
    chown "$GLIVE_USER:$GLIVE_USER" "$GLIVE_DATA" "$GLIVE_DATA/data" "$GLIVE_DATA/data/hls" 2>/dev/null || true
    glive_as test -x "$GLIVE_DIR/owncast-$target/owncast" \
        || die "GhostLive: Benutzer $GLIVE_USER darf $GLIVE_DIR/owncast-$target/owncast nicht ausführen – Rechte der Ordner darüber prüfen (chmod 755 $(dirname "$GLIVE_DIR")), dann erneut."
    pw=$(glive_env_val GLIVE_ADMIN_PASSWORD); [ -n "$pw" ] || { pw=$(rand 40); neu=1; }
    install -d -m 0755 "$(dirname "$GLIVE_HELPER")" "$GLIVE_RUN"
    ( umask 077; glive_helper_text > "$GLIVE_HELPER.neu" ) && chmod 700 "$GLIVE_HELPER.neu" && mv -f "$GLIVE_HELPER.neu" "$GLIVE_HELPER" || die "GhostLive: Wächter nicht schreibbar."
    install -d -m 0755 "$(dirname "$GLIVE_TOTMANN")"
    glive_totmann_text > "$GLIVE_TOTMANN.neu" && chmod 700 "$GLIVE_TOTMANN.neu" && mv -f "$GLIVE_TOTMANN.neu" "$GLIVE_TOTMANN" || die "GhostLive: Ausfallschutz nicht schreibbar."
    [ -f "$GLIVE_UNIT_DIR/$GLIVE_UNIT.service" ] && unit_alt=$(cat "$GLIVE_UNIT_DIR/$GLIVE_UNIT.service")
    [ -n "$cur" ] && [ "$cur" != "$target" ] && glive_as test -f "$GLIVE_DATA/data/owncast.db" && switch=$cur
    if [ -n "$switch" ]; then
        glive_snapshot || { glive_off || systemctl restart "$GLIVE_UNIT" || true; die "GhostLive: Sicherung vor dem Versionswechsel nicht möglich – alte Version $switch bleibt."; }
        printf '%s\n' "$switch" > "$GLIVE_WECHSEL" || die "GhostLive: Vermerk zum Versionswechsel nicht schreibbar."
    fi
    glive_link "$target" || die "GhostLive: Verweis auf $target ließ sich nicht setzen."
    glive_offline_clip || warn "GhostLive: Ordner für den Offline-Clip nicht angelegt."
    glive_as mkdir -p "$GLIVE_DATA/static" || true   # Einhängepunkt legt der Dienst-Benutzer an (root fasst seinen Ordner nicht an)
    glive_env_write "$host" "$pw"
    if [ "$neu" = 1 ] || ! glive_seeded; then   # auch bei verlorenem Zugang (ghostlive.env neu): die Datenbank passt dann nicht mehr
        systemctl stop "$GLIVE_UNIT" >/dev/null 2>&1 || true
        keep=0; glive_first_setup
    fi
    glive_unit_text > "$GLIVE_UNIT_DIR/$GLIVE_UNIT.service"; chmod 644 "$GLIVE_UNIT_DIR/$GLIVE_UNIT.service"
    glive_timer_units
    systemctl daemon-reload
    # sofort, noch vor jedem Neustart. Stempel vorher: ein laufendes Fenster (früher ohne Lebenszeichen) darf beim Umstellen nicht fallen
    glive_stempel puls
    systemctl enable --now "$GLIVE_UNIT-totmann.timer" >/dev/null 2>&1 || warn "GhostLive: Ausfallschutz nicht eingeschaltet – systemctl status $GLIVE_UNIT-totmann.timer"
    if glive_off; then
        systemctl disable --now "$GLIVE_UNIT" >/dev/null 2>&1 || true
        warn "GhostLive ist per Not-Stopp aus und bleibt aus – wieder an: ghostnode ghostlive start"
    else
        systemctl enable "$GLIVE_UNIT" >/dev/null 2>&1 || warn "GhostLive: Autostart nicht eingeschaltet – systemctl enable $GLIVE_UNIT"
        if [ "$keep" = 1 ]; then
            [ "$unit_alt" = "$(cat "$GLIVE_UNIT_DIR/$GLIVE_UNIT.service")" ] || warn "GhostLive: Sendefenster offen – geänderter Dienst gilt nach dem nächsten Neustart."
        else
            systemctl restart "$GLIVE_UNIT" || true
        fi
        if ! glive_wait; then
            [ -n "$switch" ] && glive_back "$switch" && die "GhostLive: Owncast $target startet nicht – Programm und Datenstand zurück auf $switch (journalctl -u $GLIVE_UNIT)."
            die "GhostLive antwortet nicht auf 127.0.0.1:$GLIVE_PORT – journalctl -u $GLIVE_UNIT"
        fi
        if [ "$(glive_api GET /api/admin/status)" = 401 ]; then   # Datenbank passt nicht zum Zugang (z. B. aus einem alten Backup)
            systemctl stop "$GLIVE_UNIT" >/dev/null 2>&1 || true
            glive_first_setup
            systemctl restart "$GLIVE_UNIT" || true
            glive_wait || die "GhostLive antwortet nicht auf 127.0.0.1:$GLIVE_PORT – journalctl -u $GLIVE_UNIT"
        fi
        glive_settings || warn "GhostLive: Einstellungen nicht vollständig angewendet – ghostnode ghostlive update"
        if [ -n "$switch" ]; then rm -f "${GLIVE_WECHSEL:?}"; glive_as rm -rf "${GLIVE_DATA:?}/vorher"; glive_prune "$switch"; fi
        ok "Owncast $target läuft auf 127.0.0.1:$GLIVE_PORT (RTMP nur 127.0.0.1)"
    fi
    systemctl enable --now "$GLIVE_UNIT-wache.timer" >/dev/null 2>&1 || warn "GhostLive: Wächter nicht eingeschaltet – systemctl status $GLIVE_UNIT-wache.timer"
    install -d -m 0750 "$CONF_DIR/backup.d"
    glive_hook_text > "$GLIVE_HOOK"; chmod 640 "$GLIVE_HOOK"
    if dns_ok "$host"; then glive_cert "$host" || true
    else warn "GhostLive: $host zeigt (noch) nicht auf diesen Server – DNS-Eintrag anlegen, dann: ghostnode ghostlive update"; fi
    glive_nginx "$host" || return 1
    # der alte Ordner erst, wenn nginx die neue Konfiguration wirklich hat
    [ "${NGINX_RELOAD_OK:-1}" != 1 ] || [ "$(basename "$GLIVE_CACHE_ALT")" != ghostnode-ghostlive ] || rm -rf "${GLIVE_CACHE_ALT:?}"
    glive_rtmps_apply "$host" || true
    echo "  Weiter: ghostnode ghostlive senden an → in OBS Server rtmps://$host:$GLIVE_RTMPS_PORT/live und den gezeigten Schlüssel eintragen"
}

# ---- Senden, Not-Stopp
glive_has_tty() { [ -t 0 ] && { : > "$GLIVE_TTY"; } 2>/dev/null; }
glive_bis_text() { if [ "$1" = unbegrenzt ]; then printf 'unbegrenzt'; else printf 'bis %s' "$(date -d "@$1" '+%d.%m. %H:%M')"; fi; }
glive_senden_aus() {   # sofort schließen; „geschlossen“ erst melden, wenn kein anderer Lauf mehr öffnen kann (Sperre) und danach nochmals zu ist
    local erst=0
    glive_zu_merke || true
    rm -f "${GLIVE_RUN:?}/web/soll"   # ein noch nicht bearbeiteter Wunsch „auf“ ist damit hinfällig
    glive_zu || erst=1
    if ! glive_sperren "$GLIVE_AUS_WARTEN"; then
        fail "Sendefenster noch nicht sicher geschlossen: ein anderer Lauf arbeitet. Bitte gleich noch einmal „senden aus“ – oder: ghostnode ghostlive stop"
        return 1
    fi
    glive_zu || { fail "Der Dienst ließ sich nicht neu starten – sofort: ghostnode ghostlive stop"; return 1; }
    [ "$erst" = 0 ] || warn "Der erste Neustart schlug fehl, der zweite ist gelungen."
    ok "Sendefenster geschlossen – Schlüssel ungültig, Sender getrennt, von außen 404"
}
glive_senden() {   # glive_senden [an [2|4|8|12|unbegrenzt] [obs|obs-klein|leistung|ausgeglichen|qualitaet] | aus]
    local host key until dauer=${2:-$GLIVE_DEFAULT_H} modus=${3:-obs} use="Aufruf: ghostnode ghostlive senden [an [2|4|8|12|unbegrenzt] [obs|obs-klein|leistung|ausgeglichen|qualitaet]|aus]"
    glive_installed || die "GhostLive ist nicht eingerichtet – zuerst: ghostnode ghostlive install"
    case "${1:-}" in
        '') if glive_window_open; then ok "Sendefenster offen ($(glive_bis_text "$(glive_until)"))"; else ok "Sendefenster zu – öffnen: ghostnode ghostlive senden an"; fi; return 0 ;;
        aus) [ -z "${2:-}" ] || die "$use"; glive_senden_aus; return $? ;;
        an) case "$dauer" in 2|4|8|12|unbegrenzt) ;; *) die "$use" ;; esac
            [[ " $GLIVE_MODI " == *" ${modus// /?} "* ]] || die "$use" ;;
        *) die "$use" ;;
    esac
    glive_has_tty || die "Der Schlüssel wird nur im Terminal gezeigt – bitte selbst in einer SSH-Sitzung ausführen."
    glive_off && die "GhostLive ist per Not-Stopp aus – zuerst: ghostnode ghostlive start"
    glive_lockdown && die "Lockdown ist an – kein Sendefenster."
    local stopp=0; glive_web_stopp || stopp=$?
    [ "$stopp" != 3 ] || die "Not-Stopp der Zentrale ist aktiv – aufheben können Besitzerin oder RootAdmin (Zentrale → GhostLive)."
    [ "$stopp" = 0 ] || die "Der Not-Stopp der Zentrale lässt sich nicht prüfen (Webseite/Datenbank erreichbar?) – kein Sendefenster."
    host=$(glive_host) || return 1
    glive_sperren 60 || die "GhostLive ist gerade beschäftigt – bitte gleich noch einmal."
    systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null || die "Der Dienst läuft nicht – ghostnode ghostlive status"
    glive_rtmps_on || die "RTMPS ist noch nicht eingerichtet (DNS/Zertifikat/Port) – ghostnode ghostlive update"
    if [ "$(glive_rtmps_holder)" != eigen ]; then   # einmal neu starten (z. B. Port war beim Hochfahren kurz belegt)
        systemctl reset-failed "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
        systemctl restart "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
        glive_rtmps_wait || die "RTMPS-Dienst lauscht nicht auf $GLIVE_RTMPS_PORT (Port: $(glive_rtmps_holder)) – ghostnode ghostlive status"
    fi
    glive_zu "$dauer" || die "Der Dienst ließ sich nicht neu starten – ghostnode ghostlive status"   # ein altes Fenster endet immer zuerst
    glive_wait || die "Der Dienst läuft nicht – ghostnode ghostlive status"
    glive_modus_setzen "$modus" || die "Bildqualität ließ sich nicht einstellen – ghostnode ghostlive status"
    local fest=0 GFEST_UID GFEST_AT GFEST_KEY
    if glive_fest_lesen; then   # fester Schlüssel eingerichtet: er gilt, angezeigt wird er nicht
        fest=1; key=''
        glive_fest_setzen root || die "Fester Schlüssel ließ sich nicht setzen – ghostnode ghostlive status"
    else
        key=$(rand 40)
        glive_key_set "$key" || { key=''; die "Schlüssel ließ sich nicht setzen – ghostnode ghostlive status"; }
    fi
    if [ "$dauer" = unbegrenzt ]; then until=unbegrenzt; else until=$(($(date +%s) + dauer * 3600)); fi
    glive_oeffnen "$until"
    {
        printf '\n  GhostLive – Sendefenster %s (wird nur dieses eine Mal gezeigt)\n' "$(glive_bis_text "$until")"
        printf '    Ohne Sender schließt es nach %s Minuten.\n' "$((GLIVE_LEER_MAX / 60))"
        if [ "$fest" = 1 ]; then printf '    OBS Server : rtmps://%s:%s/live\n    Stream-Key : dein fester Schlüssel (ghostnode ghostlive schluessel)\n' "$host" "$GLIVE_RTMPS_PORT"
        else printf '    OBS Server : rtmps://%s:%s/live\n    Stream-Key : %s\n' "$host" "$GLIVE_RTMPS_PORT" "$key"; fi
        printf '    Qualität   : %s\n' "$modus"
        printf '    OBS        : H.264 (kein HEVC/AV1) + AAC, Keyframe 2 s, CBR, höchstens %s kbit/s Video, 8 Bit 4:2:0\n' "$GLIVE_MAX_KBIT"
        printf '    Zuschauen  : https://%s/hls/stream.m3u8\n    Beenden    : ghostnode ghostlive senden aus\n\n' "$host"
    } > "$GLIVE_TTY"
    key=''
    glive_log "Sendefenster geöffnet ($(glive_bis_text "$until"))"
    ok "Sendefenster offen (Schlüssel nur im Terminal gezeigt)"
}
glive_schluessel() {   # glive_schluessel [status|neu|loeschen] – fester Stream-Schlüssel
    local was=${1:-status} a ja=0 GFEST_UID GFEST_AT GFEST_KEY
    [ "$was" != neu ] || glive_installed || die "GhostLive ist nicht eingerichtet – zuerst: ghostnode ghostlive install"
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    case "$was" in
        status)
            if glive_fest_lesen; then ok "Fester Schlüssel eingerichtet am $(date -d "@$GFEST_AT" '+%d.%m.%Y %H:%M')$([ -e "$GLIVE_RUN/fest-aktiv" ] && echo ' – gilt im offenen Fenster')"
            else ok "Kein fester Schlüssel – anlegen: ghostnode ghostlive schluessel neu"; fi ;;
        neu|loeschen)
            [ "$was" = loeschen ] || glive_has_tty || die "Der Schlüssel wird nur im Terminal gezeigt – bitte selbst in einer SSH-Sitzung ausführen."
            [ "$ja" = 1 ] || [ ! -e "$GLIVE_RUN/fest-aktiv" ] || die "Gerade ist ein Fenster mit dem festen Schlüssel offen (es wird geschlossen) – mit --ja bestätigen."
            if [ "$was" = loeschen ]; then
                local frei=1; glive_sperren 5 || frei=0   # Löschen geht immer
                glive_fest_weg; glive_fest_trennen; glive_log "Fester Schlüssel gelöscht"
                if [ "$frei" = 1 ]; then ok "Fester Schlüssel gelöscht"
                else warn "Fester Schlüssel gelöscht. Der Wächter arbeitet gerade – in einem offenen Fenster kann der alte Schlüssel noch bis zu 30 s gelten."; fi
                return 0
            fi
            glive_sperren 30 || die "GhostLive ist gerade beschäftigt – bitte gleich noch einmal."
            glive_fest_trennen
            glive_fest_neu 0 && glive_fest_lesen || die "Fester Schlüssel ließ sich nicht speichern."
            printf '\n  GhostLive – fester Stream-Schlüssel (wird nur dieses eine Mal gezeigt)\n    Stream-Key : %s\n    Er wirkt nur bei offenem Sendefenster (ghostnode ghostlive senden an).\n\n' "$GFEST_KEY" > "$GLIVE_TTY"
            GFEST_KEY=''
            glive_log "Fester Schlüssel erzeugt"; ok "Fester Schlüssel erzeugt (nur im Terminal gezeigt)" ;;
        *) die "Aufruf: ghostnode ghostlive schluessel [status|neu|loeschen]" ;;
    esac
}
glive_stop() {   # Not-Stopp: auch wenn etwas kaputt ist, am Ende ist alles zu
    step "🔴 GhostLive – Not-Stopp"
    install -d -m 0750 "$CONF_DIR"
    : > "$GLIVE_AUS" || die "Merkdatei $GLIVE_AUS nicht schreibbar – sofort: systemctl stop $GLIVE_UNIT"
    glive_zu_merke || true
    glive_sperren 5 || true   # der Not-Stopp wartet nie länger
    rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web/fest-neu"
    glive_zu || true
    local u rest=''
    for u in "$GLIVE_RTMPS_UNIT" "$GLIVE_UNIT"; do
        systemctl disable --now "$u" >/dev/null 2>&1 || true
        if systemctl is-active --quiet "$u" 2>/dev/null; then systemctl kill -s KILL "$u" >/dev/null 2>&1 || true; fi
        if systemctl is-active --quiet "$u" 2>/dev/null; then rest="$rest $u"; fi
    done
    glive_db_leeren >/dev/null 2>&1 || warn "GhostLive: Schlüssel noch in der Datenbank – beim nächsten Start werden sie gelöscht."
    [ -z "$rest" ] || { fail "GhostLive läuft noch – systemctl stop$rest"; return 1; }
    glive_log "Not-Stopp"
    ok "GhostLive ist aus (Schlüssel weg, Sender getrennt, von außen 404) und bleibt aus bis „ghostnode ghostlive start“"
}
glive_start() {
    glive_installed || die "GhostLive ist nicht eingerichtet – zuerst: ghostnode ghostlive install"
    rm -f "${GLIVE_AUS:?}" "${GLIVE_RUN:?}/offen"
    systemctl enable "$GLIVE_UNIT" >/dev/null 2>&1 || true
    systemctl restart "$GLIVE_UNIT" || true
    glive_wait || die "GhostLive antwortet nicht – journalctl -u $GLIVE_UNIT"
    if glive_rtmps_on; then
        systemctl enable "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
        systemctl reset-failed "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
        systemctl restart "$GLIVE_RTMPS_UNIT" >/dev/null 2>&1 || true
        if glive_rtmps_wait; then glive_ufw an   # Regel fehlt, wenn RTMPS während des Not-Stopps eingerichtet wurde
        else warn "RTMPS-Dienst lauscht nicht auf $GLIVE_RTMPS_PORT (Port: $(glive_rtmps_holder)) – journalctl -u $GLIVE_RTMPS_UNIT"; fi
    fi
    systemctl enable --now "$GLIVE_UNIT-wache.timer" "$GLIVE_UNIT-totmann.timer" >/dev/null 2>&1 || true
    ok "GhostLive läuft wieder (noch ohne Sendefenster: ghostnode ghostlive senden an)"
}

# ---- Zustand, Selbsttest, Entfernen
glive_local_only() {   # glive_local_only PORT → 0, wenn auf PORT nichts außer Loopback lauscht
    local offen
    offen=$(ss -ltnH "( sport = :$1 )" 2>/dev/null | awk '{print $4}' | grep -vE '^(127\.|\[::1\])' || true)
    [ -z "$offen" ]
}
glive_status() {
    step "🔴 GhostLive"
    glive_installed || { warn "nicht eingerichtet – ghostnode ghostlive install"; return 0; }
    local host; host=$(glive_host) || return 1
    ok "Adresse: $host · Owncast $(glive_current)$([ "$(glive_current)" = "$GLIVE_VERSION" ] || echo " (festgelegt: $GLIVE_VERSION)")"
    if glive_off; then warn "per Not-Stopp aus – ghostnode ghostlive start"
    elif systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null; then ok "Dienst läuft"
    else warn "Dienst läuft nicht – journalctl -u $GLIVE_UNIT"; fi
    is_active "$GLIVE_UNIT-wache.timer" && ok "Wächter aktiv" || warn "Wächter aus – ghostnode ghostlive update"
    is_active "$GLIVE_UNIT-totmann.timer" && ok "Ausfallschutz aktiv" || warn "Ausfallschutz aus – ghostnode ghostlive update"
    [ -s "$GLIVE_LE_LIVE/$host/fullchain.pem" ] && ok "Zertifikat vorhanden" || warn "kein Zertifikat für $host – ghostnode ghostlive update"
    [ -f "$GLIVE_NGINX_DIR/sites-enabled/$GLIVE_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode ghostlive update"
    glive_rtmps_report warn
    glive_senden
    glive_schluessel status
}
glive_rtmps_report() {   # glive_rtmps_report warn|fail – tatsächlichen Besitzer des Ports prüfen
    local who bad=$1
    who=$(glive_rtmps_holder)
    if glive_off; then
        if [ "$who" = eigen ]; then $bad "GhostLive: RTMPS läuft trotz Not-Stopp – ghostnode ghostlive stop"; else ok "RTMPS aus (Not-Stopp)"; fi
    elif ! glive_rtmps_on; then warn "RTMPS nicht eingerichtet (Port $GLIVE_RTMPS_PORT: $who) – ghostnode ghostlive update"
    elif [ "$who" = eigen ]; then ok "RTMPS auf Port $GLIVE_RTMPS_PORT ($GLIVE_RTMPS_UNIT)"
    elif [ "$who" = frei ]; then $bad "GhostLive: auf Port $GLIVE_RTMPS_PORT lauscht nichts – journalctl -u $GLIVE_RTMPS_UNIT, dann ghostnode ghostlive update"
    else $bad "GhostLive: Port $GLIVE_RTMPS_PORT gehört „$who“, nicht GhostLive – Port freigeben, dann ghostnode ghostlive update"; fi
}
glive_outside() {   # glive_outside HOST PFAD TEXT-OK TEXT-FAIL – von außen muss 404 kommen
    local c; c=$(glive_code --resolve "$1:443:127.0.0.1" "https://$1$2")
    case "$c" in
        404) ok "GhostLive: $3" ;;
        000|'') warn "GhostLive: $2 nicht prüfbar (keine Antwort von https://$1) – nginx -t, Zertifikat?" ;;
        *) fail "GhostLive: $4 (Code $c)" ;;
    esac
}
glive_code() { curl --noproxy '*' -s -o /dev/null -m 8 -w '%{http_code}' "$@" 2>/dev/null || true; }
glive_check() {   # Sicherheits-Selbsttest (nur lesen)
    glive_installed || return 0
    local host p
    host=$(glive_host) || return 0
    for p in "$GLIVE_PORT" "$GLIVE_RTMP_PORT"; do
        glive_local_only "$p" && ok "GhostLive: Port $p nur auf 127.0.0.1" || fail "GhostLive: Port $p ist von außen erreichbar – ghostnode ghostlive stop"
    done
    if glive_off; then
        systemctl is-active --quiet "$GLIVE_UNIT" 2>/dev/null && fail "GhostLive: läuft trotz Not-Stopp – ghostnode ghostlive stop" || ok "GhostLive: per Not-Stopp aus"
    else
        glive_health && ok "GhostLive: antwortet" || { fail "GhostLive: antwortet nicht – ghostnode ghostlive status"; return 0; }
        [ "$(GLIVE_PW=abc123 glive_api GET /api/admin/status)" = 401 ] && ok "GhostLive: Werkspasswort gilt nicht" || fail "GhostLive: Werkspasswort gilt – ghostnode ghostlive stop"
    fi
    [ "$(stat -c %a "$GLIVE_ENV" 2>/dev/null)" = 640 ] && ok "GhostLive: Zugang nur für root und die Webseite" || fail "GhostLive: Rechte von ghostlive.env falsch – ghostnode ghostlive update"
    if [ -s "$GLIVE_LE_LIVE/$host/fullchain.pem" ]; then
        for p in /admin /api/status; do glive_outside "$host" "$p" "$p von außen gesperrt" "$p von außen erreichbar – ghostnode ghostlive update"; done
        glive_window_open || glive_outside "$host" /hls/stream.m3u8 "ohne Sendefenster kein Video" "Video ohne Sendefenster erreichbar – ghostnode ghostlive stop"
    fi
    p=$(glive_verbindungen)   # ein Abruf braucht bis zu 2 (Zuschauende + Owncast); Grenze im vhost: 1200
    [ -z "$p" ] || [ "$p" -ge 1500 ] || warn "GhostLive: nginx nimmt nur $p Verbindungen an – bei einem Angriff auf den Livestream kann auch die Webseite kurz ausfallen. Besser worker_connections 4096 in /etc/nginx/nginx.conf"
    is_active "$GLIVE_UNIT-totmann.timer" && ok "GhostLive: Ausfallschutz aktiv" || fail "GhostLive: Ausfallschutz aus – ghostnode ghostlive update"
    glive_rtmps_report fail
    [ ! -e "$(glive_old_stream_file)" ] || fail "GhostLive: alter RTMPS-Block im Haupt-nginx – ghostnode ghostlive update"
}
glive_cert_remove() {   # nur das eigene Zertifikat (gilt nur für diese Adresse, sonst nirgends benutzt)
    local host=$1 pem="$GLIVE_LE_LIVE/$1/fullchain.pem" names used
    [ -e "$pem" ] || return 0
    names=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null | grep -oE 'DNS:[^, ]+' | sort -u) || names=
    used=$(grep -RlF "/live/$host/" "$GLIVE_NGINX_DIR/sites-enabled" "$GLIVE_NGINX_DIR/conf.d" 2>/dev/null | head -n 1) || true
    if [ "$host" != ghostnode ] && [ "$names" = "DNS:$host" ] && [ -z "$used" ] && certbot delete --non-interactive --cert-name "$host" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
    else warn "Zertifikat für $host bleibt (geteilt oder nicht eindeutig)"; fi
}
glive_remove() {   # Dienst, nginx, RTMPS, Firewall, Zertifikat, Programm weg; Einstellungen bleiben (außer --daten-loeschen)
    local host a ja=0 daten=0 ans=''
    glive_installed || [ -f "$GLIVE_ENV" ] || [ -d "$GLIVE_DATA" ] || [ -d "$GLIVE_DIR" ] || die "GhostLive ist nicht eingerichtet."
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; [ "$a" = --daten-loeschen ] && daten=1; done
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „ghostnode ghostlive remove --ja“."
        read -r -p "  GhostLive entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    host=$(glive_env_val GLIVE_URL); host=${host#https://}
    step "🔴 GhostLive entfernen"
    rm -f "${GLIVE_RUN:?}/offen"
    systemctl disable --now "$GLIVE_UNIT-wache.timer" "$GLIVE_UNIT-totmann.timer" "$GLIVE_UNIT" >/dev/null 2>&1 || true
    rm -f "${GLIVE_UNIT_DIR:?}/${GLIVE_UNIT:?}.service" "${GLIVE_UNIT_DIR:?}/${GLIVE_UNIT:?}-wache.service" "${GLIVE_UNIT_DIR:?}/${GLIVE_UNIT:?}-wache.timer"
    rm -f "${GLIVE_UNIT_DIR:?}/${GLIVE_UNIT:?}-totmann.service" "${GLIVE_UNIT_DIR:?}/${GLIVE_UNIT:?}-totmann.timer"
    [ ! -d "$GLIVE_DATA" ] || glive_db_leeren >/dev/null 2>&1 || warn "GhostLive: Stream-Schlüssel ließen sich nicht aus $GLIVE_DATA löschen."
    rm -f "${GLIVE_HELPER:?}" "${GLIVE_TOTMANN:?}" "${GLIVE_HOOK:?}" "${GLIVE_FEST:?}.neu" "${GLIVE_DROPIN_DIR:?}/unbegrenzt.conf"
    rmdir "$GLIVE_DROPIN_DIR" 2>/dev/null || true
    systemctl daemon-reload 2>/dev/null || true
    glive_rtmps_remove
    glive_old_stream_cleanup
    rm -f "${GLIVE_NGINX_DIR:?}/sites-enabled/${GLIVE_NAME:?}.conf" "${GLIVE_NGINX_DIR:?}/sites-available/${GLIVE_NAME:?}.conf"
    nginx -t >/dev/null 2>&1 && { glive_nginx_reload || true; }
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] && glive_cert_remove "$host"
    rm -f "${GLIVE_AUS:?}" "${GLIVE_WECHSEL:?}"
    [ "$(basename "$GLIVE_DIR")" = ghostlive ] && rm -rf "${GLIVE_DIR:?}"
    [ "$(basename "$GLIVE_RUN")" = ghostnode-ghostlive ] && rm -rf "${GLIVE_RUN:?}"
    [ "$(basename "$GLIVE_CACHE")" = ghostnode-ghostlive-cache ] && rm -rf "${GLIVE_CACHE:?}"
    [ "$(basename "$GLIVE_CACHE_ALT")" = ghostnode-ghostlive ] && rm -rf "${GLIVE_CACHE_ALT:?}"
    if [ "$daten" = 1 ]; then
        rm -f "${GLIVE_ENV:?}" "${GLIVE_FEST:?}"
        [ "$(basename "$GLIVE_DATA")" = ghostnode-ghostlive ] && rm -rf "${GLIVE_DATA:?}"
        ok "GhostLive entfernt, Einstellungen gelöscht."
    else
        ok "GhostLive entfernt – Einstellungen bleiben ($GLIVE_DATA); „ghostnode update“ richtet es nicht wieder ein."
        [ ! -f "$GLIVE_FEST" ] || warn "Der feste Stream-Schlüssel bleibt ($GLIVE_FEST) – löschen: ghostnode ghostlive schluessel loeschen"
    fi
}
cmd_ghostlive() {   # ghostnode ghostlive …
    local pos=() a use="Aufruf: ghostnode ghostlive [status|install|check|update|start|stop|senden [an [2|4|8|12|unbegrenzt] [obs|obs-klein|leistung|ausgeglichen|qualitaet]|aus]|schluessel [status|neu|loeschen]|logs|remove [--daten-loeschen] [--ja]] [--host=live.DOMAIN]" lines=80
    for a in "${ARGS[@]}"; do
        case "$a" in
            --zeilen=*) lines=${a#--zeilen=}; [[ "$lines" =~ ^[1-9][0-9]{0,3}$ ]] || die "--zeilen=ZAHL" ;;
            --host=*|--ja|--daten-loeschen|--yes|-y|--no-tls) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) glive_status ;;
        install|an) glive_install || exit 1 ;;
        update) glive_installed || die "GhostLive ist nicht eingerichtet – zuerst: ghostnode ghostlive install"; glive_install || exit 1 ;;
        check) glive_installed || die "GhostLive ist nicht eingerichtet."; glive_check; [ "$FAILS" = 0 ] || exit 1 ;;
        start) glive_start ;;
        stop|stopp) glive_stop || exit 1 ;;
        senden) [ "${#pos[@]}" -le 4 ] || die "$use"; glive_senden "${pos[1]:-}" "${pos[2]:-}" "${pos[3]:-}" || exit 1 ;;
        schluessel) [ "${#pos[@]}" -le 2 ] || die "$use"; glive_schluessel "${pos[1]:-}" ;;
        logs) journalctl -u "$GLIVE_UNIT" -n "$lines" --no-pager ;;
        remove|entfernen) glive_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-ghostlive
