{{--
    Grocery basket (yottocode-app lib/Themes/grocery/screens/grocery_basket_view.dart): the Grocery header bar
    (search and the delivery line, no heart), "Basket (n)", line cards with the stepper (a bin at quantity 1), the coupon code field, the order summary, and the "Place Order" bar with the total in the
    theme's secondary colour. Needs $preview, $parts, $part and $w.
--}}
@include('components.branding-preview.grocery-header', ['heart' => false])
<h3 class="yc-app-title yc-grocery-title yc-app-pad">{{ str_replace(':count', (string) count($preview['bag']), $w['basket_title']) }}</h3>
<div class="yc-grocery-lines yc-app-pad">
    @foreach ($preview['bag'] as $line)
        <div class="yc-grocery-line">
            <div class="yc-app-media yc-app-ratio-logo">
                @if ($line['image'])
                    <img src="{{ $line['image'] }}" alt="" loading="lazy">
                @endif
            </div>
            <div class="yc-grocery-line-text">
                <span class="yc-app-label">{{ $line['title'] }}</span>
                @if ($line['option'])
                    <span class="yc-app-caption">{{ $line['values'][0] ?? '' }}</span>
                @endif
                <span class="yc-grocery-line-prices" dir="ltr">
                    <span class="yc-app-price"{!! $part($parts['price']) !!}>{{ $line['price'] }}</span>
                    @if ($line['compare_at'])
                        <s class="yc-app-caption">{{ $line['compare_at'] }}</s>
                    @endif
                </span>
            </div>
            <span class="yc-grocery-stepper" aria-hidden="true">
                {{-- QuantityStepper: a bin in place of "−" at quantity 1. --}}
                <svg class="yc-grocery-bin" viewBox="0 0 24 24"><path d="M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6v12zM8 9h8v10H8V9zm7.5-5-1-1h-5l-1 1H5v2h14V4h-3.5z"/></svg>
                <span>1</span><span>+</span>
            </span>
        </div>
    @endforeach
</div>
<h3 class="yc-app-title yc-grocery-title yc-app-pad">{{ $w['coupon_code'] }}</h3>
<div class="yc-grocery-coupon yc-app-pad">
    <span class="yc-grocery-coupon-field">{{ $w['enter_code'] }}</span>
    <span class="yc-app-label">{{ $w['apply_code'] }}</span>
</div>
<h3 class="yc-app-title yc-grocery-title yc-app-pad">{{ $w['order_summary'] }}</h3>
<div class="yc-grocery-summary yc-app-pad">
    <div class="yc-grocery-summary-row"><span>{{ $w['subtotal'] }}</span><span dir="ltr">{{ $preview['total'] }}</span></div>
    <div class="yc-grocery-summary-row"><span>{{ $w['delivery_fee'] }}</span><span>{{ $w['delivery_at_checkout'] }}</span></div>
</div>
@if ($preview['sample'])
    <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Sample products: your own products show here once your store can be read.</p>
@endif
{{-- The Place Order bar stays pinned above the tab bar, as in the app. --}}
<div class="yc-grocery-dock">
<div class="yc-grocery-bottom-bar">
    <span class="yc-grocery-cta"{!! $part($parts['secondary']) !!}>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8h-1V6A5 5 0 0 0 7 6v2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10a2 2 0 0 0-2-2zM9 6a3 3 0 0 1 6 0v2H9V6zm9 14H6V10h12v10z"/></svg>
        <span class="yc-grocery-cta-label">{{ $w['place_order'] }}</span>
        <span dir="ltr">{{ $preview['total'] }}</span>
    </span>
</div>
    @include('components.branding-preview.tab-bar', ['selected' => 'bag'])
</div>
