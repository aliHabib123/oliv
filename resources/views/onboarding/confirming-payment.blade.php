<!DOCTYPE html>
<html lang="en" style="height: 100%;">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {{-- Card 6.8: while a payment is pending, checks again until Stripe has confirmed it, then the step opens.
         Without one (abandoned sign-up, cancelled or past due) the client is asked to contact us. --}}
    @if ($paymentUrl)
        <meta http-equiv="refresh" content="5">
    @endif
    <title>{{ $paymentUrl ? 'Confirming your payment' : 'Subscription not active' }} — YottoCode</title>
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
            @if ($paymentUrl)
            <svg class="animate-spin h-10 w-10 mx-auto mb-6" style="color: var(--yc-blue-strong);" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
            </svg>
            <h1 class="text-2xl font-bold text-gray-900 mb-2">We're confirming your payment</h1>
            <p class="text-gray-600">
                This usually takes a few seconds. This page opens setup for {{ $tenant->name }} as soon as your payment is confirmed.
            </p>
            <p class="text-sm text-gray-500 mt-6">
                Didn't finish paying?
                <a href="{{ $paymentUrl }}" style="color: var(--yc-blue-strong);">Return to payment</a>
            </p>
            @else
            <h1 class="text-2xl font-bold text-gray-900 mb-2">Your subscription isn't active</h1>
            <p class="text-gray-600">
                Setting up {{ $tenant->name }} needs an active YottoCode subscription. Email us at
                <a href="mailto:{{ config('yottocode.support_email') }}" style="color: var(--yc-blue-strong);">{{ config('yottocode.support_email') }}</a>
                and we'll help you get going.
            </p>
            @endif
            @auth
                <form method="POST" action="{{ route('filament.admin.auth.logout') }}" class="mt-6">
                    @csrf
                    <button type="submit" class="text-sm text-gray-500 underline">Sign out</button>
                </form>
            @endauth
        </div>
    </main>
</body>
</html>
