{{--
    Card 8.8: the "Add section" gallery, shared by the Home screen and landing pages (card 8.9, BuildsSections).
    The client's theme's section types in groups (Banners, Products, Categories, Text), each a card with a small
    picture; a click adds it (callMountedAction with the type). A type there's no room for is shown, but can't be
    picked, with the reason. $groups: BuildsSections::sectionGallery(). Styles: theme.css (.yc-gallery*).
--}}
<div class="yc-gallery" data-section-gallery>
    @foreach ($groups as $group)
        <section class="yc-gallery-group" aria-labelledby="yc-gallery-{{ \Illuminate\Support\Str::slug($group['label']) }}">
            <h3 class="yc-gallery-group-title" id="yc-gallery-{{ \Illuminate\Support\Str::slug($group['label']) }}">{{ $group['label'] }}</h3>

            <div class="yc-gallery-grid">
                @foreach ($group['types'] as $item)
                    <button
                        type="button"
                        class="yc-gallery-card"
                        data-gallery-type="{{ $item['type'] }}"
                        @if ($item['available'])
                            wire:click="callMountedAction(@js(['type' => $item['type']]))"
                        @else
                            disabled aria-disabled="true"
                        @endif
                    >
                        <span class="yc-gallery-picture">@include('filament.section-builder.thumb', ['type' => $item['type']])</span>
                        <span class="yc-gallery-name">{{ $item['name'] }}</span>
                        <span class="yc-gallery-text">{{ $item['text'] }}</span>
                    </button>
                @endforeach
            </div>
        </section>
    @endforeach
</div>
