{{--
    Phone preview of a landing page (App\Livewire\LandingPagePreview): app bar title, banner,
    sections (shared with the Home screen preview), filter chips and a few products. Layout and
    look live in the admin theme (.yc-preview / x-phone-frame / .yc-app-* / .yc-landing-*).
--}}
<div class="yc-preview yc-landing-preview">
    @if ($preview)
        @if ($preview['font_url'])
            <link rel="stylesheet" href="{{ $preview['font_url'] }}">
        @endif

        <x-phone-frame
                dir="{{ $preview['dir'] }}"
                lang="{{ $preview['locale'] }}"
                data-preview-locale="{{ $preview['locale'] }}"
                style="{{ $preview['style'] }}"
        >
                <div class="yc-landing-appbar" data-yc-part="page">
                    <span class="yc-app-title yc-landing-appbar-title">{{ $preview['title'] ?? '' }}</span>
                </div>

                @if ($preview['banner'])
                    <section class="yc-app-section yc-landing-banner" data-landing-part="banner" data-yc-part="banner">
                        <div class="yc-app-media yc-app-ratio-banner">
                            @if ($preview['banner']['image'])
                                <img src="{{ $preview['banner']['image'] }}" alt="" loading="lazy">
                            @endif
                        </div>

                        @if ($preview['banner']['title'] || $preview['banner']['text'] || $preview['banner']['cta'])
                            <div class="yc-landing-banner-text">
                                @if ($preview['banner']['title'])
                                    <h3 class="yc-app-headline">{{ $preview['banner']['title'] }}</h3>
                                @endif
                                @if ($preview['banner']['text'])
                                    <p class="yc-app-body">{{ $preview['banner']['text'] }}</p>
                                @endif
                                @if ($preview['banner']['cta'])
                                    <span class="yc-app-button">{{ $preview['banner']['cta'] }}</span>
                                @endif
                            </div>
                        @endif
                    </section>
                @endif

                @foreach ($preview['sections'] as $section)
                    @include('livewire.partials.preview-section', ['section' => $section, 'index' => $loop->index, 'preview' => $preview])
                @endforeach

                <section class="yc-app-section yc-landing-products" data-landing-part="products" data-yc-part="products">
                    @if ($preview['chips'] !== [])
                        <div class="yc-app-row yc-landing-chips">
                            @foreach ($preview['chips'] as $chip)
                                <span @class(['yc-landing-chip', 'yc-landing-chip-on' => $loop->first])>{{ $chip }}</span>
                            @endforeach
                        </div>
                    @endif

                    <div class="yc-landing-grid yc-app-pad">
                        @foreach ($preview['products'] as $product)
                            <div @class(['yc-app-card', 'yc-app-card-placeholder' => $preview['placeholder']])>
                                <div class="yc-app-media yc-app-ratio-product">
                                    @if ($product['image'])
                                        <img src="{{ $product['image'] }}" alt="" loading="lazy">
                                    @endif
                                    <span class="yc-landing-heart" aria-hidden="true">♡</span>
                                </div>
                                @if ($preview['placeholder'])
                                    <span class="yc-app-bar"></span>
                                    <span class="yc-app-bar yc-app-bar-short"></span>
                                @else
                                    @if ($product['brand'])
                                        <span class="yc-app-caption">{{ $product['brand'] }}</span>
                                    @endif
                                    <span class="yc-app-label">{{ $product['title'] }}</span>
                                    <span class="yc-app-price">
                                        @if ($product['compare_at'])
                                            <s>{{ $product['compare_at'] }}</s>
                                        @endif
                                        {{ $product['price'] }}
                                    </span>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    @if (! $preview['has_scope'])
                        <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Pick categories or brands to choose the products shown here.</p>
                    @elseif ($preview['placeholder'])
                        <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Sample cards: your store’s products couldn’t be loaded right now.</p>
                    @endif
                </section>
        </x-phone-frame>
    @endif

    {{-- Card 8.5: the controls sit under the phone, so the phone starts at the top of its column. --}}
    <div class="yc-preview-toolbar">
        <span class="yc-preview-caption">{{ $followsEditor ? 'Preview of your draft' : 'Preview' }}</span>

        @include('livewire.partials.preview-languages')
    </div>
</div>
