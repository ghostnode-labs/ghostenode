<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Ansicht „Emulatoren & Mods“ (gamehub.php?ansicht=emulatoren). Feste Texte und Daten (inc/data/emulatoren.php), keine Datenbank, keine Formulare,
 * funktioniert ohne JavaScript. Für alle sichtbar: deshalb ausschließlich Unbedenkliches (Regeln im Kopf der Datendatei; geprüft in tools/tests/gamehub_test.php).
 */
const GH_EMU_URL = 'gamehub.php?ansicht=emulatoren';
/** Feste Erlaubt-Liste der fremden Hosts, auf die diese Ansicht verlinken darf */
const GH_EMU_HOSTS = ['mgba.io', 'dolphin-emu.org', 'cemu.info', 'melonds.kuribo64.net', 'pcsx2.net', 'www.ppsspp.org', 'www.retroarch.com', 'www.scummvm.org',
    'github.com', 'gamebanana.com', 'www.gesetze-im-internet.de', 'www.bundesgerichtshof.de'];
/** Suchwörter für die Seiten-Suche (search.php) */
const GH_EMU_KEYWORDS = 'Emulatoren & Mods Emulator mGBA Dolphin Cemu melonDS PCSX2 PPSSPP RetroArch ScummVM Zelda Breath of the Wild BOTW Mod UKMM BCML Second Wind Relics of the Past FPS++ Grafikpaket Spielstand Modul Sicherungskopie Action Replay';

function gh_emu_data(): array { static $d = null; return $d ??= require __DIR__ . '/../data/emulatoren.php'; }

