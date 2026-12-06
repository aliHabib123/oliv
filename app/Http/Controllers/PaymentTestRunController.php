<?php

namespace App\Http\Controllers;

use App\Enums\PaymentGatewayType;
use App\Models\PaymentTestRun;
use App\Services\Payment\PaymentTestRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The provider-facing side of a staff "Test payment" (card 5.2): the page the hosted payment page
 * returns to, Amazon Payment Services' form POST, and Tap's per-charge webhook. Each touches the
 * PaymentTestRun only; the payment's status always comes from the provider, never the query string.
 */
class PaymentTestRunController extends Controller
{
    public function __construct(private readonly PaymentTestRunner $runner) {}

    public function return(Request $request, PaymentTestRun $run, string $outcome): Response
    {
        if (! $run->gateway || ! PaymentTestRunner::supports($run->gateway)) {
            // The gateway left Test Mode since: nothing is noted or asked of the provider.
        } elseif ($run->type() === PaymentGatewayType::AMAZON_PAYMENT_SERVICES && $request->isMethod('post')) {
            // Only an answer signed with the saved SHA response phrase is noted; the status check decides the result.
            if ($this->runner->apsReturnSigned($run, $request->post()) === true) {
                $this->runner->returned($run, (string) $request->post('response_message', 'return'));
            }
        } elseif ($run->status !== PaymentTestRun::STATUS_CREATE_FAILED) {
            $this->runner->returned($run, $outcome);
        }

        return response()
            ->view('payments.test-run-return', ['run' => $run->fresh()])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex');
    }

    /** Staff only: posts the signed form to Amazon Payment Services' hosted page. */
    public function open(Request $request, PaymentTestRun $run): Response
    {
        abort_unless($run->gateway && $request->user()?->can('update', $run->gateway), 403);
        abort_unless(PaymentTestRunner::supports($run->gateway) && $run->type() === PaymentGatewayType::AMAZON_PAYMENT_SERVICES && $run->status === PaymentTestRun::STATUS_WAITING, 404);

        return response()
            ->view('payments.test-run-aps-form', $this->runner->apsForm($run))
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function tapWebhook(Request $request, PaymentTestRun $run): JsonResponse
    {
        abort_unless($run->type() === PaymentGatewayType::TAP && $run->psp_reference === (string) $request->input('id'), 404);

        $this->runner->recordWebhook($run, $request);

        return response()->json(['ok' => true]);
    }
}
