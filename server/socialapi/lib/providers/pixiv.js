// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Pixiv – PLATZHALTER, es wird nichts abgerufen.
 * Es gibt keine dokumentierte öffentliche API; die Nutzungsbedingungen (policies.pixiv.net, Art. 14, Fassung 2026-06-22) verbieten
 * massenhafte automatische Zugriffe und das Sammeln von Werken per Programm. Einstufung: Grauzone – nur Besitzerin
 * (docs/social-api.md 3.3). Der Platzhalter hält Schalter (SOCIALAPI_GREY_PIXIV=1) und Recht („grauzone“) schon fest,
 * damit ein späterer Einbau nie versehentlich für alle offen ist.
 */
const M = require('../model');
module.exports = function create({ cfg }) {
    const todo = async () => { throw M.err(501, 'not_implemented', 'Pixiv ist noch nicht eingebaut (Grauzone – nur Besitzerin, siehe docs/social-api.md).'); };
    return {
        id: 'pixiv', label: 'Pixiv', verdict: 'grauzone',
        status() { const e = cfg.pixiv.grey; return { enabled: e, mode: e ? 'platzhalter' : '', grey: true, caps: { feed: false, post: false, user: false, search: false, autocomplete: false }, hint: 'Grauzone – nur Besitzerin; Platzhalter, nichts wird abgerufen' }; },
        key(type, id) { if (!/^[0-9A-Za-z_@.-]{1,60}$/.test(String(id || ''))) throw M.err(400, 'bad_request', 'Ungültige Angabe.'); return String(id); },
        sorts: ['new'], feed: todo, post: todo, user: todo, search: todo, autocomplete: todo,
    };
};
