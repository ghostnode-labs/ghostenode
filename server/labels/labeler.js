// SPDX-License-Identifier: AGPL-3.0-only
// Signieren und Anhängen (inkl. Neu-Signieren nach einem Schlüsselwechsel).
'use strict';
const { signLabel } = require('./sign');

function makeSigner(store, key, now = Date.now) {
  const append = (uri, val, neg, cts, extra = {}) => {
    const label = { src: store.src, uri, val, neg, cts };
    const rec = { uri, val, cts, sig: signLabel(key, label).toString('base64'), kid: key.didKey, ...extra };
    if (neg) rec.neg = true;
    return store.append(rec);
  };
  return {
    sign({ uri, val, neg, seit }) {
      const prev = store.get(uri, val);
      // cts muss neuer sein als beim Vorgänger (auch bei zurückgestellter Uhr)
      const t = Math.max(now(), prev ? Date.parse(prev.cts) + 1 : 0);
      return append(uri, val, neg, new Date(t).toISOString(), !neg && seit ? { seit } : {});   // „seit“ bleibt intern, nicht im Label
    },
    // Schlüssel gewechselt: je Paar das neueste Label neu signieren (cts unverändert, neue seq), nur anhängend
    resign() {
      const old = [...store.latest.values()].filter((r) => r.kid !== key.didKey).sort((a, b) => a.seq - b.seq);
      for (const r of old) append(r.uri, r.val, !!r.neg, r.cts, r.seit ? { re: 1, seit: r.seit } : { re: 1 });
      return old.length;
    },
  };
}

// Ausgabeform eines gespeicherten Labels; sig als Bytes
function toLabel(r) {
  const l = { ver: 1, src: r.src, uri: r.uri, val: r.val, cts: r.cts, sig: Buffer.from(r.sig, 'base64') };
  if (r.neg) l.neg = true;
  return l;
}

module.exports = { makeSigner, toLabel };
