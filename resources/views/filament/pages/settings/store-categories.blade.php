{{-- Settings > Store details > Categories: the client's collections to tick and reorder, beside the phone preview (card 6.16). --}}
<x-editor-layout wire:init="loadCategoryCollections" data-store-categories>
    <div class="space-y-3">
        @if ($categoriesError)
            <x-filament::callout icon="heroicon-o-exclamation-triangle" color="danger">
                <x-slot name="heading">{{ $categoriesError }}</x-slot>
            </x-filament::callout>
        @endif

        @if (! $categoriesLoaded && ! $categoriesError)
            <p class="text-sm text-gray-500 dark:text-gray-400">Loading your collections...</p>
        @elseif ($categoryCollections === [] && ! $categoriesError)
            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">We didn't find any collections in your store yet.</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">Categories come from your store's collections (groups of products, like "Shoes" or "Sale"). Create one in Shopify, then reload this page.</p>
        @elseif ($categoryCollections !== [])
            <p class="text-sm text-gray-500 dark:text-gray-400">Tick the collections that become your categories. Use the arrows to put them in the order shoppers see them, then press "Save categories".</p>

            <ul class="divide-y divide-gray-100 dark:divide-white/10 max-h-[28rem] overflow-y-auto" data-category-list>
                @foreach ($categoryCollections as $collection)
                    <li wire:key="category-{{ $collection['id'] }}" class="flex items-center gap-3 py-2" data-category-id="{{ $collection['id'] }}">
                        <label class="flex flex-1 min-w-0 items-center gap-3 cursor-pointer">
                            <input type="checkbox" value="{{ $collection['id'] }}" wire:model.live="categoryIds"
                                class="fi-checkbox-input rounded border-gray-300 dark:border-white/20" />
                            <span class="h-10 w-10 shrink-0 overflow-hidden rounded-lg bg-gray-100 dark:bg-white/5 flex items-center justify-center">
                                @if ($collection['image_url'])
                                    <img src="{{ $collection['image_url'] }}" alt="" class="h-full w-full object-cover">
                                @else
                                    <x-filament::icon icon="heroicon-o-squares-2x2" class="h-5 w-5 text-gray-400" />
                                @endif
                            </span>
                            <span class="truncate text-sm text-gray-900 dark:text-gray-100">{{ $collection['title'] }}</span>
                        </label>
                        <span class="flex shrink-0 gap-1">
                            <x-filament::icon-button icon="heroicon-m-arrow-up" color="gray" size="sm" :label="'Move '.$collection['title'].' up'"
                                wire:click="moveCategory('{{ $collection['id'] }}', 'up')" :disabled="$loop->first" />
                            <x-filament::icon-button icon="heroicon-m-arrow-down" color="gray" size="sm" :label="'Move '.$collection['title'].' down'"
                                wire:click="moveCategory('{{ $collection['id'] }}', 'down')" :disabled="$loop->last" />
                        </span>
                    </li>
                @endforeach
            </ul>

            <div>
                <x-filament::button wire:click="saveCategories" wire:loading.attr="disabled" wire:target="saveCategories" icon="heroicon-o-check">
                    Save categories
                </x-filament::button>
            </div>
        @endif
    </div>

    <x-slot:preview>
        @if ($categoryCollections !== [])
            @include('onboarding.preview.categories', ['screen' => $categoryScreen, 'appName' => $categoryAppName, 'categories' => $categoryPreview])
        @endif
    </x-slot:preview>
</x-editor-layout>
