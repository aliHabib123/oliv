{{--
    The phone previews' language switch: one button per language of the client, in their order
    (default first), named in the language itself. Hidden for a client with one language.
--}}
@if (count($languages) > 1)
    <div class="yc-preview-locale" role="group" aria-label="Preview language">
        @foreach ($languages as $language)
            <button
                type="button"
                wire:click="setLocale(@js($language['code']))"
                wire:key="preview-language-{{ $language['code'] }}"
                aria-pressed="{{ $locale === $language['code'] ? 'true' : 'false' }}"
                @class(['yc-preview-locale-on' => $locale === $language['code']])
                lang="{{ $language['code'] }}"
                dir="{{ \App\Services\ClientLanguages::direction($language['code']) }}"
            >{{ $language['name'] }}</button>
        @endforeach
    </div>
@endif
