# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-pelsub: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-pelsub (eigenes Panel-Plugin „GhostNode Subuser Picker“ – Tests: tools/tests/pelsub_root_test.sh)
# Server → Benutzer → „Vorhandenes Konto hinzufügen“: Unterbenutzer aus vorhandenen Panel-Konten wählen (Suche nach Benutzername,
# ohne E-Mail-Adressen; Rechte-Prüfung und Anlage bleiben Pelicans eigene). Quelle server/pelican-plugins/ghostnode-subusers →
# $PEL_DIR/plugins/ghostnode-subusers. Wie der GhostNode-Look ohne „p:plugin:install“ (kein Composer, kein Build, keine Migration):
# „aktiviert“ ist nur meta.status in seiner plugin.json. plugins/ bleibt bei Panel-Updates erhalten (pel_panel_files), pel_install
# spielt die Quelle bei jedem „ghostnode update“ neu ein. Startet das Panel danach nicht → Plugin wieder weg (Pelicans Dialog bleibt).
PELSUB_ID=ghostnode-subusers
PELSUB_PROVIDER='GhostNode\\Subusers\\Providers\\GhostNodeSubusersPluginProvider'   # in PHP-"…": \\ → \
pelsub_src() { echo "${PELSUB_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/pelican-plugins/$PELSUB_ID}"; }
pelsub_dst() { echo "$PEL_DIR/plugins/$PELSUB_ID"; }
pelsub_off() {   # Plugin-Ordner weg (nur unserer) – Pelicans eigener „per E-Mail einladen“-Dialog bleibt
    local dst; dst=$(pelsub_dst)
    if [ -d "$dst" ]; then rm -rf "$dst"; pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi
    return 0
}
pelsub_loaded() {   # hat das Panel den ServiceProvider des Plugins wirklich geladen?
    local out; out=$(pel_php_boot 'echo PHP_EOL, "GNSUB=", $app->providerIsLoaded("'"$PELSUB_PROVIDER"'") ? "ok" : "fehlt", PHP_EOL;' 2>&1) || true
    grep -q '^GNSUB=ok' <<<"$out"
}
pelsub_json() {   # pelsub_json NEU ALT – plugin.json aus der Quelle + meta.status=enabled (vorhandene Meta-Werte wie load_order bleiben)
    python3 -I - "$1" "$2" <<'PY'
import json, sys
new = json.load(open(sys.argv[1], encoding='utf-8'))
if not isinstance(new, dict) or new.get('id') != 'ghostnode-subusers' or new.get('composer_packages'):
    sys.exit(1)
try:
    meta = json.load(open(sys.argv[2], encoding='utf-8')).get('meta') or {}
except Exception:
    meta = {}
meta['status'] = 'enabled'
meta['status_message'] = None
new['meta'] = meta
with open(sys.argv[1], 'w', encoding='utf-8') as f:
    json.dump(new, f, indent=4, ensure_ascii=False)
    f.write('\n')
PY
}
pelsub_apply() {   # pelsub_apply an|aus → 0 ok/aktuell, 1 nicht eingespielt (Panel läuft dann mit Pelicans eigenem Dialog)
    local mode=${1:-an} src dst tmp
    dst=$(pelsub_dst)
    if [ "$mode" = aus ]; then pelsub_off; ok "Panel: Konto-Auswahl für Unterbenutzer aus (nur Pelicans Einladung per E-Mail)"; return 0; fi
    src=$(pelsub_src)
    if [ ! -f "$src/plugin.json" ] || [ ! -f "$src/src/Providers/GhostNodeSubusersPluginProvider.php" ]; then
        warn "Plugin GhostNode Subuser Picker fehlt ($src) – übersprungen."; return 1
    fi
    if ! pel_boot_ok; then   # startet das Panel gerade nicht? Liegt es an einer alten Fassung des Plugins, kommt sie weg – sonst nichts anfassen
        if [ -d "$dst" ]; then pelsub_off; fi
        if ! pel_boot_ok; then warn "Panel startet schon ohne Konto-Auswahl nicht – Plugin übersprungen (erst das Panel reparieren: ghostnode pelican logs)."; return 1; fi
        warn "Panel startete mit der alten Fassung der Konto-Auswahl nicht – entfernt, neue Fassung wird geprüft."
    fi
    install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$PEL_DIR/plugins" "$PEL_HOME"
    tmp=$(mktemp -d "$PEL_HOME/$PELSUB_ID.XXXXXX") || return 1
    cp -a "$src/." "$tmp/"
    if ! pelsub_json "$tmp/plugin.json" "$dst/plugin.json"; then rm -rf "$tmp"; warn "plugin.json der Konto-Auswahl nicht lesbar – übersprungen."; return 1; fi
    if [ -d "$dst" ] && diff -rq "$tmp" "$dst" >/dev/null 2>&1; then
        rm -rf "$tmp"; ok "Panel: Konto-Auswahl für Unterbenutzer aktuell"; return 0
    fi
    chown -R "$PEL_USER:$PEL_USER" "$tmp"; chmod -R u+rwX,g+rX,g-w,o-rwx "$tmp"
    rm -rf "$dst"; mv "$tmp" "$dst"
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    if ! pel_boot_ok; then
        pelsub_off
        warn "Panel startete mit der Konto-Auswahl nicht – Plugin wieder entfernt, Pelicans eigener Dialog bleibt. Protokoll: $PEL_DIR/storage/logs/"
        return 1
    fi
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    if ! pelsub_loaded; then
        warn "Konto-Auswahl eingespielt, aber vom Panel nicht geladen (Panel → Admin → Plugins prüfen) – Pelicans eigener Dialog bleibt."
        return 1
    fi
    ok "Panel: Konto-Auswahl für Unterbenutzer aktiv (Server → Benutzer; ausschalten: ghostnode pelican subuser-picker aus)"
}
pelsub_cmd() {   # ghostnode pelican subuser-picker [an|aus]
    pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"
    pel_load
    case "${1:-}" in
        '') echo "Konto-Auswahl für Unterbenutzer im Panel: $([ "$PEL_SUBPICK" = 1 ] && echo an || echo aus)$([ "$PEL_SUBPICK" = 1 ] && [ ! -f "$(pelsub_dst)/plugin.json" ] && echo ' (nicht eingespielt)')  (ändern: ghostnode pelican subuser-picker an|aus)" ;;
        an|on) pelsub_apply an || exit 1; PEL_SUBPICK=1; pel_save ;;
        aus|off) pelsub_apply aus; PEL_SUBPICK=0; pel_save ;;
        *) die "Aufruf: ghostnode pelican subuser-picker [an|aus]" ;;
    esac
}
# <<< gn-pelsub
