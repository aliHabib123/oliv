<?php

namespace App\Filament\Schemas;

use App\Filament\Forms\Components\MissingUpload;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Rules\AppImage;
use App\Support\StoredImage;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Section;

/**
 * App icon and splash on the Client form (card 5.1), staff only, next to Firebase: the images the
 * client's app build uses (exported by `php artisan client:app-assets`). Stored as paths on the
 * public disk (card 3.19). A client without its own gets the YottoCode default in the build.
 */
class AppAssetsSettings
{
    public const DIRECTORY = Tenant::APP_ASSETS_DIRECTORY;

    public static function make(): Section
    {
        return Section::make('App icon and splash')
            ->key('app-assets')
            ->description('Used when the client\'s app is built. Leave empty to use the YottoCode default. Only YottoCode staff see this.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                MissingUpload::apply(FileUpload::make('app_icon'))
                    ->label('App icon')
                    ->helperText('A square PNG, at least 1024 × 1024 px, with no transparency. The App Store and Google Play add the rounded corners.')
                    ->image()
                    ->acceptedFileTypes(['image/png'])
                    ->rule(AppImage::icon())
                    ->disk(StoredImage::DISK)
                    ->directory(fn (Tenant $record): string => $record->appAssetsFolder())
                    ->maxSize(5 * 1024)
                    ->imagePreviewHeight('160'),

                MissingUpload::apply(FileUpload::make('app_splash'))
                    ->label('Splash image')
                    ->helperText('A PNG shown in the middle of the screen while the app starts; square and at least 960 × 960 px works best. Keep the logo inside the middle two thirds: Android shows it in a circle.')
                    ->image()
                    ->acceptedFileTypes(['image/png'])
                    ->rule(AppImage::splash())
                    ->disk(StoredImage::DISK)
                    ->directory(fn (Tenant $record): string => $record->appAssetsFolder())
                    ->maxSize(5 * 1024)
                    ->imagePreviewHeight('160'),

                ColorPicker::make('app_splash_color')
                    ->label('Splash background colour')
                    ->helperText('Behind the splash image, and behind the app icon on Android. Leave empty for white.')
                    ->placeholder('#FFFFFF')
                    ->regex('/^#[0-9a-fA-F]{6}$/')
                    ->validationMessages(['regex' => 'Pick a colour such as #1A2B3C.'])
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? strtoupper($state) : null),
            ])
            ->columns(2)
            ->columnSpanFull();
    }
}
