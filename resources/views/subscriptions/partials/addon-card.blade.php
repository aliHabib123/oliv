{{-- One priced extra or add-on on the sign-up page: name, text, price, switch, and hours for an hourly extra. --}}
@php
    $addonPrice = $addonPricing[$addon->id]['price'] ?? 0;
    $chosenAddon = isset($selectedAddons[$addon->id]);
@endphp
<div class="border border-gray-200 rounded-lg p-4 hover:border-gray-300 transition relative flex flex-col">
    <div class="flex justify-between items-start mb-3">
        <div class="flex-1">
            <h3 class="font-semibold text-gray-900 mb-1">{{ $addon->name }}</h3>
            @if($addon->subtitle ?? $addon->description)
                <p class="text-sm text-gray-600 mb-2">{{ $addon->subtitle ?? $addon->description }}</p>
            @endif
        </div>
        <button type="button" id="addon-toggle-{{ $addon->id }}" data-addon-id="{{ $addon->id }}" aria-pressed="{{ $chosenAddon ? 'true' : 'false' }}" aria-label="Add {{ $addon->name }}"
                class="addon-toggle relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none ml-4 flex-shrink-0"
                style="background-color: {{ $chosenAddon ? '#2aabee' : '#e5e7eb' }};">
            <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform"
                  style="transform: translateX({{ $chosenAddon ? '1.25rem' : '0.25rem' }});"></span>
        </button>
    </div>
    @if($addon->isHourly())
        <div id="addon-hours-{{ $addon->id }}" class="{{ $chosenAddon ? 'flex' : 'hidden' }} items-center gap-2 mb-3 text-sm">
            <label for="addon-hours-input-{{ $addon->id }}" class="text-gray-600">Hours</label>
            <input type="number" id="addon-hours-input-{{ $addon->id }}" min="1" max="{{ \App\Models\Addon::MAX_HOURS }}" step="1"
                   value="{{ $selectedAddons[$addon->id] ?? 1 }}" inputmode="numeric" data-addon-hours="{{ $addon->id }}"
                   class="w-20 px-2 py-1 border border-gray-300 rounded">
        </div>
    @endif
    {{-- Price bottom left, "More" bottom right. --}}
    <div class="mt-auto flex items-end justify-between gap-4 pt-2">
        <p class="font-bold text-lg" style="color: #186288;">
            @if($addon->isOneTime())
                {{ $money($addonPrice) }} <span class="text-sm font-medium text-gray-500">{{ $addon->isHourly() ? 'per hour' : 'one time' }}</span>
            @else
                <span data-monthly-only{!! $yearly ? ' hidden' : '' !!}>{{ $money($addonPrice) }} <span class="text-sm font-medium text-gray-500">/month</span></span>
                <span data-yearly-only{!! $yearly ? '' : ' hidden' !!}>{{ $money($addonYearlyPricing[$addon->id]['price'] ?? 0) }} <span class="text-sm font-medium text-gray-500">/year</span></span>
            @endif
        </p>
        @if($addon->description || $addon->image || $addon->video)
            <button type="button" onclick="openAddonModal({{ $addon->id }})" class="text-xs font-medium flex-shrink-0" style="color: #186288;">
                More<span class="sr-only"> about {{ $addon->name }}</span> →
            </button>
        @endif
    </div>
</div>
