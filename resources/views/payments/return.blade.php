@php
    $copy = [
        'success' => ['Thank you', 'Return to the app to finish your order.', 'شكرًا لك', 'عُد إلى التطبيق لإكمال طلبك.'],
        'cancel' => ['Payment cancelled', 'Return to the app to choose another way to pay.', 'تم إلغاء الدفع', 'عُد إلى التطبيق لاختيار طريقة دفع أخرى.'],
        'failure' => ['Payment didn\'t go through', 'Return to the app to try again.', 'لم تتم عملية الدفع', 'عُد إلى التطبيق للمحاولة مرة أخرى.'],
        'redirect' => ['Finishing your payment', 'Return to the app to see the result.', 'جارٍ إكمال الدفع', 'عُد إلى التطبيق لمعرفة النتيجة.'],
    ][$outcome];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $copy[0] }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; font-family: -apple-system, system-ui, sans-serif; background: #fff; color: #1d1d1b; text-align: center; }
        main { padding: 24px; max-width: 360px; }
        h1 { font-size: 20px; margin: 0 0 8px; }
        p { margin: 0 0 24px; color: #6e6b66; }
    </style>
</head>
<body>
    <main data-outcome="{{ $outcome }}">
        <h1>{{ $copy[0] }}</h1>
        <p>{{ $copy[1] }}</p>
        <h1 lang="ar" dir="rtl">{{ $copy[2] }}</h1>
        <p lang="ar" dir="rtl">{{ $copy[3] }}</p>
    </main>
</body>
</html>
