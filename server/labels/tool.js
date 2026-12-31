// SPDX-License-Identifier: AGPL-3.0-only
// Hilfsprogramm für „ghostnode labels“: rechnet nur, kein Netz außer „ws“. Geheimnisse ausschließlich über stdin, nie als Argument.
//   didkey                               stdin: Schlüssel (hex) → did:key
//   probe DIDKEY SRC                     stdin: Schlüssel (hex) → signiert eine Probe und prüft sie gegen DIDKEY
//   verify DIDKEY                        stdin: queryLabels-Antwort → prüft alle Signaturen
//   plc-plan DIDKEY ENDPUNKT             stdin: PLC-Daten → was ergänzt würde (alles Vorhandene bleibt)
//   plc-weg                              stdin: PLC-Daten → Plan ohne die zwei Labeler-Einträge (Rückweg)
//   plc-signiert                         stdin: {vorher, plan, operation} → prüft, dass nichts anderes geändert wird
//   record                               stdin: {"record":…|null,"definitionen":…|null,"jetzt":ISO} → Datensatz bei Änderung
//   ws URL                               prüft Upgrade und Rahmen über einen Cursor in der Zukunft
'use strict';
const { loadKey, signLabel, verifyLabel } = require('./sign');
const { check, MAX_CUSTOM, BASE, labelerRecord } = require('./defs');

const LABEL_VM = 'atproto_label', LABEL_SVC = 'atproto_labeler';

function plcPlan(data, didKey, endpoint, remove = false) {
  const vm = data && data.verificationMethods, sv = data && data.services, rk = data && data.rotationKeys;
  // nie auf unvollständigen Daten arbeiten: signPlcOperation ersetzt ganze Felder
  if (!vm || !sv || !Array.isArray(rk) || !rk.length || !vm.atproto || !sv.atproto_pds) throw new Error('PLC-Daten unvollständig – nichts geändert');
  const verificationMethods = { ...vm }, services = { ...sv };
  if (remove) { delete verificationMethods[LABEL_VM]; delete services[LABEL_SVC]; }
  else {
    if (!/^did:key:zQ3s[1-9A-HJ-NP-Za-km-z]+$/.test(didKey)) throw new Error('kein secp256k1-Schlüssel');
    if (!/^https:\/\/[a-z0-9.-]+$/.test(endpoint)) throw new Error('Endpunkt ungültig');
    verificationMethods[LABEL_VM] = didKey;
    services[LABEL_SVC] = { type: 'AtprotoLabeler', endpoint };
  }
  const changes = [];
  const note = (name, a, b) => { if (canon(a) !== canon(b)) changes.push({ name, vorher: a === undefined ? null : a, nachher: b === undefined ? null : b }); };
  note('verificationMethods.' + LABEL_VM, vm[LABEL_VM], verificationMethods[LABEL_VM]);
  note('services.' + LABEL_SVC, sv[LABEL_SVC], services[LABEL_SVC]);
  return { aendern: changes.length > 0, changes, body: { verificationMethods, services } };
}

// Das vom PDS signierte Ergebnis muss genau dem Plan entsprechen und sonst nichts ändern
function plcSigned({ vorher, plan, operation }) {
  if (!vorher || !plan || !plan.body || !operation) throw new Error('unvollständig');
  const same = (a, b, was) => { if (canon(a) !== canon(b)) throw new Error('die signierte Änderung weicht ab: ' + was); };
  same(operation.type, 'plc_operation', 'type');
  same(operation.rotationKeys, vorher.rotationKeys, 'rotationKeys');
  same(operation.alsoKnownAs, vorher.alsoKnownAs, 'alsoKnownAs');
  same(operation.verificationMethods, plan.body.verificationMethods, 'verificationMethods');
  same(operation.services, plan.body.services, 'services');
  return 'ok';
}

