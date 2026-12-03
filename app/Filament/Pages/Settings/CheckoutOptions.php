<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Forms\Components\MissingUpload;
use App\Filament\Resources\PaymentGatewayResource;
use App\Support\CurrencyExponent;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

class CheckoutOptions extends AppConfigurationPage
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?string $navigationLabel = 'Checkout options';

    protected static ?string $title = 'Checkout options';

    protected static ?string $slug = 'checkout-options';

    protected static ?int $navigationSort = 3;

    public static function fields(): array
    {
        return [
            'ecommerce.shipping_promise',
            'ecommerce.payment_options_image',
            'ecommerce.tabby_enabled',
            'ecommerce.tabby_text',
            'ecommerce.tamara_enabled',
            'ecommerce.tamara_text',
            'checkout.currency',
            'checkout.minimum_order_amount',
            'checkout.free_delivery_threshold',
        ];
    }

    public static function optionalFields(): array
    {
        return [
            'checkout.currency',
            'checkout.minimum_order_amount',
            'checkout.free_delivery_threshold',
        ];
    }

    /**
     * Currencies the portal offers for the basket amounts (2 decimals, or 3 for KWD / BHD / OMR).
     */
    public const CURRENCIES = ['AED', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'EGP', 'USD', 'EUR', 'GBP'];

    private const AMOUNTS = ['checkout.minimum_order_amount', 'checkout.free_delivery_threshold'];

    private static function currency(Get $get): string
    {
        $currency = $get('checkout.currency');

        return is_string($currency) && $currency !== '' ? $currency : CurrencyExponent::DEFAULT_CURRENCY;
    }

    /**
     * Typed in the store currency ("60", "10.500"), stored in its minor units (6000, 10500)
     * together with checkout.currency, so the amounts are never ambiguous.
     */
    private static function amountField(string $path): TextInput
    {
        return TextInput::make($path)
            ->numeric()
            ->minValue(0)
            ->maxValue(1_000_000)
            ->step(fn (Get $get): float => 10 ** -CurrencyExponent::for(self::currency($get)))
            ->prefix(fn (Get $get): string => self::currency($get))
            ->rules([
                fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    $currency = self::currency($get);
                    $decimals = CurrencyExponent::for($currency);

                    if (filled($value) && ! preg_match('/^\d+(\.\d{0,'.$decimals.'})?$/', trim((string) $value))) {
                        $fail("{$currency} amounts have at most {$decimals} decimals.");
                    }
                },
            ]);
    }

    /** Stored minor units -> what the client typed, in the saved currency. */
    protected function prepareForForm(array $config): array
    {
        $currency = Arr::get($config, 'checkout.currency') ?: CurrencyExponent::DEFAULT_CURRENCY;
        Arr::set($config, 'checkout.currency', $currency);

        foreach (self::AMOUNTS as $path) {
            $minor = Arr::get($config, $path);
            Arr::set($config, $path, is_int($minor) ? CurrencyExponent::fromMinor($minor, $currency) : null);
        }

        return $config;
    }

    /** Amounts -> minor units of the chosen currency; the currency is kept only next to an amount. */
    protected function prepareForStorage(array $state): array
    {
        $currency = Arr::get($state, 'checkout.currency') ?: CurrencyExponent::DEFAULT_CURRENCY;
        $any = false;

        foreach (self::AMOUNTS as $path) {
            $value = Arr::get($state, $path);
            $minor = filled($value) ? CurrencyExponent::toMinor((string) $value, $currency) : null;
            Arr::set($state, $path, $minor);
            $any = $any || $minor !== null;
        }

        Arr::set($state, 'checkout.currency', $any ? $currency : null);

        return $state;
    }

    protected function savedMessage(): string
    {
        return 'Checkout options saved';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Shipping and payment')
                    ->description('What shoppers see about shipping and the ways they can pay.')
                    ->schema([
                        TextInput::make('ecommerce.shipping_promise')
                            ->label('Shipping promise')
                            ->maxLength(255)
                            ->placeholder('e.g., Free shipping on orders over $50')
                            ->helperText('Short line shown to shoppers about shipping.'),

                        MissingUpload::apply(FileUpload::make('ecommerce.payment_options_image'))
                            ->label('Payment methods image')
                            ->image()
                            ->disk('public')
                            ->directory('app-settings/payment-options')
                            ->helperText('An image of the payment methods you accept.'),
                    ]),

                Section::make('Basket')
                    ->description('Amounts are what the basket costs after discounts, before delivery. Leave a field empty to turn it off.')
                    ->columns(2)
                    ->schema([
                        Select::make('checkout.currency')
                            ->label('Store currency')
                            ->options(array_combine(self::CURRENCIES, self::CURRENCIES))
                            ->default(CurrencyExponent::DEFAULT_CURRENCY)
                            ->selectablePlaceholder(false)
                            ->live()
                            ->helperText('Use the currency your Shopify store sells in. The amounts below are in it.')
                            ->columnSpanFull(),

                        self::amountField('checkout.minimum_order_amount')
                            ->label('Minimum order')
                            ->placeholder('e.g., 60')
                            ->helperText('Shoppers can\'t check out until their basket reaches this amount.'),

                        self::amountField('checkout.free_delivery_threshold')
                            ->label('Free delivery from')
                            ->placeholder('e.g., 150')
                            ->helperText('The basket tells shoppers how much more to add for free delivery.'),
                    ]),

                Section::make('Pay later')
                    ->description('Show Tabby or Tamara to shoppers. Your Tabby and Tamara account keys are under Payments.')
                    ->afterHeader([
                        Action::make('openPayments')
                            ->label('Payments')
                            ->link()
                            ->url(fn (): string => PaymentGatewayResource::getUrl()),
                    ])
                    ->schema([
                        Checkbox::make('ecommerce.tabby_enabled')
                            ->label('Offer Tabby')
                            ->helperText('Buy now, pay later with Tabby.')
                            ->live(),

                        TextInput::make('ecommerce.tabby_text')
                            ->label('Tabby message')
                            ->maxLength(255)
                            ->placeholder('e.g., Split in 4. No interest, no fees')
                            ->visible(fn (Get $get): bool => (bool) $get('ecommerce.tabby_enabled')),

                        Checkbox::make('ecommerce.tamara_enabled')
                            ->label('Offer Tamara')
                            ->helperText('Buy now, pay later with Tamara.')
                            ->live(),

                        TextInput::make('ecommerce.tamara_text')
                            ->label('Tamara message')
                            ->maxLength(255)
                            ->placeholder('e.g., Pay in 3 easy installments')
                            ->visible(fn (Get $get): bool => (bool) $get('ecommerce.tamara_enabled')),
                    ]),
            ]);
    }
}
