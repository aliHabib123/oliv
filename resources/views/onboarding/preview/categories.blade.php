{{--
    Top-level categories phone (cards 6.11, 8.7), on the sign-up step and Store details: the app's Home header
    drawn by the Branding phone (one drawing) with the ticked collections as its tabs, in list order, shown only
    for a Home screen per top-level category; then the categories as tiles and the app's tab bar.
    $preview is WizardPreview::topCategories(). The sign-up page moves it in the browser (onboarding-preview.js,
    [data-wz] parts and [data-yc-home-tabs]); Store details draws it again from Livewire state.
--}}
@php
    $screen = $preview['screen'];
    $parts = $preview['parts'];
    $w = $preview['words'];
    $part = fn (?string $key): string => filled($key) ? ' data-yc-part="'.e($key).'"' : '';
    $categories = $preview['categories'];
@endphp
<x-wizard-phone kind="categories" :screen="$screen" label="How your top-level categories show">
    <div class="yc-categories-view" lang="{{ $screen['locale'] }}">
        @include('components.branding-preview.home-header')

        <div class="yc-app-section">
            <h3 class="yc-app-title yc-app-pad">{{ $w['shop_by_category'] }}</h3>
            <div class="yc-app-row" data-wz="tiles" data-shop="{{ $w['shop'] }}">
                @foreach ($categories as $category)
                    <div class="yc-app-tile yc-app-tile-category" data-id="{{ $category['id'] }}">
                        <div class="yc-app-media yc-app-ratio-tile">
                            @if ($category['image_url'])
                                <img src="{{ $category['image_url'] }}" alt="" loading="lazy">
                            @endif
                            <div class="yc-app-tile-over">
                                <span class="yc-app-headline">{{ $category['title'] }}</span>
                                <span class="yc-app-label yc-app-shop">{{ $w['shop'] }}</span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
            <p class="yc-app-empty" data-wz="empty" @if ($categories) hidden @endif>Tick a collection to see it here.</p>
        </div>

        @include('components.branding-preview.tab-bar', ['selected' => 'home'])
    </div>
</x-wizard-phone>
