<?php

use App\Http\Controllers\MessageAttachmentController;
use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Http\Controllers\Onboarding\FinishController;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Http\Controllers\Onboarding\TemplateController;
use App\Http\Controllers\PaymentReturnController;
use App\Http\Controllers\PaymentTestRunController;
use App\Http\Controllers\StoreListingFileController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Middleware\EnsureOnboardingOpen;
use App\Http\Middleware\EnsureSetupStepOpen;
use App\Http\Middleware\EnsureTemplateChosen;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect('/admin');
    }

    return redirect('/admin/login');
});

// Public subscription routes
Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
Route::post('/subscriptions/set-country', [SubscriptionController::class, 'setCountry'])->name('subscriptions.set-country');
Route::post('/subscriptions/subscribe', [SubscriptionController::class, 'subscribe'])
    ->middleware('throttle:signup')
    ->name('subscriptions.subscribe');
// A signed link per sign-up (SubscriptionController::paymentUrl): the ids alone don't open it.
Route::get('/subscriptions/payment/{tenant}/{subscription}', [SubscriptionController::class, 'payment'])
    ->middleware('signed')
    ->name('subscriptions.payment');
Route::get('/subscriptions/success', [SubscriptionController::class, 'success'])->name('subscriptions.success');
Route::post('/webhooks/stripe', [SubscriptionController::class, 'webhook'])->name('webhooks.stripe');

// PSP return pages (Tabby, Tamara, Tap, PayPal; PaymentReturnUrls): GET only, no app key, no session or cookies.
Route::get('/payments/{psp}/{outcome}', PaymentReturnController::class)
    ->whereIn('psp', ['tabby', 'tamara', 'tap', 'paypal'])
    ->whereIn('outcome', ['success', 'cancel', 'failure', 'redirect'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, ValidateCsrfToken::class, AddQueuedCookiesToResponse::class, EncryptCookies::class])
    ->name('payments.return');

// Staff "Test payment" (card 5.2): the hosted page returns here (APS by form POST). No session,
// cookies or CSRF; the run is found by its unguessable id and its status comes from the provider.
Route::match(['get', 'post'], '/payments/test-runs/{run}/{outcome}', [PaymentTestRunController::class, 'return'])
    ->whereIn('outcome', ['success', 'cancel', 'failure', 'redirect', 'return'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, ValidateCsrfToken::class, AddQueuedCookiesToResponse::class, EncryptCookies::class])
    ->middleware('throttle:30,1')
    ->name('payments.test-run.return');
Route::get('/payments/test-runs/{run}/open', [PaymentTestRunController::class, 'open'])
    ->middleware('auth')
    ->name('payments.test-run.open');

// Card 10.6: message attachments (private disk), to staff and the client's own team only; the
// controller answers 404 to anyone else, signed in or not.
Route::get('/admin/messages/attachments/{attachment}', MessageAttachmentController::class)
    ->name('client-messages.attachment');

// Card 10.9: store listing pictures (private disk), to staff and the client's owner and admins; staff
// download every picture as a zip and the text per store. Anyone else gets 404.
Route::get('/admin/store-listing/assets/{asset}', [StoreListingFileController::class, 'asset'])
    ->name('store-listing.asset');
Route::get('/admin/clients/{tenant}/store-listing/pictures.zip', [StoreListingFileController::class, 'zip'])
    ->name('store-listing.zip');
Route::get('/admin/clients/{tenant}/store-listing/{store}.{format}', [StoreListingFileController::class, 'export'])
    ->whereIn('store', ['app-store', 'google-play'])
    ->whereIn('format', ['txt', 'json'])
    ->name('store-listing.export');

