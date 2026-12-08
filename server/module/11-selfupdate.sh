# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-selfupdate: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-selfupdate (Auto-Updater: Installer-Script selbst aktualisieren, GitHub-Release-Abfrage + SHA-256-Prüfung)
gh_latest() {   # gh_latest OWNER/REPO → Tag der neuesten Veröffentlichung
    curl -fsSL -m 20 -H 'Accept: application/vnd.github+json' "https://api.github.com/repos/$1/releases/latest" 2>/dev/null | python3 -c 'import sys,json
try: print(json.load(sys.stdin).get("tag_name",""))
except Exception: print("")' || true
}
gh_asset_sha256() {   # gh_asset_sha256 OWNER/REPO TAG DATEI → SHA-256 laut GitHub (Feld „digest“ der Veröffentlichung), leer wenn unbekannt
    curl -fsSL -m 20 -H 'Accept: application/vnd.github+json' "https://api.github.com/repos/$1/releases/tags/$2" 2>/dev/null | python3 -c 'import sys,json
try:
    for a in json.load(sys.stdin).get("assets",[]):
        if a.get("name")==sys.argv[1] and str(a.get("digest","")).startswith("sha256:"): print(a["digest"][7:].lower()); break
except Exception: pass' "$3" || true
}
sha256_ok() {   # sha256_ok DATEI ERWARTET → 0 wenn gleich (ERWARTET leer → 1)
    [ -n "$2" ] && [ "$(sha256sum "$1" | cut -d' ' -f1)" = "$(printf '%s' "$2" | tr 'A-F' 'a-f')" ]
}
self_update() {   # Auto-Updater: zuerst dieses Script selbst von GitHub holen, dann mit der neuen Fassung weitermachen
    local self_repo; self_repo=$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)
    if [ -z "${GN_SELF_UPDATED:-}" ] && [ -d "$self_repo/.git" ]; then
        step "Installer-Script aktualisieren"
        # 9.4: nur Fast-Forward auf eine gültig signierte Version (Schlüssel in $UPDATE_SIGNERS / $UPDATE_GPG_KEYS); ohne Schlüssel nur von Hand
        gpg_keys_import
        local rc=0; GN_GIT_PIN=installer gn_git_update "$self_repo" --hard || rc=$?   # ⬆️ oder per Passkey freigegebener Commit (Einmal-Pin des Root-Agents)
        case $rc in 0) ok "$GN_GIT_INFO" ;; 2) warn "Installer: $GN_GIT_INFO – weiter mit der vorhandenen Fassung." ;; *) warn "Script-Update fehlgeschlagen ($GN_GIT_INFO) – weiter mit der vorhandenen Fassung." ;; esac
        GN_SELF_UPDATED=1 GN_ALLOW_UNSIGNED=$GN_ALLOW_UNSIGNED exec bash "$(readlink -f "$0")" "$1" "${ARGS[@]}"
    fi
}
# <<< gn-selfupdate
