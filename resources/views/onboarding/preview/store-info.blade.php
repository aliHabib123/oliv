{{-- Store info step: the app's More tab. Rows appear only when their field is filled in, as in the app. --}}
@php
    $socials = ['facebook' => 'f', 'instagram' => 'ig', 'twitter' => 'x', 'tiktok' => 'tt'];
    $helpRows = ['shipping_policy' => 'Shipping and delivery', 'return_policy' => 'Returns'];
@endphp
<x-wizard-phone kind="store-info" :screen="$screen" label="How it looks in your app">
    <div class="yc-app-topbar">
        <span class="yc-app-title yc-app-topbar-name">More</span>
    </div>
    <div class="yc-app-menu">
        <div class="yc-app-menu-group">
            <div class="yc-app-menu-row"><span class="yc-app-body">Help and support</span><span class="yc-app-menu-chevron"></span></div>
            @foreach ($helpRows as $key => $title)
                <div class="yc-app-menu-row" data-wz-row="{{ $key }}" @if (! in_array($key, $info['help'], true)) hidden @endif>
                    <span class="yc-app-body">{{ $title }}</span><span class="yc-app-menu-chevron"></span>
                </div>
            @endforeach
            <div class="yc-app-menu-row" data-wz-row="contact" @if (! $info['contact']) hidden @endif>
                <span>
                    <span class="yc-app-body">Contact us</span>
                    @foreach (['email', 'phone', 'address'] as $key)
                        <span class="yc-app-menu-detail yc-app-caption" data-wz-contact="{{ $key }}" @if (blank($info['contact'][$key] ?? null)) hidden @endif>{{ $info['contact'][$key] ?? '' }}</span>
                    @endforeach
                </span>
            </div>
        </div>
        <div class="yc-app-menu-group" data-wz-row="about" @if (! $info['about']) hidden @endif>
            <div class="yc-app-menu-row">
                <span>
                    <span class="yc-app-body">{{ $appName }}</span>
                    <span class="yc-app-menu-detail yc-app-caption">Learn more about us</span>
                </span>
                <span class="yc-app-menu-chevron"></span>
            </div>
        </div>
        <div class="yc-app-menu-group" data-wz-row="social" @if (! $info['social']) hidden @endif>
            <div class="yc-app-menu-row">
                <span class="yc-app-body">Follow us on</span>
                <span class="yc-app-social">
                    @foreach ($socials as $key => $glyph)
                        <span class="yc-app-social-icon" data-wz-social="{{ $key }}" @if (! in_array($key, $info['social'], true)) hidden @endif>{{ $glyph }}</span>
                    @endforeach
                </span>
            </div>
        </div>
        <div class="yc-app-menu-group" data-wz-row="privacy_policy" @if (! $info['privacy']) hidden @endif>
            <div class="yc-app-menu-row"><span class="yc-app-body">Privacy policy and cookies</span><span class="yc-app-menu-chevron"></span></div>
        </div>
    </div>
</x-wizard-phone>
