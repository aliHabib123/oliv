<?php

namespace App\Filament\Pages\Settings;

use App\Enums\ShopifyConnectionState;
use App\Filament\Contracts\EditsOneLanguageAtATime;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Pages\Concerns\EditsInLanguages;
use App\Filament\Pages\HomeScreen;
use App\Filament\Schemas\SetupStepNotice;
use App\Filament\Schemas\ShopifyConnection;
use App\Filament\Schemas\StoreReset;
use App\Models\Tenant;
use App\Services\Categories\StoreCategories;
use App\Services\Categories\StoreCategoriesException;
use App\Services\CategorySyncService;
use App\Services\ClientLanguages;
use App\Services\Home\HomeLayoutChoice;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Onboarding\WizardPreview;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepClosed;
use App\Support\ClientTime;
use App\Support\LocalizedText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class StoreDetails extends AppConfigurationPage implements EditsOneLanguageAtATime
{
    use EditsInLanguages;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Store details';

    protected static ?string $title = 'Store details';

    protected static ?string $slug = 'store-details';

    protected static ?int $navigationSort = 2;

    /**
     * Card 10.12: closed after submitting (open again once the app is live). The categories, and the
     * Shopify connection, follow their own steps (categories, shopify).
     */
    protected static ?string $setupStep = 'store_details';

    /**
     * Card 6.16: the category picker. Collections are loaded when the section appears (wire:init),
     * not on every visit to the page. categoryIds are the ticked ones; the list order is the app's order.
     *
     * @var list<array{id: string, title: string, handle: ?string, image_url: ?string}>
     */
    #[Locked]
    public array $categoryCollections = [];

    /** @var list<string> */
    public array $categoryIds = [];

    public bool $categoriesLoaded = false;

    /**
     * Card 8.7: the answer to "How should your Home screen work?", saved with the categories
     * (tenants.home_layout_mode). Null until the section loads: the client's choice or their industry's default.
     */
    public ?string $homeLayoutMode = null;

    public ?string $categoriesError = null;

    public static function fields(): array
    {
        return [
            'contact.email',
            'contact.phone',
            'contact.address',
            'social_media.facebook',
            'social_media.instagram',
            'social_media.twitter',
            'social_media.tiktok',
            'static_pages.privacy_policy',
            'static_pages.return_policy',
            'static_pages.shipping_policy',
            'static_pages.payment_policy',
            'static_pages.about_us',
            'static_pages.terms_and_conditions',
            'static_pages.faq',
            'static_pages.contact_us',
            'addons.whatsapp_chat_number',
            'basic.show_brands',
            'basic.show_category_selection_screen',
            'store.delivery_eta_text',
        ];
    }

    /** Card 3.5: page links added later, stored only when set. */
    private const NEW_PAGES = ['static_pages.terms_and_conditions', 'static_pages.faq', 'static_pages.contact_us'];

    public static function optionalFields(): array
    {
        return ['store.delivery_eta_text', ...self::NEW_PAGES];
    }

    /** The time zone is stored on the client, not in the app config (the app doesn't read it). */
    protected function prepareForForm(array $config): array
    {
        return [...$config, 'timezone' => $this->tenant()->timezoneName()];
    }

    protected function afterSave(array $state): void
    {
        $timezone = $state['timezone'] ?? null;

        if (is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $this->tenant()->forceFill(['timezone' => $timezone])->save();
        }
    }

    /**
     * Every PHP time zone, e.g. "Asia/Dubai" => "Asia/Dubai (GMT+4)".
     *
     * @return array<string, string>
     */
    public static function timezoneOptions(): array
    {
        $options = [];

        foreach (\DateTimeZone::listIdentifiers() as $timezone) {
            $options[$timezone] = str_replace('_', ' ', $timezone).' (GMT'.ClientTime::offset($timezone).')';
        }

        return $options;
    }

    /** The ETA is localized text in the client's default language (others optional) or nothing. */
    protected function prepareForStorage(array $state): array
    {
        $eta = LocalizedText::clean(Arr::get($state, 'store.delivery_eta_text'));
        $default = $this->tenant()->defaultLanguage();

        if ($eta !== null && ! isset($eta[$default])) {
            throw ValidationException::withMessages([
                "data.store.delivery_eta_text.{$default}" => 'Add the text in '.ClientLanguages::nameOf($this->tenant(), $default).' too; the app shows it when there\'s none in the shopper\'s language.',
            ]);
        }

        Arr::set($state, 'store.delivery_eta_text', $eta);

        return $state;
    }

    protected function savedMessage(): string
    {
        return 'Store details saved';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                // Card 10.12: closed after submitting, or reopened by YottoCode.
                $this->setupStepNotice(),

                // Card 6.3: connection state and "Reconnect Shopify"; nothing here is saved with the form.
                ShopifyConnection::make(fn (): Tenant => $this->tenant(), fn (): string => static::getUrl()),

                Section::make('Contact')
                    ->description('How shoppers reach you from the app.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('contact.email')
                            ->label('Email')
                            ->email()
                            ->maxLength(255)
                            ->placeholder('info@example.com'),

                        TextInput::make('contact.phone')
                            ->label('Phone')
                            ->tel()
                            ->maxLength(255)
                            ->placeholder('+1234567890'),

                        Textarea::make('contact.address')
                            ->label('Address')
                            ->maxLength(500)
                            ->rows(3)
                            ->placeholder('123 Main St, City, Country')
                            ->columnSpanFull(),

                        TextInput::make('addons.whatsapp_chat_number')
                            ->label('WhatsApp number')
                            ->tel()
                            ->maxLength(255)
                            ->placeholder('+1234567890')
                            ->helperText('Shoppers can chat with you on WhatsApp from the app.'),
                    ]),

                Section::make('Time zone')
                    ->description('Schedules on your home screen and on the Overview use this time zone.')
                    ->schema([
                        Select::make('timezone')
                            ->label('Time zone')
                            ->options(fn (): array => self::timezoneOptions())
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->in(\DateTimeZone::listIdentifiers())
                            ->default(Tenant::DEFAULT_TIMEZONE),
                    ]),

                Section::make('Delivery')
                    ->description('A short line under the app header, e.g. "Delivery in 60 minutes". Leave it empty to hide it.')
                    ->schema([
                        // Card 9.4: the line in one language at a time.
                        $this->editingLanguageSwitch(),
                        LocalizedTextInput::make('store.delivery_eta_text')
                            ->label('Delivery time')
                            ->maxLength(60)
                            ->tenant(fn (): Tenant => $this->tenant()),
                    ]),

                Section::make('Social media')
                    ->description('Links to your pages, shown in the app.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('social_media.facebook')
                            ->label('Facebook')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://facebook.com/yourpage'),

                        TextInput::make('social_media.instagram')
                            ->label('Instagram')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://instagram.com/yourpage'),

                        TextInput::make('social_media.twitter')
                            ->label('X (Twitter)')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://twitter.com/yourpage'),

                        TextInput::make('social_media.tiktok')
                            ->label('TikTok')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://tiktok.com/@yourpage'),
                    ]),

                Section::make('Policies and pages')
                    ->description('Web pages the app opens when shoppers tap these links.')
                    ->columns(2)
                    ->schema([
                        self::pageLink('static_pages.privacy_policy', 'Privacy policy', 'privacy-policy'),
                        self::pageLink('static_pages.return_policy', 'Return policy', 'return-policy'),
                        self::pageLink('static_pages.shipping_policy', 'Shipping policy', 'shipping-policy'),
                        self::pageLink('static_pages.payment_policy', 'Payment policy', 'payment-policy'),
                        self::pageLink('static_pages.about_us', 'About us', 'about-us'),
                        self::pageLink('static_pages.terms_and_conditions', 'Terms and conditions', 'terms'),
                        self::pageLink('static_pages.faq', 'FAQ', 'faq'),
                        self::pageLink('static_pages.contact_us', 'Contact us', 'contact'),
                    ]),

                // Card 8.7: the same words, list, question and phone as the sign-up step.
                Section::make(HomeLayoutChoice::TITLE)
                    ->description(fn (): string => HomeLayoutChoice::description(HomeLayoutChoice::theme($this->tenant())))
                    ->schema([
                        // Card 10.12: the categories have their own Setup step.
                        SetupStepNotice::make('categories', fn (): Tenant => $this->tenant()),

                        View::make('filament.pages.settings.store-categories')
                            ->viewData(fn (): array => $this->categoryViewData()),

                        Text::make('Changed your category menu in Shopify itself? Press "Update categories from Shopify" to bring those changes in here. You don\'t need this after saving above.')
                            ->color('neutral')
                            ->hidden(fn (): bool => $this->categoriesClosed()),

                        Actions::make([
                            Action::make('syncCategories')
                                ->label('Update categories from Shopify')
                                ->icon('heroicon-o-arrow-path')
                                ->color('gray')
                                ->requiresConfirmation()
                                ->modalHeading('Update categories from Shopify?')
                                ->modalDescription('Use this only if you changed your category menu in Shopify itself. Your categories here will be replaced by what the menu in Shopify has.')
                                ->action(fn () => $this->syncCategories()),
                        ])->hidden(fn (): bool => $this->categoriesClosed()),
                    ]),

                // Tabs at the top of Home, and a Home per category, are the Top-level categories question (card 8.7).
                Section::make('Brands and category screen')
                    ->schema([
                        Checkbox::make('basic.show_brands')
                            ->label('Show brands')
                            ->helperText('Shoppers can browse by brand.')
                            ->default(true),

                        Checkbox::make('basic.show_category_selection_screen')
                            ->label('Show category selection screen')
                            ->helperText('Shoppers pick a top-level category when they open the app.')
                            ->default(true),
                    ]),

                // Card 6.6: danger zone. Only the owner may reset, and not once the app is Live.
                StoreReset::section(fn (): Tenant => $this->tenant()),
            ]);
    }

    private static function pageLink(string $path, string $label, string $slug): TextInput
    {
        return TextInput::make($path)
            ->label($label)
            ->url()
            ->startsWith(['https://'])
            ->validationMessages(['starts_with' => 'Use a secure link that starts with https://.'])
            ->maxLength(255)
            ->placeholder("https://yoursite.com/{$slug}")
            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? $state : null);
    }

    /** Card 10.12: the categories step is closed for the signed-in client user (never for staff). */
    public function categoriesClosed(): bool
    {
        return ! app(SetupEditing::class)->mayEdit(auth()->user(), $this->tenant(), 'categories');
    }

    /** Card 10.12: refuses a change to closed categories, with a notice; true when refused. */
    private function refuseClosedCategories(): bool
    {
        try {
            app(SetupEditing::class)->guard(auth()->user(), $this->tenant(), 'categories');
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return true;
        }

        return false;
    }

    public function syncCategories(): void
    {
        $tenant = $this->tenant();

        if ($this->refuseClosedCategories()) {
            return;
        }

        try {
            // Card 10.12: checked again and run together, so staff closing the step meanwhile wins.
            $result = app(SetupEditing::class)->saving(auth()->user(), $tenant, 'categories', fn (): array => app(CategorySyncService::class)->syncCategories($tenant));

            if ($result['empty'] ?? false) {
                Notification::make()
                    ->title('No categories found')
                    ->body('Your store has no category menu with collections yet, so nothing was changed. Pick your top-level categories above and press "Save top-level categories" instead.')
                    ->warning()
                    ->send();

                return;
            }

            if ($result['success']) {
                Notification::make()
                    ->title('Categories updated')
                    ->body($result['message'])
                    ->success()
                    ->send();

                $this->redirect(HomeScreen::getUrl());
            } else {
                Notification::make()
                    ->title('Update failed')
                    ->body($result['message'])
                    ->danger()
                    ->send();
            }
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Update failed')
                ->body('Couldn\'t reach Shopify: '.$e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function loadCategoryCollections(): void
    {
        $tenant = $this->tenant();

        $this->categoriesError = null;
        $this->homeLayoutMode = HomeLayoutChoice::selected($tenant)->value;

        if ($tenant->shopifyConnectionState() !== ShopifyConnectionState::Connected && $tenant->commercePlatform() === 'shopify') {
            $this->categoriesLoaded = true;
            $this->categoriesError = StoreCategories::RECONNECT_MESSAGE;

            return;
        }

        $service = app(StoreCategories::class);

        try {
            $collections = $service->collections($tenant);
        } catch (StoreCategoriesException $e) {
            $this->categoriesLoaded = true;
            $this->categoriesError = $e->getMessage();

            return;
        }

        // A saved category whose collection no longer exists in the store is left out.
        $saved = array_values(array_intersect($service->selection($tenant), array_column($collections, 'id')));
        $this->categoryCollections = app(WizardPreview::class)->orderCollections($collections, $saved);
        $this->categoryIds = $saved;
        $this->categoriesLoaded = true;
    }

    public function moveCategory(string $id, string $direction): void
    {
        $ids = array_column($this->categoryCollections, 'id');
        $at = array_search($id, $ids, true);
        $to = $direction === 'up' ? $at - 1 : $at + 1;

        if ($at === false || ! isset($this->categoryCollections[$to])) {
            return;
        }

        [$this->categoryCollections[$at], $this->categoryCollections[$to]] = [$this->categoryCollections[$to], $this->categoryCollections[$at]];
    }

    /**
     * Make the ticked collections, in list order, the store's top-level categories, and save the Home layout
     * answer (card 8.7). Nothing is kept if the store refuses.
     */
    public function saveCategories(): void
    {
        $tenant = $this->tenant();

        if ($tenant->storeResetPending()) {
            Notification::make()->danger()->title('Not saved')
                ->body('Your store is being reset. Reload the page once it has finished.')->send();

            return;
        }

        if ($this->refuseClosedCategories()) {
            return;
        }

        // The ticked ids come from the browser: only non-empty strings are used.
        $ticked = array_values(array_filter((array) $this->categoryIds, fn (mixed $id): bool => is_string($id) && $id !== ''));

        $ids = array_values(array_filter(
            array_column($this->categoryCollections, 'id'),
            fn (string $id): bool => in_array($id, $ticked, true),
        ));

        $layout = HomeLayoutChoice::parse($this->homeLayoutMode);

        if ($ids === []) {
            Notification::make()->danger()->title('Top-level categories not saved')
                ->body('Pick at least one collection to use as a top-level category.')->send();

            return;
        }

        try {
            // Card 10.12: checked again and saved together, so staff closing the step meanwhile wins.
            $switched = app(SetupEditing::class)->saving(auth()->user(), $tenant, 'categories', function () use ($tenant, $ids, $layout): bool {
                app(StoreCategories::class)->save($tenant, $ids);

                // The industry's default is stored as null, so the client keeps following their industry. A new
                // layout is a draft until the client publishes it in the Home screen editor (card 8.8).
                return $layout !== null && app(HomeLayoutSwitch::class)->choose($tenant, $layout);
            });
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return;
        } catch (StoreCategoriesException $e) {
            Notification::make()->danger()->title('Top-level categories not saved')
                ->body($e->getMessage().' Your categories are unchanged.')->send();

            return;
        }

        $this->categoryIds = $ids;

        $notification = Notification::make()->success()->title('Top-level categories saved');

        if ($switched) {
            $notification
                ->body('Your app and your store now use these categories. Shoppers keep seeing your current Home screen until you publish the new layout.')
                ->actions([Action::make('openHome')->label('Open Home screen')->url(HomeScreen::getUrl())]);
        } else {
            $notification->body('Your app and your store now use these categories and this Home screen.');
        }

        $notification->send();
    }

    /** @return array<string, mixed> */
    private function categoryViewData(): array
    {
        $tenant = $this->tenant();
        $preview = app(WizardPreview::class);
        $theme = HomeLayoutChoice::theme($tenant);
        $layout = HomeLayoutChoice::parse($this->homeLayoutMode) ?? HomeLayoutChoice::selected($tenant);

        return [
            'categoriesLoaded' => $this->categoriesLoaded,
            // Card 10.12: shown read-only while the categories step is closed.
            'categoriesClosed' => $this->categoriesClosed(),
            'categoriesError' => $this->categoriesError,
            'categoryCollections' => $this->categoryCollections,
            'layout' => $layout->value,
            'layoutOptions' => HomeLayoutChoice::options($theme),
            'categoryPreview' => $preview->topCategories(
                $tenant,
                $preview->categories($this->categoryCollections, array_values(array_filter((array) $this->categoryIds, 'is_string'))),
                $layout,
            ),
        ];
    }

    /** Card 9.4: the client whose languages the "Editing:" switch offers. */
    protected function languagesClient(): ?Tenant
    {
        $tenant = auth()->user()?->tenant;

        return $tenant instanceof Tenant ? $tenant : null;
    }
}
