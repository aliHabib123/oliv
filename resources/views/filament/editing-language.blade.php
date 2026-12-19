{{--
    Card 9.4: "Editing: English | العربية | Français" at the top of an editor (App\Filament\Pages\Concerns\EditsInLanguages).
    The client's allowed languages, default first and marked; each other language shows how many texts are written in
    the default language but not in it. "Copy from <default>" fills those as a starting point (not saved until Save).
--}}
<div class="yc-editing-language" data-editing-language="{{ $current }}">
    <span class="yc-editing-language-label" id="yc-editing-language-label">Editing:</span>

    <div class="yc-editing-language-tabs" role="group" aria-labelledby="yc-editing-language-label">
        @foreach ($languages as $language)
            <button
                type="button"
                wire:click="setEditingLanguage(@js($language['code']))"
                wire:key="editing-language-{{ $language['code'] }}"
                aria-pressed="{{ $current === $language['code'] ? 'true' : 'false' }}"
                @class(['yc-editing-language-tab', 'yc-editing-language-on' => $current === $language['code']])
                data-language="{{ $language['code'] }}"
            >
                <span lang="{{ $language['code'] }}" dir="{{ $language['dir'] }}">{{ $language['name'] }}</span>
                @if ($language['default'])
                    <span class="yc-editing-language-default">Default</span>
                @elseif ($language['missing'] > 0)
                    <span class="yc-editing-language-missing" data-missing="{{ $language['missing'] }}">{{ $language['missing'] }} missing</span>
                @endif
            </button>
        @endforeach
    </div>

    @if ($missingHere > 0)
        <button type="button" class="yc-editing-language-copy" wire:click="copyFromDefaultLanguage" data-copy-from-default>
            Copy from {{ $defaultName }}
        </button>
    @endif
</div>
