{{-- Card 5.5: the guides the user may read, or one guide. --}}
<x-filament-panels::page>
    @if ($open)
        <x-filament::section class="yc-guide-page" data-guide="{{ $open->value }}">
            <article class="yc-guide">
                @include($open->view(), ['guide' => $open])
            </article>

            <x-slot name="footer">
                <p class="yc-guide-footer">
                    Stuck? Email <x-filament::link :href="'mailto:'.$supportEmail">{{ $supportEmail }}</x-filament::link> and tell us which step you’re on.
                    <x-filament::link :href="\App\Filament\Pages\SetupGuides::getUrl()" icon="heroicon-o-arrow-left">All guides</x-filament::link>
                </p>
            </x-slot>
        </x-filament::section>
    @else
        <p class="yc-guide-intro">Short steps for the things you set up outside YottoCode. Each form links to its guide too.</p>

        @foreach ($groups as $group => $guides)
            <x-filament::section :heading="$group" :id="\Illuminate\Support\Str::slug($group)" class="yc-guide-group">
                <ul class="yc-guide-list" role="list">
                    @foreach ($guides as $guide)
                        <li class="yc-guide-list-item" data-guide="{{ $guide->value }}">
                            <x-filament::link :href="$guide->url()" class="yc-guide-list-title">{{ $guide->title() }}</x-filament::link>
                            <p class="yc-guide-list-summary">{{ $guide->summary() }}</p>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endforeach
    @endif
</x-filament-panels::page>
