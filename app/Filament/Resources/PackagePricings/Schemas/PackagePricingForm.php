<?php

namespace App\Filament\Resources\PackagePricings\Schemas;

use App\Models\Country;
use App\Models\Package;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class PackagePricingForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('package_id')
                    ->label('Plan')
                    ->options(Package::orderBy('sort_order')->orderBy('id')->pluck('name', 'id'))
                    ->required()
                    ->searchable(),

                Select::make('country_code')
                    ->label('Country')
                    ->options(Country::pluck('name', 'code'))
                    ->required()
                    ->searchable()
                    ->reactive()
                    ->unique(
                        ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule, $get) => $rule->where('package_id', $get('package_id')),
                    )
                    ->validationMessages(['unique' => 'This plan already has a price for this country.']),

                TextInput::make('monthly_price')
                    ->label('Monthly Price')
                    ->numeric()
                    ->required()
                    ->step(0.01)
                    ->prefix(fn ($get) => self::priceLabel($get))
                    ->helperText('Enter monthly price'),

                TextInput::make('yearly_price')
                    ->label('Yearly Price')
                    ->numeric()
                    ->required()
                    ->step(0.01)
                    ->prefix(fn ($get) => self::priceLabel($get))
                    ->helperText('The price for a whole year. The sign-up page shows the saving against 12 monthly payments.'),

                TextInput::make('setup_fee')
                    ->label('One-time Setup Fee')
                    ->numeric()
                    ->required()
                    ->default(0)
                    ->step(0.01)
                    ->prefix(fn ($get) => self::priceLabel($get))
                    ->helperText('Charged once with the first payment. 0 for no setup fee'),

                TextInput::make('stripe_monthly_price_id')
                    ->label('Stripe Monthly Price ID')
                    ->maxLength(255)
                    ->helperText('From Stripe dashboard'),

                TextInput::make('stripe_yearly_price_id')
                    ->label('Stripe Yearly Price ID')
                    ->maxLength(255)
                    ->helperText('From Stripe dashboard'),

                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true)
                    ->required(),
            ]);
    }

    /** What prices are shown with on screen ("AED"), not the stored symbol. */
    private static function priceLabel($get): ?string
    {
        return Country::firstWhere('code', $get('country_code'))?->priceLabel();
    }
}
