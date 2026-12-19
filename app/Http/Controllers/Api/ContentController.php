<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentGatewayType;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCommerceContext;
use App\Http\Resources\AppConfigResource;
use App\Http\Resources\IntroductionResource;
use App\Models\AppConfiguration;
use App\Models\CardBrand;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Analytics\AppAnalytics;
use App\Services\Checkout\GuestEmail;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Countries\ClientCountries;
use App\Services\Home\HomeScreenService;
use App\Services\Home\ThemeBranding;
use App\Services\Payment\PaymentReturnUrls;
use App\Services\Welcome\WelcomeScreens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use OpenApi\Attributes as OA;

class ContentController extends Controller
{
    #[OA\Get(
        path: '/v1/ping',
        tags: ['Content'],
        summary: 'Ping endpoint',
        security: [['XAppKey' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Pong response',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'timestamp', type: 'string'),
                new OA\Property(property: 'tenant', type: 'object', nullable: true),
            ]
        )
    )]
    public function ping(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        return response()->json([
            'ok' => true,
            'timestamp' => now()->toISOString(),
            'tenant' => $tenant ? [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'status' => $tenant->status,
            ] : null,
        ]);
    }

    #[OA\Get(
        path: '/v1/home',
        tags: ['Content'],
        summary: 'Get the home screen (v2): Home layout, theme and sections',
        description: 'Response follows contracts/home/v2/home.schema.json. Sections are in display order and already filtered to visible, in schedule and allowed by the theme. Category and brand grids filled from the store (sections v1.1 source) arrive as plain items, read in the shopper\'s country; grids with no items are left out. An unknown country code is ignored (no country), so the home screen always loads. Only published content is returned; drafts saved in the portal are not. Sections the client limited to other countries (card 9.3) are left out for the shopper\'s country. Images are absolute URLs built from the server\'s current address when served (stored as file paths); an uploaded image whose file is missing is left out, and a section that then lacks a required image is not returned. Theme colours carry the client\'s brand colours: primary over primary (and app_bar when the theme draws it in primary), secondary over secondary (and accent when the theme\'s accent is its secondary), each with a black or white on-colour by contrast.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(
        name: 'category',
        in: 'query',
        required: false,
        description: 'Category handle; falls back to the default home layout',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Response(
        response: 200,
        description: 'Theme and sections',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean', example: true),
                new OA\Property(property: 'version', type: 'integer', example: 2),
                new OA\Property(property: 'home_layout', type: 'string', enum: ['single', 'per_category'], example: 'per_category', description: 'single: one Home screen, no tab bar (load without ?category). per_category: tabs at the top, one per top-level category, each loaded with ?category=<handle>. The client\'s choice, else their industry\'s default (Fashion per_category, Grocery single); the same in every response.'),
                new OA\Property(property: 'theme', type: 'object', description: 'themes/v1 contract'),
                new OA\Property(
                    property: 'sections',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'string'),
                            new OA\Property(property: 'type', type: 'string', example: 'hero'),
                            new OA\Property(property: 'version', type: 'integer', example: 1),
                            new OA\Property(property: 'visible', type: 'boolean'),
                            new OA\Property(property: 'schedule', type: 'object', nullable: true),
                            new OA\Property(property: 'props', type: 'object'),
                        ],
                        type: 'object'
                    )
                ),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Tenant not resolved')]
    #[OA\Response(response: 503, description: 'No theme configured')]
    public function home(Request $request, HomeScreenService $homeScreen): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        if (! $tenant) {
            return response()->json([
                'ok' => false,
                'error' => 'Tenant not resolved.',
            ], 404);
        }

        $category = $request->query('category');
        $home = $homeScreen->build(
            $tenant,
            is_string($category) && $category !== '' ? $category : null,
            $request->attributes->get(ResolveCommerceContext::ATTRIBUTE),
        );

        if (! $home) {
            return response()->json([
                'ok' => false,
                'error' => 'No theme configured.',
            ], 503);
        }

        return response()->json([
            'ok' => true,
            'version' => 2,
            'home_layout' => $home['home_layout'],
            'theme' => $home['theme'],
            'sections' => $home['sections'],
        ]);
    }

    #[OA\Get(
        path: '/v1/introduction',
        tags: ['Content'],
        summary: 'Get introduction configuration (old shape; use /v1/welcome)',
        security: [['XAppKey' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Introduction config',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'introduction', type: 'object'),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Tenant not resolved')]
    public function introduction(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        if (! $tenant) {
            return response()->json([
                'ok' => false,
                'error' => 'Tenant not resolved.',
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'introduction' => new IntroductionResource($tenant->intro_config ?? []),
        ]);
    }

    #[OA\Get(
        path: '/v1/welcome',
        tags: ['Content'],
        summary: 'Get the welcome screens (first-launch intro)',
        description: 'Response follows contracts/welcome/v1/welcome.schema.json. preset is single_hero (1 screen: image, title, text, button_label), carousel (3 slides: image, title, text) or benefits (1 screen: title, text, optional image, 3-6 items of icon key, title, optional text). When enabled is false the app skips the welcome screens; preset is null and screens empty when the client never set them up. Text is {en, ar|null}; images are absolute URLs with the theme ratio name `welcome` (built when served; when an uploaded image the screens need is missing, the response is the not-set-up one: enabled false, preset null); icons are keys from a fixed set (truck, return, secure, wallet, gift, star, support, clock, tag, leaf, heart, check). Replaces /v1/introduction, which stays until the app has moved. Card 9.3: the client can limit the welcome screens to some countries; a shopper in another country (X-Country or country, resolved as on /v1/home) gets the not-set-up answer.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Response(
        response: 200,
        description: 'Welcome screens',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean', example: true),
                new OA\Property(property: 'version', type: 'integer', example: 1),
                new OA\Property(property: 'enabled', type: 'boolean', example: true),
                new OA\Property(property: 'preset', type: 'string', nullable: true, enum: ['single_hero', 'carousel', 'benefits'], example: 'single_hero'),
                new OA\Property(
                    property: 'screens',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'image', type: 'object', description: '{url, ratio}; single_hero and carousel; optional on benefits'),
                            new OA\Property(property: 'image_by_language', type: 'object', description: 'Optional (card 9.4): {code: {url, ratio}}, the picture for some languages; show the shopper\'s, else image'),
                            new OA\Property(property: 'title', type: 'object', description: '{en, ar|null}'),
                            new OA\Property(property: 'text', type: 'object', description: '{en, ar|null}'),
                            new OA\Property(property: 'button_label', type: 'object', description: '{en, ar|null}; single_hero only'),
                            new OA\Property(
                                property: 'items',
                                type: 'array',
                                description: 'benefits only',
                                items: new OA\Items(
                                    properties: [
                                        new OA\Property(property: 'icon', type: 'string', example: 'truck'),
                                        new OA\Property(property: 'title', type: 'object', description: '{en, ar|null}'),
                                        new OA\Property(property: 'text', type: 'object', description: '{en, ar|null}; optional'),
                                    ],
                                    type: 'object'
                                )
                            ),
                        ],
                        type: 'object'
                    )
                ),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Tenant not resolved')]
    public function welcome(Request $request, WelcomeScreens $welcomeScreens): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        if (! $tenant) {
            return response()->json([
                'ok' => false,
                'error' => 'Tenant not resolved.',
            ], 404);
        }

        return response()->json([
            'ok' => true,
            ...$welcomeScreens->forTenant($tenant, $request->attributes->get(ResolveCommerceContext::ATTRIBUTE)?->country),
        ]);
    }

    #[OA\Get(
        path: '/v1/app-config',
        tags: ['Content'],
        summary: 'Get app configuration',
        security: [['XAppKey' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'App config',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(
                    property: 'config',
                    type: 'object',
                    description: 'Client settings from the portal. Optional keys, present only when set: checkout.currency (ISO 4217) with checkout.minimum_order_amount and checkout.free_delivery_threshold (integers in its minor units: AED 6000 = 60.00, KWD 10500 = 10.500), store.delivery_eta_text (localized_text in the client\'s languages, or null), static_pages.terms_and_conditions / faq / contact_us (https URLs, after the older links). static_pages links are always https: the older five are an https URL or null, the newer three are left out when not https. Always present (contracts/app-config/v1): checkout.guest_email (email for an order without one: the client\'s contact email when set, else the server default), checkout.return_urls (tabby and tamara {success, cancel, failure}, tap {redirect}: absolute URLs the PSP returns to; match by prefix, the PSP adds a query string), theme {key, colors} (the client\'s theme colour tokens with its brand colours applied, as in /v1/home theme.tokens.colors), analytics {enabled} (card 8.11: log the GA4 e-commerce events through Firebase Analytics; true once the client\'s Firebase project is connected, unless the client turned analytics off).',
                ),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Tenant not resolved')]
    public function appConfig(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        if (! $tenant) {
            return response()->json([
                'ok' => false,
                'error' => 'Tenant not resolved.',
            ], 404);
        }

        $stored = AppConfiguration::where('tenant_id', $tenant->id)->first();
        $config = (new AppConfigResource($stored?->config ?? []))->toArray($request);

        // Server-provided (card 3.5): appended after the client's own checkout keys and groups.
        $config['checkout'] = [
            ...(is_array($config['checkout'] ?? null) ? $config['checkout'] : []),
            'guest_email' => GuestEmail::forTenant($tenant),
            'return_urls' => PaymentReturnUrls::all(),
        ];

        $theme = ThemeBranding::themeFor($tenant);

        if ($theme !== null) {
            $config['theme'] = ['key' => $theme['key'], 'colors' => $theme['tokens']['colors']];
        }

        // Card 8.11: only the switch, always last; the GA4 property id stays in the portal.
        unset($config['analytics']);
        $config['analytics'] = AppAnalytics::forApp($tenant, $stored?->config ?? []);

        return response()->json([
            'ok' => true,
            'config' => $config,
        ]);
    }

    #[OA\Get(
        path: '/v1/payment-settings',
        tags: ['Payment'],
        summary: 'Get payment settings for tenant',
        description: 'Card 9.1: currency_code is the shopper\'s currency (their country\'s, from X-Country or country; a country the app doesn\'t offer, or none, is the client\'s default country). Without countries read from the store yet, the store\'s currency is used. Card 9.5: payment_methods and supported_digital_wallets only list providers the client shows in the shopper\'s country ("Show in" on each provider); currencies no longer hide a provider.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Response(
        response: 200,
        description: 'Payment settings',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(
                    property: 'payment_settings',
                    type: 'object',
                    description: 'payment_methods[].wallets (card 3.9, contracts/checkout/v1/payment_wallets.schema.json): the wallets the app may offer through that method, for POST /v1/checkout/wallet-pay. apple_pay {psp_type, merchant_id, country_code, supported_networks, merchant_capabilities}; google_pay {psp_type, environment, gateway, gateway_merchant_id (PAYMENT_GATEWAY tokenization), merchant_id, merchant_name, allowed_card_networks, allowed_auth_methods}. Empty object when none. Public values only.',
                ),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Tenant not resolved')]
    public function paymentSettings(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        if (! $tenant) {
            return response()->json([
                'ok' => false,
                'error' => 'Tenant not resolved.',
            ], 404);
        }

        $cacheKey = PaymentGateway::settingsCacheKey($tenant->id);

        $paymentSettings = Cache::remember($cacheKey, 300, function () use ($tenant) {
            // Get enabled payment gateways for this tenant
            $gateways = $tenant->paymentGateways()
                ->where('is_enabled', true)
                ->orderBy('sort_order')
                ->get();

            // The store's currency, country and card brands; defaults below when it's unreachable
            try {
                $store = app(CommerceProvider::class)->storeSettings();
            } catch (CommerceException) {
                $store = null;
            }

            // Get card brands from database
            $cardBrands = CardBrand::where('tenant_id', $tenant->id)
                ->where('is_enabled', true)
                ->orderBy('sort_order')
                ->get()
                ->map(fn ($brand) => [
                    'slug' => $brand->slug,
                    'name' => $brand->name,
                    'image_url' => $brand->image_url,
                ])
                ->values()
                ->toArray();

            // Every enabled gateway per digital wallet, in order; one is picked per shopper country (card 9.5)
            $walletProviders = [];
            foreach ($gateways as $gateway) {
                if ($gateway->apple_pay_enabled) {
                    $walletProviders['apple_pay'][] = $gateway->gateway_type;
                }
                if ($gateway->google_pay_enabled) {
                    $walletProviders['google_pay'][] = $gateway->gateway_type;
                }
            }

            // Build payment methods array with only public fields
            $paymentMethods = $gateways->map(function ($gateway) use ($store) {
                $method = [
                    'type' => $gateway->gateway_type,
                    'display_name' => $gateway->display_name ?: PaymentGatewayType::from($gateway->gateway_type)->getLabel(),
                    'is_test_mode' => $gateway->is_test_mode,
                    'config' => $gateway->getPublicConfig(),
                    'supports_apple_pay' => $gateway->apple_pay_enabled,
                    'supports_google_pay' => $gateway->google_pay_enabled,
                    'wallets' => $this->walletsFor($gateway, $store?->country),
                ];

                // Include Apple Pay config for enabled gateways
                if ($gateway->apple_pay_enabled && $gateway->wallet_config) {
                    $walletConfig = $gateway->wallet_config;
                    $method['apple_pay_config'] = [
                        'merchant_id' => $walletConfig['apple_pay_merchant_id'] ?? null,
                        'supported_networks' => ['visa', 'masterCard', 'amex', 'mada'],
                        'merchant_capabilities' => ['supports3DS'],
                        'country_code' => $walletConfig['apple_pay_country_code'] ?? 'AE',
                    ];
                }

                // Include Google Pay config for enabled gateways
                if ($gateway->google_pay_enabled && $gateway->wallet_config) {
                    $walletConfig = $gateway->wallet_config;
                    $method['google_pay_config'] = [
                        'merchant_id' => $walletConfig['google_pay_merchant_id'] ?? null,
                        'merchant_name' => $walletConfig['google_pay_merchant_name'] ?? null,
                    ];
                }

                return $method;
            })->values();

            return [
                'shown_in' => $gateways->mapWithKeys(fn (PaymentGateway $gateway) => [
                    $gateway->gateway_type => ['mode' => $gateway->show_in, 'countries' => $gateway->show_in_countries ?? []],
                ])->all(),
                'store_currency' => $store?->currency,
                'currency_code' => $store?->currency ?? 'USD',
                'country_code' => $store?->country ?? 'US',
                'accepted_card_brands' => ! empty($cardBrands) ? $cardBrands : ($store?->cardBrands ?? []),
                'wallet_providers' => $walletProviders,
                'store_digital_wallets' => $store?->digitalWallets ?? [],
                'payment_methods' => $paymentMethods,
            ];
        });

        return response()->json([
            'ok' => true,
            'payment_settings' => $this->forShopper($paymentSettings, $tenant, $request->attributes->get(ResolveCommerceContext::ATTRIBUTE)?->country),
        ]);
    }

    /**
     * Card 9.1: currency_code is the shopper's country's currency once the client has countries, else
     * the store's. Card 9.5: only the providers the client shows in the shopper's country; each digital
     * wallet goes to the last enabled gateway offering it that is shown there, or the store's own
     * wallets when no gateway offers any.
     */
    private function forShopper(array $cached, Tenant $tenant, ?string $country): array
    {
        $currency = ClientCountries::currencyOf($tenant, $country) ?? $cached['store_currency'] ?? null;
        $shown = fn (string $type): bool => PaymentGateway::showsIn($cached['shown_in'][$type]['mode'] ?? null, $cached['shown_in'][$type]['countries'] ?? null, $country);

        $wallets = collect($cached['wallet_providers'] ?? [])
            ->map(fn (array $types) => collect($types)->filter($shown)->last())
            ->filter()
            ->all();

        return [
            'currency_code' => $currency ?? $cached['currency_code'],
            'country_code' => $cached['country_code'],
            'accepted_card_brands' => $cached['accepted_card_brands'],
            'supported_digital_wallets' => ($cached['wallet_providers'] ?? []) !== [] ? $wallets : ($cached['store_digital_wallets'] ?? $cached['supported_digital_wallets'] ?? []),
            'payment_methods' => collect($cached['payment_methods'])->filter(fn (array $method) => $shown($method['type']))->values()->all(),
        ];
    }

    /**
     * Wallets the app may offer through this gateway (card 3.9), for POST /v1/checkout/wallet-pay:
     * switched on, chargeable by the server and with the public ids the wallet sheets need.
     * contracts/checkout/v1/payment_wallets.schema.json
     */
    private function walletsFor(PaymentGateway $gateway, ?string $storeCountry): object
    {
        $type = PaymentGatewayType::from($gateway->gateway_type);
        $config = $gateway->getPublicConfig();
        $walletConfig = $gateway->getPublicWalletConfig();
        $wallets = [];

        if ($gateway->offersWallet(PaymentGatewayType::APPLE_PAY) && filled($walletConfig['apple_pay_merchant_id'] ?? null)) {
            $wallets[PaymentGatewayType::APPLE_PAY] = [
                'psp_type' => $type->checkoutPspType(),
                'merchant_id' => $walletConfig['apple_pay_merchant_id'],
                'country_code' => $storeCountry ?: 'AE',
                'supported_networks' => ['visa', 'masterCard', 'amex', 'mada'],
                'merchant_capabilities' => ['supports3DS'],
            ];
        }

        $tokenization = $type->googlePayTokenization();

        if ($tokenization && $gateway->offersWallet(PaymentGatewayType::GOOGLE_PAY) && filled($config[$tokenization['merchant_id_field']] ?? null)) {
            $wallets[PaymentGatewayType::GOOGLE_PAY] = [
                'psp_type' => $type->checkoutPspType(),
                'environment' => $gateway->is_test_mode ? 'TEST' : 'PRODUCTION',
                'gateway' => $tokenization['gateway'],
                'gateway_merchant_id' => $config[$tokenization['merchant_id_field']],
                'merchant_id' => $walletConfig['google_pay_merchant_id'] ?? null,
                'merchant_name' => $walletConfig['google_pay_merchant_name'] ?? null,
                'allowed_card_networks' => ['VISA', 'MASTERCARD', 'AMEX'],
                'allowed_auth_methods' => ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
            ];
        }

        return (object) $wallets;
    }
}
