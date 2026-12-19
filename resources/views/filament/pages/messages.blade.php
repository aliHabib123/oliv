{{-- Card 10.6: the client's Messages page (App\Filament\Pages\Messages). --}}
<x-filament-panels::page>
    <x-filament::section>
        @include('filament.partials.message-thread', ['answerable' => $answerable, 'staff' => $staff])
    </x-filament::section>
</x-filament-panels::page>
