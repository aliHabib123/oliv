<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Schemas\ThemePicker;
use BackedEnum;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class Branding extends AppConfigurationPage
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-paint-brush';

    protected static ?string $navigationLabel = 'Branding';

    protected static ?string $title = 'Branding';

    protected static ?string $slug = 'branding';

    protected static ?int $navigationSort = 1;

    public static function fields(): array
    {
        return [
            'basic.app_name',
            'basic.logo',
            'basic.primary_color',
            'basic.secondary_color',
        ];
    }

    protected function savedMessage(): string
    {
        return 'Branding saved';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Your app')
                    ->description('The name, logo and colors shoppers see.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('basic.app_name')
                            ->label('App name')
                            ->maxLength(255)
                            ->required()
                            ->placeholder('e.g., My Store'),

                        FileUpload::make('basic.logo')
                            ->label('Logo')
                            ->image()
                            ->disk('public')
                            ->directory('app-settings')
                            ->columnSpanFull(),

                        ColorPicker::make('basic.primary_color')
                            ->label('Primary color')
                            ->placeholder('#000000'),

                        ColorPicker::make('basic.secondary_color')
                            ->label('Secondary color')
                            ->placeholder('#ffffff'),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
            ThemePicker::make(fn () => $this->tenant()),
        ]);
    }
}
