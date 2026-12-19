{{--
    Card 8.8, under the section list: the empty state while there are no sections (never a blank page), else
    the Add section button that opens the gallery (HomeScreen::addSectionAction()). Data: HomeScreen::emptyStateData().
--}}
@if ($empty)
    @include('filament.pages.home-screen.empty-state')
@elseif ($canAdd)
    <div class="yc-section-adder">
        <x-filament::button color="gray" icon="heroicon-m-plus" wire:click="mountAction('addSection')" data-add-section>
            Add section
        </x-filament::button>
    </div>
@else
    <p class="yc-section-adder-note">Your Home has every section your app’s design allows.</p>
@endif
