<?php

namespace App\Http\Controllers;

use App\Models\Addon;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use App\Services\Billing\SubscriptionActivation;
use App\Services\CountryPricingService;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\Checkout\Session as StripeSession;
use Stripe\Stripe;
use Stripe\Webhook;

class SubscriptionController extends Controller
{
    public function __construct(
        private CountryPricingService $pricingService
    ) {}

    public function index()
    {
        $packages = Package::where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $addons = Addon::where('is_active', true)->get();

        // Get current country from session or default to US
        $currentCountry = $this->pricingService->getCurrentCountry();
        $countries = $this->pricingService->getActiveCountries();
        $country = $this->pricingService->getCountry($currentCountry);

        // Get package pricing for current country
        $packagePricing = $this->pricingService->getPackagePricing($currentCountry, 'monthly');

        // Get addon pricing for current country
        $addonPricing = $this->pricingService->getAddonsWithPricing($currentCountry, 'monthly');

        // Currency symbol for backward compatibility
        $currencySymbol = $country ? $country->symbol : '$';

        return view('subscriptions.index', compact(
            'packages',
            'addons',
            'countries',
            'currentCountry',
            'country',
            'packagePricing',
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
            'password' => 'required|string|min:8',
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

            // Redirect to payment page
            return redirect()->route('subscriptions.payment', [
                'tenant' => $tenant->id,
                'subscription' => $subscription->id,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return back()->withErrors(['error' => 'Failed to create subscription: '.$e->getMessage()]);
        }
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
            Stripe::setApiKey(config('services.stripe.secret'));

            // Get country-specific pricing
            $countryCode = $subscription->country_code ?? 'US';
            $packagePricing = $this->pricingService->getPackagePricing($countryCode, $subscription->billing_period);

            if (! $packagePricing) {
                return back()->withErrors(['error' => 'Pricing not available for selected country']);
            }

            $interval = $subscription->billing_period === 'yearly' ? 'year' : 'month';
            $unitAmount = (int) ($packagePricing['price'] * 100); // Convert to cents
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

                    $addonAmount = (int) ($addonPricing['price'] * 100); // Convert to cents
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
            $checkoutSession = StripeSession::create([
                'payment_method_types' => ['card'],
                'line_items' => $lineItems,
                'mode' => 'subscription',
                'success_url' => route('subscriptions.success').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => route('subscriptions.payment', ['tenant' => $tenant->id, 'subscription' => $subscription->id]),
                'client_reference_id' => $subscription->id,
                'customer_email' => $tenant->email,
                'metadata' => [
                    'subscription_id' => $subscription->id,
                    'tenant_id' => $tenant->id,
                    'billing_period' => $subscription->billing_period,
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

            return view('subscriptions.payment', [
                'tenant' => $tenant,
                'subscription' => $subscription,
                'checkoutSessionId' => $checkoutSession->id,
                'stripePublicKey' => config('services.stripe.key'),
                'country' => $country,
                'packagePricing' => $packagePricing,
                'addonPricingData' => $addonPricingData,
            ]);

        } catch (\Exception $e) {
            return back()->withErrors(['error' => 'Failed to create payment session: '.$e->getMessage()]);
        }
    }

    /**
     * Stripe's return page. Onboarding opens only once Stripe says the session is paid; if the
     * webhook hasn't landed yet the sign-up is activated here (same path, runs once).
     */
    public function success(Request $request, StripeBilling $stripe, SubscriptionActivation $activation)
    {
        $sessionId = $request->query('session_id');

        if (! is_string($sessionId) || $sessionId === '') {
            return redirect()->route('subscriptions.index');
        }

        try {
            $session = $stripe->checkoutSession($sessionId);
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
                'paymentUrl' => $subscription?->status === 'pending_payment'
                    ? route('subscriptions.payment', ['tenant' => $tenant->id, 'subscription' => $subscription->id])
                    : null,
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

    public function webhook(Request $request)
    {
        Stripe::setApiKey(config('services.stripe.secret'));
        $endpointSecret = config('services.stripe.webhook_secret');

        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');

        // Fails closed: with no signing secret anyone could sign an event.
        if (blank($endpointSecret)) {
            Log::warning('Stripe webhook: STRIPE_WEBHOOK_SECRET not set, rejected');

            return response()->json(['error' => 'Webhook signature verification failed'], 400);
        }

        try {
            $event = Webhook::constructEvent(
                $payload, $sigHeader, $endpointSecret
            );
        } catch (\Exception $e) {
            Log::warning('Stripe webhook: signature verification failed');

            return response()->json(['error' => 'Webhook signature verification failed'], 400);
        }

        // Handle the event based on type
        switch ($event->type) {
            case 'checkout.session.completed':
                // Throws when activation fails (e.g. Stripe unreachable): the 500 makes Stripe retry.
                $this->handleCheckoutCompleted($event);
                break;

            case 'invoice.payment_succeeded':
                $this->handlePaymentSucceeded($event);
                break;

            case 'invoice.payment_failed':
                $this->handlePaymentFailed($event);
                break;

            case 'customer.subscription.updated':
                $this->handleSubscriptionUpdated($event);
                break;

            case 'customer.subscription.deleted':
                $this->handleSubscriptionDeleted($event);
                break;

            default:
                Log::info('Unhandled webhook event', ['type' => $event->type]);
        }

        return response()->json(['status' => 'success']);
    }

    private function handleCheckoutCompleted($event): void
    {
        $session = $event->data->object;

        Log::info('Webhook: Checkout completed', [
            'subscription_id' => $session->metadata->subscription_id ?? null,
            'tenant_id' => $session->metadata->tenant_id ?? null,
            'stripe_subscription_id' => $session->subscription ?? null,
        ]);

        app(SubscriptionActivation::class)->activate($session);
    }

    private function handlePaymentSucceeded($event)
    {
        $invoice = $event->data->object;
        $stripeSubscriptionId = $invoice->subscription;

        Log::info('Webhook: Payment succeeded', ['stripe_subscription_id' => $stripeSubscriptionId]);

        try {
            $subscription = Subscription::where('stripe_subscription_id', $stripeSubscriptionId)->first();

            if (! $subscription) {
                Log::warning('Subscription not found for payment success', ['stripe_subscription_id' => $stripeSubscriptionId]);

                return;
            }

            // Reset any failed payment attempts and ensure subscription is active
            $subscription->update(['status' => 'active']);
            $subscription->tenant->update(['status' => 'active']);

            Log::info('Subscription payment successful', ['subscription_id' => $subscription->id]);

            // TODO: Send receipt email
            // Mail::to($subscription->tenant->email)->send(new PaymentReceiptEmail($subscription, $invoice));

        } catch (\Exception $e) {
            Log::error('Payment success webhook failed', ['error' => $e->getMessage()]);
        }
    }

    private function handlePaymentFailed($event)
    {
        $invoice = $event->data->object;
        $stripeSubscriptionId = $invoice->subscription;
        $attemptCount = $invoice->attempt_count;

        Log::warning('Webhook: Payment failed', [
            'stripe_subscription_id' => $stripeSubscriptionId,
            'attempt_count' => $attemptCount,
        ]);

        try {
            $subscription = Subscription::where('stripe_subscription_id', $stripeSubscriptionId)->first();

            if (! $subscription) {
                Log::warning('Subscription not found for payment failure', ['stripe_subscription_id' => $stripeSubscriptionId]);

                return;
            }

            // Update subscription status to past_due
            $subscription->update(['status' => 'past_due']);
            $subscription->tenant->update(['status' => 'past_due']);

            Log::info('Subscription marked as past_due', [
                'subscription_id' => $subscription->id,
                'attempt_count' => $attemptCount,
            ]);

            // Send payment failure email to customer
            $user = User::where('tenant_id', $subscription->tenant_id)
                ->where('email', $subscription->tenant->email)
                ->first();

            if ($user) {
                // TODO: Send payment failure email
                // Mail::to($user->email)->send(new PaymentFailedEmail($subscription, $attemptCount));
                Log::info('Payment failure email should be sent', [
                    'email' => $user->email,
                    'attempt' => $attemptCount,
                ]);
            }

        } catch (\Exception $e) {
            Log::error('Payment failure webhook failed', ['error' => $e->getMessage()]);
        }
    }

    private function handleSubscriptionUpdated($event)
    {
        $stripeSubscription = $event->data->object;
        $stripeSubscriptionId = $stripeSubscription->id;
        $status = $stripeSubscription->status;

        Log::info('Webhook: Subscription updated', [
            'stripe_subscription_id' => $stripeSubscriptionId,
            'status' => $status,
        ]);

        try {
            $subscription = Subscription::where('stripe_subscription_id', $stripeSubscriptionId)->first();

            if (! $subscription) {
                Log::warning('Subscription not found for update', ['stripe_subscription_id' => $stripeSubscriptionId]);

                return;
            }

            // Map Stripe status to our status
            $ourStatus = match ($status) {
                'active' => 'active',
                'past_due' => 'past_due',
                'canceled' => 'cancelled',
                'unpaid' => 'cancelled',
                default => $subscription->status,
            };

            $subscription->update(['status' => $ourStatus]);
            $subscription->tenant->update(['status' => $ourStatus]);

            Log::info('Subscription status updated', [
                'subscription_id' => $subscription->id,
                'new_status' => $ourStatus,
            ]);

        } catch (\Exception $e) {
            Log::error('Subscription update webhook failed', ['error' => $e->getMessage()]);
        }
    }

    private function handleSubscriptionDeleted($event)
    {
        $stripeSubscription = $event->data->object;
        $stripeSubscriptionId = $stripeSubscription->id;

        Log::warning('Webhook: Subscription deleted/cancelled', ['stripe_subscription_id' => $stripeSubscriptionId]);

        try {
            $subscription = Subscription::where('stripe_subscription_id', $stripeSubscriptionId)->first();

            if (! $subscription) {
                Log::warning('Subscription not found for deletion', ['stripe_subscription_id' => $stripeSubscriptionId]);

                return;
            }

            // Mark subscription as cancelled
            $subscription->update(['status' => 'cancelled']);
            $subscription->tenant->update(['status' => 'cancelled']);

            Log::info('Subscription cancelled', ['subscription_id' => $subscription->id]);

            // TODO: Send cancellation confirmation email
            $user = User::where('tenant_id', $subscription->tenant_id)
                ->where('email', $subscription->tenant->email)
                ->first();

            if ($user) {
                // Mail::to($user->email)->send(new SubscriptionCancelledEmail($subscription));
                Log::info('Cancellation email should be sent', ['email' => $user->email]);
            }

        } catch (\Exception $e) {
            Log::error('Subscription deletion webhook failed', ['error' => $e->getMessage()]);
        }
    }
}
