{{--
    Home screen tab bar and, for a category without a tab yet, the setup panel.
    Data comes from ManagesHomeTabs::tabsViewData().
--}}
@php
    $stateBadge = [
        'hidden' => ['Hidden', 'gray'],
        'not_set_up' => ['Not set up', 'warning'],
        'not_published' => ['Not published', 'warning'],
        'draft' => ['Unpublished changes', 'info'],
        'empty' => ['Empty', 'gray'],
    ];
@endphp

<div class="flex flex-col gap-4">
    <x-filament::tabs label="Home screen tabs" class="overflow-x-auto">
        @foreach ($tabs as $tab)
            <x-filament::tabs.item
                :active="$tab['handle'] === $activeTab"
                :badge="$stateBadge[$tab['state']][0] ?? null"
                :badge-color="$stateBadge[$tab['state']][1] ?? null"
                wire:click="selectTab({{ $tab['handle'] === null ? 'null' : \Illuminate\Support\Js::from($tab['handle']) }})"
                wire:key="home-tab-{{ $tab['handle'] ?? 'default' }}"
            >
                {{ $tab['title'] }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if (! $categoryMenuReady && count($tabs) === 1)
        <x-filament::callout icon="heroicon-o-information-circle" color="info">
            <x-slot name="heading">Want a Home screen for each top-level category?</x-slot>
            <x-slot name="description">
                Pick your top-level categories and choose "A Home screen for each top-level category" in
                <x-filament::link :href="\App\Filament\Pages\Settings\StoreDetails::getUrl()">Store details</x-filament::link>,
                and each one gets its own tab here.
                Until then, shoppers see the default tab.
            </x-slot>
        </x-filament::callout>
    @endif

    @if ($activeIsCategory)
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-600 dark:text-gray-300">
                @if (! $activeIsPublished)
                    This tab isn’t published yet; shoppers browsing {{ $activeTitle }} see the default tab until you publish it.
                @elseif ($activeIsShown)
                    Shoppers browsing {{ $activeTitle }} see this tab.
                @else
                    This tab is hidden; shoppers browsing {{ $activeTitle }} see the default tab.
                @endif
            </p>

            @if ($activeIsPublished)
                <x-filament::button
                    size="sm"
                    :color="$activeIsShown ? 'gray' : 'primary'"
                    :icon="$activeIsShown ? 'heroicon-o-eye-slash' : 'heroicon-o-eye'"
                    wire:click="toggleShown"
                >
                    {{ $activeIsShown ? 'Hide tab' : 'Show tab' }}
                </x-filament::button>
            @endif
        </div>
    @endif

    @if (! $activeIsSetUp)
        <x-filament::section>
            <x-slot name="heading">Set up the {{ $activeTitle }} tab</x-slot>
            <x-slot name="description">Start from a preset made for your app, copy another tab, or start empty. You can change every section afterwards.</x-slot>

            <div class="flex flex-col gap-6">
                <div class="flex flex-col gap-3">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Presets</h3>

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
                        <p class="text-sm text-gray-500 dark:text-gray-400">There are no presets for your app yet.</p>
                    @endforelse
                </div>

                @if (count($copySources))
                    <div class="flex flex-col gap-3">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Copy another tab</h3>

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
