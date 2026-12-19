<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your template — YottoCode</title>
    @include('partials.yottocode-head')
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="{{ asset('js/template-picker.js') }}?v={{ @filemtime(public_path('js/template-picker.js')) }}" defer></script>
</head>
<body class="bg-gray-50 flex flex-col" style="min-height: 100vh; margin: 0;">
    <header class="bg-white shadow-sm py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8 mx-auto">
        </div>
    </header>

    <main class="flex-1 px-4 sm:px-6 lg:px-8 py-10">
        <div class="max-w-5xl mx-auto">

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

                    {{-- Card 8.4: the shared industry and template picker (also on Branding). --}}
                    <x-template-picker :industries="$industries" :selected-template="$selectedTemplate" :selected-industry="$selectedIndustry" />

                    <div class="mt-8 flex items-center justify-between gap-4">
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

</body>
</html>
