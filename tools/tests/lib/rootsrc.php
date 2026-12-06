<?php
// Gemeinsamer Helfer für PHP-Tests: Quelltext von server/ghostnode-root.sh (Einstieg + server/lib/*.sh + server/module/**/*.sh,
// gleiche Reihenfolge wie lib/rootsrc.sh – ein oder mehrere Dateien). Aufruf: require_once __DIR__ . '/lib/rootsrc.php'; root_src($root)
if (!function_exists('root_src')) {
    function root_src(?string $root = null): string
    {
        $root = $root ?? dirname(__DIR__, 3);
        $srv = rtrim($root, '/') . '/server';
        $out = (string)file_get_contents($srv . '/ghostnode-root.sh');
        $files = [];
        foreach (['lib', 'module'] as $d) {
            if (!is_dir("$srv/$d")) continue;
            $f = [];
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$srv/$d", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $x) if ($x->isFile() && substr($x->getFilename(), -3) === '.sh') $f[] = $x->getPathname();
            sort($f, SORT_STRING);
            $files = array_merge($files, $f);
        }
        foreach ($files as $p) $out .= (string)file_get_contents($p);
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
