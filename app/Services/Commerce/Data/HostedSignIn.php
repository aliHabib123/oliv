<?php

namespace App\Services\Commerce\Data;

/**
 * Card 8.12 path 1: the store's own sign-in page, which the app opens in a secure browser sheet
 * (OAuth 2.0 authorization code with PKCE, public client). The app adds client_id, redirect_uri,
 * state, nonce and the code challenge; the code comes back to our API (logInWithHostedCode()).
 */
final readonly class HostedSignIn
{
    public function __construct(
        public string $authorizationEndpoint,
        public string $scope,
    ) {}
}