function canon(v) {
  if (v === undefined) return 'null';
  if (Array.isArray(v)) return '[' + v.map(canon).join(',') + ']';
  if (v && typeof v === 'object') return '{' + Object.keys(v).sort().map((k) => JSON.stringify(k) + ':' + canon(v[k])).join(',') + '}';
  return JSON.stringify(v);
}

// Der Server prüft die Definitionen des Dienstes noch einmal (er veröffentlicht sie als root)
function recordPlan({ record, definitionen, jetzt }) {
  const custom = [];
  for (const d of (definitionen && definitionen.eigene) || []) {
    if (!check(d) && custom.length < MAX_CUSTOM && !custom.some((c) => c.val === d.val)) custom.push(d);
  }
  const have = new Set(custom.map((d) => d.val));
  // schon Veröffentlichtes nie stillschweigend streichen (z. B. Definitionsdatei des Dienstes verloren)
  const lost = ((record && record.policies && record.policies.labelValues) || []).filter((v) => !have.has(v) && !BASE.some((b) => b.val === v));
  if (lost.length) throw new Error('im Datensatz stehen Abzeichen, die der Dienst nicht kennt: ' + lost.join(', '));
  const defs = { all: () => [...BASE, ...custom.sort((a, b) => (a.val < b.val ? -1 : 1))] };
  const want = labelerRecord(defs, (record && record.createdAt) || jetzt);
  return { aendern: !record || canon(record) !== canon(want), record: want };
}

function wsCheck(url, ms = 8000) {
  return new Promise((resolve) => {
    const u = new URL('/xrpc/com.atproto.label.subscribeLabels', url);
    u.protocol = u.protocol === 'http:' ? 'ws:' : 'wss:';
    u.search = '?cursor=999999999999999';
    let ws;
    const end = (ok) => { clearTimeout(t); try { ws.close(); } catch { /* egal */ } resolve(ok); };
    const t = setTimeout(() => end(false), ms);
    ws = new WebSocket(u);
    ws.binaryType = 'arraybuffer';
    ws.onmessage = (e) => end(Buffer.from(e.data).includes('FutureCursor'));
    ws.onerror = () => end(false);
  });
}

const stdin = async () => { const c = []; for await (const d of process.stdin) c.push(d); return Buffer.concat(c).toString('utf8'); };

async function main([cmd, a, b]) {
  if (cmd === 'didkey') return console.log(loadKey(await stdin()).didKey);
  if (cmd === 'probe') {
    const key = loadKey(await stdin());
    const l = { src: b, uri: `at://${b}/app.bsky.actor.profile/self`, val: 'furry', neg: false, cts: new Date().toISOString() };
    if (key.didKey !== a || !verifyLabel(a, l, signLabel(key, l))) throw new Error('Signatur passt nicht zum veröffentlichten Schlüssel');
    return console.log('ok');
  }
  if (cmd === 'verify') {
    const { labels } = JSON.parse(await stdin());
    for (const l of labels) {
      if (!l.sig || !verifyLabel(a, l, Buffer.from(l.sig.$bytes, 'base64'))) throw new Error('Label-Signatur ungültig');
    }
    return console.log(labels.length);
  }
  if (cmd === 'plc-plan') return console.log(JSON.stringify(plcPlan(JSON.parse(await stdin()), a, b)));
  if (cmd === 'plc-weg') return console.log(JSON.stringify(plcPlan(JSON.parse(await stdin()), '', '', true)));
  if (cmd === 'plc-signiert') return console.log(plcSigned(JSON.parse(await stdin())));
  if (cmd === 'record') return console.log(JSON.stringify(recordPlan(JSON.parse(await stdin()))));
  if (cmd === 'ws') { if (!(await wsCheck(a))) throw new Error('kein Datenstrom'); return console.log('ok'); }
  throw new Error('unbekannter Befehl');
}

if (require.main === module) main(process.argv.slice(2)).catch((e) => { console.error(e.message); process.exit(1); });

module.exports = { plcPlan, plcSigned, recordPlan, wsCheck, canon };
