{{-- Card 10.12: App\Filament\Schemas\SetupStepNotice; a closed or reopened Setup step. --}}
@if ($access)
    <div class="yc-step-notice" data-state="{{ $access->reopened() ? 'reopened' : 'closed' }}" role="note">
        <x-filament::icon :icon="$access->reopened() ? 'heroicon-o-lock-open' : 'heroicon-o-lock-closed'" class="yc-step-notice-icon" />
        <div class="yc-step-notice-body">
            <p class="yc-step-notice-title">{{ $access->label() }}</p>
            <p class="yc-step-notice-text">{{ $access->message() }}</p>
            @if ($access->reopened())
                <p class="yc-step-notice-text">
                    When you're done, press "Send changes to YottoCode"@if ($setupUrl) on <x-filament::link :href="$setupUrl" size="sm">Setup</x-filament::link>@endif, or answer our request in Messages.
                </p>
            @else
                <x-filament::link :href="$access->askUrl()" icon="heroicon-m-chat-bubble-left-right" size="sm" class="yc-step-notice-ask">Ask for a change</x-filament::link>
            @endif
        </div>
    </div>
@endif
