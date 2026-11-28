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

## What the parts do
- **Public site:** `index.php` (landing), `downloads.php`, `changelog.php`, `Roadmap.php`, `market.php` (plugin marketplace), `poster.php`/`p.php` (VRChat posters), `events.php`/`calendar.php`, `wiki.php`/`nexuswiki.php`, `vip.php` (VIP boards for Unity worlds, Ko-fi/Gist/Ink lists), `status.php`, `api.php` (Web-API docs + keys), `dev.php`, `themes.php`, `uebersetzen.php` (community translations), `furhub.php`/`furry.php` (Furry Hub & Fluffogotchi), `search.php`.
- **Logged-in area:** `dashboard.php` (widget dashboard), `nexus.php` + `nexus*.php` (Nexus Web: community, chat, clubs, pulse, warn list, licences, Stream Deck), `nsfw.php` (18+ only), `budget.php`, `feed.php`, `widgets.php`, `me.php`/`u.php` (profiles), `botdash.php` (Discord-bot dashboard), `d2nexus.php`/`d2auth.php`/`d2chat.php` (D2 Nexus broker & web), `admin.php` (admin core: users, roles & permissions in `inc/core/site.php`, pages, VIP, community moderation, backups).
- **Services for the apps:** `client.php` (app ↔ dashboard, cloud backups), `nexusacct.php` (Nexus accounts, 18+ via VRChat), `toyrelay.php` (mailbox, rights check for nexus-live), `twitchext.php` (Twitch EBS), `kofi.php` (Ko-fi webhook), `cron.php`.
- **Shared code:** `inc/core/*` (DB layer for SQLite + MySQL, auth, site nav, i18n), `assets/css/{hig,masonry}.css` + `assets/js/masonry.js` (design basics and 4-column grid on every page), `assets/i18n/site.tsv` → `php tools/i18n-build.php`, tests `tools/tests/*_test.php`.
- **Server:** `server/ghostnode-root.sh` (`ghostnode install|update|backup|migrate|sshkey|…`) sets up and updates website, database, Discord bot, nexus-live, HypeRate relay, Lavalink, Mumble, certificates, crons and backups.

## Backup policy
- **Git is the backup for code.** Commit locally after every finished step; push to `main` when a change is finished and tested (SQLite and MySQL). The cloud container is temporary.
- **Changes that must not go live yet** (e.g. roadmap entries for an unreleased app version): keep them local or push to a branch **`backup/<topic>`**; merge to `main` together with the release.
- **Before risky operations** (rebase, `reset --hard`, mass replacements, migrations) create `git branch backup/<date>-<topic>`. Never force-push `main`.
- **Server data:** `ghostnode-backup` runs daily at 03:17 (cron) into `/var/backups/ghostnode/ghostnode-<date>.tar`, kept 14 days: database dump (MariaDB) or SQLite files in `data/`, `data/` + `uploads/`, Discord-bot data, Mumble, `/etc/ghostnode` settings; optional mirror into the old MySQL. Manual: `ghostnode backup` (also from the admin area). Pterodactyl servers are backed up by the panel itself.
- **Before migrations or a big `ghostnode update`, run `ghostnode backup` first.** Migrations must be additive/backward-compatible on SQLite and MySQL; never drop user data without a backup.
- **Never in Git:** databases, `data/` contents, uploads, secrets (`/etc/ghostnode`), real user data. Test data only in the scratch copy.
- **App cloud backups** (`client.php`) are stored encrypted by the app; the site never needs or stores the user's backup password.
