@php
    /** @var \App\Models\Theme $theme */
    /** @var array{primary_color?: string, secondary_color?: string} $brand  the client's brand colours, drawn over the template */
    $screen = app(\App\Services\Home\HomePreview::class)->themeScreen($theme, 'en', $brand ?? []);
@endphp

{{-- Sample home screen in this template (placeholder content). --}}
@if ($screen['font_url'])
    <link rel="stylesheet" href="{{ $screen['font_url'] }}">
@endif
<x-phone-frame size="sm" frame-class="yc-phone-sample" :inert="true" dir="{{ $screen['dir'] }}" style="{{ $screen['style'] }}">
        <div class="yc-app-announcement"><span>Free delivery on your first order</span></div>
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
                @foreach (['One', 'Two', 'Three', 'Four'] as $tile)
                    <div class="yc-app-tile yc-app-tile-category">
                        <div class="yc-app-media yc-app-ratio-tile">
                            <div class="yc-app-tile-over">
                                <span class="yc-app-headline">Category</span>
                                <span class="yc-app-label yc-app-shop">Shop</span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="yc-app-section">
            <h3 class="yc-app-title yc-app-pad">New in</h3>
            <div class="yc-app-row">
                @foreach (range(1, 3) as $card)
                    <div class="yc-app-card">
                        <div class="yc-app-media yc-app-ratio-product"></div>
                        <div class="yc-app-bar"></div>
                        <div class="yc-app-bar yc-app-bar-short"></div>
                    </div>
                @endforeach
            </div>
        </div>
</x-phone-frame>
