<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Erzeugt die kleinen Bedien-Zeichen: assets/img/ui.svg (Sprite mit <symbol>), assets/css/ui.css und assets/js/ui-icons.js.
 * Eigene Zeichnungen (keine fremden Sets oder Marken), 24×24, einfarbig in Textfarbe, kantig wie die Seitenbilder, ohne Kachel.
 *   php tools/build-ui-icons.php            schreibt beide Dateien
 *   php tools/build-ui-icons.php --blatt F  zusätzlich Kontaktbogen (HTML) nach F
 * Schreibweise: Flächen durch „;“ getrennt (Überlappungen in EINER Fläche werden ausgespart), Kürzel @c @r @o wie bei den Seitenbildern.
 */
require_once __DIR__ . '/build-page-icons.php';   // nur pi_path(); der Lauf dort startet nur bei direktem Aufruf
require_once __DIR__ . '/../inc/core/uiicons.php';

const UI_MOTIVE = [
    // Aktionen
    'speichern' => 'M3 3h14l4 4v14H3zM7 3v6h9V3zM7 13v6h10v-6z',
    'loeschen' => 'M9 2h6l1 2h5v3H3V4h5zM5 9h14l-1 13H6zM9 11v9h2v-9zM13 11v9h2v-9z',
    'bearbeiten' => 'M15.5 3l5.5 5.5L9 20.5 2 22l1.500-7z;M13.500 8l2.500 2.500-8 8L5.500 16z',
    'teilen' => '@c(18,5,3.500)@c(6,12,3.500)@c(18,19,3.500);M8 10l7.500-5 1.200 1.800-7.500 5zM8 14l7.500 5 1.200-1.800-7.500-5z',
    'suchen' => '@c(10,10,8)@c(10,10,5);M14 16.500L16.500 14 22 19.500 19.500 22z',
    'kopieren' => 'M8 2h13v15h-4v-2h2V4h-9v2H8z;M3 7h12v15H3zM5 9v11h8V9z',
    'herunterladen' => 'M10 3h4v8h4l-6 7-6-7h4zM3 17h3v2h12v-2h3v5H3z',
    'hochladen' => 'M12 3l6 7h-4v8h-4v-8H6zM3 17h3v2h12v-2h3v5H3z',
    'senden' => 'M2 11L22 3l-6 19-5-7-4 5v-7z',
    'plus' => 'M10 3h4v7h7v4h-7v7h-4v-7H3v-4h7z',
    'minus' => '@r(3,10,18,4)',
    'kreuz' => 'M5.500 3L12 9.500 18.500 3 21 5.500 14.500 12l6.500 6.500-2.500 2.500-6.500-6.500L5.500 21 3 18.500 9.500 12 3 5.500z',
    'haken' => 'M2 12.500l3-3 4.500 4.500L19 4.500l3 3L9.500 20z',
    'neu-laden' => 'M12 3c3 0 5.500 1.500 7 3.500l2-2V11h-6.500l2.300-2.300A6 6 0 0 0 12 6a6 6 0 0 0-6 6H3a9 9 0 0 1 9-9zM3 13h6.500l-2.300 2.300A6 6 0 0 0 12 18a6 6 0 0 0 6-6h3a9 9 0 0 1-16 5.500l-2 2z',
    'zurueck' => 'M10 4v5h11v6H10v5L2 12z',
    'weiter' => 'M14 4l8 8-8 8v-5H3V9h11z',
    'hoch' => 'M12 2l8 8h-5v11H9V10H4z',
    'runter' => 'M9 3h6v11h5l-8 8-8-8h5z',
    'extern' => 'M3 5h7v3H6v10h10v-4h3v7H3z;M13 3h8v8l-3-3-6 6-2-2 6-6z',
    'link' => 'M10 6l4-4h4l4 4v4l-4 4h-4l-2-2 2-2 1 1h2l2-2V7l-2-2h-2l-3 3zM14 18l-4 4H6l-4-4v-4l4-4h4l2 2-2 2-1-1H7l-2 2v2l2 2h2l3-3z',
    'anheften' => 'M7 2h10v3l-2 1v5l4 3v3h-6v5l-1 2-1-2v-5H5v-3l4-3V6L7 5z',
    'lesezeichen' => 'M5 2h14v20l-7-5-7 5z',
    'filter' => 'M2 3h20l-7.500 9v9l-5-3v-6z',
    'sortieren' => 'M7 3l5 6H9v12H5V9H2zM17 21l-5-6h3V3h4v12h3z',
    'menue' => '@r(3,4,18,3)@r(3,10.500,18,3)@r(3,17,18,3)',
    'mehr' => '@r(2,10,4,4)@r(10,10,4,4)@r(18,10,4,4)',
    'vollbild' => 'M3 3h7v3H6v4H3zM14 3h7v7h-3V6h-4zM3 14h3v4h4v3H3zM18 14h3v7h-7v-3h4z',
    'anmelden' => 'M11 3h10v18H11v-3h7V6h-7zM2 10h8V6l7 6-7 6v-4H2z',
    'abmelden' => 'M3 3h10v3H6v12h7v3H3zM9 10h7V6l7 6-7 6v-4H9z',
    'drucken' => 'M6 2h12v5H6zM2 8h20v10h-4v-4H6v4H2zM7 15h10v7H7z',
    // Status
    'warnung' => 'M12 2l11 19H1zM10.500 9l.500 6h2l.500-6zM11 17v2h2v-2z',
    'ok' => 'M7 2h10l5 5v10l-5 5H7l-5-5V7zM6 12l2-2 3 3 5.500-5.500 2 2L11 17z',
    'fehler' => 'M7 2h10l5 5v10l-5 5H7l-5-5V7zM7 9l2-2 3 3 3-3 2 2-3 3 3 3-2 2-3-3-3 3-2-2 3-3z',
    'info' => '@c(12,12,10)M10.500 10h3v8h-3zM10.500 5.500h3v3h-3z',
    'frage' => '@c(12,12,10)M8 9.500C8 7 9.500 5.500 12 5.500s4 1.500 4 3.800c0 2.700-2.700 3-2.700 5.200h-2.600c0-3 2.500-3.300 2.500-5 0-.8-.5-1.400-1.200-1.400s-1.300.6-1.300 1.400zM10.500 16h3v3h-3z',
    'ausruf' => '@c(12,12,10)M10.500 5.500h3v8h-3zM10.500 15.500h3v3h-3z',
    'stopp' => 'M7.500 2h9L22 7.500v9L16.500 22h-9L2 16.500v-9zM6 10.500v3h12v-3z',
    'verboten' => '@c(12,12,10)@c(12,12,7);M5 7l2-2 12 12-2 2z',
    'schloss' => 'M6 10V8a6 6 0 0 1 12 0v2h2v12H4V10zM9 10h6V8a3 3 0 0 0-6 0zM11 14v4h2v-4z',
    'offen' => 'M9 10h11v12H4V10h2V7a6 6 0 0 1 11.500-2.300L15 6a3 3 0 0 0-6 1zM11 14v4h2v-4z',
    'schluessel' => '@c(7.500,12,6)@c(6.500,12,2);M13 10.500h10v4h-2v3h-3v-3h-2v3h-3z',
    'schild' => 'M12 2l9 3v7c0 5-4 8-9 10-5-2-9-5-9-10V5z',
    'uhr' => '@c(12,12,10)@c(12,12,7.500);M11 7h2v4.500l3.500 2.500-1.200 1.700L11 13z',
    'sanduhr' => 'M5 2h14v3h-2v2l-3.500 5 3.500 5v2h2v3H5v-3h2v-2l3.500-5L7 7V5H5zM9 5v1l3 4.500L15 6V5z',
    'punkt' => '@c(12,12,7)',
    'kreis' => '@c(12,12,9)@c(12,12,5.500)',
    'stern' => 'M12 2l3 6.500 7 1-5 5 1.200 7L12 18l-6.200 3.500 1.200-7-5-5 7-1z',
    'herz' => 'M12 21L2 11V7l4-4h3l3 3 3-3h3l4 4v4z',
    'glocke' => 'M12 2l2 2c3 1 4 4 4 7v4l3 3v1H3v-1l3-3v-4c0-3 1-6 4-7zM9 20h6l-3 3z',
    'glocke-aus' => 'M12 2l2 2c3 1 4 4 4 7v4l3 3v1h-4L7 9c.500-2 1.500-4 3-5zM6 12l7 7H3v-1l3-3zM9 20h6l-3 3zM2 4l2-2 18 18-2 2z',
    'auge' => 'M1 12c3-5 6.500-7 11-7s8 2 11 7c-3 5-6.500 7-11 7s-8-2-11-7zM12 7.500a4.500 4.500 0 1 0 0 9 4.500 4.500 0 0 0 0-9z;@c(12,12,2)',
    'auge-zu' => 'M2 8l2.500-1C6 10 9 12 12 12s6-2 7.500-5L22 8l-2 4 2 3-2 1.500-2-3-2.500 1 .500 3.500h-2.500L13 15h-2l-.500 3H8l.500-3.500-2.500-1-2 3L2 15l2-3z',
    'play' => 'M6 3l15 9-15 9z',
    'pause' => '@r(5,3,5,18)@r(14,3,5,18)',
    'halt' => '@r(5,5,14,14)',
    'aufnahme' => '@c(12,12,10)@c(12,12,7.500);@c(12,12,5)',
    'ueberspringen' => 'M3 4l9 8-9 8zM12 4l9 8-9 8z',
    // Dinge
    'person' => '@c(12,7,5);M3 22c0-6 3.500-9 9-9s9 3 9 9z',
    'personen' => '@c(9,8,4);M1 21c0-5 3-8 8-8s8 3 8 8z;M15 4a4 4 0 0 1 0 8 7 7 0 0 0 0-8zM17 13c4 .500 6 3.500 6 8h-4c0-3-.500-6-2-8z',
    'zahnrad' => 'M10 2h4l.500 3 2 1 2.500-2 3 3-2 2.500 1 2 3 .500v4l-3 .500-1 2 2 2.500-3 3-2.500-2-2 1-.500 3h-4l-.500-3-2-1L5 22l-3-3 2-2.500-1-2L0 14v-4l3-.500 1-2L2 5l3-3 2.500 2 2-1zM12 8.500a3.500 3.500 0 1 0 0 7 3.500 3.500 0 0 0 0-7z',
    'werkzeug' => 'M16 2a6 6 0 0 0-5.500 8.500L2 19l3 3 8.500-8.500A6 6 0 0 0 22 8l-4 3.500-4-1-1-4L16.500 3z',
    'welt' => '@c(12,12,10)@c(12,12,8);@r(3,11,18,2);M12 3c3 2.500 4.500 5.500 4.500 9S15 18.500 12 21c-3-2.500-4.500-5.500-4.500-9S9 5.500 12 3zm0 3c-1.700 1.800-2.500 3.800-2.500 6s.8 4.200 2.500 6c1.700-1.800 2.500-3.800 2.500-6S13.700 7.800 12 6z',
    'haus' => 'M12 2l11 10h-3v10h-6v-7h-4v7H4V12H1z',
    'chat' => 'M2 3h20v14H10l-6 5v-5H2z',
    'brief' => 'M2 5h20v2l-10 7L2 7zM2 10l10 7 10-7v10H2z',
    'eingang' => 'M3 3h18l2 10v8H1v-8zM5 6l-1.500 7H8l1 3h6l1-3h4.500L19 6z',
    'telefon' => 'M3 3h6l2 6-3 2c1.500 3 3.500 5 6.500 6.500l2-3 6 2v6h-3C10.500 22 2 13.500 2 4z',
    'ordner' => 'M2 4h8l2 3h10v13H2z',
    'datei' => 'M5 2h10l5 5v15H5zM14 3v5h5zM8 12v2h9v-2zM8 16v2h9v-2z',
    'bild' => 'M2 3h20v18H2zM4 5v12l5-6 4 4 3-3 4 5V5zM15 7v3h3V7z',
    'kamera' => 'M8 4h8l2 3h4v13H2V7h4zM12 9a4.500 4.500 0 1 0 0 9 4.500 4.500 0 0 0 0-9z',
    'video' => 'M2 6h13v12H2zM16 10l6-4v12l-6-4z',
    'musik' => 'M8 4l13-2v14a3.500 3 0 1 1-3-3V7l-7 1v11a3.500 3 0 1 1-3-3z',
    'ton' => 'M2 8h5l6-5v18l-6-5H2zM15 8a5 5 0 0 1 0 8v-2.500a2.500 2.500 0 0 0 0-3zM16 3a10 10 0 0 1 0 18v-2.500a7.500 7.500 0 0 0 0-13z',
    'stumm' => 'M2 8h5l6-5v18l-6-5H2zM15 9l2-1 2 2 2-2 1.500 2-2 2 2 2-1.500 2-2-2-2 2-2-1 2.500-3z',
    'mikrofon' => '@o(8.500,2,7,12,3.500);M4.500 10h2.500a5 5 0 0 0 10 0h2.500a7.500 7.500 0 0 1-6 7.300V19h3.500v3h-10v-3H10.500v-1.700a7.500 7.500 0 0 1-6-7.300z',
    'kopfhoerer' => 'M2 13C2 7 6 3 12 3s10 4 10 10v8h-6v-8h3c0-4-3-7-7-7s-7 3-7 7h3v8H2z',
    'kalender' => 'M6 2h3v2h6V2h3v2h3v18H3V4h3zM5 10v10h14V10zM7 12h4v4H7z',
    'ort' => 'M12 1.500a8 8 0 0 1 8 8c0 5-8 13-8 13s-8-8-8-13a8 8 0 0 1 8-8zM12 6.500a3 3 0 1 0 0 6 3 3 0 0 0 0-6z',
    'flagge' => '@r(4,2,3,20);M8 3h13l-3 5 3 5H8z',
    'etikett' => 'M2 2h10l10 10-10 10L2 12zM7 5a2 2 0 1 0 0 4 2 2 0 0 0 0-4z',
    'buch' => 'M2 4c4-1 7 0 9 2v15c-2-2-5-2-9-1zM22 4c-4-1-7 0-9 2v15c2-2 5-2 9-1z',
    'liste' => '@r(3,4,4,4)@r(10,4.500,11,3)@r(3,10,4,4)@r(10,10.500,11,3)@r(3,16,4,4)@r(10,16.500,11,3)',
    'gitter' => '@r(3,3,8,8)@r(13,3,8,8)@r(3,13,8,8)@r(13,13,8,8)',
    'statistik' => '@r(3,12,4,9)@r(10,7,4,14)@r(17,3,4,18)',
    'trend' => 'M2 17l7-7 4 4 5-5-3-3h8v8l-3-3-7 7-4-4-4.500 5z',
    'datenbank' => 'M3 5c0-4 18-4 18 0v2c0 4-18 4-18 0zM3 10c3 3 15 3 18 0v4c-3 4-15 4-18 0zM3 17c3 3 15 3 18 0v2c0 4-18 4-18 0z',
    'server' => 'M3 3h18v8H3zM6 6v2h2V6zM3 13h18v8H3zM6 16v2h2v-2z',
    'wolke' => 'M7 19c-3 0-5-2-5-5s2-4.500 4.500-4.500C7 6 9.500 4 12.500 4S18 6 18.500 9C21 9.500 23 11.500 23 14s-2 5-5 5z',
    'chip' => 'M6 6h12v12H6zM9 9v6h6V9zM8 2h2v3H8zM14 2h2v3h-2zM8 19h2v3H8zM14 19h2v3h-2zM2 8h3v2H2zM2 14h3v2H2zM19 8h3v2h-3zM19 14h3v2h-3z',
    'monitor' => 'M2 3h20v14H2zM4 5v10h16V5zM8 19h8v3H8z',
    'handy' => 'M6 2h12v20H6zM8 5v13h8V5zM11 19v2h2v-2z',
    'controller' => 'M6 6h12l4 4 1 9-4 1-4-4H9l-4 4-4-1 1-9zM6 9v2H4v2h2v2h2v-2h2v-2H8V9zM15 9v2h2V9zM17 12v2h2v-2z',
    'brille' => 'M2 7h20v11h-6l-3-4h-2l-3 4H2zM5 10v4h4v-4zM15 10v4h4v-4z',
    'puzzle' => 'M9 4a3 3 0 0 1 6 0v1h5v5h-1a3 3 0 0 0 0 6h1v5h-6v-1a2 2 0 0 0-4 0v1H4v-6h1a2.500 2.500 0 0 0 0-5H4V5h5z',
    'paket' => 'M12 2l10 5v10l-10 5-10-5V7zM5 8l7 3.500L19 8l-7-3.500zM11 13.500v5.500h2v-5.500z',
    'korb' => 'M8 3l2 1-3 6h10l-3-6 2-1 3.500 7H23v3h-2l-2 9H5l-2-9H1v-3h3.500z',
    'muenze' => '@c(12,12,10)@c(12,12,7.500);M10.500 7h3v10h-3z',
    'geschenk' => 'M7 3h3l2 3 2-3h3v3l-1 1h6v5H2V7h6L7 6zM4 14h7v8H4zM13 14h7v8h-7z',
    'pokal' => 'M7 2h10v2h5v4l-3 4h-3l-2.500 3v3H17v4H7v-4h3.500v-3L8 12H5L2 8V4h5zM4 6v1.500L6 10h1V6zM17 6v4h1l2-2.500V6z',
    'krone' => 'M2 6l5 5 5-8 5 8 5-5-2 12H4zM4 19.500h16V22H4z',
    'blitz' => 'M13 1L4 14h6l-1 9 11-14h-7z',
    'feuer' => 'M12 1c2 5 8 8 8 14a8 8 0 0 1-16 0c0-3 1.500-5 3-6 0 2 .5 3 2 3.500C8 8 10 4 12 1zM12 14c-2 2-3 3-3 5a3 3 0 0 0 6 0c0-2-1-3-3-5z',
    'sonne' => '@c(12,12,5);@r(11,1,2,4)@r(11,19,2,4)@r(1,11,4,2)@r(19,11,4,2);M3.500 5L5 3.500l3 3L6.500 8zM16 6.500l3-3L20.500 5l-3 3zM3.500 19l3-3L8 17.500l-3 3zM16 17.500l1.500-1.500 3 3-1.500 1.500z',
    'mond' => 'M14 2a10 10 0 1 0 8 13 8 8 0 0 1-8-13z',
    'tropfen' => 'M12 1.500c4 6 7 9.500 7 13.500a7 7 0 0 1-14 0c0-4 3-7.500 7-13.500z',
    'farbe' => 'M12 2c6 0 10 4 10 8.500 0 3-2 4.500-5 4.500h-2.500l.500 3c0 2-1.500 4-3.500 4C6 22 2 17.500 2 12S6 2 12 2zM6 10v3h3v-3zM9 5.500v3h3v-3zM15 6v3h3V6z',
    'idee' => 'M12 2a7.500 7.500 0 0 1 4 14v2H8v-2a7.500 7.500 0 0 1 4-14zM8 19.500h8V22H8z',
    'rakete' => 'M12 1c4 3 5 7 4 13l4 4v4l-5-3H9l-5 3v-4l4-4C7 8 8 4 12 1zM12 6.500a2.500 2.500 0 1 0 0 5 2.500 2.500 0 0 0 0-5z',
    'pfote' => '@c(5,10,2.500)@c(9.500,5,2.500)@c(15,5,2.500)@c(19.500,10,2.500);M12 11c4 0 6.500 5 6.500 7.500S16 22 12 20.500C8 22 5.500 21 5.500 18.500S8 11 12 11z',
    'maske' => 'M2 4c7 2 13 2 20 0v8c0 6-4.500 10-10 10S2 18 2 12zM6 9l1 3h4l-1-3zM14 9l-1 3h4l1-3zM8 15c2 4 6 4 8 0z',
    'wuerfel' => 'M3 3h18v18H3zM6 6v3h3V6zM15 6v3h3V6zM10.500 10.500v3h3v-3zM6 15v3h3v-3zM15 15v3h3v-3z',
    'ziel' => '@c(12,12,10)@c(12,12,7.500);@c(12,12,5)@c(12,12,2.500)',
    'funke' => 'M10 2l2.500 7.500L20 12l-7.500 2.500L10 22l-2.500-7.500L0 12l7.500-2.500zM19 2l1.200 2.800L23 6l-2.800 1.200L19 10l-1.200-2.800L15 6l2.800-1.200z',
    'qr' => 'M3 3h8v8H3zM5 5v4h4V5zM13 3h8v8h-8zM15 5v4h4V5zM3 13h8v8H3zM5 15v4h4v-4zM13 13h3v3h-3zM18 13h3v3h-3zM16 16h2v2h-2zM13 18h3v3h-3zM18 18h3v3h-3z',
    'batterie' => 'M2 7h18v10H2zM4 9v6h11V9zM21 10h2v4h-2z',
];

