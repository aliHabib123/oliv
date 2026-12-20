<?php

namespace App\Filament\Resources;

use App\Enums\PaymentGatewayType;
use App\Filament\Concerns\ScopesToClient;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\PaymentGatewayResource\Pages;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Countries\ClientCountries;
use App\Services\Payment\PaymentConnectionTester;
use App\Services\Payment\PaymentTestRunner;
use Closure;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PaymentGatewayResource extends Resource
{
    protected static ?string $model = PaymentGateway::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS;

    protected static ?string $navigationLabel = 'Payments';

    protected static ?int $navigationSort = 4;

    /** Client sidebar only; staff opening it keep the old behaviour. */
    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    /**
     * Card 6.2: the provider the form is for. A saved gateway keeps its own provider whatever the
     * page posts (the field is disabled, so it is never saved); only a new one follows the choice.
     */
    public static function chosenType(callable $get, ?PaymentGateway $record): ?string
    {
        return $record?->gateway_type ?? $get('gateway_type');
    }

    /**
     * Card 6.4: whether the signed-in user may see and change this gateway's secret keys (staff and
     * the client's owner, see PaymentGatewayPolicy). A new gateway: whoever may add one.
     */
    public static function maySeeSecrets(?PaymentGateway $record): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        return $record === null ? $user->can('create', PaymentGateway::class) : $user->can('viewSecrets', $record);
    }

    /**
     * The secret (non-public) field names of a provider, per form bag.
     *
     * @return array{config: list<string>, wallet_config: list<string>}
     */
    public static function secretFields(?string $gatewayType): array
    {
        $type = PaymentGatewayType::tryFrom((string) $gatewayType);

        if ($type === null) {
            return ['config' => [], 'wallet_config' => []];
        }

        $wallet = [...$type->getApplePayFields(), ...$type->getGooglePayFields()];

        return [
            'config' => $type->getPrivateFields(),
            'wallet_config' => array_keys(array_filter($wallet, fn (array $definition) => ! ($definition['public'] ?? false))),
        ];
    }

    /** Form data with the secret values removed, for users who may not see them. */
    public static function withoutSecrets(array $data, ?string $gatewayType): array
    {
        foreach (static::secretFields($gatewayType) as $bag => $names) {
            if (is_array($data[$bag] ?? null)) {
                $data[$bag] = array_diff_key($data[$bag], array_flip($names));
            }
        }

        return $data;
    }

    /**
     * Saved data that keeps the stored secrets: a secret the page did not send (masked for this
     * user, or not on the form) is never wiped, and a user who may not see secrets cannot set them.
     */
    public static function keepStoredSecrets(PaymentGateway $record, array $data): array
    {
        $maySee = static::maySeeSecrets($record);

        foreach (static::secretFields($record->gateway_type) as $bag => $names) {
            if (! is_array($data[$bag] ?? null)) {
                continue;
            }

            $stored = $record->getAttribute($bag) ?? [];

            foreach ($names as $name) {
                if ($maySee && array_key_exists($name, $data[$bag])) {
                    continue;
                }

                if (array_key_exists($name, $stored)) {
                    $data[$bag][$name] = $stored[$name];
                } else {
                    unset($data[$bag][$name]);
                }
            }
        }

        return $data;
    }

    /** A secret field: masked and locked for users who may not see secrets; its value never reaches their page. */
    private static function guardSecret(Forms\Components\Field $field, string $bag, string $name): Forms\Components\Field
    {
        return $field
            ->disabled(fn (?PaymentGateway $record) => ! static::maySeeSecrets($record))
            ->dehydrated(fn (?PaymentGateway $record) => static::maySeeSecrets($record))
            ->formatStateUsing(fn ($state, ?PaymentGateway $record) => static::maySeeSecrets($record) ? $state : null)
            ->placeholder(fn (?PaymentGateway $record) => match (true) {
                static::maySeeSecrets($record) => null,
                filled($record?->getAttribute($bag)[$name] ?? null) => 'Saved. Only the account owner can see or change it.',
                default => 'Not added. Only the account owner can add it.',
            });
    }

    /** Card 9.5: "Show in" leaves none of the client's countries. */
    public static function isShownNowhere(PaymentGateway $gateway): bool
    {
        return $gateway->tenant !== null && $gateway->isShownInNoneOf(ClientCountries::codesOf($gateway->tenant));
    }

    /** Card 9.5: the client the form is for: the gateway's, or the signed-in user's for a new one. */
    public static function clientOf(?PaymentGateway $record): ?Tenant
    {
        return $record?->tenant ?? Tenant::find(ScopesToClient::tenantId());
    }

    /**
     * Card 9.5: the client's offered countries (ClientCountries), for "Show in".
     *
     * @return array<string, string>
     */
    public static function countryOptions(?Tenant $tenant): array
    {
        if ($tenant === null) {
            return [];
        }

        return collect(ClientCountries::of($tenant))
            ->mapWithKeys(fn (array $country) => [$country['code'] => ClientCountries::flag($country['code']).' '.ClientCountries::name($country, null, $tenant).' ('.$country['currency'].')'])
            ->all();
    }

    /**
     * Card 9.5: advice only, never a refusal. The currencies of the offered countries this provider is
     * shown in that it usually doesn't take (PaymentGatewayType::supportedCurrencies()).
     *
     * @param  list<string>|null  $countries
     */
    public static function currencyWarning(?string $gatewayType, ?string $showIn, ?array $countries, ?Tenant $tenant): ?string
    {
        $type = PaymentGatewayType::tryFrom((string) $gatewayType);

        if ($type === null || $tenant === null) {
            return null;
        }

        $currencies = collect(ClientCountries::of($tenant))
            ->filter(fn (array $country) => PaymentGateway::showsIn($showIn, $countries, $country['code']))
            ->pluck('currency')
            ->unique()
            ->reject(fn (string $currency) => $type->supportsCurrency($currency))
            ->values();

        if ($currencies->isEmpty()) {
            return null;
        }

        $label = $type->getLabel();

        return "{$label} usually doesn't support {$currencies->join(', ', ' or ')} — check your {$label} account.";
    }

    public const SHOWN_NOWHERE = 'Shown in no country you sell to';

    /**
     * Card 9.5: the client's switched-on providers shown in none of their countries, for Setup and the
     * Overview's attention box, with a link to the provider for users who may change it.
     *
     * @return list<array{key: string, title: string, message: string, url: ?string}>
     */
    public static function countryNotices(Tenant $tenant): array
    {
        return PaymentGateway::shownNowhere($tenant)->map(fn (PaymentGateway $gateway) => [
            'key' => 'payment-'.$gateway->id,
            'title' => 'Payments',
            'message' => "{$gateway->label()} isn't shown in any of your countries.",
            'url' => auth()->user()?->can('update', $gateway) ? static::getUrl('edit', ['record' => $gateway]) : null,
        ])->all();
    }

    public static function form(Schema $schema): Schema
    {
        $fields = [
            Section::make('Gateway Settings')
                ->description('Configure basic gateway settings')
                ->icon('heroicon-o-cog-6-tooth')
                ->schema([
                    Forms\Components\Select::make('gateway_type')
                        ->label('Payment Gateway')
                        // Card 6.2: a saved gateway keeps its provider (shown, not changeable); new ones only offer addable providers.
                        ->options(fn (?PaymentGateway $record) => $record !== null ? PaymentGatewayType::options() : PaymentGatewayType::addableOptions())
                        ->in(fn (?PaymentGateway $record) => array_keys($record !== null ? PaymentGatewayType::options() : PaymentGatewayType::addableOptions()))
                        ->required()
                        ->live()
                        ->disabled(fn (?PaymentGateway $record) => $record !== null)
                        ->helperText('Cannot be changed after creation')
                        ->columnSpanFull(),

                    Forms\Components\TextInput::make('display_name')
                        ->label('Custom Display Name')
                        ->maxLength(255)
                        ->helperText('Optional. Leave empty to use default name.'),

                    Forms\Components\TextInput::make('sort_order')
                        ->label('Display Order')
                        ->numeric()
                        ->default(0)
                        ->helperText('Lower numbers appear first'),

                    Forms\Components\Toggle::make('is_enabled')
                        ->label('Enabled')
                        ->default(false)
                        ->helperText('Enable this payment gateway for customer checkout')
                        ->inline(false),

                    Forms\Components\Toggle::make('is_test_mode')
                        ->label('Test Mode (Sandbox)')
                        ->default(true)
                        ->helperText('Use sandbox/test environment for this gateway')
                        ->inline(false),
                ])
                ->columns(2)
                ->collapsible()
                ->columnSpanFull(),
        ];

        // Card 9.5: where shoppers see this provider. Each client checks their own provider accounts, so
        // the currencies a provider usually takes only warn.
        $fields[] = Section::make('Show in')
            ->description('The countries where shoppers see this payment method.')
            ->icon('heroicon-o-globe-alt')
            ->schema([
                Forms\Components\Radio::make('show_in')
                    ->label('Show this payment method in')
                    ->options([
                        PaymentGateway::SHOW_IN_ALL => 'All countries',
                        PaymentGateway::SHOW_IN_ONLY => 'Only these countries',
                        PaymentGateway::SHOW_IN_EXCEPT => 'All countries except',
                    ])
                    ->default(PaymentGateway::SHOW_IN_ALL)
                    ->required()
                    ->in(fn (?PaymentGateway $record) => static::countryOptions(static::clientOf($record)) === []
                        ? [PaymentGateway::SHOW_IN_ALL]
                        : [PaymentGateway::SHOW_IN_ALL, PaymentGateway::SHOW_IN_ONLY, PaymentGateway::SHOW_IN_EXCEPT])
                    ->inline()
                    ->live()
                    // The same list means the opposite in the other mode: start it again.
                    ->afterStateUpdated(fn ($set) => $set('show_in_countries', []))
                    ->disableOptionWhen(fn (string $value, ?PaymentGateway $record) => $value !== PaymentGateway::SHOW_IN_ALL && static::countryOptions(static::clientOf($record)) === [])
                    ->helperText(fn (?PaymentGateway $record) => static::countryOptions(static::clientOf($record)) === []
                        ? 'Your store\'s countries haven\'t been read yet. Open Store details > Countries first.'
                        : 'Countries come from Store details > Countries.'),

                Forms\Components\CheckboxList::make('show_in_countries')
                    ->label(fn ($get) => $get('show_in') === PaymentGateway::SHOW_IN_EXCEPT ? 'Countries where it\'s hidden' : 'Countries where it\'s shown')
                    ->options(fn (?PaymentGateway $record) => static::countryOptions(static::clientOf($record)))
                    ->columns(3)
                    ->live()
                    ->required(fn ($get) => $get('show_in') !== PaymentGateway::SHOW_IN_ALL)
                    ->rule(fn (?PaymentGateway $record) => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (array_diff(is_array($value) ? $value : [], array_keys(static::countryOptions(static::clientOf($record)))) !== []) {
                            $fail('Pick from your countries on Store details > Countries.');
                        }
                    })
                    ->visible(fn ($get) => in_array($get('show_in'), [PaymentGateway::SHOW_IN_ONLY, PaymentGateway::SHOW_IN_EXCEPT], true))
                    // A country the client no longer offers is ignored, and dropped on the next save.
                    ->afterStateHydrated(fn (Forms\Components\CheckboxList $component, $state, ?PaymentGateway $record) => $component->state(
                        array_values(array_intersect(is_array($state) ? $state : [], array_keys(static::countryOptions(static::clientOf($record))))),
                    ))
                    ->dehydratedWhenHidden()
                    ->dehydrateStateUsing(fn ($state, $get) => $get('show_in') === PaymentGateway::SHOW_IN_ALL ? null : array_values($state ?? [])),

                Text::make(self::SHOWN_NOWHERE.': shoppers won\'t see this payment method. Pick at least one of your countries.')
                    ->color('warning')
                    ->visible(function ($get, ?PaymentGateway $record): bool {
                        $countries = array_keys(static::countryOptions(static::clientOf($record)));

                        return $countries !== [] && ! collect($countries)->contains(fn (string $country) => PaymentGateway::showsIn($get('show_in'), $get('show_in_countries'), $country));
                    }),

                Text::make(fn ($get, ?PaymentGateway $record) => (string) static::currencyWarning(static::chosenType($get, $record), $get('show_in'), $get('show_in_countries'), static::clientOf($record)))
                    ->color('warning')
                    ->visible(fn ($get, ?PaymentGateway $record) => static::currencyWarning(static::chosenType($get, $record), $get('show_in'), $get('show_in_countries'), static::clientOf($record)) !== null),
            ])
            ->collapsible()
            ->columnSpanFull()
            ->visible(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) !== null);

        // Build API credentials fields for the section, under the chosen provider's setup guide (card 5.5).
        $credentialFields = [
            GuideLink::inForm(fn ($get, ?PaymentGateway $record): ?Guide => Guide::forGateway(static::chosenType($get, $record)), 'guide-credentials'),
        ];
        foreach (PaymentGatewayType::cases() as $gatewayType) {
            foreach ($gatewayType->getFieldDefinitions() as $fieldName => $definition) {
                $field = $definition['type'] === 'password'
                    ? Forms\Components\TextInput::make("config.{$fieldName}")
                        ->password()
                        ->revealable()
                    : Forms\Components\TextInput::make("config.{$fieldName}");

                $visibilityBadge = $definition['public']
                    ? '🌐 Public (exposed in API)'
                    : '🔒 Private (server-side only)';

                $field = $field
                    ->label($definition['label'])
                    ->required(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) === $gatewayType->value && $definition['required']
                        && ($definition['public'] || static::maySeeSecrets($record)))
                    ->helperText($definition['hint'] ?? null)
                    ->hint($visibilityBadge)
                    ->visible(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) === $gatewayType->value);

                $credentialFields[] = $definition['public'] ? $field : static::guardSecret($field, 'config', $fieldName);
            }
        }

        // API Credentials Section
        $fields[] = Section::make('API Credentials')
            ->description('Configure your payment gateway credentials')
            ->icon('heroicon-o-key')
            ->schema($credentialFields)
            ->columns(2)
            ->collapsible()
            ->columnSpanFull()
            ->visible(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) !== null);

        // Apple Pay Section
        $applePayFields = [
            Forms\Components\Toggle::make('apple_pay_enabled')
                ->label('Enable Apple Pay')
                ->default(false)
                ->live()
                ->helperText('Allow customers to pay with Apple Pay')
                ->inline(false)
                ->columnSpanFull(),

            GuideLink::inForm(fn ($get, ?PaymentGateway $record): ?Guide => Guide::forGateway(static::chosenType($get, $record)), 'guide-apple-pay', 'apple-pay', 'How to set up Apple Pay'),
        ];

        foreach (PaymentGatewayType::cases() as $gatewayType) {
            foreach ($gatewayType->getApplePayFields() as $fieldName => $definition) {
                $field = $definition['type'] === 'textarea'
                    ? Forms\Components\Textarea::make("wallet_config.{$fieldName}")
                        ->rows(4)
                    : Forms\Components\TextInput::make("wallet_config.{$fieldName}");

                $field = $field
                    ->label($definition['label'])
                    ->required(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) === $gatewayType->value &&
                        $get('apple_pay_enabled') && $definition['required'] && ($definition['public'] || static::maySeeSecrets($record)))
                    ->helperText($definition['hint'] ?? null)
                    ->visible(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) === $gatewayType->value && $get('apple_pay_enabled'));

                $applePayFields[] = $definition['public'] ? $field : static::guardSecret($field, 'wallet_config', $fieldName);
            }
        }

        $fields[] = Section::make('Apple Pay')
            ->description('Configure Apple Pay for this gateway')
            ->icon('heroicon-o-device-phone-mobile')
            ->schema($applePayFields)
            ->columns(2)
            ->collapsible()
            ->columnSpanFull()
            ->visible(fn ($get, ?PaymentGateway $record) => PaymentGatewayType::tryFrom(static::chosenType($get, $record))?->supportsApplePay() ?? false);

        // Google Pay Section
        $googlePayFields = [
            Forms\Components\Toggle::make('google_pay_enabled')
                ->label('Enable Google Pay')
                ->default(false)
                ->live()
                ->helperText('Allow customers to pay with Google Pay')
                ->inline(false)
                ->columnSpanFull(),
        ];

        foreach (PaymentGatewayType::cases() as $gatewayType) {
            foreach ($gatewayType->getGooglePayFields() as $fieldName => $definition) {
                $field = Forms\Components\TextInput::make("wallet_config.{$fieldName}")
                    ->label($definition['label'])
                    ->required(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) === $gatewayType->value &&
                        $get('google_pay_enabled') && $definition['required'] && (($definition['public'] ?? false) || static::maySeeSecrets($record)))
                    ->helperText($definition['hint'] ?? null)
                    ->visible(fn ($get, ?PaymentGateway $record) => static::chosenType($get, $record) === $gatewayType->value && $get('google_pay_enabled'));

                $googlePayFields[] = ($definition['public'] ?? false) ? $field : static::guardSecret($field, 'wallet_config', $fieldName);
            }
        }

        $fields[] = Section::make('Google Pay')
            ->description('Configure Google Pay for this gateway')
            ->icon('heroicon-o-device-phone-mobile')
            ->schema($googlePayFields)
            ->columns(2)
            ->collapsible()
            ->columnSpanFull()
            ->visible(fn ($get, ?PaymentGateway $record) => PaymentGatewayType::tryFrom(static::chosenType($get, $record))?->supportsGooglePay() ?? false);

        return $schema->schema($fields);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('tenant'))
            ->columns([
                Tables\Columns\TextColumn::make('gateway_type')
                    ->label('Gateway')
                    ->formatStateUsing(fn (string $state) => PaymentGatewayType::tryFrom($state)?->getLabel() ?? $state)
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('display_name')
                    ->label('Display Name')
                    ->default(fn (PaymentGateway $record) => PaymentGatewayType::tryFrom($record->gateway_type)?->getLabel() ?? '-')
                    ->searchable(),

                Tables\Columns\TextColumn::make('show_in')
                    ->label('Shown in')
                    ->badge()
                    ->formatStateUsing(fn (?string $state, PaymentGateway $record) => match (true) {
                        static::isShownNowhere($record) => self::SHOWN_NOWHERE,
                        $state === PaymentGateway::SHOW_IN_ONLY => 'Only '.implode(', ', $record->show_in_countries ?? []),
                        $state === PaymentGateway::SHOW_IN_EXCEPT => 'All except '.implode(', ', $record->show_in_countries ?? []),
                        default => 'All countries',
                    })
                    ->color(fn (PaymentGateway $record) => static::isShownNowhere($record) ? 'warning' : 'gray')
                    ->icon(fn (PaymentGateway $record) => static::isShownNowhere($record) ? 'heroicon-m-exclamation-triangle' : null),

                Tables\Columns\IconColumn::make('is_enabled')
                    ->label('Enabled')
                    ->boolean()
                    ->sortable(),

                Tables\Columns\IconColumn::make('is_test_mode')
                    ->label('Test Mode')
                    ->boolean()
                    ->sortable(),

                Tables\Columns\TextColumn::make('sort_order')
                    ->label('Order')
                    ->sortable(),

                Tables\Columns\IconColumn::make('has_valid_config')
                    ->label('Valid Config')
                    ->boolean()
                    ->getStateUsing(fn (PaymentGateway $record) => $record->hasValidConfig())
                    ->tooltip(fn (PaymentGateway $record) => $record->hasValidConfig()
                        ? 'All required fields configured'
                        : 'Missing required credentials'),

                // Card 5.4: the Setup list's Payments step needs one switched-on provider that passed.
                Tables\Columns\IconColumn::make('connection_tested')
                    ->label('Test connection')
                    ->boolean()
                    ->getStateUsing(fn (PaymentGateway $record) => $record->passedConnectionTest())
                    // Card 6.2: only a pass with live keys (Test Mode off) counts for the Payments step.
                    ->tooltip(fn (PaymentGateway $record) => match (true) {
                        ! $record->passedConnectionTest() => 'Not passed with the saved keys yet',
                        $record->is_test_mode => 'Passed in Test Mode on '.$record->connection_tested_at->format('j M Y').'. Test again with live keys before you publish.',
                        default => 'Passed with live keys on '.$record->connection_tested_at->format('j M Y'),
                    }),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Last Updated')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('sort_order')
            ->filters([
                Tables\Filters\SelectFilter::make('gateway_type')
                    ->label('Gateway Type')
                    ->options(PaymentGatewayType::options()),

                Tables\Filters\TernaryFilter::make('is_enabled')
                    ->label('Enabled')
                    ->boolean(),

                Tables\Filters\TernaryFilter::make('is_test_mode')
                    ->label('Test Mode')
                    ->boolean(),
            ])
            ->actions([
                static::testConnectionAction(),
                static::testPaymentAction(),
                Actions\EditAction::make(),
                // Card 10.12: while Payments is closed the client can still look (no Edit).
                Actions\ViewAction::make()
                    ->hidden(fn (PaymentGateway $record): bool => (bool) auth()->user()?->can('update', $record)),
                Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** Card 4.2: one read-only call to the provider with the saved keys, per Test Mode. */
    public static function testConnectionAction(): Actions\Action
    {
        return Actions\Action::make('testConnection')
            ->label('Test connection')
            ->icon('heroicon-o-signal')
            ->tooltip('Checks the saved keys with the provider. No payment is made.')
            ->visible(fn (PaymentGateway $record) => PaymentConnectionTester::supports($record))
            ->authorize('update')
            ->action(function (PaymentGateway $record) {
                $result = app(PaymentConnectionTester::class)->test($record);

                $notification = Notification::make()->body($result->message);

                $result->ok
                    ? $notification->success()->title('Connection OK')
                    : $notification->danger()->title('Connection failed')->persistent();

                $notification->send();
            });
    }

    /** Card 5.2: a small sandbox payment through the provider's hosted page; Test Mode only. */
    public static function testPaymentAction(): Actions\Action
    {
        return Actions\Action::make('testPayment')
            ->label('Test payment')
            ->icon('heroicon-o-banknotes')
            ->tooltip('Makes a small sandbox payment on the provider\'s payment page. No order is placed.')
            ->visible(fn (PaymentGateway $record) => PaymentTestRunner::supports($record))
            ->authorize('update')
            ->modalHeading('Make a test payment')
            ->modalDescription('Creates a small payment in the provider\'s sandbox with the saved keys. You pay it with the provider\'s test card or test account; no order is placed and it is not counted in sales.')
            ->modalSubmitActionLabel('Create test payment')
            ->schema(fn (PaymentGateway $record) => [
                Forms\Components\Select::make('currency')
                    ->label('Currency')
                    ->options(collect(PaymentTestRunner::CURRENCIES[$record->gateway_type] ?? [])
                        ->mapWithKeys(fn (string $currency) => [$currency => $currency.' '.PaymentTestRunner::amountFor($currency)]))
                    ->default(PaymentTestRunner::CURRENCIES[$record->gateway_type][0] ?? null)
                    ->required()
                    ->selectablePlaceholder(false),
            ])
            ->action(function (Actions\Action $action, PaymentGateway $record, array $data) {
                $run = app(PaymentTestRunner::class)->start($record, $data['currency'], auth()->user());

                $action->redirect(static::getUrl('test-payment', ['record' => $record, 'run' => $run->uuid]));
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaymentGateways::route('/'),
            'create' => Pages\CreatePaymentGateway::route('/create'),
            'edit' => Pages\EditPaymentGateway::route('/{record}/edit'),
            // Card 10.12: read-only while the client's Payments step is closed.
            'view' => Pages\ViewPaymentGateway::route('/{record}'),
            'test-payment' => Pages\TestPayment::route('/{record}/test-payment/{run}'),
        ];
    }

    // Each client sees only their own gateways; staff see every client's.
    public static function getEloquentQuery(): Builder
    {
        return ScopesToClient::apply(parent::getEloquentQuery());
    }

    // Gateways always belong to the creating user's client; staff have none to create for. Who may open
    // Payments at all (not editors: PSP secrets) and who may add a provider (owners: it needs the keys)
    // lives in PaymentGatewayPolicy.
    public static function canCreate(): bool
    {
        return parent::canCreate() && ScopesToClient::tenantId() !== null;
    }

    public static function getNavigationBadge(): ?string
    {
        $tenantId = ScopesToClient::tenantId();

        if ($tenantId === null) {
            return null;
        }

        $enabledCount = PaymentGateway::where('tenant_id', $tenantId)
            ->where('is_enabled', true)
            ->count();

        return $enabledCount > 0 ? (string) $enabledCount : null;
    }
}
