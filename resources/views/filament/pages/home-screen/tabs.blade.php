{{--
    Card 8.8: the Home layout line (with "Change", which opens the switch dialog), the tab bar when the
    client has a Home screen for each top-level category, and the empty state of a tab not started yet.
    Data comes from ManagesHomeTabs::tabsViewData(). Styles: resources/css/filament/admin/theme.css (.yc-home-layout*).
--}}
@php
    $stateBadge = [
        \App\Models\HomeTab::STATE_PUBLISHED => ['Published', 'success'],
        \App\Models\HomeTab::STATE_DRAFT => ['Draft changes', 'info'],
        \App\Models\HomeTab::STATE_NOT_STARTED => ['Not started', 'gray'],
    ];
    $chosen = $layout['chosen'];
    $tabsChosen = $chosen === \App\Enums\HomeLayoutMode::PerCategory;
@endphp

<div class="flex flex-col gap-4">
    <div class="yc-home-layout" data-home-layout="{{ $chosen->value }}">
        <div class="yc-home-layout-text">
            <span class="yc-home-layout-label">Home layout</span>
            <span class="yc-home-layout-value">{{ \App\Services\Home\HomeLayoutChoice::titles()[$chosen->value] }}</span>
        </div>

        @if ($layout['editing_live'])
            <p class="yc-home-layout-pending" data-home-layout-live>
                @svg('heroicon-m-eye', 'yc-home-layout-pending-icon', ['aria-hidden' => 'true'])
                <span>
                    You’re editing what shoppers see now. Your new layout, {{ $layout['new']->label() }}, waits to be published.
                    <x-filament::link tag="button" size="sm" wire:click="editLive(false)" data-home-layout-back>Back to your new layout</x-filament::link>
                </span>
            </p>
        @else
            <x-filament::link
                tag="button"
                size="sm"
                icon="heroicon-m-arrows-right-left"
                wire:click="mountAction('{{ $tabsChosen ? 'switchToSingle' : 'switchToTabs' }}')"
                data-home-layout-change
            >
                Change<span class="sr-only"> Home layout</span>
            </x-filament::link>

            @if ($layout['pending'])
                <p class="yc-home-layout-pending" data-home-layout-pending>
                    @svg('heroicon-m-clock', 'yc-home-layout-pending-icon', ['aria-hidden' => 'true'])
                    <span>
                        Not published yet: shoppers still see {{ $layout['served']->label() }}.
                        @if ($tabsChosen && $layout['total_tabs'] > 0)
                            They see your tabs once every one is published ({{ $layout['published_tabs'] }} of {{ $layout['total_tabs'] }} done).
                        @else
                            Publish to switch.
                        @endif
                        <x-filament::link tag="button" size="sm" wire:click="editLive" data-home-layout-edit-live>Edit what shoppers see now</x-filament::link>
                    </span>
                </p>
            @endif
        @endif
    </div>

    @if ($layout['no_categories'])
        <x-filament::callout icon="heroicon-o-information-circle" color="info">
            <x-slot name="heading">Pick your top-level categories</x-slot>
            <x-slot name="description">
                Each top-level category gets its own Home screen here, as a tab. Pick them in
                <x-filament::link :href="\App\Filament\Pages\Settings\StoreDetails::getUrl()">Store details</x-filament::link>.
                Until then, shoppers see this one Home screen.
            </x-slot>
        </x-filament::callout>
    @endif

    @if (count($tabs))
        <x-filament::tabs label="Home screen for each top-level category" class="overflow-x-auto">
            @foreach ($tabs as $tab)
                <x-filament::tabs.item
                    :active="$tab['handle'] === $activeTab"
                    :badge="$stateBadge[$tab['state']][0] ?? null"
                    :badge-color="$stateBadge[$tab['state']][1] ?? null"
                    wire:click="selectTab({{ \Illuminate\Support\Js::from($tab['handle']) }})"
                    wire:key="home-tab-{{ $tab['handle'] }}"
                    data-home-tab="{{ $tab['handle'] }}"
                    data-home-tab-state="{{ $tab['state'] }}"
                >
                    {{ $tab['title'] }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
    @endif

    @if (! $activeIsSetUp && isset($emptyState))
        @include('filament.pages.home-screen.empty-state', $emptyState)
    @endif

    @if ($previewOpen)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center bg-gray-950/75 p-4"
            wire:click="closePreview"
            x-data
            x-on:keydown.escape.window="$wire.closePreview()"
        >
            <div class="flex max-h-[90vh] flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900" wire:click.stop>
                <div class="flex items-center justify-between gap-4 border-b border-gray-950/5 px-4 py-3 dark:border-white/10">
                    <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $previewTitle }}</h3>
                    <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" label="Close preview" wire:click="closePreview" />
                </div>

                <div class="flex justify-center overflow-y-auto bg-gray-100 p-6 dark:bg-gray-950">
                    @livewire(\App\Livewire\HomeScreenPreview::class, ['sections' => $previewSections, 'followsEditor' => false], key('home-preview-modal-' . md5($previewTitle . count($previewSections))))
                </div>
            </div>
        </div>
    @endif
</div>
