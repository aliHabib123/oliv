<?php

namespace App\Filament\Resources\Themes\Schemas;

use App\Filament\Forms\Components\MissingUpload;
use App\Models\Theme;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** Card 8.4: what clients see of an industry in the template picker. */
class ThemeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('How clients see this industry')
                    ->description(fn (?Theme $record): string => 'Theme: '.($record?->name ?? '').'. Fonts, colors and sections are set on Design system.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('industry_name')
                            ->label('Industry name')
                            ->required()
                            ->maxLength(60)
                            ->placeholder('Fashion and lifestyle')
                            ->helperText('The name on the industry card.'),

                        TextInput::make('sort_order')
                            ->label('Order')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Lower numbers show first. You can also drag industries in the list.'),

                        TextInput::make('industry_examples')
                            ->label('Examples')
                            ->maxLength(120)
                            ->placeholder('Clothing, shoes, accessories')
                            ->helperText('The kinds of stores it suits, as clients would say them. Shown under the name.')
                            ->columnSpanFull(),

                        Select::make('industry_icon')
                            ->label('Icon')
                            ->options(Theme::INDUSTRY_ICONS)
                            ->in(array_keys(Theme::INDUSTRY_ICONS))
                            ->placeholder('Shop front (default)')
                            ->helperText('Shown on the card unless you add an image.'),

                        MissingUpload::apply(FileUpload::make('industry_image'))
                            ->label('Image')
                            ->image()
                            ->disk('public')
                            ->directory('industries')
                            ->maxSize(1024)
                            ->imageAspectRatio('1:1')
                            ->helperText('Optional, used instead of the icon. Square, at least 160 x 160 pixels.'),
                    ]),
            ]);
    }
}
