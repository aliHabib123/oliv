<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Models\CountrySettings;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\StoreMarketsCheck;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use InvalidArgumentException;
use UnitEnum;

/**
 * Card 9.1: Store details > Countries. The countries the client's store sells to (read on connect and
 * nightly, StoreMarketsCheck), each with an on/off switch and its currency, and the default country
 * (ClientCountries::offer()). Shoppers pick from the ones that are on; any other country is the
 * default. "Refresh from the store" reads the store again. Owners and admins only, like every
 * settings page.
 *
 * Form state: countries.{code} => bool, default_country.
 */
class Countries extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS;

    protected static ?string $navigationParentItem = 'Store details';

    protected static ?string $navigationLabel = 'Countries';

    protected static ?string $title = 'Countries';

    protected static ?string $slug = 'store-details/countries';

    protected static ?int $navigationSort = 3;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    public function getSubheading(): ?string
    {
        return 'The countries shoppers can pick in your app. Prices, currency and payment methods follow the country.';
    }

    public function mount(): void
    {
        if (NavigationGroups::isStaff()) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        // Not read yet (e.g. connected before this page existed): ask the store now.
        if (! ClientCountries::hasStored($this->tenant())) {
            app(StoreMarketsCheck::class)->check($this->tenant());
        }

        $this->fillForm();
    }

    /**
     * The signed-in user's client, from the session on every call, never from component state.
     */
    protected function tenant(): Tenant
    {
        $tenant = auth()->user()?->tenant;

        if (! $tenant instanceof Tenant) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        return $tenant;
    }

    private function fillForm(): void
    {
        $tenant = $this->tenant();
        $offered = ClientCountries::codesOf($tenant);

        // The switches are drawn from the store's list, which a refresh may have changed.
        $this->cacheSchema('form', null);
        $this->data = [];

        $this->form->fill([
            'countries' => collect(ClientCountries::storeCountries($tenant))
                ->mapWithKeys(fn (array $country): array => [$country['code'] => in_array($country['code'], $offered, true)])
                ->all(),
            'default_country' => ClientCountries::defaultOf($tenant),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refreshFromStore')
                ->label('Refresh from the store')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(fn () => $this->refreshFromStore()),
        ];
    }

    public function refreshFromStore(): void
    {
        $markets = app(StoreMarketsCheck::class)->check($this->tenant());

        if ($markets === null) {
            Notification::make()->danger()->title('Your store can\'t be reached')
                ->body('Check that your store is connected on Setup, then try again in a minute. Your app keeps the countries it has.')->send();

            return;
        }

        if ($markets->countries === []) {
            Notification::make()->warning()->title('Your store sells to no country yet')
                ->body('Add your countries to your store\'s markets, then refresh. Your app keeps the countries it has.')->send();

            return;
        }

        $this->fillForm();

        Notification::make()->success()->title('Countries read from your store')
            ->body('New countries start off. Turn on the ones you want, then save.')->send();
    }

    public function save(): void
    {
        $tenant = $this->tenant();
        $state = $this->form->getState();

        try {
            ClientCountries::offer(
                $tenant,
                array_keys(array_filter((array) ($state['countries'] ?? []))),
                (string) ($state['default_country'] ?? ''),
            );
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title('Not saved')->body($exception->getMessage())->send();

            return;
        }

        $this->fillForm();

        Notification::make()->success()->title('Countries saved')->send();
    }

    public function content(Schema $schema): Schema
    {
        // Staff are on their way to the Clients list (mount()); they have no client to show.
        if (NavigationGroups::isStaff()) {
            return $schema;
        }

        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                SchemaActions::make([
                    Action::make('save')
                        ->label('Save')
                        ->submit('save')
                        ->disabled(fn (): bool => ! ClientCountries::hasStored($this->tenant()))
                        ->keyBindings(['mod+s']),
                ])->key('form-actions'),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        $tenant = $this->tenant();
        $countries = ClientCountries::storeCountries($tenant);
        $language = ClientLanguages::defaultOf($tenant);
        $label = fn (array $country): string => ClientCountries::flag($country['code']).' '.ClientCountries::name($country, $language, $tenant);
        $checkedAt = CountrySettings::for($tenant)->store_checked_at;

        $switches = array_map(fn (array $country): Toggle => Toggle::make("countries.{$country['code']}")
            ->label($label($country))
            ->live()
            ->extraAttributes(['data-country' => $country['code']])
            // The default country is always on.
            ->disabled(fn (Get $get): bool => $get('default_country') === $country['code'])
            ->helperText(fn (Get $get): string => $country['currency'].($country['currency_symbol'] && $country['currency_symbol'] !== $country['currency'] ? " ({$country['currency_symbol']})" : '')
                .($get('default_country') === $country['code'] ? ' · Default country: always on' : '')), $countries);

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Countries in your app')
                    ->description('Your store\'s countries and the currency shoppers pay in there, from your store\'s markets. Turn on the ones shoppers can pick. Payment methods that don\'t take a country\'s currency are hidden there.')
                    ->schema([
                        Text::make('Your store\'s countries couldn\'t be read yet. Check that your store is connected, then press "Refresh from the store".')
                            ->visible($countries === []),
                        Text::make(fn (): string => 'Read from your store on '.$checkedAt?->copy()->timezone($tenant->timezoneName())->format('j M Y, H:i').'. Countries you add to your store\'s markets show here by the next morning.')
                            ->color('neutral')
                            ->visible($checkedAt !== null),
                        Grid::make(['default' => 1, 'sm' => 2, 'lg' => 3])->schema($switches),
                    ]),
                Section::make('Default country')
                    ->description('Shoppers start in this country, and the app uses it for anyone in a country that isn\'t on.')
                    ->visible($countries !== [])
                    ->schema([
                        Select::make('default_country')
                            ->label('Default country')
                            ->hiddenLabel()
                            ->options(fn (Get $get): array => collect($countries)
                                ->filter(fn (array $country): bool => (bool) $get("countries.{$country['code']}") || $get('default_country') === $country['code'])
                                ->mapWithKeys(fn (array $country): array => [$country['code'] => $label($country)])
                                ->all())
                            ->required()
                            ->selectablePlaceholder(false)
                            ->live()
                            // A new default is turned on with it.
                            ->afterStateUpdated(fn (?string $state, Set $set) => $state ? $set("countries.{$state}", true) : null),
                    ]),
            ]);
    }
}
