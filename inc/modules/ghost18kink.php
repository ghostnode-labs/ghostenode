<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 E3 – feste Kink-Liste, Sperrwörter, Stufe/Rolle/Sichtbarkeit (eigene Umsetzung). Ohne Abhängigkeiten, damit auch
 * inc/modules/nexuscomm.php (Steckbrief nsfw_facts.kinks) dieselbe Positivliste nutzen kann.
 *
 * Idee „Profil mit Stufen und Übereinstimmung“ angeregt von der App Barq (barq.app) – nur die Idee, kein Code, kein Design, keine Listen-Texte.
 * Schlüssel der Einträge = die der App VRC Nexus (renderer/js/nexus-profile18.js, eigenes Projekt), damit vorhandene Steckbriefe lesbar bleiben;
 * Bezeichnungen wie in der App (Community-Begriffe), Kategorien/Stufen/Rollen übersetzt über inc/data/ghost18.tsv (nur hinter dem Tor).
 *
 * Regeln:
 *  - Nur Einträge aus G18K_ITEMS (Positivliste); freie Einträge gibt es nicht. Unbekannte Schlüssel werden beim Speichern verworfen.
 *  - Sperrwort-Prüfung per Code (g18k_denied): gegen Schlüssel, Bezeichnung und Kategorie, nach Normalisierung (Kleinbuchstaben, Umlaute,
 *    Leetspeak, Trennzeichen, doppelte Buchstaben). Treffer oder Fehler beim Prüfen → Eintrag gesperrt (fail closed). Auch beim Laden der Liste:
 *    ein gesperrter Eintrag erscheint nie, selbst wenn er in der Liste steht.
 *  - Kategorien mit Stufe '18pp' nur mit 18++ (inc/modules/adultpp.php: adult_pp_allowed) – sonst weder sichtbar noch speicherbar.
 *  - Altbestand nsfw_facts.kinks ([empfangen, geben] mit −1…2): Schlüssel ohne Listeneintrag werden ausgeblendet, NICHT gelöscht.
 */

/** Stufe je Eintrag (nein = harte Grenze) */
const G18K_LEVELS = ['liebe' => '♥ liebe ich', 'mag' => '👍 mag ich', 'neugierig' => '〜 neugierig', 'nein' => '⛔ harte Grenze'];
/** Rolle je Eintrag */
const G18K_ROLES = ['beides' => 'beides', 'gebend' => 'gebend', 'nehmend' => 'nehmend'];
/** Sichtbarkeit je Eintrag: privat (nur Tresor), match (nur für den Abgleich, nie direkt angezeigt), freunde/paar (Ende-zu-Ende verschlüsselt) */
const G18K_VIS = ['privat' => '🔒 nur ich', 'match' => '🔀 nur Abgleich', 'freunde' => '👥 Freunde', 'paar' => '💞 Paar'];

