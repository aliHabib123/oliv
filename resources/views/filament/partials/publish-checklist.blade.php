{{-- Card 5.4: the Ready to publish checklist lines, shared by the client's Overview and the staff Client form. --}}
<ul class="yc-publish-checklist" role="list">
    @foreach ($lines as $line)
        <li class="yc-publish-checklist-line" data-line="{{ $line['key'] }}" data-state="{{ $line['done'] ? 'done' : 'missing' }}">
            <x-filament::icon
                :icon="$line['done'] ? 'heroicon-s-check-circle' : 'heroicon-o-minus-circle'"
                class="yc-publish-checklist-icon"
            />
            <div class="yc-publish-checklist-body">
                <p class="yc-publish-checklist-label">
                    {{ $line['label'] }}
                    <span class="sr-only">{{ $line['done'] ? '(done)' : '(missing)' }}</span>
                </p>
                @unless ($line['done'])
                    <p class="yc-publish-checklist-missing">{{ $line['missing'] }}</p>
                @endunless
            </div>
            @if (($line['link'] ?? null) || ($line['guide'] ?? null))
                <div class="yc-publish-checklist-links">
                    @if ($line['guide'] ?? null)
                        {{-- Card 5.5: the setup guide for this line, in a new tab. --}}
                        <x-filament::link :href="$line['guide']['url']" target="_blank" size="sm" color="gray" icon="heroicon-o-question-mark-circle" class="yc-publish-checklist-guide">{{ $line['guide']['label'] }}</x-filament::link>
                    @endif
                    @if ($line['link'] ?? null)
                        <x-filament::link :href="$line['link']['url']" size="sm" class="yc-publish-checklist-link">{{ $line['link']['label'] }}</x-filament::link>
                    @endif
                </div>
            @endif
        </li>
    @endforeach
</ul>
