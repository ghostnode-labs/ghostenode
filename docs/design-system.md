# GhostNode design system (website + VRC Nexus, version 1.0)

One source of design tokens and one set of building blocks for the website (ghostenode) and the VRC Nexus app (vrc_nexus).
This file is identical in both repositories.

| | website (ghostenode) | app (vrc_nexus, `apps/vrc-nexus/`) |
|---|---|---|
| token source (identical) | `assets/design/tokens.json` | `renderer/design/tokens.json` |
| generator | `php tools/build-tokens.php` (`--check`) | `node scripts/build-tokens.js` (`--check`) |
| generated CSS | `assets/css/tokens.css` | `renderer/css/tokens.css` |
| components (identical) | `assets/css/components.css` | `renderer/css/components.css` |
| living style guide | `design.php` (public) | Settings → About → “🎨 Design-System” (`renderer/js/nexus-design.js`) |
| tests | `tools/tests/design94_test.php`, browser check `tools/tests/contrast_sweep.js` | `tests/design94.test.js`, `tests/ui/layout-sweep.js` |

## Tokens (`--gn-*`)
- **Colours per theme**: `ghostnode` (dark, default), `light` (app theme “Schnee”), `warm` (optional Warm theme). Names: `bg`, `surface`, `surface-2`,
  `panel`, `panel-hover`, `line`, `line-solid`, `text`, `text-strong`, `muted`, `accent` (primary accent), `accent-2`, `success`, `danger`, `info`,
  `glow`, `primary` (fill of the one main button), `on-primary`, `on-accent`, `on-danger`, `focus`. Every hex colour also gets `--gn-<name>-rgb`.
- **Fonts**: `--gn-font-heading`, `--gn-font-body` (per theme), `--gn-font-mono`.
- **Type scale** `--gn-text-xs … 2xl` (xs = 12px minimum), **spacing** `--gn-space-1 … 6`, **radii** `--gn-radius-s|m|l|pill`,
  **hit targets** `--gn-hit` (28px, 44px on touch), **focus** `--gn-focus-width|offset`, **motion** `--gn-dur-fast|base|slow`, `--gn-ease`
  (durations drop to ~0 with “reduce motion”).
- Theme selectors come from `targets` in `tokens.json` (website `:root[data-site-theme="warm"]`, app `html[data-theme="warm"]` …).
- Existing variables (`--accent-cyan`, `--bg-color`, `--text-muted`, app `--accent-rgb` …) point to the tokens with the old value as fallback,
  so the default look stays the same.
- Contrast: every pair in `contrast.pairs` must reach 4.5:1 in every theme – the generators and tests fail otherwise.

## Building blocks (`components.css`, same class names everywhere)
Card `.gn-card` (+ `.gn-card-h`, sizes via `sz-s|m|l|xl` in the 4-column grid) · buttons `.gn-btn` + `-primary` (one per view) / `-secondary` / `-danger`, `.gn-btn-sm` ·
chip `.gn-chip` (`aria-pressed`) · switch `.gn-toggle` (checkbox with `role="switch"`) · input `.gn-input`, `.gn-field` · tabs `.gn-tabs`/`.gn-tab`
(`aria-selected`) · badge `.gn-badge` (+ `-accent|-success|-danger`) · empty state `.gn-empty` · toast `.gn-toast` in `.gn-toast-host`.
They use tokens only (no fixed colours), show a visible focus ring and respect reduced motion, increased contrast and forced colours.

## Changing something
1. Edit `tokens.json` / `components.css` in **both** repositories the same way (after a `components.css` change, put its new SHA-256 into
   `components_sha256` in `tokens.json` – the generator prints it).
2. Run both generators; on the website also `php tools/build-theme-warm.php`.
3. Run the tests in both repositories.

Widget layouts shared between the website dashboard and the app home: see `widget-layout-format.md`.
