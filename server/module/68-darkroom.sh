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
DR_RULE_REG_OFFEN='Eigene Registrierung offen: wer durch das Tor kommt (Verified 18+ über die GhostID), kann ein eigenes Konto anlegen.'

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
    pxf_wache() { dr__pxf_wache "$@"; dr_reg_wache; dr_strip_wache; }   # 🔞 GhostStrip-Export im selben Takt (Not-Aus → sofort leer)
    pxf_dotenv_plain() { dr_dotenv_plain; }
    pxf_nginx_text() { dr_nginx_text "$@"; }
    pxf_backup_hook_text() { dr_backup_hook_text; }
    pxf_settings() { dr_settings; }
    pxf_iftas() { return 0; }
    pxf_preflight() { dr__pxf_preflight; dr_preflight; dr_sperre_schreiben; dr_tor_env; dr_strip_env; }
    pxf_check() { dr__pxf_check; dr_tor_check; }
    eval "dr__pxf_install() $(declare -f pxf_install | tail -n +2)"
    pxf_install() { dr__pxf_install "$@"; local rc=$?; dr_strip_trigger; return "$rc"; }   # nach jedem Pixelfed-Stand: Meldeprotokoll prüfen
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
    nginx -V 2>&1 | grep -- '--with-http_auth_request_module' >/dev/null || die "nginx ohne auth_request-Modul – ohne Tor wird der Darkroom nicht eingerichtet."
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
        'INSTANCE_DESCRIPTION="GhostNode Darkroom – nur mit Verified 18+ über die GhostID, nichts davon ist öffentlich."' \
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
    local rules own=0; rules=$(dr_rules_json) || rules=""
    [ -n "$rules" ] || { warn "Darkroom: Regeln nicht erzeugt – nichts gesetzt."; return 1; }
    if pxf_rz_own >/dev/null 2>&1; then own=1; rules=''; fi   # 📜 Regeln der Regel-Zentrale: unten über stdin (rz_pxf_reapply), nie über die Umgebung
    [ "$own" = 1 ] || case "$(pxf_reg)" in   # Hinweis zur eigenen Registrierung vor den Regeln
        pruefung) rules=$(python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); print(json.dumps([sys.argv[2]] + l, ensure_ascii=False))' "$rules" "$DR_RULE_REG") ;;
        offen) rules=$(python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); print(json.dumps([sys.argv[2]] + l, ensure_ascii=False))' "$rules" "$DR_RULE_REG_OFFEN") ;;
    esac
    pxf_php_boot '$s = App\Services\ConfigCacheService::class;
        $s::put("pixelfed.open_registration", getenv("GN_REG") === "offen"); $s::put("instance.curated_registration.enabled", getenv("GN_REG") === "pruefung");
        $s::put("pixelfed.enforce_email_verification", true);
        if ((string)getenv("GN_RULES") !== "") $s::put("app.rules", getenv("GN_RULES")); $c = (string)$s::get("app.short_description"); if (trim($c) === "" || in_array(trim($c), explode("\n", getenv("GN_DESC_OLD")), true)) $s::put("app.short_description", getenv("GN_DESC"));   // Texte der Besitzerin (Admin-Oberfläche) bleiben
        $s::put("pixelfed.media_types", getenv("GN_TYPES")); $s::put("pixelfed.max_photo_size", (int)getenv("GN_MAX"));
        foreach (["max_album_length" => "GN_ALBUM", "max_bio_length" => "GN_BIO", "max_name_length" => "GN_NAME", "max_caption_length" => "GN_CAPTION"] as $k => $e) $s::put("pixelfed." . $k, (int)getenv($e));   // 🧩 Grenzen (einstellen)
        $s::put("pixelfed.import.instagram.enabled", getenv("GN_IMPORT") === "1");
        $s::put("federation.activitypub.enabled", false); echo "GNSET=ok";' \
        GN_ALBUM="${PXF_ALBUM_LEN:-10}" GN_BIO="${PXF_BIO_LEN:-125}" GN_NAME="${PXF_NAME_LEN:-30}" GN_CAPTION="${PXF_CAPTION_LEN:-500}" GN_IMPORT="${PXF_IMPORT:-0}" \
        GN_REG="$(pxf_reg)" GN_RULES="$rules" GN_DESC="GhostNode Darkroom – nur mit Verified 18+." GN_DESC_OLD="$(printf "%s\n" "GhostNode Darkroom – nur mit Verified 18+." "GhostNode Darkroom – nur mit Verified 18+ über die GhostID, nichts davon ist öffentlich." "Pixelfed - Photo sharing for everyone")" GN_TYPES="$(pxf_media_types)" GN_MAX=$(( $(pxf_upload_mb) * 1024 )) \
        2>>"$PXF_LOG" > "$PXF_HOME/.set.out" || true
    grep -q '^GNSET=ok' "$PXF_HOME/.set.out" 2>/dev/null || { rm -f "$PXF_HOME/.set.out"; warn "Darkroom: Regeln/Registrierung nicht gesetzt (Protokoll: $PXF_LOG)."; return 1; }
    rm -f "$PXF_HOME/.set.out"
    if [ "$own" = 1 ]; then rz_pxf_reapply || true; fi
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
    [ -f "$DR_STRIP_ENV" ] && echo "  GhostStrip:  Export freigegebener öffentlicher Beiträge alle ~2 min (ghostnode darkroom strip) – an/aus nur die Besitzerin"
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
    rm -f "$DR_TOR_ENV" "$DR_STRIP_ENV" "$DR_STRIP_BOT_ENV"; rm -rf "${DR_STRIP_DIR:?}"
    ok "Darkroom-Tor: Schlüssel entfernt (Tor-Sitzungen ungültig) – GhostStrip: Schlüssel + Export (Kopien) entfernt"
}

