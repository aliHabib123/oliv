{{-- Card 5.5: last steps shared by every payment provider guide (cards 4.2 and 5.2). --}}
<h2 id="check">Check it works</h2>
<ol>
    <li>Save. Back on <strong>Payments</strong>, click <strong>Test connection</strong> on the {{ $gateway->getLabel() }} row. It checks your keys with {{ $gateway->getLabel() }}; no payment is made.</li>
    <li>With Test Mode on, click <strong>Test payment</strong> and pay with {{ $gateway->getLabel() }}’s test details. No order is placed.</li>
    <li>Switch on <strong>Enabled</strong> so shoppers see {{ $gateway->getLabel() }} at checkout.</li>
</ol>
<x-guide.screenshot label="The Payments list with the Test connection and Test payment buttons" />
<p class="yc-guide-note">Test keys and live keys are different. When you switch Test Mode off, paste your live keys and run Test connection again.</p>
