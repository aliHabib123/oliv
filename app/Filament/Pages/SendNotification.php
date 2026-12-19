<?php

namespace App\Filament\Pages;

use App\Filament\Contracts\EditsOneLanguageAtATime;
use App\Filament\Forms\Components\CountryPicker;
use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Concerns\EditsInLanguages;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\Components\EditorLayout;
use App\Models\AppConfiguration;
use App\Models\DeviceToken;
use App\Models\KnownCustomer;
use App\Models\LandingPage;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ClientLanguages;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Countries\ClientCountries;
use App\Services\Home\ThemeBranding;
use App\Services\InAppMessages\InAppMessageFeed;
use App\Services\Push\Firebase\FirebaseException;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Push\PushAudience;
use App\Services\Push\PushSender;
use App\Support\ClientTime;
use App\Support\LocalizedText;
use App\Support\StoredImage;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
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
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Push notifications (cards 3.10, 3.20, 8.10): who gets it, the title and message, where a tap
 * goes (data.link, contracts/push/v1), now or at a time in the client's time zone, a test to the
 * sender's own phone, a phone preview (iOS lock screen or Android) and the sent history.
 *
 * Clients (owner, admin) send for their own client. Staff open it from a client's page
 * (?client=<id>) and get an Advanced field for extra push data; without a client they are sent
 * to the client list.
 */
class SendNotification extends Page implements EditsOneLanguageAtATime, HasForms
{
    use EditsInLanguages;
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bell';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::MARKETING;

    protected static ?string $navigationLabel = 'Push notifications';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Push notifications';

    /** Guidance, not limits: what iOS and Android show before cutting text off (card 8.10). */
    public const TITLE_VISIBLE = 40;

    public const MESSAGE_VISIBLE = 150;

    /** Hard limits: FCM takes up to 4 KB per message; these keep a push well inside it. */
    public const TITLE_MAX = 100;

    public const MESSAGE_MAX = 500;

    public const SEND_NOW = 'now';

    public const SEND_LATER = 'later';

    /** Sends listed under the form. */
    public const HISTORY_SIZE = 20;

    /** Phones offered for a test send. */
    public const TEST_DEVICES = 20;

    /** Client sidebar only; staff open it from a client's page. */
    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    public ?array $data = [];

    #[Locked]
    public ?Tenant $tenant = null;

    /** Which phone the preview draws: ios (lock screen) or android (notification shade). */
    public string $previewDevice = 'ios';

    /**
     * Customers the picker's searches found in this client's store, id => label. Only the
     * server sets it, so a picked id must have come from this client's own search.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $customerLabels = [];

    public function mount(): void
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'hasAnyRole')) {
            abort(403);
        }

        if ($user->hasRole('super_admin')) {
            $client = request()->query('client');
            $this->tenant = is_scalar($client) ? Tenant::find((int) $client) : null;

            if (! $this->tenant) {
                $this->redirect(TenantResource::getUrl());

                return;
            }
        } else {
            $this->tenant = $this->resolveTenant();
        }

        $this->form->fill([
            'target' => PushAudience::ALL_DEVICES,
            'language' => $this->tenant->defaultLanguage(),
            'days' => 30,
            'when' => self::SEND_NOW,
        ]);
    }

    public static function canAccess(): bool
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        return $user !== null && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    public function getTitle(): string
    {
        return $this->isStaff() && $this->tenant ? "Push notifications · {$this->tenant->name}" : 'Push notifications';
    }

    public function getSubheading(): ?string
    {
        return 'A message on your shoppers\' phones, even when the app is closed.';
    }

    protected function resolveTenant(): Tenant
    {
        /** @var Authenticatable $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'tenant')) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        /** @var Tenant|null $tenant */
        $tenant = $user->tenant;

