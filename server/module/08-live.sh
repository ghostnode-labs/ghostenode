# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-live: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-live (Live-Dienst: Fernsteuerung in Echtzeit, nexus-live)
setup_live() {
    step "Live-Dienst (Fernsteuerung in Echtzeit, https://$DOMAIN/live/)"
    local dir=/opt/ghostnode/live src=/opt/ghostnode/src/vrc_nexus rc=0
    install -d -m 0755 /opt/ghostnode /opt/ghostnode/src "$dir"
    svc_user gn-live   # 9.4: eigener Benutzer, Code gehört root
    if [ -d "$src/.git" ]; then git_v "$src" sparse-checkout add apps/nexus-live 2>/dev/null || true; gn_git_update "$src" || rc=$?; [ "$rc" = 0 ] || warn "vrc_nexus nicht aktualisiert: $GN_GIT_INFO – alte Version bleibt."
    else
        git clone -q --depth 1 --filter=blob:none --sparse "$REPO_NEXUS" "$src" || die "Live-Dienst konnte nicht geholt werden ($REPO_NEXUS)."
        git_v "$src" sparse-checkout set apps/hyperate-relay apps/nexus-live
    fi
    code_perms "$src"
    [ -f "$src/apps/nexus-live/live.js" ] || { warn "apps/nexus-live fehlt im Repo – Live-Dienst übersprungen (App nutzt den Briefkasten)."; return 0; }
    install -o root -g root -m 0644 "$src/apps/nexus-live/live.js" "$src/apps/nexus-live/package.json" "$dir/"
    code_perms "$dir"
    local PORT=$LIVE_PORT HOST=127.0.0.1 SITE_BACKEND="http://127.0.0.1:$BACKEND_PORT" SITE_HOST="$DOMAIN"
    save_kv "$CONF_DIR/live.env" LIVE_SECRET PORT HOST SITE_BACKEND SITE_HOST; chmod 600 "$CONF_DIR/live.env"
    need_port "$LIVE_PORT" node
    write_unit ghostnode-live "GhostNode Live (Echtzeit für VRC Nexus)" "$dir" live.js "$CONF_DIR/live.env" gn-live
    svc enable ghostnode-live; svc restart ghostnode-live
    ok "läuft auf 127.0.0.1:$LIVE_PORT → wss://$DOMAIN/live/ws"
}
# <<< gn-live