/** Umschalter oben auf den GhostGames-Seiten */
function gh_nav(string $on): string {
    $h = '<nav class="gh-nav" aria-label="Bereiche von GhostGames">';
    foreach (['games' => ['gamehub.php', 'Spiele'], 'emu' => [GH_EMU_URL, 'Emulatoren & Mods']] as $k => [$url, $label])
        $h .= '<a href="' . e($url) . '"' . ($on === $k ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
    return $h . '</nav>';
}

/** Link auf eine fremde Seite: als extern erkennbar (↗), US-Anbieter GitHub gekennzeichnet. $translate = Beschriftung ist ein Wort der Seite, kein Name. */
function gh_emu_link(string $url, string $label, bool $translate = false): string {
    $us = parse_url($url, PHP_URL_HOST) === 'github.com';
    return '<a class="gh-ext" href="' . e($url) . '" target="_blank" rel="noopener noreferrer"><span' . ($translate ? '' : ' data-no-i18n') . '>' . e($label) . '</span> <span aria-hidden="true">↗</span></a>'
        . ($us ? ' <span class="gh-us">GitHub: US-Anbieter, CLOUD Act</span>' : '');
}

/** Aufzählung aus festen Sätzen (jeder Satz ein eigener Textknoten, damit die Übersetzung greift) */
function gh_emu_list(array $items, string $tag = 'ul'): string {
    $h = '<' . $tag . ' class="gh-points">';
    foreach ($items as $i) $h .= '<li>' . e($i) . '</li>';
    return $h . '</' . $tag . '>';
}

function gh_emu_view(): void {
    $d = gh_emu_data();
    $title = 'Emulatoren & Mods';
    $desc = 'Quelloffene Emulatoren, Mods für Zelda: Breath of the Wild mit Cemu und was in Deutschland erlaubt ist.';
    gh_head($title, $desc, '<meta property="og:title" content="' . e($title) . ' · GhostGames"><meta property="og:description" content="' . e($desc) . '"><meta property="og:type" content="website">');
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl">' . gh_nav('emu') . '<div class="cm-eyebrow">GhostGames</div><h1>Emulatoren &amp; Mods</h1>'
        . '<p class="cm-lead">Alte Spiele am PC oder Handy spielen: gepflegte Emulatoren mit offenem Quellcode, Mods an einem großen Beispiel und was dabei erlaubt ist.</p>'
        . '<p class="gh-src">Links mit ↗ führen zu fremden Seiten.</p>'
        . '<nav class="gh-jump" aria-label="Auf dieser Seite"><a href="#emulatoren">Emulatoren</a><a href="#botw">Zelda: Breath of the Wild</a><a href="#erlaubt">Was ist erlaubt?</a><a href="#mods">Mods: was geht?</a><a href="#spielstaende">Spielstände retten</a></nav></section>';

    echo '<section class="cm-card sz-xl" id="emulatoren"><h2>Emulatoren</h2><p>Ein Emulator bildet eine Konsole als Programm nach. Spiele sind nicht dabei.</p><p class="gh-src"><span>Stand geprüft am</span> <span data-no-i18n>' . e($d['checked']) . '</span></p></section>';
    $cards = [];
    foreach ($d['emulators'] as $m)
        $cards[] = [1, '<h3 class="gh-emu" data-no-i18n>' . e($m['name']) . '</h3><p>' . e($m['text']) . '</p>'
            . (isset($m['note']) ? '<p class="gh-note">' . e($m['note']) . '</p>' : '')
            . '<dl class="gh-facts"><dt>Konsole</dt><dd>' . e($m['systems']) . '</dd><dt>Läuft auf</dt><dd>' . e($m['os']) . '</dd><dt>Lizenz</dt><dd data-no-i18n>' . e($m['license']) . '</dd></dl>'
            . '<p class="gh-src">' . gh_emu_link($m['url'], 'Projektseite', true) . '</p>'];
    gh_grid($cards);

    echo '<section class="cm-card sz-xl" id="botw"><div class="cm-eyebrow">Beispiel</div><h2><span data-no-i18n>Zelda: Breath of the Wild</span> <span>mit Cemu</span></h2>'
        . '<p class="cm-lead">Cemu spielt die Wii-U-Fassung. Mit Grafikpaketen und Mods sieht das Spiel schärfer aus, läuft flüssiger oder bekommt neue Inhalte.</p></section>';
    $packs = '<h2>Grafikpakete</h2><p>Kleine Zusätze für Cemu, die du einzeln an- und ausschaltest. Du lädst sie in Cemu im Fenster für Grafikpakete herunter. Danach: Rechtsklick aufs Spiel, dann „Edit graphic packs“.</p>'
        . gh_emu_list([
            'FPS++: hebt die Bildrate über das Original an. Bei hohen Werten können Fehler auftreten.',
            'Auflösung: bis weit über 4K, auch für Breitbild-Monitore.',
            'Schatten: mehrere Stufen. Die höchste gilt als instabil.',
            'Kantenglättung: ausschalten oder eine andere Art wählen.',
        ])
        . '<p class="gh-src">' . gh_emu_link('https://github.com/cemu-project/cemu_graphic_packs', 'cemu_graphic_packs') . '</p>';
    $mgr = '<h2>Mod-Manager</h2><p>Mods ändern oft dieselben Dateien. Ein Mod-Manager führt sie zusammen.</p>'
        . gh_emu_list(['Nimm UKMM (Windows 10/11 oder Linux).', 'BCML ist eingestellt. Seine Entwickler empfehlen selbst den Nachfolger UKMM.'])
        . '<p class="gh-src">' . gh_emu_link('https://github.com/NiceneNerd/UKMM', 'UKMM') . '</p>';
    $big = '<h2>Große Mods</h2><h3 data-no-i18n>Second Wind</h3><p>Eine Erweiterung in der Größe eines Zusatzpakets mit neuen Inhalten und Verbesserungen. Braucht die Wii-U-Spielversion 1.5.0 mit den Zusatzinhalten (DLC) und UKMM.</p>'
        . '<p class="gh-src">' . gh_emu_link('https://gamebanana.com/projects/35468', 'Second Wind') . '</p>'
        . '<h3 data-no-i18n>Relics of the Past</h3><p>Macht das Spiel deutlich schwerer, vor allem durch viele Änderungen an der Spielwelt. Lies vor dem Start die Mod-Seite.</p>'
        . '<p class="gh-src">' . gh_emu_link('https://gamebanana.com/mods/414822', 'Relics of the Past') . '</p>';
    $order = '<h2>Reihenfolge und Tipps</h2>'
        . gh_emu_list([
            'Zuerst den Spielstand sichern: Rechtsklick aufs Spiel, „Save directory“, den Ordner kopieren.',
            'Dann prüfen, ob das Spiel ohne Mods sauber läuft.',
            'Mods einzeln dazunehmen und nach jedem kurz testen.',
            'Second Wind gehört in UKMM ganz nach unten (niedrigste Priorität).',
            'Für Second Wind in den Grafikpaketen „Extended Memory“ einschalten und „Draw Distance“ ausschalten.',
        ], 'ol')
        . gh_emu_list([
            'Wii-U- und Switch-Mods nicht mischen. Für Cemu brauchst du die Wii-U-Fassung eines Mods.',
            'Bei Second Wind gibt es manche Ereignisse nur mit einem neuen Spielstand. Fang für große Mods am besten neu an.',
            'Second Wind und Relics of the Past nicht zusammen nutzen: Sie können sich in die Quere kommen und zu Abstürzen führen.',
        ]);
    gh_grid([[2, $packs], [2, $mgr], [2, $big], [2, $order]]);

    $law = '<span id="erlaubt" class="gh-anchor"></span><h2>' . gn_img('impressum', 24, '', '', false) . ' <span>Was ist erlaubt?</span></h2><p class="gh-warn">Kurz erklärt für Deutschland. Das ist keine Rechtsberatung.</p>'
        . gh_emu_list([
            'Emulatoren selbst sind legal.',
            'Von deinem eigenen Original darfst du eine Sicherungskopie machen, wenn sie nötig ist, um das Spiel künftig zu nutzen (§ 69d UrhG).',
            'Die Privatkopie (§ 53 UrhG) gilt nicht für Programme.',
            'Fertige ROMs aus dem Netz sind nicht erlaubt – auch dann nicht, wenn du das Original besitzt.',
            'Gib deine Kopien nicht weiter.',
            'Bei Konsolen mit verschlüsselten Spielen ist die Rechtslage eine Grauzone.',
        ])
        . '<p class="gh-src">' . gh_emu_link('https://www.gesetze-im-internet.de/urhg/__69d.html', '§ 69d UrhG') . '</p>';
    $mods = '<span id="mods" class="gh-anchor"></span><h2>' . gn_img('baukasten', 24, '', '', false) . ' <span>Mods: was geht, was nicht?</span></h2><p class="gh-warn">Auch das ist keine Rechtsberatung.</p>'
        . gh_emu_list([
            'Offline und nur für dich ist eine Mod in der Regel unproblematisch, solange sie keine Original-Spieldateien mitliefert.',
            'In Online-Spielen kann dein Konto gesperrt werden. Lies immer die Regeln des Spiels.',
            'Selbst veröffentlichen: nur eigene Inhalte, und beachte die Regeln des Herstellers. Geld dafür zu verlangen ist oft nicht erlaubt.',
            'Sony gegen Datel („Action Replay“): Laut EuGH (C-159/23, 17.10.2024) und BGH (I ZR 157/21, 31.07.2025) verletzt eine Software, die nur Werte im Arbeitsspeicher ändert und den Programmcode nicht umschreibt, nicht das Urheberrecht am Spiel.',
        ])
        . '<p class="gh-src">' . gh_emu_link('https://www.bundesgerichtshof.de/SharedDocs/Pressemitteilungen/DE/2025/2025149.html', 'Pressemitteilung des BGH', true) . '</p>';
    $save = '<span id="spielstaende" class="gh-anchor"></span><h2>' . gn_img('backup', 24, '', '', false) . ' <span>Spielstände alter Module sichern</span></h2><p>Viele alte Module merken sich den Spielstand mit Hilfe einer kleinen Batterie. Ist sie leer, ist der Spielstand weg.</p>'
        . gh_emu_list([
            'Sichere wichtige Spielstände rechtzeitig mit einem Auslesegerät für Module.',
            'Sichere immer vor einem Batteriewechsel – dabei kann der Stand verloren gehen.',
            'Manche Module speichern ohne Batterie. Eine Sicherung schadet trotzdem nicht.',
            'Die Sicherung ist nur für dich.',
        ]);
    gh_grid([[2, $law], [2, $mods], [4, $save]]);
    echo '</div>';
    gh_foot();
}
