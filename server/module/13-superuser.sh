# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-superuser: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-superuser (RootAdmin-Liste /etc/ghostnode/superusers – Terminal „ghostnode rootadmin …“ und Zentrale → 👑 RootAdmin über die
# Agent-Aufträge superuser_add/superuser_del; Tests: tools/tests/superuser_root_test.sh). Eine Zeile je Webseiten-Benutzername, „#“ = Kommentar;
# verglichen wird ohne „@“ und ohne Groß/Klein (wie superuser_ok im Agent und sv_superusers auf der Webseite). Namen wie auf der Webseite
# (Buchstaben, Ziffern, _ . -; 3–32 Zeichen), aber nie mit „.“ oder „-“ am Anfang – so kann ein Name nie als Option gelesen werden.
# Der letzte RootAdmin wird nie ohne „--force“ entfernt (sonst dürfte niemand mehr Server-Aufträge geben).
su_py() {   # su_py ok NAME | list DATEI | has DATEI NAME | left DATEI NAME | del DATEI NAME
    python3 -I -c '
import os, sys, unicodedata
def ok(n): return 3 <= len(n) <= 32 and (n[0] == "_" or unicodedata.category(n[0])[0] in "LN") and all(c in "_.-" or unicodedata.category(c)[0] in "LN" for c in n)
def norm(n): return n.strip().lstrip("@").lower()
def names(f):
    try: lines = open(f, encoding="utf-8", errors="replace").read().splitlines()
    except FileNotFoundError: return []
    out = []
    for l in lines:
        if l.strip() and not l.lstrip().startswith("#") and norm(l) not in out: out.append(norm(l))
    return out
op = sys.argv[1]
if op == "ok": sys.exit(0 if ok(sys.argv[2]) else 1)
f = sys.argv[2]
if op == "list": print("\n".join(names(f))); sys.exit(0)
n = norm(sys.argv[3])
if op == "has": sys.exit(0 if n in names(f) else 1)
if op == "left": print(len([x for x in names(f) if x != n])); sys.exit(0)
if op == "del":
    keep = [l for l in open(f, encoding="utf-8", errors="replace").read().splitlines() if not (l.strip() and not l.lstrip().startswith("#") and norm(l) == n)]
    tmp = f + ".tmp"
    with open(tmp, "w", encoding="utf-8") as h: h.write("".join(l + "\n" for l in keep))
    os.chmod(tmp, 0o644); os.replace(tmp, f); sys.exit(0)
sys.exit(2)' "$@"
}
cmd_superuser() {   # ghostnode rootadmin [list|NAME|add NAME|-d NAME [--force]] – 9.5.3: wer Server-Aufträge aus dem Admin-Bereich geben darf
    local f=$CONF_DIR/superusers sub name force=0 yes=${YES:-0} a pos=()
    for a in "${ARGS[@]}"; do case "$a" in --force) force=1 ;; --yes|-y) yes=1 ;; *) pos+=("$a") ;; esac; done
    sub=${pos[0]:-list}; name=${pos[1]:-}
    sub=${sub#@}; name=${name#@}   # auch als „@name“ (wie auf der Webseite)
    touch "$f"; chown root:root "$f"; chmod 644 "$f"
    case "$sub" in
        list|-l|liste)
            if [ -n "$(su_py list "$f")" ]; then ok "RootAdmin (dürfen Server-Aufträge geben):"; su_py list "$f" | sed 's/^/    /'
            else ok "Keine RootAdmins eingetragen – niemand darf Server-Aufträge geben. Eintragen: ghostnode rootadmin <Benutzername>"; fi
            if [ -n "$(su_py list "$CONF_DIR/besitzerin")" ]; then ok "Besitzerin (darf alles, was RootAdmins dürfen): $(su_py list "$CONF_DIR/besitzerin")"; fi ;;
        besitzerin|besitzer|owner)   # 👑 Besitzerin = mehr als RootAdmin – nur hier im Terminal (der Agent ruft nur „add NAME“/„-d NAME“ auf, nie diesen Zweig)
            su_owner_cmd "$name" "$yes" ;;
        -d|--del|entfernen|weg)
            [ -n "$name" ] || die "Aufruf: ghostnode rootadmin -d <Benutzername> [--force]"
            su_py has "$f" "$name" || die "„$name“ ist kein RootAdmin (Liste: ghostnode rootadmin list)."
            if [ "$(su_py left "$f" "$name")" = 0 ] && [ "$force" != 1 ]; then
                die "„$name“ ist der letzte RootAdmin – danach dürfte niemand mehr Server-Aufträge geben. Erst einen anderen eintragen, oder absichtlich: ghostnode rootadmin -d $name --force"
            fi
            su_py del "$f" "$name" || die "RootAdmin-Liste konnte nicht geschrieben werden."
            chown root:root "$f"; chmod 644 "$f"
            ok "„$name“ ist kein RootAdmin mehr."
            ARGS=(admin-sync); sso_cmd || true ;;   # Admin in Panel/Mastodon wieder entziehen (nur, was der Abgleich vergeben hat)
        *)
            case "$sub" in add|neu|ernennen) [ -n "$name" ] || die "Aufruf: ghostnode rootadmin add <Benutzername>" ;; *) name=$sub ;; esac
            su_py ok "$name" || die "Ungültiger Benutzername: $name (3–32 Zeichen: Buchstaben, Ziffern, _ . -; nicht mit . oder - am Anfang)"
            su_py has "$f" "$name" || printf '%s\n' "$name" >> "$f"
            ok "„$name“ ist jetzt RootAdmin – nur eingetragene RootAdmins dürfen Server-Aufträge geben (Liste: ghostnode rootadmin list)."
            ARGS=(admin-sync); sso_cmd || true ;;   # Admin in Panel/Mastodon (sobald das Konto einmal über GhostID angemeldet war)
    esac
}
# 👑 Besitzerin (owner > superuser, Lead 2026-12-13): die Webseite kennt die Besitzerin (ältestes Admin-Konto), der Root-Agent aber nur, was root festlegt.
# Darum trägt root ihren Webseiten-Namen einmal ein: /etc/ghostnode/besitzerin (0644 root, genau ein Name). Der Agent (superuser_ok) behandelt diesen
# Namen wie einen RootAdmin; die Webseite (roles_is_superuser) nur, wenn das Konto mit diesem Namen auch wirklich die Besitzerin ist. Die Zentrale kann
# diese Datei nie schreiben (kein Agent-Auftrag dafür); der Name ist für neue Konten gesperrt (roles_su_name_blocked), wie RootAdmin-Namen.
su_owner_cmd() {   # su_owner_cmd NAME|--entfernen|'' JA(0|1)
    local of=$CONF_DIR/besitzerin name=${1#@} yes=${2:-0} cur yn
    cur=$(su_py list "$of")
    if [ -z "$name" ]; then
        if [ -n "$cur" ]; then ok "Besitzerin: $cur – darf alles, was RootAdmins dürfen (ändern: ghostnode rootadmin besitzerin NAME · entfernen: ghostnode rootadmin besitzerin --entfernen)"
        else ok "Keine Besitzerin eingetragen – eintragen: ghostnode rootadmin besitzerin <Benutzername der Besitzerin auf der Webseite>"; fi
        return 0
    fi
    if [ "$name" = --entfernen ]; then
        [ -n "$cur" ] || { ok "Keine Besitzerin eingetragen – nichts zu tun."; return 0; }
        if [ "$yes" != 1 ]; then
            [ -t 0 ] || die "Ohne Terminal nur mit --yes."
            read -r -p "Besitzerin „$cur“ austragen (sie darf dann nur noch, was ihr RootAdmin-Eintrag erlaubt)? [j/N] " yn
            case "$yn" in j|J|ja|y|yes) ;; *) die "Abgebrochen – nichts geändert." ;; esac
        fi
        rm -f -- "$of"; logger -t ghostnode "Besitzerin ausgetragen: $cur" 2>/dev/null || true
        ok "Besitzerin „$cur“ ausgetragen."; return 0
    fi
    su_py ok "$name" || die "Ungültiger Benutzername: $name (3–32 Zeichen: Buchstaben, Ziffern, _ . -; nicht mit . oder - am Anfang)"
    if [ "$yes" != 1 ]; then
        [ -t 0 ] || die "Ohne Terminal nur mit --yes (bitte vorher den Namen in der Zentrale → Mein Konto prüfen)."
        read -r -p "Ist „$name“ genau der Benutzername der Besitzerin auf der Webseite? Er darf danach alles, was RootAdmins dürfen. [j/N] " yn
        case "$yn" in j|J|ja|y|yes) ;; *) die "Abgebrochen – nichts geändert." ;; esac
    fi
    printf '# 👑 Besitzerin der Webseite (ghostnode rootadmin besitzerin) – genau ein Name\n%s\n' "$name" > "$of.tmp" || die "Konnte $of nicht schreiben."
    chown root:root "$of.tmp"; chmod 644 "$of.tmp"; mv -f -- "$of.tmp" "$of"
    logger -t ghostnode "Besitzerin eingetragen: $name" 2>/dev/null || true
    ok "„$name“ ist als Besitzerin eingetragen – darf alles, was RootAdmins dürfen (die Webseite prüft zusätzlich, dass dieses Konto die Besitzerin ist)."
}
# 👑 SuperAdmin (Rolle der Webseite) im Terminal – Besitzerin 2026-12-19: „RootAdmin/SuperAdmin vergeben/entziehen: 2FA bleibt Pflicht – via
# Terminal frei.“ In der Zentrale immer Passwort + echte 2FA (GhostVPN ersetzt sie dort nie); hier als root ohne 2FA (Konsolenzugang = Besitz).
# Die Webseite prüft alles Übrige selbst (tools/superadmin.php → roles_assign/roles_remove mit Kontext „terminal“, nur im PHP-CLI): handelt im
# Namen der Besitzerin, nie an die Besitzerin, letzter aktiver Admin bleibt, Audit „über Terminal (root)“. Namen prüft su_py ok (nie „-…“).
sa_web() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/superadmin.php" "$@"); }   # Tests ersetzen die Funktion
cmd_superadmin() {   # ghostnode superadmin [list|add @name|-d @name]
    local sub name a pos=()
    for a in "${ARGS[@]}"; do case "$a" in --yes|-y) ;; *) pos+=("$a") ;; esac; done
    sub=${pos[0]:-list}; name=${pos[1]:-}; name=${name#@}
    [ -f "$WEB_DIR/tools/superadmin.php" ] || die "tools/superadmin.php fehlt – zuerst: ghostnode update"
    case "$sub" in
        list|-l|liste)
            local l; l=$(sa_web list) || die "SuperAdmin-Liste nicht lesbar (Grund oben)."
            if [ -n "$(printf '%s\n' "$l" | grep -v '^#')" ]; then ok "SuperAdmin (Rolle der Webseite):"; printf '%s\n' "$l" | grep -v '^#' | sed 's/\t/  /; s/^/    /'
            else ok "Keine SuperAdmins. Vergeben: ghostnode superadmin add @name"; fi
            printf '%s\n' "$l" | grep '^#' | sed 's/^# /    /' || true ;;
        add|neu|vergeben|+)
            [ -n "$name" ] || die "Aufruf: ghostnode superadmin add @name"
            su_py ok "$name" || die "Ungültiger Benutzername: $name (3–32 Zeichen: Buchstaben, Ziffern, _ . -; nicht mit . oder - am Anfang)"
            sa_web add "$name" || die "SuperAdmin nicht vergeben (Grund oben)."
            logger -t ghostnode "SuperAdmin vergeben (Terminal): $name" 2>/dev/null || true ;;
        -d|--del|entziehen|entfernen|weg)
            [ -n "$name" ] || die "Aufruf: ghostnode superadmin -d @name"
            su_py ok "$name" || die "Ungültiger Benutzername: $name (3–32 Zeichen: Buchstaben, Ziffern, _ . -; nicht mit . oder - am Anfang)"
            sa_web del "$name" || die "SuperAdmin nicht entzogen (Grund oben)."
            logger -t ghostnode "SuperAdmin entzogen (Terminal): $name" 2>/dev/null || true ;;
        *) die "Aufruf: ghostnode superadmin [list|add @name|-d @name]" ;;
    esac
}
# <<< gn-superuser
