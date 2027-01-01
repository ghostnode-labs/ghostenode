// SPDX-License-Identifier: AGPL-3.0-only
// Abzeichen-Definitionen: 8 Grundwerte fest im Code (Namen, Texte und Zustand änderbar, Kürzel und Art nie), eigene Abzeichen aus dem signierten Abgleich (SYNC.md).
// Der Dienst prüft alle Regeln selbst, vergisst ein Kürzel nie und übernimmt severity/blurs usw. nie von außen.
'use strict';
const fs = require('node:fs');
const path = require('node:path');

const MAX_CUSTOM = 40;
const SELF_DE = 'Selbst gewählt, nicht geprüft.';
const SELF_EN = 'Self-selected, not verified.';

const base = (val, art, de, en, textDe, textEn) => ({ val, art, zustand: 'aktiv', name_de: de, name_en: en, text_de: textDe, text_en: textEn });
const BASE = [
  base('furry', 'selbst', 'Furry', 'Furry', SELF_DE, SELF_EN),
  base('fursuiter', 'selbst', 'Fursuiter', 'Fursuiter', SELF_DE, SELF_EN),
  base('dj', 'selbst', 'DJ', 'DJ', SELF_DE, SELF_EN),
  base('vrchat-creator', 'selbst', 'VRChat Creator', 'VRChat creator', SELF_DE, SELF_EN),
  base('artist', 'selbst', 'Artist', 'Artist', SELF_DE, SELF_EN),
  base('convention', 'selbst', 'Convention-Gast', 'Convention attendee', SELF_DE, SELF_EN),
  base('flauschbande', 'vergabe', 'Flauschbande', 'Flauschbande', 'Von GhostNode vergeben, mit Einwilligung der Person.', "Granted by GhostNode with the person's consent."),
  base('ghostnode-team', 'vergabe', 'GhostNode Team', 'GhostNode team', 'Gehört zum GhostNode-Team.', 'Member of the GhostNode team.'),
];
const BASE_VALS = new Map(BASE.map((d) => [d.val, d]));
// Geänderte Grundwerte gehen vor, sonst gilt der feste Wert; eigene Abzeichen danach, nach Kürzel sortiert
function merged(list) {
  const changed = new Map(list.filter((d) => BASE_VALS.has(d.val)).map((d) => [d.val, d]));
  return [...BASE.map((b) => changed.get(b.val) || b), ...list.filter((d) => !BASE_VALS.has(d.val)).sort((a, b) => (a.val < b.val ? -1 : 1))];
}
const countCustom = (list) => list.filter((d) => !BASE_VALS.has(d.val)).length;

// Werte mit fester Bedeutung bei Bluesky/Ozone (global oder üblich) – nie als eigenes Abzeichen
const RESERVED = new Set(['porn', 'sexual', 'nudity', 'graphic-media', 'sexual-figurative', 'gore', 'corpse', 'self-harm', 'nsfl', 'spam',
  'impersonation', 'bot', 'scam', 'misleading', 'misinformation', 'rumor', 'intolerant', 'harassment', 'threat', 'rude', 'illegal',
  'security', 'violence', 'extremist', 'csam', 'dmca-violation', 'doxxing', 'unsafe-link', 'unauthenticated', 'hide', 'warn',
  'takedown', 'suspend', 'verified', 'trusted-verifier', 'moderator', 'admin', 'official']);
// 18+-Sperrwortliste: ganze Wörter bzw. Wortanfänge (Kürzel an „-“ getrennt, Texte an Nicht-Buchstaben)
const ADULT_WORDS = new Set(['sex', 'sexy', 'nude', 'nudes', 'nudity', 'nackt', 'kink', 'kinky', 'adult', 'adults', 'xxx', 'murr', 'cum']);
const ADULT_STEMS = ['porn', 'nsfw', 'fetis', 'fetish', 'erot', 'bdsm', 'hentai', 'yiff', 'sexual', 'sexuell', 'murrsuit', 'onlyfans'];

function adultWord(text) {
  const t = String(text).toLowerCase();
  if (/(^|[^0-9])18\s*\+|\+\s*18($|[^0-9])/.test(t)) return true;
  return t.split(/[^\p{L}0-9]+/u).some((w) => ADULT_WORDS.has(w) || ADULT_STEMS.some((s) => w.startsWith(s)));
}

// Nur a–z und „-“: Ziffern zeigt die Bluesky-App bei eigenen Labels nie an (CUSTOM_LABEL_VALUE_RE in @atproto/api)
const VAL_RE = /^[a-z][a-z-]{1,30}[a-z]$/;
const textOk = (s, max) => typeof s === 'string' && s.trim() !== '' && [...s].length <= max && !/[\u0000-\u0008\u000b-\u001f\u007f]/.test(s);

