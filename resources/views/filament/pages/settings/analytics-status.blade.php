{{-- Card 8.11: where the client's app analytics stand, above the switch. --}}
<div data-analytics-status="{{ ! $connected ? 'needs_firebase' : ($on ? 'on' : 'off') }}">
    @if (! $connected)
        <x-filament::callout icon="heroicon-o-fire" color="warning">
            <x-slot name="heading">Needs your Firebase project</x-slot>
            <x-slot name="description">
                Analytics uses the Firebase project that sends your push notifications. You can set this page up now; analytics starts once the Firebase step is done.
                @if ($firebaseUrl)
                    <x-filament::link :href="$firebaseUrl" size="sm">Firebase step</x-filament::link>
                @endif
            </x-slot>
        </x-filament::callout>
    @elseif ($on)
        <x-filament::callout icon="heroicon-o-check-circle" color="success">
            <x-slot name="heading">Analytics is on</x-slot>
            <x-slot name="description">Your app logs shopping events to your Firebase project. Link it to Google Analytics as the guide below shows to see the reports; they fill in a day or two after shoppers use the app.</x-slot>
        </x-filament::callout>
    @else
        <x-filament::callout icon="heroicon-o-pause-circle" color="gray">
            <x-slot name="heading">Analytics is off</x-slot>
            <x-slot name="description">Your app logs nothing to Google Analytics.</x-slot>
        </x-filament::callout>
    @endif
</div>
