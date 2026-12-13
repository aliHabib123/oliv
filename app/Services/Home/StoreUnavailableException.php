<?php

namespace App\Services\Home;

use RuntimeException;

/**
 * The client's store is flagged as down (HomeStoreHealth) or failed earlier in this request:
 * the read was not attempted.
 */
class StoreUnavailableException extends RuntimeException {}
