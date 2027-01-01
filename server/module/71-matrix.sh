# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-matrix: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# 💬 GhostChat (optional – „ghostnode matrix install“): eigener Matrix-Homeserver für Gruppenchats. Homeserver Synapse (element-hq, AGPL-3.0-only)
# im offiziellen Abbild, fest mit Tag UND Digest; Web-Client Element Web (AGPL-3.0-only / GPL-3.0-only) als fester Release mit SHA-256.
# Stand 2026-12-20: Synapse v1.167.1 (17.12.2026, Sicherheitsversion: 5 kritische + 1 mittlere Lücke, u. a. GHSA-5932-7xvf-gh5q – deshalb trotz Alter < 2 Wochen),
# Element Web v1.12.38 (17.12.2026, Sicherheitsversion GHSA-4crj-gcvp-hvww, Signatur mit dem Element-Release-Schlüssel 712BFBEE92DCA45252DB17D7C7BE97EFA179B100 geprüft).
# Neuer Stand: Synapse-Tag aus „git ls-remote --tags https://github.com/element-hq/synapse“ (ohne rc), CHANGES.md + docs/upgrade.md lesen,
# Digest des Multi-Arch-Index: Token https://auth.docker.io/token?service=registry.docker.io&scope=repository:matrixdotorg/synapse:pull, dann
# HEAD https://registry-1.docker.io/v2/matrixdotorg/synapse/manifests/<tag> (Accept: application/vnd.oci.image.index.v1+json) → docker-content-digest.
# Element: element-<tag>.tar.gz + .asc von den GitHub-Releases, Signatur gegen https://packages.element.io/element-release-key.asc prüfen,
# sha256sum eintragen. Dann „ghostnode matrix update“ (Backup → neuer Stand). „ghostnode update“ wechselt den Stand NIE von selbst.
MX_VERSION=v1.167.1
MX_IMAGE=docker.io/matrixdotorg/synapse:v1.167.1@sha256:7349ce7195d8154b9aa1ba683cbae695d94b8eae172819bd3b372b94f2eb0550
MX_PG_IMAGE=docker.io/library/postgres:17.12-alpine@sha256:f9cf3e1f0066f0eb0c48707d864f0ac5941e9ff454a072077d97a4d278d07d73   # PostgreSQL-Lizenz (gleiches Abbild wie Mastodon)
MX_ELEMENT_VERSION=v1.12.38
MX_ELEMENT_SHA256=ecd24924da6c39a4d2bd73ec8855f710306435bb578705976fb8e8c8071e133c

