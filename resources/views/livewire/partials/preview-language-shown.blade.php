{{--
    Card 9.4: under a phone that follows the editor's "Editing:" switch, the language it shows (no switch of its
    own). Nothing for a client with one language.
--}}
@php($shown = collect($languages)->firstWhere('code', $locale))
@if (count($languages) > 1 && $shown)
    <span class="yc-preview-language-shown" data-preview-language="{{ $locale }}">
        In <span lang="{{ $locale }}" dir="{{ \App\Services\ClientLanguages::direction($locale) }}">{{ $shown['name'] }}</span>
    </span>
@endif
