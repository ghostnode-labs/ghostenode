# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-superuser: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-superuser (Superuser-Liste /etc/ghostnode/superusers – Terminal „ghostnode superuser …“ und Zentrale → 👑 Superuser über die
# Agent-Aufträge superuser_add/superuser_del; Tests: tools/tests/superuser_root_test.sh). Eine Zeile je Webseiten-Benutzername, „#“ = Kommentar;
# verglichen wird ohne „@“ und ohne Groß/Klein (wie superuser_ok im Agent und sv_superusers auf der Webseite). Namen wie auf der Webseite
# (Buchstaben, Ziffern, _ . -; 3–32 Zeichen), aber nie mit „.“ oder „-“ am Anfang – so kann ein Name nie als Option gelesen werden.
# Der letzte Superuser wird nie ohne „--force“ entfernt (sonst dürfte niemand mehr Server-Aufträge geben).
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
cmd_superuser() {   # ghostnode superuser [list|NAME|add NAME|-d NAME [--force]] – 9.5.3: wer Server-Aufträge aus dem Admin-Bereich geben darf
    local f=$CONF_DIR/superusers sub name force=0 a pos=()
    for a in "${ARGS[@]}"; do case "$a" in --force) force=1 ;; --yes|-y) ;; *) pos+=("$a") ;; esac; done
    sub=${pos[0]:-list}; name=${pos[1]:-}
    sub=${sub#@}; name=${name#@}   # auch als „@name“ (wie auf der Webseite)
    touch "$f"; chown root:root "$f"; chmod 644 "$f"
    case "$sub" in
        list|-l|liste)
            if [ -n "$(su_py list "$f")" ]; then ok "Superuser (dürfen Server-Aufträge geben):"; su_py list "$f" | sed 's/^/    /'
            else ok "Keine Superuser eingetragen – niemand darf Server-Aufträge geben. Eintragen: ghostnode superuser <Benutzername>"; fi ;;
        -d|--del|entfernen|weg)
            [ -n "$name" ] || die "Aufruf: ghostnode superuser -d <Benutzername> [--force]"
            su_py has "$f" "$name" || die "„$name“ ist kein Superuser (Liste: ghostnode superuser list)."
            if [ "$(su_py left "$f" "$name")" = 0 ] && [ "$force" != 1 ]; then
                die "„$name“ ist der letzte Superuser – danach dürfte niemand mehr Server-Aufträge geben. Erst einen anderen eintragen, oder absichtlich: ghostnode superuser -d $name --force"
            fi
            su_py del "$f" "$name" || die "Superuser-Liste konnte nicht geschrieben werden."
            chown root:root "$f"; chmod 644 "$f"
            ok "„$name“ ist kein Superuser mehr."
            ARGS=(admin-sync); sso_cmd || true ;;   # Admin in Panel/Mastodon wieder entziehen (nur, was der Abgleich vergeben hat)
        *)
            case "$sub" in add|neu|ernennen) [ -n "$name" ] || die "Aufruf: ghostnode superuser add <Benutzername>" ;; *) name=$sub ;; esac
            su_py ok "$name" || die "Ungültiger Benutzername: $name (3–32 Zeichen: Buchstaben, Ziffern, _ . -; nicht mit . oder - am Anfang)"
            su_py has "$f" "$name" || printf '%s\n' "$name" >> "$f"
            ok "„$name“ ist jetzt Superuser – nur eingetragene Superuser dürfen Server-Aufträge geben (Liste: ghostnode superuser list)."
            ARGS=(admin-sync); sso_cmd || true ;;   # Admin in Panel/Mastodon (sobald das Konto einmal über GhostNode angemeldet war)
    esac
}
# <<< gn-superuser
