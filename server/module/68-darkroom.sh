# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-darkroom: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-darkroom (🔞 GhostNode Darkroom: zweite Pixelfed-Instanz auf darkroom.<domain>, nur 18+ – Tests: tools/tests/darkroom_root_test.sh)
# Eigene Umsetzung. Gleicher fester Pixelfed-Stand und dieselben Funktionen wie Block „gn-pixelfed“ (66-pixelfed.sh) – jeder Aufruf läuft in
# einer Subshell mit den Werten dieser zweiten Instanz (dr_ctx): Benutzer „darkroom“, Code /var/www/darkroom, Datenbank „darkroom“, eigener
# FPM-Pool [darkroom], eigener Valkey, Dienste ghostnode-darkroom-*, Backup-Hook backup.d/darkroom.sh. pixel.<domain> bleibt unverändert.
# Unterschiede zur jugendfreien Instanz (alle fail closed):
#   Tor         nginx auth_request auf Server-Ebene: JEDE Anfrage (Seiten, API, OAuth, storage/-Medien, Profilbilder, RSS, .well-known,
#               ActivityPub) geht erst an tools/darkroom-tor.php im PHP-Pool der Webseite (inc/modules/darkroom.php). Ohne gültige Tor-Sitzung →
#               302 zur Webseite (darkroom-gate.php: angemeldet + Verified 18+ + Zwei-Faktor + kein Not-Aus …, bei Sperre „hart“ zusätzlich
#               Recht darkroom.access) → Einmal-Ticket →
#               eigenes Cookie auf darkroom.<domain>. Ausnahmen vom Tor gibt es nur für die Tor-Pfade selbst (/_gn_tor/…, @gn_tor_…).
#               Schlüssel: $DR_TOR_ENV (0640 root:<Web-Benutzer>, nie in Git/DB/Protokoll/argv); Tor schützt auch ein unverändertes Pixelfed.
#   Föderation  immer aus (ACTIVITY_PUB, AP_*, NODEINFO, WEBFINGER, ATOM_FEEDS = false; --foederation wird abgelehnt), keine IFTAS-Liste nötig
#   Sperre      --sperre=hart|weich (Besitzerin 2026-12-13; Standard hart): gespeichert als Webseiten-Einstellung „darkroom_sperre“ (die Webseite
#               entscheidet am Tor; die Besitzerin kann sie auch in der Zentrale umschalten). hart = zusätzlich Recht darkroom.access, weich = ohne –
#               Verified 18+, Zwei-Faktor, Bann/Not-Aus/Wartung gelten IMMER. Lesen/setzen: tools/darkroom-oidc.php sperre [--modus=…]
#   Öffentlich  nichts: keine öffentlichen Zeitleisten/Hashtags/Entdecken/Einbettungen, X-Robots-Tag noindex überall. Eigene Registrierung
#               Standard aus; „--registrierung=pruefung“ Antrag + Prüfung durch die Moderation; „offen“ (jede Person, die durchs Tor kommt, legt
#               ein Konto an) wirkt NUR bei Sperre weich – bei hart wirkt „offen“ als „pruefung“ (Wunsch bleibt gespeichert, Hinweis). Alles nur
#               hinter dem Tor; Bann/18+-Entzug auf der Webseite sperrt den Zugang über das Tor (und per Abgleich das Konto)
#   Mail        nur bei eigener Registrierung (Bestätigungsmails über Mailcow/Postfach, Absender „GhostNode“, Inhalt = Vorlagen von Pixelfed ohne
#               18+-Details); sonst nie (MAIL_MAILER=log)
#   Not-Aus     Tor sperrt bei jeder Anfrage sofort; die Wache (1 min) setzt zusätzlich Wartung + nginx 503 + Pool aus (wie Pixelfed)
#   Abgleich    alle 10 min: ohne Verified 18+, gesperrt, gebannt, abgelaufen → Konto in Pixelfed sofort gesperrt; ohne Recht (Grenze je Lauf)
#   Backup      nur verschlüsselt: der Hook sichert nur, wenn die age-Empfänger vertrauenswürdig sind (sonst Fehler, nichts im Klartext);
#               „ghostnode darkroom backup“ speichert nie unverschlüsselt.
#   Texte       Regeln: Platzhalter + feste Schutzsätze (Text der Besitzerin optional in $DR_RULES_FILE, JSON-Liste; Regel 2026-12-05)
DR_DIR=${DR_DIR:-/var/www/darkroom}
DR_USER=${DR_USER:-darkroom}
DR_HOMEDIR=${DR_HOMEDIR:-/var/lib/ghostnode-darkroom}
DR_PXF_CONF=${DR_PXF_CONF:-$CONF_DIR/darkroom.conf}
DR_ENV=${DR_ENV:-$CONF_DIR/darkroom.env}                 # 0640 root: Datenbank-Passwort, OIDC-Zugang (wie pixelfed.env)
DR_TOR_ENV=${DR_TOR_ENV:-$CONF_DIR/darkroom-tor.env}     # 0640 root:<Web-Benutzer>: DR_HOST, DR_SITE, DR_KEY (Tor-Schlüssel) – liest nur die Webseite
DR_ADMIN_FILE=${DR_ADMIN_FILE:-$CONF_DIR/darkroom-admin.txt}
DR_RULES_FILE=${DR_RULES_FILE:-$CONF_DIR/darkroom-regeln.json}
DR_STATE=${DR_STATE:-/var/lib/ghostnode/darkroom.json}
DR_LOG=${DR_LOG:-/var/log/ghostnode-darkroom.log}
DR_CRON=${DR_CRON:-/etc/cron.d/ghostnode-darkroom}
DR_KV_RUN=${DR_KV_RUN:-/run/ghostnode-darkroom-kv}
DR_LOCK=${DR_LOCK:-/run/ghostnode-darkroom.lock}
DR_CSS_FILE=${DR_CSS_FILE:-$CONF_DIR/darkroom-custom.css}   # eigene CSS (≤ 5000 Bytes, root), siehe „ghostnode darkroom css“
DR_WEB_SOCK=${DR_WEB_SOCK:-/run/php/ghostnode.sock}     # PHP-Pool der Webseite (gn-web) – dort läuft das Tor
# feste Schutzsätze (immer angehängt, nie überschreibbar); alle anderen Regeln schreibt die Besitzerin (Platzhalter, bis sie da sind)
DR_RULES_FIXED='["Nur volljährige Personen – niemals Minderjährige, auch nicht gezeichnet, angedeutet oder als „älter“ ausgegeben.","Nur mit dem Einverständnis aller gezeigten Personen."]'
DR_RULES_PLACEHOLDER='["[Platzhalter darkroom.regeln – Text der Besitzerin folgt]"]'
DR_RULE_REG='Eigene Registrierung nur mit Antrag: die Registrierung wird von der Moderation geprüft.'
DR_RULE_REG_OFFEN='Eigene Registrierung offen: wer durch das Tor kommt (Verified 18+ über das GhostNode-Konto), kann ein eigenes Konto anlegen.'

