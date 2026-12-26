<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test-Attrappe (nur Tests): GhostSocials auf dem signierten Weg „peer.list“ (Vertrag wie Fork app/lib/ghostnode/peer_list.rb).
 * Stand in der Datei GN_TEST_FORK: {"mode":"ok|down|old|forged","linked":true,"posts":[{id,sub,at,user,name,text,media:[…],video?,check?,edited_at?}]}
 * Aufrufe werden in GN_TEST_FORK.log mitgeschrieben (je Zeile der Anfragekörper).
 */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }

const GWF_FORK_SECRET = 'TEST-ONLY-vector-secret-ghostsozials-0123456789ABCDEFGHIJ';

function gwf_fork_file(): string { return (string)getenv('GN_TEST_FORK'); }
function gwf_fork_set(array $state): void {
    file_put_contents(gwf_fork_file(), json_encode($state + ['mode' => 'ok', 'linked' => true, 'posts' => []]));
    if (function_exists('gwf_peer_reset')) { gwf_peer_reset(); try { site_db()->exec("DELETE FROM sozapi_rate WHERE k LIKE 'pl:%'"); } catch (Throwable $e) {} }   // neuer Stand: ohne Pause und Bremse
}
function gwf_fork_calls(): array { return array_values(array_filter(array_map(fn($l) => json_decode($l, true), explode("\n", (string)@file_get_contents(gwf_fork_file() . '.log'))))); }
function gwf_fork_reset(): void { @unlink(gwf_fork_file() . '.log'); }
/** Bildpfad in der Form der echten Signatur (nicht gültig, nur die Form) */
function gwf_fork_path(int $media, int $viewer): string { return "/gn/m/$media/f/small/" . (time() + 300) . "/$viewer/" . str_repeat('A', 43); }

function gwf_fork_transport(string $url, string $body, array $headers): array {
    $st = json_decode((string)@file_get_contents(gwf_fork_file()), true) ?: ['mode' => 'down'];
    file_put_contents(gwf_fork_file() . '.log', $body . "\n", FILE_APPEND);
    $q = json_decode($body, true);
    if (($st['mode'] ?? '') === 'down') return [0, false, []];
    $sig = '';
    foreach ($headers as $h) if (str_starts_with($h, 'X-GN-Sig: ')) $sig = substr($h, 10);
    if (!sozapi_sig_ok($body, $sig, sozapi_key(GWF_FORK_SECRET, SOZAPI_CTX_TO_SOZ))) return [401, '{"ok":false,"error":"bad_auth"}', []];
    $data = ['ok' => false, 'error' => 'unknown_act']; $code = 400;
    if (($st['mode'] ?? '') !== 'old' && $q['act'] === 'peer.report') {
        $code = 200; $p = current(array_filter($st['posts'], fn($p) => $p['id'] === $q['id']));
        $data = $p ? ['ok' => true, 'found' => true, 'at' => $p['at'], 'sub' => $p['sub'], 'files' => $st['files'] ?? []] : ['ok' => true, 'found' => false];
    }
    if (($st['mode'] ?? '') !== 'old' && $q['act'] === 'peer.drop') { $code = 200; $data = ['ok' => true] + ($st['drop'] ?? ['dropped' => true]); }
    if (($st['mode'] ?? '') !== 'old' && $q['act'] === 'peer.release') { $code = 200; $data = ['ok' => true] + ($st['release'] ?? ['released' => true, 'visible' => true]); }
    if (($st['mode'] ?? '') !== 'old' && $q['act'] === 'peer.list') {
        $code = 200;
        $data = ['ok' => true, 'linked' => false, 'items' => [], 'more' => false];
        if ($st['linked'] ?? false) {
            $rows = array_values(array_filter($st['posts'], fn($p) => in_array($p['sub'], $q['subs'], true) && ($q['before'] === '' || (int)$p['id'] < (int)$q['before'])));
            usort($rows, fn($a, $b) => (int)$b['id'] <=> (int)$a['id']);
            // wie der Fork: „check“ = alles, was der Beitrag sagt, in voller Länge (Test kann es überschreiben, null = fehlt)
            $page = array_map(fn($p) => $p + ['edited_at' => null, 'check' => implode("\n", array_filter(array_merge([$p['text'] ?? ''], array_column($p['media'] ?? [], 'alt'))))], array_slice($rows, 0, $q['limit']));
            $data = ['ok' => true, 'linked' => true, 'items' => $page, 'more' => count($rows) > $q['limit'], 'last' => $page ? (string)end($page)['id'] : ''];
        }
    }
    $raw = sozapi_json(['t' => 'r', 'n' => $q['n'], 'ts' => $q['ts'], 'act' => $q['act']] + $data);
    $key = sozapi_key(($st['mode'] ?? '') === 'forged' ? str_repeat('x', 43) : GWF_FORK_SECRET, SOZAPI_CTX_TO_SITE);
    return [$code, $raw, ['X-GN-Sig' => sozapi_sign($raw, $key), 'X-GN-Kid' => 'k1']];
}
$GLOBALS['sozapi_transport'] = 'gwf_fork_transport';
