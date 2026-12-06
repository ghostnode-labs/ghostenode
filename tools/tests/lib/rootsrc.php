<?php
// Gemeinsamer Helfer für PHP-Tests: Quelltext von server/ghostnode-root.sh (Einstieg mit server/lib/*.sh an der Ladestelle + server/module/**/*.sh,
// gleiche Reihenfolge wie lib/rootsrc.sh – ein oder mehrere Dateien). Aufruf: require_once __DIR__ . '/lib/rootsrc.php'; root_src($root)
if (!function_exists('root_src')) {
    function root_src(?string $root = null): string
    {
        $root = $root ?? dirname(__DIR__, 3);
        $srv = rtrim($root, '/') . '/server';
        // Kern-Dateien aus lib/ direkt nach ihrer Ladezeile („gn_lib_ok NN-x.sh && . "$GN_LIB_DIR/NN-x.sh"“) einfügen, wie beim Laden
        $entry = (string)file_get_contents($srv . '/ghostnode-root.sh');
        $out = '';
        $inl = [];
        foreach (explode("\n", $entry) as $i => $line) {
            $out .= ($i > 0 ? "\n" : '') . $line;
            if (preg_match('~^gn_lib_ok ([0-9]+-[a-z0-9-]+\.sh) && \. "\$GN_LIB_DIR/~', $line, $m) && is_file("$srv/lib/{$m[1]}")) {
                $c = (string)file_get_contents("$srv/lib/{$m[1]}");
                $out .= "\n" . rtrim($c, "\n");
                $inl["$srv/lib/{$m[1]}"] = true;
            }
        }
        $files = [];
        foreach (['lib', 'module'] as $d) {
            if (!is_dir("$srv/$d")) continue;
            $f = [];
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$srv/$d", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $x) if ($x->isFile() && substr($x->getFilename(), -3) === '.sh') $f[] = $x->getPathname();
            sort($f, SORT_STRING);
            $files = array_merge($files, $f);
        }
        foreach ($files as $p) if (empty($inl[$p])) $out .= (string)file_get_contents($p);
        // server/libexec/*: Programme für /usr/local/sbin – jede Datei als Heredoc-Text (wie lib/rootsrc.sh), damit „bash -n“ gültig bleibt
        if (is_dir("$srv/libexec")) {
            $f = [];
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$srv/libexec", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $x) if ($x->isFile()) $f[] = $x->getPathname();
            sort($f, SORT_STRING);
            foreach ($f as $p) {
                $c = (string)file_get_contents($p);
                $out .= ": <<'GN_LIBEXEC_EOF'\n" . $c . (substr($c, -1) === "\n" ? '' : "\n") . "GN_LIBEXEC_EOF\n";
            }
        }
        return $out;
    }
}
