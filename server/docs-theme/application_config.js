// SPDX-License-Identifier: AGPL-3.0-only
/* GhostNode: Einstellungen für die CryptPad-Oberfläche (ghostnode docs theme an|aus kopiert diese Datei nach <cryptpad>/customize/).
 * Orientierung: docs.cryptpad.org → Admin-Handbuch „Customization“, customize.dist/application_config.js (Tag 2026.10.2; nur das Modulgerüst unten
 * ist dort vorgegeben), www/common/boot2.js (liest defaultDarkTheme). Sonst bleibt alles auf den Vorgaben. */
(() => {
const factory = (AppConfig) => {
    // Standard ist der dunkle GhostNode-Look, auch wenn das Betriebssystem hell ist; wer „hell“ in den Einstellungen wählt, behält es.
    AppConfig.defaultDarkTheme = true;
    // Datenschutz-Link (Fußzeile + „Über CryptPad“): Datenschutzerklärung der eigenen GhostNode-Webseite. Die Adresse setzt
    // „ghostnode docs“ beim Einspielen ein (Platzhalter unten); ohne gültige Adresse bleibt der Link weg.
    var gnSite = '@GN_SITE@';
    if (/^https:\/\/[a-z0-9.-]+$/.test(gnSite)) { AppConfig.privacy = gnSite + '/datenschutz.php'; }
    // Ausgeblendete Apps (docs.conf: DOCS_APPS_OFF, „ghostnode docs einstellungen apps-aus=…“): „ghostnode docs“ setzt eine geprüfte Liste ein
    // (Platzhalter unten). Offizieller Weg: AppConfig.availablePadTypes (application_config_internal.js, Tag 2026.10.2) – entfernte Apps leiten
    // zum Laufwerk um. Hier zusätzlich nur bekannte Namen, nie „drive“.
    var gnAppsOff = '@GN_APPS_OFF@';
    if (/^[a-z]+(,[a-z]+)*$/.test(gnAppsOff) && Array.isArray(AppConfig.availablePadTypes)) {
        var gnKnown = ['sheet', 'doc', 'presentation', 'pad', 'kanban', 'code', 'form', 'poll', 'whiteboard', 'slide', 'diagram'];
        var gnOff = gnAppsOff.split(',').filter(function (a) { return gnKnown.indexOf(a) !== -1; });
        AppConfig.availablePadTypes = AppConfig.availablePadTypes.filter(function (a) { return gnOff.indexOf(a) === -1; });
    }
    return AppConfig;
};

// Do not change code below
if (typeof(module) !== 'undefined' && module.exports) {
    module.exports = factory(
        require('../www/common/application_config_internal.js')
    );
} else if ((typeof(define) !== 'undefined' && define !== null) && (define.amd !== null)) {
    define(['/common/application_config_internal.js'], factory);
}

})();
