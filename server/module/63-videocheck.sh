# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-videocheck: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-videocheck (🎥 Video-Hilfe der 18+-Prüfung per Ausweis-Upload – Tests: tools/tests/videocheck_root_test.sh)
# Eigene Umsetzung (Besitzerin 2026-12-11). Gelesen, nichts übernommen: systemd.exec(5), systemd.socket(5) (Accept=yes, je Verbindung ein
# Prozess), systemd.resource-control(5), OpenCV-Doku „DNN-based Face Detection And Recognition“, opencv_zoo README der Modelle.
#   Was      ein kleines eigenes Python-Programm (server/libexec/ghostnode-videocheck.py) wertet die 10–15 Einzelbilder einer Ausweis-Prüfung
#            LOKAL aus: Kopfhaltung/Aufgabe („Aufgabe erfüllt“, nur Hinweis), Gesichtsabgleich mit dem Passbild (SFace), Alter aus dem
#            Geburtsdatum (Tesseract, MRZ mit Prüfziffern). Das Ergebnis ist NUR eine Hilfe – Verified 18+ vergibt weiter nur die Besitzerin.
#   Dienst   Socket /run/ghostnode-videocheck.sock (root:<Web-Benutzer> 0660) → je Verbindung ghostnode-videocheck@…service als eigener
#            Systembenutzer gn-videocheck: kein Netz (PrivateNetwork, IPAddressDeny, RestrictAddressFamilies=none – ab systemd 249, sonst AF_UNIX),
#            nichts beschreibbar (ProtectSystem=strict,
#            LimitFSIZE=0 – jede Datei-Schreibung bricht ab), PrivateTmp, NoNewPrivileges, keine Rechte, MemoryMax, Zeitlimit, keine
#            Core-Dumps. Bilder nur im Speicher, nie im Protokoll.
#   Pakete   venv $VCHK_BASE/venv mit server/videocheck/requirements.txt (numpy + opencv-python-headless, SHA-256 je Datei, pip
#            --require-hashes, nur Wheels), Tesseract + deu/eng aus apt. Modelle YuNet + SFace aus opencv_zoo (Commit + SHA-256 fest).
#   Befehl   ghostnode videocheck [status|test|an|aus]   „install“/„update“ richten es ein (nur Rolle mit Webseite und systemd);
#            „aus“ stoppt den Socket (die Webseite bietet dann kein Video mehr an) und bleibt bei update aus.
# Neue Version: Hashes aller Wheels (PyPI-JSON) in requirements.txt, VCHK_REQ_SHA256 neu; Modelle: neuen Commit + SHA-256 (Git-LFS-Zeiger
# „oid sha256:“ und Download vergleichen) hier UND in MODELS von ghostnode-videocheck.py. Lizenzen: docs/third-party.md.
VCHK_ZOO_COMMIT=48b10fa505aeb51fbd127fc60a5c660040e823b7
VCHK_YUNET=face_detection_yunet_2023mar.onnx
VCHK_YUNET_SHA256=8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4
VCHK_SFACE=face_recognition_sface_2021dec.onnx
VCHK_SFACE_SHA256=0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79
VCHK_REQ_SHA256=a6a7a419d2a80f20111c2f675086f2fb0a4c6676de88c672ef8f186753e30432
VCHK_BASE=${VCHK_BASE:-/opt/ghostnode/videocheck}
VCHK_UNIT_DIR=${VCHK_UNIT_DIR:-/etc/systemd/system}
VCHK_SOCK=${VCHK_SOCK:-/run/ghostnode-videocheck.sock}
VCHK_CONF=${VCHK_CONF:-$CONF_DIR/videocheck.conf}
VCHK_APACHE_CONF=${VCHK_APACHE_CONF:-/etc/apache2/conf-available/ghostnode-security.conf}
VCHK_USER=gn-videocheck
VCHK_UNIT=ghostnode-videocheck
VCHK_APT=(python3-venv tesseract-ocr tesseract-ocr-deu tesseract-ocr-eng)
VCHK_MEM=1G

