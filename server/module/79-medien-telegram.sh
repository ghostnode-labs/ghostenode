# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-tgmedien: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-tgmedien (GhostMedia: ausgewählte Telegram-Kanäle des eigenen Kontos, nur lesen – Tests: tools/tests/tgmedien_root_test.sh)
# Optional, nie von selbst eingerichtet. Eigener Dienst (server/tgmedien/, Benutzer gn-tgmedien) mit Telethon (MIT) aus PyPI, alle Pakete
# fest mit SHA-256. Die Webseite spricht NUR über den Unix-Socket (Gruppe des Webseiten-Benutzers) mit ihm; der Dienst läuft ohne Zugriff auf
# Webseite und andere Dienste. Geheimnisse (api_id, api_hash, Sitzung) nur in Dateien des Dienst-Benutzers, mit systemd-creds zusätzlich
# verschlüsselt; sie liegen unter /var/lib und kommen NICHT ins Backup (nach einer Wiederherstellung neu anmelden).
MTG_VERSION=1.46.0
MTG_REQ_SHA256=16213bf35774f41e4ee87e71a13c0fc33237003ee895b8a0576f813d42d52743
MTG_BAU_SHA256=5527aeade5c6eecefc3409116ae31bcdb2af0477dbbaf92d6ab41828fe7c311f
MTG_USER=gn-tgmedien
MTG_UNIT=ghostnode-tgmedien
MTG_DIR=${MTG_DIR:-/opt/ghostnode/tgmedien}
MTG_DATA=${MTG_DATA:-/var/lib/ghostnode-tgmedien}
MTG_UNIT_DIR=${MTG_UNIT_DIR:-/etc/systemd/system}
MTG_SOCK=/run/ghostnode-tgmedien/api.sock          # fest: inc/modules/medien_tg.php, server/tgmedien/cli.py
MTG_RUN=${MTG_RUN:-/run/ghostnode-tgmedien}        # Ordner des Sockets (legt systemd an)
MTG_TMP=${MTG_TMP:-/run/ghostnode-tgmedien-root}   # Zwischendateien von root: eigener Ordner, 0700
# $MTG_DATA gehört dem Dienst-Benutzer: root liest und schreibt dort nie selbst, sondern als dieser Benutzer (mtg_as), und folgt keinen Verweisen.
MTG_CODE="gntg.py bibliothek.py dienst.py cli.py"

