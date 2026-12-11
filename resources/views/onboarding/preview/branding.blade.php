{{-- Branding step: the app's start screen with the name, logo and colours the form holds. --}}
<x-wizard-phone kind="branding" :screen="$screen" label="How it looks in your app">
    <div class="yc-app-topbar">
        <span class="yc-app-topbar-logo">
            <img data-wz="logo" src="{{ $logoUrl }}" alt="" @if (! $logoUrl) hidden @endif>
        </span>
        <span class="yc-app-title yc-app-topbar-name" data-wz="name">{{ filled($appName) ? $appName : 'Your app' }}</span>
    </div>
    <div class="yc-app-hero">
        <div class="yc-app-media yc-app-ratio-hero"></div>
        <div class="yc-app-hero-text">
            <h3 class="yc-app-headline">New season</h3>
            <span class="yc-app-button">Shop now</span>
        </div>
    </div>
    <div class="yc-app-section">
        <h3 class="yc-app-title yc-app-pad">Shop by category</h3>
        <div class="yc-app-row">
            @foreach (['Women', 'Men', 'Kids'] as $tile)
                <div class="yc-app-tile yc-app-tile-category">
                    <div class="yc-app-media yc-app-ratio-tile">
                        <div class="yc-app-tile-over">
                            <span class="yc-app-headline">{{ $tile }}</span>
                            <span class="yc-app-label yc-app-shop">Shop</span>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</x-wizard-phone>
