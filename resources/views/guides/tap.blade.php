{{-- Card 5.5: Tap keys, where each goes on Payments, and Apple Pay. --}}
@php($gateway = \App\Enums\PaymentGatewayType::TAP)
<p class="yc-guide-lead">You need a Tap merchant account. Tap gives you test keys straight away and live keys once your account is approved.</p>

<h2 id="keys">Find your keys in Tap</h2>
<ol>
    <li>Sign in to your Tap dashboard.</li>
    <li>Open the page with your API keys (usually under the developer or API settings).</li>
    <li>Copy the keys for the mode you want: test keys for Test Mode, live keys for real payments. Your merchant ID is shown in your account details.</li>
</ol>
<x-guide.screenshot label="Tap dashboard: where the API keys and merchant ID are" />

<h2 id="fields">Which field each key goes in</h2>
<table class="yc-guide-table">
    <thead><tr><th>Field in YottoCode</th><th>What to paste</th></tr></thead>
    <tbody>
        <tr><td><x-guide.field :gateway="$gateway" name="public_key" /></td><td>Your Tap publishable key. It starts with <code>pk_</code>.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="secret_key" /></td><td>Your Tap secret key. It starts with <code>sk_</code>. Keep it private.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="merchant_id" /></td><td>Your Tap merchant ID. Needed for Google Pay.</td></tr>
    </tbody>
</table>

@include('guides.partials.payment-start', ['gateway' => $gateway])
<x-guide.screenshot label="The Tap form in YottoCode with the key fields" />
@include('guides.partials.payment-finish', ['gateway' => $gateway])

@include('guides.partials.apple-pay', ['gateway' => $gateway, 'fields' => ['apple_pay_merchant_id' => 'The Apple Pay merchant ID. We create it in your Apple developer account and tell you what it is.', 'apple_pay_domain' => 'Your store’s website domain, as verified for Apple Pay with Tap.']])