# >>> gn-matrix (💬 GhostChat: Synapse auf matrix.<domain>, Element Web auf chat.<domain> – Tests lösen diesen Block heraus: tools/tests/matrix_root_test.sh)
# Eigene Umsetzung nach der offiziellen Doku (nur gelesen, nichts übernommen): Synapse v1.166.0 docs/usage/configuration/config_documentation.md
# (listeners, database, oidc_providers, password_config, federation_domain_whitelist, trusted_key_servers, registration_shared_secret_path),
# docs/admin_api/ (users v2: locked/admin, auth_providers/<idp>/users/<sub>, rooms, register mit HMAC), docs/reverse_proxy.md, docs/delegate.md;
# Quelltext synapse/config/oidc.py (idp_id bekommt „oidc-“ vorn), synapse/handlers/sso.py (Kennung = OIDC-„sub“ in user_external_ids, freier
# Name wird mit Zahl ergänzt); Element Web v1.12.36 docs/config.md + docs/install.md; Matrix-Spezifikation (Server Discovery, .well-known).
#   Adressen    Homeserver matrix.<domain> (--domain=), Web-Client chat.<domain> (--web=) – beide nur beim ersten Einrichten wählbar;
#               Konten heißen @name:<domain> (server_name = Hauptdomain, fest für immer) – /.well-known/matrix/* liefert die Webseite (matrixwk.php)
#   Betrieb     Docker Compose (offizielle, unveränderte Abbilder), Projekt ghostnode-matrix, Dienst ghostnode-matrix.service, Port 127.0.0.1:18130;
#               PostgreSQL im eigenen Container (eigene Datenbank „synapse“, eigener Benutzer, nur im internen Netz)
#   Anmeldung   nur „Mit GhostNode anmelden“ (OIDC der Webseite, App „matrix“, Recht chat.access); eigene Registrierung und Passwörter aus.
#               Abgleich alle 5 min: Konten ohne Recht → in Synapse gesperrt („locked“, Sitzungen wirkungslos), mit Recht wieder frei (nur selbst
#               gesperrte); RootAdmins der Webseite → Synapse-Admin (nur über die OIDC-Zuordnung, entzogen wird nur selbst vergebenes) – und nur,
#               wer selbst durchs 🔞-Tor käme (Verified 18+, 2FA; tools/sso-admin.php ssoa_matrix_admin_ok, Besitzerin 2026-12-13 „A“)
#   System      lokales Admin-Konto „gnsystem“ (über das gemeinsame Geheimnis angelegt, Passwort zufällig und verworfen) – nur sein Token
#               (in $MX_ENV) spricht die Admin-Schnittstelle an; /_synapse/admin ist von außen nie erreichbar
#   Föderation  Standard AUS (federation_domain_whitelist: [] + kein Federation-Listener + nginx 404). --foederation=an [--erlaubt=a.org,b.org]
#               = Delegation über /.well-known/matrix/server auf matrix.<domain>:443 – Port 8448 bleibt zu; trusted_key_servers: [] (nie matrix.org)
#   Jugendfrei  allgemein ja; öffentliche Raumliste nur durch Admins (Synapse-Standard); Not-Aus der Webseite → nginx 503 (1 min).
#               Einzige Ausnahme: 🔞 GhostStrip Chat (eigener Space, nur Einladung durch gnsystem, Abgleich jede Minute – Abschnitt unten, CHANGELOG-NSFW.md)
#   Backup      Hook in /etc/ghostnode/backup.d: pg_dump + Signaturschlüssel/homeserver.yaml/Medien + Einstellungen (verschlüsselt ghostnode-backup)
#   Geheimnisse nie in argv, nie im Protokoll, nie im Stand für die Webseite; nur $MX_ENV (0640 root), $MX_DB_ENV (0600) und homeserver.yaml (0600, UID 991)
MX_REPO=${MX_REPO:-docker.io/matrixdotorg/synapse}
MX_ELEMENT_URL=${MX_ELEMENT_URL:-https://github.com/element-hq/element-web/releases/download}
MX_CONF=${MX_CONF:-$CONF_DIR/matrix.conf}
MX_ENV=${MX_ENV:-$CONF_DIR/matrix.env}
MX_DB_ENV=${MX_DB_ENV:-$CONF_DIR/matrix-db.env}
MX_STATE=${MX_STATE:-/var/lib/ghostnode/matrix.json}
MX_SAFETY=${MX_SAFETY:-/var/lib/ghostnode/safety.json}
MX_LOG=${MX_LOG:-/var/log/ghostnode-matrix.log}
MX_COMPOSE_DIR=${MX_COMPOSE_DIR:-/opt/ghostnode/matrix}
MX_DATA=${MX_DATA:-/var/lib/ghostnode-matrix}
MX_HOME=${MX_HOME:-$MX_DATA/gn}                       # Marken + Abgleich-Stand (0700 root)
MX_WEB_ROOT=${MX_WEB_ROOT:-/var/www/ghostnode-chat}   # Element Web (statisch, root:root, nur lesbar)
MX_UNIT_DIR=${MX_UNIT_DIR:-/etc/systemd/system}
MX_NGINX_DIR=${MX_NGINX_DIR:-/etc/nginx}
MX_LE_LIVE=${MX_LE_LIVE:-/etc/letsencrypt/live}
MX_BACKUPS=${MX_BACKUPS:-/var/backups/ghostnode}
MX_BACKUP_BIN=${MX_BACKUP_BIN:-/usr/local/sbin/ghostnode-backup}
MX_LOCK=${MX_LOCK:-/run/ghostnode-matrix.lock}
MX_TOOL=${MX_TOOL:-tools/matrix-oidc.php}
MX_PORT=${MX_PORT:-18130}
MX_UNIT=ghostnode-matrix
MX_PROJECT=ghostnode-matrix
MX_SITE=ghostnode-matrix.conf
MX_PG_DIR=postgres17
MX_DB_NAME=synapse
MX_DB_USER=synapse
MX_UID=991                                            # Benutzer im Synapse-Abbild (UID/GID 991)
MX_IDP=ghostnode                                      # idp_id → auth_provider „oidc-ghostnode“ (nie ändern: Konten hängen daran)
MX_BOT=gnsystem
MX_MOD_DIR=${MX_MOD_DIR:-$MX_DATA/synapse/gnmod}       # 💬 Synapse-Modul gn_raumrechte (root, nur lesbar) – im Container /data/gnmod
MX_RAUM_LISTE=${MX_RAUM_LISTE:-$MX_MOD_DIR/raum-erlaubt.json}   # Erlaubt-Liste „Räume erstellen“ (chat.create), schreibt der Abgleich alle 5 min
MX_SYNC_MAX=${MX_SYNC_MAX:-25}                        # mehr Sperren ohne Recht auf einmal → nichts tun (Schutz bei falscher Antwort der Webseite)
MX_CONF_VARS=(MX_HOST MX_WEB_HOST MX_SERVER_NAME MX_INSTALLED MX_IMAGE_RUN MX_ELEMENT_RUN MX_FED MX_FED_ALLOW MX_SSO MX_UPLOAD_MB MX_BOT_ID MX_CALLS MX_E2E MX_INTEG MX_EXT MX_DIR MX_STD_ID MX_STD_AUTO MX_BOTR MX_BOTR_ALT MX_IPS_DAYS MX_RET_REMOTE_DAYS MX_RET_MEDIA_DAYS MX_RET_MSG_DAYS)
MX_ENV_VARS=(MX_DB_PASS MX_MACAROON MX_FORM MX_OIDC_CLIENT_ID MX_OIDC_SECRET MX_ADMIN_TOKEN)

mx_installed() { [ -f "$MX_CONF" ]; }

# ---- 🔐 Verschlüsselung neuer Räume (Besitzerin 2026-12-13): „ghostnode matrix update --verschluesselung=alle|privat“, bleibt bei späteren Updates
#   privat (Standard) = encryption_enabled_by_default_for_room_type: invite – private Räume und Direktnachrichten Ende-zu-Ende-verschlüsselt
#   alle              = …: all – JEDER neue Raum verschlüsselt (auch öffentliche); Brücken (Discord/Telegram) gehen dann nur in Räumen, die bewusst
#                       unverschlüsselt angelegt werden. Bestehende Räume bleiben, wie sie sind; in einem Raum lässt sich Verschlüsselung nie abschalten.
mx_e2e_ok() { case "${1:-}" in alle|privat) return 0 ;; esac; return 1; }
mx_e2e_room_type() { [ "${MX_E2E:-privat}" = alle ] && echo all || echo invite; }
# ---- 🧩 Integrations-Manager (Besitzerin 2026-12-13/-19): „ghostnode matrix erweiterungen ghostextensions|scalar|aus|status [--ja]“
#   ghostextensions (Standard) = eigener Dienst GhostExtensions auf der Hauptdomain (ghostext.php, inc/modules/ghostext.php, Plan
#         docs/ghostextensions-plan.md): Element ruft https://<domain>/_matrix/integrations/v1 (REST) und /ghostext.php (Oberfläche); keine Daten
#         an Dritte. Die Webseite prüft OpenID-Tokens nur lokal über openid/userinfo (Listener-Ressource „openid“, auch ohne Föderation).
#   scalar = Element Web nutzt „Scalar“ von Element (New Vector Ltd., UK) – gehostet bei Amazon Web Services (scalar.vector.im → AWS eu-central-1,
#         Frankfurt; Amazon ist ein US-Unternehmen → CLOUD Act). Beim Öffnen bekommt Scalar Konto-ID, Raum-ID und ein Scalar-Token; Widgets laden
#         fremde Seiten. Darum: nur root, Warnung + Bestätigung (oder --ja); Not-Aus schaltet Scalar AB (→ GhostExtensions).
#   aus  = kein Manager, keine Widgets.
#   Alter Name „integrationen an|aus“: an = scalar, aus = aus. MX_INTEG bleibt (1 = scalar) für ältere Stände/Anzeige.
#   🔞: Element kann den Manager nicht je Raum sperren – der 🔞-Abgleich (MX_STRIP_PY) löscht jede Minute alle Widget-Zustände in 🔞-Räumen;
#   GhostExtensions selbst bietet dort nichts an (fail closed über die Ausschluss-Liste).
mx_ext_ok() { case "${1:-}" in ghostextensions|scalar|aus) return 0 ;; esac; return 1; }
mx_integ_on() { [ "${MX_EXT:-}" = scalar ] && [ ! -f "$MX_HOME/panik-down" ] && [ "${MX_NOTAUS:-0}" != 1 ]; }   # externer Dienst Scalar aktiv
mx_gx_on() { [ "${MX_EXT:-ghostextensions}" = ghostextensions ]; }   # GhostExtensions (bei Not-Aus pausiert die Webseite selbst; nginx sperrt GhostChat ganz)
mx_integ_apply() {   # config.json von Element neu (ohne Download)
    local d=$MX_WEB_ROOT/current; [ -d "$d" ] || return 0
    mx_element_json > "$d/config.json.tmp" && chmod 644 "$d/config.json.tmp" && mv -f "$d/config.json.tmp" "$d/config.json"
}
mx_integ_text() {
    if mx_integ_on; then echo 'Scalar – externer Dienst (Element, Hosting AWS/USA-Konzern → CLOUD Act): Raum-/Kontodaten gehen dorthin; 🔞-Räume ohne Widgets, den Manager selbst sperrt Element dort aber nicht'
    elif mx_gx_on; then echo 'GhostExtensions – eigener Dienst (Standard; keine Daten an Dritte, keine Erweiterungen in 🔞-Räumen)'
    else echo 'aus – keine Widgets/Integrationen'; fi
}
mx_ext_web() {   # Webseite über den Modus informieren (tools/matrix-oidc.php erweiterungen) – ohne Webseite auf diesem Server nur Warnung
    want web 2>/dev/null || return 0
    [ -f "$WEB_DIR/$MX_TOOL" ] || return 0
    local a=(erweiterungen --an=0)
    mx_gx_on && a=(erweiterungen --an=1 "--servername=$MX_SERVER_NAME" "--lokal=http://127.0.0.1:$MX_PORT" "--web=https://$MX_WEB_HOST" "--seite=https://${DOMAIN:-$MX_SERVER_NAME}")
    mx_web php "$WEB_DIR/$MX_TOOL" "${a[@]}" >/dev/null 2>>"$MX_LOG" || { warn "GhostExtensions: Webseite nicht umgestellt (Protokoll: $MX_LOG) – zuerst: ghostnode update"; return 1; }
}
mx_ext_apply() {   # homeserver.yaml (Widget-Regel des Moduls gn_raumrechte) + config.json von Element; Synapse nur bei Änderung neu (unter $MX_LOCK)
    mx_files
    mx_integ_apply || warn "config.json von Element nicht geschrieben."
    if [ "${MX_HS_CHANGED:-0}" = 1 ] && [ -f "$MX_COMPOSE_DIR/docker-compose.yml" ]; then mx_log mx_dc restart synapse || warn "Synapse-Neustart fehlgeschlagen – ghostnode matrix logs"; fi
}
mx_ext_set() {   # mx_ext_set MODUS – speichern, Synapse-Modul + Element-Konfiguration + Webseite + Stand
    MX_EXT=$1; MX_INTEG=$([ "$1" = scalar ] && echo 1 || echo 0); mx_save
    mx_mit_sperre mx_ext_apply || warn "Widget-Regel/Element-Konfiguration nicht übernommen (Sperre belegt?) – erneut versuchen."
    mx_ext_web || true; mx_state || true
}
mx_integ_cmd() {   # ghostnode matrix erweiterungen ghostextensions|scalar|aus|status [--ja]  (alt: integrationen an|aus|status)
    mx_installed || die "GhostChat ist nicht eingerichtet."
    mx_load
    local sub=${ARGS[1]:-status} a ja=${YES:-0} ans
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    case "$sub" in an|ein) sub=scalar ;; ghostext|eigen) sub=ghostextensions ;; esac
    case "$sub" in
        status) echo "🧩 Integrations-Manager: $(mx_integ_text)" ;;
        scalar)
            [ -f "$MX_HOME/panik-down" ] && die "Not-Aus ist an – der externe Integrations-Manager bleibt aus."
            echo "  ⚠ Scalar ist ein EXTERNER Dienst: Element „Scalar“ (New Vector Ltd., UK), gehostet bei Amazon Web Services"
            echo "    (US-Konzern – CLOUD Act/FISA). Wer ihn in GhostChat öffnet, schickt Konto-ID, Raum-ID und ein Zugangs-Token an Scalar; Widgets"
            echo "    laden fremde Seiten. In 🔞-Räumen gibt es keine Widgets (setzen darf sie dort nur das System, der Abgleich entfernt sie jede Minute) –"
            echo "    Element sperrt den Manager aber nicht je Raum: öffnet ihn jemand IN einem 🔞-Raum, erfährt Scalar dessen Raum-ID. Not-Aus schaltet ihn aus."
            echo "    Eigener Dienst ohne diese Nachteile: ghostnode matrix erweiterungen ghostextensions"
            if [ "$ja" != 1 ]; then
                [ -t 0 ] || die "Zum Einschalten bitte im Terminal bestätigen oder --ja angeben."
                read -r -p "  Externen Integrations-Manager einschalten? Tippe EXTERN: " ans; [ "$ans" = EXTERN ] || die "Abgebrochen."
            fi
            mx_ext_set scalar
            ok "Integrations-Manager: Scalar (externer Dienst von Element) – zurück: ghostnode matrix erweiterungen ghostextensions" ;;
        ghostextensions) mx_ext_set ghostextensions; ok "Integrations-Manager: GhostExtensions (eigener Dienst auf https://${DOMAIN:-$MX_SERVER_NAME}/ghostext.php)" ;;
        aus) mx_ext_set aus; ok "Integrations-Manager aus (keine Widgets/Integrationen in Element)" ;;
        *) die "Aufruf: ghostnode matrix erweiterungen ghostextensions|scalar|aus|status [--ja] – 🧩 Integrations-Manager (Standard GhostExtensions; scalar = externer Dienst)" ;;
    esac
}
# ---- 📖 Raumverzeichnis: wer einen Raum veröffentlichen darf (Element: „Raum im Raumverzeichnis veröffentlichen“). Eigene Umsetzung.
# Gelesen (nichts übernommen) in Synapse v1.166.0: synapse/config/room_directory.py (is_publishing_room_allowed: erste passende Regel gilt; keine Regel
#   oder keine Übereinstimmung = verboten) und synapse/handlers/directory.py (edit_published_room_list prüft die Regeln für JEDEN Nutzer – Server-Admins
#   sind hier NICHT ausgenommen). Darum: „alle“ = user_id "@*:<server_name>" (nur Konten dieses Servers, nie Föderation),
#   „admins“ = der Systembenutzer + die über GhostNode vergebenen Server-Admins (Stand des Abgleichs, wirksam nach „ghostnode matrix update“), „aus“ = nie.
#   🔞-Räume: bleiben nie im Verzeichnis – der Abgleich (MX_STRIP_PY) setzt sie jede Minute zurück.
mx_dir_ok() { case "${1:-}" in alle|admins|aus) return 0 ;; esac; return 1; }
mx_dir_text() { case "${MX_DIR:-alle}" in aus) echo 'aus – niemand darf Räume im Raumverzeichnis veröffentlichen' ;; admins) echo 'nur Server-Admins (GhostNode-Admins + Systembenutzer)' ;; *) echo 'alle Konten dieses Servers (🔞-Räume nie)' ;; esac; }
mx_dir_yaml() {   # Block room_list_publication_rules für homeserver.yaml
    local d=${MX_DIR:-alle} u uids=""
    echo "room_list_publication_rules:"
    case "$d" in
        alle) printf '  - user_id: "@*:%s"\n    alias: "*"\n    room_id: "*"\n    action: allow\n' "$MX_SERVER_NAME" ;;
        admins)
            uids="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}"
            if declare -F sso_state_get sso_json >/dev/null; then
                uids+=" $(sso_json "$(sso_state_get matrix '{"managed":[]}')" managed 2>/dev/null | tr -d '[]"' | tr ',' ' ')"
            fi
            for u in $uids; do
                [[ "$u" =~ ^@[a-zA-Z0-9._=/+-]{1,255}:[a-z0-9.-]{1,200}$ ]] || continue
                printf '  - user_id: "%s"\n    alias: "*"\n    room_id: "*"\n    action: allow\n' "$u"
            done ;;
    esac
    printf '  - user_id: "*"\n    alias: "*"\n    room_id: "*"\n    action: deny\n'
}
# ---- 🧹 Aufbewahrung (Datenschutz): „ghostnode matrix aufbewahrung“. Schlüssel aus der Synapse-Doku v1.167.1 (config_documentation.md:
#   user_ips_max_age, media_retention, retention; message_retention_policies.md) – nur gelesen. Standard: IPs 7 Tage, Kopien fremder Medien 90 Tage.
#   Eigene Medien und Nachrichten der Mitglieder werden NIE gelöscht, außer die Besitzerin schaltet es ausdrücklich ein (dann endgültig).
mx_ret_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,3}$ ]] && [ "$1" -ge "$2" ] && [ "$1" -le "$3" ]; }
mx_ret_yaml() {   # Zeilen für homeserver.yaml
    local r=${MX_RET_REMOTE_DAYS:-90} m=${MX_RET_MEDIA_DAYS:-0} n=${MX_RET_MSG_DAYS:-0}
    echo "user_ips_max_age: ${MX_IPS_DAYS:-7}d"
    if [ "$r" != 0 ] || [ "$m" != 0 ]; then
        echo "media_retention:"
        [ "$r" = 0 ] || echo "  remote_media_lifetime: ${r}d"
        [ "$m" = 0 ] || echo "  local_media_lifetime: ${m}d"
    fi
    if [ "$n" != 0 ]; then
        printf 'retention:\n  enabled: true\n  default_policy:\n    max_lifetime: %sd\n  allowed_lifetime_max: %sd\n' "$n" "$n"
    fi
}
mx_ret_status() {
    echo "🧹 Aufbewahrung in GhostChat:"
    echo "  IP-Adressen/„zuletzt gesehen“: ${MX_IPS_DAYS:-7} Tage"
    echo "  Kopien von Medien fremder Server: $([ "${MX_RET_REMOTE_DAYS:-90}" = 0 ] && echo 'werden nicht gelöscht' || echo "${MX_RET_REMOTE_DAYS:-90} Tage ohne Abruf")"
    echo "  Eigene Medien der Mitglieder: $([ "${MX_RET_MEDIA_DAYS:-0}" = 0 ] && echo 'bleiben (Löschfrist aus)' || echo "⚠ ${MX_RET_MEDIA_DAYS} Tage ohne Abruf, dann endgültig gelöscht")"
    echo "  Nachrichten: $([ "${MX_RET_MSG_DAYS:-0}" = 0 ] && echo 'bleiben (Löschfrist aus)' || echo "⚠ älter als ${MX_RET_MSG_DAYS} Tage werden endgültig gelöscht")"
}
mx_ret_cmd() {   # ghostnode matrix aufbewahrung [status|ips TAGE|fremdmedien TAGE|aus|medien TAGE|aus|nachrichten TAGE|aus] [--ja]
    local usage="Aufruf: ghostnode matrix aufbewahrung [status|ips TAGE|fremdmedien TAGE|aus|medien TAGE|aus|nachrichten TAGE|aus] [--ja] – 🧹 Löschfristen (medien/nachrichten: Standard aus, 7–3650 Tage)"
    mx_installed || die "GhostChat ist nicht eingerichtet – zuerst: ghostnode matrix install"
    mx_load
    local a ja=${YES:-0} w=() ans sub v var min=1 max=3650 was=""
    for a in "${ARGS[@]:1}"; do case "$a" in --ja) ja=1 ;; --yes) ;; *) w+=("$a") ;; esac; done
    sub=${w[0]:-status}; v=${w[1]:-}
    [ "$sub" = status ] && { [ "${#w[@]}" -le 1 ] || die "$usage"; mx_ret_status; return 0; }
    [ "${#w[@]}" -eq 2 ] || die "$usage"
    case "$sub" in
        ips) var=MX_IPS_DAYS; max=365; [ "$v" != aus ] || die "IP-Adressen werden immer gelöscht – Tage angeben (1–365)." ;;
        fremdmedien) var=MX_RET_REMOTE_DAYS ;;
        medien) var=MX_RET_MEDIA_DAYS; min=7; was="alle von Mitgliedern hochgeladenen Bilder, Dateien und Profilbilder, die $v Tage nicht abgerufen wurden" ;;
        nachrichten) var=MX_RET_MSG_DAYS; min=7; was="alle Nachrichten aller Räume (auch Direktnachrichten), die älter als $v Tage sind – auch die schon vorhandenen" ;;
        *) die "$usage" ;;
    esac
    if [ "$v" = aus ]; then v=0
    else
        mx_ret_ok "$v" "$min" "$max" || die "Tage ungültig: „$v“ ($min–$max) – nichts verändert."
        if [ -n "$was" ]; then
            echo "  ⚠ Damit löscht GhostChat ${was}. Das ist ENDGÜLTIG und lässt sich nicht zurückholen"
            echo "    (höchstens aus einem Server-Backup, solange eines von vorher aufbewahrt wird)."
            if [ "$ja" != 1 ]; then
                [ -t 0 ] || die "Zum Einschalten bitte im Terminal bestätigen oder --ja angeben – nichts verändert."
                read -r -p "  Wirklich einschalten? Tippe LOESCHEN: " ans; [ "$ans" = LOESCHEN ] || die "Abgebrochen – nichts verändert."
            fi
        fi
    fi
    printf -v "$var" '%s' "$v"; mx_save
    mx_mit_sperre mx_ret_apply || warn "Noch nicht übernommen (Sperre belegt?) – wirkt beim nächsten ghostnode update."
    mx_ret_status
}
mx_ret_apply() {   # homeserver.yaml neu; Synapse liest sie nur beim Start
    mx_files
    if [ "${MX_HS_CHANGED:-0}" = 1 ] && [ -f "$MX_COMPOSE_DIR/docker-compose.yml" ]; then mx_log mx_dc restart synapse || warn "Synapse-Neustart fehlgeschlagen – ghostnode matrix logs"; fi
}
mx_e2e_text() { [ "${MX_E2E:-privat}" = alle ] && echo 'alle neuen Räume Ende-zu-Ende-verschlüsselt (Brücken nur in bewusst unverschlüsselt angelegten Räumen)' || echo 'private Räume + Direktnachrichten Ende-zu-Ende-verschlüsselt (Standard)'; }
mx_dom_ok() { [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ]; }
mx_host_ok() { mx_dom_ok "${1:-}" && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]; }   # eigene Subdomain, nie die Hauptdomain
mx_img_ok() { [[ "${1:-}" =~ ^[a-z0-9.-]+(/[a-z0-9._-]+)+:v[0-9]{1,2}\.[0-9]{1,4}\.[0-9]{1,3}@sha256:[0-9a-f]{64}$ ]]; }
mx_allow_ok() {   # Komma-Liste von Domains (höchstens 50), leer = ok
    local d n=0; [ -z "${1:-}" ] && return 0
    [ "${#1}" -le 4000 ] || return 1
    IFS=, read -ra _mx_a <<<"$1"
    for d in "${_mx_a[@]}"; do mx_dom_ok "$d" || return 1; n=$((n + 1)); done
    [ "$n" -le 50 ]
}
mx_load() {
    # shellcheck source=/dev/null
    if [ -f "$MX_CONF" ] && conf_source_ok "$MX_CONF"; then . "$MX_CONF"; fi
    if [ ! -f "$MX_CONF" ]; then   # Adressen nur beim ersten Einrichten
        [ -n "${MX_WANT_HOST:-}" ] && MX_HOST=$MX_WANT_HOST
        [ -n "${MX_WANT_WEB:-}" ] && MX_WEB_HOST=$MX_WANT_WEB
    fi
    MX_HOST=${MX_HOST:-matrix.${DOMAIN:-example.org}}; MX_WEB_HOST=${MX_WEB_HOST:-chat.${DOMAIN:-example.org}}
    MX_SERVER_NAME=${MX_SERVER_NAME:-${DOMAIN:-example.org}}   # fest ab dem ersten Einrichten (Matrix-IDs @name:<server_name>)
    [ "${MX_FED:-0}" = 1 ] || MX_FED=0                         # Föderation: Standard AUS
    mx_allow_ok "${MX_FED_ALLOW:-}" || MX_FED_ALLOW=""
    [[ "${MX_UPLOAD_MB:-}" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$MX_UPLOAD_MB" -le 200 ] || MX_UPLOAD_MB=50
    [ "${MX_SSO:-0}" = 1 ] || MX_SSO=0
    [ "${MX_CALLS:-1}" = 0 ] || MX_CALLS=1                     # 📞 Anrufe 1:1: Standard AN (wirksam nur mit eigenem TURN-Server – Abschnitt „Anrufe“)
    mx_dir_ok "${MX_DIR:-}" || MX_DIR=alle                     # 📖 Raumverzeichnis: Standard „alle“ (Konten dieses Servers)
    mx_e2e_ok "${MX_E2E:-}" || MX_E2E=privat                   # 🔐 Verschlüsselung neuer Räume: Standard „privat“
    [ "${MX_INTEG:-0}" = 1 ] || MX_INTEG=0                     # 🧩 alter Schalter (1 = Scalar) – nur noch für die Übernahme
    if ! mx_ext_ok "${MX_EXT:-}"; then [ "$MX_INTEG" = 1 ] && MX_EXT=scalar || MX_EXT=ghostextensions; fi   # 🧩 Standard: GhostExtensions
    MX_INTEG=$([ "$MX_EXT" = scalar ] && echo 1 || echo 0)
    mx_std_id_ok "${MX_STD_ID:-}" || MX_STD_ID=""               # 🏠 Standard-Space (Raum-ID) – Konten treten automatisch bei, wenn MX_STD_AUTO=1
    [ "${MX_STD_AUTO:-0}" = 1 ] && [ -n "$MX_STD_ID" ] || MX_STD_AUTO=0
    mx_ret_ok "${MX_IPS_DAYS:-}" 1 365 || MX_IPS_DAYS=7                                    # 🧹 Aufbewahrung (Abschnitt „gn-matrix aufbewahrung“)
    [ "${MX_RET_REMOTE_DAYS:-}" = 0 ] || mx_ret_ok "${MX_RET_REMOTE_DAYS:-}" 1 3650 || MX_RET_REMOTE_DAYS=90
    mx_ret_ok "${MX_RET_MEDIA_DAYS:-}" 7 3650 || MX_RET_MEDIA_DAYS=0                        # eigene Medien: nur ausdrücklich
    mx_ret_ok "${MX_RET_MSG_DAYS:-}" 7 3650 || MX_RET_MSG_DAYS=0                            # Nachrichten: nur ausdrücklich
    mx_img_ok "${MX_IMAGE_RUN:-}" || MX_IMAGE_RUN=""
    [[ "${MX_ELEMENT_RUN:-}" =~ ^v[0-9]{1,2}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || MX_ELEMENT_RUN=""
    [[ "${MX_BOT_ID:-}" =~ ^@[a-z0-9._=-]{1,64}:[a-z0-9.-]{1,200}$ ]] || MX_BOT_ID=""
    [[ "${MX_BOTR:-}" =~ ^@[a-z0-9._=/+-]{1,255}:[a-z0-9.-]{1,200}$ ]] || MX_BOTR=""           # 🤖 Bot-Räume („ghostnode bot raeume“)
    MX_BOTR_ALT=$(mx_botr_ids "${MX_BOTR_ALT:-}")
    mx_log_init
    return 0
}
mx_botr_ids() {   # mx_botr_ids "ID …" → nur gültige Matrix-IDs, ohne Doppelte, mit Leerzeichen getrennt
    local x out=" "
    local -a a=()
    read -r -a a <<<"$1"
    for x in "${a[@]}"; do [[ "$x" =~ ^@[a-z0-9._=/+-]{1,255}:[a-z0-9.-]{1,200}$ ]] && [[ "$out" != *" $x "* ]] && out+="$x "; done
    out=${out# }; printf '%s' "${out% }"
}
mx_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MX_CONF" "${MX_CONF_VARS[@]}"; chmod 640 "$MX_CONF"; }
mx_log() { ( umask 077; "$@" >>"$MX_LOG" 2>&1 ); }   # Ausgaben nur ins Protokoll (0600)
mx_log_init() { [ -e "$MX_LOG" ] || ( umask 077; : >> "$MX_LOG" ) 2>/dev/null; chmod 600 "$MX_LOG" 2>/dev/null || true; }   # auch „2>>$MX_LOG“ anderer Befehle schreibt nie in eine lesbare Datei
mx_dc() { docker compose -p "$MX_PROJECT" -f "$MX_COMPOSE_DIR/docker-compose.yml" "$@"; }
mx_hex() { od -An -tx1 -N"$1" /dev/urandom | tr -d ' \n'; }

# ---- Geheimnisse ($MX_ENV, 0640 root:root): nur über diese Funktionen – Werte nie als Programm-Argument
mx_env_get() { [ -f "$MX_ENV" ] || return 0; sed -n "s/^$1='\\(.*\\)'\$/\\1/p" "$MX_ENV" | tail -n 1; }
mx_env_set() {   # mx_env_set SCHLÜSSEL=WERT … (Shell-Funktion – kein neuer Prozess, nichts in argv)
    # shellcheck disable=SC2034   # werden über "${MX_ENV_VARS[@]}" (save_kv) gelesen
    local MX_DB_PASS MX_MACAROON MX_FORM MX_OIDC_CLIENT_ID MX_OIDC_SECRET MX_ADMIN_TOKEN kv k
    for k in "${MX_ENV_VARS[@]}"; do printf -v "$k" '%s' "$(mx_env_get "$k")"; done
    for kv in "$@"; do k=${kv%%=*}; case " ${MX_ENV_VARS[*]} " in *" $k "*) printf -v "$k" '%s' "${kv#*=}" ;; *) die "Unbekannter Schlüssel $k" ;; esac; done
    install -d -m 0750 "$CONF_DIR"
    ( umask 027; save_kv "$MX_ENV" "${MX_ENV_VARS[@]}" ); chmod 640 "$MX_ENV"; chown root:root "$MX_ENV" 2>/dev/null || true
}
mx_env_ensure() {   # Datenbank-Passwort, Macaroon- und Formular-Schlüssel einmal erzeugen (nie überschrieben); Compose-Datei der Datenbank (0600)
    local k
    for k in MX_DB_PASS MX_MACAROON MX_FORM; do [[ "$(mx_env_get "$k")" =~ ^[0-9a-f]{64}$ ]] || mx_env_set "$k=$(mx_hex 32)"; done
    ( umask 077; printf '%s\n' "# erzeugt von ghostnode-root.sh – PostgreSQL für GhostChat (nur root, nie ins Git)" "POSTGRES_USER=$MX_DB_USER" "POSTGRES_DB=$MX_DB_NAME" \
        "POSTGRES_PASSWORD=$(mx_env_get MX_DB_PASS)" "POSTGRES_INITDB_ARGS=--encoding=UTF8 --lc-collate=C --lc-ctype=C" > "$MX_DB_ENV.tmp" )
    chmod 600 "$MX_DB_ENV.tmp"; chown root:root "$MX_DB_ENV.tmp" 2>/dev/null || true; mv -f "$MX_DB_ENV.tmp" "$MX_DB_ENV"
}

# ---- feste Werte prüfen (ohne gültigen Pin wird nichts installiert)
mx_pins_ok() {
    local bad=0
    [[ "${MX_VERSION:-}" =~ ^v[0-9]{1,2}\.[0-9]{1,4}\.[0-9]{1,3}$ ]] || { echo "  ✖ MX_VERSION ungültig: ${MX_VERSION:-leer}" >&2; bad=1; }
    { mx_img_ok "${MX_IMAGE:-}" && [[ "$MX_IMAGE" == "$MX_REPO:$MX_VERSION@sha256:"* ]]; } || { echo "  ✖ MX_IMAGE nicht fest (offizielles Abbild $MX_REPO, Tag $MX_VERSION + Digest nötig)" >&2; bad=1; }
    [[ "${MX_PG_IMAGE:-}" =~ ^docker\.io/library/postgres:[0-9]{2}\.[0-9]{1,2}-alpine@sha256:[0-9a-f]{64}$ ]] || { echo "  ✖ MX_PG_IMAGE nicht fest (Tag + Digest nötig)" >&2; bad=1; }
    [[ "${MX_ELEMENT_VERSION:-}" =~ ^v[0-9]{1,2}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ MX_ELEMENT_VERSION ungültig" >&2; bad=1; }
    [[ "${MX_ELEMENT_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || { echo "  ✖ MX_ELEMENT_SHA256 ungültig (64 Hex-Zeichen nötig)" >&2; bad=1; }
    [ "${MX_ELEMENT_URL:-}" = https://github.com/element-hq/element-web/releases/download ] || { echo "  ✖ MX_ELEMENT_URL ist nicht die offizielle Quelle" >&2; bad=1; }
    return $bad
}
mx_img() { echo "${MX_IMAGE_RUN:-$MX_IMAGE}"; }      # Abbild, das läuft (Wechsel nur mit „ghostnode matrix update“)
mx_run_version() { local i; i=$(mx_img); i=${i%@*}; echo "${i##*:}"; }
mx_element_ver() { echo "${MX_ELEMENT_RUN:-$MX_ELEMENT_VERSION}"; }

# ---- erzeugte Dateien (nur Text – geschrieben von mx_files)
mx_compose_yml() {
    local mxb_svc=""   # 🔗 Brücken-Dienste (Block „gn-matrixbruecke“) – ohne Brücken bleibt der Text unverändert
    if declare -F mxb_compose_services >/dev/null; then mxb_svc=$(mxb_compose_services); [ -z "$mxb_svc" ] || mxb_svc+=$'\n'; fi
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat: Synapse $(mx_run_version) für @…:$MX_SERVER_NAME (nicht von Hand ändern; wird bei install/update neu geschrieben)
# Port nur an 127.0.0.1 – von außen geht es nur über nginx (HTTPS). Daten: $MX_DATA (bleibt bei update/remove).
name: $MX_PROJECT
services:
  db:
    image: $MX_PG_IMAGE
    restart: always
    shm_size: 256mb
    env_file: $MX_DB_ENV
    networks: [internal_network]
    healthcheck:
      test: ['CMD', 'pg_isready', '-U', '$MX_DB_USER', '-d', '$MX_DB_NAME']
    volumes:
      - $MX_DATA/$MX_PG_DIR:/var/lib/postgresql/data
  synapse:
    image: $(mx_img)
    restart: always
    environment:
      SYNAPSE_CONFIG_PATH: /data/homeserver.yaml
      PYTHONPATH: /data/gnmod
    networks: [external_network, internal_network]
    extra_hosts:
      - "${DOMAIN:-$MX_SERVER_NAME}:host-gateway"
    ports:
      - '127.0.0.1:$MX_PORT:8008'
    depends_on: [db]
    volumes:
      - $MX_DATA/synapse:/data
${mxb_svc}networks:
  external_network:
  internal_network:
    internal: true
EOF
}
mx_hs_yaml() {   # homeserver.yaml – enthält Geheimnisse (Datei 0600, Besitzer UID 991); Werte vorher geprüft (Hex/Hosts)
    local res='[client, openid]' fed='' oidc='' sec   # openid: nur /_matrix/federation/v1/openid/userinfo (🧩 GhostExtensions, lokal; nginx gibt ihn ohne Föderation nicht heraus)
    if [ "${MX_FED:-0}" = 1 ]; then
        res='[client, federation]'
        if [ -n "${MX_FED_ALLOW:-}" ]; then fed=$'federation_domain_whitelist:\n'; local d; IFS=, read -ra _mx_a <<<"$MX_FED_ALLOW"; for d in "${_mx_a[@]}"; do fed+="  - \"$d\""$'\n'; done; fi
    else fed=$'federation_domain_whitelist: []\n'; fi
    sec=$(mx_env_get MX_OIDC_SECRET)
    local mxb_as=""   # 🔗 Appservice-Registrierungen der Brücken (Block „gn-matrixbruecke“) – ohne Brücken bleibt der Text unverändert
    if declare -F mxb_hs_yaml >/dev/null; then mxb_as=$(mxb_hs_yaml); [ -z "$mxb_as" ] || mxb_as+=$'\n'; fi
    local std; std=$(mx_std_yaml); [ -z "$std" ] || std+=$'\n'   # 🏠 Standard-Space: ohne Einrichtung bleibt der Text unverändert
    if [ "${MX_SSO:-0}" = 1 ] && [[ "$(mx_env_get MX_OIDC_CLIENT_ID)" =~ ^gnc_[0-9a-f]{24}$ ]] && [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]]; then
        oidc=$(cat <<EOF
oidc_providers:
  - idp_id: $MX_IDP
    idp_name: "GhostID"
    discover: true
    issuer: "https://${DOMAIN:-$MX_SERVER_NAME}"
    client_id: "$(mx_env_get MX_OIDC_CLIENT_ID)"
    client_secret: "$sec"
    client_auth_method: client_secret_basic
    pkce_method: always
    scopes: ["openid", "profile"]
    allow_existing_users: false
    enable_registration: true
    user_mapping_provider:
      config:
        subject_template: "{{ user.sub }}"
        localpart_template: "{{ user.preferred_username }}"
        display_name_template: "{{ user.name }}"
sso:
  client_whitelist: ["https://$MX_WEB_HOST/"]
  update_profile_information: true
EOF
)
    fi
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat (Synapse $(mx_run_version)). Nicht von Hand ändern (wird bei install/update neu geschrieben).
# Enthält Geheimnisse: nur UID $MX_UID (Synapse im Container), 0600. Nie weitergeben, nie ins Git.
server_name: "$MX_SERVER_NAME"
public_baseurl: "https://$MX_HOST/"
web_client_location: "https://$MX_WEB_HOST/"
serve_server_wellknown: false
pid_file: /data/homeserver.pid
listeners:
  - port: 8008
    tls: false
    type: http
    x_forwarded: true
    bind_addresses: ['0.0.0.0']
    resources:
      - names: $res
        compress: false
database:
  name: psycopg2
  args:
    user: "$MX_DB_USER"
    password: "$(mx_env_get MX_DB_PASS)"
    database: "$MX_DB_NAME"
    host: db
    port: 5432
    cp_min: 2
    cp_max: 10
media_store_path: /data/media_store
max_upload_size: ${MX_UPLOAD_MB}M
url_preview_enabled: false
enable_registration: false
registration_shared_secret_path: /data/registration.secret
password_config:
  enabled: false
enable_3pid_changes: false
enable_3pid_lookup: false
macaroon_secret_key: "$(mx_env_get MX_MACAROON)"
form_secret: "$(mx_env_get MX_FORM)"
signing_key_path: /data/signing.key
trusted_key_servers: []
suppress_key_server_warning: true
report_stats: false
${fed}allow_public_rooms_over_federation: false
allow_public_rooms_without_auth: false
require_auth_for_profile_requests: true
limit_profile_requests_to_users_who_share_rooms: true
encryption_enabled_by_default_for_room_type: $(mx_e2e_room_type)
$(mx_dir_yaml)
user_directory:
  enabled: true
  search_all_users: true
  prefer_local_users: true
redaction_retention_period: 7d
$(mx_ret_yaml)
$(mx_calls_yaml)
$(mx_raum_yaml)
${std}${mxb_as}$oidc
EOF
}
# ---- 💬 Räume/Spaces anlegen nur mit Recht chat.create (Besitzerin, 2026-12-14) – Synapse-Modul server/libexec/gn_raumrechte.py
# Erlaubt: Konten auf $MX_RAUM_LISTE (Abgleich alle 5 min aus der Webseite: tools/matrix-oidc.php liste → „ersteller“), immer gnsystem und die
# Brücken-Konten (Bot + Geister-Namensraum). Direktnachrichten gehen für alle. Liste fehlt/unlesbar/älter als 1 h → nur gnsystem/Brücken (fail closed).
# Synapse-Server-Admins prüft Synapse beim Anlegen nicht (synapse/handlers/room.py) – das sind gnsystem und RootAdmins mit GhostChat-Admin.
# DM bleibt DM (2026-12-18): Räume, deren Ersteller (sender von m.room.create + additional_creators) nicht alle berechtigt sind, bleiben bei
#   höchstens 2 Personen, join_rules „invite“, ohne Alias/Space/Raumverzeichnis (user_may_invite, check_event_for_spam, user_may_publish_room;
#   gelesen in Synapse v1.166.0, Einzelheiten im Modulkopf). gnsystem, Brücken und Server-Admins sind ausgenommen.
mx_raum_immer() {   # → JSON-Liste der Matrix-IDs, die immer anlegen dürfen
    local ids=("${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}") n
    if declare -F mxb_on mxb_bot_id >/dev/null; then
        declare -F mxb_load_quiet >/dev/null && mxb_load_quiet
        for n in "${MXB_NAMES[@]}"; do mxb_on "$n" && ids+=("$(mxb_bot_id "$n")"); done
    fi
    printf '%s\n' "${ids[@]}" | python3 -I -c 'import json,re,sys; print(json.dumps([l.strip() for l in sys.stdin if re.fullmatch(r"@[a-z0-9._=/+-]{1,255}:[a-z0-9.-]{1,255}", l.strip())]))'
}
mx_raum_muster() {   # → JSON-Liste der Namensräume (Brücken-Geister), die immer anlegen dürfen
    local res=() n
    if declare -F mxb_on mxb_ns_re >/dev/null; then
        declare -F mxb_load_quiet >/dev/null && mxb_load_quiet
        for n in "${MXB_NAMES[@]}"; do mxb_on "$n" && res+=("$(mxb_ns_re "$n")"); done
    fi
    [ "${#res[@]}" -gt 0 ] || { echo '[]'; return 0; }
    printf '%s\n' "${res[@]}" | python3 -I -c 'import json,sys; print(json.dumps([l.strip() for l in sys.stdin if l.strip().startswith("^") and l.strip().endswith("$")]))'
}
mx_raum_yaml() {   # Abschnitt „modules“ für homeserver.yaml
    cat <<EOF
modules:
  - module: gn_raumrechte.GnRaumrechte
    config:
      liste: /data/gnmod/$(basename "$MX_RAUM_LISTE")
      immer: $(mx_raum_immer)
      muster: $(mx_raum_muster)
      max_alter: 3600
EOF
    mx_raum_widgets
    mx_raum_bots
}
mx_raum_bots() {   # 🤖 Gruppe „bots“ des Moduls – Zeilen nur, wenn je eingeschaltet (IDs sind durch mx_load geprüft)
    local x liste=""
    if [ -n "${MX_BOTR:-}" ]; then echo "      bots: [\"$MX_BOTR\"]"; fi
    if [ -n "${MX_BOTR_ALT:-}" ]; then
        for x in $MX_BOTR_ALT; do liste+="${liste:+, }\"$x\""; done
        echo "      bots_frueher: [$liste]"
    fi
    return 0
}
mx_raum_widgets() {   # 🧩 Widget-Regel des Moduls: GhostExtensions → nur eigene Widget-Seite; aus → keine; scalar → keine Prüfung (Zeile fehlt)
    case "${MX_EXT:-ghostextensions}" in
        scalar) ;;
        aus) echo '      widgets: ""' ;;
        *) if mx_gx_on && { ! declare -F want >/dev/null || want web; }; then echo "      widgets: \"https://${DOMAIN:-$MX_SERVER_NAME}/ghostext.php?v=w&\""
           else echo '      widgets: ""'; fi ;;
    esac
}
mx_raum_write() {   # stdin → $MX_RAUM_LISTE atomar (0640 root:Synapse – Matrix-IDs sind nicht öffentlich)
    local tmp; [ -d "$MX_MOD_DIR" ] && [ ! -L "$MX_MOD_DIR" ] || return 1
    tmp=$(mktemp "$MX_MOD_DIR/.liste.XXXXXX") || return 1
    cat > "$tmp"; chmod 640 "$tmp"; chown "root:$MX_UID" "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$MX_RAUM_LISTE"
}
mx_raum_files() {   # Modul (root, 0644) + leere Liste beim ersten Mal → MX_RAUM_CHANGED=1|0 (Synapse lädt Module nur beim Start)
    local base=${GN_MOD_DIR:-} src dst=$MX_MOD_DIR/gn_raumrechte.py tmp
    src=${MX_RAUM_SRC:-${base%/module}/libexec/gn_raumrechte.py}   # Quelle nur aus dem eigenen Checkout (Tests: MX_RAUM_SRC)
    MX_RAUM_CHANGED=0
    [ -f "$src" ] || die "Programm fehlt: $src – Checkout unvollständig"
    # Der Elternordner gehört dem Synapse-Benutzer (991): ein dort untergeschobener Verweis würde install/chown (als root) woandershin lenken
    if [ -L "$MX_MOD_DIR" ] || { [ -e "$MX_MOD_DIR" ] && [ ! -d "$MX_MOD_DIR" ]; }; then warn "💬 $MX_MOD_DIR war kein echter Ordner – ersetzt."; rm -f "$MX_MOD_DIR"; fi
    install -d -m 0755 "$MX_MOD_DIR"; chown -h root:root "$MX_MOD_DIR" 2>/dev/null || true; chmod 0755 "$MX_MOD_DIR"
    tmp=$(mktemp "$MX_MOD_DIR/.mod.XXXXXX")
    cat "$src" > "$tmp"; chmod 644 "$tmp"; chown root:root "$tmp" 2>/dev/null || true
    if cmp -s "$tmp" "$dst"; then rm -f "$tmp"; else mv -f "$tmp" "$dst"; MX_RAUM_CHANGED=1; fi
    [ -f "$MX_RAUM_LISTE" ] || printf '{"v":1,"zeit":0,"erlaubt":[]}\n' | mx_raum_write
    return 0
}
mx_element_json() {   # config.json von Element Web – keine Geheimnisse; nichts von US-Clouds (keine Integrationen, Analyse, Karten, Jitsi/Element-Call von element.io)
    local base="https://${DOMAIN:-$MX_SERVER_NAME}"
    MX_J_INT=$(mx_integ_on && echo 1 || echo 0) MX_J_GX=$(mx_gx_on && { ! declare -F want >/dev/null || want web; } && echo 1 || echo 0) MX_J_HS="https://$MX_HOST" MX_J_SN="$MX_SERVER_NAME" MX_J_WEB="https://$MX_WEB_HOST" MX_J_BASE="$base" MX_J_FED="${MX_FED:-0}" MX_J_CALLS="$(mx_calls_on && echo 1 || echo 0)" python3 -I -c '
import json, os
e = os.environ
c = {"default_server_config": {"m.homeserver": {"base_url": e["MX_J_HS"], "server_name": e["MX_J_SN"]}},
     "disable_custom_urls": True, "disable_guests": True, "disable_3pid_login": True, "disable_login_language_selector": False,
     "brand": "GhostChat", "default_theme": "dark", "default_country_code": "DE", "default_device_display_name": "GhostChat (Web)",
     "permalink_prefix": e["MX_J_WEB"], "room_directory": {"servers": [e["MX_J_SN"]]}, "default_federate": e["MX_J_FED"] == "1",
     "sso_redirect_options": {"on_welcome_page": True, "on_login_page": True}, "logout_redirect_url": e["MX_J_BASE"] + "/",
     "help_url": e["MX_J_BASE"] + "/hilfe.php", "terms_and_conditions_links": [{"text": "Datenschutz", "url": e["MX_J_BASE"] + "/datenschutz.php"}, {"text": "Regeln", "url": e["MX_J_BASE"] + "/moderation.php"}],
     "integrations_ui_url": None, "integrations_rest_url": None, "integrations_widgets_urls": None,
     "element_call": {"disable": True}, "show_labs_settings": False,
     # 📞 nie ein fremder Anruf-Dienst: Jitsi zeigt auf den eigenen Web-Client (dort gibt es kein Jitsi → schlägt fehl statt meet.element.io),
     # Widgets nur mit einem Integrations-Manager (GhostExtensions/Scalar; dann zeigt Element in Räumen mit mehr als 2 Personen einen Jitsi-Knopf, der hier ins Leere geht), 1:1 nur über Legacy-VoIP + eigenen TURN
     "jitsi": {"preferred_domain": e["MX_J_WEB"][8:]}, "voip": {"obey_asserted_identity": False}, "mobile_guide_toast": False, "enable_presence_by_hs_url": {e["MX_J_HS"]: True},
     "setting_defaults": {"UIFeature.voip": e["MX_J_CALLS"] == "1", "enableLegacyCallsVoip": e["MX_J_CALLS"] == "1", "webRtcAllowPeerToPeer": False, "UIFeature.widgets": False, "UIFeature.locationSharing": False, "UIFeature.identityServer": False,
                          "UIFeature.thirdPartyId": False, "UIFeature.registration": False, "UIFeature.passwordReset": False, "UIFeature.deactivate": False,
                          "UIFeature.feedback": False, "UIFeature.shareSocial": False, "UIFeature.urlPreviews": False}}
if e.get("MX_J_INT") == "1":   # 🧩 nur ausdrücklich eingeschaltet (ghostnode matrix integrationen an): Scalar von Element (Element-Web-Doku docs/config.md)
    c.update({"integrations_ui_url": "https://scalar.vector.im/", "integrations_rest_url": "https://scalar.vector.im/api",
              "integrations_widgets_urls": ["https://scalar.vector.im/_matrix/integrations/v1", "https://scalar.vector.im/api",
                                            "https://scalar-staging.vector.im/_matrix/integrations/v1", "https://scalar-staging.vector.im/api"]})
    c["setting_defaults"]["UIFeature.widgets"] = True
elif e.get("MX_J_GX") == "1":   # 🧩 GhostExtensions (eigener Dienst, docs/ghostextensions-plan.md): Oberfläche + REST auf der Hauptdomain; Widget-Adressen
    # bekommen nie das Manager-Token (integrations_widgets_urls leer)
    c.update({"integrations_ui_url": e["MX_J_BASE"] + "/ghostext.php", "integrations_rest_url": e["MX_J_BASE"] + "/_matrix/integrations/v1", "integrations_widgets_urls": []})
    c["setting_defaults"]["UIFeature.widgets"] = True
print(json.dumps(c, indent=2, ensure_ascii=False))'
}
mx_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat (Docker Compose, Projekt $MX_PROJECT)
[Unit]
Description=GhostChat Matrix $MX_HOST (GhostNode)
After=docker.service network-online.target
Requires=docker.service
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$MX_COMPOSE_DIR
ExecStart=/usr/bin/docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml up -d --remove-orphans
ExecStop=/usr/bin/docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml down
TimeoutStartSec=600
TimeoutStopSec=120

[Install]
WantedBy=multi-user.target
EOF
}
mx_timer_texts() {   # mx_timer_texts NAME INTERVALL → Dienst + Timer („ghostnode matrix NAME auto“)
    printf '%s\n' "# erzeugt von ghostnode-root.sh – GhostChat: $1" "[Unit]" "Description=GhostChat: $1 (GhostNode)" "" "[Service]" "Type=oneshot" \
        "ExecStart=${MX_GHOSTNODE_BIN:-/usr/local/bin/ghostnode} matrix $1 auto" "TimeoutStartSec=300" > "$MX_UNIT_DIR/ghostnode-matrix-$1.service"
    printf '%s\n' "# erzeugt von ghostnode-root.sh – GhostChat: $1" "[Unit]" "Description=GhostChat: $1 alle $2 (GhostNode)" "" "[Timer]" "OnBootSec=2min" \
        "OnUnitActiveSec=$2" "AccuracySec=15s" "" "[Install]" "WantedBy=timers.target" > "$MX_UNIT_DIR/ghostnode-matrix-$1.timer"
}
mx_notaus() { if [ -n "${MX_NOTAUS:-}" ]; then [ "$MX_NOTAUS" = 1 ]; else [ -f "$MX_HOME/panik-down" ]; fi; }
mx_nginx_sec() {   # Kopfzeilen (in jeder location mit add_header wiederholt – nginx erbt sie sonst nicht)
    echo "$1add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "$1add_header X-Content-Type-Options nosniff always;"
    echo "$1add_header Referrer-Policy no-referrer always;"
}
mx_nginx_text() {   # mx_nginx_text MIT_TLS(0|1) → nginx-Blöcke für matrix.<domain> und chat.<domain>
    local tls=${1:-0} cert=$MX_LE_LIVE/$MX_HOST v6=""
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – GhostChat $MX_HOST + $MX_WEB_HOST (nicht von Hand ändern; neu: ghostnode matrix install)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $MX_HOST $MX_WEB_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"GhostChat: HTTPS-Zertifikat fehlt noch (ghostnode matrix install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    local s
    for s in hs web; do
        echo "server {"
        echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
        echo "    server_name $([ "$s" = hs ] && echo "$MX_HOST" || echo "$MX_WEB_HOST");"
        echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
        echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
        mx_nginx_sec "    "
        echo "    access_log /var/log/nginx/ghostnode-matrix-$s.access.log;"; echo "    error_log /var/log/nginx/ghostnode-matrix-$s.error.log error;"
        echo "    charset utf-8;"
        if mx_notaus; then   # Not-Aus der Webseite: nichts erreicht Synapse (auch keine Föderation), Element zeigt die Wartung
            echo "    # GN-MATRIX-NOTAUS (ghostnode matrix wache) – aufgehoben, sobald der Not-Aus der Webseite aus ist"
            if [ "$s" = hs ]; then
                echo "    location / { default_type application/json; add_header Access-Control-Allow-Origin \"*\" always; add_header Retry-After 600 always; return 503 '{\"errcode\":\"M_UNKNOWN\",\"error\":\"GhostChat ist gerade in Wartung.\"}'; }"
            else echo "    location / { default_type text/plain; add_header Retry-After 600 always; return 503 \"GhostChat ist gerade in Wartung.\"; }"; fi
            echo "}"; continue
        fi
        if [ "$s" = hs ]; then
            echo "    client_max_body_size $((MX_UPLOAD_MB + 5))m;"
            echo "    location ^~ /_synapse/admin { return 404; }"   # Admin-Schnittstelle nur lokal (127.0.0.1:$MX_PORT)
            [ "${MX_FED:-0}" = 1 ] || echo "    location ~ ^/_matrix/(federation|key)/ { return 404; }"   # Föderation aus: kein fremder Server spricht mit uns
            # Identitätsserver: Synapse würde dafür fremde, vom Client genannte Server anfragen (3PID aus) – nie
            echo "    location ~ ^/_matrix/client/[^/]+/account/3pid/(bind|unbind)\$ { default_type application/json; return 403 '{\"errcode\":\"M_FORBIDDEN\",\"error\":\"Identitätsserver sind aus.\"}'; }"
            echo "    location ~ ^(/_matrix|/_synapse/client) {"
            echo "        proxy_pass http://127.0.0.1:$MX_PORT;"
            echo "        proxy_http_version 1.1;"
            echo "        proxy_set_header Host \$host;"
            echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
            echo "        proxy_set_header X-Forwarded-Proto https;"
            echo "        proxy_set_header Connection \"\";"
            echo "        proxy_read_timeout 600s;"
            echo "    }"
            echo "    location / { return 302 https://$MX_WEB_HOST/; }"
        else
            echo "    root $MX_WEB_ROOT/current;"; echo "    index index.html;"; echo "    client_max_body_size 1k;"
            echo "    add_header X-Frame-Options SAMEORIGIN always;"; echo "    add_header Content-Security-Policy \"frame-ancestors 'self'\" always;"
            echo "    location / { limit_except GET HEAD { deny all; } try_files \$uri \$uri/ =404; }"
            echo "    location ~ ^/(config[^/]*\\.json|index\\.html|version|i18n/.*)\$ { expires -1; add_header Cache-Control no-cache always; add_header X-Frame-Options SAMEORIGIN always;"
            echo "        add_header Content-Security-Policy \"frame-ancestors 'self'\" always;"; mx_nginx_sec "        "; echo "        try_files \$uri =404; }"
            echo "    location ~ /\\. { deny all; }"
            if declare -F mx_adm_on >/dev/null && mx_adm_on; then mx_adm_nginx; fi   # 🛠 GhostChat-Admin (Abschnitt unten)
        fi
        echo "}"
    done
}
mx_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): GhostChat (Datenbank, Signaturschlüssel + homeserver.yaml + Medien, Einstellungen)
if [ -f $MX_CONF ] && [ -f $MX_COMPOSE_DIR/docker-compose.yml ]; then
    { docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml exec -T db pg_dump -U $MX_DB_USER -Fc $MX_DB_NAME > "\$W/matrix-datenbank.dump" \\
      && [ -s "\$W/matrix-datenbank.dump" ] \\
      && tar -czf "\$W/matrix-daten.tar.gz" -C $MX_DATA --exclude=./synapse/media_store/remote_content --exclude=./synapse/media_store/remote_thumbnail --exclude=./synapse/media_store/url_cache --exclude=./synapse/media_store/url_cache_thumbnails ./synapse \\
      && tar -czf "\$W/matrix-einstellungen.tar.gz" -C $CONF_DIR $(basename "$MX_CONF") $(basename "$MX_ENV") $(basename "$MX_DB_ENV"); } \\
        || { echo "GhostChat-Backup fehlgeschlagen (läuft der Datenbank-Container? ghostnode matrix status)" >&2; MX_BACKUP_FEHLER=1; }
fi
EOF
}

# ---- kleines Python für die Admin-Schnittstelle (nur 127.0.0.1, ohne Proxy). Eingaben (auch Token/Geheimnis) NUR über stdin als JSON.
#   register  {base, secret, user}                → {"ok":true,"user_id":…,"token":…}  (gemeinsames Geheimnis, HMAC-SHA1 wie in der Admin-API-Doku)
#   token     {base, token}                       → {"ok":true,"user_id":…} wenn Token gültig UND Admin
#   zahlen    {base, token}                       → {"users":n,"locked":n,"rooms":n}
#   sync      {base, token, idp, allowed, blocked, mine, max, keep, want_admin, prev_admin}
#             → Zeilen GNLOCK={off,hard,on,ueber,mine} und GNSYNC={managed,granted,revoked,admins}
#   admtok    {base, token, idp, keep, sn, admins, prefix, group, valid, renew}  → Zeile GNADMTOK={aktiv,neu,weg}
#             persönliche, kurzlebige Zugänge für den Reiter „💬 GhostChat“ der Zentrale (mx_adm_tokens)
MX_PY='import hashlib, hmac, json, secrets, sys, urllib.error, urllib.parse, urllib.request
def http(base, method, path, token=None, body=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(base + path, data=data, method=method)
    if token: req.add_header("Authorization", "Bearer " + token)
    if data is not None: req.add_header("Content-Type", "application/json")
    op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with op.open(req, timeout=30) as r: return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try: j = json.loads(e.read().decode() or "{}")
        except Exception: j = {}
        return e.code, j
q = lambda s: urllib.parse.quote(s, safe="")
def users(base, tok):
    out, frm = [], 0
    while True:
        st, j = http(base, "GET", "/_synapse/admin/v2/users?from=%d&limit=100&guests=false&deactivated=false&locked=true" % frm, tok)
        if st != 200: raise SystemExit("users %d" % st)
        out += j.get("users", [])
        if not j.get("next_token"): return out
        frm = int(j["next_token"])
cmd = sys.argv[1]; inp = json.load(sys.stdin); base = inp["base"]
if cmd == "botkonto":   # Kennung zum Bot-Token (whoami) + Kontoart (Admin-Schnittstelle, nur eigene Konten)
    st, j = http(base, "GET", "/_matrix/client/v3/account/whoami", inp["bot"])
    uid = j.get("user_id")
    if st != 200 or not isinstance(uid, str) or j.get("is_guest"): print(json.dumps({"ok": False, "why": "token"})); sys.exit(0)
    st, d = http(base, "GET", "/_synapse/admin/v2/users/" + q(uid), inp["token"])
    if st != 200: print(json.dumps({"ok": False, "why": "konto" if st in (400, 404) else "abfrage"})); sys.exit(0)
    print(json.dumps({"ok": True, "user_id": uid, "admin": d.get("admin") is not False, "aktiv": d.get("deactivated") is False}))
elif cmd == "register":
    st, j = http(base, "GET", "/_synapse/admin/v1/register")
    if st != 200: print(json.dumps({"ok": False, "status": st})); sys.exit(1)
    nonce, user, pw = j["nonce"], inp["user"], secrets.token_hex(32)
    mac = hmac.new(inp["secret"].encode(), digestmod=hashlib.sha1)
    for part in (nonce.encode(), b"\x00", user.encode(), b"\x00", pw.encode(), b"\x00", b"admin"): mac.update(part)
    st, j = http(base, "POST", "/_synapse/admin/v1/register", body={"nonce": nonce, "username": user, "password": pw, "admin": True, "mac": mac.hexdigest(), "displayname": "GhostNode-System"})
    if st != 200 or "access_token" not in j: print(json.dumps({"ok": False, "status": st, "errcode": str(j.get("errcode", ""))[:40]})); sys.exit(1)
    print(json.dumps({"ok": True, "user_id": j["user_id"], "token": j["access_token"]}))
elif cmd == "token":
    st, j = http(base, "GET", "/_matrix/client/v3/account/whoami", inp["token"])
    if st != 200: print(json.dumps({"ok": False})); sys.exit(1)
    st2, _ = http(base, "GET", "/_synapse/admin/v2/users/" + q(j["user_id"]), inp["token"])
    print(json.dumps({"ok": st2 == 200, "user_id": j["user_id"]})); sys.exit(0 if st2 == 200 else 1)
elif cmd == "zahlen":
    us = users(base, inp["token"])
    st, j = http(base, "GET", "/_synapse/admin/v1/rooms?limit=1", inp["token"])
    print(json.dumps({"users": len(us), "locked": sum(1 for u in us if u.get("locked")), "rooms": int(j.get("total_rooms", -1)) if st == 200 else -1}))
elif cmd == "sync":
    tok, idp, keep = inp["token"], inp["idp"], inp["keep"]
    allowed, blocked = set(inp["allowed"]), set(inp["blocked"]); mine = set(inp["mine"])
    hard, soft, on, by_sub, info = [], [], [], {}, {}
    for u in users(base, tok):
        uid = u["name"]
        if uid == keep: continue
        st, d = http(base, "GET", "/_synapse/admin/v2/users/" + q(uid), tok)
        if st != 200: continue
        ext = [e["external_id"] for e in d.get("external_ids", []) if e.get("auth_provider") == idp]
        if not ext: continue
        sub = str(ext[0]); by_sub[sub] = uid; info[uid] = d
        ok = sub in allowed and sub not in blocked
        if not ok and not d.get("locked"): (hard if sub in blocked else soft).append(uid)
        elif ok and d.get("locked") and uid in mine: on.append(uid)
    over = len(soft) if len(soft) > int(inp["max"]) else 0
    off = hard if over else hard + soft
    for uid in off:
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"locked": True})
        if st == 200: mine.add(uid); info[uid]["locked"] = True
    for uid in on:
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"locked": False})
        if st == 200: mine.discard(uid); info[uid]["locked"] = False
    print("GNLOCK=" + json.dumps({"off": len(off), "hard": len(hard), "on": len(on), "ueber": over, "mine": sorted(mine)}))
    prev = [str(x) for x in inp["prev_admin"]]; managed, granted, revoked, admins = [], [], [], []
    for sub in inp["want_admin"]:
        uid = by_sub.get(str(sub))
        if not uid or info[uid].get("locked"): continue
        if info[uid].get("admin"):
            if uid in prev: managed.append(uid)
            admins.append(str(sub)); continue
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"admin": True})
        if st == 200: managed.append(uid); granted.append(str(sub)); admins.append(str(sub))
    rev = {v: k for k, v in by_sub.items()}
    for uid in prev:
        if uid in managed or uid == keep: continue
        st, d = http(base, "GET", "/_synapse/admin/v2/users/" + q(uid), tok)
        if st != 200 or not d.get("admin"): continue
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"admin": False})
        if st == 200: revoked.append(rev.get(uid, ""))
        else: managed.append(uid)
    print("GNSYNC=" + json.dumps({"managed": managed, "granted": granted, "revoked": revoked, "admins": admins}))
    if isinstance(inp.get("creators"), list):
        mk = set(str(x) for x in inp["creators"]) & allowed - blocked
        print("GNRAUM=" + json.dumps(sorted(by_sub[s] for s in mk if s in by_sub and not info[by_sub[s]].get("locked"))))
