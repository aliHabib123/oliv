{{-- Card 8.2: the client's Setup list, first thing after signing in until the critical steps are done. --}}
<x-filament-panels::page>
    <x-filament::section class="yc-setup-page">
        <div class="yc-setup-progress">
            <div class="yc-setup-progress-text">
                <p class="yc-setup-progress-count">{{ $done }} of {{ $total }} steps done</p>
                <p class="yc-setup-progress-note">
                    @if ($done === $total)
                        Everything is in place.
                    @elseif ($criticalLeft > 0)
                        {{ $criticalLeft }} {{ \Illuminate\Support\Str::plural('step', $criticalLeft) }} left before you can edit the rest of your app.
                    @else
                        Your app is ready to edit. Finish the last steps so we can publish it.
                    @endif
                </p>
            </div>
            <progress class="yc-setup-progress-bar" value="{{ $done }}" max="{{ $total }}" aria-label="Setup progress">{{ $done }} of {{ $total }} steps done</progress>
        </div>

        @include('filament.partials.submit-app')

        @include('filament.partials.open-requests', ['requests' => $requests])

        @if ($reopenings->isNotEmpty())
            {{-- Card 10.12: steps YottoCode reopened after the app was sent; "Send changes to YottoCode" closes them. --}}
            <div class="yc-setup-reopened" role="status" data-reopened>
                <x-filament::icon icon="heroicon-o-lock-open" class="yc-setup-reopened-icon" />
                <div class="yc-setup-reopened-body">
                    <p class="yc-setup-reopened-heading">YottoCode reopened some steps for you</p>
                    <ul class="yc-setup-reopened-list" role="list">
                        @foreach ($reopenings as $reopening)
                            <li>
                                <span class="yc-setup-reopened-steps">{{ implode(', ', array_map(fn ($step) => \App\Services\Setup\SetupChecklist::title($step), $reopening->steps)) }}:</span>
                                {{ $reopening->reason }}
                            </li>
                        @endforeach
                    </ul>
                    <p class="yc-setup-reopened-note">Make your changes, then send them to us. The steps close again once you do.</p>
                    @if ($this->sendChangesAction->isVisible())
                        <div>{{ $this->sendChangesAction }}</div>
                    @else
                        <p class="yc-setup-reopened-note">Your account owner or an admin sends the changes.</p>
                    @endif
                </div>
            </div>
        @endif

        @if ($notices !== [])
            <div class="yc-setup-attention" role="alert">
                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="yc-setup-attention-icon" />
                <div class="yc-setup-attention-body">
                    <ul class="yc-setup-attention-list" role="list">
                        @include('filament.partials.attention-notices', ['notices' => $notices])
                    </ul>
                </div>
            </div>
        @endif

        @include('filament.partials.setup-checklist', ['steps' => $steps, 'interactive' => true])

        @if ($storeListing)
            @include('filament.partials.setup-optional', ['storeListing' => $storeListing])
        @endif
    </x-filament::section>
</x-filament-panels::page>