dr_installed() { [ -f "$DR_PXF_CONF" ]; }

# ---- Werte der zweiten Instanz (nur in einer Subshell aufrufen: dr_run)
dr_ctx() {
    # shellcheck disable=SC2034   # gelesen von den pxf_*-Funktionen (Block gn-pixelfed)
    {
        PXF_ID=darkroom; PXF_CMD=darkroom; PXF_TOOL=tools/darkroom-oidc.php; PXF_PERM=darkroom.access; PXF_BK_VAR=DR_BACKUP_FEHLER
        PXF_LABEL=Darkroom; PXF_TITLE="🔞 Darkroom"; PXF_PREFIX=darkroom
        PXF_DIR=$DR_DIR; PXF_USER=$DR_USER; PXF_HOME=$DR_HOMEDIR; PXF_CONF=$DR_PXF_CONF; PXF_ENV=$DR_ENV; PXF_ADMIN_FILE=$DR_ADMIN_FILE
        PXF_CSS_FILE=$DR_CSS_FILE; PXF_STATE=$DR_STATE; PXF_LOG=$DR_LOG; PXF_CRON=$DR_CRON; PXF_KV_RUN=$DR_KV_RUN; PXF_LOCK=$DR_LOCK
        PXF_SOCK=/run/php/darkroom.sock; PXF_SITE=ghostnode-darkroom.conf; PXF_DB_NAME=darkroom; PXF_DB_USER=darkroom
        PXF_NUR_VERSCHLUESSELT=1; PXF_FED=0; PXF_REG_OFFEN_OK=1; PXF_MAIL_NUR_REG=1   # „offen“ nur bei Sperre weich (pxf_reg unten)
        unset PXF_HOST PXF_INSTALLED PXF_PHPV PXF_KV_BIN PXF_KV_PKG PXF_KV_PKG_OURS PXF_UPLOAD_BILD_MB PXF_UPLOAD_VIDEO_MB PXF_SSO PXF_READY PXF_NOTAUS PXF_ARG_FED PXF_REG PXF_ARG_REG DR_SPERRE PXF_BIO_LEN PXF_NAME_LEN PXF_CAPTION_LEN PXF_ALBUM_LEN PXF_IMPORT PXF_ARG_BILD PXF_ARG_VIDEO
    }
    # jugendfreie Bausteine durch die der 18+-Instanz ersetzen (Originale bleiben als dr__… erreichbar)
    eval "dr__pxf_dotenv_plain() $(declare -f pxf_dotenv_plain | tail -n +2)"
    eval "dr__pxf_backup_hook_text() $(declare -f pxf_backup_hook_text | tail -n +2)"
    eval "dr__pxf_preflight() $(declare -f pxf_preflight | tail -n +2)"
    eval "dr__pxf_check() $(declare -f pxf_check | tail -n +2)"
    eval "dr__pxf_load() $(declare -f pxf_load | tail -n +2)"
    eval "dr__pxf_reg() $(declare -f pxf_reg | tail -n +2)"
    eval "dr__pxf_reg_arg() $(declare -f pxf_reg_arg | tail -n +2)"
    eval "dr__pxf_wache() $(declare -f pxf_wache | tail -n +2)"
    pxf_load() { dr__pxf_load; PXF_FED=0; dr_sperre_laden; return 0; }   # Föderation nie an – egal, was in der Datei steht
    pxf_reg() { local r; r=$(dr__pxf_reg); [ "$r" = offen ] && [ "${DR_SPERRE:-hart}" != weich ] && r=pruefung; echo "$r"; }   # „offen“ nur bei Sperre weich
    pxf_reg_arg() { dr__pxf_reg_arg; dr_sperre_laden; dr_reg_hinweis; }
    pxf_wache() { dr__pxf_wache "$@"; dr_reg_wache; }
    pxf_dotenv_plain() { dr_dotenv_plain; }
    pxf_nginx_text() { dr_nginx_text "$@"; }
    pxf_backup_hook_text() { dr_backup_hook_text; }
    pxf_settings() { dr_settings; }
    pxf_iftas() { return 0; }
    pxf_preflight() { dr__pxf_preflight; dr_preflight; dr_sperre_schreiben; dr_tor_env; }
    pxf_check() { dr__pxf_check; dr_tor_check; }
}
dr_run() { ( dr_ctx; "$@" ); }

