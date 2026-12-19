@props([
    // App\Services\Branding\BrandingPreview::build()
    'preview',
])
{{--
    Card 8.6: the Branding phone, shared by the sign-up Branding step and the Branding page. One phone,
    five views (Home, Product, Cart, Sign in, App icon) switched by the control under it, each drawn as the
    app draws it, in the theme's own version (Fashion, or Grocery's Home header, product page, basket and tab
    bar): the logo only where the app shows it (Sign in, in its own colours like the app's DynamicLogo), the
    app name under the icon. The app's words come in the client's language ($w). Which view shows is kept
    on <html> (public/js/branding-preview.js), outside every Livewire component, so a re-render of the
    form keeps it; without the script the phone shows Home. Parts carry the linked-editing keys of the
    fields that change them (card 8.5): app-name, logo, color-primary, color-secondary, app-icon, splash.
    Drawing: public/css/phone-frame.css (.yc-app-*, .yc-brand-*, .yc-ios-*).
--}}
@php
    $screen = $preview['screen'];
    $parts = $preview['parts'];
    $name = $preview['app_name'] ?? 'Your app';
    $part = fn (?string $key): string => filled($key) ? ' data-yc-part="'.e($key).'"' : '';
    $w = $preview['words'];
    $product = $preview['products'][0] ?? null;

    $generic = [
        ['Photos', 'photos'], ['Camera', 'camera'], ['Maps', 'maps'], ['Weather', 'weather'],
        ['Mail', 'mail'], null, ['Clock', 'clock'], ['Notes', 'notes'],
    ];
    $dock = ['phone', 'safari', 'messages', 'music'];
@endphp
@if ($screen['font_url'])
    <link rel="stylesheet" href="{{ $screen['font_url'] }}">
