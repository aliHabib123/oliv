<?php

namespace App\Enums;

enum PaymentGatewayType: string
{
    case TABBY = 'tabby';
    case TAMARA = 'tamara';
    case STRIPE = 'stripe';
    case PAYPAL = 'paypal';
    case TELR = 'telr';
    case AMAZON_PAYMENT_SERVICES = 'amazon_payment_services';
    case TAP = 'tap';

    public const APPLE_PAY = 'apple_pay';

    public const GOOGLE_PAY = 'google_pay';

    /**
     * Get human-readable label for this gateway.
     */
    public function getLabel(): string
    {
        return match ($this) {
            self::TABBY => 'Tabby',
            self::TAMARA => 'Tamara',
            self::STRIPE => 'Stripe',
            self::PAYPAL => 'PayPal',
            self::TELR => 'Telr',
            self::AMAZON_PAYMENT_SERVICES => 'Amazon Payment Services',
            self::TAP => 'Tap Payments',
        };
    }

    /**
     * Get all field definitions for this gateway type.
     * Returns array of field configurations with metadata.
     */
    public function getFieldDefinitions(): array
    {
        return match ($this) {
            self::TABBY => [
                'public_key' => [
                    'label' => 'Public Key',
                    'type' => 'text',
                    'required' => true,
                    'public' => true, // exposed in API
                    'hint' => 'Your Tabby public API key (starts with pk_)',
                ],
                'secret_key' => [
                    'label' => 'Secret Key',
                    'type' => 'password',
                    'required' => true,
                    'public' => false, // server-side only
                    'hint' => 'Your Tabby secret API key (starts with sk_)',
                ],
                'merchant_code' => [
                    'label' => 'Merchant Code',
                    'type' => 'text',
                    'required' => false,
                    'public' => true,
                    'hint' => 'Optional merchant identifier',
                ],
            ],

            self::TAMARA => [
                'api_token' => [
                    'label' => 'API Token',
                    'type' => 'password',
                    'required' => true,
                    'public' => false, // server-side only: grants Tamara's merchant API
                    'hint' => 'Your Tamara API authentication token',
                ],
                'merchant_url' => [
                    'label' => 'Merchant URL',
                    'type' => 'text',
                    'required' => false,
                    'public' => true,
                    'hint' => 'Optional merchant website URL',
                ],
                'notification_webhook_id' => [
                    'label' => 'Notification Token',
                    'type' => 'text',
                    'required' => false,
                    'public' => false,
                    'hint' => 'Notification token from the Tamara Partner Portal, used to verify webhook signatures',
                ],
            ],

            self::STRIPE => [
                'publishable_key' => [
                    'label' => 'Publishable Key',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your Stripe publishable key (pk_test_ with Test Mode on, pk_live_ with it off)',
                ],
                'secret_key' => [
                    'label' => 'Secret Key',
                    'type' => 'password',
                    'required' => true,
                    'public' => false, // server-side only: creates and reads the payments
                    'hint' => 'Your Stripe secret key (sk_test_ or sk_live_), or a restricted key (rk_) with write access to PaymentIntents',
                ],
                'webhook_secret' => [
                    'label' => 'Webhook Signing Secret',
                    'type' => 'password',
                    'required' => true,
                    'public' => false,
                    'hint' => 'Signing secret (whsec_) of a Stripe webhook endpoint for '.rtrim((string) config('app.url'), '/').'/api/webhooks/stripe with the events payment_intent.succeeded, payment_intent.payment_failed and payment_intent.canceled. Required: it settles payments the app could not confirm.',
                ],
            ],

            // Card 10.8: the app only opens PayPal's approval link, so nothing here is sent to it.
            self::PAYPAL => [
                'client_id' => [
                    'label' => 'Client ID',
                    'type' => 'text',
                    'required' => true,
                    'public' => false,
                    'hint' => 'The Client ID of your PayPal REST app (Sandbox app with Test Mode on, Live app with it off)',
                ],
                'client_secret' => [
                    'label' => 'Client Secret',
                    'type' => 'password',
                    'required' => true,
                    'public' => false,
                    'hint' => 'The Secret of the same PayPal REST app',
                ],
                'webhook_id' => [
                    'label' => 'Webhook ID',
                    'type' => 'text',
                    'required' => true,
                    'public' => false,
                    'hint' => 'ID of the webhook added to the same PayPal app for '.rtrim((string) config('app.url'), '/').'/api/webhooks/paypal with the events Checkout order approved, Payment capture completed and Payment capture denied. Required: it settles payments the app could not confirm.',
                ],
            ],

            self::TELR => [
                'store_id' => [
                    'label' => 'Store ID',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your Telr store identifier',
                ],
                'auth_key' => [
                    'label' => 'Authentication Key',
                    'type' => 'password',
                    'required' => true,
                    'public' => false,
                    'hint' => 'Your Telr authentication key',
                ],
            ],

            self::AMAZON_PAYMENT_SERVICES => [
                'merchant_identifier' => [
                    'label' => 'Merchant Identifier',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your APS merchant identifier',
                ],
                'access_code' => [
                    'label' => 'Access Code',
                    'type' => 'password',
                    'required' => true,
                    'public' => false, // server-side only: the app gets an SDK token instead
                    'hint' => 'Your APS access code',
                ],
                'sha_request_phrase' => [
                    'label' => 'SHA Request Phrase',
                    'type' => 'password',
                    'required' => true,
                    'public' => false,
                    'hint' => 'SHA request phrase for signature generation',
                ],
                'sha_type' => [
                    'label' => 'SHA Type',
                    'type' => 'text',
                    'required' => false,
                    'public' => false,
                    'hint' => 'SHA type: SHA-256 or SHA-512 (default: SHA-256)',
                ],
            ],

            self::TAP => [
                'public_key' => [
                    'label' => 'Public Key',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your Tap publishable API key (starts with pk_)',
                ],
                'secret_key' => [
                    'label' => 'Secret Key',
                    'type' => 'password',
                    'required' => true,
                    'public' => false,
                    'hint' => 'Your Tap secret API key (starts with sk_)',
                ],
                'merchant_id' => [
                    'label' => 'Merchant ID',
                    'type' => 'text',
                    'required' => false,
                    'public' => true,
                    'hint' => 'Optional merchant identifier',
                ],
            ],
        };
    }

