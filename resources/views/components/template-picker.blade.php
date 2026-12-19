@props([
    // list<array{theme: \App\Models\Theme, templates: list<array{preset: \App\Models\Preset, screen: array}>}>, from TemplateCatalog
    'industries' => [],
    // The template ticked when the page opens (the server always picks one).
    'selectedTemplate' => null,
    'selectedIndustry' => null,
    // The template the client uses now (Branding), marked "In use".
    'currentTemplate' => null,
    'id' => 'template-picker',
])
{{--
    Card 8.4: the industry and template picker, the same on the sign-up Template step and on
    Branding (Change industry or template). Step 1: industries as large cards; step 2: that
    industry's templates (up to 3) as real phone previews side by side, drawn with the editors'
    preview partials. Plain radios (name="industry" and name="template"), so it is keyboard and
    screen-reader friendly and works in a plain form. Without JavaScript every industry's
    templates show and the ticked template (picked by the server) is what gets saved.
    Behaviour: public/js/template-picker.js; styles: public/css/phone-frame.css (.yc-picker*).
--}}
<div {{ $attributes->class(['yc-picker']) }} id="{{ $id }}" data-template-picker>
    {{-- Without JavaScript every industry's templates stay visible, so nobody is stuck. --}}
    <noscript><style>#{{ $id }} [data-industry-panel][hidden] { display: block; }</style></noscript>

    {{-- 1. Industry --}}
    <fieldset class="yc-picker-step">
        <legend class="yc-picker-step-title">
            <span class="yc-picker-step-number" aria-hidden="true">1</span>
            What kind of store do you run?
        </legend>

        <div class="yc-picker-industries">
            @foreach ($industries as $industry)
                @php($theme = $industry['theme'])
                <label class="yc-picker-option">
                    <input type="radio" name="industry" value="{{ $theme->id }}" class="yc-picker-input"
                        data-industry-choice @checked($selectedIndustry === $theme->id)
                        @if ($theme->industryHint()) aria-describedby="{{ $id }}-industry-{{ $theme->id }}-hint" @endif>
                    <span class="yc-picker-industry">
                        <span class="yc-picker-industry-art" aria-hidden="true">
                            @if ($theme->industryImageUrl())
                                <img src="{{ $theme->industryImageUrl() }}" alt="" class="yc-picker-industry-image">
                            @else
                                @svg($theme->industryIcon(), 'yc-picker-industry-icon')
                            @endif
                        </span>
                        <span class="yc-picker-industry-text">
                            <span class="yc-picker-industry-name">{{ $theme->industryLabel() }}</span>
                            @if ($theme->industryHint())
                                <span class="yc-picker-industry-hint" id="{{ $id }}-industry-{{ $theme->id }}-hint">{{ $theme->industryHint() }}</span>
                            @endif
                            <span class="yc-picker-industry-count">{{ count($industry['templates']) }} {{ \Illuminate\Support\Str::plural('template', count($industry['templates'])) }}</span>
                        </span>
                        <span class="yc-picker-tick" aria-hidden="true">@svg('heroicon-s-check-circle')</span>
                    </span>
                </label>
            @endforeach
        </div>
    </fieldset>

    {{-- 2. Template of the chosen industry --}}
    @foreach ($industries as $industry)
        @php($theme = $industry['theme'])
        <fieldset class="yc-picker-step" data-industry-panel="{{ $theme->id }}" @if ($selectedIndustry !== $theme->id) hidden @endif>
            <legend class="yc-picker-step-title">
                <span class="yc-picker-step-number" aria-hidden="true">2</span>
                Pick a template for {{ \Illuminate\Support\Str::lower($theme->industryLabel()) }}
            </legend>
            <p class="yc-picker-step-note">Categories, brands and products in these previews come from your store.</p>

            <div class="yc-picker-templates">
                @foreach ($industry['templates'] as $template)
                    @php($preset = $template['preset'])
                    @php($screen = $template['screen'])
                    @php($optionId = $id.'-template-'.$preset->id)
                    <div class="yc-picker-template" data-template-card="{{ $preset->id }}">
                        <label class="yc-picker-option">
                            <input type="radio" name="template" value="{{ $preset->id }}" class="yc-picker-input"
                                data-template-choice @checked($selectedTemplate === $preset->id)
                                aria-describedby="{{ $optionId }}-about">
                            <span class="yc-picker-template-card">
                                @if ($screen['font_url'])
                                    <link rel="stylesheet" href="{{ $screen['font_url'] }}">
                                @endif
                                <x-phone-frame size="sm" :inert="true" data-template-preview dir="{{ $screen['dir'] }}" lang="{{ $screen['locale'] }}" style="{{ $screen['style'] }}">
                                    @forelse ($screen['sections'] as $section)
                                        @include('livewire.partials.preview-section', ['section' => $section, 'index' => $loop->index, 'preview' => $screen])
                                    @empty
                                        <p class="yc-app-empty" dir="ltr" lang="en">Your sections appear here.</p>
                                    @endforelse
                                </x-phone-frame>

                                <span class="yc-picker-template-text">
                                    <span class="yc-picker-template-name" data-template-name>
                                        {{ $preset->name }}
                                        @if ($currentTemplate === $preset->id)
                                            <span class="yc-picker-badge">In use</span>
                                        @endif
                                    </span>
                                    <span id="{{ $optionId }}-about">
                                        @if ($preset->best_for)
                                            <span class="yc-picker-template-best" data-template-best-for>Best for {{ $preset->best_for }}</span>
                                        @endif
                                        @if ($preset->description)
                                            <span class="yc-picker-template-about">{{ $preset->description }}</span>
                                        @endif
                                    </span>
                                </span>
                                <span class="yc-picker-selected" aria-hidden="true">@svg('heroicon-s-check-circle') Selected</span>
                            </span>
                        </label>

                        <button type="button" class="yc-picker-preview-button" data-template-preview-open="{{ $preset->id }}">
                            @svg('heroicon-o-eye', 'yc-picker-button-icon', ['aria-hidden' => 'true'])
                            Preview<span class="yc-sr-only"> the {{ $preset->name }} template</span>
                        </button>
                    </div>
                @endforeach
            </div>
        </fieldset>
    @endforeach

    {{-- The larger phone: the chosen card's preview, copied in by the script, scrollable. --}}
    <dialog class="yc-picker-dialog" data-template-preview-dialog aria-labelledby="{{ $id }}-dialog-title">
        <div class="yc-picker-dialog-panel">
            <div class="yc-picker-dialog-head">
                <div>
                    <h2 class="yc-picker-dialog-title" id="{{ $id }}-dialog-title" data-template-preview-title>Template preview</h2>
                    <p class="yc-picker-dialog-best" data-template-preview-best></p>
                </div>
                <button type="button" class="yc-picker-dialog-close" data-template-preview-close>
                    @svg('heroicon-o-x-mark', 'yc-picker-button-icon', ['aria-hidden' => 'true'])
                    <span class="yc-sr-only">Close preview</span>
                </button>
            </div>
            <p class="yc-picker-dialog-note">Scroll the phone to see the whole Home screen.</p>
            <div class="yc-picker-dialog-phone" data-template-preview-host></div>
            <div class="yc-picker-dialog-foot">
                <button type="button" class="yc-picker-dialog-choose" data-template-preview-choose>Choose this template</button>
            </div>
        </div>
    </dialog>
</div>
