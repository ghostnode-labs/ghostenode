/* ghostnode-mailcow-theme – GhostNode-Look für SOGo (Mailcow-Webmail)
 * Eigene Umsetzung; installiert von server/ghostnode-root.sh (ghostnode mailcow install|update|theme an|aus).
 * Mailcow lädt diese Datei als data/conf/sogo/custom-theme.js (theme.js im SOGo-Container). Orientierung (nichts kopiert):
 * docs.mailcow.email → SOGo „Themes“ und die Beispieldatei von mailcow-dockerized (Angular-Material-Paletten über $mdThemingProvider).
 * Farben wie die Webseite: dunkler Grund (#040609 … #131d2b), Hauptakzent Cyan #38d5e6, zweiter Akzent Gold #f3c262, Warnung Rot #ff5555.
 * Kontrast (Text ≥ 4,5:1) prüft tools/tests/mailcow_root_test.sh anhand dieser Werte. */
(function () {
  'use strict';
  angular.module('SOGo.Common').config(configure);

  configure.$inject = ['$mdThemingProvider'];
  function configure($mdThemingProvider) {
    // Dunkler Grund: 800 = Fläche, 900 = tiefster Grund, 600/300 = angehobene Flächen (Karten, Listenköpfe)
    $mdThemingProvider.definePalette('gn-bg', {
      '50': 'e2e8f0', '100': 'c3cedd', '200': '94a3b8', '300': '1b2940', '400': '17233a',
      '500': '131d2b', '600': '131d2b', '700': '0f1722', '800': '0b1119', '900': '040609',
      'A100': '1b2940', 'A200': '17233a', 'A400': '0f1722', 'A700': '040609',
      'contrastDefaultColor': 'light',
      'contrastDarkColors': ['50', '100', '200']
    });
    // Hauptakzent Cyan
    $mdThemingProvider.definePalette('gn-cyan', {
      '50': 'e6fbfd', '100': 'c0f3f8', '200': '96ebf3', '300': '6ae2ee', '400': '4cdbea',
      '500': '38d5e6', '600': '2fbfce', '700': '26a5b2', '800': '1e8b96', '900': '126069',
      'A100': 'b9f8ff', 'A200': '7df0ff', 'A400': '38d5e6', 'A700': '00bcd4',
      'contrastDefaultColor': 'dark',
      'contrastLightColors': ['900']
    });
    // Zweiter Akzent Gold
    $mdThemingProvider.definePalette('gn-gold', {
      '50': 'fff8e6', '100': 'fdeabd', '200': 'fadf96', '300': 'f7d078', '400': 'f5c968',
      '500': 'f3c262', '600': 'dcae52', '700': 'bf9441', '800': '9e7a33', '900': '6f5522',
      'A100': 'ffe9ad', 'A200': 'ffdd80', 'A400': 'f3c262', 'A700': 'e0a93a',
      'contrastDefaultColor': 'dark',
      'contrastLightColors': ['900']
    });
    // Warnung Rot
    $mdThemingProvider.definePalette('gn-red', {
      '50': 'ffeaea', '100': 'ffc8c8', '200': 'ffa3a3', '300': 'ff8080', '400': 'ff6666',
      '500': 'ff5555', '600': 'e64a4a', '700': 'c43d3d', '800': 'a03030', '900': '701f1f',
      'A100': 'ffb3b3', 'A200': 'ff8080', 'A400': 'ff5555', 'A700': 'e64a4a',
      'contrastDefaultColor': 'dark',
      'contrastLightColors': ['900']
    });
    $mdThemingProvider.theme('default')
      .dark()
      .primaryPalette('gn-cyan', { 'default': '500', 'hue-1': '300', 'hue-2': '700', 'hue-3': 'A200' })
      .accentPalette('gn-gold', { 'default': '500', 'hue-1': '300', 'hue-2': '700', 'hue-3': 'A200' })
      .warnPalette('gn-red', { 'default': '500', 'hue-1': '300', 'hue-2': '700', 'hue-3': 'A200' })
      .backgroundPalette('gn-bg', { 'default': '800', 'hue-1': '300', 'hue-2': '600', 'hue-3': '900' });
    $mdThemingProvider.generateThemesOnDemand(false);
  }
})();
