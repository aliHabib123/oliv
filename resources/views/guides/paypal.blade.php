{{-- Card 10.8: the client's own PayPal REST app, its webhook, and where each value goes on Payments. --}}
@php($gateway = \App\Enums\PaymentGatewayType::PAYPAL)
<p class="yc-guide-lead">You need a PayPal Business account. Shoppers approve the payment on PayPal’s page in your app, and the money goes to your PayPal account.</p>

<h2 id="keys">Create a PayPal app and find its keys</h2>
<ol>
    <li>Sign in to the PayPal Developer Dashboard (developer.paypal.com) with your PayPal Business account.</li>
    <li>Open <strong>Apps &amp; Credentials</strong>. Pick <strong>Sandbox</strong> for testing or <strong>Live</strong> for real payments (the switch at the top).</li>
    <li>Click <strong>Create App</strong> (type <strong>Merchant</strong>), or open the app you already have.</li>
    <li>Copy the app’s <strong>Client ID</strong> and <strong>Secret</strong>.</li>
</ol>
<x-guide.screenshot label="PayPal Developer Dashboard: Apps &amp; Credentials with the Client ID and Secret" />

<h2 id="webhook">Add the webhook</h2>
<p>The webhook tells YottoCode when a shopper approves or pays even if they close the app first. It’s required.</p>
<ol>
    <li>In the same app, scroll to <strong>Webhooks</strong> and click <strong>Add Webhook</strong>.</li>
    <li>Webhook URL: <code>{{ \App\Services\Payment\PaymentReturnUrls::webhook('paypal') }}</code></li>
    <li>Select these events: <strong>Checkout order approved</strong> (<code>CHECKOUT.ORDER.APPROVED</code>), <strong>Payment capture completed</strong> (<code>PAYMENT.CAPTURE.COMPLETED</code>) and <strong>Payment capture denied</strong> (<code>PAYMENT.CAPTURE.DENIED</code>).</li>
    <li>Save, then copy the webhook’s <strong>Webhook ID</strong> from the list.</li>
</ol>
<p class="yc-guide-note">Sandbox and Live apps are separate, each with its own keys and webhook. Add the webhook to each app you use.</p>
<x-guide.screenshot label="PayPal Developer Dashboard: the webhook with its three events and Webhook ID" />

<h2 id="fields">Which field each value goes in</h2>
<table class="yc-guide-table">
    <thead><tr><th>Field in YottoCode</th><th>What to paste</th></tr></thead>
    <tbody>
        <tr><td><x-guide.field :gateway="$gateway" name="client_id" /></td><td>The app’s Client ID.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="client_secret" /></td><td>The app’s Secret. Keep it private.</td></tr>
        <tr><td><x-guide.field :gateway="$gateway" name="webhook_id" /></td><td>The Webhook ID of the webhook you added to the same app.</td></tr>
    </tbody>
</table>

@include('guides.partials.payment-start', ['gateway' => $gateway])
<x-guide.screenshot label="The PayPal form in YottoCode with the key fields" />
@include('guides.partials.payment-finish', ['gateway' => $gateway])
<p class="yc-guide-note">PayPal takes payments in its own list of currencies (for example USD, EUR and GBP, not AED or SAR). Payments warns you when PayPal is shown in a country whose currency it usually doesn’t take.</p>
