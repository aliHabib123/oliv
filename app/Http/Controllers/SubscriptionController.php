<?php

namespace App\Http\Controllers;

use App\Models\Addon;
use App\Models\Package;
use App\Models\StripeWebhookEvent;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use App\Services\Billing\StripeWebhookHandler;
use App\Services\Billing\SubscriptionActivation;
use App\Services\CountryPricingService;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rules\Password;
use Stripe\Webhook;

class SubscriptionController extends Controller
{
    public function __construct(
        private CountryPricingService $pricingService,
        private StripeBilling $stripe,
    ) {}

    public function index(Request $request)
    {
        $addons = Addon::where('is_active', true)->get();

        $currentCountry = $this->pricingService->getCurrentCountry();
        $countries = $this->pricingService->getActiveCountries();
        $country = $this->pricingService->getCountry($currentCountry);

        // Active plans priced in this country; the one asked for (?plan=id), else the first.
        $plans = Package::where('is_active', true)
            ->with(['pricing' => fn ($query) => $query->where('country_code', $currentCountry)->active()])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (Package $plan) => $plan->pricing->isNotEmpty());
        $package = $plans->firstWhere('id', (int) $request->query('plan')) ?? $plans->first();

        $packagePricing = $package ? $this->pricingService->getPackagePricing($package, $currentCountry, 'monthly') : null;
        $yearlyPricing = $package ? $this->pricingService->getPackagePricing($package, $currentCountry, 'yearly') : null;
        $yearlySaving = $package ? $this->pricingService->yearlySavingPercent($packagePricing['price'], $yearlyPricing['price']) : 0;

        // Get addon pricing for current country
        $addonPricing = $this->pricingService->getAddonsWithPricing($currentCountry, 'monthly');

        $currencySymbol = $country?->symbol ?? '';

