<?php

namespace App\Http\Controllers;

use App\Services\Payment\PaymentReturnUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Landing page for PSP returns (PaymentReturnUrls). No client, no app key and nothing from
 * the query string is used or shown: the app has usually caught the URL before it loads. Card
 * 10.8: a PayPal return with a signed app scheme (?app=) goes on to that scheme, nothing else passed.
 */
class PaymentReturnController extends Controller
{
    public function __invoke(Request $request, string $psp, string $outcome): Response|RedirectResponse
    {
        abort_unless(in_array($outcome, PaymentReturnUrls::pages()[$psp] ?? [], true), 404);

        if ($psp === 'paypal'
            && PaymentReturnUrls::isAppScheme($request->query('app'))
            && $request->hasValidSignatureWhileIgnoring(PaymentReturnUrls::PAYPAL_QUERY, absolute: false)) {
            return redirect()->away($request->query('app')."://payments/paypal/{$outcome}")
                ->header('Cache-Control', 'no-store')
                ->header('Referrer-Policy', 'no-referrer');
        }

        return response()
            ->view('payments.return', ['outcome' => $outcome])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex');
    }
}
