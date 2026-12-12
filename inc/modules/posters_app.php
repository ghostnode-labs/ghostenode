<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.9 Poster-Verwaltung für die App (client.php: poster_*): die App listet die Poster des Kontos, bearbeitet Einstellungen und Bilder
 * und setzt den Zeitplan. Alles läuft über inc/modules/posters.php im Namen des Kontos, dem das Geräte-Token gehört (ps_act_as) –
 * dort gelten unverändert Besitz, Freigaben je Slot/Bild, Gruppen und die Rollenrechte posters.*; die App bekommt nie mehr als die Webseite.
 * Bewusst nicht dabei: neue Poster anlegen, Poster/Bilder löschen, Freigaben ändern, Bilder hochladen (große Dateien) – das bleibt auf der Webseite.
 */
require_once __DIR__ . '/posters.php';

/** Felder, die die App an einem Slot ändern darf (der Rest – Adresse, Sichtbarkeit, Größe, Token – bleibt auf der Webseite) */
const PSA_SLOT_KEYS = ['title', 'note', 'enabled', 'mode', 'interval_min'];
const PSA_IMAGE_KEYS = ['title', 'enabled', 'start_at', 'end_at'];

function psa_slot_row(array $s, array $user): array {
    $o = ps_slot_public($s, $user);
    return ['id' => $o['id'], 'slug' => $o['slug'], 'title' => $o['title'], 'folder' => $o['folder'], 'note' => $o['note'], 'enabled' => $o['enabled'], 'mode' => $o['mode'],
            'interval_min' => $o['interval_min'], 'active_image' => $o['active_image'], 'current' => $o['current'], 'url' => $o['url'], 'level' => $o['level'], 'own' => (bool)$o['own'],
            'hits' => $o['hits'], 'updated' => $o['updated']];
}
/** Liste der Poster: scope „mine“ (eigene und solche mit Hochladen-/Bearbeiten-Recht) oder „all“ (alles, was das Konto sehen darf) */
function psa_list(array $user, string $scope = 'mine'): array {
    return ps_act_as($user, function () use ($user, $scope) {
        $out = [];
        foreach (ps_db()->query('SELECT * FROM slots ORDER BY folder, sort, id')->fetchAll() as $s) {
            if (!ps_can($s, 'view', $user)) continue;
            $row = psa_slot_row($s, $user);
            if ($scope !== 'all' && !$row['own'] && PS_LEVELS[$row['level']] < PS_LEVELS['upload']) continue;
            $out[] = $row;
        }
        return $out;
    });
}
function psa_get(array $user, int $id): array {
    return ps_act_as($user, function () use ($user, $id) {
        $s = ps_need_slot($id, 'view');
        $images = array_map(fn($i) => array_intersect_key($i, array_flip(['id', 'title', 'w', 'h', 'enabled', 'start_at', 'end_at', 'live_now', 'level', 'created'])), ps_images_visible($s));
        return ['slot' => psa_slot_row($s, $user), 'images' => $images];
    });
}
function psa_slot_save(array $user, int $id, array $in): array {
    return ps_act_as($user, function () use ($user, $id, $in) {
        $clean = array_intersect_key($in, array_flip(PSA_SLOT_KEYS));
        if (isset($clean['enabled'])) $clean['enabled'] = !empty($clean['enabled']) && $clean['enabled'] !== '0' ? '1' : '0';
        foreach (['title', 'note', 'mode'] as $k) if (isset($clean[$k]) && !is_string($clean[$k])) unset($clean[$k]);
        $s = ps_slot_save($id, $clean);
        return psa_slot_row($s, $user);
    });
}
function psa_image_save(array $user, int $id, array $in): array {
    return ps_act_as($user, function () use ($id, $in) {
        $clean = array_intersect_key($in, array_flip(PSA_IMAGE_KEYS));
        if (isset($clean['enabled'])) $clean['enabled'] = !empty($clean['enabled']) && $clean['enabled'] !== '0' ? '1' : '0';
        foreach (['title', 'start_at', 'end_at'] as $k) if (isset($clean[$k]) && !is_string($clean[$k])) unset($clean[$k]);
        $i = ps_image_save($id, $clean);
        return ['id' => (int)$i['id'], 'title' => $i['title'], 'enabled' => (int)$i['enabled'], 'start_at' => (int)$i['start_at'], 'end_at' => (int)$i['end_at']];
    });
}
/** Zeitplan: Bild $img des Slots von $start bis $end zeigen (leer = offen); $set_mode schaltet den Slot auf „Nach Zeitplan“ (braucht Bearbeiten) */
function psa_plan(array $user, int $slot, int $img, string $start, string $end, bool $set_mode): array {
    return ps_act_as($user, function () use ($slot, $img, $start, $end, $set_mode) {
        $i = ps_plan($slot, $img, $start, $end, $set_mode);
        return ['id' => (int)$i['id'], 'start_at' => (int)$i['start_at'], 'end_at' => (int)$i['end_at'], 'mode' => (string)ps_slot($slot)['mode']];
    });
}
function psa_activate(array $user, int $slot, int $img): void {
    ps_act_as($user, fn() => ps_activate($slot, $img));
}
