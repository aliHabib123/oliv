<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Countries\ClientCountries;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the shopper's language (`Accept-Language`) and country (`country` query param or
 * `X-Country` header, ISO 3166-1 alpha-2) into the `commerce_context` request attribute.
 *
 * Card 9.2: with a client on the request, the language is one the client allows
 * (ClientLanguages::codesOf: an exact code, else the same base language, so ar-AE is ar), else the
 * client's default language; a language the client turned off never reaches the store. Without a
 * client, or before the client's languages are known (none stored yet: the store's own list is read
 * on the first /v1/catalog/languages), any language the app supports (yottocode.supported_languages)
 * is taken, and without one the language is null, so the store's main language applies. An unknown country is a 422, except on
 * routes using the `lenient` parameter (`ResolveCommerceContext::class.':lenient'`, used by
 * /v1/home so a home screen always loads), where it is ignored (no country).
 *
 * Card 9.1: once the client has countries (ClientCountries), a country the app doesn't offer, or
 * none, is the client's default country.
 */
class ResolveCommerceContext
{
    public const ATTRIBUTE = 'commerce_context';

    public const LENIENT = 'lenient';

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $country = $this->country($request, $mode === self::LENIENT);
        $tenant = $request->attributes->get('tenant');

        if ($tenant instanceof Tenant) {
            $country = ClientCountries::resolve($tenant, $country);
        }

        $language = $tenant instanceof Tenant && ClientLanguages::hasStored($tenant) ? $this->clientLanguage($request, $tenant) : $this->language($request);

        $request->attributes->set(self::ATTRIBUTE, new CommerceContext($language, $country));

        return $next($request);
    }

    /**
     * The first Accept-Language entry the client allows (exact code, then base code), else the
     * client's default; as the base code the store is asked in (en-GB is en).
     */
    private function clientLanguage(Request $request, Tenant $tenant): ?string
    {
        $codes = array_map('strtolower', ClientLanguages::codesOf($tenant));
        $base = fn (string $code): string => strtolower(strtok($code, '_-'));

        if ($request->headers->has('Accept-Language')) {
            foreach ($request->getLanguages() as $locale) {
                $locale = strtolower(str_replace('_', '-', $locale));

                if (in_array($locale, $codes, true)) {
                    return $this->supported($base($locale));
                }

                foreach ($codes as $code) {
                    if ($base($code) === $base($locale)) {
                        return $this->supported($base($code));
                    }
                }
            }
        }

        return $this->supported($base(ClientLanguages::defaultOf($tenant)));
    }

    private function supported(string $language): ?string
    {
        return in_array($language, CommerceContext::languages(), true) ? $language : null;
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
