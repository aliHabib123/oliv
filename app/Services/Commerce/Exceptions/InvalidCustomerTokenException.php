<?php

namespace App\Services\Commerce\Exceptions;

/**
 * The platform no longer accepts the shopper's session (expired, revoked or
 * the account was disabled). They must sign in again.
 */
class InvalidCustomerTokenException extends CommerceException {}
