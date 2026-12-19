{{--
    Card 10.9: the optional Store listing under the Setup steps. Not a step: no number, not in the
    count, never in the way of "Submit my app".
--}}
<section class="yc-setup-part yc-setup-optional" aria-labelledby="yc-setup-optional">
    <div class="yc-setup-part-head">
        <h2 class="yc-setup-part-heading" id="yc-setup-optional">Optional</h2>
        <p class="yc-setup-part-note">Not needed to submit your app.</p>
    </div>

    <ul class="yc-setup-steps" role="list">
        <li class="yc-setup-step" data-step="store_listing" data-state="{{ $storeListing['locked'] ? 'locked' : 'optional' }}">
            <span class="yc-setup-step-marker" aria-hidden="true">
                <x-filament::icon :icon="$storeListing['locked'] ? 'heroicon-m-lock-closed' : 'heroicon-m-device-phone-mobile'" class="yc-setup-step-marker-icon" />
            </span>

            <div class="yc-setup-step-body">
                <div class="yc-setup-step-head">
                    <h3 class="yc-setup-step-title">Store listing</h3>
                    <x-filament::badge color="gray" class="yc-setup-step-status">Optional</x-filament::badge>
                </div>

                <p class="yc-setup-step-what">{{ \App\Filament\Pages\StoreListing::OPTIONAL_NOTE }}</p>
                <p class="yc-setup-step-why"><span class="yc-setup-step-why-label">What:</span> Your app's name, description and screenshots on the App Store and Google Play.</p>

                @if ($storeListing['locked'])
                    <p class="yc-setup-step-missing">Opens when the first {{ count(\App\Services\Setup\SetupChecklist::CRITICAL) }} steps are done.</p>
                @elseif ($storeListing['updated'])
                    <p class="yc-setup-step-time" data-store-listing-updated>
                        <x-filament::icon icon="heroicon-m-clock" class="yc-setup-step-time-icon" />
                        Last updated {{ $storeListing['updated'] }}
                    </p>
                @endif
            </div>

            @unless ($storeListing['locked'])
                <div class="yc-setup-step-actions">
                    @if ($storeListing['action'])
                        <x-filament::button tag="a" :href="$storeListing['action']['url']" color="gray" outlined class="yc-setup-step-button">
                            {{ $storeListing['action']['label'] }}
                        </x-filament::button>
                    @else
                        <p class="yc-setup-step-ask">Your account owner or an admin can fill this in.</p>
                    @endif

                    @if ($storeListing['guide'])
                        <x-filament::link :href="$storeListing['guide']" target="_blank" size="sm" color="gray" icon="heroicon-o-question-mark-circle" class="yc-setup-step-guide">Guide</x-filament::link>
                    @endif
                </div>
            @endunless
        </li>
    </ul>
</section>
