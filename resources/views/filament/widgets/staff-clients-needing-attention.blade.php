@php
    use App\Filament\Widgets\StaffClientsNeedingAttention;
@endphp

<x-filament-widgets::widget class="yc-overview-attention">
    <x-filament::section heading="Clients needing attention" :description="count($clients) === 0 ? null : count($clients).' '.(count($clients) === 1 ? 'client' : 'clients')">
        @forelse ($clients as $client)
            <div class="yc-overview-item" data-client="{{ $client['id'] }}">
                <div class="yc-overview-item-main">
                    <a href="{{ StaffClientsNeedingAttention::clientUrl($client['id']) }}" class="yc-overview-item-name">{{ $client['name'] }}</a>
                    <ul class="yc-overview-reasons" role="list">
                        @foreach ($client['reasons'] as $reason)
                            <li data-reason="{{ $reason['key'] }}">
                                <x-filament::badge :color="in_array($reason['key'], ['orders', 'checkout', 'past_due', 'shopify']) ? 'danger' : 'warning'">
                                    {{ $reason['text'] }}
                                </x-filament::badge>
                            </li>
                        @endforeach
                    </ul>
                </div>
                <x-filament::link :href="StaffClientsNeedingAttention::clientUrl($client['id'])" size="sm" class="yc-overview-status-link">Open client</x-filament::link>
            </div>
        @empty
            <p class="yc-overview-empty">All clear: no client needs attention right now.</p>
        @endforelse
    </x-filament::section>
</x-filament-widgets::widget>
