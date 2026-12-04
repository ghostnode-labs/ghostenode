<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6: Signatur-Prüfliste „VRC-Nexus-<Version>-signaturen.json“ (Format v2) – eigene Prüfung mit libsodium.
 *
 * Eine Liste für alle Dateien eines Releases statt einer .sig je Datei. Signiert wird dieser Text (UTF-8, Zeilen mit „\n“, ohne Schluss-Zeilenumbruch):
 *   ghostnode-update-list-v2 · app · version · signed_at · Anzahl der Dateien · je Datei „Name\tGröße\tsha256“, nach Name (Bytereihenfolge) sortiert.
 * Schlüssel: derselbe Update-Schlüssel wie bei den .sig-Dateien (SPKI/DER, Base64; die letzten 32 Byte sind der rohe Ed25519-Schlüssel).
 * Eine ungültige Liste markiert nie etwas als signiert (sigl_verify() gibt dann null zurück).
 */
require_once APP_ROOT . '/inc/core/common.php';

const SIGL_PUBKEY = 'MCowBQYDK2VwAyEAZz6/mQzDyA8cGmgXO0PpdjxWTB4nDPNaZhIj3gUsu9A=';   // = UPDATE_PUBKEY der App = FD_UPD_PUBKEY in server/ghostnode-root.sh
const SIGL_MAX_BYTES = 65536;
const SIGL_NAME_RX = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D';
const SIGL_TTL = 21600;

/** SPKI/DER (Base64) → roher 32-Byte-Schlüssel oder null */
function sigl_raw_key(string $spkiB64): ?string {
    $der = base64_decode($spkiB64, true);
    if ($der === false || strlen($der) !== 44 || substr($der, 0, 12) !== hex2bin('302a300506032b6570032100')) return null;
    return substr($der, -32);
}

/** Datei „-signaturen.json“? (nur Name, ohne Pfad) */
function sigl_is_list_name(string $n): bool { return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}-signaturen\.json$/D', $n); }

/** Der signierte Text zu einer (bereits formgeprüften) Liste */
function sigl_message(array $l): string {
    $names = array_map('strval', array_keys($l['files']));
    sort($names, SORT_STRING);   // Bytereihenfolge
    $lines = ['ghostnode-update-list-v2', $l['app'], $l['version'], $l['signed_at'], (string)count($names)];
    foreach ($names as $n) $lines[] = $n . "\t" . $l['files'][$n]['size'] . "\t" . $l['files'][$n]['sha256'];
    return implode("\n", $lines);
}

/**
 * Liste prüfen. Rückgabe: ['app','version','signed_at','files'=>[name=>['size','sha256']]] oder null (zu groß, kaputt, falsche Form, falsche Signatur,
 * falsche App/Version, wenn $app/$version angegeben sind).
 */
function sigl_verify(string $json, ?string $pubB64 = null, ?string $app = null, ?string $version = null): ?array {
    if ($json === '' || strlen($json) > SIGL_MAX_BYTES || !function_exists('sodium_crypto_sign_verify_detached')) return null;
    $key = sigl_raw_key($pubB64 ?? SIGL_PUBKEY);
    if ($key === null) return null;
    $l = json_decode($json, true, 8);
    if (!is_array($l) || ($l['v'] ?? null) !== 2 || ($l['alg'] ?? null) !== 'ed25519' || !is_string($l['sig'] ?? null)
        || !is_string($l['app'] ?? null) || !is_string($l['version'] ?? null) || !is_string($l['signed_at'] ?? null) || !is_array($l['files'] ?? null)) return null;
    if (!preg_match('/^[a-z0-9-]{1,40}$/D', $l['app']) || !preg_match('/^\d{1,6}\.\d{1,6}\.\d{1,6}$/D', $l['version'])
        || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $l['signed_at'])) return null;
    if (($app !== null && $l['app'] !== $app) || ($version !== null && $l['version'] !== $version)) return null;
    if (count($l['files']) > 500) return null;
    $files = [];
    foreach ($l['files'] as $n => $f) {
        $n = (string)$n;
        if (!preg_match(SIGL_NAME_RX, $n) || !is_array($f) || !is_int($f['size'] ?? null) || $f['size'] < 0 || !is_string($f['sha256'] ?? null)
            || !preg_match('/^[0-9a-f]{64}$/D', $f['sha256'])) return null;
        $files[$n] = ['size' => $f['size'], 'sha256' => $f['sha256']];
    }
    $sig = base64_decode($l['sig'], true);
    if ($sig === false || strlen($sig) !== 64) return null;
    $l['files'] = $files;
    try { if (!sodium_crypto_sign_verify_detached($sig, sigl_message($l), $key)) return null; } catch (Throwable $e) { return null; }
    return ['app' => $l['app'], 'version' => $l['version'], 'signed_at' => $l['signed_at'], 'files' => $files];
}

/** Ist diese Datei (Name + Größe, falls GitHub eine SHA-256 liefert auch diese) in der geprüften Liste? */
function sigl_covers(?array $list, array $asset): bool {
    $f = $list['files'][$asset['name']] ?? null;
    if (!$f || (int)($asset['size'] ?? 0) !== $f['size']) return false;
    $sha = (string)($asset['sha256'] ?? '');
    return $sha === '' || $sha === $f['sha256'];
}

/**
 * Prüfliste eines Release holen (nur https://github.com/…, ≤ 64 KiB), prüfen, 6 h zwischenspeichern (nur gültige Listen).
 * $assets = Assets des Release (rel_parse), $version = Release-Version. $fetch(url) → [code, body] für Tests. Rückgabe: [Liste|null, URL der Datei|''].
 */
function sigl_for_release(array $assets, string $version, ?callable $fetch = null, ?string $pubB64 = null): array {
    foreach ($assets as $a) {
        if (!sigl_is_list_name((string)$a['name']) || !preg_match('#^https://github\.com/#', (string)$a['url'])) continue;
        $cache = data_path('cache/siglist_' . preg_replace('/[^0-9.]/', '', $version) . '.json');
        $url = (string)$a['url'];
        if (!$fetch && is_file($cache) && time() - filemtime($cache) < SIGL_TTL) {
            $raw = (string)file_get_contents($cache);
            return [sigl_verify($raw, $pubB64, 'vrc-nexus', $version), $url];   // beim Lesen erneut prüfen
        }
        if ($fetch) [$code, $raw] = $fetch($url);
        else {
            if (!function_exists('curl_init')) return [null, $url];
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => SIGL_MAX_BYTES + 1,
                CURLOPT_HTTPHEADER => ['User-Agent: GhostNode-Releases']]);
            $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        }
        $list = (int)$code === 200 ? sigl_verify((string)$raw, $pubB64, 'vrc-nexus', $version) : null;
        if ($list && !$fetch) { @mkdir(dirname($cache), 0775, true); @file_put_contents($cache, (string)$raw, LOCK_EX); }
        return [$list, $url];
    }
    return [null, ''];
}
