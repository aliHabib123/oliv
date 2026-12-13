<?php

namespace App\Mail;

use App\Models\Tenant;
use App\Support\Onboarding\OnboardingLink;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Card 6.8: sent to the owner once a sign-up is paid (SubscriptionActivation). The onboarding
 * link is made when the email is sent and opens the step the client is on.
 */
class WelcomeEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public Tenant $tenant,
        public string $name,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $supportEmail = (string) config('yottocode.support_email');

        return new Envelope(
            replyTo: [new Address($supportEmail)],
            subject: 'Welcome to YottoCode: let\'s set up your app',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.welcome',
            with: [
                'name' => $this->name,
                'clientName' => $this->tenant->name,
                'onboardingUrl' => OnboardingLink::resume($this->tenant) ?? Filament::getPanel('admin')->getLoginUrl(),
                'linkHours' => (int) config('onboarding.link_ttl_hours', 72),
                'portalUrl' => Filament::getPanel('admin')->getLoginUrl(),
                'supportEmail' => (string) config('yottocode.support_email'),
            ],
        );
    }
}