@endif
<div class="yc-brand-preview" data-yc-brand-preview>
    <x-phone-frame
        class="yc-brand-screen"
        dir="{{ $screen['dir'] }}"
        lang="{{ $screen['locale'] }}"
        data-wizard-preview="branding"
        :data-live="json_encode($preview['live'])"
        style="{{ $screen['style'] }}; --yc-brand-splash: {{ $preview['splash_color'] }}; --yc-brand-splash-on: {{ $preview['splash_on'] }}"
    >
        {{-- Home: the app's Home header (home_app_bar.dart / grocery_home_header.dart), then the client's own Home. --}}
        <div class="yc-brand-view yc-brand-home" data-yc-brand-view="home">
            @if ($preview['header'] === 'grocery')
                <div class="yc-brand-grocery-bar"{!! $part($parts['app_bar'] ?? null) !!}>
                    <span class="yc-brand-search yc-brand-search-grocery">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15.5 14h-.8l-.3-.3A6.5 6.5 0 1 0 9.5 16a6.5 6.5 0 0 0 4.2-1.6l.3.3v.8l5 5 1.5-1.5-5-5zm-6 0A4.5 4.5 0 1 1 14 9.5 4.5 4.5 0 0 1 9.5 14z"/></svg>
                        <span>{{ $w['grocery_search'] }}</span>
                    </span>
                    <svg class="yc-brand-heart" viewBox="0 0 24 24" aria-hidden="true"><path d="M16.5 3c-1.7 0-3.4.8-4.5 2.1C10.9 3.8 9.2 3 7.5 3 4.4 3 2 5.4 2 8.5c0 3.8 3.4 6.9 8.6 11.5l1.4 1.3 1.4-1.3c5.2-4.7 8.6-7.8 8.6-11.5C22 5.4 19.6 3 16.5 3zm-4.4 15.6-.1.1-.1-.1C7.1 14.2 4 11.4 4 8.5 4 6.5 5.5 5 7.5 5c1.5 0 3 1 3.6 2.4h1.9C13.5 6 15 5 16.5 5c2 0 3.5 1.5 3.5 3.5 0 2.9-3.1 5.7-7.9 10.1z"/></svg>
                </div>
                @if ($preview['eta'])
                    <p class="yc-brand-eta yc-app-label">{{ $preview['eta'] }}</p>
                @endif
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
                    @if ($preview['tabs'] !== [])
                        <div class="yc-brand-category-tabs">
                            @foreach ($preview['tabs'] as $tab)
                                <span @class(['yc-brand-category-tab', 'yc-brand-category-tab-on' => $loop->first]) @if ($loop->first) {!! $part($parts['selected_tab']) !!} @endif>{{ $tab }}</span>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif

            @forelse ($preview['sections'] as $section)
                @include('livewire.partials.preview-section', ['section' => $section, 'index' => $loop->index, 'preview' => $screen, 'linkSections' => false, 'colorParts' => $parts])
            @empty
                <p class="yc-app-empty" dir="ltr" lang="en">Your Home fills in from the template you picked.</p>
            @endforelse

            @include('components.branding-preview.tab-bar', ['selected' => 'home'])
        </div>

        {{-- Product: a product page, from the client's newest product or a sample. --}}
        <div @class(['yc-brand-view', 'yc-brand-product', 'yc-grocery-product' => $preview['grocery']]) data-yc-brand-view="product">
            @if ($product && $preview['grocery'])
                @include('components.branding-preview.grocery-product')
            @elseif ($product)
                <div class="yc-brand-pdp-bar" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><path d="M20 11H7.8l5.6-5.6L12 4l-8 8 8 8 1.4-1.4L7.8 13H20z"/></svg>
                    <svg viewBox="0 0 24 24"><path d="M18 16.1c-.8 0-1.4.3-2 .8l-7.1-4.2c.1-.2.1-.5.1-.7s0-.5-.1-.7L16 7.2c.5.5 1.2.8 2 .8 1.7 0 3-1.3 3-3s-1.3-3-3-3-3 1.3-3 3c0 .2 0 .5.1.7L8 9.8C7.5 9.3 6.8 9 6 9c-1.7 0-3 1.3-3 3s1.3 3 3 3c.8 0 1.5-.3 2-.8l7.1 4.2c-.1.2-.1.4-.1.6 0 1.6 1.3 2.9 2.9 2.9s2.9-1.3 2.9-2.9-1.2-2.9-2.8-2.9z"/></svg>
                </div>
                <div class="yc-brand-pdp-media">
                    <div class="yc-app-media yc-app-ratio-product">
                        @if ($product['image'])
                            <img src="{{ $product['image'] }}" alt="" loading="lazy">
                        @endif
                    </div>
                    <span class="yc-brand-pdp-heart" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M16.5 3c-1.7 0-3.4.8-4.5 2.1C10.9 3.8 9.2 3 7.5 3 4.4 3 2 5.4 2 8.5c0 3.8 3.4 6.9 8.6 11.5l1.4 1.3 1.4-1.3c5.2-4.7 8.6-7.8 8.6-11.5C22 5.4 19.6 3 16.5 3zm-4.4 15.6-.1.1-.1-.1C7.1 14.2 4 11.4 4 8.5 4 6.5 5.5 5 7.5 5c1.5 0 3 1 3.6 2.4h1.9C13.5 6 15 5 16.5 5c2 0 3.5 1.5 3.5 3.5 0 2.9-3.1 5.7-7.9 10.1z"/></svg></span>
                </div>
                <div class="yc-app-dots" aria-hidden="true"><span class="yc-app-dot yc-app-dot-on"></span><span class="yc-app-dot"></span></div>
                <div class="yc-brand-pdp-info yc-app-pad">
                    <h3 class="yc-app-title">{{ $product['title'] }}</h3>
                    <p class="yc-brand-pdp-prices">
                        @if ($product['compare_at'])
                            <s>{{ $product['compare_at'] }}</s>
                        @endif
                        <span class="yc-app-price yc-brand-price-large"{!! $part($parts['price']) !!}>{{ $product['price'] }}</span>
                        @if ($preview['off'])
                            <span class="yc-app-label" dir="ltr">{{ $preview['off'] }}{{ $w['off'] }}</span>
                        @endif
                    </p>
                    <span class="yc-app-caption">{{ $w['including_vat'] }}</span>
                </div>
                @if ($product['option'])
                    <div class="yc-brand-options yc-brand-row yc-app-pad">
                        <p class="yc-app-body">{{ $w['available_options'] }}</p>
                        <p class="yc-app-caption">{{ $product['option'] }}: <strong>{{ $product['values'][0] ?? '' }}</strong></p>
                    </div>
                @endif
                <div class="yc-app-pad">
                    <span class="yc-app-button yc-brand-button-block"{!! $part($parts['button']) !!}>{{ $w['add_to_bag'] }}</span>
                </div>
                <div class="yc-brand-row yc-app-pad"><span class="yc-app-body">{{ $w['product_description'] }}</span><span aria-hidden="true">+</span></div>
            @endif
            @if ($preview['sample'] && ! $preview['grocery'])
                <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Sample product: your own products show here once your store can be read.</p>
            @endif
        </div>

        {{-- Cart: the bag with two products and the checkout button. --}}
        <div @class(['yc-brand-view', 'yc-brand-cart', 'yc-grocery-cart' => $preview['grocery']]) data-yc-brand-view="cart">
            @if ($preview['grocery'])
                @include('components.branding-preview.grocery-cart')
            @else
            <h3 class="yc-app-title yc-brand-cart-title">{{ $w['your_bag'] }}</h3>
            <div class="yc-brand-cart-lines yc-app-pad">
                @foreach ($preview['bag'] as $line)
                    <div class="yc-brand-cart-line">
                        <div class="yc-app-media yc-app-ratio-product">
                            @if ($line['image'])
                                <img src="{{ $line['image'] }}" alt="" loading="lazy">
                            @endif
                        </div>
                        <div class="yc-brand-cart-text">
                            <span class="yc-app-label">{{ $line['title'] }}</span>
                            <span class="yc-app-caption">@if ($line['option']){{ $line['option'] }}: {{ $line['values'][0] ?? '' }} · @endif{{ $w['qty'] }}: 1</span>
                            <span class="yc-app-price"{!! $part($parts['price']) !!}>
                                {{ $line['price'] }}
                                @if ($line['compare_at'])
                                    <s>{{ $line['compare_at'] }}</s>
                                @endif
                            </span>
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="yc-brand-cart-total yc-app-pad">
                <div class="yc-brand-row">
                    <span><span class="yc-app-title">{{ $w['grand_total'] }}</span> <span class="yc-app-caption">{{ $w['vat_inclusive'] }}</span></span>
                    <span class="yc-app-label" dir="ltr">{{ $preview['total'] }}</span>
                </div>
                <span class="yc-app-button yc-brand-button-block"{!! $part($parts['button']) !!}>{{ $w['proceed_to_checkout'] }}</span>
            </div>
            @endif
            @if ($preview['sample'])
                <p class="yc-app-note yc-app-note-quiet" dir="ltr" lang="en">Sample products: your own products show here once your store can be read.</p>
            @endif

            @include('components.branding-preview.tab-bar', ['selected' => 'bag'])
        </div>

        {{-- Sign in: the app's Log In / Register screen (authentication_screen.dart), with the logo at the top. --}}
        <div class="yc-brand-view yc-brand-sign-in" data-yc-brand-view="sign-in">
            <div class="yc-brand-auth-bar">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11H7.8l5.6-5.6L12 4l-8 8 8 8 1.4-1.4L7.8 13H20z"/></svg>
                <span class="yc-app-title">{{ $w['log_in_register'] }}</span>
                <span></span>
            </div>
            <div class="yc-brand-auth">
                <img class="yc-brand-logo" data-yc-brand="logo" data-yc-part="{{ \App\Services\Branding\BrandingPreview::PART_LOGO }}" src="{{ $preview['logo'] }}" alt="" @if (! $preview['logo']) hidden @endif>
                <span class="yc-app-headline yc-brand-auth-welcome">{{ $w['welcome'] }}</span>
                <span class="yc-app-body">{{ $w['log_in_to_continue'] }}</span>
                <div class="yc-brand-auth-tabs">
                    <span class="yc-brand-auth-tab yc-brand-auth-tab-on"{!! $part($parts['selected_tab']) !!}>{{ $w['log_in'] }}</span>
                    <span class="yc-brand-auth-tab">{{ $w['register'] }}</span>
                    <span class="yc-brand-auth-line"{!! $part($parts['primary']) !!}></span>
                </div>
                <span class="yc-brand-auth-input">{{ $w['email_address'] }}</span>
                <span class="yc-brand-auth-input">{{ $w['password'] }}</span>
                <span class="yc-app-button yc-brand-button-block"{!! $part($parts['button']) !!}>{{ $w['log_in_button'] }}</span>
                <span class="yc-brand-auth-forgot yc-app-label"{!! $part($parts['primary']) !!}>{{ $w['forgot_password'] }}</span>
            </div>
        </div>

        {{-- App icon: the icon on the phone's home screen among a few others, then the splash screen. --}}
        <div class="yc-brand-view yc-brand-springboard" data-yc-brand-view="icon" dir="ltr" lang="en">
            <div class="yc-ios-grid">
                @foreach ($generic as $app)
                    @if ($app === null)
                        <div class="yc-ios-app yc-ios-app-client">
                            <span class="yc-ios-icon" data-yc-part="{{ \App\Services\Branding\BrandingPreview::PART_ICON }}">
                                <img data-yc-brand="icon" src="{{ $preview['icon'] }}" alt="" @if (! $preview['icon']) hidden @endif>
                                <span class="yc-ios-icon-empty" data-yc-brand="icon-empty" @if ($preview['icon']) hidden @endif>{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</span>
                            </span>
                            <span class="yc-ios-label" data-yc-brand="name" data-yc-part="{{ \App\Services\Branding\BrandingPreview::PART_APP_NAME }}">{{ $name }}</span>
                        </div>
                    @else
                        <div class="yc-ios-app" aria-hidden="true">
                            <span class="yc-ios-icon yc-ios-generic yc-ios-{{ $app[1] }}"></span>
                            <span class="yc-ios-label">{{ $app[0] }}</span>
                        </div>
                    @endif
                @endforeach
            </div>
            <div class="yc-ios-dock" aria-hidden="true">
                @foreach ($dock as $app)
                    <span class="yc-ios-icon yc-ios-generic yc-ios-{{ $app }}"></span>
                @endforeach
            </div>

            <div class="yc-brand-splash" data-yc-brand="splash-screen" data-yc-part="{{ \App\Services\Branding\BrandingPreview::PART_SPLASH }}" @if (! $preview['splash']) hidden @endif>
                <img data-yc-brand="splash" src="{{ $preview['splash'] }}" alt="">
            </div>
        </div>
    </x-phone-frame>

    {{-- The views: a radio group (arrow keys move between them); on App icon, a switch for the splash screen on the same row. --}}
    <div class="yc-brand-controls">
        <div class="yc-brand-switch" role="radiogroup" aria-label="Show in the preview" data-yc-brand-switch>
            @foreach (\App\Services\Branding\BrandingPreview::VIEWS as $view => $label)
                <button type="button" role="radio" class="yc-brand-switch-option" data-yc-brand-show="{{ $view }}" aria-checked="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}">{{ $label }}</button>
            @endforeach
        </div>
        <button type="button" class="yc-brand-splash-toggle" data-yc-brand-splash-toggle aria-pressed="false" @if (! $preview['splash']) hidden @endif>Splash screen</button>
    </div>
</div>
