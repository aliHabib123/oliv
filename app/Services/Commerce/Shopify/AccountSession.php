<?php

namespace App\Services\Commerce\Shopify;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Card 8.12: the Shopify side of a signed-in shopper's session, as the string ShopifyProvider
 * issues and gets back as `$customerToken` (stored encrypted, never sent to the app).
 *
 * - Classic: the Storefront customer access token itself (email and password, card 2.4).
 * - Hosted: Customer Account API tokens from the store's own sign-in page (path 1).
 * - Linked: no Shopify session, only the customer the shopper proved to be (path 2, Google or
 *   Apple on a classic store).
 *
 * Hosted and linked sessions carry the customer id, so their account data is read and written
 * through the Admin API by id.
 */
final readonly class AccountSession
{
    public const CLASSIC = 'classic';

    public const HOSTED = 'hosted';

    public const LINKED = 'linked';

    private const PREFIX = 'yc1.';

    private function __construct(
        public string $kind,
        public ?string $classicToken = null,
        public ?string $customerId = null,
        public ?string $email = null,
        public ?string $accessToken = null,
        public ?string $refreshToken = null,
        public ?string $idToken = null,
        public ?string $clientId = null,
        public ?CarbonImmutable $expiresAt = null,
    ) {}

    public static function hosted(string $customerId, string $accessToken, ?string $refreshToken, ?string $idToken, string $clientId, CarbonImmutable $expiresAt): self
    {
        return new self(self::HOSTED, customerId: $customerId, accessToken: $accessToken, refreshToken: $refreshToken, idToken: $idToken, clientId: $clientId, expiresAt: $expiresAt);
    }

    public static function linked(string $customerId, string $email): self
    {
        return new self(self::LINKED, customerId: $customerId, email: $email);
    }

    public static function decode(string $token): self
    {
        if (! str_starts_with($token, self::PREFIX)) {
            return new self(self::CLASSIC, classicToken: $token);
        }

        $data = json_decode((string) base64_decode(strtr(Str::after($token, self::PREFIX), '-_', '+/')), true);

        if (! is_array($data) || ! in_array($data['k'] ?? null, [self::HOSTED, self::LINKED], true) || ! is_string($data['c'] ?? null)) {
            // Unreadable: no customer, so every call treats it as a session the store no longer accepts.
            return new self(self::LINKED);
        }

        return new self(
            kind: $data['k'],
            customerId: $data['c'],
            email: $data['e'] ?? null,
            accessToken: $data['a'] ?? null,
            refreshToken: $data['r'] ?? null,
            idToken: $data['i'] ?? null,
            clientId: $data['ci'] ?? null,
            expiresAt: isset($data['x']) ? CarbonImmutable::createFromTimestampUTC((int) $data['x']) : null,
        );
    }

    public function encode(): string
    {
        if ($this->kind === self::CLASSIC) {
            return (string) $this->classicToken;
        }

        return self::PREFIX.rtrim(strtr(base64_encode((string) json_encode(array_filter([
            'k' => $this->kind,
            'c' => $this->customerId,
            'e' => $this->email,
            'a' => $this->accessToken,
            'r' => $this->refreshToken,
            'i' => $this->idToken,
            'ci' => $this->clientId,
            'x' => $this->expiresAt?->getTimestamp(),
        ], fn ($value) => $value !== null))), '+/', '-_'), '=');
    }

    public function isClassic(): bool
    {
        return $this->kind === self::CLASSIC;
    }

    /** The token Shopify's cart takes as buyerIdentity.customerAccessToken, if this session has one. */
    public function cartToken(): ?string
    {
        return match ($this->kind) {
            self::CLASSIC => $this->classicToken,
            self::HOSTED => $this->accessToken,
            default => null,
        };
    }
}
