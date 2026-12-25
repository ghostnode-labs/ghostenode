<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: der Programmtext, den das Root-Script in Pixelfed bzw. im Gameserver-Panel ausführt (KDL_PXF_PHP, KDL_PEL_PHP in
 * server/module/36-kontodienste.sh) – gegen kleine Nachbauten der benutzten Klassen: nur die Schutzregeln und der Ablauf, kein echter Dienst.
 *   php tools/tests/kontodienste_dienstcode_test.php
 */
namespace {
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$modul = (string)file_get_contents(dirname(__DIR__, 2) . '/server/module/36-kontodienste.sh');
$code = function (string $name) use ($modul): string { if (!preg_match('/^' . $name . "='(.*?)'\$/ms", $modul, $m)) { echo "FAIL $name fehlt\n"; exit(1); } return $m[1]; };

/** Nachbau: Tabelle im Speicher mit den benutzten Abfrage-Methoden */
class Q implements Countable, IteratorAggregate, ArrayAccess {
    function __construct(public string $c, public array $w = [], public bool $trash = false) {}
    function limit($n): static { return $this; }
    function where($k, $op, $v = null): static { $q = clone $this; $q->w[] = func_num_args() === 3 ? [$k, $op, $v] : [$k, '=', $op]; return $q; }
    function whereNull($k): static { return $this->where($k, '=', null); }
    function whereNotNull($k): static { return $this->where($k, '!=', null); }
    function whereJsonContains($k, $v): static { $q = clone $this; $q->w[] = ['json', '=', $v]; return $q; }
    function whereIn($k, $v): static { $q = clone $this; $q->w[] = [$k, 'in', $v]; return $q; }
    function hits(): array {
        return array_values(array_filter($this->c::$rows, function ($r) {
            if (!$this->trash && ($r->trashed ?? false)) return false;
            foreach ($this->w as [$k, $op, $v]) {
                if ($k === 'json') { if (!str_contains((string)json_encode($r->oauth), (string)$v)) return false; continue; }   // absichtlich großzügig wie LIKE: der Code muss selbst genau prüfen
                $x = $r->$k ?? null; $ok = $op === 'in' ? in_array($x, $v) : ($op === '!=' ? $x != $v : (string)$x === (string)$v);
                if (!$ok) return false;
            }
            return true;
        }));
    }
    function get(): static { return $this; }
    function filter(callable $f): static { $h = array_values(array_filter($this->hits(), $f)); $q = new Q($this->c); $q->w = [['id', 'in', array_map(fn($r) => $r->id, $h)]]; return $q; }
    function values(): static { return $this; }
    function count(): int { return count($this->hits()); }
    function exists(): bool { return $this->hits() !== []; }
    function first() { return $this->hits()[0] ?? null; }
    function find($id) { return $this->where('id', '=', (int)$id)->first(); }
    function pluck($k) { return new class(array_map(fn($r) => $r->$k, $this->hits())) { function __construct(public array $a) {} function all(): array { return $this->a; } }; }
    function delete(): void { $h = $this->hits(); $this->c::$rows = array_values(array_filter($this->c::$rows, fn($r) => !in_array($r, $h, true))); }
    function update(array $v): void { foreach ($this->hits() as $r) foreach ($v as $k => $x) $r->$k = $x; }
    function getIterator(): Iterator { return new ArrayIterator($this->hits()); }
    function offsetExists($o): bool { return isset($this->hits()[$o]); } function offsetGet($o): mixed { return $this->hits()[$o]; } function offsetSet($o, $v): void {} function offsetUnset($o): void {}
}
#[AllowDynamicProperties] class Zeile {
    public static array $rows = [];
    function __construct(array $v = []) { foreach ($v as $k => $x) $this->$k = $x; static::$rows[] = $this; }
    static function where(...$a): Q { return (new Q(static::class))->where(...$a); }
    static function query(): Q { return new Q(static::class); }
    static function withTrashed(): Q { return new Q(static::class, [], true); }
    static function find($id) { return (new Q(static::class))->find($id); }
    function trashed(): bool { return $this->trashed ?? false; }
    function save(): void {} function delete(): void { static::$rows = array_values(array_filter(static::$rows, fn($r) => $r !== $this)); }
}
class SessionsT extends Zeile { public static array $rows = []; } class TokT extends Zeile { public static array $rows = []; } class RefT extends Zeile { public static array $rows = []; }
class StatT extends Zeile { public static array $rows = []; } 
function now() { return new class { function addMonth() { return 'bald'; } }; }
function report($e): void {}
$GLOBALS['app'] = [];
function app(string $c) { return $GLOBALS['app'][$c]; }
}
namespace App\Models {
    class Media extends \Zeile { public static array $rows = []; function delete(): void { $this->deleted_at = 'x'; } }
    class User extends \Zeile { public static array $rows = [];
        function isRootAdmin(): bool { return $this->root ?? false; } function roles() { return new class($this->rollen ?? 0) { function __construct(public int $n) {} function exists(): bool { return $this->n > 0; } }; } }
    class UserOidcMapping extends \Zeile { public static array $rows = []; }
    class Profile extends \Zeile { public static array $rows = []; }
    class Sub extends \Zeile { public static array $rows = []; }
    class Server extends \Zeile { public static array $rows = []; public $transfer = null; public bool $zu = false;
        function subusers(): \Q { return Sub::where('server_id', $this->id); } function isSuspended(): bool { return $this->zu; } }
}
namespace App\Enums { enum SuspendAction { case Suspend; case Unsuspend; } }
namespace App\Services\Servers { class SuspensionService { function handle($s, $a) { $s->zu = true; } } class ServerDeletionService { public bool $weg = false; function handle($s) { if ($this->weg) throw new \RuntimeException('Knoten'); $s->delete(); } } }
namespace App\Services { class AccountService { static function del($p): void {} } }
namespace App\Jobs\DeletePipeline { class DeleteAccountPipeline { public static array $los = []; static function dispatch($u) { self::$los[] = $u->id; return new class { function onQueue($q) {} }; } } }
namespace App\Jobs\MediaPipeline { class MediaDeletePipeline { public static array $los = []; static function dispatch($m) { self::$los[] = $m->id; } } }
namespace Illuminate\Support\Facades { class Schema { public static array $fehlt = []; static function getColumnListing($t) { return array_diff(['id', 'profile_id', 'user_id', 'name', 'bio', 'website', 'caption', 'rendered', 'cw_summary', 'entities', 'place_id', 'metadata', 'deleted_at'], self::$fehlt); } } class DB { static function table($t) { return new \Q(['sessions' => 'SessionsT', 'oauth_access_tokens' => 'TokT', 'oauth_refresh_tokens' => 'RefT', 'statuses' => 'StatT', 'media' => \App\Models\Media::class, 'profiles' => \App\Models\Profile::class][$t], [], true); } } }
namespace {
use App\Jobs\MediaPipeline\MediaDeletePipeline;
use App\Models\{Media, User, UserOidcMapping, Profile, Server, Sub};
use App\Jobs\DeletePipeline\DeleteAccountPipeline;
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; if (!$ok) { $fails++; echo "FAIL $name\n"; } }
class Ende extends Exception {}
$lauf = function (string $code, array $env): string {   // „exit(0)“ des Programmtextes → Ausnahme
    foreach (['GN_STEP', 'GN_SUB', 'GN_ID', 'GN_KEEP'] as $k) putenv($k . '=' . ($env[$k] ?? ''));
    ob_start();
    try { eval(str_replace('exit(0);', 'throw new Ende();', $code)); } catch (Ende $e) {} finally { $o = ob_get_clean(); }
    return preg_match('/^GNKDL=(\S+)$/m', $o, $m) ? $m[1] : 'nichts';
};
$leer = function (): void { foreach ([User::class, UserOidcMapping::class, Profile::class, Server::class, Sub::class, 'SessionsT', 'TokT', 'RefT', 'StatT', Media::class] as $c) $c::$rows = []; DeleteAccountPipeline::$los = []; MediaDeletePipeline::$los = []; };

