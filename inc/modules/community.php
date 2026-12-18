<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity, Etappe 1 (Plan: docs/ghostcommunity-plan.md): Menü-Definition für community.php.
 * Der Name ist nur ein Arbeitsname und steht an GENAU EINER Stelle (GC_NAME); das Nexus-Profil heißt künftig GC_PROFILE.
 * Reihenfolge und Gruppen wie in der Seitenleiste der App (Ich · Freunde · Gruppen & Events · Austausch) plus „Communities“.
 * 18+ ist nicht Teil dieser Seite: kein Eintrag verweist auf nsfw.php, erp, darkroom o. Ä. (Test community_test.php prüft das).
 */
const GC_NAME = 'GhostCommunity';
const GC_PROFILE = 'GhostProfile';

/**
 * Menügruppen: Schlüssel => [Symbol, Titel, [Einträge]]; Eintrag = [id, Symbol, Titel, Ziel, Art, Kurzbeschreibung, Recht]
 *  Art: 'reuse' = vorhandene Seite (nexus.php-Reiter, furhub.php …), 'here' = Bereich auf dieser Seite (Anker),
 *       'soon' = Platzhalter (Etappe in $Ziel als Text).
 *  Recht: '' = jeder, 'login' = Anmeldung nötig, sonst Name eines Rechts (can()).
 * Die nexus.php-Ziele nutzen den Sprung „#t=<Reiter>[:<Unterpunkt>]“ (assets/js/nexus.js); Rechte von nexus.php bleiben unverändert.
 */
function gc_menu(): array {
    $m = gc_menu_base();
    // Community-Moderation (nexus.php-Reiter „mod“) nur mit dem vorhandenen Recht nexus.community – Recht bleibt unverändert
    if (function_exists('can') && can('nexus.community'))
        $m['gruppen'][2][] = ['modq', '🛡', 'Community-Moderation', 'nexus.php#t=community:mod', 'reuse', 'Beiträge und Meldungen der Community moderieren.', 'nexus.community'];
    return $m;
}

function gc_menu_base(): array {
    return [
        'ich' => ['🙋', 'Ich', [
            ['profile',   '👤', GC_PROFILE . ' (Mein Profil)', 'nexus.php#t=community:profile',   'reuse', 'Steckbrief, Bild und Angaben, die andere von dir sehen.', 'login'],
            ['following', '⭐', 'Folge ich',                    'nexus.php#t=community:following', 'reuse', 'Beiträge der Leute, denen du folgst.', 'login'],
            ['saved',     '🔖', 'Gemerkt',                      'nexus.php#t=community:saved',     'reuse', 'Beiträge, die du dir gemerkt hast.', 'login'],
        ]],
        'freunde' => ['👥', 'Freunde', [
            ['friends',   '👥', 'Freundesliste',          'nexus.php#t=friends',    'reuse', 'Deine VRChat-Freunde mit Status und Ort (braucht die VRChat-Anmeldung).', 'login'],
            ['friendlog', '📜', 'Freundes-Log',           'Etappe 7',               'soon',  'Verlauf von Freunde-Ereignissen.', ''],
            ['network',   '🕸️', 'Gemeinsames Netzwerk',   'Etappe 7',               'soon',  'Gemeinsame Freunde als Netz.', ''],
            ['blocked',   '🚫', 'Blockiert & stumm',      'nexus.php#t=moderation', 'reuse', 'Wen du blockiert oder stummgeschaltet hast.', 'login'],
        ]],
        'gruppen' => ['🛡️', 'Gruppen & Events', [
            ['groups',    '🛡️', 'Gruppen',         'nexus.php#t=groups',      'reuse', 'VRChat-Gruppen, Mitglieder und Moderation.', 'login'],
            ['clubs',     '🏠', 'Clubs',           'nexus.php#t=clubs:browse', 'reuse', 'Clubs finden, beitreten und verwalten.', 'login'],
            ['calendar',  '🗓️', 'Event-Kalender',  'nexus.php#t=clubs:cal',   'reuse', 'Termine der Clubs mit Zu- und Absage.', 'login'],
            ['together',  '🎉', 'Gemeinsam',       'geplant',                 'soon',  'Gemeinsame Aktivitäten.', ''],
        ]],
        'communities' => ['🌈', 'Communities', [
            ['furry', '🐾', 'Furry',     'furhub.php',  'reuse', 'Fursona, Spiele, Cons und Links im Furry Hub.', ''],
            ['lgbtq', '🏳️‍🌈', 'LGBTQIA+', '#lgbtqia',    'here',  'Safe Space, Hilfe- und Beratungslinks.', ''],
        ]],
        'austausch' => ['💬', 'Austausch', [
            ['chat',   '💬', 'Chat',         'Etappe 5',   'soon', 'Verschlüsselte Einzelchats im Browser.', ''],
            ['rooms',  '🏘️', 'Chaträume',    'Etappe 2',   'soon', 'Server, Kanäle und Rollen im Browser.', ''],
            ['voice',  '🎙️', 'Sprachräume',  'Etappe 3–4', 'soon', 'GhostVoice im Browser.', ''],
            ['albums', '🖼️', 'Foto-Alben',   'Etappe 6',   'soon', 'Verschlüsselte gemeinsame Alben.', ''],
        ]],
    ];
}

