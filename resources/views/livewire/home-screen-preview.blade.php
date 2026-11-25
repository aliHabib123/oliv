{{--
    Phone preview of a home tab (App\Livewire\HomeScreenPreview). Layout and look live in
    the admin theme (.yc-preview / .yc-phone / .yc-app-*); the client's theme tokens arrive
    as CSS custom properties on the screen element only.
--}}
<div class="yc-preview">
    <div class="yc-preview-toolbar">
        <span class="yc-preview-caption">{{ $followsEditor ? 'Preview of your draft' : 'Preview' }}</span>

        <div class="yc-preview-locale" role="group" aria-label="Preview language">
            <button type="button" wire:click="setLocale('en')" aria-pressed="{{ $locale === 'en' ? 'true' : 'false' }}" @class(['yc-preview-locale-on' => $locale === 'en'])>English</button>
            <button type="button" wire:click="setLocale('ar')" aria-pressed="{{ $locale === 'ar' ? 'true' : 'false' }}" @class(['yc-preview-locale-on' => $locale === 'ar']) lang="ar">العربية</button>
        </div>
    </div>

    @if ($followsEditor)
        <div class="yc-preview-at">
            <label class="yc-preview-at-label" for="yc-preview-at">Preview at</label>
            <input
                id="yc-preview-at"
                type="datetime-local"
                class="yc-preview-at-input"
                wire:model.live.debounce.400ms="previewAt"
                aria-describedby="yc-preview-at-hint"
            >
            @if ($previewingLater)
                <button type="button" class="yc-preview-at-now" wire:click="previewNow">Back to now</button>
            @endif
            <p class="yc-preview-at-hint" id="yc-preview-at-hint">
                {{ $previewingLater ? 'Showing what shoppers see on '.$previewAtLabel.'.' : 'Showing what shoppers see now.' }}
                Times in {{ $timezoneLabel }}.
            </p>
        </div>
    @endif

    @if ($preview)
        @if ($preview['font_url'])
            <link rel="stylesheet" href="{{ $preview['font_url'] }}">
        @endif

        <div class="yc-phone">
            <div class="yc-phone-notch" aria-hidden="true"></div>

            <div
                class="yc-phone-screen"
                dir="{{ $preview['dir'] }}"
                lang="{{ $preview['locale'] }}"
                data-preview-locale="{{ $preview['locale'] }}"
                style="{{ $preview['style'] }}"
            >
                @forelse ($preview['sections'] as $section)
                    @php($data = $section['data'])

                    <section
                        wire:key="preview-{{ $section['id'] ?? $loop->index }}"
                        data-section-type="{{ $section['type'] }}"
                        @class([
                            'yc-app-section',
                            'yc-app-' . str_replace('_', '-', $section['type']),
                            'yc-app-section-muted' => $section['state'] !== null,
                        ])
                    >
                        @if ($section['note'])
                            <p class="yc-app-note" dir="ltr" lang="en">{{ $section['label'] }} · {{ $section['note'] }}</p>
                        @endif

                        @switch($section['type'])
                            @case('announcement_bar')
                                <div class="yc-app-announcement">
                                    <span>{{ $data['messages'][0] ?? '' }}</span>
                                    @if (count($data['messages']) > 1)
                                        <span class="yc-app-count">1/{{ count($data['messages']) }}</span>
                                    @endif
                                </div>
                                @break

                            @case('hero')
                                @php($slide = $data['slides'][0] ?? ['image' => null, 'badge' => null, 'title' => null, 'subtitle' => null, 'cta' => null])
                                <div @class(['yc-app-hero', 'yc-app-hero-peek' => $data['style'] === 'peek'])>
                                    <div class="yc-app-media yc-app-ratio-hero">
                                        @if ($slide['image'])
                                            <img src="{{ $slide['image'] }}" alt="" loading="lazy">
                                        @endif
                                    </div>

                                    @if ($slide['badge'] || $slide['title'] || $slide['subtitle'] || $slide['cta'])
                                        <div class="yc-app-hero-text">
                                            @if ($slide['badge'])
                                                <span class="yc-app-badge">{{ $slide['badge'] }}</span>
                                            @endif
                                            @if ($slide['title'])
                                                <h3 class="yc-app-headline">{{ $slide['title'] }}</h3>
                                            @endif
                                            @if ($slide['subtitle'])
                                                <p class="yc-app-body">{{ $slide['subtitle'] }}</p>
                                            @endif
                                            @if ($slide['cta'])
                                                <span class="yc-app-button">{{ $slide['cta'] }}</span>
                                            @endif
                                        </div>
                                    @endif

                                    @if ($data['style'] === 'peek' && count($data['slides']) > 1)
                                        <div class="yc-app-media yc-app-ratio-hero yc-app-hero-next" aria-hidden="true">
                                            @if ($data['slides'][1]['image'])
                                                <img src="{{ $data['slides'][1]['image'] }}" alt="" loading="lazy">
                                            @endif
                                        </div>
                                    @endif
                                </div>

                                @if (count($data['slides']) > 1)
                                    <div class="yc-app-dots" aria-label="{{ count($data['slides']) }} slides">
                                        @foreach ($data['slides'] as $dot)
                                            <span @class(['yc-app-dot', 'yc-app-dot-on' => $loop->first])></span>
                                        @endforeach
                                    </div>
                                @endif
                                @break

                            @case('shop_by_category')
                            @case('shop_by_brand')
                                @if ($data['title'])
                                    <h3 class="yc-app-title yc-app-pad">{{ $data['title'] }}</h3>
                                @endif

                                <div @class([
                                    'yc-app-row' => $data['layout'] === 'carousel',
                                    'yc-app-grid yc-app-pad' => $data['layout'] === 'grid',
                                    'yc-app-grid-cols-3' => $data['layout'] === 'grid' && $data['columns'] === 3,
                                ]) data-layout="{{ $data['layout'] }}">
                                    @foreach (array_slice($data['items'], 0, $data['layout'] === 'grid' ? 12 : 8) as $item)
                                        <div @class(['yc-app-tile', 'yc-app-tile-logo' => $section['type'] === 'shop_by_brand'])>
                                            <div @class(['yc-app-media', $section['type'] === 'shop_by_brand' ? 'yc-app-ratio-logo' : 'yc-app-ratio-tile'])>
                                                @if ($item['image'])
                                                    <img src="{{ $item['image'] }}" alt="" loading="lazy">
                                                @else
                                                    <span class="yc-app-media-text">{{ $item['title'] }}</span>
                                                @endif
                                            </div>
                                            <span class="yc-app-label">{{ $item['title'] }}</span>
                                        </div>
                                    @endforeach

                                    @if ($data['view_all'])
                                        <div class="yc-app-tile yc-app-tile-view-all">
                                            <div class="yc-app-media yc-app-ratio-tile">
                                                <span class="yc-app-media-text">{{ $preview['locale'] === 'ar' ? 'عرض الكل' : 'View all' }}</span>
                                            </div>
                                        </div>
                                    @endif
                                </div>
                                @break

                            @case('tile_rail')
                                @if ($data['title'] || $data['see_all'])
                                    <div class="yc-app-rail-head yc-app-pad">
                                        <h3 class="yc-app-title">{{ $data['title'] }}</h3>
                                        @if ($data['see_all'])
                                            <span class="yc-app-link">{{ $preview['locale'] === 'ar' ? 'عرض الكل' : 'See all' }}</span>
                                        @endif
                                    </div>
                                @endif

                                <div class="yc-app-row" data-label-style="{{ $data['label_style'] }}">
                                    @foreach ($data['items'] as $item)
                                        <div class="yc-app-tile yc-app-tile-rail">
                                            <div class="yc-app-media yc-app-ratio-tile-portrait">
                                                @if ($item['image'])
                                                    <img src="{{ $item['image'] }}" alt="" loading="lazy">
                                                @endif
                                                @if ($item['title'] && $data['label_style'] === 'bar')
                                                    <span class="yc-app-tile-bar">{{ $item['title'] }}</span>
                                                @endif
                                            </div>
                                            @if ($item['title'] && $data['label_style'] === 'below')
                                                <span class="yc-app-label">{{ $item['title'] }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                @break

                            @case('banner_grid')
                                @if ($data['title'] || $data['see_all'])
                                    <div class="yc-app-rail-head yc-app-pad">
                                        <h3 class="yc-app-title">{{ $data['title'] }}</h3>
                                        @if ($data['see_all'])
                                            <span class="yc-app-link">{{ $preview['locale'] === 'ar' ? 'عرض الكل' : 'See all' }}</span>
                                        @endif
                                    </div>
                                @endif

                                <div class="yc-app-banner-grid yc-app-pad yc-app-gap-{{ $data['gap'] }}">
                                    @foreach ($data['rows'] as $row)
                                        <div class="yc-app-banner-row">
                                            @foreach ($row['items'] as $item)
                                                <div class="yc-app-banner-cell yc-app-flex-{{ $item['flex'] }}">
                                                    <div class="yc-app-media yc-app-ratio-{{ $row['ratio'] }}">
                                                        @if ($item['image'])
                                                            <img src="{{ $item['image'] }}" alt="" loading="lazy">
                                                        @endif
                                                    </div>
                                                    @if ($item['title'])
                                                        <span class="yc-app-label">{{ $item['title'] }}</span>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                                @break

                            @case('product_rail')
                                <div @class(['yc-app-rail', 'yc-app-rail-sale' => $data['background'] === 'sale_surface'])>
                                <div class="yc-app-rail-head yc-app-pad">
                                    <h3 class="yc-app-title">
                                        {{ $data['title'] }}
                                        @if ($data['countdown'])
                                            <span class="yc-app-countdown" dir="ltr">{{ $data['countdown'] }}</span>
                                        @endif
                                    </h3>
                                    @if ($data['see_all'])
                                        <span class="yc-app-link">{{ $preview['locale'] === 'ar' ? 'عرض الكل' : 'See all' }}</span>
                                    @endif
                                </div>

                                <div class="yc-app-row" data-layout="{{ $data['layout'] }}">
                                    @foreach ($data['products'] as $product)
                                        <div @class(['yc-app-card', 'yc-app-card-compact' => $data['layout'] === 'compact', 'yc-app-card-placeholder' => $data['placeholder']])>
                                            <div class="yc-app-media yc-app-ratio-tile">
                                                @if ($product['image'])
                                                    <img src="{{ $product['image'] }}" alt="" loading="lazy">
                                                @endif
                                            </div>
                                            @if ($data['placeholder'])
                                                <span class="yc-app-bar"></span>
                                                <span class="yc-app-bar yc-app-bar-short"></span>
                                            @else
                                                @if ($product['brand'])
                                                    <span class="yc-app-caption">{{ $product['brand'] }}</span>
                                                @endif
                                                <span class="yc-app-label">{{ $product['title'] }}</span>
                                                @if ($data['layout'] === 'compact')
                                                    <span class="yc-app-add" aria-hidden="true">+</span>
                                                @endif
                                                <span class="yc-app-price">
                                                    {{ $product['price'] }}
                                                    @if ($product['compare_at'])
                                                        <s>{{ $product['compare_at'] }}</s>
                                                    @endif
                                                </span>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>

                                @if ($data['placeholder'])
                                    <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Sample cards: your store’s products couldn’t be loaded for this row.</p>
                                @endif
                                </div>
                                @break

                            @case('promo_banner')
                                <div class="yc-app-promo">
                                    <div class="yc-app-media yc-app-ratio-banner">
                                        @if ($data['image'])
                                            <img src="{{ $data['image'] }}" alt="" loading="lazy">
                                        @endif
                                    </div>

                                    @if ($data['title'] || $data['text'] || $data['cta'])
                                        <div class="yc-app-promo-text">
                                            @if ($data['title'])
                                                <h3 class="yc-app-title">{{ $data['title'] }}</h3>
                                            @endif
                                            @if ($data['text'])
                                                <p class="yc-app-body">{{ $data['text'] }}</p>
                                            @endif
                                            @if ($data['cta'])
                                                <span class="yc-app-link">{{ $data['cta'] }}</span>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                                @break

                            @case('banner_pair')
                                <div class="yc-app-pair yc-app-pad">
                                    @foreach ($data['items'] as $item)
                                        <div class="yc-app-pair-item">
                                            <div class="yc-app-media yc-app-ratio-banner-half">
                                                @if ($item['image'])
                                                    <img src="{{ $item['image'] }}" alt="" loading="lazy">
                                                @endif
                                            </div>
                                            @if ($item['title'])
                                                <span class="yc-app-label">{{ $item['title'] }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                @break
                        @endswitch
                    </section>
                @empty
                    <p class="yc-app-empty" dir="ltr" lang="en">No sections yet. Add one to see it here.</p>
                @endforelse
            </div>
        </div>
    @endif
</div>
