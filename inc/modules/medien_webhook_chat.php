<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks: Adapter „GhostChat-Raum“ (eigene Umsetzung). Derselbe Weg wie die Ankündigungen (inc/modules/chatann.php): Die Webseite
 * hat kein Matrix-Token. Sie legt Auftrag + Bilddateien in eine Ablage; der Root-Dienst (server/module/72-matrixank.sh, jede Minute) prüft Raum
 * und Inhalt ein zweites Mal, lädt die Bilder auf den eigenen Homeserver und sendet sie als Systemkonto. Er nimmt nur normale Räume: nie 🔞,
 * nie verschlüsselt, nie mit Brücke. Darum ausschließlich SFW und – weil als Systemkonto gepostet wird – nur für die Besitzerin.
 *
 * Ablage je Auftrag: <Zeit>-<Kennung>.json (zuletzt, atomar) + <Kennung>-<n>.bin. Der Root-Dienst benennt .json in .work um (ab da nicht mehr
 * zurückholbar) und antwortet mit .res. Solange die .json noch da ist, nimmt die Webseite den Auftrag zurück (Entzug, Not-Aus, Abbrechen):
 * gelingt das Löschen, wurde sicher nichts gesendet.
 */
require_once __DIR__ . '/chatann.php';

const MWH_CHAT_BIS = 900;        // so lange darf ein abgelegter Auftrag auf den Server warten
const MWH_CHAT_OFFEN = 20;       // höchstens so viele offene Aufträge

function mwh_chat_dir(): string { return defined('MWH_CHAT_SPOOL') ? (string)MWH_CHAT_SPOOL : '/var/lib/ghostnode/medien-spool'; }
function mwh_chat_ref_ok(string $ref): bool { return (bool)preg_match('/^\d{14}-[0-9a-f]{24}$/D', $ref); }
/** Auftrag zurücknehmen → true = der Server hatte ihn noch nicht (sicher nichts gesendet) */
function mwh_chat_zurueck(string $ref): bool {
    if (!mwh_chat_ref_ok($ref) || !@unlink(mwh_chat_dir() . '/' . $ref . '.json')) return false;
    mwh_chat_weg($ref);
    return true;
}
/** alle Dateien eines Auftrags löschen */
function mwh_chat_weg(string $ref): void {
    if (!mwh_chat_ref_ok($ref)) return;
    $d = mwh_chat_dir(); $id = substr($ref, 15);
    foreach (['.res', '.work', '.json'] as $x) @unlink($d . '/' . $ref . $x);
    for ($i = 0; $i < 10; $i++) @unlink($d . '/' . $id . '-' . $i . '.bin');
}
/**
 * Stand eines abgelegten Auftrags → ['st' => 'wartet'|'fertig'|'liegt'|'unklar', 'bilder' => [...]]. 'liegt': nie abgeholt und zurückgenommen.
 * $seit = Zeitpunkt der Ablage.
 */
function mwh_chat_stand(string $ref, int $seit): array {
    if (!mwh_chat_ref_ok($ref)) return ['st' => 'unklar', 'bilder' => []];
    $f = mwh_chat_dir() . '/' . $ref;
    for ($lauf = 0; $lauf < 2; $lauf++) {   // zweimal: der Server kann zwischen den Blicken fertig geworden sein
        clearstatcache();
        if (is_file($f . '.res') && !is_link($f . '.res')) {
            $j = json_decode((string)@file_get_contents($f . '.res', false, null, 0, 8192), true);
            return is_array($j) && is_array($j['bilder'] ?? null) ? ['st' => 'fertig', 'bilder' => array_values($j['bilder'])] : ['st' => 'unklar', 'bilder' => []];
        }
        if (is_file($f . '.json')) {
            if (mwh_now() - $seit < MWH_CHAT_BIS) return ['st' => 'wartet', 'bilder' => []];
            if (mwh_chat_zurueck($ref)) return ['st' => 'liegt', 'bilder' => []];
            continue;
        }
        if (is_file($f . '.work')) return ['st' => mwh_now() - $seit < MWH_CHAT_BIS ? 'wartet' : 'unklar', 'bilder' => []];
    }
    return ['st' => 'unklar', 'bilder' => []];
}

