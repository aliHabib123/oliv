<?php

namespace App\Services\Commerce\Data;

enum FulfillmentStatus: string
{
    case Unfulfilled = 'unfulfilled';
    case Scheduled = 'scheduled';
    case OnHold = 'on_hold';
    case InProgress = 'in_progress';
    case PartiallyFulfilled = 'partially_fulfilled';
    case Fulfilled = 'fulfilled';
    case Restocked = 'restocked';
    case Unknown = 'unknown';
}
