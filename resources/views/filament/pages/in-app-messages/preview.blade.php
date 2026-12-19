{{--
    Card 8.10: the in-app message on the client's app, drawn with their theme (HomePreview::screen:
    colours, font, radius and spacing as the --yc-app-* variables the other phones use). The drawing
    per type is the one contracts/in-app-messages/v1 describes for the app (card M8.6): top banner =
    the app's in-app push banner card (surface, radius lg, spacing sm around and md inside, picture or
    bell at the start); pop-up = centred card over a scrim; bottom sheet = sheet with a handle;
    full screen = the picture behind a dark gradient. Buttons are the theme's 48 pt primary button (the app's
    ThemePrimaryButton): Grocery's is its pill (.yc-grocery-button, card 8.16).
    Styles: public/css/phone-frame.css (.yc-inapp-*).
--}}
@php
    $p = $preview;
    $type = $p['type'];
    $title = $p['title'] ?? 'Your title';
    $hasButton = $type !== \App\Models\InAppMessage::TYPE_TOP_BANNER && ($p['button'] !== null || $p['linked']);
@endphp

<div class="yc-preview yc-inapp-preview" data-inapp-preview="{{ $type }}">
    @if ($p['font_url'])
        <link rel="stylesheet" href="{{ $p['font_url'] }}">
    @endif

    <x-phone-frame :plain="true" class="yc-inapp-screen" dir="{{ $p['dir'] }}" lang="{{ $p['locale'] }}" style="{{ $p['style'] }}">
        {{-- The app behind the message: its bar and a few product cards, in the theme's colours. --}}
        <div class="yc-inapp-app" aria-hidden="true">
            <div class="yc-inapp-app-bar"><span></span><span></span></div>
            <div class="yc-inapp-app-hero"></div>
            <div class="yc-inapp-app-grid">
                @for ($i = 0; $i < 4; $i++)
                    <span class="yc-inapp-app-card"><span></span><i></i><i></i></span>
                @endfor
            </div>
        </div>

        @switch($type)
            @case('top_banner')
                <div class="yc-inapp-banner" data-yc-part="message">
                    <span class="yc-inapp-banner-media">
                        @if ($p['image'])
                            <img src="{{ $p['image'] }}" alt="">
                        @else
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22Zm7-6V11a7 7 0 0 0-5.5-6.84V3.5a1.5 1.5 0 0 0-3 0v.66A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2Zm-2 1H7v-6a5 5 0 0 1 10 0v6Z"/></svg>
                        @endif
                    </span>
                    <span class="yc-inapp-banner-text">
                        <strong class="yc-inapp-title" @if (! $p['title']) data-empty @endif>{{ $title }}</strong>
                        @if ($p['message'])
                            <span class="yc-inapp-message">{{ $p['message'] }}</span>
                        @endif
                    </span>
                </div>
                @break

            @case('full_screen')
                <div class="yc-inapp-full" data-yc-part="message">
                    <div class="yc-inapp-full-media">
                        @if ($p['image'])
                            <img src="{{ $p['image'] }}" alt="">
                        @else
                            <span class="yc-inapp-media-empty">Picture 9:16</span>
                        @endif
                    </div>
                    <span class="yc-inapp-close yc-inapp-close-on-image" aria-hidden="true">✕</span>
                    <div class="yc-inapp-full-body">
                        <strong class="yc-inapp-title" @if (! $p['title']) data-empty @endif>{{ $title }}</strong>
                        @if ($p['message'])
                            <span class="yc-inapp-message">{{ $p['message'] }}</span>
                        @endif
                        @if ($hasButton)
                            <span @class(['yc-welcome-button', 'yc-grocery-button' => $p['grocery'], 'yc-inapp-button'])>{{ $p['button'] ?? 'Button' }}</span>
                        @endif
                    </div>
                </div>
                @break

            @default
                <div @class(['yc-inapp-scrim', 'yc-inapp-scrim-sheet' => $type === 'bottom_sheet'])>
                    <div @class(['yc-inapp-card', 'yc-inapp-popup' => $type === 'popup', 'yc-inapp-sheet' => $type === 'bottom_sheet']) data-yc-part="message">
                        @if ($type === 'bottom_sheet')
                            <span class="yc-inapp-handle" aria-hidden="true"></span>
                        @endif
                        <span class="yc-inapp-close" aria-hidden="true">✕</span>
                        <div @class(['yc-inapp-media', 'yc-inapp-media-landscape' => $type === 'popup', 'yc-inapp-media-wide' => $type === 'bottom_sheet', 'yc-inapp-media-none' => ! $p['image']])>
                            @if ($p['image'])
                                <img src="{{ $p['image'] }}" alt="">
                            @endif
                        </div>
                        <div class="yc-inapp-body">
                            <strong class="yc-inapp-title" @if (! $p['title']) data-empty @endif>{{ $title }}</strong>
                            @if ($p['message'])
                                <span class="yc-inapp-message">{{ $p['message'] }}</span>
                            @endif
                            @if ($hasButton)
                                <span @class(['yc-welcome-button', 'yc-grocery-button' => $p['grocery'], 'yc-inapp-button'])>{{ $p['button'] ?? 'Button' }}</span>
                            @endif
                        </div>
                    </div>
                </div>
        @endswitch
    </x-phone-frame>

    <div class="yc-preview-toolbar">
        <span class="yc-preview-caption">{{ \App\Models\InAppMessage::TYPES[$type] }}</span>

        {{-- Card 9.4: the phone follows the editor's "Editing:" switch. --}}
        @include('livewire.partials.preview-language-shown', ['languages' => $p['languages'], 'locale' => $p['locale']])
    </div>
</div>
