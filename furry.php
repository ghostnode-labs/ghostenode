<?php
/**
 * Datenhaltung der Furry-Linksammlung (Cons, Stammtische, Shops …). Seit der Fusion mit dem Furry Hub (furhub.php, Bereich
 * „Community“) hat diese Datei keine eigene Seite mehr: Aufrufe im Browser werden dauerhaft (301) nach furhub.php#community
 * umgeleitet. Die Datei bleibt Hub-Datei (LINKS_ONLY-Zeile unten), damit Link-Check, Suche, Dashboard und die gespeicherten
 * Änderungen (data/json/links_furry.json) unverändert weiterlaufen.
 */
// Umfangreiche, extrem ausführliche & duplikatsfreie Linksammlung
$categories = [
    "Regionale Cons, Meets & Stammtische (Süddeutschland & Nachbarn)" => [
        [
            "title" => "RheinFurs",
            "url" => "https://rheinfurs.de",
            "desc" => "Regionale Furry-Community, Stammtische und Walks im Rhein-Neckar- / Rhein-Main-Gebiet.",
            "icon" => "🍷"
        ],
	[
            "title" => "Südstaatenfurs (S-S-F)",
            "url" => "https://s-s-f.de/",
            "desc" => "Offizielle Website & Portal der Südstaatenfurs für Stammtische, Treffen und Events.",
            "icon" => "🦁"
        ],
        [
            "title" => "SaarFurs",
            "url" => "https://saarfurs.de",
            "desc" => "Regionale Treffen, Stammtische und gemütliches Beisammensein im Saarland.",
            "icon" => "⛏️"
        ],
        [
            "title" => "SwissFurry (Schweiz)",
            "url" => "https://swissfurry.ch",
            "desc" => "Schweizer Fandom-Portal für regionale Meets, Walks und die Romandie/Deutschschweiz.",
            "icon" => "🧀"
        ]
    ],

    "Europäische Präsenz-Conventions" => [
        [
            "title" => "Eurofurence (Deutschland)",
            "url" => "https://www.eurofurence.org",
            "desc" => "Die größte Furry-Convention Europas (Hamburg) mit über 9.000 Teilnehmern.",
            "icon" => "🏰"
        ],
        [
            "title" => "NordicFuzzCon (Schweden)",
            "url" => "https://nordicfuzzcon.org",
            "desc" => "Riesige skandinavische Convention in Malmö mit fantastischer Atmosphäre.",
            "icon" => "❄️"
        ],
        [
            "title" => "ConFuzzled (Großbritannien)",
            "url" => "https://confuzzled.org.uk",
            "desc" => "Die traditionsreichste und größte britische Furry-Convention.",
            "icon" => "welt"
        ],
        [
            "title" => "Scotiacon (Schottland)",
            "url" => "https://scotiacon.org.uk",
            "desc" => "Die schottische Convention mit toller Stimmung in Glasgow.",
            "icon" => "󠁧󠁢󠁳󠁣󠁴󠁿"
        ],
        [
            "title" => "Dutch FurCon / FWH (Niederlande)",
            "url" => "https://dutchfurcon.nl",
            "desc" => "Die zentrale niederländische Convention für Events, Dances und Fursuiting.",
            "icon" => "🌷"
        ],
        [
            "title" => "Awoostria (Österreich)",
            "url" => "https://awoostria.at",
            "desc" => "Die österreichische Hotel-Convention im Herzen von Wien.",
            "icon" => "welt"
        ],
        [
            "title" => "Furizon (Italien)",
            "url" => "https://furizon.net",
            "desc" => "Italienische Resort-Convention mit Fokus auf Urlaub, Community und Strand/Berge.",
            "icon" => "welt"
        ],
        [
            "title" => "CESFUR (Tschechien)",
            "url" => "https://cesfur.org",
            "desc" => "Die älteste und bekannteste tschechische Furry-Convention.",
            "icon" => "welt"
        ],
        [
            "title" => "Furest / Fauntastic (Frankreich)",
            "url" => "https://fauntastic.eu",
            "desc" => "Die größte französische Furry-Convention in der Nähe von Lyon.",
            "icon" => "welt"
        ]
    ],

    "Online-Furcons & VR-Events" => [
        [
            "title" => "Furality Online Xperience (F.O.X.)",
            "url" => "https://furality.org",
            "desc" => "Die weltweit größte virtuelle VR-Convention in VRChat mit Custom-Welten & Club F.Y.N.N.",
            "icon" => "🥽"
        ],
        [
            "title" => "Furality Flower Festival",
            "url" => "https://furality.org/festival",
            "desc" => "Das offizielle Frühlings-Event von Furality direkt in VRChat.",
            "icon" => "🌸"
        ],
        [
            "title" => "CozyCon",
            "url" => "https://cozycononline.com",
            "desc" => "Eine der beliebtesten gemütlichen Online-Conventions (VRChat, Discord & Streaming).",
            "icon" => "☕"
        ],
    ],

"Bücher, Verlage, Merch & SFW-Shops" => [
        [
            "title" => "FurPlanet",
            "url" => "https://furplanet.com",
            "desc" => "Der bekannteste Verlag und Online-Shop für Romane, Kurzgeschichten und Comics.",
            "icon" => "📚"
        ],
        [
            "title" => "Hyena Agenda",
            "url" => "https://hyena-agenda.com/",
            "desc" => "Hochwertiges Streetwear- und Apparel-Label mit einzigartigen, stylischen Furry-Designs.",
            "icon" => "👕"
        ],
        [
            "title" => "Pawprint Press",
            "url" => "https://store.pawprint.press/",
            "desc" => "Offizieller Verlag & Shop für beliebte Comics (z. B. Lackadaisy), Artbooks, Plüschis und Merch.",
            "icon" => "🧸"
        ],
        [
            "title" => "Sofawolf Press",
            "url" => "https://www.sofawolf.com",
            "desc" => "Unabhängiger Verlag für hochwertige Romane, Graphic Novels und Anthologien.",
            "icon" => "📖"
        ],
        [
            "title" => "IllumiCyberwear",
            "url" => "https://illumicyberwear.com/",
            "desc" => "Cyberpunk- und LED-Apparel, leuchtende Accessoires & Visiere für Events und Fursuits.",
            "icon" => "💡"
        ],
        [
            "title" => "Angy Paws",
            "url" => "https://angypaws.com/",
            "desc" => "Spezialanbieter für bunte Fandom-Socken, Armstulpen, Pins und Kleidung.",
            "icon" => "🧦"
        ],
        [
            "title" => "Critter Cove",
            "url" => "https://crittercove.ca/",
            "desc" => "Alternative Streetwear, Prints und Accessoires inspiriert von Natur, Geschöpfen und Furries.",
            "icon" => "🐾"
        ],
        [
            "title" => "0 Fox Shop",
            "url" => "https://0foxshop.com/",
            "desc" => "Kleidung, Accessoires und Deko-Artikel im Fuchsmotiv und Anthro-Stil.",
            "icon" => "🦊"
        ]
    ],
    "NSFW & Adult Content" => [
        [
            "title" => "e621 (NSFW)",
            "url" => "https://e621.net",
            "nsfw" => true,
            "desc" => "Das größte, tag-basierte Archiv für Adult Art, Animationen und Illustrationen.",
            "icon" => "🔞"
        ],
        [
            "title" => "Bad Dragon",
            "url" => "https://bad-dragon.com",
            "desc" => "Spezialshop für Adult-Toys, Custom-Silikon-Produkte und Merchandise.",
            "icon" => "🐉"
        ],
        [
            "title" => "Subscribestar / Patreon (Furry Tag)",
            "url" => "https://subscribestar.adult",
            "desc" => "Beliebte Crowdfunding-Plattformen für NSFW-Künstler und Comic-Ersteller.",
            "icon" => "💳"
        ]
    ],
    "Art & Galerien" => [
        [
            "title" => "FurAffinity",
            "url" => "https://www.furaffinity.net",
            "desc" => "Die traditionsreichste und größte Plattform für Furry-Kunst, Geschichten und Fotografie.",
            "icon" => "🦊"
        ],
        [
            "title" => "e621",
            "url" => "https://e621.net",
            "nsfw" => true,
            "desc" => "Das umfassendste, tag-basierte Archiv für digitale Illustrationen und Kunst.",
            "icon" => "🐾"
        ],
        [
            "title" => "e926",
            "url" => "https://e926.net",
            "desc" => "Die SFW-Version (Safe for Work) von e621 – ideal für den Alltag.",
            "icon" => "🌿"
        ],
        [
            "title" => "Inkbunny",
            "url" => "https://inkbunny.net",
            "nsfw" => true,
            "desc" => "Beliebte Galerie- und Hosting-Plattform mit Fokus auf Artwork, Comics und Literatur.",
            "icon" => "🐰"
        ],
        [
            "title" => "Furry Network",
            "url" => "https://furrynetwork.com",
            "desc" => "Moderne Plattform für Artworks, Multimedia-Inhalte, Literatur und Künstlerprofile.",
            "icon" => "🌐"
        ],
        [
            "title" => "Weasyl",
            "url" => "https://www.weasyl.com",
            "desc" => "Open-Source-orientierte Galerie-Plattform für Künstler, Schreiber und Musiker.",
            "icon" => "🖌️"
        ]
    ],

    "Marktplätze & Fursuit-Services" => [
        [
            "title" => "The Dealers Den",
            "url" => "https://www.thedealersden.com",
            "desc" => "Der weltweit größte Auktions- und Marktplatz für Fursuits, Artworks und Sammlerstücke.",
            "icon" => "🛍️"
        ],
        [
            "title" => "FursuitReview",
            "url" => "https://fursuitreview.com",
            "desc" => "Unabhängige Bewertungsplattform für Fursuit-Maker, Qualität und Kundenerfahrungen.",
            "icon" => "⭐"
        ],
        [
            "title" => "Matrices' Fursuit Tutorials",
            "url" => "https://matrices.net",
            "desc" => "Die legendäre Anleitungssammlung zum Selberbauen von Fursuits und Masken.",
            "icon" => "🧵"
        ],
        [
            "title" => "GetCritter",
            "url" => "https://getcritter.com",
            "desc" => "Nützliche Plattform zur Übersicht und Vermittlung rund um Fursuiting und Equipment.",
            "icon" => "🐺"
        ],
        [
            "title" => "Fursuit Maker Database",
            "url" => "https://fursuitmaker.com",
            "desc" => "Verzeichnis zum Suchen und Entdecken aktiver Fursuit-Bauer rund um den Globus.",
            "icon" => "🪡"
        ]
    ],

    "Wissen & Community-Tools" => [
        [
            "title" => "WikiFur (Deutsch)",
            "url" => "https://de.wikifur.com",
            "desc" => "Die freie Enzyklopädie rund um die Furry-Fandom, Geschichte, Slang und Begriffe.",
            "icon" => "📚"
        ],
        [
            "title" => "Art Fight",
            "url" => "https://artfight.net",
            "desc" => "Das beliebte jährliche Sommer-Event für spielerischen Art-Trade zwischen Teams.",
            "icon" => "⚔️"
        ],
        [
            "title" => "Barq App",
            "url" => "https://barq.app",
            "desc" => "Social-App zum Finden von lokalen Furries, Treffen und Events in deiner Umgebung.",
            "icon" => "📲"
        ],
        [
            "title" => "WikiFur Conventions List",
            "url" => "https://en.wikifur.com/wiki/Category:Conventions",
            "desc" => "Die weltweite vollständige Datenbank aller vergangenen und kommenden Conventions.",
            "icon" => "📅"
        ]
    ]
];

// Im Browser hinzugefügte/geänderte Links laden (gespeichert in links_<hub>.json, hat Vorrang vor der Liste oben)
require_once __DIR__ . '/inc/modules/hub.php';
$categories = hub_load(__FILE__, $categories);

// Wird von Link-Check, Suche und Dashboard eingebunden – dann nur die Daten liefern.
if (defined('LINKS_ONLY')) return $categories;
// Wird vom Furry Hub (furhub.php) eingebunden – ebenfalls nur die Daten (inkl. gespeicherter Änderungen)
if (defined('FURHUB_EMBED')) return $categories;

// Alte Adresse: dauerhaft zum Furry Hub, Abfrage (z. B. ?msg=…) bleibt erhalten
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: furhub.php' . ($qs !== '' ? '?' . $qs : '') . '#community', true, 301);
exit;
