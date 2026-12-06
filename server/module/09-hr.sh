# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-hr: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-hr (HypeRate-Relay)
setup_hr() {
    step "HypeRate-Weiterleitung ($HR_HOST)"
    if [ "$RUN_MODE" = egg ]; then
        nginx_site ghostnode-hr "$HR_HOST" "$HR_UPSTREAM" sse
        ok "läuft in Pterodactyl (Egg „GhostNode HypeRate-Weiterleitung“, Zuweisung $HR_UPSTREAM) → https://$HR_HOST"
        return 0
    fi
    local dir=/opt/ghostnode/hyperate-relay src=/opt/ghostnode/src/vrc_nexus rc=0
    install -d -m 0755 /opt/ghostnode /opt/ghostnode/src "$dir"
    svc_user gn-hr   # 9.4: eigener Benutzer, Code gehört root
    if [ -d "$src/.git" ]; then gn_git_update "$src" || rc=$?; [ "$rc" = 0 ] || warn "vrc_nexus nicht aktualisiert: $GN_GIT_INFO – alte Version bleibt."
    else
        rm -rf "$src"
        git clone -q --depth 1 --filter=blob:none --sparse "$REPO_NEXUS" "$src" || die "HypeRate-Weiterleitung konnte nicht geholt werden ($REPO_NEXUS)."
        git_v "$src" sparse-checkout set apps/hyperate-relay
    fi
    code_perms "$src"
    install -o root -g root -m 0644 "$src/apps/hyperate-relay/app.js" "$src/apps/hyperate-relay/package.json" "$dir/"
    code_perms "$dir"
    save_kv "$CONF_DIR/hr.env" HYPERATE_API_KEY; printf 'PORT=%s\nHOST=127.0.0.1\n' "$HR_PORT" >> "$CONF_DIR/hr.env"; chmod 600 "$CONF_DIR/hr.env"
    need_port "$HR_PORT" node
    write_unit ghostnode-hr "GhostNode HypeRate-Weiterleitung" "$dir" app.js "$CONF_DIR/hr.env" gn-hr
    proxy_vhost ghostnode-hr "$HR_HOST" "$HR_PORT" sse
    [ -n "${HYPERATE_API_KEY:-}" ] || warn "Kein HypeRate-Key – die Weiterleitung läuft, verbindet sich aber nicht (später: $0 secrets)."
    svc enable ghostnode-hr; svc restart ghostnode-hr
    ok "läuft auf 127.0.0.1:$HR_PORT → https://$HR_HOST"
}
# <<< gn-hr
