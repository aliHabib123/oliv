<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex">
    <title>Opening the payment page</title>
</head>
<body onload="document.forms[0].submit()">
    <form method="post" action="{{ $action }}">
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <noscript><button type="submit">Open the Amazon Payment Services payment page</button></noscript>
    </form>
</body>
</html>
