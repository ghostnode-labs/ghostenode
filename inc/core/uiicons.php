<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Bedien-Zeichen (Besitzerin 2026-12-22: keine Emojis als Symbole): kleine einfarbige Zeichen in Textfarbe aus dem Sprite assets/img/ui.svg
 * (Generator tools/build-ui-icons.php, Gegenstück im Browser: assets/js/ui-icons.js). Immer Schmuck neben Text (aria-hidden);
 * steht ein Zeichen allein in einem Knopf, braucht der Knopf title oder aria-label.
 */
function gn_ui(string $name, string $class = ''): string {
    static $v = null;
    $v ??= (int)@filemtime(dirname(__DIR__, 2) . '/assets/img/ui.svg');
    $h = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<svg class="gn-ui' . ($class !== '' ? ' ' . $h($class) : '') . '" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="assets/img/ui.svg?v=' . $v . '#' . $h($name) . '"></use></svg>';
}

/** Zeichen → Bedien-Zeichen: für mitgelieferte Listen, deren Zeichen erst bei der Ausgabe ersetzt werden (gn_sym) */
const GN_UI_EMOJI = [
    '👕'=>'farbe', '🔏'=>'schloss', '🧑‍🎨'=>'farbe', '🪪'=>'person', '🚦'=>'warnung', '✋'=>'stopp', '⛓'=>'link', '🚧'=>'warnung', '🔜'=>'sanduhr', '🎂'=>'geschenk', '🚆'=>'welt', '🏖'=>'sonne', '👗'=>'farbe', '🧪'=>'idee', '🧀'=>'ziel', '🧸'=>'herz', '🧵'=>'farbe', '🧶'=>'farbe', '🪡'=>'bearbeiten', '🧦'=>'paket', '🎒'=>'paket', '🧳'=>'paket', '🦊'=>'pfote', '⚖'=>'buch', '☕'=>'herz', '🍖'=>'pfote', '🍷'=>'tropfen', '📐'=>'bearbeiten', '💸'=>'muenze', '🍕'=>'herz', '🛡'=>'schild', '🏋'=>'person', '🍔'=>'herz', '🛒'=>'korb', '🧭'=>'ort', '🇪🇺'=>'welt', '🦠'=>'ziel', '⛩'=>'haus', '⚔'=>'werkzeug', '🔫'=>'ziel', '🍅'=>'uhr', '🩺'=>'trend', '🔖'=>'lesezeichen', '🧚'=>'funke', '💾'=>'speichern', '🗑'=>'loeschen', '🧹'=>'loeschen', '✏'=>'bearbeiten', '✎'=>'bearbeiten', '✍'=>'bearbeiten', '📝'=>'bearbeiten', '🖌'=>'bearbeiten', '🖍'=>'bearbeiten', '🔗'=>'link', '📎'=>'link', '🪢'=>'link', '🔎'=>'suchen', '🔍'=>'suchen', '📋'=>'kopieren', '⬇'=>'herunterladen', '⤵'=>'herunterladen', '⬆'=>'hochladen', '📤'=>'hochladen', '⏏'=>'hochladen', '📥'=>'eingang', '📨'=>'senden', '✈'=>'senden', '🛫'=>'senden', '➕'=>'plus', '✖'=>'kreuz', '❌'=>'fehler', '✅'=>'ok', '✔'=>'ok', '☑'=>'ok', '⚠'=>'warnung', '🚨'=>'warnung', '🆘'=>'warnung', '☢'=>'warnung', '☠'=>'warnung', 'ℹ'=>'info', '❓'=>'frage', '❔'=>'frage', '🤔'=>'frage', '🛑'=>'stopp', '⛔'=>'stopp', '🚫'=>'verboten', '🔞'=>'schild', '🔒'=>'schloss', '🔐'=>'schloss', '🔓'=>'offen', '🔑'=>'schluessel', '🗝'=>'schluessel', '🛡'=>'schild', '🦺'=>'schild', '🕒'=>'uhr', '🕘'=>'uhr', '🕐'=>'uhr', '🕑'=>'uhr', '⏱'=>'uhr', '⏰'=>'uhr', '⌚'=>'uhr', '⏳'=>'sanduhr', '⌛'=>'sanduhr', '🟢'=>'punkt', '🔴'=>'punkt', '🟡'=>'punkt', '🟣'=>'punkt', '🟠'=>'punkt', '⚫'=>'punkt', '🟦'=>'punkt', '🟧'=>'punkt', '🟩'=>'punkt', '🟥'=>'punkt', '⬛'=>'punkt', '⚪'=>'kreis', '🔘'=>'kreis', '⭐'=>'stern', '🌟'=>'stern', '💫'=>'stern', '❤'=>'herz', '💖'=>'herz', '💜'=>'herz', '♥'=>'herz', '💗'=>'herz', '💓'=>'herz', '💕'=>'herz', '💞'=>'herz', '💘'=>'herz', '💙'=>'herz', '💚'=>'herz', '💛'=>'herz', '🖤'=>'herz', '🤍'=>'herz', '💔'=>'herz', '🫶'=>'herz', '💑'=>'herz', '🔔'=>'glocke', '📣'=>'glocke', '📢'=>'glocke', '🪧'=>'glocke', '🔕'=>'glocke-aus', '👁'=>'auge', '👀'=>'auge', '🙈'=>'auge-zu', '🤫'=>'auge-zu', '⏸'=>'pause', '⏹'=>'halt', '⏺'=>'aufnahme', '🔺'=>'aufnahme', '⏭'=>'ueberspringen', '⏩'=>'ueberspringen', '▶'=>'play', '🎞'=>'play', '📽'=>'play', '👤'=>'person', '🧑'=>'person', '🧍'=>'person', '🚶'=>'person', '🏃'=>'person', '🧒'=>'person', '🙋'=>'person', '🧘'=>'person', '👥'=>'personen', '🤝'=>'personen', '🫂'=>'personen', '👯'=>'personen', '⚙'=>'zahnrad', '🎛'=>'zahnrad', '🎚'=>'zahnrad', '🛠'=>'werkzeug', '🔧'=>'werkzeug', '🧰'=>'werkzeug', '🔨'=>'werkzeug', '⛏'=>'werkzeug', '🪚'=>'werkzeug', '🛟'=>'werkzeug', '🌐'=>'welt', '🌍'=>'welt', '🌎'=>'welt', '🌏'=>'welt', '🗺'=>'welt', '🏠'=>'haus', '🏡'=>'haus', '🏘'=>'haus', '🏗'=>'haus', '🏛'=>'haus', '🏰'=>'haus', '🏨'=>'haus', '🏦'=>'haus', '💬'=>'chat', '🗨'=>'chat', '💭'=>'chat', '🗣'=>'chat', '✉'=>'brief', '📧'=>'brief', '📬'=>'brief', '💌'=>'brief', '📮'=>'brief', '📭'=>'brief', '📞'=>'telefon', '☎'=>'telefon', '📁'=>'ordner', '📂'=>'ordner', '🗂'=>'ordner', '🗃'=>'ordner', '📄'=>'datei', '📜'=>'datei', '📰'=>'datei', '🗞'=>'datei', '🧾'=>'datei', '📑'=>'datei', '📓'=>'datei', '📔'=>'datei', '🖼'=>'bild', '🏞'=>'bild', '🌅'=>'bild', '🌃'=>'bild', '🌌'=>'bild', '📸'=>'kamera', '📷'=>'kamera', '🎥'=>'video', '🎬'=>'video', '📺'=>'video', '🎦'=>'video', '🎵'=>'musik', '🎶'=>'musik', '🎼'=>'musik', '💿'=>'musik', '🔊'=>'ton', '🔈'=>'ton', '🔇'=>'stumm', '🎙'=>'mikrofon', '🎤'=>'mikrofon', '🎧'=>'kopfhoerer', '👂'=>'kopfhoerer', '📅'=>'kalender', '🗓'=>'kalender', '📆'=>'kalender', '📍'=>'ort', '🚩'=>'ort', '📌'=>'ort', '⚑'=>'flagge', '🏳'=>'flagge', '🏴'=>'flagge', '🏁'=>'flagge', '🏷'=>'etikett', '📚'=>'buch', '📖'=>'buch', '📘'=>'buch', '📒'=>'buch', '📕'=>'buch', '📊'=>'statistik', '📈'=>'trend', '📉'=>'trend', '🗄'=>'datenbank', '🗜'=>'datenbank', '🛢'=>'datenbank', '🖥'=>'monitor', '💻'=>'monitor', '🐧'=>'monitor', '🪟'=>'monitor', '⌨'=>'monitor', '📱'=>'handy', '📲'=>'handy', '📴'=>'handy', '📶'=>'handy', '🎮'=>'controller', '🕹'=>'controller', '🎰'=>'controller', '🥽'=>'brille', '🕶'=>'brille', '🧩'=>'puzzle', '🧱'=>'puzzle', '🪝'=>'puzzle', '📦'=>'paket', '🧳'=>'paket', '🎒'=>'paket', '🚚'=>'paket', '🛒'=>'korb', '🛍'=>'korb', '🪙'=>'muenze', '💶'=>'muenze', '💰'=>'muenze', '💸'=>'muenze', '💳'=>'muenze', '💱'=>'muenze', '💼'=>'muenze', '🎁'=>'geschenk', '🏆'=>'pokal', '🏅'=>'pokal', '🥇'=>'pokal', '🥈'=>'pokal', '🥉'=>'pokal', '🎓'=>'pokal', '👑'=>'krone', '💠'=>'krone', '💎'=>'krone', '⚡'=>'blitz', '🔌'=>'blitz', '🚀'=>'blitz', '💥'=>'blitz', '🔥'=>'feuer', '🌶'=>'feuer', '☀'=>'sonne', '🌤'=>'sonne', '⛅'=>'sonne', '🌞'=>'sonne', '🌕'=>'sonne', '🌙'=>'mond', '🌑'=>'mond', '🌒'=>'mond', '🌓'=>'mond', '🌔'=>'mond', '🌖'=>'mond', '🌗'=>'mond', '🌘'=>'mond', '☾'=>'mond', '😴'=>'mond', '💤'=>'mond', '☁'=>'wolke', '🌧'=>'wolke', '🌦'=>'wolke', '⛈'=>'wolke', '🌨'=>'wolke', '🌫'=>'wolke', '🌈'=>'wolke', '☔'=>'wolke', '💧'=>'tropfen', '💦'=>'tropfen', '🌊'=>'tropfen', '❄'=>'tropfen', '🌡'=>'tropfen', '🧊'=>'tropfen', '🎨'=>'farbe', '🖨'=>'farbe', '💡'=>'idee', '🧠'=>'idee', '🪄'=>'idee', '🐾'=>'pfote', '🦊'=>'pfote', '🐺'=>'pfote', '🐱'=>'pfote', '🐶'=>'pfote', '🐰'=>'pfote', '🐼'=>'pfote', '🦁'=>'pfote', '🐯'=>'pfote', '🦇'=>'pfote', '🐷'=>'pfote', '🦦'=>'pfote', '🦌'=>'pfote', '🐢'=>'pfote', '🐟'=>'pfote', '🐭'=>'pfote', '😺'=>'pfote', '🐣'=>'pfote', '🐕'=>'pfote', '🐈'=>'pfote', '🦉'=>'pfote', '🦝'=>'pfote', '🦨'=>'pfote', '🐍'=>'pfote', '🐻'=>'pfote', '🦚'=>'pfote', '🦓'=>'pfote', '😻'=>'pfote', '🐴'=>'pfote', '🐑'=>'pfote', '🐐'=>'pfote', '🐔'=>'pfote', '🪽'=>'pfote', '🐸'=>'pfote', '🐝'=>'pfote', '🦆'=>'pfote', '🪿'=>'pfote', '🫎'=>'pfote', '🐇'=>'pfote', '🦋'=>'pfote', '🦗'=>'pfote', '🐙'=>'pfote', '🐘'=>'pfote', '🐦'=>'pfote', '🦖'=>'pfote', '🐉'=>'pfote', '🥚'=>'pfote', '🌸'=>'pfote', '🌼'=>'pfote', '🌲'=>'pfote', '🌿'=>'pfote', '🍂'=>'pfote', '🌳'=>'pfote', '🌴'=>'pfote', '🌱'=>'pfote', '🌷'=>'pfote', '💮'=>'pfote', '🎭'=>'maske', '😀'=>'maske', '😄'=>'maske', '😁'=>'maske', '😉'=>'maske', '😎'=>'maske', '😊'=>'maske', '🙂'=>'maske', '😐'=>'maske', '🥺'=>'maske', '😳'=>'maske', '😠'=>'maske', '😡'=>'maske', '😢'=>'maske', '😕'=>'maske', '😮'=>'maske', '😂'=>'maske', '😤'=>'maske', '😍'=>'maske', '🤩'=>'maske', '😜'=>'maske', '😌'=>'maske', '🤧'=>'maske', '😈'=>'maske', '👽'=>'maske', '👻'=>'maske', '💀'=>'maske', '💩'=>'maske', '🤖'=>'maske', '🧚'=>'maske', '🧌'=>'maske', '👃'=>'maske', '🎲'=>'wuerfel', '🃏'=>'wuerfel', '🎱'=>'wuerfel', '🔮'=>'wuerfel', '🧮'=>'wuerfel', '🔢'=>'wuerfel', '🎯'=>'ziel', '✨'=>'funke', '🎉'=>'funke', '🎊'=>'funke', '🥳'=>'funke', '🆕'=>'funke', '🎆'=>'funke', '🎄'=>'funke', '🎃'=>'funke', '🎪'=>'funke', '🎟'=>'funke', '🎫'=>'funke', '🎡'=>'funke', '🎢'=>'funke', '🪩'=>'funke', '🔋'=>'batterie', '🪫'=>'batterie', '🔄'=>'neu-laden', '🔁'=>'neu-laden', '↺'=>'neu-laden', '♻'=>'neu-laden', '🌀'=>'neu-laden', '🚪'=>'abmelden', '📇'=>'liste', '🗳'=>'liste', '☰'=>'menue', '🛰'=>'server', '📡'=>'server', '🔭'=>'chip', '🧷'=>'anheften', '⬅'=>'zurueck', '➡'=>'weiter', '🔜'=>'weiter', '🔀'=>'sortieren', '🅿'=>'gitter',
];

