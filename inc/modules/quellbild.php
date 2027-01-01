<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Bilder der Medien-Quellen (Besitzerin 2026-12-23): jede Quelle hat ein eigenes Motiv (assets/img/pages/q-*.svg, Generator
 * tools/build-page-icons.php). Die Motivnamen beschreiben nur die Form; welche Quelle welches Bild nutzt, steht NUR hier auf dem Server.
 * Die Adresse bekommt nur, wer die Quelle selbst bekommt (Quellen-Listen hinter ihren Toren).
 */
require_once __DIR__ . '/../core/pageicons.php';

/** Quellen-Kennung → Bildname. „eigen“: eigene Dateien (medien_box.php). */
const QUELLBILD_MOTIVE = [
    'e621' => 'q-pfote', 'e926' => 'q-wappen', 'danbooru' => 'q-pinsel', 'gelbooru' => 'q-stapel', 'rule34' => 'q-raster', 'yandere' => 'q-bluete',
    'konachan' => 'q-mondnacht', 'konachannet' => 'q-berge', 'waifuim' => 'q-zufall', 'waifupics' => 'q-herz', 'iwara' => 'q-note', 'reddit' => 'q-blasen',
    'redgifs' => 'q-schleife', 'x' => 'q-raute', 'pixiv' => 'q-palette', 'bluesky' => 'q-drachen', 'strip' => 'q-abzug', 'youtube' => 'q-bildschirm', 'twitch' => 'q-sender',
    'eigen' => 'q-speicherbox', 'tg' => 'q-papierflug',
];

/** Bildname einer Quelle; unbekannte Quellen bekommen das allgemeine Medien-Bild */
function quellbild_name(string $source): string { return QUELLBILD_MOTIVE[$source] ?? 'medien'; }
/** Adresse (für Auswahlfeld und Skripte) */
function quellbild_url(string $source): string { return gn_img_url(quellbild_name($source)); }
/** <img> als Schmuck neben dem Namen der Quelle */
function quellbild(string $source, int $px = 22): string { return gn_img(quellbild_name($source), $px); }
