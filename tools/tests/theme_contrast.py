#!/usr/bin/env python3
"""Kontrast-Prüfung (WCAG 2.x, Mindestwert 4.5:1) für die GhostNode-Themes von Mastodon und Pelican – nur Dateien lesen, kein Netz.
Aufruf: python3 -I tools/tests/theme_contrast.py mastodon CSS-DATEI | pelican PHP-DATEI [CSS-DATEI]
Ausgabe: je Paar eine Zeile „ok|FAIL  Verhältnis  Beschreibung“, Rückgabe 0 nur wenn alle Paare ≥ 4.5:1 sind."""
import re
import sys

MIN = 4.5


def lum(h):
    h = h.strip().lstrip('#')
    if len(h) == 3:
        h = ''.join(c * 2 for c in h)
    if not re.fullmatch(r'[0-9a-fA-F]{6}', h):
        raise ValueError('keine Hex-Farbe: ' + h)
    c = [int(h[i:i + 2], 16) / 255 for i in (0, 2, 4)]
    c = [x / 12.92 if x <= 0.04045 else ((x + 0.055) / 1.055) ** 2.4 for x in c]
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]


def ratio(a, b):
    la, lb = lum(a), lum(b)
    return (max(la, lb) + 0.05) / (min(la, lb) + 0.05)


def css_blocks(text):
    text = re.sub(r'/\*.*?\*/', '', text, flags=re.S)
    out = []
    for sel, body in re.findall(r'([^{}]+)\{([^{}]*)\}', text):
        props = dict((k.strip(), v.strip()) for k, v in re.findall(r'(--[\w-]+)\s*:\s*([^;]+);', body))
        out.append((' '.join(sel.split()), props))
    return out


def block(blocks, start):
    for sel, props in blocks:
        if sel.startswith(start):
            return props
    raise SystemExit('Block fehlt: ' + start)


def mastodon(path):
    b = css_blocks(open(path, encoding='utf-8').read())
    dark = block(b, "html[data-color-scheme='dark'], html:not([data-color-scheme])")
    light = block(b, "html[data-color-scheme='light']")
    dark_hc = dict(dark, **block(b, "html[data-color-scheme='dark'][data-contrast='high']"))
    light_hc = dict(light, **block(b, "html[data-color-scheme='light'][data-contrast='high']"))
    surfaces = ['--color-bg-primary', '--color-bg-secondary', '--color-bg-tertiary']
    texts = ['--color-text-primary', '--color-text-secondary', '--color-text-tertiary', '--color-text-brand', '--color-text-status-links',
             '--color-text-error', '--color-text-warning', '--color-text-success']
    pairs = []
    for name, t in (('dunkel', dark), ('hell', light), ('dunkel+Kontrast', dark_hc), ('hell+Kontrast', light_hc)):
        for fg in texts:
            for bg in surfaces:
                pairs.append((name + ' ' + fg + ' auf ' + bg, t[fg], t[bg]))
        for fg, bg in (('--color-text-on-brand-base', '--color-bg-brand-base'), ('--color-text-on-brand-base', '--color-bg-brand-base-hover'),
                       ('--color-text-on-error-base', '--color-bg-error-base'), ('--color-text-on-error-base', '--color-bg-error-base-hover'),
                       ('--color-text-on-warning-base', '--color-bg-warning-base'), ('--color-text-on-success-base', '--color-bg-success-base'),
                       ('--color-text-primary', '--color-bg-brand-soft'), ('--color-text-brand', '--color-bg-brand-soft'),
                       ('--color-text-primary', '--color-bg-error-soft'), ('--color-text-error', '--color-bg-error-soft'),
                       ('--color-text-primary', '--color-bg-warning-soft'), ('--color-text-warning', '--color-bg-warning-soft'),
                       ('--color-text-inverted', '--color-bg-inverted'),
                       # Verwaltung: aktiver Eintrag der Seitenleiste, Kacheln/Hinweise, Meldungen und Status-Abzeichen (…-softest)
                       ('--color-text-brand', '--color-bg-brand-softest'), ('--color-text-primary', '--color-bg-brand-softest'),
                       ('--color-text-success', '--color-bg-success-softest'), ('--color-text-primary', '--color-bg-success-softest'),
                       ('--color-text-warning', '--color-bg-warning-softest'), ('--color-text-primary', '--color-bg-warning-softest'),
                       ('--color-text-error', '--color-bg-error-softest'), ('--color-text-primary', '--color-bg-error-softest'),
                       ('--color-text-on-brand-base', '--color-bg-brand-base')):
            pairs.append((name + ' ' + fg + ' auf ' + bg, t[fg], t[bg]))
    return pairs