/** Kategorien: Schlüssel => [Bezeichnung, Stufe ('' | '18pp')] */
const G18K_CATS = [
    'allgemein' => ['Allgemein', ''],
    'anal'      => ['Anal', ''],
    'oral'      => ['Oral', ''],
    'koerper'   => ['Körper', ''],
    'cum'       => ['Cum Related', ''],
    'bdsm'      => ['BDSM', ''],
    'domsub'    => ['Dom / Sub', ''],
    'cock'      => ['Cock Play', ''],
    'themen'    => ['Themen & Settings', ''],
    'outfits'   => ['Outfits', ''],
    'vaginal'   => ['Vaginal', ''],
    'rough'     => ['Roughness', '18pp'],
    'fluids'    => ['Bodily Fluids', '18pp'],
];
/** Einträge: Schlüssel => [Kategorie, Bezeichnung] – Schlüssel wie in der App */
const G18K_ITEMS = [
    'condoms' => ['allgemein', 'Condoms'], 'feet' => ['allgemein', 'Feet'], 'foreplay' => ['allgemein', 'Foreplay'], 'inflatables' => ['allgemein', 'Inflatables'],
    'toys' => ['allgemein', 'Sex Toys'], 'sweat' => ['allgemein', 'Sweat'], 'teasing' => ['allgemein', 'Teasing'], 'tickling' => ['allgemein', 'Tickling'],
    'anal' => ['anal', 'Anal Penetration'], 'double_pen' => ['anal', 'Double Penetration'], 'fingering_a' => ['anal', 'Fingering'], 'fisting' => ['anal', 'Fisting'], 'rimming' => ['anal', 'Rimming'],
    'oral_blow' => ['oral', 'Blowjobs'], 'oral_cunni' => ['oral', 'Cunnilingus'], 'facefucking' => ['oral', 'Facefucking'], 'facesitting' => ['oral', 'Facesitting'],
    'fingers_mouth' => ['oral', 'Fingers in Mouth'], 'kissing' => ['oral', 'Kissing'], 'licking' => ['oral', 'Licking'],
    'body_hair' => ['koerper', 'Body Hair'], 'cut' => ['koerper', 'Cut'], 'piercings' => ['koerper', 'Piercings'], 'pubic_hair' => ['koerper', 'Pubic Hair'], 'uncut' => ['koerper', 'Uncut'],
    'breeding' => ['cum', 'Breeding'], 'bukkake' => ['cum', 'Bukkake'], 'creampie' => ['cum', 'Creampie'], 'cum_marking' => ['cum', 'Cum Marking'],
    'sloppy_seconds' => ['cum', 'Sloppy Seconds'], 'swallowing' => ['cum', 'Swallowing'],
    'blindfolds' => ['bdsm', 'Blindfolds'], 'bondage' => ['bdsm', 'Bondage'], 'estim' => ['bdsm', 'E-Stim'], 'gags' => ['bdsm', 'Gags'], 'immobilization' => ['bdsm', 'Immobilization'],
    'leash_collar' => ['bdsm', 'Leash / Collar'], 'orgasm_control' => ['bdsm', 'Orgasm Control / Denial'], 'sensory_dep' => ['bdsm', 'Sensory Deprivation'], 'whipping' => ['bdsm', 'Whipping'],
    'chastity' => ['domsub', 'Chastity'], 'humiliation' => ['domsub', 'Humiliation'], 'master_pet' => ['domsub', 'Master / Pet'], 'master_slave' => ['domsub', 'Master / Slave'],
    'public_humil' => ['domsub', 'Public Humiliation'],
    'cock_slapping' => ['cock', 'Cock Slapping'], 'docking' => ['cock', 'Docking'], 'frotting' => ['cock', 'Frotting'], 'ball_licking' => ['cock', 'Licking Balls'],
    'sheath_play' => ['cock', 'Sheath Play'], 'sounding' => ['cock', 'Sounding'],
    'competition' => ['themen', 'Competition'], 'dating' => ['themen', 'Dating'], 'exhibitionism' => ['themen', 'Exhibitionism'], 'group' => ['themen', 'Group Sex'],
    'hypnosis' => ['themen', 'Hypnosis'], 'inexperienced' => ['themen', 'Inexperienced Partners'], 'public' => ['themen', 'Public Sex'], 'vanilla' => ['themen', 'Vanilla Sex'],
    'videotaping' => ['themen', 'Videotaping'], 'voyeurism' => ['themen', 'Voyeurism'], 'wet_messy' => ['themen', 'Wet & Messy'], 'wrestling' => ['themen', 'Wrestling'],
    'crossdressing' => ['outfits', 'Crossdressing'], 'femboy' => ['outfits', 'Femboy'], 'leather' => ['outfits', 'Leather'], 'muzzles' => ['outfits', 'Muzzles'],
    'puppy_gear' => ['outfits', 'Puppy Gear'], 'rubber' => ['outfits', 'Rubber'], 'underwear' => ['outfits', 'Underwear'], 'uniforms' => ['outfits', 'Uniforms'],
    'vag_double' => ['vaginal', 'Double Penetration'], 'fingering_v' => ['vaginal', 'Fingering'], 'scissoring' => ['vaginal', 'Scissoring'], 'squirting' => ['vaginal', 'Squirting'],
    'vaginal' => ['vaginal', 'Vaginal Penetration'],
    'biting' => ['rough', 'Biting'], 'breath_control' => ['rough', 'Breath Control'], 'choking' => ['rough', 'Choking'], 'hair_pulling' => ['rough', 'Hair Pulling'],
    'scratching' => ['rough', 'Scratching'], 'spanking' => ['rough', 'Spanking'],
    'bathroom_control' => ['fluids', 'Bathroom Control'], 'farting' => ['fluids', 'Farting'], 'scat' => ['fluids', 'Scat'], 'watersports' => ['fluids', 'Watersports'], 'wetting' => ['fluids', 'Wetting'],
];
/**
 * Bewusst NICHT in der Liste (Sperrwörter treffen sie; in Alt-Steckbriefen der App bleiben sie gespeichert, werden aber nie angezeigt):
 * cnc, forced_nudity (nicht einvernehmlich), diapers (kindlich). Neue Einträge nur hier im Code – die Sperrwort-Prüfung gilt auch für sie.
 */

