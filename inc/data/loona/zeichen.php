<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Eigene Zeichnungen der persönlichen Seite (loona.php): Säbelzahn-Emblem, Krallenspur, Sterne, Klangwellen. Nur Schmuck (aria-hidden).
 */

/** Kopf mit Fangzähnen und einem Nova-Stern auf der Stirn; $gross zeigt Mähnenzacken und Sterne */
function loona_emblem(string $klasse, bool $gross = false): string {
    static $n = 0; $id = 'lo-g' . (++$n);
    $s = '<svg class="' . $klasse . '" viewBox="0 0 240 260" aria-hidden="true" focusable="false">'
        . '<defs><linearGradient id="' . $id . '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#74c8f0"/><stop offset="1" stop-color="#ff6fae"/></linearGradient></defs>';
    if ($gross) $s .= '<path fill="url(#' . $id . ')" opacity=".22" d="M120 4 141 46 192 14 186 66 236 70 203 108 234 144 196 148 214 196 171 184 168 236 138 205 120 254 102 205 72 236 69 184 26 196 44 148 6 144 37 108 4 70 54 66 48 14 99 46Z"/>';
    $s .= '<path fill="url(#' . $id . ')" d="M44 34 92 70 120 62 148 70 196 34 188 108 204 134 174 148 162 172 140 164 120 178 100 164 78 172 66 148 36 134 52 108Z"/>'
        . '<path fill="#06111f" d="M58 58 84 78 64 96ZM182 58 156 78 176 96ZM70 112 108 124 104 134 82 130ZM170 112 132 124 136 134 158 130ZM106 146H134L120 160Z"/>'
        . '<path fill="#7eece8" d="M82 118 100 125 97 129 87 127ZM158 118 140 125 143 129 153 127Z"/>'
        . '<path fill="#f2fdff" d="M88 166C88 196 92 220 108 240 103 214 104 190 108 170ZM152 166C152 196 148 220 132 240 137 214 136 190 132 170Z"/>'
        . '<path fill="#f2fdff" d="M120 76 125 93 142 98 125 103 120 120 115 103 98 98 115 93Z"/>';
    if ($gross) $s .= '<g fill="#7eece8" class="lo-funkel"><path d="M22 26 25 35 34 38 25 41 22 50 19 41 10 38 19 35Z"/><path d="M214 206 216 213 223 215 216 217 214 224 212 217 205 215 212 213Z"/><path d="M218 30 220 35 225 37 220 39 218 44 216 39 211 37 216 35Z"/></g>';
    return $s . '</svg>';
}

/** Drei Krallenhiebe als Trenner */
function loona_kralle(string $klasse = 'lo-kralle'): string {
    return '<svg class="' . $klasse . '" viewBox="0 0 96 40" aria-hidden="true" focusable="false">'
        . '<path fill="#74c8f0" d="M2 37C14 24 24 12 40 2 31 15 21 29 8 39Z"/><path fill="#ff6fae" d="M26 39C38 26 50 12 68 1 57 16 46 30 32 40Z"/>'
        . '<path fill="#7eece8" d="M52 38C63 28 73 17 88 9 80 21 71 31 58 40Z"/></svg>';
}

/** Klangwellen (Musik, Sylvan Club): Höhen fest, Bewegung nur per CSS und nur ohne „reduzierte Bewegung“ */
function loona_welle(int $balken = 48): string {
    $s = '<svg class="lo-welle" viewBox="0 0 ' . ($balken * 10) . ' 80" preserveAspectRatio="none" aria-hidden="true" focusable="false">';
    for ($i = 0; $i < $balken; $i++) {
        $h = 10 + (int)round(62 * abs(sin($i * 0.62) * cos($i * 0.23)));
        $s .= '<rect x="' . ($i * 10 + 2) . '" y="' . (40 - $h / 2) . '" width="6" height="' . $h . '" rx="3"/>';
    }
    return $s . '</svg>';
}

/** Emoji als Teil ihres Textes (kein Bedien-Zeichen) */
function loona_emoji(string $z): string { return '<span class="user-content" aria-hidden="true">' . $z . '</span>'; }

/** Bilder der Seite (assets/img/loona/<name>.webp): Breite, Höhe, Beschreibung. Rechte: LIZENZ.txt im selben Ordner */
const LOONA_BILDER = [
    'hii'         => [713, 720, 'Sticker: Loona winkt, in der Sprechblase steht „Hii“ mit einem Herz.'],
    'schlaf'      => [560, 551, 'Sticker: Loona schläft tief und fest, eingekuschelt in Kissen und Decke.'],
    'panne'       => [451, 560, 'Sticker: Loona lacht verlegen, mit einem dicken Schweißtropfen an der Stirn.'],
    'pizza'       => [488, 560, 'Sticker: Loona beißt genüsslich in ein dampfendes Stück Pizza.'],
    'tanz'        => [488, 560, 'Sticker: Loona im pinken Kleid schaut über die Schulter, daneben ein Herz.'],
    'daumen'      => [536, 560, 'Sticker: Loona lacht und zeigt einen Daumen nach oben.'],
    'schuechtern' => [453, 560, 'Sticker: Loona schaut schüchtern zur Seite und wird rot.'],
    'ref'         => [1600, 900, 'Ref Sheet von Loona in mehreren Ansichten: türkises Fell, dunkelblaue Federmähne, Sternenhimmel an den Ohrspitzen, schimmernde Streifen, ein blaues und ein violettes Auge, schwarzes T-Shirt mit der Aufschrift „I don’t care“.'],
];

function loona_bild(string $name, string $klasse = 'lo-sticker', bool $sofort = false): string {
    [$b, $h, $alt] = LOONA_BILDER[$name];
    $v = (int)(@filemtime(APP_ROOT . "/assets/img/loona/$name.webp") ?: 1);
    $pfad = loona_dm() !== '' ? "/a/b-$name.webp" : "assets/img/loona/$name.webp";
    return '<img class="' . $klasse . '" src="' . $pfad . '?v=' . $v . '" width="' . $b . '" height="' . $h . '" alt="' . e($alt) . '" decoding="async"' . ($sofort ? ' fetchpriority="high"' : ' loading="lazy"') . '>';
}
