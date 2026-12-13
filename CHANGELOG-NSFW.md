# GhostNode website – NSFW changelog

Details of 18+ features live only here. Public notes (README, changelog, roadmap, help) write only "🔞 ***".
The web server never serves this file (`.htaccess`).

### New in GhostStrip Chat (18+ rooms in GhostChat, 2026-12-13)
- **Space "🔞 GhostStrip Chat"** in GhostChat (Matrix/Synapse) with any number of rooms (max. 20). Created only by the system account
  `gnsystem` (room version 12, so the creator has unlimited power and is never in the power-level `users` map).
- **Every room and the space:** join rule `invite`, never in the room directory (checked and reset every minute), guest access
  `forbidden`, history visibility `joined` (new members do not see older messages), end-to-end encryption on (`m.megolm.v1.aes-sha2`,
  rooms; the space itself carries no messages), **no federation** (`m.federate: false` in the create event – cannot be changed later).
  Power levels: invite = 100 (only the system account), kick/ban/redact = 50, all state events = 100. Drift is reset every minute.
- **Who gets in:** only accounts that (1) pass the Darkroom gate `dr_deny_reason` (Verified 18+ with own NSFW switch, active, not banned/
  expired, permission `darkroom.access` in lock mode "hart"), (2) have 2FA on the account, (3) have `chat.access`, and (4) clicked
  "🔞-Räume beitreten" on `chat18.php` (opt-in; this page checks the gate with the current session incl. its second factor).
  No opt-in → never invited. Revoking ("Austreten") is always possible, also without 18+.
- **Membership is managed only by the system account:** `ghostnode matrix strip sync` (timer every minute, own lock, never waits for
  the global lock) invites exactly the allowed accounts and kicks everyone else – also people who got in another way (e.g. invited by a
  Synapse admin). Users who left a room themselves are not re-invited unless they click "Einladungen erneut senden".
- **Moderators:** permission `chat18.moderate` (only the owner grants it, never via the "Verified 18+" role). Power level 50 only while
  the account itself passes the gate and has opted in; otherwise demoted on the next run.
- **Panic / Not-Aus:** website panic, the Darkroom panic marker or the agent's fallback state → everyone is kicked from the space and all
  rooms within a minute and the rooms are **blocked** in Synapse (Admin API `PUT /rooms/<id>/block` – no join, no invite). The lock
  (`chat18_lock`) stays until the **owner** releases it in Zentrale → Server (password + 2FA, only when panic is off). The root script
  keeps its own lock marker and lifts it only when the website reports a newer release number.
- **Fail closed:** website plan unreadable 5 times in a row → everyone is kicked (no lock; re-invited when the website answers again).
  A room whose create event was not sent by the system account or allows federation is treated as unsafe: everyone out, blocked.
- **Bridges and bots are excluded:** every future bridge, announcement bot or other bot must check
  - website: `mx_bridge_allowed($roomId)` (`inc/modules/matrix.php` → `ch18_bridge_allowed`, false on any error),
  - server: `mx_bridge_ok ROOM_ID` / `/var/lib/ghostnode/matrix-ausschluss.json` (missing file → everything excluded),
  - Matrix side: state event `dev.ghostnode-labs.adult` (`{"adult": true, "bridges": false, "bots": false}`) in every room.
- **Admin:** card "🔞 GhostStrip Chat" (owner only) – request space/rooms, list rooms, release after panic; root CLI
  `ghostnode matrix strip status|sync|einrichten|raum NAME`. Everything is audit-logged.
- **Hint in the UI:** messages already loaded on a device stay there after removal.
