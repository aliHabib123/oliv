<?php

namespace App\Services\LandingPages;

use RuntimeException;

/**
 * A landing page that doesn't pass LandingPageValidator, with its errors (path, message).
 */
class InvalidLandingPageException extends RuntimeException
{
    /**
     * @param  list<array{path: list<string|int>, message: string}>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct($errors[0]['message'] ?? 'The landing page is not valid.');
    }
}
