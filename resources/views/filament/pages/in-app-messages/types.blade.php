{{-- Card 8.10: the four kinds of in-app message as cards, each with a small drawing of where it shows. --}}
<div class="yc-inapp-types" role="radiogroup" aria-label="Type of message">
    @foreach (\App\Models\InAppMessage::TYPES as $type => $label)
        <button
            type="button"
            role="radio"
            wire:click="chooseType(@js($type))"
            wire:key="inapp-type-{{ $type }}"
            aria-checked="{{ $current === $type ? 'true' : 'false' }}"
            @class(['yc-inapp-type', 'yc-inapp-type-on' => $current === $type])
            data-inapp-type="{{ $type }}"
        >
            <span class="yc-inapp-type-drawing yc-inapp-type-drawing-{{ $type }}" aria-hidden="true"><span></span></span>
            <span class="yc-inapp-type-name">{{ $label }}</span>
            <span class="yc-inapp-type-text">{{ \App\Models\InAppMessage::TYPE_DESCRIPTIONS[$type] }}</span>
            <span class="yc-inapp-type-ratio">Picture {{ \App\Models\InAppMessage::RATIOS[\App\Models\InAppMessage::RATIO_NAMES[$type]] }}</span>
        </button>
    @endforeach
</div>
