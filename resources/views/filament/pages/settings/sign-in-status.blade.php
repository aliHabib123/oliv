{{-- Card 8.12: which sign-in the client's app uses, from the store check. --}}
<div data-sign-in-path="{{ $path ?? 'unknown' }}">
    @if ($path === \App\Models\SignInSettings::PATH_STORE)
        <x-filament::callout icon="heroicon-o-building-storefront" color="info">
            <x-slot name="heading">Your store's sign-in</x-slot>
            <x-slot name="description">
                Your store has Shopify's customer accounts, so your app uses your store's own sign-in.
                @if ($methods)
                    Shoppers can sign in with: {{ implode(', ', array_map('ucfirst', $methods)) }}.
                @else
                    The options shoppers see are the ones you turned on in Shopify, under Settings &gt; Customer accounts &gt; Authentication.
                @endif
                @if ($checkedAt)
                    Checked {{ $checkedAt->diffForHumans() }}.
                @endif
            </x-slot>
        </x-filament::callout>
    @elseif ($path === \App\Models\SignInSettings::PATH_OURS)
        <x-filament::callout icon="heroicon-o-key" color="info">
            <x-slot name="heading">Google and Apple sign-in</x-slot>
            <x-slot name="description">
                Your store signs shoppers in with email and password. Your app can also offer Google and Apple sign-in: turn on the ones you want below.
                @if ($checkedAt)
                    Checked {{ $checkedAt->diffForHumans() }}.
                @endif
            </x-slot>
        </x-filament::callout>
    @elseif ($connected)
        <x-filament::callout icon="heroicon-o-exclamation-triangle" color="warning">
            <x-slot name="heading">We couldn't check your store yet</x-slot>
            <x-slot name="description">Press "Check my store again" in a minute. If it keeps failing, reconnect your store.</x-slot>
        </x-filament::callout>
    @else
        <x-filament::callout icon="heroicon-o-link" color="warning">
            <x-slot name="heading">Connect your store first</x-slot>
            <x-slot name="description">How shoppers sign in depends on your store. Connect it on Setup, then come back here.</x-slot>
        </x-filament::callout>
    @endif
</div>
