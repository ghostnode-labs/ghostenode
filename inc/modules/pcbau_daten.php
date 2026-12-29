<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostBuild: Stand der Teile-Daten und Kategorien – gemeinsam für den Generator (tools/build-pcteile.php), die Seite und die Prüfung der Setups.
 * Daten: „Enthält Daten aus BuildCores OpenDB, verfügbar unter der Open Data Commons Attribution License (ODC-By) v1.0“.
 */
const PCT_COMMIT = 'ef7e601b78875a931a4ad9fa1ccce7000f3e5ecf';   // 2026-10-05, letzter Stand unter ODC-By 1.0 – NICHT anheben
const PCT_DIR = __DIR__ . '/../../assets/data/pcteile';

/** Kategorie => [Ordner der Quelle, Name, mehrfach wählbar, Gruppe] – Reihenfolge = Reihenfolge auf der Seite */
const PCT_KATS = [
    'cpu'      => ['CPU', 'Prozessor', false, 'kern'],
    'mb'       => ['Motherboard', 'Mainboard', false, 'kern'],
    'ram'      => ['RAM', 'Arbeitsspeicher', true, 'kern'],
    'gpu'      => ['GPU', 'Grafikkarte', false, 'kern'],
    'ssd'      => ['Storage', 'Speicher', true, 'kern'],
    'psu'      => ['PSU', 'Netzteil', false, 'kern'],
    'case'     => ['PCCase', 'Gehäuse', false, 'kern'],
    'cooler'   => ['CPUCooler', 'CPU-Kühler', false, 'kern'],
    'fan'      => ['CaseFan', 'Gehäuselüfter', true, 'kern'],
    'paste'    => ['ThermalCompound', 'Wärmeleitpaste', false, 'extra'],
    'sound'    => ['SoundCard', 'Soundkarte', false, 'extra'],
    'net'      => ['NetworkCard', 'Netzwerkkarte', false, 'extra'],
    'monitor'  => ['Monitor', 'Monitor', true, 'platz'],
    'keyboard' => ['Keyboard', 'Tastatur', false, 'platz'],
    'mouse'    => ['Mouse', 'Maus', false, 'platz'],
    'pad'      => ['Mousepad', 'Mauspad', false, 'platz'],
    'headset'  => ['Headphones', 'Headset', false, 'platz'],
    'mic'      => ['Microphone', 'Mikrofon', false, 'platz'],
    'speaker'  => ['Speaker', 'Lautsprecher', false, 'platz'],
    'webcam'   => ['Webcam', 'Webcam', false, 'platz'],
    'chair'    => ['Chair', 'Stuhl', false, 'platz'],
    'desk'     => ['Desk', 'Tisch', false, 'platz'],
    'light'    => ['Lighting', 'Beleuchtung', true, 'platz'],
    'acc'      => ['Accessory', 'Zubehör', true, 'platz'],
];
