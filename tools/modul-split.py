#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-only
"""GhostNode: markierte Blöcke (# >>> gn-NAME … # <<< gn-NAME) aus server/ghostnode-root.sh 1:1 nach server/module/NN-NAME.sh
verschieben. Jeder Block wird im Einstieg durch eine Ladezeile an GENAU derselben Stelle ersetzt – Reihenfolge und Ladezeit-Code
bleiben dadurch unverändert (Beweis: tools/root-fingerprint.sh). Nur äußere Blöcke; verschachtelte Marker (z. B. gn-superuser-agent
im Heredoc von gn-cron) bleiben im äußeren Block. Eigenes Werkzeug für GhostNode.
Aufruf: python3 -I tools/modul-split.py [--pruefen]   (--pruefen: nichts schreiben, nur Plan ausgeben)"""
import os, re, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ENTRY = os.path.join(ROOT, 'server', 'ghostnode-root.sh')
MODDIR = os.path.join(ROOT, 'server', 'module')
OPEN = re.compile(r'^# >>> gn-([a-z0-9-]+)(?:[ (:]|$)')
CLOSE = re.compile(r'^# <<< gn-([a-z0-9-]+)\s*$')
LOADER_ANCHOR = 'umask 022\n'
LOADER = r'''# Module (server/module/NN-NAME.sh) werden an genau der Stelle geladen, an der der Block früher im Einzelskript stand.
# 
GN_MOD_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)/module"
gn_modul_ok() {   # gn_modul_ok DATEI – Modul vorhanden? (fehlt → Abbruch) · für Gruppe/Andere beschreibbar → als root korrigieren
    local f="$GN_MOD_DIR/$1"
    [ -f "$f" ] || { echo "✖ Modul fehlt: $f – Checkout unvollständig (git -C \"${GN_MOD_DIR%/server/module}\" status)" >&2; exit 1; }
    [ -n "$(find "$f" -maxdepth 0 -perm /022 2>/dev/null)" ] || return 0
    # für Gruppe/Andere beschreibbar (z. B. Checkout per Archiv mit umask 002): als root sofort auf „nur root schreibt“ setzen, sonst nur warnen
    if [ "$(id -u)" = 0 ] && chown root:root "$f" 2>/dev/null && chmod go-w "$f" 2>/dev/null; then
        [ -n "${GN_MOD_WARNED:-}" ] || echo "⚠ Module waren für Gruppe/Andere beschreibbar – Rechte korrigiert (nur root schreibt). Checkout prüfen: git -C \"${GN_MOD_DIR%/server/module}\" status" >&2
    else [ -n "${GN_MOD_WARNED:-}" ] || echo "⚠ Module sind für Gruppe/Andere beschreibbar (als root: chmod -R go-w \"$GN_MOD_DIR\")" >&2; fi
    GN_MOD_WARNED=1
}
'''

def main():
    check = '--pruefen' in sys.argv
    lines = open(ENTRY, encoding='utf-8').read().split('\n')
    blocks, depth, cur = [], 0, None
    for i, l in enumerate(lines):
        m = OPEN.match(l)
        if m:
            if depth == 0: cur = [m.group(1), i]
            depth += 1; continue
        m = CLOSE.match(l)
        if m:
            depth -= 1
            if depth < 0: sys.exit(f'Zeile {i+1}: <<< ohne >>>')
            if depth == 0:
                if m.group(1) != cur[0]: sys.exit(f'Zeile {i+1}: gn-{m.group(1)} schließt gn-{cur[0]}')
                blocks.append((cur[0], cur[1], i))
    if depth != 0: sys.exit('Block nicht geschlossen')
    names = [b[0] for b in blocks]
    dup = {n for n in names if names.count(n) > 1}
    if dup: sys.exit('doppelte Blocknamen: ' + ', '.join(sorted(dup)))
    w = max(2, len(str(len(blocks))))
    plan = [(f'{k+1:0{w}d}-{n}.sh', n, a, b) for k, (n, a, b) in enumerate(blocks)]
    for f, n, a, b in plan: print(f'{f:32} Zeilen {a+1}-{b+1} ({b-a+1})')
    if check: return
    if os.path.isdir(MODDIR) and os.listdir(MODDIR): sys.exit(f'{MODDIR} ist nicht leer – nichts geändert')
    os.makedirs(MODDIR, exist_ok=True)
    out, pos = [], 0
    for f, n, a, b in plan:
        out += lines[pos:a]
        out.append(f'gn_modul_ok {f} && . "$GN_MOD_DIR/{f}"   # gn-{n}')
        body = lines[a:b+1]
        head = ['# shellcheck shell=bash', '# SPDX-License-Identifier: AGPL-3.0-only',
                f'# GhostNode – Modul gn-{n}: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).', '']
        p = os.path.join(MODDIR, f)
        with open(p, 'w', encoding='utf-8') as fh: fh.write('\n'.join(head + body) + '\n')
        os.chmod(p, 0o644)
        pos = b + 1
    out += lines[pos:]
    s = '\n'.join(out)
    if s.count(LOADER_ANCHOR) < 1: sys.exit('Anker für den Lader fehlt')
    s = s.replace(LOADER_ANCHOR, LOADER_ANCHOR + LOADER, 1)
    open(ENTRY, 'w', encoding='utf-8').write(s)
    print(f'{len(plan)} Module geschrieben, Einstieg: {len(out)} Zeilen')

if __name__ == '__main__':
    main()
