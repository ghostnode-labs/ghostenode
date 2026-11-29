<?php
/** VRC-Nexus-Versionen aus den öffentlichen GitHub-Releases (für changelog.php und api.php), 30 Minuten zwischengespeichert. */
const CL_REPO = 'ghostnode-labs/vrc_nexus';
const CL_TTL = 1800;

/** Versions-Anzeige: bis 9.x unverändert, ab „10“ Datums-Version (intern 2026.1127.1 → angezeigt v2026.11.27.1) */
function cl_ver(string $v): string {
    if (!preg_match('/^(20\d\d)\.([1-9]\d{2,3})\.([1-9]\d?)$/', $v, $m)) return $v;
    return 'v' . $m[1] . sprintf('.%02d.%02d', intdiv((int)$m[2], 100), (int)$m[2] % 100) . '.' . $m[3];
}
function cl_ver_is_date(string $v): bool { return (bool)preg_match('/^20\d\d\.[1-9]\d{2,3}\.[1-9]\d?$/', $v); }
function cl_fetch(): array {
    $dir = DATA_DIR . '/cache'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $f = $dir . '/changelog_releases.json';
    $old = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (is_array($old) && time() - filemtime($f) < CL_TTL) return $old;
    $all = [];
    for ($page = 1; $page <= 3; $page++) {
        $ch = curl_init('https://api.github.com/repos/' . CL_REPO . '/releases?per_page=100&page=' . $page);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'User-Agent: GhostNode-Changelog']]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $j = json_decode((string)$raw, true);
        if ($code !== 200 || !is_array($j)) { if (is_array($old)) { @touch($f); return $old; } return []; }   // GitHub weg → alter Stand
        foreach ($j as $r) {
            if (!empty($r['draft']) || !preg_match('/^vrc-nexus-v(\d+\.\d+\.\d+)$/', (string)($r['tag_name'] ?? ''), $m)) continue;
            $assets = [];
            foreach ((array)($r['assets'] ?? []) as $a) $assets[] = ['name' => (string)$a['name'], 'url' => (string)$a['browser_download_url'], 'size' => (int)$a['size'],
                'sha256' => preg_match('/^sha256:([0-9a-f]{64})$/', (string)($a['digest'] ?? ''), $dm) ? $dm[1] : '', 'downloads' => (int)($a['download_count'] ?? 0)];   // 6.6: Prüfsumme von GitHub
            $all[] = ['v' => $m[1], 'date' => (string)($r['published_at'] ?? ''), 'body' => (string)($r['body'] ?? ''), 'url' => (string)($r['html_url'] ?? ''), 'assets' => $assets, 'pre' => !empty($r['prerelease'])];
        }
        if (count($j) < 100) break;
    }
    usort($all, fn($a, $b) => version_compare($b['v'], $a['v']));
    @file_put_contents($f, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    return $all;
}

/** Release-Text → HTML (kleines, sicheres Markdown: Überschriften, Listen, fett, kursiv, Code, Links) – ohne Download-Tabelle und Build-Zeile */
function cl_md(string $md): array {
    $md = str_replace("\r", '', $md);
    $md = preg_replace('/^## VRC Nexus [^\n]*\n/m', '', $md);
    $md = preg_replace('/\n\| File \|.*$/s', '', $md);   // Download-Tabelle und alles danach (Hinweise, Build)
    $inline = function (string $t): string {
        $t = e($t);
        $t = preg_replace('/`([^`]+)`/', '<code>$1</code>', $t);
        $t = preg_replace('/\*\*([^*]+)\*\*/', '<b>$1</b>', $t);
        $t = preg_replace('/(?<![\w*])\*([^*\n]+)\*(?![\w*])/', '<i>$1</i>', $t);
        $t = preg_replace('/\[([^\]]+)\]\((https:\/\/[^)\s"]+)\)/', '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>', $t);
        return $t;
    };
    $html = ''; $title = ''; $inList = 0;
    foreach (explode("\n", $md) as $l) {
        if (preg_match('/^###\s+(.*)$/', $l, $m)) { if ($inList) { $html .= str_repeat('</ul>', $inList); $inList = 0; } $t = preg_replace('/^New in [\d.]+\s*[–-]\s*/u', '', $m[1]); if ($title === '') $title = $t; else $html .= '<h4>' . $inline($t) . '</h4>'; continue; }
        if (preg_match('/^(\s*)[-*]\s+(.*)$/', $l, $m)) {
            $lvl = strlen($m[1]) >= 2 ? 2 : 1;
            while ($inList < $lvl) { $html .= '<ul>'; $inList++; }
            while ($inList > $lvl) { $html .= '</ul>'; $inList--; }
            $html .= '<li>' . $inline($m[2]) . '</li>'; continue;
        }
        if ($inList) { $html .= str_repeat('</ul>', $inList); $inList = 0; }
        if (trim($l) !== '') $html .= '<p>' . $inline(trim($l)) . '</p>';
    }
    if ($inList) $html .= str_repeat('</ul>', $inList);
    return [$title, $html];
}
