<?php

namespace App\Services\Commerce\Data;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Authorized = 'authorized';
    case Paid = 'paid';
    case PartiallyPaid = 'partially_paid';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Voided = 'voided';
    case Expired = 'expired';
    case Unknown = 'unknown';
}
