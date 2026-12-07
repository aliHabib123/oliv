<?php

namespace App\Mail;

/** Card 6.8: the subscription ended (customer.subscription.deleted). */
class SubscriptionCancelledEmail extends SubscriptionEmail
{
    protected function subjectLine(): string
    {
        return 'Your YottoCode subscription has ended';
    }

    protected function markdownView(): string
    {
        return 'mail.subscription-cancelled';
    }
}
