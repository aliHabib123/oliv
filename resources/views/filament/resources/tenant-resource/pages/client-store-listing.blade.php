{{-- Card 10.9: the staff Store listing tab on a client (App\Filament\Resources\TenantResource\Pages\ClientStoreListing). Read-only. --}}
<x-filament-panels::page>
    <x-filament::section>
        <p class="yc-store-listing-updated" data-store-listing-updated>
            @if ($updated)
                Last updated {{ $updated }}@if ($updatedBy) by {{ $updatedBy }}@endif.
            @else
                The client hasn't filled it in. What we already know is shown; write the rest.
            @endif
        </p>

        <dl class="yc-store-listing-summary">
            @foreach ($details as $label => $value)
                <div class="yc-store-listing-row">
                    <dt>{{ $label }}</dt>
                    <dd>{{ $value ?? '—' }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    @foreach ($languages as $language)
        <x-filament::section :heading="$language['name']" collapsible>
            <dl class="yc-store-listing-summary" lang="{{ $language['code'] }}" dir="{{ $language['dir'] }}">
                @foreach ($language['texts'] as $text)
                    <div class="yc-store-listing-row">
                        <dt>{{ $text['label'] }} <span class="yc-store-listing-max">max {{ $text['max'] }}</span></dt>
                        <dd class="yc-store-listing-text">{{ $text['text'] ?? '—' }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>
    @endforeach

    <x-filament::section heading="Questions">
        <dl class="yc-store-listing-summary">
            @foreach ($questions as $label => $value)
                <div class="yc-store-listing-row">
                    <dt>{{ $label }}</dt>
                    <dd>{{ $value ?? 'Not answered' }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section heading="Pictures">
        <div class="yc-store-assets-group">
            @foreach ($kinds as $kind)
                @include('filament.pages.store-listing.assets', ['kind' => $kind, 'assets' => $assets[$kind->value], 'removable' => false])
            @endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
