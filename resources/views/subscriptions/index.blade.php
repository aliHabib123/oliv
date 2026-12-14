@php
    use App\Services\CountryPricingService;

    $money = fn ($amount) => $currencySymbol.' '.CountryPricingService::displayAmount($amount);
    $wholeMoney = fn ($amount) => $currencySymbol.' '.number_format(round((float) $amount));
    $buyableAddons = $addons->reject(fn ($addon) => $addon->priced_on_request);
    $onRequestAddons = $addons->filter(fn ($addon) => $addon->priced_on_request);
    $chosen = $package ? $offers[$package->id] : null;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Choose your plan - YottoCode</title>
    @include('partials.yottocode-head')
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 flex flex-col min-h-screen">
    <header class="bg-white shadow-sm py-4 fixed top-0 inset-x-0 z-20">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8 mx-auto">
        </div>
    </header>

    <main id="pricing" class="yc-pricing flex-1" data-billing="{{ $billingPeriod }}">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-28 pb-16">

            <div class="yc-pricing-head">
                <h1>Choose your plan</h1>
                <p>No commissions on sales. No hidden fees. One simple 12 month term.</p>
                @if($country)
                    <p class="yc-pricing-note">Prices in {{ $country->currency }}, before VAT.</p>
                @endif
            </div>

            @if($errors->any())
                <div class="yc-pricing-errors" role="alert">
                    <ul>
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="yc-pricing-controls">
                @if($package)
                    <div class="yc-billing">
                        <input type="hidden" name="billing_period" id="billing_period_input" value="{{ $billingPeriod }}" form="registration-form">
                        <button type="button" class="yc-billing-label" data-billing-choice="monthly">Pay Monthly</button>
                        <button type="button" role="switch" id="billing-switch" class="yc-billing-switch" aria-checked="{{ $billingPeriod === 'yearly' ? 'true' : 'false' }}" aria-label="Pay yearly"><span></span></button>
                        <button type="button" class="yc-billing-label" data-billing-choice="yearly">Pay Yearly</button>
                        @if($yearlyNote)
                            <span class="yc-billing-note" aria-hidden="true">
                                {{ $yearlyNote }}
                                <svg viewBox="0 0 28 22" width="28" height="22" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M24 2C22 12 15 18 5 19"/><path d="M9 14.5L4.5 19l5.5 2"/></svg>
                            </span>
                        @endif
                    </div>
                @endif

                @if($countries->count() > 1)
                    <label class="yc-region">
                        <span>Region</span>
                        <select id="country-selector">
                            @foreach($countries as $c)
                                <option value="{{ $c->code }}" @selected($c->code === $currentCountry)>{{ $c->name }} ({{ $c->symbol }})</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>

            @if($package)
                <fieldset class="yc-plans">
                    <legend class="sr-only">Plan</legend>
                    @foreach($plans as $plan)
                        @php
                            $offer = $offers[$plan->id];
                            $previous = $loop->first ? null : $plans[$loop->index - 1];
                            // The saving as the plan has it: whole months free, else a percentage.
                            $yearlyBilled = 'Billed '.$money($offer['yearly']).' once a year.'.match (true) {
                                $offer['yearly_free_months'] > 0 => ' '.$offer['yearly_free_months'].' '.Str::plural('month', $offer['yearly_free_months']).' free.',
                                $offer['yearly_saving_percent'] > 0 => ' You save '.$offer['yearly_saving_percent'].'%.',
                                default => '',
                            };
                        @endphp
                        <label class="yc-plan {{ $plan->is_popular ? 'is-popular' : '' }}" data-plan-card="{{ $plan->slug }}">
                            <input type="radio" name="package_id" value="{{ $plan->id }}" form="registration-form" class="sr-only" @checked($plan->is($package))>

                            @if($plan->is_popular)
                                <span class="yc-plan-badge">Most popular</span>
                            @endif
                            <span class="yc-plan-name">{{ $plan->name }}</span>
                            @if($plan->description)
                                <span class="yc-plan-desc">{{ $plan->description }}</span>
                            @endif

                            <span class="yc-plan-price">
                                @if($offer['yearly_saving_percent'] > 0)
                                    <s class="yc-plan-was">{{ $money($offer['monthly']) }}</s>
                                @endif
                                <span class="yc-plan-amount">
                                    <span class="yc-monthly-only"><small>{{ $currencySymbol }}</small> {{ CountryPricingService::displayAmount($offer['monthly']) }}</span>
                                    <span class="yc-yearly-only"><small>{{ $currencySymbol }}</small> {{ number_format(round($offer['yearly_per_month'])) }}</span>
                                    <span class="yc-plan-per">/ month</span>
                                </span>
                            </span>

                            <span class="yc-plan-billed">
                                <span class="yc-monthly-only">Billed every month.</span>
                                <span class="yc-yearly-only">{{ $yearlyBilled }}</span>
                            </span>

                            @if($offer['setup_fee'] > 0)
                                <span class="yc-plan-setup"><strong>+ {{ $money($offer['setup_fee']) }} setup</strong><span>one time</span></span>
                            @endif

                            <span class="yc-plan-choose" data-choose-plan>Choose {{ $plan->name }}</span>

                            @if($plan->featureList())
                                <span class="yc-plan-plus">{{ $previous ? 'Everything in '.$previous->name.', plus' : $plan->name.' includes' }}</span>
                                <ul class="yc-plan-features">
                                    @foreach($plan->featureList() as $feature)
                                        {{-- A leading number ("5,000 monthly users") is the figure to read first. --}}
                                        <li>{!! preg_replace('/^(\d[\d.,]*)/', '<strong>$1</strong>', e($feature)) !!}</li>
                                    @endforeach
                                </ul>
                            @endif

                            <span class="yc-plan-total">
                                First year in total:
                                <strong class="yc-monthly-only">{{ $money($offer['first_year']['monthly']) }}</strong>
                                <strong class="yc-yearly-only">{{ $money($offer['first_year']['yearly']) }}</strong>
                            </span>
                        </label>
                    @endforeach
                </fieldset>
            @else
                <div class="yc-pricing-empty">
                    <p>Our plans aren't available in this region yet. Please choose another region or contact us.</p>
                </div>
            @endif
        </div>

        @if($package && $addons->isNotEmpty())
            <section class="yc-extras" aria-labelledby="extras-title">
                <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
                    <h2 id="extras-title">Extras</h2>
                    <p class="yc-section-intro">Anything not in your package is an extra. We agree the price before work starts.</p>

                    @if($buyableAddons->isNotEmpty())
                        <div class="yc-extras-grid">
                            @foreach($buyableAddons as $addon)
                                @php
                                    $addonPrice = $addonPricing[$addon->id]['price'] ?? 0;
                                    $chosenAddon = isset($selectedAddons[$addon->id]);
                                @endphp
                                <div class="yc-extra">
                                    <h3>{{ $addon->name }}</h3>
                                    <p class="yc-extra-price">
                                        @if($addon->isHourly())
                                            <strong>{{ $money($addonPrice) }}</strong> <span>per hour</span>
                                        @elseif($addon->isOneTime())
                                            <strong>{{ $money($addonPrice) }}</strong> <span>one time</span>
                                        @else
                                            <span class="yc-monthly-only"><strong>{{ $money($addonPrice) }}</strong> <span>a month</span></span>
                                            <span class="yc-yearly-only"><strong>{{ $money($addonYearlyPricing[$addon->id]['price'] ?? 0) }}</strong> <span>a year</span></span>
                                        @endif
                                    </p>
                                    @if($addon->subtitle ?? $addon->description)
                                        <p class="yc-extra-desc">{{ $addon->subtitle ?? $addon->description }}</p>
                                    @endif
                                    <div class="yc-extra-actions">
                                        <button type="button" class="yc-extra-add" id="addon-toggle-{{ $addon->id }}" data-addon-id="{{ $addon->id }}" aria-pressed="{{ $chosenAddon ? 'true' : 'false' }}">
                                            <span class="yc-when-off">Add</span><span class="yc-when-on">Added</span>
                                        </button>
                                        @if($addon->isHourly())
                                            <label class="yc-hours" id="addon-hours-{{ $addon->id }}"{!! $chosenAddon ? '' : ' hidden' !!}>
                                                <span>Hours</span>
                                                <input type="number" id="addon-hours-input-{{ $addon->id }}" min="1" max="{{ \App\Models\Addon::MAX_HOURS }}" step="1"
                                                       value="{{ $selectedAddons[$addon->id] ?? 1 }}" inputmode="numeric" data-addon-hours="{{ $addon->id }}">
                                            </label>
                                        @endif
                                        @if($addon->description || $addon->image || $addon->video)
                                            <button type="button" class="yc-extra-more" onclick="openAddonModal({{ $addon->id }})">More<span class="sr-only"> about {{ $addon->name }}</span></button>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($onRequestAddons->isNotEmpty())
                        <p class="yc-on-request-title">Optional add ons, priced on request:</p>
                        <ul class="yc-on-request">
                            @foreach($onRequestAddons as $addon)
                                <li>
                                    <a href="mailto:{{ config('yottocode.support_email') }}?subject={{ rawurlencode('Price for '.$addon->name) }}" title="Ask for a price">
                                        <span class="sr-only">Ask for a price: </span>{{ $addon->name }}
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        @endif

        @if($package)
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-16">
                <section class="yc-signup" id="sign-up" aria-label="Sign up">
                    <aside class="yc-summary">
                        <h2>Your order</h2>

                        <div class="yc-summary-lines">
                            <div class="yc-summary-line">
                                <span id="summary-plan">{{ $package->name }}, <span class="yc-monthly-only">paid monthly</span><span class="yc-yearly-only">paid yearly</span></span>
                                <span id="summary-base">{{ $money($billingPeriod === 'yearly' ? $chosen['yearly'] : $chosen['monthly']) }}</span>
                            </div>
                            <div id="addons-list"></div>
                            <div class="yc-summary-line" id="summary-setup-line"{!! $chosen['setup_fee'] <= 0 ? ' hidden' : '' !!}>
                                <span>Setup, one time</span>
                                <span id="summary-setup">{{ $money($chosen['setup_fee']) }}</span>
                            </div>
                            <div id="one-time-list"></div>
                        </div>

                        <div class="yc-summary-total">
                            <span>Due today</span>
                            <strong id="due-today">{{ $money(($billingPeriod === 'yearly' ? $chosen['yearly'] : $chosen['monthly']) + $chosen['setup_fee']) }}</strong>
                        </div>
                        <p class="yc-summary-then" id="summary-then">
                            Then {{ $money($billingPeriod === 'yearly' ? $chosen['yearly'] : $chosen['monthly']) }} {{ $billingPeriod === 'yearly' ? 'a year' : 'a month' }}.
                        </p>
                        <p class="yc-summary-note">Prices before VAT. After your first 12 months, cancel with 30 days notice.</p>
                    </aside>

                    <div class="yc-details">
                        <h2>Your details</h2>

                        <form action="{{ route('subscriptions.subscribe') }}" method="POST" id="registration-form">
                            @csrf
                            <div id="selected-addons-inputs">
                                @foreach($selectedAddons as $addonId => $quantity)
                                    <input type="hidden" name="selected_addons[{{ $addonId }}]" value="{{ $quantity }}">
                                @endforeach
                            </div>
                            <input type="hidden" name="pricing_country" id="pricing_country_input" value="{{ $currentCountry }}">

                            <div class="yc-fields">
                                <label class="yc-field">
                                    <span>Full name</span>
                                    <input type="text" name="full_name" required autocomplete="name" value="{{ old('full_name') }}">
                                </label>

                                <label class="yc-field">
                                    <span>Email</span>
                                    <input type="email" name="email" required autocomplete="email" value="{{ old('email') }}">
                                </label>

                                <div class="yc-field yc-field-wide">
                                    <span id="phone-label">Phone number</span>
                                    <div class="yc-phone-number">
                                        <select name="country_code" required aria-label="Country code">
                                            @foreach(['+971' => '🇦🇪 +971', '+966' => '🇸🇦 +966', '+974' => '🇶🇦 +974', '+965' => '🇰🇼 +965', '+1' => '🇺🇸 +1', '+44' => '🇬🇧 +44', '+961' => '🇱🇧 +961', '+20' => '🇪🇬 +20', '+962' => '🇯🇴 +962'] as $code => $codeLabel)
                                                <option value="{{ $code }}" @selected(old('country_code', '+971') === $code)>{{ $codeLabel }}</option>
                                            @endforeach
                                        </select>
                                        <input type="tel" name="phone" required autocomplete="tel-national" aria-labelledby="phone-label" placeholder="501234567" value="{{ old('phone') }}">
                                    </div>
                                </div>

                                <label class="yc-field">
                                    <span>Company name</span>
                                    <input type="text" name="company_name" required autocomplete="organization" value="{{ old('company_name') }}">
                                </label>

                                <label class="yc-field">
                                    <span>Website <em>(optional)</em></span>
                                    <input type="text" name="website" autocomplete="url" placeholder="example.com" value="{{ old('website') }}">
                                </label>

                                <label class="yc-field yc-field-wide">
                                    <span>Password</span>
                                    <input type="password" name="password" required minlength="8" autocomplete="new-password">
                                    <small>At least 8 characters.</small>
                                </label>
                            </div>

                            <button type="submit" class="yc-btn yc-submit">Continue to payment</button>
                        </form>
                    </div>
                </section>
            </div>
        @endif
    </main>

    <footer class="bg-white text-gray-800 py-4 border-t border-gray-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col md:flex-row justify-between items-center gap-2 text-sm">
                <p class="text-gray-600">&copy; {{ date('Y') }} Powered by <a href="https://yottocode.com" target="_blank" class="yc-link">YottoCode</a></p>
                <div class="flex items-center gap-2 text-gray-600">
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
        const currencySymbol = @js($currencySymbol);
        const maxHours = {{ \App\Models\Addon::MAX_HOURS }};
        // plan id => its prices in this country
        const plans = @js($plans->mapWithKeys(fn ($plan) => [$plan->id => [
            'name' => $plan->name,
            'monthly' => $offers[$plan->id]['monthly'],
            'yearly' => $offers[$plan->id]['yearly'],
            'setupFee' => $offers[$plan->id]['setup_fee'],
        ]]));
        // add-on id => its prices in this country (one-time extras: the price of one, or of one hour)
        const addonPricing = @js($buyableAddons->mapWithKeys(fn ($addon) => [$addon->id => [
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
            return currencySymbol + ' ' + new Intl.NumberFormat('en-US', {
                minimumFractionDigits: whole ? 0 : 2,
                maximumFractionDigits: whole ? 0 : 2,
            }).format(amount);
        }

        function chosenPlan() {
            const input = document.querySelector('input[name="package_id"]:checked');
            return input ? plans[input.value] : null;
        }

        function isYearly() {
            return document.getElementById('billing_period_input')?.value === 'yearly';
        }

        function setBilling(period) {
            document.getElementById('billing_period_input').value = period;
            document.getElementById('billing-switch').setAttribute('aria-checked', period === 'yearly' ? 'true' : 'false');
            updatePricing();
        }

        function wholeHours(value) {
            return Math.min(maxHours, Math.max(1, Math.round(Number(value)) || 1));
        }

        function summaryLine(label, amount) {
            const line = document.createElement('div');
            line.className = 'yc-summary-line';
            line.append(document.createElement('span'), document.createElement('span'));
            line.children[0].textContent = label;
            line.children[1].textContent = money(amount);
            return line;
        }

        function updatePricing() {
            const plan = chosenPlan();
            if (!plan) return;

            const yearly = isYearly();
            document.getElementById('pricing').dataset.billing = yearly ? 'yearly' : 'monthly';

            // Recurring add-ons are paid with the plan every period; one-time extras today only.
            let recurring = yearly ? plan.yearly : plan.monthly;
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
                    addonsList.append(summaryLine(`${addon.name}, ${yearly ? 'yearly' : 'monthly'}`, amount));
                }
            });

            document.getElementById('summary-plan').firstChild.textContent = plan.name + ', ';
            document.getElementById('summary-base').textContent = money(yearly ? plan.yearly : plan.monthly);
            document.getElementById('summary-setup').textContent = money(plan.setupFee);
            document.getElementById('summary-setup-line').hidden = plan.setupFee <= 0;
            document.getElementById('due-today').textContent = money(recurring + oneTime);
            document.getElementById('summary-then').textContent = `Then ${money(recurring)} ${yearly ? 'a year' : 'a month'}.`;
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

        document.querySelectorAll('input[name="package_id"]').forEach((input) => {
            input.addEventListener('change', updatePricing);
        });

        document.getElementById('billing-switch')?.addEventListener('click', () => setBilling(isYearly() ? 'monthly' : 'yearly'));
        document.querySelectorAll('[data-billing-choice]').forEach((button) => {
            button.addEventListener('click', () => setBilling(button.dataset.billingChoice));
        });

        // "Choose <plan>" picks the plan (its card is the label) and moves on to the sign-up.
        document.querySelectorAll('[data-choose-plan]').forEach((button) => {
            button.addEventListener('click', () => {
                setTimeout(() => document.getElementById('sign-up').scrollIntoView({ behavior: 'smooth' }), 0);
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
                if (hours) hours.hidden = !adding;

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
