{{--
    Phone preview of a landing page (App\Livewire\LandingPagePreview), drawn like the app's landing page
    (card 8.9, yottocode-app landing_page_screen.dart): the app bar (back arrow and centred title; Grocery's
    dark title bar), the banner, the sections (shared with the Home screen preview), the category and brand
    chip rows (none picked, as the page opens) and the first products in two columns, or the app's
    "No products here yet". Layout and look live in public/css/phone-frame.css (.yc-landing-*).
--}}
@php($heart = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16.5 3c-1.7 0-3.4.8-4.5 2.1C10.9 3.8 9.2 3 7.5 3 4.4 3 2 5.4 2 8.5c0 3.8 3.4 6.9 8.6 11.5l1.4 1.3 1.4-1.3c5.2-4.7 8.6-7.8 8.6-11.5C22 5.4 19.6 3 16.5 3zm-4.4 15.6-.1.1-.1-.1C7.1 14.2 4 11.4 4 8.5 4 6.5 5.5 5 7.5 5c1.5 0 3 1 3.6 2.4h1.9C13.5 6 15 5 16.5 5c2 0 3.5 1.5 3.5 3.5 0 2.9-3.1 5.7-7.9 10.1z"/></svg>')
<div class="yc-preview yc-landing-preview">
    @if ($preview)
        @if ($preview['font_url'])
            <link rel="stylesheet" href="{{ $preview['font_url'] }}">
        @endif

        <x-phone-frame
                class="yc-landing{{ $preview['grocery'] ? ' yc-landing-grocery' : '' }}"
                dir="{{ $preview['dir'] }}"
                lang="{{ $preview['locale'] }}"
                data-preview-locale="{{ $preview['locale'] }}"
                data-products-from="{{ $preview['from'] }}"
                style="{{ $preview['style'] }}"
        >
                <div class="yc-landing-appbar" data-yc-part="page">
                    <svg class="yc-landing-back" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11H7.8l5.6-5.6L12 4l-8 8 8 8 1.4-1.4L7.8 13H20z"/></svg>
                    <span class="yc-landing-appbar-title">{{ $preview['title'] ?? '' }}</span>
                </div>

                @if ($preview['banner'])
                    <section class="yc-landing-banner" data-landing-part="banner" data-yc-part="banner">
                        <div class="yc-app-media yc-app-ratio-banner">
                            @if ($preview['banner']['image'])
                                <img src="{{ $preview['banner']['image'] }}" alt="" loading="lazy">
                            @endif
                        </div>

                        @if ($preview['banner']['title'] || $preview['banner']['text'] || $preview['banner']['cta'])
                            <div class="yc-landing-banner-text">
                                @if ($preview['banner']['title'])
                                    <h3 class="yc-landing-banner-title">{{ $preview['banner']['title'] }}</h3>
                                @endif
                                @if ($preview['banner']['text'])
                                    <p class="yc-landing-banner-body">{{ $preview['banner']['text'] }}</p>
                                @endif
                                @if ($preview['banner']['cta'])
                                    <span class="yc-landing-cta">{{ $preview['banner']['cta'] }}</span>
                                @endif
                            </div>
                        @endif
                    </section>
                @endif

                @if ($preview['sections'] !== [])
                    <div class="yc-landing-sections">
                        @foreach ($preview['sections'] as $section)
                            @include('livewire.partials.preview-section', ['section' => $section, 'index' => $loop->index, 'preview' => $preview])
                        @endforeach
                    </div>
                @endif

                <section class="yc-landing-products" data-landing-part="products" data-yc-part="products">
                    @if ($preview['chips']['categories'] !== [] || $preview['chips']['brands'] !== [])
                        <div class="yc-landing-chip-rows">
                            @foreach (['categories', 'brands'] as $row)
                                @if ($preview['chips'][$row] !== [])
                                    <div class="yc-landing-chips" data-chip-row="{{ $row }}">
                                        @foreach ($preview['chips'][$row] as $chip)
                                            <span class="yc-landing-chip">{{ $chip }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    @endif

                    @if ($preview['from'] === \App\Livewire\LandingPagePreview::FROM_NONE)
                        <div class="yc-landing-empty">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 2H4c-1 0-2 .9-2 2v3.01c0 .72.43 1.34 1 1.69V20c0 1.1 1.1 2 2 2h14c.9 0 2-.9 2-2V8.7c.57-.35 1-.97 1-1.69V4c0-1.1-1-2-2-2zm-1 18H5V9h14v11zm1-13H4V4h16v3zM9 12h6v2H9z"/></svg>
                            <p class="yc-landing-empty-title">{{ $preview['empty']['title'] }}</p>
                            <p class="yc-landing-empty-text">{{ $preview['empty']['text'] }}</p>
                        </div>
                    @else
                        <div class="yc-landing-grid">
                            @foreach ($preview['products'] as $product)
                                <div class="yc-landing-card" data-landing-product>
                                    <div class="yc-landing-card-media">
                                        @if ($product['image'])
                                            <img src="{{ $product['image'] }}" alt="" loading="lazy">
                                        @endif
                                        @if ($preview['grocery'])
                                            <span class="yc-landing-add" aria-hidden="true">+</span>
                                        @else
                                            <span class="yc-landing-heart">{!! $heart !!}</span>
                                        @endif
                                    </div>
                                    <span class="yc-landing-card-title">{{ $product['title'] }}</span>
                                    @if ($product['brand'] && ! $preview['grocery'])
                                        <span class="yc-landing-card-brand">{{ $product['brand'] }}</span>
                                    @endif
                                    <span class="yc-landing-card-prices">
                                        @if ($product['compare_at'])
                                            <s>{{ $product['compare_at'] }}</s>
                                        @endif
                                        <span class="yc-landing-card-price">{{ $product['price'] }}</span>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if ($preview['from'] === \App\Livewire\LandingPagePreview::FROM_NEWEST)
                        <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Your newest products, until you pick categories or brands for this page.</p>
                    @elseif ($preview['from'] === \App\Livewire\LandingPagePreview::FROM_SAMPLES)
                        <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Sample products: your store’s products can’t be loaded right now.</p>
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
