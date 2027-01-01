<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Startseite (index.php): Daten der Dienst-Karten und Bild-Plätze.
 *
 * Wir sind eine Community und betreiben freie Software – die Karten nennen deshalb zu jedem Dienst das Open-Source-Projekt dahinter
 * (Name, Lizenz, Link). Lizenzen stehen auch in docs/third-party.md; Pelican-Panel: composer.json „AGPL-3.0-only“, Wings: MIT.
 * Live-Link nur, wenn der Dienst eingerichtet ist (sitenav_service_urls(): OIDC-App des Dienstes vorhanden) bzw. die eigene Seite für Gäste offen ist;
 * sonst steht „bald“ dort. Kein 18+-Dienst (Darkroom u. a.) – die Startseite kennt ihn nicht.
 *
 * Bilder: je Dienst ein fester Platz. Reihenfolge: hochgeladenes Bild (Zentrale → Seiten → „Startseite: Bilder der Dienste“, Recht pages.manage)
 * → mitgeliefertes Bild assets/img/landing/dienst-<Schlüssel>.webp → Platzhalter (Symbol + Dienstfarbe).
 * Hochladen: gm_img_store() aus inc/modules/gnmedia.php (nur PNG/JPEG/WebP, mit GD neu kodiert, Metadaten weg, Auslieferung über media.php).
 */
require_once __DIR__ . '/gnmedia.php';
require_once __DIR__ . '/../core/brand.php';

/** Dienste: Schlüssel => [Name, Symbol, Farbe (nur Platzhalter), Satz, Projekt, Lizenz, Projekt-Adresse, Quelle]
 *  Quelle: 'svc:<Schlüssel>' = Adresse aus sitenav_service_urls(); 'page:<Datei>' = eigene Seite der Webseite */
const LANDING_SERVICES = [
    'social' => ['GhostSocials', '🐘', '#6364ff', 'Kurze Beiträge, Bilder und Antworten im Fediverse – mit Leuten von hier und aus der ganzen Welt.', 'Mastodon', 'AGPL-3.0', 'https://joinmastodon.org', 'svc:social'],
    'pixel'  => ['GhostPictures', '📸', '#2bb3a3', 'Fotos und Kunst zeigen, folgen und kommentieren – ohne Algorithmus, der dir etwas vorschreibt.', 'Pixelfed', 'AGPL-3.0', 'https://pixelfed.org', 'svc:pixel'],
    'chat'   => ['GhostChat', '💬', '#38d5e6', 'Gruppen und Direktnachrichten, Ende-zu-Ende-verschlüsselt. Unser Treffpunkt zum Quatschen und Helfen.', 'Matrix (Synapse)', 'AGPL-3.0', 'https://matrix.org', 'svc:chat'],
    'cloud'  => ['GhostCloud', '☁️', '#4a90d9', 'Dateien, Kalender und Kontakte auf unserem Server – zum Teilen und zum Mitnehmen aufs Handy.', 'Nextcloud', 'AGPL-3.0-or-later', 'https://nextcloud.com', 'svc:cloud'],
    'docs'   => ['GhostPad', '📝', '#788c5d', 'Texte, Tabellen und Notizen gemeinsam schreiben – verschlüsselt, schon im Browser.', 'CryptPad', 'AGPL-3.0-or-later', 'https://cryptpad.org', 'svc:docs'],
    'panel'  => ['GhostServers', '🎮', '#d97757', 'Gameserver für die Community: starten, stoppen und einstellen im Browser. Auf Antrag.', 'Pelican Panel', 'AGPL-3.0', 'https://pelican.dev', 'svc:panel'],
    'upload' => ['GhostDrop', '📤', '#f3c262', 'Bilder hochladen und teilen: Direktlink, BBCode oder Markdown. Nur mit Link sichtbar, mit Ablaufdatum.', 'eigener Code', 'AGPL-3.0', 'https://github.com/ghostnode-labs', 'page:upload.php'],
    'search' => ['GhostSearch', '🔎', '#8fb8ff', 'Ein Suchfeld, du wählst die Suchmaschine – dein Begriff wird nur kurz geprüft und nicht gespeichert.', 'eigener Code', 'AGPL-3.0', 'https://github.com/ghostnode-labs', 'page:ghostsearch.php'],
    'translate' => ['GhostTranslate', '🌍', '#3fb6a8', 'Texte übersetzen, ohne Verlauf und nur auf Knopfdruck. Für Mitglieder.', 'eigener Code', 'AGPL-3.0', 'https://github.com/ghostnode-labs', 'page:uebersetzer.php'],
    'live'      => ['GhostLive', '📺', '#e0566f', 'Unser Livestream: zuschauen ohne Konto, ohne Aufzeichnung, nur jugendfrei.', 'Owncast', 'MIT', 'https://owncast.online', 'page:live.php'],
    'gamehub' => ['GhostGames', '🕹️', '#8b95ff', 'Spiele finden, Neuerscheinungen, News und Gratis-Spiele – Daten aus Wikidata.', 'Wikidata (CC0)', 'CC0-1.0', 'https://www.wikidata.org', 'page:gamehub.php'],
];
/** „Die Bedeutung von GhostNode“ (Wortlaut der Besitzerin, 2026-12-13): [Symbol, Wort, Satz] – Startseite und Hilfe */
const GN_MEANING_TITLE = 'Die Bedeutung von GhostNode';
const GN_MEANING = [
    ['👻', 'Ghost', 'Ghost steht für Privatsphäre, digitale Selbstbestimmung und Unabhängigkeit von großen Technologiekonzernen.'],
    ['🔗', 'Node', 'Node steht für Vernetzung, dezentrale Infrastruktur und eigenständige digitale Knotenpunkte.'],
    ['🧪', 'Labs', 'Labs steht für Entwicklung, Forschung, Open Source und Innovation.'],
];
/** Weitere Bild-Plätze: die Karten im Abschnitt „Unsere Apps“ (Schlüssel => [Name, Symbol]) */
const LANDING_APP_SLOTS = ['app-vrc' => ['VRC Nexus', '🥽'], 'app-d2' => ['D2 Nexus', '💠'], 'app-bot' => ['GhostBot', '🤖'], 'app-all' => ['Alle Downloads', '⬇️']];
/** Name eines Bild-Platzes ('' wenn unbekannt) */
function landing_slot_name(string $k): string { return LANDING_SERVICES[$k][0] ?? (LANDING_APP_SLOTS[$k][0] ?? ''); }

