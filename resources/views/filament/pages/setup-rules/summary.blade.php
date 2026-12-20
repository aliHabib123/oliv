{{-- Card 10.10: who changed the Setup rules last, and the steps that are always required. --}}
<div class="yc-setup-rules">
    <p class="yc-setup-rules-changed" data-setup-rules-changed>
        <x-filament::icon icon="heroicon-m-clock" class="yc-setup-rules-changed-icon" />
        {{ $lastChange }}
    </p>

    <section class="yc-setup-rules-part" aria-labelledby="yc-setup-rules-critical">
        <div class="yc-setup-part-head">
            <h2 class="yc-setup-part-heading" id="yc-setup-rules-critical">Get your app ready</h2>
            <p class="yc-setup-part-note">Always required. Until these are done the rest of the client's portal stays locked, and we build the app from them.</p>
        </div>

        <ul class="yc-setup-rules-list" role="list">
            @foreach ($critical as $step)
                <li class="yc-setup-rules-row" data-step="{{ $step['key'] }}">
                    <div class="yc-setup-rules-row-head">
                        <span class="yc-setup-rules-row-title">{{ $step['title'] }}</span>
                        <x-filament::badge color="primary" icon="heroicon-m-lock-closed" size="sm">Always required</x-filament::badge>
                    </div>
                    <p class="yc-setup-rules-row-why">{{ $step['why'] }}</p>
                </li>
            @endforeach
        </ul>
    </section>
</div>
