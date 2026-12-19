<?php

namespace App\Services\Push;

use App\Models\Cart;
use App\Models\CheckoutSession;
use App\Models\DeviceToken;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Countries\ClientCountries;
use App\Services\Overview\ClientOverview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

/**
 * Who a portal push goes to (card 3.10), always within one client. Customer targets reach
 * only devices registered with a signed-in shopper's still-active session.
 */
class PushAudience
{
    public const ALL_DEVICES = 'all_devices';

    public const CUSTOMER = 'customer';

    public const SIGNED_IN = 'signed_in';

    public const ORDERED_RECENTLY = 'ordered_recently';

    public const ABANDONED_CART = 'abandoned_cart';

    /** Card 8.10: devices whose app is in one of the client's languages. */
    public const LANGUAGE = 'language';

    /** Card 9.3: devices in some of the client's countries. */
    public const COUNTRY = 'country';

    /** Labels as the portal shows them, in screen order (card 8.10). */
    public const TARGETS = [
        self::ALL_DEVICES => 'Everyone',
        self::SIGNED_IN => 'Shoppers signed in',
        self::CUSTOMER => 'One customer',
        self::LANGUAGE => 'By language',
        self::COUNTRY => 'By country',
        self::ORDERED_RECENTLY => 'Ordered recently',
        self::ABANDONED_CART => 'Left items in their cart',
    ];

    /** One line under each choice. */
    public const DESCRIPTIONS = [
        self::ALL_DEVICES => 'Every phone with your app and notifications allowed, signed in or not.',
        self::SIGNED_IN => 'Shoppers signed in to their account in your app.',
        self::CUSTOMER => 'One shopper, on every phone they are signed in on.',
        self::LANGUAGE => 'Phones using your app in one language.',
        self::COUNTRY => 'Phones using your app in some of your countries.',
        self::ORDERED_RECENTLY => 'Signed-in shoppers who ordered in the app recently.',
        self::ABANDONED_CART => 'Signed-in shoppers who left items in their cart for a day or more.',
    ];

    public const MAX_DAYS = 365;

    /** Carts idle longer than this no longer count as abandoned. */
    public const ABANDONED_WITHIN_DAYS = 30;

    /**
     * Card 9.3: `countries` narrows any target to devices in those of the client's countries (a device that
     * never sent its country counts as the default country); "By country" is everyone in them.
     *
     * @param  array{customer_id?: string|null, days?: int|string|null, language?: string|null, countries?: list<string>|null}  $options
     */
    public function devices(Tenant $tenant, string $target, array $options = []): Builder
    {
        $devices = $this->target($tenant, $target, $options);
        $countries = is_array($options['countries'] ?? null) ? array_values(array_filter($options['countries'], 'is_string')) : [];

        // A country the client stopped offering after a push was scheduled matches no device.
        return $countries === [] && $target !== self::COUNTRY
            ? $devices
            : $devices->inCountries($countries, ClientCountries::codesOf($tenant), ClientCountries::defaultOf($tenant));
    }

    private function target(Tenant $tenant, string $target, array $options): Builder
    {
        $devices = DeviceToken::query()
            ->where('device_tokens.tenant_id', $tenant->id)
            ->where('provider', DeviceToken::PROVIDER_FIREBASE);

        if ($target === self::ALL_DEVICES || $target === self::COUNTRY) {
            return $devices;
        }

        if ($target === self::LANGUAGE) {
            $language = self::language($tenant, $options);

            return $devices->inLanguage($language, ClientLanguages::codesOf($tenant), $language === ClientLanguages::defaultOf($tenant));
        }

        $devices->signedIn();

        return match ($target) {
            self::SIGNED_IN => $devices,
            self::CUSTOMER => $devices->where('device_tokens.customer_id', (string) ($options['customer_id'] ?? throw new InvalidArgumentException('Pick a customer.'))),
            self::ORDERED_RECENTLY => $devices->whereIn('device_tokens.customer_id', $this->orderedSince($tenant, self::days($options))),
            self::ABANDONED_CART => $devices->whereIn('device_tokens.customer_id', $this->withAbandonedCart($tenant)),
            default => throw new InvalidArgumentException("Unknown push target {$target}."),
        };
    }