/** Flache Liste für Direkt-Zugriff (Strg+D) und Tests; Einträge ohne passendes Recht bleiben drin (Zugriff regelt das Ziel). */
function gc_items(): array {
    $out = [];
    foreach (gc_menu() as $gk => [$gi, $gl, $items]) foreach ($items as [$id, $ic, $l, $t, $kind, $d, $perm]) {
        $href = $kind === 'soon' ? '#s-' . $id : $t;
        $out[] = ['id' => $id, 'group' => $gl, 'icon' => $ic, 'label' => $l, 'href' => $href, 'kind' => $kind, 'desc' => $d, 'perm' => $perm, 'to' => $t];
    }
    return $out;
}

/** Daten für den Direkt-Zugriff im Browser (nur Beschriftung + Ziel, nichts Persönliches) */
function gc_direct_data(): array {
    return array_map(fn($i) => ['id' => $i['id'], 'g' => $i['group'], 'i' => $i['icon'], 'l' => $i['label'], 'h' => $i['href']], gc_items());
}

/** Seriöse öffentliche Stellen (DE/EU) für den LGBTQIA+-Bereich; reine Links ohne Skripte/Tracking, Prüfung der Adressen: siehe docs. */
function gc_help_links(): array {
    return [
        ['Regenbogenportal', 'Wissensportal des Bundes zu sexueller und geschlechtlicher Vielfalt, mit Beratungsstellen-Suche.', 'https://www.regenbogenportal.de/', 'DE'],
        ['LSVD+ – Verband Queere Vielfalt', 'Bundesverband mit Informationen, Rechtsfragen und Anlaufstellen.', 'https://www.lsvd.de/', 'DE'],
        ['Bundesverband Trans*', 'Informationen und Beratung für trans* Menschen.', 'https://www.bundesverband-trans.de/', 'DE'],
        ['Antidiskriminierungsstelle des Bundes', 'Rechtliche Erstberatung bei Diskriminierung.', 'https://www.antidiskriminierungsstelle.de/', 'DE'],
        ['TelefonSeelsorge', 'Kostenlos und anonym, rund um die Uhr: 0800 111 0 111 oder 0800 111 0 222.', 'https://www.telefonseelsorge.de/', 'DE'],
        ['Nummer gegen Kummer', 'Kinder- und Jugendtelefon 116 111, kostenlos und anonym.', 'https://www.nummergegenkummer.de/', 'DE'],
        ['ILGA-Europe', 'Europäischer Dachverband für die Rechte von LGBTI-Menschen.', 'https://www.ilga-europe.org/', 'EU'],
    ];
}
