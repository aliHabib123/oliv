{{--
    Card 8.8: the Home layout line (with "Change", which opens the switch dialog), the tab bar when the
    client has a Home screen for each top-level category, and the setup panel of a tab not started yet.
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
                </span>
            </p>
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

    @if (! $activeIsSetUp)
        <x-filament::section>
            <x-slot name="heading">Start the {{ $activeTitle }} Home screen</x-slot>
            <x-slot name="description">Start from a template made for your industry, copy another Home screen, or start empty. You can change every section afterwards.</x-slot>

            <div class="flex flex-col gap-6">
                <div class="flex flex-col gap-3">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Templates</h3>

                    @forelse ($presets as $preset)
                        @if ($loop->first)
                            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        @endif

                        <div class="flex flex-col overflow-hidden rounded-xl ring-1 ring-gray-950/10 dark:ring-white/10" wire:key="preset-{{ $preset->id }}">
                            @if ($preset->preview_image)
                                <img src="{{ \App\Support\StoredImage::url($preset->preview_image) }}" alt="" class="aspect-video w-full object-cover" />
                            @else
                                <div class="flex aspect-video w-full items-center justify-center bg-gray-100 text-xs text-gray-500 dark:bg-white/5 dark:text-gray-400">No picture</div>
                            @endif

                            <div class="flex items-center justify-between gap-2 p-3">
                                <span class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $preset->name }}</span>

                                <div class="flex shrink-0 gap-2">
                                    <x-filament::button size="xs" color="gray" wire:click="previewPreset({{ $preset->id }})">Preview</x-filament::button>
                                    <x-filament::button size="xs" wire:click="startFromPreset({{ $preset->id }})">Use</x-filament::button>
                                </div>
                            </div>
                        </div>

                        @if ($loop->last)
                            </div>
                        @endif
                    @empty
                        <p class="text-sm text-gray-500 dark:text-gray-400">There are no templates for your industry yet.</p>
                    @endforelse
                </div>

                @if (count($copySources))
                    <div class="flex flex-col gap-3">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Copy another Home screen</h3>

                        <div class="flex flex-wrap gap-2">
                            @foreach ($copySources as $source)
                                <x-filament::button.group wire:key="copy-{{ $source['id'] }}">
                                    <x-filament::button size="sm" color="gray" wire:click="previewTab({{ $source['id'] }})" icon="heroicon-o-eye" :tooltip="'Preview ' . $source['title']">
                                        <span class="sr-only">Preview</span>
                                    </x-filament::button>
                                    <x-filament::button size="sm" color="gray" wire:click="copyFromTab({{ $source['id'] }})">
                                        Copy {{ $source['title'] }}
                                    </x-filament::button>
                                </x-filament::button.group>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div>
                    <x-filament::button size="sm" color="gray" icon="heroicon-o-plus" wire:click="startEmpty">Start empty</x-filament::button>
                </div>
            </div>
        </x-filament::section>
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
