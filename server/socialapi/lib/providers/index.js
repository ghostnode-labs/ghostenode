// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Anbieter-Verzeichnis: neuer Anbieter = eine Datei mit derselben Schnittstelle + ein Eintrag hier. */
const FACTORIES = { reddit: require('./reddit'), 'reddit-direkt': require('./reddit-direkt'), 'reddit-app': require('./reddit-app'), redditapis: require('./redditapis'), arcticshift: require('./arcticshift'), bluesky: require('./bluesky'), mastodon: require('./mastodon'), ghostsocials: require('./mastodon').ghostsocials, ghostpictures: require('./mastodon').ghostpictures, youtube: require('./youtube'), x: require('./x'), pixiv: require('./pixiv'), redgifs: require('./redgifs'), fxtwitter: require('./fxtwitter'), nitter: require('./nitter') };
function createProviders(ctx) { const out = {}; for (const [id, f] of Object.entries(FACTORIES)) out[id] = f(ctx); return out; }
module.exports = { createProviders, IDS: Object.keys(FACTORIES) };
