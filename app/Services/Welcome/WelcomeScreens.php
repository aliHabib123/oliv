<?php

namespace App\Services\Welcome;

use App\Models\Tenant;
use App\Services\Countries\CountryTargeting;
use App\Support\JsonSchema\JsonSchemaValidator;
use App\Support\StoredImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A client's welcome screens in the welcome/v1 contract shape
 * (contracts/welcome/v1/welcome.schema.json), stored in tenants.welcome_screens and
 * served by GET /v1/welcome.
 *
 * Cached per client under one key; Tenant forgets it when welcome_screens changes
 * (after commit), so no other client's entry is touched.
 *
 * Card 9.3: the document may hold `countries` (CountryTargeting), the countries the welcome
 * screens are for; empty or missing is all countries. It stays on the server: shoppers in other
 * countries get the not-set-up answer (the app skips the welcome screens), and the key is never
 * served or checked against the contract.
 */
class WelcomeScreens
{
    public const BASE_URI = 'https://contracts.yottocode.com/';

    public const SCHEMA = self::BASE_URI.'welcome/v1/welcome.schema.json';

    public const TTL = 300;

    public const PRESETS = ['single_hero', 'carousel', 'benefits'];

    /** Built-in icon keys, in the order the editor lists them. Same list as the schema's icon_key. */
    public const ICONS = ['truck', 'return', 'secure', 'wallet', 'gift', 'star', 'support', 'clock', 'tag', 'leaf', 'heart', 'check'];

    public const DEFAULT_ICON = 'check';

    /** Theme image ratio name for welcome screen images (themes contract v1.2). */
    public const RATIO = 'welcome';

    public static function cacheKey(int $tenantId): string
    {
        return "welcome:{$tenantId}";
    }

    public static function forget(int $tenantId): void
    {
        Cache::forget(self::cacheKey($tenantId));
    }

    /**
     * What a client that never set up welcome screens serves: the app skips them.
     *
     * @return array{version: int, enabled: bool, preset: null, screens: array{}}
     */
    public static function notSetUp(): array
    {
        return ['version' => 1, 'enabled' => false, 'preset' => null, 'screens' => []];
    }

    /**
     * The client's welcome screens for the app (without `ok`), for a shopper in $country (null: any
     * country). The cached entry is the same for every country; the country is checked after it.
     *
     * @return array<string, mixed>
     */
    public function forTenant(Tenant $tenant, ?string $country = null): array
    {
        $welcome = $this->stored($tenant);

        if (! CountryTargeting::allows($tenant, $welcome[CountryTargeting::KEY] ?? null, $country)) {
            return self::notSetUp();
        }

        unset($welcome[CountryTargeting::KEY]);

        // Card 9.4 QA: never a picture "for" the default language (it is the image).
        return StoredImage::withoutPicturesIn($welcome, $tenant->defaultLanguage());
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(Tenant $tenant): array
    {
        return Cache::remember(self::cacheKey($tenant->id), self::TTL, function () use ($tenant): array {
            $stored = Tenant::whereKey($tenant->id)->value('welcome_screens');
            $welcome = is_string($stored) ? json_decode($stored, true) : $stored;

            if (! is_array($welcome)) {
                return self::notSetUp();
            }

            // Images get their full address; one whose file is gone is left out, so a screen that
            // needs it no longer matches the contract and none are served (like any invalid document).
            $welcome = StoredImage::serve($welcome, $missing);
            $errors = $this->validate($welcome);

            if ($errors !== []) {
                Log::warning('Stored welcome screens do not match welcome/v1; serving none', [
                    'tenant_id' => $tenant->id,
                    'errors' => array_slice($errors, 0, 10),
                    'missing_images' => $missing,
                ]);

                return self::notSetUp();
            }

            return $welcome;
        });
    }

    /**
     * @param  array<string, mixed>  $welcome
     * @return list<string> schema errors; empty when valid
     */
    public function validate(array $welcome): array
    {
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));

        unset($welcome[CountryTargeting::KEY]);

        // Stored images are disk paths; the contract checks the address they are served at.
        return $validator->validate(json_decode((string) json_encode(StoredImage::toUrls($welcome))), self::SCHEMA);
    }
}
