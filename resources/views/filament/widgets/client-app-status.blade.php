<x-filament-widgets::widget class="yc-app-status">
    <x-filament::section heading="Your app" description="Where your app is on its way to the App Store and Google Play.">
        <div class="yc-app-status-current" data-status="{{ $status->value }}">
            <div class="yc-app-status-current-head">
                <x-filament::badge :color="$status->color()" size="lg">{{ $status->label() }}</x-filament::badge>
                @if ($changedAt)
                    <span class="yc-overview-muted">Since {{ $changedAt }}</span>
                @endif
            </div>
            <p class="yc-app-status-current-text">{{ $status->description() }}</p>

            @if ($reason)
                <div class="yc-app-status-reason" role="alert">
                    <p class="yc-app-status-reason-heading">What we need from you</p>
                    <p class="yc-app-status-reason-text">{{ $reason }}</p>
                </div>
            @endif
        </div>

        <ol class="yc-app-status-steps" aria-label="Steps to the stores">
            @foreach ($steps as $step)
                <li class="yc-app-status-step" data-state="{{ $step['state'] }}" @if ($step['state'] === 'current') aria-current="step" @endif>
                    <span class="yc-app-status-step-dot" aria-hidden="true"></span>
                    <span class="yc-app-status-step-label">{{ $step['status']->label() }}</span>
                    <span class="yc-app-status-step-text">{{ $step['status']->description() }}</span>
                </li>
            @endforeach
        </ol>
    </x-filament::section>
</x-filament-widgets::widget>
