<?php

namespace App\Services\Countries;

use Closure;
use WeakMap;

/**
 * Card 9.3 QA: a client's stored countries (ClientCountries), kept for one request, so targeting many
 * sections or messages reads the cache once. Bound scoped (a queue worker and Octane start every job
 * or request empty) and keyed by the request too (each HTTP request, also in tests where the container
 * lives on, reads afresh), like SetupStatusMemo. ClientCountries::forget() clears it.
 */
class ClientCountriesMemo
{
    /** @var WeakMap<object, array<int, mixed>> */
    private WeakMap $byRequest;

    public function __construct()
    {
        $this->byRequest = new WeakMap;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    public function remember(int $tenantId, Closure $compute): mixed
    {
        $request = request();
        $memo = $this->byRequest[$request] ?? [];

        if (! array_key_exists($tenantId, $memo)) {
            $memo[$tenantId] = $compute();
            $this->byRequest[$request] = $memo;
        }

        return $memo[$tenantId];
    }

    public function forget(int $tenantId): void
    {
        $request = request();

        if (isset($this->byRequest[$request])) {
            $memo = $this->byRequest[$request];
            unset($memo[$tenantId]);
            $this->byRequest[$request] = $memo;
        }
    }
}
