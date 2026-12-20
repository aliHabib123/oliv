{{--
    Card 10.11: a platform's test version on the "Your app" page and the Overview summary: the install
    link and, for the owner and admins, Approve / Report a problem (App\Filament\Concerns\AnswersTestVersion).
    Others are told who answers it. $platforms: the track's platforms (label, testLink).
--}}
<div class="yc-app-status-platform-test" data-test-version>
    @foreach ($platforms as $item)
        @if ($item['testLink'])
            <div class="yc-track-test-row" data-platform="{{ $item['platform']->value }}">
                <x-filament::link :href="$item['testLink']" target="_blank" rel="noopener" icon="heroicon-o-arrow-top-right-on-square">
                    {{ __('app_status.tracking.install', ['platform' => $item['label']]) }}<span class="sr-only"> {{ __('app_status.tracking.opens_new_tab') }}</span>
                </x-filament::link>
                @if ($mayAnswer)
                    <div class="yc-app-status-platform-test-actions">
                        {{ ($this->approveTestVersionAction)(['platform' => $item['platform']->value]) }}
                        {{ ($this->reportTestProblemAction)(['platform' => $item['platform']->value]) }}
                    </div>
                @endif
            </div>
        @endif
    @endforeach
    @unless ($mayAnswer)
        <p class="yc-overview-muted">{{ __('app_status.tracking.answer_by_owner') }}</p>
    @endunless
</div>
