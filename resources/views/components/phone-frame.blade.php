@props([
    // 'md' (preview panes, modals), 'sm' (template samples) or 'xs' (thumbnails in a dialog): the same device drawn smaller.
    // Inside the shared editor layout the phone is scaled to fit the window instead.
    'size' => 'md',
    // Extra class on the device element (e.g. a page's own hook).
    'frameClass' => '',
    // Content draws its own look (notifications, sign-up steps): no gap or padding added.
    'plain' => false,
    // Decorative only: hidden from screen readers and not clickable.
    'inert' => false,
])
{{--
    The one phone every preview draws in: an iPhone 15 class device (393 x 852 point screen,
    Dynamic Island, rounded screen corners, status bar and home indicator). The screen is laid
    out at the real point size, so text and spacing match the app, and the whole device is
    scaled down with a CSS transform (--yc-phone-scale). Attributes (class, dir, lang, style,
    data-*) go on the screen element, so the client's theme variables land there.
    CSS: public/css/phone-frame.css. Fit to the window: public/js/editor-layout.js.
--}}
<div @class(['yc-phone-wrap', 'yc-phone-wrap-'.$size]) data-phone-size="{{ $size }}">
    <div class="yc-phone-box">
        <div @class(['yc-phone', 'yc-phone-'.$size => $size !== 'md', $frameClass => filled($frameClass)]) @if ($inert) aria-hidden="true" @endif>
            <div {{ $attributes->class(['yc-phone-screen', 'yc-phone-screen-plain' => $plain, 'yc-phone-inert' => $inert]) }}>
                <div class="yc-phone-status" aria-hidden="true">
                    <span class="yc-phone-status-time">9:41</span>
                    <span class="yc-phone-status-icons">
                        <svg viewBox="0 0 18 12"><rect x="0" y="8" width="3" height="4" rx="0.6"/><rect x="5" y="5" width="3" height="7" rx="0.6"/><rect x="10" y="2.5" width="3" height="9.5" rx="0.6"/><rect x="15" y="0" width="3" height="12" rx="0.6"/></svg>
                        <svg viewBox="0 0 16 12"><path d="M8 2.2c2.3 0 4.4.9 6 2.4l1.2-1.2A10.2 10.2 0 0 0 8 .5 10.2 10.2 0 0 0 .8 3.4L2 4.6a8.5 8.5 0 0 1 6-2.4Zm0 3.4c1.4 0 2.6.5 3.6 1.4l1.2-1.2A6.8 6.8 0 0 0 8 3.9a6.8 6.8 0 0 0-4.8 1.9L4.4 7A5.1 5.1 0 0 1 8 5.6Zm0 3.4c.5 0 .9.2 1.2.5L8 10.7 6.8 9.5c.3-.3.7-.5 1.2-.5Z"/></svg>
                        <svg viewBox="0 0 27 13"><rect x="0.5" y="0.5" width="23" height="12" rx="3.5" fill="none" stroke="currentColor" opacity="0.4"/><rect x="2" y="2" width="20" height="9" rx="2"/><path d="M25 4.5v4c.8-.3 1.3-1.1 1.3-2s-.5-1.7-1.3-2Z" opacity="0.4"/></svg>
                    </span>
                </div>

                {{ $slot }}
            </div>

            <div class="yc-phone-island" aria-hidden="true"></div>
            <div class="yc-phone-home" aria-hidden="true"></div>
        </div>
    </div>

    @isset($caption)
        <p class="yc-phone-caption">{{ $caption }}</p>
    @endisset
</div>
