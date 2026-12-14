<?php

namespace App\Filament\Resources\AddonPricings\Schemas;

use App\Models\Addon;
use App\Models\Country;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class AddonPricingForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('addon_id')
                    ->label('Add-on')
                    ->relationship('addon', 'name', fn ($query) => $query->where('priced_on_request', false))
                    ->required()
                    ->searchable()
                    ->live()
                    ->helperText('Add-ons priced on request have no price.'),

                Select::make('country_code')
                    ->label('Country')
                    ->options(Country::pluck('name', 'code'))
                    ->required()
                    ->searchable()
                    ->reactive(),

                TextInput::make('price')
                    ->label(fn (Get $get) => Addon::find($get('addon_id'))?->isHourly() ? 'Price per hour' : 'Price (charged once)')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->step(0.01)
                    ->visible(fn (Get $get) => self::isOneTime($get))
                    ->prefix(fn (Get $get) => self::priceLabel($get)),

                TextInput::make('monthly_price')
                    ->label('Monthly Price')
                    ->numeric()
                    ->required()
                    ->hidden(fn (Get $get) => self::isOneTime($get))
                    ->step(0.01)
                    ->prefix(fn (Get $get) => self::priceLabel($get))
                    ->helperText('Enter monthly price'),

                TextInput::make('yearly_price')
                    ->label('Yearly Price')
                    ->numeric()
                    ->required()
                    ->hidden(fn (Get $get) => self::isOneTime($get))
                    ->step(0.01)
                    ->prefix(fn (Get $get) => self::priceLabel($get))
                    ->helperText('Usually same as monthly × 12'),

                TextInput::make('stripe_monthly_price_id')
                    ->label('Stripe Monthly Price ID')
                    ->maxLength(255)
                    ->hidden(fn (Get $get) => self::isOneTime($get))
                    ->helperText('From Stripe dashboard'),

                TextInput::make('stripe_yearly_price_id')
                    ->label('Stripe Yearly Price ID')
                    ->maxLength(255)
                    ->hidden(fn (Get $get) => self::isOneTime($get))
                    ->helperText('From Stripe dashboard'),

                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true)
                    ->required(),
            ]);
    }

    private static function isOneTime(Get $get): bool
    {
        return (bool) Addon::find($get('addon_id'))?->isOneTime();
    }

    /** What prices are shown with on screen ("AED"), not the stored symbol. */
    private static function priceLabel(Get $get): ?string
    {
        return Country::firstWhere('code', $get('country_code'))?->priceLabel();
    }
}
