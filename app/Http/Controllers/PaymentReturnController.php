<?php

namespace App\Http\Controllers;

use App\Services\Payment\PaymentReturnUrls;
use Illuminate\Http\Response;

/**
 * Landing page for PSP returns (PaymentReturnUrls). No client, no app key and nothing from
 * the query string is used or shown: the app has usually caught the URL before it loads.
 */
class PaymentReturnController extends Controller
{
    public function __invoke(string $psp, string $outcome): Response
    {
        abort_unless(in_array($outcome, PaymentReturnUrls::OUTCOMES[$psp] ?? [], true), 404);

        return response()
            ->view('payments.return', ['outcome' => $outcome])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex');
    }
}
