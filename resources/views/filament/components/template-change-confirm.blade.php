@php
    /** @var \App\Models\Preset|null $preset  the template picked */
    /** @var bool $fills  the Home screen starts again from the template (it is empty or unchanged since the last template) */
    /** @var bool $changesIndustry */
    /** @var list<array{tab: string, section: string, reason: string}> $hidden */
@endphp

{{-- Card 8.4: confirm before Branding switches template (and industry); no theme names, clients read this. --}}
<div class="yc-theme-switch" data-template-change-confirm>
    @if ($preset === null)
        <p>Pick one of the templates shown, then choose Use this template.</p>
    @else
        @if ($changesIndustry)
            <p>Your industry changes to <strong>{{ $preset->theme->industryLabel() }}</strong>.</p>
        @endif

        @if ($fills)
            <p>Your Home screen starts again from the {{ $preset->name }} template, filled with your own categories and products.</p>
        @else
            <p>You've changed your Home screen since you picked a template, so it stays as it is. The {{ $preset->name }} template is saved as your choice.</p>
        @endif

        @if ($changesIndustry)
            @if ($fills && $hidden === [])
                <p>The app's fonts, layout and some accent colors change; your brand colors stay.</p>
            @else
                @include('filament.components.theme-switch-confirm', ['hidden' => $hidden])
            @endif
        @endif
    @endif
</div>