    /**
     * Get list of required field names.
     */
    public function getRequiredFields(): array
    {
        $definitions = $this->getFieldDefinitions();

        return array_keys(array_filter($definitions, fn ($def) => $def['required']));
    }

    /**
     * Get list of field names that are safe to expose in public API.
     */
    public function getPublicFields(): array
    {
        $definitions = $this->getFieldDefinitions();

        return array_keys(array_filter($definitions, fn ($def) => $def['public']));
    }

    /**
     * Get list of field names that should only be used server-side.
     */
    public function getPrivateFields(): array
    {
        $definitions = $this->getFieldDefinitions();

        return array_keys(array_filter($definitions, fn ($def) => ! $def['public']));
    }

    /**
     * Get base API URL for this gateway.
     */
    public function getApiUrl(bool $isTestMode): string
    {
        return match ($this) {
            self::TABBY => 'https://api.tabby.ai',
            self::TAMARA => $isTestMode
                ? 'https://api-sandbox.tamara.co'
                : 'https://api.tamara.co',
            self::STRIPE => $isTestMode
                ? 'https://api.stripe.com'
                : 'https://api.stripe.com',
            self::PAYPAL => $isTestMode
                ? 'https://api-m.sandbox.paypal.com'
                : 'https://api-m.paypal.com',
            self::TELR => $isTestMode
                ? 'https://secure.telr.com'
                : 'https://secure.telr.com',
            self::AMAZON_PAYMENT_SERVICES => $isTestMode
                ? 'https://sbcheckout.payfort.com'
                : 'https://checkout.payfort.com',
            self::TAP => $isTestMode
                ? 'https://api.tap.company'
                : 'https://api.tap.company',
        };
    }

