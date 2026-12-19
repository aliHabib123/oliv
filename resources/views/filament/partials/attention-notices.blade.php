{{-- Card 9.5: things to check that aren't setup steps (PaymentGatewayResource::countryNotices()). --}}
@foreach ($notices as $notice)
    <li data-notice="{{ $notice['key'] }}">
        <span class="yc-setup-attention-title">{{ $notice['title'] }}:</span>
        {{ $notice['message'] }}
        @if ($notice['url'])
            <x-filament::link :href="$notice['url']" size="sm">Choose where it's shown</x-filament::link>
        @endif
    </li>
@endforeach
