{{--
    Card 8.8: a small picture of a section type for the Add section gallery: the section as it sits on a
    phone screen, drawn in two tones (currentColor, picked up from .yc-gallery-picture in light and dark).
--}}
<svg viewBox="0 0 120 80" class="yc-section-thumb" aria-hidden="true" focusable="false">
    <rect x="0" y="0" width="120" height="80" rx="8" class="yc-thumb-screen"/>
    @switch($type)
        @case('announcement_bar')
            <rect x="0" y="0" width="120" height="16" rx="0" class="yc-thumb-strong"/>
            <rect x="34" y="6" width="52" height="4" rx="2" class="yc-thumb-on"/>
            <rect x="10" y="26" width="100" height="44" rx="6" class="yc-thumb-soft"/>
            @break
        @case('hero')
            <rect x="8" y="8" width="104" height="56" rx="6" class="yc-thumb-strong"/>
            <rect x="16" y="44" width="34" height="10" rx="5" class="yc-thumb-on"/>
            <circle cx="54" cy="71" r="2" class="yc-thumb-strong"/><circle cx="60" cy="71" r="2" class="yc-thumb-soft"/><circle cx="66" cy="71" r="2" class="yc-thumb-soft"/>
            @break
        @case('promo_banner')
            <rect x="8" y="14" width="104" height="44" rx="6" class="yc-thumb-strong"/>
            <rect x="16" y="26" width="44" height="6" rx="3" class="yc-thumb-on"/>
            <rect x="16" y="38" width="28" height="4" rx="2" class="yc-thumb-on"/>
            @break
        @case('banner_pair')
            <rect x="8" y="16" width="50" height="48" rx="6" class="yc-thumb-strong"/>
            <rect x="62" y="16" width="50" height="48" rx="6" class="yc-thumb-soft"/>
            @break
        @case('banner_grid')
            <rect x="8" y="8" width="104" height="22" rx="5" class="yc-thumb-strong"/>
            <rect x="8" y="34" width="50" height="38" rx="5" class="yc-thumb-soft"/>
            <rect x="62" y="34" width="50" height="17" rx="5" class="yc-thumb-strong"/>
            <rect x="62" y="55" width="50" height="17" rx="5" class="yc-thumb-soft"/>
            @break
        @case('tile_rail')
            <rect x="8" y="8" width="40" height="5" rx="2.5" class="yc-thumb-strong"/>
            <rect x="8" y="20" width="30" height="52" rx="5" class="yc-thumb-strong"/>
            <rect x="42" y="20" width="30" height="52" rx="5" class="yc-thumb-soft"/>
            <rect x="76" y="20" width="30" height="52" rx="5" class="yc-thumb-soft"/>
            <rect x="110" y="20" width="10" height="52" rx="3" class="yc-thumb-soft"/>
            @break
        @case('product_rail')
            <rect x="8" y="8" width="40" height="5" rx="2.5" class="yc-thumb-strong"/>
            <rect x="96" y="8" width="16" height="4" rx="2" class="yc-thumb-soft"/>
            @foreach ([8, 46, 84] as $x)
                <rect x="{{ $x }}" y="20" width="32" height="36" rx="4" class="yc-thumb-soft"/>
                <rect x="{{ $x }}" y="60" width="24" height="4" rx="2" class="yc-thumb-strong"/>
                <rect x="{{ $x }}" y="67" width="14" height="4" rx="2" class="yc-thumb-accent"/>
            @endforeach
            @break
        @case('shop_by_category')
            <rect x="8" y="8" width="44" height="5" rx="2.5" class="yc-thumb-strong"/>
            @foreach ([[8, 20], [46, 20], [84, 20], [8, 48], [46, 48], [84, 48]] as [$x, $y])
                <rect x="{{ $x }}" y="{{ $y }}" width="28" height="24" rx="4" class="{{ $loop->index % 2 ? 'yc-thumb-soft' : 'yc-thumb-strong' }}"/>
            @endforeach
            @break
        @case('shop_by_brand')
            <rect x="8" y="8" width="40" height="5" rx="2.5" class="yc-thumb-strong"/>
            @foreach ([22, 60, 98] as $cx)
                <circle cx="{{ $cx }}" cy="40" r="14" class="yc-thumb-soft"/>
                <rect x="{{ $cx - 8 }}" y="38" width="16" height="4" rx="2" class="yc-thumb-strong"/>
                <rect x="{{ $cx - 10 }}" y="60" width="20" height="4" rx="2" class="yc-thumb-strong"/>
            @endforeach
            @break
        @default
            <rect x="10" y="10" width="100" height="60" rx="6" class="yc-thumb-soft"/>
    @endswitch
</svg>
