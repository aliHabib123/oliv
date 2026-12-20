{{-- Card 10.6: staff's open requests for information, on the Overview and Setup; answered on Messages. --}}
@if ($requests->isNotEmpty())
    <div class="yc-app-status-reason yc-open-requests" role="alert">
        <p class="yc-app-status-reason-heading">{{ __('app_status.tracking.requests_heading') }}</p>
        <ul role="list">
            @foreach ($requests as $request)
                <li class="yc-app-status-reason-text">{{ $request->question }}</li>
            @endforeach
        </ul>
        <x-filament::link :href="\App\Filament\Pages\Messages::getUrl()" icon="heroicon-m-arrow-right" icon-position="after" size="sm">{{ __('app_status.tracking.answer_requests') }}</x-filament::link>
    </div>
@endif
