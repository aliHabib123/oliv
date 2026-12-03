@php
    /** @var \App\Models\Theme|null $theme */
@endphp

{{-- The client's current template (Branding → App template). No theme names: clients see "Template 1", "Template 2". --}}
<div class="yc-app-template">
    @if ($theme)
        <div class="yc-app-template-details">
            <p class="yc-app-template-name">
                {{ $theme->clientLabel() }}
                <span class="yc-app-template-current">In use</span>
            </p>

            @include('filament.components.theme-preview', ['theme' => $theme, 'brand' => $brand ?? []])
        </div>

        @include('filament.components.theme-sample', ['theme' => $theme, 'brand' => $brand ?? []])
    @else
        <p class="yc-app-template-details">Your app uses the standard template.</p>
    @endif
</div>
