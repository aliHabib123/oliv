<?php

namespace App\Http\Responses;

use App\Services\Commerce\Data\CommerceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer/v1 error shape: `{ok: false, error, message, errors?, retry_after?}`
 * (contracts/customer/v1/error.schema.json). Messages are in the shopper's language
 * (Accept-Language en|ar, English otherwise), from lang/{en,ar}/customer.php.
 */
class CustomerError
{
    /**
     * @param  array<string, list<string>>  $errors  validation_failed only
     * @param  array<string, string|int>  $headers
     * @param  string|null  $message  instead of the code's usual message
     */
    public static function make(Request $request, string $error, int $status, array $errors = [], ?int $retryAfter = null, array $headers = [], ?string $message = null): JsonResponse
    {
        $locale = self::locale($request);

        return response()->json(array_filter([
            'ok' => false,
            'error' => $error,
            'message' => $message ?? __("customer.errors.{$error}", [], $locale),
            'errors' => $errors ?: null,
            'retry_after' => $retryAfter === null ? null : max(1, $retryAfter),
        ], fn ($value) => $value !== null), $status, $headers);
    }

    /**
     * Input the store rejected, as neutral reason codes per field (InvalidInputException).
     *
     * @param  array<string, list<string>>  $codes
     */
    public static function invalidInput(Request $request, array $codes): JsonResponse
    {
        $locale = self::locale($request);
        $errors = [];

        foreach ($codes as $field => $reasons) {
            $attribute = __("validation.attributes.{$field}", [], $locale);
            $attribute = $attribute === "validation.attributes.{$field}" ? str_replace('_', ' ', $field) : $attribute;

            foreach ($reasons as $reason) {
                $key = __("customer.input.{$field}.{$reason}", [], $locale) !== "customer.input.{$field}.{$reason}"
                    ? "customer.input.{$field}.{$reason}"
                    : "customer.input.{$reason}";
                $errors[$field][] = __($key, ['attribute' => $attribute], $locale);
            }
        }

        return self::make($request, 'validation_failed', 422, $errors ?: ['fields' => [__('customer.input.invalid', ['attribute' => 'input'], $locale)]]);
    }

    public static function locale(Request $request): string
    {
        foreach ($request->getLanguages() as $language) {
            $language = strtolower(strtok($language, '_-'));

            if (in_array($language, CommerceContext::languages(), true)) {
                return $language;
            }
        }

        return 'en';
    }
}