mtg_src() { echo "${MTG_SRC_DIR:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/tgmedien}"; }
mtg_off_file() { echo "$CONF_DIR/medien-telegram.aus"; }
mtg_installed() { [ -x "$MTG_DIR/venv/bin/python" ] && [ -f "$MTG_UNIT_DIR/$MTG_UNIT.socket" ]; }
mtg_file() { [ ! -L "$1" ] && [ -f "$1" ] && [ -s "$1" ]; }   # nur echte Dateien, nie Verweise
mtg_logged_in() { mtg_file "$MTG_DATA/zugang.cred" || mtg_file "$MTG_DATA/zugang.json"; }
mtg_as() { runuser -u "$MTG_USER" -- "$@"; }
mtg_pins_ok() {
    local d f s; d=$(mtg_src)
    for f in "requirements-$MTG_VERSION.txt:$MTG_REQ_SHA256" "requirements-bau.txt:$MTG_BAU_SHA256"; do
        s=${f##*:}; f=$d/${f%%:*}
        [ -s "$f" ] && [ "$(sha256sum < "$f" | cut -d' ' -f1)" = "$s" ] || return 1
    done
    for f in $MTG_CODE; do [ -s "$d/$f" ] || return 1; done
}
mtg_creds_ok() { command -v systemd-creds >/dev/null 2>&1 && printf 'probe' | systemd-creds encrypt --name=probe - - >/dev/null 2>&1; }
mtg_web_group() { id -gn "$APP_USER" 2>/dev/null; }
mtg_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "Die Webseite ist nicht auf diesem Server."
    [ "$HAS_SYSTEMD" = 1 ] || die "Dafür braucht es systemd."
    mtg_pins_ok || die "Sperrliste oder Programm fehlt oder wurde verändert ($(mtg_src)) – nichts geändert. Zuerst: ghostnode update"
    local minor; minor=$(python3 -c 'import sys; print(sys.version_info[0] * 100 + sys.version_info[1])' 2>/dev/null)
    [[ "$minor" =~ ^31[0-4]$ ]] || die "Dafür braucht es Python 3.10 bis 3.14 (hier: $(python3 -V 2>/dev/null || echo keins))."
    python3 -c 'import ensurepip, venv' 2>/dev/null || install_quiet python3-venv || die "python3-venv fehlt."
    [ -n "$(mtg_web_group)" ] || die "Gruppe des Webseiten-Benutzers ($APP_USER) nicht gefunden."
}
mtg_venv_name() {   # Sperrliste, Programm, Python-Version: jede Änderung ergibt ein neues venv
    local sum py d f
    d=$(mtg_src)
    sum=$({ echo "$MTG_REQ_SHA256 $MTG_BAU_SHA256"; for f in $MTG_CODE; do cat "$d/$f"; done; } | sha256sum | cut -c1-8)
    py=$(python3 -c 'import sys; print("%d%d" % sys.version_info[:2])')
    printf 'venv-%s-%s-py%s' "$MTG_VERSION" "$sum" "$py"
}
mtg_pip() { "$1/bin/python" -I -m pip install -q --no-cache-dir --disable-pip-version-check --no-input --require-hashes --no-deps "${@:2}"; }
mtg_venv() {
    local d src f; d=$MTG_DIR/$(mtg_venv_name); src=$(mtg_src)
    [ -f "$d/.fertig" ] && return 0
    rm -rf "${d:?}"
    install -d -m 0755 "$MTG_DIR"
    echo "  … Python-Pakete werden geladen und geprüft"
    python3 -I -m venv "$d" || die "venv ließ sich nicht anlegen."
    mtg_pip "$d" --only-binary=:all: -r "$src/requirements-bau.txt" && mtg_pip "$d" --no-build-isolation -r "$src/requirements-$MTG_VERSION.txt" \
        || { rm -rf "${d:?}"; die "Pakete ließen sich nicht installieren (Prüfsumme/Netz) – nichts geändert."; }
    install -d -m 0755 "$d/app"
    for f in $MTG_CODE; do install -m 0644 "$src/$f" "$d/app/$f" || { rm -rf "${d:?}"; die "Programm ließ sich nicht ablegen."; }; done
    "$d/bin/python" -I -m compileall -q "$d/lib" "$d/app" >/dev/null 2>&1 || true
    sync -f "$d" 2>/dev/null || true
    : > "$d/.fertig"
    ok "Telethon $MTG_VERSION installiert (Pakete mit SHA-256 geprüft)"
}
mtg_socket_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – Anschluss nur für die Webseite (Unix-Socket, kein Netz)
[Unit]
Description=GhostNode Telegram-Medien (Anschluss)

[Socket]
ListenStream=$MTG_SOCK
SocketUser=$MTG_USER
SocketGroup=$(mtg_web_group)
SocketMode=0660
DirectoryMode=0755
RemoveOnStop=true

[Install]
WantedBy=sockets.target
EOT
}
mtg_service_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – liest nur die ausgewählten Telegram-Kanäle; Start erst beim ersten Aufruf über den Anschluss
[Unit]
Description=GhostNode Telegram-Medien (nur lesen)
Requires=$MTG_UNIT.socket
After=$MTG_UNIT.socket network-online.target
Wants=network-online.target

