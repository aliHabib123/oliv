<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Models\PaymentGateway;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * The answer to a payment provider's "Test connection" (card 4.2): OK or not, in plain words for
 * the portal. Never holds a credential: PaymentConnectionTester hides any the provider echoes.
 */
final class ConnectionTestResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly string $message,
    ) {}

    public static function ok(string $provider, bool $testMode): self
    {
        return new self(true, "{$provider} accepted the saved keys (".self::environment($testMode).').');
    }

    public static function failed(string $message): self
    {
        return new self(false, $message);
    }

    /** The key's own prefix says it belongs to the other environment. */
    public static function wrongMode(string $provider, string $field, bool $testMode, string $testPrefix): self
    {
        return new self(false, $testMode
            ? "Test Mode is on, but the {$field} is a live {$provider} key. Turn Test Mode off, or save the sandbox key (starts with {$testPrefix})."
            : "Test Mode is off, but the {$field} is a sandbox {$provider} key ({$testPrefix}). Turn Test Mode on, or save the live key.");
    }

    public static function rejected(string $provider, string $what, bool $testMode): self
    {
        $environment = self::environment($testMode);

        return new self(false, "{$provider} refused the {$what}. Check it was copied in full and that it is for the {$environment} account: Test Mode is ".($testMode ? 'on' : 'off').'.');
    }

    public static function unreachable(string $provider): self
    {
        return new self(false, "{$provider} could not be reached (no answer in time or a network error). Try again in a minute.");
    }

    /** An answer that is neither OK nor a refused key: the provider's trouble or its own error text, when it is text. */
    public static function unexpected(string $provider, Response $response, mixed $providerMessage = null): self
    {
        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            return new self(false, "{$provider} is having trouble right now (HTTP {$response->status()}). Try again later.");
        }

        $providerMessage = self::text($providerMessage);

        return new self(false, "{$provider} answered with an error (HTTP {$response->status()})".($providerMessage !== '' ? ': '.$providerMessage : '.'));
    }

    /** A provider's error message as short text; anything but a string (an object, a list) counts as none. */
    public static function text(mixed $value): string
    {
        return is_string($value) ? Str::limit(trim($value), 200) : '';
    }

    public static function environment(bool $testMode): string
    {
        return $testMode ? 'sandbox' : 'live';
    }

    /** The same result with every saved secret of $gateway (password fields, private wallet fields) blanked out of the message. */
    public function withoutSecretsOf(PaymentGateway $gateway): self
    {
        $type = PaymentGatewayType::tryFrom($gateway->gateway_type);

        if (! $type) {
            return $this;
        }

        $secretFields = array_keys(array_filter($type->getFieldDefinitions(), fn (array $field) => $field['type'] === 'password'));
        $walletFields = array_keys(array_filter([...$type->getApplePayFields(), ...$type->getGooglePayFields()], fn (array $field) => ! $field['public']));

        $secrets = collect([
            ...array_values(array_intersect_key($gateway->getServerConfig(), array_flip($secretFields))),
            ...array_values(array_intersect_key($gateway->wallet_config ?? [], array_flip($walletFields))),
        ])
            ->filter(fn ($value) => is_string($value) && strlen(trim($value)) >= 4)
            ->map(fn (string $value) => trim($value))
            ->sortByDesc(fn (string $value) => strlen($value))
            ->values()
            ->all();

        return new self($this->ok, str_replace($secrets, '[hidden]', $this->message));
    }
}
