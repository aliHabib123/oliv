<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Card 6.8: a Stripe webhook event already handled (SubscriptionController::webhook). */
class StripeWebhookEvent extends Model
{
    protected $fillable = [
        'stripe_event_id',
        'type',
    ];
}
