<?php

namespace App\Filament\Resources\Addons\Schemas;

use App\Enums\AddonBillingType;
use App\Enums\AddonUnit;
use App\Models\Addon;
use Filament\Forms;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class AddonForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('subtitle')
                    ->maxLength(255)
                    ->helperText('Short subtitle shown in addon cards')
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('key')
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->maxLength(255)
                    ->helperText('Unique identifier for programmatic access (e.g., whatsapp_support)')
                    ->regex('/^[a-z0-9_-]+$/')
                    ->placeholder('e.g., whatsapp_support'),

                Forms\Components\Textarea::make('description')
                    ->rows(3)
                    ->helperText('Full description shown in view more modal')
                    ->columnSpanFull(),

                Forms\Components\FileUpload::make('image')
                    ->label('Image')
                    ->image()
                    ->disk('public')
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                    ->maxSize(5120)
                    ->helperText('Optional image or GIF (max 5MB)')
                    ->directory('addons/images')
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('video')
                    ->label('Video URL')
                    ->url()
                    ->maxLength(255)
                    ->helperText('Optional video URL (YouTube, Vimeo, etc.)')
                    ->columnSpanFull(),

                Forms\Components\Select::make('billing_type')
                    ->label('Charged')
                    ->options(AddonBillingType::options())
                    ->default(AddonBillingType::Recurring->value)
                    ->required()
                    ->live()
                    ->helperText('Recurring add-ons are billed with the plan; one-time extras are paid once per purchase. Prices per country are set under Add-on Pricing.'),

                Forms\Components\Select::make('unit')
                    ->label('Sold')
                    ->options(AddonUnit::options())
                    ->default(AddonUnit::Once->value)
                    ->required(fn (Get $get) => self::isOneTime($get))
                    ->visible(fn (Get $get) => self::isOneTime($get))
                    ->helperText('Per hour: the client chooses a number of hours (1 to '.Addon::MAX_HOURS.').'),

                Forms\Components\Toggle::make('priced_on_request')
                    ->label('Priced on request')
                    ->live()
                    ->helperText('No price online: clients ask us for a price instead of buying it.'),

                Forms\Components\TextInput::make('price')
                    ->required()
                    ->numeric()
                    ->prefix('$')
                    ->minValue(0)
                    ->hidden(fn (Get $get) => (bool) $get('priced_on_request')),

                Forms\Components\Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),
            ]);
    }

    private static function isOneTime(Get $get): bool
    {
        $type = $get('billing_type');

        return ($type instanceof AddonBillingType ? $type : AddonBillingType::tryFrom((string) $type)) === AddonBillingType::OneTime;
    }
}