# ---- Sperre hart|weich (Webseiten-Einstellung „darkroom_sperre“ – die Webseite entscheidet am Tor; hier nur lesen/setzen + Registrierung)
dr_sperre_lesen() {   # → hart | weich (Webseite fragen; nicht lesbar/unbekannt → hart, fail closed)
    local out
    want web && [ -f "$WEB_DIR/$PXF_TOOL" ] || { echo hart; return 0; }
    out=$(pxf_web timeout 20 php "$WEB_DIR/$PXF_TOOL" sperre 2>/dev/null) || out=""
    case "$out" in *'"sperre":"weich"'*) echo weich ;; *) echo hart ;; esac
}
dr_sperre_laden() {   # DR_SPERRE für diesen Lauf: Angabe --sperre=, sonst von der Webseite – nur gefragt, wenn es zählt (Registrierung „offen“)
    if [ -n "${DR_ARG_SPERRE:-}" ]; then DR_SPERRE=$DR_ARG_SPERRE
    elif [ -z "${DR_SPERRE:-}" ] && [ "${PXF_REG:-aus}" = offen ]; then DR_SPERRE=$(dr_sperre_lesen); fi
    return 0
}
dr_reg_hinweis() {   # gespeichert „offen“, Sperre hart → wirkt als „pruefung“ (Hinweis; der Wunsch bleibt gespeichert)
    [ "${PXF_REG:-aus}" = offen ] && [ "${DR_SPERRE:-hart}" != weich ] \
        && warn "Darkroom: Registrierung „offen“ gibt es nur bei --sperre=weich – bei Sperre hart wirkt sie als „pruefung“ (Antrag, die Moderation prüft)."
    return 0
}
dr_sperre_schreiben() {   # --sperre= auf der Webseite speichern (vor allem anderen; Webseite ist laut dr_preflight da) – sonst Abbruch
    [ -n "${DR_ARG_SPERRE:-}" ] || return 0
    local out
    out=$(pxf_web timeout 60 php "$WEB_DIR/$PXF_TOOL" sperre "--modus=$DR_ARG_SPERRE" 2>>"$PXF_LOG") || out=""
    case "$out" in *"\"sperre\":\"$DR_ARG_SPERRE\""*) ;; *) die "Darkroom: Sperre „$DR_ARG_SPERRE“ ließ sich auf der Webseite nicht speichern – nichts eingerichtet (Protokoll: $PXF_LOG)." ;; esac
    ok "Darkroom-Sperre: $DR_ARG_SPERRE ($([ "$DR_ARG_SPERRE" = weich ] && echo 'ohne Recht darkroom.access – Verified 18+ + Zwei-Faktor bleiben Pflicht' || echo 'nur mit Recht darkroom.access + Verified 18+'))"
}
dr_reg_wache() {   # jede Minute (nach der Not-Aus-Wache): gespeichert „offen“ → Registrierung folgt der Sperre (Umschalten in der Zentrale)
    [ "${PXF_REG:-aus}" = offen ] || return 0
    pxf_installed && [ -f "$PXF_DIR/artisan" ] && [ "${PXF_READY:-0}" = 1 ] || return 0
    pxf_held && return 0
    local r; r=$(pxf_reg)
    [ "$(cat "$PXF_HOME/reg-wirksam" 2>/dev/null)" = "$r" ] && return 0
    PXF_LOCK_WAIT=${PXF_WACHE_WAIT:-50} pxf_mit_sperre dr_settings || return 0   # gescheitert: nächster Lauf in 1 min
    ok "Darkroom: Registrierung jetzt $(pxf_reg_text) (Sperre ${DR_SPERRE:-hart})"
}
dr_sperre_cmd() {   # ghostnode darkroom sperre [hart|weich] – lesen oder setzen (setzen wirkt am Tor bei der nächsten Prüfung)
    dr_installed || die "Darkroom ist hier nicht eingerichtet."
    pxf_load
    want web && [ -f "$WEB_DIR/$PXF_TOOL" ] || die "Die Sperre steht auf der Webseite – Webseite fehlt oder ist zu alt (zuerst: ghostnode update)."
    case "${1:-}" in
        "") ;;
        hart|weich) DR_ARG_SPERRE=$1; dr_sperre_schreiben; DR_SPERRE=$1; dr_reg_hinweis; dr_reg_wache ;;
        *) die "Aufruf: ghostnode darkroom sperre [hart|weich]" ;;
    esac
    DR_SPERRE=$(dr_sperre_lesen)
    echo "  Sperre:      $DR_SPERRE – $([ "$DR_SPERRE" = weich ] && echo 'ohne Recht darkroom.access' || echo 'nur mit Recht darkroom.access') · immer: Verified 18+, Zwei-Faktor, kein Bann/Not-Aus/Wartung"
    echo "  Registrierung: $(pxf_reg_text)$([ "${PXF_REG:-aus}" != "$(pxf_reg)" ] && echo " (gespeichert: ${PXF_REG:-aus})")"
}

