# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-sso: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-sso (Superuser → Admin in Panel/Mastodon, GhostNode-Anmeldung als Standard – Tests: tools/tests/sso_root_test.sh)
# Wer auf der Webseite Superuser ist (/etc/ghostnode/superusers, „ghostnode superuser @name“), wird im Gameserver-Panel „Root Admin“
# und in Mastodon „Admin“ – aber nur das Konto, das über „Mit GhostNode anmelden“ mit genau diesem Webseiten-Konto verknüpft ist
# (OIDC-„sub“ = Konto-Nummer der Webseite, inc/modules/oidc.php). Entzogen wird nur, was dieser Abgleich selbst vergeben hat
# (Liste in /etc/ghostnode/sso-admin-<dienst>.json, 0600 root). Das lokale Panel-Konto „admin“ und Mastodon-„Owner“ bleiben unberührt.
# Läuft bei „ghostnode pelican|mastodon update“, nach „ghostnode superuser …“ und alle 10 Minuten über den Agent.
# Pixelfed + 🔞 Darkroom (is_admin, Block gn-pixelfed: pxf_admin_sync) gleichen im eigenen 10-min-Zugangs-Abgleich ab – hier zusätzlich sofort;
# 💬 GhostChat (Synapse-Admin, Block gn-matrix: mx_sync) ebenso im 5-min-Abgleich.
sso_superusers_text() { if [ -f "$CONF_DIR/superusers" ]; then grep -v '^[[:space:]]*\(#\|$\)' "$CONF_DIR/superusers" || true; fi; }
sso_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/sso-admin.php" "$@") 200>&- 9>&-; }   # Sperren (fd 200/9) erbt das Werkzeug nie
sso_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/sso-admin.php" ]; }
sso_subs() {   # sso_subs DIENST → Komma-Liste der „sub“ aller Superuser mit dem Recht des Dienstes (Rückgabe 1 = Webseite nicht erreichbar)
    local out
    out=$(sso_superusers_text | sso_web_tool subs "--dienst=$1" 2>/dev/null) || return 1
    printf '%s' "$out" | python3 -I -c 'import sys,json,re; d=json.load(sys.stdin)["subs"]; print(",".join(sorted({str(v) for v in d.values() if re.fullmatch(r"\d{1,12}", str(v))})))' 2>/dev/null
}
sso_state_get() { local f=$CONF_DIR/sso-admin-$1.json; if [ -s "$f" ]; then cat "$f"; else echo "$2"; fi; }
sso_state_put() { local f=$CONF_DIR/sso-admin-$1.json; ( umask 077; printf '%s\n' "$2" > "$f.tmp" ); chmod 600 "$f.tmp"; chown root:root "$f.tmp" 2>/dev/null || true; mv -f "$f.tmp" "$f"; }
sso_result() { printf '%s\n' "$1" | sed -n 's/^GNSYNC=\({.*}\)[[:space:]]*$/\1/p' | tail -1; }   # JSON hinter „GNSYNC=“
sso_json() {   # sso_json JSON SCHLÜSSEL → Wert (Liste/Objekt als JSON, Zahl als Anzahl mit „#“)
    python3 -I -c 'import sys,json
d=json.loads(sys.argv[1]); k=sys.argv[2]
if k.startswith("#"): print(len(d.get(k[1:]) or []))
else: print(json.dumps(d.get(k, []), separators=(",", ":")))' "$1" "$2" 2>/dev/null
}
sso_valid() { python3 -I -c 'import sys,json; d=json.loads(sys.argv[1]); assert isinstance(d, dict) and all(k in d for k in ("managed","granted","revoked","admins"))' "$1" 2>/dev/null; }

