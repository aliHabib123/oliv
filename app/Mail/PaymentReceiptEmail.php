<?php

namespace App\Mail;

/** Card 6.8: a subscription invoice was paid (invoice.payment_succeeded). */
class PaymentReceiptEmail extends SubscriptionEmail
{
    protected function subjectLine(): string
    {
        return 'Your YottoCode receipt'.(filled($this->details['number'] ?? null) ? ' '.$this->details['number'] : '');
    }

    protected function markdownView(): string
    {
        return 'mail.payment-receipt';
    }
}
