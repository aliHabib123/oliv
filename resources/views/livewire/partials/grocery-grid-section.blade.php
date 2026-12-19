{{--
    Card 8.16: Grocery's Shop by category and Shop by brand (yottocode-app grocery_category_section.dart and
    grocery_banner_sections.dart), included by preview-section with its $section, $data and $preview.
    Categories: white tiles (large radius) with the picture fitted inside and the name under them, in a row
    (carousel) or four columns; in three columns, white cards at the theme's wide tile ratio with the name inside.
    "View all" adds a last tile with an arrow. Brands: white logo cards in three columns, no name under them (the
    name inside when there is no logo). Styles: public/css/phone-frame.css (.yc-grocery-category*, .yc-grocery-brand*).
--}}
@php($brands = $section['type'] === 'shop_by_brand')
@php($cards = ! $brands && $data['layout'] === 'grid' && $data['columns'] === 3)
@php($arrow = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4l-1.41 1.41L16.17 11H4v2h12.17l-5.58 5.59L12 20l8-8z"/></svg>')

@if ($data['title'])
    <h3 class="yc-app-title yc-app-pad">{{ $data['title'] }}</h3>
@endif

@if ($brands)
    <div class="yc-grocery-brands yc-app-pad" data-layout="grid">
        @foreach (array_slice($data['items'], 0, 12) as $item)
            <div class="yc-grocery-brand">
                @if ($item['image'])
                    <img src="{{ $item['image'] }}" alt="{{ $item['title'] }}" loading="lazy">
                @else
                    <span class="yc-grocery-brand-name">{{ $item['title'] }}</span>
                @endif
            </div>
        @endforeach
    </div>
@else
    <div @class([
        'yc-grocery-categories',
        'yc-app-row' => $data['layout'] === 'carousel',
        'yc-grocery-categories-grid yc-app-pad' => $data['layout'] === 'grid',
        'yc-grocery-categories-cards' => $cards,
    ]) data-layout="{{ $data['layout'] }}" data-columns="{{ $data['layout'] === 'grid' ? $data['columns'] : '' }}">
        @foreach (array_slice($data['items'], 0, $data['layout'] === 'grid' ? 12 : 8) as $item)
            <div @class(['yc-grocery-category', 'yc-grocery-category-card' => $cards])>
                <div class="yc-grocery-category-media">
                    @if ($item['image'])
                        <img src="{{ $item['image'] }}" alt="" loading="lazy">
                    @endif
                    @if ($cards)
                        <span class="yc-grocery-category-name">{{ $item['title'] }}</span>
                    @endif
                </div>
                @unless ($cards)
                    <span class="yc-grocery-category-name">{{ $item['title'] }}</span>
                @endunless
            </div>
        @endforeach

        @if ($data['view_all'])
            <div @class(['yc-grocery-category', 'yc-grocery-category-card' => $cards, 'yc-grocery-category-all'])>
                <div class="yc-grocery-category-media">
                    <span class="yc-grocery-category-arrow">{!! $arrow !!}</span>
                    @if ($cards)
                        <span class="yc-grocery-category-name">{{ $preview['words']['view_all_categories'] }}</span>
                    @endif
                </div>
                @unless ($cards)
                    <span class="yc-grocery-category-name">{{ $preview['words']['view_all_categories'] }}</span>
                @endunless
            </div>
        @endif
    </div>
@endif
