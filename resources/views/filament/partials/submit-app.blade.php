{{-- Card 10.3: "Submit my app" (App\Filament\Concerns\SubmitsApp), on Setup and on the Overview. --}}
@php($submit = $this->submitAppState())
@if ($submit['shown'] && ($submit['button'] || $submit['note']))
    <div class="yc-submit-app" data-ready="{{ $submit['button'] && $submit['left'] === [] ? 'true' : 'false' }}">
        @if ($submit['note'])
            <p class="yc-submit-app-note" id="yc-submit-app-note">{{ $submit['note'] }}</p>
        @endif
        @if ($submit['button'])
            <div class="yc-submit-app-button">
                {{ $this->submitAppAction }}
            </div>
        @endif
    </div>
@endif
