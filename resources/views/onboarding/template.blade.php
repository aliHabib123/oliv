<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your template — YottoCode</title>
    @include('partials.yottocode-head')
    <script src="https://cdn.tailwindcss.com"></script>
    {{-- Without JavaScript every industry's templates stay visible, so nobody is stuck. --}}
    <noscript><style>[data-industry-panel][hidden] { display: block; }</style></noscript>
</head>
<body class="bg-gray-50 flex flex-col" style="min-height: 100vh; margin: 0;">
    <header class="bg-white shadow-sm py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8 mx-auto">
        </div>
    </header>

    <main class="flex-1 px-4 sm:px-6 lg:px-8 py-10">
        <div class="max-w-4xl mx-auto">

            @include('onboarding.partials.steps', ['current' => 1])

            <div class="text-center mb-6">
                <div class="inline-flex items-center gap-2">
                    <h1 class="text-2xl font-bold text-gray-900">Choose your template</h1>
                    <x-info-tip id="template-help" label="About templates">
                        Your industry sets your app's fonts, layout and the kinds of sections your Home screen can use. The template you pick fills your Home screen with sections to start from, using your own categories and products. You can change anything later in the portal, under Home screen.
                    </x-info-tip>
                </div>
                <p class="text-gray-500 mt-1" data-step-description>Pick the kind of store you run, then a template to start from. Your Home screen, the first screen shoppers see, starts filled in with it, and you can change it any time in the portal.</p>
            </div>

            @error('template')
                <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $message }}</div>
            @enderror

            @if ($industries === [])
                <div class="rounded-2xl border border-gray-200 bg-white p-8 text-center shadow-sm" data-templates-preparing>
                    <h2 class="text-lg font-semibold text-gray-900">We're preparing your templates</h2>
                    <p class="text-gray-500 mt-2">They'll be ready shortly and our team has been told. Come back to this page in a little while, or email us at <a href="mailto:{{ config('yottocode.support_email') }}" class="font-medium" style="color: var(--yc-blue-strong);">{{ config('yottocode.support_email') }}</a> if you need help.</p>
                </div>

                <div class="mt-6 flex items-center justify-between gap-4">
                    <a href="{{ \App\Http\Controllers\Onboarding\ShopifyOnboardingController::signedShowUrl($tenant) }}"
                        class="text-sm font-medium text-gray-500 hover:text-gray-700 transition">← Back</a>
                    <button type="button" disabled
                        class="yc-btn inline-flex items-center justify-center gap-2 py-3 px-8 transition font-semibold">
                        Save &amp; continue
                    </button>
                </div>
            @else
                <form method="POST" action="{{ $saveUrl }}" data-template-form>
                    @csrf

                    {{-- 1. Industry --}}
                    <fieldset class="mb-8">
                        <legend class="text-sm font-semibold text-gray-900 mb-3">What kind of store do you run?</legend>
                        <div class="grid gap-3 sm:grid-cols-2">
                            @foreach ($industries as $industry)
                                <label class="block cursor-pointer">
                                    <input type="radio" name="industry" value="{{ $industry['theme']->id }}" class="peer sr-only"
                                        data-industry-choice @checked($selectedIndustry === $industry['theme']->id)>
                                    <span class="block rounded-xl border border-gray-200 bg-white p-4 shadow-sm transition peer-checked:border-transparent peer-checked:ring-2 peer-focus-visible:ring-2" style="--tw-ring-color: var(--yc-blue-strong);">
                                        <span class="block text-base font-semibold text-gray-900">{{ $industry['theme']->industryLabel() }}</span>
                                        @if ($industry['theme']->industryHint())
                                            <span class="block text-sm text-gray-500 mt-1">{{ $industry['theme']->industryHint() }}</span>
                                        @endif
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    {{-- 2. Template of the chosen industry --}}
                    @foreach ($industries as $industry)
                        <fieldset data-industry-panel="{{ $industry['theme']->id }}" @if ($selectedIndustry !== $industry['theme']->id) hidden @endif>
                            <legend class="text-sm font-semibold text-gray-900 mb-3">Pick a template for {{ \Illuminate\Support\Str::lower($industry['theme']->industryLabel()) }}</legend>
                            <p class="text-xs text-gray-500 -mt-1 mb-3">Categories, brands and products in these previews come from your store. Categories fill in once you've chosen them in a later step.</p>
                            <div class="grid gap-4 sm:grid-cols-2">
                                @foreach ($industry['templates'] as $template)
                                    @php($preset = $template['preset'])
                                    @php($screen = $template['screen'])
                                    <label class="block cursor-pointer">
                                        <input type="radio" name="template" value="{{ $preset->id }}" class="peer sr-only"
                                            @checked($selectedTemplate === $preset->id)>
                                        <span class="flex flex-col items-center rounded-2xl border border-gray-200 bg-white p-5 shadow-sm transition peer-checked:border-transparent peer-checked:ring-2 peer-focus-visible:ring-2" style="--tw-ring-color: var(--yc-blue-strong);">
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
                                            <span class="block text-center mt-4">
                                                <span class="block text-base font-semibold text-gray-900">{{ $preset->name }}</span>
                                                @if ($preset->description)
                                                    <span class="block text-sm text-gray-500 mt-1">{{ $preset->description }}</span>
                                                @endif
                                            </span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach

                    <div class="mt-6 flex items-center justify-between gap-4">
                        <a href="{{ \App\Http\Controllers\Onboarding\ShopifyOnboardingController::signedShowUrl($tenant) }}"
                            class="text-sm font-medium text-gray-500 hover:text-gray-700 transition">← Back</a>
                        <button type="submit" data-template-submit @disabled($selectedTemplate === null)
                            class="yc-btn inline-flex items-center justify-center gap-2 py-3 px-8 transition font-semibold">
                            Save &amp; continue
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                        </button>
                    </div>
                </form>
            @endif
        </div>
    </main>

    <footer class="bg-gray-900 text-white py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center text-sm text-gray-300">
            &copy; {{ date('Y') }} Powered by <a href="https://yottocode.com" target="_blank" class="font-medium" style="color: var(--yc-blue-strong);">YottoCode</a>
        </div>
    </footer>

    <script>
        // Picking an industry shows its templates and ticks the first one when the ticked template belongs to another industry; Save & continue needs a ticked template.
        (function () {
            var form = document.querySelector('[data-template-form]');

            if (!form) {
                return;
            }

            var panels = form.querySelectorAll('[data-industry-panel]');
            var submit = form.querySelector('[data-template-submit]');

            function ready() {
                submit.disabled = !form.querySelector('input[name=template]:checked');
            }

            function show(id) {
                panels.forEach(function (panel) {
                    panel.hidden = panel.dataset.industryPanel !== id;
                });

                var open = form.querySelector('[data-industry-panel="' + id + '"]');
                var ticked = open && open.querySelector('input[name=template]:checked');

                if (open && !ticked) {
                    open.querySelector('input[name=template]').checked = true;
                }

                ready();
            }

            form.querySelectorAll('[data-industry-choice]').forEach(function (radio) {
                radio.addEventListener('change', function () { show(radio.value); });
            });

            form.querySelectorAll('input[name=template]').forEach(function (radio) {
                radio.addEventListener('change', ready);
            });
        })();
    </script>
</body>
</html>