    /**
     * Counted in the database; push tokens are unique, so devices are too.
     *
     * @return array{customers: int, devices: int}
     */
    public function count(Tenant $tenant, string $target, array $options = []): array
    {
        $devices = $this->devices($tenant, $target, $options);

        return [
            'customers' => (clone $devices)->whereNotNull('device_tokens.customer_id')->distinct()->count('device_tokens.customer_id'),
            'devices' => (clone $devices)->count(),
        ];
    }

    /**
     * Which of these customers a one-customer push would reach.
     *
     * @param  list<string>  $customerIds
     * @return list<string>
     */
    public function customersWithDevices(Tenant $tenant, array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        return $this->devices($tenant, self::SIGNED_IN)
            ->whereIn('device_tokens.customer_id', $customerIds)
            ->distinct()
            ->pluck('device_tokens.customer_id')
            ->all();
    }

    /**
     * The target's push tokens, read $chunk rows at a time; with $language, only the devices in it.
     *
     * @return LazyCollection<int, string>
     */
    public function pushTokens(Tenant $tenant, string $target, array $options = [], int $chunk = 1000, ?string $language = null): LazyCollection
    {
        $devices = $this->devices($tenant, $target, $options);

        // Card 9.4: only the devices whose app is in this language (devices in none of the client's
        // languages, or that haven't told us, count as the default language).
        if ($language !== null) {
            $devices->inLanguage($language, ClientLanguages::codesOf($tenant), $language === ClientLanguages::defaultOf($tenant));
        }

        return $devices
            ->select(['device_tokens.id', 'device_tokens.push_token'])
            ->lazyById($chunk, 'device_tokens.id', 'id')
            ->map(fn (DeviceToken $device): string => $device->push_token);
    }

    public static function days(array $options): int
    {
        $days = filter_var($options['days'] ?? null, FILTER_VALIDATE_INT);

        if ($days === false || $days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('Days must be between 1 and '.self::MAX_DAYS.'.');
        }

        return $days;
    }

    /**
     * The picked language when it is one of the client's languages.
     */
    public static function language(Tenant $tenant, array $options): string
    {
        $language = $options['language'] ?? null;

        if (! is_string($language) || ! in_array($language, ClientLanguages::codesOf($tenant), true)) {
            throw new InvalidArgumentException('Pick one of your app\'s languages.');
        }

        return $language;
    }

    /**
     * The picked countries checked when a push is sent or scheduled (card 9.3): each one the client
     * offers; none is every country, except for "By country", which needs one.
     *
     * @return list<string>
     */
    public static function countries(Tenant $tenant, array $options, bool $required = false): array
    {
        $countries = $options['countries'] ?? [];

        if (! is_array($countries) || array_filter($countries, fn ($code) => ! is_string($code)) !== []) {
            throw new InvalidArgumentException('Pick one or more of your app\'s countries.');
        }

        $countries = array_values(array_unique($countries));

        if (($required && $countries === []) || array_diff($countries, ClientCountries::codesOf($tenant)) !== []) {
            throw new InvalidArgumentException('Pick one or more of your app\'s countries.');
        }

        return $countries;
    }

    /**
     * Shoppers with an app order placed in the last $days days.
     */
    private function orderedSince(Tenant $tenant, int $days): Builder
    {
        return CheckoutSession::query()
            ->select('checkout_sessions.customer_id')
            ->join('shopify_orders_mapping', 'shopify_orders_mapping.checkout_session_id', '=', 'checkout_sessions.id')
            ->where('checkout_sessions.tenant_id', $tenant->id)
            ->where('shopify_orders_mapping.tenant_id', $tenant->id)
            ->whereNotNull('checkout_sessions.customer_id')
            ->where('shopify_orders_mapping.created_at', '>=', now()->subDays($days));
    }

    /**
     * Shoppers whose cart still has items and was left alone for a day (as on the Overview);
     * a checkout through the app empties the cart.
     */
    private function withAbandonedCart(Tenant $tenant): Builder
    {
        return Cart::query()
            ->select('customer_id')
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('customer_id')
            ->where('cart_data->total_quantity', '>', 0)
            ->where('last_activity_at', '<', now()->subHours(ClientOverview::ABANDONED_AFTER_HOURS))
            ->where('last_activity_at', '>=', now()->subDays(self::ABANDONED_WITHIN_DAYS));
    }
}
