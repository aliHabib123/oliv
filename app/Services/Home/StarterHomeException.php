<?php

namespace App\Services\Home;

/** Card 6.13: a starter template could not be applied to a client's Home. */
class StarterHomeException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The starter template is not valid for this client.');
    }
}
