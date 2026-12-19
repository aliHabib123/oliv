{{-- Card 10.6: the staff Messages tab on a client (App\Filament\Resources\TenantResource\Pages\ClientMessages). --}}
<x-filament-panels::page>
    <x-filament::section>
        @include('filament.partials.message-thread', ['answerable' => $answerable, 'staff' => $staff])
    </x-filament::section>
</x-filament-panels::page>
