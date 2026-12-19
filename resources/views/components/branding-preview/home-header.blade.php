{{--
    The app's Home header, shared by the Branding phone (card 8.6) and the Top-level categories phone (card 8.7):
    Fashion's greeting, wishlist heart and search (home_app_bar.dart), or Grocery's search bar and delivery line
    (grocery_home_header.dart), then the top-level categories as tabs (main_category_selector.dart: one row split
    between them all, the first selected). The tabs are always drawn and shown only for a Home screen per
    top-level category, so the sign-up step can show or hide them as the client answers ([data-yc-home-tabs]).
    Needs $preview (BrandingPreview::homeHeader()), $w, $parts and $part.
--}}
@if ($preview['header'] === 'grocery')
    @include('components.branding-preview.grocery-header', ['heart' => true])
    @include('components.branding-preview.category-tabs')
@else
    <div class="yc-brand-home-head">
        <div class="yc-brand-greeting">
            <span class="yc-app-headline"><span class="yc-brand-greeting-prefix">{{ $w['greeting_prefix'] }}</span>{{ $w[$preview['greeting']] }}</span>
            <svg class="yc-brand-heart" viewBox="0 0 24 24" aria-hidden="true"><path d="M16.5 3c-1.7 0-3.4.8-4.5 2.1C10.9 3.8 9.2 3 7.5 3 4.4 3 2 5.4 2 8.5c0 3.8 3.4 6.9 8.6 11.5l1.4 1.3 1.4-1.3c5.2-4.7 8.6-7.8 8.6-11.5C22 5.4 19.6 3 16.5 3zm-4.4 15.6-.1.1-.1-.1C7.1 14.2 4 11.4 4 8.5 4 6.5 5.5 5 7.5 5c1.5 0 3 1 3.6 2.4h1.9C13.5 6 15 5 16.5 5c2 0 3.5 1.5 3.5 3.5 0 2.9-3.1 5.7-7.9 10.1z"/></svg>
        </div>
        <span class="yc-brand-search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15.5 14h-.8l-.3-.3A6.5 6.5 0 1 0 9.5 16a6.5 6.5 0 0 0 4.2-1.6l.3.3v.8l5 5 1.5-1.5-5-5zm-6 0A4.5 4.5 0 1 1 14 9.5 4.5 4.5 0 0 1 9.5 14z"/></svg>
            <span>{{ $w['search'] }}</span>
        </span>
        @include('components.branding-preview.category-tabs')
    </div>
@endif