final class MwhChat implements MwhZiel {
    public function art(): string { return 'chat'; }
    public function name(): string { return 'GhostChat'; }

    public function eingabe(array $in, ?array $alt): ?array {
        $room = trim((string)($in['raum'] ?? ''));
        if ($room === '' || ($alt !== null && $alt['raum'] === $room)) return null;
        if (!ca_room_ok($room)) throw new NsfwError('Dieser Raum ist nicht wählbar (nur normale, unverschlüsselte GhostChat-Räume).');
        return ['art' => 'chat', 'raum' => $room];
    }
    public function laden(string $plain): ?array { return ch18_room_id_ok_safe($plain) ? ['art' => 'chat', 'raum' => $plain] : null; }
    public function speichern(array $z): string { return $z['raum']; }
    public static function kennung(array $z): string { return $z['raum']; }
    public function info(array $z): array {
        $name = ca_rooms_info()['rooms'][$z['raum']] ?? '';
        return ['st' => $name !== '' ? 'ok' : 'unklar', 'channel' => '', 'guild' => '', 'maske' => $name];
    }
    public function grenzen(): array { return ['text' => 1500, 'spoiler' => false, 'takte' => [[10, 5], [60, 10]]]; }
    public function passt(array $files, array $file): bool { return true; }

    public function nachricht(string $text, array $quellen, string $absender, bool $spoiler, array &$files): array {
        return ['text' => mwh_mit_quellen($text, $quellen, 1900)];
    }

    public function send(array $z, array $payload, array $files): array {
        $why = ca_paused_reason();
        if ($why !== '') return mwh_erg('nicht', 'GhostChat ist gerade nicht verfügbar.');
        if (!ca_room_ok($z['raum'])) return mwh_erg('fehler', 'Der Raum ist gerade nicht wählbar – nicht gesendet.');
        $text = (string)($payload['text'] ?? '');
        if ($text !== '' && ca_text_adult($text)) return mwh_erg('fehler', 'Der Text ist für GhostChat nicht zulässig.');
        $d = mwh_chat_dir();
        if (!@is_dir($d) || @is_link($d) || !@is_writable($d) || count(glob($d . '/*.json') ?: []) >= MWH_CHAT_OFFEN)
            return mwh_erg('nicht', 'Die Ablage für GhostChat ist gerade nicht bereit (Server: ghostnode update).');
        $id = bin2hex(random_bytes(12));
        $ref = gmdate('YmdHis', mwh_now()) . '-' . $id;
        $bilder = [];
        $ok = true;
        foreach (array_values($files) as $i => $f) {
            $name = $id . '-' . $i . '.bin';
            $ok = $ok && @file_put_contents($d . '/' . $name, $f['data']) === strlen($f['data']) && @chmod($d . '/' . $name, 0640);
            $g = @getimagesizefromstring($f['data']);
            $bilder[] = ['datei' => $name, 'typ' => $f['mime'], 'name' => substr((string)preg_replace('/[^A-Za-z0-9_.-]/', '_', $f['name']), -80), 'groesse' => strlen($f['data']), 'w' => (int)($g[0] ?? 0), 'h' => (int)($g[1] ?? 0)];
        }
        $doc = json_encode(['v' => 1, 'id' => $id, 'raum' => $z['raum'], 'text' => $text, 'bilder' => $bilder, 'bis' => mwh_now() + MWH_CHAT_BIS], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp = $d . '/.' . $id . '.part';
        if (!$ok || $doc === false || @file_put_contents($tmp, $doc) !== strlen($doc) || !@chmod($tmp, 0640) || !@rename($tmp, $d . '/' . $ref . '.json')) {
            @unlink($tmp); mwh_chat_weg($ref);
            return mwh_erg('nicht', 'Die Ablage für GhostChat ist gerade nicht bereit.');
        }
        return mwh_erg('abgegeben') + ['ref' => $ref];
    }

    public function test(array $z, string $absender): array { return $this->send($z, ['text' => 'Testnachricht von GhostMedia.'], []); }
}
