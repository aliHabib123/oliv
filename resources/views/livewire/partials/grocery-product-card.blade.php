{{--
    Card 8.16: Grocery's product card as the app draws it (yottocode-app grocery_product_card.dart), shared by the
    Home and Branding product rows and the landing page grid. A white card in the theme's card shadow; the picture
    fitted inside at the theme's product ratio with the discount label (start), the heart (end) and the "+" button
    (bottom end); then the name (two lines), the "origin • pack size" line, the price and the old price.
    Needs $product (CatalogLookup::productCard()) and $words (HomePreview::words()); $placeholder draws grey bars
    instead of the text; $colorPart (Branding) marks the parts that follow a brand colour. Styles: public/css/phone-frame.css (.yc-grocery-card*).
--}}
@php($placeholder ??= false)
@php($colorPart ??= fn (string $role): string => '')
<div @class(['yc-grocery-card', 'yc-grocery-card-placeholder' => $placeholder]) data-grocery-card>
    <div class="yc-grocery-card-media">
        @if ($product['image'] ?? null)
            <img src="{{ $product['image'] }}" alt="" loading="lazy">
        @endif
        @if (! $placeholder && ($product['off'] ?? null))
            <span class="yc-grocery-card-off">{{ $product['off'] }}{{ $words['grocery_percent_off'] }}</span>
        @endif
        <span class="yc-grocery-card-heart" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M16.5 3c-1.7 0-3.4.8-4.5 2.1C10.9 3.8 9.2 3 7.5 3 4.4 3 2 5.4 2 8.5c0 3.8 3.4 6.9 8.6 11.5l1.4 1.3 1.4-1.3c5.2-4.7 8.6-7.8 8.6-11.5C22 5.4 19.6 3 16.5 3zm-4.4 15.6-.1.1-.1-.1C7.1 14.2 4 11.4 4 8.5 4 6.5 5.5 5 7.5 5c1.5 0 3 1 3.6 2.4h1.9C13.5 6 15 5 16.5 5c2 0 3.5 1.5 3.5 3.5 0 2.9-3.1 5.7-7.9 10.1z"/></svg></span>
        <span class="yc-grocery-card-add" aria-hidden="true"{!! $colorPart('button') !!}><svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg></span>
    </div>
    <div class="yc-grocery-card-info">
        @if ($placeholder)
            <span class="yc-app-bar"></span>
            <span class="yc-app-bar yc-app-bar-short"></span>
        @else
            <span class="yc-grocery-card-name">{{ $product['title'] }}</span>
            @if ($product['unit'] ?? null)
                <span class="yc-grocery-card-unit"><bdi>{{ $product['unit'] }}</bdi></span>
            @endif
            <span class="yc-grocery-card-price"{!! $colorPart('price') !!}>{{ $product['price'] }}</span>
            @if ($product['compare_at'])
                <s class="yc-grocery-card-was">{{ $product['compare_at'] }}</s>
            @endif
        @endif
    </div>
</div>
