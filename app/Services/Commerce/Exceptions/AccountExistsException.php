<?php

namespace App\Services\Commerce\Exceptions;

/**
 * Card 8.12: the store has an account with this email that someone signed up for with a password
 * and never verified, so a Google or Apple sign-in must not take it over. The shopper signs in
 * with the password instead.
 */
class AccountExistsException extends CommerceException {}
