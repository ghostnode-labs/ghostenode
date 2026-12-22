<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity, Etappe 1 (Plan: docs/ghostcommunity-plan.md): Menü-Definition für community.php.
 * Die Bereiche „app“ laufen über die GhostID (docs/ghostid-zugang.md, inc/modules/ghostid.php) – ohne VRChat, nie 18+.
 * Der Name ist nur ein Arbeitsname und steht an GENAU EINER Stelle (GC_NAME); das Nexus-Profil heißt künftig GC_PROFILE.
 * Reihenfolge und Gruppen wie in der Seitenleiste der App (Ich · Freunde · Gruppen & Events · Austausch) plus „Communities“.
 * 18+ ist nicht Teil dieser Seite: kein Eintrag verweist auf nsfw.php, erp, darkroom o. Ä. (Test community_test.php prüft das).
 */
const GC_NAME = 'GhostCommunity';
const GC_PROFILE = 'GhostProfile';

/**
 * Menügruppen: Schlüssel => [Symbol, Titel, [Einträge]]; Eintrag = [id, Symbol, Titel, Ziel, Art, Kurzbeschreibung, Recht, Größe]
 *  Art: 'app'   = Bereich direkt auf dieser Seite über die GhostID (community.php → inc/modules/ghostid.php, Recht community.use, ohne VRChat),
 *       'reuse' = vorhandene Seite (furhub.php …), 'here' = Abschnitt auf dieser Seite (Anker), 'soon' = Platzhalter (Etappe in $Ziel als Text).
 *  Recht: '' = jeder, 'login' = Anmeldung nötig, sonst Name eines Rechts (can()). Größe: Karte im 4-Spalten-Raster (sz-s|m|l|xl).
 * Besitzerin 2026-12-18: keine VRChat-Bereiche in GhostCommunity (keine VRChat-Freunde/-Gruppen); Freunde = gegenseitiges Folgen.
 */
function gc_menu(): array {
    $m = gc_menu_base();
    // Community-Moderation (VRC Nexus Web, Reiter „mod“) nur mit dem vorhandenen Recht nexus.community – Recht bleibt unverändert
    if (function_exists('can') && can('nexus.community'))
        $m['gruppen'][2][] = ['modq', '🛡', 'Community-Moderation', 'nexus.php#t=community:mod', 'reuse', 'Beiträge und Meldungen der Community moderieren.', 'nexus.community', 'xl'];
    // 💬 Browser-Chat (eigene Adresse): nur eingeschaltet wird aus dem Platzhalter ein Link dorthin
    if (function_exists('setting') && setting('gchat_enabled', '0') === '1') {
        require_once __DIR__ . '/gcchat.php';
        if (gcc_host() !== '') foreach ($m['austausch'][2] as $i => $e)
            if ($e[0] === 'chat') $m['austausch'][2][$i] = ['chat', '💬', 'Chat', 'https://' . gcc_host() . '/gchat.php', 'reuse', 'Verschlüsselte Einzelchats im Browser (eigene Adresse).', 'community.use', 'm'];
    }
    return $m;
}