vchk_req_file() { printf '%s' "${GN_MOD_DIR%/module}/videocheck/requirements.txt"; }
vchk_pins_ok() {   # Commit, Modell-Hashes und Paketliste fest eingetragen und unverändert?
    local f; f=$(vchk_req_file)
    [[ "$VCHK_ZOO_COMMIT" =~ ^[0-9a-f]{40}$ ]] && [[ "$VCHK_YUNET_SHA256" =~ ^[0-9a-f]{64}$ ]] && [[ "$VCHK_SFACE_SHA256" =~ ^[0-9a-f]{64}$ ]] \
        && [[ "$VCHK_REQ_SHA256" =~ ^[0-9a-f]{64}$ ]] || return 1
    [ -s "$f" ] && [ "$(sha256sum < "$f" | cut -d' ' -f1)" = "$VCHK_REQ_SHA256" ]
}
vchk_aus_flag() { [ -f "$VCHK_CONF" ] && grep -q "^VCHK_AUS='1'$" "$VCHK_CONF" 2>/dev/null; }
vchk_model_url() { printf 'https://media.githubusercontent.com/media/opencv/opencv_zoo/%s/models/%s/%s' "$VCHK_ZOO_COMMIT" "$2" "$1"; }   # NAME ORDNER
vchk_fetch_model() {   # vchk_fetch_model NAME ORDNER SHA256 – nur bei fehlender/abweichender Datei laden; falscher Hash → nichts installiert
    local name=$1 dir=$2 sha=$3 dst="$VCHK_BASE/models/$1" tmp
    if [ -f "$dst" ] && [ ! -L "$dst" ] && [ "$(sha256sum < "$dst" | cut -d' ' -f1)" = "$sha" ]; then return 0; fi
    tmp=$(mktemp "$VCHK_BASE/models/.dl.XXXXXX") || return 1
    if ! curl -fsSL --proto '=https' --tlsv1.2 --max-time 300 --retry 2 -o "$tmp" "$(vchk_model_url "$name" "$dir")"; then rm -f "$tmp"; warn "Video-Hilfe: Modell $name ließ sich nicht laden."; return 1; fi
    if [ "$(sha256sum < "$tmp" | cut -d' ' -f1)" != "$sha" ]; then rm -f "$tmp"; warn "Video-Hilfe: Modell $name hat eine falsche Prüfsumme – nicht installiert."; return 1; fi
    install -m 0644 -o root -g root "$tmp" "$dst"; rm -f "$tmp"
    ok "Modell geprüft (SHA-256): $name"
}
vchk_venv() {   # venv nur neu bauen, wenn Paketliste oder Python-Version sich geändert haben (Stempel), erst prüfen, dann tauschen
    local req stamp want new="$VCHK_BASE/venv.new"
    req=$(vchk_req_file)
    want="$VCHK_REQ_SHA256 $(vchk_pyver)"
    stamp="$VCHK_BASE/venv/.gn-stempel"
    if [ -x "$VCHK_BASE/venv/bin/python" ] && [ "$(cat "$stamp" 2>/dev/null)" = "$want" ]; then return 0; fi
    local old; old=$(cut -d' ' -f2 "$stamp" 2>/dev/null || true)
    if [ -n "$old" ] && [ "$old" != "$(vchk_pyver)" ]; then warn "Video-Hilfe: Python-Version geändert ($old → $(vchk_pyver)) – Umgebung wird neu gebaut."; fi
    rm -rf "$new"
    python3 -m venv "$new" >/dev/null || { warn "Video-Hilfe: python3 -m venv fehlgeschlagen (Paket python3-venv?)."; rm -rf "$new"; return 1; }
    if ! "$new/bin/pip" install -q --no-cache-dir --disable-pip-version-check --require-hashes --only-binary=:all: --no-deps -r "$req" >/dev/null; then
        rm -rf "$new"; warn "Video-Hilfe: Pakete nicht installiert (Hash/Netz) – alter Stand bleibt."; return 1; fi
    "$new/bin/python" -I -c 'import cv2, numpy; cv2.FaceDetectorYN; cv2.FaceRecognizerSF' 2>/dev/null || { rm -rf "$new"; warn "Video-Hilfe: OpenCV lässt sich nicht laden – alter Stand bleibt."; return 1; }
    printf '%s\n' "$want" > "$new/.gn-stempel"
    rm -rf "$VCHK_BASE/venv.old"; [ -d "$VCHK_BASE/venv" ] && mv "$VCHK_BASE/venv" "$VCHK_BASE/venv.old"
    mv "$new" "$VCHK_BASE/venv"; rm -rf "$VCHK_BASE/venv.old"
    chown -R root:root "$VCHK_BASE/venv"; chmod -R go-w "$VCHK_BASE/venv"
    ok "Video-Hilfe: Python-Umgebung gebaut (numpy, opencv-python-headless – feste Hashes)"
}
vchk_pyver() { python3 -c 'import sys; print("%d.%d" % sys.version_info[:2])' 2>/dev/null; }
vchk_pyver_ok() {   # passt die Python-Umgebung zur Python-Version des Systems? (nach einem Distributions-Upgrade nicht mehr)
    [ -f "$VCHK_BASE/venv/.gn-stempel" ] && [ "$(cut -d' ' -f2 "$VCHK_BASE/venv/.gn-stempel")" = "$(vchk_pyver)" ]
}
vchk_raf() {   # RestrictAddressFamilies: „none“ (gar keine neuen Sockets) ab systemd 249, sonst nur AF_UNIX
    local v; v=$(systemctl --version 2>/dev/null | awk 'NR==1{print $2}')
    if [[ "$v" =~ ^[0-9]+$ ]] && [ "$v" -ge 249 ]; then echo none; else echo AF_UNIX; fi
}
vchk_socket_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh (Block gn-videocheck) – 🎥 Video-Hilfe der 18+-Prüfung: nur lokal, nur die Webseite ($APP_USER) darf verbinden
[Unit]
Description=GhostNode Video-Hilfe (Socket, nur lokal)

