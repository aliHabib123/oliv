{{-- Card 5.5: first steps shared by every payment provider guide. --}}
<h2 id="add">Add {{ $gateway->getLabel() }} in YottoCode</h2>
<ol>
    <li>In YottoCode, open <strong>Settings &rsaquo; Payments</strong> and click <strong>New</strong>.</li>
    <li>Pick <strong>{{ $gateway->getLabel() }}</strong> from the list. You can’t change it after saving.</li>
    <li>Keep <strong>Test Mode (Sandbox)</strong> on while you try things out, and paste your test keys. Switch it off and paste your live keys when you’re ready for real payments.</li>
</ol>
