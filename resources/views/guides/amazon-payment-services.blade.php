{{-- Card 5.5: Amazon Payment Services keys, where each goes on Payments, and Apple Pay. --}}
@php($gateway = \App\Enums\PaymentGatewayType::AMAZON_PAYMENT_SERVICES)
<p class="yc-guide-lead">You need an Amazon Payment Services (APS) merchant account. APS has a test account and a live account; each has its own keys.</p>

<h2 id="keys">Find your keys in Amazon Payment Services</h2>
<ol>
    <li>Sign in to your APS back office (the test one for testing, the live one for real payments).</li>
    <li>Open the integration settings, then the security settings.</li>
    <li>Copy your merchant identifier, access code, SHA type and both SHA phrases.</li>
</ol>
<x-guide.screenshot label="APS back office: the security settings page" />

<h2 id="fields">Which field each key goes in</h2>
<table class="yc-guide-table">
    <thead><tr><th>Field in YottoCode</th><th>What to paste</th></tr></thead>
    <tbody>
        <tr><td><x-guide.field :gateway="$gateway" name="merchant_identifier" /></td><td>Your APS merchant identifier.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="access_code" /></td><td>Your APS access code. Keep it private.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="sha_request_phrase" /></td><td>Your SHA request phrase. Keep it private.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="sha_response_phrase" /></td><td>Optional. Your SHA response phrase.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="sha_type" /></td><td>The SHA type set in APS, e.g. <code>SHA-256</code> or <code>SHA-512</code>. Leave it empty for SHA-256.</td></tr>
    </tbody>
</table>

@include('guides.partials.payment-start', ['gateway' => $gateway])
<x-guide.screenshot label="The Amazon Payment Services form in YottoCode with the key fields" />
@include('guides.partials.payment-finish', ['gateway' => $gateway])

@include('guides.partials.apple-pay', ['gateway' => $gateway, 'fields' => ['apple_pay_merchant_id' => 'The Apple Pay merchant ID. We create it in your Apple developer account and tell you what it is.', 'apple_pay_access_code' => 'Optional. Only if APS gave you a separate access code for Apple Pay.', 'apple_pay_sha_request_phrase' => 'Optional. Only if APS gave you a separate SHA request phrase for Apple Pay.']])