        return view('subscriptions.index', compact(
            'plans',
            'package',
            'addons',
            'countries',
            'currentCountry',
            'country',
            'packagePricing',
            'yearlyPricing',
            'yearlySaving',
            'addonPricing',
            'currencySymbol'
        ));
    }

    /**
     * Set country in session (AJAX endpoint)
     */
    public function setCountry(Request $request)
    {
        $validated = $request->validate([
            'country' => 'required|string|size:2',
        ]);

        if (! $this->pricingService->isValidCountry($validated['country'])) {
            return response()->json(['error' => 'Invalid country'], 400);
        }

        $this->pricingService->setCountry($validated['country']);

        return response()->json([
            'success' => true,
            'country' => $validated['country'],
        ]);
    }

    public function subscribe(Request $request)
    {
        $validated = $request->validate([
            'package_id' => 'required|exists:packages,id',
            'full_name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'country_code' => 'required|string|max:10',
            'phone' => 'required|string|max:20',
            'company_name' => 'required|string|max:255',
            'website' => 'nullable|string|max:255',
            'password' => ['required', 'string', Password::defaults()],
            'billing_period' => 'required|in:monthly,yearly',
            'selected_addons' => 'nullable|string',
            'pricing_country' => 'required|string|size:2', // Country code for pricing
        ]);

        // Validate pricing country exists
        if (! $this->pricingService->isValidCountry($validated['pricing_country'])) {
            return back()->withErrors(['pricing_country' => 'Invalid country selected']);
        }

        try {
            DB::beginTransaction();

            // Create tenant with pending_payment status
            $tenant = Tenant::create([
                'name' => $validated['company_name'],
                'email' => $validated['email'],
                'phone' => $validated['country_code'].$validated['phone'],
                'website' => $validated['website'],
                'status' => 'pending_payment',
            ]);

            // Create user linked to tenant
            $user = User::create([
                'tenant_id' => $tenant->id,
                'name' => $validated['full_name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
            ]);

            // Assign owner role to user
            $user->assignRole('owner');

            // Parse selected addons
            $selectedAddons = [];
            if (! empty($validated['selected_addons'])) {
                $selectedAddons = array_map('intval', explode(',', $validated['selected_addons']));
            }

            // Create subscription with pending status
            $subscription = Subscription::create([
                'tenant_id' => $tenant->id,
                'package_id' => $validated['package_id'],
                'billing_period' => $validated['billing_period'],
                'country_code' => $validated['pricing_country'],
                'selected_addons' => json_encode($selectedAddons),
                'status' => 'pending_payment',
                'subscribed_at' => now(),
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Sign-up failed', ['error' => $e->getMessage()]);

            return back()->withInput($request->except('password'))
                ->withErrors(['error' => 'We couldn\'t create your account. Please try again or contact us.']);
        }

        if (Auth::check()) {
            Auth::logout();
            $request->session()->invalidate();
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->to(self::paymentUrl($subscription));
    }

    public function payment($tenant, $subscription)
    {
        $tenant = Tenant::findOrFail($tenant);
        $subscription = Subscription::with('package')->findOrFail($subscription);

        // Verify subscription belongs to tenant and is pending
        if ($subscription->tenant_id != $tenant->id || $subscription->status != 'pending_payment') {
            abort(404);
        }

        try {
            // Get country-specific pricing
            $countryCode = $subscription->country_code ?? $this->pricingService->defaultCountry();
            $packagePricing = $this->pricingService->getPackagePricing($subscription->package, $countryCode, $subscription->billing_period);

            if (! $packagePricing) {
                return back()->withErrors(['error' => 'Pricing not available for selected country']);
            }

            $interval = $subscription->billing_period === 'yearly' ? 'year' : 'month';
            $unitAmount = $this->pricingService->minorUnits($packagePricing['price']);
            $currency = strtolower($packagePricing['currency']);

            // Build line items array starting with the subscription package
            $packageName = $subscription->package->name;
            $packageDescription = $subscription->package->description;

            if ($subscription->billing_period === 'yearly') {
                $packageName .= ' (Annual Subscription)';
                $packageDescription = 'Billed once per year. '.$packageDescription;
            }

            $lineItems = [[
                'price_data' => [
                    'currency' => $currency,
                    'product_data' => [
                        'name' => $packageName,
                        'description' => $packageDescription,
                    ],
                    'unit_amount' => $unitAmount,
                    'recurring' => [
                        'interval' => $interval,
                    ],
                ],
                'quantity' => 1,
            ]];

            // Add selected addons to line items
            $selectedAddons = json_decode($subscription->selected_addons, true) ?? [];
            if (! empty($selectedAddons)) {
                foreach ($selectedAddons as $addonId) {
                    $addonPricing = $this->pricingService->getAddonPricing($addonId, $countryCode, $subscription->billing_period);

                    if (! $addonPricing) {
                        continue; // Skip if pricing not available
                    }

                    $addonAmount = $this->pricingService->minorUnits($addonPricing['price']);
                    $addonName = $addonPricing['addon']->name;
                    $addonDescription = $addonPricing['addon']->description;

                    if ($subscription->billing_period === 'yearly') {
                        $addonName .= ' (Annual)';
                        $addonDescription = 'Billed annually. '.$addonDescription;
                    }

                    $lineItems[] = [
                        'price_data' => [
                            'currency' => $currency,
                            'product_data' => [
                                'name' => $addonName,
                                'description' => $addonDescription,
                            ],
                            'unit_amount' => $addonAmount,
                            'recurring' => [
                                'interval' => $interval,
                            ],
                        ],
                        'quantity' => 1,
                    ];
                }
            }

            if ($setupFeeLineItem = $this->pricingService->getSetupFeeLineItem($packagePricing)) {
                $lineItems[] = $setupFeeLineItem;
            }

            // Create Stripe Checkout Session
            $checkoutSession = $this->stripe->createCheckoutSession([
                'payment_method_types' => ['card'],
                'line_items' => $lineItems,
                'mode' => 'subscription',
                'success_url' => route('subscriptions.success').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => self::paymentUrl($subscription),
                'client_reference_id' => $subscription->id,
                'customer_email' => $tenant->email,
                'metadata' => [
                    'subscription_id' => $subscription->id,
                    'tenant_id' => $tenant->id,
                    'billing_period' => $subscription->billing_period,
                ],
                // Copied onto the Stripe subscription and its invoices, so their webhooks find the
                // sign-up even when they arrive before checkout.session.completed.
                'subscription_data' => [
                    'metadata' => [
                        'subscription_id' => $subscription->id,
                        'tenant_id' => $tenant->id,
                    ],
                ],
            ]);

            // Get country and addon pricing for display
            $country = $this->pricingService->getCountry($countryCode);
            $addonPricingData = [];
            if (! empty($selectedAddons)) {
                foreach ($selectedAddons as $addonId) {
                    $addonPricingData[$addonId] = $this->pricingService->getAddonPricing($addonId, $countryCode, $subscription->billing_period);
                }
            }

            // The plan's monthly price, to show the yearly discount.
            $monthlyPricing = $subscription->billing_period === 'yearly'
                ? $this->pricingService->getPackagePricing($subscription->package, $countryCode, 'monthly')
                : null;

            return view('subscriptions.payment', [
                'tenant' => $tenant,
                'subscription' => $subscription,
                'checkoutSessionId' => $checkoutSession->id,
                'stripePublicKey' => config('services.stripe.key'),
                'country' => $country,
                'packagePricing' => $packagePricing,
                'monthlyPricing' => $monthlyPricing,
                'yearlySaving' => $monthlyPricing ? $this->pricingService->yearlySavingPercent($monthlyPricing['price'], $packagePricing['price']) : 0,
                'addonPricingData' => $addonPricingData,
            ]);

        } catch (\Exception $e) {
            Log::error('Stripe checkout session could not be created', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['error' => 'We couldn\'t open the payment page. Please try again or contact us.']);
        }
    }

    /**
     * Card 6.8: the payment page of one sign-up, as an expiring signed link (its ids are
     * sequential, so the link itself is what binds it to the payer).
     */
    public static function paymentUrl(Subscription $subscription): string
    {
        return URL::temporarySignedRoute(
            'subscriptions.payment',
            now()->addHours(config('onboarding.link_ttl_hours', 72)),
            ['tenant' => $subscription->tenant_id, 'subscription' => $subscription->id],
        );
    }

    /**
     * Stripe's return page. Onboarding opens only once Stripe says the session is paid; if the
     * webhook hasn't landed yet the sign-up is activated here (same path, runs once).
     */
    public function success(Request $request, SubscriptionActivation $activation)
    {
        $sessionId = $request->query('session_id');

        if (! is_string($sessionId) || $sessionId === '') {
            return redirect()->route('subscriptions.index');
        }

        try {
            $session = $this->stripe->checkoutSession($sessionId);
        } catch (\Throwable $e) {
            Log::warning('Stripe success page: checkout session not found', ['error' => $e->getMessage()]);

            return view('subscriptions.success', ['state' => 'unknown']);
        }

        $tenant = Tenant::find($session->metadata->tenant_id ?? null);

        if (! $tenant) {
            return view('subscriptions.success', ['state' => 'unknown']);
        }

        if (! StripeBilling::isPaid($session)) {
            $subscription = $tenant->subscriptions()->whereKey($session->metadata->subscription_id ?? null)->first();

            return view('subscriptions.success', [
                // A completed session still being paid (e.g. a delayed method) is worth waiting for.
                'state' => ($session->status ?? null) === 'complete' ? 'confirming' : 'unpaid',
                'paymentUrl' => $subscription?->status === 'pending_payment' ? self::paymentUrl($subscription) : null,
            ]);
        }

        try {
            $activation->activate($session);
        } catch (\Throwable $e) {
            Log::error('Stripe success page: activation failed', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);

            return view('subscriptions.success', ['state' => 'confirming']);
        }

        return view('subscriptions.success', [
            'state' => 'paid',
            'onboardingUrl' => OnboardingLink::resume($tenant->refresh()),
        ]);
    }

    public function webhook(Request $request, StripeWebhookHandler $handler)
    {
        $endpointSecret = config('services.stripe.webhook_secret');

        // Fails closed: with no signing secret anyone could sign an event.
        if (blank($endpointSecret)) {
            Log::warning('Stripe webhook: STRIPE_WEBHOOK_SECRET not set, rejected');

            return response()->json(['error' => 'Webhook signature verification failed'], 400);
        }

        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $endpointSecret);
        } catch (\Exception $e) {
            Log::warning('Stripe webhook: signature verification failed');

            return response()->json(['error' => 'Webhook signature verification failed'], 400);
        }

        // Recorded with its handling: a retry of a handled event is skipped (no second email), and
        // an event whose handling failed is rolled back, so Stripe's retry runs it again.
        DB::transaction(function () use ($event, $handler): void {
            $recorded = StripeWebhookEvent::query()->insertOrIgnore([
                'stripe_event_id' => $event->id,
                'type' => $event->type,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($recorded === 0) {
                Log::info('Stripe webhook: event already handled', ['event_id' => $event->id, 'type' => $event->type]);

                return;
            }

            $handler->handle($event);
        });

        return response()->json(['status' => 'success']);
    }
}
