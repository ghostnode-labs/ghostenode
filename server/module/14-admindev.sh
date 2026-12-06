# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-admindev: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-admindev
# GhostNode Admin-App (Handy + Uhr): „ghostnode admin-geraet neu|liste|sperren“ – nur root (wie „ghostnode sshkey“), die Webseite muss
# dafür nicht offen sein. Den Einmal-Code legt die Webseite an (tools/admin-devices.php als Benutzer der Webseite; 10 Minuten, einmal
# verwendbar); hier nur Ausgabe: Code + QR-Code im Terminal (qrencode, falls installiert). Die App erzeugt ihren Schlüssel selbst
# (Android Keystore) – hier entstehen keine privaten Schlüssel, und die Webseite speichert nur den öffentlichen Teil.
admdev_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/admin-devices.php" "$@"); }
admdev_get() {   # admdev_get FELD < JSON → Wert (Listen mit Komma)
    python3 -I -c 'import sys, json
try: d = json.loads(sys.stdin.read() or "{}")
except Exception: d = {}
v = d.get(sys.argv[1], "") if isinstance(d, dict) else ""
print(",".join(map(str, v)) if isinstance(v, list) else v)' "$1"
}
cmd_admin_geraet() {   # ghostnode admin-geraet neu [@konto] [handy|uhr] [--name=…] [--tage=N] [--rechte=a,b] [--uhr-gefaehrlich] | liste [@konto] | sperren gnd_…
    local sub=${ARGS[0]:-liste} name="" kind=handy out err code uri a
    local -a pass=()
    want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."
    [ -f "${WEB_DIR:-/nonexistent}/tools/admin-devices.php" ] || die "tools/admin-devices.php fehlt – zuerst: ghostnode update"
    for a in "${ARGS[@]:1}"; do
        case "$a" in
            handy|phone) kind=handy ;;
            uhr|watch) kind=uhr ;;
            --name=*|--tage=*|--rechte=*|--uhr-gefaehrlich) pass+=("$a") ;;
            -*) die "Unbekannte Option: $a (ghostnode admin-geraet neu [@konto] [handy|uhr] [--name=…] [--tage=N] [--rechte=read,panic,…] [--uhr-gefaehrlich])" ;;
            *) [ -z "$name" ] && name=$a ;;
        esac
    done
    name=${name#@}
    case "$sub" in
        neu|new)
            if [ -z "$name" ]; then
                [ -t 0 ] || die "Aufruf: ghostnode admin-geraet neu @konto [handy|uhr]"
                read -r -p "Webseiten-Konto (Admin), für das das Gerät gilt: " name; name=${name#@}
            fi
            [[ $name =~ ^[A-Za-z0-9_.\ -]{2,60}$ || $name =~ ^#?[0-9]{1,12}$ ]] || die "Ungültiger Kontoname: $name"
            out=$(admdev_web_tool neu "$name" "--art=$kind" "${pass[@]}" 2>/dev/null) || true
            err=$(admdev_get error <<<"$out"); code=$(admdev_get code <<<"$out"); uri=$(admdev_get uri <<<"$out")
            [ -n "$err" ] && die "Admin-Gerät: $err"
            [[ $code =~ ^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$ ]] || die "Admin-Gerät: Webseite nicht erreichbar oder unerwartete Antwort."
            ok "Admin-Gerät ($kind) für @$(admdev_get account <<<"$out") vorbereitet – Freigaben: $(admdev_get scopes <<<"$out")"
            echo "  Einmal-Code: $code   (10 Minuten gültig, nur einmal verwendbar)"
            if command -v qrencode >/dev/null 2>&1; then qrencode -t ANSIUTF8 "$uri"; else echo "  (QR-Code im Terminal: apt-get install qrencode – sonst den Code in der App eintippen)"; fi
            echo "  In der Admin-App: „Gerät anmelden“ → QR-Code scannen oder Code eintippen. Gerät: $(admdev_get device <<<"$out")" ;;
        liste|list|-l)
            if [ -n "$name" ]; then out=$(admdev_web_tool liste "$name" 2>/dev/null) || true; else out=$(admdev_web_tool liste 2>/dev/null) || true; fi
            err=$(admdev_get error <<<"$out"); [ -n "$err" ] && die "Admin-Gerät: $err"
            python3 -I -c 'import sys, json, time
try: d = json.loads(sys.stdin.read() or "{}").get("devices", [])
except Exception: print("  Webseite nicht erreichbar."); sys.exit(1)
if not d: print("  (keine Admin-Geräte – neu: ghostnode admin-geraet neu @konto)")
for x in d:
    t = lambda v: time.strftime("%d.%m.%Y", time.localtime(v)) if v else "–"
    print("  %-28s %-6s @%-16s %-10s zuletzt %-10s bis %-10s %s" % (x["id"], "Uhr" if x["kind"] == "watch" else "Handy", x["owner"][:16], x["state"], t(x["last_used"]), t(x["expires"]), ",".join(x["scopes"])))' <<<"$out" ;;
        sperren|revoke|widerrufen)
            [[ $name =~ ^gnd_[0-9a-f]{24}$ ]] || die "Aufruf: ghostnode admin-geraet sperren gnd_… (Kennung aus: ghostnode admin-geraet liste)"
            out=$(admdev_web_tool sperren "$name" 2>/dev/null) || true
            err=$(admdev_get error <<<"$out"); [ -n "$err" ] && die "Admin-Gerät: $err"
            [ "$(admdev_get ok <<<"$out")" = True ] || die "Admin-Gerät: Webseite nicht erreichbar."
            ok "Gerät $name gesperrt – es kann sich nicht mehr anmelden." ;;
        *) die "Aufruf: ghostnode admin-geraet neu|liste|sperren" ;;
    esac
}
# <<< gn-admindev
