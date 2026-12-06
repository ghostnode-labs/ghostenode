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
