{{-- Card 8.2: a critical setup step that broke after the app moved past Setting up. --}}
<x-filament-widgets::widget class="yc-setup-attention-widget">
    <div class="yc-setup-attention" role="alert">
        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="yc-setup-attention-icon" />
        <div class="yc-setup-attention-body">
            <p class="yc-setup-attention-heading">
                @if ($steps !== [])
                    {{ count($steps) === 1 ? 'A setup step needs your attention' : count($steps).' setup steps need your attention' }}
                @else
                    {{ count($notices) === 1 ? 'A payment method needs your attention' : count($notices).' payment methods need your attention' }}
                @endif
            </p>
            <ul class="yc-setup-attention-list" role="list">
                @foreach ($steps as $step)
                    <li data-step="{{ $step['key'] }}">
                        <span class="yc-setup-attention-title">{{ $step['title'] }}:</span>
                        {{ $step['missing'] }}
                        @if ($step['action'] && ($step['action']['url'] ?? null))
                            <x-filament::link :href="$step['action']['url']" size="sm">{{ $step['action']['label'] }}</x-filament::link>
                        @endif
                    </li>
                @endforeach
                @include('filament.partials.attention-notices', ['notices' => $notices])
            </ul>
            @if ($setupUrl)
                <x-filament::link :href="$setupUrl" size="sm" color="gray" class="yc-setup-attention-all">Open Setup</x-filament::link>
            @endif
        </div>
    </div>
</x-filament-widgets::widget>
