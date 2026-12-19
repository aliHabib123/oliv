{{--
    Card 10.9: one device size's store listing pictures, served from the private disk. The client's
    Store listing page lets them be removed ($removable); the staff tab only shows them.
--}}
<div class="yc-store-assets" data-asset-kind="{{ $kind->value }}">
    <p class="yc-store-assets-heading">
        {{ $kind->label() }}
        <span class="yc-store-assets-count">{{ count($assets) }} of {{ $kind->maxFiles() }}</span>
    </p>

    @if ($assets === [])
        <p class="yc-store-assets-empty">None yet.</p>
    @else
        <ul class="yc-store-assets-list" role="list">
            @foreach ($assets as $asset)
                <li class="yc-store-asset" wire:key="store-asset-{{ $asset->id }}">
                    <a href="{{ $asset->url() }}" target="_blank" rel="noopener" class="yc-store-asset-link">
                        <img src="{{ $asset->url() }}" alt="{{ $kind->label() }} {{ $loop->iteration }}" loading="lazy" class="yc-store-asset-image" data-orientation="{{ $asset->width >= $asset->height ? 'landscape' : 'portrait' }}">
                    </a>
                    <span class="yc-store-asset-size">{{ $asset->width }} × {{ $asset->height }}</span>
                    @if ($removable)
                        <x-filament::link
                            tag="button"
                            type="button"
                            size="sm"
                            color="danger"
                            wire:click="removeAsset({{ $asset->id }})"
                            wire:confirm="Remove this picture?"
                        >Remove<span class="sr-only"> {{ $kind->label() }} {{ $loop->iteration }}</span></x-filament::link>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
