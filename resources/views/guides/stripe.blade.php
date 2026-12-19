{{-- Card 10.7: the client's own Stripe keys, the webhook endpoint, and Apple Pay / Google Pay in the payment sheet. --}}
@php($gateway = \App\Enums\PaymentGatewayType::STRIPE)
<p class="yc-guide-lead">You need your own Stripe account. Shoppers pay in Stripe’s payment sheet in your app, with cards, Apple Pay and Google Pay, and the money goes to your Stripe account.</p>

<h2 id="keys">Find your keys in Stripe</h2>
<ol>
    <li>Sign in to the Stripe Dashboard. Use <strong>Test mode</strong> (the switch at the top) for test keys, and switch it off for live keys.</li>
    <li>Open <strong>Developers &rsaquo; API keys</strong>.</li>
    <li>Copy the <strong>Publishable key</strong> (<code>pk_test_</code> or <code>pk_live_</code>) and reveal and copy the <strong>Secret key</strong> (<code>sk_test_</code> or <code>sk_live_</code>).</li>
    <li>Prefer a restricted key? Click <strong>Create restricted key</strong> and give it <strong>Write</strong> access to <strong>PaymentIntents</strong> (nothing else is needed). It starts with <code>rk_</code>.</li>
</ol>
<x-guide.screenshot label="Stripe Dashboard: Developers, API keys" />

<h2 id="webhook">Create the webhook endpoint</h2>
<p>The webhook tells YottoCode about a payment even when the shopper closes the app before it finishes. It’s required.</p>
<ol>
    <li>In the Stripe Dashboard open <strong>Developers &rsaquo; Webhooks</strong> and click <strong>Add endpoint</strong>.</li>
    <li>Endpoint URL: <code>{{ rtrim((string) config('app.url'), '/') }}/api/webhooks/stripe</code></li>
    <li>Select these three events: <code>payment_intent.succeeded</code>, <code>payment_intent.payment_failed</code> and <code>payment_intent.canceled</code>.</li>
    <li>Save, then reveal and copy the endpoint’s <strong>Signing secret</strong>. It starts with <code>whsec_</code>.</li>
</ol>
<p class="yc-guide-note">Test mode and live mode have separate webhook endpoints and signing secrets. Create the endpoint in each mode you use.</p>
<x-guide.screenshot label="Stripe Dashboard: the webhook endpoint with its three events and signing secret" />

<h2 id="fields">Which field each key goes in</h2>
<table class="yc-guide-table">
    <thead><tr><th>Field in YottoCode</th><th>What to paste</th></tr></thead>
    <tbody>
        <tr><td><x-guide.field :gateway="$gateway" name="publishable_key" /></td><td>Your publishable key. It starts with <code>pk_</code>.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="secret_key" /></td><td>Your secret key (<code>sk_</code>) or restricted key (<code>rk_</code>). Keep it private.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="webhook_secret" /></td><td>The webhook endpoint’s signing secret. It starts with <code>whsec_</code>.</td></tr>
    </tbody>
</table>

@include('guides.partials.payment-start', ['gateway' => $gateway])
<x-guide.screenshot label="The Stripe form in YottoCode with the key fields" />
@include('guides.partials.payment-finish', ['gateway' => $gateway])

<h2 id="google-pay">Google Pay</h2>
<p>Google Pay runs inside Stripe’s payment sheet. Switch on <strong>Google Pay</strong> in your Stripe Dashboard (Settings &rsaquo; Payment methods) and <strong>Enable Google Pay</strong> on the Stripe form in YottoCode. Nothing else to fill in.</p>

@include('guides.partials.apple-pay', ['gateway' => $gateway, 'fields' => ['apple_pay_merchant_id' => 'The Apple Pay merchant ID. We create it in your Apple developer account and tell you what it is. Stripe’s certificate signing request is in the Stripe Dashboard under Settings › Payment methods › Apple Pay › iOS certificates.']])
