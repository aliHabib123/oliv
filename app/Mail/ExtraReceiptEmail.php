<?php

namespace App\Mail;

/** Card 7.2: an extra bought from the Extras page was paid (Stripe Checkout, payment mode). */
class ExtraReceiptEmail extends SubscriptionEmail
{
    protected function subjectLine(): string
    {
        return 'Your YottoCode receipt: '.$this->details['extra'];
    }

    protected function markdownView(): string
    {
        return 'mail.extra-receipt';
    }
}
