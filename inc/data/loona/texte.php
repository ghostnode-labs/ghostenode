<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite: änderbare Texte. Die Vorgaben stehen in den Seiten (seiten/*.php), jeder Textblock hat dort einen festen Schlüssel
 * „seite.name“. Gespeichert werden nur Abweichungen: settings loona_texte (JSON Schlüssel => Text), loona_texte_alt (je Seite die
 * vorige Fassung, zum Zurücknehmen). Auszeichnung: nur **fett** und [Text](seitenname) auf eigene Unterseiten; alles andere ist Text.
 * Der Editor selbst (inc/data/loona/editor.php) läuft nur unter der Hauptadresse für die Besitzerin.
 */

const LOONA_TEXT_FELD = 4000;      // Zeichen je Feld
const LOONA_TEXT_GESAMT = 60000;   // Zeichen aller Abweichungen zusammen (settings.value: MEDIUMTEXT bei MySQL)

/** Beschriftungen im Editor */
const LOONA_TEXT_NAMEN = [
    'start.titel' => 'Große Überschrift', 'start.unter' => 'Zeile unter der Überschrift', 'start.haupt' => 'Begrüßung',
    'start.untertitel' => 'Kurzbeschreibung (klein, auch für Suche und Vorschau)',
    'start.furry_titel' => 'Kachel Furry – Überschrift', 'start.furry_text' => 'Kachel Furry – Text',
    'start.vrchat_titel' => 'Kachel VRChat – Überschrift', 'start.vrchat_text' => 'Kachel VRChat – Text',
    'start.gaming_titel' => 'Kachel Gaming – Überschrift', 'start.gaming_text' => 'Kachel Gaming – Text',
    'start.technik_titel' => 'Kachel Technik – Überschrift', 'start.technik_text' => 'Kachel Technik – Text',
    'start.conventions_titel' => 'Kachel Conventions – Überschrift', 'start.conventions_text' => 'Kachel Conventions – Text',
    'start.musik_titel' => 'Kachel Musik – Überschrift', 'start.musik_text' => 'Kachel Musik – Text',
    'start.hier' => 'Überschrift „Was gibt’s hier?“',
    'start.weg_ueber' => 'Wegweiser: Über mich', 'start.weg_fursona' => 'Wegweiser: Fursona', 'start.weg_fursuit' => 'Wegweiser: Fursuit',
    'start.weg_conventions' => 'Wegweiser: Conventions', 'start.weg_sylvanclub' => 'Wegweiser: The Sylvan Club',
    'start.weg_grenzen' => 'Wegweiser: Meine Grenzen', 'start.weg_kontakt' => 'Wegweiser: Kontakt',

    'ueber.titel' => 'Seitenüberschrift', 'ueber.haupt' => 'Haupttext (der erste Absatz steht groß)',
    'ueber.kurz_titel' => 'Kasten: Überschrift', 'ueber.kurz' => 'Kasten: Kurz & knapp',
    'ueber.kennen_titel' => 'Unterer Kasten: Überschrift', 'ueber.kennen' => 'Unterer Kasten: Text',

    'furry.titel' => 'Seitenüberschrift', 'furry.haupt' => 'Haupttext (der erste Absatz steht groß)',
    'furry.weiter_titel' => 'Kasten „Gleich weiter“: Überschrift', 'furry.weiter' => 'Kasten „Gleich weiter“: Links',
    'furry.neu_titel' => 'Kasten „Neu hier“: Überschrift', 'furry.neu' => 'Kasten „Neu hier“: Text',
    'furry.kunst_titel' => 'Kasten „Kunst“: Überschrift', 'furry.kunst' => 'Kasten „Kunst“: Text',

    'vrchat.titel' => 'Seitenüberschrift', 'vrchat.haupt' => 'Haupttext (der erste Absatz steht groß)',
    'vrchat.stichworte_titel' => 'Stichworte: Überschrift', 'vrchat.stichworte' => 'Stichworte',
    'vrchat.besuch_titel' => 'Kasten „Bevor du mich besuchst“: Überschrift', 'vrchat.besuch' => 'Kasten „Bevor du mich besuchst“: Regeln',
    'vrchat.besuch_text' => 'Kasten „Bevor du mich besuchst“: Text darunter',

    'gaming.titel' => 'Seitenüberschrift', 'gaming.einleitung' => 'Einleitung',
    'gaming.zelda_titel' => 'Kachel Zelda – Überschrift', 'gaming.zelda_text' => 'Kachel Zelda – Text',
    'gaming.minecraft_titel' => 'Kachel Minecraft – Überschrift', 'gaming.minecraft_text' => 'Kachel Minecraft – Text',
    'gaming.gta_titel' => 'Kachel GTA – Überschrift', 'gaming.gta_text' => 'Kachel GTA – Text',
    'gaming.hytale_titel' => 'Kachel Hytale – Überschrift', 'gaming.hytale_text' => 'Kachel Hytale – Text',
    'gaming.fantasy_titel' => 'Kachel Fantasy – Überschrift', 'gaming.fantasy_text' => 'Kachel Fantasy – Text',
    'gaming.vrchat_titel' => 'Kachel VRChat – Überschrift', 'gaming.vrchat_text' => 'Kachel VRChat – Text',
    'gaming.nicht_titel' => 'Kachel „Nicht so meins“ – Überschrift', 'gaming.nicht_text' => 'Kachel „Nicht so meins“ – Text',
    'gaming.pause_titel' => 'Kachel Pause – Überschrift', 'gaming.pause_text' => 'Kachel Pause – Text',

    'technik.titel' => 'Seitenüberschrift', 'technik.haupt' => 'Haupttext (der erste Absatz steht groß)',
    'technik.womit_titel' => 'Kasten: Überschrift', 'technik.womit' => 'Kasten: Stichworte',

    'musik.titel' => 'Seitenüberschrift', 'musik.gross' => 'Bühne: großes Wort', 'musik.buehne' => 'Bühne: Text',
    'musik.haupt' => 'Haupttext (der erste Absatz steht groß)', 'musik.laeuft_titel' => 'Kasten: Überschrift', 'musik.laeuft' => 'Kasten: Stichworte',

    'conventions.titel' => 'Seitenüberschrift', 'conventions.einleitung' => 'Einleitung', 'conventions.text' => 'Text',
    'conventions.leer' => 'Hinweis, wenn kein Termin ansteht',

    'fursona.titel' => 'Seitenüberschrift', 'fursona.bild' => 'Zeile unter dem Ref Sheet',
    'fursona.haupt' => 'Haupttext (der erste Absatz steht groß)', 'fursona.stichworte' => 'Stichworte', 'fursona.danach' => 'Text nach den Stichworten',
    'fursona.merkmale_titel' => 'Kasten: Überschrift', 'fursona.merkmale' => 'Kasten: Woran du mich erkennst',
    'fursona.farben_titel' => 'Farben: Überschrift',
    'fursona.farbe1' => 'Farbe 1 (Türkis)', 'fursona.farbe2' => 'Farbe 2 (Eisblau)', 'fursona.farbe3' => 'Farbe 3 (Dunkelblau)',
    'fursona.farbe4' => 'Farbe 4 (Nachtblau)', 'fursona.farbe5' => 'Farbe 5 (Weiß)', 'fursona.farbe6' => 'Farbe 6 (Blau)',
    'fursona.farbe7' => 'Farbe 7 (Violett bis Pink)', 'fursona.farbe8' => 'Farbe 8 (Kupfer)',

    'fursuit.titel' => 'Seitenüberschrift', 'fursuit.haupt' => 'Haupttext (der erste Absatz steht groß)',
    'fursuit.steck_titel' => 'Kasten: Überschrift', 'fursuit.steck' => 'Kasten: Steckbrief',
    'fursuit.galerie_titel' => 'Galerie: Überschrift', 'fursuit.galerie_text' => 'Galerie: Text',
    'fursuit.furtrack_titel' => 'FurTrack: Überschrift', 'fursuit.furtrack_gross' => 'FurTrack: große Zeile', 'fursuit.furtrack_text' => 'FurTrack: Text',

    'sylvanclub.titel' => 'Seitenüberschrift', 'sylvanclub.gross' => 'Bühne: großes Wort', 'sylvanclub.buehne' => 'Bühne: Text',
    'sylvanclub.haupt' => 'Haupttext (der erste Absatz steht groß)', 'sylvanclub.nacht_titel' => 'Kasten „Nächste Nacht“: Überschrift',
    'sylvanclub.nacht_leer' => 'Kasten „Nächste Nacht“: Text ohne Termin',
    'sylvanclub.erstes_titel' => 'Unterer Kasten: Überschrift', 'sylvanclub.erstes' => 'Unterer Kasten: Text',

    'grenzen.titel' => 'Seitenüberschrift', 'grenzen.einleitung' => 'Einleitung',
    'grenzen.nase_titel' => 'Nase – Überschrift', 'grenzen.nase_regel' => 'Nase – Regel', 'grenzen.nase_text' => 'Nase – Erklärung',
    'grenzen.fuesse_titel' => 'Füße – Überschrift', 'grenzen.fuesse_regel' => 'Füße – Regel', 'grenzen.fuesse_text' => 'Füße – Erklärung',
    'grenzen.name_titel' => 'Name und Anrede – Überschrift', 'grenzen.name_regel' => 'Name und Anrede – Regel', 'grenzen.name_text' => 'Name und Anrede – Erklärung',
    'grenzen.avatar_titel' => 'Avatar – Überschrift', 'grenzen.avatar_regel' => 'Avatar – Regel', 'grenzen.avatar_text' => 'Avatar – Erklärung',
    'grenzen.abstand_titel' => 'Abstand – Überschrift', 'grenzen.abstand_regel' => 'Abstand – Regel', 'grenzen.abstand_text' => 'Abstand – Erklärung',
    'grenzen.umarmung_titel' => 'Umarmungen – Überschrift', 'grenzen.umarmung_regel' => 'Umarmungen – Regel', 'grenzen.umarmung_text' => 'Umarmungen – Erklärung',
    'grenzen.phantom_titel' => 'Phantom Sense – Überschrift', 'grenzen.phantom_regel' => 'Phantom Sense – Regel', 'grenzen.phantom_text' => 'Phantom Sense – Erklärung',
    'grenzen.leben_titel' => 'Im echten Leben – Überschrift', 'grenzen.leben_regel' => 'Im echten Leben – Regel', 'grenzen.leben_text' => 'Im echten Leben – Erklärung',
    'grenzen.ende' => 'Schlusstext (der erste Absatz steht groß)',

    'kontakt.titel' => 'Seitenüberschrift', 'kontakt.haupt' => 'Text (der erste Absatz steht groß)',

    'privatsphaere.titel' => 'Seitenüberschrift', 'privatsphaere.spruch' => 'Spruch oben', 'privatsphaere.haupt' => 'Haupttext',
    'privatsphaere.namen_titel' => 'Kasten: Überschrift', 'privatsphaere.namen' => 'Kasten: Meine Namen',
];

/** Hinweis unter dem Feld je Art */
const LOONA_TEXT_ARTEN = [
    'text'   => 'Eine Zeile.',
    'absatz' => 'Leerzeile = neuer Absatz.',
    'liste'  => 'Eine Zeile = ein Eintrag.',
    'paare'  => 'Je Zeile „Bezeichnung: Wert“.',
];

/** Eingabe säubern: UTF-8, keine Steuer- oder Bidi-Zeichen; Zeilenumbrüche bleiben nur in mehrzeiligen Feldern */
function loona_text_sauber(string $v, bool $mehrzeilig): string {
    if (!mb_check_encoding($v, 'UTF-8')) return '';
    $v = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $v);
    $v = (string)preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $v);
    $v = str_replace("\t", ' ', $v);
    if (!$mehrzeilig) return trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $v));
    $v = (string)preg_replace('/[^\P{Cc}\n]/u', '', $v);
    $v = (string)preg_replace('/ +$/m', '', $v);
    return trim((string)preg_replace('/\n{3,}/', "\n\n", $v));
}