/** führendes/enthaltenes Bildzeichen (ohne typografische Zeichen) samt Ketten (Hautton, ZWJ, Flaggen) */
const GN_EMOJI_SEQ = '(?:(?![©®™‼⁉↔↕↖↗↘↙↩↪▪▫▶◀◻◼◽◾✓✕✗★☆])\p{Extended_Pictographic}|[\x{1F1E6}-\x{1F1FF}])(?:\x{FE0F}|[\x{1F3FB}-\x{1F3FF}]|\x{20E3}|\x{200D}\p{Extended_Pictographic}|[\x{1F1E6}-\x{1F1FF}])*';

/** Zustand → Zeichen: Farbe (Klasse gn-st-…, ui.css) UND eigene Form UND Name für Screenreader – nie nur ein gleicher Punkt in zwei Farben */
const GN_DOT_ICONS = ['ok' => 'punkt', 'warn' => 'warnung', 'bad' => 'fehler', 'off' => 'kreis', 'info' => 'info'];
/** farbige Kreise aus Listen: Zustand und Farbname als Beschriftung */
const GN_DOT_EMOJI = ['🟢' => ['ok', 'grün'], '🟡' => ['warn', 'gelb'], '🟠' => ['warn', 'orange'], '🔴' => ['bad', 'rot'], '⚫' => ['off', 'schwarz'], '⚪' => ['off', 'grau'], '🟣' => ['info', 'violett']];
function gn_dot(string $state, string $label): string {
    if (!isset(GN_DOT_ICONS[$state])) $state = 'off';
    $l = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    return '<span class="gn-st gn-st-' . $state . '" role="img" aria-label="' . $l . '" title="' . $l . '">' . gn_ui(GN_DOT_ICONS[$state]) . '</span>';
}