[Socket]
ListenStream=$VCHK_SOCK
SocketUser=root
SocketGroup=$APP_USER
SocketMode=0660
Accept=yes
MaxConnections=2
RemoveOnStop=yes

[Install]
WantedBy=sockets.target
EOF
}
vchk_service_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh (Block gn-videocheck) – eine Auswertung je Verbindung. Kein Netz, nichts beschreibbar (LimitFSIZE=0),
# Bilder nur im Speicher. Ergebnis: eine JSON-Zeile mit Zahlen/Flags (nie Bilder, nie das Geburtsdatum).
[Unit]
Description=GhostNode Video-Hilfe (lokale Auswertung, eine Anfrage)
CollectMode=inactive-or-failed

[Service]
Type=simple
User=$VCHK_USER
Group=$VCHK_USER
ExecStart=$VCHK_BASE/venv/bin/python -I -B $VCHK_BASE/ghostnode-videocheck.py --serve --models=$VCHK_BASE/models
StandardInput=socket
StandardOutput=socket
StandardError=journal
Environment=PYTHONDONTWRITEBYTECODE=1 OMP_NUM_THREADS=2 OPENBLAS_NUM_THREADS=2 OPENCV_IO_MAX_IMAGE_PIXELS=30000000 HOME=/nonexistent LC_ALL=C.UTF-8
UMask=0077
LimitFSIZE=0
LimitCORE=0
LimitNOFILE=64
RuntimeMaxSec=90
MemoryMax=$VCHK_MEM
MemorySwapMax=0
TasksMax=16
CPUQuota=200%
Nice=5
NoNewPrivileges=yes
PrivateNetwork=yes
IPAddressDeny=any
RestrictAddressFamilies=$(vchk_raf)
PrivateTmp=yes
PrivateDevices=yes
PrivateUsers=yes
ProtectSystem=strict
ProtectHome=yes
ProtectProc=invisible
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
RestrictNamespaces=yes
RestrictRealtime=yes
RestrictSUIDSGID=yes
LockPersonality=yes
MemoryDenyWriteExecute=yes
RemoveIPC=yes
KeyringMode=private
CapabilityBoundingSet=
AmbientCapabilities=
SystemCallArchitectures=native
SystemCallFilter=@system-service
SystemCallFilter=~@privileged
SystemCallErrorNumber=EPERM
InaccessiblePaths=-$CONF_DIR -/var/lib/ghostnode -/var/backups -/root -/run/mysqld -/run/php${WEB_DIR:+ -$WEB_DIR}
EOF
}
vchk_write_unit() {   # vchk_write_unit DATEI TEXT → 0 = geändert
    local f=$1 txt=$2
    [ -f "$f" ] && [ "$(cat "$f")" = "$txt" ] && return 1
    printf '%s\n' "$txt" > "$f.tmp" && chmod 644 "$f.tmp" && mv -f "$f.tmp" "$f"
}
# Kamera für alter18.php in Apache erlauben (vorhandene Einrichtungen; neue bekommen es aus setup_web) – idempotent, configtest + Rückbau
vchk_apache_migrate() {
    local f=$VCHK_APACHE_CONF old='Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"'
    [ -f "$f" ] || return 0
    grep -q 'camera=(self)' "$f" && return 0
    # gar keine Permissions-Policy in der Apache-Datei: nichts zu tun – die Webseite setzt den Kopf selbst (alter18.php erlaubt die Kamera)
    grep -qi 'Permissions-Policy' "$f" || { ok "Apache: keine eigene Permissions-Policy – die Webseite setzt sie selbst (Kamera auf alter18.php erlaubt)"; return 0; }
    grep -qxF "$old" "$f" || { warn "Apache: Permissions-Policy-Zeile nicht gefunden – Kamera für alter18.php nicht freigegeben (Video-Hilfe im Browser blockiert)."; return 1; }
    local need="<If \"%{REQUEST_URI} == '/alter18.php'\">" rc=0
    apache_conf_umbauen "$f" "$need" awk -v old="$old" -v need="$need" '$0 == old {
        print "# Kamera nur auf alter18.php (🎥 Video-Hilfe der 18+-Prüfung, inc/modules/videocheck.php) – überall sonst weiter gesperrt"
        print need
        print "Header always set Permissions-Policy \"camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()\""
        print "</If>"; print "<Else>"; print; print "</Else>"; next } { print }' || rc=$?
    case $rc in
        0) svc reload apache2 >/dev/null 2>&1 || true; ok "Apache: Kamera nur für alter18.php erlaubt" ;;
        2) warn "Apache: Kamera-Freigabe für alter18.php nicht übernommen (configtest schlug fehl, alter Stand ist zurück)." ;;
        *) warn "Apache: Kamera-Freigabe für alter18.php nicht übernommen (Datei ließ sich nicht schreiben, alter Stand bleibt)." ;;
    esac
    return "$rc"
}
VCHK_PING_PY='import socket, sys, json
s = socket.socket(socket.AF_UNIX); s.settimeout(90)
s.connect(sys.argv[1]); s.sendall(b"GNVC1 {\"ping\":1}\n"); s.shutdown(socket.SHUT_WR)
d = b""
while len(d) < 4096:
    c = s.recv(4096)
    if not c: break
    d += c
