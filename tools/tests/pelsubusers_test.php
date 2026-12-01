<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für das eigene Pelican-Plugin „GhostNode Subuser Picker“ (server/pelican-plugins/ghostnode-subusers):
 * die Such-/Abfrage-Logik (SubuserCandidateSearch) gegen einen Platzhalter-Builder, der jede Eloquent-Methode mitschreibt
 * und die Bedingungen auf eine kleine Testliste anwendet – kein Panel, keine Datenbank, keine echten Konten.
 * Dazu Quelltext-Prüfungen der Panel-Teile (Erweiterungspunkt, Pelicans eigener Dienst, eigene Rechte-Prüfung, keine E-Mail).
 *   php tools/tests/pelsubusers_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$base = __DIR__ . '/../../server/pelican-plugins/ghostnode-subusers';
require $base . '/src/Support/SubuserCandidateSearch.php';

use GhostNode\Subusers\Support\SubuserCandidateSearch as S;

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

/** Platzhalter für Illuminate\Database\Eloquent\Builder: schreibt mit und filtert eine Testliste (inkl. E-Mail-Spalte!) */
final class FakeQuery
{
    /** @var list<array{0:string,1:array}> */
    public array $calls = [];
    /** @var list<array<string,mixed>> */
    public array $rows;
    private array $wheres = [];
    private ?array $select = null;
    private ?string $order = null;
    private ?int $limit = null;

    public function __construct(array $rows) { $this->rows = $rows; }
    public function select(array $cols): self { $this->calls[] = ['select', [$cols]]; $this->select = $cols; return $this; }
    public function where($col, $op = null, $val = null): self
    {
        if ($col instanceof Closure) {
            $sub = new FakeGroup(); $col($sub);
            $this->calls[] = ['whereGroup', [$sub->calls]]; $this->wheres[] = fn (array $r) => $sub->matches($r);
            return $this;
        }
        $this->calls[] = ['where', [$col, $op, $val]];
        $this->wheres[] = fn (array $r) => FakeQuery::like((string)($r[$col] ?? ''), (string)$val, $op === 'like' || $op === 'ilike');
        return $this;
    }
    public function whereNotIn(string $col, array $vals): self { $this->calls[] = ['whereNotIn', [$col, $vals]]; $this->wheres[] = fn (array $r) => !in_array($r[$col], $vals, true); return $this; }
    public function orderBy(string $col): self { $this->calls[] = ['orderBy', [$col]]; $this->order = $col; return $this; }
    public function limit(int $n): self { $this->calls[] = ['limit', [$n]]; $this->limit = $n; return $this; }
    public function get(): array
    {
        $out = array_values(array_filter($this->rows, fn ($r) => array_reduce($this->wheres, fn ($c, $w) => $c && $w($r), true)));
        if ($this->order) usort($out, fn ($a, $b) => strcmp($a[$this->order], $b[$this->order]));
        if ($this->limit !== null) $out = array_slice($out, 0, $this->limit);
        if ($this->select !== null) $out = array_map(fn ($r) => array_intersect_key($r, array_flip($this->select)), $out);
        return $out;
    }
    /** LIKE wie die Datenbank (ohne ESCAPE): % = beliebig viele, _ = genau ein Zeichen, ohne Groß/klein */
    public static function like(string $s, string $pattern, bool $isLike): bool
    {
        if (!$isLike) return $s === $pattern;
        $rx = '';
        foreach (preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            $rx .= $ch === '%' ? '.*' : ($ch === '_' ? '.' : preg_quote($ch, '/'));
        }
        return (bool)preg_match('/^' . $rx . '$/iu', $s);
    }
}
final class FakeGroup
{
    public array $calls = []; private array $or = [];
    public function whereNull(string $c): self { $this->calls[] = ['whereNull', $c]; $this->or[] = fn ($r) => !isset($r[$c]); return $this; }
    public function orWhere(string $c, $v): self { $this->calls[] = ['orWhere', $c, $v]; $this->or[] = fn ($r) => isset($r[$c]) && $r[$c] == $v; return $this; }
    public function matches(array $r): bool { foreach ($this->or as $f) if ($f($r)) return true; return false; }
}

