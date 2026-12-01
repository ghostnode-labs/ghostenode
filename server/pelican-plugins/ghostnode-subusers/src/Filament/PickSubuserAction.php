<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * „Vorhandenes Konto hinzufügen“ auf der Seite Server → Benutzer – eigene Umsetzung für GhostNode Labs.
 *
 * Recherche (nur gelesen, nichts übernommen): Pelican Panel v1.0.0-rc.4 (AGPL-3.0) –
 * app/Filament/Server/Resources/Subusers/SubuserResource.php (Aufbau der Rechte-Reiter, damit die Häkchen dieselben sind),
 * app/Services/Subusers/SubuserCreationService.php (wird unverändert benutzt: Prüfungen, Ereignis SubUserAdded → Wings),
 * app/Traits/Filament/CanCustomizeHeaderActions.php (Erweiterungspunkt); Aufbau eines Server-Plugins aus
 * github.com/pelican-dev/plugins (mclogs-uploader: Kopf-Aktion über einen ServiceProvider); Filament v5.11 –
 * Filament\Forms\Components\Select (searchable, getSearchResultsUsing, searchDebounce; Beschriftungen werden escaped).
 *
 * Sicherheit:
 *  - sichtbar und ausführbar nur mit Pelicans eigenem Recht „user.create“ auf genau diesem Server (Besitzer, Unterbenutzer
 *    mit dem Recht oder Root-Admin – User::can() → checkPermission); beim Absenden wird das noch einmal geprüft.
 *  - Suche nur über SubuserCandidateSearch: ≥ 2 Zeichen, ≤ 20 Treffer, ohne Besitzer/vorhandene Unterbenutzer, nur Eloquent.
 *  - Die E-Mail-Adresse des gewählten Kontos wird NUR serverseitig gelesen, um Pelicans eigenen Dienst aufzurufen
 *    (der erwartet eine E-Mail-Adresse) – sie wird nie an den Browser geschickt.
 */

