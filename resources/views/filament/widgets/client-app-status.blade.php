<x-filament-widgets::widget class="yc-app-status">
    <x-filament::section heading="Your app" description="Where your app is on its way to the App Store and Google Play.">
        @include('filament.partials.open-requests', ['requests' => $requests])

        {{-- Card 10.4: each platform with its own status and timeline. --}}
        @include('filament.partials.app-platforms', ['platforms' => $platforms, 'interactive' => $interactive])

        @if ($guides !== [])
            {{-- Card 5.5: accounts the client opens for their app, with the guide for each. --}}
            <div class="yc-app-status-guides">
                <p class="yc-app-status-guides-heading">Before we can publish your app</p>
                <ul role="list">
                    @foreach ($guides as $guide)
                        <li data-guide="{{ $guide->value }}">
                            <x-filament::link :href="$guide->url()" target="_blank" icon="heroicon-o-question-mark-circle">{{ $guide->title() }}</x-filament::link>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </x-filament::section>

    <x-filament-actions::modals />
</x-filament-widgets::widget>