function run(array $rows, ?string $term, int $owner, array $subs, array $disabled = [], string $op = 'like'): array
{
    $t = S::normalize($term);
    if ($t === null) return ['q' => null, 'res' => []];
    $ex = S::excludedIds($owner, $subs);
    $q = S::apply(new FakeQuery($rows), $t, $ex, $op, $disabled);
    return ['q' => $q, 'res' => S::format($q->get(), $t, $ex)];
}

// ---- Testdaten: 1 = Besitzer, 2/3 = schon Unterbenutzer, viele „spieler…“, E-Mail-Spalte ist absichtlich gefüllt
$rows = [
    ['id' => 1, 'username' => 'besitzer', 'email' => 'besitzer@example.test', 'suspended' => 0],
    ['id' => 2, 'username' => 'spieler_alt', 'email' => 'alt@example.test', 'suspended' => 0],
    ['id' => 3, 'username' => 'Spieler-Zwei', 'email' => 'zwei@example.test', 'suspended' => 0],
    ['id' => 4, 'username' => 'anna', 'email' => 'anna@example.test', 'suspended' => 0],
    ['id' => 5, 'username' => 'a_b', 'email' => 'ab@example.test', 'suspended' => 0],
    ['id' => 6, 'username' => 'axb', 'email' => 'axb@example.test', 'suspended' => 0],
    ['id' => 7, 'username' => 'gesperrt', 'email' => 'g@example.test', 'suspended' => 1],
    ['id' => 8, 'username' => 'max@example.test', 'email' => 'max@example.test', 'suspended' => 0],
];
for ($i = 10; $i < 50; $i++) $rows[] = ['id' => $i, 'username' => sprintf('spieler%02d', $i), 'email' => "s$i@example.test", 'suspended' => 0];

// ---- Mindestlänge
t(S::normalize('a') === null && S::normalize(' a ') === null && S::normalize('') === null && S::normalize(null) === null, 'unter 2 Zeichen → keine Suche');
t(S::normalize('ab') === 'ab' && S::normalize("  a\tb  ") === 'a b', '2 Zeichen reichen, Leerraum gesäubert');
t(S::normalize("\x00a") === null, 'Steuerzeichen zählen nicht');
t(mb_strlen((string)S::normalize(str_repeat('x', 500))) === S::MAX_LENGTH, 'lange Eingabe gekürzt');
t(run($rows, 'a', 1, [])['q'] === null, 'zu kurz → Builder wird gar nicht benutzt');

// ---- Grenze 20, Besitzer und vorhandene Unterbenutzer fehlen
$r = run($rows, 'spieler', 1, [2, '3', 'x']);
t(count($r['res']) === 20 && S::LIMIT === 20, 'höchstens 20 Treffer');
t(!isset($r['res'][1]) && !isset($r['res'][2]) && !isset($r['res'][3]), 'ohne Besitzer und vorhandene Unterbenutzer');
t(array_keys($r['res'])[0] === 10, 'sortiert nach Benutzername');
$calls = array_column($r['q']->calls, 0);
t($calls === ['select', 'where', 'whereNotIn', 'orderBy', 'limit'], 'nur Eloquent-Methoden: select, where, whereNotIn, orderBy, limit');
t($r['q']->calls[0][1][0] === ['id', 'username'], 'liest nur id + username (keine E-Mail-Spalte)');
t($r['q']->calls[2][1] === ['id', [1, 2, 3]], 'ausgeschlossene IDs: Besitzer + Unterbenutzer, nur Zahlen, sortiert');
t($r['q']->calls[4][1][0] === S::FETCH && S::FETCH >= S::LIMIT, 'Abfrage holt höchstens FETCH Zeilen');
t(run($rows, 'besitzer', 1, [])['res'] === [], 'Besitzer taucht nie auf, auch bei genauer Eingabe');