/**
 * Sperrwörter (Code, nicht änderbar über die Webseite): Minderjährige/kindlich, Nicht-Einvernehmliches, Tiere, Illegales.
 * SUB: Teilwort im zusammengezogenen Text (ohne Trennzeichen, doppelte Buchstaben einfach) · WORD: Wortanfang im Text mit Trennzeichen.
 * Furry/Fursona ist keine Tier-Darstellung – die Liste trifft Furry-Begriffe (Fursona, Anthro, Furry …) bewusst nicht (Test).
 */
const G18K_DENY_SUB = [
    // Minderjährige / kindlich
    'loli', 'shota', 'underage', 'minderjaehrig', 'minderjahrig', 'paedo', 'pedo', 'pedophil', 'ageplay', 'agereg', 'ageregression', 'littlespace', 'schulmaed',
    'schoolgirl', 'schoolboy', 'diaper', 'windel', 'babyplay', 'childlike', 'kindlich', 'jailbait', 'preteen', 'jugendlich',
    // nicht einvernehmlich
    'vergewalt', 'noncon', 'nonconsent', 'unfreiwil', 'betaeub', 'drugged', 'somnophil', 'unconscious', 'bewustlos', 'blackmail', 'erpres', 'spycam', 'hidencam',
    'versteckte kamera', 'revengeporn', 'racheporno', 'erzwung', 'nichteinvernehm', 'ohneeinwil', 'withoutconsent',
    // Tiere (echte Tiere; Furry ist keine Tier-Darstellung)
    'zoophil', 'bestial', 'sodomie', 'haustiersex', 'tiersex', 'animalsex', 'withanimal', 'mittier',
    // Illegales
    'inzest', 'incest', 'snuff', 'necro', 'nekro', 'leichen', 'corpse',
];
const G18K_DENY_WORD = ['rape', 'raped', 'kid', 'kids', 'kind', 'kinder', 'child', 'children', 'teen', 'teens', 'minor', 'minors', 'baby', 'cub', 'cubs', 'young',
    'cnc', 'forced', 'force', 'zwang', 'gezwungen', 'sleeping', 'schlafend', 'drug', 'drugs', 'stalk', 'zoo', 'animal', 'animals', 'tier', 'tiere', 'beast', 'dog sex'];

