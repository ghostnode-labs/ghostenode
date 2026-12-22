<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: verschlüsselte Foto-Alben im Browser – community.php POST act=album_<sub> (inc/modules/gchooks.php). Die Regeln stehen allein in
 * inc/modules/albums.php (al_action); App und Web lesen und schreiben dieselben Daten. Hier nur, was der Web-Weg zusätzlich braucht:
 * Wer fragt, kommt aus der Sitzung (gid_who: nie Moderation, nie 18+), „Ansicht als Rolle“ darf nur lesen, der Chiffretext kommt als Datei-Feld
 * „ct“ statt Base64. Binärantworten (get, report_image) gibt community.php als Anhang ohne Zwischenspeicher aus.
 * Aktionen: list · targets · create {name, kind, club, event, members[], mv} · members {album} · invite/remove {album, vrc_id} · accept/decline/leave/delete
 *   {album} · upgrade {album, confirm} · put {album, pid, kid, epoch, dev, meta(b64), Datei ct} · photos {album, before} · photo/get/photo_delete {album,
 *   photo} · report {album, photo, plain(b64)|unverified, ts, rsig, ik_sig, reason, category} · reports {album} · report_image {id} · report_resolve {id, do}
 */
require_once __DIR__ . '/albums.php';
require_once __DIR__ . '/ghostid.php';

/** nur lesen; alles andere (auch Meldungen und das gemeldete Bild = Moderation) nie in „Ansicht als Rolle“ */
const GCA_READ = ['list', 'targets', 'members', 'photos', 'photo', 'get'];
const GCA_WRITE = ['reports', 'report_image', 'create', 'invite', 'accept', 'decline', 'remove', 'leave', 'delete', 'upgrade', 'put', 'photo_delete', 'report', 'report_resolve'];

function gca_action(array $who, string $sub, array $in, array $user): array {
    $write = in_array($sub, GCA_WRITE, true);
    if (!$write && !in_array($sub, GCA_READ, true)) throw new GidError('Unbekannte Aktion.');
    if ($write) gch_need_real($user);
    // Formularfelder sind Text; Listen (members) kommen als JSON, alles andere Verschachtelte wird übergangen
    $data = array_filter($in, 'is_scalar');
    if ($sub === 'create') {
        $m = $in['members'] ?? [];
        $data['members'] = is_array($m) ? $m : (json_decode((string)$m, true) ?: []);
        if (!is_array($data['members'])) $data['members'] = [];
    }
    if ($sub === 'invite') nc_can_post($who);
    if ($sub === 'put') {
        unset($data['ct']);
        return al_put($who, (int)($data['album'] ?? 0), $data, gch_upload($in, 'ct', al_set('album_max_mb') * 1048576));
    }
    return al_action($who, $sub, $data);
}

/** Aufgabe „gccare“: Fristen der Beweisbilder und Meldungen (al_cleanup läuft sonst nur beim Benutzen mit) */
function gca_care(): int { return al_cleanup(); }