def php_palettes(path):
    src = open(path, encoding='utf-8').read()
    pal = {}
    for name, body in re.findall(r"\$(\w+) = \[(.*?)\];", src, flags=re.S):
        pal[name] = dict((int(k), v) for k, v in re.findall(r"(\d+) => '(#[0-9a-fA-F]{6})'", body))
    for name, body in re.findall(r"'(\w+)' => \[(.*?)\]", src, flags=re.S):
        shades = dict((int(k), v) for k, v in re.findall(r"(\d+) => '(#[0-9a-fA-F]{6})'", body))
        if shades:
            pal[name] = shades
    return pal


def blend(fg, bg, alpha):
    a = [int(fg.lstrip('#')[i:i + 2], 16) for i in (0, 2, 4)]
    b = [int(bg.lstrip('#')[i:i + 2], 16) for i in (0, 2, 4)]
    return '#' + ''.join('%02x' % round(alpha * x + (1 - alpha) * y) for x, y in zip(a, b))


def find_shade(palette, surface, max_shade=None, from_darkest=False, fallback=900):
    # wie Filament\Support\Colors\Color::findShade (v5.11): erste Stufe mit ≥ 4.5:1 gegen die Prüffläche
    for shade in sorted(palette, reverse=from_darkest):
        if max_shade is not None and shade > max_shade:
            continue
        if ratio(palette[shade], surface) >= MIN:
            return shade
    return fallback


def pelican_css_vars(css_path, pal):
    # --gn-*-Variablen der Verwaltung (resources/css/ghostnode.css) auflösen: var(--gray-NNN)/var(--primary-NNN) → Palette, sonst Hex
    text = re.sub(r'/\*.*?\*/', '', open(css_path, encoding='utf-8').read(), flags=re.S)
    names = {'gray': 'gray', 'primary': 'cyan', 'warning': 'warning', 'danger': 'danger'}

    def resolve(v):
        m = re.fullmatch(r'var\(--(gray|primary|warning|danger)-(\d+)\)', v)
        return pal[names[m.group(1)]][int(m.group(2))] if m else v

    def pick(src, sel):
        for s, props in css_blocks(src):
            if s == sel:
                return dict((k, resolve(v)) for k, v in props.items() if k.startswith('--gn-'))
        raise SystemExit('Block fehlt: ' + sel)

    m = re.search(r'@media \(prefers-contrast: more\) \{(.*?)\n\}', text, flags=re.S)
    if not m:
        raise SystemExit('Block fehlt: prefers-contrast: more')
    light, dark = pick(text, 'html:root'), pick(text, 'html.dark:root')
    dark = dict(light, **dark)
    light_hc = dict(light, **pick(m.group(1), 'html:root'))
    dark_hc = {**dark, **pick(m.group(1), 'html:root'), **pick(m.group(1), 'html.dark:root')}
    return {'hell': light, 'dunkel': dark, 'hell+Kontrast': light_hc, 'dunkel+Kontrast': dark_hc}


