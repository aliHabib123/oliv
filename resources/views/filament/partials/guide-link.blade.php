{{-- Card 5.5: a "How to set this up" link to a guide, next to the form it explains (GuideLink). --}}
@if ($link)
    <p class="yc-guide-link">
        <x-filament::link
            :href="$link['url']"
            target="_blank"
            icon="heroicon-o-question-mark-circle"
            size="sm"
        >{{ $link['label'] }}</x-filament::link>
        <span class="yc-guide-link-title">{{ $link['title'] }}</span>
    </p>
@endif