function ui_paths(string $motif): string {
    return implode('', array_map(static fn($s) => '<path fill-rule="evenodd" d="' . pi_path($s) . '"/>', explode(';', $motif)));
}
function ui_sprite(): string {
    $o = '<svg xmlns="http://www.w3.org/2000/svg">';
    foreach (UI_MOTIVE as $n => $m) $o .= "\n" . '<symbol id="' . $n . '" viewBox="0 0 24 24">' . ui_paths($m) . '</symbol>';
    return $o . "\n</svg>\n";
}
/** Skript für den Browser: Vorlage tools/ui-icons.tpl.js + Zuordnung aus inc/core/uiicons.php */
function ui_js(): string {
    return str_replace('/*MAP*/{}', json_encode(['n' => array_keys(UI_MOTIVE), 'e' => GN_UI_EMOJI, 'd' => GN_DOT_EMOJI, 'i' => GN_DOT_ICONS], JSON_UNESCAPED_UNICODE), file_get_contents(__DIR__ . '/ui-icons.tpl.js'));
}
/** Stile: Größe der Zeichen und das Zeichen vor Meldungen (Status = Farbe + Zeichen + Text) */
function ui_css(): string {
    $mask = static fn(string $n) => 'url("data:image/svg+xml,' . str_replace(['%20', '%22', '%3D', '%3A', '%2F'], [' ', "'", '=', ':', '/'], rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">' . ui_paths(UI_MOTIVE[$n]) . '</svg>')) . '")';
    $css = "/* automatisch erzeugt von tools/build-ui-icons.php */\n.gn-ui{width:1.05em;height:1.05em;fill:currentColor;vertical-align:-.16em;flex:0 0 auto;pointer-events:none}\n";
    foreach (['ok' => 'ok', 'err' => 'fehler', 'warn' => 'warnung'] as $class => $icon)
        $css .= ".flash.$class::before{content:\"\";display:inline-block;width:1.05em;height:1.05em;margin-right:.45em;vertical-align:-.16em;background:currentColor;-webkit-mask:{$mask($icon)} center/contain no-repeat;mask:{$mask($icon)} center/contain no-repeat}\n";
    $css .= ".rl-cnt::before{content:\"\";display:inline-block;width:1em;height:1em;margin-right:.3em;vertical-align:-.14em;background:currentColor;-webkit-mask:{$mask('person')} center/contain no-repeat;mask:{$mask('person')} center/contain no-repeat}\n";
    // Zustände: je eine Farbe (mindestens 3:1 auf dunklem und hellem Grund) – die Form unterscheidet sich zusätzlich
    $css .= ".gn-st{display:inline-flex;align-items:center;vertical-align:-.14em}\n";
    foreach (['ok' => '#2f9e55', 'warn' => '#b07d00', 'bad' => '#e0454a', 'off' => '#7a8494', 'info' => '#8a6cf0'] as $s => $c) $css .= ".gn-st-$s{color:$c}\n";
    return $css;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $root = dirname(__DIR__);
    file_put_contents("$root/assets/img/ui.svg", ui_sprite());
    file_put_contents("$root/assets/css/ui.css", ui_css());
    file_put_contents("$root/assets/js/ui-icons.js", ui_js());
    echo count(UI_MOTIVE) . " Zeichen geschrieben\n";
    if (($i = array_search('--blatt', $argv, true)) !== false && isset($argv[$i + 1])) {
        $svg = static fn(string $n, int $px) => '<svg width="' . $px . '" height="' . $px . '" viewBox="0 0 24 24" fill="currentColor">' . ui_paths(UI_MOTIVE[$n]) . '</svg>';
        $big = ''; $small = '';
        foreach (array_keys(UI_MOTIVE) as $n) { $big .= '<figure>' . $svg($n, 56) . '<figcaption>' . $n . '</figcaption></figure>'; }
        foreach ([16, 14] as $px) { $small .= '<p>'; foreach (array_keys(UI_MOTIVE) as $n) $small .= $svg($n, $px) . ' '; $small .= '</p>'; }
        file_put_contents($argv[$i + 1], '<meta charset=utf8><style>body{margin:0;font:12px sans-serif;width:1200px}section{padding:14px}.g{display:grid;grid-template-columns:repeat(12,1fr);gap:8px}figure{margin:0;text-align:center}svg{vertical-align:middle}.d{background:#070b12;color:#dfe7f2;line-height:28px}.w{background:#faf9f5;color:#141413;line-height:28px}</style>'
            . '<section class="d g">' . $big . '</section><section class="d">' . $small . '</section><section class="w">' . $small . '</section>');
    }
}