# ---- Voraussetzungen: Tor nur mit der Webseite auf diesem Server (eigener PHP-Pool) und nginx mit auth_request
dr_preflight() {
    want web || die "Darkroom braucht die Webseite auf diesem Server (das Tor läuft in ihrem PHP-Pool) – nichts eingerichtet."
    local f; for f in darkroom-gate.php tools/darkroom-tor.php "$PXF_TOOL" inc/modules/darkroom.php; do
        [ -f "$WEB_DIR/$f" ] || die "Webseite zu alt für den Darkroom ($f fehlt) – zuerst: ghostnode update"
    done
    [ -e "$DR_WEB_SOCK" ] || die "PHP-Pool der Webseite ($DR_WEB_SOCK) fehlt – zuerst: ghostnode update"
    nginx -V 2>&1 | grep -q -- '--with-http_auth_request_module' || die "nginx ohne auth_request-Modul – ohne Tor wird der Darkroom nicht eingerichtet."
    [ "$PXF_HOST" != "pixel.${DOMAIN:-}" ] || die "darkroom.<domain> muss eine eigene Adresse sein (nicht die von Pixelfed)."
    if [ -f "${PXF_CONF_PIXEL:-$CONF_DIR/pixelfed.conf}" ] && grep -qx "PXF_HOST='$PXF_HOST'" "${PXF_CONF_PIXEL:-$CONF_DIR/pixelfed.conf}"; then die "$PXF_HOST gehört schon der jugendfreien Pixelfed-Instanz."; fi
    return 0
}

