<?php

namespace App\Services\Commerce\Exceptions;

/**
 * Card 8.12: the store has an account with a password for this email, so a Google or Apple sign-in
 * must not take it over (someone may have signed it up first). The shopper signs in with the
 * password instead.
 */
class AccountExistsException extends CommerceException {}
