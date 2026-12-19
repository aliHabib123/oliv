<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your store isn’t connected yet — YottoCode</title>
    @include('partials.yottocode-head')
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 flex flex-col" style="min-height: 100vh; margin: 0;">
    <header class="bg-white shadow-sm py-4">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <img src="{{ asset('img/yottocode-logo.svg') }}" alt="YottoCode" class="h-8 mx-auto">
        </div>
    </header>

    {{-- Card 8.3: Shopify sent someone back with no connect attempt in this browser (it timed out, or another browser). --}}
    <main class="flex-1 px-4 sm:px-6 lg:px-8 py-10">
        <div class="max-w-xl mx-auto bg-white rounded-2xl shadow-lg p-8 sm:p-10">
            <h1 class="text-2xl font-bold text-gray-900 mb-2">Your store isn’t connected yet</h1>
            <p class="text-gray-600 mb-4" role="alert">{{ $message }}</p>
            <p class="text-sm text-gray-500 mb-8">
                To try again, sign in to YottoCode and choose <strong>Connect your store</strong> on your Setup list,
                or open the setup link from your welcome email.
            </p>
            <a href="{{ filament()->getLoginUrl() }}"
                class="yc-btn inline-flex w-full items-center justify-center gap-2 py-3.5 px-6 transition font-semibold">
                Sign in to try again
            </a>
            <p class="text-center text-sm text-gray-500 mt-6">
                Need help? <a href="mailto:{{ config('yottocode.support_email') }}" class="font-medium" style="color: var(--yc-blue-strong);">Contact support</a>
            </p>
        </div>
    </main>
</body>
</html>
