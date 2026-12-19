<?php

namespace App\Filament\Resources\Themes\Schemas;

use App\Enums\HomeLayoutMode;
use App\Filament\Forms\Components\MissingUpload;
use App\Models\Theme;
use App\Services\Home\HomeLayoutChoice;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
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

                        // Card 8.7: shown when clients pick their top-level categories, and the layout recommended to them.
                        TagsInput::make('top_category_examples')
                            ->label('Top-level category examples')
                            ->placeholder('Add an example')
                            ->reorderable()
                            ->nestedRecursiveRules(['string', 'max:30'])
                            ->rules(['array', 'max:4'])
                            ->helperText('Two or three typical first groups in this industry, like Men, Women, Kids. Clients see them when they pick their top-level categories.'),

                        Select::make('default_home_layout_mode')
                            ->label('Recommended Home screen')
                            ->options(HomeLayoutChoice::titles())
                            ->in(array_column(HomeLayoutMode::cases(), 'value'))
                            ->default(HomeLayoutMode::FALLBACK->value)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->helperText('Preselected and marked "Recommended" for clients in this industry who haven\'t chosen yet. Their apps use it until they choose.'),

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