        if (! $tenant) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        return $tenant;
    }

    private function isStaff(): bool
    {
        $user = auth()->user();

        return $user !== null && method_exists($user, 'hasRole') && $user->hasRole('super_admin');
    }

    public function send(): void
    {
        $data = $this->form->getState();

        if (! $this->tenant) {
            return;
        }

        $link = $data['link'] ?? null;

        // The picker shows a page that is gone as "no longer exists"; a push can't be sent to it.
        if (is_array($link) && $link['type'] === 'landing_page' && ! isset(LinkPicker::landingPagesOf($this->tenant)[$link['value']])) {
            throw ValidationException::withMessages(['data.link.value' => 'Pick one of your landing pages.']);
        }

        $target = $data['target'] ?? PushAudience::ALL_DEVICES;
        $options = $this->audienceOptions($data);

        if ($target === PushAudience::CUSTOMER && ! $this->customerLabel($options['customer_id'])) {
            Notification::make()->title('Pick a customer')->danger()->send();

            return;
        }

        /** @var User $user */
        $user = auth()->user();
        $payload = $this->pushData($data);
        [$title, $message, $translations] = $this->pushTexts($data, $target);

        try {
            if (($data['when'] ?? self::SEND_NOW) === self::SEND_LATER) {
                $at = Carbon::parse((string) $data['send_at'], 'UTC');
                $send = app(PushSender::class)->schedule($this->tenant, $user, $target, $options, $title, $message, $payload, $at, $translations);

                Notification::make()
                    ->title('Notification scheduled')
                    ->body('It goes out on '.ClientTime::format($send->scheduled_at, $this->timezone()).' ('.ClientTime::label($this->timezone(), $send->scheduled_at).'). You can cancel it in the list below until then.')
                    ->success()
                    ->send();

                $this->resetMessage($data);

                return;
            }

            $send = app(PushSender::class)->send(
                tenant: $this->tenant,
                sender: $user,
                target: $target,
                options: $options,
                title: $title,
                message: $message,
                data: $payload,
                translations: $translations,
            );
        } catch (\InvalidArgumentException $e) {
            Notification::make()->title('Check who gets it')->body($e->getMessage())->danger()->send();

            return;
        } catch (\Exception $e) {
            Notification::make()->title('Error')->body($e->getMessage())->danger()->send();

            return;
        }

        if (in_array($send->status, [PushSend::STATUS_SENT, PushSend::STATUS_PARTIAL, PushSend::STATUS_SENDING], true)) {
            match ($send->status) {
                PushSend::STATUS_SENT => Notification::make()
                    ->title('Notification sent successfully')
                    ->body("Sent to {$send->recipients} device(s)")
                    ->success()
                    ->send(),
                PushSend::STATUS_SENDING => Notification::make()
                    ->title('Notification is being sent')
                    ->body("Sending to {$send->device_count} device(s) in the background.")
                    ->success()
                    ->send(),
                default => Notification::make()
                    ->title('Notification partly sent')
                    ->body("Sent to {$send->recipients} device(s). {$send->failed_count} of {$send->device_count} device(s) failed: ".($send->error ?? 'Unknown error'))
                    ->warning()
                    ->send(),
            };

            $this->resetMessage($data);
        } elseif ($send->status === PushSend::STATUS_NO_DEVICES && $target === PushAudience::CUSTOMER) {
            Notification::make()
                ->title('Nothing sent')
                ->body('This customer isn\'t signed in to the app on any device.')
                ->warning()
                ->send();
        } else {
            Notification::make()
                ->title('Failed to send notification')
                ->body($send->status === PushSend::STATUS_NO_DEVICES ? 'No registered devices found' : ($send->error ?? 'Unknown error'))
                ->danger()
                ->send();
        }
    }

    /**
     * Card 9.4: the push's title and message (the default language's, or for a push to one language, that
     * language's) and its translations for the client's other languages.
     *
     * @param  array<string, mixed>  $data  the form's state
     * @return array{0: string, 1: string, 2: array<string, array{title: ?string, message: ?string}>}
     */
    private function pushTexts(array $data, string $target): array
    {
        $default = $this->tenant->defaultLanguage();
        $title = is_array($data['title'] ?? null) ? $data['title'] : [];
        $message = is_array($data['message'] ?? null) ? $data['message'] : [];
        $in = fn (array $text, string $code): ?string => LocalizedText::pick(LocalizedText::clean([$code => $text[$code] ?? null]), $code);

        if ($target === PushAudience::LANGUAGE) {
            $language = PushAudience::language($this->tenant, ['language' => $data['language'] ?? null]);

            return [$in($title, $language) ?? (string) $in($title, $default), $in($message, $language) ?? (string) $in($message, $default), []];
        }

        $translations = [];

        foreach (ClientLanguages::codesOf($this->tenant) as $code) {
            if ($code !== $default) {
                $translations[$code] = ['title' => $in($title, $code), 'message' => $in($message, $code)];
            }
        }

        return [(string) $in($title, $default), (string) $in($message, $default), $translations];
    }

    /** After a send: the same audience, an empty message. */
    private function resetMessage(array $data): void
    {
        $this->form->fill([
            'target' => $data['target'] ?? PushAudience::ALL_DEVICES,
            'customer_id' => $data['customer_id'] ?? null,
            'language' => $data['language'] ?? $this->tenant?->defaultLanguage(),
            'days' => $data['days'] ?? 30,
            'countries' => $data['countries'] ?? [],
            'when' => self::SEND_NOW,
        ]);
    }

    /**
     * Card 9.3: `countries` narrows every audience but one customer; "By country" needs at least one.
     *
     * @return array{customer_id: ?string, days: mixed, language: ?string, countries: list<string>}
     */
    private function audienceOptions(array $data): array
    {
        $target = $data['target'] ?? PushAudience::ALL_DEVICES;

        try {
            $countries = $target === PushAudience::CUSTOMER ? [] : PushAudience::countries($this->tenant, ['countries' => $data['countries'] ?? []], required: $target === PushAudience::COUNTRY);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['data.countries' => $e->getMessage()]);
        }

        return [
            'customer_id' => $data['customer_id'] ?? null,
            'days' => $data['days'] ?? null,
            'language' => $data['language'] ?? null,
            'countries' => $countries,
        ];
    }

    /**
     * The push's data (contracts/push/v1/push_data.schema.json): `link` is the JSON text of the
     * picked link (FCM data values are strings; the app's AppLink.fromPushData reads it). A
     * landing page must be this client's. Staff may add keys in Advanced; the picked link wins
     * over a `link` key there. Clients never send extra keys.
     */
    private function pushData(array $data): ?array
    {
        $payload = [];

        if ($this->isStaff() && filled($data['custom_data'] ?? null)) {
            $custom = json_decode((string) $data['custom_data'], true);
            $payload = is_array($custom) ? $custom : [];
        }

        $link = $data['link'] ?? null;

        if (is_array($link) && ($link['type'] ?? null) === 'landing_page'
            && ! ($this->tenant && LandingPage::forTenant($this->tenant)->where('handle', $link['value'])->exists())) {
            $link = null;
        }

        if (is_array($link)) {
            $payload = ['link' => json_encode($link, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)] + $payload;
        }

        return $payload === [] ? null : $payload;
    }

    private function customerLabel(?string $customerId): ?string
    {
        if (! $this->tenant || blank($customerId)) {
            return null;
        }

        return $this->customerLabels[$customerId]
            ?? KnownCustomer::where('tenant_id', $this->tenant->id)->where('customer_id', $customerId)->first()?->label();
    }

    private function timezone(): string
    {
        return $this->tenant?->timezoneName() ?? Tenant::DEFAULT_TIMEZONE;
    }

    public function form(Schema $schema): Schema
    {
        // A push to one language is written in that language (its text is the one required).
        $pushLanguage = fn (Get $get): ?string => $get('target') === PushAudience::LANGUAGE ? $get('language') : null;

        return $schema
            ->statePath('data')
            ->schema([
                Section::make('Who gets it')
                    ->compact()
                    ->schema([
                        Forms\Components\Radio::make('target')
                            ->hiddenLabel()
                            ->options(fn (): array => $this->targetOptions())
                            ->descriptions(fn (): array => array_intersect_key(PushAudience::DESCRIPTIONS, $this->targetOptions()))
                            ->in(fn (): array => array_keys($this->targetOptions()))
                            ->default(PushAudience::ALL_DEVICES)
                            ->columns(['default' => 1, 'sm' => 2])
                            ->required()
                            // Card 9.4: "By language" shows that language's inputs.
                            ->afterStateUpdated(fn (?string $state, Get $get) => $state === PushAudience::LANGUAGE && is_string($get('language')) ? $this->setEditingLanguage($get('language')) : null)
                            ->live(),

                        Forms\Components\Select::make('customer_id')
                            ->label('Customer')
                            ->placeholder('Search by email or name')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchCustomers($search))
                            ->getOptionLabelUsing(fn (?string $value): ?string => $this->customerLabel($value))
                            ->visible(fn (Get $get): bool => $get('target') === PushAudience::CUSTOMER)
                            ->required(fn (Get $get): bool => $get('target') === PushAudience::CUSTOMER)
                            ->live(),

                        Forms\Components\Select::make('language')
                            ->label('Language')
                            ->options(fn (): array => $this->languageOptions())
                            ->in(fn (): array => array_keys($this->languageOptions()))
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->helperText('Write the message in this language. Phones that haven\'t told us their language count as your main language.')
                            ->visible(fn (Get $get): bool => $get('target') === PushAudience::LANGUAGE)
                            ->required(fn (Get $get): bool => $get('target') === PushAudience::LANGUAGE)
                            // Card 9.4: the form shows that language's inputs.
                            ->afterStateUpdated(fn (?string $state) => is_string($state) ? $this->setEditingLanguage($state) : null)
                            ->live(),

                        Forms\Components\TextInput::make('days')
                            ->label('Ordered in the last (days)')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(PushAudience::MAX_DAYS)
                            ->default(30)
                            ->visible(fn (Get $get): bool => $get('target') === PushAudience::ORDERED_RECENTLY)
                            ->required(fn (Get $get): bool => $get('target') === PushAudience::ORDERED_RECENTLY)
                            ->live(debounce: 500),

                        // Card 9.3: "By country", or any other audience narrowed to some countries.
                        CountryPicker::make($this->tenant, fn (Get $get): bool => $get('target') === PushAudience::COUNTRY)
                            ->hidden(fn (Get $get): bool => $get('target') === PushAudience::CUSTOMER),

                        Forms\Components\Placeholder::make('audience')
                            ->hiddenLabel()
                            ->content(fn (Get $get): string => $this->audienceSummary($get('target'), $get('customer_id'), $get('days'), $get('language'), $get('countries')))
                            ->extraAttributes(['class' => 'yc-push-audience', 'aria-live' => 'polite']),
                    ]),

                Section::make('Message')
                    ->compact()
                    ->extraAttributes(['data-yc-part' => 'push-notification'])
                    ->schema([
                        // Card 9.4: in each of the client's languages, one at a time ("Editing:" switch). Phones get the
                        // text in their app's language, else the default language's. A push to one language is
                        // written in that language.
                        LocalizedTextInput::make('title')
                            ->label('Title')
                            ->tenant(fn (): ?Tenant => $this->tenant)
                            ->required()
                            ->requiredLanguage($pushLanguage)
                            ->maxLength(self::TITLE_MAX)
                            ->configureInputUsing(fn (Forms\Components\TextInput $input, string $code, bool $isDefault) => $input
                                ->placeholder($isDefault ? 'New season, new styles' : $input->getPlaceholder())
                                ->live(debounce: 300)
                                ->hint(fn (?string $state): string => self::counter($state, self::TITLE_VISIBLE))
                                ->hintColor(fn (?string $state): string => mb_strlen((string) $state) > self::TITLE_VISIBLE ? 'warning' : 'gray')
                                ->helperText('About '.self::TITLE_VISIBLE.' characters show on one line; longer titles are cut off.')),

                        LocalizedTextInput::make('message')
                            ->label('Message')
                            ->tenant(fn (): ?Tenant => $this->tenant)
                            ->multiline()
                            ->required()
                            ->requiredLanguage($pushLanguage)
                            ->maxLength(self::MESSAGE_MAX)
                            ->configureInputUsing(fn (Forms\Components\Textarea $input, string $code, bool $isDefault) => $input
                                ->rows(3)
                                ->placeholder($isDefault ? 'Take 20% off everything until Sunday.' : $input->getPlaceholder())
                                ->live(debounce: 300)
                                ->hint(fn (?string $state): string => self::counter($state, self::MESSAGE_VISIBLE))
                                ->hintColor(fn (?string $state): string => mb_strlen((string) $state) > self::MESSAGE_VISIBLE ? 'warning' : 'gray')
                                ->helperText('iOS shows about '.self::MESSAGE_VISIBLE.' characters (4 lines); Android shows one line until the shopper expands it.')),

                        LinkPicker::make('link')
                            ->types(LinkPicker::PUSH_TYPES)
                            ->tenant(fn (): ?Tenant => $this->tenant)
                            ->typeLabel('When tapped, open')
                            ->noLinkLabel('Just open the app'),
                    ]),

                Section::make('Advanced')
                    ->description('Staff only. Extra data sent with the push, as a JSON object of text values.')
                    ->compact()
                    ->collapsed()
                    ->visible(fn (): bool => $this->isStaff())
                    ->schema([
                        Forms\Components\Textarea::make('custom_data')
                            ->label('Extra data (JSON)')
                            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                if (filled($value) && (! is_array($decoded = json_decode((string) $value, true)) || ($decoded !== [] && array_is_list($decoded)))) {
                                    $fail('Extra data must be a JSON object, e.g. {"campaign": "winter-sale"}.');
                                }
                            })
                            ->placeholder('{"campaign": "winter-sale"}')
                            ->helperText('"When tapped, open" above replaces a "link" key here.')
                            ->rows(3),
                    ]),

                Section::make('When')
                    ->compact()
                    ->schema([
                        Forms\Components\ToggleButtons::make('when')
                            ->hiddenLabel()
                            ->options([self::SEND_NOW => 'Send now', self::SEND_LATER => 'Schedule'])
                            ->icons([self::SEND_NOW => 'heroicon-o-paper-airplane', self::SEND_LATER => 'heroicon-o-clock'])
                            ->default(self::SEND_NOW)
                            ->inline()
                            ->required()
                            ->live(),

                        Forms\Components\DateTimePicker::make('send_at')
                            ->label('Send on')
                            ->seconds(false)
                            ->native(false)
                            ->timezone(fn (): string => $this->timezone())
                            ->helperText(fn (): string => 'Times in '.ClientTime::label($this->timezone()).'. Change it in Store details.')
                            ->visible(fn (Get $get): bool => $get('when') === self::SEND_LATER)
                            ->required(fn (Get $get): bool => $get('when') === self::SEND_LATER)
                            // The field holds the time as typed, in the client's zone.
                            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                $at = ClientTime::parse(ClientTime::toUtc($value, $this->timezone()));

                                if (! $at || $at->lessThan(now()->addMinute())) {
                                    $fail('Pick a time at least a minute from now.');
                                }
                            }),
                    ]),
            ]);
    }

    private static function counter(?string $state, int $visible): string
    {
        return mb_strlen((string) $state).' / '.$visible;
    }

    /**
     * @return array<string, string>
     */
    private function targetOptions(): array
    {
        $options = PushAudience::TARGETS;

        // One language: "By language" would be the same as Everyone.
        if (count($this->languageOptions()) < 2) {
            unset($options[PushAudience::LANGUAGE]);
        }

        // Card 9.3: one country: "By country" would be the same as Everyone.
        if (! $this->tenant || count(ClientCountries::of($this->tenant)) < 2) {
            unset($options[PushAudience::COUNTRY]);
        }

        return $options;
    }

    /**
     * @return array<string, string> code => the language's own name, default first
     */
    private function languageOptions(): array
    {
        return $this->tenant ? array_column(ClientLanguages::of($this->tenant), 'name', 'code') : [];
    }

    /**
     * The client's store customers (all of them, not only app users), marked when none of
     * their devices is signed in to the app. Falls back to customers seen in the app when
     * the store can't be searched.
     *
     * @return array<string, string> customer id => "Name <email>", this client's customers only
     */
    private function searchCustomers(string $search): array
    {
        if (! $this->tenant || trim($search) === '') {
            return [];
        }

        try {
            $labels = collect(app(CommerceManager::class)->forTenant($this->tenant)->searchCustomers($search))
                ->mapWithKeys(fn (Customer $customer) => [$customer->id => self::label($customer)])
                ->all();
        } catch (CommerceException $e) {
            Log::warning('SendNotification: store customer search failed, using customers seen in the app', [
                'tenant_id' => $this->tenant->id,
                'error' => $e->getMessage(),
            ]);

            $labels = KnownCustomer::search($this->tenant, $search);
        }

        $reachable = app(PushAudience::class)->customersWithDevices($this->tenant, array_map('strval', array_keys($labels)));

        foreach ($labels as $id => $label) {
            $labels[$id] = in_array((string) $id, $reachable, true) ? $label : "{$label} (no device)";
        }

        $this->customerLabels = array_slice(array_replace($this->customerLabels, $labels), -200, null, true);

        return $labels;
    }

    private static function label(Customer $customer): string
    {
        $name = trim("{$customer->firstName} {$customer->lastName}");
        $contact = $customer->email !== '' ? $customer->email : $customer->phone;

        return match (true) {
            $name !== '' && $contact !== null => "{$name} <{$contact}>",
            $name !== '' => $name,
            default => $contact ?? $customer->id,
        };
    }

    /** The estimated reach, counted now; phones can join or leave before the push goes out. */
    private function audienceSummary(?string $target, ?string $customerId, mixed $days, ?string $language, mixed $countries = []): string
    {
        if (! $this->tenant) {
            return '0 devices';
        }

        $target ??= PushAudience::ALL_DEVICES;

        if ($target === PushAudience::CUSTOMER && ! $this->customerLabel($customerId)) {
            return 'Pick a customer';
        }

        try {
            $countries = $target === PushAudience::CUSTOMER ? [] : PushAudience::countries($this->tenant, ['countries' => is_array($countries) ? $countries : []], required: $target === PushAudience::COUNTRY);
            $audience = app(PushAudience::class)->count($this->tenant, $target, ['customer_id' => $customerId, 'days' => $days, 'language' => $language, 'countries' => $countries]);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        if (in_array($target, [PushAudience::ALL_DEVICES, PushAudience::LANGUAGE, PushAudience::COUNTRY], true)) {
            return 'About '.self::devices($audience['devices']).' will get this notification';
        }

        if ($target === PushAudience::CUSTOMER && $audience['devices'] === 0) {
            return 'This customer isn\'t signed in to the app on any device, so nothing will be sent';
        }

        return 'About '.$audience['customers'].' '.Str::plural('shopper', $audience['customers']).' on '.self::devices($audience['devices']).' will get this notification';
    }

    /** Card 9.3: the countries a push went to, with their flags (a country turned off since, by its code). */
    private static function countryNames(Tenant $tenant, mixed $codes): string
    {
        $options = CountryPicker::options($tenant);

        return implode(', ', array_map(fn ($code) => $options[$code] ?? (string) $code, is_array($codes) ? $codes : []));
    }

    private static function devices(int $count): string
    {
        return $count.' '.Str::plural('device', $count);
    }

    // ---------- Test to my device ----------

    /**
     * Card 8.10: sends the message as it is now to one phone, without recording it in the history.
     * The sender's own phones (signed in to the app with their portal email) come first.
     */
    public function sendTestAction(): Action
    {
        return Action::make('sendTest')
            ->label('Send a test to my device')
            ->icon('heroicon-o-device-phone-mobile')
            ->color('gray')
            ->modalHeading('Send a test to my device')
            ->modalDescription(fn (): string => 'To get tests on your phone: install your app on it, allow notifications, and sign in to the app with '
                .(auth()->user()?->email ?? 'your email').'. It then shows here as "Your phone". Any phone that opened the app recently is listed too.')
            ->modalSubmitActionLabel('Send test')
            ->schema([
                Forms\Components\Select::make('device_id')
                    ->label('Phone')
                    ->options(fn (): array => $this->testDeviceOptions())
                    ->default(fn (): ?int => array_key_first($this->testDeviceOptions()))
                    ->native(false)
                    ->required()
                    ->noSearchResultsMessage('No phone found.')
                    ->placeholder('No phone has your app yet'),
            ])
            ->action(function (array $data): void {
                $state = $this->data ?? [];
                $device = $this->tenant ? DeviceToken::where('tenant_id', $this->tenant->id)->whereKey($data['device_id'] ?? null)->first() : null;

                if (! $device) {
                    Notification::make()->danger()->title('Pick one of the phones listed')->send();

                    return;
                }

                // Card 9.4: the phone gets the text in its app's language, else the default language's.
                $language = InAppMessageFeed::shopperLanguage($this->tenant, $device->language);
                $default = $this->tenant->defaultLanguage();
                $title = trim((string) LocalizedText::pick($state['title'] ?? null, $language, $default));
                $message = trim((string) LocalizedText::pick($state['message'] ?? null, $language, $default));

                if ($title === '' || $message === '') {
                    Notification::make()->danger()->title('Write a title and message first')->send();

                    return;
                }

                $link = LinkPicker::toContract(is_array($state['link'] ?? null) ? $state['link'] : null, LinkPicker::PUSH_TYPES);

                try {
                    $result = app(FirebaseMessaging::class)->send(
                        $this->tenant,
                        [$device->push_token],
                        Str::limit($title, self::TITLE_MAX, ''),
                        Str::limit($message, self::MESSAGE_MAX, ''),
                        $this->pushData(['link' => $link, 'custom_data' => $state['custom_data'] ?? null]),
                    );
                } catch (FirebaseException $e) {
                    Notification::make()->danger()->title('Test not sent')->body($e->getMessage())->send();

                    return;
                }

                $result['sent'] > 0
                    ? Notification::make()->success()->title('Test sent')->body('It should show on the phone in a few seconds. Nothing is added to your sent list.')->send()
                    : Notification::make()->danger()->title('Test not sent')->body(($result['error'] ?? 'Unknown error').($result['removed'] !== [] ? '. That phone no longer has the app and was removed.' : ''))->persistent()->send();
            });
    }

    /**
     * The sender's own phones first ("Your phone": signed in to the app with the portal email),
     * then the client's most recently active phones.
     *
     * @return array<int, string>
     */
    public function testDeviceOptions(): array
    {
        if (! $this->tenant) {
            return [];
        }

        $email = Str::lower((string) auth()->user()?->email);
        $mine = $email === '' ? collect() : KnownCustomer::where('tenant_id', $this->tenant->id)
            ->whereRaw('lower(email) = ?', [$email])
            ->pluck('customer_id');

        $own = $mine->isEmpty() ? collect() : DeviceToken::where('tenant_id', $this->tenant->id)
            ->signedIn()
            ->whereIn('device_tokens.customer_id', $mine)
            ->latest('last_active_at')
            ->get();

        $recent = DeviceToken::where('tenant_id', $this->tenant->id)
            ->whereNotIn('id', $own->pluck('id')->all())
            ->latest('last_active_at')
            ->latest('id')
            ->limit(self::TEST_DEVICES)
            ->get();

        return $own->mapWithKeys(fn (DeviceToken $device): array => [$device->id => 'Your phone · '.self::deviceLabel($device)])
            ->union($recent->mapWithKeys(fn (DeviceToken $device): array => [$device->id => self::deviceLabel($device)]))
            ->all();
    }

    private static function deviceLabel(DeviceToken $device): string
    {
        return implode(' · ', array_filter([
            match ($device->platform) {
                'ios' => 'iPhone',
                'android' => 'Android',
                default => 'Phone',
            },
            $device->device_type && ! in_array(Str::lower($device->device_type), ['phone', 'ios', 'android'], true) ? $device->device_type : null,
            $device->app_version ? 'app '.$device->app_version : null,
            $device->customer_id ? 'signed in' : 'not signed in',
            $device->last_active_at ? 'opened '.$device->last_active_at->diffForHumans() : null,
        ]));
    }

    // ---------- History ----------

    /**
     * Cancels a scheduled push that hasn't gone out. Only this client's.
     */
    public function cancelScheduled(int $id): void
    {
        $cancelled = $this->tenant ? PushSend::where('tenant_id', $this->tenant->id)
            ->whereKey($id)
            ->where('status', PushSend::STATUS_SCHEDULED)
            ->update(['status' => PushSend::STATUS_CANCELLED]) : 0;

        $cancelled
            ? Notification::make()->success()->title('Scheduled notification cancelled')->send()
            : Notification::make()->warning()->title('Too late to cancel')->body('It has already gone out or was cancelled.')->send();
    }

    /**
     * The latest sends for the history list, as the view shows them.
     *
     * @return list<array<string, mixed>>
     */
    public function history(): array
    {
        if (! $this->tenant) {
            return [];
        }

        $tz = $this->timezone();
        $languages = $this->languageOptions();

        return PushSend::where('tenant_id', $this->tenant->id)
            ->latest('id')
            ->limit(self::HISTORY_SIZE)
            ->get()
            ->map(fn (PushSend $send): array => [
                'id' => $send->id,
                'title' => $send->title,
                'message' => $send->message,
                'audience' => match ($send->target) {
                    PushAudience::LANGUAGE => 'By language: '.($languages[$send->target_options['language'] ?? ''] ?? ($send->target_options['language'] ?? '')),
                    PushAudience::ORDERED_RECENTLY => 'Ordered in the last '.($send->target_options['days'] ?? '?').' days',
                    PushAudience::COUNTRY => 'By country: '.self::countryNames($this->tenant, $send->target_options['countries'] ?? []),
                    default => PushAudience::TARGETS[$send->target] ?? $send->target,
                }.($send->target !== PushAudience::COUNTRY && ($send->target_options['countries'] ?? []) !== [] ? ' in '.self::countryNames($this->tenant, $send->target_options['countries']) : ''),
                'when' => ClientTime::format($send->status === PushSend::STATUS_SCHEDULED || $send->status === PushSend::STATUS_CANCELLED
                    ? $send->scheduled_at
                    : ($send->sent_at ?? $send->created_at), $tz),
                'status' => $send->status,
                'status_label' => match ($send->status) {
                    PushSend::STATUS_SCHEDULED => 'Scheduled',
                    PushSend::STATUS_CANCELLED => 'Cancelled',
                    PushSend::STATUS_SENDING => 'Sending',
                    PushSend::STATUS_SENT => 'Sent',
                    PushSend::STATUS_PARTIAL => 'Partly sent',
                    PushSend::STATUS_NO_DEVICES => 'No devices',
                    default => 'Failed',
                },
                'sent' => in_array($send->status, [PushSend::STATUS_SCHEDULED, PushSend::STATUS_CANCELLED], true) ? null : (int) $send->recipients,
                'devices' => (int) $send->device_count,
                'label' => PushSend::analyticsLabel($send->id),
            ])
            ->all();
    }

    // ---------- Preview ----------

    public function showPreviewOn(string $device): void
    {
        $this->previewDevice = in_array($device, ['ios', 'android'], true) ? $device : 'ios';
    }

    /**
     * What the phone draws: the client's app name and icon, the title and message as typed.
     *
     * @return array<string, mixed>
     */
    protected function preview(): array
    {
        $state = $this->data ?? [];
        $config = $this->tenant ? (AppConfiguration::where('tenant_id', $this->tenant->id)->value('config') ?? []) : [];
        $name = is_array($config) && filled($config['basic']['app_name'] ?? null) ? trim((string) $config['basic']['app_name']) : ($this->tenant?->name ?? 'Your app');
        $now = Carbon::now($this->timezone());
        // The icon's stand-in (no app icon uploaded yet) uses the client's brand colour.
        $primary = ThemeBranding::fromBasic(is_array($config['basic'] ?? null) ? $config['basic'] : [])['primary_color'] ?? null;

        return [
            'device' => $this->previewDevice,
            'primary' => $primary,
            'on_primary' => $primary ? ThemeBranding::onColor($primary) : null,
            'app_name' => $name,
            'icon' => StoredImage::url($this->tenant?->app_icon),
            // Card 9.4: in the language being edited, else the default language's text (as the phone gets it).
            'title' => trim((string) LocalizedText::pick($state['title'] ?? null, $this->editingLanguage() ?? $this->tenant?->defaultLanguage(), $this->tenant?->defaultLanguage())),
            'message' => trim((string) LocalizedText::pick($state['message'] ?? null, $this->editingLanguage() ?? $this->tenant?->defaultLanguage(), $this->tenant?->defaultLanguage())),
            'time' => $now->format('G:i'),
            'date' => $now->format('l j F'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EditorLayout::make(
                    form: [
                        $this->getFormContentComponent(),
                        ViewComponent::make('filament.pages.send-notification.history')
                            ->viewData(fn (): array => ['sends' => $this->history()]),
                    ],
                    preview: [
                        ViewComponent::make('filament.pages.send-notification.preview')
                            ->viewData(fn (): array => ['preview' => $this->preview()]),
                    ],
                )->previewLabel('Preview of your notification'),
            ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('send')
            // Card 8.5: the actions stay at the top of the form while it scrolls.
            ->header([
                SchemaActions::make($this->getFormActions())
                    ->key('form-actions')
                    ->extraAttributes(['class' => 'yc-editor-bar']),
                // Card 9.4: "Editing: English | العربية | …", in the bar, so it stays in view.
                $this->editingLanguageSwitch(),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getSendAction(),
            $this->sendTestAction(),
            EditorLayout::previewAction(),
        ];
    }

    protected function getSendAction(): Action
    {
        return Action::make('send')
            ->label(fn (): string => ($this->data['when'] ?? self::SEND_NOW) === self::SEND_LATER ? 'Schedule' : 'Send now')
            ->icon(fn (): string => ($this->data['when'] ?? self::SEND_NOW) === self::SEND_LATER ? 'heroicon-o-clock' : 'heroicon-o-paper-airplane')
            ->submit('send');
    }

    /** Card 9.4: the client whose languages the "Editing:" switch offers. */
    protected function languagesClient(): ?Tenant
    {
        return $this->tenant;
    }
}
