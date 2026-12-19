<?php

namespace App\Filament\Pages;

use App\Enums\AppPlatform;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Filament\Widgets\StaffAppStates;
use App\Models\Tenant;
use App\Services\Apps\AppsBoard;
use App\Services\Apps\SetupProgress;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

/**
 * Card 10.5: staff's view of every client's app. Tiles count clients per state (AppsBoard::TILES;
 * a tile opens the list filtered to it); the list shows each client's Setup progress, both
 * platforms' states and how long they have been in them, and last activity. Rows open the client.
 */
class Apps extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?string $navigationLabel = 'Apps';

    protected static ?string $title = 'Apps';

    protected static ?string $slug = 'apps';

    // After Clients (-1), before the staff groups.
    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.apps';

    /** The tiles link here with a filter (?filters[state][value]=building). */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    /** @var array<int, array{done: int, total: int, percent: int, missing: list<string>}>|null */
    private ?array $setupProgress = null;

    public static function canAccess(): bool
    {
        return NavigationGroups::isStaff();
    }

    public function getSubheading(): ?string
    {
        return 'Where each client\'s app stands on iOS and Android. A client with one platform ahead counts in both tiles.';
    }

    protected function getHeaderWidgets(): array
    {
        return [StaffAppStates::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(AppsBoard::query())
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Client')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),
                TextColumn::make('setup')
                    ->label('Setup')
                    ->state(fn (Tenant $record): string => $this->setupFor($record)['percent'].'%')
                    ->description(fn (Tenant $record): ?string => $this->missingText($record))
                    ->wrap(),
                ...array_map(fn (AppPlatform $platform): TextColumn => $this->platformColumn($platform), AppPlatform::cases()),
                TextColumn::make('last_activity')
                    ->label('Last activity')
                    ->state(fn (Tenant $record) => AppsBoard::lastActivity($record))
                    ->since()
                    ->dateTimeTooltip()
                    ->placeholder('None yet'),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('State')
                    ->options(array_map(fn (array $tile): string => $tile['label'], AppsBoard::TILES))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) && isset(AppsBoard::TILES[$data['value']])
                        ? AppsBoard::whereInStates($query, AppsBoard::TILES[$data['value']]['states'])
                        : $query),
                Filter::make('stuck')
                    ->label('Stuck more than '.AppsBoard::STUCK_AFTER_DAYS.' days')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => AppsBoard::whereStuck($query)),
            ])
            ->recordUrl(fn (Tenant $record): string => TenantResource::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading('No clients match')
            ->emptyStateDescription('Change or clear the filters to see more clients.');
    }

    private function platformColumn(AppPlatform $platform): TextColumn
    {
        $state = fn (Tenant $record): array => AppsBoard::platform($record, $platform);

        return TextColumn::make($platform->value.'_state')
            ->label($platform->label('en'))
            ->badge()
            ->formatStateUsing(fn (Tenant $record): string => $state($record)['status']->label('en', $platform))
            ->color(fn (Tenant $record): string => $state($record)['status']->color())
            ->description(function (Tenant $record) use ($state): string {
                $current = $state($record);
                $days = $current['days'] === 1 ? '1 day' : "{$current['days']} days";

                return $current['stuck'] ? "{$days}, stuck" : $days;
            })
            ->extraAttributes(fn (Tenant $record): array => ['data-stuck' => $state($record)['stuck'] ? 'true' : 'false']);
    }

    private function missingText(Tenant $record): ?string
    {
        $missing = $this->setupFor($record)['missing'];

        return $missing === [] ? 'Every step done' : 'Missing: '.Str::limit(implode(', ', $missing), 120);
    }

    /** @return array{done: int, total: int, percent: int, missing: list<string>} */
    private function setupFor(Tenant $record): array
    {
        // One cache read for the whole page of clients (SetupProgress).
        if ($this->setupProgress === null) {
            $records = $this->getTableRecords();
            $this->setupProgress = app(SetupProgress::class)->forTenants($records instanceof Collection ? $records : $records->getCollection());
        }

        return $this->setupProgress[$record->id] ??= app(SetupProgress::class)->forTenants([$record])[$record->id];
    }
}
