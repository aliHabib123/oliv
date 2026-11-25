<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Resources\PaymentGatewayResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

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
        ];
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

                        FileUpload::make('ecommerce.payment_options_image')
                            ->label('Payment methods image')
                            ->image()
                            ->disk('public')
                            ->directory('app-settings/payment-options')
                            ->helperText('An image of the payment methods you accept.'),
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
