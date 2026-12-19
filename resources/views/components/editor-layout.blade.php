@props([
    // Name of the preview column (screen readers, and the title of the preview sheet on small screens).
    'label' => 'Preview',
    // The layout is the page's main content: from 1024px the preview column starts level with the
    // page title (the title narrows to the form column).
    'lift' => false,
])
{{--
    The one editor layout every page with a phone preview uses (card 8.5): the form on the left
    (default slot) scrolls with the page; the preview on the right ($preview slot) sticks under
    the top bar and its phone is scaled to fit the window. Nothing sits above the phone in its
    column. Opening a collapsible group in the form closes the others. Below 1024px the preview
    opens as a sheet from a Preview button (pages with a Save bar put
    EditorLayout::previewAction() in it; the others get the button below).
    Linked editing: a form group and the part of the phone it changes share data-yc-part="...".
    CSS: public/css/phone-frame.css (.yc-editor*); script: public/js/editor-layout.js.
    In Filament schemas use App\Filament\Schemas\Components\EditorLayout, which renders this.
    With an empty preview slot (nothing to show yet) there is no preview column, sheet or Preview button.
--}}
@php($hasPreview = isset($preview) && $preview->hasActualContent())
<div {{ $attributes->class(['yc-editor', 'yc-editor-no-preview' => ! $hasPreview]) }} data-yc-editor{{ $lift ? ' data-yc-editor-lift' : '' }}>
    <div class="yc-editor-form" data-yc-accordion>
        @if ($hasPreview)
        <button type="button" class="yc-editor-toggle" data-yc-editor-open aria-haspopup="dialog">
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M7 1.5A2.5 2.5 0 0 0 4.5 4v12A2.5 2.5 0 0 0 7 18.5h6a2.5 2.5 0 0 0 2.5-2.5V4A2.5 2.5 0 0 0 13 1.5H7ZM6 4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4Zm2.75 11a.75.75 0 0 0 0 1.5h2.5a.75.75 0 0 0 0-1.5h-2.5Z"/></svg>
            Preview
        </button>
        @endif

        {{ $slot }}
    </div>

    @if ($hasPreview)
    <aside class="yc-editor-preview" data-yc-editor-preview aria-label="{{ $label }}">
        <div class="yc-editor-preview-inner">
            {{ $preview ?? '' }}

            {{-- Only on small screens, where the preview is a sheet: shown above the phone there. --}}
            <div class="yc-editor-sheet-bar">
                <span class="yc-editor-sheet-title">{{ $label }}</span>
                <button type="button" class="yc-editor-sheet-close" data-yc-editor-close>Close</button>
            </div>
        </div>
    </aside>
    @endif
</div>
