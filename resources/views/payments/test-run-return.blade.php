@php
    $title = match ($run->status) {
        \App\Models\PaymentTestRun::STATUS_PAID => 'Test payment went through',
        \App\Models\PaymentTestRun::STATUS_DECLINED => 'Test payment was declined',
        default => 'Test payment sent back',
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; font-family: Inter, -apple-system, system-ui, sans-serif; background: #fff; color: #0f1626; text-align: center; }
        main { padding: 24px; max-width: 380px; }
        h1 { font-family: Manrope, Inter, sans-serif; font-size: 20px; margin: 0 0 8px; }
        p { margin: 0; color: #5b6475; }
    </style>
</head>
<body>
    <main data-status="{{ $run->status }}">
        <h1>{{ $title }}</h1>
        <p>You can close this tab. The YottoCode portal shows the full result, including the provider's webhook.</p>
    </main>
</body>
</html>