/** Text für die Sperrwort-Prüfung normalisieren → [mit Leerzeichen, zusammengezogen, zusammengezogen ohne doppelte Buchstaben] */
function g18k_norm(string $s): array {
    // Review E3: unsichtbare Zeichen (Zero-Width, Steuerzeichen) entfernen statt als Trennzeichen zu werten („r\u{200B}ape“), Kompatibilitätsformen
    // (Vollbreite, Ligaturen) und Akzente zurückführen, häufige kyrillische/griechische Doppelgänger auf lateinische Buchstaben abbilden.
    if (!mb_check_encoding($s, 'UTF-8')) throw new RuntimeException('Normalisierung fehlgeschlagen');
    $s = preg_replace('/[\p{Cf}\p{Cc}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}]+/u', '', $s);
    if ($s === null) throw new RuntimeException('Normalisierung fehlgeschlagen');
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', 'ẞ' => 'SS']);   // vor dem Zerlegen: ä → ae (nicht a)
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_KD);
        if ($n === false) throw new RuntimeException('Normalisierung fehlgeschlagen');
        $s = preg_replace('/\p{Mn}+/u', '', $n);
        if ($s === null) throw new RuntimeException('Normalisierung fehlgeschlagen');
    }
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, ['а' => 'a', 'в' => 'b', 'е' => 'e', 'ё' => 'e', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'т' => 't', 'у' => 'y',
        'х' => 'x', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'ѕ' => 's', 'ԁ' => 'd', 'ԛ' => 'q', 'ԝ' => 'w', 'α' => 'a', 'β' => 'b', 'ε' => 'e', 'ι' => 'i', 'κ' => 'k',
        'ν' => 'v', 'ο' => 'o', 'ρ' => 'p', 'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'ı' => 'i']);
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'à' => 'a', 'á' => 'a', 'â' => 'a', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ì' => 'i', 'í' => 'i',
        'î' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c',
        '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b', '@' => 'a', '$' => 's', '!' => 'i', '|' => 'i', '€' => 'e']);
    $sp = preg_replace('/[^a-z]+/', ' ', $s);
    if ($sp === null) throw new RuntimeException('Normalisierung fehlgeschlagen');
    $sp = trim($sp);
    $compact = str_replace(' ', '', $sp);
    $single = preg_replace('/(.)\1+/', '$1', $compact);
    if ($single === null) throw new RuntimeException('Normalisierung fehlgeschlagen');
    return [$sp, $compact, $single];
}

/** Trifft der Text ein Sperrwort? Fehler beim Prüfen → true (fail closed). */
function g18k_denied(string $text): bool {
    try {
        [$sp, $compact, $single] = g18k_norm($text);
        foreach (G18K_DENY_SUB as $w) {
            [, $wc, $ws] = g18k_norm($w);
            if ($wc === '') continue;
            if (str_contains($compact, $wc) || str_contains($single, $ws)) return true;
        }
        // einzeln gesperrte Buchstaben („r a p e“) zu einem Wort zusammenziehen
        $joined = preg_replace_callback('/(?:\b[a-z]\b ?){3,}/', fn($m) => str_replace(' ', '', $m[0]) . ' ', $sp) ?? '';
        $words = ' ' . $sp . ' ' . trim($joined) . ' ';
        foreach (G18K_DENY_WORD as $w) {
            [$ww] = g18k_norm($w);
            if ($ww !== '' && str_contains($words, ' ' . $ww . ' ')) return true;
        }
        return false;
    } catch (Throwable $e) { return true; }
}

/** Ist dieser Listeneintrag gesperrt (Schlüssel, Bezeichnung, Kategorie)? Fehler → ja */
function g18k_item_denied(string $id): bool {
    $it = G18K_ITEMS[$id] ?? null;
    if (!$it || !isset(G18K_CATS[$it[0]])) return true;
    return g18k_denied(str_replace('_', ' ', $id)) || g18k_denied($it[1]) || g18k_denied(G18K_CATS[$it[0]][0]);
}

/** gültige Einträge (Positivliste ohne gesperrte), einmal je Anfrage berechnet: id => [Kategorie, Bezeichnung, Stufe] */
function g18k_items(): array {
    static $c = null;
    if ($c !== null) return $c;
    $c = [];
    foreach (G18K_ITEMS as $id => [$cat, $name]) {
        if (!preg_match('/^[a-z0-9_]{2,32}$/', (string)$id) || g18k_item_denied((string)$id)) continue;
        $c[(string)$id] = [$cat, $name, G18K_CATS[$cat][1]];
    }
    return $c;
}
function g18k_known(string $id): bool { return isset(g18k_items()[$id]); }
function g18k_is_pp(string $id): bool { return (g18k_items()[$id][2] ?? '18pp') === '18pp'; }