# ---- 🔞 GhostStrip (Besitzerin 2026-12-13: geschlossene API, nur NSFW-Seite + Bot) – Export freigegebener, öffentlicher Darkroom-Beiträge.
# Eigene Umsetzung. Kein Teil der GhostSocial-API (server/socialapi). Ablauf (nur auf diesem Server, nichts geht nach außen):
#   1. Webseite: Liste der Konten mit Freigabe (tools/darkroom-oidc.php strip-liste; GhostStrip aus/Not-Aus/Wartung → keine)
#   2. Darkroom (als Benutzer „darkroom“, Laravel): NUR Beiträge mit visibility = scope = public, Typ Foto/Album, keine Antworten/Geteilten,
#      kein privates/gesperrtes Profil; nur Bilder (jpeg/png/gif/webp). Ausgabe ohne E-Mail, ohne IP – nur Name, Benutzername, Bildtext, Zeit.
#   3. root (Python): Bilder einzeln öffnen (ohne Symlinks auf dem ganzen Weg, nur reguläre Dateien des darkroom-Benutzers mit einem Link,
#      Signatur = Bildtyp, ≤ 15 MB) → $DR_STRIP_DIR/m/<undurchsichtiger Name> (0640 root:Web-Benutzer); index.json atomar; Übriges gelöscht.
#   4. Meldungen: offene Meldungen aus dem Darkroom (underage/violence/terrorism/abusive) zu exportierten Beiträgen gehen an die Webseite
#      (tools/darkroom-oidc.php strip-meldungen); sie nennt zurück (Listen mit den undurchsichtigen Nummern, $PXF_HOME/strip-listen):
#      halten   gemeldeter Beitrag: vorhandene Kopie bleibt bis zur Entscheidung; fällt er aus dem Export, wandert sie nach h/ (höchstens 90 Tage)
#      nie      „minderjährig“: nie eine Kopie anlegen oder aufbewahren, vorhandene sofort löschen (nur Prüfsummen als Nachweis)
#      quelle   im Darkroom selbst verbergen (Archiv), „wieder zeigen“ stellt her       loeschen  dort endgültig löschen
#      beweis   Behörde verständigt: Original nach $DR_STRIP_BEWEIS (nur root), dann im Darkroom gelöscht; erst dann meldet der Server „versiegelt“
#      freigegeben  danach wieder freigegeben: die Ablage wird gelöscht und erst dann „gelöscht“ bestätigt
#      Hebt die Person das Verbergen selbst auf, wird erneut verborgen und dringend gemeldet. Ein Datenbank-Trigger (gn_report_log) hält
#      Meldungsnummer, Beitrag, Konto, Art und Zeit fest, auch wenn Beitrag und Meldung sofort gelöscht werden.
#      Die Webseite stößt mit data/strip-jetzt einen Lauf an (nächste Minute). Meldungen IM Darkroom werden nur im Takt gesehen: löscht die
#      Person den Beitrag vorher, gehen Meldung und Original verloren (Lücke höchstens etwa $DR_STRIP_EVERY s + eine Minute). Ein Einhängepunkt in
#      Pixelfed selbst (beim Melden/Löschen/Ändern) hieße dessen Code zu ändern – dafür gibt es keinen Patchrahmen, jedes Update überschriebe ihn.
#   Not-Aus (Marke der Wache), GhostStrip aus, Webseite/Liste/Darkroom nicht lesbar → leerer Index + alle Bilder weg (fail closed).
#   Takt: in der Not-Aus-Wache (jede Minute), Export höchstens alle $DR_STRIP_EVERY s; die Webseite filtert zusätzlich LIVE (Freigabe,
#   Darkroom-Tor, Not-Aus) und nimmt einen Index älter als 10 min nicht an. Schlüssel der zwei Verbraucher: $DR_STRIP_ENV (0640 root:Web-Benutzer,
#   STRIP_WEB_KEY + STRIP_BOT_KEY), $DR_STRIP_BOT_ENV (0640 root:gn-bot, GN_STRIP_KEY – zweite EnvironmentFile des Bots). Nie in argv/Ausgaben.
DR_STRIP_DIR=${DR_STRIP_DIR:-/var/lib/ghostnode-strip}
DR_STRIP_ENV=${DR_STRIP_ENV:-$CONF_DIR/strip.env}
DR_STRIP_BOT_ENV=${DR_STRIP_BOT_ENV:-$CONF_DIR/strip-bot.env}
DR_STRIP_BOT_USER=${DR_STRIP_BOT_USER:-gn-bot}
DR_STRIP_EVERY=${DR_STRIP_EVERY:-110}
DR_STRIP_BEWEIS=${DR_STRIP_BEWEIS:-/var/lib/ghostnode-beweise}   # nur root (0700): Originale, zu denen eine Behörde verständigt ist
# Laravel (Pixelfed v0.15.2 – Schema geprüft am Quelltext des Tags v0.15.2, Review 2026-12-13: database/migrations/*, app/Models/{Status,Profile,
# Media,User}.php mit SoftDeletes, app/Http/Controllers/RemoteOidcController.php, app/Services/MediaPathService.php):
#   statuses: visibility UND scope = public (unlisted/private/direct/draft/archived fallen weg), type photo|photo:album, local = 1, keine
#             Antwort/Geteiltes (in_reply_to_id/reblog_of_id NULL), nicht gelöscht (deleted_at NULL – SoftDeletes)
#   profiles: lokal (domain NULL), status NULL (sonst disabled/delete/deleted/suspended…), nicht privat (is_private), von der Moderation nicht
#             versteckt (unlisted) und nicht in moderated_profiles gesperrt/versteckt (is_banned/is_unlisted), nicht gelöscht (deleted_at)
#   users:    status NULL (delete/deleted/disabled …), deleted_at NULL; Zuordnung NUR über user_oidc_mappings.oidc_id = sub der Webseite – Konten
#             aus eigener Registrierung des Darkrooms (ohne OIDC) haben keine Zuordnung und fallen weg
#   media:    gehört zum Beitrag UND zum Profil, nicht entfernt (remote_media = 0), nicht gelöscht, verarbeitet (processed_at gesetzt: nach
#             ImageResize/ImageOptimize neu kodiert – Original mit EXIF/GPS nie), media_path relativ zu storage/app („public/m/…“)
# Fehlt eine Pflicht-Spalte/-Tabelle → ok=false (nichts exportiert, fail closed). Liste der Konten über stdin (nicht in argv: wer freigegeben hat, ist privat).
DR_STRIP_PHP='$DB = Illuminate\Support\Facades\DB::class; $S = Illuminate\Support\Facades\Schema::class;
$need = ["statuses" => ["id", "profile_id", "caption", "visibility", "scope", "type", "local", "reblog_of_id", "in_reply_to_id", "deleted_at", "created_at"],
    "media" => ["id", "status_id", "profile_id", "media_path", "mime", "caption", "order", "remote_media", "processed_at", "deleted_at"],
    "profiles" => ["id", "user_id", "username", "name", "status", "domain", "is_private", "unlisted", "deleted_at"], "users" => ["id", "status", "deleted_at"],
    "user_oidc_mappings" => ["oidc_id", "user_id"], "moderated_profiles" => ["profile_id", "is_banned", "is_unlisted"]];
