<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Feste Daten der Ecke „Emulatoren & Mods“ (gamehub.php?ansicht=emulatoren, inc/modules/gamehub_emu.php). Öffentlich für alle: nur Unbedenkliches.
 * Nie hier: Links oder Hinweise zu Spielabbildern, Schlüsseln, Systemdateien, Umbauten, Umgehen von Kopierschutz, Preise oder Partner-Links.
 * Links nur auf offizielle Projektseiten (Hosts stehen fest in GH_EMU_HOSTS). Fakten nachgeprüft an den Projektseiten / READMEs; beim Ändern „checked“ neu setzen.
 * DuckStation fehlt mit Absicht: Lizenz CC BY-NC-ND, also nicht quelloffen. Keine Switch-Emulatoren.
 */
return [
    'checked' => '24.12.2026',
    'emulators' => [
        ['name' => 'mGBA', 'systems' => 'Game Boy, Game Boy Color, Game Boy Advance', 'os' => 'Windows · macOS · Linux', 'license' => 'MPL-2.0', 'url' => 'https://mgba.io/',
            'text' => 'Genauer Emulator für die Game-Boy-Familie: Speicherstände, Zurückspulen, Vorspulen und Cheats.'],
        ['name' => 'Dolphin', 'systems' => 'GameCube, Wii', 'os' => 'Windows · macOS · Linux · Android', 'license' => 'GPL-2.0-or-later', 'url' => 'https://dolphin-emu.org/',
            'text' => 'Emulator für GameCube und Wii. Auf dem Handy brauchst du Android 7 oder neuer mit 64 Bit.'],
        ['name' => 'Cemu', 'systems' => 'Wii U', 'os' => 'Windows · Linux · macOS (noch experimentell)', 'license' => 'MPL-2.0', 'url' => 'https://cemu.info/',
            'text' => 'Wii-U-Emulator mit Grafikpaketen und Unterstützung für Mods.'],
        ['name' => 'melonDS', 'systems' => 'Nintendo DS (DSi teilweise)', 'os' => 'Windows · macOS · Linux', 'license' => 'GPL-3.0-or-later', 'url' => 'https://melonds.kuribo64.net/',
            'text' => 'DS-Emulator, der auf Genauigkeit und Geschwindigkeit setzt.'],
        ['name' => 'PCSX2', 'systems' => 'PlayStation 2', 'os' => 'Windows · macOS · Linux', 'license' => 'GPL-3.0', 'url' => 'https://pcsx2.net/',
            'text' => 'Emulator für PlayStation-2-Spiele.', 'note' => 'BIOS von der eigenen Konsole nötig.'],
        ['name' => 'PPSSPP', 'systems' => 'PSP', 'os' => 'Windows · macOS · Linux · Android', 'license' => 'GPL-2.0-or-later', 'url' => 'https://www.ppsspp.org/',
            'text' => 'PSP-Emulator für den PC und fürs Handy.'],
        ['name' => 'RetroArch', 'systems' => 'Viele Systeme über Zusatzmodule („Cores“)', 'os' => 'Windows · macOS · Linux · Android', 'license' => 'GPL-3.0', 'url' => 'https://www.retroarch.com/',
            'text' => 'Eine Oberfläche für viele Emulatoren. Jeder Core hat eine eigene Lizenz – nicht alle sind quelloffen.', 'note' => 'Manche Cores: BIOS von der eigenen Konsole nötig.'],
        ['name' => 'ScummVM', 'systems' => 'Klassische Adventures und Rollenspiele', 'os' => 'Windows · macOS · Linux · Android', 'license' => 'GPL-3.0', 'url' => 'https://www.scummvm.org/',
            'text' => 'Kein Konsolen-Emulator, sondern spielt alte PC-Spiele auf neuen Geräten. Du brauchst die Spieldateien deines eigenen Originals.'],
    ],
];
