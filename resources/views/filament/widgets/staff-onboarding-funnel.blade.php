@php
    $started = max(1, $funnel['started']);
@endphp

<x-filament-widgets::widget class="yc-overview-funnel">
    <x-filament::section heading="Onboarding" description="Clients who reached each step, out of every client that has paid.">
        @if ($funnel['started'] === 0)
            <p class="yc-overview-empty">No clients have started onboarding yet.</p>
        @endif

        <ol class="yc-overview-funnel-steps" role="list">
            @foreach ($funnel['steps'] as $step)
                @php($percent = $funnel['started'] === 0 ? 0 : (int) round($step['count'] / $started * 100))
                <li class="yc-overview-funnel-step" data-step="{{ $step['key'] }}">
                    <div class="yc-overview-funnel-label">
                        <span>{{ $loop->iteration }}. {{ $step['label'] }}</span>
                        <span class="yc-overview-funnel-count">{{ number_format($step['count']) }}</span>
                    </div>
                    <progress class="yc-overview-funnel-bar" max="100" value="{{ $percent }}" aria-label="{{ $step['label'] }}: {{ $percent }}%">{{ $percent }}%</progress>
                </li>
            @endforeach
        </ol>
    </x-filament::section>
</x-filament-widgets::widget>
