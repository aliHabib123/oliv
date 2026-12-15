@php
    use App\Services\CountryPricingService;

    $money = fn ($amount) => $currencyLabel.' '.CountryPricingService::displayAmount($amount);
    $chosen = $package ? $offers[$package->id] : null;
    $yearly = $billingPeriod === 'yearly';
    // The chosen plan's yearly saving: whole months free, else a percentage (the script keeps it current).
    $saving = $chosen && $chosen['yearly_free_months'] > 0
        ? $chosen['yearly_free_months'].' '.Str::plural('month', $chosen['yearly_free_months']).' free'
        : 'save '.($chosen['yearly_saving_percent'] ?? 0).'%';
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
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8">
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
            @if($yearlyNote)
                <!-- Promotional Banner -->
                <div class="mb-6 p-3 bg-gradient-to-r from-green-50 to-emerald-50 border border-green-200 rounded-lg">
                    <div class="flex items-center justify-center space-x-2">
                        <span class="text-lg">💰</span>
                        <p class="text-sm text-green-700 font-semibold">Pay yearly: {{ $yearlyNote }}!</p>
                    </div>
                </div>
            @endif

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Left Column: Plan, Billing & Add-ons -->
                <div class="lg:col-span-2 space-y-6">
                    @if($plans->count() > 1)
                        <div class="bg-white rounded-lg shadow-lg p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                            <h2 class="text-xl font-bold text-gray-900">Plan</h2>
                            <select id="plan-selector" name="package_id" form="registration-form" class="w-full sm:w-64 px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent">
                                @foreach($plans as $plan)
                                    <option value="{{ $plan->id }}" @selected($plan->is($package))>{{ $plan->name }}{{ $plan->is_popular ? ' (Most popular)' : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                    @else
                        <input type="hidden" name="package_id" value="{{ $package->id }}" form="registration-form">
                    @endif

                    <!-- Billing Period Card -->
                    <div class="bg-white rounded-lg shadow-lg p-6">
                        <div class="flex justify-between items-center mb-4">
                            <h2 class="text-xl font-bold text-gray-900">Your <span id="period-label">{{ $yearly ? 'Yearly' : 'Monthly' }}</span> Plan</h2>
                            <div class="flex items-center space-x-3">
                                <span class="text-sm text-gray-600">Switch to year</span>
                                <input type="hidden" name="billing_period" id="billing_period_input" value="{{ $billingPeriod }}" form="registration-form">
                                <button type="button" id="billing-toggle" role="switch" aria-checked="{{ $yearly ? 'true' : 'false' }}" aria-label="Pay yearly"
                                        class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none"
                                        style="background-color: {{ $yearly ? '#2aabee' : '#e5e7eb' }};">
                                    <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform" id="toggle-circle"
                                          style="transform: translateX({{ $yearly ? '1.25rem' : '0.25rem' }});"></span>
                                </button>
                            </div>
                        </div>

                        <p class="text-sm text-gray-600 mb-4">No commissions on sales. No hidden fees. One simple 12 month term.</p>
                        <div class="mb-2">
                            <span class="text-3xl font-bold text-gray-900" id="base-price">{{ $money($yearly ? $chosen['yearly'] : $chosen['monthly']) }}</span>
                            <span class="text-lg text-gray-600" id="period-text">{{ $yearly ? '/year' : '/month' }}</span>
                        </div>
                        <p class="text-sm text-gray-700 mb-4" id="setup-fee-line"{!! $chosen['setup_fee'] > 0 ? '' : ' hidden' !!}>
                            Plus one-time set-up fee: <span class="font-semibold" id="setup-fee">{{ $money($chosen['setup_fee']) }}</span>
                        </p>

                        @foreach($plans as $plan)
                            @php $previous = $loop->first ? null : $plans[$loop->index - 1]; @endphp
                            <div data-plan-details="{{ $plan->id }}"{!! $plan->is($package) ? '' : ' hidden' !!}>
                                @if($plan->description)
                                    <p class="text-sm text-gray-600 mb-4">{{ $plan->description }}</p>
                                @endif
                                @if($plan->featureList())
                                    <p class="text-sm font-semibold text-gray-900 mb-3">{{ $previous ? 'Everything in '.$previous->name.', plus' : $plan->name.' includes' }}</p>
                                    <ul class="space-y-3">
                                        @foreach($plan->featureList() as $feature)
                                            <li class="flex items-start">
                                                <svg class="h-5 w-5 text-green-500 mr-2 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                                </svg>
                                                <span class="text-gray-700 text-sm">{{ $feature }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @endforeach

                        <div id="savings-banner" class="mt-4 p-3 bg-green-50 border border-green-200 rounded-lg"{!! $chosen['yearly_saving_percent'] > 0 ? '' : ' hidden' !!}>
                            <p class="text-sm text-green-700 font-semibold" id="savings-text">{{ $yearly ? "🎉 You're paying yearly: ".$saving.'!' : '💰 Switch to yearly billing: '.$saving.'!' }}</p>
                        </div>
                    </div>

                    <!-- Add-ons Card -->
                    @if($addons->isNotEmpty())
                        <div class="bg-white rounded-lg shadow-lg p-6">
                            <h2 class="text-xl font-bold text-gray-900 mb-2">Choose your Add-ons</h2>
                            <p class="text-sm text-gray-600 mb-6">Anything not in your package is an extra. We agree the price before work starts.</p>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                @foreach($addons as $addon)
                                    @php
                                        $addonPrice = $addonPricing[$addon->id]['price'] ?? 0;
                                        $chosenAddon = isset($selectedAddons[$addon->id]);
                                    @endphp
                                    <div class="border border-gray-200 rounded-lg p-4 hover:border-gray-300 transition relative">
                                        <div class="flex justify-between items-start mb-3">
                                            <div class="flex-1">
                                                <h3 class="font-semibold text-gray-900 mb-1">{{ $addon->name }}</h3>
                                                @if($addon->subtitle ?? $addon->description)
                                                    <p class="text-sm text-gray-600 mb-2">{{ $addon->subtitle ?? $addon->description }}</p>
                                                @endif
                                                @if($addon->priced_on_request)
                                                    <a href="mailto:{{ config('yottocode.support_email') }}?subject={{ rawurlencode('Price for '.$addon->name) }}"
                                                       class="text-sm font-medium" style="color: #186288;">Ask for a price</a>
                                                @elseif($addon->isOneTime())
                                                    <p class="text-sm font-medium text-gray-900">{{ $money($addonPrice) }} {{ $addon->isHourly() ? 'per hour' : 'one time' }}</p>
                                                @else
                                                    <p class="text-sm font-medium text-gray-900">
                                                        <span data-monthly-only{!! $yearly ? ' hidden' : '' !!}>{{ $money($addonPrice) }}/month</span>
                                                        <span data-yearly-only{!! $yearly ? '' : ' hidden' !!}>{{ $money($addonYearlyPricing[$addon->id]['price'] ?? 0) }}/year</span>
                                                    </p>
                                                @endif
                                            </div>
                                            @unless($addon->priced_on_request)
                                                <button type="button" id="addon-toggle-{{ $addon->id }}" data-addon-id="{{ $addon->id }}" aria-pressed="{{ $chosenAddon ? 'true' : 'false' }}" aria-label="Add {{ $addon->name }}"
                                                        class="addon-toggle relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none ml-4 flex-shrink-0"
                                                        style="background-color: {{ $chosenAddon ? '#2aabee' : '#e5e7eb' }};">
                                                    <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform"
                                                          style="transform: translateX({{ $chosenAddon ? '1.25rem' : '0.25rem' }});"></span>
                                                </button>
                                            @endunless
                                        </div>
                                        @if($addon->isHourly() && ! $addon->priced_on_request)
                                            <div id="addon-hours-{{ $addon->id }}" class="{{ $chosenAddon ? 'flex' : 'hidden' }} items-center gap-2 mb-3 text-sm">
                                                <label for="addon-hours-input-{{ $addon->id }}" class="text-gray-600">Hours</label>
                                                <input type="number" id="addon-hours-input-{{ $addon->id }}" min="1" max="{{ \App\Models\Addon::MAX_HOURS }}" step="1"
                                                       value="{{ $selectedAddons[$addon->id] ?? 1 }}" inputmode="numeric" data-addon-hours="{{ $addon->id }}"
                                                       class="w-20 px-2 py-1 border border-gray-300 rounded">
                                            </div>
                                        @endif
                                        @if($addon->description || $addon->image || $addon->video)
                                            <div class="text-right">
                                                <button type="button" onclick="openAddonModal({{ $addon->id }})" class="text-xs font-medium" style="color: #186288;">
                                                    More<span class="sr-only"> about {{ $addon->name }}</span> →
                                                </button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                <!-- Right Column: Order Summary & Registration Form -->
                <div class="lg:col-span-1">
                    <div class="bg-white rounded-lg shadow-lg p-6 sticky top-24">
                        <h2 class="text-xl font-bold text-gray-900 mb-6">Order Summary</h2>

                        <div class="space-y-3 mb-6">
                            <div class="flex justify-between text-sm">
                                <span class="text-gray-600" id="summary-plan">{{ $package->name }}</span>
                                <span class="font-medium text-gray-900" id="summary-base">{{ $money($yearly ? $chosen['monthly'] * 12 : $chosen['monthly']) }}</span>
                            </div>

                            <div id="yearly-discount-line" class="{{ $yearly && $chosen['monthly'] * 12 > $chosen['yearly'] ? 'flex' : 'hidden' }} justify-between text-sm">
                                <span class="text-green-600">Yearly discount</span>
                                <span class="font-medium text-green-600" id="discount-amount">-{{ $money(max(0, $chosen['monthly'] * 12 - $chosen['yearly'])) }}</span>
                            </div>

                            <div id="addons-list" class="space-y-2"></div>
                        </div>

                        <div id="one-time-list" class="space-y-2 mb-6"></div>

                        <div id="setup-fee-summary" class="{{ $chosen['setup_fee'] > 0 ? 'flex' : 'hidden' }} justify-between text-sm mb-6">
                            <span class="text-gray-600">One-time set-up fee</span>
                            <span class="font-medium text-gray-900" id="summary-setup">{{ $money($chosen['setup_fee']) }}</span>
                        </div>

                        <div class="border-t border-gray-200 pt-4 mb-4">
                            <div class="flex justify-between items-center">
                                <span class="text-lg font-bold text-gray-900">Total</span>
                                <div class="text-right">
                                    <div class="text-2xl font-bold text-gray-900">
                                        <span id="total-amount">{{ $money($yearly ? $chosen['yearly'] : $chosen['monthly']) }}</span><span class="text-base text-gray-600" id="billing-period">{{ $yearly ? '/year' : '/month' }}</span>
                                    </div>
                                </div>
                            </div>
                            <div id="due-today-line" class="{{ $chosen['setup_fee'] > 0 ? 'flex' : 'hidden' }} justify-between items-center mt-2 text-sm">
                                <span class="text-gray-600">Due today (incl. one-time charges)</span>
                                <span class="font-semibold text-gray-900" id="due-today">{{ $money(($yearly ? $chosen['yearly'] : $chosen['monthly']) + $chosen['setup_fee']) }}</span>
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
                </div>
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
            return document.querySelector('[name="package_id"]')?.value;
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
            line.className = 'flex justify-between text-sm';
            line.innerHTML = '<span class="text-gray-600"></span><span class="font-medium text-gray-900"></span>';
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
            setSwitch(toggle, yearly);
            toggle.setAttribute('aria-checked', yearly ? 'true' : 'false');
            document.getElementById('period-label').textContent = yearly ? 'Yearly' : 'Monthly';
            document.getElementById('period-text').textContent = yearly ? '/year' : '/month';
            document.getElementById('billing-period').textContent = yearly ? '/year' : '/month';
            document.querySelectorAll('[data-monthly-only]').forEach((element) => element.hidden = yearly);
            document.querySelectorAll('[data-yearly-only]').forEach((element) => element.hidden = !yearly);

            // The chosen plan's description and features.
            document.querySelectorAll('[data-plan-details]').forEach((element) => element.hidden = element.dataset.planDetails !== String(planId));

            const planPrice = yearly ? plan.yearly : plan.monthly;
            const fullYear = plan.monthly * 12;
            document.getElementById('base-price').textContent = money(planPrice);
            document.getElementById('summary-plan').textContent = plan.name;
            document.getElementById('summary-base').textContent = money(yearly ? fullYear : plan.monthly);
            document.getElementById('discount-amount').textContent = '-' + money(Math.max(0, fullYear - plan.yearly));
            show('yearly-discount-line', yearly && fullYear > plan.yearly);

            document.getElementById('setup-fee').textContent = money(plan.setupFee);
            document.getElementById('setup-fee-line').hidden = plan.setupFee <= 0;
            document.getElementById('summary-setup').textContent = money(plan.setupFee);
            show('setup-fee-summary', plan.setupFee > 0);

            const saving = plan.freeMonths > 0
                ? `${plan.freeMonths} ${plan.freeMonths === 1 ? 'month' : 'months'} free`
                : `save ${plan.savingPercent}%`;
            document.getElementById('savings-text').textContent = yearly
                ? `🎉 You're paying yearly: ${saving}!`
                : `💰 Switch to yearly billing: ${saving}!`;
            document.getElementById('savings-banner').hidden = plan.savingPercent <= 0;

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
                    const label = addon.hourly ? `${addon.name} (${quantity} ${quantity === 1 ? 'hour' : 'hours'}), one time` : `${addon.name}, one time`;
                    oneTimeList.append(summaryLine(label, amount));
                } else {
                    const amount = yearly ? addon.yearly : addon.monthly;
                    recurring += amount;
                    addonsList.append(summaryLine(addon.name, amount));
                }
            });

            document.getElementById('total-amount').textContent = money(recurring);
            document.getElementById('due-today').textContent = money(recurring + oneTime);
            show('due-today-line', oneTime > 0);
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

        document.getElementById('plan-selector')?.addEventListener('change', updatePricing);

        document.getElementById('billing-toggle')?.addEventListener('click', () => {
            document.getElementById('billing_period_input').value = isYearly() ? 'monthly' : 'yearly';
            updatePricing();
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
