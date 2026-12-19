@props([
    // Name of the preview column for screen readers.
    'label' => 'Preview',
])
{{--
    The one editor layout every page with a phone preview uses (card 8.5): the form on the left
    (default slot) scrolls with the page; the preview on the right ($preview slot) sticks under
    the top bar and its phone is scaled to fit the window. Opening a collapsible group in the
    form closes the others. CSS: public/css/phone-frame.css (.yc-editor*);
    script: public/js/editor-layout.js. In Filament schemas use
    App\Filament\Schemas\Components\EditorLayout, which renders this component.
--}}
<div {{ $attributes->class(['yc-editor']) }} data-yc-editor>
    <div class="yc-editor-form" data-yc-accordion>
        {{ $slot }}
    </div>

    <aside class="yc-editor-preview" data-yc-editor-preview aria-label="{{ $label }}">
        {{ $preview ?? '' }}
    </aside>
</div>