/** Projekt-Zeile je Dienst: Wer nicht „eigener Code“ ist, kommt aus der Open-Source-Welt */
function landing_service_own(array $s): bool { return $s[4] === 'eigener Code'; }

/** Einstellung mit der Bild-ID je Dienst */
function landing_shot_key(string $k): string { return 'landing_shot_' . $k; }
function landing_shot_id(string $k): string {
    $id = setting(landing_shot_key($k), '');
    return gm_img_id_ok($id) ? $id : '';
}

/** Eigenes Bild des Dienstes in der Datei? (mitgeliefert) */
function landing_static_shot(string $k): string {
    $f = 'assets/img/landing/dienst-' . $k . '.webp';
    return is_file(APP_ROOT . '/' . $f) ? $f : '';
}

/**
 * Bild-Platz als HTML: hochgeladen → mitgeliefert → Platzhalter. Immer mit Breite/Höhe (kein Springen), lazy, deutscher Alternativtext.
 * $alt nennt, was zu sehen ist. Platzhalter ist für Screenreader unsichtbar (aria-hidden), der Kartentitel steht daneben.
 */
function landing_shot_html(string $k, string $alt, string $icon, string $color): string {
    $id = landing_shot_id($k);
    if ($id !== '') { $t = gm_img_tag($id, $alt, 'ld-shot-img'); if ($t !== '') return '<div class="ld-shot">' . $t . '</div>'; }
    $f = landing_static_shot($k);
    if ($f !== '') return '<div class="ld-shot">' . img_pic($f, $alt, 'lazy', 'class="ld-shot-img"') . '</div>';
    return '<div class="ld-shot ld-shot-ph" style="--svc:' . e($color) . '" aria-hidden="true"><span>' . ($k === 'social' ? gn_wolf_img(96) : gn_icon_html($icon, $k === 'upload' ? 'upload.php' : ($k === 'translate' ? 'uebersetzer.php' : ($k === 'live' ? 'live.php' : ($k === 'search' ? 'ghostsearch.php' : ($k === 'gamehub' ? 'gamehub.php' : (LANDING_SERVICES[$k][0] ?? (LANDING_APP_SLOTS[$k][0] ?? $k)))))), 96)) . '</span></div>';
}

/**
 * Dienste für die Anzeige: [Schlüssel, Name, Symbol, Farbe, Satz, Projekt, Lizenz, Projekt-Adresse, live (Adresse oder ''), lock (nur mit Konto: Link führt zur Anmeldung)]
 * $urls = sitenav_service_urls(); $pages = Seitenregister (Slug => Zeile mit 'ok' und 'href'); $hidden = page_guest_hidden_hrefs() für Gäste.
 */
function landing_services(array $urls, array $pages, array $hidden = []): array {
    $out = [];
    foreach (LANDING_SERVICES as $key => [$name, $icon, $color, $sentence, $proj, $lic, $purl, $src]) {
        if ($key === 'live') { require_once __DIR__ . '/ghostlive.php'; if (!glive_installed()) continue; }   // nur, wenn der Dienst eingerichtet ist
        $live = '';
        if (str_starts_with($src, 'svc:')) $live = (string)($urls[substr($src, 4)] ?? '');
        $lock = false;
        if (str_starts_with($src, 'page:') && isset($hidden[substr($src, 5)])) continue;   // für Gäste unsichtbar: keine Karte (auch kein „Bald“)
        if (str_starts_with($src, 'page:')) { $p = $pages[substr($src, 5)] ?? null; if ($p) { $live = (string)$p['href']; $lock = empty($p['ok']); } }   // nur mit Konto: Link zur Anmeldung
        $out[] = ['key' => $key, 'name' => $name, 'icon' => $icon, 'color' => $color, 'text' => $sentence, 'project' => $proj, 'license' => $lic, 'purl' => $purl, 'live' => $live, 'lock' => $lock];
    }
    return $out;
}

/** Zentrale: Bild eines Dienstes ersetzen ($file = Eintrag aus $_FILES) oder entfernen ($file leer). Wirft InvalidArgumentException. */
function landing_shot_save(int $uid, string $key, $file, bool $remove = false): string {
    $name = landing_slot_name($key);
    if ($name === '') throw new InvalidArgumentException('Unbekannter Dienst.');
    $old = landing_shot_id($key);
    if ($remove) {
        if ($old !== '') { set_setting(landing_shot_key($key), ''); gm_img_delete($old); }
        return 'Bild von „' . $name . '“ entfernt – es erscheint wieder der Platzhalter.';
    }
    $id = gm_img_store($uid, $file);
    if ($id === '') throw new InvalidArgumentException('Bitte ein Bild wählen (PNG, JPEG oder WebP).');
    set_setting(landing_shot_key($key), $id);
    if ($old !== '' && $old !== $id) gm_img_delete($old);
    return 'Bild von „' . $name . '“ gespeichert.';
}