foreach ($need as $t => $cols) foreach ($cols as $c) if (!$S::hasColumn($t, $c)) { echo PHP_EOL, "GNSTRIP=", json_encode(["ok" => false, "fehlt" => $t . "." . $c]), PHP_EOL; exit; }
$subs = array_values(array_unique(array_filter(explode(",", trim((string)stream_get_contents(STDIN, 65536))), fn($s) => (bool)preg_match("/^[1-9][0-9]{0,11}$/", $s))));
$mimes = ["image/jpeg", "image/png", "image/gif", "image/webp"]; $posts = [];
foreach (array_slice($subs, 0, 5000) as $sub) {
    $m = $DB::table("user_oidc_mappings")->where("oidc_id", $sub)->first(); if (!$m) continue;
    $u = $DB::table("users")->where("id", $m->user_id)->whereNull("deleted_at")->whereNull("status")->first(); if (!$u) continue;
    $p = $DB::table("profiles")->where("user_id", $u->id)->whereNull("domain")->whereNull("deleted_at")->whereNull("status")->where("is_private", false)->where("unlisted", false)->first();
    if (!$p) continue;
    if ($DB::table("moderated_profiles")->where("profile_id", $p->id)->where(fn($x) => $x->where("is_banned", true)->orWhere("is_unlisted", true))->first()) continue;
    $q = $DB::table("statuses")->where("profile_id", $p->id)->where("visibility", "public")->where("scope", "public")->whereIn("type", ["photo", "photo:album"])
        ->where("local", true)->whereNull("deleted_at")->whereNull("reblog_of_id")->whereNull("in_reply_to_id");
    foreach ($q->orderByDesc("id")->limit(30)->get() as $s) {
        $mq = $DB::table("media")->where("status_id", $s->id)->where("profile_id", $p->id)->where("remote_media", false)->whereNull("deleted_at")->whereNotNull("processed_at");
        $ms = [];
        foreach ($mq->orderBy("order")->orderBy("id")->limit(10)->get() as $d) {
            if (!in_array((string)$d->mime, $mimes, true)) continue;
            $ms[] = ["mid" => (int)$d->id, "path" => (string)$d->media_path, "mime" => (string)$d->mime, "w" => (int)($d->width ?? 0), "h" => (int)($d->height ?? 0), "alt" => (string)($d->caption ?? "")];
        }
        if ($ms) $posts[] = ["sid" => (int)$s->id, "sub" => $sub, "user" => (string)$p->username, "name" => (string)($p->name ?? ""), "caption" => (string)($s->caption ?? ""),
            "at" => (int)strtotime((string)$s->created_at), "media" => $ms];
    }
}
$reports = []; $have = true; foreach (["id", "user_id", "object_id", "object_type", "type", "admin_seen"] as $c) if (!$S::hasColumn("reports", $c)) $have = false;
$sids = array_map(fn($x) => $x["sid"], $posts);
if ($have && $sids) foreach ($DB::table("reports")->whereIn("object_type", ["App\\Status", "App\\Models\\Status"])->whereIn("object_id", $sids)->whereIn("type", ["underage", "violence", "terrorism", "abusive"])->whereNull("admin_seen")->orderByDesc("id")->limit(500)->get() as $r) {
    $o = $DB::table("user_oidc_mappings")->where("user_id", $r->user_id)->first();
    $reports[] = ["rid" => (int)$r->id, "sid" => (int)$r->object_id, "type" => (string)$r->type, "reporter" => $o ? (string)$o->oidc_id : ""];
}
if ($S::hasTable("gn_report_log")) {   // Meldeprotokoll (dr_strip_trigger): auch Meldungen, deren Beitrag inzwischen gelöscht ist
    $DB::table("gn_report_log")->where("created_at", "<", date("Y-m-d H:i:s", time() - 7776000))->delete();
    $seen = array_fill_keys(array_map(fn($x) => $x["rid"], $reports), true);
    foreach ($DB::table("gn_report_log")->orderByDesc("rid")->limit(500)->get() as $l) {
        if (isset($seen[(int)$l->rid])) continue;
        $rep = $DB::table("reports")->where("id", $l->rid)->first(); if ($rep && ($rep->admin_seen ?? null) !== null) continue;
        $p = $DB::table("profiles")->where("id", $l->profile_id)->first();
        $o = $p ? $DB::table("user_oidc_mappings")->where("user_id", $p->user_id)->first() : null;
        $sub = $o ? (string)$o->oidc_id : "";
        if ($l->type !== "underage" && !in_array($sub, $subs, true)) continue;   // „minderjährig“ immer – auch ohne Freigabe und ohne Konto
        $reports[] = ["rid" => (int)$l->rid, "sid" => (int)$l->sid, "type" => (string)$l->type, "reporter" => "", "sub" => $sub,
            "gone" => !$DB::table("statuses")->where("id", $l->sid)->whereNull("deleted_at")->first()];
    }
}
echo PHP_EOL, "GNSTRIP=", json_encode(["ok" => true, "posts" => $posts, "reports" => $reports], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), PHP_EOL;'
# Handlungen an der Quelle (als darkroom): Auftrag über stdin {archive:[sid], restore:[{sid,scope}], paths:[sid], delete:[sid]}. Verbergen = Archiv wie
# „Beitrag archivieren“ in Pixelfed (scope archived, Zeile in status_archiveds); Löschen entfernt Dateien, Medienzeilen und den Beitrag.
DR_STRIP_ACT='$DB = Illuminate\Support\Facades\DB::class;
$in = json_decode((string)stream_get_contents(STDIN, 4194304), true); $in = is_array($in) ? $in : [];
$ids = fn($k) => array_values(array_filter(is_array($in[$k] ?? null) ? $in[$k] : [], "is_int"));
$res = ["ok" => true, "archived" => [], "restored" => [], "deleted" => [], "failed" => [], "paths" => [], "absent" => []];
$fresh = function ($id) { if (class_exists("App\\Services\\StatusService")) { try { App\Services\StatusService::del($id, true); } catch (Throwable $e) {} } };
$row = fn($sid) => $DB::table("statuses")->where("id", $sid)->whereNull("deleted_at")->first();
foreach ($ids("archive") as $sid) {
    $s = $row($sid); if (!$s || $s->scope === "archived") continue;
    $DB::table("status_archiveds")->insert(["status_id" => $sid, "profile_id" => $s->profile_id, "original_scope" => $s->scope, "created_at" => date("Y-m-d H:i:s"), "updated_at" => date("Y-m-d H:i:s")]);
    $DB::table("statuses")->where("id", $sid)->update(["scope" => "archived", "visibility" => "draft"]);
    $fresh($sid); $res["archived"][(string)$sid] = $s->scope;
}
foreach (is_array($in["restore"] ?? null) ? $in["restore"] : [] as $r) {
    $sid = $r["sid"] ?? null; $scope = $r["scope"] ?? null; if (!is_int($sid) || !in_array($scope, ["public", "unlisted", "private"], true)) continue;
    $s = $row($sid);
    if ($s && $s->scope === "archived") { $DB::table("statuses")->where("id", $sid)->update(["scope" => $scope, "visibility" => $scope]); $DB::table("status_archiveds")->where("status_id", $sid)->delete(); $fresh($sid); }
    $res["restored"][] = $sid;
}
foreach ($ids("paths") as $sid) {   // „absent“: es gibt dort kein Bild mehr (z. B. von der Person selbst gelöscht) – dann lässt sich nichts ablegen
    $n = 0;
    foreach ($DB::table("media")->where("status_id", $sid)->whereNull("deleted_at")->orderBy("id")->get() as $m) { $res["paths"][(string)$sid][] = ["path" => (string)$m->media_path, "mime" => (string)$m->mime]; $n++; }
    if (!$n) $res["absent"][] = $sid;
}
foreach ($ids("delete") as $sid) {   // „deleted“ = gelöscht oder nicht (mehr) vorhanden; bleibt eine Datei liegen, „failed“ (Zeilen bleiben für den nächsten Lauf)
    $left = false;   // nur eigene Pfade werden angefasst; Fremdes (außerhalb public/) wird übergangen
    foreach ($DB::table("media")->where("status_id", $sid)->get() as $m) foreach ([$m->media_path ?? "", $m->thumbnail_path ?? ""] as $p) {
        if ((string)$p === "") continue;
        if (!preg_match("#^public/[A-Za-z0-9_./-]{1,300}$#D", (string)$p) || strpos((string)$p, "..") !== false) continue;
        $f = storage_path("app/" . $p);
        if (is_file($f) && !is_link($f)) @unlink($f);
        clearstatcache(true, $f);
        if (file_exists($f) || is_link($f)) $left = true;
    }
    if (!$left) $DB::table("media")->where("status_id", $sid)->delete();   // sonst bleiben die Zeilen: der nächste Lauf versucht es wieder
    $DB::table("statuses")->where("id", $sid)->update(["deleted_at" => date("Y-m-d H:i:s"), "caption" => null, "scope" => "archived", "visibility" => "draft"]);
    $DB::table("status_archiveds")->where("status_id", $sid)->delete();
    $fresh($sid); $res[$left ? "failed" : "deleted"][] = $sid;
}
echo PHP_EOL, "GNSTRIPACT=", json_encode($res, JSON_UNESCAPED_SLASHES), PHP_EOL;'
# root: Bilder sicher kopieren + Index schreiben („bauen“) bzw. alles leeren („leeren“). Argumente: Aktion, Ziel, Web-Gruppe, …
DR_STRIP_PY='import grp, hashlib, hmac, json, os, re, shutil, stat, sys, time
MAX = 15728640; TOTAL = 2147483648; EXT = {"image/jpeg": "jpg", "image/png": "png", "image/gif": "gif", "image/webp": "webp"}
act, out, group = sys.argv[1], sys.argv[2], sys.argv[3]
gid = -1
if group and os.geteuid() == 0:
    try: gid = grp.getgrnam(group).gr_gid
    except KeyError: gid = -1
def own(p, mode):
    os.chmod(p, mode)
    if gid >= 0: os.chown(p, 0, gid)
os.makedirs(out + "/m", exist_ok=True)
for d in (out, out + "/m"):
    if os.path.islink(d): sys.exit("Ziel ist ein Symlink")
    own(d, 0o750)
def write_index(posts, why=""):
    tmp = out + "/index.json.tmp"
    with open(tmp, "w", encoding="utf-8") as f: json.dump({"v": 1, "t": int(time.time()), "aus": why, "posts": posts}, f, ensure_ascii=False, separators=(",", ":"))
    own(tmp, 0o640); os.replace(tmp, out + "/index.json")
def load_posts(f):
    try:
        with open(f, encoding="utf-8") as h: return {p["id"]: p for p in json.load(h)["posts"] if isinstance(p, dict) and re.fullmatch(r"[0-9a-f]{24}", str(p.get("id")))}
    except Exception: return {}
LISTEN = ("halten", "nie", "quelle", "loeschen", "beweis", "freigegeben")
def lists():   # Listen der Webseite aus der Datei; None = nicht lesbar/kaputt (dann wird nichts Aufbewahrtes weggeworfen)
    f = os.environ.get("GN_STRIP_LISTEN", "")
    if not f or not os.path.exists(f): return {k: set() for k in LISTEN}
    try:
        with open(f, encoding="utf-8") as h: j = json.load(h)
        return {k: set(x for x in j.get(k, []) if isinstance(x, str) and re.fullmatch(r"[0-9a-f]{24}", x)) for k in LISTEN}
    except Exception: return None
