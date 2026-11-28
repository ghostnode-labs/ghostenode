# GhostNode website – working rules

- Answer the owner in **German**; decide sensibly yourself instead of asking ("wähle immer die logische Anforderung").
- PHP without framework; every change must work on **SQLite and MySQL/MariaDB** (test both). Schema changes only via the existing migrations.
- No secrets in code, Git or chat (server env / `/etc/ghostnode`). Never ask for passwords. Never publish the owner's e-mail address.
- Root server script: `server/ghostnode-root.sh` (command `ghostnode`); `ghostnode update` must install/update everything.
- Open libraries, public APIs and similar are generally allowed (owner's OK, 2026-11-28) – pin versions, check the license.
- **Layout: always the 4-column grid (masonry)** – four equal columns (2 on narrow, 1 on phones); every card is S (1 col), M (2, default), L (3) or XL (4, full width) via class `sz-s|m|l|xl`; free space on the right is filled, no gaps, no overlaps (owner, 2026-11-28). Check all pages before pushing.
- **Layout: content pages sit centered with side margins** (frame max 1600px, padding `clamp(20px,4vw,64px)`, `assets/css/masonry.css`, owner 2026-11-28); pages with their own sidebars use the full width between the sidebars. **Basic rule: windows and pop-ups always sit between the sidebars (sidebar | content | sidebar)** – sidebars stay visible (owner, 2026-11-28).
- **Design basics (Apple HIG as principles, owner 2026-11-28):** `assets/css/hig.css` loads on every page – text ≥ 12px (`.75rem`), muted text `#8696ab` (≥ 4.5:1), one system font stack + one mono stack, hit targets ≥ 28px (44px touch), blur only on floating bars/overlays, respect reduced motion/transparency and increased contrast. New CSS must keep these.
- Never weaken age verification (18+), owner lock or NSFW separation. UI texts German.
- Commit messages neutral. No PRs unless asked.
