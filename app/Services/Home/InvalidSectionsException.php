<?php

namespace App\Services\Home;

use RuntimeException;

/**
 * Sections that don't pass SectionValidator, with its errors (section index, path, message).
 */
class InvalidSectionsException extends RuntimeException
{
    /**
     * @param  list<array{section: int, path: list<string|int>, message: string}>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct($errors[0]['message'] ?? 'The sections are not valid.');
    }
}
