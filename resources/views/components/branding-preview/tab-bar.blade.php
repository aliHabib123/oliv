{{--
    The app's bottom tab bar in the Branding phone (card 8.6); the selected tab takes the theme's selected-tab
    colour. Fashion: Home, Categories, Favorites, Bag, More (app_bottom_navigation_bar.dart). Grocery: Home,
    Categories, Basket, Wishlist, More on the surface colour (grocery_bottom_nav.dart). Needs $preview, $w,
    $parts, $part and $selected ('home' or 'bag').
--}}
@php
    $grocery = $preview['grocery'];
    $items = $grocery
        ? ['home' => $w['tab_home'], 'categories' => $w['tab_categories'], 'bag' => $w['tab_basket'], 'favorites' => $w['tab_wishlist'], 'more' => $w['tab_more']]
        : ['home' => $w['tab_home'], 'categories' => $w['tab_categories'], 'favorites' => $w['tab_favorites'], 'bag' => $w['tab_bag'], 'more' => $w['tab_more']];
@endphp
<nav @class(['yc-brand-tabbar', 'yc-brand-tabbar-grocery' => $grocery]) aria-hidden="true">
    @foreach ($items as $tab => $label)
        <span @class(['yc-brand-tab', 'yc-brand-tab-on' => $tab === $selected]) data-tab="{{ $tab }}" @if ($tab === $selected) {!! $part($parts['selected_tab']) !!} @endif>
            <svg viewBox="0 0 24 24">
                @switch($tab)
                    @case('home')<path d="M12 3 2 11.5h3V21h5.5v-6h3v6H19v-9.5h3z"/>@break
                    @case('categories')<path d="M4 4h7v7H4zm9 0h7v7h-7zM4 13h7v7H4zm9 0h7v7h-7z"/>@break
                    @case('favorites')<path d="M12 21.3 10.6 20C5.4 15.4 2 12.3 2 8.5 2 5.4 4.4 3 7.5 3c1.7 0 3.4.8 4.5 2.1C13.1 3.8 14.8 3 16.5 3 19.6 3 22 5.4 22 8.5c0 3.8-3.4 6.9-8.6 11.5z"/>@break
                    @case('bag')
                        @if ($grocery)
                            <path d="M7 18a2 2 0 1 0 0 4 2 2 0 0 0 0-4zM1 2v2h2l3.6 7.6L5.2 14A2 2 0 0 0 7 17h12v-2H7.4a.25.25 0 0 1-.2-.4L8.1 13h7.5a2 2 0 0 0 1.7-1l3.6-6.5A1 1 0 0 0 20 4H5.2l-.9-2H1zm16 16a2 2 0 1 0 0 4 2 2 0 0 0 0-4z"/>
                        @else
                            <path d="M18 7h-2a4 4 0 0 0-8 0H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2zm-6-2a2 2 0 0 1 2 2h-4a2 2 0 0 1 2-2z"/>
                        @endif
                        @break
                    @default<path d="M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z"/>
                @endswitch
            </svg>
            <span>{{ $label }}</span>
        </span>
    @endforeach
</nav>