# Panel (Laravel, im gestarteten Panel über pel_php_boot): Rolle „Root Admin“ (Pelican rc.4: app/Models/Role.php ROOT_ADMIN, Spatie-Rollen),
# Verknüpfung users.oauth->ghostnode = sub (OAuthService::linkUser). Nie die letzte Root-Admin-Rolle entziehen.
PEL_ADMIN_SYNC_PHP='$want = array_values(array_filter(explode(",", (string)getenv("GN_SUBS")), fn($s) => (bool)preg_match("/^[0-9]{1,12}$/", $s)));
$prev = array_values(array_map("intval", (array)(json_decode((string)getenv("GN_PREV"), true) ?: [])));
$role = App\Models\Role::getRootAdmin();
$managed = []; $granted = []; $revoked = []; $admins = [];
foreach ($want as $sub) {
    $u = App\Models\User::query()->whereJsonContains("oauth->ghostnode", $sub)->first();
    if (!$u) continue;
    if ($u->isRootAdmin()) { if (in_array((int)$u->id, $prev, true)) $managed[] = (int)$u->id; $admins[] = $sub; continue; }
    $u->assignRole($role); $managed[] = (int)$u->id; $granted[] = $sub; $admins[] = $sub;
}
foreach ($prev as $id) {
    if (in_array($id, $managed, true)) continue;
    $u = App\Models\User::find($id);
    if (!$u || !$u->isRootAdmin()) continue;
    if ($u->isLastRootAdmin()) { $managed[] = $id; continue; }
    $u->removeRole($role); $revoked[] = (string)(($u->oauth ?? [])["ghostnode"] ?? "");
}
echo PHP_EOL, "GNSYNC=", json_encode(["managed" => $managed, "granted" => $granted, "revoked" => $revoked, "admins" => $admins]), PHP_EOL;'
pel_admin_sync() {   # → 0 abgeglichen/nichts zu tun, 1 Fehler (nichts verändert am Zustand)
    pel_installed || return 0
    pel_load
    [ "${PEL_SSO:-0}" = 1 ] || return 0
    sso_web_ok || return 0
    local subs prev out res
    subs=$(sso_subs pelican) || { warn "Panel-Admin für Superuser: Webseite nicht erreichbar – übersprungen."; return 1; }
    prev=$(sso_state_get pelican '{"managed":[],"granted":[],"revoked":[],"admins":[]}')
    out=$(pel_php_boot "$PEL_ADMIN_SYNC_PHP" GN_SUBS="$subs" GN_PREV="$(sso_json "$prev" managed)" 2>&1) || true
    res=$(sso_result "$out")
    sso_valid "$res" || { warn "Panel-Admin für Superuser: Abgleich im Panel fehlgeschlagen (Protokoll: $PEL_DIR/storage/logs/)."; return 1; }
    sso_state_put pelican "$res"
    printf '%s' "$res" | sso_web_tool log --dienst=pelican >/dev/null 2>&1 || true
    pel_state
    ok "Panel-Admin für Superuser: $(sso_json "$res" '#admins') Admin(s) über GhostNode · $(sso_json "$res" '#granted') vergeben · $(sso_json "$res" '#revoked') entzogen"
}
pel_sso_cmd() {   # ghostnode pelican sso [an|aus|status]
    pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"
    pel_load
    case "${1:-status}" in
        status) echo "Anmeldung im Panel: $(pel_sso_auto_on && echo 'nur GhostNode (automatisch) – Notzugang https://'"$PEL_HOST"'/login?lokal=1' || { [ "${PEL_SSO:-0}" = 1 ] && echo 'GhostNode + eigene (Knopf auf der Login-Seite)' || echo 'nur eigene Panel-Konten (GhostNode nicht eingerichtet)'; })"
            echo "  Superuser = Panel-Admin (über GhostNode-Anmeldung): $(sso_json "$(sso_state_get pelican '{}')" '#admins') verknüpft · ändern: ghostnode pelican sso an|aus" ;;
        an|aus)
            [ "$1" = an ] && [ "${PEL_SSO:-0}" != 1 ] && die "„Mit GhostNode anmelden“ ist im Panel nicht eingerichtet – zuerst: ghostnode pelican update"
            local want_v; want_v=$([ "$1" = an ] && echo 1 || echo 0)
            PEL_SSO_AUTO=$want_v; pel_save; pel_nginx; pel_state
            ok "Panel-Anmeldung: $([ "$want_v" = 1 ] && echo 'nur GhostNode (automatisch) · Notzugang /login?lokal=1' || echo 'GhostNode + eigene (normale Login-Seite)')" ;;
        *) die "Aufruf: ghostnode pelican sso [an|aus|status]" ;;
    esac
}
sso_cmd() {   # ghostnode sso [status|admin-sync]
    case "${ARGS[0]:-status}" in
        admin-sync|abgleich)
            exec 9>/run/ghostnode-sso-sync.lock 2>/dev/null || exec 9>"$CONF_DIR/.sso-sync.lock"
            flock -n 9 || { ok "Abgleich läuft schon."; return 0; }
            local rc=0
            pel_admin_sync || rc=1
            if declare -F mstdn_admin_sync >/dev/null; then mstdn_admin_sync || rc=1; fi
            if declare -F pxf_admin_sync_now >/dev/null; then pxf_admin_sync_now || rc=1; fi   # 📸 Pixelfed (sonst im 10-min-Zugangs-Abgleich)
            if declare -F dr_run >/dev/null; then dr_run pxf_admin_sync_now || rc=1; fi       # 🔞 Darkroom (nur mit darkroom.access + Verified 18+)
            if declare -F mx_admin_sync_now >/dev/null; then mx_admin_sync_now || rc=1; fi    # 💬 GhostChat (sonst im 5-min-Zugangs-Abgleich)
            return $rc ;;
        status) pel_installed && pel_sso_cmd status; if mstdn_installed; then mstdn_sso_cmd status; fi; return 0 ;;
        *) die "Aufruf: ghostnode sso [status|admin-sync]" ;;
    esac
}
# <<< gn-sso