[Service]
User=$MTG_USER
Group=$MTG_USER
Environment=PYTHONDONTWRITEBYTECODE=1 GN_TG_ZUSTAND=$MTG_DATA
$(mtg_file "$MTG_DATA/zugang.cred" && echo "LoadCredentialEncrypted=zugang:$MTG_DATA/zugang.cred")
ExecStart=$MTG_DIR/venv/bin/python -I $MTG_DIR/venv/app/dienst.py
Restart=on-failure
RestartSec=10
StandardOutput=null
StandardError=journal
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
PrivateUsers=true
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
MemoryDenyWriteExecute=true
RemoveIPC=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
InaccessiblePaths=-${WEB_DIR:-/var/www/ghostnode} -$CONF_DIR -/var/backups -/var/lib/mysql -/run/mysqld -/run/php
LimitCORE=0
MemorySwapMax=0
MemoryMax=256M
CPUQuota=100%
TasksMax=32
LimitNOFILE=256
UMask=0077
EOT
}
mtg_units() {
    mtg_socket_text > "$MTG_UNIT_DIR/$MTG_UNIT.socket" || return 1
    mtg_service_text > "$MTG_UNIT_DIR/$MTG_UNIT.service" || return 1
    chmod 644 "$MTG_UNIT_DIR/$MTG_UNIT.socket" "$MTG_UNIT_DIR/$MTG_UNIT.service"
}
mtg_stop() { systemctl disable --now "$MTG_UNIT.socket" >/dev/null 2>&1 || true; systemctl stop "$MTG_UNIT.service" >/dev/null 2>&1 || true; }
mtg_start() {   # Dienst startet erst beim ersten Aufruf; ein laufender wird beendet (neuer Stand)
    systemctl daemon-reload
    [ -f "$(mtg_off_file)" ] && return 0
    systemctl stop "$MTG_UNIT.service" >/dev/null 2>&1 || true
    systemctl reset-failed "$MTG_UNIT.socket" "$MTG_UNIT.service" >/dev/null 2>&1 || true
    systemctl enable "$MTG_UNIT.socket" >/dev/null 2>&1 && systemctl restart "$MTG_UNIT.socket"
}
# Jeder Schritt prüft selbst: über „( mtg_install ) || warn“ (aus „ghostnode update“) ist set -e hier abgeschaltet.
mtg_install() {
    step "Telegram-Medien – eigener Lese-Dienst (Telethon $MTG_VERSION)"
    mtg_preflight
    if ! id -u "$MTG_USER" >/dev/null 2>&1; then svc_user "$MTG_USER" || die "Benutzer $MTG_USER ließ sich nicht anlegen."; fi
    install -d -m 0700 -o "$MTG_USER" -g "$MTG_USER" "$MTG_DATA" || die "Ordner $MTG_DATA ließ sich nicht anlegen."
    mtg_venv
    local old; old=$(readlink "$MTG_DIR/venv" 2>/dev/null || true)
    ln -sfn "$(mtg_venv_name)" "$MTG_DIR/venv.neu" && mv -T "$MTG_DIR/venv.neu" "$MTG_DIR/venv" || die "Verweis ließ sich nicht setzen."
    if ! mtg_units || ! mtg_start; then
        [ -z "$old" ] || { ln -sfn "$old" "$MTG_DIR/venv.neu" && mv -T "$MTG_DIR/venv.neu" "$MTG_DIR/venv"; mtg_start; }
        die "Dienst ließ sich nicht einschalten – systemctl status $MTG_UNIT.socket"
    fi
    local d keep; keep=$(readlink "$MTG_DIR/venv"); for d in "$MTG_DIR"/venv-*; do [ -d "$d" ] && [ "${d##*/}" != "$keep" ] && rm -rf "${d:?}"; done
    mtg_creds_ok || warn "systemd-creds geht hier nicht – die Sitzung liegt dann nur durch Dateirechte (0600) geschützt."
    ok "eingerichtet$([ -f "$(mtg_off_file)" ] && echo " (ausgeschaltet: ghostnode medien-telegram an)")"
    mtg_logged_in || echo "  Weiter: ghostnode medien-telegram login, danach: ghostnode medien-telegram kanaele"
}
mtg_need() { mtg_installed || die "Nicht eingerichtet – zuerst: ghostnode medien-telegram install"; }
mtg_cli() { (cd / && runuser -u "$MTG_USER" -- "$MTG_DIR/venv/bin/python" -I -B "$MTG_DIR/venv/app/cli.py" "$@" --zustand "$MTG_DATA"); }
mtg_secret() {   # Klartext nur auf die Standardausgabe (Pipe zum Programm); gelesen wird als Dienst-Benutzer
    if mtg_file "$MTG_DATA/zugang.cred"; then mtg_as cat -- "$MTG_DATA/zugang.cred" | systemd-creds decrypt --name=zugang - -
    elif mtg_file "$MTG_DATA/zugang.json"; then mtg_as cat -- "$MTG_DATA/zugang.json"
    else return 1; fi
}
mtg_tmp() {   # leere Zwischendatei (0600) im root-eigenen Ordner → Pfad
    [ ! -L "$MTG_TMP" ] && command install -d -m 0700 "$MTG_TMP" && chmod 700 "$MTG_TMP" && mktemp "$MTG_TMP/neu.XXXXXX"
}
mtg_store() {   # mtg_store QUELLE ZIEL – als Dienst-Benutzer schreiben und atomar umbenennen; ein Verweis am Ziel wird abgelehnt
    local ziel=$2
    [ ! -L "$ziel" ] && { [ ! -e "$ziel" ] || [ -f "$ziel" ]; } || return 1
    mtg_as sh -c 'umask 077; set -C; rm -f -- "$1.neu" && cat > "$1.neu" && mv -T -- "$1.neu" "$1"' sh "$ziel" < "$1"
}
mtg_tty() { [ -t 0 ] || [ -n "${MTG_TEST_TTY:-}" ] || die "„$1“ geht nur interaktiv am Terminal."; }
mtg_login() {
    mtg_need; mtg_tty login
    ! mtg_logged_in || die "Es gibt schon eine Sitzung – zuerst: ghostnode medien-telegram abmelden"
    local tmp ziel rc=0
    tmp=$(mtg_tmp) || die "Zwischendatei in $MTG_TMP ließ sich nicht anlegen."
    if mtg_creds_ok; then
        ziel=$MTG_DATA/zugang.cred
        # der Zugang läuft nur durch die Pipe (Deskriptor 3) direkt in die Verschlüsselung; Fragen und Meldungen bleiben am Terminal
        { mtg_cli login --ausgabe-fd 3 3>&1 1>&4 | systemd-creds encrypt --name=zugang - - > "$tmp" && rc=0 || rc=$?; } 4>&1
    else
        ziel=$MTG_DATA/zugang.json
        mtg_cli login --ausgabe-fd 3 3> "$tmp" && rc=0 || rc=$?
    fi
    if [ "$rc" != 0 ] || [ ! -s "$tmp" ]; then rm -f "${tmp:?}"; die "Anmeldung nicht abgeschlossen – nichts gespeichert."; fi
    mtg_store "$tmp" "$ziel" && rc=0 || rc=$?
    rm -f "${tmp:?}"
    [ "$rc" = 0 ] || die "Zugang ließ sich nicht speichern – nichts gespeichert."
    mtg_units && mtg_start || warn "Dienst neu starten: ghostnode medien-telegram an"
    ok "Sitzung gespeichert ($([ "$ziel" = "$MTG_DATA/zugang.cred" ] && echo "mit systemd-creds verschlüsselt" || echo "0600")) – nicht im Backup."
    echo "  Weiter: ghostnode medien-telegram kanaele"
}
mtg_kanaele() {
    mtg_need; mtg_tty kanaele
    mtg_logged_in || die "Nicht angemeldet – zuerst: ghostnode medien-telegram login"
    mtg_cli kanaele --zugang-fd 3 3< <(mtg_secret) || die "Auswahl nicht geändert."
}
mtg_forget() { rm -f "${MTG_DATA:?}/zugang.cred" "${MTG_DATA:?}/zugang.json" "${MTG_DATA:?}/kanaele.json" "${MTG_DATA:?}"/*.neu; }   # rm entfernt nur den Eintrag, folgt keinem Verweis
mtg_abmelden() {
    local a ja=0 lokal=0 ans=''
    mtg_need
    mtg_logged_in || die "Es ist keine Sitzung gespeichert."
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; [ "$a" = --lokal ] && lokal=1; done
    if [ "$ja" != 1 ]; then
        mtg_tty abmelden
        read -r -p "  Sitzung beenden und gespeicherte Dateien samt Kanalauswahl löschen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    if [ "$lokal" != 1 ]; then
        mtg_cli abmelden --zugang-fd 3 3< <(mtg_secret) || die "Telegram hat das Abmelden nicht angenommen – nichts gelöscht. Nur lokal löschen: … abmelden --lokal (dann in Telegram → Geräte beenden)."
    fi
    systemctl stop "$MTG_UNIT.service" >/dev/null 2>&1 || true
    mtg_forget
    mtg_units && mtg_start || true
    ok "Abgemeldet, lokale Dateien gelöscht.$([ "$lokal" = 1 ] && echo " Die Sitzung noch in Telegram → Einstellungen → Geräte beenden.")"
}
mtg_check() {   # aus „ghostnode check“: nur wenn eingerichtet; keine Abfrage bei Telegram
    mtg_installed || return 0
    [ -f "$(mtg_off_file)" ] && { ok "Optionaler Lese-Dienst: ausgeschaltet"; return 0; }
    is_active "$MTG_UNIT.socket" || { fail "Optionaler Lese-Dienst: Anschluss läuft nicht (systemctl status $MTG_UNIT.socket)"; return 0; }
    mtg_logged_in || { warn "Optionaler Lese-Dienst: keine Sitzung (ghostnode medien-telegram login)"; return 0; }
    local rc=0
    mtg_cli status --pruefen >/dev/null 2>&1 && rc=0 || rc=$?
    case "$rc" in
        0) ok "Optionaler Lese-Dienst läuft, Sitzung gültig (Stand des Dienstes)" ;;
        2) warn "Optionaler Lese-Dienst: Sitzung abgelaufen (ghostnode medien-telegram abmelden --lokal, dann login)" ;;
        *) fail "Optionaler Lese-Dienst antwortet nicht (journalctl -u $MTG_UNIT)" ;;
    esac
}
mtg_status() {
    echo "${c_b}Telegram-Medien (nur lesen)${c_0}"
    mtg_installed || { echo "  nicht eingerichtet (ghostnode medien-telegram install)"; return 0; }
    echo "  Version:     Telethon $MTG_VERSION"
    echo "  Anschluss:   $(is_active "$MTG_UNIT.socket" && echo aktiv || echo aus)"
    echo "  Sitzung:     $(mtg_logged_in && echo "gespeichert ($([ -s "$MTG_DATA/zugang.cred" ] && echo "verschlüsselt" || echo "0600"))" || echo "keine – ghostnode medien-telegram login")"
    mtg_cli status $(is_active "$MTG_UNIT.socket" && echo --dienst) || warn "Stand nicht lesbar."
}
mtg_an() { mtg_need; rm -f "$(mtg_off_file)"; mtg_units && mtg_start || die "Einschalten fehlgeschlagen – systemctl status $MTG_UNIT.socket"; ok "eingeschaltet"; }
mtg_aus() { mtg_need; : > "$(mtg_off_file)"; mtg_stop; ok "ausgeschaltet (Sitzung und Auswahl bleiben)"; }
mtg_remove() {
    local a ja=0 ans=''
    [ -d "$MTG_DIR" ] || [ -d "$MTG_DATA" ] || [ -d "$MTG_RUN" ] || [ -f "$MTG_UNIT_DIR/$MTG_UNIT.socket" ] || die "Nicht eingerichtet."
    ! mtg_logged_in || die "Zuerst die Sitzung beenden: ghostnode medien-telegram abmelden"
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    if [ "$ja" != 1 ]; then
        mtg_tty remove
        read -r -p "  Dienst, Programm und Kanalauswahl entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    mtg_stop
    rm -f "${MTG_UNIT_DIR:?}/${MTG_UNIT:?}.socket" "${MTG_UNIT_DIR:?}/${MTG_UNIT:?}.service" "$(mtg_off_file)"
    systemctl daemon-reload 2>/dev/null || true
    [ "$(basename "$MTG_DIR")" = tgmedien ] && rm -rf "${MTG_DIR:?}"
    [ "$(basename "$MTG_DATA")" = ghostnode-tgmedien ] && rm -rf "${MTG_DATA:?}"
    [ "$(basename "$MTG_RUN")" = ghostnode-tgmedien ] && rm -rf "${MTG_RUN:?}"
    [ "$(basename "$MTG_TMP")" = ghostnode-tgmedien-root ] && rm -rf "${MTG_TMP:?}"
    if id -u "$MTG_USER" >/dev/null 2>&1; then userdel "$MTG_USER" >/dev/null 2>&1 || warn "Benutzer $MTG_USER ließ sich nicht entfernen."; fi
    ok "entfernt – „ghostnode update“ richtet es nicht wieder ein."
}
cmd_medien_telegram() {   # ghostnode medien-telegram install|login|kanaele|an|aus|status|abmelden|remove
    local sub='' a
    for a in "${ARGS[@]}"; do [[ "$a" != -* ]] && { sub=$a; break; }; done
    case "${sub:-status}" in
        status) mtg_status ;;
        install|update) mtg_install ;;
        login) mtg_login ;;
        kanaele|kanäle) mtg_kanaele ;;
        an) mtg_an ;;
        aus) mtg_aus ;;
        abmelden|logout) mtg_abmelden ;;
        remove|entfernen) mtg_remove ;;
        *) die "Aufruf: ghostnode medien-telegram [install|login|kanaele|an|aus|status|abmelden [--lokal]|remove] [--ja]" ;;
    esac
}
# <<< gn-tgmedien
