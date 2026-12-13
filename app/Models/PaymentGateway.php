<?php

namespace App\Models;

use App\Enums\PaymentGatewayType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentGateway extends Model
{
    protected $fillable = [
        'tenant_id',
        'gateway_type',
        'is_enabled',
        'config',
        'display_name',
        'sort_order',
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
        'supports_apple_pay' => false,
        'supports_google_pay' => false,
        'apple_pay_enabled' => false,
        'google_pay_enabled' => false,
    ];

    protected static function booted(): void
    {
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
