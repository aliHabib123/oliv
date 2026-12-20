{{--
    Settings > Store details > Top-level categories: the client's collections to tick and reorder (card 6.16), then
    "How should your Home screen work?" (card 8.7, the sign-up step's component), beside the phone. The phone is drawn
    again from Livewire state on every change: ticks, order and the Home layout answer.
--}}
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
            <p class="text-sm text-gray-500 dark:text-gray-400">Top-level categories come from your store's collections (groups of products, like "Shoes" or "Sale"). Create one in Shopify, then reload this page.</p>
        @elseif ($categoryCollections !== [])
            <p class="text-sm text-gray-500 dark:text-gray-400">Tick the collections that become your top-level categories and use the arrows to put them in the order shoppers see them. Saving updates your store's category menu in Shopify for you: YottoCode manages that menu, so saving replaces what's in it.</p>

            {{-- Card 10.12: read-only while the categories step is closed (refused on the server too). --}}
            <fieldset @disabled($categoriesClosed) class="contents">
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

            <div class="pt-3">
                <x-home-layout-choice :options="$layoutOptions" :selected="$layout" name="store_home_layout_mode" wire-model="homeLayoutMode" />
            </div>

            @unless ($categoriesClosed)
                <div class="pt-2">
                    <x-filament::button wire:click="saveCategories" wire:loading.attr="disabled" wire:target="saveCategories" icon="heroicon-o-check">
                        Save top-level categories
                    </x-filament::button>
                </div>
            @endunless
            </fieldset>
        @endif
    </div>

    <x-slot:preview>
        @if ($categoryCollections !== [])
            @include('onboarding.preview.categories', ['preview' => $categoryPreview])
        @endif
    </x-slot:preview>
</x-editor-layout>
