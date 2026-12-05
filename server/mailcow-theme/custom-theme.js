/* ghostnode-mailcow-theme – GhostNode-Look für SOGo (Mailcow-Webmail), dunkel („Ghost Mode“)
 * Eigene Umsetzung; installiert von server/ghostnode-root.sh (ghostnode mailcow install|update|theme an|aus).
 * Mailcow lädt diese Datei als data/conf/sogo/custom-theme.js (theme.js im SOGo-Container). Orientierung (nichts kopiert):
 * docs.mailcow.email → SOGo „Themes“, SOGos eigene theme.js (Angular-Material-Paletten über $mdThemingProvider) und Apples
 * Human Interface Guidelines „Dark Mode“ (Grund dunkel, angehobene Flächen etwas heller, keine grellen Weißtöne, Text ≥ 4,5:1).
 *
 * Aufbau (wie die Webseite ghostnode-labs.dev):
 *   Grund       #070b12   tiefster Grund (Lesebereich, Hintergrund hinter Karten)
 *   Fläche      #0d131d   Listen, Inhalt                      (Standard)
 *   angehoben   #141c29   Seitenleiste, Listenköpfe, Menüs      (hue-1)
 *   höher       #1c2636   Auswahl, Hover, Dialoge               (hue-2)
 *   Text        #e6edf5   gedämpftes Weiß (kein reines #fff)   – auf allen Flächen ≥ 12:1
 *   Zweittext   #9aa8bb   auf allen Flächen ≥ 6:1
 *   Hauptfarbe  Cyan #38d5e6 (Knöpfe, Auswahl, Links)          – EINE Hauptfarbe
 *   Kopfleiste  tiefes Petrol #0b3a44 mit hellem Text           – ruhig, nicht grell
 *   Akzent      Gold #f3c262 (Markierungen, Sterne)            – sparsam
 *   Warnung     Rot #ff6b6b
 * Kontrast (Text ≥ 4,5:1) prüft tools/tests/mailcow_root_test.sh anhand dieser Werte. */
(function () {
  'use strict';
  angular.module('SOGo.Common').config(configure);

  configure.$inject = ['$mdThemingProvider'];
  function configure($mdThemingProvider) {
    // Dunkle Flächen: niedrig = heller (Schrift-/Rahmentöne), hoch = dunkler (Gründe). Dunkles Theme nutzt 800/A400 … als Grund.
    $mdThemingProvider.definePalette('gn-ghost', {
      '50': 'e6edf5', '100': 'c9d3e0', '200': '9aa8bb', '300': '1c2636', '400': '18212f',
      '500': '141c29', '600': '111823', '700': '0f1520', '800': '0d131d', '900': '070b12',
      'A100': '1c2636', 'A200': '141c29', 'A400': '0d131d', 'A700': '070b12',
      'contrastDefaultColor': 'light',
      'contrastDarkColors': ['50', '100', '200']
    });
    // Hauptfarbe Cyan; 800/900 = tiefes Petrol für Kopfleisten (heller Text darauf)
    $mdThemingProvider.definePalette('gn-cyan', {
      '50': 'e6fbfd', '100': 'c0f3f8', '200': '96ebf3', '300': '6ae2ee', '400': '4cdbea',
      '500': '38d5e6', '600': '2fbfce', '700': '1f8f9c', '800': '125966', '900': '0b3a44',
      'A100': 'b9f8ff', 'A200': '7df0ff', 'A400': '38d5e6', 'A700': '0b3a44',
      'contrastDefaultColor': 'dark',
      'contrastLightColors': ['700', '800', '900', 'A700']
    });
    // Akzent Gold (sparsam: Sterne, Markierungen, Hinweise)
    $mdThemingProvider.definePalette('gn-gold', {
      '50': 'fff8e6', '100': 'fdeabd', '200': 'fadf96', '300': 'f7d078', '400': 'f5c968',
      '500': 'f3c262', '600': 'dcae52', '700': 'bf9441', '800': '9e7a33', '900': '6f5522',
      'A100': 'ffe9ad', 'A200': 'ffdd80', 'A400': 'f3c262', 'A700': 'e0a93a',
      'contrastDefaultColor': 'dark',
      'contrastLightColors': ['900']
    });
    // Warnung Rot (Löschen, Fehler) – auf dunklem Grund gut lesbar
    $mdThemingProvider.definePalette('gn-red', {
      '50': 'ffecec', '100': 'ffcfcf', '200': 'ffadad', '300': 'ff8a8a', '400': 'ff7a7a',
      '500': 'ff6b6b', '600': 'e85d5d', '700': 'c94c4c', '800': 'a33b3b', '900': '6e2525',
      'A100': 'ffb8b8', 'A200': 'ff8a8a', 'A400': 'ff6b6b', 'A700': 'e85d5d',
      'contrastDefaultColor': 'dark',
      'contrastLightColors': ['800', '900']
    });
    // SOGo nutzt: default = Knöpfe/Auswahl, hue-1 = helle Variante, hue-2/hue-3 = Kopfleisten und Seitenleisten-Kopf
    $mdThemingProvider.theme('default')
      .dark()
      .primaryPalette('gn-cyan', { 'default': '500', 'hue-1': '300', 'hue-2': '900', 'hue-3': '800' })
      .accentPalette('gn-gold', { 'default': '500', 'hue-1': '300', 'hue-2': '600', 'hue-3': 'A200' })
      .warnPalette('gn-red', { 'default': '500', 'hue-1': '300', 'hue-2': '700', 'hue-3': 'A200' })
      .backgroundPalette('gn-ghost', { 'default': '800', 'hue-1': '500', 'hue-2': '300', 'hue-3': '900' });
    $mdThemingProvider.generateThemesOnDemand(false);
  }
})();
