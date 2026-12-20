<?php

namespace App\Http\Controllers;

use App\Enums\PlanLayout;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Stripe\Webhook;

class SubscriptionController extends Controller
{
    public function __construct(
        private CountryPricingService $pricingService,
        private StripeBilling $stripe,
    ) {}

    public function index(Request $request)
    {
        $currentCountry = $this->pricingService->getCurrentCountry();
        $countries = $this->pricingService->getActiveCountries();
        $country = $this->pricingService->getCountry($currentCountry);

        // Active plans priced in this country, each with what its card shows.
        $plans = $this->offeredPlans($currentCountry);
        $offers = $plans->mapWithKeys(fn (Package $plan) => [$plan->id => $this->pricingService->planOffer($plan->pricing->first())]);

        // The plan and period asked for (?plan=growth or ?plan=<id>, ?billing=yearly, or the
        // form sent back with errors), else the popular plan (or the first) paid yearly.
        $asked = (string) ($request->old('package_id') ?? $request->query('plan', ''));
        $package = $plans->first(fn (Package $plan) => $asked !== '' && ($plan->slug === strtolower($asked) || (string) $plan->id === $asked))
            ?? $plans->firstWhere('is_popular', true)
            ?? $plans->first();
        $period = $request->old('billing_period', $request->query('billing'));
        $billingPeriod = in_array($period, ['monthly', 'yearly'], true) ? $period : 'yearly';

        // The note by "Pay Yearly": the months every plan gives free, else the best saving, else none.
        $freeMonths = $offers->pluck('yearly_free_months')->unique();
        $bestSaving = (int) $offers->max('yearly_saving_percent');
        $yearlyNote = match (true) {
            $freeMonths->count() === 1 && $freeMonths->first() > 0 => $freeMonths->first().' '.Str::plural('month', $freeMonths->first()).' free',
            $bestSaving > 0 => 'Save up to '.$bestSaving.'%',
            default => null,
        };

        // Add-ons buyable in this country (null price = not buyable there), and those priced on request.
        $addonPricing = $this->pricingService->getAddonsWithPricing($currentCountry, 'monthly');
        $addonYearlyPricing = $this->pricingService->getAddonsWithPricing($currentCountry, 'yearly');
        $addons = Addon::where('is_active', true)->ordered()->get()
            ->filter(fn (Addon $addon) => $addon->priced_on_request || isset($addonPricing[$addon->id]))
            ->values();

        // Extras chosen before the form came back with errors: addon id => quantity.
        $selectedAddons = collect((array) $request->old('selected_addons', []))
            ->filter(fn ($quantity, $addonId) => isset($addonPricing[$addonId]) && is_numeric($quantity))
            ->map(fn ($quantity) => (int) $quantity)
            ->all();

        // What prices are shown with (the currency's code unless the font has its sign).
        $currencyLabel = $country?->priceLabel() ?? '';

        // Plans side by side or one per row, as staff chose (Sign-up page settings).
        $planLayout = PlanLayout::current();

        return view('subscriptions.index', compact(
            'plans',
            'offers',
            'package',
            'billingPeriod',
            'yearlyNote',
            'addons',
            'selectedAddons',
            'countries',
            'currentCountry',
            'country',
            'addonPricing',
            'addonYearlyPricing',
            'currencyLabel',
            'planLayout'
        ));
    }

    /**
     * Active plans priced in a country, in their order, each with only that country's active pricing.
     *
     * @return Collection<int, Package>
     */
    private function offeredPlans(string $countryCode): Collection
    {
        return Package::where('is_active', true)
            ->with(['pricing' => fn ($query) => $query->where('country_code', $countryCode)->active()])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (Package $plan) => $plan->pricing->isNotEmpty())
            ->values();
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
            'package_id' => 'required|integer',
            'full_name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'country_code' => 'required|string|max:10',
            'phone' => 'required|string|max:20',
            'company_name' => 'required|string|max:255',
            'website' => 'nullable|string|max:255',
            'password' => ['required', 'string', Password::defaults()],
            'billing_period' => 'required|in:monthly,yearly',
            // addon id => quantity (hours for an hourly extra, else 1)
            'selected_addons' => 'nullable|array|max:20',
            'selected_addons.*' => 'required',
            'pricing_country' => 'required|string|size:2', // Country code for pricing
        ]);

        // Validate pricing country exists
        if (! $this->pricingService->isValidCountry($validated['pricing_country'])) {
            return back()->withErrors(['pricing_country' => 'Invalid country selected']);
        }

        // Only a plan on offer can be bought: active and priced in the pricing country.
        if (! $this->offeredPlans($validated['pricing_country'])->contains('id', (int) $validated['package_id'])) {
            throw ValidationException::withMessages([
                'package_id' => 'This plan isn\'t available in your region. Please choose another plan.',
            ]);
        }

        $selectedAddons = $this->selectedAddons($validated['selected_addons'] ?? [], $validated['pricing_country'], $validated['billing_period']);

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

            // Create subscription with pending status
            $subscription = Subscription::create([
                'tenant_id' => $tenant->id,
                'package_id' => $validated['package_id'],
                'billing_period' => $validated['billing_period'],
                'country_code' => $validated['pricing_country'],
                'selected_addons' => $selectedAddons,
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

    /**
     * The chosen add-ons as stored on the sign-up: each one buyable in the pricing country, with
     * one of it, or a number of hours for an hourly extra.
     *
     * @param  array<int|string, int|string>  $input  addon id => quantity
     * @return list<array{addon_id: int, quantity: int}>
     */
    private function selectedAddons(array $input, string $countryCode, string $billingPeriod): array
    {
        $addons = Addon::whereIn('id', array_filter(array_keys($input), 'is_numeric'))
            ->with(['countryPricing' => fn ($query) => $query->where('country_code', $countryCode)->active()->with('country')])
            ->get()
            ->keyBy('id');
        $selected = [];

        foreach ($input as $addonId => $quantity) {
            $addon = $addons[$addonId] ?? null;

            if (! $addon || ! $this->pricingService->getAddonPricing($addon, $countryCode, $billingPeriod)) {
                throw ValidationException::withMessages([
                    "selected_addons.$addonId" => ($addon?->priced_on_request ? "{$addon->name} is priced on request; ask us for a price." : 'This add-on is not available.'),
                ]);
            }

            if ($error = $addon->quantityError($quantity)) {
                throw ValidationException::withMessages(["selected_addons.$addonId" => $error]);
            }

            $selected[] = ['addon_id' => $addon->id, 'quantity' => (int) $quantity];
        }

        return $selected;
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

            // Recurring add-ons bill with the plan; one-time extras are charged on the first invoice.
            $addonLines = [];
            foreach ($subscription->selectedAddonQuantities() as $addonId => $quantity) {
                if ($addonPricing = $this->pricingService->getAddonPricing($addonId, $countryCode, $subscription->billing_period)) {
                    $addonLines[] = ['pricing' => $addonPricing, 'quantity' => $quantity];
                    $lineItems[] = $this->pricingService->getAddonLineItem($addonPricing, $quantity);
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

            $country = $this->pricingService->getCountry($countryCode);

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
                'addonLines' => $addonLines,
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
