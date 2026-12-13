<?php

namespace App\Mail;

/** Card 6.8: a subscription payment failed (invoice.payment_failed). */
class PaymentFailedEmail extends SubscriptionEmail
{
    protected function subjectLine(): string
    {
        return 'Action needed: your YottoCode payment didn\'t go through';
    }

    protected function markdownView(): string
    {
        return 'mail.payment-failed';
    }
}
