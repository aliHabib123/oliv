<?php

namespace App\Filament\Resources\Presets\Schemas;

use App\Filament\Forms\Components\MissingUpload;
use App\Models\Preset;
use App\Models\Theme;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class PresetForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),

                Select::make('theme_id')
                    ->label('Industry')
                    ->relationship('theme', 'name', fn (Builder $query) => $query->ordered())
                    ->getOptionLabelFromRecordUsing(fn (Theme $record): string => "{$record->name} ({$record->industryLabel()})")
                    ->helperText('Clients see this template under this industry when they pick a template.')
                    ->live()
                    ->required(),

                // Card 8.4: what clients read under the template's phone in the template picker.
                TextInput::make('best_for')
                    ->label('Best for')
                    ->prefix('Best for')
                    ->maxLength(80)
                    ->placeholder('stores with many categories and brands')
                    ->helperText('Shown under the template\'s name in the template picker: "Best for ...". Finish the sentence in a few words.'),

                Textarea::make('description')
                    ->label('Description')
                    ->rows(2)
                    ->maxLength(255)
                    ->helperText('One sentence on how the Home screen is laid out, shown under "Best for".')
                    ->columnSpanFull(),

                Select::make('style')
                    ->options([
                        'modern' => 'Modern',
                        'classic' => 'Classic',
                        'minimal' => 'Minimal',
                        'bold' => 'Bold',
                        'elegant' => 'Elegant',
                        'playful' => 'Playful',
                    ])
                    ->searchable()
                    ->nullable()
                    ->hidden(),

                MissingUpload::apply(FileUpload::make('preview_image'))
                    ->label('Preview Image')
                    ->image()
                    ->disk('public')
                    ->directory('templates/previews')
                    ->maxSize(5120)
                    ->helperText('Preset preview screenshot (max 5MB)')
                    ->columnSpanFull(),

                Toggle::make('is_active')
                    ->label('Active')
                    ->helperText('Clients can pick active templates. An industry has at most '.Preset::MAX_ACTIVE_PER_THEME.' active templates, shown side by side.')
                    ->default(true)
                    ->rule(fn (Get $get, ?Preset $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                        $theme = Theme::find($get('theme_id'));

                        if (! $value || $theme === null || Preset::activeCountForTheme($theme->id, $record?->id) < Preset::MAX_ACTIVE_PER_THEME) {
                            return;
                        }

                        $fail($theme->industryLabel().' already has '.Preset::MAX_ACTIVE_PER_THEME.' active templates, the most clients can choose from. Turn one of them off first, or save this one as inactive.');
                    }),
            ]);
    }
}
