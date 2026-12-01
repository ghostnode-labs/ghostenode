<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * Suche nach Panel-Konten, die als Unterbenutzer eines Servers hinzugefügt werden können – eigene Umsetzung für GhostNode Labs.
 *
 * Bewusst eine schlichte Klasse ohne Abhängigkeit vom Panel: Sie bekommt einen Eloquent-Builder (oder in den Tests einen
 * Platzhalter mit denselben Methoden) und baut darauf nur Eloquent-Aufrufe auf – kein rohes SQL. So lässt sich die Logik
 * ohne laufendes Panel prüfen (tools/tests/pelsubusers_test.php).
 *
 * Regeln: mindestens 2 Zeichen, höchstens 20 Treffer, nie der Server-Besitzer, nie Konten, die schon Unterbenutzer sind,
 * keine gesperrten/deaktivierten Konten (falls das Panel so eine Spalte hat – Pelican v1.0.0-rc.4 hat keine), gesucht und
 * angezeigt wird nur der Benutzername (+ Anzeigename, falls anders) – NIE die E-Mail-Adresse (Datenschutz).
 *
 * LIKE-Platzhalter: Laravel setzt bei LIKE kein ESCAPE, und SQLite kennt ohne ESCAPE kein Fluchtzeichen. Statt einer
 * treiberabhängigen Flucht werden „%“, „_“ und „\“ aus der Eingabe zu „_“ (genau ein beliebiges Zeichen) – das findet auf
 * SQLite, MySQL/MariaDB und PostgreSQL immer eine Obermenge; die genaue Teilstring-Prüfung macht danach filter() in PHP.
 * Deshalb werden etwas mehr Zeilen geholt (FETCH) und erst nach dem Filtern auf LIMIT gekürzt.
 */

namespace GhostNode\Subusers\Support;

final class SubuserCandidateSearch
{
    public const MIN_LENGTH = 2;

    public const LIMIT = 20;

    public const FETCH = 60;

    public const MAX_LENGTH = 64;

    /** Spalten, die das Konto als gesperrt/deaktiviert markieren könnten (nur genutzt, wenn das Panel sie hat) */
    public const DISABLED_COLUMNS = ['suspended', 'is_suspended', 'disabled', 'is_disabled'];

    /** Nur diese Spalten werden je gelesen – die E-Mail-Adresse ist absichtlich nicht dabei */
    public const COLUMNS = ['id', 'username'];

    /** Eingabe säubern: null = zu kurz (dann wird gar nicht gesucht) */
    public static function normalize(?string $term): ?string
    {
        $term = preg_replace('/\s+/u', ' ', (string) $term) ?? '';
        $term = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $term) ?? '');
        if (function_exists('mb_substr')) {
            $term = mb_substr($term, 0, self::MAX_LENGTH);
            $len = mb_strlen($term);
        } else {
            $term = substr($term, 0, self::MAX_LENGTH);
            $len = strlen($term);
        }

        return $len >= self::MIN_LENGTH ? $term : null;
    }

    /** LIKE-Muster ohne Platzhalter aus der Eingabe (siehe Kopf: %, _ und \ → _) */
    public static function likePattern(string $term): string
    {
        return '%' . strtr($term, ['\\' => '_', '%' => '_', '_' => '_']) . '%';
    }

    /** Vergleichs-Operator je Datenbank: PostgreSQL vergleicht mit LIKE groß/klein-genau, dort ILIKE */
    public static function operatorFor(?string $driver): string
    {
        return $driver === 'pgsql' ? 'ilike' : 'like';
    }

    /**
     * Konto-IDs, die nie angeboten werden: Besitzer + vorhandene Unterbenutzer (nur positive ganze Zahlen, ohne Doppelte).
     *
     * @param  iterable<mixed>  $subuserIds
     * @return list<int>
     */
    public static function excludedIds(int $ownerId, iterable $subuserIds): array
    {
        $ids = [$ownerId];
        foreach ($subuserIds as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $ids[] = (int) $id;
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        sort($ids);

        return $ids;
    }

    /**
     * Baut die Abfrage auf einem Eloquent-Builder (Platzhalter in den Tests) – nur Eloquent-Methoden, Werte immer gebunden.
     *
     * @param  object  $query  Illuminate\Database\Eloquent\Builder für App\Models\User
     * @param  list<int>  $excludedIds
     * @param  list<string>  $disabledColumns  vorhandene Sperr-Spalten (leer = Panel hat keine)
     */
    public static function apply(object $query, string $term, array $excludedIds, string $operator = 'like', array $disabledColumns = []): object
    {
        $operator = $operator === 'ilike' ? 'ilike' : 'like';
        $query = $query->select(self::COLUMNS)
            ->where('username', $operator, self::likePattern($term));
        if ($excludedIds !== []) {
            $query = $query->whereNotIn('id', array_values(array_map('intval', $excludedIds)));
        }
        foreach ($disabledColumns as $column) {
            if (!in_array($column, self::DISABLED_COLUMNS, true)) {
                continue;   // nur bekannte Spaltennamen, nie etwas von außen
            }
            $query = $query->where(static function ($q) use ($column) {
                $q->whereNull($column)->orWhere($column, false);
            });
        }

        return $query->orderBy('username')->limit(self::FETCH);
    }

    /**
     * Treffer fürs Auswahlfeld: [id => Beschriftung]. Liest nur id, username und (optional) name – nie die E-Mail-Adresse.
     * Genaue Teilstring-Prüfung (ohne Groß/klein) und erst dann die Grenze von 20.
     *
     * @param  iterable<array<string, mixed>|object>  $rows
     * @param  list<int>  $excludedIds  zur Sicherheit noch einmal geprüft
     * @return array<int, string>
     */
    public static function format(iterable $rows, string $term, array $excludedIds = []): array
    {
        $needle = self::lower($term);
        $out = [];
        foreach ($rows as $row) {
            $id = self::field($row, 'id');
            $username = self::field($row, 'username');
            if (!is_numeric($id) || (int) $id <= 0 || !is_string($username) || $username === '') {
                continue;
            }
            $id = (int) $id;
            if (in_array($id, $excludedIds, true) || isset($out[$id])) {
                continue;
            }
            if (!str_contains(self::lower($username), $needle)) {
                continue;
            }
            $out[$id] = self::label($username, self::field($row, 'name'));
            if (count($out) >= self::LIMIT) {
                break;
            }
        }

        return $out;
    }

    /** „benutzername“ oder „benutzername · Anzeigename“ (nur wenn der Anzeigename anders ist und keine E-Mail-Adresse) */
    public static function label(string $username, mixed $name = null): string
    {
        // Ein Benutzername, der wie eine E-Mail-Adresse aussieht, wird gekürzt angezeigt (nur der Teil vor dem @)
        $shown = str_contains($username, '@') ? strstr($username, '@', true) . '@…' : $username;
        $name = is_string($name) ? trim($name) : '';
        if ($name === '' || self::lower($name) === self::lower($username) || str_contains($name, '@')) {
            return $shown;
        }

        return $shown . ' · ' . $name;
    }

    private static function field(mixed $row, string $key): mixed
    {
        if (is_array($row)) {
            return $row[$key] ?? null;
        }
        if (is_object($row)) {
            return $row->{$key} ?? null;
        }

        return null;
    }

    private static function lower(string $s): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s);
    }
}
