<?php

namespace App\Services\Welcome;

use RuntimeException;

/**
 * Welcome screens that don't match contracts/welcome/v1, with one entry per problem.
 */
class InvalidWelcomeScreensException extends RuntimeException
{
    /**
     * @param  list<array{path: list<string|int>, message: string}>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Welcome screens do not match welcome/v1: '.implode('; ', array_column($errors, 'message')));
    }
}
