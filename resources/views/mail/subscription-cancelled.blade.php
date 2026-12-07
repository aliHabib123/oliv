{{-- Card 6.8: App\Mail\SubscriptionCancelledEmail. Keep each HTML block free of blank lines: the mail layout parses the body as Markdown. --}}
<x-mail::message>
<p>Hi {{ $name }},</p>
<p>Your YottoCode subscription for {{ $clientName }}@if (filled($details['plan'] ?? null)) ({{ $details['plan'] }})@endif has ended, and your app is no longer available to shoppers. You won't be charged again.</p>
<p>If this is a mistake or you'd like to come back, email us at <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or reply to this email.</p>
<p>The YottoCode team</p>
</x-mail::message>
