<?php

namespace App\Services\Push\Firebase;

/** The client has no Firebase server key yet, so nothing can be sent (card 3.20). */
class FirebaseNotConfigured extends FirebaseException
{
    public function __construct()
    {
        parent::__construct('Push notifications aren\'t set up for this app yet. Contact YottoCode support.');
    }
}
