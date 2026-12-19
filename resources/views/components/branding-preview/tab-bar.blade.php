{{-- The app's bottom tab bar in the Branding phone (card 8.6); the selected tab takes the theme's selected-tab colour. Needs $tabs, $parts, $part and $selected. --}}
<nav class="yc-brand-tabbar" aria-hidden="true">
    @foreach ($tabs as $tab => $label)
        <span @class(['yc-brand-tab', 'yc-brand-tab-on' => $tab === $selected]) @if ($tab === $selected) {!! $part($parts['selected_tab']) !!} @endif>
            <svg viewBox="0 0 24 24">
                @switch($tab)
                    @case('home')<path d="M12 3 2 11.5h3V21h5.5v-6h3v6H19v-9.5h3z"/>@break
                    @case('categories')<path d="M4 4h7v7H4zm9 0h7v7h-7zM4 13h7v7H4zm9 0h7v7h-7z"/>@break
                    @case('favorites')<path d="M12 21.3 10.6 20C5.4 15.4 2 12.3 2 8.5 2 5.4 4.4 3 7.5 3c1.7 0 3.4.8 4.5 2.1C13.1 3.8 14.8 3 16.5 3 19.6 3 22 5.4 22 8.5c0 3.8-3.4 6.9-8.6 11.5z"/>@break
                    @case('bag')<path d="M18 7h-2a4 4 0 0 0-8 0H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2zm-6-2a2 2 0 0 1 2 2h-4a2 2 0 0 1 2-2z"/>@break
                    @default<path d="M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z"/>
                @endswitch
            </svg>
            <span>{{ $label }}</span>
        </span>
    @endforeach
</nav>
