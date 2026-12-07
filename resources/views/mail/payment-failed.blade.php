{{-- Card 6.8: App\Mail\PaymentFailedEmail. Keep each HTML block free of blank lines: the mail layout parses the body as Markdown. --}}
<x-mail::message>
<p>Hi {{ $name }},</p>
<p>We couldn't take your payment of {{ $details['amount'] }} for {{ $clientName }}'s YottoCode subscription (attempt {{ $details['attempt_count'] }}).</p>
@if ($details['app_suspended'] ?? false)
<p>Your app is paused. Please pay the invoice, then contact us to talk about resuming it.</p>
@elseif (filled($details['app_stops_at'] ?? null))
<p>Your app keeps working until {{ $details['app_stops_at'] }}. If the invoice isn't paid by then, the app stops and shoppers can't use it until it's paid.</p>
@else
<p>Until it's paid, your app is paused and shoppers can't use it.</p>
@endif
@if (filled($details['next_attempt_at'] ?? null))
<p>We'll try your card again on {{ $details['next_attempt_at'] }}. To fix it now, pay the invoice with another card or update your card details.</p>
@else
<p>We won't try your card again automatically. Please pay the invoice with another card, or your subscription will be cancelled.</p>
@endif
@if (filled($details['invoice_url'] ?? null))

<x-mail::button :url="$details['invoice_url']">
Pay your invoice
</x-mail::button>
@endif
<p>If you need help, email us at <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or reply to this email.</p>
<p>The YottoCode team</p>
</x-mail::message>
