{{--
    Card 8.10: the push as the shopper's phone shows it, in the shared editor layout's phone (8.5).
    iPhone: the lock screen banner (app icon, title, message up to 4 lines, "now"; iOS doesn't show
    the app name when there is a title). Android: the notification shade (app icon and name, "now",
    title and one line of message, as Android shows it until the shopper expands it).
    Styles: public/css/phone-frame.css (.yc-push-*).
--}}
@php
    $p = $preview;
    $ios = $p['device'] !== 'android';
    $initial = mb_strtoupper(mb_substr($p['app_name'], 0, 1));
    $title = $p['title'] !== '' ? $p['title'] : null;
    $message = $p['message'] !== '' ? $p['message'] : null;
@endphp

<div class="yc-preview yc-push-preview" data-yc-push-device="{{ $ios ? 'ios' : 'android' }}">
    <x-phone-frame :plain="true" @class(['yc-push-screen', 'yc-push-screen-ios' => $ios, 'yc-push-screen-android' => ! $ios]) :style="$p['primary'] ? '--yc-app-primary: '.$p['primary'].'; --yc-app-on-primary: '.$p['on_primary'].';' : null">
        @if ($ios)
            <div class="yc-push-ios">
                <div class="yc-push-ios-clock" aria-hidden="true">
                    <span class="yc-push-ios-date">{{ $p['date'] }}</span>
                    <span class="yc-push-ios-time">9:41</span>
                </div>

                <div class="yc-push-ios-banner" data-yc-part="push-notification">
                    <span class="yc-push-icon yc-push-icon-ios">
                        @if ($p['icon'])
                            <img src="{{ $p['icon'] }}" alt="">
                        @else
                            <span class="yc-push-icon-empty">{{ $initial }}</span>
                        @endif
                    </span>
                    <span class="yc-push-ios-text">
                        <span class="yc-push-ios-head">
                            <strong class="yc-push-title" dir="auto" @if (! $title) data-empty @endif>{{ $title ?? 'Your title' }}</strong>
                            <span class="yc-push-when">now</span>
                        </span>
                        <span class="yc-push-message yc-push-message-ios" dir="auto" @if (! $message) data-empty @endif>{{ $message ?? 'Your message shows here.' }}</span>
                    </span>
                </div>

                <div class="yc-push-ios-actions" aria-hidden="true">
                    <span class="yc-push-ios-round"><svg viewBox="0 0 24 24"><path d="M9 2h6l-1 5h-4L9 2Zm1 6h4v12a2 2 0 0 1-4 0V8Z"/></svg></span>
                    <span class="yc-push-ios-round"><svg viewBox="0 0 24 24"><path d="M9 4h6l1.5 2H20a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h3.5L9 4Zm3 4a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9Z"/></svg></span>
                </div>
            </div>
        @else
            <div class="yc-push-android">
                <div class="yc-push-android-top" aria-hidden="true">
                    <span class="yc-push-android-time">9:41</span>
                    <span class="yc-push-android-date">{{ $p['date'] }}</span>
                    <span class="yc-push-android-tiles">
                        @foreach (['wifi', 'bluetooth', 'flashlight', 'rotate'] as $tile)
                            <span class="yc-push-android-tile yc-push-android-tile-{{ $tile }}"></span>
                        @endforeach
                    </span>
                </div>

                <div class="yc-push-android-card" data-yc-part="push-notification">
                    <span class="yc-push-android-head">
                        <span class="yc-push-icon yc-push-icon-android">
                            @if ($p['icon'])
                                <img src="{{ $p['icon'] }}" alt="">
                            @else
                                <span class="yc-push-icon-empty">{{ $initial }}</span>
                            @endif
                        </span>
                        <span class="yc-push-android-app">{{ $p['app_name'] }}</span>
                        <span class="yc-push-when">· now</span>
                        <svg class="yc-push-android-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
                    </span>
                    <strong class="yc-push-title" dir="auto" @if (! $title) data-empty @endif>{{ $title ?? 'Your title' }}</strong>
                    <span class="yc-push-message yc-push-message-android" dir="auto" @if (! $message) data-empty @endif>{{ $message ?? 'Your message shows here.' }}</span>
                </div>
            </div>
        @endif
    </x-phone-frame>

    {{-- Card 8.5: the controls sit under the phone, so the phone starts at the top of its column. --}}
    <div class="yc-preview-toolbar yc-push-toolbar">
        <div class="yc-brand-switch" role="group" aria-label="Show the notification on">
            <button type="button" class="yc-brand-switch-option" wire:click="showPreviewOn('ios')" aria-pressed="{{ $ios ? 'true' : 'false' }}">iPhone</button>
            <button type="button" class="yc-brand-switch-option" wire:click="showPreviewOn('android')" aria-pressed="{{ $ios ? 'false' : 'true' }}">Android</button>
        </div>
    </div>
</div>
