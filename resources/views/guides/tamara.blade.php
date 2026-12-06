{{-- Card 5.5: Tamara keys and where each goes on Payments. --}}
@php($gateway = \App\Enums\PaymentGatewayType::TAMARA)
<p class="yc-guide-lead">You need a Tamara merchant account. Tamara gives you a sandbox account for testing and a live account once you’re approved; each has its own token.</p>

<h2 id="keys">Find your keys in Tamara</h2>
<ol>
    <li>Sign in to the Tamara partner portal (the sandbox one for testing, the live one for real payments).</li>
    <li>Find your API token and your notification token. If you can’t find them, ask your Tamara account manager.</li>
</ol>
<x-guide.screenshot label="Tamara partner portal: where the API token and notification token are" />

<h2 id="fields">Which field each key goes in</h2>
<table class="yc-guide-table">
    <thead><tr><th>Field in YottoCode</th><th>What to paste</th></tr></thead>
    <tbody>
        <tr><td><x-guide.field :gateway="$gateway" name="api_token" /></td><td>Your Tamara API token. Keep it private.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="notification_webhook_id" /></td><td>Your Tamara notification token. YottoCode uses it to check that payment updates really come from Tamara.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="merchant_url" /></td><td>Optional. Your store’s website address.</td></tr>
    </tbody>
</table>

@include('guides.partials.payment-start', ['gateway' => $gateway])
<x-guide.screenshot label="The Tamara form in YottoCode with the key fields" />
@include('guides.partials.payment-finish', ['gateway' => $gateway])
