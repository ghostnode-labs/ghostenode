# GhostSocial API

One internal, cached, uniform API in front of external social platforms (Reddit, Bluesky, Mastodon, YouTube, X).
Node.js ≥ 22, built-in modules only (no dependencies). Licence: AGPL-3.0-only.

- Concept, legal check per platform, endpoints and models (German): [`docs/social-api.md`](../../docs/social-api.md)
- Operation on the root server (`ghostnode socialapi install|status|update|zugang|remove`): [`server/ROOTSERVER.md`](../ROOTSERVER.md)
- Listens on `127.0.0.1:18094` only. Never expose it to the internet; apps talk to the website, the website and the bot talk to this service.
- 🔞 ***: never served without the `adult` scope and an explicit `adult=1`; the calling app's own gate decides per person.
- Grey-zone sources ("Grauzone – nur Besitzerin") are off for every key without the `grauzone` scope.

```bash
npm test          # node:test, mocked upstream only – never real accounts
PORT=18094 SOCIALAPI_CLIENT_WEB='read:<sha256 of the key>' node app.js
curl -H 'Authorization: Bearer <key>' http://127.0.0.1:18094/v1/providers
```

Bluesky reads go to `public.api.bsky.app` (`SOCIALAPI_BLUESKY_HOST`); the post search uses its own fixed host, default `api.bsky.app`
(`SOCIALAPI_BLUESKY_SEARCH_HOST`, same host check), because the public AppView answers `searchPosts` with 403.

Studied for the idea only (nothing copied): the Discord bot Lawliet (github.com/Aninoss/lawliet-bot, GPL-3.0), which calls a
non-public "webcache" service. Platform APIs are implemented from their public documentation; sources are named in each file.
