<?php

use App\Http\Controllers\Api\AddonController;
use App\Http\Controllers\Api\AmazonPaymentController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CheckoutSessionController;
use App\Http\Controllers\Api\ContentController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\InAppMessageController;
use App\Http\Controllers\Api\LandingPageController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PayPalController;
use App\Http\Controllers\Api\ShopifyComplianceController;
use App\Http\Controllers\Api\ShopifyWebhookController;
use App\Http\Controllers\Api\StripeController;
use App\Http\Controllers\Api\TabbyController;
use App\Http\Controllers\Api\TamaraController;
use App\Http\Controllers\Api\TapController;
use App\Http\Controllers\Api\WalletPaymentController;
use App\Http\Controllers\PaymentTestRunController;
use App\Http\Middleware\RequireDeviceId;
use App\Http\Middleware\ResolveCommerceContext;
use App\Http\Middleware\ResolveCustomerToken;
use App\Http\Middleware\ResolveTenantFromAppKey;
use App\Http\Middleware\UseShopperLanguage;
use App\Http\Middleware\VerifyShopifyWebhook;
use Illuminate\Support\Facades\Route;

Route::middleware(ResolveTenantFromAppKey::class)->group(function () {
    // Content endpoints
    Route::get('v1/ping', [ContentController::class, 'ping']);
    // Grids filled from the store use the shopper's language and country, like /v1/catalog
    Route::get('v1/home', [ContentController::class, 'home'])->middleware(ResolveCommerceContext::class.':'.ResolveCommerceContext::LENIENT);
    Route::get('v1/introduction', [ContentController::class, 'introduction']);
    Route::get('v1/welcome', [ContentController::class, 'welcome'])->middleware(ResolveCommerceContext::class.':'.ResolveCommerceContext::LENIENT);
    Route::get('v1/app-config', [ContentController::class, 'appConfig']);
    // Card 9.1: payment methods follow the shopper's country's currency; an unknown country is the default one
    Route::get('v1/payment-settings', [ContentController::class, 'paymentSettings'])->middleware(ResolveCommerceContext::class.':'.ResolveCommerceContext::LENIENT);

    // Event landing pages (contracts/landing-pages/v1): customer/v1 error shape; the page ignores an unknown country like /v1/home
    Route::middleware('throttle:landing-pages')->group(function () {
        Route::get('v1/landing-pages/{handle}', [LandingPageController::class, 'show'])
            ->middleware(ResolveCommerceContext::class.':'.ResolveCommerceContext::LENIENT);
        Route::get('v1/landing-pages/{handle}/products', [LandingPageController::class, 'products'])
            ->middleware(ResolveCommerceContext::class);
    });

    // Card 8.10: in-app messages (contracts/in-app-messages/v1); a valid X-Customer-Token means signed in.
    // Card 9.3: welcome screens and in-app messages follow the shopper's country, read leniently as on /v1/home
    Route::get('v1/in-app-messages', [InAppMessageController::class, 'index'])
        ->middleware([ResolveCustomerToken::class.':'.ResolveCustomerToken::IGNORE_INVALID, ResolveCommerceContext::class.':'.ResolveCommerceContext::LENIENT]);

    // Device token endpoints
    // A valid X-Customer-Token links the device to that shopper; a missing or invalid one leaves its link
    // alone. A linked device is unregistered only with its shopper's token.
    Route::post('v1/device-tokens/register', [DeviceTokenController::class, 'register'])
        ->middleware(ResolveCustomerToken::class.':'.ResolveCustomerToken::IGNORE_INVALID);
    Route::post('v1/device-tokens/unregister', [DeviceTokenController::class, 'unregister'])
        ->middleware(ResolveCustomerToken::class.':'.ResolveCustomerToken::IGNORE_INVALID);

    // Addon endpoints
    Route::get('v1/addons', [AddonController::class, 'index']);

    // Store-backed endpoints read the shopper's language and country
    Route::middleware(ResolveCommerceContext::class)->group(function () {
        // Catalog endpoints (platform-neutral)
        Route::middleware('throttle:commerce-catalog')->group(function () {
            Route::get('v1/catalog/products', [CatalogController::class, 'products']);
            Route::get('v1/catalog/products/by-ids', [CatalogController::class, 'productsByIds']);
            Route::get('v1/catalog/product', [CatalogController::class, 'product']);
            Route::get('v1/catalog/search', [CatalogController::class, 'search'])->middleware('throttle:commerce-scoped-search');
            Route::get('v1/catalog/collections', [CatalogController::class, 'collections']);
            Route::get('v1/catalog/categories', [CatalogController::class, 'categories']);
            Route::get('v1/catalog/brands', [CatalogController::class, 'brands']);
            Route::get('v1/catalog/languages', [CatalogController::class, 'languages']);
            Route::get('v1/catalog/countries', [CatalogController::class, 'countries']);
        });

        // Cart and checkout endpoints: every shopper's cart is keyed by their X-Device-ID.
        // A signed-in shopper's X-Customer-Token is optional here, but an invalid one is a 401,
        // except after payment (record-payment, wallet-pay, confirm), where it's ignored: the session
        // already holds the customer.
        Route::middleware(RequireDeviceId::class)->group(function () {
            Route::middleware(ResolveCustomerToken::class.':'.ResolveCustomerToken::OPTIONAL)->group(function () {
                Route::post('v1/cart/add', [CartController::class, 'add']);
                Route::post('v1/cart/remove', [CartController::class, 'remove']);
                Route::post('v1/cart/update', [CartController::class, 'update']);
                Route::post('v1/cart/clear', [CartController::class, 'clear']);
                Route::get('v1/cart', [CartController::class, 'get']);

                Route::post('v1/checkout/session', [CheckoutSessionController::class, 'create']);
            });

            Route::middleware(ResolveCustomerToken::class.':'.ResolveCustomerToken::IGNORE_INVALID)->group(function () {
                Route::post('v1/checkout/record-payment', [CheckoutSessionController::class, 'recordPayment']);
                Route::post('v1/checkout/wallet-pay', [WalletPaymentController::class, 'pay']);
                Route::post('v1/checkout/confirm', [CheckoutSessionController::class, 'confirm']);
            });
        });
    });

    // Customer accounts (contracts/customer/v1). Ids travel in bodies and query strings only.
    Route::middleware([UseShopperLanguage::class, 'throttle:customer'])->prefix('v1/customer')->group(function () {
        Route::post('signup', [CustomerController::class, 'signup'])->middleware('throttle:customer-signup');
        Route::post('login', [CustomerController::class, 'login'])->middleware('throttle:customer-login');
        Route::post('password/reset', [CustomerController::class, 'passwordReset'])->middleware('throttle:customer-password-reset');
        // Card 8.12: the store's own sign-in page (path 1).
        Route::get('sign-in-options', [CustomerController::class, 'signInOptions']);
        Route::post('store-login', [CustomerController::class, 'storeLogin'])->middleware('throttle:customer-login');
        // Card 8.12: our own Google and Apple sign-in (path 2, stores without their own sign-in).
        Route::post('social-login', [CustomerController::class, 'socialLogin'])->middleware('throttle:customer-login');
        Route::post('social-login/apple/callback', [CustomerController::class, 'appleCallback'])->middleware('throttle:customer-login');
        Route::post('logout', [CustomerController::class, 'logout'])->middleware(ResolveCustomerToken::class.':'.ResolveCustomerToken::LENIENT);

        Route::middleware(ResolveCustomerToken::class)->group(function () {
            Route::post('token/renew', [CustomerController::class, 'renew']);
            Route::get('profile', [CustomerController::class, 'profile']);
            Route::post('profile/update', [CustomerController::class, 'updateProfile']);
            Route::get('addresses', [CustomerController::class, 'addresses']);
            Route::post('addresses/create', [CustomerController::class, 'createAddress']);
            Route::post('addresses/update', [CustomerController::class, 'updateAddress']);
            Route::post('addresses/delete', [CustomerController::class, 'deleteAddress']);
            Route::post('addresses/set-default', [CustomerController::class, 'setDefaultAddress']);
            Route::get('orders', [CustomerController::class, 'orders']);
            Route::get('order', [CustomerController::class, 'order']);
            Route::get('wishlist', [CustomerController::class, 'wishlist']);
            Route::post('wishlist/add', [CustomerController::class, 'addToWishlist']);
            Route::post('wishlist/remove', [CustomerController::class, 'removeFromWishlist']);
            Route::post('delete', [CustomerController::class, 'delete']);
        });
    });

    // Payment endpoints
    Route::post('v1/payments/tabby/initialize', [TabbyController::class, 'initialize']);
    Route::post('v1/payments/tamara/initialize', [TamaraController::class, 'initialize']);
    // Card 10.7: the session's PaymentIntent for Stripe's payment sheet (cards, Apple Pay, Google Pay)
    Route::post('v1/payments/stripe/initialize', [StripeController::class, 'initialize']);
    // Card 10.8: the session's PayPal order; the app opens its approval link
    Route::post('v1/payments/paypal/initialize', [PayPalController::class, 'initialize']);

    // Amazon Payment Services (PayFort) endpoints
    Route::post('v1/payments/aps/sdk-token', [AmazonPaymentController::class, 'sdkToken']);
    Route::post('v1/payments/aps/verify/{fort_id}', [AmazonPaymentController::class, 'verify']);

    // Tap Payments endpoints
    Route::post('v1/payments/tap/hash', [TapController::class, 'hash']);
    Route::get('v1/payments/tap/status/{charge_id}', [TapController::class, 'status']);
    Route::post('v1/payments/tap/initialize', [TapController::class, 'initialize']);
    Route::post('v1/payments/tap/callback', [TapController::class, 'callback']);
    Route::post('v1/payments/tap/verify/{charge_id}', [TapController::class, 'verify']);

    // Orders. Status needs the shopper's phone or email; the tracking override is a staff
    // testing tool behind a server-to-server secret (commerce.tracking_override_secret).
    Route::middleware('throttle:commerce-orders')->group(function () {
        Route::get('v1/orders/{order_id}/status', [OrderController::class, 'status'])->middleware('throttle:commerce-order-status');
        Route::post('v1/orders/{order_id}/tracking-status', [OrderController::class, 'overrideTrackingStatus']);
    });
});

