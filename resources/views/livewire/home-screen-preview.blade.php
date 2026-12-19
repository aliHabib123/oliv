{{--
    Phone preview of a home tab (App\Livewire\HomeScreenPreview). Layout and look live in
    the admin theme (.yc-preview / x-phone-frame / .yc-app-*); the client's theme tokens arrive
    as CSS custom properties on the screen element only.
--}}
<div class="yc-preview">
    @if ($preview)
        @if ($preview['font_url'])
            <link rel="stylesheet" href="{{ $preview['font_url'] }}">
        @endif

        <x-phone-frame
                dir="{{ $preview['dir'] }}"
                lang="{{ $preview['locale'] }}"
                data-preview-locale="{{ $preview['locale'] }}"
                style="{{ $preview['style'] }}"
            >
                @if ($header)
                    {{-- Card 8.8: the whole Home as the app draws it (the Branding phone's header and tab bar, card 8.6). --}}
                    @php
                        $w = $header['words'];
                        $parts = $header['parts'];
                        $part = fn (?string $key): string => '';
                    @endphp
                    <div class="yc-home-view" data-yc-home-view>
                        @include('components.branding-preview.home-header', ['preview' => $header])

                        @forelse ($preview['sections'] as $section)
                            @include('livewire.partials.preview-section', ['section' => $section, 'index' => $loop->index, 'preview' => $preview])
                        @empty
                            <p class="yc-app-empty" dir="ltr" lang="en">No sections yet. Add one to see it here.</p>
                        @endforelse

                        @include('components.branding-preview.tab-bar', ['preview' => $header, 'selected' => 'home'])
                    </div>
                @else
                    @forelse ($preview['sections'] as $section)
                        @include('livewire.partials.preview-section', ['section' => $section, 'index' => $loop->index, 'preview' => $preview])
                    @empty
                        <p class="yc-app-empty" dir="ltr" lang="en">No sections yet. Add one to see it here.</p>
                    @endforelse
                @endif
        </x-phone-frame>
    @endif

    {{-- Card 8.5: the controls sit under the phone, so the phone starts at the top of its column. --}}
    <div class="yc-preview-toolbar">
        <span @class(['yc-preview-caption', 'yc-sr-only' => $followsEditor])>{{ $followsEditor ? 'Preview of your draft' : 'Preview' }}</span>

        {{-- Card 9.4: in the editor the phone follows the "Editing:" switch. --}}
        @if ($followsEditor)
            @include('livewire.partials.preview-language-shown')
            @include('livewire.partials.preview-country')
        @else
            @include('livewire.partials.preview-languages')
        @endif

        @if ($followsEditor)
            <div class="yc-preview-at" title="{{ $previewingLater ? 'Showing what shoppers see on '.$previewAtLabel.'.' : 'Showing what shoppers see now.' }} Times in {{ $timezoneLabel }}.">
                <label class="yc-preview-at-label" for="yc-preview-at">Preview at</label>
                <input
                    id="yc-preview-at"
                    type="datetime-local"
                    class="yc-preview-at-input"
                    wire:model.live.debounce.400ms="previewAt"
                    aria-describedby="yc-preview-at-hint"
                >
                @if ($previewingLater)
                    <button type="button" class="yc-preview-at-now" wire:click="previewNow">Back to now</button>
                @endif
                <p class="yc-preview-at-hint yc-sr-only" id="yc-preview-at-hint">
                    {{ $previewingLater ? 'Showing what shoppers see on '.$previewAtLabel.'.' : 'Showing what shoppers see now.' }}
                    Times in {{ $timezoneLabel }}.
                </p>
            </div>
        @endif
    </div>
</div>
