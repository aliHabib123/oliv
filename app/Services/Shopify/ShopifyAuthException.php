<?php

namespace App\Services\Shopify;

/**
 * Shopify refused the Admin API call because the connection is no longer valid (no usable token,
 * 401/403 or ACCESS_DENIED). The client has to reconnect Shopify.
 */
class ShopifyAuthException extends \RuntimeException {}
