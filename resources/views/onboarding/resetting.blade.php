<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {{-- Card 6.6: checks again until the reset has run, then step 1 opens. --}}
    <meta http-equiv="refresh" content="5">
    <title>Resetting your store — YottoCode</title>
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
        <div class="max-w-xl mx-auto bg-white rounded-2xl shadow-lg p-8 sm:p-10 text-center">
            <svg class="animate-spin h-10 w-10 mx-auto mb-6" style="color: var(--yc-blue-strong);" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
            </svg>
            <h1 class="text-2xl font-bold text-gray-900 mb-2">We're resetting {{ $tenant->name }}</h1>
            <p class="text-gray-600">
                Your app's content, settings and store connection are being removed. This usually takes under a minute.
                This page opens step 1 of setup as soon as it's done.
            </p>
        </div>
    </main>
</body>
</html>
