<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Top-level categories — YottoCode</title>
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
            <form method="POST" action="{{ $saveUrl }}" data-wizard-form>
                @csrf

                <x-editor-layout label="Preview">
                {{-- Card 8.5: steps and intro in the form column, so the phone starts at the top of its column. --}}
                @include('onboarding.partials.steps', ['current' => 3, 'compact' => true])

                <div class="text-center">
                    <div class="inline-flex items-center gap-2">
                        <h1 class="text-2xl font-bold text-gray-900">{{ \App\Services\Home\HomeLayoutChoice::TITLE }}</h1>
                        <x-info-tip id="categories-help" label="About top-level categories">
                            Tick the collections from your store that shoppers browse first. Pick at least one. They show in the order of this list, so use the arrows to move them. Then choose whether shoppers get one Home screen or one for each top-level category. Later, change both in the portal under Settings &rsaquo; Store details.
                        </x-info-tip>
                    </div>
                    <p class="text-gray-500 mt-1" data-step-description>{{ $description }}</p>
                </div>

                @if ($loadError)
                    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                        {{ $loadError }}
                    </div>
                @endif

                @error('selected_ids')
                    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $message }}</div>
                @enderror

                <div class="bg-white rounded-2xl shadow-lg p-6 sm:p-8">
                    @if (empty($collections))
                        <div class="text-center py-10">
                            <p class="text-gray-600 font-medium">We didn't find any collections in your store yet.</p>
                            <p class="text-sm text-gray-500 mt-1">Top-level categories come from your store's collections (groups of products, like "Shoes" or "Sale"). Create one in Shopify, then come back and reload this page.</p>
                        </div>
                    @else
                        <div class="flex items-center justify-between mb-4">
                            <p class="text-sm font-medium text-gray-700">{{ count($collections) }} collections</p>
                            <p class="text-xs text-gray-500">Ticked collections become your top-level categories</p>
                        </div>

                        <div class="divide-y divide-gray-100 max-h-[28rem] overflow-y-auto -mx-2 px-2" data-wz-list>
                            @foreach ($collections as $collection)
                                <div class="flex items-center gap-3 py-3" data-wz-item data-id="{{ $collection['id'] }}" data-title="{{ $collection['title'] }}" data-image="{{ $collection['image_url'] }}">
                                <label class="flex items-center gap-3 flex-1 min-w-0 cursor-pointer group">
                                    <input type="checkbox" name="selected_ids[]" value="{{ $collection['id'] }}"
                                        @checked(in_array($collection['id'], $selectedIds, true))
                                        class="h-4 w-4 rounded border-gray-300 shrink-0"
                                        style="accent-color: var(--yc-blue-strong);">
                                    <span class="h-10 w-10 rounded-lg bg-gray-100 overflow-hidden shrink-0 flex items-center justify-center">
                                        @if ($collection['image_url'])
                                            <img src="{{ $collection['image_url'] }}" alt="" class="h-full w-full object-cover">
                                        @else
                                            <svg class="h-5 w-5 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 6h16M4 12h16M4 18h16"/></svg>
                                        @endif
                                    </span>
                                    <span class="text-sm text-gray-800 group-hover:text-gray-900 truncate">{{ $collection['title'] }}</span>
                                </label>
                                <span class="shrink-0 gap-1" data-wz-controls hidden>
                                    <button type="button" data-wz-move="up" aria-label="Move {{ $collection['title'] }} up" class="h-8 w-8 rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-50">&uarr;</button>
                                    <button type="button" data-wz-move="down" aria-label="Move {{ $collection['title'] }} down" class="h-8 w-8 rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-50">&darr;</button>
                                </span>
                            </div>
                            @endforeach
                        </div>

                        <p class="mt-4 text-xs text-gray-500">
                            Use the arrows to put them in the order you want shoppers to see them. Later, change them in the portal under Settings &rsaquo; Store details.
                        </p>
                    @endif
                </div>

                @if (! empty($collections))
                    @error('home_layout_mode')
                        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $message }}</div>
                    @enderror

                    <div class="bg-white rounded-2xl shadow-lg p-6 sm:p-8">
                        <x-home-layout-choice :options="$layoutOptions" :selected="$layout" />
                    </div>
                @endif

                <x-slot:preview>
                    @include('onboarding.preview.categories', ['preview' => $preview])
                </x-slot:preview>
                </x-editor-layout>

                <div class="mt-6 flex items-center justify-between gap-4">
                    <a href="{{ \App\Http\Controllers\Onboarding\BrandingController::signedShowUrl($tenant) }}"
                        class="text-sm font-medium text-gray-500 hover:text-gray-700 transition">← Back</a>
                    @if (! empty($collections))
                        <button type="submit"
                            class="yc-btn inline-flex items-center justify-center gap-2 py-3 px-8 transition font-semibold">
                            Save &amp; continue
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                        </button>
                    @endif
                </div>
            </form>
        </div>
    </main>

    <footer class="bg-gray-900 text-white py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center text-sm text-gray-300">
            &copy; {{ date('Y') }} Powered by <a href="https://yottocode.com" target="_blank" class="font-medium" style="color: var(--yc-blue-strong);">YottoCode</a>
        </div>
    </footer>
    <script src="{{ asset('js/onboarding-preview.js') }}?v={{ @filemtime(public_path('js/onboarding-preview.js')) }}" defer></script>
</body>
</html>