elif cmd == "admtok":
    import glob, grp, os, re, time
    tok, idp, keep, sn, pre = inp["token"], inp["idp"], inp["keep"], inp["sn"], inp["prefix"]
    want = inp["admins"]
    if not isinstance(want, list) or not all(isinstance(s, str) and re.fullmatch(r"[1-9][0-9]{0,11}", s) for s in want): sys.exit(1)
    valid, renew, now = int(inp["valid"]), int(inp["renew"]), time.time()
    try: gid = grp.getgrnam(inp["group"]).gr_gid
    except Exception: gid = -1
    TOK = r"[A-Za-z0-9._~+/=-]{8,512}"
    have = {}
    for f in glob.glob(glob.escape(pre) + ".*.token"):
        m = re.fullmatch(re.escape(pre) + r"\.([1-9][0-9]{0,11})\.token", f)
        if m: have[m.group(1)] = f
    def old(f):
        if not f or os.path.islink(f) or not os.path.isfile(f): return ""
        try:
            with open(f, encoding="ascii", errors="replace") as h: t = h.read(600).strip()
        except OSError: return ""
        return t if re.fullmatch(TOK, t) else ""
    def drop(f):
        t = old(f)
        if t: http(base, "POST", "/_matrix/client/v3/logout", t, {})
        try: os.unlink(f)
        except OSError: pass
    neu = weg = aktiv = 0
    for sub in want:
        f = pre + "." + sub + ".token"
        st, j = http(base, "GET", "/_synapse/admin/v1/auth_providers/" + q(idp) + "/users/" + q(sub), tok)
        uid = j.get("user_id") if st == 200 and isinstance(j.get("user_id"), str) else ""
        ok = bool(uid) and uid != keep and uid.endswith(":" + sn)
        if ok:
            st, d = http(base, "GET", "/_synapse/admin/v2/users/" + q(uid), tok)
            ok = st == 200 and d.get("admin") is True and not d.get("locked") and not d.get("deactivated") \
                and any(isinstance(x, dict) and x.get("auth_provider") == idp and str(x.get("external_id")) == sub for x in d.get("external_ids") or [])
        if not ok:
            if sub in have: drop(have.pop(sub)); weg += 1
            continue
        if sub in have and old(have[sub]):
            try: fresh = now - os.lstat(have[sub]).st_mtime < renew
            except OSError: fresh = False
            if fresh: have.pop(sub); aktiv += 1; continue
        st, j = http(base, "POST", "/_synapse/admin/v1/users/" + q(uid) + "/login", tok, {"valid_until_ms": int((now + valid) * 1000)})
        t = j.get("access_token") if st == 200 else None
        if not isinstance(t, str) or not re.fullmatch(TOK, t):
            if sub in have and old(have[sub]): have.pop(sub); aktiv += 1   # alter Zugang gilt bis zu seinem Ablauf weiter
            continue
        tmp = f + ".neu"
        try: os.unlink(tmp)
        except OSError: pass
        try:
            fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            try:
                if gid >= 0: os.fchown(fd, -1, gid)
                os.fchmod(fd, 0o640); os.write(fd, (t + "\n").encode()); os.fsync(fd)
            finally: os.close(fd)
            prev = old(have.pop(sub, ""))
            os.replace(tmp, f)
        except OSError:
            http(base, "POST", "/_matrix/client/v3/logout", t, {})
            try: os.unlink(tmp)
            except OSError: pass
            continue
        if prev: http(base, "POST", "/_matrix/client/v3/logout", prev, {})
        neu += 1; aktiv += 1
    for sub, f in have.items(): drop(f); weg += 1
    print("GNADMTOK=" + json.dumps({"aktiv": aktiv, "neu": neu, "weg": weg}))
elif cmd == "raum":
    import os, re, unicodedata
    action, bot, exclude, strip, directory, *args = sys.argv[2:]
    token = inp["token"]
    marker = "dev.ghostnode-labs.console"
    def fail(msg):
        print("GhostChat: " + msg, file=sys.stderr)
        sys.exit(1)
    def api(method, path, body=None):
        status, data = http(base, method, path, token, body)
        if status != 200 or not isinstance(data, dict):
            fail("Synapse-Anfrage fehlgeschlagen (HTTP %d)." % status)
        return data
    def normal(text):
        if not isinstance(text, str) or not text.isprintable(): return False
        folded = unicodedata.normalize("NFKD", text).casefold()
        key = "".join(c for c in folded if c.isalnum() or c in "+🔞➕")
        return not re.search(r"🔞|18[+➕]|[+➕]18|18plus|plus18|ab18|ue?(ber)?18|18only|only18|18jahre|18and(over|up)|fsk18|usk18|nsfw|nsfl|adult|erwachsene|ghoststrip|darkroom|xxx|porn|erotik|sexchat|sexuell", key)
    def room_id(rid):
        return isinstance(rid, str) and re.fullmatch(r"!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}(?::[0-9]{1,5})?)", rid)
    def create():
        name, *options = args
        public, topic, guest = False, None, None
        for opt in options:
            if opt == "--oeffentlich" and not public: public = True
            elif opt.startswith("--thema=") and topic is None: topic = opt[8:]
            elif opt.startswith("--einladen=") and guest is None: guest = opt[11:]
            else: fail("Ungültige oder doppelte Option.")
        # Private Räume haben sonst nur das Systemkonto als Mitglied: --einladen=@name:server lädt eine Person ein und macht sie zur Raum-Admin.
        if guest is not None and not re.fullmatch(r"@[a-z0-9._=/+-]{1,200}:[a-z0-9.-]{1,200}(?::[0-9]{1,5})?", guest):
            fail("--einladen erwartet eine Matrix-ID wie @name:server.")
        if not name.strip() or name.startswith("-") or not normal(name) or (topic is not None and (not topic.strip() or not normal(topic))):
            fail("Name und Thema müssen lesbar, nicht leer und frei von 18+-Hinweisen sein.")
        if public and directory == "aus": fail("Das Raumverzeichnis ist deaktiviert.")
        mode = "public" if public else "private"
        body = {"name": name, "visibility": mode, "preset": mode + "_chat", "creation_content": {marker: True}}
        if topic is not None: body["topic"] = topic
        if guest is not None and guest != bot:
            body["invite"] = [guest]
            body["power_level_content_override"] = {"users": {bot: 100, guest: 100}}
        rid = api("POST", "/_matrix/client/v3/createRoom", body).get("room_id")
        if not room_id(rid) or token in rid: fail("Ungültige Raum-ID von Synapse.")
        print("GhostChat-Raum angelegt:", rid)
    def existing():
        # Ohne lokalen Abgleich gibt es auf reinen Chat-Servern keine Ausschlussdatei.
        excluded = set()
        if os.path.lexists(exclude) or os.path.lexists(strip):
            if os.path.islink(exclude) or not os.path.isfile(exclude): fail("Ausschlussliste fehlt.")
            with open(exclude) as f: doc = json.load(f)
            if doc.get("v") != 1 or not isinstance(doc.get("rooms"), list) or not all(room_id(x) for x in doc["rooms"]):
                fail("Ausschlussliste ungültig.")
            excluded = set(doc["rooms"])
        if action == "archiv":
            ids = args
        else:
            ids = api("GET", "/_synapse/admin/v1/users/%s/joined_rooms" % q(bot))["joined_rooms"]
            if not isinstance(ids, list): fail("Raumliste ungültig.")
        count = 0
        for rid in ids:
            if not room_id(rid) or rid in excluded or token in rid: continue
            path = "/_synapse/admin/v1/rooms/" + q(rid)
            state = api("GET", path + "/state")["state"]
            if any(e["type"] == "dev.ghostnode-labs.adult" or
                   (e["type"] == "m.space.parent" and e["state_key"] in excluded) for e in state): continue
            events = {e["type"]: e for e in state if e["state_key"] == ""}
            # Nur der unveränderliche Erstellungszustand des Systemkontos zählt.
            first = events["m.room.create"]
            if first["sender"] != bot or first["content"].get(marker) is not True or "type" in first["content"]: continue
            name = events.get("m.room.name", {}).get("content", {}).get("name", "")
            topic = events.get("m.room.topic", {}).get("content", {}).get("topic", "")
            if not normal(name) or not normal(topic) or token in name: continue
            if action == "archiv":
                api("PUT", "/_matrix/client/v3/directory/list/room/" + q(rid), {"visibility": "private"})
                result = api("PUT", path + "/block", {"block": True})
                if result.get("block") is not True: fail("Synapse hat die Sperre nicht bestätigt.")
                print("GhostChat-Raum archiviert:", rid)
                return
            blocked = api("GET", path + "/block")["block"]
            if not isinstance(blocked, bool): fail("Raumstatus ungültig.")
            print(rid, "archiviert" if blocked else "aktiv", name, sep="\t")
            count += 1
        if action == "archiv": fail("Keine zulässige Raum-ID aus „ghostnode matrix raum liste“.")
        if not count: print("Keine GhostChat-Konsolenräume.")
    if not token: fail("System-Admin fehlt (ghostnode matrix install).")
    try:
        if action == "neu": create()
        else: existing()
    except Exception:
        fail("Synapse oder Raumdaten nicht lesbar.")
elif cmd == "std":
    # 🏠 Standard-Space „GhostNode“ (Besitzerin 2026-12-19): einrichten | raum-dazu | raum-weg | status. 🔞-Räume nie als Kind, nie im Namen.
    import os, re, time, unicodedata
    action, bot, exclude, strip, std_id, *args = sys.argv[2:]
    token = inp["token"]
    marker = "dev.ghostnode-labs.standard"
    console = "dev.ghostnode-labs.console"
    def fail(msg):
        print("GhostChat: " + msg, file=sys.stderr)
        sys.exit(1)
    def api(method, path, body=None):
        status, data = http(base, method, path, token, body)
        if status != 200 or not isinstance(data, dict):
            fail("Synapse-Anfrage fehlgeschlagen (HTTP %d)." % status)
        return data
    def normal(text):
        if not isinstance(text, str) or not text.isprintable(): return False
        folded = unicodedata.normalize("NFKD", text).casefold()
        key = "".join(c for c in folded if c.isalnum() or c in "+🔞➕")
        return not re.search(r"🔞|18[+➕]|[+➕]18|18plus|plus18|ab18|ue?(ber)?18|18only|only18|18jahre|18and(over|up)|fsk18|usk18|nsfw|nsfl|adult|erwachsene|ghoststrip|darkroom|xxx|porn|erotik|sexchat|sexuell", key)
    def room_id(rid):
        return isinstance(rid, str) and re.fullmatch(r"!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}(?::[0-9]{1,5})?)", rid)
    def excluded_rooms():
        out = set()
        if os.path.lexists(exclude) or os.path.lexists(strip):
            if os.path.islink(exclude) or not os.path.isfile(exclude): fail("Ausschlussliste fehlt.")
            with open(exclude) as f: doc = json.load(f)
            if doc.get("v") != 1 or not isinstance(doc.get("rooms"), list) or not all(room_id(x) for x in doc["rooms"]):
                fail("Ausschlussliste ungültig.")
            out = set(doc["rooms"])
        return out
    def room_state(rid):
        events = {}
        state = api("GET", "/_synapse/admin/v1/rooms/" + q(rid) + "/state")["state"]
        for e in state:
            if e["state_key"] == "": events[e["type"]] = e
        return state, events
    def adult(state, excluded):
        return any(e["type"] == "dev.ghostnode-labs.adult" or (e["type"] == "m.space.parent" and e["state_key"] in excluded) for e in state)
    def space_ok(rid, excluded):
        # Nur der eigene Standard-Space des Systemkontos (unveränderlicher Erstellungszustand).
        if not room_id(rid) or rid in excluded or token in rid: return False
        state, ev = room_state(rid)
        first = ev.get("m.room.create")
        if adult(state, excluded) or not first or first["sender"] != bot: return False
        c = first["content"]
        return c.get("type") == "m.space" and c.get(marker) is True and normal(ev.get("m.room.name", {}).get("content", {}).get("name", ""))
    def child_ok(rid, excluded, mine):
        if not room_id(rid) or rid in excluded or token in rid or rid == std_id or rid not in mine: return False
        state, ev = room_state(rid)
        first = ev.get("m.room.create")
        if adult(state, excluded) or not first or first["sender"] != bot: return False
        if first["content"].get(console) is not True or "type" in first["content"]: return False
        name = ev.get("m.room.name", {}).get("content", {}).get("name", "")
        topic = ev.get("m.room.topic", {}).get("content", {}).get("topic", "")
        return normal(name) and normal(topic) and token not in name
    def skip_user(u):
        uid = u.get("name", "")
        local = uid[1:].split(":")[0]
        return (uid == bot or u.get("locked") or u.get("deactivated") or u.get("is_guest") or u.get("appservice_id")
                or u.get("user_type") in ("bot", "support")
                or re.fullmatch(r"discord_[0-9]{1,30}|telegram_(channel-)?[0-9]{1,30}|gnbruecke_[a-z]{1,20}|gnsystem(-[0-9a-f]{6})?", local) is not None)
    def einrichten():
        name = args[0] if args else "GhostNode"
        if not name.strip() or len(name) > 60 or name.startswith("-") or not normal(name):
            fail("Der Name muss lesbar, nicht leer, höchstens 60 Zeichen und frei von 18+-Hinweisen sein.")
        excluded = excluded_rooms()
        rid = None
        if std_id:
            st, _ = http(base, "GET", "/_synapse/admin/v1/rooms/" + q(std_id) + "/state", token)
            if st not in (200, 404): fail("Synapse antwortet nicht eindeutig (HTTP %d) – nichts geändert." % st)
            if st == 200:
                if not space_ok(std_id, excluded): fail("Der gespeicherte Standard-Space ist kein zulässiger GhostNode-Space – nichts geändert.")
                rid = std_id
                state, ev = room_state(rid)
                if ev.get("m.room.name", {}).get("content", {}).get("name") != name:
                    api("PUT", "/_matrix/client/v3/rooms/" + q(rid) + "/state/m.room.name", {"name": name})
                print("Standard-Space vorhanden:", rid)
        if rid is None:
            body = {"name": name, "visibility": "private", "preset": "public_chat",
                    "creation_content": {"type": "m.space", "m.federate": False, marker: True},
                    "power_level_content_override": {"events_default": 100}}
            rid = api("POST", "/_matrix/client/v3/createRoom", body).get("room_id")
            if not room_id(rid) or token in rid or rid in excluded: fail("Ungültige Raum-ID von Synapse.")
            print("Standard-Space angelegt:", rid)
        print("GNSTD=" + json.dumps({"id": rid}))
        members = set(api("GET", "/_synapse/admin/v1/rooms/" + q(rid) + "/members").get("members", []))
        pause = float(os.environ.get("MX_STD_PAUSE", "0.2"))
        neu = schon = uebersprungen = fehler = 0
        try: alle = users(base, token)
        except BaseException: alle = []; fehler += 1
        for u in alle:
            uid = u.get("name")
            if not isinstance(uid, str) or not uid.startswith("@") or skip_user(u): uebersprungen += 1; continue
            if uid in members: schon += 1; continue
            try:
                st, _ = http(base, "POST", "/_synapse/admin/v1/join/" + q(rid), token, {"user_id": uid})
            except Exception: st = 0
            if st == 200: neu += 1
            else: fehler += 1
            if pause > 0: time.sleep(pause)
        print("Bestandskonten: %d geholt, %d schon Mitglied, %d übersprungen (Dienst-/Bot-/gesperrte Konten), %d Fehler." % (neu, schon, uebersprungen, fehler))
    def kinder(ev_state):
        return sorted(e["state_key"] for e in ev_state if e["type"] == "m.space.child" and isinstance(e["content"].get("via"), list) and e["content"]["via"])
    def verwalten():
        excluded = excluded_rooms()
        if not std_id or not space_ok(std_id, excluded): fail("Kein Standard-Space – zuerst: ghostnode matrix standard einrichten")
        if len(args) != 1 or not room_id(args[0]): fail("Erwartet eine Raum-ID wie !abc:server.")
        child = args[0]
        via = bot.split(":", 1)[1]
        path = "/_matrix/client/v3/rooms/" + q(std_id) + "/state/m.space.child/" + q(child)
        if action == "raum-dazu":
            mine = api("GET", "/_synapse/admin/v1/users/%s/joined_rooms" % q(bot))["joined_rooms"]
            if not child_ok(child, excluded, mine): fail("Keine zulässige Raum-ID aus „ghostnode matrix raum liste“ (nur Konsolenräume, nie 18+).")
            api("PUT", path, {"via": [via]})
            print("Raum im Standard-Space:", child)
        else:
            api("PUT", path, {})
            print("Raum aus dem Standard-Space entfernt:", child)
    def status():
        if not std_id: print("Standard-Space: nicht eingerichtet"); return
        excluded = excluded_rooms()
        if not space_ok(std_id, excluded): fail("Der gespeicherte Standard-Space ist nicht lesbar oder nicht zulässig.")
        state, ev = room_state(std_id)
        info = api("GET", "/_synapse/admin/v1/rooms/" + q(std_id))
        print("Standard-Space: %s" % std_id)
        print("  Name:        %s" % ev.get("m.room.name", {}).get("content", {}).get("name", ""))
        print("  Mitglieder:  %s (lokal: %s)" % (info.get("joined_members", "?"), info.get("joined_local_members", "?")))
        ks = kinder(state)
        print("  Räume:       %d%s" % (len(ks), "".join("\n    " + k for k in ks)))
    if not token: fail("System-Admin fehlt (ghostnode matrix install).")
    try:
        if action == "einrichten": einrichten()
        elif action in ("raum-dazu", "raum-weg"): verwalten()
        elif action == "status": status()
        else: fail("Unbekannte Aktion.")
    except SystemExit: raise
    except Exception:
        fail("Synapse oder Raumdaten nicht lesbar.")
else: sys.exit(2)'
mx_py() { python3 -I -c "$MX_PY" "$@"; }   # mx_py BEFEHL < JSON (Token/Geheimnis nur auf stdin)
mx_base() { echo "${MX_API_BASE:-http://127.0.0.1:$MX_PORT}"; }
mx_tok_json() { MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) python3 -I -c 'import json,os; print(json.dumps({"base": os.environ["MX_J_B"], "token": os.environ["MX_J_T"]}))'; }   # Umgebung eines Kindprozesses von root – nie argv
mx_healthy() { local i; for i in $(seq 1 "${MX_WAIT:-90}"); do [ "$(curl --noproxy '*' -s -m 5 "$(mx_base)/health" 2>/dev/null)" = OK ] && return 0; [ "$i" -lt "${MX_WAIT:-90}" ] && sleep 2; done; return 1; }

