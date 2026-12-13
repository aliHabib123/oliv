<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/** Posts a Stripe webhook event signed the way Stripe signs it (Stripe-Signature: t=…,v1=…). */
trait SignsStripeWebhooks
{
    protected function postStripeWebhook(string $type, array $object, string $eventId = 'evt_1', ?string $secret = null, bool $signed = true): TestResponse
    {
        $payload = json_encode(['id' => $eventId, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $timestamp = time();
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signed) {
            $secret ??= (string) config('services.stripe.webhook_secret');
            $server['HTTP_STRIPE_SIGNATURE'] = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        }

        return $this->call('POST', route('webhooks.stripe'), [], [], [], $server, $payload);
    }
}
