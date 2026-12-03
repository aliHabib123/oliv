<?php

namespace App\Http\Middleware;

use App\Services\Commerce\Data\CommerceContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the shopper's language (`Accept-Language`, en|ar) and country
 * (`country` query param or `X-Country` header, ISO 3166-1 alpha-2) into the
 * `commerce_context` request attribute. Without a supported language the language
 * is null, so the store's main language applies. An unknown country is a 422, except on
 * routes using the `lenient` parameter (`ResolveCommerceContext::class.':lenient'`, used by
 * /v1/home so a home screen always loads), where it is ignored (no country).
 */
class ResolveCommerceContext
{
    public const ATTRIBUTE = 'commerce_context';

    public const LENIENT = 'lenient';

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $request->attributes->set(self::ATTRIBUTE, new CommerceContext($this->language($request), $this->country($request, $mode === self::LENIENT)));

        return $next($request);
    }

    private function language(Request $request): ?string
    {
        if (! $request->headers->has('Accept-Language')) {
            return null;
        }

        foreach ($request->getLanguages() as $locale) {
            $language = strtolower(strtok($locale, '_-'));

            if (in_array($language, CommerceContext::languages(), true)) {
                return $language;
            }
        }

        return null;
    }

    private function country(Request $request, bool $lenient = false): ?string
    {
        $country = $request->query('country', $request->header('X-Country'));

        if ($country === null || $country === '') {
            return null;
        }

        $country = is_string($country) ? strtoupper(trim($country)) : '';

        if (! CommerceContext::isCountry($country)) {
            if ($lenient) {
                return null;
            }

            throw ValidationException::withMessages(['country' => 'The country must be an ISO 3166-1 alpha-2 code, e.g. AE.']);
        }

        return $country;
    }
}
