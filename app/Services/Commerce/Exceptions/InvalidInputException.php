<?php

namespace App\Services\Commerce\Exceptions;

/**
 * The store rejected the shopper's input. `errors` maps neutral field names
 * (e.g. email, zip, province_code) to neutral reason codes: taken, invalid,
 * blank, too_short, too_long, limit_reached.
 */
class InvalidInputException extends CommerceException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(public readonly array $errors, string $message = 'The store rejected the input.')
    {
        parent::__construct($message);
    }
}
