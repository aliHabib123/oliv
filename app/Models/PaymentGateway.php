<?php

namespace App\Models;

use App\Enums\PaymentGatewayType;
use App\Services\Countries\ClientCountries;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class PaymentGateway extends Model
{
    /** Card 9.5: "Show in" on a provider: every country, only show_in_countries, or all but them. */
    public const SHOW_IN_ALL = 'all';

    public const SHOW_IN_ONLY = 'only';

    public const SHOW_IN_EXCEPT = 'except';

    protected $fillable = [
        'tenant_id',
        'gateway_type',
        'is_enabled',
        'config',
        'display_name',
        'sort_order',
        'show_in',
        'show_in_countries',
        'is_test_mode',
        'supports_apple_pay',
        'supports_google_pay',
        'apple_pay_enabled',
        'google_pay_enabled',
        'wallet_config',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'is_test_mode' => 'boolean',
        'config' => 'encrypted:array',
        'sort_order' => 'integer',
        'show_in_countries' => 'array',
        'supports_apple_pay' => 'boolean',
        'supports_google_pay' => 'boolean',
        'apple_pay_enabled' => 'boolean',
        'google_pay_enabled' => 'boolean',
        'wallet_config' => 'encrypted:array',
        'connection_tested_at' => 'datetime',
    ];

    protected $attributes = [
        'is_enabled' => false,
        'is_test_mode' => true,
        'sort_order' => 0,
        'show_in' => self::SHOW_IN_ALL,
        'supports_apple_pay' => false,
        'supports_google_pay' => false,
        'apple_pay_enabled' => false,
        'google_pay_enabled' => false,
    ];

    /** The client's cached /v1/payment-settings answer (ContentController::paymentSettings). */
    public static function settingsCacheKey(int $tenantId): string
    {
        return "payment_settings:{$tenantId}";
    }

    protected static function booted(): void
    {
        // Card 9.5: any change to a provider, from any page or action, reaches the app on its next read.
        static::saved(fn (PaymentGateway $gateway) => Cache::forget(self::settingsCacheKey($gateway->tenant_id)));
        static::deleted(fn (PaymentGateway $gateway) => Cache::forget(self::settingsCacheKey($gateway->tenant_id)));

        // Card 5.4: a passed "Test connection" only vouches for the keys and Test Mode it was run
        // with. Not mass assignable: PaymentConnectionTester sets it.
        static::saving(function (PaymentGateway $gateway): void {
            if (! $gateway->exists || $gateway->isDirty('connection_tested_at')) {
                return;
            }

            if ($gateway->isDirty(['gateway_type', 'is_test_mode'])
                || self::filledConfig($gateway->getOriginal('config')) !== self::filledConfig($gateway->config)) {
                $gateway->connection_tested_at = null;
            }
        });
    }

    /** The keys that hold a value, in a fixed order: saving a form with an empty optional field is no change. */
    private static function filledConfig(mixed $config): array
    {
        $config = array_filter(is_array($config) ? $config : [], fn (mixed $value): bool => filled($value));
        ksort($config);

        return $config;
    }

    /** Card 5.4: "Test connection" passed with the keys and Test Mode saved now. */
    public function passedConnectionTest(): bool
    {
        return $this->connection_tested_at !== null;
    }

    /**
     * Card 9.5: whether shoppers in this country see the provider. An unknown country (none read from
     * the store and none sent) hides nothing. Listed countries the client no longer offers never match
     * a shopper's country, so they are ignored.
     */
    public function isShownIn(?string $country): bool
    {
        return self::showsIn($this->show_in, $this->show_in_countries, $country);
    }

    /** @param  list<string>|null  $countries */
    public static function showsIn(?string $mode, ?array $countries, ?string $country): bool
    {
        if ($country === null) {
            return true;
        }

        $listed = in_array(strtoupper($country), $countries ?? [], true);

        return match ($mode) {
            self::SHOW_IN_ONLY => $listed,
            self::SHOW_IN_EXCEPT => ! $listed,
            default => true,
        };
    }

    /**
     * Card 9.5: "Show in" leaves none of these countries (the client's offered ones), e.g. an "Only"
     * list whose countries the client stopped offering. The provider stays hidden (the client's
     * setting) and the portal flags it.
     *
     * @param  list<string>  $countries
     */
    public function isShownInNoneOf(array $countries): bool
    {
        return $countries !== [] && ! collect($countries)->contains(fn (string $country) => $this->isShownIn($country));
    }

    /**
     * Card 9.5: the client's switched-on providers shown in none of the countries it offers.
     *
     * @return Collection<int, PaymentGateway>
     */
    public static function shownNowhere(Tenant $tenant): Collection
    {
        $countries = ClientCountries::codesOf($tenant);

        if ($countries === []) {
            return new Collection;
        }

        return self::where('tenant_id', $tenant->id)->where('is_enabled', true)->orderBy('sort_order')->get()
            ->filter(fn (PaymentGateway $gateway) => $gateway->isShownInNoneOf($countries))
            ->values();
    }

    /** The name shoppers see: the client's display name, else the provider's. */
    public function label(): string
    {
        return $this->display_name ?: (PaymentGatewayType::tryFrom($this->gateway_type)?->getLabel() ?? $this->gateway_type);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get only the fields that are safe to expose in public API.
     * Filters out sensitive credentials based on gateway type definition.
     */
    public function getPublicConfig(): array
    {
        $gatewayType = PaymentGatewayType::tryFrom($this->gateway_type);

        if (! $gatewayType) {
            return [];
        }

        $config = $this->config ?? [];
        $publicFields = $gatewayType->getPublicFields();

        return array_intersect_key($config, array_flip($publicFields));
    }

    /**
     * Wallet settings that are safe to expose in the public API (e.g. the Apple Pay merchant id).
     */
    public function getPublicWalletConfig(): array
    {
        $gatewayType = PaymentGatewayType::tryFrom($this->gateway_type);

        if (! $gatewayType) {
            return [];
        }

        return array_intersect_key($this->wallet_config ?? [], array_flip($gatewayType->getPublicWalletFields()));
    }

    /**
     * Whether shoppers may pay with this wallet (apple_pay, google_pay) here: switched on for
     * the client and one the server can charge.
     */
    public function offersWallet(string $wallet): bool
    {
        $gatewayType = PaymentGatewayType::tryFrom($this->gateway_type);

        $switchedOn = match ($wallet) {
            PaymentGatewayType::APPLE_PAY => $this->apple_pay_enabled,
            PaymentGatewayType::GOOGLE_PAY => $this->google_pay_enabled,
            default => false,
        };

        return $this->is_enabled && $switchedOn && $gatewayType && in_array($wallet, $gatewayType->chargeableWallets(), true);
    }

    /**
     * Get configuration for server-side payment processing.
     * Returns all fields including sensitive credentials.
     */
    public function getServerConfig(): array
    {
        return $this->config ?? [];
    }

    /**
     * Validate that all required fields are present for this gateway type.
     */
    public function hasValidConfig(): bool
    {
        $gatewayType = PaymentGatewayType::tryFrom($this->gateway_type);

        if (! $gatewayType) {
            return false;
        }

        $config = $this->config ?? [];
        $requiredFields = $gatewayType->getRequiredFields();

        foreach ($requiredFields as $field) {
            if (empty($config[$field])) {
                return false;
            }
        }

        return true;
    }
}
