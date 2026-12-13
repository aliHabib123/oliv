@php
    /** @var \App\Models\Theme $theme */
    /** @var array{primary_color?: string, secondary_color?: string}|null $brand  a client's brand colours, shown over the template's */
    $colors = \App\Services\Home\ThemeBranding::apply($theme->toContract(), $brand ?? [])['tokens']['colors'] ?? [];
    $swatches = array_filter([
        'Primary' => $colors['primary'] ?? null,
        'Secondary' => $colors['secondary'] ?? null,
        'Accent' => $colors['accent'] ?? null,
        'Background' => $colors['background'] ?? null,
        'Surface' => $colors['surface'] ?? null,
    ], fn ($hex) => is_string($hex) && preg_match('/^#[0-9a-fA-F]{6}$/', $hex));
    $fonts = $theme->tokens['typography']['font_family'] ?? [];
@endphp

<div class="yc-theme-preview">
    <div class="yc-theme-swatches" role="list" aria-label="Colours">
        @foreach ($swatches as $name => $hex)
            <span class="yc-theme-swatch" role="listitem" title="{{ $name }} {{ $hex }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="11" fill="{{ $hex }}" /></svg>
                <span class="sr-only">{{ $name }} {{ $hex }}</span>
            </span>
        @endforeach
    </div>

    <dl class="yc-theme-meta">
        <div>
            <dt>Fonts</dt>
            <dd>
                {{ $fonts['en'] ?? 'Default' }}
                @if (! empty($fonts['ar']))
                    · {{ $fonts['ar'] }} (Arabic)
                @endif
            </dd>
        </div>
        <div>
            <dt>Home screen sections</dt>
            <dd>
                <ul class="yc-theme-sections">
                    @foreach ($theme->allowed_sections ?? [] as $allowed)
                        <li>
                            {{ \App\Services\Home\ThemeSwitchPreview::typeLabel($allowed['type']) }}@if (($allowed['max'] ?? null) !== null)<span class="yc-theme-section-max"> · up to {{ $allowed['max'] }}</span>@endif
                        </li>
                    @endforeach
                </ul>
            </dd>
        </div>
    </dl>
</div>
