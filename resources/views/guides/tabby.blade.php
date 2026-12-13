{{-- Card 5.5: Tabby keys and where each goes on Payments. --}}
@php($gateway = \App\Enums\PaymentGatewayType::TABBY)
<p class="yc-guide-lead">You need a Tabby merchant account. Tabby gives you test keys first and live keys once your account is approved.</p>

<h2 id="keys">Find your keys in Tabby</h2>
<ol>
    <li>Sign in to your Tabby merchant dashboard.</li>
    <li>Open the page with your API keys. If you can’t find it, ask your Tabby account manager for your public key, secret key and merchant code.</li>
    <li>Copy the keys for the mode you want: test keys for Test Mode, live keys for real payments.</li>
</ol>
<x-guide.screenshot label="Tabby dashboard: where the API keys are" />

<h2 id="fields">Which field each key goes in</h2>
<table class="yc-guide-table">
    <thead><tr><th>Field in YottoCode</th><th>What to paste</th></tr></thead>
    <tbody>
        <tr><td><x-guide.field :gateway="$gateway" name="public_key" /></td><td>Your Tabby public key. It starts with <code>pk_</code>.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="secret_key" /></td><td>Your Tabby secret key. It starts with <code>sk_</code>. Keep it private.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="merchant_code" /></td><td>Optional. The merchant code Tabby gave you for your store, if you have one.</td></tr>
    </tbody>
</table>

@include('guides.partials.payment-start', ['gateway' => $gateway])
<x-guide.screenshot label="The Tabby form in YottoCode with the key fields" />
@include('guides.partials.payment-finish', ['gateway' => $gateway])