    /**
     * Get all available gateway types as options array.
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $type) => [$type->value => $type->getLabel()])
            ->all();
    }

    /**
     * Card 6.2: providers a client can add now. Telr has no "Test connection", so it can't count
     * towards Setup's Payments step; gateways already saved with it keep working. Stripe (card 10.7) and
     * PayPal (card 10.8) are addable again.
     */
    public function canBeAdded(): bool
    {
        return $this !== self::TELR;
    }

    /** options() limited to the providers a client can add (canBeAdded()). */
    public static function addableOptions(): array
    {
        return collect(self::cases())
            ->filter(fn (self $type) => $type->canBeAdded())
            ->mapWithKeys(fn (self $type) => [$type->value => $type->getLabel()])
            ->all();
    }

    /**
     * Check if this gateway supports Apple Pay.
     */
    public function supportsApplePay(): bool
    {
        return match ($this) {
            self::AMAZON_PAYMENT_SERVICES, self::TAP, self::STRIPE => true,
            default => false,
        };
    }

    /**
     * Check if this gateway supports Google Pay.
     */
    public function supportsGooglePay(): bool
    {
        return match ($this) {
            self::AMAZON_PAYMENT_SERVICES, self::TAP, self::STRIPE => true,
            default => false,
        };
    }

    /**
     * Get Apple Pay configuration fields for this gateway.
     */
    public function getApplePayFields(): array
    {
        if (! $this->supportsApplePay()) {
            return [];
        }

        return match ($this) {
            self::AMAZON_PAYMENT_SERVICES => [
                'apple_pay_merchant_id' => [
                    'label' => 'Apple Pay Merchant ID',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your Apple Developer Merchant ID',
                ],
                'apple_pay_certificate' => [
                    'label' => 'Apple Pay Certificate',
                    'type' => 'textarea',
                    'required' => false,
                    'public' => false,
                    'hint' => 'Only for Apple Pay on the web: PEM-encoded merchant identity certificate (not needed for the mobile apps)',
                ],
                'apple_pay_key' => [
                    'label' => 'Apple Pay Private Key',
                    'type' => 'textarea',
                    'required' => false,
                    'public' => false,
                    'hint' => 'Only for Apple Pay on the web: PEM-encoded private key for the certificate',
                ],
                'apple_pay_domain' => [
                    'label' => 'Verified Domain',
                    'type' => 'text',
                    'required' => false,
                    'public' => false,
                    'hint' => 'Only for Apple Pay on the web: domain verified with Apple Pay',
                ],
                'apple_pay_access_code' => [
                    'label' => 'Apple Pay Access Code',
                    'type' => 'text',
                    'required' => false,
                    'public' => false,
                    'hint' => 'APS Apple Pay access code, if APS gave you a separate one (else the main access code is used)',
                ],
                'apple_pay_sha_request_phrase' => [
                    'label' => 'Apple Pay SHA Request Phrase',
                    'type' => 'text',
                    'required' => false,
                    'public' => false,
                    'hint' => 'APS Apple Pay SHA request phrase, if separate (else the main one is used)',
                ],
            ],

            self::TAP => [
                'apple_pay_merchant_id' => [
                    'label' => 'Apple Pay Merchant ID',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your Apple Developer Merchant ID (provided by Tap)',
                ],
                'apple_pay_domain' => [
                    'label' => 'Verified Domain',
                    'type' => 'text',
                    'required' => true,
                    'public' => false,
                    'hint' => 'Domain verified with Apple Pay via Tap',
                ],
            ],

            // Card 10.7: Apple Pay runs in Stripe's payment sheet in the app; no web domain is needed.
            self::STRIPE => [
                'apple_pay_merchant_id' => [
                    'label' => 'Apple Pay Merchant ID',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your Apple merchant ID (merchant.com...), with its Apple Pay certificate created in the Stripe Dashboard',
                ],
            ],

            default => [],
        };
    }

