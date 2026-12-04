<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * Meldet den Avatar-Anbieter „GhostNode“ beim Panel an – eigene Umsetzung.
 * Erweiterungspunkt von Pelican v1.0.0-rc.4 (nur gelesen): app/Extensions/Avatar/AvatarService.php (register(), getActiveSchema()),
 * app/Providers/Extensions/AvatarServiceProvider.php (Singleton, Anbieter aus config panel.filament.avatar-provider =
 * FILAMENT_AVATAR_PROVIDER). Das Root-Script setzt FILAMENT_AVATAR_PROVIDER=ghostnode und FILAMENT_UPLOADABLE_AVATARS=false:
 * GhostNode ist die einzige Quelle, im Panel hochgeladene Bilder gelten nicht.
 * Fehlt der Erweiterungspunkt in einer anderen Panel-Fassung, macht das Plugin nichts (das Panel startet trotzdem).
 */

namespace GhostNode\Avatars\Providers;

use App\Extensions\Avatar\AvatarSchemaInterface;
use App\Extensions\Avatar\AvatarService;
use GhostNode\Avatars\Avatar\GhostNodeAvatarSchema;
use Illuminate\Support\ServiceProvider;

class GhostNodeAvatarsPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        if (!class_exists(AvatarService::class) || !interface_exists(AvatarSchemaInterface::class) || !method_exists(AvatarService::class, 'register')) {
            return;
        }

        $add = static fn (AvatarService $service) => $service->register(new GhostNodeAvatarSchema());
        if ($this->app->resolved(AvatarService::class)) {
            $add($this->app->make(AvatarService::class));
        } else {
            $this->app->afterResolving(AvatarService::class, $add);
        }
    }

    public function boot(): void {}
}
