@php
    /** @var \App\Models\Theme|null $theme */
    /** @var \App\Models\Preset|null $template  the template chosen at sign-up, when it belongs to this industry */
@endphp

{{-- The client's current industry and template (Branding → Industry and template): the same names as the sign-up Template step. --}}
<div class="yc-app-template">
    @if ($theme)
        <div class="yc-app-template-details">
            <p class="yc-app-template-name">
                {{ $theme->industryLabel() }}
                <span class="yc-app-template-current">In use</span>
            </p>
            @if ($template ?? null)
                <p class="yc-app-template-start">Started from the {{ $template->name }} template.</p>
            @endif

            @include('filament.components.theme-preview', ['theme' => $theme, 'brand' => $brand ?? []])
        </div>

        @include('filament.components.theme-sample', ['theme' => $theme, 'brand' => $brand ?? []])
    @else
        <p class="yc-app-template-details">Your app uses the standard industry setup.</p>
    @endif
</div>
