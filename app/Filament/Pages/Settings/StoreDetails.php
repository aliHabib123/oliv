<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Pages\HomeScreen;
use App\Models\Tenant;
use App\Services\CategorySyncService;
use App\Services\Shopify\ShopifyStorefrontService;
use App\Support\ClientTime;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

class StoreDetails extends AppConfigurationPage
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Store details';

    protected static ?string $title = 'Store details';

    protected static ?string $slug = 'store-details';

    protected static ?int $navigationSort = 2;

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
            'basic.use_multiple_home_layouts',
            'basic.show_level_0_tabs',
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

    /** The ETA is localized text ({en, ar|null}) or nothing: no English means no strip. */
    protected function prepareForStorage(array $state): array
    {
        $eta = Arr::get($state, 'store.delivery_eta_text');
        $en = trim((string) ($eta['en'] ?? ''));
        $ar = trim((string) ($eta['ar'] ?? ''));

        Arr::set($state, 'store.delivery_eta_text', $en === '' ? null : ['en' => $en, 'ar' => $ar === '' ? null : $ar]);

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
                            ->placeholder('123 Fashion Street, City, Country')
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
                    ->columns(2)
                    ->schema([
                        TextInput::make('store.delivery_eta_text.en')
                            ->label('Delivery time (English)')
                            ->maxLength(60)
                            ->placeholder('e.g., Delivery in 60 minutes')
                            ->required(fn (Get $get): bool => filled($get('store.delivery_eta_text.ar')))
                            ->validationMessages(['required' => 'Add the English text too; the app shows it when there\'s no Arabic.']),

                        TextInput::make('store.delivery_eta_text.ar')
                            ->label('Delivery time (Arabic)')
                            ->maxLength(60)
                            ->extraInputAttributes(['dir' => 'rtl'])
                            ->placeholder('مثلاً: التوصيل خلال 60 دقيقة')
                            ->helperText('Optional. Shoppers using Arabic see the English text when this is empty.'),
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
                        TextInput::make('static_pages.privacy_policy')
                            ->label('Privacy policy')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://yoursite.com/privacy-policy'),

                        TextInput::make('static_pages.return_policy')
                            ->label('Return policy')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://yoursite.com/return-policy'),

                        TextInput::make('static_pages.shipping_policy')
                            ->label('Shipping policy')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://yoursite.com/shipping-policy'),

                        TextInput::make('static_pages.payment_policy')
                            ->label('Payment policy')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://yoursite.com/payment-policy'),

                        TextInput::make('static_pages.about_us')
                            ->label('About us')
                            ->url()
                            ->maxLength(255)
                            ->placeholder('https://yoursite.com/about-us'),

                        self::pageLink('static_pages.terms_and_conditions', 'Terms and conditions', 'terms'),
                        self::pageLink('static_pages.faq', 'FAQ', 'faq'),
                        self::pageLink('static_pages.contact_us', 'Contact us', 'contact'),
                    ]),

                Section::make('Categories and brands')
                    ->description('How shoppers browse your catalog. Main categories come from the "flutter-menu" menu in Shopify.')
                    ->schema([
                        Checkbox::make('basic.show_brands')
                            ->label('Show brands')
                            ->helperText('Shoppers can browse by brand.')
                            ->default(true),

                        Checkbox::make('basic.show_level_0_tabs')
                            ->label('Show main category tabs')
                            ->helperText('A tab for each main category at the top of the app.')
                            ->default(true),

                        Checkbox::make('basic.show_category_selection_screen')
                            ->label('Show category selection screen')
                            ->helperText('Shoppers pick a main category when they open the app.')
                            ->default(true),

                        Checkbox::make('basic.use_multiple_home_layouts')
                            ->label('Give each category its own home screen tab')
                            ->helperText('Shoppers see a different home screen for each main category.')
                            ->default(false)
                            ->live()
                            ->hintAction(
                                Action::make('setUpHomeTabs')
                                    ->label('Set up tabs')
                                    ->url(fn (): string => HomeScreen::getUrl())
                                    ->visible(fn (Get $get): bool => (bool) $get('basic.use_multiple_home_layouts')),
                            ),

                        Actions::make([
                            Action::make('syncMainCategories')
                                ->label('Sync main categories from Shopify')
                                ->icon('heroicon-o-arrow-path')
                                ->color('gray')
                                ->action(fn () => $this->syncMainCategories()),
                        ]),
                    ]),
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

    public function syncMainCategories(): void
    {
        $tenant = $this->tenant();

        $shopifyService = new ShopifyStorefrontService;

        try {
            $menu = $shopifyService->getMenuByHandle($tenant, 'flutter-menu');

            if (! $menu) {
                Notification::make()
                    ->title('Menu not found')
                    ->body('Your Shopify store has no menu called "flutter-menu". Create it in Shopify Admin > Navigation, then sync again.')
                    ->danger()
                    ->send();

                return;
            }

            if (empty($menu['items'])) {
                Notification::make()
                    ->title('Menu is empty')
                    ->body('The "flutter-menu" menu has no items. Add your main collections to it in Shopify, then sync again.')
                    ->warning()
                    ->send();

                return;
            }

            $result = (new CategorySyncService($shopifyService))->syncCategories($tenant);

            if ($result['success']) {
                Notification::make()
                    ->title('Categories synced')
                    ->body($result['message'].' Now set up a home screen tab for each category.')
                    ->success()
                    ->send();

                $this->redirect(HomeScreen::getUrl());
            } else {
                Notification::make()
                    ->title('Sync failed')
                    ->body($result['message'])
                    ->danger()
                    ->send();
            }
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Sync failed')
                ->body('Couldn\'t reach Shopify: '.$e->getMessage())
                ->danger()
                ->send();
        }
    }
}