function gc_menu_base(): array {
    return [
        'ich' => ['🙋', 'Ich', [
            ['profile',   '👤', GC_PROFILE . ' (Mein Profil)', '#a-profile',   'app', 'Steckbrief, Bild und Angaben, die andere von dir sehen.', 'community.use', 'xl'],
            ['following', '⭐', 'Folge ich',                    '#a-following', 'app', 'Leute, denen du folgst, und ihre neuesten Beiträge.', 'community.use', 'm'],
            ['saved',     '🔖', 'Gemerkt',                      '#a-saved',     'app', 'Beiträge, die du dir gemerkt hast.', 'community.use', 'm'],
        ]],
        'freunde' => ['👥', 'Freunde', [
            ['friends',   '👥', 'Freundesliste',          '#a-friends',  'app',  'Leute, denen du folgst und die dir folgen.', 'community.use', 'm'],
            ['friendlog', '📜', 'Freundes-Log',           '#a-friendlog', 'app', 'Verlauf: neue Freundschaften und Folgende.', 'community.use', 's'],
            ['network',   '🕸️', 'Gemeinsames Netzwerk',   '#a-network',  'app',  'Gemeinsame Freunde als Netz.', 'community.use', 's'],
            ['blocked',   '🚫', 'Blockiert & stumm',      '#a-blocked',  'app',  'Wen du blockiert hast – gilt in beide Richtungen.', 'community.use', 'xl'],
        ]],
        'gruppen' => ['🏠', 'Clubs & Events', [
            ['clubs',     '🏠', 'Clubs',           '#a-clubs',    'app',  'Clubs finden, beitreten und verlassen.', 'community.use', 'l'],
            ['together',  '🎉', 'Gemeinsam',       'geplant',     'soon', 'Gemeinsame Aktivitäten.', '', 's'],
            ['calendar',  '🗓️', 'Event-Kalender',  '#a-calendar', 'app',  'Termine der Clubs mit Zu- und Absage.', 'community.use', 'xl'],
        ]],
        'communities' => ['🌈', 'Communities', [
            ['furry', '🐾', 'Furry',     'furhub.php',  'reuse', 'Fursona mit Sichtbarkeit, Fursona-Suche, Furry-Clubs, Cons und der Furry Hub.', '', 'm'],
            ['lgbtq', '🏳️‍🌈', 'LGBTQIA+', '#lgbtqia',    'here',  'Safe Space, Hilfe- und Beratungslinks.', '', 'm'],
        ]],
        'austausch' => ['💬', 'Austausch', [
            ['rooms',  '🏘️', 'Chaträume',    '#a-rooms',   'app',  'Server, Kanäle, Rollen und Moderation – Text-Kanäle im Browser, verschlüsselte Kanäle nur in der App.', 'community.use', 'xl'],
            ['chat',   '💬', 'Chat',         'Etappe 5',   'soon', 'Verschlüsselte Einzelchats im Browser.', '', 'm'],
            ['voice',  '🎙️', 'Sprachräume',  '#a-voice',   'app',  'Wer ist da? und Sprachraum im Browser (GhostVoice).', 'community.use', 's'],
            ['albums', '🖼️', 'Foto-Alben',   'Etappe 6',   'soon', 'Verschlüsselte gemeinsame Alben.', '', 's'],
        ]],
    ];
}

/** Adresse einer Ansicht: community.php?v=<id> (leer = Übersicht). Nur Kennungen aus gc_menu() sind gültig. */
function gc_url(string $id = ''): string { return 'community.php' . ($id === '' ? '' : '?v=' . rawurlencode($id)); }

/** Ansicht aus ?v= – nur aus der festen Menüliste, sonst '' (= Übersicht). Eintrag „modq“ nur mit dem Recht (gc_menu prüft es). */
function gc_view_id(string $v): string {
    if ($v === '' || !preg_match('/^[a-z0-9]{2,16}$/', $v)) return '';
    foreach (gc_items() as $i) if ($i['id'] === $v) return $v;
    return '';
}

/** Eintrag zu einer Kennung (aus gc_items) oder null */
function gc_item(string $id): ?array { foreach (gc_items() as $i) if ($i['id'] === $id) return $i; return null; }

/** Kachelgrößen der Übersicht je Gruppe: volle Zeilen im 4-Spalten-Raster, keine Lücken (1→xl, 2→m m, 3→s s m, 4→s s s s, mehr: Reihen zu 4 + Rest) */
function gc_tile_sizes(int $n): array {
    $out = [];
    while ($n >= 4) { array_push($out, 's', 's', 's', 's'); $n -= 4; }
    return array_merge($out, [[], ['xl'], ['m', 'm'], ['s', 's', 'm']][$n]);
}

/** Flache Liste für Direkt-Zugriff (Strg+D) und Tests; Einträge ohne passendes Recht bleiben drin (Zugriff regelt das Ziel). */
function gc_items(): array {
    $out = [];
    foreach (gc_menu() as $gk => [$gi, $gl, $items]) foreach ($items as [$id, $ic, $l, $t, $kind, $d, $perm, $size]) {
        $href = gc_url($id);   // jeder Menüpunkt hat eine eigene Ansicht (kein OnePager)
        $out[] = ['id' => $id, 'group' => $gl, 'icon' => $ic, 'label' => $l, 'href' => $href, 'kind' => $kind, 'desc' => $d, 'perm' => $perm, 'to' => $t, 'size' => $size];
    }
    return $out;
}

/** Daten für den Direkt-Zugriff im Browser (nur Beschriftung + Ziel, nichts Persönliches) */
function gc_direct_data(): array {
    return array_map(fn($i) => ['id' => $i['id'], 'g' => $i['group'], 'i' => gn_img_key('gc:' . $i['id']) !== null ? '' : $i['icon'], 'l' => $i['label'], 'h' => $i['href']] + (($n = gn_img_key('gc:' . $i['id'])) ? ['m' => gn_img_url($n)] : []), gc_items());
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
