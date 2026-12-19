<?php

namespace App\Services\Commerce\Data;

/**
 * Card 8.12 path 1: what the store's sign-in page gave the app, to swap for the shopper's session.
 * `nonce` is the one the app sent with the sign-in request; the store's ID token must carry it.
 */
final readonly class HostedSignInCode
{
    public function __construct(
        public string $clientId,
        public string $code,
        public string $codeVerifier,
        public string $redirectUri,
        public string $nonce,
    ) {}
}
