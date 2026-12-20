{{-- Card 10.12: App\Filament\Schemas\SetupReopenSteps::view(), staff only, on the Client form. --}}
<div class="yc-reopenings">
    <p class="yc-reopenings-heading">Reopened Setup steps</p>
    <ul class="yc-reopenings-list" role="list">
        @foreach ($rows as $row)
            <li class="yc-reopenings-row" data-open="{{ $row['open'] ? 'true' : 'false' }}">
                <div class="yc-reopenings-row-head">
                    <span class="yc-reopenings-steps">{{ $row['steps'] }}</span>
                    <x-filament::badge :color="$row['open'] ? 'warning' : 'gray'" size="sm">{{ $row['open'] ? 'Open' : 'Closed' }}</x-filament::badge>
                    @if ($row['request'])
                        <x-filament::badge color="gray" size="sm">With a request</x-filament::badge>
                    @endif
                </div>
                <p class="yc-reopenings-text">{{ $row['reason'] }}</p>
                <p class="yc-reopenings-meta">Reopened {{ $row['opened'] }}@if ($row['closed']) · Closed {{ $row['closed'] }}@endif</p>
                <p class="yc-reopenings-meta">{{ $row['changed'] ? 'Changed: '.$row['changed'] : ($row['open'] ? 'Nothing changed yet.' : 'Nothing changed.') }}</p>
            </li>
        @endforeach
    </ul>
</div>
