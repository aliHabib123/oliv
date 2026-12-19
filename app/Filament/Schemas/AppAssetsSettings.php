<?php

namespace App\Filament\Schemas;

use App\Filament\Forms\Components\MissingUpload;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Rules\AppImage;
use App\Support\StoredImage;
use Closure;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Illuminate\Validation\ValidationException;

/**
 * The app icon, splash image and splash colour the client's app build uses (exported by
 * `php artisan client:app-assets`). Staff set them on the Client form (card 5.1), next to
 * Firebase; the client's owner and admins on Branding (card 6.1). Both use the same fields, so
 * an image is checked the same way wherever it is uploaded. Images are paths on the public disk
 * in the client's own app-assets folder (card 3.19). The icon's background in the build is the
 * client's accent colour, so there is no separate field for it.
 */
class AppAssetsSettings
{
    public const DIRECTORY = Tenant::APP_ASSETS_DIRECTORY;

    /** Staff section on the Client edit form. */
    public static function make(): Section
    {
        $folder = fn (Tenant $record): string => $record->appAssetsFolder();

        return Section::make('App icon and splash')
            ->key('app-assets')
            ->description('Used when the client\'s app is built. The client can also upload these on their Branding page.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                // Card 10.3: the icon and splash go into the app build.
                NewBuildNotice::make(fn (?Tenant $record): ?Tenant => $record, 'app-assets-new-build-notice', staff: true),
                ...self::fields($folder),
            ])
            ->columns(2)
            ->columnSpanFull();
    }

    /** Image fields whose saved value is a path on the public disk. */
    public const IMAGE_FIELDS = ['app_icon', 'app_splash'];

    /**
     * Filament checks and stores only new uploads; a path already in the form state is saved as it
     * is. So a path is accepted only when it is the client's current one or a file in the client's
     * own app-assets folder (a new upload lands there), never another client's or any other file.
     *
     * @param  array<string, mixed>  $state  form state with app_icon / app_splash at the top
     * @param  string  $errorPath  state path the errors are reported under, e.g. "data."
     *
     * @throws ValidationException
     */
    public static function assertOwnPaths(Tenant $tenant, array $state, string $errorPath = 'data.'): void
    {
        $errors = [];

        foreach (self::IMAGE_FIELDS as $field) {
            foreach (array_filter((array) ($state[$field] ?? null), fn ($value): bool => $value !== null && $value !== '') as $value) {
                if (! is_string($value) || ($value !== $tenant->getOriginal($field) && ! $tenant->ownsAppAsset($value))) {
                    $errors[$errorPath.$field] = 'Upload the image again.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The icon, splash and splash colour fields, named app_icon, app_splash and app_splash_color.
     *
     * @param  Closure(): string  $folder  the client's app-assets folder (Filament injects its arguments)
     * @return array<int, Component|Field>
     */
    public static function fields(Closure $folder): array
    {
        return [
            MissingUpload::apply(FileUpload::make('app_icon'))
                ->label('App icon')
                ->helperText('A square PNG, at least 1024 × 1024 px, with no transparency. The App Store and Google Play add the rounded corners. On Android the icon sits on your accent colour.')
                ->image()
                ->acceptedFileTypes(['image/png'])
                ->rule(AppImage::icon())
                ->disk(StoredImage::DISK)
                ->directory($folder)
                ->maxSize(5 * 1024)
                ->imagePreviewHeight('160'),

            MissingUpload::apply(FileUpload::make('app_splash'))
                ->label('Splash image')
                ->helperText('Shown in the middle of the screen while the app starts. A square PNG, at least 960 × 960 px. Keep the logo inside the middle two thirds: Android shows it in a circle.')
                ->image()
                ->acceptedFileTypes(['image/png'])
                ->rule(AppImage::splash())
                ->disk(StoredImage::DISK)
                ->directory($folder)
                ->maxSize(5 * 1024)
                ->imagePreviewHeight('160'),

            ColorPicker::make('app_splash_color')
                ->label('Splash background colour')
                ->helperText('Behind the splash image. Leave empty for white.')
                ->placeholder('#FFFFFF')
                ->regex('/^#[0-9a-fA-F]{6}$/')
                ->validationMessages(['regex' => 'Pick a colour such as #1A2B3C.'])
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? strtoupper($state) : null),
        ];
    }
}
