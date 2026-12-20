{{--
    Card 10.11: the Overview's "Your app" summary (App\Filament\Widgets\ClientAppStatus): a row per
    platform, or one while both stand together, with the status, a nine-step bar, what comes next and
    whose turn it is, the client's action, and "Track your app" to the full page (YourApp).
--}}
@php
    use App\Enums\AppStatus;
@endphp
<x-filament-widgets::widget class="yc-app-status">
    <x-filament::section :heading="__('app_status.tracking.title')" :description="__('app_status.tracking.subheading')">
        <x-slot name="afterHeader">
            <x-filament::link :href="$trackUrl" icon="heroicon-m-arrow-right" icon-position="after" size="sm" class="yc-track-summary-track">{{ __('app_status.tracking.track') }}</x-filament::link>
        </x-slot>

        @include('filament.partials.open-requests', ['requests' => $requests])

        <ul class="yc-track-summary" role="list">
            @foreach ($app['tracks'] as $track)
                @php($status = $track['status'])
                <li class="yc-track-summary-row" data-track="{{ $track['key'] }}" data-status="{{ $status->value }}">
                    <div class="yc-track-summary-head">
                        <span class="yc-track-summary-name">{{ $track['label'] }}</span>
                        <x-filament::badge :color="$status->color()">{{ $track['statusLabel'] }}</x-filament::badge>
                        @if ($track['turn'] !== 'live')
                            <span class="yc-track-turn" data-turn="{{ $track['turn'] }}">{{ __('app_status.tracking.turn.'.$track['turn']) }}</span>
                        @endif
                    </div>

                    <div class="yc-track-summary-progress">
                        <ol class="yc-track-summary-bar" aria-hidden="true">
                            @foreach (AppStatus::STEPS as $index => $step)
                                <li class="yc-track-summary-segment" data-state="{{ $index < $track['position'] ? 'done' : ($index === $track['position'] ? 'current' : 'upcoming') }}" @if ($index === $track['position'] && $track['side']) data-side="{{ $status->value }}" @endif></li>
                            @endforeach
                        </ol>
                        <p class="yc-track-summary-step">{{ __('app_status.tracking.step_of', ['step' => $track['stepNumber'], 'count' => $track['stepCount']]) }} · {{ $track['currentStep'] }}</p>
                    </div>

                    @if ($track['nextLine'])
                        <p class="yc-track-summary-next">{{ $track['nextLine'] }}</p>
                    @endif

                    @if ($track['reason'])
                        <div class="yc-app-status-reason" @if ($status === AppStatus::NeedsAction) role="alert" @endif>
                            <p class="yc-app-status-reason-heading">{{ __($status === AppStatus::Rejected ? 'app_status.tracking.rejected_heading' : 'app_status.tracking.reason_heading') }}</p>
                            <p class="yc-app-status-reason-text">{{ $track['reason'] }}</p>
                            @if ($status === AppStatus::NeedsAction)
                                <x-filament::link :href="$messagesUrl" icon="heroicon-m-arrow-right" icon-position="after" size="sm">{{ __('app_status.tracking.reply') }}</x-filament::link>
                            @endif
                        </div>
                    @endif

                    @if ($status === AppStatus::TestReady)
                        @include('filament.partials.app-test-version', ['platforms' => $track['platforms'], 'mayAnswer' => $mayAnswer])
                    @endif
                </li>
            @endforeach
        </ul>
    </x-filament::section>

    <x-filament-actions::modals />
</x-filament-widgets::widget>
