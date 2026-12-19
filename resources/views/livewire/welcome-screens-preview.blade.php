{{--
    Phone preview of the welcome screens (App\Livewire\WelcomeScreensPreview). Same device
    frame and theme variables as the Home screen preview (.yc-preview / x-phone-frame / .yc-app-*);
    the welcome layouts are .yc-welcome-*.
--}}
<div class="yc-preview">
    @if ($preview)
        @if ($preview['font_url'])
            <link rel="stylesheet" href="{{ $preview['font_url'] }}">
        @endif

        <x-phone-frame
                class="yc-welcome"
                dir="{{ $preview['dir'] }}"
                lang="{{ $preview['locale'] }}"
                data-preview-locale="{{ $preview['locale'] }}"
                data-preset="{{ $preview['preset'] ?? 'none' }}"
                style="{{ $preview['style'] }}"
        >
                @if ($preview['preset'] && ! $preview['enabled'])
                    <p class="yc-app-note yc-welcome-off" dir="ltr" lang="en">Turned off · shoppers skip these screens</p>
                @endif

                @switch($preview['preset'])
                    @case('single_hero')
                        @php($screen = $preview['screens'][0] ?? null)
                        @if ($screen)
                            <div @class(['yc-welcome-screen', 'yc-app-section-muted' => ! $preview['enabled']]) data-yc-part="slide-0">
                                <div class="yc-welcome-body">
                                    <div class="yc-app-media yc-app-ratio-welcome">
                                        @if ($screen['image'])
                                            <img src="{{ $screen['image'] }}" alt="" loading="lazy">
                                        @endif
                                    </div>
                                    <div class="yc-welcome-text">
                                        <h3 class="yc-app-headline">{{ $screen['title'] }}</h3>
                                        <p class="yc-app-body">{{ $screen['text'] }}</p>
                                    </div>
                                </div>
                                <span class="yc-app-button yc-welcome-button">{{ $screen['button'] }}</span>
                            </div>
                        @endif
                        @break

                    @case('carousel')
                        @php($screen = $preview['screens'][$slide] ?? $preview['screens'][0] ?? null)
                        @if ($screen)
                            <div @class(['yc-welcome-screen', 'yc-app-section-muted' => ! $preview['enabled']]) data-slide="{{ $slide + 1 }}" data-yc-part="slide-{{ $slide }}">
                                <div class="yc-welcome-body">
                                    <div class="yc-app-media yc-app-ratio-welcome">
                                        @if ($screen['image'])
                                            <img src="{{ $screen['image'] }}" alt="" loading="lazy">
                                        @endif
                                    </div>
                                    <div class="yc-welcome-text">
                                        <h3 class="yc-app-headline">{{ $screen['title'] }}</h3>
                                        <p class="yc-app-body">{{ $screen['text'] }}</p>
                                    </div>
                                </div>
                                <div class="yc-app-dots" role="group" aria-label="Slides">
                                    @foreach ($preview['screens'] as $dot)
                                        <button type="button" wire:click="showSlide({{ $loop->index }})" aria-label="Show slide {{ $loop->iteration }}" aria-pressed="{{ $loop->index === $slide ? 'true' : 'false' }}" @class(['yc-app-dot', 'yc-app-dot-on' => $loop->index === $slide])></button>
                                    @endforeach
                                </div>
                                <div class="yc-welcome-controls">
                                    <button type="button" wire:click="skipSlides" class="yc-welcome-skip">{{ $preview['controls']['skip'] }}</button>
                                    <button type="button" wire:click="nextSlide" class="yc-app-button yc-welcome-button">{{ $slide === count($preview['screens']) - 1 ? $preview['controls']['start'] : $preview['controls']['next'] }}</button>
                                </div>
                            </div>
                        @endif
                        @break

                    @case('benefits')
                        @php($screen = $preview['screens'][0] ?? null)
                        @if ($screen)
                            <div @class(['yc-welcome-screen', 'yc-app-section-muted' => ! $preview['enabled']]) data-yc-part="slide-0">
                                <div class="yc-welcome-body">
                                    @if ($screen['image'])
                                        <div class="yc-app-media yc-app-ratio-welcome yc-welcome-banner">
                                            <img src="{{ $screen['image'] }}" alt="" loading="lazy">
                                        </div>
                                    @endif
                                    <div class="yc-welcome-text">
                                        <h3 class="yc-app-headline">{{ $screen['title'] }}</h3>
                                        <p class="yc-app-body">{{ $screen['text'] }}</p>
                                    </div>
                                    <ul class="yc-welcome-benefits">
                                        @foreach ($screen['items'] as $item)
                                            <li>
                                                <span class="yc-welcome-benefit-icon">@svg($item['icon'])</span>
                                                <span class="yc-welcome-benefit-text">
                                                    <span class="yc-app-label">{{ $item['title'] }}</span>
                                                    @if ($item['text'])
                                                        <span class="yc-app-caption">{{ $item['text'] }}</span>
                                                    @endif
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                                <span class="yc-app-button yc-welcome-button">{{ $preview['controls']['start'] }}</span>
                            </div>
                        @endif
                        @break

                    @default
                        <p class="yc-app-empty">Choose a layout to see your welcome screens here.</p>
                @endswitch
        </x-phone-frame>
    @endif

    {{-- Card 8.5: the controls sit under the phone, so the phone starts at the top of its column. --}}
    <div class="yc-preview-toolbar">
        <span class="yc-preview-caption">Preview of your draft</span>

        @include('livewire.partials.preview-languages')
    </div>
</div>
