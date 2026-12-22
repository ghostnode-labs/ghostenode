/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B2 – Protokollkern des Ende-zu-Ende-verschlüsselten 1:1-Chats im Browser: „nexus-v1“ (X3DH + Double Ratchet),
 * bis zu 4 Sitzungen je Gerätepaar („nexus-ses2“) und Sicherheitsnummer. Eigene Umsetzung, bytegleich zu VRC Nexus
 * apps/vrc-nexus/backend/e2ee.js, chatsess.js und dem Empfang in chat.js; Spezifikationen nur zur Orientierung:
 * https://signal.org/docs/specifications/x3dh/ · https://signal.org/docs/specifications/doubleratchet/
 * Nur WebCrypto, keine fremde Bibliothek. Läuft unverändert in Browser (gc-e2ecore.js vorher laden) und Node.
 *
 * Regeln für den Aufrufer (Speicher, Oberfläche):
 *   - Der Kern sendet und speichert nichts. Jede Funktion lässt ihre Eingaben unverändert und gibt den NEUEN Zustand zurück.
 *     ERST den neuen Zustand zusammen mit dem Chiffretext fest speichern, DANN senden. Beim Empfang erst speichern, dann bestätigen.
 *   - Derselbe Stand darf nie zweimal zum Senden benutzt werden (gleicher Schlüssel und gleiche Nonce!): alles, was Geräte- oder
 *     Sitzungsstand liest und ändert, läuft unter EINER Sperre je Konto (Web Locks, auch über Tabs).
 *   - An welches Gerät gesendet und von welchem angenommen wird, entscheidet die Vertrauensliste: ohne „pin“ geht nichts.
 *   - Fehler sind immer GcError mit festem Text und code. retry = true: nicht die Nachricht ist schuld (Schlüssel nicht ladbar, Browser),
 *     also NICHT beim Server löschen, spätere Nachrichten desselben Geräts zurückstellen – aber wie die App höchstens 24 Stunden ab dem
 *     ersten Fehlversuch (im laufenden Betrieb, nach dem Neuladen neu gezählt), sonst blockiert ein dauerhafter Fehler das Gerät für immer;
 *     danach sichtbar melden. heal = true: Sitzung mit diesem Gerät neu aufbauen
 *     („hello“), nur mit bestätigten Geräten und höchstens einmal je 6 Stunden und Gerät: das kann auch der Server auslösen.
 *   - Eine gefälschte Nachricht mit großen Zählern kostet bis zu 1–2 Sekunden Rechenzeit: die Sperre je Nachricht nehmen, nicht für den ganzen
 *     Abruf, und Texte über 30 000 Zeichen (Grenze des Briefkastens) gar nicht erst lesen.
 *   - Wer Sitzungen verwirft (Sicherung eingespielt, „rueckgespult“), behält dev.eks und schickt den Betroffenen ein „hello“.
 *
 * Private X25519-Schlüssel legt nur der „Schlüsselkasten“ an (opts.keys = { gen(), dh(priv, pubBytes) }); ohne Angabe: nicht
 * auslesbare CryptoKeys. So kann der Speicher für Browser, die X25519-Schlüssel nicht ablegen können, umhüllte Schlüssel liefern
 * (dh: auspacken, dann webKeys.dh rufen). Wirft der Schlüsselkasten irgendetwas, gilt das nie als Fehler der Nachricht (retry = true).
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(node ? require('./gc-e2ecore.js') : root.GcE2ECore);
    if (node) module.exports = api; else root.GChatProto = api;
}(typeof self !== 'undefined' ? self : this, function (C) {
    'use strict';

    const MAX_SKIP = 1000, MAX_SESSIONS = 4, MAX_EKS = 5000, MAX_OPKS = 1000, OPK_START = 50, OPK_REFILL = 40, OPK_LOW = 15;
    const SPK_ROTATE_MS = 7 * 86400000, SPK_KEEP_MS = 30 * 86400000;
    const INFO_X3DH = 'NexusX3DH-v1', INFO_RK = 'NexusRatchetRK-v1', INFO_MK = 'NexusMessageKey-v1';

    const TEXT = {
        format: 'Nachricht oder Schlüssel haben ein ungültiges Format.',
        weak: 'Ungültiger DH-Wert.',
        spk: 'Signierter Pre-Key ungültig oder unbekannt.',
        opk: 'Einmal-Pre-Key schon verbraucht (Wiederholung?).',
        replay: 'Nachricht wurde schon einmal zugestellt.',
        alien: 'Gerät passt nicht zum Schlüssel.',
        skip: 'Zu viele übersprungene Nachrichten.',
        nosession: 'Keine Sitzung.',
        crypto: 'Nachricht lässt sich nicht entschlüsseln.',
        keys: 'Die Schlüssel dieses Browsers lassen sich gerade nicht benutzen.',
    };
    function err(code, heal) {
        const e = new C.GcError(code === 'unsupported' ? C.TOO_OLD : TEXT[code], code);
        e.heal = !!heal; e.retry = code === 'keys' || code === 'unsupported';
        return e;
    }
    const ours = e => e instanceof C.GcError;
    /** nach außen nur GcError: alles Unerwartete liegt nicht an der Nachricht (retry) und verrät nichts */
    const guard = fn => async (...a) => { try { return await fn(...a); } catch (e) { throw ours(e) ? e : err('keys'); } };

    // ---------------------------------------------------------------- Bytes
    const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
    const bytes = (s, n) => { const b = C.unb64(s, n); return b && b.length === n ? b : null; };
    const need = (s, n) => { const b = bytes(s, n); if (!b) throw err('format'); return b; };
    const same = (a, b) => { const x = bytes(a, 32), y = bytes(b, 32); return !!x && !!y && x.every((v, i) => v === y[i]); };
    /** einheitliche Schreibweise eines X25519-Schlüssels (das oberste Bit zählt bei X25519 nicht) – '' = ungültig */
    function canon(ek) { const b = bytes(ek, 32); if (!b) return ''; b[31] &= 0x7f; return C.b64(b); }
    const zero32 = () => new Uint8Array(32);
    // Was vom Server kommt, ist beliebiges JSON (auch tausendfach verschachtelt): nur die bekannten Felder herausnehmen, nie als Ganzes kopieren
    const obj = o => (o && typeof o === 'object' ? o : {});
    function pickEnv(e0) {
        const e = obj(e0), h = obj(e.h);
        if (e0 !== e || e.g || e.p) throw err('format');   // Gruppen und signal-v1 sind nicht Teil dieses Kerns
        const env = { h: { dh: h.dh, pn: h.pn, n: h.n }, c: e.c };
        if (e.pre) { const p = obj(e.pre); env.pre = { ik_dh: p.ik_dh, ik_sig: p.ik_sig, ek: p.ek, spk: p.spk, opk: p.opk }; }
        return env;
    }
    function pickBundle(b0) {
        const b = obj(b0), s = obj(b.spk), o = obj(b.opk);
        return { ik_dh: b.ik_dh, ik_sig: b.ik_sig, spk: { id: s.id, pub: s.pub, sig: s.sig }, opk: b.opk ? { id: o.id, pub: o.pub } : null };
    }
    /** u-Werte kleiner Ordnung auf Curve25519 und ihrem Twist (0, 1, zwei der Ordnung 8, p−1, p, p+1): genau dafür ist das DH-Ergebnis null */
    const LOW_U = new Set(['00'.repeat(32), '01' + '00'.repeat(31), 'e0eb7a7c3b41b8ae1656e3faf19fc46ada098deb9c32b1fd866205165f49b800',
        '5f9c95bca3508c24b1d0b1559c83ef5b04445cc4581c8e86d8224eddd09f1157'].concat(['ec', 'ed', 'ee'].map(x => x + 'ff'.repeat(30) + '7f')));
    const weakU = b => { const u = b.slice(); u[31] &= 0x7f; return LOW_U.has(C.hex(u)); };
    const plainText = b => new TextDecoder('utf-8', { ignoreBOM: true }).decode(b);   // wie Buffer.toString in der App

    // ---------------------------------------------------------------- Schlüsselkasten (Standard)
    function subtle() {
        const c = typeof globalThis !== 'undefined' && globalThis.crypto;
        if (!c || !c.subtle) throw err('unsupported');
        return c.subtle;
    }
    const webKeys = {
        async gen() {
            try {
                const p = await C.newPair('X25519', ['deriveBits']);
                return { pub: C.b64(new Uint8Array(await subtle().exportKey('raw', p.publicKey))), priv: p.privateKey };
            } catch (e) { throw ours(e) ? e : err(e && e.name === 'NotSupportedError' ? 'unsupported' : 'keys'); }
        },
        async dh(priv, pub) {
            const k = await subtle().importKey('raw', pub, { name: 'X25519' }, false, []);
            return new Uint8Array(await subtle().deriveBits({ name: 'X25519', public: k }, priv, 256));
        },
    };
    const box = o => (o && o.keys) || webKeys;
    async function gen(keys) { try { return await keys.gen(); } catch (e) { throw ours(e) ? e : err('keys'); } }
    async function dh(keys, priv, pubB64) {
        const pub = bytes(pubB64, 32);
        if (!pub) throw err('format');
        if (weakU(pub) || C.crashy(pub)) throw err('weak');   // selbst erkannt: danach liegt ein Fehler nie an der Nachricht
        let out;
        try { out = await keys.dh(priv, pub); } catch (e) { throw ours(e) ? e : err('keys'); }
        if (!(out instanceof Uint8Array) || out.length !== 32) throw err('keys');
        if (out.every(x => x === 0)) throw err('weak');   // Schutz gegen Null-Punkte
        return out;
    }

    // ---------------------------------------------------------------- Schlüssel, die in die Sicherung sollen (B6)
    const KEY_USE = { X25519: ['deriveBits'], Ed25519: ['sign'] };
    /**
     * Auslesbares Paar für die Sicherung (nur beim Einrichten; danach sofort umhüllen, nicht auslesbar zurückladen, dieses Objekt verwerfen).
     * WebKit lädt private Schlüssel, die mit 0x00 beginnen, nicht (DataError bei importKey UND unwrapKey) → neu würfeln, bis das erste
     * Byte nicht 0 ist. So lässt sich die Sicherung in jedem Browser direkt mit unwrapKey(extractable = false) öffnen.
     */
    const newBackupPair = guard(async name => {
        if (!KEY_USE[name]) throw err('format');
        for (let left = 20; left; left--) {
            const p = await C.newPair(name, name === 'Ed25519' ? ['sign', 'verify'] : KEY_USE[name], true);
            const der = new Uint8Array(await subtle().exportKey('pkcs8', p.privateKey)), good = der.length === 48 && der[16] !== 0;
            der.fill(0);
            if (good) return { pub: C.b64(new Uint8Array(await subtle().exportKey('raw', p.publicKey))), priv: p.privateKey };
        }
        throw err('keys');
    });
    /**
     * Privaten X25519-Schlüssel laden (PKCS#8, 48 Bytes), auch wenn er mit 0x00 beginnt: X25519 setzt die unteren drei Bits des ersten Bytes
     * immer auf 0, 0x00 und 0x01 sind also derselbe Schlüssel. NIE für Ed25519 – dort wird der Startwert gehasht, es wäre ein anderer Schlüssel.
     */
    const importX25519 = guard(async (pkcs8, extractable) => {
        const der = pkcs8 instanceof Uint8Array ? pkcs8.slice() : null;
        if (!der || der.length !== 48 || C.hex(der.subarray(0, 16)) !== '302e020100300506032b656e04220420') throw err('format');
        if (der[16] === 0) der[16] = 1;
        try { return await subtle().importKey('pkcs8', der, { name: 'X25519' }, extractable === true, KEY_USE.X25519); } finally { der.fill(0); }
    });

    // ---------------------------------------------------------------- Ableitungen
    async function kdfRk(rk, dhOut) { const o = await C.hkdf(dhOut, need(rk, 32), INFO_RK, 64); return [C.b64(o.subarray(0, 32)), C.b64(o.subarray(32))]; }
    /** → [Nachrichtenschlüssel, nächste Kette] */
    async function kdfCk(ck) {
        // Schlüssel nur einmal laden: bei bis zu 1000 übersprungenen Nachrichten je Kette zählt das
        const k = await subtle().importKey('raw', need(ck, 32), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
        const [mk, next] = await Promise.all([1, 2].map(x => subtle().sign('HMAC', k, new Uint8Array([x]))));
        return [C.b64(new Uint8Array(mk)), C.b64(new Uint8Array(next))];
    }
    async function aead(mode, mk, ad, data) {
        const okm = await C.hkdf(need(mk, 32), zero32(), INFO_MK, 44);
        const k = await subtle().importKey('raw', okm.subarray(0, 32), 'AES-GCM', false, [mode]);
        return new Uint8Array(await subtle()[mode]({ name: 'AES-GCM', iv: okm.subarray(32), additionalData: ad, tagLength: 128 }, k, data));
    }
    const aadOf = (adB64, h) => C.concat(need(adB64, 128), C.utf8(JSON.stringify([h.dh, h.pn, h.n])));
    async function x3dhKey(parts) { return C.hkdf(C.join([new Uint8Array(32).fill(0xff)].concat(parts)), zero32(), INFO_X3DH, 32); }

    // ---------------------------------------------------------------- Kopien (Eingaben bleiben unverändert)
    const mapCopy = (o, f) => Object.fromEntries(Object.entries(o || {}).map(([k, v]) => [k, f(v)]));
    const devCopy = d => Object.assign({}, d, {
        idDh: Object.assign({}, d.idDh), idSig: Object.assign({}, d.idSig), spk: d.spk && Object.assign({}, d.spk),
        oldSpk: mapCopy(d.oldSpk, v => Object.assign({}, v)), opks: mapCopy(d.opks, v => Object.assign({}, v)),
        pendingOpks: (d.pendingOpks || []).slice(), eks: mapCopy(d.eks, v => v.slice()),
    });
    function sessCopy(s) {
        const c = Object.assign({}, s, { dhs: Object.assign({}, s.dhs), skipped: Object.assign({}, s.skipped), remote: Object.assign({}, s.remote) });
        if (s.pre) c.pre = Object.assign({}, s.pre);
        return c;
    }
    const emptyPeer = () => ({ v: 1, list: [] });
    const listOf = peer => ((peer && peer.list) || []).map(sessCopy);

    // ---------------------------------------------------------------- Gerät
    const randomStart = () => { const r = C.random(4); return 1 + (((r[0] << 24) | (r[1] << 16) | (r[2] << 8) | r[3]) >>> 0) % (1 << 30); };
    async function deviceId(idSigPub) { return (await C.sha256hex(need(idSigPub, 32))).slice(0, 16); }
    const spkData = (spkPub, idDhPub) => C.concat(C.utf8('spk'), need(spkPub, 32), need(idDhPub, 32));

    async function newSpk(dev, keys, now) {
        const k = await gen(keys), old = dev.spk;
        let sig;
        try { sig = C.b64(await C.sign(dev.idSig.priv, spkData(k.pub, dev.idDh.pub))); } catch (e) { throw ours(e) ? e : err('keys'); }
        dev.spkId = (dev.spkId || 0) + 1;
        dev.spk = { id: dev.spkId, pub: k.pub, priv: k.priv, sig, at: now };
        if (old) dev.oldSpk[old.id] = { pub: old.pub, priv: old.priv, at: now };   // noch kurz behalten (Nachrichten unterwegs)
        for (const [id, o] of Object.entries(dev.oldSpk)) if (now - o.at > SPK_KEEP_MS) delete dev.oldSpk[id];
    }
    async function makeOpks(dev, n, keys) {
        const out = [];
        if (!Number.isInteger(n) || n < 0 || n > MAX_OPKS) throw err('format');
        for (let i = 0; i < n; i++) { const k = await gen(keys), id = dev.nextOpk++; dev.opks[id] = { priv: k.priv }; out.push({ id, pub: k.pub }); }
        dev.pendingOpks = dev.pendingOpks.concat(out);
        // ein Server, der immer „keine mehr da“ meldet, darf den Speicher nicht füllen: die ältesten fallen weg
        const ids = Object.keys(dev.opks).map(Number).sort((a, b) => a - b), gone = new Set(ids.slice(0, Math.max(0, ids.length - MAX_OPKS)));
        for (const id of gone) delete dev.opks[id];
        dev.pendingOpks = dev.pendingOpks.filter(x => !gone.has(x.id));
        return out;
    }
    /**
     * Neues Gerät. opts: { keys, opkCount, identity: { idDh: { pub, priv }, idSig: { pub, priv } } (eigene Erzeugung oder Wiederherstellung
     * aus der Sicherung), randomIds (nach Wiederherstellung: Pre-Key-Nummern, die der Server noch nicht kennt), now }
     */
    async function newDevice(opts) {
        const o = opts || {}, keys = box(o);
        let idDh, idSig;
        if (o.identity) { idDh = Object.assign({}, o.identity.idDh); idSig = Object.assign({}, o.identity.idSig); need(idDh.pub, 32); need(idSig.pub, 32); }
        else {
            idDh = await gen(keys);
            try { const k = await C.newSigningKey(); idSig = { pub: C.b64(k.publicKey), priv: k.privateKey }; }
            catch (e) { throw ours(e) ? e : err(e && e.name === 'NotSupportedError' ? 'unsupported' : 'keys'); }
        }
        const start = o.randomIds ? randomStart() : 1;
        const dev = { v: 1, idDh, idSig, spk: null, oldSpk: {}, opks: {}, nextOpk: start, spkId: (o.randomIds ? randomStart() : 1) - 1, pendingOpks: [], eks: {} };
        await newSpk(dev, keys, o.now || Date.now());
        await makeOpks(dev, o.opkCount === undefined ? OPK_START : o.opkCount, keys);
        return dev;
    }
    const needsRotation = (dev, now) => (now || Date.now()) - (dev.spk.at || 0) > SPK_ROTATE_MS;
    async function rotateSpk(dev0, opts) {
        const o = opts || {}, dev = devCopy(dev0);
        await newSpk(dev, box(o), o.now || Date.now());
        prune(dev);
        return dev;
    }
    async function addOpks(dev0, n, opts) {
        const dev = devCopy(dev0), opks = await makeOpks(dev, n, box(opts));
        return { dev, opks };
    }
    /** Inhalt für „publish“ */
    const bundle = dev => ({ ik_dh: dev.idDh.pub, ik_sig: dev.idSig.pub, spk: { id: dev.spk.id, pub: dev.spk.pub, sig: dev.spk.sig }, opks: (dev.pendingOpks || []).slice() });
    /** nach erfolgreichem „publish“: die mitgeschickten Einmal-Schlüssel gelten als hochgeladen */
    function published(dev0, body) {
        const dev = devCopy(dev0), sent = new Set((body.opks || []).map(x => x.id));
        dev.pendingOpks = dev.pendingOpks.filter(x => !sent.has(x.id));
        return dev;
    }
    /** Signatur des signierten Pre-Keys gültig? Sie deckt spk.pub UND ik_dh ab, verbindet also ik_dh mit ik_sig. */
    async function verifySpk(b) {
        const spk = b && b.spk;
        if (!spk || !bytes(b.ik_dh, 32) || !bytes(b.ik_sig, 32) || !bytes(spk.pub, 32) || !bytes(spk.sig, 64)) return false;
        return C.verify(b.ik_sig, spkData(spk.pub, b.ik_dh), spk.sig);
    }

    // ---------------------------------------------------------------- Merkliste (jeder ek wird genau einmal angenommen)
    async function ekTag(ek) { return C.b64(await C.sha256(need(canon(ek), 32))); }
    /** Einträge fallen erst weg, wenn der signierte Pre-Key dazu gelöscht ist (vorher könnte die Nachricht noch einmal angenommen werden) */
    function prune(dev) {
        const have = new Set([dev.spk.id].concat(Object.keys(dev.oldSpk).map(Number)));
        for (const [k, v] of Object.entries(dev.eks)) if (!have.has(v[1])) delete dev.eks[k];
        const ks = Object.keys(dev.eks);
        if (ks.length > MAX_EKS) for (const k of ks.sort((a, b) => dev.eks[a][0] - dev.eks[b][0]).slice(0, ks.length - MAX_EKS)) delete dev.eks[k];
    }

    // ---------------------------------------------------------------- Sitzungen (wie chatsess.js)
    const top = (a, f) => a.reduce((m, s) => (!m || f(s) > f(m) ? s : m), null);
    const age = s => Math.max(s.rx, s.born);
    const seq = list => 1 + list.reduce((n, s) => Math.max(n, s.rx, s.born), 0);
    /** Sitzung zum Senden: zuletzt bestätigte; hat die Gegenseite danach neu begonnen, die neue; haben beide unbeantwortet begonnen, bei
     *  nexus-ses2 der kleinere ek, sonst die eigene */
    function pick(list, ses2) {
        const est = top(list.filter(s => s.rx), s => s.rx), theirs = top(list.filter(s => !s.own && !s.rx), s => s.born);
        if (est) return theirs && theirs.born > est.rx ? theirs : est;
        const mine = top(list.filter(s => s.own), s => s.born);
        if (!mine || !theirs) return mine || theirs;
        return ses2 && less(need(theirs.ek, 32), need(mine.ek, 32)) ? theirs : mine;
    }
    function less(a, b) { for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) return a[i] < b[i]; return false; }
    /** neue Sitzung aufnehmen; prefer = ab sofort zum Senden benutzen */
    function add(list, st, mine, ek, prefer) {
        const n = seq(list);
        Object.assign(st, { own: mine, ek: canon(ek), rx: prefer ? n : 0, born: n });
        list.push(st);
        while (list.length > MAX_SESSIONS) {
            const keep = pick(list, false), old = list.filter(s => s !== st && s !== keep).reduce((m, s) => (!m || age(s) < age(m) ? s : m), null);
            list.splice(list.indexOf(old), 1);
        }
        return n;
    }
    function pinned(pin, needDh) {
        if (!pin || !bytes(pin.ik_sig, 32) || (pin.ik_dh ? !bytes(pin.ik_dh, 32) : needDh)) throw err('alien');
        return { ik_sig: pin.ik_sig, ik_dh: pin.ik_dh || '' };
    }
    /** Sitzung gehört zu den gepinnten Schlüsseln? Ohne gepinnten ik_dh nur selbst begonnene (dort war die Signatur geprüft) */
    const fits = (s, pin) => same(s.remote.ik_sig, pin.ik_sig) && (pin.ik_dh ? same(s.remote.ik_dh, pin.ik_dh) : s.own === true);
    const hasSession = (peer, pin, ses2) => { const p = pinned(pin); return !!pick(((peer && peer.list) || []).filter(s => fits(s, p)), ses2); };
    /** „hello“ erhalten: ab jetzt diese Sitzung benutzen */
    function prefer(peer, session) {
        const list = listOf(peer), s = list.find(x => x.born === session);
        if (s) s.rx = seq(list);
        return { v: 1, list };
    }

    // ---------------------------------------------------------------- X3DH
    /**
     * Sitzung mit einem Gerät der Gegenseite aufbauen. b = Paket vom Server { ik_dh, ik_sig, spk: {id,pub,sig}, opk: {id,pub}|null },
     * opts = { pin: { ik_sig, ik_dh? }, device (Geräte-ID), prefer (Neuaufbau), keys }.
     * → { peer, session, ik_dh } (ik_dh ist jetzt über die Signatur bestätigt und gehört in den Pin)
     */
    async function initiate(dev0, peer0, b0, opts) {
        const o = opts || {}, keys = box(o), dev = devCopy(dev0), list = listOf(peer0), pin = pinned(o.pin);
        const b = pickBundle(b0);
        if (!same(b.ik_sig, pin.ik_sig) || (pin.ik_dh && !same(b.ik_dh, pin.ik_dh)) || (await deviceId(b.ik_sig)) !== o.device) throw err('alien');
        const num = v => Number.isSafeInteger(v) && v > 0;
        if (!num(b.spk.id) || (b.opk && (!num(b.opk.id) || !bytes(b.opk.pub, 32)))) throw err('format');
        if (!(await verifySpk(b))) throw err('spk');
        const ek = await gen(keys);
        const parts = [await dh(keys, dev.idDh.priv, b.spk.pub), await dh(keys, ek.priv, b.ik_dh), await dh(keys, ek.priv, b.spk.pub)];
        if (b.opk) parts.push(await dh(keys, ek.priv, b.opk.pub));
        const sk = await x3dhKey(parts);
        const ad = C.concat(need(dev.idDh.pub, 32), need(dev.idSig.pub, 32), need(b.ik_dh, 32), need(b.ik_sig, 32));
        const dhs = await gen(keys), [rk, cks] = await kdfRk(C.b64(sk), await dh(keys, dhs.priv, b.spk.pub));
        const st = { v: 1, dhs, dhr: b.spk.pub, rk, cks, ckr: null, ns: 0, nr: 0, pn: 0, skipped: {}, ad: C.b64(ad), remote: { ik_dh: b.ik_dh, ik_sig: b.ik_sig } };
        st.pre = { ik_dh: dev.idDh.pub, ik_sig: dev.idSig.pub, ek: ek.pub, spk: b.spk.id, opk: b.opk ? b.opk.id : 0 };   // bis zur ersten Antwort mitschicken
        const session = add(list, st, true, ek.pub, !!o.prefer);
        return { peer: { v: 1, list }, session, ik_dh: b.ik_dh };
    }
    /** erste Nachricht mit Pre-Key-Kopf → neue Sitzung (verbraucht noch nichts) */
    async function accept(dev, pre, keys) {
        need(pre.ik_dh, 32); need(pre.ik_sig, 32); need(pre.ek, 32);
        if (!Number.isInteger(pre.spk) || !(pre.opk === undefined || Number.isInteger(pre.opk))) throw err('format');
        const spk = pre.spk === dev.spk.id ? dev.spk : own(dev.oldSpk, pre.spk) ? dev.oldSpk[pre.spk] : null;
        if (!spk) throw err('spk');
        const parts = [await dh(keys, spk.priv, pre.ik_dh), await dh(keys, dev.idDh.priv, pre.ek), await dh(keys, spk.priv, pre.ek)];
        if (pre.opk) {
            if (!own(dev.opks, pre.opk)) throw err('opk');
            parts.push(await dh(keys, dev.opks[pre.opk].priv, pre.ek));
        }
        const sk = await x3dhKey(parts);
        const ad = C.concat(need(pre.ik_dh, 32), need(pre.ik_sig, 32), need(dev.idDh.pub, 32), need(dev.idSig.pub, 32));
        const st = { v: 1, dhs: { pub: spk.pub, priv: spk.priv }, dhr: null, rk: C.b64(sk), cks: null, ckr: null, ns: 0, nr: 0, pn: 0, skipped: {}, ad: C.b64(ad), remote: { ik_dh: pre.ik_dh, ik_sig: pre.ik_sig } };
        return { st, opk: pre.opk || 0 };
    }

    // ---------------------------------------------------------------- Double Ratchet
    async function skip(st, until) {
        if (!st.ckr) return;
        if (until - st.nr > MAX_SKIP) throw err('skip');
        while (st.nr < until) {
            const [mk, next] = await kdfCk(st.ckr);
            st.ckr = next;
            st.skipped[st.dhr + ':' + st.nr] = mk;
            st.nr++;
        }
        const ks = Object.keys(st.skipped);
        if (ks.length > MAX_SKIP) for (const k of ks.slice(0, ks.length - MAX_SKIP)) delete st.skipped[k];
    }
    async function open(mk, env, ad) {
        const ct = C.unb64(env.c);
        if (!ct || ct.length < 16) throw err('format');
        try { return plainText(await aead('decrypt', mk, ad, ct)); } catch (e) { throw ours(e) ? e : err(e && e.name === 'OperationError' ? 'crypto' : 'keys'); }
    }
    /** entschlüsseln – arbeitet auf einer Kopie, bei Fehler bleibt alles wie es war */
    async function ratchet(st0, env, keys) {
        const st = sessCopy(st0), h = env.h;
        if (typeof h.dh !== 'string' || !Number.isInteger(h.n) || !Number.isInteger(h.pn) || h.n < 0 || h.pn < 0) throw err('format');
        const ad = aadOf(st.ad, h), id = h.dh + ':' + h.n;
        if (own(st.skipped, id)) { const text = await open(st.skipped[id], env, ad); delete st.skipped[id]; return { st, text }; }
        if (h.dh !== st.dhr) {
            need(h.dh, 32);
            await skip(st, h.pn);
            st.pn = st.ns; st.ns = 0; st.nr = 0; st.dhr = h.dh;
            [st.rk, st.ckr] = await kdfRk(st.rk, await dh(keys, st.dhs.priv, st.dhr));
            st.dhs = await gen(keys);
            [st.rk, st.cks] = await kdfRk(st.rk, await dh(keys, st.dhs.priv, st.dhr));
        }
        await skip(st, h.n);
        // selbst begonnen und noch keine Antwort: es gibt keine Empfangskette. Ein leerer Schlüssel wäre jedem bekannt
        if (!st.ckr) throw err('crypto');
        const [mk, next] = await kdfCk(st.ckr);
        st.ckr = next; st.nr++;
        const text = await open(mk, env, ad);
        delete st.pre;   // Gegenseite hat geantwortet → Pre-Key-Kopf nicht mehr nötig
        return { st, text };
    }

    // ---------------------------------------------------------------- Senden und Empfangen
    /**
     * Klartext für EIN Gerät verschlüsseln. opts = { pin, ses2 (Gegenstelle kann nexus-ses2) }.
     * → { peer, env, body, session } – ERST peer und body speichern, DANN body senden. Ohne passende Sitzung: GcError „nosession“.
     * Sitzungen, die nicht (mehr) zum Pin passen, fallen dabei weg.
     */
    async function send(peer0, text, opts) {
        const o = opts || {}, pin = pinned(o.pin);
        // passt nicht zum Pin → weg; ohne gepinnten ik_dh gerade nicht prüfbar → behalten, aber nicht benutzen (wie fitSessions der App)
        const list = listOf(peer0).filter(s => fits(s, pin) || (!pin.ik_dh && same(s.remote.ik_sig, pin.ik_sig))), st = pick(list.filter(s => fits(s, pin)), !!o.ses2);
        if (!st || !st.cks) throw err('nosession');
        if (typeof text !== 'string') throw err('format');
        const plain = C.utf8(text);
        const [mk, next] = await kdfCk(st.cks);
        st.cks = next;
        const h = { dh: st.dhs.pub, pn: st.pn, n: st.ns };
        st.ns++;
        const env = { h, c: C.b64(await aead('encrypt', mk, aadOf(st.ad, h), plain)) };
        if (st.pre) env.pre = Object.assign({}, st.pre);
        return { peer: { v: 1, list }, env, body: JSON.stringify(env), session: st.born };
    }
    /**
     * Eine empfangene 1:1-Nachricht öffnen. env = geparster Body, opts = { device: from_dev laut Server, pin: { ik_sig, ik_dh }, keys }.
     * → { dev, peer, text, session, fresh (neue Sitzung angenommen), opk (verbrauchte Nummer, 0 = keine) }. dev UND peer zusammen mit dem
     * Klartext speichern, dann erst beim Server bestätigen.
     */
    async function receive(dev0, peer0, env0, opts) {
        const o = opts || {}, keys = box(o), dev = devCopy(dev0), list = listOf(peer0), device = o.device, pin = pinned(o.pin, true);
        const env = pickEnv(env0);
        if ((await deviceId(pin.ik_sig)) !== device) throw err('alien');
        const match = r => same(r.ik_sig, pin.ik_sig) && same(r.ik_dh, pin.ik_dh);
        let st, text, session, fresh = false, opk = 0;
        if (env.pre) {
            const pre = env.pre;
            // Kopf immer vollständig und zum Absender-Gerät passend – auch wenn die Sitzung schon bekannt ist
            if (!canon(pre.ek) || !canon(pre.ik_dh) || !bytes(pre.ik_sig, 32) || (await deviceId(pre.ik_sig)) !== device) throw err('alien');
            const was = list.find(s => !s.own && s.ek === canon(pre.ek));
            if (!match(was ? was.remote : pre)) throw err('alien');
            if (was) {
                ({ st, text } = await ratchet(was, env, keys));
                list[list.indexOf(was)] = st; session = was.born;
            } else {
                const tag = await ekTag(pre.ek);
                // Sitzung dazu gibt es hier nicht mehr (verworfen, verdrängt): ohne Neuaufbau schriebe die Gegenseite für immer ins Leere
                if (own(dev.eks, tag)) throw err('replay', true);
                let a;
                try { a = await accept(dev, pre, keys); ({ st, text } = await ratchet(a.st, env, keys)); }
                catch (e) { if (ours(e) && !e.retry) e.heal = true; throw e; }
                if (a.opk) { delete dev.opks[a.opk]; opk = a.opk; }   // erst nach erfolgreichem Entschlüsseln verbraucht
                dev.eks[tag] = [Math.floor(Date.now() / 1000), pre.spk];
                session = add(list, st, false, pre.ek, false); fresh = true;
            }
        } else {
            // vom Server kommt beliebiges JSON: nur Zeichenketten und Zahlen vergleichen
            const h = env.h, dhr = typeof h.dh === 'string' ? h.dh : '';
            const has = s => s.dhr === dhr || Object.keys(s.skipped).some(k => k.startsWith(dhr + ':'));
            const order = list.filter(s => fits(s, pin)).sort((a, b) => (has(b) - has(a)) || (age(b) - age(a)));
            const used = order.some(s => s.dhr === dhr && typeof h.n === 'number' && h.n < s.nr);   // schon gelesen (Wiederholung) – kein Grund, neu aufzubauen
            let first = null;
            for (const was of order) {
                try {
                    ({ st, text } = await ratchet(was, env, keys));
                    st.rx = seq(list); list[list.indexOf(was)] = st; session = was.born;
                    break;
                } catch (e) {
                    if (!ours(e) || e.retry) throw e;
                    st = undefined; first = first || e;
                }
            }
            if (session === undefined) { const e = first || err('nosession'); e.heal = !used; throw e; }
        }
        prune(dev);
        return { dev, peer: { v: 1, list }, text, session, fresh, opk };
    }

    // ---------------------------------------------------------------- Sicherheitsnummer
    /** 60 Ziffern über alle Signaturschlüssel beider Seiten – unabhängig von der Reihenfolge */
    async function safetyNumber(myKeys, theirKeys) {
        const part = async keys => {
            let d = await C.sha256(C.join(keys.slice().sort().map(k => need(k, 32))));
            for (let i = 0; i < 2000; i++) d = await C.sha256(d);
            d = C.concat(d, await C.sha256(C.concat(d, new Uint8Array([1]))));
            let s = '';
            for (let i = 0; i < 30; i += 5) s += String((d[i] * 0x100000000 + (((d[i + 1] << 24) | (d[i + 2] << 16) | (d[i + 3] << 8) | d[i + 4]) >>> 0)) % 100000).padStart(5, '0');
            return s;
        };
        const a = await part(myKeys), b = await part(theirKeys);
        return (a < b ? a + b : b + a).match(/.{5}/g).join(' ');
    }

    return {
        MAX_SKIP, MAX_SESSIONS, MAX_OPKS, OPK_START, OPK_REFILL, OPK_LOW, TOO_OLD: C.TOO_OLD, supported: C.supported, webKeys, canon, deviceId,
        newBackupPair, importX25519,
        newDevice: guard(newDevice), needsRotation, rotateSpk: guard(rotateSpk), addOpks: guard(addOpks), bundle, published, verifySpk: guard(verifySpk), safetyNumber: guard(safetyNumber),
        emptyPeer, hasSession, prefer, initiate: guard(initiate), send: guard(send), receive: guard(receive),
    };
}));
