<?php

namespace App\Services\Commerce\Shopify;

use App\Models\Tenant;
use App\Services\StaffAlerts;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Card 8.3: did Shopify grant the access the app asks for (services.shopify.scopes)? A connect is
 * refused only when a scope is confirmed missing, never on a guess:
 *
 * 1. Implied scopes are expanded on both sides (write_X covers read_X, unauthenticated_write_X
 *    covers unauthenticated_read_X); Shopify leaves implied scopes out of the token's scope list.
 * 2. Whatever still looks missing is checked against Shopify's own list for the new token
 *    (/admin/oauth/access_scopes.json); the token response isn't documented to list every scope.
 * 3. If that check can't be made, the connect is kept: a warning names the unconfirmed scopes and
 *    staff get an alert to check the store.
 */
class ShopifyGrantedScopes
{
    public function __construct(
        private StaffAlerts $alerts,
    ) {}

    /**
     * The requested scopes Shopify confirms it did not grant; [] when all are granted or can't be confirmed.
     *
     * @return list<string>
     */
    public function confirmedMissing(Tenant $tenant, string $shop, string $accessToken, string $tokenScope): array
    {
        $requested = self::parse((string) config('services.shopify.scopes'));
        $missing = self::missingFrom($requested, self::parse($tokenScope));

        if ($missing === []) {
            return [];
        }

        $actual = $this->accessScopes($shop, $accessToken);

        if ($actual === null) {
            Log::warning('Shopify connect: access not confirmed, connect kept', [
                'tenant_id' => $tenant->id,
                'shop' => $shop,
                'unconfirmed_scopes' => $missing,
            ]);

            $this->alerts->send(
                "shopify-scopes-unconfirmed:{$tenant->id}",
                'Shopify access not confirmed',
                sprintf('Client "%s" connected %s, but Shopify did not confirm this access: %s. Check the app\'s access in the store, and reconnect if catalog or orders fail.', $tenant->name, $shop, implode(', ', $missing)),
                ['tenant_id' => $tenant->id, 'shop' => $shop, 'unconfirmed_scopes' => $missing],
            );

            return [];
        }

        return self::missingFrom($missing, array_merge(self::parse($tokenScope), $actual));
    }

    /**
     * The requested scopes not covered by the granted ones, after expanding implied scopes.
     *
     * @param  list<string>  $requested
     * @param  list<string>  $granted
     * @return list<string>
     */
    public static function missingFrom(array $requested, array $granted): array
    {
        $granted = self::expand($granted);

        return array_values(array_filter($requested, fn (string $scope): bool => ! in_array($scope, $granted, true)));
    }

    /**
     * Each scope plus the read scope its write scope implies.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public static function expand(array $scopes): array
    {
        $expanded = $scopes;

        foreach ($scopes as $scope) {
            if (($read = self::implied($scope)) !== null) {
                $expanded[] = $read;
            }
        }

        return array_values(array_unique($expanded));
    }

    /** write_X → read_X, unauthenticated_write_X → unauthenticated_read_X; null for anything else. */
    private static function implied(string $scope): ?string
    {
        return preg_match('/^(unauthenticated_)?write_(.+)$/', $scope, $m) === 1 ? "{$m[1]}read_{$m[2]}" : null;
    }

    /** @return list<string> */
    private static function parse(string $scopes): array
    {
        return array_values(array_filter(array_map('trim', explode(',', strtolower($scopes)))));
    }

    /**
     * The token's scopes as Shopify lists them, or null if Shopify couldn't be asked.
     *
     * @return list<string>|null
     */
    private function accessScopes(string $shop, string $accessToken): ?array
    {
        try {
            $response = Http::withHeaders(['X-Shopify-Access-Token' => $accessToken])
                ->acceptJson()
                ->get("https://{$shop}/admin/oauth/access_scopes.json");

            $list = $response->json('access_scopes');

            if (! $response->successful() || ! is_array($list)) {
                Log::warning('Shopify access scopes lookup failed', ['shop' => $shop, 'status' => $response->status()]);

                return null;
            }

            return array_values(array_filter(array_map(
                fn ($row): ?string => is_array($row) && is_string($row['handle'] ?? null) ? strtolower($row['handle']) : null,
                $list,
            )));
        } catch (\Throwable $e) {
            Log::warning('Shopify access scopes lookup failed', ['shop' => $shop, 'error' => class_basename($e)]);

            return null;
        }
    }
}
