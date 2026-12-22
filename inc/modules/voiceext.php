<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostVoice V5: „Code für Mumble-Programm“ – ein Einmal-Code (gnv1, Zusatzgruppe gn_ext, 300 s) für ein gewöhnliches Mumble-Programm.
 *
 * Wer: Voice-Einstellung foreign_clients – „members“: Recht community.use, „admin“ (ausgeliefert): voice.admin, „none“: niemand.
 * „Ansicht als Rolle“ nie. Dazu dieselben Prüfungen wie beim Browser-Sprachraum (voiceweb.php vw_gate) und in vo_issue (Sprach-Sperre).
 * Ein solcher Code trägt NIE gn_v18 (auch nicht für Admins/Besitzerin): in fremden Programmen fehlt der Notschalter. Der Dienst
 * (server/mumble-auth) erkennt die Sitzung an gn_ext, nicht an der (fälschbaren) Programm-Kennung, und trennt sie, sobald der Abgleich
 * „ext_off“ (Not-Aus, Wartung, Regel) oder für das Konto „ext“: false meldet (vo_sync_export).
 * Der Code steht nur in der Antwort (no-store) – nie im Protokoll, in einer Seite oder in einer Adresse der Webseite.
 */
require_once __DIR__ . '/voiceweb.php';

const VX_RATE = 3;           // Codes je Konto und Minute (zusätzlich zur allgemeinen Grenze in vo_issue)

function vx_policy(): string { $p = vo_setting('foreign_clients'); return $p === 'none' || $p === 'members' ? $p : 'admin'; }
/** Alle per Code verbundenen fremden Programme sofort trennen und keine neuen annehmen (server.ext_off im Abgleich) */
function vx_off(): bool { return vx_policy() === 'none' || !vo_on('enabled') || vw_panic() || vw_maintenance(); }
function vx_perm(): string { return vx_policy() === 'members' ? 'community.use' : 'voice.admin'; }

/** Grund, warum dieses Konto gerade keinen Code bekommt ('' = bekommt einen). $laufend: siehe vw_gate() */
function vx_blocked(?array $user, bool $laufend = false): string {
    if (vx_policy() === 'none') return 'Andere Mumble-Programme sind ausgeschaltet.';
    if (!empty($user['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if (($why = vw_gate($user, vx_perm(), $laufend)) !== '') return $why;
    // Wartung: der Dienst trennt dann alle Code-Sitzungen – also auch keinen ausgeben, der sofort wieder hinausflöge
    return vw_maintenance() ? 'Wartung – der Sprachraum ist gerade geschlossen.' : '';
}

/** Soll die Karte überhaupt in die Seite? (Recht und Regel; Sperren erklärt erst der Klick) */
function vx_visible(?array $user): bool {
    if (!$user || empty($user['id']) || !empty($user['preview']) || vx_policy() === 'none' || !vo_on('enabled')) return false;
    return vo_host() !== '' && vo_secret('auth') !== '' && in_array(vx_perm(), (array)($user['permissions'] ?? []), true);
}

/** → {host, port, username, password, expires, ttl, now} */
function vx_issue(array $user): array {
    vo_schema();
    if (($why = vx_blocked($user)) !== '') throw new VoError($why, 403);
    $uid = (int)$user['id'];
    if (nw_rate_over('voice_ext|' . $uid, VX_RATE)) { vo_audit($uid, 'ext_rate', 'Zu viele Code-Anfragen'); throw new VoError('Zu viele Codes – bitte eine Minute warten.', 429); }
    $v = vo_issue($user, ['ext' => true]);
    return ['host' => $v['host'], 'port' => $v['port'], 'username' => $v['username'], 'password' => $v['password'], 'expires' => $v['expires'], 'ttl' => $v['ttl'], 'now' => time()];
}
