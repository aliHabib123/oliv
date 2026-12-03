{{--
    Saved sections of a kind the client's app can't show on a landing page (left out of the editor).
--}}
<x-filament::callout icon="heroicon-o-exclamation-triangle" color="warning">
    <x-slot name="heading">Some sections aren’t available in your app</x-slot>
    <x-slot name="description">
        {{ implode(', ', $leftOut) }} {{ count($leftOut) === 1 ? 'isn’t' : 'aren’t' }} available on this page, so
        {{ count($leftOut) === 1 ? 'it isn’t' : 'they aren’t' }} shown to shoppers or listed here.
        Saving removes {{ count($leftOut) === 1 ? 'it' : 'them' }} for good.
    </x-slot>
</x-filament::callout>