// ---------- Pixelfed
$P = $code('KDL_PXF_PHP');
$px = fn(string $s, string $sub, int $id = 0) => $lauf($P, ['GN_STEP' => $s, 'GN_SUB' => $sub, 'GN_ID' => (string)$id, 'GN_KEEP' => 'gnnotfall']);
$konto = function (int $id, string $sub, array $u = []) { $x = new User($u + ['id' => $id, 'username' => 'n' . $id, 'email' => 'x@y', 'password' => 'p', 'status' => null, 'is_admin' => false, 'profile_id' => $id + 100]);
    new Profile(['id' => $id + 100, 'user_id' => $id, 'domain' => null, 'status' => null, 'name' => 'Name', 'bio' => 'Text', 'website' => 'w']); if ($sub !== '') new UserOidcMapping(['id' => $id, 'user_id' => $id, 'oidc_id' => $sub]); return $x; };
$leer(); $a = $konto(1, '12'); $b = $konto(2, '13', ['is_admin' => true]); $c = $konto(3, '14', ['username' => 'gnnotfall']); $d = $konto(4, '', ['username' => '12']); $e = $konto(5, '15'); new UserOidcMapping(['id' => 9, 'user_id' => 5, 'oidc_id' => '16']);
new StatT(['id' => 1, 'profile_id' => 101, 'deleted_at' => null, 'caption' => 'geheim', 'rendered' => 'geheim']); new StatT(['id' => 2, 'profile_id' => 102, 'deleted_at' => null, 'caption' => 'fremd', 'rendered' => 'fremd']); new TokT(['id' => 't', 'user_id' => 1]);
t($px('suche', '12') === 'da:1', 'Pixelfed: gefunden über die Verknüpfung');
t($px('suche', '99') === 'keins:0', 'Pixelfed: kein Konto');
t($px('suche', '13') === 'admin:2' && $px('loeschen', '13', 2) === 'admin:2' && $b->status === null, 'Pixelfed: Admin nie');
t($px('loeschen', '14', 3) === 'admin:3' && $c->status === null, 'Pixelfed: Notfall-Konto nie');
t($px('suche', '15') === 'unklar:0' && $px('loeschen', '15', 5) === 'unklar:0', 'Pixelfed: zwei Verknüpfungen → uneindeutig');
t($px('loeschen', '12', 2) === 'unklar:0' && $a->status === null && $b->status === null, 'Pixelfed: gemerkte Nummer passt nicht → nichts');
t($px('loeschen', '12', 0) === 'unklar:0' && DeleteAccountPipeline::$los === [], 'Pixelfed: ohne gemerkte Nummer kein Löschen');
t($px('suche', "12' OR 1") === 'fehler:0', 'Pixelfed: nur Nummern');
t($px('loeschen', '12', 1) === 'laeuft:1' && $a->status === 'delete' && $a->email === '1' && DeleteAccountPipeline::$los === [1] && TokT::$rows === [], 'Pixelfed: Löschung gestartet, Zugänge weg');
t($d->status === null, 'Pixelfed: gleicher Name, aber fremdes Konto unberührt');
t($px('suche', '12', 1) === 'laeuft:1' && $px('loeschen', '12', 1) === 'laeuft:1' && DeleteAccountPipeline::$los === [1], 'Pixelfed: doppelter Lauf startet nicht noch einmal');
t($px('erneut', '12', 1) === 'laeuft:1' && DeleteAccountPipeline::$los === [1, 1], 'Pixelfed: bewusst neu anstoßen');
UserOidcMapping::where('user_id', '=', 1)->delete(); t($px('suche', '12', 1) === 'laeuft:1', 'Pixelfed: Verknüpfung schon weg – gemerkte Nummer führt weiter');
t($px('suche', '12', 4) === 'unklar:0', 'Pixelfed: gemerkte Nummer eines nicht markierten Kontos → uneindeutig');
$a->status = 'deleted'; Profile::find(101)->trashed = true; t($px('suche', '12', 1) === 'laeuft:1', 'Pixelfed: noch Beiträge da → läuft');
StatT::$rows[0]->deleted_at = 'x'; foreach (['cw_summary' => 'w', 'entities' => 'e', 'place_id' => 5] as $k => $v) { StatT::$rows[0]->$k = $v; StatT::$rows[1]->$k = $v; }
$ma = new Media(['id' => 71, 'profile_id' => 101, 'user_id' => 1, 'status_id' => null, 'media_path' => 'a/b.jpg', 'deleted_at' => null, 'caption' => 'entwurf', 'metadata' => 'gps']);
$mb = new Media(['id' => 72, 'profile_id' => null, 'user_id' => 1, 'status_id' => null, 'media_path' => null, 'deleted_at' => null, 'caption' => 'ohne datei', 'metadata' => 'gps']);
$mc = new Media(['id' => 73, 'profile_id' => 102, 'user_id' => 2, 'status_id' => 2, 'media_path' => 'c', 'deleted_at' => null, 'caption' => 'fremd', 'metadata' => 'fremd']);
t($px('suche', '12', 1) === 'laeuft:1' && MediaDeletePipeline::$los === [71] && $mb->deleted_at === 'x' && $mc->deleted_at === null, 'Pixelfed: Medien ohne Beitrag gehen an den Medien-Job, hängen nicht ewig');
$ma->deleted_at = 'x'; Illuminate\Support\Facades\Schema::$fehlt = ['entities']; t($px('suche', '12', 1) === 'fertig:1' && StatT::$rows[0]->caption === null && StatT::$rows[1]->caption === 'fremd' && Profile::withTrashed()->find(101)->bio === null && Profile::find(102)->bio === 'Text', 'Pixelfed: fertig, Reste nur dieses Kontos geleert');
t(StatT::$rows[0]->cw_summary === null && StatT::$rows[0]->place_id === null && StatT::$rows[0]->entities === 'e', 'Pixelfed: Inhaltswarnung und Ort geleert; eine fehlende Spalte wird übergangen');
Illuminate\Support\Facades\Schema::$fehlt = []; $px('suche', '12', 1); t(StatT::$rows[0]->entities === null && $ma->caption === null && $ma->metadata === null && $mb->metadata === null && $mc->metadata === 'fremd' && StatT::$rows[1]->entities === 'e' && StatT::$rows[1]->place_id === 5, 'Pixelfed: auch Medien-Texte und Metadaten, nie die anderer Konten');
$leer(); $f = $konto(6, '17', ['profile_id' => null]); t($px('suche', '17') === 'ohneprofil:6', 'Pixelfed: Konto ohne Profil → Handarbeit');