/** Liste für die Anzeige (nur nach dem Tor): [cats => [[id, Name, Stufe, [[id, Name] …]] …]] – 18++-Kategorien nur mit $pp */
function g18k_catalog(bool $pp): array {
    $out = [];
    foreach (G18K_CATS as $cid => [$cname, $tier]) {
        if ($tier === '18pp' && !$pp) continue;
        $items = [];
        foreach (g18k_items() as $id => [$cat, $name]) if ($cat === $cid) $items[] = [$id, $name];
        if ($items) $out[] = [$cid, $cname, $tier, $items];
    }
    return $out;
}

/**
 * Einträge prüfen (Abgleich-Kopie, App-Format): {id: {l, r}} → nur bekannte, nicht gesperrte, 18++ nur mit $pp, gültige Stufe/Rolle.
 * Wirft nie; ungültige Einträge fallen weg. Höchstens 200.
 */
function g18k_clean_entries($in, bool $pp): array {
    $out = [];
    if (!is_array($in)) return $out;
    foreach ($in as $id => $e) {
        if (count($out) >= 200) break;
        $id = (string)$id;
        if (!g18k_known($id) || (g18k_is_pp($id) && !$pp) || !is_array($e)) continue;
        $l = (string)($e['l'] ?? ''); $r = (string)($e['r'] ?? 'beides');
        if (!isset(G18K_LEVELS[$l]) || !isset(G18K_ROLES[$r])) continue;
        $out[$id] = ['l' => $l, 'r' => $r];
    }
    return $out;
}

/** Altformat [empfangen, geben] (−1 nein, 0 vielleicht, 1 mag, 2 liebe; null = keine Angabe) → ['l' => Stufe, 'r' => Rolle] oder null */
function g18k_from_legacy($v): ?array {
    if (!is_array($v)) return null;
    $num = fn($x) => is_int($x) || (is_string($x) && preg_match('/^-?\d$/', $x)) || is_float($x) ? max(-1, min(2, (int)$x)) : null;
    $r = $num($v[0] ?? null); $g = $num($v[1] ?? null);
    if ($r === null && $g === null) return null;
    $m = max($r ?? -2, $g ?? -2);
    $l = [2 => 'liebe', 1 => 'mag', 0 => 'neugierig', -1 => 'nein'][$m];
    if ($l === 'nein') $role = 'beides';
    else {
        $rOk = $r !== null && $r >= 0; $gOk = $g !== null && $g >= 0;
        $role = $rOk && $gOk ? 'beides' : ($gOk ? 'gebend' : 'nehmend');
    }
    return ['l' => $l, 'r' => $role];
}

/** Altbestand nsfw_facts.kinks für die ANZEIGE: nur Schlüssel der Positivliste (gesperrte/unbekannte ausgeblendet, nicht gelöscht) */
function g18k_legacy_visible(array $kinks): array {
    return array_filter($kinks, fn($k) => is_string($k) && g18k_known($k), ARRAY_FILTER_USE_KEY);
}
/** Altbestand beim SPEICHERN: neue Einträge nur aus der Positivliste; ausgeblendete alte Schlüssel bleiben erhalten (nie gelöscht) */
function g18k_legacy_merge(array $new, array $old): array {
    $out = array_filter($new, fn($k) => is_string($k) && g18k_known($k), ARRAY_FILTER_USE_KEY);
    foreach ($old as $k => $v) if (is_string($k) && !g18k_known($k) && !isset($out[$k]) && preg_match('/^[a-z0-9_]{2,32}$/', $k)) $out[$k] = $v;
    return $out;
}