# ---- Tor-Schlüssel + Adressen für die Webseite (0640 root:<Web-Benutzer>); Schlüssel bleibt, solange er gültig ist
dr_tor_env() {
    # shellcheck disable=SC2034   # über save_kv geschrieben
    local DR_HOST=$PXF_HOST DR_SITE="https://${DOMAIN:?}" DR_KEY
    DR_KEY=$(sed -n "s/^DR_KEY='\\([A-Za-z0-9]*\\)'\$/\\1/p" "$DR_TOR_ENV" 2>/dev/null | tail -n 1) || DR_KEY=""
    [[ "$DR_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] || DR_KEY=$(rand 64)
    [[ "$DR_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] || die "Tor-Schlüssel ließ sich nicht erzeugen."
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$DR_TOR_ENV.neu" DR_HOST DR_SITE DR_KEY ) || die "Tor-Einstellung nicht geschrieben."
    chown root:"${APP_USER:-root}" "$DR_TOR_ENV.neu" 2>/dev/null || true; chmod 640 "$DR_TOR_ENV.neu"; mv -f "$DR_TOR_ENV.neu" "$DR_TOR_ENV"
    ok "Darkroom-Tor: Schlüssel in $DR_TOR_ENV (0640, nur root + Webseite)"
}

# ---- .env der 18+-Instanz: Grundlage wie Pixelfed, dann feste 18+-Werte (überschreiben, fehlende anhängen). OPEN_REGISTRATION immer false:
# „offen“ schaltet NUR dr_settings über ConfigCacheService (Pixelfed v0.15.2: config_cache() liest bei ENABLE_CONFIG_CACHE=true zuerst die
# Tabelle config_cache, die .env ist nur der Rückfall) – so bleibt nach weich → hart (Wache stellt nur ConfigCache um) nie ein „offen“ in der .env. Mail-Versand nur bei der geprüften
# Registrierung (pxf_mail_mode: PXF_MAIL_NUR_REG=1) – sonst MAIL_MAILER=log, Server-Angaben entfernt, Zugang „null“ (nichts bleibt stehen)
dr_dotenv_over() {
    local mail=0; pxf_mail_mode >/dev/null && mail=1
    printf '%s\n' 'APP_NAME="GhostNode Darkroom"' \
        'INSTANCE_DESCRIPTION="GhostNode Darkroom – nur mit Verified 18+ über das GhostNode-Konto, nichts davon ist öffentlich."' \
        ACTIVITY_PUB=false AP_REMOTE_FOLLOW=false AP_INBOX=false AP_OUTBOX=false AP_SHAREDINBOX=false NODEINFO=false WEBFINGER=false ATOM_FEEDS=false \
        OPEN_REGISTRATION=false PF_ALLOW_APP_REGISTRATION=false PF_LOGIN_WITH_MASTODON_ENABLED=false "INSTANCE_CUR_REG=$([ "$(pxf_reg)" = pruefung ] && echo true || echo false)" PF_ADMIN_INVITES_ENABLED=false \
        INSTANCE_DISCOVER_PUBLIC=false INSTANCE_PUBLIC_LOCAL_TIMELINE=false INSTANCE_PUBLIC_HASHTAGS=false INSTANCE_POST_EMBEDS=false INSTANCE_PROFILE_EMBEDS=false \
        INSTANCE_LANDING_SHOW_DIRECTORY=false INSTANCE_LANDING_SHOW_EXPLORE=false PF_HIDE_NSFW_ON_PUBLIC_FEEDS=false STORIES_ENABLED=false INSTANCE_CONTACT_FORM=false \
        INSTANCE_CUR_REG_NOTIFY_ADMIN_ON_VERIFY=false INSTANCE_CUR_REG_NOTIFY_ADMIN_ON_USER_RESPONSE=false
    if [ "$mail" = 1 ]; then printf '%s\n' 'MAIL_FROM_NAME="GhostNode"'   # neutraler Absender-Name (Adresse: no-reply@/noreply@ aus pxf_mail_lines)
    else printf '%s\n' 'MAIL_FROM_NAME="GhostNode Darkroom"' "MAIL_FROM_ADDRESS=darkroom@${DOMAIN:-$PXF_HOST}" MAIL_MAILER=log MAIL_DRIVER=log MAIL_USERNAME=null MAIL_PASSWORD=null; fi
    [ "${PXF_SSO:-0}" = 1 ] && printf '%s\n' "PF_OIDC_LOGOUT_URL=https://$PXF_HOST/_gn_tor/abmelden"
    return 0
}
dr_dotenv_plain() {
    # shellcheck disable=SC2034   # gelesen von dr__pxf_dotenv_plain (Föderation in der Grundlage aus)
    local PXF_FED=0 dropm="MAIL_HOST MAIL_PORT MAIL_ENCRYPTION MAIL_SCHEME MAIL_AUTO_TLS"
    pxf_mail_mode >/dev/null && dropm=""
    dr__pxf_dotenv_plain | GN_OVER="$(dr_dotenv_over)" GN_DROP="$dropm" awk '
        BEGIN { n = split(ENVIRON["GN_OVER"], w, "\n"); for (i = 1; i <= n; i++) { if (w[i] == "") continue; p = index(w[i], "="); k = substr(w[i], 1, p - 1); v[k] = w[i]; ord[++m] = k }
                split(ENVIRON["GN_DROP"], d, " "); for (i in d) drop[d[i]] = 1 }
        { p = index($0, "="); k = p > 1 ? substr($0, 1, p - 1) : ""; if (k in drop) next; if (k in v) { if (!(k in done)) { print v[k]; done[k] = 1 } next } print }
        END { for (i = 1; i <= m; i++) if (!(ord[i] in done)) print v[ord[i]] }'
}

# ---- Regeln + Beschreibung (Admin-Oberfläche von Pixelfed überschreibt die .env – darum bei jedem Lauf gesetzt); Föderation aus
dr_rules_json() {   # Regeln der Besitzerin (JSON-Liste, root-eigen, geprüft) oder Platzhalter – feste Schutzsätze immer dahinter
    python3 -I -c 'import json,re,sys
own = None
try:
    if sys.argv[1]:
        d = json.load(open(sys.argv[1], encoding="utf-8"))
        if isinstance(d, list) and 1 <= len(d) <= 20 and all(isinstance(x, str) and 1 <= len(x.strip()) <= 300 and not re.search(r"[\x00-\x1f\x7f]", x) for x in d):
            own = [x.strip() for x in d]
except Exception:
    own = None
print(json.dumps((own or json.loads(sys.argv[2])) + json.loads(sys.argv[3]), ensure_ascii=False))' \
        "$( [ -f "$DR_RULES_FILE" ] && conf_source_ok "$DR_RULES_FILE" 2>/dev/null && echo "$DR_RULES_FILE")" "$DR_RULES_PLACEHOLDER" "$DR_RULES_FIXED"
}
dr_settings() {
    local rules; rules=$(dr_rules_json) || rules=""
    [ -n "$rules" ] || { warn "Darkroom: Regeln nicht erzeugt – nichts gesetzt."; return 1; }
    case "$(pxf_reg)" in   # Hinweis zur eigenen Registrierung vor den Regeln
        pruefung) rules=$(python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); print(json.dumps([sys.argv[2]] + l, ensure_ascii=False))' "$rules" "$DR_RULE_REG") ;;
        offen) rules=$(python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); print(json.dumps([sys.argv[2]] + l, ensure_ascii=False))' "$rules" "$DR_RULE_REG_OFFEN") ;;
    esac
    pxf_php_boot '$s = App\Services\ConfigCacheService::class;
        $s::put("pixelfed.open_registration", getenv("GN_REG") === "offen"); $s::put("instance.curated_registration.enabled", getenv("GN_REG") === "pruefung");
        $s::put("pixelfed.enforce_email_verification", true);
        $s::put("app.rules", getenv("GN_RULES")); $c = (string)$s::get("app.short_description"); if (trim($c) === "" || in_array(trim($c), explode("\n", getenv("GN_DESC_OLD")), true)) $s::put("app.short_description", getenv("GN_DESC"));   // Texte der Besitzerin (Admin-Oberfläche) bleiben
        $s::put("pixelfed.media_types", getenv("GN_TYPES")); $s::put("pixelfed.max_photo_size", (int)getenv("GN_MAX"));
        foreach (["max_album_length" => "GN_ALBUM", "max_bio_length" => "GN_BIO", "max_name_length" => "GN_NAME", "max_caption_length" => "GN_CAPTION"] as $k => $e) $s::put("pixelfed." . $k, (int)getenv($e));   // 🧩 Grenzen (einstellen)
        $s::put("pixelfed.import.instagram.enabled", getenv("GN_IMPORT") === "1");
        $s::put("federation.activitypub.enabled", false); echo "GNSET=ok";' \
        GN_ALBUM="${PXF_ALBUM_LEN:-10}" GN_BIO="${PXF_BIO_LEN:-125}" GN_NAME="${PXF_NAME_LEN:-30}" GN_CAPTION="${PXF_CAPTION_LEN:-500}" GN_IMPORT="${PXF_IMPORT:-0}" \
        GN_REG="$(pxf_reg)" GN_RULES="$rules" GN_DESC="GhostNode Darkroom – nur mit Verified 18+." GN_DESC_OLD="$(printf "%s\n" "GhostNode Darkroom – nur mit Verified 18+." "GhostNode Darkroom – nur mit Verified 18+ über das GhostNode-Konto, nichts davon ist öffentlich." "Pixelfed - Photo sharing for everyone")" GN_TYPES="$(pxf_media_types)" GN_MAX=$(( $(pxf_upload_mb) * 1024 )) \
        2>>"$PXF_LOG" > "$PXF_HOME/.set.out" || true
    grep -q '^GNSET=ok' "$PXF_HOME/.set.out" 2>/dev/null || { rm -f "$PXF_HOME/.set.out"; warn "Darkroom: Regeln/Registrierung nicht gesetzt (Protokoll: $PXF_LOG)."; return 1; }
    rm -f "$PXF_HOME/.set.out"
    pxf_reg > "$PXF_HOME/reg-wirksam" 2>/dev/null || true   # Stand für dr_reg_wache
    ok "Darkroom: Regeln (mit festen Schutzsätzen), Registrierung $(pxf_reg_text), Föderation aus, Upload bis $(pxf_upload_mb) MB"
}

# ---- nginx: Tor vor allem (auth_request auf Server-Ebene); Ausnahmen nur die Tor-Pfade selbst
dr_nginx_tor() {   # dr_nginx_tor AKTION [intern] – FastCGI an tools/darkroom-tor.php im Pool der Webseite
    echo "        auth_request off;"
    echo "        fastcgi_pass unix:$DR_WEB_SOCK;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME $WEB_DIR/tools/darkroom-tor.php;"
    echo "        fastcgi_param SCRIPT_NAME /_gn_tor;"
    echo "        fastcgi_param GN_DARKROOM_TOR $1;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    if [ "${2:-}" = ohne-body ]; then echo "        fastcgi_pass_request_body off;"; echo "        fastcgi_param CONTENT_LENGTH \"\";"; echo "        fastcgi_param CONTENT_TYPE \"\";"; fi
}
dr_nginx_text() {   # dr_nginx_text MIT_TLS(0|1)
    local tls=${1:-0} cert=$PXF_LE_LIVE/$PXF_HOST v6="" mb; mb=$(pxf_upload_mb)
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – 🔞 Darkroom $PXF_HOST (nicht von Hand ändern; neu: ghostnode darkroom install)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $PXF_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Darkroom: HTTPS-Zertifikat fehlt noch (ghostnode darkroom install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $PXF_HOST;"
    echo "    root $PXF_DIR/public;"
    echo "    index index.php;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy no-referrer always;"   # keine Darkroom-Adressen (auch kein Einlass-Link) im Referer – nirgendwohin
    echo "    add_header X-Frame-Options SAMEORIGIN always;"
    echo "    add_header X-Robots-Tag \"noindex, nofollow, noarchive, noimageindex, nosnippet\" always;"
    echo "    access_log /var/log/nginx/ghostnode-darkroom.access.log;"; echo "    error_log /var/log/nginx/ghostnode-darkroom.error.log error;"
    echo "    client_max_body_size $((mb + 5))m;"; echo "    client_body_timeout 300s;"
    echo "    charset utf-8;"
    if pxf_notaus; then   # Not-Aus: nichts erreicht PHP oder Dateien – auch nicht das Tor
        echo "    # GN-PIXELFED-NOTAUS (ghostnode darkroom wache) – aufgehoben, sobald der Not-Aus der Webseite aus ist"
        echo "    location / { default_type text/plain; add_header Retry-After 600 always; add_header X-Robots-Tag \"noindex, nofollow\" always; return 503 \"Der Darkroom ist gerade geschlossen.\"; }"
        echo "}"
        return 0
    fi
    echo "    # GN-DARKROOM-TOR: jede Anfrage nur mit gültiger Tor-Sitzung (inc/modules/darkroom.php) – gilt für alle Orte unten, auch Medien"
    echo "    auth_request /_gn_tor/pruefen;"
    echo "    error_page 401 = @gn_tor_anmelden;"
    echo "    error_page 403 = @gn_tor_verweigert;"
    echo "    location = /_gn_tor/pruefen {"; echo "        internal;"; dr_nginx_tor pruefen ohne-body; echo "    }"
    echo "    location = /_gn_tor/einlass {"; echo "        access_log off;"; dr_nginx_tor einlass ohne-body; echo "    }"   # Ticket im Link: nie ins Protokoll
    echo "    location = /_gn_tor/abmelden {"; dr_nginx_tor abmelden ohne-body; echo "    }"
    echo "    location @gn_tor_anmelden {"; dr_nginx_tor start ohne-body; echo "    }"
    echo "    location @gn_tor_verweigert { auth_request off; default_type text/plain; return 403 \"Kein Zugang zum Darkroom.\"; }"
    # ab hier wie Pixelfed – alles hinter dem Tor. Sperren hier nie mit „return“ (läuft in nginx VOR auth_request, also ohne Tor), sondern mit
    # try_files (nach der Zugriffsprüfung): ohne Tor-Sitzung leiten auch /register, /auth/sign_up, /password/ … zur Webseite um.
    if [ "$(pxf_reg)" = aus ]; then
        echo "    location = /register { try_files /_gn_gesperrt =404; }"
        echo "    location ^~ /auth/sign_up { try_files /_gn_gesperrt =404; }"
        echo "    location ^~ /password/ { try_files /_gn_gesperrt =404; }"
    fi
    echo "    location ^~ /i/app-email-verify { try_files /_gn_gesperrt =404; }"
    echo "    location ~ \\.php\$ {"
    echo "        if (\$uri != /index.php) { return 404; }"
    echo "        fastcgi_split_path_info ^(.+\\.php)(/.+)\$;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:$PXF_SOCK;"
    echo "        fastcgi_read_timeout 300;"
    echo "        fastcgi_buffer_size 32k;"; echo "        fastcgi_buffers 8 32k;"
    echo "    }"
    echo "    location / { try_files \$uri \$uri/ /index.php?\$query_string; }"
    echo "    location = /favicon.ico { access_log off; log_not_found off; }"
    echo "    location = /robots.txt { access_log off; log_not_found off; }"
    echo "    location ~ /\\.(?!well-known).* { deny all; }"
    echo "}"
}

# ---- Backup-Hook: nur mit vertrauenswürdigen age-Empfängern (sonst kein Darkroom im Archiv, Fehler gemeldet)
dr_backup_hook_text() {
    local r=${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt}
    echo "# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): 🔞 Darkroom NUR, wenn das Archiv verschlüsselt wird"
    echo "gn_dr_rcpt_ok() { local x; [ -s $r ] && [ ! -L $r ] && command -v age >/dev/null || return 1"
    echo "    for x in $r $(dirname "$r"); do [ \"\$(stat -c %u \"\$x\" 2>/dev/null)\" = 0 ] && (( ! (8#\$(stat -c %a \"\$x\") & 8#022) )) || return 1; done; }"
    echo "if gn_dr_rcpt_ok; then"
    dr__pxf_backup_hook_text | sed '1d; s/^/    /'
    echo "elif [ -f $PXF_CONF ]; then"
    echo "    echo \"Darkroom-Backup übersprungen: nur verschlüsselt (age-Empfänger $r fehlt oder ist unsicher)\" >&2; $PXF_BK_VAR=1"
    echo "fi"
}

# ---- Prüfung von außen: ohne Tor-Sitzung muss JEDE Adresse zur Webseite umleiten (Seite, Medien, API)
dr_tor_check() {
    [ -s "$PXF_LE_LIVE/$PXF_HOST/fullchain.pem" ] || return 0
    [ -f "$PXF_HOME/panik-down" ] && { ok "Darkroom: Not-Aus – nginx 503"; return 0; }
    local p r bad=0
    for p in / /login /register /auth/sign_up /password/reset /storage/m/_test.jpg /api/v1/accounts/verify_credentials /.well-known/nodeinfo /auth/oidc/callback; do
        r=$(curl --noproxy '*' -sk -m 10 -o /dev/null -w '%{http_code} %{redirect_url}' --resolve "$PXF_HOST:443:127.0.0.1" "https://$PXF_HOST$p" 2>/dev/null) || r="000"
        case "$r" in "302 https://${DOMAIN:-x}/darkroom-gate.php"*|401*) ;; *) bad=1; fail "Darkroom-Tor: $p ohne Anmeldung → $r (erwartet: 302 zur Webseite bzw. 401)" ;; esac
    done
    [ "$bad" = 0 ] && ok "Darkroom-Tor aktiv: ohne Anmeldung keine Seite, keine Medien, keine API"
    return 0
}

dr_status() {
    pxf_status
    pxf_installed || return 0
    if [ -f "$DR_TOR_ENV" ] && [ "$(stat -c %a "$DR_TOR_ENV" 2>/dev/null)" = 640 ]; then echo "  Tor:         auth_request vor jeder Anfrage – Schlüssel in $DR_TOR_ENV (0640)"
    else echo "  ⚠ Tor:       Einstellung $DR_TOR_ENV fehlt/unsicher – niemand kommt hinein; neu: ghostnode darkroom install"; fi
    DR_SPERRE=$(dr_sperre_lesen)
    echo "  Sperre:      $DR_SPERRE – $([ "$DR_SPERRE" = weich ] && echo 'ohne Recht darkroom.access' || echo 'nur mit Recht darkroom.access') · immer: Verified 18+, Zwei-Faktor, kein Bann/Not-Aus/Wartung (umschalten: ghostnode darkroom sperre hart|weich)"
    [ "${PXF_REG:-aus}" = offen ] && [ "$(pxf_reg)" = pruefung ] && echo "  Hinweis:     Registrierung „offen“ gespeichert – wirkt bei Sperre hart als „pruefung“"
    echo "  Föderation:  immer aus   Mail: $([ "$(pxf_reg)" != aus ] && echo "nur Bestätigungsmails der Registrierung ($(pxf_mail_mode))" || echo nie)   Backup: nur verschlüsselt"
}
dr_logs() {
    pxf_installed || die "Nicht eingerichtet."; pxf_load
    journalctl -u "ghostnode-$PXF_ID-horizon" -u "ghostnode-$PXF_ID-kv" -u "ghostnode-$PXF_ID-wache" -n 60 --no-pager 2>/dev/null | LC_ALL=C sed 's/[\x00-\x08\x0b-\x1f\x7f]//g' || true
    echo "── Darkroom (storage/logs, gelesen als $PXF_USER)"
    pxf_as sh -c 'f=$(ls -t "$1"/storage/logs/*.log 2>/dev/null | head -n 1); [ -n "$f" ] && tail -n 40 "$f"; exit 0' sh "$PXF_DIR" </dev/null 2>/dev/null \
        | LC_ALL=C sed 's/[\x00-\x08\x0b-\x1f\x7f]//g; s/\x1b//g' || true
}
dr_remove() {   # wie Pixelfed (Daten bleiben außer --daten-loeschen, dann nur nach eigenem verschlüsseltem Backup) + Tor-Schlüssel weg
    pxf_remove
    pxf_installed && return 0   # abgebrochen
    rm -f "$DR_TOR_ENV"
    ok "Darkroom-Tor: Schlüssel entfernt (Tor-Sitzungen ungültig)"
}

cmd_darkroom() {
    local sub=${ARGS[0]:-status} a
    DR_ARG_SPERRE=""
    for a in "${ARGS[@]}"; do case "$a" in
        --foederation=*|--föderation=*) die "Darkroom: Föderation ist immer aus (18+-Instanz – nichts verlässt den Server)." ;;
        --sperre=*) case "${a#*=}" in hart|weich) DR_ARG_SPERRE=${a#*=} ;; *) die "Darkroom: --sperre=hart|weich (hart = nur mit Recht darkroom.access; weich = ohne – Verified 18+ bleibt Pflicht)." ;; esac
                    case "$sub" in install|update) ;; *) die "Darkroom: --sperre= nur mit install oder update (oder: ghostnode darkroom sperre hart|weich)." ;; esac ;;
    esac; done
    case "$sub" in
        status) dr_run dr_status ;;
        install) dr_run pxf_install neu ;;
        update) dr_installed || die "Nicht eingerichtet – zuerst: ghostnode darkroom install"; dr_run pxf_install update ;;
        remove|entfernen) dr_run dr_remove ;;
        backup|sichern) dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run pxf_backup_now ;;
        wache) dr_run pxf_wache "${ARGS[1]:-}" ;;
        sync|abgleich) dr_run pxf_sync "${ARGS[1]:-}" ;;
        passwort|password) dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run pxf_passwort "${ARGS[1]:-}" ;;
        logs|log) dr_run dr_logs ;;
        sperre) dr_run dr_sperre_cmd "${ARGS[1]:-}" ;;
        css) dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run pxf_css_cmd ;;   # eigene CSS (bleibt bei update/einstellen gesetzt)
        einstellen|settings) dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run pxf_einstellen ;;   # 🧩 Registrierung + Grenzen (nie Föderation, nie die Sperre)
        benutzer|pflege|zahlen) declare -F dst_cmd >/dev/null || die "Modul gn-dienste fehlt (server/module/70-dienste.sh)."; dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run dst_cmd darkroom "${ARGS[@]}" ;;   # 🧩 Block „gn-dienste“ (keine Domain-Sperren: Föderation immer aus)
        *) die "Aufruf: ghostnode darkroom [status|install|update [--domain=darkroom.D] [--bild-mb=15] [--video-mb=50] [--registrierung=aus|pruefung|offen] [--sperre=hart|weich]|sperre [hart|weich]|css [zeigen|datei PFAD|entfernen]|einstellen [--registrierung=…] [--bild-mb=…] [--video-mb=…] [--bio=…] [--name=…] [--bildtext=…] [--album=…] [--import=an|aus]|zahlen|benutzer suche TEXT|rolle NAME admin|keine|sperren|entsperren|bestaetigen|freigeben NAME|antraege|pflege cache|medien|sync|passwort NAME|backup|remove [--daten-loeschen]|logs]" ;;
    esac
}
# <<< gn-darkroom
