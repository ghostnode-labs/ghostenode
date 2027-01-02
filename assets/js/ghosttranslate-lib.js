'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Kleiner Baustein für Seiten, die GhostTranslate einbinden (uebersetzer.php, später GhostSky).
 *   GhostTranslate.senden(adresse, { text, target, zweck, provider, source, formality }) → Promise mit
 *     { text, detected, provider, by, note, better, cached, quota } oder { error }
 * zweck: 'privat' | 'lesen' | 'veroeffentlichen' | 'normal' – fehlt er, behandelt der Server den Text als privat (nie DeepL).
 * Die Adresse muss gn-typisch mit guard_post() prüfen und gt_request() ausgeben; das CSRF-Token setzt inc/core/websec.php in Formulare
 * bzw. Abrufe ein. Nichts wird von selbst übersetzt und nichts im Browser gespeichert.
 */
window.GhostTranslate = {
    senden: function (url, fields) {
        var body = fields;
        if (!(fields instanceof FormData)) {
            body = new FormData();
            Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        }
        return fetch(url, { method: 'POST', body: body, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }
};
