{{--
    Card 10.11: one timeline on the "Your app" page (App\Filament\Pages\YourApp): the nine usual
    steps in three phases (App\Services\AppTracking). Done steps with date and who, the current one
    opened up (what is happening, what comes next, how long, the client's action), upcoming ones
    muted with one line. $track: one of AppTracking's tracks.
--}}
@php
    use App\Enums\AppStatus;

    $status = $track['status'];
@endphp
<section class="yc-track-timeline" data-track="{{ $track['key'] }}" data-status="{{ $status->value }}" aria-labelledby="yc-track-label-{{ $track['key'] }}">
    <div class="yc-track-timeline-head">
        <h2 class="yc-track-timeline-name" id="yc-track-label-{{ $track['key'] }}">{{ $track['label'] }}</h2>
        <x-filament::badge :color="$status->color()">{{ $track['statusLabel'] }}</x-filament::badge>
        <span class="yc-overview-muted">{{ __('app_status.tracking.step_of', ['step' => $track['stepNumber'], 'count' => $track['stepCount']]) }}</span>
    </div>

    @foreach ($track['phases'] as $phase)
        <div class="yc-track-phase" data-phase="{{ $phase['key'] }}">
            <h3 class="yc-track-phase-title">{{ $phase['label'] }}</h3>
            <ol class="yc-track-steps" role="list" aria-label="{{ $phase['label'] }}">
                @foreach ($phase['steps'] as $step)
                    @php($state = $step['state'])
                    <li class="yc-track-step" data-state="{{ $state }}" data-step="{{ $step['status']->value }}" @if ($state === 'current') aria-current="step" @if ($track['side']) data-side="{{ $status->value }}" @endif @endif>
                        <span class="yc-track-marker" aria-hidden="true">
                            @if ($state === 'done')
                                <x-filament::icon icon="heroicon-m-check" class="yc-track-marker-icon" />
                            @elseif ($state === 'current' && $track['side'])
                                <x-filament::icon :icon="$status === AppStatus::Rejected ? 'heroicon-m-x-mark' : 'heroicon-m-exclamation-triangle'" class="yc-track-marker-icon" />
                            @else
                                {{ $step['number'] }}
                            @endif
                        </span>
                        <div class="yc-track-step-body">
                            <p class="yc-track-step-title">
                                {{ $step['label'] }}
                                @if ($state === 'done')
                                    <span class="sr-only">({{ __('app_status.tracking.done') }})</span>
                                @endif
                            </p>

                            @if ($state === 'done' && ($step['date'] || $step['who']))
                                <p class="yc-track-step-meta">{{ collect([$step['date'], $step['who']])->filter()->join(' · ') }}</p>
                            @elseif ($state === 'upcoming' && $step['line'])
                                <p class="yc-track-step-meta">{{ $step['line'] }}</p>
                            @endif

                            @if ($state === 'current')
                                <div class="yc-track-current" data-current="{{ $status->value }}">
                                    @if ($track['side'])
                                        <x-filament::badge :color="$status->color()" class="yc-track-current-badge">{{ $track['statusLabel'] }}</x-filament::badge>
                                    @elseif ($step['date'])
                                        <p class="yc-track-step-meta">{{ $step['date'] }}</p>
                                    @endif

                                    <p class="yc-track-current-now">{{ $track['now'] }}</p>

                                    @if ($track['reason'])
                                        <div class="yc-app-status-reason" @if ($status === AppStatus::NeedsAction) role="alert" @endif>
                                            <p class="yc-app-status-reason-heading">{{ __($status === AppStatus::Rejected ? 'app_status.tracking.rejected_heading' : 'app_status.tracking.reason_heading') }}</p>
                                            <p class="yc-app-status-reason-text">{{ $track['reason'] }}</p>
                                        </div>
                                    @endif

                                    @if ($track['note'])
                                        <div class="yc-track-note">
                                            <p class="yc-track-note-heading">{{ __('app_status.tracking.note_heading') }}</p>
                                            <p class="yc-track-note-text">{{ $track['note'] }}</p>
                                        </div>
                                    @endif

                                    @if ($status === AppStatus::TestReady)
                                        @include('filament.partials.app-test-version', ['platforms' => $track['platforms'], 'mayAnswer' => $mayAnswer])
                                    @elseif ($status === AppStatus::NeedsAction)
                                        <div>
                                            <x-filament::button tag="a" :href="$messagesUrl" icon="heroicon-m-chat-bubble-left-right" size="sm">{{ __('app_status.tracking.reply') }}</x-filament::button>
                                        </div>
                                    @elseif ($status === AppStatus::SettingUp && $setupUrl)
                                        <div>
                                            <x-filament::button tag="a" :href="$setupUrl" icon="heroicon-m-clipboard-document-check" size="sm">{{ __('app_status.tracking.go_to_setup') }}</x-filament::button>
                                        </div>
                                    @endif

                                    <dl class="yc-track-facts">
                                        @if ($track['next'])
                                            <div>
                                                <dt>{{ __($status === AppStatus::Rejected ? 'app_status.tracking.we_do_next_heading' : 'app_status.tracking.next_heading') }}</dt>
                                                <dd>{{ $track['next'] }}</dd>
                                            </div>
                                        @endif
                                        @if ($track['usual'])
                                            <div>
                                                <dt>{{ __('app_status.tracking.usual_heading') }}</dt>
                                                <dd>{{ $track['usual'] }}</dd>
                                            </div>
                                        @endif
                                    </dl>
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </div>
    @endforeach
</section>
