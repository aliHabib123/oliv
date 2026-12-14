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
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8 mx-auto">
        </div>
    </header>

    <div class="flex-1 px-4 sm:px-6 lg:px-8" style="padding-top: 5rem; display: flex; flex-direction: column;">
        <div class="max-w-7xl mx-auto pt-8 flex-grow">

            @if($errors->any())
                <div class="mb-8 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded max-w-6xl mx-auto">
                    <ul>
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @php
                $monthlyPrice = $packagePricing['price'] ?? 0;
                $yearlyPrice = $yearlyPricing['price'] ?? 0;
                $setupFee = $packagePricing['setup_fee'] ?? 0;
            @endphp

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
                                <option value="{{ $c->code }}" {{ $c->code === $currentCountry ? 'selected' : '' }}>
                                    {{ $c->name }} ({{ $c->symbol }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>

            @if($yearlySaving > 0)
            <!-- Promotional Banner -->
            <div class="mb-6 p-3 bg-gradient-to-r from-green-50 to-emerald-50 border border-green-200 rounded-lg">
                <div class="flex items-center justify-center space-x-2">
                    <span class="text-lg">💰</span>
                    <p class="text-sm text-green-700 font-semibold">Save {{ $yearlySaving }}% when you switch to yearly billing!</p>
                </div>
            </div>
            @endif

            @if($package)
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Left Column: Billing & Add-ons -->
                <div class="lg:col-span-2 space-y-6">
                        @if($plans->count() > 1)
                            <div class="bg-white rounded-lg shadow-lg p-6 flex items-center justify-between">
                                <h2 class="text-xl font-bold text-gray-900">Plan</h2>
                                <select id="plan-selector" class="w-64 px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#2aabee] focus:border-transparent">
                                    @foreach($plans as $plan)
                                        <option value="{{ $plan->id }}" {{ $plan->is($package) ? 'selected' : '' }}>{{ $plan->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif

                        <!-- Billing Period Card -->
                        <div class="bg-white rounded-lg shadow-lg p-6">
                            <div class="flex justify-between items-center mb-4">
                                <h2 class="text-xl font-bold text-gray-900">Your <span id="period-label">Monthly</span> Plan</h2>
                                <div class="flex items-center space-x-3">
                                    <span class="text-sm text-gray-600">Switch to year</span>
                                    <button type="button" id="billing-toggle" onclick="toggleBilling()" class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none" style="background-color: #e5e7eb;">
                                        <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform translate-x-1" id="toggle-circle"></span>
                                    </button>
                                </div>
                            </div>

                            <p class="text-sm text-gray-600 mb-4">No commissions on sales. No hidden fees. One simple 12 month term.</p>
                            <div class="mb-2">
                                <span class="text-3xl font-bold text-gray-900" id="base-price">{{ $currencySymbol }} {{ number_format($monthlyPrice, 0) }}</span>
                                <span class="text-lg text-gray-600" id="period-text">/month</span>
                            </div>
                            <p class="text-sm text-gray-600 mb-2">{{ $package->description }}</p>
                            @if($setupFee > 0)
                                <p class="text-sm text-gray-700 mb-4">Plus one-time set-up fee: <span class="font-semibold">{{ $currencySymbol }} {{ number_format($setupFee, 0) }}</span></p>
                            @endif

                            @if($package->features)
                                <ul class="space-y-3">
                                    @foreach($package->features as $feature => $description)
                                        <li class="flex items-start">
                                            <svg class="h-5 w-5 text-green-500 mr-2 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                            </svg>
                                            <span class="text-gray-700 text-sm">{{ $feature }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            <div id="savings-banner" class="mt-4 p-3 bg-green-50 border border-green-200 rounded-lg {{ $yearlySaving > 0 ? '' : 'hidden' }}">
                                <p class="text-sm text-green-700 font-semibold" id="savings-text">💰 Save {{ $yearlySaving }}% when you switch to yearly billing!</p>
                            </div>
                        </div>

                        <!-- Add-ons Card -->
                        <div class="bg-white rounded-lg shadow-lg p-6">
                            <h2 class="text-xl font-bold text-gray-900 mb-6">Choose your Add-ons</h2>

                            @if($addons->count() > 0)
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    @foreach($addons as $addon)
                                        @php
                                            $addonPrice = $addonPricing[$addon->id]['price'] ?? null;
                                        @endphp
                                        <div class="border border-gray-200 rounded-lg p-4 hover:border-gray-300 transition relative">
                                            <div class="flex justify-between items-start mb-3">
                                                <div class="flex-1">
                                                    <h3 class="font-semibold text-gray-900 mb-1">{{ $addon->name }}</h3>
                                                    <p class="text-sm text-gray-600 mb-2">{{ $addon->subtitle ?? $addon->description }}</p>
                                                    @if($addon->priced_on_request)
                                                        <a href="mailto:{{ config('yottocode.support_email') }}?subject={{ rawurlencode('Price for '.$addon->name) }}"
                                                           class="text-sm font-medium" style="color: #186288;">Ask for a price</a>
                                                    @elseif($addon->isOneTime())
                                                        <p class="text-sm font-medium text-gray-900">{{ $currencySymbol }} {{ number_format($addonPrice, 2) }} {{ $addon->isHourly() ? 'per hour' : 'once' }}</p>
                                                    @else
                                                        <p class="text-sm font-medium text-gray-900">{{ $currencySymbol }} {{ number_format($addonPrice, 2) }}/month</p>
                                                    @endif
                                                </div>
                                                @unless($addon->priced_on_request)
                                                    <button type="button" onclick="toggleAddon({{ $addon->id }})"
                                                            id="addon-toggle-{{ $addon->id }}"
                                                            class="addon-toggle relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none ml-4"
                                                            style="background-color: #e5e7eb;"
                                                            data-addon-id="{{ $addon->id }}">
                                                        <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform translate-x-1"></span>
                                                    </button>
                                                @endunless
                                            </div>
                                            @if($addon->isHourly() && ! $addon->priced_on_request)
                                                <div id="addon-hours-{{ $addon->id }}" class="hidden items-center gap-2 mb-3 text-sm">
                                                    <label for="addon-hours-input-{{ $addon->id }}" class="text-gray-600">Hours</label>
                                                    <input type="number" id="addon-hours-input-{{ $addon->id }}" min="1" max="{{ \App\Models\Addon::MAX_HOURS }}" step="1" value="1"
                                                           oninput="setAddonHours({{ $addon->id }}, this.value)"
                                                           class="w-20 px-2 py-1 border border-gray-300 rounded">
                                                </div>
                                            @endif
                                            @if($addon->description || $addon->image || $addon->video)
                                                <div class="text-right">
                                                    <button type="button" onclick="openAddonModal({{ $addon->id }})" class="text-xs font-medium" style="color: #186288;">
                                                        More →
                                                    </button>
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <p class="text-gray-500 text-center py-8">No add-ons available at this time.</p>
                            @endif
                        </div>
                </div>

                <!-- Right Column: Registration Form & Order Summary -->
                <div class="lg:col-span-1">
                    <div class="bg-white rounded-lg shadow-lg p-6 sticky top-24">
                        <h2 class="text-xl font-bold text-gray-900 mb-6">Order Summary</h2>

                        <div class="space-y-3 mb-6">
                            <div class="flex justify-between text-sm">
                                <span class="text-gray-600">{{ $package->name }}</span>
                                <span class="font-medium text-gray-900" id="summary-base">{{ $currencySymbol }} {{ number_format($monthlyPrice, 0) }}</span>
                            </div>

                            <div id="yearly-discount-line" class="hidden justify-between text-sm">
                                <span class="text-green-600">Yearly discount ({{ $yearlySaving }}%)</span>
                                <span class="font-medium text-green-600" id="discount-amount">-{{ $currencySymbol }} 0</span>
                            </div>

                            <div id="addons-list" class="space-y-2">
                                <!-- Addons will be added here dynamically -->
                            </div>
                        </div>

                        <div id="one-time-list" class="space-y-2 mb-6">
                            <!-- One-time extras will be added here dynamically -->
                        </div>

                        @if($setupFee > 0)
                            <div class="flex justify-between text-sm mb-6">
                                <span class="text-gray-600">One-time set-up fee</span>
                                <span class="font-medium text-gray-900">{{ $currencySymbol }} {{ number_format($setupFee, 0) }}</span>
                            </div>
                        @endif

                        <div class="border-t border-gray-200 pt-4 mb-4">
                            <div class="flex justify-between items-center">
                                <span class="text-lg font-bold text-gray-900">Total</span>
                                <div class="text-right">
                                    <div class="text-2xl font-bold text-gray-900">
                                        <span id="total-amount">{{ $currencySymbol }} {{ number_format($monthlyPrice, 0) }}</span><span class="text-base text-gray-600" id="billing-period">/month</span>
                                    </div>
                                </div>
                            </div>
                            @if($setupFee > 0 || $addons->contains(fn ($addon) => $addon->isOneTime() && ! $addon->priced_on_request))
                                <div id="due-today-line" class="{{ $setupFee > 0 ? 'flex' : 'hidden' }} justify-between items-center mt-2 text-sm">
                                    <span class="text-gray-600">Due today (incl. one-time charges)</span>
                                    <span class="font-semibold text-gray-900" id="due-today">{{ $currencySymbol }} {{ number_format($monthlyPrice + $setupFee, 0) }}</span>
                                </div>
                            @endif
                            <p class="text-xs text-gray-500 mt-3">After your first 12 months, cancel with 30 days notice.</p>
                        </div>

                        <h2 class="text-lg font-bold text-gray-900 mb-4 border-t pt-6">Your Details</h2>

                <form action="{{ route('subscriptions.subscribe') }}" method="POST" id="registration-form">
                    @csrf
                    <input type="hidden" name="package_id" value="{{ $package->id }}">
                    <input type="hidden" name="billing_period" id="billing_period_input" value="monthly">
                    <div id="selected-addons-inputs"></div>
                    <input type="hidden" name="pricing_country" id="pricing_country_input" value="{{ $currentCountry }}">

                    <div class="space-y-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Full Name *</label>
                            <input type="text" name="full_name" required
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:border-transparent"
                                style="focus:ring-color: #2aabee;"
                                value="{{ old('full_name') }}">
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Email *</label>
                            <input type="email" name="email" required
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:border-transparent"
                                style="focus:ring-color: #2aabee;"
                                value="{{ old('email') }}">
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Phone Number *</label>
                            <div class="flex gap-2">
                                <select name="country_code" required
                                    class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:border-transparent"
                                    style="focus:ring-color: #2aabee; width: 120px;">
                                    <option value="+1" {{ old('country_code') == '+1' ? 'selected' : '' }}>🇺🇸 +1</option>
                                    <option value="+44" {{ old('country_code') == '+44' ? 'selected' : '' }}>🇬🇧 +44</option>
                                    <option value="+961" {{ old('country_code') == '+961' ? 'selected' : '' }}>🇱🇧 +961</option>
                                    <option value="+971" {{ old('country_code') == '+971' ? 'selected' : '' }}>🇦🇪 +971</option>
                                    <option value="+966" {{ old('country_code') == '+966' ? 'selected' : '' }}>🇸🇦 +966</option>
                                    <option value="+20" {{ old('country_code') == '+20' ? 'selected' : '' }}>🇪🇬 +20</option>
                                    <option value="+962" {{ old('country_code') == '+962' ? 'selected' : '' }}>🇯🇴 +962</option>
                                    <option value="+965" {{ old('country_code') == '+965' ? 'selected' : '' }}>🇰🇼 +965</option>
                                </select>
                                <input type="tel" name="phone" required
                                    class="flex-1 px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:border-transparent"
                                    style="focus:ring-color: #2aabee;"
                                    placeholder="12345678"
                                    value="{{ old('phone') }}">
                            </div>
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Company Name *</label>
                            <input type="text" name="company_name" required
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:border-transparent"
                                style="focus:ring-color: #2aabee;"
                                value="{{ old('company_name') }}">
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Website (Optional)</label>
                            <input type="text" name="website"
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:border-transparent"
                                style="focus:ring-color: #2aabee;"
                                placeholder="example.com or https://example.com"
                                value="{{ old('website') }}">
                            <p class="text-xs text-gray-500 mt-1">You can enter with or without https://</p>
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Password *</label>
                            <input type="password" name="password" required
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:border-transparent"
                                style="focus:ring-color: #2aabee;"
                                minlength="8">
                            <p class="text-xs text-gray-500 mt-1">Minimum 8 characters</p>
                        </div>

                        <div class="pt-4">
                            <button type="submit"
                                class="yc-btn w-full py-3 px-4 transition font-semibold text-lg">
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

    <footer class="bg-white text-gray-800 py-4 mt-16" style="width: 100vw; position: relative; left: 50%; right: 50%; margin-left: -50vw; margin-right: -50vw; border-top: 1px solid #e5e7eb;">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col md:flex-row justify-between items-center space-y-2 md:space-y-0 text-sm">
                <div class="text-center md:text-left">
                    <p class="text-gray-600">&copy; {{ date('Y') }} Powered by <a href="https://yottocode.com" target="_blank" class="transition" style="color: #2aabee;" onmouseover="this.style.color='#b3e6ff'" onmouseout="this.style.color='#2aabee'">YottoCode</a></p>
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
    <div id="addonModal" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50" style="display: none;" onclick="closeAddonModal(event)">
        <div class="bg-white rounded-lg max-w-2xl w-full mx-4 max-h-[90vh] overflow-y-auto" onclick="event.stopPropagation()">
            <div class="p-6">
                <div class="flex justify-end mb-4">
                    <button onclick="closeAddonModal()" class="text-gray-400 hover:text-gray-600">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
                <div id="modalAddonContent" class="space-y-4">
                    <!-- Content will be populated by JavaScript -->
                </div>
            </div>
        </div>
    </div>

    <script>
        // State management
        let isYearly = false;
        const basePrice = {{ $monthlyPrice }};
        const yearlyPrice = {{ $yearlyPrice }};
        const yearlySaving = {{ $yearlySaving }};
        const currencySymbol = '{{ $currencySymbol }}';
        const setupFee = {{ (float) $setupFee }};
        const maxHours = {{ \App\Models\Addon::MAX_HOURS }};
        // addon id => quantity (hours for an hourly extra, else 1)
        const selectedAddons = new Map();
        const addonPricing = {};
        const addonDetails = {};

        // Initialize addon data with country-specific pricing
        @foreach($addons as $addon)
            @unless($addon->priced_on_request)
                addonPricing[{{ $addon->id }}] = {
                    name: @js($addon->name),
                    monthly: {{ (float) ($addonPricing[$addon->id]['price'] ?? 0) }},
                    yearly: {{ (float) ($addonYearlyPricing[$addon->id]['price'] ?? 0) }},
                    oneTime: @js($addon->isOneTime()),
                    hourly: @js($addon->isHourly()),
                };
            @endunless
            addonDetails[{{ $addon->id }}] = {
                name: '{{ addslashes($addon->name) }}',
                subtitle: '{{ addslashes($addon->subtitle ?? '') }}',
                description: {!! json_encode($addon->description) !!},
                image: @js(\App\Support\StoredImage::url($addon->image)),
                video: '{{ $addon->video }}',
            };
        @endforeach

        function toggleBilling() {
            isYearly = !isYearly;
            const toggle = document.getElementById('billing-toggle');
            const circle = document.getElementById('toggle-circle');
            const periodLabel = document.getElementById('period-label');
            const periodText = document.getElementById('period-text');
            const savingsText = document.getElementById('savings-text');
            const discountLine = document.getElementById('yearly-discount-line');
            const billingInput = document.getElementById('billing_period_input');

            if (isYearly) {
                toggle.style.backgroundColor = '#2aabee';
                circle.style.transform = 'translateX(1.25rem)';
                periodLabel.textContent = 'Yearly';
                periodText.textContent = '/year';
                savingsText.textContent = '🎉 You\'re saving ' + yearlySaving + '% with yearly billing!';
                if (yearlySaving > 0) {
                    discountLine.classList.remove('hidden');
                    discountLine.classList.add('flex');
                }
                billingInput.value = 'yearly';
            } else {
                toggle.style.backgroundColor = '#e5e7eb';
                circle.style.transform = 'translateX(0.25rem)';
                periodLabel.textContent = 'Monthly';
                periodText.textContent = '/month';
                savingsText.textContent = '💰 Save ' + yearlySaving + '% when you switch to yearly billing!';
                discountLine.classList.remove('flex');
                discountLine.classList.add('hidden');
                billingInput.value = 'monthly';
            }

            updatePricing();
        }

        function toggleAddon(addonId) {
            const toggle = document.getElementById('addon-toggle-' + addonId);
            const circle = toggle.querySelector('span');
            const hours = document.getElementById('addon-hours-' + addonId);

            if (selectedAddons.has(addonId)) {
                selectedAddons.delete(addonId);
                toggle.style.backgroundColor = '#e5e7eb';
                circle.style.transform = 'translateX(0.25rem)';
                hours?.classList.replace('flex', 'hidden');
            } else {
                const hoursInput = document.getElementById('addon-hours-input-' + addonId);
                selectedAddons.set(addonId, hoursInput ? wholeHours(hoursInput.value) : 1);
                toggle.style.backgroundColor = '#2aabee';
                circle.style.transform = 'translateX(1.25rem)';
                hours?.classList.replace('hidden', 'flex');
            }

            updatePricing();
            updateSelectedAddonsInput();
        }

        function wholeHours(value) {
            return Math.min(maxHours, Math.max(1, Math.round(Number(value)) || 1));
        }

        function setAddonHours(addonId, value) {
            if (selectedAddons.has(addonId)) {
                selectedAddons.set(addonId, wholeHours(value));
                updatePricing();
                updateSelectedAddonsInput();
            }
        }

        function updatePricing() {
            let total = 0;
            let baseAmount = basePrice;

            // Calculate base subscription
            if (isYearly) {
                const yearlyFullPrice = basePrice * 12;
                const effectiveDiscount = Math.max(0, yearlyFullPrice - yearlyPrice);

                // Show fixed yearly price in left card
                document.getElementById('base-price').textContent = currencySymbol + ' ' + Math.round(yearlyPrice);

                // Show fixed yearly price in order summary
                document.getElementById('summary-base').textContent = currencySymbol + ' ' + Math.round(yearlyPrice);

                document.getElementById('discount-amount').textContent = '-' + currencySymbol + ' ' + Math.round(effectiveDiscount);

                total = yearlyPrice;
            } else {
                document.getElementById('base-price').textContent = currencySymbol + ' ' + Math.round(basePrice);
                document.getElementById('summary-base').textContent = currencySymbol + ' ' + Math.round(basePrice);
                total = basePrice;
            }

            // Recurring add-ons go in the period total; one-time extras are due today only.
            const addonsList = document.getElementById('addons-list');
            const oneTimeList = document.getElementById('one-time-list');
            addonsList.innerHTML = '';
            oneTimeList.innerHTML = '';
            let oneTimeTotal = 0;

            selectedAddons.forEach((quantity, addonId) => {
                const addon = addonPricing[addonId];
                let label = addon.name;
                let addonTotal;

                if (addon.oneTime) {
                    addonTotal = addon.monthly * quantity;
                    oneTimeTotal += addonTotal;
                    label += addon.hourly ? ` (${quantity} ${quantity === 1 ? 'hour' : 'hours'}), one time` : ', one time';
                } else {
                    addonTotal = isYearly ? addon.yearly : addon.monthly;
                    total += addonTotal;
                }

                const addonDiv = document.createElement('div');
                addonDiv.className = 'flex justify-between text-sm';
                addonDiv.innerHTML = '<span class="text-gray-600"></span><span class="font-medium text-gray-900"></span>';
                addonDiv.children[0].textContent = label;
                addonDiv.children[1].textContent = currencySymbol + ' ' + Math.round(addonTotal);
                (addon.oneTime ? oneTimeList : addonsList).appendChild(addonDiv);
            });

            // Update total
            document.getElementById('total-amount').textContent = currencySymbol + ' ' + Math.round(total);
            document.getElementById('billing-period').textContent = isYearly ? '/year' : '/month';

            const dueToday = document.getElementById('due-today');
            if (dueToday) {
                dueToday.textContent = currencySymbol + ' ' + Math.round(total + setupFee + oneTimeTotal);
                const dueTodayLine = document.getElementById('due-today-line');
                const shown = setupFee > 0 || oneTimeTotal > 0;
                dueTodayLine.classList.toggle('flex', shown);
                dueTodayLine.classList.toggle('hidden', !shown);
            }
        }

        function updateSelectedAddonsInput() {
            const inputs = document.getElementById('selected-addons-inputs');
            inputs.innerHTML = '';

            selectedAddons.forEach((quantity, addonId) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'selected_addons[' + addonId + ']';
                input.value = quantity;
                inputs.appendChild(input);
            });
        }

        // Initialize pricing on load
        @if($package)
            updatePricing();

            document.getElementById('plan-selector')?.addEventListener('change', function(e) {
                const url = new URL(window.location.href);
                url.searchParams.set('plan', e.target.value);
                window.location.href = url.toString();
            });
        @endif

        // Addon modal functions
        function openAddonModal(addonId) {
            const addon = addonDetails[addonId];
            if (!addon) return;

            let content = '';

            // Add image if exists
            if (addon.image) {
                content += `<div class="mb-4">
                    <img src="${addon.image}" alt="${addon.name}" class="w-full rounded-lg">
                </div>`;
            }

            // Add video if exists
            if (addon.video) {
                content += `<div class="mb-4">
                    <div class="aspect-video">
                        <iframe src="${getEmbedUrl(addon.video)}" class="w-full h-full rounded-lg" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
                    </div>
                </div>`;
            }

            // Add description if exists
            if (addon.description) {
                content += `<div class="text-gray-700 whitespace-pre-line">${addon.description}</div>`;
            }

            document.getElementById('modalAddonContent').innerHTML = content;
            document.getElementById('addonModal').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function closeAddonModal(event) {
            if (event && event.target !== event.currentTarget) return;
            document.getElementById('addonModal').style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        function getEmbedUrl(url) {
            // Convert YouTube URLs to embed format
            if (url.includes('youtube.com') || url.includes('youtu.be')) {
                const videoId = url.match(/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/ ]{11})/i);
                if (videoId) {
                    return `https://www.youtube.com/embed/${videoId[1]}`;
                }
            }
            // Convert Vimeo URLs to embed format
            if (url.includes('vimeo.com')) {
                const videoId = url.match(/vimeo\.com\/(\d+)/);
                if (videoId) {
                    return `https://player.vimeo.com/video/${videoId[1]}`;
                }
            }
            return url;
        }

        // Country selector handler
        document.getElementById('country-selector').addEventListener('change', function(e) {
            const country = e.target.value;
            const pricingCountryInput = document.getElementById('pricing_country_input');
            pricingCountryInput.value = country;

            // Send AJAX request to update session
            fetch('{{ route('subscriptions.set-country') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ country: country })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Reload page to get updated pricing
                    window.location.reload();
                }
            })
            .catch(error => {
                console.error('Error updating country:', error);
            });
        });

        // Close modal on Escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeAddonModal();
            }
        });
    </script>
</body>
</html>
