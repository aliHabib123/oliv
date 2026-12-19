<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Commerce\Exceptions\CommerceException;
use BackedEnum;
use Closure;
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
 * Card 9.2: the languages the client's app offers (ClientLanguages). The store's published languages
 * that the app can show, each with an on/off switch, and the default language; the ones the app can't
 * show yet are listed greyed out. "Refresh from the store" reads the store's list again. Turning a
 * language off keeps its text; at least one language is on and the default is always on. Owners and
 * admins only, like every settings page; staff edit the same on the Client form.
 *
 * Form state: languages.{code} => bool for each language that can be switched, default_language.
 */
class Languages extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-language';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS;

    protected static ?string $navigationLabel = 'Languages';

    protected static ?string $title = 'Languages';

    protected static ?string $slug = 'languages';

    protected static ?int $navigationSort = 9;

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
        return 'The languages shoppers can pick in your app. Every text you write has a field for each language that is on.';
    }

    public function mount(): void
    {
        if (NavigationGroups::isStaff()) {
            $this->redirect(TenantResource::getUrl());

            return;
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

        // The switches are drawn from the store's list, which a refresh may have changed.
        $this->cacheSchema('form', null);
        $this->data = [];

        $this->form->fill([
            'languages' => collect(ClientLanguages::choices($tenant))
                ->filter(fn (array $choice): bool => $choice['supported'])
                ->mapWithKeys(fn (array $choice): array => [$choice['code'] => $choice['on']])
                ->all(),
            'default_language' => $tenant->defaultLanguage(),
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
        $tenant = $this->tenant();

        try {
            $offersOne = app(ClientLanguages::class)->refresh($tenant);
        } catch (CommerceException) {
            Notification::make()->danger()->title('Your store can\'t be reached')
                ->body('Check that your store is connected on Setup, then try again in a minute.')->send();

            return;
        }

        $this->fillForm();

        if (! $offersOne) {
            Notification::make()->warning()->title('Your store publishes none of the languages the app can show yet')
                ->body('Your app keeps the languages it has.')->send();

            return;
        }

        Notification::make()->success()->title('Languages read from your store')
            ->body('New languages start off. Turn on the ones you want, then save.')->send();
    }

    public function save(): void
    {
        $tenant = $this->tenant();
        $state = $this->form->getState();
        $on = array_keys(array_filter((array) ($state['languages'] ?? [])));
        $default = (string) ($state['default_language'] ?? '');

        // In the page's order (the store's); only languages the page offers.
        $codes = array_values(array_filter(
            array_column(ClientLanguages::choices($tenant), 'code'),
            fn (string $code): bool => in_array($code, $on, true) || $code === $default,
        ));

        try {
            ClientLanguages::allow($tenant, $codes, $default);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title('Not saved')->body($exception->getMessage())->send();

            return;
        }

        $this->fillForm();

        Notification::make()->success()->title('Languages saved')->send();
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
                        ->keyBindings(['mod+s']),
                ])->key('form-actions'),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        $tenant = $this->tenant();
        $choices = ClientLanguages::choices($tenant);
        $isDefault = fn (string $code): Closure => fn (Get $get): bool => $get('default_language') === $code;

        $switches = [];

        foreach ($choices as $choice) {
            $code = $choice['code'];

            $toggle = Toggle::make("languages.{$code}")
                ->label($choice['name'])
                ->extraAttributes(['lang' => $code, 'data-language' => $code]);

            if (! $choice['supported']) {
                $switches[] = $toggle->default(false)->disabled()->dehydrated(false)
                    ->helperText('Not supported in the app yet');

                continue;
            }

            $switches[] = $toggle->live()
                // The default language is always on.
                ->disabled($isDefault($code))
                ->helperText(fn (Get $get): ?string => match (true) {
                    $get('default_language') === $code => 'Default language: always on',
                    ! $choice['published'] => 'Your store doesn\'t publish this language',
                    default => null,
                });
        }

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Languages in your app')
                    ->description('Your store\'s languages. Turn on the ones shoppers can pick. Turning a language off keeps the text you wrote in it, ready for when you turn it back on.')
                    ->schema([
                        Text::make('Your store\'s languages haven\'t been read yet. Press "Refresh from the store" to see them all.')
                            ->visible(fn (): bool => ! is_array($tenant->store_languages)),
                        Grid::make(['default' => 1, 'sm' => 2, 'lg' => 3])->schema($switches),
                    ]),
                Section::make('Default language')
                    ->description('Every text needs this language. Shoppers see it when there is no text in their language.')
                    ->schema([
                        Select::make('default_language')
                            ->label('Default language')
                            ->hiddenLabel()
                            ->options(fn (Get $get): array => collect($choices)
                                ->filter(fn (array $choice): bool => $choice['supported'] && ((bool) $get("languages.{$choice['code']}") || $get('default_language') === $choice['code']))
                                ->mapWithKeys(fn (array $choice): array => [$choice['code'] => $choice['name']])
                                ->all())
                            ->required()
                            ->selectablePlaceholder(false)
                            ->live()
                            // A new default is turned on with it.
                            ->afterStateUpdated(fn (?string $state, Set $set) => $state ? $set("languages.{$state}", true) : null),
                    ]),
            ]);
    }
}
