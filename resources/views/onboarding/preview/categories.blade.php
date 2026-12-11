{{-- Categories step: the ticked collections as the app's category tabs and tiles, in list order. --}}
<x-wizard-phone kind="categories" :screen="$screen" label="Example of how categories can look">
    <div class="yc-app-topbar">
        <span class="yc-app-title yc-app-topbar-name">{{ $appName }}</span>
    </div>
    <div class="yc-app-tabs" data-wz="tabs">
        @foreach ($categories as $category)
            <span @class(['yc-app-tab', 'yc-app-label', 'yc-app-tab-on' => $loop->first]) data-id="{{ $category['id'] }}">{{ $category['title'] }}</span>
        @endforeach
    </div>
    <div class="yc-app-section">
        <h3 class="yc-app-title yc-app-pad">Shop by category</h3>
        <div class="yc-app-row" data-wz="tiles">
            @foreach ($categories as $category)
                <div class="yc-app-tile yc-app-tile-category" data-id="{{ $category['id'] }}">
                    <div class="yc-app-media yc-app-ratio-tile">
                        @if ($category['image_url'])
                            <img src="{{ $category['image_url'] }}" alt="" loading="lazy">
                        @endif
                        <div class="yc-app-tile-over">
                            <span class="yc-app-headline">{{ $category['title'] }}</span>
                            <span class="yc-app-label yc-app-shop">Shop</span>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        <p class="yc-app-empty" data-wz="empty" @if ($categories) hidden @endif>Tick a collection to see it here.</p>
    </div>
</x-wizard-phone>
