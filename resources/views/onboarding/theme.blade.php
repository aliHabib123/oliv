<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your theme — YottoCode</title>
    <link rel="icon" type="image/png" href="{{ asset('img/yottocode-favicon.png') }}">
    <script src="https://cdn.tailwindcss.com"></script>
    {{-- Theme cards and sample phone reuse the portal theme (.yc-theme-*, .yc-phone, .yc-app-*). --}}
    @vite(\App\Providers\Filament\AdminPanelProvider::THEME)
    @foreach ($screens as $screen)
        @if ($screen['font_url'])
            <link rel="stylesheet" href="{{ $screen['font_url'] }}">
        @endif
    @endforeach
    <style>
        :root { --yc-navy: #0f1626; --yc-navy-hover: #1e2a44; --yc-blue: #2aabee; --yc-sky: #b3e6ff; }
        body { font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
    </style>
</head>
<body class="bg-gray-50 flex flex-col" style="min-height: 100vh; margin: 0;">
    <header class="bg-white shadow-sm py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8 mx-auto">
        </div>
    </header>

    <main class="flex-1 px-4 sm:px-6 lg:px-8 py-10">
        <div class="max-w-5xl mx-auto">

            {{-- Step indicator (step 2 active) --}}
            <div class="flex items-center justify-center gap-2 mb-8 text-xs font-medium text-gray-500">
                @php $steps = ['Connect store', 'Theme', 'Branding', 'Categories', 'Store info', 'Finish']; $current = 1; @endphp
                @foreach ($steps as $i => $label)
                    <div class="flex items-center gap-2">
                        <span class="flex items-center justify-center h-6 w-6 rounded-full text-[11px] font-semibold
                            {{ $i <= $current ? 'text-white' : 'bg-gray-200 text-gray-500' }}"
                            @if($i <= $current) style="background-color: {{ $i < $current ? '#10b981' : 'var(--yc-blue)' }};" @endif>
                            @if($i < $current)
                                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                            @else
                                {{ $i + 1 }}
                            @endif
                        </span>
                        <span class="{{ $i === $current ? 'text-gray-900' : '' }} hidden sm:inline">{{ $label }}</span>
                    </div>
                    @if (! $loop->last)
                        <span class="w-6 h-px bg-gray-200"></span>
                    @endif
                @endforeach
            </div>

            <div class="text-center mb-6">
                <h1 class="text-2xl font-bold text-gray-900">What does your store sell?</h1>
                <p class="text-gray-500 mt-1">Pick the theme for your app. It sets the colors, fonts and the sections your home screen can use. You can switch later in Branding.</p>
            </div>

            <form method="POST" action="{{ $saveUrl }}">
                @csrf

                @error('theme')
                    <p class="mb-4 text-center text-sm text-red-600">{{ $message }}</p>
                @enderror

                <div class="grid md:grid-cols-2 gap-6" role="radiogroup" aria-label="Theme">
                    @foreach ($themes as $theme)
                        @php($screen = $screens[$theme->key])
                        <label class="yc-onboarding-theme bg-white rounded-2xl shadow-lg p-6 flex flex-col gap-5 cursor-pointer" data-theme="{{ $theme->key }}">
                            <span class="flex items-center justify-between gap-3">
                                <span class="text-lg font-semibold text-gray-900">{{ $theme->name }}</span>
                                <input type="radio" name="theme" value="{{ $theme->key }}" class="h-5 w-5" @checked($selected === $theme->key) required>
                            </span>

                            @include('filament.components.theme-preview', ['theme' => $theme])

                            {{-- Sample home screen in this theme (placeholder content). --}}
                            <div class="yc-phone yc-phone-sample" aria-hidden="true">
                                <div class="yc-phone-notch"></div>
                                <div class="yc-phone-screen" dir="{{ $screen['dir'] }}" style="{{ $screen['style'] }}">
                                    <div class="yc-app-announcement"><span>Free delivery on your first order</span></div>
                                    <div class="yc-app-hero">
                                        <div class="yc-app-media yc-app-ratio-hero"></div>
                                        <div class="yc-app-hero-text">
                                            <h3 class="yc-app-headline">New season</h3>
                                            <span class="yc-app-button">Shop now</span>
                                        </div>
                                    </div>
                                    <div class="yc-app-section">
                                        <h3 class="yc-app-title yc-app-pad">Shop by category</h3>
                                        <div class="yc-app-row">
                                            @foreach (['One', 'Two', 'Three', 'Four'] as $tile)
                                                <div class="yc-app-tile">
                                                    <div class="yc-app-media yc-app-ratio-tile"></div>
                                                    <span class="yc-app-label">Category</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                    <div class="yc-app-section">
                                        <h3 class="yc-app-title yc-app-pad">New in</h3>
                                        <div class="yc-app-row">
                                            @foreach (range(1, 3) as $card)
                                                <div class="yc-app-card">
                                                    <div class="yc-app-media yc-app-ratio-product"></div>
                                                    <div class="yc-app-bar"></div>
                                                    <div class="yc-app-bar yc-app-bar-short"></div>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </label>
                    @endforeach
                </div>

                <div class="mt-6 flex items-center justify-between gap-4">
                    <a href="{{ \App\Http\Controllers\Onboarding\ShopifyOnboardingController::signedShowUrl($tenant) }}"
                        class="text-sm font-medium text-gray-500 hover:text-gray-700 transition">← Back</a>
                    <button type="submit"
                        class="inline-flex items-center justify-center gap-2 text-white py-3 px-8 rounded-xl transition font-semibold shadow-sm"
                        style="background-color: var(--yc-navy);"
                        onmouseover="this.style.backgroundColor='var(--yc-navy-hover)'"
                        onmouseout="this.style.backgroundColor='var(--yc-navy)'">
                        Save &amp; continue
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                    </button>
                </div>
            </form>
        </div>
    </main>

    <footer class="bg-gray-900 text-white py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center text-sm text-gray-300">
            &copy; {{ date('Y') }} Powered by <a href="https://yottocode.com" target="_blank" class="font-medium" style="color: var(--yc-blue);">YottoCode</a>
        </div>
    </footer>
</body>
</html>