// ---------- Pelican
$L = $code('KDL_PEL_PHP'); $GLOBALS['app'] = [App\Services\Servers\SuspensionService::class => new App\Services\Servers\SuspensionService(), App\Services\Servers\ServerDeletionService::class => $del = new App\Services\Servers\ServerDeletionService()];
$pel = fn(string $sub) => $lauf($L, ['GN_SUB' => $sub]);
$leer(); new User(['id' => 1, 'username' => 'mia', 'oauth' => ['ghostnode' => '12']]); new User(['id' => 2, 'username' => '12', 'oauth' => ['ghostnode' => '123']]); new User(['id' => 3, 'oauth' => ['ghostnode' => '13'], 'root' => true]); new User(['id' => 4, 'oauth' => ['discord' => '14']]); new User(['id' => 5, 'oauth' => ['ghostnode' => '15'], 'rollen' => 1]);
new User(['id' => 6, 'oauth' => ['ghostnode' => '16']]); new User(['id' => 7, 'oauth' => ['ghostnode' => '16']]);
new Server(['id' => 10, 'owner_id' => 1]); new Server(['id' => 11, 'owner_id' => 1]); new Server(['id' => 12, 'owner_id' => 2]); new Sub(['id' => 1, 'server_id' => 11, 'user_id' => 2]);
t($pel('13') === 'admin:3' && $pel('15') === 'admin:5', 'Panel: Verwaltungsrollen nie');
t($pel('14') === 'keins:0', 'Panel: gleiche Nummer bei einem anderen Anbieter zählt nicht'); t($pel('16') === 'unklar:0', 'Panel: zwei Konten → uneindeutig');
$del->weg = true; t($pel('12') === 'serverfehler:1' && User::find(1) !== null && Server::find(10) !== null, 'Panel: Knoten weg → Fehler, Konto bleibt'); $del->weg = false;
t($pel('12') === 'mitnutzer:1' && Server::find(10) === null && Server::find(11)->zu && User::find(1) !== null, 'Panel: eigener Server gelöscht, Server mit Mitnutzern nur gesperrt');
t($pel('12') === 'mitnutzer:1' && Server::find(11) !== null, 'Panel: bleibt so bei Wiederholung');
Server::find(11)->owner_id = 2; t($pel('12') === 'fertig:0' && User::find(1) === null, 'Panel: nach dem Übertragen gelöscht');
t(User::find(2) !== null && Server::find(12) !== null && !Server::find(12)->zu, 'Panel: Konto mit ähnlicher Nummer bzw. gleichem Namen unberührt'); t($pel('12') === 'keins:0', 'Panel: doppelter Lauf');
t($pel('0') === 'fehler:0', 'Panel: nur Nummern');
echo "kontodienste_dienstcode_test: " . ($n - $fails) . "/$n ok\n"; exit($fails ? 1 : 0);
}