/** Gespeicherte Abweichungen; kaputtes JSON oder fremde Werte zählen nicht */
function loona_texte_gespeichert(): array {
    $roh = json_decode(setting('loona_texte', ''), true);
    if (!is_array($roh)) return [];
    return array_filter($roh, static fn($v, $k) => is_string($k) && is_string($v) && mb_check_encoding($v, 'UTF-8'), ARRAY_FILTER_USE_BOTH);
}

/** Ungespeicherte Texte für die Vorschau (null = keine) */
function loona_texte_vorschau(?array $setzen = null): ?array {
    static $v = null;
    if ($setzen !== null) $v = $setzen;
    return $v;
}

/** Sammelt beim Ausgeben einer Seite die Felder mit Art und Vorgabe ($an: true = neu beginnen, false = beenden und zurückgeben) */
function loona_texte_sammeln(?bool $an = null, ?array $feld = null): array {
    static $liste = null;
    if ($an === true) $liste = [];
    elseif ($an === false) { $r = $liste ?? []; $liste = null; return $r; }
    elseif ($feld !== null && $liste !== null) $liste[$feld[0]] ??= [$feld[1], $feld[2]];
    return $liste ?? [];
}

/** Gültiger Text eines Feldes (Vorschau, sonst gespeichert, sonst Vorgabe). Überschriften der Seiten (*.titel) sind nie leer. */
function loona_wert(string $key, string $vorgabe, string $art = 'text'): string {
    loona_texte_sammeln(null, [$key, $art, $vorgabe]);
    $vor = loona_texte_vorschau();
    $v = $vor[$key] ?? loona_texte_gespeichert()[$key] ?? null;
    if ($v === null) return $vorgabe;
    $v = loona_text_sauber($v, $art !== 'text');
    return $v === '' && str_ends_with($key, '.titel') && substr_count($key, '_') === 0 ? $vorgabe : $v;
}

