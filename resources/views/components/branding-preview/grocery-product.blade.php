{{--
    Grocery product page (yottocode-app lib/Themes/grocery/screens/grocery_pdp_view.dart): picture with back,
    share and heart buttons, brand, name, the price with its currency small ("AED 12.75" reads the same in both
    languages), old price and "% Off", the description (3 lines, Read More past 120 characters), options as chips, and the sticky "Add to Basket" bar.
    Needs $product, $preview, $parts, $part and $w.
--}}
@php
    [$currency, $amount] = array_pad(explode(' ', (string) $product['price'], 2), 2, '');
@endphp
<div class="yc-grocery-pdp-media">
    <div class="yc-app-media yc-app-ratio-product">
        @if ($product['image'])
            <img src="{{ $product['image'] }}" alt="" loading="lazy">
        @endif
    </div>
    <div class="yc-grocery-pdp-buttons" aria-hidden="true">
        <svg class="yc-grocery-back" viewBox="0 0 24 24"><path d="M20 11H7.8l5.6-5.6L12 4l-8 8 8 8 1.4-1.4L7.8 13H20z"/></svg>
        <span class="yc-grocery-round"><svg viewBox="0 0 24 24"><path d="M18 16.1c-.8 0-1.4.3-2 .8l-7.1-4.2c.1-.2.1-.5.1-.7s0-.5-.1-.7L16 7.2c.5.5 1.2.8 2 .8 1.7 0 3-1.3 3-3s-1.3-3-3-3-3 1.3-3 3c0 .2 0 .5.1.7L8 9.8C7.5 9.3 6.8 9 6 9c-1.7 0-3 1.3-3 3s1.3 3 3 3c.8 0 1.5-.3 2-.8l7.1 4.2c-.1.2-.1.4-.1.6 0 1.6 1.3 2.9 2.9 2.9s2.9-1.3 2.9-2.9-1.2-2.9-2.8-2.9z"/></svg></span>
        <span class="yc-grocery-round"><svg viewBox="0 0 24 24"><path d="M16.5 3c-1.7 0-3.4.8-4.5 2.1C10.9 3.8 9.2 3 7.5 3 4.4 3 2 5.4 2 8.5c0 3.8 3.4 6.9 8.6 11.5l1.4 1.3 1.4-1.3c5.2-4.7 8.6-7.8 8.6-11.5C22 5.4 19.6 3 16.5 3zm-4.4 15.6-.1.1-.1-.1C7.1 14.2 4 11.4 4 8.5 4 6.5 5.5 5 7.5 5c1.5 0 3 1 3.6 2.4h1.9C13.5 6 15 5 16.5 5c2 0 3.5 1.5 3.5 3.5 0 2.9-3.1 5.7-7.9 10.1z"/></svg></span>
    </div>
</div>
<div class="yc-grocery-dots" aria-hidden="true"><span class="yc-grocery-dot yc-grocery-dot-on"></span><span class="yc-grocery-dot"></span></div>
<div class="yc-grocery-pdp-info yc-app-pad">
    @if ($product['brand'])
        <span class="yc-app-label yc-grocery-muted">{{ $product['brand'] }}</span>
    @endif
    <h3 class="yc-app-headline">{{ $product['title'] }}</h3>
    <p class="yc-grocery-price" dir="ltr">
        <span class="yc-app-price yc-grocery-price-now"{!! $part($parts['price']) !!}><span class="yc-grocery-price-currency">{{ $currency }} </span>{{ $amount }}</span>
        @if ($product['compare_at'])
            <s class="yc-app-label">{{ $product['compare_at'] }}</s>
        @endif
    </p>
    @if ($preview['off'])
        <span class="yc-grocery-off">{{ $preview['off'] }}{{ $w['grocery_percent_off'] }}</span>
    @endif
    {{-- The description, three lines at most; Read More only past 120 characters (grocery_pdp_view.dart). --}}
    @if (filled($product['description'] ?? null))
        <p class="yc-app-body yc-grocery-description">{{ $product['description'] }}</p>
        @if (mb_strlen($product['description']) > 120)
            <span class="yc-app-label yc-grocery-link">{{ $w['read_more'] }}</span>
        @endif
    @endif
</div>
@if ($product['option'] && count($product['values']) > 1)
    <div class="yc-grocery-options yc-app-pad">
        <span class="yc-app-label">{{ $product['option'] }}</span>
        <div class="yc-grocery-chips">
            @foreach ($product['values'] as $value)
                <span @class(['yc-grocery-chip', 'yc-grocery-chip-on' => $loop->first]) @if ($loop->first) {!! $part($parts['selected_tab']) !!} @endif>{{ $value }}</span>
            @endforeach
        </div>
    </div>
@endif
@if ($preview['sample'])
    <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Sample product: your own products show here once your store can be read.</p>
@endif
<div class="yc-grocery-bottom-bar">
    <span class="yc-grocery-button"{!! $part($parts['button']) !!}>{{ $w['add_to_basket'] }}</span>
</div>