// → null (ok) oder Grund
function check(d) {
  if (!d || typeof d !== 'object') return 'Form';
  if (typeof d.val !== 'string' || (!BASE_VALS.has(d.val) && !VAL_RE.test(d.val))) return 'Kürzel';   // feste Kürzel gelten, wie sie sind („dj“)
  if (RESERVED.has(d.val)) return 'reserviert';
  if (BASE_VALS.has(d.val) && (d.art !== BASE_VALS.get(d.val).art || d.angelegt !== 1)) return 'Grundwert';   // Art bleibt; „angelegt“ ist hier fest 1
  if (d.art !== 'selbst' && d.art !== 'vergabe') return 'Art';
  if (d.zustand !== 'aktiv' && d.zustand !== 'stillgelegt') return 'Zustand';
  if (!Number.isSafeInteger(d.angelegt) || d.angelegt <= 0) return 'angelegt';
  if (!textOk(d.name_de, 64) || !textOk(d.name_en, 64) || !textOk(d.text_de, 300) || !textOk(d.text_en, 300)) return 'Text';
  if ([d.val, d.name_de, d.name_en, d.text_de, d.text_en].some(adultWord)) return '18+';
  return null;
}
const clean = (d) => ({ val: d.val, art: d.art, zustand: d.zustand, angelegt: d.angelegt, name_de: d.name_de, name_en: d.name_en, text_de: d.text_de, text_en: d.text_en });

class Definitions {
  constructor(file) {
    this.file = file; this.fassung = 0; this.custom = new Map();
    let raw;
    try { raw = fs.readFileSync(file, 'utf8'); } catch (e) { if (e.code === 'ENOENT') return; throw e; }
    const j = JSON.parse(raw);   // beschädigt → Start bricht ab (sonst wären gesperrte Kürzel vergessen)
    this.fassung = j.fassung;
    for (const d of j.eigene) this.custom.set(d.val, d);
  }

  get(val) { return this.custom.get(val) || BASE_VALS.get(val); }
  all() { return merged([...this.custom.values()]); }

  // Fehlende Definitionen ändern nichts; abgelehnte lassen den bisherigen Stand stehen. → Liste der Ablehnungen
  merge(fassung, list) {
    const rejected = [];
    if (!Number.isSafeInteger(fassung) || fassung < this.fassung) return rejected;   // älterer Stand: nichts übernehmen
    const next = new Map(this.custom);
    for (const d of list) {
      let why = check(d);
      if (!why) {
        const old = next.get(d.val);
        if (old && old.art !== d.art) why = 'Art geändert';
        else if (old && old.angelegt !== d.angelegt) why = 'Kürzel neu vergeben';
        else if (!old && !BASE_VALS.has(d.val) && countCustom([...next.values()]) >= MAX_CUSTOM) why = 'mehr als ' + MAX_CUSTOM;
        else next.set(d.val, clean(d));
      }
      if (why) rejected.push({ val: String(d && d.val).slice(0, 40), why });
    }
    const json = (m) => JSON.stringify([...m.values()]);
    if (fassung !== this.fassung || json(next) !== json(this.custom)) {
      this.#save(fassung, next);
      this.fassung = fassung; this.custom = next;
    }
    return rejected;
  }

  #save(fassung, map) {
    fs.mkdirSync(path.dirname(this.file), { recursive: true, mode: 0o700 });
    const tmp = this.file + '.neu';
    const fd = fs.openSync(tmp, 'w', 0o600);
    try { fs.writeSync(fd, JSON.stringify({ fassung, eigene: [...map.values()] }) + '\n'); fs.fsyncSync(fd); } finally { fs.closeSync(fd); }
    fs.renameSync(tmp, this.file);
  }
}

// app.bsky.labeler.service – Darstellung steht fest im Code
function labelerRecord(defs, createdAt) {
  const all = defs.all();
  return {
    $type: 'app.bsky.labeler.service',
    policies: {
      labelValues: all.map((d) => d.val),
      labelValueDefinitions: all.map((d) => ({
        identifier: d.val, severity: 'inform', blurs: 'none', defaultSetting: 'warn', adultOnly: false,
        locales: [{ lang: 'de', name: d.name_de, description: d.text_de }, { lang: 'en', name: d.name_en, description: d.text_en }],
      })),
    },
    subjectTypes: [], reasonTypes: [],   // keine Meldestelle
    createdAt,
  };
}

module.exports = { BASE, merged, countCustom, RESERVED, MAX_CUSTOM, VAL_RE, Definitions, adultWord, check, labelerRecord };