/**
 * Zeichen eines Listeneintrags → HTML: Name eines Bedien-Zeichens oder bekanntes Emoji → Zeichen; alles andere (selbst gewählt) als
 * maskierter Text. Ersetzt htmlspecialchars($eintrag['icon']) an der Ausgabestelle.
 */
function gn_sym(string $icon, string $class = ''): string {
    $k = preg_replace('/[\x{FE0F}]|[\x{1F3FB}-\x{1F3FF}]/u', '', $icon) ?? $icon;
    if (isset(GN_DOT_EMOJI[$k])) return gn_dot(...GN_DOT_EMOJI[$k]);
    if (isset(GN_UI_EMOJI[$k])) return gn_ui(GN_UI_EMOJI[$k], $class);
    if (in_array($k, GN_UI_EMOJI, true)) return gn_ui($k, $class);
    return htmlspecialchars($icon, ENT_QUOTES, 'UTF-8');
}

/**
 * Bildzeichen aus eigenem Text der Seite entfernen (Versionshinweise, Befehlslisten, alte Vorgaben). Entfernt nur Zeichen samt einem
 * Leerzeichen – bereits maskiertes HTML bleibt maskiert. „🔞 ***“ bleibt als „18+ ***“, ein einzelnes 🔞 wird zu „18+“.
 */
function gn_klar(string $s): string {
    if (!preg_match('/' . GN_EMOJI_SEQ . '/u', $s)) return $s;
    $s = preg_replace('/🔞\x{FE0F}?(?=\s*(?:\*\*\*|[^\s\p{L}\p{N}]*$))/u', '18+', $s) ?? $s;
    return trim(preg_replace('/(?:' . GN_EMOJI_SEQ . ') ?/u', '', $s) ?? $s) ;
}
