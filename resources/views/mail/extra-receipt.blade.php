{{-- Card 7.2: App\Mail\ExtraReceiptEmail. Keep each HTML block free of blank lines: the mail layout parses the body as Markdown. --}}
<x-mail::message>
<p>Hi {{ $name }},</p>
<p>Thank you. We've received your payment for an extra for {{ $clientName }}'s app. We'll be in touch to get it done.</p>
<p><strong>Extra:</strong> {{ $details['extra'] }}<br>
<strong>Quantity:</strong> {{ $details['quantity'] }}<br>
<strong>Amount paid:</strong> {{ $details['amount'] }}<br>
<strong>Date:</strong> {{ $details['paid_at'] }}</p>

<x-mail::button :url="$portalUrl">
Open your YottoCode portal
</x-mail::button>
<p>If you have any questions, email us at <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or reply to this email.</p>
<p>The YottoCode team</p>
</x-mail::message>