// ---- nie die E-Mail-Adresse
$all = [];
foreach (['example', 'test', '@ex', 'an', 'max', 'ab'] as $q) foreach (run($rows, $q, 1, [])['res'] as $label) $all[] = $label;
t(!preg_grep('/example\.test/', $all), 'kein Treffer-Text enthält eine E-Mail-Adresse');
t(run($rows, 'example', 1, [])['res'] === [8 => 'max@…'], 'Suche nur im Benutzernamen; Benutzername wie E-Mail wird gekürzt angezeigt');
t(run($rows, 'anna@', 1, [])['res'] === [], 'E-Mail-Adresse eines Kontos findet nichts (keine Suche in der E-Mail-Spalte)');
$fmt = S::format([['id' => 4, 'username' => 'anna', 'email' => 'anna@example.test', 'name' => 'anna@example.test']], 'an');
t($fmt === [4 => 'anna'], 'format() ignoriert E-Mail-Spalte und einen Anzeigenamen mit @');
t(S::format([(object)['id' => 4, 'username' => 'anna', 'name' => 'Anna B.']], 'an') === [4 => 'anna · Anna B.'], 'Anzeigename wird angehängt, wenn anders');

// ---- LIKE-Platzhalter aus der Eingabe
t(S::likePattern('a_b') === '%a_b%' && S::likePattern('50%') === '%50_%' && S::likePattern('a\\b') === '%a_b%', 'Platzhalter %, _ und \\ → genau ein Zeichen');
t(run($rows, 'a_b', 1, [])['res'] === [5 => 'a_b'], '„a_b“ findet nur a_b, nicht axb (genaue Prüfung danach)');
t(run($rows, '%%', 1, [])['res'] === [], '„%%“ findet nicht alles');
t(S::operatorFor('pgsql') === 'ilike' && S::operatorFor('mysql') === 'like' && S::operatorFor('sqlite') === 'like' && S::operatorFor(null) === 'like', 'Operator je Datenbank');
$q = S::apply(new FakeQuery([]), 'ab', [], "like'; DROP TABLE users;--");
t($q->calls[1][1][1] === 'like', 'unbekannter Operator → like');

// ---- gesperrte Konten (nur wenn die Spalte existiert; Pelican rc.4 hat keine)
t(isset(run($rows, 'gesperrt', 1, [])['res'][7]), 'ohne Sperr-Spalte: kein Filter');
$r = run($rows, 'gesperrt', 1, [], ['suspended']);
t($r['res'] === [], 'mit Sperr-Spalte: gesperrte Konten fehlen');
t(in_array(['whereGroup', [[['whereNull', 'suspended'], ['orWhere', 'suspended', false]]]], $r['q']->calls, true), 'Sperr-Filter als Eloquent-Gruppe (whereNull/orWhere)');
$q = S::apply(new FakeQuery([]), 'ab', [], 'like', ['email; DROP', 'suspended']);
t(count(array_filter($q->calls, fn ($c) => $c[0] === 'whereGroup')) === 1, 'nur bekannte Sperr-Spalten');

// ---- excludedIds / format robust
t(S::excludedIds(0, ['-1', '0', 'abc', 5, 5]) === [5], 'excludedIds: nur positive Zahlen, ohne Doppelte');
t(S::format([['id' => 'x', 'username' => 'ab'], ['id' => 9, 'username' => ''], ['id' => 9, 'username' => 'abc'], ['id' => 9, 'username' => 'abd']], 'ab') === [9 => 'abc'], 'format: kaputte Zeilen und Doppelte übersprungen');
t(S::format([['id' => 2, 'username' => 'abc']], 'ab', [2]) === [], 'format: ausgeschlossene IDs zur Sicherheit noch einmal geprüft');

