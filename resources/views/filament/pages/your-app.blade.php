{{--
    Card 10.11: the client's "Your app" page (App\Filament\Pages\YourApp, App\Services\AppTracking).
    Headline and whose turn it is; one timeline for both platforms, or a tab per platform once they
    differ; a side panel (under the timeline on a phone); "Full history" closed at the bottom.
--}}
<x-filament-panels::page>
    @if ($app)
        <div class="yc-track">
            <section class="yc-track-hero" data-turn="{{ $app['turn'] }}" aria-labelledby="yc-track-headline">
                <h2 class="yc-track-hero-headline" id="yc-track-headline">{{ $app['headline'] }}</h2>
                <div class="yc-track-hero-meta">
                    <span class="yc-track-turn" data-turn="{{ $app['turn'] }}">{{ __('app_status.tracking.turn.'.$app['turn']) }}</span>
                    @if (in_array($app['turn'], ['yottocode', 'store'], true))
                        <span class="yc-track-hero-note">{{ __('app_status.tracking.nothing_to_do') }}</span>
                    @endif
                    @if ($app['changedAt'])
                        <span class="yc-overview-muted">{{ __('app_status.tracking.last_change', ['date' => $app['changedAt']]) }}</span>
                    @endif
                </div>
            </section>

            <div class="yc-track-layout">
                <div class="yc-track-main">
                    @if (count($app['tracks']) === 1)
                        @include('filament.partials.app-track', ['track' => $app['tracks'][0]])
                    @else
                        {{-- The platforms are at different steps: a tab each, with its status. --}}
                        <div class="yc-track-tabs" x-data="{ tab: @js($app['selected']) }">
                            <x-filament::tabs :label="__('app_status.tracking.platforms_label')">
                                @foreach ($app['tracks'] as $track)
                                    <x-filament::tabs.item
                                        :alpine-active="'tab === '.\Illuminate\Support\Js::from($track['key'])"
                                        :active="$track['key'] === $app['selected']"
                                        :badge="$track['statusLabel']"
                                        :badge-color="$track['status']->color()"
                                        id="yc-track-tab-{{ $track['key'] }}"
                                        aria-controls="yc-track-panel-{{ $track['key'] }}"
                                        x-bind:aria-selected="tab === {{ \Illuminate\Support\Js::from($track['key']) }} ? 'true' : 'false'"
                                        x-on:click="tab = {{ \Illuminate\Support\Js::from($track['key']) }}"
                                        data-tab="{{ $track['key'] }}"
                                    >
                                        {{ $track['label'] }}
                                    </x-filament::tabs.item>
                                @endforeach
                            </x-filament::tabs>

                            @foreach ($app['tracks'] as $track)
                                <div
                                    role="tabpanel"
                                    id="yc-track-panel-{{ $track['key'] }}"
                                    aria-labelledby="yc-track-tab-{{ $track['key'] }}"
                                    x-show="tab === {{ \Illuminate\Support\Js::from($track['key']) }}"
                                    @if ($track['key'] !== $app['selected']) x-cloak @endif
                                >
                                    @include('filament.partials.app-track', ['track' => $track])
                                </div>
                            @endforeach
                        </div>
                    @endif

                    <details class="yc-track-history">
                        <summary class="yc-track-history-summary">{{ __('app_status.tracking.history') }}</summary>
                        @if ($app['history'] === [])
                            <p class="yc-overview-muted">{{ __('app_status.tracking.history_empty') }}</p>
                        @else
                            <ol class="yc-app-status-timeline" role="list">
                                @foreach ($app['history'] as $event)
                                    <li class="yc-app-status-timeline-entry" data-kind="{{ $event['kind'] }}">
                                        <p class="yc-app-status-timeline-head">
                                            <span class="yc-app-status-timeline-label">{{ $event['platform'] }} · {{ $event['label'] }}</span>
                                            <span class="yc-overview-muted">{{ $event['date'] }}@if ($event['who']) · {{ $event['who'] }}@endif</span>
                                        </p>
                                        @if ($event['reason'])
                                            <p class="yc-app-status-timeline-text">{{ $event['reason'] }}</p>
                                        @endif
                                        @if ($event['note'])
                                            <p class="yc-app-status-timeline-text">{{ $event['note'] }}</p>
                                        @endif
                                        @if ($event['testLink'])
                                            <p class="yc-app-status-timeline-text"><x-filament::link :href="$event['testLink']" target="_blank" rel="noopener" size="sm">{{ __('app_status.tracking.test_link') }}<span class="sr-only"> {{ __('app_status.tracking.opens_new_tab') }}</span></x-filament::link></p>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </details>
                </div>

                <aside class="yc-track-aside">
                    @include('filament.partials.open-requests', ['requests' => $requests])

                    <div class="yc-track-card" data-card="messages">
                        <p class="yc-track-card-heading">{{ __('app_status.tracking.message_us') }}</p>
                        <p class="yc-track-card-text">{{ __('app_status.tracking.message_us_text') }}</p>
                        <x-filament::link :href="$messagesUrl" icon="heroicon-m-chat-bubble-left-right" size="sm">{{ __('app_status.tracking.message_us') }}</x-filament::link>
                    </div>

                    @if ($guides !== [])
                        {{-- Card 5.5: accounts the client opens for their app, with the guide for each. --}}
                        <div class="yc-track-card" data-card="guides">
                            <p class="yc-track-card-heading">{{ __('app_status.tracking.guides_heading') }}</p>
                            <ul role="list" class="yc-track-card-list">
                                @foreach ($guides as $guide)
                                    <li data-guide="{{ $guide->value }}">
                                        <x-filament::link :href="$guide->url()" target="_blank" icon="heroicon-o-question-mark-circle" size="sm">{{ $guide->title() }}</x-filament::link>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($storeListing)
                        <div class="yc-track-card" data-card="store-listing">
                            <p class="yc-track-card-heading">{{ __('app_status.tracking.store_listing') }}</p>
                            <p class="yc-track-card-text">{{ __('app_status.tracking.store_listing_text') }}</p>
                            <x-filament::link :href="$storeListing" icon="heroicon-m-arrow-right" icon-position="after" size="sm">{{ __('app_status.tracking.store_listing') }}</x-filament::link>
                        </div>
                    @endif
                </aside>
            </div>
        </div>
    @endif
</x-filament-panels::page>