// Shopify webhooks: no app key; signed with the Shopify app secret, client from the shop domain
Route::middleware(VerifyShopifyWebhook::class)->prefix('webhooks/shopify')->group(function () {
    Route::post('checkouts/create', [ShopifyWebhookController::class, 'checkoutCreate']);
    Route::post('checkouts/update', [ShopifyWebhookController::class, 'checkoutUpdate']);
    Route::post('orders/create', [ShopifyWebhookController::class, 'orderCreate']);
});

// Shopify's mandatory compliance webhooks (set in the Partner app config, not registered by API)
Route::middleware(VerifyShopifyWebhook::class)->prefix('webhooks/shopify')->group(function () {
    Route::post('customers/data_request', [ShopifyComplianceController::class, 'customersDataRequest']);
    Route::post('customers/redact', [ShopifyComplianceController::class, 'customersRedact']);
    Route::post('shop/redact', [ShopifyComplianceController::class, 'shopRedact']);
});

// PSP Webhook endpoints (no tenant middleware — resolved from payload)
Route::post('webhooks/tabby', [TabbyController::class, 'webhook']);
Route::post('webhooks/tamara', [TamaraController::class, 'webhook']);
// Card 10.7: the client's own Stripe account; the client comes from the PaymentIntent's metadata
Route::post('webhooks/stripe', [StripeController::class, 'webhook'])->name('payments.stripe.webhook');
// Card 10.8: the client's own PayPal app; the client comes from the order's custom_id
Route::post('webhooks/paypal', [PayPalController::class, 'webhook'])->name('payments.paypal.webhook');
// Tap's webhook for a staff test payment (card 5.2): its own URL per test run, checked like a real one.
Route::post('webhooks/tap/test-runs/{run}', [PaymentTestRunController::class, 'tapWebhook'])->name('payments.test-run.tap-webhook');
