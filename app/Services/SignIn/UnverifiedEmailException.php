<?php

namespace App\Services\SignIn;

use RuntimeException;

/**
 * Card 8.12: a valid Google or Apple ID token without a verified email; never linked to a customer.
 */
class UnverifiedEmailException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The ID token has no verified email.');
    }
}