// Onboarding wizard (post-payment, no auth yet). Every step and form action is a temporary
// signed link bound to one client (OnboardingLink); completed onboarding is locked. The OAuth
// callback is verified via state + HMAC instead (Shopify cannot carry our signature).
Route::prefix('onboarding')->name('onboarding.')->group(function () {
    $open = EnsureOnboardingOpen::class;
    // Card 6.13: steps after Template need a saved template.
    $template = EnsureTemplateChosen::class;
    $ownerMayReconnect = EnsureOnboardingOpen::class.':'.EnsureOnboardingOpen::ALLOW_OWNER;
    // Card 10.12: a step sent to YottoCode with the app saves nothing (Shopify: ShopifyConnectFlow).
    $stepOpen = fn (string $step): string => EnsureSetupStepOpen::class.':'.$step;

    // Step 1: connect Shopify.
    Route::get('/{tenant}/shopify', [ShopifyOnboardingController::class, 'show'])
        ->name('shopify.show')
        ->middleware(['signed', $ownerMayReconnect]);
    Route::post('/{tenant}/shopify/connect', [ShopifyOnboardingController::class, 'connect'])
        ->name('shopify.connect')
        ->middleware(['signed', $ownerMayReconnect]);
    Route::get('/shopify/callback', [ShopifyOnboardingController::class, 'callback'])
        ->name('shopify.callback');

    // Step 2: template — the client picks an industry and a template; their Home screen starts filled
    // (card 6.13). The template staff set on the Client form (else Theme::default()) is preselected.
    Route::get('/{tenant}/template', [TemplateController::class, 'show'])
        ->name('template.show')
        ->middleware(['signed', $open, $stepOpen('template')]);
    Route::post('/{tenant}/template', [TemplateController::class, 'save'])
        ->name('template.save')
        ->middleware(['signed', $open, $stepOpen('template')]);

    // Step 3: branding (app name, logo, colors) — pre-filled from Shopify brand assets.
    Route::get('/{tenant}/branding', [BrandingController::class, 'show'])
        ->name('branding.show')
        ->middleware(['signed', $open, $template, $stepOpen('branding')]);
    Route::post('/{tenant}/branding', [BrandingController::class, 'save'])
        ->name('branding.save')
        ->middleware(['signed', $open, $template, $stepOpen('branding')]);

    // Step 4: categories — pick collections; builds the Shopify `flutter-menu`.
    Route::get('/{tenant}/categories', [CategoriesController::class, 'show'])
        ->name('categories.show')
        ->middleware(['signed', $open, $template, $stepOpen('categories')]);
    Route::post('/{tenant}/categories', [CategoriesController::class, 'save'])
        ->name('categories.save')
        ->middleware(['signed', $open, $template, $stepOpen('categories')]);

    // Step 5: store info — contact, social, policy URLs (all optional). Saving completes onboarding.
    Route::get('/{tenant}/store-info', [StoreInfoController::class, 'show'])
        ->name('store-info.show')
        ->middleware(['signed', $open, $template, $stepOpen('store_details')]);
    Route::post('/{tenant}/store-info', [StoreInfoController::class, 'save'])
        ->name('store-info.save')
        ->middleware(['signed', $open, $template, $stepOpen('store_details')]);

    // Step 6: finish — completion screen (read-only, so it stays reachable after completion).
    Route::get('/{tenant}/finish', [FinishController::class, 'show'])
        ->name('finish.show')
        ->middleware(['signed', $template]);
});

// Admin pages renamed in card 2.3 (on-screen naming). Old bookmarks keep working:
// the rest of the path and the query string are carried over.
$renamedAdminPaths = [
    'tenants' => 'clients',
    'packages' => 'plans',
    'package-pricings' => 'plan-pricing',
    'templates' => 'presets',
    'template-builder' => 'preset-editor',
    'home-layout-assignments' => 'home-screen',
    'home-screen-tabs' => 'home-screen', // tabs page folded into Home screen (2.3)
    'home-layout' => 'home-screen',
    'introduction' => 'welcome-screens',
    'reset-tenants' => 'reset-clients',
    'app-settings' => 'branding', // split into Branding, Store details, Checkout options (2.3)
];

foreach ($renamedAdminPaths as $old => $new) {
    Route::get("admin/{$old}/{rest?}", function (Request $request, ?string $rest = null) use ($new) {
        $query = $request->getQueryString();

        return redirect(
            '/admin/'.$new.($rest !== null ? '/'.$rest : '').($query ? '?'.$query : ''),
            301,
        );
    })->where('rest', '.*');
}
