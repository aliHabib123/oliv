{{--
    Phone preview of the welcome screens (App\Livewire\WelcomeScreensPreview). Same device
    frame and theme variables as the Home screen preview (.yc-preview / x-phone-frame / .yc-app-*);
    the welcome layouts are .yc-welcome-*.
    Card 8.9: drawn like the app's WelcomeFlow (yottocode-app, welcome_flow.dart): the picture runs
    edge to edge under the status bar (no top safe area) and is at most 62% (one screen), 68%
    (slides) or 34% (benefits) of the screen high; title and text centred; the Theme's full-width
    48 pt button; the slides' pill dots and Skip, which keeps its place (invisible) on the last slide.
    Card 8.16: Grocery's button is its 48 pt pill (.yc-grocery-button, GroceryButton) and Skip takes the theme's
    button text style (.yc-welcome-grocery); Fashion's is the theme button with Skip at body + 2.
--}}
<div class="yc-preview">
    @if ($preview)
        @if ($preview['font_url'])
            <link rel="stylesheet" href="{{ $preview['font_url'] }}">
        @endif

        <x-phone-frame
                class="yc-welcome{{ $preview['grocery'] ? ' yc-welcome-grocery' : '' }}"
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
                            <div @class(['yc-welcome-screen', 'yc-welcome-hero', 'yc-app-section-muted' => ! $preview['enabled']]) data-yc-part="slide-0">
                                <div class="yc-welcome-image yc-app-media yc-app-ratio-welcome">
                                    @if ($screen['image'])
                                        <img src="{{ $screen['image'] }}" alt="" loading="lazy">
                                    @endif
                                </div>
                                <div class="yc-welcome-text">
                                    <h3 class="yc-welcome-title">{{ $screen['title'] }}</h3>
                                    <p class="yc-welcome-body">{{ $screen['text'] }}</p>
                                </div>
                                <div class="yc-welcome-actions">
                                    <span @class(['yc-welcome-button', 'yc-grocery-button' => $preview['grocery']])>{{ $screen['button'] }}</span>
                                </div>
                            </div>
                        @endif
                        @break

                    @case('carousel')
                        @php($screen = $preview['screens'][$slide] ?? $preview['screens'][0] ?? null)
                        @php($last = $slide === count($preview['screens']) - 1)
                        @if ($screen)
                            <div @class(['yc-welcome-screen', 'yc-welcome-slides', 'yc-app-section-muted' => ! $preview['enabled']]) data-slide="{{ $slide + 1 }}" data-yc-part="slide-{{ $slide }}">
                                <div class="yc-welcome-image yc-app-media yc-app-ratio-welcome">
                                    @if ($screen['image'])
                                        <img src="{{ $screen['image'] }}" alt="" loading="lazy">
                                    @endif
                                </div>
                                <div class="yc-welcome-text">
                                    <h3 class="yc-welcome-title">{{ $screen['title'] }}</h3>
                                    <p class="yc-welcome-body">{{ $screen['text'] }}</p>
                                </div>
                                @if (count($preview['screens']) > 1)
                                    <div class="yc-welcome-dots" role="group" aria-label="Slides">
                                        @foreach ($preview['screens'] as $dot)
                                            <button type="button" wire:click="showSlide({{ $loop->index }})" aria-label="Show slide {{ $loop->iteration }}" aria-pressed="{{ $loop->index === $slide ? 'true' : 'false' }}" @class(['yc-welcome-dot', 'yc-welcome-dot-on' => $loop->index === $slide])></button>
                                        @endforeach
                                    </div>
                                @endif
                                <div class="yc-welcome-controls">
                                    <button type="button" wire:click="skipSlides" @class(['yc-welcome-skip', 'yc-welcome-skip-hidden' => $last]) @if ($last) tabindex="-1" aria-hidden="true" @endif>{{ $preview['controls']['skip'] }}</button>
                                    <button type="button" wire:click="nextSlide" @class(['yc-welcome-button', 'yc-grocery-button' => $preview['grocery']])>{{ $last ? $preview['controls']['start'] : $preview['controls']['next'] }}</button>
                                </div>
                            </div>
                        @endif
                        @break

                    @case('benefits')
                        @php($screen = $preview['screens'][0] ?? null)
                        @if ($screen)
                            <div @class(['yc-welcome-screen', 'yc-welcome-benefits-screen', 'yc-app-section-muted' => ! $preview['enabled']]) data-yc-part="slide-0">
                                <div class="yc-welcome-scroll">
                                    @if ($screen['image'])
                                        <div class="yc-welcome-image yc-app-media yc-app-ratio-welcome">
                                            <img src="{{ $screen['image'] }}" alt="" loading="lazy">
                                        </div>
                                    @else
                                        <div class="yc-welcome-top" aria-hidden="true"></div>
                                    @endif
                                    <div class="yc-welcome-text">
                                        <h3 class="yc-welcome-title">{{ $screen['title'] }}</h3>
                                        <p class="yc-welcome-body">{{ $screen['text'] }}</p>
                                    </div>
                                    <ul class="yc-welcome-benefits">
                                        @foreach ($screen['items'] as $item)
                                            <li>
                                                <span class="yc-welcome-benefit-icon">@svg($item['icon'])</span>
                                                <span class="yc-welcome-benefit-text">
                                                    <span class="yc-welcome-benefit-title">{{ $item['title'] }}</span>
                                                    @if ($item['text'])
                                                        <span class="yc-welcome-benefit-details">{{ $item['text'] }}</span>
                                                    @endif
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                                <div class="yc-welcome-actions">
                                    <span @class(['yc-welcome-button', 'yc-grocery-button' => $preview['grocery']])>{{ $preview['controls']['start'] }}</span>
                                </div>
                            </div>
                        @endif
                        @break

                    @default
                        <p class="yc-app-empty">Choose a layout to see your welcome screens here.</p>
                @endswitch
        </x-phone-frame>
    @endif

    @if ($notShownIn && ($preview['preset'] ?? null))
        {{-- Card 9.3: limited to other countries. --}}
        <p class="yc-preview-country-note" data-yc-country-hidden>Not shown in {{ $notShownIn }}: shoppers there skip the welcome screens.</p>
    @endif

    {{-- Card 8.5: the controls sit under the phone, so the phone starts at the top of its column. --}}
    <div class="yc-preview-toolbar">
        <span class="yc-preview-caption">Preview of your draft</span>

        {{-- Card 9.4: the phone follows the editor's "Editing:" switch. --}}
        @include('livewire.partials.preview-language-shown')
        @include('livewire.partials.preview-country')
    </div>
</div>
