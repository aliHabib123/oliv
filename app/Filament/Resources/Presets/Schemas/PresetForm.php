<?php

namespace App\Filament\Resources\Presets\Schemas;

use App\Filament\Forms\Components\MissingUpload;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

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
                    ->label('Theme')
                    ->relationship('theme', 'name')
                    ->helperText('Clients only see presets made for their theme.')
                    ->required(),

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
                    ->default(true),
            ]);
    }
}