def jload(env, leer):
    try:
        with open(os.environ.get(env, ""), encoding="utf-8") as h: j = json.load(h)
        return j if isinstance(j, type(leer)) else leer
    except Exception: return leer
def jsave(env, data):
    f = os.environ.get(env, "")
    if not f: return
    fd = os.open(f + ".tmp", os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as h: json.dump(data, h)
    os.replace(f + ".tmp", f)
def files_of(p): return [m for m in p.get("media", []) if isinstance(m, dict) and re.fullmatch(r"[0-9a-f]{32}\.(jpg|png|gif|webp)", str(m.get("f")))]
# gemeldete Beiträge, die aus dem Export fallen: vorhandene Kopie bis zur Entscheidung nach h/ (höchstens 90 Tage); „nie“ fliegt sofort heraus
def hold(new_ids, prev, li, neu=True):
    hdir = out + "/h"
    os.makedirs(hdir + "/m", exist_ok=True)
    for d in (hdir, hdir + "/m"):
        if os.path.islink(d): sys.exit("Ziel ist ein Symlink")
        own(d, 0o750)
    held, now = load_posts(hdir + "/index.json"), int(time.time())
    if neu and li is not None:
        for i in (li["halten"] - li["nie"]) - new_ids:
            if i in held or i not in prev: continue
            ms = []
            for m in files_of(prev[i]):
                src, dst = out + "/m/" + m["f"], hdir + "/m/" + m["f"]
                if os.path.isfile(src) and not os.path.islink(src): os.replace(src, dst)
                if os.path.isfile(dst): ms.append(m)
            held[i] = dict(prev[i], media=ms, since=now)
    for i in list(held):
        weg = now - int(held[i].get("since", 0)) > 7776000 or i in new_ids
        if li is not None: weg = weg or i in li["nie"] or (neu and i not in li["halten"])
        if weg: del held[i]
    used = set(m["f"] for p in held.values() for m in files_of(p))
    for n in os.listdir(hdir + "/m"):
        if n not in used: os.unlink(hdir + "/m/" + n)
    tmp = hdir + "/index.json.tmp"
    with open(tmp, "w", encoding="utf-8") as f: json.dump({"v": 1, "t": now, "posts": list(held.values())}, f, ensure_ascii=False, separators=(",", ":"))
    own(tmp, 0o640); os.replace(tmp, hdir + "/index.json")
def sweep(keep):
    n = 0
    for name in os.listdir(out + "/m"):
        if name not in keep:
            try: os.unlink(out + "/m/" + name); n += 1
            except OSError as e: print("nicht löschbar: %s" % e, file=sys.stderr)
    return n
# Not-Aus, aus, Fehler: erst leerer Index und Bilder weg – das Aufbewahren darf das nie aufhalten oder verhindern
if act == "leeren":
    prev = load_posts(out + "/index.json")
    try: write_index([], sys.argv[4] if len(sys.argv) > 4 else "aus")
    except Exception as e:
        print("Index nicht schreibbar: %s" % e, file=sys.stderr)
        try: os.unlink(out + "/index.json")
        except OSError: pass
    try: hold(set(), prev, lists())
    except BaseException as e: print("Aufbewahren fehlgeschlagen: %r" % e, file=sys.stderr)
    print(json.dumps({"posts": 0, "media": 0, "neu": 0, "weg": sweep(set())})); sys.exit(0)
if act == "putzen":   # ohne Export: Abgelaufenes und „nie“ aus h/ (auch wenn der Export scheitert oder GhostStrip aus ist)
    if os.path.isdir(out + "/h"): hold(set(), {}, lists(), False)
    sys.exit(0)
if act in ("melden", "bauen"): src, uid, saltf = sys.argv[4], int(sys.argv[5]), sys.argv[6]
else: src, uid, saltf = "", -1, ""
if act == "auftrag":   # was an der Quelle zu tun ist (Beitrags-Nummern → Darkroom-Nummern über die gemerkte Zuordnung)
    li, ids, gesperrt = lists(), jload("GN_STRIP_IDS", {}), jload("GN_STRIP_GESPERRT", {})
    if li is None: li = {k: set() for k in LISTEN}; gesperrt = {}
    sid = lambda i: ids.get(i) if isinstance(ids.get(i), int) else None
    weg = li["loeschen"] | li["beweis"] | li["freigegeben"]
    print(json.dumps({"archive": sorted(sid(i) for i in li["quelle"] - weg if sid(i)),
        "restore": [{"sid": v["sid"], "scope": v["scope"]} for i, v in gesperrt.items() if i not in li["quelle"] | weg],
        "paths": sorted(sid(i) for i in li["beweis"] if sid(i)), "delete": sorted(sid(i) for i in li["loeschen"] | li["freigegeben"] if sid(i))})); sys.exit(0)
if act == "erledigt":   # Ergebnis der Handlungen merken (auch für die Meldung an die Webseite)
    r, ids, gesperrt, fertig = json.load(sys.stdin), jload("GN_STRIP_IDS", {}), jload("GN_STRIP_GESPERRT", {}), jload("GN_STRIP_ERLEDIGT", {})
    rev = {v: k for k, v in ids.items()}
    for s_, scope in (r.get("archived") or {}).items():
        if int(s_) not in rev: continue
        i = rev[int(s_)]
        if i in gesperrt: fertig["reopened"] = sorted(set(fertig.get("reopened", [])) | {i})   # schon verborgen gewesen: die Person hat es aufgehoben
        gesperrt[i] = {"sid": int(s_), "scope": scope}
    for x in r.get("restored", []) + r.get("deleted", []): gesperrt.pop(rev.get(x, ""), None)
    fertig["gone"] = sorted(set(fertig.get("gone", [])) | set(rev[x] for x in r.get("deleted", []) + r.get("absent", []) if x in rev))
    jsave("GN_STRIP_GESPERRT", gesperrt); jsave("GN_STRIP_ERLEDIGT", fertig); sys.exit(0)
if act == "vergessen":   # die Webseite hat „gone“ und „reopened“ angenommen
    jsave("GN_STRIP_ERLEDIGT", {}); sys.exit(0)
def ablage(i): return os.path.join(sys.argv[4], i)
if act == "stand":   # Meldungen (stdin) + was der Server bestätigt → an die Webseite; „geloescht“ nur, wenn nach dem Handeln gefragt (argv 5)
    meld, li, fertig = json.load(sys.stdin), lists() or {k: set() for k in LISTEN}, jload("GN_STRIP_ERLEDIGT", {})
    meld["gone"], meld["reopened"] = fertig.get("gone", []), fertig.get("reopened", [])
    try: da = os.listdir(sys.argv[4])
    except FileNotFoundError: da = []
    except OSError as e: da = None; print("Ablage nicht lesbar: %s" % e, file=sys.stderr)
    if da is not None: meld["sealed"] = sorted(i for i in da if re.fullmatch(r"[0-9a-f]{24}", i) and os.path.isfile(os.path.join(ablage(i), "ok")))   # was wirklich daliegt; nicht lesbar: nichts behaupten
    ids = jload("GN_STRIP_IDS", {})
    meld["unbekannt"] = sorted(i for i in li["loeschen"] | li["freigegeben"] if not isinstance(ids.get(i), int))   # keine Zuordnung: nicht auffindbar
    meld["geloescht"] = sorted(i for i in li["freigegeben"] if i in meld["gone"] and not os.path.lexists(ablage(i))) if sys.argv[5] == "1" and da is not None else []
    print(json.dumps(meld)); sys.exit(0)
if act == "freigeben":   # nach „Behörde verständigt“ wieder freigegeben: auch die Ablage für root löschen
    for i in (lists() or {}).get("freigegeben", ()):
        if os.path.isdir(ablage(i)) and not os.path.islink(ablage(i)): shutil.rmtree(ablage(i), ignore_errors=True)
    sys.exit(0)
if act == "offen":   # noch etwas an die Webseite zu bestätigen?
    li, fertig = lists() or {k: set() for k in LISTEN}, jload("GN_STRIP_ERLEDIGT", {})
    print("ja" if li["beweis"] or li["freigegeben"] or fertig.get("reopened") or fertig.get("gone") else "nein"); sys.exit(0)
if act == "sichern":   # Behörde verständigt: Originale nur für root ablegen → Darkroom-Nummern, die danach dort gelöscht werden dürfen
    r, ids = json.load(sys.stdin), jload("GN_STRIP_IDS", {})
    rev = {v: k for k, v in ids.items()}
    dest, src, uid, ok = out, sys.argv[4], int(sys.argv[5]), []
def magic_ok(mime, b):
    if mime == "image/webp": return len(b) > 12 and b[:4] == b"RIFF" and b[8:12] == b"WEBP"
    return b.startswith({"image/jpeg": b"\xff\xd8\xff", "image/png": b"\x89PNG\r\n\x1a\n", "image/gif": b"GIF8"}[mime])
base = os.open(src, os.O_RDONLY | os.O_DIRECTORY)
def read_safe(rel):
    if not re.fullmatch(r"public/[A-Za-z0-9_./-]{1,300}", rel): return None
    parts = ("storage/app/" + rel).split("/")
    if any(p in ("", ".", "..") for p in parts): return None
    fd = os.dup(base)
    try:
        for p in parts[:-1]:
            nfd = os.open(p, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd); os.close(fd); fd = nfd
        f = os.open(parts[-1], os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
    except OSError:
        return None
    finally:
        os.close(fd)
    try:
        s = os.fstat(f)
        if not stat.S_ISREG(s.st_mode) or s.st_uid != uid or s.st_nlink != 1 or s.st_size <= 0 or s.st_size > MAX: return None
        b = b""
        while len(b) <= MAX:
            c = os.read(f, 1048576)
            if not c: break
            b += c
        return b if 0 < len(b) <= MAX else None
    finally:
        os.close(f)
if act == "sichern":
    for s_, liste in (r.get("paths") or {}).items():
        i = rev.get(int(s_))
        if not i: continue
        d = dest + "/" + i
        os.makedirs(d, mode=0o700, exist_ok=True); os.chmod(dest, 0o700); os.chmod(d, 0o700)
        alles = True
        for n, m in enumerate(liste):
            b = read_safe(m.get("path", ""))
            if b is None: alles = False; continue
            fd = os.open(d + "/%d-%s" % (n, hashlib.sha256(b).hexdigest()), os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
            with os.fdopen(fd, "wb") as f: f.write(b)
        if alles:
            os.close(os.open(d + "/ok", os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW, 0o600)); ok.append(int(s_))
    print(json.dumps({"delete": ok})); sys.exit(0)
if not os.path.lexists(saltf):
    fd = os.open(saltf, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600); os.write(fd, os.urandom(32).hex().encode()); os.close(fd)
fd = os.open(saltf, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
st = os.fstat(fd)
if not stat.S_ISREG(st.st_mode) or st.st_uid != os.geteuid() or st.st_mode & 0o077 or st.st_size > 4096: sys.exit("Salz-Datei unsicher")
salt = os.read(fd, 4096).strip(); os.close(fd)
if len(salt) < 32: sys.exit("Salz-Datei ungültig")
def tag(s, n): return hmac.new(salt, s.encode(), hashlib.sha256).hexdigest()[:n]
if act == "melden":   # Meldungen des Darkrooms → mit den undurchsichtigen Beitrags-Nummern (keine Darkroom-IDs nach außen), Nachweis ohne Bild
    d = json.load(sys.stdin)
    posts = {p["sid"]: p for p in d.get("posts", []) if isinstance(p, dict) and isinstance(p.get("sid"), int) and isinstance(p.get("sub"), str)}
    li = lists() or {k: set() for k in LISTEN}
    ids = jload("GN_STRIP_IDS", {})
    behalten = set().union(*li.values()) | set(jload("GN_STRIP_GESPERRT", {}))
    ids = {k: v for k, v in ids.items() if k in behalten}
    ids.update({tag("post|%d" % s_, 24): s_ for s_ in posts}); jsave("GN_STRIP_IDS", ids)
    out_list, files = [], {}
    for r in d.get("reports", [])[:500]:
        if not (isinstance(r, dict) and isinstance(r.get("rid"), int) and isinstance(r.get("sid"), int) and r["sid"] > 0 and r.get("type") in ("underage", "violence", "terrorism", "abusive")): continue
        sub = posts[r["sid"]]["sub"] if r["sid"] in posts else r.get("sub")   # nicht (mehr) exportiert: aus dem Meldeprotokoll
        if sub == "" and r.get("type") == "underage": sub = "0"   # Konto nicht mehr zuzuordnen: trotzdem melden
        if not (isinstance(sub, str) and re.fullmatch(r"0|[1-9][0-9]{0,11}", sub)): continue
        who, i = r.get("reporter"), tag("post|%d" % r["sid"], 24)
        ids[i] = r["sid"]
        out_list.append({"rid": r["rid"], "id": i, "sub": sub, "type": r["type"], "reporter": who if isinstance(who, str) and re.fullmatch(r"[1-9][0-9]{0,11}", who) else "", "gone": r.get("gone") is True})
    jsave("GN_STRIP_IDS", ids)
    nachweis = set(x["id"] for x in out_list if x["type"] == "underage") | li["nie"]
    for s_, p in posts.items():
        i = tag("post|%d" % s_, 24)
        if i not in nachweis: continue
        for m in (p.get("media") or [])[:10]:
            b = read_safe(m.get("path", "")) if isinstance(m, dict) else None
            if b is not None: files.setdefault(i, []).append({"sha256": hashlib.sha256(b).hexdigest(), "type": str(m.get("mime"))[:60], "size": len(b)})
    print(json.dumps({"reports": out_list, "files": files})); sys.exit(0)
def txt(v, n): return re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]", "", v)[:n] if isinstance(v, str) else ""
d = json.load(sys.stdin)
allowed = set(x for x in os.environ.get("GN_STRIP_SUBS", "").split(",") if re.fullmatch(r"[1-9][0-9]{0,11}", x))   # nur Konten der Liste der Webseite
if d.get("ok") is not True or not isinstance(d.get("posts"), list): sys.exit("Antwort des Darkrooms ungültig")
posts, keep, new, total = [], set(), 0, 0
li = lists()
if li is None: sys.exit("Listen der Webseite nicht lesbar")   # sonst würde „nie“ nicht gelten – lieber gar nichts exportieren
weg = li["nie"] | li["quelle"]
prev = load_posts(out + "/index.json")
for p in sorted([x for x in d["posts"] if isinstance(x, dict)], key=lambda x: x.get("at") if isinstance(x.get("at"), int) else 0, reverse=True)[:300]:
    sub, user, sid, at = p.get("sub"), p.get("user"), p.get("sid"), p.get("at")
    if not (isinstance(sub, str) and sub in allowed and isinstance(user, str) and re.fullmatch(r"[A-Za-z0-9_.-]{1,64}", user)
            and isinstance(sid, int) and sid > 0 and isinstance(at, int) and at > 0 and isinstance(p.get("media"), list)): continue
    if tag("post|%d" % sid, 24) in weg: continue   # ausgeblendet oder „minderjährig“: gar nicht erst kopieren
    ms = []
    for m in p["media"][:10]:
        if not isinstance(m, dict) or m.get("mime") not in EXT or not isinstance(m.get("mid"), int) or not isinstance(m.get("path"), str): continue
        b = read_safe(m["path"])
        if b is None or not magic_ok(m["mime"], b) or total + len(b) > TOTAL: continue
        total += len(b)
        name = tag("media|%d|%s" % (m["mid"], hashlib.sha256(b).hexdigest()), 32) + "." + EXT[m["mime"]]
        dst = out + "/m/" + name
        if not os.path.exists(dst):
            tmp = dst + ".tmp"
            with open(tmp, "wb") as f: f.write(b)
            own(tmp, 0o640); os.replace(tmp, dst); new += 1
        keep.add(name)
        w, h = m.get("w"), m.get("h")
        ms.append({"f": name, "mime": m["mime"], "w": w if isinstance(w, int) and 0 <= w <= 20000 else 0, "h": h if isinstance(h, int) and 0 <= h <= 20000 else 0, "alt": txt(m.get("alt"), 1000)})
    if ms: posts.append({"id": tag("post|%d" % sid, 24), "sub": sub, "user": user, "name": txt(p.get("name"), 80), "caption": txt(p.get("caption"), 2200), "at": at, "media": ms})
try: hold(set(p["id"] for p in posts), prev, li)
except Exception as e: print("Aufbewahren fehlgeschlagen: %r" % e, file=sys.stderr)
write_index(posts)
print(json.dumps({"posts": len(posts), "media": len(keep), "neu": new, "weg": sweep(keep)}))'
dr_strip_env() {   # Schlüssel der zwei Verbraucher (bleiben, solange gültig) + Export-Ordner; neuer Bot-Schlüssel → Bot neu starten (liest ihn beim Start)
    # shellcheck disable=SC2034   # über save_kv geschrieben
    local STRIP_WEB_KEY STRIP_BOT_KEY GN_STRIP_KEY neu=0
    STRIP_WEB_KEY=$(sed -n "s/^STRIP_WEB_KEY='\\([A-Za-z0-9]*\\)'\$/\\1/p" "$DR_STRIP_ENV" 2>/dev/null | tail -n 1) || STRIP_WEB_KEY=""
    STRIP_BOT_KEY=$(sed -n "s/^STRIP_BOT_KEY='\\([A-Za-z0-9]*\\)'\$/\\1/p" "$DR_STRIP_ENV" 2>/dev/null | tail -n 1) || STRIP_BOT_KEY=""
    [[ "$STRIP_WEB_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] || { STRIP_WEB_KEY=$(rand 64); neu=1; }
    [[ "$STRIP_BOT_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] && [ "$STRIP_BOT_KEY" != "$STRIP_WEB_KEY" ] || { STRIP_BOT_KEY=$(rand 80); neu=1; }   # andere Länge als der Web-Schlüssel
    [[ "$STRIP_WEB_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] && [[ "$STRIP_BOT_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] && [ "$STRIP_WEB_KEY" != "$STRIP_BOT_KEY" ] || die "GhostStrip-Schlüssel ließen sich nicht erzeugen."
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$DR_STRIP_ENV.neu" STRIP_WEB_KEY STRIP_BOT_KEY ) || die "GhostStrip-Schlüssel nicht geschrieben."
    chown root:"${APP_USER:-root}" "$DR_STRIP_ENV.neu" 2>/dev/null || true; chmod 640 "$DR_STRIP_ENV.neu"; mv -f "$DR_STRIP_ENV.neu" "$DR_STRIP_ENV"
    GN_STRIP_KEY=$STRIP_BOT_KEY
    ( umask 077; save_kv "$DR_STRIP_BOT_ENV.neu" GN_STRIP_KEY ) || die "GhostStrip-Schlüssel (Bot) nicht geschrieben."
    if id -u "$DR_STRIP_BOT_USER" >/dev/null 2>&1; then chown root:"$DR_STRIP_BOT_USER" "$DR_STRIP_BOT_ENV.neu" 2>/dev/null || true; chmod 640 "$DR_STRIP_BOT_ENV.neu"
    else chmod 600 "$DR_STRIP_BOT_ENV.neu"; fi
    mv -f "$DR_STRIP_BOT_ENV.neu" "$DR_STRIP_BOT_ENV"
    install -d -m 0750 "$DR_STRIP_DIR"; chown root:"${APP_USER:-root}" "$DR_STRIP_DIR" 2>/dev/null || true
    if [ "$neu" = 1 ] && [ "${HAS_SYSTEMD:-1}" = 1 ]; then systemctl try-restart ghostnode-bot >/dev/null 2>&1 || true; fi
    ok "GhostStrip: Schlüssel für NSFW-Seite und Bot in $DR_STRIP_ENV (0640, nur root + Webseite) und $DR_STRIP_BOT_ENV (nur root + Bot)"
}
dr_strip_leeren() {   # dr_strip_leeren GRUND – leerer Index, alle Bilder weg (Not-Aus, aus, Fehler)
    [ -d "$DR_STRIP_DIR" ] || install -d -m 0750 "$DR_STRIP_DIR"
    GN_STRIP_LISTEN=${PXF_HOME:-/nonexistent}/strip-listen python3 -I -c "$DR_STRIP_PY" leeren "$DR_STRIP_DIR" "${APP_USER:-}" "$1" > /dev/null 2>>"$PXF_LOG" || warn "GhostStrip: Index ließ sich nicht leeren ($DR_STRIP_DIR) – die Webseite nimmt ihn nach 10 min ohnehin nicht mehr an."
    return 0
}
dr_web_in() { ( cd /tmp && setsid -w runuser -u "$APP_USER" -- "$@" ) 200>&- 9>&- 7>&-; }   # wie pxf_web, aber mit stdin
dr_strip_py() {   # dr_strip_py AKTION [Argumente …] – das Python-Werkzeug mit den gemerkten Dateien
    local akt=$1; shift
    GN_STRIP_LISTEN=$PXF_HOME/strip-listen GN_STRIP_IDS=$PXF_HOME/strip-ids GN_STRIP_GESPERRT=$PXF_HOME/strip-gesperrt GN_STRIP_ERLEDIGT=$PXF_HOME/strip-erledigt \
        python3 -I -c "$DR_STRIP_PY" "$akt" "$@" 2>>"$PXF_LOG"
}
dr_strip_halten() {   # stdin = Meldungen → Webseite (mit dem Stand hier; $1 = 1: auch „gelöscht“ bestätigen); ihre Listen werden gemerkt. 1 = nicht erreicht
    local out listen meld
    meld=$(dr_strip_py stand "$DR_STRIP_DIR" "${APP_USER:-}" "$DR_STRIP_BEWEIS" "${1:-0}") || return 1
    out=$(dr_web_in timeout 60 php "$WEB_DIR/$PXF_TOOL" strip-meldungen 2>/dev/null <<<"$meld") || return 1
    listen=$(printf '%s' "$out" | python3 -I -c 'import json,re,sys
j=json.load(sys.stdin)
assert j.get("v")==1 and j.get("ok") is True
l={}
j.setdefault("freigegeben",[])
for k in ("halten","nie","quelle","loeschen","beweis","freigegeben"):
    assert isinstance(j.get(k),list) and all(isinstance(x,str) and re.fullmatch(r"[0-9a-f]{24}",x) for x in j[k])
    l[k]=j[k]
print(json.dumps(l))' 2>/dev/null) || return 1
    ( umask 077; printf '%s\n' "$listen" > "$PXF_HOME/strip-listen.neu" ) && mv -f "$PXF_HOME/strip-listen.neu" "$PXF_HOME/strip-listen" || return 1
    dr_strip_py vergessen "$DR_STRIP_DIR" "${APP_USER:-}" || true
}
dr_strip_act() { pxf_php_boot_in "$DR_STRIP_ACT" 2>>"$PXF_LOG" 7>&- | sed -n 's/^GNSTRIPACT=//p' | tail -n 1; }   # stdin = Auftrag
dr_strip_nach() {   # dr_strip_nach UID – handeln und, falls etwas zu bestätigen ist, gleich noch einmal an die Webseite
    local geloescht=0
    if dr_strip_quelle "$1"; then dr_strip_py freigeben "$DR_STRIP_DIR" "${APP_USER:-}" "$DR_STRIP_BEWEIS" && geloescht=1; fi
    [ "$(dr_strip_py offen "$DR_STRIP_DIR" "${APP_USER:-}")" != ja ] || dr_strip_halten "$geloescht" <<<'{}' || true
}
dr_strip_quelle() {   # dr_strip_quelle UID – an der Quelle verbergen/herstellen/löschen, was die Webseite genannt hat (nie bei Not-Aus); 1 = nicht gelungen
    local auftrag erg weg
    auftrag=$(dr_strip_py auftrag "$DR_STRIP_DIR" "${APP_USER:-}") || return 1
    case "$auftrag" in *'"archive": [], "restore": [], "paths": [], "delete": []'*) return 0 ;; esac
    erg=$(dr_strip_act <<<"$auftrag")
    case "$erg" in '{"ok":true,'*) ;; *) warn "GhostStrip: Handlung im Darkroom fehlgeschlagen (Protokoll: $PXF_LOG) – nächster Lauf."; return 1 ;; esac
    dr_strip_py erledigt "$DR_STRIP_DIR" "${APP_USER:-}" <<<"$erg" || return 1
    case "$erg" in *'"failed":[]'*) ;; *'"failed":['*) warn "GhostStrip: Nicht alle Dateien ließen sich im Darkroom löschen (Protokoll: $PXF_LOG) – nächster Lauf." ;; esac
    case "$erg" in *'"paths":[]'*) return 0 ;; esac
    install -d -m 0700 "$DR_STRIP_BEWEIS"
    weg=$(printf '%s' "$erg" | dr_strip_py sichern "$DR_STRIP_BEWEIS" "" "$PXF_DIR" "$1") || return 1
    case "$weg" in *'"delete": []'*) return 0 ;; esac
    erg=$(dr_strip_act <<<"$weg")   # erst nach der sicheren Ablage im Darkroom löschen
    case "$erg" in '{"ok":true,'*) dr_strip_py erledigt "$DR_STRIP_DIR" "${APP_USER:-}" <<<"$erg" || true ;; esac
}
dr_strip_subs() {   # Liste der Webseite → „AUS“ oder Komma-Liste (auch leer); Rückgabe 1 = nicht lesbar/ungültig
    local out
    out=$(pxf_web timeout 60 php "$WEB_DIR/$PXF_TOOL" strip-liste 2>/dev/null) || return 1
    printf '%s' "$out" | python3 -I -c 'import json,re,sys
j=json.load(sys.stdin)
assert j.get("v")==1 and j.get("ok") is True and isinstance(j.get("on"),bool) and isinstance(j.get("subs"),list)
assert all(isinstance(x,str) and re.fullmatch(r"[1-9][0-9]{0,11}",x) for x in j["subs"])
if len(sys.argv) > 1: open(sys.argv[1],"w").write("1" if j.get("ansicht") is True else "0")   # interne Ansicht an? (steuert das Meldeprotokoll)
print(",".join(j["subs"]) if j["on"] else "AUS")' ${PXF_HOME:+"$PXF_HOME/strip-ansicht"} 2>/dev/null
}
dr_strip_export() {   # dr_strip_export [auto] – Export jetzt (eigene Sperre; nie „die“: Fehler → leer, nächster Lauf versucht es erneut)
    dr_installed || return 0
    pxf_load
    [ -f "$PXF_DIR/artisan" ] || return 0
    install -d -m 0750 "$DR_STRIP_DIR"
    {   flock -n 7 || return 0
        local subs res uid meld
        if [ -f "$PXF_HOME/panik-down" ]; then dr_strip_leeren panik; return 0; fi
        [ -f "$DR_STRIP_ENV" ] || { dr_strip_leeren schluessel; return 0; }
        { want web && [ -f "$WEB_DIR/$PXF_TOOL" ]; } || { dr_strip_leeren webseite; return 0; }
        subs=$(dr_strip_subs) || { dr_strip_trigger auto; [ "${1:-}" = auto ] || warn "GhostStrip: Liste der Webseite nicht lesbar – Index geleert."; dr_strip_leeren liste; return 0; }
        dr_strip_trigger auto
        if [ "$subs" = AUS ] || [ -z "$subs" ]; then   # nichts zu exportieren – Meldeprotokoll, Fristen und Handlungen an der Quelle laufen trotzdem
            meld='{}'
            if uid=$(id -u "$PXF_USER" 2>/dev/null); then
                res=$(pxf_php_boot_in "$DR_STRIP_PHP" <<<"" 2>>"$PXF_LOG" 7>&-) || res=""
                res=$(sed -n 's/^GNSTRIP=//p' <<<"$res" | tail -n 1)
                case "$res" in '{"ok":true,'*) meld=$(printf '%s' "$res" | dr_strip_py melden "$DR_STRIP_DIR" "${APP_USER:-}" "$PXF_DIR" "$uid" "$PXF_HOME/strip-salt") || meld='{}' ;; esac
            fi
            dr_strip_halten <<<"$meld" || true
            [ -z "${uid:-}" ] || dr_strip_nach "$uid"
            if [ "$subs" = AUS ]; then dr_strip_leeren aus; else dr_strip_leeren leer; fi
            return 0
        fi
        res=$(pxf_php_boot_in "$DR_STRIP_PHP" <<<"$subs" 2>>"$PXF_LOG" 7>&-) || res=""   # Liste über stdin (nicht in argv)
        res=$(sed -n 's/^GNSTRIP=//p' <<<"$res" | tail -n 1)
        case "$res" in '{"ok":true,'*) ;; *) warn "GhostStrip: Darkroom-Abfrage fehlgeschlagen (Protokoll: $PXF_LOG) – Index geleert."; dr_strip_leeren fehler; return 0 ;; esac
        [ -f "$PXF_HOME/panik-down" ] && { dr_strip_leeren panik; return 0; }   # Not-Aus während der Abfrage
        uid=$(id -u "$PXF_USER" 2>/dev/null) || { dr_strip_leeren fehler; return 0; }
        meld=$(printf '%s' "$res" | dr_strip_py melden "$DR_STRIP_DIR" "${APP_USER:-}" "$PXF_DIR" "$uid" "$PXF_HOME/strip-salt") || meld='{}'
        dr_strip_halten <<<"$meld" || { [ "${1:-}" = auto ] || warn "GhostStrip: Meldungen ließen sich nicht an die Webseite geben – nächster Lauf."; }
        dr_strip_nach "$uid"
        if ! printf '%s' "$res" | GN_STRIP_SUBS=$subs dr_strip_py bauen "$DR_STRIP_DIR" "${APP_USER:-}" "$PXF_DIR" "$uid" "$PXF_HOME/strip-salt" > "$PXF_HOME/.strip.out"; then
            warn "GhostStrip: Export fehlgeschlagen (Protokoll: $PXF_LOG) – Index geleert."; dr_strip_leeren fehler; return 0
        fi
        [ "${1:-}" = auto ] || ok "GhostStrip: $(cat "$PXF_HOME/.strip.out" 2>/dev/null)"
    } 7>"$PXF_HOME/.strip.lock"
    return 0
}
dr_strip_trigger_sql() {   # Meldeprotokoll: nur Nummern, Art, Zeit – keine Inhalte; überlebt das Löschen von Beitrag und Meldung
    # Der Handler fängt Fehler im Trigger ab (geänderte Spalten, fehlende Tabelle): das Melden selbst darf nie daran scheitern.
    local u=${DR_STRIP_DEFINER:-root@localhost}
    sed "s/@DEFINER@/\`${u%@*}\`@\`${u#*@}\`/" <<'EOF'
CREATE TABLE IF NOT EXISTS gn_report_log (rid BIGINT UNSIGNED NOT NULL PRIMARY KEY, sid BIGINT UNSIGNED NOT NULL, profile_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    type VARCHAR(40) NOT NULL DEFAULT '', created_at DATETIME NOT NULL);
DELIMITER //
CREATE OR REPLACE DEFINER=@DEFINER@ TRIGGER gn_report_log_ai AFTER INSERT ON reports FOR EACH ROW
BEGIN
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
    INSERT IGNORE INTO gn_report_log (rid, sid, profile_id, type, created_at)
    SELECT NEW.id, s.id, s.profile_id, LEFT(NEW.type, 40), NOW() FROM statuses s
    WHERE s.id = NEW.object_id AND NEW.object_type IN ('App\\Status', 'App\\Models\\Status') AND NEW.type IN ('underage', 'violence', 'terrorism', 'abusive');
END//
DELIMITER ;
EOF
}
dr_strip_db() { mysql --protocol=socket -uroot -N "$@"; }
dr_strip_trigger_da() { [ "$(dr_strip_db -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$1' AND trigger_name = 'gn_report_log_ai'" 2>/dev/null)" = 1 ]; }
dr_strip_trigger_mangel() {   # dr_strip_trigger_mangel DB → Grund, warum der Trigger nicht (mehr) sicher ist ('' = in Ordnung)
    local db=$1 u=${DR_STRIP_DEFINER:-root@localhost} c n
    for c in statuses.id statuses.profile_id reports.id reports.object_id reports.object_type reports.type; do
        n=$(dr_strip_db -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '$db' AND table_name = '${c%.*}' AND column_name = '${c#*.}'" 2>/dev/null) || n=""
        [ "$n" = 1 ] || { echo "Spalte $c fehlt"; return 0; }
    done
    n=$(dr_strip_db -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '$db' AND table_name = 'gn_report_log' AND column_name IN ('rid','sid','profile_id','type','created_at')" 2>/dev/null) || n=""
    [ "$n" = 5 ] || [ "$n" = 0 ] || { echo "Tabelle gn_report_log ist unvollständig"; return 0; }
    # ein Trigger, dessen Konto fehlt, ließe jede Meldung scheitern – der Handler greift dann nicht
    n=$(dr_strip_db -e "SELECT COUNT(*) FROM mysql.user WHERE User = '${u%@*}' AND Host = '${u#*@}'" 2>/dev/null) || n=""
    [ "$n" = 1 ] || echo "Datenbank-Konto $u fehlt"
}
# Nur solange die interne Ansicht an ist ($PXF_HOME/strip-ansicht, von der Webseite): sonst liest niemand das Protokoll – dann kein Trigger.
# „auto“ (jeder Export-Lauf): prüfen, still bleiben, solange alles stimmt. Fehlende Rechte/geänderte Tabellen → melden, Betrieb geht weiter.
dr_strip_trigger() {   # dr_strip_trigger [auto]
    dr_installed || return 0
    local db=${PXF_DB_NAME:-darkroom} err="" da=0 rc=0 grund
    [[ "$db" =~ ^[A-Za-z0-9_]{1,64}$ ]] && [[ "${DR_STRIP_DEFINER:-root@localhost}" =~ ^[A-Za-z0-9_]{1,32}@[A-Za-z0-9_.%-]{1,60}$ ]] || return 0
    [ "${1:-}" = auto ] || dr_strip_subs >/dev/null 2>&1 || true   # Stand der Ansicht frisch holen
    dr_strip_trigger_da "$db" && da=1
    if [ "$(cat "$PXF_HOME/strip-ansicht" 2>/dev/null)" != 1 ]; then
        [ "$da" = 0 ] || { dr_strip_db "$db" -e 'DROP TRIGGER IF EXISTS gn_report_log_ai' >/dev/null 2>&1 && ok "GhostStrip: Meldeprotokoll entfernt (interne Ansicht ist aus)"; } || true
        return 0
    fi
    grund=$(dr_strip_trigger_mangel "$db")
    if [ -z "$grund" ]; then
        [ "${1:-}" != auto ] || [ "$da" = 0 ] || [ "$(dr_strip_db -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db' AND table_name = 'gn_report_log'" 2>/dev/null)" != 1 ] || return 0
        err=$(dr_strip_trigger_sql | mysql --protocol=socket -uroot "$db" 2>&1) || rc=$?
        if [ "$rc" = 0 ] && dr_strip_trigger_da "$db"; then ok "GhostStrip: Meldeprotokoll in der Datenbank aktiv"; return 0; fi
        grund="$(printf '%s' "$err" | tail -n 1 | cut -c1-200) (bei aktivem Binärprotokoll braucht root das Recht SUPER bzw. log_bin_trust_function_creators=1)"
    fi
    dr_strip_db "$db" -e 'DROP TRIGGER IF EXISTS gn_report_log_ai' >/dev/null 2>&1 || true   # nie einen kaputten Trigger stehen lassen
    [ "${1:-}" = auto ] && [ "$da" = 0 ] || warn "GhostStrip: Meldeprotokoll nicht aktiv – der Betrieb läuft weiter; wird ein gemeldeter Beitrag sofort gelöscht, kann die Meldung verloren gehen. Grund: $grund"
    return 0
}
dr_strip_wache() {   # aus der Not-Aus-Wache (jede Minute): Not-Aus sofort leeren, sonst Export höchstens alle $DR_STRIP_EVERY s
    dr_installed && [ -f "$DR_STRIP_ENV" ] || return 0
    dr_strip_py putzen "$DR_STRIP_DIR" "${APP_USER:-}" || true   # aufbewahrte Kopien räumen – auch wenn der Export gerade nicht läuft
    if [ -f "$PXF_HOME/panik-down" ]; then dr_strip_export auto; return 0; fi
    local t; t=$(stat -c %Y "$DR_STRIP_DIR/index.json" 2>/dev/null || echo 0)
    [ $(( $(date +%s) - t )) -ge "$DR_STRIP_EVERY" ] || [ "$WEB_DIR/data/strip-jetzt" -nt "$DR_STRIP_DIR/index.json" ] || return 0
    dr_strip_export auto
}
dr_strip_cmd() {   # ghostnode darkroom strip [status|export]
    dr_installed || die "Darkroom ist hier nicht eingerichtet."
    case "${1:-status}" in
        export) dr_strip_export ;;
        status) ;;
        *) die "Aufruf: ghostnode darkroom strip [status|export]" ;;
    esac
    pxf_load
    local t; t=$(stat -c %Y "$DR_STRIP_DIR/index.json" 2>/dev/null || echo 0)
    echo "  GhostStrip:  $([ -f "$DR_STRIP_ENV" ] && echo "Schlüssel da ($DR_STRIP_ENV)" || echo 'Schlüssel fehlen – ghostnode darkroom update')$([ "$t" -gt 0 ] && echo " · letzter Export vor $(( $(date +%s) - t )) s")"
    python3 -I -c 'import json,sys
try:
    d=json.load(open(sys.argv[1])); print("  Index:       %d Beiträge%s" % (len(d.get("posts",[])), (" (leer: " + d["aus"] + ")") if d.get("aus") else ""))
except Exception: print("  Index:       keiner")' "$DR_STRIP_DIR/index.json"
    echo "  Ein/aus und Vorschau in Discord: nur die Besitzerin (Zentrale → Server → 🔞 Darkroom)."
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
        strip) dr_run dr_strip_cmd "${ARGS[1]:-}" ;;   # 🔞 GhostStrip: Stand bzw. Export jetzt
        regeln) declare -F rz_cmd >/dev/null || die "Modul gn-regeln fehlt (server/module/73-regeln.sh)."; dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run rz_cmd darkroom ;;   # 📜 nur 18+-Regeln (Block „gn-regeln“)
        css) dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run pxf_css_cmd ;;   # eigene CSS (bleibt bei update/einstellen gesetzt)
        einstellen|settings) dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run pxf_einstellen ;;   # 🧩 Registrierung + Grenzen (nie Föderation, nie die Sperre)
        benutzer|pflege|zahlen) declare -F dst_cmd >/dev/null || die "Modul gn-dienste fehlt (server/module/70-dienste.sh)."; dr_installed || die "Darkroom ist hier nicht eingerichtet."; dr_run dst_cmd darkroom "${ARGS[@]}" ;;   # 🧩 Block „gn-dienste“ (keine Domain-Sperren: Föderation immer aus)
        *) die "Aufruf: ghostnode darkroom [status|install|update [--domain=darkroom.D] [--bild-mb=15] [--video-mb=50] [--registrierung=aus|pruefung|offen] [--sperre=hart|weich]|sperre [hart|weich]|strip [status|export]|css [zeigen|datei PFAD|entfernen]|einstellen [--registrierung=…] [--bild-mb=…] [--video-mb=…] [--bio=…] [--name=…] [--bildtext=…] [--album=…] [--import=an|aus]|zahlen|benutzer suche TEXT|rolle NAME admin|keine|sperren|entsperren|bestaetigen|freigeben NAME|antraege|pflege cache|medien|sync|passwort NAME|backup|regeln|remove [--daten-loeschen]|logs]" ;;
    esac
}
# <<< gn-darkroom