r = json.loads(d.decode() or "{}")
print(("ok" if r.get("ok") else "fehler:" + str(r.get("err", "?"))[:20]) + (" ocr" if r.get("ocr") else " ohne-ocr"))'
vchk_test() {   # als Web-Benutzer über den Socket: Modelle (Hash), Erkennung, Tesseract – 0 = bereit
    local r
    vchk_pyver_ok || warn "Video-Hilfe: Python-Umgebung gehört zu einer anderen Python-Version – ghostnode videocheck an baut sie neu."
    [ -S "$VCHK_SOCK" ] || { warn "Video-Hilfe: Socket fehlt ($VCHK_SOCK)."; return 1; }
    r=$(cd / && runuser -u "$APP_USER" -- python3 -I -c "$VCHK_PING_PY" "$VCHK_SOCK" 2>/dev/null) || r="fehler:verbindung"
    case "$r" in
        "ok ocr") ok "Video-Hilfe: Selbsttest bestanden (Modelle geprüft, Texterkennung deu/eng, kein Netz)"; return 0 ;;
        "ok ohne-ocr") warn "Video-Hilfe: läuft, aber Tesseract (deu/eng) fehlt – Geburtsdatum bleibt „unsicher“."; return 0 ;;
        *) warn "Video-Hilfe: Selbsttest fehlgeschlagen ($r) – Details: journalctl -u '$VCHK_UNIT@*' -n 20"; return 1 ;;
    esac
}
vchk_setup() {   # von install/update (want web): einrichten bzw. aktuell halten; Fehler brechen das Update nie ab
    step "Video-Hilfe (18+-Prüfung, lokal)"
    if [ "${RUN_MODE:-systemd}" != systemd ] || [ "${HAS_SYSTEMD:-0}" != 1 ]; then warn "Video-Hilfe: braucht systemd – nicht eingerichtet (die Prüfung läuft ohne Video)."; return 0; fi
    if vchk_aus_flag; then
        systemctl disable --now "$VCHK_UNIT.socket" >/dev/null 2>&1 || true
        ok "Video-Hilfe: aus (ghostnode videocheck an schaltet sie ein)"; return 0
    fi
    vchk_pins_ok || { warn "Video-Hilfe: feste Versionen/Prüfsummen fehlen oder passen nicht ($(vchk_req_file)) – nicht eingerichtet."; return 1; }
    local a missing=()
    for a in "${VCHK_APT[@]}"; do dpkg -s "$a" >/dev/null 2>&1 || missing+=("$a"); done
    if [ "${#missing[@]}" -gt 0 ]; then install_quiet "${missing[@]}" || { warn "Video-Hilfe: Pakete fehlen (${missing[*]})."; return 1; }; fi
    id -u "$VCHK_USER" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$VCHK_USER"
    install -d -m 0755 -o root -g root "$VCHK_BASE" "$VCHK_BASE/models"
    vchk_fetch_model "$VCHK_YUNET" face_detection_yunet "$VCHK_YUNET_SHA256" || return 1
    vchk_fetch_model "$VCHK_SFACE" face_recognition_sface "$VCHK_SFACE_SHA256" || return 1
    vchk_venv || return 1
    [ "$(vchk_raf)" = none ] || warn "Video-Hilfe: systemd < 249 – RestrictAddressFamilies=none geht nicht, nur AF_UNIX erlaubt (weiter ohne Netz durch PrivateNetwork)." 
    gn_libexec_install ghostnode-videocheck.py "$VCHK_BASE/ghostnode-videocheck.py" 0644
    local ch=0
    vchk_write_unit "$VCHK_UNIT_DIR/$VCHK_UNIT.socket" "$(vchk_socket_text)" && ch=1
    vchk_write_unit "$VCHK_UNIT_DIR/$VCHK_UNIT@.service" "$(vchk_service_text)" && ch=1
    if [ "$ch" = 1 ]; then systemctl daemon-reload; systemctl restart "$VCHK_UNIT.socket" >/dev/null 2>&1 || true; fi
    systemctl enable --now "$VCHK_UNIT.socket" >/dev/null 2>&1 || { warn "Video-Hilfe: Socket ließ sich nicht starten."; return 1; }
    vchk_apache_migrate || true
    vchk_test
}
vchk_auto() { ( vchk_setup ) || warn "Video-Hilfe nicht (vollständig) eingerichtet – Details: ghostnode videocheck status"; return 0; }
vchk_status() {
    echo "  Video-Hilfe (18+-Prüfung, lokal): $(vchk_aus_flag && echo 'aus (ghostnode videocheck an)' || echo an)"
    echo "    Modelle: opencv_zoo @ ${VCHK_ZOO_COMMIT:0:12} – $VCHK_YUNET, $VCHK_SFACE"
    local m; for m in "$VCHK_YUNET:$VCHK_YUNET_SHA256" "$VCHK_SFACE:$VCHK_SFACE_SHA256"; do
        if [ -f "$VCHK_BASE/models/${m%%:*}" ] && [ "$(sha256sum < "$VCHK_BASE/models/${m%%:*}" | cut -d' ' -f1)" = "${m#*:}" ]; then echo "    ✔ ${m%%:*} (SHA-256 passt)"; else echo "    ✖ ${m%%:*} fehlt oder weicht ab"; fi
    done
    if [ ! -x "$VCHK_BASE/venv/bin/python" ]; then echo "    ✖ Python-Umgebung fehlt"
    elif vchk_pyver_ok; then echo "    ✔ Python-Umgebung (Python $(vchk_pyver), feste Hashes)"
    else echo "    ✖ Python-Umgebung passt nicht zur Python-Version des Systems ($(cut -d' ' -f2 "$VCHK_BASE/venv/.gn-stempel" 2>/dev/null) ≠ $(vchk_pyver)) – ghostnode videocheck an baut sie neu"; fi
    command -v tesseract >/dev/null 2>&1 && echo "    ✔ Tesseract $(tesseract --version 2>/dev/null | head -1 | awk '{print $2}')" || echo "    ✖ Tesseract fehlt"
    systemctl is-active --quiet "$VCHK_UNIT.socket" 2>/dev/null && echo "    ✔ Socket aktiv: $VCHK_SOCK" || echo "    – Socket nicht aktiv"
    return 0
}
cmd_videocheck() {   # ghostnode videocheck [status|test|an|aus]
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) vchk_status ;;
        test|pruefen|prüfen) vchk_test ;;
        an|on|ein) [ -f "$VCHK_CONF" ] && sed -i '/^VCHK_AUS=/d' "$VCHK_CONF"; vchk_setup ;;
        aus|off)
            install -d -m 0750 "$CONF_DIR"; touch "$VCHK_CONF"; chmod 600 "$VCHK_CONF"
            grep -q '^VCHK_AUS=' "$VCHK_CONF" || printf "VCHK_AUS='1'\n" >> "$VCHK_CONF"
            systemctl disable --now "$VCHK_UNIT.socket" >/dev/null 2>&1 || true
            ok "Video-Hilfe aus – die Webseite bietet kein Video mehr an; offene Video-Bilder werden weiter mit ihrer Anfrage gelöscht." ;;
        *) die "Aufruf: ghostnode videocheck [status|test|an|aus]" ;;
    esac
}
# <<< gn-videocheck
