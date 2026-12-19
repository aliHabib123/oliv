{{--
    Branding → Change industry or template (card 8.4): the same picker as the sign-up Template step.
    wire:ignore: the industry and template the client picks live in the browser (plain radios); a
    Livewire round trip (opening the confirm, then Cancel) must not redraw them back to the default.
--}}
<x-template-picker :industries="$industries" :selected-template="$selectedTemplate" :selected-industry="$selectedIndustry" :current-template="$currentTemplate" id="branding-template-picker"
    wire:ignore wire:key="branding-template-picker-{{ $currentTemplate ?? 'none' }}" />
