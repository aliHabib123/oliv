@props([
    // The theme screen from WizardPreview::screen().
    'screen',
    // Which sign-up step draws it (the page script reads this).
    'kind',
    'label' => 'Preview',
])
{{-- The phone preview beside a sign-up step's form (under it on narrow screens): the shared phone frame in the client's template. --}}
@if ($screen['font_url'])
    <link rel="stylesheet" href="{{ $screen['font_url'] }}">
@endif
<aside class="yc-wizard-preview" aria-label="{{ $label }}">
    <p class="yc-wizard-preview-label">{{ $label }}</p>
    <x-phone-frame size="sm" :inert="true" data-wizard-preview="{{ $kind }}" :data-live="json_encode($screen['live'])" dir="{{ $screen['dir'] }}" style="{{ $screen['style'] }}">
        {{ $slot }}
    </x-phone-frame>
</aside>
