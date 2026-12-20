<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\NewBuildNotice;
use App\Filament\Schemas\SetupStepNotice;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\Push\Firebase\FirebaseFiles;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepClosed;
use App\Services\SignIn\OwnSignIn;
use App\Services\SignIn\StoreSignInCheck;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Throwable;
use UnitEnum;

/**
 * Card 8.12: how shoppers sign in to the client's app (SignInSettings). A store with its own sign-in
 * page (checked on connect and nightly, StoreSignInCheck) shows "Your store's sign-in", read-only,
 * with the client id the app needs from it and how to switch Google and Apple on in Shopify (Ali,
 * 19 Dec: no buttons of ours there); any other store gets our Google and Apple sign-in form.
 * Each with a step-by-step guide. Owners and admins only, like every settings page.
 *
 * The Apple private key is stored encrypted and never sent back to the page: its field is always
 * empty, and leaving it empty keeps the saved key. Google can't be on without Apple (OwnSignIn).
 */
class SignInOptions extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS;

    protected static ?string $navigationLabel = 'Sign-in options';

    protected static ?string $title = 'Sign-in options';

    protected static ?string $slug = 'sign-in-options';

    protected static ?int $navigationSort = 8;

    public ?array $data = [];

    /** Read once per request; forgotten after a save or a store check. */
    private ?SignInSettings $settings = null;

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
        return 'How shoppers sign in to your app.';
    }

    public function mount(): void
    {
        if (NavigationGroups::isStaff()) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        // Not checked yet (e.g. connected before this page existed): ask the store now.
        if ($this->settings()->path() === null) {
            app(StoreSignInCheck::class)->check($this->tenant());
            $this->settings = null;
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

    protected function settings(): SignInSettings
    {
        return $this->settings ??= SignInSettings::for($this->tenant());
    }

    private function fillForm(): void
    {
        $settings = $this->settings();

        $this->form->fill([
            'store_client_id' => $settings->store_client_id,
            'google_enabled' => $settings->google_enabled ?? false,
            'google_ios_client_id' => $settings->google_ios_client_id,
            'google_android_client_id' => $settings->google_android_client_id,
            'google_web_client_id' => $settings->google_web_client_id,
            'apple_enabled' => $settings->apple_enabled ?? false,
            'apple_services_id' => $settings->apple_services_id,
            'apple_team_id' => $settings->apple_team_id,
            'apple_key_id' => $settings->apple_key_id,
            // Suggested from the Android Firebase file staff saved, until the client saves one.
            'android_package' => $settings->android_package ?? $this->firebasePackage(),
            // Never sent to the page.
            'apple_private_key' => null,
        ]);
    }

    /** Card 10.12: sign-in goes into the build; closed after submitting, for the client (never staff). */
    public function stepClosed(): bool
    {
        return ! NavigationGroups::isStaff() && ! app(SetupEditing::class)->mayEdit(auth()->user(), $this->tenant(), 'sign_in');
    }

    /** Card 10.12: refuses a change while the step is closed, with a notice; true when refused. */
    private function refuseClosed(): bool
    {
        try {
            app(SetupEditing::class)->guard(auth()->user(), $this->tenant(), 'sign_in');
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return true;
        }

        return false;
    }

    /** Card 10.12: every field is read-only while the step is closed. */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->disabled(fn (): bool => $this->stepClosed());
    }

    /**
     * The form is built here (InteractsWithForms builds it from getForms(), which skips defaultForm()),
     * so the read-only rule above applies.
     *
     * @return array<string, Schema>
     */
    protected function getForms(): array
    {
        return ['form' => $this->form($this->defaultForm($this->makeSchema()))];
    }

    public function save(): void
    {
        if ($this->refuseClosed()) {
            return;
        }

        $settings = $this->settings();
        $path = $settings->path();

        if ($path === null) {
            Notification::make()->danger()->title('Not saved')
                ->body('We couldn\'t check your store yet. Press "Check my store again", or check your store is connected.')->send();

            return;
        }

        $state = $this->form->getState();

        if ($path === SignInSettings::PATH_STORE) {
            $settings->store_client_id = self::text($state['store_client_id'] ?? null);
        } else {
            $settings->google_enabled = (bool) ($state['google_enabled'] ?? false);
            $settings->apple_enabled = (bool) ($state['apple_enabled'] ?? false);

            // Fields hidden while a provider is off keep what was saved.
            foreach (['google_ios_client_id', 'google_android_client_id', 'google_web_client_id', 'apple_services_id', 'apple_team_id', 'apple_key_id', 'android_package'] as $column) {
                if (array_key_exists($column, $state)) {
                    $settings->{$column} = self::text($state[$column]);
                }
            }

            if (filled($state['apple_private_key'] ?? null)) {
                $settings->apple_private_key = OwnSignIn::normalizeKey((string) $state['apple_private_key']);
            }
        }

        $settings->saved_at = now();

        // Card 10.12: checked again and saved together, so staff closing the step meanwhile wins.
        try {
            app(SetupEditing::class)->saving(auth()->user(), $this->tenant(), 'sign_in', fn () => $settings->save());
        } catch (SetupStepClosed $e) {
            $this->settings = null;
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return;
        }

        $this->data['apple_private_key'] = null;

        Notification::make()->success()->title('Sign-in options saved')->send();
    }

    public function checkStore(): void
    {
        if ($this->refuseClosed()) {
            return;
        }

        try {
            $signIn = app(SetupEditing::class)->saving(auth()->user(), $this->tenant(), 'sign_in', fn () => app(StoreSignInCheck::class)->check($this->tenant()));
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return;
        }

        $this->settings = null;

        $signIn === null
            ? Notification::make()->danger()->title('We couldn\'t reach your store')->body('Check your store is connected, then try again.')->send()
            : Notification::make()->success()->title('Store checked')->send();

        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkStore')
                ->label('Check my store again')
                ->color('gray')
                ->hidden(fn (): bool => $this->stepClosed())
                ->action(fn () => $this->checkStore()),
        ];
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    public function content(Schema $schema): Schema
    {
        // Staff are on their way to the Clients list (mount()); they have no client to show.
        if (NavigationGroups::isStaff()) {
            return $schema;
        }

        return $schema->components([
            // Card 10.12: closed after submitting, or reopened by YottoCode.
            SetupStepNotice::make('sign_in', fn (): Tenant => $this->tenant()),
            // Card 10.3: sign-in goes into the app build.
            NewBuildNotice::make(fn (): Tenant => $this->tenant()),
            View::make('filament.pages.settings.sign-in-status')
                ->viewData(fn (): array => $this->statusViewData()),
            $this->getFormContentComponent(),
        ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->visible(fn (): bool => $this->settings()->path() !== null)
            ->footer([
                SchemaActions::make([
                    Action::make('save')
                        ->label('Save')
                        ->submit('save')
                        ->keyBindings(['mod+s'])
                        ->hidden(fn (): bool => $this->stepClosed()),
                ])->key('form-actions'),
            ]);
    }

    /** @return array<string, mixed> */
    private function statusViewData(): array
    {
        $settings = $this->settings();
        $tenant = $this->tenant();

        return [
            'path' => $settings->path(),
            'connected' => filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token),
            'checkedAt' => $settings->store_checked_at,
            'methods' => $settings->store_sign_in_methods,
        ];
    }

    public function form(Schema $schema): Schema
    {
        $store = fn (): bool => $this->settings()->path() === SignInSettings::PATH_STORE;
        $ours = fn (): bool => $this->settings()->path() === SignInSettings::PATH_OURS;
        $googleOn = fn (Get $get): bool => (bool) $get('google_enabled');
        $appleOn = fn (Get $get): bool => (bool) $get('apple_enabled');
        $format = fn (string $pattern, string $message): Closure => function (string $attribute, mixed $value, Closure $fail) use ($pattern, $message): void {
            if (filled($value) && preg_match($pattern, trim((string) $value)) !== 1) {
                $fail($message);
            }
        };
        $googleId = fn (string $name, string $label, string $helper): TextInput => TextInput::make($name)
            ->label($label)
            ->placeholder('123456789012-abc123.apps.googleusercontent.com')
            ->maxLength(255)
            ->helperText($helper)
            ->visible($googleOn)
            ->required($googleOn)
            ->rules([fn (): Closure => $format(OwnSignIn::GOOGLE_CLIENT_ID, 'A Google client ID ends in .apps.googleusercontent.com.')]);

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Your store\'s sign-in')
                    ->description('Your store uses Shopify\'s customer accounts, so shoppers sign in to your app on your store\'s own sign-in page, with the options you turned on in Shopify: email code, Shop, Google, Apple or Facebook. They are signed in at checkout too.')
                    ->visible($store)
                    ->schema([
                        TextInput::make('store_client_id')
                            ->label('Customer Account API client ID')
                            ->maxLength(255)
                            ->helperText('From the Headless channel in your Shopify admin, as the guide below shows. Your app needs it to open your store\'s sign-in page.')
                            ->rules([fn (): Closure => $format('/^[A-Za-z0-9_-]+$/', 'Copy the client ID exactly as Shopify shows it.')]),
                    ]),

                Section::make('Offer Google and Apple sign-in')
                    ->description('Your app shows the same sign-in options as your store. Switch them on in Shopify; your app has them straight away, without an update.')
                    ->visible($store)
                    ->schema([
                        View::make('filament.pages.settings.sign-in-store-social-guide'),
                    ]),

                Section::make('Set up your store\'s sign-in for your app')
                    ->description('About 10 minutes, once, in your Shopify admin.')
                    ->visible($store)
                    ->collapsible()
                    ->schema([
                        View::make('filament.pages.settings.sign-in-store-guide')
                            ->viewData(fn (): array => ['callbackUrl' => $this->callbackUrl()]),
                    ]),

                Section::make('Google')
                    ->description('A "Continue with Google" button on your app\'s sign-in and sign-up screens.')
                    ->visible($ours)
                    ->schema([
                        Toggle::make('google_enabled')
                            ->label('Offer Google sign-in')
                            ->helperText('Apple requires Sign in with Apple as well when Google is on.')
                            ->live(),
                        $googleId('google_ios_client_id', 'iOS client ID', 'Step 3 of the Google guide.'),
                        $googleId('google_android_client_id', 'Android client ID', 'Step 4 of the Google guide.'),
                        $googleId('google_web_client_id', 'Web client ID', 'Step 5 of the Google guide. Our server checks sign-ins with it.'),
                        Section::make('How to get your Google client IDs')
                            ->description('About 15 minutes, once, in Google Cloud.')
                            ->collapsible()
                            ->collapsed()
                            ->schema([View::make('filament.pages.settings.sign-in-google-guide')]),
                    ]),

                Section::make('Apple')
                    ->description('A "Sign in with Apple" button on your app\'s sign-in and sign-up screens.')
                    ->visible($ours)
                    ->schema([
                        Toggle::make('apple_enabled')
                            ->label('Offer Sign in with Apple')
                            ->live()
                            ->rules([
                                fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if ($get('google_enabled') && ! $value) {
                                        $fail(OwnSignIn::APPLE_REQUIRED);
                                    }
                                },
                            ]),
                        TextInput::make('apple_services_id')
                            ->label('Services ID')
                            ->placeholder('com.yourstore.app.signin')
                            ->maxLength(255)
                            ->helperText('Step 2 of the Apple guide.')
                            ->visible($appleOn)
                            ->required($appleOn)
                            ->rules([
                                fn (): Closure => $format(OwnSignIn::APPLE_SERVICES_ID, 'A Services ID looks like com.yourstore.app.signin.'),
                                // Apple's Android return URL finds the app by its Services ID.
                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    if (filled($value) && SignInSettings::where('apple_services_id', trim((string) $value))->where('tenant_id', '!=', $this->tenant()->id)->exists()) {
                                        $fail('Another app already uses this Services ID. Create one for this app, as step 2 of the guide shows.');
                                    }
                                },
                            ]),
                        TextInput::make('apple_team_id')
                            ->label('Team ID')
                            ->placeholder('A1B2C3D4E5')
                            ->maxLength(10)
                            ->helperText('Step 4 of the Apple guide.')
                            ->visible($appleOn)
                            ->required($appleOn)
                            ->rules([fn (): Closure => $format(OwnSignIn::APPLE_TEN_CHARACTERS, 'A Team ID is 10 capital letters and digits.')]),
                        TextInput::make('apple_key_id')
                            ->label('Key ID')
                            ->placeholder('F6G7H8J9K0')
                            ->maxLength(10)
                            ->helperText('Step 3 of the Apple guide.')
                            ->visible($appleOn)
                            ->required($appleOn)
                            ->rules([fn (): Closure => $format(OwnSignIn::APPLE_TEN_CHARACTERS, 'A Key ID is 10 capital letters and digits.')]),
                        TextInput::make('android_package')
                            ->label('Android app package name')
                            ->placeholder('com.yourstore.app')
                            ->maxLength(255)
                            ->helperText('Where Apple sends shoppers back after signing in on Android. Ask us if you don\'t have it.')
                            ->visible($appleOn)
                            ->required($appleOn)
                            ->rules([fn (): Closure => $format(OwnSignIn::ANDROID_PACKAGE, 'A package name looks like com.yourstore.app.')]),
                        Textarea::make('apple_private_key')
                            ->label('Private key (.p8)')
                            ->rows(5)
                            ->placeholder(fn (): string => $this->settings()->hasApplePrivateKey()
                                ? 'A key is saved. Paste a new one only to replace it.'
                                : "-----BEGIN PRIVATE KEY-----\n…\n-----END PRIVATE KEY-----")
                            ->helperText(fn (): string => $this->settings()->hasApplePrivateKey()
                                ? 'Saved and encrypted. For your security we never show it again.'
                                : 'Open the .p8 file in a text editor and paste everything. We store it encrypted and never show it again.')
                            ->extraInputAttributes(['autocomplete' => 'off', 'spellcheck' => 'false'])
                            ->visible($appleOn)
                            ->required(fn (Get $get): bool => $get('apple_enabled') && ! $this->settings()->hasApplePrivateKey())
                            ->rules([
                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    if (filled($value) && ($problem = OwnSignIn::applePrivateKeyProblem((string) $value)) !== null) {
                                        $fail($problem);
                                    }
                                },
                            ]),
                        Section::make('How to set up Sign in with Apple')
                            ->description('About 15 minutes, once, in your Apple developer account.')
                            ->collapsible()
                            ->collapsed()
                            ->schema([
                                View::make('filament.pages.settings.sign-in-apple-guide')
                                    ->viewData(fn (): array => ['domain' => OwnSignIn::appleDomain(), 'returnUrl' => OwnSignIn::appleReturnUrl()]),
                            ]),
                    ]),
            ]);
    }

    /** The package in the Android Firebase file, if staff saved one. */
    private function firebasePackage(): ?string
    {
        try {
            return filled($config = $this->tenant()->firebase_android_config) ? (FirebaseFiles::android($config)['packages'][0] ?? null) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function callbackUrl(): ?string
    {
        $scheme = $this->settings()->store_callback_scheme;

        return $scheme ? "{$scheme}://callback" : null;
    }
}
