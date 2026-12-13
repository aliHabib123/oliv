<?php

namespace App\Mail;

use App\Models\Tenant;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Card 6.8: an email to a client's owner about their YottoCode subscription, sent from a Stripe
 * webhook (StripeWebhookHandler). Holds the event's details as they were, so a queued email
 * isn't rewritten by later changes. Replies go to YottoCode support.
 */
abstract class SubscriptionEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param  array<string, mixed>  $details */
    public function __construct(
        public Tenant $tenant,
        public string $name,
        public array $details,
    ) {
        $this->afterCommit();
    }

    abstract protected function subjectLine(): string;

    abstract protected function markdownView(): string;

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address((string) config('yottocode.support_email'))],
            subject: $this->subjectLine(),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: $this->markdownView(),
            with: [
                'name' => $this->name,
                'clientName' => $this->tenant->name,
                'details' => $this->details,
                'portalUrl' => Filament::getPanel('admin')->getLoginUrl(),
                'supportEmail' => (string) config('yottocode.support_email'),
            ],
        );
    }
}
