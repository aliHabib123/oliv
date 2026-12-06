{{--
    Card 5.5: Apple Pay in a payment provider guide. Apple Pay in the app needs a payment processing
    certificate made in the client's Apple developer account from the provider's certificate request.
--}}
<h2 id="apple-pay">Apple Pay</h2>
<p>Apple Pay in your app needs a certificate that links your Apple developer account to {{ $gateway->getLabel() }}. {{ $gateway->getLabel() }} starts it, we finish it in your Apple account.</p>
<ol>
    <li>Make sure YottoCode is an Admin in your Apple developer account (see <x-filament::link :href="\App\Filament\Guides\Guide::DeveloperAccounts->url()">Open your Apple and Google developer accounts</x-filament::link>).</li>
    <li>Ask {{ $gateway->getLabel() }} for their <strong>Apple Pay certificate signing request</strong>. It’s a file ending in <code>.csr</code>.</li>
    <li>Email the <code>.csr</code> file to <x-filament::link :href="'mailto:'.config('guides.support_email')">{{ config('guides.support_email') }}</x-filament::link> and say it’s for {{ $gateway->getLabel() }} Apple Pay.</li>
    <li>We create your Apple Pay merchant ID and the certificate in your Apple developer account, and send you the certificate file (<code>.cer</code>) to upload to {{ $gateway->getLabel() }}.</li>
    <li>On the {{ $gateway->getLabel() }} form in YottoCode, switch on <strong>Enable Apple Pay</strong> and fill in:</li>
</ol>
<x-guide.screenshot label="Where {{ $gateway->getLabel() }} gives you the Apple Pay certificate signing request" />
<table class="yc-guide-table">
    <thead><tr><th>Field in YottoCode</th><th>What to put in</th></tr></thead>
    <tbody>
        @foreach ($fields as $name => $text)
            <tr><td><x-guide.field :gateway="$gateway" :name="$name" wallet /></td><td>{{ $text }}</td></tr>
        @endforeach
    </tbody>
</table>
