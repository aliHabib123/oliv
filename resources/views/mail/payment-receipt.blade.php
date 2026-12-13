{{-- Card 6.8: App\Mail\PaymentReceiptEmail. Keep each HTML block free of blank lines: the mail layout parses the body as Markdown. --}}
<x-mail::message>
<p>Hi {{ $name }},</p>
<p>Thank you. We've received your payment for {{ $clientName }}'s YottoCode subscription.</p>
<p>@if (filled($details['number'] ?? null))<strong>Receipt:</strong> {{ $details['number'] }}<br>@endif
<strong>Amount paid:</strong> {{ $details['amount'] }}<br>
<strong>Date:</strong> {{ $details['paid_at'] }}@if (filled($details['plan'] ?? null))<br>
<strong>Plan:</strong> {{ $details['plan'] }}@endif</p>
@if (filled($details['invoice_url'] ?? null))

<x-mail::button :url="$details['invoice_url']">
View your invoice
</x-mail::button>
@endif
@if (filled($details['pdf_url'] ?? null))
<p><a href="{{ $details['pdf_url'] }}">Download the invoice as a PDF</a></p>
@endif
<p>If you have any questions, email us at <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or reply to this email.</p>
<p>The YottoCode team</p>
</x-mail::message>
