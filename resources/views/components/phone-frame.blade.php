@props([
    // 'md' (preview panes) or 'sm' (template samples, sign-up steps): same proportions.
    'size' => 'md',
    // Extra class on the device element (e.g. a page's own hook).
    'frameClass' => '',
    // Content draws its own look (notifications, sign-up steps): no gap or padding added.
    'plain' => false,
    // Decorative only: hidden from screen readers and not clickable.
    'inert' => false,
])
{{--
    The one phone frame every preview draws in: device outline, notch, status bar (safe area),
    fixed-proportion screen and an optional caption slot. Attributes (class, dir, lang, style,
    data-*) go on the screen element, so the client's theme variables land there. CSS:
    public/css/phone-frame.css.
--}}
<div class="yc-phone-wrap">
    <div @class(['yc-phone', 'yc-phone-'.$size => $size !== 'md', $frameClass]) @if ($inert) aria-hidden="true" @endif>
        <div class="yc-phone-notch" aria-hidden="true"></div>

        <div {{ $attributes->class(['yc-phone-screen', 'yc-phone-screen-plain' => $plain, 'yc-phone-inert' => $inert]) }}>
            <div class="yc-phone-status" aria-hidden="true">
                <span>9:41</span>
                <span class="yc-phone-status-icons">
                    <svg viewBox="0 0 18 12"><rect x="0" y="8" width="3" height="4" rx="0.6"/><rect x="5" y="5" width="3" height="7" rx="0.6"/><rect x="10" y="2.5" width="3" height="9.5" rx="0.6"/><rect x="15" y="0" width="3" height="12" rx="0.6"/></svg>
                    <svg viewBox="0 0 26 12"><rect x="0.5" y="0.5" width="22" height="11" rx="3" fill="none" stroke="currentColor" opacity="0.5"/><rect x="2" y="2" width="16" height="8" rx="1.8"/><rect x="24" y="4" width="1.6" height="4" rx="0.8"/></svg>
                </span>
            </div>

            {{ $slot }}
        </div>

        <div class="yc-phone-home" aria-hidden="true"></div>
    </div>

    @isset($caption)
        <p class="yc-phone-caption">{{ $caption }}</p>
    @endisset
</div>
