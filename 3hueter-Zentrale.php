<?php
/**
 * Datenhaltung der Destiny-2-Linksammlung (Tools, Creator, Datenbanken, Guides). Seit der Fusion mit D2 Nexus (d2nexus.php,
 * Bereich „Tools & Guides“) hat diese Datei keine eigene Seite mehr: Aufrufe im Browser werden dauerhaft (301) nach
 * d2nexus.php#tools umgeleitet. Die Datei bleibt Hub-Datei (LINKS_ONLY-Zeile unten), damit Link-Check, Suche, Dashboard und die
 * gespeicherten Änderungen (data/json/links_3hueter-Zentrale.json) unverändert weiterlaufen.
 */
// Umfangreiche und erweiterte Tool- & Creator-Datenbank für Destiny 2
$categories = [
    "Management & Ausrüstung" => [
        [
            "title" => "DIM (Destiny Item Manager)",
            "url" => "https://destinyitemmanager.com",
            "desc" => "Unverzichtbar: Inventar, Tresor, Loadouts & Poststelle verwalten.",
            "icon" => "🎒"
        ],
        [
            "title" => "D2ArmorPicker",
            "url" => "https://d2armorpicker.com",
            "desc" => "Berechnet perfekte Rüstungskombinationen für deine Wunsch-Stats.",
            "icon" => "🛡️"
        ],
        [
            "title" => "Mobalytics Builds",
            "url" => "https://mobalytics.gg/destiny-2",
            "desc" => "Meta-Builds, Artefakt-Setups und detaillierte Gameplay-Loops.",
            "icon" => "⚡"
        ],
        [
            "title" => "Little Light (App/Web)",
            "url" => "https://littlelight.club",
            "desc" => "Fantastische Begleit-App (iOS/Android/Web) für Loadouts und Inventar-Management unterwegs.",
            "icon" => "📱"
        ],
        [
            "title" => "Vault Cleaner (Recipes)",
            "url" => "https://destinyrecipes.com/vault",
            "desc" => "Hilft dir beim Ausmisten des Tresors vor großen Add-on-Releases.",
            "icon" => "🧹"
        ]
    ],
    "Creator & Guide YouTuber" => [
        [
            "title" => "Miftaka",
            "url" => "https://www.youtube.com/@Miftaka",
            "desc" => "Hervorragende deutsche Guides, Lore-Analysen und Build-Videos für Destiny 2.",
            "icon" => "🎥"
        ],
        [
            "title" => "Aztecross",
            "url" => "https://www.youtube.com/@Aztecross",
            "desc" => "Einer der bekanntesten englischen Content Creator für Endgame, Reviews und Meta.",
            "icon" => "🔥"
        ],
        [
            "title" => "Datto",
            "url" => "https://www.youtube.com/@Datto",
            "desc" => "Die Go-to-Adresse für mathematisch fundierte Analysen, Raid-Guides und Deep Dives.",
            "icon" => "📊"
        ],
        [
            "title" => "Fallout Plays",
            "url" => "https://www.youtube.com/@FalloutPlays",
            "desc" => "Tiefgehende Waffen-Reviews, God-Roll-Analysen und PvP/PvE-Tipps.",
            "icon" => "🎯"
        ],
        [
            "title" => "KackisHD",
            "url" => "https://www.youtube.com/@KackisHD",
            "desc" => "Umfangreiche Schritt-für-Schritt-Guides für Quests, Raids und Dungeons.",
            "icon" => "🛡️"
        ],
        [
            "title" => "Esoterickk",
            "url" => "https://www.youtube.com/@Esoterickk",
            "desc" => "Legendäre Solo-Run-Videos für Dungeons, Spitzenreiter und Raids ohne Kommentar.",
            "icon" => "👑"
        ]
    ],
    "Datenbanken & God-Rolls" => [
        [
            "title" => "Light.gg",
            "url" => "https://light.gg",
            "desc" => "Waffendatenbank, Bewertungen & Community God-Roll-Checker.",
            "icon" => "🔫"
        ],
        [
            "title" => "D2Foundry",
            "url" => "https://d2foundry.gg",
            "desc" => "Der beste Waffensimulator für Perks, Stats, Ranges und Reload-Zeiten.",
            "icon" => "🧪"
        ],
        [
            "title" => "Bray.tech",
            "url" => "https://bray.tech",
            "desc" => "Triumph-Checklisten, Sammlungen, Lore und interaktive Karten.",
            "icon" => "🗺️"
        ],
        [
            "title" => "Ishtar Collective",
            "url" => "https://ishtar-collective.net",
            "desc" => "Das ultimative Archiv für die gesamte Destiny-Lore und Story-Einträge.",
            "icon" => "📜"
        ],
        [
            "title" => "Destiny Sets",
            "url" => "https://destinysets.com",
            "desc" => "Übersicht über fehlende Rüstungssets, Waffen und Badges.",
            "icon" => "📦"
        ],
        [
            "title" => "TodayInDestiny",
            "url" => "https://todayindestiny.com",
            "desc" => "Aktuelle Händler, Eververse-Rotationen, Nightfalls und Raid-Wünsche.",
            "icon" => "✨"
        ]
    ],
    "Guides & Lernplattformen" => [
        [
            "title" => "Blueberries.gg",
            "url" => "https://blueberries.gg",
            "desc" => "Hervorragende, übersichtliche Guides für Einsteiger und Endgame-Veteranen.",
            "icon" => "📖"
        ],
        [
            "title" => "D2 Sanctuary",
            "url" => "https://d2sanctuary.com",
            "desc" => "Community-Hub für Solo-Spieler, Spieler mit Behinderungen & Guided Games.",
            "icon" => "🤝"
        ],
        [
            "title" => "Lost Sector Info",
            "url" => "https://kyberscorner.com",
            "desc" => "Aktuelle Verlorene Sektoren, Legendäre Belohnungen und Champion-Leitfäden.",
            "icon" => "🔑"
        ]
    ],
    "Statistiken, Berichte & Leaderboards" => [
        [
            "title" => "Raid Report",
            "url" => "https://raid.report",
            "desc" => "Raid-Historie, Clears, Speedruns und Team-Statistiken.",
            "icon" => "👑"
        ],
        [
            "title" => "Trials Report",
            "url" => "https://trials.report",
            "desc" => "Osiris-Statistiken, K/D-Raten und Loadout-Scouts im PvP.",
            "icon" => "🔺"
        ],
        [
            "title" => "Grandmaster Report",
            "url" => "https://gm.report",
            "desc" => "Statistiken und Erfolge für Spitzenreiter-Dämmerungen.",
            "icon" => "💀"
        ],
        [
            "title" => "Dungeon Report",
            "url" => "https://dungeon.report",
            "desc" => "Solos, Duos und Gesamt-Clears für alle Verliese.",
            "icon" => "🗝️"
        ],
        [
            "title" => "Emblem Report",
            "url" => "https://emblem.report",
            "desc" => "Tracker für seltene Abzeichen und deren Fundorte.",
            "icon" => "🛡️"
        ],
        [
            "title" => "Wasted on Destiny",
            "url" => "https://wastedondestiny.com",
            "desc" => "Erschreckend präzise Auswertung deiner gesamten Ingame-Spielzeit.",
            "icon" => "⏳"
        ]
    ],
    "Offizielle Links" => [
        [
            "title" => "Bungie.net",
            "url" => "https://bungie.net",
            "desc" => "Offizielle Website, Forum, Account-Verwaltung & Code-Einlösung.",
            "icon" => "🌐"
        ],
        [
            "title" => "Bungie Help (Twitter/X)",
            "url" => "https://x.com/BungieHelp",
            "desc" => "Live-Updates zu Serverstatus, Hotfixes und bekannten Bugs.",
            "icon" => "🚨"
        ]
    ]
];

// Im Browser hinzugefügte/geänderte Links laden (gespeichert in links_<hub>.json, hat Vorrang vor der Liste oben)
require_once __DIR__ . '/inc/modules/hub.php';
$categories = hub_load(__FILE__, $categories);

// Wird von Link-Check, Suche und Dashboard eingebunden – dann nur die Daten liefern.
if (defined('LINKS_ONLY')) return $categories;
// Wird von D2 Nexus (d2nexus.php) eingebunden – ebenfalls nur die Daten (inkl. gespeicherter Änderungen)
if (defined('D2HUB_EMBED')) return $categories;

// Alte Adresse: dauerhaft zu D2 Nexus, Abfrage (z. B. ?msg=…) bleibt erhalten
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: d2nexus.php' . ($qs !== '' ? '?' . $qs : '') . '#tools', true, 301);
exit;