// ---- Quelltext der Panel-Teile
$act = (string)file_get_contents($base . '/src/Filament/PickSubuserAction.php');
$prov = (string)file_get_contents($base . '/src/Providers/GhostNodeSubusersPluginProvider.php');
$json = json_decode((string)file_get_contents($base . '/plugin.json'), true);
t(is_array($json) && $json['id'] === 'ghostnode-subusers' && $json['category'] === 'plugin' && $json['panels'] === ['server'] && $json['namespace'] === 'GhostNode\\Subusers' && $json['class'] === 'GhostNodeSubusersPlugin' && $json['composer_packages'] === null && !isset($json['meta']), 'plugin.json: Server-Panel, ohne Composer-Pakete, ohne meta (setzt das Root-Script)');
t(str_contains($prov, 'ListSubusers::registerCustomHeaderActions(HeaderActionPosition::After, PickSubuserAction::make())'), 'Erweiterungspunkt: Kopf-Aktion auf ListSubusers');
t(str_contains($prov, "method_exists(ListSubusers::class, 'registerCustomHeaderActions')"), 'fehlt der Erweiterungspunkt → nichts tun');
t(str_contains($act, '$service->handle($server, ') && str_contains($act, 'SubuserCreationService $service'), 'Anlage über Pelicans eigenen SubuserCreationService');
t(substr_count($act, 'user()?->can(SubuserPermission::UserCreate, $server)') === 1 && str_contains($act, '->visible(fn () => self::allowed(self::server()))') && str_contains($act, '->authorize(fn () => self::allowed(self::server()))'), 'Pelicans eigene Rechte-Prüfung user.create (sichtbar + autorisiert)');
t((bool)preg_match('/private function create\(.*?if \(!self::allowed\(\$server\)\)/s', $act), 'beim Absenden noch einmal geprüft');
t((bool)preg_match('/public static function search\(.*?if \(\$term === null \|\| !self::allowed\(\$server\)\)/s', $act), 'Suche nur mit Recht und ≥ 2 Zeichen');
preg_match('/public static function search\(.*?\n    }\n/s', $act, $m);
t(isset($m[0]) && !str_contains(strtolower($m[0]), 'email'), 'Suche liest/liefert keine E-Mail-Adresse');
preg_match('/->getOptionLabelUsing\(.*?\}\)/s', $act, $m2);
t(isset($m2[0]) && !str_contains(strtolower($m2[0]), 'email') && str_contains($m2[0], 'SubuserCandidateSearch::COLUMNS'), 'Beschriftung der Auswahl ohne E-Mail-Adresse');
t(str_contains($act, '->allowHtml(false)') && str_contains($act, '->searchDebounce(') && str_contains($act, '->searchable()'), 'durchsuchbare Auswahl, entprellt, Beschriftungen escaped');
t(!preg_match('/\b(DB::|whereRaw|selectRaw|orderByRaw|havingRaw|->raw\()/', $act . file_get_contents($base . '/src/Support/SubuserCandidateSearch.php')), 'kein rohes SQL');
t(str_contains($act, "SubuserPermission::WebsocketConnect->value") && str_contains($act, 'Subuser::allPermissionData()'), 'gleiche Rechte-Häkchen wie Pelican (+ websocket.connect)');
t(str_contains($act, "const FIELD = 'ghostnode_pick_user'") && str_contains($act, '->forget(self::FIELD)'), 'Auswahl-Feld kollidiert nicht mit der Rechte-Gruppe „user“');
foreach (['en', 'de'] as $lang) {
    $l = require $base . "/lang/$lang/picker.php";
    t(is_array($l) && count(array_diff(['button', 'heading', 'description', 'user', 'prompt', 'searching', 'none', 'submit', 'denied', 'invalid'], array_keys($l))) === 0, "Sprachdatei $lang vollständig");
    preg_match_all("/trans\('ghostnode-subusers::picker\.([a-z_]+)'\)/", $act, $mm);
    t(count(array_diff(array_unique($mm[1]), array_keys($l))) === 0, "alle benutzten Texte in $lang vorhanden");
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $f) {
    if (str_ends_with((string)$f, '.php')) t(str_contains((string)file_get_contents((string)$f), 'SPDX-License-Identifier: AGPL-3.0-only'), 'SPDX-Kopf: ' . basename((string)$f));
}

echo "pelsubusers_test: " . ($n - $fails) . " ok, $fails Fehler\n";
exit($fails ? 1 : 0);
