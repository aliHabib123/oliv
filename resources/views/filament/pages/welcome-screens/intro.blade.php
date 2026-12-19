{{--
    Above the Welcome screens editor: draft status and the layout (preset) picker.
    Each card is a button calling choosePreset(); switching may ask to confirm first.
--}}
@php
    $descriptions = [
        'single_hero' => 'One screen with an image, a short message and a button.',
        'carousel' => 'Three slides shoppers swipe through, each with an image and a message.',
        'benefits' => 'A title, a short message and 3 to 6 reasons to shop with you, each with an icon.',
    ];
@endphp

<div class="flex flex-col gap-4">
    @if ($preset !== null)
        <div class="yc-home-draft-status" data-draft-state="{{ $draft['state'] }}">
            @switch($draft['state'])
                @case('draft')
                    <x-filament::badge color="info">Unpublished changes</x-filament::badge>
                    <span>Draft saved {{ $draft['saved'] }}. Shoppers still see the published version.</span>
                    @break
                @case('never_published')
                    <x-filament::badge color="warning">Not published</x-filament::badge>
                    <span>Shoppers don’t see your welcome screens until you publish them.</span>
                    @break
                @case('published')
                    <x-filament::badge color="success">Published</x-filament::badge>
                    <span>Shoppers see this version{{ $draft['published'] ? ', published '.$draft['published'] : '' }}.</span>
                    @break
                @default
                    <span>Changes are saved as a draft. Shoppers see them once you publish.</span>
            @endswitch
        </div>
    @endif

    <p class="text-xs leading-5 text-gray-600 dark:text-gray-300">
        Welcome screens greet shoppers the first time they open your app.
        Pick a layout, then add your images and text.
        Colors and fonts come from your app’s design and your branding.
        @if ($languagesNote ?? null)
            {{ $languagesNote }}
        @endif
    </p>

    <div class="yc-preset-cards" role="radiogroup" aria-label="Layout">
        @foreach ($presets as $key => $label)
            <button
                type="button"
                role="radio"
                aria-checked="{{ $preset === $key ? 'true' : 'false' }}"
                wire:click="choosePreset('{{ $key }}')"
                wire:key="preset-{{ $key }}"
                data-preset="{{ $key }}"
                aria-describedby="yc-preset-description-{{ $key }}"
                @class(['yc-preset-card', 'yc-preset-card-on' => $preset === $key])
            >
                <span class="yc-preset-thumb yc-preset-thumb-{{ str_replace('_', '-', $key) }}" aria-hidden="true">
                    @switch($key)
                        @case('single_hero')
                            <span class="yc-preset-thumb-image"></span>
                            <span class="yc-preset-thumb-line"></span>
                            <span class="yc-preset-thumb-line yc-preset-thumb-line-short"></span>
                            <span class="yc-preset-thumb-button"></span>
                            @break
                        @case('carousel')
                            <span class="yc-preset-thumb-slides">
                                <span class="yc-preset-thumb-image"></span>
                                <span class="yc-preset-thumb-image"></span>
                                <span class="yc-preset-thumb-image"></span>
                            </span>
                            <span class="yc-preset-thumb-line"></span>
                            <span class="yc-preset-thumb-dots"><span></span><span></span><span></span></span>
                            @break
                        @case('benefits')
                            <span class="yc-preset-thumb-line"></span>
                            <span class="yc-preset-thumb-line yc-preset-thumb-line-short"></span>
                            @foreach (range(1, 4) as $row)
                                <span class="yc-preset-thumb-benefit"><span></span><span></span></span>
                            @endforeach
                            @break
                    @endswitch
                </span>

                <span class="yc-preset-card-text">
                    <span class="yc-preset-card-name">
                        {{ $label }}
                        @if ($preset === $key)
                            <x-filament::badge color="success" size="sm">In use</x-filament::badge>
                        @endif
                    </span>
                    <span class="yc-preset-card-description" id="yc-preset-description-{{ $key }}" role="tooltip">{{ $descriptions[$key] }}</span>
                </span>
            </button>
        @endforeach
    </div>

    @if ($preset === null)
        <p class="text-xs leading-5 text-gray-600 dark:text-gray-300">You haven’t set up welcome screens yet, so your app opens straight on the home screen. Pick a layout to start.</p>
    @endif
</div>
