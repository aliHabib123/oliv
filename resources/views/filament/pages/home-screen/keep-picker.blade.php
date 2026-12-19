{{--
    Card 8.8, "Switch to one Home screen": which tab to keep as the Home, each choice with a small phone of
    what it holds (its draft, else what shoppers see). Plain radios, so it works with the keyboard and
    screen readers. $options from ManagesHomeTabs::keepOptions(). Styles: theme.css (.yc-keep-*).
--}}
<fieldset class="yc-keep-picker" data-keep-picker>
    <legend class="sr-only">Tab to keep as your Home screen</legend>

    @foreach ($options as $option)
        @php($screen = $option['screen'])
        <label class="yc-keep-option" wire:key="keep-{{ $option['value'] }}">
            <input
                type="radio"
                class="yc-keep-input"
                value="{{ $option['value'] }}"
                wire:model="{{ $getStatePath() }}"
                data-keep-option="{{ $option['value'] }}"
            >
            <span class="yc-keep-card">
                @if ($screen['font_url'] ?? null)
                    <link rel="stylesheet" href="{{ $screen['font_url'] }}">
                @endif
                <x-phone-frame size="xs" :inert="true" dir="{{ $screen['dir'] }}" lang="{{ $screen['locale'] }}" style="{{ $screen['style'] }}">
                    @forelse ($screen['sections'] as $section)
                        @include('livewire.partials.preview-section', ['section' => $section, 'index' => $loop->index, 'preview' => $screen])
                    @empty
                        <p class="yc-app-empty" dir="ltr" lang="en">No sections yet.</p>
                    @endforelse
                </x-phone-frame>
                <span class="yc-keep-title">{{ $option['title'] }}</span>
                <span class="yc-keep-note">{{ $option['note'] }}</span>
                <span class="yc-keep-tick" aria-hidden="true">@svg('heroicon-s-check-circle')</span>
            </span>
        </label>
    @endforeach
</fieldset>
