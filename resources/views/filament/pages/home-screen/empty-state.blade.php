{{--
    Card 8.8: a Home or tab without sections offers two ways to start: the client's template, or the first
    section from the gallery. Copying another Home screen and the industry's other templates stay one step
    further down. Data: HomeScreen::emptyStateData(). Styles: theme.css (.yc-home-empty*).
--}}
<div class="yc-home-empty" data-home-empty>
    <div class="yc-home-empty-art" aria-hidden="true">
        @svg('heroicon-o-squares-plus', 'yc-home-empty-icon')
    </div>
    <h3 class="yc-home-empty-title">Start {{ $title }}</h3>
    <p class="yc-home-empty-text">Shoppers see nothing here yet. Start from your template and change what you like, or build it one section at a time.</p>

    <div class="yc-home-empty-actions">
        @if ($template)
            <x-filament::button icon="heroicon-m-sparkles" wire:click="startFromTemplate" data-start-from-template>
                Start from template
            </x-filament::button>
        @endif
        <x-filament::button :color="$template ? 'gray' : 'primary'" icon="heroicon-m-plus" wire:click="mountAction('addSection')" data-add-first-section>
            Add your first section
        </x-filament::button>
    </div>

    @if ($template)
        <p class="yc-home-empty-note">Your template: {{ $template }}</p>
    @endif

    @if (count($copySources) || count($presets) || ($notStarted ?? false))
        <details class="yc-home-empty-more">
            <summary>More ways to start</summary>

            @if (count($copySources))
                <div class="yc-home-empty-group">
                    <h4>Copy another Home screen</h4>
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

            @if (count($presets))
                <div class="yc-home-empty-group">
                    <h4>Templates for your industry</h4>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($presets as $preset)
                            <x-filament::button.group wire:key="preset-{{ $preset->id }}">
                                <x-filament::button size="sm" color="gray" wire:click="previewPreset({{ $preset->id }})" icon="heroicon-o-eye" :tooltip="'Preview ' . $preset->name">
                                    <span class="sr-only">Preview</span>
                                </x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="startFromPreset({{ $preset->id }})">
                                    {{ $preset->name }}
                                </x-filament::button>
                            </x-filament::button.group>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($notStarted ?? false)
                <x-filament::link tag="button" size="sm" wire:click="startEmpty">Start empty and add sections later</x-filament::link>
            @endif
        </details>
    @endif
</div>
