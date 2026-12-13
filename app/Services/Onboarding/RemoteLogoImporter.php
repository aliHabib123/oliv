<?php

namespace App\Services\Onboarding;

use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Copies the logo from a client's Shopify brand assets to the public disk (card S1). Only
 * https URLs on Shopify's CDN or the client's own *.myshopify.com host are fetched, and only
 * when every address the host resolves to is public; the request is pinned to that address,
 * follows no redirects, times out quickly and stops at MAX_BYTES. The body must be a JPEG,
 * PNG or WebP image by content (never SVG). Stored under app-settings/{tenant_id}/.
 */
class RemoteLogoImporter
{
    public const DIRECTORY = 'app-settings';

    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_SIDE = 4000;

    public const CDN_HOST = 'cdn.shopify.com';

    /** IPv6 prefixes that reach IPv4 or local hosts, which the PHP range flags let through. */
    private const BLOCKED_IPV6_PREFIXES = [
        ['64:ff9b::', 96],   // NAT64 well-known prefix (RFC 6052)
        ['64:ff9b:1::', 48], // NAT64 local-use prefix (RFC 8215)
        ['::ffff:0:0', 96],  // IPv4-mapped
    ];

    private const IMAGE_TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    /** Stored path on the public disk, or null when the URL or the file is refused. */
    public function import(Tenant $tenant, string $url): ?string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        if (($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || ! in_array($parts['port'] ?? 443, [443], true)
            || ! $this->allowedHost($tenant, $host)) {
            return $this->refuse($tenant, $host, 'host not allowed');
        }

        $ip = $this->publicAddress($host);

        if ($ip === null) {
            return $this->refuse($tenant, $host, 'host resolves to a non-public address');
        }

        // Pinned to the address checked above, so a second DNS answer can't point elsewhere.
        $pinned = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        try {
            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$pinned}"]],
                    'progress' => function ($total, $downloaded): void {
                        if ($total > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                            throw new \RuntimeException('Logo is larger than the limit.');
                        }
                    },
                ])
                ->get($url);
        } catch (\Throwable) {
            return $this->refuse($tenant, $host, 'download failed');
        }

        $body = $response->status() === 200 ? $response->body() : '';

        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return $this->refuse($tenant, $host, 'bad response or too large');
        }

        $extension = $this->imageExtension($body);

        if ($extension === null) {
            return $this->refuse($tenant, $host, 'not a JPEG, PNG or WebP image');
        }

        $path = self::DIRECTORY.'/'.$tenant->id.'/'.Str::uuid().'.'.$extension;
        Storage::disk('public')->put($path, $body);

        return $path;
    }

    private function allowedHost(Tenant $tenant, string $host): bool
    {
        if ($host === self::CDN_HOST) {
            return true;
        }

        $shop = strtolower((string) $tenant->shopify_shop_domain);

        return $shop !== '' && $host === $shop && str_ends_with($host, '.myshopify.com');
    }

    /** One public address of the host, or null when it doesn't resolve or any address isn't public. */
    private function publicAddress(string $host): ?string
    {
        $ips = $this->resolve($host);

        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) === false
                || $this->inBlockedIpv6Prefix($ip)) {
                return null;
            }
        }

        return $ips[0];
    }

    private function inBlockedIpv6Prefix(string $ip): bool
    {
        $address = @inet_pton($ip);

        if ($address === false || strlen($address) !== 16) {
            return false;
        }

        foreach (self::BLOCKED_IPV6_PREFIXES as [$prefix, $bits]) {
            $network = inet_pton($prefix);
            $bytes = intdiv($bits, 8);

            if (substr($address, 0, $bytes) === substr($network, 0, $bytes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    protected function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }

    private function imageExtension(string $body): ?string
    {
        $size = @getimagesizefromstring($body);

        if ($size === false || ! isset(self::IMAGE_TYPES[$size[2] ?? null])) {
            return null;
        }

        if ($size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            return null;
        }

        return self::IMAGE_TYPES[$size[2]];
    }

    private function refuse(Tenant $tenant, string $host, string $reason): null
    {
        Log::warning('Onboarding logo import refused', ['tenant_id' => $tenant->id, 'host' => $host, 'reason' => $reason]);

        return null;
    }
}
