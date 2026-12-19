<x-filament-widgets::widget class="yc-setup-progress-widget">
    <x-filament::section heading="Setup">
        <div class="yc-setup-progress">
            <div class="yc-setup-progress-text">
                <p class="yc-setup-progress-count">{{ $done }} of {{ $total }} steps done</p>
                <p class="yc-setup-progress-note">
                    @if ($next)
                        Next: {{ $next['title'] }}.
                    @elseif ($done === $total)
                        Everything is in place.
                    @else
                        Waiting for YottoCode to finish a step.
                    @endif
                </p>
            </div>
            <progress class="yc-setup-progress-bar" value="{{ $done }}" max="{{ $total }}" aria-label="Setup progress">{{ $done }} of {{ $total }} steps done</progress>
            <x-filament::button tag="a" :href="$url" :color="$next ? 'primary' : 'gray'" :outlined="! $next" class="yc-setup-progress-button">
                {{ $next ? 'Continue setup' : 'View setup' }}
            </x-filament::button>
        </div>

        @include('filament.partials.submit-app')
    </x-filament::section>

    <x-filament-actions::modals />
</x-filament-widgets::widget>