# ---- Einrichten: Bausteine
mx_args() {   # --domain=matrix.D, --web=chat.D, --foederation=an|aus, --erlaubt=a.org,b.org, --upload-mb=1…200
    local a
    for a in "${ARGS[@]}"; do case "$a" in
        --domain=*) MX_WANT_HOST=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z'); mx_host_ok "$MX_WANT_HOST" || die "--domain=matrix.${DOMAIN:-example.org} (eigene Subdomain, nicht die Hauptdomain)" ;;
        --web=*) MX_WANT_WEB=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z'); mx_host_ok "$MX_WANT_WEB" || die "--web=chat.${DOMAIN:-example.org} (eigene Subdomain, nicht die Hauptdomain)" ;;
        --foederation=*|--föderation=*) case "${a#*=}" in an) MX_ARG_FED=1 ;; aus) MX_ARG_FED=0 ;; *) die "--foederation=an|aus" ;; esac ;;
        --erlaubt=*) MX_ARG_ALLOW=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z' | tr -d ' '); [ "$MX_ARG_ALLOW" = - ] && MX_ARG_ALLOW=""
            mx_allow_ok "$MX_ARG_ALLOW" || die "--erlaubt=a.org,b.org (höchstens 50 Domains, „-“ = Liste leeren)"; MX_ARG_ALLOW_SET=1 ;;
        --upload-mb=*) MX_ARG_UP=${a#*=}; [[ "$MX_ARG_UP" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$MX_ARG_UP" -le 200 ] || die "--upload-mb=1…200" ;;
        --verschluesselung=*|--verschlüsselung=*) MX_ARG_E2E=${a#*=}; mx_e2e_ok "$MX_ARG_E2E" || die "--verschluesselung=alle|privat (alle = jeder neue Raum Ende-zu-Ende-verschlüsselt, privat = nur private Räume/Direktnachrichten)" ;;
        --verzeichnis=*) MX_ARG_DIR=${a#*=}; mx_dir_ok "$MX_ARG_DIR" || die "--verzeichnis=alle|admins|aus (wer Räume im Raumverzeichnis veröffentlichen darf)" ;;
        --yes|-y|--daten-loeschen|auto|install|update|status|remove|entfernen|backup|sichern|sync|abgleich|wache|logs|log|pflege) ;;
        *) die "Unbekannte Angabe „$(printf '%s' "$a" | tr -cd '[:alnum:]=._-' | cut -c1-40)“ – Hilfe: ghostnode help" ;;
    esac; done
    return 0
}
mx_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: ghostnode install"
    mx_pins_ok || die "GhostChat-Stand nicht fest eingetragen (siehe oben) – nichts installiert."
    mx_host_ok "$MX_HOST" || die "Ungültige Adresse „$MX_HOST“ (Subdomain wie matrix.${DOMAIN:-example.org})."
    mx_host_ok "$MX_WEB_HOST" || die "Ungültige Adresse „$MX_WEB_HOST“ (Subdomain wie chat.${DOMAIN:-example.org})."
    [ "$MX_HOST" != "$MX_WEB_HOST" ] || die "Homeserver und Web-Client brauchen zwei verschiedene Adressen (matrix.… und chat.…)."
    mx_dom_ok "$MX_SERVER_NAME" || die "Ungültiger Servername „$MX_SERVER_NAME“."
    if [ -n "${DOMAIN:-}" ] && [ "$MX_SERVER_NAME" != "$DOMAIN" ]; then warn "GhostChat-Konten heißen weiter @…:$MX_SERVER_NAME (fest seit dem ersten Einrichten) – die Hauptdomain ist jetzt $DOMAIN."; fi
    [ "${FRONT:-nginx}" = nginx ] || die "GhostChat braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Das offizielle Synapse-Abbild gibt es nur für amd64/arm64." ;; esac
    local mem; mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${MX_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    [ "${mem:-0}" -ge 1900 ] || warn "Nur ${mem:-?} MB RAM – Synapse mit PostgreSQL braucht für eine kleine Gemeinschaft etwa 1–2 GB."
    if [ "${MX_FED:-0}" = 1 ] && [ -z "${MX_FED_ALLOW:-}" ]; then warn "Föderation an OHNE Erlaubt-Liste: Räume können mit jedem Matrix-Server geteilt werden (Daten verlassen den Server). Eingrenzen: --erlaubt=a.org,b.org"; fi
    return 0
}
mx_docker() {   # Docker CE + Compose wie bei Mastodon/Panel (gleiche Paketquelle)
    if declare -F mstdn_docker >/dev/null; then mstdn_docker; return; fi
    command -v docker >/dev/null && docker compose version >/dev/null 2>&1 || die "Docker mit Compose fehlt (Modul gn-mastodon/gn-pelican nicht geladen)."
}
mx_files() {   # Compose, homeserver.yaml (0600, UID 991), Datenordner
    install -d -m 0750 "$MX_COMPOSE_DIR" "$MX_DATA"
    install -d -m 0700 "$MX_DATA/$MX_PG_DIR" "$MX_HOME"
    install -d -m 0750 -o "$MX_UID" -g "$MX_UID" "$MX_DATA/synapse"
    mx_calls_files   # 📞 vor homeserver.yaml: TURN-Geheimnis als Datei (setzt MX_CALLS_OK / MX_CALLS_SEC_CHANGED)
    mx_raum_files    # 💬 vor homeserver.yaml: Synapse-Modul „Räume erstellen“ (sonst startet Synapse nicht)
    local tmp; tmp=$(mktemp "$MX_COMPOSE_DIR/.compose.XXXXXX")
    mx_compose_yml > "$tmp"; chmod 640 "$tmp"; mv -f "$tmp" "$MX_COMPOSE_DIR/docker-compose.yml"
    tmp=$(umask 077; mktemp "$MX_DATA/synapse/.homeserver.XXXXXX")
    mx_hs_yaml > "$tmp"; chmod 600 "$tmp"; chown "$MX_UID:$MX_UID" "$tmp" 2>/dev/null || true
    if cmp -s "$tmp" "$MX_DATA/synapse/homeserver.yaml"; then rm -f "$tmp"; MX_HS_CHANGED=0; else mv -f "$tmp" "$MX_DATA/synapse/homeserver.yaml"; MX_HS_CHANGED=1; fi
    [ "${MX_CALLS_SEC_CHANGED:-0}" = 1 ] && MX_HS_CHANGED=1   # Synapse liest turn.secret nur beim Start
    [ "${MX_RAUM_CHANGED:-0}" = 1 ] && MX_HS_CHANGED=1        # neues Modul: Synapse lädt es nur beim Start
    return 0
}
mx_element() {   # Element Web: fester Release, SHA-256 geprüft, entpackt nach $MX_WEB_ROOT/element-<v>, „current“ zeigt darauf; config.json immer neu
    local v=$1 dir=$MX_WEB_ROOT/element-$1 tmp out
    install -d -m 0755 "$MX_WEB_ROOT"
    if [ ! -f "$dir/index.html" ]; then
        tmp=$(mktemp -d); out=$tmp/element.tar.gz
        curl -fsSL --proto '=https' --tlsv1.2 --max-filesize 209715200 -m 600 -o "$out" "$MX_ELEMENT_URL/$v/element-$v.tar.gz" 2>>"$MX_LOG" \
            || { rm -rf "$tmp"; warn "Element Web $v ließ sich nicht laden (Netz?) – Web-Client bleibt, wie er ist."; return 1; }
        if [ "$(sha256sum "$out" | cut -d' ' -f1)" != "$MX_ELEMENT_SHA256" ]; then rm -rf "$tmp"; warn "Element Web $v: Prüfsumme stimmt NICHT – nicht installiert."; return 1; fi
        # Liste erst ablegen, dann prüfen: „tar … | grep -q“ kann unter pipefail trotz Treffer „falsch“ melden (tar bekommt SIGPIPE)
        if ! tar -tzf "$out" > "$tmp/liste" 2>/dev/null || [ ! -s "$tmp/liste" ] || grep -qvE "^element-$v(/|\$)" "$tmp/liste"; then rm -rf "$tmp"; warn "Element Web $v: Archiv enthält fremde Pfade – nicht installiert."; return 1; fi
        tar -xzf "$out" -C "$tmp" --no-same-owner --no-same-permissions 2>>"$MX_LOG" && [ -f "$tmp/element-$v/index.html" ] \
            || { rm -rf "$tmp"; warn "Element Web $v: Entpacken fehlgeschlagen."; return 1; }
        rm -rf "$dir"; mv "$tmp/element-$v" "$dir"; rm -rf "$tmp"
        chmod -R u=rwX,go=rX "$dir"; chown -R root:root "$dir" 2>/dev/null || true
        ok "Element Web $v (SHA-256 geprüft)"
    fi
    mx_element_json > "$dir/config.json.tmp" && chmod 644 "$dir/config.json.tmp" && mv -f "$dir/config.json.tmp" "$dir/config.json"
    ln -sfn "element-$v" "$MX_WEB_ROOT/current"
    local d; for d in "$MX_WEB_ROOT"/element-*; do [ -d "$d" ] && [ "$d" != "$dir" ] && rm -rf "$d"; done   # alte Stände weg (Release liegt jederzeit wieder bei Element)
    MX_ELEMENT_RUN=$v
    return 0
}
mx_nginx_write() {   # schreiben, prüfen, bei Fehler zurücknehmen → 0 ok, 1 Fehler (Grund in MX_NGINX_WHY); „leise“ = ohne ok-Zeile
    local f=$MX_NGINX_DIR/sites-available/$MX_SITE tls=0 bak=""
    [ -s "$MX_LE_LIVE/$MX_HOST/fullchain.pem" ] && [ -s "$MX_LE_LIVE/$MX_HOST/privkey.pem" ] && tls=1
    install -d -m 0755 "$MX_NGINX_DIR/sites-available" "$MX_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    mx_nginx_text "$tls" > "$f"
    ln -sf "$f" "$MX_NGINX_DIR/sites-enabled/$MX_SITE"
    if ! MX_NGINX_WHY=$(nginx -t 2>&1); then
        MX_NGINX_WHY=$(printf '%s' "$MX_NGINX_WHY" | tail -n 2 | tr '\n' ' ' | cut -c1-200)
        if [ -n "$bak" ]; then mv -f "$bak" "$f"; else rm -f "$MX_NGINX_DIR/sites-enabled/$MX_SITE" "$f"; fi
        return 1
    fi
    rm -f "$bak"
    svc reload nginx 9>&- 2>/dev/null || svc restart nginx 9>&- 2>/dev/null || true
    [ "${1:-}" = leise ] || ok "nginx: $MX_HOST → 127.0.0.1:$MX_PORT, $MX_WEB_HOST → Element Web$([ "$tls" = 1 ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')"
    return 0
}
mx_mit_sperre() { ( flock -w "${MX_LOCK_WAIT:-120}" 9 || { warn "Sperre $MX_LOCK belegt – später erneut."; exit 1; }; "$@" ) 9>"$MX_LOCK"; }
mx_cert() {   # ein Zertifikat für matrix.<domain> + chat.<domain> (Webroot wie „certs“)
    [ -s "$MX_LE_LIVE/$MX_HOST/fullchain.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $MX_HOST"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat. Erst: ghostnode certs, dann: ghostnode matrix install"; return 0; }
    local h; for h in "$MX_HOST" "$MX_WEB_HOST"; do
        dns_ok "$h" || { warn "$h zeigt (noch) nicht auf diesen Server ($(public_ip)) – DNS-Eintrag „${h%%.*}“ (A/AAAA) setzen, dann: ghostnode matrix install"; return 0; }
    done
    command -v certbot >/dev/null || install_quiet certbot || { warn "certbot fehlt."; return 0; }
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --expand --cert-name "$MX_HOST" -d "$MX_HOST" -d "$MX_WEB_HOST" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $MX_HOST/$MX_WEB_HOST nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode matrix install"; return 0; }
    ok "Zertifikat für $MX_HOST + $MX_WEB_HOST (Verlängerung automatisch)"
}
mx_web() { ( cd /tmp && setsid -w runuser -u "$APP_USER" -- "$@" ) </dev/null 200>&- 9>&-; }   # Werkzeug der Webseite als Web-Benutzer
mx_sso() {   # OIDC-App „matrix“ auf der Webseite (Recht chat.access) → Zugang in $MX_ENV + homeserver.yaml; ohne Webseite/HTTPS bleibt es aus
    MX_SSO=0
    if ! want web; then warn "Webseite läuft nicht auf diesem Server – „Mit GhostID anmelden“ bleibt aus (niemand kann sich anmelden)."; return 0; fi
    [ -f "$WEB_DIR/$MX_TOOL" ] || { warn "Webseite zu alt für GhostChat – zuerst: ghostnode update"; return 0; }
    [ -s "$MX_LE_LIVE/$MX_HOST/fullchain.pem" ] || { warn "„Mit GhostID anmelden“ erst mit HTTPS für $MX_HOST."; return 0; }
    local rot=() out cid sec
    [ -n "$(mx_env_get MX_OIDC_SECRET)" ] || rot=(--rotate)
    out=$(mx_web php "$WEB_DIR/$MX_TOOL" ensure "--url=https://$MX_HOST" "--web=https://$MX_WEB_HOST" "--foederation=${MX_FED:-0}" "${rot[@]}" 2>>"$MX_LOG") || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung bleibt aus."; return 0; }
    cid=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
    sec=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
    [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] || { warn "OIDC-App: unerwartete Antwort der Webseite – Anmeldung bleibt aus."; return 0; }
    [ -z "$sec" ] || [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "OIDC-App: Geheimnis hat ein unerwartetes Format – Anmeldung bleibt aus."; return 0; }
    if [ -n "$sec" ]; then mx_env_set MX_OIDC_CLIENT_ID="$cid" MX_OIDC_SECRET="$sec"; else mx_env_set MX_OIDC_CLIENT_ID="$cid"; fi
    [[ "$(mx_env_get MX_OIDC_SECRET)" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "OIDC-Geheimnis fehlt oder ist ungültig – Anmeldung bleibt aus."; return 0; }
    MX_SSO=1
    mx_ext_web || true   # 🧩 GhostExtensions: Modus, Servername, lokale Adresse an die Webseite
    ok "„Mit GhostID anmelden“ (nur Konten mit Recht chat.access; gesperrte/gebannte nie)"
}
mx_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    mx_backup_hook_text > "$CONF_DIR/backup.d/matrix.sh"; chmod 640 "$CONF_DIR/backup.d/matrix.sh"
    if [ -f "$MX_BACKUP_BIN" ] && ! grep -q 'backup.d' "$MX_BACKUP_BIN"; then want cron && setup_cron; fi
    ok "tägliches Backup enthält GhostChat (Datenbank, Signaturschlüssel, Medien, Einstellungen)"
}
mx_units() {
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        mx_unit_text > "$MX_UNIT_DIR/$MX_UNIT.service"
        mx_timer_texts wache 1min; mx_timer_texts sync 5min; mx_timer_texts strip 1min   # strip: 🔞-Räume (Mitglieder, Not-Aus) – ohne Space nur ein kurzer Blick auf die Webseite
        systemctl daemon-reload; systemctl enable "$MX_UNIT" ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer ghostnode-matrix-strip.timer >/dev/null 2>&1 || true
        systemctl start ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer ghostnode-matrix-strip.timer >/dev/null 2>&1 || true
        if declare -F mxank_units >/dev/null; then mxank_units || true; fi   # 📣 Ankündigungen (Block „gn-matrixank“, 72-matrixank.sh)
        if is_active "$MX_UNIT"; then
            mx_log mx_dc up -d --remove-orphans || die "GhostChat startet nicht – Protokoll: $MX_LOG"
            if [ "${MX_HS_CHANGED:-0}" = 1 ]; then mx_log mx_dc restart synapse || true; fi   # neue Einstellungen (Föderation, Anmeldung …) – Synapse liest sie nur beim Start
        else systemctl start "$MX_UNIT" || die "GhostChat startet nicht – journalctl -u $MX_UNIT; ghostnode matrix logs"; fi
    else
        mx_log mx_dc up -d --remove-orphans || die "GhostChat startet nicht – Protokoll: $MX_LOG"
    fi
    ok "Dienst $MX_UNIT (Docker Compose) + Not-Aus-Wache (1 min) + Zugangs-Abgleich (5 min) + 🔞-Räume (1 min)"
}
mx_bot() {   # System-Admin „gnsystem“: Token prüfen, sonst über das gemeinsame Geheimnis neu anlegen → Token nur in $MX_ENV
    local tok out sec f=$MX_DATA/synapse/registration.secret u
    tok=$(mx_env_get MX_ADMIN_TOKEN)
    if [ -n "$tok" ] && mx_tok_json | mx_py token >/dev/null 2>&1; then return 0; fi
    [ -L "$f" ] && { warn "GhostChat: $f ist ein Link – wird nicht gelesen (Datenordner prüfen)."; return 1; }   # Ordner gehört dem Container-Benutzer
    sec=$(head -c 512 "$f" 2>/dev/null | tr -d '\n' || true)
    [ -n "$sec" ] || { warn "GhostChat: gemeinsames Geheimnis ($f) fehlt – Admin-Abgleich aus. Synapse läuft? ghostnode matrix logs"; return 1; }
    for u in "$MX_BOT" "$MX_BOT-$(mx_hex 3)"; do   # Name vergeben (Token verloren)? → neuer System-Name
        out=$(MX_J_B=$(mx_base) MX_J_S=$sec MX_J_U=$u python3 -I -c 'import json,os; print(json.dumps({"base": os.environ["MX_J_B"], "secret": os.environ["MX_J_S"], "user": os.environ["MX_J_U"]}))' | mx_py register 2>>"$MX_LOG") || out=""
        case "$out" in *'"ok": true'*) break ;; esac
    done
    tok=$(printf '%s' "$out" | python3 -I -c 'import sys,json; d=json.load(sys.stdin); print(d["token"] if d.get("ok") else "")' 2>/dev/null) || tok=""
    [[ "$tok" =~ ^[A-Za-z0-9_.~+/=-]{20,300}$ ]] || { warn "GhostChat: System-Admin nicht angelegt (Protokoll: $MX_LOG)."; return 1; }
    mx_env_set MX_ADMIN_TOKEN="$tok"
    MX_BOT_ID=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["user_id"])' 2>/dev/null) || MX_BOT_ID=""
    mx_save
    ok "GhostChat: System-Admin ${MX_BOT_ID:-$MX_BOT} angelegt (Token nur in $MX_ENV)"
}

# ---- Not-Aus der Webseite → Wartung (jede Minute, Timer „wache“; eigene Sperre, nie die globale)
mx_panik_lesen() {   # → „1“/„0“ auf stdout, Rückgabe 1 = unbekannt (dann ändert die Wache nichts)
    local out
    if want web && [ -f "$WEB_DIR/$MX_TOOL" ]; then
        out=$(mx_web timeout 20 php "$WEB_DIR/$MX_TOOL" zustand 2>/dev/null) || out=""
        case "$out" in *'"panik":true'*) echo 1; return 0 ;; *'"panik":false'*) echo 0; return 0 ;; esac
    fi
    [ -f "$MX_SAFETY" ] || return 1   # Rückfall: Stand des Agents (höchstens 30 min alt)
    [ $(( $(date +%s) - $(stat -c %Y "$MX_SAFETY" 2>/dev/null || echo 0) )) -le 1800 ] || return 1
    out=$(python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); p=j.get("panik"); print(1 if p is True else 0 if p is False else "")' "$MX_SAFETY" 2>/dev/null) || return 1
    [ -n "$out" ] || return 1
    echo "$out"
}
mx_wache_apply() {   # mx_wache_apply 1|0 – idempotent; nie „die“
    local mark=$MX_HOME/panik-down
    if [ "$1" = 1 ]; then
        if [ ! -f "$mark" ] || ! grep -q 'GN-MATRIX-NOTAUS' "$MX_NGINX_DIR/sites-available/$MX_SITE" 2>/dev/null; then
            local neu=0; [ -f "$mark" ] || neu=1
            install -d -m 0700 "$MX_HOME"; date +%s > "$mark"
            [ "$neu" = 1 ] && mx_calls_cut
            if [ "${MX_EXT:-}" = scalar ]; then MX_EXT=ghostextensions; MX_INTEG=0; mx_save; MX_NOTAUS=1 mx_ext_apply || true; mx_ext_web || true; warn "Not-Aus: externer Integrations-Manager (Scalar) ausgeschaltet – GhostExtensions übernimmt (pausiert selbst, solange der Not-Aus gilt)"; fi   # 🧩
            if MX_NOTAUS=1 mx_nginx_write leise; then ok "Not-Aus der Webseite: GhostChat gesperrt (nginx 503 – auch keine Föderation)"; mx_state || true
            else warn "Not-Aus: nginx-503-Block nicht übernommen (nginx -t: $MX_NGINX_WHY) – nächster Versuch in 1 min."; return 1; fi
        fi
    elif [ -f "$mark" ]; then
        MX_NOTAUS=0 mx_nginx_write leise || { warn "Not-Aus vorbei, aber nginx-Block nicht zurück (nginx -t: $MX_NGINX_WHY) – bleibt gesperrt, nächster Versuch in 1 min."; return 1; }
        rm -f "$mark"; ok "Not-Aus vorbei: GhostChat wieder erreichbar"; mx_state || true
    fi
    return 0
}
mx_wache() {
    mx_installed || return 0
    mx_load
    local p; p=$(mx_panik_lesen) || { [ "${1:-}" = auto ] || warn "Not-Aus-Stand der Webseite nicht lesbar – GhostChat bleibt, wie es ist."; return 0; }
    MX_LOCK_WAIT=${MX_WACHE_WAIT:-50} mx_mit_sperre mx_wache_apply "$p" || true
    return 0
}

