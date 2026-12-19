<?php

namespace App\Services\Analytics;

use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use Illuminate\Support\Arr;

/**
 * Card 8.11: the client's app analytics, Google Analytics 4 through Firebase Analytics in the
 * client's own Firebase project (the one push uses, card 3.20).
 *
 * Stored in app_configurations.config `analytics`: `enabled` (the client's switch, absent until
 * they save the Analytics page; on by default) and `ga4_property_id` (for reference only). The app
 * gets only `{enabled}` (/v1/app-config, the build export): on unless the client switched it off,
 * and only once their Firebase project is connected, since without it the app has nothing to log to.
 */
class AppAnalytics
{
    /** A GA4 property id is a number (Admin > Property details), not a web measurement id (G-…). */
    public const PROPERTY_ID_PATTERN = '/^\d{6,12}$/';

    /** On unless the client switched it off: analytics is on by default. */
    public static function switchedOn(array $config): bool
    {
        return Arr::get($config, 'analytics.enabled') !== false;
    }

    /** What the app reads: `{enabled}` in /v1/app-config `config.analytics` and the build's analytics.json. */
    public static function forApp(Tenant $tenant, ?array $config = null): array
    {
        $config ??= self::config($tenant);

        return ['enabled' => self::switchedOn($config) && SetupChecklist::firebaseConnected($tenant)];
    }

    /** Why a typed GA4 property id isn't one, or null when it is. */
    public static function propertyIdProblem(?string $value): ?string
    {
        $value = trim((string) $value);

        if (preg_match('/^G-[A-Z0-9]+$/i', $value)) {
            return 'That is a measurement ID (G-…), used for websites. Enter the property ID: a number like 123456789 under Admin > Property details.';
        }

        if (preg_match(self::PROPERTY_ID_PATTERN, $value) !== 1) {
            return 'Enter the property ID: a number like 123456789 under Admin > Property details in Google Analytics.';
        }

        return null;
    }

    private static function config(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config');
        $config = is_string($config) ? json_decode($config, true) : $config;

        return is_array($config) ? $config : [];
    }
}