def pelican(path, css_path=None):
    p = php_palettes(path)
    g, c, w, d = p['gray'], p['cyan'], p['warning'], p['danger']
    white = '#ffffff'
    pairs = []
    # dunkel: Seite gray-950, Karten/Leisten gray-900, Eingaben/hover gray-800
    for bg in (950, 900, 800):
        pairs += [('dunkel Text gray-100 auf gray-%d' % bg, g[100], g[bg]), ('dunkel Hilfstext gray-400 auf gray-%d' % bg, g[400], g[bg]),
                  ('dunkel Cyan primary-400 auf gray-%d' % bg, c[400], g[bg]), ('dunkel Gold warning-400 auf gray-%d' % bg, w[400], g[bg]),
                  ('dunkel Rot danger-400 auf gray-%d' % bg, d[400], g[bg])]
    pairs += [('dunkel Knopftext gray-950 auf Cyan primary-400', g[950], c[400]), ('dunkel Knopftext gray-950 auf Gold warning-400', g[950], w[400]),
              ('dunkel Knopftext gray-950 auf Rot danger-400', g[950], d[400])]
    # hell: Seite gray-50, Karten weiß
    for name, bg in (('weiß', white), ('gray-50', g[50])):
        pairs += [('hell Text gray-950 auf ' + name, g[950], bg), ('hell Hilfstext gray-500 auf ' + name, g[500], bg),
                  ('hell Hilfstext gray-600 auf ' + name, g[600], bg), ('hell Cyan primary-600 auf ' + name, c[600], bg),
                  ('hell Gold warning-700 auf ' + name, w[700], bg), ('hell Rot danger-600 auf ' + name, d[600], bg)]
    pairs += [('hell Knopftext weiß auf Cyan primary-600', white, c[600]), ('hell Knopftext weiß auf Rot danger-600', white, d[600]),
              ('hell Knopftext weiß auf Gold warning-700', white, w[700])]
    # Hauptknopf im Dunkeln (Stylesheet): Cyan-400/-300 mit dunkler Schrift gray-950
    pairs += [('dunkel Hauptknopf gray-950 auf primary-400', g[950], c[400]), ('dunkel Hauptknopf (Zeiger) gray-950 auf primary-300', g[950], c[300])]
    # Abzeichen (Badges) so, wie Filament die Schriftstufe wählt (BadgeComponent v5.11): hell auf Stufe 50, dunkel auf 10 % Stufe 400 über gray-900
    for name, pp in (('Cyan', c), ('Gold', w), ('Rot', d), ('Grau', g)):
        lt = find_shade(pp, pp[50])
        dt = find_shade(pp, g[600], max_shade=500, from_darkest=True, fallback=200)
        pairs += [('hell Abzeichen %s %s-%d auf Stufe 50' % (name, name, lt), pp[lt], pp[50]),
                  ('dunkel Abzeichen %s %s-%d auf 10%% Stufe 400 über gray-900' % (name, name, dt), pp[dt], blend(pp[400], g[900], 0.10))]
    # Verwaltung: Seitenleiste, Kopfleiste, Reiter, Tabellen (Variablen --gn-* aus dem Stylesheet, je Modus + erhöhter Kontrast)
    if css_path is None:
        css_path = re.sub(r'src/[^/]+\.php$', 'resources/css/ghostnode.css', path)
    page = {'hell': g[50], 'dunkel': g[950], 'hell+Kontrast': g[50], 'dunkel+Kontrast': g[950]}
    for mode, v in pelican_css_vars(css_path, p).items():
        for fg, bg in (('--gn-text', '--gn-surface'), ('--gn-text', '--gn-surface-2'), ('--gn-text', '--gn-hover'),
                       ('--gn-text-2', '--gn-surface'), ('--gn-text-2', '--gn-hover'),
                       ('--gn-muted', '--gn-surface'), ('--gn-muted', '--gn-surface-2'), ('--gn-muted', '--gn-hover'),
                       ('--gn-accent-text', '--gn-accent-soft'), ('--gn-accent-text', '--gn-surface'), ('--gn-text-2', '--gn-accent-soft')):
            pairs.append(('%s Verwaltung %s auf %s' % (mode, fg, bg), v[fg], v[bg]))
        pairs.append(('%s Verwaltung --gn-muted auf Seite' % mode, v['--gn-muted'], page[mode]))
        pairs.append(('%s Verwaltung Tabellen-Hilfstext gray-%d auf --gn-hover' % (mode, 400 if 'dunkel' in mode else 500),
                      g[400] if 'dunkel' in mode else g[500], v['--gn-hover']))
    return pairs


def main():
    kind, path = sys.argv[1], sys.argv[2]
    pairs = mastodon(path) if kind == 'mastodon' else pelican(path, sys.argv[3] if len(sys.argv) > 3 else None)
    bad = 0
    for desc, fg, bg in pairs:
        r = ratio(fg, bg)
        okay = r >= MIN
        bad += not okay
        print('%s  %5.2f  %s (%s auf %s)' % ('ok  ' if okay else 'FAIL', r, desc, fg, bg))
    print('PAARE=%d FEHLER=%d' % (len(pairs), bad))
    return 1 if bad else 0


if __name__ == '__main__':
    sys.exit(main())
