<?php

namespace App\Services\Shopify;

use RuntimeException;

/** A Shopify connect attempt that can't start; the message is shown to the person connecting. */
class ShopifyConnectException extends RuntimeException {}