namespace GhostNode\Subusers\Filament;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Facades\Activity;
use App\Filament\Server\Resources\Subusers\SubuserResource;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;
use App\Services\Subusers\SubuserCreationService;
use Exception;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Set;
use GhostNode\Subusers\Support\SubuserCandidateSearch;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PickSubuserAction extends Action
{
    /** Feldname der Auswahl – absichtlich kein Name einer Rechte-Gruppe (es gibt die Gruppe „user“) */
    public const FIELD = 'ghostnode_pick_user';

    public static function getDefaultName(): ?string
    {
        return 'ghostnode_pick_subuser';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn () => trans('ghostnode-subusers::picker.button'));
        $this->icon(TablerIcon::UserSearch);
        $this->color('gray');
        $this->modalHeading(fn () => trans('ghostnode-subusers::picker.heading'));
        $this->modalDescription(fn () => trans('ghostnode-subusers::picker.description'));
        $this->modalIcon(TablerIcon::UserSearch);
        $this->modalSubmitActionLabel(fn () => trans('ghostnode-subusers::picker.submit'));
        $this->visible(fn () => self::allowed(self::server()));
        $this->authorize(fn () => self::allowed(self::server()));
        $this->schema(fn () => self::formSchema());
        $this->successNotificationTitle(null);
        $this->failureNotificationTitle(null);
        $this->action(fn (array $data, SubuserCreationService $service) => $this->create($data, $service));
    }

    /** Pelicans eigene Prüfung: darf die angemeldete Person auf diesem Server Unterbenutzer anlegen? */
    public static function allowed(?Server $server): bool
    {
        return $server instanceof Server && (bool) user()?->can(SubuserPermission::UserCreate, $server);
    }

    private static function server(): ?Server
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Server ? $tenant : null;
    }

    /** @return list<int> */
    private static function excludedFor(Server $server): array
    {
        return SubuserCandidateSearch::excludedIds(
            (int) $server->owner_id,
            Subuser::query()->where('server_id', $server->id)->pluck('user_id')->all()
        );
    }

    /** @return list<string> vorhandene Sperr-Spalten der users-Tabelle (Pelican v1.0.0-rc.4: keine) */
    private static function disabledColumns(): array
    {
        static $cols = null;
        if ($cols === null) {
            $cols = [];
            foreach (SubuserCandidateSearch::DISABLED_COLUMNS as $col) {
                try {
                    if (Schema::hasColumn((new User())->getTable(), $col)) {
                        $cols[] = $col;
                    }
                } catch (Throwable) {
                    // Schema nicht lesbar → ohne Sperr-Filter (Pelican selbst kennt keine gesperrten Konten)
                }
            }
        }

        return $cols;
    }

    /** @return array<int, string> */
    public static function search(?Server $server, ?string $term): array
    {
        $term = SubuserCandidateSearch::normalize($term);
        if ($term === null || !self::allowed($server)) {
            return [];
        }
        $excluded = self::excludedFor($server);
        $query = SubuserCandidateSearch::apply(
            User::query(),
            $term,
            $excluded,
            SubuserCandidateSearch::operatorFor(User::query()->getConnection()->getDriverName()),
            self::disabledColumns(),
        );
        $rows = $query->get()->map(fn (User $u) => [
            'id' => $u->id,
            'username' => $u->username,
            'name' => $u->getFilamentName(),
        ]);

        return SubuserCandidateSearch::format($rows, $term, $excluded);
    }

    /** Rechte-Reiter wie in Pelicans eigenem Dialog (gleiche Gruppen, Häkchen, Beschreibungen) */
    private static function formSchema(): array
    {
        $tabs = [];
        $all = [];
        foreach (Subuser::allPermissionData() as $data) {
            if ($data['hidden']) {
                continue;
            }
            $options = [];
            $descriptions = [];
            foreach ($data['permissions'] as $permission) {
                $options[$permission] = str($permission)->headline();
                $descriptions[$permission] = trans($data['translation_prefix'] . '.' . $data['name'] . '_' . str($permission)->replace('-', '_'));
                $all[$data['name']][] = $permission;
            }
            $tabs[] = Tab::make($data['name'])
                ->label(trans($data['translation_prefix'] . '.' . $data['name'] . '_title'))
                ->schema([
                    Section::make()
                        ->description(trans($data['translation_prefix'] . '.' . $data['name'] . '_desc'))
                        ->icon($data['icon'])
                        ->contained(false)
                        ->schema([
                            CheckboxList::make($data['name'])
                                ->hiddenLabel()
                                ->bulkToggleable()
                                ->columns(2)
                                ->options($options)
                                ->descriptions($descriptions),
                        ]),
                ]);
        }

        return [
            Grid::make()
                ->columnSpanFull()
                ->columns(['default' => 1, 'sm' => 1, 'md' => 5, 'lg' => 6])
                ->schema([
                    Select::make(self::FIELD)
                        ->label(fn () => trans('ghostnode-subusers::picker.user'))
                        ->inlineLabel()
                        ->required()
                        ->searchable()
                        ->native(false)
                        ->allowHtml(false)
                        ->searchDebounce(400)
                        ->optionsLimit(SubuserCandidateSearch::LIMIT)
                        ->searchPrompt(fn () => trans('ghostnode-subusers::picker.prompt'))
                        ->searchingMessage(fn () => trans('ghostnode-subusers::picker.searching'))
                        ->noSearchResultsMessage(fn () => trans('ghostnode-subusers::picker.none'))
                        ->getSearchResultsUsing(fn (?string $search) => self::search(self::server(), $search))
                        ->getOptionLabelUsing(function ($value): ?string {
                            if (!is_numeric($value)) {
                                return null;
                            }
                            $u = User::query()->select(SubuserCandidateSearch::COLUMNS)->whereKey((int) $value)->first();

                            return $u ? SubuserCandidateSearch::label((string) $u->username) : null;
                        })
                        ->columnSpan(['default' => 1, 'sm' => 1, 'md' => 4, 'lg' => 5]),
                    Actions::make([
                        Action::make('exclude_assignAll')
                            ->label(trans('server/user.assign_all'))
                            ->action(function (Set $set) use ($all) {
                                foreach ($all as $key => $value) {
                                    $set($key, array_values(array_unique($value)));
                                }
                            }),
                    ])->columnSpan(['default' => 1, 'sm' => 1, 'md' => 1, 'lg' => 1]),
                    Tabs::make()->columnSpanFull()->schema($tabs),
                ]),
        ];
    }

    /** @param array<string, mixed> $data */
    private function create(array $data, SubuserCreationService $service): mixed
    {
        $server = self::server();
        if (!self::allowed($server)) {   // noch einmal: Rechte können sich seit dem Öffnen geändert haben
            return $this->failNotice(trans('ghostnode-subusers::picker.denied'));
        }

        $id = $data[self::FIELD] ?? null;
        $excluded = self::excludedFor($server);
        $target = is_numeric($id) ? User::query()->whereKey((int) $id)->first() : null;
        if (!$target instanceof User || in_array((int) $target->id, $excluded, true)) {
            return $this->failNotice(trans('ghostnode-subusers::picker.invalid'));
        }
        foreach (self::disabledColumns() as $col) {
            if ($target->getAttribute($col)) {
                return $this->failNotice(trans('ghostnode-subusers::picker.invalid'));
            }
        }

        // gleiche Rechte-Liste wie Pelicans eigener Dialog: Gruppe.Recht + immer websocket.connect
        $permissions = collect($data)
            ->forget(self::FIELD)
            ->filter(fn ($v) => is_array($v))
            ->flatMap(fn ($permissions, $key) => collect($permissions)->map(fn ($permission) => "$key.$permission"))
            ->push(SubuserPermission::WebsocketConnect->value)
            ->unique()
            ->values()
            ->all();

        try {
            // Pelicans eigener Dienst (prüft Besitzer/Doppelte, filtert Rechte auf die eigenen, löst SubUserAdded aus)
            $subuser = $service->handle($server, strtolower((string) $target->email), $permissions);

            // gleiches Aktivitäts-Ereignis wie Pelicans eigener Dialog (die Panel-Übersetzung nutzt :email)
            Activity::event('server:subuser.create')
                ->subject($subuser->user)
                ->property([
                    'email' => $subuser->user->email,
                    'permissions' => $permissions,
                    'via' => 'ghostnode-subusers',
                ]);
        } catch (Exception $exception) {
            return $this->failNotice($exception->getMessage(), false);
        }

        Notification::make()
            ->title(trans('server/user.notification_add'))
            ->success()
            ->send();

        $this->success();

        return redirect(SubuserResource::getUrl(tenant: $server));
    }

    /** Fehler melden; $keepOpen = Dialog offen lassen (Auswahl ungültig), sonst wie Pelicans Dialog schließen */
    private function failNotice(string $body, bool $keepOpen = true): null
    {
        Notification::make()
            ->title(trans('server/user.notification_failed'))
            ->body($body)
            ->danger()
            ->send();
        $this->failure();
        if ($keepOpen) {
            $this->halt();
        }

        return null;
    }
}