/** Felder, die auf der Seite selbst in einem Link stehen (Kacheln, Wegweiser): dort gibt es nur den Linktext */
function loona_ohne_links(string $key): bool { return preg_match('/^start\.(weg_[a-z]+|[a-z]+_(titel|text))$/D', $key) === 1; }

/** Text maskieren, dann die kleine Auszeichnung anwenden. Emojis wie im übrigen Text der Seite kennzeichnen. */
function loona_zeile(string $text, bool $mitLinks = true): string {
    $text = e(str_replace("\x00", '', $text));
    $links = [];
    $text = (string)preg_replace_callback('/\[([^\[\]\n]{1,300})\]\(([a-z]{1,30})\)/u', static function (array $m) use (&$links, $mitLinks): string {
        if (!isset(LOONA_SEITEN[$m[2]])) return $m[0];
        if (!$mitLinks) return $m[1];
        $links[] = '<a href="' . e(loona_href($m[2])) . '">' . loona_fett($m[1]) . '</a>';
        return "\x00" . (count($links) - 1) . "\x00";
    }, $text);
    $text = loona_fett($text);
    $text = (string)preg_replace_callback('/\x00(\d+)\x00/', static fn(array $m) => $links[(int)$m[1]] ?? '', $text);
    $emoji = '(?:[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2300}-\x{23FF}][\x{FE0F}\x{200D}]*)';
    return (string)preg_replace('/' . $emoji . '+/u', '<span class="user-content" aria-hidden="true">$0</span>', $text);
}