# ---- Zugang abgleichen (alle 5 min): ohne Recht chat.access → in Synapse gesperrt; RootAdmin mit Verified 18+ + 2FA → Admin (sonst entzogen)
mx_liste() {   # → Zeile 1: erlaubte „sub“, Zeile 2: sofort gesperrte „sub“, Zeile 3: „Räume erstellen“ (chat.create; „-“ = Webseite kennt das Feld nicht) – Komma-Listen; Rückgabe 1 = nicht lesbar/ungültig
    local out
    out=$(mx_web timeout 60 php "$WEB_DIR/$MX_TOOL" liste 2>/dev/null) || { warn "Abgleich: Liste der Webseite nicht lesbar – nichts geändert."; return 1; }
    printf '%s' "$out" | python3 -I -c 'import json,re,sys
j=json.load(sys.stdin)
assert j.get("v")==1 and j.get("ok") is True and isinstance(j.get("subs"),list) and isinstance(j.get("gesperrt"),list)
for k in ("subs","gesperrt"):
    assert all(isinstance(x,str) and re.fullmatch(r"[0-9]{1,12}",x) for x in j[k])
e=j.get("ersteller")
assert e is None or (isinstance(e,list) and all(isinstance(x,str) and re.fullmatch(r"[0-9]{1,12}",x) for x in e))
print(",".join(j["subs"])); print(",".join(j["gesperrt"])); print("-" if e is None else ",".join(e))' 2>/dev/null || { warn "Abgleich: Antwort der Webseite ungültig – nichts geändert."; return 1; }
}
mx_sync() {   # mx_sync [auto] → 0 ok/nichts zu tun, 1 Fehler (Zustand unverändert)
    mx_installed || return 0
    mx_load
    if ! { want web && [ -f "$WEB_DIR/$MX_TOOL" ]; }; then [ "${1:-}" = auto ] || warn "Abgleich: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || { [ "${1:-}" = auto ] || warn "Abgleich: kein System-Admin (ghostnode matrix install)."; return 0; }
    local lists allowed blocked creators su="" want="" prev mine st=$MX_HOME/sync.json out lock res raum
    lists=$(mx_liste) || return 1
    allowed=$(sed -n 1p <<<"$lists"); blocked=$(sed -n 2p <<<"$lists"); creators=$(sed -n 3p <<<"$lists")
    if declare -F sso_subs sso_state_get sso_state_put sso_json sso_valid sso_result sso_web_ok >/dev/null && sso_web_ok; then
        su=$(sso_subs matrix) || { warn "GhostChat-Admin für RootAdmin: Webseite nicht erreichbar – nur Zugang abgeglichen."; su=""; }
    fi
    want=$(python3 -I -c 'import sys
s=lambda x: {v for v in x.split(",") if v}
print(",".join(sorted(s(sys.argv[1]) & s(sys.argv[2]) - s(sys.argv[3]), key=int)))' "$su" "$allowed" "$blocked") || return 1
    prev='[]'; declare -F sso_state_get >/dev/null && prev=$(sso_json "$(sso_state_get matrix '{"managed":[],"granted":[],"revoked":[],"admins":[]}')" managed)
    [[ "$prev" =~ ^\[(\"@[^\"]{1,255}\"(,\"@[^\"]{1,255}\")*)?\]$ ]] || prev='[]'
    mine=$(cat "$st" 2>/dev/null || echo '[]'); [[ "$mine" =~ ^\[(\"@[^\"]{1,255}\"(,\"@[^\"]{1,255}\")*)?\]$ ]] || mine='[]'
    install -d -m 0700 "$MX_HOME"
    out=$(MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_A=$allowed MX_J_X=$blocked MX_J_M=$mine MX_J_N=$MX_SYNC_MAX MX_J_K="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" \
        MX_J_W=$want MX_J_P=$prev MX_J_C="$creators" python3 -I -c 'import json,os
e=os.environ; L=lambda k: [x for x in e[k].split(",") if x]
d={"base": e["MX_J_B"], "token": e["MX_J_T"], "idp": "oidc-'"$MX_IDP"'", "allowed": L("MX_J_A"), "blocked": L("MX_J_X"), "mine": json.loads(e["MX_J_M"]),
    "max": int(e["MX_J_N"]), "keep": e["MX_J_K"], "want_admin": L("MX_J_W"), "prev_admin": json.loads(e["MX_J_P"])}
if e["MX_J_C"] != "-": d["creators"] = L("MX_J_C")
print(json.dumps(d))' | mx_py sync 2>>"$MX_LOG") || true
    lock=$(sed -n 's/^GNLOCK=//p' <<<"$out" | tail -1); res=$(sed -n 's/^GNSYNC=//p' <<<"$out" | tail -1); raum=$(sed -n 's/^GNRAUM=//p' <<<"$out" | tail -1)
    [ -n "$lock" ] || { warn "Abgleich in GhostChat fehlgeschlagen (läuft Synapse? Protokoll: $MX_LOG)."; return 1; }
    printf '%s' "$lock" | python3 -I -c 'import json,sys; print(json.dumps(json.load(sys.stdin)["mine"], separators=(",", ":")))' > "$st.tmp" 2>/dev/null && { chmod 600 "$st.tmp"; mv -f "$st.tmp" "$st"; }
    printf '%s' "$lock" | python3 -I -c 'import json,sys,time; d=json.load(sys.stdin); print(json.dumps({"time": int(time.time()), "off": int(d["off"]), "hard": int(d["hard"]), "on": int(d["on"]), "ueber": int(d["ueber"])}))' > "$MX_HOME/sync-stand.json.tmp" 2>/dev/null \
        && { chmod 600 "$MX_HOME/sync-stand.json.tmp"; mv -f "$MX_HOME/sync-stand.json.tmp" "$MX_HOME/sync-stand.json"; }
    mx_raum_sync "$creators" "$raum"
    case "$lock" in *'"ueber": 0,'*|*'"ueber":0,'*) ;; *) warn "Abgleich: zu viele Konten ohne Recht auf einmal (mehr als $MX_SYNC_MAX) – NICHT gesperrt (gesperrte/gebannte schon). Webseite/Rollen prüfen." ;; esac
    if [ -n "$res" ] && declare -F sso_valid >/dev/null && sso_valid "$res"; then
        sso_state_put matrix "$res"
        mx_adm_tokens "$res" || true   # 💬 persönliche Zugänge der Zentrale nur für die Admins aus diesem Abgleich
        { declare -F sso_web_ok >/dev/null && sso_web_ok && printf '%s' "$res" | sso_web_tool log --dienst=matrix >/dev/null 2>&1; } || true
        if [ "$(sso_json "$res" '#granted')$(sso_json "$res" '#revoked')" != 00 ] || [ "${MX_ADMIN_LAUT:-0}" = 1 ]; then
            ok "GhostChat-Admin für RootAdmin: $(sso_json "$res" '#admins') Admin(s) über GhostID · $(sso_json "$res" '#granted') vergeben · $(sso_json "$res" '#revoked') entzogen"
        fi
    fi
    mx_state || true
    return 0
}
mx_raum_sync() {   # mx_raum_sync CREATORS GNRAUM – Erlaubt-Liste „Räume erstellen“ schreiben (Webseite zu alt „-“ → leere Liste = nur gnsystem/Brücken)
    [ -d "$MX_MOD_DIR" ] || return 0   # Modul noch nicht eingerichtet (ghostnode matrix update)
    local ids=$2 d
    [ "$1" = "-" ] && ids='[]'
    d=$(printf '%s' "$ids" | python3 -I -c 'import json,re,sys,time
l=json.load(sys.stdin)
assert isinstance(l,list) and all(isinstance(x,str) and re.fullmatch(r"@[a-z0-9._=/+-]{1,255}:[a-z0-9.-]{1,255}",x) for x in l)
print(json.dumps({"v":1,"zeit":int(time.time()),"erlaubt":sorted(set(l))}))' 2>/dev/null) || d=""
    if [ -n "$d" ]; then printf '%s\n' "$d" | mx_raum_write && return 0; fi
    warn "Abgleich: Liste „Räume erstellen“ nicht geschrieben – sie gilt nach 1 h nicht mehr (dann nur gnsystem/Brücken)."
    return 0
}
mx_admin_sync_now() { mx_installed || return 0; MX_ADMIN_LAUT=1 mx_sync; }   # aus „ghostnode sso admin-sync“ (auch nach „ghostnode rootadmin …“)

mx_state() {   # Stand für Admin → Server (ohne Geheimnisse; der Agent ergänzt Container/Timer)
    install -d -m 0750 -o root -g "${APP_USER:-root}" "$(dirname "$MX_STATE")" 2>/dev/null || true
    local z='{}' sy='{}'
    if [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ]; then z=$(mx_tok_json | mx_py zahlen 2>/dev/null) || z='{}'; fi
    sy=$(cat "$MX_HOME/sync-stand.json" 2>/dev/null) || sy='{}'
    MX_J_Z=$z MX_J_S=$sy MX_J_C=$(mx_calls_state_json) python3 -I -c 'import json,os,sys,time
e=os.environ; a=sys.argv
def j(k):
    try: d=json.loads(e[k]); return d if isinstance(d, dict) else {}
    except Exception: return {}
z, s = j("MX_J_Z"), j("MX_J_S")
n = lambda d, k: d[k] if isinstance(d.get(k), int) and d[k] >= 0 else -1
print(json.dumps({"installed": True, "url": "https://" + a[1], "web_url": "https://" + a[2], "server_name": a[3], "version": a[4], "pinned": a[5],
    "element": a[6], "element_pinned": a[7], "sso": a[8] == "1", "federation": a[9] == "1", "federation_allow": [x for x in a[10].split(",") if x],
    "panik": a[11] == "1", "upload_mb": int(a[12]), "users": n(z, "users"), "users_locked": n(z, "locked"), "rooms": n(z, "rooms"),
    "sync_time": n(s, "time"), "sync_over": n(s, "ueber"), "e2e": "alle" if a[13] == "alle" else "privat", "integrations": a[14] == "1", "extensions": a[15], "calls": j("MX_J_C"), "updated": int(time.time())}))' "$MX_HOST" "$MX_WEB_HOST" "$MX_SERVER_NAME" "$(mx_run_version)" "$MX_VERSION" \
        "$(mx_element_ver)" "$MX_ELEMENT_VERSION" "${MX_SSO:-0}" "${MX_FED:-0}" "${MX_FED_ALLOW:-}" "$([ -f "$MX_HOME/panik-down" ] && echo 1 || echo 0)" "$MX_UPLOAD_MB" "${MX_E2E:-privat}" "$(mx_integ_on && echo 1 || echo 0)" "${MX_EXT:-ghostextensions}" > "$MX_STATE.tmp" || { rm -f "$MX_STATE.tmp"; return 1; }
    chown root:"${APP_USER:-root}" "$MX_STATE.tmp" 2>/dev/null || true; chmod 640 "$MX_STATE.tmp"; mv -f "$MX_STATE.tmp" "$MX_STATE"
}

# ---- 📞 Anrufe (1:1, Legacy-Matrix-VoIP) über den eigenen TURN-Server (Modul gn-turn, coturn auf turn.<domain>)
# Eigene Umsetzung. Gelesen (nichts übernommen): Synapse v1.166.0 docs/usage/configuration/config_documentation.md (turn_uris,
# turn_shared_secret_path – liest die Datei einmal beim Start und schneidet Leerzeichen ab, turn_user_lifetime, turn_allow_guests),
# synapse/config/voip.py + synapse/rest/client/voip.py (Benutzername „Ablauf:@name:domain“, Passwort HMAC-SHA1 = coturn „use-auth-secret“);
# Element Web v1.12.36 docs/config.md (jitsi, voip, element_call, UIFeature.voip/widgets), apps/web/src/hooks/room/useRoomCall.ts (Räume mit mehr
# als 2 Personen brauchen Widgets → ohne Widgets kein Jitsi/Element Call), LegacyCallHandler.tsx + settings/controllers/FallbackIceServerController.ts
# (Rückfall turn.matrix.org nur, wenn der Server KEINE TURN-Adressen liefert; abschaltbar nur über .well-known „io.element.voip.disable_fallback_ice“
# – liefert die Webseite, matrixwk.php), settings/Settings.tsx (webRtcAllowPeerToPeer, enableLegacyCallsVoip: Ebene CONFIG erlaubt).
#   Standard      an, sobald coturn hier eingerichtet ist; ohne TURN bleiben Anrufe AUS (fail closed: kein Anruf-Knopf, kein fremder STUN/TURN)
#   Geheimnis     static-auth-secret aus /etc/turnserver.conf (was coturn wirklich nutzt) → $MX_DATA/synapse/turn.secret (0600, UID 991),
#                 nur über Umleitungen – nie in argv, nie im Protokoll, nie im Stand für die Webseite
#   Datenschutz   webRtcAllowPeerToPeer=false: Medien laufen nur über das Relais (die Gegenseite sieht keine IP-Adresse); Medien bleiben
#                 Ende-zu-Ende verschlüsselt (DTLS-SRTP) – coturn leitet nur weiter. Gilt gleich für 🔞-Räume (nichts verlässt den Server).
#   Firewall      nichts Neues: 3478, 5349/tcp und die Relais-Ports öffnet gn-firewall für den Teil „turn“
#   Gruppen       noch nicht (Element Call + LiveKit + lk-jwt-service braucht Synapse ≥ 1.167) – „--gruppen=an“ wird abgelehnt
MX_TURN_CONF=${MX_TURN_CONF:-/etc/turnserver.conf}
MX_TURN_CERT=${MX_TURN_CERT:-/etc/coturn/certs/fullchain.pem}
mx_turn_secret() {   # → Geheimnis von coturn auf stdout (nur in Datei/Variable umleiten, nie als Argument); Rückgabe 1 = fehlt/unsicher/ungültig
    # Prüfen und Lesen über DIESELBE geöffnete Datei (fd 0): kein Austausch zwischen Prüfung und Lesen (TOCTOU), keine Verknüpfung
    local f=$MX_TURN_CONF s c st
    [ -f "$f" ] && [ ! -L "$f" ] || return 1
    {
        st=$(stat -L -c '%u %a %d:%i' /dev/stdin 2>/dev/null) || return 1
        [ "${st##* }" = "$(stat -c %d:%i "$f" 2>/dev/null)" ] || return 1          # geöffnete Datei = der Pfad selbst (keine Verknüpfung/kein Tausch)
        [ "${st%% *}" = "$(id -u)" ] || return 1                                      # root (in Tests: der ausführende Benutzer)
        st=${st#* }; st=${st%% *}
        (( ! (8#$st & 8#022) )) || return 1                                           # von niemand sonst änderbar
        c=$(head -c 65536)
    } < "$f" || return 1
    grep -qx 'use-auth-secret' <<<"$c" || return 1                                   # nur zeitlich begrenzte Zugangsdaten (REST-API-Verfahren)
    s=$(sed -n 's/^static-auth-secret=//p' <<<"$c" | tail -n 1)
    [[ "$s" =~ ^[A-Za-z0-9]{32,128}$ ]] || return 1
    printf '%s\n' "$s"
}
mx_turn_host() {   # Adresse des TURN-Servers: server-name aus der coturn-Einstellung, sonst TURN_HOST
    local h; h=$(sed -n 's/^server-name=//p' "$MX_TURN_CONF" 2>/dev/null | tail -n 1)
    mx_dom_ok "$h" || h=${TURN_HOST:-}
    mx_dom_ok "$h" && echo "$h"
}
mx_turn_tls() { [ -s "$MX_TURN_CERT" ] && grep -qx 'tls-listening-port=5349' "$MX_TURN_CONF" 2>/dev/null; }
mx_turn_ready() {   # 0 = coturn hier eingerichtet + Geheimnis brauchbar; sonst Grund in MX_TURN_WHY / MX_TURN_STATE
    MX_TURN_WHY=""; MX_TURN_STATE=bereit
    if [ ! -e "$MX_TURN_CONF" ]; then MX_TURN_STATE=fehlt; MX_TURN_WHY="kein eigener TURN-Server (coturn) auf diesem Server"; return 1; fi
    if ! mx_turn_secret >/dev/null; then MX_TURN_STATE=ungueltig; MX_TURN_WHY="TURN-Einstellung $MX_TURN_CONF unbrauchbar (use-auth-secret, Geheimnis oder Rechte)"; return 1; fi
    if [ -z "$(mx_turn_host)" ]; then MX_TURN_STATE=ungueltig; MX_TURN_WHY="Adresse des TURN-Servers fehlt/ungültig"; return 1; fi
    return 0
}
mx_turn_reachable() {   # coturn läuft und lauscht auf 3478
    is_active coturn || return 1
    command -v ss >/dev/null 2>&1 || return 0
    ss -lntuH 2>/dev/null | awk '$5 ~ /:3478$/ {f=1} END {exit !f}'   # ohne „grep -q“: bei vielen Sockets bräche awk mit SIGPIPE ab (pipefail → falsche Warnung)
}
mx_calls_on() { [ "${MX_CALLS:-1}" = 1 ] && mx_turn_ready; }
mx_calls_cut() {   # 📞 Not-Aus: laufende Anrufe sofort beenden – coturn neu starten verwirft ALLE Relais-Zuteilungen. Synapse ist ab jetzt
    # hinter nginx 503: kein neuer Anruf, kein ICE-Neustart (Kandidaten laufen über Synapse) – die Anrufe kommen nicht wieder.
    # Nur einmal beim Übergang in den Not-Aus; betrifft auch Nexus-Chat-Anrufe (data/keys/turn.json), die sich danach neu verbinden können.
    [ -e "$MX_TURN_CONF" ] || return 0                                            # coturn nicht auf diesem Server
    if systemctl try-restart coturn >/dev/null 2>&1; then ok "Not-Aus: laufende Anrufe beendet (TURN-Server neu gestartet)"
    else warn "Not-Aus: TURN-Server nicht neu gestartet – laufende Anrufe enden spätestens, wenn ihre Zugangsdaten ablaufen (≤ 1 h)."; fi
    return 0
}
mx_calls_files() {   # turn.secret schreiben/entfernen (atomar, 0600, UID 991) → MX_CALLS_OK=1|0, MX_CALLS_SEC_CHANGED=1|0
    local f=$MX_DATA/synapse/turn.secret tmp
    MX_CALLS_OK=0; MX_CALLS_SEC_CHANGED=0
    if mx_calls_on; then
        tmp=$(umask 077; mktemp "$MX_DATA/synapse/.turn.XXXXXX") || return 0
        if ! mx_turn_secret > "$tmp"; then rm -f "$tmp"; return 0; fi
        chmod 600 "$tmp"; chown "$MX_UID:$MX_UID" "$tmp" 2>/dev/null || true
        if cmp -s "$tmp" "$f"; then rm -f "$tmp"; else mv -f "$tmp" "$f"; MX_CALLS_SEC_CHANGED=1; fi
        MX_CALLS_OK=1
    elif [ -e "$f" ] || [ -L "$f" ]; then rm -f "$f"; MX_CALLS_SEC_CHANGED=1; fi
    return 0
}
mx_calls_yaml() {   # Abschnitt für homeserver.yaml – nur mit geschriebener turn.secret (sonst würde Synapse nicht starten)
    local h
    if [ "${MX_CALLS_OK:-0}" = 1 ] && h=$(mx_turn_host); then
        echo "# 📞 Anrufe 1:1 nur über den eigenen TURN-Server – Zugangsdaten je Konto, nach 1 h ungültig (HMAC mit turn.secret = coturn static-auth-secret)"
        echo "turn_uris:"
        mx_turn_tls && echo "  - \"turns:$h:5349?transport=tcp\""
        echo "  - \"turn:$h:3478?transport=udp\""
        echo "  - \"turn:$h:3478?transport=tcp\""
        echo "turn_shared_secret_path: /data/turn.secret"
        echo "turn_user_lifetime: 1h"
        echo "turn_allow_guests: false"
    else
        echo "# 📞 Anrufe aus (keine TURN-Adressen → Element zeigt keinen Anruf; nie ein fremder Dienst). Einschalten: ghostnode matrix anrufe an"
        echo "turn_uris: []"
    fi
}
mx_calls_state_json() {   # Teil „calls“ für den Stand der Admin-Karte (ohne Geheimnisse)
    local on=false ready=false reach=null h
    mx_turn_ready && ready=true
    if [ "$ready" = true ]; then mx_turn_reachable && reach=true || reach=false; fi
    [ "${MX_CALLS:-1}" = 1 ] && [ "$ready" = true ] && on=true
    h=$(mx_turn_host 2>/dev/null) || h=""
    printf '{"wanted":%s,"one_to_one":%s,"turn":"%s","turn_host":"%s","turn_reachable":%s,"turn_tls":%s,"relay_only":true,"groups":false}' \
        "$([ "${MX_CALLS:-1}" = 1 ] && echo true || echo false)" "$on" "${MX_TURN_STATE:-fehlt}" "$h" "$reach" "$(mx_turn_tls && echo true || echo false)"
}
mx_calls_hint() {   # Zeile(n) für install/update/anrufe
    if [ "${MX_CALLS:-1}" != 1 ]; then echo "  📞 Anrufe: aus (von Hand) – einschalten: ghostnode matrix anrufe an"; return 0; fi
    if ! mx_turn_ready; then
        warn "📞 Anrufe bleiben AUS: $MX_TURN_WHY. Einrichten: DNS-Eintrag „turn“ setzen, „ghostnode update“ (richtet coturn ein), danach „ghostnode matrix install“ – ein fremder STUN/TURN-Dienst wird nie benutzt."
        return 0
    fi
    ok "📞 Anrufe 1:1 (Sprache + Video) über den eigenen TURN-Server $(mx_turn_host)$(mx_turn_tls && echo ' (auch TLS 5349)') – nur Relais, keine fremden Dienste; Gruppenanrufe: noch nicht"
    mx_turn_reachable || warn "📞 coturn läuft nicht oder lauscht nicht auf 3478 – Anrufe kommen so nicht zustande (ghostnode check)."
}
mx_calls_status() {
    mx_turn_ready || true
    echo "  Anrufe 1:1:  $(if [ "${MX_CALLS:-1}" != 1 ]; then echo 'aus (von Hand – ghostnode matrix anrufe an)'; elif [ "$MX_TURN_STATE" = bereit ]; then echo "an – nur über den eigenen TURN-Server $(mx_turn_host)"; else echo "aus – $MX_TURN_WHY"; fi)"
    if [ "$MX_TURN_STATE" = bereit ]; then echo "  TURN:        $(mx_turn_reachable && echo 'coturn läuft (3478)' || echo 'coturn läuft NICHT')$(mx_turn_tls && echo ', TLS 5349' || echo ', ohne TLS')"; fi
    echo "  Gruppen:     aus (Element Call/LiveKit noch nicht – braucht Synapse ≥ 1.167)"
}
mx_calls_apply() {   # homeserver.yaml + turn.secret + Element-Konfiguration neu, Synapse nur bei Änderung neu starten (unter $MX_LOCK)
    mx_files
    mx_element "$(mx_element_ver)" || warn "Element-Konfiguration nicht erneuert – erneut: ghostnode matrix install"
    if [ "${MX_HS_CHANGED:-0}" = 1 ] && [ -f "$MX_COMPOSE_DIR/docker-compose.yml" ]; then mx_log mx_dc restart synapse || warn "Synapse-Neustart fehlgeschlagen – ghostnode matrix logs"; fi
    mx_state || true
    mx_calls_hint
}
mx_calls_cmd() {   # ghostnode matrix anrufe [status|an|aus] [--gruppen=aus]
    mx_installed || die "GhostChat ist hier nicht eingerichtet – zuerst: ghostnode matrix install"
    mx_load
    local sub=${ARGS[1]:-status} a
    for a in "${ARGS[@]:2}"; do case "$a" in
        --gruppen=aus|--yes|-y) ;;
        --gruppen=an) die "Gruppenanrufe gibt es noch nicht: Element Call + LiveKit + lk-jwt-service brauchen Synapse ≥ 1.167 (fest eingetragen: $MX_VERSION). Bis dahin nur 1:1-Anrufe." ;;
        *) die "Aufruf: ghostnode matrix anrufe [status|an|aus]" ;;
    esac; done
    case "$sub" in
        status) mx_calls_status ;;
        an|aus) MX_CALLS=$([ "$sub" = an ] && echo 1 || echo 0); mx_save
            mx_mit_sperre mx_calls_apply || die "Anrufe: Änderung nicht übernommen (Sperre belegt?) – erneut versuchen." ;;
        *) die "Aufruf: ghostnode matrix anrufe [status|an|aus]" ;;
    esac
}

# ---- 🔞 GhostStrip Chat: 18+-Räume (Space + Räume) – nur das System-Konto verwaltet Mitglieder; Webseite: inc/modules/chat18.php, chat18.php.
# Eigene Umsetzung. Gelesen (nichts übernommen) in Synapse v1.166.0 (raw.githubusercontent.com/element-hq/synapse/v1.166.0/…):
#   synapse/handlers/room.py      createRoom: preset private_chat setzt join_rules invite + guest_access can_join, AUSSER die Einträge stehen in
#                                 initial_state (dort überschrieben: invite, guest_access forbidden, history_visibility joined); ein gültiges
#                                 m.room.encryption in initial_state wird genommen; power_level_content_override ersetzt Schlüssel per update();
#                                 creation_content wird in m.room.create übernommen (m.federate: false – später nicht mehr änderbar)
#   synapse/config/server.py      DEFAULT_ROOM_VERSION = "12" – wir setzen room_version "12" ausdrücklich
#   synapse/event_auth.py         Raumversion 12 (MSC4289): Ersteller (= gnsystem) hat unbegrenzte Macht und darf NICHT in „users“ der
#                                 power_levels stehen – darum steht dort nur die Moderation (50)
#   synapse/handlers/room_member.py  blockierter Raum: jede Mitgliedschaft außer leave/ban wird abgelehnt (Einladung UND Beitritt) – hinauswerfen geht
#   synapse/handlers/directory.py + config/room_directory.py  ohne room_list_publication_rules darf niemand veröffentlichen; wir prüfen trotzdem
#   synapse/api/ratelimiting.py   Eintrag in ratelimit_override mit messages_per_second 0 → keine Begrenzung (auch Einladungen) für gnsystem
#   docs/admin_api/rooms.md       GET …/rooms/<id>/state (Zustand ohne Mitgliedschaft), PUT/GET …/rooms/<id>/block
#   docs/admin_api/user_admin_api.md  GET …/auth_providers/<idp>/users/<sub>, POST …/users/<id>/override_ratelimit
#   Client-API (Matrix-Spezifikation): createRoom, rooms/<id>/invite|kick, rooms/<id>/state/<typ>/<key>, directory/list/room/<id>
# Abgleich jede Minute (Timer „strip“, eigene Sperre – nie hinter der globalen): Plan der Webseite (strip-plan) → Synapse → Bericht (strip-melden).
#   Not-Aus (Plan: Webseite; Datei $MX_DR_PANIK: Darkroom; Rückfall-Stand des Agents, wenn die Webseite nicht antwortet) → Sperr-Marke: alle
#   hinaus, Räume blockiert. Die Marke fällt erst, wenn die Webseite eine NEUERE Freigabe-Nummer meldet (nur die Besitzerin erhöht sie).
#   Webseite $MX_STRIP_FAIL_MAX-mal nicht lesbar → alle hinaus (ohne Sperre: zurück, sobald die Webseite wieder antwortet).
# Ausschluss für Brücken/Bots: $MX_EXCLUDE (Raum-IDs von Space + Räumen) + Zustand CH18_FLAG in jedem Raum – mx_bridge_ok ROOM_ID.
MX_STRIP=${MX_STRIP:-$MX_HOME/strip.json}                                     # Raum-IDs, selbst blockierte Räume, letzte Freigabe-Nummer (0600)
MX_STRIP_STATE=${MX_STRIP_STATE:-/var/lib/ghostnode/matrix-strip.json}        # Stand für die Anzeige (ohne Namen von Personen, 0640 root:Web)
MX_EXCLUDE=${MX_EXCLUDE:-/var/lib/ghostnode/matrix-ausschluss.json}           # Ausschluss-Liste für Brücken und Bots (0644, nur Raum-IDs)
MX_STRIP_LOCKF=${MX_STRIP_LOCKF:-/run/ghostnode-matrix-strip.lock}
MX_DR_PANIK=${MX_DR_PANIK:-/var/lib/ghostnode-darkroom/panik-down}           # Not-Aus-Marke der Darkroom-Wache
MX_STRIP_FAIL_MAX=${MX_STRIP_FAIL_MAX:-5}
MX_STRIP_NAME='🔞 GhostStrip Chat'
MX_STRIP_PY='import json, sys, urllib.error, urllib.parse, urllib.request
def http(base, method, path, token=None, body=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(base + path, data=data, method=method)
    if token: req.add_header("Authorization", "Bearer " + token)
    if data is not None: req.add_header("Content-Type", "application/json")
    op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with op.open(req, timeout=10) as r: return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try: j = json.loads(e.read().decode() or "{}")
        except Exception: j = {}
        return e.code, j
    except Exception: return 0, {}
q = lambda s: urllib.parse.quote(s, safe="")
inp = json.load(sys.stdin)
B, T, BOT, SN, IDP, NAME = inp["base"], inp["token"], inp["bot"], inp["sn"], inp["idp"], inp["name"]
FLAG = "dev.ghostnode-labs.adult"; FLAG_C = {"v": 1, "adult": True, "bridges": False, "bots": False}
st = inp.get("state") if isinstance(inp.get("state"), dict) else {}
space = st.get("space") if isinstance(st.get("space"), dict) and isinstance(st["space"].get("id"), str) else None
rooms = [r for r in st.get("rooms", []) if isinstance(r, dict) and isinstance(r.get("id"), str) and isinstance(r.get("key"), str)]
blocked = set(x for x in st.get("blocked", []) if isinstance(x, str))
plan = inp.get("plan") if isinstance(inp.get("plan"), dict) else None
lock, block, only_rm = bool(inp["lock"]), bool(inp["block"]), bool(inp.get("nur_entfernen"))
rep = {"v": 1, "lock": lock, "invited": 0, "kicked": 0, "promoted": 0, "demoted": 0, "fixed": 0, "fremd": 0, "ohne_konto": [], "fehler": [], "rooms": [], "space": None}
def err(m):
    if len(rep["fehler"]) < 10: rep["fehler"].append(m[:120])
c = lambda m, p, b=None: http(B, m, p, T, b)
def pl_want(kind, mods):
    ev = {t: 100 for t in ("m.room.name", "m.room.power_levels", "m.room.history_visibility", "m.room.canonical_alias", "m.room.avatar", "m.room.server_acl",
                           "m.room.encryption", "m.room.join_rules", "m.room.guest_access", "m.room.topic", "m.space.child", "m.space.parent", "m.room.pinned_events", FLAG)}
    ev["m.room.tombstone"] = 150
    return {"users": {m: 50 for m in sorted(mods)}, "users_default": 0, "events": ev, "events_default": 100 if kind == "space" else 0, "state_default": 100,
            "invite": 100, "kick": 50, "ban": 50, "redact": 50, "notifications": {"room": 100}}
def init_state(kind, sid):
    s = [{"type": "m.room.join_rules", "state_key": "", "content": {"join_rule": "invite"}},
         {"type": "m.room.history_visibility", "state_key": "", "content": {"history_visibility": "joined"}},
         {"type": "m.room.guest_access", "state_key": "", "content": {"guest_access": "forbidden"}},
         {"type": FLAG, "state_key": "", "content": FLAG_C}]
    if kind == "room":
        s.append({"type": "m.room.encryption", "state_key": "", "content": {"algorithm": "m.megolm.v1.aes-sha2"}})
        if sid: s.append({"type": "m.space.parent", "state_key": sid, "content": {"via": [SN], "canonical": True}})
    return s
def create(kind, name, sid):
    cc = {"m.federate": False}
    if kind == "space": cc["type"] = "m.space"
    body = {"name": name, "topic": "Nur Verified 18+ · Einladung nur über die Webseite" + (" · Ende-zu-Ende-verschlüsselt" if kind == "room" else ""),
            "visibility": "private", "preset": "private_chat", "room_version": "12", "creation_content": cc,
            "initial_state": init_state(kind, sid), "power_level_content_override": pl_want(kind, [])}
    s, j = c("POST", "/_matrix/client/v3/createRoom", body)
    if s != 200 or not isinstance(j.get("room_id"), str): err("Anlegen von %s fehlgeschlagen (%d)" % (kind, s)); return None
    return j["room_id"]
def verify(rid, kind):   # → (sicher?, Zustand) oder (None, None) wenn nicht lesbar
    s, j = c("GET", "/_synapse/admin/v1/rooms/%s/state" % q(rid))
    if s != 200 or not isinstance(j.get("state"), list): return None, None
    ev = {(e.get("type"), e.get("state_key")): e for e in j["state"] if isinstance(e, dict)}
    cr = (ev.get(("m.room.create", "")) or {})
    cc = cr.get("content") if isinstance(cr.get("content"), dict) else {}
    ok = cr.get("sender") == BOT and cc.get("m.federate") is False and (cc.get("type") == "m.space") == (kind == "space")
    return ok, ev
if not st.get("rl"):
    s, _ = c("POST", "/_synapse/admin/v1/users/%s/override_ratelimit" % q(BOT), {"messages_per_second": 0, "burst_count": 0})
    if s == 200: st["rl"] = True
allow = not lock and not only_rm
def ours(rid, kind):   # → True (von gnsystem ohne Föderation angelegt UND mit 🔞-Markierung) / False / None (nicht lesbar)
    ok, ev = verify(rid, kind)
    if ok is None: return None
    return bool(ok) and (((ev.get((FLAG, "")) or {}).get("content") or {}).get("adult") is True)
# Räume, die die Webseite kennt, gehören IMMER in den Abgleich – auch gesperrt/nur entfernen (Stand-Datei verloren → Not-Aus wirkt trotzdem)
if plan:
    sid = plan.get("space_id") or ""
    if not space and sid and ours(sid, "space"): space = {"key": "space", "id": sid, "name": NAME}
    for w in plan.get("rooms", []):
        if w.get("id") and w["key"] not in {r["key"] for r in rooms} and w["id"] not in {r["id"] for r in rooms} and ours(w["id"], "room"):
            rooms.append({"key": w["key"], "id": w["id"], "name": w["name"]})
neu = [w for w in inp.get("neu", []) if isinstance(w, dict)]
want_space = bool(inp.get("create_space")) or bool(neu) or bool(plan and plan.get("space"))
if allow and want_space and not space:
    sid = (plan or {}).get("space_id") or ""
    if sid and ours(sid, "space") is None: err("Space nicht lesbar – nichts angelegt")
    else:
        rid = create("space", NAME, None)
        if rid: space = {"key": "space", "id": rid, "name": NAME}
have = {r["key"] for r in rooms}
if allow and space:
    for w in list((plan or {}).get("rooms", [])) + neu:
        if w["key"] in have: continue
        if len(rooms) >= 20: err("höchstens 20 Räume"); break
        if w.get("id") and ours(w["id"], "room") is None: err("Raum nicht lesbar – nichts angelegt"); continue
        rid = create("room", w["name"], space["id"])   # bekannte eigene Räume sind oben schon übernommen
        if rid: rooms.append({"key": w["key"], "id": rid, "name": w["name"]}); have.add(w["key"])
members = {}
if allow and plan:
    for sub in plan["members"]:
        s, j = c("GET", "/_synapse/admin/v1/auth_providers/%s/users/%s" % (q(IDP), q(sub)))
        if s == 200 and isinstance(j.get("user_id"), str) and j["user_id"] != BOT: members[j["user_id"]] = sub
        elif s == 404: rep["ohne_konto"].append(sub)
        else: err("Konto-Zuordnung nicht lesbar (%d)" % s)
mods = {m for m, sub in members.items() if sub in set(plan.get("mods", []))} if plan else set()
fresh = {m for m, sub in members.items() if sub in set(plan.get("fresh", []))} if plan else set()
def set_block(rid, on):
    s, j = c("GET", "/_synapse/admin/v1/rooms/%s/block" % q(rid))
    isb = s == 200 and j.get("block") is True
    if on and not isb:
        s, _ = c("PUT", "/_synapse/admin/v1/rooms/%s/block" % q(rid), {"block": True})
        if s == 200: blocked.add(rid)
        else: err("Blockieren fehlgeschlagen (%d)" % s)
    elif not on and isb and rid in blocked:   # nur selbst blockierte Räume wieder freigeben
        s, _ = c("PUT", "/_synapse/admin/v1/rooms/%s/block" % q(rid), {"block": False})
        if s == 200: blocked.discard(rid)
# Zustand, den nur gnsystem setzt – ein anderer Absender heißt: jemand mit Synapse-Admin-Rechten (make_room_admin) oder ein Fehler
WATCH = ("m.room.power_levels", "m.room.join_rules", "m.room.history_visibility", "m.room.guest_access", "m.room.encryption", "m.room.canonical_alias",
         "m.room.server_acl", "m.room.avatar", "m.room.name", "m.room.topic", FLAG)
def sync_room(R, kind):
    rid = R["id"]
    if block: set_block(rid, True)   # Not-Aus: ZUERST blockieren – auch wenn der Zustand gerade nicht lesbar ist
    ok, ev = verify(rid, kind)
    if ok is None: err("Raum %s nicht lesbar" % rid[:40]); return False
    if not ok: err("Raum %s ist nicht sicher (Ersteller/Föderation) – gesperrt" % rid[:40])
    want = members if ok else {}
    wmods = (mods & set(want)) if ok else set()
    need_block = block or not ok
    set_block(rid, need_block)
    mem = {sk: e for (t, sk), e in ev.items() if t == "m.room.member" and isinstance(sk, str)}
    nf = sum(1 for u, e in mem.items() if u != BOT and (e.get("content") or {}).get("membership") == "invite" and e.get("sender") != BOT)
    nf += sum(1 for (t, sk), e in ev.items() if t in WATCH and e.get("sender") not in (None, BOT))
    nf += sum(1 for (t, sk), e in ev.items() if t in ("m.space.child", "m.space.parent") and e.get("sender") not in (None, BOT))
    if nf:
        rep["fremd"] += nf
        err("Raum %s: %d Änderung(en) nicht vom System-Konto (Synapse-Admin?) – wird zurückgesetzt" % (rid[:40], nf))
    for uid, e in sorted(mem.items()):
        if uid == BOT: continue
        if (e.get("content") or {}).get("membership") in ("join", "invite", "knock") and uid not in want:
            s, _ = c("POST", "/_matrix/client/v3/rooms/%s/kick" % q(rid), {"user_id": uid, "reason": "Kein Zugang (mehr) zu den 🔞-Räumen"})
            if s == 200: rep["kicked"] += 1
            else: err("Entfernen fehlgeschlagen (%d)" % s)
    if not ok: return False
    cont = lambda t, sk="": ((ev.get((t, sk)) or {}).get("content") or {})
    def fix(t, sk, content, count=True):
        s, _ = c("PUT", "/_matrix/client/v3/rooms/%s/state/%s/%s" % (q(rid), q(t), q(sk)), content)
        if s == 200:
            if count: rep["fixed"] += 1
            return True
        err("Einstellung %s nicht gesetzt (%d)" % (t, s)); return False
    if cont("m.room.join_rules").get("join_rule") != "invite": fix("m.room.join_rules", "", {"join_rule": "invite"})
    if cont("m.room.history_visibility").get("history_visibility") != "joined": fix("m.room.history_visibility", "", {"history_visibility": "joined"})
    if cont("m.room.guest_access").get("guest_access") != "forbidden": fix("m.room.guest_access", "", {"guest_access": "forbidden"})
    if kind == "room" and not cont("m.room.encryption").get("algorithm"): fix("m.room.encryption", "", {"algorithm": "m.megolm.v1.aes-sha2"})
    if cont(FLAG) != FLAG_C: fix(FLAG, "", FLAG_C)
    cur, wpl = cont("m.room.power_levels"), pl_want(kind, wmods)
    if any(cur.get(k) != v for k, v in wpl.items()):
        other = any(cur.get(k) != v for k, v in wpl.items() if k != "users")
        old = set((cur.get("users") or {}).keys()) - {BOT}
        if fix("m.room.power_levels", "", wpl, other):
            rep["promoted"] += len(wmods - old); rep["demoted"] += len(old - wmods)
    for (t, sk), e in sorted(ev.items(), key=lambda x: (str(x[0][0]), str(x[0][1]))):   # 🧩 nie Widgets/Integrationen in 🔞-Räumen (Element sperrt nicht je Raum)
        if t in ("im.vector.modular.widgets", "m.widget", "io.element.widgets.layout") and isinstance(sk, str) and (e.get("content") or {}): fix(t, sk, {})
    if kind == "room" and space and not cont("m.space.parent", space["id"]).get("via"): fix("m.space.parent", space["id"], {"via": [SN], "canonical": True})
    if kind == "space":
        for r in rooms:
            if not cont("m.space.child", r["id"]).get("via"): fix("m.space.child", r["id"], {"via": [SN]})
    own = {r["id"] for r in rooms} | ({space["id"]} if space else set())
    for (t, sk), e in sorted(ev.items(), key=lambda x: (str(x[0][0]), str(x[0][1]))):   # fremde Kinder/Eltern (z. B. ein Raum ohne Tor im 🔞-Space) → entfernen
        if t in ("m.space.child", "m.space.parent") and isinstance(sk, str) and sk not in own and (e.get("content") or {}).get("via"): fix(t, sk, {})
    s, j = c("GET", "/_matrix/client/v3/directory/list/room/%s" % q(rid))
    if s == 200 and j.get("visibility") != "private":
        s, _ = c("PUT", "/_matrix/client/v3/directory/list/room/%s" % q(rid), {"visibility": "private"})
        if s == 200: rep["fixed"] += 1
        else: err("Raumverzeichnis nicht korrigiert (%d)" % s)
    if not need_block:
        for uid in sorted(want):
            e = mem.get(uid) or {}; m = (e.get("content") or {}).get("membership")
            if m in ("join", "invite", "ban"): continue
            if m == "leave" and e.get("sender") == uid and uid not in fresh: continue   # selbst verlassen/abgelehnt → nicht erneut, außer frisch zugestimmt
            s, _ = c("POST", "/_matrix/client/v3/rooms/%s/invite" % q(rid), {"user_id": uid})
            if s == 200: rep["invited"] += 1
            else: err("Einladen fehlgeschlagen (%d)" % s)
    return True
if space: rep["space"] = {"id": space["id"], "ok": sync_room(space, "space")}
for r in rooms: rep["rooms"].append({"key": r["key"], "id": r["id"], "name": r["name"], "ok": sync_room(r, "room")})
out = {"v": 1, "space": space, "rooms": rooms, "blocked": sorted(blocked), "rl": bool(st.get("rl"))}
print("GNSTRIP=" + json.dumps({"state": out, "report": rep}, ensure_ascii=False))'
mx_web_in() { ( cd /tmp && setsid -w runuser -u "$APP_USER" -- "$@" ) 200>&- 9>&-; }   # wie mx_web, aber mit stdin des Aufrufers (Bericht an die Webseite)
mx_strip_plan() {   # Plan der Webseite, streng geprüft → JSON auf stdout; Rückgabe 1 = nicht lesbar/ungültig
    local out
    out=$(mx_web timeout 60 php "$WEB_DIR/$MX_TOOL" strip-plan 2>/dev/null) || return 1
    printf '%s' "$out" | python3 -I -c 'import json,re,sys
j=json.load(sys.stdin)
assert j.get("v")==1 and j.get("ok") is True
for k in ("lock","panik","space"): assert isinstance(j.get(k),bool)
assert type(j.get("serial")) is int and j["serial"]>=0
sub=re.compile(r"[0-9]{1,12}")
for k in ("members","mods","fresh"): assert isinstance(j.get(k),list) and all(isinstance(x,str) and sub.fullmatch(x) for x in j[k])
assert set(j["mods"])<=set(j["members"]) and set(j["fresh"])<=set(j["members"])
rid=re.compile(r"!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}(:[0-9]{1,5})?)")   # Raumversion 12: „!“ + Hash ohne Server (MSC4291)
assert isinstance(j.get("space_id"),str) and (j["space_id"]=="" or rid.fullmatch(j["space_id"]))
assert isinstance(j.get("name"),str) and 0<len(j["name"])<=80
assert isinstance(j.get("rooms"),list) and len(j["rooms"])<=20
for r in j["rooms"]:
    assert isinstance(r,dict) and isinstance(r.get("key"),str) and re.fullmatch(r"[wr][0-9a-f]{8}",r["key"])
    assert isinstance(r.get("name"),str) and 0<len(r["name"])<=60 and not re.search(r"[\x00-\x1f\x7f<>]",r["name"])
    assert isinstance(r.get("id"),str) and (r["id"]=="" or rid.fullmatch(r["id"]))
if j["lock"]: assert not j["members"] and not j["mods"]
print(json.dumps(j, ensure_ascii=False))' 2>/dev/null
}
mx_strip_jget() { python3 -I -c 'import json,sys; v=json.loads(sys.argv[1]).get(sys.argv[2]); print("1" if v is True else "0" if v is False else v)' "$1" "$2" 2>/dev/null; }
mx_bridge_ok() {   # mx_bridge_ok ROOM_ID → 0 nur, wenn die Ausschluss-Liste lesbar ist UND der Raum nicht darin steht (jede Brücke/jeder Bot MUSS das prüfen)
    [ -f "$MX_EXCLUDE" ] && [ ! -L "$MX_EXCLUDE" ] || return 1
    python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); assert j.get("v")==1 and isinstance(j.get("rooms"),list); sys.exit(1 if sys.argv[2] in j["rooms"] or not sys.argv[2].startswith("!") else 0)' "$MX_EXCLUDE" "${1:-}" 2>/dev/null
}
mx_strip_write() {   # mx_strip_write DATEI MODUS GRUPPE < Inhalt – atomar
    local f=$1 tmp; install -d -m 0750 "$(dirname "$f")" 2>/dev/null || true
    tmp=$(mktemp "$(dirname "$f")/.strip.XXXXXX") || return 1
    cat > "$tmp" && chmod "$2" "$tmp" && { [ -z "${3:-}" ] || chown "root:$3" "$tmp" 2>/dev/null || true; } && mv -f "$tmp" "$f" || { rm -f "$tmp"; return 1; }
}
mx_strip_sync() {   # mx_strip_sync [auto] – Optionen über Umgebung: MX_STRIP_NEU (JSON-Liste {key,name}), MX_STRIP_SPACE=1 (Space anlegen)
    mx_installed || return 0
    mx_load
    local mode=${1:-} plan="" lock=0 rmall=0 notaus=0 srv=0 serial=0 fails=0 state out res mark=$MX_HOME/strip-lock ff=$MX_HOME/strip-fehler p
    if ! { want web && [ -f "$WEB_DIR/$MX_TOOL" ]; }; then [ "$mode" = auto ] || warn "🔞-Räume: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || { [ "$mode" = auto ] || warn "🔞-Räume: kein System-Admin (ghostnode matrix install)."; return 0; }
    install -d -m 0700 "$MX_HOME"
    state=$(cat "$MX_STRIP" 2>/dev/null) || state='{}'
    python3 -I -c 'import json,sys; assert isinstance(json.loads(sys.argv[1]),dict)' "$state" 2>/dev/null || state='{}'
    serial=$(mx_strip_jget "$state" serial); [[ "$serial" =~ ^[0-9]{1,12}$ ]] || serial=0
    [ -f "$MX_DR_PANIK" ] && srv=1   # Not-Aus des Darkrooms (Marke der Darkroom-Wache)
    plan=$(mx_strip_plan) || plan=""
    if [ -n "$plan" ]; then
        echo 0 > "$ff"
        serial=$(mx_strip_jget "$plan" serial)
        [ "$(mx_strip_jget "$plan" lock)$(mx_strip_jget "$plan" panik)" != 00 ] && lock=1
        if [ "$srv" = 1 ]; then lock=1; [ "$(mx_strip_jget "$plan" lock)" = 1 ] || notaus=1; fi
    else
        fails=$(( $(cat "$ff" 2>/dev/null | tr -cd 0-9 | cut -c1-6 || echo 0) + 1 )); echo "$fails" > "$ff"
        if [ "$srv" = 0 ]; then p=$(MX_SAFETY=$MX_SAFETY mx_panik_lesen 2>/dev/null) || p=""; [ "$p" = 1 ] && srv=1; fi   # Rückfall: Stand des Agents
        if [ "$srv" = 1 ]; then lock=1; notaus=1
        elif [ "$fails" -ge "$MX_STRIP_FAIL_MAX" ]; then rmall=1; [ "$mode" = auto ] || warn "🔞-Räume: Webseite $fails-mal nicht lesbar – alle werden entfernt (fail closed)."
        else [ "$mode" = auto ] || warn "🔞-Räume: Plan der Webseite nicht lesbar – nichts geändert (Versuch $fails/$MX_STRIP_FAIL_MAX)."; return 1; fi
    fi
    if [ "$lock" = 1 ]; then
        [ -f "$mark" ] || { ( umask 077; echo "$serial" > "$mark" ); warn "🔞-Räume: Not-Aus – alle werden entfernt, Räume blockiert (freigeben nur die Besitzerin)."; }
    elif [ -f "$mark" ]; then
        if [ -n "$plan" ] && [ "$serial" -gt "$(m=$(tr -cd 0-9 < "$mark" | cut -c1-12); echo "${m:-0}")" ]; then rm -f "$mark"; ok "🔞-Räume: von der Besitzerin freigegeben"
        else lock=1; [ -n "$plan" ] && notaus=1; fi   # Webseite ohne Sperre, Marke noch da → Webseite sperren lassen
    fi
    if [ -n "${MX_STRIP_NEU:-}${MX_STRIP_SPACE:-}" ] && [ "$lock$rmall" != 00 ]; then warn "🔞-Räume gesperrt bzw. Webseite nicht lesbar – nichts angelegt."; fi
    if [ "$(mx_strip_jget "$state" space)" = None ] || [ -z "$(mx_strip_jget "$state" space)" ]; then   # noch kein Space: nur arbeiten, wenn etwas gewünscht ist
        if [ -z "${MX_STRIP_NEU:-}${MX_STRIP_SPACE:-}" ] && { [ -z "$plan" ] || [ "$(mx_strip_jget "$plan" space)" != 1 ]; }; then
            printf '{"v":1,"time":%s,"lock":%s,"rooms":0}\n' "$(date +%s)" "$([ "$lock" = 1 ] && echo true || echo false)" | mx_strip_write "$MX_STRIP_STATE" 640 "${APP_USER:-root}" || true
            # 🔗 sicher keine 🔞-Räume (kein Space im Stand UND Webseite kennt keine Raum-IDs) → leere Ausschluss-Liste, damit Brücken prüfen können
            if [ -n "$plan" ] && MX_J_P=$plan MX_J_ST=$state python3 -I -c 'import json,os,sys; p=json.loads(os.environ["MX_J_P"]); s=json.loads(os.environ["MX_J_ST"])
sys.exit(0 if not p["space"] and p["space_id"] == "" and all(r["id"] == "" for r in p["rooms"]) and not s.get("space") and not s.get("rooms") else 1)' 2>/dev/null; then
                printf '%s\n' '{"v": 1, "hinweis": "Diese Matrix-Räume sind für jede Brücke und jeden Bot gesperrt (ghostnode matrix strip).", "rooms": []}' | mx_strip_write "$MX_EXCLUDE" 644 || true
            fi
            return 0
        fi
    fi
    out=$(MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_BOT="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" MX_J_SN=$MX_SERVER_NAME MX_J_ST=$state MX_J_P=$plan \
        MX_J_L=$lock MX_J_R=$rmall MX_J_NEU="${MX_STRIP_NEU:-[]}" MX_J_CS="${MX_STRIP_SPACE:-0}" MX_J_NAME="$MX_STRIP_NAME" python3 -I -c 'import json,os
e=os.environ; p=json.loads(e["MX_J_P"]) if e["MX_J_P"] else None
print(json.dumps({"base": e["MX_J_B"], "token": e["MX_J_T"], "bot": e["MX_J_BOT"], "sn": e["MX_J_SN"], "idp": "oidc-'"$MX_IDP"'", "name": (p or {}).get("name") or e["MX_J_NAME"],
    "state": json.loads(e["MX_J_ST"]), "plan": p, "lock": e["MX_J_L"] == "1", "block": e["MX_J_L"] == "1", "nur_entfernen": e["MX_J_R"] == "1",
    "neu": json.loads(e["MX_J_NEU"]), "create_space": e["MX_J_CS"] == "1"}))' | python3 -I -c "$MX_STRIP_PY" 2>>"$MX_LOG") || true
    res=$(sed -n 's/^GNSTRIP=//p' <<<"$out" | tail -1)
    [ -n "$res" ] || { warn "🔞-Räume: Abgleich in GhostChat fehlgeschlagen (läuft Synapse? Protokoll: $MX_LOG)."; return 1; }
    MX_J_R=$res MX_J_S=$serial python3 -I -c 'import json,os; d=json.loads(os.environ["MX_J_R"])["state"]; d["serial"]=int(os.environ["MX_J_S"]); print(json.dumps(d, ensure_ascii=False))' \
        | mx_strip_write "$MX_STRIP" 600 || warn "🔞-Räume: Stand nicht gespeichert ($MX_STRIP)."
    MX_J_R=$res python3 -I -c 'import json,os; d=json.loads(os.environ["MX_J_R"])["state"]; ids=([d["space"]["id"]] if d.get("space") else [])+[r["id"] for r in d.get("rooms",[])]
print(json.dumps({"v": 1, "hinweis": "Diese Matrix-Räume sind für jede Brücke und jeden Bot gesperrt (ghostnode matrix strip).", "rooms": ids}))' \
        | mx_strip_write "$MX_EXCLUDE" 644 || warn "🔞-Räume: Ausschluss-Liste nicht geschrieben ($MX_EXCLUDE)."
    MX_J_R=$res MX_J_N=$notaus python3 -I -c 'import json,os,time; r=json.loads(os.environ["MX_J_R"]); rep=r["report"]
print(json.dumps({"v": 1, "time": int(time.time()), "lock": rep["lock"], "notaus": os.environ["MX_J_N"] == "1", "rooms": len(r["state"]["rooms"]), "space": bool(r["state"].get("space")),
    "invited": rep["invited"], "kicked": rep["kicked"], "promoted": rep["promoted"], "demoted": rep["demoted"], "fixed": rep["fixed"], "fremd": rep["fremd"], "fehler": rep["fehler"]}))' \
        | mx_strip_write "$MX_STRIP_STATE" 640 "${APP_USER:-root}" || true
    MX_J_R=$res MX_J_N=$notaus python3 -I -c 'import json,os; r=json.loads(os.environ["MX_J_R"])["report"]; r["notaus"]=os.environ["MX_J_N"]=="1"; print(json.dumps(r, ensure_ascii=False))' \
        | mx_web_in timeout 60 php "$WEB_DIR/$MX_TOOL" strip-melden >/dev/null 2>>"$MX_LOG" || { [ "$mode" = auto ] || warn "🔞-Räume: Bericht an die Webseite fehlgeschlagen."; }
    if [ "$mode" != auto ]; then
        MX_J_R=$res python3 -I -c 'import json,os; r=json.loads(os.environ["MX_J_R"]); p=r["report"]; s=r["state"]
print("  🔞 %s Space · %d Raum/Räume · %d eingeladen · %d entfernt · Moderation +%d/−%d · %d Einstellungen korrigiert%s" % ("1" if s.get("space") else "kein", len(s["rooms"]),
    p["invited"], p["kicked"], p["promoted"], p["demoted"], p["fixed"], (" · gesperrt" if p["lock"] else "")))
for f in p["fehler"]: print("  ⚠ " + f)'
    fi
    return 0
}
mx_strip_sperre() { ( flock -w "${MX_STRIP_WAIT:-50}" 9 || { warn "Sperre $MX_STRIP_LOCKF belegt – nächster Versuch."; exit 1; }; "$@" ) 9>"$MX_STRIP_LOCKF"; }
mx_strip_status() {
    mx_installed || { echo "💬 GhostChat ist nicht eingerichtet."; return 0; }
    mx_load
    local s; s=$(cat "$MX_STRIP" 2>/dev/null) || s='{}'
    echo "🔞 GhostStrip Chat (18+-Räume in GhostChat) – Mitglieder verwaltet nur ${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}"
    MX_J_S=$s python3 -I -c 'import json,os
try: d=json.loads(os.environ["MX_J_S"])
except Exception: d={}
sp=d.get("space") if isinstance(d.get("space"),dict) else None
print("  Space:       " + (sp["id"] if sp else "keiner – ghostnode matrix strip einrichten"))
for r in d.get("rooms",[]): print("  Raum:        %s  %s%s" % (r.get("name","?"), r.get("id","?"), " (blockiert)" if r.get("id") in d.get("blocked",[]) else ""))' 2>/dev/null
    echo "  Sperre:      $([ -f "$MX_HOME/strip-lock" ] && echo 'AN (Not-Aus) – alle entfernt, Räume blockiert; freigeben nur die Besitzerin (Zentrale → Server)' || echo aus)"
    printf '  %-32s %s\n' ghostnode-matrix-strip.timer "$(is_active ghostnode-matrix-strip.timer && echo läuft || echo aus)"
    [ -f "$MX_STRIP_STATE" ] && python3 -I -c 'import json,sys,time; d=json.load(open(sys.argv[1])); print("  Letzter Lauf: %s · %s eingeladen · %s entfernt%s" % (time.strftime("%d.%m. %H:%M", time.localtime(d.get("time",0))), d.get("invited",0), d.get("kicked",0), "".join(" · ⚠ "+f for f in d.get("fehler",[]))))' "$MX_STRIP_STATE" 2>/dev/null
    echo "  Brücken/Bots: ausgeschlossen über $MX_EXCLUDE (mx_bridge_ok) + Zustand dev.ghostnode-labs.adult in jedem Raum"
}
mx_strip_cmd() {   # ghostnode matrix strip [status|sync [auto]|einrichten|raum NAME]
    local sub=${ARGS[1]:-status} name
    case "$sub" in
        status) mx_strip_status ;;
        auto) mx_strip_sperre mx_strip_sync auto || true ;;
        sync|abgleich) mx_installed || die "GhostChat ist nicht eingerichtet."; mx_strip_sperre mx_strip_sync "${ARGS[2]:-}" ;;
        einrichten) mx_installed || die "GhostChat ist nicht eingerichtet."
            MX_STRIP_SPACE=1 MX_STRIP_NEU="[{\"key\":\"r$(mx_hex 4)\",\"name\":\"Allgemein\"}]" mx_strip_sperre mx_strip_sync || die "🔞-Räume nicht eingerichtet." ;;
        raum) mx_installed || die "GhostChat ist nicht eingerichtet."
            name=${ARGS[2]:-}
            name=$(printf '%s' "$name" | python3 -I -c 'import re,sys; n=" ".join(sys.stdin.read().split()); assert 0<len(n)<=60 and not re.search(r"[\x00-\x1f\x7f<>]",n); print(n)' 2>/dev/null) \
                || die "Aufruf: ghostnode matrix strip raum NAME (1–60 Zeichen, ohne < >)"
            MX_STRIP_NEU=$(MX_J_N=$name MX_J_K="r$(mx_hex 4)" python3 -I -c 'import json,os; print(json.dumps([{"key": os.environ["MX_J_K"], "name": os.environ["MX_J_N"]}], ensure_ascii=False))') \
                mx_strip_sperre mx_strip_sync || die "Raum nicht angelegt." ;;
        *) die "Aufruf: ghostnode matrix strip [status|sync|einrichten|raum NAME] – 🔞 GhostStrip Chat (18+-Räume, nur Verified 18+ über die Webseite)" ;;
    esac
}

# ---- 🛠 GhostChat-Admin: Synapse Admin (Awesome-Technologies/synapse-admin, Apache-2.0) auf https://chat.<domain>/admin/ – Standard AUS
# („ghostnode matrix admin an|aus|status“). Eigene Umsetzung; gelesen (nichts übernommen): synapse-admin 0.11.4 README.md (restrictBaseUrl,
# Pfad-Präfix), vite.config.ts (base './' → relative Pfade), src/index.tsx (config.json relativ), src/App.tsx (disableTelemetry), Release-Archiv.
# Stand 2026-12-13: 0.11.4 (07.03.2026) – 0.11.5/0.11.6 (08./12.12.) sind jünger als zwei Wochen und ohne Sicherheitskorrektur der Oberfläche.
# Neuer Stand: Tag aus „git ls-remote --tags https://github.com/Awesome-Technologies/synapse-admin“, synapse-admin-<v>.tar.gz der GitHub-Releases
# laden, sha256sum eintragen (das Projekt veröffentlicht keine Signatur), Inhalt prüfen (nur synapse-admin-<v>/…, eine assets/index-*.js).
#   Zugang   nginx auth_request vor /admin/ UND /admin-api/ → tools/chatadmin-tor.php im PHP-Pool der Webseite (inc/modules/chatadmin.php):
#            nur RootAdmins (Superuser-Liste) + Besitzerin, frische Bestätigung (Passwort + 2FA/Passkey), nie aus Anmeldungen ohne 2FA,
#            Not-Aus → 503. /admin-api/ = einziger Weg zur Admin-Schnittstelle: feste Liste erlaubter Pfade, 🔞-Räume gefiltert/abgelehnt,
#            jeder Aufruf im Audit-Log. /_synapse/admin bleibt auf matrix.<domain> und überall sonst 404 (oben in mx_nginx_text).
#   Anmeldung in Synapse Admin nur „Mit GhostNode anmelden“ (SSO über matrix.<domain>) mit dem EIGENEN Matrix-Konto – Synapse-Admin ist es
#            nur über den Abgleich (Superuser der Webseite). Das Token von gnsystem verlässt den Server nie.
#   Dateien  $MX_ADM_ROOT/synapse-admin-<v> (root, nur lesbar), eigene index.html (ohne Inline-Skript, ohne fremde Links) + config.json
#            (restrictBaseUrl = nur https://chat.<domain> – /_matrix/client/ und /_synapse/admin/ dort nur über den Filter); Einstellung für die Webseite $MX_ADM_ENV (0640 root:<Web-Benutzer>)
MX_ADM_VERSION=0.11.4
MX_ADM_SHA256=fe76fc198540b6ecd29cca0f689e61c6de1183f9d2a4b6662734c2e69cbcb2c9
MX_ADM_URL=${MX_ADM_URL:-https://github.com/Awesome-Technologies/synapse-admin/releases/download}
MX_ADM_ROOT=${MX_ADM_ROOT:-/var/www/ghostnode-chat-admin}
MX_ADM_ENV=${MX_ADM_ENV:-$CONF_DIR/matrix-admin.env}
MX_ADM_SOCK=${MX_ADM_SOCK:-/run/php/ghostnode.sock}           # PHP-Pool der Webseite (gn-web) – dort läuft das Tor
mx_adm_on() { [ -f "$MX_ADM_ENV" ] && [ ! -L "$MX_ADM_ENV" ]; }
mx_adm_pins_ok() {
    local bad=0
    [[ "${MX_ADM_VERSION:-}" =~ ^[0-9]{1,2}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ MX_ADM_VERSION ungültig" >&2; bad=1; }
    [[ "${MX_ADM_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || { echo "  ✖ MX_ADM_SHA256 ungültig (64 Hex-Zeichen nötig)" >&2; bad=1; }
    [ "${MX_ADM_URL:-}" = https://github.com/Awesome-Technologies/synapse-admin/releases/download ] || { echo "  ✖ MX_ADM_URL ist nicht die offizielle Quelle" >&2; bad=1; }
    return $bad
}
mx_adm_index_html() {   # eigene Startseite (statt der mitgelieferten): kein Inline-Skript (CSP script-src 'self'), keine fremden Links, Lizenz-Hinweis
    cat <<EOT
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>GhostChat-Admin</title>
<link rel="icon" href="./favicon.ico">
<script type="module" src="./assets/$1"></script>
</head>
<body>
<noscript>GhostChat-Admin braucht JavaScript.</noscript>
<div id="root"></div>
<p style="position:fixed;bottom:0;left:0;margin:0;padding:2px 8px;font:12px system-ui,sans-serif;color:#444;background:#eee">GhostChat-Admin · Synapse Admin $MX_ADM_VERSION (Apache-2.0, Awesome Technologies Innovationslabor GmbH) · unverändert, eigene Startseite</p>
</body>
</html>
EOT
}
mx_adm_config_json() {   # nur der eigene Ursprung chat.<domain> – dort gehen die Schnittstellen-Pfade nur an den Filter (nie direkt an Synapse)
    MX_J_U="https://$MX_WEB_HOST" python3 -I -c 'import json,os; print(json.dumps({"restrictBaseUrl": os.environ["MX_J_U"]}))'
}
mx_adm_fetch() {   # mx_adm_fetch VERSION – laden (nur wenn nötig), SHA-256 + Inhalt prüfen, eigene index.html + config.json, „current“ umstellen
    local v=$1 dir=$MX_ADM_ROOT/synapse-admin-$1 tmp out js n
    install -d -m 0755 "$MX_ADM_ROOT"
    if [ ! -f "$dir/.gn-ok" ]; then
        tmp=$(mktemp -d); out=$tmp/sa.tar.gz
        curl -fsSL --proto '=https' --tlsv1.2 --max-filesize 52428800 -m 300 -o "$out" "$MX_ADM_URL/$v/synapse-admin-$v.tar.gz" 2>>"$MX_LOG" \
            || { rm -rf "$tmp"; warn "Synapse Admin $v ließ sich nicht laden (Netz?)."; return 1; }
        if [ "$(sha256sum "$out" | cut -d' ' -f1)" != "$MX_ADM_SHA256" ]; then rm -rf "$tmp"; warn "Synapse Admin $v: Prüfsumme stimmt NICHT – nicht installiert."; return 1; fi
        # Listen erst ablegen, dann prüfen (siehe Element Web oben: kein „tar … | grep -q“)
        if ! tar -tzf "$out" > "$tmp/liste" 2>/dev/null || ! tar -tvzf "$out" > "$tmp/liste-v" 2>/dev/null || [ ! -s "$tmp/liste" ] \
            || grep -qvE "^synapse-admin-${v//./\\.}(/[A-Za-z0-9._-]+)*/?\$" "$tmp/liste" || grep -qE '(^|/)\.\.(/|$)' "$tmp/liste" || grep -qE '^[^-d]' "$tmp/liste-v"; then
            rm -rf "$tmp"; warn "Synapse Admin $v: Archiv enthält fremde Pfade oder Verweise – nicht installiert."; return 1
        fi
        tar -xzf "$out" -C "$tmp" --no-same-owner --no-same-permissions 2>>"$MX_LOG" || { rm -rf "$tmp"; warn "Synapse Admin $v: Entpacken fehlgeschlagen."; return 1; }
        n=$(find "$tmp/synapse-admin-$v/assets" -maxdepth 1 -type f -name 'index-*.js' 2>/dev/null | wc -l)
        [ "$n" = 1 ] || { rm -rf "$tmp"; warn "Synapse Admin $v: unerwarteter Aufbau (assets/index-*.js) – nicht installiert."; return 1; }
        rm -rf "$dir"; mv "$tmp/synapse-admin-$v" "$dir"; rm -rf "$tmp"
        : > "$dir/.gn-ok"
        ok "Synapse Admin $v (SHA-256 geprüft)"
    fi
    js=$(find "$dir/assets" -maxdepth 1 -type f -name 'index-*.js' -printf '%f\n' 2>/dev/null | head -n 1)
    [[ "$js" =~ ^index-[A-Za-z0-9_-]{1,40}\.js$ ]] || { warn "Synapse Admin $v: assets/index-*.js fehlt – neu laden: ghostnode matrix admin an"; rm -f "$dir/.gn-ok"; return 1; }
    mx_adm_index_html "$js" > "$dir/index.html.tmp" && mv -f "$dir/index.html.tmp" "$dir/index.html"
    mx_adm_config_json > "$dir/config.json.tmp" && mv -f "$dir/config.json.tmp" "$dir/config.json"
    chmod -R u=rwX,go=rX "$dir"; chown -R root:root "$dir" 2>/dev/null || true
    ln -sfn "synapse-admin-$v" "$MX_ADM_ROOT/current"
    local d; for d in "$MX_ADM_ROOT"/synapse-admin-*; do [ -d "$d" ] && [ "$d" != "$dir" ] && rm -rf "$d"; done
    return 0
}
mx_adm_env() {   # mx_adm_env [neu] – Einstellung für die Webseite (0640 root:<Web-Benutzer>); „neu“ = neue Generation (alte Tor-Sitzungen enden)
    # shellcheck disable=SC2034   # über save_kv geschrieben
    local MXA_HOST=$MX_WEB_HOST MXA_HS=$MX_HOST MXA_SN=$MX_SERVER_NAME MXA_SITE="https://${DOMAIN:?}" MXA_API="http://127.0.0.1:$MX_PORT" \
        MXA_BOT="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" MXA_IDP="oidc-$MX_IDP" MXA_EXCLUDE=$MX_EXCLUDE MXA_GEN MXA_KEY
    MXA_KEY=$(sed -n "s/^MXA_KEY='\\([A-Za-z0-9]*\\)'\$/\\1/p" "$MX_ADM_ENV" 2>/dev/null | tail -n 1) || MXA_KEY=""
    [[ "$MXA_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] || MXA_KEY=$(rand 64)
    [[ "$MXA_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] || { warn "GhostChat-Admin: Schlüssel ließ sich nicht erzeugen."; return 1; }
    MXA_GEN=$(sed -n "s/^MXA_GEN='\\([0-9a-f]*\\)'\$/\\1/p" "$MX_ADM_ENV" 2>/dev/null | tail -n 1) || MXA_GEN=""
    { [ "${1:-}" = neu ] || ! [[ "$MXA_GEN" =~ ^[0-9a-f]{32}$ ]]; } && MXA_GEN=$(mx_hex 16)
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$MX_ADM_ENV.neu" MXA_HOST MXA_HS MXA_SN MXA_SITE MXA_API MXA_BOT MXA_IDP MXA_EXCLUDE MXA_GEN MXA_KEY ) || { warn "GhostChat-Admin: Einstellung nicht geschrieben."; return 1; }
    chown root:"${APP_USER:-root}" "$MX_ADM_ENV.neu" 2>/dev/null || true; chmod 640 "$MX_ADM_ENV.neu"; mv -f "$MX_ADM_ENV.neu" "$MX_ADM_ENV"
}
# 💬 Reiter „GhostChat“ der Zentrale (inc/modules/ghostchat.php, Webseite ruft Synapse serverseitig auf): je Synapse-Admin aus dem Abgleich
# („A“: RootAdmin + Recht chat.access + käme selbst durchs 🔞-Tor + 2FA) ein persönlicher Zugang für SEIN Matrix-Konto – ausgestellt von
# gnsystem über „Als Benutzer anmelden“ (Synapse docs/admin_api/user_admin_api.md, POST /_synapse/admin/v1/users/<id>/login, valid_until_ms):
# höchstens MX_ADM_TOK_TTL gültig, nach MX_ADM_TOK_RENEW erneuert (alter abgemeldet), fällt der Abgleich aus → läuft ab. Datei
# $MX_ADM_ENV.<GhostID>.token (0640 root:<Web-Benutzer>), nur hier geschrieben; nie in argv, Protokoll, Datenbank oder HTML. Wer nicht mehr
# Synapse-Admin über den Abgleich ist (oder „admin aus“): Zugang abgemeldet + Datei weg. Das Token von gnsystem verlässt den Server weiterhin nie.
MX_ADM_TOK_TTL=${MX_ADM_TOK_TTL:-3600}
MX_ADM_TOK_RENEW=${MX_ADM_TOK_RENEW:-1800}
mx_adm_tokens() {   # mx_adm_tokens GNSYNC-JSON – Zugänge an die Liste „admins“ anpassen (bei „admin aus“: alle weg)
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || return 0
    local res=$1 out
    mx_adm_on || res='{"admins":[]}'
    out=$(MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_K="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" MX_J_SN=$MX_SERVER_NAME MX_J_R=$res \
        MX_J_P=$MX_ADM_ENV MX_J_G="${APP_USER:-root}" MX_J_V=$MX_ADM_TOK_TTL MX_J_N=$MX_ADM_TOK_RENEW python3 -I -c 'import json,os
e=os.environ; r=json.loads(e["MX_J_R"])
print(json.dumps({"base": e["MX_J_B"], "token": e["MX_J_T"], "idp": "oidc-'"$MX_IDP"'", "keep": e["MX_J_K"], "sn": e["MX_J_SN"], "admins": r.get("admins"),
    "prefix": e["MX_J_P"], "group": e["MX_J_G"], "valid": int(e["MX_J_V"]), "renew": int(e["MX_J_N"])}))' | mx_py admtok 2>>"$MX_LOG") || out=""
    case "$out" in GNADMTOK=*) return 0 ;; esac
    warn "GhostChat (Zentrale): persönliche Zugänge nicht abgeglichen – bestehende laufen spätestens nach $((MX_ADM_TOK_TTL / 60)) min ab (Protokoll: $MX_LOG)."
    return 1
}
mx_adm_exclude_ensure() {   # die Webseite sperrt Raum-Funktionen, solange die 🔞-Ausschluss-Liste fehlt – darum einmal anlegen (aus dem Stand von „strip“)
    [ -f "$MX_EXCLUDE" ] && return 0
    MX_J_S=$(cat "$MX_STRIP" 2>/dev/null || echo '{}') python3 -I -c 'import json,os
try: d=json.loads(os.environ["MX_J_S"])
except Exception: d={}
d=d if isinstance(d,dict) else {}
ids=([d["space"]["id"]] if isinstance(d.get("space"),dict) and isinstance(d["space"].get("id"),str) else [])+[r["id"] for r in d.get("rooms",[]) if isinstance(r,dict) and isinstance(r.get("id"),str)]
print(json.dumps({"v": 1, "hinweis": "Diese Matrix-Räume sind für jede Brücke und jeden Bot gesperrt (ghostnode matrix strip).", "rooms": ids}))' | mx_strip_write "$MX_EXCLUDE" 644
}
mx_adm_tor() {   # mx_adm_tor AKTION [ohne-body] – FastCGI an tools/chatadmin-tor.php im Pool der Webseite (api: hinter dem Tor, sonst Tor-Pfad selbst)
    [ "$1" = api ] || echo "        auth_request off;"
    echo "        fastcgi_pass unix:$MX_ADM_SOCK;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME $WEB_DIR/tools/chatadmin-tor.php;"
    echo "        fastcgi_param SCRIPT_NAME /_gn_admin;"
    echo "        fastcgi_param GN_CHATADMIN $1;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    if [ "${2:-}" = ohne-body ]; then echo "        fastcgi_pass_request_body off;"; echo "        fastcgi_param CONTENT_LENGTH \"\";"; echo "        fastcgi_param CONTENT_TYPE \"\";"; fi
}
mx_adm_gate() {   # Tor-Zeilen für /admin/ und /admin-api/ (Sperren nie mit „return“ – das liefe vor auth_request)
    echo "        auth_request /_gn_admin/pruefen;"
    echo "        auth_request_set \$gn_adm_why \$upstream_http_x_gn_why;"
    echo "        error_page 401 = @gn_adm_anmelden;"
    echo "        error_page 403 = @gn_adm_verweigert;"
    echo "        access_log off;"   # Anmelde-Token (loginToken) und Raum-IDs nie ins nginx-Protokoll – das Audit-Log der Webseite zählt jeden Aufruf
}
mx_adm_nginx() {   # Orte im Server-Block von chat.<domain> (nur bei „admin an“ und mit HTTPS; bei Not-Aus gibt es sie gar nicht)
    echo "    # GN-MATRIX-ADMIN: 🛠 GhostChat-Admin (Synapse Admin) – jede Anfrage nur mit gültiger Tor-Sitzung (inc/modules/chatadmin.php)"
    echo "    location = /admin { return 301 /admin/; }"
    echo "    location ^~ /admin/ {"
    mx_adm_gate
    echo "        alias $MX_ADM_ROOT/current/;"
    echo "        index index.html;"
    echo "        limit_except GET HEAD { deny all; }"
    mx_nginx_sec "        "
    echo "        add_header X-Frame-Options DENY always;"
    echo "        add_header Cache-Control no-store always;"
    echo "        add_header X-Robots-Tag \"noindex, nofollow\" always;"
    echo "        add_header Content-Security-Policy \"default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; manifest-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'\" always;"
    echo "    }"
    local loc
    # /admin-api/ = Weg zur Admin-Schnittstelle: Liste erlaubter Pfade + 🔞-Filter in PHP, dann 127.0.0.1:$MX_PORT. Synapse Admin 0.11.4 nimmt als
    # Server-Adresse nur einen Ursprung ohne Pfad – darum gehen auf chat.<domain> auch /_matrix/client/ und /_synapse/admin/ an denselben Filter
    # (mxa_api_uri bildet sie auf /admin-api/… ab). Element spricht nie mit chat.<domain>/_matrix (Homeserver ist matrix.<domain>); Synapse direkt nie.
    for loc in /admin-api/ /_matrix/client/ /_synapse/admin/; do
        echo "    location ^~ $loc {"
        mx_adm_gate
        echo "        client_max_body_size 64k;"
        mx_adm_tor api
        echo "        fastcgi_read_timeout 120s;"
        echo "    }"
    done
    echo "    location ^~ /_synapse/ { return 404; }"   # alles andere unter /_synapse (auch /_synapse/admin ohne Schrägstrich) nie
    echo "    location = /_gn_admin/pruefen {"; echo "        internal;"; mx_adm_tor pruefen ohne-body; echo "    }"
    echo "    location = /_gn_admin/einlass {"; echo "        access_log off;"; mx_adm_tor einlass ohne-body; echo "    }"   # Ticket im Link: nie ins Protokoll
    echo "    location = /_gn_admin/abmelden {"; mx_adm_tor abmelden ohne-body; echo "    }"
    echo "    location @gn_adm_anmelden {"; echo "        access_log off;"; mx_adm_tor start ohne-body; echo "    }"   # Adresse kann ?loginToken=… tragen (SSO-Rückkehr)
    echo "    location @gn_adm_verweigert {"
    echo "        auth_request off;"
    echo "        access_log off;"
    echo "        default_type text/plain;"
    echo "        if (\$gn_adm_why = panik) { add_header Retry-After 600 always; return 503 \"GhostChat-Admin: Not-Aus der Webseite – geschlossen.\"; }"
    echo "        return 403 \"Kein Zugang zum GhostChat-Admin.\";"
    echo "    }"
}
mx_adm_preflight() {
    mx_installed || die "GhostChat ist nicht eingerichtet – zuerst: ghostnode matrix install"
    mx_adm_pins_ok || die "Synapse-Admin-Stand nicht fest eingetragen (siehe oben) – nichts installiert."
    want web || die "Der GhostChat-Admin braucht die Webseite auf diesem Server (das Tor läuft in ihrem PHP-Pool)."
    local f; for f in chatadmin-gate.php tools/chatadmin-tor.php inc/modules/chatadmin.php; do
        [ -f "$WEB_DIR/$f" ] || die "Webseite zu alt für den GhostChat-Admin ($f fehlt) – zuerst: ghostnode update"
    done
    [ -e "$MX_ADM_SOCK" ] || die "PHP-Pool der Webseite ($MX_ADM_SOCK) fehlt – zuerst: ghostnode update"
    nginx -V 2>&1 | grep -- '--with-http_auth_request_module' >/dev/null || die "nginx ohne auth_request-Modul – ohne Tor wird der GhostChat-Admin nicht eingerichtet."
    [ -s "$MX_LE_LIVE/$MX_HOST/fullchain.pem" ] || die "GhostChat hat noch kein HTTPS-Zertifikat – zuerst: ghostnode matrix install"
    [ "${MX_SSO:-0}" = 1 ] || warn "„Mit GhostID anmelden“ ist in GhostChat noch aus – im GhostChat-Admin kann sich so niemand anmelden."
    return 0
}
mx_adm_an() {
    mx_load; mx_adm_preflight
    step "🛠 GhostChat-Admin (Synapse Admin $MX_ADM_VERSION) – https://$MX_WEB_HOST/admin/"
    mx_adm_fetch "$MX_ADM_VERSION" || die "Synapse Admin nicht installiert – GhostChat-Admin bleibt aus."
    mx_adm_exclude_ensure || die "🔞-Ausschluss-Liste ($MX_EXCLUDE) nicht geschrieben – GhostChat-Admin bleibt aus."
    mx_adm_env neu || die "Einstellung für die Webseite nicht geschrieben – GhostChat-Admin bleibt aus."
    if ! mx_mit_sperre mx_nginx_write leise; then rm -f "$MX_ADM_ENV"; die "nginx-Konfiguration fehlerhaft – zurückgenommen, GhostChat-Admin bleibt aus: ${MX_NGINX_WHY:-?}"; fi
    ok "GhostChat-Admin an: https://$MX_WEB_HOST/admin/ – nur RootAdmins + Besitzerin, frische Bestätigung (Passwort + 2FA/Passkey), Not-Aus → 503"
    echo "  Anmeldung dort: „Mit GhostID anmelden“ mit dem eigenen Matrix-Konto (Synapse-Admin über den Abgleich: ghostnode superuser …)."
    echo "  /_synapse/admin bleibt von außen gesperrt; 🔞-Räume sind im GhostChat-Admin unsichtbar (nur die Besitzerin mit Darkroom-Zugang)."
}
mx_adm_aus() {
    mx_load
    rm -f "$MX_ADM_ENV"   # zuerst: ohne Einstellung lässt das Tor niemanden durch (auch wenn nginx gleich scheitert)
    if mx_installed; then mx_adm_tokens '{"admins":[]}' || true; fi   # 💬 Zugänge der Zentrale abmelden …
    rm -f "$MX_ADM_ENV".*.token "$MX_ADM_ENV".*.token.neu   # … und Dateien weg (auch wenn Synapse gerade nicht antwortet)
    if mx_installed; then mx_mit_sperre mx_nginx_write leise || warn "nginx nicht neu geschrieben (${MX_NGINX_WHY:-?}) – das Tor ist trotzdem zu (Einstellung entfernt)."; fi
    rm -rf "$MX_ADM_ROOT"
    ok "GhostChat-Admin aus (Tor zu, /admin/ entfernt; /_synapse/admin bleibt von außen gesperrt)"
}
mx_adm_status() {
    mx_load
    if mx_adm_on; then
        echo "🛠 GhostChat-Admin: an – https://$MX_WEB_HOST/admin/ (Synapse Admin $(readlink "$MX_ADM_ROOT/current" 2>/dev/null | sed 's/^synapse-admin-//' || echo '?'), fest: $MX_ADM_VERSION)"
        [ "$(stat -c %a "$MX_ADM_ENV" 2>/dev/null)" = 640 ] && echo "  Einstellung: $MX_ADM_ENV (0640, nur root + Webseite)" || echo "  ⚠ Einstellung $MX_ADM_ENV unsicher – das Tor lässt niemanden durch; neu: ghostnode matrix admin an"
        [ -f "$MX_ADM_ROOT/current/index.html" ] || echo "  ⚠ Dateien fehlen – neu: ghostnode matrix admin an"
        grep -q 'GN-MATRIX-ADMIN' "$MX_NGINX_DIR/sites-available/$MX_SITE" 2>/dev/null && echo "  nginx:       Tor (auth_request) vor /admin/ und /admin-api/" || echo "  nginx:       ohne /admin/ (Not-Aus oder noch kein HTTPS)"
        echo "  Zugang:      RootAdmins (RootAdmin-Liste) + Besitzerin, frische Bestätigung, Audit jedes Aufrufs; 🔞-Räume gefiltert"
        echo "  Zentrale:    💬 GhostChat – $(find "$(dirname "$MX_ADM_ENV")" -maxdepth 1 -type f -name "$(basename "$MX_ADM_ENV").*.token" 2>/dev/null | wc -l) persönliche(r) Zugang/Zugänge (je $((MX_ADM_TOK_TTL / 60)) min gültig, Abgleich alle 5 min)"
    else
        echo "🛠 GhostChat-Admin: aus (Standard) – einschalten: ghostnode matrix admin an"
    fi
}
mx_adm_pflege() {   # aus mx_install („ghostnode update“): fester Stand, Startseite, config.json, Einstellung (gleiche Generation)
    mx_adm_on || return 0
    mx_adm_fetch "$MX_ADM_VERSION" || { warn "GhostChat-Admin: Dateien nicht erneuert (bleiben, wie sie sind)."; }
    mx_adm_exclude_ensure || true
    mx_adm_env || warn "GhostChat-Admin: Einstellung nicht erneuert."
    return 0
}
mx_adm_cmd() {   # ghostnode matrix admin [status|an|aus]
    case "${ARGS[1]:-status}" in
        status) mx_adm_status ;;
        an|on) mx_adm_an ;;
        aus|off) mx_adm_aus ;;
        *) die "Aufruf: ghostnode matrix admin [status|an|aus] – 🛠 GhostChat-Admin (Synapse Admin) auf chat.<domain>/admin/, Standard aus" ;;
    esac
}

# ---- install / update / status / backup / remove
mx_install() {   # mx_install [neu|update|pflege] – „pflege“ (aus „ghostnode update“): nie den Synapse-/Element-Stand wechseln
    local mode=${1:-neu} fresh=0 brc switch=0
    [ "$mode" = pflege ] || mx_args   # „ghostnode update“: eigene Optionen nie als GhostChat-Angaben lesen
    mx_load
    [ -n "${MX_ARG_FED:-}" ] && MX_FED=$MX_ARG_FED
    [ -n "${MX_ARG_ALLOW_SET:-}" ] && MX_FED_ALLOW=$MX_ARG_ALLOW
    [ -n "${MX_ARG_UP:-}" ] && MX_UPLOAD_MB=$MX_ARG_UP
    if [ -n "${MX_ARG_E2E:-}" ]; then MX_E2E=$MX_ARG_E2E; [ "$MX_E2E" = alle ] && warn "Verschlüsselung „alle“: jeder NEUE Raum wird Ende-zu-Ende-verschlüsselt – Brücken (Discord/Telegram) gehen nur in Räumen, die bewusst unverschlüsselt angelegt werden; bestehende Räume bleiben, wie sie sind (abschalten geht in einem Raum nie)."; fi
    [ -n "${MX_ARG_DIR:-}" ] && MX_DIR=$MX_ARG_DIR
    if [ -n "${MX_FED_ALLOW:-}" ] && [ "${MX_FED:-0}" != 1 ]; then warn "--erlaubt gilt nur mit --foederation=an – Föderation bleibt aus."; fi
    mx_installed || fresh=1
    mx_preflight
    if [ "$fresh" = 1 ] || [ -z "${MX_IMAGE_RUN:-}" ]; then switch=1
    elif [ "$MX_IMAGE_RUN" != "$MX_IMAGE" ] || [ "$(mx_element_ver)" != "$MX_ELEMENT_VERSION" ]; then
        if [ "$mode" = update ]; then switch=1
        else warn "GhostChat: neuer fester Stand wartet (Synapse $MX_VERSION / Element $MX_ELEMENT_VERSION, läuft: $(mx_run_version) / $(mx_element_ver)) – einspielen mit: ghostnode matrix update"; fi
    fi
    step "💬 GhostChat (Synapse $([ "$switch" = 1 ] && echo "$MX_VERSION" || mx_run_version)) – $MX_WEB_HOST · $MX_HOST · Konten @name:$MX_SERVER_NAME"
    if [ "$switch" = 1 ] && [ "$fresh" = 0 ]; then   # nie ein Stand-Wechsel (Datenbank-Migration!) ohne geprüftes Backup
        if [ -x "$MX_BACKUP_BIN" ]; then
            brc=0; run_backup || brc=$?
            case $brc in 0|3) ok "Backup vor dem GhostChat-Update" ;; *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2; die "Backup fehlgeschlagen (Code $brc) – GhostChat-Update abgebrochen (nichts verändert)." ;; esac
        else ( mx_backup_now ) || die "GhostChat-Backup fehlgeschlagen – Update abgebrochen (nichts verändert)."; fi
    fi
    mx_docker
    mx_env_ensure
    [ "$switch" = 1 ] && MX_IMAGE_RUN=$MX_IMAGE
    mx_save   # ab hier gilt GhostChat als eingerichtet (Wiederholung mit „ghostnode matrix install“ setzt fort)
    mx_mit_sperre mx_nginx_write leise || true
    mx_cert
    mx_mit_sperre mx_nginx_write || die "nginx-Konfiguration für $MX_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): ${MX_NGINX_WHY:-?}"
    mx_sso
    if [ "$switch" = 1 ] || [ ! -f "$MX_WEB_ROOT/current/index.html" ]; then mx_element "$MX_ELEMENT_VERSION" || [ -f "$MX_WEB_ROOT/current/index.html" ] || warn "Web-Client fehlt noch – erneut: ghostnode matrix install"
    else mx_element "$(mx_element_ver)" || true; fi
    if declare -F mxb_vorbereiten >/dev/null; then mxb_vorbereiten "$switch" || true; fi   # 🔗 Brücken (Block „gn-matrixbruecke“, 72-matrixbruecke.sh)
    mx_adm_pflege   # 🛠 GhostChat-Admin: nur wenn an (Standard aus)
    mx_files
    mx_backup_hook
    mx_units
    if mx_healthy; then ok "Synapse antwortet ($(mx_base)/health)"
    else warn "Synapse antwortet (noch) nicht – ghostnode matrix logs"; fi
    MX_INSTALLED=$(mx_run_version); mx_save
    mx_bot || true
    mx_botr_pflege || true   # 🤖 Recht „Räume anlegen“ des Bot-Kontos nachprüfen
    mx_sync || true
    if declare -F mxb_nach_start >/dev/null; then mxb_nach_start || true; fi   # 🔗 Brücken: Datenbanken, Timer, Backup-Hook
    mx_state || true
    mx_calls_hint
    ok "GhostChat bereit: https://$MX_WEB_HOST · Homeserver https://$MX_HOST · Konten @name:$MX_SERVER_NAME · Föderation $([ "${MX_FED:-0}" = 1 ] && echo "an${MX_FED_ALLOW:+ (nur $MX_FED_ALLOW)}" || echo aus)"
    [ "${MX_SSO:-0}" = 1 ] || warn "Noch keine Anmeldung möglich – HTTPS + Webseite nötig, dann erneut: ghostnode matrix install"
    echo "  Zugang: Recht „chat.access“ in einer Rolle vergeben (Zentrale → Rollen); Firewall: nur 443 (Föderation läuft über 443, Port 8448 bleibt zu)."
}
mx_status() {
    if ! mx_installed; then echo "💬 GhostChat: nicht eingerichtet – ghostnode matrix install [--domain=matrix.${DOMAIN:-example.org}] [--web=chat.${DOMAIN:-example.org}]"; return 0; fi
    mx_load
    echo "💬 GhostChat  https://$MX_WEB_HOST  (Homeserver https://$MX_HOST, Konten @name:$MX_SERVER_NAME)"
    echo "  Stand:       Synapse $(mx_run_version) (fest: $MX_VERSION) · Element Web $(mx_element_ver) (fest: $MX_ELEMENT_VERSION)$([ "$(mx_img)" != "$MX_IMAGE" ] || [ "$(mx_element_ver)" != "$MX_ELEMENT_VERSION" ] && echo ' – einspielen: ghostnode matrix update')"
    echo "  Anmeldung:   $([ "${MX_SSO:-0}" = 1 ] && echo 'nur Mit GhostNode (Recht chat.access)' || echo 'aus (HTTPS/Webseite fehlt)')   Passwörter/Registrierung: aus   Upload bis ${MX_UPLOAD_MB} MB"
    echo "  Integrations-Manager: $(mx_integ_text) – ghostnode matrix erweiterungen ghostextensions|scalar|aus"
    echo "  Verschlüsselung: $(mx_e2e_text) – ändern: ghostnode matrix update --verschluesselung=alle|privat"
    echo "  Löschfristen: IPs ${MX_IPS_DAYS} T · fremde Medien $([ "$MX_RET_REMOTE_DAYS" = 0 ] && echo aus || echo "${MX_RET_REMOTE_DAYS} T") · eigene Medien $([ "$MX_RET_MEDIA_DAYS" = 0 ] && echo aus || echo "${MX_RET_MEDIA_DAYS} T") · Nachrichten $([ "$MX_RET_MSG_DAYS" = 0 ] && echo aus || echo "${MX_RET_MSG_DAYS} T") – ghostnode matrix aufbewahrung"
    echo "  Raumverzeichnis: $(mx_dir_text) – ändern: ghostnode matrix update --verzeichnis=alle|admins|aus"
    echo "  Standard-Space: $([ -n "$MX_STD_ID" ] && echo "$MX_STD_ID – automatischer Beitritt $([ "$MX_STD_AUTO" = 1 ] && echo an || echo aus)" || echo 'nicht eingerichtet') – ghostnode matrix standard"
    echo "  Föderation:  $([ "${MX_FED:-0}" = 1 ] && echo "an${MX_FED_ALLOW:+ – nur: $MX_FED_ALLOW}" || echo 'aus (Standard)')"
    echo "  Not-Aus:     $([ -f "$MX_HOME/panik-down" ] && echo 'an – GhostChat gesperrt' || echo aus)"
    mx_calls_status
    local u; for u in "$MX_UNIT" ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer ghostnode-matrix-strip.timer; do printf '  %-32s %s\n' "$u" "$(is_active "$u" && echo läuft || echo aus)"; done
    printf '  %-32s %s\n' "Synapse /health" "$(MX_WAIT=1 mx_healthy && echo OK || echo 'keine Antwort')"
    echo "  Backup:      täglich ($CONF_DIR/backup.d/matrix.sh) – jetzt: ghostnode matrix backup"
}
mx_rcpt_ok() {   # age-Empfänger nur, wenn Datei + Ordner root gehören und für niemand sonst schreibbar sind (wie ghostnode-backup)
    local f=${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt} x
    [ -s "$f" ] && [ ! -L "$f" ] && command -v age >/dev/null || return 1
    for x in "$f" "$(dirname "$f")"; do [ "$(stat -c %u "$x" 2>/dev/null)" = 0 ] && (( ! (8#$(stat -c %a "$x") & 8#022) )) || return 1; done
    return 0
}
mx_backup_now() {   # eigenes GhostChat-Backup, geprüft (Hook ohne Fehler, Dump nicht leer, tar -t), mit den age-Empfängern verschlüsselt → MX_BACKUP_DATEI
    mx_installed || die "GhostChat ist hier nicht eingerichtet."
    mx_load
    [ -f "$CONF_DIR/backup.d/matrix.sh" ] && conf_source_ok "$CONF_DIR/backup.d/matrix.sh" || die "Backup-Hook $CONF_DIR/backup.d/matrix.sh fehlt – zuerst: ghostnode matrix install"
    install -d -m 0700 "$MX_BACKUPS"
    local w t out n=1; w=$(mktemp -d "$MX_BACKUPS/.matrix-XXXXXX"); t=$(date +%Y%m%d-%H%M%S); chmod 700 "$w"
    # shellcheck disable=SC2034   # W liest der Hook
    if ! ( W=$w; MX_BACKUP_FEHLER=0; # shellcheck source=/dev/null
           . "$CONF_DIR/backup.d/matrix.sh"; [ "$MX_BACKUP_FEHLER" = 0 ] ); then rm -rf "$w"; die "GhostChat-Backup fehlgeschlagen (Hook) – nichts gespeichert."; fi
    [ -s "$w/matrix-datenbank.dump" ] && tar -tzf "$w/matrix-daten.tar.gz" >/dev/null 2>&1 && tar -tzf "$w/matrix-einstellungen.tar.gz" >/dev/null 2>&1 \
        || { rm -rf "$w"; die "GhostChat-Backup unvollständig – nichts gespeichert."; }
    while [ -e "$MX_BACKUPS/matrix-$t.tar.age" ] || [ -e "$MX_BACKUPS/matrix-$t.tar" ]; do t=${t%%_*}_$n; n=$((n + 1)); done
    if mx_rcpt_ok; then
        out=$MX_BACKUPS/matrix-$t.tar.age
        ( umask 077; tar -cf - -C "$w" . | age -R "${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt}" -o "$out.tmp" ) && [ -s "$out.tmp" ] && mv -f "$out.tmp" "$out" \
            || { rm -rf "$w" "$out.tmp"; die "GhostChat-Backup: Verschlüsseln fehlgeschlagen – nichts gespeichert."; }
    else
        warn "GhostChat-Backup unverschlüsselt – öffentlichen age-Schlüssel in ${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt} eintragen (server/SECURITY.md)."
        out=$MX_BACKUPS/matrix-$t.tar
        ( umask 077; tar -cf "$out.tmp" -C "$w" . ) && mv -f "$out.tmp" "$out" || { rm -rf "$w" "$out.tmp"; die "GhostChat-Backup: Archiv nicht geschrieben."; }
    fi
    chmod 600 "$out"; rm -rf "$w"
    MX_BACKUP_DATEI=$out
    ok "GhostChat-Backup geprüft und gespeichert: $out (Datenbank + Signaturschlüssel + Medien + Einstellungen$([[ "$out" == *.age ]] && echo ', verschlüsselt'))"
}
mx_remove() {   # Dienst, Container, nginx, Timer, Hook, OIDC-App weg – Daten + Schlüssel bleiben (außer --daten-loeschen nach geprüftem Backup)
    mx_installed || { ok "GhostChat ist nicht eingerichtet."; return 0; }
    mx_load
    local wipe=0 a ans u; for a in "${ARGS[@]}"; do [ "$a" = --daten-loeschen ] && wipe=1; done
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        read -r -p "  GhostChat abschalten$([ "$wipe" = 1 ] && echo ' UND alle Chats + Datenbank + Signaturschlüssel löschen')? Tippe ENTFERNEN: " ans; [ "$ans" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "💬 GhostChat entfernen"
    if [ "$wipe" = 1 ]; then ( mx_backup_now ) || die "GhostChat-Backup fehlgeschlagen – NICHTS entfernt, Daten bleiben."
    elif [ -x "$MX_BACKUP_BIN" ]; then if run_backup; then ok "Backup vorher"; else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi; fi
    for u in ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer ghostnode-matrix-strip.timer "$MX_UNIT.service"; do [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl disable --now "$u" >/dev/null 2>&1 || true; }; done
    [ -f "$MX_COMPOSE_DIR/docker-compose.yml" ] && { mx_log mx_dc down || true; }
    rm -f "$MX_UNIT_DIR/$MX_UNIT.service" "$MX_UNIT_DIR/ghostnode-matrix-"{wache,sync,strip}.{service,timer}
    if declare -F mxank_entfernen >/dev/null; then mxank_entfernen; fi   # 📣 Ankündigungs-Timer
    if declare -F mxb_entfernen >/dev/null; then mxb_entfernen; fi   # 🔗 Brücken-Timer + Hook
    [ "${HAS_SYSTEMD:-1}" = 1 ] && systemctl daemon-reload
    rm -f "$MX_NGINX_DIR/sites-enabled/$MX_SITE" "$MX_NGINX_DIR/sites-available/$MX_SITE" "$CONF_DIR/backup.d/matrix.sh" "$MX_STATE" "$MX_STRIP_STATE"   # Ausschluss-Liste für Brücken bleibt (fail closed)
    nginx -t >/dev/null 2>&1 && { svc reload nginx 9>&- 2>/dev/null || true; }
    if want web && [ -f "$WEB_DIR/$MX_TOOL" ]; then mx_web php "$WEB_DIR/$MX_TOOL" remove >/dev/null 2>&1 && ok "OIDC-App auf der Webseite entfernt (.well-known/matrix aus)"; fi
    rm -rf "$MX_WEB_ROOT"
    rm -rf "$MX_ADM_ROOT"; rm -f "$MX_ADM_ENV" "$MX_ADM_ENV".*.token "$MX_ADM_ENV".*.token.neu   # 🛠 GhostChat-Admin: Tor zu, Dateien + Zugänge der Zentrale weg (neu: ghostnode matrix admin an)
    if [ "$wipe" = 1 ]; then
        rm -rf "$MX_DATA" "$MX_COMPOSE_DIR"; rm -f "$MX_ENV" "$MX_DB_ENV"
        mv -f "$MX_CONF" "$MX_CONF.entfernt-$(date +%Y%m%d)"
        ok "GhostChat entfernt – Daten gelöscht. Letztes geprüftes Backup: ${MX_BACKUP_DATEI:-?}. Achtung: mit neuem Signaturschlüssel kennt kein anderer Server die alten Räume."
    else
        mv -f "$MX_CONF" "$MX_CONF.entfernt-$(date +%Y%m%d)"
        ok "GhostChat abgeschaltet. Erhalten: $MX_DATA (Datenbank, Signaturschlüssel, Medien), $MX_ENV (erneut einschalten: ghostnode matrix install)"
    fi
}
# ---- 🏠 Standard-Space (Besitzerin 2026-12-19): „ghostnode matrix standard [status|einrichten [--name=TEXT]|raum-dazu !RAUM|raum-weg !RAUM|aus]“
#   Ein Space (Standard-Name „GhostNode“), dem jedes Konto automatisch beitritt: Synapse „auto_join_rooms“ (nur neue Konten) + einmalig die Bestandskonten über die
#   Admin-Schnittstelle (gedrosselt, Fehler je Konto gezählt, Dienst-/Bot-/Brücken-Konten ausgelassen). Beitritt zum Space holt keine Räume – nur die Liste der Kind-Räume.
#   🔞: Name ohne 18+-Hinweis, Kind-Räume nur Konsolenräume (nie Ausschlussliste/Marker/Spaces darin), Space selbst nie in der Ausschlussliste.
#   Zustand: MX_STD_ID (Raum-ID) + MX_STD_AUTO (1 = auto_join an) in matrix.conf; „aus“ leert nur auto_join_rooms, der Space bleibt.
mx_std_id_ok() { [[ "${1:-}" =~ ^![A-Za-z0-9_-]{43}$ || "${1:-}" =~ ^![A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}$ ]]; }
mx_std_yaml() {   # Zeilen für homeserver.yaml (leer, solange nie eingerichtet); auto_join nie für einen Raum der Ausschlussliste
    [ -n "${MX_STD_ID:-}" ] || return 0
    if [ "${MX_STD_AUTO:-0}" = 1 ] && ! { [ -f "$MX_EXCLUDE" ] && grep -qF "\"$MX_STD_ID\"" "$MX_EXCLUDE"; }; then
        printf 'auto_join_rooms:\n  - "%s"\nautocreate_auto_join_rooms: false\n' "$MX_STD_ID"
    else printf 'auto_join_rooms: []\nautocreate_auto_join_rooms: false\n'; fi
}
mx_std_apply() {   # homeserver.yaml neu schreiben (mx_files: sonst fehlten die Anrufe/turn_uris); Synapse nur neu starten, wenn nötig
    mx_files
    [ "${MX_HS_CHANGED:-0}" = 1 ] || return 0
    mx_log mx_dc restart synapse || warn "Synapse-Neustart fehlgeschlagen – ghostnode matrix logs"
    ok "homeserver.yaml aktualisiert, Synapse neu gestartet (auto_join_rooms)"
}
mx_std_status_line() { echo "  Automatisch beitreten: $([ "${MX_STD_AUTO:-0}" = 1 ] && echo "an (neue Konten treten $MX_STD_ID bei)" || echo aus)"; }
mx_std_cmd() {   # ghostnode matrix standard [status|einrichten [--name=TEXT]|raum-dazu !RAUM|raum-weg !RAUM|aus]
    local usage="Aufruf: ghostnode matrix standard [status|einrichten [--name=TEXT]|raum-dazu '!RAUM-ID'|raum-weg '!RAUM-ID'|aus] – 🏠 Standard-Space, dem alle Konten automatisch beitreten"
    local sub=${ARGS[1]:-status} name=GhostNode out rc=0 id a
    case "$sub" in
        status|aus) [ "${#ARGS[@]}" -le 2 ] || die "$usage" ;;
        einrichten) [ "${#ARGS[@]}" -le 3 ] || die "$usage"
            for a in "${ARGS[@]:2}"; do case "$a" in --name=*) name=${a#--name=} ;; *) die "$usage" ;; esac; done ;;
        raum-dazu|raum-weg) [ "${#ARGS[@]}" -eq 3 ] || die "$usage" ;;
        *) die "$usage" ;;
    esac
    mx_installed || die "GhostChat ist nicht eingerichtet – zuerst: ghostnode matrix install"
    mx_load
    local bot=${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}
    case "$sub" in
        status)
            out=$(mx_tok_json | mx_py std status "$bot" "$MX_EXCLUDE" "$MX_STRIP" "$MX_STD_ID" 2>&1) || rc=$?
            printf '%s\n' "$out"; [ "$rc" = 0 ] || return "$rc"
            mx_std_status_line ;;
        einrichten)
            [ -f "$MX_HOME/panik-down" ] && die "Not-Aus ist an – der Standard-Space wird jetzt nicht angelegt."
            out=$(mx_tok_json | mx_py std einrichten "$bot" "$MX_EXCLUDE" "$MX_STRIP" "$MX_STD_ID" "$name" 2>&1) || rc=$?
            printf '%s\n' "$out" | grep -v '^GNSTD='
            [ "$rc" = 0 ] || return "$rc"
            id=$(printf '%s\n' "$out" | sed -n 's/^GNSTD=//p' | tail -n 1 | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["id"])' 2>/dev/null) || id=""
            mx_std_id_ok "$id" || die "Ungültige Raum-ID vom Standard-Space – nichts gespeichert."
            MX_STD_ID=$id; MX_STD_AUTO=1; mx_save
            mx_std_apply || true
            ok "Standard-Space $id – neue Konten treten automatisch bei (aus: ghostnode matrix standard aus)" ;;
        raum-dazu|raum-weg)
            [ "$sub" = raum-weg ] || ! [ -f "$MX_HOME/panik-down" ] || die "Not-Aus ist an."
            mx_tok_json | mx_py std "$sub" "$bot" "$MX_EXCLUDE" "$MX_STRIP" "$MX_STD_ID" "${ARGS[2]}" ;;
        aus)
            [ -n "$MX_STD_ID" ] || { echo "Standard-Space: nicht eingerichtet – nichts zu tun."; return 0; }
            MX_STD_AUTO=0; mx_save
            mx_std_apply || true
            ok "Automatischer Beitritt aus (auto_join_rooms leer). Der Space $MX_STD_ID und seine Mitglieder bleiben." ;;
    esac
}
mx_raum_cmd() {
    local usage="Aufruf: ghostnode matrix raum liste|neu NAME [--thema=TEXT] [--oeffentlich] [--einladen=@NAME:SERVER]|archiv '!RAUM-ID'"
    case "${ARGS[1]:-}" in
        liste) [ "${#ARGS[@]}" -eq 2 ] || die "$usage" ;;
        neu) [ "${#ARGS[@]}" -ge 3 ] || die "$usage" ;;
        archiv) [ "${#ARGS[@]}" -eq 3 ] || die "$usage" ;;
        *) die "$usage" ;;
    esac
    mx_installed || die "GhostChat ist nicht eingerichtet – zuerst: ghostnode matrix install"
    mx_load
    mx_tok_json | mx_py raum "${ARGS[1]}" "${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" "$MX_EXCLUDE" "$MX_STRIP" "$MX_DIR" "${ARGS[@]:2}"
}
# ---- 🤖 Bot-Räume („ghostnode bot raeume an|aus|status“): das Matrix-Konto von GhostBot bekommt im Synapse-Modul die Gruppe „bots“
#   (server/libexec/gn_raumrechte.py: nur Räume/Spaces per Einladung). Gespeichert in $MX_CONF: MX_BOTR (Konto mit Recht), MX_BOTR_ALT
#   (Konten, denen es genommen wurde – ihre Räume bleiben nutzbar und zu). Die Kennung kommt nur aus whoami mit dem Token des Bots.
mx_botr_pruefen() {   # → 0 + BOTR_ID; sonst BOTR_WHY und BOTR_STATE: „nein“ (eindeutig) oder „unklar“ (nicht prüfbar)
    local tok=${GN_BOT_MATRIX_TOKEN:-} hs=${GN_BOT_MATRIX_HS:-} atok out r n
    BOTR_ID=""; BOTR_WHY=""; BOTR_STATE=nein
    [ -n "$tok" ] && [ -n "$hs" ] || { BOTR_WHY="Beim Bot sind GhostChat-Server und Zugangs-Token nicht hinterlegt (ghostnode secrets: GN_BOT_MATRIX_HS, GN_BOT_MATRIX_TOKEN)."; return 1; }
    hs=$(printf '%s' "${hs%/}" | tr 'A-Z' 'a-z')
    [ "$hs" = "https://$MX_HOST" ] || { BOTR_WHY="Der Bot ist nicht mit dem eigenen GhostChat verbunden (GN_BOT_MATRIX_HS muss https://$MX_HOST sein)."; return 1; }
    [[ "$tok" =~ ^[A-Za-z0-9_.~+/=-]{10,512}$ ]] || { BOTR_WHY="Das Zugangs-Token des Bots hat ein ungültiges Format."; return 1; }
    atok=$(mx_env_get MX_ADMIN_TOKEN)
    [ -n "$atok" ] || { BOTR_STATE=unklar; BOTR_WHY="Der System-Zugang von GhostChat fehlt (ghostnode matrix install)."; return 1; }
    # beide Token nur über Umgebung → stdin, nie in argv/Protokoll
    out=$(MX_J_B=$(mx_base) MX_J_T=$atok MX_J_BT=$tok python3 -I -c 'import json,os; print(json.dumps({"base": os.environ["MX_J_B"], "token": os.environ["MX_J_T"], "bot": os.environ["MX_J_BT"]}))' | mx_py botkonto 2>/dev/null) || out=""
    r=$(printf '%s' "$out" | python3 -I -c 'import json,sys
d = json.load(sys.stdin)
if not d.get("ok"): print("-", d.get("why", ""))
else: print(d["user_id"], "admin" if d["admin"] else "ok" if d["aktiv"] else "inaktiv")' 2>/dev/null) || r=""
    case "$r" in
        '') BOTR_STATE=unklar; BOTR_WHY="GhostChat antwortet nicht auf die Kontoabfrage."; return 1 ;;
        '- token') BOTR_STATE=unklar; BOTR_WHY="GhostChat nimmt das Zugangs-Token des Bots nicht an (abgelaufen, gesperrt oder von einem anderen Server?)."; return 1 ;;
        '- konto') BOTR_WHY="Das Konto zum Token ist kein Konto dieses GhostChat-Servers."; return 1 ;;
        -*) BOTR_STATE=unklar; BOTR_WHY="Die Kontoabfrage von GhostChat ist fehlgeschlagen."; return 1 ;;
    esac
    BOTR_ID=${r%% *}; r=${r##* }
    [[ "$BOTR_ID" =~ ^@[a-z0-9._=/+-]{1,255}:[a-z0-9.-]{1,200}$ ]] && [ "${BOTR_ID#*:}" = "$MX_SERVER_NAME" ] || { BOTR_WHY="Das Konto zum Token ist kein Konto dieses GhostChat-Servers."; return 1; }
    [ "$BOTR_ID" != "@$MX_BOT:$MX_SERVER_NAME" ] && [ "$BOTR_ID" != "${MX_BOT_ID:-}" ] || { BOTR_WHY="Das Token gehört dem System-Konto – der Bot braucht ein eigenes Konto."; return 1; }
    if declare -F mxb_bot_id mxb_ns_re >/dev/null; then
        declare -F mxb_load_quiet >/dev/null && mxb_load_quiet
        for n in "${MXB_NAMES[@]}"; do
            [ "$BOTR_ID" != "$(mxb_bot_id "$n")" ] && [[ ! "$BOTR_ID" =~ $(mxb_ns_re "$n") ]] || { BOTR_WHY="Das Token gehört einem Brücken-Konto."; return 1; }
        done
    fi
    [ "$r" != admin ] || { BOTR_WHY="$BOTR_ID ist Server-Admin in GhostChat – bei Admins prüft Synapse das Anlegen nicht. Der Bot braucht ein normales Konto."; return 1; }
    [ "$r" = ok ] || { BOTR_WHY="$BOTR_ID ist deaktiviert."; return 1; }
    return 0
}
mx_botr_anwenden() {   # mx_botr_anwenden ALT_ID ALT_LISTE (unter $MX_LOCK; MX_BOTR/MX_BOTR_ALT sind schon neu) – Rücknahme, wenn Synapse nicht hochkommt
    local hs=$MX_DATA/synapse/homeserver.yaml mod=$MX_MOD_DIR/gn_raumrechte.py bak rc=0 entzug=0
    install -d -m 0700 "$MX_HOME"
    rm -rf "${MX_HOME:?}"/.raeume.??????   # Reste eines harten Abbruchs (Kopie von homeserver.yaml)
    [ -z "$1" ] || [ "$1" = "$MX_BOTR" ] || entzug=1   # Konto verliert das Recht: ein laufendes Synapse immer neu starten – auch wenn die Datei schon stimmt
    bak=$(mktemp -d "$MX_HOME/.raeume.XXXXXX") || return 1
    if [ -f "$hs" ]; then cp -p "$hs" "$bak/hs" || { rm -rf "${bak:?}"; return 1; }; fi
    if [ -f "$mod" ]; then cp -p "$mod" "$bak/mod" || { rm -rf "${bak:?}"; return 1; }; fi
    mx_files
    if [ -f "$MX_COMPOSE_DIR/docker-compose.yml" ]; then
        if { [ "${MX_HS_CHANGED:-0}" = 1 ] || [ "$entzug" = 1 ]; } && is_active "$MX_UNIT" || { [ "$entzug" = 1 ] && MX_WAIT=1 mx_healthy; }; then
            { mx_log mx_dc restart synapse && mx_healthy; } || rc=1
        fi
    fi
    if [ "$rc" = 0 ]; then mx_save; else
        warn "Synapse kommt mit der neuen Einstellung nicht hoch – wird zurückgenommen."
        [ ! -f "$bak/hs" ] || cp -p "$bak/hs" "$hs"
        [ ! -f "$bak/mod" ] || cp -p "$bak/mod" "$mod"
        MX_BOTR=$1; MX_BOTR_ALT=$2; mx_save
        { mx_log mx_dc restart synapse && mx_healthy; } || warn "Synapse antwortet auch mit dem alten Stand nicht – ghostnode matrix logs"
    fi
    rm -rf "${bak:?}"
    return "$rc"
}
mx_botr_setzen() {   # mx_botr_setzen NEUE_ID|"" – speichern + anwenden; 1 = zurückgenommen (dann gilt wieder der alte Stand)
    local alt_id=${MX_BOTR:-} alt_liste=${MX_BOTR_ALT:-} x neu=""
    for x in $alt_liste $alt_id; do [ "$x" = "$1" ] || neu+="$x "; done
    MX_BOTR=$1; MX_BOTR_ALT=$(mx_botr_ids "$neu")
    if ! mx_mit_sperre mx_botr_anwenden "$alt_id" "$alt_liste"; then MX_BOTR=$alt_id; MX_BOTR_ALT=$alt_liste; return 1; fi
}
mx_botr_hinweise() {
    [ "${MX_E2E:-privat}" != alle ] || warn "GhostChat verschlüsselt jeden neuen Raum (--verschluesselung=alle) – GhostBot kann solche Räume nicht bedienen und verlässt sie wieder."
    [ -z "${GN_BOT_MATRIX_ROOMS:-}" ] || warn "Beim Bot ist eine Raumliste gesetzt (MATRIX_ALLOWED_ROOMS) – damit legt er selbst keine Räume an."
}
mx_botr_pflege() {   # aus mx_install („ghostnode update“): Recht behalten, solange Konto und Token passen
    [ -n "${MX_BOTR:-}" ] || return 0
    local alt=$MX_BOTR
    if mx_botr_pruefen; then
        [ "$BOTR_ID" != "$alt" ] || { ok "🤖 Bot-Räume: $alt darf Räume und Spaces anlegen"; return 0; }
        BOTR_WHY="Das Token des Bots gehört jetzt zu $BOTR_ID statt $alt."
    elif [ "$BOTR_STATE" = unklar ]; then warn "🤖 Bot-Räume: Konto nicht prüfbar ($BOTR_WHY) – Recht von $alt bleibt. Aus: ghostnode bot raeume aus"; return 0
    fi
    warn "🤖 Bot-Räume: $BOTR_WHY Das Recht von $alt wird zurückgenommen (neu: ghostnode bot raeume an)."
    mx_botr_setzen "" || warn "🤖 Bot-Räume: nicht zurückgenommen – ghostnode bot raeume aus"
}
mx_botr_status() {
    step "GhostBot: Räume und Spaces in GhostChat"
    if ! mx_installed; then ok "GhostChat ist nicht eingerichtet – der Bot legt dort keine Räume an."; return 0; fi
    mx_load
    local hs=$MX_DATA/synapse/homeserver.yaml
    if [ -z "$MX_BOTR" ]; then
        ok "Aus: GhostBot darf keine Räume oder Spaces anlegen. Einschalten: ghostnode bot raeume an"
    else
        ok "An: $MX_BOTR darf private Räume und Spaces anlegen und dorthin einladen."
        echo "  Nur per Einladung; kein Alias, kein Raumverzeichnis, keine Widgets, keine Gäste, kein öffentlicher Verlauf. Zurück: ghostnode bot raeume aus"
        grep -qF "bots: [\"$MX_BOTR\"]" "$hs" 2>/dev/null || warn "Noch nicht in homeserver.yaml übernommen – erneut: ghostnode bot raeume an"
        if ! mx_botr_pruefen; then warn "Konto-Prüfung: $BOTR_WHY"
        elif [ "$BOTR_ID" != "$MX_BOTR" ]; then warn "Das Token des Bots gehört jetzt zu $BOTR_ID – erneut: ghostnode bot raeume an"; fi
        mx_botr_hinweise
    fi
    [ -z "$MX_BOTR_ALT" ] || echo "  Früher berechtigt (deren Räume bleiben, nutzbar und geschlossen): $MX_BOTR_ALT"
    is_active "$MX_UNIT" || warn "GhostChat läuft gerade nicht."
    return 0
}
cmd_bot_raeume() {   # ghostnode bot raeume an|aus|status
    local use="Aufruf: ghostnode bot raeume an|aus|status"
    local a
    for a in "${ARGS[@]:2}"; do case "$a" in --yes|-y) ;; *) die "$use"; return 1 ;; esac; done
    case "${ARGS[1]:-status}" in
        status) mx_botr_status ;;
        an|ein)
            mx_installed || { die "GhostChat ist nicht eingerichtet (ghostnode matrix install). Nichts geändert."; return 1; }
            mx_load
            { is_active "$MX_UNIT" && MX_WAIT=3 mx_healthy; } || { die "GhostChat läuft nicht (ghostnode matrix status). Nichts geändert."; return 1; }
            [ "$RUN_MODE" = egg ] || [ -f "$CONF_DIR/bot.env" ] || { die "Der Bot ist noch nicht eingerichtet (ghostnode bot). Nichts geändert."; return 1; }
            mx_botr_pruefen || { die "$BOTR_WHY Nichts geändert."; return 1; }
            mx_botr_setzen "$BOTR_ID" || { die "Nicht eingeschaltet – der alte Stand gilt wieder (ghostnode matrix logs)."; return 1; }
            ok "$BOTR_ID darf jetzt private Räume und Spaces anlegen und dorthin einladen (nur per Einladung)."
            mx_botr_hinweise ;;
        aus)
            mx_installed || { die "GhostChat ist nicht eingerichtet. Nichts geändert."; return 1; }
            mx_load
            local alt=$MX_BOTR
            [ -n "$alt" ] || { ok "Ist schon aus: GhostBot darf keine Räume anlegen."; return 0; }
            mx_botr_setzen "" || { die "Nicht ausgeschaltet – Synapse kam nicht hoch, $alt darf weiterhin Räume anlegen (ghostnode matrix logs)."; return 1; }
            ok "$alt darf keine Räume mehr anlegen und dorthin nicht mehr einladen. Vorhandene Räume bleiben." ;;
        *) die "$use"; return 1 ;;
    esac
}
cmd_matrix() {
    local sub=${ARGS[0]:-status}
    case "$sub" in
        status) mx_status ;;
        install) mx_install neu ;;
        update) mx_installed || die "Nicht eingerichtet – zuerst: ghostnode matrix install"; mx_install update ;;
        remove|entfernen) mx_remove ;;
        backup|sichern) mx_backup_now ;;
        wache) mx_wache "${ARGS[1]:-}" ;;
        sync|abgleich) mx_sync "${ARGS[1]:-}" ;;
        raum) mx_raum_cmd ;;
        aufbewahrung|retention) mx_ret_cmd ;;   # 🧹 Löschfristen (IPs, Medien, Nachrichten)
        standard) mx_std_cmd ;;   # 🏠 Standard-Space, dem alle Konten automatisch beitreten
        strip|18) mx_strip_cmd ;;   # 🔞 GhostStrip Chat (eigene Sperre, nie die globale)
        anrufe|anruf|calls) mx_calls_cmd ;;   # 📞 Anrufe 1:1 über den eigenen TURN-Server
        erweiterungen|erweiterung|integrationen|integration) mx_integ_cmd ;;   # 🧩 Integrations-Manager: GhostExtensions (Standard) | Scalar (extern) | aus
        bruecke|bruecken|brücke|brücken|bridge) declare -F mxb_cmd >/dev/null || die "Modul 72-matrixbruecke.sh fehlt (ghostnode update)."; mxb_cmd ;;   # 🔗 Discord/Telegram (Block „gn-matrixbruecke“)
        ank|ankuendigung|ankuendigungen|ankündigung|ankündigungen) declare -F mxank_cmd >/dev/null || die "Modul 72-matrixank.sh fehlt (ghostnode update)."; mxank_cmd ;;   # 📣 Block „gn-matrixank“
        admin) mx_adm_cmd ;;   # 🛠 GhostChat-Admin (Synapse Admin, Standard aus)
        regeln) declare -F rz_cmd >/dev/null || die "Modul gn-regeln fehlt (server/module/73-regeln.sh)."; rz_cmd matrix "${ARGS[1]:-}" ;;   # 📜 Regel-Raum (sfw) bzw. 🔞-Räume (18) – Block „gn-regeln“
        logs|log) mx_installed || die "Nicht eingerichtet."; mx_load
            mx_dc logs --no-color --tail 60 synapse 2>&1 | cut -c1-240 | LC_ALL=C sed -E 's/[\x00-\x08\x0b-\x1f\x7f]//g; s/(access_token|password|secret|token)([=:"]+ *)[^ ,;&"]{6,}/\1\2•••/Ig' || true ;;
        *) die "Aufruf: ghostnode matrix [status|install|update [--domain=matrix.D] [--web=chat.D] [--foederation=an|aus] [--erlaubt=a.org,b.org] [--upload-mb=50] [--verschluesselung=alle|privat] [--verzeichnis=alle|admins|aus]|sync|raum liste|neu NAME [--thema=TEXT] [--oeffentlich]|archiv !RAUM-ID|standard [status|einrichten|raum-dazu !RAUM|raum-weg !RAUM|aus]|aufbewahrung [status|ips|fremdmedien|medien|nachrichten TAGE|aus]|strip [status|sync|einrichten|raum NAME]|anrufe [status|an|aus]|admin [status|an|aus]|bruecke [status|discord|telegram an|aus|zugang|verbinden !RAUM ID|trennen !RAUM]|erweiterungen ghostextensions|scalar|aus|status [--ja]|regeln sfw|18|backup|remove [--daten-loeschen]|logs]" ;;
    esac
}
# <<< gn-matrix
