<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * Avatar-Anbieter „GhostNode“: Profilbild von der GhostNode-Webseite für Panel-Konten, die über „Mit GhostNode anmelden“
 * verknüpft sind (users.oauth->ghostnode = OIDC-„sub“ = Konto-Nummer der Webseite, wie beim Superuser-Abgleich).
 * Die Adressen (signiert, mit Version) schreibt das Root-Script nach storage/app/ghostnode-avatars.json, sobald sich ein Bild
 * ändert – das Panel fragt die Webseite dafür nie selbst. Nicht verknüpfte Konten: null → Panel-Standard (Initialen).
 */

namespace GhostNode\Avatars\Avatar;

use App\Extensions\Avatar\AvatarSchemaInterface;
use App\Models\User;

class GhostNodeAvatarSchema implements AvatarSchemaInterface
{
    /** @var array{base: string, users: array<string, string>}|null */
    private static ?array $map = null;

    public function getId(): string
    {
        return 'ghostnode';
    }

    public function getName(): string
    {
        return 'GhostNode';
    }

    public function get(User $user): ?string
    {
        $sub = (string) (($user->oauth ?? [])['ghostnode'] ?? '');
        if (!preg_match('/^[0-9]{1,12}$/', $sub)) {
            return null;
        }
        $map = self::map();
        $path = $map['users'][$sub] ?? '';

        return $path !== '' ? $map['base'] . $path : null;
    }

    /** Zuordnung aus der Datei des Root-Scripts – streng geprüft (nur https-Basis, nur avatar.php-Pfade) */
    private static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        self::$map = ['base' => '', 'users' => []];
        $raw = @file_get_contents(storage_path('app/ghostnode-avatars.json'));
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($d) || ($d['v'] ?? 0) !== 1 || !is_string($d['base'] ?? null) || !preg_match('#^https://[A-Za-z0-9.\-]+(:\d+)?$#', $d['base'])) {
            return self::$map;
        }
        $users = [];
        foreach ((array) ($d['users'] ?? []) as $sub => $path) {
            if (preg_match('/^[0-9]{1,12}$/', (string) $sub) && is_string($path) && preg_match('#^/avatar\.php\?u=[0-9]{1,12}&s=[0-9]{2,3}&v=[0-9a-z]{1,16}&k=[0-9a-f]{16}$#', $path)) {
                $users[(string) $sub] = $path;
            }
        }

        return self::$map = ['base' => $d['base'], 'users' => $users];
    }
}
