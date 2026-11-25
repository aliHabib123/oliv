{{--
    Above the section editor: draft status, what the client can add here, and any saved
    sections their theme doesn't include (left out of the editor, dropped on the next publish).
--}}
<div class="yc-home-editor-intro flex flex-col gap-3">
    <div class="yc-home-draft-status" data-draft-state="{{ $draft['state'] }}">
        @switch($draft['state'])
            @case('draft')
                <x-filament::badge color="info">Unpublished changes</x-filament::badge>
                <span>Draft saved {{ $draft['saved'] }}. Shoppers still see the version published {{ $draft['published'] }}.</span>
                @break
            @case('never_published')
                <x-filament::badge color="warning">Not published</x-filament::badge>
                <span>Shoppers don’t see this tab until you publish it.</span>
                @break
            @case('published')
                <x-filament::badge color="success">Published</x-filament::badge>
                <span>Shoppers see this version, published {{ $draft['published'] }}.</span>
                @break
            @default
                <span>Changes are saved as a draft. Shoppers see them once you publish.</span>
        @endswitch
    </div>

    <p class="text-sm text-gray-600 dark:text-gray-300">
        Add, hide and drag sections to build this tab.
        @if ($themeName)
            You can use the sections your {{ $themeName }} theme includes.
        @endif
        Text can be written in English and Arabic; shoppers using Arabic see English where there is no Arabic text.
    </p>

    @if (! empty($leftOut))
        <x-filament::callout icon="heroicon-o-exclamation-triangle" color="warning">
            <x-slot name="heading">Some sections aren’t part of your theme</x-slot>
            <x-slot name="description">
                {{ implode(', ', $leftOut) }} {{ count($leftOut) === 1 ? 'isn’t' : 'aren’t' }} available in your theme, so
                {{ count($leftOut) === 1 ? 'it isn’t' : 'they aren’t' }} shown to shoppers or listed here.
                Publishing this tab removes {{ count($leftOut) === 1 ? 'it' : 'them' }} for good.
            </x-slot>
        </x-filament::callout>
    @endif
</div>
