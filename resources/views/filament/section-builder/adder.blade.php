{{--
    Card 8.8, under the section list (shared with landing pages, card 8.9): the page's empty state while there
    are no sections ($emptyView, when the page has one; the Home never shows a blank page), else the Add section
    button that opens the gallery (BuildsSections::addSectionAction()), with $emptyText over it while the list is
    empty, or $full when nothing more fits.
--}}
@if ($empty && ($emptyView ?? null))
    @include($emptyView)
@elseif ($canAdd)
    <div class="yc-section-adder">
        @if ($empty && ($emptyText ?? null))
            <p class="yc-section-adder-note">{{ $emptyText }}</p>
        @endif
        <x-filament::button color="gray" icon="heroicon-m-plus" wire:click="mountAction('addSection')" data-add-section>
            Add section
        </x-filament::button>
    </div>
@else
    <p class="yc-section-adder-note">{{ $full }}</p>
@endif
