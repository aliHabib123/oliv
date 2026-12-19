{{--
    Card 10.4: each platform of the client's app (App\Services\AppTimeline): status, reason or test
    link, the usual steps and the timeline. The client's Overview shows it with the test version
    buttons ($interactive, App\Filament\Widgets\ClientAppStatus); the staff Client form without.
--}}
@php($interactive ??= false)
<div class="yc-app-status-platforms">
    @foreach ($platforms as $platform)
        @php($key = $platform['platform']->value)
        <section class="yc-app-status-platform" data-platform="{{ $key }}" data-status="{{ $platform['status']->value }}" aria-labelledby="yc-app-status-platform-{{ $key }}">
            <div class="yc-app-status-current-head">
                <h3 class="yc-app-status-platform-name" id="yc-app-status-platform-{{ $key }}">{{ $platform['label'] }}</h3>
                <x-filament::badge :color="$platform['status']->color()">{{ $platform['statusLabel'] }}</x-filament::badge>
                @if ($platform['changedAt'])
                    <span class="yc-overview-muted">Since {{ $platform['changedAt'] }}</span>
                @endif
            </div>
            <p class="yc-app-status-current-text">{{ $platform['description'] }}</p>

            @if ($platform['reason'])
                <div class="yc-app-status-reason" role="alert">
                    <p class="yc-app-status-reason-heading">{{ $platform['status'] === \App\Enums\AppStatus::Rejected ? 'What the store said' : 'What we need from you' }}</p>
                    <p class="yc-app-status-reason-text">{{ $platform['reason'] }}</p>
                </div>
            @endif

            @if ($platform['testLink'])
                <div class="yc-app-status-platform-test">
                    <x-filament::link :href="$platform['testLink']" target="_blank" rel="noopener" icon="heroicon-o-arrow-top-right-on-square">
                        Install the {{ $platform['label'] }} test version<span class="sr-only"> (opens in a new tab)</span>
                    </x-filament::link>
                    @if ($interactive)
                        <div class="yc-app-status-platform-test-actions">
                            {{ ($this->approveTestVersionAction)(['platform' => $key]) }}
                            {{ ($this->reportTestProblemAction)(['platform' => $key]) }}
                        </div>
                    @endif
                </div>
            @endif

            <ol class="yc-app-status-steps" aria-label="{{ $platform['label'] }}: steps to the store">
                @foreach ($platform['steps'] as $step)
                    <li class="yc-app-status-step" data-state="{{ $step['state'] }}" @if ($step['state'] === 'current') aria-current="step" @endif>
                        <span class="yc-app-status-step-dot" aria-hidden="true"></span>
                        <span class="yc-app-status-step-label">{{ $step['label'] }}</span>
                    </li>
                @endforeach
            </ol>

            <h4 class="yc-app-status-timeline-heading">Timeline</h4>
            @if ($platform['events'] === [])
                <p class="yc-overview-muted">Nothing yet.</p>
            @else
                <ol class="yc-app-status-timeline" role="list">
                    @foreach ($platform['events'] as $event)
                        <li class="yc-app-status-timeline-entry" data-kind="{{ $event['kind'] }}">
                            <p class="yc-app-status-timeline-head">
                                <span class="yc-app-status-timeline-label">{{ $event['label'] }}</span>
                                <span class="yc-overview-muted">{{ $event['date'] }}@if ($event['who']) · {{ $event['who'] }}@endif</span>
                            </p>
                            @if ($event['reason'])
                                <p class="yc-app-status-timeline-text">{{ $event['reason'] }}</p>
                            @endif
                            @if ($event['note'])
                                <p class="yc-app-status-timeline-text">{{ $event['note'] }}</p>
                            @endif
                            @if ($event['testLink'])
                                <p class="yc-app-status-timeline-text"><x-filament::link :href="$event['testLink']" target="_blank" rel="noopener" size="sm">Test version link<span class="sr-only"> (opens in a new tab)</span></x-filament::link></p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    @endforeach
</div>
