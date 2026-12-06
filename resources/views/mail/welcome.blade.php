{{-- Card 6.8: App\Mail\WelcomeEmail. Keep each HTML block free of blank lines: the mail layout parses the body as Markdown. --}}
<x-mail::message>
<p>Hi {{ $name }},</p>
<p>Thank you for choosing YottoCode. Your payment is confirmed and your {{ $clientName }} app is ready to set up.</p>
<p>Setup takes a few minutes: connect your Shopify store, confirm your branding and main categories, and add your store info.</p>

<x-mail::button :url="$onboardingUrl">
Set up your app
</x-mail::button>

<p>This button works for {{ $linkHours }} hours. After that, or any time you stop part way, <a href="{{ $portalUrl }}">sign in to your dashboard</a> with your email and password and you'll continue where you left off.</p>
<p>If you have any questions, email us at <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or reply to this email.</p>
<p>The YottoCode team</p>
</x-mail::message>
