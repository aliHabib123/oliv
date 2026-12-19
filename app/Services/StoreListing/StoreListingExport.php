<?php

namespace App\Services\StoreListing;

use App\Enums\StoreAssetKind;
use App\Models\StoreListing;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Support\LocalizedText;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ZipArchive;

/**
 * Card 10.9: the client's store listing for staff, per store: plain text to paste into App Store
 * Connect or Play Console, JSON laid out as fastlane's metadata folders (deliver for the App Store,
 * supply for Google Play; each file path => its text), and a zip of the pictures. A field the
 * client left empty falls back to what we already know (StoreListings::known()), else stays empty
 * for staff to write.
 */
class StoreListingExport
{
    public const APP_STORE = 'app-store';

    public const GOOGLE_PLAY = 'google-play';

    public const STORES = [self::APP_STORE => 'App Store', self::GOOGLE_PLAY => 'Google Play'];

    /** Our language codes as each store names them (fastlane's locale folders). */
    private const APPLE_LOCALES = ['en' => 'en-US', 'ar' => 'ar-SA', 'fr' => 'fr-FR', 'es' => 'es-ES', 'it' => 'it'];

    private const GOOGLE_LOCALES = ['en' => 'en-US', 'ar' => 'ar', 'fr' => 'fr-FR', 'es' => 'es-ES', 'it' => 'it-IT'];

    public static function appleLocale(string $code): string
    {
        return self::APPLE_LOCALES[$code] ?? $code;
    }

    public static function googleLocale(string $code): string
    {
        return self::GOOGLE_LOCALES[$code] ?? $code;
    }

