<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Forms\Components\MissingUpload;
use App\Filament\Schemas\AppAssetsSettings;
use App\Filament\Schemas\ThemePicker;
use App\Models\Tenant;
use BackedEnum;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The client's Branding page: one Branding section (name, logo, colors), the app icon and splash
 * (card 6.1), then a collapsed "Industry and template" section to see and, optionally, change the industry
 * (card 3.22). Owners and admins only, like every settings page; editors don't see it.
 */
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

    /** Card 6.1: the icon and splash live on the client, not in the app config the app reads. */
    private const APP_ASSET_FIELDS = ['app_icon', 'app_splash', 'app_splash_color'];

    protected function prepareForForm(array $config): array
    {
        return [...$config, ...$this->tenant()->only(self::APP_ASSET_FIELDS)];
    }

    /** Card 6.1: only a new upload or the client's own stored image is accepted (no other path). */
    protected function prepareForStorage(array $state): array
    {
        AppAssetsSettings::assertOwnPaths($this->tenant(), $state);

        return $state;
    }

    protected function afterSave(array $state): void
    {
        $values = [];

        foreach (self::APP_ASSET_FIELDS as $field) {
            $value = $state[$field] ?? null;
            $values[$field] = is_string($value) && $value !== '' ? $value : null;
        }

        // A replaced icon or splash file is removed by the Tenant model (cards 5.1, 8.2).
        $this->tenant()->forceFill($values)->save();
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
                Section::make('Branding')
                    ->description('The name, logo and colors shoppers see.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('basic.app_name')
                            ->label('App name')
                            ->maxLength(255)
                            ->required()
                            ->placeholder('e.g., My Store'),

                        MissingUpload::apply(FileUpload::make('basic.logo'))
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

                Section::make('App icon and splash screen')
                    ->key('app-assets')
                    ->description('The icon on the phone\'s home screen and the image shown while your app opens. We use them when we build your app.')
                    ->columns(2)
                    ->schema(AppAssetsSettings::fields(fn (): string => $this->tenant()->appAssetsFolder())),

                // Resolved from the session on every call, never from component state.
                ThemePicker::forClient(fn (): ?Tenant => auth()->user()?->tenant),
            ]);
    }
}
