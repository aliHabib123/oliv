@php
    use App\Services\CountryPricingService;

    $money = fn ($amount) => $currencyLabel.' '.CountryPricingService::displayAmount($amount);
    $chosen = $package ? $offers[$package->id] : null;
    $yearly = $billingPeriod === 'yearly';
@endphp
<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Choose your plan - YottoCode</title>
    @include('partials.yottocode-head')
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 flex flex-col" style="min-height: 100vh; margin: 0;">
    <header class="bg-white shadow-sm py-4" style="position: fixed; top: 0; left: 0; right: 0; z-index: 20; width: 100vw;">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 relative flex items-center justify-center">
            {{-- Back to the page the visitor came from (the website's pricing), else the website. --}}
            <a href="https://yottocode.com" id="back-link" class="absolute left-4 sm:left-6 lg:left-8 inline-flex items-center gap-1 text-sm font-medium text-gray-600 hover:text-gray-900 transition">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                </svg>
                Back
            </a>
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-[30px] w-auto">
        </div>
    </header>

    <div class="flex-1 px-4 sm:px-6 lg:px-8" style="padding-top: 5rem; display: flex; flex-direction: column;">
        <div class="max-w-7xl mx-auto pt-8 flex-grow w-full">

            @if($errors->any())
                <div class="mb-8 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded max-w-6xl mx-auto" role="alert">
                    <ul>
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if($countries->count() > 1)
                <!-- Country Selector -->
                <div class="mb-6 bg-white rounded-lg shadow-lg p-6">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900 mb-1">Select Your Region</h3>
                            <p class="text-sm text-gray-600">Pricing will be shown in your local currency</p>
                        </div>
                        <div class="w-64">
                            <select id="country-selector" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent">
                                @foreach($countries as $c)
                                    <option value="{{ $c->code }}" @selected($c->code === $currentCountry)>{{ $c->name }} ({{ $c->currency }})</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            @endif

            @if($package)
            {{-- Large screens: plans and extras on the left, the order summary and sign-up form on the right, kept in view while scrolling.
                 Smaller screens: one column, the sign-up form after the plans and extras. --}}
            <div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_22rem] gap-8">
            <div class="min-w-0">
            <!-- Billing period: Pay Monthly [switch] Pay Yearly, with the yearly saving handwritten above, as on the website -->
            <div class="flex justify-center pt-12 pb-8">
                <div class="relative flex items-center gap-3.5 h-11">
                    <input type="hidden" name="billing_period" id="billing_period_input" value="{{ $billingPeriod }}" form="registration-form">
                    <button type="button" data-billing-choice="monthly" aria-pressed="{{ ! $yearly ? 'true' : 'false' }}" class="text-sm transition"
                            style="color: var(--yc-black); opacity: {{ ! $yearly ? '1' : '0.7' }}; font-weight: {{ ! $yearly ? '500' : '400' }};">Pay Monthly</button>
                    <button type="button" id="billing-toggle" role="switch" aria-checked="{{ $yearly ? 'true' : 'false' }}" aria-label="Pay yearly"
                            class="relative flex-none rounded-full bg-white focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2"
                            style="width: 54px; height: 30px; border: 2px solid #007ec1;">
                        <span id="toggle-circle" class="absolute rounded-full transition-transform"
                              style="top: 2px; left: 2px; width: 22px; height: 22px; background: #007ec1; transform: translateX({{ $yearly ? '24px' : '0' }});"></span>
                    </button>
                    <button type="button" data-billing-choice="yearly" aria-pressed="{{ $yearly ? 'true' : 'false' }}" class="text-sm transition"
                            style="color: var(--yc-black); opacity: {{ $yearly ? '1' : '0.7' }}; font-weight: {{ $yearly ? '500' : '400' }};">Pay Yearly</button>
                    @if($yearlyNote)
                        <span id="yearly-note" class="absolute whitespace-nowrap pointer-events-none"
                              style="left: calc(100% - 66.5px); top: -42px; font-family: 'Manrope', sans-serif; font-size: 20px; line-height: 22px; font-weight: 700; letter-spacing: -0.6px; background-image: var(--yc-title-gradient); -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; color: #007ec1; transform: rotate(-6deg);">{{ $yearlyNote }}</span>
                        <img src="{{ asset('img/arrow-hand.svg') }}" alt="" aria-hidden="true" class="absolute pointer-events-none"
                             style="left: calc(100% - 58.1px); top: -15.2px; width: 19.63px; height: 21.17px; max-width: none;">
                    @endif
                </div>
            </div>

            <!-- Plans, side by side -->
            @php $rows = $planLayout === \App\Enums\PlanLayout::Rows; @endphp
            <fieldset data-plan-layout="{{ $planLayout->value }}" class="{{ $rows ? 'flex flex-col' : 'grid grid-cols-1 md:grid-cols-'.min(3, max(1, $plans->count())) }} gap-6 mb-8">
                <legend class="sr-only">Plan</legend>
                @foreach($plans as $plan)
                    @php
                        $offer = $offers[$plan->id];
                        $previous = $loop->first ? null : $plans[$loop->index - 1];
                        $planSaving = $offer['yearly_free_months'] > 0
                            ? $offer['yearly_free_months'].' '.Str::plural('month', $offer['yearly_free_months']).' free'
                            : ($offer['yearly_saving_percent'] > 0 ? 'You save '.$offer['yearly_saving_percent'].'%' : null);
                    @endphp
                    <label data-plan-card="{{ $plan->id }}" class="relative bg-white rounded-lg shadow-lg p-6 cursor-pointer border-2 transition {{ $rows ? 'grid grid-cols-1 md:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)] gap-6' : 'flex flex-col' }}"
                           style="border-color: {{ $plan->is($package) ? '#2aabee' : 'transparent' }};">
                        <input type="radio" name="package_id" value="{{ $plan->id }}" form="registration-form" class="sr-only" @checked($plan->is($package))>

                        @if($plan->is_popular)
                            <span class="absolute -top-3 left-6 text-xs font-semibold text-white rounded-full px-3 py-1" style="background-color: #2aabee;">Most popular</span>
                        @endif

                        {{-- In rows: name, price and button on the left, what it includes on the right. --}}
                        <div class="flex flex-col">
                        <h3 class="text-xl font-bold text-gray-900">{{ $plan->name }}</h3>
                        @if($plan->description)
                            <p class="text-sm text-gray-600 mt-1">{{ $plan->description }}</p>
                        @endif

                        <div class="mt-4">
                            <span data-monthly-only{!! $yearly ? ' hidden' : '' !!}><span class="text-3xl font-bold text-gray-900">{{ $money($offer['monthly']) }}</span> <span class="text-gray-600">/month</span></span>
                            <span data-yearly-only{!! $yearly ? '' : ' hidden' !!}><span class="text-3xl font-bold text-gray-900">{{ $money($offer['yearly']) }}</span> <span class="text-gray-600">/year</span></span>
                        </div>
                        @if($planSaving)
                            <p class="text-sm font-semibold text-green-600 mt-1" data-yearly-only{!! $yearly ? '' : ' hidden' !!}>{{ $planSaving }}</p>
                        @endif
                        @if($offer['setup_fee'] > 0)
                            <p class="text-sm font-semibold mt-1" style="color: #007ec1;">+ {{ $money($offer['setup_fee']) }} one-time set-up fee</p>
                        @endif

                        <span data-plan-button class="mt-4 block text-center py-2 px-4 rounded-lg font-semibold text-sm border transition"
                              style="{{ $plan->is($package) ? 'background-color: #2aabee; border-color: #2aabee; color: #fff;' : 'border-color: #2aabee; color: #186288;' }}">
                            {{ $plan->is($package) ? 'Selected' : 'Choose '.$plan->name }}
                        </span>
                        </div>

                        @if($plan->featureList())
                            <div class="{{ $rows ? 'md:border-l md:border-gray-100 md:pl-6' : 'mt-6' }}">
                            <p class="text-base font-semibold text-gray-900 mb-3">{{ $previous ? 'Everything in '.$previous->name.', plus' : $plan->name.' includes' }}</p>
                            <ul class="space-y-3">
                                @foreach($plan->featureList() as $feature)
                                    <li class="flex items-start">
                                        <svg class="h-5 w-5 text-green-500 mr-2 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                        </svg>
                                        {{-- A leading number ("5,000 monthly users") is bold, as on the website. --}}
                                        <span class="text-gray-700 text-base">@if(preg_match('/^([\d][\d,.]*)\s+(.*)$/u', $feature, $parts))<strong class="font-semibold text-gray-900">{{ $parts[1] }}</strong> {{ $parts[2] }}@else{{ $feature }}@endif</span>
                                    </li>
                                @endforeach
                            </ul>
                            </div>
                        @endif
                    </label>
                @endforeach
            </fieldset>

                <!-- Extras and Add-ons -->
                <div class="space-y-6">
                    @php
                        // Extras are paid once; add-ons are paid with the plan every month (or year).
                        $extras = $addons->filter(fn ($addon) => $addon->isOneTime() && ! $addon->priced_on_request);
                        $planAddons = $addons->filter(fn ($addon) => ! $addon->isOneTime() && ! $addon->priced_on_request);
                        $onRequestAddons = $addons->filter(fn ($addon) => $addon->priced_on_request);
                    @endphp

                    @if($extras->isNotEmpty())
                        <div id="extras" class="bg-white rounded-lg shadow-lg p-6">
                            <h2 class="text-xl font-bold text-gray-900 mb-2">Extras</h2>
                            <p class="text-sm text-gray-600 mb-6">Anything not in your package is an extra. Paid once, with your first payment.</p>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                @foreach($extras as $addon)
                                    @include('subscriptions.partials.addon-card')
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if($planAddons->isNotEmpty() || $onRequestAddons->isNotEmpty())
                        <div id="addons" class="bg-white rounded-lg shadow-lg p-6">
                            <h2 class="text-xl font-bold text-gray-900 mb-2">Add-ons</h2>
                            <p class="text-sm text-gray-600 mb-6">Paid with your plan, every month (or once a year on a yearly plan).</p>

                            @if($planAddons->isNotEmpty())
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
                                    @foreach($planAddons as $addon)
                                        @include('subscriptions.partials.addon-card')
                                    @endforeach
                                </div>
                            @endif

                            @if($onRequestAddons->isNotEmpty())
                                <p class="text-sm text-gray-600 mb-3">Optional add-ons, priced on request:</p>
                                <div class="flex flex-wrap gap-2">
                                    @foreach($onRequestAddons as $addon)
                                        <a href="mailto:{{ config('yottocode.support_email') }}?subject={{ rawurlencode('Price for '.$addon->name) }}"
                                           title="Ask for a price"
                                           class="px-4 py-2 rounded-full border border-gray-200 text-sm font-medium text-gray-800 hover:border-gray-300">{{ $addon->name }}</a>
                                    @endforeach
                                </div>
                                <p class="text-xs text-gray-500 mt-3">Tap one to ask for a price. We add it to your plan once agreed.</p>
                            @endif
                        </div>
                    @endif
                </div>
            </div>

                <!-- Right column on large screens: Order Summary & Registration Form, sticky; scrolls inside itself when taller than the window -->
                <aside id="signup-panel" class="xl:sticky xl:top-20 xl:self-start xl:mt-12">
                    <div class="bg-white rounded-lg shadow-lg p-6 xl:max-h-[calc(100vh-6rem)] xl:overflow-y-auto">
                        <h2 class="text-xl font-bold text-gray-900 mb-6">Order Summary</h2>

                        {{-- Small type, the label shrinks and the price never wraps, so each line stays on one line. --}}
                        <div class="space-y-2.5 mb-6 text-[13px]">
                            <div class="flex justify-between gap-3">
                                <span class="min-w-0 text-gray-600" id="summary-plan">{{ $package->name }}</span>
                                <span class="shrink-0 whitespace-nowrap font-medium text-gray-900" id="summary-base">{{ $money($yearly ? $chosen['monthly'] * 12 : $chosen['monthly']) }}</span>
                            </div>

                            <div id="yearly-discount-line" class="{{ $yearly && $chosen['monthly'] * 12 > $chosen['yearly'] ? 'flex' : 'hidden' }} justify-between gap-3">
                                <span class="min-w-0 text-green-600">Yearly discount</span>
                                <span class="shrink-0 whitespace-nowrap font-medium text-green-600" id="discount-amount">-{{ $money(max(0, $chosen['monthly'] * 12 - $chosen['yearly'])) }}</span>
                            </div>

                            <div id="addons-list" class="space-y-2.5 empty:hidden"></div>
                            {{-- Paid once, with the first payment: one heading instead of "one time" on every line. --}}
                            <p id="one-time-heading" class="{{ $chosen['setup_fee'] > 0 ? 'flex' : 'hidden' }} pt-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">One time</p>
                            <div id="setup-fee-summary" class="{{ $chosen['setup_fee'] > 0 ? 'flex' : 'hidden' }} justify-between gap-3">
                                <span class="min-w-0 text-gray-600">Set-up fee</span>
                                <span class="shrink-0 whitespace-nowrap font-medium text-gray-900" id="summary-setup">{{ $money($chosen['setup_fee']) }}</span>
                            </div>
                            <div id="one-time-list" class="space-y-2.5 empty:hidden"></div>
                        </div>

                        <div class="border-t border-gray-200 pt-4 mb-4">
                            <div class="flex justify-between items-center">
                                <span class="text-lg font-bold text-gray-900">Total</span>
                                <div class="text-right">
                                    <div class="text-2xl font-bold text-gray-900">
                                        <span id="total-amount">{{ $money(($yearly ? $chosen['yearly'] : $chosen['monthly']) + $chosen['setup_fee']) }}</span>
                                    </div>
                                </div>
                            </div>
                            <p class="text-xs text-gray-500 mt-3">Prices before VAT. After your first 12 months, cancel with 30 days notice.</p>
                        </div>

                        <h2 class="text-lg font-bold text-gray-900 mb-4 border-t pt-6">Your Details</h2>

                        <form action="{{ route('subscriptions.subscribe') }}" method="POST" id="registration-form">
                            @csrf
                            <div id="selected-addons-inputs">
                                @foreach($selectedAddons as $addonId => $quantity)
                                    <input type="hidden" name="selected_addons[{{ $addonId }}]" value="{{ $quantity }}">
                                @endforeach
                            </div>
                            <input type="hidden" name="pricing_country" id="pricing_country_input" value="{{ $currentCountry }}">

                            <div class="space-y-4">
                                <div>
                                    <label for="full_name" class="block text-sm font-medium text-gray-700 mb-2">Full Name *</label>
                                    <input type="text" id="full_name" name="full_name" required autocomplete="name"
                                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent"
                                        value="{{ old('full_name') }}">
                                </div>

                                <div>
                                    <label for="email" class="block text-sm font-medium text-gray-700 mb-2">Email *</label>
                                    <input type="email" id="email" name="email" required autocomplete="email"
                                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent"
                                        value="{{ old('email') }}">
                                </div>

                                <div>
                                    <label for="phone" class="block text-sm font-medium text-gray-700 mb-2">Phone Number *</label>
                                    <div class="flex gap-2">
                                        <select name="country_code" required aria-label="Country code"
                                            class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent"
                                            style="width: 120px;">
                                            @foreach(['+971' => '🇦🇪 +971', '+966' => '🇸🇦 +966', '+974' => '🇶🇦 +974', '+965' => '🇰🇼 +965', '+1' => '🇺🇸 +1', '+44' => '🇬🇧 +44', '+961' => '🇱🇧 +961', '+20' => '🇪🇬 +20', '+962' => '🇯🇴 +962'] as $code => $codeLabel)
                                                <option value="{{ $code }}" @selected(old('country_code', '+971') === $code)>{{ $codeLabel }}</option>
                                            @endforeach
                                        </select>
                                        <input type="tel" id="phone" name="phone" required autocomplete="tel-national"
                                            class="flex-1 min-w-0 px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent"
                                            placeholder="501234567"
                                            value="{{ old('phone') }}">
                                    </div>
                                </div>

                                <div>
                                    <label for="company_name" class="block text-sm font-medium text-gray-700 mb-2">Company Name *</label>
                                    <input type="text" id="company_name" name="company_name" required autocomplete="organization"
                                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent"
                                        value="{{ old('company_name') }}">
                                </div>

                                <div>
                                    <label for="website" class="block text-sm font-medium text-gray-700 mb-2">Website (Optional)</label>
                                    <input type="text" id="website" name="website" autocomplete="url"
                                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent"
                                        placeholder="example.com or https://example.com"
                                        value="{{ old('website') }}">
                                    <p class="text-xs text-gray-500 mt-1">You can enter with or without https://</p>
                                </div>

                                <div>
                                    <label for="password" class="block text-sm font-medium text-gray-700 mb-2">Password *</label>
                                    <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password"
                                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent">
                                    <p class="text-xs text-gray-500 mt-1">Minimum 8 characters</p>
                                </div>

                                <div class="pt-4">
                                    <button type="submit" class="yc-btn w-full py-3 px-4 transition font-semibold text-lg">
                                        Complete Registration
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </aside>
            </div>
            @else
                <div class="bg-white rounded-lg shadow-lg p-6 text-center">
                    <p class="text-gray-700">Our plans aren't available in this region yet. Please choose another region or contact us.</p>
                </div>
            @endif
        </div>
    </div>

    <footer class="bg-white text-gray-800 py-4 mt-16 border-t border-gray-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col md:flex-row justify-between items-center space-y-2 md:space-y-0 text-sm">
                <div class="text-center md:text-left">
                    <p class="text-gray-600">&copy; {{ date('Y') }} Powered by <a href="https://yottocode.com" target="_blank" class="yc-link">YottoCode</a></p>
                </div>
                <div class="flex items-center space-x-2 text-gray-600">
                    <svg class="h-4 w-4 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                    </svg>
                    <span class="text-xs">Secure payments powered by Stripe</span>
                    <img src="{{ asset('img/stripe.png') }}" alt="Stripe" class="h-5 w-auto">
                </div>
            </div>
        </div>
    </footer>

    <!-- Addon Details Modal -->
    <div id="addonModal" class="fixed inset-0 bg-black bg-opacity-50 items-center justify-center z-50" style="display: none;" onclick="closeAddonModal(event)">
        <div class="bg-white rounded-lg max-w-2xl w-full mx-4 max-h-[90vh] overflow-y-auto" onclick="event.stopPropagation()">
            <div class="p-6">
                <div class="flex justify-end mb-4">
                    <button type="button" onclick="closeAddonModal()" class="text-gray-400 hover:text-gray-600" aria-label="Close">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
                <div id="modalAddonContent" class="space-y-4"></div>
            </div>
        </div>
    </div>

    <script>
        // Back: return to the previous page when there is one, else go to the website.
        document.getElementById('back-link').addEventListener('click', (event) => {
            if (document.referrer && window.history.length > 1) {
                event.preventDefault();
                window.history.back();
            }
        });

        const currencyLabel = @js($currencyLabel);
        const maxHours = {{ \App\Models\Addon::MAX_HOURS }};
        // plan id => its prices in this country
        const plans = @js($plans->mapWithKeys(fn ($plan) => [$plan->id => [
            'name' => $plan->name,
            'monthly' => $offers[$plan->id]['monthly'],
            'yearly' => $offers[$plan->id]['yearly'],
            'setupFee' => $offers[$plan->id]['setup_fee'],
            'savingPercent' => $offers[$plan->id]['yearly_saving_percent'],
            'freeMonths' => $offers[$plan->id]['yearly_free_months'],
        ]]));
        // add-on id => its prices in this country (one-time extras: the price of one, or of one hour)
        const addonPricing = @js($addons->reject(fn ($addon) => $addon->priced_on_request)->mapWithKeys(fn ($addon) => [$addon->id => [
            'name' => $addon->name,
            'monthly' => (float) ($addonPricing[$addon->id]['price'] ?? 0),
            'yearly' => (float) ($addonYearlyPricing[$addon->id]['price'] ?? 0),
            'oneTime' => $addon->isOneTime(),
            'hourly' => $addon->isHourly(),
        ]]));
        const addonDetails = @js($addons->mapWithKeys(fn ($addon) => [$addon->id => [
            'name' => $addon->name,
            'description' => $addon->description,
            'image' => \App\Support\StoredImage::url($addon->image),
            'video' => $addon->video,
        ]]));
        // addon id => quantity (hours for an hourly extra, else 1)
        const selectedAddons = new Map(Object.entries(@js((object) $selectedAddons)).map(([id, quantity]) => [Number(id), quantity]));

        function money(amount) {
            const whole = Math.round(amount * 100) % 100 === 0;
            return currencyLabel + ' ' + new Intl.NumberFormat('en-US', {
                minimumFractionDigits: whole ? 0 : 2,
                maximumFractionDigits: whole ? 0 : 2,
            }).format(amount);
        }

        function chosenPlanId() {
            return document.querySelector('input[name="package_id"]:checked')?.value;
        }

        function isYearly() {
            return document.getElementById('billing_period_input')?.value === 'yearly';
        }

        function setSwitch(button, on) {
            button.style.backgroundColor = on ? '#2aabee' : '#e5e7eb';
            button.querySelector('span').style.transform = on ? 'translateX(1.25rem)' : 'translateX(0.25rem)';
        }

        function show(id, shown) {
            const element = document.getElementById(id);
            element.classList.toggle('flex', shown);
            element.classList.toggle('hidden', !shown);
        }

        function wholeHours(value) {
            return Math.min(maxHours, Math.max(1, Math.round(Number(value)) || 1));
        }

        function summaryLine(label, amount) {
            const line = document.createElement('div');
            line.className = 'flex justify-between gap-3';
            line.innerHTML = '<span class="min-w-0 text-gray-600"></span><span class="shrink-0 whitespace-nowrap font-medium text-gray-900"></span>';
            line.children[0].textContent = label;
            line.children[1].textContent = money(amount);
            return line;
        }

        function updatePricing() {
            const planId = chosenPlanId();
            const plan = plans[planId];
            if (!plan) return;

            const yearly = isYearly();
            const toggle = document.getElementById('billing-toggle');
            document.getElementById('toggle-circle').style.transform = yearly ? 'translateX(24px)' : 'translateX(0)';
            toggle.setAttribute('aria-checked', yearly ? 'true' : 'false');
            // The chosen period's label is full strength and a little bolder, the other faded.
            document.querySelectorAll('[data-billing-choice]').forEach((label) => {
                const chosen = (label.dataset.billingChoice === 'yearly') === yearly;
                label.style.opacity = chosen ? '1' : '0.7';
                label.style.fontWeight = chosen ? '500' : '400';
                label.setAttribute('aria-pressed', chosen ? 'true' : 'false');
            });
            document.querySelectorAll('[data-monthly-only]').forEach((element) => element.hidden = yearly);
            document.querySelectorAll('[data-yearly-only]').forEach((element) => element.hidden = !yearly);

            // The chosen plan's card is outlined and its button reads Selected.
            document.querySelectorAll('[data-plan-card]').forEach((card) => {
                const chosen = card.dataset.planCard === String(planId);
                const button = card.querySelector('[data-plan-button]');
                card.style.borderColor = chosen ? '#2aabee' : 'transparent';
                button.style.backgroundColor = chosen ? '#2aabee' : '';
                button.style.color = chosen ? '#fff' : '#186288';
                button.textContent = chosen ? 'Selected' : 'Choose ' + plans[card.dataset.planCard].name;
            });

            const planPrice = yearly ? plan.yearly : plan.monthly;
            const fullYear = plan.monthly * 12;
            document.getElementById('summary-plan').textContent = plan.name;
            document.getElementById('summary-base').textContent = money(yearly ? fullYear : plan.monthly);
            document.getElementById('discount-amount').textContent = '-' + money(Math.max(0, fullYear - plan.yearly));
            show('yearly-discount-line', yearly && fullYear > plan.yearly);

            document.getElementById('summary-setup').textContent = money(plan.setupFee);
            show('setup-fee-summary', plan.setupFee > 0);


            // Recurring add-ons are paid with the plan every period; one-time extras today only.
            let recurring = planPrice;
            let oneTime = plan.setupFee;
            const addonsList = document.getElementById('addons-list');
            const oneTimeList = document.getElementById('one-time-list');
            addonsList.replaceChildren();
            oneTimeList.replaceChildren();

            selectedAddons.forEach((quantity, addonId) => {
                const addon = addonPricing[addonId];
                if (!addon) return;

                if (addon.oneTime) {
                    const amount = addon.monthly * quantity;
                    oneTime += amount;
                    const label = addon.hourly ? `${addon.name} · ${quantity} h` : addon.name;
                    oneTimeList.append(summaryLine(label, amount));
                } else {
                    const amount = yearly ? addon.yearly : addon.monthly;
                    recurring += amount;
                    addonsList.append(summaryLine(addon.name, amount));
                }
            });

            show('one-time-heading', oneTime > 0);

            // One total: the plan, add-ons, set-up fee and extras, everything paid today.
            document.getElementById('total-amount').textContent = money(recurring + oneTime);
        }

        function updateSelectedAddonsInput() {
            const inputs = document.getElementById('selected-addons-inputs');
            inputs.replaceChildren();

            selectedAddons.forEach((quantity, addonId) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'selected_addons[' + addonId + ']';
                input.value = quantity;
                inputs.append(input);
            });
        }

        document.querySelectorAll('input[name="package_id"]').forEach((input) => input.addEventListener('change', updatePricing));

        document.getElementById('billing-toggle')?.addEventListener('click', () => {
            document.getElementById('billing_period_input').value = isYearly() ? 'monthly' : 'yearly';
            updatePricing();
        });

        // "Pay Monthly" and "Pay Yearly" choose that period.
        document.querySelectorAll('[data-billing-choice]').forEach((label) => {
            label.addEventListener('click', () => {
                document.getElementById('billing_period_input').value = label.dataset.billingChoice;
                updatePricing();
            });
        });

        document.querySelectorAll('button[data-addon-id]').forEach((toggle) => {
            toggle.addEventListener('click', () => {
                const addonId = Number(toggle.dataset.addonId);
                const hours = document.getElementById('addon-hours-' + addonId);
                const hoursInput = document.getElementById('addon-hours-input-' + addonId);
                const adding = !selectedAddons.has(addonId);

                if (adding) {
                    selectedAddons.set(addonId, hoursInput ? wholeHours(hoursInput.value) : 1);
                } else {
                    selectedAddons.delete(addonId);
                }
                toggle.setAttribute('aria-pressed', adding ? 'true' : 'false');
                setSwitch(toggle, adding);
                if (hours) {
                    hours.classList.toggle('flex', adding);
                    hours.classList.toggle('hidden', !adding);
                }

                updatePricing();
                updateSelectedAddonsInput();
            });
        });

        document.querySelectorAll('input[data-addon-hours]').forEach((input) => {
            input.addEventListener('input', () => {
                const addonId = Number(input.dataset.addonHours);
                if (selectedAddons.has(addonId)) {
                    selectedAddons.set(addonId, wholeHours(input.value));
                    updatePricing();
                    updateSelectedAddonsInput();
                }
            });
        });

        updatePricing();

        // Addon details modal
        function openAddonModal(addonId) {
            const addon = addonDetails[addonId];
            if (!addon) return;

            const content = document.getElementById('modalAddonContent');
            content.replaceChildren();

            if (addon.image) {
                const image = document.createElement('img');
                image.src = addon.image;
                image.alt = addon.name;
                image.className = 'w-full rounded-lg';
                content.append(image);
            }

            if (addon.video) {
                const frame = document.createElement('iframe');
                frame.src = getEmbedUrl(addon.video);
                frame.className = 'w-full aspect-video rounded-lg';
                frame.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture';
                frame.allowFullscreen = true;
                content.append(frame);
            }

            if (addon.description) {
                const text = document.createElement('div');
                text.className = 'text-gray-700 whitespace-pre-line';
                text.textContent = addon.description;
                content.append(text);
            }

            document.getElementById('addonModal').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function closeAddonModal(event) {
            if (event && event.target !== event.currentTarget) return;
            document.getElementById('addonModal').style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        function getEmbedUrl(url) {
            if (url.includes('youtube.com') || url.includes('youtu.be')) {
                const videoId = url.match(/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/ ]{11})/i);
                if (videoId) {
                    return `https://www.youtube.com/embed/${videoId[1]}`;
                }
            }
            if (url.includes('vimeo.com')) {
                const videoId = url.match(/vimeo\.com\/(\d+)/);
                if (videoId) {
                    return `https://player.vimeo.com/video/${videoId[1]}`;
                }
            }
            return url;
        }

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeAddonModal();
            }
        });

        // Region: prices are reloaded for the chosen country.
        document.getElementById('country-selector')?.addEventListener('change', (event) => {
            document.getElementById('pricing_country_input').value = event.target.value;
            fetch(@js(route('subscriptions.set-country')), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': @js(csrf_token()),
                },
                body: JSON.stringify({ country: event.target.value }),
            })
                .then((response) => response.json())
                .then((data) => {
                    if (data.success) {
                        window.location.reload();
                    }
                })
                .catch((error) => console.error('Error updating country:', error));
        });
    </script>
</body>
</html>