    /**
     * The listing as staff use it: saved values, with what we know filling empty ones.
     *
     * @return array<string, mixed>
     */
    public static function values(Tenant $tenant): array
    {
        $listing = StoreListings::of($tenant) ?? new StoreListing;
        $known = StoreListings::known($tenant);
        $values = [];

        foreach ($listing->getFillable() as $field) {
            $values[$field] = $listing->getAttribute($field);
        }

        foreach ($known as $field => $value) {
            if (blank($values[$field] ?? null)) {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    /**
     * The client's languages (default first), then any other language the listing has text in.
     *
     * @return list<string>
     */
    public static function languages(Tenant $tenant, array $values): array
    {
        $codes = ClientLanguages::codesOf($tenant);

        foreach (StoreListing::TEXTS as $text) {
            foreach (array_keys(LocalizedText::clean($values[$text] ?? null) ?? []) as $code) {
                if (! in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
        }

        return $codes;
    }

    /** One store's listing as plain text, every language, ready to paste. */
    public function text(Tenant $tenant, string $store): string
    {
        $this->assertStore($store);
        $values = self::values($tenant);
        $apple = $store === self::APP_STORE;
        $empty = '(empty: YottoCode writes it)';
        $line = fn (string $label, ?string $value): string => $label.': '.(filled($value) ? $value : $empty);

        $out = [
            self::STORES[$store].' listing for '.$tenant->name,
            'Exported '.now()->toDateTimeString().' UTC',
            '',
            $line('Category', $apple ? StoreCategories::appleLabel($values['apple_category']) : StoreCategories::googleLabel($values['google_category'])),
            $line('Support email', $values['support_email']),
            $line('Support URL', $values['support_url']),
            $line('Privacy policy URL', $values['privacy_url']),
        ];

        if ($apple) {
            $out[] = $line('Marketing URL', $values['marketing_url']);
        }

        foreach (self::languages($tenant, $values) as $code) {
            $out[] = '';
            $out[] = '=== '.ClientLanguages::name($code).' ('.($apple ? self::appleLocale($code) : self::googleLocale($code)).') ===';

            foreach ($this->texts($store) as $field => $label) {
                $text = $values[$field][$code] ?? null;
                $out[] = '';
                $out[] = $label.' (max '.StoreListing::MAX[$field].'):';
                $out[] = filled($text) ? $text : $empty;
            }
        }

        $out[] = '';
        $out[] = '=== Questions ===';
        $out[] = $line('Collects personal data beyond sign-in and orders', self::yesNo($values['collects_personal_data'], $values['personal_data_details']));
        $out[] = $line('Ads in the app', self::yesNo($values['has_ads']));
        $out[] = $line('Age restrictions', self::yesNo($values['age_restricted'], $values['age_restriction_details']));

        return implode("\n", $out)."\n";
    }

    /**
     * One store's listing as fastlane's metadata folders: deliver (metadata/<locale>/name.txt, ...,
     * metadata/primary_category.txt) for the App Store, supply (metadata/android/<locale>/title.txt,
     * ...) for Google Play. Only files with text are listed; "notes" holds what has no file.
     *
     * @return array{store: string, client: string, exported_at: string, files: array<string, string>, notes: array<string, mixed>}
     */
    public function fastlane(Tenant $tenant, string $store): array
    {
        $this->assertStore($store);
        $values = self::values($tenant);
        $files = [];

        foreach (self::languages($tenant, $values) as $code) {
            foreach ($this->texts($store) as $field => $label) {
                $text = $values[$field][$code] ?? null;

                if (filled($text)) {
                    $files[$this->fastlanePath($store, $code, $field)] = $text;
                }
            }

            if ($store === self::APP_STORE) {
                foreach (['support_url' => 'support_url', 'marketing_url' => 'marketing_url', 'privacy_url' => 'privacy_url'] as $field => $file) {
                    if (filled($values[$field])) {
                        $files['metadata/'.self::appleLocale($code)."/{$file}.txt"] = $values[$field];
                    }
                }
            }
        }

        $category = $store === self::APP_STORE ? $values['apple_category'] : $values['google_category'];

        if ($store === self::APP_STORE && filled($category)) {
            $files['metadata/primary_category.txt'] = $category;
        }

        return [
            'store' => $store,
            'client' => $tenant->name,
            'exported_at' => now()->toIso8601String(),
            'files' => $files,
            'notes' => array_filter([
                'category' => $store === self::GOOGLE_PLAY ? $category : null,
                'support_email' => $values['support_email'],
                'support_url' => $store === self::GOOGLE_PLAY ? $values['support_url'] : null,
                'privacy_url' => $store === self::GOOGLE_PLAY ? $values['privacy_url'] : null,
                'collects_personal_data' => $values['collects_personal_data'],
                'personal_data_details' => $values['personal_data_details'],
                'has_ads' => $values['has_ads'],
                'age_restricted' => $values['age_restricted'],
                'age_restriction_details' => $values['age_restriction_details'],
            ], fn (mixed $value): bool => $value !== null),
        ];
    }

    /**
     * A zip of the client's pictures laid out as fastlane's folders (StoreAssetKind::fastlanePath()),
     * in the client's default language's locale for each store; null when there are none. Files are
     * added from the disk, not read into memory, so a full listing stays small in memory. The caller
     * deletes the file.
     */
    public function zip(Tenant $tenant): ?string
    {
        $byKind = StoreListingAssets::byKind($tenant);

        if (array_merge(...array_values($byKind)) === []) {
            return null;
        }

        $default = $tenant->defaultLanguage();
        $path = tempnam(sys_get_temp_dir(), 'store-listing-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $disk = Storage::disk(StoreListingAssets::DISK);

        foreach ($byKind as $kind => $assets) {
            $kind = StoreAssetKind::from($kind);
            $locale = $kind->isApple() ? self::appleLocale($default) : self::googleLocale($default);
            $number = 0;

            foreach ($assets as $asset) {
                if ($disk->exists($asset->path)) {
                    $zip->addFile($disk->path($asset->path), $kind->fastlanePath(++$number, $locale, $asset->extension()));
                }
            }
        }

        $zip->close();

        return $path;
    }

    public static function fileName(Tenant $tenant, string $suffix): string
    {
        return (Str::slug($tenant->name) ?: 'client-'.$tenant->id).'-'.$suffix;
    }

    /** @return array<string, string> field => label, in the store's order */
    private function texts(string $store): array
    {
        return $store === self::APP_STORE
            ? ['name' => 'App name', 'subtitle' => 'Subtitle', 'keywords' => 'Keywords', 'description' => 'Description']
            : ['name' => 'App name', 'short_description' => 'Short description', 'description' => 'Full description'];
    }

    private function fastlanePath(string $store, string $code, string $field): string
    {
        if ($store === self::APP_STORE) {
            return 'metadata/'.self::appleLocale($code).'/'.$field.'.txt';
        }

        $file = ['name' => 'title', 'short_description' => 'short_description', 'description' => 'full_description'][$field];

        return 'metadata/android/'.self::googleLocale($code).'/'.$file.'.txt';
    }

    private static function yesNo(?bool $answer, ?string $details = null): ?string
    {
        return match ($answer) {
            true => 'Yes'.(filled($details) ? " ({$details})" : ''),
            false => 'No',
            null => null,
        };
    }

    private function assertStore(string $store): void
    {
        if (! isset(self::STORES[$store])) {
            throw new InvalidArgumentException("Unknown store \"{$store}\".");
        }
    }
}
