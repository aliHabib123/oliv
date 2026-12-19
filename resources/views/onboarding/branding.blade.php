<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your branding — YottoCode</title>
    @include('partials.yottocode-head')
    <script src="https://cdn.tailwindcss.com"></script>
    </head>
<body class="bg-gray-50 flex flex-col" style="min-height: 100vh; margin: 0;">
    <header class="bg-white shadow-sm py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8 mx-auto">
        </div>
    </header>

    <main class="flex-1 px-4 sm:px-6 lg:px-8 py-10">
        <div class="max-w-5xl mx-auto">
            @php
                $initialLogo = $logoUrl;
            @endphp
            <form method="POST" action="{{ $saveUrl }}" enctype="multipart/form-data" data-wizard-form>
                @csrf
                @if ($suggestedLogoUrl)
                    <input type="hidden" name="use_suggested_logo" value="1">
                @endif

                <x-editor-layout label="Preview">
                {{-- Card 8.5: steps and intro in the form column, so the phone starts at the top of its column. --}}
                @include('onboarding.partials.steps', ['current' => 2, 'compact' => true])

                <div class="text-center">
                    <h1 class="text-2xl font-bold text-gray-900">Make it yours</h1>
                    <p class="text-gray-500 mt-1" data-step-description>We pulled these from your store, so change anything you like. Your colours show on buttons, prices and the selected tab; your logo at the top of the sign-in screen and the account tab; your app name under the icon on shoppers' phones. The icon and splash image are what shoppers see before the app opens.</p>
                </div>

                    {{-- Form card --}}
                    <div class="bg-white rounded-2xl shadow-lg p-8">
                        {{-- App name. Card 8.6: each field carries the key of the part of the phone it changes. --}}
                        <div data-yc-part="app-name" data-yc-hover>
                        <label for="app_name" class="block text-sm font-medium text-gray-700 mb-2">App name</label>
                        <input type="text" name="app_name" id="app_name" data-yc-brand-input="name"
                            value="{{ old('app_name', $appName) }}"
                            class="w-full rounded-lg border border-gray-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 @error('app_name') ring-1 ring-red-400 @enderror"
                            style="--tw-ring-color: var(--yc-blue-strong);" required>
                        @error('app_name') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>

                        {{-- Logo --}}
                        <div data-yc-part="logo" data-yc-hover>
                        <label class="block text-sm font-medium text-gray-700 mt-6 mb-2">Logo</label>
                        <div class="flex items-center gap-4">
                            <div class="h-16 w-16 rounded-xl border border-gray-200 bg-gray-50 flex items-center justify-center overflow-hidden shrink-0">
                                <img id="pv-logo-thumb" src="{{ $initialLogo }}" alt=""
                                    class="h-full w-full object-contain {{ $initialLogo ? '' : 'hidden' }}">
                                <span id="pv-logo-empty" class="text-gray-300 text-xs {{ $initialLogo ? 'hidden' : '' }}">No logo</span>
                            </div>
                            <label class="cursor-pointer rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 focus-within:ring-2 focus-within:ring-sky-500 transition">
                                Upload logo
                                <input type="file" name="logo" accept="image/jpeg,image/png,image/webp" class="sr-only" data-yc-brand-input="logo" onchange="previewLogo(this)">
                            </label>
                        </div>
                        <p class="mt-2 text-xs text-gray-500">{{ \App\Filament\Pages\Settings\Branding::LOGO_HINT }}</p>
                        @if ($suggestedLogoUrl)
                            <p class="mt-2 text-xs text-gray-400">Suggested from your Shopify brand assets. Upload to replace.</p>
                        @endif
                        @error('logo') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>

                        {{-- Colors --}}
                        <div class="grid grid-cols-2 gap-4 mt-6">
                            <div data-yc-part="color-primary" data-yc-hover>
                                <label for="primary_color" class="block text-sm font-medium text-gray-700 mb-2">Primary color</label>
                                <div class="flex items-center gap-2 rounded-lg border border-gray-300 px-3 py-2">
                                    <input type="color" id="primary_color" name="primary_color" data-yc-brand-input="primary"
                                        value="{{ old('primary_color', $primaryColor) }}"
                                        class="h-8 w-8 rounded cursor-pointer border-0 bg-transparent p-0">
                                    <span id="primary_hex" class="text-sm text-gray-600 font-mono">{{ old('primary_color', $primaryColor) }}</span>
                                </div>
                                @error('primary_color') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div data-yc-part="color-secondary" data-yc-hover>
                                <label for="secondary_color" class="block text-sm font-medium text-gray-700 mb-2">Secondary color</label>
                                <div class="flex items-center gap-2 rounded-lg border border-gray-300 px-3 py-2">
                                    <input type="color" id="secondary_color" name="secondary_color" data-yc-brand-input="secondary"
                                        value="{{ old('secondary_color', $secondaryColor) }}"
                                        class="h-8 w-8 rounded cursor-pointer border-0 bg-transparent p-0">
                                    <span id="secondary_hex" class="text-sm text-gray-600 font-mono">{{ old('secondary_color', $secondaryColor) }}</span>
                                </div>
                                @error('secondary_color') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>

                        {{-- App icon and splash (card 8.2): same checks as the Branding page in the portal. --}}
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mt-6" data-app-assets>
                            @foreach ([
                                ['field' => 'app_icon', 'label' => 'App icon', 'rule' => 'Square PNG, at least 1024 × 1024 px, no transparency.', 'url' => $iconUrl, 'part' => 'app-icon', 'input' => 'icon'],
                                ['field' => 'app_splash', 'label' => 'Splash image', 'rule' => 'Square PNG, at least 960 × 960 px. Keep the logo in the middle.', 'url' => $splashUrl, 'part' => 'splash', 'input' => 'splash'],
                            ] as $asset)
                                <div class="flex items-start gap-3 rounded-lg border border-gray-200 p-3" data-yc-part="{{ $asset['part'] }}" data-yc-hover>
                                    <div class="h-14 w-14 rounded-xl border border-gray-200 bg-gray-50 flex items-center justify-center overflow-hidden shrink-0">
                                        <img id="pv-{{ $asset['field'] }}" src="{{ $asset['url'] }}" alt="" class="h-full w-full object-cover {{ $asset['url'] ? '' : 'hidden' }}">
                                        <span id="pv-{{ $asset['field'] }}-empty" class="text-gray-300 text-xs {{ $asset['url'] ? 'hidden' : '' }}">None</span>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-sm font-medium text-gray-700">{{ $asset['label'] }}</p>
                                        <p class="text-xs text-gray-500 mt-0.5">{{ $asset['rule'] }}</p>
                                        <label class="mt-2 inline-block cursor-pointer rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 focus-within:ring-2 focus-within:ring-sky-500 transition">
                                            {{ $asset['url'] ? 'Replace' : 'Upload' }}
                                            <input type="file" name="{{ $asset['field'] }}" accept="image/png" class="sr-only" data-yc-brand-input="{{ $asset['input'] }}" onchange="previewImage(this, 'pv-{{ $asset['field'] }}')" @unless ($asset['url']) required @endunless>
                                        </label>
                                        @error($asset['field']) <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- Card 8.6: the Branding phone (Home, Product, Cart, App icon), the same drawing as the Branding page. --}}
                    <x-slot:preview>
                        <x-branding-preview :preview="$preview" />
                    </x-slot:preview>
                </x-editor-layout>

                <div class="mt-6 flex items-center justify-between gap-4">
                    <a href="{{ \App\Http\Controllers\Onboarding\TemplateController::signedShowUrl($tenant) }}"
                        class="text-sm font-medium text-gray-500 hover:text-gray-700 transition">← Back</a>
                    <button type="submit"
                        class="yc-btn inline-flex items-center justify-center gap-2 py-3 px-8 transition font-semibold">
                        Save &amp; continue
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                    </button>
                </div>
            </form>
        </div>
    </main>

    <footer class="bg-gray-900 text-white py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center text-sm text-gray-300">
            &copy; {{ date('Y') }} Powered by <a href="https://yottocode.com" target="_blank" class="font-medium" style="color: var(--yc-blue-strong);">YottoCode</a>
        </div>
    </footer>

    <script>
        // The colour codes and logo thumbnail beside the pickers; the phone preview has its own script.
        document.querySelectorAll('input[type=color]').forEach(input => {
            input.addEventListener('input', () => {
                document.getElementById(input.id.replace('_color', '_hex')).textContent = input.value;
            });
        });

        function previewImage(input, id) {
            if (!input.files || !input.files[0]) return;
            const thumb = document.getElementById(id);
            thumb.src = URL.createObjectURL(input.files[0]);
            thumb.classList.remove('hidden');
            document.getElementById(id + '-empty')?.classList.add('hidden');
        }

        function previewLogo(input) {
            if (!input.files || !input.files[0]) return;
            const thumb = document.getElementById('pv-logo-thumb');
            thumb.src = URL.createObjectURL(input.files[0]);
            thumb.classList.remove('hidden');
            document.getElementById('pv-logo-empty')?.classList.add('hidden');
        }
    </script>
    <script src="{{ asset('js/branding-preview.js') }}?v={{ @filemtime(public_path('js/branding-preview.js')) }}" defer></script>
</body>
</html>