/** **fett**: paarweise von links, ohne Muster mit Rücksprüngen */
function loona_fett(string $s): string {
    $t = explode('**', $s);
    $aus = $t[0];
    for ($i = 1, $n = count($t); $i < $n; $i += 2) {
        if ($i + 1 < $n) $aus .= (trim($t[$i]) !== '' ? '<strong>' . $t[$i] . '</strong>' : '**' . $t[$i] . '**') . $t[$i + 1];
        else $aus .= '**' . $t[$i];
    }
    return $aus;
}

/** Einzeiliger Text als HTML ('' = ausgeblendet) */
function loona_text(string $key, string $vorgabe): string { return loona_zeile(loona_wert($key, $vorgabe, 'text'), !loona_ohne_links($key)); }

/** Absätze als <p>…</p> ('' = ausgeblendet); $erste = Klasse des ersten Absatzes */
function loona_absatz(string $key, string $vorgabe, string $erste = ''): string {
    $aus = [];
    foreach (preg_split('/\n\s*\n/', loona_wert($key, $vorgabe, 'absatz')) as $a) {
        if (($a = trim($a)) === '') continue;
        $aus[] = '<p' . (!$aus && $erste !== '' ? ' class="' . $erste . '"' : '') . '>' . str_replace("\n", '<br>', loona_zeile($a)) . '</p>';
    }
    return implode("\n        ", $aus);
}

/** @return list<string> Einträge als HTML */
function loona_liste(string $key, string $vorgabe): array {
    $zeilen = array_filter(array_map('trim', explode("\n", loona_wert($key, $vorgabe, 'liste'))), static fn($z) => $z !== '');
    return array_values(array_map('loona_zeile', $zeilen));
}

/** @return list<array{0:string,1:string}> [Bezeichnung, Wert] als HTML; ohne Doppelpunkt ist die Bezeichnung leer */
function loona_paare(string $key, string $vorgabe): array {
    $aus = [];
    foreach (explode("\n", loona_wert($key, $vorgabe, 'paare')) as $z) {
        if (($z = trim($z)) === '') continue;
        [$a, $b] = str_contains($z, ':') ? explode(':', $z, 2) : ['', $z];
        $aus[] = [loona_zeile(trim($a)), loona_zeile(trim($b))];
    }
    return $aus;
}

/** <li>…</li> aus loona_liste */
function loona_li(array $eintraege): string { return implode('', array_map(static fn($e) => "<li>$e</li>", $eintraege)); }

/** <dt>/<dd> aus loona_paare */
function loona_dl(array $paare): string {
    return implode('', array_map(static fn($p) => ($p[0] !== '' ? "<dt>{$p[0]}</dt>" : '') . "<dd>{$p[1]}</dd>", $paare));
}

/** <h2> nur, wenn es eine Überschrift gibt */
function loona_h2(string $html, string $id = ''): string { return $html === '' ? '' : '<h2' . ($id !== '' ? ' id="' . $id . '"' : '') . '>' . $html . '</h2>'; }

/** aria-labelledby nur, wenn die Überschrift da ist */
function loona_von(string $html, string $id): string { return $html === '' ? '' : ' aria-labelledby="' . $id . '"'; }
