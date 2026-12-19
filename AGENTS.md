# Rules for Codex (and other non-Claude coding agents)

**Claude Code is the lead programmer for every GhostNode repository, including this one. Codex is only a fallback when Claude's quota is used up**
(owner, 2026-12-04); Claude reviews and merges everything Codex does afterwards. This file gives Codex the same rules Claude follows.

1. **Read `CLAUDE.md` in this repository first – every project rule there applies to you too**: answer the owner in German, UI texts German
   (new strings in `assets/i18n/site.tsv`, then `php tools/i18n-build.php`), PHP without framework, own code only (name studied projects in a
   comment), licences checked, no secrets in code/Git/chat (server env / `/etc/ghostnode` only), no US cloud service as a required part
   (CLOUD Act rule), 4-column grid and `assets/css/hig.css` basics for any UI, no inline scripts, never publish the owner's e-mail address.
   The "helper agents & model routing" section of CLAUDE.md is Claude-specific – for GPT models use the skill
   `.agents/skills/model-routing/SKILL.md` instead (same rules, GPT tiers).
2. **Every change must work on SQLite AND MySQL/MariaDB.** Schema changes only through the existing additive migrations; never drop user data.
3. **18+ is off limits unless the owner's task explicitly names it:** never weaken age verification (Verified 18+), the owner lock, panic or the
   NSFW separation. Only the owner herself may grant Verified 18+ manually – never admins, bots or APIs. NSFW prose is written by the owner.
4. **Branches:** work only on your own branch `codex/<topic>`. **Never push to `main`** (it is the live website), never to `work/**` or `backup/**`,
   never create tags or releases, never force-push, never rewrite pushed history.
5. **Stay in your scope.** Do not touch files outside the task. Shared/high-risk files – `server/ghostnode-root.sh`, `server/module/*`,
   `server/libexec/*`, `inc/core/auth.php`, roles/permissions, `nexusacct.php`, payment/Ko-fi code – only if the task names them; otherwise
   stop and report. Admin apps, Unity/world tools and analyses belong in `ghostnode-labs/admintools`, not here.
6. **Run the tests before you finish:** `php tools/tests/<name>_test.php` for every test touching your change (SQLite), the same on MySQL if you
   have one, `bash tools/tests/server_root_test.sh < /dev/null` when you touched `server/`, `cd server/socialapi && npm test` when you touched it.
   `ext_test` is a known pre-existing failure. Report honestly what passed, what failed and what you could not test. Say "unsure" instead of guessing.
7. Commit messages neutral and in English. No pull requests unless the owner asks for one. Never commit databases, `data/`, uploads or real user data.
