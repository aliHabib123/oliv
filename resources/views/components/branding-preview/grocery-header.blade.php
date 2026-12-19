{{--
    Grocery's header bar on the app-bar colour (yottocode-app grocery_home_header.dart on Home, GroceryHeader in
    grocery_screen_widgets.dart on the basket): the search field, the wishlist heart on Home only ($heart), then
    the delivery line when the client set one. Needs $preview, $parts, $part, $w and $heart.
--}}
<div class="yc-brand-grocery-bar"{!! $part($parts['app_bar'] ?? null) !!}>
    <span class="yc-brand-search yc-brand-search-grocery">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15.5 14h-.8l-.3-.3A6.5 6.5 0 1 0 9.5 16a6.5 6.5 0 0 0 4.2-1.6l.3.3v.8l5 5 1.5-1.5-5-5zm-6 0A4.5 4.5 0 1 1 14 9.5 4.5 4.5 0 0 1 9.5 14z"/></svg>
        <span>{{ $w['grocery_search'] }}</span>
    </span>
    @if ($heart)
        <svg class="yc-brand-heart" viewBox="0 0 24 24" aria-hidden="true"><path d="M16.5 3c-1.7 0-3.4.8-4.5 2.1C10.9 3.8 9.2 3 7.5 3 4.4 3 2 5.4 2 8.5c0 3.8 3.4 6.9 8.6 11.5l1.4 1.3 1.4-1.3c5.2-4.7 8.6-7.8 8.6-11.5C22 5.4 19.6 3 16.5 3zm-4.4 15.6-.1.1-.1-.1C7.1 14.2 4 11.4 4 8.5 4 6.5 5.5 5 7.5 5c1.5 0 3 1 3.6 2.4h1.9C13.5 6 15 5 16.5 5c2 0 3.5 1.5 3.5 3.5 0 2.9-3.1 5.7-7.9 10.1z"/></svg>
    @endif
</div>
@if ($preview['eta'])
    <p class="yc-brand-eta yc-app-label">{{ $preview['eta'] }}</p>
@endif