    /**
     * Get Google Pay configuration fields for this gateway.
     */
    public function getGooglePayFields(): array
    {
        if (! $this->supportsGooglePay()) {
            return [];
        }

        return match ($this) {
            self::AMAZON_PAYMENT_SERVICES => [
                'google_pay_merchant_id' => [
                    'label' => 'Google Pay Merchant ID',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Your Google Pay Merchant ID',
                ],
                'google_pay_merchant_name' => [
                    'label' => 'Merchant Display Name',
                    'type' => 'text',
                    'required' => true,
                    'public' => true,
                    'hint' => 'Name displayed to customers during payment',
                ],
            ],

            self::TAP => [
                'google_pay_merchant_id' => [
                    'label' => 'Google Pay Merchant ID',
                    'type' => 'text',
                    'required' => false,
                    'public' => true,
                    'hint' => 'Optional: Tap handles Google Pay integration',
                ],
            ],

            self::STRIPE => [],

            default => [],
        };
    }

    /**
     * Card 9.1: ISO 4217 currencies the provider takes payments in, or null for any currency. The app
     * is only offered a provider for the shopper's currency, and a checkout session needs one.
     *
     * @return list<string>|null
     */
    public function supportedCurrencies(): ?array
    {
        return match ($this) {
            self::TABBY => ['AED', 'SAR', 'KWD', 'BHD', 'QAR'],
            self::TAMARA => ['SAR', 'AED', 'KWD', 'BHD', 'QAR', 'OMR'],
            self::TAP => ['AED', 'SAR', 'KWD', 'BHD', 'QAR', 'OMR', 'EGP', 'JOD', 'USD', 'EUR', 'GBP'],
            self::AMAZON_PAYMENT_SERVICES => ['AED', 'SAR', 'KWD', 'BHD', 'QAR', 'OMR', 'EGP', 'JOD', 'USD', 'EUR', 'GBP'],
            // PayPal's REST currency codes (developer.paypal.com "Currency codes"); INR is in-country only. HUF, JPY and TWD take no decimals.
            self::PAYPAL => ['AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'JPY', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'SEK', 'SGD', 'THB', 'TWD', 'USD'],
            self::STRIPE, self::TELR => null,
        };
    }

    public function supportsCurrency(string $currency): bool
    {
        $currencies = $this->supportedCurrencies();

        return $currencies === null || in_array(strtoupper($currency), $currencies, true);
    }

    /**
     * Wallets the server can charge with a wallet token (POST /v1/checkout/wallet-pay). A wallet
     * the gateway supports but that isn't listed here is not offered to the app.
     */
    public function chargeableWallets(): array
    {
        return match ($this) {
            self::TAP => [self::APPLE_PAY, self::GOOGLE_PAY],
            self::AMAZON_PAYMENT_SERVICES => [self::APPLE_PAY],
            default => [],
        };
    }

    /**
     * Google's gateway id for Google Pay PAYMENT_GATEWAY tokenization, and the public config
     * field holding our merchant id at that gateway.
     *
     * @return array{gateway: string, merchant_id_field: string}|null
     */
    public function googlePayTokenization(): ?array
    {
        return match ($this) {
            self::TAP => ['gateway' => 'tappayments', 'merchant_id_field' => 'merchant_id'],
            default => null,
        };
    }

    /**
     * Wallet config fields that are safe to expose in the public API.
     */
    public function getPublicWalletFields(): array
    {
        $definitions = [...$this->getApplePayFields(), ...$this->getGooglePayFields()];

        return array_keys(array_filter($definitions, fn ($def) => $def['public'] ?? false));
    }

    /**
     * The name the checkout endpoints use for this gateway (psp_type).
     */
    public function checkoutPspType(): string
    {
        return $this === self::AMAZON_PAYMENT_SERVICES ? 'aps' : $this->value;
    }

    public static function fromCheckoutPspType(string $pspType): ?self
    {
        return $pspType === 'aps' ? self::AMAZON_PAYMENT_SERVICES : self::tryFrom($pspType);
    }
}
