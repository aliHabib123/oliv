<x-filament-panels::page>
    @if($offers->isEmpty())
        <x-filament::section>
            <p class="text-sm text-gray-500">No extras are available at the moment.</p>
        </x-filament::section>
    @else
        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 1.5rem;">
            @foreach($offers as $offer)
                @php($addon = $offer['addon'])
                <x-filament::section>
                    <div style="display: flex; flex-direction: column; gap: 0.75rem; height: 100%;">
                        <h3 style="font-size: 1.125rem; font-weight: 600;">{{ $addon->name }}</h3>
                        @if($addon->subtitle || $addon->description)
                            <p style="font-size: 0.875rem; color: #6b7280; line-height: 1.5;">{{ $addon->subtitle ?? $addon->description }}</p>
                        @endif

                        @if($addon->priced_on_request)
                            <div style="font-size: 0.875rem; color: #6b7280;">Priced on request</div>
                            <div>
                                <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-m-envelope"
                                    href="mailto:{{ $supportEmail }}?subject={{ rawurlencode('Price for '.$addon->name.' ('.$tenant->name.')') }}">
                                    Ask for a price
                                </x-filament::button>
                            </div>
                        @else
                            <div>
                                <span style="font-size: 1.5rem; font-weight: 700;">{{ $offer['pricing']['symbol'] }} {{ number_format((float) $offer['pricing']['price'], 2) }}</span>
                                <span style="font-size: 0.75rem; color: #9ca3af;">{{ $addon->isHourly() ? 'per hour' : 'once' }}</span>
                            </div>
                            <div style="display: flex; align-items: center; gap: 0.75rem; margin-top: auto;">
                                @if($addon->isHourly())
                                    <label for="extra-hours-{{ $addon->id }}" style="font-size: 0.875rem;">Hours</label>
                                    <x-filament::input.wrapper style="width: 6rem;">
                                        <x-filament::input type="number" id="extra-hours-{{ $addon->id }}" min="1" max="{{ \App\Models\Addon::MAX_HOURS }}" step="1"
                                            wire:model="hours.{{ $addon->id }}" />
                                    </x-filament::input.wrapper>
                                @endif
                                <x-filament::button size="sm" wire:click="buy({{ $addon->id }})" wire:loading.attr="disabled">
                                    Buy
                                </x-filament::button>
                            </div>
                        @endif
                    </div>
                </x-filament::section>
            @endforeach
        </div>
    @endif

    <x-filament::section heading="Your purchases">
        @if($purchases->isEmpty())
            <p class="text-sm text-gray-500">You haven't bought any extras yet.</p>
        @else
            <table class="w-full text-sm" style="text-align: left;">
                <thead>
                    <tr style="color: #6b7280;">
                        <th style="padding: 0.5rem 0;">Extra</th>
                        <th style="padding: 0.5rem 0;">Quantity</th>
                        <th style="padding: 0.5rem 0;">Amount</th>
                        <th style="padding: 0.5rem 0;">Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($purchases as $purchase)
                        <tr style="border-top: 1px solid #e5e7eb;">
                            <td style="padding: 0.5rem 0;">{{ $purchase->addon_name }}</td>
                            <td style="padding: 0.5rem 0;">{{ $purchase->quantityLabel() }}</td>
                            <td style="padding: 0.5rem 0;">{{ $purchase->formattedAmount() }}</td>
                            <td style="padding: 0.5rem 0;">{{ $purchase->paid_at->toFormattedDateString() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
