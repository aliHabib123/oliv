{{--
    Above the landing page editor: what shoppers see now (status badge and one sentence).
--}}
<div class="flex flex-col gap-2">
    <div class="yc-landing-status" data-landing-status="{{ $status }}">
        <x-filament::badge :color="$color">{{ $label }}</x-filament::badge>
        <span>{{ $sentence }}</span>
    </div>

    <p class="text-xs leading-5 text-gray-600 dark:text-gray-300">
        Changes are saved as a draft. Shoppers see them once you publish.
        @if ($languagesNote ?? null)
            {{ $languagesNote }}
        @endif
    </p>
</div>
